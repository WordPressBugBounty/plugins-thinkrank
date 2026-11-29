/**
 * The notice the LLMs.txt screen shows after Generate & Publish.
 *
 * The generate route answers `success: true` whenever the document was
 * generated, including when publishing it then failed. The screen read only
 * that field and said the file was saved (#1741), so the publish outcome is
 * read from `data.file_write_result` instead.
 *
 * @package
 * @since 2.24.1
 */

import { __, sprintf } from '@wordpress/i18n';

/**
 * @param {Object} response The /llms-txt/generate response.
 * @return {{status: string, message: string}} Notice to show.
 */
export function publishNotice(response) {
	const write = response?.data?.file_write_result;

	if (write?.success) {
		return {
			status: 'success',
			message: __('LLMs.txt generated and published.', 'thinkrank'),
		};
	}

	const reason = typeof write?.message === 'string' ? write.message : '';

	return {
		status: 'error',
		message: reason
			? sprintf(
					// translators: %s: why the server could not publish llms.txt.
					__(
						'LLMs.txt was generated but not published: %s',
						'thinkrank'
					),
					reason
				)
			: __(
					'LLMs.txt was generated but not published. Check that your site root is writable.',
					'thinkrank'
				),
	};
}
