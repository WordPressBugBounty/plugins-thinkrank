/**
 * General panel — the core editing surface.
 *
 * SEO Title, Meta Description, Focus Keywords, and the live Google (SERP)
 * preview. Values flow up through `onFieldChange` into the shared formData; the
 * actual form submission happens via hidden inputs rendered by MetaboxApp.
 */

import { useState, useCallback } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Input, { Textarea } from '../../../admin/components/ui/Input';
import CharacterCounter from '../../../admin/components/ui/CharacterCounter';
import PanelCard from '../ui/PanelCard';
import Field from '../ui/Field';
import { IconDocument } from '../ui/icons';
import FocusKeywordsInput from '../FocusKeywordsInput';
import KeywordUsageNotice from '../KeywordUsageNotice';
import SerpPreview from '../SerpPreview';
import VariableTags from '../ui/VariableTags';
import { resolvePattern } from '../../utils/resolvePattern';
import {
	DESCRIPTION_RECOMMENDED_LENGTH,
	descriptionLengthWarning,
} from '../../utils/descriptionLength';
import TitleExperimentCard from '../TitleExperimentCard';
import CustomFieldStatus from '../ui/CustomFieldStatus';

// Fields a running title experiment locks (#719), the slug included: the
// test is measured on the URL it started on (#1638).
const LOCKED_FIELDS = [
	'thinkrank_seo_title',
	'thinkrank_meta_description',
	'thinkrank_post_slug',
];

// Variable tags offered per field — mirrors the Bulk SEO Optimization UI.
const TITLE_VARIABLES = [
	{ label: __('+ Title', 'thinkrank'), value: '%title%' },
	{ label: __('+ Site Title', 'thinkrank'), value: '%sitename%' },
	{ label: __('+ Separator', 'thinkrank'), value: '%sep%' },
	{ label: __('+ Current Year', 'thinkrank'), value: '%currentyear%' },
];

const DESCRIPTION_VARIABLES = [
	{ label: __('+ Excerpt', 'thinkrank'), value: '%excerpt%' },
	{ label: __('+ Site Title', 'thinkrank'), value: '%sitename%' },
	{ label: __('+ Title', 'thinkrank'), value: '%title%' },
	{ label: __('+ Separator', 'thinkrank'), value: '%sep%' },
];

/**
 * Tokens that only resolve on a WooCommerce product, offered only there.
 *
 * They resolve to an empty string on any other post type, so showing them
 * everywhere would offer a chip that silently inserts nothing (#715).
 */
const PRODUCT_VARIABLES = [
	{ label: __('+ Price', 'thinkrank'), value: '%price%' },
	{ label: __('+ Sale price', 'thinkrank'), value: '%sale_price%' },
	{ label: __('+ SKU', 'thinkrank'), value: '%sku%' },
	{ label: __('+ Stock status', 'thinkrank'), value: '%stock_status%' },
	{
		label: __('+ Short description', 'thinkrank'),
		value: '%short_description%',
	},
	{ label: __('+ Brand', 'thinkrank'), value: '%brand%' },
];

/**
 * A custom field (post meta) value, on any post type. `field-name` is
 * replaced with the key (#1277).
 */
const CUSTOM_FIELD_VARIABLE = {
	label: __('+ Custom field', 'thinkrank'),
	value: '%customfield(field-name)%',
};

/**
 * The terms this item is assigned in a taxonomy, on any post type.
 * `taxonomy-slug` is replaced with the slug (#1468).
 */
const TAXONOMY_VARIABLE = {
	label: __('+ Taxonomy terms', 'thinkrank'),
	value: '%taxonomy(taxonomy-slug)%',
};

/**
 * The variable chips for a field, with the product tokens appended on a
 * product and the custom field and taxonomy tokens last.
 *
 * @param {Array} base The tokens every post type offers.
 * @return {Array} The chips to render.
 */
const variablesFor = (base) => [
	...base,
	...(window.thinkrankMetabox?.postType === 'product'
		? PRODUCT_VARIABLES
		: []),
	CUSTOM_FIELD_VARIABLE,
	TAXONOMY_VARIABLE,
];

