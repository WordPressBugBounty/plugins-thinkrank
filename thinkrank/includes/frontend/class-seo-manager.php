<?php

/**
 * Frontend SEO Manager Class
 * 
 * Handles frontend SEO meta tag output and WordPress integration
 * 
 * @package ThinkRank\Frontend
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\Frontend;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Frontend SEO Manager Class
 * 
 * Single Responsibility: Output SEO meta tags and integrate with WordPress SEO
 * 
 * @since 1.0.0
 */
class SEO_Manager {

    /**
     * Current post ID
     *
     * @var int|null
     */
    private ?int $current_post_id = null;

    /**
     * Current post metadata
     *
     * @var array
     */
    private array $current_metadata = [];

    /**
     * Term ID of the archive being rendered, when the request is a term archive.
     *
     * @since 2.0.1
     * @var int|null
     */
    private ?int $current_term_id = null;

    /**
     * Site Identity Manager instance
     *
     * @var \ThinkRank\SEO\Site_Identity_Manager|null
     */
    private ?\ThinkRank\SEO\Site_Identity_Manager $site_identity_manager = null;

    /**
     * Resolved icon URLs, keyed by "<md5 of configured URL>:<size>".
     *
     * wp_site_icon() renders four tags per page and each one resolves the same
     * setting, so without this the lookup is four rounds of
     * attachment_url_to_postid() — an uncached postmeta query apiece — for one
     * answer. Loaded from, and persisted to, a transient: this filter runs in
     * wp_head on every FRONT-END request, and the mapping only changes when the
     * icon setting does.
     *
     * @var array<string, string>|null Null until loaded.
     */
    private ?array $icon_urls = null;

    /**
     * Whether $icon_urls gained an entry that is not in the transient yet.
     *
     * @var bool
     */
    private bool $icon_urls_dirty = false;

    /**
     * Social Meta Manager instance
     *
     * @var \ThinkRank\SEO\Social_Meta_Manager|null
     */
    private ?\ThinkRank\SEO\Social_Meta_Manager $social_manager = null;

    /**
     * Schema Management System instance
     *
     * @var \ThinkRank\SEO\Schema_Management_System|null
     */
    private ?\ThinkRank\SEO\Schema_Management_System $schema_manager = null;

    /**
     * Global SEO Schema Output instance
     *
     * @var Global_SEO_Schema_Output|null
     */
    private ?Global_SEO_Schema_Output $global_seo_schema = null;

    /**
     * Site identity data cache
     *
     * @var array|null
     */
    private ?array $site_identity_data = null;

    /**
     * How many Bricks render_data calls are open right now.
     *
     * Bricks renders a template element, or a Post Content element for a
     * Bricks-built post, by calling render_data again from inside the outer
     * render. Each nested call fires render_data for itself and its HTML then
     * becomes part of the parent's, so only the outermost call is rewritten.
     *
     * @var int
     */
    private int $bricks_render_depth = 0;

    /**
     * Last id handed to a the_content result marked inside a Bricks render.
     *
     * @see SEO_Manager::mark_bricks_nested_content()
     *
     * @var int
     */
    private int $bricks_done_marks = 0;

    /**
     * Image SEO Manager instance
     *
     * @var \ThinkRank\SEO\Image_SEO_Manager|null
     */
    private ?\ThinkRank\SEO\Image_SEO_Manager $image_seo_manager = null;

    /**
     * External Links Manager instance
     *
     * @since 2.5.0
     * @var \ThinkRank\SEO\External_Links_Manager|null
     */
    private ?\ThinkRank\SEO\External_Links_Manager $external_links_manager = null;

    /**
     * Current page context
     *
     * @var string
     */
    private string $current_context = 'site';

    /**
     * Whether the opening "Search Engine Optimization by ThinkRank" comment has
     * already been printed for this request.
     *
     * Shared across the request rather than kept as a local `static` inside the
     * emitter, because the closing comment is printed from a different method
     * (and the opening one can also come from Author_Archives_Manager). Without
     * that, output_closing_comment() decided on its own always-false local
     * static and emitted an orphan `<!-- /ThinkRank SEO -->` on every page whose
     * meta description was empty.
     *
     * @since 2.0.1
     * @var bool
     */
    private static bool $opening_comment_output = false;

    /**
     * Memoised "should core's sitemap be disabled" flag. Null until resolved.
     *
     * @var bool|null
     */
    private ?bool $thinkrank_sitemap_enabled = null;

    /**
     * Memoised public URL of the sitemap ThinkRank publishes. Empty until
     * should_disable_core_sitemap() has resolved, and while it resolves false.
     *
     * @var string
     */
    private string $thinkrank_sitemap_url = '';

    /**
     * Initialize SEO manager
     *
     * @return void
     */
    public function init(): void {
        // Initialize Site Identity Manager
        $this->initialize_site_identity_manager();

        // Initialize Social Meta Manager
        $this->initialize_social_meta_manager();

        // Initialize Schema Manager for enhanced schema output
        $this->initialize_schema_manager();

        // Initialize Global SEO Schema Output
        $this->initialize_global_seo_schema();

        // Initialize Image SEO Manager
        $this->initialize_image_seo_manager();

        // Initialize External Links Manager (rel=nofollow / target=_blank)
        $this->initialize_external_links_manager();

        // Initialize current post and context data first
        add_action('wp', [$this, 'initialize_current_context']);

        // ...then let it be corrected if the request turns into a 404 later.
        // Late, so every set_404() on this hook has already run; still well
        // before wp_head, which the template fires.
        add_action('template_redirect', [$this, 'recheck_404_context'], 999);

        // Themes that rebuild the title on a later priority would replace ours;
        // once the context is known, take those filters off (#1742).
        add_action('wp', [$this, 'release_theme_document_title'], 20);

        // Use HIGH PRIORITY hooks to override other SEO plugins
        // Priority 1-5 ensures ThinkRank runs before other SEO plugins

        // Override WordPress title with HIGH priority
        add_filter('pre_get_document_title', [$this, 'override_document_title'], 1);
        add_filter('wp_title', [$this, 'override_wp_title'], 1, 2);

        // Remove WordPress core's robots output so ours isn't duplicated.
        // Core registers wp_robots() on wp_head at priority 1; without this the
        // page would emit two <meta name="robots"> tags (core's + ThinkRank's).
        // The priority MUST match core's (1) or remove_action is a no-op.
        //
        // Exception: when "Discourage search engines" is enabled (blog_public=0),
        // leave core's wp_robots in place so it emits the native noindex directive,
        // and ThinkRank suppresses its own robots tag (see output_seo_meta_tags).
        if (get_option('blog_public')) {
            remove_action('wp_head', 'wp_robots', 1);
        }

        // Output meta tags with HIGH priority
        add_action('wp_head', [$this, 'output_meta_description'], 1);
        add_action('wp_head', [$this, 'output_seo_meta_tags'], 2);
        add_action('wp_head', [$this, 'output_open_graph_tags'], 3);
        add_action('wp_head', [$this, 'output_twitter_card_tags'], 4);
        add_action('wp_head', [$this, 'output_platform_meta_tags'], 5);

        // Remove WordPress core's canonical output so ours isn't duplicated.
        // Core registers rel_canonical() on wp_head at priority 10; without this
        // the page would emit two <link rel="canonical"> tags on singular views.
        remove_action('wp_head', 'rel_canonical');
        add_action('wp_head', [$this, 'output_canonical_url'], 6);

        // Silence the Bricks theme's own SEO + Open Graph output so a Bricks
        // site doesn't ship two of every tag. Bricks is a THEME, so it loads
        // after plugins: at this point BRICKS_VERSION is not yet defined and a
        // `defined()` guard here would always be false. Registering the filters
        // unconditionally is correct and free — the hooks only ever fire from
        // inside Bricks itself (#257). This mirrors the core rel_canonical and
        // wp_robots removals above: one producer per tag.
        add_filter('bricks/frontend/disable_seo', '__return_true');
        add_filter('bricks/frontend/disable_opengraph', '__return_true');

        // Add Site Identity specific outputs
        add_action('wp_head', [$this, 'output_site_schema_markup'], 7);
        add_action('wp_head', [$this, 'output_breadcrumb_schema'], 8);
        // Late enough that Global_SEO_Schema_Output (priority 15) has registered.
        add_action('wp_head', [$this, 'output_schema_graph'], 20);
        // Tell the graph it has a renderer, so a body producer asking whether
        // its FAQ was absorbed can trigger collection itself when a block theme
        // renders the post content ahead of wp_head.
        Schema_Graph::instance()->schedule_render();

        // Add closing comment (runs last)
        add_action('wp_head', [$this, 'output_closing_comment'], 99);

        // Add breadcrumb display hook
        add_action('thinkrank_breadcrumbs', [$this, 'display_breadcrumbs']);

        // Breadcrumb shortcode for use inside post/page content
        add_shortcode('thinkrank_breadcrumbs', [$this, 'breadcrumbs_shortcode']);

        // Kadence's own breadcrumb engine offers Rank Math, Yoast and SEOPress
        // but not ThinkRank, so its trail disagreed with our BreadcrumbList.
        // The filter only fires inside the Kadence theme (#1439).
        add_filter('kadence_breadcrumb_html', [$this, 'kadence_breadcrumb_html']);

        // Hero section (Site Identity → Hero & Branding): theme action hook +
        // shortcode so the configured hero title/subtitle/CTA/background render.
        add_action('thinkrank_hero', [$this, 'display_hero']);
        add_shortcode('thinkrank_hero', [$this, 'hero_shortcode']);

        // Add robots.txt filter hook
        add_filter('robots_txt', [$this, 'filter_robots_txt'], 10, 2);

        // Serve /llms.txt from PHP when the request reaches WordPress. A
        // published llms.txt is a physical file, so the web server normally
        // answers it — with `text/plain` and no charset, which renders UTF-8
        // content as mojibake. This route (plus the .htaccess block written by
        // LLMs_Txt_Manager for the static file) guarantees an explicit UTF-8
        // charset. Priority 8 keeps it ahead of redirect_canonical().
        add_action('template_redirect', [$this, 'maybe_serve_llms_txt'], 8);

        // Serve the sitemap from PHP on sites whose web root cannot be written.
        // ThinkRank publishes sitemaps as real files, so where that is possible
        // the web server answers first and this never runs; where it is not,
        // this is the only thing that answers at all, and without it the
        // feature was simply unavailable (#752). Same priority 8, and for the
        // same reason: ahead of redirect_canonical().
        add_action('template_redirect', [$this, 'maybe_serve_sitemap'], 8);

        // Take WordPress core's own sitemap offline while ThinkRank's is active.
        // Two sitemap indexes on one site is a crawl conflict: core keeps
        // /wp-sitemap.xml served and injects its own "Sitemap:" line into
        // robots.txt (WP_Sitemaps::add_robots, priority 0). Until now that line
        // only disappeared as a side effect of filter_robots_txt() replacing the
        // whole filter output, which does not happen when robots.txt management
        // is off, when Site Identity is disabled, or when another SEO plugin
        // claims the filter first — and it never took /wp-sitemap.xml itself
        // offline, so crawlers could still find and follow the duplicate index.
        add_filter('wp_sitemaps_enabled', [$this, 'filter_wp_sitemaps_enabled']);

        // …and point the URLs core owned at our sitemap, rather than letting
        // them dead-end. Disabling core's sitemap does not unhook the two core
        // paths that route /sitemap.xml: WP_Rewrite::rewrite_rules() adds the
        // `sitemap\.xml` rule unconditionally, and redirect_canonical() 301s any
        // request carrying the `sitemap` query var to /wp-sitemap.xml without
        // consulting wp_sitemaps_enabled — which then 404s. Runs before both
        // redirect_canonical() and WP_Sitemaps::render_sitemaps() (priority 10),
        // and after a Pro redirect rule (priority 1) so a user-defined redirect
        // for these URLs still wins.
        add_action('template_redirect', [$this, 'redirect_core_sitemap_requests'], 9);

        // A migrated plugin's own sitemap names (Squirrly's sitemap-posts.xml
        // and friends) still requested by crawlers: send the ones that would
        // 404 to ThinkRank's sitemap (#1756). Same slot as the core redirect,
        // so a Pro redirect rule for one of them still wins.
        add_action('template_redirect', [$this, 'redirect_legacy_sitemap_requests'], 9);

        // Keep an existing physical robots.txt in step with WordPress's
        // "Discourage search engines" toggle (blog_public). A physical file
        // bypasses core's robots_txt filter, so flipping blog_public after the
        // file was written would otherwise leave the previous crawl policy served
        // until an unrelated robots save. Covers both transitions.
        add_action('update_option_blog_public', [$this, 'on_blog_public_changed'], 10, 0);

        // Serve the Site Identity favicon through core's site-icon pipeline so
        // wp_site_icon() outputs it on the front-end (and previews pick it up)
        add_filter('get_site_icon_url', [$this, 'filter_site_icon_url'], 10, 2);

        // Rewrite outbound anchors (rel=nofollow / target=_blank). Runs at
        // the very end of the_content, after core's formatting AND after the
        // image filter above, so it sees the markup the visitor will get. The
        // stored post_content is never touched — turning the settings off
        // restores the author's markup exactly.
        add_filter('the_content', [$this, 'filter_external_links'], 100000);
        add_filter('the_excerpt', [$this, 'filter_external_links'], 100000);
        add_filter('widget_text_content', [$this, 'filter_external_links'], 100000);

        // Process image SEO in content
        add_filter('the_content', [$this, 'filter_content_images'], 99999);
        add_filter('post_thumbnail_html', [$this, 'filter_content_images'], 11, 2);
        add_filter('woocommerce_single_product_image_thumbnail_html', [$this, 'filter_content_images'], 11);
        // An ACF image a template prints with wp_get_attachment_image() never
        // reaches the_content; its paired ACF alt text is set here (#1869).
        add_filter('wp_get_attachment_image_attributes', [$this, 'filter_attachment_image_alt'], 20, 2);

        // Bricks renders a page's content area through its own element tree
        // and never calls the_content, so neither filter above ever saw a
        // Bricks page: a site-wide nofollow left every outbound link in a
        // Bricks text element bare (#917). render_data is the hook Bricks
        // offers for that rendered HTML. Registered unconditionally for the
        // same reason as the disable_seo filters above: Bricks is a theme and
        // loads after plugins, and the hook only fires from inside Bricks.
        add_filter('bricks/frontend/render_data', [$this, 'filter_bricks_render_data'], 100000, 3);
        add_action('bricks/frontend/before_render_data', [$this, 'enter_bricks_render_data'], 10, 0);
        // After both rewrites above, so the mark wraps HTML they already did.
        add_filter('the_content', [$this, 'mark_bricks_nested_content'], 100001);

        // Persist alt text to the Media Library for newly uploaded images
        // (opt-in). Noted on add_attachment and filled once WordPress has
        // generated the resized images, so an AI fill reads a scaled size
        // rather than the original (#1626). Late, so an image optimizer that
        // shrinks the new files on this filter runs first.
        add_action('add_attachment', [$this, 'maybe_fill_attachment_alt']);
        add_filter('wp_generate_attachment_metadata', [$this, 'fill_attachment_alt_after_metadata'], 99, 3);
        add_action(\ThinkRank\SEO\Image_SEO_Manager::CLIENT_SIZES_HOOK, [$this, 'fill_attachment_alt_after_client_sizes']);
    }

    /**
     * Initialize Site Identity Manager
     *
     * @return void
     */
    private function initialize_site_identity_manager(): void {
        if (!class_exists('ThinkRank\\SEO\\Site_Identity_Manager')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-site-identity-manager.php';
        }

        $this->site_identity_manager = new \ThinkRank\SEO\Site_Identity_Manager();
    }

    /**
     * Initialize Social Meta Manager
     *
     * @return void
     */
    private function initialize_social_meta_manager(): void {
        if (!class_exists('ThinkRank\\SEO\\Social_Meta_Manager')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-social-meta-manager.php';
        }

        $this->social_manager = new \ThinkRank\SEO\Social_Meta_Manager();
    }

    /**
     * Initialize Schema Manager for enhanced schema output
     *
     * @return void
     */
    private function initialize_schema_manager(): void {
        if (!class_exists('ThinkRank\\SEO\\Schema_Management_System')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-schema-management-system.php';
        }

        // Initialize Schema Manager and store reference for integration
        $this->schema_manager = new \ThinkRank\SEO\Schema_Management_System();
    }

    /**
     * Initialize Global SEO Schema Output
     *
     * @return void
     */
    private function initialize_global_seo_schema(): void {
        if (!class_exists('ThinkRank\\Frontend\\Global_SEO_Schema_Output')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/frontend/class-global-seo-schema-output.php';
        }

        // Initialize Global SEO Schema Output and store reference
        $this->global_seo_schema = new Global_SEO_Schema_Output();
        // Let schema reuse the description this class already resolves, so the
        // JSON-LD and the meta/og/twitter tags cannot disagree about what the
        // page is (#766). Passed as a callback rather than a value: schema is
        // built during wp_head, by which point the request context this
        // resolution depends on is set, and it must not be captured earlier.
        $this->global_seo_schema->set_description_resolver(
            fn (): string => (string) $this->get_meta_description()
        );
        $this->global_seo_schema->init();
    }

    /**
     * Initialize Image SEO Manager
     *
     * @return void
     */
    private function initialize_image_seo_manager(): void {
        if (!class_exists('ThinkRank\\SEO\\Image_SEO_Manager')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-image-seo-manager.php';
        }

        $this->image_seo_manager = new \ThinkRank\SEO\Image_SEO_Manager();
    }

    /**
     * Initialize External Links Manager
     *
     * @since 2.5.0
     * @return void
     */
    private function initialize_external_links_manager(): void {
        if (!class_exists('ThinkRank\\SEO\\External_Links_Manager')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-external-links-manager.php';
        }

        $this->external_links_manager = new \ThinkRank\SEO\External_Links_Manager();
    }

    /**
     * Filter rendered content to annotate external links
     *
     * @since 2.5.0
     * @param mixed $content Content to filter; passed through untouched when
     *                        it is not a string.
     * @return mixed Filtered content.
     */
    public function filter_external_links($content) {
        // No return type: a filter value another plugin hands through as null
        // or an object belongs to whoever set it, and coercing it to '' would
        // silently drop their content on the floor.
        if (!is_string($content) || $content === '' || !$this->external_links_manager) {
            return $content;
        }

        // Feeds carry the same markup to a reader we do not control; leave
        // them as authored rather than annotating for a context that has no
        // browser tab to open.
        if (is_feed()) {
            return $content;
        }

        return $this->external_links_manager->process_content($content);
    }

    /**
     * Count a Bricks render_data call as open.
     *
     * Hooked to `bricks/frontend/before_render_data`, which Bricks fires at
     * the start of every render_data call that has elements to render; the
     * matching `bricks/frontend/render_data` filter closes it again.
     *
     * @since 2.15.0
     * @return void
     */
    public function enter_bricks_render_data(): void {
        ++$this->bricks_render_depth;
    }

    /**
     * Apply Image SEO and External Links to a Bricks content area.
     *
     * Same order as on the_content: images (99999), then links (100000).
     * Only the `content` area is touched. Header and footer are site chrome
     * that a classic theme renders outside the_content as well, so rewriting
     * them here would make a Bricks site behave differently from any other.
     *
     * A template nested in the area (or a Post Content element showing a
     * Bricks-built post) fires render_data for itself first, and its HTML is
     * then part of the parent's. Only the outermost call is rewritten, so
     * the final content area is scanned once however deep the nesting goes;
     * a template nested in the header or footer stays chrome with its parent.
     * A Post Content element showing a classic post goes through the_content
     * with that post's own context, and that HTML comes back marked (see
     * mark_bricks_nested_content()). The outer pass cuts the marked parts out
     * before either rewrite runs and puts them back after, so no byte of the
     * area is scanned twice.
     *
     * @since 2.15.0
     *
     * @param mixed $content Rendered element HTML.
     * @param mixed $post    Post the area renders for.
     * @param mixed $area    Bricks area: header, content or footer.
     * @return mixed
     */
    public function filter_bricks_render_data($content, $post = null, $area = 'content') {
        // Close this render before anything else, so the depth stays paired
        // with before_render_data whichever way the call returns.
        $this->bricks_render_depth = max(0, $this->bricks_render_depth - 1);

        if ($this->bricks_render_depth > 0 || !is_string($content) || '' === $content) {
            return $content;
        }

        $done   = [];
        $masked = $this->cut_bricks_done_parts($content, $done);

        // The builder canvas renders through the same path; what the author
        // is editing is not the page a visitor gets.
        if ('content' === $area
            && !(function_exists('bricks_is_builder') && bricks_is_builder())
            && !(function_exists('bricks_is_builder_call') && bricks_is_builder_call())
        ) {
            $masked = $this->filter_content_images($masked, $post instanceof \WP_Post ? (int) $post->ID : null);
            $masked = $this->filter_external_links($masked);
        }

        // Nothing was marked: hand back the rewritten string as is, with no
        // second walk over it.
        if ([] === $done) {
            return $masked;
        }

        return strtr($masked, $done);
    }

    /**
     * Mark the_content HTML rendered inside a Bricks render as already done.
     *
     * A Post Content element showing a classic post calls the_content, which
     * has just run both rewrites with that post's own context (its title for
     * %title%, which a loop item needs). The HTML is then part of the
     * enclosing Bricks area, and the outermost render_data pass would scan
     * all of it again. The mark lets that pass cut it out first.
     *
     * Outside a Bricks render nothing is marked, so a classic theme and the
     * Bricks header and footer get the_content exactly as before. A mark is
     * an HTML comment, and the outermost render_data call always takes it
     * out again, whatever the area.
     *
     * @since 2.15.0
     *
     * @param mixed $content the_content result.
     * @return mixed
     */
    public function mark_bricks_nested_content($content) {
        if ($this->bricks_render_depth < 1 || !is_string($content) || '' === $content) {
            return $content;
        }

        $id = ++$this->bricks_done_marks;

        return '<!--thinkrank-done:' . $id . '-->' . $content . '<!--/thinkrank-done:' . $id . '-->';
    }

    /**
     * Cut the marked parts out of a Bricks area.
     *
     * Each marked part is replaced by its opening mark alone, and $done maps
     * that mark to the part's HTML with every mark inside it removed, ready
     * for strtr() once the rest has been rewritten. Plain strpos() rather
     * than a regex: a lazy match across a long post can hit PCRE's backtrack
     * limit and fail on exactly the pages this is for.
     *
     * @since 2.15.0
     *
     * @param string               $content Rendered Bricks area.
     * @param array<string,string> $done    Filled with mark => original HTML.
     * @return string The area with every marked part cut out.
     */
    private function cut_bricks_done_parts(string $content, array &$done): string {
        $open   = '<!--thinkrank-done:';
        $out    = '';
        $offset = 0;

        while (true) {
            $start = strpos($content, $open, $offset);

            if (false === $start) {
                break;
            }

            $id_end = strpos($content, '-->', $start);

            if (false === $id_end) {
                break;
            }

            $id     = substr($content, $start + strlen($open), $id_end - $start - strlen($open));
            $mark   = $open . $id . '-->';
            $closer = '<!--/thinkrank-done:' . $id . '-->';
            $end    = ctype_digit($id) ? strpos($content, $closer, $id_end) : false;

            // Not one of ours, or never closed: keep it as it stands.
            if (false === $end) {
                $out   .= substr($content, $offset, $id_end + 3 - $offset);
                $offset = $id_end + 3;
                continue;
            }

            $inner = substr($content, $id_end + 3, $end - $id_end - 3);

            // the_content inside the_content leaves its own marks inside.
            if (false !== strpos($inner, '<!--')) {
                $inner = (string) preg_replace('#<!--/?thinkrank-done:\d+-->#', '', $inner);
            }

            $done[$mark] = $inner;
            $out        .= substr($content, $offset, $start - $offset) . $mark;
            $offset      = $end + strlen($closer);
        }

        return $out . substr($content, $offset);
    }

    /**
     * Filter content to inject image SEO attributes
     *
     * the_content, post_thumbnail_html and the WooCommerce gallery filter are
     * public, so an earlier callback can hand over null or another non-string.
     * That is read as '' so it cannot fatal before the body runs (#1455).
     *
     * @since 1.0.0
     * @param mixed $content Content to filter, normally a string.
     * @return string Filtered content
     */
    public function filter_content_images($content, $post_id = null): string {
        $content = is_scalar($content) ? (string) $content : '';

        if (!$this->image_seo_manager) {
            return $content;
        }

        // Ensure post_id is an integer if provided
        if ($post_id !== null && !is_numeric($post_id)) {
            $post_id = null;
        }

        return $this->image_seo_manager->process_content($content, $post_id ? (int) $post_id : null);
    }

    /**
     * Give a template-rendered attachment image its paired ACF alt text.
     *
     * @since 2.28.0
     * @param mixed $attr       Image attributes.
     * @param mixed $attachment Attachment post.
     * @return mixed
     */
    public function filter_attachment_image_alt($attr, $attachment = null) {
        if (!$this->image_seo_manager || !is_array($attr)) {
            return $attr;
        }

        return $this->image_seo_manager->filter_attachment_image_attributes($attr, $attachment);
    }

    /**
     * Persist generated alt text to a freshly uploaded image (opt-in).
     *
     * Delegates to the Image SEO Manager, which no-ops unless the
     * "save alt to media" + "fill on upload" settings are enabled. The
     * attachment is only noted here: the fill runs once its resized images
     * exist (#1626).
     *
     * @since 1.19.1
     * @since 2.22.1 Queues the fill instead of running it.
     * @param int $attachment_id The newly created attachment ID.
     * @return void
     */
    public function maybe_fill_attachment_alt($attachment_id): void {
        if ($this->image_seo_manager && is_numeric($attachment_id)) {
            $this->image_seo_manager->queue_upload_fill((int) $attachment_id);
        }
    }

    /**
     * Run the fill on upload once an attachment's metadata is generated.
     *
     * @since 2.22.1
     *
     * @param mixed  $metadata      Attachment metadata.
     * @param mixed  $attachment_id Attachment ID.
     * @param string $context       `create` or `update`.
     * @return mixed The metadata, unchanged.
     */
    public function fill_attachment_alt_after_metadata($metadata, $attachment_id = 0, $context = 'create') {
        if (!$this->image_seo_manager || !is_numeric($attachment_id)) {
            return $metadata;
        }

        return $this->image_seo_manager->fill_after_metadata($metadata, (int) $attachment_id, (string) $context);
    }

    /**
     * Fill a client-side upload whose sizes never arrived (#1626).
     *
     * @since 2.22.1
     *
     * @param mixed $attachment_id Attachment ID.
     * @return void
     */
    public function fill_attachment_alt_after_client_sizes($attachment_id): void {
        if ($this->image_seo_manager && is_numeric($attachment_id)) {
            $this->image_seo_manager->fill_after_client_sizes((int) $attachment_id);
        }
    }

