<?php

/**
 * Image SEO Manager Class
 *
 * Manages image-specific SEO settings including automatic
 * ALT and TITLE attribute management.
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Image SEO Manager Class
 *
 * Handles image attribute optimization and settings management.
 *
 * @since 1.0.0
 */
class Image_SEO_Manager extends Abstract_SEO_Manager {

    /**
     * Accepted values for the `alt_source` setting.
     *
     * Single source of truth for the schema's enum, the REST arg constraint and
     * validate_settings(), so the three cannot disagree about what is legal.
     *
     * @since 1.29.1
     * @var string[]
     */
    public const ALT_SOURCES = ['template', 'ai'];

    /**
     * Memoized site separator symbol.
     *
     * Resolved once per request rather than on every image processed during
     * the_content, since the separator is a site-wide option.
     *
     * @since 1.16.0
     * @var string|null
     */
    private ?string $separator = null;

    /**
     * Attachment IDs whose cache purge is being held back, or null when not.
     *
     * A bulk fill writes alt text onto hundreds of attachments that between
     * them appear on a handful of pages. Resolving usage per attachment would
     * run one unindexed postmeta scan per image; holding the IDs and resolving
     * the whole batch in one query at the end is the same answer for a
     * fraction of the work.
     *
     * @since 2.12.0
     * @var int[]|null
     */
    private ?array $deferred_alt_purge = null;

    /**
     * What a bulk fill changed, attachment ID => [before, after], or null
     * outside a bulk run. Returned as `changes` so the MCP activity log can
     * show each write and undo it image by image (#717).
     *
     * @since 2.15.0
     * @var array<int,array{before:string,after:string}>|null
     */
    private ?array $bulk_alt_changes = null;

    /**
     * Why AI alt text failed for each image in a bulk run, attachment ID =>
     * message, or null outside a bulk run. Returned as `ai_failed` and
     * `ai_error` so a run that fell back to the template says so (#1039).
     *
     * @since 2.19.0
     * @var array<int,string>|null
     */
    private ?array $bulk_ai_errors = null;

    /**
     * Images a bulk fill left alone because the template produced filler,
     * or null outside a bulk run.
     *
     * @since 2.17.0
     * @var int[]|null
     */
    private ?array $bulk_low_quality = null;

    /**
     * True while a bulk fill is only previewing: values are worked out and
     * listed, nothing is written and no AI call is made.
     *
     * @since 2.17.0
     * @var bool
     */
    private bool $bulk_dry_run = false;

    /**
     * Why the most recent fill_attachment_alt() call wrote nothing, or ''.
     *
     * @since 2.17.0
     * @var string
     */
    private string $last_fill_skip_reason = '';


    /**
     * Alt source for the current call, overriding the saved `alt_source`,
     * or null to use the setting.
     *
     * Lets an ability ask for AI alt text on one call without changing the
     * site's default (#1123).
     *
     * @since 2.17.0
     * @var string|null
     */
    private ?string $alt_source_override = null;

    /**
     * Whether this fill may also write a caption and a description.
     *
     * True only inside a bulk fill and the fill on upload, the two runs the
     * "Also write a caption/description" settings are for. A single-image
     * alt text write (update-image-alt-text) stays alt text only (#1058).
     *
     * @since 2.21.2
     * @var bool
     */
    private bool $ai_fields_active = false;

    /**
     * Attachments created in this request whose fill on upload waits for
     * WordPress to generate their metadata and resized images (#1626).
     *
     * @since 2.22.1
     * @var array<int, true>
     */
    private array $pending_upload_fills = [];

    /**
     * Post meta set on an upload whose resized images the browser makes
     * (WordPress 7.1 client-side media processing). The fill waits for the
     * finalize request that saves them, or for CLIENT_SIZES_HOOK (#1626).
     *
     * @since 2.22.1
     * @var string
     */
    public const CLIENT_SIZES_META = '_thinkrank_fill_after_client_sizes';

    /**
     * Cron hook that fills an upload whose client-side sizes never arrived.
     *
     * @since 2.22.1
     * @var string
     */
    public const CLIENT_SIZES_HOOK = 'thinkrank_fill_after_client_sizes';

    /**
     * How long to wait for the client-side sizes before filling anyway.
     *
     * @since 2.22.1
     * @var int
     */
    private const CLIENT_SIZES_WAIT = 900;

    /**
     * Caption/description choice for the current batch, overriding the
     * saved settings, or null to use them.
     *
     * @since 2.21.2
     * @var array<string,bool>|null
     */
    private ?array $ai_fields_override = null;

    /**
     * Why the last explicit AI alt request wrote nothing, or '' when it did.
     *
     * @since 2.17.0
     * @var string
     */
    private string $last_ai_alt_error = '';

    /**
     * The rate limit the most recent fill ran into, or null.
     *
     * Set when the provider refused the request with a 429 that outlasted
     * the retry. The image is then left exactly as it was, and a bulk batch
     * stops at it (#1627).
     *
     * @since 2.24.1
     * @var array{retry_after: int, long_term: bool, message: string}|null
     */
    private ?array $last_rate_limit = null;

    /**
     * Images an explicit AI batch could not describe, keyed by attachment ID
     * with the reason, or null outside bulk_fill_missing_alt().
     *
     * @since 2.17.0
     * @var array<int, string>|null
     */
    private ?array $bulk_ai_failures = null;

    /**
     * What the most recent purge_alt_caches() call did.
     *
     * Read by the MCP abilities, which have to report the cache outcome
     * alongside the write and cannot see inside fill_attachment_alt().
     *
     * @since 2.12.0
     * @var array{posts: int[], warnings: string[]}
     */
    private array $last_alt_cache_purge = ['posts' => [], 'warnings' => []];

    /**
     * Constructor
     *
     * @since 1.0.0
     */
    public function __construct() {
        parent::__construct('image_seo');
    }

    /**
     * Validate SEO settings (implements interface)
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Validation results
     */
    public function validate_settings(array $settings): array {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
            'suggestions' => [],
            'score' => 100
        ];

        $boolean_fields = ['add_missing_alt', 'add_missing_title', 'save_alt_to_media', 'auto_fill_on_upload', 'media_alt_overwrite', 'media_ai_caption', 'media_ai_description'];
        foreach ($boolean_fields as $field) {
            if (isset($settings[$field]) && !is_bool($settings[$field])) {
                $validation['errors'][] = sprintf('%s must be a boolean value', $field);
                $validation['valid'] = false;
            }
        }

        $string_fields = ['alt_format', 'title_format'];
        foreach ($string_fields as $field) {
            if (isset($settings[$field]) && !is_string($settings[$field])) {
                $validation['errors'][] = sprintf('%s must be a string', $field);
                $validation['valid'] = false;
            }
        }

        // The schema declares alt_source as an enum but nothing used to check
        // it, so any string persisted. The consumer falls back to the template
        // path on an unknown value, which hid the drift rather than surfacing
        // it — the settings screen just had no option to select (#323).
        if (isset($settings['alt_source']) && !in_array($settings['alt_source'], self::ALT_SOURCES, true)) {
            $validation['errors'][] = sprintf(
                'alt_source must be one of: %s',
                implode(', ', self::ALT_SOURCES)
            );
            $validation['valid'] = false;
        }

        if (isset($settings[Acf_Image_Alt::SETTING]) && !is_array($settings[Acf_Image_Alt::SETTING])) {
            $validation['errors'][] = sprintf('%s must be a list of field pairs', Acf_Image_Alt::SETTING);
            $validation['valid'] = false;
        }

