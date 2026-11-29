<?php
/**
 * Schema Graph Collector
 *
 * Single assembly point for every piece of JSON-LD ThinkRank emits on a request.
 *
 * Four subsystems used to write structured data independently — the Schema
 * Manager (deployed per-post rows), the post-type-wide Global SEO output, the
 * Gutenberg FAQ block and the Elementor FAQ widget. Each echoed its own
 * <script> tag, so one URL could carry several page-level entities that never
 * referenced each other, including two FAQPage entities with different
 * questions (#355).
 *
 * Producers now register here instead of echoing. One late wp_head pass picks
 * the page-level entity by source precedence — dropping the losing source, but
 * keeping entities deployed alongside the winner — merges every FAQ source into
 * one FAQPage, assigns stable @id values, links the nodes together and emits a
 * single @graph.
 *
 * @package ThinkRank\Frontend
 * @subpackage SEO
 * @since 1.32.0
 */

declare(strict_types=1);

namespace ThinkRank\Frontend;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Collects and emits ThinkRank's structured data as one linked @graph.
 *
 * @since 1.32.0
 */
class Schema_Graph {

    /**
     * Schema context URL.
     */
    private const SCHEMA_CONTEXT = 'https://schema.org';

    /**
     * Entity types that describe the site rather than the current page.
     *
     * These get a home-scoped @id so the same entity keeps one identity on
     * every URL. WebSite and Organization are handled explicitly alongside
     * these because they also seed isPartOf/publisher links (#471).
     *
     * @since 1.16.0
     * @var string[]
     */
    private const SITE_LEVEL_TYPES = ['LocalBusiness', 'Person'];

    /**
     * Fragment prefix that keeps ThinkRank's @id values apart from another
     * SEO plugin's.
     *
     * @since 2.17.1
     */
    private const ID_NAMESPACE = 'thinkrank-';

    /**
     * Which source wins when several subsystems describe the page.
     *
     * Lower wins. Per-post schema deployed from the editor's Schema tab is a
     * deliberate per-post decision, so it outranks the post-type-wide default.
     *
     * @var array<string,int>
     */
    private const PRIMARY_PRECEDENCE = [
        'schema_manager' => 10,
        'global_seo'     => 20,
    ];

    /**
     * Types that can legitimately be *the* entity a URL is about.
     *
     * Anything outside this set — Organization, Person, WebSite, LocalBusiness,
     * or a type a future release starts deploying — is emitted as a supporting
     * node instead of competing. Deliberately an allowlist: an unrecognised type
     * demoted to supporting merely adds a node, whereas letting a non-page-level
     * type win the slot deletes the page's real entity.
     *
     * ProductGroup is a Product: the page of a product sold in variants, which
     * ThinkRank Pro publishes as one with its variants under hasVariant
     * (thinkrank-pro#481). As a supporting node it lost the page slot, so a
     * deployed Product on the same page was not arbitrated against it.
     *
     * @since 2.21.0 ProductGroup.
     * @var array<int,string>
     */
    private const PAGE_LEVEL_TYPES = [
        'Article', 'BlogPosting', 'NewsArticle', 'ScholarlyArticle', 'TechArticle',
        'TechnicalArticle', 'Report', 'WebPage', 'AboutPage', 'ContactPage',
        'ProfilePage', 'ItemPage', 'FAQPage', 'QAPage', 'CollectionPage',
        'Product', 'ProductGroup', 'Event', 'Recipe', 'Course', 'JobPosting',
        'SoftwareApplication', 'Book', 'Movie', 'Service', 'ImageObject', 'VideoObject',
    ];

    /**
     * Types that may carry a `breadcrumb` property.
     *
     * Schema.org limits `breadcrumb` to WebPage and its subtypes. Attaching it
     * to a BlogPosting, Product or Recipe primary fails validation with
     * "Unexpected property" on every URL; the standalone BreadcrumbList node is
     * emitted either way (#693).
     *
     * @since 2.7.0
     * @var array<int,string>
     */
    private const BREADCRUMB_TYPES = [
        'WebPage', 'AboutPage', 'CheckoutPage', 'CollectionPage', 'ContactPage',
        'FAQPage', 'ItemPage', 'MedicalWebPage', 'ProfilePage', 'QAPage',
        'RealEstateListing', 'SearchResultsPage', 'MediaGallery', 'ImageGallery',
        'VideoGallery',
    ];

    /**
     * The FAQ surfaces themselves are read by FAQ_Content, which owns their
     * names, their stored shapes and their per-surface schema toggles. Only the
     * *foreign* FAQ producers are listed below, because standing down for them
     * is this class's decision rather than a fact about where ThinkRank keeps
     * its own content (#767).
     *
     * @since 2.10.1
     */

    /**
     * Third-party Elementor widgets that publish their own FAQPage.
     *
     * Maps widgetType to the setting whose 'yes' arms that widget's FAQ schema,
     * so an accordion used purely as an accordion never suppresses ours.
     *
     * @since 2.1.0
     * @var array<string,string>
     */
    private const FOREIGN_FAQ_WIDGETS = [
        // Essential Addons for Elementor — Advanced Accordion.
        'eael-adv-accordion' => 'eael_adv_accordion_faq_schema_show',
        // Elementor's own Accordion, Toggle and Nested Accordion each carry a
        // "FAQ Schema" switch that prints a FAQPage from the body render (#1607).
        'accordion'          => 'faq_schema',
        'toggle'             => 'faq_schema',
        'nested-accordion'   => 'faq_schema',
    ];

    /**
     * Elementor V4 atomic elements that publish their own FAQPage.
     *
     * Atomic elements are stored by elType rather than widgetType, and their
     * settings are typed props (`{"$$type":"boolean","value":true}`) rather than
     * 'yes' strings, so they get their own map. Maps elType to the prop that
     * arms the FAQ schema, and to the child elType the FAQPage is built from:
     * Elementor emits nothing for an accordion with no items (#1607).
     *
     * @since 2.24.1
     * @var array<string,array{0:string,1:string}>
     */
    private const FOREIGN_FAQ_ATOMIC_ELEMENTS = [
        'e-accordion' => ['faq_schema', 'e-accordion-item'],
    ];

    /**
     * Bricks elements that publish their own FAQPage.
     *
     * Bricks is a theme, not a plugin, and its accordions are core elements
     * rather than a third-party add-on — so unlike FOREIGN_FAQ_WIDGETS this is
     * a plain list: they share one gate, the `faqSchema` setting, and the
     * per-element part of the check is whether the element has usable items
     * (see bricks_element_publishes_faq()).
     *
     * @since 2.3.1
     * @var string[]
     */
    private const FOREIGN_FAQ_BRICKS_ELEMENTS = ['accordion', 'accordion-nested'];

    /**
     * Singleton instance.
     *
     * @var self|null
     */
    private static ?self $instance = null;

    /**
     * Memoised master switch, or null when it has not been read this request.
     *
     * @since 2.7.0
     * @var bool|null
     */
    private static ?bool $master_switch_on = null;

    /**
     * Competing page-level entities: ['rank' => int, 'schema' => array, 'type' => string].
     *
     * @var array<int,array>
     */
    private array $primary_candidates = [];

    /**
     * Non-competing nodes (Organization, WebSite, BreadcrumbList, HowTo, …).
     *
     * @var array<int,array>
     */
    private array $supporting = [];

    /**
     * Indexes into $supporting of nodes that came from a per-post deployment.
     *
     * A post can deploy an Organization or a Person that is not the site (a
     * guest company, an interviewee). Those must never be mistaken for the
     * site entity that every article's publisher points at (#915).
     *
     * @since 2.15.0
     * @var array<int,true>
     */
    private array $post_supporting = [];

    /**
     * Index in $supporting of the Person the site says it represents.
     *
     * Set by add_site_person(). The page's publisher references this node,
     * because on a site that represents a person the person is the publisher
     * (#1332).
     *
     * @since 2.19.0
     * @var int|null
     */
    private ?int $site_person_index = null;

    /**
     * Merged FAQ questions, keyed by normalized question text.
     *
     * @var array<string,array>
     */
    private array $faq_entities = [];

    /**
     * Memoized answer to "should this request emit a FAQPage at all?".
     *
     * @since 2.1.0
     * @var bool|null
     */
    private ?bool $emit_faqpage = null;

    /**
     * Whether FAQ content was taken from the rendered post body (block/widget),
     * meaning those producers must not emit their own duplicate script.
     *
     * @var bool
     */
    private bool $absorbed_content_faq = false;

    /**
     * Guards against collecting the post's FAQ content more than once.
     *
     * @var bool
     */
    private bool $faq_collected = false;

    /**
     * Whether a producer has committed to rendering this graph on the request.
     *
     * Lazy FAQ collection is gated on it: absorbing a block's questions into a
     * graph that will never be emitted would silence the block and publish
     * nothing in its place.
     *
     * @var bool
     */
    private bool $render_scheduled = false;

    /**
     * Guards against a second render on the same request.
     *
     * @var bool
     */
    private bool $rendered = false;

