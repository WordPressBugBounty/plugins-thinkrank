<?php

/**
 * Legacy Sitemap Backfill
 *
 * One-time repair for sites migrated from SEOPress before the migration
 * remembered SEOPress's sitemap URL.
 *
 * @package ThinkRank\Admin\Importers
 * @since 2.28.0
 */

declare(strict_types=1);

namespace ThinkRank\Admin\Importers;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Legacy Sitemap Backfill Class
 *
 * SEOPress serves its sitemap index at `/sitemaps.xml`, the URL its users
 * submitted to Search Console. Since #1837 the SEOPress exporter hands that
 * name to the migration, which stores it in
 * Snapshot_Migrator::LEGACY_SITEMAPS_OPTION, and
 * SEO_Manager::redirect_legacy_sitemap_requests() then sends the 404 to
 * ThinkRank's sitemap. A site migrated by an earlier version never stored it,
 * and an import never replaces what is already there, so running it again is
 * the only way the name gets in. This adds it once for those sites.
 *
 * @since 2.28.0
 */
class Legacy_Sitemap_Backfill {

    /**
     * Marker for the one-time run. Autoloaded, so the check on each admin
     * request costs no query.
     *
     * @var string
     */
    public const MARKER_OPTION = 'thinkrank_legacy_sitemaps_backfill';

    /**
     * Migration source this repairs.
     *
     * @var string
     */
    private const PLUGIN = 'seopress';

    /**
     * SEOPress's sitemap settings, left in place until the migration's cleanup.
     *
     * @var string
     */
    private const SEOPRESS_SITEMAP_OPTION = 'seopress_xml_sitemap_option_name';

    /**
     * The sitemap index SEOPress publishes (src/Actions/Sitemap/Router.php).
     *
     * @var string
     */
    private const SEOPRESS_INDEX = 'sitemaps.xml';

    /**
     * Run the backfill once per site.
     *
     * The marker is written before the work: what this reads does not change
     * between admin requests, so a second run would only repeat the answer.
     *
     * @since 2.28.0
     *
     * @return void
     */
    public static function maybe_run(): void {
        if (get_option(self::MARKER_OPTION)) {
            return;
        }

        update_option(self::MARKER_OPTION, time(), true);

        self::run();
    }

    /**
     * Store SEOPress's index name when this site was migrated from SEOPress
     * while its sitemap was on.
     *
     * @since 2.28.0
     *
     * @return bool True when the name was added.
     */
    public static function run(): bool {
        if (!self::migrated_from_seopress() || !self::seopress_sitemap_was_on()) {
            return false;
        }

        $stored = get_option(Snapshot_Migrator::LEGACY_SITEMAPS_OPTION, []);
        $stored = is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];

        if (in_array(self::SEOPRESS_INDEX, $stored, true)) {
            return false;
        }

        $stored[] = self::SEOPRESS_INDEX;

        return update_option(Snapshot_Migrator::LEGACY_SITEMAPS_OPTION, $stored, false);
    }

    /**
     * Whether SEOPress data reached this site through the migration.
     *
     * A finished SEOPress snapshot is kept after the source data is cleaned
     * up. Without one, the `_thinkrank_imported_from` audit trail on posts and
     * terms tells the same story.
     *
     * @return bool
     */
    private static function migrated_from_seopress(): bool {
        $manifest = Snapshot_Store::get_manifest(self::PLUGIN);
        if (is_array($manifest) && 'complete' === ($manifest['status'] ?? '')) {
            return true;
        }

        return in_array(self::PLUGIN, Date_Variable_Repair::imported_sources(), true);
    }

    /**
     * Whether SEOPress was publishing `/sitemaps.xml`.
     *
     * SEOPress's own option is read first, then the settings the snapshot
     * captured from it. When both are gone (cleaned up, no snapshot), the
     * answer is SEOPress's default, which has the sitemap on
     * (src/Actions/Options/Init.php). The redirect only ever answers a request
     * that would otherwise 404, so assuming on costs nothing on a site where
     * it was off.
     *
     * @return bool
     */
    private static function seopress_sitemap_was_on(): bool {
        $option = get_option(self::SEOPRESS_SITEMAP_OPTION, null);
        if (is_array($option)) {
            return !empty($option['seopress_xml_sitemap_general_enable']);
        }

        $chunk = Snapshot_Store::read_chunk(self::PLUGIN, 'settings', 1);
        $sitemap = is_array($chunk) ? ($chunk[0]['extended']['sitemap_settings'] ?? null) : null;
        if (is_array($sitemap) && !empty($sitemap['has_data'])) {
            return !empty($sitemap['enabled']);
        }

        return true;
    }
}
