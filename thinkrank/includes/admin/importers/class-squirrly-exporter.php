<?php

/**
 * Squirrly SEO Exporter
 *
 * Reads Squirrly SEO ("GEO Plugin by Squirrly SEO") data and normalizes it
 * into the canonical snapshot format.
 *
 * Squirrly keeps per-URL SEO in its own `{prefix}qss` table, NOT in postmeta
 * (#740). Each row carries the object it belongs to in a serialized `post`
 * column ({ID, post_type, term_id, taxonomy}) and the SEO values in a
 * serialized `seo` column (SQ_Models_Domain_Sq::toArray()). One table holds
 * posts, terms, author profiles and the homepage, so every paged reader below
 * walks the same table and emits only the rows of its own kind.
 *
 * Settings live in one option, `sq_options`, stored as a JSON string. Title
 * and description templates use Squirrly's `{{token}}` syntax.
 *
 * Squirrly's cloud data (Briefcase keywords, Focus Pages, Rankings, Audits,
 * AI Visibility) never touches the site's database and cannot be exported.
 *
 * @package ThinkRank\Admin\Importers
 * @since 2.8.0
 */

declare(strict_types=1);

namespace ThinkRank\Admin\Importers;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Squirrly SEO Exporter Class
 *
 * @since 2.8.0
 */
class Squirrly_Exporter extends Abstract_Plugin_Exporter {

    /**
     * Source plugin slug.
     */
    public const SLUG = 'squirrly';

    /**
     * Squirrly's per-URL SEO table (without the WordPress prefix).
     */
    private const TABLE = 'qss';

    /**
     * Advanced Pack redirects table (without the WordPress prefix).
     */
    private const REDIRECTS_TABLE = 'qss_redirects';

    /**
     * Squirrly `jsonld_types` slug => ThinkRank schema type.
     *
     * ThinkRank's supported types come from Schema_Settings_Config::
     * get_supported_schema_types() (PascalCase). Slugs with no equivalent map
     * to '' so the migrator's empty-skip leaves no invalid value behind.
     */
    private const SCHEMA_TYPE_MAP = [
        'article'      => 'Article',
        'newsarticle'  => 'Article',
        'blogposting'  => 'Article',
        'product'      => 'Product',
        'website'      => 'WebSite',
        'organization' => 'Organization',
        'person'       => 'Person',
        'event'        => 'Event',
        'review'       => 'Review',
        'video'        => 'VideoObject',
        'videoobject'  => 'VideoObject',
        'faq'          => 'FAQPage',
        'faqpage'      => 'FAQPage',
        'howto'        => 'HowTo',
        'service'      => 'LocalBusiness',
        'local'        => 'LocalBusiness',
        'localbusiness' => 'LocalBusiness',
        'localstore'   => 'LocalBusiness',
        'localrestaurant' => 'LocalBusiness',
        'software'     => 'SoftwareApplication',
        'softwareapplication' => 'SoftwareApplication',
    ];

    /**
     * Pattern keys in `sq_options.patterns` that describe a context rather
     * than a post type, so they never become per-post-type templates.
     */
    private const NON_POST_TYPE_PATTERNS = ['home', 'category', 'tag', 'shop', 'profile', 'archive', 'search', '404', 'custom'];

    /**
     * Decoded `sq_options`, cached for the request.
     *
     * @var array|null
     */
    private ?array $options_cache = null;

    /**
     * Row-kind counts, cached for the request.
     *
     * @var array|null
     */
    private ?array $kind_counts = null;

    /**
     * Post id => id of the qss row Squirrly reads for that post, cached for
     * the request.
     *
     * @var array<int, int>|null
     */
    private ?array $current_row_ids = null;

    /**
     * Constructor
     */
    public function __construct() {
        $this->plugin_slug = self::SLUG;
        $this->plugin_name = 'Squirrly SEO';
        $this->plugin_file = 'squirrly-seo/squirrly.php';
        // Squirrly only writes a handful of fallback keys to postmeta
        // (_sq_keywords, _sq_description, _sq_jsonld_*); the SEO itself is in
        // the qss table. The prefix exists for cleanup and the meta fallbacks.
        $this->meta_key_prefix = '_sq_';
        $this->option_keys = ['sq_options'];
    }

    /**
     * {@inheritDoc}
     */
    public function detect(): bool {
        if ($this->table_exists() && $this->count_rows() > 0) {
            return true;
        }

        return get_option('sq_options', null) !== null;
    }

    /**
     * {@inheritDoc}
     */
    public function get_available_types(): array {
        $types = [];
        $counts = $this->get_kind_counts();

        if (!empty($counts['post'])) {
            $types['postmeta'] = $counts['post'];
        }
        if (!empty($counts['term'])) {
            $types['termmeta'] = $counts['term'];
        }
        if (!empty($counts['user'])) {
            $types['usermeta'] = $counts['user'];
        }

        $redirects = $this->count_redirects();
        if ($redirects > 0) {
            $types['redirections'] = $redirects;
        }

        if (get_option('sq_options', null) !== null) {
            $types['settings'] = 1;
        }

        return $types;
    }

