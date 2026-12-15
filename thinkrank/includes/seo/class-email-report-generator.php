<?php
/**
 * Email Report Generator
 *
 * Orchestrates one report end-to-end: fetch data, run the section
 * pipeline through the renderer, send via the mailer, and log to
 * email_report_logs (insert-with-unique-key dedupe).
 *
 * Two entry points:
 *  - generate_for_due()  : called by the scheduler when a site's next_scheduled_at is past
 *  - generate_test()     : called by the REST endpoint's "Send Test Email" button
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 1.9.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

use Throwable;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Email_Report_Generator
 *
 * @since 1.9.0
 */
final class Email_Report_Generator {

    /**
     * How long to wait before re-attempting a send that failed. Short
     * enough that a transient SMTP problem doesn't cost the user a whole
     * reporting period, long enough not to hammer a broken relay.
     */
    private const RETRY_DELAY_HOURS = 6;

    /**
     * Total send attempts per reporting period, including the first. Once
     * spent, the schedule falls back to the normal cadence so a permanently
     * misconfigured mailer doesn't retry forever.
     */
    private const MAX_SEND_ATTEMPTS = 3;

    private Email_Report_Config $config;
    private Email_Report_Renderer $renderer;
    private Email_Report_Mailer $mailer;
    private Email_Report_Data_Provider $data_provider;

    public function __construct(
        Email_Report_Config $config,
        Email_Report_Renderer $renderer,
        Email_Report_Mailer $mailer,
        Email_Report_Data_Provider $data_provider
    ) {
        $this->config = $config;
        $this->renderer = $renderer;
        $this->mailer = $mailer;
        $this->data_provider = $data_provider;
    }

    /**
     * Run the scheduled-send path: the plugin's own report, to the site
     * admin, over the fixed period.
     *
     * @return array{success:bool,skipped?:string,result?:array,error?:string}
     */
    public function generate_for_due(): array {
        return $this->run_report(Email_Report_Config::FREQUENCY_DAYS, $this->mailer, false);
    }

    /**
     * Run the immediate "send test" path. Bypasses the schedule check
     * and the dedupe log insert (a test isn't a real period send).
     */
    public function generate_test(): array {
        /**
         * Short-circuit the test send.
         *
         * An add-on that sends the report itself, with its own sender,
         * sends its own test here and returns the result; the plugin's test
         * is then not sent. Anything but an array leaves the plugin's test
         * in place.
         *
         * @since 2.26.2
         *
         * @param array|null             $result    Null to send the plugin's test.
         * @param Email_Report_Generator $generator This generator, for run_report().
         */
        $handled = apply_filters('thinkrank_email_report_pre_test_send', null, $this);
        if (is_array($handled)) {
            return $handled;
        }

        return $this->run_report(Email_Report_Config::FREQUENCY_DAYS, $this->mailer, true);
    }

    /**
     * Build one report and hand it to a sender.
     *
     * The plugin calls this for its own report: the fixed period, its own
     * sender (the site admin's address). An add-on that sends a report on
     * its own schedule calls it from its own scheduler with its own sender
     * (#1827), and may name the sections its report holds; nothing here
     * reads a setting or a filter to decide the period, the sections or who
     * is mailed. The schedule timestamps, the send log and the retry
     * rules are shared, so a period is sent once whoever asked.
     *
     * @param int                           $period_days Days the report covers, and until the next one.
     *                                                   Ignored with the plugin's own sender: the fixed period.
     * @param Email_Report_Sender_Interface $sender      Who sends it.
     * @param bool                          $is_test     A test send: no schedule change, no log.
     * @param string[]|null                 $sections    Keys of the sections the caller's report holds.
     *                                                   Null for the plugin's own report: every built-in section.
     *                                                   Ignored with the plugin's own sender.
     * @return array{success:bool,skipped?:string,result?:array,error?:string}
     */
    public function run_report(int $period_days, Email_Report_Sender_Interface $sender, bool $is_test, ?array $sections = null): array {
        // The plugin's own sender means the plugin's own report: the fixed
        // period and every built-in section, whatever the caller passed. A
        // caller that wants its own period or sections brings its own sender.
        if ($sender instanceof Email_Report_Mailer) {
            $period_days = Email_Report_Config::FREQUENCY_DAYS;
            $sections    = null;
        }

        $config = array_merge(
            $this->config->get(),
            [
                'frequency_days' => max(1, $period_days),
                'recipients'     => array_values(array_filter($sender->recipients(), 'is_string')),
            ]
        );

        if (null !== $sections) {
            $config['sections_chosen'] = array_values(array_filter($sections, 'is_string'));
        }

        if (!$is_test && empty($config['enabled'])) {
            return ['success' => false, 'skipped' => 'disabled'];
        }
        if (empty($config['recipients'])) {
            return $is_test
                ? ['success' => false, 'error' => __('No recipients configured.', 'thinkrank')]
                : ['success' => false, 'skipped' => 'no_recipients'];
        }

        return $this->run($config, $is_test, $sender);
    }

