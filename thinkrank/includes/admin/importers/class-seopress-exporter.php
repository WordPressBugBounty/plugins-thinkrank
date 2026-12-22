<?php

/**
 * SEOPress Exporter
 *
 * Reads SEOPress data from postmeta/termmeta/options and normalizes
 * into the canonical snapshot format.
 *
 * CRITICAL: _seopress_robots_index = 'yes' means NOINDEX (inverted logic).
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
 * SEOPress Exporter Class
 *
 * @since 2.0.0
 */
class SEOPress_Exporter extends Abstract_Plugin_Exporter {

    /**
     * Constructor
     */
    public function __construct() {
        $this->plugin_slug = 'seopress';
        $this->plugin_name = 'SEOPress';
        $this->plugin_file = 'wp-seopress/seopress.php';
        $this->meta_key_prefix = '_seopress_';
        // SEOPress option names all carry the `_option_name` suffix.
        $this->option_keys = ['seopress_titles_option_name', 'seopress_social_option_name', 'seopress_advanced_option_name'];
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

        // Check for redirections via seopress_404 CPT
        $redirect_count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'seopress_404'"
        );
        if ($redirect_count > 0) {
            $types['redirections'] = $redirect_count;
        }

        foreach (array_merge($this->option_keys, ['seopress_xml_sitemap_option_name', 'seopress_instant_indexing_option_name']) as $key) {
            if (get_option($key, null) !== null) {
                $types['settings'] = 1;
                break;
            }
        }