const GeneralPanel = ({
	formData,
	onFieldChange,
	onFocusKeywordsChange,
	onFocusKeywordDraftChange,
	focusKeywordsMax,
	postTitle,
	homeUrl,
	patternPreviews = {},
	patternVariables = {},
	postId = 0,
	customFieldStatus = 'idle',
	customFieldError = '',
	onRetryCustomFields,
}) => {
	// A running title experiment compares the current title and description
	// with a variant; editing them mid-test would measure neither (#719).
	// The card reports why the fields are locked: 'loading' until it knows,
	// 'unknown' when it could not find out, 'experiment' while a test runs,
	// '' when they are free. Locked from the first render, so the fields
	// never open before the answer is in.
	const [lockReason, setLockReason] = useState(postId ? 'loading' : '');
	const onLockChange = useCallback(
		(reason) => setLockReason(reason || ''),
		[]
	);
	const locked = '' !== lockReason;

	const lockMessage = {
		loading: __(
			'Checking whether a title experiment is running on this page.',
			'thinkrank'
		),
		unknown: __(
			'Locked because it could not be checked whether a title experiment is running on this page. Use Try again in the Title experiment card below.',
			'thinkrank'
		),
		experiment: __(
			'Locked while a title experiment runs on this page, because it is the title being compared. Stop the experiment below to edit it.',
			'thinkrank'
		),
	}[lockReason];

	// Append a %tag% to a field, keeping a space between tokens.
	const insertVariable = (field, token) => {
		if (locked && LOCKED_FIELDS.includes(field)) {
			return;
		}
		const current = formData[field] || '';
		const next =
			current && !current.endsWith(' ')
				? `${current} ${token}`
				: `${current}${token}`;
		onFieldChange(field, next);
	};

	// Effective (resolved) values for the SERP preview: resolve any tags the
	// user typed, else fall back to the inherited pattern preview.
	const resolvedTitle = formData.thinkrank_seo_title
		? resolvePattern(formData.thinkrank_seo_title, patternVariables)
		: patternPreviews.seo_title || '';
	const resolvedDescription = formData.thinkrank_meta_description
		? resolvePattern(formData.thinkrank_meta_description, patternVariables)
		: patternPreviews.meta_description || '';
	// Only a description typed here is printed past the recommendation; an
	// inherited one is shortened on the page.
	const descriptionWarning = formData.thinkrank_meta_description
		? descriptionLengthWarning(resolvedDescription)
		: '';

	return (
		<div className="tr-flex tr-flex-col tr-gap-4">
			<PanelCard
				icon={<IconDocument />}
				title={__('General', 'thinkrank')}
				subtitle={__(
					'How this content appears in search results.',
					'thinkrank'
				)}
				bodyClassName="tr-flex tr-flex-col tr-gap-5"
			>
				<CustomFieldStatus
					status={customFieldStatus}
					error={customFieldError}
					onRetry={onRetryCustomFields}
				/>
				<Field
					label={__('SEO Title', 'thinkrank')}
					htmlFor="thinkrank_seo_title"
					counter={
						<CharacterCounter value={resolvedTitle} max={60} />
					}
					help={__(
						'Keep it under 60 characters for best results.',
						'thinkrank'
					)}
				>
					<Input
						id="thinkrank_seo_title"
						disabled={locked}
						value={formData.thinkrank_seo_title}
						onChange={(e) =>
							onFieldChange('thinkrank_seo_title', e.target.value)
						}
						maxLength="80"
						placeholder={
							patternPreviews.seo_title ||
							__(
								'Enter SEO title or generate with AI',
								'thinkrank'
							)
						}
					/>
					{locked && (
						<p className="tr-text-xs tr-text-secondary tr-m-0">
							{lockMessage}
						</p>
					)}
					<VariableTags
						variables={variablesFor(TITLE_VARIABLES)}
						onInsert={(token) =>
							insertVariable('thinkrank_seo_title', token)
						}
						disabled={locked}
						value={formData.thinkrank_seo_title}
						vars={patternVariables}
						fallback={patternPreviews.seo_title}
					/>
				</Field>

				<Field
					label={__('Meta Description', 'thinkrank')}
					htmlFor="thinkrank_meta_description"
					counter={
						<CharacterCounter
							value={resolvedDescription}
							max={DESCRIPTION_RECOMMENDED_LENGTH}
						/>
					}
					help={
						descriptionWarning && (
							<span className="tr-text-warning">
								{descriptionWarning}
							</span>
						)
					}
				>
					<Textarea
						id="thinkrank_meta_description"
						disabled={locked}
						rows="3"
						value={formData.thinkrank_meta_description}
						onChange={(e) =>
							onFieldChange(
								'thinkrank_meta_description',
								e.target.value
							)
						}
						placeholder={
							patternPreviews.meta_description ||
							__(
								'Enter meta description or generate with AI',
								'thinkrank'
							)
						}
					/>
					<VariableTags
						variables={variablesFor(DESCRIPTION_VARIABLES)}
						onInsert={(token) =>
							insertVariable('thinkrank_meta_description', token)
						}
						disabled={locked}
						value={formData.thinkrank_meta_description}
						vars={patternVariables}
						fallback={patternPreviews.meta_description}
					/>
				</Field>

				<Field
					label={__('Permalink', 'thinkrank')}
					htmlFor="thinkrank_post_slug"
					counter={
						<CharacterCounter
							value={formData.thinkrank_post_slug || ''}
							max={75}
						/>
					}
					help={
						'experiment' === lockReason
							? __(
									'Locked while a title experiment runs on this page, because the test is measured on this URL. Stop the experiment below to change it.',
									'thinkrank'
								)
							: __(
									'The URL slug for this content. Leave blank to keep the auto-generated slug.',
									'thinkrank'
								)
					}
				>
					<Input
						id="thinkrank_post_slug"
						disabled={locked}
						value={formData.thinkrank_post_slug || ''}
						onChange={(e) =>
							onFieldChange('thinkrank_post_slug', e.target.value)
						}
						placeholder={
							postTitle
								? postTitle
										.toLowerCase()
										.replace(/[^a-z0-9]+/g, '-')
										.replace(/^-|-$/g, '')
								: __('your-post-slug', 'thinkrank')
						}
					/>
				</Field>

				<FocusKeywordsInput
					keywords={formData.thinkrank_focus_keywords}
					onChange={onFocusKeywordsChange}
					onDraftChange={onFocusKeywordDraftChange}
					max={focusKeywordsMax}
					primaryKeyword={formData.thinkrank_focus_keyword}
				/>
				<KeywordUsageNotice
					keywords={formData.thinkrank_focus_keywords}
				/>
			</PanelCard>

			{!!postId && (
				<TitleExperimentCard
					postId={postId}
					onLockChange={onLockChange}
				/>
			)}

			<SerpPreview
				title={resolvedTitle}
				description={resolvedDescription}
				postTitle={postTitle}
				homeUrl={homeUrl}
				slug={formData.thinkrank_post_slug}
			/>
		</div>
	);
};

export default GeneralPanel;
