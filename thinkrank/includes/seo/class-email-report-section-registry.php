<?php
/**
 * Email Report Section Registry
 *
 * Holds the ordered list of section objects that make up the email body.
 * Free code registers the six built-in sections at boot. Other plugins add
 * sections by hooking `thinkrank_email_report_register_sections` and calling
 * register().
 *
 * @package ThinkRank
 * @subpackage SEO
 * @since 1.9.0
 */

declare(strict_types=1);

namespace ThinkRank\SEO;

use ThinkRank\SEO\Email_Report_Sections\Email_Report_Section_Interface;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Email_Report_Section_Registry
 *
 * @since 1.9.0
 */
final class Email_Report_Section_Registry {

    /**
     * @var array<string,Email_Report_Section_Interface>
     */
    private array $sections = [];

    /**
     * The plugin's own sections, by key. They are part of the plugin's
     * report whatever a hook does to the list (#1827); see resolve_for().
     *
     * @var array<string,Email_Report_Section_Interface>
     */
    private array $built_in = [];

    /**
     * Register one of the plugin's own sections.
     *
     * @since 2.26.2
     */
    public function register_built_in(Email_Report_Section_Interface $section): void {
        $this->built_in[$section->key()] = $section;
        $this->register($section);
    }

    /**
     * Register a section. Last writer wins on key collision so an extension
     * can intentionally override a built-in section if it ever needs to.
     */
    public function register(Email_Report_Section_Interface $section): void {
        $this->sections[$section->key()] = $section;
    }

    /**
     * Drop a section by key. Free code shouldn't call this — it's here
     * for tests and extensions.
     */
    public function unregister(string $key): void {
        unset($this->sections[$key]);
    }

    /**
     * @return array<string,Email_Report_Section_Interface>
     */
    public function all(): array {
        return $this->sections;
    }

    /**
     * Resolve the ordered section list for one report. Returned in the order
     * they should render.
     *
     * The plugin's own report holds every built-in section, plus whatever
     * else `sections_enabled` names. Hooks add sections to it and reorder
     * it; a built-in section a hook drops, unregisters or leaves out of the
     * catalog is put back, so no filter turns the fixed report into one
     * with a section choice (#1827).
     *
     * An add-on that runs its own report names its sections when it calls
     * Email_Report_Generator::run_report(). That list arrives here as
     * `sections_chosen` and is taken as given.
     *
     * @param array $config Resolved Email Report config.
     * @return array<int,Email_Report_Section_Interface>
     */
    public function resolve_for(array $config): array {
        $chosen  = $config['sections_chosen'] ?? null;
        $own     = !is_array($chosen);
        $enabled = $own ? (array) ($config['sections_enabled'] ?? []) : $chosen;

        $resolved = [];
        foreach ($this->sections as $key => $section) {
            if (!in_array($key, $enabled, true) && !($own && isset($this->built_in[$key]))) {
                continue;
            }
            $resolved[$key] = $section;
        }

        /**
         * Filter the ordered section list for a single report.
         *
         * Add a section or change the order. In the plugin's own report a
         * built-in section removed here is put back.
         *
         * @since 1.9.0
         *
         * @param array<string,Email_Report_Section_Interface> $resolved Ordered sections, key => section.
         * @param array                                        $config   Resolved config.
         */
        $resolved = apply_filters('thinkrank_email_report_sections', $resolved, $config);

        // Re-validate after filter: drop anything that doesn't implement the contract.
        $resolved = array_values(array_filter(
            is_array($resolved) ? $resolved : [],
            static fn ($s) => $s instanceof Email_Report_Section_Interface
        ));

        if (!$own) {
            return $resolved;
        }

        $present = [];
        foreach ($resolved as $section) {
            $present[$section->key()] = true;
        }
        foreach ($this->built_in as $key => $section) {
            if (!isset($present[$key])) {
                $resolved[] = $this->sections[$key] ?? $section;
            }
        }

        return $resolved;
    }

    /**
     * Section catalog for the admin UI, in registry order.
     *
     * @return array<int,array{key:string,label:string,default_enabled:bool}>
     */
    public function describe_for_ui(): array {
        $out = [];
        foreach ($this->sections as $key => $section) {
            $out[] = [
                'key' => $key,
                'label' => $section->label(),
                'default_enabled' => $section->default_enabled(),
            ];
        }
        return $out;
    }
}