    /**
     * Common send pipeline.
     */
    private function run(array $config, bool $is_test, Email_Report_Sender_Interface $sender): array {
        $frequency = (int) ($config['frequency_days'] ?? 30);

        try {
            // Is there a report to build? Asked before anything is fetched
            // (#742). A site without Search Console used to be fetched,
            // rendered and — before #611 — sent as a column of blanks.
            $readiness = $this->data_provider->readiness();
            if (empty($readiness['ready'])) {
                return $this->handle_not_ready($config, $readiness, $is_test, $sender);
            }

            $shared = $this->data_provider->fetch($frequency);

            $context = [
                'period_start' => $shared['period_start'] ?? '',
                'period_end'   => $shared['period_end']   ?? '',
                'period_label' => $shared['period_label'] ?? '',
                'is_test'      => $is_test,
                'shared'       => $shared,
            ];

            // Search Console answered with an error rather than with data.
            // Every section is about to come back empty, and the no-data gate
            // further down would read that as a property with no traffic: it
            // would skip the period and tell the user Search Console "returned
            // no data". Record it as the failure it is and retry soon, the way
            // a failed send already is. Checked before the hook below so Pro
            // does not build an AI summary for a report that cannot go out.
            //
            // A test send still goes out: it exists to prove delivery.
            $fetch_error = self::fetch_error($shared);
            if (!$is_test && $fetch_error !== '') {
                return $this->handle_fetch_failure($config, $context, $fetch_error);
            }

            /**
             * Fires before the report is rendered/sent. Pro plugin uses
             * this to fetch + attach the AI Highlights summary.
             *
             * @since 1.9.0
             *
             * @param array $config  Per-site config.
             * @param array $context Render context with shared data.
             */
            do_action('thinkrank_email_report_before_generate', $config, $context);

            // Nothing to report. Checked after the hook above so a section
            // Pro registers there still counts. An email with a header, a
            // footer and nothing between them isn't a successful send.
            if (!$this->renderer->has_renderable_sections($config)) {
                if (!$is_test) {
                    // Don't re-evaluate this every hour — wait out a period.
                    $this->config->update_schedule(
                        $config['last_sent_at'] ?? null,
                        $this->compute_next_run($frequency)
                    );
                }
                return ['success' => false, 'skipped' => 'no_sections'];
            }

            // Dedupe check for scheduled sends only (tests can repeat).
            if (!$is_test) {
                $dedupe = $this->record_attempt($config, $context);
                if (!$dedupe['inserted']) {
                    // Out of retries for this period: stop re-attempting and
                    // rejoin the normal cadence rather than ticking forever.
                    if (!empty($dedupe['exhausted'])) {
                        $this->config->update_schedule(
                            $this->config->get()['last_sent_at'] ?? null,
                            $this->compute_next_run($frequency)
                        );
                        return ['success' => false, 'skipped' => 'retry_limit'];
                    }
                    return [
                        'success' => false,
                        'skipped' => empty($dedupe['write_failed']) ? 'duplicate' : 'log_write_failed',
                    ];
                }
            }

            $html = $this->renderer->render($config, $context);

            // Every section fell back to its "no data" notice, so this report
            // is a header, a footer and a column of placeholders — the empty
            // send the pre-check above was meant to stop, but could not: that
            // check only knows what is *enabled*, and emptiness is only known
            // once the sections have run.
            //
            // A test send still goes out. "Send Test Email" exists to prove
            // delivery works, and it has to do that on a site with no data.
            if (!$is_test && $this->renderer->sections_with_data() === 0) {
                // record_attempt() already claimed this period's log row.
                // Leaving it 'pending' would accumulate rows for periods that
                // were deliberately never sent, so close it out honestly.
                $this->mark_log_skipped($config, $context);

                // Don't re-evaluate this every hour — wait out a period.
                $this->config->update_schedule(
                    $config['last_sent_at'] ?? null,
                    $this->compute_next_run($frequency)
                );
                $this->config->record_skip('no_data');

                return ['success' => false, 'skipped' => 'no_data'];
            }

            $tokens = Email_Report_Data_Provider::subject_tokens($shared, $frequency);
            $result = $sender->send($config, $html, $tokens);

            if (!$is_test) {
                $this->finalize_log($config, $context, $result);

                if (!empty($result['success'])) {
                    $this->config->update_schedule(
                        current_time('mysql'),
                        $this->compute_next_run($frequency)
                    );
                    $this->config->clear_skip();
                } else {
                    // A transient mail failure must not cost the user a whole
                    // period, and it must not stamp last_sent_at with a send
                    // that never happened. Retry soon; give up after
                    // MAX_SEND_ATTEMPTS and fall back to the normal cadence.
                    $attempts = (int) ($dedupe['attempts'] ?? 1);
                    $next = $attempts >= self::MAX_SEND_ATTEMPTS
                        ? $this->compute_next_run($frequency)
                        : $this->compute_retry_run();

                    $this->config->update_schedule(
                        $this->config->get()['last_sent_at'] ?? null,
                        $next
                    );
                }
            }

            /**
             * Fires after a report has been sent (or has failed).
             *
             * @since 1.9.0
             *
             * @param array $config
             * @param array $result
             * @param bool  $is_test
             */
            do_action('thinkrank_email_report_after_send', $config, $result, $is_test);

            return ['success' => (bool) ($result['success'] ?? false), 'result' => $result];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * The report cannot be built — Search Console is not connected.
     *
     * A scheduled run records the reason for the panel and leaves the
     * schedule exactly where it is: `next_scheduled_at` stays in the past,
     * so the hourly tick keeps asking and the first tick after the
     * connection is made sends the report. No log row is written — there
     * was no attempt.
     *
     * A test send still goes out, as the one-card "connect Search Console"
     * email, so "Send Test Email" proves delivery and shows the recipient
     * what to do next instead of a report full of blanks.
     *
     * @return array{success:bool,skipped?:string,reason?:string,result?:array,not_connected?:bool}
     */
    private function handle_not_ready(array $config, array $readiness, bool $is_test, Email_Report_Sender_Interface $sender): array {
        $reason = (string) ($readiness['reason'] ?? 'not_ready');

        if (!$is_test) {
            $this->config->record_skip($reason);
            return ['success' => false, 'skipped' => 'not_ready', 'reason' => $reason];
        }

        $context = [
            'period_start'  => '',
            'period_end'    => '',
            'period_label'  => '',
            'is_test'       => true,
            'not_connected' => true,
            'readiness'     => $readiness,
            'shared'        => [],
        ];

        $html   = $this->renderer->render($config, $context);
        $tokens = [
            '%period%'   => '',
            '%headline%' => __('Connect Google Search Console to start your SEO reports', 'thinkrank'),
        ];
        $result = $sender->send($config, $html, $tokens);

        do_action('thinkrank_email_report_after_send', $config, $result, true);

        return [
            'success'       => (bool) ($result['success'] ?? false),
            'result'        => $result,
            'not_connected' => true,
            'reason'        => $reason,
        ];
    }

    /**
     * The error behind a failed data fetch, or '' when the fetch worked.
     *
     * A fetch fails in two shapes. Email_Report_Data_Provider::fetch()
     * catches a thrown API error and returns `available: false` with the
     * message in `error`. Analytics_Manager::get_dashboard_data() catches
     * its own and returns normally, with the message in `current.error`.
     * `available: false` without an `error` is not a failure, so it is not
     * reported as one.
     *
     * @since 2.14.1
     *
     * @param array $shared The data provider's fetch() result.
     * @return string The error message, or '' when nothing failed.
     */
    private static function fetch_error(array $shared): string {
        if (empty($shared['available']) && !empty($shared['error']) && is_scalar($shared['error'])) {
            return (string) $shared['error'];
        }

        $current = is_array($shared['current'] ?? null) ? $shared['current'] : [];
        if (!empty($current['error']) && is_scalar($current['error'])) {
            return (string) $current['error'];
        }

        return '';
    }

    /**
     * A scheduled run whose Search Console fetch failed.
     *
     * Treated like a failed send, not like a period with no data: the
     * period's log row is claimed and closed as `failed` with the API's
     * message, the next attempt is booked RETRY_DELAY_HOURS out, and once
     * MAX_SEND_ATTEMPTS are spent the schedule rejoins the normal cadence.
     * The reason and the message are recorded for the panel.
     *
     * @since 2.14.1
     *
     * @param array  $config  Per-site config.
     * @param array  $context Render context (period bounds).
     * @param string $error   The fetch error.
     * @return array{success:bool,skipped:string,error?:string}
     */
    private function handle_fetch_failure(array $config, array $context, string $error): array {
        $frequency = (int) ($config['frequency_days'] ?? 30);
        $message   = self::short_error($error);

        $dedupe = $this->record_attempt($config, $context);
        if (!$dedupe['inserted']) {
            if (!empty($dedupe['exhausted'])) {
                $this->config->update_schedule(
                    $this->config->get()['last_sent_at'] ?? null,
                    $this->compute_next_run($frequency)
                );
                $this->config->record_skip('fetch_failed', $message);
                return ['success' => false, 'skipped' => 'retry_limit', 'error' => $message];
            }
            return [
                'success' => false,
                'skipped' => empty($dedupe['write_failed']) ? 'duplicate' : 'log_write_failed',
            ];
        }

        $this->finalize_log($config, $context, ['success' => false, 'error' => $message]);

        $attempts = (int) ($dedupe['attempts'] ?? 1);
        $this->config->update_schedule(
            $this->config->get()['last_sent_at'] ?? null,
            $attempts >= self::MAX_SEND_ATTEMPTS
                ? $this->compute_next_run($frequency)
                : $this->compute_retry_run()
        );
        $this->config->record_skip('fetch_failed', $message);

        return ['success' => false, 'skipped' => 'fetch_failed', 'error' => $message];
    }

    /**
     * An error message fit for the log row and the panel: plain text, one
     * line, at most 300 characters.
     *
     * @since 2.14.1
     *
     * @param string $error Raw error message.
     * @return string
     */
    private static function short_error(string $error): string {
        $error = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($error)));
        return mb_strlen($error) > 300 ? rtrim(mb_substr($error, 0, 299)) . '…' : $error;
    }

