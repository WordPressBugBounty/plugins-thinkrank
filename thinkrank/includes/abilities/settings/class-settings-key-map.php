<?php
/**
 * Shared setting-key declarations for the settings abilities.
 *
 * @package ThinkRank\Abilities\Settings
 * @since 2.1.1
 */

declare(strict_types=1);

namespace ThinkRank\Abilities\Settings;

use ThinkRank\SEO\Site_Identity_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The keys each settings category exposes over the abilities layer, and their
 * JSON types.
 *
 * Declared once and shared by the get/update pair for each category, because
 * two hand-maintained allowlists per category is how the gap opened in the
 * first place: site identity exposed 13 of its 54 keys and sitemap 8 of its 20,
 * so an MCP agent could neither read nor set any title template, the whole
 * business/Local SEO block, or the sitemap index toggle — and, since the read
 * ability omitted them silently, had no way to tell its picture was incomplete
 * (#518).
 *
 * AbilitySettingsCoverageTest walks each manager's get_known_setting_keys()
 * against these maps and fails when a category gains a key that is neither
 * exposed here nor listed as deliberately excluded, so the drift cannot recur
 * unnoticed.
 *
 * @since 2.1.1
 */
final class Settings_Key_Map {

	/**
	 * `site_identity` keys that belong to another ability.
	 *
	 * Not gaps: each is already reachable, and exposing it twice would give an
	 * agent two ways to write the same row.
	 *
	 * @var array<string,string> Key => the ability that owns it.
	 */
	public const SITE_IDENTITY_ELSEWHERE = [
		'robots_txt_content'  => 'thinkrank/update-robots-txt',
		'custom_robots_rules' => 'thinkrank/update-robots-txt',
		'knowledge_graph'     => 'thinkrank/update-schema-settings',
		'organization_schema' => 'thinkrank/update-schema-settings',
		'post_title'          => 'thinkrank/update-global-settings',
		'page_title'          => 'thinkrank/update-global-settings',
	];

	/**
	 * `sitemap` keys that are derived state rather than settings.
	 *
	 * @var array<string,string> Key => why it is not exposed.
	 */
	public const SITEMAP_ELSEWHERE = [
		'last_generated'  => 'written by the generator, not a setting',
		'sitemap_urls'    => 'written by the generator, not a setting',
		'selected_preset' => 'UI marker the settings screen maintains for itself',
	];

	/**
	 * JSON schema properties for every exposed `site_identity` key.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function site_identity(): array {
		return [
			// Core.
			'enabled'                  => self::boolean( __( 'Whether site identity management is active.', 'thinkrank' ) ),
			'site_name'                => self::string( __( 'Official name of the site, used in titles and schema.', 'thinkrank' ) ),
			'site_description'         => self::string( __( 'Short description of the site.', 'thinkrank' ) ),
			'tagline'                  => self::string( __( 'Site tagline.', 'thinkrank' ) ),
			'alternate_name'           => self::alternate_name(),
			// Unset first: read() reads a value outside the enum as its first
			// entry, and an unset identity is what these fall back to (#1344).
			'identity_type'            => self::choice( __( 'What the site is. An empty string means not set.', 'thinkrank' ), array_merge( [ '' ], Site_Identity_Manager::IDENTITY_TYPES ) ),
			'represents'               => self::choice( __( 'Whether the site represents a person or an organization. An empty string means not set.', 'thinkrank' ), array_merge( [ '' ], Site_Identity_Manager::REPRESENTS ) ),
			'default_meta_description' => self::string( __( 'Meta description used where no more specific one is set.', 'thinkrank' ) ),
			'default_social_image'     => self::string( __( 'URL of the fallback social sharing image.', 'thinkrank' ) ),
			'social_media_accounts'    => [
				'type'        => 'array',
				'description' => __( 'Profile URLs for the site\'s social accounts.', 'thinkrank' ),
				'items'       => [ 'type' => 'string' ],
			],

			// Titles. These are %token% templates; the manager sanitizes them
			// without stripping their tokens.
			'title_template'           => self::choice( __( 'Named title layout.', 'thinkrank' ), Site_Identity_Manager::title_template_names() ),
			'title_separator'          => self::choice( __( 'Separator between title parts: pipe (|), dash (-), bullet, colon, greater (>) or tilde (~).', 'thinkrank' ), Site_Identity_Manager::title_separator_names() ),
			'homepage_title'           => self::template( __( 'the homepage', 'thinkrank' ), '' ),
			'homepage_description'     => self::string(
				sprintf(
					/* translators: %s: the list of available variable tags. */
					__( 'Meta description for the homepage when it lists the latest posts. Available tags: %s. A static front page uses its own page description instead.', 'thinkrank' ),
					'%site_title%, %site_name%, %site_description%, %tagline%, %sep%'
				)
			),
			'category_title'           => self::template( __( 'category archives', 'thinkrank' ), '%category_title%, %category%' ),
			'tag_title'                => self::template( __( 'tag archives', 'thinkrank' ), '%tag_title%' ),
			'author_title'             => self::template( __( 'author archives', 'thinkrank' ), '%author_name%' ),
			'search_title'             => self::template( __( 'search results pages', 'thinkrank' ), '%search_term%' ),
			'archive_title'            => self::template( __( 'date and other archives', 'thinkrank' ), '%archive_title%' ),

			// Breadcrumbs.
			'breadcrumbs_enabled'      => self::boolean( __( 'Whether breadcrumb markup is generated.', 'thinkrank' ) ),
			'breadcrumb_type'          => self::choice( __( 'Breadcrumb structure.', 'thinkrank' ), Site_Identity_Manager::breadcrumb_type_names() ),
			'breadcrumb_home_text'     => self::string( __( 'Label for the home link in breadcrumbs.', 'thinkrank' ) ),
			'breadcrumb_separator'     => self::string( __( 'Separator drawn between breadcrumb items.', 'thinkrank' ) ),
			'breadcrumb_prefix'        => self::string( __( 'Text shown before the breadcrumb trail.', 'thinkrank' ) ),
			'show_current_page'        => self::boolean( __( 'Whether the current page appears in its own breadcrumb trail.', 'thinkrank' ) ),
			'breadcrumb_use_seo_title' => self::boolean( __( 'Whether breadcrumb labels use the SEO title of a post or term when one is set, instead of its raw title.', 'thinkrank' ) ),

			// Brand imagery.
			'logo_url'                 => self::string( __( 'URL of the site logo.', 'thinkrank' ) ),
			'favicon_url'              => self::string( __( 'URL of the site favicon.', 'thinkrank' ) ),
			'apple_touch_icon_url'     => self::string( __( 'URL of the Apple touch icon.', 'thinkrank' ) ),

			// Homepage hero.
			'hero_title'               => self::string( __( 'Homepage hero heading.', 'thinkrank' ) ),
			'hero_subtitle'            => self::string( __( 'Homepage hero subheading.', 'thinkrank' ) ),
			'hero_cta_text'            => self::string( __( 'Label on the homepage hero call to action.', 'thinkrank' ) ),
			'hero_cta_url'             => self::string( __( 'URL the homepage hero call to action points at.', 'thinkrank' ) ),
			'hero_background_image'    => self::string( __( 'URL of the homepage hero background image.', 'thinkrank' ) ),

			// Business / Local SEO. Feeds LocalBusiness schema.
			'local_seo_enabled'        => self::boolean( __( 'Whether Local SEO output and LocalBusiness schema are enabled.', 'thinkrank' ) ),
			'business_name'            => self::string( __( 'Registered business name.', 'thinkrank' ) ),
			// Enumerated rather than free-form: the value goes straight into
			// LocalBusiness schema, so an invented type is invalid structured
			// data. ~150 schema.org subtypes are accepted (#623).
			//
			// '' is in the list because it is a real stored state ("not set"):
			// the store holds it on every site that never opened Local SEO, and
			// without it the READ ability failed its own output schema on those
			// sites and there was no way to clear the value over MCP. It goes
			// last so the root stays first, which read() falls back to.
			'business_type'            => [
				'type'        => 'string',
				'enum'        => array_merge( \ThinkRank\Config\Local_Business_Types_Config::get_types(), [ '' ] ),
				'description' => __( 'schema.org LocalBusiness type, e.g. "Restaurant", "HealthAndBeautyBusiness". "LocalBusiness" is the general-purpose default and is always valid. An empty string means not set, and is published as LocalBusiness.', 'thinkrank' ),
			],
			'business_email'           => self::string( __( 'Public contact email address.', 'thinkrank' ) ),
			'business_phone'           => self::string( __( 'Public contact telephone number.', 'thinkrank' ) ),
			'business_address'         => self::string( __( 'Street address.', 'thinkrank' ) ),
			'business_city'            => self::string( __( 'City or locality.', 'thinkrank' ) ),
			'business_state'           => self::string( __( 'State, province or region.', 'thinkrank' ) ),
			'business_country'         => self::string( __( 'Country.', 'thinkrank' ) ),
			'business_postal_code'     => self::string( __( 'Postal or ZIP code.', 'thinkrank' ) ),
			'business_latitude'        => self::string( __( 'Latitude of the business location, in decimal degrees.', 'thinkrank' ) ),
			'business_longitude'       => self::string( __( 'Longitude of the business location, in decimal degrees.', 'thinkrank' ) ),
			'business_price_range'     => self::string( __( 'Price range indicator, e.g. "$$".', 'thinkrank' ) ),
			'business_hours'           => self::business_hours(),

			// Indexing.
			'allow_search_engines'     => self::boolean( __( 'Whether search engines are allowed to index the site; off, robots.txt disallows every crawler. Also needs the indexing:write scope.', 'thinkrank' ) ),
			'query_protection'         => self::boolean( __( 'Whether a URL whose content selector resolved to nothing (for example ?post_type=nosuchtype) answers 404 instead of serving the blog listing at 200.', 'thinkrank' ) ),
			'canonical_scheme'         => [
				'type'        => 'string',
				'description' => __( 'Scheme for canonical URLs, og:url, schema @ids and sitemap entries. "automatic" follows WordPress; the other two override it, for a site behind a proxy that terminates TLS and leaves WordPress reporting the wrong scheme.', 'thinkrank' ),
				'enum'        => \ThinkRank\SEO\Url_Scheme::MODES,
			],
			'robots_txt_enabled'       => self::boolean( __( 'Whether ThinkRank manages robots.txt; turning it off deletes the file ThinkRank wrote. Its contents are set with thinkrank/update-robots-txt. Also needs the indexing:write scope.', 'thinkrank' ) ),

			// RSS feeds.
			'feed_excerpt_only'        => self::boolean( __( 'Whether feed entries are shortened to an excerpt instead of carrying the full post.', 'thinkrank' ) ),
			'feed_source_link'         => self::boolean( __( 'Whether each feed entry is signed with a link back to the original post and the site.', 'thinkrank' ) ),
			'feed_noindex'             => self::boolean( __( 'Whether feeds are served with X-Robots-Tag: noindex. Leave off for a podcast feed, which needs to be indexable.', 'thinkrank' ) ),
			'ai_crawler_rules'         => self::ai_crawler_rules(),
		];
	}

	/**
	 * JSON schema properties for every exposed `sitemap` key.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function sitemap(): array {
		return [
			'enabled'                    => self::boolean( __( 'Whether XML sitemap generation is active.', 'thinkrank' ) ),
			'delivery_mode'              => [
				'type'        => 'string',
				'enum'        => \ThinkRank\SEO\Sitemap_Generator::DELIVERY_MODES,
				'description' => __( 'How the sitemap reaches crawlers. "auto" writes files when the WordPress root is writable and serves the sitemap from WordPress when it is not. "static" always writes files, and fails where that is not possible. "dynamic" always serves from WordPress and writes nothing.', 'thinkrank' ),
			],
			'auto_generate'              => self::boolean( __( 'Whether the sitemap regenerates automatically when content changes.', 'thinkrank' ) ),
			'use_sitemap_index'          => self::boolean( __( 'Whether to publish a sitemap index that links per-type sitemaps, rather than one flat file.', 'thinkrank' ) ),
			'links_per_sitemap'          => [
				'type'        => 'integer',
				'description' => __( 'Maximum URLs per sitemap file before it is split.', 'thinkrank' ),
				'minimum'     => 1,
				'maximum'     => 50000,
			],
			'custom_url_pattern'         => self::string( __( 'Filename pattern for generated sitemaps, e.g. "sitemap-{type}.xml".', 'thinkrank' ) ),
			'enable_styling'             => self::boolean( __( 'Whether each sitemap gets a styled HTML view for reading it in a browser. The XML crawlers read is unchanged.', 'thinkrank' ) ),
			'ping_search_engines'        => self::boolean( __( 'Whether search engines are notified after the sitemap is regenerated.', 'thinkrank' ) ),
			'local_sitemap_enabled'      => self::boolean( __( 'Whether local-sitemap.xml is published for the business set in Site Identity. Off leaves the business details and LocalBusiness schema in place and drops the file from the sitemap index and robots.txt.', 'thinkrank' ) ),

			// How the styled sitemap looks. All four need enable_styling on.
			'styling_logo'               => self::boolean( __( 'Whether a logo is shown above the sitemap heading. Requires enable_styling.', 'thinkrank' ) ),
			'styling_logo_url'           => self::string( __( 'URL of the sitemap logo image. Empty falls back to the site icon.', 'thinkrank' ) ),
			'styling_color_main'         => self::string( __( 'Hex colour ("#rrggbb") for the sitemap header, links and table head. Empty keeps the stock palette.', 'thinkrank' ) ),
			'styling_color_accent'       => self::string( __( 'Hex colour ("#rrggbb") for the header gradient end and link hovers. Empty keeps the stock palette.', 'thinkrank' ) ),

			// What goes in.
			'include_posts'              => self::boolean( __( 'Whether posts are included.', 'thinkrank' ) ),
			'include_pages'              => self::boolean( __( 'Whether pages are included.', 'thinkrank' ) ),
			'include_categories'         => self::boolean( __( 'Whether category archives are included.', 'thinkrank' ) ),
			'include_tags'               => self::boolean( __( 'Whether tag archives are included.', 'thinkrank' ) ),
			'include_images'             => self::boolean( __( 'Whether image entries are included for each URL.', 'thinkrank' ) ),
			'include_featured_images'    => self::boolean( __( 'Whether featured images are included as image entries.', 'thinkrank' ) ),

			// What stays out.
			'exclude_posts'              => self::string( __( 'Comma-separated post IDs to leave out.', 'thinkrank' ) ),
			'exclude_terms'              => self::string( __( 'Comma-separated term IDs to leave out.', 'thinkrank' ) ),
			'exclude_password_protected' => self::boolean( __( 'Whether password-protected posts are left out.', 'thinkrank' ) ),
		];
	}

	/**
	 * Read the exposed keys out of a manager's stored settings.
	 *
	 * The store keeps everything as strings ("1"/""), so each value is coerced
	 * back to the type the schema advertises before it reaches an agent.
	 *
	 * The same properties are the read ability's OUTPUT schema, which the
	 * Abilities API validates, and one value that fails it fails the whole
	 * call. So what comes out has to fit the schema for any stored value, not
	 * only for what today's save path writes: a business type imported before
	 * the list was enumerated, or a crawler rule whose crawler a filter has
	 * since removed, used to turn every get-site-identity-settings call into
	 * ability_invalid_output. Hence the recursion into objects, and the enum
	 * fallback in read_value().
	 *
	 * @param array<string, array<string, mixed>> $properties Schema properties for the category.
	 * @param array<string, mixed>                $stored     Settings as the manager returns them.
	 * @return array<string, mixed> Exposed settings, one entry per declared key.
	 */
	public static function read( array $properties, array $stored ): array {
		$out = [];

		foreach ( $properties as $key => $property ) {
			$out[ $key ] = self::read_value( $property, $stored[ $key ] ?? null );
		}

		return $out;
	}

	/**
	 * Coerce one stored value to the shape its property declares.
	 *
	 * An enumerated string that holds something outside its enum reads as the
	 * enum's FIRST entry. Every enum in this map is ordered so that entry is
	 * the value its manager falls back to for anything unrecognised
	 * (`automatic`, `auto`, `allow`, `LocalBusiness`), so the agent is told
	 * what the site actually does rather than a value it would be refused if
	 * it wrote it back.
	 *
	 * @since 2.10.0
	 *
	 * @param array<string, mixed> $property Schema property.
	 * @param mixed                $value    Stored value, or null when absent.
	 * @return mixed
	 */
	private static function read_value( array $property, $value ) {
		$type = $property['type'] ?? 'string';

		// A union type ('string' or a list of them) keeps whichever shape
		// it arrived in: casting to string would flatten a list, and
		// casting to array would replace a name with [] (#692).
		if ( is_array( $type ) ) {
			return is_array( $value )
				? array_values( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) )
				: ( is_scalar( $value ) ? (string) $value : '' );
		}

		switch ( $type ) {
			case 'boolean':
				return (bool) $value;
			case 'integer':
				return (int) $value;
			case 'array':
				if ( ! is_array( $value ) ) {
					return [];
				}
				if ( isset( $property['items'] ) && is_array( $property['items'] ) ) {
					$items = $property['items'];
					return array_values( array_map( static fn( $item ) => self::read_value( $items, $item ), $value ) );
				}
				return $value;
			case 'object':
				// An empty map JSON-encodes as `[]`, which a client validating
				// against the output schema rejects. business_hours and
				// ai_crawler_rules are both unset on a fresh install (#1089).
				if ( ! is_array( $value ) || [] === $value ) {
					return new \stdClass();
				}
				if ( empty( $property['properties'] ) || ! is_array( $property['properties'] ) ) {
					return $value;
				}

				$declared = $property['properties'];
				$closed   = isset( $property['additionalProperties'] ) && false === $property['additionalProperties'];
				$object   = [];

				foreach ( $value as $name => $item ) {
					if ( isset( $declared[ $name ] ) ) {
						$object[ $name ] = self::read_value( $declared[ $name ], $item );
					} elseif ( ! $closed ) {
						$object[ $name ] = $item;
					}
				}

				// A closed object holding only undeclared keys ends up empty.
				return [] === $object ? new \stdClass() : $object;
			default:
				$string = is_scalar( $value ) ? (string) $value : '';

				if ( ! empty( $property['enum'] ) && ! in_array( $string, $property['enum'], true ) ) {
					return (string) reset( $property['enum'] );
				}

				return $string;
		}
	}

	/**
	 * Coerce an incoming patch to the declared types, dropping unknown keys.
	 *
	 * Strings are passed through rather than sanitized here: the manager's own
	 * save path already picks the right sanitizer per key, and running
	 * sanitize_text_field() first would strip %date% and %category% out of the
	 * title templates as percent-encoding before it ever got the chance (#521).
	 *
	 * @param array<string, array<string, mixed>> $properties Schema properties for the category.
	 * @param array<string, mixed>                $incoming   Caller-supplied settings.
	 * @return array<string, mixed> Recognized keys only, coerced to type.
	 */
	public static function coerce( array $properties, array $incoming ): array {
		$out = [];

		foreach ( $properties as $key => $property ) {
			if ( ! array_key_exists( $key, $incoming ) ) {
				continue;
			}

			$value = $incoming[ $key ];

			$type = $property['type'] ?? 'string';

			// A union type ('string' or a list of them) keeps whichever shape
			// it arrived in: casting to string would flatten a list, and
			// casting to array would replace a name with [] (#692).
			if ( is_array( $type ) ) {
				$out[ $key ] = is_array( $value )
					? array_values( array_map( 'strval', $value ) )
					: (string) ( $value ?? '' );
				continue;
			}

			switch ( $type ) {
				case 'boolean':
					$out[ $key ] = (bool) $value;
					break;
				case 'integer':
					$number = (int) $value;
					if ( isset( $property['minimum'] ) ) {
						$number = max( (int) $property['minimum'], $number );
					}
					if ( isset( $property['maximum'] ) ) {
						$number = min( (int) $property['maximum'], $number );
					}
					$out[ $key ] = $number;
					break;
				case 'array':
				case 'object':
					if ( ! is_array( $value ) ) {
						// A structured key given a scalar is a caller error, not
						// something to flatten into a string and store.
						continue 2;
					}
					$out[ $key ] = $value;
					break;
				default:
					if ( is_array( $value ) ) {
						continue 2;
					}
					$out[ $key ] = (string) $value;
			}
		}

		return $out;
	}

	/**
	 * The opening hours object, one entry per day.
	 *
	 * A real sub-schema rather than string coercion: the value is a map of day
	 * name to {open, close, closed, slots}, and flattening it to a string would
	 * make it unwritable over MCP.
	 *
	 * @return array<string, mixed>
	 */
	private static function business_hours(): array {
		$day = [
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => [
				'open'   => [
					'type'        => 'string',
					'description' => __( 'Opening time as 24-hour HH:MM, or "" when closed.', 'thinkrank' ),
				],
				'close'  => [
					'type'        => 'string',
					'description' => __( 'Closing time as 24-hour HH:MM, or "" when closed.', 'thinkrank' ),
				],
				'closed' => [
					'type'        => 'boolean',
					'description' => __( 'Whether the business is closed all day.', 'thinkrank' ),
				],
				// More than one range a day, such as a lunch break (#1119).
				'slots'  => [
					'type'        => 'array',
					'maxItems'    => \ThinkRank\SEO\Business_Hours::MAX_SLOTS,
					'description' => __( 'Opening ranges for the day, earliest first, e.g. a lunch break as two ranges (09:00-13:00 and 14:00-18:00). When set, open and close are stored as the first range.', 'thinkrank' ),
					'items'       => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => [
							'open'  => [
								'type'        => 'string',
								'description' => __( 'Opening time as 24-hour HH:MM.', 'thinkrank' ),
							],
							'close' => [
								'type'        => 'string',
								'description' => __( 'Closing time as 24-hour HH:MM.', 'thinkrank' ),
							],
						],
					],
				],
			],
		];

		$properties = [];
		foreach ( [ 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ] as $name ) {
			$properties[ $name ] = $day;
		}

		return [
			'type'                 => 'object',
			'description'          => __( 'Opening hours per day of the week.', 'thinkrank' ),
			'additionalProperties' => false,
			'properties'           => $properties,
		];
	}

	/**
	 * The per-agent AI crawler allow/block map.
	 *
	 * Enumerating the known slugs rather than accepting a free-form object is
	 * what makes this usable by an agent: the alternative is a caller guessing
	 * `chatgpt` for a crawler registered as `chatgpt-user`, having the key
	 * dropped as unknown, and being told the save succeeded — because it did,
	 * with nothing in it.
	 *
	 * @return array<string, mixed>
	 */
	private static function ai_crawler_rules(): array {
		$properties = [];

		foreach ( \ThinkRank\SEO\AI_Crawlers::for_display() as $agent ) {
			$properties[ $agent['slug'] ] = [
				'type'        => 'string',
				'enum'        => [ 'allow', 'block' ],
				/* translators: 1: crawler user-agent token, e.g. GPTBot. 2: what that crawler is for. */
				'description' => sprintf( __( '%1$s: %2$s', 'thinkrank' ), $agent['token'], $agent['purpose'] ),
			];
		}

		return [
			'type'                 => 'object',
			'description'          => __( 'Per-agent AI crawler rules. "block" writes a User-agent/Disallow pair for that crawler into robots.txt; "allow" (the default for any crawler not listed) writes nothing. Blocking Google-Extended does not affect normal Google Search indexing. Also needs the indexing:write scope.', 'thinkrank' ),
			'additionalProperties' => false,
			'properties'           => $properties,
		];
	}

	/**
	 * A boolean property.
	 *
	 * @param string $description Translated text describing what the toggle does.
	 * @return array<string, mixed>
	 */
	/**
	 * The site's alternate name, as one value or several.
	 *
	 * schema.org and Google both allow `alternateName` to carry a list, and the
	 * store already round-trips either shape, so the schema says so rather than
	 * forcing a caller to pick one name and drop the rest (#692).
	 *
	 * @since 2.7.0
	 * @return array<string, mixed>
	 */
	private static function alternate_name(): array {
		return [
			// A union rather than anyOf: read() and coerce() switch on `type`,
			// and an entry without one is dropped as unrecognised. WordPress's
			// schema validator accepts a type list, so this is both valid JSON
			// Schema and legible to this file's own consumers.
			'type'        => [ 'string', 'array' ],
			'items'       => [ 'type' => 'string' ],
			'description' => __( 'Alternate or former name of the site, published as schema alternateName on the homepage WebSite node. Send a string for one name, or an array for several. Blank entries and duplicates are dropped, and a single surviving name is published as a string.', 'thinkrank' ),
		];
	}

	private static function boolean( string $description ): array {
		return [
			'type'        => 'boolean',
			'description' => $description,
		];
	}

	/**
	 * A string property.
	 *
	 * @param string $description Translated text describing the value.
	 * @return array<string, mixed>
	 */
	private static function string( string $description ): array {
		return [
			'type'        => 'string',
			'description' => $description,
		];
	}

	/**
	 * A string property limited to a list, ordered so the first entry is the
	 * value the manager falls back to ({@see read_value()}).
	 *
	 * @since 2.18.1
	 *
	 * @param string   $description Translated text describing the value.
	 * @param string[] $values      Allowed values.
	 * @return array<string, mixed>
	 */
	private static function choice( string $description, array $values ): array {
		return [
			'type'        => 'string',
			'enum'        => array_values( $values ),
			'description' => $description,
		];
	}

	/**
	 * A %token% title template property.
	 *
	 * The vocabulary here is Site Identity's, which is not the one the Global
	 * SEO per-post-type templates use — %site_title% rather than %title%,
	 * %site_name% rather than %sitename% — so the description spells it out
	 * instead of leaving an agent to guess between the two.
	 *
	 * @param string $what   Translated name of the pages the template titles.
	 * @param string $extra  Comma-separated tags available only on those pages, or ''.
	 * @return array<string, mixed>
	 */
	private static function template( string $what, string $extra ): array {
		$shared = '%site_title%, %site_name%, %site_description%, %tagline%, %sep%, %separator%, %date%, %currentyear%, %currentmonth%, %currentday%, %currentdate%';

		$description = '' === $extra
			/* translators: 1: the pages a title template applies to. 2: the list of available variable tags. */
			? sprintf( __( 'Title template for %1$s. Available tags: %2$s.', 'thinkrank' ), $what, $shared )
			/* translators: 1: the pages a title template applies to. 2: tags available everywhere. 3: tags available only on those pages. */
			: sprintf( __( 'Title template for %1$s. Available tags: %2$s, and on these pages also %3$s.', 'thinkrank' ), $what, $shared, $extra );

		return [
			'type'        => 'string',
			'description' => $description,
		];
	}
}
