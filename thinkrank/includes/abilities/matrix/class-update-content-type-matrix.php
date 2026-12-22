<?php
/**
 * Update content type matrix ability.
 *
 * @package ThinkRank\Abilities\Matrix
 */

declare(strict_types=1);

namespace ThinkRank\Abilities\Matrix;

use ThinkRank\Abilities\Ability_Base;
use ThinkRank\SEO\Content_Type_Settings;
use ThinkRank\SEO\Content_Type_Robots_State;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Writes one entity's row of the per-content-type SEO feature matrix.
 *
 * Mirrors `POST /thinkrank/v1/global-seo/matrix`, which takes one entity at a
 * time. Only the features sent are changed.
 *
 * Two things a caller has to get right, both enforced here rather than left to
 * fail quietly:
 *
 * - The entity key is not guessable. A post type is its bare slug, everything
 *   else is prefixed (`taxonomy:category`, `archive:author`, `special:404`). An
 *   unknown key is refused with the valid ones named, instead of writing a row
 *   nothing reads.
 * - A feature the entity does not expose is dropped by the endpoint. Sending
 *   `schema_enabled` for `special:search` would otherwise report success while
 *   storing nothing, so it is refused up front.
 */
class Update_Content_Type_Matrix extends Ability_Base {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'thinkrank/update-content-type-matrix';
		$this->label       = __( 'Update ThinkRank Content Type Matrix', 'thinkrank' );
		$this->description = __( 'Set SEO features for one discovered content type, each "inherit", "on" or "off", plus noindex and sitemap inclusion, for a post type with an archive its archive-only noindex, and for a taxonomy its default title and meta description templates. For an exactly restorable robots change, send robots_state and expected_robots_state from a fresh get-content-type-matrix read, with no other change fields. This preserves inactive directives and can restore inherited mode. Omitted keys in robots_state remove those stored keys; null read state is not editable through this contract.', 'thinkrank' );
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
			'idempotent'    => true,
			'priority'      => 0.8,
			'openWorldHint' => false,
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, mixed>
	 */
	public function get_input_schema() {
		$properties = [
			'entity' => [
				'type'        => 'string',
				'description' => __( 'Entity key from get-content-type-matrix, e.g. "post", "taxonomy:category", "archive:author", "special:404".', 'thinkrank' ),
			],
		];

		foreach ( Content_Type_Settings::FEATURES as $feature ) {
			$properties[ $feature ] = [
				'type' => 'string',
				'enum' => Content_Type_Settings::STATES,
			];
		}

		$properties['noindex']         = [
			'type'        => 'boolean',
			'description' => __( 'Whether this entity is noindexed. Search results and the 404 page are noindexed by default.', 'thinkrank' ),
		];
		$properties['archive_noindex'] = [
			'type'        => 'boolean',
			'description' => __( 'Post types with an archive only (has_archive in get-content-type-matrix). Whether the post type archive is noindexed and left out of the sitemap while the items keep their own robots.', 'thinkrank' ),
		];
		$properties['sitemap_include'] = [
			'type'        => 'boolean',
			'description' => __( 'Whether this entity belongs in the XML sitemap. Only accepted for entities the sitemap generator emits.', 'thinkrank' ),
		];
		// phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment,WordPress.WP.I18n.UnorderedPlaceholdersText -- %term_title% and the rest are template variable names, not printf placeholders.
		$tokens = __( 'Variables: %term_title% (alias %term% or %title%), %term_description%, %taxonomy_name%, %parent_term%, %count%, %site_title% (alias %sitename%), %site_description%, %sep%, %customfield(key)%. %taxonomy(slug)% names terms assigned to a post, so it is empty on a term archive.', 'thinkrank' );
		$properties['title_template']       = [
			'type'        => 'string',
			'description' => __( 'Taxonomy entities only. Default title template for every term of the taxonomy that has no SEO title of its own, ahead of the Site Identity Category, Tag and Archive Title formats. An empty string removes it.', 'thinkrank' ) . ' ' . $tokens,
		];
		$properties['description_template'] = [
			'type'        => 'string',
			'description' => __( 'Taxonomy entities only. Default meta description template for every term of the taxonomy that has no SEO description of its own, ahead of the term\'s WordPress description. An empty string removes it.', 'thinkrank' ) . ' ' . $tokens,
		];
		$properties['robots_state'] = Content_Type_Robots_State::schema();
		$properties['expected_robots_state'] = [
			'type' => 'string', 'pattern' => '^[a-f0-9]{64}$',
			'description' => __( 'robots_state_fingerprint from the same row read. Required with robots_state; stale values are refused before saving.', 'thinkrank' ),
		];

		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => [ 'entity' ],
			'properties'           => $properties,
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
				'entity'  => [ 'type' => 'string' ],
				'data'    => [
					'type'                 => 'object',
					'additionalProperties' => true,
					'description'          => __( 'The entity as stored after the write: resolved feature values, robots directives, sitemap inclusion and, for a taxonomy, its templates.', 'thinkrank' ),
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
		if ( ! $this->permission_callback() ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot change these settings.', 'thinkrank' ), [ 'status' => 403 ] );
		}
		$input  = (array) $input;
		$entity = (string) ( $input['entity'] ?? '' );

		$descriptor = null;
		$keys       = [];

		foreach ( Content_Type_Settings::get_entities() as $candidate ) {
			$keys[] = $candidate['key'];
			if ( $candidate['key'] === $entity ) {
				$descriptor = $candidate;
			}
		}

		if ( null === $descriptor ) {
			return new \WP_Error(
				'thinkrank_unknown_entity',
				sprintf(
					/* translators: 1: the entity key that was sent. 2: comma-separated list of valid keys. */
					__( 'Unknown entity "%1$s". Valid keys on this site: %2$s.', 'thinkrank' ),
					$entity,
					implode( ', ', $keys )
				),
				[ 'status' => 400 ]
			);
		}

		$settings = [];

		if ( array_key_exists( 'robots_state', $input ) || array_key_exists( 'expected_robots_state', $input ) ) {
			if ( count( $input ) !== 3 || ! array_key_exists( 'robots_state', $input ) || ! is_string( $input['expected_robots_state'] ?? null ) || null === Content_Type_Robots_State::validate( $input['robots_state'] ) ) {
				return new \WP_Error( 'thinkrank_robots_invalid_state', __( 'Send the entity, exact robots_state and its expected_robots_state fingerprint without other change fields.', 'thinkrank' ), [ 'status' => 400 ] );
			}
			$settings = [ 'robots_state' => $input['robots_state'], 'expected_robots_state' => $input['expected_robots_state'] ];
		}

		foreach ( Content_Type_Settings::FEATURES as $feature ) {
			if ( ! array_key_exists( $feature, $input ) ) {
				continue;
			}

			// The endpoint drops a feature this entity does not expose. Silently
			// accepting it would report a success that stored nothing.
			if ( ! in_array( $feature, (array) $descriptor['features'], true ) ) {
				return new \WP_Error(
					'thinkrank_feature_not_available',
					sprintf(
						/* translators: 1: feature key. 2: entity key. */
						__( '"%1$s" is not available for "%2$s".', 'thinkrank' ),
						$feature,
						$entity
					),
					[ 'status' => 400 ]
				);
			}

			$settings[ $feature ] = (string) $input[ $feature ];
		}

		if ( array_key_exists( 'noindex', $input ) ) {
			$noindex  = (bool) $input['noindex'];
			$resolved = Content_Type_Settings::resolve_robots_meta( $entity );

			// index and noindex are one decision stored as two booleans; writing
			// only half leaves the pair saying two different things.
			$resolved['noindex'] = $noindex;
			$resolved['index']   = ! $noindex;

			$settings['robots_meta_enabled'] = true;
			$settings['robots_meta']         = $resolved;
		}

		foreach ( [ 'title_template', 'description_template' ] as $template_key ) {
			if ( ! array_key_exists( $template_key, $input ) ) {
				continue;
			}

			// Only a taxonomy row has templates. The endpoint would drop one
			// sent for another entity and still report success.
			if ( 'taxonomy' !== ( $descriptor['group'] ?? '' ) ) {
				return new \WP_Error(
					'thinkrank_templates_not_available',
					sprintf(
						/* translators: 1: field name. 2: entity key. */
						__( '"%1$s" is only available for taxonomy entities, not "%2$s". A post type\'s templates are set with update-global-settings.', 'thinkrank' ),
						$template_key,
						$entity
					),
					[ 'status' => 400 ]
				);
			}

			$settings[ $template_key ] = (string) $input[ $template_key ];
		}

		if ( array_key_exists( 'archive_noindex', $input ) ) {
			// The endpoint stores it only on a post type with an archive of its
			// own; accepting it elsewhere would report a success that stored nothing.
			if ( empty( $descriptor['has_archive'] ) ) {
				return new \WP_Error(
					'thinkrank_archive_noindex_not_available',
					sprintf(
						/* translators: %s: entity key. */
						__( '"%s" has no post type archive of its own, so archive_noindex cannot be set.', 'thinkrank' ),
						$entity
					),
					[ 'status' => 400 ]
				);
			}

			$settings['archive_noindex'] = (bool) $input['archive_noindex'];
		}

		if ( array_key_exists( 'sitemap_include', $input ) ) {
			if ( empty( $descriptor['supports_sitemap'] ) ) {
				return new \WP_Error(
					'thinkrank_sitemap_not_supported',
					sprintf(
						/* translators: %s: entity key. */
						__( '"%s" is not emitted in the sitemap, so its inclusion cannot be set.', 'thinkrank' ),
						$entity
					),
					[ 'status' => 400 ]
				);
			}

			$settings['sitemap_include'] = (bool) $input['sitemap_include'];
		}

		if ( ! $settings ) {
			return new \WP_Error(
				'thinkrank_no_settings_provided',
				__( 'Provide at least one feature, noindex, archive_noindex, sitemap_include or template to change.', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		$request = new \WP_REST_Request( 'POST', '/thinkrank/v1/global-seo/matrix' );
		$request->set_param( 'entity', $entity );
		$request->set_param( 'settings', $settings );

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		$data = $response->get_data();

		return [
			'success' => true,
			'entity'  => $entity,
			'data'    => $data['data'] ?? [],
		];
	}
}
