<?php

/**
 * Site Identity Manager Class
 *
 * Comprehensive site identity management with title formats, separators,
 * breadcrumb navigation, robots.txt management, and site identity optimization.
 * Implements 2025 SEO best practices with real industry-standard algorithms.
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Ensure dependencies are loaded
if (!class_exists('ThinkRank\\SEO\\Abstract_SEO_Manager')) {
    require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-abstract-seo-manager.php';
}

if (!interface_exists('ThinkRank\\SEO\\Interfaces\\SEO_Manager_Interface')) {
    require_once THINKRANK_PLUGIN_DIR . 'includes/seo/interfaces/class-seo-manager-interface.php';
}

// thinkrank_webroot_delete_robots_txt(): the header test that decides whether
// a robots.txt in the web root is ours to remove, shared with deactivation and
// uninstall.
require_once __DIR__ . '/../cleanup-webroot.php';

/**
 * Site Identity Manager Class
 *
 * Manages all aspects of site identity including title formats, breadcrumbs,
 * robots.txt, and global SEO settings with context-aware optimization.
 *
 * @since 1.0.0
 */
class Site_Identity_Manager extends Abstract_SEO_Manager {

    /**
     * The per-context title formats as ThinkRank ships them.
     *
     * These are not in get_default_settings(): the admin screen seeds them on
     * first save, so on a real install they are stored values, indistinguishable
     * from a template the user typed. The migration needs to tell those two
     * apart — it may overwrite a shipped default with an imported template, and
     * must never overwrite a choice the user made — so this is the record of
     * what "untouched" looks like.
     *
     * Keep in step with getDefaultSettings() in
     * src/admin/components/essential-seo/SiteIdentityTab.js. SiteIdentityTitleFormatDefaultsTest
     * fails when the two drift.
     *
     * @since 2.8.0
     * @var array<string, string>
     */
    public const TITLE_FORMAT_DEFAULTS = [
        'homepage_title' => '%site_title% %sep% %site_description%',
        'post_title'     => '%post_title% %sep% %site_title%',
        'page_title'     => '%page_title% %sep% %site_title%',
        'category_title' => '%category_title% %sep% %site_title%',
        'tag_title'      => '%tag_title% %sep% %site_title%',
        'author_title'   => '%author_name% %sep% %site_title%',
        'search_title'   => 'Search Results for "%search_term%" %sep% %site_title%',
        'archive_title'  => '%archive_title% %sep% %site_title%',
    ];

    /**
     * WordPress filesystem instance
     *
     * @since 1.0.0
     * @var \WP_Filesystem_Base|null
     */
    private $filesystem = null;

    /**
     * Title format templates with dynamic placeholders
     *
     * A constant since 2.18.1, so the ability schema can list the names
     * without building a manager.
     *
     * @since 1.0.0
     * @var array
     */
    private const TITLE_TEMPLATES = [
        'default' => '%title% %separator% %sitename%',
        'reverse' => '%sitename% %separator% %title%',
        'title_only' => '%title%',
        'sitename_only' => '%sitename%',
        'custom' => '%title% %separator% %sitename% %separator% %tagline%',
        'category' => '%title% %separator% %category% %separator% %sitename%',
        'author' => '%title% %separator% %author% %separator% %sitename%',
        'date' => '%title% %separator% %date% %separator% %sitename%',
        'search' => 'Search Results for "%searchterm%" %separator% %sitename%',
        '404' => 'Page Not Found %separator% %sitename%'
    ];

    /**
     * Available title separators with their specifications
     *
     * @since 1.0.0
     * @var array
     */
    public static array $title_separators = [
        'pipe' => [
            'symbol' => '|',
            'name' => 'Pipe',
            'description' => 'Vertical bar separator (most common)',
            'seo_score' => 10
        ],
        'dash' => [
            'symbol' => '-',
            'name' => 'Dash',
            'description' => 'Hyphen separator (clean and readable)',
            'seo_score' => 9
        ],
        'bullet' => [
            'symbol' => '•',
            'name' => 'Bullet',
            'description' => 'Bullet point separator (modern)',
            'seo_score' => 8
        ],
        'colon' => [
            'symbol' => ':',
            'name' => 'Colon',
            'description' => 'Colon separator (formal)',
            'seo_score' => 7
        ],
        'greater' => [
            'symbol' => '>',
            'name' => 'Greater Than',
            'description' => 'Arrow-like separator (hierarchical)',
            'seo_score' => 6
        ],
        'tilde' => [
            'symbol' => '~',
            'name' => 'Tilde',
            'description' => 'Wave separator (unique)',
            'seo_score' => 5
        ]
    ];

    /**
     * Get the currently active title separator symbol
     *
     * @since 1.0.0
     * @return string Separator symbol
     */
    public static function get_active_separator_symbol(): string {
        $manager = new self();
        $settings = $manager->get_settings('site');
        $separator_key = $settings['title_separator'] ?? 'pipe';

        return self::$title_separators[$separator_key]['symbol'] ?? '|';
    }

    /**
     * What the site is, as the setup wizard asks it.
     *
     * The identity_type values. Nothing is published from it, but the
     * update-site-identity-settings ability offers it, so it is declared
     * once here for the ability's enum (#1344).
     *
     * @since 2.18.1
     * @var string[]
     */
    public const IDENTITY_TYPES = ['blog', 'business', 'portfolio', 'other'];

    /**
     * Whom the site speaks for: the represents values.
     *
     * @since 2.18.1
     * @var string[]
     */
    public const REPRESENTS = ['person', 'organization'];

    /**
     * The title_template names, the default first.
     *
     * @since 2.18.1
     *
     * @return string[]
     */
    public static function title_template_names(): array {
        return array_map('strval', array_keys(self::TITLE_TEMPLATES));
    }

    /**
     * The title_separator names, the default first.
     *
     * @since 2.18.1
     *
     * @return string[]
     */
    public static function title_separator_names(): array {
        return array_map('strval', array_keys(self::$title_separators));
    }

    /**
     * The breadcrumb_type names, the default first.
     *
     * @since 2.18.1
     *
     * @return string[]
     */
    public static function breadcrumb_type_names(): array {
        return array_map('strval', array_keys(self::BREADCRUMB_TYPES));
    }

    /**
     * The site's name: the Site Identity Site Name, else the WordPress title.
     *
     * The Site Name field promises it is used wherever %sitename% appears, but
     * only the Site Identity title formats and the WebSite node read it. The
     * Content Types templates, the author templates, og:site_name and the
     * schema publisher and seller kept get_bloginfo('name'), so setting a
     * brand name split the site in two (#1331). Every one of those reads this.
     *
     * @since 2.19.0
     *
     * @return string Site name, never empty while WordPress has a title.
     */
    public static function site_name(): string {
        $settings = (new self())->get_settings('site');
        $name     = trim((string) ($settings['site_name'] ?? ''));

        return '' !== $name ? $name : (string) get_bloginfo('name');
    }

    /**
     * Breadcrumb types and their configurations
     *
     * @since 1.0.0
     * @var array
     */
    private const BREADCRUMB_TYPES = [
        'hierarchical' => [
            'name' => 'Hierarchical',
            'description' => 'Based on page hierarchy and categories',
            'schema_type' => 'BreadcrumbList',
            'seo_value' => 10
        ],
        'taxonomy' => [
            'name' => 'Taxonomy-based',
            'description' => 'Based on post categories and tags',
            'schema_type' => 'BreadcrumbList',
            'seo_value' => 9
        ],
        'path' => [
            'name' => 'URL Path',
            'description' => 'Based on URL structure',
            'schema_type' => 'BreadcrumbList',
            'seo_value' => 8
        ],
        'custom' => [
            'name' => 'Custom',
            'description' => 'Manually defined breadcrumb structure',
            'schema_type' => 'BreadcrumbList',
            'seo_value' => 7
        ]
    ];

    /**
     * Robots.txt directives and their specifications
     *
     * @since 1.0.0
     * @var array
     */
    private array $robots_directives = [
        'user_agent' => [
            'required' => true,
            'description' => 'Specifies which web crawler the rules apply to',
            'examples' => ['*', 'Googlebot', 'Bingbot', 'Yandexbot']
        ],
        'disallow' => [
            'required' => false,
            'description' => 'Specifies paths that should not be crawled',
            'examples' => ['/admin/', '/wp-admin/', '/wp-includes/', '/private/']
        ],
        'allow' => [
            'required' => false,
            'description' => 'Specifies paths that should be crawled (overrides disallow)',
            'examples' => ['/wp-admin/admin-ajax.php', '/wp-content/uploads/']
        ],
        'sitemap' => [
            'required' => false,
            'description' => 'Specifies the location of XML sitemaps',
            'examples' => ['/sitemap.xml', '/sitemap_index.xml']
        ],
        'crawl_delay' => [
            'required' => false,
            'description' => 'Specifies delay between requests (in seconds)',
            'examples' => ['1', '5', '10']
        ]
    ];

    /**
     * Site identity elements configuration
     *
     * @since 1.0.0
     * @var array
     */
    private array $identity_elements = [
        'logo' => [
            'type' => 'image',
            'required' => false,
            'description' => 'Site logo for branding and schema markup',
            'recommended_size' => '600x60',
            'max_size' => '2MB'
        ],
        'favicon' => [
            'type' => 'image',
            'required' => false,
            'description' => 'Site favicon for browser tabs',
            'recommended_size' => '32x32',
            'formats' => ['ico', 'png']
        ],
        'apple_touch_icon' => [
            'type' => 'image',
            'required' => false,
            'description' => 'Apple touch icon for iOS devices',
            'recommended_size' => '180x180',
            'format' => 'png'
        ],
        'site_name' => [
            'type' => 'text',
            'required' => true,
            'description' => 'Official site name for branding',
            'max_length' => 60
        ],
        'tagline' => [
            'type' => 'text',
            'required' => false,
            'description' => 'Site tagline or slogan',
            'max_length' => 160
        ],
        'description' => [
            'type' => 'text',
            'required' => false,
            'description' => 'Site description for meta tags',
            'max_length' => 160
        ]
    ];

    /**
     * Constructor
     *
     * @since 1.0.0
     */
    /**
     * The square derivatives wp_site_icon() asks for.
     *
     * Core generates these only through its own Site Icon crop flow, so an
     * image chosen as a ThinkRank favicon straight from the media library has
     * none of them and every sizes="" declaration is a near miss (#571).
     *
     * @since 2.3.1
     * @var int[]
     */
    public const ICON_SIZES = [32, 180, 192, 270];

    /**
     * Transient holding resolved icon URLs, keyed by configured URL and size.
     *
     * The site-icon filter runs in wp_head on every FRONT-END request, and
     * resolving a URL to its attachment costs an uncached postmeta query. The
     * mapping only changes when the icon setting does, so it is cached here and
     * dropped on save.
     *
     * @since 2.3.1
     * @var string
     */
    public const ICON_URL_TRANSIENT = 'thinkrank_site_icon_urls';

    /**
     * Marker for the one-time derivative backfill on existing installs.
     *
     * @since 2.3.1
     * @var string
     */
    public const ICON_BACKFILL_OPTION = 'thinkrank_site_icon_sizes_backfilled';

    /**
     * Whether the icon-derivative listener has been registered this request.
     *
     * Static because `thinkrank_seo_settings_saved` is a global hook — one
     * listener serves every instance, and this class is constructed on the
     * front end as well as in admin.
     *
     * @since 2.3.1
     * @var bool
     */
    private static bool $icon_sizes_listener_registered = false;

    /**
     * Whether the robots.txt resync listener is registered for this request.
     *
     * @since 2.14.0
     * @var bool
     */
    private static bool $robots_sync_listener_registered = false;

    /**
     * Flag set when a plugin change may have altered the sitemap set.
     *
     * @since 2.14.0
     * @var string
     */
    public const ROBOTS_RESYNC_OPTION = 'thinkrank_robots_txt_resync_pending';

    /**
     * Flag set when a plugin change may have altered the sitemap index.
     *
     * Separate from ROBOTS_RESYNC_OPTION because the two files exist
     * independently: that flag is only set when a physical robots.txt exists,
     * and the sitemap index needs rebuilding whether or not it does.
     *
     * @since 2.14.1
     * @var string
     */
    public const SITEMAP_RESYNC_OPTION = 'thinkrank_sitemap_contributors_changed';

    /**
     * ThinkRank Pro's News / Video sitemap settings.
     *
     * Turning either on adds a `Sitemap:` line through
     * `thinkrank_additional_sitemaps`, so a save of it is a change to what
     * robots.txt should list.
     *
     * @since 2.19.0
     * @var string
     */
    public const PRO_PUBLISHER_SITEMAPS_OPTION = 'thinkrank_pro_publisher_sitemaps';

    /**
     * Option recording every sitemap path ThinkRank has advertised in
     * robots.txt on this site.
     *
     * The generated Sitemap lines are stored unfenced at the end of the body,
     * so the strip needs provenance to tell them from a line the owner typed
     * there. A path on this host is ours only once ThinkRank has written it
     * here, not because it is a conventional sitemap name: an owner line for
     * another provider at `/wp-sitemap.xml` or `/sitemap.xml` stays (#1324).
     * Read only when robots.txt is rendered, so it is not autoloaded.
     *
     * @since 2.19.0
     * @var string
     */
    public const ROBOTS_SITEMAP_PATHS_OPTION = 'thinkrank_robots_sitemap_paths';

    /**
     * Sitemap paths ThinkRank advertised before it recorded what it wrote.
     *
     * Used only while ROBOTS_SITEMAP_PATHS_OPTION has never been stored, so a
     * body saved by an older version still has its generated block, stale Pro
     * lines included (#835), recognised once. Whatever that first render
     * removes is recorded, and from then on only the record decides.
     *
     * @since 2.19.0
     * @var string[]
     */
    private const LEGACY_SITEMAP_PATHS = ['/sitemap.xml', '/sitemap_index.xml', '/wp-sitemap.xml', '/local-sitemap.xml', '/news-sitemap.xml', '/video-sitemap.xml'];

    /**
     * Setting keys whose change alters the robots.txt ThinkRank serves.
     *
     * A physical robots.txt is served by the web server as it stands, so a
     * save carrying any of these has to rewrite it through
     * sync_robots_txt_file() or the file keeps serving the old rules. The
     * body and the management toggle are obvious; ai_crawler_rules and
     * allow_search_engines are composed into the output at render time, so
     * they count too (#657, #1201). Both write paths, the REST save and the
     * update-site-identity-settings ability, read this one list so they
     * cannot drift apart again.
     *
     * @since 2.17.0
     * @var string[]
     */
    public const ROBOTS_OUTPUT_KEYS = [
        'robots_txt_content',
        'robots_txt_enabled',
        'ai_crawler_rules',
        'allow_search_engines',
    ];

    public function __construct() {
        parent::__construct('site_identity');

        if (!self::$icon_sizes_listener_registered) {
            self::$icon_sizes_listener_registered = true;
            add_action('thinkrank_seo_settings_saved', [$this, 'generate_icon_sizes_on_save'], 10, 2);
            // Admin only: resizing is not front-end work, and admin traffic is
            // enough to run a one-time backfill promptly.
            add_action('admin_init', [self::class, 'maybe_backfill_icon_sizes']);
        }

        if (!self::$robots_sync_listener_registered) {
            self::$robots_sync_listener_registered = true;

            // A physical robots.txt bypasses PHP entirely, so composing the
            // Sitemap block at render time fixes the served output only on
            // sites with no file. Activating or deactivating a sitemap
            // contributor changes the set, and until #835 nothing rewrote the
            // file: the deactivated plugin's sitemap stayed advertised, serving
            // HTML to anything that followed it.
            add_action('activated_plugin', [self::class, 'flag_robots_txt_resync']);
            add_action('deactivated_plugin', [self::class, 'flag_robots_txt_resync']);
            add_action('init', [self::class, 'maybe_resync_robots_txt'], 99);

            // The sitemap index is a second static file listing the same
            // contributors, with its own rebuild path. #835 / #859 resynced
            // robots.txt only, so after Pro was deactivated the index kept
            // advertising news-sitemap.xml, which then served the home page
            // as HTML (#920).
            add_action('activated_plugin', [self::class, 'flag_sitemap_resync']);
            add_action('deactivated_plugin', [self::class, 'flag_sitemap_resync']);
            add_action('init', [self::class, 'maybe_resync_sitemap'], 99);

            // llms.txt is the third document carrying contributor output:
            // Pro's "Full content" and AI usage policy sections are baked
            // into the published copy, so after Pro was deactivated it kept
            // advertising a /llms-full.txt that 404s (#1325).
            add_action('activated_plugin', [LLMs_Txt_Manager::class, 'flag_resync']);
            add_action('deactivated_plugin', [LLMs_Txt_Manager::class, 'flag_resync']);
            add_action('init', [LLMs_Txt_Manager::class, 'maybe_resync'], 99);

            // ThinkRank Pro's News and Video sitemaps are switched on in Pro's
            // own option, which no ThinkRank save or sitemap rebuild hears, so
            // the physical file went on without their Sitemap: lines (#994).
            // The rebuild path is covered by
            // Sitemap_Generator::mark_regeneration_complete().
            add_action('update_option_' . self::PRO_PUBLISHER_SITEMAPS_OPTION, [self::class, 'refresh_robots_txt_file'], 20, 0);
            add_action('add_option_' . self::PRO_PUBLISHER_SITEMAPS_OPTION, [self::class, 'refresh_robots_txt_file'], 20, 0);
        }
    }

    /**
     * Note that the set of sitemap contributors may have changed.
     *
     * Deliberately unconditional about which plugin: a contributor is anything
     * hooking `thinkrank_additional_sitemaps`, which is resolved at runtime and
     * cannot be inspected for a plugin that is on its way out.
     *
     * The rewrite is not done here. `deactivated_plugin` fires inside the
     * request that deactivated it, while that plugin's filters are still
     * attached, so rendering now still sees the sitemap that is going away —
     * measured, not assumed: the first version of this fix wrote the
     * deactivated plugin's sitemap straight back into the file. The next
     * request has the real plugin set loaded, so the work waits for it.
     *
     * @since 2.14.0
     * @return void
     */
    public static function flag_robots_txt_resync(): void {
        if (!file_exists(ABSPATH . 'robots.txt')) {
            return;
        }

        update_option(self::ROBOTS_RESYNC_OPTION, 1, false);
    }

    /**
     * Rewrite the physical robots.txt once, on the request after a change.
     *
     * @since 2.14.0
     * @return void
     */
    public static function maybe_resync_robots_txt(): void {
        if (!get_option(self::ROBOTS_RESYNC_OPTION)) {
            return;
        }

        // Cleared first, so a render that fatals cannot retry on every request
        // for the rest of the site's life.
        delete_option(self::ROBOTS_RESYNC_OPTION);

        if (!file_exists(ABSPATH . 'robots.txt')) {
            return;
        }

        (new self())->sync_robots_txt_file();
    }

    /**
     * Rewrite the physical robots.txt when it no longer matches what ThinkRank
     * would write today.
     *
     * The web server hands a physical robots.txt out without running PHP, so
     * its `Sitemap:` lines are whatever they were at the last robots save. A
     * sitemap settings save, a first build of a sitemap, or Pro's News sitemap
     * being switched on changes what render_robots_txt() lists, and the file
     * kept the old list until robots settings were saved again (#994).
     *
     * Only touches a file ThinkRank wrote (its generated header on the first
     * line) while robots.txt management is on, and only when the body differs,
     * so a hand-written file is never replaced and an unchanged one is not
     * rewritten with a fresh timestamp on every sitemap rebuild.
     *
     * @since 2.19.0
     * @return bool True when the file was rewritten.
     */
    public static function refresh_robots_txt_file(): bool {
        return (new self())->refresh_stale_robots_txt_file();
    }

