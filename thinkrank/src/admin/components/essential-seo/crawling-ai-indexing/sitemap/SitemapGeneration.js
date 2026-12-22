/**
 * Sitemap Generation Component — Shell
 *
 * Redesigned — uses plugin UI components and Tailwind classes.
 * All state management, validation, and API logic unchanged.
 *
 * @package
 * @since 1.0.0 (refactored 1.11.0)
 */

import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	SkeletonCard,
	Card,
	ColorPicker,
	Input,
	Select,
	Toggle,
	Button,
	Container,
} from '../../../ui';
import MediaPicker from '../../../common/MediaPicker';
import SettingsCard from '../../../common/SettingsCard';
import SectionHeader from '../../../common/SectionHeader';
import SettingRow from '../../../common/SettingRow';
import FormField from '../../../common/FormField';
import OptimizationButton from '../../../common/OptimizationButton';

import RegenerationHealth from './RegenerationHealth';
import SitemapOverview from './SitemapOverview';
import ExcludeIdsField from './ExcludeIdsField';
import SitemapStylePreview from './SitemapStylePreview';
import { getSitemapTypeOptions } from './typeOptions';
import {
	validateInput,
	validateSitemapUrl,
	effectiveUrlPattern,
	urlPatternMissingType,
} from './validators';
import { getDefaultSettings, applyPreset, applyUrlPattern } from './presets';
import {
	loadSettings,
	saveSettings,
	saveSettingsObject,
	generateSitemap,
	validateSingleSitemap,
	validateAllSitemaps,
	pingSearchEngines,
	styledViewUrl,
	sitemapPublicUrl,
} from './api';
import useAutosaveSettings from '../../../../hooks/useAutosaveSettings';
import AdvancedOnly from '../../../common/AdvancedOnly';

/* ── Icons ──────────────────────────────────────────────────────────────── */

const IconLink = () => (
	<svg
		width="15"
		height="15"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71" />
		<path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71" />
	</svg>
);

const IconSettings = () => (
	<svg
		width="15"
		height="15"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<circle cx="12" cy="12" r="3" />
		<path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
	</svg>
);

const IconFilter = () => (
	<svg
		width="15"
		height="15"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3" />
	</svg>
);

const IconShield = () => (
	<svg
		width="15"
		height="15"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
	</svg>
);

const IconSliders = () => (
	<svg
		width="15"
		height="15"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<line x1="4" y1="21" x2="4" y2="14" />
		<line x1="4" y1="10" x2="4" y2="3" />
		<line x1="12" y1="21" x2="12" y2="12" />
		<line x1="12" y1="8" x2="12" y2="3" />
		<line x1="20" y1="21" x2="20" y2="16" />
		<line x1="20" y1="12" x2="20" y2="3" />
		<line x1="1" y1="14" x2="7" y2="14" />
		<line x1="9" y1="8" x2="15" y2="8" />
		<line x1="17" y1="16" x2="23" y2="16" />
	</svg>
);

const IconPlus = () => (
	<svg
		width="14"
		height="14"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2.5"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<line x1="12" y1="5" x2="12" y2="19" />
		<line x1="5" y1="12" x2="19" y2="12" />
	</svg>
);

const IconTrash = () => (
	<svg
		width="13"
		height="13"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<polyline points="3 6 5 6 21 6" />
		<path d="M19 6l-1 14H6L5 6" />
		<path d="M10 11v6" />
		<path d="M14 11v6" />
		<path d="M9 6V4h6v2" />
	</svg>
);

const IconExternalLink = () => (
	<svg
		width="12"
		height="12"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6" />
		<polyline points="15 3 21 3 21 9" />
		<line x1="10" y1="14" x2="21" y2="3" />
	</svg>
);

const IconShare = () => (
	<svg
		width="14"
		height="14"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<circle cx="18" cy="5" r="3" />
		<circle cx="6" cy="12" r="3" />
		<circle cx="18" cy="19" r="3" />
		<line x1="8.59" y1="13.51" x2="15.42" y2="17.49" />
		<line x1="15.41" y1="6.51" x2="8.59" y2="10.49" />
	</svg>
);

const IconRefresh = () => (
	<svg
		width="14"
		height="14"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
	>
		<polyline points="1 4 1 10 7 10" />
		<path d="M3.51 15a9 9 0 1 0 .49-4.86" />
	</svg>
);

/* ── Option arrays ───────────────────────────────────────────────────────── */

const PRESET_OPTIONS = [
	{ value: 'basic', label: __('Basic (Single sitemap)', 'thinkrank') },
	{ value: 'wordpress-core', label: __('WordPress Core', 'thinkrank') },
	{
		value: 'segmented',
		label: __('Segmented (Posts, Pages, Categories)', 'thinkrank'),
	},
	{
		value: 'ecommerce',
		label: __('E-commerce (Products, Categories)', 'thinkrank'),
	},
	{
		value: 'complete',
		label: __('Complete (All content + Custom post types)', 'thinkrank'),
	},
	{
		value: 'custom',
		label: __('Custom (User-modified configuration)', 'thinkrank'),
	},
];

const statusStyle = (s) => {
	if (s === 'active')
		return 'tr-bg-success-bg tr-text-success tr-border-success';
	if (s === 'not_found')
		return 'tr-bg-danger-bg tr-text-danger tr-border-danger';
	if (s === 'error')
		return 'tr-bg-warning-bg tr-text-warning tr-border-warning';
	return 'tr-bg-white tr-text-tertiary tr-border-secondary';
};

const statusLabel = (s) => {
	if (s === 'active') return __('Active', 'thinkrank');
	if (s === 'not_found') return __('Not Found', 'thinkrank');
	if (s === 'error') return __('Error', 'thinkrank');
	return __('Unknown', 'thinkrank');
};

/* ── Component ───────────────────────────────────────────────────────────── */

/**
 * Whether an inclusion flag is on.
 *
 * Settings round-trip through the database as '1' / '', never as real booleans,
 * so a strict comparison against `false` can never exclude anything. An absent
 * key is treated as enabled, preserving the previous default for a payload that
 * omits it entirely.
 *
 * @param {boolean|string|number|undefined} value Stored flag.
 * @return {boolean} True when the type should be included.
 */
const isEnabled = (value) =>
	value === undefined || value === null
		? true
		: value !== false && value !== '' && value !== '0' && value !== 0;

