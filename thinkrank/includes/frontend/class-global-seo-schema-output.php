<?php
/**
 * Global SEO Schema Output Class
 *
 * Handles JSON-LD schema markup output based on Global SEO settings for different post types.
 * Generates appropriate schema markup according to the schema_type setting configured in
 * the Global SEO options for each post type.
 *
 * @package ThinkRank\Frontend
 * @subpackage SEO
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\Frontend;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Global SEO Schema Output Class
 *
 * Generates and outputs JSON-LD schema markup based on Global SEO settings.
 * Supports various schema types including WebPage, Article, BlogPosting, etc.
 *
 * @since 1.0.0
 */
class Global_SEO_Schema_Output {

    /**
     * WordPress option name for storing global SEO settings
     *
     * @since 1.0.0
     * @var string
     */
    private const OPTION_NAME = 'thinkrank_global_seo_settings';

    /**
     * Schema context URL
     *
     * @since 1.0.0
     * @var string
     */
    private const SCHEMA_CONTEXT = 'https://schema.org';

    /**
     * Returns the description already resolved for this request, or null.
     *
     * Injected rather than resolved here, because the chain behind it (post
     * meta, global template, archive, site-identity default, derived excerpt,
     * tagline) reads request state that Seo_Manager owns. Duplicating it would
     * be a second implementation to keep in step; this way schema and the meta
     * tags cannot disagree (#766).
     *
     * @since 2.10.0
     * @var callable|null
     */
    private $description_resolver = null;

    /**
     * Memoized site-wide schema settings, see site_schema_settings().
     *
     * @since 2.15.0
     * @var array|null
     */
    private ?array $site_schema_settings = null;

    /**
     * Supply the request's resolved description.
     *
     * @since 2.10.0
     *
     * @param callable $resolver Returns string|null.
     * @return void
     */
    public function set_description_resolver(callable $resolver): void {
        $this->description_resolver = $resolver;
    }

    /**
     * Initialize the schema output
     *
     * @since 1.0.0
     */
    public function init(): void {
        // Hook into wp_head to output schema markup
        add_action('wp_head', [$this, 'output_global_seo_schema'], 15);

        // One Product entity per product page: when ThinkRank emits the
        // Product schema (the default for WooCommerce products), WooCommerce
        // core's own JSON-LD must stand down, or the page carries two
        // aggregateRating blocks and Search Console raises the critical
        // "Review has multiple aggregate ratings" error. Registered eagerly
        // and decided lazily inside the callback, because WooCommerce
        // generates its data during the product template render — which on
        // block themes can run before wp_head, too early for a flag set at
        // output time to exist yet.
        add_filter('woocommerce_structured_data_product', [$this, 'suppress_woocommerce_product_schema'], 20, 2);
    }

    /**
     * Yield WooCommerce's Product structured data when ThinkRank emits the
     * Product entity for the page being viewed.
     *
     * Mirrors what other SEO plugins do with WC_Structured_Data: exactly one
     * plugin may describe the product. Suppression is surgical — only the
     * queried product on its own singular view, only when this class's
     * settings resolution says a Product schema will be generated (explicit
     * or the WooCommerce default), and WooCommerce's breadcrumb and other
     * structured data are never touched. With ThinkRank's product schema
     * disabled or set to another type, WooCommerce's markup passes through
     * unchanged.
     *
     * @since 2.0.1
     * @param array $markup  WooCommerce's generated Product markup.
     * @param mixed $product WC_Product being described.
     * @return array Original markup, or empty to suppress.
     */
    public function suppress_woocommerce_product_schema($markup, $product = null) {
        if (!is_array($markup) || !is_singular()) {
            return $markup;
        }

        // Only the main product of this page — a card grid or related-products
        // widget describing other products is not ours to silence.
        $queried_id = (int) get_queried_object_id();
        $product_id = is_object($product) && method_exists($product, 'get_id') ? (int) $product->get_id() : 0;
        if (!$queried_id || !$product_id || $queried_id !== $product_id) {
            return $markup;
        }

        $post_type = (string) get_post_type($queried_id);
        if ($post_type === '') {
            return $markup;
        }

        // A product that suppresses its own Product schema, or all of it,
        // emits no Product entity from ThinkRank, so WooCommerce's stays. Its
        // deployed rows remain active while suppressed (#821), so without this
        // the deployed-Product check below would strip WooCommerce's markup
        // from a page ThinkRank says nothing about.
        if (Schema_Graph::schema_suppressed_for_post($queried_id)
            || in_array('product', Schema_Graph::suppressed_types_for_post($queried_id), true)
        ) {
            return $markup;
        }

        $settings = $this->get_global_seo_settings($post_type);
        if (($settings['schema_type'] ?? '') === 'Product') {
            // ...but only if this class is actually going to emit it. The
            // per-content-type Schema switch (#660) makes
            // output_global_seo_schema() return before it builds anything, so
            // claiming the entity here as well left the page with NO product
            // structured data at all — strictly worse than the duplicate this
            // method exists to prevent, and the opposite of what the docblock
            // above promises for "ThinkRank's product schema disabled".
            // The master switch included: with it off and this type left on
            // Inherit, nothing reaches the page either (#1335).
            if (!Schema_Graph::output_allowed()) {
                return $markup;
            }

            return [];
        }

        // A per-post DEPLOYED Product schema duplicates WooCommerce's markup
        // just the same, even when the post-type-wide setting points elsewhere.
        // Checked second because the default path above answers without a
        // query; this one is a single indexed lookup and only runs on the
        // rare configured-away sites.
        if ($this->post_has_deployed_product_schema($queried_id, $post_type)) {
            return [];
        }

        return $markup;
    }

