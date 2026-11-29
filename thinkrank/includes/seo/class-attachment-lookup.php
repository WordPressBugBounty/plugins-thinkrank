<?php
/**
 * Which attachment an image URL belongs to, asked at most once.
 *
 * @package ThinkRank
 * @since   2.12.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Resolves image URLs to attachments without paying for it per call.
 *
 * attachment_url_to_postid() is one uncached query that reads every
 * `_wp_attached_file` row, and it only recognises the ORIGINAL upload: the URL
 * of a generated size (`photo-1024x768.jpg`) returns 0. Open Graph, Twitter,
 * schema, oEmbed and Image SEO each called it directly, mostly with the `large`
 * URL of a featured image whose ID they had been holding a moment earlier — so
 * a page paid for the same query several times and never got an answer (#847).
 *
 * Three ways to an ID, cheapest first:
 *
 * - **remember()** — the caller built the URL from an attachment ID, so it
 *   says so and nothing downstream has to ask.
 * - **a hint** — an ID read from markup (`wp-image-123`). Believed only when
 *   that attachment really owns the file the URL names.
 * - **the database** — one query, cached, that asks for the URL as written and
 *   for the original behind it if it looks like a generated size.
 *
 * @since 2.12.0
 */
class Attachment_Lookup {

    /**
     * Object-cache group. ThinkRank's own, so "purge caches" clears it.
     *
     * @since 2.12.0
     * @var string
     */
    private const CACHE_GROUP = 'thinkrank';

    /**
     * Group whose last_changed salts the cached answers.
     *
     * A URL's attachment only changes when an attachment does. The posts
     * group's last_changed, which salted these keys before, moves on every
     * post save anywhere on the site, so with a persistent object cache one
     * edited draft threw away every cached answer (#1739). This group is moved
     * only by the listeners in register_listeners().
     *
     * @since 2.23.2
     * @var string
     */
    private const SALT_GROUP = 'thinkrank_attachments';

    /**
     * Most paths asked for in one query.
     *
     * A page of builder markup can carry a hundred images, each with up to
     * four candidate files. The IN list is split so no single statement grows
     * with the page.
     *
     * @since 2.23.2
     * @var int
     */
    private const PATHS_PER_QUERY = 200;

    /**
     * What core appends to the stored file when it replaces an upload: a
     * downscaled copy of an image over the big-image threshold, or one turned
     * upright from its EXIF orientation. The generated sizes are still named
     * after the file as uploaded, so `photo-1024x683.jpg` belongs to
     * `photo-scaled.jpg` and stripping the dimensions alone misses it.
     *
     * @since 2.12.0
     * @var string[]
     */
    private const REPLACED_ORIGINAL_SUFFIXES = ['-scaled', '-rotated'];

    /**
     * URLs whose attachment the caller already knew, for this request.
     *
     * @since 2.12.0
     * @var array<string, int>
     */
    private static array $known = [];

    /**
     * Record the attachment a URL was built from.
     *
     * @since 2.12.0
     *
     * @param string $url           Image URL, exactly as it will be asked about.
     * @param int    $attachment_id Attachment it came from.
     * @return void
     */
    public static function remember(string $url, int $attachment_id): void {
        if ('' !== $url && $attachment_id > 0) {
            self::$known[$url] = $attachment_id;
        }
    }

    /**
     * Forget everything remembered for this request.
     *
     * @since 2.12.0
     * @return void
     */
    public static function forget(): void {
        self::$known = [];
    }