const SitemapGeneration = () => {
	const [isLoading, setIsLoading] = useState(true);
	const [isSaving, setIsSaving] = useState(false);
	const [isGenerating, setIsGenerating] = useState(false);
	const [settings, setSettings] = useState({});
	const [hasChanges, setHasChanges] = useState(false);
	const [notice, setNotice] = useState(null);
	const [selectedPreset, setSelectedPreset] = useState('basic');
	const [isValidatingAll, setIsValidatingAll] = useState(false);
	const [validatingIndex, setValidatingIndex] = useState(null);
	const [isPinging, setIsPinging] = useState(false);
	const [health, setHealth] = useState(null);
	// 'static' | 'dynamic' | null — the server's resolution of delivery_mode,
	// which may be stored as 'auto'.
	const [resolvedDeliveryMode, setResolvedDeliveryMode] = useState(null);
	// Child sitemaps the generator skips because their post type or taxonomy is
	// no longer registered (a deactivated plugin's). They stay configured, so
	// reactivating the plugin brings them back, but nothing is published.
	// Held as the types of the rows the server flagged, not their URLs: the
	// server's verdict is per type, and a row's URL and type are both editable
	// here, so matching by URL went stale as soon as either one changed.
	const [unregisteredTypes, setUnregisteredTypes] = useState([]);
	const isUnregistered = (sitemap) =>
		unregisteredTypes.includes(sitemap.type);
	// Registered children the last build published nothing for, as a
	// type => reason ('empty' | 'excluded') map, keyed by type for the same
	// reason (#1219).
	const [unpublishedTypes, setUnpublishedTypes] = useState({});
	// Registered post type / taxonomy label by child type, for the Type
	// dropdown (#1221).
	const [typeLabels, setTypeLabels] = useState({});
	const unpublishedReason = (sitemap) =>
		isUnregistered(sitemap) || sitemap.type === 'index'
			? null
			: unpublishedTypes[sitemap.type] || null;
	const unpublishedHint = (sitemap) => {
		if (isUnregistered(sitemap)) {
			return __(
				'Not published: this content type is no longer registered',
				'thinkrank'
			);
		}
		switch (unpublishedReason(sitemap)) {
			case 'empty':
				return __('No content to publish yet', 'thinkrank');
			case 'excluded':
				return __(
					'Not published: this content type is excluded from the sitemap',
					'thinkrank'
				);
			default:
				return null;
		}
	};

	// A sitemap URL is live either because a file was written (static) or
	// because WordPress answers the URL from PHP (dynamic). Dynamic delivery
	// deliberately never sets last_generated — it means "a file is on disk" —
	// so gating the links on it alone disabled them forever on those sites.
	const sitemapsAreLive =
		Boolean(settings.last_generated) || resolvedDeliveryMode === 'dynamic';

	// Every row's type as loaded, so a row whose type is changed can be set
	// back to a custom post type or taxonomy the fixed options lack (#1052).
	// One list for the screen rather than a map by URL, which lost the type
	// as soon as the admin edited the URL.
	const [loadedTypes, setLoadedTypes] = useState(null);
	useEffect(() => {
		if (!isLoading && loadedTypes === null) {
			setLoadedTypes(
				(settings.sitemap_urls || []).map((sitemap) => sitemap.type)
			);
		}
	}, [isLoading]); // eslint-disable-line react-hooks/exhaustive-deps

	// Sitemap generation and sitemap styling are feature switches, so flipping
	// either one is the save (see hooks/useAutosaveSettings.js). Everything else
	// on this screen still commits through the Save Settings button.
	const { update: persistSetting, isSaving: isTogglingFeature } =
		useAutosaveSettings({
			settings,
			setSettings,
			// A switch is a save too, and queues the same rebuild.
			save: async (next) => {
				const data = await saveSettingsObject(next);
				if (data.health) {
					setHealth(data.health);
				}
			},
			logLabel: 'ThinkRank',
		});

	const stringToTokens = (str) => {
		if (!str) return [];
		return str
			.split(',')
			.map((item) => item.trim())
			.filter((item) => item);
	};

	const tokensToString = (tokens) => {
		if (!Array.isArray(tokens)) return '';
		return tokens.join(', ');
	};

	const handleSettingChange = (key, value) => {
		try {
			const validatedValue = validateInput(key, value);
			setSettings((prev) => {
				const newSettings = { ...prev, [key]: validatedValue };

				if (
					key === 'custom_url_pattern' &&
					value &&
					!urlPatternMissingType(validatedValue) &&
					newSettings.sitemap_urls
				) {
					// Built from the pattern as stored: the default when
					// empty, always ending in .xml.
					const pattern = effectiveUrlPattern(validatedValue);
					// Decided by the rows, not by the preset's name: a
					// stored 'basic' beside several configured rows would
					// otherwise replace them all with one (#1767).
					const contentRows = newSettings.sitemap_urls.filter(
						(sitemap) =>
							sitemap.type !== 'index' &&
							sitemap.type !== 'wordpress'
					);
					if (selectedPreset === 'basic') {
						setSelectedPreset('custom');
						newSettings.selected_preset = 'custom';
					}
					if (selectedPreset === 'basic' && contentRows.length <= 1) {
						const newUrl = pattern.replace('{type}', 'general');
						newSettings.sitemap_urls = [
							{
								url: newUrl.startsWith('/')
									? newUrl
									: '/' + newUrl,
								type: 'general',
								enabled: true,
								last_checked: null,
								status: 'unknown',
							},
						];
					} else {
						newSettings.sitemap_urls = newSettings.sitemap_urls.map(
							(sitemap) => {
								if (
									sitemap.type === 'index' ||
									sitemap.type === 'wordpress'
								)
									return sitemap;
								const newUrl = pattern.replace(
									'{type}',
									sitemap.type
								);
								return {
									...sitemap,
									url: newUrl.startsWith('/')
										? newUrl
										: '/' + newUrl,
								};
							}
						);
					}
				}

				if (key === 'use_sitemap_index') {
					if (value) {
						const pattern = effectiveUrlPattern(
							newSettings.custom_url_pattern
						);
						const child = (type) => {
							let file = pattern.replace('{type}', type);
							if (!file.startsWith('/')) file = '/' + file;
							return {
								url: file,
								type,
								enabled: true,
								last_checked: null,
								status: 'unknown',
							};
						};
						// Populate the segmented set so the index has real child sitemaps.
						const urls = [
							{
								url: '/sitemap_index.xml',
								type: 'index',
								enabled: true,
								last_checked: null,
								status: 'unknown',
							},
						];
						// The API returns these as '1' / '' strings, so a strict
						// `!== false` was true even for a disabled type — only a
						// real boolean false would have excluded it, and the
						// settings layer never produces one. Coerce, then test
						// truthiness (which is what the tags line always did).
						if (isEnabled(newSettings.include_posts))
							urls.push(child('posts'));
						if (isEnabled(newSettings.include_pages))
							urls.push(child('pages'));
						if (isEnabled(newSettings.include_categories))
							urls.push(child('categories'));
						if (isEnabled(newSettings.include_tags))
							urls.push(child('tags'));
						newSettings.sitemap_urls = urls;
					} else {
						newSettings.sitemap_urls = [
							{
								url: '/sitemap.xml',
								type: 'general',
								enabled: true,
								last_checked: null,
								status: 'unknown',
							},
						];
					}
				}

				return newSettings;
			});
			setHasChanges(true);
		} catch (error) {
			setNotice({
				status: 'error',
				message:
					error.message ||
					__(
						'Invalid input provided. Please check your settings.',
						'thinkrank'
					),
			});
		}
	};

	const addNewSitemap = () => {
		setSettings((prev) => ({
			...prev,
			sitemap_urls: [
				...(prev.sitemap_urls || []),
				{
					url: applyUrlPattern('general', settings),
					type: 'general',
					enabled: true,
					last_checked: null,
					status: 'unknown',
				},
			],
			use_sitemap_index: true,
		}));
		setSelectedPreset('custom');
		setSettings((prev) => ({ ...prev, selected_preset: 'custom' }));
		setHasChanges(true);
	};

	/**
	 * Update a single sitemap row.
	 *
	 * @param {number}  index               Row index.
	 * @param {Object}  updatedSitemap      New row value.
	 * @param {Object}  options             Behaviour flags.
	 * @param {boolean} options.validateUrl Normalise/validate the URL (blur/commit only).
	 *                                      Off while typing so partial input like
	 *                                      "/sitemap.x" isn't rejected keystroke-by-keystroke.
	 * @param {boolean} options.markDirty   Mark settings dirty + switch preset to custom.
	 *                                      Off for status write-backs (validate/ping), which
	 *                                      must not make the form look unsaved.
	 */
	const updateSitemap = (index, updatedSitemap, options = {}) => {
		const { validateUrl = false, markDirty = true } = options;
		try {
			let nextSitemap = updatedSitemap;

			if (validateUrl && nextSitemap.url) {
				// Copy rather than mutate the caller's object.
				nextSitemap = {
					...nextSitemap,
					url: validateSitemapUrl(nextSitemap.url),
				};
			}

			// Single state update (previously two setSettings calls caused an extra render).
			setSettings((prev) => ({
				...prev,
				sitemap_urls: prev.sitemap_urls.map((sitemap, i) =>
					i === index ? nextSitemap : sitemap
				),
				...(markDirty ? { selected_preset: 'custom' } : {}),
			}));

			if (markDirty) {
				setSelectedPreset('custom');
				setHasChanges(true);
			}
		} catch (error) {
			setNotice({
				status: 'error',
				message:
					error.message ||
					__('Invalid sitemap URL provided', 'thinkrank'),
			});
		}
	};

	const removeSitemap = (index) => {
		setSettings((prev) => ({
			...prev,
			sitemap_urls: prev.sitemap_urls.filter((_, i) => i !== index),
		}));
		setSelectedPreset('custom');
		setSettings((prev) => ({ ...prev, selected_preset: 'custom' }));
		setHasChanges(true);
	};

	const getApiContext = () => ({
		settings,
		setSettings,
		setIsLoading,
		setIsSaving,
		setIsGenerating,
		setHasChanges,
		setNotice,
		setSelectedPreset,
		setIsValidatingAll,
		setValidatingIndex,
		setIsPinging,
		setHealth,
		setResolvedDeliveryMode,
		setUnregisteredTypes,
		setUnpublishedTypes,
		setTypeLabels,
		getDefaultSettings,
		updateSitemap,
	});

	useEffect(() => {
		loadSettings(getApiContext());
	}, []);

	const getOptimizationButtonConfig = () => [
		<OptimizationButton
			key="generate"
			type="generate"
			label={__('Generate Sitemap', 'thinkrank')}
			loadingLabel={__('Generating…', 'thinkrank')}
			onClick={() => generateSitemap(getApiContext())}
			isBusy={isGenerating}
			disabled={!settings.enabled || isGenerating}
		/>,
	];

	if (isLoading) {
		return (
			<div className="thinkrank-loading">
				<SkeletonCard lines={3} />
			</div>
		);
	}

	// The home URL, not the origin: on a subdirectory install the sitemaps
	// live below the install's directory (#1943).
	const homeUrl = window.thinkrankAdmin?.siteUrl || window.location.origin;
	const ctx = getApiContext();

	// Stored as "1" / "" by the settings endpoint.
	const usesIndex = ['1', 1, true].includes(settings.use_sitemap_index);
	const childSitemaps = (settings.sitemap_urls || []).filter(
		(sitemap) => sitemap.type !== 'index'
	);
	// What the field shows (as typed) and what the files are named from.
	const typedPattern = settings.custom_url_pattern ?? '';
	const urlPattern = effectiveUrlPattern(typedPattern);
	const patternMissingType = urlPatternMissingType(typedPattern);
	const mainSitemapUrl = sitemapPublicUrl(
		usesIndex
			? '/sitemap_index.xml'
			: childSitemaps[0]?.url || '/sitemap.xml',
		homeUrl
	);

	/**
	 * One row's state, from the same predicates the rest of the screen uses.
	 *
	 * @param {Object} sitemap Row.
	 * @return {{label: string, dotClass: string, textClass: string}} Status.
	 */
	const rowStatus = (sitemap) => {
		if (isUnregistered(sitemap)) {
			return {
				label: __('Not registered', 'thinkrank'),
				dotClass: 'tr-bg-warning',
				textClass: 'tr-text-warning',
			};
		}
		if (unpublishedReason(sitemap) === 'empty') {
			return {
				label: __('Nothing to list', 'thinkrank'),
				dotClass: 'tr-bg-line',
				textClass: 'tr-text-tertiary',
			};
		}
		if (unpublishedReason(sitemap) === 'excluded') {
			return {
				label: __('Excluded', 'thinkrank'),
				dotClass: 'tr-bg-line',
				textClass: 'tr-text-tertiary',
			};
		}
		if (!sitemapsAreLive) {
			return {
				label: __('Not generated', 'thinkrank'),
				dotClass: 'tr-bg-line',
				textClass: 'tr-text-tertiary',
			};
		}
		return {
			label:
				sitemap.type === 'index'
					? __('Index', 'thinkrank')
					: __('Published', 'thinkrank'),
			dotClass: 'tr-bg-success',
			textClass: 'tr-text-success',
		};
	};

	return (
		<div className="thinkrank-sitemap-tab">
			<RegenerationHealth health={health} />

			<SettingsCard
				title={__('XML Sitemap Management', 'thinkrank')}
				enabled={settings.enabled}
				onToggle={(value) =>
					persistSetting(
						{ enabled: value },
						value
							? __('XML sitemap is on.', 'thinkrank')
							: __('XML sitemap is off.', 'thinkrank')
					)
				}
				toggleLabel={__('Enable Sitemap', 'thinkrank')}
				toggleBusy={isTogglingFeature}
				optimizationButtons={getOptimizationButtonConfig()}
				notice={notice}
				onNoticeRemove={() => setNotice(null)}
				showDisabledWarning={true}
				disabledWarningMessage={__(
					'XML sitemap generation is disabled. Enable to configure multiple sitemaps, content inclusion, and search engine notifications.',
					'thinkrank'
				)}
			>
				<Container direction="column" gap={4}>
					{settings.enabled && (
						<SitemapOverview
							mainUrl={mainSitemapUrl}
							isIndex={usesIndex}
							isLive={sitemapsAreLive}
							health={health}
							deliveryMode={resolvedDeliveryMode}
							publishedCount={
								childSitemaps.filter(
									(sitemap) => !unpublishedHint(sitemap)
								).length
							}
							configuredCount={childSitemaps.length}
						/>
					)}

					{/* ── Sitemap URLs ──────────────────────────────────── */}
					<Card padding={false}>
						<SectionHeader
							title={__('Sitemap URLs', 'thinkrank')}
							description={__(
								'Which sitemaps are generated for your site, and how they are delivered.',
								'thinkrank'
							)}
						/>
						<div className="tr-flex tr-flex-col tr-divide-y tr-divide-line-2 tr-px-6">
							<SettingRow
								htmlFor="use-sitemap-index"
								title={__('Use Sitemap Index', 'thinkrank')}
								description={__(
									'Generate a sitemap index referencing multiple individual sitemaps (recommended for large sites)',
									'thinkrank'
								)}
								control={
									<Toggle
										id="use-sitemap-index"
										checked={usesIndex}
										onChange={(value) =>
											handleSettingChange(
												'use_sitemap_index',
												value
											)
										}
										disabled={!settings.enabled}
									/>
								}
							/>

							<SettingRow
								htmlFor="tr-sitemap-delivery"
								title={__('Sitemap Delivery', 'thinkrank')}
								description={__(
									'Automatic writes sitemap files when your WordPress folder is writable, and serves the sitemap directly when it is not. Choose Served by WordPress if your host keeps the WordPress folder read only.',
									'thinkrank'
								)}
								control={
									<Select
										id="tr-sitemap-delivery"
										label={__(
											'Sitemap Delivery',
											'thinkrank'
										)}
										hideLabelFromVision
										className="tr-w-[260px]"
										value={settings.delivery_mode || 'auto'}
										options={[
											{
												value: 'auto',
												label: __(
													'Automatic (recommended)',
													'thinkrank'
												),
											},
											{
												value: 'static',
												label: __(
													'Static files in the site root',
													'thinkrank'
												),
											},
											{
												value: 'dynamic',
												label: __(
													'Served by WordPress, no files written',
													'thinkrank'
												),
											},
										]}
										onChange={(e) =>
											handleSettingChange(
												'delivery_mode',
												e.target.value
											)
										}
										disabled={!settings.enabled}
									/>
								}
							/>

							<SettingRow
								htmlFor="tr-sitemap-preset"
								title={__('Quick Setup Templates', 'thinkrank')}
								description={__(
									'Fill the list below with a ready-made set of sitemaps. You can still edit every row afterwards.',
									'thinkrank'
								)}
								control={
									<Select
										id="tr-sitemap-preset"
										label={__(
											'Quick Setup Templates',
											'thinkrank'
										)}
										hideLabelFromVision
										className="tr-w-[260px]"
										value={selectedPreset}
										options={PRESET_OPTIONS}
										onChange={(e) =>
											applyPreset(e.target.value, ctx)
										}
										disabled={!settings.enabled}
									/>
								}
							/>

							{/* Sitemap rows. Each row carries its own status
							    and its own link, which only goes live once the
							    URL answers: after generation on a static site,
							    or straight away on a dynamic one, where
							    WordPress serves it and no file is written.
							    Otherwise it would 404, so it stays a disabled
							    stand-in with the reason as its title. */}
							<div className="tr-flex tr-flex-col tr-gap-3 tr-py-5">
								<div className="tr-flex tr-items-center tr-justify-between tr-gap-3">
									<h4 className="tr-m-0 tr-flex tr-items-center tr-gap-2 tr-text-sm tr-font-semibold tr-text-primary">
										{__('Sitemaps', 'thinkrank')}
										<span className="tr-rounded-full tr-bg-brand-bg tr-px-2 tr-py-0.5 tr-text-xs tr-font-medium tr-text-brand">
											{settings.sitemap_urls?.length || 0}
										</span>
									</h4>
									<Button
										variant="secondary"
										size="sm"
										onClick={addNewSitemap}
										disabled={!settings.enabled}
									>
										<IconPlus />
										{__('Add Sitemap URL', 'thinkrank')}
									</Button>
								</div>

								<div className="tr-overflow-hidden tr-rounded-lg tr-border tr-border-secondary tr-bg-white">
									<div
										aria-hidden="true"
										className="tr-hidden tr-grid-cols-[140px_minmax(0,1fr)_190px_96px] tr-gap-3 tr-border-b tr-border-secondary tr-bg-brand-bg/40 tr-px-4 tr-py-2 tr-text-xs tr-font-medium tr-uppercase tr-tracking-wide tr-text-tertiary xl:tr-grid"
									>
										<span>{__('Status', 'thinkrank')}</span>
										<span>{__('URL', 'thinkrank')}</span>
										<span>{__('Type', 'thinkrank')}</span>
										<span className="tr-sr-only">
											{__('Actions', 'thinkrank')}
										</span>
									</div>
									<ul className="tr-m-0 tr-list-none tr-divide-y tr-divide-line-2 tr-p-0">
										{settings.sitemap_urls?.map(
											(sitemap, index) => {
												const status =
													rowStatus(sitemap);
												const hint =
													unpublishedHint(sitemap) ||
													(sitemapsAreLive
														? null
														: __(
																'Generate the sitemap to enable this link',
																'thinkrank'
															));
												let reason = null;
												if (isUnregistered(sitemap)) {
													reason = __(
														'Not published: this content type is no longer registered. Remove this URL, or reactivate the plugin that adds it.',
														'thinkrank'
													);
												} else if (
													unpublishedReason(
														sitemap
													) === 'empty'
												) {
													reason = __(
														'Not published: there is no content of this type to list yet. It is published once there is.',
														'thinkrank'
													);
												} else if (
													unpublishedReason(
														sitemap
													) === 'excluded'
												) {
													reason = __(
														'Not published: this content type is excluded from the sitemap in its content type settings.',
														'thinkrank'
													);
												}
												return (
													<li
														key={index}
														data-sitemap-row={
															sitemap.url
														}
														className="tr-m-0 tr-grid tr-grid-cols-1 tr-items-center tr-gap-x-3 tr-gap-y-1 tr-px-4 tr-py-2 hover:tr-bg-brand-bg/30 xl:tr-grid-cols-[140px_minmax(0,1fr)_190px_96px]"
													>
														<span
															className={`tr-inline-flex tr-items-center tr-gap-2 tr-text-xs tr-font-medium ${status.textClass}`}
														>
															<span
																aria-hidden="true"
																className={`tr-h-2 tr-w-2 tr-shrink-0 tr-rounded-full ${status.dotClass}`}
															/>
															{status.label}
														</span>
														<div className="tr-min-w-0">
															{/*
															 * onChange stays free-form: validating every keystroke
															 * rejected partial input (e.g. "/sitemap.x") and froze
															 * the field. The URL is validated/normalised on blur.
															 */}
															<Input
																id={`tr-sitemap-url-${index}`}
																label={__(
																	'URL',
																	'thinkrank'
																)}
																hideLabelFromVision
																variant="ghost"
																value={
																	sitemap.url
																}
																onChange={(e) =>
																	updateSitemap(
																		index,
																		{
																			...sitemap,
																			url: e
																				.target
																				.value,
																		}
																	)
																}
																onBlur={(e) =>
																	updateSitemap(
																		index,
																		{
																			...sitemap,
																			url: e
																				.target
																				.value,
																		},
																		{
																			validateUrl: true,
																		}
																	)
																}
																placeholder="/sitemap.xml"
																disabled={
																	!settings.enabled
																}
															/>
														</div>
														<Select
															id={`tr-sitemap-type-${index}`}
															label={__(
																'Type',
																'thinkrank'
															)}
															hideLabelFromVision
															variant="ghost"
															value={sitemap.type}
															options={getSitemapTypeOptions(
																sitemap.type,
																loadedTypes ||
																	[],
																typeLabels
															)}
															onChange={(e) =>
																updateSitemap(
																	index,
																	{
																		...sitemap,
																		type: e
																			.target
																			.value,
																	}
																)
															}
															disabled={
																!settings.enabled
															}
														/>
														<div className="tr-flex tr-items-center tr-justify-end tr-gap-1">
															{hint ? (
																<span
																	data-sitemap-open={
																		sitemap.url
																	}
																	title={hint}
																	aria-label={
																		hint
																	}
																	className="tr-flex tr-h-8 tr-w-8 tr-cursor-not-allowed tr-items-center tr-justify-center tr-rounded-md tr-text-line"
																>
																	<IconExternalLink />
																</span>
															) : (
																<a
																	data-sitemap-open={
																		sitemap.url
																	}
																	href={sitemapPublicUrl(
																		sitemap.url,
																		homeUrl
																	)}
																	target="_blank"
																	rel="noopener noreferrer"
																	title={__(
																		'Open',
																		'thinkrank'
																	)}
																	aria-label={sprintf(
																		/* translators: %s: sitemap URL. */
																		__(
																			'Open %s',
																			'thinkrank'
																		),
																		sitemap.url
																	)}
																	className="tr-flex tr-h-8 tr-w-8 tr-items-center tr-justify-center tr-rounded-md tr-text-brand tr-no-underline hover:tr-bg-brand-bg"
																>
																	<IconExternalLink />
																</a>
															)}
															<button
																type="button"
																onClick={() =>
																	removeSitemap(
																		index
																	)
																}
																disabled={
																	!settings.enabled ||
																	(settings
																		.sitemap_urls
																		?.length ??
																		0) <= 1
																}
																aria-label={sprintf(
																	/* translators: %s: sitemap URL. */
																	__(
																		'Remove %s',
																		'thinkrank'
																	),
																	sitemap.url
																)}
																title={__(
																	'Remove',
																	'thinkrank'
																)}
																className="tr-flex tr-h-8 tr-w-8 tr-shrink-0 tr-cursor-pointer tr-items-center tr-justify-center tr-rounded-md tr-border-0 tr-bg-transparent tr-text-tertiary tr-transition-colors tr-duration-150 hover:tr-bg-danger-bg hover:tr-text-danger disabled:tr-cursor-not-allowed disabled:tr-opacity-40"
															>
																<IconTrash />
															</button>
														</div>
														{reason && (
															<p
																className={`tr-m-0 tr-text-xs xl:tr-col-start-2 xl:tr-col-end-5 xl:tr-pl-3 ${
																	isUnregistered(
																		sitemap
																	)
																		? 'tr-text-warning'
																		: 'tr-text-tertiary'
																}`}
															>
																{reason}
															</p>
														)}
														{/* The XML no longer asks the browser to style
														    it (#1606), so the styled page is linked here. */}
														{!hint &&
															!!settings.enable_styling &&
															styledViewUrl(
																sitemap.url,
																homeUrl
															) && (
																<a
																	href={styledViewUrl(
																		sitemap.url,
																		homeUrl
																	)}
																	target="_blank"
																	rel="noopener noreferrer"
																	className="tr-inline-flex tr-items-center tr-gap-1 tr-text-xs tr-text-brand hover:tr-underline xl:tr-col-start-2 xl:tr-col-end-5 xl:tr-pl-3"
																>
																	{__(
																		'View styled sitemap',
																		'thinkrank'
																	)}{' '}
																	<IconExternalLink />
																</a>
															)}
													</li>
												);
											}
										)}
									</ul>
								</div>

								{!sitemapsAreLive && (
									<p className="tr-m-0 tr-text-xs tr-text-tertiary">
										{__(
											'Click “Generate Sitemap” to create these files before opening them.',
											'thinkrank'
										)}
									</p>
								)}
							</div>
						</div>
					</Card>

					{/* ── General Settings ──────────────────────────────── */}
					<Card padding={false}>
						<SectionHeader
							title={__('General Settings', 'thinkrank')}
							description={__(
								'Core options that apply to all generated sitemaps.',
								'thinkrank'
							)}
						/>
						<Container
							direction="column"
							gap={6}
							className="tr-px-6 tr-py-6 tr-divide-y tr-divide-line-2"
						>
							<FormField
								id="tr-sm-links-per"
								label={__('Links Per Sitemap', 'thinkrank')}
								description={__(
									'Max links per sitemap page. Google recommends max 50,000 URLs',
									'thinkrank'
								)}
								disabled={!settings.enabled}
							>
								<Input
									id="tr-sm-links-per"
									type="number"
									value={settings.links_per_sitemap || 1000}
									onChange={(e) =>
										handleSettingChange(
											'links_per_sitemap',
											parseInt(e.target.value)
										)
									}
									min={100}
									max={50000}
									disabled={!settings.enabled}
								/>
							</FormField>
							<div className="tr-pt-6">
								<Toggle
									id="include-images"
									label={__(
										'Images in Sitemaps',
										'thinkrank'
									)}
									description={__(
										'Include references to images from post content. Helps search engines index important images',
										'thinkrank'
									)}
									checked={!!settings.include_images}
									onChange={(value) =>
										handleSettingChange(
											'include_images',
											value
										)
									}
									disabled={!settings.enabled}
								/>
							</div>
							<div className="tr-pt-6">
								<Toggle
									id="include-featured-images"
									label={__(
										'Include Featured Images',
										'thinkrank'
									)}
									description={__(
										'Include the featured image even if it does not appear directly in post content',
										'thinkrank'
									)}
									checked={!!settings.include_featured_images}
									onChange={(value) =>
										handleSettingChange(
											'include_featured_images',
											value
										)
									}
									disabled={
										!settings.enabled ||
										!settings.include_images
									}
								/>
							</div>
							<div className="tr-pt-6">
								<Toggle
									id="auto-generate"
									label={__(
										'Auto-Generate Sitemaps',
										'thinkrank'
									)}
									description={__(
										'Automatically regenerate sitemaps when content is published, updated, or deleted',
										'thinkrank'
									)}
									checked={!!settings.auto_generate}
									onChange={(value) =>
										handleSettingChange(
											'auto_generate',
											value
										)
									}
									disabled={!settings.enabled}
								/>
							</div>
							<div className="tr-pt-6">
								<Toggle
									id="ping-search-engines"
									label={__(
										'Ping Search Engines',
										'thinkrank'
									)}
									description={__(
										'Automatically notify Google and Bing when sitemaps are updated',
										'thinkrank'
									)}
									checked={!!settings.ping_search_engines}
									onChange={(value) =>
										handleSettingChange(
											'ping_search_engines',
											value
										)
									}
									disabled={!settings.enabled}
								/>
							</div>
							<div className="tr-pt-6">
								<Toggle
									id="local-sitemap-enabled"
									label={__(
										'Publish Local Sitemap',
										'thinkrank'
									)}
									description={__(
										'Publish local-sitemap.xml for the business set in Site Identity. Turning it off keeps your business details and LocalBusiness schema',
										'thinkrank'
									)}
									// A site saved before this setting existed
									// has no value, and that means on (#1821).
									checked={
										settings.local_sitemap_enabled ===
											undefined ||
										!!settings.local_sitemap_enabled
									}
									onChange={(value) =>
										handleSettingChange(
											'local_sitemap_enabled',
											value
										)
									}
									disabled={!settings.enabled}
								/>
							</div>
						</Container>
					</Card>

					{/* ── Content Filtering ─────────────────────────────── */}
					<AdvancedOnly label={__('Content filtering', 'thinkrank')}>
						<Card padding={false}>
							<SectionHeader
								title={__('Content Filtering', 'thinkrank')}
								description={__(
									'Leave specific content out of your sitemaps.',
									'thinkrank'
								)}
							/>
							<div className="tr-flex tr-flex-col tr-divide-y tr-divide-line-2 tr-px-6">
								<ExcludeIdsField
									id="tr-sm-exclude-posts"
									type="post"
									label={__('Exclude Posts', 'thinkrank')}
									description={__(
										'Posts, pages and other content to leave out of every sitemap. Search by title to add one.',
										'thinkrank'
									)}
									value={settings.exclude_posts || ''}
									onChange={(next) =>
										handleSettingChange(
											'exclude_posts',
											next
										)
									}
									disabled={!settings.enabled}
								/>
								<ExcludeIdsField
									id="tr-sm-exclude-terms"
									type="term"
									label={__('Exclude Terms', 'thinkrank')}
									description={__(
										'Categories, tags and other terms to leave out. Applies to every taxonomy.',
										'thinkrank'
									)}
									value={settings.exclude_terms || ''}
									onChange={(next) =>
										handleSettingChange(
											'exclude_terms',
											next
										)
									}
									disabled={!settings.enabled}
								/>
								<SettingRow
									htmlFor="exclude-password-protected"
									title={__(
										'Exclude Password Protected Posts',
										'thinkrank'
									)}
									description={__(
										'When enabled, password-protected posts will be excluded from sitemaps',
										'thinkrank'
									)}
									control={
										<Toggle
											id="exclude-password-protected"
											checked={
												!!settings.exclude_password_protected
											}
											onChange={(value) =>
												handleSettingChange(
													'exclude_password_protected',
													value
												)
											}
											disabled={!settings.enabled}
										/>
									}
								/>

								{/* What the generator lists and leaves out,
								    whatever the switches above say. */}
								<div className="tr-py-5">
									<div className="tr-rounded-lg tr-border tr-border-secondary tr-bg-brand-bg/30 tr-p-4">
										<p className="tr-m-0 tr-mb-3 tr-text-sm tr-font-semibold tr-text-primary">
											{__(
												'What Gets Included',
												'thinkrank'
											)}
										</p>
										<ul className="tr-m-0 tr-grid tr-list-none tr-grid-cols-1 tr-gap-2 tr-p-0 md:tr-grid-cols-2">
											{[
												{
													included: true,
													text: __(
														'Published, publicly viewable content of the enabled post types and taxonomies',
														'thinkrank'
													),
												},
												{
													included: false,
													text: __(
														'Excludes items set to noindex or excluded from search',
														'thinkrank'
													),
												},
												{
													included:
														!settings.exclude_password_protected,
													text: __(
														'Password-protected content unless it is excluded above',
														'thinkrank'
													),
												},
												{
													included: false,
													text: __(
														'Never private, draft or scheduled content, which crawlers cannot open',
														'thinkrank'
													),
												},
											].map((item, i) => (
												<li
													key={i}
													className="tr-m-0 tr-flex tr-items-start tr-gap-2 tr-text-xs tr-text-secondary"
												>
													<svg
														role="img"
														aria-label={
															item.included
																? __(
																		'Included',
																		'thinkrank'
																	)
																: __(
																		'Left out',
																		'thinkrank'
																	)
														}
														viewBox="0 0 16 16"
														className={`tr-mt-px tr-h-4 tr-w-4 tr-shrink-0 tr-rounded-full tr-p-0.5 tr-text-white ${
															item.included
																? 'tr-bg-success'
																: 'tr-bg-danger'
														}`}
														fill="none"
														stroke="currentColor"
														strokeWidth="2.5"
														strokeLinecap="round"
														strokeLinejoin="round"
													>
														{item.included ? (
															<path d="M3.5 8.5l3 3 6-7" />
														) : (
															<path d="M4.5 4.5l7 7m0-7l-7 7" />
														)}
													</svg>
													{item.text}
												</li>
											))}
										</ul>
									</div>
								</div>
							</div>
						</Card>
					</AdvancedOnly>

					{/* ── Health & Validation ───────────────────────────── */}
					<Card padding={false}>
						<SectionHeader
							title={__('Health & Validation', 'thinkrank')}
							description={__(
								'Check the status of your generated sitemaps',
								'thinkrank'
							)}
						/>
						<div className="tr-p-5 tr-flex tr-flex-col tr-gap-3">
							{settings.sitemap_urls?.map((sitemap, index) => (
								<div
									key={index}
									className="tr-border tr-border-secondary tr-rounded-lg tr-p-4 tr-flex tr-items-start tr-justify-between tr-gap-3"
								>
									<div className="tr-flex-1 tr-min-w-0">
										<code className="tr-text-xs tr-font-medium tr-text-secondary tr-bg-white tr-px-2 tr-py-0.5 tr-rounded">
											{sitemap.url}
										</code>
										<div className="tr-flex tr-items-center tr-gap-2 tr-mt-2 tr-flex-wrap">
											<span
												className={`tr-inline-flex tr-items-center tr-text-xs tr-font-medium tr-px-2 tr-py-0.5 tr-rounded-full tr-border ${statusStyle(sitemap.status)}`}
											>
												{statusLabel(sitemap.status)}
											</span>
											{sitemap.last_checked && (
												<span className="tr-text-xs tr-text-tertiary">
													{__(
														'Checked:',
														'thinkrank'
													)}{' '}
													{new Date(
														sitemap.last_checked
													).toLocaleString()}
													{sitemap.response_code && (
														<span className="tr-ml-1 tr-font-medium">
															(
															{
																sitemap.response_code
															}
															)
														</span>
													)}
												</span>
											)}
										</div>
									</div>
									<Button
										variant="secondary"
										size="sm"
										onClick={() =>
											validateSingleSitemap(ctx, index)
										}
										loading={validatingIndex === index}
										disabled={!settings.enabled}
									>
										{validatingIndex === index
											? __('Checking…', 'thinkrank')
											: __('Check', 'thinkrank')}
									</Button>
								</div>
							))}

							{/* Bulk actions */}
							<div className="tr-border tr-border-secondary tr-rounded-lg tr-p-4">
								<p className="tr-text-xs tr-font-semibold tr-text-tertiary tr-uppercase tr-tracking-wide tr-m-0 tr-mb-3">
									{__('Bulk Actions', 'thinkrank')}
								</p>
								<div className="tr-flex tr-gap-2 tr-flex-wrap">
									<Button
										variant="primary"
										size="sm"
										onClick={() => validateAllSitemaps(ctx)}
										loading={isValidatingAll}
										disabled={!settings.enabled}
									>
										<IconRefresh />{' '}
										{isValidatingAll
											? __('Validating…', 'thinkrank')
											: __(
													'Validate All Sitemaps',
													'thinkrank'
												)}
									</Button>
									<Button
										variant="secondary"
										size="sm"
										onClick={() => pingSearchEngines(ctx)}
										loading={isPinging}
										disabled={!settings.enabled}
									>
										<IconShare />{' '}
										{isPinging
											? __('Pinging…', 'thinkrank')
											: __(
													'Ping Search Engines',
													'thinkrank'
												)}
									</Button>
								</div>
							</div>
						</div>
					</Card>

					{/* ── Advanced Options ──────────────────────────────── */}
					<AdvancedOnly
						label={__('Sitemap styling and filenames', 'thinkrank')}
					>
						<Card padding={false}>
							<SectionHeader
								title={__('Advanced Options', 'thinkrank')}
								description={__(
									'How the sitemap looks in a browser, and how its files are named.',
									'thinkrank'
								)}
							/>
							<div className="tr-flex tr-flex-col tr-divide-y tr-divide-line-2 tr-px-6">
								<SettingRow
									htmlFor="enable-styling"
									title={__(
										'Enable Sitemap Styling',
										'thinkrank'
									)}
									description={__(
										'Publish a styled, readable page for each sitemap. The XML that search engines read stays the same.',
										'thinkrank'
									)}
									control={
										<Toggle
											id="enable-styling"
											checked={!!settings.enable_styling}
											onChange={(value) =>
												persistSetting(
													{ enable_styling: value },
													value
														? __(
																'Sitemap styling is on.',
																'thinkrank'
															)
														: __(
																'Sitemap styling is off.',
																'thinkrank'
															)
												)
											}
											disabled={
												!settings.enabled ||
												isTogglingFeature
											}
										/>
									}
								/>

								{/*
								 * Branding. Hidden while styling is off, because
								 * without a stylesheet there is nothing for any of
								 * it to paint.
								 */}
								{!!settings.enable_styling && (
									<div className="tr-grid tr-grid-cols-1 tr-gap-6 tr-py-5 lg:tr-grid-cols-2">
										<div className="tr-flex tr-flex-col tr-gap-5">
											<Toggle
												id="styling-logo"
												label={__(
													'Show Logo On Sitemap',
													'thinkrank'
												)}
												description={__(
													'Place a logo above the sitemap heading. Leave the image empty to use your site icon.',
													'thinkrank'
												)}
												checked={
													!!settings.styling_logo
												}
												onChange={(value) =>
													persistSetting(
														{ styling_logo: value },
														value
															? __(
																	'Sitemap logo is on.',
																	'thinkrank'
																)
															: __(
																	'Sitemap logo is off.',
																	'thinkrank'
																)
													)
												}
												disabled={
													!settings.enabled ||
													isTogglingFeature
												}
											/>

											{!!settings.styling_logo && (
												<MediaPicker
													label={__(
														'Sitemap Logo',
														'thinkrank'
													)}
													value={
														settings.styling_logo_url ||
														''
													}
													onChange={(value) =>
														handleSettingChange(
															'styling_logo_url',
															value || ''
														)
													}
													help={__(
														'Shown at up to 64px tall. Empty falls back to your site icon.',
														'thinkrank'
													)}
													allowedTypes={['image']}
												/>
											)}

											<div className="tr-grid tr-grid-cols-1 tr-gap-4">
												<ColorPicker
													id="tr-sm-color-main"
													label={__(
														'Main Color',
														'thinkrank'
													)}
													description={__(
														'Header, table heading and links.',
														'thinkrank'
													)}
													value={
														settings.styling_color_main ||
														''
													}
													fallback="#667eea"
													onChange={(value) =>
														handleSettingChange(
															'styling_color_main',
															value
														)
													}
													disabled={!settings.enabled}
												/>

												<ColorPicker
													id="tr-sm-color-accent"
													label={__(
														'Accent Color',
														'thinkrank'
													)}
													description={__(
														'Second half of the header gradient.',
														'thinkrank'
													)}
													value={
														settings.styling_color_accent ||
														''
													}
													fallback="#764ba2"
													onChange={(value) =>
														handleSettingChange(
															'styling_color_accent',
															value
														)
													}
													disabled={!settings.enabled}
												/>
											</div>

											<p className="tr-m-0 tr-text-xs tr-text-tertiary">
												{__(
													'Leave a colour empty to keep the default.',
													'thinkrank'
												)}
											</p>
										</div>

										<SitemapStylePreview
											main={settings.styling_color_main}
											accent={
												settings.styling_color_accent
											}
											showLogo={!!settings.styling_logo}
											logoUrl={settings.styling_logo_url}
											host={homeUrl
												.replace(/^https?:\/\//, '')
												.replace(/\/+$/, '')}
										/>
									</div>
								)}

								<div className="tr-flex tr-flex-col tr-gap-3 tr-py-5">
									<div>
										<label
											htmlFor="tr-sm-url-pattern"
											className="tr-text-sm tr-font-medium tr-text-primary"
										>
											{__(
												'Custom Sitemap Filename Pattern',
												'thinkrank'
											)}
										</label>
										<p className="tr-m-0 tr-mt-1 tr-text-xs tr-text-tertiary">
											{__(
												'{type} becomes the content type in each file name. Applies to the Segmented, E-commerce and Complete templates.',
												'thinkrank'
											)}
										</p>
									</div>
									<div className="tr-max-w-md">
										<Input
											id="tr-sm-url-pattern"
											label={__(
												'Custom Sitemap Filename Pattern',
												'thinkrank'
											)}
											hideLabelFromVision
											value={typedPattern}
											onChange={(e) =>
												handleSettingChange(
													'custom_url_pattern',
													e.target.value.replace(
														/^\/+/,
														''
													)
												)
											}
											placeholder="sitemap-{type}.xml"
											disabled={!settings.enabled}
										/>
									</div>
									{!patternMissingType ? (
										<p
											data-pattern-example
											className="tr-m-0 tr-flex tr-flex-wrap tr-items-center tr-gap-2 tr-text-xs tr-text-tertiary"
										>
											{__('Gives', 'thinkrank')}
											{['posts', 'pages', 'product'].map(
												(type) => (
													<code
														key={type}
														className="tr-rounded tr-border tr-border-secondary tr-bg-white tr-px-2 tr-py-0.5 tr-font-mono tr-text-xs tr-text-primary"
													>
														{`/${urlPattern.replace(
															/\{type\}/g,
															type
														)}`}
													</code>
												)
											)}
										</p>
									) : (
										<p className="tr-m-0 tr-text-xs tr-font-medium tr-text-warning">
											{__(
												'Add {type} to the pattern. Without it every sitemap gets the same file name.',
												'thinkrank'
											)}
										</p>
									)}
								</div>
							</div>
						</Card>
					</AdvancedOnly>

					{/* Save button */}
					<div className="tr-flex tr-justify-end">
						<Button
							variant="primary"
							onClick={() => saveSettings(ctx)}
							loading={isSaving}
							disabled={
								!hasChanges || isSaving || patternMissingType
							}
						>
							{isSaving
								? __('Saving…', 'thinkrank')
								: __('Save Settings', 'thinkrank')}
						</Button>
					</div>
				</Container>
			</SettingsCard>
		</div>
	);
};

export default SitemapGeneration;
