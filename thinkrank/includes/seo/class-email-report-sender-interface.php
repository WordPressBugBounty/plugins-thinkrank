<?php

/**
 * Email Report Sender Interface
 *
 * What the report generator hands a finished report to.
 *
 * The plugin's own sender, Email_Report_Mailer, mails one address: the site
 * admin's. An add-on that sends the report somewhere else, or differently,
 * implements this with its own code and passes it to
 * Email_Report_Generator::run_report() (#1827). The generator never chooses
 * recipients or a subject itself.
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 2.26.2
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Email_Report_Sender_Interface
 *
 * @since 2.26.2
 */
interface Email_Report_Sender_Interface {

    /**
     * The addresses this sender mails.
     *
     * Read by the generator for the send log, the once-per-period guard and
     * the default footer line. An empty list means there is nobody to send
     * to, and the run is skipped.
     *
     * @return string[]
     */
    public function recipients(): array;

    /**
     * Send a rendered report.
     *
     * @param array  $config Config of this run (period length, recipients, state).
     * @param string $html   Rendered HTML body.
     * @param array  $tokens Subject tokens for this report (period, headline, …).
     * @return array{success:bool,recipients:array<string,bool>,subject:string,error?:string}
     */
    public function send(array $config, string $html, array $tokens = []): array;
}