    /**
     * Initialize current context and post data
     *
     * @return void
     */
    public function initialize_current_context(): void {
        // Determine current context
        $this->current_context = $this->detect_current_context();

        // Initialize post data if singular. Only a post that can actually be
        // loaded counts: a "virtual page" plugin (myRealPage IDX and the like)
        // answers the main query with a stdClass post whose ID is not in the
        // database and forces is_singular(). get_the_ID() still returns that
        // fake ID, but get_permalink() on it is false, and the canonical handed
        // that false to a string-typed helper under strict_types, which fataled
        // the page halfway through wp_head (#981). With no loadable post the
        // request is treated as having no post, so every consumer agrees.
        if (is_singular()) {
            $post_id = get_the_ID();
            if ($post_id && get_post($post_id) instanceof \WP_Post) {
                $this->current_post_id = $post_id;
                $this->current_metadata = $this->get_post_seo_metadata($post_id);
            }
        }

        // Term archives. Category, tag and custom-taxonomy pages store their SEO
        // title and description as term meta — written by the term edit screen
        // (Term_Seo_Fields, #885), by the abilities API and by the
        // Yoast/RankMath/AIOSEO/SEOPress importer — but
        // nothing here ever read them, so the whole title/description cascade
        // fell through to the theme default and no description tag was printed
        // at all. Term robots was fixed for the same reason in 1.31.0 (#290);
        // this is the title and description half (#386).
        //
        // A search filtered to a term (?s=x&product_cat=y) also answers is_tax(),
        // and it is still a search (#1509).
        if (!is_search() && (is_category() || is_tag() || is_tax())) {
            $queried = get_queried_object();
            if ($queried instanceof \WP_Term) {
                $this->current_term_id  = $queried->term_id;
                $this->current_metadata = $this->get_term_seo_metadata($queried->term_id);
            }
        }

        // A static posts page is a page with its own SEO title and meta
        // description, but it is not singular: WordPress answers it as the
        // blog index, so the singular branch above never read them and the
        // page printed the Site Identity homepage values instead. The static
        // front page, a singular view, always honoured its own (#1333).
        //
        // Only the metadata is loaded. current_post_id stays empty because
        // the request is still the blog listing for everything that reads the
        // post id (canonical, schema, breadcrumbs, the content-derived
        // description).
        // The shop page is the same case: WooCommerce answers it as the product
        // archive, so it is not singular and its own values went unread (#1501).
        $shop_page_id = self::shop_page_id();
        if ($shop_page_id > 0) {
            $this->current_metadata = $this->get_post_seo_metadata($shop_page_id);
        }

        if (self::is_static_posts_page()) {
            $posts_page = get_post((int) get_option('page_for_posts'));
            if ($posts_page instanceof \WP_Post) {
                $this->current_metadata = $this->get_post_seo_metadata($posts_page->ID);
            }
        }

        // Load site identity data
        $this->load_site_identity_data();
    }

    /**
     * Drop the request's post identity once it has become a 404.
     *
     * `initialize_current_context()` runs on `wp`, but a request can be turned
     * into a 404 after that: `set_404()` on `template_redirect` is the ordinary
     * way to refuse a URL that did resolve to a real post, and both core and
     * plugins do it — ThinkRank Pro's Markdown for AI refuses an ineligible
     * `.md` URL that way. The snapshot still said `post`/`page` and still held
     * the post id and its metadata, so the error page shipped that post's meta
     * description, focus keywords and — where the social emitters got that far
     * — its og:description and twitter:description, all of which a request that
     * was a 404 from the start never prints (#655).
     *
     * Clearing the snapshot rather than special-casing each emitter is what
     * makes every consumer agree, including the ones that read
     * `$current_metadata` without ever asking what the context is.
     *
     * @since 2.3.1
     *
     * @return void
     */
    public function recheck_404_context(): void {
        if (!is_404() || '404' === $this->current_context) {
            return;
        }

        $this->current_context  = '404';
        $this->current_post_id  = null;
        $this->current_term_id  = null;
        $this->current_metadata = [];
    }

    /**
     * Detect current page context
     *
     * @return string Current context type
     */
    private function detect_current_context(): string {
        // 404 first: a not-found request matches none of the branches below and
        // used to fall through to 'site', which handed crawlers the homepage's
        // social identity for an error page. It gets its own context so the
        // social layer can skip it, matching get_non_singular_canonical_url(),
        // which already suppresses the canonical for 404 and search.
        if (is_404()) {
            return '404';
        }

        if (is_home() || is_front_page()) {
            return 'homepage';
        } elseif (is_single()) {
            return 'post';
        } elseif (is_page()) {
            return 'page';
        } elseif (is_search()) {
            // Ahead of the archives: a search can be filtered to any of them,
            // and answers their conditionals too (#1509).
            return 'search';
        } elseif (is_category()) {
            return 'category';
        } elseif (is_tag()) {
            return 'tag';
        } elseif (is_author()) {
            return 'author';
        } elseif (is_archive()) {
            return 'archive';
        }

        return 'site';
    }

    /**
     * Load site identity data
     *
     * @return void
     */
    private function load_site_identity_data(): void {
        if ($this->site_identity_manager && $this->site_identity_data === null) {
            $this->site_identity_data = $this->site_identity_manager->get_output_data('site', null);
        }
    }

    /**
     * Get SEO metadata for a post
     * 
     * @param int $post_id Post ID
     * @return array SEO metadata
     */
    private function get_post_seo_metadata(int $post_id): array {
        $focus_keywords = \ThinkRank\SEO\Focus_Keywords::get($post_id);

        $title = get_post_meta($post_id, '_thinkrank_seo_title', true);
        $description = get_post_meta($post_id, '_thinkrank_meta_description', true);

        return [
            // Per-post values may contain variable tags (e.g. "%title% %sep%
            // %sitename%") entered in the metabox, so resolve them. Literal
            // values without tags pass through unchanged.
            'title' => $title ? \ThinkRank\SEO\Pattern_Resolver::resolve_value($title, $post_id) : $title,
            'description' => $description ? \ThinkRank\SEO\Pattern_Resolver::resolve_value($description, $post_id) : $description,
            'focus_keyword' => $focus_keywords[0] ?? '',
            'focus_keywords' => $focus_keywords,
            'seo_score' => get_post_meta($post_id, '_thinkrank_seo_score', true),
        ];
    }

    /**
     * Get SEO metadata for a term.
     *
     * Mirrors get_post_seo_metadata(): the stored values may carry variable
     * tags, so they are resolved against the term's own values. Focus keyword
     * and score have no term equivalent on the frontend and stay empty.
     *
     * @since 2.0.1
     *
     * @param int $term_id Term ID.
     * @return array SEO metadata.
     */
    private function get_term_seo_metadata(int $term_id): array {
        $title       = get_term_meta($term_id, '_thinkrank_seo_title', true);
        $description = get_term_meta($term_id, '_thinkrank_meta_description', true);

        return [
            'title' => $title
                ? \ThinkRank\SEO\Pattern_Resolver::resolve_term_value((string) $title, $term_id)
                : '',
            'description' => $description
                ? \ThinkRank\SEO\Pattern_Resolver::resolve_term_value((string) $description, $term_id)
                : '',
            'focus_keyword'  => '',
            'focus_keywords' => [],
            'seo_score'      => '',
        ];
    }

    /**
     * Resolve the effective SEO title for the current request.
     *
     * Same priority chain as override_document_title() — post-specific
     * ThinkRank metadata (resolved _thinkrank_seo_title) > Global SEO
     * template > Site Identity template — without the raw WordPress-title
     * fallback. Returns null when no ThinkRank-managed title applies, letting
     * callers (e.g. the social manager OG fallback) drop to their own default.
     *
     * @return string|null Effective SEO title, or null if none applies.
     */
    private function get_effective_seo_title(): ?string {
        if ($this->has_thinkrank_metadata() && !empty($this->current_metadata['title'])) {
            return $this->current_metadata['title'];
        }

        return $this->generate_context_title();
    }

    /**
     * The title Open Graph and Twitter fall back to when no override is set.
     *
     * The effective SEO title everywhere except author archives, whose
     * <title> is printed by Author_Archives_Manager (a pre_get_document_title
     * filter at priority 15 that replaces this class's). Passing
     * get_effective_seo_title() there gave og:title and twitter:title the Site
     * Identity author title, so the share card and the tab disagreed (#977).
     *
     * @since 2.14.3
     * @return string|null Fallback title, or null if none applies.
     */
    private function get_social_fallback_title(): ?string {
        // The Social Title Template comes before the author archive title, as
        // it does before a post's or term's SEO title. Checked after it, the
        // Author Archives title (never empty while its template is set) always
        // won, so author share cards kept the Site Title the template removes
        // everywhere else (#1807).
        $template_title = $this->get_social_template_title();
        if ('' !== $template_title) {
            return $template_title;
        }

        if (is_author()) {
            $author_title = \ThinkRank\SEO\Author_Archives_Manager::resolve_title((int) get_queried_object_id());
            if ($author_title !== '') {
                return $author_title;
            }
        }

        return $this->get_effective_seo_title();
    }

    /**
     * og:title from the site-wide Social Title Template, or '' (#1807).
     *
     * Without it og:title and twitter:title copied the whole SEO title, so
     * the Site Title appeared twice on every share card: in the title and in
     * og:site_name. The template resolves with the same tokens as the page's
     * own title templates, in this request's context: a post's, a term's, a
     * post type archive's, or the Site Identity placeholders elsewhere.
     *
     * The homepage keeps its own og:title (OG Site Name, then the homepage
     * title), and '' leaves every other page on the SEO title, as before.
     *
     * @since 2.26.2
     * @return string Resolved title, or '' when no template applies.
     */
    private function get_social_template_title(): string {
        if ('homepage' === $this->current_context || !class_exists('ThinkRank\\SEO\\Social_Meta_Manager')) {
            return '';
        }

        $template = \ThinkRank\SEO\Social_Meta_Manager::title_template();
        if ('' === $template) {
            return '';
        }

        if (is_singular() && $this->current_post_id) {
            $title = $this->resolve_global_seo_template($template);
        } elseif (is_category() || is_tag() || is_tax()) {
            $term  = get_queried_object();
            $title = $term instanceof \WP_Term
                ? \ThinkRank\SEO\Pattern_Resolver::resolve_term_value($template, (int) $term->term_id)
                : '';
        } elseif (is_post_type_archive() && !is_search()) {
            $queried   = get_queried_object();
            $post_type = $queried instanceof \WP_Post_Type ? $queried->name : '';
            if ('' === $post_type && function_exists('is_shop') && is_shop()) {
                $post_type = 'product';
            }
            $title = '' !== $post_type
                ? \ThinkRank\SEO\Pattern_Resolver::resolve_post_type_archive_value($template, $post_type)
                : '';
        } else {
            $title = self::process_title_template($template, $this->get_title_placeholders());
        }

        return trim((string) $title);
    }

    /**
     * The description Open Graph and Twitter fall back to when no override is set.
     *
     * Same split as get_social_fallback_title(): on an author archive the meta
     * description comes from Author_Archives_Manager, and get_meta_description()
     * knows nothing about it, so og:description and twitter:description were
     * missing there even while the description tag was printed (#977).
     *
     * @since 2.14.3
     * @return string|null Fallback description, or null if none applies.
     */
    private function get_social_fallback_description(): ?string {
        if (is_author()) {
            $author_description = \ThinkRank\SEO\Author_Archives_Manager::resolve_description((int) get_queried_object_id());
            if ($author_description !== '') {
                return $author_description;
            }
        }

        return $this->get_meta_description();
    }

    /**
     * Override WordPress document title (HIGH PRIORITY)
     * Priority: Post-specific metadata > Global SEO templates > Site Identity templates
     *
     * pre_get_document_title is a public filter, so an earlier callback can
     * hand over null or another non-string. That is read as '' (core does the
     * same) so the string return type cannot fatal on the pass-through (#1437).
     *
     * @param mixed $title Title from earlier callbacks, normally a string.
     * @return string Modified title
     */
    public function override_document_title($title): string {
        $title = is_scalar($title) ? (string) $title : '';

        return $this->resolve_document_title() ?? $title;
    }

    /**
     * The <title> ThinkRank sets for the current request, if it sets one.
     *
     * @since 2.24.1
     * @return string|null The title, or null when the incoming title stands.
     */
    private function resolve_document_title(): ?string {
        // A content type with metas switched off keeps whatever title the theme
        // and WordPress produce (#660).
        if (!$this->metas_enabled()) {
            return null;
        }

        $served = $this->served_override('title');
        if (null !== $served) {
            return self::with_page_suffix($served);
        }

        // First priority: Post-specific ThinkRank metadata
        if ($this->has_thinkrank_metadata() && !empty($this->current_metadata['title'])) {
            return self::with_page_suffix($this->current_metadata['title']);
        }

        // Second priority: Global SEO templates, Third priority: Site Identity templates
        $generated_title = $this->generate_context_title();
        if ($generated_title) {
            return self::with_page_suffix($generated_title);
        }

        return null;
    }

    /**
     * Theme callbacks on pre_get_document_title that discard the incoming title.
     *
     * override_document_title() runs at priority 1, so a later callback that
     * builds its own title from scratch replaces ThinkRank's. Divi and the
     * other Elegant Themes themes do this in ePanel's elegant_titles_filter(),
     * at priority 10: it starts from '' and has no option to switch it off,
     * so the SEO title showed in og:title and the editor but not in <title>
     * (#1742).
     *
     * @since 2.24.1
     * @var string[]
     */
    private const THEME_TITLE_FILTERS = ['elegant_titles_filter'];

    /**
     * Take the theme's title filters off when ThinkRank sets the title.
     *
     * Runs on `wp`, after initialize_current_context(), so it knows whether
     * ThinkRank has a title for this request. Where it has none (metas off for
     * the content type, or nothing to build one from), the theme keeps its
     * title, the same as without ThinkRank.
     *
     * @since 2.24.1
     * @return void
     */
    public function release_theme_document_title(): void {
        $hooked = [];
        foreach (self::THEME_TITLE_FILTERS as $callback) {
            $priority = has_filter('pre_get_document_title', $callback);
            if (false !== $priority) {
                $hooked[$callback] = (int) $priority;
            }
        }

        if ([] === $hooked || null === $this->resolve_document_title()) {
            return;
        }

        foreach ($hooked as $callback => $priority) {
            remove_filter('pre_get_document_title', $callback, $priority);
        }
    }

    /**
     * Append a page indicator to a title on page 2 and beyond.
     *
     * This filter short-circuits pre_get_document_title at priority 1, which
     * drops the " – Page 2" core would otherwise add — so every page of an
     * archive, and every part of a multi-page post, shared one <title> (#397).
     * The templates have no %page% token, so the suffix is added here rather
     * than asking every site to edit its title format.
     *
     * @since 2.0.1
     *
     * @param string $title Resolved title.
     * @return string Title with the page indicator, when there is one.
     */
    /**
     * The archive's subject, without the label WordPress prefixes it with.
     *
     * `get_the_archive_title()` returns "Month: September 2026", "Archives:
     * Recipes", "Category: Uncategorized" — the label is core's, aimed at an
     * archive heading on the page, and it reads badly in a browser tab, an
     * og:title or a search result. Category, tag and author contexts already
     * avoid it by using the raw name; the generic archive context did not, so
     * date, custom-post-type and custom-taxonomy archives carried it (#640).
     *
     * Removed through core's own `get_the_archive_title_prefix` filter rather
     * than by matching the prefix text, because that text is translated and
     * differs per archive type — a string comparison would work in English and
     * silently stop working everywhere else.
     *
     * A site that wants a prefix can put one in its title template, where it is
     * visible and editable, instead of inheriting one it cannot see.
     *
     * @since 2.7.0
     *
     * @return string Archive subject, with markup and the core prefix removed.
     */
    private static function archive_subject(): string {
        $drop_prefix = static function (): string {
            return '';
        };

        add_filter('get_the_archive_title_prefix', $drop_prefix, 99);

        $title = (string) get_the_archive_title();

        remove_filter('get_the_archive_title_prefix', $drop_prefix, 99);

        // The <span> core wraps the subject in survives the prefix filter.
        return trim(wp_strip_all_tags($title));
    }

    /**
     * Remove HTML from a title that is about to be emitted.
     *
     * A title carrying markup is broken twice over, in two different ways, and
     * both were reaching real pages: inside `<title>` the tags render literally,
     * because that element is RCDATA and never parses them; inside `og:title`
     * and `twitter:title` they are attribute-escaped, so the reader sees
     * `&lt;em&gt;` as visible text (#640).
     *
     * Applied at the point of emission rather than at each source, so it covers
     * every branch that can produce a title — post meta, Global SEO templates,
     * Site Identity templates — without each having to remember.
     *
     * Unconditional rather than a setting: there is no title for which markup is
     * the correct output. The filter is the escape hatch for anyone who
     * disagrees, and lets a site keep entities it deliberately encoded.
     *
     * @since 2.7.0
     *
     * @param string $title Title about to be emitted.
     * @return string Title with any markup removed.
     */
    public static function strip_title_tags(string $title): string {
        /**
         * Filter whether HTML is stripped from generated titles.
         *
         * @since 2.7.0
         *
         * @param bool   $strip Whether to strip. Default true.
         * @param string $title The title being emitted.
         */
        if (!apply_filters('thinkrank_strip_title_tags', true, $title)) {
            return $title;
        }

        // Only real markup is removed. wp_strip_all_tags() runs strip_tags(),
        // which reads any "<" as the start of a tag and drops everything after
        // it, so "Why I <3 Dhaka" came out as "Why I" and "2<5 reasons" as
        // "2", separator and site name included (#983). A tag starts with a
        // letter, "/" or "!" (comments, doctype); script and style blocks go
        // with their contents, as they did before.
        $title = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $title);
        $title = (string) preg_replace('@</?[a-zA-Z!][^>]*>@', '', $title);