    /**
     * Claim this period's send by inserting a `pending` row in
     * email_report_logs. The unique key on (site_id, period_start,
     * recipient_hash) is the dedupe gate — a conflicting insert means the
     * period is already accounted for.
     *
     * "Already accounted for" is not always "already delivered", though: a
     * previous attempt may have failed. In that case we re-claim the same
     * row for another attempt, up to MAX_SEND_ATTEMPTS, so the retry the
     * scheduler booked can actually run.
     *
     * @return array{inserted:bool,log_id:int,attempts:int,retry?:bool,exhausted?:bool,write_failed?:bool}
     */
    private function record_attempt(array $config, array $context): array {
        global $wpdb;
        $table = $wpdb->prefix . 'thinkrank_email_report_logs';

        $period_start = $context['period_start'] ?: current_time('mysql');
        $period_end   = $context['period_end']   ?: current_time('mysql');
        $recipients   = (array) ($config['recipients'] ?? []);
        $hash         = $this->recipient_hash($recipients);
        $site_id      = get_current_blog_id();

        // The UNIQUE KEY on (site_id, period_start, recipient_hash) is the
        // dedupe gate, so a colliding insert is an expected outcome on a
        // normal tick — not an error. Suppress $wpdb's own error handling
        // for the duration so a routine dedupe doesn't dump SQL and a stack
        // trace into the log (or, under WP_DEBUG_DISPLAY, into cron output).
        $suppressed = $wpdb->suppress_errors(true);
        $rows = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $table,
            [
                'site_id'         => $site_id,
                'period_start'    => $period_start,
                'period_end'      => $period_end,
                'recipient_hash'  => $hash,
                'recipient_count' => count($recipients),
                'frequency_days'  => (int) ($config['frequency_days'] ?? 30),
                'status'          => 'pending',
                'attempts'        => 1,
                'created_at'      => current_time('mysql'),
            ],
            ['%d','%s','%s','%s','%d','%d','%s','%d','%s']
        );
        $last_error = (string) $wpdb->last_error;
        $wpdb->suppress_errors($suppressed);