        return $validation;
    }

    /**
     * Sanitize settings, reducing the ACF pairs to complete, unique rows.
     *
     * @since 2.28.0
     * @param array  $settings     Settings to sanitize.
     * @param string $context_type Context type.
     * @return array
     */
    protected function sanitize_settings(array $settings, string $context_type = 'site'): array {
        $sanitized = parent::sanitize_settings($settings, $context_type);

        if (array_key_exists(Acf_Image_Alt::SETTING, $sanitized)) {
            $sanitized[Acf_Image_Alt::SETTING] = Acf_Image_Alt::normalize_pairs($sanitized[Acf_Image_Alt::SETTING]);
        }

        return $sanitized;
    }

    /**
     * Get output data for frontend rendering (implements interface)
     *
     * @since 1.0.0
     *
     * @param string   $context_type The context type
     * @param int|null $context_id   Optional. Context ID
     * @return array Output data ready for frontend rendering
     */
    public function get_output_data(string $context_type, ?int $context_id): array {
        return $this->get_settings($context_type, $context_id);
    }

    /**
     * Get default settings for a context type (implements interface)
     *
     * @since 1.0.0
     *
     * @param string $context_type The context type to get defaults for
     * @return array Default settings array
     */
    /**
     * Images per batch when alt text comes from the vision model.
     *
     * Each one is a paid call of a few seconds; 10 keeps a batch inside a
     * normal PHP timeout and keeps the spend per click predictable.
     *
     * @since 1.28.0
     * @var int
     */
    private const AI_BATCH_LIMIT = 10;

    public function get_default_settings(string $context_type): array {
        return [
            'add_missing_alt' => false,
            'alt_format' => '%filename%',
            'add_missing_title' => false,
            'title_format' => '%title% %separator% %sitename%',
            // Media Library alt persistence (writes _wp_attachment_image_alt)
            'save_alt_to_media' => false,
            'auto_fill_on_upload' => false,
            'media_alt_overwrite' => false,
            // With the AI source, also write the attachment's caption and
            // description from the same vision call. Off by default: a theme
            // prints the caption on the page (#1058).
            'media_ai_caption' => false,
            'media_ai_description' => false,
            // 'template' rewrites the filename; 'ai' looks at the picture.
            // Defaults to template because AI costs the user money per image.
            'alt_source' => 'template',
            // ACF Image field => ACF Text field pairs used as an alt source
            // for the matching image (#1869). Empty: nothing changes.
            Acf_Image_Alt::SETTING => [],
        ];
    }

    /**
     * Get settings schema definition (implements interface)
     *
     * @since 1.0.0
     *
     * @param string $context_type The context type to get schema for
     * @return array Settings schema definition
     */
    public function get_settings_schema(string $context_type): array {
        return [
            'add_missing_alt' => [
                'type' => 'boolean',
                'title' => __('Add Missing Alt Attributes', 'thinkrank'),
                'description' => __('Automatically add ALT attributes to images if they are missing.', 'thinkrank'),
                'default' => false
            ],
            'alt_format' => [
                'type' => 'string',
                'title' => __('Alt attribute format', 'thinkrank'),
                'description' => __('The format to use for automatically generated ALT attributes.', 'thinkrank'),
                'default' => '%filename%'
            ],
            'add_missing_title' => [
                'type' => 'boolean',
                'title' => __('Add Missing Title Attributes', 'thinkrank'),
                'description' => __('Automatically add TITLE attributes to images if they are missing.', 'thinkrank'),
                'default' => false
            ],
            'title_format' => [
                'type' => 'string',
                'title' => __('Title attribute format', 'thinkrank'),
                'description' => __('The format to use for automatically generated TITLE attributes.', 'thinkrank'),
                'default' => '%title% %separator% %sitename%'
            ],
            'alt_source' => [
                'type' => 'string',
                'title' => __('Alt text source', 'thinkrank'),
                'description' => __('“Template” builds alt text from the filename and title. “AI” looks at the image itself and describes what is in it. This uses your AI provider key and costs one call per image.', 'thinkrank'),
                'default' => 'template',
                'enum' => self::ALT_SOURCES
            ],
            'save_alt_to_media' => [
                'type' => 'boolean',
                'title' => __('Save alt text to the Media Library', 'thinkrank'),
                'description' => __('Persist generated alt text onto the attachment record so it works everywhere, not just in rendered content.', 'thinkrank'),
                'default' => false
            ],
            'auto_fill_on_upload' => [
                'type' => 'boolean',
                'title' => __('Fill alt text on upload', 'thinkrank'),
                'description' => __('When a new image is uploaded, automatically save generated alt text to the Media Library.', 'thinkrank'),
                'default' => false
            ],
            'media_alt_overwrite' => [
                'type' => 'boolean',
                'title' => __('Overwrite existing alt text', 'thinkrank'),
                'description' => __('Replace alt text that is already set, instead of only filling images that are missing it.', 'thinkrank'),
                'default' => false
            ],
            'media_ai_caption' => [
                'type' => 'boolean',
                'title' => __('Also write a caption', 'thinkrank'),
                'description' => __('With the AI alt text source, also write the image caption from the same AI request. Captions already set are kept unless Overwrite is on.', 'thinkrank'),
                'default' => false
            ],
            'media_ai_description' => [
                'type' => 'boolean',
                'title' => __('Also write a description', 'thinkrank'),
                'description' => __('With the AI alt text source, also write the image description from the same AI request. Descriptions already set are kept unless Overwrite is on.', 'thinkrank'),
                'default' => false
            ],
            Acf_Image_Alt::SETTING => [
                'type' => 'array',
                'title' => __('Alt text from ACF fields', 'thinkrank'),
                'description' => __('Pairs of an ACF Image field and an ACF Text or Text Area field, by field key. When an image in a post has no alt text and it is the image chosen in the pair\'s Image field, the Text field from the same post becomes its alt text.', 'thinkrank'),
                'default' => [],
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'image_field' => ['type' => 'string'],
                        'text_field' => ['type' => 'string'],
                    ],
                ],
            ]
        ];
    }

    /**
     * Process content and inject missing image attributes
     *
     * @since 1.0.0
     * @param string $content The content to process
     * @return string Processed content
     */
    public function process_content(string $content, $post_id = null): string {
        $settings = $this->get_settings('site');

        if (empty($settings['add_missing_alt']) && empty($settings['add_missing_title'])) {
            return $content;
        }

        static $count = 0;
        $post_id ??= get_the_ID();
        $id_to_pass = is_int($post_id) ? $post_id : 0;

        // Use regex for high performance, but careful with HTML structure.
        // One pass decides what each image needs, so the attachments behind
        // all of them are looked up together: asking per image cost a page a
        // scan of `_wp_attached_file` plus a post and a meta query for every
        // image without alt text, on every uncached view (#1739).
        $pattern = '/<img([^>]+)>/i';

        if (!preg_match_all($pattern, $content, $tags, PREG_SET_ORDER)) {
            return $content;
        }

        $plans  = [];
        $lookup = [];

        foreach ($tags as $tag) {
            $plan    = $this->plan_image($tag[1], $settings);
            $plans[] = $plan;

            if (null !== $plan && $plan['needs_attachment']) {
                $lookup[] = [
                    'url'  => $plan['src'],
                    'hint' => Attachment_Lookup::hint_from_markup((string) ($plan['attributes']['class'] ?? '')),
                ];
            }
        }

        if ([] !== $lookup) {
            Attachment_Lookup::prime($lookup);
        }

        // preg_replace_callback() meets the tags in the order preg_match_all()
        // listed them, so each one picks up its own plan by position.
        $index = 0;

        return preg_replace_callback($pattern, function ($matches) use ($settings, &$count, $id_to_pass, $plans, &$index) {
            $count++;
            $img_tag = $matches[0];
            // A null plan means "nothing to inject", so only a missing one is
            // planned again.
            $plan = array_key_exists($index, $plans) ? $plans[$index] : $this->plan_image($matches[1], $settings);
            $index++;

            if (null === $plan) {
                return $img_tag;
            }

            $attributes    = $plan['attributes'];
            $has_alt       = $plan['has_alt'];
            $alt_missing   = $plan['alt_missing'];
            $title_missing = $plan['title_missing'];
            $src           = $plan['src'];

            // Primed above, so this is answered from memory.
            $attachment_id = $plan['needs_attachment']
                ? $this->url_to_attachment_id($src, (string) ($attributes['class'] ?? ''))
                : 0;

            // Handle ALT attribute
            if ($alt_missing) {
                // The editor copies the alt into the post when the image is
                // inserted, so an image inserted before it had alt text keeps
                // alt="" in the content. Alt text added to the Media Library
                // afterwards (by ThinkRank's own fill, or by another plugin) is
                // the real description; the template is only the fallback. Using
                // the template first put "IMG 1234" on the page for an image
                // whose library alt was a proper sentence (#1059). Stored filler
                // such as "1" or "image" counts as missing, as in the fill (#1209).
                // A paired ACF description written for this image on this post
                // comes before both (#1869).
                $alt_val = $this->paired_acf_alt($id_to_pass, $attachment_id, $settings);
                if ('' === $alt_val) {
                    $alt_val = sanitize_text_field($this->media_library_alt($attachment_id));
                }
                if ($alt_val === '' || !Alt_Text_Quality::is_descriptive($alt_val)) {
                    $alt_format = (string) ($settings['alt_format'] ?? '');
                    // Sanitized like the Media Library value and the gate's own
                    // input, so the gate judges exactly the text that is injected
                    // (#1251) and a post title's markup never lands in the alt.
                    $alt_val = sanitize_text_field($this->generate_attribute_value($alt_format, $attachment_id, $id_to_pass, $count, $src));

                    // The same gate the Media Library fill uses: "1", "IMG 1234"
                    // or "image" read out by a screen reader is worse than no alt,
                    // so filler is not injected either (#1206, #1124).
                    // %title% is the post title here, the same on every image of
                    // the page, so it cannot vouch for any one of them (#1249).
                    if (!$this->template_alt_is_descriptive($alt_format, $attachment_id, $id_to_pass, $count, $src, false)) {
                        $alt_val = '';
                    }
                }
                if ($alt_val !== '') {
                    $img_tag = $this->inject_attribute($img_tag, 'alt', $alt_val, $has_alt);
                }
            }

            // Handle TITLE attribute
            if ($title_missing) {
                $title_val = sanitize_text_field($this->generate_attribute_value($settings['title_format'] ?? '', $attachment_id, $id_to_pass, $count, $src));
                if ($title_val !== '') {
                    $img_tag = $this->inject_attribute($img_tag, 'title', $title_val, isset($attributes['title']));
                }
            }

            return $img_tag;
        }, $content);
    }

    /**
     * What one <img> needs, or null when there is nothing to inject.
     *
     * @since 2.23.2
     * @param string $attributes_str The raw attribute portion of the tag.
     * @param array  $settings       Image SEO settings.
     * @return array{attributes:array<string,string>, has_alt:bool, alt_missing:bool, title_missing:bool, src:string, needs_attachment:bool}|null
     */
    private function plan_image(string $attributes_str, array $settings): ?array {
        // Parse attributes (keys lower-cased; quoted and unquoted values supported)
        $attributes = $this->parse_attributes($attributes_str);

        // The block editor writes alt="" on every image saved without alt
        // text, so an empty alt is usually "not written yet" and stays
        // fillable. An image marked decorative with role="presentation",
        // role="none" or aria-hidden="true" is left as it is (#1206),
        // title included: screen readers and hover tooltips expose a
        // title too, so it would undo the decorative marking (#1252).
        $decorative    = $this->is_marked_decorative($attributes);
        $alt_missing   = !empty($settings['add_missing_alt'])
            && trim((string) ($attributes['alt'] ?? '')) === ''
            && !$decorative;
        $title_missing = !empty($settings['add_missing_title'])
            && trim((string) ($attributes['title'] ?? '')) === ''
            && !$decorative;

        // Nothing to inject on this image — skip before any source/attachment work.
        if (!$alt_missing && !$title_missing) {
            return null;
        }

        // Resolve the real image source. Lazy-load markup keeps the true URL in a
        // data-* attribute while `src` is empty or a placeholder/data-URI.
        $src = $this->resolve_image_src($attributes);

        // No resolvable source (spacers, tracking pixels, pure placeholders) — nothing
        // meaningful to describe, and nothing to derive %filename% from either.
        if ($src === '') {
            return null;
        }

        return [
            'attributes'       => $attributes,
            'has_alt'          => $this->has_attribute($attributes_str, 'alt'),
            'alt_missing'      => $alt_missing,
            'title_missing'    => $title_missing,
            'src'              => $src,
            // The attachment is read only for an empty alt (its Media Library
            // alt comes first) or a title format that references attachment
            // metadata (%image_title% / %image_caption%).
            'needs_attachment' => $alt_missing
                || ($title_missing && $this->format_uses_attachment((string) ($settings['title_format'] ?? ''))),
        ];
    }

    /**
     * Parse an <img> attribute string into a lower-cased key => value map.
     *
     * Handles double-quoted, single-quoted and unquoted attribute values so that
     * existing attributes (e.g. an unquoted `alt=Something`) are correctly detected
     * and not duplicated. Attribute names are normalised to lower-case so uppercase
     * markup (`SRC=`, `ALT=`) is recognised.
     *
     * @since 1.19.1
     * @param string $attributes_str The raw attribute portion of the tag.
     * @return array<string,string> Lower-cased attribute name => value.
     */
    private function parse_attributes(string $attributes_str): array {
        $matched = preg_match_all(
            '/([a-zA-Z][a-zA-Z0-9:-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/',
            $attributes_str,
            $matches,
            PREG_SET_ORDER
        );

        if (!$matched) {
            return [];
        }

        $attributes = [];
        foreach ($matches as $m) {
            $key = strtolower($m[1]);

            if (isset($m[2]) && $m[2] !== '') {
                $value = $m[2];
            } elseif (isset($m[3]) && $m[3] !== '') {
                $value = $m[3];
            } elseif (isset($m[4]) && $m[4] !== '') {
                $value = $m[4];
            } else {
                $value = '';
            }

            $attributes[$key] = $value;
        }

        return $attributes;
    }

    /**
     * Whether an <img> attribute string carries an attribute, with or without a value.
     *
     * parse_attributes() only sees `name=value` pairs, so a bare `alt` (valid
     * HTML for an empty alt) would otherwise look absent and get a second alt
     * attribute instead of having its own replaced.
     *
     * @since 2.17.0
     * @param string $attributes_str The raw attribute portion of the tag.
     * @param string $name           Attribute name.
     * @return bool
     */
    private function has_attribute(string $attributes_str, string $name): bool {
        // Drop quoted values first so text inside another attribute ("data-x=' alt'")
        // cannot be mistaken for the attribute itself.
        $names_only = (string) preg_replace('/=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)/', '=', $attributes_str);

        return 1 === preg_match('/(?:^|\s)' . preg_quote($name, '/') . '(?=[\s=\/]|$)/i', $names_only);
    }

    /**
     * Whether the markup says outright that an image is decorative.
     *
     * @since 2.17.0
     * @param array<string,string> $attributes Parsed attributes.
     * @return bool
     */
    private function is_marked_decorative(array $attributes): bool {
        $role = strtolower(trim((string) ($attributes['role'] ?? '')));

        return in_array($role, ['presentation', 'none'], true)
            || 'true' === strtolower(trim((string) ($attributes['aria-hidden'] ?? '')));
    }

    /**
     * Resolve a usable image source from the parsed attributes.
     *
     * Prefers `src`, but falls back to common lazy-load attributes when `src` is
     * empty or a `data:` URI placeholder, so generated alt/title reflect the real
     * image rather than a base64 blob.
     *
     * @since 1.19.1
     * @param array<string,string> $attributes Parsed attributes.
     * @return string The resolved source URL, or '' if none is usable.
     */
    private function resolve_image_src(array $attributes): string {
        $candidates = ['src', 'data-src', 'data-lazy-src', 'data-original', 'data-lazy'];

        foreach ($candidates as $attr) {
            $value = trim((string) ($attributes[$attr] ?? ''));

            if ($value === '' || stripos($value, 'data:') === 0) {
                continue;
            }

            return $value;
        }

        return '';
    }

    /**
     * Whether a format string references attachment-only metadata tokens.
     *
     * Used to decide if an attachment lookup (a DB query) is actually needed;
     * filename/site/title/count tokens do not require the attachment record.
     *
     * @since 1.19.1
     * @param string $format The format string.
     * @return bool
     */
    private function format_uses_attachment(string $format): bool {
        return strpos($format, '%image_title%') !== false
            || strpos($format, '%image_caption%') !== false;
    }

    /**
     * Resolve an attachment ID from a source URL.
     *
     * Body images are almost always inserted at a generated size, which
     * `attachment_url_to_postid()` cannot match, so %image_title% and
     * %image_caption% resolved to nothing for them. Attachment_Lookup reads the
     * `wp-image-{ID}` class the editor wrote first, and caches whatever still
     * has to be asked of the database (#847).
     *
     * @since 1.19.1
     * @param string $src     Source URL.
     * @param string $classes The image's class attribute, for its wp-image-{ID}.
     * @return int Attachment ID, or 0 if not a media-library image.
     */
    private function url_to_attachment_id(string $src, string $classes = ''): int {
        return Attachment_Lookup::id_from_url($src, Attachment_Lookup::hint_from_markup($classes));
    }

    /**
     * The alt text saved on an attachment in the Media Library.
     *
     * @since 2.19.0
     * @param int $attachment_id Attachment ID, or 0 when the image is not in the library.
     * @return string Trimmed alt text, or '' when there is none.
     */
    private function media_library_alt(int $attachment_id): string {
        if ($attachment_id <= 0) {
            return '';
        }

        return trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));
    }

    /**
     * Inject (or replace an empty) alt/title attribute on a single <img> tag.
     *
     * When replacing, the pattern is anchored to a whitespace/tag boundary and
     * limited to one occurrence so it can never clobber a `data-alt`/`data-title`
     * (or any `*-alt`/`*-title`) attribute. A callback is used for the replacement
     * so `$` / `\` in the value are never treated as backreferences. Insertion is
     * case-insensitive on the tag opener so uppercase `<IMG>` is handled.
     *
     * @since 1.19.1
     * @param string $img_tag The full <img> tag.
     * @param string $name    Attribute name ('alt' or 'title').
     * @param string $value   Unescaped attribute value.
     * @param bool   $replace Whether an (empty) attribute already exists to replace.
     * @return string The modified tag.
     */
    private function inject_attribute(string $img_tag, string $name, string $value, bool $replace): string {
        $attr = $name . '="' . esc_attr($value) . '"';

        if ($replace) {
            // Walk the attributes one whole name[=value] at a time, so a word
            // inside another value (title="no alt here") is never matched and a
            // bare `alt` with no value is replaced the same way as alt="".
            $done = false;

            return (string) preg_replace_callback(
                '/(\s)([a-zA-Z][a-zA-Z0-9:-]*)(\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/',
                static function ($m) use ($attr, $name, &$done) {
                    if ($done || strtolower($m[2]) !== $name) {
                        return $m[0];
                    }
                    $done = true;

                    return $m[1] . $attr;
                },
                $img_tag
            );
        }

        return preg_replace_callback(
            '/<img\b/i',
            static function ($m) use ($attr) {
                return $m[0] . ' ' . $attr;
            },
            $img_tag,
            1
        );
    }

    /**
     * Generate attribute value based on format and context
     *
     * @since 1.0.0
     * @param string $format        The format string
     * @param int    $attachment_id Attachment ID
     * @param int    $post_id       Current Post ID
     * @param int    $count         Image counter
     * @param string $src           Image source URL
     * @return string Generated value
     */
    private function generate_attribute_value(string $format, int $attachment_id, int $post_id, int $count, string $src): string {
        $replacements = [
            // The Site Identity Site Name, as in every other template (#1331).
            '%site_title%'    => Site_Identity_Manager::site_name(),
            '%sitename%'      => Site_Identity_Manager::site_name(),
            // Empty, not the site name. The segment collapsing below drops an
            // unresolved token together with its separator, and the default
            // title_format already ends in %sitename% — substituting the site
            // name here printed it twice ("Site Name | Site Name") on every
            // image processed outside the loop (widgets, page builders, FSE).
            '%title%'         => $post_id > 0 ? get_the_title($post_id) : '',
            '%count%'         => (string) $count,
            '%filename%'      => '',
            '%image_title%'   => '',
            '%image_caption%' => '',
        ];

        // Get filename from src
        if ($src) {
            $replacements['%filename%'] = str_replace(['-', '_'], ' ', $this->filename_from_src($src));
        }

        // Get attachment data if ID exists
        if ($attachment_id) {
            $attachment = get_post($attachment_id);
            if ($attachment) {
                $replacements['%image_title%'] = $attachment->post_title;
                $replacements['%image_caption%'] = $attachment->post_excerpt;
            }
        }

        // Apply replacements for every token except the separator.
        $value = str_replace(array_keys($replacements), array_values($replacements), $format);

        // Anything still shaped like a token is one this format does not
        // support, such as a custom field token with an argument. Printed as
        // it stood, it reached the page next to the file name (#1869).
        $value = $this->strip_unresolved_tokens($value);

        // Split on the separator tokens, drop segments that resolved to empty, then
        // re-join with the separator symbol. This prevents orphaned/leading/trailing
        // separators such as "| Site Name" when a token (e.g. %filename%) is empty.
        $segments = preg_split('/%sep(?:arator)?%/', $value);
        $segments = array_filter(
            array_map('trim', $segments),
            static function ($segment) {
                return $segment !== '';
            }
        );
        $value = implode(' ' . $this->get_separator() . ' ', $segments);

        // Clean up double spaces if any
        $value = preg_replace('/\s+/', ' ', $value);

        return trim($value);
    }

    /**
     * Remove tokens no replacement resolved, keeping the separator tokens.
     *
     * A token is a percent sign, a name that starts with a letter or an
     * underscore, an optional argument list in brackets and a closing percent
     * sign, so "50% off" or a percent-encoded "%20" is left as it is.
     *
     * @since 2.28.0
     * @param string $value Format with the supported tokens already replaced.
     * @return string
     */
    private function strip_unresolved_tokens(string $value): string {
        return (string) preg_replace_callback(
            '/%[a-z_][a-z0-9_]*(?:\([^%()]*\))?%/i',
            static function ($m) {
                return 1 === preg_match('/^%sep(?:arator)?%$/i', $m[0]) ? $m[0] : '';
            },
            $value
        );
    }

    /**
     * Alt text from a paired ACF field for one image of one post, or ''.
     *
     * Read only while "Enable alt attributes" is on and at least one pair is
     * saved. Text that reads as filler ("image", "1") is not used, the same
     * gate as the Media Library alt, so the next source gets its turn.
     *
     * @since 2.28.0
     * @param int        $post_id       Post the image is rendered for.
     * @param int        $attachment_id Attachment the image shows, or 0.
     * @param array|null $settings      Image SEO settings, or null to read them.
     * @return string
     */
    public function paired_acf_alt(int $post_id, int $attachment_id, ?array $settings = null): string {
        if ($post_id <= 0 || $attachment_id <= 0) {
            return '';
        }

        $settings ??= $this->get_settings('site');
        $pairs      = $settings[Acf_Image_Alt::SETTING] ?? [];

        if (empty($settings['add_missing_alt']) || !is_array($pairs) || [] === $pairs) {
            return '';
        }

        $alt = Acf_Image_Alt::alt_for($post_id, $attachment_id, $pairs);

        return ('' !== $alt && Alt_Text_Quality::is_descriptive($alt)) ? $alt : '';
    }

    /**
     * Give an attachment image rendered by a template its paired ACF alt text.
     *
     * A theme usually prints an ACF image with wp_get_attachment_image(),
     * which never passes through the_content. WordPress fills its alt from
     * the Media Library; the paired text takes the place of that value, as
     * in post content. An alt the caller passed that differs from the Media
     * Library value is the caller's own and is kept, and so is an image
     * marked decorative.
     *
     * @since 2.28.0
     * @param array    $attr       Image attributes.
     * @param \WP_Post $attachment Attachment post.
     * @return array
     */
    public function filter_attachment_image_attributes($attr, $attachment = null): array {
        $attr = is_array($attr) ? $attr : [];

        if (!$attachment instanceof \WP_Post || is_admin()) {
            return $attr;
        }

        $settings = $this->get_settings('site');
        if (empty($settings['add_missing_alt']) || empty($settings[Acf_Image_Alt::SETTING])) {
            return $attr;
        }

        // WordPress strips tags from the library value before using it.
        $current = trim((string) ($attr['alt'] ?? ''));
        $library = trim(wp_strip_all_tags($this->media_library_alt((int) $attachment->ID)));
        if ('' !== $current && $current !== $library) {
            return $attr;
        }

        if ($this->is_marked_decorative(array_change_key_case(array_map('strval', array_filter($attr, 'is_scalar')), CASE_LOWER))) {
            return $attr;
        }

        $post_id = (int) get_the_ID();
        if ($post_id <= 0 && function_exists('is_singular') && is_singular()) {
            $post_id = (int) get_queried_object_id();
        }

        $alt = $this->paired_acf_alt($post_id, (int) $attachment->ID, $settings);
        if ('' !== $alt) {
            $attr['alt'] = $alt;
        }

        return $attr;
    }

    /**
     * The file name a person gave an image, read from its URL.
     *
     * The rendered `src` is a URL, not a file name: it can be percent-encoded
     * (`my%20red%20car.jpg`), carry a query string, and point at a size or
     * copy WordPress made, whose name ends in `-150x150`, `-scaled`,
     * `-rotated` or the `-e{timestamp}` of an edit. Those suffixes ended up
     * in the alt text as "purple tulip field 150x150" (#1251).
     *
     * @since 2.17.0
     * @param string $src Image source URL.
     * @return string File name without extension, decoded and without WordPress's suffixes.
     */
    private function filename_from_src(string $src): string {
        $path     = (string) wp_parse_url($src, PHP_URL_PATH);
        $filename = rawurldecode(pathinfo('' !== $path ? $path : $src, PATHINFO_FILENAME));

        // One pass per suffix, outermost first: "photo-scaled-e1700000000000".
        $stripped = (string) preg_replace('/(?:-(?:\d+x\d+|scaled|rotated|e\d{13}))+$/i', '', $filename);

        // A name that is nothing but a suffix ("150x150.jpg") keeps it.
        return '' !== $stripped ? $stripped : $filename;
    }

    /**
     * Get site separator
     *
     * @since 1.0.0
     * @return string
     */
    private function get_separator(): string {
        if ($this->separator === null) {
            $this->separator = Site_Identity_Manager::get_active_separator_symbol();
        }
        return $this->separator;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Media Library alt-text persistence (writes _wp_attachment_image_alt)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Render a Media Library template candidate without AI or metadata writes.
     *
     * @since 2.17.0
     * @param int         $attachment_id Image attachment ID.
     * @param string|null $format Already-read format, or null to read settings.
     * @return array{format: string, proposed: string, status: string}
     */
    public function preview_attachment_alt(int $attachment_id, ?string $format = null): array {
        if (null === $format) {
            // A draft may finish after another request changed these settings.
            wp_cache_delete($this->get_cache_key('site', null), 'thinkrank_seo');
            wp_cache_delete($this->get_stored_cache_key('site', null), 'thinkrank_seo');
            $this->separator = null;
            $settings = $this->get_settings('site');
            $format = (string) ($settings['alt_format'] ?? '%filename%');
        }
        $value = sanitize_text_field($this->generate_attribute_value(
            $format,
            $attachment_id,
            $attachment_id,
            0,
            (string) wp_get_attachment_url($attachment_id)
        ));

        $status = 'empty';
        if ('' !== $value) {
            $status = $this->template_alt_is_descriptive($format, $attachment_id, $attachment_id, 0, (string) wp_get_attachment_url($attachment_id), true)
                ? 'candidate'
                : 'low_quality';
        }

        return [
            'format' => $format,
            'proposed' => $value,
            'status' => $status,
        ];
    }

    /**
     * Whether the per-image part of a template says anything about the image.
     *
     * Only %filename%, %title%, %image_title% and %image_caption% change from
     * one image to the next. The site name, the counter, the separator and any
     * literal text in the format are the same on every image, so gating the
     * whole string let "1 - Site Name" through on the strength of the site
     * name alone (#1205). A format with no per-image token gives every image
     * the same alt text, which describes none of them.
     *
     * %title% is per-image only in the Media Library, where it resolves to the
     * attachment's own title. In rendered content it is the post title, the
     * same on every image of the page, so there it is a fixed part like the
     * site name and "1 - Post Title" is filler (#1249).
     *
     * @since 2.17.0
     * @param string $format             The alt format.
     * @param int    $attachment_id      Attachment ID, or 0.
     * @param int    $post_id            Post the image is shown in, or the attachment itself.
     * @param int    $count              Image counter.
     * @param string $src                Image source URL.
     * @param bool   $title_is_per_image Whether %title% is the image's own title (Media Library)
     *                                   rather than the title of the post it is shown in.
     * @return bool
     */
    private function template_alt_is_descriptive(string $format, int $attachment_id, int $post_id, int $count, string $src, bool $title_is_per_image): bool {
        $per_image = $title_is_per_image
            ? '/%(?:filename|title|image_title|image_caption)%/'
            : '/%(?:filename|image_title|image_caption)%/';

        if (!preg_match_all($per_image, $format, $tokens)) {
            return false;
        }

        $variable = sanitize_text_field($this->generate_attribute_value(
            implode(' ', $tokens[0]),
            $attachment_id,
            $post_id,
            $count,
            $src
        ));

        return Alt_Text_Quality::is_descriptive($variable);
    }

    /**
     * Make at most one vision request, without saving or falling back to a template.
     *
     * Callers must obtain cost consent before entering this method. Provider
     * errors are deliberately not returned: their messages can contain secrets.
     *
     * @since 2.17.0
     * @param int $attachment_id Image attachment ID.
     * @return string|\WP_Error Unsaved description, or a safe error.
     */
    public function draft_attachment_alt(int $attachment_id) {
        if (!wp_attachment_is_image($attachment_id)) {
            return new \WP_Error('thinkrank_not_an_image', __('The image is no longer available.', 'thinkrank'), ['status' => 404]);
        }
        $reason = $this->ai_alt_unavailable_reason();
        if (null !== $reason) {
            return new \WP_Error('thinkrank_ai_alt_unavailable', $reason, ['status' => 409]);
        }
        $this->last_ai_alt_error = '';
        try {
            $value = sanitize_text_field($this->generate_ai_alt($attachment_id));
        } catch (\Throwable $error) {
            $value = '';
        }
        if ('' !== trim($value) && !Alt_Text_Quality::is_descriptive($value)) {
            return new \WP_Error(
                'thinkrank_ai_alt_draft_low_quality',
                __('The AI provider returned filler, such as a number or "image", instead of a description. No alt text was saved. A provider request may have been charged; check your budget before trying again.', 'thinkrank'),
                ['status' => 502]
            );
        }
        if ('' === trim($value)) {
            return new \WP_Error(
                'thinkrank_ai_alt_draft_failed',
                __('The AI provider could not produce a draft. No alt text was saved. A provider request may have been charged; check your budget before trying again.', 'thinkrank'),
                ['status' => 502]
            );
        }
        return $value;
    }

    /**
     * Generate and save alt text onto a single attachment's Media Library record.
     *
     * Uses the same `alt_format` token pipeline as output injection, so the value
     * matches what the front-end filter would have produced. In this context
     * `%title%` and `%image_title%` resolve to the attachment's own title.
     *
     * @since 1.19.1
     * @param int  $attachment_id The attachment ID.
     * @param bool $overwrite     When false, images that already have alt text are left untouched.
     * @param bool $purge         Clear the caches that already rendered this image. Pass false only
     *                            when the attachment cannot yet appear on any page.
     * @return bool True when the attachment now has the generated alt text; false when skipped or on failure.
     */
    public function fill_attachment_alt(int $attachment_id, bool $overwrite = false, bool $purge = true): bool {
        $this->last_fill_skip_reason = '';
        $this->last_ai_alt_error = '';
        $this->last_rate_limit   = null;

        if (!wp_attachment_is_image($attachment_id)) {
            return false;
        }

        $existing = (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
        $settings = $this->get_settings('site');

        // Caption and description the AI source should write alongside the
        // alt text, by the same "only fill empty unless overwrite" rule (#1058).
        $fields = $this->ai_fields_due($attachment_id, $overwrite, $settings);

        // Non-destructive by default: never clobber hand-written alt text.
        // Stored filler such as "1" or "image" is not a description anyone
        // meant to keep, and the coverage stats and the analyzer already
        // count it as missing. Skipping it left those images out of every
        // fill, so the one-click fix failed on each run (#1209).
        if (!$overwrite && trim($existing) !== '' && Alt_Text_Quality::is_descriptive($existing)) {
            // The alt text stays; only an empty caption or description is
            // left to write.
            return [] !== $fields && $this->fill_ai_fields_only($attachment_id, $existing, $fields, $purge);
        }

        $format = $settings['alt_format'] ?? '%filename%';

        $value         = '';
        $value_source  = 'template';
        $keep_existing = false;
        $field_values  = [];

        // AI describes the picture; the template can only rewrite its filename.
        // With AI chosen by the saved setting, any failure falls back to the
        // template so a provider outage degrades to the old behaviour instead
        // of leaving images bare. A call that asked for AI itself gets no
        // fallback: the template text is the filler it asked AI to avoid, and
        // with overwrite on it would replace a real description (#1185 review).
        // Either way the failure is recorded so the run reports it, and alt
        // text the image already has is never replaced by the template: with
        // overwrite on, that turned a failed AI call into lost hand-written
        // alt text (#1039).
        $local = (!$this->bulk_dry_run && 'ai' === $this->resolve_alt_source($settings))
            ? $this->describe_without_ai($attachment_id, $fields)
            : null;

        if (null !== $local) {
            // A crop of a described original, or an SVG with a descriptive
            // title: no AI request is needed (#1627).
            $value        = $local['alt'];
            $value_source = $local['source'];
            $field_values = array_intersect_key($local, array_flip($fields));
        } elseif (!$this->bulk_dry_run && 'ai' === $this->resolve_alt_source($settings)) {
            if ([] === $fields) {
                $value = $this->ai_alt_or_empty($this->generate_ai_alt($attachment_id));
            } else {
                $described = $this->generate_ai_fields($attachment_id, $fields);
                $value     = $this->ai_alt_or_empty($described['alt']);

                // A caption is written only with the alt text it came with:
                // a reply whose alt text is filler is not trusted for the rest.
                if ('' !== $value) {
                    $field_values = array_intersect_key($described, array_flip($fields));
                }
            }
            if ('' !== $value) {
                $value_source = 'ai';
            }

            // A rate limit says nothing about the image. Leave it exactly as
            // it was: no template text, which later AI runs would then skip as
            // descriptive, and no failure entry. The batch stops here and the
            // next one starts from this image (#1627).
            if (null !== $this->last_rate_limit) {
                return false;
            }

            if ('' === $value) {
                if ('' === $this->last_ai_alt_error) {
                    $this->last_ai_alt_error = __('The AI provider returned no description for this image.', 'thinkrank');
                }

                if (null !== $this->bulk_ai_errors) {
                    $this->bulk_ai_errors[$attachment_id] = $this->last_ai_alt_error;
                }

                if ('ai' === $this->alt_source_override) {
                    if (null !== $this->bulk_ai_failures) {
                        $this->bulk_ai_failures[$attachment_id] = $this->last_ai_alt_error;
                    }

                    return false;
                }

                $keep_existing = trim($existing) !== '' && Alt_Text_Quality::is_descriptive($existing);
            }
        }

        if ('' === $value) {
            // Pass the attachment ID as the post context so %title% falls back to the
            // attachment's own title (there is no surrounding post here).
            $preview = $this->preview_attachment_alt($attachment_id, $format);
            $value = $preview['proposed'];

            // The template only rewrites a file name or a title. On a library
            // of `1.jpg`, `3-4.png` and `image.jpg` that is "1", "3 4" and
            // "image", which a screen reader reads out and the analyzer
            // counted as covered. An empty alt is the better of the two, so
            // leave the image for a person or the AI source (#1124).
            if ('low_quality' === $preview['status']) {
                $this->last_fill_skip_reason = 'low_quality';
                if (null !== $this->bulk_low_quality) {
                    $this->bulk_low_quality[] = $attachment_id;
                }

                return false;
            }

            // The saved AI source failed on an image that already has a real
            // description: the template must not replace it (#1039). The AI's
            // reason stays in last_ai_alt_error for the caller to report.
            if ($keep_existing) {
                return false;
            }

            // A template fallback is about to be written, so this call did
            // not fail; the reason is still counted in a bulk run's ai_failed.
            if ('' !== $value) {
                $this->last_ai_alt_error = '';
            }
        }

        if ($value === '') {
            return false;
        }

        if ($existing === $value && [] === $field_values) {
            // Already correct — treat as success without a redundant write.
            return true;
        }

        if ($this->bulk_dry_run) {
            if (null !== $this->bulk_alt_changes) {
                $this->bulk_alt_changes[$attachment_id] = ['before' => $existing, 'after' => $value];
            }

            return false;
        }

        // WordPress unslashes meta values; the saved text must match its template/AI candidate.
        $written = $existing === $value
            || update_post_meta($attachment_id, '_wp_attachment_image_alt', wp_slash($value)) !== false;

        $field_changes = $written ? $this->write_ai_fields($attachment_id, $field_values, $overwrite) : [];

        if ($written && ($existing !== $value || [] !== $field_changes)) {
            if (null !== $this->bulk_alt_changes) {
                $this->bulk_alt_changes[$attachment_id] = [
                    'before' => $existing,
                    'after'  => $value,
                    'source' => $value_source,
                ] + $field_changes;
            }
            $this->record_alt_write($attachment_id, $purge);
        }

        return $written;
    }

    /**
     * Caption and description fields this fill should ask the AI for.
     *
     * Only inside a bulk fill or the fill on upload, only with the AI source
     * (a template has nothing to say about a caption, and a dry run makes no
     * AI call), only for a field switched on, and only where the attachment's
     * value is empty or overwrite is on (#1058).
     *
     * @since 2.21.2
     * @param int                  $attachment_id Attachment being filled.
     * @param bool                 $overwrite     Replace values already set.
     * @param array<string, mixed> $settings      Saved image SEO settings.
     * @return string[] Any of Vision_Client::FIELDS.
     */
    private function ai_fields_due(int $attachment_id, bool $overwrite, array $settings): array {
        if (!$this->ai_fields_active || $this->bulk_dry_run || 'ai' !== $this->resolve_alt_source($settings)) {
            return [];
        }

        $due = [];
        foreach ($this->ai_fields_enabled($settings) as $field) {
            if ($overwrite || $this->field_is_unset($attachment_id, $this->attachment_field($attachment_id, $field))) {
                $due[] = $field;
            }
        }

        return $due;
    }

    /**
     * The caption/description fields switched on for the current fill.
     *
     * @since 2.21.2
     * @param array<string, mixed> $settings Saved image SEO settings.
     * @return string[] Any of Vision_Client::FIELDS.
     */
    private function ai_fields_enabled(array $settings): array {
        $enabled = [];
        foreach (\ThinkRank\AI\Vision_Client::FIELDS as $field) {
            $on = $this->ai_fields_override[$field] ?? !empty($settings['media_ai_' . $field]);
            if ($on) {
                $enabled[] = $field;
            }
        }

        return $enabled;
    }

    /**
     * An attachment's caption (`post_excerpt`) or description (`post_content`).
     *
     * @since 2.21.2
     * @param int    $attachment_id Attachment ID.
     * @param string $field         'caption' or 'description'.
     * @return string
     */
    private function attachment_field(int $attachment_id, string $field): string {
        return (string) get_post_field('caption' === $field ? 'post_excerpt' : 'post_content', $attachment_id, 'raw');
    }

    /**
     * Write AI caption/description to an image whose alt text stays as it is.
     *
     * Still one AI request: the alt text in the reply is not written, but a
     * reply whose alt text is filler is treated as a failed description, as
     * on the main path.
     *
     * @since 2.21.2
     * @param int      $attachment_id Attachment ID.
     * @param string   $existing      The alt text it keeps.
     * @param string[] $fields        Fields to write.
     * @param bool     $purge         Clear caches that rendered the image.
     * @return bool True when a caption or description was written.
     */
    private function fill_ai_fields_only(int $attachment_id, string $existing, array $fields, bool $purge): bool {
        // A crop whose original has every field asked for copies them, with
        // no AI request (#1627).
        $inherited = $this->original_fields($attachment_id, $fields);
        $source    = 'original';
        if (count($inherited) === count($fields)) {
            $described = ['alt' => $existing] + $inherited;
        } else {
            $described = $this->generate_ai_fields($attachment_id, $fields);
            $source    = 'ai';

            // Rate limited: left as it was, see fill_attachment_alt().
            if (null !== $this->last_rate_limit) {
                return false;
            }
        }

        if ('' === $this->ai_alt_or_empty($described['alt'])) {
            if ('' === $this->last_ai_alt_error) {
                $this->last_ai_alt_error = __('The AI provider returned no description for this image.', 'thinkrank');
            }
            if (null !== $this->bulk_ai_errors) {
                $this->bulk_ai_errors[$attachment_id] = $this->last_ai_alt_error;
            }
            if ('ai' === $this->alt_source_override && null !== $this->bulk_ai_failures) {
                $this->bulk_ai_failures[$attachment_id] = $this->last_ai_alt_error;
            }

            return false;
        }

        $changes = $this->write_ai_fields($attachment_id, array_intersect_key($described, array_flip($fields)), false);
        if ([] === $changes) {
            return false;
        }

        if (null !== $this->bulk_alt_changes) {
            $this->bulk_alt_changes[$attachment_id] = [
                'before' => $existing,
                'after'  => $existing,
                'source' => $source,
            ] + $changes;
        }
        $this->record_alt_write($attachment_id, $purge);

        return true;
    }

    /**
     * Save AI captions and descriptions onto the attachment post.
     *
     * Empty values are never written: a field the model left out stays as it
     * was, and there is no template fallback, since a file name is not a
     * caption (#1058).
     *
     * The fields were chosen before the provider request, which can take
     * seconds, and a caption saved by an editor or another fill meanwhile
     * must survive a fill that only fills empty fields (review on #1591).
     * Without overwrite each field is therefore written by its own
     * conditional UPDATE that matches only while the column is still empty,
     * and only a row the database actually changed is reported. Nothing else
     * on the post is written, so a field saved meanwhile cannot be put back
     * from a stale copy either, as wp_update_post() would do by writing the
     * whole post. With overwrite the whole post is saved as before, from the
     * post as stored now rather than this request's cached copy.
     *
     * @since 2.21.2
     * @param int                  $attachment_id Attachment ID.
     * @param array<string,string> $values        Field => new value.
     * @param bool                 $overwrite     Replace a field that is no longer empty.
     * @return array<string, array{before: string, after: string}> What was written, by field.
     */
    private function write_ai_fields(int $attachment_id, array $values, bool $overwrite): array {
        $columns = ['caption' => 'post_excerpt', 'description' => 'post_content'];
        $wanted  = [];

        clean_post_cache($attachment_id);

        foreach ($values as $field => $value) {
            if (!isset($columns[$field])) {
                continue;
            }
            $value  = 'description' === $field ? sanitize_textarea_field((string) $value) : sanitize_text_field((string) $value);
            $before = $this->attachment_field($attachment_id, $field);
            if ('' === trim($value) || $before === $value || (!$overwrite && !$this->field_is_unset($attachment_id, $before))) {
                continue;
            }
            $wanted[$field] = ['before' => $before, 'after' => $value];
        }

        if ([] === $wanted) {
            return [];
        }

        if ($overwrite) {
            $postarr = ['ID' => $attachment_id];
            foreach ($wanted as $field => $change) {
                // wp_update_post() unslashes its input, as update_post_meta() does.
                $postarr[$columns[$field]] = wp_slash($change['after']);
            }
            $result = wp_update_post($postarr, true);

            return is_wp_error($result) || 0 === (int) $result ? [] : $wanted;
        }

        global $wpdb;
        $changes = [];
        foreach ($wanted as $field => $change) {
            $column = $columns[$field];
            // Core's URL placeholder counts as empty (#1627). It is replaced
            // only while it is still exactly that placeholder, so a value
            // saved during the AI call survives as an empty field's does.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- an atomic fill-if-empty; the column comes from the fixed map above, never from input; the post cache is cleaned below.
            if ('' !== trim($change['before'])) {
                $affected = $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE {$wpdb->posts} SET {$column} = %s WHERE ID = %d AND post_type = 'attachment' AND {$column} = %s",
                        $change['after'],
                        $attachment_id,
                        $change['before']
                    )
                );
            } else {
                $affected = $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE {$wpdb->posts} SET {$column} = %s WHERE ID = %d AND post_type = 'attachment' AND TRIM({$column}) = ''",
                        $change['after'],
                        $attachment_id
                    )
                );
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if (1 === (int) $affected) {
                $changes[$field] = $change;
            }
        }

        if ([] !== $changes) {
            clean_post_cache($attachment_id);
        }

        return $changes;
    }

    /**
     * Describe an attachment and write a caption and/or description with it.
     *
     * Never throws, like generate_ai_alt(): returns '' for every field and
     * records the reason in $last_ai_alt_error.
     *
     * @since 2.21.2
     * @param int      $attachment_id Attachment to describe.
     * @param string[] $fields        Fields wanted besides alt text.
     * @return array{alt: string, caption: string, description: string}
     */
    protected function generate_ai_fields(int $attachment_id, array $fields): array {
        $empty = ['alt' => '', 'caption' => '', 'description' => ''];
        $this->last_ai_alt_error = '';

        try {
            $vision = new \ThinkRank\AI\Vision_Client();

            if (!$vision->is_available()) {
                $this->last_ai_alt_error = __('AI alt text is on, but the selected AI provider cannot describe images or has no API key.', 'thinkrank');

                return $empty;
            }

            $described = $vision->describe_attachment_fields($attachment_id, $this->ai_context($attachment_id), $fields);

            return [
                'alt'         => sanitize_text_field($described['alt']),
                'caption'     => sanitize_text_field($described['caption']),
                'description' => sanitize_textarea_field($described['description']),
            ];
        } catch (\ThinkRank\AI\Rate_Limit_Exception $e) {
            $this->note_rate_limit($e);

            return $empty;
        } catch (\Throwable $e) {
            $this->last_ai_alt_error = wp_strip_all_tags($e->getMessage());

            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug logging only when WP_DEBUG is enabled.
                error_log(sprintf('[ThinkRank] AI image text failed for attachment %d: %s', $attachment_id, $this->last_ai_alt_error));
            }

            return $empty;
        }
    }

    /**
     * The parent post's title, which disambiguates images that are visually
     * ambiguous on their own (a generic chart, a product on white).
     *
     * @since 2.21.2
     * @param int $attachment_id Attachment ID.
     * @return string
     */
    private function ai_context(int $attachment_id): string {
        $parent = (int) get_post_field('post_parent', $attachment_id);

        return $parent > 0 ? (string) get_the_title($parent) : '';
    }

    /**
     * Record a rate limit from the AI provider.
     *
     * @since 2.24.1
     * @param \ThinkRank\AI\Rate_Limit_Exception $e The refusal.
     * @return void
     */
    protected function note_rate_limit(\ThinkRank\AI\Rate_Limit_Exception $e): void {
        // The message was escaped for the exception; the report carries it as text.
        $this->last_ai_alt_error = html_entity_decode(wp_strip_all_tags($e->getMessage()), ENT_QUOTES, 'UTF-8');
        $this->last_rate_limit   = [
            'retry_after' => $e->retry_after(),
            'long_term'   => $e->is_long_term(),
            'message'     => $this->last_ai_alt_error,
        ];
    }

    /**
     * The rate limit the most recent fill ran into, or null.
     *
     * @since 2.24.1
     * @return array{retry_after: int, long_term: bool, message: string}|null
     */
    public function last_rate_limit(): ?array {
        return $this->last_rate_limit;
    }

    /**
     * Whether a caption or description counts as not written.
     *
     * Empty, or core's placeholder: when an image is cropped in the
     * Customizer (site logo, site icon, custom header) and the original has
     * no description, core stores the crop's own file URL as its description
     * (`wp_copy_parent_attachment_properties()`, `WP_Site_Icon`,
     * `Custom_Image_Header`). Core never reads it back. Counting it as
     * written left those images out of every fill without Overwrite (#1627).
     *
     * @since 2.24.1
     * @param int    $attachment_id Attachment ID.
     * @param string $value         Stored caption or description.
     * @return bool
     */
    private function field_is_unset(int $attachment_id, string $value): bool {
        return '' === trim($value) || $this->is_url_placeholder($attachment_id, $value);
    }

    /**
     * Whether a value is only the attachment's own file URL.
     *
     * Matched by file name, against the attached file, the original before
     * `-scaled`, the attachment URL and the GUID, so a domain or https move
     * still matches. Hand-written text, or a link to another file, never does.
     *
     * @since 2.24.1
     * @param int    $attachment_id Attachment ID.
     * @param string $value         Stored value.
     * @return bool
     */
    private function is_url_placeholder(int $attachment_id, string $value): bool {
        $value = trim($value);
        if ('' === $value || preg_match('/\s/', $value) || !preg_match('#^https?://#i', $value)) {
            return false;
        }

        $path = wp_parse_url($value, PHP_URL_PATH);
        if (!is_string($path) || '' === $path) {
            return false;
        }
        $name = wp_basename($path);

        $own = [
            get_attached_file($attachment_id),
            function_exists('wp_get_original_image_path') ? wp_get_original_image_path($attachment_id) : '',
            wp_get_attachment_url($attachment_id),
            (string) wp_parse_url((string) get_post_field('guid', $attachment_id, 'raw'), PHP_URL_PATH),
        ];

        foreach ($own as $candidate) {
            if (is_string($candidate) && '' !== $candidate && wp_basename($candidate) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Alt text an image can get without an AI request, or null.
     *
     * A crop (site logo, site icon, header) copies its original's alt text,
     * caption and description: core links a crop to its original through
     * `post_parent`, and describing it again cost a request. An SVG, which no
     * provider can read, uses its own `<title>` or `<desc>` when that is
     * descriptive (#1627).
     *
     * @since 2.24.1
     * @param int      $attachment_id Attachment ID.
     * @param string[] $fields        Caption/description fields due.
     * @return array<string, string>|null `alt`, `source` ('original' or 'svg') and any fields found.
     */
    private function describe_without_ai(int $attachment_id, array $fields): ?array {
        $parent = $this->original_of($attachment_id);
        if ($parent > 0) {
            $alt = trim((string) get_post_meta($parent, '_wp_attachment_image_alt', true));
            if ('' !== $alt && Alt_Text_Quality::is_descriptive($alt)) {
                return ['alt' => $alt, 'source' => 'original'] + $this->original_fields($attachment_id, $fields);
            }
        }

        if ('image/svg+xml' === (string) get_post_mime_type($attachment_id)) {
            $text = $this->svg_text($attachment_id);
            if ('' !== $text && Alt_Text_Quality::is_descriptive($text)) {
                return ['alt' => $text, 'source' => 'svg'];
            }
        }

        return null;
    }

    /**
     * The image a crop was made from, or 0.
     *
     * @since 2.24.1
     * @param int $attachment_id Attachment ID.
     * @return int
     */
    private function original_of(int $attachment_id): int {
        $parent = (int) get_post_field('post_parent', $attachment_id, 'raw');

        return ($parent > 0 && $parent !== $attachment_id && 'attachment' === get_post_type($parent) && wp_attachment_is_image($parent))
            ? $parent
            : 0;
    }

    /**
     * The caption/description a crop's original has written, by field.
     *
     * @since 2.24.1
     * @param int      $attachment_id Attachment ID (the crop).
     * @param string[] $fields        Fields wanted.
     * @return array<string, string>
     */
    private function original_fields(int $attachment_id, array $fields): array {
        $parent = $this->original_of($attachment_id);
        $values = [];

        if (0 === $parent) {
            return $values;
        }

        foreach ($fields as $field) {
            $value = $this->attachment_field($parent, $field);
            if (!$this->field_is_unset($parent, $value)) {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    /**
     * An SVG's own `<title>`, or else `<desc>`, as plain text.
     *
     * Read with a pattern, not an XML parser, so no entity, external
     * reference or script in the file is ever processed.
     *
     * @since 2.24.1
     * @param int $attachment_id Attachment ID.
     * @return string
     */
    private function svg_text(int $attachment_id): string {
        $path = get_attached_file($attachment_id);
        if (!is_string($path) || !is_readable($path) || (int) filesize($path) > 1048576) {
            return '';
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local upload, not a remote fetch.
        $svg = (string) file_get_contents($path);

        foreach (['title', 'desc'] as $tag) {
            if (!preg_match('#<' . $tag . '\b[^>]*>(.*?)</' . $tag . '>#is', $svg, $m)) {
                continue;
            }

            $text = (string) preg_replace('#<!\[CDATA\[(.*?)\]\]>#s', '$1', $m[1]);
            $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $text = sanitize_text_field($text);
            if ('' !== $text) {
                return mb_substr($text, 0, 125);
            }
        }

        return '';
    }

    /**
     * fill_attachment_alt() with the alt source chosen for this call only.
     *
     * The saved `alt_source` stays as it is, so an agent can ask for AI alt
     * text on one image without switching the whole site over (#1123).
     *
     * @since 2.17.0
     * @param int    $attachment_id The attachment ID.
     * @param bool   $overwrite     Replace alt text the image already has.
     * @param string $alt_source    'template' or 'ai'.
     * @return bool As fill_attachment_alt().
     */
    public function fill_attachment_alt_from(int $attachment_id, bool $overwrite, string $alt_source): bool {
        $previous                  = $this->alt_source_override;
        $this->alt_source_override = $this->normalize_alt_source($alt_source);

        try {
            return $this->fill_attachment_alt($attachment_id, $overwrite);
        } finally {
            $this->alt_source_override = $previous;
        }
    }

    /**
     * Note that an attachment's alt text changed, and clear what rendered it.
     *
     * @since 2.12.0
     * @param int  $attachment_id Attachment whose alt text was just written.
     * @param bool $purge         False when nothing can be displaying this attachment yet.
     * @return void
     */
    protected function record_alt_write(int $attachment_id, bool $purge = true): void {
        // Recorded during a bulk run whatever $purge says: the batch resolves
        // the whole list at the end, and bulk_fill_missing_alt() counts its
        // writes from this list.
        if (null !== $this->deferred_alt_purge) {
            $this->deferred_alt_purge[] = $attachment_id;

            return;
        }

        // A fresh upload cannot be on any page, so there is nothing to clear
        // and nothing for thinkrank_image_alt_updated to report. Listeners
        // that care about new files already have core's add_attachment.
        if (!$purge) {
            return;
        }

        $this->purge_alt_caches([$attachment_id]);
    }

    /**
     * Drop cached renderings of every page that shows these attachments.
     *
     * Alt text is written to post meta but read out of HTML that other
     * software has already rendered and stored, so the write alone changes
     * nothing a visitor sees. Elementor keeps rendered widgets for 24 hours by
     * default and page caches keep whole documents, which is how an agent came
     * to report a successful alt-text write against a page still showing the
     * old words (#763).
     *
     * @since 2.12.0
     * @param int[] $attachment_ids Attachments whose alt text changed.
     * @return array{posts: int[], warnings: string[]} Posts purged, and caches left for the user to clear.
     */
    public function purge_alt_caches(array $attachment_ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $attachment_ids))));

        if ([] === $ids) {
            $this->last_alt_cache_purge = ['posts' => [], 'warnings' => []];

            return $this->last_alt_cache_purge;
        }

        // One lookup for the whole set, kept per attachment: a bulk batch is
        // up to 200 images, and one query per image is the cost the batch
        // lookup exists to avoid (#926).
        $usage  = Attachment_Usage::usage($ids);
        $posts  = $usage['posts'];
        $purged = Cache_Purger::purge_posts($posts);

        foreach ($ids as $id) {
            /**
             * Fires after ThinkRank writes an image's alt text and clears the
             * caches it knows about.
             *
             * Builders and cache layers ThinkRank does not handle can listen
             * here to drop their own rendering of the affected posts.
             *
             * @since 2.12.0
             * @since 2.15.0 `$post_ids` holds only the posts found to display
             *               this attachment. A bulk batch used to pass every
             *               post found for the whole batch to each image.
             *
             * @param int   $attachment_id The attachment whose alt text changed.
             * @param int[] $post_ids      Posts found to display that attachment.
             */
            do_action('thinkrank_image_alt_updated', $id, $usage['by_attachment'][$id] ?? []);
        }

        $warnings = Cache_Purger::warnings();

        // The lookup stops at Attachment_Usage::MAX_POSTS pages. Past that,
        // the pages it never reached still serve the old alt text, and the
        // write reports success over them unless this says otherwise.
        if ($usage['truncated']) {
            $warnings[] = sprintf(
                /* translators: %d: number of pages whose cached copy was cleared. */
                _n(
                    'Only %d page showing the updated images was cleared from the cache, and the images appear on more pages than ThinkRank clears at once. Clear your page cache to show the new alt text everywhere.',
                    'Only %d pages showing the updated images were cleared from the cache, and the images appear on more pages than ThinkRank clears at once. Clear your page cache to show the new alt text everywhere.',
                    count($posts),
                    'thinkrank'
                ),
                count($posts)
            );
        }

        $this->last_alt_cache_purge = [
            'posts'    => $purged,
            'warnings' => $warnings,
        ];

        return $this->last_alt_cache_purge;
    }

    /**
     * The outcome of the most recent alt-text cache purge in this request.
     *
     * @since 2.12.0
     * @return array{posts: int[], warnings: string[]}
     */
    public function last_alt_cache_purge(): array {
        return $this->last_alt_cache_purge;
    }

    /**
     * Why the most recent fill_attachment_alt() call wrote nothing.
     *
     * 'low_quality' when the template produced a value that describes
     * nothing ("1", "image", "IMG 1234"); '' otherwise.
     *
     * @since 2.17.0
     * @return string
     */
    public function last_fill_skip_reason(): string {
        return $this->last_fill_skip_reason;
    }

    /**
     * The alt source in force: this call's override, else the saved setting.
     *
     * @since 2.17.0
     * @param array<string, mixed> $settings Saved image SEO settings.
     * @return string 'template' or 'ai'.
     */
    private function resolve_alt_source(array $settings): string {
        return $this->alt_source_override
            ?? $this->normalize_alt_source((string) ($settings['alt_source'] ?? 'template'));
    }

    /**
     * Coerce a value to one of ALT_SOURCES, defaulting to the template.
     *
     * @since 2.17.0
     * @param string $source Requested source.
     * @return string
     */
    private function normalize_alt_source(string $source): string {
        return in_array($source, self::ALT_SOURCES, true) ? $source : 'template';
    }

    /**
     * Why AI alt text cannot be produced right now, or null when it can.
     *
     * An explicit request for AI alt text must not quietly come back as
     * template text: that is the filler the caller asked AI to avoid. The
     * abilities check this first and refuse with the reason.
     *
     * @since 2.17.0
     * @return string|null User-facing reason, or null when AI is ready.
     */
    public function ai_alt_unavailable_reason(): ?string {
        $blocked = \ThinkRank\AI\Spend_Guard::blocked_reason();
        if (null !== $blocked) {
            return \ThinkRank\AI\Spend_Guard::message_for($blocked);
        }

        try {
            $available = (new \ThinkRank\AI\Vision_Client())->is_available();
        } catch (\Throwable $e) {
            $available = false;
        }

        if (!$available) {
            return __('AI alt text needs an AI provider that can read images (OpenAI, Anthropic or Gemini, or an OpenAI-compatible model marked as able to describe images) with its API key set under Settings > AI Provider.', 'thinkrank');
        }

        return null;
    }

    /**
     * Why switching the saved alt source to AI must be refused, or null.
     *
     * Saving `ai` with no provider that can read images left every later
     * fill on the template while reporting AI (#1208). Only a switch is
     * refused: a payload that resends the source already stored is let
     * through, so it cannot block saving the other settings beside it.
     *
     * @since 2.17.0
     * @param array<string, mixed> $settings Settings about to be saved.
     * @return string|null User-facing reason, or null when the save may go ahead.
     */
    public function ai_alt_source_save_error(array $settings): ?string {
        if ('ai' !== ($settings['alt_source'] ?? null)) {
            return null;
        }

        $stored = $this->get_settings('site');
        if ('ai' === ($stored['alt_source'] ?? null)) {
            return null;
        }

        return $this->ai_alt_unavailable_reason();
    }

    /**
     * Why the last explicit AI alt request wrote nothing.
     *
     * Set when a call that asked for AI itself (fill_attachment_alt_from(),
     * or a batch with `alt_source`) could not get a description, and cleared
     * at the start of every fill. A source taken from the saved setting falls
     * back to the template instead and leaves this empty, unless the image
     * already had a real description and kept it, in which case the AI's
     * reason is kept here (#1039).
     *
     * @since 2.17.0
     * @return string The reason, or '' when the last fill did not fail that way.
     */
    public function last_ai_alt_error(): string {
        return $this->last_ai_alt_error;
    }

    /**
     * The AI budget after a call, with how many requests the call itself used.
     *
     * @since 2.17.0
     * @param int $used_before Requests used today before the call began.
     * @return array<string, mixed>
     */
    public function ai_budget_report(int $used_before): array {
        $status = \ThinkRank\AI\Spend_Guard::status();

        return [
            'requests_used'   => max(0, (int) $status['used_today'] - $used_before),
            'used_today'      => (int) $status['used_today'],
            'daily_limit'     => (int) $status['daily_limit'],
            'remaining_today' => $status['remaining_today'],
            'blocked'         => (bool) $status['blocked'],
            'message'         => (string) $status['message'],
        ];
    }

    /**
     * An AI description, or '' when it is filler.
     *
     * A provider can answer "image" or a file name as readily as a template
     * can, and the AI path skipped the quality gate, so an explicit AI batch
     * wrote "image" to every image it was given (#1211). Filler is treated as
     * a failed description: the reason is recorded for the caller to report,
     * and the usual AI-failure handling (a failure, or the template fallback
     * for the saved setting) takes over.
     *
     * @since 2.17.0
     * @param string $value What generate_ai_alt() returned.
     * @return string
     */
    private function ai_alt_or_empty(string $value): string {
        if ('' === $value || Alt_Text_Quality::is_descriptive($value)) {
            return $value;
        }

        $this->last_ai_alt_error = sprintf(
            /* translators: %s: the text the AI provider returned. */
            __('The AI provider returned "%s", which does not describe the image.', 'thinkrank'),
            $value
        );

        return '';
    }

    /**
     * Describe an attachment with the vision model.
     *
     * Never throws: alt text generation runs in batches over a whole media
     * library, and one unreadable image or a rate-limit blip must not abort
     * the run. Returns '' and records the reason in $last_ai_alt_error, so
     * the caller can fall back to the template or report the failure rather
     * than count a silent fallback as a success (#1039).
     *
     * @since 1.28.0
     * @since 2.17.0 Protected, and records why it returned ''.
     * @param int $attachment_id Attachment to describe.
     * @return string Alt text, or '' when unavailable.
     */
    protected function generate_ai_alt(int $attachment_id): string {
        $this->last_ai_alt_error = '';

        try {
            $vision = new \ThinkRank\AI\Vision_Client();

            if (!$vision->is_available()) {
                $this->last_ai_alt_error = __('AI alt text is on, but the selected AI provider cannot describe images or has no API key.', 'thinkrank');

                return '';
            }

            $alt = sanitize_text_field($vision->describe_attachment($attachment_id, $this->ai_context($attachment_id)));
            if ('' === $alt) {
                $this->last_ai_alt_error = __('The AI returned no description for this image.', 'thinkrank');
            }

            return $alt;
        } catch (\ThinkRank\AI\Rate_Limit_Exception $e) {
            $this->note_rate_limit($e);

            return '';
        } catch (\Throwable $e) {
            $this->last_ai_alt_error = wp_strip_all_tags($e->getMessage());

            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug logging only when WP_DEBUG is enabled.
                error_log(sprintf('[ThinkRank] AI alt text failed for attachment %d: %s', $attachment_id, $this->last_ai_alt_error));
            }

            return '';
        }
    }

    /**
     * Fill alt text across the Media Library in a single batch.
     *
     * Iterates images by ascending ID using offset/limit so callers can page
     * through large libraries without exhausting memory or hitting timeouts.
     *
     * @since 1.19.1
     * @param array $args {
     *     @type int  $offset    Starting offset into the image set. Default 0.
     *     @type int  $limit     Batch size (clamped 1–200). Default 50.
     *     @type bool $overwrite Overwrite existing alt text. Default false.
     *     @type bool $dry_run   Work out the values and return them as `proposed`
     *                           without writing anything or calling the AI. Default false.
     *     @type string $alt_source 'template' or 'ai' for this batch only. Default: the saved setting.
     *     @type bool   $caption     With the AI source, also write empty captions, for this batch
     *                               only. Default: the saved `media_ai_caption`.
     *     @type bool   $description Same for descriptions. Default: the saved `media_ai_description`.
     * }
     * @return array {
     *     @type int  $total       Total images in the library.
     *     @type int  $processed   Images looked at in this batch.
     *     @type int  $updated     Images whose alt text was written.
     *     @type int  $skipped     Images left unchanged (already had alt / no value).
     *     @type int  $offset      The offset this batch started at.
     *     @type int  $next_offset The offset to pass for the next batch.
     *     @type int  $remaining   Images still to process after this batch.
     *     @type bool $done        True when the whole library has been processed.
     *     @type int  $skipped_low_quality Images the template would only have given
     *                                     filler ("1", "image"), left without alt text.
     *     @type int  $skipped_no_permission Images the current user cannot edit, left unchanged.
     *     @type string $alt_source The source this batch used.
     *     @type int    $failed     Only when the batch asked for AI: images it could not describe, left unchanged.
     *     @type array  $failures   Only when the batch asked for AI: each of those images, with the reason.
     *     @type array  $ai_budget  Only when the source is AI: requests this batch used and what is left today.
     *     @type int    $template_fallbacks Only when the source is AI: changes written from the template
     *                                      because the provider could not describe the image.
     *     @type string $ai_unavailable Only when the saved source is AI but AI cannot run: why, and the
     *                                  batch ran as a template batch.
     *     @type int    $ai_failed AI mode: images the vision call failed for in this batch.
     *     @type string $ai_error  AI mode: the first failure's message, or ''.
     *     @type int    $captions_written     Only when the batch writes AI captions: how many it wrote.
     *     @type int    $descriptions_written Only when the batch writes AI descriptions: how many it wrote.
     *     @type array  $rate_limited Only when the AI provider refused a request with a 429: the batch
     *                                stopped at that image (attachment_id) and left it as it was, and
     *                                next_offset points at it. retry_after is the wait in seconds (0 when
     *                                unknown); long_term is true for a quota that will not lift soon.
     * }
     */
    public function bulk_fill_missing_alt(array $args = []): array {
        $previous_override        = $this->alt_source_override;
        $previous_fields_active   = $this->ai_fields_active;
        $previous_fields_override = $this->ai_fields_override;
        if (isset($args['alt_source']) && is_string($args['alt_source'])) {
            $this->alt_source_override = $this->normalize_alt_source($args['alt_source']);
        }
        // Dry runs preview only template output, even on a site whose saved source is AI.
        if (!empty($args['dry_run'])) {
            $this->alt_source_override = 'template';
        }
        $this->ai_fields_active = true;
        foreach (\ThinkRank\AI\Vision_Client::FIELDS as $field) {
            if (isset($args[$field]) && is_bool($args[$field])) {
                $this->ai_fields_override           = $this->ai_fields_override ?? [];
                $this->ai_fields_override[$field] = $args[$field];
            }
        }
        try {
            return $this->run_alt_batch($args);
        } finally {
            $this->alt_source_override = $previous_override;
            $this->ai_fields_active    = $previous_fields_active;
            $this->ai_fields_override  = $previous_fields_override;
        }
    }

    /**
     * Run one bounded batch under its temporary source selection.
     *
     * @param array<string, mixed> $args Batch inputs.
     * @return array<string, mixed>
     */
    private function run_alt_batch(array $args): array {
        $offset    = max(0, (int) ($args['offset'] ?? 0));
        $limit     = min(200, max(1, (int) ($args['limit'] ?? 50)));
        $overwrite = !empty($args['overwrite']);
        $dry_run   = !empty($args['dry_run']);

        $settings = $this->get_settings('site');
        $source   = $this->resolve_alt_source($settings);

        // AI chosen by the saved setting, with no provider that can read
        // images (or the AI budget paused): every image would fall back to
        // the template anyway. Run the batch as a template batch and say so,
        // instead of reporting AI, an AI budget and the AI batch cap for text
        // the template wrote (#1208). A batch that asked for AI itself is
        // refused by the abilities before it gets here.
        $ai_unavailable = null;
        if (!$dry_run && 'ai' === $source && null === $this->alt_source_override) {
            $ai_unavailable = $this->ai_alt_unavailable_reason();
            if (null !== $ai_unavailable) {
                // bulk_fill_missing_alt() restores the override afterwards.
                $this->alt_source_override = 'template';
                $source                    = 'template';
            }
        }

        $used_before = 'ai' === $source ? \ThinkRank\AI\Spend_Guard::used_today() : 0;

        // In AI mode every image is a paid provider call that takes seconds,
        // so a 200-image batch would both surprise the user's bill and blow
        // past max_execution_time. Cap the batch and let the caller page —
        // `remaining` already drives that loop.
        if (!$dry_run && 'ai' === $source) {
            $limit = min($limit, self::AI_BATCH_LIMIT);
        }

        $total = $this->count_images();

        $ids = get_posts([
            'post_type'      => 'attachment',
            'post_mime_type' => 'image',
            // Must cover the same set count_images() counts, or the pager can
            // never reach the total. 'inherit' alone excluded private-status
            // attachments — which media-protection and membership plugins do
            // create — while count_images() still counted them (#322).
            'post_status'      => ['inherit', 'private', 'publish', 'draft', 'pending', 'future'],
            'numberposts'      => $limit,
            'offset'           => $offset,
            'fields'           => 'ids',
            'orderby'          => 'ID',
            'order'            => 'ASC',
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- The pager must walk the same unfiltered set count_images() counts, or it can never reach the total (#322).
            'suppress_filters' => true,
        ]);

        $processed = 0;

        // Hold every purge until the batch is done: see $deferred_alt_purge.
        $this->deferred_alt_purge = [];
        $this->bulk_alt_changes   = [];
        $this->bulk_low_quality   = [];
        $this->bulk_dry_run       = $dry_run;
        $this->bulk_ai_failures   = [];
        $this->bulk_ai_errors     = [];

        // The REST route only asks for thinkrank_image_seo, which a site
        // owner can grant to an author. Without a per-image check that author
        // could rewrite alt text on everyone's media, overwrite included
        // (#1210). Only a request with a logged-in user is checked: the upload
        // hook, cron and WP-CLI without --user act for the site itself.
        $check_edit    = get_current_user_id() > 0;
        $not_permitted = 0;

        // Where a rate limit stopped the batch: the image it refused, which
        // the next batch starts from (#1627).
        $rate_limited = null;
        $stopped_at   = null;

        try {
            foreach (array_values($ids) as $index => $id) {
                $processed++;

                if ($check_edit && !current_user_can('edit_post', (int) $id)) {
                    $not_permitted++;
                    continue;
                }

                $this->fill_attachment_alt((int) $id, $overwrite);

                // Every other image in the batch would be refused as well, so
                // none of them is sent.
                if (null !== $this->last_rate_limit) {
                    $rate_limited = $this->last_rate_limit + ['attachment_id' => (int) $id];
                    $stopped_at   = $index;
                    $processed--;
                    break;
                }
            }
        } finally {
            $written                   = array_values(array_unique($this->deferred_alt_purge ?? []));
            $changes                   = $this->bulk_alt_changes ?? [];
            $low_quality               = count(array_unique($this->bulk_low_quality ?? []));
            $failures                  = $this->bulk_ai_failures ?? [];
            $ai_errors                 = $this->bulk_ai_errors ?? [];
            $this->deferred_alt_purge  = null;
            $this->bulk_alt_changes    = null;
            $this->bulk_ai_failures    = null;
            $this->bulk_ai_errors      = null;
            $this->bulk_low_quality    = null;
            $this->bulk_dry_run        = false;
            $cache                     = $this->purge_alt_caches($written);
        }

        // An AI batch names the source of every change: an image the provider
        // could not describe falls back to the template (#1208).
        $with_source = 'ai' === $source;
        $change_rows = array_map(
            static function (int $id, array $change) use ($with_source): array {
                $row = ['id' => $id, 'before' => $change['before'], 'after' => $change['after']];
                if ($with_source) {
                    $row['source'] = $change['source'] ?? 'template';
                }
                // AI captions and descriptions written with the alt text (#1058).
                foreach (\ThinkRank\AI\Vision_Client::FIELDS as $field) {
                    if (isset($change[$field])) {
                        $row[$field] = $change[$field];
                    }
                }

                return $row;
            },
            array_keys($changes),
            array_values($changes)
        );

        // A dry run previews template candidates only. It is not a preview of
        // the saved AI source, and its offsets are not an exact-write selection.
        if ($dry_run) {
            $next_offset = $offset + count($ids);

            return [
                'dry_run'             => true,
                'alt_source'          => 'template',
                'total'               => $total,
                'processed'           => $processed,
                'updated'             => 0,
                'skipped'             => max(0, $processed - count($change_rows)),
                'skipped_low_quality' => $low_quality,
                'skipped_no_permission' => $not_permitted,
                'offset'              => $offset,
                'next_offset'         => $next_offset,
                'remaining'           => empty($ids) ? 0 : max(0, $total - $next_offset),
                'done'                => empty($ids) || $next_offset >= $total,
                'proposed'            => $change_rows,
                'changes'             => [],
                'cache'               => ['posts_purged' => 0, 'warnings' => []],
            ];
        }

        // Counted from the writes that actually happened, not from what
        // fill_attachment_alt() returned. It answers true for an image whose
        // stored alt already equals the generated value, which is the right
        // answer to "does this image have its alt text?" and the wrong one to
        // "how many did you change" — a re-run over a correct library reported
        // every image as updated while writing nothing. `updated` and
        // `skipped` have documented the write, not the return value, since
        // this method was added.
        // `updated` stays the count of alt text writes. An image whose alt
        // text was kept while its caption or description was written is a
        // write too, so it is not counted as skipped (#1058).
        $changed = count($written);
        $updated = max(0, $changed - count(array_filter(
            $change_rows,
            static function (array $row): bool {
                return $row['before'] === $row['after'];
            }
        )));
        $failed  = count($failures);
        $skipped = max(0, $processed - $changed - $failed);

        $next_offset = $offset + (null !== $stopped_at ? $stopped_at : count($ids));

        // An empty batch means there is nothing left to walk, whatever the
        // total claims. Deriving `done` from the count alone let any drift
        // between the two queries strand the caller on a batch that could
        // never advance the offset, and the admin UI answers that by
        // re-requesting up to 10,000 times.
        $exhausted = empty($ids);
        $remaining = $exhausted ? 0 : max(0, $total - $next_offset);
        $done      = null === $rate_limited && ($exhausted || $next_offset >= $total);

        // Bulk writes change the Site SEO Analyzer's "images have alt text" coverage.
        if ($changed > 0) {
            $this->flush_analyzer_cache();
        }

        $report = [
            'total'       => $total,
            'processed'   => $processed,
            'updated'     => $updated,
            'skipped'     => $skipped,
            'offset'      => $offset,
            'next_offset' => $next_offset,
            'remaining'   => $remaining,
            'done'        => $done,
            'skipped_low_quality' => $low_quality,
            'skipped_no_permission' => $not_permitted,
            'changes'     => $change_rows,
            'cache'       => [
                'posts_purged' => count($cache['posts']),
                'warnings'     => $cache['warnings'],
            ],
            // AI mode only: images the vision call failed for. They kept the
            // alt text they had, or got the template when they had none.
            'ai_failed'   => count($ai_errors),
            'ai_error'    => (string) (array_values(array_filter($ai_errors))[0] ?? ''),
            'alt_source'  => $source,
        ];

        if (null !== $ai_unavailable) {
            $report['ai_unavailable'] = $ai_unavailable;
        }

        // The provider refused the request: the batch stopped at that image
        // and left it as it was. A short-term limit lifts after retry_after
        // seconds; a long-term one (a daily quota, a spent balance) does not
        // lift until the provider resets it (#1627).
        if (null !== $rate_limited) {
            $report['rate_limited'] = $rate_limited;
        }

        // Only a batch that asked for AI itself records failures; one run
        // from the saved setting falls back to the template instead. Those
        // images keep the alt text they had.
        if ([] !== $failures || 'ai' === ($args['alt_source'] ?? null)) {
            $report['failed']   = $failed;
            $report['failures'] = array_map(
                static function (int $id, string $reason): array {
                    return ['id' => $id, 'reason' => $reason];
                },
                array_keys($failures),
                array_values($failures)
            );
        }

        // Only a batch that writes AI captions or descriptions reports them.
        $fields_on = 'ai' === $source ? $this->ai_fields_enabled($settings) : [];
        foreach ($fields_on as $field) {
            $report[$field === 'caption' ? 'captions_written' : 'descriptions_written'] = count(array_filter(
                $change_rows,
                static function (array $row) use ($field): bool {
                    return isset($row[$field]);
                }
            ));
        }

        // Each AI image is a paid request. Report what this batch spent and
        // what is left today, so an agent paging through a library can stop
        // before the budget runs out rather than after (#1123).
        if ('ai' === $source) {
            $report['ai_budget']          = $this->ai_budget_report($used_before);
            $report['template_fallbacks'] = count(array_filter(
                $change_rows,
                static function (array $row): bool {
                    return 'template' === $row['source'];
                }
            ));
        }

        return $report;
    }

    /**
     * Media Library alt-text coverage stats for the settings UI.
     *
     * @since 1.19.1
     * @return array{total:int,with_alt:int,missing:int}
     */
    public function get_media_alt_stats(): array {
        $total    = $this->count_images();
        $with_alt = $this->count_images_with_alt();

        return [
            'total'    => $total,
            'with_alt' => $with_alt,
            'missing'  => max(0, $total - $with_alt),
        ];
    }

    /**
     * Note a new attachment for the fill on upload, to run once its resized
     * images exist.
     *
     * add_attachment fires before wp_generate_attachment_metadata() creates
     * the sub-sizes, so an AI fill run there found no scaled version, fell
     * back to the original, and refused any original over the vision size
     * limit (#1626). The fill now runs from fill_after_metadata(). An
     * attachment whose metadata is never generated in this request (one
     * inserted by code) is filled at shutdown, as it would have been before.
     *
     * @since 2.22.1
     *
     * @param int $attachment_id The newly created attachment ID.
     * @return void
     */
    public function queue_upload_fill(int $attachment_id): void {
        if ($attachment_id <= 0) {
            return;
        }

        $this->pending_upload_fills[$attachment_id] = true;

        if (false === has_action('shutdown', [$this, 'fill_pending_uploads'])) {
            add_action('shutdown', [$this, 'fill_pending_uploads']);
        }
    }

    /**
     * wp_generate_attachment_metadata filter: run the fill on upload for an
     * attachment created in this request, now that its sizes are saved.
     *
     * Only an attachment queued by queue_upload_fill() is filled, and only
     * once: regenerating thumbnails later calls the same function with the
     * same context, and must not send every image to the AI again. The
     * metadata is returned untouched, and a failing fill never breaks it.
     *
     * With WordPress 7.1 client-side media processing the upload request
     * generates the metadata without any sizes, and the browser sends them
     * afterwards to the finalize route, which runs this filter again with the
     * `update` context in a later request. Filling on the first call read the
     * original and refused a large one, the bug this fixes, so that upload is
     * marked instead and filled on finalize, or by CLIENT_SIZES_HOOK if
     * finalize never comes.
     *
     * @since 2.22.1
     *
     * @param mixed  $metadata      Attachment metadata.
     * @param mixed  $attachment_id Attachment ID.
     * @param string $context       `create` for an upload, `update` for a
     *                              finalize or a regeneration.
     * @return mixed The metadata, unchanged.
     */
    public function fill_after_metadata($metadata, $attachment_id = 0, $context = 'create') {
        $attachment_id = (int) $attachment_id;

        if ($attachment_id <= 0) {
            return $metadata;
        }

        // The finalize request of a client-side upload: its sizes are in
        // place now, so this is the moment to fill it.
        if ('update' === $context && get_post_meta($attachment_id, self::CLIENT_SIZES_META, true)) {
            $this->fill_after_client_sizes($attachment_id);

            return $metadata;
        }

        if (!isset($this->pending_upload_fills[$attachment_id])) {
            return $metadata;
        }

        unset($this->pending_upload_fills[$attachment_id]);

        // WordPress left the sizes to the browser for this upload.
        if (false !== has_filter('intermediate_image_sizes_advanced', '__return_empty_array')) {
            update_post_meta($attachment_id, self::CLIENT_SIZES_META, time());
            wp_schedule_single_event(time() + self::CLIENT_SIZES_WAIT, self::CLIENT_SIZES_HOOK, [$attachment_id]);

            return $metadata;
        }

        try {
            $this->maybe_auto_fill_on_upload($attachment_id);
        } catch (\Throwable $e) {
            unset($e);
        }

        return $metadata;
    }

    /**
     * Fill a client-side upload once its sizes are saved, or once the wait
     * for them is over. Runs once: the mark is cleared first.
     *
     * @since 2.22.1
     *
     * @param int $attachment_id Attachment ID.
     * @return void
     */
    public function fill_after_client_sizes($attachment_id): void {
        $attachment_id = (int) $attachment_id;

        if ($attachment_id <= 0 || !get_post_meta($attachment_id, self::CLIENT_SIZES_META, true)) {
            return;
        }

        delete_post_meta($attachment_id, self::CLIENT_SIZES_META);
        wp_clear_scheduled_hook(self::CLIENT_SIZES_HOOK, [$attachment_id]);

        try {
            $this->maybe_auto_fill_on_upload($attachment_id);
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /**
     * Fill the attachments created in this request whose metadata was never
     * generated, at shutdown.
     *
     * @since 2.22.1
     *
     * @return void
     */
    public function fill_pending_uploads(): void {
        $pending                    = array_keys($this->pending_upload_fills);
        $this->pending_upload_fills = [];

        foreach ($pending as $attachment_id) {
            try {
                $this->maybe_auto_fill_on_upload((int) $attachment_id);
            } catch (\Throwable $e) {
                unset($e);
            }
        }
    }

    /**
     * Auto-fill hook target — save alt text for a freshly uploaded image.
     *
     * Gated by the `save_alt_to_media` + `auto_fill_on_upload` settings so it is a
     * no-op unless the feature is enabled. Respects the overwrite preference.
     *
     * @since 1.19.1
     * @param int $attachment_id The newly created attachment ID.
     * @return void
     */
    public function maybe_auto_fill_on_upload(int $attachment_id): void {
        $settings = $this->get_settings('site');

        if (empty($settings['save_alt_to_media']) || empty($settings['auto_fill_on_upload'])) {
            return;
        }

        if (!wp_attachment_is_image($attachment_id)) {
            return;
        }

        // No cache purge: this runs in the upload request, so the file was created
        // seconds ago and no page can be displaying it yet. Skipping the lookup
        // keeps a bulk media import off two unindexed postmeta scans per file.
        // The saved caption/description switches apply here too (#1058).
        $previous               = $this->ai_fields_active;
        $this->ai_fields_active = true;
        try {
            $this->fill_attachment_alt($attachment_id, !empty($settings['media_alt_overwrite']), false);
        } finally {
            $this->ai_fields_active = $previous;
        }
    }

    /**
     * Total number of image attachments in the library.
     *
     * Counted with an explicit `post_status != 'trash'` rather than through
     * wp_count_attachments(). The helper applies that filter internally, which
     * looked equivalent — but it left the two halves of get_media_alt_stats()
     * with different notions of which images exist, and only one of them said
     * so out loud. Spelling the filter out here keeps this query and
     * count_images_with_alt() visibly in step (#321).
     *
     * @since 1.19.1
     * @return int
     */
    private function count_images(): int {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- indexed COUNT; short-lived admin action
        return (int) $this->wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->wpdb->posts}
             WHERE post_type = 'attachment'
               AND post_mime_type LIKE 'image/%'
               AND post_status != 'trash'"
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Number of image attachments that already have descriptive alt text.
     *
     * Filler such as "1", "3-4", "image" or "IMG_1234" does not count
     * (#1124, #1207): see Alt_Text_Coverage::count_covered().
     *
     * Carries the same `post_status != 'trash'` filter as count_images(), so a
     * trashed image can never be counted as covered against a total it is not
     * part of. Matches the Site SEO Analyzer's alt-text check, which applies
     * the same filter to both of its counts.
     *
     * @since 1.19.1
     * @return int
     */
    private function count_images_with_alt(): int {
        return Alt_Text_Coverage::count_covered($this->wpdb);
    }

    /**
     * Bust the Site SEO Analyzer's cached result so its alt-text coverage refreshes.
     *
     * Uses the analyzer's transient key directly to avoid instantiating it here.
     *
     * @since 1.19.1
     * @return void
     */
    private function flush_analyzer_cache(): void {
        // Ask the analyzer rather than duplicating its transient key here — the
        // literal drifted out of sync the moment anyone renamed it.
        if (class_exists('ThinkRank\\SEO\\SEO_Analyzer')) {
            (new SEO_Analyzer())->flush_cache();
        }
    }
}