    /**
     * {@inheritDoc}
     */
    protected function export_postmeta_page(int $page): array {
        $records = [];

        foreach ($this->get_rows_page($page) as $row) {
            $parsed = $this->classify_row($row);
            if ($parsed['kind'] !== 'post') {
                continue;
            }

            $post_id = $parsed['object_id'];

            // A post can own several rows, one per URL an older Squirrly
            // hashed it under (#1755). Only the one Squirrly reads is the
            // post's SEO; the others are stale and would overwrite it.
            if (($this->get_current_row_ids()[$post_id] ?? 0) !== (int) ($row['id'] ?? 0)) {
                continue;
            }

            $seo = $parsed['seo'];

            // Squirrly falls back to these postmeta keys when the row is
            // empty (SQ_Models_Domain_Sq), so honour the same precedence.
            $description = $this->seo_string($seo, 'description');
            if ($description === '') {
                $description = (string) get_post_meta($post_id, '_sq_description', true);
            }
            $keywords_raw = $this->seo_string($seo, 'keywords');
            if ($keywords_raw === '') {
                $keywords_raw = (string) get_post_meta($post_id, '_sq_keywords', true);
            }
            $focus_keywords = $this->split_keywords($keywords_raw);
            $robots = $this->extract_robots($seo);

            $redirect_url = $this->seo_string($seo, 'redirect');

            $records[] = [
                'object_id'     => $post_id,
                'object_type'   => 'post',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'seo_title'           => $this->convert_post_value($this->seo_string($seo, 'title'), $post_id),
                    'meta_description'    => $this->convert_post_value($description, $post_id),
                    'focus_keyword'       => $focus_keywords[0] ?? '',
                    'focus_keywords'      => $focus_keywords,
                    'canonical_url'       => $this->seo_string($seo, 'canonical'),
                    'noindex'             => $this->robots_flag($seo, 'noindex'),
                    'nofollow'            => $this->robots_flag($seo, 'nofollow'),
                    'noarchive'           => $robots['noarchive'],
                    'noimageindex'        => $robots['noimageindex'],
                    'nosnippet'           => $robots['nosnippet'],
                    'og_title'            => $this->convert_post_value($this->seo_string($seo, 'og_title'), $post_id),
                    'og_description'      => $this->convert_post_value($this->seo_string($seo, 'og_description'), $post_id),
                    'og_image'            => $this->seo_string($seo, 'og_media'),
                    'twitter_title'       => $this->convert_post_value($this->seo_string($seo, 'tw_title'), $post_id),
                    'twitter_description' => $this->convert_post_value($this->seo_string($seo, 'tw_description'), $post_id),
                    'twitter_image'       => $this->seo_string($seo, 'tw_media'),
                    'primary_category'    => (int) ($seo['primary_category'] ?? 0),
                    'product_identifier'  => $this->extract_product_identifier($post_id),
                    'schema_type'         => $this->map_schema_type($seo['jsonld_types'] ?? null),
                    // Squirrly's `focuspage` marks a page as one of the site's
                    // important ones — the same concept Yoast calls cornerstone
                    // and ThinkRank calls pillar content. Squirrly's own
                    // ImportExport maps it to `yst_is_cornerstone`, so this
                    // follows the source plugin's reading of its own field.
                    // The Focus Pages *audit* stays on Squirrly's servers and
                    // is not importable; the flag itself is local to the row.
                    'pillar_content'      => $this->seo_flag($seo, 'focuspage'),
                ],
                'extended' => [
                    'is_cornerstone'            => $this->seo_flag($seo, 'focuspage') === 1,
                    'focus_keywords_additional' => array_slice($focus_keywords, 1),
                    'redirect_enabled'          => $redirect_url !== '',
                    'redirect_url'              => $redirect_url,
                    'redirect_type'             => (string) ((int) ($seo['redirect_type'] ?? 301) ?: 301),
                    'exclude_from_sitemap'      => $this->seo_flag($seo, 'nositemap') === 1,
                    'og_type'                   => $this->seo_string($seo, 'og_type'),
                    'twitter_card_type'         => $this->seo_string($seo, 'tw_type'),
                    'squirrly_enabled'          => !isset($seo['doseo']) || (int) $seo['doseo'] !== 0,
                ],
            ];
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    protected function export_termmeta_page(int $page): array {
        $records = [];

        foreach ($this->get_rows_page($page) as $row) {
            $parsed = $this->classify_row($row);
            if ($parsed['kind'] !== 'term') {
                continue;
            }

            $seo = $parsed['seo'];
            $term = get_term($parsed['object_id'], $parsed['taxonomy']);
            $term = ($term instanceof \WP_Term) ? $term : null;

            $records[] = [
                'object_id'     => $parsed['object_id'],
                'object_type'   => 'term',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'seo_title'        => $this->convert_term_value($this->seo_string($seo, 'title'), $term),
                    'meta_description' => $this->convert_term_value($this->seo_string($seo, 'description'), $term),
                    'canonical_url'    => $this->seo_string($seo, 'canonical'),
                    'noindex'          => $this->robots_flag($seo, 'noindex'),
                    'nofollow'         => $this->robots_flag($seo, 'nofollow'),
                    'og_title'         => $this->convert_term_value($this->seo_string($seo, 'og_title'), $term),
                    'og_description'   => $this->convert_term_value($this->seo_string($seo, 'og_description'), $term),
                ],
                'extended' => [
                    'taxonomy'            => $parsed['taxonomy'],
                    'og_image'            => $this->seo_string($seo, 'og_media'),
                    'twitter_title'       => $this->seo_string($seo, 'tw_title'),
                    'twitter_description' => $this->seo_string($seo, 'tw_description'),
                    'twitter_image'       => $this->seo_string($seo, 'tw_media'),
                ],
            ];
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     *
     * Squirrly stores author-archive SEO as `profile` rows in the same table
     * (ID = user id). The title/description go in canonical `data` so the
     * plugin-agnostic migrator writes the USER meta Author_Archives_Manager
     * reads; ThinkRank consumes those verbatim, so tokens resolve to literals
     * here with {{name}} seeded from the display name.
     */
    protected function export_usermeta_page(int $page): array {
        $records = [];

        foreach ($this->get_rows_page($page) as $row) {
            $parsed = $this->classify_row($row);
            if ($parsed['kind'] !== 'user') {
                continue;
            }

            $user_id = $parsed['object_id'];
            $seo = $parsed['seo'];
            $display_name = (string) get_the_author_meta('display_name', $user_id);

            $title = str_replace(['{{name}}', '{{ name }}'], $display_name, $this->seo_string($seo, 'title'));
            $desc  = str_replace(['{{name}}', '{{ name }}'], $display_name, $this->seo_string($seo, 'description'));

            if ($title === '' && $desc === '') {
                continue;
            }

            $records[] = [
                'object_id'     => $user_id,
                'object_type'   => 'user',
                'source_plugin' => $this->plugin_slug,
                'data'          => [
                    'seo_title'        => $this->convert_template_variables($title),
                    'meta_description' => $this->convert_template_variables($desc),
                ],
                'extended'      => [
                    'author_noindex' => $this->seo_flag($seo, 'noindex') === 1,
                ],
            ];
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    protected function export_settings(): array {
        $opts = $this->get_options();
        $patterns = is_array($opts['patterns'] ?? null) ? $opts['patterns'] : [];
        $socials = is_array($opts['socials'] ?? null) ? $opts['socials'] : [];
        $codes = is_array($opts['codes'] ?? null) ? $opts['codes'] : [];
        $jsonld = is_array($opts['sq_jsonld'] ?? null) ? $opts['sq_jsonld'] : [];
        $organization = is_array($jsonld['Organization'] ?? null) ? $jsonld['Organization'] : [];
        $person = is_array($jsonld['Person'] ?? null) ? $jsonld['Person'] : [];

        // The homepage row in the qss table wins over the home pattern: it is
        // what the owner typed for the homepage specifically.
        $home = $this->get_home_seo();
        $home_pattern = is_array($patterns['home'] ?? null) ? $patterns['home'] : [];
        $homepage_title = $this->seo_string($home, 'title');
        if ($homepage_title === '') {
            $homepage_title = (string) ($home_pattern['title'] ?? '');
        }
        $homepage_description = $this->seo_string($home, 'description');
        if ($homepage_description === '') {
            $homepage_description = (string) ($home_pattern['description'] ?? '');
        }

        $post_pattern = is_array($patterns['post'] ?? null) ? $patterns['post'] : [];
        $separator = trim((string) ($post_pattern['sep'] ?? ($home_pattern['sep'] ?? '|')));

        $indexnow_key = $opts['indexnow_key'] ?? '';
        $indexnow_types = is_array($opts['indexnow_post_type'] ?? null)
            ? array_values(array_map('strval', $opts['indexnow_post_type']))
            : [];

        return [
            [
                'type'          => 'settings',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'separator'            => $separator !== '' ? $separator : '|',
                    'homepage_title'       => $this->convert_template_variables($homepage_title),
                    'homepage_description' => $this->convert_template_variables($homepage_description),
                    'organization_name'    => $this->convert_template_variables((string) ($organization['name'] ?? '')),
                    'organization_logo'    => (string) ($organization['logo']['url'] ?? ''),
                    'knowledge_graph'      => $this->extract_knowledge_graph($opts, $organization, $person),
                    'social_profiles'      => [
                        'facebook'  => (string) ($socials['facebook_site'] ?? ''),
                        'twitter'   => (string) ($socials['twitter_site'] ?? ''),
                        'instagram' => (string) ($socials['instagram_url'] ?? ''),
                        'linkedin'  => (string) ($socials['linkedin_url'] ?? ''),
                        'youtube'   => (string) ($socials['youtube_url'] ?? ''),
                        'pinterest' => (string) ($socials['pinterest_url'] ?? ''),
                    ],
                    'noindex_archives' => [
                        'date'   => !empty($patterns['archive']['noindex']),
                        'author' => !empty($patterns['profile']['noindex']),
                    ],
                    'twitter_card_type' => (string) ($socials['twitter_card_type'] ?? ''),
                    'social_defaults'   => [
                        'facebook_app_id'  => (string) ($socials['fbadminapp'] ?? ''),
                        'og_default_image' => (string) ($opts['sq_og_image'] ?? ''),
                    ],
                    'instant_indexing'  => [
                        'api_key' => is_string($indexnow_key) ? $indexnow_key : '',
                    ],
                ],
                'extended' => [
                    // Pinterest is applied (ThinkRank renders it); the rest is
                    // preserved and gates /import/cleanup until #631 renders it.
                    'webmaster_tools' => array_filter([
                        'google'    => (string) ($codes['google_wt'] ?? ''),
                        'bing'      => (string) ($codes['bing_wt'] ?? ''),
                        'yandex'    => (string) ($codes['yandex_wt'] ?? ''),
                        'baidu'     => (string) ($codes['baidu_wt'] ?? ''),
                        'pinterest' => (string) ($codes['pinterest_verify'] ?? ''),
                    ]),
                    'title_formats'               => $this->extract_title_formats($patterns),
                    'post_type_settings'          => $this->extract_post_type_settings($patterns),
                    'taxonomy_settings'           => $this->extract_taxonomy_noindex($patterns),
                    'post_type_archive_settings'  => $this->extract_post_type_archive_noindex($patterns),
                    'author_archives'             => $this->extract_author_archives($patterns),
                    'local_seo'                   => $this->extract_local_seo($opts, $organization),
                    'sitemap_settings'            => $this->normalize_sitemap($opts),
                    // Site-wide behaviours Squirrly provided that stopped
                    // silently after a migration (#1756): its sitemap file
                    // names, robots.txt rules, external-link rewriting, its
                    // not-found redirect and the redirect rules with no
                    // ThinkRank equivalent.
                    'legacy_sitemaps'             => $this->extract_sitemap_files($opts),
                    'legacy_sitemap_feeds'        => $this->extract_sitemap_feeds($opts),
                    'robots_txt'                  => $this->extract_robots_txt($opts),
                    'external_links'              => $this->extract_external_links($opts),
                    'not_found_redirect'          => $this->extract_not_found_redirect($opts),
                    'skipped_redirect_rules'      => $this->count_skipped_redirects(),
                    'instant_indexing_post_types' => $indexnow_types,
                    'focus_pages'                 => $this->fetch_focus_pages(),
                    // qss rows that did not parse or name no post (#1758),
                    // so the migration reports them instead of finishing clean.
                    'unreadable_rows'             => $this->count_unreadable_rows(),
                    // Squirrly SEO Pack → "No Category Base" and its
                    // WooCommerce switches, kept in the same sq_options.
                    'permalinks'                  => [
                        'remove_category_base'            => !empty($opts['sq_nocategory']),
                        'remove_product_base'             => !empty($opts['sq_noproduct_woocommerce']),
                        'remove_product_category_base'    => !empty($opts['sq_nocategory_woocommerce']),
                        'remove_product_category_parents' => !empty($opts['sq_noslug_woocommerce']),
                    ],
                ],
            ],
        ];
    }

    /**
     * A product's identifier from Squirrly's WooCommerce fields.
     *
     * Squirrly keeps them in one `_sq_woocommerce` map (`gtin`, `ean`, `upc`,
     * `isbn`, `mpn`, beside `brand`). ThinkRank Pro holds a single identifier,
     * so a GTIN wins over an MPN, and an ISBN comes last.
     *
     * @param int $post_id Post ID
     * @return string Identifier, or '' when the product has none.
     */
    private function extract_product_identifier(int $post_id): string {
        $fields = get_post_meta($post_id, '_sq_woocommerce', true);
        if (!is_array($fields)) {
            return '';
        }

        foreach (['gtin', 'ean', 'upc', 'mpn', 'isbn'] as $field) {
            $value = trim((string) ($fields[$field] ?? ''));
            if ('' !== $value) {
                return $value;
            }
        }

        return '';
    }

    /**
     * The post ids Squirrly has marked as Focus Pages.
     *
     * These are the one part of the migration that is not in the database.
     * Squirrly keeps the list on its own servers — `getFocusPages()` is a live
     * call to `api/posts/focus` — and writes nothing locally: the `focuspage`
     * field on a `qss` row is declared but never populated, and the only local
     * trace is an `sq_auditpage_<cloud id>` transient keyed by Squirrly's id
     * rather than WordPress's. So a site that switches to ThinkRank loses the
     * selection entirely unless it is read while Squirrly is still installed
     * and connected, which is exactly when an import runs.
     *
     * The response carries `post_id`, the local WordPress id, so no URL
     * matching is needed. Credentials are Squirrly's to handle and never
     * touch the snapshot; only the resulting ids are stored.
     *
     * Everything here is best-effort: no Squirrly, no connection, an API
     * error or a changed response shape all yield an empty list and the rest
     * of the settings export carries on.
     *
     * @return int[] Local post ids, in the order Squirrly returned them.
     */
    private function fetch_focus_pages(): array {
        if (!class_exists('SQ_Classes_ObjController')) {
            return [];
        }

        try {
            // Squirrly autoloads its classes through this controller; the
            // remote controller is not loaded until something asks for it.
            \SQ_Classes_ObjController::getClass('SQ_Classes_RemoteController');

            if (!class_exists('SQ_Classes_RemoteController')
                || !method_exists('SQ_Classes_RemoteController', 'getFocusPages')) {
                return [];
            }

            $response = \SQ_Classes_RemoteController::getFocusPages();
        } catch (\Throwable $e) {
            return [];
        }

        if (is_wp_error($response) || empty($response)) {
            return [];
        }

        $ids = [];
        foreach ((array) $response as $page) {
            $post_id = (int) (((array) $page)['post_id'] ?? 0);

            // A focus page for content that has since been deleted, or for
            // another site on the same Squirrly account, has nothing to point
            // at here.
            if ($post_id > 0 && get_post($post_id) !== null) {
                $ids[] = $post_id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * {@inheritDoc}
     *
     * Advanced Pack redirects (`{prefix}qss_redirects`, a Redirection-plugin
     * lineage schema): `url` is the source path, `action_data` the target,
     * `action_code` the status, `regex` the flag, `status` enabled/disabled.
     * Only `url` actions become redirects; `error` (serve a 404) and `pass`
     * have no ThinkRank equivalent.
     */
    protected function export_redirections_page(int $page): array {
        if (!$this->table_exists(self::REDIRECTS_TABLE)) {
            return [];
        }

        global $wpdb;

        $table = $wpdb->prefix . self::REDIRECTS_TABLE;
        $offset = ($page - 1) * $this->chunk_size;

        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
            $wpdb->prepare("SELECT * FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", $this->chunk_size, $offset),
            ARRAY_A
        );

        $this->last_page_row_count = is_array($rows) ? count($rows) : 0;

        if (empty($rows)) {
            return [];
        }

        $records = [];
        foreach ($rows as $row) {
            $record = $this->map_redirect_row((array) $row);
            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Map one qss_redirects row onto the canonical redirection record.
     *
     * @param array $row Table row
     * @return array|null Record, or null when the row is not a URL redirect
     */
    private function map_redirect_row(array $row): ?array {
        if (($row['action_type'] ?? 'url') !== 'url') {
            return null;
        }

        $source = trim((string) ($row['url'] ?? ''));
        $target = $this->extract_redirect_target($row['action_data'] ?? '');

        if ($source === '' || $target === '') {
            return null;
        }

        $code = (int) ($row['action_code'] ?? 301);
        if (!in_array($code, [301, 302, 303, 307, 308], true)) {
            $code = 301;
        }

        return [
            'object_type'   => 'redirection',
            'source_plugin' => $this->plugin_slug,
            'data'          => [],
            'extended'      => [
                'source_url' => $source,
                'target_url' => $target,
                'http_code'  => $code,
                'is_regex'   => !empty($row['regex']),
                'enabled'    => ($row['status'] ?? 'enabled') === 'enabled',
                'hits'       => (int) ($row['last_count'] ?? 0),
            ],
        ];
    }

    /**
     * `action_data` is a plain target for simple rules and a JSON/serialized
     * object ({url: …} or {url_from, url_notfrom}) for conditional ones.
     *
     * @param mixed $data Raw action_data
     * @return string Target URL or ''
     */
    private function extract_redirect_target($data): string {
        if (is_array($data)) {
            return (string) ($data['url'] ?? ($data['url_from'] ?? ''));
        }
        $data = trim((string) $data);
        if ($data === '') {
            return '';
        }
        if ($data[0] === '{' || $data[0] === '[') {
            $decoded = json_decode($data, true);
            if (is_array($decoded)) {
                return (string) ($decoded['url'] ?? ($decoded['url_from'] ?? ''));
            }
        }
        if (is_serialized($data)) {
            $decoded = Safe_Unserializer::to_array($data);
            return (string) ($decoded['url'] ?? ($decoded['url_from'] ?? ''));
        }
        return $data;
    }

    /**
     * {@inheritDoc}
     *
     * Squirrly's `{{token}}` syntax resolved to literals for a stored value.
     * Per-post tokens need a post; site tokens resolve anywhere. Unknown
     * tokens are stripped so nothing renders literally after import.
     */
    protected function convert_template_variables($value, ?int $post_id = null): string {
        // Foreign data first: booleans/arrays in the source plugin's options
        // must degrade to '' here, not fatal the migration (see abstract).
        $value = $this->stringify_template_value($value);

        if ($value === '' || strpos($value, '{{') === false) {
            return $value;
        }

        $replacements = [
            'sitename'    => get_bloginfo('name'),
            'sitedesc'    => get_bloginfo('description'),
            'sep'         => '-',
            'page'        => '',
            'keyword'     => '',
            'searchphrase' => '',
            'plural'      => '',
            'url'         => '',
        ];

        if ($post_id) {
            $post = get_post($post_id);
            if ($post) {
                $replacements['title']   = $post->post_title;
                $replacements['excerpt'] = \ThinkRank\Core\Seo_Text::trim_words(
                    $post->post_excerpt ?: \ThinkRank\Core\Seo_Text::trim_words(wp_strip_all_tags($post->post_content), 55),
                    55
                );
                $replacements['date'] = get_the_date('', $post);
                $replacements['name'] = get_the_author_meta('display_name', (int) $post->post_author);
                $replacements['url']  = (string) get_permalink($post);

                $categories = get_the_category($post_id);
                $replacements['category'] = !empty($categories) ? $categories[0]->name : '';
                $replacements['category_description'] = !empty($categories) ? (string) $categories[0]->description : '';

                $tags = get_the_tags($post_id);
                $replacements['tag'] = !empty($tags) ? $tags[0]->name : '';
            }
        }

        $value = (string) preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*\}\}/i',
            static function (array $m) use ($replacements): string {
                $token = strtolower($m[1]);
                return array_key_exists($token, $replacements) ? (string) $replacements[$token] : '';
            },
            $value
        );

        $value = (string) preg_replace('/\s{2,}/', ' ', $value);

        return trim($value);
    }

    /**
     * Squirrly per-post variables ThinkRank resolves per request (#886): kept
     * as tags rather than frozen into text. Mirrors convert_global_pattern().
     */
    private const POST_TOKENS = [
        'title'    => '%title%',
        'sitename' => '%sitename%',
        'sep'      => '%sep%',
        'excerpt'  => '%excerpt%',
        'date'     => '%date%',
        'name'     => '%author%',
        'category' => '%category%',
    ];

    /**
     * Squirrly per-term variables ThinkRank resolves on a term archive —
     * the ones convert_term_template() seeds with the term's own values.
     */
    private const TERM_TOKENS = [
        'term_title'           => '%term%',
        'title'                => '%term%',
        'category'             => '%term%',
        'tag'                  => '%term%',
        'category_description' => '%excerpt%',
        'excerpt'              => '%excerpt%',
        'sitename'             => '%sitename%',
        'sep'                  => '%sep%',
    ];

    /**
     * A per-post Squirrly value: mapped variables as ThinkRank tags, the rest literal.
     *
     * @param string $value   Raw Squirrly value
     * @param int    $post_id Post ID
     * @return string
     */
    private function convert_post_value(string $value, int $post_id): string {
        return $this->tokenize_object_template(
            $value,
            self::brace_token_patterns(self::POST_TOKENS),
            fn(string $rest): string => $this->convert_template_variables($rest, $post_id)
        );
    }

    /**
     * A per-term Squirrly value: mapped variables as ThinkRank tags, the rest literal.
     *
     * @param string        $value Raw Squirrly value
     * @param \WP_Term|null $term  The term, when it still exists
     * @return string
     */
    private function convert_term_value(string $value, ?\WP_Term $term): string {
        return $this->tokenize_object_template(
            $value,
            self::brace_token_patterns(self::TERM_TOKENS),
            fn(string $rest): string => $this->convert_term_template($rest, $term)
        );
    }

    /**
     * Resolve a term-level value: the generic converter only knows post
     * context, so {{term_title}}/{{title}}/{{category}}/{{tag}} are seeded
     * with the term name and {{category_description}} with its description
     * first. Without this a category title of "{{term_title}} archive" would
     * import as " archive" — a silent loss, not a literal token.
     *
     * @param string        $value Raw stored value
     * @param \WP_Term|null $term  The term, when it still exists
     * @return string Resolved value
     */
    private function convert_term_template(string $value, ?\WP_Term $term): string {
        if ($value === '' || strpos($value, '{{') === false) {
            return trim($value);
        }

        if ($term) {
            $seeded = [
                'term_title'           => $term->name,
                'title'                => $term->name,
                'category'             => $term->name,
                'tag'                  => $term->name,
                'category_description' => (string) $term->description,
                'excerpt'              => (string) $term->description,
            ];
            $value = (string) preg_replace_callback(
                '/\{\{\s*(term_title|title|category|tag|category_description|excerpt)\s*\}\}/i',
                static function (array $m) use ($seeded): string {
                    return $seeded[strtolower($m[1])] ?? '';
                },
                $value
            );
        }

        return $this->convert_template_variables($value);
    }

    // -------------------------------------------------------------------------
    // Settings helpers
    // -------------------------------------------------------------------------

    /**
     * Squirrly's per-context patterns onto ThinkRank's Site Identity keys, in
     * the identity renderer's %token% vocabulary.
     *
     * @param array $patterns sq_options.patterns
     * @return array Map of ThinkRank title-format key => converted template
     */
    private function extract_title_formats(array $patterns): array {
        $sources = [
            'homepage_title' => ['home', ''],
            'post_title'     => ['post', '%post_title%'],
            'page_title'     => ['page', '%page_title%'],
            'category_title' => ['category', '%category_title%'],
            'tag_title'      => ['tag', '%tag_title%'],
            'search_title'   => ['search', '%search_term%'],
            'archive_title'  => ['archive', '%archive_title%'],
            'author_title'   => ['profile', '%author_name%'],
        ];

        $formats = [];
        foreach ($sources as $tr_key => [$pattern_key, $context_token]) {
            $raw = (string) ($patterns[$pattern_key]['title'] ?? '');
            if ($raw === '') {
                continue;
            }
            $converted = $this->convert_identity_pattern($raw, $context_token);
            if ($converted !== '') {
                $formats[$tr_key] = $converted;
            }
        }

        return $formats;
    }

    /**
     * Convert a Squirrly pattern into ThinkRank's Site Identity token
     * vocabulary, preserving structure. Tokens ThinkRank cannot resolve are
     * stripped and a separator left dangling by that strip is dropped.
     *
     * @param string $template      Raw Squirrly pattern ({{token}} syntax)
     * @param string $context_token Token {{title}}/{{term_title}} stands for (may be '')
     * @return string ThinkRank Site Identity template
     */
    private function convert_identity_pattern(string $template, string $context_token): string {
        if ($template === '' || strpos($template, '{{') === false) {
            return trim($template);
        }

        $map = [
            'sitename'     => '%site_title%',
            'sitedesc'     => '%site_description%',
            'sep'          => '%sep%',
            'date'         => '%date%',
            'searchphrase' => '%search_term%',
            'name'         => '%author_name%',
            'category'     => '%category_title%',
            'tag'          => '%tag_title%',
        ];
        if ($context_token !== '') {
            $map['title']      = $context_token;
            $map['term_title'] = $context_token;
        }

        $template = (string) preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*\}\}/i',
            static function (array $m) use ($map): string {
                $token = strtolower($m[1]);
                return $map[$token] ?? '';
            },
            $template
        );

        $template = (string) preg_replace('/\s{2,}/', ' ', $template);
        $template = trim($template);
        $template = (string) preg_replace('/^(?:%sep%)\s*/', '', $template);
        $template = (string) preg_replace('/\s*(?:%sep%)$/', '', $template);

        return trim($template);
    }

    /**
     * Convert a Squirrly pattern into the Global SEO Pattern_Resolver
     * vocabulary (%title%/%sitename%/%sep%/%excerpt%).
     *
     * @param string $template Raw Squirrly pattern
     * @return string Converted template
     */
    private function convert_global_pattern(string $template): string {
        if ($template === '' || strpos($template, '{{') === false) {
            return trim($template);
        }

        $map = [
            'title'    => '%title%',
            'sitename' => '%sitename%',
            'sep'      => '%sep%',
            'excerpt'  => '%excerpt%',
            'date'     => '%date%',
            'name'     => '%author%',
            'category' => '%category%',
        ];

        $template = (string) preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*\}\}/i',
            static function (array $m) use ($map): string {
                return $map[strtolower($m[1])] ?? '';
            },
            $template
        );

        $template = (string) preg_replace('/\s+/', ' ', $template);

        return trim($template);
    }

    /**
     * Per-post-type title/description templates and robots in the shape
     * migrate_post_type_settings() consumes. Squirrly keys patterns by post
     * type slug; context keys (home, category, tax-*, …) are skipped and the
     * migrator drops any slug that isn't a registered post type.
     *
     * A public post type without a row of its own follows Squirrly's shared
     * `custom` pattern, so it gets that pattern's noindex / nofollow
     * (custom_robots_fallback()).
     *
     * @since 2.28.1 Applies the `custom` pattern's robots (#1915).
     *
     * @param array $patterns sq_options.patterns
     * @return array Map of post_type => {title_template, description_template, custom_robots, robots}
     */
    private function extract_post_type_settings(array $patterns): array {
        $settings = [];

        foreach ($patterns as $key => $pattern) {
            $key = (string) $key;
            // `archive-<type>` is that type's archive, not a post type
            // (extract_post_type_archive_noindex(), #1910).
            if (!is_array($pattern) || in_array($key, self::NON_POST_TYPE_PATTERNS, true) || strpos($key, 'tax-') === 0
                || strpos($key, 'archive-') === 0) {
                continue;
            }

            $pt_settings = [];

            $title = $this->convert_global_pattern((string) ($pattern['title'] ?? ''));
            if ($title !== '') {
                $pt_settings['title_template'] = $title;
            }

            $description = $this->convert_global_pattern((string) ($pattern['description'] ?? ''));
            if ($description !== '') {
                $pt_settings['description_template'] = $description;
            }

            $directives = [];
            foreach (['noindex', 'nofollow'] as $flag) {
                if (!empty($pattern[$flag])) {
                    $directives[] = $flag;
                }
            }
            if (!empty($directives)) {
                $pt_settings['custom_robots'] = true;
                $pt_settings['robots'] = $directives;
            }

            if (!empty($pt_settings)) {
                $settings[$key] = $pt_settings;
            }
        }

        $fallback = $this->custom_robots_fallback($patterns, ['noindex', 'nofollow']);
        if (!empty($fallback)) {
            foreach ((array) get_post_types(['public' => true], 'names') as $post_type) {
                $post_type = (string) $post_type;
                if (!isset($patterns[$post_type])) {
                    $settings[$post_type] = ['custom_robots' => true, 'robots' => $fallback];
                }
            }
        }

        return $settings;
    }

    /**
     * The robots directives Squirrly's shared `custom` pattern sets, among
     * $flags.
     *
     * Squirrly keeps a pattern row only for the types it ships with and the
     * ones the owner added in Automation. Every other post type and taxonomy
     * reads its robots from `custom` (SQ_Models_Domain_Post falls back to
     * `patterns['custom']` when the context has no row), so a `custom`
     * noindex hides them all in Squirrly (#1915).
     *
     * @since 2.28.1
     *
     * @param array    $patterns sq_options.patterns
     * @param string[] $flags    Directives to read
     * @return string[] The directives `custom` sets
     */
    private function custom_robots_fallback(array $patterns, array $flags): array {
        $custom = $patterns['custom'] ?? null;
        if (!is_array($custom)) {
            return [];
        }

        return array_values(array_filter($flags, static function (string $flag) use ($custom): bool {
            return !empty($custom[$flag]);
        }));
    }

    /**
     * Taxonomy-wide noindex and nofollow from the taxonomy patterns
     * (`category`, `tag`, `tax-<taxonomy>`), in the
     * `taxonomy_settings[<taxonomy>]` shape migrate_archive_noindex() writes
     * to the taxonomy's Content Type Matrix row (#1872, #1914).
     *
     * A public taxonomy without a row of its own (`tax-<taxonomy>`, or
     * `category` / `tag` for the built-ins) follows the shared `custom`
     * pattern, so it gets that pattern's noindex and nofollow (#1915).
     *
     * @since 2.28.0
     * @since 2.28.1 Carries the pattern's nofollow, and applies the `custom`
     *               pattern's robots.
     *
     * @param array $patterns sq_options.patterns
     * @return array taxonomy => {noindex?: true, nofollow?: true}
     */
    private function extract_taxonomy_noindex(array $patterns): array {
        $settings = [];

        foreach ($patterns as $key => $pattern) {
            $key = (string) $key;
            if ($key === 'category') {
                $taxonomy = 'category';
            } elseif ($key === 'tag') {
                $taxonomy = 'post_tag';
            } elseif (strpos($key, 'tax-') === 0) {
                $taxonomy = substr($key, 4);
            } else {
                continue;
            }

            if ($taxonomy === '' || !is_array($pattern)) {
                continue;
            }
            foreach (['noindex', 'nofollow'] as $flag) {
                if (!empty($pattern[$flag])) {
                    $settings[$taxonomy][$flag] = true;
                }
            }
        }

        $fallback = $this->custom_robots_fallback($patterns, ['noindex', 'nofollow']);
        if (!empty($fallback)) {
            $own_rows = ['category' => 'category', 'post_tag' => 'tag'];
            foreach ((array) get_taxonomies(['public' => true], 'names') as $taxonomy) {
                $taxonomy = (string) $taxonomy;
                if (isset($patterns['tax-' . $taxonomy]) || (isset($own_rows[$taxonomy]) && isset($patterns[$own_rows[$taxonomy]]))) {
                    continue;
                }
                $settings[$taxonomy] = array_fill_keys($fallback, true);
            }
        }

        return $settings;
    }

    /**
     * Post type archive noindex, in the
     * `post_type_archive_settings[<type>].noindex` shape
     * migrate_archive_noindex() writes to the type's archive-only noindex
     * (#1910).
     *
     * Squirrly reads a post type archive's robots from its `archive-<type>`
     * pattern and, for a type with none, from the `archive` pattern
     * (SQ_Models_Domain_Post::getSq()). Every type with an archive here is
     * read, and an `archive-<type>` pattern for a type that is not, so the
     * import can list it as not carried.
     *
     * @since 2.28.1
     *
     * @param array $patterns sq_options.patterns
     * @return array post_type => {noindex: true}
     */
    private function extract_post_type_archive_noindex(array $patterns): array {
        $types = [];
        // Every custom type with an archive, including one served by a page
        // (the Shop): the import reports what it cannot carry.
        foreach (get_post_types(['public' => true, '_builtin' => false], 'objects') as $object) {
            if (is_object($object) && empty($object->_builtin) && !empty($object->has_archive)) {
                $types[(string) $object->name] = true;
            }
        }
        foreach (array_keys($patterns) as $key) {
            $key = (string) $key;
            if (strpos($key, 'archive-') === 0 && strlen($key) > 8) {
                $types[substr($key, 8)] = true;
            }
        }

        $settings = [];
        foreach (array_keys($types) as $post_type) {
            $pattern = $patterns["archive-{$post_type}"] ?? ($patterns['archive'] ?? null);
            if (is_array($pattern) && !empty($pattern['noindex'])) {
                $settings[$post_type] = ['noindex' => true];
            }
        }

        return $settings;
    }

    /**
     * Author archive behaviour from the `profile` pattern. The noindex flag
     * travels in data.noindex_archives.
     *
     * @param array $patterns sq_options.patterns
     * @return array Author archive settings
     */
    private function extract_author_archives(array $patterns): array {
        $profile = is_array($patterns['profile'] ?? null) ? $patterns['profile'] : [];
        if (empty($profile)) {
            return [];
        }

        return [
            'enabled'     => empty($profile['noindex']),
            'title'       => $this->convert_identity_pattern((string) ($profile['title'] ?? ''), '%author_name%'),
            'description' => $this->convert_identity_pattern((string) ($profile['description'] ?? ''), '%author_name%'),
        ];
    }

    /**
     * Knowledge Graph entity from sq_jsonld_type + the matching sq_jsonld block.
     *
     * @param array $opts         Decoded sq_options
     * @param array $organization sq_jsonld.Organization
     * @param array $person       sq_jsonld.Person
     * @return array{type: string, name: string}
     */
    private function extract_knowledge_graph(array $opts, array $organization, array $person): array {
        $type = strtolower((string) ($opts['sq_jsonld_type'] ?? 'Organization'));
        if ($type === 'person') {
            $name = $this->convert_template_variables((string) ($person['name'] ?? ''));
            return $name === '' ? ['type' => '', 'name' => ''] : ['type' => 'person', 'name' => $name];
        }

        $name = $this->convert_template_variables((string) ($organization['name'] ?? ''));
        if ($name === '') {
            return ['type' => '', 'name' => ''];
        }

        // Any local-business subtype is still an organization for the graph.
        return ['type' => 'organization', 'name' => $name];
    }

    /**
     * Local SEO in the canonical shape migrate_settings() reads, only when
     * Squirrly's Local SEO JSON-LD is switched on. The NAP lives in the
     * Organization block; hours and price range in sq_jsonld_local.
     *
     * @param array $opts         Decoded sq_options
     * @param array $organization sq_jsonld.Organization
     * @return array Canonical local_seo payload, or [] when off
     */
    private function extract_local_seo(array $opts, array $organization): array {
        if (empty($opts['sq_auto_jsonld_local'])) {
            return [];
        }

        $local = is_array($opts['sq_jsonld_local'] ?? null) ? $opts['sq_jsonld_local'] : [];
        $address = is_array($organization['address'] ?? null) ? $organization['address'] : [];
        $geo = is_array($organization['place']['geo'] ?? null) ? $organization['place']['geo'] : [];

        $type = (string) ($opts['sq_jsonld_type'] ?? '');
        if ($type === '' || in_array(strtolower($type), ['organization', 'person'], true)) {
            $type = 'LocalBusiness';
        }

        $address_out = array_filter([
            'street'      => (string) ($address['streetAddress'] ?? ''),
            'city'        => (string) ($address['addressLocality'] ?? ''),
            'state'       => (string) ($address['addressRegion'] ?? ''),
            'postal_code' => (string) ($address['postalCode'] ?? ''),
            'country'     => (string) ($address['addressCountry'] ?? ''),
        ]);

        $geo_out = [];
        if (($geo['latitude'] ?? '') !== '' && ($geo['longitude'] ?? '') !== '') {
            $geo_out = [
                'latitude'  => (string) $geo['latitude'],
                'longitude' => (string) $geo['longitude'],
            ];
        }

        return [
            'business_type' => $type,
            'business_name' => $this->convert_template_variables((string) ($organization['name'] ?? '')),
            'phone'         => (string) ($organization['contactPoint']['telephone'] ?? ''),
            'address'       => $address_out,
            'geo'           => $geo_out,
            'price_range'   => (string) ($local['priceRange'] ?? ''),
            'opening_hours' => $this->extract_opening_hours($local),
        ];
    }

    /**
     * sq_jsonld_local.openingHoursSpecification ({dayOfWeek, opens, closes}
     * rows) onto ThinkRank's lowercase-day map. Every row for a day is kept as
     * one of its ranges, so a split day survives the import (#1119). Days
     * without both times are skipped rather than written as closed: Squirrly
     * leaves them blank by default, which says nothing about the business.
     *
     * @param array $local sq_jsonld_local
     * @return array Map of day => {open, close, closed}
     */
    private function extract_opening_hours(array $local): array {
        $spec = $local['openingHoursSpecification'] ?? [];
        if (!is_array($spec)) {
            return [];
        }

        $valid_days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $result = [];

        foreach ($spec as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $day = strtolower((string) ($entry['dayOfWeek'] ?? ''));
            $opens = trim((string) ($entry['opens'] ?? ''));
            $closes = trim((string) ($entry['closes'] ?? ''));
            if (!in_array($day, $valid_days, true) || $opens === '' || $closes === '') {
                continue;
            }
            $result[$day]['slots'][] = [
                'open'  => $opens,
                'close' => $closes,
            ];
        }

        return array_map([\ThinkRank\SEO\Business_Hours::class, 'sanitize_day'], $result);
    }

    /**
     * Sitemap keys onto the flat canonical `sitemap_settings` shape.
     * `sq_sitemap` maps `sitemap-<type>` => [filename, enabled].
     *
     * @param array $opts Decoded sq_options
     * @return array Canonical sitemap_settings payload
     */
    private function normalize_sitemap(array $opts): array {
        if (!array_key_exists('sq_auto_sitemap', $opts) && !array_key_exists('sq_sitemap', $opts)) {
            return ['has_data' => false];
        }

        $files = is_array($opts['sq_sitemap'] ?? null) ? $opts['sq_sitemap'] : [];
        $show = is_array($opts['sq_sitemap_show'] ?? null) ? $opts['sq_sitemap_show'] : [];

        $included = static function (string $key) use ($files): bool {
            $entry = $files[$key] ?? null;
            return is_array($entry) && !empty($entry[1]);
        };

        $result = [
            'enabled'            => !empty($opts['sq_auto_sitemap']),
            'include_images'     => !empty($show['images']),
            'include_posts'      => $included('sitemap-post'),
            'include_pages'      => $included('sitemap-page'),
            'include_categories' => $included('sitemap-category'),
            'include_tags'       => $included('sitemap-post_tag'),
            'ping_search_engines' => !empty($opts['sq_sitemap_ping']),
            'has_data'           => true,
        ];

        $per_page = (int) ($opts['sq_sitemap_perpage'] ?? 0);
        if ($per_page > 0) {
            $result['links_per_sitemap'] = $per_page;
        }

        return $result;
    }

    /**
     * The sitemap file names Squirrly published (#1756).
     *
     * `sq_sitemap` maps `sitemap-<type>` => [filename, state], where a state of
     * 1 or 2 means the file is served. Crawlers keep asking for those names
     * after a migration, so the migrator redirects them to ThinkRank's sitemap.
     * Nothing is returned while Squirrly's sitemap was off: it served none.
     *
     * @since 2.26.2
     * @param array $opts Decoded sq_options
     * @return string[] Basenames such as `sitemap-posts.xml`
     */
    private function extract_sitemap_files(array $opts): array {
        return array_values(array_unique(array_values($this->served_sitemaps($opts))));
    }

    /**
     * The `sq_feed` values Squirrly answered on plain permalinks (#1756).
     *
     * Without pretty permalinks Squirrly links each sitemap as
     * `?sq_feed=<key>`, the `sq_sitemap` key and not the file name:
     * `?sq_feed=sitemap-post` for the sitemap it otherwise publishes as
     * `sitemap-posts.xml`. The two differ for posts, pages, categories, tags
     * and archives, so the keys are carried beside the file names.
     *
     * @since 2.26.2
     * @param array $opts Decoded sq_options
     * @return string[] Keys such as `sitemap-post`
     */
    private function extract_sitemap_feeds(array $opts): array {
        return array_keys($this->served_sitemaps($opts));
    }

    /**
     * The sitemaps Squirrly served, as `sq_sitemap` key => file name.
     *
     * @since 2.26.2
     * @param array $opts Decoded sq_options
     * @return array<string, string>
     */
    private function served_sitemaps(array $opts): array {
        if (empty($opts['sq_auto_sitemap']) || !is_array($opts['sq_sitemap'] ?? null)) {
            return [];
        }

        $served = [];
        foreach ($opts['sq_sitemap'] as $key => $entry) {
            if (!is_array($entry) || !in_array((int) ($entry[1] ?? 0), [1, 2], true)) {
                continue;
            }
            $key = (string) $key;
            $name = basename(trim((string) ($entry[0] ?? '')));
            if (preg_match('/^[A-Za-z0-9_-]+\.xml$/', $name) && preg_match('/^[A-Za-z0-9_-]+$/', $key)) {
                $served[$key] = $name;
            }
        }

        return $served;
    }

    /**
     * The robots.txt rules Squirrly served, as ThinkRank's robots.txt body.
     *
     * Squirrly writes its own rules only while its robots.txt feature is on,
     * from `sq_robots_permission`, falling back to its built-in rules when that
     * list is empty. It keeps admin-ajax.php open after a saved /wp-admin/
     * block. Its `Sitemap:` lines are left out: ThinkRank adds its own.
     * Mirrors SQ_Models_Services_Robots (Squirrly SEO 14.2).
     *
     * @since 2.26.2
     * @param array $opts Decoded sq_options
     * @return array{content?: string} Empty when Squirrly did not serve robots.txt
     */
    private function extract_robots_txt(array $opts): array {
        if (empty($opts['sq_auto_robots'])) {
            return [];
        }

        $lines = array_values(array_filter(
            (array) ($opts['sq_robots_permission'] ?? []),
            static function ($line): bool {
                return is_string($line) && trim($line) !== '';
            }
        ));

        if (empty($lines)) {
            $lines = [
                'User-agent: *',
                'Disallow: */trackback/',
                'Disallow: */xmlrpc.php',
                'Disallow: /wp-*.php',
                'Disallow: /cgi-bin/',
                'Disallow: /wp-admin/',
                'Allow: /wp-admin/admin-ajax.php',
                'Allow: */wp-content/uploads/',
            ];
        } else {
            $has_ajax = false;
            foreach ($lines as $line) {
                if (stripos($line, 'admin-ajax.php') !== false) {
                    $has_ajax = true;
                    break;
                }
            }
            if (!$has_ajax) {
                $with_ajax = [];
                foreach ($lines as $line) {
                    $with_ajax[] = $line;
                    if (preg_match('#^\s*Disallow:\s*/wp-admin/?\s*$#i', $line)) {
                        $with_ajax[] = 'Allow: /wp-admin/admin-ajax.php';
                    }
                }
                $lines = $with_ajax;
            }
        }

        $lines = array_values(array_filter(
            array_map('trim', $lines),
            static function (string $line): bool {
                return stripos($line, 'Sitemap:') !== 0;
            }
        ));

        return empty($lines) ? [] : ['content' => implode("\n", $lines)];
    }

    /**
     * Squirrly's external link rewriting, in ThinkRank's External Links shape.
     *
     * Squirrly adds nofollow / target="_blank" to external links only while its
     * link feature (`sq_auto_links`) is on, skipping the domains listed in
     * `sq_external_exception`.
     *
     * @since 2.26.2
     * @param array $opts Decoded sq_options
     * @return array Empty when Squirrly changed no external links
     */
    private function extract_external_links(array $opts): array {
        if (empty($opts['sq_auto_links'])) {
            return [];
        }

        $nofollow = !empty($opts['sq_external_nofollow']);
        $new_tab = !empty($opts['sq_external_blank']);
        if (!$nofollow && !$new_tab) {
            return [];
        }

        $exceptions = array_values(array_filter(
            array_map(
                static function ($entry): string {
                    return is_string($entry) ? trim($entry) : '';
                },
                (array) ($opts['sq_external_exception'] ?? [])
            ),
            'strlen'
        ));

        return [
            'nofollow_external'        => $nofollow,
            'open_external_in_new_tab' => $new_tab,
            'exceptions'               => $exceptions,
        ];
    }

    /**
     * Where Squirrly sent visitors who hit a missing URL.
     *
     * Squirrly's "Redirect broken URLs" (`sq_auto_redirects`) sends a 404 to
     * `404_url_redirect`. ThinkRank has no setting for it, so the migrator
     * reports it rather than let it stop silently.
     *
     * Both of those are on out of the box, with the home page as the target,
     * yet Squirrly redirects nothing then (#1839). A missing URL is sent on
     * only when the 404 pattern's own Redirects switch is on (`scope` "all"),
     * or, for the address of a trashed post, when its post type's switch is
     * on (`scope` "trashed"). From 14.2.14 a home page target redirects
     * neither, because Google reads it as a soft 404.
     *
     * @since 2.26.2
     * @param array $opts Decoded sq_options
     * @return array{target?: string, scope?: string} Empty when Squirrly redirected nothing
     */
    private function extract_not_found_redirect(array $opts): array {
        if (empty($opts['sq_auto_redirects'])) {
            return [];
        }

        $target = trim((string) ($opts['404_url_redirect'] ?? ''));
        if ($target === '') {
            return [];
        }

        if ($this->is_squirrly_home_url($target) && $this->squirrly_skips_home_redirect($opts)) {
            return [];
        }

        $patterns = is_array($opts['patterns'] ?? null) ? $opts['patterns'] : [];
        if (!empty($patterns['404']['do_redirects'])) {
            return ['target' => $target, 'scope' => 'all'];
        }

        // Pattern keys that are not post types: their switch never applies
        // to a trashed post's URL.
        $not_post_types = ['home', 'category', 'tag', 'shop', 'profile', 'archive', 'search', '404'];
        foreach ($patterns as $key => $pattern) {
            $key = (string) $key;
            if (in_array($key, $not_post_types, true) || strpos($key, 'tax-') === 0) {
                continue;
            }
            if (is_array($pattern) && !empty($pattern['do_redirects'])) {
                return ['target' => $target, 'scope' => 'trashed'];
            }
        }

        return [];
    }

    /**
     * Whether a URL is the site's home page, the way Squirrly's
     * `isHomeUrl()` compares them: host without `www.`, path without
     * slashes, any scheme.
     *
     * @since 2.28.0
     * @param string $url URL to test
     * @return bool
     */
    private function is_squirrly_home_url(string $url): bool {
        $normalize = static function (string $value): string {
            $host = preg_replace('/^www\./i', '', strtolower((string) wp_parse_url($value, PHP_URL_HOST)));
            $path = trim((string) wp_parse_url($value, PHP_URL_PATH), '/');

            return $host . '/' . $path;
        };

        return $normalize($url) === $normalize(home_url());
    }

    /**
     * Whether this Squirrly shows the 404 page instead of redirecting to a
     * home page target, which it does from 14.2.14.
     *
     * The running plugin's SQ_VERSION wins over the version Squirrly last
     * stored in its options. An unknown version is taken as current.
     *
     * @since 2.28.0
     * @param array $opts Decoded sq_options
     * @return bool
     */
    private function squirrly_skips_home_redirect(array $opts): bool {
        $version = defined('SQ_VERSION') ? (string) constant('SQ_VERSION') : (string) ($opts['sq_version'] ?? '');

        return $version === '' || version_compare($version, '14.2.14', '>=');
    }

    /**
     * Advanced Pack redirect rules that are not URL redirects.
     *
     * `error` (serve a 404) and `pass` rules have no ThinkRank equivalent, so
     * the export skips them. The count lets the migration say so.
     *
     * @since 2.26.2
     * @return int
     */
    private function count_skipped_redirects(): int {
        if (!$this->table_exists(self::REDIRECTS_TABLE)) {
            return 0;
        }

        global $wpdb;

        $table = $wpdb->prefix . self::REDIRECTS_TABLE;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal.
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE action_type <> 'url'");
    }

    // -------------------------------------------------------------------------
    // Row helpers
    // -------------------------------------------------------------------------

    /**
     * Classify one qss row by its serialized `post` column.
     *
     * Both columns are read leniently (#1758): Squirrly has written rows
     * slashed after serialization and rows whose declared string lengths
     * are wrong, and a strict parse dropped them without a word. A row from
     * an older Squirrly also carries post ID 0 and no post type; the post is
     * then taken from the `post_id` Squirrly kept in `seo`, or from the
     * row's URL.
     *
     * `readable` is false when a column holds data that still does not
     * parse, or when such an old row names no post this site has, so the
     * row can be counted instead of skipped silently.
     *
     * @param array $row Table row (URL, post, seo)
     * @return array{kind: string, object_id: int, post_type: string, taxonomy: string, seo: array, readable: bool}
     */
    private function classify_row(array $row): array {
        $post_raw = (string) ($row['post'] ?? '');
        $seo_raw = (string) ($row['seo'] ?? '');
        $post = Safe_Unserializer::to_array_lenient($post_raw);
        $seo = Safe_Unserializer::to_array_lenient($seo_raw);

        $readable = ($post_raw === '' || $post !== []) && ($seo_raw === '' || $seo !== []);

        $id = (int) ($post['ID'] ?? 0);
        $post_type = (string) ($post['post_type'] ?? '');
        $term_id = (int) ($post['term_id'] ?? 0);
        $taxonomy = (string) ($post['taxonomy'] ?? '');

        if (self::is_legacy_post_column($post)) {
            $id = $this->resolve_legacy_post_id($seo, (string) ($row['URL'] ?? ''));
            if ($id > 0) {
                $post_type = (string) get_post_type($id);
            } else {
                $readable = false;
            }
        }

        $kind = 'other';
        $object_id = 0;

        if ($term_id > 0 && $taxonomy !== '') {
            $kind = 'term';
            $object_id = $term_id;
        } elseif ($post_type === 'profile' && $id > 0) {
            $kind = 'user';
            $object_id = $id;
        } elseif ($post_type === 'home') {
            $kind = 'home';
        } elseif ($id > 0) {
            $kind = 'post';
            $object_id = $id;
        }

        return [
            'kind'      => $kind,
            'object_id' => $object_id,
            'post_type' => $post_type,
            'taxonomy'  => $taxonomy,
            'seo'       => $seo,
            'readable'  => $readable,
        ];
    }

    /**
     * Whether a parsed `post` column is an older Squirrly's: ID 0, no post
     * type and no term, so the row is tied to its post through `seo` or URL.
     *
     * @since 2.25.1
     *
     * @param array $post Parsed `post` column
     * @return bool
     */
    private static function is_legacy_post_column(array $post): bool {
        return $post !== []
            && (int) ($post['ID'] ?? 0) === 0
            && (string) ($post['post_type'] ?? '') === ''
            && (int) ($post['term_id'] ?? 0) === 0;
    }

    /**
     * The post an older qss row belongs to, when its `post` column says ID 0.
     *
     * @since 2.25.1
     *
     * @param array  $seo Parsed seo array
     * @param string $url The row's URL column
     * @return int Post id, or 0 when neither names a post on this site.
     */
    private function resolve_legacy_post_id(array $seo, string $url): int {
        $id = (int) ($seo['post_id'] ?? 0);
        if ($id > 0 && get_post($id) !== null) {
            return $id;
        }

        return $url !== '' ? (int) url_to_postid($url) : 0;
    }

    /**
     * qss rows that cannot be read or tied to anything, so the migration can
     * say how many it left behind. Their ids are logged under WP_DEBUG.
     *
     * Walks the table in pages by id, since it reads the `seo` column too.
     *
     * @since 2.25.1
     *
     * @return int
     */
    private function count_unreadable_rows(): int {
        if (!$this->table_exists()) {
            return 0;
        }

        global $wpdb;

        $table = $wpdb->prefix . self::TABLE;
        $unreadable = [];
        $last_id = 0;

        do {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
                    "SELECT id, URL, post, seo FROM {$table} WHERE blog_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
                    get_current_blog_id(),
                    $last_id,
                    500
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            $fetched = count($rows);

            foreach ($rows as $row) {
                $last_id = (int) $row['id'];
                if (!$this->classify_row($row)['readable']) {
                    $unreadable[] = $last_id;
                }
            }
        } while ($fetched === 500);

        if ($unreadable !== [] && defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic only, WP_DEBUG-gated.
            error_log('[ThinkRank] Squirrly import: qss rows that could not be read: ' . implode(', ', $unreadable));
        }

        return count($unreadable);
    }

    /**
     * A string field from the seo array, as text; Squirrly stores NULL for
     * anything never set.
     *
     * Squirrly stores its values already escaped for HTML: clearTitle() and
     * clearDescription() run ent2ncr() and esc_html(), so `Lion's Mane |
     * Brand` is saved as `Lion&#039;s Mane &#124; Brand`. Its own read API
     * (SQ_Models_Api_Seo::decodeForRead()) decodes every stored field before
     * handing it out. ThinkRank stores text and escapes on output, so the
     * value is decoded the same way here; kept escaped, the editor showed the
     * entities and counted each one as several characters (#1772).
     *
     * @since 2.25.1 Decodes HTML entities.
     *
     * @param array  $seo Parsed seo array
     * @param string $key Field
     * @return string
     */
    private function seo_string(array $seo, string $key): string {
        $value = $seo[$key] ?? '';
        if (is_array($value) || is_object($value)) {
            return '';
        }
        return trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * A 0/1 flag from the seo array.
     *
     * @param array  $seo Parsed seo array
     * @param string $key Field
     * @return int
     */
    private function seo_flag(array $seo, string $key): int {
        return !empty($seo[$key]) ? 1 : 0;
    }

    /**
     * One of Squirrly's per-object robots switches (`noindex`, `nofollow`):
     * 1 when on, '' when off.
     *
     * Squirrly reads an off switch as no decision: SQ_Models_Domain_Post
     * fills every empty value from the object's pattern (its post type's or
     * taxonomy's row, else `custom`), so a post with only nofollow on still
     * renders its post type's noindex. A 0 here would be imported as an
     * explicit `noindex: false` beside the nofollow and make the post
     * indexable (#1907); the migrator skips ''.
     *
     * @since 2.28.1
     *
     * @param array  $seo Parsed seo array
     * @param string $key Field
     * @return int|string
     */
    private function robots_flag(array $seo, string $key) {
        return !empty($seo[$key]) ? 1 : '';
    }

    /**
     * Comma-separated keywords => trimmed, de-duplicated list.
     *
     * @param string $raw Raw keywords string
     * @return string[]
     */
    private function split_keywords(string $raw): array {
        if ($raw === '') {
            return [];
        }
        $keywords = array_map('trim', explode(',', $raw));
        $keywords = array_filter($keywords, static fn($keyword) => $keyword !== '');
        return array_values(array_unique($keywords));
    }

    /**
     * Advanced robots directives from the seo `robots` field, which may be an
     * array of directive names or a comma-separated string.
     *
     * @param array $seo Parsed seo array
     * @return array{noarchive: int, noimageindex: int, nosnippet: int}
     */
    private function extract_robots(array $seo): array {
        $raw = $seo['robots'] ?? null;
        $directives = [];
        if (is_array($raw)) {
            $directives = array_map('strval', $raw);
        } elseif (is_string($raw) && $raw !== '') {
            $directives = array_map('trim', explode(',', $raw));
        }
        $directives = array_map('strtolower', $directives);

        return [
            'noarchive'    => in_array('noarchive', $directives, true) ? 1 : 0,
            'noimageindex' => in_array('noimageindex', $directives, true) ? 1 : 0,
            'nosnippet'    => in_array('nosnippet', $directives, true) ? 1 : 0,
        ];
    }

    /**
     * Squirrly `jsonld_types` (array of slugs, or one slug) => ThinkRank type.
     * The first slug with a ThinkRank equivalent wins; `website` on a post is
     * Squirrly's default rather than a choice, so it only counts when nothing
     * else is set.
     *
     * @param mixed $types Raw jsonld_types
     * @return string ThinkRank schema type or ''
     */
    private function map_schema_type($types): string {
        if (is_string($types)) {
            $types = [$types];
        }
        if (!is_array($types)) {
            return '';
        }

        $fallback = '';
        foreach ($types as $type) {
            $key = strtolower(trim((string) $type));
            if ($key === '' || !isset(self::SCHEMA_TYPE_MAP[$key])) {
                continue;
            }
            if ($key === 'website') {
                $fallback = self::SCHEMA_TYPE_MAP[$key];
                continue;
            }
            return self::SCHEMA_TYPE_MAP[$key];
        }

        return $fallback;
    }

    // -------------------------------------------------------------------------
    // Storage helpers
    // -------------------------------------------------------------------------

    /**
     * Decoded `sq_options`. Squirrly stores it as a JSON string; older
     * versions used a serialized array.
     *
     * @return array
     */
    private function get_options(): array {
        if ($this->options_cache !== null) {
            return $this->options_cache;
        }

        $raw = get_option('sq_options', []);
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $decoded = is_serialized($raw) ? Safe_Unserializer::to_array($raw) : [];
            }
            $raw = $decoded;
        }

        $this->options_cache = is_array($raw) ? $raw : [];

        return $this->options_cache;
    }

    /**
     * Whether a Squirrly table exists.
     *
     * @param string $suffix Table suffix without prefix
     * @return bool
     */
    private function table_exists(string $suffix = self::TABLE): bool {
        global $wpdb;

        $table = $wpdb->prefix . $suffix;

        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    }

    /**
     * Total qss rows for this blog.
     *
     * @return int
     */
    private function count_rows(): int {
        global $wpdb;

        $table = $wpdb->prefix . self::TABLE;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE blog_id = %d", get_current_blog_id()));
    }

    /**
     * Advanced Pack redirect rows that are URL redirects.
     *
     * @return int
     */
    private function count_redirects(): int {
        if (!$this->table_exists(self::REDIRECTS_TABLE)) {
            return 0;
        }

        global $wpdb;

        $table = $wpdb->prefix . self::REDIRECTS_TABLE;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal.
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE action_type = 'url'");
    }

    /**
     * Row counts per kind (post/term/user/home), from the `post` column only.
     *
     * `post` counts posts, not rows: the stale rows a post may carry
     * (#1755) are never exported, so they are not promised either.
     *
     * @return array
     */
    private function get_kind_counts(): array {
        if ($this->kind_counts === null) {
            $this->scan_rows();
        }

        return $this->kind_counts;
    }

    /**
     * Post id => id of the one qss row Squirrly reads for that post.
     *
     * @since 2.25.1
     *
     * @return array<int, int>
     */
    private function get_current_row_ids(): array {
        if ($this->current_row_ids === null) {
            $this->scan_rows();
        }

        return $this->current_row_ids;
    }

    /**
     * Walk the table's key columns once, filling the kind counts and the
     * current row of every post.
     *
     * @since 2.25.1
     *
     * @return void
     */
    private function scan_rows(): void {
        $counts = ['post' => 0, 'term' => 0, 'user' => 0, 'home' => 0, 'other' => 0];
        $rows = [];

        if ($this->table_exists()) {
            global $wpdb;

            $table = $wpdb->prefix . self::TABLE;
            $rows = $wpdb->get_results(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
                $wpdb->prepare("SELECT id, URL, url_hash, post, date_time FROM {$table} WHERE blog_id = %d", get_current_blog_id()),
                ARRAY_A
            );
            $rows = $this->with_legacy_seo(is_array($rows) ? $rows : []);

            foreach ($rows as $row) {
                $kind = $this->classify_row($row + ['seo' => ''])['kind'];
                if ($kind !== 'post') {
                    $counts[$kind]++;
                }
            }
        }

        $this->current_row_ids = $this->pick_current_rows($rows);
        $counts['post'] = count($this->current_row_ids);
        $this->kind_counts = $counts;
    }

    /**
     * The rows, with the `seo` column added to those from an older Squirrly.
     *
     * The scan reads only the key columns. An older row says post ID 0 and
     * is tied to its post through the `post_id` in `seo`, or else its URL
     * (#1758), and the export resolves it that way. The pick below has to
     * resolve it the same way, or the row is never the post's current row
     * and the export skips it. Only those rows' `seo` is read, in chunks.
     *
     * @since 2.25.1
     *
     * @param array[] $rows Rows with id and post.
     * @return array[]
     */
    private function with_legacy_seo(array $rows): array {
        $legacy = [];
        foreach ($rows as $index => $row) {
            if (self::is_legacy_post_column(Safe_Unserializer::to_array_lenient((string) ($row['post'] ?? '')))) {
                $legacy[(int) ($row['id'] ?? 0)] = $index;
            }
        }

        if ($legacy === []) {
            return $rows;
        }

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        foreach (array_chunk(array_keys($legacy), 500) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $found = $wpdb->get_results(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is $wpdb->prefix plus a literal; the id list is one %d placeholder per id.
                    "SELECT id, seo FROM {$table} WHERE id IN ({$placeholders})",
                    ...$ids
                ),
                ARRAY_A
            );

            foreach (is_array($found) ? $found : [] as $hit) {
                $index = $legacy[(int) $hit['id']] ?? null;
                if ($index !== null) {
                    $rows[$index]['seo'] = (string) $hit['seo'];
                }
            }
        }

        return $rows;
    }

    /**
     * Pick, for every post, the qss row Squirrly itself reads.
     *
     * Squirrly 14 keys a post's row by md5 of its ID (md5 of post type plus
     * ID for a custom post type) and rewrites the row's URL when the
     * permalink changes, so a post normally has one row. Older versions
     * keyed rows by URL, so a post whose slug changed, or a restored backup,
     * can leave several rows with the same ID, some carrying another page's
     * URL. Squirrly only ever shows the row under the post's current key;
     * importing all of them let the last one by id win (#1755).
     *
     * The row under Squirrly's current key wins. Without one, the row whose
     * URL is the post's current permalink wins, and failing that the most
     * recently saved row. A static front page's row is stored as `home`;
     * it takes part here so a stale `post` row carrying the front page's ID
     * loses to it, though it is exported as the homepage, not as the post.
     *
     * @since 2.25.1
     *
     * @param array[] $rows Rows with id, URL, url_hash, post and date_time.
     * @return array<int, int> Post id => row id, for posts whose winning row is a `post` row.
     */
    private function pick_current_rows(array $rows): array {
        $candidates = [];

        foreach ($rows as $row) {
            // Read the row the way the export does (#1758): leniently, and
            // with an older row tied to its post, or the export skips it.
            $parsed = $this->classify_row($row + ['seo' => '']);
            $kind = $parsed['kind'];
            $id = $kind === 'post'
                ? $parsed['object_id']
                : (int) (Safe_Unserializer::to_array_lenient((string) ($row['post'] ?? ''))['ID'] ?? 0);

            if ($id <= 0 || ($kind !== 'post' && $kind !== 'home')) {
                continue;
            }

            $candidates[$id][] = [
                'row_id'    => (int) ($row['id'] ?? 0),
                'kind'      => $kind,
                'url'       => (string) ($row['URL'] ?? ''),
                'url_hash'  => strtolower((string) ($row['url_hash'] ?? '')),
                'date_time' => (string) ($row['date_time'] ?? ''),
            ];
        }

        $current = [];

        foreach ($candidates as $post_id => $post_rows) {
            $winner = $post_rows[0];

            if (count($post_rows) > 1) {
                $post_type = (string) get_post_type($post_id);
                $keys = [md5((string) $post_id), md5($post_type . $post_id)];
                $paths = [$this->url_path((string) get_permalink($post_id))];
                if ((int) get_option('page_on_front') === $post_id) {
                    $paths[] = $this->url_path(home_url('/'));
                }

                $best = null;
                foreach ($post_rows as $candidate) {
                    $rank = [
                        in_array($candidate['url_hash'], $keys, true) ? 1 : 0,
                        in_array($this->url_path($candidate['url']), $paths, true) ? 1 : 0,
                        $candidate['date_time'],
                        $candidate['row_id'],
                    ];
                    if ($best === null || $rank > $best) {
                        $best = $rank;
                        $winner = $candidate;
                    }
                }
            }

            if ($winner['kind'] === 'post') {
                $current[$post_id] = $winner['row_id'];
            }
        }

        return $current;
    }

    /**
     * A URL reduced to the part that names the page: its path, without the
     * trailing slash, plus its query (plain permalinks are `?page_id=2`).
     * The host is dropped so a row saved before a domain move still matches.
     *
     * @since 2.25.1
     *
     * @param string $url URL
     * @return string
     */
    private function url_path(string $url): string {
        if ($url === '') {
            return '';
        }

        $path = '/' . trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);

        return strtolower($query !== '' ? $path . '?' . $query : $path);
    }

    /**
     * One page of qss rows, in id order. Sets last_page_row_count so
     * export_chunk() paginates on rows fetched, not records emitted (a page
     * of term rows yields no post records but is not the end).
     *
     * @param int $page Page number (1-indexed)
     * @return array Rows
     */
    private function get_rows_page(int $page): array {
        if (!$this->table_exists()) {
            $this->last_page_row_count = 0;
            return [];
        }

        global $wpdb;

        $table = $wpdb->prefix . self::TABLE;
        $offset = ($page - 1) * $this->chunk_size;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
                "SELECT id, URL, post, seo FROM {$table} WHERE blog_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
                get_current_blog_id(),
                $this->chunk_size,
                $offset
            ),
            ARRAY_A
        );

        $this->last_page_row_count = is_array($rows) ? count($rows) : 0;

        return is_array($rows) ? $rows : [];
    }

    /**
     * The homepage row's seo array, when Squirrly has one.
     *
     * @return array
     */
    private function get_home_seo(): array {
        if (!$this->table_exists()) {
            return [];
        }

        global $wpdb;

        $table = $wpdb->prefix . self::TABLE;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
                "SELECT post, seo FROM {$table} WHERE blog_id = %d AND post LIKE %s LIMIT 5",
                get_current_blog_id(),
                '%' . $wpdb->esc_like('"home"') . '%'
            ),
            ARRAY_A
        );

        foreach ((array) $rows as $row) {
            $parsed = $this->classify_row($row);
            if ($parsed['kind'] === 'home') {
                return $parsed['seo'];
            }
        }

        return [];
    }
}
