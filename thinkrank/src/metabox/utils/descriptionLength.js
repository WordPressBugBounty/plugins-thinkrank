/**
 * Meta description length guidance (#1806).
 *
 * 160 characters is what the editors recommend, not a limit: a longer
 * description is saved and printed as written, and Google shortens the
 * snippet on its own. Past the recommendation the editor says so.
 */
import { __ } from '@wordpress/i18n';

export const DESCRIPTION_RECOMMENDED_LENGTH = 160;

/**
 * The warning to show under a meta description field, or '' when it is
 * within the recommended length.
 *
 * @param {string} description Description as the page will print it.
 * @return {string} Warning text, or ''.
 */
export function descriptionLengthWarning(description) {
	const length = typeof description === 'string' ? description.length : 0;

	if (length <= DESCRIPTION_RECOMMENDED_LENGTH) {
		return '';
	}

	return __(
		'Google may shorten longer descriptions in search results.',
		'thinkrank'
	);
}
