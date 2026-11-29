/**
 * Global Robot Meta Component
 *
 * Settings for the site-wide default robots meta tag. A post, a term or a
 * content type can override every value here.
 *
 * @package
 * @since 1.0.0
 */

import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Alert, Card, SkeletonCard, Toggle } from '../../ui';
import SectionHeader from '../../common/SectionHeader';
import useAutosaveSettings from '../../../hooks/useAutosaveSettings';
import logger from '../../../../shared/utils/logger';

/**
 * The directives shown below the index switch, in display order.
 *
 * Index / noindex is not in this list: it is one decision with two flags and
 * gets its own switch (see handleIndexChange).
 *
 * Every switch saves as soon as it is flipped (useAutosaveSettings).
 */
const DIRECTIVES = [
	{
		key: 'nofollow',
		label: __('No Follow', 'thinkrank'),
		description: __(
			'Ask search engines not to follow the links on your pages, so those links pass no ranking signal.',
			'thinkrank'
		),
	},
	{
		key: 'noimageindex',
		label: __('No Image Index', 'thinkrank'),
		description: __(
			'Keep the images on your pages out of image search results.',
			'thinkrank'
		),
	},
	{
		key: 'noarchive',
		label: __('No Archive', 'thinkrank'),
		description: __(
			'Ask search engines not to keep a cached copy of your pages. Google no longer shows cached pages, so this mostly affects other search engines.',
			'thinkrank'
		),
	},
	{
		key: 'nosnippet',
		label: __('No Snippet', 'thinkrank'),
		description: __(
			'Hide the text preview under your links in search results. This usually lowers clicks and stops Google quoting your pages in AI Overviews.',
			'thinkrank'
		),
	},
];

/**
 * Global Robot Meta Component
 */
const GlobalRobotMeta = () => {
	const [isLoading, setIsLoading] = useState(true);
	const [notice, setNotice] = useState(null);

	const [robotsMeta, setRobotsMeta] = useState({
		index: true,
		noindex: false,
		nofollow: false,
		noarchive: false,
		noimageindex: false,
		nosnippet: false,
	});

	useEffect(() => {
		loadSettings();
	}, []);

	const loadSettings = async () => {
		setIsLoading(true);
		try {
			const response = await apiFetch({
				path: '/thinkrank/v1/global-robot-meta/settings',
				method: 'GET',
			});

			if (response && response.settings) {
				setRobotsMeta((prev) => ({
					...prev,
					...response.settings,
				}));
			}
		} catch (error) {
			logger.error('Failed to load global robot meta settings:', error);
			setNotice({
				status: 'error',
				message: __(
					'Failed to load settings. Using defaults.',
					'thinkrank'
				),
			});
		} finally {
			setIsLoading(false);
		}
	};

	const { update, isSaving } = useAutosaveSettings({
		settings: robotsMeta,
		setSettings: setRobotsMeta,
		// The endpoint answers with the stored settings, including keys this
		// card does not show (the date and author archive flags), so the
		// whole object comes back and replaces local state.
		save: async (next) => {
			const response = await apiFetch({
				path: '/thinkrank/v1/global-robot-meta/settings',
				method: 'POST',
				data: { settings: next },
			});
			return response?.settings;
		},
		errorText: __(
			'Couldn’t save the Global Robots Meta setting. Please try again.',
			'thinkrank'
		),
		logLabel: 'Global Robots Meta',
	});

	const handleChange = (key, label, value) => {
		update(
			{ [key]: value },
			value
				? sprintf(
						/* translators: %s: robots directive name, e.g. "No Follow". */
						__('%s is on.', 'thinkrank'),
						label
					)
				: sprintf(
						/* translators: %s: robots directive name, e.g. "No Follow". */
						__('%s is off.', 'thinkrank'),
						label
					)
		);
	};

	// index and noindex are two views of one decision, so both flags are
	// always written together. Clearing only one of them left
	// {index:false, noindex:false}, which the emitter reads as "indexable",
	// so switching Index off did nothing at all (#559).
	const handleIndexChange = (value) => {
		update(
			{ index: value, noindex: !value },
			value
				? __(
						'Index is on. Search engines can show your pages.',
						'thinkrank'
					)
				: __(
						'Index is off. Your pages are now set to noindex.',
						'thinkrank'
					)
		);
	};

	if (isLoading) {
		return (
			<div className="thinkrank-global-robot-meta">
				<SkeletonCard
					lines={4}
					label={__('Loading settings…', 'thinkrank')}
				/>
			</div>
		);
	}

	const isIndexable = !robotsMeta.noindex && robotsMeta.index !== false;

	return (
		<div className="thinkrank-global-robot-meta">
			<Card padding={false}>
				<SectionHeader
					title={__('Global Robots Meta', 'thinkrank')}
					description={__(
						'The default robots meta tag for every page on your site. A post, a term or a content type can override it with its own setting.',
						'thinkrank'
					)}
				/>

				<div className="tr-px-6 tr-py-5 tr-flex tr-flex-col tr-gap-5">
					{notice && (
						<Alert
							variant={notice.status}
							onDismiss={() => setNotice(null)}
						>
							{notice.message}
						</Alert>
					)}

					<Toggle
						label={__('Index', 'thinkrank')}
						description={__(
							'Let search engines show your pages in their results. Switching this off adds noindex to every page that has no setting of its own.',
							'thinkrank'
						)}
						checked={isIndexable}
						onChange={handleIndexChange}
						disabled={isSaving}
					/>

					{!isIndexable && (
						<Alert
							variant="warning"
							title={__(
								'Your site is hidden from search engines',
								'thinkrank'
							)}
						>
							{__(
								'Every page without its own robots setting will be marked noindex and drop out of search results. Switch Index back on unless this is a staging or private site.',
								'thinkrank'
							)}
						</Alert>
					)}

					<hr className="tr-border-secondary tr-m-0" />

					{DIRECTIVES.map(({ key, label, description }) => (
						<Toggle
							key={key}
							label={label}
							description={description}
							checked={!!robotsMeta[key]}
							onChange={(value) =>
								handleChange(key, label, value)
							}
							disabled={isSaving}
						/>
					))}
				</div>
			</Card>
		</div>
	);
};

export default GlobalRobotMeta;
