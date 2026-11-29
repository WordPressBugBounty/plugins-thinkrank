/**
 * Read-only robots.txt view.
 *
 * Shows a robots.txt body the way a crawler reads it: one directive per
 * line, numbered, with the directive names coloured so Disallow and Allow
 * rules stand apart. Used by the Currently Served card (#1735).
 *
 * @package
 * @since 2.24.0
 */

import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import classnames from 'classnames';
import { Button } from '../../ui';

/**
 * Lines shown before the view folds.
 */
const FOLDED_LINES = 14;

/**
 * Directive name (lower case) → colour class.
 */
const DIRECTIVE_CLASSES = {
	'user-agent': 'tr-font-semibold tr-text-primary',
	disallow: 'tr-text-danger',
	allow: 'tr-text-success',
	sitemap: 'tr-text-brand',
	'crawl-delay': 'tr-text-warning',
	host: 'tr-text-warning',
};

/**
 * Count what a robots.txt body says.
 *
 * A group is a run of User-agent lines followed by rules, the way crawlers
 * read the file: consecutive User-agent lines share one group.
 *
 * @param {string} content robots.txt body.
 * @return {{groups: number, disallow: number, allow: number, sitemaps: number}} Counts.
 */
export function summarizeRobots(content) {
	const counts = { groups: 0, disallow: 0, allow: 0, sitemaps: 0 };
	let inAgentRun = false;

	(content || '').split('\n').forEach((raw) => {
		const line = raw.replace(/#.*/, '').trim();
		const match = line.match(/^([A-Za-z-]+)\s*:/);
		if (!match) {
			return;
		}
		const directive = match[1].toLowerCase();

		if (directive === 'user-agent') {
			if (!inAgentRun) {
				counts.groups++;
			}
			inAgentRun = true;
			return;
		}

		inAgentRun = false;
		if (directive === 'disallow') {
			counts.disallow++;
		} else if (directive === 'allow') {
			counts.allow++;
		} else if (directive === 'sitemap') {
			counts.sitemaps++;
		}
	});

	return counts;
}

/**
 * One line, with its directive name coloured.
 *
 * @param {Object} props      Props.
 * @param {string} props.line Raw line.
 * @return {JSX.Element} The line.
 */
function RobotsLine({ line }) {
	if (/^\s*#/.test(line)) {
		return <span className="tr-italic tr-text-tertiary">{line}</span>;
	}

	const match = line.match(/^(\s*)([A-Za-z-]+)(\s*:)(.*)$/);
	if (!match) {
		return <span className="tr-text-secondary">{line || ' '}</span>;
	}

	const [, lead, name, colon, rest] = match;
	return (
		<>
			{lead}
			<span
				className={
					DIRECTIVE_CLASSES[name.toLowerCase()] || 'tr-text-secondary'
				}
			>
				{name}
			</span>
			<span className="tr-text-tertiary">{colon}</span>
			<span className="tr-text-primary">{rest}</span>
		</>
	);
}

/**
 * Read-only robots.txt view.
 *
 * @param {Object} props         Props.
 * @param {string} props.content robots.txt body.
 * @return {JSX.Element} The view.
 */
export default function RobotsTxtView({ content }) {
	const [expanded, setExpanded] = useState(false);
	const lines = (content || '').replace(/\n$/, '').split('\n');
	const foldable = lines.length > FOLDED_LINES;
	const shown = foldable && !expanded ? lines.slice(0, FOLDED_LINES) : lines;

	return (
		<div className="tr-overflow-hidden tr-rounded-lg tr-border tr-border-secondary tr-bg-white">
			<ol
				className="tr-m-0 tr-list-none tr-overflow-x-auto tr-p-0 tr-py-2 tr-font-mono tr-text-xs tr-leading-6"
				aria-label={__('Served robots.txt', 'thinkrank')}
			>
				{shown.map((line, index) => (
					<li
						key={index}
						className="tr-m-0 tr-flex tr-whitespace-pre"
					>
						<span
							aria-hidden="true"
							className="tr-w-12 tr-shrink-0 tr-select-none tr-pr-3 tr-text-right tr-text-tertiary"
						>
							{index + 1}
						</span>
						<span className="tr-pr-4">
							<RobotsLine line={line} />
						</span>
					</li>
				))}
			</ol>
			{foldable && (
				<div
					className={classnames(
						'tr-flex tr-justify-center tr-border-t tr-border-secondary tr-py-1'
					)}
				>
					<Button
						variant="ghost"
						size="sm"
						onClick={() => setExpanded(!expanded)}
						aria-expanded={expanded}
					>
						{expanded
							? __('Collapse', 'thinkrank')
							: __('Show all lines', 'thinkrank')}
					</Button>
				</div>
			)}
		</div>
	);
}
