<?php
/**
 * Usage Analytics REST API Endpoint
 *
 * Handles REST API endpoints for usage analytics data including AI usage, costs, and performance metrics
 *
 * @package ThinkRank\API
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\API;

use ThinkRank\Core\Database;
use ThinkRank\API\Traits\API_Cache;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Load API Cache trait
require_once THINKRANK_PLUGIN_DIR . 'includes/api/traits/trait-api-cache.php';

/**
 * Usage Analytics Endpoint Class
 *
 * Provides REST API endpoints for:
 * - /wp-json/thinkrank/v1/analytics/overview
 * - /wp-json/thinkrank/v1/analytics/usage
 * - /wp-json/thinkrank/v1/analytics/costs
 *
 * @since 1.0.0
 */
class Usage_Analytics_Endpoint {

    use API_Cache;
    
    /**
     * Database instance
     *
     * @var Database
     */
    private Database $database;
    
    /**
     * OpenAI pricing per 1M tokens (USD)
     */
    private const OPENAI_PRICING = [
        // GPT-6 models (official standard-tier pricing from OpenAI)
        'gpt-6.2-sol' => [
            'input' => 2.00,
            'output' => 10.00
        ],
        'gpt-6.1-terra' => [
            'input' => 1.00,
            'output' => 5.00
        ],
        'gpt-6-luna' => [
            'input' => 0.10,
            'output' => 0.50
        ],
        // GPT-5 models (shut down 11 Dec 2026; kept to price older usage)
        'gpt-5' => [
            'input' => 1.25,
            'output' => 10.00
        ],
        'gpt-5-mini' => [
            'input' => 0.25,
            'output' => 2.00
        ],
        'gpt-5-nano' => [
            'input' => 0.05,
            'output' => 0.40
        ],
        // GPT-4 models
        'gpt-4.1' => [
            'input' => 2.00,
            'output' => 8.00
        ],
        'gpt-4o' => [
            'input' => 2.50,
            'output' => 10.00
        ],
        'gpt-4-turbo' => [
            'input' => 10.00,
            'output' => 30.00
        ],
        // O3 models
        'o3-mini' => [
            'input' => 1.25,
            'output' => 5.00
        ],
        // Mini models
        'gpt-4o-mini' => [
            'input' => 0.15,
            'output' => 0.60
        ]
    ];
    
    /**
     * Claude pricing per 1M tokens (USD)
     * Model IDs sourced from https://docs.anthropic.com/en/docs/about-claude/models
     */
    private const CLAUDE_PRICING = [
        // Current models (recommended)
        'claude-opus-5' => [
            'input' => 5.00,
            'output' => 25.00
        ],
        'claude-opus-4-8' => [
            'input' => 5.00,
            'output' => 25.00
        ],
        'claude-sonnet-5' => [
            'input' => 2.00,
            'output' => 10.00
        ],
        'claude-haiku-4-5' => [
            'input' => 1.00,
            'output' => 5.00
        ],
        // Claude 4.x models
        'claude-opus-4-6' => [
            'input' => 5.00,
            'output' => 25.00
        ],
        'claude-sonnet-4-6' => [
            'input' => 3.00,
            'output' => 15.00
        ],
        // Claude 4.5 models
        'claude-haiku-4-5-20251001' => [
            'input' => 1.00,
            'output' => 5.00
        ],
        // Claude 3.5 models (legacy)
        'claude-3-5-sonnet-20241022' => [
            'input' => 3.00,
            'output' => 15.00
        ],
        'claude-3-5-haiku-20241022' => [
            'input' => 0.80,
            'output' => 4.00
        ],
        'claude-3-opus-20240229' => [
            'input' => 15.00,
            'output' => 75.00
        ]
    ];

    /**
     * Gemini pricing per 1M tokens (USD)
     */
    private const GEMINI_PRICING = [
        // Gemini 3.x models (tiered models use the base <=200k-token rate)
        'gemini-3.1-pro' => [
            'input' => 2.00,
            'output' => 12.00
        ],
        // The id the UI offers; 3.1 Pro ships only under -preview.
        'gemini-3.1-pro-preview' => [
            'input' => 2.00,
            'output' => 12.00
        ],
        'gemini-3.5-flash' => [
            'input' => 1.50,
            'output' => 9.00
        ],
        'gemini-3.1-flash-lite' => [
            'input' => 0.25,
            'output' => 1.50
        ],
        // Gemini 2.5 models
        'gemini-2.5-flash' => [
            'input' => 0.30,
            'output' => 2.50
        ],
        'gemini-2.5-flash-lite' => [
            'input' => 0.10,
            'output' => 0.40
        ],
        'gemini-2.5-pro' => [
            'input' => 1.25,
            'output' => 10.00
        ],
        // Gemini 2.0 models
        'gemini-2.0-flash' => [
            'input' => 0.10,
            'output' => 0.40
        ],
        // Gemini 1.5 models
        'gemini-1.5-flash' => [
            'input' => 0.075,
            'output' => 0.30
        ],
        'gemini-1.5-pro' => [
            'input' => 1.25,
            'output' => 5.00
        ]
    ];

    /**
     * OpenRouter pricing per 1M tokens (USD)
     *
     * OpenRouter passes through each upstream model's pricing; these are
     * representative rates for the curated model list used for cost estimates.
     */
    private const OPENROUTER_PRICING = [
        'openai/gpt-4o-mini' => [
            'input' => 0.15,
            'output' => 0.60
        ],
        'anthropic/claude-sonnet-5' => [
            'input' => 2.00,
            'output' => 10.00
        ],
        'google/gemini-3.5-flash' => [
            'input' => 1.50,
            'output' => 9.00
        ],
        // Retired upstream, kept so historical usage rows still price correctly.
        'anthropic/claude-3.5-sonnet' => [
            'input' => 3.00,
            'output' => 15.00
        ],
        'google/gemini-2.0-flash-001' => [
            'input' => 0.10,
            'output' => 0.40
        ],
        'meta-llama/llama-3.3-70b-instruct' => [
            'input' => 0.12,
            'output' => 0.30
        ],
        'deepseek/deepseek-chat' => [
            'input' => 0.14,
            'output' => 0.28
        ]
    ];

    /**
     * Options the cost estimate reads when a report is built, not when usage
     * is recorded. Changing one re-prices rows already stored.
     *
     * @since 2.28.1
     */
    private const PRICE_OPTIONS = [
        'thinkrank_openai_compatible_price_per_million',
    ];

    /**
     * Time saved estimates per action (minutes)
     */
    private const TIME_SAVED_ESTIMATES = [
        'seo_metadata' => 20,
        'content_analysis' => 15,
        'content_brief' => 45,
        'seo_score' => 10
    ];
    
    /**
     * Site-local "now" every period in a report is measured from.
     *
     * @var string|null
     */
    private ?string $report_now = null;

    /**
     * Constructor
     */
    public function __construct() {
        $this->database = new Database();

        // Configure caching for analytics endpoints
        $this->set_cache_prefix('thinkrank_analytics_');
        $this->set_cache_duration(600); // 10 minutes for analytics data

        // Set up cache invalidation hooks
        $this->setup_cache_invalidation();
    }
    