    /**
     * Get the shared instance.
     *
     * @since 1.32.0
     * @return self
     */
    public static function instance(): self {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Discard the shared instance. Test seam.
     *
     * @since 1.32.0
     * @return void
     */
    public static function reset(): void {
        self::$instance = null;
        // Or a test that seeds the switch inherits the previous test's answer.
        self::$master_switch_on = null;
    }

    /**
     * Register a candidate for the page's single page-level entity.
     *
     * A FAQPage is never a candidate in its own right — its questions are merged
     * into the one FAQ node instead, so a deployed FAQPage and an FAQ block can
     * never become two competing FAQPage entities.
     *
     * @since 1.32.0
     * @param array  $schema Schema array.
     * @param string $type   Schema @type.
     * @param string $source Producer key from PRIMARY_PRECEDENCE.
     * @return void
     */
    public function add_primary(array $schema, string $type, string $source): void {
        if (empty($schema)) {
            return;
        }

        $type = $this->effective_type($schema, $type);

        if ('FAQPage' === $type && $this->should_emit_faqpage()) {
            $this->add_faq_entities($schema['mainEntity'] ?? []);
            return;
        }

        // A third party owns the page's FAQPage, so ours must not be emitted
        // (#494). Demote rather than drop: a FAQPage is still the page, and
        // returning here would leave the URL with no page-level entity at all.
        if ('FAQPage' === $type) {
            $schema['@type'] = 'WebPage';
            unset($schema['mainEntity']);
            $type = 'WebPage';
        }

        // A per-post deployment can be something that isn't what the page is
        // about (an Organization, say). Letting it win the slot would drop the
        // page's real entity, so it joins the graph as a supporting node.
        // An Event subtype ("MusicEvent", #1012) is an Event for this purpose.
        if (!in_array($type, self::PAGE_LEVEL_TYPES, true) && !\ThinkRank\SEO\Schema_Factory::is_event_type($type)) {
            $this->supporting[] = $schema;
            $this->post_supporting[array_key_last($this->supporting)] = true;
            return;
        }

        $this->primary_candidates[] = [
            'rank'   => self::PRIMARY_PRECEDENCE[$source] ?? PHP_INT_MAX,
            'schema' => $schema,
            'type'   => $type,
        ];
    }

    /**
     * Resolve what a schema actually is, not what it was configured as.
     *
     * The two differ whenever a generator falls back — a post type configured
     * as FAQPage emits a WebPage when the page has no genuine Q&A. Trusting the
     * configured label there would route a WebPage into FAQ merging and drop it.
     *
     * @since 1.32.0
     * @param array  $schema    Schema array.
     * @param string $declared  Type the producer declared.
     * @return string
     */
    private function effective_type(array $schema, string $declared): string {
        $actual = $schema['@type'] ?? '';

        return (is_string($actual) && $actual !== '') ? $actual : $declared;
    }

    /**
     * Whether a page entity may carry a `breadcrumb` property.
     *
     * Reading the node's own `@type` key is not enough, and every case it
     * misses ends with a real WebPage losing a valid property:
     *
     * - A deployed schema whose stored JSON omits `@type` carries the type in
     *   the `schema_type` column instead. `effective_type()` already resolves
     *   that, which is why the node's `@id` reads `#webpage` even though the
     *   node itself has no `@type` — so the resolved value is what has to be
     *   consulted here too.
     * - JSON-LD permits several types on one node. `["WebPage", "FAQPage"]` is
     *   a WebPage, but a strict in_array() against the array as a whole is
     *   false, so the trail would be dropped from a page that may carry it.
     * - A list naming nothing usable (`[]`, `[null]`) is the first case wearing
     *   the second's clothes, and resolves the same way.
     *
     * @since 2.7.0
     * @param array  $node          The page entity.
     * @param string $resolved_type Type the graph resolved for it.
     * @return bool
     */
    private function allows_breadcrumb(array $node, string $resolved_type): bool {
        $declared = $node['@type'] ?? '';

        // One path for both shapes. Splitting them invites the list branch to
        // grow its own idea of what an absent type means, which is the mistake
        // being corrected here in the first place.
        $named = false;

        foreach (is_array($declared) ? $declared : [$declared] as $type) {
            if (!is_string($type) || '' === $type) {
                continue;
            }

            $named = true;

            if (in_array($type, self::BREADCRUMB_TYPES, true)) {
                return true;
            }
        }

        // The node named a type, and none of them may carry a breadcrumb.
        if ($named) {
            return false;
        }

        // It named none, so it is whatever the graph resolved for it — the same
        // value its @id was minted from. An empty list is no more informative
        // than a missing key and must not read as "definitely not a WebPage".
        return in_array($resolved_type, self::BREADCRUMB_TYPES, true);
    }

    /**
     * Register a node that does not compete for the page-level slot.
     *
     * @since 1.32.0
     * @param array  $schema Schema array.
     * @param string $type   Schema @type.
     * @return void
     */
    public function add_supporting(array $schema, string $type): void {
        if (empty($schema)) {
            return;
        }

        $effective_type = $this->effective_type($schema, $type);

        // A supporting FAQPage never survives as its own node: its questions
        // merge into the graph's single FAQ node, or are dropped when a third
        // party already owns the page's FAQPage (#494). Unlike the primary
        // slot there is nothing to preserve here, so demotion would only add a
        // second page-level entity beside the real one.
        if ('FAQPage' === $effective_type) {
            if ($this->should_emit_faqpage()) {
                $this->add_faq_entities($schema['mainEntity'] ?? []);
            }
            return;
        }

        // One breadcrumb trail per page. A deployed BreadcrumbList lands here
        // and output_breadcrumb_schema() adds a second on its own wp_head hook,
        // so pages ended up with #breadcrumb and #breadcrumb-2 — two conflicting
        // trails, with the primary node linking to only one of them (#471).
        // First writer wins.
        if ('BreadcrumbList' === $effective_type && $this->has_supporting_type('BreadcrumbList')) {
            return;
        }

        $this->supporting[] = $schema;
    }

    /**
     * Register the Person the site represents, which also publishes its pages.
     *
     * The node joins the supporting set like any site-level Person, taking the
     * stable `#person` @id and merging with a deployed Person of the same
     * name. On top of that, the page entity's inline `publisher` (built from
     * the blog name as an Organization) is replaced with a reference to it,
     * so a person's site does not also describe itself as an Organization in
     * every Article (#1332).
     *
     * @since 2.19.0
     * @param array $schema Person schema.
     * @return void
     */
    public function add_site_person(array $schema): void {
        if (empty($schema)) {
            return;
        }

        $this->supporting[]      = $schema;
        $this->site_person_index = count($this->supporting) - 1;
    }

    /**
     * Whether a supporting node of the given type has already been collected.
     *
     * @since 1.16.0
     *
     * @param string $type Schema type.
     * @return bool
     */
    private function has_supporting_type(string $type): bool {
        foreach ($this->supporting as $node) {
            if (($node['@type'] ?? '') === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Merge FAQ questions into the single FAQ node, deduped by question text.
     *
     * @since 1.32.0
     * @param mixed $entities Candidate Question entities.
     * @return void
     */
    public function add_faq_entities($entities): void {
        if (!is_array($entities)) {
            return;
        }

        foreach ($entities as $entity) {
            if (!is_array($entity)) {
                continue;
            }

            $question = isset($entity['name']) ? trim((string) $entity['name']) : '';
            $answer   = isset($entity['acceptedAnswer']['text'])
                ? trim((string) $entity['acceptedAnswer']['text'])
                : '';

            if ($question === '' || $answer === '') {
                continue;
            }

            $key = strtolower(preg_replace('/\s+/', ' ', $question) ?? $question);

            // First writer wins, so the deliberate per-post deployment keeps its
            // wording when the same question also appears in a block.
            if (!isset($this->faq_entities[$key])) {
                $this->faq_entities[$key] = $entity;
            }
        }
    }

    /**
     * Whether FAQ content from the post body has been absorbed into the graph.
     *
     * The FAQ block and Elementor widget call this to decide whether to skip
     * their own inline JSON-LD. False (nothing absorbed, or the graph never ran)
     * leaves their original behaviour untouched.
     *
     * @since 1.32.0
     * @return bool
     */
    public function absorbed_content_faq(): bool {
        // Asked from the off-page render that learns what a visitor reads.
        // Collecting here would spend the one collection pass on a render
        // nobody sees, and the block's own JSON-LD is not wanted in it.
        if (\ThinkRank\SEO\Content_Access::is_measuring()) {
            return true;
        }

        $this->maybe_collect_post_faq();

        return $this->absorbed_content_faq;
    }

    /**
     * Announce that this graph will be rendered on the current request.
     *
     * Called where the render hook is registered, so the graph can tell "I am
     * about to be emitted" from "nothing will output me" without inspecting
     * hooks it does not own.
     *
     * @since 1.32.0
     * @return void
     */
    public function schedule_render(): void {
        $this->render_scheduled = true;
    }

    /**
     * Collect the queried post's FAQ content if nothing has yet.
     *
     * Block themes render the whole template — post content included — from
     * `get_the_block_template_html()`, and on some flows that happens before
     * `wp_head` fires. The FAQ block therefore asked whether it had been
     * absorbed while the graph's own collection pass was still pending, read
     * false, and emitted a second FAQPage beside the graph's. Collecting on
     * first ask makes the answer independent of which side runs first; the
     * result is identical either way, because collection reads `post_content`
     * rather than anything the render produces.
     *
     * @since 1.32.0
     * @return void
     */
    private function maybe_collect_post_faq(): void {
        if ($this->faq_collected || $this->rendered || !$this->render_scheduled) {
            return;
        }

        if (!function_exists('is_singular') || !is_singular()) {
            return;
        }

        $post = get_post();
        if ($post instanceof \WP_Post) {
            $this->collect_post_faq($post);
        }
    }

    /**
     * Pull FAQ content out of a post's blocks and Elementor data.
     *
     * Runs during wp_head, before the body renders, so the block and widget can
     * see that their content is already accounted for.
     *
     * @since 1.32.0
     * @param \WP_Post $post Post being viewed.
     * @return void
     */
    public function collect_post_faq(\WP_Post $post): void {
        if ($this->faq_collected) {
            return;
        }

        $this->faq_collected = true;

        // Reading post_content directly bypasses the gate the render path gets
        // for free: behind a password form the FAQ block never renders, so it
        // never emitted schema. Without this check the graph would publish the
        // questions and answers of protected content to anyone.
        if (function_exists('post_password_required') && post_password_required($post)) {
            return;
        }

        // The same gate, for the same reason, with a different cause: a Bricks
        // page throws `post_content` away, so a FAQ block left there when the
        // page was switched over never renders. Publishing its questions would
        // put schema on the page for content no visitor can see — which Google
        // treats as a violation, not merely a duplicate (#650).
        foreach (self::faq_groups($post) as $group) {
            // The stored toggle decides whether a producer contributes schema.
            // FAQ_Content reports it rather than applying it, because a block
            // with schema switched off is still visible FAQ content that the
            // abilities have to describe (#767).
            if (empty($group['schema'])) {
                continue;
            }

            $this->absorb_content_faq($this->questions_from_pairs(self::visible_pairs($post, $group['pairs'])));
        }
    }

    /**
     * The question and answer pairs a logged-out visitor reads on the page.
     *
     * The pairs come from the stored body. A body restricted from a
     * `the_content` filter never renders the block for a visitor, so its
     * questions are not published as structured data either.
     *
     * @since 2.21.4
     * @param \WP_Post $post  Post the pairs were read from.
     * @param mixed    $pairs Pairs as FAQ_Content reports them.
     * @return array
     */
    private static function visible_pairs(\WP_Post $post, $pairs): array {
        if (!is_array($pairs)) {
            return [];
        }

        return array_values(array_filter($pairs, static function ($pair) use ($post): bool {
            $question = is_array($pair) ? trim(wp_strip_all_tags((string) ($pair['question'] ?? ''))) : '';

            return '' !== $question && \ThinkRank\SEO\Content_Access::sees_rendered_text($post, $question);
        }));
    }

    /**
     * Whether ThinkRank would publish a FAQPage for this post.
     *
     * Answers the question `get-faq` has to put to an agent — "is this actually
     * being emitted?" — without rendering the page. Kept here rather than in the
     * ability because every term of it is this class's own rule: the password
     * form, the master switch, the per-content-type Schema switch, the other
     * plugins whose FAQ output makes ThinkRank stand down, and the filter that
     * overrides all of it.
     *
     * It answers for the post as a visitor gets it. A draft or a scheduled post
     * is reported on what it will emit once it is served, because that is the
     * question an agent preparing one is asking; a password-protected post is
     * not, because publishing it changes nothing — the form stays.
     *
     * @since 2.10.1
     * @param \WP_Post $post Post to test.
     * @return bool
     */
    public static function will_emit_faqpage(\WP_Post $post): bool {
        // The same gate collect_post_faq() applies, and for the same reason:
        // behind a password form the block never renders, so no FAQPage is
        // published. Without this the ability answered "yes, it is emitted"
        // about a page that emits nothing — which is the answer that stops an
        // agent looking any further.
        if (function_exists('post_password_required') && post_password_required($post)) {
            return false;
        }

        $has_questions = false;

        foreach (self::faq_groups($post) as $group) {
            if (empty($group['schema'])) {
                continue;
            }

            foreach (self::visible_pairs($post, $group['pairs']) as $pair) {
                if ('' !== trim((string) ($pair['question'] ?? '')) && '' !== trim((string) ($pair['answer'] ?? ''))) {
                    $has_questions = true;
                    break 2;
                }
            }
        }

        if (!$has_questions) {
            return false;
        }

        if (!self::schema_allowed_for_post($post)) {
            return false;
        }

        $emit = !(new self())->has_foreign_faq_source($post);

        /** This filter is documented in includes/frontend/class-schema-graph.php */
        return (bool) apply_filters('thinkrank_emit_faqpage', $emit, $post);
    }

    /**
     * Meta key holding per-post schema suppression.
     *
     * Either the string 'all', meaning emit nothing for this post, or a list of
     * @type names to drop while the rest of the graph stands. Both are needed:
     * "this legal page carries nothing" and "this landing page must not be an
     * Article" are different asks and the issue left which one open, so the gate
     * answers both (#821).
     *
     * @since 2.21.2
     */
    public const SUPPRESSION_META_KEY = '_thinkrank_schema_disabled';

    /**
     * Whether this post suppresses all structured data.
     *
     * Read inside output_allowed() rather than in the producers. There are four
     * of them plus every block, widget and builder element, and #688 is what
     * happens when a gate reaches one of them: turning schema off removed the
     * deployed rows and left the live generator running, so the page emitted
     * more types with the switch off than with it on. output_allowed() is the
     * helper that fix created, and all twelve callers already ask it.
     *
     * @since 2.21.2
     *
     * @param int $post_id Post to test.
     * @return bool True when nothing may be emitted for this post.
     */
    public static function schema_suppressed_for_post(int $post_id): bool {
        return 'all' === self::suppression_setting($post_id);
    }

    /**
     * Schema @type names this post suppresses individually.
     *
     * Empty when the post suppresses everything or nothing: 'all' is answered by
     * schema_suppressed_for_post() and never reaches the per-type filter, so a
     * caller cannot accidentally treat "all" as "no types".
     *
     * @since 2.21.2
     *
     * @param int $post_id Post to test.
     * @return string[] Lowercased type names.
     */
    public static function suppressed_types_for_post(int $post_id): array {
        $setting = self::suppression_setting($post_id);

        if (!is_array($setting)) {
            return [];
        }

        $types = [];
        foreach ($setting as $type) {
            if (is_string($type) && '' !== trim($type)) {
                $types[] = strtolower(trim($type));
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * The raw suppression setting for a post: 'all', a list of types, or null.
     *
     * @param int $post_id Post to test.
     * @return string|array<int,mixed>|null
     */
    private static function suppression_setting(int $post_id) {
        if ($post_id <= 0) {
            return null;
        }

        $stored = get_post_meta($post_id, self::SUPPRESSION_META_KEY, true);

        if (is_string($stored) && 'all' === strtolower(trim($stored))) {
            return 'all';
        }

        // The meta is registered as a string so one key can carry both forms, so
        // a type list arrives as JSON. Decoded here rather than at the call sites:
        // reading it as a bare array matched nothing and the gate silently never
        // fired.
        if (is_string($stored) && '' !== trim($stored)) {
            $decoded = json_decode($stored, true);

            if (is_array($decoded)) {
                $stored = $decoded;
            }
        }

        if (is_array($stored)) {
            // A UI that stored ['all'] means the same thing as the string.
            foreach ($stored as $entry) {
                if (is_string($entry) && 'all' === strtolower(trim($entry))) {
                    return 'all';
                }
            }

            return $stored;
        }

        /**
         * Suppress ThinkRank's structured data for one post.
         *
         * Return 'all' to emit nothing, or an array of @type names to drop
         * individually. Runs even when no meta is stored, so a site can decide
         * this in code without writing post meta.
         *
         * @since 2.21.2
         *
         * @param string|array|null $setting Stored suppression setting.
         * @param int               $post_id Post being tested.
         */
        $filtered = apply_filters('thinkrank_schema_suppressed_for_post', null, $post_id);

        if (is_string($filtered) && 'all' === strtolower(trim($filtered))) {
            return 'all';
        }

        return is_array($filtered) ? $filtered : null;
    }

    /**
     * output_allowed(), asked about a named post instead of the current query.
     *
     * output_allowed() resolves the content type from the main query, which in
     * an admin or MCP request is not the post being asked about.
     *
     * @since 2.10.1
     * @param \WP_Post $post Post to test.
     * @return bool
     */
    private static function schema_allowed_for_post(\WP_Post $post): bool {
        // A post that switches its own schema off wins over its content type
        // and the master switch (#821).
        if (self::schema_suppressed_for_post((int) $post->ID)) {
            return false;
        }

        if (class_exists('ThinkRank\\SEO\\Content_Type_Settings')) {
            return \ThinkRank\SEO\Content_Type_Settings::is_enabled(
                \ThinkRank\SEO\Content_Type_Settings::FEATURE_SCHEMA,
                (string) $post->post_type,
                self::master_switch_on()
            );
        }

        return self::master_switch_on();
    }

    /**
     * Every FAQ producer on a post, loaded defensively.
     *
     * The reader lives in the SEO namespace, and this class runs in contexts
     * where that autoloader is not guaranteed — which is why the Bricks gate it
     * replaced carried the same require.
     *
     * @since 2.10.1
     * @param \WP_Post $post Post being read.
     * @return array<int, array{source: string, schema: bool, pairs: array}>
     */
    private static function faq_groups(\WP_Post $post): array {
        if (!class_exists('ThinkRank\\SEO\\FAQ_Content')) {
            $file = THINKRANK_PLUGIN_DIR . 'includes/seo/class-faq-content.php';
            if (!file_exists($file)) {
                return [];
            }
            require_once $file;
        }

        return \ThinkRank\SEO\FAQ_Content::groups($post);
    }

    /**
     * Record that a body FAQ producer's content is represented in the graph.
     *
     * Deliberately not keyed on the entity count growing: when a block asks the
     * same question as the per-post deployment, dedup means nothing is added,
     * but the block's content *is* covered and it must still stay quiet.
     *
     * @since 1.32.0
     * @param array $entities Questions found on that producer.
     * @return void
     */
    private function absorb_content_faq(array $entities): void {
        if (empty($entities)) {
            return;
        }

        $this->add_faq_entities($entities);
        $this->absorbed_content_faq = true;
    }

    /**
     * Turn stored question/answer pairs into Question entities.
     *
     * @since 1.32.0
     * @param mixed $pairs Repeater rows with question/answer keys.
     * @return array
     */
    private function questions_from_pairs($pairs): array {
        if (!is_array($pairs)) {
            return [];
        }

        $entities = [];

        foreach ($pairs as $pair) {
            if (!is_array($pair)) {
                continue;
            }

            $question = isset($pair['question']) ? trim(wp_strip_all_tags((string) $pair['question'])) : '';
            $answer   = isset($pair['answer']) ? trim((string) $pair['answer']) : '';

            if ($question === '' || $answer === '') {
                continue;
            }

            $text = wp_kses_post($answer);

            // Mirrors Blocks_Manager::build_faq_schema() by calling the same
            // builder, so the two paths cannot drift — the per-item image is
            // resolved from its attachment id, carries intrinsic dimensions,
            // and disappears if the media was deleted (#418).
            $text .= \ThinkRank\Editor\Blocks_Manager::faq_image_markup(is_array($pair) ? $pair : []);

            $entities[] = [
                '@type'          => 'Question',
                'name'           => $question,
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text'  => $text,
                ],
            ];
        }

        return $entities;
    }

    /**
     * Whether anything has been registered.
     *
     * @since 1.32.0
     * @return bool
     */
    public function has_nodes(): bool {
        return !empty($this->primary_candidates) || !empty($this->supporting) || !empty($this->faq_entities);
    }

    /**
     * Whether ThinkRank may emit structured data for this request at all.
     *
     * The master switch and the matrix's per-content-type Schema switch, asked
     * once. #461 put the master switch inside output_site_schema_markup(),
     * which is one of four producers; the other three never learned about it,
     * so turning Schema off removed the deployed rows and left the live
     * generator running — the page emitted *more* types with the switch off
     * than with it on (#688).
     *
     * Static because the producers that need it do not share a base class: the
     * three graph producers converge on render(), but Blocks_Manager emits its
     * own script tag from a content filter and never touches the graph, so it
     * has to ask the same question independently.
     *
     * @since 2.7.0
     * @return bool True when structured data may be emitted.
     */
    public static function output_allowed(): bool {
        // The master switch is the site-wide value an Inherit cell resolves
        // to, and an explicit On or Off for this content type wins over it.
        // The matrix offered On, but this used to check the master switch
        // first and pass a hard-coded true, so On behaved exactly like Inherit
        // and could never turn schema on for one type of a site that has it
        // off (#1335). The per-content-type answer is query-dependent and
        // stays live.
        //
        // The per-post gate comes first: a post that switches its own schema
        // off wins over an On for its type. Singular only: on an archive there
        // is no one post whose setting could speak for the page (#821).
        if (is_singular()) {
            $queried = get_queried_object_id();

            if ($queried > 0 && self::schema_suppressed_for_post((int) $queried)) {
                return false;
            }
        }

        if (class_exists('ThinkRank\\SEO\\Content_Type_Settings')) {
            return \ThinkRank\SEO\Content_Type_Settings::is_enabled_for_current(
                \ThinkRank\SEO\Content_Type_Settings::FEATURE_SCHEMA,
                self::master_switch_on()
            );
        }

        return self::master_switch_on();
    }

    /**
     * The site-wide schema master switch (Essential SEO -> Schema Manager).
     *
     * Memoised because inject_block_schema() asks once per matching block,
     * and Schema_Management_System's constructor builds a schema builder and a
     * cache manager and registers listeners: it is not something to spin up
     * per block. The switch is site-wide, so it cannot change within a
     * request.
     *
     * Public so every reader of the switch, the Content Type Matrix header
     * included, resolves it the same way (#1335).
     *
     * @since 2.18.0
     * @return bool
     */
    public static function master_switch_on(): bool {
        if (null === self::$master_switch_on) {
            self::$master_switch_on = true;

            if (class_exists('ThinkRank\\SEO\\Schema_Management_System')) {
                $settings = (new \ThinkRank\SEO\Schema_Management_System())->get_settings('site', null);

                // Absent means "not configured", which every other reader treats
                // as enabled; only a value that is present and off disables.
                self::$master_switch_on = !(array_key_exists('enabled', $settings) && empty($settings['enabled']));
            }
        }

        return self::$master_switch_on;
    }

    /**
     * Whether ThinkRank may emit a node of this @type for this request.
     *
     * output_allowed(), plus the per-type suppression of the post being viewed.
     * The graph drops suppressed nodes itself, but the block filter and every
     * builder FAQ, HowTo and TOC element print their own script and never pass
     * through it, so a post suppressing "HowTo" still published one from an
     * Elementor HowTo widget. Those emitters ask this instead of
     * output_allowed() (#821).
     *
     * @since 2.21.2
     *
     * @param string $type Top-level @type the emitter is about to print.
     * @return bool True when the node may be emitted.
     */
    public static function output_allowed_for_type(string $type): bool {
        if (!self::output_allowed()) {
            return false;
        }

        return !in_array(strtolower(trim($type)), self::suppressed_types_for_queried_post(), true);
    }

    /**
     * Types the post being viewed suppresses individually.
     *
     * Singular only: on an archive there is no one post whose setting could
     * speak for the page, the same rule output_allowed() applies to 'all'.
     *
     * @return string[] Lowercased type names.
     */
    private static function suppressed_types_for_queried_post(): array {
        if (!function_exists('is_singular') || !is_singular()) {
            return [];
        }

        $post_id = (int) get_queried_object_id();

        return $post_id > 0 ? self::suppressed_types_for_post($post_id) : [];
    }

    /**
     * Remove the @type nodes this post suppresses individually.
     *
     * Matches on @type case-insensitively, and on every entry when a node
     * declares an array of types, because "Article" and "BlogPosting" can both
     * describe one node and a user removing "Article" means that node.
     *
     * A node other nodes point at is still dropped. The alternative is keeping
     * markup the user asked to remove, and the @id pruning that follows leaves a
     * dangling reference rather than a wrong entity — which is the lesser of the
     * two, and the same trade the master switch already makes.
     *
     * @since 2.21.2
     *
     * @param array<int,array<string,mixed>> $graph Assembled nodes.
     * @return array<int,array<string,mixed>> Nodes that survive.
     */
    private function drop_suppressed_types(array $graph): array {
        $suppressed = self::suppressed_types_for_queried_post();

        if (empty($suppressed)) {
            return $graph;
        }

        $kept = [];

        foreach ($graph as $node) {
            if (!is_array($node)) {
                $kept[] = $node;
                continue;
            }

            $types = $node['@type'] ?? null;
            $types = is_array($types) ? $types : [$types];
            $drop  = false;

            foreach ($types as $type) {
                if (is_string($type) && in_array(strtolower($type), $suppressed, true)) {
                    $drop = true;
                    break;
                }
            }

            if (!$drop) {
                $kept[] = $node;
            }
        }

        return array_values($kept);
    }

    /**
     * Whether content rendering now may print its own inline JSON-LD.
     *
     * True only while rendering the singular post that is actually being
     * viewed. A listing (archive, blog home, search) renders many posts under
     * one URL, and an FAQPage or HowTo there would describe a document that
     * does not exist, beside a head that already declares a CollectionPage.
     * Outside a front-end query (the editor, a REST render) there is no page
     * to describe either.
     *
     * Moved here from Blocks_Manager, where the #400 fix applied it to the FAQ
     * block alone: the HowTo and TOC blocks and every builder FAQ, HowTo and
     * TOC widget echo their own script too, and kept printing it on every
     * listing that showed the post (#1329).
     *
     * @since 2.18.1
     * @return bool
     */
    public static function renders_queried_post(): bool {
        if (!function_exists('is_singular') || !is_singular()) {
            return false;
        }

        $queried_id = (int) get_queried_object_id();
        $current_id = (int) get_the_ID();

        // A secondary loop inside a singular template can render other posts;
        // their content is not this URL's content.
        return $queried_id > 0 && $queried_id === $current_id;
    }

    /**
     * Assemble and emit the graph. Safe to call more than once.
     *
     * @since 1.32.0
     * @return void
     */
    public function render(): void {
        if ($this->rendered || !$this->has_nodes()) {
            return;
        }

        // Every graph producer converges here, so this is the one place the
        // master switch has to hold for all of them (#688).
        if (!self::output_allowed()) {
            return;
        }

        // A 404 response represents no content, so there is nothing for
        // structured data to describe. The page-level producers already skip
        // this context, but the site-identity entity does not, so without this
        // guard every miss — including crawlers probing URLs that never existed
        // — emits a Person carrying email, telephone and birthDate (#481).
        if (is_404()) {
            return;
        }

        $this->rendered = true;

        $graph = $this->build_graph();

        // Per-type suppression, applied to the assembled graph rather than at the
        // producers. A node can arrive from any of four of them, from a block, or
        // from Pro's WooCommerce enricher, which never touches post meta — the
        // graph is the one place every node passes through (#821).
        $graph = $this->drop_suppressed_types($graph);

        /**
         * Filter the assembled schema graph before output.
         *
         * Receives every node ThinkRank is about to emit, already deduped and
         * linked, so add-ons can append or adjust nodes in one place.
         *
         * @since 1.32.0
         *
         * @param array $graph List of schema nodes ([] suppresses output).
         */
        $graph = apply_filters('thinkrank_schema_graph', $graph);

        // Drop empty properties across every node. An empty string is worse
        // than an absent one — "headline": "" fails Article validation harder
        // than omitting it — and Schema_Builder::clean_schema_array(), which was
        // written for exactly this, is never reached from the render path
        // (#471). Runs after the filter so add-on nodes are cleaned too.
        $graph = array_values(array_filter(array_map([$this, 'prune_empty_values'], $graph)));

        if (empty($graph)) {
            return;
        }

        // After the filter, so an add-on's nodes and references move with ours.
        $graph = $this->namespace_ids($graph);

        // One pass over the assembled graph, rather than at each producer.
        // @id and url values arrive from a dozen of them — some derived from
        // WordPress, some read straight out of stored settings — and on a
        // misconfigured site that produced a single graph carrying both
        // schemes at once, with @ids that no longer matched the canonical they
        // are supposed to identify (#638). Normalizing where the graph is
        // serialized is the only place that catches all of them, including
        // nodes an add-on added through the filter above.
        $graph = \ThinkRank\SEO\Url_Scheme::apply_deep($graph);

        $json = wp_json_encode(
            ['@context' => self::SCHEMA_CONTEXT, '@graph' => array_values($graph)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
                | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        if (false === $json) {
            return;
        }

        echo "<!-- ThinkRank Schema Graph -->\n";
        echo '<script type="application/ld+json" data-thinkrank="schema-graph">' . "\n";
        echo $json . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode with JSON_HEX_* cannot break out of the script block.
        echo '</script>' . "\n";
        echo "<!-- /ThinkRank Schema Graph -->\n";
    }

    /**
     * Whether ThinkRank's @id values should be namespaced on this request.
     *
     * Yoast, Rank Math, AIOSEO and Slim SEO all mint `<home>/#website`,
     * `<home>/#organization` and `<url>#breadcrumb`, the same fragments this
     * graph uses. With one of them active both graphs print on the page, and a
     * consumer treats nodes sharing an @id as one entity: Google merged the
     * two BreadcrumbList item lists into one and reported the homepage's
     * breadcrumb invalid (#1147). Off by default, so the @ids a site already
     * has (and Pro's references to `/#organization`) stay stable.
     *
     * @since 2.17.1
     * @return bool
     */
    private function namespaces_ids(): bool {
        $namespace = class_exists('ThinkRank\\Core\\SEO_Plugin_Detector')
            && \ThinkRank\Core\SEO_Plugin_Detector::has_seo_plugins();

        /**
         * Filter whether ThinkRank prefixes its schema @id fragments.
         *
         * True by default while another SEO plugin is active, so the two
         * graphs stay separate entities. Return true to keep ThinkRank's
         * nodes apart from JSON-LD printed by a theme or another plugin.
         *
         * @since 2.17.1
         *
         * @param bool $namespace Whether to prefix @id fragments with "thinkrank-".
         */
        return (bool) apply_filters('thinkrank_schema_namespace_ids', $namespace);
    }

    /**
     * Prefix every on-site @id fragment in the graph with "thinkrank-".
     *
     * Definitions and references are rewritten together, so `isPartOf`,
     * `breadcrumb` and `publisher` still point at the nodes they named. An
     * @id on another host is left alone: it names someone else's entity.
     *
     * @since 2.17.1
     *
     * @param array $graph Graph nodes.
     * @return array Graph with namespaced @id values.
     */
    private function namespace_ids(array $graph): array {
        if (!$this->namespaces_ids()) {
            return $graph;
        }

        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));

        return $this->namespace_ids_in($graph, $host);
    }

    /**
     * Recursive worker for namespace_ids().
     *
     * @since 2.17.1
     *
     * @param array  $value Node or property value.
     * @param string $host  The site's host.
     * @return array
     */
    private function namespace_ids_in(array $value, string $host): array {
        foreach ($value as $key => $item) {
            if ('@id' === $key && is_string($item)) {
                $value[$key] = $this->namespace_id($item, $host);
            } elseif (is_array($item)) {
                $value[$key] = $this->namespace_ids_in($item, $host);
            }
        }

        return $value;
    }

    /**
     * Prefix one @id's fragment when it belongs to this site.
     *
     * @since 2.17.1
     *
     * @param string $id   @id value.
     * @param string $host The site's host.
     * @return string
     */
    private function namespace_id(string $id, string $host): string {
        $hash = strpos($id, '#');

        if (false === $hash || $hash === strlen($id) - 1) {
            return $id;
        }

        $fragment = substr($id, $hash + 1);

        if (0 === strpos($fragment, self::ID_NAMESPACE)) {
            return $id;
        }

        $id_host = strtolower((string) wp_parse_url(substr($id, 0, $hash), PHP_URL_HOST));

        if ('' === $host || $id_host !== $host) {
            return $id;
        }

        return substr($id, 0, $hash + 1) . self::ID_NAMESPACE . $fragment;
    }

    /**
     * Replace an inline entity with an @id reference to an equivalent node.
     *
     * Matches on name so a post author is never silently collapsed into the
     * site's Person entity, and vice versa (#471).
     *
     * @since 1.16.0
     *
     * @param mixed $inline     The inline entity from the primary node.
     * @param array $candidates Nodes already in the graph, each with an @id.
     * @return array|null ['@id' => …] when a match is found, null otherwise.
     */
    private function link_to_node($inline, array $candidates): ?array {
        if (!is_array($inline) || empty($candidates)) {
            return null;
        }

        // Already a reference.
        if (isset($inline['@id']) && !isset($inline['name'])) {
            return null;
        }

        $inline_name = isset($inline['name']) ? trim((string) $inline['name']) : '';

        if ('' === $inline_name) {
            return null;
        }

        foreach ($candidates as $candidate) {
            $candidate_name = isset($candidate['name']) ? trim((string) $candidate['name']) : '';

            if ('' !== $candidate_name
                && 0 === strcasecmp($candidate_name, $inline_name)
                && !empty($candidate['@id'])
            ) {
                return ['@id' => $candidate['@id']];
            }
        }

        return null;
    }

    /**
     * Recursively drop empty properties from a schema node.
     *
     * Removes '', [], and null. Deliberately keeps numeric 0, boolean false and
     * the structural keys, which are all meaningful values.
     *
     * @since 1.16.0
     *
     * @param mixed $value Node or property value.
     * @return mixed Cleaned value.
     */
    private function prune_empty_values($value) {
        if (!is_array($value)) {
            return $value;
        }

        $cleaned = [];

        foreach ($value as $key => $item) {
            // Never prune the keys that give a node its identity.
            if (in_array($key, ['@context', '@type', '@id'], true)) {
                $cleaned[$key] = $item;
                continue;
            }

            if (is_array($item)) {
                $item = $this->prune_empty_values($item);

                if ([] === $item) {
                    continue;
                }

                $cleaned[$key] = $item;
                continue;
            }

            if (null === $item || '' === $item) {
                continue;
            }

            $cleaned[$key] = $item;
        }

        return $cleaned;
    }

    /**
     * Build the linked node list.
     *
     * @since 1.32.0
     * @return array
     */
    private function build_graph(): array {
        $selection = $this->select_primary_set();
        $primary   = $selection['winner'];
        $siblings  = $selection['siblings'];
        $faq       = $this->build_faq_node();
        $base      = $this->base_url($primary);

        // With no other page-level entity, the FAQ node is the page.
        if (null === $primary && null !== $faq) {
            $primary = ['schema' => $faq, 'type' => 'FAQPage'];
            $faq     = null;
        }

        $nodes         = [];
        $primary_id    = '';
        $primary_type  = '';
        $used_ids      = [];

        if (null !== $primary) {
            $node = $primary['schema'];

            // Key the @id off the node's resolved @type, not the configured one,
            // so an "Article" setting that renders BlogPosting reads #blogposting.
            $resolved_type = $this->effective_type($node, $primary['type']);

            $node = $this->assign_id($node, $base . '#' . strtolower($resolved_type), $used_ids);
            $primary_id   = $node['@id'];
            $primary_type = $resolved_type;
            $nodes['primary'] = $node;
        }

        // Entities deployed alongside the winner (Pro's Multi-Schema lets a post
        // carry an Article *and* a Recipe). They lost the page slot but were
        // deliberately deployed, so they stay in the graph linked to the primary
        // rather than being dropped.
        foreach ($siblings as $index => $sibling) {
            $node = $sibling['schema'];

            $node = $this->assign_id(
                $node,
                $base . '#' . strtolower($this->effective_type($node, $sibling['type'])),
                $used_ids
            );

            if ($primary_id !== '' && $node['@id'] !== $primary_id) {
                $node['isPartOf']         = $node['isPartOf'] ?? ['@id' => $primary_id];
                $node['mainEntityOfPage'] = $node['mainEntityOfPage'] ?? ['@id' => $primary_id];
            }

            $nodes['sibling_' . $index] = $node;
        }

        if (null !== $faq) {
            $faq = $this->assign_id($faq, $base . '#faq', $used_ids);

            if ($primary_id !== '') {
                $faq['isPartOf']         = ['@id' => $primary_id];
                $faq['mainEntityOfPage'] = ['@id' => $primary_id];
            }

            $nodes['faq'] = $faq;
        }

        $website_id         = '';
        $breadcrumb_id      = '';
        $organization_nodes = [];
        $person_nodes       = [];
        $site_org_id        = '';
        $site_person_id     = '';
        $site_org_ref       = home_url('/#organization');

        foreach ($this->supporting as $index => $node) {
            $type    = $node['@type'] ?? '';
            $slot    = $this->site_level_slot($type);
            $is_site = !isset($this->post_supporting[$index]);

            // The Site Identity fallback emits the configured organization_type
            // (Corporation, NGO, LocalBusiness, Restaurant, ...) with the
            // #organization @id already set, so that @id, not the type, is what
            // marks it as the site. Read before assign_id() can suffix it.
            $claims_site_org = $is_site && $site_org_ref === ($node['@id'] ?? null);

            if ('BreadcrumbList' === $type) {
                $node = $this->assign_id($node, $base . '#breadcrumb', $used_ids);
                $breadcrumb_id = $node['@id'];
            } elseif ('WebSite' === $type) {
                $node = $this->assign_id($node, home_url('/#website'), $used_ids);
                $website_id = $node['@id'];
            } elseif ($this->is_organization_type($type)) {
                // Organization or one of the subtypes organization_type offers
                // (Corporation, NGO, ...). The site's organization is published
                // under whichever one is configured, and it is the same entity
                // with the same @id either way; matching only the literal
                // "Organization" sent a Corporation to the page-scoped branch
                // below and left its relations out of the graph.
                $node = $this->assign_id($node, $site_org_ref, $used_ids);

                // Guarding on the canonical @id keeps publisher linking pointed
                // at the site's own entity, not a second organization node.
                if (home_url('/#organization') === $node['@id']) {
                    $organization_nodes[] = $node;
                }

                if ($is_site && '' === $site_org_id) {
                    $site_org_id = $node['@id'];
                }
            } elseif ('' !== $slot) {
                // Site-level entities describe the site, not the page, so their
                // @id must be stable across URLs. Falling through to the
                // page-scoped branch minted a fresh identity on every URL, so
                // one business became N entities in a crawler's graph and
                // nothing could reference it by @id (#471).
                // One entity, emitted once. The site identity and a per-post
                // deployment describe the same person or business, so both
                // arrive here claiming the same @id. assign_id() would resolve
                // that collision by minting "#person-2", turning a duplicate
                // into two competing entities that split the identity a
                // knowledge graph is meant to consolidate (#479).
                $duplicate_key = $this->find_same_entity($nodes, $slot, $node);

                if (null !== $duplicate_key) {
                    $nodes[$duplicate_key] = $this->merge_entity($nodes[$duplicate_key], $node);

                    if ($claims_site_org && '' === $site_org_id) {
                        $site_org_id = (string) ($nodes[$duplicate_key]['@id'] ?? '');
                    }

                    if ($index === $this->site_person_index) {
                        $site_person_id = (string) ($nodes[$duplicate_key]['@id'] ?? '');
                    }
                    continue;
                }

                $node = $this->assign_id($node, home_url('/#' . strtolower($slot)), $used_ids);

                // A site configured as a LocalBusiness (or a subtype) lands in
                // this slot rather than the Organization branch, and is still
                // the organization that publishes its articles.
                if ($claims_site_org && '' === $site_org_id) {
                    $site_org_id = $node['@id'];
                }

                if ('Person' === $slot) {
                    $person_nodes[] = $node;
                }

                if ($index === $this->site_person_index) {
                    $site_person_id = $node['@id'];
                }
            } elseif (is_string($type) && $type !== '') {
                $node = $this->assign_id($node, $base . '#' . strtolower($type), $used_ids);

                // A custom organization_type (Corporation, NGO, ...) is still
                // the site, see $claims_site_org above.
                if ($claims_site_org && '' === $site_org_id) {
                    $site_org_id = $node['@id'];
                }
            }

            // The relationships go on the site's own organization, which is
            // the node holding the canonical @id. Two producers build it, the
            // Schema Manager's deployed snapshot and the Site Identity
            // fallback, and this is the one point both reach, which is why the
            // relationships are attached here rather than in either of them
            // (#768).
            //
            // Keyed on the @id rather than the type, because organization_type
            // also offers LocalBusiness and its subtypes: the fallback then
            // publishes a LocalBusiness that still claims /#organization, and
            // it is placed by the LocalBusiness slot above, not the
            // organization branch. Pro's locations carry their own @id, so
            // they are never wired.
            //
            // The parent and sub-organizations this adds are Organization
            // nodes too, but they go straight into the graph rather than back
            // through this loop.
            if (home_url('/#organization') === ($node['@id'] ?? '')) {
                $attached = $this->attach_organization_relations($node, $used_ids);
                $node     = $attached['organization'];

                foreach ($attached['nodes'] as $relation_index => $relation) {
                    $nodes['organization_relation_' . $relation_index] = $relation;
                }
            }

            $nodes['supporting_' . $index] = $node;
        }

        // Link the page entity to the site and its breadcrumb trail.
        if (isset($nodes['primary'])) {
            if ($website_id !== '' && !isset($nodes['primary']['isPartOf'])) {
                $nodes['primary']['isPartOf'] = ['@id' => $website_id];
            }
            if (
                $breadcrumb_id !== ''
                && !isset($nodes['primary']['breadcrumb'])
                && $this->allows_breadcrumb($nodes['primary'], $primary_type)
            ) {
                $nodes['primary']['breadcrumb'] = ['@id' => $breadcrumb_id];
            }

            // Point publisher/author at the full nodes already in the graph.
            // They were emitted inline with no @id, so the graph described the
            // same publisher twice — and the richer node, the one carrying the
            // logo Google needs for Article, was not the one publisher
            // referenced (#471).
            //
            // The publisher of anything on this site is the site entity, so it
            // references that node outright. #471 linked it only when the
            // inline name matched the node's, and the inline publisher is
            // built from the WordPress site title while the node carries the
            // configured organization name: on any site whose brand differs
            // from its blog title the link never fired, and the page named
            // two publishers, the one it pointed at having no logo (#915).
            // On a site that represents a person, that person is the site
            // entity and publishes its pages (#1332). An Organization wins
            // over that Person when the site has both.
            //
            // The author is different. A post author and the site's Person
            // entity are frequently different people, so it is only collapsed
            // when the inline object names the SAME entity; matching on
            // position rather than identity would misattribute authorship.
            if (isset($nodes['primary']['publisher'])) {
                // The configured Organization first, then the Person the site
                // says it represents (add_site_person(), #1332). Any other
                // Person in the graph, deployed or per post, is not taken for
                // the publisher.
                $site_entity_id = '' !== $site_org_id ? $site_org_id : $site_person_id;

                if ('' !== $site_entity_id) {
                    $nodes['primary']['publisher'] = ['@id' => $site_entity_id];
                } else {
                    $linked = $this->link_to_node($nodes['primary']['publisher'], $organization_nodes);
                    if (null !== $linked) {
                        $nodes['primary']['publisher'] = $linked;
                    }
                }
            }

            if (isset($nodes['primary']['author'])) {
                $linked = $this->link_to_node($nodes['primary']['author'], $person_nodes);
                if (null !== $linked) {
                    $nodes['primary']['author'] = $linked;
                }
            }
        }

        // The graph carries @context once; per-node copies are redundant.
        foreach ($nodes as $key => $node) {
            unset($node['@context']);
            $nodes[$key] = $node;
        }

        return array_values($nodes);
    }

    /**
     * Pick the page-level entity, plus any deployed alongside it.
     *
     * Precedence arbitrates between *sources*, not between entities: a per-post
     * deployment beats the post-type-wide default, and the losing source is
     * dropped so one URL stops claiming to be several unrelated things (#355).
     *
     * Within the winning source every entity is kept. Deploying more than one
     * page-level schema on a post is exactly what Pro's Multi-Schema feature
     * exists to do (an Article that is also a Recipe), and silently discarding
     * the extras would delete markup the user deliberately published.
     *
     * @since 1.32.0
     * @return array{winner: array|null, siblings: array<int,array>}
     */
    private function select_primary_set(): array {
        if (empty($this->primary_candidates)) {
            return ['winner' => null, 'siblings' => []];
        }

        $best = PHP_INT_MAX;
        foreach ($this->primary_candidates as $candidate) {
            if ($candidate['rank'] < $best) {
                $best = $candidate['rank'];
            }
        }

        $kept = [];
        foreach ($this->primary_candidates as $candidate) {
            if ($candidate['rank'] === $best) {
                $kept[] = $candidate;
            }
        }

        return ['winner' => array_shift($kept), 'siblings' => array_values($kept)];
    }

    /**
     * Whether a node type is one the site's organization can be published as.
     *
     * The organization_type values other than LocalBusiness and its subtypes,
     * which have their own site-level slot ({@see site_level_slot()}).
     *
     * @since 2.22.0
     *
     * @param mixed $type The node's @type.
     * @return bool
     */
    private function is_organization_type($type): bool {
        return is_string($type)
            && in_array($type, \ThinkRank\Config\Schema_Settings_Config::ORGANIZATION_TYPES, true);
    }

    /**
     * The site-level entity a node's @type makes it, or '' for none.
     *
     * A LocalBusiness is published under the subtype the site chose in Local
     * SEO ("Dentist", "Restaurant"), but it is still the one business entity,
     * so every subtype shares the LocalBusiness slot: the same home-scoped
     * `/#localbusiness` @id it always had, and the same entity for
     * find_same_entity() to fold a per-post copy into. Matching the literal
     * type instead would have given a Dentist a fresh page-scoped @id on every
     * URL, the exact split #471 closed.
     *
     * @since 2.10.0
     *
     * @param mixed $type Node @type.
     * @return string 'LocalBusiness', 'Person' or ''.
     */
    private function site_level_slot($type): string {
        if (\ThinkRank\Config\Local_Business_Types_Config::is_local_business($type)) {
            return 'LocalBusiness';
        }

        return (is_string($type) && in_array($type, self::SITE_LEVEL_TYPES, true)) ? $type : '';
    }

    /**
     * Find an already-placed node describing the same entity as $node.
     *
     * Identity is `email` when both carry one — two people can share a name,
     * but not a mailbox — and a case-insensitive `name` match otherwise. A node
     * with neither never matches, so an unidentifiable entity is kept rather
     * than folded into an unrelated one.
     *
     * @since 2.0.2
     *
     * @param array  $nodes Nodes placed so far, keyed.
     * @param string $type  Site-level slot to match within (see site_level_slot()).
     * @param array  $node  Candidate node.
     * @return string|null Key of the matching node, or null.
     */
    private function find_same_entity(array $nodes, string $type, array $node): ?string {
        $email = isset($node['email']) ? strtolower(trim((string) $node['email'])) : '';
        $name  = isset($node['name']) ? trim((string) $node['name']) : '';

        if ('' === $email && '' === $name) {
            return null;
        }

        foreach ($nodes as $key => $placed) {
            if ($this->site_level_slot($placed['@type'] ?? '') !== $type) {
                continue;
            }

            $placed_email = isset($placed['email']) ? strtolower(trim((string) $placed['email'])) : '';

            if ('' !== $email && '' !== $placed_email) {
                if ($email === $placed_email) {
                    return (string) $key;
                }
                continue;
            }

            $placed_name = isset($placed['name']) ? trim((string) $placed['name']) : '';

            if ('' !== $name && '' !== $placed_name && 0 === strcasecmp($name, $placed_name)) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Fold a duplicate entity into the node already in the graph.
     *
     * Fills gaps only: a property the placed node already carries wins, so the
     * node that claimed the identity first keeps it, @id included. The
     * duplicate can still contribute properties the first copy lacked, which is
     * the point — between them they describe the entity more completely than
     * either does alone.
     *
     * @since 2.0.2
     *
     * @param array $placed    Node already in the graph.
     * @param array $duplicate Node describing the same entity.
     * @return array Merged node.
     */
    private function merge_entity(array $placed, array $duplicate): array {
        foreach ($duplicate as $key => $value) {
            if ('@id' === $key || '@type' === $key || '@context' === $key) {
                continue;
            }

            if (!isset($placed[$key]) || '' === $placed[$key] || [] === $placed[$key]) {
                $placed[$key] = $value;
            }
        }

        return $placed;
    }

    /**
     * Give a node a unique @id, keeping one it already carries.
     *
     * Two entities of the same type on one page (two deployed Articles, say)
     * would otherwise mint the same @id, which makes the graph ambiguous about
     * which node a reference points at.
     *
     * @since 1.32.0
     * @param array  $node     Node to stamp.
     * @param string $fallback @id to use when the node has none.
     * @param array  $used     Already-issued @id values, updated by reference.
     * @return array
     */
    private function assign_id(array $node, string $fallback, array &$used): array {
        $id = (isset($node['@id']) && is_string($node['@id']) && $node['@id'] !== '')
            ? $node['@id']
            : $fallback;

        if (isset($used[$id])) {
            $suffix = 2;
            while (isset($used[$id . '-' . $suffix])) {
                $suffix++;
            }
            $id .= '-' . $suffix;
        }

        $used[$id]   = true;
        $node['@id'] = $id;

        return $node;
    }

    /**
     * Attach parentOrganization / subOrganization / brand, with their nodes.
     *
     * Loaded defensively for the same reason the Bricks resolver is: this class
     * runs in contexts where the SEO-namespace autoloader is not guaranteed.
     *
     * @since 2.22.0
     * @param array               $node The site's Organization node.
     * @param array<string, bool> $used Identifiers already claimed in this graph.
     * @return array{organization: array, nodes: array<int, array>}
     */
    private function attach_organization_relations(array $node, array &$used): array {
        $unchanged = ['organization' => $node, 'nodes' => []];

        if (!class_exists('ThinkRank\\SEO\\Organization_Relations')) {
            $file = THINKRANK_PLUGIN_DIR . 'includes/seo/class-organization-relations.php';
            if (!file_exists($file)) {
                return $unchanged;
            }
            require_once $file;
        }

        if (!class_exists('ThinkRank\\SEO\\Schema_Management_System')) {
            return $unchanged;
        }

        $settings = (new \ThinkRank\SEO\Schema_Management_System())->get_settings('site', null);

        if (!is_array($settings)) {
            return $unchanged;
        }

        $attached = \ThinkRank\SEO\Organization_Relations::attach($node, $settings);

        // Claim each relation's @id so a later node cannot be assigned the same
        // one and quietly become a second entity with the same identity.
        foreach ($attached['nodes'] as $relation) {
            if (isset($relation['@id']) && is_string($relation['@id'])) {
                $used[$relation['@id']] = true;
            }
        }

        return $attached;
    }

    /**
     * Whether ThinkRank should emit a FAQPage on this request.
     *
     * ThinkRank emitted its FAQPage unconditionally, so a URL whose FAQ was
     * already published by another plugin carried two FAQPage entities — each
     * valid on its own, together ambiguous about which one describes the page
     * (#494).
     *
     * The answer cannot be read off the rendered page. Third-party FAQ schema
     * is typically printed in `wp_footer` from data its widget only gathers
     * while the body renders, which is long after this graph goes out in
     * `wp_head`; at the moment of the decision the foreign FAQPage does not
     * exist yet, in the buffer or anywhere else. Detection therefore inspects
     * the stored post content, the same way collect_elementor_faq() finds
     * ThinkRank's own widget.
     *
     * @since 2.1.0
     * @return bool
     */
    private function should_emit_faqpage(): bool {
        if (null !== $this->emit_faqpage) {
            return $this->emit_faqpage;
        }

        $post = (function_exists('is_singular') && is_singular()) ? get_post() : null;
        if (!$post instanceof \WP_Post) {
            $post = null;
        }

        $emit = !$this->has_foreign_faq_source($post);

        /**
         * Filter whether ThinkRank emits its FAQPage entity.
         *
         * Return false from a plugin that publishes its own FAQPage on the same
         * URL and ThinkRank drops its FAQ node, leaving the page one
         * unambiguous FAQPage. ThinkRank already defaults this to false for the
         * FAQ sources it recognises, so the filter is for the ones it does not
         * — or for forcing its FAQPage back on.
         *
         * @since 2.1.0
         *
         * @param bool          $emit Whether to emit the FAQPage node.
         * @param \WP_Post|null $post Post being viewed, or null when not singular.
         */
        $this->emit_faqpage = (bool) apply_filters('thinkrank_emit_faqpage', $emit, $post);

        return $this->emit_faqpage;
    }

    /**
     * Whether another plugin or the page builder publishes a FAQPage here.
     *
     * The same test ThinkRank uses to stand its own FAQPage down, exposed so
     * the answer-ready check and get-faq can credit a FAQPage that ThinkRank
     * does not print itself (#1607).
     *
     * @since 2.24.1
     * @param \WP_Post $post Post to inspect.
     * @return bool
     */
    public static function has_third_party_faqpage(\WP_Post $post): bool {
        return (new self())->has_foreign_faq_source($post);
    }

    /**
     * Whether another plugin publishes a FAQPage for this post.
     *
     * @since 2.1.0
     * @param \WP_Post|null $post Post being viewed.
     * @return bool
     */
    private function has_foreign_faq_source(?\WP_Post $post): bool {
        if (!$post instanceof \WP_Post) {
            return false;
        }

        return $this->has_foreign_elementor_faq($post) || $this->has_foreign_bricks_faq($post);
    }

    /**
     * Whether an Elementor widget on this post publishes a FAQPage.
     *
     * @since 2.1.0
     * @param \WP_Post $post Post being viewed.
     * @return bool
     */
    private function has_foreign_elementor_faq(\WP_Post $post): bool {
        // A page switched back to the block editor keeps its Elementor tree,
        // but Elementor no longer renders it, so nothing in it reaches the page.
        if ('builder' !== (string) get_post_meta($post->ID, '_elementor_edit_mode', true)) {
            return false;
        }

        $raw = get_post_meta($post->ID, '_elementor_data', true);
        if (empty($raw) || !is_string($raw)) {
            return false;
        }

        $elements = json_decode($raw, true);

        return is_array($elements) && $this->elements_have_foreign_faq($elements);
    }

    /**
     * Whether a Bricks element on this post publishes a FAQPage.
     *
     * Bricks' accordions emit their FAQPage from the body render, so — exactly
     * as with EA's accordion — the stored tree is the only signal available at
     * `wp_head`, where this decision has to be made.
     *
     * The tree comes from Builder_Content rather than a direct meta read: a
     * Bricks page's content can live on a content template, be assembled from
     * components, or be stored but not rendered because the post was switched
     * back to the block editor. Reading the meta key here would get all three
     * wrong (#649).
     *
     * @since 2.3.1
     * @param \WP_Post $post Post being viewed.
     * @return bool
     */
    private function has_foreign_bricks_faq(\WP_Post $post): bool {
        foreach ($this->bricks_tree((int) $post->ID) as $element) {
            if (is_array($element) && $this->bricks_element_publishes_faq($element)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one Bricks element will put a FAQPage on the page.
     *
     * Mirrors Bricks' own emission condition rather than trusting the toggle:
     * `accordion` records a question only for an item that has BOTH a title and
     * content, so an armed but empty accordion publishes nothing and must not
     * cost the page ThinkRank's FAQ node. `accordion-nested` builds its items
     * from child elements instead of a repeater, so having children is the
     * equivalent test there.
     *
     * @since 2.3.1
     * @param array $element One Bricks element.
     * @return bool
     */
    private function bricks_element_publishes_faq(array $element): bool {
        $name = is_string($element['name'] ?? null) ? $element['name'] : '';
        if (!in_array($name, self::FOREIGN_FAQ_BRICKS_ELEMENTS, true)) {
            return false;
        }

        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];

        // Bricks writes a checkbox as `true`, and clears it by removing the key.
        if (empty($settings['faqSchema'])) {
            return false;
        }

        if ('accordion-nested' === $name) {
            return !empty($element['children']) && is_array($element['children']);
        }

        $items = is_array($settings['accordions'] ?? null) ? $settings['accordions'] : [];

        foreach ($items as $item) {
            if (is_array($item)
                && '' !== trim((string) ($item['title'] ?? ''))
                && '' !== trim((string) ($item['content'] ?? ''))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Bricks element tree that renders for a post.
     *
     * @since 2.3.1
     * @param int $post_id Post being viewed.
     * @return array<int,mixed>
     */
    private function bricks_tree(int $post_id): array {
        if (!class_exists('ThinkRank\\SEO\\Builder_Content')) {
            $file = THINKRANK_PLUGIN_DIR . 'includes/seo/class-builder-content.php';
            if (!file_exists($file)) {
                return [];
            }
            require_once $file;
        }

        return \ThinkRank\SEO\Builder_Content::bricks_tree($post_id);
    }

    /**
     * Recurse an Elementor element tree looking for a third-party FAQ producer.
     *
     * @since 2.1.0
     * @param array $elements Elementor elements.
     * @return bool
     */
    private function elements_have_foreign_faq(array $elements): bool {
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }

            // Stored JSON, so nothing guarantees the shape: a non-string
            // widgetType would be an illegal array offset, not a miss.
            $widget   = is_string($element['widgetType'] ?? null) ? $element['widgetType'] : '';
            $gate     = self::FOREIGN_FAQ_WIDGETS[$widget] ?? '';
            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];

            if ($gate !== '' && 'yes' === ($settings[$gate] ?? '')) {
                return true;
            }

            if ($this->atomic_element_publishes_faq($element, $settings)) {
                return true;
            }

            if (!empty($element['elements']) && is_array($element['elements'])
                && $this->elements_have_foreign_faq($element['elements'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one Elementor V4 atomic element will put a FAQPage on the page.
     *
     * @since 2.24.1
     * @param array $element  One Elementor element.
     * @param array $settings Its settings.
     * @return bool
     */
    private function atomic_element_publishes_faq(array $element, array $settings): bool {
        $type = is_string($element['elType'] ?? null) ? $element['elType'] : '';
        if (!isset(self::FOREIGN_FAQ_ATOMIC_ELEMENTS[$type])) {
            return false;
        }

        [$prop, $item_type] = self::FOREIGN_FAQ_ATOMIC_ELEMENTS[$type];

        $value = $settings[$prop] ?? false;
        if (is_array($value)) {
            $value = $value['value'] ?? false;
        }

        if (true !== $value && 'yes' !== $value) {
            return false;
        }

        foreach ((array) ($element['elements'] ?? []) as $child) {
            if (is_array($child) && $item_type === ($child['elType'] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the single FAQ node, if any questions were collected.
     *
     * Gated on should_emit_faqpage(): every FAQ source in the plugin — the
     * block, the Elementor widget, a deployed row and the post-type default —
     * funnels through here, so this is the one place that can hold the whole
     * plugin's FAQPage back (#494).
     *
     * @since 1.32.0
     * @return array|null
     */
    private function build_faq_node(): ?array {
        if (empty($this->faq_entities) || !$this->should_emit_faqpage()) {
            return null;
        }

        return [
            '@type'      => 'FAQPage',
            'mainEntity' => array_values($this->faq_entities),
        ];
    }

    /**
     * Base URL for @id values.
     *
     * @since 1.32.0
     * @return string
     */
    private function base_url(?array $primary): string {
        if (is_singular()) {
            $permalink = get_permalink();
            if (is_string($permalink) && $permalink !== '') {
                return $permalink;
            }
        }

        // Archives are not singular, so fall back to the URL the page entity
        // already resolved for itself. Without this every archive would mint the
        // same "<home>#collectionpage" @id and two categories would collide.
        $url = $primary['schema']['url'] ?? null;
        if (is_string($url) && $url !== '') {
            return $url;
        }

        // No page entity: key off the page's own canonical, so a breadcrumb
        // on an archive without one does not claim the homepage's
        // #breadcrumb @id (#1336). Search and 404 have no canonical.
        if (!is_front_page() && class_exists(SEO_Manager::class)) {
            $canonical = SEO_Manager::get_non_singular_canonical_url();
            if ('' !== $canonical) {
                return $canonical;
            }
        }

        return home_url('/');
    }
}
