<?php
/**
 * Email Report Config
 *
 * Persistence layer for the per-site Email Reporting state. Stores a single
 * associative array under the `thinkrank_email_report_config` option.
 *
 * The free report is fixed: every 30 days, to the site admin email, with every
 * section. What is stored is only whether it is on and when it last and next
 * runs. ThinkRank Pro owns the schedule, recipient and branding settings and
 * supplies them through the `thinkrank_email_report_config` filter (#673).
 *
 * Keys a save does not own are left in the stored array untouched, so values an
 * earlier release wrote there (recipients, branding) survive for Pro to pick up.
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 1.9.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Email_Report_Config
 *
 * @since 1.9.0
 */
final class Email_Report_Config {

    private const OPTION_KEY = 'thinkrank_email_report_config';

    /**
     * Days between reports when nothing filters the schedule.
     */
    public const FREQUENCY_DAYS = 30;

    /**
     * Load the procedural defaults file, which lives outside the autoloader.
     */
    private function load_defaults_file(): void {
        if (!function_exists('thinkrank_get_default_email_report_config')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/config/email-report-settings-config.php';
        }
    }

    /**
     * The stored option, as an array.
     */
    private function stored(): array {
        $stored = get_option(self::OPTION_KEY, []);

        return is_array($stored) ? $stored : [];
    }

    /**
     * The resolved config every consumer reads.
     *
     * @return array{enabled: bool, frequency_days: int, recipients: string[], sections_enabled: string[], next_scheduled_at: ?string, last_sent_at: ?string, last_skip: ?array}
     */
    public function get(): array {
        $this->load_defaults_file();

        $stored = $this->stored();
        $state  = [
            'enabled'           => !empty($stored['enabled']),
            'next_scheduled_at' => $stored['next_scheduled_at'] ?? null,
            'last_sent_at'      => $stored['last_sent_at'] ?? null,
            // Why the last scheduled run sent nothing, or null. Read by the
            // panel so a paused report is never mistaken for a healthy one.
            'last_skip'         => is_array($stored['last_skip'] ?? null) ? $stored['last_skip'] : null,
        ];

        $report = [
            'frequency_days'   => self::FREQUENCY_DAYS,
            'recipients'       => [(string) get_option('admin_email')],
            'sections_enabled' => array_keys(thinkrank_get_email_report_default_sections()),
        ];

        // The report is fixed: nothing here is a setting, and no filter
        // changes it (#1827). An add-on that sends a different report runs
        // its own schedule and its own sender through
        // Email_Report_Generator::run_report(); it does not change this one.
        return array_merge(
            [
                'frequency_days'   => self::FREQUENCY_DAYS,
                'recipients'       => $this->normalize_recipients($report['recipients']),
                'sections_enabled' => $this->normalize_section_keys($report['sections_enabled']),
            ],
            $state
        );
    }

    /**
     * The config as the admin screens and abilities show it.
     *
     * Display only: the scheduler, generator and mailer read get(), never
     * this. An add-on that sends the report itself (its own schedule and
     * sender) says here what it sends, so the status card does not describe
     * a report nobody receives.
     *
     * @return array
     */
    public function describe(): array {
        $config = $this->get();

        /**
         * Filter the description of the report shown in the admin.
         *
         * Changes what is displayed, never what is sent.
         *
         * @since 2.26.2
         *
         * @param array $config The resolved config.
         */
        $described = apply_filters('thinkrank_email_report_description', $config);

        return is_array($described) ? array_merge($config, array_intersect_key($described, ['frequency_days' => 1, 'recipients' => 1, 'sections_enabled' => 1])) : $config;
    }

    /**
     * Save the on/off switch. Returns the resolved config after the write.
     *
     * The first enable seeds `next_scheduled_at` so the UI shows a real "Next
     * report" date immediately. The scheduler still re-seeds on its first tick
     * for any other path that flips enable on.
     */
    public function save(array $input): array {
        $this->load_defaults_file();

        $stored = $this->stored() + thinkrank_get_default_email_report_config();

        if (array_key_exists('enabled', $input)) {
            $stored['enabled'] = (bool) filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        if ($stored['enabled'] && empty($stored['next_scheduled_at'])) {
            $next = strtotime('+' . self::FREQUENCY_DAYS . ' days');

            $stored['next_scheduled_at'] = wp_date('Y-m-d H:i:s', max($next ?: time(), time()));
        }

        update_option(self::OPTION_KEY, $stored, false);

        $config = $this->get();

        /**
         * Fires after Email Report config is saved.
         *
         * @since 1.9.0
         *
         * @param array $config The resolved config.
         */
        do_action('thinkrank_email_report_settings_saved', $config);

        return $config;
    }

    /**
     * Note why a scheduled run sent nothing (#742).
     *
     * `search_console_not_connected` leaves the schedule alone so the next
     * hourly tick tries again; `no_data` is recorded by the generator after
     * it has already pushed the schedule out a period. Either way the panel
     * shows the reason and when it was last seen.
     *
     * `fetch_failed` (#912) is recorded by the generator when Search Console
     * answered with an error; it carries the API's message so the panel can
     * say what went wrong, and the schedule was moved to a retry.
     *
     * @param string $reason  Machine-readable reason.
     * @param string $message Optional plain-text detail, e.g. the API error.
     */
    public function record_skip(string $reason, string $message = ''): void {
        $stored = $this->stored();
        $stored['last_skip'] = [
            'reason' => sanitize_key($reason),
            'at'     => current_time('mysql'),
        ];
        if ($message !== '') {
            $stored['last_skip']['message'] = sanitize_text_field($message);
        }
        update_option(self::OPTION_KEY, $stored, false);
    }

    /**
     * A report went out — whatever paused it earlier no longer applies.
     */
    public function clear_skip(): void {
        $stored = $this->stored();
        if (!array_key_exists('last_skip', $stored)) {
            return;
        }
        unset($stored['last_skip']);
        update_option(self::OPTION_KEY, $stored, false);
    }

    /**
     * Update only the schedule timestamps. Called from the scheduler after
     * a send.
     */
    public function update_schedule(?string $last_sent_at, ?string $next_scheduled_at): array {
        $stored = $this->stored();
        $stored['last_sent_at']      = $last_sent_at;
        $stored['next_scheduled_at'] = $next_scheduled_at;
        update_option(self::OPTION_KEY, $stored, false);

        return $this->get();
    }

    /**
     * Normalize a recipient list that might arrive as a string
     * ("a@x.com, b@x.com") or as an array.
     *
     * @param mixed $raw
     * @return string[]
     */
    private function normalize_recipients($raw): array {
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $emails = [];
        foreach ($raw as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $candidate = sanitize_email(trim($candidate));
            if ($candidate !== '' && is_email($candidate)) {
                $emails[] = strtolower($candidate);
            }
        }
        return array_values(array_unique($emails));
    }

    /**
     * Keep known section keys, in the order given.
     *
     * @param mixed $raw
     * @return string[]
     */
    private function normalize_section_keys($raw): array {
        if (!is_array($raw)) {
            return [];
        }
        $allowed = array_unique(array_merge(
            array_keys(thinkrank_get_email_report_default_sections()),
            (array) apply_filters('thinkrank_email_report_section_keys', [])
        ));
        $clean = [];
        foreach ($raw as $key) {
            if (!is_string($key)) {
                continue;
            }
            $key = sanitize_key($key);
            if (in_array($key, $allowed, true)) {
                $clean[] = $key;
            }
        }
        return array_values(array_unique($clean));
    }
}
