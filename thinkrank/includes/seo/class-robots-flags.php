<?php
/**
 * One rule for the index / noindex pair in stored robots flags.
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 2.26.2
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Index and noindex are one choice stored as two booleans.
 *
 * Every robots writer (the post metabox, update-post-seo, the post meta REST
 * field, Global Robots Meta and the content-type matrix) accepted both flags as
 * true and stored them. The editor then showed Index and No Index both ticked,
 * while the page printed noindex, because the front end decides on `noindex`
 * alone (#1820). Term SEO already stored the pair this way since 2.16.0.
 *
 * Noindex wins, so storing the pair this way never changes what a page prints.
 *
 * @since 2.26.2
 */
final class Robots_Flags {

    /**
     * Turn `index` off when `noindex` is on.
     *
     * Only an `index` that is present is changed, so a partial patch stays
     * partial: `{"noindex": true}` is returned as it came.
     *
     * @param array<string, mixed> $flags Robots flags.
     * @return array<string, mixed> The same flags, with no index / noindex conflict.
     */
    public static function resolve(array $flags): array {
        if (!empty($flags['noindex']) && array_key_exists('index', $flags)) {
            $flags['index'] = false;
        }

        return $flags;
    }

    /**
     * Lay a patch of flags over stored ones, the way the robots checkboxes do.
     *
     * Turning No Index on turns Index off, and turning Index on turns No Index
     * off. Turning either off leaves the other as it was. A patch that turns
     * both on keeps No Index, as the page would. A plain array_merge() kept
     * `{"noindex": true}` beside a stored `"index": true`, and kept a stored
     * `"noindex": true` beside a sent `{"index": true}`.
     *
     * @param array<string, mixed> $stored Flags already stored, or the defaults.
     * @param array<string, mixed> $patch  Flags being saved.
     * @return array<string, mixed> Merged flags with no index / noindex conflict.
     */
    public static function apply_patch(array $stored, array $patch): array {
        $merged = array_merge($stored, $patch);

        if (!empty($patch['noindex'])) {
            $merged['index'] = false;
        } elseif (!empty($patch['index'])) {
            $merged['noindex'] = false;
        }

        return self::resolve($merged);
    }

    /**
     * {@see self::resolve()} for flags stored as a JSON string.
     *
     * Anything that is not a JSON object is returned unchanged.
     *
     * @param string $json Encoded robots flags.
     * @return string Encoded flags with no index / noindex conflict.
     */
    public static function resolve_json(string $json): string {
        if ($json === '') {
            return $json;
        }

        $flags = json_decode($json, true);
        if (!is_array($flags)) {
            return $json;
        }

        $resolved = self::resolve($flags);
        if ($resolved === $flags) {
            return $json;
        }

        $encoded = wp_json_encode($resolved);

        return is_string($encoded) ? $encoded : $json;
    }
}
