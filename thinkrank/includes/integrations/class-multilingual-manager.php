<?php
/**
 * Multilingual (WPML / Polylang / TranslatePress) integration.
 *
 * Auto-enables when a supported multilingual plugin is active and fills the
 * gaps ThinkRank leaves on a translated site:
 *
 *  - `og:locale:alternate` for every translated language. None of the three
 *    supported plugins emits Open Graph locale alternates, so without this the
 *    social crawlers see a single-language site.
 *  - `hreflang` alternates, but ONLY when the active multilingual plugin did
 *    not already print them for this request. All three ship their own
 *    hreflang output, so emitting ours unconditionally would produce
 *    duplicate, competing alternates — worse than the gap it set out to fix.
 *    WPML in particular registers its callback unconditionally and then gates
 *    the actual output behind internal `must_render()` checks, so "the setting
 *    is enabled" does not imply "tags were printed". We therefore observe what
 *    WPML did during the request and only fill in when it printed nothing.
 *  - Language-aware sitemaps, via the sitemap query filters. What this needs
 *    in practice was measured rather than assumed — see the two filter methods
 *    at the bottom of this class.
 *
 * A note on TranslatePress, which is architecturally unlike the other two: it
 * does not create a post per language. One post is rendered and its output is
 * translated on the way out, so there is nothing extra for the sitemap to find
 * and no per-language post meta to reconcile — the whole sitemap side is a
 * no-op there. What it does need is `og:locale`, which TranslatePress never
 * touches at all: without this integration every translated URL advertises the
 * site's default locale to social crawlers.
 *
 * @package ThinkRank\Integrations
 * @since 1.23.0
 */

declare(strict_types=1);

namespace ThinkRank\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bridges ThinkRank's SEO output with WPML and Polylang.
 */
class Multilingual_Manager {

    /**
     * Site Identity keys that hold free text a visitor reads.
     *
     * Only these. Every other Site Identity value is a URL, an id, a toggle or a
     * schema type, and running those through a string translator would invite a
     * translator to break them.
     *
     * The name registered with the provider is the key itself, so a string stays
     * attached to its setting if the label on the settings screen is reworded.
     *
     * @since 2.19.0
     */
    private const TRANSLATABLE_TEXT_KEYS = [
        'breadcrumb_home_text',
        'breadcrumb_prefix',
        'hero_title',
        'hero_subtitle',
        'hero_cta_text',
    ];

    /**
     * Schema settings keys that hold free text a visitor reads (#1608).
     *
     * The Organization description is published from the schema settings, not
     * from Site Identity: `site_description` is only the fallback for an empty
     * field. Kept apart from the Site Identity list because the two live in
     * different settings categories and are saved by different screens.
     */
    private const TRANSLATABLE_SCHEMA_KEYS = [
        'organization_description',
    ];

    /** Translation domain both providers group these strings under. */
    private const STRING_DOMAIN = 'ThinkRank';

    /**
     * Active provider: 'wpml', 'polylang', 'translatepress', or '' when the
     * site is monolingual.
     *
     * @var string
     */
    private $provider = '';

    /**
     * Whether the active plugin actually printed hreflang for this request.
     *
     * Observed rather than assumed: WPML registers its hreflang callback
     * unconditionally but then gates the output behind its own `must_render()`
     * checks, so "the setting is on" is not the same as "tags were printed".
     * We watch for its filter instead and only fill in when nothing appeared.
     *
     * @var bool
     */
    private $provider_printed_hreflang = false;

    /**
     * Wire up hooks when a multilingual plugin is active.
     *
     * @return void
     */
    public function init(): void {
        $this->provider = $this->detect_provider();

        if ($this->provider === '') {
            return;
        }

        // Per-language Site Identity text (#846).
        //
        // The translation filter is registered unconditionally, and the
        // front-end-only separation the issue asks for is structural rather than
        // a request check: `thinkrank_site_identity_settings` is applied by one
        // accessor in SEO_Manager, which is output code. The settings screen and
        // the REST routes read Site_Identity_Manager directly and never pass
        // through it, so they always see the originals and a save can never write
        // a translation back.
        //
        // An is_admin() gate here looked equivalent and is not: it is false for
        // REST and for WP-CLI, so it would have translated exactly the requests
        // that must not be, while skipping output rendered outside a page view.
        add_filter('thinkrank_site_identity_settings', [$this, 'translate_site_identity_text']);

        // The Organization description, on the same terms (#1608). The schema
        // settings reach the front end through one accessor in SEO_Manager, and
        // a deployed site-wide node carries the description baked in, so both
        // are filtered: the live fallback node and the stored snapshot.
        add_filter('thinkrank_schema_settings', [$this, 'translate_schema_settings_text']);
        add_filter('thinkrank_deployed_site_schema', [$this, 'translate_deployed_site_schema'], 10, 2);

        // Registration only needs to reach the provider's string UI, so the admin
        // is the only place it has to run.
        add_action('thinkrank_seo_settings_saved', [$this, 'register_site_identity_strings'], 10, 2);
        add_action('admin_init', [$this, 'register_stored_site_identity_strings']);

        // Keep sitemap queries covering every language. Registered for admin
        // and front end alike: the sitemap can be generated from either.
        add_filter('thinkrank_sitemap_query_args', [$this, 'filter_sitemap_query_args']);
        add_filter('thinkrank_sitemap_term_query_args', [$this, 'filter_sitemap_term_query_args']);
        add_filter('thinkrank_sitemap_post_permalink', [$this, 'localize_sitemap_permalink'], 10, 2);
        add_filter('thinkrank_sitemap_is_front_page', [$this, 'filter_sitemap_is_front_page'], 10, 2);
        add_filter('thinkrank_sitemap_homepage_page_id', [$this, 'filter_sitemap_homepage_page_id']);

        if ($this->provider === 'translatepress') {
            // TranslatePress keeps one post per piece of content, so its
            // translated URLs reach the sitemap only as language versions of
            // each entry (#1423).
            add_filter('thinkrank_sitemap_entry_alternates', [$this, 'filter_sitemap_entry_alternates'], 10, 2);
            // The most versions an entry can get, for the index promotion
            // estimate, which only samples a few entries (#1460).
            add_filter('thinkrank_sitemap_language_versions', [$this, 'filter_sitemap_language_versions']);

            // Which languages are published, their slugs and the excluded
            // paths all decide what the sitemap lists.
            foreach (['trp_settings', 'trp_advanced_settings'] as $option) {
                add_action('update_option_' . $option, [$this, 'queue_sitemap_rebuild'], 10, 0);
                add_action('add_option_' . $option, [$this, 'queue_sitemap_rebuild'], 10, 0);
            }
        }

        if (!is_admin()) {
            // WPML prints at wp_head priority 1 and Polylang at 10, so run
            // after both: by then we know whether anything was printed.
            add_action('wp_head', [$this, 'output_language_alternates'], 20);
            add_filter('thinkrank_og_locale', [$this, 'filter_og_locale']);

            if ($this->provider === 'wpml') {
                // Fires inside WPML's own hreflang render, and only once it has
                // decided to output. PHP_INT_MAX so we see the final list.
                add_filter('wpml_hreflangs', [$this, 'note_provider_hreflang'], PHP_INT_MAX);
            }
        }
    }

