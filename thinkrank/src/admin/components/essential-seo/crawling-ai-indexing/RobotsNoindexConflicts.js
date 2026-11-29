/**
 * Robots noindex conflicts
 *
 * Warns when a page is set to noindex and robots.txt also stops search
 * engines crawling it. A crawler that may not fetch the page never reads the
 * noindex, so Google can still list the URL from links, without a title or a
 * description (#1735).
 *
 * The check runs on the server against the robots.txt that is actually
 * served, so it reflects saved rules, not a draft in the editor.
 *
 * @package
 */

import { useState, useEffect, useCallback } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Alert, Button } from '../../ui';
import logger from '../../../../shared/utils/logger';

export const CONFLICTS_PATH =
	'/thinkrank/v1/site-identity/robots/noindex-conflicts';

const RobotsNoindexConflicts = () => {
	const [result, setResult] = useState(null);
	const [isChecking, setIsChecking] = useState(false);

	const check = useCallback(async () => {
		setIsChecking(true);
		try {
			const response = await apiFetch({ path: CONFLICTS_PATH });
			setResult(response?.success ? response.data : null);
		} catch (error) {
			// The warning is advisory: when the check fails, the screen shows
			// nothing rather than a false all-clear or an error of its own.
			logger.error('[Robots.txt] noindex conflict check failed:', error);
			setResult(null);
		} finally {
			setIsChecking(false);
		}
	}, []);

	useEffect(() => {
		check();
	}, [check]);

	const total = Number(result?.total) || 0;
	if (total === 0) {
		return null;
	}

	const items = Array.isArray(result.items) ? result.items : [];
	const more = total - items.length;

	return (
		<Alert
			variant="warning"
			className="tr-mb-4"
			title={sprintf(
				/* translators: %d: number of pages. */
				_n(
					'%d noindex page is blocked in robots.txt',
					'%d noindex pages are blocked in robots.txt',
					total,
					'thinkrank'
				),
				total
			)}
		>
			<p className="tr-m-0">
				{__(
					'Search engines cannot crawl these pages, so they never read the noindex tag. Google can still list a blocked page it finds through links, without a title or description. To keep a page out of search results, remove the Disallow rule that covers it and keep the noindex.',
					'thinkrank'
				)}
			</p>

			<ul className="tr-m-0 tr-mt-3 tr-p-0 tr-list-none tr-flex tr-flex-col tr-gap-1.5">
				{items.map((item) => (
					<li
						key={`${item.kind}-${item.id}-${item.url}`}
						className="tr-flex tr-flex-wrap tr-items-baseline tr-gap-x-2 tr-gap-y-0.5"
					>
						<a
							href={item.url}
							target="_blank"
							rel="noopener noreferrer"
							className="tr-font-medium tr-text-brand hover:tr-underline"
						>
							{item.title || item.url}
						</a>
						<span className="tr-text-xs">
							{sprintf(
								/* translators: 1: crawler name, e.g. Googlebot. 2: robots.txt rule value, e.g. /cart/. */
								__(
									'Blocked for %1$s by Disallow: %2$s',
									'thinkrank'
								),
								item.agent,
								item.rule
							)}
						</span>
						{item.edit_url && (
							<a
								href={item.edit_url}
								className="tr-text-xs tr-text-brand hover:tr-underline"
							>
								{__('Edit', 'thinkrank')}
							</a>
						)}
					</li>
				))}
			</ul>

			{more > 0 && (
				<p className="tr-m-0 tr-mt-2 tr-text-xs">
					{sprintf(
						/* translators: %d: number of further pages not listed. */
						_n(
							'And %d more page.',
							'And %d more pages.',
							more,
							'thinkrank'
						),
						more
					)}
				</p>
			)}

			<div className="tr-mt-3">
				<Button
					variant="secondary"
					size="sm"
					onClick={check}
					loading={isChecking}
				>
					{__('Check again', 'thinkrank')}
				</Button>
			</div>
		</Alert>
	);
};

export default RobotsNoindexConflicts;
