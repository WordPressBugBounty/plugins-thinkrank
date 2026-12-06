<?php
/**
 * What a provider's 429 says: how long to wait, and whether waiting helps.
 *
 * The providers say it in different places. OpenAI and Anthropic send a
 * `Retry-After` header. Gemini sends the delay in the response body, as a
 * `google.rpc.RetryInfo` detail with `retryDelay` ("12s"), and names a daily
 * quota in a `google.rpc.QuotaFailure` detail (a quota id with "PerDay").
 * OpenAI marks a spent balance with the error code `insufficient_quota`.
 * Reading only the header made every Gemini retry wait 1 to 4 seconds,
 * usually less than Gemini asked for, and a daily quota was retried as if it
 * would lift within the request (#1627).
 *
 * @package ThinkRank\AI
 * @since 2.24.1
 */

declare(strict_types=1);

namespace ThinkRank\AI;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads the retry delay and the kind of limit out of a 429 response.
 */
final class Rate_Limit {

    /**
     * Longest wait inside one request, in seconds.
     *
     * A batch of 10 images must still answer within common gateway timeouts,
     * so a longer delay is handed back to the caller instead of slept.
     */
    public const MAX_WAIT = 30;

    /**
     * Replaces sleep() in tests, so a retry does not stall the suite.
     *
     * @var callable|null
     */
    public static $sleeper = null;

    /**
     * Seconds the provider asked the caller to wait, or 0 when it did not say.
     *
     * @param array|\WP_Error $response Raw wp_remote_* response.
     * @param mixed           $data     The decoded body.
     * @return int
     */
    public static function retry_after($response, $data): int {
        $header = is_array($response) ? trim((string) wp_remote_retrieve_header($response, 'retry-after')) : '';

        if ('' !== $header) {
            if (ctype_digit($header)) {
                return (int) $header;
            }

            // Retry-After may also be an HTTP date.
            $when = strtotime($header);
            if (false !== $when) {
                return max(0, $when - time());
            }
        }

        foreach (self::details($data) as $detail) {
            if (!self::detail_is($detail, 'RetryInfo')) {
                continue;
            }

            $delay = $detail['retryDelay'] ?? '';
            if (is_array($delay)) {
                return (int) ceil((float) ($delay['seconds'] ?? 0) + ((float) ($delay['nanos'] ?? 0)) / 1e9);
            }

            if (is_string($delay) && preg_match('/^(\d+(?:\.\d+)?)s$/', trim($delay), $m)) {
                return (int) ceil((float) $m[1]);
            }
        }

        return 0;
    }

    /**
     * Whether the limit is a quota that waiting a few seconds won't lift.
     *
     * @param mixed $data The decoded body.
     * @return bool
     */
    public static function is_long_term($data): bool {
        $error = is_array($data) && is_array($data['error'] ?? null) ? $data['error'] : [];

        foreach (['code', 'type'] as $key) {
            if ('insufficient_quota' === ($error[$key] ?? null)) {
                return true;
            }
        }

        foreach (self::details($data) as $detail) {
            if (!self::detail_is($detail, 'QuotaFailure')) {
                continue;
            }

            foreach ((array) ($detail['violations'] ?? []) as $violation) {
                $quota = is_array($violation) ? (string) ($violation['quotaId'] ?? '') . ' ' . (string) ($violation['quotaMetric'] ?? '') : '';
                if (false !== stripos($quota, 'PerDay') || false !== stripos($quota, 'per_day')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Wait before a retry.
     *
     * @param int $seconds Seconds, capped at MAX_WAIT.
     * @return void
     */
    public static function wait(int $seconds): void {
        $seconds = max(1, min(self::MAX_WAIT, $seconds));

        if (is_callable(self::$sleeper)) {
            (self::$sleeper)($seconds);

            return;
        }

        sleep($seconds);
    }

    /**
     * The `error.details` entries of a Google-style error body.
     *
     * @param mixed $data Decoded body.
     * @return array<int, array<string, mixed>>
     */
    private static function details($data): array {
        $details = is_array($data) && is_array($data['error']['details'] ?? null) ? $data['error']['details'] : [];

        return array_values(array_filter($details, 'is_array'));
    }

    /**
     * Whether a detail is of the given google.rpc type.
     *
     * @param array<string, mixed> $detail Detail entry.
     * @param string               $type   Short type name, such as "RetryInfo".
     * @return bool
     */
    private static function detail_is(array $detail, string $type): bool {
        $name = (string) ($detail['@type'] ?? '');

        return '' !== $name && substr($name, -strlen('.' . $type)) === '.' . $type;
    }
}
