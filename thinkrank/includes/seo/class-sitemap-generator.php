<?php
/**
 * Sitemap Generator Class
 *
 * XML sitemap generation and management for search engine optimization.
 * Implements 2025 SEO best practices with real sitemap specifications,
 * dynamic content inclusion, and performance optimization.
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

use InvalidArgumentException;
use ThinkRank\Core\Shared_State;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Filename derivation and web-root removal are shared with the deactivator and
// with uninstall.php, which runs without an autoloader — so they live in a
// plain function file both can require. See includes/cleanup-webroot.php.
require_once __DIR__ . '/../cleanup-webroot.php';

/**
 * Sitemap Generator Class
 *
 * Generates and manages XML sitemaps for search engine optimization.
 * Provides dynamic sitemap generation with content filtering, priority
 * calculation, and change frequency optimization.
 *
 * @since 1.0.0
 */
class Sitemap_Generator extends Abstract_SEO_Manager {

    /**
     * Memoised WooCommerce page IDs kept out of the sitemap. Null until resolved.
     *
     * @since 2.0.1
     * @var int[]|null
     */
    private ?array $woocommerce_excluded_page_ids = null;

    /**
     * Owner token of the generation lock this instance holds, '' when none.
     *
     * @var string
     */
    private string $generation_owner = '';

    /**
     * Inclusion flag -> the child sitemap it controls.
     *
     * Shared by the child-list builder and by the "did the caller change what
     * the sitemap includes?" check in maybe_promote_to_index().
     *
     * @since 1.31.0
     * @var array<string, string>
     */
    private const INCLUSION_CHILD_TYPES = [
        'include_posts'      => 'posts',
        'include_pages'      => 'pages',
        'include_categories' => 'categories',
        'include_tags'       => 'tags',
    ];

    /**
     * Child sitemap type -> the object that actually supplies its entries.
     *
     * A child normally carries its object's own slug, but the sitemap presets UI
     * writes a display name for the WooCommerce taxonomy child
     * ('product_categories', not 'product_cat'), so a saved child list can name a
     * type no post type or taxonomy answers to. Resolving through here lets those
     * children take the same generic path as every other custom taxonomy instead
     * of needing a case of their own (#690).
     *
     * @since 2.7.0
     * @var array<string, string>
     */
    private const CHILD_TYPE_ALIASES = [
        'product_categories' => 'product_cat',
    ];

    /**
     * Child sitemap types the generator publishes through its own paths,
     * whatever is registered: the index, the whole-site file and the four
     * core aggregates.
     *
     * @since 2.17.0
     * @var string[]
     */
    private const BUILT_IN_CHILD_TYPES = [
        'index', 'general', 'wordpress', 'posts', 'pages', 'categories', 'tags', // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- lowercase on purpose: this is the stored type slug.
    ];

    /**
     * Supported sitemap types
     *
     * @since 1.0.0
     * @var array
     */
    /**
     * How many posts each page of the sitemap walk reads.
     *
     * @since 2.0.1
     * @since 2.15.0 Pages the post query itself rather than an ID list.
     * @var int
     */
    private const ID_WALK_CHUNK = 500;

    /**
     * How long a content or settings change is debounced before the sitemap is
     * rebuilt, in seconds. Coalesces bulk edits into a single regeneration.
     *
     * @since 2.2.1
     * @var int
     */
    private const REGENERATION_DEBOUNCE = 30;

    /**
     * How far past its due time the scheduled rebuild may sit before a request
     * takes it over, in seconds.
     *
     * WP-Cron is request-driven, so on a site running DISABLE_WP_CRON, blocking
     * loopback requests, or seeing very little traffic the event never fires and
     * the sitemap silently stops updating (#629). The grace keeps the fast path
     * (cron) in charge under normal conditions.
     *
     * @since 2.2.1
     * @var int
     */
    private const REGENERATION_TAKEOVER_GRACE = 120;

    /**
     * Longest backoff between takeover attempts after a failed rebuild, so a
     * persistently failing generation cannot run on every admin request.
     *
     * @since 2.2.1
     * @var int
     */
    private const REGENERATION_MAX_BACKOFF = 3600;

    /**
     * Option holding the rebuild that content/settings changes are still waiting
     * on: `since`, `source` ('content'|'settings'), `attempts`, `next_attempt`.
     * Absent means the served sitemap is up to date with what triggered it.
     *
     * @since 2.2.1
     * @var string
     */
    public const REGENERATION_PENDING_OPTION = 'thinkrank_sitemap_regeneration_pending';

    /**
     * Option holding the last automatic-regeneration failure (`message`,
     * `source`, `time`), so the failure is visible instead of swallowed.
     *
     * @since 2.2.1
     * @var string
     */
    public const REGENERATION_ERROR_OPTION = 'thinkrank_sitemap_regeneration_error';

    /**
     * Option holding the configured children the last index build published
     * nothing for, keyed by URL: `type` and `reason` ('empty' or 'excluded').
     * Read by unpublished_children() so the admin does not link to a child
     * that answers 404 (#1219).
     *
     * @since 2.17.0
     * @var string
     */
    public const UNPUBLISHED_CHILDREN_OPTION = 'thinkrank_sitemap_unpublished_children';

    /**
     * Delivery modes accepted by the `delivery_mode` setting.
     *
     * Mirrors LLMs_Txt_Manager::DELIVERY_MODES, which solved the same problem
     * for llms.txt. `auto` is the only value a site should normally need.
     *
     * @since 2.9.0
     * @var string[]
     */
    public const DELIVERY_MODES = ['auto', 'static', 'dynamic'];

    /**
     * Cache group for documents rendered on the dynamic path.
     *
     * @since 2.9.0
     * @var string
     */
    private const DYNAMIC_CACHE_PREFIX = 'thinkrank_sitemap_doc_';

    /**
     * How long a dynamically rendered document is cached.
     *
     * Invalidated by content and settings changes through
     * {@see self::flush_dynamic_cache()}, so this is only the backstop for a
     * change nothing hooked.
     *
     * @since 2.9.0
     * @var int
     */
    private const DYNAMIC_CACHE_TTL = 12 * HOUR_IN_SECONDS;

    /**
     * How long a document is cached when its build ran out of time to check
     * what a visitor is served.
     *
     * Past Content_Access's render budget every unchecked content image reads
     * as not served and is left out, so such a document is incomplete. Kept
     * this briefly, the next build finishes the checks: each answer measured
     * is stored on the post, so the posts already checked cost nothing then.
     * The same span Pro's video sitemap keeps an incomplete build for (#1848).
     *
     * @since 2.28.0
     * @var int
     */
    private const PARTIAL_CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Counts the follow-up rebuilds queued for static files written by a
     * build that ran out of time, so a site whose builds never finish does
     * not rebuild forever.
     *
     * @since 2.28.0
     * @var string
     */
    private const PARTIAL_REBUILDS_TRANSIENT = 'thinkrank_sitemap_partial_rebuilds';

    /**
     * How many follow-up rebuilds an incomplete static build may queue in a
     * row before it is left to the next content change.
     *
     * @since 2.28.0
     * @var int
     */
    private const MAX_PARTIAL_REBUILDS = 10;

    /**
     * How long the render lock is held before it is assumed abandoned.
     *
     * Long enough for a large site's full build, short enough that a request
     * killed mid-build does not lock the endpoint out for meaningfully long.
     *
     * @since 2.9.0
     * @var int
     */
    private const RENDER_LOCK_TTL = 60;

    /**
     * Cached stand-in for "this site does not publish that name".
     *
     * published_document_names() lists what the configuration *could* produce,
     * but a child whose type is excluded produces nothing. Without a negative
     * entry those names miss the cache forever, so every request for one
     * rebuilt the entire sitemap — the same cost the positive cache exists to
     * avoid, on a public endpoint (#754 review).
     *
     * @since 2.9.0
     * @var string
     */
    private const ABSENT_MARKER = "\0thinkrank-absent";

    /**
     * How many times, and how long, a losing request waits for the winner.
     *
     * Bounded at roughly a second in total: past that, building a second copy
     * costs less than making a crawler wait.
     *
     * @since 2.9.0
     * @var int
     */
    private const RENDER_LOCK_WAIT_ATTEMPTS = 4;

    /**
     * @since 2.9.0
     * @var int
     */
    private const RENDER_LOCK_WAIT_MICROSECONDS = 250000;

    /**
     * Where generated documents go instead of disk, when set.
     *
     * Every sitemap document this class produces — segments, the index, the
     * single flat file and local-sitemap.xml — is published through the one
     * writer, {@see self::save_sitemap_to_file()}. Swapping that writer for a
     * collector is therefore all it takes to render the same bytes without a
     * filesystem, which is what dynamic delivery needs (#752). Doing it here
     * rather than duplicating the build pipeline is deliberate: a second
     * pipeline would drift from this one, and the index in particular is
     * assembled from whatever the children actually produced.
     *
     * @since 2.9.0
     * @var callable|null
     */
    private $document_sink = null;

    /**
     * Transient guarding against two generations running at once. Shared with
     * Sitemap_Endpoint's manual generate route so an automatic rebuild and a
     * manual one cannot write the same files concurrently.
     *
     * @since 2.2.1
     * @var string
     */
    public const GENERATION_LOCK_TRANSIENT = 'thinkrank_sitemap_generation_lock';

    /**
     * How many term IDs to hydrate at a time while walking a taxonomy.
     *
     * @since 2.0.1
     * @var int
     */
    private const TERM_WALK_CHUNK = 1000;

    /**
     * Exception code for an automatic rebuild stopped short of the memory limit.
     *
     * @since 2.10.1
     * @var int
     */
    private const MEMORY_ABORT_CODE = 4290;

    /**
     * Whether the chunked walks should stop before the memory limit. Only on
     * for automatic rebuilds, whose failure is recorded and retried.
     *
     * @since 2.10.1
     * @var bool
     */
    private bool $memory_guard = false;

    /**
     * Largest memory cost of one walked chunk in this rebuild, in bytes.
     *
     * @since 2.10.1
     * @var int
     */
    private int $walk_chunk_cost = 0;

    private array $sitemap_types = [
        'posts' => [
            'name' => 'Posts',
            'post_types' => ['post'],
            'priority' => 0.8,
            'changefreq' => 'weekly'
        ],
        'pages' => [
            'name' => 'Pages',
            'post_types' => ['page'],
            'priority' => 0.9,
            'changefreq' => 'monthly'
        ],
        'categories' => [
            'name' => 'Categories',
            'taxonomy' => 'category',
            'priority' => 0.6,
            'changefreq' => 'weekly'
        ],
        'tags' => [
            'name' => 'Tags',
            'taxonomy' => 'post_tag',
            'priority' => 0.4,
            'changefreq' => 'monthly'
        ]
    ];

    /**
     * The generator the content-change listeners share, built on the first
     * change of a request.
     *
     * @since 2.10.1
     * @var self|null
     */
    private static ?self $listener = null;

    /**
     * Whether this request already queued the rebuild for a redirect rule
     * change ({@see handle_redirect_rules_change()}).
     *
     * @since 2.18.0
     * @var bool
     */
    private bool $redirect_rules_rebuild_queued = false;

    /**
     * Constructor
     *
     * @since 1.0.0
     * @since 2.10.1 Registers no hooks, whatever `$register_hooks` says. The
     *              content-change listeners are registered once, at bootstrap,
     *              by register_content_listeners().
     *
     * @param bool $register_hooks Unused since 2.10.1; kept so existing callers,
     *                             Pro's included, keep working.
     */
    public function __construct(bool $register_hooks = true) {
        parent::__construct('sitemap');
    }

    /**
     * Filter the args of a sitemap post query.
     *
     * Exists so integrations can widen what the sitemap sees — the multilingual
     * manager uses it to include every language, since these queries otherwise
     * run in whichever language happened to be active at generation time.
     *
     * @since 1.23.0
     *
     * @param array $args get_posts() arguments.
     * @return array Filtered arguments.
     */
    private function filter_query_args(array $args): array {
        /**
         * Filter the arguments of a sitemap post query.
         *
         * @since 1.23.0
         *
         * @param array $args get_posts() arguments.
         */
        return (array) apply_filters('thinkrank_sitemap_query_args', $args);
    }

    /**
     * The ID restrictions a `thinkrank_sitemap_query_args` callback set.
     *
     * The walk hydrates each page by `post__in`, so the callback's own
     * `post__in` and `post__not_in` are turned into ID sets applied to every
     * page (#1595). An empty `post__in` restricts nothing, as it does in
     * WP_Query; `[0]` restricts to nothing, the usual idiom.
     *
     * @since 2.22.1
     *
     * @param array            $query_args Filtered query arguments.
     * @param array<int, int>  $excluded   IDs already excluded, as keys.
     * @return array{0: array<int, int>|null, 1: array<int, int>} Allowed IDs
     *         as keys (null for no restriction), and every excluded ID as keys.
     */
    private function filtered_id_restrictions(array $query_args, array $excluded): array {
        $to_keys = static function ($ids): array {
            return array_flip(array_map('intval', array_filter((array) $ids, 'is_numeric')));
        };

        $allowed = null;
        if (!empty($query_args['post__in'])) {
            $allowed = $to_keys($query_args['post__in']);
        }

        if (!empty($query_args['post__not_in'])) {
            $excluded += $to_keys($query_args['post__not_in']);
        }

        return [$allowed, $excluded];
    }

    /**
     * Filter the args of a sitemap term query.
     *
     * @since 1.23.0
     *
     * @param array $args get_terms() arguments.
     * @return array Filtered arguments.
     */
    private function filter_term_query_args(array $args): array {
        /**
         * Filter the arguments of a sitemap term query.
         *
         * @since 1.23.0
         *
         * @param array $args get_terms() arguments.
         */
        return (array) apply_filters('thinkrank_sitemap_term_query_args', $args);
    }

    /**
     * Register the content-change listeners that queue an automatic rebuild.
     *
     * Called once per request, at plugin bootstrap, next to the WP-Cron
     * listeners that run the rebuild these queue (both in
     * Plugin::register_sitemap_cron_listeners(), on plugins_loaded). The
     * constructor used to register them, so they existed only in a request
     * that happened to build a generator: the REST endpoint, the setup wizard,
     * an MCP ability. Block-editor saves go through REST and were heard. A
     * scheduled post published by WP-Cron, Quick Edit, the classic editor and
     * WP-CLI were not, so the post stayed out of the sitemap with nothing
     * pending to recover it (#824). Each instance also added its own set, so
     * one REST save ran the handlers once per generator built.
     *
     * The generator is built on the first change and shared for the rest of
     * the request, so a bulk edit does not construct one per post.
     *
     * @since 2.10.1
     * @return void
     */
    public static function register_content_listeners(): void {
        // Priority 20, to run after other plugins.
        add_action('save_post', static function (int $post_id, \WP_Post $post): void {
            self::listener()->handle_content_change($post_id, $post);
        }, 20, 2);
        add_action('delete_post', static function (int $post_id): void {
            self::listener()->handle_content_deletion($post_id);
        }, 20);
        add_action('wp_trash_post', static function (int $post_id): void {
            self::listener()->handle_content_deletion($post_id);
        }, 20);
        add_action('untrash_post', static function (int $post_id): void {
            self::listener()->handle_content_change_by_id($post_id);
        }, 20);
        // save_post only queues a rebuild for published content, so taking a
        // post off the site (publish to draft, pending, private or future) was
        // never heard and the files kept listing a URL that now 404s (#1318).
        add_action('transition_post_status', static function (string $new_status, string $old_status, \WP_Post $post): void {
            self::listener()->handle_content_unpublished($new_status, $old_status, $post);
        }, 20, 3);

        foreach (['created_term', 'edited_term', 'delete_term'] as $hook) {
            add_action($hook, static function (int $term_id, int $tt_id, string $taxonomy): void {
                self::listener()->handle_taxonomy_change($term_id, $tt_id, $taxonomy);
            }, 20, 3);
        }

        // The sitemap leaves out what the robots tag noindexes and what
        // ThinkRank redirects (#911), so a change to either decides what the
        // published files should list. Neither is a post or term save, and
        // without these the files kept the old answer until unrelated content
        // changed.
        foreach (self::ROBOTS_SETTINGS_OPTIONS as $option) {
            add_action('update_option_' . $option, static function ($old_value, $value): void {
                self::handle_robots_settings_change($old_value, $value);
            }, 20, 2);
            add_action('add_option_' . $option, static function ($name, $value): void {
                self::handle_robots_settings_change([], $value);
            }, 20, 2);
        }

        // The files list each URL as it was when they were written, so moving
        // the URLs has to rewrite them. Nothing else fires for a permalink
        // switch: the REST route, the ability, a migration and a restore all
        // only write this option (#1485). WordPress's own permalink structure,
        // its category and tag bases, WooCommerce's bases and the static front
        // page move URLs the same way and were never heard either (#1551).
        foreach (self::URL_STRUCTURE_OPTIONS as $option) {
            foreach (['update_option_', 'add_option_'] as $option_hook) {
                add_action($option_hook . $option, static function (): void {
                    self::listener()->schedule_regeneration();
                }, 20, 0);
            }
        }

        add_action('thinkrank_object_redirect_saved', static function (): void {
            self::listener()->schedule_regeneration();
        }, 20, 0);

        // A noindex (or canonical) saved through the abilities, the SEO quick
        // edit or the Elementor panel is a meta write with no save_post or
        // edited_term behind it, so it was never heard (#1285).
        add_action('thinkrank_post_indexability_changed', static function (int $post_id): void {
            self::listener()->handle_content_change_by_id($post_id);
        }, 20, 1);
        add_action('thinkrank_term_indexability_changed', static function (int $term_id, string $taxonomy): void {
            self::listener()->handle_taxonomy_change($term_id, 0, $taxonomy);
        }, 20, 2);

        // A redirect rule added, edited or deleted in Pro's Redirections
        // changes which URLs the sitemap leaves out, exactly like a per-post
        // redirect does. Only per-post redirects were heard, so a redirected
        // URL stayed listed, and one whose rule was deleted stayed missing,
        // until unrelated content changed (#1284).
        add_action('thinkrank_pro_redirects_changed', static function (): void {
            self::listener()->handle_redirect_rules_change();
        }, 20, 0);

        // A multilingual plugin's languages or URL rules changed, so the
        // language versions each entry lists did too (#1423).
        add_action('thinkrank_sitemap_alternates_changed', static function (): void {
            self::listener()->schedule_regeneration();
        }, 20, 0);
    }

    /**
     * Queue one rebuild for every redirect rule change in this request.
     *
     * The hook fires once per rule, and an import of redirect rules saves
     * hundreds in one request. The cron event is already debounced, but each
     * call would still rewrite the pending marker, so the first call in a
     * request queues the rebuild and the rest are no-ops. The rebuild reads
     * the rule set when it runs, so it sees every change made after this.
     *
     * @since 2.18.0
     * @return void
     */
    public function handle_redirect_rules_change(): void {
        if ($this->redirect_rules_rebuild_queued) {
            return;
        }

        $this->redirect_rules_rebuild_queued = true;
        $this->schedule_regeneration();
    }

    /**
     * Options holding robots directives the sitemap's item filter reads.
     *
     * @since 2.14.1
     * @var string[]
     */
    private const ROBOTS_SETTINGS_OPTIONS = [
        'thinkrank_global_seo_settings',
        'thinkrank_global_robot_meta_settings',
    ];

    /**
     * Options that decide the URL the files list for an entry.
     *
     * A change to any of them moves URLs that are already written, so the
     * files are rebuilt. The front page options swap which page the bare home
     * URL stands for.
     *
     * @since 2.21.1
     * @var string[]
     */
    private const URL_STRUCTURE_OPTIONS = [
        Permalinks::OPTION,
        'permalink_structure',
        'category_base',
        'tag_base',
        'woocommerce_permalinks',
        'show_on_front',
        'page_on_front',
    ];

    /**
     * Queue a rebuild when a saved robots setting changes a noindex decision.
     *
     * Both options carry far more than robots directives (titles, schema,
     * feature switches), so only a change to a noindex outcome rebuilds.
     *
     * @since 2.14.1
     *
     * @param mixed $old_value Previous option value.
     * @param mixed $value     New option value.
     * @return void
     */
    public static function handle_robots_settings_change($old_value, $value): void {
        if (self::noindex_fingerprint($old_value) === self::noindex_fingerprint($value)) {
            return;
        }

        // The matrix memoises the option for the request, and a rebuild that
        // runs in this request must read the value just saved.
        Content_Type_Settings::flush_cache();

        self::listener()->schedule_regeneration();
    }

    /**
     * The noindex decisions a robots option makes, keyed by what they apply to.
     *
     * Reads both shapes: the flat site-wide directives, and the per-entity
     * rows, where a row's directives apply only while its robots switch is on.
     * A row that is on but stores no `noindex` key changes nothing, matching
     * the array_merge() the robots tag does.
     *
     * @since 2.14.1
     * @since 2.28.1 Reads a post type row's archive-only noindex.
     *
     * @param mixed $value Option value.
     * @return array<string, bool|null>
     */
    private static function noindex_fingerprint($value): array {
        if (!is_array($value)) {
            return [];
        }

        $decisions = [];

        if (array_key_exists('noindex', $value) && !is_array($value['noindex'])) {
            $decisions['*'] = !empty($value['noindex']);
        }

        foreach ($value as $key => $row) {
            if (!is_array($row)) {
                continue;
            }

            $robots = $row['robots_meta'] ?? null;

            $decisions[(string) $key] = !empty($row['robots_meta_enabled']) && is_array($robots) && array_key_exists('noindex', $robots)
                ? !empty($robots['noindex'])
                : null;

            // A post type's archive-only noindex drops its archive entry
            // (#1910).
            if (!empty($row[Content_Type_Settings::ARCHIVE_NOINDEX])) {
                $decisions[(string) $key . ':archive'] = true;
            }
        }

        ksort($decisions);

        return $decisions;
    }

    /**
     * The generator the content-change listeners share.
     *
     * @since 2.10.1
     * @return self
     */
    private static function listener(): self {
        return self::$listener ??= new self(false);
    }

    /**
     * Generate XML sitemap
     *
     * @since 1.0.0
     *
     * @param array $options Sitemap generation options
     * @return string XML sitemap content
     */
    public function generate_sitemap(array $options = []): string {
        $settings = $this->get_settings('site');

        // The entries are built first so the <urlset> tag can declare the
        // xhtml namespace only when one of them carries language links.
        // Add homepage, unless its own robots tag says noindex.
        $xml = $this->homepage_entry($settings);

        // MEMORY-EFFICIENT: Generate posts using chunked processing.
        // Note: the single "general" sitemap includes every URL (no per-file cap);
        // per-file chunking applies to the segmented/index model where each type
        // gets its own paginated file (see generate_multiple_sitemaps).
        $enabled_post_types = $this->get_enabled_post_types($settings);
        if (!empty($enabled_post_types)) {
            $xml .= implode('', $this->collect_post_entries($enabled_post_types, $settings));
        }

        // OPTIMIZED: Get all enabled taxonomies and fetch in single query
        $enabled_taxonomies = $this->get_enabled_taxonomies($settings);
        if (!empty($enabled_taxonomies)) {
            $all_taxonomy_data = $this->fetch_taxonomies_optimized($enabled_taxonomies, $settings);

            // Process each taxonomy's data
            foreach ($enabled_taxonomies as $taxonomy) {
                if (!empty($all_taxonomy_data[$taxonomy])) {
                    $xml .= $this->process_taxonomies_to_xml($all_taxonomy_data[$taxonomy], $taxonomy, $settings);
                }
            }
        }

        return $this->xml_prolog($settings, 'sitemap')
            . $this->urlset_open(!empty($settings['include_images']), $xml)
            . $xml
            . '</urlset>';
    }

    /**
     * Validate SEO settings (implements interface)
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Validation results
     */
    public function validate_settings(array $settings): array {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
            'suggestions' => []
        ];

        try {
            // Validate exclude_posts
            if (!empty($settings['exclude_posts'])) {
                $this->validate_exclude_posts($settings['exclude_posts']);
            }

            // Validate exclude_terms
            if (!empty($settings['exclude_terms'])) {
                $this->validate_exclude_terms($settings['exclude_terms']);
            }

            // Validate custom_url_pattern
            if (!empty($settings['custom_url_pattern'])) {
                $this->validate_custom_url_pattern($settings['custom_url_pattern']);
            }

            // Validate sitemap_urls
            if (!empty($settings['sitemap_urls']) && is_array($settings['sitemap_urls'])) {
                foreach ($settings['sitemap_urls'] as $sitemap) {
                    if (!is_array($sitemap)) {
                        $validation['valid'] = false;
                        $validation['errors'][] = 'Each sitemap URL entry must be an object';
                        continue;
                    }
                    if (!empty($sitemap['url'])) {
                        $this->validate_sitemap_url($sitemap['url']);
                    }
                }
            }

            // Validate numeric settings
            if (isset($settings['links_per_sitemap'])) {
                $this->validate_links_per_sitemap($settings['links_per_sitemap']);
            }

        } catch (InvalidArgumentException $e) {
            $validation['valid'] = false;
            $validation['errors'][] = $e->getMessage();
        }

