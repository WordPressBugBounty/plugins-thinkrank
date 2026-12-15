<?php
/**
 * Social Meta Manager Class
 *
 * Universal social media meta tag generation and optimization for all platforms.
 * Implements 2025 social media SEO best practices with real Open Graph and Twitter Card
 * specifications, social image optimization, and platform-specific handling.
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
 * Social Meta Manager Class
 *
 * Generates and validates social media meta tags for all supported platforms.
 * Provides context-aware social meta generation with image optimization and
 * platform-specific meta tag handling.
 *
 * @since 1.0.0
 */
class Social_Meta_Manager extends Abstract_SEO_Manager {

    /**
     * Supported social media platforms with their specifications
     *
     * @since 1.0.0
     * @var array
     */
    private array $supported_platforms = [
        'facebook' => [
            'og_required' => ['og:title', 'og:type', 'og:image', 'og:url'],
            'og_recommended' => ['og:description', 'og:site_name', 'og:locale'],
            'og_optional' => ['og:updated_time', 'og:see_also', 'og:video', 'og:audio'],
            'image_min_width' => 600,
            'image_min_height' => 315,
            'image_recommended_ratio' => 1.91,
            'title_max_length' => 60,
            'description_max_length' => 160
        ],
        'twitter' => [
            'card_types' => self::TWITTER_CARD_TYPES,
            'required' => ['twitter:card', 'twitter:title'],
            'recommended' => ['twitter:description', 'twitter:image', 'twitter:site'],
            'optional' => ['twitter:creator', 'twitter:player', 'twitter:app:name'],
            'image_min_width' => 300,
            'image_min_height' => 157,
            'image_max_size' => 5242880, // 5MB
            'title_max_length' => 70,
            'description_max_length' => 200
        ],
        'linkedin' => [
            'og_required' => ['og:title', 'og:type', 'og:image', 'og:url'],
            'og_recommended' => ['og:description'],
            'image_min_width' => 1200,
            'image_min_height' => 627,
            'image_recommended_ratio' => 1.91,
            'title_max_length' => 70,
            'description_max_length' => 160
        ],
        'pinterest' => [
            'required' => ['og:title', 'og:type', 'og:image', 'og:url'],
            'recommended' => ['og:description', 'og:site_name'],
            'image_min_width' => 600,
            'image_min_height' => 900,
            'image_recommended_ratio' => 0.67, // 2:3 ratio
            'title_max_length' => 100,
            // Pinterest has no tag of its own: it reads og:description, which
            // the frontend caps at max_description_length. Previewing 500
            // promised up to 340 characters that are never emitted.
            'description_max_length' => 160
        ],
        'whatsapp' => [
            'og_required' => ['og:title', 'og:type', 'og:image', 'og:url'],
            'og_recommended' => ['og:description'],
            'image_min_width' => 300,
            'image_min_height' => 200,
            'title_max_length' => 65,
            'description_max_length' => 160
        ]
    ];

    /**
     * The twitter_card_type values.
     *
     * @since 2.18.1
     * @var string[]
     */
    public const TWITTER_CARD_TYPES = ['summary', 'summary_large_image', 'app', 'player'];

    /**
     * Every og_type value the plugin has offered: the settings screen's
     * (website, article, blog, business), the per-context defaults
     * (product), the keys of the type map below and the standard Open Graph
     * types the validator recommends. The update ability and this manager's
     * schema both read it (#1344).
     *
     * @since 2.18.1
     * @var string[]
     */
    public const OG_TYPES = [
        'website', 'article', 'blog', 'business', 'product', 'book', 'profile', 'video', 'music',
        'music.song', 'music.album', 'video.movie', 'video.episode',
    ];

    /**
     * Open Graph types with their specifications
     *
     * @since 1.0.0
     * @var array
     */
    private array $og_types = [
        'website' => ['og:title', 'og:type', 'og:image', 'og:url'],
        'article' => ['og:title', 'og:type', 'og:image', 'og:url', 'article:author', 'article:published_time'],
        'product' => ['og:title', 'og:type', 'og:image', 'og:url', 'product:price:amount', 'product:price:currency'],
        'video' => ['og:title', 'og:type', 'og:image', 'og:url', 'og:video', 'video:duration'],
        'music' => ['og:title', 'og:type', 'og:image', 'og:url', 'music:duration', 'music:album'],
        'book' => ['og:title', 'og:type', 'og:image', 'og:url', 'book:author', 'book:isbn'],
        'profile' => ['og:title', 'og:type', 'og:image', 'og:url', 'profile:first_name', 'profile:last_name']
    ];

    /**
     * Constructor
     *
     * @since 1.0.0
     */
    public function __construct() {
        parent::__construct('social_meta');
    }

    /**
     * The site-wide social title template, or '' when none is set (#1807).
     *
     * @since 2.26.2
     * @return string Raw template, e.g. "%title%".
     */
    public static function title_template(): string {
        $settings = (new self())->get_settings('site');

        return trim((string) ($settings['og_title_template'] ?? ''));
    }

    /**
     * The post or term a social title belongs to, for the title filters.
     *
     * Content data carries the post ID; a term archive has none, so the
     * queried term stands in.
     *
     * @param array<string, mixed> $data Content data.
     * @return int Post or term ID, 0 when there is none.
     */
    private static function social_object_id(array $data): int {
        $id = (int) ($data['post_id'] ?? 0);
        if ($id > 0) {
            return $id;
        }

        $queried = function_exists('get_queried_object') ? get_queried_object() : null;

        return $queried instanceof \WP_Term ? (int) $queried->term_id : 0;
    }

    /**
     * Run og:title or twitter:title through its public filter (#1807).
     *
     * There was no filter on og:title at all, so a site could not drop the
     * Site Title from its share cards even with a snippet. Both output paths
     * (this class and SEO_Manager's basic emitters) call this, so a hook sees
     * every title that is printed.
     *
     * @since 2.26.2
     *
     * @param string $hook      'thinkrank_og_title' or 'thinkrank_twitter_title'.
     * @param string $title     Title about to be printed.
     * @param string $context   Context type ('site', 'post', 'page', 'category', ...).
     * @param int    $object_id Post or term ID, 0 when there is none.
     * @return string
     */
    public static function filter_social_title(string $hook, string $title, string $context, int $object_id): string {
        /**
         * Filters the og:title or twitter:title ThinkRank prints.
         *
         * @since 2.26.2
         *
         * @param string $title     Resolved title.
         * @param string $context   Context type ('site', 'post', 'page', 'category', ...).
         * @param int    $object_id Post or term ID, 0 when there is none.
         */
        $filtered = apply_filters($hook, $title, $context, $object_id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $hook is thinkrank_og_title or thinkrank_twitter_title.

        return is_string($filtered) ? $filtered : $title;
    }

    /**
     * Generate Open Graph tags for content
     *
     * @since 1.0.0
     *
     * @param array  $data     Content data for OG generation
     * @param string $context  Context type ('site', 'post', 'page', etc.)
     * @param string $platform Target platform ('facebook', 'linkedin', etc.)
     * @return array Generated Open Graph tags
     */
    public function generate_og_tags(array $data, string $context = 'site', string $platform = 'facebook'): array {
        $platform = strtolower($platform);
        if (!isset($this->supported_platforms[$platform])) {
            $platform = 'facebook'; // Default fallback
        }

        $platform_spec = $this->supported_platforms[$platform];
        $og_tags = [];

        // OG type: the type the user explicitly chose, otherwise derived from
        // the context. This used to call determine_og_type() unconditionally,
        // overwriting the value extract_social_content_data() had already read
        // from the setting — so the Content Type dropdown, the abilities API
        // and every imported og:type were silently discarded (#398).
        $og_type = ($data['type'] ?? '') !== ''
            ? $data['type']
            : $this->determine_og_type($context, $data);
        $og_tags['og:type'] = $og_type;

        // Required OG tags
        // og:title must render the full resolved Open Graph title. The 60-char
        // cap in optimize_title_for_platform() is an SEO-title recommendation for
        // search results and does not apply to the og:title social tag, so use the
        // resolved title verbatim (falling back to the site name when empty).
        // Stripped: a title carrying markup is attribute-escaped into this tag,
        // so the reader sees a literal `&lt;em&gt;` rather than emphasis (#640).
        $og_tags['og:title'] = self::filter_social_title(
            'thinkrank_og_title',
            \ThinkRank\Frontend\SEO_Manager::strip_title_tags(
                ($data['title'] ?? '') !== '' ? (string) $data['title'] : (string) get_bloginfo('name')
            ),
            $context,
            self::social_object_id($data)
        );
        // `?:` rather than `??`: the key is always present, seeded as '', so the
        // null-coalesce could never reach the fallback. og:url was emitted empty
        // and then dropped by the !empty() guard in output_social_og_tags(),
        // which is why archives carried no og:url at all (#388).
        // Normalized for the site's scheme preference, so og:url and the
        // canonical can never disagree about http vs https (#638); the same
        // consistency #182 was about.
        $og_tags['og:url'] = \ThinkRank\SEO\Url_Scheme::apply(
            ($data['url'] ?? '') !== '' ? $data['url'] : $this->get_current_url()
        );
        
        // Image handling with optimization
        if (!empty($data['image'])) {
            $optimized_image = $this->optimize_image_for_platform($data['image'], $platform);
            $og_tags['og:image'] = $optimized_image['url'];
            // Emit og:image:secure_url for https images (parity with the basic
            // emitter), so crawlers that prefer the secure URL get it.
            if (!empty($optimized_image['url']) && strpos((string) $optimized_image['url'], 'https://') === 0) {
                $og_tags['og:image:secure_url'] = $optimized_image['url'];
            }
            if (!empty($optimized_image['width'])) {
                $og_tags['og:image:width'] = $optimized_image['width'];
            }
            if (!empty($optimized_image['height'])) {
                $og_tags['og:image:height'] = $optimized_image['height'];
            }
            if (!empty($optimized_image['type'])) {
                $og_tags['og:image:type'] = $optimized_image['type'];
            }
            if (!empty($optimized_image['alt'])) {
                $og_tags['og:image:alt'] = $optimized_image['alt'];
            }
        } else {
            // Fallback to site default image
            $default_image = $this->get_default_social_image();
            if ($default_image) {
                $og_tags['og:image'] = $default_image;
            }
        }

        // Recommended OG tags
        if (!empty($data['description'])) {
            $og_tags['og:description'] = $this->optimize_description_for_platform($data['description'], $platform);
        }

        $og_tags['og:site_name'] = $data['site_name'] ?? self::default_og_site_name('');
        $og_tags['og:locale'] = $data['locale'] ?? $this->get_og_locale();

        // Context-specific OG tags
        $og_tags = $this->add_context_specific_og_tags($og_tags, $context, $data, $og_type);

        // Platform-specific optimizations
        $og_tags = $this->apply_platform_specific_optimizations($og_tags, $platform, $data);

        return $og_tags;
    }

    /**
     * Generate Twitter Card tags for content
     *
     * @since 1.0.0
     *
     * @param array  $data    Content data for Twitter Card generation
     * @param string $context Context type ('site', 'post', 'page', etc.)
     * @return array Generated Twitter Card tags
     */
    public function generate_twitter_tags(array $data, string $context = 'site'): array {
        $twitter_tags = [];
        
        // Determine card type based on content
        $card_type = $this->determine_twitter_card_type($data, $context);
        $twitter_tags['twitter:card'] = $card_type;

        // Required tags. Prefer a per-post Twitter-specific title, falling back
        // to the resolved og:title/SEO title. Render it in full — the length cap
        // in optimize_title_for_platform() is an SEO-title recommendation for
        // search results, not a rule for the twitter:title social tag.
        $twitter_title = ($data['twitter_title'] ?? '') !== '' ? $data['twitter_title'] : ($data['title'] ?? '');
        $twitter_tags['twitter:title'] = self::filter_social_title(
            'thinkrank_twitter_title',
            \ThinkRank\Frontend\SEO_Manager::strip_title_tags(
                $twitter_title !== '' ? (string) $twitter_title : (string) get_bloginfo('name')
            ),
            $context,
            self::social_object_id($data)
        );

        // Recommended tags. Prefer a per-object Twitter-specific description,
        // falling back to the resolved OG/meta description — mirroring the
        // twitter:title cascade above. This lookup did not exist, so a Twitter
        // description saved on the Social tab persisted, read back, and was
        // then dropped in favour of the OG description (#406).
        $twitter_description = ($data['twitter_description'] ?? '') !== ''
            ? $data['twitter_description']
            : (string) ($data['description'] ?? '');
        if ($twitter_description !== '') {
            $twitter_tags['twitter:description'] = $this->optimize_description_for_platform($twitter_description, 'twitter');
        }

        // Image handling - prioritize Twitter-specific image
        $twitter_image = !empty($data['twitter_image']) ? $data['twitter_image'] : ($data['image'] ?? '');
        if (!empty($twitter_image)) {
            $optimized_image = $this->optimize_image_for_platform($twitter_image, 'twitter');
            $twitter_tags['twitter:image'] = $optimized_image['url'];
            if (!empty($optimized_image['alt'])) {
                $twitter_tags['twitter:image:alt'] = $optimized_image['alt'];
            }
        }

        // Site and creator information
        $twitter_site = $this->get_twitter_site_handle();
        if ($twitter_site) {
            $twitter_tags['twitter:site'] = $twitter_site;
        }

        $twitter_creator = $this->get_twitter_creator_handle();
        if ($twitter_creator) {
            $twitter_tags['twitter:creator'] = $twitter_creator;
        } elseif (!empty($data['author']['twitter'])) {
            // Fallback to author data if available
            $twitter_tags['twitter:creator'] = $data['author']['twitter'];
        }

        // Card-specific tags
        $twitter_tags = $this->add_twitter_card_specific_tags($twitter_tags, $card_type, $data, $context);

        return $twitter_tags;
    }

    /**
     * Optimize social image for platform requirements
     *
     * @since 1.0.0
     *
     * @param string $image_url Image URL to optimize
     * @param string $platform  Target platform
     * @return array Optimized image data
     */
    public function optimize_social_image(string $image_url, string $platform): array {
        return $this->optimize_image_for_platform($image_url, $platform);
    }

    /**
     * Generate social media preview data
     *
     * @since 1.0.0
     *
     * @param array  $data     Content data
     * @param string $platform Target platform
     * @return array Preview data for the platform
     */
    public function preview_social_post(array $data, string $platform): array {
        $preview = [
            'platform' => $platform,
            'valid' => false,
            'preview_url' => '',
            'title' => '',
            'description' => '',
            'image' => '',
            'warnings' => [],
            'suggestions' => []
        ];

        switch ($platform) {
            case 'facebook':
            case 'linkedin':
                $og_tags = $this->generate_og_tags($data, 'post', $platform);
                $preview = $this->generate_og_preview($og_tags, $platform, $preview);
                break;
            case 'twitter':
                $twitter_tags = $this->generate_twitter_tags($data, 'post');
                $preview = $this->generate_twitter_preview($twitter_tags, $preview);
                break;
            case 'pinterest':
                $og_tags = $this->generate_og_tags($data, 'post', $platform);
                $preview = $this->generate_pinterest_preview($og_tags, $preview);
                break;
            default:
                $preview['warnings'][] = 'Unsupported platform for preview generation';
        }

        return $preview;
    }

    /**
     * Validate SEO settings (implements interface)
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @param string $context Optional context for focused validation
     * @return array Validation results
     */
    public function validate_settings(array $settings, string $context = 'all'): array {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
            'suggestions' => [],
            'score' => 100
        ];

        // Add detailed field validation breakdown
        $field_details = $this->get_detailed_field_validation($settings, $context);
        $validation['field_details'] = $field_details;

        // Convert field details to validation format
        foreach ($field_details as $field) {
            switch ($field['status']) {
                case 'error':
                    $validation['errors'][] = $field['label'];
                    $validation['valid'] = false;
                    $validation['score'] -= 15;
                    break;
                case 'warning':
                    $validation['warnings'][] = $field['label'];
                    $validation['score'] -= 8;
                    break;
                case 'suggestion':
                    $validation['suggestions'][] = $field['label'];
                    $validation['score'] -= 3;
                    break;
            }
        }

        // Ensure score doesn't go below 0
        $validation['score'] = max(0, $validation['score']);


        // Validate general enabled setting (Social Media tab format)
        if (isset($settings['enabled'])) {
            // Convert string booleans to actual booleans
            if (is_string($settings['enabled'])) {
                $settings['enabled'] = filter_var($settings['enabled'], FILTER_VALIDATE_BOOLEAN);
            }
            if (!is_bool($settings['enabled'])) {
                $validation['errors'][] = 'enabled must be a boolean value';
                $validation['valid'] = false;
            }
        }

        // Validate Open Graph settings (Social Media tab format)
        if (isset($settings['enable_open_graph'])) {
            // Convert string booleans to actual booleans
            if (is_string($settings['enable_open_graph'])) {
                $settings['enable_open_graph'] = filter_var($settings['enable_open_graph'], FILTER_VALIDATE_BOOLEAN);
            }
            if (!is_bool($settings['enable_open_graph'])) {
                $validation['errors'][] = 'enable_open_graph must be a boolean value';
                $validation['valid'] = false;
            }
        }

        // Validate Twitter Cards settings (Social Media tab format)
        if (isset($settings['enable_twitter_cards'])) {
            // Convert string booleans to actual booleans
            if (is_string($settings['enable_twitter_cards'])) {
                $settings['enable_twitter_cards'] = filter_var($settings['enable_twitter_cards'], FILTER_VALIDATE_BOOLEAN);
            }
            if (!is_bool($settings['enable_twitter_cards'])) {
                $validation['errors'][] = 'enable_twitter_cards must be a boolean value';
                $validation['valid'] = false;
            }
        }

        // Validate Twitter settings (only when relevant)
        if ($context === 'all' || $context === 'twitter' || $context === 'twitter-cards') {
            // Validate Twitter username format
            if (isset($settings['twitter_username']) && !empty($settings['twitter_username'])) {
                $username = trim($settings['twitter_username']);

                // Remove @ if present (we store without @, add @ in output)
                $clean_username = ltrim($username, '@');

                if (empty($clean_username)) {
                    $validation['errors'][] = 'twitter_username cannot be empty';
                    $validation['valid'] = false;
                } elseif (strlen($clean_username) > 15) {
                    $validation['errors'][] = 'twitter_username must be 15 characters or less';
                    $validation['valid'] = false;
                } elseif (!preg_match('/^[A-Za-z0-9_]+$/', $clean_username)) {
                    $validation['errors'][] = 'twitter_username can only contain letters, numbers, and underscores';
                    $validation['valid'] = false;
                }

                // Update the setting to store without @ for consistency
                $settings['twitter_username'] = $clean_username;
            }

            // Validate Twitter creator format
            if (isset($settings['twitter_creator']) && !empty($settings['twitter_creator'])) {
                $creator = trim($settings['twitter_creator']);

                // Remove @ if present (we store without @, add @ in output)
                $clean_creator = ltrim($creator, '@');

                if (empty($clean_creator)) {
                    $validation['errors'][] = 'twitter_creator cannot be empty';
                    $validation['valid'] = false;
                } elseif (strlen($clean_creator) > 15) {
                    $validation['errors'][] = 'twitter_creator must be 15 characters or less';
                    $validation['valid'] = false;
                } elseif (!preg_match('/^[A-Za-z0-9_]+$/', $clean_creator)) {
                    $validation['errors'][] = 'twitter_creator can only contain letters, numbers, and underscores';
                    $validation['valid'] = false;
                }

                // Update the setting to store without @ for consistency
                $settings['twitter_creator'] = $clean_creator;
            }

            // Validate Twitter card type
            if (isset($settings['twitter_card_type'])) {
                $valid_types = self::TWITTER_CARD_TYPES;
                if (!in_array($settings['twitter_card_type'], $valid_types, true)) {
                    $validation['errors'][] = 'twitter_card_type must be one of: ' . implode(', ', $valid_types);
                    $validation['valid'] = false;
                }
            }
        }

        // Validate OG type
        if (isset($settings['og_type'])) {
            $valid_types = ['website', 'article', 'book', 'profile', 'music.song', 'music.album', 'video.movie', 'video.episode'];
            if (!in_array($settings['og_type'], $valid_types, true)) {
                $validation['warnings'][] = 'og_type should be one of the standard Open Graph types for best compatibility';
            }
        }

        // Validate image dimensions
        if (isset($settings['og_image_width']) && (!is_numeric($settings['og_image_width']) || $settings['og_image_width'] < 200)) {
            $validation['warnings'][] = 'og_image_width should be at least 200 pixels for optimal social sharing';
        }

        if (isset($settings['og_image_height']) && (!is_numeric($settings['og_image_height']) || $settings['og_image_height'] < 200)) {
            $validation['warnings'][] = 'og_image_height should be at least 200 pixels for optimal social sharing';
        }

        // Validate description length
        if (isset($settings['max_description_length']) && (!is_numeric($settings['max_description_length']) || $settings['max_description_length'] < 50 || $settings['max_description_length'] > 300)) {
            $validation['warnings'][] = 'max_description_length should be between 50 and 300 characters';
        }

        // Legacy validation for backward compatibility (only when legacy fields are actually present)
        if (isset($settings['og_enabled'])) {
            // Convert string booleans to actual booleans
            if (is_string($settings['og_enabled'])) {
                $settings['og_enabled'] = filter_var($settings['og_enabled'], FILTER_VALIDATE_BOOLEAN);
            }
            if (!is_bool($settings['og_enabled'])) {
                $validation['errors'][] = 'og_enabled must be a boolean value';
                $validation['valid'] = false;
            }
        }

        if (isset($settings['twitter_enabled'])) {
            // Convert string booleans to actual booleans
            if (is_string($settings['twitter_enabled'])) {
                $settings['twitter_enabled'] = filter_var($settings['twitter_enabled'], FILTER_VALIDATE_BOOLEAN);
            }
            if (!is_bool($settings['twitter_enabled'])) {
                $validation['errors'][] = 'twitter_enabled must be a boolean value';
                $validation['valid'] = false;
            }
        }

        // Validate Twitter card type
        if (isset($settings['twitter_card_type'])) {
            $valid_card_types = $this->supported_platforms['twitter']['card_types'];
            if (!in_array($settings['twitter_card_type'], $valid_card_types, true)) {
                $validation['errors'][] = 'Invalid Twitter card type. Must be one of: ' . implode(', ', $valid_card_types);
                $validation['valid'] = false;
            }
        }

        // The default Open Graph and Twitter images are checked in the field
        // details above only while their feature is switched on, but they are
        // stored (and shown in the admin preview's src) either way.
        $flagged = [];
        foreach ($field_details as $field) {
            if ('error' === ($field['status'] ?? '')) {
                $flagged[] = $field['field'] ?? '';
            }
        }
        foreach (['default_og_image' => 'Default Open Graph image', 'default_twitter_image' => 'Default Twitter Card image'] as $key => $label) {
            if (!empty($settings[$key]) && !in_array($key, $flagged, true)
                && !\ThinkRank\Core\Url_Validator::is_http_url($settings[$key])) {
                $validation['errors'][] = $label . ' must be an http or https URL.';
                $validation['valid'] = false;
            }
        }

        // Validate default image
        if (isset($settings['default_image']) && !empty($settings['default_image'])) {
            if (!\ThinkRank\Core\Url_Validator::is_http_url($settings['default_image'])) {
                $validation['errors'][] = 'default_image must be an http or https URL';
                $validation['valid'] = false;
            } else {
                // Check image dimensions and format
                $image_validation = $this->validate_social_image($settings['default_image']);
                if (!$image_validation['valid']) {
                    $validation['warnings'] = array_merge($validation['warnings'], $image_validation['warnings']);
                }
            }
        }

        // Validate Twitter site handle
        if (isset($settings['twitter_site']) && !empty($settings['twitter_site'])) {
            if (!preg_match('/^@[a-zA-Z0-9_]{1,15}$/', $settings['twitter_site'])) {
                $validation['errors'][] = 'twitter_site must be a valid Twitter handle (e.g., @username)';
                $validation['valid'] = false;
            }
        }

        // Validate custom OG tags
        if (isset($settings['custom_og_tags']) && !empty($settings['custom_og_tags'])) {
            if (!is_array($settings['custom_og_tags'])) {
                $validation['errors'][] = 'custom_og_tags must be an array';
                $validation['valid'] = false;
            } else {
                foreach ($settings['custom_og_tags'] as $property => $content) {
                    if (!is_string($property) || !is_string($content)) {
                        $validation['errors'][] = 'Custom OG tags must have string property names and content';
                        $validation['valid'] = false;
                        break;
                    }
                }
            }
        }

        // Validate platform verification codes / IDs (Instagram, TikTok, YouTube,
        // WhatsApp, Facebook App ID, Pinterest) against the shared format rules.
        // Single source of truth — also enforced on the Social Platforms REST save
        // path via self::validate_platform_field(). See get_platform_field_validation_rules().
        foreach (self::get_platform_field_validation_rules() as $field_key => $rule) {
            if (isset($settings[$field_key]) && $settings[$field_key] !== '') {
                $error = self::validate_platform_field($field_key, $settings[$field_key]);
                if ($error !== null) {
                    $validation['errors'][] = $error;
                    $validation['valid'] = false;
                }
            }
        }

        return $validation;
    }