        return $types;
    }

    /**
     * {@inheritDoc}
     */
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

            // CRITICAL: SEOPress inverted noindex logic
            // _seopress_robots_index = 'yes' means NOINDEX
            $noindex = $this->seopress_robots_flag($meta, '_seopress_robots_index');
            $nofollow = $this->seopress_robots_flag($meta, '_seopress_robots_follow');

            // Focus keywords are one comma-separated string. The full list
            // feeds ThinkRank's keyword array (data.focus_keywords); the first
            // entry stays the legacy single focus keyword.
            $focus_kw_raw = $meta['_seopress_analysis_target_kw'] ?? '';
            $focus_keywords = array_values(array_filter(
                array_map('trim', explode(',', $focus_kw_raw)),
                static fn($keyword) => $keyword !== ''
            ));
            $primary_keyword = $focus_keywords[0] ?? '';
            $additional_keywords = array_slice($focus_keywords, 1);

            $records[] = [
                'object_id'     => $post_id,
                'object_type'   => 'post',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'seo_title'           => $this->convert_post_value($meta['_seopress_titles_title'] ?? '', $post_id),
                    'meta_description'    => $this->convert_post_value($meta['_seopress_titles_desc'] ?? '', $post_id),
                    'focus_keyword'       => $primary_keyword,
                    'focus_keywords'      => $focus_keywords,
                    'canonical_url'       => $meta['_seopress_robots_canonical'] ?? '',
                    'noindex'             => $noindex,
                    'nofollow'            => $nofollow,
                    'noarchive'           => $this->seopress_robots_flag($meta, '_seopress_robots_archive'),
                    'noimageindex'        => $this->seopress_robots_flag($meta, '_seopress_robots_imageindex'),
                    'nosnippet'           => $this->seopress_robots_flag($meta, '_seopress_robots_snippet'),
                    'og_title'            => $this->convert_post_value($meta['_seopress_social_fb_title'] ?? '', $post_id),
                    'og_description'      => $this->convert_post_value($meta['_seopress_social_fb_desc'] ?? '', $post_id),
                    'og_image'            => $meta['_seopress_social_fb_img'] ?? '',
                    'twitter_title'       => $this->convert_post_value($meta['_seopress_social_twitter_title'] ?? '', $post_id),
                    'twitter_description' => $this->convert_post_value($meta['_seopress_social_twitter_desc'] ?? '', $post_id),
                    'twitter_image'       => $meta['_seopress_social_twitter_img'] ?? '',
                    'primary_category'    => (int) ($meta['_seopress_robots_primary_cat'] ?? 0),
                    'schema_type'         => '',
                ],
                'extended' => [
                    'focus_keywords_additional' => $additional_keywords,
                    'redirect_enabled'          => !empty($meta['_seopress_redirections_enabled']),
                    'redirect_url'              => $meta['_seopress_redirections_value'] ?? '',
                    'redirect_type'             => $meta['_seopress_redirections_type'] ?? '301',
                    'og_image_width'            => $meta['_seopress_social_fb_img_width'] ?? '',
                    'og_image_height'           => $meta['_seopress_social_fb_img_height'] ?? '',
                    'twitter_card_type'         => $meta['_seopress_social_twitter_card_img_size'] ?? '',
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

            $noindex = $this->seopress_robots_flag($meta, '_seopress_robots_index');
            $nofollow = $this->seopress_robots_flag($meta, '_seopress_robots_follow');

            $records[] = [
                'object_id'     => $term_id,
                'object_type'   => 'term',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'seo_title'        => $this->convert_term_value($meta['_seopress_titles_title'] ?? ''),
                    'meta_description' => $this->convert_term_value($meta['_seopress_titles_desc'] ?? ''),
                    'canonical_url'    => $meta['_seopress_robots_canonical'] ?? '',
                    'noindex'          => $noindex,
                    'nofollow'         => $nofollow,
                    'og_title'         => $this->convert_term_value($meta['_seopress_social_fb_title'] ?? ''),
                    'og_description'   => $this->convert_term_value($meta['_seopress_social_fb_desc'] ?? ''),
                ],
                'extended' => [
                    'og_image'    => $meta['_seopress_social_fb_img'] ?? '',
                    'twitter_title' => $meta['_seopress_social_twitter_title'] ?? '',
                    'twitter_description' => $meta['_seopress_social_twitter_desc'] ?? '',
                ],
            ];
        }

        return $records;
    }

    /**
     * One of SEOPress's per-object robots checkboxes: 1 when ticked ('yes'),
     * '' when not.
     *
     * SEOPress stores only a ticked box. An unticked one is no decision: the
     * post type's or taxonomy's robots still apply, so a page with only
     * nofollow ticked keeps its post type's noindex. A 0 here would be
     * imported as an explicit `noindex: false` beside the nofollow and make
     * the page indexable (#1873); the migrator skips ''.
     *
     * @since 2.28.0
     *
     * @param array  $meta Object meta, meta_key => value
     * @param string $key  Robots meta key
     * @return int|string
     */
    private function seopress_robots_flag(array $meta, string $key) {
        return ($meta[$key] ?? '') === 'yes' ? 1 : '';
    }

    /**
     * {@inheritDoc}
     */
    protected function export_usermeta_page(int $page): array {
        return [];
    }

    /**
     * {@inheritDoc}
     */
    protected function export_settings(): array {
        $titles = get_option('seopress_titles_option_name', []);
        $social = get_option('seopress_social_option_name', []);
        $advanced = get_option('seopress_advanced_option_name', []);
        $xml_sitemap = get_option('seopress_xml_sitemap_option_name', []);
        $instant = get_option('seopress_instant_indexing_option_name', []);
        $pro = get_option('seopress_pro_option_name', []);

        $titles = is_array($titles) ? $titles : [];
        $social = is_array($social) ? $social : [];
        $advanced = is_array($advanced) ? $advanced : [];
        $xml_sitemap = is_array($xml_sitemap) ? $xml_sitemap : [];
        $instant = is_array($instant) ? $instant : [];
        $pro = is_array($pro) ? $pro : [];

        return [
            [
                'type'          => 'settings',
                'source_plugin' => $this->plugin_slug,
                'data' => [
                    'separator'            => $titles['seopress_titles_sep'] ?? '-',
                    'homepage_title'       => $this->convert_keeping_dates($titles['seopress_titles_home_site_title'] ?? '', self::POST_TOKENS),
                    'homepage_description' => $this->convert_keeping_dates($titles['seopress_titles_home_site_desc'] ?? '', self::POST_TOKENS),
                    // Knowledge Graph lives in SEOPress's SOCIAL option
                    // (knowledge_type 'Organization'|'Person', name, img).
                    'organization_name'    => $this->convert_template_variables($social['seopress_social_knowledge_name'] ?? ''),
                    'organization_logo'    => $social['seopress_social_knowledge_img'] ?? '',
                    'knowledge_graph'      => $this->extract_seopress_knowledge_graph($social),
                    'social_profiles'      => [
                        'facebook'  => $social['seopress_social_accounts_facebook'] ?? '',
                        'twitter'   => $social['seopress_social_accounts_twitter'] ?? '',
                        'instagram' => $social['seopress_social_accounts_instagram'] ?? '',
                        'linkedin'  => $social['seopress_social_accounts_linkedin'] ?? '',
                        'youtube'   => $social['seopress_social_accounts_youtube'] ?? '',
                        'pinterest' => $social['seopress_social_accounts_pinterest'] ?? '',
                    ],
                    // A disabled archive is stronger than noindex — ThinkRank
                    // cannot remove date archives, so both map to noindex.
                    'noindex_archives' => [
                        'date'   => !empty($titles['seopress_titles_archives_date_noindex'])
                            || !empty($titles['seopress_titles_archives_date_disable']),
                        'author' => !empty($titles['seopress_titles_archives_author_noindex'])
                            || !empty($titles['seopress_titles_archives_author_disable']),
                    ],
                    'twitter_card_type' => (string) ($social['seopress_social_twitter_card_img_size'] ?? ''),
                    'social_defaults'   => [
                        'facebook_app_id'  => (string) ($social['seopress_social_facebook_app_id'] ?? ''),
                        'og_default_image' => (string) ($social['seopress_social_facebook_img'] ?? ''),
                    ],
                    // SEOPress's "Bing API key" IS the IndexNow key (served at
                    // /{key}.txt) — carrying it over skips re-verification.
                    'instant_indexing'  => [
                        'api_key' => (string) ($instant['seopress_instant_indexing_bing_api_key'] ?? ''),
                    ],
                ],
                'extended' => [
                    // Pinterest is applied (ThinkRank renders it); the rest is
                    // preserved and gates /import/cleanup.
                    'webmaster_tools' => array_filter([
                        'google'    => (string) ($advanced['seopress_advanced_advanced_google'] ?? ''),
                        'bing'      => (string) ($advanced['seopress_advanced_advanced_bing'] ?? ''),
                        'yandex'    => (string) ($advanced['seopress_advanced_advanced_yandex'] ?? ''),
                        'baidu'     => (string) ($advanced['seopress_advanced_advanced_baidu'] ?? ''),
                        'pinterest' => (string) ($advanced['seopress_advanced_advanced_pinterest'] ?? ''),
                    ]),
                    'title_formats'      => $this->extract_seopress_title_formats($titles),
                    // Advanced → "Remove /category/ in URL" and "Remove
                    // /product-category/ in URL" (#1476).
                    'permalinks'         => [
                        'remove_category_base'         => !empty($advanced['seopress_advanced_advanced_category_url']),
                        'remove_product_category_base' => !empty($advanced['seopress_advanced_advanced_product_cat_url']),
                    ],
                    // PRO → WooCommerce → "Remove WooCommerce generator tag".
                    'woocommerce_settings' => isset($pro['seopress_woocommerce_meta_generator'])
                        ? ['remove_generator' => '1' === (string) $pro['seopress_woocommerce_meta_generator']]
                        : [],
                    'post_type_settings' => $this->extract_seopress_post_type_settings($titles),
                    // Per-taxonomy and post type archive templates (#1425),
                    // plus each taxonomy's (#1872) and archive's (#1910) noindex.
                    'taxonomy_settings'          => $this->extract_seopress_taxonomy_settings($titles['seopress_titles_tax_titles'] ?? []),
                    'post_type_archive_settings' => $this->extract_seopress_post_type_archive_settings($titles['seopress_titles_archive_titles'] ?? []),
                    'author_archives'    => $this->extract_seopress_author_archives($titles),
                    // Auto image alt is a single toggle in SEOPress (no format).
                    'image_seo'          => !empty($advanced['seopress_advanced_advanced_image_auto_alt_txt'])
                        ? ['add_missing_alt' => true]
                        : [],
                    'breadcrumb_settings' => $this->extract_seopress_breadcrumbs($pro),
                    'sitemap_settings'    => $this->normalize_seopress_sitemap($xml_sitemap),
                    // The index URL SEOPress published, which site owners
                    // submitted to Search Console: redirected to ThinkRank's
                    // sitemap after the migration instead of 404ing (#1837).
                    'legacy_sitemaps'     => $this->extract_seopress_sitemap_files($xml_sitemap),
                ],
            ],
        ];
    }

    /**
     * Extract SEOPress's Knowledge Graph entity (social option:
     * knowledge_type 'Organization'|'Person' + knowledge_name).
     *
     * @param array $social seopress_social_option_name value
     * @return array{type: string, name: string}
     */
    private function extract_seopress_knowledge_graph(array $social): array {
        $type = strtolower((string) ($social['seopress_social_knowledge_type'] ?? ''));
        $name = $this->convert_template_variables((string) ($social['seopress_social_knowledge_name'] ?? ''));

        if (!in_array($type, ['organization', 'person'], true) || $name === '') {
            return ['type' => '', 'name' => ''];
        }

        return ['type' => $type, 'name' => $name];
    }

    /**
     * Map SEOPress's per-context title templates onto ThinkRank's Site
     * Identity keys, converting %%vars%% to the identity renderer's %token%
     * vocabulary.
     *
     * @param array $titles seopress_titles_option_name value
     * @return array Map of ThinkRank title-format key => converted template
     */
    private function extract_seopress_title_formats(array $titles): array {
        $single = is_array($titles['seopress_titles_single_titles'] ?? null) ? $titles['seopress_titles_single_titles'] : [];
        $tax = is_array($titles['seopress_titles_tax_titles'] ?? null) ? $titles['seopress_titles_tax_titles'] : [];

        $sources = [
            'homepage_title' => [$titles['seopress_titles_home_site_title'] ?? '', ''],
            'post_title'     => [$single['post']['title'] ?? '', '%post_title%'],
            'page_title'     => [$single['page']['title'] ?? '', '%page_title%'],
            'category_title' => [$tax['category']['title'] ?? '', '%category_title%'],
            'tag_title'      => [$tax['post_tag']['title'] ?? '', '%tag_title%'],
            'search_title'   => [$titles['seopress_titles_archives_search_title'] ?? '', '%search_term%'],
            'archive_title'  => [$titles['seopress_titles_archives_date_title'] ?? '', '%date%'],
            'author_title'   => [$titles['seopress_titles_archives_author_title'] ?? '', '%author_name%'],
        ];

        $formats = [];
        foreach ($sources as $tr_key => [$raw, $context_token]) {
            $converted = $this->convert_seopress_identity_template((string) $raw, $context_token);
            if ($converted !== '') {
                $formats[$tr_key] = $converted;
            }
        }

        return $formats;
    }

    /**
     * Convert a SEOPress title template into ThinkRank's Site Identity token
     * vocabulary, preserving structure. Unknown %%vars%% are stripped and a
     * dangling separator dropped.
     *
     * @param string $template      Raw SEOPress template (%%var%% syntax)
     * @param string $context_token Token %%post_title%%/%%term_title%% stands for (may be '')
     * @return string ThinkRank Site Identity template
     */
    private function convert_seopress_identity_template(string $template, string $context_token): string {
        if ($template === '' || strpos($template, '%%') === false) {
            return trim($template);
        }

        $map = [
            '%%sitetitle%%'       => '%site_title%',
            '%%sitename%%'        => '%site_title%',
            '%%tagline%%'         => '%site_description%',
            '%%sitedesc%%'        => '%site_description%',
            '%%sep%%'             => '%sep%',
            '%%search_keywords%%' => '%search_term%',
            '%%archive_title%%'   => '%archive_title%',
            '%%archive_date%%'    => '%date%',
            '%%post_date%%'       => '%date%',
            '%%post_author%%'     => '%author_name%',
            // Resolved on every request (#1472).
            '%%currentyear%%'     => '%currentyear%',
            '%%currentmonth%%'    => '%currentmonth%',
            '%%currentday%%'      => '%currentday%',
            '%%currentdate%%'     => '%currentdate%',
        ];
        if ($context_token !== '') {
            $map['%%post_title%%'] = $context_token;
            $map['%%title%%']      = $context_token;
            $map['%%term_title%%'] = $context_token;
        }
        $template = str_replace(array_keys($map), array_values($map), $template);

        // Drop remaining SEOPress vars ThinkRank cannot resolve (%%page%%, …).
        $template = (string) preg_replace('/%%[a-z0-9_-]+%%/i', '', $template);

        $template = (string) preg_replace('/\s{2,}/', ' ', $template);
        $template = trim($template);
        $template = (string) preg_replace('/^(?:%sep%)\s*/', '', $template);
        $template = (string) preg_replace('/\s*(?:%sep%)$/', '', $template);

        return trim($template);
    }

    /**
     * Extract SEOPress's per-post-type title/description templates and robots
     * in the shape migrate_post_type_settings() consumes (Global SEO dialect:
     * %title%/%sitename%/%excerpt%).
     *
     * @param array $titles seopress_titles_option_name value
     * @return array Map of post_type => {title_template, description_template, custom_robots, robots}
     */
    private function extract_seopress_post_type_settings(array $titles): array {
        $single = is_array($titles['seopress_titles_single_titles'] ?? null) ? $titles['seopress_titles_single_titles'] : [];
        $settings = [];

        foreach ($single as $post_type => $pt) {
            if (!is_array($pt)) {
                continue;
            }

            $pt_settings = [];

            $title = $this->convert_seopress_global_template((string) ($pt['title'] ?? ''));
            if ($title !== '') {
                $pt_settings['title_template'] = $title;
            }

            $description = $this->convert_seopress_global_template((string) ($pt['description'] ?? ''));
            if ($description !== '') {
                $pt_settings['description_template'] = $description;
            }

            $directives = [];
            foreach (['noindex', 'nofollow'] as $flag) {
                if (!empty($pt[$flag])) {
                    $directives[] = $flag;
                }
            }
            if (!empty($directives)) {
                $pt_settings['custom_robots'] = true;
                $pt_settings['robots'] = $directives;
            }

            if (!empty($pt_settings)) {
                $settings[$post_type] = $pt_settings;
            }
        }

        // SEOPress keeps attachment noindex as its own flag outside
        // single_titles.
        if (!empty($titles['seopress_titles_attachments_noindex'])) {
            $settings['attachment']['custom_robots'] = true;
            $settings['attachment']['robots'] = array_values(array_unique(array_merge(
                $settings['attachment']['robots'] ?? [],
                ['noindex']
            )));
        }

        return $settings;
    }

    /**
     * SEOPress's `%%_ct_<tax>%%` (#1468). SEOPress prints the first assigned
     * term, ThinkRank every one, joined by a comma.
     *
     * @since 2.21.0
     *
     * @var string
     */
    private const ASSIGNED_TERM_TOKEN = '/%%_ct_([^%\s()]+)%%/i';

    /**
     * Convert a SEOPress template into the Global SEO Pattern_Resolver
     * vocabulary (%title%/%sitename%/%sep%/%excerpt%).
     *
     * @param string $template Raw SEOPress template
     * @return string Converted template
     */
    private function convert_seopress_global_template(string $template): string {
        if ($template === '' || strpos($template, '%%') === false) {
            return trim($template);
        }

        $map = [
            '%%post_title%%'   => '%title%',
            '%%title%%'        => '%title%',
            '%%sitetitle%%'    => '%sitename%',
            '%%sitename%%'     => '%sitename%',
            '%%sep%%'          => '%sep%',
            '%%post_excerpt%%' => '%excerpt%',
            '%%excerpt%%'      => '%excerpt%',
            '%%post_date%%'    => '%date%',
            '%%post_author%%'  => '%author%',
            '%%post_category%%' => '%category%',
            // Resolved on every request (#1472).
            '%%currentyear%%'   => '%currentyear%',
            '%%currentmonth%%'  => '%currentmonth%',
            '%%currentday%%'    => '%currentday%',
            '%%currentdate%%'   => '%currentdate%',
        ];
        $template = str_replace(array_keys($map), array_values($map), $template);
        $template = (string) preg_replace(self::ASSIGNED_TERM_TOKEN, '%taxonomy($1)%', $template);

        $template = (string) preg_replace('/%%[a-z0-9_-]+%%/i', '', $template);
        $template = (string) preg_replace('/\s+/', ' ', $template);

        return trim($template);
    }

    /**
     * SEOPress term-archive variables => ThinkRank tokens (#1425).
     */
    private const TERM_ARCHIVE_VARS = [
        '%%_category_title%%'       => '%term_title%',
        '%%_category_description%%' => '%term_description%',
        '%%tag_title%%'             => '%term_title%',
        '%%tag_description%%'       => '%term_description%',
        '%%term_title%%'            => '%term_title%',
        '%%term_description%%'      => '%term_description%',
        '%%tagline%%'               => '%site_description%',
        '%%sitedesc%%'              => '%site_description%',
    ];

    /**
     * SEOPress post type archive variables => ThinkRank tokens (#1425).
     */
    private const POST_TYPE_ARCHIVE_VARS = [
        '%%cpt_plural%%'    => '%pt_plural%',
        '%%archive_title%%' => '%pt_plural%',
        '%%tagline%%'       => '%site_description%',
        '%%sitedesc%%'      => '%site_description%',
    ];

    /**
     * Per-taxonomy (`seopress_titles_tax_titles`) or per-post-type-archive
     * (`seopress_titles_archive_titles`) title and description templates, in
     * the shape migrate_archive_templates() consumes (#1425).
     *
     * @param mixed                $nodes Option subtree, keyed by slug
     * @param array<string,string> $vars  The archive's own variables => ThinkRank tokens
     * @return array slug => {title_template?, description_template?}
     */
    private function extract_seopress_archive_templates($nodes, array $vars): array {
        $settings = [];

        foreach (is_array($nodes) ? $nodes : [] as $slug => $node) {
            if (!is_array($node)) {
                continue;
            }

            $entry = [];
            foreach (['title', 'description'] as $field) {
                $raw = is_string($node[$field] ?? null) ? $node[$field] : '';
                // The archive's own variables first: the shared conversion
                // strips every %%var%% it does not know.
                $converted = $this->convert_seopress_global_template(str_replace(array_keys($vars), array_values($vars), $raw));
                if ('' !== $converted) {
                    $entry[$field . '_template'] = $converted;
                }
            }

            if (!empty($entry)) {
                $settings[(string) $slug] = $entry;
            }
        }

        return $settings;
    }

    /**
     * Per-taxonomy settings: the archive templates, plus `noindex` and
     * `nofollow` when SEOPress sets them for the whole taxonomy (Titles &
     * Metas → Taxonomies).
     *
     * SEOPress applies those flags to every term archive without a robots
     * override of its own. They travel in
     * `extended.taxonomy_settings[<taxonomy>]`, which
     * migrate_archive_noindex() writes to the taxonomy's Content Type Matrix
     * row. A row that sets robots and no template is carried too (#1872).
     *
     * @since 2.28.0
     * @since 2.28.1 Carries the taxonomy's nofollow (#1914).
     *
     * @param mixed $nodes `seopress_titles_tax_titles`, keyed by taxonomy
     * @return array taxonomy => {title_template?, description_template?, noindex?, nofollow?}
     */
    private function extract_seopress_taxonomy_settings($nodes): array {
        $settings = $this->extract_seopress_archive_templates($nodes, self::TERM_ARCHIVE_VARS);

        foreach (is_array($nodes) ? $nodes : [] as $taxonomy => $node) {
            if (!is_array($node)) {
                continue;
            }
            foreach (['noindex', 'nofollow'] as $flag) {
                if (!empty($node[$flag])) {
                    $settings[(string) $taxonomy][$flag] = true;
                }
            }
        }

        return $settings;
    }

    /**
     * Per-post-type-archive settings: the archive templates, plus `noindex`
     * when SEOPress noindexes the archive (Titles & Metas → Archives), which
     * it does apart from the type's items. migrate_archive_noindex() writes
     * it to the type's archive-only noindex (#1910).
     *
     * @since 2.28.1
     *
     * @param mixed $nodes `seopress_titles_archive_titles`, keyed by post type
     * @return array post_type => {title_template?, description_template?, noindex?}
     */
    private function extract_seopress_post_type_archive_settings($nodes): array {
        $settings = $this->extract_seopress_archive_templates($nodes, self::POST_TYPE_ARCHIVE_VARS);

        foreach (is_array($nodes) ? $nodes : [] as $post_type => $node) {
            if (is_array($node) && !empty($node['noindex'])) {
                $settings[(string) $post_type]['noindex'] = true;
            }
        }

        return $settings;
    }

    /**
     * Extract SEOPress's author-archive behaviour for ThinkRank's Author
     * Archives feature. The noindex flag travels in data.noindex_archives.
     *
     * @param array $titles seopress_titles_option_name value
     * @return array Author archive settings
     */
    private function extract_seopress_author_archives(array $titles): array {
        $has_any = isset($titles['seopress_titles_archives_author_disable'])
            || !empty($titles['seopress_titles_archives_author_title'])
            || !empty($titles['seopress_titles_archives_author_desc']);
        if (!$has_any) {
            return [];
        }

        return [
            'enabled'     => empty($titles['seopress_titles_archives_author_disable']),
            'title'       => $this->convert_seopress_identity_template((string) ($titles['seopress_titles_archives_author_title'] ?? ''), '%author_name%'),
            'description' => $this->convert_seopress_identity_template((string) ($titles['seopress_titles_archives_author_desc'] ?? ''), '%author_name%'),
        ];
    }

    /**
     * Extract SEOPress Pro's breadcrumb settings in the canonical
     * breadcrumb_settings shape. No-op on SEOPress Free (option absent).
     *
     * @param array $pro seopress_pro_option_name value
     * @return array Canonical breadcrumb_settings payload
     */
    private function extract_seopress_breadcrumbs(array $pro): array {
        if (empty($pro)) {
            return [];
        }

        $has_any = isset($pro['seopress_breadcrumbs_enable'])
            || !empty($pro['seopress_breadcrumbs_separator'])
            || !empty($pro['seopress_breadcrumbs_i18n_home']);
        if (!$has_any) {
            return [];
        }

        return [
            'enabled'    => !empty($pro['seopress_breadcrumbs_enable']),
            'home_label' => (string) ($pro['seopress_breadcrumbs_i18n_home'] ?? ''),
            'separator'  => trim(html_entity_decode((string) ($pro['seopress_breadcrumbs_separator'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            'prefix'     => (string) ($pro['seopress_breadcrumbs_i18n_here'] ?? ''),
        ];
    }

    /**
     * Normalize SEOPress's `seopress_xml_sitemap_option` into the flat, canonical
     * `sitemap_settings` shape the migrator's migrate_sitemap() reads.
     *
     * SEOPress stores a global enable flag, an image-inclusion flag, and per-post-
     * type / per-taxonomy inclusion as { <slug>: { include: '1' } } maps. It
     * exposes no links-per-file, featured-image or ping toggle, so those keys are
     * omitted (the migrator skips absent keys). Returns ['has_data' => false] when
     * there is nothing to migrate.
     *
     * The four built-in types map to their own flags; every other post type and
     * taxonomy travels in `type_inclusions`, so one the site owner left out of
     * SEOPress's sitemap stays out of ThinkRank's (#1900).
     *
     * @param array $sitemap seopress_xml_sitemap_option value
     * @return array Canonical sitemap_settings payload
     */
    private function normalize_seopress_sitemap(array $sitemap): array {
        if (empty($sitemap)) {
            return ['has_data' => false];
        }

        $post_types = is_array($sitemap['seopress_xml_sitemap_post_types_list'] ?? null)
            ? $sitemap['seopress_xml_sitemap_post_types_list'] : [];
        $taxonomies = is_array($sitemap['seopress_xml_sitemap_taxonomies_list'] ?? null)
            ? $sitemap['seopress_xml_sitemap_taxonomies_list'] : [];

        return [
            'enabled'            => !empty($sitemap['seopress_xml_sitemap_general_enable']),
            'include_images'     => !empty($sitemap['seopress_xml_sitemap_img_enable']),
            'include_posts'      => $this->seopress_sitemap_includes($post_types, 'post'),
            'include_pages'      => $this->seopress_sitemap_includes($post_types, 'page'),
            'include_categories' => $this->seopress_sitemap_includes($taxonomies, 'category'),
            'include_tags'       => $this->seopress_sitemap_includes($taxonomies, 'post_tag'),
            'type_inclusions'    => $this->extract_seopress_type_inclusions($post_types, $taxonomies),
            'has_data'           => true,
        ];
    }

    /**
     * Whether SEOPress's sitemap listed one post type or taxonomy.
     *
     * SEOPress publishes a type only when its entry's `include` is '1'
     * (inc/functions/sitemap/template-xml-sitemaps.php). An unticked type is
     * stored without `include`, or not stored at all, and both mean left out.
     * An imported or hand-edited option can hold the bare value instead of
     * the { include: '1' } map; SEOPress reads that the same way
     * (SitemapOption::normalizeIncludeList()), so this does too.
     *
     * @since 2.28.0
     * @param array  $entries seopress_xml_sitemap_post_types_list or _taxonomies_list
     * @param string $slug    Post type or taxonomy name
     * @return bool
     */
    private function seopress_sitemap_includes(array $entries, string $slug): bool {
        $entry = $entries[$slug] ?? null;
        $value = is_array($entry) ? ($entry['include'] ?? null) : $entry;

        return is_scalar($value) && '1' === (string) $value;
    }

    /**
     * SEOPress's sitemap choice for every custom post type and taxonomy (#1900).
     *
     * Every stored entry is carried for whatever slug it names. A type this
     * site registers and SEOPress holds no entry for was never in SEOPress's
     * sitemap, so it is carried as excluded too; only types ThinkRank's own
     * sitemap would emit are listed that way. The migration decides which of
     * these ThinkRank can apply (Snapshot_Migrator::sitemap_type_exclusions()).
     *
     * @since 2.28.0
     * @param array $post_types seopress_xml_sitemap_post_types_list
     * @param array $taxonomies seopress_xml_sitemap_taxonomies_list
     * @return array{post_type: array<string, bool>, taxonomy: array<string, bool>}
     */
    private function extract_seopress_type_inclusions(array $post_types, array $taxonomies): array {
        $lists = ['post_type' => $post_types, 'taxonomy' => $taxonomies];
        $built_in = [
            'post_type' => ['post', 'page'],
            'taxonomy'  => ['category', 'post_tag'],
        ];
        $registered = [
            'post_type' => function_exists('get_post_types') ? (array) get_post_types([], 'names') : [],
            'taxonomy'  => function_exists('get_taxonomies') ? (array) get_taxonomies([], 'names') : [],
        ];
        $out = ['post_type' => [], 'taxonomy' => []];

        foreach ($lists as $group => $list) {
            foreach (array_keys($list) as $slug) {
                $slug = (string) $slug;
                if ('' === $slug || in_array($slug, $built_in[$group], true)) {
                    continue;
                }
                $out[$group][$slug] = $this->seopress_sitemap_includes($list, $slug);
            }

            foreach ($registered[$group] as $slug) {
                if (!is_string($slug) || '' === $slug || in_array($slug, $built_in[$group], true)
                    || array_key_exists($slug, $list)) {
                    continue;
                }

                $emitted = 'post_type' === $group
                    ? \ThinkRank\SEO\Content_Type_Settings::sitemap_accepts_post_type($slug)
                    : \ThinkRank\SEO\Content_Type_Settings::sitemap_accepts_taxonomy($slug);

                if ($emitted) {
                    $out[$group][$slug] = false;
                }
            }
        }

        return $out;
    }

    /**
     * The sitemap file names SEOPress published (#1837).
     *
     * SEOPress serves its index at `/sitemaps.xml` (src/Actions/Sitemap/Router.php)
     * while its XML sitemap is on. Its per-type children carry a page number
     * (`post-sitemap1.xml`) and are not listed: the index is the URL that was
     * submitted and that crawlers come back to.
     *
     * @since 2.28.0
     * @param array $sitemap seopress_xml_sitemap_option value
     * @return string[] Basenames, empty while SEOPress's sitemap was off
     */
    private function extract_seopress_sitemap_files(array $sitemap): array {
        return empty($sitemap['seopress_xml_sitemap_general_enable']) ? [] : ['sitemaps.xml'];
    }

    /**
     * {@inheritDoc}
     */
    protected function export_redirections_page(int $page): array {
        $offset = ($page - 1) * $this->chunk_size;

        $redirects = get_posts([
            'post_type'      => 'seopress_404',
            'posts_per_page' => $this->chunk_size,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'post_status'    => 'any',
        ]);

        if (empty($redirects)) {
            return [];
        }

        $records = [];
        foreach ($redirects as $redirect) {
            $meta = get_post_meta($redirect->ID);

            $records[] = [
                'object_type'   => 'redirection',
                'source_plugin' => $this->plugin_slug,
                'data'          => [],
                'extended'      => [
                    'source_url' => $redirect->post_title ?? '',
                    'target_url' => $meta['_seopress_redirections_value'][0] ?? '',
                    'http_code'  => (int) ($meta['_seopress_redirections_type'][0] ?? 301),
                    'is_regex'   => !empty($meta['_seopress_redirections_enabled_regex'][0]),
                    'enabled'    => !empty($meta['_seopress_redirections_enabled'][0]),
                ],
            ];
        }

        return $records;
    }

    /**
     * SEOPress per-post tokens ThinkRank resolves per request (#886): kept as
     * tags rather than frozen into text. Mirrors convert_seopress_global_template().
     */
    private const POST_TOKENS = [
        '%%post_title%%'         => '%title%',
        '%%title%%'              => '%title%',
        '%%sitetitle%%'          => '%sitename%',
        '%%sitename%%'           => '%sitename%',
        '%%sep%%'                => '%sep%',
        '%%post_excerpt%%'       => '%excerpt%',
        '%%excerpt%%'            => '%excerpt%',
        '%%post_date%%'          => '%date%',
        '%%post_modified_date%%' => '%modified%',
        '%%post_author%%'        => '%author%',
        '%%post_category%%'      => '%category%',
        // Kept live rather than frozen to the year of the migration (#1472).
        '%%currentyear%%'        => '%currentyear%',
        '%%currentmonth%%'       => '%currentmonth%',
        '%%currentday%%'         => '%currentday%',
        '%%currentdate%%'        => '%currentdate%',
    ];

    /**
     * SEOPress per-term tokens ThinkRank resolves on a term archive. The
     * literal resolver only knows post context, so these were stripped.
     */
    private const TERM_TOKENS = [
        '%%term_title%%'            => '%term%',
        '%%_category_title%%'       => '%term%',
        '%%tag_title%%'             => '%term%',
        '%%term_description%%'      => '%excerpt%',
        '%%_category_description%%' => '%excerpt%',
        '%%tag_description%%'       => '%excerpt%',
        '%%sitetitle%%'             => '%sitename%',
        '%%sitename%%'              => '%sitename%',
        '%%sep%%'                   => '%sep%',
        '%%currentyear%%'           => '%currentyear%',
        '%%currentmonth%%'          => '%currentmonth%',
        '%%currentday%%'            => '%currentday%',
        '%%currentdate%%'           => '%currentdate%',
    ];

    /**
     * A per-post SEOPress value: mapped tokens as ThinkRank tags, the rest literal.
     *
     * @param mixed $value   Raw SEOPress value
     * @param int   $post_id Post ID
     * @return string
     */
    private function convert_post_value($value, int $post_id): string {
        $value = $this->stringify_template_value($value);

        return $this->tokenize_object_template(
            $value,
            self::literal_token_patterns(self::assigned_term_tokens($value, self::ASSIGNED_TERM_TOKEN) + self::POST_TOKENS),
            fn(string $rest): string => $this->convert_template_variables($rest, $post_id)
        );
    }

    /**
     * A per-term SEOPress value: mapped tokens as ThinkRank tags, the rest literal.
     *
     * @param mixed $value Raw SEOPress value
     * @return string
     */
    private function convert_term_value($value): string {
        return $this->tokenize_object_template(
            $this->stringify_template_value($value),
            self::literal_token_patterns(self::TERM_TOKENS),
            fn(string $rest): string => $this->convert_template_variables($rest)
        );
    }

    /**
     * {@inheritDoc}
     */
    protected function convert_template_variables($value, ?int $post_id = null): string {
        // Foreign data first: booleans/arrays in the source plugin's options
        // must degrade to '' here, not fatal the migration (see abstract).
        $value = $this->stringify_template_value($value);

        if (empty($value) || strpos($value, '%%') === false) {
            return $value;
        }

        // SEOPress uses %%variable%% syntax similar to Yoast
        $replacements = [
            '%%sitetitle%%'    => get_bloginfo('name'),
            '%%sitename%%'     => get_bloginfo('name'),
            '%%tagline%%'      => get_bloginfo('description'),
            '%%sitedesc%%'     => get_bloginfo('description'),
            '%%sep%%'          => '-',
            '%%currentyear%%'  => gmdate('Y'),
            '%%currentmonth%%' => gmdate('F'),
            '%%currentday%%'   => gmdate('j'),
            '%%currentdate%%'  => gmdate('Y-m-d'),
        ];

        if ($post_id) {
            $post = get_post($post_id);
            if ($post) {
                $replacements['%%post_title%%']    = $post->post_title;
                $replacements['%%title%%']         = $post->post_title;
                $replacements['%%post_excerpt%%']  = \ThinkRank\Core\Seo_Text::trim_words(
                    $post->post_excerpt ?: \ThinkRank\Core\Seo_Text::trim_words(wp_strip_all_tags($post->post_content), 55),
                    55
                );
                $replacements['%%post_date%%']     = get_the_date('', $post);
                $replacements['%%post_modified_date%%'] = get_the_modified_date('', $post);
                $replacements['%%post_author%%']   = get_the_author_meta('display_name', (int) $post->post_author);

                $post_type_obj = get_post_type_object($post->post_type);
                $replacements['%%post_type%%'] = $post_type_obj ? $post_type_obj->labels->singular_name : '';

                $categories = get_the_category($post_id);
                $replacements['%%post_category%%'] = !empty($categories) ? $categories[0]->name : '';

                $tags = get_the_tags($post_id);
                $replacements['%%post_tag%%'] = !empty($tags) ? $tags[0]->name : '';
            }
        }

        $value = str_replace(array_keys($replacements), array_values($replacements), $value);

        // Strip remaining unknown variables
        $value = preg_replace('/%%[a-z0-9_-]+%%/i', '', $value);

        return trim($value);
    }
}