    /**
     * Record that WPML printed its own hreflang tags for this request.
     *
     * @param mixed $items WPML's hreflang list (code => url).
     * @return mixed The list, untouched.
     */
    public function note_provider_hreflang($items) {
        if (is_array($items) && !empty($items)) {
            $this->provider_printed_hreflang = true;
        }

        return $items;
    }

    /**
     * Report the locale of the language actually being viewed.
     *
     * WordPress only switches `get_locale()` once the active language's
     * translation files are installed, so on a multilingual site without them
     * every translated URL still advertises the default locale. The provider
     * always knows which language is current, so prefer its answer.
     *
     * @param string $locale Locale WordPress reported.
     * @return string Locale for the current language.
     */
    public function filter_og_locale($locale): string {
        $current = $this->get_current_locale();

        return $current !== '' ? $current : (string) $locale;
    }

    /**
     * Locale the provider reports for the language being viewed.
     *
     * @return string Locale, or '' when it cannot be resolved.
     */
    private function get_current_locale(): string {
        foreach ($this->get_alternates() as $language) {
            if (!empty($language['is_current']) && !empty($language['locale'])) {
                return (string) $language['locale'];
            }
        }

        return '';
    }

    /**
     * Which multilingual plugin is running.
     *
     * Checked in order of specificity. A site running two of these at once is
     * already broken, so first match wins rather than trying to merge them.
     *
     * @return string 'wpml', 'polylang', 'translatepress', or '' when none is active.
     */
    private function detect_provider(): string {
        if (defined('ICL_SITEPRESS_VERSION') && has_filter('wpml_active_languages')) {
            return 'wpml';
        }

        if (function_exists('pll_the_languages') && function_exists('pll_default_language')) {
            return 'polylang';
        }

        // TranslatePress. The constant alone isn't enough — the instance is what
        // we actually read languages and URLs from, so require the class too.
        if (defined('TRP_PLUGIN_VERSION') && class_exists('\TRP_Translate_Press')) {
            return 'translatepress';
        }

        return '';
    }

    /**
     * Register the free-text Site Identity values with the active provider.
     *
     * Hooked to the save, so a value typed into the settings screen shows up in
     * WPML's String Translation or Polylang's Strings screen without the user
     * having to do anything first.
     *
     * @since 2.19.0
     *
     * @param string               $manager_type Settings category that was saved.
     * @param array<string,mixed>  $settings     The sanitized settings written.
     * @return void
     */
    public function register_site_identity_strings($manager_type, $settings = []): void {
        if (!is_array($settings)) {
            return;
        }

        if ('site_identity' === $manager_type) {
            $this->register_strings($settings, self::TRANSLATABLE_TEXT_KEYS);
            return;
        }

        if ('schema_management_system' === $manager_type) {
            $this->register_strings($settings, self::TRANSLATABLE_SCHEMA_KEYS);
        }
    }

    /**
     * Register whatever is already stored, once per admin request.
     *
     * Without this a site that set its Home Text before installing WPML would
     * never see the string offered for translation: registration would wait for
     * the next save of a screen the user has no reason to touch again.
     *
     * @since 2.19.0
     *
     * @return void
     */
    public function register_stored_site_identity_strings(): void {
        if (!class_exists('\ThinkRank\SEO\Site_Identity_Manager')) {
            return;
        }

        $manager = new \ThinkRank\SEO\Site_Identity_Manager();

        $this->register_strings((array) $manager->get_settings('site'), self::TRANSLATABLE_TEXT_KEYS);

        // The value registered is the one published, which is Site Identity's
        // description when the schema field is empty (#1608).
        $this->register_strings($this->stored_schema_settings(), self::TRANSLATABLE_SCHEMA_KEYS);
    }

    /**
     * Site-wide schema settings as stored, before any translation.
     *
     * @return array<string,mixed>
     */
    private function stored_schema_settings(): array {
        if (!class_exists('\ThinkRank\SEO\Schema_Management_System')) {
            return [];
        }

        // Settings-only: the full constructor wires the schema builder and the
        // cache layer, none of which a settings read needs.
        $manager = new \ThinkRank\SEO\Schema_Management_System(true);

        return (array) $manager->get_settings('site', null);
    }

