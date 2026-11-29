/**
 * Sitemap overview: the address to submit and the state of the sitemap, at
 * the top of the XML Sitemap Management card (#1735).
 *
 * Reads only what the settings endpoint already returns (health, resolved
 * delivery mode, which children published), so it cannot drift from what the
 * rest of the screen reports.
 *
 * @package
 * @since 2.24.0
 */

import { __, _n, sprintf } from '@wordpress/i18n';
import classnames from 'classnames';
import { Button } from '../../../ui';
import notify from '../../../../utils/notify';

/**
 * "5 minutes ago" for an ISO date, in the admin's language.
 *
 * @param {string} iso   ISO 8601 date.
 * @param {number} [now] Current time in ms, for tests.
 * @return {string} Relative time, or '' when the date is missing or invalid.
 */
export function relativeTime(iso, now = Date.now()) {
	const time = iso ? new Date(iso).getTime() : NaN;
	if (Number.isNaN(time)) {
		return '';
	}

	const seconds = Math.round((time - now) / 1000);
	const steps = [
		['year', 31536000],
		['month', 2592000],
		['day', 86400],
		['hour', 3600],
		['minute', 60],
	];
	const lang =
		(typeof document !== 'undefined' && document.documentElement.lang) ||
		undefined;
	const format = new Intl.RelativeTimeFormat(lang, { numeric: 'auto' });

	for (const [unit, size] of steps) {
		if (Math.abs(seconds) >= size) {
			return format.format(Math.round(seconds / size), unit);
		}
	}

	return __('just now', 'thinkrank');
}

/**
 * The status of the sitemap, from the most urgent condition down.
 *
 * @param {Object}  args        Arguments.
 * @param {Object}  args.health Regeneration health from the server.
 * @param {boolean} args.isLive Whether the sitemap URLs answer.
 * @return {{label: string, tone: string}} Status label and tone.
 */
export function sitemapStatus({ health, isLive }) {
	if (health?.last_error) {
		return { label: __('Last update failed', 'thinkrank'), tone: 'danger' };
	}
	if (!isLive) {
		return { label: __('Not generated yet', 'thinkrank'), tone: 'warning' };
	}
	if (health?.stale || health?.pending_since) {
		return { label: __('Update pending', 'thinkrank'), tone: 'warning' };
	}
	return { label: __('Live', 'thinkrank'), tone: 'success' };
}

const TONE_CLASSES = {
	success: 'tr-bg-success',
	warning: 'tr-bg-warning',
	danger: 'tr-bg-danger',
};

/**
 * One stat tile.
 *
 * @param {Object} props        Props.
 * @param {string} props.label  What the tile measures.
 * @param {*}      props.value  The value.
 * @param {string} [props.hint] A line under the value.
 * @return {JSX.Element} The tile.
 */
const Stat = ({ label, value, hint }) => (
	<div className="tr-min-w-0 tr-rounded-lg tr-border tr-border-secondary tr-bg-white tr-px-4 tr-py-3">
		<p className="tr-m-0 tr-text-xs tr-font-medium tr-uppercase tr-tracking-wide tr-text-tertiary">
			{label}
		</p>
		<div className="tr-mt-1 tr-text-sm tr-font-semibold tr-text-primary">
			{value}
		</div>
		{hint && (
			<p className="tr-m-0 tr-mt-0.5 tr-truncate tr-text-xs tr-text-tertiary">
				{hint}
			</p>
		)}
	</div>
);

/**
 * Sitemap overview.
 *
 * @param {Object}      props                 Props.
 * @param {string}      props.mainUrl         Full URL to submit.
 * @param {boolean}     props.isIndex         Whether that URL is an index.
 * @param {boolean}     props.isLive          Whether the URLs answer.
 * @param {Object}      props.health          Regeneration health.
 * @param {string|null} props.deliveryMode    'static' | 'dynamic' | null.
 * @param {number}      props.publishedCount  Sitemaps that publish content.
 * @param {number}      props.configuredCount Sitemaps configured.
 * @return {JSX.Element} The overview.
 */
