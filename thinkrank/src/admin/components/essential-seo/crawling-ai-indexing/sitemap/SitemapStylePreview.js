/**
 * A small picture of the styled sitemap, drawn with the picked colours and
 * the text colours the stylesheet works out from them (#1735).
 *
 * @package
 * @since 2.24.0
 */

import { __ } from '@wordpress/i18n';
import { previewPalette } from './sitemapPalette';

/**
 * Styled sitemap preview.
 *
 * @param {Object}  props          Props.
 * @param {string}  props.main     Main colour setting.
 * @param {string}  props.accent   Accent colour setting.
 * @param {boolean} props.showLogo Whether the logo is on.
 * @param {string}  props.logoUrl  Logo image URL.
 * @param {string}  props.host     Site host, for the sample URLs.
 * @return {JSX.Element} The preview.
 */
export default function SitemapStylePreview({
	main,
	accent,
	showLogo,
	logoUrl,
	host,
}) {
	const colours = previewPalette(main, accent);
	const rows = ['/', '/about/', '/blog/hello-world/'];

	return (
		<figure
			className="tr-m-0 tr-flex tr-flex-col tr-gap-2"
			aria-label={__('Sitemap preview', 'thinkrank')}
		>
			<div className="tr-overflow-hidden tr-rounded-lg tr-border tr-border-secondary tr-bg-white tr-shadow-sm">
				<div
					data-preview="header"
					className="tr-flex tr-items-center tr-gap-3 tr-px-4 tr-py-4"
					style={{
						background: `linear-gradient(135deg, ${colours.main}, ${colours.accent})`,
						color: colours.onBrand,
					}}
				>
					{showLogo &&
						(logoUrl ? (
							<img
								src={logoUrl}
								alt=""
								className="tr-h-7 tr-w-auto tr-max-w-[80px] tr-rounded tr-object-contain"
							/>
						) : (
							<span
								aria-hidden="true"
								className="tr-flex tr-h-7 tr-w-7 tr-items-center tr-justify-center tr-rounded tr-bg-white/30 tr-text-xs tr-font-bold"
							>
								{(host || 'S').charAt(0).toUpperCase()}
							</span>
						))}
					<div className="tr-min-w-0">
						<p className="tr-m-0 tr-text-sm tr-font-semibold">
							{__('XML Sitemap', 'thinkrank')}
						</p>
						<p className="tr-m-0 tr-text-xs tr-opacity-80">
							{__('3 URLs', 'thinkrank')}
						</p>
					</div>
					<span
						data-preview="badge"
						className="tr-ml-auto tr-rounded-full tr-px-2 tr-py-0.5 tr-text-[10px] tr-font-semibold"
						style={{
							background: colours.accent,
							color: colours.badgeText,
							boxShadow: '0 0 0 1px rgba(255,255,255,0.4)',
						}}
					>
						{__('Index', 'thinkrank')}
					</span>
				</div>
				<table className="tr-w-full tr-border-collapse tr-text-xs">
					<thead>
						<tr
							data-preview="th"
							style={{
								background: colours.main,
								color: colours.thText,
							}}
						>
							<th className="tr-px-4 tr-py-2 tr-text-left tr-font-semibold">
								{__('URL', 'thinkrank')}
							</th>
							<th className="tr-px-4 tr-py-2 tr-text-right tr-font-semibold">
								{__('Last modified', 'thinkrank')}
							</th>
						</tr>
					</thead>
					<tbody>
						{rows.map((path) => (
							<tr
								key={path}
								className="tr-border-t tr-border-secondary"
							>
								<td
									data-preview="link"
									className="tr-truncate tr-px-4 tr-py-2"
									style={{ color: colours.link }}
								>
									{`${host || 'example.com'}${path}`}
								</td>
								<td className="tr-whitespace-nowrap tr-px-4 tr-py-2 tr-text-right tr-text-tertiary">
									2026-11-23
								</td>
							</tr>
						))}
					</tbody>
				</table>
			</div>
			<figcaption className="tr-text-xs tr-text-tertiary">
				{__(
					'Preview. Text colours follow what you pick, the same way the sitemap does.',
					'thinkrank'
				)}
			</figcaption>
		</figure>
	);
}
