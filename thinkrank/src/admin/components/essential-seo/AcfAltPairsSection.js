/**
 * Alt text from paired ACF fields (Image SEO, #1869).
 *
 * Each row pairs an ACF Image field with an ACF Text or Text Area field. On a
 * post, when an image has no alt text and it is the image chosen in the
 * row's Image field, the row's Text field becomes its alt text. The rows are
 * part of the Image SEO settings and are saved with the Save Settings button.
 *
 * @package
 * @since 2.28.0
 */

import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Select, Button, Alert, Text } from '../ui';
import FormField from '../common/FormField';
import logger from '../../../shared/utils/logger';

/** Most pairs the backend keeps (Acf_Image_Alt::MAX_PAIRS). */
export const MAX_PAIRS = 20;

/**
 * Options for one side of a pair. A saved key ACF no longer lists is kept as
 * an option, so the row shows what is stored instead of silently changing.
 *
 * @param {Array}  fields  Fields from the acf-fields route.
 * @param {string} current Key saved in the row.
 * @param {string} empty   Label of the empty option.
 * @return {Array} Select options.
 */
const fieldOptions = (fields, current, empty) => {
	const options = [{ value: '', label: empty }].concat(
		fields.map((field) => ({
			value: field.key,
			label: field.group
				? sprintf(
						/* translators: 1: ACF field label, 2: ACF field group title */
						__('%1$s (%2$s)', 'thinkrank'),
						field.label || field.name || field.key,
						field.group
					)
				: field.label || field.name || field.key,
		}))
	);

	if (current && !fields.some((field) => field.key === current)) {
		options.push({
			value: current,
			label: sprintf(
				/* translators: %s: ACF field key */
				__('%s (field not found)', 'thinkrank'),
				current
			),
		});
	}

	return options;
};

/**
 * @param {Object}   props
 * @param {Array}    props.value    Saved pairs: [{ image_field, text_field }].
 * @param {Function} props.onChange Receives the new list of pairs.
 * @param {boolean}  props.disabled Whether alt attributes are switched off.
 * @return {JSX.Element} The section.
 */
const AcfAltPairsSection = ({ value, onChange, disabled = false }) => {
	const [fields, setFields] = useState(null);
	const [loadError, setLoadError] = useState(false);
	const pairs = Array.isArray(value) ? value : [];

	useEffect(() => {
		let current = true;

		apiFetch({ path: '/thinkrank/v1/image-seo/acf-fields' })
			.then((data) => {
				if (current) {
					setFields(data || { active: false });
				}
			})
			.catch((error) => {
				logger.error('Failed to load ACF fields:', error);
				if (current) {
					setLoadError(true);
				}
			});

		return () => {
			current = false;
		};
	}, []);

	const label = __('Alt text from ACF fields', 'thinkrank');
	const description = __(
		'Pair an ACF Image field with an ACF Text field. When an image in a post has no alt text and it is the image chosen in the Image field, the Text field from the same post becomes its alt text. It comes before the Media Library alt text and the alt attribute format.',
		'thinkrank'
	);

	if (loadError) {
		return (
			<FormField id="tr-is-acf-pairs" label={label} className="tr-pt-6">
				<Alert variant="error">
					{__(
						'Could not load the ACF fields. Reload the page to try again.',
						'thinkrank'
					)}
				</Alert>
			</FormField>
		);
	}

	if (!fields) {
		return null;
	}

	if (!fields.active) {
		return (
			<FormField id="tr-is-acf-pairs" label={label} className="tr-pt-6">
				<Text size={14} color="help">
					{__(
						'Activate Advanced Custom Fields to use an ACF Text field as the alt text of an ACF Image field.',
						'thinkrank'
					)}
				</Text>
			</FormField>
		);
	}

	const imageFields = fields.image_fields || [];
	const textFields = fields.text_fields || [];
	const noFields = 0 === imageFields.length || 0 === textFields.length;

	const updateRow = (index, key, next) => {
		onChange(
			pairs.map((pair, i) =>
				i === index ? { ...pair, [key]: next } : pair
			)
		);
	};

	const removeRow = (index) => {
		onChange(pairs.filter((pair, i) => i !== index));
	};

	const addRow = () => {
		onChange(pairs.concat([{ image_field: '', text_field: '' }]));
	};

	const incomplete = pairs.some(
		(pair) => !pair.image_field || !pair.text_field
	);

	return (
		<FormField
			id="tr-is-acf-pairs"
			label={label}
			description={description}
			disabled={disabled}
			className="tr-pt-6"
		>
			{noFields && (
				<Text size={14} color="help">
					{__(
						'No field group has both an Image field and a Text or Text Area field yet. Sub fields of Group and Repeater fields are not supported.',
						'thinkrank'
					)}
				</Text>
			)}
			{pairs.map((pair, index) => (
				<div
					// Rows have no stable id; the index is the row's position.
					key={index}
					className="tr-flex tr-flex-wrap tr-items-end tr-gap-3"
					data-testid="tr-acf-pair-row"
				>
					<Select
						id={`tr-is-acf-image-${index}`}
						label={__('ACF Image field', 'thinkrank')}
						value={pair.image_field || ''}
						options={fieldOptions(
							imageFields,
							pair.image_field,
							__('Choose an Image field', 'thinkrank')
						)}
						onChange={(e) =>
							updateRow(index, 'image_field', e.target.value)
						}
						disabled={disabled}
						className="tr-flex-1"
					/>
					<Select
						id={`tr-is-acf-text-${index}`}
						label={__('ACF Text field', 'thinkrank')}
						value={pair.text_field || ''}
						options={fieldOptions(
							textFields,
							pair.text_field,
							__('Choose a Text field', 'thinkrank')
						)}
						onChange={(e) =>
							updateRow(index, 'text_field', e.target.value)
						}
						disabled={disabled}
						className="tr-flex-1"
					/>
					<Button
						variant="secondary"
						size="md"
						onClick={() => removeRow(index)}
						disabled={disabled}
						aria-label={sprintf(
							/* translators: %d: row number */
							__('Remove pair %d', 'thinkrank'),
							index + 1
						)}
					>
						{__('Remove', 'thinkrank')}
					</Button>
				</div>
			))}
			{incomplete && (
				<Text size={12} color="help">
					{__(
						'A pair is used once both fields are chosen. Incomplete pairs are not saved.',
						'thinkrank'
					)}
				</Text>
			)}
			<div>
				<Button
					variant="secondary"
					size="sm"
					onClick={addRow}
					disabled={disabled || noFields || pairs.length >= MAX_PAIRS}
				>
					{__('Add pair', 'thinkrank')}
				</Button>
			</div>
		</FormField>
	);
};

export default AcfAltPairsSection;
