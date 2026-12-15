/**
 * Saved-schema activation rule.
 *
 * Each saved schema is switched on and off on its own; any number can be
 * active, and every active one is deployed. This is the only rule: it is not
 * filterable, so no add-on changes how many may be active (#1827).
 *
 * @package
 */

import { __ } from '@wordpress/i18n';

/**
 * Toggle one saved schema without touching the others.
 *
 * @param {Array}  schemas Saved schemas, each with an `_isActive` flag.
 * @param {number} index   Index of the schema being toggled.
 * @return {{schemas: Array, message: string}} Next schemas and the notice to show.
 */
const activationReducer = (schemas, index) => {
	const activating = !schemas[index]._isActive;

	return {
		schemas: schemas.map((schema, i) =>
			i === index ? { ...schema, _isActive: activating } : schema
		),
		message: activating
			? __(
					'Schema activated. Update the deployment to apply changes.',
					'thinkrank'
				)
			: __(
					'Schema deactivated. Update the deployment to apply changes.',
					'thinkrank'
				),
	};
};

export default activationReducer;
