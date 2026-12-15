<?php
/**
 * Update robots meta settings ability.
 *
 * @package ThinkRank\Abilities\Settings
 */

declare(strict_types=1);

namespace ThinkRank\Abilities\Settings;

use ThinkRank\Abilities\Ability_Base;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Updates ThinkRank site-wide default robots meta settings.
 *
 * These flags form the base robots meta directives applied to the whole site,
 * before any post-type or per-post overrides.
 */
class Update_Robots_Meta_Settings extends Ability_Base {
	/**
	 * Option name that stores the global robots meta settings.
	 */
	private const OPTION = 'thinkrank_global_robot_meta_settings';

	/**
	 * Default robots meta directives.
	 */
	private const DEFAULTS = [
		'index'        => true,
		'noindex'      => false,
		'nofollow'     => false,
		'noarchive'    => false,
		'noimageindex' => false,
		'nosnippet'    => false,
	];

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'thinkrank/update-robots-meta-settings';
		$this->label       = __( 'Update ThinkRank Robots Meta Settings', 'thinkrank' );
		$this->description = __( 'Update ThinkRank site-wide default robots meta directives (index, noindex, nofollow, noarchive, noimageindex, nosnippet). Read the current values with get-robots-meta-settings first.', 'thinkrank' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, bool|float|string>
	 */
	public function get_annotations() {
		return [
			'readonly'      => false,
			// Settings writes are recoverable: the matching get-* ability reads
			// the previous value, so nothing is lost that cannot be put back.
			// `destructive` is reserved for calls that lose data or reach
			// outside the site, and marking routine configuration with it made
			// MCP clients demand a human approval for every save — which users
			// reported as a permission bug, because the client's refusal reads
			// as "No approval received" (#675).
			'destructive'   => false,
			'idempotent'    => true,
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
			'properties'           => [
				'settings' => [
					'type'        => 'object',
					'description' => __( 'Robots meta directives to update.', 'thinkrank' ),
					'properties'  => [
						'index'        => [ 'type' => 'boolean' ],
						'noindex'      => [ 'type' => 'boolean' ],
						'nofollow'     => [ 'type' => 'boolean' ],
						'noarchive'    => [ 'type' => 'boolean' ],
						'noimageindex' => [ 'type' => 'boolean' ],
						'nosnippet'    => [ 'type' => 'boolean' ],
					],
				],
			],
			'required'             => [ 'settings' ],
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
		$settings = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : [];

		if ( empty( $settings ) ) {
			return new \WP_Error(
				'thinkrank_missing_robots_meta_settings_payload',
				__( 'A robots meta settings payload is required.', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		$stored = wp_parse_args( (array) get_option( self::OPTION, [] ), self::DEFAULTS );
		$patch  = [];

		foreach ( array_keys( self::DEFAULTS ) as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$patch[ $key ] = (bool) $settings[ $key ];
			}
		}

		if ( empty( $patch ) ) {
			return new \WP_Error(
				'thinkrank_no_valid_robots_meta_setting_keys',
				__( 'No valid robots meta setting keys were provided.', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		// Index and No Index are one choice: the flag sent decides the pair, as
		// on the Global Robots Meta screen, so both are never stored on (#1820).
		$merged = \ThinkRank\SEO\Robots_Flags::apply_patch( $stored, $patch );

		// update_option() answers false both when the value is already stored
		// and when the write failed; only the second is a failure.
		$changed = update_option( self::OPTION, $merged );

		if ( ! $changed && get_option( self::OPTION ) !== $merged ) {
			return self::settings_save_failed( __( 'Failed to update robots meta settings.', 'thinkrank' ) );
		}

		return [
			'success' => true,
			'message' => $changed
				? __( 'Robots meta settings updated.', 'thinkrank' )
				: __( 'Robots meta settings were unchanged.', 'thinkrank' ),
		];
	}
}