    /**
     * Retire every cached answer when the library changes.
     *
     * Runs on every request (attachments are added and edited from the admin,
     * REST, WP-CLI and cron), and costs nothing until an attachment moves.
     *
     * @since 2.23.2
     * @return void
     */
    public static function register_listeners(): void {
        // wp_insert_attachment(), wp_update_post() and wp_delete_attachment()
        // all end in clean_post_cache().
        add_action('clean_post_cache', [self::class, 'on_clean_post_cache'], 10, 2);

        // update_attached_file() writes the meta without cleaning the post.
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [self::class, 'on_post_meta_change'], 10, 3);
        }
    }

    /**
     * @since 2.23.2
     * @param int   $post_id Post whose cache was cleaned.
     * @param mixed $post    The post object.
     * @return void
     */
    public static function on_clean_post_cache($post_id, $post = null): void {
        if ($post instanceof \WP_Post && 'attachment' === $post->post_type) {
            self::library_changed();
        }
    }

    /**
     * @since 2.23.2
     * @param mixed $meta_ids  Meta row ID(s).
     * @param mixed $object_id Post ID.
     * @param mixed $meta_key  Meta key.
     * @return void
     */
    public static function on_post_meta_change($meta_ids, $object_id, $meta_key): void {
        if ('_wp_attached_file' === $meta_key) {
            self::library_changed();
        }
    }

    /**
     * Move the salt, so every cached URL is asked about again.
     *
     * @since 2.23.2
     * @return void
     */
    public static function library_changed(): void {
        wp_cache_delete('last_changed', self::SALT_GROUP);
        self::forget();
    }

    /**
     * Resolve many image URLs at once, before they are asked about one by one.
     *
     * A page of content asked id_from_url() once per image, and each answer
     * not in the cache was its own scan of `_wp_attached_file`, followed by a
     * post and a meta query for the attachment it found (#1739). This answers
     * every URL with at most one scan per PATHS_PER_QUERY candidate files, and
     * loads every attachment found, with its meta, in one more round. After
     * it, id_from_url() for any of these URLs is answered from memory, and
     * get_post() / get_post_meta() for their attachments from the cache.
     *
     * @since 2.23.2
     *
     * @param array<int, array{url:string, hint?:int}> $images URLs with an
     *        optional attachment ID the markup claims (see hint_from_markup()).
     * @return void
     */
    public static function prime(array $images): void {
        $hinted = [];
        $asked  = [];

        foreach ($images as $image) {
            $url  = trim((string) ($image['url'] ?? ''));
            $hint = (int) ($image['hint'] ?? 0);

            if ('' === $url || self::is_known($url, $hint) || isset($asked[$url])) {
                continue;
            }

            $asked[$url] = $hint;

            if ($hint > 0) {
                $hinted[$hint] = $hint;
            }
        }

        if ([] === $asked) {
            return;
        }

        // The hint check reads each attachment's metadata. One round for all
        // of them instead of one meta query per image.
        if ([] !== $hinted) {
            _prime_post_caches(array_values($hinted), false, true);
        }

        $unresolved = [];

        foreach ($asked as $url => $hint) {
            if ($hint > 0 && null !== self::listed_file($hint, $url)) {
                self::$known[$url] = $hint;
                continue;
            }

            $unresolved[] = $url;
        }

        $found = self::resolve($unresolved);

        foreach ($found as $url => $attachment_id) {
            self::$known[$url] = $attachment_id;
        }

        $ids = array_values(array_unique(array_filter($found)));

        if ([] !== $ids) {
            _prime_post_caches($ids, false, true);
        }
    }

    /**
     * Attachment ID named by a `wp-image-{ID}` class, or 0.
     *
     * The editor puts it on every image it inserts. It is a claim made by
     * markup, not a fact: content copied from another site carries that site's
     * IDs. Pass it to id_from_url() as the hint, which checks it.
     *
     * @since 2.12.0
     *
     * @param string $html An `<img>` tag, or just its class attribute value.
     * @return int
     */
    public static function hint_from_markup(string $html): int {
        if (preg_match('/(?<![\w-])wp-image-(\d+)(?![\w-])/', $html, $match)) {
            return (int) $match[1];
        }

        return 0;
    }

    /**
     * Attachment ID behind an image URL, or 0 when it is not in the library.
     *
     * @since 2.12.0
     *
     * @param string $url  Image URL, original or a generated size.
     * @param int    $hint Optional. An ID the markup claims; verified before use.
     * @return int
     */
    public static function id_from_url(string $url, int $hint = 0): int {
        $url = trim($url);

        if ('' === $url) {
            return 0;
        }

        if (self::is_known($url, $hint)) {
            return self::$known[$url];
        }

        if ($hint > 0 && null !== self::listed_file($hint, $url)) {
            self::$known[$url] = $hint;

            return $hint;
        }

        $attachment_id = self::resolve([$url])[$url] ?? 0;

        // Remembered for the rest of the request, misses included: the same
        // image is often asked about by several features on one page.
        // library_changed() forgets it if the library moves meanwhile.
        self::$known[$url] = $attachment_id;

        return $attachment_id;
    }

    /**
     * Whether this request already has the answer for a URL.
     *
     * A remembered miss does not stand in the way of a hint: the URL may be
     * asked about first without one (by social meta, say) and then with the
     * `wp-image-{ID}` its markup carries.
     *
     * @since 2.23.2
     * @param string $url  Image URL.
     * @param int    $hint ID the markup claims, or 0.
     * @return bool
     */
    private static function is_known(string $url, int $hint): bool {
        return isset(self::$known[$url]) && (self::$known[$url] > 0 || $hint <= 0);
    }

    /**
     * Answer URLs from the object cache, and the rest from the database.
     *
     * Salted with this class's own last_changed, which moves only when an
     * attachment is added, edited or deleted, or its file is replaced. An
     * upload therefore retires a cached miss, and a deletion a cached hit,
     * while saving an ordinary post leaves every answer in place (#1739).
     *
     * @since 2.23.2
     * @param array<int, string> $urls Trimmed, non-empty image URLs.
     * @return array<string, int> URL => attachment ID, 0 when not in the library.
     */
    private static function resolve(array $urls): array {
        if ([] === $urls) {
            return [];
        }

        $salt = wp_cache_get_last_changed(self::SALT_GROUP);
        $keys = [];

        foreach ($urls as $url) {
            $keys[$url] = 'attachment_id:' . md5($url) . ':' . $salt;
        }

        $cached  = wp_cache_get_multiple(array_values($keys), self::CACHE_GROUP);
        $answers = [];
        $missing = [];

        foreach ($keys as $url => $key) {
            if (isset($cached[$key]) && false !== $cached[$key]) {
                $answers[$url] = (int) $cached[$key];
            } else {
                $missing[] = $url;
            }
        }

        foreach (self::query($missing) as $url => $attachment_id) {
            $answers[$url] = $attachment_id;

            // Misses are stored too: an image hosted elsewhere is the URL that
            // would otherwise be asked about on every view.
            wp_cache_set($keys[$url], $attachment_id, self::CACHE_GROUP, DAY_IN_SECONDS);
        }

        return $answers;
    }

    /**
     * Dimensions and type of the file a URL points at.
     *
     * An attachment's own metadata describes the original. The URL being
     * published is often a generated size, and announcing the original's
     * 2000x1500 beside a 1024x768 file gives a consumer numbers to lay a card
     * out with that the image does not match.
     *
     * @since 2.12.0
     *
     * @param int    $attachment_id Attachment the URL belongs to.
     * @param string $url           The URL being described.
     * @return array{width:int, height:int, type:string} Zero dimensions when
     *                                                   unknown (vectors too).
     */
    public static function describe(int $attachment_id, string $url): array {
        // No attachment, nothing to describe. Without this the `-WxH` fallback
        // below would read a size out of the file name of a URL that is not in
        // the library at all — a remote `photo-1024x768.jpg` would be published
        // as 1024x768 on the word of its name. Every caller checks
        // id_from_url() first, so this only holds the contract for the next one.
        if ($attachment_id <= 0) {
            return ['width' => 0, 'height' => 0, 'type' => ''];
        }

        $type = (string) get_post_mime_type($attachment_id);
        $file = self::listed_file($attachment_id, $url);

        if (null !== $file) {
            return [
                'width'  => $file['width'],
                'height' => $file['height'],
                'type'   => '' !== $file['type'] ? $file['type'] : $type,
            ];
        }

        // A generated size the metadata no longer lists (thumbnails were
        // regenerated since the URL was written) still states its dimensions
        // in its name.
        if (preg_match('/-(\d+)x(\d+)\.[a-zA-Z0-9]+$/', self::path($url), $match)) {
            return [
                'width'  => (int) $match[1],
                'height' => (int) $match[2],
                'type'   => $type,
            ];
        }

        $meta = wp_get_attachment_metadata($attachment_id);

        return [
            'width'  => is_array($meta) && isset($meta['width']) ? (int) $meta['width'] : 0,
            'height' => is_array($meta) && isset($meta['height']) ? (int) $meta['height'] : 0,
            'type'   => $type,
        ];
    }

    /**
     * Ask the database once for every file the URLs could be.
     *
     * This is attachment_url_to_postid() with an IN list where core has one
     * value: the same normalisation, the same table, the same two filters.
     * Asking core itself once per candidate would cost a generated-size URL
     * that is not in the library four of the scans this class exists to avoid,
     * and asking once per URL would cost a page one scan per image (#1739).
     *
     * For each URL the file as written has priority: an upload the author
     * named `banner-1200x630.jpg` is an original, and must not be mistaken for
     * a size of some other `banner.jpg`.
     *
     * @since 2.12.0
     * @since 2.23.2 Takes many URLs and answers them in one scan.
     * @param array<int, string> $urls Image URLs.
     * @return array<string, int> URL => attachment ID.
     */
    private static function query(array $urls): array {
        $answers = [];
        $paths   = [];
        $wanted  = [];

        foreach ($urls as $url) {
            /** This filter is documented in wp-includes/media.php */
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, applied for parity with attachment_url_to_postid().
            $pre = apply_filters('pre_attachment_url_to_postid', null, $url);

            if (null !== $pre) {
                $answers[$url] = (int) $pre;
                continue;
            }

            $paths[$url] = self::candidate_paths($url);

            foreach ($paths[$url] as $path) {
                $wanted[(string) $path] = true;
            }
        }

        $stored = [];

        foreach (array_chunk(array_map('strval', array_keys($wanted)), self::PATHS_PER_QUERY) as $chunk) {
            // Two attachments with one file: the first row, as in core.
            $stored += self::stored_paths($chunk);
        }

        foreach ($paths as $url => $candidates) {
            /** This filter is documented in wp-includes/media.php */
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, applied for parity with attachment_url_to_postid().
            $answers[$url] = (int) apply_filters('attachment_url_to_postid', self::pick($candidates, $stored), $url);
        }

        return $answers;
    }

    /**
     * The attachment storing the first candidate found, or 0.
     *
     * @since 2.23.2
     * @param array<int, string> $candidates One URL's candidate paths, most likely first.
     * @param array<string, int> $stored     meta_value => attachment ID, for every URL asked.
     * @return int
     */
    private static function pick(array $candidates, array $stored): int {
        foreach ($candidates as $path) {
            if (isset($stored[$path])) {
                return $stored[$path];
            }
        }

        // MySQL matched case-insensitively and nothing matched exactly, which
        // core resolves the same way: take what the database found.
        foreach ($candidates as $path) {
            foreach ($stored as $meta_value => $stored_id) {
                if (0 === strcasecmp((string) $meta_value, $path)) {
                    return $stored_id;
                }
            }
        }

        return 0;
    }

    /**
     * What `_wp_attached_file` could hold for this URL, most likely first.
     *
     * The first entry is what core itself would ask for: the URL relative to
     * the uploads directory, or the URL untouched when it is not under it. A
     * `-WxH` suffix adds the original it would have been generated from, and
     * the `-scaled` / `-rotated` copies core stores in the original's place.
     *
     * @since 2.12.0
     * @param string $url Image URL.
     * @return array<int, string>
     */
    private static function candidate_paths(string $url): array {
        $dir  = wp_get_upload_dir();
        $path = $url;

        // Core forces the URL's scheme to the uploads directory's, so an http
        // URL still finds a file the site serves over https.
        $site_scheme = wp_parse_url((string) ($dir['url'] ?? ''), PHP_URL_SCHEME);
        $url_scheme  = wp_parse_url($path, PHP_URL_SCHEME);

        if (is_string($url_scheme) && is_string($site_scheme) && $url_scheme !== $site_scheme) {
            $path = $site_scheme . substr($path, strlen($url_scheme));
        }

        $base = (string) ($dir['baseurl'] ?? '') . '/';

        if ('/' !== $base && 0 === strpos($path, $base)) {
            $path = substr($path, strlen($base));
        }

        $paths    = [$path];
        $original = preg_replace('/-\d+x\d+(?=\.[a-zA-Z0-9]+$)/', '', $path);

        if (is_string($original) && $original !== $path) {
            $paths[] = $original;

            foreach (self::REPLACED_ORIGINAL_SUFFIXES as $suffix) {
                $replaced = preg_replace('/(?=\.[a-zA-Z0-9]+$)/', $suffix, $original, 1);

                if (is_string($replaced)) {
                    $paths[] = $replaced;
                }
            }
        }

        return $paths;
    }

    /**
     * Which of the paths the library stores, as meta_value => attachment ID.
     *
     * @since 2.12.0
     * @param array<int, string> $paths Candidate `_wp_attached_file` values.
     * @return array<string, int>
     */
    private static function stored_paths(array $paths): array {
        global $wpdb;

        $placeholders = implode(', ', array_fill(0, count($paths), '%s'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is one %s per path, built above; the sniff cannot count through the variable.
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ({$placeholders})",
                $paths
            )
        );

        $stored = [];

        foreach ((array) $rows as $row) {
            if (!isset($row->meta_value, $row->post_id)) {
                continue;
            }

            // Two attachments with one file: the first row, as in core.
            if (!isset($stored[(string) $row->meta_value])) {
                $stored[(string) $row->meta_value] = (int) $row->post_id;
            }
        }

        return $stored;
    }

    /**
     * The metadata entry for the file a URL names, if this attachment has one.
     *
     * Doubles as the ownership check for a hinted ID: an attachment owns a URL
     * when the URL ends in a file its metadata lists, directory included.
     *
     * @since 2.12.0
     *
     * @param int    $attachment_id Attachment to look in.
     * @param string $url           Image URL.
     * @return array{width:int, height:int, type:string}|null Null when the
     *                                                        attachment lists no such file.
     */
    private static function listed_file(int $attachment_id, string $url): ?array {
        $meta = wp_get_attachment_metadata($attachment_id);

        if (!is_array($meta) || empty($meta['file']) || !is_string($meta['file'])) {
            return null;
        }

        $path = self::path($url);
        $dir  = dirname($meta['file']);
        $dir  = '.' === $dir ? '/' : '/' . $dir . '/';

        if (self::ends_with($path, $dir . wp_basename($meta['file']))) {
            return [
                'width'  => (int) ($meta['width'] ?? 0),
                'height' => (int) ($meta['height'] ?? 0),
                'type'   => '',
            ];
        }

        foreach ((array) ($meta['sizes'] ?? []) as $size) {
            if (!is_array($size) || empty($size['file'])) {
                continue;
            }

            if (self::ends_with($path, $dir . $size['file'])) {
                return [
                    'width'  => (int) ($size['width'] ?? 0),
                    'height' => (int) ($size['height'] ?? 0),
                    'type'   => (string) ($size['mime-type'] ?? ''),
                ];
            }
        }

        // The file as uploaded, kept beside a -scaled or -rotated replacement.
        // Its dimensions are not recorded — the metadata's are the replacement's.
        if (!empty($meta['original_image']) && self::ends_with($path, $dir . $meta['original_image'])) {
            return ['width' => 0, 'height' => 0, 'type' => ''];
        }

        return null;
    }

    /**
     * The decoded path of a URL, which is what metadata file names compare to.
     *
     * @since 2.12.0
     * @param string $url Image URL.
     * @return string
     */
    private static function path(string $url): string {
        $path = wp_parse_url($url, PHP_URL_PATH);

        return is_string($path) ? rawurldecode($path) : '';
    }

    /**
     * @since 2.12.0
     * @param string $haystack String to look in.
     * @param string $needle   Ending to look for.
     * @return bool
     */
    private static function ends_with(string $haystack, string $needle): bool {
        return '' !== $needle && substr($haystack, -strlen($needle)) === $needle;
    }
}