    /**
     * Setting keys holding a search-engine verification code.
     *
     * @since 2.22.0
     *
     * @return string[]
     */
    public static function get_site_verification_keys(): array {
        return [
            'google_site_verification',
            'bing_site_verification',
            'yandex_site_verification',
            'baidu_site_verification',
        ];
    }

    /**
     * Setting keys whose value may arrive as the whole `<meta>` tag.
     *
     * The four search-engine codes, plus Pinterest, whose Claim page also
     * hands out a whole tag. Pinterest stays out of get_site_verification_keys()
     * because it keeps that list's other rules apart: it is stored encrypted
     * and masked, and an empty value leaves it alone rather than clearing it.
     *
     * @since 2.22.0
     *
     * @return string[]
     */
    public static function get_pasted_tag_keys(): array {
        return array_merge(self::get_site_verification_keys(), ['pinterest_site_verification']);
    }

    /**
     * A submitted platform value, sanitised for storage.
     *
     * For a key in get_pasted_tag_keys() a pasted tag is reduced to its code
     * first: sanitize_text_field() strips a whole element to '', and a save
     * path that skips empty values then reported success while storing
     * nothing (#1684). Every other key is sanitised as text.
     *
     * @since 2.22.0
     *
     * @param string $key   Setting key.
     * @param string $value Submitted value.
     * @return string
     */
    public static function sanitize_platform_value(string $key, string $value): string {
        if (in_array($key, self::get_pasted_tag_keys(), true)) {
            $value = self::extract_verification_code($value, $key);
        }

        return sanitize_text_field($value);
    }

    /**
     * Take the code out of a pasted verification tag.
     *
     * Every one of these engines hands the user a whole `<meta>` element to
     * copy, and a field labelled "verification code" is where people paste it.
     * Storing the tag verbatim emits a meta tag whose content is another meta
     * tag, which verifies nothing and looks like the plugin is broken; failing
     * format validation instead tells someone their correct code is wrong.
     * Reading the `content` attribute out of it is what the user meant either
     * way, and a bare code passes through untouched.
     *
     * Given the setting the value is for, a tag that names another engine is
     * not read: the four fields sit side by side and each engine hands out a
     * whole tag, so the Bing tag lands in the Google field easily, and its
     * code would be published under the Google name, which verifies the site
     * with neither (#1633). foreign_verification_tag() reports it.
     *
     * @since 2.22.0
     *
     * @param string $value Submitted value.
     * @param string $key   Optional. Setting key the value is for.
     * @return string The code.
     */
    public static function extract_verification_code(string $value, string $key = ''): string {
        $value = trim($value);

        if (false === strpos($value, '<')) {
            return $value;
        }

        $expected = self::PLATFORM_META_KEYS[$key] ?? '';

        if ('' !== $expected) {
            $tags = self::parse_meta_tags($value);

            if ([] !== $tags) {
                // The tag named for this field wins, wherever it sits in the
                // paste; a tag with no name is taken at its word, as before.
                foreach ([$expected, ''] as $wanted) {
                    foreach ($tags as $tag) {
                        if ($wanted === $tag['name'] && '' !== $tag['content']) {
                            return $tag['content'];
                        }
                    }
                }

                return '';
            }
        }

        if (preg_match('/content\s*=\s*(["\'])(.*?)\1/i', $value, $matches)) {
            return trim($matches[2]);
        }

        // A tag with no readable content attribute is not a code, and
        // returning the markup would store the angle brackets. Empty is the
        // honest answer; unusable_verification_codes() reports it, so the
        // save is refused rather than claimed.
        return '';
    }

    /**
     * The `<meta>` elements in a pasted value, with their name and content.
     *
     * @since 2.22.0
     *
     * @param string $value Submitted value.
     * @return array<int, array{name: string, content: string}> Name lowercased, '' when absent.
     */
    private static function parse_meta_tags(string $value): array {
        if (!preg_match_all('/<meta\b[^>]*>/i', $value, $elements)) {
            return [];
        }

        $tags = [];

        foreach ($elements[0] as $element) {
            $attributes = [];

            foreach (['name', 'content'] as $attribute) {
                $attributes[$attribute] = preg_match('/\b' . $attribute . '\s*=\s*(["\'])(.*?)\1/i', $element, $match)
                    ? trim($match[2])
                    : '';
            }

            $attributes['name'] = strtolower($attributes['name']);
            $tags[]             = $attributes;
        }

        return $tags;
    }

    /**
     * The name of the tag pasted into a verification field it is not for.
     *
     * Only when the paste holds no tag for the field itself and no tag without
     * a name, which extract_verification_code() would still read.
     *
     * @since 2.22.0
     *
     * @param string $key   Setting key.
     * @param string $value Submitted value.
     * @return string|null The foreign tag's name, or null.
     */
    public static function foreign_verification_tag(string $key, string $value): ?string {
        $expected = self::PLATFORM_META_KEYS[$key] ?? '';

        if ('' === $expected || false === strpos($value, '<')) {
            return null;
        }

        $foreign = null;

        foreach (self::parse_meta_tags($value) as $tag) {
            if ($expected === $tag['name'] || '' === $tag['name']) {
                return null;
            }

            $foreign = $foreign ?? $tag['name'];
        }

        return $foreign;
    }

    /**
     * The field a verification tag name belongs in, as the screen labels it.
     *
     * @param string $name Lowercased meta name.
     * @return string Field label, or '' for a name ThinkRank has no field for.
     */
    private static function verification_field_label(string $name): string {
        switch ($name) {
            case 'google-site-verification':
                return __('Google Search Console', 'thinkrank');
            case 'msvalidate.01':
                return __('Bing Webmaster Tools', 'thinkrank');
            case 'yandex-verification':
                return __('Yandex Webmaster', 'thinkrank');
            case 'baidu-site-verification':
                return __('Baidu Webmaster', 'thinkrank');
            case 'p:domain_verify':
                return __('Pinterest', 'thinkrank');
            case 'instagram-site-verification':
                return __('Instagram', 'thinkrank');
            case 'tiktok-site-verification':
                return __('TikTok', 'thinkrank');
        }

        return '';
    }

    /**
     * The verification codes in a write payload, ready to store.
     *
     * One write contract for every entry point that stores these four codes
     * (the Social Platforms route, the update ability, Settings Management),
     * so none of them can drift into its own rules again:
     *
     * - a key that is absent is not an edit and is left out;
     * - an explicitly empty value is a removal and comes back as '';
     * - anything else has its code taken out of a pasted tag, then sanitised;
     *   if nothing usable is left the key is left out, so a tag with no
     *   content attribute never wipes the stored code.
     *
     * Format validation is the caller's, against validate_platform_field().
     *
     * @since 2.22.0
     *
     * @param array $settings Submitted settings, keyed by setting key.
     * @return array<string,string> Verification key => value to store.
     */
    public static function sanitize_verification_codes(array $settings): array {
        $codes = [];

        foreach (self::get_site_verification_keys() as $key) {
            if (!array_key_exists($key, $settings)
                || !(is_scalar($settings[$key]) || null === $settings[$key])) {
                continue;
            }

            $value = trim((string) $settings[$key]);

            if ('' === $value) {
                $codes[$key] = '';
                continue;
            }

            $value = sanitize_text_field(self::extract_verification_code($value, $key));

            if ('' !== $value) {
                $codes[$key] = $value;
            }
        }

        return $codes;
    }