    /**
     * Register REST API routes
     * 
     * @return void
     */
    public function register_routes(): void {
        // Overview metrics endpoint
        register_rest_route('thinkrank/v1', '/analytics/overview', [
            'methods' => 'GET',
            'callback' => [$this, 'get_overview_metrics'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'period' => [
                    'default' => '30d',
                    'type' => 'string',
                    'enum' => ['7d', '30d', '90d', 'all'],
                    'sanitize_callback' => 'sanitize_key'
                ],
                'user_id' => [
                    'default' => 0,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint'
                ]
            ]
        ]);
        
        // Usage breakdown endpoint
        register_rest_route('thinkrank/v1', '/analytics/usage', [
            'methods' => 'GET',
            'callback' => [$this, 'get_usage_breakdown'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'period' => [
                    'default' => '30d',
                    'type' => 'string',
                    'enum' => ['7d', '30d', '90d', 'all'],
                    'sanitize_callback' => 'sanitize_key'
                ],
                'user_id' => [
                    'default' => 0,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint'
                ],
                // Declared because the handler reads them. They were validated
                // only by the handler's own clamping, so they had no type
                // coercion and did not appear in the endpoint's schema.
                'page' => [
                    'default' => 1,
                    'type' => 'integer',
                    'minimum' => 1,
                    'sanitize_callback' => 'absint'
                ],
                'per_page' => [
                    'default' => 20,
                    'type' => 'integer',
                    'minimum' => 10,
                    'maximum' => 100,
                    'sanitize_callback' => 'absint'
                ],
                // The period totals do not change with the page, so a client
                // that already holds them can page without asking again.
                'include_totals' => [
                    'default' => true,
                    'type' => 'boolean',
                    'sanitize_callback' => 'rest_sanitize_boolean'
                ]
            ]
        ]);
        
        // Cost analysis endpoint
        register_rest_route('thinkrank/v1', '/analytics/costs', [
            'methods' => 'GET',
            'callback' => [$this, 'get_cost_analysis'],
            'permission_callback' => [$this, 'check_permissions'],
            'args' => [
                'period' => [
                    'default' => '30d',
                    'type' => 'string',
                    'enum' => ['7d', '30d', '90d', 'all'],
                    'sanitize_callback' => 'sanitize_key'
                ],
                'provider' => [
                    'default' => 'all',
                    'type' => 'string',
                    'enum' => ['all', 'openai', 'claude', 'gemini', 'openrouter', 'openai_compatible'],
                    'sanitize_callback' => 'sanitize_key'
                ],
                'user_id' => [
                    'default' => 0,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint'
                ]
            ]
        ]);
    }
    
    /**
     * Get overview metrics
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response object
     */
    public function get_overview_metrics(WP_REST_Request $request) {
        $period = $request->get_param('period');
        $user_id = $request->get_param('user_id') ?: get_current_user_id();

        try {
            // Use cached response wrapper for performance
            $response_data = $this->cached_response(
                'overview_metrics',
                function() use ($period, $user_id) {
                    // Get date range for queries
                    $date_condition = $this->get_date_condition($period);

                    // Get AI usage metrics
                    $ai_metrics = $this->get_ai_usage_metrics($user_id, $date_condition);

                    // Get SEO metrics
                    $seo_metrics = $this->get_seo_metrics($user_id, $date_condition);

                    // Get content brief metrics
                    $brief_metrics = $this->get_content_brief_metrics($user_id, $date_condition);

                    // Calculate costs
                    $cost_data = $this->calculate_costs($ai_metrics['usage_data'] ?? []);

                    // Calculate time saved
                    $time_saved = $this->calculate_time_saved($ai_metrics['feature_breakdown'] ?? []);

                    return [
                        'success' => true,
                        'data' => [
                            'content_optimized' => $seo_metrics['content_optimized'],
                            'content_optimized_change' => $seo_metrics['content_optimized_change'],
                            'average_seo_score' => $seo_metrics['average_seo_score'],
                            'seo_score_change' => $seo_metrics['seo_score_change'],
                            'total_tokens' => $ai_metrics['total_tokens'],
                            'total_cost' => $cost_data['total'],
                            // Requests with no price, left out of total_cost.
                            // Without them the card paired every token in the
                            // period with the cost of only some of them (#1954).
                            'uncosted_records' => $cost_data['uncosted_records'],
                            'uncosted_tokens' => $cost_data['uncosted_tokens'],
                            // Every billed request, failed ones included. The
                            // counts above are of these, while ai_actions
                            // leaves failed generations out, so one failed
                            // request with no price made a priced period read
                            // as unknown.
                            'ai_requests' => count($ai_metrics['usage_data'] ?? []),
                            'cost_change' => $ai_metrics['cost_change'],
                            'time_saved' => $time_saved,
                            'time_saved_change' => $ai_metrics['time_saved_change'],
                            'ai_actions' => $ai_metrics['total_actions'],
                            'features_used_count' => $ai_metrics['features_used_count'],
                            'most_used_feature' => $ai_metrics['most_used_feature'],
                            'most_used_count' => $ai_metrics['most_used_count'],
                            'content_briefs' => $brief_metrics['total_briefs'],
                            'feature_breakdown' => $ai_metrics['feature_breakdown'],
                            'provider_breakdown' => $cost_data['by_provider']
                        ],
                        'period' => $period,
                        'generated_at' => current_time('c')
                    ];
                },
                ['period' => $period],
                null, // Use default cache duration
                $user_id
            );

            return new WP_REST_Response($response_data, 200);

        } catch (\Exception $e) {
            return new WP_Error(
                'analytics_error',
                'Failed to retrieve analytics data: ' . $e->getMessage(),
                ['status' => 500]
            );
        }
    }
    
    /**
     * Check permissions for analytics endpoints
     *
     * @param WP_REST_Request $request Request object
     * @return bool|WP_Error Permission result
     */
    public function check_permissions(WP_REST_Request $request) {
        // Check if user is logged in
        if (!is_user_logged_in()) {
            return new WP_Error(
                'not_logged_in',
                'You must be logged in to view analytics data.',
                ['status' => 401]
            );
        }

        // Check if user can edit posts (basic content management capability)
        if (!current_user_can('edit_posts')) {
            return new WP_Error(
                'insufficient_permissions',
                'You do not have permission to view analytics data.',
                ['status' => 403]
            );
        }

        // If requesting another user's data, check admin permissions
        $requested_user_id = $request->get_param('user_id');
        if ($requested_user_id && $requested_user_id !== get_current_user_id()) {
            if (!current_user_can('manage_options')) {
                return new WP_Error(
                    'insufficient_permissions',
                    'You do not have permission to view other users\' analytics data.',
                    ['status' => 403]
                );
            }
        }

        return true;
    }

    /**
     * Bind the cache-invalidation listeners for the whole request lifecycle.
     *
     * The listeners used to be registered only by the constructor, which runs
     * on rest_api_init — so usage logged during cron, WP-CLI or an admin-post
     * request found no listener and the cached overview rode out its full TTL.
     * Called from API\Manager::init() on every request instead.
     *
     * @since 2.2.1
     * @return void
     */
    public static function boot_cache_invalidation(): void {
        static $booted = false;

        if ($booted) {
            return;
        }

        $booted = true;

        // Constructing the endpoint registers the listeners; the guard in
        // setup_cache_invalidation() keeps a later REST construction from
        // double-binding them.
        new self();
    }

