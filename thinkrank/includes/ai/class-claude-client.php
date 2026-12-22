<?php
/**
 * Claude API Client
 * 
 * Handles communication with Anthropic Claude API
 * 
 * @package ThinkRank\AI
 * @since 1.0.0
 */

declare(strict_types=1);

namespace ThinkRank\AI;

use ThinkRank\AI\Traits\Request_Timeout;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/traits/trait-request-timeout.php';

/**
 * Claude Client Class
 *
 * Single Responsibility: Handle Claude API communication
 *
 * @since 1.0.0
 */
class Claude_Client {

    use Request_Timeout;

    
    /**
     * Claude API base URL
     */
    private const API_BASE_URL = 'https://api.anthropic.com/v1';
    
    /**
     * API key
     * 
     * @var string
     */
    private string $api_key;
    
    /**
     * Default model
     * 
     * @var string
     */
    private string $model;
    
    /**
     * Request timeout in seconds
     *
     * @var int
     */
    private int $timeout;

    /**
     * Prompt Builder instance
     *
     * @since 1.0.0
     * @var Prompt_Builder|null
     */
    private ?Prompt_Builder $prompt_builder = null;
    
    /**
     * Constructor
     * 
     * @param string $api_key Claude API key
     * @param string $model Default model to use
     * @param int $timeout Request timeout
     */
    public function __construct(string $api_key, string $model = \ThinkRank\Core\Settings::DEFAULT_CLAUDE_MODEL, int $timeout = 30) {
        $this->api_key = $api_key;
        $this->model = self::normalize_model($model);
        $this->timeout = $timeout;
    }

    /**
     * Get Prompt Builder instance
     *
     * @since 1.0.0
     *
     * @return Prompt_Builder Prompt Builder instance
     */
    private function get_prompt_builder(): Prompt_Builder {
        if (!$this->prompt_builder) {
            // Ensure Prompt Builder is loaded
            if (!class_exists('ThinkRank\\AI\\Prompt_Builder')) {
                require_once THINKRANK_PLUGIN_DIR . 'includes/ai/class-prompt-builder.php';
            }
            $this->prompt_builder = new Prompt_Builder();
        }
        return $this->prompt_builder;
    }