    /**
     * Verification fields submitted with something that holds no code.
     *
     * sanitize_verification_codes() leaves such a key out, so a pasted tag
     * without a content attribute never wipes the stored code. Left at that,
     * every save path reported success while nothing was stored and the field
     * went back to the old code. Each caller refuses the save with these
     * messages instead, the same way it refuses a malformed code.
     *
     * @since 2.22.0
     *
     * @param array $settings Submitted settings, keyed by setting key.
     * @return array<string,string> Verification key => error message.
     */
    public static function unusable_verification_codes(array $settings): array {
        $errors = [];

        // Pinterest too: its tag is pasted the same way, and with nothing
        // usable in it the save used to answer success and store nothing.
        foreach (self::get_pasted_tag_keys() as $key) {
            if (!array_key_exists($key, $settings) || !is_scalar($settings[$key])) {
                continue;
            }

            $value = trim((string) $settings[$key]);

            if ('' === $value || '' !== sanitize_text_field(self::extract_verification_code($value, $key))) {
                continue;
            }

            $foreign = self::foreign_verification_tag($key, $value);

            if (null === $foreign) {
                $errors[$key] = __('No verification code found. Paste the code, or the whole meta tag including its content attribute.', 'thinkrank');
                continue;
            }

            $label = self::verification_field_label($foreign);

            $errors[$key] = '' !== $label
                /* translators: 1: name of the pasted meta tag, 2: the field it belongs in, 3: the meta tag this field expects. */
                ? sprintf(__('This is the %1$s tag, which belongs in the %2$s field. Paste the %3$s tag here.', 'thinkrank'), $foreign, $label, self::PLATFORM_META_KEYS[$key])
                /* translators: 1: name of the pasted meta tag, 2: the meta tag this field expects. */
                : sprintf(__('This is a %1$s tag, not a %2$s tag. Paste the %2$s tag here.', 'thinkrank'), $foreign, self::PLATFORM_META_KEYS[$key]);
        }

        return $errors;
    }

    /**
     * Format-validation rules for social platform verification codes / IDs.
     *
     * Single source of truth for the per-field format constraints, shared by
     * validate_settings() and the Social Platforms REST endpoint
     * (ThinkRank\API\Social_Platforms_Endpoint) so a value that is accepted on
     * one path is accepted on the other. These mirror the `pattern` entries in
     * get_settings_schema(); sanitization strips unsafe characters but does not
     * enforce shape, so these rules back it with real validation.
     *
     * @since 1.14.0
     *
     * @return array<string, array{pattern: string, message: string}> Map of field key => rule.
     */
    public static function get_platform_field_validation_rules(): array {
        return [
            'facebook_app_id' => [
                'pattern' => '/^[0-9]+$/',
                'message' => __('Facebook App ID must contain digits only.', 'thinkrank'),
            ],
            // Deliberately loose. Every one of these is a token whose format
            // the search engine owns and has changed before, and a pattern
            // tight enough to describe today's token rejects tomorrow's while
            // telling the user their correct code is wrong. The alphabet is
            // what is worth asserting; the length bound only catches a paste
            // of something that is plainly not a code. Each message states
            // the length as well, because a code cut short while copying uses
            // only allowed characters and would otherwise be refused with a
            // message that is already true of it (#1632).
            'google_site_verification' => [
                'pattern' => '/^[A-Za-z0-9_-]{10,128}$/',
                'message' => __('Google verification codes are 10 to 128 letters, numbers, dashes and underscores. Check that the whole code was copied.', 'thinkrank'),
            ],
            'bing_site_verification' => [
                'pattern' => '/^[A-Za-z0-9]{12,128}$/',
                'message' => __('Bing verification codes are 12 to 128 letters and numbers. Check that the whole code was copied.', 'thinkrank'),
            ],
            'yandex_site_verification' => [
                'pattern' => '/^[A-Za-z0-9]{8,128}$/',
                'message' => __('Yandex verification codes are 8 to 128 letters and numbers. Check that the whole code was copied.', 'thinkrank'),
            ],
            'baidu_site_verification' => [
                'pattern' => '#^[A-Za-z0-9_=+/-]{8,128}$#',
                'message' => __('Baidu verification codes are 8 to 128 letters, numbers and the characters = + / - _. Check that the whole code was copied.', 'thinkrank'),
            ],
            'pinterest_site_verification' => [
                'pattern' => '/^[a-f0-9]{32}$/',
                'message' => __('Pinterest site verification must be a 32-character hexadecimal string.', 'thinkrank'),
            ],
            'instagram_verification' => [
                'pattern' => '/^[a-zA-Z0-9_-]{20,}$/',
                'message' => __('Instagram verification must be at least 20 characters (letters, numbers, underscore, dash).', 'thinkrank'),
            ],
            'tiktok_verification' => [
                'pattern' => '/^[a-zA-Z0-9_-]{20,}$/',
                'message' => __('TikTok verification must be at least 20 characters (letters, numbers, underscore, dash).', 'thinkrank'),
            ],
            'youtube_channel_id' => [
                'pattern' => '/^UC[a-zA-Z0-9_-]{22}$/',
                'message' => __('YouTube channel ID must start with "UC" followed by 22 characters (letters, numbers, underscore, dash).', 'thinkrank'),
            ],
            'whatsapp_business_id' => [
                'pattern' => '/^[0-9]{10,15}$/',
                'message' => __('WhatsApp Business ID must be 10-15 digits.', 'thinkrank'),
            ],
        ];
    }

    /**
     * Validate a single social platform field value against its shared format rule.
     *
     * Returns null for fields with no format rule (e.g. facebook_admins) and for
     * empty values, so callers can validate an arbitrary settings map and only
     * act on genuine format violations.
     *
     * @since 1.14.0
     *
     * @param string $key   Field key.
     * @param mixed  $value Field value.
     * @return string|null  Error message when the value violates the format, null otherwise.
     */
    public static function validate_platform_field(string $key, $value): ?string {
        $rules = self::get_platform_field_validation_rules();

        if (!isset($rules[$key]) || $value === '' || $value === null) {
            return null;
        }

        if (!preg_match($rules[$key]['pattern'], (string) $value)) {
            return $rules[$key]['message'];
        }

        return null;
    }

    /**
     * Get detailed field validation breakdown
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @param string $context Context for specific validation
     * @return array Detailed field validation results
     */
    private function get_detailed_field_validation(array $settings, string $context = 'all'): array {
        $field_details = [];

        // Return tab-specific validation based on context
        switch ($context) {
            case 'open-graph':
                return $this->validate_open_graph_fields($settings);
            case 'twitter-cards':
                return $this->validate_twitter_fields($settings);
            default:
                // For 'all' or unknown context, return only Social Media fields (Open Graph + Twitter)
                $field_details = array_merge($field_details, $this->validate_open_graph_fields($settings));
                $field_details = array_merge($field_details, $this->validate_twitter_fields($settings));
                return $field_details;
        }
    }

