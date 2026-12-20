<?php
/**
 * Site SEO Analyzer
 *
 * Runs a crawl-free, site-wide SEO audit: a registry of individual checks is
 * evaluated against the site's own configuration and a bounded sample of its
 * published content, then aggregated into one overall 0–100 score, a letter
 * grade, and per-category subtotals. Unlike the analytics-based "SEO health
 * score", this requires no Google connection — it works out of the box.
 *
 * The result is cached in a transient; callers force a fresh run to bust it.
 * Checks are registered through the `thinkrank_seo_analyzer_checks` filter so
 * Pro/add-ons can contribute more without touching this class.
 *
 * @package ThinkRank\SEO
 * @since 1.18.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * SEO Analyzer Class
 *
 * @since 1.18.0
 */
class SEO_Analyzer {

    /**
     * Transient key holding the last full analysis.
     */
    private const CACHE_KEY = 'thinkrank_site_seo_analysis';

    /**
     * How long a computed analysis stays cached (seconds).
     */
    private const CACHE_TTL = HOUR_IN_SECONDS;

    /**
     * Names ThinkRank's FAQ / How-To producers share across Elementor widgets,
     * Bricks elements and Beaver Builder modules.
     */
    private const ANSWER_FAQ_NAME   = 'thinkrank-faq';
    private const ANSWER_HOWTO_NAME = 'thinkrank-howto';

    /**
     * Setting keys that arm another producer's FAQPage in a stored builder
     * tree: Elementor's own accordions (classic and V4 atomic), Essential
     * Addons' Advanced Accordion and Bricks' Accordion / Nested Accordion
     * (`faqSchema`, #1762). Only a pre-filter for the site-wide query;
     * Schema_Graph decides whether the FAQPage is printed (#1607).
     */
    private const THIRD_PARTY_FAQ_MARKERS = ['"faq_schema"', 'eael_adv_accordion_faq_schema_show', '"faqSchema"'];

    /**
     * Element names page builders give their own accordion / FAQ widgets.
     *
     * Detection used to recognise ThinkRank's surfaces only, so an FAQ built
     * with the builder's own accordion was invisible — and the check then
     * advised adding FAQ content to a site that already had it (#686). Used
     * for the "is there Q&A content here?" question only; whether ThinkRank
     * *emits* schema for it is a separate question, still answered by
     * ThinkRank's own element names.
     *
     * @since 2.7.0
     * @var string[]
     */
    private const GENERIC_QA_ELEMENT_MARKERS = [
        'accordion',   // Elementor, Bricks, Beaver Builder, Breakdance, Oxygen
        'toggle',      // Elementor
        'faq',         // Widely used in third-party add-on element names
    ];

    /**
     * Builder meta keys that never describe the published page.
     *
     * `_fl_builder_draft` holds Beaver Builder changes that were never
     * published, so a FAQ that exists only there is not on the page (#945).
     *
     * @since 2.14.2
     * @var string[]
     */
    private const UNPUBLISHED_BUILDER_META_KEYS = ['_fl_builder_draft'];

    /**
     * Builder layouts that only count while their builder renders the post.
     *
     * Elementor and Beaver Builder both keep their stored layout after the
     * author switches the page back to the block editor, so the layout alone
     * does not mean the builder renders it. Each key maps to the builder's own
     * flag and the value that means "on": Elementor's `_elementor_edit_mode`
     * is `builder`, Beaver's `_fl_builder_enabled` is any non-empty value
     * (null here). The same tests as FAQ_Content::builder() (#945).
     *
     * @since 2.14.2
     * @var array<string,array{0:string,1:string|null}>
     */
    private const FLAGGED_BUILDER_LAYOUTS = [
        '_elementor_data'  => ['_elementor_edit_mode', 'builder'],
        '_fl_builder_data' => ['_fl_builder_enabled', null],
    ];

    // Check result statuses.
    public const PASSED  = 'passed';
    public const WARNING = 'warning';
    public const FAILED  = 'failed';

    /**
     * A check that does not apply to this site, such as one about a feature
     * the site switched off. Listed with the other checks but not scored: its
     * weight is left out of the overall and category scores, and it is not
     * counted as passed, warning or failed (#1288).
     *
     * @since 2.18.1
     */
    public const NOT_APPLICABLE = 'not_applicable';

    /**
     * Option holding the checks a site owner chose not to count (#1289).
     *
     * A map of check id to `['reason' => string, 'ignored_at' => string]`.
     * An ignored check still runs and is still listed with its real status,
     * but like a not-applicable one it is left out of every score and count.
     *
     * @since 2.21.2
     */
    public const IGNORED_OPTION = 'thinkrank_analyzer_ignored_checks';

    /**
     * Longest reason kept for an ignored check, in characters.
     *
     * @since 2.21.2
     */
    private const IGNORE_REASON_MAX = 200;

    /**
     * Human-readable labels for each category id.
     *
     * @return array<string,string>
     */
    private function get_category_labels(): array {
        return [
            'basic'       => __('Basic SEO', 'thinkrank'),
            'advanced'    => __('Advanced SEO', 'thinkrank'),
            'content'     => __('Content', 'thinkrank'),
            'performance' => __('Performance & Technical', 'thinkrank'),
            'security'    => __('Security', 'thinkrank'),
            // Generative/answer engine optimization. Spelled out because the
            // acronym alone reads as geography, and ucfirst()'d "Geo" — what a
            // filter-registered category falls back to — reads as nothing.
            'geo'         => __('AI Search (GEO)', 'thinkrank'),
        ];
    }

    /**
     * WordPress options whose value the analyzer reports on directly.
     *
     * @since 2.2.0
     * @var string[]
     */
    private const WATCHED_OPTIONS = [
        'blog_public',
        'permalink_structure',
        'blogname',
        'blogdescription',
        // The published llms.txt document. Publishing or clearing it flips a
        // GEO check, and it is written as an option rather than through the
        // settings manager, so the settings-saved hook never sees it.
        'thinkrank_llms_txt_content',
        // The checks left out of the score (#1289). set_ignored() re-scores
        // the cached run itself; this covers any other writer.
        self::IGNORED_OPTION,
    ];

    /**
     * Register cache invalidation.
     *
     * The analysis is cached for an hour, and until now only the image alt-text
     * bulk writer ever busted it — so changing any other setting the audit
     * reports on left the screen confidently wrong for up to 60 minutes. The
     * audit's whole job is to describe the site's current configuration, so it
     * invalidates on every write it could possibly be reading.
     *
     * @since 2.2.0
     * @return void
     */
    public function init(): void {
        foreach (self::WATCHED_OPTIONS as $option) {
            add_action("update_option_{$option}", [$this, 'flush_cache']);
            add_action("add_option_{$option}", [$this, 'flush_cache']);
        }

        // Any ThinkRank settings category can feed a check (sitemap, schema,
        // image SEO today; more later). Flushing on all of them is cheaper than
        // a list that silently rots as checks are added.
        add_action('thinkrank_seo_settings_saved', [$this, 'flush_cache']);
    }