        // A "<" that survives is text and is returned as text. Callers that
        // print into HTML escape it: og:title and twitter:title go through
        // esc_attr(), and the document title through with_page_suffix().
        // Encoding it here put a literal "&lt;" into the plain-text consumers,
        // the editor's social preview and the term screen's fallback title.
        return trim($title);
    }

    public static function with_page_suffix(string $title): string {
        // The document title is printed unescaped: the pre_get_document_title
        // short-circuit skips the esc_html core applies on its own path. A
        // "<" left in the title is text (#983), so it is encoded here, where
        // it would otherwise reach <title> raw and could open a tag there.
        $title = str_replace('<', '&lt;', self::strip_title_tags($title));

        $page = self::current_page_number();

        if ($page <= 1 || '' === $title) {
            return $title;
        }

        $separator = class_exists('\ThinkRank\SEO\Site_Identity_Manager')
            ? \ThinkRank\SEO\Site_Identity_Manager::get_active_separator_symbol()
            : '|';

        return $title . ' ' . $separator . ' ' . sprintf(
            /* translators: %d: page number. */
            __('Page %d', 'thinkrank'),
            $page
        );
    }

    /**
     * Override WordPress wp_title (HIGH PRIORITY)
     * Priority: Post-specific metadata > Global SEO templates > Site Identity templates
     *
     * wp_title is a public filter, so an earlier callback can hand over null
     * or another non-string. Both arguments are untyped and read as strings
     * here so that cannot fatal (#1437).
     *
     * @param mixed $title Title from earlier callbacks, normally a string.
     * @param mixed $sep   Title separator.
     * @return string Modified title
     */
    public function override_wp_title($title, $sep = ''): string {
        $title = is_scalar($title) ? (string) $title : '';
        $sep   = is_scalar($sep) ? (string) $sep : '';

        if (!$this->metas_enabled()) {
            return $title;
        }

        $served = $this->served_override('title');
        if (null !== $served) {
            return self::with_page_suffix($served . ($sep ? " $sep " : ' | ') . get_bloginfo('name'));
        }

        // First priority: Post-specific ThinkRank metadata
        if ($this->has_thinkrank_metadata() && !empty($this->current_metadata['title'])) {
            $site_name = \ThinkRank\SEO\Site_Identity_Manager::site_name();
            return self::with_page_suffix(
                $this->current_metadata['title'] . ($sep ? " $sep " : ' | ') . $site_name
            );
        }

        // Second priority: Global SEO templates, Third priority: Site Identity templates
        $generated_title = $this->generate_context_title();
        if ($generated_title) {
            return self::with_page_suffix($generated_title);
        }

        return $title;
    }

    /**
     * What to print as this page's `<title>` or meta description instead of
     * its stored value, if anything.
     *
     * Deliberately narrow: the stored SEO fields are not touched, and nothing
     * built from them — Open Graph, Twitter cards, schema, breadcrumbs,
     * oEmbed — sees the override. Title Experiments use it to serve a variant
     * to search engines while the page keeps everything else (#719).
     *
     * @since 2.22.0
     *
     * @param string $field `title` or `description`.
     * @return string|null The override, or null to print the stored value.
     */
    private function served_override(string $field): ?string {
        if (!is_singular()) {
            return null;
        }

        /**
         * Filter the document title / meta description served for one
         * singular page. Return a non-empty string to override it, or null.
         *
         * Hooks: `thinkrank_served_title`, `thinkrank_served_description`.
         *
         * @since 2.22.0
         *
         * @param string|null $value   Override, null by default.
         * @param int         $post_id The page being served.
         */
        $value = apply_filters('thinkrank_served_' . $field, null, (int) get_queried_object_id());

        return is_string($value) && '' !== trim($value) ? $value : null;
    }

    /**
     * Whether ThinkRank owns the title and meta description for this request.
     *
     * Metas are on site-wide by default; the per-content-type matrix can switch
     * them off for one content type, in which case ThinkRank stops overriding
     * the document title and prints no meta description (#660).
     *
     * @since 2.5.0
     * @return bool
     */
    private function metas_enabled(): bool {
        return \ThinkRank\SEO\Content_Type_Settings::is_enabled_for_current(
            \ThinkRank\SEO\Content_Type_Settings::FEATURE_META,
            true
        );
    }

    /**
     * Output meta description (HIGH PRIORITY)
     * Priority: Post-specific metadata > Global SEO templates > Site Identity templates > WordPress defaults
     *
     * Author archives are skipped entirely: Author_Archives_Manager owns that
     * context and prints its own template-based description on wp_head at
     * priority 5. get_archive_meta_description() already declines to build one
     * there, but the fallback chain used to continue into the Site Identity
     * default, so the page ended up with two <meta name="description"> tags.
     *
     * @return void
     */
    public function output_meta_description(): void {
        if (is_author()) {
            return;
        }

        if (!$this->metas_enabled()) {
            return;
        }

        $description = $this->get_meta_description();
        $authored    = $this->is_authored_description($description);

        $served = $this->served_override('description');
        if (null !== $served) {
            $description = $served;
            $authored    = false;
        }

        if ($description) {
            // Output main ThinkRank SEO header comment (only once)
            self::note_opening_comment();

            // A description the author wrote for this post or term is printed
            // as written: 160 characters is what the editor recommends, not a
            // limit, and Google picks its own snippet length anyway (#1806).
            // Text ThinkRank derived (templates, excerpt, content, defaults)
            // is still kept to the recommended length.
            //
            // Measure and cut in CHARACTERS. strlen() counts bytes, so a Thai or
            // CJK description tripped this limit at a third of its length, and
            // wp_trim_words() then cut by a unit the locale chooses — 25 words in
            // English, 25 characters in Thai (#687).
            if (!$authored) {
                $description = \ThinkRank\Core\Seo_Text::trim_to_length($description);
            }

            echo "<!-- ThinkRank SEO Meta Description -->\n";
            echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
            echo "<!-- /ThinkRank SEO Meta Description -->\n";
        }
    }

    /**
     * Output SEO meta tags
     *
     * @return void
     */
    public function output_seo_meta_tags(): void {
        echo "<!-- ThinkRank SEO Meta Tags -->\n";

        // Output robots meta tag with proper directives.
        // When "Discourage search engines" (blog_public=0) is enabled, defer to
        // WordPress core's native noindex output and skip ThinkRank's tag so we
        // don't emit a conflicting/duplicate directive.
        if (get_option('blog_public')) {
            $robots_content = $this->get_robots_meta_content();
            echo '<meta name="robots" content="' . esc_attr($robots_content) . '" />' . "\n";
        }

        // Focus keywords are an editor-only analysis input. Search engines
        // ignore `meta keywords`, so printing them only published each page's
        // target keywords to anyone reading the source (#1361). Off unless a
        // site asks for it.
        $focus_keywords = $this->current_metadata['focus_keywords'] ?? [];
        if (empty($focus_keywords) && !empty($this->current_metadata['focus_keyword'])) {
            $focus_keywords = [$this->current_metadata['focus_keyword']];
        }

        /**
         * Filter whether the focus keywords are printed as `<meta name="keywords">`.
         *
         * @since 2.18.1
         *
         * @param bool     $output         False by default.
         * @param string[] $focus_keywords The page's focus keywords.
         */
        $output_keywords = (bool) apply_filters('thinkrank_output_meta_keywords', false, (array) $focus_keywords);

        if ($output_keywords && !empty($focus_keywords)) {
            $keywords = implode(', ', array_filter(array_map('trim', (array) $focus_keywords), 'strlen'));
            if (!empty($keywords)) {
                echo '<meta name="keywords" content="' . esc_attr($keywords) . '" />' . "\n";
            }
        }

        // Output local SEO meta tags if business info is available
        $this->output_local_seo_meta_tags();

        // Output generator meta tag
        echo '<meta name="generator" content="ThinkRank ' . esc_attr(THINKRANK_VERSION) . '" />' . "\n";

        // No viewport tag here. The viewport is the theme's responsibility and
        // every modern theme ships one, so emitting our own only ever produced a
        // second <meta name="viewport"> in the document. The old guard could not
        // prevent that either: has_action() returns the registered priority
        // (truthy), so its first operand was always false, and !wp_is_mobile() is
        // true for every desktop request.
        echo "<!-- /ThinkRank SEO Meta Tags -->\n";
    }

    /**
     * Build the basic robots directive list from a set of robots flags.
     *
     * Shared by the search/404 branch of get_robots_meta_content() so those
     * pages resolve their directives through the same rules as everything else
     * rather than a hardcoded literal.
     *
     * @since 2.5.0
     * @param array $settings Robots flags (index/noindex/nofollow/...).
     * @return string[] Directives.
     */
    private static function build_robots_directives(array $settings): array {
        $robots = [];

        $robots[] = !empty($settings['noindex']) ? 'noindex' : 'index';
        $robots[] = !empty($settings['nofollow']) ? 'nofollow' : 'follow';

        foreach (['noarchive', 'noimageindex', 'nosnippet'] as $directive) {
            if (!empty($settings[$directive])) {
                $robots[] = $directive;
            }
        }

        return $robots;
    }

    /**
     * Fold the restrictive directives other plugins add through core's
     * `wp_robots` filter into ThinkRank's list.
     *
     * Core's wp_robots() printer is unhooked so the page carries one robots
     * tag, which also dropped everything registered on its filter: WooCommerce
     * marks cart, checkout and my-account noindex, nofollow that way, as do
     * membership and LMS plugins (#1319). Only restrictive directives are
     * taken. index/follow and the max-* values stay ThinkRank's decision, so
     * core's own max-image-preview:large cannot override the settings.
     *
     * @since 2.18.0
     *
     * @param string[] $robots    ThinkRank's directives.
     * @param array    $wp_robots The `wp_robots` filter result (directive => bool|string).
     * @return string[] Directives with noindex/nofollow winning.
     */
    public static function merge_wp_robots_directives(array $robots, array $wp_robots): array {
        if (!empty($wp_robots['none'])) {
            $wp_robots['noindex']  = true;
            $wp_robots['nofollow'] = true;
        }

        $swap = ['noindex' => 'index', 'nofollow' => 'follow'];

        foreach (['noindex', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex', 'notranslate'] as $directive) {
            if (empty($wp_robots[$directive]) || in_array($directive, $robots, true)) {
                continue;
            }

            if (isset($swap[$directive])) {
                $robots = array_values(array_diff($robots, [$swap[$directive]]));
            }

            $robots[] = $directive;
        }

        // A snippet or image ban makes the matching size limits meaningless.
        $drop = [];
        if (in_array('nosnippet', $robots, true)) {
            $drop[] = 'max-snippet:';
            $drop[] = 'max-video-preview:';
        }
        if (in_array('noimageindex', $robots, true)) {
            $drop[] = 'max-image-preview:';
        }

        if ($drop) {
            $robots = array_values(array_filter($robots, static function ($directive) use ($drop) {
                foreach ($drop as $prefix) {
                    if (strpos((string) $directive, $prefix) === 0) {
                        return false;
                    }
                }
                return true;
            }));
        }

        // Keep the index/follow pair at the front, in that order.
        $order  = ['noindex' => 0, 'index' => 0, 'nofollow' => 1, 'follow' => 1];
        $ranked = [];
        foreach ($robots as $position => $directive) {
            $ranked[] = [$order[$directive] ?? 2, $position, $directive];
        }
        sort($ranked);

        return array_column($ranked, 2);
    }

    /**
     * Apply the `wp_robots` filter to a directive list.
     *
     * @param string[] $robots ThinkRank's directives.
     * @return string[] Merged directives.
     */
    private function apply_wp_robots_filter(array $robots): array {
        // Core's own defaults are left out: search results and the image
        // preview size are already ThinkRank settings (the Content Type Matrix
        // can index search, #660), and core would overrule them.
        $core_defaults = ['wp_robots_noindex_search', 'wp_robots_max_image_preview_large'];
        $removed       = [];
        foreach ($core_defaults as $callback) {
            $priority = has_filter('wp_robots', $callback);
            if (false !== $priority && remove_filter('wp_robots', $callback, $priority)) {
                $removed[$callback] = $priority;
            }
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, not ours to name.
        $wp_robots = apply_filters('wp_robots', []);

        foreach ($removed as $callback => $priority) {
            add_filter('wp_robots', $callback, $priority);
        }

        return is_array($wp_robots) ? self::merge_wp_robots_directives($robots, $wp_robots) : $robots;
    }

    /**
     * Get robots meta content based on context and settings
     *
     * @return string Robots meta content
     */
    private function get_robots_meta_content(): string {
        $robots = [];

        // 404 and search results are noindex/follow by default — the behaviour
        // that used to be hardcoded here. It is now settings-driven (#660): the
        // Content Type Matrix can give either its own robots directives, and an
        // install that never touched them resolves to exactly the old pair.
        if (is_404() || is_search()) {
            $entity = is_404()
                ? \ThinkRank\SEO\Content_Type_Settings::ENTITY_404
                : \ThinkRank\SEO\Content_Type_Settings::ENTITY_SEARCH;

            $robots = self::build_robots_directives(
                \ThinkRank\SEO\Content_Type_Settings::resolve_robots_meta($entity)
            );

            $robots = $this->apply_wp_robots_filter($robots);
            $robots = apply_filters('thinkrank_robots_meta', $robots);
            return implode(', ', array_unique($robots));
        }

        // 1. Get global robot meta settings (Base)
        $global_settings = get_option('thinkrank_global_robot_meta_settings', []);

        // Initialize current settings with global defaults
        $current_settings = wp_parse_args($global_settings, [
            'index' => true,
            'noindex' => false,
            'nofollow' => false,
            'noarchive' => false,
            'noimageindex' => false,
            'nosnippet' => false,
        ]);

        // 2. Apply Post Type based option (if singular)
        if (is_singular()) {
            $post_type = get_post_type();
            $global_seo_settings = get_option('thinkrank_global_seo_settings', []);

            // Check if post type settings are enabled
            $robots_enabled = isset($global_seo_settings[$post_type]['robots_meta_enabled']) && $global_seo_settings[$post_type]['robots_meta_enabled'];

            if ($robots_enabled && isset($global_seo_settings[$post_type]['robots_meta']) && is_array($global_seo_settings[$post_type]['robots_meta'])) {
                // Merge post type settings over global settings
                $current_settings = array_merge($current_settings, $global_seo_settings[$post_type]['robots_meta']);
            }
        }

        // 2b. Apply the per-entity directives for the non-singular content
        // types the matrix covers — taxonomy archives plus author and date
        // archives. Terms keep their own per-term override, applied further
        // down so it still wins over the taxonomy-wide value (#660).
        if (!is_singular()) {
            $entity_key = \ThinkRank\SEO\Content_Type_Settings::current_entity_key();

            if ($entity_key !== null) {
                $entity_settings = \ThinkRank\SEO\Content_Type_Settings::get_entity_settings($entity_key);

                if (!empty($entity_settings['robots_meta_enabled']) && is_array($entity_settings['robots_meta'] ?? null)) {
                    $current_settings = array_merge($current_settings, $entity_settings['robots_meta']);
                }

                // A post type archive noindexed on its own, while the type's
                // items stay indexable (#1910).
                if (is_post_type_archive() && \ThinkRank\SEO\Content_Type_Settings::is_archive_noindexed($entity_key)) {
                    $current_settings['noindex'] = true;
                    $current_settings['index']   = false;
                }
            }
        }

        // Determine Index/Noindex based on merged settings
        // Priority: if noindex is true, it overrides index
        if (!empty($current_settings['noindex'])) {
            $robots[] = 'noindex';
        } else {
            // Default to index if noindex is not set
            $robots[] = 'index';
        }

        // Determine Follow/Nofollow based on merged settings
        if (!empty($current_settings['nofollow'])) {
            $robots[] = 'nofollow';
        } else {
            $robots[] = 'follow';
        }

        // Other directives
        if (!empty($current_settings['noarchive'])) {
            $robots[] = 'noarchive';
        }
        if (!empty($current_settings['noimageindex'])) {
            $robots[] = 'noimageindex';
        }
        if (!empty($current_settings['nosnippet'])) {
            $robots[] = 'nosnippet';
        }

        // Add advanced directives for better SEO
        // Get advanced settings
        $advanced_settings = [
            'snippet_enabled' => true,
            'max_snippet' => -1,
            'video_preview_enabled' => true,
            'max_video_preview' => -1,
            'image_preview_enabled' => true,
            'max_image_preview' => 'large'
        ];

        // Apply post type specific advanced settings if enabled
        if (is_singular() && isset($robots_enabled) && $robots_enabled && isset($global_seo_settings[$post_type]['advanced_robots_meta'])) {
            $advanced_settings = array_merge($advanced_settings, $global_seo_settings[$post_type]['advanced_robots_meta']);
        }

        // Generate advanced directives
        if (empty($current_settings['nosnippet'])) {
            if ($advanced_settings['snippet_enabled']) {
                $robots[] = 'max-snippet:' . (int)$advanced_settings['max_snippet'];
            }

            if ($advanced_settings['video_preview_enabled']) {
                $robots[] = 'max-video-preview:' . (int)$advanced_settings['max_video_preview'];
            }
        }

        // Only add max-image-preview if we are allowing image indexing
        if (empty($current_settings['noimageindex']) && $advanced_settings['image_preview_enabled']) {
            $robots[] = 'max-image-preview:' . esc_attr($advanced_settings['max_image_preview']);
        }

        // 3. Check for single post meta based option (Overrides everything)
        if (is_singular()) {
            $robots = $this->apply_post_robots_override(get_the_ID(), $robots, $current_settings);
        }

        // Check for archive pages (search is handled by the early return above)
        //
        // is_home() is deliberately included: the blog listing is not an
        // is_archive(), so page 2 of a term archive was noindex while page 2 of
        // the blog listing was index — the same kind of page, treated two
        // different ways, on the same site (#397).
        if (is_archive() || is_home()) {
            // Allow indexing of category/tag archives but be more conservative
            if (is_paged()) {
                /**
                 * Filter whether a paginated archive is set noindex.
                 *
                 * Rank Math and Yoast now index paginated archives with a
                 * self-referential canonical by default, so a site that wants
                 * that can have it without patching.
                 *
                 * @since 2.0.1
                 *
                 * @param bool $noindex Whether to noindex this paginated page.
                 */
                if (apply_filters('thinkrank_noindex_paged_archives', true)) {
                    $robots = ['noindex', 'follow'];
                }
            }

            // Honor the global date-archive noindex toggle (written by the
            // Rank Math/Yoast settings importer). Author archives are handled
            // by Author_Archives_Manager via the thinkrank_robots_meta filter.
            if (is_date() && !empty($current_settings['noindex_date_archives'])) {
                $robots = ['noindex', 'follow'];
            }
        }

        // 3b. The static posts page's own override. Its request is is_home(),
        // not singular, so the post override above never ran and a per-page
        // noindex on the posts page was not printed, while the sitemap read it
        // and dropped the page (#1321). Like the term override below it comes
        // after the archive block, so it is final on every page of the listing.
        if (self::is_static_posts_page()) {
            $robots = $this->apply_post_robots_override((int) get_option('page_for_posts'), $robots, $current_settings);
        }

        // The shop page's own override, for the same reason (#1501).
        $shop_page_id = self::shop_page_id();
        if ($shop_page_id > 0) {
            $robots = $this->apply_post_robots_override($shop_page_id, $robots, $current_settings);
        }

        // 4. Term meta override for taxonomy archives (Overrides everything).
        //
        // Terms had no branch here at all — not a wrong key or a skipped
        // conditional, the lookup simply did not exist — so a category, tag or
        // custom-taxonomy archive saved with noindex still rendered the global
        // default. The stored value read back correctly through the abilities
        // API, which made the setting look applied when it never reached output.
        //
        // Deliberately placed *after* the archive block so it is a real
        // override, matching how a per-post override is final for singular
        // views. Running it earlier would let is_paged() overwrite a term's
        // explicit directives on page 2 of its own archive.
        if (is_category() || is_tag() || is_tax()) {
            $queried = get_queried_object();
            if ($queried instanceof \WP_Term) {
                $robots = $this->apply_term_robots_override($queried->term_id, $robots, $current_settings);
            }
        }

        // Directives other plugins set through core's wp_robots filter (#1319).
        $robots = $this->apply_wp_robots_filter($robots);

        // Apply filters for customization
        $robots = apply_filters('thinkrank_robots_meta', $robots);

        // Remove duplicates and implode
        return implode(', ', array_unique($robots));
    }

    /**
     * Apply per-post robots overrides on top of the cascaded directives.
     *
     * Reads `_thinkrank_robots_meta` (JSON) when `_thinkrank_robots_meta_enabled`
     * is truthy. When the override is off, the cascaded directives pass through
     * unchanged.
     *
     * @param int   $post_id           Post being rendered
     * @param array $robots            Directives accumulated so far
     * @param array $current_settings  Effective robots flags (global + post type)
     * @return array Updated robots directive list
     */
    private function apply_post_robots_override(int $post_id, array $robots, array $current_settings): array {
        return $this->apply_meta_robots_override(
            (bool) get_post_meta($post_id, '_thinkrank_robots_meta_enabled', true),
            (string) get_post_meta($post_id, '_thinkrank_robots_meta', true),
            (string) get_post_meta($post_id, '_thinkrank_advanced_robots_meta', true),
            $robots,
            $current_settings
        );
    }

    /**
     * Apply per-term robots overrides on top of the cascaded directives.
     *
     * The term-meta twin of apply_post_robots_override(). Terms store the same
     * three keys with the same shapes — written by the update-term-seo ability
     * and by the Rank Math / Yoast / AIOSEO / SEOPress importer — so the two
     * paths share one engine rather than a second copy that can drift.
     *
     * @since 1.31.0
     *
     * @param int   $term_id          Term being rendered
     * @param array $robots           Directives accumulated so far
     * @param array $current_settings Effective robots flags (global + post type)
     * @return array Updated robots directive list
     */
    private function apply_term_robots_override(int $term_id, array $robots, array $current_settings): array {
        return $this->apply_meta_robots_override(
            (bool) get_term_meta($term_id, '_thinkrank_robots_meta_enabled', true),
            (string) get_term_meta($term_id, '_thinkrank_robots_meta', true),
            (string) get_term_meta($term_id, '_thinkrank_advanced_robots_meta', true),
            $robots,
            $current_settings
        );
    }

    /**
     * Rebuild the robots directives from a stored override, whatever holds it.
     *
     * Kept free of get_post_meta()/get_term_meta() so posts and terms cannot
     * diverge: term support was missing entirely because the only override
     * logic lived behind a post-meta read.
     *
     * @since 1.31.0
     *
     * @param bool   $enabled          Whether the override is switched on
     * @param string $raw_robots       JSON robots flags
     * @param string $raw_advanced     JSON advanced directives
     * @param array  $robots           Directives accumulated so far
     * @param array  $current_settings Effective robots flags (global + post type)
     * @return array Updated robots directive list
     */
    private function apply_meta_robots_override(bool $enabled, string $raw_robots, string $raw_advanced, array $robots, array $current_settings): array {
        if (!$enabled) {
            return $robots;
        }

        $post_robots = $raw_robots !== '' ? json_decode($raw_robots, true) : null;
        if (!is_array($post_robots)) {
            return $robots;
        }

        $post_advanced = $raw_advanced !== '' ? json_decode($raw_advanced, true) : null;

        $effective = array_merge($current_settings, array_intersect_key($post_robots, array_flip([
            'index', 'noindex', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet',
        ])));

        $rebuilt = [];
        $rebuilt[] = !empty($effective['noindex']) ? 'noindex' : 'index';
        $rebuilt[] = !empty($effective['nofollow']) ? 'nofollow' : 'follow';

        if (!empty($effective['noarchive'])) {
            $rebuilt[] = 'noarchive';
        }
        if (!empty($effective['noimageindex'])) {
            $rebuilt[] = 'noimageindex';
        }
        if (!empty($effective['nosnippet'])) {
            $rebuilt[] = 'nosnippet';
        }

        if (is_array($post_advanced)) {
            $advanced = array_merge([
                'snippet_enabled'        => true,
                'max_snippet'            => -1,
                'video_preview_enabled'  => true,
                'max_video_preview'      => -1,
                'image_preview_enabled'  => true,
                'max_image_preview'      => 'large',
            ], $post_advanced);

            if (empty($effective['nosnippet'])) {
                if (!empty($advanced['snippet_enabled'])) {
                    $rebuilt[] = 'max-snippet:' . (int) $advanced['max_snippet'];
                }
                if (!empty($advanced['video_preview_enabled'])) {
                    $rebuilt[] = 'max-video-preview:' . (int) $advanced['max_video_preview'];
                }
            }

            if (empty($effective['noimageindex']) && !empty($advanced['image_preview_enabled'])) {
                $rebuilt[] = 'max-image-preview:' . sanitize_text_field((string) $advanced['max_image_preview']);
            }
        }

        return $rebuilt;
    }

    /**
     * Output local SEO meta tags for business information
     *
     * @return void
     */
    private function output_local_seo_meta_tags(): void {
        if (!$this->site_identity_manager) {
            return;
        }

        $settings = $this->site_identity_settings();

        // Only output if local SEO is enabled and business info is available
        if (empty($settings['local_seo_enabled']) || empty($settings['business_name'])) {
            return;
        }

        echo "<!-- ThinkRank Local SEO Meta Tags -->\n";

        // NAP (Name, Address, Phone) Consistency Meta Tags
        if (!empty($settings['business_name'])) {
            echo '<meta name="business:name" content="' . esc_attr($settings['business_name']) . '" />' . "\n";
        }

        // Business address components
        if (!empty($settings['business_address'])) {
            echo '<meta name="business:contact_data:street_address" content="' . esc_attr($settings['business_address']) . '" />' . "\n";
        }

        if (!empty($settings['business_city'])) {
            echo '<meta name="business:contact_data:locality" content="' . esc_attr($settings['business_city']) . '" />' . "\n";
            echo '<meta name="geo.placename" content="' . esc_attr($settings['business_city']) . '" />' . "\n";
        }

        if (!empty($settings['business_state'])) {
            echo '<meta name="business:contact_data:region" content="' . esc_attr($settings['business_state']) . '" />' . "\n";
        }

        if (!empty($settings['business_postal_code'])) {
            echo '<meta name="business:contact_data:postal_code" content="' . esc_attr($settings['business_postal_code']) . '" />' . "\n";
        }

        if (!empty($settings['business_country'])) {
            echo '<meta name="business:contact_data:country_name" content="' . esc_attr($settings['business_country']) . '" />' . "\n";
        }

        // Phone number
        if (!empty($settings['business_phone'])) {
            echo '<meta name="business:contact_data:phone_number" content="' . esc_attr($settings['business_phone']) . '" />' . "\n";
        }

        // Email address
        if (!empty($settings['business_email'])) {
            echo '<meta name="business:contact_data:email" content="' . esc_attr($settings['business_email']) . '" />' . "\n";
        }

        // Geo-location meta tags (if coordinates are available)
        if (!empty($settings['business_latitude']) && !empty($settings['business_longitude'])) {
            $coordinates = $settings['business_latitude'] . ';' . $settings['business_longitude'];
            echo '<meta name="geo.position" content="' . esc_attr($coordinates) . '" />' . "\n";
            echo '<meta name="ICBM" content="' . esc_attr($settings['business_latitude'] . ', ' . $settings['business_longitude']) . '" />' . "\n";
        }

        // Regional meta tag (state/country combination)
        if (!empty($settings['business_state']) && !empty($settings['business_country'])) {
            $region = strtoupper($settings['business_country']) . '-' . strtoupper($settings['business_state']);
            echo '<meta name="geo.region" content="' . esc_attr($region) . '" />' . "\n";
        }

        // Business hours in structured format
        if (!empty($settings['business_hours']) && is_array($settings['business_hours'])) {
            $formatted_hours = $this->format_business_hours_for_meta($settings['business_hours']);
            if (!empty($formatted_hours)) {
                echo '<meta name="business:hours" content="' . esc_attr($formatted_hours) . '" />' . "\n";
            }
        }

        // Business type
        if (!empty($settings['business_type'])) {
            echo '<meta name="business:type" content="' . esc_attr($settings['business_type']) . '" />' . "\n";
        }

        echo "<!-- /ThinkRank Local SEO Meta Tags -->\n";
    }

    /**
     * Format business hours for meta tag output
     *
     * @param array $business_hours Business hours array
     * @return string Formatted hours string
     */
    private function format_business_hours_for_meta(array $business_hours): string {
        $formatted_days = [];

        $day_abbreviations = [
            'monday' => 'Mo',
            'tuesday' => 'Tu',
            'wednesday' => 'We',
            'thursday' => 'Th',
            'friday' => 'Fr',
            'saturday' => 'Sa',
            'sunday' => 'Su'
        ];

        foreach ($day_abbreviations as $day => $abbrev) {
            if (isset($business_hours[$day]) && !empty($business_hours[$day])) {
                // Every range of the day, joined with a comma (#1119).
                $ranges = \ThinkRank\SEO\Business_Hours::get_ranges($business_hours[$day]);

                if ([] === $ranges) {
                    continue; // Skip closed days
                }

                $formatted_days[] = $abbrev . ' ' . implode(', ', array_map(
                    static fn(array $range): string => $range['open'] . '-' . $range['close'],
                    $ranges
                ));
            }
        }

        return implode(', ', $formatted_days);
    }

    /**
     * Output social media Open Graph tags from Social Meta Manager
     *
     * @param array $og_tags Open Graph tags array
     * @return void
     */
    private function output_social_og_tags(array $og_tags, array $extra_images = []): void {
        // Honor the thinkrank_og_type filter here too — this "Enhanced" path is
        // the active OG emitter, so add-ons (e.g. Pro's WooCommerce module which
        // sets 'product' on product pages) must be applied to it, not only to
        // output_open_graph_tags().
        if (isset($og_tags['og:type'])) {
            $og_tags['og:type'] = apply_filters('thinkrank_og_type', $og_tags['og:type']);
        }

        $og_tags = self::drop_foreign_article_tags($og_tags);

        echo "<!-- ThinkRank SEO Open Graph Tags (Enhanced) -->\n";

        // Define optimal order for Open Graph tags
        $og_order = [
            'og:title',
            'og:description',
            'og:type',
            'og:url',
            'og:site_name',
            'og:locale',
            'og:image',
            'og:image:width',
            'og:image:height',
            'og:image:type',
            'og:image:alt',
            'article:published_time',
            'article:modified_time',
            'article:author',
            'article:section'
        ];

        // Output tags in optimal order
        foreach ($og_order as $property) {
            if (!empty($og_tags[$property])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_meta_value() applies esc_url()/esc_attr(); the sniff cannot follow a method call.
                echo '<meta property="' . esc_attr($property) . '" content="' . $this->esc_meta_value($property, $og_tags[$property]) . '" />' . "\n";
            }
        }

        // Output any remaining tags not in the order list
        foreach ($og_tags as $property => $content) {
            if (!empty($content) && !in_array($property, $og_order, true)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_meta_value() applies esc_url()/esc_attr(); the sniff cannot follow a method call.
                echo '<meta property="' . esc_attr($property) . '" content="' . $this->esc_meta_value($property, $content) . '" />' . "\n";
            }
        }

        // Alternatives, after the primary and everything belonging to it.
        // Order is the whole point: a consumer reads og:image tags in document
        // order and treats the first as primary, and a structured property
        // attaches to the most recently declared image — so each alternative's
        // companions have to follow its own URL, not be grouped at the end.
        self::output_extra_og_images($extra_images);

        echo "<!-- /ThinkRank SEO Open Graph Tags -->\n";
    }

    /**
     * Remove article:* properties when the final og:type is not `article`.
     *
     * The Social Meta Manager adds article:published_time, article:modified_time,
     * article:author and article:section while it still believes the page is an
     * article. The `thinkrank_og_type` filter runs only afterwards, at output, so
     * when an add-on changes the type (Pro's WooCommerce module sets `product`
     * on product pages) the article properties used to stay next to the new
     * type. They belong to the article vocabulary only, so the final type
     * decides whether they are printed (#1337).
     *
     * @since 2.18.1
     *
     * @param array $og_tags Open Graph tags keyed by property.
     * @return array Tags without article:* when the type is not an article.
     */
    public static function drop_foreign_article_tags(array $og_tags): array {
        if (($og_tags['og:type'] ?? '') === 'article') {
            return $og_tags;
        }

        foreach (array_keys($og_tags) as $property) {
            if (strpos((string) $property, 'article:') === 0) {
                unset($og_tags[$property]);
            }
        }

        return $og_tags;
    }

    /**
     * Emit the secondary og:image tags a page offers.
     *
     * Shared by the enhanced and basic emitters so both describe an
     * alternative image the same way (#636).
     *
     * @since 2.7.0
     *
     * @param array $images Each with url, and width/height/type/alt where known.
     * @return void
     */
    private static function output_extra_og_images(array $images): void {
        foreach ($images as $image) {
            $url = isset($image['url']) ? (string) $image['url'] : '';

            if ('' === $url) {
                continue;
            }

            echo '<meta property="og:image" content="' . esc_url($url) . '" />' . "\n";

            if (strpos($url, 'https://') === 0) {
                echo '<meta property="og:image:secure_url" content="' . esc_url($url) . '" />' . "\n";
            }

            // Only what is actually known: a dimension guessed for a remote
            // image is a number a consumer lays a card out with before it has
            // fetched the file.
            if (!empty($image['width']) && !empty($image['height'])) {
                echo '<meta property="og:image:width" content="' . esc_attr((string) $image['width']) . '" />' . "\n";
                echo '<meta property="og:image:height" content="' . esc_attr((string) $image['height']) . '" />' . "\n";
            }

            if (!empty($image['type'])) {
                echo '<meta property="og:image:type" content="' . esc_attr((string) $image['type']) . '" />' . "\n";
            }

            if (!empty($image['alt'])) {
                echo '<meta property="og:image:alt" content="' . esc_attr((string) $image['alt']) . '" />' . "\n";
            }
        }
    }

    /**
     * Output social media Twitter Card tags from Social Meta Manager
     *
     * @param array $twitter_tags Twitter Card tags array
     * @return void
     */
    private function output_social_twitter_tags(array $twitter_tags): void {
        echo "<!-- ThinkRank SEO Twitter Card Tags (Enhanced) -->\n";

        // Define optimal order for Twitter Card tags
        $twitter_order = [
            'twitter:card',
            'twitter:title',
            'twitter:description',
            'twitter:site',
            'twitter:creator',
            'twitter:image',
            'twitter:image:alt'
        ];

        // Output tags in optimal order
        foreach ($twitter_order as $name) {
            if (!empty($twitter_tags[$name])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_meta_value() applies esc_url()/esc_attr(); the sniff cannot follow a method call.
                echo '<meta name="' . esc_attr($name) . '" content="' . $this->esc_meta_value($name, $twitter_tags[$name]) . '" />' . "\n";
            }
        }

        // Output any remaining tags not in the order list
        foreach ($twitter_tags as $name => $content) {
            if (!empty($content) && !in_array($name, $twitter_order, true)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_meta_value() applies esc_url()/esc_attr(); the sniff cannot follow a method call.
                echo '<meta name="' . esc_attr($name) . '" content="' . $this->esc_meta_value($name, $content) . '" />' . "\n";
            }
        }

        echo "<!-- /ThinkRank SEO Twitter Card Tags -->\n";
    }

    /**
     * Escape a social meta tag value, using esc_url() for URL-valued keys so a
     * javascript:/data: scheme is stripped and output stays spec-compliant, and
     * esc_attr() for everything else.
     *
     * @param string     $key   The OG/Twitter property or name.
     * @param string|int $value The tag value. Image dimension keys
     *                          (og:image:width/height) arrive as integers, so
     *                          accept any scalar and normalise to string here —
     *                          the file is under strict_types, which would
     *                          otherwise throw a TypeError on the int.
     * @return string Escaped value.
     */
    private function esc_meta_value(string $key, $value): string {
        $value = (string) $value;
        $url_keys = [
            'og:image', 'og:image:url', 'og:image:secure_url', 'og:url',
            'article:author', 'twitter:image', 'twitter:player',
        ];
        return in_array($key, $url_keys, true) ? esc_url($value) : esc_attr($value);
    }

    /**
     * Output platform-specific meta tags
     *
     * @return void
     */
    public function output_platform_meta_tags(): void {
        // Same reasoning as the Open Graph and Twitter emitters: an error page
        // has no shareable identity, and passing '404' through as a social
        // context asks the manager for settings that describe a page which does
        // not exist. Guarding all three keeps them from disagreeing.
        if ($this->current_context === '404') {
            return;
        }

        // Try Social Meta Manager for platform tags
        if ($this->social_manager) {
            // Map context for Social Meta Manager (homepage -> site for site-wide settings)
            $social_context = $this->current_context === 'homepage' ? 'site' : $this->current_context;

            // Pass the same effective title/description as the OG and Twitter
            // callbacks so all three share one memoized get_output_data() result
            // (platform tags don't depend on them, so output is unchanged).
            $social_data = $this->social_manager->get_output_data(
                $social_context,
                $this->current_post_id,
                $this->get_social_fallback_title(),
                $this->get_social_fallback_description()
            );

            if ($social_data['enabled'] && !empty($social_data['platform_tags'])) {
                $this->output_social_platform_tags($social_data['platform_tags']);
            }
        }
    }

    /**
     * Output social media platform tags from Social Meta Manager
     *
     * @param array $platform_tags Platform tags array
     * @return void
     */
    private function output_social_platform_tags(array $platform_tags): void {
        echo "<!-- ThinkRank SEO Platform Meta Tags -->\n";

        foreach ($platform_tags as $name => $content) {
            if (!empty($content)) {
                // Determine if it should be property or name attribute
                if (strpos($name, 'fb:') === 0) {
                    // Facebook tags use property attribute
                    echo '<meta property="' . esc_attr($name) . '" content="' . esc_attr($content) . '" />' . "\n";
                } else {
                    // Other platform tags use name attribute
                    echo '<meta name="' . esc_attr($name) . '" content="' . esc_attr($content) . '" />' . "\n";
                }
            }
        }

        echo "<!-- /ThinkRank SEO Platform Meta Tags -->\n";
    }

    /**
     * Output Open Graph meta tags (HIGH PRIORITY)
     * Uses Social Meta Manager with fallback to Site Identity templates
     *
     * @return void
     */
    public function output_open_graph_tags(): void {
        // Per-content-type Open Graph switch. Off stops here; Inherit and On
        // are resolved against the site-wide Social Media setting by the
        // social manager, where On wins over a switch that is off (#660,
        // #1335).
        if (!\ThinkRank\SEO\Content_Type_Settings::is_enabled_for_current(
            \ThinkRank\SEO\Content_Type_Settings::FEATURE_OPEN_GRAPH,
            true
        )) {
            return;
        }

        // An error page has no shareable identity. Emitting Open Graph here
        // advertised the homepage as the og:url of a URL that does not exist.
        if ($this->current_context === '404') {
            return;
        }

        // Priority 1: Try Social Meta Manager (Social Media tab settings)
        if ($this->social_manager) {
            // Map context for Social Meta Manager (homepage -> site for site-wide settings)
            $social_context = $this->current_context === 'homepage' ? 'site' : $this->current_context;

            // Effective SEO title/description for this request (resolved
            // per-post value > Global SEO template > Site Identity), identical
            // to what is output as the document <title>/meta description and
            // mirrored by the Social metabox preview. Passed as fallbacks so a
            // cleared Open Graph Title/Description renders the same inherited
            // value the preview shows.
            $social_data = $this->social_manager->get_output_data(
                $social_context,
                $this->current_post_id,
                $this->get_social_fallback_title(),
                $this->get_social_fallback_description()
            );

            // The Social Meta Manager ran, so it owns Open Graph output. If OG is
            // toggled off, emit nothing — do NOT fall through to the basic
            // emitter (which would re-add a full OG block despite the toggle).
            if (!empty($social_data['og_enabled'])) {
                $this->output_social_og_tags(
                    $social_data['og_tags'],
                    $social_data['og_extra_images'] ?? []
                );
            }
            return;
        }

        // Priority 2: Fallback only when the Social Meta Manager is unavailable.
        $this->output_basic_og_tags();
    }

    /**
     * Output basic Open Graph tags (fallback implementation)
     *
     * @return void
     */
    private function output_basic_og_tags(): void {
        // Check for per-post OG overrides first
        $og_title_override = '';
        $og_description_override = '';
        $og_image_override = '';
        if (is_singular() && $this->current_post_id) {
            // Social fields may hold variable tags entered in the metabox.
            $og_title_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value(
                (string) get_post_meta($this->current_post_id, '_thinkrank_og_title', true),
                $this->current_post_id
            );
            $og_description_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value(
                (string) get_post_meta($this->current_post_id, '_thinkrank_og_description', true),
                $this->current_post_id
            );
            // Absolute at output: a value stored before #1220 can still be
            // root-relative, and crawlers ignore a relative og:image (#1253).
            $og_image_override = \ThinkRank\SEO\Absolute_Url::from((string) get_post_meta($this->current_post_id, '_thinkrank_og_image', true));
        } elseif ($this->current_term_id) {
            // Terms carry the same social override keys — the abilities API
            // writes them — so honour them here rather than letting the term's
            // SEO title stand in for an explicit og:title.
            $og_title_override = \ThinkRank\SEO\Pattern_Resolver::resolve_term_value(
                (string) get_term_meta($this->current_term_id, '_thinkrank_og_title', true),
                $this->current_term_id
            );
            $og_description_override = \ThinkRank\SEO\Pattern_Resolver::resolve_term_value(
                (string) get_term_meta($this->current_term_id, '_thinkrank_og_description', true),
                $this->current_term_id
            );
            $og_image_override = \ThinkRank\SEO\Absolute_Url::from((string) get_term_meta($this->current_term_id, '_thinkrank_og_image', true));
        }

        // Get title using priority system: OG override > social title template > post-specific > Global SEO > Site Identity > default
        $title = '';
        $template_title = $this->get_social_template_title();
        if (!empty($og_title_override)) {
            $title = $og_title_override;
        } elseif ('' !== $template_title) {
            $title = $template_title;
        } elseif ($this->has_thinkrank_metadata() && !empty($this->current_metadata['title'])) {
            $title = $this->current_metadata['title'];
        } else {
            $title = $this->generate_context_title();
        }
        if (!$title) {
            $title = is_singular() ? get_the_title() : get_bloginfo('name');
        }

        // Get description with OG override priority
        $description = '';
        if (!empty($og_description_override)) {
            $description = $og_description_override;
        } else {
            $description = $this->get_meta_description();
        }
        // Skipped for a protected post: core answers get_the_excerpt() with its
        // "There is no excerpt because this is a protected post." placeholder,
        // so this is not a leak — but publishing that sentence as the social
        // description is worse than publishing none (#363).
        if (!$description && !$this->is_content_password_protected()) {
            $description = is_singular() ? \ThinkRank\Core\Seo_Text::trim_words($this->public_excerpt(), 30) : get_bloginfo('description');
        }

        $url = is_singular() ? get_permalink() : home_url();
        $site_name = $this->site_identity_data && !empty($this->site_identity_data['identity']['site_name'])
            ? $this->site_identity_data['identity']['site_name']
            : get_bloginfo('name');

        // Determine proper og:type based on context
        $og_type = 'website';
        if (is_singular('post')) {
            $og_type = 'article';
        } elseif (is_singular('page')) {
            $og_type = 'website';
        } elseif (is_home() || is_front_page()) {
            $og_type = 'website';
        }

        /**
         * Filter the Open Graph og:type. Add-ons (e.g. ThinkRank Pro's
         * WooCommerce module) use this to set 'product' on product pages.
         *
         * @since 1.14.0
         *
         * @param string $og_type Determined og:type.
         */
        $og_type = apply_filters('thinkrank_og_type', $og_type);

        echo "<!-- ThinkRank SEO Open Graph Meta Tags -->\n";
        echo "<meta property=\"og:type\" content=\"" . esc_attr($og_type) . "\" />\n";
        $og_title = \ThinkRank\SEO\Social_Meta_Manager::filter_social_title(
            'thinkrank_og_title',
            self::strip_title_tags((string) $title),
            (string) $this->current_context,
            (int) ($this->current_term_id ?: $this->current_post_id)
        );
        echo "<meta property=\"og:title\" content=\"" . esc_attr($og_title) . "\" />\n";
        echo "<meta property=\"og:description\" content=\"" . esc_attr($description) . "\" />\n";
        echo "<meta property=\"og:url\" content=\"" . esc_url(\ThinkRank\SEO\Url_Scheme::apply($url)) . "\" />\n";
        echo "<meta property=\"og:site_name\" content=\"" . esc_attr($site_name) . "\" />\n";
        /**
         * Filter the og:locale value.
         *
         * Defaults to get_locale(), which is only language-correct while the
         * active language's translation files are installed — on a multilingual
         * site without them WordPress keeps reporting the default locale even
         * on translated URLs. The multilingual integration overrides this with
         * the locale its provider reports for the current language.
         *
         * @since 1.23.0
         *
         * @param string $locale Locale for the current request.
         */
        $og_locale = \ThinkRank\SEO\Social_Meta_Manager::normalize_og_locale(
            (string) apply_filters('thinkrank_og_locale', get_locale())
        );
        if ($og_locale === '') {
            $og_locale = 'en_US';
        }
        echo "<meta property=\"og:locale\" content=\"" . esc_attr($og_locale) . "\" />\n";

        // Add OG image — per-post override > featured image
        $primary_og_image = '';
        if (is_singular() && $this->current_post_id) {
            if (!empty($og_image_override)) {
                $primary_og_image = (string) $og_image_override;
                echo "<meta property=\"og:image\" content=\"" . esc_url($og_image_override) . "\" />\n";
                echo "<meta property=\"og:image:secure_url\" content=\"" . esc_url($og_image_override) . "\" />\n";
            } elseif (has_post_thumbnail($this->current_post_id)) {
                $image_url = get_the_post_thumbnail_url($this->current_post_id, 'large');
                $primary_og_image = (string) $image_url;
                echo "<meta property=\"og:image\" content=\"" . esc_url($image_url) . "\" />\n";
                echo "<meta property=\"og:image:secure_url\" content=\"" . esc_url($image_url) . "\" />\n";

                // Get image dimensions and alt text
                $image_id = get_post_thumbnail_id($this->current_post_id);
                $image_meta = wp_get_attachment_metadata($image_id);
                if ($image_meta) {
                    // The `large` file being published, not the original it
                    // was generated from: the metadata's own width and height
                    // describe an image this tag does not point at (#847).
                    $image_file = \ThinkRank\SEO\Attachment_Lookup::describe((int) $image_id, (string) $image_url);
                    // SVGs (and other vector uploads) report 0x0 — emitting
                    // those as og:image dimensions is invalid, so skip them.
                    $og_width  = $image_file['width'];
                    $og_height = $image_file['height'];
                    if ($og_width > 0 && $og_height > 0) {
                        echo "<meta property=\"og:image:width\" content=\"" . esc_attr($og_width) . "\" />\n";
                        echo "<meta property=\"og:image:height\" content=\"" . esc_attr($og_height) . "\" />\n";
                    }
                    // Derive the real mime type instead of hardcoding image/jpeg,
                    // which mislabels PNG/WebP featured images.
                    $image_mime = $image_file['type'];
                    if ($image_mime) {
                        echo "<meta property=\"og:image:type\" content=\"" . esc_attr($image_mime) . "\" />\n";
                    }
                }

                // Add image alt text
                $image_alt = get_post_meta($image_id, '_wp_attachment_image_alt', true);
                if ($image_alt) {
                    echo "<meta property=\"og:image:alt\" content=\"" . esc_attr($image_alt) . "\" />\n";
                }
            }

            // Alternatives, same as the enhanced emitter above. This path only
            // runs when the Social Meta Manager is unavailable, but the issue
            // reported against it (#636) and a site that lands here should not
            // silently lose a feature it switched on.
            if (!empty($primary_og_image)) {
                $social_settings = $this->social_manager
                    ? $this->social_manager->get_settings(
                        $this->current_context === 'homepage' ? 'site' : $this->current_context,
                        $this->current_post_id
                    )
                    : [];

                if (!empty($social_settings['og_multiple_images'])) {
                    self::output_extra_og_images(
                        \ThinkRank\SEO\Social_Images::additional(
                            (int) $this->current_post_id,
                            $primary_og_image
                        )
                    );
                }
            }

            // Add article specific tags for posts only
            if ($og_type === 'article') {
                echo '<meta property="article:published_time" content="' . esc_attr(get_the_date('c', $this->current_post_id)) . '" />' . "\n";
                echo '<meta property="article:modified_time" content="' . esc_attr(get_the_modified_date('c', $this->current_post_id)) . '" />' . "\n";

                // Add author: a profile URL, as the Open Graph article
                // vocabulary defines article:author (#1337).
                $author_id = (int) get_post_field('post_author', $this->current_post_id);
                if ($author_id > 0) {
                    echo '<meta property="article:author" content="' . esc_url(get_author_posts_url($author_id)) . '" />' . "\n";
                }

                // Add categories as article:section
                if (is_single()) {
                    $categories = get_the_category($this->current_post_id);
                    if (!empty($categories)) {
                        echo "<meta property=\"article:section\" content=\"" . esc_attr($categories[0]->name) . "\" />\n";
                    }
                }
            }
        }
        echo "<!-- /ThinkRank SEO Open Graph Meta Tags -->\n";
    }

    /**
     * Output Twitter Card meta tags (HIGH PRIORITY)
     * Uses Social Meta Manager with fallback to Site Identity templates
     *
     * @return void
     */
    public function output_twitter_card_tags(): void {
        // Per-content-type Twitter card switch; see output_open_graph_tags().
        if (!\ThinkRank\SEO\Content_Type_Settings::is_enabled_for_current(
            \ThinkRank\SEO\Content_Type_Settings::FEATURE_TWITTER,
            true
        )) {
            return;
        }

        // Same reasoning as the Open Graph block: nothing on a 404 is shareable.
        if ($this->current_context === '404') {
            return;
        }

        // Priority 1: Try Social Meta Manager (Social Media tab settings)
        if ($this->social_manager) {
            // Map context for Social Meta Manager (homepage -> site for site-wide settings)
            $social_context = $this->current_context === 'homepage' ? 'site' : $this->current_context;

            // Twitter title/description derive from the same content data, so
            // pass the effective SEO title and meta description as fallbacks to
            // keep a cleared override in step with the document <title>/meta
            // description and the metabox preview.
            $social_data = $this->social_manager->get_output_data(
                $social_context,
                $this->current_post_id,
                $this->get_social_fallback_title(),
                $this->get_social_fallback_description()
            );


            // The Social Meta Manager ran, so it owns Twitter output. If Twitter
            // Cards are toggled off, emit nothing — do NOT fall through to the
            // basic emitter (which would re-add twitter:* tags despite the toggle).
            if (!empty($social_data['twitter_enabled'])) {
                $this->output_social_twitter_tags($social_data['twitter_tags']);
            }
            return;
        }

        // Priority 2: Fallback only when the Social Meta Manager is unavailable.
        $this->output_basic_twitter_tags();
    }

    /**
     * Output basic Twitter Card tags (fallback implementation)
     *
     * @return void
     */
    private function output_basic_twitter_tags(): void {
        // Check for per-post Twitter overrides first, then fall through to OG overrides.
        $twitter_title_override = '';
        $twitter_description_override = '';
        $og_title_override = '';
        $og_description_override = '';
        if (is_singular() && $this->current_post_id) {
            // Social fields may hold variable tags entered in the metabox.
            $pid = $this->current_post_id;
            $twitter_title_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value((string) get_post_meta($pid, '_thinkrank_twitter_title', true), $pid);
            $twitter_description_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value((string) get_post_meta($pid, '_thinkrank_twitter_description', true), $pid);
            $og_title_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value((string) get_post_meta($pid, '_thinkrank_og_title', true), $pid);
            $og_description_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value((string) get_post_meta($pid, '_thinkrank_og_description', true), $pid);
        } elseif ($this->current_term_id) {
            $tid = $this->current_term_id;
            $twitter_title_override = \ThinkRank\SEO\Pattern_Resolver::resolve_term_value((string) get_term_meta($tid, '_thinkrank_twitter_title', true), $tid);
            $twitter_description_override = \ThinkRank\SEO\Pattern_Resolver::resolve_term_value((string) get_term_meta($tid, '_thinkrank_twitter_description', true), $tid);
            $og_title_override = \ThinkRank\SEO\Pattern_Resolver::resolve_term_value((string) get_term_meta($tid, '_thinkrank_og_title', true), $tid);
            $og_description_override = \ThinkRank\SEO\Pattern_Resolver::resolve_term_value((string) get_term_meta($tid, '_thinkrank_og_description', true), $tid);
        }

        // Title cascade: Twitter override > OG override > social title template > Global SEO > Site Identity > default
        $title = '';
        $template_title = $this->get_social_template_title();
        if (!empty($twitter_title_override)) {
            $title = $twitter_title_override;
        } elseif (!empty($og_title_override)) {
            $title = $og_title_override;
        } elseif ('' !== $template_title) {
            $title = $template_title;
        } elseif ($this->has_thinkrank_metadata() && !empty($this->current_metadata['title'])) {
            $title = $this->current_metadata['title'];
        } else {
            $title = $this->generate_context_title();
        }
        if (!$title) {
            $title = is_singular() ? get_the_title() : get_bloginfo('name');
        }

        // Description cascade: Twitter override > OG override > meta description > excerpt
        $description = '';
        if (!empty($twitter_description_override)) {
            $description = $twitter_description_override;
        } elseif (!empty($og_description_override)) {
            $description = $og_description_override;
        } else {
            $description = $this->get_meta_description();
        }
        // Skipped for a protected post: core answers get_the_excerpt() with its
        // "There is no excerpt because this is a protected post." placeholder,
        // so this is not a leak — but publishing that sentence as the social
        // description is worse than publishing none (#363).
        if (!$description && !$this->is_content_password_protected()) {
            $description = is_singular() ? \ThinkRank\Core\Seo_Text::trim_words($this->public_excerpt(), 30) : get_bloginfo('description');
        }

        // Determine card type based on image availability
        $card_type = 'summary';
        if (is_singular() && $this->current_post_id && has_post_thumbnail($this->current_post_id)) {
            $card_type = 'summary_large_image';
        }

        echo "<!-- ThinkRank SEO Twitter Card Meta Tags -->\n";
        echo '<meta name="twitter:card" content="' . esc_attr($card_type) . '" />' . "\n";
        $twitter_title = \ThinkRank\SEO\Social_Meta_Manager::filter_social_title(
            'thinkrank_twitter_title',
            self::strip_title_tags((string) $title),
            (string) $this->current_context,
            (int) ($this->current_term_id ?: $this->current_post_id)
        );
        echo "<meta name=\"twitter:title\" content=\"" . esc_attr($twitter_title) . "\" />\n";
        echo "<meta name=\"twitter:description\" content=\"" . esc_attr($description) . "\" />\n";

        // Add Twitter image with proper fallback priority
        $twitter_image_url = $this->get_twitter_image_with_fallback();
        if ($twitter_image_url) {
            echo "<meta name=\"twitter:image\" content=\"" . esc_url($twitter_image_url) . "\" />\n";

            // Add image alt text for accessibility (if it's a featured image)
            if (is_singular() && $this->current_post_id && has_post_thumbnail($this->current_post_id)) {
                $featured_image_url = get_the_post_thumbnail_url($this->current_post_id, 'large');
                if ($twitter_image_url === $featured_image_url) {
                    $image_id = get_post_thumbnail_id($this->current_post_id);
                    $image_alt = get_post_meta($image_id, '_wp_attachment_image_alt', true);
                    if ($image_alt) {
                        echo "<meta name=\"twitter:image:alt\" content=\"" . esc_attr($image_alt) . "\" />\n";
                    }
                }
            }
        }

        // Add site Twitter handle if configured
        if ($this->site_identity_data && !empty($this->site_identity_data['social']['twitter_username'])) {
            $twitter_handle = $this->site_identity_data['social']['twitter_username'];
            // Ensure handle starts with @
            if (strpos($twitter_handle, '@') !== 0) {
                $twitter_handle = '@' . $twitter_handle;
            }
            echo "<meta name=\"twitter:site\" content=\"" . esc_attr($twitter_handle) . "\" />\n";
        }
        echo "<!-- /ThinkRank SEO Twitter Card Meta Tags -->\n";
    }

    /**
     * Output canonical URL
     *
     * @return void
     */
    public function output_canonical_url(): void {
        $canonical_url = '';

        if (is_singular()) {
            // Check for custom canonical URL override
            if ($this->current_post_id) {
                // Stored before the writers made it absolute, a root-relative
                // value is resolved here; one with no host is ignored (#1220).
                $custom_canonical = \ThinkRank\SEO\Absolute_Url::from((string) get_post_meta($this->current_post_id, '_thinkrank_canonical_url', true));
                if (!empty($custom_canonical)) {
                    $canonical_url = $custom_canonical;
                }
            }

            if (empty($canonical_url)) {
                // Only a post that resolved in initialize_current_context() has
                // a permalink worth publishing. get_permalink() returns false
                // for a post that is not in the database, and the no-argument
                // form on a virtual page builds a fake ?page_id= URL from the
                // in-memory global post, so neither is used as a canonical
                // (#981). Such a page prints no canonical rather than a 500.
                $canonical_url = $this->current_post_id ? get_permalink($this->current_post_id) : '';

                // Core's rel_canonical() keeps the page number; this replaced
                // it with a bare permalink, so every <!--nextpage--> sub-page
                // and every /comment-page-N/ canonicalised to page 1 — a
                // regression against core behaviour (#397). A custom canonical
                // is left exactly as the user typed it.
                $canonical_url = is_string($canonical_url) && '' !== $canonical_url
                    ? self::with_singular_page($canonical_url)
                    : '';
            }
        } else {
            $canonical_url = self::get_non_singular_canonical_url();

            // A term's own canonical override. It was stored by the importers
            // and the update-term-seo ability but never read, so it changed
            // nothing until the term edit screen gave it a field (#885). Like
            // the post override it is used exactly as typed, on every page of
            // the archive, unless it is just the archive's own URL: people
            // paste that, and taken literally it pointed /page/2/ at page 1.
            if ('' !== $canonical_url && $this->current_term_id) {
                $custom_canonical = \ThinkRank\SEO\Absolute_Url::from((string) get_term_meta($this->current_term_id, '_thinkrank_canonical_url', true));
                if ('' !== $custom_canonical) {
                    $term_link = get_term_link(get_queried_object());
                    $is_own_url = !is_wp_error($term_link) && self::is_same_url($custom_canonical, (string) $term_link);

                    if (!$is_own_url) {
                        $canonical_url = $custom_canonical;
                    }
                }
            }
        }

        /**
         * Filter the canonical URL before output.
         *
         * @since 1.16.0
         *
         * @param string $canonical_url Canonical URL ('' suppresses the tag).
         */
        $canonical_url = apply_filters('thinkrank_canonical_url', $canonical_url);

        if (empty($canonical_url)) {
            return;
        }

        // After the filter, so a canonical an add-on supplied is normalized
        // too — and a cross-domain one is left alone, since Url_Scheme only
        // touches URLs on this site's own host.
        $canonical_url = \ThinkRank\SEO\Url_Scheme::apply($canonical_url);

        echo "<!-- ThinkRank SEO Canonical URL -->\n";
        echo "<link rel=\"canonical\" href=\"" . esc_url($canonical_url) . "\" />\n";
        echo "<!-- /ThinkRank SEO Canonical URL -->\n";

        $this->output_pagination_links();
    }

    /**
     * Emit rel="prev" / rel="next" on a paginated archive.
     *
     * Nothing emitted these at all (#397). Google stopped using them as an
     * indexing signal in 2019, so this is not an SEO win with Google — Bing
     * still reads them, and they are the standard way to describe a sequence,
     * which is what the pages are.
     *
     * @since 2.0.1
     *
     * @return void
     */
    private function output_pagination_links(): void {
        // Page 1 still wants a rel="next" when there is a page 2, so only
        // singular views are skipped outright.
        if (is_singular()) {
            return;
        }

        global $wp_query;

        $total = $wp_query ? (int) $wp_query->max_num_pages : 0;

        if ($total < 2) {
            return;
        }

        $base = self::get_non_singular_canonical_url();

        if ('' === $base) {
            return;
        }

        // get_non_singular_canonical_url() already carries the current page —
        // strip it back to page 1 before building the neighbours.
        $current = self::current_page_number();
        $base    = self::without_pagination($base);

        if ($current > 1) {
            printf(
                "<link rel=\"prev\" href=\"%s\" />\n",
                esc_url(\ThinkRank\SEO\Url_Scheme::apply(self::with_pagination($base, $current - 1)))
            );
        }

        if ($current < $total) {
            printf(
                "<link rel=\"next\" href=\"%s\" />\n",
                esc_url(\ThinkRank\SEO\Url_Scheme::apply(self::with_pagination($base, $current + 1)))
            );
        }
    }

    /**
     * The rewrite base WordPress uses for page numbers ('page' by default).
     *
     * @since 2.0.1
     *
     * @return string
     */
    private static function pagination_base(): string {
        global $wp_rewrite;

        return $wp_rewrite && $wp_rewrite->pagination_base ? $wp_rewrite->pagination_base : 'page';
    }

    /**
     * Append the sub-page or comment-page number to a singular canonical.
     *
     * @since 2.0.1
     *
     * @param string $url Permalink.
     * @return string Permalink with the current page appended, when there is one.
     */
    public static function with_singular_page(string $url): string {
        global $wp_rewrite;

        $page = (int) get_query_var('page');

        if ($page > 1) {
            return $wp_rewrite && $wp_rewrite->using_permalinks()
                ? trailingslashit($url) . user_trailingslashit($page, 'single_paged')
                : add_query_arg('page', $page, $url);
        }

        $comment_page = (int) get_query_var('cpage');

        if ($comment_page > 1) {
            return get_comments_pagenum_link($comment_page);
        }

        return $url;
    }

    /**
     * Build the canonical URL for non-singular contexts.
     *
     * Covers the blog home, post type / taxonomy / author / date archives.
     * Search results and 404 pages get no canonical (they are noindexed).
     * Paginated archives canonicalize to their own page URL so page 2+ is
     * self-referential rather than pointing at page 1.
     *
     * @return string Canonical URL or '' when none applies
     */
    public static function get_non_singular_canonical_url(): string {
        if (is_404() || is_search()) {
            return '';
        }

        $canonical_url = '';

        if (is_front_page() || is_home()) {
            $canonical_url = is_home() && !is_front_page()
                ? (string) get_permalink((int) get_option('page_for_posts'))
                : home_url('/');
        } elseif (is_post_type_archive() && !is_tax()) {
            // A term-filtered shop answers both, and it is the term's page (#1538).
            $canonical_url = (string) get_post_type_archive_link((string) get_query_var('post_type'));
        } elseif (is_category() || is_tag() || is_tax()) {
            $term_link = get_term_link(get_queried_object());
            $canonical_url = is_wp_error($term_link) ? '' : $term_link;
        } elseif (is_author()) {
            $canonical_url = get_author_posts_url((int) get_queried_object_id());
        } elseif (is_date()) {
            if (is_day()) {
                $canonical_url = get_day_link((int) get_query_var('year'), (int) get_query_var('monthnum'), (int) get_query_var('day'));
            } elseif (is_month()) {
                $canonical_url = get_month_link((int) get_query_var('year'), (int) get_query_var('monthnum'));
            } elseif (is_year()) {
                $canonical_url = get_year_link((int) get_query_var('year'));
            }
        }

        if (empty($canonical_url)) {
            return '';
        }

        // Point paginated archives at their own page, not page 1.
        return self::with_pagination($canonical_url, (int) get_query_var('paged'));
    }

    /**
     * Whether two URLs name the same address.
     *
     * Ignores the scheme (Url_Scheme rewrites it anyway), the host's case
     * and a trailing slash on the path. The query string must match.
     *
     * @since 2.16.0
     *
     * @param string $a First URL.
     * @param string $b Second URL.
     * @return bool
     */
    private static function is_same_url(string $a, string $b): bool {
        $key = static function (string $url): ?string {
            $parts = wp_parse_url($url);
            if (!is_array($parts) || empty($parts['host'])) {
                return null;
            }

            return strtolower($parts['host'])
                . (isset($parts['port']) ? ':' . $parts['port'] : '')
                . trailingslashit($parts['path'] ?? '/')
                . (isset($parts['query']) && '' !== $parts['query'] ? '?' . $parts['query'] : '');
        };

        $key_a = $key($a);

        return null !== $key_a && $key_a === $key($b);
    }

    /**
     * Append a page number to a URL the way WordPress does.
     *
     * Extracted so the archive canonical is not the only thing that knows how
     * to build a paged URL: the schema graph derived its @id from the
     * un-paginated link, so every page of an archive claimed the same node
     * identity, and the singular canonical dropped the page entirely (#397).
     *
     * @since 2.0.1
     *
     * @param string $url  Base URL.
     * @param int    $page Page number; 1 or less returns the URL unchanged.
     * @return string
     */
    public static function with_pagination(string $url, int $page): string {
        if ($page <= 1 || '' === $url) {
            return $url;
        }

        global $wp_rewrite;

        if ($wp_rewrite && $wp_rewrite->using_permalinks()) {
            return trailingslashit($url) . user_trailingslashit(
                $wp_rewrite->pagination_base . '/' . $page,
                'paged'
            );
        }

        return add_query_arg('paged', $page, $url);
    }

    /**
     * Strip a page number from a URL, whichever form it takes.
     *
     * The inverse of with_pagination(). Pretty permalinks carry the page as a
     * /page/N/ path segment, plain permalinks as a `paged` query arg, and a
     * regex over the path alone silently left the latter in place — so
     * rel="prev" on page 2 pointed at page 2 (#397 review).
     *
     * @since 2.0.1
     *
     * @param string $url URL that may carry a page number.
     * @return string URL for page 1.
     */
    public static function without_pagination(string $url): string {
        if ('' === $url) {
            return $url;
        }

        $url = remove_query_arg('paged', $url);

        return (string) preg_replace(
            '#/' . preg_quote(self::pagination_base(), '#') . '/\d+/?$#',
            '/',
            $url
        );
    }

    /**
     * The page number of the current request, archive or multi-page post.
     *
     * `paged` counts archive pages; `page` counts the <!--nextpage--> parts of
     * a single post. They are never both set.
     *
     * @since 2.0.1
     *
     * @return int Page number, 1 when this is the first page.
     */
    public static function current_page_number(): int {
        $paged = (int) get_query_var('paged');

        if ($paged > 1) {
            return $paged;
        }

        $page = (int) get_query_var('page');

        return $page > 1 ? $page : 1;
    }


    /**
     * Check if ThinkRank has metadata for current post
     *
     * @return bool True if has ThinkRank metadata
     */
    private function has_thinkrank_metadata(): bool {
        // Populated by initialize_current_context() for singular views and for
        // term archives, and left empty everywhere else — so the emptiness
        // check is the whole test. The `!is_singular()` early return this
        // replaced is what made every stored term title and description inert:
        // the entire title/description cascade hangs off this method (#386).
        return !empty($this->current_metadata['title']) || !empty($this->current_metadata['description']);
    }

    /**
     * Check if current page has SEO data (public method for template functions)
     *
     * @return bool True if has SEO data
     */
    public function has_seo_data(): bool {
        // Check if Site Identity is enabled and active
        if ($this->site_identity_data && $this->site_identity_data['enabled']) {
            return true;
        }

        // Check if post has ThinkRank metadata
        return $this->has_thinkrank_metadata();
    }

    /**
     * Get current breadcrumbs data (public method for template functions)
     *
     * @return array|null Breadcrumb data or null if not available
     */
    public function get_current_breadcrumbs(): ?array {
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return null;
        }

        $settings = $this->site_identity_settings();

        if (empty($settings['breadcrumbs_enabled'])) {
            return null;
        }

        return $this->generate_breadcrumbs($settings);
    }

    /**
     * Get current SEO metadata
     *
     * @return array Current metadata
     */
    public function get_current_metadata(): array {
        return $this->current_metadata;
    }

    /**
     * Generate title based on current context using Site Identity templates
     *
     * @return string|null Generated title or null if no template available
     */
    private function generate_context_title(): ?string {
        // Priority 1: Try Global SEO settings for current post type
        $global_seo_title = $this->get_global_seo_title();
        if ($global_seo_title) {
            return $global_seo_title;
        }

        // Priority 1b: the taxonomy's or post type archive's own Global SEO
        // template, ahead of the Site Identity Category, Tag and Archive Title
        // formats it specialises (#1425).
        $archive_template_title = $this->get_archive_template_value('title');
        if ('' !== $archive_template_title) {
            return $archive_template_title;
        }

        // Priority 2: Fall back to Site Identity templates
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return null;
        }

        $template = $this->get_title_template_for_context();
        if (!$template) {
            return null;
        }

        $placeholders = $this->get_title_placeholders();
        return $this->process_title_template($template, $placeholders);
    }

    /**
     * Get title from Global SEO settings for current post type
     *
     * @return string|null Generated title or null if no Global SEO template available
     */
    private function get_global_seo_title(): ?string {
        // Only apply Global SEO to singular posts/pages
        if (!is_singular()) {
            return null;
        }

        $post_type = get_post_type();
        if (!$post_type) {
            return null;
        }

        // Get Global SEO settings for this post type
        $global_seo_settings = $this->get_global_seo_settings($post_type);
        if (empty($global_seo_settings['title'])) {
            return null;
        }

        return $this->resolve_global_seo_template((string) $global_seo_settings['title']);
    }

    /**
     * The current archive's value from its per-taxonomy or post type archive
     * template (#1425).
     *
     * A term archive reads its taxonomy's template, category and tag
     * included; a post type archive reads its post type's. Empty when the
     * request is neither, when no template is set, or when it resolves to
     * nothing, so the caller falls through to what it printed before.
     *
     * @since 2.20.1
     *
     * @param string $field 'title' or 'description'.
     * @return string
     */
    private function get_archive_template_value(string $field): string {
        // A search filtered to a post type or a term answers both conditionals
        // below, and every search would print that archive's title (#1509).
        if (is_search()) {
            return '';
        }

        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if (!$term instanceof \WP_Term) {
                return '';
            }

            return 'title' === $field
                ? \ThinkRank\SEO\Archive_Templates::term_title($term)
                : \ThinkRank\SEO\Archive_Templates::term_description($term);
        }

        if (is_post_type_archive()) {
            // WooCommerce makes the shop page the queried object of the product
            // archive, so the shop has no post type object to read (#1471).
            $queried   = get_queried_object();
            $post_type = $queried instanceof \WP_Post_Type ? $queried->name : '';
            if ('' === $post_type && function_exists('is_shop') && is_shop()) {
                $post_type = 'product';
            }

            if ('' === $post_type) {
                return '';
            }

            return 'title' === $field
                ? \ThinkRank\SEO\Archive_Templates::post_type_archive_title($post_type)
                : \ThinkRank\SEO\Archive_Templates::post_type_archive_description($post_type);
        }

        return '';
    }

    /**
     * Get Global SEO settings for a post type
     *
     * @param string $post_type Post type slug
     * @return array Global SEO settings or empty array
     */
    private function get_global_seo_settings(string $post_type): array {
        $all_settings = get_option('thinkrank_global_seo_settings', []);
        return $all_settings[$post_type] ?? [];
    }

    /**
     * Resolve a Global SEO template for the current post.
     *
     * Global SEO templates resolve through Pattern_Resolver, the same resolver
     * the editor preview and the per-post fields use. This class kept its own
     * copy of the token map and the cleanup, and the copy fell behind: it never
     * learned the WooCommerce tokens (%price%, %sku%, %stock_status%,
     * %short_description%, %sale_price%, %brand%) and never stripped a token it
     * could not resolve, so a product template printed "%price%" in the
     * <title>, the meta description and the og and twitter tags while the
     * editor preview showed the price (#974).
     *
     * One guard stays here. An authored post_excerpt is public, but deriving
     * %excerpt% from the body of a password-protected post publishes the
     * gated content (#363), so the token is removed from the template for that
     * post before it is resolved. Matching uses the same token grammar as
     * Pattern_Resolver's unresolved-token strip, so "%%excerpt%%" is left for
     * that strip to remove whole and "%excerpt%%sep%" still loses its excerpt.
     *
     * @since 2.15.0
     *
     * @param string $template Global SEO template.
     * @return string Resolved value, or '' when it resolves to nothing.
     */
    private function resolve_global_seo_template(string $template): string {
        $post_id = (int) $this->current_post_id;

        if (strpos($template, '%excerpt%') !== false && $this->excerpt_would_expose_protected_body($post_id)) {
            $template = (string) preg_replace_callback(
                '/%%[a-z0-9_-]+%%|%[a-z0-9_-]+%/i',
                static fn (array $found): string => '%excerpt%' === $found[0] ? '' : $found[0],
                $template
            );
        }

        return \ThinkRank\SEO\Pattern_Resolver::resolve_value($template, $post_id);
    }

    /**
     * Whether %excerpt% for a post would have to be derived from a gated body.
     *
     * True only when the post has no authored excerpt and its content is
     * password-protected for this visitor. An authored post_excerpt is written
     * for public consumption and still fills the token (#363).
     *
     * @since 2.15.0
     *
     * @param int $post_id Post ID.
     * @return bool
     */
    private function excerpt_would_expose_protected_body(int $post_id): bool {
        $post = $post_id ? get_post($post_id) : null;

        if (!$post instanceof \WP_Post || !empty($post->post_excerpt)) {
            return false;
        }

        return $this->is_content_password_protected($post->ID);
    }

    /**
     * Get separator for Global SEO title
     *
     * @return string Separator symbol
     */
    public function get_global_seo_separator(): string {
        return \ThinkRank\SEO\Site_Identity_Manager::get_active_separator_symbol();
    }

    /**
     * Get title template for current context
     *
     * @return string|null Template string or null if not found
     */
    private function get_title_template_for_context(): ?string {
        $settings = $this->site_identity_settings();

        switch ($this->current_context) {
            case 'homepage':
                // detect_current_context() collapses the static posts page into
                // 'homepage', so it rendered the front page's title template and
                // the two pages shipped the same <title> — a duplicate title on
                // the site's two most-linked URLs (#397 review). It is a page,
                // and it has its own name, so it gets the page template.
                if (self::is_static_posts_page()) {
                    return $settings['page_title'] ?? $settings['homepage_title'] ?? null;
                }

                return $settings['homepage_title'] ?? null;
            case 'post':
                return $settings['post_title'] ?? null;
            case 'page':
                return $settings['page_title'] ?? null;
            case 'category':
                return $settings['category_title'] ?? null;
            case 'tag':
                return $settings['tag_title'] ?? null;
            case 'author':
                return $settings['author_title'] ?? null;
            case 'search':
                return $settings['search_title'] ?? null;
            case 'archive':
                return isset($settings['archive_title'])
                    ? self::archive_title_template((string) $settings['archive_title'])
                    : null;
            default:
                return null;
        }
    }

    /**
     * The Archive Title format as a template every archive can use.
     *
     * One format covers date, post type and custom taxonomy archives. The
     * Rank Math, AIOSEO, SEOPress and Yoast importers fill it from the
     * source's date-archive template ("%date% %sep% %site_title%"), which
     * names the archive only by its date. On a custom taxonomy or post type
     * archive there is no date, so the term or post type name was lost:
     * "October 2026 | Site" while %date% was the current month, "Site" once
     * it was page-relative (#1424).
     *
     * A format with %date% and no subject token gets %archive_title% in place
     * of %date%. On a date archive the two resolve to the same period, so the
     * date archive prints what it did; every other archive gets its own name.
     * Applied when the format is read, so a site imported before this fix is
     * corrected without a migration, and by the importer, so a new import
     * stores the corrected format.
     *
     * @since 2.20.1
     *
     * @param string $template Archive Title format.
     * @return string Format with a subject every archive resolves.
     */
    public static function archive_title_template(string $template): string {
        if (false === stripos($template, '%date%')) {
            return $template;
        }

        foreach (['%archive_title%', '%title%', '%term%'] as $subject) {
            if (false !== stripos($template, $subject)) {
                return $template;
            }
        }

        return (string) str_ireplace('%date%', '%archive_title%', $template);
    }

    /**
     * Get title placeholders for current context
     *
     * @return array Placeholder values
     */
    private function get_title_placeholders(): array {
        global $post, $wp_query;

        $settings     = $this->site_identity_settings();
        $placeholders = self::base_title_placeholders($settings);

        // Context-specific placeholders
        switch ($this->current_context) {
            case 'post':
            case 'page':
                if ($this->current_post_id) {
                    $placeholders['%post_title%'] = get_the_title($this->current_post_id);
                    $placeholders['%page_title%'] = get_the_title($this->current_post_id);
                    $placeholders['%title%']      = get_the_title($this->current_post_id);
                    $placeholders['%date%']       = (string) get_the_date('', $this->current_post_id);
                    $post_author = get_post_field('post_author', $this->current_post_id);
                    $placeholders['%author%'] = get_the_author_meta('display_name', $post_author);
                    $placeholders['%author_name%'] = get_the_author_meta('display_name', $post_author);

                    // Get categories for posts
                    $post_type = get_post_type($this->current_post_id);
                    if ($post_type === 'post') {
                        $categories = get_the_category($this->current_post_id);
                        $placeholders['%category%'] = !empty($categories) ? $categories[0]->name : '';
                    }
                }
                break;

            case 'category':
            case 'tag':
                $term = get_queried_object();
                if ($term) {
                    $placeholders = array_merge(
                        $placeholders,
                        self::term_name_placeholders($this->current_context, (string) $term->name)
                    );
                }
                break;

            case 'author':
                $author = get_queried_object();
                if ($author) {
                    $placeholders['%author_name%'] = $author->display_name;
                    $placeholders['%author%'] = $author->display_name;
                    $placeholders['%title%'] = $author->display_name;
                }
                break;

            case 'search':
                $placeholders['%search_term%'] = get_search_query();
                $placeholders['%title%'] = get_search_query();
                break;

            case 'archive':
                // Stripped: get_the_archive_title() wraps its subject in a
                // <span>, and this placeholder feeds the document <title> as
                // well as og:title and twitter:title — a date archive rendered
                // as "Month: <span>August 2026</span> | Site".
                $placeholders['%archive_title%'] = self::archive_subject();
                $placeholders['%title%'] = $placeholders['%archive_title%'];

                // A custom taxonomy archive lands here too, and %term% is the
                // name the Content Types templates give its subject.
                $queried = get_queried_object();
                if ($queried instanceof \WP_Term) {
                    $placeholders['%term%'] = (string) $queried->name;

                    // A term-filtered shop: core's archive title asks
                    // is_post_type_archive() first and says "Shop" (#1538).
                    if (is_post_type_archive()) {
                        $placeholders['%archive_title%'] = $placeholders['%term%'];
                        $placeholders['%title%'] = $placeholders['%term%'];
                    }
                }

                // %date% names the archive's subject on every archive, not
                // only a date archive. The importers fill this template from
                // the source plugin's date-archive template ("%date% %page%
                // %sep% %sitename%"), and custom taxonomy and post type
                // archives use it too; with %date% empty there, a product
                // category's title was the site name alone (#1469). On a date
                // archive the subject is the date, as before.
                $placeholders['%date%'] = $placeholders['%archive_title%'];
                break;

            case 'homepage':
                // The page template resolved for a static posts page needs the
                // page's own name; without it %title%/%page_title% would render
                // empty and collapse back to the site title.
                if (self::is_static_posts_page()) {
                    $posts_page_title = get_the_title((int) get_option('page_for_posts'));
                    $placeholders['%title%']      = $posts_page_title;
                    $placeholders['%page_title%'] = $posts_page_title;
                    $placeholders['%post_title%'] = $posts_page_title;
                }
                break;
        }

        return $placeholders;
    }

    /**
     * A Site Identity title format rendered for one context with sample
     * values, the way that context's page would print it.
     *
     * The Site Identity optimizer scores title length on this. It used to
     * resolve every format against one universal map, so %title% was always a
     * post title, %date% the current month and a token from another context
     * was kept, and the score measured titles no page prints. The context map
     * here mirrors get_title_placeholders() with sample subjects, and the
     * result goes through process_title_template(), so the unresolved-token
     * strip and the separator cleanup are the front end's own.
     *
     * @since 2.19.0
     *
     * @param string $template Title format.
     * @param string $context  Context: homepage, post, page, category, tag,
     *                         author, search or archive.
     * @param array  $settings Site Identity settings.
     * @return string Sample title.
     */
    public static function sample_title(string $template, string $context, array $settings): string {
        $placeholders = array_merge(
            self::base_title_placeholders($settings),
            self::sample_title_placeholders($context)
        );

        return self::process_title_template($template, $placeholders);
    }

    /**
     * Sample values for the tokens a context resolves, keyed as in
     * get_title_placeholders(). A token that context does not set is left
     * out, so the sample drops it as the page does.
     *
     * @since 2.19.0
     *
     * @param string $context Context key.
     * @return array<string, string>
     */
    private static function sample_title_placeholders(string $context): array {
        $author = 'Jane Doe';

        switch ($context) {
            case 'post':
            case 'page':
                $title = 'post' === $context
                    ? 'How to Optimize Your Website for Better SEO Results'
                    : 'About Our Company';

                $placeholders = [
                    '%post_title%'  => $title,
                    '%page_title%'  => $title,
                    '%title%'       => $title,
                    '%date%'        => gmdate('F j, Y'),
                    '%author%'      => $author,
                    '%author_name%' => $author,
                ];

                // Only a post has categories.
                if ('post' === $context) {
                    $placeholders['%category%'] = 'SEO Tips';
                }

                return $placeholders;

            case 'category':
                return self::term_name_placeholders('category', 'SEO Tips');

            case 'tag':
                return self::term_name_placeholders('tag', 'On-Page SEO');

            case 'author':
                return ['%author_name%' => $author, '%author%' => $author, '%title%' => $author];

            case 'search':
                return ['%search_term%' => 'keyword research', '%title%' => 'keyword research'];

            case 'archive':
                // A date archive, the commonest kind: its subject is the date.
                $period = gmdate('F Y');

                return ['%archive_title%' => $period, '%title%' => $period, '%date%' => $period];

            default:
                return [];
        }
    }

    /**
     * Placeholders every title template can use, whatever the context.
     *
     * @since 2.17.0
     *
     * @param array $settings Site Identity settings.
     * @return array<string, string> Placeholder values.
     */
    private static function base_title_placeholders(array $settings): array {
        $separator = self::get_title_separator($settings['title_separator'] ?? 'pipe');

        return [
            // first_non_empty(), not `??`: Site Identity persists these as ''
            // rather than leaving them unset, and '' is not null — so the
            // null-coalesce stopped dead on the empty string and the WordPress
            // fallback was unreachable. A site with a tagline set in Settings →
            // General rendered "%site_description%" as nothing (#398). This is
            // the same reasoning first_non_empty()'s own docblock records.
            '%site_title%' => self::first_non_empty($settings['site_name'] ?? '', get_bloginfo('name')),
            '%site_name%' => self::first_non_empty($settings['site_name'] ?? '', get_bloginfo('name')),
            '%site_description%' => self::first_non_empty($settings['site_description'] ?? '', get_bloginfo('description')),
            '%tagline%' => self::first_non_empty($settings['tagline'] ?? '', get_bloginfo('description')),
            // The Content Types templates and the Site Name help text spell
            // it %sitename%, so a Site Identity format typed the same way
            // used to print the token literally (#1330).
            '%sitename%' => self::first_non_empty($settings['site_name'] ?? '', get_bloginfo('name')),
            '%separator%' => ' ' . $separator . ' ',
            '%sep%' => ' ' . $separator . ' ',
            // Page-relative, filled in by the contexts that have a date: a post
            // or page has its publish date, a date archive its own period. It
            // used to be the current month on every page, which put "October
            // 2026" into the title of a category archive (#1330).
            '%date%' => '',
            // The current year, month, day and date, which every page has
            // (#1472).
        ] + \ThinkRank\SEO\Pattern_Resolver::current_date_placeholders();
    }

    /**
     * The name placeholders of a category or tag archive.
     *
     * @since 2.17.0
     *
     * @param string $context 'category' or 'tag'.
     * @param string $name    Term name.
     * @return array<string, string> Placeholder values.
     */
    private static function term_name_placeholders(string $context, string $name): array {
        // %title% and %term% are the Content Types names for the same value
        // (Pattern_Resolver resolves both on a term), so a Site Identity
        // format written in that vocabulary resolves too (#1330).
        $aliases = ['%title%' => $name, '%term%' => $name];

        if ('category' === $context) {
            return ['%category_title%' => $name, '%category%' => $name] + $aliases;
        }

        if ('tag' === $context) {
            return ['%tag_title%' => $name, '%tag%' => $name] + $aliases;
        }

        // %date% as the live archive resolves it there (#1469).
        return ['%archive_title%' => $name, '%date%' => $name] + $aliases;
    }

    /**
     * The <title> a term archive prints while the term has no SEO title.
     *
     * The term edit screen previews this when its SEO Title field is empty. It
     * used to preview the bare term name, while the archive printed the Site
     * Identity template ("Clothing - Media Wipe"), because nothing passed the
     * template to the screen (#1217). This follows the same chain as
     * override_document_title() on a term archive: the taxonomy's Global SEO
     * title template when one is set (#1425), then the Site Identity category,
     * tag or archive template, and without one WordPress's own "Name - Site".
     *
     * On a custom taxonomy the archive's %archive_title% is the term name as
     * WordPress prints it, so filters on `single_term_title` can change it on
     * the live page; the preview uses the stored name.
     *
     * @since 2.17.0
     *
     * @param \WP_Term $term Term.
     * @return string Title, without markup.
     */
    public static function term_archive_fallback_title(\WP_Term $term): string {
        // The taxonomy's own template comes first, as on the archive (#1425).
        $taxonomy_title = \ThinkRank\SEO\Archive_Templates::term_title($term);
        if ('' !== $taxonomy_title) {
            return self::strip_title_tags($taxonomy_title);
        }

        $name     = (string) $term->name;
        $identity = new \ThinkRank\SEO\Site_Identity_Manager();
        $settings = $identity->get_settings('site');

        if (!empty($settings['enabled'] ?? true)) {
            $context  = self::term_archive_context($term);
            $template = (string) ($settings[$context . '_title'] ?? '');
            if ('archive' === $context) {
                $template = self::archive_title_template($template);
            }

            if ('' !== trim($template)) {
                $title = self::process_title_template(
                    $template,
                    array_merge(self::base_title_placeholders($settings), self::term_name_placeholders($context, $name))
                );

                if ('' !== $title) {
                    return self::strip_title_tags($title);
                }
            }
        }

        // What wp_get_document_title() prints for a term archive when no
        // ThinkRank title applies.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, not ours to name.
        $separator = (string) apply_filters('document_title_separator', '-');

        return self::strip_title_tags(
            wptexturize(implode(' ' . $separator . ' ', array_filter([$name, (string) get_bloginfo('name')])))
        );
    }

    /**
     * The meta description a term archive prints while the term has none.
     *
     * Same chain as get_meta_description() on a term archive: the taxonomy's
     * description template (#1425), the term's own description, then the Site
     * Identity default meta description. Empty when
     * the archive prints no description at all.
     *
     * @since 2.17.0
     *
     * @param \WP_Term $term Term.
     * @return string Description, or ''.
     */
    public static function term_archive_fallback_description(\WP_Term $term): string {
        // The taxonomy's description template comes first, as on the archive
        // (#1425).
        $templated = \ThinkRank\SEO\Archive_Templates::term_description($term);
        if ('' !== $templated) {
            return $templated;
        }

        $description = \ThinkRank\Core\Seo_Text::plain_text((string) $term->description);
        if ('' !== $description) {
            return \ThinkRank\Core\Seo_Text::trim_to_length($description);
        }

        $identity = new \ThinkRank\SEO\Site_Identity_Manager();
        $settings = $identity->get_settings('site');
        if (empty($settings['enabled'] ?? true)) {
            return '';
        }

        return trim((string) ($settings['default_meta_description'] ?? ''));
    }

    /**
     * The title context a term's archive renders in: detect_current_context()
     * reports category and post_tag archives as 'category' and 'tag', and
     * every other taxonomy as a generic 'archive'.
     *
     * @since 2.17.0
     *
     * @param \WP_Term $term Term.
     * @return string 'category', 'tag' or 'archive'.
     */
    private static function term_archive_context(\WP_Term $term): string {
        if ('category' === $term->taxonomy) {
            return 'category';
        }

        if ('post_tag' === $term->taxonomy) {
            return 'tag';
        }

        return 'archive';
    }

    /**
     * Whether this request is a static posts page rather than the front page.
     *
     * @since 2.0.1
     *
     * @return bool
     */
    private static function is_static_posts_page(): bool {
        return is_home() && !is_front_page() && (int) get_option('page_for_posts') > 0;
    }

    /**
     * The shop page's ID, when this request is the shop and not the front page.
     *
     * A shop page set as the front page is the homepage, and keeps its values.
     * A product search also answers is_shop(), but it is a search, so every
     * search would print the shop page's title (#1509). A term filter does too
     * (`/shop/?product_cat=hoodies`), and that page is the term's (#1538).
     *
     * @since 2.21.0
     *
     * @return int Page ID, 0 otherwise.
     */
    public static function shop_page_id(): int {
        if (!function_exists('is_shop') || !is_shop() || is_search() || is_tax() || is_front_page()) {
            return 0;
        }

        $page_id = (int) wc_get_page_id('shop');

        return $page_id > 0 && get_post($page_id) instanceof \WP_Post ? $page_id : 0;
    }

    /**
     * Process title template with placeholders
     *
     * The separator cleanup (legacy pipe, doubled separators, a trailing
     * separator) is meant for the template's own text. It used to run after
     * the placeholders were substituted, so it rewrote the post title too: a
     * literal "|" in "Cats | Dogs" became the active separator (#982). Values
     * are now held as opaque markers while the template is tidied and put in
     * last, so nothing inside them is touched.
     *
     * @param string $template Template string
     * @param array $placeholders Placeholder values
     * @return string Processed title
     */
    private static function process_title_template(string $template, array $placeholders): string {
        // A token this context cannot resolve (%page%, %term%, a
        // Yoast %%title%%, a post token on an archive) goes before
        // substitution, decided against the placeholder map exactly as the
        // Content Types templates do. Left in, it reached <title>, og:title
        // and twitter:title as literal text (#1330, the #715 residual).
        $template = \ThinkRank\SEO\Pattern_Resolver::strip_unresolved_tokens($template, $placeholders);

        $separator = $placeholders['%separator%'] ?? ' | ';

        // Legacy templates stored a literal pipe as separator — apply the active
        // separator to them. On the template only: a pipe in a value is content.
        $template = (string) preg_replace('/\s*\|\s*/', $separator, $template);

        // Separators go in directly, since the cleanup below is about them. A
        // value that is empty goes in as nothing, so the separator it leaves
        // doubled or trailing is still tidied. Every other value is a marker.
        $substitutions = [];
        $values        = [];
        foreach ($placeholders as $key => $value) {
            $value = (string) $value;

            if ('%separator%' === $key || '%sep%' === $key) {
                $substitutions[$key] = $value;
                continue;
            }

            if ('' === trim($value)) {
                $substitutions[$key] = '';
                continue;
            }

            $marker              = "\x1A" . count($values) . "\x1A";
            $substitutions[$key] = $marker;
            $values[$marker]     = $value;
        }

        $title = strtr($template, $substitutions);

        // Collapse runs of separators left by tokens that resolved to nothing.
        // Repeated until stable: one pass merges pairs only, so three empty
        // tokens in a row ("a - - - - b") used to keep a doubled separator.
        $separator_trimmed = trim($separator);
        if ('' !== $separator_trimmed) {
            $doubled = '/\s*' . preg_quote($separator_trimmed, '/') . '\s*' . preg_quote($separator_trimmed, '/') . '\s*/u';
            do {
                $before = $title;
                $title  = (string) preg_replace($doubled, $separator, $title);
            } while ($title !== $before);
        }

        $title = (string) preg_replace('/\s+/u', ' ', $title);

        // Leading and trailing separators, as a whole string (#972).
        $title = \ThinkRank\Core\Seo_Text::trim_separator(trim($title), $separator_trimmed);

        // The values go in last, untouched apart from the whitespace collapse
        // the whole title has always had.
        return trim((string) preg_replace('/\s+/', ' ', strtr($title, $values)));
    }

    /**
     * Get title separator symbol
     *
     * @param string $separator_type Separator type
     * @return string Separator symbol
     */
    private static function get_title_separator(string $separator_type): string {
        return \ThinkRank\SEO\Site_Identity_Manager::$title_separators[$separator_type]['symbol'] ?? \ThinkRank\SEO\Site_Identity_Manager::$title_separators['pipe']['symbol'];
    }

    /**
     * Whether a post's body must not be read for a public surface.
     *
     * Deriving metadata from `post_content` publishes that content to everyone
     * who requests the URL — and to every crawler and link-preview unfurler
     * that reads og:description — while the page itself still shows only the
     * password form, so the leak is invisible to the site owner (#363).
     *
     * This is the one thing every content reader should call before touching
     * `post_content` for output. It mirrors core: a visitor who has already
     * entered the correct password sees the body anyway, so nothing is hidden
     * from them here either.
     *
     * @param int|null $post_id Optional. Post ID. Defaults to the current post.
     * @return bool True when the body is password-gated for this visitor.
     */
    private function is_content_password_protected(?int $post_id = null): bool {
        $post_id = $post_id ?? $this->current_post_id;

        if (!$post_id) {
            return false;
        }

        $post = get_post($post_id);

        if (!$post) {
            return false;
        }

        // Guarded for the same reason the schema path guards it: this class is
        // also exercised outside a full front-end request.
        return function_exists('post_password_required') && post_password_required($post);
    }

    /**
     * The current post's excerpt, as far as a logged-out visitor may read it.
     *
     * @since 2.21.4
     * @return string
     */
    private function public_excerpt(): string {
        $post = get_post($this->current_post_id ?: null);

        return $post instanceof \WP_Post ? \ThinkRank\SEO\Content_Access::excerpt($post) : '';
    }

    /**
     * Whether $description is the post's or term's own saved meta description
     * (with any variable tags resolved), rather than one ThinkRank derived.
     *
     * @since 2.26.2
     *
     * @param string|null $description What get_meta_description() returned.
     * @return bool
     */
    private function is_authored_description(?string $description): bool {
        return null !== $description
            && '' !== $description
            && $this->has_thinkrank_metadata()
            && $description === (string) ($this->current_metadata['description'] ?? '');
    }

    /**
     * Get meta description with fallback system
     * Priority: Post-specific metadata > Global SEO templates > Site Identity templates > WordPress defaults
     *
     * @return string|null Meta description or null if none available
     */
    private function get_meta_description(): ?string {
        // First priority: Post-specific ThinkRank metadata
        if ($this->has_thinkrank_metadata() && !empty($this->current_metadata['description'])) {
            return $this->current_metadata['description'];
        }

        // Second priority: Global SEO description template
        $global_seo_description = $this->get_global_seo_description();
        if ($global_seo_description) {
            return $global_seo_description;
        }

        // The taxonomy's or post type archive's own description template,
        // ahead of the term or post type description it can name with
        // %term_description% (#1425).
        $archive_template_description = $this->get_archive_template_value('description');
        if ('' !== $archive_template_description) {
            return $archive_template_description;
        }

        // Archive contexts: derive the description from the archive itself
        // (term description, post type description, author bio)
        $archive_description = $this->get_archive_meta_description();
        if ($archive_description) {
            return $archive_description;
        }

        // The blog-index homepage's own description (Site Identity
        // homepage_description, #897), in the same vocabulary as its title. A
        // static front page is a page, and its description is set on it.
        if (is_front_page() && is_home() && $this->site_identity_data && $this->site_identity_data['enabled']) {
            $identity = $this->site_identity_settings();
            $template = trim((string) ($identity['homepage_description'] ?? ''));
            if ($template !== '') {
                $homepage_description = trim($this->process_title_template($template, $this->get_title_placeholders()));
                if ($homepage_description !== '') {
                    return $homepage_description;
                }
            }
        }

        // Third priority: Site Identity default meta description
        if ($this->site_identity_data && $this->site_identity_data['enabled']) {
            $settings = $this->site_identity_settings();
            $default_description = $settings['default_meta_description'] ?? '';

            if (!empty($default_description)) {
                return $default_description;
            }
        }

        // Fourth priority: the authored excerpt. WooCommerce keeps a product's
        // short description here, and og:description and twitter:description
        // already use it, so a product with only a short description had both
        // of those and no meta description (#1355). An authored excerpt is
        // written for public consumption, so it is used on a protected post
        // too, as the social tags and %excerpt% do (#973).
        if (is_singular() && $this->current_post_id) {
            $excerpt = \ThinkRank\SEO\Pattern_Resolver::excerpt_text((string) get_post_field('post_excerpt', $this->current_post_id));
            if ('' !== $excerpt) {
                return $excerpt;
            }
        }

        // Fifth priority: Generate from content for posts/pages.
        // Never for a password-protected post — deriving the description from a
        // gated body published its first ~25 words in the page head, and the
        // same value is reused for og:description and twitter:description, so
        // one unguarded read leaked through three tags (#363).
        if (is_singular() && $this->current_post_id && !$this->is_content_password_protected()) {
            // Not the raw column: a Bricks page discards `post_content`, so
            // whatever is still stored there is invisible — and this one value
            // becomes the meta, og: and twitter: descriptions (#651). And only
            // text a logged-out visitor reads on the page.
            $described = get_post($this->current_post_id);
            $excerpt   = $described instanceof \WP_Post
                ? \ThinkRank\SEO\Content_Access::derived_description($described)
                : '';
            if ('' !== $excerpt) {
                return $excerpt;
            }
        }

        // Sixth priority: Site description for homepage
        if (is_home() || is_front_page()) {
            $site_description = get_bloginfo('description');
            if (!empty($site_description)) {
                return $site_description;
            }
        }

        return null;
    }

    /**
     * Get a meta description for archive contexts.
     *
     * Post type archives use the post type's description, taxonomy archives
     * the term description, author archives the author bio. Returns null for
     * non-archive contexts so the regular fallback chain continues.
     *
     * @return string|null Archive description or null when not applicable
     */
    private function get_archive_meta_description(): ?string {
        // A search filtered to a post type or a term is not that archive (#1509).
        if (is_search()) {
            return null;
        }

        $description = '';

        // Author archives are intentionally excluded — Author_Archives_Manager
        // outputs its own template-based meta description on wp_head.
        if (is_post_type_archive() && !is_tax()) {
            $post_type_object = get_queried_object();
            if ($post_type_object instanceof \WP_Post_Type && !empty($post_type_object->description)) {
                $description = $post_type_object->description;
            }
        } elseif (is_category() || is_tag() || is_tax()) {
            $description = term_description() ?: '';
        }

        $description = \ThinkRank\Core\Seo_Text::plain_text((string) $description);
        if ($description === '') {
            return null;
        }

        // Measure and cut in CHARACTERS. strlen() counts bytes, so a Thai or
        // CJK description tripped this limit at a third of its length, and
        // wp_trim_words() then cut by a unit the locale chooses — 25 words in
        // English, 25 characters in Thai (#687).
        $description = \ThinkRank\Core\Seo_Text::trim_to_length($description);

        return $description;
    }

    /**
     * Get description from Global SEO settings for current post type
     *
     * @return string|null Generated description or null if no Global SEO template available
     */
    private function get_global_seo_description(): ?string {
        // Only apply Global SEO to singular posts/pages
        if (!is_singular()) {
            return null;
        }

        $post_type = get_post_type();
        if (!$post_type) {
            return null;
        }

        // Get Global SEO settings for this post type
        $global_seo_settings = $this->get_global_seo_settings($post_type);
        if (empty($global_seo_settings['description'])) {
            return null;
        }

        $description = $this->resolve_global_seo_template((string) $global_seo_settings['description']);

        // Ensure description doesn't exceed recommended length (160 characters)
        // Measure and cut in CHARACTERS. strlen() counts bytes, so a Thai or
        // CJK description tripped this limit at a third of its length, and
        // wp_trim_words() then cut by a unit the locale chooses — 25 words in
        // English, 25 characters in Thai (#687).
        $description = \ThinkRank\Core\Seo_Text::trim_to_length($description);

        return $description;
    }

    /**
     * Output site-wide schema markup with priority system
     *
     * Priority: Schema Manager > Site Identity (like Twitter Cards approach)
     *
     * @return void
     */
    public function output_site_schema_markup(): void {
        $has_site_entity_output = false;
        $has_website_schema = false;

        // The master switch on Essential SEO -> Schema Manager, resolved with
        // the Content Type Matrix the way render() resolves it. Until #461 the
        // switch was never read here, so turning schema off left every deployed
        // entity on the page. Reading it on its own afterwards meant a type
        // set to On still lost its site-wide entities while the switch was off
        // (#1335). Bail before touching the graph.
        if (!Schema_Graph::output_allowed()) {
            return;
        }

        // PRIORITY 1: Always output site-wide schemas (Organization, Website, LocalBusiness, Person)
        if ($this->schema_manager) {
            $site_wide_schemas = $this->schema_manager->get_deployed_schemas('site', null);

            if (!empty($site_wide_schemas)) {
                // On a site that represents a person, a deployed site-wide
                // Person IS the site entity. Added as an ordinary supporting
                // node it reached the graph as #person but was never marked
                // as the site's, so Article kept its inline Organization
                // publisher; only the Site Identity fallback below, skipped
                // once the Person is deployed, did that marking (#1792).
                $site_person_pending = self::represents_person($this->site_identity_settings());

                foreach ($site_wide_schemas as $schema_type => $schema_info) {
                    /**
                     * A deployed site-wide node on its way to the page.
                     *
                     * The node is a snapshot from Deploy time, so its free text
                     * is in the default language. The multilingual integration
                     * swaps the translated Organization description in here
                     * (#1608).
                     *
                     * @param array  $node        Deployed schema node.
                     * @param string $schema_type Schema type the row is stored under.
                     */
                    $node = apply_filters('thinkrank_deployed_site_schema', $schema_info['data'], (string) $schema_type);
                    $node = self::claim_site_organization(is_array($node) ? $node : $schema_info['data'], (string) $schema_type);

                    if ($site_person_pending && self::is_person_node($node, (string) $schema_type)) {
                        Schema_Graph::instance()->add_site_person($node);
                        $site_person_pending = false;
                        continue;
                    }

                    Schema_Graph::instance()->add_supporting($node, (string) $schema_type);
                }
                $has_site_entity_output = self::schemas_include_site_entity($site_wide_schemas);
                $has_website_schema = isset($site_wide_schemas['WebSite']);
            }
        }

        // The homepage always gets a WebSite schema (with a SearchAction) so
        // search engines can associate the site name and sitelinks searchbox —
        // unless the Schema Manager already deployed one.
        if ((is_front_page() || is_home()) && !$has_website_schema) {
            $website_schema = $this->generate_website_schema();

            /**
             * Filter the default homepage WebSite schema before output.
             *
             * @since 1.16.0
             *
             * @param array $website_schema WebSite schema array ([] suppresses output).
             */
            $website_schema = apply_filters('thinkrank_website_schema', $website_schema);

            if (!empty($website_schema)) {
                Schema_Graph::instance()->add_supporting($website_schema, 'WebSite');
            }
        }

        // PRIORITY 2: Also output page-specific schemas (Article, HowTo, FAQ, etc.) on individual posts/pages
        if ($this->schema_manager && (is_single() || is_page())) {
	        $context_id   = get_the_ID();
	        $context_type = \ThinkRank\SEO\Schema_Management_System::context_type_for_post_type( (string) get_post_type( $context_id ) );

            $page_specific_schemas = $this->schema_manager->get_deployed_schemas($context_type, $context_id);

            if (!empty($page_specific_schemas)) {
                // Every deployed schema is rendered, on every plan. How many a
                // page carries is decided when schemas are activated in the
                // editor, not trimmed here by plan (#673).

                /**
                 * Filter the page-specific schemas rendered on the current page.
                 *
                 * @param array  $page_specific_schemas Deployed schemas keyed by schema type.
                 * @param string $context_type          Context type (post, page, product, site).
                 * @param int    $context_id            Post ID.
                 */
                $page_specific_schemas = apply_filters(
                    'thinkrank_page_schemas_to_render',
                    $page_specific_schemas,
                    $context_type,
                    $context_id
                );

                // A deployed node is a snapshot from Deploy time and outranks
                // the automatic node, so page and article types would publish
                // a frozen excerpt, publish date, modified date and headline
                // instead of the post's current ones (#1707). Give them the
                // live values, as the automatic node has.
                $context_post = get_post($context_id);

                foreach ($page_specific_schemas as $schema_type => $schema_info) {
                    // A deployed Product is a snapshot of the SKU, prices and
                    // stock the password hides; behind the form the page keeps
                    // the automatic WebPage instead (#1555).
                    if (in_array((string) $schema_type, ['Product', 'ProductGroup'], true)
                        && \ThinkRank\Integrations\Commerce::is_password_hidden((int) $context_id)) {
                        continue;
                    }

                    $node = $schema_info['data'];

                    if ($this->global_seo_schema && $context_post instanceof \WP_Post) {
                        $node = $this->global_seo_schema->refresh_deployed_node($node, (string) $schema_type, $context_post);
                    }

                    Schema_Graph::instance()->add_primary($node, (string) $schema_type, 'schema_manager');
                }

                if (!$has_site_entity_output) {
                    $has_site_entity_output = self::schemas_include_site_entity($page_specific_schemas);
                }
            }
        }

        // Absorb FAQ content from the post body (FAQ block / Elementor widget)
        // so it merges into the graph's single FAQPage instead of each producer
        // emitting its own competing one.
        if (is_singular()) {
            $queried_post = get_post();
            if ($queried_post instanceof \WP_Post) {
                Schema_Graph::instance()->collect_post_faq($queried_post);
            }
        }

        // The deployed snapshot is exact, so the live builder never runs over
        // it. But the Site Identity fallback below emits one entity, the
        // Organization, and it used to be skipped whenever ANY row was
        // output: a site whose deployed set was a WebSite, or a post with
        // only a deployed Article, published no Organization at all and its
        // publisher could not resolve to #organization (#1006). Skip it only
        // when the Schema Manager already supplied the entity it stands in
        // for, which also keeps a deployed #organization from being doubled.
        if ($has_site_entity_output) {
            return;
        }

        // PRIORITY 2: Fall back to Site Identity schemas (like basic Twitter Cards)
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return;
        }

        $settings = $this->site_identity_settings();

        // Only output on homepage or if organization schema is enabled
        if (!is_home() && !is_front_page() && empty($settings['organization_schema'])) {
            return;
        }

        // The setup wizard asks whether the site represents a person or an
        // organization, and the importers carry the same answer over, but
        // nothing read it: a person's site published an Organization (#1332).
        // Only a saved "person" switches the entity. There is no default for
        // the key, so a site that never answered keeps its Organization.
        if (self::represents_person($settings)) {
            $schema = $this->generate_site_person_schema($settings);

            if ($schema) {
                Schema_Graph::instance()->add_site_person($schema);
            }

            return;
        }

        $schema = $this->generate_organization_schema($settings);

        if ($schema) {
            Schema_Graph::instance()->add_supporting($schema, 'Organization');
        }
    }

    /**
     * Whether the Site Identity settings say the site represents a person.
     *
     * True only for a stored "person". The key has no default, so an install
     * that never ran the wizard or an importer has no value and keeps the
     * Organization it has always published.
     *
     * @since 2.18.0
     *
     * @param array $settings Site Identity settings.
     * @return bool
     */
    private static function represents_person(array $settings): bool {
        return isset($settings['represents'])
            && 'person' === strtolower(trim((string) $settings['represents']));
    }

    /**
     * The site entity as a Person, for a site that represents one.
     *
     * Reads the Schema Manager's site-wide Person fields first, then the Site
     * Identity values, the way the Organization fallback reads its own. The
     * node carries no @id: Schema_Graph gives a site-level Person the stable
     * home_url('/#person') and merges it with a deployed Person of the same
     * name rather than doubling it.
     *
     * @since 2.18.0
     *
     * @param array $settings Site identity settings (used as fallback).
     * @return array|null Schema data, or null without a name to publish.
     */
    private function generate_site_person_schema(array $settings): ?array {
        $schema_settings = $this->schema_settings();

        $name = \ThinkRank\Core\Seo_Text::normalize_schema_name((string) $this->first_non_empty(
            $schema_settings['person_name'] ?? null,
            $settings['site_name'] ?? null,
            get_bloginfo('name')
        ));

        if ('' === $name) {
            return null;
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@type'    => 'Person',
            'name'     => $name,
            'url'      => $this->first_non_empty(
                $schema_settings['person_url'] ?? null,
                $settings['site_url'] ?? null,
                home_url('/')
            ),
        ];

        $description = \ThinkRank\Core\Seo_Text::normalize_schema_text((string) $this->first_non_empty(
            $schema_settings['person_description'] ?? null,
            $settings['site_description'] ?? null,
            get_bloginfo('description')
        ));
        if ('' !== $description) {
            $schema['description'] = $description;
        }

        $job_title = trim((string) ($schema_settings['person_job_title'] ?? ''));
        if ('' !== $job_title) {
            $schema['jobTitle'] = $job_title;
        }

        // A person has a photo rather than a logo; the Site Identity logo is
        // the only other image this site has said stands for it.
        $image = $this->first_non_empty(
            $schema_settings['person_image'] ?? null,
            $settings['logo_url'] ?? null
        );
        if (!empty($image)) {
            $schema['image'] = [
                '@type'      => 'ImageObject',
                'url'        => $image,
                'contentUrl' => $image,
            ];
        }

        $same_as = array_values(array_filter(
            array_map('trim', array_map('strval', (array) ($schema_settings['person_same_as'] ?? []))),
            static fn(string $url): bool => '' !== $url
        ));
        if (empty($same_as)) {
            $same_as = $this->site_identity_social_urls();
        }
        if (!empty($same_as)) {
            $schema['sameAs'] = $same_as;
        }

        return $schema;
    }

    /**
     * Organization types the Schema Manager can publish the site entity as.
     *
     * The values the organization_type setting offers. LocalBusiness and its
     * subtypes are recognised through Local_Business_Types_Config instead.
     *
     * @since 2.14.3
     * @var string[]
     */
    private const SITE_ENTITY_ORGANIZATION_TYPES = \ThinkRank\Config\Schema_Settings_Config::ORGANIZATION_TYPES;

    /**
     * Give the deployed Organization row the site organization's @id.
     *
     * The row is published under the Organization Type the site chose
     * (#1763). Schema_Graph places Organization and its subtypes under
     * `#organization` by type, but a LocalBusiness subtype goes to the
     * LocalBusiness slot and would lose its place as the site's organization.
     * The Site Identity fallback sets this @id for the same reason. Set at
     * output rather than stored, so it follows the current home URL.
     *
     * @since 2.25.1
     *
     * @param mixed  $node        Deployed node.
     * @param string $schema_type The row's schema type.
     * @return array
     */
    private static function claim_site_organization($node, string $schema_type): array {
        $node = is_array($node) ? $node : [];

        if ('Organization' === $schema_type && !empty($node) && empty($node['@id'])) {
            $node['@id'] = home_url('/#organization');
        }

        return $node;
    }

    /**
     * Whether a deployed site-wide node is a Person.
     *
     * The row's schema type and the node's own @type are both read, as
     * schemas_include_site_entity() reads them.
     *
     * @since 2.26.0
     *
     * @param array  $node        Deployed node.
     * @param string $schema_type The row's schema type.
     * @return bool
     */
    private static function is_person_node(array $node, string $schema_type): bool {
        if (empty($node)) {
            return false;
        }

        return 'Person' === $schema_type || in_array('Person', (array) ($node['@type'] ?? []), true);
    }

    /**
     * Whether deployed schemas already describe the site's own entity.
     *
     * The entity is what the Site Identity Organization fallback stands in
     * for: an Organization (or one of its configurable subtypes), a Person,
     * or a LocalBusiness of any subtype. Both the row's schema type and the
     * node's resolved @type are checked, since a LocalBusiness row is
     * published as "Dentist" and an Organization row can carry a subtype.
     *
     * @since 2.14.3
     *
     * @param array $schemas Deployed schemas keyed by schema type, each with a 'data' node.
     * @return bool
     */
    private static function schemas_include_site_entity(array $schemas): bool {
        foreach ($schemas as $schema_type => $schema_info) {
            $types = [(string) $schema_type];

            if (is_array($schema_info) && is_array($schema_info['data'] ?? null) && isset($schema_info['data']['@type'])) {
                $types = array_merge($types, (array) $schema_info['data']['@type']);
            }

            foreach ($types as $type) {
                if (!is_string($type)) {
                    continue;
                }

                if (
                    'Person' === $type
                    || in_array($type, self::SITE_ENTITY_ORGANIZATION_TYPES, true)
                    || \ThinkRank\Config\Local_Business_Types_Config::is_local_business($type)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Generate the default WebSite schema for the homepage.
     *
     * Includes a SearchAction potentialAction so search engines can surface a
     * sitelinks searchbox, mirroring what Rank Math/Yoast output by default.
     *
     * @return array WebSite schema
     */
    private function generate_website_schema(): array {
        $settings = $this->site_identity_settings();

        $schema = [
            '@context' => 'https://schema.org',
            '@type'    => 'WebSite',
            '@id'      => home_url('/#website'),
            // The site name is stored esc_html()'d too, like the tagline below.
            'name'     => \ThinkRank\Core\Seo_Text::normalize_schema_name(
                (string) (!empty($settings['site_name']) ? $settings['site_name'] : get_bloginfo('name'))
            ),
            'url'      => home_url('/'),
        ];

        $description = !empty($settings['site_description']) ? $settings['site_description'] : get_bloginfo('description');
        // The tagline is stored esc_html()'d by sanitize_option(), so a site
        // called "Fish & Chips" published `&amp;` literally in its WebSite
        // node; nothing decodes JSON-LD downstream.
        $description = \ThinkRank\Core\Seo_Text::normalize_schema_text((string) $description);
        if (!empty($description)) {
            $schema['description'] = $description;
        }

        // Site Identity has accepted an alternate name since the setup wizard
        // shipped, and the MCP ability describes it as "published as schema
        // alternateName" — but no producer ever read it, so the promise was
        // false and every imported Yoast/Rank Math value sat unused (#692).
        $alternate_name = \ThinkRank\SEO\Site_Identity_Manager::alternate_name_for_schema($settings['alternate_name'] ?? null);
        if (null !== $alternate_name) {
            $schema['alternateName'] = $alternate_name;
        }

        // The sitelinks searchbox switch was honoured only for a deployed
        // WebSite row; this live fallback added potentialAction unconditionally,
        // so website_enable_search = 0 still shipped the SearchAction (#688).
        // Absent means not configured, which stays enabled. The switch and the
        // custom search URL go through the same helper the deployed WebSite
        // uses, so the two paths cannot drift apart again (#1009).
        $schema_settings = $this->schema_settings();

        $search_action = \ThinkRank\SEO\Schema_Builder::website_search_action($schema_settings);
        if (null !== $search_action) {
            $schema['potentialAction'] = $search_action;
        }

        return $schema;
    }

    /**
     * Generate organization schema markup
     *
     * Priority: Schema Manager organization settings > Site Identity settings
     *
     * @param array $settings Site identity settings (used as fallback)
     * @return array|null Schema data or null if insufficient data
     */
    private function generate_organization_schema(array $settings): ?array {
        // PRIORITY 1: Get Schema Manager organization settings
        $schema_settings = $this->schema_settings();

        // Determine organization values (Schema Manager > Site Identity > WordPress default).
        // Use first_non_empty() rather than ??: these settings keys are always present
        // and default to an empty string, so a ?? chain would stop dead on '' and never
        // reach the WordPress fallback.
        $org_name = $this->first_non_empty(
            $schema_settings['organization_name'] ?? null,
            $settings['site_name'] ?? null,
            get_bloginfo('name')
        );

        $org_url = $this->first_non_empty(
            $schema_settings['organization_url'] ?? null,
            $settings['site_url'] ?? null,
            home_url()
        );

        $org_description = $this->first_non_empty(
            $schema_settings['organization_description'] ?? null,
            $settings['site_description'] ?? null,
            get_bloginfo('description')
        );

        // Stored esc_html()'d by sanitize_option(), so "Fish & Chips" was
        // published as `Fish &amp; Chips` (#976). Same for the description.
        $org_name        = \ThinkRank\Core\Seo_Text::normalize_schema_name((string) $org_name);
        $org_description = \ThinkRank\Core\Seo_Text::normalize_schema_text((string) $org_description);

        if (empty($org_name)) {
            return null;
        }

        // Determine organization type (Schema Manager setting or default).
        // Only a type ThinkRank offers is published: the setting used to be
        // a free string over MCP, and whatever it held became the @type
        // verbatim (#1344).
        $org_type = $schema_settings['organization_type'] ?? 'Organization';
        if (!\ThinkRank\Config\Schema_Settings_Config::is_organization_type($org_type)) {
            $org_type = 'Organization';
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => $org_type,
            '@id' => home_url('/#organization'),
            'name' => $org_name,
            'url' => $org_url,
        ];

        // Add description if available
        if (!empty($org_description)) {
            $schema['description'] = $org_description;
        }

        // Add logo if available with proper ImageObject structure
        // Priority: Schema Manager logo > Site Identity logo. first_non_empty()
        // rather than ??: organization_logo is always present and defaults to
        // '', which stopped a ?? chain before the Site Identity logo (#1010).
        $logo_url = $this->first_non_empty(
            $schema_settings['organization_logo'] ?? null,
            $settings['logo_url'] ?? null
        );

        if (!empty($logo_url)) {
            $schema['logo'] = [
                '@type' => 'ImageObject',
                '@id' => home_url('/#logo'),
                'url' => $logo_url,
                'contentUrl' => $logo_url,
                'caption' => $org_name . ' Logo'
            ];

            // Also add as image property
            $schema['image'] = $schema['logo'];
        }

        // Add social media accounts if available
        // Priority: Schema Manager social profiles > Site Identity social profiles
        $social_urls = [];

        // Check Schema Manager organization social profiles first
        if (!empty($schema_settings['organization_social_facebook'])) {
            $social_urls[] = $schema_settings['organization_social_facebook'];
        }
        if (!empty($schema_settings['organization_social_twitter'])) {
            $twitter_url = $schema_settings['organization_social_twitter'];
            // Ensure it's a full URL
            if (strpos($twitter_url, 'http') !== 0) {
                $twitter_url = 'https://twitter.com/' . ltrim($twitter_url, '@');
            }
            $social_urls[] = $twitter_url;
        }
        if (!empty($schema_settings['organization_social_linkedin'])) {
            $social_urls[] = $schema_settings['organization_social_linkedin'];
        }
        if (!empty($schema_settings['organization_social_instagram'])) {
            $social_urls[] = $schema_settings['organization_social_instagram'];
        }
        if (!empty($schema_settings['organization_social_youtube'])) {
            $social_urls[] = $schema_settings['organization_social_youtube'];
        }
        if (!empty($schema_settings['organization_social_pinterest'])) {
            $social_urls[] = $schema_settings['organization_social_pinterest'];
        }
        if (!empty($schema_settings['organization_social_whatsapp'])) {
            $social_urls[] = $schema_settings['organization_social_whatsapp'];
        }
        if (!empty($schema_settings['organization_social_telegram'])) {
            $social_urls[] = $schema_settings['organization_social_telegram'];
        }
        if (!empty($schema_settings['organization_social_tiktok'])) {
            $social_urls[] = $schema_settings['organization_social_tiktok'];
        }

        // Fallback to Site Identity social profiles if no Schema Manager profiles
        if (empty($social_urls)) {
            $social_urls = $this->site_identity_social_urls();
        }

        if (!empty($social_urls)) {
            $schema['sameAs'] = $social_urls;
        }

        // Add contact information if available
        // Priority: Schema Manager contact info > Site Identity contact info
        if (!empty($schema_settings['organization_contact_phone']) || !empty($schema_settings['organization_contact_email'])) {
            $contact_point = [
                '@type' => 'ContactPoint',
                'contactType' => $schema_settings['organization_contact_type'] ?? 'customer service'
            ];

            if (!empty($schema_settings['organization_contact_phone'])) {
                $contact_point['telephone'] = $schema_settings['organization_contact_phone'];
            }

            if (!empty($schema_settings['organization_contact_email'])) {
                $contact_point['email'] = $schema_settings['organization_contact_email'];
            }

            if (!empty($schema_settings['organization_contact_hours'])) {
                $contact_point['hoursAvailable'] = $schema_settings['organization_contact_hours'];
            }

            $schema['contactPoint'] = $contact_point;
        } elseif (!empty($settings['contact_email'])) {
            // Fallback to Site Identity contact email
            $schema['email'] = $settings['contact_email'];
        }

        return $schema;
    }

    /**
     * The social profile URLs set in Site Identity, for the site entity's sameAs.
     *
     * Shared by the Organization and Person fallbacks.
     *
     * @since 2.18.0
     * @return string[]
     */
    private function site_identity_social_urls(): array {
        $social_urls = [];

        if (empty($this->site_identity_data['social'])) {
            return $social_urls;
        }

        $social_data = $this->site_identity_data['social'];

        if (!empty($social_data['facebook_url'])) {
            $social_urls[] = $social_data['facebook_url'];
        }
        if (!empty($social_data['twitter_username'])) {
            $twitter_url = 'https://twitter.com/' . ltrim($social_data['twitter_username'], '@');
            $social_urls[] = $twitter_url;
        }
        if (!empty($social_data['linkedin_url'])) {
            $social_urls[] = $social_data['linkedin_url'];
        }
        if (!empty($social_data['instagram_url'])) {
            $social_urls[] = $social_data['instagram_url'];
        }
        if (!empty($social_data['youtube_url'])) {
            $social_urls[] = $social_data['youtube_url'];
        }

        return $social_urls;
    }

    /**
     * Return the first value that is a non-empty (after trim) string.
     *
     * Settings keys such as organization_url are always present and default to
     * an empty string, so the null-coalescing operator (??) cannot be used to
     * build a fallback chain: '' is not null and would short-circuit the chain.
     * This helper skips empty strings and returns the first real value, falling
     * back to '' when none qualify.
     *
     * @param string|null ...$values Candidate values in priority order.
     * @return string First non-empty value, or '' if none.
     */
    private static function first_non_empty(...$values): string {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }
        return '';
    }

    /**
     * Output breadcrumb schema markup
     *
     * @return void
     */
    public function output_breadcrumb_schema(): void {
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return;
        }

        // A breadcrumb trail for a URL that does not exist, or for a search
        // results page, describes nothing — and the plugin already emits no
        // canonical on either (#471).
        if (is_404() || is_search()) {
            return;
        }

        $settings = $this->site_identity_settings();

        // Only output if breadcrumbs are enabled
        if (empty($settings['breadcrumbs_enabled'])) {
            return;
        }

        // Schema Manager's own breadcrumb switch. Only Site Identity's
        // breadcrumbs_enabled was consulted here, so enable_breadcrumbs_schema
        // = 0 removed a deployed BreadcrumbList row and left this live one
        // emitting the node anyway (#688). Absent means not configured, which
        // stays enabled.
        if ($this->schema_manager) {
            $schema_settings = $this->schema_settings();

            if (array_key_exists('enable_breadcrumbs_schema', $schema_settings)
                && empty($schema_settings['enable_breadcrumbs_schema'])) {
                return;
            }
        }

        $breadcrumbs = $this->generate_breadcrumbs($settings);

        if (!empty($breadcrumbs['schema'])) {
            Schema_Graph::instance()->add_supporting($breadcrumbs['schema'], 'BreadcrumbList');
        }
    }

    /**
     * Emit everything ThinkRank collected for this request as one linked @graph.
     *
     * Runs after every producer has registered (site schema 7, breadcrumbs 8,
     * Global SEO 15), so the graph can arbitrate between them.
     *
     * @since 1.32.0
     * @return void
     */
    public function output_schema_graph(): void {
        Schema_Graph::instance()->render();
    }

    /**
     * Output closing comment for ThinkRank SEO
     *
     * @return void
     */
    public function output_closing_comment(): void {
        // Close only what was actually opened. has_seo_output() is true on
        // nearly every page, so testing it here printed a closing comment with
        // no matching opener whenever the meta description was empty (search
        // results, author archives without a description).
        if (self::$opening_comment_output) {
            echo "<!-- /ThinkRank SEO -->\n";
        }
    }

    /**
     * Print the opening ThinkRank comment, once per request.
     *
     * Public and static so Author_Archives_Manager — which prints its own meta
     * description on wp_head at priority 5 — opens the block through the same
     * flag the closing comment reads.
     *
     * @since 2.0.1
     * @return void
     */
    public static function note_opening_comment(): void {
        if (self::$opening_comment_output) {
            return;
        }

        echo "<!-- Search Engine Optimization by ThinkRank - https://thinkrank.ai/ -->\n";
        self::$opening_comment_output = true;
    }

    /**
     * Display breadcrumbs HTML
     *
     * @return void
     */
    public function display_breadcrumbs(): void {
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return;
        }

        $settings = $this->site_identity_settings();

        // Only display if breadcrumbs are enabled
        if (empty($settings['breadcrumbs_enabled'])) {
            return;
        }

        $breadcrumbs = $this->generate_breadcrumbs($settings);

        if (!empty($breadcrumbs['html'])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML is properly escaped in generate_breadcrumb_html method
            echo $breadcrumbs['html'];
        }
    }

    /**
     * Render breadcrumbs for the [thinkrank_breadcrumbs] shortcode
     *
     * Respects the same site-identity / breadcrumbs_enabled gates as
     * display_breadcrumbs().
     *
     * @return string Breadcrumb HTML (empty string when disabled)
     */
    public function breadcrumbs_shortcode(): string {
        ob_start();
        $this->display_breadcrumbs();
        return (string) ob_get_clean();
    }

    /**
     * Serve ThinkRank's trail where the Kadence theme prints its own
     *
     * Hooked to Kadence's `kadence_breadcrumb_html`, which carries the trail
     * its default engine built. Sites that picked Rank Math, Yoast or SEOPress
     * in Kadence never reach it. The visible trail then matches the
     * BreadcrumbList in the schema graph, primary category and SEO titles
     * included. Kadence's own trail stays when ThinkRank breadcrumbs are off,
     * and nothing is added where Kadence prints none (the front page).
     *
     * @since 2.19.1
     *
     * @param mixed $html Kadence's breadcrumb HTML.
     * @return mixed ThinkRank's breadcrumb HTML in Kadence's wrapper, or $html.
     */
    public function kadence_breadcrumb_html($html) {
        if (!is_string($html) || $html === '') {
            return $html;
        }

        $ours = $this->breadcrumbs_shortcode();
        if ($ours === '') {
            return $html;
        }

        // Same wrapper Kadence gives the Yoast and SEOPress trails, so the
        // theme's breadcrumb styles and placement still apply.
        return '<div class="kadence-breadcrumbs thinkrank-bc-wrap">' . $ours . '</div>';
    }

    /**
     * Display the hero section for the `thinkrank_hero` action hook /
     * `thinkrank_hero()` template tag.
     *
     * Gated on the Site Identity master toggle. Emits nothing when no hero
     * content (title/subtitle/CTA) is configured, so an empty hero never
     * appears on the front end.
     *
     * @return void
     */
    public function display_hero(): void {
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return;
        }

        $settings = $this->site_identity_settings();
        $html = $this->generate_hero_html($settings);

        if ($html !== '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML is escaped field-by-field in generate_hero_html().
            echo $html;
        }
    }

    /**
     * Render the hero section for the [thinkrank_hero] shortcode.
     *
     * Respects the same gates as display_hero().
     *
     * @return string Hero HTML (empty string when disabled or unconfigured)
     */
    public function hero_shortcode(): string {
        ob_start();
        $this->display_hero();
        return (string) ob_get_clean();
    }

    /**
     * Get the current hero section data without displaying it.
     *
     * @return array|null Hero data (title, subtitle, cta_text, cta_url,
     *                    background_image, html) or null when unavailable.
     */
    public function get_current_hero(): ?array {
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return null;
        }

        $settings = $this->site_identity_settings();

        $hero = [
            'title'            => (string) ($settings['hero_title'] ?? ''),
            'subtitle'         => (string) ($settings['hero_subtitle'] ?? ''),
            'cta_text'         => (string) ($settings['hero_cta_text'] ?? ''),
            'cta_url'          => (string) ($settings['hero_cta_url'] ?? ''),
            'background_image' => (string) ($settings['hero_background_image'] ?? ''),
        ];

        // generate_hero_html() is the single source of truth for the
        // "is anything renderable?" gate (title, subtitle, or a complete CTA),
        // so defer to it rather than duplicate the check — and never expose an
        // empty hero.
        $hero['html'] = $this->generate_hero_html($settings);
        if ($hero['html'] === '') {
            return null;
        }

        return $hero;
    }

    /**
     * Build the hero section HTML from Site Identity settings.
     *
     * Every dynamic value is escaped at the point of output. Returns an empty
     * string when there is no title, subtitle, or complete CTA (text + URL).
     *
     * @param array $settings Site Identity settings
     * @return string Hero HTML, or '' when there is nothing to render
     */
    private function generate_hero_html(array $settings): string {
        $title    = trim((string) ($settings['hero_title'] ?? ''));
        $subtitle = trim((string) ($settings['hero_subtitle'] ?? ''));
        $cta_text = trim((string) ($settings['hero_cta_text'] ?? ''));
        $cta_url  = trim((string) ($settings['hero_cta_url'] ?? ''));
        $bg_image = trim((string) ($settings['hero_background_image'] ?? ''));

        // A CTA is only meaningful with both a label and a destination.
        $has_cta = ($cta_text !== '' && $cta_url !== '');

        // Don't emit an empty hero when nothing renderable is configured. A
        // background image alone — or CTA text without a URL — is not enough.
        if ($title === '' && $subtitle === '' && !$has_cta) {
            return '';
        }

        $classes = ['thinkrank-hero'];
        $style   = '';
        if ($bg_image !== '') {
            $classes[] = 'thinkrank-hero--has-image';
            $style = ' style="background-image:url(' . esc_url($bg_image) . ');"';
        }

        $html  = '<section class="' . esc_attr(implode(' ', $classes)) . '"' . $style . '>';
        $html .= '<div class="thinkrank-hero__inner">';

        if ($title !== '') {
            $html .= '<h2 class="thinkrank-hero__title">' . esc_html($title) . '</h2>';
        }

        if ($subtitle !== '') {
            $html .= '<p class="thinkrank-hero__subtitle">' . esc_html($subtitle) . '</p>';
        }

        if ($has_cta) {
            $html .= '<a class="thinkrank-hero__cta" href="' . esc_url($cta_url) . '">' . esc_html($cta_text) . '</a>';
        }

        $html .= '</div></section>';

        return $html;
    }

    /**
     * Generate breadcrumbs data
     *
     * @param array $settings Breadcrumb settings
     * @return array Breadcrumb data with HTML and schema
     */
    private function generate_breadcrumbs(array $settings): array {
        $breadcrumbs = [
            'items' => [],
            'html' => '',
            'schema' => null
        ];

        // Get breadcrumb items
        $items = $this->get_breadcrumb_items($settings);

        if (empty($items)) {
            return $breadcrumbs;
        }

        $breadcrumbs['items'] = $items;

        // Generate HTML
        $breadcrumbs['html'] = $this->generate_breadcrumb_html($items, $settings);

        // Generate schema
        $breadcrumbs['schema'] = $this->generate_breadcrumb_schema($items);

        return $breadcrumbs;
    }

    /**
     * Serve /llms.txt through PHP so the response declares UTF-8.
     *
     * Cheap guard first: every other front-end request leaves without loading
     * the manager.
     *
     * @since 1.32.0
     *
     * @return void
     */
    /**
     * Serve a ThinkRank sitemap document for this request, when it is one.
     *
     * Only acts in dynamic delivery mode. In static mode a real file exists and
     * the web server returns it without WordPress ever loading, so answering
     * here as well would mean two sources for the same bytes.
     *
     * @since 2.9.0
     *
     * @return void
     */
    public function maybe_serve_sitemap(): void {
        $filename = $this->requested_sitemap_filename();
        if ('' === $filename) {
            return;
        }

        try {
            // Read-only instance: passing false keeps it from registering a
            // second copy of the auto-generation hooks.
            $generator = new \ThinkRank\SEO\Sitemap_Generator(false);
            $settings  = $generator->get_settings('site');

            if (empty($settings['enabled'])) {
                return;
            }

            if ('dynamic' !== $generator->resolve_delivery_mode($settings)) {
                return;
            }

            if (!$generator->publishes_document_name($filename, $settings)) {
                return;
            }

            $xml = $generator->render_document($filename, $settings);
        } catch (\Throwable $e) {
            // A failed render must not replace the sitemap with a fatal. Leave
            // the request alone so WordPress answers as it otherwise would.
            return;
        }

        if (!is_string($xml) || '' === trim($xml)) {
            return;
        }

        status_header(200);
        header('Content-Type: application/xml; charset=UTF-8');
        header('X-Robots-Tag: noindex, follow', true);

        // Built XML, escaped by the builders as they assemble it; escaping the
        // document here would corrupt it.
        echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /**
     * The sitemap file name this request is asking for, if it looks like one.
     *
     * Deliberately a cheap shape test. Whether the site actually publishes the
     * name is settled by the caller against the generator, so that a request
     * for someone else's sitemap is never answered here.
     *
     * @since 2.9.0
     *
     * @return string File name, or '' when this is not a sitemap request.
     */
    private function requested_sitemap_filename(): string {
        if (empty($_SERVER['REQUEST_URI'])) {
            return '';
        }

        $path = wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
        if (!is_string($path) || '' === $path) {
            return '';
        }

        // Strip the install's home path so subdirectory installs match too.
        $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if ('' !== $home_path && '/' !== $home_path && 0 === strpos($path, $home_path)) {
            $path = substr($path, strlen($home_path));
        }

        $candidate = strtolower(trim($path, '/'));

        // One path segment ending in .xml. Anything nested is not a file we
        // publish to the web root.
        if ('' === $candidate || strpos($candidate, '/') !== false) {
            return '';
        }

        return substr($candidate, -4) === '.xml' ? $candidate : '';
    }

    public function maybe_serve_llms_txt(): void {
        if (!$this->is_llms_txt_request()) {
            return;
        }

        if (!class_exists('ThinkRank\\SEO\\LLMs_Txt_Manager')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-llms-txt-manager.php';
        }

        $manager = new \ThinkRank\SEO\LLMs_Txt_Manager();
        $manager->serve_llms_txt();
    }

    /**
     * Whether the current request is for /llms.txt.
     *
     * @since 1.32.0
     *
     * @return bool
     */
    private function is_llms_txt_request(): bool {
        if (empty($_SERVER['REQUEST_URI'])) {
            return false;
        }

        $path = wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
        if (!is_string($path) || '' === $path) {
            return false;
        }

        // Strip the install's home path so subdirectory installs match too.
        $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if ('' !== $home_path && '/' !== $home_path && 0 === strpos($path, $home_path)) {
            $path = substr($path, strlen($home_path));
        }

        return 'llms.txt' === strtolower(trim($path, '/'));
    }

    /**
     * Filter WordPress robots.txt output
     *
     * robots_txt is a public filter, so an earlier callback can hand over null
     * or another non-string. Both arguments are untyped and read as strings
     * here so that cannot fatal (#1455).
     *
     * @param mixed $output    The robots.txt output so far, normally a string.
     * @param mixed $is_public Whether the site is public.
     * @return string Modified robots.txt content
     */
    public function filter_robots_txt($output, $is_public): string {
        $output    = is_scalar($output) ? (string) $output : '';
        $is_public = is_scalar($is_public) ? (string) $is_public : '';

        // Only override if Site Identity is enabled and robots.txt management is enabled
        if (!$this->site_identity_data || !$this->site_identity_data['enabled']) {
            return $this->advertise_own_sitemaps($output, $is_public);
        }

        $settings = $this->site_identity_settings();
        if (empty($settings['robots_txt_enabled'])) {
            return $this->advertise_own_sitemaps($output, $is_public);
        }

        // Serve the effective content (manual textarea edit if present, else
        // auto-generated) so the live /robots.txt matches what the admin sees.
        try {
            $content = $this->site_identity_manager->render_robots_txt();

            if (!empty($content)) {
                return $content;
            }
        } catch (\Exception $e) {
            // Rendering failed - fall back to default output
        }

        // Fallback to default output if rendering fails
        return $this->advertise_own_sitemaps($output, $is_public);
    }

    /**
     * Add ThinkRank's Sitemap lines to a robots.txt ThinkRank does not manage.
     *
     * filter_wp_sitemaps_enabled() turns core's sitemap off whenever ThinkRank
     * can serve its own, and that also removes the "Sitemap:" line core writes
     * into robots.txt. With robots.txt management off (or Site Identity off)
     * nothing wrote ThinkRank's line instead, so robots.txt stopped
     * advertising the sitemap at all, or kept only Pro's news and video lines
     * (#1323). The lines are only added when core's was taken away, so a site
     * still on core's sitemap is left exactly as it was, and a URL the output
     * already names is not repeated.
     *
     * @since 2.18.1
     *
     * @param string $output    robots.txt output so far.
     * @param string $is_public Whether the site is public ('1' or '0').
     * @return string
     */
    private function advertise_own_sitemaps(string $output, string $is_public): string {
        if ('0' === (string) $is_public || !$this->site_identity_manager || !$this->should_disable_core_sitemap()) {
            return $output;
        }

        try {
            $urls = $this->site_identity_manager->get_advertised_sitemap_urls();
        } catch (\Exception $e) {
            return $output;
        }

        $advertised = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if (0 === stripos($line, 'sitemap:')) {
                $advertised[] = strtolower(trim(substr($line, strlen('sitemap:'))));
            }
        }

        $block = '';
        foreach ($urls as $url) {
            $url = esc_url_raw((string) $url);
            if ('' === $url || in_array(strtolower($url), $advertised, true)) {
                continue;
            }

            $advertised[] = strtolower($url);
            $block       .= 'Sitemap: ' . $url . "\n";
        }

        if ('' === $block) {
            return $output;
        }

        return rtrim($output) . "\n\n" . $block;
    }

    /**
     * Disable WordPress core's sitemap while ThinkRank's sitemap is enabled.
     *
     * Prevents the site from publishing two competing sitemap indexes. Core's
     * /wp-sitemap.xml is taken offline (it 404s) and, as a consequence, core
     * stops adding its own "Sitemap:" directive to robots.txt — including on the
     * paths where ThinkRank does not own the robots.txt output.
     *
     * Only ever turns core's sitemap *off*: when ThinkRank's sitemap is disabled
     * the incoming value is returned untouched, so core (or another plugin
     * filtering this) keeps whatever behaviour it already had.
     *
     * @since 1.31.0
     *
     * @param bool $enabled Whether core's sitemap functionality is enabled.
     * @return bool Filtered value.
     */
    public function filter_wp_sitemaps_enabled($enabled): bool {
        return $this->should_disable_core_sitemap() ? false : (bool) $enabled;
    }

    /**
     * Redirect the sitemap URLs core owns to the sitemap ThinkRank publishes.
     *
     * Only the *index* route is redirected. Core's per-type children
     * (/wp-sitemap-posts-post-1.xml and friends) are genuinely gone once core is
     * switched off, and a 404 is the honest answer for those; the index is the
     * one URL crawlers and humans actually guess, and the one core's own
     * /sitemap.xml rule funnels into.
     *
     * @since 1.31.0
     *
     * @return void
     */
    public function redirect_core_sitemap_requests(): void {
        if ('index' !== get_query_var('sitemap')) {
            return;
        }

        $request_uri = isset($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']))
            : '';

        $target = $this->resolve_core_sitemap_redirect(
            (string) wp_parse_url($request_uri, PHP_URL_PATH)
        );

        if ('' === $target) {
            return;
        }

        wp_safe_redirect($target, 301, 'ThinkRank');
        exit;
    }

    /**
     * Where a request for one of core's sitemap URLs should be sent, if anywhere.
     *
     * Split out from the hook so the rules are testable without dispatching a
     * request — the caller above is the only part that cannot be (it exits).
     *
     * @since 1.31.0
     *
     * @param string $requested_path Path of the incoming request.
     * @return string Absolute URL to redirect to, or '' to leave the request alone.
     */
    private function resolve_core_sitemap_redirect(string $requested_path): string {
        // Nothing to redirect to unless we have actually taken core offline,
        // which already implies our own sitemap file is on disk.
        if (!$this->should_disable_core_sitemap()) {
            return '';
        }

        $target = $this->thinkrank_sitemap_url;
        if ('' === $target) {
            return '';
        }

        // Never redirect a URL to itself. A site publishing at /sitemap.xml
        // normally has the web server serve that file before WordPress sees the
        // request, but on a setup where the request does reach PHP this is the
        // difference between a redirect and a loop.
        $destination = (string) wp_parse_url($target, PHP_URL_PATH);

        if ('' !== $requested_path && untrailingslashit($requested_path) === untrailingslashit($destination)) {
            return '';
        }

        return $target;
    }

    /**
     * Redirect a migrated plugin's sitemap names to ThinkRank's sitemap (#1756).
     *
     * A migration from Squirrly stores the sitemap file names it published
     * (Snapshot_Migrator::LEGACY_SITEMAPS_OPTION). Crawlers keep requesting
     * them, and with Squirrly gone they 404. Only a request that WordPress
     * could not answer is touched: a ThinkRank sitemap with the same name
     * (index mode writes `sitemap-posts.xml` too) is a file the web server
     * serves first, or a route that does not 404. Squirrly's plain-permalink
     * form, `?sq_feed=sitemap-post` (its sitemap key, kept in
     * Snapshot_Migrator::LEGACY_SITEMAP_FEEDS_OPTION), is matched as well.
     *
     * @since 2.26.2
     *
     * @return void
     */
    public function redirect_legacy_sitemap_requests(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only match against a stored list, no state change.
        $feed = isset($_GET['sq_feed']) ? sanitize_file_name(wp_unslash((string) $_GET['sq_feed'])) : '';

        if ('' === $feed && !is_404()) {
            return;
        }

        $request_uri = isset($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']))
            : '';

        $target = $this->resolve_legacy_sitemap_redirect(
            (string) wp_parse_url($request_uri, PHP_URL_PATH),
            $feed
        );

        if ('' === $target) {
            return;
        }

        wp_safe_redirect($target, 301, 'ThinkRank');
        exit;
    }

    /**
     * Where a request for a migrated plugin's sitemap name should go, if anywhere.
     *
     * Split out from the hook so it is testable without dispatching a request.
     *
     * @since 2.26.2
     *
     * @param string $requested_path Path of the incoming request.
     * @param string $feed           Squirrly's `sq_feed` query value, or ''.
     * @return string Absolute URL to redirect to, or '' to leave the request alone.
     */
    private function resolve_legacy_sitemap_redirect(string $requested_path, string $feed): string {
        $files = get_option('thinkrank_legacy_sitemap_files', []);
        $files = is_array($files) ? $files : [];

        // Squirrly's plain-permalink links carry its sitemap key, not the file
        // name: `?sq_feed=sitemap-post` for `sitemap-posts.xml`. The migration
        // stores those keys in their own option.
        $feeds = '' !== $feed ? get_option('thinkrank_legacy_sitemap_feeds', []) : [];
        $feed_known = is_array($feeds) && in_array($feed, $feeds, true);

        if (empty($files) && !$feed_known) {
            return '';
        }

        if ($feed_known) {
            $name = '';
        } elseif ('' !== $feed) {
            $name = $feed . '.xml';
        } else {
            // Only a file at the site root: Squirrly published nowhere else.
            $home_path = trailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
            if (0 !== strpos($requested_path, $home_path)) {
                return '';
            }
            $name = substr($requested_path, strlen($home_path));
        }

        if (!$feed_known && ('' === $name || false !== strpos($name, '/') || !in_array($name, $files, true))) {
            return '';
        }

        try {
            $generator = new \ThinkRank\SEO\Sitemap_Generator(false);
            $settings = $generator->get_settings('site');
            if (empty($settings['enabled'])) {
                return '';
            }
            $target = $generator->get_primary_sitemap_url($settings);
        } catch (\Throwable $e) {
            return '';
        }

        // Never redirect a URL to itself.
        $destination = (string) wp_parse_url($target, PHP_URL_PATH);
        if ('' === $feed && untrailingslashit($requested_path) === untrailingslashit($destination)) {
            return '';
        }

        return $target;
    }

    /**
     * Whether core's sitemap should be switched off for this site.
     *
     * True when ThinkRank publishes its own sitemap — except in two cases where
     * taking core offline would leave a URL answering nothing:
     *
     * 1. The site is configured to publish *at core's own URL* (the "WordPress
     *    Core" preset). Once the static file exists the web server serves it
     *    ahead of WordPress anyway, so core can be left alone.
     * 2. ThinkRank's own sitemap file is not on disk yet. Sitemaps here are
     *    static files with no dynamic route (see save_sitemap_to_file()), so
     *    while the file is missing core's /sitemap.xml -> /wp-sitemap.xml
     *    redirect is the only thing answering that URL; suppressing core would
     *    turn a recoverable "enabled but not generated" state into a hard 404
     *    for crawlers. Core is taken offline as soon as our file appears, so the
     *    duplicate-index conflict this filter exists to prevent cannot occur —
     *    two indexes are only ever reachable if both are actually published.
     *
     * Once our file does exist, the URLs core stops answering are handed to
     * redirect_core_sitemap_requests() rather than left to 404 — which is why
     * this also resolves the destination.
     *
     * Resolved lazily and memoised: this is consulted from an `init`-time filter
     * on every request, and the underlying settings read is object-cached. The
     * memoisation also keeps the file_exists() call to one per request.
     *
     * @since 1.31.0
     *
     * @return bool True when WordPress core's sitemap should be disabled.
     */
    private function should_disable_core_sitemap(): bool {
        if ($this->thinkrank_sitemap_enabled === null) {
            try {
                // Read-only instance — passing false keeps it from registering a
                // second copy of the save_post/term auto-generation hooks.
                $generator = new \ThinkRank\SEO\Sitemap_Generator(false);
                $settings = $generator->get_settings('site');

                // "Can ThinkRank actually answer its sitemap URL right now?" In
                // static mode that means the file is on disk; in dynamic mode
                // maybe_serve_sitemap() answers it, so there is nothing to look
                // for. Keeping the file test as the only answer would have left
                // core's sitemap in place on every dynamic site, which is the
                // crawl conflict this suppression exists to prevent (#752).
                // The #346 behaviour is unchanged: a static site with nothing
                // published still falls through to core rather than 404ing.
                $can_serve = 'dynamic' === $generator->resolve_delivery_mode($settings)
                    || $generator->primary_sitemap_file_exists($settings);

                $this->thinkrank_sitemap_enabled = !empty($settings['enabled'])
                    && !$this->publishes_at_core_sitemap_url($settings)
                    && $can_serve;

                if ($this->thinkrank_sitemap_enabled) {
                    $this->thinkrank_sitemap_url = $generator->get_primary_sitemap_url($settings);
                }
            } catch (\Exception $e) {
                // Settings unreadable — leave core's sitemap alone rather than
                // removing a working sitemap on the strength of a failed read.
                $this->thinkrank_sitemap_enabled = false;
                $this->thinkrank_sitemap_url = '';
            }
        }

        return $this->thinkrank_sitemap_enabled;
    }

    /**
     * Whether any configured sitemap URL is WordPress core's own wp-sitemap.xml.
     *
     * @since 1.31.0
     *
     * @param array $settings Sitemap settings.
     * @return bool True when the site publishes at core's sitemap URL.
     */
    private function publishes_at_core_sitemap_url(array $settings): bool {
        foreach ((array) ($settings['sitemap_urls'] ?? []) as $sitemap) {
            if (!is_array($sitemap)) {
                continue;
            }

            $path = (string) wp_parse_url((string) ($sitemap['url'] ?? ''), PHP_URL_PATH);

            if (ltrim($path, '/') === 'wp-sitemap.xml') {
                return true;
            }
        }

        return false;
    }

    /**
     * Re-sync the physical robots.txt when WordPress's "Discourage search
     * engines" setting (blog_public) changes.
     *
     * Only acts when ThinkRank robots management is enabled AND a physical
     * robots.txt that ThinkRank wrote already exists — a stale physical file
     * is the failure being fixed. A file someone wrote by hand is theirs: the
     * setting change says nothing about who wrote it, so it is left alone
     * (#1023 review). The search visibility fix flips blog_public through
     * here. When no file exists the virtual robots_txt filter already reflects
     * blog_public live (render_robots_txt() enforces the full block), so there is
     * nothing to re-sync and no reason to create a file the user never generated.
     *
     * @return void
     */
    public function on_blog_public_changed(): void {
        if (!$this->site_identity_manager) {
            return;
        }

        // Gate on robots management (robots_txt_enabled), not the Site Identity
        // master toggle: the physical file's lifecycle is governed by that
        // setting alone (same as sync_robots_txt_file() and the save endpoint),
        // and a stale physical file is served by the web server regardless of the
        // master toggle.
        $settings = $this->site_identity_settings();
        if (empty($settings['robots_txt_enabled'])) {
            return;
        }

        if ($this->site_identity_manager->robots_file_written_by_thinkrank()) {
            $this->site_identity_manager->sync_robots_txt_file();
        }
    }

    /**
     * Use the Site Identity favicon as the site icon URL
     *
     * When a favicon is uploaded in ThinkRank Site Identity it takes
     * precedence over the core site icon; with no core icon set this also
     * makes has_site_icon() truthy so wp_site_icon() prints the icon tags.
     * Reads settings directly (not site_identity_data) because this filter
     * also runs in admin, before initialize_current_context().
     *
     * @param string $url  Site icon URL from core
     * @param int    $size Requested icon size
     * @return string Icon URL
     */
    public function filter_site_icon_url($url, $size = 512): string {
        $settings = $this->site_identity_settings();

        if (empty($settings['enabled'])) {
            return (string) $url;
        }

        $size = (int) $size;

        // Apple touch icon has its own dedicated setting
        if ($size === 180 && !empty($settings['apple_touch_icon_url'])) {
            return $this->resolve_icon_url((string) $settings['apple_touch_icon_url'], $size);
        }

        if (!empty($settings['favicon_url'])) {
            return $this->resolve_icon_url((string) $settings['favicon_url'], $size);
        }

        return (string) $url;
    }

    /**
     * Whether breadcrumb labels should prefer the SEO title.
     *
     * Off unless the site turns it on, so updating the plugin never rewrites an
     * existing trail.
     *
     * @since 2.3.1
     *
     * @param array $settings Breadcrumb settings.
     * @return bool
     */
    private function breadcrumbs_use_seo_title(array $settings): bool {
        return !empty($settings['breadcrumb_use_seo_title']);
    }

    /**
     * Label for a post in the breadcrumb trail.
     *
     * With the toggle on, the post's own SEO title wins — the same
     * `_thinkrank_seo_title` value (variable tags resolved) the document title
     * uses — so the trail under a search snippet reads the same as the snippet
     * itself. Anything empty falls back to the raw post title; the global title
     * pattern is deliberately NOT part of the chain, since resolving it would
     * append the site name to every crumb.
     *
     * @since 2.3.1
     *
     * @param int   $post_id  Post ID.
     * @param array $settings Breadcrumb settings.
     * @return string Breadcrumb label.
     */
    private function get_breadcrumb_post_title(int $post_id, array $settings): string {
        $title = (string) get_the_title($post_id);

        if (!$this->breadcrumbs_use_seo_title($settings)) {
            return $title;
        }

        $seo_title = trim((string) get_post_meta($post_id, '_thinkrank_seo_title', true));

        if ('' === $seo_title) {
            return $title;
        }

        $resolved = trim(\ThinkRank\SEO\Pattern_Resolver::resolve_value($seo_title, $post_id));

        return '' !== $resolved ? $resolved : $title;
    }

    /**
     * Label for a term in the breadcrumb trail.
     *
     * Term counterpart to {@see self::get_breadcrumb_post_title()}, resolving
     * the term's `_thinkrank_seo_title` against its own values.
     *
     * @since 2.3.1
     *
     * @param object $term     Term object.
     * @param array  $settings Breadcrumb settings.
     * @return string Breadcrumb label.
     */
    private function get_breadcrumb_term_title($term, array $settings): string {
        $name = (string) ($term->name ?? '');

        if (!$this->breadcrumbs_use_seo_title($settings) || empty($term->term_id)) {
            return $name;
        }

        $seo_title = trim((string) get_term_meta((int) $term->term_id, '_thinkrank_seo_title', true));

        if ('' === $seo_title) {
            return $name;
        }

        $resolved = trim(\ThinkRank\SEO\Pattern_Resolver::resolve_term_value($seo_title, (int) $term->term_id));

        return '' !== $resolved ? $resolved : $name;
    }

    /**
     * Resolve a configured icon URL to the derivative that fits $size.
     *
     * wp_site_icon() calls get_site_icon_url() four times — 32, 192, 180 and
     * 270 — and pairs the first two with a hardcoded sizes="" attribute. This
     * filter used to answer all four with the same configured URL, so one
     * upload was declared as every size at once: a 1536x1536 original served
     * to paint a 32px tab icon, under a sizes="32x32" label that was simply
     * untrue (#571).
     *
     * Resolution mirrors core's own get_site_icon_url(), including the
     * >= 512 -> 'full' branch, so ThinkRank's override and the core pipeline
     * pick the same file for the same request.
     *
     * An unresolvable URL (one hosted off-site) is returned unchanged. Nothing
     * is knowable about its dimensions, and suppressing it instead would leave
     * the page with no rel="icon" at all — a worse outcome than an approximate
     * size hint.
     *
     * @param string $configured Configured icon URL.
     * @param int    $size       Icon size core is asking for.
     * @return string Icon URL for that size.
     */
    private function resolve_icon_url(string $configured, int $size): string {
        $cache_key = md5($configured) . ':' . $size;
        $cached    = $this->icon_urls();

        if (isset($cached[$cache_key])) {
            return $cached[$cache_key];
        }

        $attachment_id = \ThinkRank\SEO\Site_Identity_Manager::icon_attachment_id($configured);

        if (!$attachment_id) {
            $resolved = esc_url($configured);
        } else {
            // Mirrors core: at 512 and above the original is what is wanted, and
            // asking for an intermediate size that large would only fall back to it.
            $size_data = $size >= 512 ? 'full' : [$size, $size];
            $url       = wp_get_attachment_image_url($attachment_id, $size_data);
            $resolved  = $url ? esc_url($url) : esc_url($configured);
        }

        $this->icon_urls[$cache_key] = $resolved;

        if (!$this->icon_urls_dirty) {
            $this->icon_urls_dirty = true;
            // Written once, after the response is assembled, rather than once
            // per size: wp_site_icon() resolves four in a row.
            add_action('shutdown', [$this, 'persist_icon_urls'], 5);
        }

        return $resolved;
    }

    /**
     * The resolved-icon-URL map, loaded from its transient on first use.
     *
     * @return array<string, string>
     */
    private function icon_urls(): array {
        if ($this->icon_urls === null) {
            $stored = get_transient(\ThinkRank\SEO\Site_Identity_Manager::ICON_URL_TRANSIENT);
            $this->icon_urls = is_array($stored) ? $stored : [];
        }

        return $this->icon_urls;
    }

    /**
     * Persist newly resolved icon URLs.
     *
     * Public because it runs on `shutdown`. Invalidated wholesale whenever the
     * site identity settings are saved, which is the only moment the icon
     * choice — or the derivatives behind it — can change.
     *
     * @return void
     */
    public function persist_icon_urls(): void {
        if (!$this->icon_urls_dirty || !is_array($this->icon_urls)) {
            return;
        }

        $this->icon_urls_dirty = false;
        set_transient(
            \ThinkRank\SEO\Site_Identity_Manager::ICON_URL_TRANSIENT,
            $this->icon_urls,
            DAY_IN_SECONDS
        );
    }

    /**
     * Get breadcrumb items for current page
     *
     * @param array $settings Breadcrumb settings
     * @return array Breadcrumb items
     */
    /**
     * Site-wide schema settings as the front end publishes them.
     *
     * The one way this class reads the Schema Manager settings, so the
     * free-text values follow the language on a multilingual site (#1608), the
     * same way Site Identity's do through site_identity_settings(). Never
     * cached: the settings cache key carries no language.
     *
     * @return array<string,mixed> Settings, with free-text values translated.
     */
    private function schema_settings(): array {
        $settings = $this->schema_manager
            ? $this->schema_manager->get_settings('site', null)
            : [];

        /**
         * Site-wide schema settings on their way to the front end.
         *
         * @param array<string,mixed> $settings Resolved schema settings.
         */
        return (array) apply_filters('thinkrank_schema_settings', $settings);
    }

    /**
     * Site Identity settings as the front end should render them.
     *
     * The one place the front end reads these, so the free-text keys can be
     * translated per language without every caller knowing about it. Site
     * Identity lives in `{prefix}thinkrank_seo_settings` rather than in
     * `wp_options`, so WPML's `<admin-texts>` cannot reach it and the breadcrumb
     * Home Text was identical in every language (#846).
     *
     * Front-end only, deliberately. The admin screens and the REST routes keep
     * reading the manager directly, so the Site Identity form always shows and
     * saves the original strings — a form populated with translated values would
     * overwrite the originals the first time it was saved in a non-default admin
     * language.
     *
     * Nothing here is cached. The settings cache key carries no language, so a
     * translated array written back into it would leak one language's strings
     * into every other.
     *
     * @since 2.19.0
     *
     * @return array<string,mixed> Settings, with free-text values translated.
     */
    private function site_identity_settings(): array {
        $settings = $this->site_identity_manager
            ? $this->site_identity_manager->get_settings('site')
            : [];

        /**
         * Site Identity settings on their way to the front end.
         *
         * @since 2.19.0
         *
         * @param array<string,mixed> $settings Resolved Site Identity settings.
         */
        return (array) apply_filters('thinkrank_site_identity_settings', $settings);
    }

    private function get_breadcrumb_items(array $settings): array {
        $items = [];

        // Always start with home
        $home_text = $settings['breadcrumb_home_text'] ?? 'Home';
        $items[] = [
            'title' => $home_text,
            'url' => home_url(),
            'position' => 1
        ];

        // The front page is Home. A static front page also matches is_page(),
        // which appended it a second time under its own title, so the trail
        // read "Home > Home" with both items pointing at the homepage (#1137).
        if (is_front_page()) {
            return $items;
        }

        $position = 2;

        if (is_single()) {
            $current_post_id = get_the_ID();

            if ($current_post_id) {
                // A product sits under the Shop page (#952).
                if ('product' === get_post_type($current_post_id)) {
                    $shop = $this->get_breadcrumb_shop_item($settings, $position);

                    if ($shop) {
                        $items[] = $shop;
                        $position++;
                    }
                }

                // The post's term, with its ancestors: the primary category
                // when one is set and still assigned, else the first term. Only
                // posts got a level before, from get_the_category()[0], so
                // products had none and an imported primary was ignored (#952).
                $term = \ThinkRank\SEO\Site_Identity_Manager::get_breadcrumb_term((int) $current_post_id);

                if ($term) {
                    foreach ($this->get_breadcrumb_term_trail($term, $settings, $position) as $crumb) {
                        $items[] = $crumb;
                    }

                    $url = get_term_link($term);

                    if (!is_wp_error($url)) {
                        $items[] = [
                            'title' => $this->get_breadcrumb_term_title($term, $settings),
                            'url' => $url,
                            'position' => $position++
                        ];
                    }
                }

                // Add current post. `empty($x) || $x` is true for every possible
                // value — an unset key, false, 0, '' and any truthy value alike —
                // so the setting had no effect on the rendered breadcrumb or on
                // the BreadcrumbList JSON-LD, while the admin preview honoured it
                // and disagreed with live output (#398). Site_Identity_Manager
                // already had the correct form: default to on, respect an
                // explicit off.
                if ($settings['show_current_page'] ?? true) {
                    $items[] = [
                        'title' => $this->get_breadcrumb_post_title($current_post_id, $settings),
                        'url' => get_permalink($current_post_id),
                        'position' => $position,
                        'current' => true
                    ];
                }
            }
        } elseif (is_page()) {
            $current_post_id = get_the_ID();

            if ($current_post_id) {
                // Add parent pages
                $parents = [];
                $parent_id = wp_get_post_parent_id($current_post_id);

                while ($parent_id) {
                    $parent = get_post($parent_id);
                    if ($parent) {
                        $parents[] = [
                            'title' => $this->get_breadcrumb_post_title($parent->ID, $settings),
                            'url' => get_permalink($parent->ID),
                            'position' => 0 // Will be set later
                        ];
                        $parent_id = $parent->post_parent;
                    } else {
                        break;
                    }
                }

                // Reverse to get correct order
                $parents = array_reverse($parents);

                // Add parents with correct positions
                foreach ($parents as $parent) {
                    $parent['position'] = $position++;
                    $items[] = $parent;
                }

                // Add current page
                if ($settings['show_current_page'] ?? true) {
                    $items[] = [
                        'title' => $this->get_breadcrumb_post_title($current_post_id, $settings),
                        'url' => get_permalink($current_post_id),
                        'position' => $position,
                        'current' => true
                    ];
                }
            }
        } elseif (is_search()) {
            // Ahead of the archives: a search filtered to a term, a post type,
            // an author or a date answers their conditionals too (#1509).
            if ($settings['show_current_page'] ?? true) {
                $items[] = [
                    /* translators: %s: search query. */
                    'title' => sprintf(__('Search results for "%s"', 'thinkrank'), get_search_query(false)),
                    'url' => get_search_link(),
                    'position' => $position,
                    'current' => true
                ];
            }
        } elseif (is_category() || is_tag() || is_tax()) {
            // Tags and custom taxonomies stopped at Home: only categories had a
            // branch (#984). A hierarchical taxonomy lists its ancestors first,
            // as categories always did.
            $term = get_queried_object();

            if ($term instanceof \WP_Term) {
                // Product categories, tags and attributes sit under the Shop
                // page (#952).
                $taxonomy = get_taxonomy($term->taxonomy);

                if ($taxonomy && in_array('product', (array) ($taxonomy->object_type ?? []), true)) {
                    $shop = $this->get_breadcrumb_shop_item($settings, $position);

                    if ($shop) {
                        $items[] = $shop;
                        $position++;
                    }
                }

                foreach ($this->get_breadcrumb_term_trail($term, $settings, $position) as $crumb) {
                    $items[] = $crumb;
                }

                $url = get_term_link($term);

                if (($settings['show_current_page'] ?? true) && !is_wp_error($url)) {
                    $items[] = [
                        'title' => $this->get_breadcrumb_term_title($term, $settings),
                        'url' => $url,
                        'position' => $position,
                        'current' => true
                    ];
                }
            }
        } elseif (is_home() && !is_front_page()) {
            // The posts page of a site with a static front page.
            $posts_page_id = (int) get_option('page_for_posts');

            if ($posts_page_id && ($settings['show_current_page'] ?? true)) {
                $items[] = [
                    'title' => $this->get_breadcrumb_post_title($posts_page_id, $settings),
                    'url' => get_permalink($posts_page_id),
                    'position' => $position,
                    'current' => true
                ];
            }
        } elseif (is_post_type_archive()) {
            // From the query var, as the archive canonical does: plugins such
            // as WooCommerce swap the queried object for a page.
            $post_type_name = get_query_var('post_type');
            $post_type_name = is_array($post_type_name) ? (string) reset($post_type_name) : (string) $post_type_name;
            $post_type = '' !== $post_type_name ? get_post_type_object($post_type_name) : null;

            // WooCommerce's product archive is the Shop page: name it after
            // the page, as products and product categories do (#952).
            $shop = 'product' === $post_type_name ? $this->get_breadcrumb_shop_item($settings, $position) : null;

            if ($shop && ($settings['show_current_page'] ?? true)) {
                $items[] = $shop + ['current' => true];
            } elseif (!$shop && $post_type instanceof \WP_Post_Type && ($settings['show_current_page'] ?? true)) {
                $items[] = [
                    'title' => (string) ($post_type->labels->name ?? $post_type->label),
                    'url' => (string) get_post_type_archive_link($post_type->name),
                    'position' => $position,
                    'current' => true
                ];
            }
        } elseif (is_author()) {
            $author = get_queried_object();

            if (is_object($author) && !empty($author->ID) && ($settings['show_current_page'] ?? true)) {
                $items[] = [
                    'title' => (string) ($author->display_name ?? ''),
                    'url' => get_author_posts_url((int) $author->ID),
                    'position' => $position,
                    'current' => true
                ];
            }
        } elseif (is_date()) {
            $year  = (int) get_query_var('year');
            $month = (int) get_query_var('monthnum');
            $day   = (int) get_query_var('day');

            // Plain permalinks ask for a date archive as ?m=YYYY[MM[DD]].
            $m = preg_replace('/\D/', '', (string) get_query_var('m'));

            if (!$year && strlen($m) >= 4) {
                $year  = (int) substr($m, 0, 4);
                $month = (int) substr($m, 4, 2);
                $day   = (int) substr($m, 6, 2);
            }

            // Year > month > day, the deepest one being the current item. Same
            // links the archive canonical uses.
            $levels = [];

            if ($year) {
                $levels[] = [(string) $year, get_year_link($year)];
            }

            if ($year && $month && (is_month() || is_day())) {
                // Mid-month at noon UTC, so no site timezone moves it into the
                // neighbouring month.
                $levels[] = [wp_date('F', gmmktime(12, 0, 0, $month, 15, $year)), get_month_link($year, $month)];
            }

            if ($year && $month && $day && is_day()) {
                $levels[] = [(string) $day, get_day_link($year, $month, $day)];
            }

            $last = count($levels) - 1;

            foreach ($levels as $index => [$title, $url]) {
                if ($index === $last) {
                    if ($settings['show_current_page'] ?? true) {
                        $items[] = [
                            'title' => $title,
                            'url' => $url,
                            'position' => $position,
                            'current' => true
                        ];
                    }
                    break;
                }

                $items[] = [
                    'title' => $title,
                    'url' => $url,
                    'position' => $position++
                ];
            }
        }

        return $items;
    }

    /**
     * Ancestor crumbs of a term, outermost first, without the term itself.
     *
     * @since 2.17.1
     *
     * @param \WP_Term $term     Term whose ancestors to list.
     * @param array    $settings Breadcrumb settings.
     * @param int      $position Next position; advanced past the crumbs added.
     * @return array<int, array<string, mixed>> Breadcrumb items.
     */
    private function get_breadcrumb_term_trail(\WP_Term $term, array $settings, int &$position): array {
        $crumbs = [];

        foreach (array_reverse(get_ancestors($term->term_id, $term->taxonomy, 'taxonomy')) as $ancestor_id) {
            $ancestor = get_term($ancestor_id, $term->taxonomy);
            $url = $ancestor instanceof \WP_Term ? get_term_link($ancestor) : '';

            if (!$ancestor instanceof \WP_Term || is_wp_error($url)) {
                continue;
            }

            $crumbs[] = [
                'title' => $this->get_breadcrumb_term_title($ancestor, $settings),
                'url' => $url,
                'position' => $position++
            ];
        }

        return $crumbs;
    }

    /**
     * The WooCommerce Shop page as a breadcrumb item.
     *
     * Null without WooCommerce, without a published Shop page, or when the
     * Shop page is the static front page and so already the Home item.
     *
     * @since 2.17.1
     *
     * @param array $settings Breadcrumb settings.
     * @param int   $position Position the item takes.
     * @return array<string, mixed>|null Breadcrumb item.
     */
    private function get_breadcrumb_shop_item(array $settings, int $position): ?array {
        if (!function_exists('wc_get_page_id')) {
            return null;
        }

        $shop_id = (int) wc_get_page_id('shop');

        if ($shop_id <= 0 || 'publish' !== get_post_status($shop_id)) {
            return null;
        }

        if ('page' === get_option('show_on_front') && $shop_id === (int) get_option('page_on_front')) {
            return null;
        }

        return [
            'title' => $this->get_breadcrumb_post_title($shop_id, $settings),
            'url' => get_permalink($shop_id),
            'position' => $position
        ];
    }

    /**
     * Generate breadcrumb HTML
     *
     * @param array $items Breadcrumb items
     * @param array $settings Breadcrumb settings
     * @return string HTML output
     */
    private function generate_breadcrumb_html(array $items, array $settings): string {
        if (empty($items)) {
            return '';
        }

        $separator = $settings['breadcrumb_separator'] ?? '>';
        $prefix = $settings['breadcrumb_prefix'] ?? '';

        $html = '<nav class="thinkrank-breadcrumbs" aria-label="Breadcrumb">';

        if (!empty($prefix)) {
            $html .= '<span class="breadcrumb-prefix">' . esc_html($prefix) . '</span> ';
        }

        $html .= '<ol class="breadcrumb-list">';

        $total_items = count($items);

        foreach ($items as $index => $item) {
            $is_last = ($index === $total_items - 1);
            $is_current = !empty($item['current']);

            $html .= '<li class="breadcrumb-item' . ($is_current ? ' current' : '') . '">';

            if (!$is_current && !empty($item['url'])) {
                $html .= '<a href="' . esc_url($item['url']) . '">' . esc_html($item['title']) . '</a>';
            } elseif ($is_current) {
                // Same markup as Site_Identity_Manager's trail, so one stylesheet
                // rule styles both and screen readers announce the current page.
                $html .= '<span class="breadcrumb-current" aria-current="page">' . esc_html($item['title']) . '</span>';
            } else {
                $html .= '<span>' . esc_html($item['title']) . '</span>';
            }

            if (!$is_last) {
                $html .= ' <span class="breadcrumb-separator">' . esc_html($separator) . '</span> ';
            }

            $html .= '</li>';
        }

        $html .= '</ol>';
        $html .= '</nav>';

        return $html;
    }

    /**
     * Generate breadcrumb schema markup
     *
     * @param array $items Breadcrumb items
     * @return array Schema data
     */
    private function generate_breadcrumb_schema(array $items): array {
        if (empty($items)) {
            return [];
        }

        $schema_items = [];

        foreach ($items as $item) {
            // The trail's labels are HTML (get_the_title() is texturized, term
            // names are stored esc_html()'d), which the visible breadcrumb
            // prints as such. JSON-LD is plain text, so the schema copy is
            // decoded here and the visible trail is left alone (#976).
            $schema_items[] = [
                '@type' => 'ListItem',
                'position' => $item['position'],
                'name' => \ThinkRank\Core\Seo_Text::normalize_schema_name((string) $item['title']),
                'item' => $item['url']
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $schema_items
        ];
    }

    /**
     * Get Twitter image with proper fallback priority
     *
     * @since 1.0.0
     *
     * @return string|null Twitter image URL or null if none available
     */
    private function get_twitter_image_with_fallback(): ?string {
        // Cascade: post-specific Twitter image > post-specific OG image > featured image.
        if (is_singular() && $this->current_post_id) {
            $post_twitter_image = \ThinkRank\SEO\Absolute_Url::from((string) get_post_meta($this->current_post_id, '_thinkrank_twitter_image', true));
            if (!empty($post_twitter_image)) {
                return $post_twitter_image;
            }

            $post_og_image = \ThinkRank\SEO\Absolute_Url::from((string) get_post_meta($this->current_post_id, '_thinkrank_og_image', true));
            if (!empty($post_og_image)) {
                return $post_og_image;
            }

            // Check featured image as fallback for posts
            if (has_post_thumbnail($this->current_post_id)) {
                $featured_image_url = get_the_post_thumbnail_url($this->current_post_id, 'large');
                if ($featured_image_url) {
                    return $featured_image_url;
                }
            }
        }

        // Check Social Meta Manager settings for Twitter-specific default image
        if ($this->social_manager) {
            $social_context = $this->current_context === 'homepage' ? 'site' : $this->current_context;
            $social_settings = $this->social_manager->get_settings($social_context, $this->current_post_id);

            // Prioritize Twitter-specific default image
            if (!empty($social_settings['default_twitter_image'])) {
                return $social_settings['default_twitter_image'];
            }

            // Fallback to Open Graph default image
            if (!empty($social_settings['default_og_image'])) {
                return $social_settings['default_og_image'];
            }

            // Final fallback to generic default image
            if (!empty($social_settings['default_image'])) {
                return $social_settings['default_image'];
            }
        }

        // Check Site Identity data for social images
        if ($this->site_identity_data && !empty($this->site_identity_data['social'])) {
            $social_data = $this->site_identity_data['social'];

            // Check for any configured social image
            if (!empty($social_data['default_image'])) {
                return $social_data['default_image'];
            }
        }

        return null;
    }
}