        if ($rows) {
            return [
                'inserted' => true,
                'log_id'   => (int) $wpdb->insert_id,
                'attempts' => 1,
            ];
        }

        // A failed insert is only a dedupe signal when it failed *because of
        // the unique key*. Anything else — missing table, wrong schema, disk
        // full — must not masquerade as "already sent this period", or every
        // scheduled send would be silently skipped forever with no alert.
        if (stripos($last_error, 'duplicate entry') === false) {
            error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                'ThinkRank email report: could not write the send log — '
                . ($last_error !== '' ? $last_error : 'insert failed with no error reported.')
            );
            return ['inserted' => false, 'log_id' => 0, 'attempts' => 0, 'write_failed' => true];
        }

        return $this->claim_retry($table, $site_id, $period_start, $hash);
    }

    /**
     * A row already exists for this period + recipient set. Decide whether
     * it represents a completed send (skip) or a failed one we may retry.
     *
     * @return array{inserted:bool,log_id:int,attempts:int,retry?:bool,exhausted?:bool}
     */
    private function claim_retry(string $table, int $site_id, string $period_start, string $hash): array {
        global $wpdb;

        $existing = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix.
                "SELECT id, status, attempts FROM {$table} WHERE site_id = %d AND period_start = %s AND recipient_hash = %s",
                $site_id,
                $period_start,
                $hash
            ),
            ARRAY_A
        );

        // No row behind the failed insert — the write itself broke, not a
        // dedupe collision. Treat as "don't send" and leave it to the caller.
        if (!is_array($existing)) {
            return ['inserted' => false, 'log_id' => 0, 'attempts' => 0];
        }

        // Anything that isn't a recorded failure means this period is done
        // (or in flight elsewhere) — the original dedupe behaviour.
        if (($existing['status'] ?? '') !== 'failed') {
            return ['inserted' => false, 'log_id' => (int) $existing['id'], 'attempts' => (int) $existing['attempts']];
        }

        $attempts = (int) ($existing['attempts'] ?? 1);
        if ($attempts >= self::MAX_SEND_ATTEMPTS) {
            return [
                'inserted'  => false,
                'log_id'    => (int) $existing['id'],
                'attempts'  => $attempts,
                'exhausted' => true,
            ];
        }

        // The claim is one conditional UPDATE: it only matches the row while it
        // is still the failure this run read. Two overlapping cron runs both
        // read the same failed row; the first flips it to pending and the
        // second matches nothing, so only one of them sends. Without the
        // condition both claimed it and the report went out twice.
        $claimed = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $table,
            [
                'status'        => 'pending',
                'attempts'      => $attempts + 1,
                'error_message' => null,
            ],
            [
                'id'       => (int) $existing['id'],
                'status'   => 'failed',
                'attempts' => $attempts,
            ],
            ['%s','%d','%s'],
            ['%d','%s','%d']
        );

        if (1 !== (int) $claimed) {
            // Another run claimed it between our read and our write.
            return ['inserted' => false, 'log_id' => (int) $existing['id'], 'attempts' => $attempts];
        }

        $attempts++;

        return [
            'inserted' => true,
            'log_id'   => (int) $existing['id'],
            'attempts' => $attempts,
            'retry'    => true,
        ];
    }

    /**
     * Close out the row inserted by record_attempt() for a period that was
     * deliberately not sent, so it doesn't linger as 'pending'.
     */
    private function mark_log_skipped(array $config, array $context): void {
        global $wpdb;
        $table = $wpdb->prefix . 'thinkrank_email_report_logs';

        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $table,
            [
                'status'        => 'skipped',
                'sent_at'       => null,
                'error_message' => null,
            ],
            [
                'site_id'        => get_current_blog_id(),
                'period_start'   => $context['period_start'] ?: current_time('mysql'),
                'recipient_hash' => $this->recipient_hash((array) $config['recipients']),
            ],
            ['%s','%s','%s'],
            ['%d','%s','%s']
        );
    }

    /**
     * Update the row inserted by record_attempt() with the send outcome.
     */
    private function finalize_log(array $config, array $context, array $result): void {
        global $wpdb;
        $table = $wpdb->prefix . 'thinkrank_email_report_logs';

        $success = !empty($result['success']);
        $status  = $success ? 'sent' : 'failed';
        $error   = $success ? null : ($result['error'] ?? __('Unknown send failure.', 'thinkrank'));

        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $table,
            [
                'status' => $status,
                // Only a real send has a send time. wpdb writes a literal
                // NULL for a null value, which is what a failed row wants.
                'sent_at'       => $success ? current_time('mysql') : null,
                'error_message' => $error,
            ],
            [
                'site_id'        => get_current_blog_id(),
                'period_start'   => $context['period_start'] ?: current_time('mysql'),
                'recipient_hash' => $this->recipient_hash((array) $config['recipients']),
            ],
            ['%s','%s','%s'],
            ['%d','%s','%s']
        );
    }

    /**
     * Stable hash of the recipient list. Lowercased + sorted so reordering
     * doesn't bypass dedupe.
     */
    private function recipient_hash(array $recipients): string {
        $normalized = array_values(array_unique(array_map('strtolower', array_map('trim', $recipients))));
        sort($normalized);
        return hash('sha256', implode(',', $normalized));
    }

    private function compute_next_run(int $frequency_days): string {
        $frequency_days = max(1, $frequency_days);
        return wp_date('Y-m-d H:i:s', strtotime('+' . $frequency_days . ' days'));
    }

    private function compute_retry_run(): string {
        return wp_date('Y-m-d H:i:s', strtotime('+' . self::RETRY_DELAY_HOURS . ' hours'));
    }
}