    /**
     * The work behind refresh_robots_txt_file(), on this instance's settings.
     *
     * @since 2.19.0
     * @return bool True when the file was rewritten.
     */
    public function refresh_stale_robots_txt_file(): bool {
        $robots_file = ABSPATH . 'robots.txt';

        if (!file_exists($robots_file) || !is_readable($robots_file)) {
            return false;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local web-root file; WP_Filesystem would need credentials on some hosts.
        $current = (string) file_get_contents($robots_file);
        if (strpos($current, THINKRANK_ROBOTS_HEADER) !== 0) {
            return false;
        }

        $settings = $this->get_settings('site');
        if (empty($settings['robots_txt_enabled'])) {
            return false;
        }

        $expected = $this->render_robots_txt_file();
        if ($expected === '' || $this->strip_robots_header($expected) === $this->strip_robots_header($current)) {
            return false;
        }

        return $this->sync_robots_txt_file();
    }

    /**
     * Note that the set of sitemap contributors may have changed.
     *
     * Unconditional, unlike flag_robots_txt_resync(): the sitemap files exist
     * whether or not robots.txt does. The rebuild waits for the next request
     * for the same reason as the robots.txt one, since `deactivated_plugin`
     * still runs with the outgoing plugin's `thinkrank_additional_sitemaps`
     * callback attached.
     *
     * @since 2.14.1
     * @return void
     */
    public static function flag_sitemap_resync(): void {
        update_option(self::SITEMAP_RESYNC_OPTION, 1, false);
    }

    /**
     * Queue a sitemap rebuild once, on the request after a contributor change.
     *
     * Goes through schedule_regeneration(), the debounced and lock-protected
     * path a sitemap settings save uses, so a burst of plugin changes (a bulk
     * deactivate, say) still produces one rebuild. That path also drops the
     * cached dynamic documents, so sites serving the sitemap from PHP drop the
     * entry as well.
     *
     * @since 2.14.1
     * @return void
     */
    public static function maybe_resync_sitemap(): void {
        if (!get_option(self::SITEMAP_RESYNC_OPTION)) {
            return;
        }

        // Cleared first, so a rebuild that fatals cannot be retried on every
        // request for the rest of the site's life.
        delete_option(self::SITEMAP_RESYNC_OPTION);

        $generator = new Sitemap_Generator(false);
        $settings  = $generator->get_settings('site');

        // A disabled sitemap has no files to correct. Enabling it later builds
        // from the contributors present at that time.
        if (empty($settings['enabled'])) {
            return;
        }

        $generator->schedule_regeneration();
    }

    /**
     * Save settings, then refresh what a new canonical scheme invalidates.
     *
     * The static sitemap files are written with the scheme in force when they
     * were built, and nothing else rebuilds them until a post or term changes.
     * So a change of scheme left every `<loc>` on the old one while canonical
     * and og:url had already moved (#736). Every writer (the settings route,
     * the robots route, the MCP abilities, an import) lands here.
     *
     * @since 2.7.0
     *
     * @param string   $context_type Context type.
     * @param int|null $context_id   Context ID.
     * @param array    $settings     Settings to save.
     * @return bool
     */
    public function save_settings(string $context_type, ?int $context_id, array $settings): bool {
        if (!self::touches_canonical_scheme($context_type, $context_id, $settings)) {
            return parent::save_settings($context_type, $context_id, $settings);
        }

        $before = Url_Scheme::preference();
        $saved  = parent::save_settings($context_type, $context_id, $settings);

        if ($saved) {
            $this->on_canonical_scheme_saved($before);
        }

        return $saved;
    }

    /**
     * Whether a save can change the site-wide canonical scheme.
     *
     * @since 2.7.0
     *
     * @param string   $context_type Context type.
     * @param int|null $context_id   Context ID.
     * @param array    $settings     Settings being saved.
     * @return bool
     */
    public static function touches_canonical_scheme(string $context_type, ?int $context_id, array $settings): bool {
        return 'site' === sanitize_key($context_type)
            && empty($context_id)
            && array_key_exists('canonical_scheme', $settings);
    }

    /**
     * Rebuild the static sitemaps when the effective scheme changed.
     *
     * Compares the effective preference, filter included, so a site whose
     * scheme is pinned by `thinkrank_canonical_scheme` does not rebuild on a
     * stored value that changes nothing it publishes.
     *
     * @since 2.7.0
     *
     * @param string $before Effective scheme before the save.
     * @return void
     */
    protected function on_canonical_scheme_saved(string $before): void {
        // The preference is cached for the request; the save just changed it.
        Url_Scheme::reset();

        if (Url_Scheme::preference() === $before) {
            return;
        }

        $this->schedule_sitemap_rebuild();
    }

    /**
     * Queue a settings-driven sitemap rebuild.
     *
     * Debounced and run after the response, like any other settings change
     * that alters what the sitemap publishes.
     *
     * @since 2.7.0
     * @return void
     */
    protected function schedule_sitemap_rebuild(): void {
        (new Sitemap_Generator(false))->schedule_regeneration();
    }

    /**
     * Build the icon derivatives for a newly chosen favicon.
     *
     * Runs on save, which is the only moment the choice changes and the only
     * place image work belongs — resolving a size on the front end must stay a
     * lookup. Failure is silent by design: a missing derivative degrades to the
     * next best file, so a site whose host cannot resize still renders an icon.
     *
     * @since 2.3.1
     *
     * @param string $manager_type Settings category that was saved.
     * @param array  $settings     The settings that were written.
     * @return void
     */
    public function generate_icon_sizes_on_save(string $manager_type, array $settings): void {
        if ('site_identity' !== $manager_type) {
            return;
        }

        // The choice, or the derivatives behind it, may have just changed.
        delete_transient(self::ICON_URL_TRANSIENT);

        foreach (['favicon_url', 'apple_touch_icon_url'] as $key) {
            if (empty($settings[$key]) || !is_string($settings[$key])) {
                continue;
            }

            $attachment_id = self::icon_attachment_id($settings[$key]);

            if ($attachment_id) {
                self::ensure_icon_sizes($attachment_id);
            }
        }

        // Dropped again after the resizes finish. Resizing is not instant, and a
        // front-end request arriving mid-generation would otherwise repopulate
        // the transient with the pre-derivative URLs and pin them for the full
        // TTL — leaving the sizes= declarations untrue until the next save.
        delete_transient(self::ICON_URL_TRANSIENT);
    }

    /**
     * Build the derivatives for a site that configured its icons before this
     * existed.
     *
     * generate_icon_sizes_on_save() only fires on a settings write, so every
     * site with an icon already chosen would keep serving whatever
     * wp_get_attachment_image_url() could find — in practice the 150x150
     * thumbnail behind a sizes="32x32" declaration — until someone happened to
     * re-save Site Identity. That is the bug this is meant to fix, so the
     * derivatives are built once on upgrade instead of waiting for a save.
     *
     * Guarded by its own option rather than the plugin version so it runs once
     * and stays cheap: the check is a single autoloaded read on requests after
     * the first.
     *
     * @since 2.3.1
     *
     * @return void
     */
    public static function maybe_backfill_icon_sizes(): void {
        if (get_option(self::ICON_BACKFILL_OPTION)) {
            return;
        }

        // Written before the work, not after: a host that cannot resize must
        // not retry on every admin request forever.
        update_option(self::ICON_BACKFILL_OPTION, time(), true);

        $settings = (new self())->get_settings('site');

        if (!is_array($settings)) {
            return;
        }

        foreach (['favicon_url', 'apple_touch_icon_url'] as $key) {
            if (empty($settings[$key]) || !is_string($settings[$key])) {
                continue;
            }

            $attachment_id = self::icon_attachment_id($settings[$key]);

            if ($attachment_id) {
                self::ensure_icon_sizes($attachment_id);
            }
        }

        delete_transient(self::ICON_URL_TRANSIENT);
    }

    /**
     * Attachment ID behind a configured icon URL, or 0 when it is not ours.
     *
     * attachment_url_to_postid() matches _wp_attached_file, which holds the
     * ORIGINAL upload path, so the URL of a generated derivative
     * (`logo-512x512.png`) returns 0 — and that is exactly what the media
     * picker hands back when the user chooses a size. Attachment_Lookup falls
     * back to the original behind it; the fallback started here and moved
     * there when every other image lookup turned out to need it (#847).
     *
     * Shared with SEO_Manager's site-icon filter so both sides of the feature
     * agree on which attachment a configured URL means.
     *
     * @since 2.3.1
     *
     * @param string $url Configured icon URL.
     * @return int Attachment ID, or 0.
     */
    public static function icon_attachment_id(string $url): int {
        return Attachment_Lookup::id_from_url($url);
    }

    /**
     * Which ICON_SIZES derivatives this attachment still needs.
     *
     * Split out from the generation so the decision can be asserted on its
     * own: whether a size is skipped because it already exists or because it
     * would upscale is invisible once both answers are "nothing was built".
     *
     * A source is measured by its SHORTER edge — a 400x40 banner cannot yield
     * a true 192x192 — and anything reporting no dimensions at all (SVGs) is
     * left alone.
     *
     * @since 2.3.1
     *
     * @param array $meta Attachment metadata.
     * @return array<string, array{width: int, height: int, crop: bool}> Sizes to build.
     */
    public static function missing_icon_sizes(array $meta): array {
        $source = min((int) ($meta['width'] ?? 0), (int) ($meta['height'] ?? 0));

        if ($source < 1) {
            return [];
        }

        $wanted = [];
        foreach (self::ICON_SIZES as $size) {
            // Never upscale: a stretched source behind an accurate sizes=""
            // label is worse than the honest near miss it would replace.
            if (isset($meta['sizes']["site_icon-{$size}"]) || $size > $source) {
                continue;
            }

            $wanted["site_icon-{$size}"] = ['width' => $size, 'height' => $size, 'crop' => true];
        }

        return $wanted;
    }

    /**
     * Generate whatever ICON_SIZES derivatives this attachment is missing.
     *
     * Only the missing ones, and never one larger than the source: upscaling a
     * small favicon would put a blurrier file behind an accurate sizes="" label
     * than the honest near-miss it replaced.
     *
     * @since 2.3.1
     *
     * @param int $attachment_id Attachment to build derivatives for.
     * @return string[] Size names generated, empty when there was nothing to do.
     */
    public static function ensure_icon_sizes(int $attachment_id): array {
        $meta = wp_get_attachment_metadata($attachment_id);

        if (!is_array($meta)) {
            return [];
        }

        $wanted = self::missing_icon_sizes($meta);

        if (empty($wanted)) {
            return [];
        }

        $file = get_attached_file($attachment_id);

        if (!$file || !file_exists($file)) {
            return [];
        }

        $editor = wp_get_image_editor($file);

        if (is_wp_error($editor)) {
            return [];
        }

        $generated = $editor->multi_resize($wanted);

        if (empty($generated)) {
            return [];
        }

        $meta['sizes'] = array_merge($meta['sizes'] ?? [], $generated);
        wp_update_attachment_metadata($attachment_id, $meta);

        return array_keys($generated);
    }

    /**
     * Initialize WordPress filesystem
     *
     * @since 1.0.0
     * @return bool True if filesystem is initialized, false otherwise
     */
    private function init_filesystem(): bool {
        if ($this->filesystem !== null) {
            return true;
        }

        global $wp_filesystem;

        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $credentials = request_filesystem_credentials('', '', false, false, null);
        if (!WP_Filesystem($credentials)) {
            return false;
        }

        $this->filesystem = $wp_filesystem;
        return true;
    }

    /**
     * Check if directory is writable using WP_Filesystem
     *
     * @since 1.0.0
     * @param string $path Directory path to check
     * @return bool True if writable, false otherwise
     */
    private function is_directory_writable(string $path): bool {
        if (!$this->init_filesystem()) {
            return false;
        }

        return $this->filesystem->is_writable($path);
    }

    /**
     * Check if file is writable using WP_Filesystem
     *
     * @since 1.0.0
     * @param string $file File path to check
     * @return bool True if writable, false otherwise
     */
    private function is_file_writable(string $file): bool {
        if (!$this->init_filesystem()) {
            return false;
        }

        return $this->filesystem->is_writable($file);
    }
    public function generate_title(string $template_name = 'default', array $data = [], string $context = 'site'): string {
        // Get template
        $template = self::TITLE_TEMPLATES[$template_name] ?? self::TITLE_TEMPLATES['default'];

        // Get site settings
        $settings = $this->get_settings('site');
        $separator = $this->get_title_separator($settings['title_separator'] ?? 'pipe');

        // Prepare placeholder data
        $placeholders = $this->prepare_title_placeholders($data, $context, $settings);

        // Replace placeholders
        $title = $this->replace_title_placeholders($template, $placeholders, $separator);

        // Clean and optimize title
        $title = $this->optimize_title($title, $context);

        return $title;
    }

    /**
     * Generate breadcrumb navigation with schema markup
     *
     * @since 1.0.0
     *
     * @param string $type    Breadcrumb type
     * @param array  $options Breadcrumb options
     * @return array Breadcrumb data with schema markup
     */
    public function generate_breadcrumbs(string $type = 'hierarchical', array $options = []): array {
        $breadcrumbs = [
            'items' => [],
            'schema' => [],
            'html' => '',
            'type' => $type,
            'count' => 0
        ];

        // Get breadcrumb settings
        $settings = $this->get_settings('site');
        $breadcrumb_settings = $settings['breadcrumbs'] ?? [];

        // Generate breadcrumb items based on type
        switch ($type) {
            case 'hierarchical':
                $breadcrumbs['items'] = $this->generate_hierarchical_breadcrumbs($options);
                break;
            case 'taxonomy':
                $breadcrumbs['items'] = $this->generate_taxonomy_breadcrumbs($options);
                break;
            case 'path':
                $breadcrumbs['items'] = $this->generate_path_breadcrumbs($options);
                break;
            case 'custom':
                $breadcrumbs['items'] = $this->generate_custom_breadcrumbs($options);
                break;
        }

        // Generate schema markup
        $breadcrumbs['schema'] = $this->generate_breadcrumb_schema($breadcrumbs['items']);

        // Generate HTML output
        $breadcrumbs['html'] = $this->generate_breadcrumb_html($breadcrumbs['items'], $breadcrumb_settings);

        // Set count
        $breadcrumbs['count'] = count($breadcrumbs['items']);

        return $breadcrumbs;
    }

    /**
     * Generate and manage robots.txt content
     *
     * @since 1.0.0
     *
     * @param array $custom_rules Optional custom rules to add
     * @return array Robots.txt data and validation
     */
    public function generate_robots_txt(array $custom_rules = []): array {
        $robots_data = [
            'content' => '',
            'rules' => [],
            'validation' => [],
            'file_exists' => false,
            'writable' => false
        ];

        // Check if robots.txt file exists and is writable
        $robots_file = ABSPATH . 'robots.txt';
        $robots_data['file_exists'] = file_exists($robots_file);
        $robots_data['writable'] = $this->is_directory_writable(dirname($robots_file));

        // Get site settings
        $settings = $this->get_settings('site');

        // Generate default rules (pass full settings so sitemap_url is available)
        $default_rules = $this->generate_default_robots_rules($settings);

        // Merge with custom rules
        $all_rules = array_merge($default_rules, $custom_rules);

        // Validate rules
        $robots_data['validation'] = $this->validate_robots_rules($all_rules);

        // Generate robots.txt content
        $robots_data['content'] = $this->build_robots_txt_content($all_rules);
        $robots_data['rules'] = $all_rules;

        return $robots_data;
    }

    /**
     * Resolve the robots.txt that should actually be served.
     *
     * The Robots.txt textarea (`robots_txt_content`) is the source of truth the
     * admin sees and edits; per the UI, an empty value means "auto-generate".
     * Both the virtual `robots_txt` filter and the physical file are rendered
     * through here so what is served always matches what the textarea shows —
     * previously the served output was regenerated from rules and silently
     * ignored any manual edit.
     *
     * @since 1.20.0
     * @return string Robots.txt body, always newline-terminated.
     */
    public function render_robots_txt(): string {
        $settings = $this->get_settings('site');

        // A site-wide crawl block — "Allow Search Engines" off, or WordPress's
        // "Discourage search engines" (Settings → Reading, blog_public=0) — must
        // win over any custom robots.txt content. Otherwise a stored override
        // that permits crawling would silently defeat the block on every serving
        // and persistence path. When blocked, force the generated output, which
        // resolves to `User-agent: * / Disallow: /` via generate_default_robots_rules().
        $allow_search  = $settings['allow_search_engines'] ?? true;
        $fully_blocked = empty($allow_search) || !get_option('blog_public');

        $custom = trim((string) ($settings['robots_txt_content'] ?? ''));
        // A user edit may still carry the old header if it was stored before the
        // header/body split — strip it so we don't emit two headers.
        $body = ($custom !== '' && !$fully_blocked)
            ? $this->strip_robots_header($custom)
            : trim($this->generate_robots_txt()['content']);

        // The per-agent AI directives are machine-owned, so they are composed
        // here rather than stored: the textarea holds the user's body, with
        // the fenced block stripped out of every read and re-applied on every
        // render. A site-wide block already disallows everyone, so adding the
        // per-agent group there would be noise restating the same refusal.
        // Composed here rather than read from storage, for the same reason as
        // the AI block below: the set of sitemaps an install publishes is a
        // runtime fact. `robots_txt_content` is a snapshot of it taken at the
        // last save, and nothing invalidated that snapshot, so deactivating a
        // sitemap provider left its URL advertised and serving HTML (#835).
        // Composing it on every render means the advertisement agrees with what
        // the install publishes, in both directions, with no cache to expire.
        if (!$fully_blocked) {
            $body = $this->apply_sitemap_block($body);
        }

        if (!$fully_blocked) {
            $body = $this->apply_ai_crawler_block($body, $settings);
        }

        if ($body === '') {
            return '';
        }

        return $this->robots_txt_header() . $body . "\n";
    }

    /**
     * Replace the generated Sitemap block with the one this install publishes.
     *
     * @since 2.14.0
     * @param string $body Robots.txt body, without the header.
     * @return string
     */
    private function apply_sitemap_block(string $body): string {
        $urls     = $this->get_sitemap_urls_for_robots();
        $recorded = $this->recorded_sitemap_paths();
        $removed  = [];
        $stripped = $this->strip_generated_sitemap_block($body, $urls, $recorded, $removed);

        $this->record_sitemap_paths($urls, $recorded, $removed);

        // A URL the owner kept in the trailing run is not written twice.
        $kept = array_map('strtolower', $this->trailing_sitemap_urls($stripped));
        $urls = array_values(array_filter(
            $urls,
            static fn($url): bool => !in_array(strtolower((string) $url), $kept, true)
        ));

        if (empty($urls)) {
            return $stripped;
        }

        $block = '';
        foreach ($urls as $url) {
            $block .= 'Sitemap: ' . $url . "\n";
        }

        if ('' === trim($stripped)) {
            return trim($block);
        }

        // The grammar build_robots_txt_content() writes: one blank line before
        // the block, none inside it. A blank line terminates a record in the
        // robots.txt grammar, so a line between every directive is invalid.
        // When the owner's own Sitemap lines end the body, ours continue that
        // run rather than start a second one.
        $separator = [] !== $kept ? "\n" : "\n\n";

        return rtrim($stripped) . $separator . trim($block);
    }

    /**
     * Remove the plugin-written Sitemap lines from a stored body.
     *
     * Only the trailing run of `Sitemap:` lines is looked at, which is the
     * exact shape `build_robots_txt_content()` writes: a blank line, then
     * nothing but `Sitemap:` lines to the end of the body. A `Sitemap:` line
     * anywhere else was typed by the site owner and is left exactly where they
     * put it, which is why this cannot simply strip every matching line.
     *
     * Inside that run, only lines ThinkRank could have written are removed
     * ({@see is_generated_sitemap_url()}). Every trailing Sitemap line used to
     * go, so one the owner typed at the end of the body for another host or
     * another sitemap provider was dropped from the served robots.txt and the
     * physical file (#1324). Those now stay, in their order, at the end of the
     * body.
     *
     * @since 2.14.0
     * @since 2.18.0 Keeps owner-written lines in the trailing run.
     * @param string        $body       Robots.txt body.
     * @param string[]      $advertised URLs this install advertises now.
     * @param string[]|null $recorded   Paths ThinkRank has written here, null
     *                                  when it has never recorded any.
     * @param string[]      $removed    Receives the paths of the lines removed.
     * @return string
     */
    private function strip_generated_sitemap_block(string $body, array $advertised = [], ?array $recorded = null, array &$removed = []): string {
        $lines = preg_split('/\R/', $body);

        if (!is_array($lines)) {
            return $body;
        }

        $cut   = count($lines);
        $kept  = [];
        $known = null;

        // Walk back over the trailing block: sitemap lines, and the blank lines
        // that separate or pad it. Anything else ends the block.
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);

            if ('' === $line) {
                $cut = $i;
                continue;
            }

            if (0 === stripos($line, 'sitemap:')) {
                $cut = $i;

                $known = $known ?? $this->generated_sitemap_paths($advertised, $recorded);
                $url   = trim(substr($line, strlen('sitemap:')));

                if ($this->is_generated_sitemap_url($url, $known)) {
                    $removed[] = self::path_below_home((string) wp_parse_url($url, PHP_URL_PATH));
                } else {
                    array_unshift($kept, $line);
                }
                continue;
            }

            break;
        }

