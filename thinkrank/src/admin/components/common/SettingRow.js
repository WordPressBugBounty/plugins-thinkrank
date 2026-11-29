/**
 * SettingRow: one setting with its name and description on the left and its
 * control on the right, stacking on narrow screens. Shared by the Crawling &
 * AI Indexing screens (#1735).
 *
 * @package
 * @since 2.24.0
 */

/**
 * One setting: title and description on the left, its control on the right.
 * Anything passed as children (a warning, say) sits under the row.
 *
 * @param {Object}      props             Props.
 * @param {string}      props.htmlFor     Id of the control the title labels.
 * @param {string}      props.title       Setting name.
 * @param {string}      props.description What it does.
 * @param {JSX.Element} props.control     The switch or select.
 * @param {*}           [props.children]  Shown under the row.
 * @return {JSX.Element} The row.
 */
export default function SettingRow({
	htmlFor,
	title,
	description,
	control,
	children,
}) {
	return (
		<div className="tr-flex tr-flex-col tr-gap-3 tr-py-5">
			<div className="tr-flex tr-flex-col tr-gap-3 md:tr-flex-row md:tr-items-start md:tr-justify-between md:tr-gap-6">
				<div className="tr-min-w-0 tr-flex-1">
					<label
						htmlFor={htmlFor}
						className="tr-cursor-pointer tr-text-sm tr-font-medium tr-text-primary"
					>
						{title}
					</label>
					<p className="tr-m-0 tr-mt-1 tr-text-xs tr-text-tertiary">
						{description}
					</p>
				</div>
				<div className="tr-shrink-0">{control}</div>
			</div>
			{children}
		</div>
	);
}
