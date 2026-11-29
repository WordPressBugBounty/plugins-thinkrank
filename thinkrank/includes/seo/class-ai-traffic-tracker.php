<?php
/**
 * AI referral traffic + AI crawler tracking.
 *
 * AI platforms (ChatGPT, Perplexity, Gemini, Claude, Copilot…) send real human
 * visitors, but analytics tools misattribute much of it: the platforms strip
 * or rewrite referrers, so GA4 files a large share under "Direct". WordPress
 * serves its own pages, so — unlike a hosted storefront — the plugin IS in the
 * request path and can read the referrer first-party, with no pixel and no
 * JavaScript.
 *
 * That only holds while PHP renders the page. A full-page cache answers
 * before `template_redirect`, and ChatGPT's apps send no Referer at all, only
 * `utm_source=chatgpt.com` (#966). So a visit is classified on its Referer
 * and, failing that, its `utm_source`, and `Ai_Referral_Beacon` covers the
 * cached case: a few lines of inline script that report an AI landing only
 * when PHP did not already record it.
 *
 * What is stored (and deliberately nothing more): daily aggregate counters,
 * one row per (day, kind, source, path). Four kinds:
 *
 *   referral — a human pageview whose referrer host (or, failing that,
 *              utm_source) matched an AI platform
 *   crawler  — a request whose user agent matched a known AI crawler
 *   baseline — every human pageview PHP rendered (source 'all', no path),
 *              so the dashboard can say "AI referrals are N% of traffic"
 *              without Google
 *   recovered — an AI referral the beacon counted on a cached page (source
 *              'all', no path). Also counted as a referral, but not in the
 *              baseline: cached non-AI pageviews are never seen, so the share
 *              is computed from rendered pages only (#1588)
 *
 * No IPs, no raw user agents, no per-visit rows — nothing that identifies a
 * visitor. That keeps the table small and the feature clean under
 * wordpress.org privacy expectations. The only cookie is the beacon's
 * two-minute marker on an AI-referred response, which holds the landing path
 * (see Ai_Referral_Beacon); its rate limiter keeps a hashed client key for at
 * most an hour.
 *
 * @package ThinkRank\SEO
 * @since 1.27.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

use DateTimeImmutable;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Records AI referrals/crawlers and serves the dashboard summary.
 */
class Ai_Traffic_Tracker {

    /**
     * Cron hook for pruning old aggregate rows.
     */
    private const PRUNE_HOOK = 'thinkrank_ai_traffic_prune';

    /**
     * Object-cache group for the buffered hit counters.
     */
    private const COUNTER_GROUP = 'thinkrank_traffic';

    /**
     * Key prefix for those counters.
     */
    private const COUNTER_PREFIX = 'tr_traffic_';

    /**
     * Flush a bucket once it has this many buffered hits.
     */
    private const FLUSH_AT = 50;

    /**
     * ...or once its oldest buffered hit is this many seconds old, so a quiet
     * site still records its traffic.
     */
    private const FLUSH_AFTER = 300;

    /**
     * Seconds a drain lock lives if the request holding it dies mid-drain, so
     * one crashed request cannot stop a bucket draining for good.
     *
     * @since 2.22.1
     */
    private const DRAIN_LOCK_TTL = 30;

    /**
     * Cron hook that drains buckets nobody hit again. bump() only checks the
     * flush bounds when a hit lands, so a bucket that got one hit and then no
     * more used to wait for good (#1585).
     *
     * @since 2.22.1
     */
    private const FLUSH_HOOK = 'thinkrank_ai_traffic_flush';

    /**
     * Key of the counter that numbers pending-bucket entries. Each bucket that
     * goes from empty to one hit takes the next number and stores who it is
     * under INDEX_PREFIX . number, so the flush can find it again: an object
     * cache cannot list its keys. Numbering keeps registration lock-free.
     *
     * @since 2.22.1
     */
    private const INDEX_SEQ = 'tr_traffic_index_seq';

    /**
     * Key holding the last index number the flush has handled.
     *
     * @since 2.22.1
     */
    private const INDEX_CURSOR = 'tr_traffic_index_cursor';

    /**
     * Key prefix for one pending-bucket entry.
     *
     * @since 2.22.1
     */
    private const INDEX_PREFIX = 'tr_traffic_index_';

    /**
     * Key of the lock that lets one flush run at a time.
     *
     * @since 2.22.1
     */
    private const FLUSH_LOCK = 'tr_traffic_flush_lock';

    /**
     * Index entries one flush works through, so a backlog is drained over a
     * few runs rather than in one long request.
     *
     * @since 2.22.1
     */
    private const FLUSH_BATCH = 500;

    /**
     * Days of history to keep. The dashboard reads 30; keep 6 months so a
     * longer range is possible later without changing collection.
     */
    private const RETENTION_DAYS = 180;

    /**
     * Landing pages listed under each platform, and in the all-platform list.
     */
    private const PAGES_PER_PLATFORM = 10;

    /**
     * Transient prefix for the landing-page lists, one entry per range.
     */
    private const LANDING_CACHE_PREFIX = 'thinkrank_ai_landing_';

    /**
     * `template_redirect` priority record() runs at: after core's
     * redirect_canonical() and wp_old_slug_redirect() (10), WooCommerce's
     * product canonical redirect (5), ThinkRank's permalink and author
     * redirects and Pro's redirections, so a request that redirects is never
     * counted and the page it lands on is, once (#1546).
     *
     * @since 2.21.1
     */
    public const RECORD_PRIORITY = PHP_INT_MAX;

    /**
     * Whether this request reached `template_redirect` priority 1, where
     * record() used to run. A handler that serves its own response and exits
     * after that (llms.txt, sitemaps, Markdown for AI) is still counted, on
     * shutdown, as it always was.
     *
     * @var bool
     */
    private bool $armed = false;

    /**
     * Whether record() has run for this request.
     *
     * @var bool
     */
    private bool $recorded = false;

    /**
     * Referrer host fragments → platform slug. Checked with substring match
     * against the referrer host, so subdomains are covered.
     *
     * @var array<string, string>
     */
    private const REFERRER_PLATFORMS = [
        'chatgpt.com'           => 'chatgpt',
        'chat.openai.com'       => 'chatgpt',
        'perplexity.ai'         => 'perplexity',
        'pplx.ai'               => 'perplexity',
        'gemini.google.com'     => 'gemini',
        'bard.google.com'       => 'gemini',
        'claude.ai'             => 'claude',
        'copilot.microsoft.com' => 'copilot',
        'meta.ai'               => 'meta-ai',
        'you.com'               => 'you',
        'poe.com'               => 'poe',
        'grok.com'              => 'grok',
        'x.ai'                  => 'grok',
        'chat.mistral.ai'       => 'mistral',
        'chat.deepseek.com'     => 'deepseek',
        'kimi.com'              => 'kimi',
    ];

