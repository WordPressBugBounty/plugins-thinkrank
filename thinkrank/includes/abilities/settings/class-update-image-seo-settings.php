<?php
/**
 * Update image SEO settings ability.
 *
 * @package ThinkRank\Abilities\Settings
 */

declare(strict_types=1);

namespace ThinkRank\Abilities\Settings;

use ThinkRank\Abilities\Ability_Base;
use ThinkRank\SEO\Acf_Image_Alt;
use ThinkRank\SEO\Image_SEO_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Updates ThinkRank image SEO settings.
 *
 * Controls automatic alt/title injection and the token-based formats used when
 * generating those attributes, persisted through the Image_SEO_Manager.
 */
class Update_Image_Seo_Settings extends Ability_Base {
	/**
	 * Boolean-typed image SEO keys.
	 */
	private const BOOL_KEYS = [
		'add_missing_alt',
		'add_missing_title',
		'save_alt_to_media',
		'auto_fill_on_upload',
		'media_alt_overwrite',
		'media_ai_caption',
		'media_ai_description',
	];

	/**
	 * String-typed image SEO keys.
	 */
	private const STRING_KEYS = [
		'alt_format',
		'title_format',
	];

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'thinkrank/update-image-seo-settings';
		$this->label       = __( 'Update ThinkRank Image SEO Settings', 'thinkrank' );
		$this->description = __( 'Update ThinkRank image SEO settings, which control automatic alt/title injection, the token-based formats used to generate them, and whether generated alt text is persisted to the Media Library, and alt_source. Setting alt_source to ai makes every later alt text fill (fill-missing-alt-text, the analyzer fix, auto-fill on upload) send each image to the AI provider, which costs money per image: ask the user before switching it on, and check get-ai-budget. Switching to ai is refused while no AI provider that can read images is set up, or while AI is paused. media_ai_caption and media_ai_description make those AI fills also write the image caption and description; themes print the caption on the page, so ask the user first. acf_alt_pairs replaces the whole list of ACF Image field to ACF Text field pairs (pass [] to remove them all); keys must come from acf_fields in get-image-seo-settings. Read the current values with get-image-seo-settings first; only the keys you pass are changed, and settings in the result is what was stored.', 'thinkrank' );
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
					'description' => __( 'Image SEO settings to update.', 'thinkrank' ),
					'properties'  => [
						'add_missing_alt'     => [ 'type' => 'boolean' ],
						'alt_format'          => [ 'type' => 'string' ],
						'add_missing_title'   => [ 'type' => 'boolean' ],
						'title_format'        => [ 'type' => 'string' ],
						'save_alt_to_media'   => [ 'type' => 'boolean' ],
						'auto_fill_on_upload' => [ 'type' => 'boolean' ],
						'media_alt_overwrite' => [ 'type' => 'boolean' ],
						'media_ai_caption'    => [
							'type'        => 'boolean',
							'description' => __( 'With alt_source ai, Media Library fills (fill-missing-alt-text and fill on upload) also write the image caption from the same AI request. Empty captions only, unless media_alt_overwrite is on.', 'thinkrank' ),
						],
						'media_ai_description' => [
							'type'        => 'boolean',
							'description' => __( 'With alt_source ai, Media Library fills also write the image description from the same AI request. Empty descriptions only, unless media_alt_overwrite is on.', 'thinkrank' ),
						],
						'alt_source'          => [
							'type'        => 'string',
							'enum'        => Image_SEO_Manager::ALT_SOURCES,
							'description' => __( 'template builds alt text from the file name or title; ai has the AI provider describe each image, one paid request per image.', 'thinkrank' ),
						],
						'acf_alt_pairs'       => Get_Image_Seo_Settings::pairs_schema(),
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
				'success'  => [ 'type' => 'boolean' ],
				'message'  => [ 'type' => 'string' ],
				'settings' => ( new Get_Image_Seo_Settings() )->get_output_schema()['properties']['settings'] + [
					'description' => __( 'The settings as stored after the save, read back the same way get-image-seo-settings reads them.', 'thinkrank' ),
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
		$settings = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : [];

		if ( empty( $settings ) ) {
			return new \WP_Error(
				'thinkrank_missing_image_seo_settings_payload',
				__( 'An image SEO settings payload is required.', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		$mgr    = new Image_SEO_Manager();
		$merged = $mgr->get_settings( 'site', null );
		$found  = false;

		foreach ( self::BOOL_KEYS as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$merged[ $key ] = (bool) $settings[ $key ];
				$found          = true;
			}
		}
		foreach ( self::STRING_KEYS as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$merged[ $key ] = sanitize_text_field( (string) $settings[ $key ] );
				$found          = true;
			}
		}

		if ( array_key_exists( 'alt_source', $settings ) ) {
			$source = (string) $settings['alt_source'];

			if ( ! in_array( $source, Image_SEO_Manager::ALT_SOURCES, true ) ) {
				return new \WP_Error(
					'thinkrank_invalid_alt_source',
					sprintf(
						/* translators: %s: accepted values. */
						__( 'alt_source must be one of: %s.', 'thinkrank' ),
						implode( ', ', Image_SEO_Manager::ALT_SOURCES )
					),
					[ 'status' => 400 ]
				);
			}

			$unavailable = $mgr->ai_alt_source_save_error( [ 'alt_source' => $source ] );
			if ( null !== $unavailable ) {
				return new \WP_Error( 'thinkrank_ai_alt_unavailable', $unavailable, [ 'status' => 400 ] );
			}

			$merged['alt_source'] = $source;
			$found                = true;
		}

		if ( array_key_exists( 'acf_alt_pairs', $settings ) ) {
			if ( ! is_array( $settings['acf_alt_pairs'] ) ) {
				return new \WP_Error(
					'thinkrank_invalid_acf_alt_pairs',
					__( 'acf_alt_pairs must be a list of { image_field, text_field } objects.', 'thinkrank' ),
					[ 'status' => 400 ]
				);
			}

			$pairs = Acf_Image_Alt::normalize_pairs( $settings['acf_alt_pairs'] );
			if ( count( $pairs ) !== count( $settings['acf_alt_pairs'] ) ) {
				return new \WP_Error(
					'thinkrank_invalid_acf_alt_pairs',
					sprintf(
						/* translators: %d: most pairs allowed. */
						__( 'Every acf_alt_pairs row needs an image_field and a text_field ACF field key (field_...), each pair once, at most %d pairs.', 'thinkrank' ),
						Acf_Image_Alt::MAX_PAIRS
					),
					[ 'status' => 400 ]
				);
			}

			// Checked only while ACF is active: without it the fields cannot
			// be listed, and the pairs are kept for when it is back.
			$unknown = Acf_Image_Alt::unknown_keys( $pairs );
			if ( [] !== $unknown ) {
				return new \WP_Error(
					'thinkrank_unknown_acf_field',
					sprintf(
						/* translators: %s: comma-separated ACF field keys. */
						__( 'These keys are not an ACF Image field (image_field) or an ACF Text or Text Area field (text_field) of a field group: %s. Read acf_fields from get-image-seo-settings.', 'thinkrank' ),
						implode( ', ', $unknown )
					),
					[ 'status' => 400 ]
				);
			}

			$merged['acf_alt_pairs'] = $pairs;
			$found                   = true;
		}

		if ( ! $found ) {
			return new \WP_Error(
				'thinkrank_no_valid_image_seo_setting_keys',
				__( 'No valid image SEO setting keys were provided.', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! $mgr->save_settings( 'site', null, $merged ) ) {
			return self::settings_save_failed( __( 'Failed to update image SEO settings.', 'thinkrank' ), $mgr->get_last_save_error(), $mgr->get_last_save_error_code() );
		}

		// What was stored, not what was sent: a value the save reduces away
		// is otherwise reported as saved (CLAUDE.md, pitfall 7).
		return [
			'success'  => true,
			'message'  => __( 'Image SEO settings updated.', 'thinkrank' ),
			'settings' => ( new Get_Image_Seo_Settings() )->execute( [] )['settings'],
		];
	}
}
