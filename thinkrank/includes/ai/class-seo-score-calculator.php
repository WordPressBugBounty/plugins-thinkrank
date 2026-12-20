<?php
/**
 * SEO Score Calculator
 *
 * Advanced SEO scoring system based on 2025 Google ranking factors
 * Implements AI-driven content analysis, searcher engagement signals, and current SEO best practices
 *
 * @package ThinkRank\AI
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\AI;

use ThinkRank\Core\Database;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * SEO Score Calculator Class
 *
 * Implements 2025 SEO scoring algorithm based on:
 * - Google's Q1 2025 algorithm updates (First Page Sage research)
 * - Satisfying content as #1 ranking factor (23%)
 * - Searcher engagement and intent satisfaction (12%)
 * - Mobile Experience Score (MES) and Core Web Vitals 2.0
 * - Content freshness and niche expertise signals
 *
 * @since 1.0.0
 */
class SEOScoreCalculator {
    
    /**
     * Database instance
     * 
     * @var Database
     */
    private Database $database;
    
    /**
     * Memoised collected performance measurement, and whether it was resolved.
     *
     * Two factors read it and both may be asked for on every post in a list, so
     * the lookup happens once per calculator. `null` is a real answer here — the
     * separate flag keeps "not looked up yet" distinct from "nothing measured".
     *
     * @since 2.3.1
     * @var array|null
     */
    private ?array $measured_performance = null;

    /**
     * @since 2.3.1
     * @var bool
     */
    private bool $measured_performance_resolved = false;

    /**
     * Length bands the editor scores against, in characters.
     *
     * Public so every surface that judges a title or description — the editor
     * score and the Bulk Snippets problem filter — reads one set of numbers.
     * Before these existed the bands were literals inside the scoring methods,
     * and a second screen would have had to copy them and drift (#727).
     *
     * @since 2.8.0
     */
    public const TITLE_OPTIMAL_MIN       = 35;
    public const TITLE_OPTIMAL_MAX       = 60;
    public const DESCRIPTION_OPTIMAL_MIN = 120;
    public const DESCRIPTION_OPTIMAL_MAX = 160;

    /**
     * Version of the scoring rules, stored with every score.
     *
     * Bump it when a change moves existing posts' scores, so a list that reads
     * stored scores knows to recalculate the ones written by the old rules.
     * 2025.3: Chinese, Japanese and Thai content counted in English-equivalent
     * words (#1291).
     *
     * @since 2.18.0
     */
    public const ALGORITHM_VERSION = '2025.3';

    /**
     * 2025 SEO scoring factors (Q1 2025 Google Algorithm)
     * Based on First Page Sage research and Google's latest updates
     *
     * @var array
     */
    private array $scoring_factors = [
        'satisfying_content' => 23,      // #1: Consistent publication of satisfying content
        'title_optimization' => 14,     // #2: Keyword in meta title (looser matching)
        'niche_expertise' => 13,        // #3: Hub & spoke content clusters
        'searcher_engagement' => 12,    // #4: Dwell time, bounce rate, pages/session
        'backlink_authority' => 13,     // #5: Quality backlinks (declining but important)
        'content_freshness' => 6,       // #6: Quarterly content updates
        'mobile_experience' => 5,       // #7: Mobile Experience Score (MES) - NEW 2025
        'trustworthiness' => 4,         // #8: E-E-A-T verification
        'link_diversity' => 3,          // #9: Link distribution across multiple pages
        'core_web_vitals' => 3,         // #10: Page speed + Interaction Readiness
        'site_security' => 2,           // #11: SSL certificate
        'internal_linking' => 1,        // #12: Declining importance
        'technical_factors' => 1,       // #13: Meta descriptions, schema, etc.
    ];
    
    /**
     * Constructor
     * 
     * @param Database $database Database instance
     */
    public function __construct(Database $database) {
        $this->database = $database;
    }

    /**
     * What the editor's action button does for a suggestion, by key.
     *
     * The editor used to decide this by searching the English text for words
     * such as "title" and "meta description", which only worked while the text
     * was never translated (#1298). Each entry here is what that text matching
     * decided, so an English site behaves exactly as before; a suggestion with
     * no entry opens guidance. The editor still gates each action on what it
     * can apply (no title field, no keyword).
     */
    public const SUGGESTION_ACTIONS = [
        'keyword_in_body'             => 'density',
        'keyword_in_meta_description' => 'description',
        'title_missing'               => 'title',
        'title_length'                => 'title',
        'title_too_short'             => 'title',
        'title_too_long'              => 'title',
        'title_keyword_parts'         => 'title',
        'title_keyword'               => 'title',
        'title_set_keyword'           => 'title',
        'title_power_word'            => 'title',
        'title_sentiment_word'        => 'title',
        'density_low'                 => 'density',
        'keyword_in_content'          => 'density',
        'external_dofollow_link'      => 'link',
        'cite_sources'                => 'link',
        'meta_description_missing'    => 'description',
        'schema_missing'              => 'schema',
    ];

    /**
     * The editor's category badge for a suggestion, by key.
     *
     * Same origin as SUGGESTION_ACTIONS: the category the English text matched.
     */
    public const SUGGESTION_CATEGORIES = [
        'content_depth_1500'          => 'content',
        'content_depth_1000'          => 'content',
        'content_thin'                => 'content',
        'content_shallow'             => 'content',
        'set_focus_keyword'           => 'keywords',
        'keyword_in_body'             => 'keywords',
        'keyword_in_first_paragraph'  => 'content',
        'keyword_in_meta_description' => 'meta',
        'content_structure'           => 'headings',
        'title_missing'               => 'title',
        'title_length'                => 'title',
        'title_too_short'             => 'title',
        'title_too_long'              => 'title',
        'title_semantic_keyword'      => 'keywords',
        'title_keyword_parts'         => 'title',
        'title_keyword'               => 'title',
        'title_set_keyword'           => 'title',
        'title_power_word'            => 'title',
        'title_sentiment_word'        => 'title',
        'expertise_set_keyword'       => 'headings',
        'keyword_in_subheading'       => 'headings',
        'density_high'                => 'keywords',
        'density_low'                 => 'keywords',
        'keyword_in_content'          => 'keywords',
        'keyword_in_slug'             => 'keywords',
        'slug_too_long'               => 'url',
        'image_with_keyword_alt'      => 'keywords',
        'keyword_in_image_alt'        => 'keywords',
        'readability_structure'       => 'headings',
        'external_dofollow_link'      => 'links',
        'cite_sources'                => 'links',
        'trust_signals'               => 'general',
        'https'                       => 'general',
        'freshness_6_12_months'       => 'content',
        'freshness_over_a_year'       => 'content',
        'mobile_assumed'              => 'mobile',
        'mobile_speed'                => 'mobile',
        'vitals_assumed'              => 'general',
        'vitals_failing'              => 'mobile',
        'internal_links'              => 'links',
        'meta_description_missing'    => 'meta',
        'schema_missing'              => 'general',
    ];

    /**
     * Suggestion text => key, for the suggestions this instance has written.
     *
     * prioritize_suggestions() reads it to attach the key, so the editor and
     * the AI improvers can act on a suggestion without reading its words.
     *
     * @var array<string, string>
     */
    private $suggestion_keys = [];

    /**
     * A suggestion's text in the site's language, remembering its key.
     *
     * @param string $key  Suggestion key (see suggestion_text()).
     * @param string ...$args Values for the text's placeholders, e.g. the focus keyword.
     * @return string
     */
    private function suggest(string $key, string ...$args): string {
        $text = self::suggestion_text($key, ...$args);

        $this->suggestion_keys[$text] = $key;

        return $text;
    }

    /**
     * The text of a scoring suggestion, translated.
     *
     * One place for every suggestion the score gives (#1298): they were English
     * literals scattered through the scoring factors, so a site in any other
     * language read its recommendations in English. The English wording is
     * unchanged.
     *
     * @param string $key  Suggestion key.
     * @param string ...$args Values for the text's placeholders.
     * @return string The text, or '' for an unknown key.
     */
    public static function suggestion_text(string $key, string ...$args): string {
        switch ($key) {
            case 'content_depth_1500':
                return __('Consider expanding content to 1500+ words for more comprehensive coverage', 'thinkrank');
            case 'content_depth_1000':
                return __('Content is adequate - aim for 1000+ words for stronger topic depth', 'thinkrank');
            case 'content_thin':
                return __('Content is thin - aim for 600+ words minimum', 'thinkrank');
            case 'content_shallow':
                return __('Content too shallow - Google prioritizes comprehensive, satisfying content', 'thinkrank');
            case 'set_focus_keyword':
                return __('Set a focus keyword so content relevance can be measured', 'thinkrank');
            case 'keyword_in_body':
                /* translators: %s: focus keyword. */
                return sprintf(__("Use the focus keyword '%s' in the body content", 'thinkrank'), ...$args);
            case 'keyword_in_first_paragraph':
                /* translators: %s: focus keyword. */
                return sprintf(__("Mention '%s' near the start of the content (first paragraph)", 'thinkrank'), ...$args);
            case 'keyword_in_meta_description':
                /* translators: %s: focus keyword. */
                return sprintf(__("Include the focus keyword '%s' in the meta description", 'thinkrank'), ...$args);
            case 'content_structure':
                return __('Improve content structure - break up long paragraphs and add subheadings', 'thinkrank');
            case 'title_missing':
                return __('Add a compelling, click-worthy title that matches search intent', 'thinkrank');
            case 'title_length':
                return __('Optimize title length to 35-60 characters for better SERP visibility', 'thinkrank');
            case 'title_too_short':
                return __('Title too short - aim for 35-60 characters', 'thinkrank');
            case 'title_too_long':
                return __('Title too long - risk truncation in search results', 'thinkrank');
            case 'title_semantic_keyword':
                return __('Good semantic keyword usage - Google now recognizes keyword variations', 'thinkrank');
            case 'title_keyword_parts':
                /* translators: %s: focus keyword. */
                return sprintf(__("Include more parts of target keyword '%s' in title", 'thinkrank'), ...$args);
            case 'title_keyword':
                /* translators: %s: focus keyword. */
                return sprintf(__("Include target keyword '%s' or related terms in title", 'thinkrank'), ...$args);
            case 'title_set_keyword':
                return __('Set a target keyword to optimize title effectiveness', 'thinkrank');
            case 'title_power_word':
                return __('Add a number or a power word to the title to boost click-through rate', 'thinkrank');
            case 'title_sentiment_word':
                return __('Use an emotional/sentiment word in the title to make it more compelling', 'thinkrank');
            case 'expertise_set_keyword':
                return __('Set a focus keyword and use it in subheadings and the URL for stronger topical signals', 'thinkrank');
            case 'keyword_in_subheading':
                /* translators: %s: focus keyword. */
                return sprintf(__("Include '%s' in at least one subheading (H2-H6)", 'thinkrank'), ...$args);
            case 'density_high':
                return __('Keyword density is high - reduce repetition to avoid over-optimization', 'thinkrank');
            case 'density_low':
                return __('Keyword density is low - use the focus keyword a little more often', 'thinkrank');
            case 'keyword_in_content':
                /* translators: %s: focus keyword. */
                return sprintf(__("Use the focus keyword '%s' in the content", 'thinkrank'), ...$args);
            case 'keyword_in_slug':
                return __('Include the focus keyword in the URL slug', 'thinkrank');
            case 'slug_too_long':
                return __('Shorten the URL slug - long URLs are harder to read and share', 'thinkrank');
            case 'image_with_keyword_alt':
                return __('Add a relevant image with the focus keyword in its alt text', 'thinkrank');
            case 'keyword_in_image_alt':
                return __('Include the focus keyword in at least one image alt attribute', 'thinkrank');
            case 'readability_structure':
                return __('Improve readability and structure (shorter sentences, subheadings, shorter paragraphs)', 'thinkrank');
            case 'external_dofollow_link':
                return __('Add at least one dofollow link to an authoritative external source', 'thinkrank');
            case 'cite_sources':
                return __('Cite authoritative external sources, and build quality backlinks to this page', 'thinkrank');
            case 'trust_signals':
                return __('Add author credentials, citations, and contact information to reinforce trustworthiness', 'thinkrank');
            case 'https':
                return __('Serve the site over HTTPS (install an SSL certificate)', 'thinkrank');
            case 'freshness_6_12_months':
                return __('Content is 6-12 months old - review and refresh it for better freshness signals', 'thinkrank');
            case 'freshness_over_a_year':
                return __('Content is over a year old - update it to maintain freshness signals', 'thinkrank');
            case 'mobile_assumed':
                return __('Ensure mobile-first design and fast loading on mobile devices', 'thinkrank');
            case 'mobile_speed':
                /* translators: %s: PageSpeed mobile performance score, out of 100. */
                return sprintf(__('Improve mobile page speed: the last PageSpeed run scored %s/100 on mobile', 'thinkrank'), ...$args);
            case 'vitals_assumed':
                return __('Optimize Core Web Vitals: LCP, INP, and CLS for better user experience', 'thinkrank');
            case 'vitals_failing':
                /* translators: %s: comma-separated Core Web Vitals metric names, e.g. "LCP, CLS". */
                return sprintf(__('Optimize Core Web Vitals: %s below target on mobile', 'thinkrank'), ...$args);
            case 'internal_links':
                return __('Add relevant internal links to other pages on your site', 'thinkrank');
            case 'meta_description_missing':
                return __('Add a compelling meta description (120-160 characters)', 'thinkrank');
            case 'schema_missing':
                return __('Consider adding structured data (schema markup)', 'thinkrank');
        }

        return '';
    }

