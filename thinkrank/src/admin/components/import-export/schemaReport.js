/**
 * Schema import report
 *
 * Folds the schema counters the migrate route returns into the lines the
 * import card shows once a migration finishes (#1286). Before this, a Rank
 * Math import finished with "Migration complete" while it had dropped every
 * Recipe, JobPosting and Course schema, every Schema Template and every
 * per-post-type default, and staged the rest in the editor without saying
 * that it needs deploying.
 *
 * @package
 * @since 2.18.0
 */

import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * How many staged posts the report links by name (#1803). The migrate route
 * sends up to 20 per chunk; the count still covers every post.
 */
export const STAGED_POSTS_LIMIT = 20;

/**
 * Merge one migrate response into the running schema totals.
 *
 * @param {Object} totals Totals so far ({staged, stagedPosts, unsupported, notImported}).
 * @param {Object} result One /import/migrate response.
 * @return {Object} New totals.
 */
export const addSchemaResult = (totals, result) => {
	const next = {
		staged: totals.staged + (Number(result?.schema_staged) || 0),
		stagedPosts: [...(totals.stagedPosts || [])],
		unsupported: { ...totals.unsupported },
		notImported: totals.notImported,
	};

	Object.entries(result?.schema_unsupported || {}).forEach(
		([type, count]) => {
			next.unsupported[type] =
				(next.unsupported[type] || 0) + (Number(count) || 0);
		}
	);

	(Array.isArray(result?.schema_staged_posts)
		? result.schema_staged_posts
		: []
	).forEach((post) => {
		const id = Number(post?.id) || 0;
		if (
			id > 0 &&
			next.stagedPosts.length < STAGED_POSTS_LIMIT &&
			!next.stagedPosts.some((known) => known.id === id)
		) {
			next.stagedPosts.push({
				id,
				title: String(post?.title || ''),
				editUrl: String(post?.edit_url || ''),
				hasFields: Boolean(post?.has_fields),
			});
		}
	});

	if (Array.isArray(result?.schema_not_imported)) {
		next.notImported = result.schema_not_imported;
	}

	return next;
};

export const EMPTY_SCHEMA_TOTALS = {
	staged: 0,
	stagedPosts: [],
	unsupported: {},
	notImported: [],
};

/**
 * Lines naming the schema an import left behind.
 *
 * The settings record's site-wide counts win over the per-chunk ones, which
 * only cover the posts that were migrated; the chunk counts are the fallback
 * for a snapshot exported before the site-wide counts existed.
 *
 * @param {Object} totals Schema totals.
 * @return {string[]} One line per bucket; [] when nothing was left behind.
 */
export const schemaNotImportedLines = (totals) => {
	const buckets = totals?.notImported || [];
	const lines = buckets.map((bucket) =>
		sprintf(
			/* translators: 1: what was not imported, 2: how many. */
			__('%1$s: %2$d', 'thinkrank'),
			bucket.label,
			bucket.count
		)
	);

	const hasSiteWideTypes = buckets.some(
		(bucket) => bucket.key === 'unsupported_post_schemas'
	);
	const types = Object.keys(totals?.unsupported || {});
	if (!hasSiteWideTypes && types.length > 0) {
		lines.unshift(
			sprintf(
				/* translators: %s: comma-separated schema types, each with a post count. */
				__(
					'Post schema types with no ThinkRank equivalent: %s',
					'thinkrank'
				),
				types
					.map((type) => `${type} (${totals.unsupported[type]})`)
					.join(', ')
			)
		);
	}

	return lines;
};

/**
 * How many schema items an import left behind, the total behind
 * {@link schemaNotImportedLines}.
 *
 * @param {Object} totals Schema totals.
 * @return {number} Count; 0 when nothing was left behind.
 */
export const schemaNotImportedCount = (totals) => {
	const buckets = totals?.notImported || [];
	let count = buckets.reduce(
		(sum, bucket) => sum + (Number(bucket.count) || 0),
		0
	);

	const hasSiteWideTypes = buckets.some(
		(bucket) => bucket.key === 'unsupported_post_schemas'
	);
	if (!hasSiteWideTypes) {
		count += Object.values(totals?.unsupported || {}).reduce(
			(sum, n) => sum + (Number(n) || 0),
			0
		);
	}

	return count;
};

/**
 * The sentence about schema staged in the editor, or '' when there is none.
 *
 * Staged schema is not a failure: it waits in the post's Schema tab until it
 * is deployed. The sentence names the one post when it can, and does not say
 * the fields were copied, because some sources only carry the type (#1803).
 *
 * @param {Object} totals Schema totals.
 * @return {string} Sentence.
 */
export const schemaStagedNote = (totals) => {
	const staged = totals?.staged || 0;
	if (staged <= 0) {
		return '';
	}

	const posts = totals?.stagedPosts || [];
	if (staged === 1 && posts.length === 1 && posts[0].title) {
		return sprintf(
			/* translators: %s: post title. */
			__(
				'Review the schema for "%s" in its Schema tab. Confirm the type and fields, then click Deploy Schema to publish the structured data.',
				'thinkrank'
			),
			posts[0].title
		);
	}

	return sprintf(
		/* translators: %d: number of posts. */
		_n(
			'%d post has imported schema to review. Open its Schema tab, confirm the type and fields, then click Deploy Schema to publish the structured data.',
			'%d posts have imported schema to review. On each post, open the Schema tab, confirm the type and fields, then click Deploy Schema to publish the structured data.',
			staged,
			'thinkrank'
		),
		staged
	);
};

/**
 * The staged posts the report can link, and how many more it cannot name.
 *
 * @param {Object} totals Schema totals.
 * @return {{posts: Object[], more: number}} Linkable posts and the rest.
 */
export const schemaStagedPosts = (totals) => {
	const posts = (totals?.stagedPosts || []).filter((post) => post.editUrl);
	const staged = Number(totals?.staged) || 0;

	return { posts, more: Math.max(0, staged - posts.length) };
};