    /**
     * Hand the provider each non-empty free-text value.
     *
     * @param array<string,mixed> $settings Settings to read the values from.
     * @param string[]            $keys     The free-text keys of that category.
     * @return void
     */
    private function register_strings(array $settings, array $keys): void {
        foreach ($keys as $key) {
            $value = isset($settings[$key]) ? (string) $settings[$key] : '';

            if ('' === trim($value)) {
                continue;
            }

            if ('wpml' === $this->provider) {
                // WPML's own registration action. Harmless if String Translation
                // is not active: nothing is listening.
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's documented API; prefixing it with thinkrank_ would call nothing.
                do_action('wpml_register_single_string', self::STRING_DOMAIN, $key, $value);
                continue;
            }

            if ('polylang' === $this->provider && function_exists('pll_register_string')) {
                pll_register_string($key, $value, self::STRING_DOMAIN, true);
            }
        }
    }

    /**
     * Translate the free-text Site Identity values for the current language.
     *
     * Filters `thinkrank_site_identity_settings`, which the front end reads
     * through a single accessor in SEO_Manager, so the visible breadcrumb trail
     * and the BreadcrumbList JSON-LD both follow the language without either
     * knowing a provider exists (#846).
     *
     * TranslatePress is deliberately not handled. It translates rendered output
     * rather than storing per-language copies, so it already reaches these
     * strings on the page; registering them here would be a second translation of
     * the same text. Same reasoning as the sitemap filters, which are a no-op
     * there.
     *
     * @since 2.19.0
     *
     * @param mixed $settings Site Identity settings.
     * @return array<string,mixed>
     */
    public function translate_site_identity_text($settings): array {
        return $this->translate_keys((array) $settings, self::TRANSLATABLE_TEXT_KEYS);
    }

    /**
     * Translate the free-text schema settings for the current language (#1608).
     *
     * Filters `thinkrank_schema_settings`, which SEO_Manager applies in the one
     * accessor its front-end schema output reads the settings through. Same
     * provider rules as the Site Identity text.
     *
     * @param mixed $settings Site-wide schema settings.
     * @return array<string,mixed>
     */
    public function translate_schema_settings_text($settings): array {
        return $this->translate_keys((array) $settings, self::TRANSLATABLE_SCHEMA_KEYS);
    }

    /**
     * Swap the translated description into a deployed site-wide node (#1608).
     *
     * A deployed node is a snapshot written when the schema was saved, so it
     * holds the default-language description and translating the settings never
     * reaches it. The description is only replaced while it is still the one the
     * settings produced, in full or cut to the 160 characters the schema builder
     * keeps, so a description someone wrote into the node itself is left alone.
     *
     * @param mixed  $node        Deployed schema node.
     * @param string $schema_type Schema type the row is stored under.
     * @return mixed The node, with its description translated when it matches.
     */
    public function translate_deployed_site_schema($node, $schema_type = '') {
        unset($schema_type);

        if (!is_array($node) || !isset($node['description']) || !is_string($node['description'])) {
            return $node;
        }

        if ('wpml' !== $this->provider && 'polylang' !== $this->provider) {
            return $node;
        }

        $settings = $this->stored_schema_settings();
        $original = isset($settings['organization_description']) ? (string) $settings['organization_description'] : '';

        if ('' === trim($original)) {
            return $node;
        }

        $translated = $this->translate_string('organization_description', $original);

        if ($translated === $original) {
            return $node;
        }

        $original   = \ThinkRank\Core\Seo_Text::normalize_schema_text($original);
        $translated = \ThinkRank\Core\Seo_Text::normalize_schema_text($translated);

        // The cut form is compared as stored: normalising it would strip the
        // ellipsis the builder added, and it would never match again.
        if (\ThinkRank\Core\Seo_Text::normalize_schema_text($node['description']) === $original) {
            $node['description'] = $translated;
        } elseif ($node['description'] === \ThinkRank\Core\Seo_Text::trim_to_length($original, 160)) {
            $node['description'] = \ThinkRank\Core\Seo_Text::trim_to_length($translated, 160);
        }

        return $node;
    }

    /**
     * Run the given free-text keys through the active provider.
     *
     * @param array<string,mixed> $settings Settings to translate.
     * @param string[]            $keys     Keys holding free text.
     * @return array<string,mixed>
     */
    private function translate_keys(array $settings, array $keys): array {
        if ('wpml' !== $this->provider && 'polylang' !== $this->provider) {
            return $settings;
        }

        foreach ($keys as $key) {
            if (!isset($settings[$key])) {
                continue;
            }

            $original = (string) $settings[$key];

            if ('' === trim($original)) {
                continue;
            }

            $settings[$key] = $this->translate_string($key, $original);
        }

        return $settings;
    }

    /**
     * One string through the active provider's string API.
     *
     * Falls back to the original whenever the provider has no translation, which
     * is also what both APIs do, so a missing translation reads as the default
     * language rather than as an empty breadcrumb.
     *
     * @param string $key      Setting key, used as the string name.
     * @param string $original Value in the default language.
     * @return string
     */
    private function translate_string(string $key, string $original): string {
        if ('wpml' === $this->provider) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's documented API; prefixing it with thinkrank_ would read nothing. One line because phpcs:ignore covers the next line only, and the sniff reports the line the hook name is on.
            $translated = apply_filters('wpml_translate_single_string', $original, self::STRING_DOMAIN, $key);

            return is_string($translated) && '' !== $translated ? $translated : $original;
        }

        if (function_exists('pll__')) {
            $translated = pll__($original);

            return is_string($translated) && '' !== $translated ? $translated : $original;
        }