    /**
     * Return the cached analysis, computing (and caching) it when missing or
     * when a fresh run is forced.
     *
     * @param bool $force When true, ignore and overwrite the cached result.
     * @return array The analysis payload (see analyze()).
     */
    public function run(bool $force = false): array {
        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['overall_score'])) {
                return $cached;
            }
        }

        // A forced run is asked to look again, so the head tag check fetches
        // the pages again rather than answering from its own hour of cache.
        if ($force) {
            Duplicate_Tags\Duplicate_Tag_Detector::flush_cache();
        }

        // A forced run is the user asking for a fresh answer, usually after
        // fixing something, so it re-reads the rendered pages too. The stored
        // sample outlives the analysis on purpose (Page_Sampler::CACHE_TTL),
        // and reading it here kept reporting markup that had already been
        // fixed. The refetch also replaces the stored sample, so ordinary runs
        // afterwards see the same pages.
        $this->fresh_agent_sample = $force;
        if ($force) {
            $this->agent_sample = null;
        }

        // The checks run unlocked: a full audit is slow, and its results do
        // not depend on which checks are ignored. Scoring and caching do, so
        // they run under the ignored-check lock with the committed map, as
        // set_ignored() does. Otherwise a run that read the map before an
        // ignore landed would cache an analysis that counts the check again
        // (re-review on #1591).
        try {
            $checks = $this->run_checks();
        } finally {
            $this->fresh_agent_sample = false;
        }

        return \ThinkRank\Core\Shared_State::locked(
            'option|' . self::IGNORED_OPTION,
            function (bool $locked) use ($checks): array {
                $ignored = $locked
                    ? self::normalize_ignored(\ThinkRank\Core\Shared_State::fresh_option(self::IGNORED_OPTION, []))
                    : $this->get_ignored();

                $result = $this->complete($checks, $ignored);
                set_transient(self::CACHE_KEY, $result, self::CACHE_TTL);

                return $result;
            }
        );
    }

    /**
     * Run only the named checks, now, without touching the cached analysis.
     *
     * For callers that need the current answer to a few cheap setting checks
     * (SEO Goals' section checklists) without running or replacing the whole
     * audit. Results have the same shape as an analysis' `checks`.
     *
     * @since 2.22.0
     *
     * @param string[] $ids Check ids.
     * @return array<int, array<string, mixed>> Check results, in definition order.
     */
    public function recheck(array $ids): array {
        $ids = array_values(array_filter(array_map('strval', $ids)));
        if ([] === $ids) {
            return [];
        }

        return $this->run_checks($ids);
    }

    /**
     * Clear the cached analysis so the next run() recomputes.
     *
     * @return void
     */
    public function flush_cache(): void {
        delete_transient(self::CACHE_KEY);
    }

    /**
     * Run every registered check and aggregate the results.
     *
     * @return array {
     *     @type int    $overall_score Weighted 0–100 site score.
     *     @type string $grade         Letter grade A–F.
     *     @type array  $summary       passed/warning/failed/total counts of the
     *                                 scored checks; not_applicable counts the
     *                                 checks listed without a score, and is
     *                                 present only when there are any. A
     *                                 category carries the same key the same way.
     *     @type array  $categories    Per-category subtotal + its checks.
     *     @type array  $checks        Flat list of every check result.
     *     @type string $generated_at  ISO-8601 UTC timestamp.
     * }
     */
    public function analyze(): array {
        return $this->complete($this->run_checks());
    }

    /**
     * Score a set of check results and announce the completed run.
     *
     * @since 2.21.2
     * @param array<int,array>                                            $checks  Normalized check results.
     * @param array<string,array{reason:string,ignored_at:string}>|null $ignored The ignored map to score with; null reads the option.
     * @return array The analysis payload (see analyze()).
     */
    private function complete(array $checks, ?array $ignored = null): array {
        $result = $this->score($checks, $ignored);

        /**
         * Fires after a site audit has been computed.
         *
         * Every path that produces a fresh analysis passes through here — the
         * REST run route, the one-click fixer's re-run, and a cold cache — so a
         * listener sees every run exactly once and never sees a cache hit.
         * ThinkRank Pro uses this to persist a dated snapshot for the score
         * trend and the run comparison.
         *
         * The payload is the analysis as returned to the caller; a listener
         * must treat it as read-only.
         *
         * @since 2.5.0
         *
         * @param array $result The completed analysis (see the return docblock).
         */
        do_action('thinkrank_seo_analysis_completed', $result);

        return $result;
    }

    /**
     * Aggregate check results into the scored analysis payload.
     *
     * Kept apart from running the checks so that ignoring or including a
     * check can re-score the last run without running every check again, and
     * without recording a new run (#1289).
     *
     * @since 2.21.2
     * @param array<int,array> $checks Normalized check results.
     * @param array<string,array{reason:string,ignored_at:string}>|null $ignored The ignored map to score with; null reads the option.
     * @return array The analysis payload (see analyze()).
     */
    private function score(array $checks, ?array $ignored = null): array {
        $category_labels = $this->get_category_labels();
        $ignored_map     = $ignored ?? $this->get_ignored();

        $fraction = [
            self::PASSED  => 1.0,
            self::WARNING => 0.5,
            self::FAILED  => 0.0,
        ];

        $total_weight = 0.0;
        $earned       = 0.0;
        $summary      = [self::PASSED => 0, self::WARNING => 0, self::FAILED => 0, 'total' => 0];
        $categories   = [];

        foreach ($checks as &$check) {
            // Re-derived on every scoring, so a cached run re-scored after a
            // check was included again carries no stale flag.
            unset($check['ignored'], $check['ignore_reason']);

            $status  = $check['status'];
            $ignored = isset($ignored_map[$check['id']]);
            if ($ignored) {
                $check['ignored']       = true;
                $check['ignore_reason'] = $ignored_map[$check['id']]['reason'];
            }

            $scored = self::NOT_APPLICABLE !== $status && !$ignored;
            // A check that does not apply, or that the site owner chose not to
            // count, is shown, never scored: it neither earns nor costs
            // anything, in the overall score or its category. It is counted
            // under its own key, not as passed, warning or failed.
            $weight = $scored ? (float) $check['weight'] : 0.0;
            $frac   = $fraction[$status] ?? 0.0;
            $bucket = $ignored ? 'ignored' : $status;

            $total_weight += $weight;
            $earned       += $weight * $frac;

            $summary[$bucket] = ($summary[$bucket] ?? 0) + 1;
            if ($scored) {
                $summary['total']++;
            }

            $cat = $check['category'];
            if (!isset($categories[$cat])) {
                $categories[$cat] = [
                    'id'     => $cat,
                    'label'  => $category_labels[$cat] ?? ucfirst($cat),
                    'score'  => 0,
                    'weight' => 0.0,
                    'earned' => 0.0,
                    self::PASSED  => 0,
                    self::WARNING => 0,
                    self::FAILED  => 0,
                    'checks' => [],
                ];
            }
            $categories[$cat]['weight']  += $weight;
            $categories[$cat]['earned']  += $weight * $frac;
            $categories[$cat][$bucket]    = ($categories[$cat][$bucket] ?? 0) + 1;
            $categories[$cat]['checks'][] = $check;
        }
        unset($check);

        // Finalize per-category scores and drop the internal accumulators.
        foreach ($categories as $cat => &$data) {
            $data['score'] = $data['weight'] > 0
                ? (int) round(($data['earned'] / $data['weight']) * 100)
                : 0;
            unset($data['weight'], $data['earned']);
        }
        unset($data);

        $overall = $total_weight > 0 ? (int) round(($earned / $total_weight) * 100) : 0;

        return [
            'overall_score' => $overall,
            'grade'         => $this->score_to_grade($overall),
            'summary'       => $summary,
            'categories'    => array_values($categories),
            'checks'        => $checks,
            'generated_at'  => gmdate('c'),
        ];
    }

    /**
     * The checks the site owner chose not to count, by id.
     *
     * @since 2.21.2
     * @return array<string,array{reason:string,ignored_at:string}>
     */
    public function get_ignored(): array {
        return self::normalize_ignored(get_option(self::IGNORED_OPTION, []));
    }

    /**
     * A stored ignored-check map, with unusable rows dropped.
     *
     * @since 2.21.2
     * @param mixed $stored The option's value.
     * @return array<string,array{reason:string,ignored_at:string}>
     */
    private static function normalize_ignored($stored): array {
        if (!is_array($stored)) {
            return [];
        }

        $out = [];
        foreach ($stored as $id => $entry) {
            $id = sanitize_key((string) $id);
            if ('' === $id) {
                continue;
            }
            $entry    = is_array($entry) ? $entry : [];
            $out[$id] = [
                'reason'     => (string) ($entry['reason'] ?? ''),
                'ignored_at' => (string) ($entry['ignored_at'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Ids of every registered check, in registry order.
     *
     * @since 2.21.2
     * @return string[]
     */
    public function get_check_ids(): array {
        $ids = [];
        foreach ($this->get_check_definitions() as $def) {
            $id = is_array($def) ? (string) ($def['id'] ?? '') : '';
            if ('' !== $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Ignore a check, or count it again, and return the re-scored analysis.
     *
     * The last run is re-scored rather than re-run: the checks' results have
     * not changed, only which of them count, so running every check again
     * would cost a full audit and record a run in ThinkRank Pro's history for
     * what is a scoring choice. With no cached run, a fresh one is computed.
     *
     * @since 2.21.2
     * @param string $check_id A registered check id.
     * @param bool   $ignore   True to leave the check out of the score, false to count it again.
     * @param string $reason   Optional note on why it does not apply.
     * @return array The analysis payload (see analyze()).
     * @throws \InvalidArgumentException When the check id is not registered.
     */
    public function set_ignored(string $check_id, bool $ignore, string $reason = ''): array {
        $check_id = sanitize_key($check_id);
        if (!in_array($check_id, $this->get_check_ids(), true)) {
            throw new \InvalidArgumentException(
                esc_html__('That check does not exist.', 'thinkrank')
            );
        }

        $reason = trim(sanitize_text_field($reason));
        $reason = function_exists('mb_substr')
            ? mb_substr($reason, 0, self::IGNORE_REASON_MAX)
            : substr($reason, 0, self::IGNORE_REASON_MAX);

        // One check changes, starting from the committed map, so two admins
        // ignoring different checks at once both keep theirs. The re-score
        // runs under the same lock, so the cached analysis is always built
        // from the map that is now stored rather than from one a concurrent
        // request has since replaced (review on #1591).
        return \ThinkRank\Core\Shared_State::locked(
            'option|' . self::IGNORED_OPTION,
            function (bool $locked) use ($check_id, $ignore, $reason): array {
                // Read before the option write: the write flushes the cache.
                // Fresh, so a run cached by another request since this one
                // started is the one re-scored.
                $cached = \ThinkRank\Core\Shared_State::read_transient(self::CACHE_KEY, $locked);

                $stored = \ThinkRank\Core\Shared_State::update_option(
                    self::IGNORED_OPTION,
                    static function ($current) use ($check_id, $ignore, $reason) {
                        $ignored = self::normalize_ignored($current);
                        if ($ignore) {
                            $ignored[$check_id] = [
                                'reason'     => $reason,
                                'ignored_at' => gmdate('c'),
                            ];
                        } else {
                            unset($ignored[$check_id]);
                        }

                        return $ignored ?: \ThinkRank\Core\Shared_State::DELETE;
                    },
                    false,
                    []
                );

                if (!is_array($cached) || !isset($cached['overall_score']) || !is_array($cached['checks'] ?? null)) {
                    return $this->run(true);
                }

                $result                 = $this->score($cached['checks'], self::normalize_ignored($stored));
                $result['generated_at'] = (string) ($cached['generated_at'] ?? $result['generated_at']);
                set_transient(self::CACHE_KEY, $result, self::CACHE_TTL);

                return $result;
            }
        );
    }

    /**
     * Map a 0–100 score to a letter grade.
     *
     * @param int $score The overall score.
     * @return string Letter grade.
     */
    private function score_to_grade(int $score): string {
        if ($score >= 90) {
            return 'A';
        }
        if ($score >= 80) {
            return 'B';
        }
        if ($score >= 70) {
            return 'C';
        }
        if ($score >= 60) {
            return 'D';
        }
        return 'F';
    }

    /**
     * Evaluate every registered check, normalizing each result.
     *
     * A check whose callback throws or returns a malformed value is skipped so
     * one broken check can't take down the whole analysis.
     *
     * @return array<int,array> Normalized check results.
     */
    private function run_checks(?array $only = null): array {
        $results = [];

        foreach ($this->get_check_definitions() as $def) {
            if (empty($def['callback']) || !is_callable($def['callback'])) {
                continue;
            }
            if (null !== $only && !in_array((string) ($def['id'] ?? ''), $only, true)) {
                continue;
            }

            try {
                $outcome = call_user_func($def['callback']);
            } catch (\Throwable $e) {
                continue;
            }

            if (!is_array($outcome) || empty($outcome['status'])) {
                continue;
            }

            $id     = (string) ($def['id'] ?? '');
            $status = (string) $outcome['status'];

            // Only offer a fix on a finding that still needs one — a passing
            // check with a Fix button reads as "did this even work?". A check
            // can also withhold its fix by returning can_auto_fix false, when
            // what it found is something the registered fix cannot change
            // (#1204, and a Googlebot block the AI crawler fix must not touch,
            // #914). It can only withhold one, never offer one that has no
            // fixer.
            $fixable = self::PASSED !== $status
                && self::NOT_APPLICABLE !== $status
                && SEO_Analyzer_Fixer::can_fix($id)
                && false !== ($outcome['can_auto_fix'] ?? true);
            $fix     = $fixable ? (SEO_Analyzer_Fixer::fixable()[$id] ?? []) : [];

            // The list can be capped below the number of items the finding is
            // about, so the total travels with it.
            $affected = $this->normalize_affected_posts($outcome['affected_posts'] ?? []);

            $results[] = [
                'id'           => $id,
                'category'     => (string) ($def['category'] ?? 'basic'),
                'weight'       => isset($def['weight']) ? (float) $def['weight'] : 1.0,
                'label'        => (string) ($outcome['label'] ?? $def['label'] ?? ''),
                'status'       => $status,
                'message'      => (string) ($outcome['message'] ?? ''),
                'how_to_fix'   => (string) ($outcome['how_to_fix'] ?? ''),
                'value'        => $outcome['value'] ?? null,
                'affected_posts' => $affected,
                'affected_total' => max(count($affected), absint($outcome['affected_total'] ?? 0)),
                'can_auto_fix' => $fixable,
                'fix_label'    => (string) ($fix['label'] ?? ''),
                'fix_warning'  => (string) ($fix['warning'] ?? ''),
                // Whether the fix can be put back through an existing write,
                // shown beside the warning so a person sees it before agreeing.
                'fix_undoable' => !empty($fix['undo']),
            ];
        }

        return $results;
    }

    /**
     * Reduce a check's list of posts to fix to a known, escaped shape.
     *
     * The list reaches the audit UI as links, and a check registered through
     * `thinkrank_seo_analyzer_checks` can put anything in it, so every entry is
     * rebuilt here rather than passed through.
     *
     * @since 2.6.0
     * @param mixed $posts Raw `affected_posts` from a check result.
     * @return array<int,array{id: int, title: string, type: string, edit_url: string, url: string}>
     */
    private function normalize_affected_posts($posts): array {
        if (!is_array($posts)) {
            return [];
        }

        $out = [];

        foreach ($posts as $post) {
            if (!is_array($post)) {
                continue;
            }

            // A finding is usually about a post, and an entry with neither an
            // id nor a URL names nothing. The rendered-page checks are the
            // exception: a sampled URL can have no post behind it — the front
            // page of a site with no static home page is the common case — and
            // dropping it would hide the one page most likely to carry a
            // broken header (#769).
            if (empty($post['id']) && empty($post['url'])) {
                continue;
            }

            $out[] = [
                'id'       => absint($post['id']),
                'title'    => sanitize_text_field((string) ($post['title'] ?? '')),
                'type'     => sanitize_text_field((string) ($post['type'] ?? '')),
                'edit_url' => esc_url_raw((string) ($post['edit_url'] ?? '')),
                'url'      => esc_url_raw((string) ($post['url'] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * The registry of checks: id, category, weight, and the callback that
     * evaluates it. Filterable so Pro/add-ons can register additional checks.
     *
     * @return array<int,array>
     */
    private function get_check_definitions(): array {
        $definitions = [
            // Basic SEO
            ['id' => 'site_title', 'category' => 'basic', 'weight' => 2, 'callback' => [$this, 'check_site_title']],
            ['id' => 'tagline', 'category' => 'basic', 'weight' => 1, 'callback' => [$this, 'check_tagline']],
            ['id' => 'search_visibility', 'category' => 'basic', 'weight' => 3, 'callback' => [$this, 'check_search_visibility']],
            ['id' => 'permalinks', 'category' => 'basic', 'weight' => 2, 'callback' => [$this, 'check_permalinks']],

            // Advanced SEO
            ['id' => 'xml_sitemap', 'category' => 'advanced', 'weight' => 2, 'callback' => [$this, 'check_sitemap']],
            ['id' => 'schema', 'category' => 'advanced', 'weight' => 2, 'callback' => [$this, 'check_schema']],
            ['id' => 'duplicate_head_tags', 'category' => 'advanced', 'weight' => 1.5, 'callback' => [$this, 'check_duplicate_head_tags']],

            // Content (bounded sample of published content)
            ['id' => 'meta_descriptions', 'category' => 'content', 'weight' => 2, 'callback' => [$this, 'check_meta_descriptions']],
            ['id' => 'image_alt_text', 'category' => 'content', 'weight' => 2, 'callback' => [$this, 'check_image_alt_text']],

            // Performance & Technical
            ['id' => 'php_version', 'category' => 'performance', 'weight' => 1, 'callback' => [$this, 'check_php_version']],
            ['id' => 'object_cache', 'category' => 'performance', 'weight' => 1, 'callback' => [$this, 'check_object_cache']],

            // Security
            ['id' => 'https', 'category' => 'security', 'weight' => 3, 'callback' => [$this, 'check_https']],
            ['id' => 'file_editing', 'category' => 'security', 'weight' => 2, 'callback' => [$this, 'check_file_editing']],
            ['id' => 'debug_display', 'category' => 'security', 'weight' => 1, 'callback' => [$this, 'check_debug_display']],

            // GEO / AEO — AI answer-engine readiness. The three configuration
            // checks carry the weight of a normal check; the five sampled
            // content ones are half that, so the category as a whole sits
            // beside the existing ones rather than dominating the score.
            ['id' => 'ai_crawler_access', 'category' => 'geo', 'weight' => 1.5, 'callback' => [$this, 'check_ai_crawler_access']],
            ['id' => 'llms_txt', 'category' => 'geo', 'weight' => 1.5, 'callback' => [$this, 'check_llms_txt']],
            ['id' => 'answer_ready_schema', 'category' => 'geo', 'weight' => 1.5, 'callback' => [$this, 'check_answer_ready_schema']],
            ['id' => 'direct_answer', 'category' => 'geo', 'weight' => 0.5, 'callback' => [$this, 'check_direct_answer']],
            ['id' => 'question_headings', 'category' => 'geo', 'weight' => 0.5, 'callback' => [$this, 'check_question_headings']],
            ['id' => 'structured_content', 'category' => 'geo', 'weight' => 0.5, 'callback' => [$this, 'check_structured_content']],
            ['id' => 'content_depth', 'category' => 'geo', 'weight' => 0.5, 'callback' => [$this, 'check_content_depth']],
            ['id' => 'content_freshness', 'category' => 'geo', 'weight' => 0.5, 'callback' => [$this, 'check_content_freshness']],

            // Agentic browsing. These two read RENDERED pages rather than
            // stored content, because the markup they are about — an icon
            // link, a sprite button, an image link with a blank alt — exists
            // only after the page renders, and on a builder site post_content
            // is empty (#769). Both return nothing at all when no page could
            // be fetched, which run_checks() treats as "not asked" rather than
            // as a failure: a host that blocks loopback requests has a hosting
            // limitation, not an SEO problem.
            ['id' => 'agent_element_names', 'category' => 'geo', 'weight' => 0.5, 'callback' => [$this, 'check_agent_element_names']],
            ['id' => 'agent_hidden_interactive', 'category' => 'geo', 'weight' => 0.5, 'callback' => [$this, 'check_agent_hidden_interactive']],
        ];

        /**
         * Filter the Site SEO Analyzer check registry.
         *
         * Each entry is an array with keys: id, category (basic|advanced|
         * content|performance|security|geo), weight (float), and callback (callable
         * returning ['status' => passed|warning|failed, 'label', 'message',
         * 'how_to_fix'], plus optionally 'can_auto_fix' => false to withhold
         * a registered fix that cannot change what the check found).
         *
         * @since 1.18.0
         *
         * @param array       $definitions Registered checks.
         * @param SEO_Analyzer $analyzer   The analyzer instance.
         */
        $definitions = apply_filters('thinkrank_seo_analyzer_checks', $definitions, $this);

        return is_array($definitions) ? $definitions : [];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Basic SEO checks
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The site must have a name/title configured.
     *
     * @return array
     */
    public function check_site_title(): array {
        $title = trim((string) get_bloginfo('name'));

        if ($title === '') {
            return [
                'label'      => __('Site title is set', 'thinkrank'),
                'status'     => self::FAILED,
                'message'    => __('Your site has no title. Search engines and browsers use it as your brand name.', 'thinkrank'),
                'how_to_fix' => __('Set a site title under Settings → General → Site Title.', 'thinkrank'),
            ];
        }

        return [
            'label'   => __('Site title is set', 'thinkrank'),
            'status'  => self::PASSED,
            'message' => __('Your site title is configured.', 'thinkrank'),
            'value'   => $title,
        ];
    }

    /**
     * The tagline should be set and not left at the WordPress default.
     *
     * @return array
     */
    public function check_tagline(): array {
        $tagline = trim((string) get_bloginfo('description'));

        $is_default = $this->is_default_tagline($tagline);

        if ($tagline === '' || $is_default) {
            return [
                'label'      => __('Tagline is customized', 'thinkrank'),
                'status'     => self::WARNING,
                'message'    => __('Your tagline is blank or still the WordPress default. Search engines may use it as your homepage description.', 'thinkrank'),
                'how_to_fix' => __('Write a descriptive tagline under Settings → General → Tagline.', 'thinkrank'),
            ];
        }

        return [
            'label'   => __('Tagline is customized', 'thinkrank'),
            'status'  => self::PASSED,
            'message' => __('Your tagline is set and ready to describe your site.', 'thinkrank'),
            'value'   => $tagline,
        ];
    }

    /**
     * Whether a tagline is still WordPress' shipped default.
     *
     * The installer writes the TRANSLATED default into blogdescription, so an
     * English-only literal silently passed an untouched tagline on every
     * non-English install. The string lives in core's `admin-{locale}.mo`,
     * which a REST request (how this analyzer runs) does not load — so the
     * catalogue is loaded on demand for the comparison when the site is not
     * running in English.
     *
     * @since 2.2.0
     * @param string $tagline Trimmed tagline.
     * @return bool
     */
    private function is_default_tagline(string $tagline): bool {
        $candidates = ['Just another WordPress site'];

        $locale = get_locale();
        if ('en_US' !== $locale) {
            // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch,WordPress.WP.I18n.LowLevelTranslationFunction -- core's own string in the `default` domain, read at runtime.
            $translated = translate('Just another WordPress site', 'default');

            if ($translated === 'Just another WordPress site') {
                // Not in the loaded catalogue — pull in the admin one, which is
                // where core ships this string, then ask again.
                $mofile = WP_LANG_DIR . '/admin-' . $locale . '.mo';
                if (is_readable($mofile)) {
                    load_textdomain('default', $mofile, $locale);
                    // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch,WordPress.WP.I18n.LowLevelTranslationFunction -- as above.
                    $translated = translate('Just another WordPress site', 'default');
                }
            }

            $candidates[] = $translated;
        }

        foreach ($candidates as $candidate) {
            if (strtolower($tagline) === strtolower($candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Search engines must be allowed to crawl and index the site.
     *
     * Three separate things can take a site out of search, and checking only
     * the first of them passed this check while ThinkRank was serving a full
     * `Disallow: /` (#967):
     *
     *  - WordPress's "Discourage search engines" (Settings → Reading).
     *  - ThinkRank's own Allow Search Engines switch, which renders a full
     *    block whenever robots.txt management is on.
     *  - The robots.txt actually served: a physical file in the web root or a
     *    custom robots.txt body that disallows the whole site for every
     *    crawler, Googlebot or Bingbot.
     *  - ThinkRank's own site-wide robots meta default, which prints
     *    `noindex` on every page that does not override it (#1566).
     *
     * @return array
     */
    public function check_search_visibility(): array {
        $label = __('Site is visible to search engines', 'thinkrank');
        $block = $this->search_engine_block();

        if (empty($block)) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('Your site allows search engines to index it.', 'thinkrank'),
            ];
        }

        $agents = implode(', ', $block['agents']);

        switch ($block['source']) {
            case 'blog_public':
                $message    = __('Your site is telling search engines not to index it, so it will not appear in search results.', 'thinkrank');
                $how_to_fix = __('Untick "Discourage search engines from indexing this site" under Settings → Reading.', 'thinkrank');
                break;

            case 'allow_search_engines':
                $message    = __('ThinkRank\'s Allow Search Engines setting is off, so your robots.txt blocks every crawler and your site will not appear in search results.', 'thinkrank');
                $how_to_fix = __('Turn on Allow Search Engines under Essential SEO → Crawling and AI Indexing → Robots.txt.', 'thinkrank');
                break;

            case 'file':
                if (!empty($block['thinkrank_file'])) {
                    // ThinkRank wrote this file and manages it, so it is stale
                    // rather than hand-written: one rewrite from the current
                    // settings unblocks the site (#1202).
                    /* translators: %s: comma-separated crawler names. */
                    $message    = sprintf(__('The robots.txt file ThinkRank wrote in your site root is out of date and still blocks %s from the whole site, so your pages will not appear in search results.', 'thinkrank'), $agents);
                    $how_to_fix = __('Use Fix, or save the Robots.txt settings under Essential SEO → Crawling and AI Indexing → Robots.txt, to rewrite the file from your current settings.', 'thinkrank');
                    break;
                }

                /* translators: %s: comma-separated crawler names. */
                $message    = sprintf(__('The robots.txt file in your site root blocks %s from the whole site, so your pages will not appear in search results.', 'thinkrank'), $agents);
                $how_to_fix = __('Edit or remove the robots.txt file in your site root. Your web server serves that file directly, so ThinkRank\'s robots.txt settings do not apply while it is there.', 'thinkrank');
                break;

            case 'robots_meta':
                $message    = __('ThinkRank\'s site-wide robots meta default is set to No Index, so your pages tell search engines not to index them and will not appear in search results.', 'thinkrank');
                $how_to_fix = __('Tick Index (and untick No Index) under Essential SEO → Crawling and AI Indexing → Global Robot Meta, then save.', 'thinkrank');
                break;

            default:
                /* translators: %s: comma-separated crawler names. */
                $message    = sprintf(__('Your custom robots.txt content blocks %s from the whole site, so your pages will not appear in search results.', 'thinkrank'), $agents);
                $how_to_fix = __('Remove the "Disallow: /" rule from your robots.txt content under Essential SEO → Crawling and AI Indexing → Robots.txt.', 'thinkrank');
                break;
        }

        return [
            'label'        => $label,
            'status'       => self::FAILED,
            'message'      => $message,
            'how_to_fix'   => $how_to_fix,
            'value'        => $block['source'],
            'can_auto_fix' => self::search_block_is_fixable($block),
        ];
    }

    /**
     * Whether the search visibility fix can lift this block.
     *
     * The fix turns on blog_public and the Allow Search Engines switch, and
     * rewrites a physical robots.txt only when ThinkRank wrote it under
     * robots management. A custom robots.txt body, a generated block from
     * elsewhere, or a hand-written file is left as it is, so offering Fix
     * for those only led to "This makes your site visible to search
     * engines" followed by an error (#1204).
     *
     * @since 2.17.0
     * @param array $block Output of search_engine_block().
     * @return bool
     */
    public static function search_block_is_fixable(array $block): bool {
        // The fix refuses to run outside production (#1351); offering it
        // there would only lead to that refusal.
        if (!SEO_Analyzer_Fixer::search_visibility_fix_allowed()) {
            return false;
        }

        switch ((string) ($block['source'] ?? '')) {
            case 'blog_public':
            case 'allow_search_engines':
                return true;

            case 'file':
                return !empty($block['thinkrank_file']);

            // A site-wide noindex is a deliberate setting more often than
            // a stale one (a site kept out of search while it is built), and
            // the fix only lifts the switches that exist to hide a whole
            // site. It is reported with where to change it instead (#1566).
            case 'robots_meta':
            default:
                return false;
        }
    }

    /**
     * What is keeping search engines out of the site, if anything.
     *
     * Ordered by what the site owner has to change: the WordPress setting
     * first (it also sends a noindex robots meta tag), then ThinkRank's switch,
     * then the robots.txt that is actually served, then ThinkRank's own
     * site-wide robots meta default (#1566). The served file is read
     * through get_effective_robots_txt() and parse_robots_disallow_all(), the
     * same pair the AI crawler check uses, so the two checks never disagree on
     * what a robots.txt says.
     *
     * Public so the one-click fix can ask again after changing the settings,
     * rather than reporting a success the served file contradicts.
     *
     * @since 2.17.0
     * @return array{source?: string, agents?: string[], thinkrank_file?: bool}
     *         Empty when search engines can crawl the site. Otherwise
     *         `source` is `blog_public`, `allow_search_engines`, `file`,
     *         `custom`, `generated` or `robots_meta`, and `agents` names the crawlers the
     *         served robots.txt shuts out. For `file`, `thinkrank_file` says
     *         whether ThinkRank wrote the file while it manages robots.txt
     *         and a sync from the current settings would lift the block. A
     *         ThinkRank file whose fresh render still blocks is reported as
     *         `custom` or `generated`, since the settings are the cause.
     */
    public function search_engine_block(): array {
        if (!get_option('blog_public')) {
            return ['source' => 'blog_public', 'agents' => []];
        }

        if (!class_exists('ThinkRank\\SEO\\Site_Identity_Manager')) {
            return self::robots_meta_block();
        }

        $manager  = new Site_Identity_Manager();
        $settings = $manager->get_settings('site');

        // The switch only shapes the output while ThinkRank manages robots.txt;
        // with management off WordPress serves its own default and the switch
        // does nothing, so failing on it would send the user to a dead control.
        // The same holds for a physical robots.txt someone wrote: the web server
        // serves it as it stands, so it is judged below on what it says. Only a
        // file ThinkRank wrote follows the switch.
        $switch_off = !empty($settings['enabled'] ?? true) && !empty($settings['robots_txt_enabled']) && empty($settings['allow_search_engines'] ?? true);

        if ($switch_off && (!file_exists(ABSPATH . 'robots.txt') || $manager->robots_file_written_by_thinkrank())) {
            return ['source' => 'allow_search_engines', 'agents' => []];
        }

        $effective = $manager->get_effective_robots_txt();
        $groups    = self::parse_robots_disallow_all((string) ($effective['content'] ?? ''));
        $agents    = $this->search_engines_blocked_by($groups);

        if (empty($agents)) {
            return self::robots_meta_block();
        }

        $source = (string) ($effective['source'] ?? 'custom');
        $block  = [
            'source' => $source,
            'agents' => $agents,
        ];

        if ('file' === $source) {
            $block['thinkrank_file'] = false;

            if (!empty($settings['robots_txt_enabled']) && $manager->robots_file_written_by_thinkrank()) {
                // ThinkRank wrote this file, but that alone does not make it
                // stale: every save under robots management writes the custom
                // body here too. Render what a rewrite would put in the file.
                // If that still blocks, the settings are the cause and the
                // block is reported as theirs, so the user is sent to the
                // robots.txt content rather than offered a rewrite that
                // changes nothing (#1247). If it does not, the file was
                // written while the switch was off and never rewritten (#1202).
                // With the switch off the render is the switch's own block,
                // which the fix lifts by turning the switch on, so it says
                // nothing about the custom body and the file stays fixable.
                $fresh_agents = [];
                if (!empty($settings['allow_search_engines'] ?? true)) {
                    $fresh        = self::parse_robots_disallow_all($manager->render_robots_txt_file());
                    $fresh_agents = $this->search_engines_blocked_by($fresh);
                }

                if (!empty($fresh_agents)) {
                    $custom = trim((string) ($settings['robots_txt_content'] ?? ''));

                    return [
                        'source' => '' === $custom ? 'generated' : 'custom',
                        'agents' => $fresh_agents,
                    ];
                }

                $block['thinkrank_file'] = true;
            }
        }

        return $block;
    }

    /**
     * The block ThinkRank's own site-wide robots meta default puts on the
     * site, if any.
     *
     * The default is the base every page's robots tag is built from
     * (SEO_Manager::get_robots_meta_content()), and only its `noindex` flag
     * decides between `noindex` and `index` there, so the same flag is read
     * here. With it on, every page that does not override it prints
     * `noindex` and the site drops out of search while robots.txt and the
     * WordPress setting both allow it, which this check passed (#1566).
     *
     * @since 2.21.1
     * @return array{source?: string, agents?: string[]} Empty when the default
     *         lets pages be indexed.
     */
    private static function robots_meta_block(): array {
        $settings = get_option('thinkrank_global_robot_meta_settings', []);

        if (is_array($settings) && !empty($settings['noindex'])) {
            return ['source' => 'robots_meta', 'agents' => []];
        }

        return [];
    }

    /**
     * The search crawlers a parsed robots.txt shuts out of the whole site.
     *
     * The wildcard group is reported on its own because it reaches every
     * search engine without a group of its own. Googlebot and Bingbot are
     * reported when a group naming them disallows everything; when they have
     * no group they fall under the wildcard, which is already reported.
     *
     * @since 2.17.0
     * @param array<string,bool> $groups Output of parse_robots_disallow_all().
     * @return string[] Crawler labels, empty when none is blocked.
     */
    private function search_engines_blocked_by(array $groups): array {
        $blocked = [];

        if (!empty($groups['*'])) {
            $blocked[] = __('every crawler (User-agent: *)', 'thinkrank');
        }

        foreach (['googlebot' => 'Googlebot', 'bingbot' => 'Bingbot'] as $token => $name) {
            if (!empty($groups[$token])) {
                $blocked[] = $name;
            }
        }

        return $blocked;
    }

    /**
     * Permalinks should be pretty (not the default plain ?p=123 structure).
     *
     * @return array
     */
    public function check_permalinks(): array {
        $structure = (string) get_option('permalink_structure');

        if ($structure === '') {
            return [
                'label'      => __('Search-friendly permalinks', 'thinkrank'),
                'status'     => self::WARNING,
                'message'    => __('Your site uses plain, numeric URLs (e.g. ?p=123). Descriptive URLs are easier for search engines and users.', 'thinkrank'),
                'how_to_fix' => __('Choose a pretty permalink structure (e.g. Post name) under Settings → Permalinks.', 'thinkrank'),
            ];
        }

        return [
            'label'   => __('Search-friendly permalinks', 'thinkrank'),
            'status'  => self::PASSED,
            'message' => __('Your permalinks are search-friendly.', 'thinkrank'),
            'value'   => $structure,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Advanced SEO checks
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The ThinkRank XML sitemap should be enabled.
     *
     * @return array
     */
    public function check_sitemap(): array {
        $enabled = true;
        try {
            $generator = new Sitemap_Generator();
            // 'site' is the stored context; 'global' is unsupported and
            // returns DEFAULTS (enabled=true), which made this check unable
            // to fail no matter what the user configured.
            $data      = $generator->get_output_data('site', null);
            $enabled   = !empty($data['enabled']);
        } catch (\Throwable $e) {
            // Fall back to "enabled" — the default state — on any lookup error.
            $enabled = true;
        }

        if (!$enabled) {
            // ThinkRank's sitemap being off is a choice, often so WordPress
            // core's (or another plugin's, through the same filter) takes
            // over. ThinkRank only switches core's off while its own is on,
            // so ask core whether it is serving one before calling the site
            // sitemap-less (#1290).
            $core_url = self::core_sitemap_url();
            if ('' !== $core_url) {
                return [
                    'label'   => __('XML sitemap is enabled', 'thinkrank'),
                    'status'  => self::PASSED,
                    'message' => sprintf(
                        /* translators: %s: URL of WordPress core's sitemap index. */
                        __('ThinkRank\'s XML sitemap is off, and WordPress core\'s sitemap is served at %s, so search engines still have one.', 'thinkrank'),
                        $core_url
                    ),
                ];
            }

            return [
                'label'      => __('XML sitemap is enabled', 'thinkrank'),
                'status'     => self::WARNING,
                'message'    => __('No XML sitemap is served. ThinkRank\'s sitemap is off and WordPress core\'s is not served either. Search engines rely on a sitemap to discover new pages quickly.', 'thinkrank'),
                'how_to_fix' => __('Enable the XML sitemap under Essential SEO → Crawling & AI Indexing → XML Sitemap.', 'thinkrank'),
            ];
        }

        return [
            'label'   => __('XML sitemap is enabled', 'thinkrank'),
            'status'  => self::PASSED,
            'message' => __('Your XML sitemap is enabled and pointing crawlers to your content.', 'thinkrank'),
        ];
    }

    /**
     * The URL of WordPress core's sitemap index when core is serving it, or ''.
     *
     * Core's own test (WP_Sitemaps::sitemaps_enabled()): `blog_public`, then
     * the `wp_sitemaps_enabled` filter, which ThinkRank uses to switch core's
     * sitemap off while its own is on, and which other sitemap plugins use to
     * do the same. Read without building core's sitemap server, which would
     * register its providers mid-audit.
     *
     * @since 2.18.1
     *
     * @return string
     */
    public static function core_sitemap_url(): string {
        if (!function_exists('get_sitemap_url')) {
            return '';
        }

        /** This filter is documented in wp-includes/sitemaps/class-wp-sitemaps.php */
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook, asked exactly as core asks it.
        if (!(bool) apply_filters('wp_sitemaps_enabled', (bool) get_option('blog_public'))) {
            return '';
        }

        $url = get_sitemap_url('index');

        return is_string($url) && '' !== $url ? $url : home_url('/wp-sitemap.xml');
    }

    /**
     * Structured data (schema) should be configured for at least one post type.
     *
     * @return array
     */
    public function check_schema(): array {
        $label = __('Structured data configured', 'thinkrank');

        if ($this->schema_is_configured()) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('Structured data is configured for your content.', 'thinkrank'),
            ];
        }

        // Nothing is configured, but ThinkRank still emits JSON-LD from its
        // built-in per-post-type defaults. Saying "no schema" there would be
        // false; the actionable point is that nobody has reviewed it.
        if ($this->schema_is_output()) {
            return [
                'label'      => $label,
                'status'     => self::WARNING,
                'message'    => __('Structured data is running on ThinkRank\'s built-in defaults. Reviewing the schema type for each post type gives you control over how rich results appear.', 'thinkrank'),
                'how_to_fix' => __('Choose a schema type for each post type under Essential SEO → Bulk SEO Optimization.', 'thinkrank'),
            ];
        }

        return [
            'label'      => $label,
            'status'     => self::FAILED,
            'message'    => __('No schema/structured data is configured or emitted. Schema powers rich results in search.', 'thinkrank'),
            'how_to_fix' => __('Turn on automatic structured data, or choose a schema type for each post type under Essential SEO → Bulk SEO Optimization.', 'thinkrank'),
        ];
    }

    /**
     * Each head tag printed once: one title, one canonical, one set of Open
     * Graph tags (#733). Reads what the home page and the latest post
     * actually serve, so a theme or plugin printing its own copy is caught.
     *
     * @since 2.23.0
     * @return array
     */
    public function check_duplicate_head_tags(): array {
        $label  = __('No duplicate head tags', 'thinkrank');
        $report = (new Duplicate_Tags\Duplicate_Tag_Detector())->scan();
        $sum    = $report['summary'];

        if (0 === $sum['checked']) {
            $error = (string) ($report['pages'][0]['error'] ?? '');

            return [
                'label'      => $label,
                'status'     => self::WARNING,
                'message'    => __('Your pages could not be fetched, so duplicate tags could not be checked.', 'thinkrank') . ('' !== $error ? ' ' . $error : ''),
                'how_to_fix' => __('The check fetches your home page from this server, like WordPress\'s own Site Health loopback test. A firewall or maintenance mode that blocks it will block this check too.', 'thinkrank'),
            ];
        }

        if (0 === $sum['duplicates']) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => $sum['removed'] > 0
                    /* translators: %d: number of tags */
                    ? sprintf(_n('Each SEO tag is printed once. ThinkRank removed %d duplicate tag another plugin or your theme printed.', 'Each SEO tag is printed once. ThinkRank removed %d duplicate tags other plugins or your theme printed.', $sum['removed'], 'thinkrank'), $sum['removed'])
                    : __('Each SEO tag on your pages is printed once.', 'thinkrank'),
            ];
        }

        $found = [];
        foreach ($report['pages'] as $page) {
            foreach ($page['duplicates'] as $row) {
                $found[] = sprintf('%d × %s', $row['count'], self::duplicate_key_label($row['key'])) . ' (' . wp_make_link_relative($page['url']) . ')';
            }
        }

        $how = [] !== $sum['removable_families']
            ? __('Another plugin or your theme prints its own copies of tags ThinkRank already prints. Turn on removal for those tags under SEO Analyzer → Duplicate Tags, or switch off that output in the other plugin or theme.', 'thinkrank')
            : __('These tags are printed twice by other plugins or your theme, not by ThinkRank, so ThinkRank cannot tell which to keep. Switch off the extra output in the plugin or theme printing it.', 'thinkrank');

        return [
            'label'      => $label,
            // Two titles, canonicals or robots tags leave a search engine to
            // pick one or ignore both. A second og:title costs a share preview.
            'status'     => $sum['critical'] > 0 ? self::FAILED : self::WARNING,
            'message'    => sprintf(
                /* translators: %s: list like "2 × og:title (/hello/)" */
                __('Some tags are printed more than once: %s.', 'thinkrank'),
                implode(', ', array_slice($found, 0, 8))
            ),
            'how_to_fix' => $how,
            'value'      => $sum['duplicates'],
        ];
    }

    /**
     * A duplicate's key as a reader knows it.
     *
     * @param string $key Key from Head_Tags.
     * @return string
     */
    private static function duplicate_key_label(string $key): string {
        if (0 === strpos($key, 'schema:')) {
            /* translators: %s: schema.org type */
            return sprintf(__('%s schema', 'thinkrank'), substr($key, 7));
        }

        $labels = [
            'title'            => '<title>',
            'meta:description' => __('meta description', 'thinkrank'),
            'link:canonical'   => __('canonical', 'thinkrank'),
        ];

        return $labels[$key] ?? (0 === strpos($key, 'meta:') ? substr($key, 5) . ' ' . __('meta tag', 'thinkrank') : $key);
    }

    /**
     * Whether the user has EXPLICITLY configured structured data.
     *
     * Distinct from schema_is_output(): the Global SEO layer falls back to a
     * built-in schema type for every public post type, so "something is
     * emitted" is true on every site and made this check impossible to fail
     * (its weight was earned unconditionally and its one-click fix was
     * unreachable). This asks the question the check's copy actually claims to
     * answer.
     *
     * Both layers must be read WITHOUT their defaults, or the same trap closes
     * again one level down: get_settings() merges the context defaults under
     * the saved rows, and Schema_Settings_Config's 'site' defaults set both
     * enabled_schema_types and auto_generate_schema — so an untouched site came
     * back looking configured and this method still could not return false
     * (#586). get_stored_settings() answers with only what was actually saved.
     *
     * @since 2.2.0
     * @return bool
     */
    private function schema_is_configured(): bool {
        // 1) Schema Management System — an explicit opt-in. Read the SAVED rows
        //    only; the defaults-merged view is truthy on every site.
        if (class_exists('ThinkRank\\SEO\\Schema_Management_System')) {
            $settings = (new Schema_Management_System())->get_stored_settings('site', null);
            // The master switch gates these the same way it gates
            // schema_is_output(). Saving the settings form persists the whole
            // payload, so turning the feature off stores enabled = '0' while
            // auto_generate_schema stays '1' — and reading past the switch then
            // reported "structured data is configured" for a site emitting
            // none, with the one-click fix withheld. array_key_exists rather
            // than a bare !empty so an untouched site, where 'enabled' was
            // never saved at all, still falls through to the Global SEO layer
            // below instead of short-circuiting to false.
            $master_on = is_array($settings)
                && (!array_key_exists('enabled', $settings) || !empty($settings['enabled']));

            if ($master_on) {
                if (!empty($settings['enabled_schema_types']) && is_array($settings['enabled_schema_types'])) {
                    return true;
                }
                if (!empty($settings['auto_generate_schema'])) {
                    return true;
                }
            }
        }

        // 2) A saved per-post-type schema_type in the Global SEO layer. The
        //    built-in default deliberately does not count here.
        if (class_exists('ThinkRank\\Frontend\\Global_SEO_Schema_Output')) {
            $output = new \ThinkRank\Frontend\Global_SEO_Schema_Output();
            foreach (get_post_types(['public' => true], 'names') as $post_type) {
                if ($output->has_explicit_schema_type((string) $post_type)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether ThinkRank actually emits structured data for this site.
     *
     * The audit must reflect what is rendered, not a single legacy option.
     * ThinkRank outputs schema from two current sources, so this check consults
     * both rather than the deprecated thinkrank_global_seo_settings['schema_type']
     * opt-in (which most sites never set even though schema is emitted):
     *
     *   1. The Schema Management System — its configuration lives in the
     *      thinkrank_seo_settings table (context "schema_management_system"),
     *      read through the manager's settings abstraction.
     *   2. The Global SEO output layer — an explicit saved schema_type OR the
     *      built-in per-post-type default both cause JSON-LD to be emitted on
     *      the frontend. We ask that layer directly (would_output_schema) so the
     *      audit and the rendered page can never diverge.
     *
     * @return bool True when structured data is emitted for the site's content.
     */
    private function schema_is_output(): bool {
        // 1) Newer Schema Management System (thinkrank_seo_settings table).
        if (class_exists('ThinkRank\\SEO\\Schema_Management_System')) {
            // 'site' is the context type; 'schema_management_system' is the manager
            // NAME, which get_settings() rejects as an unsupported context and
            // answers with bare defaults — where auto_generate_schema is true, so
            // this always returned true and never read the site's real settings (#473).
            //
            // This one KEEPS the defaults-merged view on purpose, unlike
            // schema_is_configured() (#586). The question here is "does JSON-LD
            // reach the page?", and an untouched site answers yes: the 'site'
            // defaults leave the system enabled with auto_generate_schema on, so
            // the merged value is the emitted behaviour, not a mask over it.
            $settings = (new Schema_Management_System())->get_settings('site', null);
            // The master switch gates everything below it: with 'enabled' off,
            // get_output_data() reports the feature as off and nothing is
            // emitted, so reading auto_generate_schema past it told the audit
            // schema was on the page when it was not (the same shape as #461).
            if (is_array($settings) && !empty($settings['enabled'])) {
                if (!empty($settings['enabled_schema_types']) && is_array($settings['enabled_schema_types'])) {
                    return true;
                }
                if (!empty($settings['auto_generate_schema'])) {
                    return true;
                }
            }
        }

        // 2) Global SEO output layer — explicit schema_type or per-post-type
        //    default. Reuse the output layer's own decision so audit == output.
        if (class_exists('ThinkRank\\Frontend\\Global_SEO_Schema_Output')) {
            $output = new \ThinkRank\Frontend\Global_SEO_Schema_Output();
            foreach (get_post_types(['public' => true], 'names') as $post_type) {
                if ($output->would_output_schema((string) $post_type)) {
                    return true;
                }
            }
        }

        return false;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Content checks (bounded sample of published content)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * How many recent published, indexable items the content checks sample.
     */
    private const CONTENT_SAMPLE_SIZE = 100;

    /**
     * Candidates fetched per query while filling the content sample.
     *
     * @since 2.15.0
     */
    private const SAMPLE_BATCH_SIZE = 100;

    /**
     * Most candidate queries one analysis runs to fill the content sample.
     *
     * Noindexed, password-protected and redirected items are skipped after the
     * fetch, so a site with many of them needs more than one batch. The cap
     * keeps the cost bounded on a site where nearly everything is excluded:
     * at most SAMPLE_BATCH_SIZE * SAMPLE_MAX_BATCHES candidates are read, and
     * the sample is whatever indexable items they held.
     *
     * @since 2.15.0
     */
    private const SAMPLE_MAX_BATCHES = 5;

    /**
     * Coverage thresholds shared by the content checks: at or above the first
     * is a pass, at or above the second is a warning, below it a fail.
     */
    private const COVERAGE_PASS = 90;
    private const COVERAGE_WARN = 50;

    /**
     * Most items a finding names when it is not drawn from the bounded sample.
     *
     * The image check counts the whole media library, which can run to tens of
     * thousands of rows; a list that long would bloat the cached analysis and
     * every stored audit snapshot while telling the user nothing more.
     */
    private const AFFECTED_LIMIT = 100;

    /**
     * Recent published, indexable content should have meta descriptions.
     *
     * Samples the most recent CONTENT_SAMPLE_SIZE indexable items across the
     * public post types (see sample_post_ids()) so the check stays fast on
     * large sites.
     *
     * @return array
     */
    public function check_meta_descriptions(): array {
        $label = __('Content has meta descriptions', 'thinkrank');

        $post_ids = $this->sample_post_ids();

        $total = count($post_ids);
        if (0 === $total) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('No published, indexable content to check yet.', 'thinkrank'),
            ];
        }

        // Count posts with an *effective* meta description, the same way the
        // frontend resolves it: a custom _thinkrank_meta_description with its
        // tags resolved, otherwise the global SEO pattern fallback
        // (Pattern_Resolver::effective_description()). Counting
        // only the custom post-meta produced false negatives — posts that output
        // a valid description via the pattern fallback were wrongly reported as
        // missing. The sample is bounded (CONTENT_SAMPLE_SIZE) so the per-post
        // resolution stays cheap, and the whole analysis is cached for an hour.
        // 'fields' => 'ids' skips WP_Query's meta priming, so the first
        // get_post_meta() below would issue a query per post. Warm the whole
        // sample once instead — 100 posts went from ~200 queries to a handful.
        _prime_post_caches($post_ids, false, true);

        $with_description = 0;
        $without          = [];
        foreach ($post_ids as $post_id) {
            // The value the frontend prints. A custom description is a
            // template too, and counting the raw string credited a page whose
            // "%excerpt%" resolved to nothing and printed no tag (#1620).
            $resolved = Pattern_Resolver::effective_description((int) $post_id);
            if ('' !== trim($resolved)) {
                $with_description++;
            } else {
                $without[] = (int) $post_id;
            }
        }

        $coverage = (int) round(($with_description / $total) * 100);
        $missing  = $total - $with_description;
        $value    = sprintf('%d/%d', $with_description, $total);

        if ($coverage >= self::COVERAGE_PASS) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                /* translators: 1: items with a meta description, 2: sampled items. */
                'message' => sprintf(__('%1$d of your %2$d most recent indexable items have a meta description.', 'thinkrank'), $with_description, $total),
                'value'   => $value,
            ];
        }

        return [
            'label'      => $label,
            'status'     => $coverage >= self::COVERAGE_WARN ? self::WARNING : self::FAILED,
            /* translators: 1: items missing a meta description, 2: sampled items. */
            'message'    => sprintf(__('%1$d of your %2$d most recent indexable items are missing a meta description. Search engines fall back to arbitrary page text for their snippets.', 'thinkrank'), $missing, $total),
            'how_to_fix'     => __('Add meta descriptions in the ThinkRank SEO panel when editing each item, or use Bulk SEO Optimization to generate them with AI.', 'thinkrank'),
            'value'          => $value,
            'affected_posts' => $this->affected_posts($without),
        ];
    }

    /**
     * Uploaded images should have alt text — it is an accessibility
     * requirement and how image search understands your media.
     *
     * @return array
     */
    public function check_image_alt_text(): array {
        $label = __('Images have alt text', 'thinkrank');

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- two indexed COUNTs; results are cached at the analysis level
        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_type = 'attachment'
               AND post_mime_type LIKE 'image/%'
               AND post_status != 'trash'"
        );

        if (0 === $total) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('No images in your media library to check yet.', 'thinkrank'),
            ];
        }

        // Filler a template wrote out of a file name ("1", "3-4", "image",
        // "IMG_1234") is not alt text, so it does not count toward coverage.
        // The verdict is the fill's own check, not a looser SQL copy (#1124, #1207).
        $with_alt = Alt_Text_Coverage::count_covered($wpdb);

        $coverage = (int) round(($with_alt / $total) * 100);
        $missing  = $total - $with_alt;
        $value    = sprintf('%d/%d', $with_alt, $total);

        if ($coverage >= self::COVERAGE_PASS) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                /* translators: 1: images with alt text, 2: total images. */
                'message' => sprintf(__('%1$d of your %2$d images have alt text.', 'thinkrank'), $with_alt, $total),
                'value'   => $value,
            ];
        }

        return [
            'label'      => $label,
            'status'     => $coverage >= self::COVERAGE_WARN ? self::WARNING : self::FAILED,
            /* translators: 1: images missing alt text, 2: total images. */
            'message'    => sprintf(__('%1$d of your %2$d images are missing alt text or have alt text that describes nothing, such as a number or "image". Alt text drives image search rankings and is an accessibility requirement.', 'thinkrank'), $missing, $total),
            'how_to_fix'     => __('Under Essential SEO → Image SEO, turn on "Save alt text to the Media Library" and run "Fill missing alt text" to populate them from your format, or add alt text manually in the Media Library.', 'thinkrank'),
            'value'          => $value,
            'affected_posts' => $this->affected_posts($this->image_ids_without_alt()),
            'affected_total' => $missing,
        ];
    }

    /**
     * The most recent images with no alt text, capped at AFFECTED_LIMIT.
     *
     * Mirrors the counts above: an image counts as having alt text when any
     * `_wp_attachment_image_alt` row for it passes Alt_Text_Quality::is_descriptive().
     *
     * @since 2.6.0
     * @return int[]
     */
    private function image_ids_without_alt(): array {
        global $wpdb;

        return Alt_Text_Coverage::uncovered_ids($wpdb, self::AFFECTED_LIMIT);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Performance & Technical checks
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The site should run a supported PHP version.
     *
     * @return array
     */
    public function check_php_version(): array {
        $current = PHP_VERSION;
        // ThinkRank itself requires PHP 8.0 to run, so anything below 8.1 (the
        // oldest actively-supported branch) is the meaningful warning line —
        // a 7.x threshold here could never fire.
        $supported = version_compare($current, '8.1', '>=');

        if (!$supported) {
            return [
                'label'      => __('Supported PHP version', 'thinkrank'),
                'status'     => self::WARNING,
                /* translators: %s: current PHP version. */
                'message'    => sprintf(__('You are running PHP %s, which no longer receives active support. Newer PHP is faster and more secure.', 'thinkrank'), $current),
                'how_to_fix' => __('Ask your host to upgrade to PHP 8.1 or newer.', 'thinkrank'),
                'value'      => $current,
            ];
        }

        return [
            'label'   => __('Supported PHP version', 'thinkrank'),
            'status'  => self::PASSED,
            /* translators: %s: current PHP version. */
            'message' => sprintf(__('You are running a supported PHP version (%s).', 'thinkrank'), $current),
            'value'   => $current,
        ];
    }

    /**
     * A persistent object cache should be active for a faster, less DB-bound
     * site.
     *
     * @return array
     */
    public function check_object_cache(): array {
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            return [
                'label'   => __('Persistent object cache', 'thinkrank'),
                'status'  => self::PASSED,
                'message' => __('A persistent object cache is active, reducing database load.', 'thinkrank'),
            ];
        }

        return [
            'label'      => __('Persistent object cache', 'thinkrank'),
            'status'     => self::WARNING,
            'message'    => __('No persistent object cache is active. On busier sites this means more database queries per request.', 'thinkrank'),
            'how_to_fix' => __('Enable a persistent object cache (e.g. Redis or Memcached) via your host or a caching plugin.', 'thinkrank'),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Security checks
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The site should be served over HTTPS (SSL).
     *
     * @return array
     */
    public function check_https(): array {
        $home = (string) get_option('home');
        $uses_https = strpos($home, 'https://') === 0;

        // WP 5.7+ can tell us the site is fully HTTPS-capable.
        if (function_exists('wp_is_using_https')) {
            $uses_https = $uses_https && wp_is_using_https();
        }

        if (!$uses_https) {
            return [
                'label'      => __('Site uses HTTPS (SSL)', 'thinkrank'),
                'status'     => self::FAILED,
                'message'    => __('Your site URL is not served over HTTPS. HTTPS is a confirmed ranking signal and required for user trust.', 'thinkrank'),
                'how_to_fix' => __('Install an SSL certificate and set your WordPress Address / Site Address to https:// under Settings → General.', 'thinkrank'),
            ];
        }

        return [
            'label'   => __('Site uses HTTPS (SSL)', 'thinkrank'),
            'status'  => self::PASSED,
            'message' => __('Your site is served securely over HTTPS.', 'thinkrank'),
        ];
    }

    /**
     * The built-in plugin/theme file editor should be disabled
     * (DISALLOW_FILE_EDIT) so a compromised admin cannot edit PHP from wp-admin.
     *
     * @return array
     */
    public function check_file_editing(): array {
        if (defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) {
            return [
                'label'   => __('File editing disabled', 'thinkrank'),
                'status'  => self::PASSED,
                'message' => __('The dashboard plugin/theme file editor is disabled, reducing your attack surface.', 'thinkrank'),
            ];
        }

        return [
            'label'      => __('File editing disabled', 'thinkrank'),
            'status'     => self::WARNING,
            'message'    => __('The built-in file editor is enabled. If an admin account is compromised, an attacker could edit your PHP files from wp-admin.', 'thinkrank'),
            'how_to_fix' => __('Add define(\'DISALLOW_FILE_EDIT\', true); to your wp-config.php.', 'thinkrank'),
        ];
    }

    /**
     * The site should not publicly display PHP errors (WP_DEBUG_DISPLAY),
     * which can leak server paths and internals.
     *
     * @return array
     */
    public function check_debug_display(): array {
        $debug = defined('WP_DEBUG') && WP_DEBUG;
        // WP_DEBUG_DISPLAY only shows errors when it is on (its default) AND
        // WP_DEBUG is enabled.
        $display  = !defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY;
        $exposing = $debug && $display;

        if ($exposing) {
            return [
                'label'      => __('Errors not shown publicly', 'thinkrank'),
                'status'     => self::WARNING,
                'message'    => __('Debug output is displayed on the front end. Visible PHP errors can leak server paths and internals.', 'thinkrank'),
                'how_to_fix' => __('Set define(\'WP_DEBUG_DISPLAY\', false); (or turn off WP_DEBUG) in wp-config.php on production.', 'thinkrank'),
            ];
        }

        return [
            'label'   => __('Errors not shown publicly', 'thinkrank'),
            'status'  => self::PASSED,
            'message' => __('PHP errors are not displayed to visitors.', 'thinkrank'),
        ];
    }
    // ─────────────────────────────────────────────────────────────────────
    // GEO / AEO checks (AI answer-engine readiness)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The crawlers that decide whether a site can be CITED by an AI answer
     * engine, as opposed to the ones that only collect training data.
     *
     * Blocking a training crawler (GPTBot, ClaudeBot, CCBot, Google-Extended…)
     * is a legitimate editorial choice and is deliberately not marked down
     * here: it costs the site nothing in ChatGPT, Claude, Perplexity or AI
     * Overviews. Blocking the agents below is what makes a site invisible to
     * those answers, so they are the only ones this check reports on.
     *
     * Google-Extended is not one of them (#914). Google documents it as the
     * control for Gemini training and for grounding in Google's other AI
     * products, and says it does not affect Google Search. AI Overviews and AI
     * Mode are part of Search and are governed by Googlebot, so Googlebot is
     * the agent asked about here.
     *
     * Public because the one-click fix writes this set to `allow`; a second
     * copy in the fixer is how the check and its remedy drift into
     * disagreeing about which crawlers matter. The fixer only writes slugs the
     * AI_Crawlers registry knows, and Googlebot is deliberately not in it (it
     * is not an AI crawler and has no rule there), so the fix can never touch
     * a Googlebot rule. A Googlebot block is the site owner's to lift.
     *
     * @since 2.5.0
     * @var string[]
     */
    public const GEO_ANSWER_AGENTS = [
        'oai-searchbot',
        'chatgpt-user',
        'perplexitybot',
        'perplexity-user',
        'claude-searchbot',
        'claude-user',
        'googlebot',
        'mistral-user',
    ];

    /**
     * Answer agents that are not in the AI_Crawlers registry, with the token
     * and label the check reads them by.
     *
     * Googlebot is the crawler behind Google Search, AI Overviews and AI Mode.
     * It stays out of the registry because the registry drives the AI crawler
     * rules in robots.txt and the AI traffic tracker, and Googlebot is
     * neither.
     *
     * @since 2.15.0
     * @var array<string, array{token: string, label: string}>
     */
    private const SEARCH_ANSWER_AGENTS = [
        'googlebot' => [
            'token' => 'Googlebot',
            'label' => 'Googlebot',
        ],
    ];

    /**
     * Word-count window for an opening passage that reads as a direct answer.
     *
     * The AEO convention is a self-contained 40–60 word answer directly under
     * the title. The window is widened at both ends so ordinary good writing
     * passes: below the floor there is no answer to quote, and well above the
     * ceiling the passage is a preamble an engine has to summarize rather than
     * a sentence it can lift.
     */
    // Aliases of the thresholds in Answer_Readiness, which owns them since
    // #677: the editor panel and this audit have to grade a page identically,
    // and two numbers that merely happen to match today is how they stop.
    private const GEO_ANSWER_MIN_WORDS = Answer_Readiness::ANSWER_MIN_WORDS;
    private const GEO_ANSWER_MAX_WORDS = Answer_Readiness::ANSWER_MAX_WORDS;

    /**
     * Words below which a page has too little substance to be cited.
     */
    private const GEO_DEPTH_MIN_WORDS = Answer_Readiness::DEPTH_MIN_WORDS;

    /**
     * How long a page can go unrevised before it reads as stale to an engine
     * that prefers recent sources.
     */
    private const GEO_FRESHNESS_MAX_AGE = Answer_Readiness::FRESHNESS_MAX_AGE;

    /**
     * The content sample the GEO checks share, memoized for one analysis.
     *
     * Five checks read the same 100 posts. Sampling once turns five queries
     * (and five cache-priming passes) into one, and guarantees the five
     * results describe the same set of posts.
     *
     * @since 2.5.0
     * @var array<int,array{id: int, content: string, text: string, modified: int}>|null
     */
    private $content_sample = null;

    /**
     * Rendered pages and their accessibility findings, resolved once.
     *
     * Two checks read the same sample and the sample costs HTTP requests, so
     * it is memoized for the analysis exactly as the content sample is.
     *
     * @since 2.21.3
     * @var array|null
     */
    private $agent_sample = null;

    /**
     * Whether this analysis must fetch the rendered pages rather than read the
     * stored sample. Set by a forced run().
     *
     * @since 2.21.3
     * @var bool
     */
    private $fresh_agent_sample = false;

    /**
     * Word counts of the sampled posts, by ID, as Word_Count_Index reports
     * them. Memoized with the sample.
     *
     * @since 2.18.1
     * @var array<int,int>|null
     */
    private $sample_word_counts = null;

    /**
     * The sampled post ids, memoized so the Content and GEO categories share
     * one sample rather than querying each over the same CONTENT_SAMPLE_SIZE
     * items. Both want the same slice, the most recent published indexable
     * items, so separate queries only guaranteed they could disagree after a
     * publish mid-analysis.
     *
     * @since 2.5.0
     * @var int[]|null
     */
    private $sample_post_ids = null;

    /**
     * Memoised answer to "does this site publish Q&A content?".
     *
     * @since 2.7.0
     * @var bool|null
     */
    private $site_has_qa_content = null;

    /**
     * The sampled post ids, fetched once and shared by every check that reads
     * the same slice.
     *
     * The most recent CONTENT_SAMPLE_SIZE published items a search engine is
     * asked to index, across every public post type ThinkRank writes metas for
     * (sample_post_types()). It used to be posts and pages only, noindexed ones
     * included, so a store's products were never graded while a deliberately
     * hidden thank-you page was listed as a page to fix (#968).
     *
     * Indexability is decided by Indexability::is_indexable_post(), the same
     * resolution the sitemap and IndexNow use: the robots cascade (site, then
     * content type, then the item's own override), a password, or a redirect.
     * That cannot be expressed in the query, so candidates are fetched newest
     * first in batches and filtered here, up to SAMPLE_MAX_BATCHES queries.
     * Each batch's meta and redirects are loaded together before it is
     * filtered, so a redirect provider is asked once per batch.
     *
     * @since 2.5.0
     * @return int[]
     */
    private function sample_post_ids(): array {
        if (null !== $this->sample_post_ids) {
            return $this->sample_post_ids;
        }

        $post_types = $this->sample_post_types();
        $sample     = [];

        if ([] === $post_types) {
            $this->sample_post_ids = $sample;

            return $sample;
        }

        $seen   = [];
        $offset = 0;

        for ($batch = 0; $batch < self::SAMPLE_MAX_BATCHES; $batch++) {
            $candidates = get_posts([
                'post_type'        => $post_types,
                'post_status'      => 'publish',
                'posts_per_page'   => self::SAMPLE_BATCH_SIZE,
                'offset'           => $offset,
                'orderby'          => 'date',
                'order'            => 'DESC',
                'fields'           => 'ids',
                'no_found_rows'    => true,
                'suppress_filters' => false,
            ]);

            $candidates = array_map('intval', is_array($candidates) ? $candidates : []);
            $offset    += count($candidates);

            // Unseen ids only: a post published between two batches shifts
            // the offset by one and would otherwise be read twice.
            $fresh = array_values(array_diff($candidates, array_keys($seen)));
            if ([] === $fresh) {
                break;
            }

            // The robots override and the canonical are post meta.
            if (function_exists('_prime_post_caches')) {
                _prime_post_caches($fresh, false, true);
            }

            // The per-item redirect lives with the redirect provider: one
            // lookup for the batch, not one per candidate.
            Object_Redirect::prime('post', $fresh);

            foreach ($fresh as $post_id) {
                $seen[$post_id] = true;

                $post = get_post($post_id);
                if (!$post instanceof \WP_Post || !Indexability::is_indexable_post($post)) {
                    continue;
                }

                $sample[] = $post_id;
                if (count($sample) >= self::CONTENT_SAMPLE_SIZE) {
                    break 2;
                }
            }

            // A short batch was the last one there is.
            if (count($candidates) < self::SAMPLE_BATCH_SIZE) {
                break;
            }
        }

        Object_Redirect::flush_primed();

        $this->sample_post_ids = $sample;

        return $sample;
    }

    /**
     * The post types the content sample draws from.
     *
     * Every public type with a front-end page ThinkRank manages
     * (Global_SEO_Post_Types::is_allowed(), which drops builder template types
     * and non-rendering attachment pages), minus attachments, which the image
     * check covers, and minus any type whose metas are switched off in the
     * content type matrix: ThinkRank prints no description there, so grading
     * one would ask for something the site has chosen not to output.
     *
     * @since 2.15.0
     * @return string[]
     */
    private function sample_post_types(): array {
        $post_types = [];

        foreach (get_post_types(['public' => true], 'names') as $post_type) {
            $post_type = (string) $post_type;

            if ('attachment' === $post_type || !Global_SEO_Post_Types::is_allowed($post_type)) {
                continue;
            }

            if (!Content_Type_Settings::is_enabled(Content_Type_Settings::FEATURE_META, $post_type, true)) {
                continue;
            }

            $post_types[] = $post_type;
        }

        return $post_types;
    }

    /**
     * The sampled items, as raw content, its plain-text
     * rendering and the modified time.
     *
     * Raw `post_content` on purpose: running `the_content` over 100 posts in a
     * REST request would fire every shortcode and block renderer on the site.
     * The structural signals these checks look for (headings, lists, tables,
     * the opening passage) survive in the stored markup.
     *
     * Except on a builder page, where they do not: the words and headings are
     * in builder meta and `post_content` is empty, or, on a Bricks page, holds
     * blocks Bricks never renders. Those rows resolve through
     * Answer_Readiness::post_content(), so a builder-built site is graded on its
     * pages rather than skipped (#892).
     *
     * @since 2.5.0
     * @return array<int,array{id: int, content: string, text: string, modified: int}>
     */
    private function get_content_sample(): array {
        if (null !== $this->content_sample) {
            return $this->content_sample;
        }

        $post_ids = $this->sample_post_ids();

        // Meta too: Answer_Readiness::post_content() asks every sampled post
        // whether Bricks owns it, and one query beats a hundred.
        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($post_ids, false, true);
        }

        $sample = [];

        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post) {
                continue;
            }

            // Read the way the editor card and get-post-seo-checks read it,
            // so the three cannot grade one page from different markup (#1629).
            $content = Answer_Readiness::post_content($post);

            $sample[] = [
                'id'       => (int) $post->ID,
                'content'  => $content,
                'text'     => $this->content_to_text($content),
                'modified' => Answer_Readiness::modified_time($post),
            ];
        }

        $this->content_sample = $sample;

        return $sample;
    }

    /**
     * Shared shape for the content-sampled GEO checks: count how many posts in
     * the sample satisfy a predicate and grade it on the coverage thresholds
     * the Content category already uses.
     *
     * @since 2.5.0
     *
     * @param string   $label      Check label.
     * @param callable $predicate  Receives one sample row, returns bool.
     * @param string   $pass_text  sprintf template: 1 = matching, 2 = sampled.
     * @param string   $fail_text  sprintf template: 1 = missing, 2 = sampled.
     * @param string   $how_to_fix Advice shown on a warning/fail.
     * @param string   $empty_text Message when the site has no content yet.
     * @return array
     */
    private function coverage_check(
        string $label,
        callable $predicate,
        string $pass_text,
        string $fail_text,
        string $how_to_fix,
        string $empty_text
    ): array {
        // A page whose body is only a shortcode or a commerce block (Checkout,
        // My account, Shop) leaves no extractable text, so every prose-shaped
        // question here answers "no" for it and would drag the category down
        // over content nobody wants quoted in an AI answer. Skipping them is
        // deliberate: this grades the pages that could be cited. Builder pages
        // are not in this group: get_content_sample() reads their builder
        // storage, so they have text and are graded (#892).
        $sampled  = $this->get_content_sample();
        $sample   = [];
        $textless = [];
        foreach ($sampled as $row) {
            if ('' !== $row['text']) {
                $sample[] = $row;
            } else {
                $textless[] = $row['id'];
            }
        }

        $total = count($sample);

        // Nothing published: nothing to report.
        if ([] === $sampled) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => $empty_text,
            ];
        }

        // Pages exist, but none yielded text. That is a sample this check
        // could not read, not an empty site, and it used to pass with "No
        // published content to check yet", awarding the weight for content
        // nobody examined (#892). Say so instead.
        if (0 === $total) {
            return [
                'label'          => $label,
                'status'         => self::WARNING,
                'message'        => sprintf(
                    /* translators: %d: number of sampled pages. */
                    _n(
                        'ThinkRank found no readable text on the %d page it sampled, so this could not be checked.',
                        'ThinkRank found no readable text on any of the %d pages it sampled, so this could not be checked.',
                        count($textless),
                        'thinkrank'
                    ),
                    count($textless)
                ),
                'how_to_fix'     => __('Pages built only from shortcodes, or with a page builder ThinkRank does not support, have no text it can read. Publish pages with written content, or check that your page builder is supported.', 'thinkrank'),
                'value'          => sprintf('0/%d', count($textless)),
                'affected_posts' => $this->affected_posts($textless),
            ];
        }

        $matching = 0;
        $failing  = [];
        foreach ($sample as $row) {
            if ($predicate($row)) {
                $matching++;
            } else {
                $failing[] = $row['id'];
            }
        }

        $coverage = (int) round(($matching / $total) * 100);
        $value    = sprintf('%d/%d', $matching, $total);

        if ($coverage >= self::COVERAGE_PASS) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => sprintf($pass_text, $matching, $total),
                'value'   => $value,
            ];
        }

        // A count alone leaves the user to guess which pages it means, so the
        // finding names them.
        return [
            'label'          => $label,
            'status'         => $coverage >= self::COVERAGE_WARN ? self::WARNING : self::FAILED,
            'message'        => sprintf($fail_text, $total - $matching, $total),
            'how_to_fix'     => $how_to_fix,
            'value'          => $value,
            'affected_posts' => $this->affected_posts($failing),
        ];
    }

    /**
     * The posts a finding is about, with where to fix and where to view each.
     *
     * The edit link is built rather than taken from get_edit_post_link(), which
     * returns nothing without a user who can edit — and the analysis is cached
     * and can be computed outside a request.
     *
     * @since 2.6.0
     * @param int[] $post_ids Post ids, in sample order.
     * @return array<int,array{id: int, title: string, type: string, edit_url: string, url: string}>
     */
    private function affected_posts(array $post_ids): array {
        $posts = [];

        if ($post_ids && function_exists('_prime_post_caches')) {
            _prime_post_caches($post_ids, false, false);
        }

        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post) {
                continue;
            }

            $type_object = get_post_type_object($post->post_type);
            $title       = html_entity_decode((string) get_the_title($post), ENT_QUOTES, 'UTF-8');

            // An attachment's permalink is its attachment page, which core
            // redirects to the file on most sites; link the file itself.
            $url = 'attachment' === $post->post_type && function_exists('wp_get_attachment_url')
                ? (string) wp_get_attachment_url((int) $post->ID)
                : (string) get_permalink($post);

            $posts[] = [
                'id'       => (int) $post->ID,
                'title'    => '' !== trim($title) ? $title : __('(no title)', 'thinkrank'),
                'type'     => $type_object ? (string) $type_object->labels->singular_name : (string) $post->post_type,
                'edit_url' => admin_url('post.php?post=' . (int) $post->ID . '&action=edit'),
                'url'      => $url,
            ];
        }

        return $posts;
    }

    /**
     * The plain text of a post's content, with markup, blocks and shortcodes
     * reduced to the words a language model would actually read.
     *
     * @since 2.5.0
     * @param string $content Raw post content.
     * @return string
     */
    private function content_to_text(string $content): string {
        // Delegated since #677, like the GEO predicates above it, so the editor
        // panel and this audit count words through one implementation and
        // cannot grade a page differently. Answer_Readiness in turn reads the
        // text the way Thin Content and the per-post score do (#1309):
        // Word_Count_Index::reading_text() spaces tags instead of deleting
        // them, strips block delimiters and shortcode syntax, and scrubs bytes
        // that are not valid UTF-8 rather than failing on them, which a check
        // here must never do: run_checks() would drop it from the audit,
        // weight and all.
        return Answer_Readiness::content_to_text($content);
    }

    /**
     * Word count of a string of plain text.
     *
     * @since 2.5.0
     * @param string $text Plain text.
     * @return int
     */
    private function word_count(string $text): int {
        return Answer_Readiness::word_count($text);
    }

    /**
     * A sampled post's length as Thin Content and the per-post score count
     * it: the resolved content (builder storage, rendered blocks and
     * shortcodes, the `thinkrank_analyzable_content` filter) in the site's
     * unit.
     *
     * Read from the word-count index, which stores each post's count; a post
     * with no current entry is counted and stored within a time budget. A post
     * not reached in the budget falls back to counting its sampled text the
     * same way, which differs only by what rendering would have added.
     *
     * @since 2.18.1
     *
     * @param array{id: int, content: string, text: string} $row Sample row.
     * @return int
     */
    private function sample_word_count(array $row): int {
        if (null === $this->sample_word_counts) {
            $this->sample_word_counts = Word_Count_Index::counts(array_column($this->get_content_sample(), 'id'));
        }

        return $this->sample_word_counts[(int) $row['id']] ?? Word_Count_Index::count_text($row['content']);
    }

    /**
     * Whether AI answer engines are allowed to reach this site.
     *
     * Reads the robots.txt that is ACTUALLY served — physical file, custom
     * body or generated defaults — rather than the per-agent rule map alone,
     * because a hand-written `Disallow: /` for GPTBot blocks it just as
     * effectively as the toggle does, and a `User-agent: *` block reaches
     * every crawler on the list at once.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_ai_crawler_access(): array {
        return $this->ai_crawler_access_outcome($this->blocked_answer_agent_map());
    }

    /**
     * The AI crawler finding for a set of blocked answer agents.
     *
     * @since 2.15.0
     * @param array<string,string> $blocked Slug => label of the blocked agents.
     * @param string|null           $source  Where a block outside the crawler
     *                                       rules comes from, as
     *                                       answer_agent_block_outside_rules()
     *                                       reports it. Null reads it.
     * @param bool|null             $googlebot_outlives_fix Whether a Googlebot
     *                                       block is still served after the
     *                                       fix, as
     *                                       googlebot_block_outlives_fix()
     *                                       reports it. Null reads it.
     * @return array
     */
    private function ai_crawler_access_outcome(array $blocked, ?string $source = null, ?bool $googlebot_outlives_fix = null): array {
        $label = __('AI answer engines can crawl your site', 'thinkrank');

        if (empty($blocked)) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('ChatGPT, Claude, Perplexity, Le Chat and Google Search with its AI Overviews can all reach your content and cite it.', 'thinkrank'),
            ];
        }

        $names = implode(', ', $blocked);

        // The fix only sets the answer engines to Allow in ThinkRank's crawler
        // rules. A block from anywhere else outlives it, so Fix is offered
        // only when the rules are the whole cause (#1248).
        if (null === $source) {
            $source = $this->answer_agent_block_outside_rules();
        }

        // A Googlebot block is the bigger problem by far: it takes the site
        // out of Google Search itself, and AI Overviews with it. It is
        // usually a staging block left in place, so the remedy is the site
        // owner's: the one-click fix never writes a Googlebot rule.
        if (isset($blocked['googlebot'])) {
            $others = array_diff_key($blocked, ['googlebot' => true]);

            if (null === $googlebot_outlives_fix) {
                $googlebot_outlives_fix = $this->googlebot_block_outlives_fix();
            }

            return [
                'label'      => $label,
                'status'     => self::FAILED,
                'message'    => empty($others)
                    ? __('Your robots.txt blocks Googlebot, which removes your site from Google Search and from Google AI Overviews and AI Mode.', 'thinkrank')
                    : sprintf(
                        /* translators: %s: comma-separated crawler names. */
                        __('Your robots.txt blocks Googlebot, which removes your site from Google Search and from Google AI Overviews and AI Mode. It also blocks these AI answer engines: %s.', 'thinkrank'),
                        implode(', ', $others)
                    ),
                'how_to_fix' => __('Remove the "Disallow: /" rule that applies to Googlebot (or to every crawler, under "User-agent: *") from your robots.txt. Check the robots.txt content and the "Allow Search Engines" switch under Essential SEO → Crawling & AI Indexing → Robots.txt, "Search engine visibility" under Settings → Reading, and any robots.txt file in your site root. If this is a staging site, the block is intended.', 'thinkrank')
                    . (empty($others) ? '' : ' ' . $this->answer_agent_block_advice($source)),
                'value'      => $names,
                // Fix is offered only when it leaves every answer engine
                // allowed (#1248), Googlebot included. It never writes a
                // Googlebot rule, so that is only when the Googlebot block
                // sits in a ThinkRank robots.txt file its sync rewrites, a
                // stale "User-agent: *" block, say. Offering it whenever
                // the other engines were rule-blocked saved their rules and
                // then failed on Googlebot.
                'can_auto_fix' => !empty($others) && '' === $source && !$googlebot_outlives_fix,
            ];
        }

        // Every one of them blocked is a different situation from one stray
        // rule: the site cannot appear in AI answers at all. Counted against
        // the agents the check actually knows, not the slug list: a slug
        // leaving AI_Crawlers can never be collected as blocked, so comparing
        // with the list would make this branch quietly unreachable. Googlebot
        // is not blocked here, so it is left out of the count.
        $known = count(array_diff_key($this->known_answer_agents(), ['googlebot' => true]));
        $all   = $known > 0 && count($blocked) >= $known;

        return [
            'label'        => $label,
            'status'       => $all ? self::FAILED : self::WARNING,
            'message'      => $all
                /* translators: %s: comma-separated crawler names. */
                ? sprintf(__('Your robots.txt blocks every AI answer engine (%s), so your pages cannot be cited in AI answers at all.', 'thinkrank'), $names)
                /* translators: %s: comma-separated crawler names. */
                : sprintf(__('Your robots.txt blocks these AI answer engines: %s. Their assistants cannot read or cite your pages.', 'thinkrank'), $names),
            'how_to_fix'   => $this->answer_agent_block_advice($source),
            'value'        => $names,
            'can_auto_fix' => '' === $source,
        ];
    }

    /**
     * Where an answer-engine block comes from, when the crawler rules are not
     * the whole cause.
     *
     * Reads what is still served after the fix
     * (answer_agent_state_after_fix()), with the crawler rules region taken
     * out because the fix leaves no answer engine in it. Googlebot is not
     * counted here; googlebot_block_outlives_fix() answers for it.
     *
     * @since 2.17.0
     * @return string Empty when the fix lifts every answer-engine block
     *                other than Googlebot's.
     *                Otherwise `file` (a robots.txt ThinkRank did not write),
     *                `blog_public`, `allow_search_engines` or `custom` (the
     *                robots.txt content, or a rule another plugin adds).
     */
    private function answer_agent_block_outside_rules(): string {
        [$source, $still] = $this->answer_agent_state_after_fix();

        if ('' !== $source) {
            return $source;
        }

        // Googlebot is left out: the check reports a Googlebot block on its
        // own (#914), and googlebot_block_outlives_fix() answers for it.
        unset($still['googlebot']);

        return empty($still) ? '' : 'custom';
    }

    /**
     * Whether a Googlebot block in the served robots.txt is still served
     * after the AI crawler fix.
     *
     * The fix never writes a Googlebot rule. It lifts a Googlebot block only
     * when the block sits in a robots.txt file ThinkRank wrote that its sync
     * rewrites or removes. Anywhere else the fix could only save the other
     * rules and then fail on Googlebot, so Fix is not offered (review on
     * #943).
     *
     * @since 2.20.1
     * @return bool False when Googlebot is not blocked now.
     */
    private function googlebot_block_outlives_fix(): bool {
        if (!isset($this->blocked_answer_agent_map()['googlebot'])) {
            return false;
        }

        [$source, $still] = $this->answer_agent_state_after_fix();

        // Every other source (a file ThinkRank did not write, the Reading
        // setting, the Allow Search Engines switch) blocks every crawler.
        return '' !== $source || isset($still['googlebot']);
    }

    /**
     * What the fix leaves served: a site-wide source it cannot lift, or the
     * answer agents the robots.txt still disallows after it.
     *
     * Mirrors what the fix does: it saves the answer engines as Allow and
     * syncs the physical file, which rewrites a file ThinkRank wrote under
     * robots management and removes one it wrote outside it.
     *
     * @since 2.20.1
     * @return array{0: string, 1: array<string,string>} `file`, `blog_public`,
     *         `allow_search_engines` or '' first; then slug => label of the
     *         agents still blocked, empty when the first is not ''.
     */
    private function answer_agent_state_after_fix(): array {
        if (!class_exists('ThinkRank\\SEO\\Site_Identity_Manager')) {
            return ['', []];
        }

        $manager  = new Site_Identity_Manager();
        $settings = $manager->get_settings('site');

        if (file_exists(ABSPATH . 'robots.txt')) {
            if (!$manager->robots_file_written_by_thinkrank()) {
                return ['file', []];
            }

            if (empty($settings['robots_txt_enabled'])) {
                // The sync removes a file ThinkRank wrote once it no longer
                // manages robots.txt, and WordPress serves its default.
                return ['', []];
            }
        }

        // A site-wide block renders `Disallow: /` for everyone and leaves the
        // crawler rules out of the file entirely.
        if (!get_option('blog_public')) {
            return ['blog_public', []];
        }

        if (empty($settings['allow_search_engines'] ?? true)) {
            return ['allow_search_engines', []];
        }

        $after_fix = $manager->strip_ai_crawler_block($manager->render_robots_txt_file());

        return ['', $this->answer_agents_blocked_in($after_fix)];
    }

    /**
     * What to change for an answer-engine block, by where it comes from.
     *
     * @since 2.17.0
     * @param string $source Output of answer_agent_block_outside_rules().
     * @return string
     */
    private function answer_agent_block_advice(string $source): string {
        switch ($source) {
            case 'file':
                return __('The robots.txt file in your site root blocks them. Your web server serves that file directly, so ThinkRank\'s crawler rules do not apply while it is there. Edit or remove it.', 'thinkrank');

            case 'blog_public':
                return __('Your site is set to discourage search engines, so robots.txt blocks every crawler. Untick "Discourage search engines from indexing this site" under Settings → Reading.', 'thinkrank');

            case 'allow_search_engines':
                return __('ThinkRank\'s Allow Search Engines setting is off, so robots.txt blocks every crawler. Turn it on under Essential SEO → Crawling and AI Indexing → Robots.txt.', 'thinkrank');

            case 'custom':
                return __('Your robots.txt content blocks them outside the AI crawler rules, for example with a "User-agent: *" group that disallows "/". Remove that rule under Essential SEO → Crawling and AI Indexing → Robots.txt.', 'thinkrank');

            default:
                return __('Under Essential SEO → Crawling & AI Indexing → Robots.txt, set the answer-engine crawlers to Allow. Blocking the training crawlers (GPTBot, ClaudeBot, CCBot) or Google-Extended is a separate choice and does not cost you citations in ChatGPT, Claude, Perplexity or Le Chat.', 'thinkrank');
        }
    }

    /**
     * The answer-engine crawlers the served robots.txt disallows entirely.
     *
     * Public so the one-click fix can re-ask the question after writing the
     * rules, rather than reporting a success the served file contradicts.
     *
     * @since 2.5.0
     * @return string[] Crawler labels, empty when all are allowed.
     */
    public function blocked_answer_agents(): array {
        return array_values($this->blocked_answer_agent_map());
    }

    /**
     * The answer-engine crawlers the served robots.txt disallows entirely,
     * keyed by slug so a caller can tell Googlebot from the rest.
     *
     * @since 2.15.0
     * @return array<string,string> Slug => crawler label.
     */
    private function blocked_answer_agent_map(): array {
        if (!class_exists('ThinkRank\\SEO\\Site_Identity_Manager') || !class_exists('ThinkRank\\SEO\\AI_Crawlers')) {
            return [];
        }

        $effective = (new Site_Identity_Manager())->get_effective_robots_txt();

        return $this->answer_agents_blocked_in((string) ($effective['content'] ?? ''));
    }

    /**
     * The answer-engine crawlers a robots.txt body disallows entirely.
     *
     * @since 2.17.0
     * @param string $body Robots.txt content.
     * @return array<string,string> Slug => crawler label, empty when all are allowed.
     */
    private function answer_agents_blocked_in(string $body): array {
        if (!class_exists('ThinkRank\\SEO\\AI_Crawlers')) {
            return [];
        }

        $groups = self::parse_robots_disallow_all($body);

        if (empty($groups)) {
            return [];
        }

        $blocked = [];

        foreach ($this->known_answer_agents() as $slug => $agent) {
            $token = strtolower((string) $agent['token']);
            // A group naming the agent wins over the wildcard group, which is
            // how robots.txt precedence works: the most specific matching
            // group is the only one that applies.
            $denied = array_key_exists($token, $groups) ? $groups[$token] : ($groups['*'] ?? false);

            if ($denied) {
                $blocked[$slug] = $agent['label'];
            }
        }

        return $blocked;
    }

    /**
     * The answer-engine crawlers the AI_Crawlers registry actually knows,
     * plus Googlebot from SEARCH_ANSWER_AGENTS.
     *
     * The slug list is ThinkRank's editorial position on which crawlers decide
     * whether a site can be cited; the registry is what carries their tokens
     * and labels. Everything that counts answer engines counts these, so a slug
     * that ever leaves the registry drops out of the check and its totals
     * together instead of skewing one against the other.
     *
     * @since 2.5.0
     * @return array<string,array> Registry entries keyed by slug.
     */
    private function known_answer_agents(): array {
        if (!class_exists('ThinkRank\\SEO\\AI_Crawlers')) {
            return [];
        }

        $agents = AI_Crawlers::all() + self::SEARCH_ANSWER_AGENTS;
        $known  = [];

        foreach (self::GEO_ANSWER_AGENTS as $slug) {
            if (isset($agents[$slug]['token'], $agents[$slug]['label'])) {
                $known[$slug] = $agents[$slug];
            }
        }

        return $known;
    }

    /**
     * Map a robots.txt body to `user-agent => disallows everything`.
     *
     * Consecutive `User-agent:` lines open one shared group, so the agents
     * listed above a `Disallow: /` all inherit it. An agent that appears with
     * narrower rules is recorded as false rather than omitted — otherwise it
     * would fall through to the wildcard group it is meant to override.
     *
     * Public and static so the robots.txt optimisation warning
     * (Site_Identity_Manager::optimize_robots_txt()) reads a body the same
     * way this check does, rather than with a regex of its own (#999).
     *
     * @since 2.5.0
     * @since 2.19.0 Public and static.
     * @param string $body Robots.txt content.
     * @return array<string,bool>
     */
    public static function parse_robots_disallow_all(string $body): array {
        $groups  = [];
        $current = [];
        // Whether the next `User-agent:` continues this group or opens a new
        // one. Rules close a group; another agent line before any rule does not.
        $collecting = true;

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*/', '', $line));

            if ('' === $line || false === strpos($line, ':')) {
                continue;
            }

            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field           = strtolower($field);

            if ('user-agent' === $field) {
                if (!$collecting) {
                    $current    = [];
                    $collecting = true;
                }

                $agent = strtolower($value);
                if ('' !== $agent) {
                    $current[] = $agent;
                    if (!isset($groups[$agent])) {
                        $groups[$agent] = false;
                    }
                }

                continue;
            }

            $collecting = false;

            if ('disallow' === $field && self::disallow_blocks_everything($value)) {
                foreach ($current as $agent) {
                    $groups[$agent] = true;
                }
            }
        }

        return $groups;
    }

    /**
     * Whether a `Disallow:` value matches every URL on the site.
     *
     * `/` is the canonical full block; `/*` is the same instruction written
     * for a wildcard-aware crawler, and every answer engine on the list is
     * one. A value is a path pattern in which `*` matches any run of
     * characters, so a bare `*` (and `**`, `/**`) matches every path too, and
     * Google's parser treats it that way. Recognising only `/` and `/*`
     * reported a site that blocked everyone with `Disallow: *` as reachable
     * by every answer engine (#890).
     *
     * A trailing `$` anchors the pattern to the end of the URL. After a `*`
     * it changes nothing, since "any run of characters, then the end" still
     * matches every path, so `*$` and `/*$` are full blocks as well. Without
     * a `*` it narrows the match: `/$` is the home page only, and `/*.pdf$`
     * is PDFs only, so neither counts.
     *
     * An empty value means "allow everything" and must never count as a
     * block, so it is rejected here rather than left to the caller.
     *
     * `Allow:` lines are deliberately not weighed against this: a full
     * robots.txt evaluator with longest-match precedence is a separate change.
     *
     * @since 2.14.2
     * @param string $value Trimmed `Disallow:` value, comment already removed.
     * @return bool
     */
    private static function disallow_blocks_everything(string $value): bool {
        if ('' === $value) {
            return false;
        }

        // Optional leading slash, then either nothing (`/`) or a run of `*`
        // with an optional end anchor (`*`, `/*`, `/*$`, `**$`). A `$` with
        // no `*` before it never matches here, so `/$` stays a partial block.
        return 1 === preg_match('#^/?(?:\*+\$?)?$#', $value);
    }

    /**
     * /llms.txt should be published — it is the one file whose entire purpose
     * is telling an AI assistant what this site is and what to read.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_llms_txt(): array {
        $label = __('llms.txt is published', 'thinkrank');

        if (!class_exists('ThinkRank\\SEO\\LLMs_Txt_Manager')) {
            return [
                'label'   => $label,
                'status'  => self::WARNING,
                'message' => __('The llms.txt module is unavailable, so this could not be checked.', 'thinkrank'),
            ];
        }

        $manager = new LLMs_Txt_Manager();

        // Switched off is the site owner's decision, which the rest of the
        // plugin respects (serve_llms_txt() never resurrects the file for a
        // site that turned the feature off). Failing the check for it cost
        // the site the check's whole weight for a choice it made (#1288).
        if (!self::llms_txt_enabled($manager)) {
            return [
                'label'   => $label,
                'status'  => self::NOT_APPLICABLE,
                'message' => __('llms.txt is turned off in ThinkRank, so this check is not scored.', 'thinkrank'),
            ];
        }

        if ($manager->is_published()) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('Your llms.txt is published, so AI assistants have a summary of your site and its key pages.', 'thinkrank'),
                'value'   => home_url('/llms.txt'),
            ];
        }

        return [
            'label'      => $label,
            'status'     => self::FAILED,
            'message'    => __('No llms.txt is published. It is the file AI assistants read to learn what your site is about and which pages matter.', 'thinkrank'),
            'how_to_fix' => __('Fill in the fields under Essential SEO → Crawling & AI Indexing → LLMs.txt and publish it.', 'thinkrank'),
        ];
    }

    /**
     * Whether the site has the llms.txt feature switched on.
     *
     * The stored switch; a site that never saved the setting has the default,
     * which is on.
     *
     * @since 2.18.1
     *
     * @param LLMs_Txt_Manager $manager LLMs.txt manager.
     * @return bool
     */
    public static function llms_txt_enabled(LLMs_Txt_Manager $manager): bool {
        try {
            $settings = $manager->get_settings('site');
        } catch (\Throwable $e) {
            return true;
        }

        return !is_array($settings) || !array_key_exists('enabled', $settings) || !empty($settings['enabled']);
    }

    /**
     * Answer-shaped schema — FAQ, HowTo or Q&A — is what lets an engine lift a
     * question and its answer as a pair instead of guessing at prose.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_answer_ready_schema(): array {
        $label = __('Answer-ready structured data', 'thinkrank');

        if ($this->has_answer_schema()) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('Your site publishes FAQ, How-To or Q&A structured data, which AI answers can quote question-and-answer pairs from directly.', 'thinkrank'),
            ];
        }

        // Only advise FAQ/HowTo markup where there is question-and-answer
        // content to mark up. This used to be assigned unconditionally and
        // reused by both branches below, so a site of ordinary articles was
        // told to enable FAQPage — and a user who follows that gets FAQPage
        // schema with an empty or invented mainEntity, which is the failure
        // #494 documents. The check is allowed to report the gap; it is not
        // allowed to recommend manufacturing the content (#686).
        $how_to_fix = $this->site_has_qa_content()
            ? __('Add a ThinkRank FAQ or How-To block, widget or element to the pages that answer questions, or enable the FAQPage / HowTo schema types under Essential SEO → Schema.', 'thinkrank')
            : __('Only mark up question-and-answer content you already publish. If this site does not answer discrete questions, answer-shaped schema does not apply and there is nothing to fix here.', 'thinkrank');

        // Article/WebPage schema still tells an engine what the page is; the
        // gap is the answer pairing, not structured data as a whole.
        if ($this->schema_is_output()) {
            return [
                'label'      => $label,
                'status'     => self::WARNING,
                'message'    => __('Your pages publish Article or WebPage structured data, but no FAQ, How-To or Q&A schema. Those are the types AI answers quote from.', 'thinkrank'),
                'how_to_fix' => $how_to_fix,
            ];
        }

        return [
            'label'      => $label,
            'status'     => self::FAILED,
            'message'    => __('Your pages publish no structured data at all, so an AI assistant has to infer what each page is from its prose.', 'thinkrank'),
            'how_to_fix' => $how_to_fix,
        ];
    }

    /**
     * Whether the site plausibly publishes question-and-answer content.
     *
     * Deliberately a different question from has_answer_schema(). That one asks
     * "does ThinkRank emit answer markup?", which is what the check reports on.
     * This one asks "is there anything here that answer markup would describe?",
     * which is what decides whether recommending it is sound advice — and it has
     * to see content ThinkRank did not author, because an FAQ built with a page
     * builder's own accordion is still an FAQ (#686).
     *
     * Any one signal is enough; all of them are bounded.
     *
     * @since 2.7.0
     * @return bool
     */
    private function site_has_qa_content(): bool {
        if (null !== $this->site_has_qa_content) {
            return $this->site_has_qa_content;
        }

        $this->site_has_qa_content = $this->qa_content_markers_exist()
            || $this->sample_has_question_headings();

        return $this->site_has_qa_content;
    }

    /**
     * Q&A markers in stored content or builder trees, site-wide.
     *
     * Two bounded queries rather than a walk over the content sample: the
     * sample is the 100 most recent indexable items, so a site whose only FAQ
     * lives further back than that, or on a noindexed page, answered "no
     * answer content" while publishing exactly that (#686).
     *
     * @since 2.7.0
     * @return bool
     */
    private function qa_content_markers_exist(): bool {
        global $wpdb;

        // Block markup and core's details/summary block, in any public type.
        $content_markers = ['wp:thinkrank/faq', 'wp:thinkrank/howto', 'wp:details'];
        $clauses         = [];
        $values          = [];

        foreach ($content_markers as $marker) {
            $clauses[] = 'p.post_content LIKE %s';
            $values[]  = '%' . $wpdb->esc_like($marker) . '%';
        }

        // The OR list is one '%s' per entry in a fixed class-level marker list,
        // so its length varies but its content never comes from input; every
        // value goes through prepare(). phpcs cannot see that, and this is the
        // usual variable-length-IN exemption.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $found = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->posts} p
                  WHERE p.post_status = 'publish'
                    AND (" . implode(' OR ', $clauses) . ')
                  LIMIT 1',
                ...$values
            )
        );
        // phpcs:enable

        if (1 === $found) {
            return true;
        }

        // Builder trees: ThinkRank's own elements, and the builders' generic
        // accordion/toggle/FAQ elements, which are what a non-ThinkRank FAQ
        // is actually built from. Only layouts the visitor is served count.
        $meta_keys = self::site_wide_builder_meta_keys();

        if (empty($meta_keys)) {
            return false;
        }

        $markers = array_merge(
            [self::ANSWER_FAQ_NAME, self::ANSWER_HOWTO_NAME],
            self::GENERIC_QA_ELEMENT_MARKERS
        );

        $key_placeholders = implode(', ', array_fill(0, count($meta_keys), '%s'));
        $marker_clauses   = [];
        $marker_values    = [];

        foreach ($markers as $marker) {
            $marker_clauses[] = 'pm.meta_value LIKE %s';
            $marker_values[]  = '%' . $wpdb->esc_like($marker) . '%';
        }

        [$gate_sql, $gate_values] = self::builder_layout_renders_sql('pm');

        // Same exemption: both placeholder runs are sized from fixed lists —
        // the builder meta keys and the marker list — and every value is
        // prepared.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $found = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->postmeta} pm
                   INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                  WHERE p.post_status = 'publish'
                    AND pm.meta_key IN ({$key_placeholders})
                    AND (" . implode(' OR ', $marker_clauses) . ")
                    {$gate_sql}
                  LIMIT 1",
                ...array_merge($meta_keys, $marker_values, $gate_values)
            )
        );
        // phpcs:enable

        return 1 === $found;
    }

    /**
     * Whether the sampled content asks questions in its headings.
     *
     * The weakest signal and the last one tried: prose that poses questions is
     * content answer markup could describe, even where nothing has been marked
     * up yet. Runs over the existing sample, so it costs nothing extra.
     *
     * @since 2.7.0
     * @return bool
     */
    private function sample_has_question_headings(): bool {
        foreach ($this->get_content_sample() as $row) {
            $content = (string) ($row['content'] ?? '');

            if ('' === $content) {
                continue;
            }

            if (!preg_match_all('/<h[2-4][^>]*>(.*?)<\/h[2-4]>/is', $content, $headings)) {
                continue;
            }

            // The question mark the editor card reads (#1631): a heading that
            // ends in a full-width or Arabic one is as much a question as one
            // that ends in `?`. The mark is required here, unlike the card's
            // check, because this gate decides whether FAQ markup is advice.
            foreach ($headings[1] as $heading) {
                if (Answer_Readiness::ends_with_question_mark(Answer_Readiness::content_to_text((string) $heading))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the site publishes FAQ / HowTo / Q&A structured data.
     *
     * Three sources, because three things emit it: the Schema Management
     * System's enabled types, a per-post-type schema_type in Global SEO, and
     * ThinkRank's own FAQ/HowTo blocks, which output their schema from the
     * block itself with nothing to configure.
     *
     * @since 2.5.0
     * @return bool
     */
    private function has_answer_schema(): bool {
        $answer_types = ['faqpage', 'faq', 'howto', 'qapage'];

        if (class_exists('ThinkRank\\SEO\\Schema_Management_System')) {
            $settings = (new Schema_Management_System())->get_settings('site', null);

            if (is_array($settings) && !empty($settings['enabled'])) {
                $enabled = $settings['enabled_schema_types'] ?? [];
                if (is_array($enabled)) {
                    foreach ($enabled as $type) {
                        if (in_array(strtolower((string) $type), $answer_types, true)) {
                            return true;
                        }
                    }
                }
            }
        }

        $global = get_option('thinkrank_global_seo_settings', []);
        if (is_array($global)) {
            foreach ($global as $per_type) {
                $type = is_array($per_type) ? strtolower((string) ($per_type['schema_type'] ?? '')) : '';
                if ('' !== $type && in_array($type, $answer_types, true)) {
                    return true;
                }
            }
        }

        // The blocks carry their own schema, so a single page using one is a
        // true positive even with every schema setting untouched.
        foreach ($this->get_content_sample() as $row) {
            if ($this->has_answer_content((int) ($row['id'] ?? 0), (string) $row['content'])) {
                return true;
            }
        }

        // ...and again beyond the sample, which is the 100 most recent
        // indexable items. A site whose only FAQ lived outside the sample
        // reported no answer schema while ThinkRank was publishing exactly
        // that (#686). Added alongside the
        // walk above rather than replacing it: the sample is already loaded and
        // resolves Bricks trees, so it stays the primary source and this only
        // extends the reach.
        foreach ($this->answer_content_candidates() as $post_id => $content) {
            if ($this->has_answer_content($post_id, $content)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Posts that might carry a ThinkRank FAQ / How-To, from anywhere on the site.
     *
     * Narrowed in SQL to posts whose content or builder meta names one of
     * ThinkRank's answer surfaces, so the per-post confirmation below runs over
     * a handful of rows rather than the whole site.
     *
     * @since 2.7.0
     * @return array<int,string> Post id => raw content.
     */
    private function answer_content_candidates(): array {
        global $wpdb;

        $markers = [self::ANSWER_FAQ_NAME, self::ANSWER_HOWTO_NAME, 'wp:thinkrank/faq', 'wp:thinkrank/howto'];

        $content_clauses = [];
        $content_values  = [];
        foreach ($markers as $marker) {
            $content_clauses[] = 'p.post_content LIKE %s';
            $content_values[]  = '%' . $wpdb->esc_like($marker) . '%';
        }

        $meta_keys = self::site_wide_builder_meta_keys();
        $meta_sql  = '';
        $values    = $content_values;

        if (!empty($meta_keys)) {
            $meta_clauses = [];
            $meta_values  = [];
            foreach (array_merge($markers, self::THIRD_PARTY_FAQ_MARKERS) as $marker) {
                $meta_clauses[] = 'pm.meta_value LIKE %s';
                $meta_values[]  = '%' . $wpdb->esc_like($marker) . '%';
            }

            [$gate_sql, $gate_values] = self::builder_layout_renders_sql('pm');

            $key_placeholders = implode(', ', array_fill(0, count($meta_keys), '%s'));
            $meta_sql         = " OR EXISTS (
                       SELECT 1 FROM {$wpdb->postmeta} pm
                        WHERE pm.post_id = p.ID
                          AND pm.meta_key IN ({$key_placeholders})
                          AND (" . implode(' OR ', $meta_clauses) . ")
                          {$gate_sql}
                   )";
            $values = array_merge($content_values, $meta_keys, $meta_values, $gate_values);
        }

        $values[] = self::CONTENT_SAMPLE_SIZE;

        // Same exemption as qa_content_markers_exist(): the clause lists are
        // sized from fixed marker and meta-key lists, and every value is
        // prepared.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_content FROM {$wpdb->posts} p
                  WHERE p.post_status = 'publish'
                    AND ((" . implode(' OR ', $content_clauses) . ")
                         {$meta_sql})
                  ORDER BY p.post_date DESC
                  LIMIT %d",
                ...$values
            ),
            ARRAY_A
        );
        // phpcs:enable

        $candidates = [];
        foreach ((array) $rows as $row) {
            $candidates[(int) $row['ID']] = (string) $row['post_content'];
        }

        return $candidates;
    }

    /**
     * Whether one post carries a ThinkRank FAQ or How-To that emits schema,
     * or a FAQPage another producer prints (#1607).
     *
     * Four surfaces, because `Schema_Graph` collects from four: the Gutenberg
     * block in `post_content`, the Elementor widget, the Bricks element and the
     * Beaver Builder module — the last three living in postmeta. Reading only
     * the block would tell a site whose FAQs are built in a page builder that it
     * publishes no FAQ schema while the graph is publishing exactly that.
     *
     * @since 2.5.0
     * @param int    $post_id Post to inspect; 0 skips the builder surfaces.
     * @param string $content Raw post content.
     * @return bool
     */
    private function has_answer_content(int $post_id, string $content): bool {
        if (false !== strpos($content, 'wp:thinkrank/faq')
            || false !== strpos($content, 'wp:thinkrank/howto')) {
            return true;
        }

        if ($post_id <= 0) {
            return false;
        }

        // Elementor stores its tree as JSON, so the widget name appears verbatim.
        // Read only while Elementor renders the post: the tree survives
        // switching the page back to the block editor (#945).
        $elementor = self::builder_layout_renders($post_id, '_elementor_data')
            ? get_post_meta($post_id, '_elementor_data', true)
            : '';
        if (is_string($elementor)
            && (false !== strpos($elementor, '"' . self::ANSWER_FAQ_NAME . '"')
                || false !== strpos($elementor, '"' . self::ANSWER_HOWTO_NAME . '"'))) {
            return true;
        }

        // Bricks: the tree it will actually render, resolved the same way
        // Schema_Graph resolves it, so templates and components are covered.
        if ($this->bricks_has_answer_element($post_id)) {
            return true;
        }

        // Beaver Builder keeps its layout in postmeta as a map of node objects.
        // Read only while Beaver renders the post, for the same reason (#945).
        $layout = self::builder_layout_renders($post_id, '_fl_builder_data')
            ? get_post_meta($post_id, '_fl_builder_data', true)
            : [];
        if (is_array($layout)) {
            foreach ($layout as $node) {
                $settings = is_object($node) ? ($node->settings ?? null) : ($node['settings'] ?? null);
                $settings = is_object($settings) ? get_object_vars($settings) : $settings;
                $type     = is_array($settings) ? (string) ($settings['type'] ?? '') : '';

                if (self::ANSWER_FAQ_NAME === $type || self::ANSWER_HOWTO_NAME === $type) {
                    return true;
                }
            }
        }

        // Oxygen and Breakdance were missing entirely, so a ThinkRank FAQ
        // element placed inside one of those pages reported no answer schema
        // while the page was publishing exactly that (#686). Builder_Content
        // already knows every key involved — Oxygen 6 is Breakdance under the
        // hood, and older releases used two other keys — so ask it rather than
        // keeping a second list that can drift.
        foreach (self::rendered_builder_meta_keys() as $meta_key) {
            if ('_fl_builder_data' === $meta_key || '_elementor_data' === $meta_key) {
                continue; // Handled above, in their own storage shapes.
            }

            $stored = get_post_meta($post_id, $meta_key, true);

            if (self::blob_names_answer_element($stored)) {
                return true;
            }
        }

        // A FAQPage printed by the page builder or another plugin is answer
        // schema too, and asking the owner to add ThinkRank's FAQ beside it
        // would publish the same questions twice (#1607).
        $post = get_post($post_id);

        return $post instanceof \WP_Post
            && class_exists('ThinkRank\\Frontend\\Schema_Graph')
            && \ThinkRank\Frontend\Schema_Graph::has_third_party_faqpage($post);
    }

    /**
     * Builder meta keys, or [] when Builder_Content is unavailable.
     *
     * Mirrors the defensive load in bricks_has_answer_element(): the analyzer
     * must degrade to "no answer content found" on a partial checkout rather
     * than fatal mid-audit.
     *
     * @since 2.7.0
     * @return string[]
     */
    private static function builder_meta_keys(): array {
        if (!class_exists('ThinkRank\\SEO\\Builder_Content')) {
            $file = THINKRANK_PLUGIN_DIR . 'includes/seo/class-builder-content.php';
            if (!file_exists($file)) {
                return [];
            }
            require_once $file;
        }

        return Builder_Content::builder_meta_keys();
    }

    /**
     * Builder meta keys that can hold the published page.
     *
     * {@see builder_meta_keys()} without the unpublished draft keys, which
     * Builder_Content lists because the word-count index watches them, not
     * because they are ever served (#945).
     *
     * @since 2.14.2
     * @return string[]
     */
    private static function rendered_builder_meta_keys(): array {
        return array_values(array_diff(self::builder_meta_keys(), self::UNPUBLISHED_BUILDER_META_KEYS));
    }

    /**
     * Builder meta keys the site-wide answer queries search.
     *
     * {@see rendered_builder_meta_keys()} plus Bricks' content key. Bricks is
     * kept off Builder_Content's list, which the word-count index watches, and
     * the per-post check resolves its tree through Builder_Content::bricks_tree()
     * instead, so the site-wide queries used to never look at a Bricks page: a
     * ThinkRank FAQ element or an FAQ-schema accordion on a Bricks page outside
     * the content sample went uncounted (#1762).
     *
     * Only the post's own tree is searched. A Bricks page that renders a
     * content template or a component holds the element on another post, and
     * is still only found through the sample.
     *
     * @since 2.25.1
     * @return string[]
     */
    private static function site_wide_builder_meta_keys(): array {
        $keys   = self::rendered_builder_meta_keys();
        $bricks = self::bricks_layout_keys();

        if (null !== $bricks && !in_array($bricks[0], $keys, true)) {
            $keys[] = $bricks[0];
        }

        return $keys;
    }

    /**
     * Bricks' content and editor-mode meta keys, or null when Builder_Content
     * is unavailable.
     *
     * @since 2.25.1
     * @return array{0:string,1:string}|null
     */
    private static function bricks_layout_keys(): ?array {
        if (empty(self::builder_meta_keys())) {
            return null; // Builder_Content could not be loaded.
        }

        return [Builder_Content::bricks_meta_key(), Builder_Content::bricks_editor_mode_key()];
    }

    /**
     * Whether a builder layout key holds what the visitor is served.
     *
     * The answer-content readers' guard for #945. Builder_Content gains the
     * same guards for its resolver in #910, and once that lands this can ask
     * it instead; until then it reads the builders' own flags, exactly as
     * FAQ_Content::builder() does.
     *
     * @since 2.14.2
     * @param int    $post_id  Post being inspected.
     * @param string $meta_key Builder meta key about to be read.
     * @return bool
     */
    private static function builder_layout_renders(int $post_id, string $meta_key): bool {
        if (in_array($meta_key, self::UNPUBLISHED_BUILDER_META_KEYS, true)) {
            return false;
        }

        if (!isset(self::FLAGGED_BUILDER_LAYOUTS[$meta_key])) {
            return true;
        }

        [$flag, $on] = self::FLAGGED_BUILDER_LAYOUTS[$meta_key];
        $value       = get_post_meta($post_id, $flag, true);

        return null === $on ? !empty($value) : $on === (string) $value;
    }

    /**
     * {@see builder_layout_renders()} as an SQL condition on a postmeta row.
     *
     * The site-wide queries match markers in SQL with nothing confirming each
     * row in PHP afterwards, so the flag test has to happen there too. Rows
     * under any other key pass untouched. `!empty()` in PHP is false for '' and
     * '0', which is what the "any non-empty value" branch excludes.
     *
     * Bricks' content key counts unless the post's editor mode is `wordpress`,
     * the test Builder_Content::bricks_tree() applies before it reads the tree
     * (#1762).
     *
     * @since 2.14.2
     * @param string $alias Alias of the postmeta row being tested.
     * @return array{0:string,1:array<int,string>} ` AND (...)` clause and its values.
     */
    private static function builder_layout_renders_sql(string $alias): array {
        global $wpdb;

        $bricks  = self::bricks_layout_keys();
        $flagged = array_keys(self::FLAGGED_BUILDER_LAYOUTS);

        if (null !== $bricks) {
            $flagged[] = $bricks[0];
        }

        $clauses = [$alias . '.meta_key NOT IN (' . implode(', ', array_fill(0, count($flagged), '%s')) . ')'];
        $values  = $flagged;

        if (null !== $bricks) {
            $clauses[] = "({$alias}.meta_key = %s AND NOT EXISTS (
                           SELECT 1 FROM {$wpdb->postmeta} flag
                            WHERE flag.post_id = {$alias}.post_id
                              AND flag.meta_key = %s
                              AND LOWER(TRIM(flag.meta_value)) = %s
                       ))";
            $values[]  = $bricks[0];
            $values[]  = $bricks[1];
            // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Bricks' own stored meta value, compared lower-cased.
            $values[]  = 'wordpress';
        }

        foreach (self::FLAGGED_BUILDER_LAYOUTS as $meta_key => [$flag, $on]) {
            $test      = null === $on ? "flag.meta_value NOT IN ('', '0')" : 'flag.meta_value = %s';
            $clauses[] = "({$alias}.meta_key = %s AND EXISTS (
                           SELECT 1 FROM {$wpdb->postmeta} flag
                            WHERE flag.post_id = {$alias}.post_id
                              AND flag.meta_key = %s
                              AND {$test}
                       ))";
            $values[]  = $meta_key;
            $values[]  = $flag;

            if (null !== $on) {
                $values[] = $on;
            }
        }

        return [' AND (' . implode(' OR ', $clauses) . ')', $values];
    }

    /**
     * Whether a stored builder blob names a ThinkRank FAQ or How-To.
     *
     * The blob is a JSON tree for Breakdance/Oxygen 6 and a shortcode string
     * for Oxygen classic, so this matches on the element name appearing in the
     * serialized form rather than parsing each dialect.
     *
     * @since 2.7.0
     * @param mixed $stored Raw meta value.
     * @return bool
     */
    private static function blob_names_answer_element($stored): bool {
        if (is_array($stored)) {
            $stored = wp_json_encode($stored);
        }

        if (!is_string($stored) || '' === $stored) {
            return false;
        }

        return false !== strpos($stored, self::ANSWER_FAQ_NAME)
            || false !== strpos($stored, self::ANSWER_HOWTO_NAME);
    }

    /**
     * Whether a Bricks-rendered post holds a ThinkRank FAQ or How-To element.
     *
     * @since 2.5.0
     * @param int $post_id Post to inspect.
     * @return bool
     */
    private function bricks_has_answer_element(int $post_id): bool {
        if (!class_exists('ThinkRank\\SEO\\Builder_Content')) {
            $file = THINKRANK_PLUGIN_DIR . 'includes/seo/class-builder-content.php';
            if (!file_exists($file)) {
                return false;
            }
            require_once $file;
        }

        foreach (Builder_Content::bricks_tree($post_id) as $element) {
            $name = is_array($element) ? (string) ($element['name'] ?? '') : '';

            if (self::ANSWER_FAQ_NAME === $name || self::ANSWER_HOWTO_NAME === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pages should open with a short, self-contained answer an engine can lift.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_direct_answer(): array {
        return $this->coverage_check(
            __('Pages open with a direct answer', 'thinkrank'),
            static function (array $row): bool {
                return Answer_Readiness::has_direct_answer($row['content']);
            },
            /* translators: 1: matching posts, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages open with a concise, quotable answer.', 'thinkrank'),
            /* translators: 1: posts without one, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages do not open with a concise answer. AI assistants quote the first self-contained passage they find, and a long preamble gives them nothing to lift.', 'thinkrank'),
            __('Open each page with a 40–60 word paragraph that answers its title directly, before any background or introduction.', 'thinkrank'),
            __('No published, indexable content to check yet.', 'thinkrank')
        );
    }

    /**
     * Question-shaped H2/H3 headings map a page onto the questions people
     * actually ask an assistant.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_question_headings(): array {
        return $this->coverage_check(
            __('Headings phrased as questions', 'thinkrank'),
            static function (array $row): bool {
                return Answer_Readiness::has_question_heading($row['content']);
            },
            /* translators: 1: matching posts, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages use question-style headings.', 'thinkrank'),
            /* translators: 1: posts without one, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages have no question-style heading. Assistants match a user\'s question against your headings first.', 'thinkrank'),
            __('Phrase at least one H2 or H3 per page as the question it answers: "How does X work?" rather than "Overview".', 'thinkrank'),
            __('No published, indexable content to check yet.', 'thinkrank')
        );
    }

    /**
     * Lists and tables are the shapes an engine extracts most reliably.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_structured_content(): array {
        return $this->coverage_check(
            __('Content uses lists or tables', 'thinkrank'),
            static function (array $row): bool {
                return Answer_Readiness::has_structured_content($row['content']);
            },
            /* translators: 1: matching posts, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages present information in lists or tables.', 'thinkrank'),
            /* translators: 1: posts without one, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages are unbroken prose. Steps, comparisons and specifications are extracted far more reliably from a list or table.', 'thinkrank'),
            __('Break steps, comparisons and specifications out of the paragraphs into list or table blocks.', 'thinkrank'),
            __('No published, indexable content to check yet.', 'thinkrank')
        );
    }

    /**
     * Thin pages are not cited: there is nothing in them worth quoting.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_content_depth(): array {
        return $this->coverage_check(
            __('Pages have enough depth to cite', 'thinkrank'),
            function (array $row): bool {
                // The sampled post's resolved length from the word-count index
                // (#1309), judged by the threshold the editor panel uses (#677).
                return Answer_Readiness::has_depth_words($this->sample_word_count($row));
            },
            /* translators: 1: matching posts, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages have enough substance for an assistant to cite.', 'thinkrank'),
            /* translators: 1: thin posts, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages are under 300 words. An assistant with a choice of sources rarely quotes the thinnest one.', 'thinkrank'),
            __('Expand thin pages so each one answers its topic completely, or merge them into a page that does.', 'thinkrank'),
            __('No published, indexable content to check yet.', 'thinkrank')
        );
    }

    /**
     * Answer engines strongly prefer recently-revised sources.
     *
     * @since 2.5.0
     * @return array
     */
    public function check_content_freshness(): array {
        return $this->coverage_check(
            __('Content has been updated recently', 'thinkrank'),
            static function (array $row): bool {
                return Answer_Readiness::is_fresh((int) $row['modified']);
            },
            /* translators: 1: matching posts, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages were revised within the last year.', 'thinkrank'),
            /* translators: 1: stale posts, 2: sampled posts. */
            __('%1$d of your %2$d most recent pages have not been revised in over a year. AI answers favour sources that look current.', 'thinkrank'),
            __('Review your most important pages, update what has changed, and save them so their modified date reflects the revision.', 'thinkrank'),
            __('No published, indexable content to check yet.', 'thinkrank')
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Agentic browsing (rendered pages)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Every link and button an agent can name.
     *
     * The oldest accessibility rule there is, asked on behalf of a machine:
     * an agent driving a page reads the accessibility tree, so a link whose
     * whole content is an icon font glyph is a link to nowhere describable.
     * Lighthouse 13.3.0 put it in its Agentic Browsing category; a screen
     * reader has had the same complaint for twenty years.
     *
     * @since 2.21.3
     * @return array Empty when no page could be read, which skips the check.
     */
    public function check_agent_element_names(): array {
        $label  = __('Links and buttons have names an agent can read', 'thinkrank');
        $sample = $this->get_agent_sample();

        if ([] === $sample['pages']) {
            return [];
        }

        $total   = (int) $sample['interactive'];
        $unnamed = (int) $sample['unnamed_total'];
        $pages   = count($sample['pages']);

        if (0 === $total) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => __('The sampled pages have no links or buttons to check.', 'thinkrank'),
            ];
        }

        if (0 === $unnamed) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => sprintf(
                    /* translators: 1: interactive elements checked, 2: pages sampled. */
                    _n(
                        'All %1$d links and buttons on the %2$d sampled page have a name.',
                        'All %1$d links and buttons across the %2$d sampled pages have a name.',
                        $pages,
                        'thinkrank'
                    ),
                    $total,
                    $pages
                ),
                'value'   => $this->agent_findings($sample, ['unnamed']),
            ];
        }

        // A single unnamed control in a header repeats on every page of the
        // site, so the proportion matters more than the count: a tenth of the
        // page's controls being unreadable is a different problem from one.
        $share  = ($unnamed / max(1, $total)) * 100;
        $status = $share >= 10 ? self::FAILED : self::WARNING;

        return [
            'label'    => $label,
            'status'   => $status,
            'message'  => sprintf(
                /* translators: 1: unnamed elements, 2: elements checked, 3: pages sampled. */
                __('%1$d of %2$d links and buttons across %3$d sampled pages have no name. An agent or screen reader cannot tell what they do.', 'thinkrank'),
                $unnamed,
                $total,
                $pages
            ),
            'how_to_fix' => __('Give each one words. Add visible text, or an aria-label on the element, or alt text on the image inside it. An icon on its own is not a name.', 'thinkrank'),
            'value'      => $this->agent_findings($sample, ['unnamed']),
            'affected_posts' => $this->agent_affected_posts($sample, 'unnamed'),
        ];
    }

    /**
     * Interactive elements the accessibility tree cannot see.
     *
     * Two defects reported together because they have one cause and one fix:
     * a control inside `aria-hidden="true"` that the keyboard can still reach
     * is focused with nothing read out, and an `aria-labelledby` naming an id
     * that is not on the page leaves the browser to concatenate nothing. Both
     * are markup that says a thing has a name when it does not.
     *
     * @since 2.21.3
     * @return array Empty when no page could be read, which skips the check.
     */
    public function check_agent_hidden_interactive(): array {
        $label  = __('No interactive element is hidden from agents', 'thinkrank');
        $sample = $this->get_agent_sample();

        if ([] === $sample['pages']) {
            return [];
        }

        $hidden   = (int) $sample['hidden_total'];
        $dangling = (int) $sample['dangling_total'];
        $pages    = count($sample['pages']);

        if (0 === $hidden && 0 === $dangling) {
            return [
                'label'   => $label,
                'status'  => self::PASSED,
                'message' => sprintf(
                    /* translators: %d: pages sampled. */
                    _n(
                        'Nothing interactive is hidden from the accessibility tree on the %d sampled page.',
                        'Nothing interactive is hidden from the accessibility tree across the %d sampled pages.',
                        $pages,
                        'thinkrank'
                    ),
                    $pages
                ),
                'value'   => $this->agent_findings($sample, ['hidden', 'dangling']),
            ];
        }

        $parts = [];

        if ($hidden > 0) {
            $parts[] = sprintf(
                /* translators: %d: number of elements. */
                _n(
                    '%d link or button sits inside aria-hidden markup with nothing in the page HTML keeping it out of keyboard reach, so an agent or screen reader may land on it and hear nothing. Your stylesheet may still hide it; check it in a browser.',
                    '%d links or buttons sit inside aria-hidden markup with nothing in the page HTML keeping them out of keyboard reach, so an agent or screen reader may land on them and hear nothing. Your stylesheet may still hide them; check them in a browser.',
                    $hidden,
                    'thinkrank'
                ),
                $hidden
            );
        }

        if ($dangling > 0) {
            $parts[] = sprintf(
                /* translators: %d: number of elements. */
                _n(
                    '%d element points aria-labelledby at an id that is not on the page, so it ends up with no name.',
                    '%d elements point aria-labelledby at an id that is not on the page, so they end up with no name.',
                    $dangling,
                    'thinkrank'
                ),
                $dangling
            );
        }

        return [
            'label'      => $label,
            // A warning rather than a failure: unlike a missing name, this is
            // often a theme or plugin decision the site owner did not make and
            // cannot change from the editor.
            'status'     => self::WARNING,
            'message'    => implode(' ', $parts),
            'how_to_fix' => __('Open each page and press Tab. If focus reaches a listed link while it is hidden, take it out of reach while it is hidden (display:none, visibility:hidden or tabindex="-1"), or remove aria-hidden if the content is meant to be read. A menu or panel that opens is fine when its button has aria-expanded="false" and aria-controls pointing at it while closed; leave that state handling as it is. If aria-hidden sits on the wrapper of an icon button, move it onto the icon. Also check that every aria-labelledby names an id that exists on the same page.', 'thinkrank'),
            'value'      => $this->agent_findings($sample, ['hidden', 'dangling']),
            'affected_posts' => $this->agent_affected_posts($sample, 'hidden'),
        ];
    }

    /**
     * The rendered sample, analysed once per analysis.
     *
     * @since 2.21.3
     * @return array{pages: array, interactive: int, unnamed_total: int, hidden_total: int, dangling_total: int, findings: array}
     */
    private function get_agent_sample(): array {
        if (null !== $this->agent_sample) {
            return $this->agent_sample;
        }

        $sample = [
            'pages'          => [],
            'interactive'    => 0,
            'unnamed_total'  => 0,
            'hidden_total'   => 0,
            'dangling_total' => 0,
            'findings'       => [],
        ];

        if (!class_exists('ThinkRank\\Diagnostics\\Page_Sampler')
            || !class_exists('ThinkRank\\SEO\\Agent_Accessibility')) {
            $this->agent_sample = $sample;

            return $sample;
        }

        foreach (\ThinkRank\Diagnostics\Page_Sampler::pages(!$this->fresh_agent_sample) as $page) {
            $result = Agent_Accessibility::analyze((string) ($page['html'] ?? ''));

            $sample['pages'][]        = (string) ($page['url'] ?? '');
            $sample['interactive']   += (int) $result['interactive'];
            $sample['unnamed_total'] += (int) $result['unnamed_total'];
            $sample['hidden_total']  += (int) $result['hidden_total'];
            $sample['dangling_total'] += (int) $result['dangling_total'];

            $sample['findings'][] = [
                'url'      => (string) ($page['url'] ?? ''),
                'unnamed'  => $result['unnamed'],
                'hidden'   => $result['hidden'],
                'dangling' => $result['dangling'],
            ];
        }

        $this->agent_sample = $sample;

        return $sample;
    }

    /**
     * The sample's findings, narrowed to the buckets one check is about.
     *
     * Both checks read the same sample, and handing each of them all three
     * buckets would store the same list twice in every cached analysis and
     * every audit snapshot — and would show a reader of one check the other
     * check's findings.
     *
     * @since 2.21.3
     * @param array    $sample  Analysed sample.
     * @param string[] $buckets Finding buckets to keep.
     * @return array
     */
    private function agent_findings(array $sample, array $buckets): array {
        $out = [];

        foreach ($sample['findings'] as $finding) {
            $row = ['url' => (string) $finding['url']];

            foreach ($buckets as $bucket) {
                $row[$bucket] = $finding[$bucket] ?? [];
            }

            $out[] = $row;
        }

        return $out;
    }

    /**
     * Name the sampled pages a finding is about, in the shape the audit UI reads.
     *
     * A sampled URL is resolved back to its post so the list can link to an
     * editor the way every other finding does; the front page of a site with
     * no static home page has no post behind it, and is reported by URL alone
     * under id 0 rather than being dropped.
     *
     * @since 2.21.3
     * @param array  $sample Analysed sample.
     * @param string $key    Finding bucket: 'unnamed' or 'hidden'.
     * @return array
     */
    private function agent_affected_posts(array $sample, string $key): array {
        $out = [];

        foreach ($sample['findings'] as $finding) {
            $has = !empty($finding[$key])
                || ('hidden' === $key && !empty($finding['dangling']));

            if (!$has) {
                continue;
            }

            $url     = (string) $finding['url'];
            $post_id = function_exists('url_to_postid') ? (int) url_to_postid($url) : 0;
            $post    = $post_id > 0 ? get_post($post_id) : null;

            // The post type's LABEL, matching every other finding's list; the
            // raw slug would read as a different kind of value beside them.
            $type_object = $post ? get_post_type_object($post->post_type) : null;

            $out[] = [
                'id'       => $post_id,
                'title'    => $post ? (string) get_the_title($post) : $url,
                // The post type's LABEL, matching every other finding's list;
                // the raw slug would read as a different kind of value beside
                // them.
                'type'     => $type_object ? (string) $type_object->labels->singular_name : __('URL', 'thinkrank'),
                'edit_url' => $post_id > 0 ? admin_url('post.php?post=' . $post_id . '&action=edit') : '',
                'url'      => $url,
            ];
        }

        return $out;
    }
}
