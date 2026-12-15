/**
 * Index and No Index are one choice stored as two booleans.
 *
 * @package
 * @since 2.26.2
 */

/**
 * Robots flags the robots checkboxes start from.
 */
export const DEFAULT_ROBOTS = {
	index: true,
	noindex: false,
	nofollow: false,
	noarchive: false,
	noimageindex: false,
	nosnippet: false,
};

/**
 * Robots flags as the robots checkboxes show them.
 *
 * A stored override often holds only `noindex`, and the default `index: true`
 * must not sit beside it. Noindex wins, as on the front end, so only one of
 * Index and No Index is ever shown ticked, and the flags submitted after any
 * other change are not both true (#1820).
 *
 * @param {Object} robots Stored or edited robots flags.
 * @return {Object} Every flag, with `index` false whenever `noindex` is on.
 */
export const normalizeRobots = (robots) => {
	const merged = { ...DEFAULT_ROBOTS, ...(robots || {}) };
	if (merged.noindex) {
		merged.index = false;
	}
	return merged;
};

/**
 * Whether stored flags tick both Index and No Index.
 *
 * @param {Object} robots Stored robots flags.
 * @return {boolean} True when both `index` and `noindex` are on.
 */
export const hasIndexConflict = (robots) =>
	!!robots && !!robots.index && !!robots.noindex;

/**
 * Stored flags with a saved Index / No Index conflict settled as No Index.
 *
 * The same object comes back when there is nothing to settle, so callers can
 * tell by identity whether anything changed. The editor saves through this so
 * its own state, and the conflict warning drawn from it, match what the
 * server stores (#1820).
 *
 * @param {Object} robots Stored or edited robots flags.
 * @return {Object} The flags, with `index` false if both were on.
 */
export const resolveIndexConflict = (robots) =>
	hasIndexConflict(robots) ? { ...robots, index: false } : robots;