    /**
     * Calculate comprehensive modern SEO score.
     *
     * Supports multiple focus keywords: when `$options['target_keywords']` holds
     * more than one keyword the score is computed independently for each and the
     * HIGHEST overall score is returned as the final result, with per-keyword
     * results (`keyword_results`) and OR-combined per-check matches
     * (`keyword_checks`) attached. A single keyword (or the legacy
     * `target_keyword` option) falls through to the single-keyword path.
     *
     * @param array $content_data Content analysis data
     * @param array $metadata Post metadata
     * @param array $options Additional options
     * @return array Complete scoring result
     */
    public function calculate_score(array $content_data, array $metadata, array $options = []): array {
        $keywords = $this->resolve_target_keywords($options, $metadata);

        if (count($keywords) > 1) {
            return $this->calculate_score_multi($content_data, $metadata, $keywords, $options);
        }

        $options['target_keyword'] = $keywords[0] ?? '';
        $result = $this->compute_score($content_data, $metadata, $options);

        // Expose the keyword surface uniformly so consumers can rely on it
        // regardless of how many keywords were supplied.
        $result['target_keywords'] = $keywords;
        if (!empty($keywords)) {
            $result['keyword_results'] = [[
                'keyword' => $keywords[0],
                'overall_score' => $result['overall_score'],
                'grade' => $result['grade'],
            ]];
            $result['keyword_checks'] = $this->analyze_keyword_checks($content_data, $metadata, $keywords);
        }
        $result['keywords'] = $this->keyword_placements($content_data, $metadata, $keywords);

        return $result;
    }

    /**
     * Resolve the target keyword list from the options array, falling back to
     * the focus keywords carried on the post's metadata.
     *
     * Accepts `target_keywords` (array) or the legacy `target_keyword` (string),
     * trims, drops empties and removes case-insensitive duplicates.
     *
     * Options win over metadata on purpose: the editor scores unsaved keyword
     * edits by passing them explicitly, and that live value must beat whatever
     * is currently persisted. The metadata fallback applies only when the
     * caller mentions no keyword option AT ALL — a caller that passes an empty
     * keyword is deliberately clearing it (the editor does exactly this when
     * the field is emptied), so the stored value must not resurrect it.
     *
     * Without the fallback, every caller that hands over
     * `Metabox_Manager::get_post_metadata()` (the metabox and the MCP scoring
     * abilities) silently scored as if no keyword were set.
     *
     * @param array $options  Scoring options.
     * @param array $metadata Post metadata (may carry focus_keyword(s)).
     * @return string[] Normalized keyword list.
     */
    private function resolve_target_keywords(array $options, array $metadata = []): array {
        $raw = [];
        if (!empty($options['target_keywords']) && is_array($options['target_keywords'])) {
            $raw = $options['target_keywords'];
        } elseif (isset($options['target_keyword']) && $options['target_keyword'] !== '') {
            $raw = [$options['target_keyword']];
        } elseif (!$this->options_mention_keywords($options)) {
            if (!empty($metadata['focus_keywords']) && is_array($metadata['focus_keywords'])) {
                $raw = $metadata['focus_keywords'];
            } elseif (isset($metadata['focus_keyword']) && is_string($metadata['focus_keyword']) && $metadata['focus_keyword'] !== '') {
                $raw = [$metadata['focus_keyword']];
            }
        }

        $seen = [];
        $keywords = [];
        foreach ($raw as $keyword) {
            $keyword = trim((string) $keyword);
            if ($keyword === '') {
                continue;
            }
            $key = self::lower($keyword);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $keywords[] = $keyword;
        }

        return $keywords;
    }

    /**
     * Whether the caller said anything about keywords — including saying
     * "none". Distinguishes an intentional clear (score with no keyword) from
     * silence (fall back to the post's stored focus keywords).
     *
     * @param array $options Scoring options.
     * @return bool True when a keyword option key is present.
     */
    private function options_mention_keywords(array $options): bool {
        return array_key_exists('target_keywords', $options)
            || array_key_exists('target_keyword', $options);
    }

    /**
     * Score each keyword independently and return the highest-scoring result.
     *
     * @param array    $content_data Content analysis data.
     * @param array    $metadata     Post metadata.
     * @param string[] $keywords     Target keywords (already normalized, 2+).
     * @param array    $options      Additional options.
     * @return array Best scoring result, with per-keyword data attached.
     */
    private function calculate_score_multi(array $content_data, array $metadata, array $keywords, array $options): array {
        $per_keyword = [];
        $best = null;
        $best_keyword = $keywords[0];

        foreach ($keywords as $keyword) {
            $opts = $options;
            unset($opts['target_keywords']);
            $opts['target_keyword'] = $keyword;

            $result = $this->compute_score($content_data, $metadata, $opts);

            $per_keyword[] = [
                'keyword' => $keyword,
                'overall_score' => $result['overall_score'],
                'grade' => $result['grade'],
                'score_breakdown' => $result['score_breakdown'],
            ];

            if ($best === null || $result['overall_score'] > $best['overall_score']) {
                $best = $result;
                $best_keyword = $keyword;
            }
        }

        // Final score = highest individual keyword score. Retain per-keyword
        // results and OR-combined checks so the UI can show both.
        $best['target_keyword'] = $best_keyword;
        $best['target_keywords'] = $keywords;
        $best['keyword_results'] = $per_keyword;
        $best['keyword_checks'] = $this->analyze_keyword_checks($content_data, $metadata, $keywords);
        $best['keywords'] = $this->keyword_placements($content_data, $metadata, $keywords);

        return $best;
    }

    /**
     * Evaluate per-location keyword checks across ALL focus keywords.
     *
     * Each check (title, meta description, content, image alt, slug) passes when
     * ANY of the focus keywords matches that location.
     *
     * @param array    $content_data Content analysis data.
     * @param array    $metadata     Post metadata.
     * @param string[] $keywords     Target keywords.
     * @return array<string,array{passed:bool,matched_keywords:string[]}>
     */
    private function analyze_keyword_checks(array $content_data, array $metadata, array $keywords): array {
        $title = self::lower((string) ($metadata['title'] ?? $content_data['title'] ?? ''));
        $description = self::lower((string) ($metadata['description'] ?? ''));
        $content = self::lower(self::plain_text((string) ($content_data['content'] ?? '')));

        $alts = '';
        foreach ((array) ($content_data['images'] ?? []) as $image) {
            $alts .= ' ' . self::lower((string) ($image['alt'] ?? ''));
        }

        // Build a searchable slug haystack from the post's OWN slug — never the
        // full URL path. The path carries ancestors, category bases and date
        // segments, so a child of /clinical-trials/ reported "keyword in slug"
        // for a page actually slugged `contact-us`. It also breaks the other
        // way: an unpublished post has no pretty permalink (get_permalink()
        // returns ?p=123), so the path held no slug at all and every draft
        // scored "no match" until it was published. Hyphens/underscores become
        // spaces so multi-word keywords can match.
        $slug = self::lower(self::slug_haystack($content_data));

        $haystacks = [
            'title'            => trim($title),
            'meta_description' => trim($description),
            'content'          => trim($content),
            'image_alt'        => trim($alts),
            'slug'             => trim($slug),
        ];

        $checks = [];
        foreach ($haystacks as $location => $haystack) {
            $matched = [];
            foreach ($keywords as $keyword) {
                if ($this->keyword_matches($haystack, self::lower(trim($keyword)))) {
                    $matched[] = $keyword;
                }
            }
            $checks[$location] = [
                'passed' => !empty($matched),
                'matched_keywords' => $matched,
            ];
        }

        return $checks;
    }

    /**
     * The keyword placements the editor draws one gauge segment for, in the
     * order a reader meets them (#729).
     *
     * @since 2.11.0
     * @var string[]
     */
    public const PLACEMENTS = ['title', 'meta_description', 'slug', 'first_paragraph', 'subheading', 'content', 'image_alt'];

    /**
     * Characters of plain text read as the opening when the content has no
     * paragraph tag.
     *
     * @since 2.11.0
     */
    private const OPENING_CHARS = 300;

    /**
     * Where each focus keyword is placed, keyword by keyword (#729).
     *
     * analyze_keyword_checks() answers "does ANY keyword appear here" for
     * five places; this answers "where does THIS keyword appear" for seven,
     * so the editor can show each keyword's own gauge. Same matcher, so a
     * keyword counts as a word (not a fragment) and a keyword in a script
     * written without spaces (Thai, Chinese, Japanese) still matches.
     *
     * `where` names the heading or alt text that matched, so the editor can
     * say which one.
     *
     * @since 2.11.0
     *
     * @param array    $content_data Content analysis data.
     * @param array    $metadata     Post metadata (title, description).
     * @param string[] $keywords     Focus keywords.
     * @return array<int, array{keyword: string, passed: int, total: int, placements: array<string, array{passed: bool, where: string}>}>
     */
    public function keyword_placements(array $content_data, array $metadata, array $keywords): array {
        $html  = (string) ($content_data['content'] ?? '');
        $plain = self::lower(self::plain_text($html));

        $headings = [];
        $source   = isset($content_data['headings']) && is_array($content_data['headings']) ? $content_data['headings'] : $this->extract_headings($html);
        foreach ($source as $heading) {
            $text = trim((string) ($heading['text'] ?? ''));
            if ((int) ($heading['level'] ?? 0) >= 2 && '' !== $text) {
                $headings[] = $text;
            }
        }

        $alts = [];
        foreach ((array) ($content_data['images'] ?? []) as $image) {
            $alt = trim((string) ($image['alt'] ?? ''));
            if ('' !== $alt) {
                $alts[] = $alt;
            }
        }

        $single = [
            'title'            => self::lower((string) ($metadata['title'] ?? $content_data['title'] ?? '')),
            'meta_description' => self::lower((string) ($metadata['description'] ?? '')),
            'slug'             => self::lower(self::slug_haystack($content_data)),
            'first_paragraph'  => self::lower(self::opening($html)),
            'content'          => $plain,
        ];

        $out = [];
        foreach ($keywords as $keyword) {
            $needle     = self::lower(trim((string) $keyword));
            $placements = [];

            foreach (self::PLACEMENTS as $placement) {
                if ('subheading' === $placement || 'image_alt' === $placement) {
                    $where = '';
                    foreach ('subheading' === $placement ? $headings : $alts as $text) {
                        if ($this->keyword_matches(self::lower($text), $needle)) {
                            $where = $text;
                            break;
                        }
                    }
                    $placements[$placement] = ['passed' => '' !== $where, 'where' => $where];
                    continue;
                }

                $placements[$placement] = ['passed' => $this->keyword_matches($single[$placement], $needle), 'where' => ''];
            }

            $out[] = [
                'keyword'    => (string) $keyword,
                'passed'     => count(array_filter(array_column($placements, 'passed'))),
                'total'      => count(self::PLACEMENTS),
                'placements' => $placements,
            ];
        }

        return $out;
    }

    /**
     * The post's own slug as searchable text: hyphens and underscores become
     * spaces so a multi-word keyword can match, and a slug WordPress
     * percent-encoded (Thai, Cyrillic, Chinese) is decoded, or it could never
     * match a keyword typed in that script.
     *
     * Never the full URL path: the path carries ancestors, category bases and
     * date segments, so a child of /clinical-trials/ reported "keyword in slug"
     * for a page actually slugged `contact-us`. An unpublished post has no
     * pretty permalink either, so the path held no slug at all.
     *
     * @param array $content_data Content analysis data.
     * @return string
     */
    private static function slug_haystack(array $content_data): string {
        $slug = (string) ($content_data['slug'] ?? '');
        if ('' === $slug) {
            // Draft with no slug assigned yet: score what WordPress would
            // generate from the title, which is what the editor shows as the
            // proposed URL — so the check reads the same before and after
            // publishing instead of flipping.
            $slug = sanitize_title((string) ($content_data['title'] ?? ''));
        }

        return trim(str_replace(['-', '_'], ' ', rawurldecode($slug)));
    }

