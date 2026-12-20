<?php

/**
 * Paired ACF fields as an alt text source for Image SEO
 *
 * An admin pairs an ACF Image field with an ACF Text or Text Area field. On a
 * post where the Image field holds an attachment and the Text field holds a
 * description, that description becomes the alt text of the matching image
 * when the image is rendered without alt text (#1869).
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 2.28.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Paired ACF fields as an alt text source.
 *
 * Only top-level fields of registered field groups are offered and read.
 * Sub fields of a Group, Repeater or Flexible Content field are stored under
 * a prefixed meta name per row, so a pair cannot name one of them.
 *
 * @since 2.28.0
 */
final class Acf_Image_Alt {

    /**
     * Image SEO setting that holds the pairs.
     *
     * @var string
     */
    public const SETTING = 'acf_alt_pairs';

    /**
     * Most pairs kept. Each pair costs two meta reads per rendered post.
     *
     * @var int
     */
    public const MAX_PAIRS = 20;

    /**
     * ACF field types offered as the image side of a pair.
     *
     * @var string[]
     */
    public const IMAGE_TYPES = ['image'];

    /**
     * ACF field types offered as the text side of a pair.
     *
     * @var string[]
     */
    public const TEXT_TYPES = ['text', 'textarea'];

    /**
     * Resolved maps per post for this request, keyed by "post_id|pairs hash".
     *
     * @var array<string, array<int, string>>
     */
    private static array $maps = [];

    /**
     * Whether ACF is loaded with the functions this feature uses.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return function_exists('get_field')
            && function_exists('acf_get_field_groups')
            && function_exists('acf_get_fields');
    }

    /**
     * Reduce a submitted value to a clean list of pairs.
     *
     * Keeps only rows that name both fields by ACF field key, drops repeats of
     * the same pair, and keeps at most MAX_PAIRS.
     *
     * @param mixed $value Submitted value.
     * @return array<int, array{image_field: string, text_field: string}>
     */
    public static function normalize_pairs($value): array {
        if (!is_array($value)) {
            return [];
        }

        $pairs = [];
        $seen  = [];

        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }

            $image = self::field_key($row['image_field'] ?? '');
            $text  = self::field_key($row['text_field'] ?? '');

            if ('' === $image || '' === $text) {
                continue;
            }

            $id = $image . '|' . $text;
            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $pairs[]   = [
                'image_field' => $image,
                'text_field'  => $text,
            ];

