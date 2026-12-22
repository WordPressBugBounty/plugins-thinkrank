<?php
/**
 * Send test email report ability.
 *
 * @package ThinkRank\Abilities\Settings
 */

declare(strict_types=1);

namespace ThinkRank\Abilities\Settings;

use ThinkRank\Abilities\Ability_Base;
use ThinkRank\SEO\Email_Report_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Sends an immediate one-off test of the ThinkRank Email Report.
 *
 * Mirrors `POST /thinkrank/v1/email-report/test-send`: builds the report and
 * emails it right now, without touching the schedule. The free report is
 * fixed (#1827): it goes to the site admin address with every section. With
 * ThinkRank Pro the test uses Pro's recipients, sections and branding. It
 * sends even while the scheduled report is switched off. This actually
 * delivers an email, so it is a non-idempotent, side-effecting action.
 */
class Send_Email_Report_Test extends Ability_Base {
	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'thinkrank/send-email-report-test';
		$this->label       = __( 'Send ThinkRank Test Email Report', 'thinkrank' );
		$this->description = __( 'Send a one-off test of the ThinkRank SEO email report now. Without ThinkRank Pro it goes to the site admin email address with every section; with Pro it uses the recipients, sections and branding set in ThinkRank Pro. Sends even while update-email-report-settings has the scheduled report switched off, and does not change the schedule. get-email-report-settings shows who receives it.', 'thinkrank' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, bool|float|string>
	 */
	public function get_annotations() {
		return [
			'readonly'      => false,
			'destructive'   => false,
			'idempotent'    => false,
			'priority'      => 2.0,
			'openWorldHint' => false,
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, mixed>
	 */
	public function get_input_schema() {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => self::empty_properties(),
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, mixed>
	 */
	public function get_output_schema() {
		return [
			'type'       => 'object',
			'properties' => [
				'success' => [ 'type' => 'boolean' ],
				'message' => [ 'type' => 'string' ],
				'result'  => [
					'type'                 => 'object',
					'description'          => __( 'Raw generator result: send status, error or skip reason, and not_connected (true when the test went out as the "connect Search Console" email because Google Search Console is not connected).', 'thinkrank' ),
					'additionalProperties' => true,
				],
			],
		];
	}

	/**
	 * Execute ability.
	 *
	 * @param array<string, mixed> $input Ability input payload.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function execute( $input ) {
		$manager = $this->resolve_manager();

		if ( ! $manager instanceof Email_Report_Manager ) {
			return new \WP_Error(
				'thinkrank_email_report_unavailable',
				__( 'Email Report Manager is unavailable.', 'thinkrank' ),
				[ 'status' => 500 ]
			);
		}

		$result  = $manager->generator()->generate_test();
		$success = ! empty( $result['success'] );

		if ( ! $success ) {
			$message = isset( $result['error'] ) && is_string( $result['error'] )
				? (string) $result['error']
				: __( 'The test report could not be sent.', 'thinkrank' );

			return new \WP_Error(
				'thinkrank_email_report_test_send_failed',
				$message,
				[
					'status' => 400,
					'result' => $result,
				]
			);
		}

		return [
			'success' => true,
			'message' => ! empty( $result['not_connected'] )
				? __( 'Test email sent. Google Search Console is not connected, so it explains how to connect rather than showing a report; scheduled reports are paused until then.', 'thinkrank' )
				: __( 'Test email report sent.', 'thinkrank' ),
			'result'  => $result,
		];
	}

	/**
	 * Resolve the shared Email_Report_Manager from the plugin container.
	 *
	 * @return Email_Report_Manager|null
	 */
	private function resolve_manager() {
		if ( ! function_exists( 'thinkrank' ) ) {
			return null;
		}

		$component = thinkrank()->get_component( 'email_report' );

		return $component instanceof Email_Report_Manager ? $component : null;
	}
}