    /**
     * Bare `utm_source` values → platform slug, for platforms that tag their
     * outbound links with a name rather than a host. A host-shaped value
     * (`utm_source=chatgpt.com`) is matched against REFERRER_PLATFORMS
     * instead, so this only lists the names. Kept to names no ordinary
     * campaign would use: `you` and `poe` are left out for that reason.
     *
     * @since 2.15.0
     *
     * @var array<string, string>
     */
    private const UTM_SOURCES = [
        'chatgpt'    => 'chatgpt',
        'perplexity' => 'perplexity',
        'gemini'     => 'gemini',
        'claude'     => 'claude',
        'copilot'    => 'copilot',
        'grok'       => 'grok',
        'deepseek'   => 'deepseek',
        'mistral'    => 'mistral',
        'kimi'       => 'kimi',
    ];

    /**
     * Wire the front-end recorder and the retention cron.
     *
     * @return void
     */
    public function init(): void {
        // Record last, once every redirect on this hook has had its turn: a
        // canonical redirect used to be counted, and then its target again.
        add_action('template_redirect', [$this, 'arm'], 1);
        add_action('template_redirect', [$this, 'record'], self::RECORD_PRIORITY);
        add_action('shutdown', [$this, 'record_early_exit'], 0);

        // Cache hits never reach record(); the beacon reports those (#966).
        (new Ai_Referral_Beacon($this))->init();

        add_action(self::PRUNE_HOOK, [$this, 'prune']);
        add_action(self::FLUSH_HOOK, [$this, 'flush_pending']);
        if (!wp_next_scheduled(self::PRUNE_HOOK)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', self::PRUNE_HOOK);
        }
    }

    /**
     * Referrer host → platform slug, after the extension filter.
     *
     * The one platform map: the referrer check, the `utm_source` check, the
     * client-side beacon and Pro's revenue attribution all read it, so they
     * cannot disagree about which hosts are AI platforms.
     *
     * @since 2.15.0
     *
     * @return array<string, string>
     */
    public static function referrer_platforms(): array {
        /**
         * Filters the referrer hosts recognised as AI platforms.
         *
         * Keys are hosts, matched exactly or as a parent domain (`perplexity.ai`
         * also matches `www.perplexity.ai`); values are platform slugs. A slug
         * ThinkRank Pro does not know is counted as traffic but never credited
         * with revenue.
         *
         * @since 2.15.0
         *
         * @param array<string, string> $platforms Host => platform slug.
         */
        $platforms = apply_filters('thinkrank_ai_referrer_platforms', self::REFERRER_PLATFORMS);

        return self::clean_map(is_array($platforms) ? $platforms : self::REFERRER_PLATFORMS, true);
    }

    /**
     * Bare `utm_source` name → platform slug, after the extension filter.
     *
     * @since 2.15.0
     *
     * @return array<string, string>
     */
    public static function utm_sources(): array {
        /**
         * Filters the bare `utm_source` names recognised as AI platforms.
         *
         * Matched exactly and case-insensitively. Host-shaped values such as
         * `chatgpt.com` need no entry here: they are matched against the
         * referrer hosts.
         *
         * @since 2.15.0
         *
         * @param array<string, string> $sources utm_source value => platform slug.
         */
        $sources = apply_filters('thinkrank_ai_utm_sources', self::UTM_SOURCES);

        return self::clean_map(is_array($sources) ? $sources : self::UTM_SOURCES, false);
    }

    /**
     * Drop map entries that could not match or could not be stored.
     *
     * @param array $map     Raw key => slug map.
     * @param bool  $is_host Whether keys are hosts (dots allowed) or names.
     * @return array<string, string>
     */
    private static function clean_map(array $map, bool $is_host): array {
        $clean   = [];
        $pattern = $is_host ? '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/' : '/^[a-z0-9._-]+$/';

        foreach ($map as $key => $slug) {
            $key  = strtolower(trim((string) $key));
            $slug = sanitize_key((string) $slug);

            if ('' === $slug || 1 !== preg_match($pattern, $key)) {
                continue;
            }

            $clean[$key] = substr($slug, 0, 191);
        }

        return $clean;
    }

    /**
     * Classify a host against the referrer map.
     *
     * @param string $host Lower-case host.
     * @return string|null
     */
    private static function classify_host(string $host): ?string {
        if ('' === $host) {
            return null;
        }

        foreach (self::referrer_platforms() as $fragment => $slug) {
            // Suffix match on the host so evil.com/?q=claude.ai can't spoof
            // via path, and subdomains (www.perplexity.ai) still match.
            if ($host === $fragment || str_ends_with($host, '.' . $fragment)) {
                return $slug;
            }
        }

        return null;
    }

    /**
     * Classify a referrer URL as an AI platform.
     *
     * @param string $referrer Full referrer URL (may be empty).
     * @return string|null Platform slug, or null when not an AI platform.
     */
    public static function classify_referrer(string $referrer): ?string {
        if ('' === $referrer) {
            return null;
        }

        return self::classify_host(strtolower((string) wp_parse_url($referrer, PHP_URL_HOST)));
    }

    /**
     * Classify a `utm_source` value as an AI platform.
     *
     * A host-shaped value (`chatgpt.com`, `https://www.perplexity.ai/`) is
     * matched like a referrer host; anything else must be one of the bare
     * names in utm_sources(). Never a substring match, so a campaign called
     * `chatgpt-ads-test` is not counted.
     *
     * Mirrored by the inline script in Ai_Referral_Beacon; change both.
     *
     * @since 2.15.0
     *
     * @param string $utm_source Raw `utm_source` value (may be empty).
     * @return string|null Platform slug, or null when not an AI platform.
     */
    public static function classify_utm_source(string $utm_source): ?string {
        $value = strtolower(trim($utm_source));
        if ('' === $value || strlen($value) > 200) {
            return null;
        }

        $host = $value;
        $pos  = strpos($host, '://');
        if (false !== $pos) {
            $host = substr($host, $pos + 3);
        }
        $host = explode('/', $host)[0];

        $platform = self::classify_host($host);
        if (null !== $platform) {
            return $platform;
        }

        return self::utm_sources()[$value] ?? null;
    }

