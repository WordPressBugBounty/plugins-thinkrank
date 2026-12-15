/**
 * SEO Goals: where a goal is fixed, as a URL and as an SPA navigation.
 *
 * @package
 * @since 2.22.0
 */

import { getPageUrl, navigate, isPlainLeftClick } from '../../utils/router';

/**
 * Page id and query params for a goal's link.
 *
 * @param {Object} link Goal link: { section, item }, { page, tab } or { screen }.
 * @return {{page: string, params: Object}} Route.
 */
export const goalRoute = (link = {}) => {
	if (link.page) {
		return {
			page: link.page,
			params: link.tab ? { tab: link.tab } : {},
		};
	}
	return {
		page: 'essential-seo',
		params: {
			...(link.params || {}),
			nav_section: link.section,
			...(link.item ? { nav_item: link.item } : {}),
		},
	};
};

/**
 * Event a goal link dispatches when it moves within Essential SEO, so a tab
 * that is already open can apply the link's params (#1804).
 */
export const GOAL_NAVIGATE_EVENT = 'thinkrank:goal-navigate';

/**
 * Where a tab marks the part a goal link should bring into view.
 *
 * @param {string} item Nav item id.
 * @return {string} CSS selector.
 */
export const goalTargetSelector = (item) =>
	`[data-goal-target="${String(item).replace(/[^a-z0-9_-]/gi, '')}"]`;

/**
 * Bring a tab's goal target into view once it has rendered. The tab may
 * still be switching or loading, so look for a moment before falling back
 * to the top of the page.
 *
 * @param {string} item Nav item id.
 */
const scrollToGoalTarget = (item) => {
	const selector = goalTargetSelector(item);
	let tries = 0;
	const look = () => {
		const target = item ? document.querySelector(selector) : null;
		if (target) {
			target.scrollIntoView({ behavior: 'smooth', block: 'start' });
			return;
		}
		tries += 1;
		if (tries < 20) {
			window.setTimeout(look, 100);
			return;
		}
		window.scrollTo({ top: 0, behavior: 'smooth' });
	};
	look();
};

/**
 * Put a link's params on the current URL, where the destination tab reads
 * them, without adding a history entry.
 *
 * @param {Object} params Link params.
 */
const writeParamsToUrl = (params = {}) => {
	try {
		const url = new URL(window.location.href);
		Object.entries(params).forEach(([key, value]) => {
			url.searchParams.set(key, String(value));
		});
		window.history.replaceState(window.history.state, '', url.toString());
	} catch (e) {
		// A URL API failure must not stop the navigation.
	}
};

/**
 * The link's URL, for the anchor's href (new tab, copy link).
 *
 * @param {Object} link Goal link.
 * @return {string} URL.
 */
export const goalHref = (link) => {
	// A WordPress core settings screen, beside admin.php.
	if (link?.screen) {
		return window.location.pathname.replace(/[^/]*$/, link.screen);
	}
	const { page, params } = goalRoute(link);
	return getPageUrl(page, params) || '#';
};

/**
 * Follow a goal's link inside the SPA. Within Essential SEO the page's own
 * section switcher is used, since the router leaves same-page moves to the
 * page.
 *
 * @param {Event}         event      Click event.
 * @param {Object}        link       Goal link.
 * @param {Function|null} onNavigate Essential SEO's (section, item) switcher, when on that page.
 */
export const followGoal = (event, link, onNavigate = null) => {
	// Core screens are outside the SPA: let the browser follow the href.
	if (!isPlainLeftClick(event) || link?.screen) {
		return;
	}
	event.preventDefault();

	if (!link.page && onNavigate) {
		// The params go on the URL first: a tab that mounts reads them
		// there, and one that is already open hears the event.
		writeParamsToUrl(link.params);
		onNavigate(link.section, link.item);
		window.dispatchEvent(
			new CustomEvent(GOAL_NAVIGATE_EVENT, {
				detail: {
					section: link.section,
					item: link.item,
					params: link.params || {},
				},
			})
		);
		scrollToGoalTarget(link.item);
		return;
	}

	const { page, params } = goalRoute(link);
	navigate(page, params);
};
