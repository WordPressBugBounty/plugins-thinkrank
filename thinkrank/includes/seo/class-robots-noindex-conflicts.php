<?php
/**
 * Robots noindex conflicts
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 2.24.1
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

// Prevent direct access.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pages that say noindex but that robots.txt stops search engines crawling.
 *
 * A crawler that is disallowed from a URL never fetches it, so it never reads
 * the robots meta tag on it. The noindex does nothing: Google can still list
 * the URL, found through links, with no title or description ("Indexed,
 * though blocked by robots.txt"). Google's advice is to let the page be
 * crawled so the noindex can be seen (#1735).
 *
 * The robots.txt screen asks this class for those pages. Rules are matched the
 * way Google documents it: the most specific user-agent group applies, the
 * longest matching rule wins, and Allow wins a tie.
 *
 * Looking at every post on a large site would be too slow for a screen load,
 * so the check covers the posts and terms that carry their own robots
 * setting, plus the latest items of each public content type. That is where a
 * noindex comes from: a per-item override, or a content type set to noindex.
 *
 * @since 2.24.1
 */
final class Robots_Noindex_Conflicts {

    /**
     * Crawlers whose groups are checked, as their robots.txt product tokens.
     */
    public const AGENTS = ['Googlebot', 'Bingbot'];

    /**
     * Latest items read from each public post type and taxonomy.
     */
    private const SAMPLE_PER_TYPE = 20;

    /**
     * Items with their own robots setting read per object kind.
     */
    private const OVERRIDE_LIMIT = 200;

    /**
     * Conflicts returned in full. The count still covers every one found.
     */
    private const MAX_REPORTED = 20;

    /**
     * Split a robots.txt body into user-agent groups.
     *
     * Consecutive `User-agent:` lines share one group. A rule line closes the
     * run of agent lines, so the next `User-agent:` opens a new group.
     *
     * @param string $body Robots.txt content.
     * @return array<int, array{agents: string[], rules: array<int, array{0: string, 1: string}>}>
     */
    public static function parse_groups(string $body): array {
        $groups     = [];
        $index      = -1;
        $collecting = false;

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*/', '', $line));

            if ('' === $line || false === strpos($line, ':')) {
                continue;
            }

            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field           = strtolower($field);

            if ('user-agent' === $field) {
                if (!$collecting) {
                    $groups[] = ['agents' => [], 'rules' => []];
                    $index    = count($groups) - 1;
                    $collecting = true;
                }

                if ('' !== $value) {
                    $groups[$index]['agents'][] = strtolower($value);
                }

                continue;
            }

            $collecting = false;

            // A rule before any User-agent line belongs to no group.
            if ($index < 0 || !in_array($field, ['allow', 'disallow'], true)) {
                continue;
            }

            $groups[$index]['rules'][] = [$field, $value];
        }