    /**
     * The opening of the content: its first paragraph with text, or the first
     * few hundred characters when it has none. Counted in characters, not
     * words, so a language written without spaces is not read as one word.
     *
     * @param string $html Content HTML.
     * @return string Plain text.
     */
    private static function opening(string $html): string {
        if (preg_match_all('/<p\b[^>]*>(.*?)<\/p>/isu', $html, $matches)) {
            foreach ($matches[1] as $paragraph) {
                $text = self::collapse_whitespace(wp_strip_all_tags($paragraph));
                if ('' !== $text) {
                    return $text;
                }
            }
        }

        $text = self::plain_text($html);

        return function_exists('mb_substr') ? mb_substr($text, 0, self::OPENING_CHARS) : substr($text, 0, self::OPENING_CHARS);
    }

    /**
     * Content as plain text, with a space where each tag was. wp_strip_all_tags()
     * alone joins neighbouring blocks — "…coffee grinder</h3><p>A good…" became
     * "coffee grinderA good" — so a keyword at the end of a heading or a
     * paragraph was no longer a word and did not match.
     *
     * @param string $html Content HTML.
     * @return string
     */
    private static function plain_text(string $html): string {
        $spaced = preg_replace('/<[^>]+>/', ' $0 ', $html);

        return self::collapse_whitespace(wp_strip_all_tags(null === $spaced ? $html : (string) $spaced));
    }

    /**
     * Runs of whitespace down to one space.
     *
     * The `/u` pass is the one that understands a multibyte space, but
     * preg_replace() answers null on bytes that are not valid UTF-8 rather than
     * throwing — and casting that null to a string blanked the haystack, so a
     * post carrying one mojibake byte (a Latin-1 paste, an old import) reported
     * every keyword as missing from its body, its opening, and every
     * subheading. The gauge said 0/7 and told the author to add a keyword that
     * was already there.
     *
     * Falls back to the byte-wise collapse, which is what this did before the
     * multibyte work added the modifier. Same reasoning keyword_matches()
     * already records for its own PCRE failure: a pattern PCRE refuses must not
     * be reported as a confident "no match".
     *
     * @param string $text Text to collapse.
     * @return string
     */
    private static function collapse_whitespace(string $text): string {
        $collapsed = preg_replace('/\s+/u', ' ', $text);

        if (null === $collapsed) {
            $collapsed = preg_replace('/\s+/', ' ', $text);
        }

        return trim(null === $collapsed ? $text : (string) $collapsed);
    }