            if (count($pairs) >= self::MAX_PAIRS) {
                break;
            }
        }

        return $pairs;
    }

    /**
     * An ACF field key, or '' when the value is not one.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function field_key($value): string {
        if (!is_string($value)) {
            return '';
        }

        $key = sanitize_key($value);

        return 1 === preg_match('/^field_[a-z0-9_-]+$/', $key) ? $key : '';
    }

    /**
     * The fields an admin can pick from, grouped by side.
     *
     * @return array{active: bool, image_fields: array<int, array{key: string, label: string, name: string, group: string}>, text_fields: array<int, array{key: string, label: string, name: string, group: string, type: string}>}
     */
    public static function available_fields(): array {
        $out = [
            'active'       => self::is_available(),
            'image_fields' => [],
            'text_fields'  => [],
        ];

        if (!$out['active']) {
            return $out;
        }

        $groups = acf_get_field_groups();

        foreach ((array) $groups as $group) {
            if (!is_array($group) || empty($group['key'])) {
                continue;
            }

            $fields = acf_get_fields($group['key']);

            foreach ((array) $fields as $field) {
                if (!is_array($field) || empty($field['key']) || empty($field['type'])) {
                    continue;
                }

                $key = self::field_key((string) $field['key']);
                if ('' === $key) {
                    continue;
                }

                $row = [
                    'key'   => $key,
                    'label' => sanitize_text_field((string) ($field['label'] ?? '')),
                    'name'  => sanitize_text_field((string) ($field['name'] ?? '')),
                    'group' => sanitize_text_field((string) ($group['title'] ?? '')),
                ];

                if (in_array($field['type'], self::IMAGE_TYPES, true)) {
                    $out['image_fields'][] = $row;
                } elseif (in_array($field['type'], self::TEXT_TYPES, true)) {
                    $out['text_fields'][] = $row + ['type' => (string) $field['type']];
                }
            }
        }

        return $out;
    }

    /**
     * Pairs that name a field ACF does not offer on its side, when ACF is active.
     *
     * @param array<int, array{image_field: string, text_field: string}> $pairs Normalized pairs.
     * @return string[] Field keys that are unknown or of the wrong type.
     */
    public static function unknown_keys(array $pairs): array {
        if (!self::is_available()) {
            return [];
        }

        $fields = self::available_fields();
        $images = array_column($fields['image_fields'], 'key');
        $texts  = array_column($fields['text_fields'], 'key');
        $bad    = [];

        foreach ($pairs as $pair) {
            if (!in_array($pair['image_field'], $images, true)) {
                $bad[] = $pair['image_field'];
            }
            if (!in_array($pair['text_field'], $texts, true)) {
                $bad[] = $pair['text_field'];
            }
        }

        return array_values(array_unique($bad));
    }

    /**
     * Attachment ID => alt text for one post, from its paired fields.
     *
     * The first pair to claim an attachment keeps it. A pair whose image
     * field is empty, or whose text field holds no text, adds nothing.
     *
     * @param int   $post_id Post the images are rendered for.
     * @param array $pairs   Pairs from the settings (normalized here again).
     * @return array<int, string>
     */
    public static function alt_map(int $post_id, array $pairs): array {
        if ($post_id <= 0 || [] === $pairs || !function_exists('get_field')) {
            return [];
        }

        $pairs = self::normalize_pairs($pairs);
        if ([] === $pairs) {
            return [];
        }

        $cache_key = $post_id . '|' . md5((string) wp_json_encode($pairs));
        if (isset(self::$maps[$cache_key])) {
            return self::$maps[$cache_key];
        }

        $map = [];

        foreach ($pairs as $pair) {
            // Unformatted: the stored attachment ID whatever the field's
            // return format, so no image URL is built just to be matched.
            $attachment_id = self::attachment_id_from_value(get_field($pair['image_field'], $post_id, false));
            if ($attachment_id <= 0 || isset($map[$attachment_id])) {
                continue;
            }

            $text = self::text_from_value(get_field($pair['text_field'], $post_id, false));
            if ('' !== $text) {
                $map[$attachment_id] = $text;
            }
        }

        self::$maps[$cache_key] = $map;

        return $map;
    }

    /**
     * The alt text paired with one attachment in one post, or ''.
     *
     * @param int   $post_id       Post the image is rendered for.
     * @param int   $attachment_id Attachment the image shows.
     * @param array $pairs         Pairs from the settings.
     * @return string
     */
    public static function alt_for(int $post_id, int $attachment_id, array $pairs): string {
        if ($attachment_id <= 0) {
            return '';
        }

        return self::alt_map($post_id, $pairs)[$attachment_id] ?? '';
    }

    /**
     * An attachment ID from an ACF image value in any of its return formats.
     *
     * ACF stores the ID, but a field read formatted, or a value written by an
     * import, can be an ID, an image array or a URL.
     *
     * @param mixed $value Field value.
     * @return int Attachment ID, or 0.
     */
    public static function attachment_id_from_value($value): int {
        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
            return max(0, (int) $value);
        }

        if (is_array($value)) {
            foreach (['ID', 'id'] as $key) {
                if (isset($value[$key]) && is_numeric($value[$key])) {
                    return max(0, (int) $value[$key]);
                }
            }

            return isset($value['url']) && is_string($value['url'])
                ? Attachment_Lookup::id_from_url($value['url'])
                : 0;
        }

        if (is_string($value) && '' !== trim($value) && preg_match('#^(?:https?:)?//#i', trim($value))) {
            return Attachment_Lookup::id_from_url(trim($value));
        }

        return 0;
    }

    /**
     * Plain one-line text from an ACF text or text area value.
     *
     * @param mixed $value Field value.
     * @return string
     */
    public static function text_from_value($value): string {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }

        return trim(sanitize_text_field(wp_strip_all_tags((string) $value)));
    }

    /**
     * Drop the per-request maps (tests, and after a field value changes).
     *
     * @return void
     */
    public static function forget(): void {
        self::$maps = [];
    }
}
