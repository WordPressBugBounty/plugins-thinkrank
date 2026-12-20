<?php
/**
 * Get image SEO settings ability.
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
 * Retrieves ThinkRank image SEO settings.
 *
 * Controls automatic alt/title injection and the token-based formats used when
 * generating those attributes, stored via the Image_SEO_Manager SEO manager.
 */
class Get_Image_Seo_Settings extends Ability_Base {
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
		$this->id          = 'thinkrank/get-image-seo-settings';
		$this->label       = __( 'Get ThinkRank Image SEO Settings', 'thinkrank' );
		$this->description = __( 'Retrieve ThinkRank image SEO settings, which control automatic alt/title injection, the token-based formats used to generate them, whether generated alt text is persisted to the Media Library, alt_source: template (built from the file name or title) or ai (the AI provider describes each image, one paid request per image), and acf_alt_pairs: ACF Image field to ACF Text field pairs whose text becomes the alt text of the matching image in the same post when it has none. acf_fields lists the ACF fields a pair can name. Use update-image-seo-settings to change them.', 'thinkrank' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, bool|float|string>
	 */
	public function get_annotations() {
		return [
			'readonly'      => true,
			'destructive'   => false,
			'idempotent'    => true,
			'priority'      => 1.0,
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
				'settings' => [
					'type'       => 'object',
					'properties' => [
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
							'description' => __( 'Where generated alt text comes from: template or ai.', 'thinkrank' ),
						],
						'acf_alt_pairs'       => self::pairs_schema(),
					],
				],
				'acf_fields' => [
					'type'        => 'object',
					'description' => __( 'The ACF fields a pair can name. active is false when ACF is not active; pairs are then kept but not used.', 'thinkrank' ),
					'properties'  => [
						'active'       => [ 'type' => 'boolean' ],
						'image_fields' => self::field_list_schema(),
						'text_fields'  => self::field_list_schema(),
					],
				],
			],
		];
	}

	/**
	 * Schema of the acf_alt_pairs setting.
	 *
	 * @since 2.28.0
	 * @return array<string, mixed>
	 */
	public static function pairs_schema(): array {
		return [
			'type'        => 'array',
			'maxItems'    => Acf_Image_Alt::MAX_PAIRS,
			'description' => __( 'ACF Image field to ACF Text or Text Area field pairs, by ACF field key (field_...). Used while add_missing_alt is on: when an image in a post has no alt text in its markup and it is the image chosen in the pair\'s Image field on that post, the Text field from the same post becomes its alt text. It comes before the Media Library alt and the alt_format. Only top-level fields of field groups are supported, not sub fields of a Group, Repeater or Flexible Content field.', 'thinkrank' ),
			'items'       => [
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => [ 'image_field', 'text_field' ],
				'properties'           => [
					'image_field' => [
						'type'        => 'string',
						'description' => __( 'Key of an ACF Image field, from acf_fields.image_fields.', 'thinkrank' ),
					],
					'text_field'  => [
						'type'        => 'string',
						'description' => __( 'Key of an ACF Text or Text Area field, from acf_fields.text_fields.', 'thinkrank' ),
					],
				],
			],
		];
	}

	/**
	 * Schema of one list of ACF fields.
	 *
	 * @return array<string, mixed>
	 */
	private static function field_list_schema(): array {
		return [
			'type'  => 'array',
			'items' => [
				'type'       => 'object',
				'properties' => [
					'key'   => [ 'type' => 'string' ],
					'label' => [ 'type' => 'string' ],
					'name'  => [ 'type' => 'string' ],
					'group' => [ 'type' => 'string' ],
				],
			],
		];
	}

	/**
	 * Execute ability.
	 *
	 * @param array<string, mixed> $input Ability input payload.
	 * @return array<string, mixed>
	 */
	public function execute( $input ) {
		$mgr = new Image_SEO_Manager();
		$s   = $mgr->get_settings( 'site', null );

		$out = [];
		foreach ( self::BOOL_KEYS as $key ) {
			$out[ $key ] = (bool) ( $s[ $key ] ?? false );
		}
		foreach ( self::STRING_KEYS as $key ) {
			$out[ $key ] = (string) ( $s[ $key ] ?? '' );
		}

		$source            = (string) ( $s['alt_source'] ?? 'template' );
		$out['alt_source'] = in_array( $source, Image_SEO_Manager::ALT_SOURCES, true ) ? $source : 'template';

		$out['acf_alt_pairs'] = Acf_Image_Alt::normalize_pairs( $s['acf_alt_pairs'] ?? [] );

		return [
			'settings'   => $out,
			'acf_fields' => Acf_Image_Alt::available_fields(),
		];
	}
}
