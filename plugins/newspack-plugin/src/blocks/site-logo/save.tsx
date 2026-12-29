/**
 * WordPress dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { DEFAULT_WIDTH } from './constants';
import type { SiteLogoAttributes } from './types';

/**
 * A plain image of the logo, which WordPress prints when the plugin is off.
 *
 * Its file is read back from the markup, so a logo that changes later leaves the block valid.
 *
 * @param props            Component props.
 * @param props.attributes The block's attributes.
 */
export default function save( { attributes }: { attributes: SiteLogoAttributes } ) {
	const { fallbackUrl, fallbackAlt, fallbackHref, width, isLink, linkTarget } = attributes;
	if ( ! fallbackUrl ) {
		return null;
	}
	const image = <img src={ fallbackUrl } alt={ fallbackAlt ?? '' } width={ width ?? DEFAULT_WIDTH } />;
	return (
		<div { ...useBlockProps.save() }>
			{ isLink && fallbackHref ? (
				// eslint-disable-next-line react/jsx-no-target-blank -- The link goes to the site's own home page.
				<a href={ fallbackHref } rel="home" target={ linkTarget === '_blank' ? '_blank' : undefined }>
					{ image }
				</a>
			) : (
				image
			) }
		</div>
	);
}