        return $original;
    }

    /**
     * The active provider slug (exposed for tests and debugging).
     *
     * @return string
     */
    public function get_provider(): string {
        return $this->provider;
    }

    /**
     * Emit hreflang alternates (when the provider isn't) and Open Graph locale
     * alternates for the current request.
     *
     * @return void
     */
    public function output_language_alternates(): void {
        if (!$this->is_translatable_view()) {
            return;
        }

        $languages = $this->get_alternates();
        if (count($languages) < 2) {
            // Nothing to cross-reference: a single language is not an alternate
            // of itself.
            return;
        }

        if ($this->should_output_hreflang()) {
            $this->print_hreflang($languages);
        }

        $this->print_og_locale_alternates($languages);
    }

    /**
     * Whether the current view maps onto a piece of translatable content.
     *
     * Search results, 404s and feeds have no meaningful per-language
     * counterpart, and emitting alternates there is noise at best.
     *
     * @return bool
     */
    private function is_translatable_view(): bool {
        $eligible = is_singular()
            || is_front_page()
            || is_home()
            || is_category()
            || is_tag()
            || is_tax();

        if (is_404() || is_search() || is_feed()) {
            $eligible = false;
        }

        /**
         * Filter whether ThinkRank emits language alternates for this request.
         *
         * @since 1.23.0
         *
         * @param bool $eligible Whether the current view is eligible.
         */
        return (bool) apply_filters('thinkrank_multilingual_output_alternates', $eligible);
    }

    /**
     * Whether ThinkRank should print hreflang itself.
     *
     * Defaults to false whenever the active plugin already prints them, so the
     * page never carries two competing sets.
     *
     * @return bool
     */
    private function should_output_hreflang(): bool {
        $provider_handles_it = $this->provider_outputs_hreflang();

        /**
         * Filter whether ThinkRank prints hreflang alternates.
         *
         * Defaults to true only when the active multilingual plugin has its own
         * hreflang output switched off. Force it to true to let ThinkRank own
         * the tags (remember to disable the provider's, or the page ends up
         * with duplicates).
         *
         * @since 1.23.0
         *
         * @param bool   $should   Whether ThinkRank should print hreflang.
         * @param string $provider Active provider slug.
         */
        return (bool) apply_filters(
            'thinkrank_multilingual_output_hreflang',
            !$provider_handles_it,
            $this->provider
        );
    }

    /**
     * Whether the active multilingual plugin already prints hreflang tags.
     *
     * @return bool
     */
    private function provider_outputs_hreflang(): bool {
        if ($this->provider === 'wpml') {
            // Observed during this very request (see note_provider_hreflang).
            // WPML gates its output behind must_render(), so a site can have
            // the setting enabled and still print nothing — in that case we
            // step in rather than leaving the page without alternates.
            return $this->provider_printed_hreflang;
        }

        // Polylang prints hreflang alternates on the front end with no setting
        // to turn them off. TranslatePress hooks its own
        // TRP_Url_Converter::add_hreflang_to_head() onto wp_head
        // unconditionally, and emits region-independent variants and x-default
        // on top — a second set from us would compete with all of it. Never
        // double up on either.
        return true;
    }

    /**
     * Translated alternates for the current request.
     *
     * @return array<int, array{code: string, locale: string, url: string, is_default: bool}>
     */
    private function get_alternates(): array {
        switch ($this->provider) {
            case 'wpml':
                $alternates = $this->get_wpml_alternates();
                break;
            case 'polylang':
                $alternates = $this->get_polylang_alternates();
                break;
            case 'translatepress':
                $alternates = $this->get_translatepress_alternates();
                break;
            default:
                $alternates = [];
        }

        /**
         * Filter the resolved language alternates before output.
         *
         * @since 1.23.0
         *
         * @param array  $alternates Resolved alternates.
         * @param string $provider   Active provider slug.
         */
        return (array) apply_filters('thinkrank_multilingual_alternates', $alternates, $this->provider);
    }

    /**
     * Resolve alternates from WPML.
     *
     * @return array<int, array{code: string, locale: string, url: string, is_default: bool}>
     */
    private function get_wpml_alternates(): array {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML/core hook, not ours to name.
        $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 1]);
        if (!is_array($languages) || empty($languages)) {
            return [];
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML/core hook, not ours to name.
        $default = (string) apply_filters('wpml_default_language', null);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML/core hook, not ours to name.
        $current = (string) apply_filters('wpml_current_language', null);
        $out     = [];

        foreach ($languages as $language) {
            $url = (string) ($language['url'] ?? '');
            if ($url === '') {
                continue;
            }

            $code = (string) ($language['language_code'] ?? $language['code'] ?? '');
            if ($code === '') {
                continue;
            }

            $out[] = [
                'code'       => $code,
                // WPML's admin-configurable hreflang tag; authoritative when set.
                'tag'        => (string) ($language['tag'] ?? ''),
                'locale'     => (string) ($language['default_locale'] ?? ''),
                'url'        => $url,
                'is_default' => $code === $default,
                'is_current' => $code === $current,
            ];
        }

        return $out;
    }

    /**
     * Resolve alternates from Polylang.
     *
     * @return array<int, array{code: string, locale: string, url: string, is_default: bool}>
     */
    private function get_polylang_alternates(): array {
        $languages = pll_the_languages([
            'raw'                    => 1,
            'hide_if_no_translation' => 1,
        ]);

        if (!is_array($languages) || empty($languages)) {
            return [];
        }

        $default = (string) pll_default_language('slug');
        $out     = [];

        foreach ($languages as $language) {
            $url = (string) ($language['url'] ?? '');
            if ($url === '' || !empty($language['no_translation'])) {
                continue;
            }

            $code = (string) ($language['slug'] ?? '');
            if ($code === '') {
                continue;
            }

            // The switcher's raw `locale` is the display form, which Polylang
            // 3.9 made the W3C tag (`es-ES`), and it no longer carries `w3c`
            // at all. Read both from the language object instead (#1592).
            // `facebook` is the Open Graph form Polylang keeps for every
            // language (`ca` becomes `ca_ES`); `locale` is the WordPress one.
            $object = $this->polylang_language($code);
            $locale = (string) ($object->facebook ?? '');
            if ($locale === '') {
                $locale = (string) ($object->locale ?? ($language['locale'] ?? ''));
            }

            $out[] = [
                'code'       => $code,
                // Polylang exposes a W3C-valid tag for exactly this purpose.
                'tag'        => (string) ($object->w3c ?? ($language['w3c'] ?? '')),
                'locale'     => $locale,
                'url'        => $url,
                'is_default' => $code === $default,
                'is_current' => !empty($language['current_lang']),
            ];
        }

        return $out;
    }

    /**
     * Polylang's own language object for a slug.
     *
     * @param string $slug Language slug.
     * @return object|null The PLL_Language, or null when it cannot be read.
     */
    private function polylang_language(string $slug) {
        if (!function_exists('PLL')) {
            return null;
        }

        // Since Polylang 3.7 `get_language()` is routed through
        // PLL_Model::__call(), which method_exists() does not see, so it
        // would report false on every current install (#1592 review).
        $polylang = PLL();
        if (!is_object($polylang) || empty($polylang->model) || !is_callable([$polylang->model, 'get_language'])) {
            return null;
        }

        $language = $polylang->model->get_language($slug);

        return is_object($language) ? $language : null;
    }

    /**
     * Resolve alternates from TranslatePress.
     *
     * TranslatePress has no public helper for "every published language and its
     * URL", so this reads the two components it exposes through its singleton:
     * `settings` for the published-language list, `url_converter` for the URL of
     * the current request in a given language.
     *
     * Its language codes are already locales (`en_US`, `de_DE`), which is why
     * `locale` and `code` carry the same value here — unlike Polylang, where the
     * slug and locale differ.
     *
     * @return array<int, array{code: string, locale: string, url: string, is_default: bool}>
     */
    private function get_translatepress_alternates(): array {
        $translatepress = $this->translatepress();
        if ($translatepress === null) {
            return [];
        }

        [$settings, $url_converter] = $translatepress;

        $languages = $settings['publish-languages'] ?? [];

        if (!is_array($languages) || empty($languages)) {
            return [];
        }

        $default = (string) ($settings['default-language'] ?? '');

        // TranslatePress tracks the language being rendered on a global rather
        // than through an accessor.
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- TranslatePress' own global; the name is theirs.
        global $TRP_LANGUAGE;
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- TranslatePress' own global; the name is theirs.
        $current = is_string($TRP_LANGUAGE) ? $TRP_LANGUAGE : '';

        $out = [];

        foreach ($languages as $language) {
            $language = (string) $language;
            if ($language === '') {
                continue;
            }

            // get_url_for_language() tags its return value so TranslatePress can
            // tell already-processed links apart during output rewriting. That
            // marker is internal and must never reach a href.
            $url = str_replace(
                '#TRPLINKPROCESSED',
                '',
                (string) $url_converter->get_url_for_language($language)
            );

            if ($url === '') {
                continue;
            }

            // `de_DE_formal` is a TranslatePress formality variant, not a real
            // locale — Open Graph and hreflang both reject it, and both formal
            // and informal resolve to the same language anyway.
            $locale = str_replace(['_formal', '_informal'], '', $language);

            $out[] = [
                'code'       => $language,
                // No admin-configurable hreflang tag; to_hreflang_code() falls
                // through to the locale, which is what TranslatePress prints.
                'tag'        => '',
                'locale'     => $locale,
                'url'        => $url,
                'is_default' => $language === $default,
                'is_current' => $language === $current,
            ];
        }

        return $out;
    }

    /**
     * TranslatePress' settings and URL converter, or null when it is not
     * running or no longer exposes them.
     *
     * TranslatePress has no public helper for "every published language and
     * its URL", so both are read off its singleton.
     *
     * @return array{0: array<string, mixed>, 1: object}|null
     */
    private function translatepress(): ?array {
        if (!class_exists('\TRP_Translate_Press')) {
            return null;
        }

        $trp = \TRP_Translate_Press::get_trp_instance();
        if (!is_object($trp) || !method_exists($trp, 'get_component')) {
            return null;
        }

        $settings_component = $trp->get_component('settings');
        $url_converter      = $trp->get_component('url_converter');

        if (!is_object($settings_component)
            || !is_object($url_converter)
            || !method_exists($settings_component, 'get_settings')
            || !method_exists($url_converter, 'get_url_for_language')
        ) {
            return null;
        }

        return [(array) $settings_component->get_settings(), $url_converter];
    }

    /**
     * Language versions of a sitemap entry on a TranslatePress site.
     *
     * TranslatePress serves every language from the one post, so the sitemap
     * only ever held the default-language URL. Its own sitemap support lives
     * in the paid SEO Pack and hooks Yoast, Rank Math and AIOSEO, not
     * ThinkRank, so a site moving to ThinkRank lost every translated URL from
     * its sitemap (#1423).
     *
     * The rows mirror TranslatePress' own add_hreflang_to_head(), so the
     * sitemap and the page head agree: the country tag per published language
     * (`trp_add_country_hreflang_tags`), the region-independent tag where it
     * is not already a country tag (`trp_add_region_independent_hreflang_tags`),
     * both through `trp_hreflang`, and x-default only when its advanced
     * setting names a language. Its exclusions apply too: "Exclude translated
     * links from sitemap" (`trp_disable_languages_sitemap`), `trp-exclude-hreflang`,
     * and "Do not translate certain paths" in both its exclude and include
     * forms.
     *
     * @since 2.21.2
     *
     * @param mixed $alternates Rows so far; an earlier answer is kept.
     * @param mixed $url        The entry's URL.
     * @return mixed
     */
    public function filter_sitemap_entry_alternates($alternates, $url) {
        if (!empty($alternates) || !is_string($url) || $url === '') {
            return $alternates;
        }

        $translatepress = $this->translatepress();
        if ($translatepress === null) {
            return $alternates;
        }

        [$settings, $url_converter] = $translatepress;

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress' own hook, not ours to name.
        if (apply_filters('trp_disable_languages_sitemap', false)) {
            return $alternates;
        }

        $languages = array_values(array_filter(array_map('strval', (array) ($settings['publish-languages'] ?? [])), 'strlen'));
        $default   = (string) ($settings['default-language'] ?? '');

        if (count($languages) < 2 || $default === '') {
            return $alternates;
        }

        // TranslatePress treats any request for a path containing "sitemap"
        // and ".xml" as one of its own sitemaps and refuses to convert a URL
        // without a path of its own, which is the homepage. A dynamically
        // served sitemap is exactly such a request, so the conversions run as
        // if for the site root, and the real value is put back after.
        $had_uri = isset($_SERVER['REQUEST_URI']);
        $uri     = $had_uri ? $_SERVER['REQUEST_URI'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- restored verbatim below, never used.
        $_SERVER['REQUEST_URI'] = '/';

        try {
            return $this->translatepress_rows($url, $languages, $default, $settings, $url_converter);
        } finally {
            if ($had_uri) {
                $_SERVER['REQUEST_URI'] = $uri;
            } else {
                unset($_SERVER['REQUEST_URI']);
            }
        }
    }

    /**
     * The most language versions a sitemap entry can have on a TranslatePress
     * site: one per published language, unless translated links are kept out
     * of the sitemap.
     *
     * The promotion estimate samples the homepage and the newest entries, and
     * "translate only these paths" can leave all of those untranslated while
     * listed pages still get every language (#1460).
     *
     * @since 2.21.2
     *
     * @param mixed $versions Versions found so far.
     * @return mixed
     */
    public function filter_sitemap_language_versions($versions) {
        $translatepress = $this->translatepress();
        if ($translatepress === null) {
            return $versions;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress' own hook, not ours to name.
        if (apply_filters('trp_disable_languages_sitemap', false)) {
            return $versions;
        }

        $languages = array_unique(array_filter(array_map('strval', (array) ($translatepress[0]['publish-languages'] ?? [])), 'strlen'));

        return count($languages) >= 2 ? max((int) $versions, count($languages)) : $versions;
    }

    /**
     * Build the hreflang rows for one URL from TranslatePress' converter.
     *
     * @param string               $url              The entry's URL.
     * @param string[]             $languages        Published languages.
     * @param string               $default_language Default language.
     * @param array<string, mixed> $settings         TranslatePress settings.
     * @param object               $url_converter    TranslatePress' TRP_Url_Converter.
     * @return array<int, array{hreflang: string, href: string}>
     */
    private function translatepress_rows(string $url, array $languages, string $default_language, array $settings, $url_converter): array {
        $url_for = static function (string $language) use ($url, $url_converter): string {
            // The marker TranslatePress appends to processed links is internal
            // and must never reach a href; passing '' asks for none.
            return str_replace('#TRPLINKPROCESSED', '', (string) $url_converter->get_url_for_language($language, $url, ''));
        };

        $original = $url_for($default_language);

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- TranslatePress' own hook, not ours to name.
        if ($original === '' || apply_filters('trp-exclude-hreflang', false, $original)) {
            return [];
        }

        if ($this->translatepress_path_excluded($original, $url_converter)) {
            return [];
        }

        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress' own hooks, not ours to name.
        $country     = (bool) apply_filters('trp_add_country_hreflang_tags', true);
        $independent = (bool) apply_filters('trp_add_region_independent_hreflang_tags', true);

        $rows          = [];
        $hrefs         = [];
        $country_tags  = [];
        $language_rows = [];
        $language_tags = [];

        foreach ($languages as $language) {
            $href = $url_for($language);
            if ($href === '') {
                continue;
            }

            $hrefs[$language] = $href;

            if ($country) {
                $tag            = (string) apply_filters('trp_hreflang', str_replace('_', '-', str_replace(['_formal', '_informal'], '', $language)), $language);
                $country_tags[] = $tag;
                $rows[]         = ['hreflang' => $tag, 'href' => $href];
            }

            if ($independent) {
                $tag = (string) apply_filters('trp_hreflang', explode('_', $language)[0], $language);
                if ($tag !== '' && !in_array($tag, $language_tags, true)) {
                    $language_tags[]            = $tag;
                    $language_rows[$language] = ['hreflang' => $tag, 'href' => $href];
                }
            }
        }

        // A region-independent tag is added only where no country tag already
        // says the same, as TranslatePress does in the page head.
        foreach ($language_rows as $row) {
            if (!in_array($row['hreflang'], $country_tags, true)) {
                $rows[] = $row;
            }
        }
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

        // Read from the option, like the path rules below, rather than from
        // the copy TranslatePress loaded when the request began.
        $advanced     = get_option('trp_advanced_settings', []);
        $x_default    = is_array($advanced) ? (string) ($advanced['enable_hreflang_xdefault'] ?? '') : '';
        $translatable = (array) ($settings['translation-languages'] ?? []);

        if ($x_default !== '' && $x_default !== 'disabled' && in_array($x_default, $translatable, true)) {
            $href = $hrefs[$x_default] ?? $url_for($x_default);
            if ($href !== '') {
                $rows[] = ['hreflang' => 'x-default', 'href' => $href];
            }
        }

        return $rows;
    }

    /**
     * Whether TranslatePress' "Do not translate certain paths" keeps a URL in
     * the default language only.
     *
     * Reuses TranslatePress' own matching functions, the way its SEO Pack
     * filters sitemap links, so a rule means the same thing in both places.
     *
     * @param string $original      The URL in the default language.
     * @param object $url_converter TranslatePress' TRP_Url_Converter.
     * @return bool
     */
    private function translatepress_path_excluded(string $original, $url_converter): bool {
        $advanced = get_option('trp_advanced_settings', []);
        $rule     = is_array($advanced) ? ($advanced['translateable_content'] ?? null) : null;

        if (!is_array($rule) || empty($rule['option']) || empty($rule['paths'])) {
            return false;
        }

        if (!function_exists('trp_dntcp_get_paths')
            || !function_exists('trp_test_current_slug')
            || !function_exists('trp_return_exclude_include_url')
            || !method_exists($url_converter, 'get_abs_home')
        ) {
            return false;
        }

        // Compared by path, below the site's own path. TranslatePress strips
        // its absolute home instead, but that one follows the request's
        // scheme, so a rebuild from cron or WP-CLI (http) never matched the
        // https URLs it was handed and no rule applied.
        $home_path = untrailingslashit((string) wp_parse_url((string) $url_converter->get_abs_home(), PHP_URL_PATH));
        $path      = (string) wp_parse_url($original, PHP_URL_PATH);
        $query     = (string) wp_parse_url($original, PHP_URL_QUERY);

        if ($home_path !== '' && strpos($path, $home_path) === 0) {
            $path = (string) substr($path, strlen($home_path));
        }

        $slug   = untrailingslashit($path) . ($query !== '' ? '?' . $query : '');
        $slugs  = [];
        trp_test_current_slug($slug, $slugs);
        $listed = (bool) trp_return_exclude_include_url(trp_dntcp_get_paths(), $slug, $slugs);

        if ($rule['option'] === 'exclude') {
            return $listed;
        }

        if ($rule['option'] === 'include') {
            return !$listed;
        }

        return false;
    }

    /**
     * Ask the sitemap to rebuild after a TranslatePress setting changed.
     *
     * @since 2.21.2
     * @return void
     */
    public function queue_sitemap_rebuild(): void {
        /**
         * Fires when what the sitemap lists as language versions has changed.
         *
         * @since 2.21.2
         */
        do_action('thinkrank_sitemap_alternates_changed');
    }

    /**
     * Print hreflang alternates plus x-default.
     *
     * @param array<int, array<string, mixed>> $languages Resolved alternates.
     * @return void
     */
    private function print_hreflang(array $languages): void {
        $default_url = '';

        foreach ($languages as $language) {
            $code = $this->to_hreflang_code($language);
            if ($code === '') {
                continue;
            }

            printf(
                '<link rel="alternate" hreflang="%1$s" href="%2$s" />' . "\n",
                esc_attr($code),
                esc_url((string) $language['url'])
            );

            if (!empty($language['is_default'])) {
                $default_url = (string) $language['url'];
            }
        }

        if ($default_url !== '') {
            printf(
                '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
                esc_url($default_url)
            );
        }
    }

    /**
     * Print `og:locale:alternate` for every language except the current one.
     *
     * @param array<int, array<string, mixed>> $languages Resolved alternates.
     * @return void
     */
    private function print_og_locale_alternates(array $languages): void {
        $current_locale = $this->get_current_locale();

        foreach ($languages as $language) {
            $locale = (string) $language['locale'];

            // Skip the language being viewed. Keyed off the provider's own
            // "current language" rather than get_locale(), which keeps
            // reporting the default locale when the active language has no
            // translation files installed.
            if ($locale === '' || !empty($language['is_current']) || $locale === $current_locale) {
                continue;
            }

            // Open Graph only reads xx_YY, so a provider's hyphenated tag
            // must not reach the page as-is (#1592).
            $locale = \ThinkRank\SEO\Social_Meta_Manager::normalize_og_locale($locale);
            if ($locale === '') {
                continue;
            }

            printf(
                '<meta property="og:locale:alternate" content="%s" />' . "\n",
                esc_attr($locale)
            );
        }
    }

    /**
     * Pick the hreflang value for a language, mirroring how the provider
     * itself would write it.
     *
     * Order matters: the provider's configured language tag wins, then the
     * locale, then the bare code — the same precedence WPML uses. A region is
     * never invented from the locale, because "de" and "de-DE" do not mean the
     * same thing: the former targets German speakers everywhere, the latter
     * only those in Germany, which would strand Austrian and Swiss readers.
     *
     * Formality suffixes are stripped first. `de_DE_formal` is a real WordPress
     * locale, and it is shaped just like a valid subtag sequence — so without
     * this it sailed through validation as `de-de-formal`, which is not a
     * language tag and which search engines discard. This affects every
     * provider, not just the one that surfaced it.
     *
     * @param array<string, mixed> $language Resolved language row.
     * @return string Normalized hreflang value, or '' when unusable.
     */
    private function to_hreflang_code(array $language): string {
        foreach (['tag', 'locale', 'code'] as $key) {
            $value = trim((string) ($language[$key] ?? ''));
            if ($value === '') {
                continue;
            }

            $value = strtolower(str_replace('_', '-', $value));
            $value = str_replace(['-formal', '-informal'], '', $value);

            if (preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $value)) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Resolve a sitemap entry's permalink in the post's own language.
     *
     * The sitemap query runs with suppress_filters pinned (see
     * filter_sitemap_query_args) so every language's rows are fetched — but
     * that also strips WPML's chance to contextualise the permalink, and the
     * debounced cron rebuild runs with no language context at all. Each
     * translation therefore resolved to the default-language URL: N sitemap
     * entries with different lastmod and images sharing one identical <loc>
     * (#409).
     *
     * WPML's stateless conversion API fixes it per row: look up the post's
     * own language, then ask wpml_permalink for the URL in that language.
     * Both are documented WPML hooks and no-op safely when absent. Polylang
     * needs none of this — its permalink filtering rides post_link, which
     * get_permalink() applies regardless of suppress_filters — and
     * TranslatePress translates rendered output without duplicating posts, so
     * its translated URLs come from filter_sitemap_entry_alternates() instead.
     *
     * thinkrank_sitemap_post_permalink is public, so an earlier callback can
     * hand over null or another non-string. That is read as '' so it cannot
     * fatal before the body runs (#1455).
     *
     * @since 2.0.1
     * @param mixed    $url  Permalink as WordPress resolved it, normally a string.
     * @param \WP_Post $post Post the entry describes.
     * @return string
     */
    public function localize_sitemap_permalink($url, \WP_Post $post): string {
        $url = is_scalar($url) ? (string) $url : '';

        if ($this->provider !== 'wpml') {
            return $url;
        }

        // WPML's own documented filters; the prefix rule does not apply to a
        // third-party hook we are consuming rather than declaring.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        $lang = apply_filters('wpml_element_language_code', null, [
            'element_id'   => $post->ID,
            'element_type' => 'post_' . $post->post_type,
        ]);

        if (!is_string($lang) || $lang === '') {
            return $url;
        }

        if ($this->is_front_page_translation($post)) {
            // A translation of the static front page lives at its language's
            // home, but get_permalink() hands back the bare default home URL
            // for it, and full resolution maps that URL straight back to the
            // front page and returns it unchanged. So the translated home was
            // missing and the default home <loc> appeared twice (#1196).
            // Convert the home URL itself, without resolving it to a post.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $localized = apply_filters('wpml_permalink', home_url('/'), $lang, false);
        } else {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $localized = apply_filters('wpml_permalink', $url, $lang, true);
        }

        return is_string($localized) && $localized !== '' ? $localized : $url;
    }

    /**
     * Tell the sitemap that a translation of the static front page is a front
     * page too.
     *
     * The sitemap only knows `page_on_front`, which is one ID in one language,
     * so every other language's front page was scored as an ordinary page
     * (yearly, normal priority) (#1196).
     *
     * @since 2.18.1
     * @param bool     $is_front Whether the sitemap already treats it as the front page.
     * @param \WP_Post $post     Post the entry describes.
     * @return bool
     */
    public function filter_sitemap_is_front_page($is_front, \WP_Post $post): bool {
        return (bool) $is_front || $this->is_front_page_translation($post);
    }

    /**
     * Pin the sitemap's homepage entry to the default-language front page.
     *
     * WPML and Polylang translate `page_on_front` into the request's language.
     * A rebuild in a translated context then excluded the translation from the
     * post walk instead of the default page, so the translated home never got
     * an entry and the bare home URL was listed twice (#1196).
     *
     * @since 2.18.1
     * @param int $front_id `page_on_front` as read in this request.
     * @return int
     */
    public function filter_sitemap_homepage_page_id($front_id): int {
        $front_id = (int) $front_id;
        if ($front_id <= 0) {
            return $front_id;
        }

        $source = 0;

        if ($this->provider === 'wpml') {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook, not ours to name.
            $default = apply_filters('wpml_default_language', null);
            if (is_string($default) && $default !== '') {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook, not ours to name.
                $source = (int) apply_filters('wpml_object_id', $front_id, 'page', false, $default);
            }
        } elseif ($this->provider === 'polylang' && function_exists('pll_get_post') && function_exists('pll_default_language')) {
            $default = pll_default_language();
            if (is_string($default) && $default !== '') {
                $source = (int) pll_get_post($front_id, $default);
            }
        }

        // No default-language translation: the page itself is the homepage.
        return $source > 0 ? $source : $front_id;
    }

    /**
     * Whether a post is the static front page in some language.
     *
     * Both sides are mapped to the default language before comparing:
     * WPML translates `page_on_front` into the current language, which is
     * whatever the request (or none, on cron) happens to carry.
     *
     * @since 2.18.1
     * @param \WP_Post $post Post to check.
     * @return bool
     */
    private function is_front_page_translation(\WP_Post $post): bool {
        if (get_option('show_on_front') !== 'page') {
            return false;
        }

        // Core only lets a page be the static front page.
        $front_id = (int) get_option('page_on_front');
        if ($front_id <= 0 || $post->post_type !== 'page') {
            return false;
        }

        if ((int) $post->ID === $front_id) {
            return true;
        }

        if ($this->provider === 'wpml') {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook, not ours to name.
            $default = apply_filters('wpml_default_language', null);
            if (!is_string($default) || $default === '') {
                return false;
            }

            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook, not ours to name.
            $post_source = (int) apply_filters('wpml_object_id', $post->ID, 'page', false, $default);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook, not ours to name.
            $front_source = (int) apply_filters('wpml_object_id', $front_id, 'page', false, $default);

            return $post_source > 0 && $post_source === $front_source;
        }

        if ($this->provider === 'polylang' && function_exists('pll_get_post_translations')) {
            $translations = array_map('intval', (array) pll_get_post_translations($front_id));

            return in_array((int) $post->ID, $translations, true);
        }

        return false;
    }

    /**
     * Widen a sitemap post query to every language.
     *
     * @param array<string, mixed> $args Query args.
     * @return array<string, mixed>
     */
    public function filter_sitemap_query_args(array $args): array {
        if ($this->provider === 'polylang') {
            // Polylang filters through parse_query, which suppress_filters does
            // not bypass. An empty language disables its language clause.
            $args['lang'] = '';
            return $args;
        }

        if ($this->provider === 'translatepress') {
            // Nothing to widen. TranslatePress translates rendered output
            // rather than creating a post per language, so the query already
            // returns every piece of content exactly once — and forcing WPML's
            // suppress_filters here would only override a caller's intent for
            // no benefit.
            return $args;
        }

        // WPML filters posts through the posts_* SQL filters, which get_posts()
        // already bypasses via its suppress_filters default — that default is
        // the only reason the sitemap sees every language today. Pin it so a
        // caller cannot quietly turn it off.
        //
        // Measured against WPML 4.9.5: setting suppress_filters => false cut the
        // sitemap down to the active language, and a 'lang' => 'all' argument
        // was ignored outright, so neither is used here.
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Dropping it narrows the sitemap to the active language under WPML; see the note above.
        $args['suppress_filters'] = true;

        return $args;
    }

    /**
     * Widen a sitemap term query to every language.
     *
     * @param array<string, mixed> $args Query args.
     * @return array<string, mixed>
     */
    public function filter_sitemap_term_query_args(array $args): array {
        if ($this->provider === 'polylang') {
            $args['lang'] = '';
        }

        // WPML does not language-filter get_terms() in the contexts the sitemap
        // runs in (verified against WPML 4.9.5), and it ignores 'lang' => 'all',
        // so there is nothing to add for it here. TranslatePress does not
        // duplicate terms per language at all, so likewise nothing to do.
        return $args;
    }
}