    /**
     * Classify a visit: its referrer first, then its `utm_source`.
     *
     * The `utm_source` fallback applies when the referrer is missing or is not
     * an AI platform: ChatGPT's mobile apps and many in-app browsers send no
     * Referer, but tag the link with `utm_source=chatgpt.com`.
     *
     * @since 2.15.0
     *
     * @param string $referrer   Referrer URL (may be empty).
     * @param string $utm_source `utm_source` value (may be empty).
     * @return string|null Platform slug, or null when not an AI visit.
     */
    public static function classify_visit(string $referrer, string $utm_source): ?string {
        return self::classify_referrer($referrer) ?? self::classify_utm_source($utm_source);
    }

    /**
     * Classify a user agent as an AI crawler.
     *
     * The agent list is `AI_Crawlers`, shared with the robots.txt panel — the
     * two must agree about which bots exist, or a site blocks a crawler it is
     * not counting (#657).
     *
     * @param string $user_agent Raw user agent (may be empty).
     * @return string|null Crawler slug, or null when not a known AI crawler.
     */
    public static function classify_crawler(string $user_agent): ?string {
        if ('' === $user_agent) {
            return null;
        }

        // Token order is significant and owned by the registry: the first
        // token found wins, so `Claude-SearchBot` has to be tested before
        // `ClaudeBot`. See AI_Crawlers::AGENTS.
        foreach (AI_Crawlers::token_map() as $fragment => $slug) {
            if (false !== stripos($user_agent, $fragment)) {
                return $slug;
            }
        }

        return null;
    }

    /**
     * Note that this request reached the point record() used to run at.
     *
     * @since 2.21.1
     *
     * @return void
     */
    public function arm(): void {
        $this->armed = true;
    }

    /**
     * Record a request that ended before record()'s own priority.
     *
     * A handler after priority 1 that serves a response and exits (llms.txt,
     * a sitemap, Markdown for AI) was counted when record() ran at priority 1,
     * and still is. One that redirected was counted too, and the page it led
     * to again; that one is skipped now, and the target page counts it.
     *
     * @since 2.21.1
     *
     * @return void
     */
    public function record_early_exit(): void {
        if (!$this->armed || $this->recorded || self::response_is_redirect()) {
            return;
        }

        $this->record();
    }

