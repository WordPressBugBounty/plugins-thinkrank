<?php
/**
 * Content Type Matrix REST endpoints.
 *
 * Reads and writes the per-content-type feature matrix (#660): every entity —
 * post types, taxonomies, author/date archives, search and 404 — against the
 * features that can be switched for it.
 *
 * Two storage layers sit behind one screen. The tri-state feature flags and the
 * per-entity robots directives live in `thinkrank_global_seo_settings` next to
 * the existing per-post-type templates. Sitemap inclusion does NOT: it keeps
 * writing the sitemap settings' own `include_*` / `exclude_*` flags, so the
 * presets UI and the generator's regex matching keep working against a single
 * storage format.
 *
 * @package ThinkRank
 * @subpackage API
 * @since 2.5.0
 */

declare(strict_types=1);

namespace ThinkRank\API;

use ThinkRank\SEO\Archive_Templates;
use ThinkRank\SEO\Content_Type_Settings;
use ThinkRank\SEO\Content_Type_Robots_State;
use ThinkRank\SEO\Pattern_Resolver;
use ThinkRank\SEO\Sitemap_Generator;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

// Prevent direct access.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Content Type Matrix endpoints.
 *
 * @since 2.5.0
 */
class Content_Type_Matrix_Endpoint extends WP_REST_Controller {

    /**
     * API namespace.
     *
     * @var string
     */
    protected $namespace = 'thinkrank/v1';

    /**
     * API resource base.
     *
     * @var string
     */
    protected $rest_base = 'global-seo/matrix';

    /**
     * Sitemap generator, lazily created (hooks are not needed here).
     *
     * @var Sitemap_Generator|null
     */
    private ?Sitemap_Generator $sitemap = null;

