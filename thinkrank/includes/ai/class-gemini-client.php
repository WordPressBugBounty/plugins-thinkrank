<?php
/**
 * Google Gemini AI Client
 *
 * Handles communication with Google's Gemini API for AI-powered features.
 * Integrates with centralized prompt system for consistent prompts across providers.
 *
 * @package ThinkRank
 * @subpackage AI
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
 * Gemini AI Client Class
 *
 * Provides interface to Google Gemini API for SEO optimization,
 * content analysis, and other AI-powered features.
 *
 * @since 1.0.0
 */
class Gemini_Client {

    use Request_Timeout;


    /**
     * API key for Gemini
     *
     * @since 1.0.0
     * @var string
     */
    private string $api_key;

    /**
     * Model to use for requests
     *
     * @since 1.0.0
     * @var string
     */
    private string $model;

    /**
     * Request timeout in seconds
     *
     * @since 1.0.0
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
     * @param string $api_key Gemini API key
     * @param string $model Default model to use
     * @param int $timeout Request timeout
     */
    public function __construct(string $api_key, string $model = \ThinkRank\Core\Settings::DEFAULT_GEMINI_MODEL, int $timeout = 30) {
        $this->api_key = $api_key;
        $this->model = $model;
        $this->timeout = $timeout;
    }

