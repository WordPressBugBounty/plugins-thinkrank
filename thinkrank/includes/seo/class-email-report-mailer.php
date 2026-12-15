<?php

/**
 * Email Report Mailer
 *
 * The plugin's own sender for the Email Reporting feature: one wp_mail() to
 * the site admin's address, with the fixed subject line. Who receives the
 * report and what the subject says are not settings of this plugin and no
 * filter supplies them (#1827); an add-on that sends differently brings its
 * own Email_Report_Sender_Interface.
 *
 * Responsibilities:
 *  - Build Reply-To/Content-Type headers
 *  - Resolve the subject's tokens
 *  - Return a structured result
 *
 * Not its job:
 *  - Building HTML (that's Email_Report_Renderer)
 *  - Deciding when to send (that's Email_Report_Scheduler)
 *  - Logging to the email_report_logs table (that's Email_Report_Generator)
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

// The interface this class implements. Required here so the class loads
// whichever way it is reached: the manager's boot, the autoloader, a test.
require_once __DIR__ . '/class-email-report-sender-interface.php';

/**
 * Email_Report_Mailer
 *
 * @since 1.9.0
 */
final class Email_Report_Mailer implements Email_Report_Sender_Interface {

    /**
     * The subject line.
     *
     * `%headline%` is the report's own summary — "12,480 Google clicks
     * (+12.4%) in the last 30 days" — supplied by the generator (#742). A
     * subject that carries the number gets opened; a label does not.
     */
    public const DEFAULT_SUBJECT = '%site_title%: %headline%';

    /**
     * The one address this sender mails: the site admin's.
     *
     * @return string[]
     */
    public function recipients(): array {
        $address = sanitize_email(trim((string) get_option('admin_email')));

        return ($address !== '' && is_email($address)) ? [strtolower($address)] : [];
    }

    /**
     * Send a rendered email report to the site admin.
     *
     * @param array  $config Config of this run.
     * @param string $html   Rendered HTML body.
     * @param array  $tokens Tokens to substitute in subject (date, period, …).
     * @return array{success:bool,recipients:array<string,bool>,subject:string,error?:string}
     */
    public function send(array $config, string $html, array $tokens = []): array {
        $recipients = $this->recipients();

        if (empty($recipients)) {
            return [
                'success' => false,
                'recipients' => [],
                'subject' => '',
                'error' => __('No valid recipients configured.', 'thinkrank'),
            ];
        }

        $address = $recipients[0];
        $subject = self::resolve_subject(self::DEFAULT_SUBJECT, $tokens);

        /**
         * Filter the rendered HTML one last time before send.
         *
         * @since 1.9.0
         *
         * @param string $html       Rendered HTML.
         * @param array  $config     Per-site config.
         * @param array  $recipients Final recipient list.
         */
        $html = (string) apply_filters('thinkrank_email_report_html', $html, $config, $recipients);

        $sent = (bool) wp_mail($address, $subject, $html, $this->build_headers($address, $config));

        return [
            'success' => $sent,
            'recipients' => [$address => $sent],
            'subject' => $subject,
        ];
    }

    /**
     * Resolve %token% substitutions in a subject line.
     *
     * Public so a sender an add-on brings resolves the same tokens in its own
     * subject.
     *
     * @param string $template Subject with %tokens%.
     * @param array  $tokens   Tokens of this report.
     * @return string
     */
    public static function resolve_subject(string $template, array $tokens): string {
        if ($template === '') {
            $template = self::DEFAULT_SUBJECT;
        }

        // The subject is plain text, while core stores `blogname` entity-
        // encoded (sanitize_option() runs esc_html on it), so "Tom & Jerry's"
        // arrives as "Tom &amp; Jerry&#039;s". Decode it the way core's own
        // emails do (#1303).
        $defaults = [
            '%site_title%'    => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            '%site_url%'      => (string) home_url(),
            '%date%'          => wp_date(get_option('date_format', 'Y-m-d')),
            '%period%'        => (string) ($tokens['%period%'] ?? ''),
            '%headline%'      => __('SEO performance report', 'thinkrank'),
            '%clicks%'        => '',
            '%clicks_change%' => '',
            '%impressions%'   => '',
            '%period_days%'   => '',
        ];

        $merged = array_merge($defaults, $tokens);

        /**
         * Filter the subject token map.
         *
         * @since 1.9.0
         *
         * @param array  $merged   Token => replacement.
         * @param string $template Subject template, pre-substitution.
         */
        $merged = (array) apply_filters('thinkrank_email_report_subject_tokens', $merged, $template);

        $subject = strtr($template, $merged);

        /**
         * Filter the final subject string after substitution.
         *
         * @since 1.9.0
         *
         * @param string $subject  Resolved subject.
         * @param string $template Original template.
         * @param array  $merged   Token map used.
         */
        return (string) apply_filters('thinkrank_email_report_subject', $subject, $template, $merged);
    }

    /**
     * Build wp_mail headers. Uses the WP admin From identity to keep
     * deliverability sane.
     *
     * @param string $reply_to The address the report goes to.
     * @param array  $config   Config of this run.
     * @return string[]
     */
    private function build_headers(string $reply_to, array $config): array {
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'Reply-To: ' . $reply_to,
        ];

        /**
         * Filter the email headers.
         *
         * @since 1.9.0
         *
         * @param string[] $headers Default headers.
         * @param array    $config  Per-site config.
         */
        $headers = (array) apply_filters('thinkrank_email_report_headers', $headers, $config);

        return array_values(array_filter($headers, 'is_string'));
    }
}