        return $groups;
    }

    /**
     * The rules a crawler obeys.
     *
     * A group naming the crawler replaces `*` for it, even when that group has
     * no rules, and every group naming it is merged, as Google does. A crawler
     * with neither has no rules, so it may crawl everything.
     *
     * @param array  $groups Groups from parse_groups().
     * @param string $agent  Product token, e.g. "Googlebot".
     * @return array<int, array{0: string, 1: string}>
     */
    public static function rules_for_agent(array $groups, string $agent): array {
        $agent    = strtolower($agent);
        $named    = [];
        $wildcard = [];

        foreach ($groups as $group) {
            if (in_array($agent, $group['agents'], true)) {
                $named = array_merge($named, $group['rules']);
            } elseif (in_array('*', $group['agents'], true)) {
                $wildcard = array_merge($wildcard, $group['rules']);
            }
        }

        return self::names_agent($groups, $agent) ? $named : $wildcard;
    }

    /**
     * The Disallow rule that stops a crawler fetching a path, if one does.
     *
     * The longest matching pattern wins. When an Allow and a Disallow match
     * with the same length, Allow wins. An empty Disallow allows everything
     * and is never a match.
     *
     * @param array  $rules Rules from rules_for_agent().
     * @param string $path  URL path with its query string, starting with "/".
     * @return string|null The blocking Disallow value, or null when allowed.
     */
    public static function blocking_rule(array $rules, string $path): ?string {
        $best_disallow = null;
        $best_length   = -1;
        $allow_length  = -1;

        foreach ($rules as [$type, $pattern]) {
            if ('' === $pattern || !self::pattern_matches($pattern, $path)) {
                continue;
            }

            $length = strlen($pattern);

            if ('allow' === $type) {
                $allow_length = max($allow_length, $length);
            } elseif ($length > $best_length) {
                $best_length   = $length;
                $best_disallow = $pattern;
            }
        }

        if (null === $best_disallow || $allow_length >= $best_length) {
            return null;
        }

        return $best_disallow;
    }

    /**
     * Whether a robots.txt path pattern matches a path.
     *
     * `*` matches any run of characters and a trailing `$` anchors the
     * pattern to the end of the path. Otherwise a pattern is a prefix.
     *
     * @param string $pattern Rule value.
     * @param string $path    URL path.
     * @return bool
     */
    public static function pattern_matches(string $pattern, string $path): bool {
        $anchored = '$' === substr($pattern, -1);
        if ($anchored) {
            $pattern = substr($pattern, 0, -1);
        }

        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . ($anchored ? '$' : '') . '#';

        return 1 === preg_match($regex, $path);
    }

    /**
     * Find the noindexed pages that robots.txt blocks.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, checked: int, source: string}
     */
    public function find(): array {
        $effective = (new Site_Identity_Manager())->get_effective_robots_txt();
        $body      = (string) ($effective['content'] ?? '');
        $source    = (string) ($effective['source'] ?? '');

        // With robots.txt management off, WordPress answers /robots.txt itself.
        if ('wordpress' === $source && '' === trim($body)) { // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- lowercase on purpose: the stored source slug.
            $body = self::wordpress_robots_body();
        }

        $result = ['items' => [], 'total' => 0, 'checked' => 0, 'source' => $source];

        $groups = self::parse_groups($body);
        $rules  = [];
        foreach (self::AGENTS as $agent) {
            $rules[$agent] = self::rules_for_agent($groups, $agent);
        }

        // Nothing is disallowed for these crawlers, so nothing can conflict.
        if (empty(array_filter($rules, [self::class, 'has_disallow']))) {
            return $result;
        }

        foreach ($this->candidates() as $candidate) {
            $result['checked']++;

            $path = self::url_path((string) $candidate['url']);
            if ('' === $path) {
                continue;
            }

            $blocked = self::first_block($rules, $path);
            if (null === $blocked) {
                continue;
            }

            // Only now read the robots verdict, which costs meta lookups.
            if (!$candidate['noindexed']()) {
                continue;
            }

            $result['total']++;

            if (count($result['items']) < self::MAX_REPORTED) {
                $result['items'][] = [
                    'kind'     => $candidate['kind'],
                    'id'       => $candidate['id'],
                    'title'    => $candidate['title'],
                    'url'      => $candidate['url'],
                    'edit_url' => $candidate['edit_url'],
                    'agent'    => $blocked['agent'],
                    'rule'     => $blocked['rule'],
                ];
            }
        }

        return $result;
    }

    /**
     * The first checked crawler a path is blocked for, with the rule.
     *
     * @param array  $rules Agent => rules.
     * @param string $path  URL path.
     * @return array{agent: string, rule: string}|null
     */
    private static function first_block(array $rules, string $path): ?array {
        foreach ($rules as $agent => $agent_rules) {
            $rule = self::blocking_rule($agent_rules, $path);
            if (null !== $rule) {
                return ['agent' => (string) $agent, 'rule' => $rule];
            }
        }

        return null;
    }

    /**
     * Whether a rule list disallows anything.
     *
     * @param array $rules Rules.
     * @return bool
     */
    private static function has_disallow(array $rules): bool {
        foreach ($rules as [$type, $pattern]) {
            if ('disallow' === $type && '' !== $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any group names this crawler, even with no rules.
     *
     * A group that names a crawler and says nothing still replaces `*` for it.
     *
     * @param array  $groups Groups.
     * @param string $agent  Lowercase product token.
     * @return bool
     */
    private static function names_agent(array $groups, string $agent): bool {
        foreach ($groups as $group) {
            if (in_array($agent, $group['agents'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The path and query of a URL, as robots.txt rules are matched.
     *
     * @param string $url Absolute URL.
     * @return string Path starting with "/", or '' when the URL has none.
     */
    private static function url_path(string $url): string {
        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return '';
        }

        $path = (string) ($parts['path'] ?? '/');
        if ('' === $path) {
            $path = '/';
        }

        return isset($parts['query']) ? $path . '?' . $parts['query'] : $path;
    }

    /**
     * The body WordPress itself serves at /robots.txt.
     *
     * Mirrors do_robots(), then runs the same `robots_txt` filter so other
     * plugins' rules count.
     *
     * @return string
     */
    private static function wordpress_robots_body(): string {
        $public = (bool) get_option('blog_public');
        $output = "User-agent: *\n";

        if (!$public) {
            $output .= "Disallow: /\n";
        } else {
            $site_url = wp_parse_url(site_url());
            $path     = !empty($site_url['path']) ? $site_url['path'] : '';
            $output  .= "Disallow: {$path}/wp-admin/\n";
            $output  .= "Allow: {$path}/wp-admin/admin-ajax.php\n";
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own robots.txt filter, run as do_robots() runs it.
        return (string) apply_filters('robots_txt', $output, $public);
    }

    /**
     * Meta query clause for "this item's own robots setting is on".
     *
     * The editor stores 1 or 0. Importers and abilities have written other
     * truthy spellings, so anything but an empty or false value counts.
     *
     * @return array<string, mixed>
     */
    private static function override_on_clause(): array {
        return [
            'key'     => '_thinkrank_robots_meta_enabled',
            'value'   => ['', '0', 'false'],
            'compare' => 'NOT IN',
        ];
    }

    /**
     * The posts, terms and listings to check.
     *
     * Each entry carries a callable for its noindex verdict, so the verdict is
     * read only for URLs robots.txt actually blocks.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function candidates(): \Generator {
        $seen = [];

        // The blog listing has no object of its own. On a site that shows its
        // latest posts it is the home page.
        if ('page' !== get_option('show_on_front')) {
            yield [
                'kind'      => 'home',
                'id'        => 0,
                'title'     => __('Home page', 'thinkrank'),
                'url'       => home_url('/'),
                'edit_url'  => '',
                'noindexed' => static fn(): bool => Indexability::is_blog_index_noindexed(),
            ];
        }

        $post_types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));

        if (!empty($post_types)) {
            $post_ids = get_posts([
                'post_type'        => $post_types,
                'post_status'      => 'publish',
                'numberposts'      => self::OVERRIDE_LIMIT,
                'fields'           => 'ids',
                'no_found_rows'    => true,
                'suppress_filters' => true,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- capped at OVERRIDE_LIMIT, admin screen only.
                'meta_query'       => [self::override_on_clause()],
            ]);

            // WooCommerce's cart, checkout and account pages are served
            // noindex, and ThinkRank's default robots.txt disallows them, so
            // they are checked even when the sample below misses them (#1841).
            $woocommerce_ids = Indexability::woocommerce_noindex_page_ids();
            if (!empty($woocommerce_ids)) {
                $post_ids = array_merge($post_ids, get_posts([
                    'post_type'        => 'page',
                    'post_status'      => 'publish',
                    'post__in'         => $woocommerce_ids,
                    'numberposts'      => count($woocommerce_ids),
                    'fields'           => 'ids',
                    'no_found_rows'    => true,
                    'suppress_filters' => true,
                ]));
            }

            foreach ($post_types as $post_type) {
                $post_ids = array_merge($post_ids, get_posts([
                    'post_type'        => $post_type,
                    'post_status'      => 'publish',
                    'numberposts'      => self::SAMPLE_PER_TYPE,
                    'fields'           => 'ids',
                    'no_found_rows'    => true,
                    'suppress_filters' => true,
                ]));
            }

            foreach ($post_ids as $post_id) {
                $post_id = (int) $post_id;
                if (isset($seen['post:' . $post_id])) {
                    continue;
                }
                $seen['post:' . $post_id] = true;

                $post = get_post($post_id);
                if (!$post instanceof \WP_Post) {
                    continue;
                }

                $url = get_permalink($post);
                if (!is_string($url) || '' === $url) {
                    continue;
                }

                yield [
                    'kind'      => 'post',
                    'id'        => $post_id,
                    'title'     => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
                    'url'       => $url,
                    'edit_url'  => (string) get_edit_post_link($post_id, 'raw'),
                    'noindexed' => static fn(): bool => Indexability::is_post_noindexed($post),
                ];
            }
        }

        $taxonomies = array_values(get_taxonomies(['public' => true]));

        if (!empty($taxonomies)) {
            $term_sets = [
                get_terms([
                    'taxonomy'   => $taxonomies,
                    'hide_empty' => false,
                    'number'     => self::OVERRIDE_LIMIT,
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- capped at OVERRIDE_LIMIT, admin screen only.
                    'meta_query' => [self::override_on_clause()],
                ]),
            ];

            foreach ($taxonomies as $taxonomy) {
                $term_sets[] = get_terms([
                    'taxonomy'   => $taxonomy,
                    'hide_empty' => true,
                    'number'     => self::SAMPLE_PER_TYPE,
                    'orderby'    => 'count',
                    'order'      => 'DESC',
                ]);
            }

            foreach ($term_sets as $terms) {
                if (!is_array($terms)) {
                    continue;
                }

                foreach ($terms as $term) {
                    if (!$term instanceof \WP_Term || isset($seen['term:' . $term->term_id])) {
                        continue;
                    }
                    $seen['term:' . $term->term_id] = true;

                    $url = get_term_link($term);
                    if (!is_string($url)) {
                        continue;
                    }

                    yield [
                        'kind'      => 'term',
                        'id'        => (int) $term->term_id,
                        'title'     => html_entity_decode($term->name, ENT_QUOTES, 'UTF-8'),
                        'url'       => $url,
                        'edit_url'  => (string) get_edit_term_link($term, $term->taxonomy),
                        'noindexed' => static fn(): bool => Indexability::is_term_noindexed($term),
                    ];
                }
            }
        }
    }
}