    /**
     * Register routes.
     *
     * @return void
     */
    public function register_routes(): void {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_matrix'],
                    'permission_callback' => [$this, 'check_read_permissions'],
                ],
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'save_entity'],
                    'permission_callback' => [$this, 'check_manage_permissions'],
                    'args'                => [
                        'entity'   => [
                            'required'          => true,
                            'type'              => 'string',
                            'description'       => 'Entity key (post type slug, taxonomy:<slug>, archive:<kind>, special:<kind>)',
                            'sanitize_callback' => [$this, 'sanitize_entity_key'],
                        ],
                        'settings' => [
                            'required'    => true,
                            'type'        => 'object',
                            'description' => 'Feature states, robots directives, and sitemap inclusion for this entity',
                            'properties' => [
                                'robots_state' => Content_Type_Robots_State::schema(),
                                'expected_robots_state' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                                // A taxonomy's title and description templates (#1425).
                                'title_template'       => ['type' => 'string'],
                                'description_template' => ['type' => 'string'],
                                // A post type's archive-only noindex (#1910).
                                'archive_noindex'      => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Entity keys carry a `:` separator, which sanitize_key() strips — keep it.
     *
     * @param mixed $value Raw parameter.
     * @return string
     */
    public function sanitize_entity_key($value): string {
        return (string) preg_replace('/[^a-z0-9_:\-]/', '', strtolower((string) $value));
    }

    /**
     * The whole matrix: entities, their stored values, and the global defaults
     * an 'inherit' cell resolves to.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function get_matrix(WP_REST_Request $request): WP_REST_Response {
        $sitemap_settings = $this->get_sitemap_settings();
        $entities         = [];

        foreach (Content_Type_Settings::get_entities() as $entity) {
            $stored = Content_Type_Settings::get_entity_settings($entity['key']);

            $values = [];
            foreach ($entity['features'] as $feature) {
                $values[$feature] = Content_Type_Settings::feature_state($entity['key'], $feature);
            }

            $entity['values']              = $values;
            $entity['robots_meta_enabled'] = !empty($stored['robots_meta_enabled']);
            $entity['robots_meta']         = Content_Type_Settings::resolve_robots_meta($entity['key']);
            $entity = array_merge($entity, Content_Type_Robots_State::inspect($entity['key'], $stored));
            // What the row falls back to with the pin off, so the matrix can
            // label its Inherit option per row rather than guessing. It is not
            // the same for every row: search and 404 default to noindex (#838),
            // and every other row inherits the site-wide noindex (#1760).
            $entity['default_noindex']     = Content_Type_Settings::inherited_noindex($entity['key']);
            $entity['sitemap_include']     = $entity['supports_sitemap']
                ? Content_Type_Settings::is_included_in_sitemap($entity['group'], $entity['object'], $sitemap_settings)
                : null;
            $entity = array_merge($entity, self::templates_of($entity), self::archive_noindex_of($entity));

            $entities[] = $entity;
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => [
                'entities' => $entities,
                'globals'  => $this->get_global_defaults(),
            ],
        ], 200);
    }

    /**
     * Save one entity's row.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response|WP_Error
     */
    public function save_entity(WP_REST_Request $request) {
        $entity_key = (string) $request->get_param('entity');
        $settings   = $request->get_param('settings');

        if (!Content_Type_Settings::is_valid_entity($entity_key)) {
            return new WP_Error(
                'invalid_entity',
                sprintf('Entity "%s" is not configurable on this site', $entity_key),
                ['status' => 400]
            );
        }

        if (!is_array($settings)) {
            return new WP_Error('invalid_settings', 'Settings must be provided as an object', ['status' => 400]);
        }

        if (array_key_exists('robots_state', $settings) || array_key_exists('expected_robots_state', $settings)) {
            if (!$this->check_manage_permissions()) {
                return new WP_Error('rest_forbidden', __('You cannot change these settings.', 'thinkrank'), ['status' => 403]);
            }
            // An exact-state restoration is one mutation, never mixed with a
            // second settings store or a convenience input that pins the row.
            if (count($settings) !== 2 || !array_key_exists('robots_state', $settings) || !is_string($settings['expected_robots_state'] ?? null)) {
                return new WP_Error('thinkrank_robots_invalid_state', __('Send only robots_state and its expected_robots_state fingerprint for an exact robots change.', 'thinkrank'), ['status' => 400]);
            }
            $saved = Content_Type_Robots_State::save($entity_key, $settings['robots_state'], $settings['expected_robots_state']);
            return is_wp_error($saved) ? $saved : new WP_REST_Response(['success' => true, 'entity' => $entity_key, 'data' => $saved], 200);
        }

        $descriptor = $this->find_entity($entity_key);
        $patch      = Content_Type_Settings::sanitize_feature_states($settings);

        // Drop any state sent for a feature this entity does not expose (e.g.
        // schema on search results) rather than storing a value nothing reads.
        $patch = array_intersect_key($patch, array_flip($descriptor['features']));

        if (isset($settings['robots_meta_enabled'])) {
            $patch['robots_meta_enabled'] = (bool) $settings['robots_meta_enabled'];
        }

        // A taxonomy's title and description templates (#1425), stored as
        // `title` / `description` like a post type's. Other entities have no
        // template here, so a value sent for one is not stored.
        if ('taxonomy' === $descriptor['group']) {
            foreach (Archive_Templates::FIELDS as $field) {
                if (array_key_exists($field . '_template', $settings)) {
                    $patch[$field] = Pattern_Resolver::sanitize_template((string) $settings[$field . '_template']);
                }
            }
        }

        // A post type's archive noindex (#1910). Only a type with an archive
        // of its own has one; a value sent for another entity is not stored.
        if (array_key_exists(Content_Type_Settings::ARCHIVE_NOINDEX, $settings) && !empty($descriptor['has_archive'])) {
            $patch[Content_Type_Settings::ARCHIVE_NOINDEX] = (bool) rest_sanitize_boolean($settings[Content_Type_Settings::ARCHIVE_NOINDEX]);
        }

        if (isset($settings['robots_meta']) && is_array($settings['robots_meta'])) {
            $robots = [];
            foreach (['index', 'noindex', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet'] as $key) {
                if (isset($settings['robots_meta'][$key])) {
                    $robots[$key] = (bool) $settings['robots_meta'][$key];
                }
            }
            // Index and No Index are one choice (#1820).
            $patch['robots_meta'] = \ThinkRank\SEO\Robots_Flags::apply_patch(
                Content_Type_Settings::default_robots_meta($entity_key),
                $robots
            );
        }

        if (!empty($patch)) {
            Content_Type_Settings::update_entity_settings($entity_key, $patch);
        }

        $sitemap_saved = true;
        if ($descriptor['supports_sitemap'] && isset($settings['sitemap_include'])) {
            $sitemap_saved = $this->save_sitemap_inclusion(
                $descriptor,
                (bool) rest_sanitize_boolean($settings['sitemap_include'])
            );
        }

        if (!$sitemap_saved) {
            return new WP_Error('sitemap_save_failed', 'Failed to save sitemap inclusion', ['status' => 500]);
        }

        $sitemap_settings = $this->get_sitemap_settings();

        return new WP_REST_Response([
            'success' => true,
            'entity'  => $entity_key,
            'data'    => [
                'values'              => array_intersect_key(
                    Content_Type_Settings::get_entity_settings($entity_key),
                    array_flip(Content_Type_Settings::FEATURES)
                ),
                'robots_meta_enabled' => !empty(Content_Type_Settings::get_entity_settings($entity_key)['robots_meta_enabled']),
                'robots_meta'         => Content_Type_Settings::resolve_robots_meta($entity_key),
                'robots_state'        => Content_Type_Robots_State::inspect($entity_key, Content_Type_Settings::get_entity_settings($entity_key))['robots_state'],
                'robots_state_fingerprint' => Content_Type_Robots_State::inspect($entity_key, Content_Type_Settings::get_entity_settings($entity_key))['robots_state_fingerprint'],
                'default_noindex'     => Content_Type_Settings::inherited_noindex($entity_key),
                'sitemap_include'     => $descriptor['supports_sitemap']
                    ? Content_Type_Settings::is_included_in_sitemap($descriptor['group'], $descriptor['object'], $sitemap_settings)
                    : null,
            ] + self::templates_of($descriptor) + self::archive_noindex_of($descriptor),
        ], 200);
    }

    /**
     * A post type row's archive-only noindex (#1910).
     *
     * @since 2.28.1
     *
     * @param array $entity Entity descriptor.
     * @return array{archive_noindex?: bool} Empty for an entity with no archive of its own.
     */
    private static function archive_noindex_of(array $entity): array {
        if (empty($entity['has_archive'])) {
            return [];
        }

        return [Content_Type_Settings::ARCHIVE_NOINDEX => Content_Type_Settings::is_archive_noindexed((string) $entity['key'])];
    }

    /**
     * A taxonomy row's stored title and description templates (#1425).
     *
     * @param array $entity Entity descriptor.
     * @return array{title_template?: string, description_template?: string}
     *               Empty for an entity that is not a taxonomy.
     */
    private static function templates_of(array $entity): array {
        if ('taxonomy' !== ($entity['group'] ?? '')) {
            return [];
        }

        $templates = [];
        foreach (Archive_Templates::FIELDS as $field) {
            $templates[$field . '_template'] = Archive_Templates::taxonomy_template((string) $entity['object'], $field);
        }

        return $templates;
    }

    /**
     * Write one object's sitemap inclusion through the legacy flags.
     *
     * Both flags are written for non-legacy objects: `include_<slug>` is what
     * the presets UI reads, and `exclude_<slug>` is what a preset writes to opt
     * a type out — leaving a stale `exclude_` behind would silently outrank the
     * value just saved.
     *
     * @param array $descriptor Entity descriptor.
     * @param bool  $included   Whether the object belongs in the sitemap.
     * @return bool
     */
    private function save_sitemap_inclusion(array $descriptor, bool $included): bool {
        $flag    = Content_Type_Settings::sitemap_flag_key($descriptor['group'], $descriptor['object']);
        $payload = [$flag => $included];

        if ($flag === 'include_' . $descriptor['object']) {
            $payload['exclude_' . $descriptor['object']] = !$included;
        }

        // An index-mode site publishes the children its saved list names, and
        // regeneration keeps that list, so the flag alone changed nothing the
        // index served (#1791). Save the list with the object's child added or
        // removed, in the same write as the flag.
        $children = $this->sitemap()->reconcile_child_for_object(
            array_merge($this->sitemap()->get_settings('site'), $payload),
            (string) $descriptor['group'],
            (string) $descriptor['object']
        );
        if (null !== $children) {
            $payload['sitemap_urls'] = $children;
        }

        if (!$this->sitemap()->save_settings('site', null, $payload)) {
            return false;
        }

        // The published files still list the old set until something rebuilds
        // them, and nothing else hears this save. Same debounced rebuild the
        // Sitemap screen and the `update-sitemap-settings` ability queue.
        $this->sitemap()->schedule_regeneration();

        return true;
    }

    /**
     * Look up an entity descriptor by key.
     *
     * @param string $entity_key Entity key.
     * @return array
     */
    private function find_entity(string $entity_key): array {
        foreach (Content_Type_Settings::get_entities() as $entity) {
            if ($entity['key'] === $entity_key) {
                return $entity;
            }
        }

        return [
            'key'              => $entity_key,
            'group'            => '',
            'object'           => '',
            'features'         => Content_Type_Settings::FEATURES,
            'supports_sitemap' => false,
        ];
    }

    /**
     * Current site-wide value each 'inherit' cell resolves to.
     *
     * @return array<string, bool>
     */
    private function get_global_defaults(): array {
        $social = [];
        if (class_exists('\ThinkRank\SEO\Social_Meta_Manager')) {
            $manager = new \ThinkRank\SEO\Social_Meta_Manager();
            $social  = $manager->get_settings('site');
        }

        $defaults = [
            Content_Type_Settings::FEATURE_META       => true,
            // The Schema Manager master switch, read the way the front end
            // reads it. A hard-coded true told the matrix header that Schema
            // inherits as on while the switch was off (#1335).
            Content_Type_Settings::FEATURE_SCHEMA     => \ThinkRank\Frontend\Schema_Graph::master_switch_on(),
            Content_Type_Settings::FEATURE_OPEN_GRAPH => !empty($social['enable_open_graph'] ?? $social['og_enabled'] ?? false),
            Content_Type_Settings::FEATURE_TWITTER    => !empty($social['enable_twitter_cards'] ?? $social['twitter_enabled'] ?? false),
            // The GA4 tag this switch gates is installed by ThinkRank Pro,
            // which answers the filter below with its own site-wide state.
            Content_Type_Settings::FEATURE_ANALYTICS  => false,
        ];

        /**
         * Filters the site-wide value each 'inherit' matrix cell resolves to.
         *
         * @since 2.6.0
         *
         * @param array<string, bool> $defaults Feature key => site-wide value.
         */
        $filtered = apply_filters('thinkrank_content_type_matrix_global_defaults', $defaults);

        return is_array($filtered) ? array_map('boolval', $filtered + $defaults) : $defaults;
    }

    /**
     * Sitemap settings for the site context.
     *
     * @return array
     */
    private function get_sitemap_settings(): array {
        return $this->sitemap()->get_settings('site');
    }

    /**
     * Sitemap generator instance (no auto-generation hooks: this is a request
     * that reads and writes settings, not one that rebuilds anything).
     *
     * @return Sitemap_Generator
     */
    private function sitemap(): Sitemap_Generator {
        if ($this->sitemap === null) {
            $this->sitemap = new Sitemap_Generator(false);
        }

        return $this->sitemap;
    }

    /**
     * Read permission.
     *
     * The same capability the write route asks for, and the same one the
     * plugin-wide REST guard enforces on this namespace. `edit_posts` read as
     * an access level the endpoint never actually grants: an editor holding it
     * was still refused by the guard, which invited a later "fix" in the wrong
     * direction (#669 review).
     *
     * @return bool
     */
    public function check_read_permissions(): bool {
        return \ThinkRank\Core\Capability_Manager::current_user_can('thinkrank_global_seo');
    }

    /**
     * Write permission.
     *
     * @return bool
     */
    public function check_manage_permissions(): bool {
        return \ThinkRank\Core\Capability_Manager::current_user_can('thinkrank_global_seo');
    }
}