    /**
     * Generate completion using Claude
     * 
     * @param string $prompt The prompt to send
     * @param array $options Additional options
     * @return array Response data
     * @throws \Exception If API request fails
     */
    public function generate_completion(string $prompt, array $options = []): array {
        $default_options = [
            'model' => $this->model,
            'max_tokens' => 1000,
            'temperature' => 0.7,
        ];
        
        $options = array_merge($default_options, $options);

        // Callers may override the model via $options; self-heal retired IDs here too.
        $options['model'] = self::normalize_model((string) $options['model']);

        $body = [
            'model' => $options['model'],
            'max_tokens' => $options['max_tokens'],
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt,
                ]
            ],
        ];

        // Newer Claude models (Opus 4.7/4.8, Sonnet 5, Fable 5) reject non-default
        // sampling params with a 400. Only send `temperature` to models that accept it.
        if (!$this->model_rejects_sampling_params($options['model'])) {
            $body['temperature'] = $options['temperature'];
        }

        $effort = $this->effort_for((string) $options['model'], (string) ($options['reasoning_effort'] ?? ''));
        if ('' !== $effort) {
            $body['output_config'] = ['effort' => $effort];
        }

        // A caller that needs one JSON object can pass its schema. Without it
        // the model writes the JSON as plain text, and one unescaped quote in
        // a long string (the content brief's HTML article) made the whole
        // object unparseable (#1793). Structured outputs escape it at
        // generation time.
        $schema = $options['json_schema'] ?? null;
        if (is_array($schema) && !empty($schema) && self::supports_structured_outputs((string) $options['model'])) {
            $body['output_config']['format'] = ['type' => 'json_schema', 'schema' => $schema];
        }

        try {
            return $this->make_request('messages', $body);
        } catch (\Exception $e) {
            // An account or model that refuses the format (structured outputs
            // are not offered for every model in every organization) answers
            // 400 naming it, and a schema too large to compile into a grammar
            // is refused the same way (#1867). The prompt still asks for JSON,
            // so the request is worth one more try as text rather than a
            // failure; the caller still validates what comes back.
            if (!isset($body['output_config']['format']) || !self::is_format_rejection($e->getMessage())) {
                throw $e;
            }

            unset($body['output_config']['format']);
            if (empty($body['output_config'])) {
                unset($body['output_config']);
            }

            return $this->make_request('messages', $body);
        }
    }

    /**
     * Models that accept `output_config.format` (structured outputs).
     *
     * Prefixes, as EFFORT_MODELS lists them: Opus 4.6 and 4.7 and the Sonnet
     * 4.x models are not on Anthropic's list, so they keep the text path.
     *
     * @since 2.26.0
     * @var string[]
     */
    private const STRUCTURED_OUTPUT_MODELS = [
        'claude-opus-4-1',
        'claude-opus-4-5',
        'claude-opus-4-8',
        'claude-opus-5',
        'claude-sonnet-5',
        'claude-haiku-4-5',
        'claude-haiku-5',
        'claude-fable-5',
        'claude-mythos-5',
    ];

    /**
     * Whether a model accepts a JSON schema through `output_config.format`.
     *
     * @since 2.26.0
     *
     * @param string $model Model ID.
     * @return bool
     */
    public static function supports_structured_outputs(string $model): bool {
        foreach (self::STRUCTURED_OUTPUT_MODELS as $prefix) {
            if (strpos($model, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Words in a 400 that mean the API refused the output format.
     *
     * The first four name the format itself. The rest are how the API turns
     * down a schema it will not compile: "The compiled grammar is too large,
     * which would cause performance issues. Simplify your tool schemas or
     * reduce the number of strict tools." (#1867), or a schema "too complex"
     * for compilation. The brief request sends no tools, so a 400 that talks
     * about a schema or a grammar can only be about the format.
     *
     * @since 2.28.0
     * @var string[]
     */
    private const FORMAT_REJECTION_NEEDLES = [
        'output_config',
        'json_schema',
        'structured output',
        'format',
        'grammar',
        'schema',
        'too complex',
    ];

    /**
     * Whether a request error is the API refusing the output format.
     *
     * Only a 400 whose message names the format, or a schema the API will not
     * compile, is; any other 400 (a bad model ID, a prompt over the context
     * window, max_tokens over the model's limit) would fail again as text.
     *
     * @since 2.26.0
     * @since 2.28.0 Also a schema refused as too large or too complex (#1867).
     *
     * @param string $message Exception message from make_request().
     * @return bool
     */
    private static function is_format_rejection(string $message): bool {
        if (0 !== strpos($message, 'Claude API error (400)')) {
            return false;
        }

        $message = strtolower($message);
        foreach (self::FORMAT_REJECTION_NEEDLES as $needle) {
            if (false !== strpos($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Claude's effort level for a caller's `reasoning_effort`, or '' to send none.
     *
     * Sonnet, Opus and Fable 5.x think by default when a request sends no
     * thinking setting, and that thinking is billed against the same
     * `max_tokens` as the answer. The content brief asks for 'low' through the
     * provider-neutral `reasoning_effort` option, which this client used to
     * drop, so Sonnet 5.5 thought at its default `high` and stopped at the
     * brief's limit on every attempt (#1350). `output_config.effort` bounds
     * that thinking; it is not a thinking switch, so it is valid whatever the
     * model's thinking default.
     *
     * Only the levels every effort model accepts are sent. OpenAI's 'minimal'
     * has no Claude equivalent and is sent as 'low'. A model without the
     * parameter (Sonnet 4.5, Haiku 4.5, anything this list does not name)
     * gets nothing, since it answers effort with a 400.
     *
     * @since 2.18.1
     *
     * @param string $model  Model ID.
     * @param string $effort The caller's reasoning_effort, or ''.
     * @return string 'low', 'medium', 'high', or ''.
     */
    private function effort_for(string $model, string $effort): string {
        $map = [
            'minimal' => 'low',
            'low'     => 'low',
            'medium'  => 'medium',
            'high'    => 'high',
        ];
        $effort = $map[strtolower(trim($effort))] ?? '';

        if ('' === $effort) {
            return '';
        }

        foreach (self::EFFORT_MODELS as $prefix) {
            if (0 === strpos($model, $prefix)) {
                return $effort;
            }
        }

        return '';
    }

    /**
     * Remap retired / unavailable Claude model IDs to the current default.
     *
     * Existing installs may have a stored `claude_model` that Anthropic has since
     * retired (all `claude-3-*`) or deprecated to the point of returning 404
     * (the `claude-*-4-0` / dated 4.0 aliases). Those IDs are self-healed to the
     * recommended default so saved settings don't break API calls. A model not in
     * this list — including a valid current model or a user-entered custom ID — is
     * returned unchanged.
     *
     * @param string $model Model ID from settings
     * @return string A usable model ID
     */
    public static function normalize_model(string $model): string {
        $retired = [
            'claude-3-7-sonnet-latest', 'claude-3-7-sonnet-20250219',
            'claude-3-5-sonnet-latest', 'claude-3-5-sonnet-20241022', 'claude-3-5-sonnet-20240620',
            'claude-3-5-haiku-latest', 'claude-3-5-haiku-20241022',
            'claude-3-opus-latest', 'claude-3-opus-20240229',
            'claude-3-sonnet-20240229', 'claude-3-haiku-20240307',
            'claude-sonnet-4-0', 'claude-sonnet-4-20250514',
            'claude-opus-4-0', 'claude-opus-4-20250514',
        ];

        return in_array($model, $retired, true) ? 'claude-sonnet-5' : $model;
    }

    /**
     * Whether the given model rejects sampling params (temperature/top_p/top_k).
     *
     * Anthropic removed these on Opus 4.7+, Opus 5, Sonnet 5, and Fable 5 —
     * including any date-suffixed or "-latest" alias of them — so they must be
     * omitted from the request body or the API returns a 400.
     *
     * Every generate_* method below sends a temperature, so a model missing from
     * this list fails on its first real call rather than at save time. `claude-opus-5`
     * was absent while being offered in the UI, which made the flagship model
     * unusable (#572).
     *
     * @param string $model Model ID
     * @return bool
     */
    private function model_rejects_sampling_params(string $model): bool {
        foreach (['claude-opus-4-7', 'claude-opus-4-8', 'claude-opus-5', 'claude-sonnet-5', 'claude-fable-5', 'claude-mythos-5'] as $prefix) {
            if (strpos($model, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }
    
    /**
     * Generate SEO metadata
     * 
     * @param string $content Content to analyze
     * @param array $options Generation options
     * @return array Generated metadata
     * @throws \Exception If generation fails
     */
    public function generate_seo_metadata(string $content, array $options = []): array {
        $target_keyword = $options['target_keyword'] ?? '';
        $content_type = $options['content_type'] ?? 'blog_post';
        $tone = $options['tone'] ?? 'professional';

        $prompt_builder = $this->get_prompt_builder();
        $language = is_string($options['language'] ?? null) ? $options['language'] : '';
        $prompt = $prompt_builder->build_seo_prompt($content, $target_keyword, $content_type, $tone, 'claude', $language);
        
        $response = $this->generate_completion($prompt, [
            'max_tokens' => $this->get_recommended_tokens('seo_metadata'),
            'temperature' => 0.3,
        ]);
        
        return $this->parse_seo_response($response);
    }

    /**
     * Analyze content for SEO optimization
     *
     * @param string $content Content to analyze
     * @param array $metadata Existing metadata
     * @return array Analysis results
     * @throws \Exception If analysis fails
     */
    public function analyze_content(string $content, array $metadata = []): array {
        $prompt_builder = $this->get_prompt_builder();
        $prompt = $prompt_builder->build_analysis_prompt($content, $metadata, 'claude');

        $response = $this->generate_completion($prompt, [
            'max_tokens' => $this->get_recommended_tokens('analysis'),
            'temperature' => 0.3,
        ]);

        return $this->parse_analysis_response($response);
    }

    /**
     * Get current model
     *
     * @return string Current model name
     */
    public function get_model(): string {
        return $this->model;
    }

    /**
     * Output-token ceiling per model family, longest prefix wins.
     *
     * Matched by prefix so a dated snapshot (`claude-haiku-4-5-20251001`) and a
     * point release (`claude-fable-5-1`) resolve to their family. Order matters
     * only in that lookup walks longest-first, which is what keeps
     * `claude-fable-5-1` from matching `claude-fable-5`.
     *
     * @since 2.7.0
     * @var array<string, int>
     */
    private const MODEL_OUTPUT_LIMITS = [
        // 128K output.
        'claude-fable-5-1'   => 128000,
        'claude-fable-5'     => 128000,
        'claude-mythos-5-1'  => 128000,
        'claude-mythos-5'    => 128000,
        'claude-opus-5'      => 128000,
        'claude-opus-4-8'    => 128000,
        'claude-opus-4-7'    => 128000,
        'claude-opus-4-6'    => 128000,
        'claude-sonnet-5'    => 128000,
        'claude-sonnet-4-6'  => 128000,
        // 64K output.
        'claude-haiku-4-5'   => 64000,
    ];

    /**
     * Model families that accept `output_config.effort`, by ID prefix.
     *
     * Effort arrived with Opus 4.5 and is on every Claude model since, except
     * Sonnet 4.5 and Haiku 4.5, which reject it.
     *
     * @since 2.18.1
     * @var string[]
     */
    private const EFFORT_MODELS = [
        'claude-opus-4-5',
        'claude-opus-4-6',
        'claude-sonnet-4-6',
        'claude-opus-4-7',
        'claude-opus-4-8',
        'claude-opus-5',
        'claude-sonnet-5',
        'claude-haiku-5',
        'claude-fable-5',
        'claude-mythos-5',
    ];

    /**
     * Upper bound per use case, applied after the percentage.
     *
     * Two reasons these exist rather than letting the percentage run against a
     * 128K ceiling.
     *
     * Requests here are a single blocking HTTP call with a 120s timeout and no
     * streaming, so 0.9 x 128000 would risk running past the timeout instead of
     * returning — trading a truncation failure for a timeout failure. 16000
     * leaves room for the brief's JSON plus reasoning tokens while staying
     * answerable; raise it only alongside streaming.
     *
     * And correcting the ceiling would otherwise inflate every other use case
     * as a side effect — seo_metadata would jump from ~1,229 tokens to ~19,200
     * purely because this bug was fixed. Metadata generation already works, so
     * it keeps its cost profile (#665).
     *
     * @since 2.7.0
     * @var array<string, int>
     */
    private const USE_CASE_TOKEN_CAPS = [
        'content_brief' => 16000,
        'llms_txt'      => 16000,
        'analysis'      => 8000,
        'seo_metadata'  => 4000,
        'optimization'  => 4000,
        'default'       => 4000,
    ];

    /**
     * Ceiling for a model this table does not know.
     *
     * The previous behaviour for every model, kept for older and unrecognised
     * ones: 8192 is accepted without an extended-output beta header, so it is
     * the safe answer when we cannot identify the family.
     *
     * @since 2.7.0
     * @var int
     */
    private const FALLBACK_OUTPUT_LIMIT = 8192;

    /**
     * Maximum completion (output) tokens accepted for a single Claude request.
     *
     * This returned a flat 8192 for every model and ignored $model entirely, so
     * Content Brief was capped at a fraction of the available budget and
     * truncated before its structured JSON completed — on every Claude model,
     * every time. Current models also emit reasoning tokens from the same
     * output budget, which is why it failed so reliably rather than
     * intermittently (#665).
     *
     * @param string $model Model ID.
     * @return int Maximum output tokens.
     */
    private function get_max_completion_tokens(string $model): int {
        $model = strtolower(trim($model));

        if ('' === $model) {
            return self::FALLBACK_OUTPUT_LIMIT;
        }

        $limits = self::MODEL_OUTPUT_LIMITS;

        // Longest prefix first, so a point release never matches the shorter
        // family id that is a prefix of it.
        uksort(
            $limits,
            static function (string $a, string $b): int {
                return strlen($b) <=> strlen($a);
            }
        );

        foreach ($limits as $prefix => $limit) {
            if (0 === strpos($model, $prefix)) {
                return $limit;
            }
        }

        return self::FALLBACK_OUTPUT_LIMIT;
    }

    /**
     * Recommended output-token budget for a given use case.
     *
     * Mirrors the other clients so the Content Brief generator no longer falls
     * back to a hardcoded, model-blind budget for Claude (issue #287). Each
     * value is a fraction of the model's completion ceiling.
     *
     * @param string $use_case e.g. 'content_brief', 'seo_metadata', 'analysis'.
     * @return int Recommended max output tokens.
     */
    public function get_recommended_tokens(string $use_case): int {
        $max_tokens = $this->get_max_completion_tokens($this->model);

        $recommendations = [
            'content_brief' => 0.9,   // Comprehensive brief incl. a full article body.
            'seo_metadata'  => 0.15,
            'analysis'      => 0.25,
            'llms_txt'      => 0.5,
            'optimization'  => 0.15,
        ];
        $percentage = $recommendations[$use_case] ?? 0.15;

        $budget = (int) ($max_tokens * $percentage);

        $cap = self::USE_CASE_TOKEN_CAPS[$use_case] ?? self::USE_CASE_TOKEN_CAPS['default'];

        return max(1, min($budget, $cap));
    }

    /**
     * Test API connection
     *
     * @return bool True if connection successful
     */
    public function test_connection(): bool {
        try {
            // Claude doesn't have a models endpoint, so we'll test with a simple message
            $response = $this->generate_completion('Hello', ['max_tokens' => 10]);
            return isset($response['content']) && is_array($response['content']);
        } catch (\Exception $e) {
            return false;
        }
    }
    
    /**
     * Make API request to Claude
     * 
     * @param string $endpoint API endpoint
     * @param array $body Request body
     * @return array Response data
     * @throws \Exception If request fails
     */
    private function make_request(string $endpoint, array $body = []): array {
        $url = self::API_BASE_URL . '/' . ltrim($endpoint, '/');
        
        $args = [
            'timeout' => $this->timeout,
            'headers' => [
                'x-api-key' => $this->api_key,
                'Content-Type' => 'application/json',
                'anthropic-version' => '2023-06-01',
                'User-Agent' => 'ThinkRank/' . THINKRANK_VERSION,
            ],
            'method' => 'POST',
            'body' => wp_json_encode($body),
        ];

        $response = $this->request_with_retry($url, $args);

        if (is_wp_error($response)) {
            throw new \Exception('API request failed: ' . esc_html($response->get_error_message()));
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);

        if ($status_code >= 400) {
            $error_data = json_decode($response_body, true);
            $error_message = $error_data['error']['message'] ?? 'Unknown API error';
            throw new \Exception(sprintf('Claude API error (%d): %s', (int) $status_code, esc_html($error_message)));
        }

        $data = json_decode($response_body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON response from Claude API');
        }

        // A valid-but-scalar body (null/number/string from a proxy/gateway on a
        // 2xx) would violate this method's : array return type; reject it here so
        // it surfaces as a catchable \Exception, not an uncatchable TypeError.
        if (!is_array($data)) {
            throw new \Exception('Unexpected non-array response from Claude API');
        }

        // The reply is billed: count its output for the Usages cost estimate.
        Usage_Meter::add($data);

        return $data;
    }

    /**
     * Perform an HTTP request, retrying transient failures (429 / 5xx / network)
     * per the plugin's retry settings, honoring a Retry-After header when given.
     *
     * @param string $url  Request URL
     * @param array  $args wp_remote_request arguments
     * @return array|\WP_Error Final response (or last error after retries)
     */
    private function request_with_retry(string $url, array $args) {
        $settings = \ThinkRank\Core\Settings::instance();
        $retry_enabled = (bool) $settings->get('retry_failed_requests', true);
        $max_attempts = $retry_enabled ? max(1, (int) $settings->get('retry_attempts', 3)) : 1;

        $response = null;
        for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
            // The user's daily ceiling and kill switch are enforced here, at
            // the one place every outbound Claude call passes through, so no
            // feature path can bypass them by forgetting to ask first (#448).
            // A retry is a request too, so it is checked and counted again:
            // counting once before the loop let a retry go out past the
            // daily ceiling (#1938).
            Spend_Guard::guard();
            Spend_Guard::record();

            // Keep PHP alive for the whole blocking call (see method docblock).
            $this->raise_request_time_limit();

            $response = wp_remote_request($url, $args);

            $is_transient = false;
            $retry_after = 0;
            if (is_wp_error($response)) {
                // A client-side timeout means the work genuinely needs longer
                // than the budget we allowed; re-running the identical prompt,
                // model and budget just times out again and multiplies the
                // wait (issue #288). Do not retry a timeout. Other WP_Error
                // results — DNS, connection refused, TLS — stay retryable.
                $is_transient = !$this->is_timeout_error($response);
            } else {
                $status = wp_remote_retrieve_response_code($response);
                if (429 === $status || $status >= 500) {
                    $is_transient = true;
                    $retry_after = (int) wp_remote_retrieve_header($response, 'retry-after');
                }
            }

            if (!$is_transient || $attempt === $max_attempts) {
                break;
            }

            $delay = $retry_after > 0 ? min($retry_after, 30) : min(2 ** ($attempt - 1), 8);
            sleep($delay);
        }

        return $response;
    }

    /**
     * Give PHP enough execution time to outlive a blocking AI HTTP request.
     *
     * The provider call blocks for up to $this->timeout seconds, but the web
     * SAPI's default max_execution_time (commonly 30s) is shorter — so PHP
     * fatally terminates the script mid-request (inside the cURL transport),
     * which the web server surfaces as a 502 Bad Gateway. Resetting the limit
     * before each attempt keeps the script alive for the full call; PHP-FPM's
     * request_terminate_timeout still caps the absolute maximum. No-op when
     * set_time_limit() is disabled (e.g. via disable_functions or safe mode).
     *
     * @return void
     */
    private function raise_request_time_limit(): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit($this->timeout + 45); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- set_time_limit() warns when disabled by host policy; the guard is intentional.
        }
    }

    /**
     * The answer text of a Messages API reply, read from its text blocks.
     *
     * Sonnet 5 and Opus 5 think by default when a request sends no `thinking`
     * setting, so a reply can open with a `thinking` block and carry its
     * answer in content[1] or later. Reading content[0]['text'] took that
     * valid reply for a malformed one (#1038). Every `text` block is joined in
     * order; `thinking`, `redacted_thinking` and any other block type is
     * skipped. A block with no `type` is read as text, as the old index did.
     *
     * Public and static so the provider-agnostic readers (Manager, Content
     * Brief) extract Claude replies the same way.
     *
     * @since 2.17.1
     *
     * @param array $response Decoded Messages API response.
     * @return string Joined text, or '' when the reply has no text block.
     */
    public static function extract_text(array $response): string {
        $content = $response['content'] ?? null;
        if (!is_array($content)) {
            return '';
        }

        $text = '';
        foreach ($content as $block) {
            if (!is_array($block) || !isset($block['text']) || !is_string($block['text'])) {
                continue;
            }
            if ('text' !== (string) ($block['type'] ?? 'text')) {
                continue;
            }
            $text .= $block['text'];
        }

        return $text;
    }

    /**
     * The answer text of a reply, or an exception that says why there is none.
     *
     * The parsers used to answer every non-answer with the same bare
     * "Invalid response format from Claude", whether the model refused,
     * spent its whole budget thinking, or answered after a thinking block
     * (#1038). The stop reason is read first so each case gets its own message.
     *
     * @since 2.17.1
     *
     * @param array $response Decoded Messages API response.
     * @return string Answer text, never empty.
     * @throws \Exception On a refusal, a reply cut off at max_tokens, or a reply with no text.
     */
    private function response_text(array $response): string {
        $stop_reason = (string) ($response['stop_reason'] ?? '');

        if ('refusal' === $stop_reason) {
            throw new \Exception('The AI declined this request. Try different wording.');
        }

        // A reply cut off at the token cap is never usable here: every caller
        // parses a JSON object, and a truncated one either fails to parse or,
        // worse, parses a fragment.
        if ('max_tokens' === $stop_reason) {
            throw new \Exception('The AI ran out of output tokens before it finished the answer. Try again, or pick a model that thinks less, such as Claude Haiku 4.5.');
        }

        $text = self::extract_text($response);
        if ('' !== trim($text)) {
            return $text;
        }

        $types = [];
        foreach ((array) ($response['content'] ?? []) as $block) {
            $types[] = is_array($block) ? (string) ($block['type'] ?? 'unknown') : gettype($block);
        }

        throw new \Exception(esc_html(sprintf(
            'Invalid response format from Claude: no text in the reply (stop reason: %1$s, content blocks: %2$s).',
            '' !== $stop_reason ? $stop_reason : 'none',
            [] !== $types ? implode(', ', $types) : 'none'
        )));
    }

    /**
     * Parse SEO response from Claude
     *
     * @param array $response Claude response
     * @return array Parsed metadata
     * @throws \Exception If parsing fails
     */
    private function parse_seo_response(array $response): array {
        $content = $this->response_text($response);
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Try to extract JSON from the response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');
        
        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in Claude response');
        }
        
        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $metadata = json_decode($json_content, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Failed to parse JSON from Claude response');
        }
        
        // Validate required fields
        $required_fields = ['title', 'description', 'focus_keyword'];
        foreach ($required_fields as $field) {
            if (!isset($metadata[$field])) {
                throw new \Exception(sprintf('Missing required field: %s', esc_html($field)));
            }
        }
        
        return [
            'title' => sanitize_text_field($metadata['title']),
            'description' => sanitize_text_field($metadata['description']),
            'focus_keyword' => sanitize_text_field($metadata['focus_keyword']),
            'suggestions' => array_map('sanitize_text_field', $metadata['suggestions'] ?? []),
            'generated_at' => current_time('mysql'),
            'tokens_used' => ($response['usage']['input_tokens'] ?? 0) + ($response['usage']['output_tokens'] ?? 0),
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse analysis response from Claude
     *
     * @param array $response Claude API response
     * @return array Parsed analysis data
     * @throws \Exception If parsing fails
     */
    private function parse_analysis_response(array $response): array {
        $content = trim($this->response_text($response));
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $analysis = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Failed to parse JSON response: ' . esc_html(json_last_error_msg()));
        }

        // Validate and sanitize response
        return [
            'seo_score' => min(100, max(0, (int) ($analysis['seo_score'] ?? 0))),
            'content_analysis' => [
                'word_count' => (int) ($analysis['content_analysis']['word_count'] ?? 0),
                'readability' => sanitize_text_field($analysis['content_analysis']['readability'] ?? 'unknown'),
                'keyword_density' => sanitize_text_field($analysis['content_analysis']['keyword_density'] ?? 'unknown'),
                'structure' => sanitize_text_field($analysis['content_analysis']['structure'] ?? 'unknown'),
            ],
            'suggestions' => array_map('sanitize_text_field', $analysis['suggestions'] ?? []),
            'strengths' => array_map('sanitize_text_field', $analysis['strengths'] ?? []),
            'weaknesses' => array_map('sanitize_text_field', $analysis['weaknesses'] ?? []),
            'analyzed_at' => current_time('mysql'),
            'tokens_used' => ($response['usage']['input_tokens'] ?? 0) + ($response['usage']['output_tokens'] ?? 0),
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Optimize site identity using Claude
     *
     * @since 1.0.0
     *
     * @param array $site_data Site data to optimize
     * @param array $options Optimization options
     * @return array Optimization results
     * @throws \Exception If optimization fails
     */
    public function optimize_site_identity(array $site_data, array $options = []): array {
        $business_type = $options['business_type'] ?? 'website';
        $target_audience = $options['target_audience'] ?? 'general';
        $tone = $options['tone'] ?? 'professional';

        $prompt_builder = $this->get_prompt_builder();
        $prompt = $prompt_builder->build_site_identity_prompt($site_data, $business_type, $target_audience, $tone, 'claude');

        $response = $this->make_request('messages', [
            'model' => $this->model,
            'max_tokens' => $this->get_recommended_tokens('optimization'),
            'temperature' => 0.4,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt
                ]
            ]
        ]);

        return $this->parse_site_identity_response($response);
    }

    /**
     * Parse site identity optimization response
     *
     * @param array $response Claude API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_site_identity_response(array $response): array {
        $content = trim($this->response_text($response));
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $optimization = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Failed to parse JSON response: ' . esc_html(json_last_error_msg()));
        }

        // Validate and sanitize response
        return [
            'optimized_data' => [
                'site_name' => sanitize_text_field($optimization['optimized_data']['site_name'] ?? ''),
                'site_description' => sanitize_text_field($optimization['optimized_data']['site_description'] ?? ''),
                'tagline' => sanitize_text_field($optimization['optimized_data']['tagline'] ?? ''),
                'default_meta_description' => sanitize_text_field($optimization['optimized_data']['default_meta_description'] ?? ''),
            ],
            'analysis' => sanitize_textarea_field($optimization['analysis'] ?? ''),
            'suggestions' => array_map('sanitize_text_field', $optimization['suggestions'] ?? []),
            'score' => min(100, max(0, (int) ($optimization['score'] ?? 0))),
            'tokens_used' => ($response['usage']['input_tokens'] ?? 0) + ($response['usage']['output_tokens'] ?? 0),
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Optimize homepage meta content using AI (copying Site Identity pattern exactly)
     *
     * @since 1.0.0
     *
     * @param array $content_data Meta content data to optimize
     * @param array $options Optimization options
     * @return array Optimization results
     * @throws \Exception If optimization fails
     */
    public function optimize_homepage_meta(array $content_data, array $options = []): array {
        $business_type = $options['business_type'] ?? 'website';
        $target_audience = $options['target_audience'] ?? 'general';
        $tone = $options['tone'] ?? 'professional';
        $context = $options['context'] ?? [];

        $prompt_builder = $this->get_prompt_builder();
        $prompt = $prompt_builder->build_homepage_meta_prompt($content_data, $business_type, $target_audience, $tone, $context, 'claude');

        $response = $this->make_request('messages', [
            'model' => $this->model,
            'max_tokens' => $this->get_recommended_tokens('optimization'),
            'temperature' => 0.4,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt
                ]
            ]
        ]);

        return $this->parse_homepage_meta_response($response);
    }

    /**
     * Optimize homepage hero content using AI (copying Site Identity pattern exactly)
     *
     * @since 1.0.0
     *
     * @param array $hero_data Hero content data to optimize
     * @param array $options Optimization options
     * @return array Optimization results
     * @throws \Exception If optimization fails
     */
    public function optimize_homepage_hero(array $hero_data, array $options = []): array {
        $business_type = $options['business_type'] ?? 'website';
        $target_audience = $options['target_audience'] ?? 'general';
        $tone = $options['tone'] ?? 'professional';
        $context = $options['context'] ?? [];

        $prompt_builder = $this->get_prompt_builder();
        $prompt = $prompt_builder->build_homepage_hero_prompt($hero_data, $business_type, $target_audience, $tone, $context, 'claude');

        $response = $this->make_request('messages', [
            'model' => $this->model,
            'max_tokens' => $this->get_recommended_tokens('optimization'),
            'temperature' => 0.4,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt
                ]
            ]
        ]);

        return $this->parse_homepage_hero_response($response);
    }

    /**
     * Optimize LLMs.txt content using Claude
     *
     * @since 1.0.0
     *
     * @param array $website_data Website data to optimize
     * @param array $options Optimization options
     * @return array Optimization results
     * @throws \Exception If optimization fails
     */
    public function optimize_llms_txt(array $website_data, array $options = []): array {
        // Use shared prompt builder for consistent prompts across all AI providers
        $prompt_builder = $this->get_prompt_builder();
        $prompt = $prompt_builder->build_llms_txt_prompt($website_data, $options, 'claude');

        $response = $this->make_request('messages', [
            'model' => $this->model,
            'max_tokens' => $this->get_recommended_tokens('llms_txt'),
            'temperature' => 0.4,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt
                ]
            ]
        ]);

        return $this->parse_llms_txt_response($response);
    }



    /**
     * Parse LLMs.txt optimization response
     *
     * @param array $response Claude API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_llms_txt_response(array $response): array {
        $content = trim($this->response_text($response));
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $optimization = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON in response: ' . esc_html(json_last_error_msg()));
        }

        // Validate and sanitize response
        return [
            'optimized_data' => [
                'site_name' => sanitize_text_field($optimization['optimized_data']['site_name'] ?? ''),
                'project_overview' => sanitize_textarea_field($optimization['optimized_data']['project_overview'] ?? ''),
                'key_features' => \ThinkRank\SEO\LLMs_Txt_Manager::normalize_ai_key_features($optimization['optimized_data']['key_features'] ?? ''),
                'architecture' => sanitize_textarea_field($optimization['optimized_data']['architecture'] ?? ''),
                'development_guidelines' => sanitize_textarea_field($optimization['optimized_data']['development_guidelines'] ?? ''),
                'ai_context' => sanitize_textarea_field($optimization['optimized_data']['ai_context'] ?? ''),
            ],
            'suggestions' => array_map('sanitize_text_field', $optimization['suggestions'] ?? []),
            'tokens_used' => ($response['usage']['input_tokens'] ?? 0) + ($response['usage']['output_tokens'] ?? 0),
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse homepage meta optimization response
     *
     * @param array $response Claude API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_homepage_meta_response(array $response): array {
        $content = trim($this->response_text($response));
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $optimization = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Failed to parse JSON response: ' . esc_html(json_last_error_msg()));
        }

        // Validate and sanitize response
        return [
            'optimized_data' => [
                'title' => sanitize_text_field($optimization['optimized_data']['title'] ?? ''),
                'meta_description' => sanitize_text_field($optimization['optimized_data']['meta_description'] ?? ''),
            ],
            'analysis' => sanitize_textarea_field($optimization['analysis'] ?? ''),
            'suggestions' => array_map('sanitize_text_field', $optimization['suggestions'] ?? []),
            'score' => min(100, max(0, (int) ($optimization['score'] ?? 0))),
            'tokens_used' => ($response['usage']['input_tokens'] ?? 0) + ($response['usage']['output_tokens'] ?? 0),
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse homepage hero optimization response
     *
     * @param array $response Claude API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_homepage_hero_response(array $response): array {
        $content = trim($this->response_text($response));
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $optimization = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Failed to parse JSON response: ' . esc_html(json_last_error_msg()));
        }

        // Validate and sanitize response
        return [
            'optimized_data' => [
                'hero_title' => sanitize_text_field($optimization['optimized_data']['hero_title'] ?? ''),
                'hero_subtitle' => sanitize_text_field($optimization['optimized_data']['hero_subtitle'] ?? ''),
                'hero_cta_text' => sanitize_text_field($optimization['optimized_data']['hero_cta_text'] ?? '')
            ],
            'analysis' => sanitize_textarea_field($optimization['analysis'] ?? ''),
            'suggestions' => array_map('sanitize_text_field', $optimization['suggestions'] ?? []),
            'score' => min(100, max(0, (int) ($optimization['score'] ?? 0))),
            'tokens_used' => ($response['usage']['input_tokens'] ?? 0) + ($response['usage']['output_tokens'] ?? 0),
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }
}