export default function SitemapOverview({
	mainUrl,
	isIndex,
	isLive,
	health,
	deliveryMode,
	publishedCount,
	configuredCount,
}) {
	const status = sitemapStatus({ health, isLive });
	const lastGenerated = relativeTime(health?.last_generated);

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText(mainUrl);
			notify.success(__('Sitemap URL copied.', 'thinkrank'));
		} catch (error) {
			notify.error(
				__(
					'Could not copy. Select the URL and copy it instead.',
					'thinkrank'
				)
			);
		}
	};

	return (
		<div className="tr-flex tr-flex-col tr-gap-3">
			<div className="tr-flex tr-flex-col tr-gap-3 tr-rounded-lg tr-border tr-border-secondary tr-bg-brand-bg/40 tr-p-4 md:tr-flex-row md:tr-items-center md:tr-justify-between">
				<div className="tr-min-w-0">
					<p className="tr-m-0 tr-text-xs tr-font-medium tr-uppercase tr-tracking-wide tr-text-tertiary">
						{isIndex
							? __('Your sitemap index', 'thinkrank')
							: __('Your sitemap', 'thinkrank')}
					</p>
					<code className="tr-mt-1 tr-block tr-truncate tr-bg-transparent tr-p-0 tr-font-mono tr-text-sm tr-font-semibold tr-text-brand">
						{mainUrl}
					</code>
					<p className="tr-m-0 tr-mt-1 tr-text-xs tr-text-tertiary">
						{__(
							'Submit this one URL in Google Search Console and Bing Webmaster Tools.',
							'thinkrank'
						)}
					</p>
				</div>
				<div className="tr-flex tr-shrink-0 tr-items-center tr-gap-2">
					<Button variant="secondary" size="sm" onClick={copy}>
						{__('Copy', 'thinkrank')}
					</Button>
					{isLive ? (
						<a
							href={mainUrl}
							target="_blank"
							rel="noopener noreferrer"
							className="tr-inline-flex tr-h-8 tr-items-center tr-gap-1 tr-rounded-md tr-border tr-border-primary tr-bg-white tr-px-3 tr-text-xs tr-font-medium tr-text-secondary tr-no-underline hover:tr-text-brand"
						>
							{__('Open', 'thinkrank')}
							<span aria-hidden="true">↗</span>
						</a>
					) : (
						<span
							className="tr-inline-flex tr-h-8 tr-cursor-not-allowed tr-items-center tr-rounded-md tr-border tr-border-secondary tr-bg-white tr-px-3 tr-text-xs tr-font-medium tr-text-tertiary"
							title={__(
								'Generate the sitemap to open it',
								'thinkrank'
							)}
						>
							{__('Open', 'thinkrank')}
						</span>
					)}
				</div>
			</div>

			<div className="tr-grid tr-grid-cols-2 tr-gap-3 lg:tr-grid-cols-4">
				<Stat
					label={__('Status', 'thinkrank')}
					value={
						<span className="tr-inline-flex tr-items-center tr-gap-2">
							<span
								aria-hidden="true"
								className={classnames(
									'tr-h-2 tr-w-2 tr-rounded-full',
									TONE_CLASSES[status.tone]
								)}
							/>
							{status.label}
						</span>
					}
				/>
				<Stat
					label={__('Sitemaps', 'thinkrank')}
					value={sprintf(
						/* translators: 1: sitemaps that publish content. 2: sitemaps configured. */
						__('%1$d of %2$d', 'thinkrank'),
						publishedCount,
						configuredCount
					)}
					hint={
						publishedCount < configuredCount
							? sprintf(
									/* translators: %d: number of sitemaps that publish nothing. */
									_n(
										'%d has nothing to list',
										'%d have nothing to list',
										configuredCount - publishedCount,
										'thinkrank'
									),
									configuredCount - publishedCount
								)
							: __('All publishing', 'thinkrank')
					}
				/>
				<Stat
					label={__('Delivery', 'thinkrank')}
					value={
						deliveryMode === 'dynamic'
							? __('Served by WordPress', 'thinkrank')
							: __('Static files', 'thinkrank')
					}
					hint={
						deliveryMode === 'dynamic'
							? __('No files written', 'thinkrank')
							: __('Written to the site root', 'thinkrank')
					}
				/>
				<Stat
					label={__('Last generated', 'thinkrank')}
					value={lastGenerated || __('Never', 'thinkrank')}
					hint={
						health?.auto_generate
							? __('Updates automatically', 'thinkrank')
							: __('Updates when you generate', 'thinkrank')
					}
				/>
			</div>
		</div>
	);
}
