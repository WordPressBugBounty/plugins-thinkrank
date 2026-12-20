<?php
/**
 * Run SEO import ability.
 *
 * @package ThinkRank\Abilities\Import
 */

declare(strict_types=1);

namespace ThinkRank\Abilities\Import;

use ThinkRank\Abilities\Ability_Base;
use ThinkRank\Admin\Importers\AIOSEO_Exporter;
use ThinkRank\Admin\Importers\Rankmath_Exporter;
use ThinkRank\Admin\Importers\SEOPress_Exporter;
use ThinkRank\Admin\Importers\Snapshot_Migrator;
use ThinkRank\Admin\Importers\Slim_SEO_Exporter;
use ThinkRank\Admin\Importers\SureRank_Exporter;
use ThinkRank\Admin\Importers\Squirrly_Exporter;
use ThinkRank\Admin\Importers\Yoast_Exporter;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Runs a full SEO data import from another plugin into ThinkRank.
 *
 * Composes the two-phase pipeline the REST controller exposes as separate
 * endpoints: it exports the chosen source (Yoast/RankMath/SEOPress/AIOSEO) into
 * a snapshot, then migrates that snapshot into ThinkRank's `_thinkrank_*`
 * metadata. Existing ThinkRank values are never overwritten. Source-plugin data
 * is left intact (no cleanup); reports aggregate counters, not per-item rows.
 *
 * One step is not metadata: `content_blocks` rewrites Rank Math FAQ / HowTo
 * blocks inside `post_content` into ThinkRank blocks (#777). The description
 * says so, and `types` lets a caller leave it out.
 */
class Run_Seo_Import extends Ability_Base {
	/**
	 * Source plugins that can be imported.
	 *
	 * @var string[]
	 */
	private const ALLOWED_PLUGINS = [ 'yoast', 'rankmath', 'seopress', 'aioseo', 'squirrly', 'slimseo', 'surerank' ];

	/**
	 * Data types processed, in pipeline order.
	 *
	 * @var string[]
	 */
	private const TYPES = [ 'postmeta', 'termmeta', 'usermeta', 'redirections', 'content_blocks', 'settings' ];

	/**
	 * Safety cap on chunk iterations per type (avoids runaway loops).
	 */
	private const MAX_PAGES = 1000;

	/**
	 * Most entries kept in each sample list of the result (kept values,
	 * refusals), matching the Migration screen.
	 */
	private const SAMPLE_LIMIT = 10;

	/**
	 * Most posts with staged schema the result names, matching the Migration
	 * screen's STAGED_POSTS_LIMIT.
	 */
	private const STAGED_POSTS_LIMIT = 20;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id          = 'thinkrank/run-seo-import';
		$this->label       = __( 'Run SEO Data Import', 'thinkrank' );
		$this->description = __( 'Import SEO data from another plugin (Yoast, RankMath, SEOPress, AIOSEO, Squirrly, Slim SEO, or SureRank) into ThinkRank. Exports the source to a snapshot then migrates it; existing ThinkRank values are never overwritten and the source plugin\'s own meta and settings are left intact. The content_blocks type (RankMath only) edits post content: it rewrites RankMath FAQ and HowTo blocks into ThinkRank blocks. Each converted post gets a revision, or a restorable backup where revisions are disabled. Pass types to limit the run, for example to leave content_blocks out. Posts with malformed block markup are left unchanged and listed in errors. Returns aggregate export/migration counters, plus what was not carried over: kept counts records whose existing ThinkRank value was kept over a different source value (kept_sample names some), settings_notices lists source behaviours that were not imported or need a manual step (each a key and a message, for example robots_txt_kept, skipped_redirect_rules, unreadable_rows, not_found_redirect, sitemap_types_kept_out), and the schema fields report schema staged in the editor or with no ThinkRank equivalent. success only means the run finished without errors: read those fields before telling the user everything came across, and before deactivating the source plugin. Run preview-seo-import first to see what would change; get-import-status reports on the snapshot afterwards.', 'thinkrank' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, bool|float|string>
	 */
	public function get_annotations() {
		return [
			'readonly'      => false,
			// Still false, deliberately, although content_blocks edits
			// post_content. `destructive` is for losses that cannot be undone
			// (#675), and this one can: every converted post gets a revision,
			// and where revisions are off Block_Converter keeps the original
			// in post meta for POST /import/content-blocks/restore. A post
			// whose markup cannot be converted safely is not written at all.
			// The description spells the content edit out instead, so the
			// caller can decide, and `types` can leave the step out.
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
			'properties'           => [
				'plugin' => [
					'type'        => 'string',
					'description' => __( 'The source SEO plugin to import from.', 'thinkrank' ),
					'enum'        => self::ALLOWED_PLUGINS,
				],
				'types'  => [
					'type'        => 'array',
					'description' => __( 'Data types to import. Defaults to all of them. Omit content_blocks to leave post content untouched.', 'thinkrank' ),
					'items'       => [
						'type' => 'string',
						'enum' => self::TYPES,
					],
					'minItems'    => 1,
					'uniqueItems' => true,
				],
			],
			'required'             => [ 'plugin' ],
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
				'plugin'   => [ 'type' => 'string' ],
				'exported' => [
					'type'                 => 'object',
					'additionalProperties' => true,
				],
				'types'    => [
					'type'  => 'array',
					'items' => [ 'type' => 'string' ],
				],
				'migrated' => [
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => [
						'processed'           => [ 'type' => 'integer' ],
						'skipped'             => [ 'type' => 'integer' ],
						'failed'              => [ 'type' => 'integer' ],
						'analyzed'            => [ 'type' => 'integer' ],
						'keywords_seeded'     => [ 'type' => 'integer' ],
						'pro_required'        => [ 'type' => 'integer' ],
						'rejected'            => [ 'type' => 'integer' ],
						'rejected_sample'     => [
							'type'  => 'array',
							'items' => [ 'type' => 'string' ],
						],
						'kept'                => [
							'type'        => 'integer',
							'description' => __( 'Records whose existing ThinkRank value was kept, so the different source value was not imported.', 'thinkrank' ),
						],
						'kept_sample'         => [
							'type'        => 'array',
							'description' => __( 'Up to 10 of those records, with the fields that were kept.', 'thinkrank' ),
							'items'       => [
								'type'       => 'object',
								'properties' => [
									'object_id'   => [ 'type' => 'integer' ],
									'object_type' => [ 'type' => 'string' ],
									'label'       => [ 'type' => 'string' ],
									'fields'      => [
										'type'  => 'array',
										'items' => [ 'type' => 'string' ],
									],
								],
							],
						],
						'settings_notices'    => [
							'type'        => 'array',
							'description' => __( 'Source behaviours that were not carried over or need a manual step, one per key.', 'thinkrank' ),
							'items'       => [
								'type'       => 'object',
								'properties' => [
									'key'     => [ 'type' => 'string' ],
									'message' => [ 'type' => 'string' ],
								],
							],
						],
						'schema_staged'       => [
							'type'        => 'integer',
							'description' => __( 'Posts whose schema was staged in the editor and is not published until deployed from that post.', 'thinkrank' ),
						],
						'schema_staged_posts' => [
							'type'        => 'array',
							'description' => __( 'Up to 20 of those posts.', 'thinkrank' ),
							'items'       => [
								'type'       => 'object',
								'properties' => [
									'id'         => [ 'type' => 'integer' ],
									'title'      => [ 'type' => 'string' ],
									'edit_url'   => [ 'type' => 'string' ],
									'has_fields' => [ 'type' => 'boolean' ],
								],
							],
						],
						'schema_unsupported'  => [
							'type'                 => 'object',
							'description'          => __( 'Post schema types with no ThinkRank equivalent, with how many posts had each.', 'thinkrank' ),
							'additionalProperties' => [ 'type' => 'integer' ],
						],
						'schema_not_imported' => [
							'type'        => 'array',
							'description' => __( 'Site-wide schema with no ThinkRank home, by kind.', 'thinkrank' ),
							'items'       => [
								'type'       => 'object',
								'properties' => [
									'key'   => [ 'type' => 'string' ],
									'label' => [ 'type' => 'string' ],
									'count' => [ 'type' => 'integer' ],
								],
							],
						],
					],
				],
				'errors'   => [
					'type'  => 'array',
					'items' => [ 'type' => 'string' ],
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
		$plugin = isset( $input['plugin'] ) ? sanitize_key( (string) $input['plugin'] ) : '';

		if ( ! in_array( $plugin, self::ALLOWED_PLUGINS, true ) ) {
			return new \WP_Error(
				'thinkrank_invalid_import_plugin',
				__( 'A supported source plugin is required (yoast, rankmath, seopress, aioseo, squirrly, slimseo, surerank).', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		$types = $this->resolve_types( $input['types'] ?? null );

		if ( is_wp_error( $types ) ) {
			return $types;
		}

		$exporter = $this->get_exporter( $plugin );

		if ( null === $exporter ) {
			return new \WP_Error(
				'thinkrank_invalid_import_plugin',
				__( 'Could not resolve an exporter for the selected plugin.', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		try {
			$exported = $this->run_export( $exporter, $types );
			$migrated = $this->run_migration( $plugin, $types );
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'thinkrank_import_failed',
				$e->getMessage(),
				[ 'status' => 500 ]
			);
		}

		return [
			'success'  => empty( $migrated['errors'] ),
			'plugin'   => $plugin,
			'types'    => $types,
			'exported' => $exported,
			'migrated' => [
				'processed'           => $migrated['processed'],
				'skipped'             => $migrated['skipped'],
				'failed'              => $migrated['failed'],
				'analyzed'            => $migrated['analyzed'],
				'keywords_seeded'     => $migrated['keywords_seeded'],
				'pro_required'        => $migrated['pro_required'],
				'rejected'            => $migrated['rejected'],
				'rejected_sample'     => $migrated['rejected_sample'],
				'kept'                => $migrated['kept'],
				'kept_sample'         => $migrated['kept_sample'],
				'settings_notices'    => $migrated['settings_notices'],
				'schema_staged'       => $migrated['schema_staged'],
				'schema_staged_posts' => $migrated['schema_staged_posts'],
				// An empty map is an object in the output schema.
				'schema_unsupported'  => (object) $migrated['schema_unsupported'],
				'schema_not_imported' => $migrated['schema_not_imported'],
			],
			'errors'   => $migrated['errors'],
		];
	}

	/**
	 * The types to run, in pipeline order.
	 *
	 * Absent means every type, which is what the ability did before `types`
	 * existed. Order always follows TYPES rather than the caller's list, since
	 * the migrator relies on postmeta running before settings.
	 *
	 * @param mixed $requested The `types` input, if any.
	 * @return string[]|\WP_Error
	 */
	private function resolve_types( $requested ) {
		if ( null === $requested ) {
			return self::TYPES;
		}

		if ( ! is_array( $requested ) || empty( $requested ) ) {
			return new \WP_Error(
				'thinkrank_invalid_import_types',
				__( 'types must be a non-empty list of data types.', 'thinkrank' ),
				[ 'status' => 400 ]
			);
		}

		$requested = array_map( 'sanitize_key', array_map( 'strval', $requested ) );
		$unknown   = array_diff( $requested, self::TYPES );

		if ( ! empty( $unknown ) ) {
			return new \WP_Error(
				'thinkrank_invalid_import_types',
				sprintf(
					/* translators: 1: unknown type slugs, 2: allowed type slugs. */
					__( 'Unknown import types: %1$s. Allowed: %2$s.', 'thinkrank' ),
					implode( ', ', $unknown ),
					implode( ', ', self::TYPES )
				),
				[ 'status' => 400 ]
			);
		}

		return array_values( array_intersect( self::TYPES, $requested ) );
	}

	/**
	 * Resolve the exporter for a source plugin.
	 *
	 * Protected so a test can stub the export half of the run.
	 *
	 * @param string $plugin Source plugin slug.
	 * @return object|null Exporter instance or null when unknown.
	 */
	protected function get_exporter( $plugin ) {
		switch ( $plugin ) {
			case 'yoast':
				return new Yoast_Exporter();
			case 'rankmath':
				return new Rankmath_Exporter();
			case 'seopress':
				return new SEOPress_Exporter();
			case 'aioseo':
				return new AIOSEO_Exporter();
			case 'squirrly':
				return new Squirrly_Exporter();
			case 'slimseo':
				return new Slim_SEO_Exporter();
			case 'surerank':
				return new SureRank_Exporter();
			default:
				return null;
		}
	}

	/**
	 * Export every data type into a snapshot and finalize it.
	 *
	 * @param object   $exporter Source-plugin exporter.
	 * @param string[] $types    Types to export, in pipeline order.
	 * @return array<string, int> Per-type exported counts.
	 */
	private function run_export( $exporter, array $types ) {
		$exported = [];

		foreach ( $types as $type ) {
			$count = 0;
			$page  = 1;

			do {
				$result   = $exporter->export_chunk( $type, $page );
				$count   += is_array( $result ) ? (int) ( $result['exported'] ?? 0 ) : 0;
				$has_more = is_array( $result ) && ! empty( $result['has_more'] );
				++$page;
			} while ( $has_more && $page <= self::MAX_PAGES );

			$exported[ $type ] = $count;
		}

		// Flip the manifest status to "complete" so migration is allowed to run.
		$exporter->finalize_export();

		return $exported;
	}

	/**
	 * Migrate the snapshot into ThinkRank metadata.
	 *
	 * @param string   $plugin Source plugin slug.
	 * @param string[] $types  Types to migrate, in pipeline order.
	 * @return array<string, mixed> Aggregate counters and any errors.
	 */
	private function run_migration( $plugin, array $types ) {
		$migrator = $this->create_migrator();
		$totals   = [
			'processed'           => 0,
			'skipped'             => 0,
			'failed'              => 0,
			'analyzed'            => 0,
			'keywords_seeded'     => 0,
			'pro_required'        => 0,
			'rejected'            => 0,
			'rejected_sample'     => [],
			'kept'                => 0,
			'kept_sample'         => [],
			'settings_notices'    => [],
			'schema_staged'       => 0,
			'schema_staged_posts' => [],
			'schema_unsupported'  => [],
			'schema_not_imported' => [],
			'errors'              => [],
		];

		foreach ( $types as $type ) {
			$page = 1;

			do {
				$result = $migrator->migrate_chunk( $plugin, $type, $page );

				if ( ! is_array( $result ) ) {
					break;
				}

				if ( 'error' === ( $result['status'] ?? '' ) ) {
					$totals['errors'][] = (string) ( $result['message'] ?? 'Unknown migration error.' );
					break;
				}

				$totals['processed']       += (int) ( $result['processed'] ?? 0 );
				$totals['skipped']         += (int) ( $result['skipped'] ?? 0 );
				$totals['analyzed']        += (int) ( $result['analyzed'] ?? 0 );
				$totals['keywords_seeded'] += (int) ( $result['keywords_seeded'] ?? 0 );
				$totals['failed']          += (int) ( $result['failed'] ?? 0 );

				// Items left in the snapshot for want of ThinkRank Pro, and
				// items Pro refused. Neither is "skipped" (nothing to do), so
				// they are reported on their own (#925).
				$totals['pro_required'] += (int) ( $result['pro_required'] ?? 0 );
				$totals['rejected']     += (int) ( $result['rejected'] ?? 0 );
				foreach ( (array) ( $result['rejected_sample'] ?? [] ) as $reason ) {
					if ( count( $totals['rejected_sample'] ) < self::SAMPLE_LIMIT ) {
						$totals['rejected_sample'][] = (string) $reason;
					}
				}

				$totals = $this->add_left_behind( $totals, $result );

				// Per-post failures (content_blocks: a post whose block markup
				// could not be converted safely and was left as it was). The
				// chunk itself succeeded, so they are not a chunk error, but
				// the caller needs the post ids to go and fix them.
				foreach ( (array) ( $result['failures'] ?? [] ) as $failure ) {
					$totals['errors'][] = (string) ( $failure['message'] ?? '' );
				}

				$has_more = ! empty( $result['has_more'] );
				++$page;
			} while ( $has_more && $page <= self::MAX_PAGES );
		}

		$migrator->update_manifest_migration_info( $plugin );

		return $totals;
	}

	/**
	 * Add what one chunk did not carry over to the running totals (#1836).
	 *
	 * The same fields the Migration screen reads from /import/migrate: kept
	 * values (#1773), the settings notices (#1756, #1758) and the schema
	 * report (#1286, #1803). Without them the ability reported success while
	 * robots.txt rules, redirect rules or unreadable rows stayed behind.
	 *
	 * @since 2.26.2
	 * @param array<string, mixed> $totals Running totals.
	 * @param array<string, mixed> $result One migrate_chunk() result.
	 * @return array<string, mixed> Updated totals.
	 */
	private function add_left_behind( array $totals, array $result ): array {
		$totals['kept'] += (int) ( $result['kept'] ?? 0 );
		foreach ( (array) ( $result['kept_sample'] ?? [] ) as $item ) {
			if ( is_array( $item ) && count( $totals['kept_sample'] ) < self::SAMPLE_LIMIT ) {
				$totals['kept_sample'][] = [
					'object_id'   => (int) ( $item['object_id'] ?? 0 ),
					'object_type' => (string) ( $item['object_type'] ?? '' ),
					'label'       => (string) ( $item['label'] ?? '' ),
					'fields'      => array_values( array_map( 'strval', (array) ( $item['fields'] ?? [] ) ) ),
				];
			}
		}

		// One notice per key, first message wins, as on the Migration screen.
		foreach ( (array) ( $result['settings_notices'] ?? [] ) as $notice ) {
			$key     = is_array( $notice ) ? (string) ( $notice['key'] ?? '' ) : '';
			$message = is_array( $notice ) ? (string) ( $notice['message'] ?? '' ) : '';
			if ( '' === $message || in_array( $key, array_column( $totals['settings_notices'], 'key' ), true ) ) {
				continue;
			}
			$totals['settings_notices'][] = [
				'key'     => $key,
				'message' => $message,
			];
		}

		$totals['schema_staged'] += (int) ( $result['schema_staged'] ?? 0 );
		foreach ( (array) ( $result['schema_staged_posts'] ?? [] ) as $post ) {
			$id = is_array( $post ) ? (int) ( $post['id'] ?? 0 ) : 0;
			if ( $id <= 0 || count( $totals['schema_staged_posts'] ) >= self::STAGED_POSTS_LIMIT
				|| in_array( $id, array_column( $totals['schema_staged_posts'], 'id' ), true ) ) {
				continue;
			}
			$totals['schema_staged_posts'][] = [
				'id'         => $id,
				'title'      => (string) ( $post['title'] ?? '' ),
				'edit_url'   => (string) ( $post['edit_url'] ?? '' ),
				'has_fields' => ! empty( $post['has_fields'] ),
			];
		}
		foreach ( (array) ( $result['schema_unsupported'] ?? [] ) as $type => $count ) {
			$type                                  = (string) $type;
			$totals['schema_unsupported'][ $type ] = ( $totals['schema_unsupported'][ $type ] ?? 0 ) + (int) $count;
		}
		// The settings chunk reports the site-wide buckets once; the latest
		// report is the whole of it.
		if ( isset( $result['schema_not_imported'] ) && is_array( $result['schema_not_imported'] ) ) {
			$totals['schema_not_imported'] = array_values( $result['schema_not_imported'] );
		}

		return $totals;
	}

	/**
	 * The migrator the run drives. A seam so a test can stub the chunks.
	 *
	 * @since 2.26.2
	 * @return Snapshot_Migrator
	 */
	protected function create_migrator() {
		return new Snapshot_Migrator();
	}
}
