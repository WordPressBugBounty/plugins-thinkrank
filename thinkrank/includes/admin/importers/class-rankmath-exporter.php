<?php

/**
 * Rank Math Exporter
 *
 * Reads Rank Math data from postmeta/termmeta/options and normalizes
 * into the canonical snapshot format.
 *
 * CRITICAL: rank_math_robots is a serialized array — use Safe_Unserializer
 * then in_array() to check for 'noindex'/'nofollow'.
 *
 * @package ThinkRank\Admin\Importers
 * @since 2.0.0
 */

declare(strict_types=1);

namespace ThinkRank\Admin\Importers;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Rankmath Exporter Class
 *
 * @since 2.0.0
 */
class Rankmath_Exporter extends Abstract_Plugin_Exporter {

    /**
     * Rank Math rich-snippet slug => ThinkRank schema-type vocabulary.
     *
     * ThinkRank's supported types come from Schema_Settings_Config::
     * get_supported_schema_types() (PascalCase). Rank Math stores lowercase
     * slugs and uses 'off' for "no schema". Slugs with no ThinkRank equivalent
     * (book, course, recipe, service, music, video, jobposting) and 'off'/'none'
     * map to '' so the migrator's empty-skip leaves no invalid schema-type value
     * behind. Review's rating fields are carried in the record's `extended`
     * (review_schema) and migrated into the post's schema form data.
     */
    private const SCHEMA_TYPE_MAP = [
        'article'     => 'Article',
        'product'     => 'Product',
        'woocommerce' => 'Product',
        'software'    => 'SoftwareApplication',
        'event'       => 'Event',
        'howto'       => 'HowTo',
        'faq'         => 'FAQPage',
        'person'      => 'Person',
        'restaurant'  => 'LocalBusiness',
        'review'      => 'Review',
        'video'       => 'VideoObject',
    ];

    /**
     * Rank Math MODERN schema @type => ThinkRank schema-type vocabulary.
     *
     * Current Rank Math stores per-post schema under `rank_math_schema_{Type}`
     * meta (a serialized block carrying an `@type` and a `metadata.isPrimary`
     * flag) rather than the legacy `rank_math_rich_snippet` slug. These keys are
     * already PascalCase schema.org types. Subtypes with no distinct ThinkRank
     * equivalent fold onto their nearest supported parent (e.g. BlogPosting →
     * Article); types ThinkRank does not model (Recipe, …) are absent and
     * resolve to '' (no schema). VideoObject maps through to ThinkRank's
     * VideoObject and its block fields are migrated into the schema form data.
     */
    private const MODERN_SCHEMA_TYPE_MAP = [
        'article'             => 'Article',
        'blogposting'         => 'Article',
        'newsarticle'         => 'Article',
        'product'             => 'Product',
        'woocommerceproduct'  => 'Product',
        'event'               => 'Event',
        // Rank Math's Event form stores the chosen subtype as the block's
        // @type, so every Event subtype it offers lands here. ThinkRank keeps
        // the subtype in the Event form's `event_type` (#1286).
        'businessevent'       => 'Event',
        'childrensevent'      => 'Event',
        'comedyevent'         => 'Event',
        'danceevent'          => 'Event',
        'deliveryevent'       => 'Event',
        'educationevent'      => 'Event',
        'exhibitionevent'     => 'Event',
        'festival'            => 'Event',
        'foodevent'           => 'Event',
        'literaryevent'       => 'Event',
        'musicevent'          => 'Event',
        'publicationevent'    => 'Event',
        'saleevent'           => 'Event',
        'screeningevent'      => 'Event',
        'socialevent'         => 'Event',
        'sportsevent'         => 'Event',
        'theaterevent'        => 'Event',
        'visualartsevent'     => 'Event',
        'howto'               => 'HowTo',
        'faqpage'             => 'FAQPage',
        'person'              => 'Person',
        'localbusiness'       => 'LocalBusiness',
        'restaurant'          => 'LocalBusiness',
        'softwareapplication' => 'SoftwareApplication',
        'review'              => 'Review',
        'organization'        => 'Organization',
        'videoobject'         => 'VideoObject',
    ];

    /**
     * Deny-list of sensitive option-key fragments stripped from the raw option
     * capture (see capture_raw_options()). Account-bound secrets must never be
     * persisted into our wp_options snapshot — Search Console / Analytics are
     * always a fresh connect in ThinkRank, never a migrated token.
     *
     * Matches: tokens, secrets, credentials, api keys, connected-account emails
     * (console_email*), OAuth material (console_authorization_code, oauth_*)
     * and authentication fields. `auth` is matched via `authoriz|authenticat|
     * (^|[_-])auth([_-]|$)` rather than a bare `auth` so legitimate `author_*`
     * keys (author_custom_robots, authors_sitemap, …) are NOT stripped.
     *
     * Google service-account material is matched too (#1561): the Instant
     * Indexing plugin keeps the whole service-account JSON, private key
     * included, in `json_key` as ONE string, so the recursive redactor can only
     * drop it by its key. `private_key` / `client_email` cover the same JSON
     * stored decoded. ThinkRank has no Google Indexing API, so nothing reads
     * any of it.
     */
    private const SENSITIVE_KEY_PATTERN =
        '/token|secret|credential|api_key|json_key|private_key|client_email|console_email|oauth|authoriz|authenticat|(^|[_-])auth([_-]|$)/i';

    /**
     * Upper bound on IndexNow history entries carried into the snapshot, so a
     * runaway source log cannot bloat the settings chunk. Overflow is reported
     * via the record's `truncated` count, never dropped silently.
     */
    private const MAX_INDEXNOW_LOG_ENTRIES = 1000;

    /**
     * Constructor
     */
    public function __construct() {
        $this->plugin_slug = 'rankmath';
        $this->plugin_name = 'Rank Math';
        $this->plugin_file = 'seo-by-rank-math/rank-math.php';
        $this->meta_key_prefix = 'rank_math_';
        // Rank Math Pro keeps the GTIN under a key with a leading underscore,
        // on products and on each variation, which the prefix never matched:
        // no store's identifiers were imported (#1477).
        $this->extra_post_meta_keys = [self::GTIN_META_KEY];
        $this->option_keys = ['rank-math-options-general', 'rank-math-options-titles'];
    }