    /**
     * Whether an active per-post Product schema deployment exists for a post.
     *
     * Reads the deployment table directly rather than constructing
     * Schema_Management_System — this runs inside WooCommerce's structured
     * data filter on product pages, where spinning up the full manager (and
     * its builder) to answer a yes/no question would be waste. Query shape
     * matches get_deployed_schemas(): active, deployed rows for the post's
     * context. That context is the one the editor's Schema tab writes under,
     * which for a product is 'product', not 'post'; querying 'post' meant a
     * per-product deployment never suppressed WooCommerce's copy (#1008).
     *
     * @since 2.0.1
     * @param int    $post_id   Post to check.
     * @param string $post_type Post type of the post.
     * @return bool
     */
    private function post_has_deployed_product_schema(int $post_id, string $post_type): bool {
        global $wpdb;

        $table        = $wpdb->prefix . 'thinkrank_seo_schema';
        $context_type = \ThinkRank\SEO\Schema_Management_System::context_type_for_post_type($post_type);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed EXISTS-style lookup on the render path; the deployment cache layer belongs to the full manager this deliberately avoids constructing.
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$table} WHERE context_type = %s AND context_id = %d AND schema_type = 'Product' AND is_active = 1 AND validation_status IN ('deployed', 'valid') LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
            $context_type,
            $post_id
        ));

        return '1' === (string) $found;
    }

    /**
     * Output JSON-LD schema markup based on Global SEO settings
     *
     * @since 1.0.0
     * @return void
     */
    public function output_global_seo_schema(): void {
        // Per-content-type schema switch. 'inherit' (the default) follows the
        // master switch, exactly as before the matrix existed (#660), and On
        // or Off for this type wins over it (#1335).
        if (!Schema_Graph::output_allowed()) {
            return;
        }

        // Archives get a CollectionPage schema instead of the per-post-type one
        if (!is_singular()) {
            $this->output_archive_schema();
            return;
        }

        $post = get_post();
        if (!$post) {
            return;
        }

        $post_type = get_post_type($post);
        if (!$post_type) {
            return;
        }

        // Get Global SEO settings for this post type
        $settings = $this->get_global_seo_settings($post_type);
        if (empty($settings) || empty($settings['schema_type'])) {
            return;
        }

        $schema_type = $settings['schema_type'];
        $article_type = $settings['article_type'] ?? '';
        $media_type = $settings['media_type'] ?? '';

        // A password-protected product keeps a bare WebPage until the password
        // is entered: its SKU, prices and stock are what the password hides,
        // and the shop prints none of them behind the form (#1555).
        if ('Product' === $schema_type && \ThinkRank\Integrations\Commerce::is_password_hidden((int) $post->ID)) {
            $schema_type  = 'WebPage';
            $article_type = '';
            $media_type   = '';
        }

        // Generate schema markup
        $schema = $this->generate_schema($schema_type, $article_type, $media_type, $post);

        if (empty($schema)) {
            return;
        }

        /**
         * Filter the generated schema graph before output.
         *
         * Lets add-ons (e.g. ThinkRank Pro's WooCommerce module) enrich the
         * schema — adding GTIN/MPN, variation offers, brand, etc. — without
         * forking this class.
         *
         * @since 1.14.0
         *
         * @param array    $schema      The schema array.
         * @param string   $schema_type The configured schema type.
         * @param \WP_Post $post        The current post.
         */
        $schema = apply_filters('thinkrank_schema_output', $schema, $schema_type, $post);

        if (empty($schema)) {
            return;
        }

        // Register as a candidate for the page's single page-level entity. The
        // Schema Manager's per-post deployment outranks this post-type-wide
        // default when both describe the same page (#355).
        $this->register_schema($schema, $schema_type, 'global_seo');
    }

    /**
     * Output the page entity for archive contexts.
     *
     * Covers the blog home, post type archives (e.g. a docs archive), taxonomy
     * and date archives with a CollectionPage, and author archives with a
     * ProfilePage about the author. Search results, 404s and other contexts
     * get nothing.
     *
     * Author and date archives used to return early, so they published only a
     * BreadcrumbList, and with no page entity to key off Schema_Graph minted
     * the homepage's #breadcrumb @id for it (#1336).
     *
     * @since 1.16.0
     * @return void
     */
    private function output_archive_schema(): void {
        // A search filtered to a post type or a term answers those conditionals
        // too, and would describe the archive rather than the results (#1509).
        if (is_search()) {
            return;
        }

        $type = 'CollectionPage';
        $name = '';
        $url = '';
        $description = '';
        $main_entity = [];
        $lists_products = false;

        if (is_home() && !is_front_page()) {
            $posts_page_id = (int) get_option('page_for_posts');
            $name = $posts_page_id ? get_the_title($posts_page_id) : __('Blog', 'thinkrank');
            $url = $posts_page_id ? (string) get_permalink($posts_page_id) : home_url('/');
        } elseif (is_post_type_archive() && !is_tax()) {
            $post_type_object = get_queried_object();

            // WooCommerce maps the shop archive onto a real page, so
            // get_queried_object() returns that WP_Post while
            // is_post_type_archive() is still true. Bailing here left every
            // store's main archive with no CollectionPage (#466). Fall back to
            // the query var, exactly as the canonical resolver already does.
            if (!$post_type_object instanceof \WP_Post_Type) {
                $queried_post_type = (string) get_query_var('post_type');
                $post_type_object  = $queried_post_type
                    ? get_post_type_object($queried_post_type)
                    : null;
            }

            if (!$post_type_object instanceof \WP_Post_Type) {
                return;
            }
            $name = $post_type_object->labels->name ?? $post_type_object->label;
            $url = (string) get_post_type_archive_link($post_type_object->name);
            $description = $post_type_object->description;
            $lists_products = 'product' === $post_type_object->name;
        } elseif (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if (!$term instanceof \WP_Term) {
                return;
            }
            $term_link = get_term_link($term);
            if (is_wp_error($term_link)) {
                return;
            }
            $name = $term->name;
            $url = $term_link;
            $description = (string) term_description($term);
            $lists_products = in_array($term->taxonomy, self::PRODUCT_LIST_TAXONOMIES, true);
        } elseif (is_author()) {
            $author_id = (int) get_queried_object_id();
            $author    = $author_id > 0 ? get_userdata($author_id) : false;
            if (!$author instanceof \WP_User) {
                return;
            }

            $type = 'ProfilePage';
            $name = (string) $author->display_name;
            // Through author_url() like every other author URL (#1339).
            // This archive only renders with archives on, so it is the
            // archive URL here.
            $url = \ThinkRank\SEO\Author_Archives_Manager::author_url($author_id);
            if ('' === $url) {
                return;
            }
            // The archive's own meta description, so the page describes
            // itself here the way it does in the head (#766).
            $description = \ThinkRank\SEO\Author_Archives_Manager::resolve_description($author_id);

            $main_entity = [
                '@type' => 'Person',
                'name'  => self::normalize_name($name),
                'url'   => $url,
            ];

            $bio = self::normalize_description((string) get_the_author_meta('description', $author_id));
            if ('' !== $bio) {
                $main_entity['description'] = $bio;
            }
        } elseif (is_date()) {
            [$name, $url] = self::date_archive_name_and_link();
        } else {
            return;
        }

        if (empty($url)) {
            return;
        }

        // Page 2 of an archive is a different URL and must be a different node.
        // The link above is always the un-paginated one, so Schema_Graph::base_url()
        // minted the identical #collectionpage and #breadcrumb @id on every
        // page — distinct URLs claiming the same node identity (#397).
        $url = \ThinkRank\Frontend\SEO_Manager::with_pagination(
            (string) $url,
            \ThinkRank\Frontend\SEO_Manager::current_page_number()
        );

        $schema = [
            '@context' => self::SCHEMA_CONTEXT,
            '@type'    => $type,
            'name'     => self::normalize_name((string) $name),
            'url'      => $url,
            'isPartOf' => [
                '@type' => 'WebSite',
                '@id'   => home_url('/#website'),
                'url'   => home_url('/'),
            ],
        ];

        // Normalised like every other description: an entity or a trailing
        // excerpt marker is as wrong in a CollectionPage as anywhere (#766).
        $description = self::normalize_description((string) $description);
        if ('' !== $description) {
            $schema['description'] = $description;
        }

        // The shop and a product category or tag list the products on this
        // page (#1478). Never an author archive, so it cannot displace the
        // Person above.
        if (empty($main_entity)) {
            $product_list = $lists_products ? $this->product_archive_item_list() : [];

            if (!empty($product_list)) {
                $schema['mainEntity'] = $product_list;
            }
        } else {
            $schema['mainEntity'] = $main_entity;
        }

        /**
         * Filter the archive page schema before output.
         *
         * A CollectionPage, or a ProfilePage on an author archive.
         *
         * @since 1.16.0
         *
         * @param array $schema The schema array ([] suppresses output).
         */
        $schema = apply_filters('thinkrank_archive_schema_output', $schema);

        if (empty($schema)) {
            return;
        }

        $this->register_schema($schema, $type, 'global_seo');
    }

    /**
     * The name and un-paginated link of the current date archive.
     *
     * Reads the year/monthnum/day query vars, or the ?m=YYYY[MM[DD]] form
     * plain permalinks use, the same way the breadcrumb trail does. The month
     * and day are formatted at noon UTC in UTC, so no site timezone moves them
     * into a neighbouring day.
     *
     * @since 2.19.0
     * @return array{0:string,1:string} [name, url], both '' when no year resolves.
     */
    private static function date_archive_name_and_link(): array {
        $year  = (int) get_query_var('year');
        $month = (int) get_query_var('monthnum');
        $day   = (int) get_query_var('day');

        $m = preg_replace('/\D/', '', (string) get_query_var('m'));
        if (!$year && strlen((string) $m) >= 4) {
            $year  = (int) substr($m, 0, 4);
            $month = (int) substr($m, 4, 2);
            $day   = (int) substr($m, 6, 2);
        }

        if (!$year) {
            return ['', ''];
        }

        $utc = new \DateTimeZone('UTC');

        if ($month && $day && is_day()) {
            return [
                (string) wp_date((string) get_option('date_format', 'F j, Y'), gmmktime(12, 0, 0, $month, $day, $year), $utc),
                (string) get_day_link($year, $month, $day),
            ];
        }

        if ($month && (is_month() || is_day())) {
            return [
                (string) wp_date('F Y', gmmktime(12, 0, 0, $month, 15, $year), $utc),
                (string) get_month_link($year, $month),
            ];
        }

        return [(string) $year, (string) get_year_link($year)];
    }

    /**
     * Product taxonomies whose archives list their products in schema.
     *
     * WooCommerce's own category and tag, the archives Rank Math covers.
     *
     * @since 2.21.0
     * @var string[]
     */
    private const PRODUCT_LIST_TAXONOMIES = ['product_cat', 'product_tag'];

    /**
     * Most products one archive page lists in its ItemList.
     *
     * A theme or a "show all" link can put hundreds of products on one page,
     * and each one costs a product load and an offer. A page of a shop is
     * rarely longer than this; the filter raises it.
     *
     * @since 2.21.0
     * @var int
     */
    private const PRODUCT_LIST_LIMIT = 50;

    /**
     * An ItemList of the products the current archive page shows (#1478).
     *
     * Rank Math gave the shop and product category pages a list of their
     * products, and stores switching from it lost that markup. Each entry is a
     * Product with the name, URL, image and offer the product's own page
     * publishes; the offer comes from the same builder, so a list and a
     * product page cannot disagree about a price. The product's `@id` is the
     * one its own page gives the node, so the two describe one entity; where
     * that cannot be known here the entry has no `@id` and is matched by its
     * `url` ({@see product_list_item_id()}).
     *
     * Empty without WooCommerce, with the "Product list on shop archives"
     * setting off, and on a page with no products. The schema master switch
     * and the archive's own Schema switch are applied before this runs.
     *
     * @since 2.21.0
     * @return array ItemList, or [] for none.
     */
    private function product_archive_item_list(): array {
        if (!\ThinkRank\Integrations\Woocommerce::is_active()
            || !\ThinkRank\Integrations\WooCommerce_Settings::shop_archive_schema()) {
            return [];
        }

        $query = $GLOBALS['wp_query'] ?? null;
        $posts = is_object($query) && isset($query->posts) && is_array($query->posts) ? $query->posts : [];

        /**
         * Filter how many products an archive page's ItemList holds.
         *
         * @since 2.21.0
         *
         * @param int $limit Most products listed. 0 lists none.
         */
        $limit = max(0, (int) apply_filters('thinkrank_product_list_schema_limit', self::PRODUCT_LIST_LIMIT));

        $items = [];

        foreach ($posts as $post) {
            if (count($items) >= $limit) {
                break;
            }

            if (!$post instanceof \WP_Post || 'product' !== $post->post_type) {
                continue;
            }

            $url = (string) get_permalink($post);

            if ('' === $url) {
                continue;
            }

            $product = ['@type' => 'Product'];

            $id = $this->product_list_item_id($post, $url);
            if ('' !== $id) {
                $product['@id'] = $id;
            }

            $product['name'] = self::normalize_name(get_the_title($post));
            $product['url']  = $url;

            $image = $this->get_product_image($post);
            if (!empty($image)) {
                $product['image'] = $image;
            }

            $offers = $this->get_product_offers($post);
            if (!empty($offers)) {
                $product['offers'] = $offers;
            }

            $items[] = [
                '@type'    => 'ListItem',
                'position' => count($items) + 1,
                'item'     => $product,
            ];
        }

        if (empty($items)) {
            return [];
        }

        return [
            '@type'           => 'ItemList',
            'numberOfItems'   => count($items),
            'itemListElement' => $items,
        ];
    }

    /**
     * The `@id` a product's own page gives its node, for the archive ItemList.
     *
     * A simple product's page publishes `{url}#product`. A variable product's
     * page may not: Pro publishes it as a ProductGroup (`{url}#productgroup`)
     * when its switch is on and the product qualifies, which only Pro can
     * tell. An entry naming an `@id` no page defines describes a second,
     * unrelated entity, so a variable product's entry has none unless the
     * filter names the node (#1554). The `url` still ties it to its page.
     *
     * @since 2.21.1
     *
     * @param \WP_Post $post Product post.
     * @param string   $url  The product's permalink.
     * @return string The node's `@id`, or '' to leave it out.
     */
    private function product_list_item_id(\WP_Post $post, string $url): string {
        $product  = $this->woocommerce_product($post);
        $variable = null !== $product && method_exists($product, 'is_type') && $product->is_type('variable');

        /**
         * Filter the `@id` of a product's entry in an archive's ItemList.
         *
         * Return the `@id` the product's own page gives its node, so the list
         * and the page describe one entity, or '' to leave it out. The default
         * is `{url}#product`, and '' for a variable product, whose page node
         * a ProductGroup may replace.
         *
         * @since 2.21.1
         *
         * @param string   $id   The entry's `@id`, or ''.
         * @param \WP_Post $post Product post.
         * @param string   $url  The product's permalink.
         */
        $id = apply_filters('thinkrank_product_list_item_id', $variable ? '' : $url . '#product', $post, $url);

        return is_string($id) ? $id : '';
    }

    /**
     * Whether ThinkRank would emit structured data for a given post type.
     *
     * Reflects the exact decision `output_global_seo_schema()` makes for
     * singular views: schema is emitted when a `schema_type` resolves for the
     * post type — either an explicit saved value or the built-in per-post-type
     * default. Exposed so the Site SEO Analyzer can ask the output layer
     * directly instead of re-reading a legacy option, keeping the audit and the
     * rendered page from ever disagreeing about whether schema is configured.
     *
     * @since 1.23.1
     * @param string $post_type Post type slug.
     * @return bool True when structured data would be output for this post type.
     */
    public function would_output_schema(string $post_type): bool {
        if (!\ThinkRank\SEO\Content_Type_Settings::is_enabled(
            \ThinkRank\SEO\Content_Type_Settings::FEATURE_SCHEMA,
            $post_type,
            Schema_Graph::master_switch_on()
        )) {
            return false;
        }

        $settings = $this->get_global_seo_settings($post_type);

        return !empty($settings['schema_type']);
    }

    /**
     * Whether this post type has a SAVED schema type, ignoring the built-in
     * per-post-type default.
     *
     * would_output_schema() answers "will JSON-LD be emitted?", which the
     * fallback in get_global_seo_settings() makes true for every public post
     * type. The audit needs the different question "has the user configured
     * anything?", so this reads the stored option without the default merge.
     *
     * @since 2.2.0
     * @param string $post_type Post type.
     * @return bool True when an explicit schema_type is stored for this type.
     */
    public function has_explicit_schema_type(string $post_type): bool {
        $all_settings = get_option(self::OPTION_NAME, []);

        return !empty($all_settings[$post_type]['schema_type']);
    }

    /**
     * The schema type this class emits for a post type: the saved setting, or
     * the built-in default when nothing is saved.
     *
     * The importer asks this to decide whether a source plugin's per-post-type
     * default schema is already covered, so the answer comes from the same
     * merge the front end uses rather than a second copy of the defaults.
     *
     * @since 2.26.1
     * @param string $post_type Post type slug.
     * @return array{schema_type: string, article_type: string, media_type: string}
     *               Empty strings when the post type gets no schema.
     */
    public function effective_schema_type(string $post_type): array {
        $settings = $this->get_global_seo_settings($post_type);

        return [
            'schema_type'  => (string) ($settings['schema_type'] ?? ''),
            'article_type' => (string) ($settings['article_type'] ?? ''),
            'media_type'   => (string) ($settings['media_type'] ?? ''),
        ];
    }

    /**
     * Get Global SEO settings for a specific post type
     *
     * @since 1.0.0
     * @param string $post_type Post type
     * @return array Settings array
     */
    private function get_global_seo_settings(string $post_type): array {
        $all_settings = get_option(self::OPTION_NAME, []);
        $settings     = $all_settings[$post_type] ?? [];

        // Fall back to a sensible default schema type when nothing is saved for
        // this post type, so structured data works out of the box on sites that
        // never opened the Global SEO settings (e.g. migrated from Rank Math).
        // An explicit saved schema_type always wins. Mirrors the per-post-type
        // defaults the REST endpoint (Global_SEO_Endpoint::get_default_settings)
        // exposes to the admin UI.
        if (empty($settings['schema_type'])) {
            $default = $this->get_default_schema_type($post_type);
            if ($default !== null) {
                $settings = array_merge($default, $settings);
            }
        }

        return $settings;
    }

    /**
     * Default schema type (and sub-type) for a post type when unconfigured.
     *
     * Public since 2.15.1 so the editor's "enable structured data" fix saves
     * the same default the front end emits, not Article for every non-page
     * type (#1048).
     *
     * @since 1.15.x
     * @param string $post_type Post type slug
     * @return array|null ['schema_type' => ..., 'article_type' => ..., 'media_type' => ...] or null to emit nothing
     */
    public function get_default_schema_type(string $post_type): ?array {
        switch ($post_type) {
            case 'post':
                return ['schema_type' => 'Article', 'article_type' => 'BlogPosting', 'media_type' => ''];
            case 'page':
                return ['schema_type' => 'WebPage', 'article_type' => '', 'media_type' => ''];
            case 'attachment':
                return ['schema_type' => 'Media', 'article_type' => '', 'media_type' => 'ImageObject'];
            case 'product':
                // Only claim Product schema when WooCommerce is actually present,
                // so a generic CPT named "product" without WooCommerce still gets
                // WebPage rather than an offers-less Product graph.
                return class_exists('WooCommerce')
                    ? ['schema_type' => 'Product', 'article_type' => '', 'media_type' => '']
                    : ['schema_type' => 'WebPage', 'article_type' => '', 'media_type' => ''];
            default:
                // Another shop's product type, SureCart's sc_product among
                // them. The second of two places that resolve this default;
                // fixing only the settings endpoint would leave the frontend
                // still publishing WebPage (#256).
                if (\ThinkRank\Integrations\Commerce::is_product_post_type($post_type)) {
                    return ['schema_type' => 'Product', 'article_type' => '', 'media_type' => ''];
                }

                // Public custom post types (e.g. BetterDocs `docs`) get WebPage.
                $object = get_post_type_object($post_type);
                if ($object && empty($object->public)) {
                    return null;
                }
                return ['schema_type' => 'WebPage', 'article_type' => '', 'media_type' => ''];
        }
    }

    /**
     * Generate schema markup based on schema type
     *
     * @since 1.0.0
     * @param string   $schema_type  Schema type (e.g., 'Article', 'WebPage', 'Media')
     * @param string   $article_type Article type (e.g., 'BlogPosting', 'NewsArticle')
     * @param string   $media_type   Media type (e.g., 'ImageObject', 'VideoObject')
     * @param \WP_Post $post         WordPress post object
     * @return array Schema markup array
     */
    private function generate_schema(string $schema_type, string $article_type, string $media_type, \WP_Post $post): array {
        // Determine the actual type to use based on schema_type and sub-types
        $type = $schema_type;

        // Use article_type if schema_type is 'Article' and article_type is specified
        if ($schema_type === 'Article' && !empty($article_type)) {
            $type = $article_type;
        }

        // Use media_type if schema_type is 'Media' and media_type is specified
        if ($schema_type === 'Media' && !empty($media_type)) {
            $type = $media_type;
        }

        // Generate schema based on type
        switch ($type) {
            case 'Article':
            case 'BlogPosting':
            case 'NewsArticle':
            case 'ScholarlyArticle':
            case 'TechArticle':
                return $this->generate_article_schema($type, $post);

            case 'FAQPage':
                return $this->generate_faq_schema($post);

            case 'WebPage':
            case 'AboutPage':
            case 'ContactPage':
            case 'ProfilePage':
                return $this->generate_webpage_schema($type, $post);

            case 'ImageObject':
                return $this->generate_image_schema($post);

            case 'VideoObject':
                return $this->generate_video_schema($post);

            case 'Product':
                return $this->generate_product_schema($post);

            case 'Event':
                return $this->generate_event_schema($post);

            case 'Media':
                // Fallback to ImageObject if Media is selected but no media_type specified
                return $this->generate_image_schema($post);

            default:
                // Fallback to WebPage for unknown types
                return $this->generate_webpage_schema('WebPage', $post);
        }
    }

    /**
     * Generate Article schema markup
     *
     * @since 1.0.0
     * @param string   $type Article type
     * @param \WP_Post $post WordPress post object
     * @return array Schema markup
     */
    private function generate_article_schema(string $type, \WP_Post $post): array {
        $schema = [
            '@context' => self::SCHEMA_CONTEXT,
            '@type' => $type,
            'headline' => self::normalize_name(get_the_title($post)),
            'url' => get_permalink($post),
            'datePublished' => get_the_date('c', $post),
            'dateModified' => get_the_modified_date('c', $post),
        ];

        // Add description. Prefers the request's resolved description so the
        // article describes itself the same way in JSON-LD as in the head
        // (#766); a Bricks page's stored `post_content` is not on the page, so
        // the excerpt fallback must not describe it either (#651).
        $description = $this->schema_description($post);
        if ('' !== $description) {
            $schema['description'] = $description;
        }

        // Add author. No url when author archives are off and the user has
        // no website: the archive would only redirect home (#1339).
        $author_id = (int) $post->post_author;
        if ($author_id) {
            $schema['author'] = [
                '@type' => 'Person',
                'name' => self::normalize_name((string) get_the_author_meta('display_name', $author_id)),
            ];

            $author_url = \ThinkRank\SEO\Author_Archives_Manager::author_url($author_id);
            if ('' !== $author_url) {
                $schema['author']['url'] = $author_url;
            }
        }

        // Add publisher (site info)
        $schema['publisher'] = $this->get_publisher_schema();

        // Add featured image if available
        if (has_post_thumbnail($post)) {
            $image_id = get_post_thumbnail_id($post);
            $image_url = wp_get_attachment_image_url($image_id, 'full');
            if ($image_url) {
                $schema['image'] = [
                    '@type' => 'ImageObject',
                    'url' => $image_url,
                ];

                // Add image dimensions if available
                $image_meta = wp_get_attachment_metadata($image_id);
                if (!empty($image_meta['width']) && !empty($image_meta['height'])) {
                    $schema['image']['width'] = $image_meta['width'];
                    $schema['image']['height'] = $image_meta['height'];
                }
            }
        }

        // Add main entity of page
        $schema['mainEntityOfPage'] = [
            '@type' => 'WebPage',
            '@id' => get_permalink($post),
        ];

        return $schema;
    }

    /**
     * Generate FAQPage schema markup
     *
     * FAQPage previously fell through to generate_webpage_schema(), which emits a
     * WebPage-shaped object labelled @type FAQPage with no mainEntity — invalid for
     * rich results. Delegate to Schema_Builder instead, which owns the FAQ question
     * extraction already used by the deploy path, rather than growing a second
     * FAQ implementation here.
     *
     * Unlike the deploy path, this runs automatically on every post of the type with
     * no human reviewing the result, so questions that don't actually read as
     * questions are dropped and a page with none left falls back to WebPage — an
     * FAQPage with an empty mainEntity is worse than a valid WebPage.
     *
     * @since 1.32.0
     * @param \WP_Post $post WordPress post object
     * @return array Schema markup
     */
    private function generate_faq_schema(\WP_Post $post): array {
        if (!class_exists('ThinkRank\\SEO\\Schema_Builder')) {
            $builder_file = THINKRANK_PLUGIN_DIR . 'includes/seo/class-schema-builder.php';
            if (!file_exists($builder_file)) {
                return $this->generate_webpage_schema('WebPage', $post);
            }
            require_once $builder_file;
        }

        $excerpt = $this->post_excerpt_text($post);

        $builder = new \ThinkRank\SEO\Schema_Builder();
        $schema  = $builder->build_schema(
            'FAQPage',
            [
                // Becomes the FAQPage name.
                'title'   => self::normalize_name(get_the_title($post)),
                // Questions are read out of the whole body, so only a body
                // a logged-out visitor reads in full is handed over.
                'content' => \ThinkRank\SEO\Content_Access::sees_all($post)
                    ? \ThinkRank\SEO\Builder_Content::visible_content($post)
                    : '',
                'excerpt' => $excerpt ? wp_strip_all_tags($excerpt) : '',
                'url'     => get_permalink($post),
            ],
            get_post_type($post) === 'page' ? 'page' : 'post'
        );

        if (!empty($schema['_error'])) {
            return $this->generate_webpage_schema('WebPage', $post);
        }

        $schema['mainEntity'] = $this->filter_faq_entities($schema['mainEntity'] ?? []);

        // No usable Q&A pairs — emit a valid WebPage rather than an empty FAQPage.
        if (empty($schema['mainEntity'])) {
            return $this->generate_webpage_schema('WebPage', $post);
        }

        $schema['datePublished'] = get_the_date('c', $post);
        $schema['dateModified']  = get_the_modified_date('c', $post);

        return $schema;
    }

    /**
     * Keep only FAQ entities that genuinely read as a question/answer pair.
     *
     * Schema_Builder's content extraction falls back to a heading-followed-by-paragraph
     * pattern, which on an ordinary page matches every section and would fabricate Q&A
     * that never appears on the page as such.
     *
     * @since 1.32.0
     * @param array $entities Candidate mainEntity entries
     * @return array Filtered entries
     */
    private function filter_faq_entities(array $entities): array {
        $filtered = [];

        foreach ($entities as $entity) {
            $question = isset($entity['name']) ? trim((string) $entity['name']) : '';
            $answer   = isset($entity['acceptedAnswer']['text'])
                ? trim((string) $entity['acceptedAnswer']['text'])
                : '';

            // Any question mark the audit reads, not only ASCII `?` (#1686).
            if ($question === '' || $answer === '' || !\ThinkRank\SEO\Answer_Readiness::has_question_mark($question)) {
                continue;
            }

            $filtered[] = $entity;
        }

        return array_values($filtered);
    }

    /**
     * Generate WebPage schema markup
     *
     * @since 1.0.0
     * @param string   $type WebPage type
     * @param \WP_Post $post WordPress post object
     * @return array Schema markup
     */
    private function generate_webpage_schema(string $type, \WP_Post $post): array {
        $schema = [
            '@context' => self::SCHEMA_CONTEXT,
            '@type' => $type,
            'name' => self::normalize_name(get_the_title($post)),
            'url' => get_permalink($post),
            'datePublished' => get_the_date('c', $post),
            'dateModified' => get_the_modified_date('c', $post),
        ];

        // Add description, preferring the one already resolved for this
        // request over core's auto excerpt (#766).
        $description = $this->schema_description($post);
        if ('' !== $description) {
            $schema['description'] = $description;
        }

        // Add featured image if available
        if (has_post_thumbnail($post)) {
            $image_url = get_the_post_thumbnail_url($post, 'full');
            if ($image_url) {
                $schema['image'] = $image_url;
            }
        }

        return $schema;
    }

    /**
     * Generate ImageObject schema markup
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object (attachment)
     * @return array Schema markup
     */
    private function generate_image_schema(\WP_Post $post): array {
        $image_url = wp_get_attachment_url($post->ID);
        $image_meta = wp_get_attachment_metadata($post->ID);

        $schema = [
            '@context' => self::SCHEMA_CONTEXT,
            '@type' => 'ImageObject',
            'contentUrl' => $image_url,
            'url' => get_permalink($post),
            'name' => self::normalize_name(get_the_title($post)),
        ];

        // Add caption/description
        $caption = wp_get_attachment_caption($post->ID);
        if (!empty($caption)) {
            $schema['caption'] = self::normalize_name((string) $caption);
            $schema['description'] = self::normalize_description((string) $caption);
        }

        // Add dimensions
        if (!empty($image_meta['width']) && !empty($image_meta['height'])) {
            $schema['width'] = $image_meta['width'];
            $schema['height'] = $image_meta['height'];
        }

        // Add upload date
        $schema['uploadDate'] = get_the_date('c', $post);

        return $schema;
    }

    /**
     * Generate VideoObject schema markup
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object (attachment or post with video)
     * @return array Schema markup
     */
    private function generate_video_schema(\WP_Post $post): array {
        $schema = [
            '@context' => self::SCHEMA_CONTEXT,
            '@type' => 'VideoObject',
            'name' => self::normalize_name(get_the_title($post)),
            'url' => get_permalink($post),
        ];

        // Add description. Same resolution as the page-level types (#766); an
        // attachment's caption remains the last resort.
        $description = $this->schema_description($post);
        if ('' === $description) {
            $description = self::normalize_description(
                (string) wp_get_attachment_caption($post->ID)
            );
        }
        if ('' !== $description) {
            $schema['description'] = $description;
        }

        // For video attachments, add contentUrl
        if ($post->post_type === 'attachment') {
            $video_url = wp_get_attachment_url($post->ID);
            if ($video_url) {
                $schema['contentUrl'] = $video_url;
            }

            // Add upload date
            $schema['uploadDate'] = get_the_date('c', $post);
        }

        // Add thumbnail/poster image if available
        if (has_post_thumbnail($post)) {
            $thumbnail_url = get_the_post_thumbnail_url($post, 'full');
            if ($thumbnail_url) {
                $schema['thumbnailUrl'] = $thumbnail_url;
            }
        }

        // Add duration if available from meta
        $duration = get_post_meta($post->ID, '_thinkrank_video_duration', true);
        if (!empty($duration)) {
            $schema['duration'] = $duration; // Should be in ISO 8601 format (e.g., PT1M30S)
        }

        // Add embed URL if available from meta
        $embed_url = get_post_meta($post->ID, '_thinkrank_video_embed_url', true);
        if (!empty($embed_url)) {
            $schema['embedUrl'] = $embed_url;
        }

        return $schema;
    }

    /**
     * Generate Product schema markup
     *
     * Generates valid Schema.org Product markup with required and recommended properties.
     * Supports custom meta fields and WooCommerce integration.
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return array Schema markup
     */
    private function generate_product_schema(\WP_Post $post): array {
        // Base Product schema with required properties
        $schema = [
            '@context' => self::SCHEMA_CONTEXT,
            '@type' => 'Product',
            'name' => self::normalize_name(get_the_title($post)),
            'url' => get_permalink($post),
        ];

        // Add description (required for valid Product schema)
        $description = $this->get_product_description($post);
        if (!empty($description)) {
            $schema['description'] = $description;
        }

        // Add image (required for valid Product schema)
        $image = $this->get_product_image($post);
        if (!empty($image)) {
            $schema['image'] = $image;
        }

        // Add SKU if available
        $sku = $this->get_product_sku($post);
        if (!empty($sku)) {
            $schema['sku'] = $sku;
        }

        // WooCommerce's core "GTIN, UPC, EAN or ISBN" field. WooCommerce's own
        // Product markup, which this node replaces, publishes it (#951).
        $gtin = $this->woocommerce_gtin($this->woocommerce_product($post));
        if ('' !== $gtin) {
            $schema['gtin'] = $gtin;
        }

        // Add brand (recommended)
        $brand = $this->get_product_brand($post);
        if (!empty($brand)) {
            $schema['brand'] = [
                '@type' => 'Brand',
                'name' => self::normalize_name($brand),
            ];
        }

        // Shipping weight and size, as WooCommerce stores them (#1478).
        foreach ($this->woocommerce_measurements($this->woocommerce_product($post)) as $property => $value) {
            $schema[$property] = $value;
        }

        // Add offers (required for valid Product schema)
        $offers = $this->get_product_offers($post);
        if (!empty($offers)) {
            $schema['offers'] = $offers;
        }

        // Add aggregate rating (recommended)
        $rating = $this->get_product_rating($post);
        if (!empty($rating)) {
            $schema['aggregateRating'] = $rating;
        }

        // Add reviews (recommended)
        $reviews = $this->get_product_reviews($post);
        if (!empty($reviews)) {
            $schema['review'] = $reviews;
        }

        return $schema;
    }

    /**
     * Generate Event schema markup (placeholder)
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return array Schema markup
     */
    private function generate_event_schema(\WP_Post $post): array {
        // Basic Event schema - can be extended based on requirements
        return $this->generate_webpage_schema('WebPage', $post);
    }

    /**
     * Get publisher schema (Organization or Person)
     *
     * Names the organization the site configured (Schema Manager, then Site
     * Identity), the same one the graph's #organization node describes. It
     * used the WordPress site title and theme logo unconditionally, so a site
     * whose brand differs from its blog title published a second, logo-less
     * publisher on every post (#915). Schema_Graph points `publisher` at the
     * site entity whenever one is in the graph; this inline object is what
     * remains when none is.
     *
     * @since 1.0.0
     * @since 2.15.0 Prefers the configured organization name, URL and logo.
     * @return array Publisher schema
     */
    private function get_publisher_schema(): array {
        $configured = $this->site_schema_settings();

        // The configured organization name, else the Site Identity Site Name
        // (the name the WebSite node carries, #1331), which itself falls back
        // to the WordPress title.
        $publisher = [
            '@type' => 'Organization',
            'name' => self::normalize_name(self::first_filled(
                $configured['organization_name'] ?? null,
                \ThinkRank\SEO\Site_Identity_Manager::site_name()
            )),
            'url' => self::first_filled(
                $configured['organization_url'] ?? null,
                home_url()
            ),
        ];

        // Same logo order as the Organization node: Schema Manager logo, then
        // Site Identity's, then the theme's custom logo.
        $logo_url = self::first_filled(
            $configured['organization_logo'] ?? null,
            $configured['logo_url'] ?? null
        );

        if ('' === $logo_url) {
            $custom_logo_id = get_theme_mod('custom_logo');
            if ($custom_logo_id) {
                $logo_url = (string) wp_get_attachment_image_url($custom_logo_id, 'full');
            }
        }

        if ('' !== $logo_url) {
            $publisher['logo'] = [
                '@type' => 'ImageObject',
                'url' => $logo_url,
            ];
        }

        return $publisher;
    }

    /**
     * Site-wide Schema Manager settings, Site Identity values layered in.
     *
     * Memoized: an archive renders one publisher per listed post.
     *
     * @since 2.15.0
     * @return array
     */
    private function site_schema_settings(): array {
        if (null === $this->site_schema_settings) {
            $this->site_schema_settings = class_exists('ThinkRank\\SEO\\Schema_Management_System')
                ? \ThinkRank\SEO\Schema_Management_System::site_settings()
                : [];
        }

        return $this->site_schema_settings;
    }

    /**
     * First argument that is a non-empty string after trimming.
     *
     * @since 2.15.0
     * @param mixed ...$values Candidates in priority order.
     * @return string
     */
    private static function first_filled(...$values): string {
        foreach ($values as $value) {
            if (is_string($value) && '' !== trim($value)) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Get product description
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return string Product description
     */
    private function get_product_description(\WP_Post $post): string {
        // Try custom meta field first
        $description = get_post_meta($post->ID, '_thinkrank_product_description', true);

        // Then the description resolved for this request, so a product with a
        // hand-written meta description does not describe itself differently
        // in its Product node than in the head (#766). schema_description()
        // falls through to the excerpt on its own, and on a Bricks page that
        // excerpt comes from the visible body rather than the discarded
        // `post_content` (#651).
        if (empty($description)) {
            $description = $this->schema_description($post);
        }

        if (empty($description)) {
            $description = \ThinkRank\SEO\Content_Access::derived_description($post, 30);
        }

        // Normalised like every other description rather than merely stripped.
        // `_thinkrank_product_description` is the branch a product author is
        // most likely to be using, and it reached the Product node verbatim:
        // an `&amp;` stayed an entity and a trailing `[…]` stayed a marker,
        // which is the bug this was supposed to fix (#766).
        return self::normalize_description((string) $description);
    }

    /**
     * Get product image
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return array|string Product image data
     */
    private function get_product_image(\WP_Post $post) {
        // Try featured image first
        if (has_post_thumbnail($post)) {
            $image_id = get_post_thumbnail_id($post);
            $image_url = wp_get_attachment_image_url($image_id, 'full');

            if ($image_url) {
                $image_meta = wp_get_attachment_metadata($image_id);

                // SVGs, offloaded media and failed metadata regeneration all
                // report no dimensions. Omit the keys entirely — a literal JSON
                // null is an invalid value that Google flags, which is what the
                // previous `: null` fallback emitted (#471). Matches
                // Schema_Builder::format_image_schema().
                $image_object = [
                    '@type' => 'ImageObject',
                    'url' => $image_url,
                ];

                if (!empty($image_meta['width'])) {
                    $image_object['width'] = (int) $image_meta['width'];
                }

                if (!empty($image_meta['height'])) {
                    $image_object['height'] = (int) $image_meta['height'];
                }

                return $image_object;
            }
        }

        // Try custom meta field
        $custom_image = get_post_meta($post->ID, '_thinkrank_product_image', true);
        if (!empty($custom_image)) {
            return $custom_image;
        }

        return '';
    }

    /**
     * Get product SKU
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return string Product SKU
     */
    private function get_product_sku(\WP_Post $post): string {
        // Try custom meta field
        $sku = get_post_meta($post->ID, '_thinkrank_product_sku', true);

        // Try WooCommerce if available
        if (empty($sku) && function_exists('wc_get_product')) {
            $product = wc_get_product($post->ID);
            if ($product) {
                $sku = $product->get_sku();
            }
        }

        // Any other shop ThinkRank knows about, SureCart included (#256).
        if (empty($sku)) {
            $sku = \ThinkRank\Integrations\Commerce::product_data($post->ID)['sku'];
        }

        return (string) $sku;
    }

    /**
     * Get product brand
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return string Product brand
     */
    private function get_product_brand(\WP_Post $post): string {
        // Try custom meta field
        $brand = get_post_meta($post->ID, '_thinkrank_product_brand', true);

        // A WooCommerce product's brand comes from the commerce data below,
        // which reads the brand taxonomy the store chose and applies
        // `thinkrank_product_brand`. Reading `product_brand` here first would
        // override that choice (#1478). Anything else keeps the old lookup.
        if (empty($brand) && !\ThinkRank\Integrations\Woocommerce::owns((int) $post->ID) && taxonomy_exists('product_brand')) {
            $terms = get_the_terms($post->ID, 'product_brand');
            if (!empty($terms) && !is_wp_error($terms)) {
                $brand = $terms[0]->name;
            }
        }

        if (empty($brand)) {
            $brand = \ThinkRank\Integrations\Commerce::product_data($post->ID)['brand'];
        }

        return (string) $brand;
    }

    /**
     * Get product offers
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return array Product offers data
     */
    private function get_product_offers(\WP_Post $post): array {
        // A shop whose product carries several named prices publishes one
        // Offer each: a SureCart "Standard" and "Pro" are two offers a shopper
        // chooses between, not one price with a range (#256). Meta set by hand
        // still wins, because it is the site owner speaking.
        if ('' === (string) get_post_meta($post->ID, '_thinkrank_product_price', true)) {
            $commerce = \ThinkRank\Integrations\Commerce::product_data($post->ID);

            if (count($commerce['offers']) > 1) {
                return $commerce['offers'];
            }

            if (1 === count($commerce['offers'])) {
                return $commerce['offers'][0];
            }
        }

        $offers = [
            '@type' => 'Offer',
            'url' => get_permalink($post),
        ];

        $product = $this->woocommerce_product($post);

        // Get price
        $price = get_post_meta($post->ID, '_thinkrank_product_price', true);

        // A variable product's price is a range. get_price() is only the
        // cheapest variation, so the single Offer it produced matched one
        // variation; WooCommerce's own markup publishes the range (#951).
        $range = (empty($price) && null !== $product) ? $this->woocommerce_price_range($product) : null;

        if (null !== $range) {
            $offers['@type'] = 'AggregateOffer';
            $offers         += $range;
        } else {
            // Try WooCommerce if available
            if (empty($price) && null !== $product) {
                $price = $product->get_price();
            }

            if (empty($price)) {
                $price = \ThinkRank\Integrations\Commerce::product_data($post->ID)['price'];
            }

            if (!empty($price)) {
                $offers['price'] = (string) $price;
            }
        }

        // Get currency
        $currency = get_post_meta($post->ID, '_thinkrank_product_currency', true);

        // Try WooCommerce currency if available
        if (empty($currency) && function_exists('get_woocommerce_currency')) {
            $currency = get_woocommerce_currency();
        }

        if (empty($currency)) {
            $currency = \ThinkRank\Integrations\Commerce::product_data($post->ID)['currency'];
        }

        // Default to USD
        if (empty($currency)) {
            $currency = 'USD';
        }

        $offers['priceCurrency'] = $currency;

        // Get availability
        $availability = get_post_meta($post->ID, '_thinkrank_product_availability', true);

        // Try WooCommerce if available
        if (empty($availability) && null !== $product) {
            $availability = $this->woocommerce_availability($product);
        }

        if (empty($availability)) {
            $availability = \ThinkRank\Integrations\Commerce::product_data($post->ID)['availability'];
        }

        // Default to InStock
        if (empty($availability)) {
            $availability = 'InStock';
        }

        // Ensure proper schema.org URL format
        if (strpos($availability, 'https://schema.org/') !== 0) {
            $offers['availability'] = 'https://schema.org/' . $availability;
        } else {
            $offers['availability'] = $availability;
        }

        // Add price valid until if available
        $price_valid_until = get_post_meta($post->ID, '_thinkrank_product_price_valid_until', true);

        // WooCommerce never sets the meta above; a sale's end date is where a
        // store says how long the price holds (#951).
        if (empty($price_valid_until) && null !== $product) {
            $price_valid_until = $this->woocommerce_sale_end_date($product);
        }

        if (!empty($price_valid_until)) {
            $offers['priceValidUntil'] = $price_valid_until;
        }

        // The store selling the product, as WooCommerce's markup names it.
        if (null !== $product) {
            $offers['seller'] = [
                '@type' => 'Organization',
                'name'  => self::normalize_name(\ThinkRank\SEO\Site_Identity_Manager::site_name()),
                'url'   => home_url('/'),
            ];
        }

        return $offers;
    }

    /**
     * The WooCommerce product behind a post, or null without WooCommerce.
     *
     * @since 2.17.1
     * @param \WP_Post $post Product post.
     * @return object|null WC_Product.
     */
    private function woocommerce_product(\WP_Post $post): ?object {
        if (!function_exists('wc_get_product')) {
            return null;
        }

        $product = wc_get_product($post->ID);

        return is_object($product) ? $product : null;
    }

    /**
     * The product's GTIN from WooCommerce's core field (WooCommerce 9.2+).
     *
     * Digits only and a valid GTIN length, the same check WooCommerce applies
     * before it publishes the value.
     *
     * @since 2.17.1
     * @param object|null $product WC_Product.
     * @return string GTIN, or '' when there is none.
     */
    private function woocommerce_gtin(?object $product): string {
        if (null === $product || !method_exists($product, 'get_global_unique_id')) {
            return '';
        }

        $gtin = preg_replace('/[^0-9]/', '', (string) $product->get_global_unique_id());

        return (is_string($gtin) && preg_match('/^(\d{8}|\d{12,14})$/', $gtin)) ? $gtin : '';
    }

    /**
     * UN/CEFACT codes for WooCommerce's weight and dimension units.
     *
     * schema.org's QuantitativeValue takes the unit as a UN/CEFACT Common
     * Code; these are every unit WooCommerce's settings offer.
     *
     * @since 2.21.0
     * @var array<string,string>
     */
    private const UNIT_CODES = [
        'kg'  => 'KGM',
        'g'   => 'GRM',
        'lbs' => 'LBR',
        'oz'  => 'ONZ',
        'cm'  => 'CMT',
        'm'   => 'MTR',
        'mm'  => 'MMT',
        'in'  => 'INH',
        'yd'  => 'YRD',
    ];

    /**
     * A product's weight and dimensions as Product properties.
     *
     * Rank Math publishes them, and a store switching from it lost them from
     * every Product node (#1478). WooCommerce's length is the product's depth
     * in schema.org's terms. Each is published only when the product has a
     * positive number for it, so an empty field adds nothing.
     *
     * @since 2.21.0
     * @param object|null $product WC_Product.
     * @return array<string,array<string,mixed>> weight/width/height/depth => QuantitativeValue.
     */
    private function woocommerce_measurements(?object $product): array {
        if (null === $product) {
            return [];
        }

        $fields = [
            'weight' => ['get_weight', 'woocommerce_weight_unit'],
            'width'  => ['get_width', 'woocommerce_dimension_unit'],
            'height' => ['get_height', 'woocommerce_dimension_unit'],
            'depth'  => ['get_length', 'woocommerce_dimension_unit'],
        ];

        $measurements = [];

        foreach ($fields as $property => [$getter, $unit_option]) {
            if (!method_exists($product, $getter)) {
                continue;
            }

            $raw = trim((string) $product->$getter());

            if ('' === $raw || !is_numeric($raw) || (float) $raw <= 0) {
                continue;
            }

            $value = [
                '@type' => 'QuantitativeValue',
                // An int stays an int and a decimal a decimal, so "2" is not
                // published as 2.0.
                'value' => $raw + 0,
            ];

            $unit = strtolower(trim((string) get_option($unit_option, '')));

            if (isset(self::UNIT_CODES[$unit])) {
                $value['unitCode'] = self::UNIT_CODES[$unit];
            } elseif ('' !== $unit) {
                // A unit another plugin added: still say what it is.
                $value['unitText'] = $unit;
            }

            $measurements[$property] = $value;
        }

        return $measurements;
    }

    /**
     * A variable product's price range as AggregateOffer properties.
     *
     * @since 2.17.1
     * @param object $product WC_Product.
     * @return array|null lowPrice, highPrice and offerCount, or null when the
     *                    product is not variable or all variations cost the same.
     */
    private function woocommerce_price_range(object $product): ?array {
        if (!method_exists($product, 'is_type') || !$product->is_type('variable')
            || !method_exists($product, 'get_variation_prices')) {
            return null;
        }

        $prices = $product->get_variation_prices(true);
        $prices = is_array($prices['price'] ?? null) ? array_map('strval', $prices['price']) : [];
        $prices = array_values(array_filter($prices, 'is_numeric'));

        if (empty($prices)) {
            return null;
        }

        $low  = $prices[0];
        $high = $prices[0];
        foreach ($prices as $price) {
            if ((float) $price < (float) $low) {
                $low = $price;
            }
            if ((float) $price > (float) $high) {
                $high = $price;
            }
        }

        if ((float) $low === (float) $high) {
            return null;
        }

        return [
            'lowPrice'   => $low,
            'highPrice'  => $high,
            'offerCount' => count($prices),
        ];
    }

    /**
     * Schema.org availability for a product's WooCommerce stock status.
     *
     * "On backorder" counts as in stock to WooCommerce, so is_in_stock()
     * alone published a backordered product as InStock (#951).
     *
     * @since 2.17.1
     * @param object $product WC_Product.
     * @return string BackOrder, InStock or OutOfStock.
     */
    private function woocommerce_availability(object $product): string {
        if (!$product->is_in_stock()) {
            return 'OutOfStock';
        }

        $status = method_exists($product, 'get_stock_status') ? (string) $product->get_stock_status() : '';

        return 'onbackorder' === $status ? 'BackOrder' : 'InStock';
    }

    /**
     * The date a product's current sale ends, as Y-m-d.
     *
     * For a variable product, the variation with the lowest sale price, which
     * is the one WooCommerce's own markup takes the date from.
     *
     * @since 2.17.1
     * @param object $product WC_Product.
     * @return string Date, or '' when the product is not on sale or the sale
     *                has no end date.
     */
    private function woocommerce_sale_end_date(object $product): string {
        if (!method_exists($product, 'is_on_sale') || !$product->is_on_sale()) {
            return '';
        }

        $source = $product;

        if (method_exists($product, 'is_type') && $product->is_type('variable')
            && method_exists($product, 'get_variation_prices') && function_exists('wc_get_product')) {
            $prices  = $product->get_variation_prices(true);
            $sale    = is_array($prices['sale_price'] ?? null) ? $prices['sale_price'] : [];
            $regular = is_array($prices['regular_price'] ?? null) ? $prices['regular_price'] : [];
            $lowest  = null;

            foreach ($sale as $variation_id => $sale_price) {
                $on_sale = isset($regular[$variation_id]) && (float) $sale_price < (float) $regular[$variation_id];
                if ($on_sale && (null === $lowest || (float) $sale_price < (float) $sale[$lowest])) {
                    $lowest = $variation_id;
                }
            }

            $variation = null !== $lowest ? wc_get_product($lowest) : null;
            if (!is_object($variation)) {
                return '';
            }
            $source = $variation;
        }

        $date = method_exists($source, 'get_date_on_sale_to') ? $source->get_date_on_sale_to() : null;

        return (is_object($date) && method_exists($date, 'getTimestamp'))
            ? gmdate('Y-m-d', (int) $date->getTimestamp())
            : '';
    }

    /**
     * Get product aggregate rating
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return array Product rating data
     */
    private function get_product_rating(\WP_Post $post): array {
        $rating = [];

        // Try custom meta fields
        $rating_value = get_post_meta($post->ID, '_thinkrank_product_rating_value', true);
        $rating_count = get_post_meta($post->ID, '_thinkrank_product_rating_count', true);

        // Try WooCommerce if available
        if ((empty($rating_value) || empty($rating_count)) && function_exists('wc_get_product')) {
            $product = wc_get_product($post->ID);
            if ($product) {
                $wc_rating_count = $product->get_rating_count();
                $wc_average = $product->get_average_rating();

                if ($wc_rating_count > 0 && $wc_average > 0) {
                    $rating_value = $wc_average;
                    $rating_count = $wc_rating_count;
                }
            }
        }

        if (empty($rating_value) || empty($rating_count)) {
            $commerce = \ThinkRank\Integrations\Commerce::product_data($post->ID);

            if ('' !== $commerce['rating_value'] && $commerce['rating_count'] > 0) {
                $rating_value = $commerce['rating_value'];
                $rating_count = $commerce['rating_count'];
            }
        }

        // Only return rating if we have both value and count
        if (!empty($rating_value) && !empty($rating_count)) {
            $rating = [
                '@type' => 'AggregateRating',
                'ratingValue' => (string) $rating_value,
                'reviewCount' => (int) $rating_count,
                'bestRating' => '5',
            ];
        }

        return $rating;
    }

    /**
     * Get product reviews
     *
     * @since 1.0.0
     * @param \WP_Post $post WordPress post object
     * @return array Product reviews data
     */
    private function get_product_reviews(\WP_Post $post): array {
        $reviews = [];

        // Try WooCommerce reviews if available
        if (function_exists('wc_get_product')) {
            $product = wc_get_product($post->ID);
            if ($product) {
                $comments = get_comments([
                    'post_id' => $post->ID,
                    'status' => 'approve',
                    'type' => 'review',
                    'number' => 5, // Limit to 5 most recent reviews
                ]);

                foreach ($comments as $comment) {
                    $rating = get_comment_meta($comment->comment_ID, 'rating', true);

                    if (!empty($rating)) {
                        $reviews[] = [
                            '@type' => 'Review',
                            'reviewRating' => [
                                '@type' => 'Rating',
                                'ratingValue' => (string) $rating,
                                'bestRating' => '5',
                            ],
                            'author' => [
                                '@type' => 'Person',
                                'name' => self::normalize_name((string) $comment->comment_author),
                            ],
                            // Decoded, not collapsed: a review keeps its line breaks.
                            'reviewBody' => \ThinkRank\Core\Seo_Text::decode_schema_entities(wp_strip_all_tags((string) $comment->comment_content)),
                            'datePublished' => get_comment_date('c', $comment),
                        ];
                    }
                }
            }
        }

        // Try custom meta field for manual reviews
        if (empty($reviews)) {
            $custom_reviews = get_post_meta($post->ID, '_thinkrank_product_reviews', true);
            if (!empty($custom_reviews) && is_array($custom_reviews)) {
                $reviews = $custom_reviews;
            }
        }

        return $reviews;
    }

    /**
     * The post's excerpt, taken from content the page actually renders.
     *
     * `get_the_excerpt()` falls back to trimming `post_content`, which a Bricks
     * page discards — so on one of those it describes text no visitor sees. A
     * hand-written excerpt is the author's own summary and still wins, because
     * `superseding_excerpt_source()` yields nothing for a post that has one
     * (#651).
     *
     * @since 2.3.1
     * @param \WP_Post $post Post being described.
     * @return string
     */
    private function post_excerpt_text(\WP_Post $post): string {
        $superseding = \ThinkRank\SEO\Builder_Content::superseding_excerpt_source($post);

        return '' !== $superseding
            ? \ThinkRank\SEO\Pattern_Resolver::derive_excerpt($superseding, 30)
            : \ThinkRank\SEO\Content_Access::excerpt($post);
    }

    /**
     * The description a schema node should carry for a post.
     *
     * Prefers the description ThinkRank already resolved for this request —
     * the same value behind `<meta name="description">`, og:description and
     * twitter:description, with the author's own meta at the top of its
     * fallback chain. Schema used the auto excerpt instead, so a page with a
     * hand-written description described itself one way to crawlers reading
     * the head and another way to answer engines reading the JSON-LD (#766).
     *
     * The resolver is only consulted for the post the request is actually
     * about. A node describing some other post (a related item, a listing
     * entry) must not inherit this page's description, so those keep deriving
     * their own excerpt.
     *
     * @since 2.10.0
     *
     * @param \WP_Post $post Post being described.
     * @return string Description, or '' when nothing resolves.
     */
    private function schema_description(\WP_Post $post): string {
        if (is_callable($this->description_resolver) && $this->describes_queried_object($post)) {
            $resolved = (string) call_user_func($this->description_resolver);

            if ('' !== trim($resolved)) {
                return self::normalize_description($resolved);
            }
        }

        return self::normalize_description($this->post_excerpt_text($post));
    }

    /**
     * Whether this post is the one the current request is about.
     *
     * @since 2.10.0
     *
     * @param \WP_Post $post Post being described.
     * @return bool
     */
    private function describes_queried_object(\WP_Post $post): bool {
        if (!function_exists('is_singular') || !is_singular()) {
            return false;
        }

        return (int) $post->ID === (int) get_queried_object_id();
    }

    /**
     * Make a title or name fit to appear in JSON-LD.
     *
     * get_the_title() is texturized and keeps markup, and term names and the
     * site name are stored esc_html()'d, so headline and name carried
     * `&#038;`, `&#8217;`, `&amp;` and tags while the description beside them
     * was already decoded (#976).
     *
     * @since 2.14.3
     *
     * @param string $name Raw title or name.
     * @return string
     */
    private static function normalize_name(string $name): string {
        return \ThinkRank\Core\Seo_Text::normalize_schema_name($name);
    }

    /**
     * Make a description fit to appear in JSON-LD.
     *
     * Delegates to Seo_Text so the Schema Manager's builder, whose deployed
     * nodes outrank this class's, normalises exactly the same way (#766).
     *
     * @since 2.10.0
     *
     * @param string $description Raw description.
     * @return string
     */
    private static function normalize_description(string $description): string {
        return \ThinkRank\Core\Seo_Text::normalize_schema_text($description);
    }

    /**
     * Types a deployed node describes with the post's own description.
     *
     * Schema_Builder fills `description` for these from the post excerpt or
     * content and nothing else; the Schema Manager form has no description
     * field for them. Types with such a field (Product, Event, HowTo,
     * SoftwareApplication, VideoObject, Person) are absent on purpose: what the
     * author typed there is theirs, not a stale copy of the page summary.
     *
     * @since 2.10.0
     * @var string[]
     */
    private const POST_DESCRIBED_TYPES = [
        'WebPage', 'AboutPage', 'ContactPage', 'ProfilePage',
        'Article', 'BlogPosting', 'NewsArticle', 'TechnicalArticle', 'ScholarlyArticle', 'Report',
    ];

    /**
     * Give a deployed node the description the automatic node would carry.
     *
     * A node deployed through the Schema Manager is a snapshot taken when the
     * author pressed Deploy, and it outranks the node this class builds. So a
     * page that deployed AboutPage, ContactPage or ProfilePage (#624), or an
     * Article, published a frozen excerpt instead of the description the head
     * resolves, and kept it after the meta description was edited. Replacing
     * it here, at output, makes the two nodes agree and fixes existing
     * deployments without a redeploy.
     *
     * Leaves the node alone when it is not about the queried post, or when
     * nothing resolves, so the stored value still stands in that case.
     *
     * @since 2.10.0
     *
     * @param array    $node        Deployed schema node.
     * @param string   $schema_type Deployed schema type.
     * @param \WP_Post $post        Post the node was deployed on.
     * @return array
     */
    public function refresh_deployed_description(array $node, string $schema_type, \WP_Post $post): array {
        $type = '' !== $schema_type ? $schema_type : (string) ($node['@type'] ?? '');

        if (!in_array($type, self::POST_DESCRIBED_TYPES, true)) {
            return $node;
        }

        if (!is_callable($this->description_resolver) || !$this->describes_queried_object($post)) {
            return $node;
        }

        $resolved = self::normalize_description((string) call_user_func($this->description_resolver));

        if ('' !== $resolved) {
            $node['description'] = $resolved;
        }

        return $node;
    }

    /**
     * Types whose deployed node takes its dates from the post.
     *
     * Schema_Builder fills datePublished and dateModified for these from the
     * post's own dates and nothing else: the post-described types, and Review,
     * whose datePublished is the post's (its form has no date field).
     *
     * @since 2.22.0
     * @var string[]
     */
    private const POST_DATED_TYPES = [
        'WebPage', 'AboutPage', 'ContactPage', 'ProfilePage',
        'Article', 'BlogPosting', 'NewsArticle', 'TechnicalArticle', 'ScholarlyArticle', 'Report',
        'Review',
    ];

    /**
     * Longest headline Schema_Builder writes, in characters.
     *
     * @since 2.22.0
     * @var int
     */
    private const DEPLOYED_HEADLINE_LENGTH = 110;

    /**
     * Headlines built from each post's past titles, memoised per request.
     *
     * @since 2.22.0
     * @var array<int, string[]>
     */
    private array $past_title_headlines = [];

    /**
     * Bring a deployed node up to date with the post it describes.
     *
     * A deployed node is a snapshot from Deploy time, and nothing redeploys it
     * when the post is saved. So besides the description
     * (refresh_deployed_description()), it kept the publish date, modified
     * date and headline it was deployed with: a post edited, re-dated or
     * retitled after Deploy told search engines it never changed (#1707).
     *
     * The dates always come from the post, as the automatic node's do: they
     * are facts about the post, not something the author wrote. The headline
     * is refreshed only when it is provably one the post's own title produced;
     * see refresh_deployed_headline().
     *
     * @since 2.22.0
     *
     * @param array    $node        Deployed schema node.
     * @param string   $schema_type Deployed schema type.
     * @param \WP_Post $post        Post the node was deployed on.
     * @return array
     */
    public function refresh_deployed_node(array $node, string $schema_type, \WP_Post $post): array {
        $node = $this->refresh_deployed_description($node, $schema_type, $post);

        $type = '' !== $schema_type ? $schema_type : (string) ($node['@type'] ?? '');

        if (!in_array($type, self::POST_DATED_TYPES, true) || !$this->describes_queried_object($post)) {
            return $node;
        }

        // ISO 8601 with an offset, as Schema_Builder writes them (#465). Only
        // keys the snapshot already carries: a node deployed without one is
        // not given a property its type's builder never set.
        $dates = [
            'datePublished' => get_the_date('c', $post),
            'dateModified'  => get_the_modified_date('c', $post),
        ];

        foreach ($dates as $key => $value) {
            if (array_key_exists($key, $node) && is_string($value) && '' !== $value) {
                $node[$key] = $value;
            }
        }

        return $this->refresh_deployed_headline($node, $post);
    }

    /**
     * Give a deployed headline the post's current title, when it came from a past one.
     *
     * The title the headline was built from at Deploy time is not stored, and
     * a headline can be written by hand (the Schema tab imports and edits raw
     * JSON-LD). Overwriting every headline that differs from the title would
     * throw those away. So the headline is replaced only when it equals,
     * after the builder's own normalising and 110-character cut, a title the
     * post has had: its current title, or the title of one of its revisions.
     * Anything else (a hand-written headline, one built from an SEO title, a
     * post with revisions switched off) keeps the stored value.
     *
     * @since 2.22.0
     *
     * @param array    $node Deployed schema node.
     * @param \WP_Post $post Post the node describes.
     * @return array
     */
    private function refresh_deployed_headline(array $node, \WP_Post $post): array {
        if (!isset($node['headline']) || !is_string($node['headline'])) {
            return $node;
        }

        $current = self::deployed_headline((string) $post->post_title);
        $stored  = trim($node['headline']);

        if ('' === $current || $stored === $current) {
            return $node;
        }

        if (in_array($stored, $this->past_title_headlines((int) $post->ID), true)) {
            $node['headline'] = $current;
        }

        return $node;
    }

    /**
     * The headline Schema_Builder writes for a title.
     *
     * @since 2.22.0
     *
     * @param string $title Raw post title.
     * @return string
     */
    private static function deployed_headline(string $title): string {
        return \ThinkRank\Core\Seo_Text::trim_to_length(
            \ThinkRank\Core\Seo_Text::normalize_schema_text($title),
            self::DEPLOYED_HEADLINE_LENGTH
        );
    }

    /**
     * Headlines the post's revision titles would have produced.
     *
     * One query for the distinct titles rather than wp_get_post_revisions(),
     * which loads every revision's full content. Asked only when the stored
     * headline differs from the current title, and once per post per request.
     *
     * @since 2.22.0
     *
     * @param int $post_id Post ID.
     * @return string[]
     */
    private function past_title_headlines(int $post_id): array {
        if (isset($this->past_title_headlines[$post_id])) {
            return $this->past_title_headlines[$post_id];
        }

        global $wpdb;

        $titles = [];
        if ($post_id > 0 && isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_col')) {
            $titles = (array) $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT post_title FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'",
                    $post_id
                )
            );
        }

        $headlines = [];
        foreach ($titles as $title) {
            $headline = self::deployed_headline((string) $title);
            if ('' !== $headline) {
                $headlines[] = $headline;
            }
        }

        $this->past_title_headlines[$post_id] = array_values(array_unique($headlines));

        return $this->past_title_headlines[$post_id];
    }

    /**
     * Register generated schema with the request's schema graph.
     *
     * Replaces the direct echo this class used to do: the graph arbitrates
     * between this post-type-wide schema and the Schema Manager's per-post
     * deployment, then emits one linked @graph (#355).
     *
     * @since 1.32.0
     * @param array  $schema      Schema markup array
     * @param string $schema_type Schema @type
     * @param string $source      Producer key used for precedence
     * @return void
     */
    private function register_schema(array $schema, string $schema_type, string $source): void {
        if (empty($schema)) {
            return;
        }

        if (!class_exists('ThinkRank\\Frontend\\Schema_Graph')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/frontend/class-schema-graph.php';
        }

        Schema_Graph::instance()->add_primary($schema, $schema_type, $source);
    }
}
