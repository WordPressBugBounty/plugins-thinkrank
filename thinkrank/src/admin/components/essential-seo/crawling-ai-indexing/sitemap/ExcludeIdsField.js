/**
 * Exclude-by-ID field for the sitemap's Content Filtering card (#1735).
 *
 * The setting is still a comma-separated list of IDs, which is what the
 * generator reads, but nobody remembers IDs. This shows each one as a chip
 * with its title, lets the admin find content by title and add it, and keeps
 * the raw list one click away for pasting.
 *
 * Titles come from WordPress's own search route (`/wp/v2/search`), which
 * covers every public post type or taxonomy. An ID it cannot resolve (an older
 * WordPress without `include`, or content that is not public) still shows, as
 * its number.
 *
 * @package
 * @since 2.24.0
 */

import { useState, useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { Input } from '../../../ui';
import logger from '../../../../../shared/utils/logger';

/**
 * Parse the stored value into unique positive integer IDs, in order.
 *
 * @param {string} value Comma-separated IDs.
 * @return {number[]} IDs.
 */
export function parseIds(value) {
	const seen = new Set();
	return String(value || '')
		.split(/[\s,]+/)
		.map((part) => parseInt(part, 10))
		.filter((id) => {
			if (!Number.isInteger(id) || id <= 0 || seen.has(id)) {
				return false;
			}
			seen.add(id);
			return true;
		});
}

/**
 * Write IDs back in the stored shape.
 *
 * @param {number[]} ids IDs.
 * @return {string} Comma-separated IDs.
 */
export function formatIds(ids) {
	return ids.join(', ');
}

/**
 * Exclude-by-ID field.
 *
 * @param {Object}   props             Props.
 * @param {string}   props.id          Id for the search input.
 * @param {string}   props.label       Field name.
 * @param {string}   props.description What it does.
 * @param {string}   props.value       Comma-separated IDs.
 * @param {Function} props.onChange    Receives the new comma-separated IDs.
 * @param {string}   props.type        `post` or `term`.
 * @param {boolean}  props.disabled    Whether the field is disabled.
 * @return {JSX.Element} The field.
 */
export default function ExcludeIdsField({
	id,
	label,
	description,
	value,
	onChange,
	type = 'post',
	disabled = false,
}) {
	const ids = parseIds(value);
	const [titles, setTitles] = useState({});
	const [query, setQuery] = useState('');
	const [results, setResults] = useState([]);
	const [isSearching, setIsSearching] = useState(false);
	const [editRaw, setEditRaw] = useState(false);
	// Only the newest request may set state: answers arrive out of order.
	const searchSeq = useRef(0);
	const titleSeq = useRef(0);

	const idsKey = ids.join(',');

	// Resolve titles for IDs we have not seen yet.
	useEffect(() => {
		const missing = ids.filter((item) => !(item in titles));
		if (missing.length === 0) {
			return;
		}
		const seq = ++titleSeq.current;
		apiFetch({
			path: addQueryArgs('/wp/v2/search', {
				type,
				include: missing.join(','),
				per_page: 100,
				_fields: 'id,title,subtype',
			}),
		})
			.then((items) => {
				if (seq !== titleSeq.current) {
					return;
				}
				const next = {};
				missing.forEach((item) => {
					next[item] = null;
				});
				(items || []).forEach((item) => {
					next[item.id] = {
						title: item.title,
						subtype: item.subtype,
					};
				});
				setTitles((prev) => ({ ...prev, ...next }));
			})
			.catch((error) => {
				logger.error('Could not resolve excluded IDs:', error);
			});
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [idsKey, type]);

	// Search by title, debounced.
	useEffect(() => {
		const term = query.trim();
		if (term.length < 2) {
			setResults([]);
			setIsSearching(false);
			return undefined;
		}
		setIsSearching(true);
		const seq = ++searchSeq.current;
		const timer = setTimeout(() => {
			apiFetch({
				path: addQueryArgs('/wp/v2/search', {
					type,
					search: term,
					per_page: 8,
					_fields: 'id,title,subtype',
				}),
			})
				.then((items) => {
					if (seq === searchSeq.current) {
						setResults(items || []);
						setIsSearching(false);
					}
				})
				.catch((error) => {
					logger.error('Sitemap exclude search failed:', error);
					if (seq === searchSeq.current) {
						setResults([]);
						setIsSearching(false);
					}
				});
		}, 300);
		return () => clearTimeout(timer);
	}, [query, type]);

	const add = (item) => {
		setTitles((prev) => ({
			...prev,
			[item.id]: { title: item.title, subtype: item.subtype },
		}));
		if (!ids.includes(item.id)) {
			onChange(formatIds([...ids, item.id]));
		}
		setQuery('');
		setResults([]);
	};

	const remove = (item) => onChange(formatIds(ids.filter((x) => x !== item)));

	const searchPlaceholder =
		'term' === type
			? __('Search categories, tags and other terms…', 'thinkrank')
			: __('Search posts, pages and other content…', 'thinkrank');

	return (
		<div className="tr-flex tr-flex-col tr-gap-3 tr-py-5">
			<div className="tr-flex tr-flex-wrap tr-items-start tr-justify-between tr-gap-3">
				<div className="tr-min-w-0 tr-flex-1">
					<label
						htmlFor={id}
						className="tr-text-sm tr-font-medium tr-text-primary"
					>
						{label}
					</label>
					<p className="tr-m-0 tr-mt-1 tr-text-xs tr-text-tertiary">
						{description}
					</p>
				</div>
				<button
					type="button"
					onClick={() => setEditRaw(!editRaw)}
					disabled={disabled}
					className="tr-cursor-pointer tr-border-0 tr-bg-transparent tr-p-0 tr-text-xs tr-font-medium tr-text-brand hover:tr-underline disabled:tr-cursor-not-allowed disabled:tr-opacity-50"
				>
					{editRaw
						? __('Done', 'thinkrank')
						: __('Edit IDs', 'thinkrank')}
				</button>
			</div>

			{editRaw ? (
				<Input
					id={`${id}-raw`}
					label={sprintf(
						/* translators: %s: field name, e.g. "Exclude Posts". */
						__('%s, as IDs', 'thinkrank'),
						label
					)}
					hideLabelFromVision
					value={value || ''}
					onChange={(e) => onChange(e.target.value)}
					placeholder="123, 456, 789"
					disabled={disabled}
				/>
			) : (
				<>
					{ids.length > 0 && (
						<ul className="tr-m-0 tr-flex tr-list-none tr-flex-wrap tr-gap-2 tr-p-0">
							{ids.map((item) => {
								const known = titles[item];
								const name =
									known?.title ||
									sprintf(
										/* translators: %d: post or term ID. */
										__('#%d', 'thinkrank'),
										item
									);
								return (
									<li
										key={item}
										data-exclude-id={item}
										className="tr-m-0 tr-inline-flex tr-max-w-full tr-items-center tr-gap-2 tr-rounded-full tr-border tr-border-secondary tr-bg-white tr-py-1 tr-pl-3 tr-pr-1 tr-text-xs"
									>
										<span className="tr-truncate tr-font-medium tr-text-primary">
											{name}
										</span>
										{known?.title && (
											<span className="tr-shrink-0 tr-text-tertiary">
												{`#${item}`}
											</span>
										)}
										<button
											type="button"
											onClick={() => remove(item)}
											disabled={disabled}
											aria-label={sprintf(
												/* translators: %s: post or term title. */
												__(
													'Stop excluding %s',
													'thinkrank'
												),
												name
											)}
											className="tr-flex tr-h-5 tr-w-5 tr-cursor-pointer tr-items-center tr-justify-center tr-rounded-full tr-border-0 tr-bg-transparent tr-p-0 tr-text-tertiary hover:tr-bg-danger-bg hover:tr-text-danger disabled:tr-cursor-not-allowed"
										>
											<span aria-hidden="true">×</span>
										</button>
									</li>
								);
							})}
						</ul>
					)}

					{/* Escape or leaving the field closes the results. A
					    click on a result keeps focus inside, so it lands. */}
					{/* eslint-disable-next-line jsx-a11y/no-static-element-interactions */}
					<div
						className="tr-relative"
						onKeyDown={(e) => {
							if ('Escape' === e.key) {
								setQuery('');
							}
						}}
						onBlur={(e) => {
							if (!e.currentTarget.contains(e.relatedTarget)) {
								setQuery('');
							}
						}}
					>
						<Input
							id={id}
							label={label}
							hideLabelFromVision
							value={query}
							onChange={(e) => setQuery(e.target.value)}
							placeholder={searchPlaceholder}
							disabled={disabled}
							autoComplete="off"
						/>
						{query.trim().length >= 2 && (
							<div className="tr-absolute tr-left-0 tr-right-0 tr-top-full tr-z-10 tr-mt-1 tr-overflow-hidden tr-rounded-lg tr-border tr-border-secondary tr-bg-white tr-shadow-lg">
								{isSearching && results.length === 0 && (
									<p className="tr-m-0 tr-px-3 tr-py-2 tr-text-xs tr-text-tertiary">
										{__('Searching…', 'thinkrank')}
									</p>
								)}
								{!isSearching && results.length === 0 && (
									<p className="tr-m-0 tr-px-3 tr-py-2 tr-text-xs tr-text-tertiary">
										{__('Nothing found.', 'thinkrank')}
									</p>
								)}
								{results.length > 0 && (
									<ul
										className="tr-m-0 tr-list-none tr-p-0"
										aria-label={__(
											'Search results',
											'thinkrank'
										)}
									>
										{results.map((item) => {
											const excluded = ids.includes(
												item.id
											);
											return (
												<li
													key={item.id}
													className="tr-m-0"
												>
													<button
														type="button"
														onClick={() =>
															add(item)
														}
														disabled={excluded}
														className="tr-flex tr-w-full tr-cursor-pointer tr-items-center tr-justify-between tr-gap-3 tr-border-0 tr-bg-transparent tr-px-3 tr-py-2 tr-text-left tr-text-sm tr-text-primary hover:tr-bg-brand-bg disabled:tr-cursor-default disabled:tr-text-tertiary disabled:hover:tr-bg-transparent"
													>
														<span className="tr-truncate">
															{item.title}
														</span>
														<span className="tr-shrink-0 tr-text-xs tr-text-tertiary">
															{excluded
																? __(
																		'Excluded',
																		'thinkrank'
																	)
																: `${item.subtype} #${item.id}`}
														</span>
													</button>
												</li>
											);
										})}
									</ul>
								)}
							</div>
						)}
					</div>
				</>
			)}
		</div>
	);
}
