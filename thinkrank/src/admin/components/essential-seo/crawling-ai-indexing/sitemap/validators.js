/**
 * Sitemap Input Validators
 *
 * Pure validation functions for sitemap settings inputs.
 * Extracted for testability and reuse.
 *
 * @package
 * @since 1.0.0 (refactored 1.11.0)
 */

import { __ } from '@wordpress/i18n';

export const DEFAULT_URL_PATTERN = 'sitemap-{type}.xml';

/**
 * Route input validation to type-specific validators
 * @param key
 * @param value
 */
export const validateInput = (key, value) => {
	switch (key) {
		case 'exclude_posts':
		case 'exclude_terms':
			return validateExcludeList(value);
		case 'custom_url_pattern':
			return validateUrlPattern(value);
		case 'links_per_sitemap':
			return validateLinksPerSitemap(value);
		default:
			return value;
	}
};

/**
 * Validate exclude lists (posts/terms)
 * @param value
 */
export const validateExcludeList = (value) => {
	if (!value || typeof value !== 'string') return '';

	if (value.length > 1000) {
		throw new Error(
			__('Exclude list too long (max 1000 characters)', 'thinkrank')
		);
	}

	if (!/^[\d,\s]*$/.test(value)) {
		throw new Error(
			__('Exclude list must contain only numbers and commas', 'thinkrank')
		);
	}

	const items = value.split(',').filter((item) => item.trim());
	if (items.length > 100) {
		throw new Error(__('Too many items to exclude (max 100)', 'thinkrank'));
	}

	return value.trim();
};

/**
 * Validate URL pattern
 * @param value
 */
export const validateUrlPattern = (value) => {
	// Empty is allowed while typing: the field shows its placeholder and the
	// server stores the default for it.
	if (!value || typeof value !== 'string') return '';

	const cleaned = value.replace(/<[^>]*>/g, '');

	if (cleaned.length > 100) {
		throw new Error(
			__('URL pattern too long (max 100 characters)', 'thinkrank')
		);
	}

	// `\\` here also added a literal backslash to the allowed set; use a plain
	// dot (literal inside a character class) instead.
	if (!/^[a-zA-Z0-9\-_{}.]+$/.test(cleaned)) {
		throw new Error(
			__(
				'URL pattern contains invalid characters. Only letters, numbers, hyphens, underscores, dots, and {type} are allowed',
				'thinkrank'
			)
		);
	}

	// A missing {type} and a missing .xml are not refused here. This runs on
	// every keystroke, so refusing a half-typed value kept it out of the
	// field, and appending .xml put one after every character typed. The
	// field warns about {type} and Save waits for it, and the stored value
	// gets its .xml from effectiveUrlPattern() and from the server.
	return cleaned;
};

/**
 * The filename pattern the sitemaps are built from: the default when the
 * field is empty, with no leading slash and always ending in .xml, as the
 * server stores it.
 *
 * @param {string} value Pattern as typed.
 * @return {string} Pattern used for file names.
 */
export const effectiveUrlPattern = (value) => {
	const pattern =
		String(value || '').replace(/^\/+/, '') || DEFAULT_URL_PATTERN;
	return pattern.endsWith('.xml') ? pattern : pattern + '.xml';
};

/**
 * Whether a typed pattern lacks {type}, so every sitemap would get the same
 * file name. An empty field is not missing it: it falls back to the default.
 *
 * @param {string} value Pattern as typed.
 * @return {boolean} True when {type} is missing.
 */
export const urlPatternMissingType = (value) =>
	'' !== String(value || '').replace(/^\/+/, '') &&
	!String(value).includes('{type}');

/**
 * Validate links per sitemap
 * @param value
 */
export const validateLinksPerSitemap = (value) => {
	const num = parseInt(value, 10);

	if (isNaN(num) || num < 1) {
		throw new Error(
			__('Links per sitemap must be at least 1', 'thinkrank')
		);
	}

	if (num > 50000) {
		throw new Error(
			__('Links per sitemap cannot exceed 50,000', 'thinkrank')
		);
	}

	return num;
};

/**
 * Validate sitemap URL
 * @param value
 */
export const validateSitemapUrl = (value) => {
	if (!value || typeof value !== 'string') {
		throw new Error(__('Sitemap URL cannot be empty', 'thinkrank'));
	}

	const url = value.trim();

	if (url.length > 200) {
		throw new Error(
			__('Sitemap URL too long (max 200 characters)', 'thinkrank')
		);
	}

	const normalizedUrl = url.startsWith('/') ? url : '/' + url;

	// NOTE: `\\` in a JS regex literal is a LITERAL backslash. The previous
	// pattern (`[...\\.]+\\.xml$`) was double-escaped during the port from the
	// PHP validator, so it required a literal backslash before "xml" and
	// therefore rejected every real path (e.g. "/sitemap.xml"). It also
	// (unintentionally) allowed backslashes inside the path.
	if (!/^\/[a-zA-Z0-9\-_/.]+\.xml$/.test(normalizedUrl)) {
		throw new Error(
			__(
				'Invalid sitemap URL format. Must be a valid path ending with .xml',
				'thinkrank'
			)
		);
	}

	if (normalizedUrl.includes('..')) {
		throw new Error(
			__('Directory traversal not allowed in sitemap URL', 'thinkrank')
		);
	}

	return normalizedUrl.replace(/\/+/g, '/');
};