    /**
     * Validate Open Graph fields
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Open Graph field validation results
     */
    private function validate_open_graph_fields(array $settings): array {
        $field_details = [];

        // Open Graph Enabled
        if (!empty($settings['enable_open_graph'])) {
            $field_details[] = [
                'field' => 'enable_open_graph',
                'label' => 'Open Graph is enabled for social media sharing.',
                'status' => 'valid',
                'icon' => '✓'
            ];

            // Site Name validation
            if (!empty($settings['og_site_name'])) {
                if (strlen($settings['og_site_name']) <= 60) {
                    $field_details[] = [
                        'field' => 'og_site_name',
                        'label' => 'Site name is properly configured for Open Graph.',
                        'status' => 'valid',
                        'icon' => '✓'
                    ];
                } else {
                    $field_details[] = [
                        'field' => 'og_site_name',
                        'label' => 'Site name is longer than 60 characters, may be truncated.',
                        'status' => 'warning',
                        'icon' => '⚠'
                    ];
                }
            } else {
                $field_details[] = [
                    'field' => 'og_site_name',
                    'label' => 'Site name is required for Open Graph.',
                    'status' => 'error',
                    'icon' => '✗'
                ];
            }

            // Description validation
            if (!empty($settings['og_description'])) {
                $length = strlen($settings['og_description']);
                if ($length >= 120 && $length <= 160) {
                    $field_details[] = [
                        'field' => 'og_description',
                        'label' => 'Description is properly configured for social sharing.',
                        'status' => 'valid',
                        'icon' => '✓'
                    ];
                } else {
                    $field_details[] = [
                        'field' => 'og_description',
                        'label' => 'Description length could be optimized (120-160 characters recommended).',
                        'status' => 'warning',
                        'icon' => '⚠'
                    ];
                }
            } else {
                $field_details[] = [
                    'field' => 'og_description',
                    'label' => 'Description is recommended for better social sharing.',
                    'status' => 'warning',
                    'icon' => '⚠'
                ];
            }

            // Content Type validation
            if (!empty($settings['og_type'])) {
                $field_details[] = [
                    'field' => 'og_type',
                    'label' => 'Content type is configured for Open Graph.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'og_type',
                    'label' => 'Content type should be specified.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

            // Default Image validation
            if (!empty($settings['default_og_image'])) {
                // http(s) only, and refused rather than warned about: the
                // value becomes og:image and the admin preview's src, and a
                // javascript: URL passed is_valid().
                if (\ThinkRank\Core\Url_Validator::is_http_url($settings['default_og_image'])) {
                    $field_details[] = [
                        'field' => 'default_og_image',
                        'label' => 'Default Open Graph image is configured.',
                        'status' => 'valid',
                        'icon' => '✓'
                    ];
                } else {
                    $field_details[] = [
                        'field' => 'default_og_image',
                        'label' => 'Default Open Graph image must be an http or https URL.',
                        'status' => 'error',
                        'icon' => '✗'
                    ];
                }
            } else {
                $field_details[] = [
                    'field' => 'default_og_image',
                    'label' => 'Default image is recommended for social sharing.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

        } else {
            $field_details[] = [
                'field' => 'enable_open_graph',
                'label' => 'Open Graph is disabled. Enable for better social media sharing.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        return $field_details;
    }

    /**
     * Validate Twitter fields
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array to validate
     * @return array Twitter field validation results
     */
    private function validate_twitter_fields(array $settings): array {
        $field_details = [];

        // Twitter Cards Enabled
        if (!empty($settings['enable_twitter_cards'])) {
            $field_details[] = [
                'field' => 'enable_twitter_cards',
                'label' => 'Twitter Cards are enabled for Twitter sharing.',
                'status' => 'valid',
                'icon' => '✓'
            ];

            // Twitter Username validation
            if (!empty($settings['twitter_username'])) {
                $username = trim($settings['twitter_username']);
                $clean_username = ltrim($username, '@');

                if (strlen($clean_username) <= 15 && preg_match('/^[A-Za-z0-9_]+$/', $clean_username)) {
                    $field_details[] = [
                        'field' => 'twitter_username',
                        'label' => 'Twitter username is properly formatted.',
                        'status' => 'valid',
                        'icon' => '✓'
                    ];
                } else {
                    $field_details[] = [
                        'field' => 'twitter_username',
                        'label' => 'Twitter username format is invalid (max 15 chars, letters/numbers/underscore only).',
                        'status' => 'error',
                        'icon' => '✗'
                    ];
                }
            } else {
                $field_details[] = [
                    'field' => 'twitter_username',
                    'label' => 'Twitter username recommended for better attribution.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

            // Twitter Creator validation
            if (!empty($settings['twitter_creator'])) {
                $creator = trim($settings['twitter_creator']);
                $clean_creator = ltrim($creator, '@');

                if (strlen($clean_creator) <= 15 && preg_match('/^[A-Za-z0-9_]+$/', $clean_creator)) {
                    $field_details[] = [
                        'field' => 'twitter_creator',
                        'label' => 'Twitter creator is properly formatted.',
                        'status' => 'valid',
                        'icon' => '✓'
                    ];
                } else {
                    $field_details[] = [
                        'field' => 'twitter_creator',
                        'label' => 'Twitter creator format is invalid (max 15 chars, letters/numbers/underscore only).',
                        'status' => 'error',
                        'icon' => '✗'
                    ];
                }
            } else {
                $field_details[] = [
                    'field' => 'twitter_creator',
                    'label' => 'Twitter creator recommended for content attribution.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

            // Card Type validation
            $valid_card_types = self::TWITTER_CARD_TYPES;
            if (!empty($settings['twitter_card_type']) && in_array($settings['twitter_card_type'], $valid_card_types, true)) {
                $field_details[] = [
                    'field' => 'twitter_card_type',
                    'label' => 'Twitter Card type is properly configured.',
                    'status' => 'valid',
                    'icon' => '✓'
                ];
            } else {
                $field_details[] = [
                    'field' => 'twitter_card_type',
                    'label' => 'Valid Twitter Card type is required.',
                    'status' => 'error',
                    'icon' => '✗'
                ];
            }

            // Default Twitter Image validation
            if (!empty($settings['default_twitter_image'])) {
                if (\ThinkRank\Core\Url_Validator::is_http_url($settings['default_twitter_image'])) {
                    $field_details[] = [
                        'field' => 'default_twitter_image',
                        'label' => 'Default Twitter Card image is configured.',
                        'status' => 'valid',
                        'icon' => '✓'
                    ];
                } else {
                    $field_details[] = [
                        'field' => 'default_twitter_image',
                        'label' => 'Default Twitter Card image must be an http or https URL.',
                        'status' => 'error',
                        'icon' => '✗'
                    ];
                }
            } else {
                $field_details[] = [
                    'field' => 'default_twitter_image',
                    'label' => 'Default image recommended for Twitter sharing.',
                    'status' => 'suggestion',
                    'icon' => '⚠'
                ];
            }

        } else {
            $field_details[] = [
                'field' => 'enable_twitter_cards',
                'label' => 'Twitter Cards are disabled. Enable for better Twitter sharing.',
                'status' => 'suggestion',
                'icon' => '⚠'
            ];
        }

        return $field_details;
    }


    /**
     * Get output data for frontend rendering (implements interface)
     *
     * @since 1.0.0
     *
     * @param string      $context_type   The context type
     * @param int|null    $context_id     Optional. Context ID
     * @param string|null $fallback_title       Optional. Effective SEO title to
     *                                           use when no per-post Open Graph
     *                                           title override is set, so
     *                                           rendered output mirrors the
     *                                           document title and the Social
     *                                           metabox preview.
     * @param string|null $fallback_description Optional. Effective meta
     *                                           description, used as the
     *                                           Open Graph description fallback
     *                                           for the same parity reason.
     * @return array Output data ready for frontend rendering
     */
    public function get_output_data(string $context_type, ?int $context_id, ?string $fallback_title = null, ?string $fallback_description = null): array {
        // Memoize per request: the OG, Twitter and platform wp_head callbacks
        // each call this with the same arguments, so the extraction work +
        // Site_Identity_Manager instantiation would otherwise run three times.
        $cache_key = $context_type . ':' . ($context_id ?? 0) . ':' . md5((string) $fallback_title . '|' . (string) $fallback_description);
        if (isset($this->output_data_cache[$cache_key])) {
            return $this->output_data_cache[$cache_key];
        }

        $settings = $this->get_settings($context_type, $context_id);
        $output = [
            'og_tags' => [],
            // Secondary og:image entries. A separate list because $og_tags is
            // keyed by property name and so can hold exactly one 'og:image'
            // (#636); the emitter writes these straight after the primary.
            'og_extra_images' => [],
            'twitter_tags' => [],
            'meta_tags' => [],
            'platform_tags' => [],
            // Per-feature flags so each emitter can honor its own toggle. The
            // aggregate `enabled` (true if either is on) is kept for callers
            // that only care whether social output ran at all.
            'og_enabled' => false,
            'twitter_enabled' => false,
            'enabled' => false,
        ];

        // Check if individual social features are enabled
        $og_enabled = !empty($settings['enable_open_graph'] ?? $settings['og_enabled'] ?? false);
        $twitter_enabled = !empty($settings['enable_twitter_cards'] ?? $settings['twitter_enabled'] ?? false);

        // The Content Type Matrix: the site-wide switches above are what an
        // Inherit cell resolves to, and an explicit On or Off for the content
        // type of this request wins over them. SEO_Manager used to resolve
        // the matrix against a hard-coded true and then let these switches
        // decide, so On behaved exactly like Inherit and never turned Open
        // Graph or Twitter cards on for one type of a site that has them off
        // (#1335). The cell comes from the object this call names, so the
        // REST route, which runs outside that object's front-end query, agrees
        // with the page itself. A context that names no single object (the
        // homepage as `site`, archives) maps through the main query, and a
        // request that maps to nothing keeps the site-wide value.
        if (class_exists(Content_Type_Settings::class)) {
            $entity_key      = Content_Type_Settings::entity_key_for_context($context_type, $context_id);
            $og_enabled      = Content_Type_Settings::is_enabled(Content_Type_Settings::FEATURE_OPEN_GRAPH, $entity_key, $og_enabled);
            $twitter_enabled = Content_Type_Settings::is_enabled(Content_Type_Settings::FEATURE_TWITTER, $entity_key, $twitter_enabled);
        }

        $output['og_enabled'] = $og_enabled;
        $output['twitter_enabled'] = $twitter_enabled;

        if (!$og_enabled && !$twitter_enabled) {
            $this->output_data_cache[$cache_key] = $output;
            return $output;
        }

        $output['enabled'] = true;

        // Extract content data
        $content_data = $this->extract_social_content_data($context_type, $context_id, $settings, $fallback_title, $fallback_description);

        // Generate Open Graph tags if enabled
        if ($og_enabled) {
            $output['og_tags'] = $this->generate_og_tags($content_data, $context_type);

            // Add custom OG tags
            if (!empty($settings['custom_og_tags'])) {
                $output['og_tags'] = array_merge($output['og_tags'], $settings['custom_og_tags']);
            }

            // Alternatives to offer after the primary image. Collected from the
            // resolved primary rather than re-deriving it, so the two can never
            // disagree about which image is the main one.
            if (!empty($settings['og_multiple_images'])) {
                $output['og_extra_images'] = Social_Images::additional(
                    (int) $context_id,
                    (string) ($output['og_tags']['og:image'] ?? '')
                );
            }
        }

        // Generate Twitter Card tags if enabled
        if ($twitter_enabled) {
            $output['twitter_tags'] = $this->generate_twitter_tags($content_data, $context_type);
        }

        // Generate platform-specific meta tags
        $output['platform_tags'] = $this->generate_platform_meta_tags($settings);

        // Convert to meta tag format for HTML output
        $output['meta_tags'] = $this->convert_to_meta_tags($output['og_tags'], $output['twitter_tags'], $output['platform_tags']);

        $this->output_data_cache[$cache_key] = $output;
        return $output;
    }

    /**
     * Request-scoped memoization of get_output_data() keyed by context + title/desc.
     *
     * @var array<string, array>
     */
    private array $output_data_cache = [];

    /**
     * Site-wide default image keys inherited by every other context.
     *
     * @since 1.24.1
     * @var string[]
     */
    private const INHERITED_SITE_KEYS = [
        'default_og_image',
        'default_twitter_image',
        'default_image',
    ];

    /**
     * Site-wide switches with no per-context equivalent.
     *
     * Unlike INHERITED_SITE_KEYS above, these must inherit their site value
     * even when it is FALSE. The empty()-guarded loop used for images can only
     * ever propagate "on", which is right for an image URL (empty means "not
     * configured") and wrong for a boolean, where false is a deliberate choice.
     *
     * Without this the master Open Graph / Twitter Cards switches were honoured
     * on the homepage (mapped to the `site` context) and ignored on every post
     * and page, which read as though the toggle had worked (#557).
     *
     * @since 2.2.0
     * @var string[]
     */
    private const SITE_ONLY_KEYS = [
        'enable_open_graph',
        'enable_twitter_cards',
        // Same shape as the two above and the same trap: a site-wide switch
        // with no per-context equivalent. Left out, it read as on while the
        // homepage rendered and as off on every post and page — which is where
        // the alternatives it controls actually come from (#636).
        'og_multiple_images',
    ];

    /**
     * Site-wide choices a post, page or term may override with its own value.
     *
     * The Social settings screen saves these on the `site` row only. A post or
     * term with no row of its own read them from the context defaults instead,
     * so they took effect on the homepage and nowhere else: choosing the
     * "Summary" card still published summary_large_image on every page with
     * an image, and a custom OG Site Name was replaced by the blog name on
     * every post (#1056). Unlike SITE_ONLY_KEYS, a value stored on the context
     * itself still wins, so a per-post or imported per-post choice is kept.
     *
     * @since 2.17.1
     * @var string[]
     */
    private const SITE_DEFAULT_KEYS = [
        'twitter_card_type',
        'og_site_name',
    ];

    /**
     * Get settings for a context, inheriting the site-wide default images
     *
     * Two corrections over the generic lookup:
     *
     * 1. Site-wide settings are always stored with context_id 0, but the
     *    frontend maps a homepage request to the `site` context while still
     *    passing the queried object ID (non-zero on a static front page). That
     *    looked up `site`/<page ID>, matched no row and silently fell back to
     *    the schema defaults, so a configured default OG image never rendered
     *    on a static front page. Normalize the ID away for `site`.
     * 2. `default_og_image` / `default_twitter_image` only exist in the site
     *    context, so post/page and archive contexts had nothing to fall back to
     *    when a post had no featured image — og:image dropped to the site logo
     *    or vanished entirely. Inherit those keys when the context has no value
     *    of its own.
     *
     * @since 1.24.1
     *
     * @param string   $context_type The context type
     * @param int|null $context_id   Optional. Context ID
     * @return array Settings with site-wide image defaults applied
     */
    public function get_settings(string $context_type, ?int $context_id = null): array {
        if ($context_type === 'site') {
            $context_id = null;
        }

        $settings = parent::get_settings($context_type, $context_id);

        if ($context_type === 'site') {
            return $settings;
        }

        $site_settings = parent::get_settings('site', null);

        // Site-wide switches: the site value is authoritative, false included.
        // array_key_exists, not empty() — '' is how a disabled toggle is stored.
        foreach (self::SITE_ONLY_KEYS as $key) {
            if (array_key_exists($key, $site_settings)) {
                $settings[$key] = $site_settings[$key];
            }
        }

        // Site-wide choices: the site value stands in for the shipped default,
        // but only where this context stored nothing of its own. Checked
        // against the stored row because the merged one always carries the
        // default and so cannot tell "never set" from "set" (#1056). A blank
        // site value is a cleared field, not a choice: inheriting it removed
        // og:site_name from every post, so the context keeps its default.
        $own_settings = $this->get_stored_settings($context_type, $context_id);
        foreach (self::SITE_DEFAULT_KEYS as $key) {
            if (
                !array_key_exists($key, $own_settings)
                && isset($site_settings[$key])
                && '' !== trim((string) $site_settings[$key])
            ) {
                $settings[$key] = $site_settings[$key];
            }
        }

        // Default images: inherit only when this context has none of its own.
        foreach (self::INHERITED_SITE_KEYS as $key) {
            if (empty($settings[$key]) && !empty($site_settings[$key])) {
                $settings[$key] = $site_settings[$key];
            }
        }

        return $settings;
    }

    /**
     * Get default settings for a context type (implements interface)
     *
     * @since 1.0.0
     *
     * @param string $context_type The context type to get defaults for
     * @return array Default settings array
     */
    public function get_default_settings(string $context_type): array {
        // Get WordPress site defaults
        $site_name = get_bloginfo('name');
        $site_description = get_bloginfo('description');

        $defaults = [
            // Open Graph settings
            'enable_open_graph' => true,
            'og_site_name' => $site_name,
            // Template og:title and twitter:title use where a post or term has
            // no social title of its own, in place of the SEO title (#1807).
            // Empty by default, so a site that never sets it shares exactly
            // what it shared before.
            'og_title_template' => '',
            'og_description' => $site_description,
            'og_type' => 'website',
            // Empty by design: og:locale is resolved from the site locale via
            // get_og_locale(), which is where the thinkrank_og_locale filter (and
            // therefore the WPML/Polylang/TranslatePress integration) applies. A
            // hardcoded default was merged into every settings read, so the
            // resolver was unreachable and every install advertised en_US.
            'og_locale' => '',
            'default_og_image' => '',
            // Last image fallback for og:image and twitter:image, after the
            // network-specific defaults. The image resolvers and the MCP
            // ability always used it, but without a default here
            // sanitize_settings() dropped it on every save (#1342).
            'default_image' => '',
            'og_image_width' => 1200,
            'og_image_height' => 630,
            // Offer alternative og:image tags after the primary one (#636).
            // Off by default: a page that shares with one image today must
            // keep sharing with that image after an update.
            'og_multiple_images' => false,

            // Twitter Cards settings
            'enable_twitter_cards' => true,
            'twitter_username' => '',
            'twitter_creator' => '',
            'twitter_card_type' => 'summary_large_image',
            'default_twitter_image' => '',

            // Facebook settings
            'facebook_app_id' => '',
            'facebook_admins' => '',

            // LinkedIn settings
            'enable_linkedin' => false,

            // Search-engine site verification (#631). No enable switch beside
            // them, unlike the social platforms: a verification tag is either
            // configured or it is not, and a second switch would only let a
            // site set a code and still fail verification.
            'google_site_verification' => '',
            'bing_site_verification' => '',
            'yandex_site_verification' => '',
            'baidu_site_verification' => '',

            // Pinterest settings
            'enable_pinterest' => false,
            'pinterest_site_verification' => '',

            // Instagram settings
            'enable_instagram' => false,
            'instagram_verification' => '',

            // TikTok settings
            'enable_tiktok' => false,
            'tiktok_verification' => '',

            // YouTube settings
            'enable_youtube' => false,
            'youtube_channel_id' => '',

            // WhatsApp Business settings
            'enable_whatsapp' => false,
            'whatsapp_business_id' => '',

            // Advanced settings
            'auto_generate_descriptions' => true,
            'fallback_to_excerpt' => true,
            'strip_html_tags' => true,
            'max_description_length' => 160,

            // oEmbed card (#637). All three default off: this rewrites what
            // other people's sites display, so an upgrade must not silently
            // change a card an existing embed has been showing for months.
            'oembed_use_seo_title' => false,
            'oembed_use_social_image' => false,
            'oembed_remove_author' => false,

            // Legacy format for backward compatibility (only when needed)
            'custom_og_tags' => [],
            'image_optimization' => true,
            'auto_generate' => true
        ];

        // Context-specific defaults
        switch ($context_type) {
            case 'site':
                $defaults['og_type'] = 'website';
                break;
            case 'post':
                $defaults['og_type'] = 'article';
                break;
            case 'page':
                $defaults['og_type'] = 'website';
                break;
            case 'product':
                $defaults['og_type'] = 'product';
                break;
        }

        return $defaults;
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
            'enable_open_graph' => [
                'type' => 'boolean',
                'title' => 'Enable Open Graph',
                'description' => 'Generate Open Graph meta tags for social media sharing',
                'default' => true
            ],
            'og_site_name' => [
                'type' => 'string',
                'title' => 'Site Name',
                'description' => 'The name of your website for Open Graph',
                'maxLength' => 60,
                'default' => get_bloginfo('name')
            ],
            'og_title_template' => [
                'type' => 'string',
                'title' => 'Social Title Template',
                'description' => 'Template for og:title and twitter:title when a post or term has no social title of its own. Empty uses the SEO title.',
                'default' => ''
            ],
            'og_description' => [
                'type' => 'string',
                'title' => 'Site Description',
                'description' => 'Default description for Open Graph tags',
                'maxLength' => 160,
                'default' => get_bloginfo('description')
            ],
            'og_locale' => [
                'type' => 'string',
                'title' => 'Locale',
                'description' => 'Optional override for og:locale. Leave empty to follow the site language.',
                'default' => ''
            ],
            'default_og_image' => [
                'type' => 'string',
                'title' => 'Default Open Graph Image',
                'description' => 'Default image URL for Open Graph tags',
                'format' => 'uri',
                'default' => ''
            ],
            'og_image_width' => [
                'type' => 'integer',
                'title' => 'Image Width',
                'description' => 'Default width for Open Graph images',
                'minimum' => 200,
                'default' => 1200
            ],
            'og_image_height' => [
                'type' => 'integer',
                'title' => 'Image Height',
                'description' => 'Default height for Open Graph images',
                'minimum' => 200,
                'default' => 630
            ],
            'enable_twitter_cards' => [
                'type' => 'boolean',
                'title' => 'Enable Twitter Cards',
                'description' => 'Generate Twitter Card meta tags for Twitter sharing',
                'default' => true
            ],
            'twitter_username' => [
                'type' => 'string',
                'title' => 'Twitter Username',
                'description' => 'Twitter username for the site (without @, e.g., username)',
                'pattern' => '^[a-zA-Z0-9_]{1,15}$',
                'default' => ''
            ],
            'twitter_creator' => [
                'type' => 'string',
                'title' => 'Twitter Creator',
                'description' => 'Content creator Twitter username (without @, e.g., creator_username)',
                'pattern' => '^[a-zA-Z0-9_]{1,15}$',
                'default' => ''
            ],
            'twitter_card_type' => [
                'type' => 'string',
                'title' => 'Twitter Card Type',
                'description' => 'The type of Twitter Card to generate',
                'enum' => $this->supported_platforms['twitter']['card_types'],
                'default' => 'summary_large_image'
            ],
            'og_type' => [
                'type' => 'string',
                'title' => 'Open Graph Type',
                'description' => 'The Open Graph type for this content',
                'enum' => self::OG_TYPES,
                'default' => $this->get_default_settings($context_type)['og_type']
            ],
            'default_image' => [
                'type' => 'string',
                'title' => 'Default Social Image',
                'description' => 'Default image URL for social media sharing',
                'format' => 'uri',
                'default' => ''
            ],
            'twitter_site' => [
                'type' => 'string',
                'title' => 'Twitter Site Handle',
                'description' => 'Twitter handle for the site (e.g., @username)',
                'pattern' => '^@[a-zA-Z0-9_]{1,15}$',
                'default' => ''
            ],
            'default_twitter_image' => [
                'type' => 'string',
                'title' => 'Default Twitter Image',
                'description' => 'Default image URL for Twitter Cards',
                'format' => 'uri',
                'default' => ''
            ],
            'facebook_app_id' => [
                'type' => 'string',
                'title' => 'Facebook App ID',
                'description' => 'Facebook App ID for analytics and insights',
                'pattern' => '^[0-9]+$',
                'default' => ''
            ],
            'facebook_admins' => [
                'type' => 'string',
                'title' => 'Facebook Admins',
                'description' => 'Comma-separated list of Facebook admin user IDs',
                'default' => ''
            ],
            'enable_linkedin' => [
                'type' => 'boolean',
                'title' => 'Enable LinkedIn',
                'description' => 'Enable LinkedIn-specific optimizations',
                'default' => false
            ],
            'google_site_verification' => [
                'type' => 'string',
                'title' => 'Google Search Console verification',
                'description' => 'The content value from the google-site-verification meta tag. Pasting the whole tag works too.',
                'default' => ''
            ],
            'bing_site_verification' => [
                'type' => 'string',
                'title' => 'Bing Webmaster Tools verification',
                'description' => 'The content value from the msvalidate.01 meta tag. Pasting the whole tag works too.',
                'default' => ''
            ],
            'yandex_site_verification' => [
                'type' => 'string',
                'title' => 'Yandex Webmaster verification',
                'description' => 'The content value from the yandex-verification meta tag. Pasting the whole tag works too.',
                'default' => ''
            ],
            'baidu_site_verification' => [
                'type' => 'string',
                'title' => 'Baidu Webmaster verification',
                'description' => 'The content value from the baidu-site-verification meta tag. Pasting the whole tag works too.',
                'default' => ''
            ],
            'enable_pinterest' => [
                'type' => 'boolean',
                'title' => 'Enable Pinterest',
                'description' => 'Enable Pinterest-specific optimizations',
                'default' => false
            ],
            'pinterest_site_verification' => [
                'type' => 'string',
                'title' => 'Pinterest Site Verification',
                'description' => 'Pinterest site verification meta tag content',
                'pattern' => '^[a-f0-9]{32}$',
                'default' => ''
            ],
            'enable_instagram' => [
                'type' => 'boolean',
                'title' => 'Enable Instagram',
                'description' => 'Enable Instagram-specific optimizations',
                'default' => false
            ],
            'instagram_verification' => [
                'type' => 'string',
                'title' => 'Instagram Site Verification',
                'description' => 'Instagram Business account verification code',
                'pattern' => '^[a-zA-Z0-9_-]{20,}$',
                'default' => ''
            ],
            'enable_tiktok' => [
                'type' => 'boolean',
                'title' => 'Enable TikTok',
                'description' => 'Enable TikTok-specific optimizations',
                'default' => false
            ],
            'tiktok_verification' => [
                'type' => 'string',
                'title' => 'TikTok Site Verification',
                'description' => 'TikTok for Business verification code',
                'pattern' => '^[a-zA-Z0-9_-]{20,}$',
                'default' => ''
            ],
            'enable_youtube' => [
                'type' => 'boolean',
                'title' => 'Enable YouTube',
                'description' => 'Enable YouTube-specific optimizations',
                'default' => false
            ],
            'youtube_channel_id' => [
                'type' => 'string',
                'title' => 'YouTube Channel ID',
                'description' => 'YouTube channel ID for content attribution',
                'pattern' => '^UC[a-zA-Z0-9_-]{22}$',
                'default' => ''
            ],
            'enable_whatsapp' => [
                'type' => 'boolean',
                'title' => 'Enable WhatsApp Business',
                'description' => 'Enable WhatsApp Business optimizations',
                'default' => false
            ],
            'whatsapp_business_id' => [
                'type' => 'string',
                'title' => 'WhatsApp Business ID',
                'description' => 'WhatsApp Business account ID',
                'pattern' => '^[0-9]{10,15}$',
                'default' => ''
            ],
            'auto_generate_descriptions' => [
                'type' => 'boolean',
                'title' => 'Auto-generate Descriptions',
                'description' => 'Automatically generate descriptions from content',
                'default' => true
            ],
            'fallback_to_excerpt' => [
                'type' => 'boolean',
                'title' => 'Fallback to Excerpt',
                'description' => 'Use post excerpt as fallback for descriptions',
                'default' => true
            ],
            'strip_html_tags' => [
                'type' => 'boolean',
                'title' => 'Strip HTML Tags',
                'description' => 'Remove HTML tags from generated descriptions',
                'default' => true
            ],
            'max_description_length' => [
                'type' => 'integer',
                'title' => 'Max Description Length',
                'description' => 'Maximum length for generated descriptions',
                'minimum' => 50,
                'maximum' => 300,
                'default' => 160
            ],
            'custom_og_tags' => [
                'type' => 'object',
                'title' => 'Custom Open Graph Tags',
                'description' => 'Additional custom Open Graph meta tags',
                'default' => []
            ],
            'image_optimization' => [
                'type' => 'boolean',
                'title' => 'Enable Image Optimization',
                'description' => 'Optimize images for social media platforms',
                'default' => true
            ],
            'auto_generate' => [
                'type' => 'boolean',
                'title' => 'Auto-generate Tags',
                'description' => 'Automatically generate social meta tags from content',
                'default' => true
            ]
        ];
    }

    /**
     * Extract content data for social meta generation
     *
     * @since 1.0.0
     *
     * @param string   $context_type The context type
     * @param int|null $context_id   Optional. Context ID
     * @param array    $settings     Social meta settings
     * @return array Extracted content data
     */
    private function extract_social_content_data(string $context_type, ?int $context_id, array $settings, ?string $fallback_title = null, ?string $fallback_description = null): array {
        $data = [
            'title' => '',
            'description' => '',
            'url' => '',
            'image' => '',
            'twitter_title' => '', // Separate field for a Twitter-specific title
            'twitter_description' => '', // Separate field for a Twitter-specific description
            'twitter_image' => '', // Separate field for Twitter-specific images
            // '' rather than 'website' means "derive it from the context".
            // Seeding a concrete type here made an explicit choice
            // indistinguishable from the shipped default (#398).
            'type' => '',
            'twitter_card_type' => '',
            'author' => [],
            'published_time' => '',
            'modified_time' => '',
            'site_name' => self::default_og_site_name((string) ($settings['og_site_name'] ?? ''))
        ];

        // Explicit type choices, resolved once for whichever context this is.
        $data['type']              = $this->configured_og_type($settings);
        $data['twitter_card_type'] = $this->configured_twitter_card_type($settings);
        $data['post_id']           = (int) $context_id;

        // A product page is not an article. get_default_settings() keys off the
        // context, which SEO_Manager reports as 'post' for anything is_single(),
        // so every WooCommerce and SureCart product inherited og_type=article —
        // and because 'article' is a legitimate choice elsewhere,
        // configured_og_type() could not tell the inherited value from a real
        // one and determine_og_type() never ran (#256).
        //
        // Distinguished by asking what is actually STORED: an inherited value
        // is not in the row, so it is safe to replace, and a type the user
        // chose on this very post is left exactly as they set it.
        if ('article' === $data['type'] && $this->post_is_a_product((int) $context_id)) {
            $stored = $this->get_stored_settings($context_type, $context_id ? (int) $context_id : null);

            if ('' === trim((string) ($stored['og_type'] ?? ''))) {
                $data['type'] = 'product';
            }
        }

        if ($context_type === 'site') {
            // Site-wide data with Social Media tab settings priority.
            //
            // og:title priority: an explicitly-configured OG Site Name wins;
            // otherwise mirror the effective SEO <title> (what search shows),
            // then the blogname. og_site_name is always present because it is
            // merged from a default equal to the blogname, so a value matching
            // the blogname is treated as "not explicitly overridden" and we fall
            // through to the passed effective SEO title. (og:site_name itself is
            // set separately from og_site_name and is unaffected.)
            //
            // The homepage overrides belong to the front page only. A static
            // posts page reaches this branch too (detect_current_context()
            // calls it 'homepage'), but it is a page with its own title and
            // Social tab, so it takes the page's values instead (#1333).
            $blogname     = get_bloginfo('name');
            $og_site_name = $settings['og_site_name'] ?? '';
            $posts_page   = self::static_posts_page();
            if ($posts_page) {
                $data['title'] = self::first_filled(
                    Pattern_Resolver::resolve_value((string) get_post_meta($posts_page->ID, '_thinkrank_og_title', true), $posts_page->ID),
                    (string) $fallback_title,
                    (string) get_the_title($posts_page)
                );
            } elseif ($og_site_name !== '' && $og_site_name !== $blogname) {
                $data['title'] = $og_site_name;
            } elseif ($fallback_title !== null && $fallback_title !== '') {
                $data['title'] = $fallback_title;
            } else {
                $data['title'] = $blogname;
            }
            // Same rule as the title above: the shipped default (the tagline)
            // is not a choice, so the homepage's meta description wins over
            // it. Without this an imported or hand-set homepage description
            // printed as the meta description while og:/twitter:description
            // kept the tagline (#897).
            $og_description = (string) ($settings['og_description'] ?? '');
            if ($posts_page) {
                $data['description'] = self::first_filled(
                    Pattern_Resolver::resolve_value((string) get_post_meta($posts_page->ID, '_thinkrank_og_description', true), $posts_page->ID),
                    (string) $fallback_description,
                    (string) get_bloginfo('description')
                );

                // The page's Twitter-specific fields, which
                // generate_twitter_tags() prefers when set.
                $data['twitter_title'] = Pattern_Resolver::resolve_value(
                    (string) get_post_meta($posts_page->ID, '_thinkrank_twitter_title', true),
                    $posts_page->ID
                );
                $data['twitter_description'] = Pattern_Resolver::resolve_value(
                    (string) get_post_meta($posts_page->ID, '_thinkrank_twitter_description', true),
                    $posts_page->ID
                );
            } elseif ($og_description !== '' && $og_description !== get_bloginfo('description')) {
                $data['description'] = $og_description;
            } elseif ($fallback_description !== null && $fallback_description !== '') {
                $data['description'] = $fallback_description;
            } else {
                $data['description'] = get_bloginfo('description');
            }
            // Use home_url('/') so og:url matches the homepage canonical
            // (class-seo-manager.php) and the WebSite schema, which both include
            // the trailing slash. A bare home_url() would key a different URL in
            // social caches than the canonical.
            //
            // Except when this is not the site home. detect_current_context()
            // collapses is_home() && !is_front_page() into 'homepage', so a
            // static posts page — and page 2 of any blog listing — advertised
            // the site home as its og:url while its own canonical said
            // otherwise (#397).
            $data['url'] = self::current_home_url();

            // Leaving this null lets generate_og_tags() fall through to
            // get_og_locale(), which is what every other context already does.
            //
            // A stored 'en_US' is deliberately treated as "not set". It was the
            // hardcoded default on every install and there has never been a UI
            // control for this field, so it cannot represent a deliberate choice
            // — it is the old default persisted by an unrelated save of the
            // Social Media tab. Honouring it would leave every already-saved
            // site broken after this fix. Any other stored value is a genuine
            // override and still wins; a site that really wants to force en_US
            // can do so through the thinkrank_og_locale filter.
            $stored_locale = trim((string) ($settings['og_locale'] ?? ''));
            $data['locale'] = ('' !== $stored_locale && 'en_US' !== $stored_locale)
                ? $stored_locale
                : null;

            // A static front page is a page with its own social image and
            // featured image. Passing no post skipped both, so the site default
            // or the logo was published in their place (#1273). The order is
            // the post/page branch's: per-page override, featured image, then
            // the site-wide defaults.
            //
            // The static posts page is a page in the same way (#1333).
            $front_page        = self::static_front_page() ?? $posts_page;
            $og_image_override = $front_page
                ? Absolute_Url::from((string) get_post_meta($front_page->ID, '_thinkrank_og_image', true))
                : '';

            // Set Open Graph image with proper fallback
            $data['image'] = $og_image_override !== ''
                ? $og_image_override
                : $this->get_og_image_for_context($settings, $front_page);

            // Set Twitter image with proper fallback
            $data['twitter_image'] = $this->get_twitter_image_for_context($settings, $front_page);
        } elseif ($context_id && in_array($context_type, ['post', 'page', 'product'], true)) {
            // Post-specific data
            $post = get_post($context_id);
            if ($post) {
                // Per-post Open Graph overrides from the metabox Social tab take
                // precedence over the derived title/description/image. These read
                // the same meta keys the metabox save handler and the import
                // migrator write to, so manual edits and migrated data flow
                // through one path. Title/description may hold variable tags
                // (e.g. %title%), resolved here to match output_basic_og_tags().
                $og_title_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value(
                    (string) get_post_meta($post->ID, '_thinkrank_og_title', true),
                    $post->ID
                );
                $og_description_override = \ThinkRank\SEO\Pattern_Resolver::resolve_value(
                    (string) get_post_meta($post->ID, '_thinkrank_og_description', true),
                    $post->ID
                );
                // Absolute at output too: a value stored before #1220, or written
                // straight to post meta, can still be root-relative, and
                // crawlers ignore a relative og:image (#1253).
                $og_image_override = Absolute_Url::from((string) get_post_meta($post->ID, '_thinkrank_og_image', true));

                // Per-post Twitter-specific title override (metabox Social tab).
                // Twitter Cards fall back to the og:title when this is empty, so
                // only capture it here; the fallback is applied in
                // generate_twitter_tags().
                $data['twitter_title'] = \ThinkRank\SEO\Pattern_Resolver::resolve_value(
                    (string) get_post_meta($post->ID, '_thinkrank_twitter_title', true),
                    $post->ID
                );

                // Per-post Twitter-specific description. twitter:description
                // falls back to the OG/meta description when this is empty, so
                // only capture it here; generate_twitter_tags() applies the
                // fallback. There was no counterpart to the title lookup above,
                // so the stored value never entered $data at all (#406).
                $data['twitter_description'] = \ThinkRank\SEO\Pattern_Resolver::resolve_value(
                    (string) get_post_meta($post->ID, '_thinkrank_twitter_description', true),
                    $post->ID
                );

                // Title priority: per-post OG override > effective SEO title
                // (document <title> / metabox preview) > post title.
                if ($og_title_override !== '') {
                    $data['title'] = $og_title_override;
                } elseif ($fallback_title !== null && $fallback_title !== '') {
                    $data['title'] = $fallback_title;
                } else {
                    $data['title'] = get_the_title($post);
                }
                // Description priority: per-post OG override > effective meta
                // description (meta tag / metabox preview) > derived excerpt.
                if ($og_description_override !== '') {
                    $data['description'] = $og_description_override;
                } elseif ($fallback_description !== null && $fallback_description !== '') {
                    $data['description'] = $fallback_description;
                } else {
                    $data['description'] = $this->get_social_description($post);
                }
                // The canonical carries the <!--nextpage--> sub-page and the
                // comment page; og:url said page 1 regardless, which is the
                // same contradiction #397 fixed for the blog listing, one page
                // type over (#397 review).
                $data['url'] = self::with_singular_page((string) get_permalink($post));

                $data['published_time'] = get_the_date('c', $post);
                $data['modified_time'] = get_the_modified_date('c', $post);
                $data['post_id'] = $post->ID;

                // Author data
                $author_id = $post->post_author;
                $data['author'] = [
                    'name' => get_the_author_meta('display_name', $author_id),
                    'url' => Author_Archives_Manager::author_url((int) $author_id),
                    'twitter' => get_the_author_meta('twitter', $author_id)
                ];

                // Set Open Graph image: per-post override first, then the
                // featured-image/default fallback chain.
                $data['image'] = $og_image_override !== ''
                    ? $og_image_override
                    : $this->get_og_image_for_context($settings, $post);

                // Set Twitter image with proper fallback
                $data['twitter_image'] = $this->get_twitter_image_for_context($settings, $post);
            }
        } else {
            // Archive-style contexts (category, tag, author, search, date).
            // They carry no object of their own, but the site-wide default
            // image still applies — without this they fell through to the raw
            // logo/site-icon fallback in generate_og_tags() and ignored a
            // configured default OG image.
            $data['image'] = $this->get_og_image_for_context($settings, null);
            $data['twitter_image'] = $this->get_twitter_image_for_context($settings, null);

            // A term archive owns SEO values of its own, and the caller has
            // already resolved them into the fallbacks — the same strings
            // rendered as the document <title> and the description tag. Leaving
            // title and description empty here published the bare site name as
            // og:title on every archive and no og:description at all, so a term
            // SEO title never reached a social surface (#386).
            // Archives have a URL of their own. The seed leaves it '', and the
            // og:url emitter could not fall through to get_current_url() while
            // the key existed, so no archive carried an og:url at all (#388).
            // A search archive's URL is the search link, not the bare request
            // path — get_current_url() reads $wp->request, which is empty for a
            // search served from the front page, so og:url pointed at the site
            // home while the page was a search result.
            // The non-search archive URL is the page's own canonical, so og:url
            // and <link rel="canonical"> agree on the paginated page rather than
            // both claiming page 1 (#397).
            // `?:` keeps the #388 guarantee that an archive always carries an
            // og:url: get_non_singular_canonical_url() returns '' for a view it
            // has no canonical rule for, and the request URL is still better
            // than no tag at all.
            $data['url'] = is_search()
                ? get_search_link()
                : (self::current_archive_url() ?: $this->get_current_url());

            // A search filtered to a term still has the term as its queried
            // object, and is not that term's page (#1509).
            $term    = get_queried_object();
            $term_id = ($term instanceof \WP_Term && !is_search()) ? (int) $term->term_id : 0;

            $og_title_override       = '';
            $og_description_override = '';

            if ($term_id > 0) {
                // Terms carry the same social override keys as posts — the
                // abilities API and the metabox both write them.
                $og_title_override = Pattern_Resolver::resolve_term_value(
                    (string) get_term_meta($term_id, '_thinkrank_og_title', true),
                    $term_id
                );
                $og_description_override = Pattern_Resolver::resolve_term_value(
                    (string) get_term_meta($term_id, '_thinkrank_og_description', true),
                    $term_id
                );

                // Twitter Cards fall back to og:title when this is empty, so
                // only capture it; generate_twitter_tags() applies the fallback.
                $data['twitter_title'] = Pattern_Resolver::resolve_term_value(
                    (string) get_term_meta($term_id, '_thinkrank_twitter_title', true),
                    $term_id
                );
                $data['twitter_description'] = Pattern_Resolver::resolve_term_value(
                    (string) get_term_meta($term_id, '_thinkrank_twitter_description', true),
                    $term_id
                );

                $term_og_image = Absolute_Url::from((string) get_term_meta($term_id, '_thinkrank_og_image', true));
                if ('' !== $term_og_image) {
                    $data['image'] = $term_og_image;
                }

                $term_twitter_image = Absolute_Url::from((string) get_term_meta($term_id, '_thinkrank_twitter_image', true));
                if ('' !== $term_twitter_image) {
                    $data['twitter_image'] = $term_twitter_image;
                }
            }

            // The shop page has its own Social tab, like the static posts page,
            // but WooCommerce answers it as the product archive (#1501).
            $shop_page_id = class_exists('\ThinkRank\Frontend\SEO_Manager')
                ? \ThinkRank\Frontend\SEO_Manager::shop_page_id()
                : 0;
            $shop_page    = $shop_page_id > 0 ? get_post($shop_page_id) : null;
            if ($shop_page instanceof \WP_Post) {
                $og_title_override = Pattern_Resolver::resolve_value(
                    (string) get_post_meta($shop_page->ID, '_thinkrank_og_title', true),
                    $shop_page->ID
                );
                $og_description_override = Pattern_Resolver::resolve_value(
                    (string) get_post_meta($shop_page->ID, '_thinkrank_og_description', true),
                    $shop_page->ID
                );
                $data['twitter_title'] = Pattern_Resolver::resolve_value(
                    (string) get_post_meta($shop_page->ID, '_thinkrank_twitter_title', true),
                    $shop_page->ID
                );
                $data['twitter_description'] = Pattern_Resolver::resolve_value(
                    (string) get_post_meta($shop_page->ID, '_thinkrank_twitter_description', true),
                    $shop_page->ID
                );

                $og_image_override = Absolute_Url::from((string) get_post_meta($shop_page->ID, '_thinkrank_og_image', true));
                $data['image'] = '' !== $og_image_override
                    ? $og_image_override
                    : $this->get_og_image_for_context($settings, $shop_page);
                $data['twitter_image'] = $this->get_twitter_image_for_context($settings, $shop_page);
            }

            // Date and search archives can have no ThinkRank-managed title to
            // inherit, so the caller's fallback arrives empty and og:title used
            // to collapse to the bare site name. Fall through to what the page
            // itself is called (#388). An author archive's fallback is the
            // title and description Author_Archives_Manager renders (#977), so
            // it only lands here when the Author Archives templates are empty.
            if ($og_title_override !== '') {
                $data['title'] = $og_title_override;
            } elseif ($fallback_title !== null && $fallback_title !== '') {
                $data['title'] = $fallback_title;
            } else {
                $data['title'] = $this->archive_fallback_title();
            }

            if ($og_description_override !== '') {
                $data['description'] = $og_description_override;
            } elseif ($fallback_description !== null && $fallback_description !== '') {
                $data['description'] = $fallback_description;
            } else {
                $data['description'] = $this->archive_fallback_description($term_id);
            }
        }

        return $data;
    }

    /**
     * The canonical URL of the archive currently being rendered.
     *
     * Deliberately the same value class-seo-manager.php puts in
     * <link rel="canonical">: an og:url that disagrees with the canonical is
     * the bug this is fixing, so the two read from one source.
     *
     * @since 2.0.1
     *
     * @return string Archive URL, '' when there is none (search, 404).
     */
    private static function current_archive_url(): string {
        if (!class_exists('\ThinkRank\Frontend\SEO_Manager')) {
            return '';
        }

        return \ThinkRank\Frontend\SEO_Manager::get_non_singular_canonical_url();
    }

    /**
     * A permalink with the current sub-page or comment page appended.
     *
     * @since 2.0.1
     *
     * @param string $url Permalink.
     * @return string
     */
    private static function with_singular_page(string $url): string {
        if ('' === $url || !class_exists('\ThinkRank\Frontend\SEO_Manager')) {
            return $url;
        }

        return \ThinkRank\Frontend\SEO_Manager::with_singular_page($url);
    }

    /**
     * The URL of the page the 'site' context is actually being rendered for.
     *
     * home_url('/') for the front page, the posts page's own permalink when the
     * site uses a static front page, and the paginated variant on page 2+.
     *
     * @since 2.0.1
     *
     * @return string
     */
    private static function current_home_url(): string {
        $url = home_url('/');

        if (function_exists('is_home') && is_home() && !is_front_page()) {
            $posts_page = (int) get_option('page_for_posts');

            if ($posts_page > 0) {
                $permalink = get_permalink($posts_page);

                if (is_string($permalink) && '' !== $permalink) {
                    $url = $permalink;
                }
            }
        }

        if (!class_exists('\ThinkRank\Frontend\SEO_Manager')) {
            return $url;
        }

        // A static front page is a singular view, so its page number lives in
        // `page`, not `paged` — the canonical already reads it that way, and
        // og:url has to agree or the two describe different URLs.
        if (function_exists('is_singular') && is_singular()) {
            return \ThinkRank\Frontend\SEO_Manager::with_singular_page($url);
        }

        return \ThinkRank\Frontend\SEO_Manager::with_pagination(
            $url,
            \ThinkRank\Frontend\SEO_Manager::current_page_number()
        );
    }

    /**
     * The og:site_name a context publishes.
     *
     * An OG Site Name the site chose wins. A blank one, or one equal to the
     * WordPress title, is the shipped default (it is seeded from the title and
     * persisted by any save of the Social tab), the same rule the homepage
     * og:title applies to it, so it gives way to the Site Identity Site Name
     * instead of keeping the WordPress title once a brand name is set (#1331).
     *
     * @since 2.19.0
     *
     * @param string $og_site_name Stored OG Site Name.
     * @return string
     */
    private static function default_og_site_name(string $og_site_name): string {
        $og_site_name = trim($og_site_name);

        if ('' !== $og_site_name && $og_site_name !== (string) get_bloginfo('name')) {
            return $og_site_name;
        }

        return Site_Identity_Manager::site_name();
    }

    /**
     * The page a static front page is rendered from.
     *
     * Null on a latest-posts front page and on the posts page, which both
     * reach the 'site' context with no page of their own.
     *
     * @since 2.17.1
     *
     * @return \WP_Post|null
     */
    private static function static_front_page(): ?\WP_Post {
        if (!function_exists('is_front_page') || !is_front_page() || is_home()) {
            return null;
        }

        if ('page' !== get_option('show_on_front')) {
            return null;
        }

        $page_id = (int) get_option('page_on_front');
        $page    = $page_id > 0 ? get_post($page_id) : null;

        return $page instanceof \WP_Post ? $page : null;
    }

    /**
     * The page a static posts page is rendered from.
     *
     * Null everywhere except the posts page itself, page 2 and beyond
     * included. It is answered as the blog index rather than as a singular
     * page, so it reaches the 'site' context; this is what tells it apart
     * from the front page there (#1333).
     *
     * @since 2.18.1
     *
     * @return \WP_Post|null
     */
    private static function static_posts_page(): ?\WP_Post {
        if (!function_exists('is_home') || !is_home() || is_front_page()) {
            return null;
        }

        $page_id = (int) get_option('page_for_posts');
        $page    = $page_id > 0 ? get_post($page_id) : null;

        return $page instanceof \WP_Post ? $page : null;
    }

    /**
     * The first of the given values that is not blank.
     *
     * @since 2.18.1
     *
     * @param string ...$values Candidates, in priority order.
     * @return string The first non-blank value, or ''.
     */
    private static function first_filled(string ...$values): string {
        foreach ($values as $value) {
            if ('' !== trim($value)) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Get Open Graph image for context with proper fallback
     *
     * @since 1.0.0
     *
     * @param array         $settings Social meta settings
     * @param \WP_Post|null $post     Optional. Post object for post-specific images
     * @return string Image URL or empty string
     */
    private function get_og_image_for_context(array $settings, ?\WP_Post $post = null): string {
        // For posts, check featured image first
        if ($post) {
            $image_id = get_post_thumbnail_id($post);
            if ($image_id) {
                $image_data = wp_get_attachment_image_src($image_id, 'large');
                if (!empty($image_data[0])) {
                    // The ID is in hand here and gone once this returns a
                    // bare URL; say so rather than have the tag builders look
                    // it up again, twice, with a URL core cannot match (#847).
                    Attachment_Lookup::remember((string) $image_data[0], (int) $image_id);
                    return $image_data[0];
                }
            }
        }

        // Fallback to configured Open Graph image
        if (!empty($settings['default_og_image'])) {
            return $settings['default_og_image'];
        }

        // Final fallback to generic default image
        if (!empty($settings['default_image'])) {
            return $settings['default_image'];
        }

        // Last-resort fallback to the site logo / site icon. Resolving it here
        // (rather than late inside generate_og_tags()) writes it back to the
        // shared $data['image'], so generate_twitter_tags() and
        // determine_twitter_card_type() see the same image: twitter:image is
        // emitted and the card is promoted to summary_large_image, and the
        // image is routed through optimize_image_for_platform() so
        // og:image:width/height/type/alt companions are produced.
        return $this->get_default_social_image();
    }

    /**
     * Get Twitter image for context with proper fallback
     *
     * @since 1.0.0
     *
     * @param array         $settings Social meta settings
     * @param \WP_Post|null $post     Optional. Post object for post-specific images
     * @return string Image URL or empty string
     */
    private function get_twitter_image_for_context(array $settings, ?\WP_Post $post = null): string {
        // For posts, check for post-specific Twitter image meta first (if implemented)
        if ($post) {
            // Check for post-specific Twitter image meta (future enhancement)
            $post_twitter_image = Absolute_Url::from((string) get_post_meta($post->ID, '_thinkrank_twitter_image', true));
            if (!empty($post_twitter_image)) {
                return $post_twitter_image;
            }

            // Check featured image as fallback for posts
            $image_id = get_post_thumbnail_id($post);
            if ($image_id) {
                $image_data = wp_get_attachment_image_src($image_id, 'large');
                if (!empty($image_data[0])) {
                    // The ID is in hand here and gone once this returns a
                    // bare URL; say so rather than have the tag builders look
                    // it up again, twice, with a URL core cannot match (#847).
                    Attachment_Lookup::remember((string) $image_data[0], (int) $image_id);
                    return $image_data[0];
                }
            }
        }

        // Prioritize Twitter-specific default image
        if (!empty($settings['default_twitter_image'])) {
            return $settings['default_twitter_image'];
        }

        // Fallback to Open Graph default image
        if (!empty($settings['default_og_image'])) {
            return $settings['default_og_image'];
        }

        // Final fallback to generic default image
        if (!empty($settings['default_image'])) {
            return $settings['default_image'];
        }

        return '';
    }

    /**
     * Get social media description for post
     *
     * @since 1.0.0
     *
     * @param \WP_Post $post Post object
     * @return string Social media description
     */
    private function get_social_description(\WP_Post $post): string {
        // A password-gated body must never become a social description. Core
        // answers get_the_excerpt() with its "There is no excerpt because this
        // is a protected post." placeholder rather than the body, so today the
        // derive-from-content fallback below is unreachable here — but it is one
        // core change away from leaking, and that placeholder sentence is not a
        // description worth publishing to every crawler and unfurler either.
        // An authored post_excerpt is written for public consumption, so it
        // still stands (#363).
        if (function_exists('post_password_required') && post_password_required($post)) {
            return '' !== $post->post_excerpt ? $post->post_excerpt : get_bloginfo('description');
        }

        // Try excerpt first. On a Bricks page core would derive that excerpt
        // from the `post_content` Bricks throws away, so the visible body is
        // used instead — a hand-written excerpt still wins (#651).
        $superseding = Builder_Content::superseding_excerpt_source($post);
        $description = '' !== $superseding
            ? Pattern_Resolver::derive_excerpt($superseding, 30)
            : Content_Access::excerpt($post);

        // If no excerpt, generate from content. Shortcodes and block delimiters
        // are removed the way core's wp_trim_excerpt() does, so a shortcode-built
        // page does not publish its source as og:description (#387).
        if (empty($description)) {
            $description = Content_Access::derived_description($post, 30);
        }

        // If still empty, use site description
        if (empty($description)) {
            $description = get_bloginfo('description');
        }

        return $description;
    }

    /**
     * Determine Open Graph type based on context
     *
     * @since 1.0.0
     *
     * @param string $context Context type
     * @param array  $data    Content data
     * @return string OG type
     */
    private function determine_og_type(string $context, array $data): string {
        // The context is the kind of view, not the post type: SEO_Manager's
        // detect_current_context() answers 'post' for anything is_single(), so
        // the 'product' case below never fires on the front end and every
        // WooCommerce product page published og:type=article. Asking the post
        // what it is fixes that for WooCommerce and brings SureCart with it
        // (#256).
        $post_id = (int) ($data['post_id'] ?? 0);
        if ($post_id > 0
            && \ThinkRank\Integrations\Commerce::is_product_post_type((string) get_post_type($post_id))
        ) {
            return 'product';
        }

        switch ($context) {
            case 'post':
                return 'article';
            case 'product':
                return 'product';
            case 'page':
            case 'site':
            default:
                return 'website';
        }
    }

    /**
     * Determine Twitter Card type based on content
     *
     * @since 1.0.0
     *
     * @param array  $data    Content data
     * @param string $context Context type
     * @return string Twitter Card type
     */
    private function determine_twitter_card_type(array $data, string $context): string {
        // An explicitly chosen card type wins. Without this the setting was
        // inert and the `app` and `player` options in the UI could never be
        // emitted at all (#398).
        $chosen = (string) ($data['twitter_card_type'] ?? '');
        if ('' !== $chosen) {
            return $chosen;
        }

        // Use a large-image card when a Twitter image will actually be emitted.
        // twitter:image resolves to the twitter-specific image first, then the OG
        // image, so key the card type off the same precedence.
        $twitter_image = !empty($data['twitter_image']) ? $data['twitter_image'] : ($data['image'] ?? '');
        return !empty($twitter_image) ? 'summary_large_image' : 'summary';
    }

    /**
     * What an archive calls itself, for the og:title of last resort.
     *
     * Deliberately not wp_get_document_title(): that re-enters the
     * pre_get_document_title filter this plugin short-circuits, so it would
     * recurse. get_the_archive_title() wraps its subject in a <span>, hence the
     * strip.
     *
     * @since 2.0.1
     *
     * @return string Archive title, or '' when there is nothing sensible to say.
     */
    private function archive_fallback_title(): string {
        if (is_search()) {
            /* translators: %s: search query. */
            return trim(sprintf(__('Search Results for "%s"', 'thinkrank'), get_search_query()));
        }

        if (!function_exists('get_the_archive_title')) {
            return '';
        }

        return trim(wp_strip_all_tags((string) get_the_archive_title()));
    }

    /**
     * What an archive says about itself, for the og:description of last resort.
     *
     * @since 2.0.1
     *
     * @param int $term_id Queried term, or 0 when the archive is not a term.
     * @return string Archive description, or '' when there is none.
     */
    private function archive_fallback_description(int $term_id): string {
        if ($term_id > 0) {
            $description = \ThinkRank\Core\Seo_Text::plain_text((string) term_description($term_id));

            if ('' !== $description) {
                return $description;
            }
        }

        if (is_author()) {
            $bio = \ThinkRank\Core\Seo_Text::plain_text((string) get_the_author_meta('description', (int) get_query_var('author')));

            if ('' !== $bio) {
                return $bio;
            }
        }

        return '';
    }

    /**
     * The Open Graph type the user explicitly chose, or '' when they did not.
     *
     * `og_type` ships a default of 'website' that is merged into every settings
     * read, so a stored 'website' cannot be told apart from "never touched" —
     * the same trap the `og_locale` note above documents. Treating it as unset
     * keeps determine_og_type() reachable, so a post is still `article`, while
     * any other stored value is a genuine override and wins.
     *
     * @since 2.0.1
     *
     * @param array $settings Social meta settings.
     * @return string The chosen type, or '' for "derive it".
     */
    /**
     * Whether a post is a product in whichever shop the site runs.
     *
     * @since 2.19.0
     *
     * @param int $post_id Post id.
     * @return bool
     */
    private function post_is_a_product(int $post_id): bool {
        if ($post_id <= 0) {
            return false;
        }

        return \ThinkRank\Integrations\Commerce::is_product_post_type((string) get_post_type($post_id));
    }

    private function configured_og_type(array $settings): string {
        $type = trim((string) ($settings['og_type'] ?? ''));

        return ('' === $type || 'website' === $type) ? '' : $type;
    }

    /**
     * The Twitter card type the user explicitly chose, or '' when they did not.
     *
     * Same reasoning as configured_og_type(): the shipped default is
     * 'summary_large_image', which is also what the automatic rule produces
     * whenever an image is available, so it is treated as "not chosen" and the
     * automatic rule stays in charge. `summary`, `app` and `player` are real
     * choices and are honoured.
     *
     * @since 2.0.1
     *
     * @param array $settings Social meta settings.
     * @return string The chosen card type, or '' for "derive it".
     */
    private function configured_twitter_card_type(array $settings): string {
        $type = trim((string) ($settings['twitter_card_type'] ?? ''));

        if (!in_array($type, ['summary', 'app', 'player'], true)) {
            return '';
        }

        return $type;
    }

    /**
     * Optimize title for platform requirements
     *
     * @since 1.0.0
     *
     * @param string $title    Original title
     * @param string $platform Target platform
     * @return string Optimized title
     */
    private function optimize_title_for_platform(string $title, string $platform): string {
        if (empty($title)) {
            return get_bloginfo('name');
        }

        $max_length = $this->supported_platforms[$platform]['title_max_length'] ?? 60;

        // Multibyte-safe: byte-based substr() would split characters in
        // CJK/Bengali/accented titles (WP ships an mbstring fallback).
        if (mb_strlen($title) <= $max_length) {
            return $title;
        }

        // Truncate at a word boundary where there is one, and hard-cut where
        // there is not. This used to try wp_trim_words() first, which counts
        // CHARACTERS on th/ja/zh_* — so it returned ~10 characters, passed the
        // $max_length check below, and that was accepted as the title (#687).
        return \ThinkRank\Core\Seo_Text::trim_to_length($title, $max_length);
    }

    /**
     * Optimize description for platform requirements
     *
     * @since 1.0.0
     *
     * @param string $description Original description
     * @param string $platform    Target platform
     * @return string Optimized description
     */
    private function optimize_description_for_platform(string $description, string $platform): string {
        if (empty($description)) {
            return get_bloginfo('description');
        }

        $max_length = $this->supported_platforms[$platform]['description_max_length'] ?? 160;

        // Multibyte-safe: byte-based substr() would split characters in
        // CJK/Bengali/accented descriptions (WP ships an mbstring fallback).
        if (mb_strlen($description) <= $max_length) {
            return $description;
        }

        // Truncate at a word boundary where there is one, and hard-cut where
        // there is not. This used to try wp_trim_words() first, which counts
        // words in English but CHARACTERS in th/ja/zh_* — so on those locales
        // it returned ~25 characters, comfortably under $max_length, and that
        // was accepted as the answer (#687).
        return \ThinkRank\Core\Seo_Text::trim_to_length($description, $max_length);
    }

    /**
     * Optimize image for platform requirements
     *
     * @since 1.0.0
     *
     * @param string $image_url Image URL
     * @param string $platform  Target platform
     * @return array Optimized image data
     */
    private function optimize_image_for_platform(string $image_url, string $platform): array {
        $image_data = [
            'url' => $image_url,
            'width' => '',
            'height' => '',
            'alt' => '',
            'type' => '',
            'valid' => false,
            'warnings' => []
        ];

        if (empty($image_url)) {
            return $image_data;
        }

        // Get image metadata. The dimensions are those of the file this URL
        // names — usually a generated size — not of the original upload, so
        // the width and height published beside it describe the same image.
        $attachment_id = Attachment_Lookup::id_from_url($image_url);
        if ($attachment_id) {
            $image_meta = wp_get_attachment_metadata($attachment_id);
            $image_alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
            $image_file = Attachment_Lookup::describe($attachment_id, $image_url);

            if ($image_meta && isset($image_meta['width'], $image_meta['height'])) {
                $width  = $image_file['width'];
                $height = $image_file['height'];

                $image_data['alt'] = $image_alt ?: '';
                $image_data['type'] = $image_file['type'];

                // SVGs and other vector uploads store 0x0 metadata. Dimension
                // checks are meaningless there and dividing by 0 is fatal.
                if ($width > 0 && $height > 0) {
                    $image_data['width'] = $width;
                    $image_data['height'] = $height;

                    // Validate against platform requirements
                    $platform_spec = $this->supported_platforms[$platform] ?? [];
                    $min_width = $platform_spec['image_min_width'] ?? 300;
                    $min_height = $platform_spec['image_min_height'] ?? 200;

                    if ($width >= $min_width && $height >= $min_height) {
                        $image_data['valid'] = true;
                    } else {
                        $image_data['warnings'][] = "Image dimensions ({$width}x{$height}) are below recommended minimum ({$min_width}x{$min_height}) for {$platform}";
                    }

                    // Check aspect ratio if specified
                    if (isset($platform_spec['image_recommended_ratio'])) {
                        $actual_ratio = $width / $height;
                        $recommended_ratio = $platform_spec['image_recommended_ratio'];
                        $ratio_tolerance = 0.1;

                        if (abs($actual_ratio - $recommended_ratio) > $ratio_tolerance) {
                            $image_data['warnings'][] = sprintf(
                                "Image aspect ratio (%.2f) differs from recommended ratio (%.2f) for %s",
                                $actual_ratio,
                                $recommended_ratio,
                                $platform
                            );
                        }
                    }
                }
            }
        }

        return $image_data;
    }

    /**
     * Get default social image
     *
     * @since 1.0.0
     *
     * @return string Default social image URL
     */
    private function get_default_social_image(): string {
        // Try custom logo first
        $custom_logo_id = get_theme_mod('custom_logo');
        if ($custom_logo_id) {
            $logo_data = wp_get_attachment_image_src($custom_logo_id, 'large');
            if ($logo_data) {
                Attachment_Lookup::remember((string) $logo_data[0], (int) $custom_logo_id);
                return $logo_data[0];
            }
        }

        // Try site icon
        $site_icon_id = get_option('site_icon');
        if ($site_icon_id) {
            $icon_data = wp_get_attachment_image_src($site_icon_id, 'large');
            if ($icon_data) {
                Attachment_Lookup::remember((string) $icon_data[0], (int) $site_icon_id);
                return $icon_data[0];
            }
        }

        return '';
    }

    /**
     * Get Open Graph locale
     *
     * @since 1.0.0
     *
     * @return string OG locale
     */
    private function get_og_locale(): string {
        /**
         * Filter the locale used for og:locale.
         *
         * Defaults to get_locale(), which only tracks the active language once
         * that language's translation files are installed — on a multilingual
         * site without them every translated URL still reports the default
         * locale. The multilingual integration answers with the locale its
         * provider reports for the language actually being viewed.
         *
         * @since 1.23.0
         *
         * @param string $locale Locale for the current request.
         */
        $locale = (string) apply_filters('thinkrank_og_locale', get_locale());

        $og_locale = self::normalize_og_locale($locale);

        return $og_locale !== '' ? $og_locale : 'en_US';
    }

    /**
     * Shape a locale or language tag into the xx_YY form Open Graph expects.
     *
     * Accepts a W3C tag as well as a WordPress locale, since a filter or a
     * multilingual plugin may hand either over: a hyphenated `es-ES` was read
     * as unparseable and published as en_US (#1592).
     *
     * @param string $locale Locale (`es_ES`), tag (`es-ES`) or bare code (`nl`).
     * @return string The OG locale, or '' when the value cannot be read as one.
     */
    public static function normalize_og_locale(string $locale): string {
        $locale = str_replace('-', '_', trim($locale));

        // The few bare codes whose region is not the code doubled.
        $og_locale_map = [
            'ja' => 'ja_JP',
        ];

        if (isset($og_locale_map[$locale])) {
            return $og_locale_map[$locale];
        }

        if (preg_match('/^([a-z]{2,3})_([a-z]{2})$/i', $locale, $m)) {
            return strtolower($m[1]) . '_' . strtoupper($m[2]);
        }

        // Bare language code (e.g. 'nl') → best-effort xx_XX.
        if (preg_match('/^([a-z]{2,3})$/i', $locale, $m)) {
            return strtolower($m[1]) . '_' . strtoupper($m[1]);
        }

        return '';
    }

    /**
     * Get current URL
     *
     * @since 1.0.0
     *
     * @return string Current URL
     */
    private function get_current_url(): string {
        if (is_admin()) {
            return home_url();
        }

        global $wp;
        return home_url(add_query_arg([], $wp->request));
    }

    /**
     * Get Twitter site handle
     *
     * @since 1.0.0
     *
     * @return string Twitter site handle
     */
    private function get_twitter_site_handle(): string {
        $settings = $this->get_settings('site');
        $username = $settings['twitter_username'] ?? '';

        if (empty($username)) {
            return '';
        }

        // Ensure username starts with @ for meta tag output
        return '@' . ltrim($username, '@');
    }

    /**
     * Get Twitter creator handle
     *
     * @since 1.0.0
     *
     * @return string Twitter creator handle
     */
    private function get_twitter_creator_handle(): string {
        $settings = $this->get_settings('site');
        $creator = $settings['twitter_creator'] ?? '';

        if (empty($creator)) {
            return '';
        }

        // Ensure creator starts with @ for meta tag output
        return '@' . ltrim($creator, '@');
    }

    /**
     * Add context-specific Open Graph tags
     *
     * @since 1.0.0
     *
     * @param array  $og_tags OG tags array
     * @param string $context Context type
     * @param array  $data    Content data
     * @param string $og_type OG type
     * @return array Updated OG tags
     */
    private function add_context_specific_og_tags(array $og_tags, string $context, array $data, string $og_type): array {
        switch ($og_type) {
            case 'article':
                // A profile URL, as the Open Graph article vocabulary defines
                // article:author; the bare display name told a consumer nothing
                // it could follow (#1337).
                if (!empty($data['author']['url'])) {
                    $og_tags['article:author'] = $data['author']['url'];
                }
                if (!empty($data['published_time'])) {
                    $og_tags['article:published_time'] = $data['published_time'];
                }
                if (!empty($data['modified_time'])) {
                    $og_tags['article:modified_time'] = $data['modified_time'];
                }
                // article:section — the post's primary category (parity with the
                // basic emitter, which the active path previously omitted).
                if (!empty($data['post_id'])) {
                    $categories = get_the_category((int) $data['post_id']);
                    if (!empty($categories) && !is_wp_error($categories)) {
                        $og_tags['article:section'] = $categories[0]->name;
                    }
                }
                break;
            case 'product':
                // REQUIRED_TAGS['product'] has listed product:price:amount and
                // product:price:currency since 1.0, and nothing emitted them:
                // every WooCommerce store shipped an og:type=product page that
                // failed ThinkRank's own completeness check. Now filled from
                // whichever shop owns the post, WooCommerce or SureCart (#256).
                if (!empty($data['post_id'])) {
                    $og_tags = array_merge(
                        $og_tags,
                        \ThinkRank\Integrations\Commerce::open_graph_tags((int) $data['post_id'])
                    );
                }
                break;
        }

        // Add local business Open Graph tags if business data is available
        $og_tags = $this->add_local_business_og_tags($og_tags, $data);

        return $og_tags;
    }

    /**
     * Add local business Open Graph tags
     *
     * @since 1.0.0
     *
     * @param array $og_tags OG tags array
     * @param array $data    Content data
     * @return array Updated OG tags with local business information
     */
    private function add_local_business_og_tags(array $og_tags, array $data): array {
        // Get business data from Site Identity settings
        $business_data = $this->get_local_business_data();

        if (empty($business_data) || empty($business_data['business_name'])) {
            return $og_tags;
        }

        // Add business contact data Open Graph tags
        if (!empty($business_data['business_address'])) {
            $og_tags['business:contact_data:street_address'] = $business_data['business_address'];
        }

        if (!empty($business_data['business_city'])) {
            $og_tags['business:contact_data:locality'] = $business_data['business_city'];
        }

        if (!empty($business_data['business_state'])) {
            $og_tags['business:contact_data:region'] = $business_data['business_state'];
        }

        if (!empty($business_data['business_postal_code'])) {
            $og_tags['business:contact_data:postal_code'] = $business_data['business_postal_code'];
        }

        if (!empty($business_data['business_country'])) {
            $og_tags['business:contact_data:country_name'] = $business_data['business_country'];
        }

        if (!empty($business_data['business_phone'])) {
            $og_tags['business:contact_data:phone_number'] = $business_data['business_phone'];
        }

        if (!empty($business_data['business_email'])) {
            $og_tags['business:contact_data:email'] = $business_data['business_email'];
        }

        // Add business hours if available
        if (!empty($business_data['business_hours']) && is_array($business_data['business_hours'])) {
            $formatted_hours = $this->format_business_hours_for_og($business_data['business_hours']);
            if (!empty($formatted_hours)) {
                $og_tags['business:hours'] = $formatted_hours;
            }
        }

        // Add business website
        if (!empty($business_data['business_website'])) {
            $og_tags['business:contact_data:website'] = $business_data['business_website'];
        }

        // Add coordinates if available
        if (!empty($business_data['business_latitude']) && !empty($business_data['business_longitude'])) {
            $og_tags['place:location:latitude'] = $business_data['business_latitude'];
            $og_tags['place:location:longitude'] = $business_data['business_longitude'];
        }

        return $og_tags;
    }

    /**
     * Get local business data from Site Identity settings
     *
     * @since 1.0.0
     *
     * @return array Business data array
     */
    private function get_local_business_data(): array {
        // Try to get Site Identity Manager
        if (!class_exists('ThinkRank\\SEO\\Site_Identity_Manager')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-site-identity-manager.php';
        }

        $site_identity_manager = new \ThinkRank\SEO\Site_Identity_Manager();
        $settings = $site_identity_manager->get_settings('site');

        // Only return data if local SEO is enabled
        if (empty($settings['local_seo_enabled'])) {
            return [];
        }

        return [
            'business_name' => $settings['business_name'] ?? '',
            'business_address' => $settings['business_address'] ?? '',
            'business_city' => $settings['business_city'] ?? '',
            'business_state' => $settings['business_state'] ?? '',
            'business_postal_code' => $settings['business_postal_code'] ?? '',
            'business_country' => $settings['business_country'] ?? '',
            'business_phone' => $settings['business_phone'] ?? '',
            'business_email' => $settings['business_email'] ?? '',
            'business_hours' => $settings['business_hours'] ?? [],
            'business_website' => $settings['business_website'] ?? home_url(),
            'business_latitude' => $settings['business_latitude'] ?? '',
            'business_longitude' => $settings['business_longitude'] ?? ''
        ];
    }

    /**
     * Format business hours for Open Graph tags
     *
     * @since 1.0.0
     *
     * @param array $business_hours Business hours array
     * @return string Formatted hours string
     */
    private function format_business_hours_for_og(array $business_hours): string {
        $formatted_days = [];

        $day_names = [
            'monday' => 'Monday',
            'tuesday' => 'Tuesday',
            'wednesday' => 'Wednesday',
            'thursday' => 'Thursday',
            'friday' => 'Friday',
            'saturday' => 'Saturday',
            'sunday' => 'Sunday'
        ];

        foreach ($day_names as $day => $display_name) {
            if (isset($business_hours[$day]) && !empty($business_hours[$day])) {
                // Every range of the day, joined with a comma (#1119).
                $ranges = Business_Hours::get_ranges($business_hours[$day]);

                if ([] === $ranges) {
                    $formatted_days[] = $display_name . ': Closed';
                } else {
                    $formatted_days[] = $display_name . ': ' . implode(', ', array_map(
                        static fn(array $range): string => $range['open'] . ' - ' . $range['close'],
                        $ranges
                    ));
                }
            }
        }

        return implode('; ', $formatted_days);
    }

    /**
     * Apply platform-specific optimizations
     *
     * @since 1.0.0
     *
     * @param array  $og_tags  OG tags array
     * @param string $platform Target platform
     * @param array  $data     Content data
     * @return array Optimized OG tags
     */
    private function apply_platform_specific_optimizations(array $og_tags, string $platform, array $data): array {
        $settings = $this->get_settings('site');

        switch ($platform) {
            case 'linkedin':
                // LinkedIn prefers professional content
                if ($settings['enable_linkedin'] ?? false) {
                    if (isset($og_tags['og:description'])) {
                        $og_tags['og:description'] = $this->make_description_professional($og_tags['og:description']);
                    }
                    // Add LinkedIn-specific type if appropriate
                    // The author's profile URL, the same value the article
                    // branch sets. This used to assign the whole author array,
                    // which printed "Array" (#1337).
                    if ($og_tags['og:type'] === 'article' && !empty($data['author']['url'])) {
                        $og_tags['article:author'] = $data['author']['url'];
                    }
                }
                break;

            case 'pinterest':
                // Pinterest prefers descriptive content
                if ($settings['enable_pinterest'] ?? false) {
                    if (isset($og_tags['og:description'])) {
                        $og_tags['og:description'] = $this->make_description_descriptive($og_tags['og:description']);
                    }
                    // Pinterest prefers article type for rich pins
                    if (in_array($og_tags['og:type'], ['website', 'blog'], true)) {
                        $og_tags['og:type'] = 'article';
                    }
                }
                break;

            case 'instagram':
                // Instagram optimizations
                if ($settings['enable_instagram'] ?? false) {
                    // Instagram prefers square or vertical images
                    if (isset($og_tags['og:description'])) {
                        $og_tags['og:description'] = $this->make_description_engaging($og_tags['og:description']);
                    }
                }
                break;

            case 'tiktok':
                // TikTok optimizations
                if ($settings['enable_tiktok'] ?? false) {
                    // TikTok prefers short, catchy descriptions
                    if (isset($og_tags['og:description'])) {
                        $og_tags['og:description'] = $this->make_description_catchy($og_tags['og:description']);
                    }
                }
                break;
        }

        return $og_tags;
    }

    /**
     * Make description more professional for LinkedIn
     *
     * @since 1.0.0
     *
     * @param string $description Original description
     * @return string Professional description
     */
    private function make_description_professional(string $description): string {
        // Remove casual language and emojis, add professional tone
        $description = preg_replace('/[^\w\s\.,!?-]/', '', $description);

        // Add professional keywords if not present
        $professional_words = ['insights', 'expertise', 'professional', 'industry', 'business'];
        if (!preg_match('/\b(' . implode('|', $professional_words) . ')\b/i', $description)) {
            $description = 'Professional insights: ' . $description;
        }

        return $description;
    }

    /**
     * Make description more descriptive for Pinterest
     *
     * @since 1.0.0
     *
     * @param string $description Original description
     * @return string Descriptive description
     */
    private function make_description_descriptive(string $description): string {
        // Pinterest users love detailed, searchable descriptions
        $descriptive_words = ['discover', 'explore', 'learn', 'find', 'ideas'];

        if (!preg_match('/\b(' . implode('|', $descriptive_words) . ')\b/i', $description)) {
            $description = 'Discover ' . lcfirst($description);
        }

        return $description;
    }

    /**
     * Make description engaging for Instagram
     *
     * @since 1.0.0
     *
     * @param string $description Original description
     * @return string Engaging description
     */
    private function make_description_engaging(string $description): string {
        // Instagram prefers engaging, visual language
        $engaging_words = ['amazing', 'stunning', 'beautiful', 'incredible', 'inspiring'];

        if (!preg_match('/\b(' . implode('|', $engaging_words) . ')\b/i', $description)) {
            $description = '✨ ' . $description;
        }

        return $description;
    }

    /**
     * Make description catchy for TikTok
     *
     * @since 1.0.0
     *
     * @param string $description Original description
     * @return string Catchy description
     */
    private function make_description_catchy(string $description): string {
        // TikTok prefers short, catchy descriptions
        $catchy_words = ['viral', 'trending', 'must-see', 'epic', 'mind-blowing'];

        // Limit to 100 characters for TikTok. strlen()/substr() count BYTES,
        // so this both fired three times too early on Thai/CJK text and cut
        // mid-character, emitting a broken UTF-8 sequence rather than a short
        // description (#687).
        $description = \ThinkRank\Core\Seo_Text::trim_to_length($description, 100);

        if (!preg_match('/\b(' . implode('|', $catchy_words) . ')\b/i', $description)) {
            $description = '🔥 ' . $description;
        }

        return $description;
    }

    /**
     * Add Twitter Card specific tags
     *
     * @since 1.0.0
     *
     * @param array  $twitter_tags Twitter tags array
     * @param string $card_type    Card type
     * @param array  $data         Content data
     * @param string $context      Context type
     * @return array Updated Twitter tags
     */
    private function add_twitter_card_specific_tags(array $twitter_tags, string $card_type, array $data, string $context): array {
        // The content extractor only produces summary / summary_large_image
        // cards, so the player/app card variants were dead code that read keys
        // (video_url, app_name, …) the extractor never sets. Kept as a filterable
        // extension point for add-ons that do populate richer card data.
        return apply_filters('thinkrank_twitter_card_specific_tags', $twitter_tags, $card_type, $data, $context);
    }

    /**
     * Generate Open Graph preview
     *
     * @since 1.0.0
     *
     * @param array  $og_tags  OG tags
     * @param string $platform Platform name
     * @param array  $preview  Preview array
     * @return array Updated preview
     */
    private function generate_og_preview(array $og_tags, string $platform, array $preview): array {
        $preview['title'] = $og_tags['og:title'] ?? '';
        $preview['description'] = $og_tags['og:description'] ?? '';
        $preview['image'] = $og_tags['og:image'] ?? '';
        $preview['preview_url'] = $og_tags['og:url'] ?? '';

        // Validate required fields
        $required_fields = ['og:title', 'og:type', 'og:image', 'og:url'];
        $missing_fields = [];

        foreach ($required_fields as $field) {
            if (empty($og_tags[$field])) {
                $missing_fields[] = $field;
            }
        }

        if (empty($missing_fields)) {
            $preview['valid'] = true;
        } else {
            $preview['warnings'][] = 'Missing required fields: ' . implode(', ', $missing_fields);
        }

        // Platform-specific validation
        $platform_spec = $this->supported_platforms[$platform] ?? [];
        if (isset($platform_spec['title_max_length']) && strlen($preview['title']) > $platform_spec['title_max_length']) {
            $preview['warnings'][] = "Title exceeds {$platform} maximum length of {$platform_spec['title_max_length']} characters";
        }

        return $preview;
    }

    /**
     * Generate Twitter preview
     *
     * @since 1.0.0
     *
     * @param array $twitter_tags Twitter tags
     * @param array $preview      Preview array
     * @return array Updated preview
     */
    private function generate_twitter_preview(array $twitter_tags, array $preview): array {
        $preview['title'] = $twitter_tags['twitter:title'] ?? '';
        $preview['description'] = $twitter_tags['twitter:description'] ?? '';
        $preview['image'] = $twitter_tags['twitter:image'] ?? '';

        // Validate required fields
        $required_fields = ['twitter:card', 'twitter:title'];
        $missing_fields = [];

        foreach ($required_fields as $field) {
            if (empty($twitter_tags[$field])) {
                $missing_fields[] = $field;
            }
        }

        if (empty($missing_fields)) {
            $preview['valid'] = true;
        } else {
            $preview['warnings'][] = 'Missing required fields: ' . implode(', ', $missing_fields);
        }

        // Twitter-specific validation
        $twitter_spec = $this->supported_platforms['twitter'];
        if (strlen($preview['title']) > $twitter_spec['title_max_length']) {
            $preview['warnings'][] = "Title exceeds Twitter maximum length of {$twitter_spec['title_max_length']} characters";
        }

        return $preview;
    }

    /**
     * Generate Pinterest preview
     *
     * @since 1.0.0
     *
     * @param array $og_tags OG tags
     * @param array $preview Preview array
     * @return array Updated preview
     */
    private function generate_pinterest_preview(array $og_tags, array $preview): array {
        $preview['title'] = $og_tags['og:title'] ?? '';
        $preview['description'] = $og_tags['og:description'] ?? '';
        $preview['image'] = $og_tags['og:image'] ?? '';
        $preview['preview_url'] = $og_tags['og:url'] ?? '';

        // Validate required fields for Pinterest
        $required_fields = ['og:title', 'og:image', 'og:url'];
        $missing_fields = [];

        foreach ($required_fields as $field) {
            if (empty($og_tags[$field])) {
                $missing_fields[] = $field;
            }
        }

        if (empty($missing_fields)) {
            $preview['valid'] = true;
        } else {
            $preview['warnings'][] = 'Missing required fields: ' . implode(', ', $missing_fields);
        }

        // Pinterest-specific validation and suggestions
        $pinterest_spec = $this->supported_platforms['pinterest'] ?? [];

        // Title length validation
        if (isset($pinterest_spec['title_max_length']) && strlen($preview['title']) > $pinterest_spec['title_max_length']) {
            $preview['warnings'][] = "Title exceeds Pinterest maximum length of {$pinterest_spec['title_max_length']} characters";
        }

        // Description length validation
        if (isset($pinterest_spec['description_max_length']) && strlen($preview['description']) > $pinterest_spec['description_max_length']) {
            $preview['warnings'][] = "Description exceeds Pinterest maximum length of {$pinterest_spec['description_max_length']} characters";
        }

        // Image dimension suggestions for Pinterest
        if (!empty($preview['image'])) {
            $image_data = $this->optimize_image_for_platform($preview['image'], 'pinterest');
            if (!empty($image_data['width']) && !empty($image_data['height'])) {
                $aspect_ratio = $image_data['width'] / $image_data['height'];

                // Pinterest prefers vertical images (2:3 ratio is optimal)
                if ($aspect_ratio > 1) {
                    $preview['suggestions'][] = 'Pinterest performs better with vertical images (2:3 aspect ratio recommended)';
                } elseif ($aspect_ratio < 0.6) {
                    $preview['suggestions'][] = 'Image is very tall - consider a 2:3 aspect ratio for optimal Pinterest performance';
                }

                // Minimum size recommendations
                if ($image_data['width'] < 600) {
                    $preview['suggestions'][] = 'Pinterest recommends images at least 600px wide for better quality';
                }
            }
        }

        return $preview;
    }

    /**
     * Generate platform-specific meta tags
     *
     * Platform IDs and verification codes are owned by the Social Platforms tab
     * (ThinkRank\API\Social_Platforms_Endpoint), which stores them in core
     * Settings (wp_options) with the sensitive codes encrypted at rest. The
     * social_meta settings table this manager normally reads no longer receives
     * these values from the UI, so we resolve each key from core Settings first
     * and fall back to any legacy value still present in the passed-in table
     * settings — otherwise the verification tags would never render.
     *
     * @since 1.0.0
     *
     * @param array $settings Settings array (social_meta table) — legacy fallback.
     * @return array Platform-specific meta tags
     */
    private function generate_platform_meta_tags(array $settings): array {
        $platform_tags = [];

        $core = \ThinkRank\Core\Settings::instance();

        // One query for all seven instead of one query each. They are
        // autoload=off like every thinkrank_* option, so WordPress cannot
        // batch them out of `alloptions`, and this runs on every anonymous
        // front-end request — on most sites to discover that all seven are
        // empty and no tag is emitted at all (#393).
        $core->prime(array_keys(self::PLATFORM_META_KEYS));

        // Core Settings (decrypted for sensitive keys) wins; the table value is a
        // backward-compat fallback for installs that saved these before the UI
        // moved to the Social Platforms tab.
        //
        // Not for the search-engine verification codes. They are newer than
        // that move, so no install holds one only in the table, and every
        // write path (Social Platforms, the update ability, Settings
        // Management, the importers) stores them in Core Settings. Settings
        // Management also leaves a copy in the table, and falling back to it
        // would bring a code the user just cleared straight back into the head.
        $verification_keys = self::get_site_verification_keys();

        $resolve = static function (string $key) use ($core, $settings, $verification_keys): string {
            $value = (string) $core->get($key, '');
            if ('' === $value && !in_array($key, $verification_keys, true)) {
                $value = (string) ($settings[$key] ?? '');
            }
            return $value;
        };

        foreach (self::PLATFORM_META_KEYS as $key => $meta_name) {
            $value = $resolve($key);

            if ('' !== $value) {
                $platform_tags[$meta_name] = $value;
            }
        }

        return $platform_tags;
    }

    /**
     * Platform verification settings, mapped to the meta name each is emitted
     * under. One list so the batch primed in generate_platform_meta_tags() and
     * the keys it then reads cannot drift apart.
     *
     * @since 2.1.0
     * @var array<string,string>
     */
    private const PLATFORM_META_KEYS = [
        'facebook_app_id'             => 'fb:app_id',
        'facebook_admins'             => 'fb:admins',
        // Search-engine site verification (#631). Emitted from this list
        // rather than from a second place in the head: the list is what
        // generate_platform_meta_tags() primes in one query, and a separate
        // emitter would mean a second batch of option reads on every
        // anonymous front-end request — the cost #393 removed.
        'google_site_verification'    => 'google-site-verification',
        'bing_site_verification'      => 'msvalidate.01',
        'yandex_site_verification'    => 'yandex-verification',
        'baidu_site_verification'     => 'baidu-site-verification',
        // The name on the tag Pinterest's Claim page hands out. It was
        // `pinterest-site-verification`, which Pinterest does not read, so
        // no site could claim its domain through this field (#1684).
        'pinterest_site_verification' => 'p:domain_verify',
        'instagram_verification'      => 'instagram-site-verification',
        'tiktok_verification'         => 'tiktok-site-verification',
        'youtube_channel_id'          => 'youtube-channel-id',
        'whatsapp_business_id'        => 'whatsapp-business-id',
    ];

    /**
     * Convert OG, Twitter, and Platform tags to HTML meta tags
     *
     * @since 1.0.0
     *
     * @param array $og_tags       Open Graph tags
     * @param array $twitter_tags  Twitter tags
     * @param array $platform_tags Platform-specific tags
     * @return array HTML meta tags
     */
    private function convert_to_meta_tags(array $og_tags, array $twitter_tags, array $platform_tags = []): array {
        $meta_tags = [];

        // Convert OG tags
        foreach ($og_tags as $property => $content) {
            if (!empty($content)) {
                $meta_tags[] = [
                    'property' => esc_attr($property),
                    'content' => esc_attr($content)
                ];
            }
        }

        // Convert Twitter tags
        foreach ($twitter_tags as $name => $content) {
            if (!empty($content)) {
                $meta_tags[] = [
                    'name' => esc_attr($name),
                    'content' => esc_attr($content)
                ];
            }
        }

        // Convert Platform tags
        foreach ($platform_tags as $name => $content) {
            if (!empty($content)) {
                // Determine if it should be property or name attribute
                if (strpos($name, 'fb:') === 0) {
                    // Facebook tags use property attribute
                    $meta_tags[] = [
                        'property' => esc_attr($name),
                        'content' => esc_attr($content)
                    ];
                } else {
                    // Other platform tags use name attribute
                    $meta_tags[] = [
                        'name' => esc_attr($name),
                        'content' => esc_attr($content)
                    ];
                }
            }
        }

        return $meta_tags;
    }

    /**
     * Validate social image
     *
     * @since 1.0.0
     *
     * @param string $image_url Image URL to validate
     * @return array Validation results
     */
    private function validate_social_image(string $image_url): array {
        $validation = [
            'valid' => false,
            'warnings' => [],
            'suggestions' => []
        ];

        if (empty($image_url)) {
            $validation['warnings'][] = 'No image provided';
            return $validation;
        }

        // Check if URL is valid
        if (!\ThinkRank\Core\Url_Validator::is_http_url($image_url)) {
            $validation['warnings'][] = 'Invalid image URL';
            return $validation;
        }

        // Get image metadata if it's a local attachment
        $attachment_id = Attachment_Lookup::id_from_url($image_url);
        if ($attachment_id) {
            $image_meta = wp_get_attachment_metadata($attachment_id);
            $image_file = Attachment_Lookup::describe($attachment_id, $image_url);
            $meta_width  = $image_file['width'];
            $meta_height = $image_file['height'];

            // SVGs and other vector uploads store 0x0 metadata — skip the
            // dimension/ratio checks instead of dividing by 0.
            if ($image_meta && $meta_width > 0 && $meta_height > 0) {
                // Check minimum dimensions for major platforms
                $min_width = 600; // Facebook minimum
                $min_height = 315; // Facebook minimum

                if ($meta_width >= $min_width && $meta_height >= $min_height) {
                    $validation['valid'] = true;
                } else {
                    $validation['warnings'][] = "Image dimensions ({$meta_width}x{$meta_height}) are below recommended minimum ({$min_width}x{$min_height})";
                }

                // Check file size
                $file_path = get_attached_file($attachment_id);
                if ($file_path && file_exists($file_path)) {
                    $file_size = filesize($file_path);
                    $max_size = 5 * 1024 * 1024; // 5MB

                    if ($file_size > $max_size) {
                        $validation['warnings'][] = 'Image file size exceeds 5MB, may not display on some platforms';
                    }
                }

                // Check aspect ratio
                $aspect_ratio = $meta_width / $meta_height;
                if ($aspect_ratio < 1.5 || $aspect_ratio > 2.5) {
                    $validation['suggestions'][] = 'Consider using an image with 1.91:1 aspect ratio for optimal display';
                }
            }
        } else {
            $validation['suggestions'][] = 'External images may not be optimized for social media platforms';
        }

        return $validation;
    }
}
