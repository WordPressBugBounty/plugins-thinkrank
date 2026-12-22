/**
 * Robots.txt Management Component
 *
 * Extracted from SiteIdentityTab.js - maintains exact functionality
 * for robots.txt generation and management.
 *
 * @package
 * @since 1.0.0
 */

import { useState, useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import classnames from 'classnames';
import {
	Alert,
	Badge,
	Button,
	Card,
	Container,
	Modal,
	Select,
	Toggle,
	SkeletonCard,
	SettingsLoadError,
} from '../../ui';
import SettingsCard from '../../common/SettingsCard';
import SectionHeader from '../../common/SectionHeader';
import OptimizationButton from '../../common/OptimizationButton';
import useAutosaveSettings from '../../../hooks/useAutosaveSettings';
import RobotsTxtView, { summarizeRobots } from './RobotsTxtView';
import SettingRow from '../../common/SettingRow';
import logger from '../../../../shared/utils/logger';
import notify from '../../../utils/notify';

/**
 * Why the rules on this screen do not reach crawlers on a subdirectory
 * install (#1949).
 *
 * Crawlers only request robots.txt at the top of the origin, and WordPress
 * serves none below it, so there is nothing to rewrite or re-sync here. The
 * notice names the file crawlers do read, which another installation or the
 * host controls.
 *
 * @param {Object} props
 * @param {string} props.crawlerUrl The origin's robots.txt URL.
 * @param {string} props.siteUrl    This install's home URL.
 * @return {JSX.Element} Notice.
 */
function SubdirectoryRobotsNotice({ crawlerUrl, siteUrl }) {
	return (
		<div
			role="alert"
			className="tr-overflow-hidden tr-rounded-lg tr-border tr-border-warning/30 tr-bg-warning-bg"
		>
			<div className="tr-p-4">
				<p className="tr-m-0 tr-text-sm tr-font-semibold tr-text-warning">
					{__('Crawlers do not read this robots.txt', 'thinkrank')}
				</p>
				<p className="tr-m-0 tr-mt-1 tr-text-sm tr-text-warning/80">
					{sprintf(
						/* translators: 1: this site's home URL, 2: the domain's robots.txt URL. */
						__(
							'This site lives in a subdirectory (%1$s). Search engines only read robots.txt at the root of the domain, %2$s, and this site does not serve that file. The rules below are what ThinkRank would serve, not what crawlers receive.',
							'thinkrank'
						),
						siteUrl,
						crawlerUrl
					)}
				</p>
			</div>
			<div className="tr-flex tr-flex-wrap tr-items-center tr-justify-between tr-gap-3 tr-border-t tr-border-warning/20 tr-bg-white/60 tr-px-4 tr-py-3">
				<p className="tr-m-0 tr-min-w-0 tr-flex-1 tr-text-xs tr-text-warning/80">
					{__(
						'To apply rules to this site, add them to the root robots.txt with this site’s path in front of each one. Whoever manages the root of the domain controls that file.',
						'thinkrank'
					)}
				</p>
				<a
					href={crawlerUrl}
					target="_blank"
					rel="noopener noreferrer"
					className="tr-inline-flex tr-h-8 tr-shrink-0 tr-items-center tr-gap-1 tr-rounded-md tr-border tr-border-primary tr-bg-white tr-px-3 tr-text-xs tr-font-medium tr-text-secondary tr-no-underline hover:tr-text-brand"
				>
					{__('Open the root robots.txt', 'thinkrank')}
					<span aria-hidden="true">↗</span>
				</a>
			</div>
		</div>
	);
}

/**
 * Warning shown when what /robots.txt serves no longer matches the settings.
 *
 * Two causes, two fixes. A physical file that drifted is rewritten from the
 * settings. A site-wide crawl block comes from either the Allow Search
 * Engines switch here or WordPress's own Reading setting, so it offers the
 * switch when that is the cause and always links to Reading.
 *
 * @param {Object}   props                      Props.
 * @param {string}   props.reason               `crawl_blocked` or a drift reason.
 * @param {boolean}  props.searchEnginesAllowed Allow Search Engines is on.
 * @param {Function} props.onRewrite            Rewrite the file.
 * @param {boolean}  props.isRewriting          A rewrite is running.
 * @param {Function} props.onAllowSearch        Switch Allow Search Engines on.
 * @param {boolean}  props.isSaving             A setting is saving.
 * @param {string}   props.readingSettingsUrl   Reading settings URL.
 * @return {JSX.Element} The notice.
 */
function ServedOutOfSyncNotice({
	reason,
	searchEnginesAllowed,
	onRewrite,
	isRewriting,
	onAllowSearch,
	isSaving,
	readingSettingsUrl,
}) {
	const crawlBlocked = reason === 'crawl_blocked';

	return (
		<div
			role="alert"
			className="tr-overflow-hidden tr-rounded-lg tr-border tr-border-warning/30 tr-bg-warning-bg"
		>
			<div className="tr-flex tr-gap-3 tr-p-4">
				<span
					aria-hidden="true"
					className="tr-flex tr-h-9 tr-w-9 tr-shrink-0 tr-items-center tr-justify-center tr-rounded-full tr-bg-white tr-text-warning"
				>
					<svg
						className="tr-h-5 tr-w-5"
						viewBox="0 0 20 20"
						fill="currentColor"
					>
						<path
							fillRule="evenodd"
							d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 6zm0 9a1 1 0 100-2 1 1 0 000 2z"
							clipRule="evenodd"
						/>
					</svg>
				</span>
				<div className="tr-min-w-0 tr-flex-1">
					<p className="tr-m-0 tr-text-sm tr-font-semibold tr-text-warning">
						{crawlBlocked
							? __(
									'Search engines are blocked from your whole site',
									'thinkrank'
								)
							: __(
									'Your changes are not reaching crawlers',
									'thinkrank'
								)}
					</p>
					<p className="tr-m-0 tr-mt-1 tr-text-sm tr-text-warning/80">
						{crawlBlocked
							? __(
									'Crawlers receive “Disallow: /” instead of the rules below, so nothing on the site can be crawled.',
									'thinkrank'
								)
							: __(
									'The robots.txt file on your server no longer matches these settings. Something outside ThinkRank, such as another plugin, your host or a manual upload, changed or replaced it.',
									'thinkrank'
								)}
					</p>
				</div>
			</div>
			<div className="tr-flex tr-flex-wrap tr-items-center tr-justify-between tr-gap-3 tr-border-t tr-border-warning/20 tr-bg-white/60 tr-px-4 tr-py-3">
				<p className="tr-m-0 tr-min-w-0 tr-flex-1 tr-text-xs tr-text-warning/80">
					{crawlBlocked
						? __(
								'This comes from “Allow Search Engines” here or “Search engine visibility” under Settings → Reading. Both have to allow crawling.',
								'thinkrank'
							)
						: __(
								'Rewriting replaces the file on your server with the rules from these settings. Copy the served file first if you need anything in it.',
								'thinkrank'
							)}
				</p>
				<div className="tr-flex tr-shrink-0 tr-flex-wrap tr-items-center tr-gap-2">
					{crawlBlocked ? (
						<>
							<a
								href={readingSettingsUrl}
								className="tr-inline-flex tr-h-8 tr-items-center tr-rounded-md tr-border tr-border-primary tr-bg-white tr-px-3 tr-text-xs tr-font-medium tr-text-secondary tr-no-underline hover:tr-text-brand"
							>
								{__('Open Reading settings', 'thinkrank')}
							</a>
							{!searchEnginesAllowed && (
								<Button
									variant="primary"
									size="sm"
									onClick={onAllowSearch}
									loading={isSaving}
									disabled={isSaving}
								>
									{__('Allow search engines', 'thinkrank')}
								</Button>
							)}
						</>
					) : (
						<Button
							variant="primary"
							size="sm"
							onClick={onRewrite}
							loading={isRewriting}
							disabled={isRewriting}
						>
							{__('Rewrite the file', 'thinkrank')}
						</Button>
					)}
				</div>
			</div>
		</div>
	);
}

/**
 * Robots.txt Management Component
 * @param root0
 * @param root0.onNavigate
 */
const RobotsManagement = ({ onNavigate }) => {
	// The textarea is seeded with the body that is actually SERVED, which on a
	// site that never customised robots.txt is the auto-generated output (see
	// loadSettings). That is a display convenience, not an edit — but every save
	// path sends the whole settings object, so persisting the seed wrote the
	// generated body into `robots_txt_content` and switched the site to a manual
	// override for good: render_robots_txt() takes the custom branch whenever
	// that value is non-empty, and later changes to the generated output (a new
	// sitemap, WooCommerce activated or removed, a new post type) stopped
	// reaching /robots.txt. Flipping one AI-crawler switch was enough, because
	// that flip IS a save.
	//
	// So remember what we seeded and drop the key from the payload while the
	// textarea still holds exactly that. A real edit changes the bytes and is
	// saved normally; typing the generated body back out by hand is the same
	// thing as never having overridden it.
	const seededFromGeneratedRef = useRef(false);
	const seededContentRef = useRef('');
	const [isLoading, setIsLoading] = useState(true);
	// True once a settings GET has failed. The form is not rendered while it is
	// set, so the defaults object can never be saved over stored values (#390).
	const [loadFailed, setLoadFailed] = useState(false);
	const [isGeneratingRobots, setIsGeneratingRobots] = useState(false);
	const [settings, setSettings] = useState({});
	// The robots.txt body being edited. Kept apart from `settings` so that a
	// switch, which saves the whole settings object the moment it is flipped,
	// never saves half-typed text from the editor along with it. Only Save
	// robots.txt writes this.
	const [contentDraft, setContentDraft] = useState('');
	// Whether a robots.txt body of the site's own is stored. Empty means
	// /robots.txt is generated from the settings.
	const [isCustomContent, setIsCustomContent] = useState(false);
	const gutterRef = useRef(null);
	const [sitemapUrls, setSitemapUrls] = useState([]);
	const [sitemapEnabled, setSitemapEnabled] = useState(false);
	// Inline, not a toast: something the admin has to act on (a robots.txt
	// file the server would not let us write).
	const [notice, setNotice] = useState(null);
	// Which confirmation is open: 'block-all' or 'disallow-all'.
	const [confirming, setConfirming] = useState(null);
	// How /robots.txt is actually delivered right now — the textarea holds what
	// *should* be served, which is a different thing when a physical robots.txt
	// sits in the web root and bypasses WordPress entirely.
	const [effective, setEffective] = useState(null);
	// The AI crawler registry travels with the robots response rather than
	// being duplicated in the bundle, so a crawler added through the
	// `thinkrank_ai_crawlers` filter shows up here without a rebuild (#657).
	const [aiCrawlers, setAiCrawlers] = useState([]);
	useEffect(() => {
		loadSettings();
		loadSitemapUrls();
	}, []);

	/**
	 * Get default settings (copied from SiteIdentityTab)
	 */
	const getDefaultSettings = () => {
		return {
			enabled: true,
			robots_txt_enabled: true,
			robots_txt_content: '',
			allow_search_engines: true,
			query_protection: true,
			feed_excerpt_only: false,
			feed_source_link: false,
			feed_noindex: false,
			canonical_scheme: 'automatic',
			// Empty map = every crawler allowed. Never seed blocks here: this
			// object is also what a failed load would otherwise save.
			ai_crawler_rules: {},
		};
	};

	/**
	 * Load robots.txt settings from Site Identity
	 */
	const loadSettings = async () => {
		try {
			setIsLoading(true);
			// Robots.txt settings are part of Site Identity
			const response = await apiFetch({
				path: '/thinkrank/v1/site-identity/settings?context_type=site',
				method: 'GET',
			});

			if (response.success) {
				const merged = {
					...getDefaultSettings(),
					...response.data.settings,
				};

				// Populate the editor with the body that's actually served
				// (custom content, else the physical file, else auto-generated)
				// so it's never blank while /robots.txt has content. The
				// endpoint returns it header-stripped.
				try {
					const robots = await apiFetch({
						path: '/thinkrank/v1/site-identity/robots',
						method: 'GET',
					});
					if (robots.success && robots.data?.content) {
						// Only a seed when nothing is stored — with a real
						// override saved, this IS the user's own content.
						seededFromGeneratedRef.current = !(
							response.data.settings?.robots_txt_content || ''
						).trim();
						seededContentRef.current = robots.data.content;
						merged.robots_txt_content = robots.data.content;
					}
					if (robots.success && robots.data?.effective) {
						setEffective(robots.data.effective);
					}
					if (robots.success && robots.data?.ai_crawlers) {
						setAiCrawlers(robots.data.ai_crawlers);
						// The endpoint answers with every known crawler
						// resolved to allow/block, so a crawler with nothing
						// stored arrives explicitly allowed rather than as an
						// absence this component has to interpret.
						merged.ai_crawler_rules =
							robots.data.ai_crawler_rules || {};
					}
				} catch (robotsError) {
					logger.error(
						'Failed to load robots.txt content:',
						robotsError
					);
				}

				setSettings(merged);
				setContentDraft(merged.robots_txt_content || '');
				setIsCustomContent(
					!!(response.data.settings?.robots_txt_content || '').trim()
				);
				setLoadFailed(false);
			} else {
				throw new Error(
					response.error || 'Failed to load robots.txt settings'
				);
			}
		} catch (error) {
			// Deliberately no setSettings(getDefaultSettings()) here. The
			// defaults carry robots_txt_content: '', so one Save from a failed
			// load blanked the user's saved robots.txt body (#390).
			logger.error('Robots.txt settings load error:', error);
			setLoadFailed(true);
		} finally {
			setIsLoading(false);
		}
	};

	/**
	 * Re-read how /robots.txt is currently delivered.
	 *
	 * Used after a save or generate, both of which can create or rewrite the
	 * physical file in the web root.
	 */
	const refreshEffective = async () => {
		try {
			const robots = await apiFetch({
				path: '/thinkrank/v1/site-identity/robots',
				method: 'GET',
			});

			if (robots.success && robots.data?.effective) {
				setEffective(robots.data.effective);
			}
		} catch (error) {
			// Non-fatal: the panel keeps showing its last known state.
			logger.error('Failed to refresh served robots.txt:', error);
		}
	};

	/**
	 * Drop a seeded-but-unedited robots.txt body from a save payload.
	 *
	 * The settings endpoint merges the patch it is given, so omitting the key
	 * leaves whatever is stored (nothing, in the case this guards) alone.
	 *
	 * @param {Object} next Settings about to be saved.
	 * @return {Object} The payload to send.
	 */
	const withoutSeededContent = (next) => {
		if (!seededFromGeneratedRef.current) {
			return next;
		}

		if ((next.robots_txt_content || '') !== seededContentRef.current) {
			return next;
		}

		const { robots_txt_content: seeded, ...rest } = next;
		return rest;
	};

	// Robots.txt management is a feature switch, so flipping it is the save
	// (see hooks/useAutosaveSettings.js). It shares the site-identity settings
	// blob, so the whole merged object goes back — the same payload the Save
	// button sends for the remaining fields.
	const { update: persistSetting, isSaving: isTogglingFeature } =
		useAutosaveSettings({
			settings,
			setSettings,
			save: async (next) => {
				const response = await apiFetch({
					path: '/thinkrank/v1/site-identity/settings',
					method: 'POST',
					data: {
						settings: withoutSeededContent(next),
						context_type: 'site',
					},
				});

				if (!response.success) {
					throw new Error(
						response.error ||
							__('Failed to save settings.', 'thinkrank')
					);
				}

				// Saving re-syncs any physical robots.txt to the stored content,
				// so re-read how /robots.txt is delivered instead of leaving a
				// stale "out of sync" warning on screen.
				refreshEffective();
			},
			logLabel: 'ThinkRank',
		});

	/**
	 * Whether a crawler is currently blocked.
	 *
	 * Absence means allowed — the permissive reading, so a rule map that has
	 * not caught up with a newly registered crawler never blocks it silently.
	 *
	 * @param {string} slug Crawler slug.
	 * @return {boolean} True when blocked.
	 */
	const isBlocked = (slug) =>
		(settings.ai_crawler_rules || {})[slug] === 'block';

	/**
	 * Flip one crawler between allow and block.
	 *
	 * Flipping the switch IS the save (see hooks/useAutosaveSettings.js) —
	 * these directives are written straight into the served robots.txt, and a
	 * switch that looks committed but is not would misreport what crawlers are
	 * being told.
	 *
	 * @param {string}  slug    Crawler slug.
	 * @param {string}  label   Crawler user-agent token, for the confirmation.
	 * @param {boolean} blocked Whether it should be blocked.
	 */
	const setCrawlerRule = (slug, label, blocked) => {
		// A function patch, not a plain object: this map is derived from the
		// previous one, and two toggles flipped in quick succession would both
		// derive from the pre-first-click map, so the second would silently
		// undo the first (see useAutosaveSettings).
		persistSetting(
			(current) => ({
				ai_crawler_rules: {
					...(current.ai_crawler_rules || {}),
					[slug]: blocked ? 'block' : 'allow',
				},
			}),
			blocked
				? sprintf(
						/* translators: %s: crawler user-agent token, e.g. GPTBot. */
						__('%s is now blocked in robots.txt.', 'thinkrank'),
						label
					)
				: sprintf(
						/* translators: %s: crawler user-agent token, e.g. GPTBot. */
						__('%s is allowed again.', 'thinkrank'),
						label
					)
		);
	};

	/**
	 * Set every known crawler at once.
	 *
	 * @param {boolean} blocked Whether all crawlers should be blocked.
	 */
	const setAllCrawlerRules = (blocked) => {
		const next = {};
		aiCrawlers.forEach((crawler) => {
			next[crawler.slug] = blocked ? 'block' : 'allow';
		});
		persistSetting(
			{ ai_crawler_rules: next },
			blocked
				? __('Every AI crawler is now blocked.', 'thinkrank')
				: __('Every AI crawler is allowed again.', 'thinkrank')
		);
	};

	const blockedCount = aiCrawlers.filter((crawler) =>
		isBlocked(crawler.slug)
	).length;

	// The answer-engine crawlers this site actually knows about, by label.
	// `kind` comes from the registry (AI_Crawlers::for_display), which reads
	// the same answer-engine list the SEO Analyzer grades, so the screen and
	// the analyzer agree on which crawlers keep a site in AI answers.
	const answerEngineLabels = aiCrawlers
		.filter((crawler) => crawler.kind === 'answer')
		.map((crawler) => crawler.label);

	// Which quick setting the current rules match, if any.
	const answerCrawlers = aiCrawlers.filter((c) => c.kind === 'answer');
	const otherCrawlers = aiCrawlers.filter((c) => c.kind !== 'answer');
	let crawlerMode = 'custom';
	if (blockedCount === 0) {
		crawlerMode = 'allow-all';
	} else if (blockedCount === aiCrawlers.length) {
		crawlerMode = 'block-all';
	} else if (
		answerCrawlers.length > 0 &&
		answerCrawlers.every((c) => !isBlocked(c.slug)) &&
		otherCrawlers.every((c) => isBlocked(c.slug))
	) {
		crawlerMode = 'answer-only';
	}

	const crawlerControlsDisabled =
		!settings.robots_txt_enabled || isTogglingFeature;

	/**
	 * Allow the AI search crawlers and block every other AI crawler: out of
	 * training, still cited in AI answers.
	 */
	const keepAnswerEnginesOnly = () => {
		const next = {};
		aiCrawlers.forEach((crawler) => {
			next[crawler.slug] = crawler.kind === 'answer' ? 'allow' : 'block';
		});
		persistSetting(
			{ ai_crawler_rules: next },
			__(
				'AI search crawlers are allowed and every other AI crawler is blocked.',
				'thinkrank'
			)
		);
	};

	/**
	 * Block all. That also blocks the AI search crawlers, so it asks first.
	 */
	const onBlockAllCrawlers = () => setConfirming('block-all');

	/**
	 * Allow Search Engines. Switching it off writes Disallow: / for every
	 * crawler, so it asks first; switching it back on saves straight away.
	 *
	 * @param {boolean} value New value.
	 */
	const onAllowSearchEnginesChange = (value) => {
		if (!value) {
			setConfirming('disallow-all');
			return;
		}
		persistSetting(
			{ allow_search_engines: true },
			__('Search engines may crawl your site again.', 'thinkrank')
		);
	};

	const confirmPending = () => {
		if (confirming === 'block-all') {
			setAllCrawlerRules(true);
		} else if (confirming === 'reset-content') {
			resetContent();
		} else if (confirming === 'disallow-all') {
			persistSetting(
				{ allow_search_engines: false },
				__(
					'Search engines are now blocked from crawling your site.',
					'thinkrank'
				)
			);
		}
		setConfirming(null);
	};

	/**
	 * The registry split into AI search crawlers and the rest, in API order.
	 *
	 * @return {Array} Sections of {kind, title, description, crawlers}.
	 */
	const crawlerSections = () =>
		[
			{
				kind: 'answer',
				title: __('AI search and answers', 'thinkrank'),
				description: __(
					'These fetch your pages when someone asks ChatGPT, Perplexity, Claude or Le Chat a question, and cite you in the answer. Blocking them takes your site out of those answers.',
					'thinkrank'
				),
				crawlers: answerCrawlers,
			},
			{
				kind: 'other',
				title: __('AI training and other crawlers', 'thinkrank'),
				description: __(
					'These collect content to train AI models or feed other AI products, such as Meta AI and Alexa. Blocking them does not affect ChatGPT search, Perplexity, Claude or Le Chat answers. Google-Extended controls Gemini training and grounding in Google AI products outside Search: Google Search, AI Overviews and AI Mode use Googlebot.',
					'thinkrank'
				),
				crawlers: otherCrawlers,
			},
		].filter((section) => section.crawlers.length > 0);

	/**
	 * Load sitemap URLs from sitemap settings
	 */
	const loadSitemapUrls = async () => {
		try {
			const response = await apiFetch({
				path: '/thinkrank/v1/sitemap/robots-urls',
				method: 'GET',
			});

			if (response.success && response.data) {
				setSitemapUrls(response.data.sitemap_urls || []);
				setSitemapEnabled(response.data.enabled || false);
			} else {
				// Fallback to default if API fails
				setSitemapUrls([
					{
						url: '/sitemap.xml',
						full_url: `${window.thinkrankAdmin?.siteUrl || window.location.origin}/sitemap.xml`,
						type: 'general',
						type_label: __('General', 'thinkrank'),
					},
				]);
				setSitemapEnabled(true);
			}
		} catch (error) {
			logger.error('Failed to load sitemap URLs:', error);
			// Fallback to default
			setSitemapUrls([
				{
					url: '/sitemap.xml',
					full_url: `${window.thinkrankAdmin?.siteUrl || window.location.origin}/sitemap.xml`,
					type: 'general',
					type_label: __('General', 'thinkrank'),
				},
			]);
			setSitemapEnabled(true);
		}
	};

	/**
	 * Generate robots.txt content (exact copy from SiteIdentityTab)
	 */
	const generateRobotsTxt = async () => {
		try {
			setIsGeneratingRobots(true);

			// First, save current settings so they're available during generation
			const saveResponse = await apiFetch({
				path: '/thinkrank/v1/site-identity/settings',
				method: 'POST',
				data: {
					settings: withoutSeededContent(settings),
					context_type: 'site',
				},
			});

			if (!saveResponse.success) {
				throw new Error('Failed to save settings before generation');
			}

			// Now generate robots.txt with the saved settings
			const response = await apiFetch({
				path: '/thinkrank/v1/site-identity/robots',
				method: 'POST',
				data: {
					custom_rules: [],
					enable_management: settings.robots_txt_enabled,
					write_to_file: true,
				},
			});

			if (response.success) {
				const generated = response.data.robots_data.content;
				setSettings((prev) => ({
					...prev,
					robots_txt_content: generated,
				}));
				setContentDraft(generated);

				// Generation may have just written the physical file, so refresh
				// what the served-output panel reports instead of leaving it
				// showing the pre-write state.
				if (response.data.robots_data.effective) {
					setEffective(response.data.robots_data.effective);
				}

				// A file the server refused to write is something the admin
				// has to fix, so it stays on screen; success is a toast.
				const fileWriteResult = response.data.file_write_result;
				if (fileWriteResult.success) {
					setNotice(null);
					notify.success(
						__(
							'Robots.txt generated and written to your server.',
							'thinkrank'
						)
					);
				} else {
					setNotice({
						status: 'warning',
						message: sprintf(
							/* translators: %s: reason the file could not be written. */
							__(
								'Robots.txt was generated, but the file could not be written to your server: %s',
								'thinkrank'
							),
							fileWriteResult.message
						),
					});
				}
			}
		} catch (error) {
			// Handle specific API error responses
			let errorMessage = __(
				'Failed to generate robots.txt content.',
				'thinkrank'
			);

			if (error.code) {
				switch (error.code) {
					case 'rate_limit_exceeded':
						errorMessage = __(
							'Too many requests. Please wait a few minutes before trying again.',
							'thinkrank'
						);
						break;
					case 'rest_forbidden':
						errorMessage = __(
							'You do not have permission to generate robots.txt files.',
							'thinkrank'
						);
						break;
					default:
						errorMessage = error.message || errorMessage;
				}
			}

			notify.error(errorMessage);
		} finally {
			setIsGeneratingRobots(false);
		}
	};

	/**
	 * Write the stored rules back over a physical file that drifted.
	 *
	 * Not generateRobotsTxt(): that rebuilds the default rules and stores them
	 * as the content, which would delete the custom rules the file drifted
	 * from. `regenerate: false` leaves the stored content alone and only
	 * rewrites the file from it. The editor and its unsaved draft stay as
	 * they are.
	 */
	const rewriteRobotsFile = async () => {
		try {
			setIsGeneratingRobots(true);

			const response = await apiFetch({
				path: '/thinkrank/v1/site-identity/robots',
				method: 'POST',
				data: {
					regenerate: false,
					enable_management: settings.robots_txt_enabled,
					write_to_file: true,
				},
			});

			if (!response.success) {
				throw new Error('Failed to rewrite robots.txt');
			}

			if (response.data?.robots_data?.effective) {
				setEffective(response.data.robots_data.effective);
			}

			const fileWriteResult = response.data?.file_write_result;
			if (fileWriteResult?.success) {
				setNotice(null);
				notify.success(
					__(
						'Robots.txt rewritten on your server from your saved rules.',
						'thinkrank'
					)
				);
			} else {
				setNotice({
					status: 'warning',
					message: sprintf(
						/* translators: %s: reason the file could not be written. */
						__(
							'The robots.txt file could not be written to your server: %s',
							'thinkrank'
						),
						fileWriteResult?.message || ''
					),
				});
			}
		} catch (error) {
			let errorMessage =
				error?.message ||
				__('Failed to rewrite robots.txt.', 'thinkrank');
			if (error?.code === 'rate_limit_exceeded') {
				errorMessage = __(
					'Too many requests. Please wait a few minutes before trying again.',
					'thinkrank'
				);
			}
			notify.error(errorMessage);
		} finally {
			setIsGeneratingRobots(false);
		}
	};

	const hasContentChanges =
		contentDraft !== (settings.robots_txt_content || '');

	/**
	 * Save the robots.txt body from the editor.
	 *
	 * Goes through the same serialised queue as the switches, so a switch
	 * flipped while this is in flight cannot overwrite it.
	 */
	const saveContent = () => {
		// Belt and braces: the form is not rendered while loadFailed is set.
		if (loadFailed) {
			return;
		}
		const saved = contentDraft;
		// Saving the generated body back unchanged is not an override (see
		// withoutSeededContent), so it leaves the site on generated rules.
		const unchangedSeed =
			seededFromGeneratedRef.current &&
			saved === seededContentRef.current;
		persistSetting(
			{ robots_txt_content: saved },
			__('Robots.txt content saved.', 'thinkrank')
		).then((confirmed) => {
			if (!confirmed || unchangedSeed) {
				return;
			}
			seededFromGeneratedRef.current = false;
			setIsCustomContent(saved.trim() !== '');
		});
	};

	/**
	 * Drop the custom body so /robots.txt is generated from the settings
	 * again, then show the generated rules in the editor.
	 */
	const resetContent = async () => {
		const confirmed = await persistSetting(
			{ robots_txt_content: '' },
			__('Robots.txt is auto-generated again.', 'thinkrank')
		);
		if (!confirmed) {
			return;
		}
		setIsCustomContent(false);
		try {
			const robots = await apiFetch({
				path: '/thinkrank/v1/site-identity/robots',
				method: 'GET',
			});
			const generated =
				robots.success && robots.data?.content
					? robots.data.content
					: '';
			// The editor shows the generated body again, which is a seed,
			// not an edit (see withoutSeededContent).
			seededFromGeneratedRef.current = true;
			seededContentRef.current = generated;
			setSettings((prev) => ({
				...prev,
				robots_txt_content: generated,
			}));
			setContentDraft(generated);
			if (robots.success && robots.data?.effective) {
				setEffective(robots.data.effective);
			}
		} catch (error) {
			logger.error('Failed to reload generated robots.txt:', error);
			setSettings((prev) => ({ ...prev, robots_txt_content: '' }));
			setContentDraft('');
		}
	};

	const contentLines = contentDraft.split('\n');

	/**
	 * Get optimization button configuration
	 */
	const getOptimizationButtonConfig = () => {
		return [
			{
				type: 'generate',
				label: __('Generate Robots.txt', 'thinkrank'),
				loadingLabel: __('Generating…', 'thinkrank'),
				onClick: generateRobotsTxt,
				isBusy: isGeneratingRobots,
				disabled: !settings.robots_txt_enabled || isGeneratingRobots,
			},
		];
	};

	/**
	 * Plain-language explanation of where the served robots.txt comes from.
	 * @param {string} source One of file | custom | generated | wordpress.
	 */
	const describeSource = (source) => {
		switch (source) {
			case 'file':
				return __(
					'A physical robots.txt file in your site root. Your web server serves this file directly, so WordPress and the content below are bypassed.',
					'thinkrank'
				);
			case 'custom':
				return __(
					'Your custom content below, served by WordPress.',
					'thinkrank'
				);
			case 'generated':
				return __(
					'Auto-generated by ThinkRank from your settings, served by WordPress.',
					'thinkrank'
				);
			case 'wordpress':
				return __(
					"WordPress default. ThinkRank's robots.txt management is off, so your settings below are not being served.",
					'thinkrank'
				);
			default:
				return '';
		}
	};

	/**
	 * Short label for the served-output badge.
	 * @param {string} source One of file | custom | generated | wordpress.
	 */
	const describeSourceLabel = (source) => {
		switch (source) {
			case 'file':
				return __('Physical file', 'thinkrank');
			case 'custom':
				return __('Custom content', 'thinkrank');
			case 'generated':
				return __('Auto-generated', 'thinkrank');
			case 'wordpress':
				return __('WordPress default', 'thinkrank');
			default:
				return source;
		}
	};

	if (isLoading) {
		return (
			<SkeletonCard
				lines={4}
				label={__('Loading robots.txt settings…', 'thinkrank')}
			/>
		);
	}

	if (loadFailed) {
		return (
			<SettingsLoadError
				onRetry={loadSettings}
				isRetrying={isLoading}
				message={__(
					'Your robots.txt settings could not be read, so this screen has nothing to edit yet. Nothing has changed. Retry to load them.',
					'thinkrank'
				)}
			/>
		);
	}

	const siteUrl = window.thinkrankAdmin?.siteUrl || window.location.origin;
	// Below the origin nothing this install serves is the crawler's
	// robots.txt (#1949): Open shows the one crawlers actually read.
	const notServed = effective?.out_of_sync_reason === 'subdirectory';
	const robotsUrl =
		notServed && effective?.crawler_url
			? effective.crawler_url
			: `${siteUrl}/robots.txt`;
	let servedBadge = __('Out of sync', 'thinkrank');
	if (effective?.in_sync) {
		servedBadge = __('In sync', 'thinkrank');
	} else if (notServed) {
		servedBadge = __('Not served to crawlers', 'thinkrank');
	}
	// Relative on purpose: this screen is served from wp-admin/, so it resolves
	// to the right place on a subdirectory install too.
	const readingSettingsUrl = 'options-reading.php';

	const served = summarizeRobots(effective?.content || '');
	const servedStats = [
		{
			key: 'groups',
			value: served.groups,
			label: _n(
				'crawler group',
				'crawler groups',
				served.groups,
				'thinkrank'
			),
		},
		{
			key: 'disallow',
			value: served.disallow,
			label: _n(
				'Disallow rule',
				'Disallow rules',
				served.disallow,
				'thinkrank'
			),
		},
		{
			key: 'allow',
			value: served.allow,
			label: _n('Allow rule', 'Allow rules', served.allow, 'thinkrank'),
		},
		{
			key: 'sitemaps',
			value: served.sitemaps,
			label: _n('sitemap', 'sitemaps', served.sitemaps, 'thinkrank'),
		},
	];

	const copyServed = async () => {
		try {
			await window.navigator.clipboard.writeText(
				effective?.content || ''
			);
			notify.success(__('Robots.txt copied.', 'thinkrank'));
		} catch (error) {
			notify.error(
				__(
					'Could not copy. Select the text and copy it instead.',
					'thinkrank'
				)
			);
		}
	};

	// Stored as "1" / "" by the settings endpoint, and absent until first
	// saved, which means allowed.
	const searchEnginesAllowed = !['', '0', 0, false].includes(
		settings.allow_search_engines
	);

	return (
		<div className="thinkrank-robots-management">
			<SettingsCard
				title={__('Robots.txt Management', 'thinkrank')}
				enabled={settings.robots_txt_enabled}
				onToggle={(value) =>
					persistSetting(
						{ robots_txt_enabled: value },
						value
							? __('Robots.txt management is on.', 'thinkrank')
							: __('Robots.txt management is off.', 'thinkrank')
					)
				}
				toggleLabel={__('Enable Robots.txt Management', 'thinkrank')}
				toggleBusy={isTogglingFeature}
				optimizationButtons={getOptimizationButtonConfig().map(
					(config, index) => (
						<OptimizationButton
							key={index}
							type={config.type}
							label={config.label}
							loadingLabel={config.loadingLabel}
							onClick={config.onClick}
							isBusy={config.isBusy}
							disabled={config.disabled}
						/>
					)
				)}
				notice={notice}
				onNoticeRemove={() => setNotice(null)}
				showDisabledWarning={true}
				disabledWarningMessage={__(
					'Robots.txt management is disabled. Enable to configure search engine access and generate robots.txt files.',
					'thinkrank'
				)}
			>
				{settings.robots_txt_enabled && (
					<Container direction="column" gap={4}>
						{effective && (
							<Card padding={false}>
								<SectionHeader
									title={__('Currently Served', 'thinkrank')}
									description={
										notServed
											? __(
													'What this site would serve at /robots.txt. Crawlers do not request it here.',
													'thinkrank'
												)
											: __(
													'What crawlers receive when they request /robots.txt right now.',
													'thinkrank'
												)
									}
									trailing={
										<div className="tr-flex tr-flex-wrap tr-items-center tr-justify-end tr-gap-2">
											<Badge
												variant={
													effective.in_sync
														? 'good'
														: 'warning'
												}
											>
												{servedBadge}
											</Badge>
											<Badge variant="info">
												{describeSourceLabel(
													effective.source
												)}
											</Badge>
										</div>
									}
								/>
								<div className="tr-flex tr-flex-col tr-gap-4 tr-px-6 tr-py-6">
									<p className="tr-m-0 tr-text-sm tr-text-tertiary">
										{describeSource(effective.source)}
									</p>

									{/* The one state the admin cannot otherwise
									    detect: what crawlers receive no longer
									    matches the body shown in the editor.
									    Either a physical file has drifted, or a
									    site-wide crawl block is overriding the
									    saved rules. */}
									{notServed && (
										<SubdirectoryRobotsNotice
											crawlerUrl={robotsUrl}
											siteUrl={siteUrl}
										/>
									)}
									{!effective.in_sync && !notServed && (
										<ServedOutOfSyncNotice
											reason={
												effective.out_of_sync_reason
											}
											searchEnginesAllowed={
												searchEnginesAllowed
											}
											onRewrite={rewriteRobotsFile}
											isRewriting={isGeneratingRobots}
											onAllowSearch={() =>
												onAllowSearchEnginesChange(true)
											}
											isSaving={isTogglingFeature}
											readingSettingsUrl={
												readingSettingsUrl
											}
										/>
									)}

									{effective.content ? (
										<>
											<div className="tr-flex tr-flex-wrap tr-items-center tr-justify-between tr-gap-3">
												<ul className="tr-m-0 tr-flex tr-list-none tr-flex-wrap tr-gap-2 tr-p-0">
													{servedStats.map((stat) => (
														<li
															key={stat.key}
															className="tr-m-0 tr-rounded-full tr-border tr-border-secondary tr-bg-white tr-px-3 tr-py-1 tr-text-xs tr-text-secondary"
														>
															<span className="tr-font-semibold tr-text-primary">
																{stat.value}
															</span>{' '}
															{stat.label}
														</li>
													))}
												</ul>
												<div className="tr-flex tr-items-center tr-gap-2">
													<Button
														variant="secondary"
														size="sm"
														onClick={copyServed}
													>
														{__(
															'Copy',
															'thinkrank'
														)}
													</Button>
													<a
														href={robotsUrl}
														target="_blank"
														rel="noopener noreferrer"
														className="tr-inline-flex tr-h-8 tr-items-center tr-gap-1 tr-rounded-md tr-border tr-border-primary tr-bg-white tr-px-3 tr-text-xs tr-font-medium tr-text-secondary tr-no-underline hover:tr-text-brand"
													>
														{__(
															'Open',
															'thinkrank'
														)}
														<span aria-hidden="true">
															↗
														</span>
													</a>
												</div>
											</div>
											<RobotsTxtView
												content={effective.content}
											/>
										</>
									) : (
										<p className="tr-m-0 tr-text-sm tr-italic tr-text-tertiary">
											{__(
												'WordPress is serving its own default robots.txt.',
												'thinkrank'
											)}
										</p>
									)}
								</div>
							</Card>
						)}

						<Card padding={false}>
							<SectionHeader
								title={__('Search Engine Access', 'thinkrank')}
								description={__(
									'Control how search engines can crawl your site.',
									'thinkrank'
								)}
							/>
							<div className="tr-flex tr-flex-col tr-divide-y tr-divide-line-2 tr-px-6">
								<SettingRow
									htmlFor="tr-allow-search-engines"
									title={__(
										'Allow Search Engines',
										'thinkrank'
									)}
									description={__(
										'Let search engines crawl your site. Switching this off adds “Disallow: /” for every crawler to robots.txt.',
										'thinkrank'
									)}
									control={
										<Toggle
											id="tr-allow-search-engines"
											checked={searchEnginesAllowed}
											onChange={
												onAllowSearchEnginesChange
											}
											disabled={isTogglingFeature}
										/>
									}
								>
									{!searchEnginesAllowed && (
										<Alert
											variant="warning"
											title={__(
												'Search engines cannot crawl your site',
												'thinkrank'
											)}
										>
											{__(
												'Every crawler, Google and Bing included, is told to stay out. New pages are not found and pages already indexed lose their descriptions. Switch this back on unless this is a staging or private site.',
												'thinkrank'
											)}
										</Alert>
									)}
								</SettingRow>

								<SettingRow
									htmlFor="query-protection"
									title={__(
										'Block Fabricated URLs',
										'thinkrank'
									)}
									description={__(
										'Answer 404 when a URL asks for content that does not exist, such as ?post_type=nosuchtype. Without this WordPress serves your blog listing at 200 for endless made-up variations. Tracking parameters, searches, pagination and previews are never affected.',
										'thinkrank'
									)}
									control={
										<Toggle
											id="query-protection"
											checked={
												!!settings.query_protection
											}
											onChange={(value) =>
												persistSetting(
													{ query_protection: value },
													value
														? __(
																'Fabricated URLs now answer 404.',
																'thinkrank'
															)
														: __(
																'Fabricated URLs are no longer blocked.',
																'thinkrank'
															)
												)
											}
											disabled={isTogglingFeature}
										/>
									}
								/>

								<SettingRow
									htmlFor="tr-canonical-scheme"
									title={__(
										'Canonical URL Scheme',
										'thinkrank'
									)}
									description={__(
										'The scheme ThinkRank publishes its own URLs with: the canonical tag, og:url, schema IDs, sitemap entries and the Sitemap line in robots.txt. Leave it on Automatic unless your site sits behind a proxy that handles HTTPS and leaves WordPress reporting the wrong scheme.',
										'thinkrank'
									)}
									control={
										<Select
											id="tr-canonical-scheme"
											label={__(
												'Canonical URL Scheme',
												'thinkrank'
											)}
											hideLabelFromVision
											className="tr-w-[240px]"
											value={
												settings.canonical_scheme ||
												'automatic'
											}
											options={[
												{
													value: 'automatic',
													label: __(
														'Automatic (follow WordPress)',
														'thinkrank'
													),
												},
												{
													value: 'https',
													label: __(
														'Always https',
														'thinkrank'
													),
												},
												{
													value: 'http',
													label: __(
														'Always http',
														'thinkrank'
													),
												},
											]}
											onChange={(e) =>
												persistSetting(
													{
														canonical_scheme:
															e.target.value,
													},
													__(
														'Canonical URL scheme saved.',
														'thinkrank'
													)
												)
											}
											disabled={isTogglingFeature}
										/>
									}
								/>

								<div className="tr-flex tr-flex-col tr-gap-3 tr-py-5">
									<div className="tr-flex tr-flex-wrap tr-items-start tr-justify-between tr-gap-3">
										<div className="tr-min-w-0">
											<h4 className="tr-m-0 tr-flex tr-items-center tr-gap-2 tr-text-sm tr-font-semibold tr-text-primary">
												{__(
													'Sitemap URLs',
													'thinkrank'
												)}
												{sitemapUrls.length > 0 && (
													<Badge variant="neutral">
														{sitemapUrls.length}
													</Badge>
												)}
											</h4>
											<p className="tr-m-0 tr-mt-1 tr-text-xs tr-text-tertiary">
												{sitemapEnabled
													? __(
															'Listed in robots.txt from your Sitemap settings, so crawlers find them without Search Console.',
															'thinkrank'
														)
													: __(
															'Sitemap generation is off, so robots.txt lists no sitemaps. Turn it on in Sitemap settings.',
															'thinkrank'
														)}
											</p>
										</div>
										<Button
											variant="ghost"
											size="sm"
											onClick={() => {
												if (onNavigate) {
													onNavigate(
														'crawling-ai-indexing',
														'xml-sitemap'
													);
												}
											}}
										>
											{__(
												'Sitemap settings',
												'thinkrank'
											)}{' '}
											→
										</Button>
									</div>

									{sitemapUrls.length > 0 ? (
										<ul className="tr-m-0 tr-grid tr-list-none tr-grid-cols-1 tr-gap-2 tr-p-0 md:tr-grid-cols-2">
											{sitemapUrls.map(
												(sitemap, index) => (
													<li
														key={index}
														className="tr-m-0"
													>
														<a
															href={
																sitemap.full_url ||
																`${siteUrl}${sitemap.url}`
															}
															target="_blank"
															rel="noopener noreferrer"
															className="tr-flex tr-items-center tr-justify-between tr-gap-3 tr-rounded-lg tr-border tr-border-secondary tr-bg-white tr-px-3 tr-py-2 tr-no-underline hover:tr-border-brand"
														>
															<code className="tr-truncate tr-bg-transparent tr-p-0 tr-text-xs tr-text-primary">
																{sitemap.url}
															</code>
															<span className="tr-shrink-0 tr-text-xs tr-text-tertiary">
																{
																	sitemap.type_label
																}
															</span>
														</a>
													</li>
												)
											)}
										</ul>
									) : (
										<p className="tr-m-0 tr-text-sm tr-italic tr-text-tertiary">
											{__(
												'No sitemaps configured',
												'thinkrank'
											)}
										</p>
									)}
								</div>
							</div>
						</Card>

						{/*
						 * Feeds. Not gated on robots_txt_enabled: these change
						 * the feed itself and its response header, not
						 * robots.txt.
						 */}
						<Card padding={false}>
							<SectionHeader
								title={__('Feeds', 'thinkrank')}
								description={__(
									'Content scrapers read your RSS feed to republish posts wholesale. These are the standard defences.',
									'thinkrank'
								)}
							/>
							<Container
								direction="column"
								gap={6}
								className="tr-px-6 tr-py-6 tr-divide-y tr-divide-line-2"
							>
								<Toggle
									id="feed-source-link"
									label={__(
										'Link Back To The Original',
										'thinkrank'
									)}
									description={__(
										'Sign each feed entry with a link to the post and to your site, so even a scraped copy links back to you.',
										'thinkrank'
									)}
									checked={!!settings.feed_source_link}
									onChange={(value) =>
										persistSetting(
											{ feed_source_link: value },
											value
												? __(
														'Feed entries now link back to the original.',
														'thinkrank'
													)
												: __(
														'Feed entries no longer link back.',
														'thinkrank'
													)
										)
									}
									disabled={isTogglingFeature}
								/>

								<div className="tr-pt-6">
									<Toggle
										id="feed-excerpt-only"
										label={__(
											'Shorten Entries To An Excerpt',
											'thinkrank'
										)}
										description={__(
											'Send an excerpt instead of the full post, so a scraper gets an intro rather than the article. Your subscribers see less too. Ignored when the Reading settings already send summaries.',
											'thinkrank'
										)}
										checked={!!settings.feed_excerpt_only}
										onChange={(value) =>
											persistSetting(
												{ feed_excerpt_only: value },
												value
													? __(
															'Feeds now send excerpts.',
															'thinkrank'
														)
													: __(
															'Feeds now send the full post.',
															'thinkrank'
														)
											)
										}
										disabled={isTogglingFeature}
									/>
								</div>

								<div className="tr-pt-6">
									<Toggle
										id="feed-noindex"
										label={__(
											'Keep Feeds Out Of Search',
											'thinkrank'
										)}
										description={__(
											'Serve feeds with a noindex header so a feed URL does not compete with the post it duplicates. Leave this off if you publish a podcast, whose feed has to stay indexable.',
											'thinkrank'
										)}
										checked={!!settings.feed_noindex}
										onChange={(value) =>
											persistSetting(
												{ feed_noindex: value },
												value
													? __(
															'Feeds are now kept out of search.',
															'thinkrank'
														)
													: __(
															'Feeds can now be indexed.',
															'thinkrank'
														)
											)
										}
										disabled={isTogglingFeature}
									/>
								</div>
							</Container>
						</Card>

						<Card padding={false}>
							<SectionHeader
								title={__('AI Crawlers', 'thinkrank')}
								description={__(
									'Choose which AI crawlers may read your content. Blocking one writes a rule for it into your robots.txt; everything else you have written there is left alone.',
									'thinkrank'
								)}
								trailing={
									aiCrawlers.length > 0 && (
										<Badge
											variant={
												blockedCount > 0
													? 'warning'
													: 'good'
											}
										>
											{blockedCount === 0
												? __('All allowed', 'thinkrank')
												: sprintf(
														/* translators: 1: number of blocked crawlers. 2: total number of known crawlers. */
														__(
															'%1$d of %2$d blocked',
															'thinkrank'
														),
														blockedCount,
														aiCrawlers.length
													)}
										</Badge>
									)
								}
							/>
							<div className="tr-flex tr-flex-col tr-gap-6 tr-px-6 tr-py-6">
								{aiCrawlers.length === 0 ? (
									<p className="tr-m-0 tr-text-sm tr-text-tertiary">
										{__(
											'No AI crawlers are registered.',
											'thinkrank'
										)}
									</p>
								) : (
									<>
										<div
											className="tr-flex tr-flex-wrap tr-items-center tr-gap-2"
											role="group"
											aria-label={__(
												'Quick settings',
												'thinkrank'
											)}
										>
											<Button
												size="sm"
												variant={
													crawlerMode === 'allow-all'
														? 'primary'
														: 'secondary'
												}
												onClick={() =>
													setAllCrawlerRules(false)
												}
												disabled={
													crawlerControlsDisabled
												}
												aria-pressed={
													crawlerMode === 'allow-all'
												}
											>
												{__('Allow all', 'thinkrank')}
											</Button>
											<Button
												size="sm"
												variant={
													crawlerMode ===
													'answer-only'
														? 'primary'
														: 'secondary'
												}
												onClick={keepAnswerEnginesOnly}
												disabled={
													crawlerControlsDisabled
												}
												aria-pressed={
													crawlerMode ===
													'answer-only'
												}
											>
												{__(
													'Keep AI search, block the rest',
													'thinkrank'
												)}
											</Button>
											<Button
												size="sm"
												variant={
													crawlerMode === 'block-all'
														? 'primary'
														: 'secondary'
												}
												onClick={onBlockAllCrawlers}
												disabled={
													crawlerControlsDisabled
												}
												aria-pressed={
													crawlerMode === 'block-all'
												}
											>
												{__('Block all', 'thinkrank')}
											</Button>
										</div>

										{crawlerSections().map((section) => (
											<section
												key={section.kind}
												className="tr-flex tr-flex-col tr-gap-3"
											>
												<div>
													<h4 className="tr-m-0 tr-text-sm tr-font-semibold tr-text-primary">
														{section.title}
													</h4>
													<p className="tr-m-0 tr-mt-1 tr-text-xs tr-text-tertiary">
														{section.description}
													</p>
												</div>
												<div className="tr-grid tr-grid-cols-1 tr-gap-3 lg:tr-grid-cols-2">
													{section.crawlers.map(
														(crawler) => {
															const blocked =
																isBlocked(
																	crawler.slug
																);
															const id = `tr-ai-crawler-${crawler.slug}`;
															return (
																<div
																	key={
																		crawler.slug
																	}
																	className={classnames(
																		'tr-flex tr-items-start tr-justify-between tr-gap-4 tr-rounded-lg tr-border tr-px-4 tr-py-3',
																		blocked
																			? 'tr-border-danger/30 tr-bg-danger-bg'
																			: 'tr-border-secondary tr-bg-white'
																	)}
																>
																	<div className="tr-min-w-0">
																		<label
																			htmlFor={
																				id
																			}
																			className="tr-flex tr-cursor-pointer tr-flex-wrap tr-items-baseline tr-gap-x-2 tr-text-sm tr-font-medium tr-text-primary"
																		>
																			{
																				crawler.label
																			}
																			<span className="tr-text-xs tr-font-normal tr-text-tertiary">
																				{
																					crawler.vendor_label
																				}
																			</span>
																		</label>
																		<p className="tr-m-0 tr-mt-1 tr-text-xs tr-text-tertiary">
																			{
																				crawler.purpose
																			}
																		</p>
																	</div>
																	<div className="tr-flex tr-shrink-0 tr-items-center tr-gap-2">
																		<span
																			className={classnames(
																				'tr-text-xs tr-font-medium',
																				blocked
																					? 'tr-text-danger'
																					: 'tr-text-success'
																			)}
																		>
																			{blocked
																				? __(
																						'Blocked',
																						'thinkrank'
																					)
																				: __(
																						'Allowed',
																						'thinkrank'
																					)}
																		</span>
																		<Toggle
																			id={
																				id
																			}
																			checked={
																				!blocked
																			}
																			onChange={(
																				allowed
																			) =>
																				setCrawlerRule(
																					crawler.slug,
																					crawler.label,
																					!allowed
																				)
																			}
																			disabled={
																				crawlerControlsDisabled
																			}
																		/>
																	</div>
																</div>
															);
														}
													)}
												</div>
											</section>
										))}
									</>
								)}
							</div>
						</Card>

						<Card padding={false}>
							<SectionHeader
								title={__('Robots.txt Content', 'thinkrank')}
								description={
									isCustomContent
										? __(
												'Your own rules, served instead of the auto-generated ones. The AI crawler rules above are added to them.',
												'thinkrank'
											)
										: __(
												'The rules ThinkRank generates from your settings. Edit and save to replace them with your own.',
												'thinkrank'
											)
								}
								trailing={
									<div className="tr-flex tr-items-center tr-gap-2">
										<Badge
											variant={
												isCustomContent
													? 'info'
													: 'neutral'
											}
										>
											{isCustomContent
												? __(
														'Custom rules',
														'thinkrank'
													)
												: __(
														'Auto-generated',
														'thinkrank'
													)}
										</Badge>
										{/* Button has no href, so the link is
										    an anchor styled like a secondary
										    button. */}
										<a
											href={robotsUrl}
											target="_blank"
											rel="noopener noreferrer"
											className="tr-inline-flex tr-h-8 tr-items-center tr-gap-1 tr-rounded-md tr-border tr-border-primary tr-bg-white tr-px-3 tr-text-xs tr-font-medium tr-text-secondary tr-no-underline hover:tr-text-brand"
										>
											{__('View Robots.txt', 'thinkrank')}
											<span aria-hidden="true">↗</span>
										</a>
									</div>
								}
							/>
							<div className="tr-flex tr-flex-col tr-gap-4 tr-px-6 tr-py-6">
								<div className="tr-flex tr-overflow-hidden tr-rounded-lg tr-border tr-border-primary tr-bg-white focus-within:tr-ring-2 focus-within:tr-ring-brand">
									<div
										ref={gutterRef}
										aria-hidden="true"
										className="tr-select-none tr-overflow-hidden tr-border-r tr-border-secondary tr-bg-brand-bg tr-px-3 tr-py-3 tr-text-right tr-font-mono tr-text-xs tr-leading-6 tr-text-tertiary"
									>
										{contentLines.map((line, index) => (
											<div key={index}>{index + 1}</div>
										))}
									</div>
									<label
										htmlFor="tr-robots-content"
										className="tr-sr-only"
									>
										{__('Robots.txt content', 'thinkrank')}
									</label>
									<textarea
										id="tr-robots-content"
										value={contentDraft}
										onChange={(e) =>
											setContentDraft(e.target.value)
										}
										onScroll={(e) => {
											if (gutterRef.current) {
												gutterRef.current.scrollTop =
													e.target.scrollTop;
											}
										}}
										rows={14}
										spellCheck={false}
										autoCapitalize="off"
										autoCorrect="off"
										wrap="off"
										placeholder="User-agent: *"
										className="tr-m-0 tr-block tr-min-h-[200px] tr-w-full tr-resize-y tr-rounded-none tr-border-0 tr-bg-white tr-px-3 tr-py-3 tr-font-mono tr-text-xs tr-leading-6 tr-text-primary tr-shadow-none focus:tr-shadow-none focus:tr-outline-none"
									/>
								</div>

								<div className="tr-flex tr-flex-wrap tr-items-center tr-justify-between tr-gap-3">
									<p className="tr-m-0 tr-text-xs tr-text-tertiary">
										{sprintf(
											/* translators: %d: number of lines in robots.txt. */
											_n(
												'%d line',
												'%d lines',
												contentLines.length,
												'thinkrank'
											),
											contentLines.length
										)}
										{' · '}
										{hasContentChanges ? (
											<span className="tr-font-medium tr-text-warning">
												{__(
													'Unsaved changes',
													'thinkrank'
												)}
											</span>
										) : (
											__('All changes saved', 'thinkrank')
										)}
									</p>
									<div className="tr-flex tr-flex-wrap tr-items-center tr-gap-2">
										{isCustomContent && (
											<Button
												variant="ghost"
												size="sm"
												onClick={() =>
													setConfirming(
														'reset-content'
													)
												}
												disabled={isTogglingFeature}
											>
												{__(
													'Reset to auto-generated',
													'thinkrank'
												)}
											</Button>
										)}
										{hasContentChanges && (
											<Button
												variant="secondary"
												size="sm"
												onClick={() =>
													setContentDraft(
														settings.robots_txt_content ||
															''
													)
												}
												disabled={isTogglingFeature}
											>
												{__(
													'Discard changes',
													'thinkrank'
												)}
											</Button>
										)}
										<Button
											variant="primary"
											size="sm"
											onClick={saveContent}
											loading={isTogglingFeature}
											disabled={
												!hasContentChanges ||
												isTogglingFeature
											}
										>
											{__('Save robots.txt', 'thinkrank')}
										</Button>
									</div>
								</div>
							</div>
						</Card>
					</Container>
				)}
			</SettingsCard>

			<Modal
				isOpen={confirming === 'block-all'}
				onClose={() => setConfirming(null)}
				title={sprintf(
					/* translators: %d: number of AI crawlers. */
					__('Block all %d AI crawlers?', 'thinkrank'),
					aiCrawlers.length
				)}
				footer={
					<>
						<Button
							variant="secondary"
							onClick={() => setConfirming(null)}
						>
							{__('Cancel', 'thinkrank')}
						</Button>
						<Button variant="danger" onClick={confirmPending}>
							{__('Block all crawlers', 'thinkrank')}
						</Button>
					</>
				}
			>
				<p className="tr-m-0 tr-text-sm tr-text-secondary">
					{answerEngineLabels.length > 0
						? sprintf(
								/* translators: %s: comma-separated crawler names, e.g. "OAI-SearchBot, PerplexityBot". */
								__(
									'This also blocks the crawlers that AI search tools use to read and cite your pages (%s), so your site stops appearing in ChatGPT search, Perplexity and Claude answers. To keep your content out of AI training only, block the training crawlers one by one instead.',
									'thinkrank'
								),
								answerEngineLabels.join(', ')
							)
						: __(
								'Every AI crawler will be told to stay out of your site.',
								'thinkrank'
							)}
				</p>
			</Modal>

			<Modal
				isOpen={confirming === 'disallow-all'}
				onClose={() => setConfirming(null)}
				title={__('Block search engines from your site?', 'thinkrank')}
				footer={
					<>
						<Button
							variant="secondary"
							onClick={() => setConfirming(null)}
						>
							{__('Cancel', 'thinkrank')}
						</Button>
						<Button variant="danger" onClick={confirmPending}>
							{__('Block search engines', 'thinkrank')}
						</Button>
					</>
				}
			>
				<p className="tr-m-0 tr-text-sm tr-text-secondary">
					{__(
						'Your robots.txt will tell every crawler, Google and Bing included, to stay out of your whole site. New pages will not be found and pages already in search results lose their descriptions. Only do this on a staging or private site.',
						'thinkrank'
					)}
				</p>
			</Modal>

			<Modal
				isOpen={confirming === 'reset-content'}
				onClose={() => setConfirming(null)}
				title={__(
					'Reset robots.txt to the auto-generated rules?',
					'thinkrank'
				)}
				footer={
					<>
						<Button
							variant="secondary"
							onClick={() => setConfirming(null)}
						>
							{__('Cancel', 'thinkrank')}
						</Button>
						<Button variant="danger" onClick={confirmPending}>
							{__('Reset rules', 'thinkrank')}
						</Button>
					</>
				}
			>
				<p className="tr-m-0 tr-text-sm tr-text-secondary">
					{__(
						'Your custom rules are deleted and robots.txt is built from your settings again, with your sitemaps and the AI crawler rules above. Copy anything you want to keep first.',
						'thinkrank'
					)}
				</p>
			</Modal>
		</div>
	);
};

export default RobotsManagement;