    /**
     * Lowercase in any script. strtolower() only folds ASCII, so "Кофе" never
     * matched "кофе".
     *
     * @param string $text Text.
     * @return string
     */
    private static function lower(string $text): string {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    /**
     * Scripts written without spaces between words.
     *
     * @since 2.1.0
     * @var string
     */
    private const SCRIPTIO_CONTINUA = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u';

    /**
     * Whether a keyword appears in a haystack as a word rather than as a
     * fragment of a longer one.
     *
     * The five keyword checks used a plain strpos(), so any substring hit
     * counted: "test coronavirus" matched "la|test coronavirus|news", "art"
     * matched "start", "cat" matched "category". The panel then confidently
     * reported a keyword placement that does not exist (#416). Same class of
     * problem #71 fixed in the Image SEO rewriter, and the same remedy.
     *
     * Both arguments are expected lowercased already.
     *
     * @since 2.1.0
     *
     * @param string $haystack Text to search.
     * @param string $needle   Keyword, lowercased and trimmed.
     * @return bool
     */
    private function keyword_matches(string $haystack, string $needle): bool {
        if ($needle === '' || $haystack === '') {
            return false;
        }

        if (!$this->supports_word_boundaries($needle)) {
            return strpos($haystack, $needle) !== false;
        }

        $matched = preg_match('/\b' . preg_quote($needle, '/') . '\b/u', $haystack);

        // PCRE refusing the pattern — invalid UTF-8 in the keyword, a
        // backtrack limit — must not be reported as a confident "no match".
        // Fall back to the behaviour this replaced rather than invent a
        // negative the user cannot explain.
        if ($matched === false) {
            return strpos($haystack, $needle) !== false;
        }

        return $matched === 1;
    }

    /**
     * Whether \b can express "this keyword, as a word" for this keyword.
     *
     * It asserts a transition between a word and a non-word character, which
     * only means something where words are separated. Two cases where it is
     * not, both verified against PCRE rather than assumed:
     *
     *   - the keyword's own edges are not word characters ("c++", "#seo"), so
     *     no boundary can assert there and a real match is lost;
     *   - scripts written without spaces, where the neighbouring characters
     *     are word characters too — "冠状病毒" inside "最新冠状病毒新闻" is a
     *     legitimate match that \b never sees.
     *
     * Accented Latin and Cyrillic need no special handling: PHP's /u modifier
     * turns on Unicode character properties, so "café" correctly does not
     * match "cafés" and "коронавирус" does not match "коронавирусный".
     *
     * @since 2.1.0
     *
     * @param string $needle Keyword, lowercased and trimmed.
     * @return bool
     */
    private function supports_word_boundaries(string $needle): bool {
        if (preg_match(self::SCRIPTIO_CONTINUA, $needle)) {
            return false;
        }

        return preg_match('/^\w/u', $needle) === 1 && preg_match('/\w$/u', $needle) === 1;
    }

    /**
     * Compute the SEO score for a single target keyword.
     *
     * @param array $content_data Content analysis data
     * @param array $metadata Post metadata
     * @param array $options Additional options (expects scalar target_keyword)
     * @return array Complete scoring result
     *
     * @throws \Exception On failure.
     */
    private function compute_score(array $content_data, array $metadata, array $options = []): array {
        $scores = [];
        $suggestions = [];
        $total_score = 0;

        try {
            // 1. Satisfying Content (23 points) - #1 factor in 2025
            $satisfying_result = $this->score_satisfying_content($content_data, $options['target_keyword'] ?? '', $metadata);
            $scores['satisfying_content'] = $satisfying_result;
            $total_score += $satisfying_result['score'];
            $suggestions = array_merge($suggestions, $satisfying_result['suggestions']);
        } catch (\Exception $e) {
            throw $e;
        }

        try {
            // 2. Title Optimization (14 points) - Looser keyword matching in 2025
            $title_result = $this->score_2025_title_optimization(
                $metadata['title'] ?? '',
                $options['target_keyword'] ?? '',
                (string) ($content_data['locale'] ?? $options['locale'] ?? '')
            );
            $scores['title_optimization'] = $title_result;
            $total_score += $title_result['score'];
            $suggestions = array_merge($suggestions, $title_result['suggestions']);
        } catch (\Exception $e) {
            throw $e;
        }

        try {
            // 3. Niche Expertise (13 points) - Hub & spoke content clusters
            $expertise_result = $this->score_niche_expertise($content_data, $options['target_keyword'] ?? '');
            $scores['niche_expertise'] = $expertise_result;
            $total_score += $expertise_result['score'];
            $suggestions = array_merge($suggestions, $expertise_result['suggestions']);
        } catch (\Exception $e) {
            throw $e;
        }

        try {
            // 4. Searcher Engagement (12 points) - Dwell time, bounce rate, pages/session
            $engagement_result = $this->score_searcher_engagement($content_data);
            $scores['searcher_engagement'] = $engagement_result;
            $total_score += $engagement_result['score'];
            $suggestions = array_merge($suggestions, $engagement_result['suggestions']);
        } catch (\Exception $e) {
            throw $e;
        }

        try {
            // 5. Backlink Authority (13 points) - Quality backlinks
            $backlink_result = $this->score_backlink_authority($content_data);
            $scores['backlink_authority'] = $backlink_result;
            $total_score += $backlink_result['score'];
            $suggestions = array_merge($suggestions, $backlink_result['suggestions']);
        } catch (\Exception $e) {
            throw $e;
        }

        // 6. Content Freshness (6 points) - Quarterly updates priority
        $freshness_result = $this->score_content_freshness($content_data);
        $scores['content_freshness'] = $freshness_result;
        $total_score += $freshness_result['score'];
        $suggestions = array_merge($suggestions, $freshness_result['suggestions']);

        // 7. Mobile Experience (5 points) - NEW: Mobile Experience Score (MES)
        $mobile_result = $this->score_mobile_experience($content_data);
        $scores['mobile_experience'] = $mobile_result;
        $total_score += $mobile_result['score'];
        $suggestions = array_merge($suggestions, $mobile_result['suggestions']);

        // 8. Trustworthiness (4 points) - E-E-A-T verification
        $trust_result = $this->score_trustworthiness($content_data, $metadata);
        $scores['trustworthiness'] = $trust_result;
        $total_score += $trust_result['score'];
        $suggestions = array_merge($suggestions, $trust_result['suggestions']);

        // 9. Link Diversity (3 points) - Multiple pages with backlinks
        $diversity_result = $this->score_link_diversity($content_data);
        $scores['link_diversity'] = $diversity_result;
        $total_score += $diversity_result['score'];
        $suggestions = array_merge($suggestions, $diversity_result['suggestions']);

        // 10. Core Web Vitals (3 points) - Interaction Readiness + CLS 2.0
        $vitals_result = $this->score_core_web_vitals($content_data);
        $scores['core_web_vitals'] = $vitals_result;
        $total_score += $vitals_result['score'];
        $suggestions = array_merge($suggestions, $vitals_result['suggestions']);

        // 11. Site Security (2 points) - SSL certificate
        $security_result = $this->score_site_security($content_data);
        $scores['site_security'] = $security_result;
        $total_score += $security_result['score'];
        $suggestions = array_merge($suggestions, $security_result['suggestions']);

        // 12. Internal Linking (1 point) - Declining importance
        $internal_result = $this->score_internal_linking($content_data);
        $scores['internal_linking'] = $internal_result;
        $total_score += $internal_result['score'];
        $suggestions = array_merge($suggestions, $internal_result['suggestions']);

        // 13. Technical Factors (1 point) - Meta descriptions, schema, etc.
        $technical_result = $this->score_technical_factors($content_data, $metadata, $options);
        $scores['technical_factors'] = $technical_result;
        $total_score += $technical_result['score'];
        $suggestions = array_merge($suggestions, $technical_result['suggestions']);

        try {
            $prioritized_suggestions = $this->prioritize_suggestions($suggestions, $scores);

            // Two technical checks award half points, so the sum can end in .5.
            // Round it once, here, so the grade, the editor, the stored row
            // (an integer column) and the posts list all read one whole number:
            // 57.5 used to show in the editor and be saved as 57 (#1311).
            $overall_score = (int) round(min(100, $total_score));
            $grade = $this->get_grade_from_score($overall_score);

            return [
                'overall_score' => $overall_score,
                'score_breakdown' => $scores,
                'suggestions' => $prioritized_suggestions,
                'grade' => $grade,
                // Readability + content-quality labels so persisted scores
                // (e.g. bulk-analyzed on import) populate the post-list columns
                // without a manual re-analyze. The REST endpoint still overrides
                // these with live-editor values when the metabox provides them.
                'readability_score' => $this->format_readability_label($content_data),
                'content_quality' => $this->derive_content_quality($content_data),
                'calculated_at' => current_time('mysql'),
                'algorithm_version' => self::ALGORITHM_VERSION,
                'algorithm_source' => 'First Page Sage Q1 2025 Research',
                'factors_count' => count($scores),
            ];
        } catch (\Exception $e) {
            throw $e;
        }
    }
    
    /**
     * Score satisfying content - #1 factor in 2025 (23 points)
     * Google tests content to see if it satisfies search intent
     *
     * @param array $content_data Content analysis data
     * @param string $target_keyword Target keyword
     * @param array $metadata Post metadata (title, description)
     * @return array Scoring result
     */
    private function score_satisfying_content(array $content_data, string $target_keyword, array $metadata = []): array {
        $score = 0;
        $max_score = $this->scoring_factors['satisfying_content'];
        $suggestions = [];

        $content = $content_data['content'] ?? '';
        $word_count = $content_data['word_count'] ?? 0;
        $meta_description = (string) ($metadata['description'] ?? '');

        // Content depth and comprehensiveness (8 points). Tiers softened so a
        // genuinely useful post is not capped the way the old 2000-word gate did
        // (Rank Math awards full content credit well below 2000 words).
        if ($word_count >= 1500) {
            $score += 8;
        } elseif ($word_count >= 1000) {
            $score += 7;
            $suggestions[] = $this->suggest('content_depth_1500');
        } elseif ($word_count >= 600) {
            $score += 5;
            $suggestions[] = $this->suggest('content_depth_1000');
        } elseif ($word_count >= 300) {
            $score += 3;
            $suggestions[] = $this->suggest('content_thin');
        } else {
            $score++;
            $suggestions[] = $this->suggest('content_shallow');
        }

        // Keyword presence & placement (8 points) - deterministic, replaces the
        // old literal-phrase intent heuristic ("what is"/"because"). Measures
        // signals the editor actually controls: body (3), first paragraph (3),
        // meta description (2) - the last mirrors Rank Math's "keyword in meta
        // description" basic-SEO check.
        if (empty($target_keyword)) {
            $score += 4; // Benefit of the doubt when no focus keyword is set.
            $suggestions[] = $this->suggest('set_focus_keyword');
        } else {
            if ($this->keyword_in_content($content, $target_keyword)) {
                $score += 3;
            } else {
                $suggestions[] = $this->suggest('keyword_in_body', $target_keyword);
            }
            if ($this->keyword_in_first_paragraph($content, $target_keyword)) {
                $score += 3;
            } else {
                $suggestions[] = $this->suggest('keyword_in_first_paragraph', $target_keyword);
            }
            if ($this->keyword_in_meta($meta_description, $target_keyword)) {
                $score += 2;
            } else {
                $suggestions[] = $this->suggest('keyword_in_meta_description', $target_keyword);
            }
        }

        // Content structure & value (7 points) - reuses the deterministic
        // content-quality signal (length, paragraph length, subheading
        // distribution) instead of the noisy sentence-length variety heuristic.
        $quality = $this->derive_content_quality_score($content_data); // 0-100
        $score += (int) round(($quality / 100) * 7);

        if ($quality < 60) {
            $suggestions[] = $this->suggest('content_structure');
        }

        return [
            'score' => $score,
            'max_score' => $max_score,
            'suggestions' => $suggestions,
            'details' => [
                'word_count' => $word_count,
                'keyword_in_content' => !empty($target_keyword) && $this->keyword_in_content($content, $target_keyword),
                'keyword_in_first_paragraph' => !empty($target_keyword) && $this->keyword_in_first_paragraph($content, $target_keyword),
                'keyword_in_meta_description' => !empty($target_keyword) && $this->keyword_in_meta($meta_description, $target_keyword),
                'content_quality_score' => $quality,
                'content_depth' => $this->assess_content_depth_2025($word_count),
            ]
        ];
    }

    /**
     * Assess content depth for 2025 standards
     *
     * @param int $word_count Word count
     * @return string Depth assessment
     */
    private function assess_content_depth_2025(int $word_count): string {
        if ($word_count >= 3000) { return 'Comprehensive';
        }
        if ($word_count >= 2000) { return 'Detailed';
        }
        if ($word_count >= 1200) { return 'Adequate';
        }
        if ($word_count >= 800) { return 'Basic';
        }
        return 'Insufficient';
    }

    /**
     * Score 2025 title optimization with looser keyword matching
     *
     * @param string $title Post title
     * @param string $target_keyword Target keyword
     * @param string $locale The title's locale, or '' for the site's; picks the power and sentiment word lists
     * @return array Scoring result
     */
    private function score_2025_title_optimization(string $title, string $target_keyword, string $locale = ''): array {
        $score = 0;
        $max_score = $this->scoring_factors['title_optimization'];
        $suggestions = [];

        if (empty($title)) {
            $suggestions[] = $this->suggest('title_missing');
            return ['score' => 0, 'max_score' => $max_score, 'suggestions' => $suggestions];
        }

        $title_length = mb_strlen($title);

        // 2025 length optimization (6 points). 60 characters is the recommended
        // maximum for best SERP visibility before Google truncates the title.
        if ($title_length >= self::TITLE_OPTIMAL_MIN && $title_length <= self::TITLE_OPTIMAL_MAX) {
            $score += 6;
        } elseif ($title_length >= 25 && $title_length <= 75) {
            $score += 4;
            $suggestions[] = $this->suggest('title_length');
        } else {
            $score++;
            $suggestions[] = $title_length < 25 ?
                $this->suggest('title_too_short') :
                $this->suggest('title_too_long');
        }

        // Looser keyword matching (6 points) - 2025 update
        if (!empty($target_keyword)) {
            $title_lower = self::lower($title);
            $keyword_lower = self::lower($target_keyword);

            // Exact match
            if (strpos($title_lower, $keyword_lower) !== false) {
                $score += 6;
            } else {
                // Check for semantic variations (2025 improvement)
                $semantic_match = $this->check_semantic_keyword_match($title, $target_keyword);
                if ($semantic_match) {
                    $score += 5; // Almost full credit for semantic match
                    $suggestions[] = $this->suggest('title_semantic_keyword');
                } else {
                    // Check for partial keyword match
                    $keyword_parts = explode(' ', $keyword_lower);
                    $partial_matches = 0;
                    foreach ($keyword_parts as $part) {
                        if (strpos($title_lower, $part) !== false) {
                            $partial_matches++;
                        }
                    }

                    if ($partial_matches > 0) {
                        $score += round(($partial_matches / count($keyword_parts)) * 4);
                        $suggestions[] = $this->suggest('title_keyword_parts', $target_keyword);
                    } else {
                        $suggestions[] = $this->suggest('title_keyword', $target_keyword);
                    }
                }
            }
        } else {
            $score += 2; // Partial credit
            $suggestions[] = $this->suggest('title_set_keyword');
        }

        // Title readability (2 points) - mirrors Rank Math's title checks for a
        // number/power word (drives CTR) and emotional sentiment.
        $has_number = (bool) preg_match('/\d/', $title);
        $has_power_word = $this->title_has_power_word($title, $locale);
        $has_sentiment = $this->title_has_sentiment_word($title, $locale);

        if ($has_number || $has_power_word) {
            $score++;
        } else {
            $suggestions[] = $this->suggest('title_power_word');
        }
        if ($has_sentiment) {
            $score++;
        } else {
            $suggestions[] = $this->suggest('title_sentiment_word');
        }

        return [
            'score' => $score,
            'max_score' => $max_score,
            'suggestions' => $suggestions,
            'details' => [
                'title_length' => $title_length,
                'optimal_range' => '35-60 characters',
                'keyword_present' => !empty($target_keyword) && strpos(self::lower($title), self::lower($target_keyword)) !== false,
                'semantic_match' => !empty($target_keyword) ? $this->check_semantic_keyword_match($title, $target_keyword) : false,
                'has_number_or_power_word' => $has_number || $has_power_word,
                'has_sentiment_word' => $has_sentiment,
            ]
        ];
    }

    // Placeholder methods for remaining 2025 factors

    private function score_niche_expertise(array $content_data, string $target_keyword): array {
        $max_score = $this->scoring_factors['niche_expertise'];
        $suggestions = [];

        // Without a focus keyword we cannot measure topical coverage; award
        // partial credit rather than capping the ceiling with a placeholder.
        if (empty($target_keyword)) {
            return [
                'score' => 7,
                'max_score' => $max_score,
                'suggestions' => [$this->suggest('expertise_set_keyword')],
                'details' => ['expertise_level' => 'Unmeasured (no focus keyword)'],
            ];
        }

        $score = 0;
        $content = (string) ($content_data['content'] ?? '');
        $headings = (array) ($content_data['headings'] ?? []);
        $images = (array) ($content_data['images'] ?? []);
        $slug = self::lower((string) ($content_data['slug'] ?? ''));

        // Keyword in a subheading (4 points).
        if ($this->keyword_in_subheadings($headings, $target_keyword)) {
            $score += 4;
        } else {
            $suggestions[] = $this->suggest('keyword_in_subheading', $target_keyword);
        }

        // Keyword density in a healthy band (4 points). Rank Math treats
        // ~0.5%-2.5% as optimal; reward in-band, partial when present but thin.
        $density = $this->keyword_density($content, $target_keyword);
        if ($density >= 0.5 && $density <= 2.5) {
            $score += 4;
        } elseif ($density > 0) {
            $score += 2;
            $suggestions[] = $density > 2.5
                ? $this->suggest('density_high')
                : $this->suggest('density_low');
        } else {
            $suggestions[] = $this->suggest('keyword_in_content', $target_keyword);
        }

        // URL optimization (3 points): keyword in slug (2) + a reasonably short
        // URL (1). Rank Math flags overly long URLs, so reward concise slugs.
        $keyword_slug = str_replace(' ', '-', self::lower($target_keyword));
        $keyword_in_slug = $slug !== '' && (strpos($slug, $keyword_slug) !== false || strpos(str_replace('-', '', $slug), str_replace('-', '', $keyword_slug)) !== false);
        if ($keyword_in_slug) {
            $score += 2;
        } else {
            $suggestions[] = $this->suggest('keyword_in_slug');
        }

        // A slug under ~75 chars keeps the URL clean and fully visible in SERPs.
        $slug_length = strlen($slug);
        if ($slug === '' || $slug_length <= 75) {
            $score++;
        } else {
            $suggestions[] = $this->suggest('slug_too_long');
        }

        // Keyword in image alt text (2 points) - mirrors Rank Math's
        // "keyword in image alt" check. When the post has no images the check
        // does not apply, so award the points (benefit of the doubt) rather
        // than capping the ceiling for legitimately image-less posts.
        if (empty($images)) {
            $score += 2;
            $suggestions[] = $this->suggest('image_with_keyword_alt');
        } elseif ($this->keyword_in_alt($images, $target_keyword)) {
            $score += 2;
        } else {
            $suggestions[] = $this->suggest('keyword_in_image_alt');
        }

        return [
            'score' => $score,
            'max_score' => $max_score,
            'suggestions' => $suggestions,
            'details' => [
                'keyword_in_subheading' => $this->keyword_in_subheadings($headings, $target_keyword),
                'keyword_density' => round($density, 2),
                'keyword_in_slug' => $keyword_in_slug,
                'slug_length' => $slug_length,
                'keyword_in_image_alt' => $this->keyword_in_alt($images, $target_keyword),
            ],
        ];
    }

    private function score_searcher_engagement(array $content_data): array {
        $max_score = $this->scoring_factors['searcher_engagement'];

        // Engagement (dwell time / bounce) is off-page, so estimate it from the
        // on-page signals that drive it: readability (half) + content structure
        // (half). This raises the old readability-only floor.
        $readability = (float) ($content_data['readability_score'] ?? 50);
        $structure = (float) $this->derive_content_quality_score($content_data);

        $readability_pts = ($readability / 100) * ($max_score / 2);
        $structure_pts = ($structure / 100) * ($max_score / 2);
        $score = (int) round($readability_pts + $structure_pts);

        return [
            'score' => $score,
            'max_score' => $max_score,
            'suggestions' => $score < ($max_score * 0.7)
                ? [$this->suggest('readability_structure')]
                : [],
            'details' => ['engagement_estimate' => round(($score / $max_score) * 100, 1) . '%'],
        ];
    }

    private function score_backlink_authority(array $content_data): array {
        $max_score = $this->scoring_factors['backlink_authority'];
        $external_links = (int) ($content_data['external_links'] ?? 0);
        $dofollow_links = (int) ($content_data['external_dofollow_links'] ?? 0);

        // Backlinks are off-page and cannot be read from post content. We use
        // the only on-page proxy available - whether the content cites external
        // sources - and avoid hard-penalizing posts for something outside the
        // editor's control (the old external_links*3 formula needed 5 outbound
        // links just to reach full marks, dragging nearly every post down).
        // Dofollow links pass equity, so they earn full credit (Rank Math's
        // "external dofollow link" check); nofollow-only citations earn less.
        $suggestions = [];
        if ($dofollow_links >= 2) {
            $score = $max_score;
        } elseif ($dofollow_links === 1) {
            $score = (int) round($max_score * 0.85);
        } elseif ($external_links > 0) {
            // Cites sources but every external link is nofollow.
            $score = (int) round($max_score * 0.75);
            $suggestions[] = $this->suggest('external_dofollow_link');
        } else {
            $score = (int) round($max_score * 0.6);
            $suggestions[] = $this->suggest('cite_sources');
        }

        return [
            'score' => $score,
            'max_score' => $max_score,
            'suggestions' => $suggestions,
            'details' => [
                'external_links' => $external_links,
                'external_dofollow_links' => $dofollow_links,
            ],
        ];
    }
    private function score_trustworthiness(array $content_data, array $metadata): array {
        // E-E-A-T is an off-page/site-wide signal we cannot reliably measure
        // from a single post. Award full credit (benefit of the doubt) rather
        // than a fixed partial that silently caps every post's ceiling.
        return [
            'score' => $this->scoring_factors['trustworthiness'],
            'max_score' => $this->scoring_factors['trustworthiness'],
            'suggestions' => [$this->suggest('trust_signals')],
            'details' => ['trust_level' => 'Assumed adequate'],
        ];
    }

    private function score_link_diversity(array $content_data): array {
        // Off-page link distribution; not measurable per post. Full credit.
        return [
            'score' => $this->scoring_factors['link_diversity'],
            'max_score' => $this->scoring_factors['link_diversity'],
            'suggestions' => [],
            'details' => ['diversity_level' => 'Assumed adequate'],
        ];
    }
    private function score_site_security(array $content_data): array {
        $max_score = $this->scoring_factors['site_security'];
        $ssl = function_exists('is_ssl') ? is_ssl() : true;

        return [
            'score' => $ssl ? $max_score : 0,
            'max_score' => $max_score,
            'suggestions' => $ssl ? [] : [$this->suggest('https')],
            'details' => ['ssl_enabled' => $ssl, 'security_level' => $ssl ? 'Good' : 'Insecure'],
        ];
    }
    private function check_semantic_keyword_match(string $text, string $keyword): bool {
        // Simple semantic matching - can be enhanced with AI/NLP
        $keyword_parts = explode(' ', self::lower($keyword));
        $text_lower = self::lower($text);
        
        $matches = 0;
        foreach ($keyword_parts as $part) {
            if (strpos($text_lower, $part) !== false) {
                $matches++;
            }
        }
        
        // Consider it a semantic match if 70% of keyword parts are present
        return ($matches / count($keyword_parts)) >= 0.7;
    }
    private function prioritize_suggestions(array $suggestions, array $scores = []): array {
        // Map each suggestion back to the factor that emitted it, so priority
        // can rank by the points the factor actually lost instead of keyword-
        // matching the advice text — which sorted a 2-point title tweak above
        // a 6-point thin-content loss and contradicted the row's own impact
        // tag (#408).
        $by_text = [];
        foreach ($scores as $factor => $result) {
            if (!is_array($result) || empty($result['suggestions']) || !is_array($result['suggestions'])) {
                continue;
            }
            $lost = max(0, (float) ($result['max_score'] ?? 0) - (float) ($result['score'] ?? 0));
            foreach ($result['suggestions'] as $text) {
                if (is_string($text) && !isset($by_text[$text])) {
                    $by_text[$text] = ['factor' => (string) $factor, 'lost' => $lost];
                }
            }
        }

        $prioritized = [];

        foreach ($suggestions as $suggestion) {
            $origin = $by_text[$suggestion] ?? null;

            // A factor already at full marks loses nothing to this advice —
            // it was occupying list positions (sometimes at "High") while
            // recovering zero points. Dropped rather than sorted last.
            if (null !== $origin && $origin['lost'] <= 0) {
                continue;
            }

            if (null !== $origin) {
                $priority = $origin['lost'] >= 4 ? 'High' : ($origin['lost'] >= 2 ? 'Medium' : 'Low');
            } else {
                // No factor attached (defensive: a filter-added or legacy
                // suggestion) — the old keyword map is the fallback.
                $priority = $this->determine_suggestion_priority($suggestion);
            }

            // The key, and what the editor does with the suggestion, so nothing
            // downstream has to read the (now translated) words (#1298). Null
            // for a filter-added suggestion, which keeps the text fallback.
            $key = $this->suggestion_keys[$suggestion] ?? null;

            $prioritized[] = [
                'text' => $suggestion,
                'key' => $key,
                'action' => null === $key ? null : (self::SUGGESTION_ACTIONS[$key] ?? 'guidance'),
                'category' => null === $key ? null : (self::SUGGESTION_CATEGORIES[$key] ?? 'general'),
                'priority' => $priority,
                'impact' => $this->estimate_impact($suggestion),
                'effort' => $this->estimate_effort($suggestion),
                'factor' => $origin['factor'] ?? null,
                'points_recoverable' => $origin['lost'] ?? null,
            ];
        }

        // Biggest recoverable loss first; keyword-mapped stragglers (no
        // factor) sort within their priority band after the measured rows.
        usort($prioritized, function($a, $b) {
            $al = $a['points_recoverable'] ?? -1;
            $bl = $b['points_recoverable'] ?? -1;
            if ($al !== $bl) {
                return $bl <=> $al;
            }
            $priority_order = ['High' => 3, 'Medium' => 2, 'Low' => 1];
            return $priority_order[$b['priority']] - $priority_order[$a['priority']];
        });

        return $prioritized;
    }
    
    /**
     * Determine suggestion priority based on content
     * 
     * @param string $suggestion Suggestion text
     * @return string Priority level
     */
    private function determine_suggestion_priority(string $suggestion): string {
        $high_priority_keywords = ['title', 'keyword', 'content quality', 'heading'];
        $medium_priority_keywords = ['meta description', 'internal link', 'readability'];
        
        $suggestion_lower = strtolower($suggestion);
        
        foreach ($high_priority_keywords as $keyword) {
            if (strpos($suggestion_lower, $keyword) !== false) {
                return 'High';
            }
        }
        
        foreach ($medium_priority_keywords as $keyword) {
            if (strpos($suggestion_lower, $keyword) !== false) {
                return 'Medium';
            }
        }
        
        return 'Low';
    }
    
    /**
     * Estimate impact of implementing suggestion
     * 
     * @param string $suggestion Suggestion text
     * @return string Impact level
     */
    private function estimate_impact(string $suggestion): string {
        // Simple heuristic - can be enhanced with ML
        if (strpos(strtolower($suggestion), 'title') !== false) { return 'High';
        }
        if (strpos(strtolower($suggestion), 'content') !== false) { return 'High';
        }
        if (strpos(strtolower($suggestion), 'keyword') !== false) { return 'Medium';
        }
        return 'Low';
    }
    
    /**
     * Estimate effort required to implement suggestion
     *
     * @param string $suggestion Suggestion text
     * @return string Effort level
     */
    private function estimate_effort(string $suggestion): string {
        // Simple heuristic - can be enhanced with ML
        if (strpos(strtolower($suggestion), 'rewrite') !== false) { return 'High';
        }
        if (strpos(strtolower($suggestion), 'add') !== false) { return 'Medium';
        }
        if (strpos(strtolower($suggestion), 'optimize') !== false) { return 'Medium';
        }
        return 'Low';
    }
    private function calculate_topic_relevance(string $content, string $target_keyword): float {
        if (empty($content) || empty($target_keyword)) {
            return 0.0;
        }

        // Occurrences and the word count both come from the reading text, so
        // shortcode syntax is in neither.
        $content_lower = self::lower(self::reading_text_of($content));
        $keyword_lower = self::lower($target_keyword);

        // Calculate keyword and semantic term frequency
        $keyword_count = substr_count($content_lower, $keyword_lower);
        // English-equivalent words, so a Japanese body is not a near-zero
        // denominator that reads every keyword as stuffing (#1291).
        $word_count = \ThinkRank\SEO\Word_Count_Index::count_word_equivalents($content_lower);

        if ($word_count === 0) {
            return 0.0;
        }

        // Base relevance from keyword presence
        $keyword_density = ($keyword_count / $word_count) * 100;
        $base_relevance = min(1.0, $keyword_density / 2.0); // Optimal around 1-2%

        // Boost for semantic variations
        $semantic_boost = $this->calculate_semantic_boost($content_lower, $keyword_lower);

        return min(1.0, $base_relevance + $semantic_boost);
    }

    /**
     * Calculate semantic boost for related terms
     *
     * @param string $content Content text (lowercase)
     * @param string $keyword Target keyword (lowercase)
     * @return float Semantic boost (0-0.3)
     */
    private function calculate_semantic_boost(string $content, string $keyword): float {
        // Simple semantic term detection - can be enhanced with NLP
        $semantic_terms = $this->get_semantic_terms($keyword);
        $boost = 0.0;

        foreach ($semantic_terms as $term) {
            if (strpos($content, $term) !== false) {
                $boost += 0.05; // Small boost per semantic term
            }
        }

        return min(0.3, $boost); // Cap at 30% boost
    }

    /**
     * Get semantic terms for a keyword
     *
     * @param string $keyword Target keyword
     * @return array Semantic terms
     */
    private function get_semantic_terms(string $keyword): array {
        // Simple semantic term generation - can be enhanced with AI/NLP
        $terms = [];

        // Add plural/singular variations
        if (substr($keyword, -1) === 's') {
            $terms[] = rtrim($keyword, 's');
        } else {
            $terms[] = $keyword . 's';
        }

        // Add common related terms based on keyword
        $keyword_lower = self::lower($keyword);

        // SEO-related terms
        if (strpos($keyword_lower, 'seo') !== false) {
            $terms = array_merge($terms, ['optimization', 'search engine', 'ranking', 'visibility']);
        }

        // WordPress-related terms
        if (strpos($keyword_lower, 'wordpress') !== false) { // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- lowercase on purpose: the haystack is strtolower()ed.
            $terms = array_merge($terms, ['wp', 'plugin', 'theme', 'cms']);
        }

        return $terms;
    }

    /**
     * Keyword density (%) of the target keyword across the plain-text body.
     *
     * @param string $content        Raw/HTML content.
     * @param string $target_keyword Target keyword.
     * @return float Density percentage (0 when no keyword/content).
     */
    private function keyword_density(string $content, string $target_keyword): float {
        if (empty($content) || empty($target_keyword)) {
            return 0.0;
        }
        // Numerator and denominator from the same reading text. Counting the
        // keyword in wp_strip_all_tags() output found it inside shortcode
        // attributes the word count no longer includes.
        $plain = self::lower(self::reading_text_of($content));
        $word_count = \ThinkRank\SEO\Word_Count_Index::count_word_equivalents($plain);
        if ($word_count === 0) {
            return 0.0;
        }
        $occurrences = substr_count($plain, self::lower($target_keyword));
        return ($occurrences / $word_count) * 100;
    }

    /**
     * Whether the target keyword (or a semantic variation) appears in the body.
     *
     * @param string $content        Raw/HTML content.
     * @param string $target_keyword Target keyword.
     * @return bool
     */
    private function keyword_in_content(string $content, string $target_keyword): bool {
        if (empty($content) || empty($target_keyword)) {
            return false;
        }
        $plain = self::lower(wp_strip_all_tags($content));
        if (strpos($plain, self::lower($target_keyword)) !== false) {
            return true;
        }
        return $this->check_semantic_keyword_match($plain, $target_keyword);
    }

    /**
     * Whether the keyword appears early (first paragraph / first ~10% of words).
     *
     * @param string $content        Raw/HTML content.
     * @param string $target_keyword Target keyword.
     * @return bool
     */
    private function keyword_in_first_paragraph(string $content, string $target_keyword): bool {
        if (empty($content) || empty($target_keyword)) {
            return false;
        }
        $plain = self::lower(self::reading_text_of($content));
        $words = preg_split('/\s+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $window = array_slice($words, 0, max(50, (int) ceil(count($words) * 0.1)));
        return strpos(implode(' ', $window), self::lower($target_keyword)) !== false;
    }

    /**
     * Whether the keyword appears in any subheading (H2–H6).
     *
     * @param array  $headings       Extracted headings (each with 'level' + 'text').
     * @param string $target_keyword Target keyword.
     * @return bool
     */
    private function keyword_in_subheadings(array $headings, string $target_keyword): bool {
        if (empty($target_keyword)) {
            return false;
        }
        $keyword_lower = self::lower($target_keyword);
        foreach ($headings as $heading) {
            if ((int) ($heading['level'] ?? 0) < 2) {
                continue;
            }
            $text = self::lower((string) ($heading['text'] ?? ''));
            if ($text !== '' && strpos($text, $keyword_lower) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Days elapsed since a MySQL datetime string, or null when unparseable.
     *
     * @param string $datetime MySQL datetime (e.g. post_modified).
     * @return int|null
     */
    private function days_since(string $datetime): ?int {
        $datetime = trim($datetime);
        if ($datetime === '' || strpos($datetime, '0000-00-00') === 0) {
            return null;
        }
        $ts = strtotime($datetime);
        if ($ts === false) {
            return null;
        }
        // strtotime() returns a real unix timestamp, so this must compare against
        // one: current_time('timestamp') is offset by the site timezone and made
        // every "days ago" figure wrong by that offset.
        $now = time();
        return (int) floor(($now - $ts) / 86400);
    }

    /**
     * Whether the keyword appears in the meta description.
     *
     * @param string $meta_description Meta description text.
     * @param string $target_keyword  Target keyword.
     * @return bool
     */
    private function keyword_in_meta(string $meta_description, string $target_keyword): bool {
        if ($meta_description === '' || $target_keyword === '') {
            return false;
        }
        return strpos(self::lower($meta_description), self::lower($target_keyword)) !== false;
    }

    /**
     * Whether the keyword appears in any image alt text.
     *
     * @param array  $images         Images (each with an 'alt' key).
     * @param string $target_keyword Target keyword.
     * @return bool
     */
    private function keyword_in_alt(array $images, string $target_keyword): bool {
        if ($target_keyword === '') {
            return false;
        }
        $keyword_lower = self::lower($target_keyword);
        foreach ($images as $image) {
            $alt = self::lower((string) ($image['alt'] ?? ''));
            if ($alt !== '' && strpos($alt, $keyword_lower) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the title contains a common power word (CTR booster).
     *
     * @param string $title  Post title.
     * @param string $locale The title's locale, or '' for the site's.
     * @return bool
     */
    private function title_has_power_word(string $title, string $locale = ''): bool {
        $title_lower = self::lower($title);
        foreach (self::get_title_power_words($locale) as $word) {
            if (strpos($title_lower, $word) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The power words rewarded by the title check. Single source of truth so the
     * AI title improver can require the generated title to actually contain one.
     *
     * Per language since #1298, with the `thinkrank_title_power_words` filter;
     * see Text_Language.
     *
     * @param string $locale The title's locale, or '' for the site's.
     * @return string[]
     */
    public static function get_title_power_words(string $locale = ''): array {
        return Text_Language::title_power_words($locale);
    }

    /**
     * The emotion/sentiment words rewarded by the title check. Single source of
     * truth shared with the AI title improver so a generated title satisfies the
     * same validation.
     *
     * Per language since #1298, with the `thinkrank_title_sentiment_words`
     * filter; see Text_Language.
     *
     * @param string $locale The title's locale, or '' for the site's.
     * @return string[]
     */
    public static function get_title_sentiment_words(string $locale = ''): array {
        return Text_Language::title_sentiment_words($locale);
    }

    /**
     * Whether the title carries an emotional/sentiment word (positive or
     * negative), which Rank Math rewards for higher engagement.
     *
     * @param string $title  Post title.
     * @param string $locale The title's locale, or '' for the site's.
     * @return bool
     */
    private function title_has_sentiment_word(string $title, string $locale = ''): bool {
        $title_lower = self::lower($title);
        foreach (self::get_title_sentiment_words($locale) as $word) {
            if (strpos($title_lower, $word) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Assess content depth based on word count
     *
     * @param int $word_count Word count
     * @return string Depth assessment
     */
    private function assess_content_depth(int $word_count): string {
        if ($word_count >= 2000) { return 'Comprehensive';
        }
        if ($word_count >= 1000) { return 'Detailed';
        }
        if ($word_count >= 500) { return 'Moderate';
        }
        if ($word_count >= 300) { return 'Basic';
        }
        return 'Insufficient';
    }
    private function score_content_freshness(array $content_data): array {
        $max_score = $this->scoring_factors['content_freshness'];
        $suggestions = [];

        // Derive freshness from the real last-modified date when available
        // (live editing has no stored date yet -> treat as fresh).
        $days = $this->days_since((string) ($content_data['post_modified'] ?? ''));

        if ($days === null || $days <= 180) {
            $score = $max_score;
            $status = 'Current';
        } elseif ($days <= 365) {
            $score = (int) round($max_score * 0.66);
            $status = 'Aging';
            $suggestions[] = $this->suggest('freshness_6_12_months');
        } else {
            $score = (int) round($max_score * 0.33);
            $status = 'Stale';
            $suggestions[] = $this->suggest('freshness_over_a_year');
        }

        return [
            'score' => $score,
            'max_score' => $max_score,
            'suggestions' => $suggestions,
            'details' => [
                'freshness_status' => $status,
                'days_since_modified' => $days,
            ],
        ];
    }
    /**
     * Resolve a post's content into something worth analyzing.
     *
     * Delegates to Builder_Content, which knows where each page builder keeps
     * its text. Kept as the historical entry point for existing callers.
     *
     * @since 1.23.0
     *
     * @param \WP_Post $post Post being analyzed.
     * @return string Content to analyze.
     */
    public static function resolve_analyzable_content(\WP_Post $post): string {
        if (!class_exists('\ThinkRank\SEO\Builder_Content')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-builder-content.php';
        }

        return \ThinkRank\SEO\Builder_Content::resolve($post);
    }

    /**
     * Resolve editor-supplied live content into something worth analyzing.
     *
     * @since 1.23.0
     *
     * @param string   $live_content Markup supplied by the editor.
     * @param \WP_Post $post         Post the markup belongs to.
     * @return string Content to analyze.
     */
    public static function resolve_live_content(string $live_content, \WP_Post $post): string {
        if (!class_exists('\ThinkRank\SEO\Builder_Content')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-builder-content.php';
        }

        // Bind the live markup to the post the render makes current. Since #862
        // the resolver runs setup_postdata() on this post, so a shortcode that
        // builds its output from the current post's content — get_the_content(),
        // get_post()->post_content, as a table of contents or a reading-time
        // shortcode does — otherwise read the last saved body while the unsaved
        // markup rendered around it, and lagged a save behind (#864).
        //
        // A clone, not the caller's object: the post is current only for the
        // duration of the render and the caller's $post must come back
        // unchanged. `thinkrank_analyzable_content` receives the clone too,
        // which is what makes $post->post_content there agree with the markup
        // being analyzed on the live path.
        $bound               = clone $post;
        $bound->post_content = $live_content;

        return \ThinkRank\SEO\Builder_Content::resolve_markup($live_content, $bound);
    }

    public function analyze_post_content(int $post_id): array {
        $post = get_post($post_id);
        if (!$post) {
            return [];
        }

        $content = self::resolve_analyzable_content($post);
        $title = $post->post_title;

        // Extract headings from content
        $headings = $this->extract_headings($content);

        // Count the markup, not wp_strip_all_tags() output: stripping deletes
        // tags without a space, so "five</p><p>six" would already be one word
        // before the counter saw it.
        $word_count = $this->calculate_word_count_js_style($content);

        // Readability by the post's own language (#1298).
        $locale = Language_Resolver::resolve_locale($post_id);
        $readability_score = $this->calculate_readability_score($content, $locale);

        // Count links
        $internal_links = $this->count_internal_links($content);
        $external_links = $this->count_external_links($content);
        $external_dofollow_links = $this->count_external_dofollow_links($content);

        // Analyze images
        $images = $this->with_paired_acf_alt($this->analyze_images($content), $content, $post_id);

        // Get URL
        $url = get_permalink($post_id);

        return [
            'content' => $content,
            'title' => $title,
            'headings' => $headings,
            'word_count' => $word_count,
            'readability_score' => $readability_score,
            'locale' => $locale,
            'internal_links' => $internal_links,
            'external_links' => $external_links,
            'external_dofollow_links' => $external_dofollow_links,
            'images' => $images,
            'url' => $url,
            'slug' => $post->post_name,
            'post_modified' => $post->post_modified,
            'schema_present' => $this->detect_schema_present($content)
                || $this->thinkrank_schema_active($post),
        ];
    }

    /**
     * Build the human-readable readability label (mirrors the editor's
     * calculateReadabilityScore: "<level> (<flesch>)") from analyzed content.
     *
     * @param array $content_data Output of analyze_post_content()/analyze_live_content()
     * @return string Readability label, e.g. "Standard (62)"
     */
    private function format_readability_label(array $content_data): string {
        if ((int) ($content_data['word_count'] ?? 0) === 0) {
            return 'No content';
        }

        $rounded = (int) round((float) ($content_data['readability_score'] ?? 0));

        if ($rounded >= 90) {
            $level = __('Very Easy', 'thinkrank');
        } elseif ($rounded >= 80) {
            $level = __('Easy', 'thinkrank');
        } elseif ($rounded >= 70) {
            $level = __('Fairly Easy', 'thinkrank');
        } elseif ($rounded >= 60) {
            $level = __('Standard', 'thinkrank');
        } elseif ($rounded >= 50) {
            $level = __('Fairly Difficult', 'thinkrank');
        } elseif ($rounded >= 30) {
            $level = __('Difficult', 'thinkrank');
        } else {
            $level = __('Very Difficult', 'thinkrank');
        }

        return "{$level} ({$rounded})";
    }

    /**
     * Derive the content-quality label (mirrors the editor's
     * calculateContentQuality: word count + long-paragraph + subheading scoring)
     * so persisted scores carry a non-null quality value.
     *
     * @param array $content_data Output of analyze_post_content()/analyze_live_content()
     * @return string One of: No content, Good, OK, Needs improvement
     */
    private function derive_content_quality(array $content_data): string {
        $word_count = (int) ($content_data['word_count'] ?? 0);
        if ($word_count === 0) {
            return 'No content';
        }

        $final = $this->derive_content_quality_score($content_data);

        if ($final >= 80) {
            return 'Good';
        }
        if ($final >= 50) {
            return 'OK';
        }

        return 'Needs improvement';
    }

    /**
     * Numeric content-quality score (0-100): word count + long-paragraph +
     * subheading distribution. Shared by the quality label and the
     * satisfying-content factor so both stay in sync.
     *
     * @param array $content_data Output of analyze_post_content()/analyze_live_content()
     * @return int Quality score 0-100.
     */
    private function derive_content_quality_score(array $content_data): int {
        $word_count = (int) ($content_data['word_count'] ?? 0);
        if ($word_count === 0) {
            return 0;
        }

        $content = (string) ($content_data['content'] ?? '');
        $score = 0;

        // 1. Word count (industry standard: 300+ words).
        if ($word_count >= 600) {
            $score += 100;
        } elseif ($word_count >= 300) {
            $score += 50;
        }

        // 2. Long paragraphs (flag paragraphs over 150 words).
        $long_paragraphs = 0;
        if (preg_match_all('/<p[^>]*>(.*?)<\/p>/is', $content, $matches)) {
            foreach ($matches[1] as $paragraph) {
                if ($this->calculate_word_count_js_style($paragraph) > 150) {
                    $long_paragraphs++;
                }
            }
        }
        if ($long_paragraphs === 0) {
            $score += 100;
        } elseif ($long_paragraphs <= 2) {
            $score += 50;
        }

        // 3. Subheading distribution (H2–H6, ~one per 300 words).
        $subheadings = 0;
        foreach ((array) ($content_data['headings'] ?? []) as $heading) {
            if ((int) ($heading['level'] ?? 0) >= 2) {
                $subheadings++;
            }
        }
        $expected = (int) floor($word_count / 300);
        if ($subheadings > 0 && $subheadings >= $expected) {
            $score += 100;
        } elseif ($subheadings > 0) {
            $score += 50;
        }

        return (int) round($score / 3);
    }

    /**
     * Extract headings from content
     *
     * @param string $content Content HTML
     * @return array Array of headings with levels
     */
    private function extract_headings(string $content): array {
        $headings = [];

        // Match H1-H6 tags
        if (preg_match_all('/<h([1-6])[^>]*>(.*?)<\/h[1-6]>/i', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $headings[] = [
                    'level' => (int)$match[1],
                    'text' => wp_strip_all_tags($match[2]),
                ];
            }
        }

        return $headings;
    }

    /**
     * Calculate readability score on the 0-100 reading-ease scale.
     *
     * Flesch Reading Ease for English, Kandel-Moles for French, with the
     * syllables counted by that language's rules (#1298); see Text_Language.
     *
     * @param string $content Content text
     * @param string $locale  The content's locale, or '' for the site's
     * @return float Readability score
     */
    private function calculate_readability_score(string $content, string $locale = ''): float {
        // Sentences, words and syllables all come from one reading text. The
        // word count drops shortcode syntax and punctuation-only tokens; when
        // sentences and syllables were still read off wp_strip_all_tags()
        // output, "[vc_column width="1/2"]" added syllables (and, with a "." in
        // an attribute, sentences) to a word count that did not include it,
        // and a WPBakery page's Flesch fell from 65 to 46.
        $text = self::reading_text_of($content);

        if ('' === $text) {
            return 0;
        }

        $sentence_count = self::count_sentences($text);
        $word_count     = \ThinkRank\SEO\Word_Count_Index::count_words($text);
        $syllable_count = Text_Language::count_syllables($text, $locale);

        if ($sentence_count === 0 || $word_count === 0) {
            return 0;
        }

        $score = Text_Language::reading_ease($word_count, $sentence_count, $syllable_count, $locale);

        return max(0, min(100, $score));
    }

    /**
     * Count the sentences in reading text.
     *
     * A sentence is a run of text between terminal punctuation that holds at
     * least one letter or digit. A fragment with no word in it (the space
     * after the final full stop, a stray "!" between two "?") is not a
     * sentence. contentAnalysis.js countSentences() applies the same rule.
     *
     * @since 2.14.2
     *
     * @param string $text Text as returned by {@see self::reading_text_of()}.
     * @return int
     */
    private static function count_sentences(string $text): int {
        $fragments = preg_split('/[.!?]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count(preg_grep('/[\p{L}\p{N}]/u', $fragments) ?: []);
    }


    /**
     * Count internal links in content
     *
     * @param string $content Content HTML
     * @return int Internal link count
     */
    private function count_internal_links(string $content): int {
        $site_url = get_site_url();
        $count = 0;

        if (preg_match_all('/<a[^>]+href=["\']([^"\']+)["\'][^>]*>/i', $content, $matches)) {
            foreach ($matches[1] as $url) {
                if (strpos($url, $site_url) !== false || strpos($url, '/') === 0) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Count external links in content
     *
     * @param string $content Content HTML
     * @return int External link count
     */
    private function count_external_links(string $content): int {
        $site_url = get_site_url();
        $count = 0;

        if (preg_match_all('/<a[^>]+href=["\']([^"\']+)["\'][^>]*>/i', $content, $matches)) {
            foreach ($matches[1] as $url) {
                if (strpos($url, 'http') === 0 && strpos($url, $site_url) === false) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Count external links that pass link equity (not rel="nofollow").
     * Mirrors Rank Math's "external dofollow link" check.
     *
     * @param string $content Content HTML
     * @return int External dofollow link count
     */
    private function count_external_dofollow_links(string $content): int {
        $site_url = get_site_url();
        $count = 0;

        if (preg_match_all('/<a\b[^>]*>/i', $content, $matches)) {
            foreach ($matches[0] as $tag) {
                if (!preg_match('/href=["\']([^"\']+)["\']/i', $tag, $href)) {
                    continue;
                }
                $url = $href[1];
                $is_external = strpos($url, 'http') === 0 && strpos($url, $site_url) === false;
                if (!$is_external) {
                    continue;
                }
                if (preg_match('/rel=["\'][^"\']*\bnofollow\b[^"\']*["\']/i', $tag)) {
                    continue;
                }
                $count++;
            }
        }

        return $count;
    }

    /**
     * Analyze images in content
     *
     * @param string $content Content HTML
     * @return array Image analysis data
     */
    /**
     * Detect structured data embedded directly in the content (JSON-LD script
     * blocks or microdata attributes). Site-wide schema injected at render time
     * is a separate feature and intentionally out of scope here.
     *
     * @param string $content Raw/HTML content.
     * @return bool
     */
    private function detect_schema_present(string $content): bool {
        if ($content === '') {
            return false;
        }
        return stripos($content, 'application/ld+json') !== false
            || stripos($content, 'itemscope') !== false
            || stripos($content, 'itemtype') !== false;
    }

    /**
     * Whether ThinkRank emits structured data for this post at render time.
     *
     * Either from the post type's Global SEO schema or from a deployed row.
     * Neither counts for a post that suppresses all of its schema (#821): its
     * deployed rows stay active in the table while suppressed, and the type's
     * schema is withheld too, so crediting them would hide the "add
     * structured data" suggestion on a page that has none.
     *
     * @param \WP_Post $post Post being scored.
     * @return bool
     */
    private function thinkrank_schema_active(\WP_Post $post): bool {
        if (class_exists('ThinkRank\\Frontend\\Schema_Graph')
            && \ThinkRank\Frontend\Schema_Graph::schema_suppressed_for_post((int) $post->ID)
        ) {
            return false;
        }

        return $this->thinkrank_global_schema_active((string) $post->post_type)
            || $this->thinkrank_deployed_schema_active($post);
    }

    /**
     * Whether ThinkRank's Global SEO schema output is active for a post type.
     *
     * ThinkRank injects JSON-LD at render time (wp_head) when a schema type is
     * configured for the post type, so a post can have valid structured data
     * even when none is embedded in the post body. The score credits this so the
     * "add structured data" suggestion reflects ThinkRank's own schema engine.
     *
     * Asks the front end rather than reading the saved option: with nothing
     * saved for a post type the output still falls back to its per-type default
     * (Product for WooCommerce products, WebPage for public CPTs), so reading
     * the option alone suggested schema for content that already had it, and
     * that suggestion's fix replaced the products' Product schema (#1048).
     *
     * @param string $post_type Post type slug.
     * @return bool
     */
    private function thinkrank_global_schema_active(string $post_type): bool {
        if ($post_type === '') {
            return false;
        }

        if (class_exists('ThinkRank\\Frontend\\Global_SEO_Schema_Output')) {
            return (new \ThinkRank\Frontend\Global_SEO_Schema_Output())->would_output_schema($post_type);
        }

        $all_settings = get_option('thinkrank_global_seo_settings', []);
        return !empty($all_settings[$post_type]['schema_type']);
    }

    /**
     * Whether the Schema Manager has an active deployed schema for this post.
     *
     * Per-post schema deployed from the editor's Schema tab is stored in the
     * Schema Manager's own table and emitted at wp_head by
     * Frontend\SEO_Manager::output_site_schema_markup(). Neither
     * detect_schema_present() (body scan) nor thinkrank_global_schema_active()
     * (post-type option) sees it, so without this the score reported "no
     * structured data" for posts that do emit it.
     *
     * Mirrors the context_type whitelist the emitter and the metabox both use, so
     * the lookup targets the same row the front end reads.
     *
     * @param \WP_Post $post Post being scored.
     * @return bool
     */
    private function thinkrank_deployed_schema_active(\WP_Post $post): bool {
        if (!class_exists('ThinkRank\\SEO\\Schema_Management_System')) {
            $manager_file = THINKRANK_PLUGIN_DIR . 'includes/seo/class-schema-management-system.php';
            if (!file_exists($manager_file)) {
                return false;
            }
            require_once $manager_file;
        }

        $context_type = \ThinkRank\SEO\Schema_Management_System::context_type_for_post_type((string) $post->post_type);

        try {
            $manager = new \ThinkRank\SEO\Schema_Management_System();
            return !empty($manager->get_deployed_schemas($context_type, (int) $post->ID));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Give images with no alt text the alt Image SEO prints from a paired ACF field.
     *
     * The saved post's fields are what the page renders, so the keyword
     * checks read the same alt text a visitor gets (#1869). Nothing is read
     * unless "Enable alt attributes" is on and a pair is saved.
     *
     * @since 2.28.0
     * @param array  $images  analyze_images() result, in document order.
     * @param string $content The content the images were read from.
     * @param int    $post_id Post being analyzed.
     * @return array
     */
    private function with_paired_acf_alt(array $images, string $content, int $post_id): array {
        if ([] === $images || !class_exists('ThinkRank\\SEO\\Image_SEO_Manager')) {
            return $images;
        }

        $manager  = new \ThinkRank\SEO\Image_SEO_Manager();
        $settings = $manager->get_settings('site');
        if (empty($settings['add_missing_alt']) || empty($settings[\ThinkRank\SEO\Acf_Image_Alt::SETTING])) {
            return $images;
        }

        // The same tags, in the same order, as analyze_images() read.
        if (!preg_match_all('/<img[^>]+>/i', $content, $tags)) {
            return $images;
        }

        foreach ($images as $i => $image) {
            if ('' !== trim((string) ($image['alt'] ?? '')) || '' === (string) ($image['src'] ?? '')) {
                continue;
            }

            // Marked decorative: Image SEO leaves it without alt text too.
            $tag = (string) ($tags[0][$i] ?? '');
            if (preg_match('/\s(?:role\s*=\s*["\']?\s*(?:presentation|none)\b|aria-hidden\s*=\s*["\']?\s*true\b)/i', $tag)) {
                continue;
            }

            $attachment_id = \ThinkRank\SEO\Attachment_Lookup::id_from_url(
                (string) $image['src'],
                \ThinkRank\SEO\Attachment_Lookup::hint_from_markup($tag)
            );

            $alt = $manager->paired_acf_alt($post_id, $attachment_id, $settings);
            if ('' !== $alt) {
                $images[$i]['alt'] = $alt;
            }
        }

        return $images;
    }

    private function analyze_images(string $content): array {
        $images = [];

        if (preg_match_all('/<img[^>]+>/i', $content, $matches)) {
            foreach ($matches[0] as $img_tag) {
                $alt = '';
                if (preg_match('/alt=["\']([^"\']*)["\']/', $img_tag, $alt_match)) {
                    $alt = $alt_match[1];
                }

                $src = '';
                if (preg_match('/src=["\']([^"\']*)["\']/', $img_tag, $src_match)) {
                    $src = $src_match[1];
                }

                $images[] = [
                    'src' => $src,
                    'alt' => $alt,
                ];
            }
        }

        return $images;
    }

    /**
     * Save SEO score to database
     *
     * @param int $post_id Post ID
     * @param int $user_id User ID
     * @param array $score_data Score data
     * @return int|false Score ID or false on failure
     */
    public function save_score(int $post_id, int $user_id, array $score_data) {
        global $wpdb;

        $table_name = $wpdb->prefix . 'thinkrank_seo_scores';

        // Prepare data for insertion
        $insert_data = [
            'post_id' => $post_id,
            'user_id' => $user_id,
            // Rounded, not truncated by the %d format below, for a score that
            // did not come from compute_score() (#1311).
            'overall_score' => (int) round((float) $score_data['overall_score']),
            'score_breakdown' => wp_json_encode($score_data['score_breakdown']),
            'suggestions' => wp_json_encode($score_data['suggestions']),
            'grade' => $score_data['grade'],
            'algorithm_version' => $score_data['algorithm_version'] ?? '2024.1',
            'calculated_at' => $score_data['calculated_at'],
            'created_at' => current_time('mysql'),
        ];

        $format = [
            '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s'
        ];

        // Add readability_score if provided
        if (isset($score_data['readability_score'])) {
            $insert_data['readability_score'] = $score_data['readability_score'];
            $format[] = '%s';
        }

        // Add content_quality if provided
        if (isset($score_data['content_quality'])) {
            $insert_data['content_quality'] = $score_data['content_quality'];
            $format[] = '%s';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SEO score storage requires direct database access
        $result = $wpdb->insert(
            $table_name,
            $insert_data,
            $format
        );

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Get score history for a post
     *
     * @param int $post_id Post ID
     * @param int $limit Number of scores to retrieve
     * @return array Score history
     */
    public function get_score_history(int $post_id, int $limit = 10): array {
        global $wpdb;

        // Get table name and escape it properly (table names cannot be parameterized)
        $table_name = esc_sql($wpdb->prefix . 'thinkrank_seo_scores');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SEO score history requires direct database access
        $results = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is properly escaped using esc_sql()
                "SELECT * FROM `{$table_name}` WHERE post_id = %d ORDER BY created_at DESC LIMIT %d",
                $post_id,
                $limit
            ),
            ARRAY_A
        );

        // Decode JSON fields
        foreach ($results as &$result) {
            $result['score_breakdown'] = json_decode($result['score_breakdown'], true);
            $result['suggestions'] = json_decode($result['suggestions'], true);
        }

        return $results ?: [];
    }

    /**
     * Get latest score for a post
     *
     * @param int $post_id Post ID
     * @return array|null Latest score data
     */
    public function get_latest_score(int $post_id): ?array {
        $history = $this->get_score_history($post_id, 1);
        return !empty($history) ? $history[0] : null;
    }

    /**
     * Score mobile experience - NEW 2025 factor (5 points)
     *
     * @param array $content_data Content analysis data
     * @return array Scoring result
     */
    private function score_mobile_experience(array $content_data): array {
        $max = $this->scoring_factors['mobile_experience'];

        // Mobile experience is theme/site-level, not controlled by post content
        // — but the plugin already measures it. When a mobile Lighthouse score
        // has been collected, score against it; the "benefit of the doubt" below
        // is for sites nobody has measured, not for sites measured as slow.
        $performance_score = $this->measured_performance_score();

        if ($performance_score === null) {
            return [
                'score' => $max,
                'max_score' => $max,
                'suggestions' => [$this->suggest('mobile_assumed')],
                'details' => ['mobile_score' => 'Assumed adequate', 'measured' => false],
            ];
        }

        $score = (int) round($max * $performance_score / 100);

        return [
            'score' => $score,
            'max_score' => $max,
            'suggestions' => $score < $max
                ? [$this->suggest('mobile_speed', (string) $performance_score)]
                : [],
            'details' => [
                'mobile_score' => $performance_score,
                'measured' => true,
                'source' => 'pagespeed_mobile',
            ],
        ];
    }

    /**
     * The last collected mobile Lighthouse score, or null when unmeasured.
     *
     * Memoised per instance: compute_score() asks twice, and a post-list screen
     * scores a page of posts at a time.
     *
     * Every failure — no performance module, no collected row, an unreadable
     * table — resolves to null, which the callers read as "not measured" and
     * answer with the full-credit fallback. A site is never penalised for
     * ThinkRank being unable to look.
     *
     * @since 2.3.1
     * @return int|null Score 0-100, or null when nothing has been collected.
     */
    private function measured_performance_score(): ?int {
        $measurement = $this->measured_performance();

        if ($measurement === null || !isset($measurement['performance_score'])) {
            return null;
        }

        $score = $measurement['performance_score'];

        if (!is_numeric($score)) {
            return null;
        }

        return (int) round(max(0, min(100, (float) $score)));
    }

    /**
     * The last collected mobile measurement, or null when there is none.
     *
     * @since 2.3.1
     * @return array|null { core_web_vitals: array, performance_score: float|null }
     */
    private function measured_performance(): ?array {
        if ($this->measured_performance_resolved) {
            return $this->measured_performance;
        }

        $this->measured_performance_resolved = true;

        if (!class_exists('ThinkRank\\SEO\\Performance_Monitoring_Manager')) {
            return null;
        }

        try {
            $manager = new \ThinkRank\SEO\Performance_Monitoring_Manager();
            // Mobile deliberately: Google indexes mobile-first, and it is the
            // device the mobile_experience factor is named after.
            $this->measured_performance = $manager->get_stored_performance_measurement('mobile');
        } catch (\Throwable $e) {
            $this->measured_performance = null;
        }

        return $this->measured_performance;
    }

    /**
     * Score core web vitals - 2025 version (3 points)
     *
     * @param array $content_data Content analysis data
     * @return array Scoring result
     */
    private function score_core_web_vitals(array $content_data): array {
        $max = $this->scoring_factors['core_web_vitals'];

        // Not derivable from post content — but it is measured, and the audit
        // stores LCP, INP and CLS with a rating each. Score against those when
        // they exist; fall back to the benefit of the doubt when they do not.
        $rated = $this->measured_vitals_score();

        if ($rated === null) {
            return [
                'score' => $max,
                'max_score' => $max,
                'suggestions' => [$this->suggest('vitals_assumed')],
                'details' => ['vitals_status' => 'Assumed adequate', 'measured' => false],
            ];
        }

        $score = (int) round($max * $rated['average'] / 100);

        return [
            'score' => $score,
            'max_score' => $max,
            // Gated on the measurement, not the rounded score: two good metrics
            // and one needing improvement averages 88.33, which rounds to the
            // full 3 of 3 and used to swallow the suggestion naming the metric
            // that is actually failing.
            'suggestions' => !empty($rated['failing'])
                ? [$this->suggest('vitals_failing', implode(', ', $rated['failing']))]
                : [],
            'details' => [
                'vitals_status' => $rated['statuses'],
                'measured' => true,
                'source' => 'pagespeed_mobile',
            ],
        ];
    }

    /**
     * Rate the collected Core Web Vitals, or null when none were measured.
     *
     * Reuses the per-metric score the performance module already assigns
     * (good 100, needs improvement 65, poor 30) rather than inventing a second
     * scale, so the SEO score and the performance card cannot disagree about
     * whether a metric is healthy.
     *
     * Metrics with no stored value — fcp is not always collected — are skipped
     * rather than counted as failures.
     *
     * @since 2.3.1
     * @return array|null { average: float, statuses: array, failing: string[] }
     */
    private function measured_vitals_score(): ?array {
        $measurement = $this->measured_performance();
        $vitals      = $measurement['core_web_vitals'] ?? null;

        if (!is_array($vitals)) {
            return null;
        }

        $scores   = [];
        $statuses = [];
        $failing  = [];

        // The three Google ranks on. fcp is diagnostic and not a Core Web Vital.
        foreach (['lcp', 'inp', 'cls'] as $metric) {
            $data = $vitals[$metric] ?? null;

            if (!is_array($data) || !isset($data['value'], $data['score']) || $data['value'] === null) {
                continue;
            }

            $scores[]          = (float) $data['score'];
            $statuses[$metric] = $data['status'] ?? 'unknown';

            if (($data['status'] ?? '') !== 'good') {
                $failing[] = strtoupper($metric);
            }
        }

        if (empty($scores)) {
            return null;
        }

        return [
            'average'  => array_sum($scores) / count($scores),
            'statuses' => $statuses,
            'failing'  => $failing,
        ];
    }

    /**
     * Score internal linking - declining importance (1 point)
     *
     * @param array $content_data Content analysis data
     * @return array Scoring result
     */
    private function score_internal_linking(array $content_data): array {
        $internal_links = $content_data['internal_links'] ?? 0;
        $score = $internal_links > 0 ? 1 : 0;

        return [
            'score' => $score,
            'max_score' => $this->scoring_factors['internal_linking'],
            'suggestions' => $score === 0 ? [$this->suggest('internal_links')] : [],
            'details' => ['internal_links_count' => $internal_links]
        ];
    }

    /**
     * Score technical factors (1 point)
     *
     * @param array $content_data Content analysis data
     * @param array $metadata Post metadata
     * @param array $options Additional options
     * @return array Scoring result
     */
    private function score_technical_factors(array $content_data, array $metadata, array $options): array {
        $score = 0;
        $suggestions = [];

        // Meta description check
        $meta_desc = $metadata['description'] ?? '';
        if (!empty($meta_desc) && mb_strlen($meta_desc) >= self::DESCRIPTION_OPTIMAL_MIN && mb_strlen($meta_desc) <= self::DESCRIPTION_OPTIMAL_MAX) {
            $score += 0.5;
        } else {
            $suggestions[] = $this->suggest('meta_description_missing');
        }

        // Schema markup check (simplified)
        if (!empty($content_data['schema_present'])) {
            $score += 0.5;
        } else {
            $suggestions[] = $this->suggest('schema_missing');
        }

        return [
            'score' => $score,
            'max_score' => $this->scoring_factors['technical_factors'],
            'suggestions' => $suggestions,
            'details' => [
                'meta_description_length' => mb_strlen($meta_desc),
                'schema_present' => !empty($content_data['schema_present'])
            ]
        ];
    }

    /**
     * Get grade from score
     *
     * @param mixed $score Numeric score
     * @return string Letter grade
     */
    private function get_grade_from_score($score): string {
        $score = (int) $score; // Ensure it's an integer

        if ($score >= 95) { return 'A+';
        }
        if ($score >= 90) { return 'A';
        }
        if ($score >= 85) { return 'A-';
        }
        if ($score >= 80) { return 'B+';
        }
        if ($score >= 75) { return 'B';
        }
        if ($score >= 70) { return 'B-';
        }
        if ($score >= 65) { return 'C+';
        }
        if ($score >= 60) { return 'C';
        }
        if ($score >= 55) { return 'C-';
        }
        if ($score >= 45) { return 'D+';
        }
        if ($score >= 35) { return 'D';
        }
        return 'F';
    }

    /**
     * Analyze live content from editor (not saved to database yet)
     * Same as analyze_post_content but uses provided content instead of saved content
     *
     * @param string $live_content Live content from editor
     * @param int $post_id Post ID for metadata
     * @return array Content analysis data
     */
    public function analyze_live_content(string $live_content, int $post_id): array {
        $post = get_post($post_id);
        if (!$post) {
            return [];
        }

        // Resolve the live string the same way stored content is resolved. On a
        // builder page the editor hands over raw builder markup (the block
        // editor cannot render blocks it has no client-side registration for),
        // which analyzed as-is reads as zero words — the reason a Divi page
        // could show a correct saved score beside a live panel still claiming
        // "No content".
        $content = self::resolve_live_content($live_content, $post);
        $title = $post->post_title;

        // Extract headings from content
        $headings = $this->extract_headings($content);

        // Count the markup, not wp_strip_all_tags() output: stripping deletes
        // tags without a space, so "five</p><p>six" would already be one word
        // before the counter saw it.
        $word_count = $this->calculate_word_count_js_style($content);

        // Readability by the post's own language (#1298).
        $locale = Language_Resolver::resolve_locale($post_id);
        $readability_score = $this->calculate_readability_score($content, $locale);

        // Count links
        $internal_links = $this->count_internal_links($content);
        $external_links = $this->count_external_links($content);
        $external_dofollow_links = $this->count_external_dofollow_links($content);

        // Analyze images
        $images = $this->analyze_images($content);

        // Get URL
        $url = get_permalink($post_id);

        return [
            'content' => $content,
            'title' => $title,
            'headings' => $headings,
            'word_count' => $word_count,
            'readability_score' => $readability_score,
            'locale' => $locale,
            'internal_links' => $internal_links,
            'external_links' => $external_links,
            'external_dofollow_links' => $external_dofollow_links,
            'images' => $images,
            'url' => $url,
            'slug' => $post->post_name,
            'post_modified' => $post->post_modified,
            'schema_present' => $this->detect_schema_present($content)
                || $this->thinkrank_schema_active($post),
        ];
    }

    /**
     * Count the words a reader reads in HTML or text.
     *
     * The same extraction and counting as the thin content report
     * ({@see \ThinkRank\SEO\Word_Count_Index::reading_text()} and
     * {@see \ThinkRank\SEO\Word_Count_Index::count_words()}), so the editor
     * score and the report give one number for one page. Splitting on
     * whitespace counted shortcode syntax as words: a WPBakery page with 216
     * words of prose scored a word count of 325 while the report said 216
     * (#893 fixed the report only). It also counted tokens of punctuation
     * alone, such as a full stop after a link.
     *
     * Always words, whatever the locale's unit, because every threshold that
     * reads this value (content length, long paragraphs, headings per 300
     * words, readability, keyword density) is in words. Text in a script
     * written without spaces is converted to English-equivalent words
     * ({@see \ThinkRank\SEO\Word_Count_Index::count_word_equivalents()}):
     * split on whitespace, a whole Japanese article counted as a handful of
     * words and scored as thin (#1291).
     *
     * contentAnalysis.js calculateWordCount() applies the same two rules in
     * the editor.
     *
     * @param string $text HTML or text to count words in.
     * @return int Word count
     */
    private function calculate_word_count_js_style(string $text): int {
        if ('' === $text) {
            return 0;
        }

        return \ThinkRank\SEO\Word_Count_Index::count_word_equivalents(self::reading_text_of($text));
    }

    /**
     * The text a reader reads in HTML or text, as the word count sees it.
     *
     * Every check that divides by the word count (readability, keyword
     * density, topic relevance) reads its numerator from this same text, so
     * shortcode syntax is never on one side of a ratio and not the other.
     *
     * @since 2.14.2
     *
     * @param string $content HTML or text.
     * @return string Plain text, whitespace collapsed.
     */
    private static function reading_text_of(string $content): string {
        if ('' === $content) {
            return '';
        }

        if (!class_exists('\ThinkRank\SEO\Word_Count_Index')) {
            require_once THINKRANK_PLUGIN_DIR . 'includes/seo/class-word-count-index.php';
        }

        return \ThinkRank\SEO\Word_Count_Index::reading_text($content);
    }

    /**
     * Get existing score data for a post from database
     *
     * @param int $post_id Post ID
     * @return array|null Existing score data or null if not found
     */
    public function get_existing_score_data(int $post_id): ?array {
        global $wpdb;

        // Get table name and escape it properly (table names cannot be parameterized)
        $table_name = esc_sql($wpdb->prefix . 'thinkrank_seo_scores');

        // Get the most recent score for this post
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SEO score retrieval requires direct database access
        $result = $wpdb->get_row($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is properly escaped using esc_sql()
            "SELECT * FROM `{$table_name}`
             WHERE post_id = %d
             ORDER BY calculated_at DESC
             LIMIT 1",
            $post_id
        ), ARRAY_A);

        if (!$result) {
            return null;
        }

        // Decode JSON data (stored with json_encode)
        $score_breakdown = json_decode($result['score_breakdown'], true);
        $suggestions = json_decode($result['suggestions'], true);

        // Format the data to match the expected structure
        return [
            'overall_score' => (int) $result['overall_score'],
            'grade' => $result['grade'],
            'score_breakdown' => $score_breakdown,
            'suggestions' => $suggestions ?: [],
            'target_keyword' => null, // Not stored in database, will be provided by frontend
            'calculated_at' => $result['calculated_at'],
            'score_id' => $result['id']
        ];
    }
}