        if ($cut >= count($lines)) {
            return $body;
        }

        $head = rtrim(implode("\n", array_slice($lines, 0, $cut)));

        if ([] === $kept) {
            // Nothing but sitemap lines in the whole body means there is no
            // owner content to keep.
            return $head;
        }

        return ('' === $head ? '' : $head . "\n\n") . implode("\n", $kept);
    }

    /**
     * The URLs of the `Sitemap:` lines that end a body.
     *
     * @param string $body Robots.txt body.
     * @return string[]
     */
    private function trailing_sitemap_urls(string $body): array {
        $lines = preg_split('/\R/', rtrim($body));
        $urls  = [];

        for ($i = count((array) $lines) - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);

            if (0 !== stripos($line, 'sitemap:')) {
                break;
            }

            array_unshift($urls, trim(substr($line, strlen('sitemap:'))));
        }

        return $urls;
    }

    /**
     * Whether a Sitemap URL is one ThinkRank writes, rather than the owner's.
     *
     * Ours means this site's host and a path from
     * {@see generated_sitemap_paths()}. Anything on another host, or at a path
     * none of those name, was typed by a person.
     *
     * @since 2.18.0
     * @param string   $url   URL from a `Sitemap:` line.
     * @param string[] $known Paths ThinkRank writes, below the install's home.
     * @return bool
     */
    private function is_generated_sitemap_url(string $url, array $known): bool {
        $parts = wp_parse_url($url);
        $home  = wp_parse_url(home_url('/'));

        if (!is_array($parts) || empty($parts['host']) || !is_array($home) || empty($home['host'])) {
            return false;
        }

        if (strtolower((string) $parts['host']) !== strtolower((string) $home['host'])) {
            return false;
        }

        // On a subdirectory install a URL outside the directory belongs to
        // another site on this host: `/sitemap_index.xml` is the root site's
        // index, not this install's `/blog/sitemap_index.xml` (#1949).
        $path      = strtolower((string) ($parts['path'] ?? '/'));
        $directory = strtolower(self::home_directory());
        if ('' !== $directory && $path !== $directory && 0 !== strpos($path, $directory . '/')) {
            return false;
        }

        return in_array(self::path_below_home($path), $known, true);
    }

    /**
     * Every path ThinkRank writes a Sitemap line for.
     *
     * A URL this install advertises now, a configured child or index, a
     * contributed sitemap, and every path ThinkRank has advertised here
     * before ({@see ROBOTS_SITEMAP_PATHS_OPTION}). The record is what lets a
     * stale line be recognised after its provider is gone (#835) without
     * claiming a conventional name ThinkRank never wrote on this site. Before
     * anything is recorded, the names older versions advertised stand in for
     * it ({@see LEGACY_SITEMAP_PATHS}).
     *
     * @since 2.18.0
     * @param string[]      $advertised URLs this install advertises now.
     * @param string[]|null $recorded   Paths ThinkRank has written here, null
     *                                  when it has never recorded any.
     * @return string[] Lower-case paths below the install's home.
     */
    private function generated_sitemap_paths(array $advertised, ?array $recorded = null): array {
        $paths = $recorded ?? self::LEGACY_SITEMAP_PATHS;

        foreach ($advertised as $url) {
            $paths[] = self::path_below_home((string) wp_parse_url((string) $url, PHP_URL_PATH));
        }

        try {
            if (class_exists('ThinkRank\\SEO\\Sitemap_Generator')) {
                foreach (\ThinkRank\SEO\Sitemap_Generator::additional_sitemaps() as $contributed) {
                    $paths[] = (string) $contributed;
                }

                $settings = (new \ThinkRank\SEO\Sitemap_Generator(false))->get_settings('site');
                foreach ((is_array($settings['sitemap_urls'] ?? null) ? $settings['sitemap_urls'] : []) as $child) {
                    if (is_array($child) && !empty($child['url'])) {
                        $paths[] = (string) $child['url'];
                    }
                }
            }
        } catch (\Exception $e) {
            // Unreadable sitemap settings: the fixed names and the advertised
            // set still decide, which errs toward keeping an owner's line.
        }

        return array_values(array_unique(array_map(
            static fn(string $path): string => '/' . ltrim(strtolower($path), '/'),
            $paths
        )));
    }

    /**
     * The sitemap paths ThinkRank has advertised in robots.txt on this site.
     *
     * @since 2.19.0
     * @return string[]|null Lower-case paths below the install's home, or null
     *                       when nothing has been recorded yet.
     */
    private function recorded_sitemap_paths(): ?array {
        $recorded = get_option(self::ROBOTS_SITEMAP_PATHS_OPTION, null);

        if (!is_array($recorded)) {
            return null;
        }

        return array_values(array_filter(array_map('strval', $recorded), static fn(string $path): bool => '' !== $path));
    }

    /**
     * Add what this render advertises, and the generated lines it removed, to
     * the record of paths ThinkRank has written.
     *
     * Written only when the set grows, so an ordinary robots.txt request
     * reads the option and writes nothing.
     *
     * @since 2.19.0
     * @param string[]      $advertised URLs advertised by this render.
     * @param string[]|null $recorded   The record as read, null when absent.
     * @param string[]      $removed    Paths of the generated lines removed.
     * @return void
     */
    private function record_sitemap_paths(array $advertised, ?array $recorded, array $removed): void {
        $paths = $recorded ?? [];

        foreach ($advertised as $url) {
            $paths[] = self::path_below_home((string) wp_parse_url((string) $url, PHP_URL_PATH));
        }

        $paths = array_values(array_unique(array_merge($paths, $removed)));
        sort($paths);

        $before = $recorded ?? [];
        sort($before);

        if (null !== $recorded && $paths === $before) {
            return;
        }

        update_option(self::ROBOTS_SITEMAP_PATHS_OPTION, $paths, false);
    }

    /**
     * A URL path relative to the install's home, lower-cased, so a
     * subdirectory install compares `/blog/sitemap.xml` as `/sitemap.xml`.
     *
     * @param string $path URL path.
     * @return string
     */
    private static function path_below_home(string $path): string {
        $path      = '/' . ltrim(strtolower($path), '/');
        $home_path = rtrim(strtolower((string) wp_parse_url(home_url('/'), PHP_URL_PATH)), '/');

        if ('' !== $home_path && 0 === strpos($path, $home_path . '/')) {
            $path = substr($path, strlen($home_path));
        }

        return $path;
    }

    /**
     * Resolve the robots.txt actually served to crawlers, with its origin.
     *
     * Lets an API/MCP consumer see the effective output without crawling the
     * URL. Mirrors serving precedence: a physical robots.txt in the web root is
     * served verbatim by the web server; otherwise the rendered content (custom
     * override or generated defaults) is served through the `robots_txt` filter.
     *
     * @since 1.20.0
     * @return array{content: string, is_default: bool, source: string} Effective
     *         robots.txt, whether it is ThinkRank's generated default (vs. a
     *         custom override), and where it originates from.
     */
    public function get_effective_robots_txt(): array {
        // A real file in the web root wins — the web server serves it directly.
        $robots_file = ABSPATH . 'robots.txt';
        if (file_exists($robots_file) && is_readable($robots_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a public web-root file; WP_Filesystem is not available on front-end requests.
            return [
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local file the plugin just located; WP_Filesystem would need credentials on some hosts.
                'content' => (string) file_get_contents($robots_file),
                'is_default' => false,
                'source' => 'file',
            ];
        }

        $settings = $this->get_settings('site');

        // Match SEO_Manager::filter_robots_txt(): either disabled switch leaves
        // virtual robots.txt to WordPress. A physical file still wins above.
        if (empty($settings['enabled'] ?? true) || empty($settings['robots_txt_enabled'])) {
            return [
                'content' => '',
                'is_default' => true,
                'source' => 'wordpress',
            ];
        }

        // A non-empty stored override replaces the generated defaults.
        $custom = trim((string) ($settings['robots_txt_content'] ?? ''));

        return [
            'content' => $this->render_robots_txt(),
            'is_default' => $custom === '',
            'source' => $custom === '' ? 'generated' : 'custom',
        ];
    }

    /**
     * Describe how /robots.txt is actually delivered, and whether that still
     * matches the saved settings.
     *
     * The admin screen edits settings, but a physical robots.txt in the web root
     * is served directly by the web server and bypasses the `robots_txt` filter
     * entirely. When those two drift, the editor is showing content no crawler
     * ever sees — the conflict this exists to surface.
     *
     * @since 1.31.0
     *
     * On a subdirectory install none of that reaches a crawler. Crawlers only
     * read robots.txt at the top of the origin (RFC 9309, section 2.3), and
     * WordPress registers no robots.txt rewrite below it, so the editor's
     * rules are reported as not served, with the URL crawlers do read (#1949).
     *
     * @return array{content: string, source: string, is_default: bool, in_sync: bool, out_of_sync_reason: string, url: string, subdirectory: bool, crawler_url: string}
     *         The served content and its origin, whether it still reflects the
     *         body the editor is showing, why it does not when it does not
     *         ('file_drift', 'crawl_blocked' or 'subdirectory'), the URL this
     *         install would serve it from, whether the install sits below the
     *         origin, and the robots.txt URL crawlers actually request.
     */
    public function get_robots_txt_delivery(): array {
        $effective = $this->get_effective_robots_txt();
        $settings  = $this->get_settings('site');

        // Compare bodies, not raw strings: the auto-generated header carries a
        // regeneration timestamp that always differs and means nothing here.
        // The AI crawler block is composed at render time on both sides, so it
        // is identical by construction and comparing it would only ever report
        // a false drift the admin cannot act on.
        $served = $this->strip_ai_crawler_block($this->strip_robots_header($effective['content']));

        // Measure against the body the editor is displaying — get_served_robots_body()
        // — not against render_robots_txt(). Two things made the old comparison
        // report "in sync" while the screen showed rules no crawler receives:
        // a physical file was compared to a freshly rendered body rather than
        // to the stored override the textarea shows, and a site-wide crawl
        // block makes render_robots_txt() return the generated "Disallow: /"
        // on both sides of the comparison, so it always matched.
        $expected = $this->get_served_robots_body();

        // Management off: WordPress serves its own default and the editor is not
        // claiming anything is live, so there is nothing to be out of sync with.
        $managed = !empty($settings['robots_txt_enabled']);
        $blocked = empty($settings['allow_search_engines'] ?? true) || !get_option('blog_public');
        $in_sync = !$managed || $served === $expected
            || (!$blocked && 'file' === $effective['source'] && $this->served_is_current_write($served));

        // A crawl block is a deliberate override, not a stale file, and the
        // admin needs to be told which of the two they are looking at.
        $reason = '';
        if (!$in_sync) {
            $reason = $blocked ? 'crawl_blocked' : 'file_drift';
        }

        // Below the origin, nothing this install serves is the crawler's
        // robots.txt, whatever the bodies say. That outranks both reasons
        // above: rewriting a file or lifting a crawl block would not change
        // what a crawler receives.
        $subdirectory = '' !== self::home_directory();
        if ($managed && $subdirectory) {
            $in_sync = false;
            $reason  = 'subdirectory';
        }

        return [
            'content' => $effective['content'],
            'source' => $effective['source'],
            'is_default' => $effective['is_default'],
            'in_sync' => $in_sync,
            'out_of_sync_reason' => $reason,
            'url' => home_url('/robots.txt'),
            'subdirectory' => $subdirectory,
            'crawler_url' => self::origin_robots_url(),
        ];
    }

    /**
     * The install's directory below the origin, without a trailing slash.
     *
     * @since 2.28.1
     * @return string '' for an install at the top of its origin, else e.g. '/blog'.
     */
    private static function home_directory(): string {
        return rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    }

    /**
     * The robots.txt crawlers request for this install's origin.
     *
     * @since 2.28.1
     * @return string
     */
    private static function origin_robots_url(): string {
        $home = wp_parse_url(home_url('/'));

        if (!is_array($home) || empty($home['host'])) {
            return home_url('/robots.txt');
        }

        return ($home['scheme'] ?? 'https') . '://' . $home['host']
            . (isset($home['port']) ? ':' . $home['port'] : '')
            . '/robots.txt';
    }

    /**
     * Whether a physical robots.txt is the one a sync would write now.
     *
     * sync_robots_txt_file() writes render_robots_txt_file(): the saved body,
     * the Sitemap lines composed at render time, and whatever other plugins
     * add on the `robots_txt` filter. The editor's body carries neither of
     * the last two, so a file ThinkRank had just written read as drifted on
     * any site with such a plugin (WooCommerce adds five `Disallow` lines),
     * and rewriting it could never clear the warning (#1766).
     *
     * Not asked under a site-wide crawl block. The write is then the generated
     * `Disallow: /` while the editor shows the saved rules, and that case
     * keeps reporting out of sync with its own reason.
     *
     * @since 2.25.1
     *
     * @param string $served Body of the physical file, header and AI block stripped.
     * @return bool
     */
    private function served_is_current_write(string $served): bool {
        $written = $this->strip_ai_crawler_block($this->strip_robots_header($this->render_robots_txt_file()));

        return $served === $written;
    }

    /**
     * Whether a settings payload changes the robots.txt ThinkRank serves.
     *
     * @since 2.17.0
     *
     * @param array<string, mixed> $settings Keys being saved.
     * @return bool True when any key in ROBOTS_OUTPUT_KEYS is present.
     */
    public static function changes_robots_output(array $settings): bool {
        foreach (self::ROBOTS_OUTPUT_KEYS as $key) {
            if (array_key_exists($key, $settings)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether ThinkRank wrote the physical robots.txt.
     *
     * Every write goes through render_robots_txt(), which opens the file with
     * ThinkRank's header, so the header is the mark of a file ThinkRank owns.
     * A file without it was written by someone else and is never overwritten
     * by a settings change: the search visibility fix and the blog_public
     * re-sync both ask this first (#967, #1023 review). The Site SEO Analyzer
     * asks it too, before blaming the Allow Search Engines switch for what the
     * file says. It reads only the file, so the answer is the same before and
     * after a setting changes.
     *
     * @since 2.17.0
     * @return bool False when there is no readable file.
     */
    public function robots_file_written_by_thinkrank(): bool {
        $robots_file = ABSPATH . 'robots.txt';
        if (!file_exists($robots_file) || !is_readable($robots_file)) {
            return false;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local file the plugin just located; WP_Filesystem would need credentials on some hosts.
        $raw = (string) file_get_contents($robots_file);

        return 1 === preg_match('/^# Robots\.txt generated by ThinkRank SEO\r?\n/', $raw);
    }

    /**
     * Keep the physical robots.txt file in step with the saved settings.
     *
     * When management is enabled the physical file is the source of truth the
     * web server serves, so this makes sure it exists and matches the effective
     * content — creating it if missing. When management is disabled it removes
     * a file ThinkRank wrote so WordPress serves its default again, and leaves
     * any other robots.txt (the site's own, or another plugin's) alone. Callers invoke
     * this after saving robots settings so a plain Save both creates and
     * refreshes the file without a separate "Generate" step.
     *
     * @since 1.20.0
     * @return bool True if the file was written or removed as intended.
     */
    public function sync_robots_txt_file(): bool {
        $settings = $this->get_settings('site');

        // Management turned off: drop a stale ThinkRank file so WordPress
        // serves its default again. Only a file carrying our generated header
        // is ours to remove. A robots.txt the owner or another plugin put there
        // is what crawlers read while ThinkRank is not managing it, and this
        // runs on every crawler-rule and Site Identity save (#1122).
        if (empty($settings['robots_txt_enabled'])) {
            thinkrank_webroot_delete_robots_txt();
            return true;
        }

        $content = $this->render_robots_txt_file();
        if ($content === '') {
            return false;
        }

        // write_robots_txt() creates the file when absent and overwrites it
        // otherwise, so this covers both first-time creation and re-sync.
        $result = $this->write_robots_txt($content);
        return !empty($result['success']);
    }

    /**
     * The robots.txt body sync_robots_txt_file() writes for the current settings.
     *
     * Public so the Site SEO Analyzer can ask whether a rewrite would lift a
     * block before calling a blocking file ThinkRank wrote out of date: a
     * custom body that disallows the whole site is written to the file on
     * every save, and rewriting it changes nothing (#1247).
     *
     * @since 2.17.0
     * @return string Empty when there is nothing to write.
     */
    public function render_robots_txt_file(): string {
        $content = $this->render_robots_txt();
        if ($content === '') {
            return '';
        }

        // Run the effective content through the standard robots_txt filter so
        // lines added by other integrations (ThinkRank Pro's News/Video
        // Publisher Sitemaps at priority 999, and any third-party plugin) are
        // baked into the physical file. A physical robots.txt bypasses core's
        // do_robots()/robots_txt filter entirely, so without this those lines
        // are silently dropped. ThinkRank's own filter_robots_txt callback just
        // re-returns this same content (it calls render_robots_txt(), which does
        // not re-apply the filter), so there is no recursion or double-append.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML/core hook, not ours to name.
        return (string) apply_filters('robots_txt', $content, (bool) get_option('blog_public'));
    }

    /**
     * Write robots.txt content to filesystem
     *
     * @since 1.0.0
     *
     * @param string $content Robots.txt content to write
     * @return array Write operation result
     */
    public function write_robots_txt(string $content): array {
        $result = [
            'success' => false,
            'message' => '',
            'file_path' => '',
            'permissions' => []
        ];

        $robots_file = ABSPATH . 'robots.txt';

        // Security: Validate file path to prevent path traversal attacks
        $real_robots_file = realpath(dirname($robots_file)) . DIRECTORY_SEPARATOR . basename($robots_file);
        $allowed_dir = realpath(ABSPATH);

        if (!$allowed_dir || strpos(dirname($real_robots_file), $allowed_dir) !== 0) {
            $result['message'] = 'Invalid file path detected for security reasons.';
            return $result;
        }

        $result['file_path'] = $robots_file;

        // Check directory permissions
        $result['permissions'] = [
            'directory_writable' => $this->is_directory_writable(ABSPATH),
            'file_exists' => file_exists($robots_file),
            'file_writable' => file_exists($robots_file) ? $this->is_file_writable($robots_file) : null
        ];

        // Check if we can write to the directory
        if (!$result['permissions']['directory_writable']) {
            $result['message'] = 'WordPress root directory is not writable. Please check file permissions.';
            return $result;
        }

        // Check if existing file is writable (if it exists)
        if ($result['permissions']['file_exists'] && !$result['permissions']['file_writable']) {
            $result['message'] = 'Existing robots.txt file is not writable. Please check file permissions.';
            return $result;
        }

        try {
            // Write new content using WP_Filesystem
            if (!$this->init_filesystem()) {
                $result['message'] = 'Could not initialize WordPress filesystem.';
                return $result;
            }

            $write_success = $this->filesystem->put_contents($robots_file, $content, FS_CHMOD_FILE);

            if ($write_success) {
                $result['success'] = true;
                $result['message'] = 'Robots.txt file written successfully.';
                $result['bytes_written'] = strlen($content);
            } else {
                $result['message'] = 'Failed to write robots.txt file.';
            }
        } catch (\Exception $e) {
            $result['message'] = 'Error writing robots.txt file: ' . $e->getMessage();
        }

        return $result;
    }

    /**
     * Optimize site identity data with comprehensive analysis
     *
     * @since 1.0.0
     *
     * @param array $identity_data Site identity data to optimize
     * @param array $options Optimization options including section focus
     * @return array Optimized identity data with validation
     */
    public function optimize_site_identity(array $identity_data, array $options = []): array {
        $optimization = [
            'optimized_data' => [],
            'validation' => [],
            'suggestions' => [],
            'warnings' => [],
            'improvements' => [],
            'score' => 0,
            'section_scores' => []
        ];

        // Determine optimization focus
        $focus = $options['focus'] ?? 'all';

        // Section-specific optimization
        if ($focus === 'title_formats' || $focus === 'all') {
            $title_optimization = $this->optimize_title_formats($identity_data);
            $optimization['section_scores']['title_formats'] = $title_optimization['score'];
            $optimization['suggestions'] = array_merge($optimization['suggestions'], $title_optimization['suggestions']);
            $optimization['warnings'] = array_merge($optimization['warnings'], $title_optimization['warnings']);
        }

        if ($focus === 'breadcrumbs' || $focus === 'all') {
            $breadcrumb_optimization = $this->optimize_breadcrumbs($identity_data);
            $optimization['section_scores']['breadcrumbs'] = $breadcrumb_optimization['score'];
            $optimization['suggestions'] = array_merge($optimization['suggestions'], $breadcrumb_optimization['suggestions']);
            $optimization['warnings'] = array_merge($optimization['warnings'], $breadcrumb_optimization['warnings']);
        }

        if ($focus === 'robots_txt' || $focus === 'all') {
            $robots_optimization = $this->optimize_robots_txt($identity_data);
            $optimization['section_scores']['robots_txt'] = $robots_optimization['score'];
            $optimization['suggestions'] = array_merge($optimization['suggestions'], $robots_optimization['suggestions']);
            $optimization['warnings'] = array_merge($optimization['warnings'], $robots_optimization['warnings']);
        }

        if ($focus === 'site_assets' || $focus === 'all') {
            $assets_optimization = $this->optimize_site_assets($identity_data);
            $optimization['section_scores']['site_assets'] = $assets_optimization['score'];
            $optimization['suggestions'] = array_merge($optimization['suggestions'], $assets_optimization['suggestions']);
            $optimization['warnings'] = array_merge($optimization['warnings'], $assets_optimization['warnings']);
        }

        // Legacy element-by-element optimization for basic site info
        if ($focus === 'site_info' || $focus === 'all') {
            foreach ($this->identity_elements as $element => $config) {
                if (isset($identity_data[$element])) {
                    $element_optimization = $this->optimize_identity_element(
                        $element,
                        $identity_data[$element],
                        $config
                    );

                    $optimization['optimized_data'][$element] = $element_optimization['optimized_value'];
                    $optimization['validation'][$element] = $element_optimization['validation'];
                    $optimization['suggestions'] = array_merge(
                        $optimization['suggestions'],
                        $element_optimization['suggestions']
                    );
                }
            }
        }

        // Calculate overall optimization score
        if (!empty($optimization['section_scores'])) {
            $optimization['score'] = (int) round(array_sum($optimization['section_scores']) / count($optimization['section_scores']));
        } else {
            $optimization['score'] = $this->calculate_identity_score($optimization['validation']);
        }

        // Store optimization results in seo_analysis table
        $this->store_optimization_results($optimization, $focus);

        return $optimization;
    }

    /**
     * Optimize title formats with enhanced rules
     *
     * @since 1.0.0
     *
     * @param array $settings Title format settings
     * @return array Optimization results
     */
    public function optimize_title_formats(array $settings): array {
        $optimization = [
            'score' => 100,
            'suggestions' => [],
            'warnings' => [],
            'improvements' => []
        ];

        // Check separator choice (applies to every context template).
        $separator = $settings['title_separator'] ?? 'pipe';
        $separator_data = self::$title_separators[$separator] ?? null;
        if ($separator_data) {
            $seo_score = $separator_data['seo_score'] ?? 5;
            if ($seo_score < 8) {
                $optimization['suggestions'][] = "Consider using '|' or '-' separators for better SEO performance";
                $optimization['score'] -= (10 - $seo_score);
            }
        }

        // Analyze the per-context templates the Title Formats UI actually edits
        // and the front end actually renders — not the legacy `title_template`
        // enum, which this screen never sets.
        $context_labels = [
            'homepage_title' => 'Homepage',
            'post_title'     => 'Post',
            'page_title'     => 'Page',
            'category_title' => 'Category',
            'tag_title'      => 'Tag',
            'author_title'   => 'Author',
            'search_title'   => 'Search',
            'archive_title'  => 'Archive',
        ];

        $configured = 0;
        foreach ($context_labels as $key => $label) {
            $template = isset($settings[$key]) ? trim((string) $settings[$key]) : '';
            if ($template === '') {
                continue; // Unconfigured — the front end falls back for this context.
            }
            $configured++;

            // Brand recognition: the title should carry the site name.
            if (strpos($template, '%site_title%') === false && strpos($template, '%site_name%') === false) {
                $optimization['suggestions'][] = "{$label} title has no site name — add %site_title% for brand recognition";
                $optimization['score'] -= 5;
            }

            // Length check against the ~60-char guideline, measured on the
            // resolved title for THIS context (with representative sample data).
            $sample_length = strlen($this->generate_sample_title($settings, $key));
            if ($sample_length > 60) {
                $optimization['warnings'][] = "{$label} title renders about {$sample_length} characters (over the 60-character limit)";
                $optimization['score'] -= 10;
            } elseif ($sample_length > 0 && $sample_length < 20) {
                $optimization['suggestions'][] = "{$label} title renders only about {$sample_length} characters — consider adding more context";
                $optimization['score'] -= 3;
            }
        }

        // No context templates set at all — ThinkRank won't control any titles.
        if ($configured === 0) {
            $optimization['suggestions'][] = 'No title formats are configured — set templates so ThinkRank controls your page titles';
            $optimization['score'] -= 10;
        }

        $optimization['score'] = max(0, min(100, $optimization['score']));

        return $optimization;
    }

    /**
     * Optimize breadcrumb settings with UX best practices
     *
     * @since 1.0.0
     *
     * @param array $settings Breadcrumb settings
     * @return array Optimization results
     */
    public function optimize_breadcrumbs(array $settings): array {
        $optimization = [
            'score' => 100,
            'suggestions' => [],
            'warnings' => [],
            'improvements' => []
        ];

        // Check if breadcrumbs are enabled
        if (!($settings['breadcrumbs_enabled'] ?? true)) {
            $optimization['suggestions'][] = 'Enable breadcrumbs to improve user navigation and SEO (recommended by Google)';
            $optimization['score'] = 20; // Major penalty for disabled breadcrumbs
            return $optimization;
        }

        // Validate breadcrumb type
        $type = $settings['breadcrumb_type'] ?? 'hierarchical';
        $type_scores = [
            'hierarchical' => 100,
            'category_based' => 90,
            'simple' => 70,
            'custom' => 80
        ];

        $type_score = $type_scores[$type] ?? 60;
        $optimization['score'] = min($optimization['score'], $type_score);

        if ($type === 'simple') {
            $optimization['suggestions'][] = 'Consider hierarchical breadcrumbs for better site structure representation';
        }

        // Validate separator choice
        $separator = $settings['breadcrumb_separator'] ?? '›';
        $separator_ux = [
            '›' => ['score' => 100, 'note' => 'Clear directional indicator'],
            '>' => ['score' => 95, 'note' => 'Simple and effective'],
            '/' => ['score' => 85, 'note' => 'Familiar but can confuse with URLs'],
            '|' => ['score' => 75, 'note' => 'Less intuitive for navigation'],
            '»' => ['score' => 90, 'note' => 'Distinctive double arrow']
        ];

        $sep_data = $separator_ux[$separator] ?? ['score' => 50, 'note' => 'Unusual choice'];
        $optimization['score'] = min($optimization['score'], $sep_data['score']);

        if ($sep_data['score'] < 95) {
            $optimization['suggestions'][] = "Separator '{$separator}': {$sep_data['note']}";
        }

        // Validate home text
        $home_text = $settings['breadcrumb_home_text'] ?? 'Home';
        if (empty($home_text)) {
            $optimization['warnings'][] = 'Empty home text reduces accessibility for screen readers';
            $optimization['score'] -= 15;
        } elseif (mb_strlen($home_text) > 20) {
            // mb_strlen: this number is shown to the user as "chars" (#687).
            $optimization['suggestions'][] = 'Keep home text concise (current: ' . mb_strlen($home_text) . ' chars)';
            $optimization['score'] -= 5;
        }

        // Check prefix usage
        $prefix = $settings['breadcrumb_prefix'] ?? '';
        if (!empty($prefix) && mb_strlen($prefix) > 50) {
            // mb_strlen: this number is shown to the user as "chars" (#687).
            $optimization['suggestions'][] = 'Breadcrumb prefix is quite long (' . mb_strlen($prefix) . ' chars) - consider shortening';
            $optimization['score'] -= 5;
        }

        // Current page display
        if (!($settings['show_current_page'] ?? true)) {
            $optimization['suggestions'][] = 'Show current page in breadcrumbs for better user orientation';
            $optimization['score'] -= 10;
        }

        return $optimization;
    }

    /**
     * Optimize robots.txt settings with technical SEO best practices
     *
     * @since 1.0.0
     *
     * @param array $settings Robots.txt settings
     * @return array Optimization results
     */
    public function optimize_robots_txt(array $settings): array {
        $optimization = [
            'score' => 100,
            'suggestions' => [],
            'warnings' => [],
            'improvements' => []
        ];

        // Check if robots.txt management is enabled
        if (!($settings['robots_txt_enabled'] ?? true)) {
            $optimization['suggestions'][] = 'Enable robots.txt management for better SEO control and automated updates';
            $optimization['score'] = 30;
            return $optimization;
        }

        // Critical: Search engine access
        if (!($settings['allow_search_engines'] ?? true)) {
            $optimization['warnings'][] = 'CRITICAL: Search engines are blocked - your site will not be indexed by Google, Bing, etc.';
            $optimization['score'] = 10; // Severe penalty
        }

        // Sitemap URL validation (now from sitemap settings)
        $sitemap_urls = $this->get_sitemap_urls_for_robots();
        if (empty($sitemap_urls)) {
            $optimization['suggestions'][] = 'Enable sitemap generation to include sitemap URLs in robots.txt';
            $optimization['score'] -= 15;
        } else {
            // Validate first sitemap accessibility (representative check)
            $first_sitemap = $sitemap_urls[0];
            $sitemap_response = wp_remote_head($first_sitemap, ['timeout' => 10]);
            if (is_wp_error($sitemap_response) || wp_remote_retrieve_response_code($sitemap_response) !== 200) {
                $optimization['warnings'][] = 'Primary sitemap URL is not accessible - check sitemap generation';
                $optimization['score'] -= 10;
            }
        }

        // File system permissions
        $robots_file = ABSPATH . 'robots.txt';
        $robots_dir = dirname($robots_file);

        if (!$this->is_directory_writable($robots_dir)) {
            $optimization['warnings'][] = 'WordPress root directory is not writable - robots.txt cannot be managed automatically';
            $optimization['score'] -= 15;
        } elseif (file_exists($robots_file) && !$this->is_file_writable($robots_file)) {
            $optimization['warnings'][] = 'Existing robots.txt file is not writable - cannot update automatically';
            $optimization['score'] -= 10;
        }

        // Content analysis
        $custom_content = $settings['robots_txt_content'] ?? '';
        if (!empty($custom_content)) {
            // Check for dangerous patterns. Parsed the way the SEO analyzer
            // reads robots.txt, so every full-block form (`/`, `*`, `/*`,
            // `*$`, `/*$`) in any `User-agent: *` group counts, not only a
            // literal `Disallow: /` on the line after the agent (#999).
            if (!empty(SEO_Analyzer::parse_robots_disallow_all((string) $custom_content)['*'])) {
                $optimization['warnings'][] = 'Blocking all content for all crawlers - this will prevent search engine indexing';
                $optimization['score'] -= 30;
            }

            // Check for sitemap declaration in content
            if (!empty($sitemap_urls) && strpos($custom_content, 'Sitemap:') === false) {
                $optimization['suggestions'][] = 'Sitemap URLs are automatically included in generated robots.txt';
                $optimization['score'] -= 5;
            }
        }

        return $optimization;
    }

    /**
     * Optimize site assets (logo, favicon, apple touch icon)
     *
     * @since 1.0.0
     *
     * @param array $settings Site assets settings
     * @return array Optimization results
     */
    public function optimize_site_assets(array $settings): array {
        $optimization = [
            'score' => 100,
            'suggestions' => [],
            'warnings' => [],
            'improvements' => []
        ];

        // Check site logo
        $logo_url = $settings['logo_url'] ?? '';
        if (empty($logo_url)) {
            $optimization['suggestions'][] = 'Add a site logo for better branding and professional appearance';
            $optimization['score'] -= 20;
        } else {
            // Validate logo URL and dimensions
            if (!\ThinkRank\Core\Url_Validator::is_http_url($logo_url)) {
                $optimization['warnings'][] = 'Logo URL format is invalid';
                $optimization['score'] -= 15;
            }
        }

        // Check favicon
        $favicon_url = $settings['favicon_url'] ?? '';
        if (empty($favicon_url)) {
            $optimization['suggestions'][] = 'Add a favicon for better browser tab identification';
            $optimization['score'] -= 15;
        }

        // Check Apple touch icon
        $apple_icon_url = $settings['apple_touch_icon_url'] ?? '';
        if (empty($apple_icon_url)) {
            $optimization['suggestions'][] = 'Add an Apple touch icon for better iOS device experience';
            $optimization['score'] -= 10;
        }

        // Additional logo analysis for local images
        if (!empty($logo_url) && \ThinkRank\Core\Url_Validator::is_http_url($logo_url)) {
            $attachment_id = Attachment_Lookup::id_from_url($logo_url);
            if ($attachment_id) {
                $image_meta = wp_get_attachment_metadata($attachment_id);
                // The configured file's own size — a logo picked at a generated
                // size is not as large as the upload behind it.
                $logo_file = Attachment_Lookup::describe($attachment_id, $logo_url);
                $width  = $logo_file['width'];
                $height = $logo_file['height'];

                // SVG logos store 0x0 metadata — no dimension/ratio analysis
                // is possible (and dividing by 0 is fatal).
                if ($image_meta && $width > 0 && $height > 0) {
                    if ($width < 112 || $height < 112) {
                        $optimization['warnings'][] = "Logo dimensions ({$width}x{$height}) are below recommended minimum (112x112)";
                        $optimization['score'] -= 10;
                    }

                    if ($width > 1920 || $height > 1920) {
                        $optimization['suggestions'][] = "Logo dimensions ({$width}x{$height}) are very large - consider optimizing for faster loading";
                        $optimization['score'] -= 5;
                    }

                    // Aspect ratio check
                    $ratio = $width / $height;
                    if ($ratio < 0.5 || $ratio > 2.0) {
                        $optimization['suggestions'][] = 'Logo aspect ratio should be between 1:2 and 2:1 for optimal display';
                        $optimization['score'] -= 5;
                    }
                }
            }
        }

        return $optimization;
    }

    /**
     * Optimize local SEO settings for better local search visibility
     *
     * @since 1.0.0
     *
     * @param array $settings Local SEO settings
     * @return array Optimization results
     */
    public function optimize_local_seo(array $settings): array {
        $optimization = [
            'score' => 100,
            'suggestions' => [],
            'warnings' => [],
            'improvements' => [],
            'optimized_data' => []
        ];

        // Check if local SEO is enabled
        if (empty($settings['local_seo_enabled'])) {
            $optimization['warnings'][] = 'Local SEO is disabled - enable it to improve local search visibility';
            $optimization['score'] -= 20;
            return $optimization;
        }

        // Validate business name (required for local SEO)
        if (empty($settings['business_name'])) {
            $optimization['warnings'][] = 'Business name is required for local SEO';
            $optimization['score'] -= 25;
        } else {
            // Optimize business name
            $optimized_name = $this->optimize_business_name($settings['business_name']);
            if ($optimized_name !== $settings['business_name']) {
                $optimization['optimized_data']['business_name'] = $optimized_name;
                $optimization['suggestions'][] = 'Business name optimized for better local search visibility';
            }
        }

        // Validate complete address (NAP consistency)
        $address_score = $this->validate_business_address($settings, $optimization);
        $optimization['score'] -= (100 - $address_score);

        // Validate phone number
        if (empty($settings['business_phone'])) {
            $optimization['warnings'][] = 'Business phone number is missing - important for local SEO and NAP consistency';
            $optimization['score'] -= 15;
        } else {
            $optimized_phone = $this->optimize_phone_number($settings['business_phone']);
            if ($optimized_phone !== $settings['business_phone']) {
                $optimization['optimized_data']['business_phone'] = $optimized_phone;
                $optimization['suggestions'][] = 'Phone number formatted for better consistency';
            }
        }

        // Validate business hours
        if (empty($settings['business_hours']) || !is_array($settings['business_hours'])) {
            $optimization['suggestions'][] = 'Add business hours to improve local search visibility and customer experience';
            $optimization['score'] -= 10;
        } else {
            $hours_validation = $this->validate_business_hours($settings['business_hours']);
            if (!$hours_validation['valid']) {
                $optimization['warnings'] = array_merge($optimization['warnings'], $hours_validation['warnings']);
                $optimization['score'] -= $hours_validation['penalty'];
            }
        }

        // Check for geo-coordinates
        if (empty($settings['business_latitude']) || empty($settings['business_longitude'])) {
            $optimization['suggestions'][] = 'Add latitude and longitude coordinates for precise location targeting';
            $optimization['score'] -= 10;
        } else {
            // Validate coordinates
            if (!$this->validate_coordinates($settings['business_latitude'], $settings['business_longitude'])) {
                $optimization['warnings'][] = 'Invalid latitude or longitude coordinates';
                $optimization['score'] -= 15;
            }
        }

        // Business type validation (shared rule, one message — #622).
        $business_type = $this->business_type_status($settings);
        if ('suggestion' === $business_type['status']) {
            $optimization['suggestions'][] = $business_type['message'];
            $optimization['score'] -= 5;
        }

        // Email validation
        if (!empty($settings['business_email']) && !is_email($settings['business_email'])) {
            $optimization['warnings'][] = 'Business email format is invalid';
            $optimization['score'] -= 10;
        }

        // Local SEO best practices
        $this->add_local_seo_best_practices($optimization, $settings);

        return $optimization;
    }

    /**
     * Optimize business name for local SEO
     *
     * @param string $business_name Original business name
     * @return string Optimized business name
     */
    private function optimize_business_name(string $business_name): string {
        // Remove excessive punctuation and normalize spacing
        $optimized = preg_replace('/[^\w\s\-&.,]/', '', $business_name);
        $optimized = preg_replace('/\s+/', ' ', $optimized);
        $optimized = trim($optimized);

        // Ensure proper capitalization
        $optimized = ucwords(strtolower($optimized));

        return $optimized;
    }

    /**
     * Validate business address components
     *
     * @param array $settings Business settings
     * @param array &$optimization Optimization results (passed by reference)
     * @return int Address completeness score (0-100)
     */
    private function validate_business_address(array $settings, array &$optimization): int {
        $score = 100;
        $required_fields = ['business_address', 'business_city', 'business_state', 'business_country'];
        $missing_fields = [];

        foreach ($required_fields as $field) {
            if (empty($settings[$field])) {
                $missing_fields[] = str_replace('business_', '', $field);
                $score -= 20;
            }
        }

        if (!empty($missing_fields)) {
            $optimization['warnings'][] = 'Missing address components: ' . implode(', ', $missing_fields) . ' - important for NAP consistency';
        }

        // Postal code is recommended but not required
        if (empty($settings['business_postal_code'])) {
            $optimization['suggestions'][] = 'Add postal code for more precise location targeting';
            $score -= 5;
        }

        return max(0, $score);
    }

    /**
     * Optimize phone number format for consistency
     *
     * @param string $phone_number Original phone number
     * @return string Optimized phone number
     */
    private function optimize_phone_number(string $phone_number): string {
        // Remove all non-numeric characters except + for international numbers
        $cleaned = preg_replace('/[^\d+]/', '', $phone_number);

        // If it's a US number (10 digits), format as (XXX) XXX-XXXX
        if (preg_match('/^(\d{10})$/', $cleaned, $matches)) {
            return '(' . substr($matches[1], 0, 3) . ') ' . substr($matches[1], 3, 3) . '-' . substr($matches[1], 6);
        }

        // If it's a US number with country code, format as +1 (XXX) XXX-XXXX
        if (preg_match('/^1(\d{10})$/', $cleaned, $matches)) {
            return '+1 (' . substr($matches[1], 0, 3) . ') ' . substr($matches[1], 3, 3) . '-' . substr($matches[1], 6);
        }

        // For international numbers, keep the + and return as-is
        return $cleaned;
    }

    /**
     * Validate business hours format and completeness
     *
     * @param array $business_hours Business hours array
     * @return array Validation results
     */
    private function validate_business_hours(array $business_hours): array {
        $validation = [
            'valid' => true,
            'warnings' => [],
            'penalty' => 0
        ];

        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $open_days = 0;

        foreach ($days as $day) {
            if (!isset($business_hours[$day])) {
                continue;
            }

            $day_data = $business_hours[$day];

            if (empty($day_data['closed'])) {
                $open_days++;

                // Validate time format
                if (empty($day_data['open']) || empty($day_data['close'])) {
                    $validation['warnings'][] = "Missing opening or closing time for {$day}";
                    $validation['penalty'] += 2;
                } else {
                    // Validate time format (HH:MM)
                    if (!preg_match('/^\d{2}:\d{2}$/', $day_data['open']) || !preg_match('/^\d{2}:\d{2}$/', $day_data['close'])) {
                        $validation['warnings'][] = "Invalid time format for {$day} (use HH:MM format)";
                        $validation['penalty'] += 2;
                    }
                }

                // Overlapping ranges and a range that closes before it
                // opens are warned about, not refused, so an existing save
                // keeps working; the penalty is unchanged (#1119).
                foreach (Business_Hours::problems($day_data, ucfirst($day)) as $problem) {
                    $validation['warnings'][] = $problem;
                }
            }
        }

        if ($open_days === 0) {
            $validation['warnings'][] = 'No business hours specified - all days marked as closed';
            $validation['penalty'] += 10;
        }

        if ($validation['penalty'] > 0) {
            $validation['valid'] = false;
        }

        return $validation;
    }

    /**
     * Validate latitude and longitude coordinates
     *
     * @param string $latitude Latitude coordinate
     * @param string $longitude Longitude coordinate
     * @return bool True if coordinates are valid
     */
    private function validate_coordinates(string $latitude, string $longitude): bool {
        $lat = floatval($latitude);
        $lng = floatval($longitude);

        // Validate latitude range (-90 to 90)
        if ($lat < -90 || $lat > 90) {
            return false;
        }

        // Validate longitude range (-180 to 180)
        if ($lng < -180 || $lng > 180) {
            return false;
        }

        return true;
    }

    /**
     * Add local SEO best practices suggestions
     *
     * @param array &$optimization Optimization results (passed by reference)
     * @param array $settings Business settings
     * @return void
     */
    private function add_local_seo_best_practices(array &$optimization, array $settings): void {
        // Check for Google My Business integration
        if (empty($settings['google_my_business_url'])) {
            $optimization['suggestions'][] = 'Consider adding your Google My Business profile URL for better local visibility';
        }

        // Check for social media profiles
        $social_platforms = ['facebook_url', 'twitter_url', 'instagram_url', 'linkedin_url'];
        $has_social = false;
        foreach ($social_platforms as $platform) {
            if (!empty($settings[$platform])) {
                $has_social = true;
                break;
            }
        }

        if (!$has_social) {
            $optimization['suggestions'][] = 'Add social media profiles to improve local business credibility';
        }

        // Check for business description
        if (empty($settings['business_description'])) {
            $optimization['suggestions'][] = 'Add a business description for better context in local search results';
        }

        // Service area suggestions
        if (empty($settings['service_areas'])) {
            $optimization['suggestions'][] = 'Define service areas if your business serves multiple locations';
        }
    }

    /**
     * Generate a sample rendered title for a given context template, so the
     * optimizer can measure the length users will actually see.
     *
     * Resolves the per-context template (e.g. `post_title`) with representative
     * sample values for the same variable tokens the front-end renderer fills
     * in (see SEO_Manager::get_title_placeholders()).
     *
     * @since 1.0.0
     *
     * @param array  $settings    Title format settings
     * @param string $context_key Per-context template key (e.g. 'post_title')
     * @return string Resolved sample title (empty string when the template is unset)
     */
    private function generate_sample_title(array $settings, string $context_key = 'post_title'): string {
        $template = isset($settings[$context_key]) ? trim((string) $settings[$context_key]) : '';
        if ($template === '' || !class_exists('\\ThinkRank\\Frontend\\SEO_Manager')) {
            return '';
        }

        // Rendered by the front end's own title code for this context, so the
        // length scored here is the length the page prints: context-specific
        // %title%, %term% and %date%, tokens from other contexts dropped, and
        // the same separator cleanup (#1330).
        $context = (string) preg_replace('/_title$/', '', $context_key);

        return \ThinkRank\Frontend\SEO_Manager::sample_title($template, $context, $settings);
    }

    /**
     * Store optimization results in seo_analysis table
     *
     * @since 1.0.0
     *
     * @param array $optimization Optimization results
     * @param string $focus Optimization focus section
     * @return void
     */
    private function store_optimization_results(array $optimization, string $focus): void {
        global $wpdb;

        $table_name = $wpdb->prefix . 'thinkrank_seo_analysis';

        // Only store if we have meaningful results
        if (empty($optimization['suggestions']) && empty($optimization['warnings'])) {
            return;
        }

        $analysis_type = 'site_identity_rule_optimization';
        if ($focus !== 'all') {
            $analysis_type .= '_' . $focus;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Site identity analysis storage requires direct database access
        $wpdb->insert(
            $table_name,
            [
                'context_type' => 'site',
                'context_id' => null,
                'analysis_type' => $analysis_type,
                'analysis_data' => wp_json_encode($optimization),
                'score' => $optimization['score'],
                'status' => 'completed',
                'recommendations' => wp_json_encode($optimization['suggestions']),
                'validation_errors' => wp_json_encode($optimization['warnings']),
                'analyzed_by' => get_current_user_id()
            ],
            ['%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%d']
        );
    }

    /**
     * Validate SEO settings (implements interface)
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @param string $tab_context Optional tab context for specific validation
     * @return array Validation results
     */
    public function validate_settings(array $settings, string $tab_context = ''): array {
        // If tab context is provided, use tab-specific validation
        if (!empty($tab_context)) {
            return $this->get_tab_specific_validation($settings, $tab_context);
        }

        // Default comprehensive validation for backward compatibility
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
            'suggestions' => [],
            'score' => 100
        ];

        // Validate title template
        if (isset($settings['title_template'])) {
            if (!isset(self::TITLE_TEMPLATES[$settings['title_template']])) {
                $validation['errors'][] = 'Invalid title template specified';
                $validation['valid'] = false;
            }
        }

        // Validate title separator
        if (isset($settings['title_separator'])) {
            if (!isset(self::$title_separators[$settings['title_separator']])) {
                $validation['errors'][] = __('Invalid title separator specified.', 'thinkrank');
                $validation['valid'] = false;
            }
        }

        // Validate site name
        if (isset($settings['site_name'])) {
            if (empty($settings['site_name'])) {
                $validation['errors'][] = 'Site name is required';
                $validation['valid'] = false;
            } elseif (strlen($settings['site_name']) > 60) {
                $validation['warnings'][] = 'Site name is longer than 60 characters, may be truncated';
            }
        }

        // Validate site description
        if (isset($settings['site_description']) && !empty($settings['site_description'])) {
            if (strlen($settings['site_description']) > 160) {
                $validation['warnings'][] = 'Site description is longer than 160 characters, may be truncated';
            } elseif (strlen($settings['site_description']) < 120) {
                $validation['suggestions'][] = 'Consider making site description longer (120-160 characters)';
            }
        }

        // Image and link URLs. These are written into src and href
        // attributes (the schema logo, the admin previews, the hero section),
        // so only web URLs are accepted. is_valid() takes any scheme, and
        // "javascript://%0Aalert(1)" passed it and was stored as
        // "javascript://alert(1)" once sanitize_text_field() dropped the %0A.
        // The logo and default social image must be absolute: they are
        // published in schema and Open Graph, which require it. The others
        // may also be a path on this site.
        $url_fields = [
            'logo_url'              => ['Logo URL', false],
            'default_social_image'  => ['Default social image URL', false],
            'favicon_url'           => ['Favicon URL', true],
            'apple_touch_icon_url'  => ['Apple touch icon URL', true],
            'hero_background_image' => ['Hero background image URL', true],
            'hero_cta_url'          => ['Call-to-action URL', true],
        ];
        foreach ($url_fields as $key => [$label, $allow_path]) {
            if (!isset($settings[$key]) || '' === $settings[$key] || null === $settings[$key]) {
                continue;
            }

            $ok = $allow_path
                ? \ThinkRank\Core\Url_Validator::is_http_url_or_path($settings[$key])
                : \ThinkRank\Core\Url_Validator::is_http_url($settings[$key]);

            if (!$ok) {
                $validation['errors'][] = $allow_path
                    ? sprintf('%s must be an http or https URL, or a path starting with /', $label)
                    : sprintf('%s must be an http or https URL', $label);
                $validation['valid'] = false;
            }
        }

        // Validate breadcrumb settings
        if (isset($settings['breadcrumb_type'])) {
            if (!isset(self::BREADCRUMB_TYPES[$settings['breadcrumb_type']])) {
                $validation['errors'][] = 'Invalid breadcrumb type specified';
                $validation['valid'] = false;
            }
        }

        // Validate robots.txt settings
        if (isset($settings['robots_txt_enabled']) && $settings['robots_txt_enabled']) {
            if (!$this->is_directory_writable(ABSPATH)) {
                $validation['warnings'][] = 'WordPress root directory is not writable, robots.txt cannot be automatically managed';
            }
        }

        // Validate local SEO settings if enabled
        if (isset($settings['local_seo_enabled']) && $settings['local_seo_enabled']) {
            $local_seo_validation = $this->validate_local_seo_settings($settings);
            $validation['errors'] = array_merge($validation['errors'], $local_seo_validation['errors']);
            $validation['warnings'] = array_merge($validation['warnings'], $local_seo_validation['warnings']);
            $validation['suggestions'] = array_merge($validation['suggestions'], $local_seo_validation['suggestions']);

            if (!$local_seo_validation['valid']) {
                $validation['valid'] = false;
            }
        }

        // Calculate validation score
        $validation['score'] = $this->calculate_validation_score($validation);

        // Add detailed field validation breakdown for generic validation
        $validation['field_details'] = $this->get_detailed_field_validation($settings, '');

        return $validation;
    }

    /**
     * Get tab-specific validation
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @param string $tab_context Tab context for specific validation
     * @return array Tab-specific validation results
     */
    private function get_tab_specific_validation(array $settings, string $tab_context): array {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
            'suggestions' => [],
            'score' => 100
        ];

        // Get tab-specific field details
        $field_details = $this->get_detailed_field_validation($settings, $tab_context);

        // Convert field details to validation format
        foreach ($field_details as $field) {
            switch ($field['status']) {
                case 'error':
                    $validation['errors'][] = $field['label'];
                    $validation['valid'] = false;
                    $validation['score'] -= 20;
                    break;
                case 'warning':
                    $validation['warnings'][] = $field['label'];
                    $validation['score'] -= 10;
                    break;
                case 'suggestion':
                    $validation['suggestions'][] = $field['label'];
                    $validation['score'] -= 5;
                    break;
            }
        }

        // Ensure score doesn't go below 0
        $validation['score'] = max(0, $validation['score']);

        // Add field details for frontend display
        $validation['field_details'] = $field_details;

        return $validation;
    }

    /**
     * Get detailed field validation breakdown
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @param string $tab_context Tab context for specific validation
     * @return array Detailed field validation results
     */
    private function get_detailed_field_validation(array $settings, string $tab_context = ''): array {
        $field_details = [];

        // Return tab-specific validation based on context
        switch ($tab_context) {
            case 'local-seo':
                return $this->get_business_info_validation($settings);
            case 'hero-section':
                return $this->get_hero_section_validation($settings);
            case 'title-formats':
                return $this->get_title_formats_validation($settings);
            case 'breadcrumbs':
                return $this->get_breadcrumbs_validation($settings);
            default:
                // Default basic info validation
                return $this->get_basic_info_validation($settings);
        }
    }

    /**
     * Get Business Info specific validation
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Business Info validation results
     */
    private function get_business_info_validation(array $settings): array {
        $field_details = [];

        // Check if Local SEO is enabled
        if (empty($settings['local_seo_enabled'])) {
            $field_details[] = [
                'field' => 'local_seo_enabled',
                'label' => 'Local SEO is disabled. Enable to configure business information.',
                'status' => 'warning',
                'icon' => '⚠'
            ];
            return $field_details;
        }

        // Business Name validation
        if (!empty($settings['business_name'])) {
            $field_details[] = [
                'field' => 'business_name',
                'label' => 'Business name is properly configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'business_name',
                'label' => 'Business name is required for local SEO.',
                'status' => 'error',
                'icon' => '✗'
            ];
        }

        // Business Type validation — see business_type_status() for why there
        // is exactly one rule here now (#622).
        $business_type = $this->business_type_status($settings);
        $field_details[] = [
            'field' => 'business_type',
            'label' => $business_type['message'],
            'status' => $business_type['status'],
            'icon' => 'valid' === $business_type['status'] ? '✓' : '⚠',
        ];

        // Address validation (NAP consistency)
        $address_fields = ['business_address', 'business_city', 'business_state', 'business_country'];
        $address_complete = true;
        foreach ($address_fields as $field) {
            if (empty($settings[$field])) {
                $address_complete = false;
                break;
            }
        }

        if ($address_complete) {
            $field_details[] = [
                'field' => 'business_address',
                'label' => 'Complete business address is configured for NAP consistency.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'business_address',
                'label' => 'Complete address (street, city, state, country) required for local SEO.',
                'status' => 'error',
                'icon' => '✗'
            ];
        }

        // Phone validation
        if (!empty($settings['business_phone'])) {
            if ($this->validate_phone_format($settings['business_phone'])) {
                $field_details[] = [
                    'field' => 'business_phone',
                    'label' => 'Business phone number is properly formatted.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'business_phone',
                    'label' => 'Business phone number format could be improved.',
                    'status' => 'warning',
                    'icon' => '⚠'
                ];
            }
        } else {
            $field_details[] = [
                'field' => 'business_phone',
                'label' => 'Business phone number is important for local SEO and customer contact.',
                'status' => 'warning',
                'icon' => '⚠'
            ];
        }

        // Email validation
        if (!empty($settings['business_email'])) {
            if (is_email($settings['business_email'])) {
                $field_details[] = [
                    'field' => 'business_email',
                    'label' => 'Business email address is valid.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'business_email',
                    'label' => 'Business email address format is invalid.',
                    'status' => 'error',
                    'icon' => '✗'
                ];
            }
        } else {
            $field_details[] = [
                'field' => 'business_email',
                'label' => 'Business email address recommended for contact information.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Coordinates validation
        if (!empty($settings['business_latitude']) && !empty($settings['business_longitude'])) {
            if ($this->validate_coordinates($settings['business_latitude'], $settings['business_longitude'])) {
                $field_details[] = [
                    'field' => 'business_coordinates',
                    'label' => 'Business coordinates are properly configured for precise location.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'business_coordinates',
                    'label' => 'Business coordinates appear to be invalid.',
                    'status' => 'error',
                    'icon' => '✗'
                ];
            }
        } else {
            $field_details[] = [
                'field' => 'business_coordinates',
                'label' => 'Business coordinates recommended for precise location targeting.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        return $field_details;
    }

    /**
     * Get Basic Info validation (default)
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Basic Info validation results
     */
    private function get_basic_info_validation(array $settings): array {
        $field_details = [];

        // Site Name validation
        if (!empty($settings['site_name'])) {
            $field_details[] = [
                'field' => 'site_name',
                'label' => 'Site name is properly configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'site_name',
                'label' => 'Site name is required.',
                'status' => 'error',
                'icon' => '✗'
            ];
        }

        // Site Description validation
        if (!empty($settings['site_description'])) {
            $length = strlen($settings['site_description']);
            if ($length >= 120 && $length <= 160) {
                $field_details[] = [
                    'field' => 'site_description',
                    'label' => 'Site description is properly configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'site_description',
                    'label' => 'Site description length could be optimized (120-160 characters recommended).',
                    'status' => 'warning',
                    'icon' => '⚠'
                ];
            }
        } else {
            $field_details[] = [
                'field' => 'site_description',
                'label' => 'Site description is recommended for better SEO.',
                'status' => 'warning',
                'icon' => '⚠'
            ];
        }

        // Tagline validation
        if (!empty($settings['tagline'])) {
            $field_details[] = [
                'field' => 'tagline',
                'label' => 'Site tagline is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'tagline',
                'label' => 'Site tagline recommended for better branding.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Default Meta Description validation
        if (!empty($settings['default_meta_description'])) {
            $length = strlen($settings['default_meta_description']);
            if ($length >= 120 && $length <= 160) {
                $field_details[] = [
                    'field' => 'default_meta_description',
                    'label' => 'Default meta description is properly configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'default_meta_description',
                    'label' => 'Default meta description length could be optimized (120-160 characters recommended).',
                    'status' => 'warning',
                    'icon' => '⚠'
                ];
            }
        } else {
            $field_details[] = [
                'field' => 'default_meta_description',
                'label' => 'Default meta description recommended for pages without specific descriptions.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        return $field_details;
    }

    /**
     * Get Hero Section validation
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Hero Section validation results
     */
    private function get_hero_section_validation(array $settings): array {
        $field_details = [];

        // Hero Title validation
        if (!empty($settings['hero_title'])) {
            $field_details[] = [
                'field' => 'hero_title',
                'label' => 'Hero title is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'hero_title',
                'label' => 'Hero title recommended for better homepage presentation.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Hero Subtitle validation (correct field name)
        if (!empty($settings['hero_subtitle'])) {
            $field_details[] = [
                'field' => 'hero_subtitle',
                'label' => 'Hero subtitle is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'hero_subtitle',
                'label' => 'Hero subtitle recommended for better user engagement.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // CTA Text validation
        if (!empty($settings['hero_cta_text'])) {
            $field_details[] = [
                'field' => 'hero_cta_text',
                'label' => 'Call-to-action text is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'hero_cta_text',
                'label' => 'Call-to-action text recommended for better conversion.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // CTA URL validation
        if (!empty($settings['hero_cta_url'])) {
            if (\ThinkRank\Core\Url_Validator::is_http_url_or_path($settings['hero_cta_url'])) {
                $field_details[] = [
                    'field' => 'hero_cta_url',
                    'label' => 'Call-to-action URL is properly configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'hero_cta_url',
                    'label' => 'Call-to-action URL format appears invalid.',
                    'status' => 'warning',
                    'icon' => '⚠'
                ];
            }
        } else {
            $field_details[] = [
                'field' => 'hero_cta_url',
                'label' => 'Call-to-action URL recommended for better conversion.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Hero Background Image validation
        if (!empty($settings['hero_background_image'])) {
            $field_details[] = [
                'field' => 'hero_background_image',
                'label' => 'Hero background image is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'hero_background_image',
                'label' => 'Hero background image recommended for visual appeal.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Site Logo validation (from Site Assets section)
        if (!empty($settings['logo_url'])) {
            if (\ThinkRank\Core\Url_Validator::is_http_url($settings['logo_url'])) {
                $field_details[] = [
                    'field' => 'logo_url',
                    'label' => 'Site logo is properly configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'logo_url',
                    'label' => 'Site logo URL format appears invalid.',
                    'status' => 'warning',
                    'icon' => '⚠'
                ];
            }
        } else {
            $field_details[] = [
                'field' => 'logo_url',
                'label' => 'Site logo recommended for branding and schema markup.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Favicon validation
        if (!empty($settings['favicon_url'])) {
            $field_details[] = [
                'field' => 'favicon_url',
                'label' => 'Favicon is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'favicon_url',
                'label' => 'Favicon recommended for browser tab identification.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Apple Touch Icon validation
        if (!empty($settings['apple_touch_icon_url'])) {
            $field_details[] = [
                'field' => 'apple_touch_icon_url',
                'label' => 'Apple touch icon is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'apple_touch_icon_url',
                'label' => 'Apple touch icon recommended for iOS devices.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        return $field_details;
    }

    /**
     * Get Title Formats validation
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Title Formats validation results
     */
    private function get_title_formats_validation(array $settings): array {
        $field_details = [];

        // Title Separator validation
        if (!empty($settings['title_separator'])) {
            $field_details[] = [
                'field' => 'title_separator',
                'label' => 'Title separator is properly configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'title_separator',
                'label' => 'Title separator is required.',
                'status' => 'error',
                'icon' => '✗'
            ];
        }

        // Homepage Title validation
        if (!empty($settings['homepage_title'])) {
            $field_details[] = [
                'field' => 'homepage_title',
                'label' => 'Homepage title format is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'homepage_title',
                'label' => 'Homepage title format recommended.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Post Title validation
        if (!empty($settings['post_title'])) {
            $field_details[] = [
                'field' => 'post_title',
                'label' => 'Post title format is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'post_title',
                'label' => 'Post title format recommended.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Page Title validation
        if (!empty($settings['page_title'])) {
            $field_details[] = [
                'field' => 'page_title',
                'label' => 'Page title format is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'page_title',
                'label' => 'Page title format recommended.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Category Title validation
        if (!empty($settings['category_title'])) {
            $field_details[] = [
                'field' => 'category_title',
                'label' => 'Category title format is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'category_title',
                'label' => 'Category title format recommended.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        // Search Title validation
        if (!empty($settings['search_title'])) {
            $field_details[] = [
                'field' => 'search_title',
                'label' => 'Search title format is configured.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'search_title',
                'label' => 'Search title format recommended.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        return $field_details;
    }

    /**
     * Get Breadcrumbs validation
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Breadcrumbs validation results
     */
    private function get_breadcrumbs_validation(array $settings): array {
        $field_details = [];

        // Breadcrumbs enabled validation
        if (!empty($settings['breadcrumbs_enabled'])) {
            $field_details[] = [
                'field' => 'breadcrumbs_enabled',
                'label' => 'Breadcrumbs are enabled for better navigation.',
                'status' => 'valid',
                'icon' => '✓'
            ];

            // Only validate other fields if breadcrumbs are enabled
            // Breadcrumb Type validation
            if (!empty($settings['breadcrumb_type'])) {
                $field_details[] = [
                    'field' => 'breadcrumb_type',
                    'label' => 'Breadcrumb type is properly configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'breadcrumb_type',
                    'label' => 'Breadcrumb type selection is required.',
                    'status' => 'error',
                    'icon' => '✗'
                ];
            }

            // Home Text validation
            if (!empty($settings['breadcrumb_home_text'])) {
                $field_details[] = [
                    'field' => 'breadcrumb_home_text',
                    'label' => 'Home breadcrumb text is configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'breadcrumb_home_text',
                    'label' => 'Home breadcrumb text recommended for clarity.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

            // Breadcrumb Separator validation
            if (!empty($settings['breadcrumb_separator'])) {
                $field_details[] = [
                    'field' => 'breadcrumb_separator',
                    'label' => 'Breadcrumb separator is configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'breadcrumb_separator',
                    'label' => 'Breadcrumb separator recommended for better formatting.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

            // Breadcrumb Prefix validation (optional)
            if (!empty($settings['breadcrumb_prefix'])) {
                $field_details[] = [
                    'field' => 'breadcrumb_prefix',
                    'label' => 'Breadcrumb prefix is configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'breadcrumb_prefix',
                    'label' => 'Breadcrumb prefix is optional but can improve user guidance.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

            // Show Current Page validation
            $field_details[] = [
                'field' => 'show_current_page',
                'label' => isset($settings['show_current_page']) ?
                    'Current page display preference is configured.' :
                    'Current page display preference is set to default.',
                'status' => 'valid',
                'icon' => '✓'
            ];
        } else {
            $field_details[] = [
                'field' => 'breadcrumbs_enabled',
                'label' => 'Breadcrumbs recommended for better user experience and SEO.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        return $field_details;
    }

    /**
     * Validate local SEO settings
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Local SEO validation results
     */
    private function validate_local_seo_settings(array $settings): array {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
            'suggestions' => []
        ];

        // Business name is what makes the LocalBusiness schema useful, but it
        // cannot be a blocking error: the toggle is what reveals the business
        // fields, so requiring the name up front makes enabling Local SEO
        // impossible. The frontend already skips the output while the name is
        // empty (see Seo_Manager::output_local_seo_meta_tags()).
        if (empty($settings['business_name'])) {
            $validation['warnings'][] = 'Business name is missing - required before local business schema is output';
        } elseif (strlen($settings['business_name']) > 100) {
            $validation['warnings'][] = 'Business name is very long, consider shortening for better display';
        }

        // Validate business address components (NAP consistency)
        $required_address_fields = [
            'business_address' => 'Business address',
            'business_city' => 'Business city',
            'business_state' => 'Business state/province',
            'business_country' => 'Business country'
        ];

        foreach ($required_address_fields as $field => $label) {
            if (empty($settings[$field])) {
                $validation['warnings'][] = "{$label} is missing - important for NAP consistency and local search";
            }
        }

        // Validate postal code (recommended)
        if (empty($settings['business_postal_code'])) {
            $validation['suggestions'][] = 'Add postal code for more precise location targeting';
        }

        // Validate phone number
        if (empty($settings['business_phone'])) {
            $validation['warnings'][] = 'Business phone number is missing - important for local SEO and customer contact';
        } elseif (!$this->validate_phone_format($settings['business_phone'])) {
            $validation['suggestions'][] = 'Phone number format could be improved for consistency';
        }

        // Validate email address
        if (!empty($settings['business_email']) && !is_email($settings['business_email'])) {
            $validation['errors'][] = 'Business email address format is invalid';
            $validation['valid'] = false;
        }

        // Validate coordinates if provided
        if (!empty($settings['business_latitude']) || !empty($settings['business_longitude'])) {
            if (empty($settings['business_latitude']) || empty($settings['business_longitude'])) {
                $validation['warnings'][] = 'Both latitude and longitude are required for geo-location';
            } elseif (!$this->validate_coordinates($settings['business_latitude'], $settings['business_longitude'])) {
                $validation['errors'][] = 'Invalid latitude or longitude coordinates';
                $validation['valid'] = false;
            }
        } else {
            $validation['suggestions'][] = 'Add latitude and longitude coordinates for precise location targeting';
        }

        // Validate business hours
        if (!empty($settings['business_hours']) && is_array($settings['business_hours'])) {
            $hours_validation = $this->validate_business_hours($settings['business_hours']);
            if (!$hours_validation['valid']) {
                $validation['warnings'] = array_merge($validation['warnings'], $hours_validation['warnings']);
            }
        } else {
            $validation['suggestions'][] = 'Add business hours to improve local search visibility';
        }

        // Business type, through the shared rule (#622). This is the only place
        // it is reported on the generic path: validate_settings() with no tab
        // context attaches basic-info field details, not business-info ones, so
        // without this the setting would go unreported there entirely.
        $business_type = $this->business_type_status($settings);
        if ('suggestion' === $business_type['status']) {
            $validation['suggestions'][] = $business_type['message'];
        }

        return $validation;
    }

    /**
     * Validate phone number format
     *
     * @since 1.0.0
     *
     * @param string $phone_number Phone number to validate
     * @return bool True if format is acceptable
     */
    private function validate_phone_format(string $phone_number): bool {
        // Remove all non-numeric characters except + for international numbers
        $cleaned = preg_replace('/[^\d+]/', '', $phone_number);

        // Check for common valid formats
        return (
            preg_match('/^\d{10}$/', $cleaned) ||           // 10 digits (US)
            preg_match('/^1\d{10}$/', $cleaned) ||          // 1 + 10 digits (US with country code)
            preg_match('/^\+\d{7,15}$/', $cleaned)          // International format
        );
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

        $output = [
            'title' => '',
            'breadcrumbs' => [],
            'identity' => [],
            'robots_txt' => [],
            'enabled' => $settings['enabled'] ?? true
        ];

        if (!$output['enabled']) {
            return $output;
        }

        // Generate title for current context
        $title_data = $this->extract_title_data($context_type, $context_id);
        $output['title'] = $this->generate_title(
            $settings['title_template'] ?? 'default',
            $title_data,
            $context_type
        );

        // Generate breadcrumbs if enabled
        if (!empty($settings['breadcrumbs_enabled'])) {
            $breadcrumb_options = [
                'context_type' => $context_type,
                'context_id' => $context_id
            ];
            $output['breadcrumbs'] = $this->generate_breadcrumbs(
                $settings['breadcrumb_type'] ?? 'hierarchical',
                $breadcrumb_options
            );
        }

        // Get site identity data
        $output['identity'] = $this->get_site_identity_data($settings);

        // Get robots.txt data if enabled
        if (!empty($settings['robots_txt_enabled'])) {
            $output['robots_txt'] = $this->generate_robots_txt($settings['custom_robots_rules'] ?? []);
        }

        return $output;
    }

    /**
     * Keys the Site Identity screens store beyond the 16 defaults.
     *
     * Title formats, breadcrumb configuration, the hero fields, the business
     * block and the wizard's identity fields are all real settings written by
     * this manager, none of which get_default_settings() names — it seeds only
     * the values a fresh install needs. Gating on defaults alone would stop
     * every one of them saving (#452).
     *
     * @since 2.0.1
     *
     * @return string[]
     */
    /**
     * The stored alternate name(s), shaped for schema output.
     *
     * schema.org and Google both allow `alternateName` to carry one value or
     * several, and the store already round-trips either shape, so this accepts
     * both and normalises: null when there is nothing to publish, a bare string
     * for one name, a list for more. Emitting a one-element array would be
     * valid but noisier than it needs to be.
     *
     * Shared because both WebSite producers need it and must agree — a property
     * added to one and not the other is how #688 happened.
     *
     * @since 2.7.0
     *
     * @param mixed $value Stored alternate_name value.
     * @return string|string[]|null
     */
    public static function alternate_name_for_schema($value) {
        $names = [];

        foreach ((array) $value as $name) {
            if (!is_scalar($name)) {
                continue;
            }

            $name = trim((string) $name);

            if ('' !== $name && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        if (empty($names)) {
            return null;
        }

        return 1 === count($names) ? $names[0] : $names;
    }

    protected function additional_setting_keys(): array {
        return [
            // Title formats, one per context.
            'homepage_title', 'post_title', 'page_title', 'category_title',
            'tag_title', 'author_title', 'search_title', 'archive_title',
            // The blog-index homepage's meta description (#897).
            'homepage_description',
            // Breadcrumbs.
            'breadcrumb_prefix', 'show_current_page', 'breadcrumb_use_seo_title',
            // Identity, as written by the setup wizard and the importers.
            'alternate_name', 'identity_type', 'represents',
            'default_meta_description', 'default_social_image',
            'social_media_accounts',
            // Schema toggles that live on this screen.
            'organization_schema', 'knowledge_graph',
            // Robots rules composed by the Robots.txt panel.
            'custom_robots_rules',
            // Per-agent AI crawler allow/block map (#657).
            'ai_crawler_rules',
            // Hero section.
            'hero_title', 'hero_subtitle', 'hero_cta_text', 'hero_cta_url',
            'hero_background_image',
            // Local SEO / business details.
            'local_seo_enabled', 'business_type', 'business_name',
            'business_address', 'business_city', 'business_state',
            'business_postal_code', 'business_country', 'business_phone',
            'business_email', 'business_latitude', 'business_longitude',
            'business_price_range', 'business_hours',
        ];
    }

    /**
     * Sanitize settings, normalising the AI crawler rule map.
     *
     * The generic array sanitizer keeps the shape but says nothing about the
     * values: a payload could store `ai_crawler_rules[gptbot] = "maybe"`, or a
     * slug no crawler answers to, and both would round-trip through every
     * later response. Normalising here rather than in the REST handler puts it
     * on the one path every writer shares — the settings route, the robots
     * route and the MCP abilities all land in save_settings() (#657).
     *
     * @since 2.5.0
     *
     * @param array  $settings     Settings to sanitize.
     * @param string $context_type Context type.
     * @return array Sanitized settings.
     */
    protected function sanitize_settings(array $settings, string $context_type = 'site'): array {
        $sanitized = parent::sanitize_settings($settings, $context_type);

        if (array_key_exists('ai_crawler_rules', $sanitized)) {
            $sanitized['ai_crawler_rules'] = AI_Crawlers::normalize_rules($sanitized['ai_crawler_rules']);
        }

        // Same reasoning one key up, for the scheme override (#638). Anything
        // that is not one of the three modes means "follow WordPress", and is
        // stored as that rather than kept verbatim — otherwise get-site-identity
        // -settings would report a scheme the site does not actually publish.
        if (array_key_exists('canonical_scheme', $sanitized)) {
            $sanitized['canonical_scheme'] = in_array($sanitized['canonical_scheme'], Url_Scheme::MODES, true)
                ? $sanitized['canonical_scheme']
                : Url_Scheme::AUTOMATIC;
        }

        // Same reasoning again for the business type. It goes straight into
        // LocalBusiness schema, so a type that is not in the schema.org
        // vocabulary is invalid structured data — and storing it verbatim would
        // have get-site-identity-settings report a type the site cannot
        // actually publish. An empty value keeps meaning "not set"; anything
        // else unrecognised falls back to the general-purpose root (#623).
        // One normaliser for every writer of the opening hours: open/close
        // mirror the first range, so a reader that predates `slots` still
        // gets a valid day (#1119).
        if (array_key_exists('business_hours', $sanitized)) {
            $sanitized['business_hours'] = Business_Hours::sanitize_hours($sanitized['business_hours']);
        }

        if (array_key_exists('business_type', $sanitized)) {
            $type = (string) $sanitized['business_type'];

            if ('' !== $type && !\ThinkRank\Config\Local_Business_Types_Config::is_valid($type)) {
                $type = \ThinkRank\Config\Local_Business_Types_Config::ROOT;
            }

            $sanitized['business_type'] = $type;
        }

        return $sanitized;
    }

    /**
     * schema.org's general-purpose LocalBusiness type.
     *
     * The default, the first option in the control, and a valid answer in its
     * own right — which is the whole point of #622.
     *
     * @since 2.10.0
     * @var string
     */
    private const GENERAL_BUSINESS_TYPE = 'LocalBusiness';

    /**
     * The one rule for whether a business type needs the user's attention.
     *
     * There were three, with two wordings and two different conditions. Two
     * fired when the value was empty; the third fired when it WAS
     * `LocalBusiness` — which is the default, the first option in the control
     * and a perfectly valid schema.org type. So the warning appeared out of the
     * box for every site, could not be cleared without choosing a type that
     * might be inaccurate, and on an empty value it appeared three times in two
     * different phrasings, which is why it was reported as showing twice (#622).
     *
     * The rule now: a type is expected, and any type in the vocabulary is a
     * correct answer. Only an unset value is worth prompting about.
     * `LocalBusiness` is the general-purpose answer and is accepted as one —
     * with a note that a more specific type sharpens the schema, phrased as the
     * guidance it is rather than as a fault the user has to clear.
     *
     * @since 2.10.0
     *
     * @param array $settings Site identity settings.
     * @return array{status:string,message:string} `valid` or `suggestion`.
     */
    private function business_type_status(array $settings): array {
        $type = trim((string) ($settings['business_type'] ?? ''));

        if ('' === $type) {
            return [
                'status'  => 'suggestion',
                'message' => __('Select a business type so your local schema describes the right kind of business.', 'thinkrank'),
            ];
        }

        // The literal rather than a constant from the expanded type list (#623):
        // that lands on its own branch, and this fix must not wait on it.
        if (self::GENERAL_BUSINESS_TYPE === $type) {
            return [
                'status'  => 'valid',
                'message' => __('Business type is set to Local Business. A more specific type sharpens your schema, if one fits.', 'thinkrank'),
            ];
        }

        return [
            'status'  => 'valid',
            'message' => __('Business type is selected for proper schema markup.', 'thinkrank'),
        ];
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
        $defaults = [
            'enabled' => true,
            'title_template' => 'default',
            'title_separator' => 'pipe',
            'site_name' => get_bloginfo('name'),
            'site_description' => get_bloginfo('description'),
            'tagline' => get_bloginfo('description'),
            'breadcrumbs_enabled' => true,
            'breadcrumb_type' => 'hierarchical',
            'breadcrumb_home_text' => 'Home',
            'breadcrumb_separator' => '>',
            'robots_txt_enabled' => true,
            'allow_search_engines' => true,
            // Answer 404 when a content selector in the URL resolved to
            // nothing (#634). On by default, unlike the other new settings
            // here: it changes no URL a visitor or a correct crawler uses, only
            // ones where WordPress resolved nothing and served the blog listing
            // at 200 anyway.
            'query_protection' => true,

            // Feed controls (#635). All three off, so an upgrade changes
            // nothing about what an existing site already sends its
            // subscribers; a brand-new install is seeded with the signature and
            // the noindex on, in Activator::seed_feed_defaults().
            'feed_excerpt_only' => false,
            'feed_source_link' => false,
            'feed_noindex' => false,

            // The scheme self-referential URLs go out with (#638). 'automatic'
            // means substitute nothing and follow WordPress, which is what
            // every site did before the setting existed.
            'canonical_scheme' => Url_Scheme::AUTOMATIC,
            'robots_txt_content' => '',
            // Empty map = every AI crawler allowed. Defaults must stay
            // permissive so an upgrade never starts blocking a crawler a site
            // was happily serving (#657).
            'ai_crawler_rules' => [],
            'logo_url' => '',
            'favicon_url' => '',
            'apple_touch_icon_url' => ''
        ];

        // Context-specific defaults
        switch ($context_type) {
            case 'site':
                // Site-wide defaults are already set above
                break;
            case 'post':
                $defaults['title_template'] = 'default';
                $defaults['breadcrumb_type'] = 'taxonomy';
                break;
            case 'page':
                $defaults['title_template'] = 'default';
                $defaults['breadcrumb_type'] = 'hierarchical';
                break;
            case 'product':
                $defaults['title_template'] = 'category';
                $defaults['breadcrumb_type'] = 'taxonomy';
                break;
        }

        return $defaults;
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
                'title' => 'Enable Site Identity',
                'description' => 'Enable site identity management features',
                'default' => true
            ],
            'title_template' => [
                'type' => 'string',
                'title' => 'Title Template',
                'description' => 'Template for generating page titles',
                'enum' => array_keys(self::TITLE_TEMPLATES),
                'default' => 'default'
            ],
            'title_separator' => [
                'type' => 'string',
                'title' => 'Title Separator',
                'description' => 'Character used to separate title elements',
                'enum' => array_keys(self::$title_separators),
                'default' => 'pipe'
            ],
            'site_name' => [
                'type' => 'string',
                'title' => 'Site Name',
                'description' => 'Official name of the website',
                'maxLength' => 60,
                'default' => get_bloginfo('name')
            ],
            'site_description' => [
                'type' => 'string',
                'title' => 'Site Description',
                'description' => 'Brief description of the website',
                'maxLength' => 160,
                'default' => get_bloginfo('description')
            ],
            'breadcrumbs_enabled' => [
                'type' => 'boolean',
                'title' => 'Enable Breadcrumbs',
                'description' => 'Enable breadcrumb navigation generation',
                'default' => true
            ],
            'breadcrumb_type' => [
                'type' => 'string',
                'title' => 'Breadcrumb Type',
                'description' => 'Type of breadcrumb navigation to generate',
                'enum' => array_keys(self::BREADCRUMB_TYPES),
                'default' => 'hierarchical'
            ],
            'robots_txt_enabled' => [
                'type' => 'boolean',
                'title' => 'Enable Robots.txt Management',
                'description' => 'Enable automatic robots.txt generation and management',
                'default' => true
            ],
            'logo_url' => [
                'type' => 'string',
                'title' => 'Logo URL',
                'description' => 'URL of the site logo image',
                'format' => 'uri',
                'default' => ''
            ],
            'favicon_url' => [
                'type' => 'string',
                'title' => 'Favicon URL',
                'description' => 'URL of the site favicon',
                'format' => 'uri',
                'default' => ''
            ]
        ];
    }

    /**
     * Prepare title placeholders for replacement
     *
     * @since 1.0.0
     *
     * @param array  $data     Content data
     * @param string $context  Context type
     * @param array  $settings Site settings
     * @return array Placeholder values
     */
    private function prepare_title_placeholders(array $data, string $context, array $settings): array {
        $placeholders = [
            '%title%' => $data['title'] ?? '',
            // `?:` rather than `??`: these are persisted as '' rather than left
            // unset, and '' is not null, so the null-coalesce never reached the
            // WordPress fallback (#398).
            '%sitename%' => ($settings['site_name'] ?? '') ?: get_bloginfo('name'),
            '%tagline%' => ($settings['tagline'] ?? '') ?: get_bloginfo('description'),
            '%separator%' => '', // Will be replaced with actual separator
            '%category%' => '',
            '%author%' => '',
            '%date%' => '',
            '%searchterm%' => ''
        ];

        // Context-specific placeholders
        switch ($context) {
            case 'post':
            case 'page':
            case 'product':
                if (!empty($data['context_id'])) {
                    $post = get_post($data['context_id']);
                    if ($post) {
                        $placeholders['%title%'] = get_the_title($post);
                        $placeholders['%author%'] = get_the_author_meta('display_name', $post->post_author);
                        $placeholders['%date%'] = get_the_date('F j, Y', $post);

                        // Get primary category
                        $categories = get_the_category($post->ID);
                        if (!empty($categories)) {
                            $placeholders['%category%'] = $categories[0]->name;
                        }
                    }
                }
                break;
            case 'search':
                $placeholders['%searchterm%'] = get_search_query();
                break;
        }

        return $placeholders;
    }

    /**
     * Replace title placeholders with actual values
     *
     * @since 1.0.0
     *
     * @param string $template     Title template
     * @param array  $placeholders Placeholder values
     * @param string $separator    Title separator
     * @return string Processed title
     */
    private function replace_title_placeholders(string $template, array $placeholders, string $separator): string {
        // Replace separator placeholder
        $placeholders['%separator%'] = $separator;

        // Replace all placeholders
        $title = str_replace(array_keys($placeholders), array_values($placeholders), $template);

        // Clean up empty placeholders and extra separators
        $title = preg_replace('/\s*' . preg_quote($separator, '/') . '\s*' . preg_quote($separator, '/') . '\s*/', ' ' . $separator . ' ', $title);
        $title = preg_replace('/^\s*' . preg_quote($separator, '/') . '\s*|\s*' . preg_quote($separator, '/') . '\s*$/', '', $title);

        return trim($title);
    }

    /**
     * Get title separator symbol
     *
     * @since 1.0.0
     *
     * @param string $separator_key Separator key
     * @return string Separator symbol
     */
    private function get_title_separator(string $separator_key): string {
        return self::$title_separators[$separator_key]['symbol'] ?? self::$title_separators['pipe']['symbol'];
    }

    /**
     * Optimize title for SEO
     *
     * @since 1.0.0
     *
     * @param string $title   Title to optimize
     * @param string $context Context type
     * @return string Optimized title
     */
    private function optimize_title(string $title, string $context): string {
        // Remove extra whitespace
        $title = preg_replace('/\s+/', ' ', $title);
        $title = trim($title);

        // Ensure title is not too long (60 characters max for SEO).
        // All three units here were wrong for non-Latin text: strlen() counts
        // BYTES so the gate fired at 20 Thai characters, wp_trim_words() counts
        // CHARACTERS on th/ja/zh_* so `8` cut the title to 8 of them, and
        // substr() cuts bytes so it split a character mid-sequence (#687).
        $title = \ThinkRank\Core\Seo_Text::trim_to_length(
            $title,
            \ThinkRank\Core\Seo_Text::TITLE_MAX_LENGTH
        );

        // Ensure title is not empty
        if (empty($title)) {
            $title = get_bloginfo('name');
        }

        return $title;
    }

    /**
     * Extract title data from context
     *
     * @since 1.0.0
     *
     * @param string   $context_type Context type
     * @param int|null $context_id   Context ID
     * @return array Title data
     */
    private function extract_title_data(string $context_type, ?int $context_id): array {
        $data = [
            'title' => '',
            'context_type' => $context_type,
            'context_id' => $context_id
        ];

        switch ($context_type) {
            case 'site':
                $data['title'] = get_bloginfo('name');
                break;
            case 'post':
            case 'page':
            case 'product':
                if ($context_id) {
                    $data['title'] = get_the_title($context_id);
                }
                break;
            case 'search':
                $data['title'] = 'Search Results';
                break;
            case '404':
                $data['title'] = 'Page Not Found';
                break;
        }

        return $data;
    }

    /**
     * Generate hierarchical breadcrumbs
     *
     * @since 1.0.0
     *
     * @param array $options Breadcrumb options
     * @return array Breadcrumb items
     */
    private function generate_hierarchical_breadcrumbs(array $options): array {
        $breadcrumbs = [];

        // Add home breadcrumb
        $breadcrumbs[] = [
            'title' => 'Home',
            'url' => home_url(),
            'position' => 1
        ];

        $context_type = $options['context_type'] ?? '';
        $context_id = $options['context_id'] ?? null;

        if ($context_type === 'post' || $context_type === 'page' || $context_type === 'product') {
            if ($context_id) {
                $post = get_post($context_id);

                // The static front page is Home itself; listing it again under
                // its own title gave "Home > Home" (#1137).
                if ($post
                    && 'page' === get_option('show_on_front')
                    && (int) $post->ID === (int) get_option('page_on_front')) {
                    return $breadcrumbs;
                }

                if ($post) {
                    // Add parent pages for hierarchical content
                    $ancestors = get_post_ancestors($post);
                    $ancestors = array_reverse($ancestors);

                    $position = 2;
                    foreach ($ancestors as $ancestor_id) {
                        $breadcrumbs[] = [
                            'title' => get_the_title($ancestor_id),
                            'url' => get_permalink($ancestor_id),
                            'position' => $position++
                        ];
                    }

                    // Add current page
                    $breadcrumbs[] = [
                        'title' => get_the_title($post),
                        'url' => get_permalink($post),
                        'position' => $position,
                        'current' => true
                    ];
                }
            }
        }

        return $breadcrumbs;
    }

    /**
     * Generate taxonomy-based breadcrumbs
     *
     * @since 1.0.0
     *
     * @param array $options Breadcrumb options
     * @return array Breadcrumb items
     */
    private function generate_taxonomy_breadcrumbs(array $options): array {
        $breadcrumbs = [];

        // Add home breadcrumb
        $breadcrumbs[] = [
            'title' => 'Home',
            'url' => home_url(),
            'position' => 1
        ];

        $context_type = $options['context_type'] ?? '';
        $context_id = $options['context_id'] ?? null;

        if (($context_type === 'post' || $context_type === 'product') && $context_id) {
            $post = get_post($context_id);
            if ($post) {
                // $position was only assigned inside the category branch, so a
                // post without a category built its own item from an undefined
                // variable (#952).
                $position = 2;

                // The primary term (or the first one) of the post type's
                // taxonomy: product_cat for products, not the post category.
                $term = self::get_breadcrumb_term((int) $post->ID);

                if ($term) {
                    foreach (array_reverse(get_ancestors($term->term_id, $term->taxonomy, 'taxonomy')) as $ancestor_id) {
                        $ancestor = get_term($ancestor_id, $term->taxonomy);
                        $url = $ancestor instanceof \WP_Term ? get_term_link($ancestor) : '';

                        if (!$ancestor instanceof \WP_Term || is_wp_error($url)) {
                            continue;
                        }

                        $breadcrumbs[] = [
                            'title' => $ancestor->name,
                            'url' => $url,
                            'position' => $position++
                        ];
                    }

                    $url = get_term_link($term);

                    if (!is_wp_error($url)) {
                        $breadcrumbs[] = [
                            'title' => $term->name,
                            'url' => $url,
                            'position' => $position++
                        ];
                    }
                }

                // Add current post
                $breadcrumbs[] = [
                    'title' => get_the_title($post),
                    'url' => get_permalink($post),
                    'position' => $position,
                    'current' => true
                ];
            }
        }

        return $breadcrumbs;
    }

    /**
     * The term a post's breadcrumb trail runs through.
     *
     * The post type's main hierarchical taxonomy (category for posts,
     * product_cat for products, else the first public hierarchical one), and
     * in it the primary term from `_thinkrank_primary_category` (set by the
     * Rank Math, Yoast and other importers) while that term is still assigned
     * to the post, else the first assigned term.
     *
     * @since 2.17.1
     *
     * @param int $post_id Post ID.
     * @return \WP_Term|null Term, or null when the post has none.
     */
    public static function get_breadcrumb_term(int $post_id): ?\WP_Term {
        $post_type = (string) get_post_type($post_id);
        $taxonomy  = '';

        if ('post' === $post_type) {
            $taxonomy = 'category';
        } elseif ('product' === $post_type && taxonomy_exists('product_cat')) {
            $taxonomy = 'product_cat';
        } elseif ('' !== $post_type) {
            foreach (get_object_taxonomies($post_type, 'objects') as $object_taxonomy) {
                if (!empty($object_taxonomy->hierarchical) && !empty($object_taxonomy->public)) {
                    $taxonomy = (string) $object_taxonomy->name;
                    break;
                }
            }
        }

        if ('' === $taxonomy) {
            return null;
        }

        $terms = get_the_terms($post_id, $taxonomy);

        if (empty($terms) || is_wp_error($terms)) {
            return null;
        }

        $terms   = array_values(array_filter($terms, static fn($term): bool => $term instanceof \WP_Term));
        $primary = (int) get_post_meta($post_id, '_thinkrank_primary_category', true);

        if ($primary > 0) {
            foreach ($terms as $term) {
                if ((int) $term->term_id === $primary) {
                    return $term;
                }
            }
        }

        return $terms[0] ?? null;
    }

    /**
     * Generate path-based breadcrumbs
     *
     * @since 1.0.0
     *
     * @param array $options Breadcrumb options
     * @return array Breadcrumb items
     */
    private function generate_path_breadcrumbs(array $options): array {
        $breadcrumbs = [];

        // Add home breadcrumb
        $breadcrumbs[] = [
            'title' => 'Home',
            'url' => home_url(),
            'position' => 1
        ];

        // Get current URL path
        $current_url = home_url(add_query_arg([]));
        $path = wp_parse_url($current_url, PHP_URL_PATH);
        $path_parts = array_filter(explode('/', trim($path, '/')));

        $position = 2;
        $cumulative_path = '';

        foreach ($path_parts as $part) {
            $cumulative_path .= '/' . $part;
            $url = home_url($cumulative_path);

            // Try to get a meaningful title
            $title = ucwords(str_replace(['-', '_'], ' ', $part));

            $breadcrumbs[] = [
                'title' => $title,
                'url' => $url,
                'position' => $position++,
                'current' => $cumulative_path === $path
            ];
        }

        return $breadcrumbs;
    }

    /**
     * Generate custom breadcrumbs
     *
     * @since 1.0.0
     *
     * @param array $options Breadcrumb options
     * @return array Breadcrumb items
     */
    private function generate_custom_breadcrumbs(array $options): array {
        // Return custom breadcrumbs if provided in options
        return $options['custom_breadcrumbs'] ?? [];
    }

    /**
     * Generate breadcrumb schema markup
     *
     * @since 1.0.0
     *
     * @param array $breadcrumb_items Breadcrumb items
     * @return array Schema markup
     */
    private function generate_breadcrumb_schema(array $breadcrumb_items): array {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => []
        ];

        foreach ($breadcrumb_items as $item) {
            $schema['itemListElement'][] = [
                '@type' => 'ListItem',
                'position' => $item['position'],
                // Plain text, as in SEO_Manager's live trail (#976).
                'name' => \ThinkRank\Core\Seo_Text::normalize_schema_name((string) $item['title']),
                'item' => $item['url']
            ];
        }

        return $schema;
    }

    /**
     * Generate breadcrumb HTML
     *
     * @since 1.0.0
     *
     * @param array $breadcrumb_items Breadcrumb items
     * @param array $settings         Breadcrumb settings
     * @return string HTML output
     */
    private function generate_breadcrumb_html(array $breadcrumb_items, array $settings): string {
        if (empty($breadcrumb_items)) {
            return '';
        }

        $separator = $settings['separator'] ?? '>';
        $html = '<nav class="thinkrank-breadcrumbs" aria-label="Breadcrumb">';
        $html .= '<ol class="breadcrumb-list">';

        foreach ($breadcrumb_items as $item) {
            $html .= '<li class="breadcrumb-item">';

            if (!empty($item['current'])) {
                $html .= '<span class="breadcrumb-current" aria-current="page">' . esc_html($item['title']) . '</span>';
            } else {
                $html .= '<a href="' . esc_url($item['url']) . '">' . esc_html($item['title']) . '</a>';
            }

            if ($item['position'] < count($breadcrumb_items)) {
                $html .= ' <span class="breadcrumb-separator">' . esc_html($separator) . '</span> ';
            }

            $html .= '</li>';
        }

        $html .= '</ol>';
        $html .= '</nav>';

        return $html;
    }

    /**
     * Generate default robots.txt rules
     *
     * @since 1.0.0
     *
     * @param array $settings Robots.txt settings
     * @return array Default rules
     */
    private function generate_default_robots_rules(array $settings): array {
        $rules = [];

        // Full block: when the admin turns off "Allow Search Engines" or enables
        // WordPress's "Discourage search engines" (Settings → Reading, stored as
        // blog_public=0), serve a robots.txt that disallows everything rather
        // than the default per-path rules — otherwise the toggle has no effect.
        $allow_search = $settings['allow_search_engines'] ?? true;
        if (empty($allow_search) || !get_option('blog_public')) {
            $rules[] = ['directive' => 'user_agent', 'value' => '*'];
            $rules[] = ['directive' => 'disallow', 'value' => '/'];
            return $rules;
        }

        // Default user agent rule
        $rules[] = [
            'directive' => 'user_agent',
            'value' => '*'
        ];

        // WordPress core disallows.
        //
        // Deliberately minimal, matching Yoast/Rank Math defaults. We do NOT
        // block /wp-includes/, /wp-content/plugins/, or /wp-content/themes/:
        // those paths serve the CSS and JS Google must fetch to render pages,
        // and blocking them causes "blocked resource" warnings and can hurt
        // rankings. /wp-json/ is left crawlable for the same reason (embeds,
        // oEmbed, structured previews). Only wp-admin (bar admin-ajax) and the
        // handful of non-content endpoints below are disallowed.
        $default_disallows = [
            '/wp-admin/',
            '/xmlrpc.php',
            '/readme.html',
            '/license.txt',
        ];

        // WooCommerce: keep add-to-cart query URLs out of the crawl, as they
        // are session URLs that duplicate the product page.
        //
        // The cart, checkout and account pages are only disallowed when
        // WooCommerce does not already serve them noindex. A crawler that is
        // disallowed never reads the noindex, so the URL can still be indexed
        // from links, and the Robots.txt screen rightly warned about
        // ThinkRank's own defaults on every WooCommerce site (#1917). Where a
        // site unhooked WooCommerce's noindex, the Disallow lines stay.
        if (class_exists('WooCommerce')) {
            $noindexed = Indexability::woocommerce_noindex_page_ids();
            $wc_pages  = [
                'cart'      => '/cart/',
                'checkout'  => '/checkout/',
                'myaccount' => '/my-account/',
            ];

            foreach ($wc_pages as $page => $path) {
                $page_id = function_exists('wc_get_page_id') ? (int) wc_get_page_id($page) : 0;

                if ($page_id <= 0 || !in_array($page_id, $noindexed, true)) {
                    $default_disallows[] = $path;
                }
            }

            $default_disallows[] = '/*add-to-cart=*';
        }

        foreach ($default_disallows as $disallow) {
            $rules[] = [
                'directive' => 'disallow',
                'value' => $disallow
            ];
        }

        // Allow specific files
        $default_allows = [
            '/wp-admin/admin-ajax.php',
            '/wp-content/uploads/'
        ];

        foreach ($default_allows as $allow) {
            $rules[] = [
                'directive' => 'allow',
                'value' => $allow
            ];
        }

        // Add sitemap URLs from sitemap settings (auto-sync)
        $sitemap_urls = $this->get_sitemap_urls_for_robots();

        foreach ($sitemap_urls as $sitemap_url) {
            if (!empty($sitemap_url)) {
                $rules[] = [
                    'directive' => 'sitemap',
                    'value' => $sitemap_url
                ];
            }
        }

        // Add crawl delay if specified
        if (!empty($settings['crawl_delay'])) {
            $rules[] = [
                'directive' => 'crawl_delay',
                'value' => (int) $settings['crawl_delay']
            ];
        }

        return $rules;
    }

    /**
     * The sitemap URLs this install advertises in robots.txt.
     *
     * The same list the managed robots.txt writes, for the path where
     * ThinkRank does not own the robots.txt body but still has to name its
     * sitemap there (#1323).
     *
     * @since 2.18.1
     * @return string[]
     */
    public function get_advertised_sitemap_urls(): array {
        return $this->get_sitemap_urls_for_robots();
    }

    /**
     * Get sitemap URLs from sitemap settings for robots.txt integration
     *
     * @since 1.0.0
     * @return array Array of sitemap URLs
     */
    private function get_sitemap_urls_for_robots(): array {
        // One wrapper over every return path below, including the #104 extras.
        // The Sitemap: line is the only absolute URL of ours in robots.txt and
        // the one a crawler follows to find everything else, so it has to carry
        // the site's scheme preference (#638). Applied here rather than where
        // the body is assembled, because that path also renders a robots.txt a
        // site owner typed themselves, and their text is not ours to rewrite.
        return array_map(
            static function (string $url): string {
                return Url_Scheme::apply($url);
            },
            $this->drop_dead_core_sitemap_url($this->collect_sitemap_urls_for_robots())
        );
    }

    /**
     * Drop core's `/wp-sitemap.xml` while nothing answers it.
     *
     * The "WordPress Core" preset publishes ThinkRank's own sitemap at core's
     * URL, so the URL alone says nothing about who serves it. Two things can:
     * core, while `wp_sitemaps_enabled` holds, and ThinkRank, once it actually
     * publishes the document. With core switched off (by another plugin or a
     * snippet) and ThinkRank's static file not yet written, the URL 404s and
     * robots.txt was still pointing crawlers at it (#969).
     *
     * Only this URL is checked. Every other configured path is ThinkRank's
     * alone, and a static file missing for one of those leaves core switched
     * on, whose /sitemap.xml route still answers.
     *
     * @since 2.17.1
     * @param string[] $urls Sitemap URLs about to be advertised.
     * @return string[]
     */
    private function drop_dead_core_sitemap_url(array $urls): array {
        // Core's own filter, read exactly as WP_Sitemaps::sitemaps_enabled() reads it.
        if (apply_filters('wp_sitemaps_enabled', (bool) get_option('blog_public'))) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, read not invoked as ours.
            return $urls;
        }

        $generator = null;

        foreach ($urls as $i => $url) {
            if ('wp-sitemap.xml' !== basename((string) wp_parse_url($url, PHP_URL_PATH))) {
                continue;
            }

            try {
                $generator = $generator ?? new \ThinkRank\SEO\Sitemap_Generator(false);
                $served    = $generator->serves_document('wp-sitemap.xml');
            } catch (\Exception $e) {
                // Unreadable settings: keep the line rather than drop a sitemap
                // that may well be live on the strength of a failed read.
                $served = true;
            }

            if (!$served) {
                unset($urls[$i]);
            }
        }

        return array_values($urls);
    }

    /**
     * The sitemap URLs robots.txt advertises, before the scheme preference.
     *
     * @since 1.0.0
     * @return array Array of sitemap URLs
     */
    private function collect_sitemap_urls_for_robots(): array {
        try {
            // Get sitemap settings
            $sitemap_generator = new \ThinkRank\SEO\Sitemap_Generator();
            $sitemap_settings = $sitemap_generator->get_settings('site');

            // If sitemap is disabled, return default
            if (empty($sitemap_settings['enabled'])) {
                return [home_url('/sitemap.xml')];
            }

            $sitemap_urls = [];
            $site_url = home_url();

            // Extract enabled sitemap URLs. When the index is enabled it is the
            // only entry worth advertising: every child sitemap is already
            // listed inside it, so naming them again in robots.txt is pure
            // redundancy and drifts out of date as soon as a post type is added.
            $index_url = '';
            if (!empty($sitemap_settings['sitemap_urls']) && is_array($sitemap_settings['sitemap_urls'])) {
                foreach ($sitemap_settings['sitemap_urls'] as $sitemap) {
                    if (empty($sitemap['enabled']) || empty($sitemap['url'])) {
                        continue;
                    }

                    if (($sitemap['type'] ?? '') === 'index') {
                        $index_url = $site_url . $sitemap['url'];
                        continue;
                    }

                    $sitemap_urls[] = $site_url . $sitemap['url'];
                }
            }

            if ($index_url !== '') {
                // The index covers the children and, on a segmented install,
                // the local business sitemap too.
                //
                // It does not cover a sitemap contributed through
                // `thinkrank_additional_sitemaps`: the index is built by this
                // plugin's own generator and never lists them. Returning the
                // index alone therefore left a contributed sitemap with no
                // discovery path at all — absent from robots.txt and absent
                // from the index — so Pro's News sitemap was unreachable on any
                // install with the index enabled, which is the default (#835).
                $contributed = [];

                foreach (\ThinkRank\SEO\Sitemap_Generator::additional_sitemaps() as $path) {
                    $url = home_url($path);

                    if ($url !== $index_url && !in_array($url, $contributed, true)) {
                        $contributed[] = $url;
                    }
                }

                return array_merge([$index_url], $contributed);
            }

            // Fallback to default if no URLs found
            if (empty($sitemap_urls)) {
                $sitemap_urls[] = home_url('/sitemap.xml');
            }

            // No index on this install, so anything not already listed above has
            // no other discovery path — advertise it directly. The local
            // business sitemap and the sitemaps other plugins register both land
            // here for the same reason, so they go through one list (#104).
            $extra = [];

            // Not a file test. Under dynamic delivery the local sitemap is
            // served from PHP and no file is ever written, so file_exists()
            // silently dropped a sitemap the site really does publish (#752).
            // On static sites the file is still what proves it, so both count.
            //
            // Turned off in the XML Sitemap settings, it is not advertised at
            // all (#1821): a file left at that name is either ours and removed
            // on the next regeneration, or another plugin's that this site no
            // longer uses ThinkRank to publish.
            $local_sitemap_enabled   = \ThinkRank\SEO\Sitemap_Generator::local_sitemap_enabled($sitemap_settings);
            $local_sitemap_published = $local_sitemap_enabled && file_exists(ABSPATH . 'local-sitemap.xml');

            if ($local_sitemap_enabled && !$local_sitemap_published && class_exists('ThinkRank\\SEO\\Sitemap_Generator')) {
                $generator = new \ThinkRank\SEO\Sitemap_Generator(false);

                $local_sitemap_published = 'dynamic' === $generator->resolve_delivery_mode()
                    && $generator->publishes_local_sitemap();
            }

            if ($local_sitemap_published) {
                $extra[] = '/local-sitemap.xml';
            }

            foreach (\ThinkRank\SEO\Sitemap_Generator::additional_sitemaps() as $path) {
                $extra[] = $path;
            }

            foreach ($extra as $path) {
                $url = home_url($path);
                if (!in_array($url, $sitemap_urls, true)) {
                    $sitemap_urls[] = $url;
                }
            }

            return $sitemap_urls;
        } catch (\Exception $e) {
            // Fallback to default on error
            return [home_url('/sitemap.xml')];
        }
    }

    /**
     * Validate robots.txt rules
     *
     * @since 1.0.0
     *
     * @param array $rules Rules to validate
     * @return array Validation results
     */
    private function validate_robots_rules(array $rules): array {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
            'suggestions' => []
        ];

        $has_user_agent = false;

        foreach ($rules as $rule) {
            $directive = $rule['directive'] ?? '';
            $value = $rule['value'] ?? '';

            // Check if directive is valid
            if (!isset($this->robots_directives[$directive])) {
                $validation['errors'][] = "Unknown robots.txt directive: {$directive}";
                $validation['valid'] = false;
                continue;
            }

            // Check for required user-agent
            if ($directive === 'user_agent') {
                $has_user_agent = true;
            }

            // Validate directive-specific rules
            switch ($directive) {
                case 'disallow':
                case 'allow':
                    if (!str_starts_with($value, '/')) {
                        $validation['warnings'][] = "Path '{$value}' should start with '/'";
                    }
                    break;
                case 'sitemap':
                    // Url_Validator, not the raw PHP filter: on a site with an
                    // internationalised domain the site's own sitemap URL is
                    // non-ASCII and the raw filter refused it.
                    if (!\ThinkRank\Core\Url_Validator::is_valid($value)) {
                        $validation['errors'][] = "Invalid sitemap URL: {$value}";
                        $validation['valid'] = false;
                    }
                    break;
                case 'crawl_delay':
                    if (!is_numeric($value) || $value < 0) {
                        $validation['errors'][] = "Crawl delay must be a positive number";
                        $validation['valid'] = false;
                    }
                    break;
            }
        }

        if (!$has_user_agent) {
            $validation['errors'][] = 'robots.txt must include at least one User-agent directive';
            $validation['valid'] = false;
        }

        return $validation;
    }

    /**
     * Build robots.txt content from rules
     *
     * @since 1.0.0
     *
     * @param array $rules Robots.txt rules
     * @return string Robots.txt content
     */
    private function build_robots_txt_content(array $rules): string {
        // Body only — no header. The "# generated by ThinkRank SEO" + timestamp
        // block is added at render time (see robots_txt_header), so it never
        // gets baked into the stored/editable content and can't show a stale
        // timestamp on every update.
        $content = '';

        $current_user_agent = '';
        $sitemap_started = false;

        foreach ($rules as $rule) {
            $directive = $rule['directive'] ?? '';
            $value = $rule['value'] ?? '';

            switch ($directive) {
                case 'user_agent':
                    if ($current_user_agent !== $value) {
                        $content .= "\nUser-agent: {$value}\n";
                        $current_user_agent = $value;
                    }
                    break;
                case 'disallow':
                    $content .= "Disallow: {$value}\n";
                    break;
                case 'allow':
                    $content .= "Allow: {$value}\n";
                    break;
                case 'crawl_delay':
                    $content .= "Crawl-delay: {$value}\n";
                    break;
                case 'sitemap':
                    // One blank line separates the Sitemap block from the
                    // preceding group, and none appear inside it. A blank line
                    // terminates a record in the robots.txt grammar, so putting
                    // one between every directive was invalid formatting.
                    if (!$sitemap_started) {
                        $content .= "\n";
                        $sitemap_started = true;
                    }
                    $content .= "Sitemap: {$value}\n";
                    break;
            }
        }

        return ltrim($content, "\n");
    }

    /**
     * Parse a robots.txt body back into the {directive, value} rule shape.
     *
     * generate_robots_txt() returns `rules` alongside `content`, but callers
     * replace `content` with the body actually being served (a stored override
     * or a physical file). The generated rules then described something the
     * response no longer contained. Re-deriving them from the served body keeps
     * the two halves of the payload describing the same document.
     *
     * @since 2.0.1
     *
     * @param string $content Robots.txt body (header optional).
     * @return array<int, array{directive: string, value: string}> Parsed rules.
     */
    public function parse_robots_txt_rules(string $content): array {
        $map = [
            'user-agent'  => 'user_agent',
            'disallow'    => 'disallow',
            'allow'       => 'allow',
            'crawl-delay' => 'crawl_delay',
            'sitemap'     => 'sitemap',
        ];

        $rules = [];

        foreach (preg_split('/\r\n|\r|\n/', $this->strip_robots_header($content)) as $line) {
            $line = trim($line);

            // Blank lines separate groups and `#` starts a comment; neither is
            // a rule.
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = explode(':', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $field = strtolower(trim($parts[0]));
            if (!isset($map[$field])) {
                continue;
            }

            $rules[] = [
                'directive' => $map[$field],
                // Sitemap values are absolute URLs and contain the `:` the
                // limited explode above deliberately preserved.
                'value' => trim($parts[1]),
            ];
        }

        return $rules;
    }

    /**
     * Opening fence of the machine-owned AI crawler region.
     *
     * @since 2.5.0
     * @var string
     */
    public const AI_BLOCK_BEGIN = '# BEGIN ThinkRank AI crawlers';

    /**
     * Closing fence of the machine-owned AI crawler region.
     *
     * @since 2.5.0
     * @var string
     */
    public const AI_BLOCK_END = '# END ThinkRank AI crawlers';

    /**
     * Render the fenced AI crawler region for the current settings.
     *
     * One `User-agent:` / `Disallow: /` record per blocked crawler. Allowed
     * crawlers emit nothing at all: `Disallow:` with an empty value is the
     * robots.txt way of saying "allow everything", but writing eighteen such
     * records to say what silence already says would triple the file and
     * invite the reading that an unlisted crawler is therefore refused.
     *
     * @since 2.5.0
     *
     * @param array $settings Site settings.
     * @return string Fenced block, newline-terminated, or '' when nothing is blocked.
     */
    private function build_ai_crawler_block(array $settings): string {
        $blocked = AI_Crawlers::blocked_slugs($settings['ai_crawler_rules'] ?? []);

        if (empty($blocked)) {
            return '';
        }

        $agents = AI_Crawlers::all();

        $lines = [
            self::AI_BLOCK_BEGIN,
            '# Managed by ThinkRank — edits between these lines are overwritten.',
        ];

        foreach ($blocked as $slug) {
            $lines[] = '';
            $lines[] = 'User-agent: ' . $agents[$slug]['token'];
            $lines[] = 'Disallow: /';
        }

        $lines[] = self::AI_BLOCK_END;

        return implode("\n", $lines) . "\n";
    }

    /**
     * Remove the fenced AI crawler region from a robots.txt body.
     *
     * Tolerates a missing closing fence rather than leaving the rest of the
     * file swallowed: a truncated write, or someone deleting the END line by
     * hand, would otherwise make every subsequent read drop everything below
     * the opening fence.
     *
     * @since 2.5.0
     *
     * @param string $body Robots.txt body.
     * @return string Body with the region removed.
     */
    public function strip_ai_crawler_block(string $body): string {
        if (false === strpos($body, self::AI_BLOCK_BEGIN)) {
            return $body;
        }

        $pattern = '/\R*' . preg_quote(self::AI_BLOCK_BEGIN, '/')
            . '.*?(?:' . preg_quote(self::AI_BLOCK_END, '/') . '|\z)\R*/s';

        return trim((string) preg_replace($pattern, "\n\n", $body, 1));
    }

    /**
     * Put the current AI crawler region into a robots.txt body.
     *
     * Replaces an existing region in place so the block keeps its position in
     * a hand-ordered file, and appends when there is none. Everything outside
     * the fences is returned untouched — that is the whole point of fencing
     * it, since the body is also a free-text field the user edits.
     *
     * @since 2.5.0
     *
     * @param string $body     Robots.txt body (fences optional).
     * @param array  $settings Site settings.
     * @return string Body carrying the current region.
     */
    private function apply_ai_crawler_block(string $body, array $settings): string {
        $stripped = $this->strip_ai_crawler_block($body);
        $block    = $this->build_ai_crawler_block($settings);

        if ('' === $block) {
            return $stripped;
        }

        if ('' === trim($stripped)) {
            return trim($block);
        }

        return rtrim($stripped) . "\n\n" . trim($block);
    }

    /**
     * The auto-generated header prepended to the served robots.txt.
     *
     * Kept separate from the body so it is only ever added at render time with
     * a fresh timestamp, never stored or shown in the editable textarea.
     *
     * @return string
     */
    private function robots_txt_header(): string {
        return "# Robots.txt generated by ThinkRank SEO\n"
            . "# " . gmdate('Y-m-d H:i:s') . " UTC\n\n";
    }

    /**
     * Strip our auto-generated header from a robots.txt string.
     *
     * Used when surfacing existing content for editing so the header/timestamp
     * doesn't round-trip back into storage.
     *
     * @param string $content Raw robots.txt content.
     * @return string Body without the ThinkRank header.
     */
    private function strip_robots_header(string $content): string {
        $pattern = '/^# Robots\.txt generated by ThinkRank SEO\r?\n# [^\r\n]* UTC\r?\n\r?\n/';
        return trim((string) preg_replace($pattern, '', $content, 1));
    }

    /**
     * The body that should populate the editor for the current site.
     *
     * Prefers what is actually being served: the physical file if one exists
     * (header stripped), otherwise the effective body. This is what the admin
     * screen shows so the textarea is never blank while /robots.txt has content.
     *
     * @return string
     */
    public function get_served_robots_body(): string {
        $settings = $this->get_settings('site');

        // The AI block is stripped from every one of these paths. A physical
        // robots.txt we wrote carries it, and the stored override is whatever
        // the textarea last held — so without this the block round-trips into
        // the editor, gets saved as ordinary body text, and is then appended
        // to a second time on the next render.
        $custom = trim((string) ($settings['robots_txt_content'] ?? ''));
        if ($custom !== '') {
            return $this->strip_ai_crawler_block($this->strip_robots_header($custom));
        }

        $robots_file = ABSPATH . 'robots.txt';
        if (file_exists($robots_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable robots.txt is an expected state answered with an empty string.
            $raw = (string) @file_get_contents($robots_file);
            if ($raw !== '') {
                return $this->strip_ai_crawler_block($this->strip_robots_header($raw));
            }
        }

        return $this->strip_ai_crawler_block(trim($this->generate_robots_txt()['content']));
    }
    private function get_site_identity_data(array $settings): array {
        return [
            'site_name' => $settings['site_name'] ?? get_bloginfo('name'),
            'site_description' => $settings['site_description'] ?? get_bloginfo('description'),
            'tagline' => $settings['tagline'] ?? get_bloginfo('description'),
            'logo_url' => $settings['logo_url'] ?? '',
            'favicon_url' => $settings['favicon_url'] ?? '',
            'apple_touch_icon_url' => $settings['apple_touch_icon_url'] ?? ''
        ];
    }

    /**
     * Optimize individual identity element
     *
     * @since 1.0.0
     *
     * @param string $element Element name
     * @param mixed  $value   Element value
     * @param array  $config  Element configuration
     * @return array Optimization results
     */
    private function optimize_identity_element(string $element, $value, array $config): array {
        $optimization = [
            'optimized_value' => $value,
            'validation' => [
                'valid' => true,
                'errors' => [],
                'warnings' => []
            ],
            'suggestions' => []
        ];

        switch ($config['type']) {
            case 'text':
                $optimization = $this->optimize_text_element($element, $value, $config, $optimization);
                break;
            case 'image':
                $optimization = $this->optimize_image_element($element, $value, $config, $optimization);
                break;
        }

        return $optimization;
    }

    /**
     * Optimize text identity element
     *
     * @since 1.0.0
     *
     * @param string $element      Element name
     * @param string $value        Element value
     * @param array  $config       Element configuration
     * @param array  $optimization Current optimization
     * @return array Updated optimization
     */
    private function optimize_text_element(string $element, string $value, array $config, array $optimization): array {
        if (empty($value) && !empty($config['required'])) {
            $optimization['validation']['errors'][] = "{$element} is required";
            $optimization['validation']['valid'] = false;
        }

        if (!empty($value) && isset($config['max_length'])) {
            // The warning says "characters", so measure and cut in characters:
            // strlen()/substr() fired early on non-Latin values and the
            // suggested replacement was cut mid-character (#687).
            if (mb_strlen($value) > $config['max_length']) {
                $optimization['validation']['warnings'][] = "{$element} exceeds maximum length of {$config['max_length']} characters";
                $optimization['optimized_value'] = \ThinkRank\Core\Seo_Text::trim_to_length($value, (int) $config['max_length']);
            }
        }

        // SEO-specific optimizations
        if ($element === 'site_name' && !empty($value)) {
            // Remove excessive punctuation
            $optimization['optimized_value'] = preg_replace('/[!@#$%^&*()]+/', '', $value);
        }

        return $optimization;
    }

    /**
     * Optimize image identity element
     *
     * @since 1.0.0
     *
     * @param string $element      Element name
     * @param string $value        Element value
     * @param array  $config       Element configuration
     * @param array  $optimization Current optimization
     * @return array Updated optimization
     */
    private function optimize_image_element(string $element, string $value, array $config, array $optimization): array {
        if (empty($value)) {
            if (!empty($config['required'])) {
                $optimization['validation']['errors'][] = "{$element} is required";
                $optimization['validation']['valid'] = false;
            }
            return $optimization;
        }

        // Validate URL
        if (!\ThinkRank\Core\Url_Validator::is_http_url($value)) {
            $optimization['validation']['errors'][] = "{$element} must be an http or https URL";
            $optimization['validation']['valid'] = false;
            return $optimization;
        }

        // Check if it's a local image
        $attachment_id = Attachment_Lookup::id_from_url($value);
        if ($attachment_id) {
            $image_meta = wp_get_attachment_metadata($attachment_id);

            if ($image_meta && isset($image_meta['width'], $image_meta['height'])) {
                // Check recommended size, against the configured file itself
                // rather than the upload it may have been generated from.
                if (isset($config['recommended_size'])) {
                    [$rec_width, $rec_height] = explode('x', $config['recommended_size']);
                    $image_file = Attachment_Lookup::describe($attachment_id, $value);

                    if ($image_file['width'] !== (int) $rec_width || $image_file['height'] !== (int) $rec_height) {
                        $optimization['suggestions'][] = "Consider using {$config['recommended_size']} size for optimal {$element}";
                    }
                }

                // Check file size
                if (isset($config['max_size'])) {
                    $file_path = get_attached_file($attachment_id);
                    if ($file_path && file_exists($file_path)) {
                        $file_size = filesize($file_path);
                        $max_size_bytes = $this->parse_size_string($config['max_size']);

                        if ($file_size > $max_size_bytes) {
                            $optimization['validation']['warnings'][] = "{$element} file size exceeds {$config['max_size']}";
                        }
                    }
                }
            }
        }

        return $optimization;
    }

    /**
     * Parse size string to bytes
     *
     * @since 1.0.0
     *
     * @param string $size_string Size string (e.g., '2MB', '500KB')
     * @return int Size in bytes
     */
    private function parse_size_string(string $size_string): int {
        $size_string = strtoupper(trim($size_string));
        $size = (int) $size_string;

        if (strpos($size_string, 'KB') !== false) {
            return $size * 1024;
        } elseif (strpos($size_string, 'MB') !== false) {
            return $size * 1024 * 1024;
        } elseif (strpos($size_string, 'GB') !== false) {
            return $size * 1024 * 1024 * 1024;
        }

        return $size;
    }

    /**
     * Calculate identity optimization score
     *
     * @since 1.0.0
     *
     * @param array $validations Element validations
     * @return int Score (0-100)
     */
    private function calculate_identity_score(array $validations): int {
        $total_score = 0;
        $element_count = 0;

        foreach ($validations as $validation) {
            $element_score = 100;
            $element_score -= count($validation['errors']) * 30;
            $element_score -= count($validation['warnings']) * 15;

            $total_score += max(0, $element_score);
            $element_count++;
        }

        return $element_count > 0 ? (int) round($total_score / $element_count) : 0;
    }

    /**
     * Calculate validation score
     *
     * @since 1.0.0
     *
     * @param array $validation Validation results
     * @return int Score (0-100)
     */
    private function calculate_validation_score(array $validation): int {
        $score = 100;
        $score -= count($validation['errors']) * 20;
        $score -= count($validation['warnings']) * 10;
        $score -= count($validation['suggestions']) * 5;

        return max(0, $score);
    }
}