    /**
     * Set up cache invalidation hooks
     *
     * @since 1.0.0
     * @return void
     */
    private function setup_cache_invalidation(): void {
        // The endpoint is constructed more than once per request — once on
        // init via boot_cache_invalidation(), again on rest_api_init, and
        // potentially by callers resolving it on demand. Bind once per
        // request, or every event invalidates N times.
        //
        // A has_action() check cannot do this: the callback is [$this, ...]
        // and each construction is a different instance, so it never matches.
        static $bound = false;

        if ($bound) {
            return;
        }

        $bound = true;

        // Invalidate analytics cache when AI usage is logged
        add_action('thinkrank_ai_usage_logged', [$this, 'invalidate_analytics_cache']);

        // Invalidate analytics cache when SEO scores are updated
        add_action('thinkrank_seo_score_updated', [$this, 'invalidate_analytics_cache']);

        // Invalidate analytics cache when content briefs are created
        add_action('thinkrank_content_brief_created', [$this, 'invalidate_analytics_cache']);

        // Invalidate when a rate the cost estimate reads at report time
        // changes. The custom endpoint's price is applied to past rows too,
        // and Usage Breakdown is never cached, so a cached Overview kept the
        // old figure for up to ten minutes beside a table that had already
        // moved (#1953).
        foreach (self::PRICE_OPTIONS as $option) {
            add_action("add_option_{$option}", [$this, 'invalidate_analytics_cache']);
            add_action("update_option_{$option}", [$this, 'invalidate_analytics_cache']);
            add_action("delete_option_{$option}", [$this, 'invalidate_analytics_cache']);
        }
    }

    /**
     * Invalidate analytics cache
     *
     * @since 1.0.0
     * @return void
     */
    public function invalidate_analytics_cache(): void {
        // Clear all analytics cache entries
        $this->invalidate_cache_pattern('thinkrank_analytics_*');
    }
    
    /**
     * Get the cutoff datetime string for a period.
     * Returns null for 'all' (no date restriction).
     *
     * @param string $period Period string
     * @return string|null Cutoff datetime in MySQL format, or null for all time
     */
    private function get_date_cutoff(string $period): ?string {
        switch ($period) {
            case '7d':
                $days = 7;
                break;
            case '30d':
                $days = 30;
                break;
            case '90d':
                $days = 90;
                break;
            case 'all':
                $days = null;
                break;
            default:
                $days = 30;
        }
        if ($days === null) {
            return null;
        }

        // The same wall-clock arithmetic as DATE_SUB() in the SQL conditions,
        // from the same site-local moment, so this cutoff and theirs agree.
        return (new \DateTimeImmutable($this->get_report_now()))
            ->modify("-{$days} days")
            ->format('Y-m-d H:i:s');
    }

    /**
     * The moment every period in this report is measured back from.
     *
     * Usage, score and brief rows store created_at in site time
     * (current_time('mysql')). The windows were measured from UTC in one place
     * (gmdate) and from the database session's NOW() in the others, so with a
     * database not on the site's time zone Overview and Usage Breakdown
     * counted different rows for the same period (#1951). Read once per
     * request, so the current and previous windows meet exactly.
     *
     * @since 2.28.1
     *
     * @return string Site-local datetime, `Y-m-d H:i:s`.
     */
    private function get_report_now(): string {
        if (null === $this->report_now) {
            // Reformatted so the value placed in SQL is always this shape.
            $this->report_now = (new \DateTimeImmutable((string) current_time('mysql')))->format('Y-m-d H:i:s');
        }

        return $this->report_now;
    }

    /**
     * Get date condition for SQL queries
     *
     * @deprecated Use get_date_cutoff() with parameterized queries instead.
     * Kept for back-compat with get_previous_period_condition() parsing.
     *
     * @param string $period Period string
     * @return string SQL date condition
     */
    private function get_date_condition(string $period): string {
        // Site time, not the database's NOW(): see get_report_now().
        $now = $this->get_report_now();

        switch ($period) {
            case '7d':
                return "AND created_at >= DATE_SUB('{$now}', INTERVAL 7 DAY)";
            case '30d':
                return "AND created_at >= DATE_SUB('{$now}', INTERVAL 30 DAY)";
            case '90d':
                return "AND created_at >= DATE_SUB('{$now}', INTERVAL 90 DAY)";
            case 'all':
                return "";
            default:
                return "AND created_at >= DATE_SUB('{$now}', INTERVAL 30 DAY)";
        }
    }
    
    /**
     * Calculate costs from usage data
     *
     * @param array $usage_data Usage data array
     * @return array Cost breakdown
     */
    private function calculate_costs(array $usage_data): array {
        $costs = [
            'openai' => 0,
            'claude' => 0,
            'gemini' => 0,
            'openrouter' => 0,
            // Costed only when the user told us what their endpoint charges;
            // otherwise it stays 0 and the UI shows "—" rather than implying
            // that a local model was free of charge or that we know the price.
            'openai_compatible' => 0,
            'total' => 0,
            'by_provider' => [],
            // Rows with no price. Not free rows: rows the total leaves out,
            // counted the way get_usage_breakdown_totals() counts them.
            'uncosted_records' => 0,
            'uncosted_tokens' => 0
        ];
        
        foreach ($usage_data as $usage) {
            $tokens = (int) $usage['tokens_used'];
            $provider = (string) $usage['provider'];

            // Unknown provider: no pricing table, so it cannot be costed. Skip
            // rather than let `+=` invent a key that the total below misses.
            if (!isset($costs[$provider])) {
                $costs['uncosted_records']++;
                $costs['uncosted_tokens'] += $tokens;
                continue;
            }

            // Price at the model the request actually used. Reading only the
            // provider meant every row was costed at that provider's default
            // model, so this total disagreed with the per-record figures in
            // the Usage Breakdown tab — by 4.5x on a gpt-4o-mini workload.
            $metadata = !empty($usage['metadata']) ? json_decode((string) $usage['metadata'], true) : [];
            $model = is_array($metadata) && !empty($metadata['actual_model'])
                ? (string) $metadata['actual_model']
                : $this->get_default_model($provider);

            // A row that carries the provider's own charge has a price even when
            // the table does not list its model (#1946).
            if (null === self::reported_cost_of($metadata) && !$this->model_is_costed($provider, $model)) {
                $costs['uncosted_records']++;
                $costs['uncosted_tokens'] += $tokens;
                continue;
            }

            // Single source of truth for per-row pricing, shared with
            // get_detailed_usage_breakdown() so both tabs always agree.
            $costs[$provider] += $this->row_cost($provider, $tokens, $model, $metadata);
        }
        
        $costs['total'] = $costs['openai'] + $costs['claude'] + $costs['gemini'] + $costs['openrouter'] + $costs['openai_compatible'];

        // Report only providers that actually incurred cost. Emitting all four
        // unconditionally meant a site with no AI usage rendered four ranked
        // rows at "$0.0000 (0%)" — reading as "four providers were used and
        // each was free" — and made the panel's own "No provider cost data"
        // empty state unreachable.
        $costs['by_provider'] = [];
        foreach (['openai', 'claude', 'gemini', 'openrouter', 'openai_compatible'] as $provider) {
            if ($costs[$provider] <= 0) {
                continue;
            }

            $costs['by_provider'][$provider] = [
                'cost' => round($costs[$provider], 4),
                'percentage' => $costs['total'] > 0
                    ? round(($costs[$provider] / $costs['total']) * 100, 1)
                    : 0
            ];
        }
        
        return $costs;
    }
    
