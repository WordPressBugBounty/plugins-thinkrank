<?php
/**
 * How many of a request's tokens were output, for the Usages cost estimate.
 *
 * The usage table stores one token total per row, so the Usages page priced
 * every row as 70% input and 30% output. Reasoning models (GPT-6, Claude with
 * thinking, Gemini 2.5+) spend most of a request on output, which is billed at
 * several times the input rate, so the estimate came out well under the bill.
 *
 * Every provider request goes through one of five request methods. Each one
 * hands its decoded reply to add(), and the usage writer takes the output
 * count with take() when it records the row.
 *
 * @package ThinkRank\AI
 * @since 2.28.0
 */

declare(strict_types=1);

namespace ThinkRank\AI;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Counts the tokens of the replies read since the last usage row.
 */
final class Usage_Meter {

    /**
     * Tokens of the replies read since the last take(), as the providers report them.
     *
     * @var int
     */
    private static int $total = 0;

    /**
     * Output tokens of the same replies.
     *
     * @var int
     */
    private static int $output = 0;

    /**
     * Count one provider reply.
     *
     * OpenAI and OpenAI-compatible servers send `usage.total_tokens` and
     * `usage.completion_tokens` (reasoning tokens are inside it), Anthropic
     * sends `usage.input_tokens` and `usage.output_tokens`, and Gemini sends
     * `usageMetadata.totalTokenCount` and `promptTokenCount`, where everything
     * past the prompt (the answer and the thinking) is billed as output.
     *
     * @param array $reply Decoded provider reply.
     * @return void
     */
    public static function add(array $reply): void {
        $usage = isset($reply['usage']) && is_array($reply['usage']) ? $reply['usage'] : null;

        if (null !== $usage && isset($usage['input_tokens'], $usage['output_tokens'])) {
            $output = (int) $usage['output_tokens'];
            $total  = (int) $usage['input_tokens'] + $output;
        } elseif (null !== $usage && isset($usage['total_tokens'], $usage['completion_tokens'])) {
            $output = (int) $usage['completion_tokens'];
            $total  = (int) $usage['total_tokens'];
        } elseif (isset($reply['usageMetadata']['totalTokenCount']) && is_array($reply['usageMetadata'])) {
            $total  = (int) $reply['usageMetadata']['totalTokenCount'];
            $output = $total - (int) ($reply['usageMetadata']['promptTokenCount'] ?? 0);
        } else {
            return;
        }

        if ($total <= 0 || $output < 0 || $output > $total) {
            return;
        }

        self::$total  += $total;
        self::$output += $output;
    }

    /**
     * Output tokens of the row being recorded, and start counting the next row.
     *
     * The count is only trusted when the replies read add up to the total the
     * row records. A reply read without a row (a failed parse, a caller that
     * writes its own row) would otherwise be charged to the next one; then
     * the row keeps the estimate instead.
     *
     * @param int $tokens_used Total the row records.
     * @return int|null Output tokens, or null when they are not known.
     */
    public static function take(int $tokens_used): ?int {
        $total  = self::$total;
        $output = self::$output;

        self::$total  = 0;
        self::$output = 0;

        if ($tokens_used <= 0 || $total !== $tokens_used) {
            return null;
        }

        return $output;
    }
}
