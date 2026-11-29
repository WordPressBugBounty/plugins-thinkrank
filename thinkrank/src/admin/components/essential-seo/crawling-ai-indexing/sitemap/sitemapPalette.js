/**
 * The sitemap stylesheet's colour rules, for the admin preview (#1735).
 *
 * A port of Sitemap_Stylesheet::palette() and its helpers
 * (includes/seo/class-sitemap-stylesheet.php), so the preview shows the text
 * colours the served sitemap will actually use. The two must agree: the
 * tests in __tests__/sitemapPalette.test.js hold values taken from the PHP.
 * Change both together.
 *
 * @package
 * @since 2.24.0
 */

export const STOCK_PALETTE = { main: '#667eea', accent: '#764ba2' };

/**
 * Normalise a colour to `#rrggbb`, or '' when it is not a hex colour.
 *
 * @param {string} value Colour.
 * @return {string} Hex colour or ''.
 */
export function hex(value) {
	let raw = String(value || '')
		.trim()
		.replace(/^#/, '');
	if (/^[0-9a-f]{3}$/i.test(raw)) {
		raw = raw
			.split('')
			.map((c) => c + c)
			.join('');
	}
	return /^[0-9a-f]{6}$/i.test(raw) ? `#${raw.toLowerCase()}` : '';
}

/**
 * WCAG relative luminance, 0 (black) to 1 (white).
 *
 * @param {string} colour Hex colour.
 * @return {number} Luminance.
 */
export function luminance(colour) {
	const value = hex(colour);
	if (!value) {
		return 0;
	}
	const [r, g, b] = [1, 3, 5].map((i) => {
		const channel = parseInt(value.slice(i, i + 2), 16) / 255;
		return channel <= 0.03928
			? channel / 12.92
			: Math.pow((channel + 0.055) / 1.055, 2.4);
	});
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

const worstContrast = (ink, colours) =>
	colours.reduce((worst, colour) => {
		const high = Math.max(luminance(ink), luminance(colour));
		const low = Math.min(luminance(ink), luminance(colour));
		return Math.min(worst, (high + 0.05) / (low + 0.05));
	}, Infinity);

/**
 * Black or white text for one or more backgrounds (a gradient's stops).
 *
 * @param {string[]} colours Backgrounds.
 * @return {string} `#ffffff` or `#111111`.
 */
export function readableInk(colours) {
	const lightest = Math.max(0, ...colours.map(luminance));
	const ink = lightest > 0.45 ? '#111111' : '#ffffff';
	if (colours.length < 2) {
		return ink;
	}
	const other = '#111111' === ink ? '#ffffff' : '#111111';
	return worstContrast(other, colours) > worstContrast(ink, colours)
		? other
		: ink;
}

/**
 * PHP's round(): it pre-rounds to 15 significant digits before rounding, so
 * a float such as 127.49999999999999 (0.5 reached by repeated subtraction)
 * rounds to 128 in PHP and to 127 with Math.round alone.
 *
 * @param {number} value Number.
 * @return {number} Rounded integer.
 */
const phpRound = (value) => Math.round(Number(value.toPrecision(15)));

/**
 * The colour darkened until it reads as text on white (WCAG AA).
 *
 * @param {string} colour Hex colour.
 * @return {string} Hex colour.
 */
export function readableOnPaper(colour) {
	const ceiling = 1.05 / 4.5 - 0.05;
	const value = hex(colour);
	if (!value || luminance(value) <= ceiling) {
		return value || colour;
	}
	const channels = [1, 3, 5].map((i) => parseInt(value.slice(i, i + 2), 16));
	// Same steps as the PHP loop: 0.98, 0.96, … in floating point.
	for (let factor = 0.98; factor > 0; factor -= 0.02) {
		const candidate =
			'#' +
			channels
				.map((c) =>
					phpRound(c * factor)
						.toString(16)
						.padStart(2, '0')
				)
				.join('');
		if (luminance(candidate) <= ceiling) {
			return candidate;
		}
	}
	return '#111111';
}

/**
 * The colours the preview needs, as the served stylesheet works them out.
 *
 * @param {string} mainSetting   Main colour setting ('' for the default).
 * @param {string} accentSetting Accent colour setting ('' for the default).
 * @return {Object} Colours: main, accent, onBrand, thText, link, badgeText.
 */
export function previewPalette(mainSetting, accentSetting) {
	const main = hex(mainSetting);
	const accent = hex(accentSetting);
	const effectiveMain = main || STOCK_PALETTE.main;
	const effectiveAccent = accent || STOCK_PALETTE.accent;

	return {
		main: effectiveMain,
		accent: effectiveAccent,
		onBrand: readableInk([effectiveMain, effectiveAccent]),
		thText: readableInk([effectiveMain]),
		link: readableOnPaper(effectiveMain),
		badgeText: readableInk([effectiveAccent]),
	};
}