    /**
     * {@inheritDoc}
     */
    public function detect(): bool {
        global $wpdb;

        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 1",
                $wpdb->esc_like($this->meta_key_prefix) . '%'
            )
        );

        return $count > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function get_available_types(): array {
        global $wpdb;

        $types = [];

        $post_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like($this->meta_key_prefix) . '%'
            )
        );
        if ($post_count > 0) {
            $types['postmeta'] = $post_count;
        }

        $term_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT term_id) FROM {$wpdb->termmeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like($this->meta_key_prefix) . '%'
            )
        );
        if ($term_count > 0) {
            $types['termmeta'] = $term_count;
        }

        $user_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like($this->meta_key_prefix) . '%'
            )
        );
        if ($user_count > 0) {
            $types['usermeta'] = $user_count;
        }

        // Redirection rules and 404 hits live in Rank Math's own tables. Both
        // have a ThinkRank Pro home (Redirections & 404 Monitor), so they are
        // offered as exportable types whenever the source table holds rows.
        $redirection_count = $this->count_source_table_rows('rank_math_redirections');
        if ($redirection_count > 0) {
            $types['redirections'] = $redirection_count;
        }

        $log_count = $this->count_source_table_rows('rank_math_404_logs');
        if ($log_count > 0) {
            $types['404_logs'] = $log_count;
        }

        // FAQ / HowTo blocks live in post_content, not in any meta table, so
        // they are invisible to every count above. Without this type they were
        // never migrated at all and simply broke when Rank Math went away
        // (#777).
        $block_count = Block_Converter::count_posts();
        if ($block_count > 0) {
            $types[Block_Converter::TYPE] = $block_count;
        }

        foreach ($this->option_keys as $key) {
            if (get_option($key, null) !== null) {
                $types['settings'] = 1;
                break;
            }
        }

        return $types;
    }

    /**
     * Count rows in one of Rank Math's own tables, tolerating its absence
     * (modules can be disabled, and the standalone plugin ships fewer tables).
     *
     * @param string $unprefixed Table name without the `$wpdb->prefix`
     * @return int Row count, or 0 when the table does not exist
     */
    private function count_source_table_rows(string $unprefixed): int {
        global $wpdb;

        $table = $wpdb->prefix . $unprefixed;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if (!$exists) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    /**
     * {@inheritDoc}
     */
    /**
     * Rank Math's WooCommerce settings in ThinkRank's free vocabulary
     * (`thinkrank_woocommerce_seo`). Only keys Rank Math stored are returned.
     *
     * @param array $general rank-math-options-general
     * @return array<string, mixed>
     */
    private function extract_rm_woocommerce_settings(array $general): array {
        $settings = [];

        $brand = (string) ($general['product_brand'] ?? '');
        if ('' !== $brand && 'custom' !== $brand) {
            $settings['brand_taxonomy'] = sanitize_key($brand);
        }
        if (isset($general['remove_shop_snippet_data'])) {
            // Rank Math's switch removes the markup; ThinkRank's keeps it.
            $settings['shop_archive_schema'] = 'on' !== $general['remove_shop_snippet_data'];
        }
        if (isset($general['wc_remove_generator'])) {
            $settings['remove_generator'] = 'on' === $general['wc_remove_generator'];
        }

        return $settings;
    }

    /**
     * The URL bases Rank Math removed, as ThinkRank's permalink switches.
     *
     * Strip Category Base is a general Links setting. The three product
     * switches are applied only by Rank Math's WooCommerce module: with the
     * module off the store serves based URLs whatever they say, so they export
     * as off rather than moving every product URL on import (#1550).
     *
     * @since 2.21.1
     *
     * @param array $general rank-math-options-general
     * @return array<string, bool>
     */
    private function extract_rm_permalinks(array $general): array {
        $modules = get_option('rank_math_modules', []);
        $woocommerce = is_array($modules) && in_array('woocommerce', $modules, true);
        $on = static fn(string $key): bool => ($general[$key] ?? 'off') === 'on';

        return [
            'remove_category_base'            => $on('strip_category_base'),
            'remove_product_base'             => $woocommerce && $on('wc_remove_product_base'),
            'remove_product_category_base'    => $woocommerce && $on('wc_remove_category_base'),
            'remove_product_category_parents' => $woocommerce && $on('wc_remove_category_parent_slugs'),
        ];
    }

    /**
     * Rank Math Pro's WooCommerce settings in ThinkRank Pro's vocabulary
     * (`thinkrank_pro_woocommerce`). Only keys Rank Math stored are returned.
     *
     * Rank Math ties hidden products and empty product categories to one
     * switch, so both ThinkRank switches follow it.
     *
     * @param array $general rank-math-options-general
     * @return array<string, mixed>
     */
    private function extract_rm_pro_woocommerce(array $general): array {
        $settings = [];

        if (isset($general['noindex_hidden_products'])) {
            $noindex = 'on' === $general['noindex_hidden_products'];
            $settings['noindex_hidden_products'] = $noindex;
            $settings['noindex_empty_product_categories'] = $noindex;
        }
        if (isset($general['show_gtin'])) {
            $settings['show_identifier'] = 'on' === $general['show_gtin'];
        }
        if ('' !== trim((string) ($general['gtin_label'] ?? ''))) {
            $settings['identifier_label'] = sanitize_text_field((string) $general['gtin_label']);
        }
        if ('custom' === ($general['product_brand'] ?? '') && '' !== trim((string) ($general['custom_product_brand'] ?? ''))) {
            $settings['custom_brand'] = sanitize_text_field((string) $general['custom_product_brand']);
        }

        return $settings;
    }

    /**
     * Rank Math Pro's GTIN meta key, on products and on each variation.
     */
    private const GTIN_META_KEY = '_rank_math_gtin_code';

    protected function export_postmeta_page(int $page): array {
        $post_ids = $this->get_post_ids_with_meta($page);

        if (empty($post_ids)) {
            return [];
        }

        $records = [];
        foreach ($post_ids as $post_id) {
            $post_id = (int) $post_id;
            $meta = $this->get_all_plugin_meta($post_id);

            if (empty($meta)) {
                continue;
            }

            // CRITICAL: rank_math_robots is a serialized indexed array of
            // directive strings (noindex, nofollow, noarchive, noimageindex,
            // nosnippet). The max-* directives live in a SEPARATE meta key,
            // rank_math_advanced_robots, stored as an associative array
            // (['max-snippet' => length|false, ...]).
            $robots_raw = $meta['rank_math_robots'] ?? '';
            $robots = $this->normalize_robots($robots_raw);
            $robots_flags = $this->extract_robots_flags($robots_raw);
            $advanced_robots = $this->parse_advanced_robots_meta($meta['rank_math_advanced_robots'] ?? '');

            // Focus keyword may be comma-separated; first = primary
            $focus_kw_raw = $meta['rank_math_focus_keyword'] ?? '';
            $focus_keywords = array_map('trim', explode(',', $focus_kw_raw));
            $primary_keyword = $focus_keywords[0] ?? '';
            $additional_keywords = array_slice($focus_keywords, 1);

            $records[] = [
                'object_id'     => $post_id,
                'object_type'   => 'post',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'seo_title'           => $this->convert_post_value($meta['rank_math_title'] ?? '', $post_id),
                    'meta_description'    => $this->convert_post_value($meta['rank_math_description'] ?? '', $post_id),
                    'focus_keyword'       => $primary_keyword,
                    // Full keyword list; the migrator dedupes, drops empties and
                    // caps at the ThinkRank maximum via Focus_Keywords.
                    'focus_keywords'      => $focus_keywords,
                    'canonical_url'       => $meta['rank_math_canonical_url'] ?? '',
                    'noindex'             => $robots['noindex'],
                    'nofollow'            => $robots['nofollow'],
                    'noarchive'           => isset($robots_flags['noarchive']) ? 1 : 0,
                    'noimageindex'        => isset($robots_flags['noimageindex']) ? 1 : 0,
                    'nosnippet'           => isset($robots_flags['nosnippet']) ? 1 : 0,
                    'max_snippet'         => $this->advanced_robot_int($advanced_robots, 'max-snippet'),
                    'max_video_preview'   => $this->advanced_robot_int($advanced_robots, 'max-video-preview'),
                    'max_image_preview'   => $this->advanced_robot_string($advanced_robots, 'max-image-preview'),
                    'og_title'            => $this->convert_post_value($meta['rank_math_facebook_title'] ?? '', $post_id),
                    'og_description'      => $this->convert_post_value($meta['rank_math_facebook_description'] ?? '', $post_id),
                    'og_image'            => $meta['rank_math_facebook_image'] ?? '',
                    'twitter_title'       => $this->convert_post_value($meta['rank_math_twitter_title'] ?? '', $post_id),
                    'twitter_description' => $this->convert_post_value($meta['rank_math_twitter_description'] ?? '', $post_id),
                    'twitter_image'       => $meta['rank_math_twitter_image'] ?? '',
                    // A product's primary category is kept per taxonomy:
                    // rank_math_primary_product_cat, not _category (#1477).
                    'primary_category'    => (int) ($meta['rank_math_primary_category'] ?? 0) ?: (int) ($meta['rank_math_primary_product_cat'] ?? 0),
                    'schema_type'         => $this->resolve_schema_type($meta),
                    // WooCommerce product identifier. Rank Math keeps it in its
                    // own per-post meta; ThinkRank Pro reads the canonical field
                    // this maps to, so a migrating store keeps the identifier
                    // Google asks for instead of collecting a "missing
                    // identifier" warning on every product (#715).
                    'product_identifier'  => (string) ($meta[self::GTIN_META_KEY] ?? $meta['rank_math_gtin_code'] ?? ''),
                    // Rank Math pillar content maps directly to ThinkRank pillar content.
                    'pillar_content'      => $this->normalize_pillar_content($meta['rank_math_pillar_content'] ?? ''),
                ],
                'extended' => [
                    'focus_keywords_additional' => $additional_keywords,
                    'pillar_content'            => (bool) ($meta['rank_math_pillar_content'] ?? false),
                    'breadcrumb_title'          => $meta['rank_math_breadcrumb_title'] ?? '',
                    'schema_details'            => $this->extract_schema_details($meta),
                    'review_schema'             => $this->extract_review_schema($meta),
                    'video_schema'              => $this->extract_video_schema($meta, $post_id),
                    // Product and Event field values in ThinkRank's schema-form
                    // vocabulary (#1286). They used to stop at schema_details,
                    // which nothing reads.
                    'schema_form'               => self::schema_form_from_blocks(
                        $this->resolve_schema_type($meta),
                        $this->extract_schema_details($meta),
                        function (string $value) use ($post_id): string {
                            return $this->convert_template_variables($value, $post_id);
                        }
                    ),
                    // Rank Math schema types on this post with no ThinkRank
                    // equivalent, so the import can say what it left behind.
                    'unsupported_schema_types'  => $this->unsupported_schema_types($meta),
                    // Supported blocks beyond the one the post's schema type
                    // came from. ThinkRank keeps one schema per post, so these
                    // are left behind too and the import has to say so.
                    'secondary_schema_types'    => $this->secondary_schema_types($meta),
                    'facebook_image_id'         => $meta['rank_math_facebook_image_id'] ?? '',
                    'twitter_image_id'          => $meta['rank_math_twitter_image_id'] ?? '',
                    'twitter_card_type'         => $meta['rank_math_twitter_card_type'] ?? '',
                    'twitter_use_facebook'      => $meta['rank_math_twitter_use_facebook'] ?? '',
                    'seo_score'                 => $meta['rank_math_seo_score'] ?? '',
                    'advanced_robots'           => $advanced_robots,
                    // Rank Math's per-post "Exclude from sitemap" toggle. ThinkRank
                    // has no per-post meta for this — the migrator folds these IDs
                    // into the sitemap's exclude_posts list.
                    'exclude_sitemap'           => !empty($meta['rank_math_exclude_sitemap']),
                ],
            ];
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    protected function export_termmeta_page(int $page): array {
        $term_ids = $this->get_term_ids_with_meta($page);

        if (empty($term_ids)) {
            return [];
        }

        $records = [];
        foreach ($term_ids as $term_id) {
            $term_id = (int) $term_id;
            $meta = $this->get_all_plugin_term_meta($term_id);

            if (empty($meta)) {
                continue;
            }

            $robots_raw = $meta['rank_math_robots'] ?? '';
            $robots = $this->normalize_robots($robots_raw);

            $focus_kw_raw = $meta['rank_math_focus_keyword'] ?? '';
            $focus_keywords = array_map('trim', explode(',', $focus_kw_raw));
            $primary_keyword = $focus_keywords[0] ?? '';

            $records[] = [
                'object_id'     => $term_id,
                'object_type'   => 'term',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'seo_title'        => $this->convert_term_value($meta['rank_math_title'] ?? '', $term_id),
                    'meta_description' => $this->convert_term_value($meta['rank_math_description'] ?? '', $term_id),
                    'focus_keyword'    => $primary_keyword,
                    'canonical_url'    => $meta['rank_math_canonical_url'] ?? '',
                    'noindex'          => $robots['noindex'],
                    'nofollow'         => $robots['nofollow'],
                    'og_title'         => $this->convert_term_value($meta['rank_math_facebook_title'] ?? '', $term_id),
                    'og_description'   => $this->convert_term_value($meta['rank_math_facebook_description'] ?? '', $term_id),
                ],
                'extended' => [
                    'og_image'    => $meta['rank_math_facebook_image'] ?? '',
                    'twitter_title' => $meta['rank_math_twitter_title'] ?? '',
                    'twitter_description' => $meta['rank_math_twitter_description'] ?? '',
                ],
            ];
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    protected function export_usermeta_page(int $page): array {
        $user_ids = $this->get_user_ids_with_meta($page);

        if (empty($user_ids)) {
            return [];
        }

        $records = [];
        foreach ($user_ids as $user_id) {
            $user_id = (int) $user_id;
            $meta = $this->get_all_plugin_user_meta($user_id);

            if (empty($meta)) {
                continue;
            }

            // Author-archive SEO title/description override (Rank Math stores these
            // on the user profile). Values are literal text — resolve any stray
            // template tokens with the site-level resolver (no post context).
            $seo_title = $this->convert_keeping_dates($meta['rank_math_title'] ?? '', self::POST_TOKENS);
            $meta_description = $this->convert_keeping_dates($meta['rank_math_description'] ?? '', self::POST_TOKENS);

            // Rank Math also stores per-user social-overlay, permalink, twitter
            // card and SEO-score meta; ThinkRank has no equivalent for those, so a
            // record is only emitted when there is a migratable title/description.
            if ($seo_title === '' && $meta_description === '') {
                continue;
            }

            $records[] = [
                'object_id'     => $user_id,
                'object_type'   => 'user',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'seo_title'        => $seo_title,
                    'meta_description' => $meta_description,
                ],
            ];
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    protected function export_settings(): array {
        // get_option()'s [] default only covers a missing row; a row holding a
        // scalar/false would flow into the array-typed helpers below and throw a
        // TypeError. Normalize each to an array.
        $general = get_option('rank-math-options-general', []);
        $general = is_array($general) ? $general : [];
        $titles = get_option('rank-math-options-titles', []);
        $titles = is_array($titles) ? $titles : [];
        $sitemap = get_option('rank-math-options-sitemap', []);
        $sitemap = is_array($sitemap) ? $sitemap : [];
        // Post schema ThinkRank leaves behind, counted site-wide (#1286).
        $schemas_left_behind = $this->count_post_schemas_left_behind();

        return [
            [
                'type'          => 'settings',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'separator'            => $titles['title_separator'] ?? '-',
                    'homepage_title'       => $this->convert_keeping_dates($titles['homepage_title'] ?? '', self::POST_TOKENS),
                    'homepage_description' => $this->convert_keeping_dates($titles['homepage_description'] ?? '', self::POST_TOKENS),
                    'organization_name'    => $titles['knowledgegraph_name'] ?? '',
                    'organization_logo'    => $titles['knowledgegraph_logo'] ?? '',
                    // Rank Math's "Alternate Name" (schema.org alternateName) maps
                    // onto ThinkRank's site-identity alternate_name field.
                    'alternate_name'       => (string) ($titles['website_name'] ?? ''),
                    'social_profiles'      => [
                        'facebook'  => $titles['social_url_facebook'] ?? '',
                        'twitter'   => $titles['social_url_twitter'] ?? '',
                        'instagram' => $titles['social_url_instagram'] ?? '',
                        'linkedin'  => $titles['social_url_linkedin'] ?? '',
                        'youtube'   => $titles['social_url_youtube'] ?? '',
                        'pinterest' => $titles['social_url_pinterest'] ?? '',
                    ],
                    // Whether the archive is *noindexed*. Rank Math expresses this
                    // via its per-archive robots arrays (custom robots + 'noindex'),
                    // NOT via disable_*_archives (which removes the archive entirely).
                    'noindex_archives' => [
                        'date'   => in_array('noindex', (array) ($titles['date_archive_robots'] ?? []), true),
                        'author' => ($titles['author_custom_robots'] ?? 'off') === 'on'
                            && in_array('noindex', (array) ($titles['author_robots'] ?? []), true),
                    ],
                    'twitter_card_type' => in_array($titles['twitter_card_type'] ?? '', ['summary', 'summary_large_image', 'app', 'player'], true)
                        ? $titles['twitter_card_type']
                        : '',
                    // Site-wide social defaults with direct ThinkRank homes
                    // (Social Meta settings: facebook_app_id / default_image).
                    'social_defaults' => [
                        'facebook_app_id'  => (string) ($titles['facebook_app_id'] ?? ''),
                        'og_default_image' => (string) ($titles['open_graph_image'] ?? ''),
                    ],
                    // Rank Math's Knowledge Graph entity: 'company' or 'person',
                    // plus the entity name. Maps onto ThinkRank's schema settings
                    // (organization_name / person_name; organization_type's
                    // default 'Organization' already matches 'company').
                    'knowledge_graph' => [
                        'type' => $this->normalize_knowledgegraph_type($titles['knowledgegraph_type'] ?? ''),
                        'name' => (string) ($titles['knowledgegraph_name'] ?? ''),
                    ],
                    // IndexNow API key from Rank Math's Instant Indexing module.
                    // Unlike OAuth material this is NOT an account secret — it is a
                    // public verification token served at /{key}.txt — so carrying
                    // it over avoids re-verifying the site with IndexNow.
                    'instant_indexing' => [
                        'api_key' => $this->extract_rm_indexnow_key(),
                    ],
                ],
                'extended' => [
                    'breadcrumb_settings' => [
                        // Rank Math stores this as the string 'on'/'off'; !empty('off')
                        // is true, so it must be compared explicitly.
                        'enabled'    => ($general['breadcrumbs'] ?? 'off') === 'on',
                        'home_label' => $general['breadcrumbs_home_label'] ?? 'Home',
                        'separator'  => $general['breadcrumbs_separator'] ?? '»',
                        'prefix'     => (string) ($general['breadcrumbs_prefix'] ?? ''),
                    ],
                    // Webmaster-tools verification codes. Pinterest is applied
                    // (the one ThinkRank renders); the rest is preserved and
                    // gates /import/cleanup.
                    'webmaster_tools' => array_filter([
                        'google'    => (string) ($general['google_verify'] ?? ''),
                        'bing'      => (string) ($general['bing_verify'] ?? ''),
                        'yandex'    => (string) ($general['yandex_verify'] ?? ''),
                        'baidu'     => (string) ($general['baidu_verify'] ?? ''),
                        'pinterest' => (string) ($general['pinterest_verify'] ?? ''),
                    ]),
                    'local_seo' => [
                        'business_type'  => $titles['local_business_type'] ?? '',
                        'business_name'  => $titles['local_name'] ?? '',
                        'phone'          => $this->extract_rm_local_phone($titles),
                        'address'        => $this->extract_rm_local_address($titles),
                        'geo'            => $this->extract_rm_local_geo($titles),
                        'price_range'    => (string) ($titles['price_range'] ?? ''),
                        'opening_hours'  => $this->extract_rm_opening_hours($titles),
                    ],
                    'post_type_settings' => $this->extract_rm_post_type_settings($titles),
                    // Per-taxonomy and post type archive templates, in the
                    // Global SEO dialect plus the term and archive tokens
                    // (#1425).
                    'taxonomy_settings'          => $this->extract_rm_taxonomy_settings($titles),
                    'post_type_archive_settings' => $this->extract_rm_post_type_archive_settings($titles),
                    // Per-context title formats in ThinkRank's SITE IDENTITY token
                    // vocabulary (%site_title%/%post_title%/…), which is a different
                    // dialect from the Global SEO one used by post_type_settings.
                    'title_formats'      => $this->extract_rm_title_formats($titles),
                    // URL bases Rank Math removed: Links → Strip Category Base,
                    // WooCommerce → Remove base / category base / parent slugs.
                    // Without them every base-free URL 404s after a switch (#1476).
                    // WooCommerce settings with a ThinkRank home (#1478): the
                    // brand taxonomy (or Pro's store-wide brand when Rank Math
                    // is set to "custom"), the shop-archive schema switch and
                    // the generator tag.
                    'woocommerce_settings' => $this->extract_rm_woocommerce_settings($general),
                    // Rank Math Pro's WooCommerce switches, for ThinkRank Pro
                    // (thinkrank-pro#481).
                    'pro_woocommerce'    => $this->extract_rm_pro_woocommerce($general),
                    'permalinks'         => $this->extract_rm_permalinks($general),
                    // Author archive behaviour (Author Archives feature).
                    'author_archives'    => $this->extract_rm_author_archives($titles),
                    // Instant Indexing auto-submit post types (the API key travels
                    // in `data.instant_indexing`).
                    'instant_indexing_post_types' => $this->extract_rm_indexnow_post_types(),
                    // Past IndexNow submissions, so the Instant Indexing history
                    // is not blank after switching.
                    'instant_indexing_log'        => $this->extract_rm_indexnow_log(),
                    // Whether the Instant Indexing plugin submits to Google's
                    // Indexing API, which ThinkRank does not have. Presence
                    // only: the service-account key never leaves Rank Math
                    // (#1561, #1562).
                    'google_indexing_api'         => $this->extract_rm_google_indexing_api(),
                    // News/Video sitemap post types (ThinkRank Pro Publisher Sitemaps).
                    'publisher_sitemaps'          => $this->extract_rm_publisher_sitemaps($sitemap),
                    // Role Manager: which roles hold which `rank_math_*`
                    // capabilities. These live on the roles themselves
                    // (wp_user_roles), not in any rank-math-options-* blob, so
                    // raw_options does not cover them.
                    'role_capabilities'  => $this->extract_role_capabilities('rank_math_'),
                    // Rank Math Pro's Search Console email report schedule.
                    'email_reports'      => [
                        'enabled'        => !empty($general['console_email_reports']),
                        'frequency_days' => $this->map_rm_email_frequency((string) ($general['console_email_frequency'] ?? '')),
                    ],
                    'image_seo' => [
                        'add_missing_alt'   => ($general['add_img_alt'] ?? 'off') === 'on',
                        'alt_format'        => $this->convert_image_tokens($general['img_alt_format'] ?? ''),
                        'add_missing_title' => ($general['add_img_title'] ?? 'off') === 'on',
                        'title_format'      => $this->convert_image_tokens($general['img_title_format'] ?? ''),
                    ],
                    'analytics_connected' => !empty($general['console_email']),
                    // Rank Math's authors and HTML sitemaps have no ThinkRank
                    // equivalent and are not captured.
                    'sitemap_settings' => [
                        'include_posts'           => ($sitemap['pt_post_sitemap'] ?? 'off') === 'on',
                        'include_pages'           => ($sitemap['pt_page_sitemap'] ?? 'off') === 'on',
                        'include_categories'      => ($sitemap['tax_category_sitemap'] ?? 'off') === 'on',
                        'include_tags'            => ($sitemap['tax_post_tag_sitemap'] ?? 'off') === 'on',
                        'include_images'          => ($sitemap['include_images'] ?? 'off') === 'on',
                        'include_featured_images' => ($sitemap['include_featured_image'] ?? 'off') === 'on',
                        'links_per_sitemap'       => (int) ($sitemap['items_per_page'] ?? 1000),
                        // Rank Math defaults ping to 'on'; carry the user's choice so a
                        // disabled ping is not silently reset to ThinkRank's default (on).
                        'ping_search_engines'     => ($sitemap['ping_search_engines'] ?? 'on') === 'on',
                        // Rank Math's sitemap is ALWAYS an index (serves
                        // sitemap_index.xml; /sitemap.xml 301s to it) — there is no
                        // toggle to disable it. So migrating from Rank Math enables
                        // ThinkRank's sitemap index to match that structure.
                        'use_sitemap_index'       => true,
                        // Rank Math already stores both as comma-separated ID
                        // strings — ThinkRank's exclude format.
                        'exclude_posts'           => (string) ($sitemap['exclude_posts'] ?? ''),
                        'exclude_terms'           => (string) ($sitemap['exclude_terms'] ?? ''),
                        // Every other post type and taxonomy switch, which
                        // ThinkRank's include_/exclude_<slug> flags model (#1794).
                        'type_inclusions'         => $this->extract_rm_type_inclusions($sitemap),
                        'has_data'                => !empty($sitemap),
                    ],
                    // FULL raw Rank Math option sets, redacted. The curated
                    // data/extended keys above only cover what ThinkRank can
                    // consume today; capturing everything means that when a
                    // matching feature ships (sitemaps detail, role manager,
                    // robots.txt, …) the data can be backfilled from the
                    // snapshot even after /import/cleanup deleted the source.
                    // The migrator ignores unknown extended keys, so this is
                    // inert until a mapping consumes it.
                    'raw_options' => $this->capture_raw_options(),
                    // Schema ThinkRank cannot take over, counted so the import
                    // reports it and cleanup warns before deleting the only
                    // copy (#1286).
                    'unsupported_post_schemas' => $schemas_left_behind['unsupported'],
                    'secondary_post_schemas'   => $schemas_left_behind['secondary'],
                    'schema_templates'         => $this->extract_schema_templates(),
                    'post_type_default_schema' => $this->extract_post_type_default_schema($titles),
                    // The Article sub-type each of those uses, so a default
                    // the migrator applies keeps it (BlogPosting, NewsArticle).
                    'post_type_default_article_type' => $this->extract_post_type_default_article_type($titles),
                ],
            ],
        ];
    }

    /**
     * Capture the full raw `rank-math-options-*` blobs into the snapshot,
     * passed through the sensitive-key redactor.
     *
     * @return array Map of option name => redacted option array
     */
    private function capture_raw_options(): array {
        $option_names = [
            'rank-math-options-general',
            'rank-math-options-titles',
            'rank-math-options-sitemap',
            'rank-math-options-instant-indexing',
        ];

        $raw = [];
        foreach ($option_names as $name) {
            $value = get_option($name, null);
            if (is_array($value) && !empty($value)) {
                $raw[$name] = self::redact_sensitive_keys($value);
            }
        }

        return $raw;
    }

    /**
     * Recursively strip keys matching SENSITIVE_KEY_PATTERN from an option
     * array so tokens/credentials (console_authorization_code, console_email*,
     * analytics/API tokens, …) are never persisted into the snapshot.
     *
     * Public and static so Snapshot_Scrubber can run the same rule over a
     * snapshot stored before a key joined the pattern (#1561): one redactor,
     * so what a fresh export drops and what the scrub drops cannot drift.
     *
     * @param array $options Raw option array
     * @return array Redacted copy
     */
    public static function redact_sensitive_keys(array $options): array {
        $clean = [];
        foreach ($options as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                continue;
            }
            $clean[$key] = is_array($value) ? self::redact_sensitive_keys($value) : $value;
        }

        return $clean;
    }

    /**
     * Normalize Rank Math's knowledgegraph_type to ThinkRank's entity vocabulary.
     *
     * Rank Math stores 'company' or 'person'; treat 'organization' as a company
     * alias defensively. Unknown/absent values return '' so the migrator skips.
     *
     * @param mixed $value Raw knowledgegraph_type value
     * @return string 'organization', 'person' or ''
     */
    private function normalize_knowledgegraph_type($value): string {
        $type = strtolower(trim((string) $value));
        if ($type === 'person') {
            return 'person';
        }
        if ($type === 'company' || $type === 'organization') {
            return 'organization';
        }

        return '';
    }

    /**
     * Read the IndexNow API key from Rank Math's Instant Indexing storage.
     *
     * The module (and the standalone Rank Math "Instant Indexing" plugin) has
     * stored the key under different option names/keys across versions, so
     * inspect the known candidates defensively and take the first non-empty.
     *
     * @return string API key, or '' when none configured
     */
    private function extract_rm_indexnow_key(): string {
        $option_names = ['rank-math-options-instant-indexing', 'rank_math_instant_indexing'];
        $key_candidates = ['indexnow_api_key', 'api_key', 'indexnow_key'];

        foreach ($option_names as $option_name) {
            $settings = get_option($option_name, []);
            if (!is_array($settings)) {
                continue;
            }
            foreach ($key_candidates as $key) {
                if (!empty($settings[$key]) && is_string($settings[$key])) {
                    return trim($settings[$key]);
                }
            }
        }

        return '';
    }

    /**
     * {@inheritDoc}
     */
    protected function export_redirections_page(int $page): array {
        // Rank Math stores redirections in its own table
        global $wpdb;

        $table_name = $wpdb->prefix . 'rank_math_redirections';
        $table_exists = $wpdb->get_var(
            $wpdb->prepare("SHOW TABLES LIKE %s", $table_name)
        );

        if (!$table_exists) {
            return [];
        }

        $offset = ($page - 1) * $this->chunk_size;

        $rows = $wpdb->get_results(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
            $wpdb->prepare(
                "SELECT * FROM {$table_name} ORDER BY id ASC LIMIT %d OFFSET %d",
                $this->chunk_size,
                $offset
            ),
            ARRAY_A
        );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // One rule can fan out into several records, so pagination must key off
        // the number of ROWS fetched, not the number of records emitted.
        $this->last_page_row_count = is_array($rows) ? count($rows) : 0;

        if (empty($rows)) {
            return [];
        }

        $records = [];
        foreach ($rows as $row) {
            // Rank Math stores `sources` as a serialized list of
            // ['pattern' => …, 'comparison' => exact|contains|start|end|regex]
            // rows — ONE rule can match many source URLs. ThinkRank's redirect
            // table is one row per source, so fan each source out into its own
            // record rather than keeping only the first (which silently dropped
            // every additional source).
            $sources = Safe_Unserializer::unserialize($row['sources'] ?? '');
            if (!is_array($sources) || empty($sources)) {
                continue;
            }

            foreach ($sources as $source) {
                if (!is_array($source)) {
                    continue;
                }

                $pattern = trim((string) ($source['pattern'] ?? ''));
                if ($pattern === '') {
                    continue;
                }

                $comparison = strtolower((string) ($source['comparison'] ?? 'exact'));

                $records[] = [
                    'object_type'   => 'redirection',
                    'source_plugin' => $this->plugin_slug,
                    'data'          => [],
                    'extended'      => [
                        'source_url'    => $pattern,
                        'target_url'    => $row['url_to'] ?? '',
                        'http_code'     => (int) ($row['header_code'] ?? 301),
                        'match_type'    => $this->map_rm_match_type($comparison),
                        // Retained for readers that predate `match_type`.
                        'is_regex'      => $comparison === 'regex',
                        'enabled'       => ($row['status'] ?? 'active') === 'active',
                        'hits'          => (int) ($row['hits'] ?? 0),
                        'created_at'    => $this->normalize_rm_datetime($row['created'] ?? ''),
                        'last_accessed' => $this->normalize_rm_datetime($row['last_accessed'] ?? ''),
                    ],
                ];
            }
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     *
     * `content_blocks` records carry post ids only. The blocks themselves stay
     * in `post_content` and are rewritten in place at migrate time — copying
     * the content into the snapshot would mean holding a second copy of every
     * FAQ page in `wp_options`, which is where snapshots live.
     */
    protected function export_custom_type_page(string $type, int $page): array {
        if (Block_Converter::TYPE !== $type) {
            return parent::export_custom_type_page($type, $page);
        }

        $post_ids = Block_Converter::get_post_ids($page, $this->chunk_size);

        // export_chunk() decides whether another page follows from the number
        // of rows the query returned, so report it even when nothing is emitted.
        $this->last_page_row_count = count($post_ids);

        $records = [];
        foreach ($post_ids as $post_id) {
            $records[] = [
                'object_id'     => $post_id,
                'object_type'   => 'post',
                'source_plugin' => $this->plugin_slug,
                'data'          => ['post_id' => $post_id],
            ];
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     *
     * Rank Math's 404 monitor keeps one row per URI in `rank_math_404_logs`,
     * which lines up with ThinkRank Pro's `thinkrank_404_logs`.
     */
    protected function export_404_logs_page(int $page): array {
        global $wpdb;

        $table_name = $wpdb->prefix . 'rank_math_404_logs';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name));
        if (!$table_exists) {
            return [];
        }

        $offset = ($page - 1) * $this->chunk_size;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
            $wpdb->prepare(
                "SELECT * FROM {$table_name} ORDER BY id ASC LIMIT %d OFFSET %d",
                $this->chunk_size,
                $offset
            ),
            ARRAY_A
        );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $this->last_page_row_count = is_array($rows) ? count($rows) : 0;

        if (empty($rows)) {
            return [];
        }

        $records = [];
        foreach ($rows as $row) {
            $uri = trim((string) ($row['uri'] ?? ''));
            if ($uri === '') {
                continue;
            }

            $records[] = [
                'object_type'   => '404_log',
                'source_plugin' => $this->plugin_slug,
                'data'          => [],
                'extended'      => [
                    'uri'            => $uri,
                    'times_accessed' => max(1, (int) ($row['times_accessed'] ?? 1)),
                    'referer'        => (string) ($row['referer'] ?? ''),
                    'user_agent'     => (string) ($row['user_agent'] ?? ''),
                    'last_accessed'  => $this->normalize_rm_datetime($row['accessed'] ?? ''),
                ],
            ];
        }

        return $records;
    }

    /**
     * Map a Rank Math redirection `comparison` onto ThinkRank Pro's match_type.
     *
     * Rank Math's vocabulary is exact|contains|start|end|regex; ThinkRank Pro
     * uses the same five, so this mostly normalizes and guards unknown values
     * (Rank Math also had a legacy 'exact' alias set).
     *
     * @param string $comparison Rank Math comparison slug
     * @return string ThinkRank match type
     */
    private function map_rm_match_type(string $comparison): string {
        $supported = ['exact', 'contains', 'start', 'end', 'regex'];

        return in_array($comparison, $supported, true) ? $comparison : 'exact';
    }

    /**
     * Normalize a Rank Math datetime column into a MySQL datetime string.
     *
     * Rank Math's tables default these columns to the zero date
     * ('0000-00-00 00:00:00'), which MySQL rejects on insert under strict mode.
     *
     * @param mixed $value Raw column value
     * @return string Valid `Y-m-d H:i:s` string, or '' when unusable
     */
    private function normalize_rm_datetime($value): string {
        $value = trim((string) $value);
        if ($value === '' || strpos($value, '0000-00-00') === 0) {
            return '';
        }

        $timestamp = strtotime($value);

        return $timestamp ? gmdate('Y-m-d H:i:s', $timestamp) : '';
    }

    /**
     * {@inheritDoc}
     */
    /**
     * Map a Rank Math rich-snippet slug to ThinkRank's schema-type vocabulary.
     * Unknown slugs and the 'off'/'none' sentinels return '' (no schema), which
     * the migrator skips like any empty value.
     *
     * @param mixed $rm_value Raw rank_math_rich_snippet value
     * @return string ThinkRank schema type, or '' when unmapped/disabled
     */
    private function map_schema_type($rm_value): string {
        $key = strtolower(trim((string) $rm_value));
        if ($key === '' || $key === 'off' || $key === 'none') {
            return '';
        }

        return self::SCHEMA_TYPE_MAP[$key] ?? '';
    }

    /**
     * Resolve a post's ThinkRank schema type from Rank Math meta.
     *
     * Prefers the legacy `rank_math_rich_snippet` slug when present, then falls
     * back to Rank Math's modern per-post schema storage (`rank_math_schema_*`),
     * which is what current Rank Math versions actually write. Returns '' when no
     * supported schema is found (the migrator skips empty schema types).
     *
     * @param array $meta All Rank Math meta for a post
     * @return string ThinkRank schema type, or ''
     */
    private function resolve_schema_type(array $meta): string {
        $legacy = $this->map_schema_type($meta['rank_math_rich_snippet'] ?? '');
        if ($legacy !== '') {
            return $legacy;
        }

        return $this->detect_modern_schema_type($meta);
    }

    /**
     * Derive a ThinkRank schema type from Rank Math's modern `rank_math_schema_*`
     * meta blocks.
     *
     * A post may carry several schema blocks (e.g. BlogPosting + VideoObject);
     * the one flagged `metadata.isPrimary` is preferred. To avoid discarding a
     * usable type when the primary block is one ThinkRank does not model (e.g. a
     * primary VideoObject alongside a secondary Article), the first block — in
     * primary-then-rest order — that maps to a supported type wins.
     *
     * @param array $meta All Rank Math meta for a post
     * @return string ThinkRank schema type, or ''
     */
    private function detect_modern_schema_type(array $meta): string {
        foreach ($this->ordered_schema_types($meta) as $type_name) {
            $mapped = $this->map_modern_schema_type($type_name);
            if ($mapped !== '') {
                return $mapped;
            }
        }

        return '';
    }

    /**
     * The @type of each modern `rank_math_schema_*` block on a post, the
     * primary block first and the rest in storage order.
     *
     * This is the order detect_modern_schema_type() picks the post's schema
     * type in, so secondary_schema_types() can tell exactly which block won.
     *
     * @param array $meta All Rank Math meta for a post
     * @return string[] Rank Math type names, one per block
     */
    private function ordered_schema_types(array $meta): array {
        $primary = [];
        $others = [];

        foreach ($meta as $key => $value) {
            if (strpos((string) $key, 'rank_math_schema_') !== 0) {
                continue;
            }

            $schema = Safe_Unserializer::unserialize($value);
            if (!is_array($schema)) {
                continue;
            }

            // The @type is stored at the block root for most types; older Article
            // blocks omit it and carry the type only in the meta key suffix.
            $type_name = (string) ($schema['@type'] ?? substr((string) $key, strlen('rank_math_schema_')));

            // metadata.isPrimary is '1'/true for the primary block, '0'/false (or
            // absent) otherwise. empty() treats '0', '', false and 0 as not-primary.
            if (!empty($schema['metadata']['isPrimary'])) {
                $primary[] = $type_name;
            } else {
                $others[] = $type_name;
            }
        }

        return array_merge($primary, $others);
    }

    /**
     * Map a Rank Math modern schema @type (PascalCase) to ThinkRank's vocabulary.
     *
     * @param string $type_name Rank Math schema @type
     * @return string ThinkRank schema type, or '' when unmapped/unsupported
     */
    private function map_modern_schema_type(string $type_name): string {
        $key = strtolower(trim($type_name));
        if ($key === '') {
            return '';
        }

        return self::MODERN_SCHEMA_TYPE_MAP[$key] ?? '';
    }

    /**
     * Rank Math per-post tokens ThinkRank resolves per request (#886): kept
     * as tags rather than frozen into text. Same vocabulary as
     * convert_template_tokens().
     */
    private const POST_TOKENS = [
        '%title%'         => '%title%',
        '%sitename%'      => '%sitename%',
        '%sep%'           => '%sep%',
        '%excerpt%'       => '%excerpt%',
        '%date%'          => '%date%',
        '%modified%'      => '%modified%',
        '%name%'          => '%author%',
        '%category%'      => '%category%',
        '%wc_price%'      => '%price%',
        '%wc_sku%'        => '%sku%',
        '%wc_shortdesc%'  => '%short_description%',
        '%wc_brand%'      => '%brand%',
        // Kept live rather than frozen to the year of the migration (#1472).
        '%currentyear%'   => '%currentyear%',
        '%currentmonth%'  => '%currentmonth%',
        '%currentday%'    => '%currentday%',
        '%currentdate%'   => '%currentdate%',
    ];

    /**
     * Rank Math per-term tokens ThinkRank resolves on a term archive.
     */
    private const TERM_TOKENS = [
        '%term%'             => '%term%',
        '%term_description%' => '%excerpt%',
        '%sitename%'         => '%sitename%',
        '%sep%'              => '%sep%',
        '%currentyear%'      => '%currentyear%',
        '%currentmonth%'     => '%currentmonth%',
        '%currentday%'       => '%currentday%',
        '%currentdate%'      => '%currentdate%',
    ];

    /**
     * A per-post Rank Math value: mapped tokens as ThinkRank tags, the rest literal.
     *
     * @param mixed $value   Raw Rank Math value
     * @param int   $post_id Post ID
     * @return string
     */
    private function convert_post_value($value, int $post_id): string {
        // Before the tags are picked out, so a %date(format)% is kept as the
        // live %date% tag rather than frozen into text (#1556).
        return $this->tokenize_object_template(
            self::convert_argument_tokens($this->stringify_template_value($value)),
            self::literal_token_patterns(self::POST_TOKENS),
            fn(string $rest): string => $this->convert_template_variables($rest, $post_id)
        );
    }

    /**
     * A per-term Rank Math value: mapped tokens as ThinkRank tags, the rest literal.
     *
     * @param mixed $value   Raw Rank Math value
     * @param int   $term_id Term ID
     * @return string
     */
    private function convert_term_value($value, int $term_id): string {
        return $this->tokenize_object_template(
            self::convert_argument_tokens($this->stringify_template_value($value)),
            self::literal_token_patterns(self::TERM_TOKENS),
            fn(string $rest): string => $this->convert_term_template_variables($rest, $term_id)
        );
    }

    /**
     * Resolve a Rank Math TERM title/description value, replacing the
     * term-context tokens (%term%, %term_description%) Rank Math uses for term
     * archives before delegating to the shared variable resolver. Without this
     * the term name is stripped and titles render as "Archives  - Site".
     *
     * @param mixed $value   Raw Rank Math term meta value
     * @param int   $term_id Term ID for context
     * @return string Resolved value
     */
    private function convert_term_template_variables($value, int $term_id): string {
        // Same foreign-data rule as convert_template_variables (see abstract).
        $value = $this->stringify_template_value($value);
        if ($value === '' || strpos($value, '%') === false) {
            return $value;
        }

        $term = get_term($term_id);
        if ($term instanceof \WP_Term) {
            $value = str_replace(
                ['%term%', '%term_description%'],
                [$term->name, wp_strip_all_tags((string) term_description($term_id))],
                $value
            );
        }

        // Collapse whitespace left where a token (e.g. %page%) resolved to ''.
        return trim((string) preg_replace('/\s{2,}/', ' ', $this->convert_template_variables($value)));
    }

    /**
     * Rank Math's `%customterm(tax)%` as ThinkRank's `%taxonomy(tax)%` (#1468).
     *
     * Rank Math prints the first assigned term, ThinkRank every one, joined
     * by a comma. `%customterm_desc(tax)%` is a term's description, which has
     * no ThinkRank token; convert_argument_tokens() removes it.
     *
     * @since 2.21.0
     *
     * @param string $value Rank Math value.
     * @return string
     */
    private static function convert_assigned_term_tokens(string $value): string {
        return (string) preg_replace('/%customterm\(([^\s%()]+)\)%/i', '%taxonomy($1)%', $value);
    }

    /**
     * Rank Math's variables that take an argument, in ThinkRank's terms (#1556).
     *
     * `%customterm(tax)%` becomes `%taxonomy(tax)%` (#1468), and
     * `%customfield(key)%` is ThinkRank's own token, so both stay.
     * `%date(format)%` and `%modified(format)%` become `%date%` and
     * `%modified%`: ThinkRank prints a date in the site's own format, so the
     * date is kept and Rank Math's format is not. Every other one, such as
     * `%customterm_desc(tax)%` or `%count(tax)%`, has no ThinkRank equivalent
     * and is removed. The `%name%` strips below never matched a token with an
     * argument, so these reached the page as written.
     *
     * @since 2.21.1
     *
     * @param string $value Rank Math value.
     * @return string
     */
    private static function convert_argument_tokens(string $value): string {
        if (false === strpos($value, '(')) {
            return $value;
        }

        $value = self::convert_assigned_term_tokens($value);

        return (string) preg_replace_callback(
            '/%([a-z0-9_]+)\([^%()]*\)%/i',
            static function (array $m): string {
                $name = strtolower($m[1]);

                if ('date' === $name || 'modified' === $name) {
                    return '%' . $name . '%';
                }

                return 'taxonomy' === $name || 'customfield' === $name ? $m[0] : '';
            },
            $value
        );
    }

    protected function convert_template_variables($value, ?int $post_id = null): string {
        // Foreign data first: booleans/arrays in the source plugin's options
        // must degrade to '' here, not fatal the migration (see abstract).
        $value = $this->stringify_template_value($value);

        if (empty($value) || strpos($value, '%') === false) {
            return $value;
        }

        $value = self::convert_argument_tokens($value);

        $replacements = [
            '%sitename%'    => get_bloginfo('name'),
            '%sitedesc%'    => get_bloginfo('description'),
            '%sep%'         => '-',
            '%page%'        => '',
            '%currentyear%' => gmdate('Y'),
            '%currentdate%' => gmdate('Y-m-d'),
            '%currentmonth%' => gmdate('F'),
            '%currentday%'  => gmdate('j'),
        ];

        if ($post_id) {
            $post = get_post($post_id);
            if ($post) {
                $replacements['%title%']    = $post->post_title;
                $replacements['%excerpt%']  = \ThinkRank\Core\Seo_Text::trim_words(
                    $post->post_excerpt ?: \ThinkRank\Core\Seo_Text::trim_words(wp_strip_all_tags($post->post_content), 55),
                    55
                );
                $replacements['%date%']     = get_the_date('', $post);
                $replacements['%modified%'] = get_the_modified_date('', $post);
                $replacements['%id%']       = (string) $post_id;
                $replacements['%name%']     = get_the_author_meta('display_name', (int) $post->post_author);

                $post_type_obj = get_post_type_object($post->post_type);
                $replacements['%pt_single%'] = $post_type_obj ? $post_type_obj->labels->singular_name : '';
                $replacements['%pt_plural%'] = $post_type_obj ? $post_type_obj->labels->name : '';

                $categories = get_the_category($post_id);
                $replacements['%category%'] = !empty($categories) ? $categories[0]->name : '';
                $replacements['%categories%'] = !empty($categories) ? implode(', ', wp_list_pluck($categories, 'name')) : '';

                $tags = get_the_tags($post_id);
                $replacements['%tag%']  = !empty($tags) ? $tags[0]->name : '';
                $replacements['%tags%'] = !empty($tags) ? implode(', ', wp_list_pluck($tags, 'name')) : '';
            }
        }

        $value = str_replace(array_keys($replacements), array_values($replacements), $value);

        // Strip remaining unknown %variable% patterns (single percent)
        // Be careful not to strip legitimate percent signs
        $value = preg_replace('/%[a-z0-9_]+%/i', '', $value);

        return trim($value);
    }

    /**
     * Convert a Rank Math title/description TEMPLATE into ThinkRank's Global SEO
     * token vocabulary, preserving structural tokens (do NOT resolve to literal
     * values — these templates apply to every post of the type).
     *
     * ThinkRank's Global SEO engine understands: %title%, %sitename%, %sep%,
     * %excerpt%, %date%, %modified%, %author%, %category% and the current-date
     * tokens (%currentyear%…). Rank Math tokens with a direct equivalent are
     * renamed; tokens ThinkRank cannot resolve (e.g. %page%, %pt_single%) are
     * stripped so they never render literally on the frontend.
     *
     * @param mixed $template Raw Rank Math template
     * @return string ThinkRank-compatible template
     */
    private function convert_template_tokens($template): string {
        // Foreign data first: booleans/arrays in the source plugin's options
        // must degrade to '' here, not fatal the migration (see abstract).
        $template = $this->stringify_template_value($template);

        if (empty($template) || strpos($template, '%') === false) {
            return $template;
        }

        $template = self::convert_argument_tokens($template);

        // Rank Math token => ThinkRank Global SEO token (structure preserved).
        $token_map = [
            '%name%' => '%author%', // Rank Math author display name token
            // WooCommerce product variables. Rank Math lets a product title or
            // description carry the price, SKU and stock status; every one of
            // them used to be stripped by the pass below, so "Buy %title% for
            // %wc_price%" imported as "Buy %title% for" (#715).
            '%wc_price%'      => '%price%',
            '%wc_sku%'        => '%sku%',
            '%wc_shortdesc%'  => '%short_description%',
            '%wc_brand%'      => '%brand%',
        ];
        $template = str_replace(array_keys($token_map), array_values($token_map), $template);

        // Tokens ThinkRank's Global SEO engine resolves natively — keep as-is.
        $supported = [
            '%title%', '%sitename%', '%sep%', '%excerpt%', '%date%', '%modified%', '%author%', '%category%',
            // Resolved by Pattern_Resolver on a product, empty elsewhere.
            '%price%', '%sale_price%', '%sku%', '%stock_status%', '%short_description%', '%brand%',
            // Resolved on every request (#1472).
            '%currentyear%', '%currentmonth%', '%currentday%', '%currentdate%',
        ];

        // Strip any token ThinkRank cannot resolve so it does not render literally.
        $template = preg_replace_callback(
            '/%[a-z0-9_]+%/i',
            static function (array $m) use ($supported): string {
                return in_array(strtolower($m[0]), $supported, true) ? $m[0] : '';
            },
            $template
        );

        // Collapse whitespace left by stripped tokens (e.g. "%title% %page% %sep%").
        $template = preg_replace('/\s{2,}/', ' ', (string) $template);

        return trim((string) $template);
    }

    /**
     * Convert a Rank Math image alt/title FORMAT into ThinkRank's Image SEO token
     * vocabulary, preserving structure.
     *
     * ThinkRank's Image SEO engine resolves: %title%, %sitename%, %site_title%,
     * %sep%, %separator%, %count%, %filename%, %image_title%, %image_caption%.
     * Rank Math's counter tokens %count(alt)% / %count(title)% become %count%;
     * tokens with no equivalent are stripped so they never render literally.
     *
     * @param string $format Raw Rank Math image format
     * @return string ThinkRank-compatible image format
     */
    private function convert_image_tokens($format): string {
        // Foreign data first: booleans/arrays in the source plugin's options
        // must degrade to '' here, not fatal the migration (see abstract).
        $format = $this->stringify_template_value($format);

        if ($format === '' || strpos($format, '%') === false) {
            return $format;
        }

        // Rank Math counter tokens carry a parenthesised argument, e.g. %count(alt)%.
        $format = preg_replace('/%count\([a-z]+\)%/i', '%count%', $format);
        $format = str_replace('%name%', '', (string) $format);
        // No other variable with an argument means anything to an image (#1556).
        $format = (string) preg_replace('/%[a-z0-9_]+\([^%()]*\)%/i', '', $format);

        $supported = ['%title%', '%sitename%', '%site_title%', '%sep%', '%separator%', '%count%', '%filename%', '%image_title%', '%image_caption%'];
        $format = preg_replace_callback(
            '/%[a-z0-9_]+%/i',
            static function (array $m) use ($supported): string {
                return in_array(strtolower($m[0]), $supported, true) ? $m[0] : '';
            },
            (string) $format
        );

        $format = preg_replace('/\s{2,}/', ' ', (string) $format);

        return trim((string) $format);
    }

    /**
     * Extract schema details from Rank Math meta
     *
     * @param array $meta All Rank Math meta for a post
     * @return array Schema details
     */
    private function extract_schema_details(array $meta): array {
        $details = [];

        foreach ($meta as $key => $value) {
            if (strpos($key, 'rank_math_schema_') === 0) {
                $schema_key = str_replace('rank_math_schema_', '', $key);
                // Schema blocks are always arrays; anything else is malformed
                // source data and must not travel further into the migrator.
                $details[$schema_key] = Safe_Unserializer::to_array($value);
            }
        }

        return $details;
    }

    /**
     * Extract Rank Math's review rich-snippet rating fields into ThinkRank's
     * Review schema-form vocabulary. Returned keys match the `review_*` fields
     * the schema builder reads; empty values are omitted so the migrator only
     * writes meaningful data. Returns [] when the post is not a review snippet.
     *
     * @param array $meta All Rank Math meta for a post
     * @return array Review form data (review_rating_value, review_best_rating, ...)
     */
    private function extract_review_schema(array $meta): array {
        if (($meta['rank_math_rich_snippet'] ?? '') !== 'review') {
            return [];
        }

        $map = [
            'rank_math_snippet_name'                => 'review_item_name',
            'rank_math_snippet_desc'                => 'review_body',
            'rank_math_snippet_review_rating_value' => 'review_rating_value',
            'rank_math_snippet_review_best_rating'  => 'review_best_rating',
            'rank_math_snippet_review_worst_rating' => 'review_worst_rating',
        ];

        $review = [];
        foreach ($map as $rm_key => $tr_key) {
            $value = $meta[$rm_key] ?? '';
            if ($value !== '' && $value !== null) {
                $review[$tr_key] = $value;
            }
        }

        return $review;
    }

    /**
     * Extract Rank Math's modern VideoObject schema block into ThinkRank's
     * `video_*` schema-form vocabulary. Picks the primary VideoObject block (or
     * the first one), resolves text tokens, and drops any value still carrying an
     * unresolved Rank Math token (e.g. `%post_thumbnail%`) so the schema builder
     * falls back to the post's own data. Returns [] when no VideoObject block
     * exists or nothing meaningful survives.
     *
     * @param array $meta    All Rank Math meta for a post
     * @param int   $post_id Post ID for token resolution
     * @return array Video form data (video_name, video_embed_url, ...)
     */
    private function extract_video_schema(array $meta, int $post_id): array {
        $block = null;
        foreach ($meta as $key => $value) {
            if (strpos($key, 'rank_math_schema_') !== 0) {
                continue;
            }
            $schema = Safe_Unserializer::unserialize($value);
            if (!is_array($schema)) {
                continue;
            }
            $type = strtolower((string) ($schema['@type'] ?? substr($key, strlen('rank_math_schema_'))));
            if ($type !== 'videoobject') {
                continue;
            }
            // Prefer the primary block; otherwise keep the first one seen.
            if (!empty($schema['metadata']['isPrimary'])) {
                $block = $schema;
                break;
            }
            $block = $block ?? $schema;
        }

        if (!is_array($block)) {
            return [];
        }

        // Block field => ThinkRank form field. Text fields are run through the
        // template-variable resolver; URL/date fields are taken verbatim.
        $text_fields = [
            'name'        => 'video_name',
            'description' => 'video_description',
        ];
        $raw_fields = [
            'contentUrl'   => 'video_content_url',
            'embedUrl'     => 'video_embed_url',
            'duration'     => 'video_duration',
            'uploadDate'   => 'video_upload_date',
            'thumbnailUrl' => 'video_thumbnail',
        ];

        $video = [];

        foreach ($text_fields as $block_key => $tr_key) {
            $value = $this->convert_template_variables((string) ($block[$block_key] ?? ''), $post_id);
            if ($value !== '' && strpos($value, '%') === false) {
                $video[$tr_key] = $value;
            }
        }

        foreach ($raw_fields as $block_key => $tr_key) {
            $value = (string) ($block[$block_key] ?? '');
            // Drop unresolved tokens (e.g. %post_thumbnail%, %date(...)%) so the
            // builder's own fallback (featured image, publish date) applies.
            if ($value !== '' && strpos($value, '%') === false) {
                $video[$tr_key] = $value;
            }
        }

        return $video;
    }

    /**
     * Extract the boolean robots flags that Rank Math stores inside the
     * `rank_math_robots` indexed array (alongside index/noindex/nofollow).
     *
     * @param mixed $robots_raw Raw (serialized) rank_math_robots value
     * @return array Map of present flag => true (noarchive/noimageindex/nosnippet)
     */
    private function extract_robots_flags($robots_raw): array {
        $robots = Safe_Unserializer::unserialize($robots_raw);
        if (!is_array($robots)) {
            return [];
        }

        $flags = [];
        foreach (['noarchive', 'noimageindex', 'nosnippet'] as $flag) {
            if (in_array($flag, $robots, true)) {
                $flags[$flag] = true;
            }
        }

        return $flags;
    }

    /**
     * Normalize Rank Math's pillar/cornerstone content flag to 0 or 1.
     *
     * Rank Math stores the enabled flag as the string 'on' (its checkbox value).
     * A plain (int) cast of 'on' yields 0, which silently drops the flag during
     * migration — so it must be matched against Rank Math's truthy representations.
     *
     * @param mixed $value Raw rank_math_pillar_content meta value
     * @return int 0 or 1
     */
    private function normalize_pillar_content($value): int {
        return in_array($value, ['on', '1', 1, true], true) ? 1 : 0;
    }

    /**
     * Decode the `rank_math_advanced_robots` post meta.
     *
     * Rank Math stores it as an associative array keyed by directive, where the
     * value is the configured length/value or `false` when the directive is
     * disabled, e.g. ['max-snippet' => '120', 'max-video-preview' => false,
     * 'max-image-preview' => 'large'].
     *
     * @param mixed $raw Raw (serialized) meta value
     * @return array Associative directive => value map (empty when unset)
     */
    private function parse_advanced_robots_meta($raw): array {
        $advanced = Safe_Unserializer::unserialize($raw);
        return is_array($advanced) ? $advanced : [];
    }

    /**
     * Read an integer advanced-robots directive (max-snippet, max-video-preview).
     *
     * Returns an empty-string sentinel when the directive is unset or disabled
     * so the migrator skips it rather than forcing a 0 value (which would read
     * as "no snippet").
     *
     * @param array  $advanced Decoded rank_math_advanced_robots map
     * @param string $key      Directive key
     * @return int|string Integer value, or '' when unset/disabled
     */
    private function advanced_robot_int(array $advanced, string $key) {
        if (!isset($advanced[$key]) || $advanced[$key] === false || $advanced[$key] === '') {
            return '';
        }
        return (int) $advanced[$key];
    }

    /**
     * Read a string advanced-robots directive (max-image-preview).
     *
     * @param array  $advanced Decoded rank_math_advanced_robots map
     * @param string $key      Directive key
     * @return string Directive value, or '' when unset/disabled
     */
    private function advanced_robot_string(array $advanced, string $key): string {
        if (!isset($advanced[$key]) || $advanced[$key] === false) {
            return '';
        }
        return (string) $advanced[$key];
    }

    /**
     * Extract the local business phone from Rank Math titles.
     *
     * Rank Math stores local phones under `phone_numbers` (an array of
     * ['type' => ..., 'number' => ...]); older/knowledge-graph setups use a
     * flat `phone`. Prefer the first structured number, fall back to `phone`.
     *
     * @param array $titles Rank Math titles option
     * @return string
     */
    private function extract_rm_local_phone(array $titles): string {
        $numbers = $titles['phone_numbers'] ?? [];
        if (is_array($numbers)) {
            foreach ($numbers as $entry) {
                if (is_array($entry) && !empty($entry['number'])) {
                    return (string) $entry['number'];
                }
            }
        }

        return (string) ($titles['phone'] ?? '');
    }

    /**
     * Convert Rank Math opening hours into ThinkRank's Business Info format.
     *
     * Rank Math stores `opening_hours` as a group of ['day' => 'Monday',
     * 'time' => '09:00-17:00'] rows (24h H:i). ThinkRank stores hours keyed by
     * lowercase day: ['monday' => ['open' => 'HH:MM', 'close' => 'HH:MM',
     * 'closed' => bool, 'slots' => [...]]]. Every parseable row for a day is
     * kept as one of its ranges, so Rank Math's mid-day-break second row
     * survives the import (#1119); `open`/`close` mirror the first range. Days
     * with no configured row are omitted.
     *
     * @param array $titles Rank Math titles option
     * @return array
     */
    private function extract_rm_opening_hours(array $titles): array {
        $hours = $titles['opening_hours'] ?? [];
        if (!is_array($hours) || empty($hours)) {
            return [];
        }

        $valid_days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $result = [];

        foreach ($hours as $entry) {
            if (!is_array($entry) || empty($entry['day']) || empty($entry['time'])) {
                continue;
            }

            $day = strtolower((string) $entry['day']);
            if (!in_array($day, $valid_days, true)) {
                continue;
            }

            // Parse "HH:MM-HH:MM" (allow single-digit hours and en dash).
            if (!preg_match('/^\s*(\d{1,2}:\d{2})\s*[-\x{2013}]\s*(\d{1,2}:\d{2})\s*$/u', (string) $entry['time'], $m)) {
                continue;
            }

            $result[$day]['slots'][] = [
                'open'  => $this->pad_time_hh_mm($m[1]),
                'close' => $this->pad_time_hh_mm($m[2]),
            ];
        }

        return array_map([\ThinkRank\SEO\Business_Hours::class, 'sanitize_day'], $result);
    }

    /**
     * Zero-pad the hour component of an "H:MM" time to "HH:MM".
     *
     * @param string $time Time string like "9:00" or "09:00"
     * @return string
     */
    private function pad_time_hh_mm(string $time): string {
        $parts = explode(':', $time);
        if (count($parts) !== 2) {
            return $time;
        }

        return str_pad($parts[0], 2, '0', STR_PAD_LEFT) . ':' . $parts[1];
    }

    /**
     * Extract the local business postal address from Rank Math titles.
     *
     * Rank Math's `local_address` is a schema.org PostalAddress array
     * (streetAddress/addressLocality/addressRegion/postalCode/addressCountry).
     * Returns a normalized array keyed for ThinkRank's Business Info fields, or
     * an empty array when nothing is set.
     *
     * @param array $titles Rank Math titles option
     * @return array
     */
    private function extract_rm_local_address(array $titles): array {
        $address = $titles['local_address'] ?? [];
        if (!is_array($address) || empty($address)) {
            return [];
        }

        $map = [
            'street'      => 'streetAddress',
            'city'        => 'addressLocality',
            'state'       => 'addressRegion',
            'postal_code' => 'postalCode',
            'country'     => 'addressCountry',
        ];

        $result = [];
        foreach ($map as $target => $rm_key) {
            if (!empty($address[$rm_key])) {
                $result[$target] = (string) $address[$rm_key];
            }
        }

        return $result;
    }

    /**
     * Extract geo coordinates from Rank Math titles.
     *
     * Rank Math's `geo` is a single "latitude,longitude" string. Returns
     * ['latitude' => ..., 'longitude' => ...] when both parse, else [].
     *
     * @param array $titles Rank Math titles option
     * @return array
     */
    private function extract_rm_local_geo(array $titles): array {
        $geo = trim((string) ($titles['geo'] ?? ''));
        if ($geo === '') {
            return [];
        }

        $parts = preg_split('/[\s,]+/', $geo);
        if (!is_array($parts) || !isset($parts[0], $parts[1]) || $parts[0] === '' || $parts[1] === '') {
            return [];
        }

        if (!is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return [];
        }

        return [
            'latitude'  => (string) $parts[0],
            'longitude' => (string) $parts[1],
        ];
    }

    /**
     * Map Rank Math's per-context title formats onto ThinkRank's Site Identity
     * title-format keys (homepage_title, post_title, page_title, category_title,
     * tag_title, search_title, archive_title).
     *
     * These are a DIFFERENT token dialect from `post_type_settings` above: the
     * Site Identity renderer resolves %site_title%/%post_title%/%category_title%/
     * %tag_title%/%search_term%/%archive_title%/%sep%, whereas the Global SEO
     * renderer resolves %title%/%sitename%/%excerpt%. Converting with the wrong
     * dialect renders the token literally, so each context is converted with the
     * matching context token.
     *
     * @param array $titles Rank Math titles option
     * @return array Map of ThinkRank title-format key => converted template
     */
    private function extract_rm_title_formats(array $titles): array {
        // ThinkRank key => [Rank Math key, the %…% token Rank Math's %title%/%term%
        // stands for in that context].
        $map = [
            'homepage_title' => ['homepage_title', ''],
            'post_title'     => ['pt_post_title', '%post_title%'],
            'page_title'     => ['pt_page_title', '%page_title%'],
            'category_title' => ['tax_category_title', '%category_title%'],
            'tag_title'      => ['tax_post_tag_title', '%tag_title%'],
            'search_title'   => ['search_title', '%search_term%'],
            'archive_title'  => ['date_archive_title', '%archive_title%'],
        ];

        $formats = [];
        foreach ($map as $tr_key => [$rm_key, $context_token]) {
            $raw = (string) ($titles[$rm_key] ?? '');
            if ($raw === '') {
                continue;
            }

            $converted = $this->convert_identity_tokens($raw, $context_token);
            if ($converted !== '') {
                $formats[$tr_key] = $converted;
            }
        }

        return $formats;
    }

    /**
     * Convert a Rank Math title template into ThinkRank's Site Identity token
     * vocabulary, preserving structure.
     *
     * The Site Identity renderer resolves: %site_title%, %site_description%,
     * %tagline%, %sep%/%separator%, %date%, plus the per-context tokens
     * %post_title%, %page_title%, %category_title%, %tag_title%, %search_term%,
     * %archive_title%, %author_name%. Rank Math's context-neutral %title% /
     * %term% become the caller-supplied $context_token; anything ThinkRank
     * cannot resolve is stripped so it never renders literally.
     *
     * @param string $template      Raw Rank Math template
     * @param string $context_token Token %title%/%term% stands for here (may be '')
     * @return string ThinkRank Site Identity template
     */
    private function convert_identity_tokens(string $template, string $context_token): string {
        if ($template === '' || strpos($template, '%') === false) {
            return trim($template);
        }

        // Empty where these templates apply, rather than printed: no post.
        $template = self::convert_argument_tokens($template);

        $token_map = [
            '%sitename%'    => '%site_title%',
            '%sitedesc%'    => '%site_description%',
            '%name%'        => '%author_name%',
            '%search_query%' => '%search_term%',
        ];
        if ($context_token !== '') {
            $token_map['%title%'] = $context_token;
            $token_map['%term%']  = $context_token;
        }
        $template = str_replace(array_keys($token_map), array_values($token_map), $template);

        $supported = [
            '%site_title%', '%site_description%', '%tagline%', '%sep%', '%separator%',
            '%date%', '%post_title%', '%page_title%', '%category_title%', '%tag_title%',
            '%search_term%', '%archive_title%', '%author_name%',
            '%currentyear%', '%currentmonth%', '%currentday%', '%currentdate%',
        ];

        $template = preg_replace_callback(
            '/%[a-z0-9_]+%/i',
            static function (array $m) use ($supported): string {
                return in_array(strtolower($m[0]), $supported, true) ? $m[0] : '';
            },
            $template
        );

        // Collapse whitespace left by stripped tokens, then drop a separator that
        // ended up leading/trailing because the token beside it was removed.
        $template = preg_replace('/\s{2,}/', ' ', (string) $template);
        $template = trim((string) $template);
        $template = preg_replace('/^(?:%sep%|%separator%)\s*/', '', $template);
        $template = preg_replace('/\s*(?:%sep%|%separator%)$/', '', (string) $template);

        return trim((string) $template);
    }

    /**
     * Extract Rank Math's author-archive behaviour for ThinkRank's Author
     * Archives feature (author_archives_enabled / _title / _meta_desc).
     *
     * @param array $titles Rank Math titles option
     * @return array Author archive settings
     */
    private function extract_rm_author_archives(array $titles): array {
        return [
            // Rank Math DISABLES archives with this flag; ThinkRank stores the
            // positive `enabled`, so invert.
            'enabled'     => ($titles['disable_author_archives'] ?? 'off') !== 'on',
            'title'       => $this->convert_identity_tokens((string) ($titles['author_archive_title'] ?? ''), '%author_name%'),
            'description' => $this->convert_identity_tokens((string) ($titles['author_archive_description'] ?? ''), '%author_name%'),
        ];
    }

    /**
     * Read the post types Rank Math's Instant Indexing module auto-submits.
     *
     * @return array List of post type slugs (empty when unconfigured)
     */
    private function extract_rm_indexnow_post_types(): array {
        foreach (['rank-math-options-instant-indexing', 'rank_math_instant_indexing'] as $option_name) {
            $settings = get_option($option_name, []);
            if (!is_array($settings)) {
                continue;
            }
            foreach (['bing_post_types', 'indexnow_post_types', 'post_types'] as $key) {
                if (!empty($settings[$key]) && is_array($settings[$key])) {
                    return array_values(array_map('strval', $settings[$key]));
                }
            }
        }

        return [];
    }

    /**
     * Whether Rank Math's Instant Indexing plugin is set up to submit to the
     * Google Indexing API: a service-account key is saved.
     *
     * Only the fact and the post types it covers are returned, never the key.
     *
     * @return array{configured: bool, post_types: string[]}|array{} Empty when not set up.
     */
    private function extract_rm_google_indexing_api(): array {
        $settings = get_option('rank-math-options-instant-indexing', []);
        if (!is_array($settings) || empty($settings['json_key'])) {
            return [];
        }

        $types = $settings['post_types'] ?? [];

        return [
            'configured' => true,
            'post_types' => is_array($types) ? array_values(array_map('strval', $types)) : [],
        ];
    }

    /**
     * Capture Rank Math's IndexNow submission history (`rank_math_indexnow_log`,
     * a list of ['url', 'status', 'message', 'time', 'manual_submission']).
     *
     * Rank Math trims this option itself, but cap it defensively so one site's
     * runaway log cannot bloat the settings chunk — and report the drop rather
     * than truncating silently.
     *
     * @return array{entries: array[], truncated: int}
     */
    private function extract_rm_indexnow_log(): array {
        $log = get_option('rank_math_indexnow_log', []);
        if (!is_array($log) || empty($log)) {
            return ['entries' => [], 'truncated' => 0];
        }

        // Newest last in Rank Math's log; keep the most recent when capping.
        $truncated = max(0, count($log) - self::MAX_INDEXNOW_LOG_ENTRIES);
        if ($truncated > 0) {
            $log = array_slice($log, -self::MAX_INDEXNOW_LOG_ENTRIES);
        }

        $entries = [];
        foreach ($log as $row) {
            if (!is_array($row) || empty($row['url'])) {
                continue;
            }

            $code = (int) ($row['status'] ?? 0);

            $entries[] = [
                'url'              => (string) $row['url'],
                // ThinkRank stores a success/failed verdict alongside the raw code.
                'status'           => ($code >= 200 && $code < 300) ? 'success' : 'failed',
                'response_code'    => $code,
                'response_message' => (string) ($row['message'] ?? ''),
                'submitted_at'     => !empty($row['time'])
                    ? gmdate('Y-m-d H:i:s', (int) $row['time'])
                    : '',
            ];
        }

        return ['entries' => $entries, 'truncated' => $truncated];
    }

    /**
     * Rank Math's per-type sitemap switches, beyond the four built-ins.
     *
     * Rank Math stores one `pt_<slug>_sitemap` per post type and one
     * `tax_<slug>_sitemap` per taxonomy. Posts, pages, categories and tags
     * already map to the include_posts / pages / categories / tags flags
     * above; every other switch was dropped, so a custom post type or
     * taxonomy the site owner had taken out of Rank Math's sitemap was
     * published again after the import (#1794). Every value Rank Math stored
     * is carried, for whatever slugs it stored them; a type with no stored
     * switch is carried as excluded, the way Rank Math reads it (#1838). The
     * migration decides which of those types ThinkRank can emit.
     *
     * @since 2.26.0
     *
     * @param array $sitemap rank-math-options-sitemap.
     * @return array{post_type: array<string, bool>, taxonomy: array<string, bool>}
     */
    private function extract_rm_type_inclusions(array $sitemap): array {
        $built_in = [
            'post_type' => ['post', 'page'],
            'taxonomy'  => ['category', 'post_tag'],
        ];
        $out = ['post_type' => [], 'taxonomy' => []];

        foreach ($sitemap as $key => $value) {
            if (!is_string($key) || !preg_match('/^(pt|tax)_(.+)_sitemap$/', $key, $m)) {
                continue;
            }

            $group = 'pt' === $m[1] ? 'post_type' : 'taxonomy';
            $slug  = $m[2];

            if (in_array($slug, $built_in[$group], true) || !in_array($value, ['on', 'off'], true)) {
                continue;
            }

            $out[$group][$slug] = 'on' === $value;
        }

        // Rank Math reads a switch it never stored as off: Settings::get()
        // falls back to false, and both sitemap providers drop the type on it.
        // It only writes these keys at install, in its wizard or when the
        // Sitemap screen is saved, so a type registered later (WooCommerce
        // added after Rank Math, a CPT plugin) has no key and was never in its
        // sitemap. Carry that as an exclusion too, or the import publishes a
        // child sitemap the site never had (#1838). Only types ThinkRank's own
        // sitemap would emit are listed; the migration narrows further.
        if (!empty($sitemap)) {
            foreach ($this->rm_unstored_sitemap_types($sitemap, $built_in) as $group => $slugs) {
                foreach ($slugs as $slug) {
                    $out[$group][$slug] = false;
                }
            }
        }

        return $out;
    }

    /**
     * Post types and taxonomies this site registers that ThinkRank's sitemap
     * would emit and Rank Math holds no sitemap switch for.
     *
     * @since 2.28.0
     *
     * @param array $sitemap  rank-math-options-sitemap.
     * @param array $built_in ['post_type' => slugs, 'taxonomy' => slugs] mapped elsewhere.
     * @return array{post_type: string[], taxonomy: string[]}
     */
    private function rm_unstored_sitemap_types(array $sitemap, array $built_in): array {
        $registered = [
            'post_type' => function_exists('get_post_types') ? (array) get_post_types([], 'names') : [],
            'taxonomy'  => function_exists('get_taxonomies') ? (array) get_taxonomies([], 'names') : [],
        ];
        $prefix = ['post_type' => 'pt_', 'taxonomy' => 'tax_'];
        $out = ['post_type' => [], 'taxonomy' => []];

        foreach ($registered as $group => $slugs) {
            foreach ($slugs as $slug) {
                if (!is_string($slug) || '' === $slug || in_array($slug, $built_in[$group], true)
                    || array_key_exists($prefix[$group] . $slug . '_sitemap', $sitemap)) {
                    continue;
                }

                $emitted = 'post_type' === $group
                    ? \ThinkRank\SEO\Content_Type_Settings::sitemap_accepts_post_type($slug)
                    : \ThinkRank\SEO\Content_Type_Settings::sitemap_accepts_taxonomy($slug);

                if ($emitted) {
                    $out[$group][] = $slug;
                }
            }
        }

        return $out;
    }

    /**
     * Capture the post types Rank Math builds its News / Video sitemaps from,
     * for ThinkRank Pro's Publisher Sitemaps.
     *
     * @param array $sitemap Rank Math sitemap option
     * @return array News/Video post type lists (absent keys omitted)
     */
    private function extract_rm_publisher_sitemaps(array $sitemap): array {
        $out = [];

        foreach (['video_sitemap_post_type' => 'video_post_types', 'news_sitemap_post_type' => 'news_post_types'] as $rm_key => $tr_key) {
            if (empty($sitemap[$rm_key]) || !is_array($sitemap[$rm_key])) {
                continue;
            }
            $out[$tr_key] = array_values(array_map('strval', $sitemap[$rm_key]));
        }

        return $out;
    }

    /**
     * Map Rank Math's email-report cadence onto ThinkRank's `frequency_days`.
     *
     * @param string $frequency Rank Math frequency slug
     * @return int Days between reports (ThinkRank default 30 when unknown)
     */
    private function map_rm_email_frequency(string $frequency): int {
        switch (strtolower(trim($frequency))) {
            case 'daily':
                return 1;
            case 'weekly':
                return 7;
            case 'monthly':
                return 30;
            default:
                return 30;
        }
    }

    /**
     * Extract post type settings from Rank Math titles options
     *
     * @param array $titles Rank Math titles option
     * @return array Post type settings
     */
    private function extract_rm_post_type_settings(array $titles): array {
        $settings = [];
        $post_types = get_post_types(['public' => true], 'names');

        foreach ($post_types as $pt) {
            $pt_settings = [];
            if (isset($titles["pt_{$pt}_title"])) {
                $pt_settings['title_template'] = $this->convert_template_tokens($titles["pt_{$pt}_title"]);
            }
            if (isset($titles["pt_{$pt}_description"])) {
                $pt_settings['description_template'] = $this->convert_template_tokens($titles["pt_{$pt}_description"]);
            }
            if (isset($titles["pt_{$pt}_robots"])) {
                $pt_settings['robots'] = Safe_Unserializer::to_array($titles["pt_{$pt}_robots"]);
            }
            // Rank Math's per-type Link Suggestions toggle maps onto ThinkRank's
            // global-SEO `link_suggestions` (which gates the Pillar Content column
            // and post-list filter). Only captured when Rank Math stored a value.
            if (isset($titles["pt_{$pt}_link_suggestions"])) {
                $pt_settings['link_suggestions'] = $titles["pt_{$pt}_link_suggestions"] === 'on';
            }
            // Rank Math only applies per-post-type robots when "custom robots" is
            // enabled for that type; capture the flag so migration does not force
            // robots that Rank Math was ignoring.
            $pt_settings['custom_robots'] = ($titles["pt_{$pt}_custom_robots"] ?? 'off') === 'on';
            // `link_suggestions` is a boolean, so array_key_exists — not !empty —
            // decides whether the type is worth emitting (a deliberate "off" is
            // exactly the value worth carrying over).
            if (!empty($pt_settings['title_template']) || !empty($pt_settings['description_template'])
                || !empty($pt_settings['robots']) || array_key_exists('link_suggestions', $pt_settings)) {
                $settings[$pt] = $pt_settings;
            }
        }

        return $settings;
    }

    /**
     * Per-taxonomy title and description templates (`tax_{taxonomy}_title`,
     * `tax_{taxonomy}_description`), in the shape migrate_archive_templates()
     * consumes (#1425), plus `noindex` / `nofollow` when the taxonomy's own
     * robots (`tax_{taxonomy}_custom_robots` on) say so, for
     * migrate_archive_noindex() (#1872, #1914).
     *
     * @since 2.28.0 Carries the taxonomy's noindex.
     * @since 2.28.1 Carries the taxonomy's nofollow.
     *
     * @param array $titles Rank Math titles option
     * @return array taxonomy => {title_template?, description_template?, noindex?, nofollow?}
     */
    private function extract_rm_taxonomy_settings(array $titles): array {
        $settings = [];

        foreach (get_taxonomies(['public' => true], 'names') as $taxonomy) {
            $entry = $this->rm_archive_templates($titles, "tax_{$taxonomy}", self::RM_TERM_TOKENS);
            // Rank Math reads the taxonomy's robots only with its custom
            // robots switched on, for a term without robots of its own.
            if (($titles["tax_{$taxonomy}_custom_robots"] ?? 'off') === 'on') {
                $robots = Safe_Unserializer::to_array($titles["tax_{$taxonomy}_robots"] ?? []);
                foreach (['noindex', 'nofollow'] as $flag) {
                    if (in_array($flag, $robots, true)) {
                        $entry[$flag] = true;
                    }
                }
            }
            if (!empty($entry)) {
                $settings[$taxonomy] = $entry;
            }
        }

        return $settings;
    }

    /**
     * Per-post-type archive title and description templates
     * (`pt_{type}_archive_title`, `pt_{type}_archive_description`), in the
     * shape migrate_archive_templates() consumes (#1425).
     *
     * @param array $titles Rank Math titles option
     * @return array post_type => {title_template?, description_template?}
     */
    private function extract_rm_post_type_archive_settings(array $titles): array {
        $settings = [];

        foreach (get_post_types(['public' => true], 'names') as $post_type) {
            $entry = $this->rm_archive_templates($titles, "pt_{$post_type}_archive", self::RM_ARCHIVE_TOKENS);
            if (!empty($entry)) {
                $settings[$post_type] = $entry;
            }
        }

        return $settings;
    }

    /**
     * Rank Math term-archive tokens => ThinkRank tokens. A token mapped to
     * itself is kept as it is; anything not listed is stripped.
     */
    private const RM_TERM_TOKENS = [
        '%term%'             => '%term_title%',
        '%title%'            => '%term_title%',
        '%term_description%' => '%term_description%',
        '%sitename%'         => '%sitename%',
        '%sitedesc%'         => '%site_description%',
        '%sep%'              => '%sep%',
        '%currentyear%'      => '%currentyear%',
        '%currentmonth%'     => '%currentmonth%',
        '%currentday%'       => '%currentday%',
        '%currentdate%'      => '%currentdate%',
    ];

    /**
     * Rank Math post type archive tokens => ThinkRank tokens.
     */
    private const RM_ARCHIVE_TOKENS = [
        '%pt_plural%'    => '%pt_plural%',
        '%pt_single%'    => '%pt_single%',
        '%title%'        => '%pt_plural%',
        '%sitename%'     => '%sitename%',
        '%sitedesc%'     => '%site_description%',
        '%sep%'          => '%sep%',
        '%currentyear%'  => '%currentyear%',
        '%currentmonth%' => '%currentmonth%',
        '%currentday%'   => '%currentday%',
        '%currentdate%'  => '%currentdate%',
    ];

    /**
     * The `{prefix}_title` / `{prefix}_description` pair of one archive,
     * converted with the given token map.
     *
     * @param array                $titles Rank Math titles option
     * @param string               $prefix Option key prefix, e.g. "tax_genre"
     * @param array<string,string> $tokens Rank Math token => ThinkRank token
     * @return array{title_template?: string, description_template?: string}
     */
    private function rm_archive_templates(array $titles, string $prefix, array $tokens): array {
        $entry = [];

        foreach (['title', 'description'] as $field) {
            $raw = $this->stringify_template_value($titles["{$prefix}_{$field}"] ?? '');
            if ('' === trim($raw)) {
                continue;
            }

            // Empty on an archive, rather than printed: no post.
            $raw = self::convert_argument_tokens($raw);

            $converted = (string) preg_replace_callback(
                '/%[a-z0-9_]+%/i',
                static function (array $m) use ($tokens): string {
                    return $tokens[strtolower($m[0])] ?? '';
                },
                $raw
            );
            $converted = trim((string) preg_replace('/\s{2,}/', ' ', $converted));

            if ('' !== $converted) {
                $entry[$field . '_template'] = $converted;
            }
        }

        return $entry;
    }

    /**
     * Schema.org availability values Rank Math's Offer form stores, mapped to
     * the ThinkRank Product form's options. Rank Math calls out-of-stock
     * "SoldOut", which schema.org spells OutOfStock for products.
     */
    private const AVAILABILITY_MAP = [
        'instock'      => 'InStock',
        'soldout'      => 'OutOfStock',
        'outofstock'   => 'OutOfStock',
        'preorder'     => 'PreOrder',
        'backorder'    => 'BackOrder',
        'discontinued' => 'Discontinued',
    ];

    /**
     * Map a post's Rank Math schema blocks onto ThinkRank's Product or Event
     * schema-form fields (#1286).
     *
     * Picks the primary block of the post's resolved type (or the first of
     * that type). Text goes through `$resolve` when given; any value still
     * carrying a `%token%` is dropped so ThinkRank's own fallback (the post
     * title, excerpt, featured image) applies, the same rule the video
     * mapping uses. Static so the migrator can apply it to snapshots taken
     * before this mapping existed, which hold only `schema_details`.
     *
     * @since 2.18.0
     * @param string        $schema_type ThinkRank schema type of the post.
     * @param array         $blocks      Rank Math blocks keyed by meta suffix.
     * @param callable|null $resolve     Template-variable resolver, or null.
     * @return array Form field => value; [] when nothing maps.
     */
    public static function schema_form_from_blocks(string $schema_type, array $blocks, ?callable $resolve = null): array {
        if ($schema_type !== 'Product' && $schema_type !== 'Event') {
            return [];
        }

        $block = null;
        foreach ($blocks as $suffix => $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $type = (string) ($candidate['@type'] ?? $suffix);
            if ((self::MODERN_SCHEMA_TYPE_MAP[strtolower($type)] ?? '') !== $schema_type) {
                continue;
            }
            if (!empty($candidate['metadata']['isPrimary'])) {
                $block = $candidate;
                break;
            }
            $block = $block ?? $candidate;
        }

        if (!is_array($block)) {
            return [];
        }

        $text = static function ($value) use ($resolve): string {
            if (is_array($value)) {
                $value = $value['name'] ?? ($value['url'] ?? ($value['@id'] ?? ''));
            }
            if (!is_scalar($value)) {
                return '';
            }
            $value = trim((string) $value);
            if ($value !== '' && $resolve !== null && strpos($value, '%') !== false) {
                $value = trim((string) $resolve($value));
            }

            return ($value === '' || strpos($value, '%') !== false) ? '' : $value;
        };

        $offers = isset($block['offers']) && is_array($block['offers']) ? $block['offers'] : [];
        // A list of offers: the first one is the price Rank Math showed.
        if (isset($offers[0]) && is_array($offers[0])) {
            $offers = $offers[0];
        }

        $form = [];

        if ($schema_type === 'Product') {
            $gtin = '';
            foreach (['gtin', 'gtin14', 'gtin13', 'gtin12', 'gtin8'] as $gtin_key) {
                $gtin = $text($block[$gtin_key] ?? '');
                if ($gtin !== '') {
                    break;
                }
            }
            $availability = strtolower(preg_replace('#^https?://schema\.org/#i', '', $text($offers['availability'] ?? '')));

            $form = [
                'product_name'         => $text($block['name'] ?? ''),
                'product_description'  => $text($block['description'] ?? ''),
                'product_sku'          => $text($block['sku'] ?? ''),
                'product_brand'        => $text($block['brand'] ?? ''),
                'product_gtin'         => $gtin,
                'product_url'          => $text($block['url'] ?? ''),
                'product_image'        => $text($block['image'] ?? ''),
                'product_price'        => $text($offers['price'] ?? ''),
                'product_currency'     => $text($offers['priceCurrency'] ?? ''),
                'product_availability' => self::AVAILABILITY_MAP[$availability] ?? '',
                'product_rating_value' => $text($block['review']['reviewRating']['ratingValue'] ?? ''),
            ];
        } else {
            $location = isset($block['location']) && is_array($block['location']) ? $block['location'] : [];
            $address  = $location['address'] ?? '';
            if (is_array($address)) {
                $address = implode(', ', array_filter(array_map(
                    static fn($part): string => is_scalar($part) ? trim((string) $part) : '',
                    array_intersect_key($address, array_flip(['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry']))
                )));
            }
            $subtype = (string) ($block['@type'] ?? '');

            $form = [
                'event_name'            => $text($block['name'] ?? ''),
                'event_description'     => $text($block['description'] ?? ''),
                'event_type'            => (self::MODERN_SCHEMA_TYPE_MAP[strtolower($subtype)] ?? '') === 'Event' ? $subtype : '',
                'event_status'          => preg_replace('#^https?://schema\.org/#i', '', $text($block['eventStatus'] ?? '')),
                'event_attendance_mode' => preg_replace('#^https?://schema\.org/#i', '', $text($block['eventAttendanceMode'] ?? '')),
                'event_start_date'      => self::schema_date($block['startDate'] ?? ''),
                'event_end_date'        => self::schema_date($block['endDate'] ?? ''),
                'event_location'        => $text($location['name'] ?? ''),
                'event_address'         => $text($address),
                'event_organizer'       => $text($block['organizer'] ?? ''),
                'event_performer'       => $text($block['performer'] ?? ''),
                'event_image'           => $text($block['image'] ?? ''),
                'event_price'           => $text($offers['price'] ?? ''),
                'event_currency'        => $text($offers['priceCurrency'] ?? ''),
            ];
        }

        return array_filter($form, static fn($value): bool => $value !== '' && $value !== null);
    }

    /**
     * A Rank Math date as the ThinkRank date-time field stores it.
     *
     * The modern schema form saves a date string; older Rank Math builds
     * saved a Unix timestamp. Either becomes `Y-m-d\TH:i` in the site's
     * timezone, which is what the Event form's datetime-local input holds.
     *
     * @param mixed $value Stored date.
     * @return string
     */
    private static function schema_date($value): string {
        if (!is_scalar($value)) {
            return '';
        }
        $value = trim((string) $value);
        if ($value === '' || strpos($value, '%') !== false) {
            return '';
        }
        if (ctype_digit($value)) {
            return wp_date('Y-m-d\TH:i', (int) $value);
        }

        return $value;
    }

    /**
     * Rank Math schema types on a post that ThinkRank has no equivalent for.
     *
     * Covers both storages: the legacy `rank_math_rich_snippet` slug and the
     * modern `rank_math_schema_*` blocks. A block of a supported type is not
     * listed here even when another block won the post's single schema type;
     * secondary_schema_types() lists those.
     *
     * @since 2.18.0
     * @param array $meta All Rank Math meta for a post.
     * @return string[] Rank Math type names, unique.
     */
    private function unsupported_schema_types(array $meta): array {
        $types = [];

        $legacy = strtolower(trim((string) ($meta['rank_math_rich_snippet'] ?? '')));
        if ($legacy !== '' && $legacy !== 'off' && $legacy !== 'none' && !isset(self::SCHEMA_TYPE_MAP[$legacy])) {
            $types[] = ucfirst($legacy);
        }

        foreach ($meta as $key => $value) {
            if (strpos((string) $key, 'rank_math_schema_') !== 0) {
                continue;
            }
            $schema = Safe_Unserializer::unserialize($value);
            if (!is_array($schema)) {
                continue;
            }
            $type = (string) ($schema['@type'] ?? substr((string) $key, strlen('rank_math_schema_')));
            if ($type !== '' && $this->map_modern_schema_type($type) === '') {
                $types[] = $type;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * Supported Rank Math schema blocks on a post that the import leaves out.
     *
     * ThinkRank keeps one schema type per post. The block that type came
     * from is the first one, primary first, that maps to it (the same pick
     * detect_modern_schema_type() makes); every other supported block, a
     * second block of the same type included, is not imported. Types with no
     * ThinkRank equivalent are listed by unsupported_schema_types() instead.
     *
     * @since 2.18.0
     * @param array $meta All Rank Math meta for a post.
     * @return string[] Rank Math type names, unique.
     */
    private function secondary_schema_types(array $meta): array {
        $selected_type = $this->resolve_schema_type($meta);
        $selected      = false;
        $types         = [];

        foreach ($this->ordered_schema_types($meta) as $type_name) {
            $mapped = $this->map_modern_schema_type($type_name);
            if ($mapped === '') {
                continue;
            }
            if (!$selected && $mapped === $selected_type) {
                $selected = true;
                continue;
            }
            $types[] = $type_name;
        }

        return array_values(array_unique($types));
    }

    /**
     * Posts read per batch by count_post_schemas_left_behind().
     */
    private const SCHEMA_SCAN_BATCH = 200;

    /**
     * How many posts carry each Rank Math schema type the import leaves behind.
     *
     * Read site-wide for the settings record, so the import report and the
     * cleanup gate can name what is left behind without walking every chunk.
     * Pages by post ID (keyset) and reads the schema meta of one bounded batch
     * of posts at a time, so a site with many large schema blocks never holds
     * more than one batch in memory, and every post's blocks arrive together.
     *
     * @since 2.18.0
     * @return array{unsupported: array<string, int>, secondary: array<string, int>}
     *         Rank Math type => number of posts, for types with no ThinkRank
     *         equivalent and for supported blocks beyond the imported one.
     */
    private function count_post_schemas_left_behind(): array {
        global $wpdb;

        $counts = ['unsupported' => [], 'secondary' => []];
        $after  = 0;

        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one paged read per export.
            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
                     INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                     WHERE (pm.meta_key LIKE %s OR pm.meta_key = %s) AND p.post_type <> %s AND pm.post_id > %d
                     ORDER BY pm.post_id ASC
                     LIMIT %d",
                    $wpdb->esc_like('rank_math_schema_') . '%',
                    'rank_math_rich_snippet',
                    'rank_math_schema',
                    $after,
                    self::SCHEMA_SCAN_BATCH
                )
            );
            $ids = array_values(array_filter(array_map('intval', (array) $ids)));
            if (empty($ids)) {
                break;
            }

            $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list is one %d placeholder per ID, every value passed as a replacement.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one paged read per export.
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
                     WHERE post_id IN ({$placeholders}) AND (meta_key LIKE %s OR meta_key = %s)",
                    array_merge(
                        $ids,
                        [$wpdb->esc_like('rank_math_schema_') . '%', 'rank_math_rich_snippet']
                    )
                ),
                ARRAY_A
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            $by_post = [];
            foreach ((array) $rows as $row) {
                $by_post[(int) $row['post_id']][(string) $row['meta_key']] = $row['meta_value'];
            }
            unset($rows);

            foreach ($by_post as $meta) {
                foreach ($this->unsupported_schema_types($meta) as $type) {
                    $counts['unsupported'][$type] = ($counts['unsupported'][$type] ?? 0) + 1;
                }
                foreach ($this->secondary_schema_types($meta) as $type) {
                    $counts['secondary'][$type] = ($counts['secondary'][$type] ?? 0) + 1;
                }
            }
            unset($by_post);

            $after   = end($ids);
            $fetched = count($ids);
        } while ($fetched === self::SCHEMA_SCAN_BATCH);

        ksort($counts['unsupported']);
        ksort($counts['secondary']);

        return $counts;
    }

    /**
     * Rank Math Pro Schema Templates (`rank_math_schema` posts).
     *
     * Not imported: they carry display conditions with no free ThinkRank
     * equivalent. Listed so the import names them instead of dropping them
     * without a word (#1286), and kept whole: /import/cleanup deletes every
     * `rank_math_*` meta row, so the snapshot holds each template's schema
     * blocks (display conditions live in their `metadata`) and any other
     * Rank Math meta on it, enough to restore or migrate it later.
     *
     * @since 2.18.0
     * @return array<int, array{id: int, title: string, status: string, type: string, schemas: array, meta: array}>
     */
    private function extract_schema_templates(): array {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read per export.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_title, post_status FROM {$wpdb->posts}
                 WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft')
                 ORDER BY ID ASC",
                'rank_math_schema'
            ),
            ARRAY_A
        );

        $templates = [];
        foreach ((array) $rows as $row) {
            $id      = (int) ($row['ID'] ?? 0);
            $meta    = $id > 0 ? $this->get_all_plugin_meta($id) : [];
            $schemas = $this->extract_schema_details($meta);

            $type = '';
            foreach ($schemas as $suffix => $schema) {
                $type = (string) ($schema['@type'] ?? $suffix);
                if ($type !== '') {
                    break;
                }
            }

            $templates[] = [
                'id'      => $id,
                'title'   => (string) ($row['post_title'] ?? ''),
                'status'  => (string) ($row['post_status'] ?? ''),
                'type'    => $type,
                'schemas' => $schemas,
                // Anything else Rank Math keeps on the template, verbatim.
                'meta'    => array_filter(
                    $meta,
                    static fn($key): bool => strpos((string) $key, 'rank_math_schema_') !== 0,
                    ARRAY_FILTER_USE_KEY
                ),
            ];
        }

        return $templates;
    }

    /**
     * Per-post-type default schema (`pt_{type}_default_rich_snippet`).
     *
     * Captured whole. The migrator applies the types ThinkRank's Global SEO
     * schema setting can take and reports the rest, skipping post types the
     * site does not register: Rank Math seeds defaults for WooCommerce, Easy
     * Digital Downloads and Web Stories types on every install. "off" is not
     * listed: it means no schema, which is nothing to lose.
     *
     * @since 2.18.0
     * @param array $titles rank-math-options-titles.
     * @return array<string, string> Post type => Rank Math schema slug.
     */
    private function extract_post_type_default_schema(array $titles): array {
        $defaults = [];

        foreach ($titles as $key => $value) {
            if (!is_string($key) || !preg_match('/^pt_(.+)_default_rich_snippet$/', $key, $match)) {
                continue;
            }
            $value = strtolower(trim(is_scalar($value) ? (string) $value : ''));
            if ($value === '' || $value === 'off' || $value === 'none') {
                continue;
            }
            $defaults[$match[1]] = $value;
        }

        return $defaults;
    }

    /**
     * Per-post-type Article sub-type (`pt_{type}_default_article_type`).
     *
     * @since 2.26.1
     * @param array $titles rank-math-options-titles.
     * @return array<string, string> Post type => schema.org Article type.
     */
    private function extract_post_type_default_article_type(array $titles): array {
        $types = [];

        foreach ($titles as $key => $value) {
            if (!is_string($key) || !preg_match('/^pt_(.+)_default_article_type$/', $key, $match)) {
                continue;
            }
            $value = trim(is_scalar($value) ? (string) $value : '');
            if ($value !== '') {
                $types[$match[1]] = $value;
            }
        }

        return $types;
    }
}