    /**
     * Calculate time saved from feature usage
     *
     * @param array $feature_breakdown Feature usage breakdown
     * @return int Time saved in minutes
     */
    private function calculate_time_saved(array $feature_breakdown): int {
        $total_time_saved = 0;
        
        foreach ($feature_breakdown as $feature => $count) {
            $time_per_action = self::TIME_SAVED_ESTIMATES[self::time_saved_key((string) $feature)] ?? 15; // Default 15 minutes
            $total_time_saved += $count * $time_per_action;
        }
        
        return $total_time_saved;
    }

    /**
     * Turn a usage row's action into its TIME_SAVED_ESTIMATES key.
     *
     * The writers record display names ("Content Brief", "SEO Metadata")
     * while the estimates are keyed in snake case, so a direct lookup never
     * matched and every action fell back to the generic 15 minutes.
     *
     * @since 2.28.1
     *
     * @param string $action Action as stored on the usage row.
     * @return string
     */
    private static function time_saved_key(string $action): string {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($action)), '_');
    }

    /**
     * Get AI usage metrics from database
     *
     * @param int $user_id User ID
     * @param string $date_condition SQL date condition
     * @return array AI usage metrics
     */
    private function get_ai_usage_metrics(int $user_id, string $date_condition): array {
        global $wpdb;

        // Get table name and escape it properly (table names cannot be parameterized)
        $table_name = esc_sql($this->database->get_table('ai_usage'));

        $cutoff = $this->get_date_cutoff($this->resolve_period_from_condition($date_condition));

        if ($cutoff !== null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $usage_data = $wpdb->get_results(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is escaped via esc_sql().
                    "SELECT provider, action, tokens_used, metadata, created_at FROM `{$table_name}` WHERE user_id = %d AND created_at >= %s",
                    $user_id,
                    $cutoff
                ),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $usage_data = $wpdb->get_results(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is escaped via esc_sql().
                    "SELECT provider, action, tokens_used, metadata, created_at FROM `{$table_name}` WHERE user_id = %d",
                    $user_id
                ),
                ARRAY_A
            );
        }

        if (empty($usage_data)) {
            // Must return the same shape as the populated path below —
            // get_overview_metrics() reads every key unconditionally, so a
            // short array here surfaces as undefined-key warnings and null
            // fields for any user with no AI usage yet (i.e. a fresh install).
            // The values mirror what the loop below produces for zero rows.
            //
            // The change fields are COMPUTED here rather than hardcoded to 0.
            // An empty current window does not mean "nothing changed": a user
            // whose usage fell from five actions last month to none this month
            // was shown a 0 — rendered as the same em-dash a genuinely flat
            // period gets — instead of the -100% that actually happened.
            $previous = $this->get_previous_period_data($user_id, $date_condition);

            return [
                'total_actions' => 0,
                'total_tokens' => 0,
                'feature_breakdown' => [],
                'features_used_count' => 0,
                'most_used_feature' => '',
                'most_used_count' => 0,
                'usage_data' => [],
                'cost_change' => $this->calculate_percentage_change(
                    array_key_exists('total_cost', $previous) ? $previous['total_cost'] : 0,
                    0.0
                ),
                'time_saved_change' => $this->calculate_percentage_change(
                    array_key_exists('time_saved', $previous) ? $previous['time_saved'] : 0,
                    0.0
                )
            ];
        }

        // Calculate feature breakdown and new metrics
        $feature_breakdown = [];
        $total_actions = 0;
        $total_tokens = 0;

        foreach ($usage_data as $row) {
            $action = $row['action'];
            $tokens = (int) $row['tokens_used'];

            // A failed generation's tokens were billed, so they count in the
            // totals and the cost, but it produced nothing: it is not an
            // action and saved no time (#1944).
            $total_tokens += $tokens;
            if (self::is_failed_row($row)) {
                continue;
            }

            if (!isset($feature_breakdown[$action])) {
                $feature_breakdown[$action] = 0;
            }
            $feature_breakdown[$action]++;
            $total_actions++;
        }

        // Calculate new metrics
        $features_used_count = count($feature_breakdown);

        // Find most used feature
        $most_used_feature = '';
        $most_used_count = 0;
        foreach ($feature_breakdown as $feature => $count) {
            if ($count > $most_used_count) {
                $most_used_feature = $feature;
                $most_used_count = $count;
            }
        }

        // No success rate here on purpose. It used to be
        // `$total_actions > 0 ? 100 : 0` — a constant presented as a
        // measurement, and one that could only ever read 100% or 0%. Only a
        // failure after the provider answered is written to this table (as a
        // row marked failed, #1944); errors before that are not, so there is
        // still nothing to compute a rate from.

        // Calculate changes from previous period
        $previous_period_data = $this->get_previous_period_data($user_id, $date_condition);
        // Note the lack of `?? 0`: a null here means "no previous period",
        // and coalescing it to zero would turn that back into a fake 100%.
        $cost_change = $this->calculate_percentage_change(
            array_key_exists('total_cost', $previous_period_data) ? $previous_period_data['total_cost'] : 0,
            $this->calculate_total_cost($usage_data)
        );
        $time_saved_change = $this->calculate_percentage_change(
            array_key_exists('time_saved', $previous_period_data) ? $previous_period_data['time_saved'] : 0,
            $this->calculate_time_saved($feature_breakdown)
        );

        return [
            'total_actions' => $total_actions,
            'total_tokens' => $total_tokens,
            'feature_breakdown' => $feature_breakdown,
            'features_used_count' => $features_used_count,
            'most_used_feature' => $most_used_feature,
            'most_used_count' => $most_used_count,
            'usage_data' => $usage_data,
            'cost_change' => $cost_change,
            'time_saved_change' => $time_saved_change
        ];
    }

    /**
     * Get SEO metrics from database
     *
     * @param int $user_id User ID
     * @param string $date_condition SQL date condition
     * @return array SEO metrics
     */
    private function get_seo_metrics(int $user_id, string $date_condition): array {
        global $wpdb;

        $table_name = esc_sql($this->database->get_table('seo_scores'));
        $cutoff = $this->get_date_cutoff($this->resolve_period_from_condition($date_condition));

        if ($cutoff !== null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $result = $wpdb->get_row(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is escaped via esc_sql().
                    "SELECT COUNT(DISTINCT post_id) as content_optimized, AVG(overall_score) as average_score FROM `{$table_name}` WHERE user_id = %d AND created_at >= %s",
                    $user_id,
                    $cutoff
                ),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $result = $wpdb->get_row(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is escaped via esc_sql().
                    "SELECT COUNT(DISTINCT post_id) as content_optimized, AVG(overall_score) as average_score FROM `{$table_name}` WHERE user_id = %d",
                    $user_id
                ),
                ARRAY_A
            );
        }

        if (!$result || (int) $result['content_optimized'] === 0) {
            // Same reasoning as the empty branch in get_ai_usage_metrics():
            // an empty current window is not "no change". A user who
            // optimized three posts last month and none this month should
            // see -100%, not the em-dash a flat period gets — and for `all`
            // there is no previous window, so the change is null.
            $previous = $this->get_previous_seo_data($user_id, $date_condition);

            return [
                'content_optimized' => 0,
                'average_seo_score' => 0,
                'content_optimized_change' => $this->calculate_percentage_change(
                    array_key_exists('content_optimized', $previous) ? $previous['content_optimized'] : 0,
                    0.0
                ),
                'seo_score_change' => $this->calculate_percentage_change(
                    array_key_exists('average_seo_score', $previous) ? $previous['average_seo_score'] : 0,
                    0.0
                )
            ];
        }

        // Calculate changes from previous period
        $previous_seo_data = $this->get_previous_seo_data($user_id, $date_condition);
        // As above: no `?? 0`, so a null "no previous period" survives.
        $content_optimized_change = $this->calculate_percentage_change(
            array_key_exists('content_optimized', $previous_seo_data) ? $previous_seo_data['content_optimized'] : 0,
            (int) $result['content_optimized']
        );
        $seo_score_change = $this->calculate_percentage_change(
            array_key_exists('average_seo_score', $previous_seo_data) ? $previous_seo_data['average_seo_score'] : 0,
            round((float) $result['average_score'], 1)
        );

        return [
            'content_optimized' => (int) $result['content_optimized'],
            'average_seo_score' => round((float) $result['average_score'], 1),
            'content_optimized_change' => $content_optimized_change,
            'seo_score_change' => $seo_score_change
        ];
    }

    /**
     * Get content brief metrics from database
     *
     * @param int $user_id User ID
     * @param string $date_condition SQL date condition
     * @return array Content brief metrics
     */
    private function get_content_brief_metrics(int $user_id, string $date_condition): array {
        global $wpdb;

        $table_name = esc_sql($this->database->get_table('content_briefs'));
        $cutoff = $this->get_date_cutoff($this->resolve_period_from_condition($date_condition));

        if ($cutoff !== null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $result = $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is escaped via esc_sql().
                    "SELECT COUNT(*) as total_briefs FROM `{$table_name}` WHERE user_id = %d AND created_at >= %s",
                    $user_id,
                    $cutoff
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $result = $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is escaped via esc_sql().
                    "SELECT COUNT(*) as total_briefs FROM `{$table_name}` WHERE user_id = %d",
                    $user_id
                )
            );
        }

        return [
            'total_briefs' => (int) $result ?: 0
        ];
    }

    /**
     * Get detailed usage breakdown
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response object
     */
    public function get_usage_breakdown(WP_REST_Request $request) {
        try {
            // Mirrors get_overview_metrics(). The two endpoints declared the
            // same `user_id` argument but only overview honoured it, so the
            // same query string described two different users depending on
            // which one you asked. check_permissions() already requires
            // manage_options before another user's id is accepted.
            $user_id = $request->get_param('user_id') ?: get_current_user_id();
            $period = $request->get_param('period') ?? '30d';
            // `(int)` binds tighter than `??`, so `(int) null` is 0 and the
            // `?? 20` fallback was unreachable — per_page silently defaulted to
            // the max(10, 0) floor of 10 rather than the 20 it advertises, and
            // page to max(1, 0) = 1 by luck rather than intent (#394).
            $page = max(1, (int) ($request->get_param('page') ?? 1));
            $per_page = min(100, max(10, (int) ($request->get_param('per_page') ?? 20)));
            $offset = ($page - 1) * $per_page;

            // Get date range for queries
            $date_condition = $this->get_date_condition($period);

            // Get detailed usage breakdown
            $usage_data = $this->get_detailed_usage_breakdown($user_id, $date_condition, $per_page, $offset);
            $total_records = $this->get_usage_breakdown_count($user_id, $date_condition);

            $data = [
                'usage_records' => $usage_data,
                'pagination' => [
                    'page' => $page,
                    'per_page' => $per_page,
                    'total_records' => $total_records,
                    // (int) so it serialises as 2, not 2.0.
                    'total_pages' => $per_page > 0 ? (int) ceil($total_records / $per_page) : 0
                ],
                'period' => $period,
            ];

            // Whole-period, not this page. The tab's job is to answer "what
            // did the period cost", and a subtotal that changes as the reader
            // pages answers a question nobody asked. The same figure on every
            // page, so a page change that already has it can skip the query.
            $include_totals = $request->get_param('include_totals');
            if (null === $include_totals || rest_sanitize_boolean($include_totals)) {
                $data['totals'] = $this->get_usage_breakdown_totals($user_id, $date_condition);
            }

            return new WP_REST_Response([
                'success' => true,
                'data' => $data,
            ], 200);

        } catch (\Exception $e) {
            return new WP_Error(
                'usage_breakdown_failed',
                'Failed to get usage breakdown: ' . $e->getMessage(),
                ['status' => 500]
            );
        }
    }

    /**
     * Get cost analysis (placeholder for Phase 2)
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response object
     */
    public function get_cost_analysis(WP_REST_Request $request) {
        // Return 200 with success:false so the frontend can render an
        // "unavailable" state — apiFetch rejects on non-2xx, which would
        // otherwise surface as a generic hard error.
        return new WP_REST_Response([
            'success' => false,
            'data' => null,
            'message' => 'Cost analysis is not yet implemented.'
        ], 200);
    }

    /**
     * Calculate total cost from usage data
     *
     * @param array $usage_data Usage data array
     * @return float Total cost
     */
    private function calculate_total_cost(array $usage_data): float {
        $cost_data = $this->calculate_costs($usage_data);
        return $cost_data['total'];
    }

    /**
     * Calculate percentage change between two values
     *
     * @param float $old_value Previous period value
     * @param float $new_value Current period value
     * @return float Percentage change
     */
    private function calculate_percentage_change($old_value, float $new_value): ?float {
        // No previous period at all (the 'all' range).
        if (null === $old_value) {
            return null;
        }

        if ((float) $old_value === 0.0) {
            // Growth from nothing has no percentage. Reporting a flat 100%
            // dressed it up as a measured change; null lets the UI say "new"
            // (or say nothing) instead of inventing a number.
            return $new_value > 0 ? null : 0.0;
        }

        return round((($new_value - (float) $old_value) / (float) $old_value) * 100, 1);
    }

    /**
     * Get previous period data for comparison
     *
     * @param int $user_id User ID
     * @param string $current_date_condition Current period date condition
     * @return array Previous period data
     */
    private function get_previous_period_data(int $user_id, string $current_date_condition): array {
        global $wpdb;

        // Get table name and escape it properly (table names cannot be parameterized)
        $table_name = esc_sql($this->database->get_table('ai_usage'));

        // Extract the interval from current date condition to calculate previous period
        $previous_date_condition = $this->get_previous_period_condition($current_date_condition);

        // No preceding window: report "not comparable" rather than querying a
        // made-up one.
        if (null === $previous_date_condition) {
            return ['total_cost' => null, 'time_saved' => null];
        }

        // Prepare and execute query with proper parameter binding to prevent SQL injection
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is properly escaped, date condition is from controlled source
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Analytics data is real-time and shouldn't be cached
        $usage_data = $wpdb->get_results(
            $wpdb->prepare("
                SELECT
                    provider,
                    action,
                    tokens_used,
                    metadata
                FROM `{$table_name}`
                WHERE user_id = %d
                {$previous_date_condition}
            ", $user_id),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (empty($usage_data)) {
            return ['total_cost' => 0, 'time_saved' => 0];
        }

        // Calculate feature breakdown for time saved
        $feature_breakdown = [];
        foreach ($usage_data as $row) {
            if (self::is_failed_row($row)) {
                continue;
            }
            $action = $row['action'];
            if (!isset($feature_breakdown[$action])) {
                $feature_breakdown[$action] = 0;
            }
            $feature_breakdown[$action]++;
        }

        return [
            'total_cost' => $this->calculate_total_cost($usage_data),
            'time_saved' => $this->calculate_time_saved($feature_breakdown)
        ];
    }

    /**
     * Get detailed usage breakdown with pagination
     *
     * @param int $user_id User ID
     * @param string $date_condition SQL date condition
     * @param int $limit Number of records to return
     * @param int $offset Offset for pagination
     * @return array Detailed usage records
     */
    private function get_detailed_usage_breakdown(int $user_id, string $date_condition, int $limit, int $offset): array {
        global $wpdb;

        $table_name = esc_sql($this->database->get_table('ai_usage'));

        $sql = "
            SELECT
                id,
                provider,
                action,
                tokens_used,
                post_id,
                metadata,
                created_at
            FROM `{$table_name}`
            WHERE user_id = %d
            {$date_condition}
            ORDER BY created_at DESC
            LIMIT %d OFFSET %d
        ";

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Analytics data is real-time, table name and date condition are validated internally
        $usage_data = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is properly prepared with placeholders
            $wpdb->prepare($sql, $user_id, $limit, $offset),
            ARRAY_A
        );

        // Process and enrich the data
        $processed_data = [];
        foreach ($usage_data as $record) {
            $metadata = !empty($record['metadata']) ? json_decode($record['metadata'], true) : [];
            $model = $metadata['actual_model'] ?? $this->get_default_model($record['provider']);
            $cost = $this->row_cost((string) $record['provider'], (int) $record['tokens_used'], (string) $model, $metadata);

            $processed_data[] = [
                'id' => (int) $record['id'],
                'provider' => $record['provider'],
                'model' => $model,
                'action' => $record['action'],
                'tokens_used' => (int) $record['tokens_used'],
                'estimated_cost' => $cost,
                'post_id' => $record['post_id'] ? (int) $record['post_id'] : null,
                'created_at' => $record['created_at'],
                'formatted_date' => wp_date('M j, Y g:i A', strtotime($record['created_at']))
            ];
        }

        return $processed_data;
    }

    /**
     * Get total count of usage records for pagination
     *
     * @param int $user_id User ID
     * @param string $date_condition SQL date condition
     * @return int Total record count
     */
    private function get_usage_breakdown_count(int $user_id, string $date_condition): int {
        global $wpdb;

        $table_name = esc_sql($this->database->get_table('ai_usage'));

        $sql = "
            SELECT COUNT(*)
            FROM `{$table_name}`
            WHERE user_id = %d
            {$date_condition}
        ";

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Analytics data is real-time, table name and date condition are validated internally
        $count = $wpdb->get_var(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is properly prepared with placeholders
            $wpdb->prepare($sql, $user_id)
        );

        return (int) $count;
    }

    /**
     * Period-wide totals for the Usage Breakdown tab.
     *
     * Deliberately its own query rather than a sum of the rows already
     * fetched: `get_detailed_usage_breakdown()` is paginated, so summing it
     * would produce a per-page subtotal sitting directly beneath a paginated
     * table, which reads as a period total and is not one. This runs once per
     * request, beside the count query that has always aggregated the same way.
     *
     * Costed through `calculate_costs()` rather than by a sum of its own, so
     * this total and the Overview tab's `Estimated AI Cost` card cannot drift:
     * that function was already corrected once to price each row at
     * `metadata.actual_model`, precisely so the two screens would agree.
     *
     * @since 2.21.2
     *
     * @param int    $user_id        User whose usage is being totalled.
     * @param string $date_condition SQL date condition for the period.
     * @return array{total_cost: float, total_tokens: int, uncosted_records: int, currency: string}
     */
    private function get_usage_breakdown_totals(int $user_id, string $date_condition): array {
        global $wpdb;

        $table_name = esc_sql($this->database->get_table('ai_usage'));

        // Aggregated by the database, one row per provider and model. The
        // period can be the site's whole history, and `metadata` can hold a
        // raw AI response, so selecting it row by row grew with every request
        // ever made. Only the model is cut out of the JSON here, with plain
        // string functions rather than JSON_EXTRACT(), which older MySQL lacks
        // and which fails the whole query on one malformed row. The search
        // text is the key as wp_json_encode() writes it; the same text inside
        // a stored raw response is escaped (\"actual_model\") and never
        // matches. A row without the key groups under '' and is priced at the
        // provider default, exactly as calculate_costs() prices it.
        $sql = "
            SELECT provider,
                CASE WHEN LOCATE('\"actual_model\":\"', metadata) > 0
                    THEN SUBSTRING_INDEX(SUBSTRING(metadata, LOCATE('\"actual_model\":\"', metadata) + 16), '\"', 1)
                    ELSE ''
                END AS actual_model,
                COUNT(*) AS records,
                SUM(tokens_used) AS tokens,
                SUM(CASE WHEN LOCATE('\"output_tokens\":', metadata) > 0 AND LOCATE('\"reported_cost\":', metadata) = 0 THEN tokens_used ELSE 0 END) AS split_tokens,
                SUM(CASE WHEN LOCATE('\"output_tokens\":', metadata) > 0 AND LOCATE('\"reported_cost\":', metadata) = 0
                    THEN CAST(SUBSTRING_INDEX(SUBSTRING(metadata, LOCATE('\"output_tokens\":', metadata) + 16), ',', 1) AS UNSIGNED)
                    ELSE 0
                END) AS split_output,
                SUM(CASE WHEN LOCATE('\"reported_cost\":', metadata) > 0 THEN 1 ELSE 0 END) AS reported_records,
                SUM(CASE WHEN LOCATE('\"reported_cost\":', metadata) > 0 THEN tokens_used ELSE 0 END) AS reported_tokens,
                SUM(CASE WHEN LOCATE('\"reported_cost\":', metadata) > 0
                    THEN SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING(metadata, LOCATE('\"reported_cost\":', metadata) + 16), ',', 1), '}', 1) + 0
                    ELSE 0
                END) AS reported_cost
            FROM `{$table_name}`
            WHERE user_id = %d
            {$date_condition}
            GROUP BY provider, actual_model
        ";

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Analytics data is real-time, table name and date condition are validated internally
        $groups = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is properly prepared with placeholders
            $wpdb->prepare($sql, $user_id),
            ARRAY_A
        );

        $groups = is_array($groups) ? $groups : [];

        $total_cost   = 0.0;
        $total_tokens = 0;
        $uncosted     = 0;

        foreach ($groups as $group) {
            $provider = (string) ($group['provider'] ?? '');
            $tokens   = (int) ($group['tokens'] ?? 0);
            $records  = (int) ($group['records'] ?? 0);

            // Tokens are known whether or not a price is. Leaving an unpriced
            // row out of the token total too would understate the traffic as
            // well as the spend.
            $total_tokens += $tokens;

            // Still JSON-escaped (a slash in an OpenRouter id is "\/"), so it
            // is decoded the way calculate_costs() decodes the whole column.
            $raw   = (string) ($group['actual_model'] ?? '');
            $model = '' !== $raw ? json_decode('"' . $raw . '"') : '';
            $model = is_string($model) && '' !== $model ? $model : $this->get_default_model($provider);

            // Rows that carry the charge the provider reported are costed at
            // it, whether or not the model has a price here, the same way
            // row_cost() costs them for the Overview (#1946). calculate_costs()
            // only accumulates the providers it knows, so only those count.
            $known_provider   = in_array($provider, ['openai', 'claude', 'gemini', 'openrouter', 'openai_compatible'], true);
            $reported_records = $known_provider ? min($records, (int) ($group['reported_records'] ?? 0)) : 0;
            $reported_tokens  = $reported_records > 0 ? min($tokens, (int) ($group['reported_tokens'] ?? 0)) : 0;
            if ($reported_records > 0) {
                $total_cost += max(0.0, (float) ($group['reported_cost'] ?? 0));
            }

            if ($records === $reported_records) {
                continue;
            }

            if (!$this->model_is_costed($provider, $model)) {
                $uncosted += $records - $reported_records;
                continue;
            }

            // Pricing is linear in tokens, so a group priced once equals its
            // rows priced one by one through calculate_costs(), which is what
            // the Overview tab's Estimated AI Cost card shows. Rows that
            // recorded their output tokens are priced on them; the rest keep
            // the estimated split.
            $priced_tokens = $tokens - $reported_tokens;
            $split_tokens  = min($priced_tokens, (int) ($group['split_tokens'] ?? 0));
            $split_output  = min($split_tokens, (int) ($group['split_output'] ?? 0));
            $total_cost   += $this->calculate_record_cost($provider, $split_tokens, $model, $split_output);
            $total_cost   += $this->calculate_record_cost($provider, $priced_tokens - $split_tokens, $model);
        }

        return [
            'total_cost' => round($total_cost, 4),
            'total_tokens' => $total_tokens,
            // A row with no price is not a free row. Counting it lets the tab
            // say the total covers only part of the period, instead of a site
            // on a local model reading a figure that silently omits most of
            // its traffic.
            'uncosted_records' => $uncosted,
            // Every pricing table in this class is USD per 1M tokens, and the
            // admin-entered openai_compatible rate is read the same way. No
            // conversion is attempted, so the unit is stated rather than
            // guessed at by the client.
            'currency' => 'USD',
        ];
    }

    /**
     * Whether calculate_costs() puts a price on a provider and model.
     *
     * @since 2.21.2
     *
     * @param string $provider AI provider.
     * @param string $model    Model the row was priced at.
     * @return bool
     */
    private function model_is_costed(string $provider, string $model): bool {
        // The providers calculate_costs() knows how to accumulate. Anything
        // else it skips, so counting it as costed here would promise a total
        // that does not include it.
        if (!in_array($provider, ['openai', 'claude', 'gemini', 'openrouter', 'openai_compatible'], true)) {
            return false;
        }

        return $this->get_model_pricing($provider, $model) !== null;
    }

    /**
     * Calculate cost for a single record using the robust pricing helper
     *
     * @param string $provider AI provider
     * @param int $tokens_used Number of tokens used
     * @param string $model Optional specific model name
     * @param int|null $output_tokens Output tokens the provider reported, or null to estimate a 70/30 split
     * @return float Estimated cost
     */
    private function calculate_record_cost(string $provider, int $tokens_used, string $model = '', ?int $output_tokens = null): float {
        // Get pricing using the robust helper method
        $pricing = $this->get_model_pricing($provider, $model);

        if (!$pricing || $tokens_used <= 0) {
            return 0.0;
        }

        if (null !== $output_tokens && $output_tokens >= 0 && $output_tokens <= $tokens_used) {
            // The provider's own split, recorded with the row.
            $input_tokens = $tokens_used - $output_tokens;
        } else {
            // A row with only a total (older rows, or a reply that reported no split): estimate 70% input, 30% output.
            $input_tokens  = $tokens_used * 0.7;
            $output_tokens = $tokens_used * 0.3;
        }

        return (($input_tokens / 1000000) * $pricing['input']) +
                (($output_tokens / 1000000) * $pricing['output']);
    }

    /**
     * Whether a usage row records a generation that failed after the provider answered.
     *
     * @since 2.28.1
     *
     * @param array $row Usage row with its `metadata` column.
     * @return bool
     */
    private static function is_failed_row(array $row): bool {
        $metadata = !empty($row['metadata']) ? json_decode((string) $row['metadata'], true) : null;

        return is_array($metadata) && !empty($metadata['failed']);
    }

    /**
     * Cost of one usage row: the charge the provider reported when the row
     * carries one, otherwise the price table on the row's token counts.
     *
     * OpenRouter reports what it charged, a known zero for a free model
     * included. Pricing such a row from tokens showed a cost for free
     * requests and the GPT-4o mini rate for any model the table does not list
     * (#1946).
     *
     * @since 2.28.1
     *
     * @param string $provider    AI provider.
     * @param int    $tokens_used Tokens the row records.
     * @param string $model       Model the row is priced at.
     * @param mixed  $metadata    Decoded `metadata` column.
     * @return float
     */
    private function row_cost(string $provider, int $tokens_used, string $model, $metadata): float {
        $reported = self::reported_cost_of($metadata);
        if (null !== $reported) {
            return $reported;
        }

        return $this->calculate_record_cost($provider, $tokens_used, $model, self::output_tokens_of($metadata));
    }

    /**
     * Charge in USD a usage row recorded from the provider, or null when none.
     *
     * @since 2.28.1
     *
     * @param mixed $metadata Decoded `metadata` column.
     * @return float|null
     */
    private static function reported_cost_of($metadata): ?float {
        if (!is_array($metadata) || !isset($metadata['reported_cost']) || !is_numeric($metadata['reported_cost'])) {
            return null;
        }

        $cost = (float) $metadata['reported_cost'];

        return $cost >= 0 ? $cost : null;
    }

    /**
     * Output tokens a usage row recorded, or null for a row with only a total.
     *
     * @since 2.28.0
     *
     * @param mixed $metadata Decoded `metadata` column.
     * @return int|null
     */
    private static function output_tokens_of($metadata): ?int {
        if (!is_array($metadata) || !isset($metadata['output_tokens']) || !is_numeric($metadata['output_tokens'])) {
            return null;
        }

        return (int) $metadata['output_tokens'];
    }

    /**
     * Get pricing for any model with intelligent fallbacks
     *
     * @param string $provider AI provider
     * @param string $model Model name (optional)
     * @return array|null Pricing array with 'input' and 'output' keys, or null if not found
     */
    private function get_model_pricing(string $provider, string $model = ''): ?array {
        switch ($provider) {
            case 'openai':
                // Try specific model first, fallback to default
                $priced = self::price_for_model(self::OPENAI_PRICING, $model);
                if (null !== $priced) {
                    return $priced;
                }
                return self::OPENAI_PRICING['gpt-4o'] ?? null;

            case 'claude':
                // Try specific model first, fallback to recommended default
                $priced = self::price_for_model(self::CLAUDE_PRICING, $model);
                if (null !== $priced) {
                    return $priced;
                }
                return self::CLAUDE_PRICING['claude-sonnet-5'] ??
                        self::CLAUDE_PRICING['claude-sonnet-4-6'] ?? null;

            case 'gemini':
                // Try specific model first, fallback to default
                $priced = self::price_for_model(self::GEMINI_PRICING, $model);
                if (null !== $priced) {
                    return $priced;
                }
                return self::GEMINI_PRICING['gemini-3.5-flash'] ?? null;

            case 'openrouter':
                // Try specific model first, fallback to default
                $priced = self::price_for_model(self::OPENROUTER_PRICING, $model);
                if (null !== $priced) {
                    return $priced;
                }
                return self::OPENROUTER_PRICING['openai/gpt-4o-mini'] ?? null;

            case 'openai_compatible':
                // There is no price table for someone else's server: it may be
                // a free local model, an Azure contract or a hosted open model.
                // The only honest number is the one the administrator entered,
                // as a flat per-1M-token rate applied to both directions.
                //
                // Read at report time, so changing the rate (or repointing the
                // provider at another server) re-costs past rows too. Accepted:
                // storing a price per row would mean a schema change for an
                // estimate the administrator typed in the first place.
                $price = (float) \ThinkRank\Core\Settings::instance()->get('openai_compatible_price_per_million', 0);

                return $price > 0 ? ['input' => $price, 'output' => $price] : null;

            default:
                return null;
        }
    }

    /**
     * Price a model from one provider's table, by its exact id or by its base id.
     *
     * Providers answer with a dated snapshot id rather than the alias that was
     * sent (OpenAI `gpt-5-nano-2025-08-07`, Claude `claude-sonnet-4-5-20250929`),
     * and features that record the model the reply names store that dated id.
     * An exact key still wins, so a table entry for one snapshot keeps its own
     * price; otherwise the trailing `-YYYY-MM-DD` or `-YYYYMMDD` is stripped,
     * the same two patterns ModelBadge.js strips for display.
     *
     * @since 2.28.1
     *
     * @param array  $table Price table keyed by model id.
     * @param string $model Model id as stored on the usage row.
     * @return array|null Pricing array, or null when neither id is in the table.
     */
    private static function price_for_model(array $table, string $model): ?array {
        if ('' === $model) {
            return null;
        }

        if (isset($table[$model])) {
            return $table[$model];
        }

        $base = preg_replace(['/-\d{4}-\d{2}-\d{2}$/', '/-\d{8}$/'], '', $model);

        if (is_string($base) && $base !== $model && isset($table[$base])) {
            return $table[$base];
        }

        return null;
    }

    /**
     * Get default model for provider using proper aliases
     *
     * @param string $provider AI provider
     * @return string Default model name
     */
    private function get_default_model(string $provider): string {
        switch ($provider) {
            case 'openai':
                return \ThinkRank\Core\Settings::DEFAULT_OPENAI_MODEL;
            case 'claude':
                return \ThinkRank\Core\Settings::DEFAULT_CLAUDE_MODEL;
            case 'gemini':
                return \ThinkRank\Core\Settings::DEFAULT_GEMINI_MODEL;
            case 'openrouter':
                return \ThinkRank\Core\Settings::DEFAULT_OPENROUTER_MODEL;
            case 'openai_compatible':
                // Whatever the user pointed us at; there is no default.
                return (string) \ThinkRank\Core\Settings::instance()->get('openai_compatible_model', '');
            default:
                return 'unknown';
        }
    }

    /**
     * Get previous SEO data for comparison
     *
     * @param int $user_id User ID
     * @param string $current_date_condition Current period date condition
     * @return array Previous SEO data
     */
    private function get_previous_seo_data(int $user_id, string $current_date_condition): array {
        global $wpdb;

        // Get table name and escape it properly (table names cannot be parameterized)
        $table_name = esc_sql($this->database->get_table('seo_scores'));

        $previous_date_condition = $this->get_previous_period_condition($current_date_condition);

        // See get_previous_period_data(): no preceding window, no comparison.
        if (null === $previous_date_condition) {
            return ['content_optimized' => null, 'average_seo_score' => null];
        }

        // Prepare and execute query with proper parameter binding to prevent SQL injection
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is properly escaped, date condition is from controlled source
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Analytics data is real-time and shouldn't be cached
        $result = $wpdb->get_row(
            $wpdb->prepare("
                SELECT
                    COUNT(DISTINCT post_id) as content_optimized,
                    AVG(overall_score) as average_score
                FROM `{$table_name}`
                WHERE user_id = %d
                {$previous_date_condition}
            ", $user_id),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (!$result) {
            return ['content_optimized' => 0, 'average_seo_score' => 0];
        }

        return [
            'content_optimized' => (int) $result['content_optimized'],
            'average_seo_score' => round((float) $result['average_score'], 1)
        ];
    }

    /**
     * Resolve a period key from a legacy SQL date condition string.
     * Used internally so the new parameterized helpers can derive the period.
     *
     * @param string $condition Legacy date condition string
     * @return string Period key
     */
    private function resolve_period_from_condition(string $condition): string {
        if (strpos($condition, 'INTERVAL 7') !== false) {  return '7d';
        }
        if (strpos($condition, 'INTERVAL 30') !== false) { return '30d';
        }
        if (strpos($condition, 'INTERVAL 90') !== false) { return '90d';
        }
        if (empty(trim($condition))) {                     return 'all';
        }
        return '30d';
    }

    /**
     * Convert current period condition to previous period condition
     *
     * Returns null when there is no preceding window to compare against.
     * `all` produces an empty date condition, which used to fall through to a
     * hardcoded 30–60 day fallback — so "all time" was compared against an
     * arbitrary month and reported a large, meaningless increase. "No
     * comparison" is now representable instead of being a parse failure.
     *
     * @param string $current_condition Current period SQL condition
     * @return string|null Previous period SQL condition, or null when none exists
     */
    private function get_previous_period_condition(string $current_condition): ?string {
        // Extract interval from conditions like "AND created_at >= DATE_SUB('<now>', INTERVAL 30 DAY)"
        if (preg_match('/INTERVAL (\d+) (\w+)/', $current_condition, $matches)) {
            $interval = (int) $matches[1];
            $unit = $matches[2];

            // Calculate previous period: if current is last 30 days, previous is 30-60 days ago
            $start_interval = $interval * 2;
            $end_interval = $interval;

            // Measured from the same site-local moment as the current window.
            $now = $this->get_report_now();

            return "AND created_at >= DATE_SUB('{$now}', INTERVAL {$start_interval} {$unit})
                    AND created_at < DATE_SUB('{$now}', INTERVAL {$end_interval} {$unit})";
        }

        // No interval means no window — 'all'. Comparing every record ever
        // against a fabricated 30-day slice is not a trend.
        return null;
    }
}