    /**
     * Get current model
     *
     * @since 1.0.0
     *
     * @return string Current model name
     */
    public function get_model(): string {
        return $this->model;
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
     * Generate SEO metadata for content
     * 
     * @param string $content Content to optimize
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
        $prompt = $prompt_builder->build_seo_prompt($content, $target_keyword, $content_type, $tone, 'gemini', $language);
        
        $response = $this->generate_completion($prompt, [
            'max_tokens' => 500,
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
        $prompt = $prompt_builder->build_analysis_prompt($content, $metadata, 'gemini');

        $response = $this->generate_completion($prompt, [
            'max_tokens' => 800,
            'temperature' => 0.3,
        ]);

        return $this->parse_analysis_response($response);
    }

    /**
     * Optimize site identity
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
        $prompt = $prompt_builder->build_site_identity_prompt($site_data, $business_type, $target_audience, $tone, 'gemini');

        $response = $this->make_request('generateContent', [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ],
            'systemInstruction' => [
                'parts' => [
                    ['text' => 'You are an expert SEO consultant specializing in site identity optimization. Provide actionable, specific recommendations in JSON format.']
                ]
            ],
            'generationConfig' => $this->build_generation_config([
                'maxOutputTokens' => 2000, // Increased based on actual usage (1499 tokens used)
                'temperature' => 0.4,
            ])
        ]);

        return $this->parse_site_identity_response($response);
    }

    /**
     * Optimize homepage meta content
     *
     * @since 1.0.0
     *
     * @param array $content_data Meta content data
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
        $prompt = $prompt_builder->build_homepage_meta_prompt($content_data, $business_type, $target_audience, $tone, $context, 'gemini');

        $response = $this->make_request('generateContent', [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ],
            'systemInstruction' => [
                'parts' => [
                    ['text' => 'You are an expert SEO consultant specializing in homepage meta optimization. Provide actionable, specific recommendations in JSON format.']
                ]
            ],
            'generationConfig' => $this->build_generation_config([
                'maxOutputTokens' => 1200, // Higher limit for Gemini homepage meta
                'temperature' => 0.4,
            ])
        ]);

        return $this->parse_homepage_meta_response($response);
    }

    /**
     * Optimize homepage hero content
     *
     * @since 1.0.0
     *
     * @param array $hero_data Hero content data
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
        $prompt = $prompt_builder->build_homepage_hero_prompt($hero_data, $business_type, $target_audience, $tone, $context, 'gemini');

        $response = $this->make_request('generateContent', [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ],
            'systemInstruction' => [
                'parts' => [
                    ['text' => 'You are an expert SEO consultant specializing in homepage hero optimization. Provide actionable, specific recommendations in JSON format.']
                ]
            ],
            'generationConfig' => $this->build_generation_config([
                'maxOutputTokens' => 1200, // Higher limit for Gemini homepage hero
                'temperature' => 0.4,
            ])
        ]);

        return $this->parse_homepage_hero_response($response);
    }

    /**
     * Optimize LLMs.txt content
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
        $prompt = $prompt_builder->build_llms_txt_prompt($website_data, $options, 'gemini');

        $response = $this->make_request('generateContent', [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ],
            'generationConfig' => $this->build_generation_config([
                'maxOutputTokens' => 2000, // Increased for Gemini 2.5 Flash compatibility
                'temperature' => 0.4,
            ])
        ]);

        return $this->parse_llms_txt_response($response);
    }

    /**
     * Generate completion using Gemini API
     * 
     * @param string $prompt Prompt to send
     * @param array $options Generation options
     * @return array API response
     * @throws \Exception If request fails
     */
    public function generate_completion(string $prompt, array $options = []): array {
        $max_tokens = $options['max_tokens'] ?? 1000;
        $temperature = $options['temperature'] ?? 0.7;

        return $this->make_request('generateContent', [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ],
            'generationConfig' => $this->build_generation_config([
                'maxOutputTokens' => $max_tokens,
                'temperature' => $temperature,
            ])
        ]);
    }

    /**
     * Build the generationConfig for a request, disabling "thinking" on
     * Gemini 2.5 Flash models.
     *
     * Gemini Flash models (2.5 and 3.x) enable an internal "thinking" phase by
     * default, and those thoughts are billed against maxOutputTokens. On smaller
     * budgets — especially the free API tier used with the default Flash model —
     * thinking can consume most of the budget, leaving the visible answer
     * truncated (finishReason=MAX_TOKENS) with incomplete JSON. Downstream
     * parsers then fail with "parsing failed". Setting thinkingBudget to 0
     * disables thinking so the entire budget is spent on the JSON answer.
     *
     * Only Flash models accept thinkingBudget=0; Pro models require a minimum
     * budget and pre-2.5 models reject thinkingConfig outright, so the override
     * is scoped to 2.5/3.x Flash models to avoid 400 errors. This deliberately
     * covers the current default (gemini-3.5-flash) as well as legacy
     * gemini-2.5-flash installs.
     *
     * Pro models cannot turn thinking off, and nothing else compensated: Gemini
     * 3.1 Pro ran its default dynamic thinking inside the same 500- and
     * 800-token caps, and the reply ended at MAX_TOKENS before any text (#1040).
     * A model that thinks by default therefore gets at least
     * THINKING_MODEL_MIN_OUTPUT_TOKENS. It is a ceiling, not a spend: a short
     * answer costs no more.
     *
     * @param array $config Caller-supplied generationConfig
     * @return array generationConfig with thinking disabled where supported
     */
    private function build_generation_config(array $config): array {
        if (preg_match('/^gemini-(2\.5|3(?:\.\d+)?)-flash/', $this->model) === 1) {
            $config['thinkingConfig'] = ['thinkingBudget' => 0];
        } elseif ($this->model_thinks_by_default() && isset($config['maxOutputTokens'])) {
            $config['maxOutputTokens'] = max((int) $config['maxOutputTokens'], self::THINKING_MODEL_MIN_OUTPUT_TOKENS);
        }

        if (isset($config['maxOutputTokens'])) {
            $config['maxOutputTokens'] = min((int) $config['maxOutputTokens'], $this->get_max_output_tokens());
        }

        return $config;
    }

    /**
     * Output budget floor for a model whose thinking cannot be switched off.
     *
     * Thinking tokens count against maxOutputTokens, so this must hold the
     * model's default dynamic thinking plus the visible JSON.
     *
     * @since 2.17.1
     * @var int
     */
    private const THINKING_MODEL_MIN_OUTPUT_TOKENS = 8192;

    /**
     * Whether the model thinks by default and cannot be told not to.
     *
     * Gemini 2.5 and newer think by default. Flash models accept
     * thinkingBudget 0 and are switched off in build_generation_config(); every
     * other 2.5+ model (2.5 Pro, 3.x Pro and whatever follows) is not, so it
     * needs room in its budget instead (#1040).
     *
     * @since 2.17.1
     * @return bool
     */
    private function model_thinks_by_default(): bool {
        if (preg_match('/^gemini-(\d+)(?:\.(\d+))?-/', $this->model, $m) !== 1) {
            return false;
        }

        $major = (int) $m[1];
        $minor = isset($m[2]) ? (int) $m[2] : 0;

        if ($major < 2 || (2 === $major && $minor < 5)) {
            return false;
        }

        return false === strpos($this->model, '-flash');
    }

    /**
     * Maximum output tokens the current model accepts
     *
     * @since 1.21.0
     *
     * @return int Output token ceiling
     */
    private function get_max_output_tokens(): int {
        // Gemini 2.5 and newer allow 64k output; 1.5/2.0 cap at 8k.
        return preg_match('/^gemini-(2\.5|3)/', $this->model) ? 65536 : 8192;
    }

    /**
     * Get recommended token limit for specific use cases
     *
     * Mirrors the OpenAI/OpenRouter clients so callers can size a request
     * without knowing which provider is active. Without this method callers
     * fall back to a 4000-token budget, which a full content brief overruns
     * (the reply is then cut off mid-JSON and fails to parse).
     *
     * @since 1.21.0
     *
     * @param string $use_case Use case (e.g., 'content_brief', 'seo_metadata', 'analysis')
     * @return int Recommended token limit
     */
    public function get_recommended_tokens(string $use_case): int {
        $recommendations = [
            // Higher budget: the brief now also returns a full article body,
            // so the reply is much longer than the structured fields alone.
            'content_brief' => 16384,
            'seo_metadata'  => 800,
            'analysis'      => 1500,
            'llms_txt'      => 2000,
            'optimization'  => 2000,
        ];

        return min($recommendations[$use_case] ?? 1000, $this->get_max_output_tokens());
    }

    /**
     * Make request to Gemini API
     *
     * @param string $endpoint API endpoint
     * @param array $data Request data
     * @return array Response data
     * @throws \Exception If request fails
     */
    private function make_request(string $endpoint, array $data): array {
        // The user's daily ceiling and kill switch are enforced here, at the
        // one place every outbound Gemini call passes through, so no feature
        // path can bypass them by forgetting to ask first (#448).
        Spend_Guard::guard();
        Spend_Guard::record();

        // Send the API key in the x-goog-api-key header rather than the URL
        // query string, which is logged by servers, proxies and referrers.
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:{$endpoint}";

        $response = $this->request_with_retry($url, [
            'timeout' => $this->timeout,
            'headers' => [
                'Content-Type' => 'application/json',
                'x-goog-api-key' => $this->api_key,
            ],
            'method' => 'POST',
            'body' => wp_json_encode($data),
        ]);

        if (is_wp_error($response)) {
            throw new \Exception('Gemini API request failed: ' . esc_html($response->get_error_message()));
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($status_code !== 200) {
            $error_data = json_decode($body, true);
            $error_message = $error_data['error']['message'] ?? 'Unknown error';
            // A 404 almost always means the configured model has been retired or
            // is not available to this API key. Surface an actionable message
            // pointing at the model setting instead of the provider's raw error.
            if ($status_code === 404) {
                throw new \Exception(sprintf(
                    'The selected Gemini model "%s" is unavailable (404). Choose a different model in ThinkRank → Settings → AI. (Provider message: %s)',
                    esc_html($this->model),
                    esc_html($error_message)
                ));
            }
            throw new \Exception('Gemini API error (' . esc_html($status_code) . '): ' . esc_html($error_message));
        }

        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON response from Gemini API');
        }

        // A valid-but-scalar body (null/number/string from a proxy/gateway on a
        // 2xx) would violate this method's : array return type; reject it here so
        // it surfaces as a catchable \Exception, not an uncatchable TypeError.
        if (!is_array($decoded)) {
            throw new \Exception('Unexpected non-array response from Gemini API');
        }

        // Debug: Log token usage information
        if (isset($decoded['usageMetadata'])) {
            $usage = $decoded['usageMetadata'];
            $prompt_tokens = $usage['promptTokenCount'] ?? 0;
            $total_tokens = $usage['totalTokenCount'] ?? 0;
            $output_tokens = $total_tokens - $prompt_tokens;


        }

        return $decoded;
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
                    // Gemini puts the delay in the body (RetryInfo.retryDelay),
                    // not in a Retry-After header, and a daily quota does not
                    // lift within this request, so it is not retried (#1627).
                    $decoded     = json_decode((string) wp_remote_retrieve_body($response), true);
                    $retry_after = Rate_Limit::retry_after($response, $decoded);
                    if (429 === $status && Rate_Limit::is_long_term($decoded)) {
                        $is_transient = false;
                    }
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
     * The answer text of the first candidate, or an exception that says why there is none.
     *
     * The metadata and analysis parsers checked only that parts[0].text
     * existed, so a reply cut off at MAX_TOKENS before any text, a safety
     * block and a prompt rejected outright all read as "Invalid response
     * format from Gemini" (#1040). The finish and block reasons are read the
     * way the site-identity parser already reads them.
     *
     * @since 2.17.1
     *
     * @param array $response Decoded generateContent response.
     * @return string Answer text, never empty.
     * @throws \Exception With the reason when the candidate has no usable text.
     */
    private function candidate_text(array $response): string {
        $block_reason = (string) ($response['promptFeedback']['blockReason'] ?? '');
        if ('' !== $block_reason) {
            throw new \Exception(esc_html(sprintf('The AI blocked this request under its content policy (%s). Try different wording.', $block_reason)));
        }

        $candidate = $response['candidates'][0] ?? null;
        if (!is_array($candidate)) {
            throw new \Exception('No response candidates from Gemini. The request may have been filtered.');
        }

        $finish = (string) ($candidate['finishReason'] ?? '');

        if (in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION'], true)) {
            throw new \Exception(esc_html(sprintf('The AI blocked this answer (%s). Try different wording.', $finish)));
        }

        // A thinking model's budget can run out mid-answer as well as before
        // it; a cut-off JSON object is never usable here.
        if ('MAX_TOKENS' === $finish) {
            throw new \Exception('The AI ran out of output tokens before it finished the answer. Try again, or pick a Flash model, which does not spend its budget thinking.');
        }

        $text = '';
        foreach ((array) ($candidate['content']['parts'] ?? []) as $part) {
            // Thought summaries only come back when asked for, but they are
            // never the answer.
            if (is_array($part) && empty($part['thought']) && isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }

        if ('' === trim($text)) {
            throw new \Exception(esc_html(sprintf(
                'Invalid response format from Gemini: no text in the reply (finish reason: %s).',
                '' !== $finish ? $finish : 'none'
            )));
        }

        return $text;
    }

    /**
     * Parse SEO response from Gemini
     *
     * @param array $response Gemini response
     * @return array Parsed metadata
     * @throws \Exception If parsing fails
     */
    private function parse_seo_response(array $response): array {
        $content = trim($this->candidate_text($response));
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in Gemini response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $metadata = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON in Gemini response: ' . esc_html(json_last_error_msg()));
        }

        // Validate required fields
        $required_fields = ['title', 'description', 'focus_keyword'];
        foreach ($required_fields as $field) {
            if (!isset($metadata[$field])) {
                throw new \Exception('Missing required field: ' . esc_html($field));
            }
        }

        return [
            'title' => sanitize_text_field($metadata['title']),
            'description' => sanitize_textarea_field($metadata['description']),
            'focus_keyword' => sanitize_text_field($metadata['focus_keyword']),
            'suggestions' => array_map('sanitize_text_field', $metadata['suggestions'] ?? []),
            'generated_at' => current_time('mysql'),
            'provider' => 'gemini',
            'model' => $this->model,
            'tokens_used' => $response['usageMetadata']['totalTokenCount'] ?? 0,
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse analysis response from Gemini
     *
     * @param array $response Gemini response
     * @return array Parsed analysis
     * @throws \Exception If parsing fails
     */
    private function parse_analysis_response(array $response): array {
        $content = trim($this->candidate_text($response));
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in Gemini response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $analysis = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON in Gemini response: ' . esc_html(json_last_error_msg()));
        }

        return [
            'seo_score' => absint($analysis['seo_score'] ?? 0),
            'content_analysis' => $analysis['content_analysis'] ?? [],
            'suggestions' => array_map('sanitize_text_field', $analysis['suggestions'] ?? []),
            'strengths' => array_map('sanitize_text_field', $analysis['strengths'] ?? []),
            'weaknesses' => array_map('sanitize_text_field', $analysis['weaknesses'] ?? []),
            'generated_at' => current_time('mysql'),
            'provider' => 'gemini',
            'model' => $this->model,
            'tokens_used' => $response['usageMetadata']['totalTokenCount'] ?? 0,
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse site identity optimization response
     *
     * @param array $response Gemini API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_site_identity_response(array $response): array {
        if (!isset($response['candidates'][0]['content']['parts'][0]['text'])) {
            // Check if content was blocked by safety filters
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'SAFETY') {
                throw new \Exception('Content was blocked by Gemini safety filters. Please try rephrasing your request.');
            }
            // Check if response was truncated due to token limit
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'MAX_TOKENS') {
                throw new \Exception('Gemini response was truncated due to token limit. Please try a shorter request or increase token limit.');
            }
            // Check if there are no candidates
            if (!isset($response['candidates']) || empty($response['candidates'])) {
                throw new \Exception('No response candidates from Gemini. The request may have been filtered.');
            }
            // Check if content exists but parts are missing
            if (isset($response['candidates'][0]['content']) && !isset($response['candidates'][0]['content']['parts'])) {
                throw new \Exception('Gemini response missing content parts. The response may be incomplete.');
            }
            throw new \Exception('Invalid response format from Gemini');
        }

        $content = trim($response['candidates'][0]['content']['parts'][0]['text']);
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in Gemini response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $data = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON in Gemini response: ' . esc_html(json_last_error_msg()));
        }

        return [
            'optimized_data' => $data['optimized_data'] ?? [],
            'analysis' => sanitize_textarea_field($data['analysis'] ?? ''),
            'suggestions' => array_map('sanitize_text_field', $data['suggestions'] ?? []),
            'score' => absint($data['score'] ?? 0),
            'generated_at' => current_time('mysql'),
            'provider' => 'gemini',
            'model' => $this->model,
            'tokens_used' => $response['usageMetadata']['totalTokenCount'] ?? 0,
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse homepage meta optimization response
     *
     * @param array $response Gemini API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_homepage_meta_response(array $response): array {
        if (!isset($response['candidates'][0]['content']['parts'][0]['text'])) {
            // Check if content was blocked by safety filters
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'SAFETY') {
                throw new \Exception('Content was blocked by Gemini safety filters. Please try rephrasing your request.');
            }
            // Check if response was truncated due to token limit
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'MAX_TOKENS') {
                throw new \Exception('Gemini response was truncated due to token limit. Please try a shorter request or increase token limit.');
            }
            // Check if there are no candidates
            if (!isset($response['candidates']) || empty($response['candidates'])) {
                throw new \Exception('No response candidates from Gemini. The request may have been filtered.');
            }
            // Check if content exists but parts are missing
            if (isset($response['candidates'][0]['content']) && !isset($response['candidates'][0]['content']['parts'])) {
                throw new \Exception('Gemini response missing content parts. The response may be incomplete.');
            }
            throw new \Exception('Invalid response format from Gemini');
        }

        $content = trim($response['candidates'][0]['content']['parts'][0]['text']);
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in Gemini response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $data = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON in Gemini response: ' . esc_html(json_last_error_msg()));
        }

        return [
            'optimized_data' => $data['optimized_data'] ?? [],
            'analysis' => sanitize_textarea_field($data['analysis'] ?? ''),
            'suggestions' => array_map('sanitize_text_field', $data['suggestions'] ?? []),
            'score' => absint($data['score'] ?? 0),
            'generated_at' => current_time('mysql'),
            'provider' => 'gemini',
            'model' => $this->model,
            'tokens_used' => $response['usageMetadata']['totalTokenCount'] ?? 0,
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse homepage hero optimization response
     *
     * @param array $response Gemini API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_homepage_hero_response(array $response): array {
        if (!isset($response['candidates'][0]['content']['parts'][0]['text'])) {
            // Check if content was blocked by safety filters
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'SAFETY') {
                throw new \Exception('Content was blocked by Gemini safety filters. Please try rephrasing your request.');
            }
            // Check if response was truncated due to token limit
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'MAX_TOKENS') {
                throw new \Exception('Gemini response was truncated due to token limit. Please try a shorter request or increase token limit.');
            }
            // Check if there are no candidates
            if (!isset($response['candidates']) || empty($response['candidates'])) {
                throw new \Exception('No response candidates from Gemini. The request may have been filtered.');
            }
            // Check if content exists but parts are missing
            if (isset($response['candidates'][0]['content']) && !isset($response['candidates'][0]['content']['parts'])) {
                throw new \Exception('Gemini response missing content parts. The response may be incomplete.');
            }
            throw new \Exception('Invalid response format from Gemini');
        }

        $content = trim($response['candidates'][0]['content']['parts'][0]['text']);
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in Gemini response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $data = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON in Gemini response: ' . esc_html(json_last_error_msg()));
        }

        return [
            'optimized_data' => $data['optimized_data'] ?? [],
            'analysis' => sanitize_textarea_field($data['analysis'] ?? ''),
            'suggestions' => array_map('sanitize_text_field', $data['suggestions'] ?? []),
            'score' => absint($data['score'] ?? 0),
            'generated_at' => current_time('mysql'),
            'provider' => 'gemini',
            'model' => $this->model,
            'tokens_used' => $response['usageMetadata']['totalTokenCount'] ?? 0,
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }

    /**
     * Parse LLMs.txt optimization response
     *
     * @param array $response Gemini API response
     * @return array Parsed optimization data
     * @throws \Exception If parsing fails
     */
    private function parse_llms_txt_response(array $response): array {
        if (!isset($response['candidates'][0]['content']['parts'][0]['text'])) {
            // Check if content was blocked by safety filters
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'SAFETY') {
                throw new \Exception('Content was blocked by Gemini safety filters. Please try rephrasing your request.');
            }
            // Check if response was truncated due to token limit
            if (isset($response['candidates'][0]['finishReason']) && $response['candidates'][0]['finishReason'] === 'MAX_TOKENS') {
                throw new \Exception('Gemini response was truncated due to token limit. Please try a shorter request or increase token limit.');
            }
            // Check if there are no candidates
            if (!isset($response['candidates']) || empty($response['candidates'])) {
                throw new \Exception('No response candidates from Gemini. The request may have been filtered.');
            }
            // Check if content exists but parts are missing
            if (isset($response['candidates'][0]['content']) && !isset($response['candidates'][0]['content']['parts'])) {
                throw new \Exception('Gemini response missing content parts. The response may be incomplete.');
            }
            throw new \Exception('Invalid response format from Gemini');
        }

        $content = trim($response['candidates'][0]['content']['parts'][0]['text']);
        $ai_text = $content; // Store the raw AI-generated text (Content Brief pattern)

        // Extract JSON from response
        $json_start = strpos($content, '{');
        $json_end = strrpos($content, '}');

        if (false === $json_start || false === $json_end) {
            throw new \Exception('No valid JSON found in Gemini response');
        }

        $json_content = substr($content, $json_start, $json_end - $json_start + 1);
        $data = json_decode($json_content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON in Gemini response: ' . esc_html(json_last_error_msg()));
        }

        // Match the structure expected by AI Manager (same as OpenAI/Claude)
        return [
            'optimized_data' => [
                'site_name' => sanitize_text_field($data['optimized_data']['site_name'] ?? ''),
                'project_overview' => sanitize_textarea_field($data['optimized_data']['project_overview'] ?? ''),
                'key_features' => \ThinkRank\SEO\LLMs_Txt_Manager::normalize_ai_key_features($data['optimized_data']['key_features'] ?? ''),
                'architecture' => sanitize_textarea_field($data['optimized_data']['architecture'] ?? ''),
                'development_guidelines' => sanitize_textarea_field($data['optimized_data']['development_guidelines'] ?? ''),
                'ai_context' => sanitize_textarea_field($data['optimized_data']['ai_context'] ?? ''),
            ],
            'suggestions' => array_map('sanitize_text_field', $data['suggestions'] ?? []),
            'generated_at' => current_time('mysql'),
            'provider' => 'gemini',
            'model' => $this->model,
            'tokens_used' => $response['usageMetadata']['totalTokenCount'] ?? 0,
            '_ai_text' => $ai_text, // Store the raw AI-generated text (Content Brief pattern)
        ];
    }
}