    /**
     * Whether this response is a redirect.
     *
     * @return bool
     */
    private static function response_is_redirect(): bool {
        $status = http_response_code();
        if (is_int($status) && $status >= 300 && $status < 400) {
            return true;
        }

        foreach (headers_list() as $header) {
            if (0 === stripos($header, 'location:')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record the current front-end request into the daily aggregates.
     *
     * Runs once per request, at RECORD_PRIORITY on `template_redirect`, or on
     * shutdown for a request that exited earlier without redirecting.
     *
     * @return void
     */
    public function record(): void {
        if ($this->recorded) {
            return;
        }
        $this->recorded = true;

        if (is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }
        if (is_feed() || is_preview() || is_robots() || is_404()) {
            return;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ('GET' !== $method) {
            return;
        }

        $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) wp_unslash($_SERVER['HTTP_USER_AGENT']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- classified, never stored raw.

        // AI crawler: count it and stop — a bot is not part of the human
        // baseline and has no meaningful referrer.
        $bot = self::classify_crawler($user_agent);
        if (null !== $bot) {
            $this->bump('crawler', $bot);
            return;
        }

        // Editors/admins browsing their own site would skew small sites.
        if (is_user_logged_in() && current_user_can('edit_posts')) {
            return;
        }

        $this->bump('baseline', 'all');

        $referrer = isset($_SERVER['HTTP_REFERER']) ? (string) wp_unslash($_SERVER['HTTP_REFERER']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- classified, never stored raw.
        $utm      = isset($_GET['utm_source']) && is_string($_GET['utm_source']) ? (string) wp_unslash($_GET['utm_source']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- a public link parameter, classified and never stored raw.
        $platform = self::classify_visit($referrer, $utm);
        if (null !== $platform) {
            $this->bump('referral', $platform, $this->current_path());

            // This request was rendered by PHP and is now counted. Tell the
            // page's beacon so it does not count it a second time.
            Ai_Referral_Beacon::mark_recorded($this->request_path());
        }
    }

    /**
     * Record an AI referral that PHP did not see when the page was served.
     *
     * Called by Ai_Referral_Beacon once it has classified the visit itself.
     * The visit counts as a referral and as 'recovered', but not into the
     * baseline (#1588). A cached page sends a beacon only for an AI visit, so
     * the other visits to cached pages are never counted. Adding the
     * recovered visit to the baseline made the share compare all AI visits
     * with a fraction of the rest: 10 cached AI visits beside 990 cached
     * other visits read as 100%. summary() takes recovered visits back out
     * of the share, so both sides of it count pages PHP rendered.
     *
     * @since 2.15.0
     *
     * @param string $platform Platform slug from classify_visit().
     * @param string $path     Landing path, or '' to count the visit for its
     *                         platform without a landing page (since 2.21.2,
     *                         for a path that is not a public page, #1545).
     * @return void
     */
    public function record_referral(string $platform, string $path): void {
        $platform = sanitize_key($platform);
        if ('' === $platform) {
            return;
        }

        $this->bump('recovered', 'all');
        $this->bump('referral', $platform, substr($path, 0, 191));
    }

    /**
     * Record a page served as Markdown to an AI agent.
     *
     * Called by Pro's Markdown for AI feature at serve time. Lives here rather
     * than in Pro because this class owns the aggregate table; Pro owning a
     * second writer to it would couple the schema to two repos.
     *
     * @param string $source Crawler slug when the agent is a known AI crawler,
     *                       'header' for Accept-negotiated requests, 'link' for
     *                       ?format=markdown / .md URLs.
     * @param string $path   Path of the post served.
     * @return void
     */
    public function record_served_markdown(string $source, string $path = ''): void {
        $source = sanitize_key($source);
        if ('' === $source) {
            $source = 'other';
        }
        $this->bump('markdown', $source, substr($path, 0, 191));
    }

    /**
     * Total Markdown-for-AI responses served in the last N days.
     *
     * @param int $days Range in days (bounded 1–180).
     * @return int
     */
    public function served_markdown_count(int $days = 30): int {
        global $wpdb;

        $this->flush_pending();

        $days  = max(1, min(self::RETENTION_DAYS, $days));
        $table = $wpdb->prefix . 'thinkrank_ai_traffic';
        // Same clock as write_bucket(), and counted in calendar days so a
        // DST transition inside the window does not move the boundary.
        $since = $this->day_key_offset($days);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- read-only aggregate over our own table.
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(hits), 0) FROM {$table} WHERE kind = 'markdown' AND day >= %s",
                $since
            )
        );
        // phpcs:enable
    }

    /**
     * The current request path, normalized for the aggregate key.
     *
     * @return string
     */
    private function current_path(): string {
        return substr($this->request_path(), 0, 191);
    }

    /**
     * The current request path, untruncated, as the browser sent it.
     *
     * @return string
     */
    private function request_path(): string {
        $uri  = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- reduced to its path component below.
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        if ('' === $path) {
            $path = '/';
        }
        return $path;
    }

    /**
     * Increment one daily aggregate bucket.
     *
     * @param string $kind   'referral' | 'crawler' | 'baseline'.
     * @param string $source Platform/bot slug, or 'all' for baseline.
     * @param string $path   Landing path (referrals only).
     * @return void
     */
    private function bump(string $kind, string $source, string $path = ''): void {
        // Without a persistent object cache there is nowhere to buffer, so keep
        // the direct write rather than counting into per-request memory that is
        // thrown away — that would lose hits outright.
        if (!wp_using_ext_object_cache()) {
            $this->write_bucket($kind, $source, $path, 1);

            return;
        }

        // With one, buffer and flush in batches. The unique key is
        // (day, kind, source, path), so all baseline traffic funnels into a
        // single row per day: InnoDB took an exclusive row lock on it for every
        // visitor, serialising concurrent anonymous traffic, and made every
        // pageview a write even when the response was fully cacheable (#402).
        //
        // The bucket carries the visit's site-local date and hands it to the
        // write. An undated bucket was written with the date of whichever
        // request flushed it, so a hit buffered before midnight landed on the
        // next day, or days later on a quiet page (#1586).
        $day    = $this->day_key();
        $bucket = $this->bucket_key($day, $kind, $source, $path);
        $since  = $bucket . '_since';

        $hits = wp_cache_incr($bucket, 1, self::COUNTER_GROUP);

        if (false === $hits) {
            // wp_cache_add() is atomic. When another request created the
            // bucket between our increment and our add, the add is refused,
            // so count into theirs rather than dropping this hit (#1587).
            $hits = wp_cache_add($bucket, 1, self::COUNTER_GROUP, 0)
                ? 1
                : wp_cache_incr($bucket, 1, self::COUNTER_GROUP);
            wp_cache_add($since, time(), self::COUNTER_GROUP, 0);

            // Evicted again in between: write the hit straight through.
            if (false === $hits) {
                $this->write_bucket($kind, $source, $path, 1, $day);

                return;
            }
        }

        // The first hit of a window, maybe of a new day: land what an earlier
        // day left in this kind/source/path, under that day's date. Then note
        // the bucket, which just went from empty to one hit, so the flush
        // timer drains it even if no other hit ever lands here (#1585).
        if (1 === (int) $hits) {
            $this->drain_earlier_day($day, $kind, $source, $path);
            $this->register_pending($bucket, $kind, $source, $path, $day);
        }

        $started = (int) wp_cache_get($since, self::COUNTER_GROUP);

        // Flush on either bound, so a busy site writes rarely and a quiet one
        // still lands its hits — an eviction can cost at most one window.
        if ((int) $hits < self::FLUSH_AT && $started > 0 && (time() - $started) < self::FLUSH_AFTER) {
            return;
        }

        // An earlier day whose write failed is retried with this window.
        if (1 !== (int) $hits) {
            $this->drain_earlier_day($day, $kind, $source, $path);
        }

        $this->drain($kind, $source, $path, $bucket, $since, $day);
    }

    /**
     * The counter key of one bucket: one visit date, kind, source and path.
     *
     * @since 2.22.1
     *
     * @param string $day    Site-local visit date, `Y-m-d`.
     * @param string $kind   'referral' | 'crawler' | 'baseline' | 'markdown' | 'recovered'.
     * @param string $source Platform/bot slug, or 'all' for baseline.
     * @param string $path   Landing path (referrals only).
     * @return string
     */
    private function bucket_key(string $day, string $kind, string $source, string $path): string {
        return self::COUNTER_PREFIX . md5($day . '|' . $kind . '|' . $source . '|' . $path);
    }

    /**
     * Drain the bucket an earlier day left for this kind/source/path.
     *
     * A dated bucket gets no more hits once its day is over, so the next
     * day's first hit drains it, as the old undated bucket was drained by
     * that hit, but now under the date its hits happened on. A small marker
     * per kind/source/path remembers which day's bucket is open, so a gap of
     * several quiet days is covered too. With no marker yet, the bucket left
     * by a version that did not date its buckets is drained instead: its
     * visit dates were never kept, so it lands on today, as it always did.
     *
     * @since 2.22.1
     *
     * @param string $day    Today's site-local date, `Y-m-d`.
     * @param string $kind   'referral' | 'crawler' | 'baseline' | 'markdown' | 'recovered'.
     * @param string $source Platform/bot slug, or 'all' for baseline.
     * @param string $path   Landing path (referrals only).
     * @return void
     */
    private function drain_earlier_day(string $day, string $kind, string $source, string $path): void {
        $legacy = self::COUNTER_PREFIX . md5($kind . '|' . $source . '|' . $path);
        $marker = $legacy . '_day';
        $open   = wp_cache_get($marker, self::COUNTER_GROUP, true);

        if ($open === $day) {
            return;
        }

        if (is_string($open) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $open)) {
            $old = $this->bucket_key($open, $kind, $source, $path);
            $this->drain($kind, $source, $path, $old, $old . '_since', $open);
        } else {
            $old = $legacy;
            $this->drain($kind, $source, $path, $old, $old . '_since', $day);
        }

        // Keep pointing at the earlier day while its hits are still pending
        // (a failed write, or another request mid-drain), so the next window
        // retries it rather than stranding it.
        if ((int) wp_cache_get($old, self::COUNTER_GROUP, true) > 0) {
            return;
        }

        // The earlier day is written in full, and no request counts into a
        // past day, so its keys are never read again. Drop them: dated
        // buckets would otherwise leave a counter and a window stamp behind
        // for every kind/source/path on every day, for good, on an object
        // cache that does not expire keys (Redis Object Cache's default).
        wp_cache_delete($old, self::COUNTER_GROUP);
        wp_cache_delete($old . '_since', self::COUNTER_GROUP);

        wp_cache_set($marker, $day, self::COUNTER_GROUP, 0);
    }

    /**
     * Move a bucket's buffered hits to its table row, exactly once.
     *
     * Every request past a flush bound lands here, often several at once on a
     * busy site. Each used to write the count its own increment returned and
     * then zero the bucket, so two requests at 50 and 51 wrote 101 hits for 51,
     * and a hit counted between one request's read and its reset was wiped
     * (#1587). Now one request at a time drains, under a lock taken with the
     * atomic wp_cache_add(), and it takes out only what it read with an atomic
     * decrement, so hits counted while it writes stay in the bucket for the
     * next drain. A failed write puts its hits back.
     *
     * @since 2.22.1
     *
     * @param string $kind   'referral' | 'crawler' | 'baseline'.
     * @param string $source Platform/bot slug, or 'all' for baseline.
     * @param string $path   Landing path (referrals only).
     * @param string $bucket The bucket's counter key.
     * @param string $since  The key holding when its window opened.
     * @param string $day    Site-local date the bucket's hits happened on.
     * @return void
     */
    private function drain(string $kind, string $source, string $path, string $bucket, string $since, string $day): void {
        $lock = $bucket . '_lock';

        // Another request is draining this bucket. This hit is already in the
        // counter, so that drain or the next one writes it.
        if (!wp_cache_add($lock, 1, self::COUNTER_GROUP, self::DRAIN_LOCK_TTL)) {
            return;
        }

        $hits = (int) wp_cache_get($bucket, self::COUNTER_GROUP, true);

        if ($hits > 0) {
            wp_cache_decr($bucket, $hits, self::COUNTER_GROUP);

            if ($this->write_bucket($kind, $source, $path, $hits, $day)) {
                wp_cache_set($since, time(), self::COUNTER_GROUP, 0);
            } elseif (false === wp_cache_incr($bucket, $hits, self::COUNTER_GROUP) && !wp_cache_add($bucket, $hits, self::COUNTER_GROUP, 0)) {
                // Put the batch back. Its window stays open, so the next hit
                // retries the write.
                wp_cache_incr($bucket, $hits, self::COUNTER_GROUP);
            }

            // Hits that landed while this drain ran, or a batch put back
            // after a failed write, never took the bucket from empty to one,
            // so they were not noted for the flush timer. Note them now.
            if ((int) wp_cache_get($bucket, self::COUNTER_GROUP, true) > 0) {
                $this->register_pending($bucket, $kind, $source, $path, $day);
            }
        }

        wp_cache_delete($lock, self::COUNTER_GROUP);
    }

    /**
     * Note a bucket that holds pending hits, and make sure a flush is due.
     *
     * An index entry lives as long as the bucket it points at: no expiry,
     * like the bucket itself. An entry that expired while its bucket kept a
     * hit would strand that hit again whenever no request ran WP-Cron and
     * nobody opened AI Insights for a while.
     *
     * What keeps the index from growing without a flush is the bucket's
     * `_noted` marker, which holds the number of its pending entry. While
     * that entry is still in the index, nothing new is written, so the index
     * holds at most about one entry per bucket however many times hits drain
     * it. An entry the cache lost (an eviction, a reset count) no longer
     * answers at the marker's number, so the bucket is noted afresh. Two
     * requests noting the same bucket at once can still both write an entry;
     * that costs one extra drain of an empty bucket, which writes nothing.
     *
     * @since 2.22.1
     *
     * The entry keeps the bucket's key and visit date as well as who it is,
     * since a bucket is dated (#1586) and the flush can't work out an earlier
     * day's key, or the key of a bucket left by a version that did not date
     * its buckets, from kind, source and path alone.
     *
     * @param string $bucket The bucket's counter key.
     * @param string $kind   'referral' | 'crawler' | 'baseline' | 'markdown' | 'recovered'.
     * @param string $source Platform/bot slug, or 'all' for baseline.
     * @param string $path   Landing path (referrals only).
     * @param string $day    Site-local date the bucket's hits happened on.
     * @return void
     */
    private function register_pending(string $bucket, string $kind, string $source, string $path, string $day): void {
        $noted  = $bucket . '_noted';
        $marker = (int) wp_cache_get($noted, self::COUNTER_GROUP, true);

        if ($marker > 0 && false !== wp_cache_get(self::INDEX_PREFIX . $marker, self::COUNTER_GROUP, true)) {
            // Already in the index and not drained yet.
            $this->schedule_flush();

            return;
        }

        $number = wp_cache_incr(self::INDEX_SEQ, 1, self::COUNTER_GROUP);

        if (false === $number) {
            if (wp_cache_add(self::INDEX_SEQ, 1, self::COUNTER_GROUP, 0)) {
                // A fresh count starts again at 1, so a cursor from before
                // it was lost would skip every new entry.
                wp_cache_delete(self::INDEX_CURSOR, self::COUNTER_GROUP);
                $number = 1;
            } else {
                $number = wp_cache_incr(self::INDEX_SEQ, 1, self::COUNTER_GROUP);
            }
        }

        if (false !== $number) {
            wp_cache_set(self::INDEX_PREFIX . (int) $number, [$kind, $source, $path, $day, $bucket], self::COUNTER_GROUP, 0);
            wp_cache_set($noted, (int) $number, self::COUNTER_GROUP, 0);
        }

        $this->schedule_flush();
    }

    /**
     * Queue one flush, a window from now, unless one is already queued.
     *
     * A single event rather than a recurring one: a site with no buffered
     * traffic gets no cron runs, and no custom recurrence is needed.
     *
     * @since 2.22.1
     *
     * @return void
     */
    private function schedule_flush(): void {
        if (!wp_next_scheduled(self::FLUSH_HOOK)) {
            wp_schedule_single_event(time() + self::FLUSH_AFTER, self::FLUSH_HOOK);
        }
    }

    /**
     * Write every noted bucket's pending hits to the table.
     *
     * Runs on the flush timer and before the dashboard reads the table, so a
     * hit reaches the report within one window even when nothing else lands
     * on its bucket (#1585). Each bucket goes through drain(), so this never
     * double-counts against a request draining the same bucket.
     *
     * @since 2.22.1
     *
     * @return void
     */
    public function flush_pending(): void {
        if (!wp_using_ext_object_cache()) {
            return;
        }

        if (!wp_cache_add(self::FLUSH_LOCK, 1, self::COUNTER_GROUP, self::DRAIN_LOCK_TTL * 2)) {
            return;
        }

        $last   = (int) wp_cache_get(self::INDEX_SEQ, self::COUNTER_GROUP, true);
        $cursor = (int) wp_cache_get(self::INDEX_CURSOR, self::COUNTER_GROUP, true);

        // The count was lost and started again below where the cursor stood.
        if ($cursor > $last) {
            $cursor = 0;
        }

        $end  = min($last, $cursor + self::FLUSH_BATCH);
        $done = [];

        for ($number = $cursor + 1; $number <= $end; $number++) {
            $key   = self::INDEX_PREFIX . $number;
            $entry = wp_cache_get($key, self::COUNTER_GROUP, true);
            wp_cache_delete($key, self::COUNTER_GROUP);

            if (!is_array($entry)) {
                continue;
            }

            $entry = array_map('strval', array_values($entry));

            if (5 === count($entry)) {
                [$kind, $source, $path, $day, $bucket] = $entry;
            } elseif (3 === count($entry)) {
                // An entry noted before buckets were dated points at the
                // undated bucket, whose visit dates were never kept.
                [$kind, $source, $path] = $entry;
                $day                    = $this->day_key();
                $bucket                 = self::COUNTER_PREFIX . md5($kind . '|' . $source . '|' . $path);
            } else {
                continue;
            }

            // This entry is handled, so the bucket's next pending hit has to
            // be noted again. A marker already pointing at a newer entry is
            // left for that entry.
            if ($number === (int) wp_cache_get($bucket . '_noted', self::COUNTER_GROUP, true)) {
                wp_cache_delete($bucket . '_noted', self::COUNTER_GROUP);
            }

            if (isset($done[$bucket])) {
                continue;
            }
            $done[$bucket] = true;

            $this->drain($kind, $source, $path, $bucket, $bucket . '_since', $day);
        }

        wp_cache_set(self::INDEX_CURSOR, $end, self::COUNTER_GROUP, 0);
        wp_cache_delete(self::FLUSH_LOCK, self::COUNTER_GROUP);

        // A backlog past this batch, or buckets noted again while it ran.
        if ((int) wp_cache_get(self::INDEX_SEQ, self::COUNTER_GROUP, true) > $end) {
            $this->schedule_flush();
        }
    }

    /**
     * Add hits to a bucket's row.
     *
     * @since 2.0.1
     *
     * @param string $kind   'referral' | 'crawler' | 'baseline'.
     * @param string $source Platform/bot slug, or 'all' for baseline.
     * @param string $path   Landing path (referrals only).
     * @param int    $hits   How many hits to add.
     * @param string $day    Site-local date the hits happened on, `Y-m-d`
     *                       (since 2.22.1). Empty for today.
     * @return bool False when the database refused the write.
     */
    private function write_bucket(string $kind, string $source, string $path, int $hits, string $day = ''): bool {
        if ($hits < 1) {
            return true;
        }

        if ('' === $day) {
            $day = $this->day_key();
        }

        // `day` is the SITE-LOCAL date (see day_key()), not UTC. The column is
        // a bare `date` with no zone attached, so the clock that writes it is
        // the only thing that gives it meaning — and these keys reach the user
        // as the trend chart's dates, where the site's own calendar is what
        // they expect to read.
        //
        // Every range boundary and retention cutoff must be derived with
        // day_key() too. A gmdate() boundary against these rows drifts by a
        // day for part of every day on a non-UTC site.

        global $wpdb;

        $table = $wpdb->prefix . 'thinkrank_ai_traffic';

        // Aggregate counter upsert; the unique key is the bucket.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- aggregate counter upsert; table name is prefix-derived.
        $written = $wpdb->query(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a literal, and every value is passed as a placeholder replacement.
            $wpdb->prepare(
                "INSERT INTO {$table} (day, kind, source, path, hits) VALUES (%s, %s, %s, %s, %d)
                 ON DUPLICATE KEY UPDATE hits = hits + %d",
                $day,
                $kind,
                $source,
                $path,
                $hits,
                $hits
            )
        );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        return false !== $written;
    }

    /**
     * The site-local date key for an instant, matching write_bucket().
     *
     * Every consumer of the `day` column goes through this, so the read side
     * cannot drift onto a different calendar from the write side.
     *
     * @param int|null $timestamp Unix timestamp, or null for now.
     * @return string `Y-m-d` on the site's clock.
     */
    private function day_key(?int $timestamp = null): string {
        return wp_date('Y-m-d', $timestamp ?? time());
    }

    /**
     * Midday on a given site-local date.
     *
     * Midday, not midnight: a handful of zones start DST at 00:00, so
     * midnight on a transition date can be a time that does not exist and
     * PHP quietly rolls it forward. Noon is never inside a DST gap, so
     * every date in the year is representable.
     *
     * @param string $day `Y-m-d` on the site's clock.
     * @return DateTimeImmutable
     */
    private function local_noon(string $day): DateTimeImmutable {
        return new DateTimeImmutable($day . ' 12:00:00', wp_timezone());
    }

    /**
     * The site-local date key N *calendar* days before today.
     *
     * Not `time() - N * DAY_IN_SECONDS`: a fixed 86400-second step is not a
     * day on a clock that shifts. Around a DST transition that arithmetic
     * lands an hour early or late, which moves the date for the hour either
     * side of midnight.
     *
     * @param int $days_ago Whole days back.
     * @return string `Y-m-d`.
     */
    private function day_key_offset(int $days_ago): string {
        return $this->local_noon($this->day_key())
            ->modify('-' . max(0, $days_ago) . ' day')
            ->format('Y-m-d');
    }

    /**
     * Every site-local date from $from to $to inclusive.
     *
     * Walks the calendar rather than stepping by 86400 seconds, so a DST
     * transition inside the range neither duplicates a date nor skips one.
     * Skipping one used to drop that day's referrals out of the trend while
     * they stayed in the totals.
     *
     * @param string $from `Y-m-d`, inclusive.
     * @param string $to   `Y-m-d`, inclusive.
     * @return string[] Ordered, contiguous date keys.
     */
    private function day_range(string $from, string $to): array {
        $cursor = $this->local_noon($from);
        $end    = $this->local_noon($to);

        $days = [];
        // Bounded by the caller's window (<= RETENTION_DAYS), with headroom
        // so a malformed pair can never spin here.
        $guard = self::RETENTION_DAYS + 2;
        $steps = 0;
        while ($cursor <= $end && $steps < $guard) {
            $days[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
            $steps++;
        }

        return $days;
    }

    /**
     * Dashboard summary for the last N days.
     *
     * @param int $days Range in days (bounded 1–180).
     * @return array<string, mixed>
     */
    public function summary(int $days = 30): array {
        global $wpdb;

        // Land buffered hits first, so the report includes them (#1585).
        $this->flush_pending();

        $days  = max(1, min(self::RETENTION_DAYS, $days));
        $table = $wpdb->prefix . 'thinkrank_ai_traffic';
        // Same clock as write_bucket(), and counted in calendar days so a
        // DST transition inside the window does not move the boundary.
        $since = $this->day_key_offset($days);

        // Summed per day and source in the database, not per landing path:
        // the path dimension is what makes the raw rows grow with a site's
        // URL count, and nothing below needs it. Landing pages are read by
        // landing_pages(), capped in the database (#734 review).
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- read-only aggregates over our own table.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT day, kind, source, SUM(hits) AS hits FROM {$table} WHERE day >= %s GROUP BY day, kind, source",
                $since
            ),
            ARRAY_A
        );
        // phpcs:enable

        $baseline  = 0;
        $referrals = 0;
        $recovered = 0;
        // The same referrals without today: what GA4 can be compared with.
        $to_yesterday = 0;
        $today        = $this->day_key();
        $platforms = [];
        $trend     = [];
        $crawlers  = [];
        $markdown  = 0;

        foreach ((array) $rows as $row) {
            $hits = (int) $row['hits'];
            switch ($row['kind']) {
                case 'baseline':
                    $baseline += $hits;
                    break;
                case 'referral':
                    $referrals += $hits;
                    if ((string) $row['day'] < $today) {
                        $to_yesterday += $hits;
                    }
                    $platforms[$row['source']] = ($platforms[$row['source']] ?? 0) + $hits;
                    $trend[$row['day']]        = ($trend[$row['day']] ?? 0) + $hits;
                    break;
                case 'crawler':
                    $crawlers[$row['source']] = ($crawlers[$row['source']] ?? 0) + $hits;
                    break;
                case 'markdown':
                    $markdown += $hits;
                    break;
                case 'recovered':
                    $recovered += $hits;
                    break;
            }
        }

        // AI visits on pages PHP rendered: the same coverage as the baseline
        // (#1588). Rows written before this change have no 'recovered' kind
        // and still hold each recovered visit in the baseline, so they read
        // as before. Clamped in case a referral bucket was pruned or not yet
        // drained while its 'recovered' row was.
        $rendered = max(0, $referrals - $recovered);

        arsort($platforms);

        // Landing pages per platform, so a platform row can open onto the
        // pages that platform sent visitors to (#734), in the platforms' own
        // order, plus the list across every platform. One statement for all
        // of them (#770 review).
        $landing           = $this->cached_landing_pages(
            $days,
            $since,
            array_slice(array_map('strval', array_keys($platforms)), 0, count(self::REFERRER_PLATFORMS))
        );
        $pages_by_platform = $landing['by_platform'];
        arsort($crawlers);
        ksort($trend);

        // Fill every day the query covered, zeroes included. Only days that
        // had a referral produce a $trend key above, and the chart positions
        // points by index — so a sparse map drew a three-week gap exactly
        // like a one-day gap. A contiguous series makes even spacing correct,
        // and distinguishes "no referrals that day" from "no data".
        //
        // The range mirrors the WHERE clause (day >= $since, through today)
        // so the series covers exactly what was counted, and it is built on
        // day_key() so the keys match how the rows were written.
        $filled = [];
        foreach ($this->day_range($since, $today) as $day) {
            $filled[$day] = $trend[$day] ?? 0;
        }

        // Safety net for anything the window did not cover — a row dated
        // ahead of today, which a site that moved timezone can hold. Union
        // keeps the filled zeroes and adds only keys not already present, so
        // the series can never total less than ai_sessions.
        $filled += $trend;
        ksort($filled);

        $trend = $filled;

        return [
            'days'         => $days,
            'baseline'     => $baseline,
            'ai_sessions'  => $referrals,
            // AI referrals over the N complete site-local days ending
            // yesterday: the window GA4 reports for the same range
            // (`NdaysAgo` to `yesterday`). ai_sessions runs through today,
            // one day more and that one partial, so comparing it with GA4
            // overstated the gap. The site clock stands in for the GA4
            // property's timezone, which is not known here.
            'ai_sessions_to_yesterday' => $to_yesterday,
            // AI visits the beacon counted on cached pages, and the rest:
            // ai_sessions_rendered over baseline is the share (#1588).
            'ai_sessions_recovered' => $recovered,
            'ai_sessions_rendered'  => $rendered,
            'ai_share'     => self::share($rendered, $baseline),
            'platforms'    => $platforms,
            'trend'        => $trend,
            'top_pages'    => $landing['top'],
            'pages_by_platform' => $pages_by_platform,
            'crawlers'     => $crawlers,
            // Whether llms.txt is being served, so the crawler panel can pair
            // "bots are coming" with "and here's what we feed them".
            //
            // Ask the manager, not the filesystem: `dynamic` delivery — the
            // resolved default on every non-Apache stack — publishes no
            // physical file and answers from serve_llms_txt(), so a
            // file_exists() probe reports "not published" for a live document.
            'llms_txt'     => $this->llms_txt_published(),
            // Pages served as Markdown by Pro's Markdown for AI feature
            // (kind 'markdown', written via record_served_markdown()).
            'markdown_served' => $markdown,
        ];
    }

    /**
     * AI visits as a percentage of the baseline, one decimal.
     *
     * Both counts must cover the same pages: pass the AI visits on pages
     * PHP rendered (ai_sessions_rendered), never ai_sessions, which also
     * holds visits recovered on cached pages (#1588).
     *
     * @param int $rendered AI visits on rendered pages.
     * @param int $baseline Human pageviews PHP rendered.
     * @return float
     */
    public static function share(int $rendered, int $baseline): float {
        if ($baseline <= 0) {
            return 0.0;
        }
        return round($rendered / $baseline * 100, 1);
    }

    /**
     * landing_pages(), reused for FLUSH_AFTER seconds.
     *
     * Ranking landing pages has to group every referral bucket in the range
     * before its LIMIT applies, so it is the one read here whose cost grows
     * with the site's URL count (#770 review). The dashboard and the
     * get-ai-insights ability both ask for it on every load; this keeps that
     * to one computation per range every few minutes.
     *
     * Fresh enough by construction: with a persistent object cache the
     * counters themselves reach the table up to FLUSH_AFTER late, so the
     * lists can lag by no more than the totals already may. Nothing is
     * invalidated on write, since without an object cache every referral is
     * a write and would empty the cache as fast as it filled.
     *
     * The entry records the window start and the platform list it answered;
     * a new day or a new platform is a miss, and prune() only ever removes
     * days before a window start, so it needs no hook of its own.
     *
     * @since 2.21.3
     *
     * @param int      $days    Range in days, the cache key.
     * @param string   $since   First site-local day, `Y-m-d`.
     * @param string[] $sources Platform slugs, in the order to return them.
     * @return array{top: array<string,int>, by_platform: array<string, array<string,int>>}
     */
    private function cached_landing_pages(int $days, string $since, array $sources): array {
        $key    = self::LANDING_CACHE_PREFIX . $days;
        $sorted = $sources;
        sort($sorted);

        $cached = get_transient($key);
        if (
            is_array($cached)
            && ($cached['since'] ?? null) === $since
            && ($cached['sources'] ?? null) === $sorted
            && is_array($cached['lists'] ?? null)
        ) {
            // Re-key by this call's platform order, which can change between
            // loads without changing the set.
            $by_platform = [];
            foreach ($sources as $source) {
                if (!empty($cached['lists']['by_platform'][$source])) {
                    $by_platform[$source] = $cached['lists']['by_platform'][$source];
                }
            }

            return [
                'top'         => (array) ($cached['lists']['top'] ?? []),
                'by_platform' => $by_platform,
            ];
        }

        $lists = $this->landing_pages($since, $sources);

        set_transient(
            $key,
            ['since' => $since, 'sources' => $sorted, 'lists' => $lists],
            self::FLUSH_AFTER
        );

        return $lists;
    }

    /**
     * The busiest AI landing pages since a date: across every platform, and
     * for each platform given.
     *
     * One statement: a UNION ALL of one branch per list, each summed, ordered
     * and cut to PAGES_PER_PLATFORM in the database, so a request makes one
     * round trip and gets back at most (platforms + 1) × PAGES_PER_PLATFORM
     * rows however many URLs the site has. A window function would need
     * MySQL 8; a per-branch LIMIT works on every version WordPress supports.
     * idx_referral_pages covers every branch, so a platform's branch reads
     * only that platform's slice of the index (#770 review).
     *
     * Ties break on the path, so the lists are stable between loads.
     *
     * @since 2.21.3
     *
     * @param string   $since   First site-local day, `Y-m-d`.
     * @param string[] $sources Platform slugs, in the order to return them.
     * @return array{top: array<string,int>, by_platform: array<string, array<string,int>>}
     *         Path => visits, busiest first. A platform with no recorded
     *         landing path has no entry.
     */
    private function landing_pages(string $since, array $sources): array {
        global $wpdb;

        $table = $wpdb->prefix . 'thinkrank_ai_traffic';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- read-only aggregate over our own table; the table name is $wpdb->prefix plus a literal and every branch is prepared.
        // The all-platform list is tagged with an empty string, which no
        // platform slug can be.
        $branches = [
            $wpdb->prepare(
                "(SELECT '' AS list, path, SUM(hits) AS hits FROM {$table}
                  WHERE kind = 'referral' AND day >= %s AND path <> ''
                  GROUP BY path ORDER BY hits DESC, path ASC LIMIT %d)",
                $since,
                self::PAGES_PER_PLATFORM
            ),
        ];
        foreach ($sources as $source) {
            $branches[] = $wpdb->prepare(
                "(SELECT source AS list, path, SUM(hits) AS hits FROM {$table}
                  WHERE kind = 'referral' AND source = %s AND day >= %s AND path <> ''
                  GROUP BY source, path ORDER BY hits DESC, path ASC LIMIT %d)",
                $source,
                $since,
                self::PAGES_PER_PLATFORM
            );
        }

