<?php
/**
 * A provider refused a request with a 429 that outlasted the retry.
 *
 * Its own type so a batch can tell a rate limit from a failure of the image
 * itself: a rate-limited image is left exactly as it was and the batch stops
 * there, instead of sending the rest to be refused too (#1627).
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
 * Rate limit or quota refusal.
 */
class Rate_Limit_Exception extends \Exception {

    /**
     * Seconds the provider asked to wait, or 0 when it did not say.
     *
     * @var int
     */
    private int $retry_after;

    /**
     * Whether this is a quota (daily, or a spent balance) rather than a per-minute limit.
     *
     * @var bool
     */
    private bool $long_term;

    /**
     * Constructor.
     *
     * @param string $message     Message.
     * @param int    $retry_after Seconds to wait, or 0.
     * @param bool   $long_term   Whether waiting a few seconds won't help.
     */
    public function __construct(string $message, int $retry_after = 0, bool $long_term = false) {
        parent::__construct($message, 429);
        $this->retry_after = max(0, $retry_after);
        $this->long_term   = $long_term;
    }

    /**
     * Seconds to wait before the next request, or 0 when unknown.
     *
     * @return int
     */
    public function retry_after(): int {
        return $this->retry_after;
    }

    /**
     * Whether the limit is a quota that waiting a few seconds won't lift.
     *
     * @return bool
     */
    public function is_long_term(): bool {
        return $this->long_term;
    }
}