        return $validation;
    }

    /**
     * Get output data for frontend rendering (implements interface)
     *
     * @since 1.0.0
     *
     * @param string   $context_type The context type
     * @param int|null $context_id   Optional. Context ID
     * @return array Output data ready for frontend rendering
     */
    public function get_output_data(string $context_type, ?int $context_id): array {
        $settings = $this->get_settings($context_type, $context_id);

        return [
            'sitemap_url' => home_url('/sitemap.xml'),
            'enabled' => $settings['enabled'] ?? true,
            'last_generated' => $settings['last_generated'] ?? '',
            'total_urls' => $this->count_sitemap_urls($settings)
        ];
    }

    /**
     * Sitemap keys outside the defaults.
     *
     * @since 2.0.1
     *
     * @return string[]
     */
    protected function additional_setting_keys(): array {
        return ['selected_preset'];
    }

    /**
     * Inclusion flags are per post type and per taxonomy.
     *
     * A site registering a `product` post type stores `include_product`; an
     * enumerated list would go stale on the next registration, so the family
     * is matched instead.
     *
     * @since 2.0.1
     *
     * @return string[]
     */
    protected function dynamic_setting_key_patterns(): array {
        return ['/^include_[a-z0-9_]+$/', '/^exclude_[a-z0-9_]+$/'];
    }

    /**
     * Get default settings for a context type (implements interface)
     *
     * @since 1.0.0
     *
     * @param string $context_type The context type to get defaults for
     * @return array Default settings array
     */
    public function get_default_settings(string $context_type): array {
        return [
            // Core settings
            'enabled' => true,

            // Multiple Sitemap URLs
            'sitemap_urls' => [
                [
                    'url' => '/sitemap.xml',
                    'type' => 'general',
                    'enabled' => true,
                    'last_checked' => null,
                    'status' => 'unknown'
                ]
            ],
            'use_sitemap_index' => false,

            // How the sitemap reaches crawlers. 'auto' keeps the historical
            // behaviour wherever the web root is writable, and only falls back
            // to serving the sitemap from PHP where writing a file is
            // impossible — previously a hard failure with nothing served
            // (#752).
            'delivery_mode' => 'auto',

            // General Settings
            'links_per_sitemap' => 1000,
            'include_images' => true,
            'include_featured_images' => false,
            'auto_generate' => true,
            'ping_search_engines' => true,

            // Content Inclusion (backward compatibility)
            'include_posts' => true,
            'include_pages' => true,
            'include_categories' => true,
            'include_tags' => false,

            // Content Filtering
            'exclude_posts' => '',
            'exclude_terms' => '',
            'exclude_password_protected' => true,
            // `exclude_private_posts` used to sit here. The walk only ever
            // fetched published posts, so it changed nothing, and a private
            // post 404s for crawlers anyway (#1326). A value still stored on an
            // older site is read along with the rest and ignored.

            // Advanced Options
            'enable_styling' => true,
            'custom_url_pattern' => 'sitemap-{type}.xml',

            // Publish /local-sitemap.xml for a business identity (#1821). On by
            // default, so a site that never opens the setting keeps publishing
            // exactly what it published before.
            'local_sitemap_enabled' => true,

            // Stylesheet branding (#639). Both colours default to empty, not
            // to the stock hexes: empty means the stylesheet's own value
            // stands, so a site that never opens this screen renders exactly
            // as it did before the setting existed.
            'styling_logo' => false,
            'styling_logo_url' => '',
            'styling_color_main' => '',
            'styling_color_accent' => '',

            // Generation tracking
            'last_generated' => ''
        ];
    }

    /**
     * Normalize the stylesheet branding values on the way into the store.
     *
     * The generic sanitizer only runs `sanitize_text_field()` over a string,
     * which happily keeps "red" or "rebeccapurple" as a colour. Nothing
     * downstream can use those — {@see Sitemap_Stylesheet::render()} skips any
     * value it cannot read as a hex colour — so storing them would report a
     * successful save of a setting that changes nothing, and `get-sitemap-
     * settings` would hand an agent back a colour the sitemap does not use.
     * Reducing here instead keeps the store and the rendering in agreement.
     *
     * @since 2.7.0
     *
     * @param array  $settings     Settings to sanitize.
     * @param string $context_type Context the save is for.
     * @return array
     */
    protected function sanitize_settings(array $settings, string $context_type = 'site'): array {
        $sanitized = parent::sanitize_settings($settings, $context_type);

        foreach (['styling_color_main', 'styling_color_accent'] as $key) {
            if (array_key_exists($key, $sanitized)) {
                $sanitized[$key] = Sitemap_Stylesheet::hex($sanitized[$key]);
            }
        }

        if (array_key_exists('styling_logo_url', $sanitized)) {
            $sanitized['styling_logo_url'] = esc_url_raw((string) $sanitized['styling_logo_url']);
        }

        // A mode this build cannot act on has to be stored as the fallback
        // rather than kept verbatim, or get-sitemap-settings reports a delivery
        // mode the site does not actually apply.
        if (array_key_exists('delivery_mode', $sanitized)) {
            $mode = sanitize_key((string) $sanitized['delivery_mode']);
            $sanitized['delivery_mode'] = in_array($mode, self::DELIVERY_MODES, true) ? $mode : 'auto';
        }

        return $sanitized;
    }

    /**
     * Get settings schema definition (implements interface)
     *
     * @since 1.0.0
     *
     * @param string $context_type The context type to get schema for
     * @return array Settings schema definition
     */
    public function get_settings_schema(string $context_type): array {
        return [
            'enabled' => [
                'type' => 'boolean',
                'title' => 'Enable Sitemap',
                'description' => 'Generate XML sitemap for search engines',
                'default' => true
            ],
            'delivery_mode' => [
                'type' => 'string',
                'title' => 'Sitemap Delivery',
                'description' => 'How the sitemap is served: auto picks static when the WordPress root is writable and dynamic when it is not, static writes files to the web root, dynamic serves the sitemap from WordPress with no files written',
                'enum' => self::DELIVERY_MODES,
                'default' => 'auto'
            ],
            'include_posts' => [
                'type' => 'boolean',
                'title' => 'Include Posts',
                'description' => 'Include blog posts in sitemap',
                'default' => true
            ],
            'include_pages' => [
                'type' => 'boolean',
                'title' => 'Include Pages',
                'description' => 'Include static pages in sitemap',
                'default' => true
            ],
            'include_categories' => [
                'type' => 'boolean',
                'title' => 'Include Categories',
                'description' => 'Include category pages in sitemap',
                'default' => true
            ],
            'include_tags' => [
                'type' => 'boolean',
                'title' => 'Include Tags',
                'description' => 'Include tag pages in sitemap',
                'default' => false
            ],

            'auto_generate' => [
                'type' => 'boolean',
                'title' => 'Auto Generate',
                'description' => 'Automatically regenerate sitemap when content changes',
                'default' => true
            ],
            'ping_search_engines' => [
                'type' => 'boolean',
                'title' => 'Ping Search Engines',
                'description' => 'Notify Google and Bing when sitemap is updated',
                'default' => true
            ],
            'last_generated' => [
                'type' => 'string',
                'title' => 'Last Generated',
                'description' => 'Timestamp of last sitemap generation',
                'default' => ''
            ],
            'local_sitemap_enabled' => [
                'type' => 'boolean',
                'title' => 'Publish Local Sitemap',
                'description' => 'Publish local-sitemap.xml for the business location set in Site Identity',
                'default' => true
            ],
            'styling_logo' => [
                'type' => 'boolean',
                'title' => 'Show Logo On Sitemap',
                'description' => 'Show a logo above the sitemap heading',
                'default' => false
            ],
            'styling_logo_url' => [
                'type' => 'string',
                'title' => 'Sitemap Logo',
                'description' => 'Logo image URL. Empty falls back to the site icon',
                'default' => ''
            ],
            'styling_color_main' => [
                'type' => 'string',
                'title' => 'Sitemap Main Color',
                'description' => 'Hex color for the sitemap header, links and table head. Empty keeps the stock palette',
                'default' => ''
            ],
            'styling_color_accent' => [
                'type' => 'string',
                'title' => 'Sitemap Accent Color',
                'description' => 'Hex color for the header gradient and link hovers. Empty keeps the stock palette',
                'default' => ''
            ]
        ];
    }

    /**
     * Generate URL entry for sitemap
     *
     * @since 1.0.0
     *
     * @param string $url        URL
     * @param string $lastmod    Last modification date
     * @param float  $priority   Priority (0.0 to 1.0)
     * @param string $changefreq Change frequency
     * @param array  $images     Optional array of image data
     * @param array  $alternates Language versions of this URL, as normalized by
     *                           normalize_alternates(). Written as
     *                           `<xhtml:link rel="alternate">` (#1423).
     * @return string XML URL entry
     */
    private function generate_url_entry(string $url, string $lastmod, float $priority, string $changefreq, array $images = [], array $alternates = []): string {
        $xml = "  <url>\n";
        // Every <loc> in every sitemap passes through here, which is why the
        // scheme preference is applied at this one point rather than at each
        // of the dozen collectors that build URLs (#638). An http sitemap on
        // an https site hands search engines the wrong address for the whole
        // site at once.
        $xml .= "    <loc>" . esc_url(Url_Scheme::apply($url)) . "</loc>\n";
        // Omit <lastmod> when unknown (empty) — a fabricated timestamp is worse
        // than no timestamp, and an absent lastmod is valid per the spec.
        if (!empty($lastmod)) {
            $xml .= "    <lastmod>" . self::xml_text($lastmod) . "</lastmod>\n";
        }
        $xml .= "    <priority>" . number_format($priority, 1) . "</priority>\n";
        $xml .= "    <changefreq>" . self::xml_text($changefreq) . "</changefreq>\n";

        foreach ($alternates as $alternate) {
            $xml .= '    <xhtml:link rel="alternate" hreflang="' . esc_attr($alternate['hreflang']) . '" href="' . esc_url(Url_Scheme::apply($alternate['href'])) . '"/>' . "\n";
        }

        // Add image entries if provided
        foreach ($images as $image) {
            $xml .= "    <image:image>\n";
            // The sitemap protocol wants an escaped URL, and WordPress hands back
            // attachment URLs with non-ASCII filenames unencoded (esc_url() does
            // not encode them either), so write the percent-encoded form (#924).
            $xml .= "      <image:loc>" . esc_url(\ThinkRank\Core\Url_Validator::to_ascii(Url_Scheme::apply((string) $image['url']))) . "</image:loc>\n";

            if (!empty($image['title'])) {
                $xml .= "      <image:title>" . self::xml_text((string) $image['title']) . "</image:title>\n";
            }

            if (!empty($image['alt'])) {
                $xml .= "      <image:caption>" . self::xml_text((string) $image['alt']) . "</image:caption>\n";
            }

            $xml .= "    </image:image>\n";
        }

        $xml .= "  </url>\n";

        return $xml;
    }

    /**
     * The <url> entries for one piece of content, one per language version.
     *
     * A multilingual integration describes the language versions of a URL
     * through `thinkrank_sitemap_entry_alternates`. When it does, every
     * version is written as its own <url>, and each of them carries the full
     * set of `<xhtml:link rel="alternate">` links, itself included: the form
     * Google documents for sitemaps. TranslatePress translates rendered output
     * instead of storing a post per language, so without this its translated
     * URLs appeared nowhere in the sitemap (#1423).
     *
     * With nothing hooked, or with fewer than two distinct language URLs, the
     * entry is the plain one it always was, so a monolingual site's output is
     * unchanged byte for byte.
     *
     * @since 2.21.2
     *
     * @param string                  $url        The entry's URL.
     * @param string                  $lastmod    Last modification date.
     * @param float                   $priority   Priority.
     * @param string                  $changefreq Change frequency.
     * @param array                   $images     Image data.
     * @param \WP_Post|\WP_Term|\WP_Post_Type|null $described What the URL stands for; null for the homepage.
     * @return string One or more <url> entries.
     */
    private function language_entries(string $url, string $lastmod, float $priority, string $changefreq, array $images, $described): string {
        /**
         * Filter the language versions of a sitemap entry.
         *
         * Return one row per language, `['hreflang' => 'sv-SE', 'href' => '…']`,
         * the entry's own language included, plus an optional `x-default` row.
         * Each distinct href of a language row is written as its own <url>, so
         * an integration whose translations are separate posts (WPML,
         * Polylang) must answer only for the entry that stands for the group,
         * or the translations are listed twice.
         *
         * Rows with an invalid language tag or a non-http(s) href are dropped,
         * the first row for a language tag wins, and fewer than two distinct
         * language URLs leaves the entry as it is.
         *
         * @since 2.21.2
         *
         * @param array                   $alternates Language versions. Empty by default.
         * @param string                  $url        The entry's URL.
         * @param \WP_Post|\WP_Term|\WP_Post_Type|null $described Post, term or post type (its archive) the entry describes; null for the homepage.
         */
        $alternates = self::normalize_alternates(apply_filters('thinkrank_sitemap_entry_alternates', [], $url, $described));

        if (empty($alternates)) {
            return $this->generate_url_entry($url, $lastmod, $priority, $changefreq, $images);
        }

        $xml = '';
        foreach (self::alternate_locations($alternates) as $location) {
            $xml .= $this->generate_url_entry($location, $lastmod, $priority, $changefreq, $images, $alternates);
        }

        return $xml;
    }

    /**
     * Validate the rows an integration returned for an entry's language versions.
     *
     * @since 2.21.2
     *
     * @param mixed $raw Filter result.
     * @return array<int, array{hreflang: string, href: string}> Usable rows, or
     *         an empty array when they name fewer than two distinct language URLs.
     */
    private static function normalize_alternates($raw): array {
        if (!is_array($raw)) {
            return [];
        }

        $rows = [];
        $seen = [];

        foreach ($raw as $row) {
            if (!is_array($row) || !is_string($row['hreflang'] ?? null) || !is_string($row['href'] ?? null)) {
                continue;
            }

            $hreflang = trim($row['hreflang']);
            $href     = trim($row['href']);

            // A language, optionally with script and region subtags, or
            // x-default. Case is kept: hreflang values are case-insensitive.
            if (!preg_match('/^(?:x-default|[a-z]{2,3}(?:-[a-z0-9]{1,8})*)$/i', $hreflang)) {
                continue;
            }

            $key = strtolower($hreflang);
            if (isset($seen[$key])) {
                continue;
            }

            $parts  = wp_parse_url($href);
            $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
            if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
                continue;
            }

            $seen[$key] = true;
            $rows[]     = ['hreflang' => $hreflang, 'href' => $href];
        }

        return count(self::alternate_locations($rows)) >= 2 ? $rows : [];
    }

    /**
     * The distinct URLs of the language rows, in order. x-default names one
     * of them (or a language picker), never a version of its own.
     *
     * @param array<int, array{hreflang: string, href: string}> $alternates Normalized rows.
     * @return string[]
     */
    private static function alternate_locations(array $alternates): array {
        $locations = [];

        foreach ($alternates as $alternate) {
            if (strtolower($alternate['hreflang']) !== 'x-default') {
                $locations[$alternate['href']] = true;
            }
        }

        return array_keys($locations);
    }

    /**
     * The opening <urlset> tag, declaring only the namespaces the entries use.
     *
     * The xhtml namespace is added only when an entry carries language links,
     * so a monolingual site's sitemap is unchanged (#1423).
     *
     * @param bool   $with_image_ns Declare the image namespace.
     * @param string $body          The entries the urlset will hold.
     * @return string
     */
    private function urlset_open(bool $with_image_ns, string $body): string {
        $tag = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

        if ($with_image_ns) {
            $tag .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
        }

        if (strpos($body, '<xhtml:link ') !== false) {
            $tag .= ' xmlns:xhtml="http://www.w3.org/1999/xhtml"';
        }

        return $tag . ">\n";
    }

    /**
     * Escape a value for an XML text node.
     *
     * esc_html() escapes for HTML: it leaves an existing entity alone, so
     * `&eacute;` or `&nbsp;` from an alt attribute, an attachment title or a
     * wptexturized title reached the sitemap as is. XML defines only five
     * named entities, so one such caption made the whole sitemap.xml fail to
     * parse (#978). Decode every HTML entity to its character first, drop the
     * control characters XML 1.0 does not allow, then escape for XML.
     *
     * @since 2.14.3
     *
     * @param string $value Text, possibly HTML-encoded.
     * @return string XML-safe text.
     */
    private static function xml_text(string $value): string {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Byte-wise on purpose: these are ASCII C0 bytes, so this cannot split
        // a multi-byte sequence, and a /u pattern returns null on a malformed
        // subject. ENT_SUBSTITUTE below handles invalid UTF-8.
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * lastmod for the homepage <url> entry.
     *
     * A static front page reports its own modification time. A homepage that
     * lists the latest posts changes when a post does, so it reports the
     * newest published post's modification time. It used to fall back to the
     * generation time, which told search engines the homepage had just changed
     * on every rebuild (#1322). When neither is known the element is omitted.
     *
     * @return string ISO-8601 date, or '' when unknown.
     */
    private function get_homepage_lastmod(): string {
        $front_id = $this->get_homepage_page_id();
        if ($front_id) {
            $modified = get_post_field('post_modified_gmt', $front_id);

            return self::gmt_to_iso((string) $modified);
        }

        return self::gmt_to_iso((string) get_lastpostmodified('gmt', 'post'));
    }

    /**
     * An ISO-8601 date from a GMT MySQL datetime, or '' for an empty one.
     *
     * @param string $gmt GMT datetime.
     * @return string
     */
    private static function gmt_to_iso(string $gmt): string {
        if ($gmt === '' || $gmt === '0000-00-00 00:00:00') {
            return '';
        }

        $time = strtotime($gmt . ' UTC');

        return $time === false ? '' : gmdate('c', $time);
    }

    /**
     * The homepage <url> entry, or '' when the homepage is not indexable.
     *
     * It was listed unconditionally. A static front page is left out of the
     * page walk to avoid a duplicate and only comes back through this entry,
     * so a front page set to noindex (or redirected) was still submitted, and
     * so was a latest-posts homepage whose "Blog posts index" row is noindex
     * (#1322). The decision is the one the homepage's robots tag makes.
     *
     * A static front page also answers to the two rules the page walk applies
     * to every other page: its ID in Exclude Posts, and a canonical that names
     * another URL. This entry read neither, so an excluded or canonicalised
     * front page stayed listed (#1601). A canonical that is the home URL
     * itself keeps it.
     *
     * @since 2.22.1 Takes the sitemap settings.
     *
     * @param array $settings Sitemap settings.
     * @return string
     */
    private function homepage_entry(array $settings): string {
        $front_id = $this->get_homepage_page_id();
        if ($front_id > 0) {
            if (in_array($front_id, $this->parse_exclude_posts($settings), true)) {
                return '';
            }

            $front = get_post($front_id);

            if (
                $front instanceof \WP_Post
                && (
                    Indexability::is_post_noindexed($front)
                    || Indexability::is_post_redirected($front)
                    || Indexability::is_post_canonicalized_away($front)
                )
            ) {
                return '';
            }
        } elseif (Indexability::is_blog_index_noindexed()) {
            return '';
        }

        return $this->language_entries(home_url('/'), $this->get_homepage_lastmod(), 1.0, 'daily', [], null);
    }

    /**
     * Collect every post <url> entry for the given post type(s) as an array of
     * XML strings, using memory-efficient chunked fetching.
     *
     * Unlike the old capped generator, this returns ALL matching entries — the
     * links-per-sitemap limit is applied later by paginating this array into
     * separate files (see generate_multiple_sitemaps), matching how Rank Math
     * splits large sitemaps instead of truncating them.
     *
     * @since 1.14.0
     *
     * @param array $post_types Array of post types to fetch
     * @param array $settings   Sitemap settings
     * @return array<string> Individual <url>…</url> entry strings
     */
    /**
     * The page the explicit homepage <url> entry stands for, or 0 when the
     * front page shows posts.
     *
     * Multilingual plugins translate `page_on_front` into the request's
     * language, so a rebuild in a translated context read the translation
     * here. The post walk then excluded that translation and kept the
     * default-language front page, whose permalink is the bare home URL:
     * `/` appeared twice and the translated home was missing (#1196).
     * The multilingual manager pins it to the default language through the
     * filter.
     *
     * @since 2.18.1
     *
     * @return int
     */
    private function get_homepage_page_id(): int {
        if (get_option('show_on_front') !== 'page') {
            return 0;
        }

        $front_id = (int) get_option('page_on_front');
        if ($front_id <= 0) {
            return 0;
        }

        /**
         * Filter the page the sitemap's homepage entry stands for.
         *
         * @since 2.18.1
         *
         * @param int $front_id `page_on_front` as read in this request.
         */
        return (int) apply_filters('thinkrank_sitemap_homepage_page_id', $front_id);
    }

    private function collect_post_entries(array $post_types, array $settings): array {
        // Materialize the streaming source for callers that need the full set
        // (e.g. the single un-paginated "general" sitemap). The paginated index
        // path streams collect_post_entries_iter() directly to bound memory.
        return iterator_to_array($this->collect_post_entries_iter($post_types, $settings), false);
    }

    /**
     * Stream <url> entries for the given post types, yielding one at a time.
     *
     * Yields each entry instead of accumulating the whole set, and reads the
     * posts a page at a time, so neither the paginated index generator nor the
     * walk itself holds every post (or every post ID) of a large site at once.
     *
     * @param array $post_types Post types to include.
     * @param array $settings   Sitemap settings.
     * @return \Generator<string> <url> entry strings.
     */
    private function collect_post_entries_iter(array $post_types, array $settings): \Generator {
        if (empty($post_types)) {
            return;
        }

        $exclude_ids = $this->parse_exclude_posts($settings);

        // The static front page is emitted once as the explicit homepage entry,
        // so exclude it here to avoid a duplicate <loc> (its permalink equals
        // home_url('/')). Translations of it stay: each is its own language's
        // home.
        $front_id = $this->get_homepage_page_id();
        if ($front_id) {
            $exclude_ids[] = $front_id;
        }

        // Walk each post type newest first in keyset pages of ID_WALK_CHUNK
        // posts. The walk used to start with one `numberposts => -1` query for
        // every published ID, so its memory grew with the site no matter how
        // small the chunks after it were. Each page now continues from the
        // (post_date, ID) of the last post it saw, so no page is an OFFSET
        // scan and the cursor is two values however many posts share a date.
        // Post types run in descending name order, the order the single query
        // used to return them in.
        $types = array_values(array_unique(array_map('strval', $post_types)));
        rsort($types, SORT_STRING);

        // Applied to each page's IDs rather than as post__not_in: WP_Query
        // ignores post__not_in whenever post__in is set.
        $excluded = array_flip(array_map('intval', $exclude_ids));

        foreach ($types as $type) {
            // The query filter still decides what a page hydrates (the
            // multilingual manager widens it to every language), and its
            // type and status decide what the keyset walks.
            $query_args = $this->filter_query_args([
                'post_type'     => $type,
                'post_status'   => 'publish',
                'no_found_rows' => true,
            ]);

            // A filter's own post__in and post__not_in cannot reach the
            // hydration: its post__in is replaced by the page's IDs, and
            // WP_Query ignores post__not_in next to that. Both are applied to
            // each page's IDs instead, like exclude_posts (#1595).
            [$allowed, $skipped] = $this->filtered_id_restrictions($query_args, $excluded);
            unset($query_args['post__in'], $query_args['post__not_in']);

            $cursor = null;

            // A custom post type's archive page (#1899).
            $archive = $this->post_type_archive_entry($type);

            while (true) {
                $this->assert_memory_headroom();
                $chunk_start = memory_get_usage(true);

                $page = $this->next_post_page(
                    (array) ($query_args['post_type'] ?? $type),
                    (array) ($query_args['post_status'] ?? 'publish'),
                    $cursor
                );

                if (empty($page)) {
                    break;
                }

                $last = end($page);
                $next = ['date' => (string) $last['post_date'], 'id' => (int) $last['ID']];
                $full = count($page) >= self::ID_WALK_CHUNK;
                $ids  = array_values(array_filter(
                    array_map('intval', array_column($page, 'ID')),
                    static fn(int $id): bool => !isset($skipped[$id])
                        && ($allowed === null || isset($allowed[$id]))
                ));
                unset($page, $last);

                // An empty post__in means no restriction at all to WP_Query, so
                // a page that was entirely excluded hydrates nothing.
                $posts = empty($ids) ? [] : get_posts(array_merge($query_args, [
                    'post__in'    => $ids,
                    'orderby'     => 'post__in',
                    'numberposts' => count($ids),
                ]));

                // Emit in keyset order whatever order the hydration came back
                // in, so a filter that re-sorts cannot shuffle the sitemap.
                $rank = array_flip($ids);
                usort($posts, static function ($a, $b) use ($rank): int {
                    return ($rank[(int) $a->ID] ?? PHP_INT_MAX) <=> ($rank[(int) $b->ID] ?? PHP_INT_MAX);
                });

                $chunk = [];

                // get_featured_image() hydrates each featured image under the
                // attachment's own ID, which the chunk's post IDs do not reach.
                $attachment_ids = [];

                foreach ($posts as $post) {
                    $chunk[] = (int) $post->ID;

                    if ($this->should_include_in_sitemap($post, $settings)) {
                        /**
                         * Filter a sitemap entry's permalink.
                         *
                         * The multilingual manager uses this to generate each
                         * translation's URL in its OWN language: the sitemap query
                         * deliberately runs with suppress_filters, and the cron
                         * rebuild runs with no language context at all, so a bare
                         * get_permalink() resolved every translation to the
                         * default-language URL — N entries sharing one <loc> (#409).
                         *
                         * @since 2.0.1
                         * @param string   $url  Permalink as WordPress resolved it.
                         * @param \WP_Post $post Post the entry describes.
                         */
                        $url = apply_filters('thinkrank_sitemap_post_permalink', get_permalink($post), $post);
                        $lastmod = gmdate('c', strtotime($post->post_modified_gmt));
                        $priority = $this->calculate_intelligent_priority($post, $post->post_type);
                        $changefreq = $this->calculate_change_frequency($post, $post->post_type);
                        $gallery_ids = $this->product_gallery_ids($post, $settings);
                        $images = $this->extract_post_images($post, $settings, $gallery_ids);

                        $thumbnail_id = (int) get_post_thumbnail_id($post);
                        if ($thumbnail_id > 0) {
                            $attachment_ids[] = $thumbnail_id;
                        }

                        // Gallery images are hydrated under their own IDs too.
                        foreach ($gallery_ids as $gallery_id) {
                            $attachment_ids[] = $gallery_id;
                        }

                        // The type's archive leads its entries, so it is
                        // listed once, on the first page of the type's
                        // sitemap, and only while the type lists anything.
                        if (null !== $archive) {
                            if ('' !== $archive) {
                                yield $archive;
                            }
                            $archive = null;
                        }

                        yield $this->language_entries($url, $lastmod, $priority, $changefreq, $images, $post);
                    }
                }

                // The keyset only moves forward: a page whose last row is not
                // strictly before the cursor would repeat forever, so it ends
                // the walk instead.
                $advanced = null === $cursor || [$next['date'], $next['id']] < [$cursor['date'], $cursor['id']];
                $cursor   = $next;

                // Free the hydrated chunk before loading the next one, including
                // the copies get_posts() left in the runtime object cache.
                unset($posts);
                $this->release_walk_memory(
                    $chunk_start,
                    $this->chunk_post_cache_groups($post_types),
                    array_merge($chunk, $attachment_ids)
                );

                if (!$full || !$advanced) {
                    break;
                }
            }
        }
    }

    /**
     * The <url> entry for a post type's archive page, or '' when it is not listed (#1899).
     *
     * The archive is listed in its post type's sitemap, in either mode, while
     * the type is: it follows the type's inclusion switch. It is left out when
     * its page says noindex or a redirect rule moves it. Its canonical is
     * always its own link (SEO_Manager::get_non_singular_canonical_url()), so
     * there is nothing to canonicalise it away. lastmod is the newest change to
     * an item of the type, which is what changes what the archive lists.
     *
     * @since 2.28.0
     *
     * @param string $post_type Post type name.
     * @return string
     */
    private function post_type_archive_entry(string $post_type): string {
        $url = $this->post_type_archive_url($post_type);
        if ($url === '') {
            return '';
        }

        $object = get_post_type_object($post_type);
        if (!$object instanceof \WP_Post_Type
            || Indexability::is_post_type_archive_noindexed($post_type)
            || Indexability::is_post_type_archive_redirected($object, $url)) {
            return '';
        }

        $modified = get_lastpostmodified('gmt', $post_type);
        $lastmod  = is_string($modified) && $modified !== '' ? gmdate('c', (int) strtotime($modified)) : '';

        return $this->language_entries($url, $lastmod, 0.6, 'daily', [], $object);
    }

    /**
     * The archive link of a custom post type the sitemap could list, or ''.
     *
     * Only a custom post type the sitemap emits and that registers an archive
     * has one. An archive served at the address of a published page is that
     * page, already listed with the pages: WooCommerce's product archive is
     * the Shop page. One at the site root is the homepage entry.
     *
     * @since 2.28.0
     *
     * @param string $post_type Post type name.
     * @return string
     */
    private function post_type_archive_url(string $post_type): string {
        $object = get_post_type_object($post_type);
        if (!$object instanceof \WP_Post_Type || !empty($object->_builtin) || empty($object->has_archive)
            || !Content_Type_Settings::sitemap_accepts_post_type($post_type)) {
            return '';
        }

        $url = get_post_type_archive_link($post_type);
        if (!is_string($url) || $url === '') {
            return '';
        }

        // A plain-permalink archive (`/?post_type=recipe`) is addressed by its
        // query, so its path says nothing about pages or the root.
        if ((string) wp_parse_url($url, PHP_URL_QUERY) !== '') {
            return $url;
        }

        $home_path = trailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
        $path      = trailingslashit((string) wp_parse_url($url, PHP_URL_PATH));
        if (0 === strpos($path, $home_path)) {
            $relative = trim(substr($path, strlen($home_path)), '/');
            if ($relative === '') {
                return '';
            }

            $page = get_page_by_path($relative);
            if ($page instanceof \WP_Post && 'publish' === $page->post_status) {
                return '';
            }
        }

        return $url;
    }

    /**
     * One keyset page of the post walk: IDs and dates, newest first.
     *
     * The cursor is the (post_date, ID) of the last row of the previous page,
     * and the page continues strictly after it in (post_date DESC, ID DESC)
     * order. A tie on post_date is broken by ID in SQL, so a bulk import that
     * stamped thousands of posts with one second costs nothing extra: the
     * walk used to carry every ID already emitted at the current date and
     * hand them back as `post__not_in`, a list and a NOT IN clause that grew
     * with the tie (review on #965). WP_Query cannot express the composite
     * comparison, so the page is read here and hydrated by get_posts().
     *
     * @since 2.19.0
     *
     * @param string[]                        $types    Post types.
     * @param string[]                        $statuses Post statuses.
     * @param array{date:string, id:int}|null $cursor   Last row of the previous page.
     * @return array<int, array{ID:string, post_date:string}>
     */
    private function next_post_page(array $types, array $statuses, ?array $cursor): array {
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- both IN lists are runs of %s built from the argument counts and every value is a placeholder; the sitemap is itself cached, and this runs only while it is rebuilt.
        global $wpdb;

        $types    = array_values(array_filter(array_map('strval', $types), 'strlen'));
        $statuses = array_values(array_filter(array_map('strval', $statuses), 'strlen'));
        if (empty($types) || empty($statuses)) {
            return [];
        }

        $sql = $wpdb->prepare(
            'post_type IN (' . implode(',', array_fill(0, count($types), '%s')) . ')
             AND post_status IN (' . implode(',', array_fill(0, count($statuses), '%s')) . ')',
            array_merge($types, $statuses)
        );

        if (null !== $cursor) {
            $sql .= $wpdb->prepare(
                ' AND (post_date < %s OR (post_date = %s AND ID < %d))',
                $cursor['date'],
                $cursor['date'],
                $cursor['id']
            );
        }

        $rows = $wpdb->get_results(
            "SELECT ID, post_date FROM {$wpdb->posts}
             WHERE {$sql}
             ORDER BY post_date DESC, ID DESC" . $wpdb->prepare(' LIMIT %d', self::ID_WALK_CHUNK),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /**
     * Resolve and bound the configured links-per-sitemap limit.
     *
     * @since 1.14.0
     *
     * @param array $settings Sitemap settings
     * @return int Links per sitemap file (1–50000)
     */
    private function get_links_per_sitemap(array $settings): int {
        $limit = !empty($settings['links_per_sitemap']) ? intval($settings['links_per_sitemap']) : 1000;

        return max(1, min(50000, $limit));
    }

    /**
     * Stream <url> entries for a taxonomy's terms, yielding one at a time and
     * fetching terms in bounded chunks (number/offset) — so the paginated index
     * generator never holds every term of a large taxonomy in memory at once.
     *
     * @param string $taxonomy Taxonomy name.
     * @param array  $settings Sitemap settings.
     * @return \Generator<string> <url> entry strings.
     */
    private function collect_taxonomy_entries_iter(string $taxonomy, array $settings): \Generator {
        $exclude_term_ids = [];
        if (!empty($settings['exclude_terms'])) {
            try {
                $exclude_term_ids = $this->validate_exclude_terms($settings['exclude_terms']);
            } catch (InvalidArgumentException $e) {
                // Continue with an empty exclude list on validation failure.
            }
        }

        // Same empty-term rule as fetch_taxonomies_optimized() (#1358).
        $hide_empty = !self::keeps_empty_terms($taxonomy);
        $priority   = $taxonomy === 'category' ? 0.6 : 0.4;

        // Resolve the ordered term IDs in one query, then hydrate in chunks via
        // include. Avoids large OFFSET windows (O(n^2) over a full walk) while
        // holding only one chunk of full term objects at a time.
        $all_ids = get_terms($this->filter_term_query_args([
            'taxonomy'   => $taxonomy,
            'hide_empty' => $hide_empty,
            'exclude'    => $exclude_term_ids,
            'orderby'    => 'count',
            'order'      => 'DESC',
            'fields'     => 'ids',
        ]));

        if (is_wp_error($all_ids) || empty($all_ids)) {
            return;
        }

        // Same moving window as the post walk above, for the same reason.
        $total = count($all_ids);

        for ($offset = 0; $offset < $total; $offset += self::TERM_WALK_CHUNK) {
            $this->assert_memory_headroom();
            $chunk_start = memory_get_usage(true);

            $chunk = array_slice($all_ids, $offset, self::TERM_WALK_CHUNK);

            $terms = get_terms($this->filter_term_query_args([
                'taxonomy'   => $taxonomy,
                'include'    => $chunk,
                'orderby'    => 'include', // preserve the resolved order
                'hide_empty' => false,     // already filtered by the id query
            ]));

            if (is_wp_error($terms) || empty($terms)) {
                continue;
            }

            foreach ($terms as $term) {
                // A term whose archive says noindex (its own override or its
                // taxonomy's), or that redirects, must not be advertised: the
                // sitemap would contradict the page's own signal (#911).
                if (!Indexability::is_indexable_term($term)) {
                    continue;
                }

                $url = get_term_link($term);
                if (!is_wp_error($url)) {
                    // Omit lastmod for terms — the generation time is not a real
                    // modification time and would mislabel every term as just-changed.
                    yield $this->language_entries($url, '', $priority, 'weekly', [], $term);
                }
            }

            unset($terms);
            $this->release_walk_memory($chunk_start, ['terms', 'term_meta'], $chunk);
        }
    }

    /**
     * The XML declaration, ownership marker and optional view placeholder
     * every sitemap document opens with.
     *
     * The marker is written unconditionally, and that is the point: removal on
     * deactivate and uninstall deletes a web-root sitemap only when the file
     * says it is ours, and our filenames are the canonical ones another SEO
     * plugin writes too (#515). Tying the proof to `enable_styling` — the one
     * marker older versions left — would mean a site with styling off either
     * kept a shadowing file behind (#510) or had a competitor's deleted.
     *
     * @since 2.1.1
     *
     * Browsers are dropping XSLT (Chrome 158 stops running it on Stable), and
     * the ones still running it warn about a `<?xml-stylesheet?>` instruction,
     * so the published XML no longer carries one (#1606). The styled table is
     * the server-rendered view {@see Sitemap_Stylesheet} answers at its own
     * URL. With styling on, a placeholder stands where the instruction was, and
     * save_sitemap_to_file(), which knows the document's name, turns it into a
     * comment naming that document's view, because a browser that shows the
     * raw XML tree still shows comments (#1156).
     *
     * @param array  $settings Sitemap settings (read for `enable_styling`).
     * @param string $variant  Document kind, `sitemap` or `index`. Unused since
     *                         the instruction went: the view reads the kind
     *                         off the root element.
     * @return string Prolog lines, newline-terminated.
     */
    private function xml_prolog(array $settings, string $variant): string {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= THINKRANK_SITEMAP_MARKER . "\n";

        // The styled view is presentation only, so it stays opt-in.
        if (!empty($settings['enable_styling'])) {
            $xml .= Sitemap_Stylesheet::VIEW_MARKER . "\n";
        }

        return $xml;
    }

    /**
     * Wrap a set of <url> entry strings in a complete <urlset> document.
     *
     * @since 1.14.0
     *
     * @param array<string> $entries       Entry strings
     * @param array         $settings      Sitemap settings
     * @param bool          $with_image_ns Include the image sitemap namespace
     * @return string Full sitemap XML
     */
    private function wrap_urlset(array $entries, array $settings, bool $with_image_ns): string {
        $body = implode('', $entries);

        return $this->xml_prolog($settings, 'sitemap')
            . $this->urlset_open($with_image_ns && !empty($settings['include_images']), $body)
            . $body
            . '</urlset>';
    }

    /**
     * Derive the filename/URL for a given pagination page.
     *
     * Page 1 keeps the base URL (e.g. /sitemap-posts.xml); pages 2+ insert the
     * page number before the extension (e.g. /sitemap-posts-2.xml).
     *
     * @since 1.14.0
     *
     * @param string $url  Base sitemap URL
     * @param int    $page 1-based page number
     * @return string Paginated URL
     */
    private function paginate_url(string $url, int $page): string {
        if ($page <= 1) {
            return $url;
        }

        return (string) preg_replace('/\.xml$/i', '-' . $page . '.xml', $url);
    }



    /**
     * Extract images from post for sitemap
     *
     * @since 1.0.0
     *
     * @since 2.21.0 Lists a WooCommerce product's gallery images (#1478).
     *
     * @param \WP_Post   $post        Post object
     * @param array      $settings    Sitemap settings
     * @param int[]|null $gallery_ids The product's gallery attachment IDs, when
     *                                the caller already has them; null to look
     *                                them up.
     * @return array Array of image data
     */
    private function extract_post_images(\WP_Post $post, array $settings, ?array $gallery_ids = null): array {
        $images = [];

        // Skip if images are disabled
        if (empty($settings['include_images'])) {
            return $images;
        }

        // Get featured image if enabled
        if (!empty($settings['include_featured_images'])) {
            $featured_image = $this->get_featured_image($post->ID);
            if ($featured_image) {
                $images[] = $featured_image;
            }
        }

        // A product's gallery is product imagery as much as its featured
        // image, and it is usually not in the description, so the body scan
        // below never found it. Rank Math lists it (#1478).
        foreach ($gallery_ids ?? $this->product_gallery_ids($post, $settings) as $gallery_id) {
            $gallery_image = $this->attachment_image((int) $gallery_id);
            if ($gallery_image) {
                $images[] = $gallery_image;
            }
        }

        // Extract images from the content the visitor actually sees
        // And only those a logged-out visitor is served: a sitemap is built
        // from cron and from the admin, so the answer is measured here rather
        // than assumed.
        $content_images = array_filter(
            $this->extract_content_images($this->image_source_content($post)),
            static fn(array $image): bool => Content_Access::sees_image($post, (string) $image['url'], true)
        );
        $images = array_merge($images, $content_images);

        // Remove duplicates based on URL
        $unique_images = [];
        $seen_urls = [];
        foreach ($images as $image) {
            if (!in_array($image['url'], $seen_urls, true)) {
                $unique_images[] = $image;
                $seen_urls[] = $image['url'];
            }
        }

        return $unique_images;
    }

    /**
     * The markup a post's body images are read from.
     *
     * Raw `post_content` was the only source, which is wrong for every page
     * builder that keeps the page somewhere else (#1283):
     * - Oxygen, Breakdance and Elementor without a fallback copy leave
     *   `post_content` empty, so only the featured image was listed;
     * - a Gutenberg page rebuilt in Bricks keeps its abandoned blocks, so the
     *   sitemap listed those old, invisible images and none of the live ones;
     * - an Etch page holds its images in block attributes.
     * Those posts go through the same resolver the meta description, schema
     * and SEO score use, which rebuilds `<img>` tags from the builder's
     * stored tree. Anything else keeps reading `post_content` as it is, so an
     * ordinary post costs nothing more, and images a shortcode builder such
     * as Divi 4 keeps in its attributes are added to it.
     *
     * @since 2.18.0
     *
     * @param \WP_Post $post Post.
     * @return string HTML to read <img> tags from.
     */
    private function image_source_content(\WP_Post $post): string {
        $raw = (string) $post->post_content;

        if (
            '' === trim($raw)
            || Builder_Content::is_etch_markup($raw)
            || Builder_Content::bricks_supersedes_post_content((int) $post->ID)
        ) {
            try {
                return Builder_Content::resolve($post);
            } catch (\Throwable $e) {
                // A builder tree that cannot be read lists no body images,
                // rather than taking the whole sitemap build down.
                return '';
            }
        }

        return $raw . $this->shortcode_image_tags($raw);
    }

    /**
     * Shortcode attributes that hold an image URL in shortcode builders.
     *
     * Divi 4 keeps an Image module as `[et_pb_image src="…" alt="…"]`, a blurb
     * or slide image as `image="…"`, a team member as `image_url="…"`, a
     * testimonial portrait as `portrait_url="…"`.
     *
     * @var string[]
     */
    private const SHORTCODE_IMAGE_ATTRIBUTES = ['src', 'image', 'image_url', 'portrait_url', 'logo'];

    /**
     * `<img>` tags for the images shortcode attributes carry.
     *
     * Read from the attributes rather than by rendering the shortcodes: the
     * builder is often not loaded where the sitemap is built (WP-Cron, CLI),
     * and rendering every post's shortcodes would make a large sitemap build
     * far slower. Only values that look like an image file are taken, so a
     * `src` pointing at a video or a script is not listed as an image.
     *
     * @since 2.18.0
     *
     * @param string $content Raw post content.
     * @return string
     */
    private function shortcode_image_tags(string $content): string {
        if (strpos($content, '[') === false || !function_exists('shortcode_parse_atts')) {
            return '';
        }

        if (!preg_match_all('/\[[a-zA-Z_][a-zA-Z0-9_-]*\s((?:[^\]"\']|"[^"]*"|\'[^\']*\')*)\]/', $content, $matches)) {
            return '';
        }

        $tags = '';

        foreach ($matches[1] as $attribute_text) {
            $attributes = shortcode_parse_atts($attribute_text);
            if (!is_array($attributes)) {
                continue;
            }

            foreach (self::SHORTCODE_IMAGE_ATTRIBUTES as $name) {
                $url = trim((string) ($attributes[$name] ?? ''));

                if ($url === '' || !preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg)(?:[?#].*)?$/i', $url)) {
                    continue;
                }

                $alt   = (string) ($attributes['alt'] ?? '');
                $title = (string) ($attributes['title_text'] ?? '');

                $tags .= sprintf(
                    "\n" . '<img src="%s" alt="%s" title="%s" />',
                    esc_url($url),
                    esc_attr($alt),
                    esc_attr($title)
                );
            }
        }

        return $tags;
    }

    /**
     * Get featured image data
     *
     * @since 1.0.0
     *
     * @param int $post_id Post ID
     * @return array|null Featured image data or null
     */
    private function get_featured_image(int $post_id): ?array {
        $thumbnail_id = get_post_thumbnail_id($post_id);
        if (!$thumbnail_id) {
            return null;
        }

        return $this->attachment_image((int) $thumbnail_id);
    }

    /**
     * A WooCommerce product's gallery attachment IDs, when images are listed.
     *
     * Empty for anything that is not a WooCommerce product, and without
     * asking WooCommerce at all when the sitemap lists no images.
     *
     * @since 2.21.0
     *
     * @param \WP_Post $post     Post object.
     * @param array    $settings Sitemap settings.
     * @return int[]
     */
    private function product_gallery_ids(\WP_Post $post, array $settings): array {
        if (empty($settings['include_images'])) {
            return [];
        }

        return \ThinkRank\Integrations\Woocommerce::stored_gallery_image_ids((int) $post->ID);
    }

    /**
     * Sitemap image data for one attachment.
     *
     * @since 2.21.0
     *
     * @param int $attachment_id Attachment ID.
     * @return array|null url, title and alt, or null when it has no URL.
     */
    private function attachment_image(int $attachment_id): ?array {
        if ($attachment_id <= 0) {
            return null;
        }

        $image_url = wp_get_attachment_image_url($attachment_id, 'full');
        if (!$image_url) {
            return null;
        }

        $image_title = get_the_title($attachment_id);
        $image_alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);

        return [
            'url' => $image_url,
            'title' => $image_title ?: '',
            'alt' => $image_alt ?: ''
        ];
    }

    /**
     * Extract images from post content
     *
     * @since 1.0.0
     *
     * @param string $content Post content
     * @return array Array of image data
     */
    private function extract_content_images(string $content): array {
        $images = [];

        foreach ($this->read_img_tags($content) as $attributes) {
            $image_url = $attributes['src'];

            // Skip if not a valid URL or external image
            if ($image_url === '' || !\ThinkRank\Core\Url_Validator::is_valid($image_url)) {
                continue;
            }

            $images[] = [
                'url'   => $image_url,
                'title' => $attributes['title'],
                'alt'   => $attributes['alt'],
            ];
        }

        return $images;
    }

    /**
     * Read src, title and alt of every <img> in a block of HTML.
     *
     * Values come back decoded, the way a browser reads them. The previous
     * `/alt=["\']([^"\']*)["\']/` stopped at the first quote of either kind,
     * so `alt="Tom's dog"` became "Tom", and it returned entities such as
     * `&eacute;` still encoded (#978).
     *
     * @since 2.14.3
     *
     * @param string $content Post content.
     * @return array<int, array{src: string, title: string, alt: string}>
     */
    private function read_img_tags(string $content): array {
        if (stripos($content, '<img') === false) {
            return [];
        }

        // WordPress 6.2+: the HTML API parses attributes exactly as a browser
        // does and get_attribute() returns the decoded value.
        if (class_exists('WP_HTML_Tag_Processor')) {
            return $this->read_img_tags_with_tag_processor($content);
        }

        return $this->read_img_tags_with_regex($content);
    }

    /**
     * read_img_tags() through WP_HTML_Tag_Processor (WordPress 6.2+).
     *
     * @since 2.14.3
     *
     * @param string $content Post content.
     * @return array<int, array{src: string, title: string, alt: string}>
     */
    private function read_img_tags_with_tag_processor(string $content): array {
        $found = [];
        $tags  = new \WP_HTML_Tag_Processor($content);
        while ($tags->next_tag(['tag_name' => 'img'])) {
            $read = [];
            foreach (['src', 'title', 'alt'] as $name) {
                $value       = $tags->get_attribute($name);
                $read[$name] = is_string($value) ? $value : '';
            }
            $found[] = $read;
        }

        return $found;
    }

    /**
     * read_img_tags() without the HTML API (WordPress 6.0/6.1).
     *
     * Matches the tag and each attribute so a quoted value runs to its own
     * closing quote, then decodes it.
     *
     * @since 2.14.3
     *
     * @param string $content Post content.
     * @return array<int, array{src: string, title: string, alt: string}>
     */
    private function read_img_tags_with_regex(string $content): array {
        $found = [];

        preg_match_all('/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $content, $img_tags);

        foreach ($img_tags[0] as $img_tag) {
            $read = [];
            foreach (['src', 'title', 'alt'] as $name) {
                $read[$name] = '';
                if (preg_match('/[\s"\'\/]' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', $img_tag, $match)) {
                    // Groups that did not take part in the match are absent
                    // from the end of $match, so the last one present is the
                    // one that matched.
                    $raw         = $match[3] ?? $match[2] ?? $match[1];
                    $read[$name] = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
            $found[] = $read;
        }

        return $found;
    }

    /**
     * Get enabled taxonomies based on settings
     *
     * @since 1.0.0
     * @param array $settings Sitemap settings
     * @return array Array of enabled taxonomies
     */
    private function get_enabled_taxonomies(array $settings): array {
        $taxonomies = [];

        // Core taxonomies based on settings
        if (!empty($settings['include_categories'])) {  // ✅ Evidence-based field name
            $taxonomies[] = 'category';
        }

        if (!empty($settings['include_tags'])) {  // ✅ Evidence-based field name
            $taxonomies[] = 'post_tag';
        }

        // Auto-detect public custom taxonomies
        $custom_taxonomies = get_taxonomies([
            'public' => true,
            '_builtin' => false
        ], 'names');

        foreach ($custom_taxonomies as $taxonomy) {
            if (!$this->should_include_taxonomy($taxonomy)) {
                continue;
            }

            // Same as the post-type walk above: an explicit per-taxonomy flag
            // now decides, and an unset flag keeps the previous "included"
            // behaviour (#660).
            if (\ThinkRank\SEO\Content_Type_Settings::is_included_in_sitemap('taxonomy', $taxonomy, $settings)) {
                $taxonomies[] = $taxonomy;
            }
        }

        return array_unique($taxonomies);
    }



    /**
     * Fetch taxonomies using optimized combined query
     *
     * @since 1.0.0
     *
     * @param array $taxonomies Array of taxonomy names to fetch
     * @param array $settings   Sitemap settings
     * @return array Grouped terms by taxonomy
     */
    private function fetch_taxonomies_optimized(array $taxonomies, array $settings): array {
        if (empty($taxonomies)) {
            return [];
        }

        // Parse and validate exclude_terms setting
        $exclude_term_ids = [];
        if (!empty($settings['exclude_terms'])) {
            try {
                $exclude_term_ids = $this->validate_exclude_terms($settings['exclude_terms']);
            } catch (InvalidArgumentException $e) {
                // Continue with empty array on validation failure - error details available in exception
            }
        }

        // A taxonomy hides its empty terms unless keeps_empty_terms() says
        // otherwise, the same per-taxonomy rule as
        // collect_taxonomy_entries_iter(). hide_empty is one flag for a whole
        // get_terms() call, so the two groups are queried separately: one
        // combined query with hide_empty off listed every empty category and
        // tag on a WooCommerce site (#979).
        $keep = array_values(array_filter($taxonomies, [self::class, 'keeps_empty_terms']));
        $query_groups = [
            'hide' => array_values(array_diff($taxonomies, $keep)),
            'keep' => $keep,
        ];

        $all_terms = [];
        foreach ($query_groups as $group => $group_taxonomies) {
            if (empty($group_taxonomies)) {
                continue;
            }

            // Single query for every taxonomy that shares the same rule.
            $terms = get_terms($this->filter_term_query_args([
                'taxonomy'   => $group_taxonomies,
                'hide_empty' => $group === 'hide',
                'exclude'    => $exclude_term_ids,
                'orderby'    => 'taxonomy count',
                'order'      => 'ASC DESC', // Order by taxonomy ASC, then count DESC
            ]));

            if (is_wp_error($terms) || !is_array($terms)) {
                continue;
            }

            $all_terms = array_merge($all_terms, $terms);
        }

        // Drop terms that are not indexable destinations. This path feeds the
        // single general sitemap while collect_taxonomy_entries_iter() feeds
        // the segmented ones, so both need the filter or the two disagree about
        // the same term.
        $all_terms = array_values(array_filter(
            $all_terms,
            static fn($term) => $term instanceof \WP_Term && Indexability::is_indexable_term($term)
        ));

        // Group terms by taxonomy
        return $this->group_terms_by_taxonomy($all_terms);
    }

    /**
     * Group terms by taxonomy
     *
     * @since 1.0.0
     *
     * @param array $terms Array of term objects
     * @return array Grouped terms by taxonomy
     */
    private function group_terms_by_taxonomy(array $terms): array {
        $grouped = [];

        foreach ($terms as $term) {
            $taxonomy = $term->taxonomy;  // ✅ Evidence-based property name

            if (!isset($grouped[$taxonomy])) {
                $grouped[$taxonomy] = [];
            }

            $grouped[$taxonomy][] = $term;
        }

        return $grouped;
    }

    /**
     * Process taxonomy terms to XML entries
     *
     * @since 1.0.0
     *
     * @param array  $terms    Array of term objects
     * @param string $taxonomy Taxonomy name
     * @param array  $settings Sitemap settings
     * @return string XML entries
     */
    private function process_taxonomies_to_xml(array $terms, string $taxonomy, array $settings): string {
        $xml = '';

        foreach ($terms as $term) {
            $url = get_term_link($term);
            if (!is_wp_error($url)) {
                // Omit lastmod for terms (generation time is not a real
                // modification time).
                $lastmod = '';
                $priority = $taxonomy === 'category' ? 0.6 : 0.4;
                $changefreq = 'weekly';

                $xml .= $this->language_entries($url, $lastmod, $priority, $changefreq, [], $term);
            }
        }

        return $xml;
    }

    /**
     * Calculate intelligent priority based on content factors
     *
     * @since 1.0.0
     *
     * @param \WP_Post $post      Post object
     * @param string   $post_type Post type
     * @return float Priority value between 0.1 and 1.0
     */
    private function calculate_intelligent_priority(\WP_Post $post, string $post_type): float {
        $base_priority = $post_type === 'page' ? 0.9 : 0.8;

        // Factors that can adjust priority
        $adjustments = 0;

        // Recent content gets higher priority
        $days_old = (time() - strtotime($post->post_date)) / DAY_IN_SECONDS;
        if ($days_old < 30) {
            $adjustments += 0.1; // Recent content boost
        } elseif ($days_old > 365) {
            $adjustments -= 0.1; // Older content penalty
        }

        // Content length factor
        $content_length = strlen(wp_strip_all_tags($post->post_content));
        if ($content_length > 2000) {
            $adjustments += 0.05; // Comprehensive content boost
        } elseif ($content_length < 500) {
            $adjustments -= 0.1; // Thin content penalty
        }

        // Special page types get higher priority
        if ($post_type === 'page') {
            $page_template = get_page_template_slug($post->ID);
            if (in_array($page_template, ['page-home.php', 'front-page.php'], true) ||
                $this->is_front_page_post($post)) {
                $base_priority = 1.0; // Homepage gets maximum priority
            } elseif (in_array($page_template, ['page-contact.php', 'page-about.php'], true)) {
                $adjustments += 0.05; // Important pages boost
            }
        }

        // Ensure priority stays within valid range
        $final_priority = max(0.1, min(1.0, $base_priority + $adjustments));

        return round($final_priority, 1);
    }

    /**
     * Whether a post is the static front page, in any language.
     *
     * `page_on_front` holds one ID, so a translation of the front page (WPML,
     * Polylang) was scored as an ordinary page. The multilingual manager widens
     * the check through the filter (#1196).
     *
     * @since 2.18.1
     *
     * @param \WP_Post $post Post the entry describes.
     * @return bool
     */
    private function is_front_page_post(\WP_Post $post): bool {
        $is_front = get_option('show_on_front') === 'page'
            && (int) $post->ID === (int) get_option('page_on_front');

        /**
         * Filter whether a sitemap entry is the static front page.
         *
         * @since 2.18.1
         *
         * @param bool     $is_front Whether it is `page_on_front` itself.
         * @param \WP_Post $post     Post the entry describes.
         */
        return (bool) apply_filters('thinkrank_sitemap_is_front_page', $is_front, $post);
    }

    /**
     * Calculate change frequency based on content type and age
     *
     * @since 1.0.0
     *
     * @param \WP_Post $post      Post object
     * @param string   $post_type Post type
     * @return string Change frequency
     */
    private function calculate_change_frequency(\WP_Post $post, string $post_type): string {
        // Pages typically change less frequently
        if ($post_type === 'page') {
            $page_template = get_page_template_slug($post->ID);
            if ($this->is_front_page_post($post)) {
                return 'daily'; // Homepage changes frequently
            } elseif (in_array($page_template, ['page-contact.php', 'page-about.php'], true)) {
                return 'monthly'; // Static pages change monthly
            }
            return 'yearly'; // Other pages change rarely
        }

        // Posts frequency based on age and type
        $days_old = (time() - strtotime($post->post_date)) / DAY_IN_SECONDS;

        if ($days_old < 7) {
            return 'daily'; // Very recent posts
        } elseif ($days_old < 30) {
            return 'weekly'; // Recent posts
        } elseif ($days_old < 365) {
            return 'monthly'; // Older posts
        }

        return 'yearly'; // Very old posts
    }

    /**
     * Determine if content should be included in sitemap
     *
     * @since 1.0.0
     *
     * @param \WP_Post $post Post object
     * @param array $settings Sitemap settings
     * @return bool Whether to include in sitemap
     */
    private function should_include_in_sitemap(\WP_Post $post, array $settings): bool {
        // The WooCommerce cart, checkout and account pages are transactional,
        // never indexable, and generate_default_robots_rules() already emits a
        // Disallow for each of them. Listing them here submitted URLs our own
        // robots.txt blocks, which Search Console reports as "Submitted URL
        // blocked by robots.txt". Yoast and Rank Math exclude the same three.
        if (in_array($post->ID, $this->woocommerce_excluded_page_ids(), true)) {
            return false;
        }

        // Respect user setting for password protected content
        if (!empty($post->post_password) && !empty($settings['exclude_password_protected'])) {
            return false;
        }

        // Only published content belongs in the sitemap. A private post 404s
        // for everyone a crawler could be, so it is never a destination; the
        // "Exclude Private Posts" setting that pretended otherwise was removed
        // (#1326). Content-quality heuristics (length, "demo"/"test"/"sample"
        // in the title, "lorem ipsum" text) were intentionally removed: an XML
        // sitemap should list every indexable published URL. Filtering by
        // description length silently dropped legitimate WooCommerce products
        // with short descriptions, and the substring title match excluded real
        // pages such as "Demo" or "Product Samples". Indexability is governed
        // by noindex directives below, not by heuristics.
        if ($post->post_status !== 'publish') {
            return false;
        }

        // A URL whose page says noindex, or that ThinkRank redirects, is not a
        // destination. Only the per-post noindex used to be read here, so a
        // post type set to No-index still had every item listed, and redirected
        // posts were submitted as "Page with redirect" (#911). The password
        // check stays with the setting above: listing protected posts is a
        // choice this sitemap has always offered. A post whose canonical names
        // another URL is left out too, since its page asks for that one to be
        // indexed instead (#1320).
        if (
            Indexability::is_post_noindexed($post)
            || Indexability::is_post_redirected($post)
            || Indexability::is_post_canonicalized_away($post)
        ) {
            return false;
        }

        return true;
    }

    /**
     * WooCommerce pages that must never reach the sitemap.
     *
     * Resolved through wc_get_page_id() so a store that moved or renamed its
     * cart/checkout/account pages is still matched. Returns an empty list when
     * WooCommerce is not active. Memoised — should_include_in_sitemap() runs
     * once per post.
     *
     * @since 2.0.1
     *
     * @return int[] Page IDs to exclude.
     */
    private function woocommerce_excluded_page_ids(): array {
        if ($this->woocommerce_excluded_page_ids !== null) {
            return $this->woocommerce_excluded_page_ids;
        }

        $ids = [];

        if (function_exists('wc_get_page_id')) {
            foreach (['cart', 'checkout', 'myaccount'] as $page) {
                $id = (int) wc_get_page_id($page);
                // wc_get_page_id() returns -1 when the page is not configured.
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        $this->woocommerce_excluded_page_ids = $ids;

        return $ids;
    }

    /**
     * Count total URLs in sitemap
     *
     * @since 1.0.0
     *
     * @param array $settings Sitemap settings
     * @return int Total URL count
     */
    public function count_sitemap_urls(array $settings): int {
        $count = 1; // Homepage

        if (!empty($settings['include_posts'])) {
            $count += wp_count_posts('post')->publish;
        }

        if (!empty($settings['include_pages'])) {
            $count += wp_count_posts('page')->publish;
        }

        if (!empty($settings['include_categories'])) {
            $count += wp_count_terms(['taxonomy' => 'category', 'hide_empty' => true]);
        }

        if (!empty($settings['include_tags'])) {
            $count += wp_count_terms(['taxonomy' => 'post_tag', 'hide_empty' => true]);
        }

        return $count;
    }

    /**
     * Handle content changes for auto-generation
     *
     * @since 1.0.0
     * @param int      $post_id Post ID
     * @param \WP_Post $post    Post object
     * @return void
     */
    public function handle_content_change(int $post_id, \WP_Post $post): void {
        // Skip if auto-generation is disabled
        if (!$this->should_auto_generate()) {
            return;
        }

        // Skip autosaves and revisions
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        // Only process published content
        if ($post->post_status !== 'publish') {
            return;
        }

        // Check if this post type should trigger regeneration
        if (!$this->should_include_post_type($post->post_type)) {
            return;
        }

        // Schedule debounced regeneration
        $this->schedule_debounced_regeneration();
    }

    /**
     * Queue a rebuild when published content leaves the site.
     *
     * {@see handle_content_change()} returns for anything not published, so a
     * post moved from publish to draft, pending, private or future kept its URL
     * in the sitemap files until unrelated content changed (#1318). Trash is
     * left to the wp_trash_post listener, which already covers it.
     *
     * @since 2.18.0
     * @param string   $new_status New post status.
     * @param string   $old_status Previous post status.
     * @param \WP_Post $post       Post being transitioned.
     * @return void
     */
    public function handle_content_unpublished(string $new_status, string $old_status, \WP_Post $post): void {
        if ($old_status !== 'publish' || $new_status === 'publish' || $new_status === 'trash') {
            return;
        }

        if (!$this->should_auto_generate()) {
            return;
        }

        if (wp_is_post_autosave($post->ID) || wp_is_post_revision($post->ID)) {
            return;
        }

        if (!$this->should_include_post_type($post->post_type)) {
            return;
        }

        $this->schedule_debounced_regeneration();
    }

    /**
     * Handle content deletion for auto-generation
     *
     * @since 1.0.0
     * @param int $post_id Post ID
     * @return void
     */
    public function handle_content_deletion(int $post_id): void {
        // Skip if auto-generation is disabled
        if (!$this->should_auto_generate()) {
            return;
        }

        $post = get_post($post_id);
        if (!$post) {
            return;
        }

        // Check if this post type should trigger regeneration
        if (!$this->should_include_post_type($post->post_type)) {
            return;
        }

        // Schedule debounced regeneration
        $this->schedule_debounced_regeneration();
    }

    /**
     * Handle content change by ID (for untrash, etc.)
     *
     * @since 1.0.0
     * @param int $post_id Post ID
     * @return void
     */
    public function handle_content_change_by_id(int $post_id): void {
        $post = get_post($post_id);
        if ($post) {
            $this->handle_content_change($post_id, $post);
        }
    }

    /**
     * Handle taxonomy changes for auto-generation
     *
     * @since 1.0.0
     * @param int    $term_id  Term ID
     * @param int    $tt_id    Term taxonomy ID
     * @param string $taxonomy Taxonomy slug
     * @return void
     */
    public function handle_taxonomy_change(int $term_id, int $tt_id, string $taxonomy): void {
        // Skip if auto-generation is disabled
        if (!$this->should_auto_generate()) {
            return;
        }

        // Check if this taxonomy should trigger regeneration
        if (!$this->should_include_taxonomy($taxonomy)) {
            return;
        }

        // Schedule debounced regeneration
        $this->schedule_debounced_regeneration();
    }

    /**
     * Check if auto-generation is enabled
     *
     * @since 1.0.0
     * @return bool True if auto-generation is enabled
     */
    private function should_auto_generate(): bool {
        $settings = $this->get_settings('site');

        // Check if sitemap is enabled
        if (empty($settings['enabled'])) {
            return false;
        }

        // Check if auto-generation is enabled
        return !empty($settings['auto_generate']);
    }

    /**
     * Get enabled post types based on settings
     *
     * @since 1.0.0
     * @param array $settings Sitemap settings
     * @return array Array of enabled post types
     */
    private function get_enabled_post_types(array $settings): array {
        $post_types = [];

        // Core post types based on settings
        if (!empty($settings['include_posts'])) {
            $post_types[] = 'post';
        }

        if (!empty($settings['include_pages'])) {
            $post_types[] = 'page';
        }

        // Auto-detect public custom post types that should be included.
        //
        // A custom type's `include_<slug>` / `exclude_<slug>` flag is honoured
        // here (#660). It was previously stored — additional_setting_keys()
        // has always let those keys through — but never read, so a CPT was in
        // the sitemap whatever the setting said. Unset still means included, so
        // a site that never touched the flag is unaffected.
        $custom_post_types = get_post_types([
            'public' => true,
            '_builtin' => false
        ], 'names');

        foreach ($custom_post_types as $post_type) {
            if (!$this->should_include_post_type($post_type)) {
                continue;
            }

            if (\ThinkRank\SEO\Content_Type_Settings::is_included_in_sitemap('post_type', $post_type, $settings)) {
                $post_types[] = $post_type;
            }
        }

        return array_unique($post_types);
    }

    /**
     * Check if post type should trigger regeneration
     *
     * @since 1.0.0
     * @param string $post_type Post type
     * @return bool True if post type should trigger regeneration
     */
    private function should_include_post_type(string $post_type): bool {
        // Match Rank Math: only publicly viewable post types belong in the
        // sitemap (public && publicly_queryable). Additionally skip post types
        // that opt out of front-end search (exclude_from_search => true) — e.g.
        // Templately's internal `templately_library` store — which are template
        // records, not standalone indexable URLs. BetterDocs `docs` and
        // WooCommerce `product` register exclude_from_search => false, so they
        // remain included.
        // The predicate lives in Content_Type_Settings so the matrix can ask
        // the same question before offering a switch for this post type.
        return \ThinkRank\SEO\Content_Type_Settings::sitemap_accepts_post_type($post_type);
    }

    /**
     * Check if taxonomy should trigger regeneration
     *
     * @since 1.0.0
     * @param string $taxonomy Taxonomy slug
     * @return bool True if taxonomy should trigger regeneration
     */
    private function should_include_taxonomy(string $taxonomy): bool {
        // Public taxonomies only, and only the ones this generator can actually
        // emit — the same predicate the content-type matrix asks before it
        // offers a sitemap switch for one (presets still control which
        // sitemaps are created).
        return \ThinkRank\SEO\Content_Type_Settings::sitemap_accepts_taxonomy($taxonomy);
    }

    /**
     * Schedule debounced sitemap regeneration
     *
     * @since 1.0.0
     * @return void
     */
    private function schedule_debounced_regeneration(): void {
        $this->mark_regeneration_pending('content');
        $this->debounce_event('thinkrank_regenerate_sitemap');
    }

    /**
     * Schedule (or keep) the debounced single event behind a regeneration hook.
     *
     * An event that is already due is left alone. WP-Cron only runs when a
     * request arrives, so on a site with DISABLE_WP_CRON, a blocked loopback or
     * little traffic an overdue event can sit in the queue for a long time —
     * clearing and re-scheduling it on every save pushed the rebuild
     * permanently 30 seconds into the future and the sitemap never updated
     * (#629). Debouncing only against an event that has not come due yet keeps
     * the bulk-edit coalescing without starving the rebuild.
     *
     * @since 2.2.1
     * @param string $hook Regeneration hook to debounce.
     * @return void
     */
    private function debounce_event(string $hook): void {
        $next = wp_next_scheduled($hook);

        if ($next !== false) {
            if ($next <= time()) {
                return;
            }

            wp_clear_scheduled_hook($hook);
        }

        wp_schedule_single_event(time() + self::REGENERATION_DEBOUNCE, $hook);
    }

    /**
     * Record that a rebuild is outstanding, so an overdue one can be taken over
     * by a later request and its staleness surfaced in the UI.
     *
     * `since` is the *oldest* outstanding change: it is what the takeover grace
     * and the admin staleness warning are measured from, so successive edits
     * must not push it forward. A settings change outranks a content change —
     * it rebuilds regardless of the auto_generate toggle and handles a sitemap
     * that has just been disabled — so once one is outstanding it stays the
     * recorded source until the rebuild lands.
     *
     * @since 2.2.1
     * @param string $source Either 'content' or 'settings'.
     * @return void
     */
    private function mark_regeneration_pending(string $source): void {
        // Whatever made the static files stale made the rendered ones stale
        // too. Invalidating here rather than only on the rebuild keeps the two
        // delivery modes reacting to exactly the same triggers, which is the
        // only way a dynamic site stays as fresh as a static one (#752).
        $this->flush_dynamic_cache();

        // Read and written under one lock: a rebuild claiming its attempt or
        // clearing the marker reads it too, and whichever wrote second used to
        // put back the copy it read, dropping this edit's revision bump. The
        // rebuild then matched its own revision and cleared a change its files
        // did not include.
        Shared_State::update_option(
            self::REGENERATION_PENDING_OPTION,
            static function ($pending) use ($source): array {
                $pending = is_array($pending) ? $pending : [];

                $since   = !empty($pending['since']) ? (int) $pending['since'] : time();
                $current = isset($pending['source']) ? (string) $pending['source'] : '';
                $source  = ($current === 'settings' || $source === 'settings') ? 'settings' : 'content';

                // Merged so the bookkeeping a rebuild keeps on the marker
                // (`started`, `memory_limit`) survives an edit made while it is
                // outstanding.
                return array_merge($pending, [
                    'since'        => $since,
                    'source'       => $source,
                    'attempts'     => !empty($pending['attempts']) ? (int) $pending['attempts'] : 0,
                    'next_attempt' => !empty($pending['next_attempt'])
                        ? (int) $pending['next_attempt']
                        : time() + self::REGENERATION_TAKEOVER_GRACE,
                    // Bumped on every change so a rebuild can tell whether the
                    // edit it started for is still the newest one outstanding.
                    'revision'     => (!empty($pending['revision']) ? (int) $pending['revision'] : 0) + 1,
                ]);
            },
            true,
            []
        );
    }

    /**
     * The revision of the outstanding rebuild, for
     * {@see mark_regeneration_complete()} to compare against once it is done.
     *
     * @since 2.2.1
     * @return int Current revision, 0 when nothing is outstanding.
     */
    private function current_regeneration_revision(): int {
        $pending = get_option(self::REGENERATION_PENDING_OPTION, []);

        return (is_array($pending) && !empty($pending['revision'])) ? (int) $pending['revision'] : 0;
    }

    /**
     * Clear the outstanding-rebuild marker and any recorded failure.
     *
     * Public because a manual generation satisfies whatever the automatic path
     * was still waiting to write.
     *
     * @since 2.2.1
     * @return void
     */
    public function mark_regeneration_complete(?int $revision = null): void {
        // The write succeeded, so whatever failure was on record is history.
        if (get_option(self::REGENERATION_ERROR_OPTION, null) !== null) {
            delete_option(self::REGENERATION_ERROR_OPTION);
        }

        // Every finished rebuild passes here: a settings save, a content
        // change, a switch of delivery mode, a manual generate. A physical
        // robots.txt lists the sitemaps as they were at the last robots save,
        // so bring it in step with what was just published (#994). A no-op
        // unless the file is ThinkRank's, management is on and it differs.
        if (class_exists('ThinkRank\\SEO\\Site_Identity_Manager')) {
            Site_Identity_Manager::refresh_robots_txt_file();
        }

        // Under the marker's lock, so an edit landing now either bumps the
        // revision before this comparison or writes a fresh marker after the
        // delete; never between the read and the delete, where it was lost.
        Shared_State::update_option(
            self::REGENERATION_PENDING_OPTION,
            static function ($pending) use ($revision) {
                if ($pending === null) {
                    return Shared_State::KEEP;
                }

                // A change that landed while this rebuild was running is not
                // covered by the files it just wrote, so it has to stay
                // outstanding: otherwise, on a site where WP-Cron never fires,
                // clearing the marker would strand it exactly the way #629
                // stranded everything.
                if (
                    $revision !== null
                    && is_array($pending)
                    && (int) ($pending['revision'] ?? 0) !== $revision
                ) {
                    // This attempt succeeded, so drop what it claimed: the
                    // newer change waits the grace a fresh edit gets, not a
                    // failure backoff it never earned. Not zero: that edit
                    // queued its own debounced event, and a marker due at once
                    // had the next admin request rebuild in its shutdown and
                    // the event rebuild again seconds later.
                    unset($pending['started'], $pending['memory_limit']);
                    $pending['attempts']     = 0;
                    $pending['next_attempt'] = time() + self::REGENERATION_TAKEOVER_GRACE;

                    return $pending;
                }

                return Shared_State::DELETE;
            },
            true,
            null
        );
    }

    /**
     * Record the attempt that is about to run before it runs.
     *
     * A PHP fatal — the memory limit or max_execution_time — is not a
     * Throwable, so no catch or finally around the generation runs when the
     * process dies, and a failure recorded afterwards was never recorded at
     * all: `attempts` stayed 0, the backoff never applied, and the next request
     * started the same doomed rebuild again (a fatal every few minutes for as
     * long as an admin was logged in). Claiming the attempt up front makes the
     * backoff hold even when nothing after this line gets to run, and leaves a
     * `started` stamp the next attempt can recognise as an interrupted one.
     *
     * @since 2.10.1
     * @return void
     */
    private function claim_regeneration_attempt(): void {
        // Under the marker's lock and from its committed value: the copy this
        // request read when it decided to rebuild can be older than an edit
        // made since, and writing it back undid that edit's revision bump.
        Shared_State::update_option(
            self::REGENERATION_PENDING_OPTION,
            function ($pending) {
                // Nothing outstanding (e.g. a manual generation already
                // satisfied it): there is no marker to retry from, so nothing
                // to claim.
                if (!is_array($pending) || empty($pending['since'])) {
                    return Shared_State::KEEP;
                }

                if (!empty($pending['started'])) {
                    // The previous attempt claimed itself and never reported back.
                    update_option(
                        self::REGENERATION_ERROR_OPTION,
                        [
                            'message'  => __('The previous automatic sitemap rebuild stopped before it finished, most likely because PHP ran out of memory or time. It is retried with a growing delay. If this keeps happening, raise the PHP memory_limit or max_execution_time, or run WP-Cron from a system cron.', 'thinkrank'),
                            'source'   => isset($pending['source']) ? (string) $pending['source'] : 'content',
                            'attempts' => !empty($pending['attempts']) ? (int) $pending['attempts'] : 1,
                            'time'     => (int) $pending['started'],
                        ],
                        false
                    );
                }

                $attempts = (!empty($pending['attempts']) ? (int) $pending['attempts'] : 0) + 1;

                $pending['attempts']     = $attempts;
                $pending['next_attempt'] = time() + $this->regeneration_backoff($attempts);
                $pending['started']      = time();

                return $pending;
            },
            true,
            null
        );
    }

    /**
     * Delay before the next takeover after the given number of attempts.
     *
     * @since 2.10.1
     * @param int $attempts Attempts made so far (1 or more).
     * @return int Seconds.
     */
    private function regeneration_backoff(int $attempts): int {
        return (int) min(
            self::REGENERATION_TAKEOVER_GRACE * (2 ** min(max($attempts, 1), 10)),
            self::REGENERATION_MAX_BACKOFF
        );
    }

    /**
     * Record a failed regeneration instead of discarding it.
     *
     * Keeps the pending marker in place so the rebuild is retried, but backs the
     * next attempt off exponentially (capped) so a persistently failing
     * generation cannot run on every admin request.
     *
     * @since 2.2.1
     * @since 2.10.1 Accepts the memory limit a rebuild had to stop short of, and
     *              does not count an attempt claim_regeneration_attempt()
     *              already counted.
     * @param string   $message      Failure detail.
     * @param string   $source       Either 'content' or 'settings'.
     * @param int|null $memory_limit Memory limit (bytes) the rebuild stopped
     *                               short of, when that was the failure.
     * @return void
     */
    private function record_regeneration_failure(string $message, string $source, ?int $memory_limit = null): void {
        $attempts = 1;

        // Under the marker's lock, from its committed value, so an edit that
        // bumped the revision while this rebuild ran is not written over.
        Shared_State::update_option(
            self::REGENERATION_PENDING_OPTION,
            function ($pending) use ($source, $memory_limit, &$attempts): array {
                $pending  = is_array($pending) ? $pending : [];
                $attempts = !empty($pending['attempts']) ? (int) $pending['attempts'] : 0;

                // An attempt that claimed itself up front has already been counted.
                if (empty($pending['started'])) {
                    $attempts++;
                }
                $attempts = max($attempts, 1);

                $backoff = $this->regeneration_backoff($attempts);

                // Same precedence mark_regeneration_pending() enforces: a
                // settings rebuild outranks a content one and must not be
                // downgraded by a failed attempt. Overwriting it routed the
                // retry back through the content path, where
                // should_auto_generate() can be false and the completion marker
                // then discards the settings rebuild entirely. Only the
                // outstanding rebuild is upgraded; the recorded error keeps
                // reporting whichever attempt actually failed.
                $current        = isset($pending['source']) ? (string) $pending['source'] : '';
                $pending_source = ($current === 'settings' || $source === 'settings') ? 'settings' : 'content';

                $marker = [
                    'since'        => !empty($pending['since']) ? (int) $pending['since'] : time(),
                    'source'       => $pending_source,
                    'attempts'     => $attempts,
                    'next_attempt' => time() + $backoff,
                    'revision'     => !empty($pending['revision']) ? (int) $pending['revision'] : 0,
                ];

                // Remembered so has_memory_for_retry() can keep requests with
                // no more memory than this from repeating the same attempt.
                if ($memory_limit !== null && $memory_limit > 0) {
                    $marker['memory_limit'] = $memory_limit;
                }

                return $marker;
            },
            true,
            []
        );

        update_option(
            self::REGENERATION_ERROR_OPTION,
            [
                'message'  => $message,
                'source'   => $source,
                'attempts' => $attempts,
                'time'     => time(),
            ],
            false
        );

        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log(sprintf('ThinkRank: sitemap %s regeneration failed — %s', $source, $message));
        }
    }

    /**
     * Is a rebuild outstanding and past the point where WP-Cron should have run
     * it?
     *
     * Deliberately cheap — one autoloaded option read — because it is consulted
     * on every admin request to decide whether the takeover is needed.
     *
     * @since 2.2.1
     * @return bool True when a request should rebuild the sitemap itself.
     */
    public static function has_overdue_regeneration(): bool {
        $pending = get_option(self::REGENERATION_PENDING_OPTION, []);

        if (!is_array($pending) || empty($pending['since'])) {
            return false;
        }

        $due = !empty($pending['next_attempt'])
            ? (int) $pending['next_attempt']
            : (int) $pending['since'] + self::REGENERATION_TAKEOVER_GRACE;

        return time() >= $due;
    }

    /**
     * Rebuild the sitemap in-request when WP-Cron has not delivered.
     *
     * Hooked on `shutdown` for admin, REST and CLI requests only (see
     * Plugin::register_sitemap_cron_listeners()), so the work happens after the
     * response has been sent and never adds latency to a visitor page view.
     *
     * @since 2.2.1
     * @return void
     */
    public function run_overdue_regeneration(): void {
        if (!self::has_overdue_regeneration()) {
            return;
        }

        $pending = get_option(self::REGENERATION_PENDING_OPTION, []);
        $pending = is_array($pending) ? $pending : [];
        $source  = isset($pending['source']) ? (string) $pending['source'] : 'content';

        // Cron is running and its own event for this rebuild is still queued
        // and due: it is about to do exactly this work. Only then — an event
        // that has already been consumed (e.g. it fired while another process
        // held the generation lock) is never re-queued, and returning here
        // unconditionally left the rebuild to requests that could not finish it.
        if (wp_doing_cron()) {
            $hook = $source === 'settings' ? 'thinkrank_regenerate_sitemap_settings' : 'thinkrank_regenerate_sitemap';
            $next = wp_next_scheduled($hook);

            if ($next !== false && $next <= time()) {
                return;
            }
        }

        // The last attempt had to stop short of this process's memory limit.
        // Retrying at the same (or a lower) limit only repeats that, so leave
        // the rebuild to a process with more room — WP-CLI, a system cron, or a
        // host with a higher limit — instead of burning it on every request.
        if (!$this->has_memory_for_retry($pending)) {
            return;
        }

        if ($source === 'settings') {
            $this->regenerate_sitemap_from_settings();
            return;
        }

        $this->auto_regenerate_sitemap();
    }

    /**
     * Acquire the shared generation lock.
     *
     * @since 2.2.1
     * @return bool True when this process may generate.
     */
    private function acquire_generation_lock(): bool {
        $this->generation_owner = self::claim_generation_lock();

        return '' !== $this->generation_owner;
    }

    /**
     * Release the shared generation lock, if this process still holds it.
     *
     * @since 2.2.1
     * @return void
     */
    private function release_generation_lock(): void {
        self::release_generation_lock_as($this->generation_owner);
        $this->generation_owner = '';
    }

    /**
     * Take the generation lock for one generation.
     *
     * Checked and taken in one locked step: a get_transient() check then
     * set_transient() let two rebuilds that checked together both write. The
     * claim carries a token so it can only be released by the generation that
     * took it (review on #965): a generation that overran the lock's lifetime
     * used to delete the lock a successor had taken since, and a third could
     * then start alongside the successor. The REST generate endpoint takes the
     * same lock through here.
     *
     * @since 2.19.0
     *
     * @return string The owner token, or '' when another generation holds the lock.
     */
    public static function claim_generation_lock(): string {
        $owner = Shared_State::owner_token();

        return Shared_State::claim_transient(self::GENERATION_LOCK_TRANSIENT, 5 * MINUTE_IN_SECONDS, $owner) ? $owner : '';
    }

    /**
     * Release the generation lock taken with {@see self::claim_generation_lock()}.
     *
     * A no-op for an empty token (the lock was never taken) and for a lock a
     * successor holds now.
     *
     * @since 2.19.0
     *
     * @param string $owner The token claim_generation_lock() returned.
     * @return void
     */
    public static function release_generation_lock_as(string $owner): void {
        Shared_State::release_transient(self::GENERATION_LOCK_TRANSIENT, $owner);
    }

    /**
     * This process's PHP memory limit in bytes.
     *
     * @since 2.10.1
     * @return int Bytes, or -1 when unlimited (or unreadable).
     */
    private function current_memory_limit(): int {
        $limit = (string) ini_get('memory_limit');

        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $bytes = (int) wp_convert_hr_to_bytes($limit);

        return $bytes > 0 ? $bytes : -1;
    }

    /**
     * May this process retry a rebuild that last stopped at the memory limit?
     *
     * Raises the limit the way wp-admin does first, so a request that can get
     * more room than the failed attempt had is still allowed to try.
     *
     * @since 2.10.1
     * @param array $pending The pending marker.
     * @return bool True when there is no recorded memory failure, or this
     *              process has more memory than the attempt that failed.
     */
    private function has_memory_for_retry(array $pending): bool {
        if (empty($pending['memory_limit'])) {
            return true;
        }

        wp_raise_memory_limit('admin');

        $limit = $this->current_memory_limit();

        return $limit === -1 || $limit > (int) $pending['memory_limit'];
    }

    /**
     * Release what one walked chunk left behind.
     *
     * Hydrating a chunk through get_posts()/get_terms() also stores every
     * object and its meta in the in-process object cache, which nothing
     * empties until the request ends. Unsetting the chunk therefore freed
     * nothing, and the walk grew with the size of the site instead of the size
     * of a chunk — about 1.3 GB on a 45k-post site.
     *
     * A persistent object cache that supports it drops only its in-process
     * copy (`flush_runtime`); the shared store keeps its data. WordPress's
     * default cache has no shared store, and flushing it would empty every
     * group for the rest of the request (options, the queried object, other
     * plugins' data), so there only the chunk's own entries are deleted. A
     * persistent cache without `flush_runtime` is left alone: deleting from it
     * would evict the objects for every other request too.
     *
     * @since 2.10.1
     * @param int   $chunk_start memory_get_usage(true) before the chunk was hydrated.
     * @param array $groups      Cache groups keyed by the chunk's object IDs.
     * @param int[] $ids         The chunk's object IDs, plus any objects it
     *                           hydrated under their own (featured images).
     * @return void
     * @throws \Error See assert_memory_headroom().
     */
    private function release_walk_memory(int $chunk_start, array $groups, array $ids): void {
        // What one chunk costs before it is released: the margin the next one
        // needs. Measured in the same real allocated size assert_memory_headroom()
        // compares against the limit, so the two are the same unit.
        $this->walk_chunk_cost = max($this->walk_chunk_cost, memory_get_usage(true) - $chunk_start);

        // Reading a post's images asks Builder_Content whether Bricks owns it,
        // which memoises the resolved tree (or an empty entry) per post for
        // the rest of the request. Nothing in a later chunk reads this chunk's
        // trees back, so keeping them would make the walk grow with the size
        // of the site again (review on #1407).
        Builder_Content::flush_bricks_cache();

        if (wp_using_ext_object_cache()) {
            if (
                function_exists('wp_cache_supports')
                && wp_cache_supports('flush_runtime')
                && function_exists('wp_cache_flush_runtime')
            ) {
                wp_cache_flush_runtime();
            }
        } elseif (!empty($ids)) {
            foreach ($groups as $group) {
                wp_cache_delete_multiple($ids, $group);
            }
        }

        $this->assert_memory_headroom();
    }

    /**
     * Cache groups get_posts() fills per post for the given post types.
     *
     * The post, its meta, and one relationships group per taxonomy the post
     * type uses (update_object_term_cache()). Term objects themselves are
     * bounded by the number of terms, not posts, so they are left cached.
     *
     * @since 2.10.1
     * @param string[] $post_types Post types being walked.
     * @return string[] Cache groups keyed by post ID.
     */
    private function chunk_post_cache_groups(array $post_types): array {
        $groups = ['posts', 'post_meta'];

        foreach (get_object_taxonomies($post_types) as $taxonomy) {
            $groups[] = $taxonomy . '_relationships';
        }

        return array_values(array_unique($groups));
    }

    /**
     * Stop an automatic rebuild before the memory limit rather than at it.
     *
     * A PHP memory fatal skips every catch and finally, so the lock, the
     * failure record and the backoff are all lost with it, while stopping here
     * is an ordinary, fully recorded failure. Checked before each chunk is
     * hydrated, against a margin of at least the largest chunk seen so far.
     *
     * It throws an \Error, not an \Exception, on purpose: the per-segment
     * catch (\Exception) blocks in generate_multiple_sitemaps() would otherwise
     * swallow it and carry on — writing an index without the aborted segments
     * and then pruning their files as orphans. Only the automatic rebuild's
     * catch (\Throwable) is meant to see it.
     *
     * @since 2.10.1
     * @return void
     * @throws \Error When the automatic rebuild is close to the memory limit.
     */
    private function assert_memory_headroom(): void {
        if (!$this->memory_guard) {
            return;
        }

        $limit = $this->current_memory_limit();
        if ($limit === -1) {
            return;
        }

        // A fifth of the limit (at least 32 MB) for writing the files, or one
        // and a half of the costliest chunk if that is more — and never more
        // than half the limit either way. Without that outer cap a single
        // anomalously expensive chunk (500 posts of serialised page-builder or
        // ACF meta reaches hundreds of megabytes) puts the margin above the
        // limit itself, so every later check aborts at any usage at all, the
        // failure records this process's limit, and has_memory_for_retry()
        // then refuses every process that has the same limit. A site that
        // never actually ran out of memory would stop rebuilding until WP-CLI
        // or a system cron happened to run.
        $headroom = (int) min(
            max(
                min(max($limit * 0.2, 32 * MB_IN_BYTES), $limit * 0.5),
                $this->walk_chunk_cost * 1.5
            ),
            $limit * 0.5
        );

        // The real allocated size, which is what PHP enforces memory_limit
        // against; memory_get_usage(false) reports only what is handed out of
        // those allocations and so understates the margin by the allocator's
        // slack.
        $usage = memory_get_usage(true);

        if ($usage > $limit - $headroom) {
            throw new \Error(
                sprintf(
                    /* translators: 1: memory in use, 2: PHP memory limit. */
                    esc_html__('The sitemap rebuild was stopped at %1$s of the %2$s PHP memory limit, before PHP would have run out of memory. It will be retried by a process with more memory (WP-CLI or a system cron). To let it finish in the admin, raise the PHP memory_limit.', 'thinkrank'),
                    esc_html((string) size_format($usage)),
                    esc_html((string) size_format($limit))
                ),
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an integer class constant, not output.
                self::MEMORY_ABORT_CODE
            );
        }
    }

    /**
     * Run an automatic rebuild's generation with the fatal-safe bookkeeping.
     *
     * @since 2.10.1
     * @param array $settings Sitemap settings.
     * @return bool Whatever generate_and_save() returned.
     * @throws \Throwable Whatever generation throws, after the memory guard is
     *                    switched back off.
     */
    private function generate_for_regeneration(array $settings): bool {
        // Same headroom wp-admin gives itself; a no-op when the limit is
        // already higher or unlimited.
        wp_raise_memory_limit('admin');

        $this->claim_regeneration_attempt();
        $this->memory_guard    = true;
        $this->walk_chunk_cost = 0;

        try {
            return $this->generate_and_save($settings);
        } finally {
            $this->memory_guard = false;
        }
    }

    /**
     * Record a failure thrown by an automatic rebuild.
     *
     * @since 2.10.1
     * @param \Throwable $e      What was thrown.
     * @param string     $source Either 'content' or 'settings'.
     * @return void
     */
    private function record_thrown_regeneration_failure(\Throwable $e, string $source): void {
        $memory_limit = null;

        if ($e instanceof \Error && $e->getCode() === self::MEMORY_ABORT_CODE) {
            $memory_limit = $this->current_memory_limit();
            $memory_limit = $memory_limit > 0 ? $memory_limit : null;
        }

        $this->record_regeneration_failure($e->getMessage(), $source, $memory_limit);
    }

    /**
     * Report how automatic regeneration is faring, for the admin UI.
     *
     * The feature used to fail invisibly: `last_generated` simply stopped
     * advancing and nothing drew attention to it (#629).
     *
     * @since 2.2.1
     * @return array Health payload.
     */
    public function get_regeneration_health(): array {
        $settings = $this->get_settings('site');
        $pending  = get_option(self::REGENERATION_PENDING_OPTION, []);
        $pending  = is_array($pending) ? $pending : [];
        $error    = get_option(self::REGENERATION_ERROR_OPTION, []);
        $error    = is_array($error) ? $error : [];

        $since = !empty($pending['since']) ? (int) $pending['since'] : 0;

        $next_scheduled = wp_next_scheduled('thinkrank_regenerate_sitemap');
        if ($next_scheduled === false) {
            $next_scheduled = wp_next_scheduled('thinkrank_regenerate_sitemap_settings');
        }

        return [
            'auto_generate'   => !empty($settings['auto_generate']),
            'last_generated'  => $settings['last_generated'] ?? '',
            'pending_since'   => $since ? gmdate('c', $since) : null,
            'pending_seconds' => $since ? max(0, time() - $since) : 0,
            'next_scheduled'  => $next_scheduled ? gmdate('c', (int) $next_scheduled) : null,
            'cron_disabled'   => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'stale'           => $this->is_sitemap_stale($settings),
            'last_error'      => !empty($error['message'])
                ? [
                    'message' => (string) $error['message'],
                    'source'  => isset($error['source']) ? (string) $error['source'] : 'content',
                    'time'    => !empty($error['time']) ? gmdate('c', (int) $error['time']) : null,
                ]
                : null,
        ];
    }

    /**
     * Has published content changed since the served sitemap was last written?
     *
     * Uses core's cached last-modified lookup, which only considers published
     * posts — the same content the sitemap covers.
     *
     * @since 2.2.1
     * @param array $settings Sitemap settings.
     * @return bool True when the sitemap is behind the content.
     */
    private function is_sitemap_stale(array $settings): bool {
        if (empty($settings['enabled']) || empty($settings['last_generated'])) {
            // Never generated is already reported separately by the UI.
            return false;
        }

        $generated = strtotime((string) $settings['last_generated']);
        if (!$generated) {
            return false;
        }

        $modified = get_lastpostmodified('gmt');
        if (!$modified) {
            return false;
        }

        $modified = strtotime($modified . ' UTC');
        if (!$modified) {
            return false;
        }

        // A minute of slack keeps a rebuild that ran alongside the edit from
        // reporting itself as stale.
        return $modified > ($generated + MINUTE_IN_SECONDS);
    }

    /**
     * Public entry point to debounce-rebuild the sitemap after a settings change
     * (e.g. toggling inclusion rules via REST or the MCP ability), so the served
     * file reflects the new settings instead of going stale until a content edit.
     *
     * @return void
     */
    public function schedule_regeneration(): void {
        // Debounce against rapid successive saves, but use the settings-specific
        // hook so the rebuild runs regardless of the auto_generate toggle (which
        // only governs content-change-triggered regeneration).
        $this->mark_regeneration_pending('settings');
        $this->debounce_event('thinkrank_regenerate_sitemap_settings');
    }

    /**
     * Rebuild the served sitemap after an explicit settings change.
     *
     * Unlike {@see auto_regenerate_sitemap()}, this is NOT gated on the
     * auto_generate setting: the user deliberately changed inclusion rules and
     * expects the served file to reflect them even if content-triggered
     * auto-generation is turned off. Still respects the master `enabled` flag.
     *
     * @since 2.10.0 Reports whether the served sitemap was actually rebuilt, so
     *              a caller can say so rather than assume it (#764). Existing
     *              callers that ignore the return are unaffected.
     *
     * @return bool True when the served sitemap now reflects the settings.
     */
    public function regenerate_sitemap_from_settings(): bool {
        if (!$this->acquire_generation_lock()) {
            // A manual generation (or another request's takeover) is already
            // writing the files; the pending marker survives so this rebuild is
            // retried rather than lost.
            return false;
        }

        try {
            $settings = $this->get_settings('site');
            if (empty($settings['enabled'])) {
                // The sitemap was disabled: remove the previously generated static
                // files so the web server stops serving a stale sitemap that
                // crawlers would otherwise keep fetching.
                //
                // A file that could not be removed is still being served, so
                // this is not a success. Reporting one here would tell a caller
                // the sitemap was gone while the web server kept answering with
                // it, which is the failure this return value exists to prevent
                // (#764).
                $removal = $this->delete_published_sitemaps($settings);
                $stuck   = is_array($removal['failed'] ?? null) ? $removal['failed'] : [];

                if (!empty($stuck)) {
                    $this->record_regeneration_failure(
                        $this->stuck_files_message($stuck, true),
                        'settings'
                    );

                    return false;
                }

                $this->mark_regeneration_complete();

                return true;
            }

            $revision = $this->current_regeneration_revision();

            if ('dynamic' === $this->resolve_delivery_mode($settings)) {
                // Returns false when a static file is stuck in the web root:
                // the server keeps serving that file in preference to WordPress,
                // so the switch has not taken effect (#764).
                return $this->switch_to_dynamic_delivery($settings, $revision, 'settings');
            }

            if ($this->generate_for_regeneration($settings)) {
                $this->mark_regeneration_complete($revision);

                return true;
            }

            $this->record_regeneration_failure(
                $this->write_failure_message(),
                'settings'
            );

            return false;
        } catch (\Throwable $e) {
            $this->record_thrown_regeneration_failure($e, 'settings');

            return false;
        } finally {
            $this->release_generation_lock();
        }
    }

    /**
     * When a rebuild has been outstanding since, or 0 when none is.
     *
     * Lets a caller report an honest "saved, but the served file has not caught
     * up yet" instead of a bare success (#764).
     *
     * @since 2.10.0
     * @return int Unix timestamp, or 0 when nothing is pending.
     */
    public static function regeneration_pending_since(): int {
        $pending = get_option(self::REGENERATION_PENDING_OPTION, []);

        if (!is_array($pending) || empty($pending['since'])) {
            return 0;
        }

        return (int) $pending['since'];
    }

    /**
     * Remove every static sitemap file ThinkRank publishes to the web root.
     *
     * Called when the sitemap feature is disabled, by the cleanup route, and by
     * both removal paths, so /sitemap.xml, /sitemap_index.xml, the segmented
     * children (incl. paginated -N pages), and /local-sitemap.xml stop being
     * served. Only ThinkRank's own filenames are targeted; WordPress core's
     * wp-sitemap.xml and any other plugin's sitemap in the web root are left
     * untouched.
     *
     * @since 1.31.0 Returns the filenames removed, and accepts the settings to
     *               derive them from, so a caller that already read them (and
     *               needs to report what went) does not have to re-read or
     *               re-derive the name list.
     * @since 2.1.0  Delegates to thinkrank_webroot_delete_sitemaps(). Uninstall
     *               needs the same removal but has no autoloader to reach this
     *               class, so the logic moved to includes/cleanup-webroot.php
     *               and this stays as the in-plugin entry point.
     *
     * @param array|null $settings Optional. Sitemap settings; defaults to the
     *                             saved site settings.
     * @return array{deleted: string[], failed: string[]} Basenames removed, and
     *                             those that existed but could not be removed.
     */
    public function delete_published_sitemaps(?array $settings = null): array {
        return thinkrank_webroot_delete_sitemaps($settings ?? $this->get_settings('site'));
    }

    /**
     * Every child-sitemap filename this site could have published.
     *
     * @since 1.31.0
     * @since 2.1.0 Delegates to thinkrank_webroot_segment_filenames().
     *
     * @param array $settings Sitemap settings (read for `custom_url_pattern`).
     * @return string[] Basenames, e.g. ['sitemap-posts.xml', 'sitemap-pages.xml'].
     */
    private function publishable_segment_filenames(array $settings): array {
        return thinkrank_webroot_segment_filenames($settings);
    }

    /**
     * Can this web-root file be shown to be a sitemap ThinkRank wrote?
     *
     * The generator deletes as often as cleanup does — a segment that dropped
     * out of the set, a pagination page beyond the new count, the local sitemap
     * after the business identity was cleared — and until 2.1.1 it did all
     * three by filename alone. That is the #515 bug on a far more frequent
     * trigger: our names are the canonical ones, so an ordinary regeneration
     * (post save, term change, settings save) destroyed RankMath's
     * `sitemap-tags.xml` and `local-sitemap.xml` with no deactivation involved.
     *
     * Every name the generator derives comes from the current settings — the
     * url pattern, the configured `sitemap_urls`, `local-sitemap.xml` — but the
     * ownership test is still asked with `$name_derived = false`, which switches
     * off the legacy fallback for the whole generator side.
     *
     * The fallback exists to recover a pre-2.1.1 file written with
     * `enable_styling` off, which carries neither marker. That recovery belongs
     * to the once-off cleanup paths. Here it can only do harm: this method runs
     * on every post save, and everything this version writes carries
     * THINKRANK_SITEMAP_MARKER, so after the site's first regeneration an
     * unmarked file at one of our names is by definition somebody else's — and
     * deleting it on an ordinary regeneration is #515 through the more common
     * door. The cost is a stale unmarked segment left on disk until deactivation
     * picks it up, which is the safe direction to fail in.
     *
     * @since 2.1.1
     *
     * @param string $path     Absolute path to a file in the web root.
     * @param array  $settings Sitemap settings.
     * @return bool True when the file may be deleted.
     */
    private function webroot_sitemap_is_ours(string $path, array $settings): bool {
        return thinkrank_webroot_sitemap_is_ours($path, $settings, false);
    }

    /**
     * Auto-regenerate sitemap (called by scheduled action)
     *
     * @since 1.0.0
     * @return void
     */
    public function auto_regenerate_sitemap(): void {
        if (!$this->acquire_generation_lock()) {
            // A manual generation (or another request's takeover) is already
            // writing the files; the pending marker survives so this rebuild is
            // retried rather than lost.
            return;
        }

        try {
            // Double-check that auto-generation is still enabled
            if (!$this->should_auto_generate()) {
                // Nothing outstanding can be delivered while the feature is off,
                // so drop the marker rather than let the takeover retry forever.
                $this->mark_regeneration_complete();
                return;
            }

            $revision = $this->current_regeneration_revision();
            $settings = $this->get_settings('site');

            // See regenerate_sitemap_from_settings(): nothing to write.
            if ('dynamic' === $this->resolve_delivery_mode($settings)) {
                $this->switch_to_dynamic_delivery($settings, $revision, 'content');
                return;
            }

            if ($this->generate_for_regeneration($settings)) {
                $this->mark_regeneration_complete($revision);
            } else {
                // Previously this returned quietly and last_generated simply
                // stopped advancing, leaving the site owner with no way to learn
                // the sitemap had stopped updating (#629).
                $this->record_regeneration_failure(
                    $this->write_failure_message(),
                    'content'
                );
            }
        } catch (\Throwable $e) {
            $this->record_thrown_regeneration_failure($e, 'content');
        } finally {
            $this->release_generation_lock();
        }
    }

    /**
     * Build and write the sitemap files for the given settings.
     *
     * Segmented files plus an index when the settings configure one, a single
     * file otherwise, and the standalone local business sitemap either way.
     * Records `last_generated` so the UI's "View Generated Sitemaps" links
     * unlock, mirroring the manual generate endpoint.
     *
     * @since 1.17.0
     * @param array $settings Sitemap settings.
     * @return bool True when the sitemap files were written.
     */
    public function generate_and_save(array $settings): bool {
        // Dynamic delivery publishes no files, so writing them here would put a
        // static copy back in the web root for the server to serve in place of
        // the dynamic route. Guarding at each call site left gaps — the
        // snapshot migrator's post-import regeneration had none — so the rule
        // lives with the writing instead.
        //
        // `is_collecting()` is the exception that makes dynamic delivery work
        // at all: render_document() and collect_documents() reach this same
        // method with the writer swapped for a collector, and that is precisely
        // the dynamic build. Only a real write is skipped.
        if (!$this->is_collecting() && 'dynamic' === $this->resolve_delivery_mode($settings)) {
            // Whatever prompted this call changed the sitemap's content, so the
            // rendered copies must not outlive it.
            $this->flush_dynamic_cache();

            return true;
        }

        // Index mode is driven by the use_sitemap_index toggle (not merely by how
        // many sitemap_urls happen to be configured). When the toggle is on but
        // no child sitemaps are set up yet, synthesize the per-type segmented set
        // so we emit a real <sitemapindex> with paginated children instead of a
        // flat urlset misnamed sitemap_index.xml.
        $settings = $this->maybe_promote_to_index($settings);

        if (!empty($settings['use_sitemap_index']) || count((is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : [])) > 1) {
            $results = $this->generate_multiple_sitemaps($settings);
            $written = !empty($results['success']);
        } else {
            $xml = $this->generate_sitemap($settings);
            $primary = $this->get_primary_sitemap_filename($settings);
            $written = $this->save_sitemap_to_file($xml, $primary);

            // Local business sitemap is a standalone file, regenerated on the
            // single-sitemap path too (this is the default mode).
            $this->regenerate_local_sitemap($settings);

            // Switching out of index mode leaves sitemap_index.xml and every
            // child on disk, still served and never refreshed again. The index
            // path already prunes what it no longer owns; this path never did,
            // so the site kept serving two sitemap trees (#563). Ownership is
            // still tested per file, so another plugin's sitemap at one of our
            // names is never touched (#515).
            $this->prune_orphaned_segments($settings, [['filename' => basename($primary)]]);
        }

        // last_generated describes what is on disk. A dynamic render publishes
        // nothing, so advancing it would report a static publication that never
        // happened and would let primary_sitemap_file_exists() callers believe
        // there is a file to serve.
        if ($written && !$this->is_collecting()) {
            $settings['last_generated'] = gmdate('c');
            $this->save_settings('site', null, $settings);

            // A build that ran out of time to check what a visitor is served
            // wrote files missing images it never checked (#1848).
            $this->follow_up_partial_build();
        }

        return $written;
    }

    /**
     * Whether this instance is rendering documents rather than publishing them.
     *
     * @since 2.9.0
     *
     * @return bool
     */
    private function is_collecting(): bool {
        return $this->document_sink !== null;
    }

    /**
     * Complete a regeneration that delivers dynamically, retiring stale files.
     *
     * Dynamic delivery renders nothing to disk, but that is only half the job.
     * A web server hands back an existing `/sitemap.xml` without ever loading
     * WordPress, so any file left over from a previous static generation goes on
     * being served forever and {@see \ThinkRank\Frontend\SEO_Manager
     * ::maybe_serve_sitemap()} is never reached. Switching to dynamic while
     * leaving those files in place would therefore appear to do nothing at all.
     *
     * Both transitions matter and they differ:
     *
     * - An explicit switch to `dynamic` happens on a site whose root is usually
     *   still writable, so the files can simply be removed.
     * - An `auto` site that becomes read-only cannot remove them, because
     *   deleting an entry needs write permission on the directory that holds
     *   it. There the stale sitemap really is stuck in front of us, and the
     *   honest outcome is a recorded failure naming it rather than a rebuild
     *   reported as complete (#754 review).
     *
     * Ownership is tested per file by the shared helper, so another plugin's
     * sitemap at one of our names is never deleted (#515).
     *
     * @since 2.9.0
     *
     * @param array  $settings Sitemap settings.
     * @param int    $revision Revision this rebuild is completing.
     * @param string $source   'settings' or 'content', for the failure record.
     * @return void
     */
    private function switch_to_dynamic_delivery(array $settings, int $revision, string $source): bool {
        $this->flush_dynamic_cache();

        $removal = $this->delete_published_sitemaps($settings);
        $stuck = is_array($removal['failed'] ?? null) ? $removal['failed'] : [];

        if (!empty($stuck)) {
            $this->record_regeneration_failure($this->stuck_files_message($stuck), $source);

            return false;
        }

        $this->mark_regeneration_complete($revision);

        return true;
    }

    /**
     * Why a stale file left in the web root means the change has not landed.
     *
     * Shared by every path that removes published files, so they cannot
     * describe the same situation differently (#764).
     *
     * The two situations that reach it differ in what WordPress is doing, and
     * the message has to say which. After a switch to dynamic delivery
     * WordPress IS serving the sitemap and the files shadow it. After the
     * sitemap is switched off WordPress serves nothing, so the one message
     * used to tell a site owner who had just disabled the sitemap that it was
     * "being served from WordPress", which is the opposite of what they did.
     *
     * @since 2.10.0
     * @since 2.10.0 Public, so the REST endpoint uses it rather than a copy;
     *               takes $sitemap_disabled for the disabled path.
     *
     * @param string[] $stuck            Basenames that could not be removed.
     * @param bool     $sitemap_disabled True when the files outlived disabling
     *                                   the sitemap rather than a switch to
     *                                   dynamic delivery.
     * @return string
     */
    public function stuck_files_message(array $stuck, bool $sitemap_disabled = false): string {
        if ($sitemap_disabled) {
            return sprintf(
                /* translators: 1: comma-separated file names, 2: absolute path to the WordPress root. */
                __('The sitemap is disabled, but these files are still in the site root and your web server is still serving them: %1$s. They could not be removed because %2$s is not writable. Delete them, or ask your host to make the WordPress root writable.', 'thinkrank'),
                implode(', ', $stuck),
                untrailingslashit(ABSPATH)
            );
        }

        return sprintf(
            /* translators: 1: comma-separated file names, 2: absolute path to the WordPress root. */
            __('The sitemap is being served from WordPress, but these files are still in the site root and your web server will keep serving them instead: %1$s. They could not be removed because %2$s is not writable. Delete them, or ask your host to make the WordPress root writable.', 'thinkrank'),
            implode(', ', $stuck),
            untrailingslashit(ABSPATH)
        );
    }

    /**
     * What to tell the site owner when publishing the files failed.
     *
     * The old wording stated the symptom and stopped there, so the reported
     * cause was a guess and this reached support as a plugin fault rather than
     * a folder permission (#752, #753). When the root is demonstrably
     * unwritable, say that, and say what to do about it.
     *
     * @since 2.9.0
     *
     * @return string
     */
    private function write_failure_message(): string {
        if (!wp_is_writable(ABSPATH)) {
            return sprintf(
                /* translators: %s: absolute path to the WordPress root. */
                __('The sitemap could not be written because the folder %s is not writable by PHP. Ask your host to make the WordPress root writable, or set Sitemap Delivery to Dynamic to serve the sitemap without writing files.', 'thinkrank'),
                untrailingslashit(ABSPATH)
            );
        }

        return __('The sitemap files could not be written to the site root.', 'thinkrank');
    }

    /**
     * How this site delivers its sitemap.
     *
     * `auto` is resolved on whether the web root can be written. That is the
     * right signal here (unlike llms.txt, where the question is whether the
     * server applies the .htaccess charset block): a site whose root is
     * read-only cannot publish a sitemap file at all, and before this existed
     * the feature simply failed with "The sitemap files could not be written to
     * the site root." and served nothing (#752).
     *
     * @since 2.9.0
     *
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return string One of 'static' or 'dynamic'. Never 'auto'.
     */
    public function resolve_delivery_mode(?array $settings = null): string {
        $settings = $settings ?? $this->get_settings('site');
        $mode = (string) ($settings['delivery_mode'] ?? 'auto');

        if ('static' === $mode || 'dynamic' === $mode) {
            return $mode;
        }

        return wp_is_writable(ABSPATH) ? 'static' : 'dynamic';
    }

    /**
     * Render one published sitemap document without touching the filesystem.
     *
     * Runs the ordinary build pipeline with the writer swapped for a collector,
     * so the bytes returned here are the bytes the static path would have
     * written. `SitemapDeliveryParityTest` asserts that equivalence rather than
     * trusting it.
     *
     * The whole set is built to answer for one file, because the index can only
     * be assembled from the children that were actually produced. The result is
     * cached per document, so that cost is paid once per change and not once
     * per crawler request.
     *
     * @since 2.9.0
     *
     * @param string     $filename Published file name, e.g. 'sitemap.xml'.
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return string|null XML, or null when this site does not publish that name.
     */
    public function render_document(string $filename, ?array $settings = null): ?string {
        $filename = basename($filename);
        $settings = $settings ?? $this->get_settings('site');

        if (empty($settings['enabled'])) {
            return null;
        }

        $cached = get_transient($this->dynamic_cache_key($filename));
        if (self::ABSENT_MARKER === $cached) {
            return null;
        }
        if (is_string($cached) && '' !== $cached) {
            return $cached;
        }

        // A miss builds the whole set, because the index can only be assembled
        // from the children that were actually produced. Caching only the
        // requested document therefore made a crawler walking the index and its
        // children rebuild the entire site's sitemap once per file — every post
        // and taxonomy query repeated N times on a public endpoint (#754
        // review). The set is built once and stored in full.
        return $this->stream_documents($settings, $filename);
    }

    /**
     * Build every document, caching each as it is produced, keeping one.
     *
     * A miss has to build the whole set, because the index can only be
     * assembled from the children that were actually produced. It does not have
     * to *hold* the whole set: the static path never keeps more than one page
     * in memory, writing each to disk as it goes, and buffering every
     * document's XML to return one of them undid that on the request path,
     * where a large site's entire sitemap corpus would sit in a single PHP
     * process (#754 review).
     *
     * So the sink writes each document straight to its cache entry and lets it
     * go, retaining only the one this request is answering. Peak retention is
     * one document, whatever the site's size.
     *
     * Concurrency: the first request through takes a short lock and does the
     * work. One that finds the lock held waits a bounded moment for the winner
     * to publish, then builds anyway, because serving a correct sitemap late
     * beats serving none.
     *
     * @since 2.9.0
     *
     * @param array  $settings Sitemap settings.
     * @param string $wanted   Document this request is answering.
     * @return string|null XML for $wanted, or null when the site does not publish it.
     */
    private function stream_documents(array $settings, string $wanted): ?string {
        $lock = self::DYNAMIC_CACHE_PREFIX . 'lock';

        if (!$this->acquire_render_lock($lock)) {
            for ($attempt = 0; $attempt < self::RENDER_LOCK_WAIT_ATTEMPTS; $attempt++) {
                usleep(self::RENDER_LOCK_WAIT_MICROSECONDS);

                $cached = get_transient($this->dynamic_cache_key($wanted));
                if (self::ABSENT_MARKER === $cached) {
                    return null;
                }
                if (is_string($cached) && '' !== $cached) {
                    return $cached;
                }
            }
        }

        $kept = null;
        // Names only. Keeping the bodies here would be the very retention this
        // method exists to avoid.
        $produced = [];

        $previous = $this->document_sink;
        $this->document_sink = function (string $name, string $xml) use (&$kept, &$produced, $wanted): void {
            $produced[$name] = true;
            set_transient($this->dynamic_cache_key($name), $xml, $this->document_cache_ttl());

            if ($name === $wanted) {
                $kept = $xml;
            }
        };

        try {
            $this->generate_and_save($settings);

            // Names the configuration lists but this build did not produce get
            // a negative entry, so asking for one again is a cache hit rather
            // than another full rebuild.
            $absent = $this->published_document_names($settings);

            // Also the exact name this request asked for: a paginated page past
            // the end of a stem is a legitimate request shape that the base
            // list cannot enumerate, and without an entry it would rebuild on
            // every hit.
            $absent[] = $wanted;

            foreach (array_unique($absent) as $name) {
                if (!isset($produced[$name])) {
                    set_transient($this->dynamic_cache_key($name), self::ABSENT_MARKER, self::DYNAMIC_CACHE_TTL);
                }
            }
        } finally {
            $this->document_sink = $previous;
            delete_transient($lock);
        }

        return $kept;
    }

    /**
     * How long to cache a document this build has just produced.
     *
     * Asked as each document is stored, not once at the end: the budget only
     * ever runs out, so a document stored while it still held had every
     * answer measured and keeps the full span. Only those stored after it ran
     * out can be missing an image, and only they are kept briefly (#1848).
     *
     * @since 2.28.0
     *
     * @return int Seconds.
     */
    private function document_cache_ttl(): int {
        return $this->ran_out_of_budget() ? self::PARTIAL_CACHE_TTL : self::DYNAMIC_CACHE_TTL;
    }

    /**
     * Whether this request ran out of time to check what a visitor is served.
     *
     * @since 2.28.0
     *
     * @return bool
     */
    private function ran_out_of_budget(): bool {
        return class_exists(Content_Access::class) && Content_Access::is_over_budget();
    }

    /**
     * Queue another rebuild when static files were written incomplete.
     *
     * The files stay in the web root until the next rebuild, which on a quiet
     * site can be days away, so the incomplete set is not left to wait for an
     * edit. The rebuild runs from cron, with the longer budget, and the answers
     * this build measured are stored, so each pass gets further than the last.
     * Bounded, so a site whose builds never finish in time does not rebuild
     * forever; a build that finishes in time resets the count (#1848).
     *
     * @since 2.28.0
     *
     * @return void
     */
    private function follow_up_partial_build(): void {
        if (!$this->ran_out_of_budget()) {
            if (false !== get_transient(self::PARTIAL_REBUILDS_TRANSIENT)) {
                delete_transient(self::PARTIAL_REBUILDS_TRANSIENT);
            }

            return;
        }

        if (Shared_State::take(self::PARTIAL_REBUILDS_TRANSIENT, self::MAX_PARTIAL_REBUILDS, DAY_IN_SECONDS)) {
            $this->debounce_event('thinkrank_regenerate_sitemap');
        }
    }

    /**
     * Take the render lock, if it is free.
     *
     * Not atomic across processes, and deliberately so: the fallback for losing
     * a race is duplicated work, never a wrong or missing sitemap, so a
     * heavier primitive would buy nothing here.
     *
     * @since 2.9.0
     *
     * @param string $lock Lock transient name.
     * @return bool True when this request holds the lock.
     */
    private function acquire_render_lock(string $lock): bool {
        if (false !== get_transient($lock)) {
            return false;
        }

        set_transient($lock, time(), self::RENDER_LOCK_TTL);

        return true;
    }

    /**
     * Build every document this site publishes and return them all.
     *
     * Verification and tooling only. This retains the whole set in memory, so
     * it must never be used to answer a request: {@see self::stream_documents()}
     * is the serving path and keeps one document at a time regardless of site
     * size (#754 review). `SitemapDeliveryParityTest` enforces that separation
     * by failing if the request path routes back through here.
     *
     * @since 2.9.0
     *
     * @param array $settings Sitemap settings.
     * @return array<string,string> Filename => XML.
     */
    public function collect_documents(array $settings): array {
        $documents = [];

        $previous = $this->document_sink;
        $this->document_sink = static function (string $name, string $xml) use (&$documents): void {
            $documents[$name] = $xml;
        };

        try {
            $this->generate_and_save($settings);
        } finally {
            $this->document_sink = $previous;
        }

        return $documents;
    }

    /**
     * The file names this site publishes, without building their contents.
     *
     * Used by the request router to decide whether a URL is ours before doing
     * any work. Cheap: it reads the configured child list rather than querying
     * for entries.
     *
     * @since 2.9.0
     *
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return string[] File names, including paginated pages that may exist.
     */
    public function published_document_names(?array $settings = null): array {
        $settings = $settings ?? $this->get_settings('site');
        $resolved = $this->maybe_promote_to_index($settings);

        $names = [$this->get_primary_sitemap_filename($settings), 'local-sitemap.xml'];

        foreach ((array) ($resolved['sitemap_urls'] ?? []) as $child) {
            if (!is_array($child) || empty($child['enabled'])) {
                continue;
            }

            $path = (string) wp_parse_url((string) ($child['url'] ?? ''), PHP_URL_PATH);
            if ('' !== $path) {
                $names[] = basename($path);
            }
        }

        return array_values(array_unique(array_filter($names)));
    }

    /**
     * Configured child sitemaps that publish nothing because nothing streams
     * their type.
     *
     * In practice a custom post type or taxonomy whose plugin was deactivated:
     * the saved child list outlives it, generate_multiple_sitemaps() skips it,
     * and the admin would otherwise list it as a live sitemap whose link 404s
     * (#1049). The entry is kept so reactivating the plugin brings it back.
     *
     * @since 2.16.0
     *
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return string[] The `url` of each such child, as stored.
     */
    public function unregistered_child_urls(?array $settings = null): array {
        $settings = $settings ?? $this->get_settings('site');
        $urls     = [];

        foreach ((is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : []) as $child) {
            if (!is_array($child) || empty($child['url'])) {
                continue;
            }

            if (!$this->child_type_is_registered((string) ($child['type'] ?? ''))) {
                $urls[] = (string) $child['url'];
            }
        }

        return $urls;
    }

    /**
     * Configured children the last build published nothing for, though their
     * type is registered: a post type or taxonomy with nothing to list yet,
     * or one the content type settings exclude. Such a child writes no file
     * and is left out of the index (#836), so its URL answers 404 and the
     * admin must not offer it as a link (#1219).
     *
     * Read from what the last build recorded rather than worked out again,
     * because knowing a type is empty means querying it. Entries whose row
     * has since been removed or given another type are dropped, and so are
     * unregistered types, which unregistered_child_urls() reports.
     *
     * @since 2.17.0
     *
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return array<int,array{url:string,reason:string}>
     */
    public function unpublished_children(?array $settings = null): array {
        $settings = $settings ?? $this->get_settings('site');
        $recorded = get_option(self::UNPUBLISHED_CHILDREN_OPTION, []);
        if (!is_array($recorded) || empty($recorded)) {
            return [];
        }

        $children = [];
        foreach ((is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : []) as $child) {
            if (!is_array($child) || empty($child['url']) || empty($child['enabled'])) {
                continue;
            }

            $url   = (string) $child['url'];
            $type  = (string) ($child['type'] ?? '');
            $entry = $recorded[$url] ?? null;

            if (!is_array($entry) || ($entry['type'] ?? null) !== $type
                || !in_array($entry['reason'] ?? '', ['empty', 'excluded'], true)
                || !$this->child_type_is_registered($type)) {
                continue;
            }

            $children[] = ['url' => $url, 'reason' => (string) $entry['reason']];
        }

        return $children;
    }

    /**
     * Store what this build left unpublished, for unpublished_children().
     *
     * Written only when it changed, since a dynamic site rebuilds on a
     * sitemap request.
     *
     * @since 2.17.0
     *
     * @param array<string,array{type:string,reason:string}> $unpublished By URL.
     * @return void
     */
    private function record_unpublished_children(array $unpublished): void {
        if (get_option(self::UNPUBLISHED_CHILDREN_OPTION, []) === $unpublished) {
            return;
        }

        update_option(self::UNPUBLISHED_CHILDREN_OPTION, $unpublished, false);
    }

    /**
     * The registered label of each configured child that names a post type or
     * taxonomy, so the admin's Type dropdown reads "Product categories" or
     * "Team Members" rather than the slug (#1221).
     *
     * The built-in types are labelled by the screen itself and are left out,
     * and so is a type nothing registers any more, which keeps its slug.
     * `products` and the aliased WooCommerce children are labelled by the
     * object they stand for.
     *
     * @since 2.17.0
     *
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return array<string,string> Child type => label.
     */
    public function child_type_labels(?array $settings = null): array {
        $settings = $settings ?? $this->get_settings('site');
        $labels   = [];

        foreach ((is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : []) as $child) {
            $type = is_array($child) ? (string) ($child['type'] ?? '') : '';
            if ('' === $type || isset($labels[$type])
                || in_array($type, self::BUILT_IN_CHILD_TYPES, true)) {
                continue;
            }

            $object = 'products' === $type ? 'product' : (self::CHILD_TYPE_ALIASES[$type] ?? $type);
            $label  = '';

            if (post_type_exists($object)) {
                $post_type = get_post_type_object($object);
                $label     = (string) ($post_type->labels->name ?? $post_type->label ?? '');
            } elseif (taxonomy_exists($object)) {
                $taxonomy = get_taxonomy($object);
                $label    = (string) ($taxonomy->labels->name ?? $taxonomy->label ?? '');
            }

            $label = trim(html_entity_decode(wp_strip_all_tags($label), ENT_QUOTES, 'UTF-8'));
            if ('' !== $label) {
                $labels[$type] = $label;
            }
        }

        return $labels;
    }

    /**
     * Is the object a child sitemap streams currently registered?
     *
     * The one answer generate_multiple_sitemaps() and unregistered_child_urls()
     * both ask, so what the admin is told is never published and what is
     * published is never reported as missing (#1049).
     *
     * The built-in types always are. `products` and the aliased WooCommerce
     * children stand for an object a plugin registers, so they are only while
     * it does. Anything else is a post type or taxonomy slug.
     *
     * @since 2.16.0
     *
     * @param string $type Child sitemap type.
     * @return bool
     */
    private function child_type_is_registered(string $type): bool {
        if (in_array($type, self::BUILT_IN_CHILD_TYPES, true)) {
            return true;
        }

        if ('products' === $type) {
            return post_type_exists('product');
        }

        if (isset(self::CHILD_TYPE_ALIASES[$type])) {
            return taxonomy_exists(self::CHILD_TYPE_ALIASES[$type]);
        }

        return post_type_exists($type) || taxonomy_exists($type);
    }

    /**
     * Does this site publish a document under that name?
     *
     * Not a plain membership test against {@see self::published_document_names()}:
     * that lists the configured children, and a child over the per-file URL cap
     * is split into `<stem>-2.xml`, `<stem>-3.xml` and so on, with every page
     * listed in the index. Gating the request router on the base list alone
     * therefore 404'd exactly the pages the index points at, which is worse than
     * not serving them at all.
     *
     * Page counts are not knowable without building, so the stem is what is
     * matched; a page that does not exist is answered by the build finding
     * nothing for it, and is then cached as absent.
     *
     * @since 2.9.0
     *
     * @param string     $name     Requested file name.
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return bool
     */
    public function publishes_document_name(string $name, ?array $settings = null): bool {
        $names = $this->published_document_names($settings);

        if (in_array($name, $names, true)) {
            return true;
        }

        if (!preg_match('/^(.*)-\d+\.xml$/i', $name, $m)) {
            return false;
        }

        return in_array($m[1] . '.xml', $names, true);
    }

    /**
     * Transient key for a rendered document.
     *
     * @since 2.9.0
     *
     * @param string $filename Published file name.
     * @return string
     */
    private function dynamic_cache_key(string $filename): string {
        return self::DYNAMIC_CACHE_PREFIX . md5($filename);
    }

    /**
     * Drop every cached dynamic document.
     *
     * Called from the same places that mark the static files stale, so the two
     * delivery modes invalidate on identical triggers.
     *
     * @since 2.9.0
     *
     * @return void
     */
    public function flush_dynamic_cache(): void {
        foreach ($this->published_document_names() as $name) {
            delete_transient($this->dynamic_cache_key($name));
        }
    }

    /**
     * Resolve index-vs-single mode, synthesizing child sitemaps when needed.
     *
     * - When use_sitemap_index is on but no child sitemaps are configured, build
     *   the per-type segmented set so a real <sitemapindex> is produced (#127).
     * - When the toggle is off but a single flat file would exceed the per-file
     *   URL cap, auto-promote to a paginated index instead of one oversized file
     *   that can cross Google's 50k-URL/50MB limits (#129).
     *
     * @param array $settings Sitemap settings.
     * @return array Possibly-updated settings.
     */
    public function maybe_promote_to_index(array $settings): array {
        $saved = $this->get_settings('site');

        // Read from the *payload*, before the merge below folds the saved values
        // in: "the caller named this" and "this has a value" are different
        // questions, and the mode resolution turns on the former.
        $mode_supplied = array_key_exists('use_sitemap_index', $settings);
        $urls_supplied = is_array($settings['sitemap_urls'] ?? null);
        $has_children = count($urls_supplied ? $settings['sitemap_urls'] : []) > 1;

        // Which inclusion flags did the caller actually name? The child list is
        // the only thing that reads them, and inheriting a saved one skipped
        // that — so on an index-mode site the include_* flags were enforced
        // nowhere but in the browser, where SitemapGeneration.js recomputes
        // sitemap_urls itself. Every non-UI client, the shipped
        // `update-sitemap-settings` ability included, saved the flag and changed
        // nothing (#398). Read from the payload for the same reason as above:
        // after the merge every saved flag would look like one the caller named.
        $named_inclusions    = array_intersect(
            array_keys(self::INCLUSION_CHILD_TYPES),
            array_keys($settings)
        );
        $inclusions_supplied = (bool) $named_inclusions;

        // Inclusion flags may be absent from a partial payload (e.g. the manual
        // generate endpoint) — fall back to saved settings so synthesized child
        // sitemaps reflect the real include_posts/pages/categories choices.
        $inclusions = array_merge($saved, $settings);

        // Hand the generators a *complete* settings array. Only the mode was
        // resolved before, so every other unnamed key reached them missing: a
        // bare `{}` from a REST/MCP client republished the sitemap with
        // enable_styling and include_images read as off, overwriting the live
        // files with output that had lost its XSL stylesheet, its image
        // namespace and its image entries. Presentation and inclusion settings
        // are not something a generate call opts into — they are the site's
        // configuration, and only a value actually present in the payload
        // overrides them.
        $settings = $inclusions;

        // The two keys that drive mode keep their own resolution rules below,
        // so they must go back to "not specified" when the caller omitted them.
        if (!$mode_supplied) {
            unset($settings['use_sitemap_index']);
        }
        if (!$urls_supplied) {
            unset($settings['sitemap_urls']);
        }

        // An absent use_sitemap_index means "not specified", which is not the
        // same as "single file". Reading it as the latter meant a partial payload
        // — `{}` from a REST/MCP client, or anything short of the full settings
        // object the admin bundle sends — republished one flat sitemap.xml on an
        // index-mode site and left sitemap_index.xml and its children stale or
        // missing. Inherit the saved mode instead; only a value actually present
        // in the payload decides the mode.
        if (!array_key_exists('use_sitemap_index', $settings)) {
            $settings['use_sitemap_index'] = $saved['use_sitemap_index'] ?? '';

            // Inheriting the mode means inheriting its children too, unless the
            // caller named its own set.
            $saved_children = (is_array($saved['sitemap_urls'] ?? null) ? $saved['sitemap_urls'] : []);
            if (!empty($settings['use_sitemap_index'])
                && !$urls_supplied
                && count($saved_children) > 1) {
                // A named inclusion flag is applied *to* the inherited list, not
                // used to regenerate it. build_segmented_sitemap_urls() also adds
                // a child for every public custom post type, so rebuilding here
                // would make `{include_pages: false}` — one thing off — silently
                // switch on children the saved list never had (an Elementor
                // internal CPT, a WooCommerce product feed). Only the flags the
                // caller actually named change anything.
                $settings['sitemap_urls'] = $inclusions_supplied
                    ? $this->apply_inclusion_flags_to_children($saved_children, $named_inclusions, $inclusions)
                    : $saved_children;

                // The children are resolved either way — including when the
                // caller switched the last one off, which leaves a bare index and
                // is what they asked for.
                $has_children = true;
            }
        }

        if (!empty($settings['use_sitemap_index'])) {
            if (!$has_children) {
                $settings['sitemap_urls'] = $this->build_segmented_sitemap_urls($inclusions);
            }
            return $settings;
        }

        if (!$has_children) {
            $limit = $this->get_links_per_sitemap($settings);
            if ($limit > 0 && $this->estimate_total_sitemap_urls($inclusions) > $limit) {
                $settings['use_sitemap_index'] = true;
                $settings['sitemap_urls']     = $this->build_segmented_sitemap_urls($inclusions);
            }
        }

        return $settings;
    }

    /**
     * Rough count of URLs a single-file sitemap would contain, used only to
     * decide whether to auto-promote to a paginated index. Cheap COUNT queries;
     * intentionally approximate (homepage + published posts of enabled types +
     * terms of enabled taxonomies), times the language versions each entry is
     * written as.
     *
     * @param array $settings Sitemap settings.
     * @return int
     */
    private function estimate_total_sitemap_urls(array $settings): int {
        $total     = 1; // homepage
        $populated = [];

        foreach ($this->get_enabled_post_types($settings) as $post_type) {
            $counts    = wp_count_posts($post_type);
            $published = isset($counts->publish) ? (int) $counts->publish : 0;
            $total    += $published;

            if ($published > 0) {
                $populated[] = $post_type;

                // Its archive page, listed ahead of its items (#1899).
                if ($this->post_type_archive_url($post_type) !== '') {
                    $total++;
                }
            }
        }

        foreach ($this->get_enabled_taxonomies($settings) as $taxonomy) {
            // Same per-taxonomy empty-term rule as the term walks.
            $count = wp_count_terms(['taxonomy' => $taxonomy, 'hide_empty' => !self::keeps_empty_terms($taxonomy)]);
            if (!is_wp_error($count)) {
                $total += (int) $count;
            }
        }

        return $total * $this->language_versions_per_entry($populated);
    }

    /**
     * How many <url> elements one entry becomes, for the promotion estimate.
     *
     * The counts above are pieces of content, but language_entries() writes
     * every language version a multilingual integration names as its own
     * <url>. Counted as one, a TranslatePress site with two languages and 600
     * posts was estimated at 601 URLs, kept its single file under a limit of
     * 1000, and wrote 1202 <url> elements into it (#1460).
     *
     * The answer is asked of the same filter, for the homepage and for the
     * newest published entry of each post type that has any, and the largest
     * is used. One probe could miss the translations: TranslatePress can
     * translate listed paths only, which may leave the homepage untranslated.
     * Sampling alone is not an upper bound: with "translate only these
     * paths" listing a few pages, the homepage and the newest entries can
     * all be untranslated while the listed pages each write several <url>.
     * So an integration can also name the most language versions any entry
     * can have, through `thinkrank_sitemap_language_versions`, and the larger
     * answer is used. Erring high is the safe side here: an overestimate
     * promotes to an index a little early, an underestimate writes a file
     * past the limit. With nothing hooked it is 1 and the estimate is what
     * it was.
     *
     * @param string[] $post_types Enabled post types with published entries.
     * @return int At least 1.
     */
    private function language_versions_per_entry(array $post_types): int {
        $versions = static function (string $url, $described): int {
            /** This filter is documented in language_entries(). */
            $alternates = self::normalize_alternates(apply_filters('thinkrank_sitemap_entry_alternates', [], $url, $described));

            return count(self::alternate_locations($alternates));
        };

        $most = $versions(home_url('/'), null);

        foreach ($post_types as $post_type) {
            $newest = get_posts([
                'post_type'        => $post_type,
                'post_status'      => 'publish',
                'numberposts'      => 1,
                'orderby'          => 'date',
                'order'            => 'DESC',
                'no_found_rows'    => true,
                'suppress_filters' => false,
            ]);
            $post   = $newest[0] ?? null;

            if ($post instanceof \WP_Post) {
                /** This filter is documented in collect_post_entries_iter(). */
                $url  = (string) apply_filters('thinkrank_sitemap_post_permalink', get_permalink($post), $post);
                $most = max($most, $versions($url, $post));
            }
        }

        /**
         * Filter the most language versions one sitemap entry can be written as.
         *
         * Used only to decide whether a single-file sitemap must become an
         * index. Answer with the number of languages an entry can have at
         * most, so a site that translates only some paths is still counted
         * high enough. A lower answer than the sampled one is ignored.
         *
         * @since 2.21.2
         *
         * @param int $versions Language versions found on the sampled entries.
         */
        $most = max($most, (int) apply_filters('thinkrank_sitemap_language_versions', $most));

        return max(1, $most);
    }

    /**
     * Resolve the sitemap file the site publishes for the given settings.
     *
     * Index mode serves the index (`sitemap_index.xml`); the default single-file
     * mode serves `sitemap.xml`. Callers use this to link to — or check for —
     * the file the site actually serves, since ThinkRank's sitemap is a static
     * file in the web root rather than a route.
     *
     * @since 1.17.0
     * @param array $settings Sitemap settings.
     * @return string Sitemap filename.
     */
    public function get_primary_sitemap_filename(array $settings): string {
        return thinkrank_webroot_primary_sitemap_filename($settings);
    }

    /**
     * Public URL of the sitemap the site serves.
     *
     * @since 1.17.0
     * @param array|null $settings Sitemap settings (falls back to saved site settings).
     * @return string Absolute sitemap URL.
     */
    public function get_primary_sitemap_url(?array $settings = null): string {
        $settings = $settings ?? $this->get_settings('site');

        return home_url('/' . $this->get_primary_sitemap_filename($settings));
    }

    /**
     * Whether the sitemap file this site publishes exists on disk.
     *
     * @since 1.17.0
     * @param array $settings Sitemap settings.
     * @return bool True when the file is present.
     */
    public function primary_sitemap_file_exists(array $settings): bool {
        return file_exists(ABSPATH . $this->get_primary_sitemap_filename($settings));
    }

    /**
     * Whether a request for this document name is answered by ThinkRank now.
     *
     * Configured is not the same as served. In dynamic mode maybe_serve_sitemap()
     * answers every published name; in static mode nothing in PHP does, so the
     * file on disk is the only thing that can answer, and before the first build
     * there is none.
     *
     * @since 2.17.1
     *
     * @param string     $name     Document file name, e.g. `wp-sitemap.xml`.
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return bool
     */
    public function serves_document(string $name, ?array $settings = null): bool {
        $settings = $settings ?? $this->get_settings('site');

        if (empty($settings['enabled']) || !$this->publishes_document_name($name, $settings)) {
            return false;
        }

        return 'dynamic' === $this->resolve_delivery_mode($settings)
            || file_exists(ABSPATH . $name);
    }

    /**
     * Save sitemap XML to file
     *
     * @since 1.0.0
     * @param string $sitemap_xml Sitemap XML content
     * @param string $filename Optional. Filename to save (defaults to 'sitemap.xml')
     * @return bool True on success, false on failure
     */
    private function save_sitemap_to_file(string $sitemap_xml, string $filename = 'sitemap.xml'): bool {
        // Validate and sanitize filename for security
        try {
            $filename = $this->validate_sitemap_filename($filename);
        } catch (InvalidArgumentException $e) {
            // File validation failed - error details available in exception
            return false;
        }

        // Point a reader who opens this document at its own HTML view (#1156).
        $sitemap_xml = Sitemap_Stylesheet::with_view_comment($sitemap_xml, $filename);

        // Dynamic delivery: hand the document to the collector instead of the
        // filesystem. Reported as published, because for this run it is — the
        // caller's success/failure bookkeeping and the index assembly both key
        // off this return value.
        if ($this->document_sink !== null) {
            ($this->document_sink)($filename, $sitemap_xml);

            return true;
        }

        $sitemap_path = ABSPATH . $filename;

        // Use WordPress filesystem API for better security
        global $wp_filesystem;
        if (!$wp_filesystem) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        if ($wp_filesystem) {
            $written = $wp_filesystem->put_contents($sitemap_path, $sitemap_xml, FS_CHMOD_FILE);

            if ($written) {
                // Every sitemap this version writes carries the ownership
                // marker, so once one has been written an unmarked file at one
                // of our names cannot be ours. Recording that retires the
                // legacy fallback for this install — see
                // thinkrank_webroot_sitemap_is_ours().
                if (get_option(THINKRANK_SITEMAP_MARKED_WRITE_OPTION) !== '1') {
                    update_option(THINKRANK_SITEMAP_MARKED_WRITE_OPTION, '1', false);
                }
            }

            return $written;
        }

        // WP_Filesystem initialization failed
        return false;
    }

    /**
     * Build a segmented, index-based sitemap_urls list from inclusion settings.
     *
     * Produces the index entry plus one child sitemap per enabled content type
     * (posts/pages/categories) and one per public custom post type — the shape
     * the "complete" preset creates and that generate_multiple_sitemaps() expects.
     * Used when enabling the index during import so the index has real children
     * instead of being empty.
     *
     * @since 1.14.0
     *
     * @param array $inclusions Inclusion flags (include_posts/pages/categories)
     *                          and optionally custom_url_pattern.
     * @return array Sitemap URL configs
     */
    public function build_segmented_sitemap_urls(array $inclusions): array {
        $pattern = $inclusions['custom_url_pattern'] ?? 'sitemap-{type}.xml';

        $urls = [$this->sitemap_child_entry('/sitemap_index.xml', 'index')];

        foreach (self::INCLUSION_CHILD_TYPES as $flag => $type) {
            if (!empty($inclusions[$flag])) {
                $urls[] = $this->build_child_sitemap_entry($type, $pattern);
            }
        }

        // Public custom post types each get a child sitemap (parity with the
        // "complete" preset and with Rank Math, which lists every public CPT).
        foreach (get_post_types(['public' => true, '_builtin' => false], 'names') as $cpt) {
            if (!$this->should_include_post_type($cpt)) {
                continue;
            }

            // ...and the per-content-type sitemap switch (#660).
            // get_enabled_post_types() already honours it, but this list is what
            // index mode builds its children from — so without the same test a
            // CPT the user had switched off still got its own child sitemap,
            // created and streamed in full. The flags live in $inclusions, which
            // is the settings array these children are derived from.
            if (!\ThinkRank\SEO\Content_Type_Settings::is_included_in_sitemap('post_type', $cpt, $inclusions)) {
                continue;
            }

            $urls[] = $this->build_child_sitemap_entry($cpt, $pattern);
        }

        // Public custom taxonomies get the same treatment (#690). Flat mode has
        // always walked them through get_enabled_taxonomies(); index mode built
        // its children from the list above and never consulted a taxonomy at
        // all, so every custom-taxonomy archive silently vanished from the
        // sitemap the moment a site switched modes — and the per-taxonomy switch
        // the matrix writes had nothing to act on. Same two tests the post-type
        // walk applies, in the same order.
        $taken = array_column($urls, 'type');

        foreach (get_taxonomies(['public' => true, '_builtin' => false], 'names') as $taxonomy) {
            if (!$this->should_include_taxonomy($taxonomy)) {
                continue;
            }

            if (!\ThinkRank\SEO\Content_Type_Settings::is_included_in_sitemap('taxonomy', $taxonomy, $inclusions)) {
                continue;
            }

            // Post types and taxonomies are separate registries, so a site can
            // hold both a `foo` post type and a `foo` taxonomy. They would
            // resolve to one filename, and stream_type_entries() answers post
            // types first, so the second child would list the first one's file
            // twice in the index rather than adding anything.
            if (in_array($taxonomy, $taken, true)) {
                continue;
            }

            $urls[] = $this->build_child_sitemap_entry($taxonomy, $pattern);
        }

        return $urls;
    }

    /**
     * Apply only the inclusion flags the caller named to an existing child list.
     *
     * The narrow counterpart to build_segmented_sitemap_urls(): that one
     * regenerates the whole set from scratch, which is right when there is no set
     * yet and wrong when there is. Rebuilding an existing list would add a child
     * for every public custom post type it had never contained, so a payload that
     * switches one thing off would switch others on. Here a flag adds or removes
     * exactly its own child and leaves every other entry — custom post types,
     * hand-added URLs, per-child enabled/status state — untouched (#398).
     *
     * @since 1.31.0
     *
     * @param array    $children         Existing child sitemap entries.
     * @param string[] $named_inclusions Inclusion flag keys present in the payload.
     * @param array    $inclusions       Merged settings, for the resolved flag
     *                                   values and custom_url_pattern.
     * @return array Updated child sitemap entries.
     */
    private function apply_inclusion_flags_to_children(
        array $children,
        array $named_inclusions,
        array $inclusions
    ): array {
        $pattern = $inclusions['custom_url_pattern'] ?? 'sitemap-{type}.xml';

        foreach ($named_inclusions as $flag) {
            $type = self::INCLUSION_CHILD_TYPES[$flag];

            $present = false;
            foreach ($children as $entry) {
                if (($entry['type'] ?? '') === $type) {
                    $present = true;
                    break;
                }
            }

            if (empty($inclusions[$flag])) {
                if ($present) {
                    $children = array_values(array_filter(
                        $children,
                        static function ($entry) use ($type): bool {
                            return (is_array($entry) ? ($entry['type'] ?? '') : '') !== $type;
                        }
                    ));
                }
                continue;
            }

            if (!$present) {
                $children[] = $this->build_child_sitemap_entry($type, $pattern);
            }
        }

        return $children;
    }

    /**
     * Bring a saved child list in line with one object's inclusion switch.
     *
     * The Content Type Matrix writes a single `include_` / `exclude_` flag, but
     * an index-mode site publishes the children listed in `sitemap_urls`, and
     * every later regeneration keeps a list it is handed. So a switch turned On
     * for an object with no child row stayed On in the matrix while the index
     * never gained the child, and the object's URLs were published nowhere
     * (#1791). This adds or removes exactly that object's child, using the same
     * eligibility tests build_segmented_sitemap_urls() applies, and leaves
     * every other entry alone.
     *
     * @since 2.26.0
     *
     * @param array  $settings Sitemap settings with the new flag applied.
     * @param string $group    Entity group: `post_type` or `taxonomy`.
     * @param string $slug     Post type or taxonomy slug.
     * @return array|null The updated child list, or null when the settings hold
     *                    no saved list to reconcile (flat mode, or index mode
     *                    whose children are still synthesized on generation).
     */
    public function reconcile_child_for_object(array $settings, string $group, string $slug): ?array {
        $children = is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : [];

        // Same test maybe_promote_to_index() uses to decide whether a saved list
        // is kept: with one entry or none, generation builds the set itself
        // from the flags, so there is nothing stale to fix.
        if (empty($settings['use_sitemap_index']) || count($children) <= 1) {
            return null;
        }

        $flag = \ThinkRank\SEO\Content_Type_Settings::sitemap_flag_key($group, $slug);

        // Posts, pages, categories and tags have aggregate children of their
        // own type names, which the narrow #398 helper already handles.
        if (isset(self::INCLUSION_CHILD_TYPES[$flag])) {
            return $this->apply_inclusion_flags_to_children($children, [$flag], $settings);
        }

        if ('post_type' === $group) {
            $eligible = post_type_exists($slug) && $this->should_include_post_type($slug);
        } elseif ('taxonomy' === $group) {
            // A post type of the same slug owns that filename (see
            // build_segmented_sitemap_urls()), so its child is not ours to add
            // or remove.
            if (post_type_exists($slug)) {
                return $children;
            }
            $eligible = taxonomy_exists($slug) && $this->should_include_taxonomy($slug);
        } else {
            return $children;
        }

        $included = $eligible
            && \ThinkRank\SEO\Content_Type_Settings::is_included_in_sitemap($group, $slug, $settings);

        $present = in_array($slug, array_column(array_filter($children, 'is_array'), 'type'), true);

        if ($included && !$present) {
            $children[] = $this->build_child_sitemap_entry(
                $slug,
                $settings['custom_url_pattern'] ?? 'sitemap-{type}.xml'
            );
        } elseif (!$included && $present) {
            $children = array_values(array_filter(
                $children,
                static function ($entry) use ($slug): bool {
                    return (is_array($entry) ? ($entry['type'] ?? '') : '') !== $slug;
                }
            ));
        }

        return $children;
    }

    /**
     * Build one child sitemap entry, resolving its filename from the url pattern.
     *
     * @since 1.31.0
     *
     * @param string $type    Child sitemap type (posts, pages, a post type name).
     * @param string $pattern Filename pattern containing {type}.
     * @return array Sitemap URL config.
     */
    private function build_child_sitemap_entry(string $type, string $pattern): array {
        $file = str_replace('{type}', $type, $pattern);
        if (strpos($file, '/') !== 0) {
            $file = '/' . $file;
        }

        return $this->sitemap_child_entry($file, $type);
    }

    /**
     * The shape generate_multiple_sitemaps() expects of a sitemap_urls entry.
     *
     * @since 1.31.0
     *
     * @param string $url  Sitemap path.
     * @param string $type Entry type.
     * @return array Sitemap URL config.
     */
    private function sitemap_child_entry(string $url, string $type): array {
        return [
            'url'          => $url,
            'type'         => $type,
            'enabled'      => true,
            'last_checked' => null,
            'status'       => 'unknown',
        ];
    }

    /**
     * Generate multiple sitemaps based on settings
     *
     * @since 1.0.0
     * @param array $settings Sitemap settings
     * @return array Results of sitemap generation
     */
    public function generate_multiple_sitemaps(array $settings): array {
        $results = [
            'success' => true,
            'sitemaps_generated' => [],
            'errors' => [],
            'total_urls' => 0
        ];

        $sitemap_urls = (is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : []);

        if (empty($sitemap_urls)) {
            $results['success'] = false;
            $results['errors'][] = 'No sitemap URLs configured';
            return $results;
        }

        $limit = $this->get_links_per_sitemap($settings);

        // Defer the index until every child sitemap has been generated, so it can
        // list the actual files produced (including pagination pages).
        $index_config = null;
        $index_children = [];

        // Configured children this build publishes nothing for, and why. The
        // unregistered ones are left out: unregistered_child_urls() answers
        // those from the live registry.
        $unpublished = [];

        foreach ($sitemap_urls as $sitemap_config) {
            if (empty($sitemap_config['enabled'])) {
                continue;
            }

            $type = $sitemap_config['type'];

            if ($type === 'index') {
                $index_config = $sitemap_config;
                continue;
            }

            // Skip CPT children that no longer qualify (e.g. an internal store
            // like Templately's `templately_library`) even when a previously
            // saved config still lists them. Built-in aggregate types ('posts',
            // 'pages', 'general', etc.) are not post type names, so this only
            // affects real custom post types.
            if (post_type_exists($type) && !$this->should_include_post_type($type)) {
                $unpublished[$sitemap_config['url']] = ['type' => $type, 'reason' => 'excluded'];
                continue;
            }

            // Same for the matrix switch: a child list saved before the user
            // excluded this content type still names it, and regenerating from
            // that list would rewrite the file they asked not to have. Built-in
            // aggregates ('posts', 'pages', ...) are not post type names, so
            // post_type_exists() keeps this to real custom post types.
            if (post_type_exists($type)
                && !\ThinkRank\SEO\Content_Type_Settings::is_included_in_sitemap('post_type', $type, $settings)) {
                $unpublished[$sitemap_config['url']] = ['type' => $type, 'reason' => 'excluded'];
                continue;
            }

            // The taxonomy counterpart of the two guards above (#690). A child
            // list saved while a taxonomy was still included keeps naming it, so
            // without this, excluding one in the matrix would still rewrite and
            // re-list the file the user asked not to have. The built-in
            // aggregates are named 'categories'/'tags' rather than
            // 'category'/'post_tag', so taxonomy_exists() leaves them to the
            // inclusion-flag check below.
            $child_taxonomy = self::CHILD_TYPE_ALIASES[$type] ?? $type;
            if (taxonomy_exists($child_taxonomy)
                && (!$this->should_include_taxonomy($child_taxonomy)
                    || !\ThinkRank\SEO\Content_Type_Settings::is_included_in_sitemap('taxonomy', $child_taxonomy, $settings))) {
                $unpublished[$sitemap_config['url']] = ['type' => $type, 'reason' => 'excluded'];
                continue;
            }

            // The built-in aggregates carry their switch in the inclusion flag
            // rather than under a post type name, and they are the four most
            // people actually use. build_segmented_sitemap_urls() drops a child
            // whose flag is empty; regenerating from a list saved while it was
            // still on has to make the same decision, or turning Posts, Pages,
            // Categories or Tags off in the matrix rewrites and re-lists the
            // very file it was asked to remove.
            // An absent flag means "not configured", which every other reader
            // treats as included; only a flag that is present and off excludes.
            $aggregate_flag = array_search($type, self::INCLUSION_CHILD_TYPES, true);
            if ($aggregate_flag !== false
                && array_key_exists($aggregate_flag, $settings)
                && empty($settings[$aggregate_flag])) {
                $unpublished[$sitemap_config['url']] = ['type' => $type, 'reason' => 'excluded'];
                continue;
            }

            try {
                // The single "general"/"WordPress" sitemap is one un-paginated file
                // (there is no index to reference extra pages); it no longer drops
                // overflow URLs.
                if ($type === 'general' || $type === 'wordpress') { // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- lowercase on purpose: this is the stored type slug.
                    $xml = $this->generate_sitemap($settings);
                    $this->write_sitemap_page($sitemap_config['url'], $xml, $type, $this->count_urls_in_xml($xml), $results, $index_children);
                    continue;
                }

                // The object behind this child is gone: in practice a custom
                // post type, taxonomy or WooCommerce child whose plugin was
                // deactivated, since the saved child list outlives it. An
                // unknown type used to fall back to the whole-site sitemap,
                // written under the child's name and listed in the index, so
                // crawlers saw every URL twice (#1049). Publish nothing; the
                // stored entry stays, so reactivating the plugin brings the
                // child back, and prune_orphaned_segments() removes a file an
                // earlier run left. unregistered_child_urls() asks the same
                // question, so the admin names exactly these children.
                if (!$this->child_type_is_registered($type)) {
                    continue;
                }

                $source = $this->stream_type_entries($type, $settings);

                // A registered type nothing can stream still publishes
                // nothing rather than the whole site. The whole-site file is
                // what 'general' asks for, and that is handled above.
                if ($source === null) {
                    $unpublished[$sitemap_config['url']] = ['type' => $type, 'reason' => 'empty'];
                    continue;
                }

                // Stream the entries into files of at most $limit URLs, matching
                // Rank Math: page 1 keeps the base filename, pages 2+ get a -N
                // suffix, and every page is listed in the index. Buffering only one
                // page at a time keeps peak memory bounded to $limit entries rather
                // than every URL of the type.
                //
                // One entry is one <url>, except on a multilingual site, where
                // it is every language version of one piece of content (#1423).
                // The limit counts <url> elements, and a language group is
                // never split across two files: a page that cannot take the
                // whole next group is written first. A group larger than the
                // limit on its own still goes out whole, on a page of its own.
                $image_ns = $source['image_ns'];
                $buffer   = [];
                $buffered = 0;
                $page     = 0;

                foreach ($source['entries'] as $entry) {
                    $urls = max(1, substr_count($entry, '<url>'));

                    if (!empty($buffer) && $buffered + $urls > $limit) {
                        $page++;
                        $this->write_sitemap_page($this->paginate_url($sitemap_config['url'], $page), $this->wrap_urlset($buffer, $settings, $image_ns), $type, $buffered, $results, $index_children);
                        $buffer   = [];
                        $buffered = 0;
                    }

                    $buffer[]  = $entry;
                    $buffered += $urls;

                    if ($buffered >= $limit) {
                        $page++;
                        $this->write_sitemap_page($this->paginate_url($sitemap_config['url'], $page), $this->wrap_urlset($buffer, $settings, $image_ns), $type, $buffered, $results, $index_children);
                        $buffer   = [];
                        $buffered = 0;
                    }
                }

                // Flush the trailing partial page.
                //
                // A type that produced nothing writes no page at all in index
                // mode (#836). It used to write one empty urlset and list it in
                // the index, so a crawler was asked to fetch a file that
                // answers with no URLs — Search Console reports an empty
                // sitemap referenced from an index as a warning, and the fetch
                // is wasted on every pass. On this site three of eleven
                // children were empty: a post type with nothing published and
                // two taxonomies with no terms.
                //
                // Single-file mode still writes its one page even when empty,
                // because that file IS the site's /sitemap.xml and a 404 there
                // is worse than an empty urlset. Nothing lists it, so it costs
                // no crawl budget.
                //
                // Skipping the write also keeps the filename out of
                // $results['sitemaps_generated'], which is what
                // prune_orphaned_segments() treats as "written this run" — so
                // a type that empties after previously publishing has its
                // stale file deleted rather than left serving.
                if (!empty($buffer) || ($page === 0 && $index_config === null)) {
                    $page++;
                    $this->write_sitemap_page($this->paginate_url($sitemap_config['url'], $page), $this->wrap_urlset($buffer, $settings, $image_ns), $type, $buffered, $results, $index_children);
                }

                // Nothing written: the admin must not link to it (#1219).
                if ($page === 0) {
                    $unpublished[$sitemap_config['url']] = ['type' => $type, 'reason' => 'empty'];
                }

                // Remove pages left over from a previous, larger generation.
                $this->cleanup_stale_pages($sitemap_config['url'], $page, $settings);

            } catch (\Exception $e) {
                $results['errors'][] = "Error generating {$type} sitemap: " . $e->getMessage();
                $results['success'] = false;
            }
        }

        $this->record_unpublished_children($unpublished);

        // Local business sitemap (parity with Rank Math's local-sitemap.xml).
        // The physical file is written whenever a business identity is
        // configured — independent of segmented vs single mode — and is also
        // listed in the sitemap index when one exists.
        try {
            if ($this->regenerate_local_sitemap($settings) && $index_config !== null) {
                $index_children[] = ['url' => '/local-sitemap.xml'];
            }
        } catch (\Exception $e) {
            $results['errors'][] = 'Error generating local sitemap: ' . $e->getMessage();
            $results['success'] = false;
        }

        // Build the index last, from the child files actually generated, plus the
        // sitemaps other plugins own: those serve their own URLs and write no
        // file here, so they are appended to the index only (#104).
        if ($index_config !== null) {
            foreach (self::additional_sitemaps() as $extra) {
                $index_children[] = ['url' => $extra];
            }

            try {
                $index_xml = $this->generate_sitemap_index($index_children, $settings);
                $filename = basename(wp_parse_url($index_config['url'], PHP_URL_PATH));

                if ($this->save_sitemap_to_file($index_xml, $filename)) {
                    $results['sitemaps_generated'][] = [
                        'url'       => $index_config['url'],
                        'type'      => 'index',
                        'filename'  => $filename,
                        'url_count' => count($index_children),
                    ];
                } else {
                    $results['errors'][] = "Failed to save sitemap: {$filename}";
                    $results['success'] = false;
                }
            } catch (\Exception $e) {
                $results['errors'][] = 'Error generating index sitemap: ' . $e->getMessage();
                $results['success'] = false;
            }
        }

        // Remove segments that are no longer part of the set. Publishing was
        // purely additive: a type that dropped out (Categories unticked, a CPT
        // that stopped qualifying) simply stopped being overwritten, so its file
        // kept serving and — until the index happened to be rebuilt — kept being
        // listed in it. The index above is built from the children actually
        // generated, so pruning here leaves disk and index agreeing.
        $this->prune_orphaned_segments($settings, $results['sitemaps_generated']);

        return $results;
    }

    /**
     * Delete published segment files that this run did not write.
     *
     * Only filenames this site could have published under its own url pattern
     * are considered, so another plugin's or core's sitemap in the web root is
     * never a candidate — the same reason cleanup does not glob 'sitemap-*.xml'.
     *
     * @since 1.31.0
     *
     * @param array $settings  Sitemap settings (read for `custom_url_pattern`).
     * @param array $generated Entries from $results['sitemaps_generated'].
     * @return string[] Basenames removed.
     */
    private function prune_orphaned_segments(array $settings, array $generated): array {
        // Rendering for a request, not publishing: there is nothing on disk
        // this run owns, and a dynamic render must never delete the files a
        // site's previous static mode left behind.
        if ($this->is_collecting()) {
            return [];
        }

        $kept = [];
        foreach ($generated as $entry) {
            if (!empty($entry['filename'])) {
                $kept[strtolower((string) $entry['filename'])] = true;
            }
        }

        // The current mode's primary and the local business sitemap are written
        // by their own paths and are never orphans here.
        $primary = strtolower(basename($this->get_primary_sitemap_filename($settings)));
        $kept[$primary] = true;
        $kept['local-sitemap.xml'] = true;

        // The OTHER mode's primary is an orphan the moment the mode changes:
        // index mode leaves sitemap.xml behind, flat mode leaves
        // sitemap_index.xml and its children. Both used to be kept
        // unconditionally, so the site served two sitemap trees and only ever
        // refreshed one (#563). The children are already covered by the segment
        // sweep below, which now sees them because the index is no longer kept.
        $stale_primaries = array_diff(['sitemap.xml', 'sitemap_index.xml'], [$primary]);

        $removed = [];

        global $wp_filesystem;
        if (!$wp_filesystem) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        if (!$wp_filesystem) {
            return $removed;
        }

        // The configured children too, not only names derived from registered
        // types: a child whose type is no longer registered is skipped by the
        // generator, and its earlier file was otherwise never a candidate
        // (#1049). The ownership test below still decides.
        $configured = [];
        foreach ((is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : []) as $child) {
            $path = is_array($child) ? (string) wp_parse_url((string) ($child['url'] ?? ''), PHP_URL_PATH) : '';
            if ('' !== $path) {
                $configured[] = basename($path);
            }
        }

        $candidates = array_unique(array_merge($this->publishable_segment_filenames($settings), $configured, $stale_primaries));

        foreach ($candidates as $candidate) {
            if (isset($kept[strtolower($candidate)])) {
                continue;
            }

            if (!preg_match('/^(.*)\.xml$/i', $candidate, $m)) {
                continue;
            }

            // The base file plus its numeric pagination pages.
            $paths = [ABSPATH . $candidate];
            foreach (glob(ABSPATH . $m[1] . '-*.xml') ?: [] as $paged) {
                if (preg_match('/^' . preg_quote($m[1], '/') . '-\d+\.xml$/i', basename($paged))) {
                    $paths[] = $paged;
                }
            }

            foreach ($paths as $path) {
                if (!file_exists($path)) {
                    continue;
                }
                // A name we could have published is not proof we published
                // this file: RankMath and core write at the same paths (#515).
                if (!$this->webroot_sitemap_is_ours($path, $settings)) {
                    continue;
                }
                if ($wp_filesystem->delete($path)) {
                    $removed[] = basename($path);
                }
            }
        }

        return $removed;
    }


    /**
     * Collect the full (un-paginated) entry list for a content sitemap type.
     *
     * @since 1.14.0
     *
     * @param string $type     Sitemap config type (posts, pages, categories, …)
     * @param array  $settings Sitemap settings
     * @return array{entries: array<string>, image_ns: bool}|null Null for a
     *         type nothing streams, such as an unregistered post type; the
     *         caller publishes nothing for it (#1049).
     */
    /**
     * Write (or remove) the physical local-sitemap.xml file.
     *
     * Called from every sitemap regeneration path — segmented generation, the
     * single-sitemap auto-regeneration, and the manual generate endpoint — so
     * the local sitemap works regardless of whether the site uses a sitemap
     * index. When no business identity is configured, any stale file is removed.
     *
     * @since 1.15.x
     * @param array|null $settings Sitemap settings (falls back to saved site settings).
     * @return bool True when the file was written, false when nothing was written.
     */
    public function regenerate_local_sitemap(?array $settings = null): bool {
        $settings = $settings ?? $this->get_settings('site');
        $entries  = $this->collect_local_entries($settings);

        if (empty($entries)) {
            // Business identity was cleared — drop the file we left from
            // before, but only ours. `local-sitemap.xml` is the name Rank Math
            // publishes under too (this method mirrors it deliberately), so on
            // a migrated site the file at that path may never have been ours
            // to delete (#515).
            $path = ABSPATH . 'local-sitemap.xml';
            if (!$this->is_collecting() && file_exists($path) && $this->webroot_sitemap_is_ours($path, $settings)) {
                wp_delete_file($path);
            }
            return false;
        }

        $xml = $this->wrap_urlset($entries, $settings, false);
        return $this->save_sitemap_to_file($xml, 'local-sitemap.xml');
    }

    /**
     * Build the local business sitemap entries.
     *
     * Returns a single URL entry pointing at the on-site page that carries the
     * business's LocalBusiness/Organization schema (the configured business URL
     * when it's on this site, otherwise the homepage). Gated — like Rank Math's
     * `local-sitemap.xml` — on a business (non-person) type being configured
     * with an actual location (address or geo coordinates). Returns an empty
     * array when no business location is set, so no empty local sitemap is
     * written or added to the index.
     *
     * @since 1.15.x
     * @return array Zero or one URL entry
     */
    /**
     * Does this site publish a local business sitemap right now?
     *
     * The same gate {@see self::regenerate_local_sitemap()} applies, asked
     * without writing anything. Callers that need to know whether the document
     * exists must not test the filesystem: under dynamic delivery it is served
     * from PHP and there is no file, which is how `local-sitemap.xml` came to be
     * dropped from robots.txt on exactly those sites (#752).
     *
     * @since 2.9.0
     *
     * @since 2.27.0 Also false while the site has turned the local sitemap
     *               off (#1821).
     *
     * @param array|null $settings Sitemap settings (falls back to saved ones).
     * @return bool True when the local sitemap has content to publish.
     */
    public function publishes_local_sitemap(?array $settings = null): bool {
        return !empty($this->collect_local_entries($settings ?? $this->get_settings('site')));
    }

    /**
     * Has the site left the local sitemap on?
     *
     * A site saved before the setting existed has no value for it, and that
     * reads as on: the local sitemap was always published, so an update must
     * not take it away (#1821).
     *
     * @since 2.27.0
     *
     * @param array $settings Sitemap settings.
     * @return bool
     */
    public static function local_sitemap_enabled(array $settings): bool {
        if (!array_key_exists('local_sitemap_enabled', $settings)) {
            return true;
        }

        return filter_var($settings['local_sitemap_enabled'], FILTER_VALIDATE_BOOLEAN);
    }

    private function collect_local_entries(array $settings): array {
        // Turned off in the XML Sitemap settings (#1821). The business identity
        // and its LocalBusiness schema stay; only the sitemap is not published,
        // and regenerate_local_sitemap() removes our stale static copy.
        if (!self::local_sitemap_enabled($settings)) {
            return [];
        }

        if (!class_exists('ThinkRank\\SEO\\Site_Identity_Manager')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-site-identity-manager.php';
        }

        $identity = (new \ThinkRank\SEO\Site_Identity_Manager())->get_settings('site');

        // Gate like Rank Math's local sitemap: a business (non-person) identity
        // is configured. We only emit a single URL (the location page), so a
        // full postal address is NOT required — requiring one wrongly excluded
        // migrated sites, since the Rank Math importer carries over business
        // type/name/phone but not the address. Personal sites, and sites with no
        // business identity at all, get no local sitemap.
        $business_type = strtolower((string) ($identity['business_type'] ?? ''));
        if ($business_type === 'person') {
            return [];
        }
        if ($business_type === '' && empty($identity['business_name'])) {
            return [];
        }

        // Prefer the configured business URL when it points at this site;
        // otherwise fall back to the homepage (which outputs the schema).
        $location_url = home_url('/');
        if (!empty($identity['business_url'])) {
            $candidate = esc_url_raw((string) $identity['business_url']);
            if ($candidate && wp_parse_url($candidate, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST)) {
                $location_url = $candidate;
            }
        }

        // Omit lastmod — no real modification source for the local business URL.
        return [$this->generate_url_entry($location_url, '', 0.8, 'weekly')];
    }

    /**
     * Resolve a streaming entry source for a sitemap type.
     *
     * Returns an iterable that yields the type's <url> entries one at a time
     * (so the paginator never materializes the whole type), the image-namespace
     * flag, or null when the type isn't one we build (caller falls back to a
     * single general sitemap). Entry order matches the previous array-based
     * collect_type_entries() exactly.
     *
     * @param string $type     Sitemap type.
     * @param array  $settings Sitemap settings.
     * @return array{entries: iterable<string>, image_ns: bool}|null
     */
    private function stream_type_entries(string $type, array $settings): ?array {
        switch ($type) {
            case 'posts':
                return ['entries' => $this->collect_post_entries_iter(['post'], $settings), 'image_ns' => true];

            case 'pages':
                // The homepage lives in the pages sitemap (parity with prior
                // output) and is emitted first; collect_post_entries_iter()
                // already excludes the static front page, so there's no duplicate.
                $entries = (function () use ($settings) {
                    $home = $this->homepage_entry($settings);
                    if ($home !== '') {
                        yield $home;
                    }
                    yield from $this->collect_post_entries_iter(['page'], $settings);
                })();
                return ['entries' => $entries, 'image_ns' => true];

            case 'categories':
                return ['entries' => $this->collect_taxonomy_entries_iter('category', $settings), 'image_ns' => false];

            case 'tags':
                return ['entries' => $this->collect_taxonomy_entries_iter('post_tag', $settings), 'image_ns' => false];

            case 'products':
                $entries = post_type_exists('product') ? $this->collect_post_entries_iter(['product'], $settings) : [];
                return ['entries' => $entries, 'image_ns' => true];

            default:
                // Resolve a preset's display name to the object it streams, so
                // 'product_categories' is an ordinary taxonomy child rather than
                // a case of its own (#690).
                $alias  = self::CHILD_TYPE_ALIASES[$type] ?? null;
                $object = $alias ?? $type;

                $custom_post_types = get_post_types(['public' => true, '_builtin' => false], 'names');
                if (in_array($object, $custom_post_types, true)) {
                    return ['entries' => $this->collect_post_entries_iter([$object], $settings), 'image_ns' => true];
                }

                // Custom taxonomies reach index mode here, streamed through the
                // same iterator flat mode uses so the two modes emit identical
                // URLs for the same settings.
                if (taxonomy_exists($object) && $this->should_include_taxonomy($object)) {
                    return ['entries' => $this->collect_taxonomy_entries_iter($object, $settings), 'image_ns' => false];
                }

                // An aliased child whose object is gone (WooCommerce deactivated)
                // streams nothing. generate_multiple_sitemaps() skips it before
                // it gets here (#1049); null used to hand it the whole-site
                // fallback, dumping every URL on the site into a file named
                // for products, so an empty stream stays the answer here.
                //
                // A registered taxonomy this generator will not emit
                // (`post_format`, `nav_menu`, a non-public one) gets the same
                // answer. generate_multiple_sitemaps() skips those before they
                // reach here, so nothing takes this path today.
                if ($alias !== null || taxonomy_exists($object)) {
                    return ['entries' => [], 'image_ns' => false];
                }

                return null;
        }
    }

    /**
     * Write one sitemap page file and record it in the results + index child list.
     *
     * @since 1.14.0
     *
     * @param string $url             Sitemap page URL
     * @param string $xml             Sitemap XML
     * @param string $type            Sitemap type (for reporting)
     * @param int    $url_count       Number of URLs in this page
     * @param array  $results         Results accumulator (by reference)
     * @param array  $index_children  Index child list (by reference)
     * @return void
     */
    private function write_sitemap_page(string $url, string $xml, string $type, int $url_count, array &$results, array &$index_children): void {
        $filename = basename(wp_parse_url($url, PHP_URL_PATH));

        if ($this->save_sitemap_to_file($xml, $filename)) {
            $results['sitemaps_generated'][] = [
                'url'       => $url,
                'type'      => $type,
                'filename'  => $filename,
                'url_count' => $url_count,
            ];
            $results['total_urls'] += $url_count;
            $index_children[] = ['url' => $url, 'lastmod' => self::newest_lastmod($xml)];
        } else {
            $results['errors'][] = "Failed to save sitemap: {$filename}";
            $results['success'] = false;
        }
    }

    /**
     * The newest `<lastmod>` among a page's own entries, or '' when none has one.
     *
     * The index used to stamp every child with the build time, so a rebuild
     * caused by one post told crawlers that every child had changed (#1553).
     * Each entry's lastmod is already its real modified time, and entries
     * with no known time (terms, the local business URL) carry none, so the
     * page's newest entry is its own modified time.
     *
     * @since 2.21.1
     *
     * @param string $xml Sitemap page XML.
     * @return string ISO 8601 time, or '' when unknown.
     */
    private static function newest_lastmod(string $xml): string {
        if (!preg_match_all('#<lastmod>([^<]+)</lastmod>#', $xml, $matches)) {
            return '';
        }

        $times = array_filter(array_map('strtotime', $matches[1]));

        return empty($times) ? '' : gmdate('c', max($times));
    }

    /**
     * Delete pagination files left over when a type shrinks to fewer pages.
     *
     * For a base URL like /sitemap-posts.xml, removes sitemap-posts-N.xml files
     * whose page number N exceeds the current page count. Page 1 (the base file,
     * which has no -N suffix) is never touched.
     *
     * @since 1.14.0
     *
     * @since 2.1.1 Each candidate must pass the content ownership test — a
     *              `-N.xml` page of another plugin's sitemap paginates our
     *              stem exactly as ours does (#515).
     *
     * @param string $base_url      Base (page 1) sitemap URL
     * @param int    $current_pages Number of pages generated this run
     * @param array  $settings      Sitemap settings, for the ownership test.
     * @return void
     */
    private function cleanup_stale_pages(string $base_url, int $current_pages, array $settings): void {
        // See prune_orphaned_segments(): a dynamic render deletes nothing.
        if ($this->is_collecting()) {
            return;
        }

        $filename = basename(wp_parse_url($base_url, PHP_URL_PATH));
        if (!preg_match('/^(.*)\.xml$/i', $filename, $m)) {
            return;
        }
        $stem = $m[1];

        global $wp_filesystem;
        if (!$wp_filesystem) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        if (!$wp_filesystem) {
            return;
        }

        $candidates = glob(ABSPATH . $stem . '-*.xml') ?: [];
        foreach ($candidates as $path) {
            // Only delete numeric-suffixed pages beyond the current count.
            if (preg_match('/-(\d+)\.xml$/', basename($path), $mm)
                && (int) $mm[1] > $current_pages
                && $this->webroot_sitemap_is_ours($path, $settings)) {
                $wp_filesystem->delete($path);
            }
        }
    }

    /**
     * Sitemap URLs contributed by other plugins.
     *
     * ThinkRank owns the sitemap index and the robots.txt `Sitemap:` lines, so a
     * companion plugin that serves its own sitemap — Pro's news and video
     * sitemaps, for instance — had no way to be discovered: it appeared in
     * neither, leaving manual Search Console submission as the only route in
     * (#104). Registering here puts a sitemap in the index when one exists, and
     * in robots.txt when it does not.
     *
     * Callers get root-relative paths. Entries are normalised to a leading
     * slash, de-duplicated, and anything that is not a non-empty string is
     * dropped, so one badly-behaved callback cannot produce a malformed index.
     *
     * @since 2.3.1
     *
     * @return string[] Root-relative sitemap paths, e.g. ['/news-sitemap.xml'].
     */
    public static function additional_sitemaps(): array {
        /**
         * Filters the sitemaps contributed by other plugins.
         *
         * @since 2.3.1
         *
         * @param string[] $sitemaps Root-relative sitemap paths.
         */
        $sitemaps = apply_filters('thinkrank_additional_sitemaps', []);

        if (!is_array($sitemaps)) {
            return [];
        }

        // Both consumers resolve an entry with home_url(), which prefixes the
        // install's own directory. Everything below is measured against that so
        // an absolute URL is reduced to what home_url() will put back.
        $home      = wp_parse_url(home_url('/'));
        $home_host = strtolower((string) ($home['host'] ?? ''));
        $home_path = '/' . trim((string) ($home['path'] ?? ''), '/');

        $clean = [];
        foreach ($sitemaps as $sitemap) {
            if (!is_string($sitemap)) {
                continue;
            }

            $sitemap = trim($sitemap);
            if ('' === $sitemap) {
                continue;
            }

            // A full URL on this site is accepted and reduced to the part
            // home_url() does not already supply, so a caller that reached for
            // home_url() still lands in the right place — including on a
            // subdirectory install, where keeping the whole path would repeat
            // the directory. A URL on another host is dropped rather than
            // rewritten: the sitemaps protocol will not accept a cross-host
            // child anyway, and reusing its path would advertise a URL on this
            // site that does not exist.
            if (preg_match('#^(https?:)?//#i', $sitemap)) {
                $parts = wp_parse_url('//' === substr($sitemap, 0, 2) ? 'https:' . $sitemap : $sitemap);
                if (!is_array($parts)) {
                    continue;
                }

                if (strtolower((string) ($parts['host'] ?? '')) !== $home_host) {
                    continue;
                }

                $path = (string) ($parts['path'] ?? '');
                if ('' === $path) {
                    continue;
                }

                if ('/' !== $home_path && ($path === $home_path || 0 === strpos($path, $home_path . '/'))) {
                    $path = substr($path, strlen($home_path));
                }

                // A sitemap served from a query string keeps it; dropping the
                // query would point at a different document.
                $query   = (string) ($parts['query'] ?? '');
                $sitemap = $path . ('' !== $query ? '?' . $query : '');
            }

            $clean[] = '/' . ltrim($sitemap, '/');
        }

        return array_values(array_unique($clean));
    }

    /**
     * Generate sitemap index XML from the list of child sitemap files produced
     * during generation (each already resolved to its final, possibly paginated,
     * URL).
     *
     * @since 1.0.0 (signature updated 1.14.0)
     * @since 2.21.1 A child's lastmod is its newest entry's, or absent.
     * @param array $children Array of ['url' => string, 'lastmod' => string] child sitemap entries
     * @param array $settings Sitemap settings
     * @return string Sitemap index XML
     */
    private function generate_sitemap_index(array $children, array $settings): string {
        $xml = $this->xml_prolog($settings, 'index');
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        $site_url = home_url();

        foreach ($children as $child) {
            $sitemap_url = $child['url'] ?? '';
            if ($sitemap_url === '') {
                continue;
            }
            if (!str_starts_with($sitemap_url, 'http')) {
                $sitemap_url = $site_url . $sitemap_url;
            }

            $xml .= "  <sitemap>\n";
            $xml .= "    <loc>" . esc_url(Url_Scheme::apply($sitemap_url)) . "</loc>\n";
            // Only a child whose own entries carry a time gets one: the local
            // business file, term sitemaps and other plugins' sitemaps have no
            // real modification time here, and an absent lastmod is valid.
            $lastmod = (string) ($child['lastmod'] ?? '');
            if ($lastmod !== '') {
                $xml .= "    <lastmod>" . self::xml_text($lastmod) . "</lastmod>\n";
            }
            $xml .= "  </sitemap>\n";
        }

        $xml .= '</sitemapindex>';

        return $xml;
    }

    /**
     * Count URLs in sitemap XML content
     *
     * @since 1.0.0
     * @param string $sitemap_xml Sitemap XML content
     * @return int Number of URLs
     */
    private function count_urls_in_xml(string $sitemap_xml): int {
        return substr_count($sitemap_xml, '<url>');
    }

    /**
     * The post IDs the Exclude Posts setting names, or none when it does not
     * parse.
     *
     * Shared by the post walk and the homepage entry, so both leave out the
     * same posts (#1601).
     *
     * @since 2.22.1
     *
     * @param array $settings Sitemap settings.
     * @return int[]
     */
    private function parse_exclude_posts(array $settings): array {
        if (empty($settings['exclude_posts'])) {
            return [];
        }

        try {
            return $this->validate_exclude_posts($settings['exclude_posts']);
        } catch (InvalidArgumentException $e) {
            // An unparseable list excludes nothing, as it always has.
            return [];
        }
    }

    /**
     * Validate and sanitize exclude posts input
     *
     * @since 1.0.0
     * @since 2.17.1 Takes any value and rejects a non-string as invalid
     *               instead of raising a TypeError (#980).
     * @param mixed $exclude_posts Comma-separated post IDs
     * @return array Validated post IDs
     * @throws InvalidArgumentException If validation fails
     */
    private function validate_exclude_posts($exclude_posts): array {
        if (empty($exclude_posts)) {
            return [];
        }

        if (!is_string($exclude_posts)) {
            throw new InvalidArgumentException('Exclude posts must be a comma-separated list of post IDs');
        }

        // Limit input length to prevent DoS
        if (strlen($exclude_posts) > 1000) {
            throw new InvalidArgumentException('Exclude posts list too long (max 1000 characters)');
        }

        // Validate comma-separated integers only
        if (!preg_match('/^[\d,\s]+$/', $exclude_posts)) {
            throw new InvalidArgumentException('Exclude posts must contain only numbers and commas');
        }

        $ids = array_map('intval', array_filter(explode(',', $exclude_posts)));

        // Limit number of exclusions to prevent performance issues
        if (count($ids) > 100) {
            throw new InvalidArgumentException('Too many posts to exclude (max 100)');
        }

        return array_filter($ids, function($id) {
            return $id > 0; // Only positive integers
        });
    }

    /**
     * Validate and sanitize exclude terms input
     *
     * @since 1.0.0
     * @since 2.17.1 Takes any value and rejects a non-string as invalid
     *               instead of raising a TypeError (#980).
     * @param mixed $exclude_terms Comma-separated term IDs
     * @return array Validated term IDs
     * @throws InvalidArgumentException If validation fails
     */
    private function validate_exclude_terms($exclude_terms): array {
        if (empty($exclude_terms)) {
            return [];
        }

        if (!is_string($exclude_terms)) {
            throw new InvalidArgumentException('Exclude terms must be a comma-separated list of term IDs');
        }

        // Limit input length to prevent DoS
        if (strlen($exclude_terms) > 1000) {
            throw new InvalidArgumentException('Exclude terms list too long (max 1000 characters)');
        }

        // Validate comma-separated integers only
        if (!preg_match('/^[\d,\s]+$/', $exclude_terms)) {
            throw new InvalidArgumentException('Exclude terms must contain only numbers and commas');
        }

        $ids = array_map('intval', array_filter(explode(',', $exclude_terms)));

        // Limit number of exclusions to prevent performance issues
        if (count($ids) > 100) {
            throw new InvalidArgumentException('Too many terms to exclude (max 100)');
        }

        return array_filter($ids, function($id) {
            return $id > 0; // Only positive integers
        });
    }

    /**
     * Validate and sanitize custom URL pattern
     *
     * @since 1.0.0
     * @since 2.17.1 Takes any value and rejects a non-string as invalid
     *               instead of raising a TypeError (#980).
     * @param mixed $pattern Custom URL pattern
     * @return string Validated and sanitized pattern
     * @throws InvalidArgumentException If validation fails
     */
    private function validate_custom_url_pattern($pattern): string {
        if (empty($pattern)) {
            return 'sitemap-{type}.xml';
        }

        if (!is_string($pattern)) {
            throw new InvalidArgumentException('URL pattern must be a string');
        }

        // Remove any HTML/script tags to prevent XSS
        $pattern = wp_strip_all_tags($pattern);

        // Limit pattern length
        if (strlen($pattern) > 100) {
            throw new InvalidArgumentException('URL pattern too long (max 100 characters)');
        }

        // Validate pattern format - only allow safe characters
        if (!preg_match('/^[a-zA-Z0-9\-_{}\.]+$/', $pattern)) {
            throw new InvalidArgumentException('URL pattern contains invalid characters. Only letters, numbers, hyphens, underscores, dots, and {type} are allowed');
        }

        // Ensure it contains {type} placeholder
        if (strpos($pattern, '{type}') === false) {
            throw new InvalidArgumentException('URL pattern must contain {type} placeholder');
        }

        // Ensure it ends with .xml
        if (!str_ends_with($pattern, '.xml')) {
            $pattern .= '.xml';
        }

        return sanitize_file_name($pattern);
    }

    /**
     * Validate sitemap URL
     *
     * @since 1.0.0
     * @since 2.17.1 Takes any value and rejects a non-string as invalid
     *               instead of raising a TypeError (#980).
     * @param mixed $url Sitemap URL
     * @return string Validated and sanitized URL
     * @throws InvalidArgumentException If validation fails
     */
    private function validate_sitemap_url($url): string {
        if (empty($url)) {
            throw new InvalidArgumentException('Sitemap URL cannot be empty');
        }

        if (!is_string($url)) {
            throw new InvalidArgumentException('Sitemap URL must be a string');
        }

        // Remove leading/trailing whitespace
        $url = trim($url);

        // Limit URL length
        if (strlen($url) > 200) {
            throw new InvalidArgumentException('Sitemap URL too long (max 200 characters)');
        }

        // Ensure it starts with /
        if (!str_starts_with($url, '/')) {
            $url = '/' . $url;
        }

        // Validate URL path format
        if (!preg_match('/^\/[a-zA-Z0-9\-_\/\.]+\.xml$/', $url)) {
            throw new InvalidArgumentException('Invalid sitemap URL format. Must be a valid path ending with .xml');
        }

        // Prevent directory traversal
        if (strpos($url, '..') !== false) {
            throw new InvalidArgumentException('Directory traversal not allowed in sitemap URL');
        }

        // Prevent multiple slashes
        $url = preg_replace('/\/+/', '/', $url);

        return sanitize_url($url);
    }

    /**
     * Validate links per sitemap setting
     *
     * @since 1.0.0
     * @param mixed $links_per_sitemap Links per sitemap value
     * @return int Validated links per sitemap
     * @throws InvalidArgumentException If validation fails
     */
    private function validate_links_per_sitemap($links_per_sitemap): int {
        // intval() turns an array into 0 or 1, so ['1'] used to pass and be
        // stored as an array (#980).
        if (!is_numeric($links_per_sitemap)) {
            throw new InvalidArgumentException('Links per sitemap must be a number');
        }

        $links = intval($links_per_sitemap);

        if ($links < 1) {
            throw new InvalidArgumentException('Links per sitemap must be at least 1');
        }

        if ($links > 50000) {
            throw new InvalidArgumentException('Links per sitemap cannot exceed 50,000');
        }

        return $links;
    }

    /**
     * Validate sitemap filename for security
     *
     * @since 1.0.0
     * @param string $filename Filename to validate
     * @return string Validated and sanitized filename
     * @throws InvalidArgumentException If validation fails
     */
    private function validate_sitemap_filename(string $filename): string {
        if (empty($filename)) {
            return 'sitemap.xml';
        }

        // Remove any path components to prevent directory traversal
        $filename = basename($filename);

        // Limit filename length
        if (strlen($filename) > 100) {
            throw new InvalidArgumentException('Filename too long (max 100 characters)');
        }

        // Validate filename format - only allow safe characters
        if (!preg_match('/^[a-zA-Z0-9\-_\.]+$/', $filename)) {
            throw new InvalidArgumentException('Filename contains invalid characters. Only letters, numbers, hyphens, underscores, and dots are allowed');
        }

        // Prevent directory traversal attempts
        if (strpos($filename, '..') !== false) {
            throw new InvalidArgumentException('Directory traversal not allowed in filename');
        }

        // Ensure it ends with .xml
        if (!str_ends_with($filename, '.xml')) {
            $filename .= '.xml';
        }

        // Additional sanitization
        $filename = sanitize_file_name($filename);

        // Final security check - ensure it's still a valid XML filename
        if (!preg_match('/^[a-zA-Z0-9\-_]+\.xml$/', $filename)) {
            throw new InvalidArgumentException('Invalid XML filename after sanitization');
        }

        return $filename;
    }

    /**
     * Whether a taxonomy's empty terms are listed in the sitemap.
     *
     * None are, WooCommerce product categories included. An empty category
     * archive is a thin page that answers 200 with `index, follow` and no
     * products ("Uncategorized" on every store), and keeping product
     * categories (#979) also stopped an otherwise empty product-category
     * sitemap from being reported as having nothing to publish (#1240).
     * The filter keeps them for a store that wants its empty categories
     * listed (#1358).
     *
     * @since 2.19.0
     *
     * @param string $taxonomy Taxonomy slug.
     * @return bool
     */
    public static function keeps_empty_terms(string $taxonomy): bool {
        /**
         * Filter whether the sitemap lists a taxonomy's empty terms.
         *
         * @since 2.19.0
         *
         * @param bool   $keep     False by default.
         * @param string $taxonomy Taxonomy slug.
         */
        return (bool) apply_filters('thinkrank_sitemap_keep_empty_terms', false, $taxonomy);
    }
}