        $rows = $wpdb->get_results(implode(' UNION ALL ', $branches), ARRAY_A);
        // phpcs:enable

        $lists = [];
        foreach ((array) $rows as $row) {
            $path = (string) ($row['path'] ?? '');
            if ('' !== $path) {
                $lists[(string) ($row['list'] ?? '')][$path] = (int) ($row['hits'] ?? 0);
            }
        }

        // A UNION's rows come back in no promised order, so rank each list
        // again, the way its branch did.
        foreach ($lists as &$pages) {
            uksort(
                $pages,
                static fn ($a, $b) => [$pages[$b], $a] <=> [$pages[$a], $b]
            );
        }
        unset($pages);

        $by_platform = [];
        foreach ($sources as $source) {
            if (!empty($lists[$source])) {
                $by_platform[$source] = $lists[$source];
            }
        }

        return [
            'top'         => $lists[''] ?? [],
            'by_platform' => $by_platform,
        ];
    }

    /**
     * Whether llms.txt is currently being served, in either delivery mode.
     *
     * `static` publishes a file at ABSPATH; `dynamic` keeps the document in
     * an option and serves it from a PHP route. Only the manager knows which
     * is in force, so it is the single source of truth here.
     *
     * @return bool
     */
    private function llms_txt_published(): bool {
        // Spelt exactly as the class is declared. The autoloader routes this
        // one through a case-SENSITIVE special-case map, and while a
        // mis-cased name happens to fall through to the generic rule and
        // resolve anyway, that is a coincidence — a change to that rule would
        // silently make class_exists() false here, and the badge would go
        // back to reporting "No llms.txt" for a live document.
        if (!class_exists(LLMs_Txt_Manager::class)) {
            // Defensive: a partial load must not claim llms.txt is live.
            return false;
        }

        // is_published(), not get_llms_txt_status(): the latter resolves the
        // delivery mode, may fire a loopback probe and touches the filesystem
        // API, which is far too much work for a dashboard boolean.
        return (new LLMs_Txt_Manager())->is_published();
    }

    /**
     * Drop aggregate rows past the retention window.
     *
     * @return void
     */
    public function prune(): void {
        global $wpdb;

        $table  = $wpdb->prefix . 'thinkrank_ai_traffic';
        // Same clock as write_bucket(), counted in calendar days.
        $cutoff = $this->day_key_offset(self::RETENTION_DAYS);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- retention delete on our own table.
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE day < %s", $cutoff));
    }
}
