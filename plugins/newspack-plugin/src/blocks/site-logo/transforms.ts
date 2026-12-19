/**
 * WordPress dependencies
 */
import { createBlock } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import getFallback from './fallback';
import { getEditorData } from './use-site-logos';
import type { SiteLogoAttributes } from './types';

const CORE_BLOCK = 'core/site-logo';

type CoreAttributes = Pick< SiteLogoAttributes, 'width' | 'isLink' | 'linkTarget' > & Record< string, unknown >;

// What both blocks have. `className` is left out, since the styles it picks are not shared.
const getSharedAttributes = ( { width, isLink, linkTarget, align, anchor, style }: CoreAttributes ) => ( {
	width,
	isLink,
	linkTarget,
	align,
	anchor,
	style,
} );

export default {
	from: [
		{
			type: 'block',
			blocks: [ CORE_BLOCK ],
			transform: ( attributes: CoreAttributes ) =>
				createBlock( metadata.name, { ...getSharedAttributes( attributes ), ...getFallback( getEditorData()?.logos ?? {}, 'logo' ) } ),
		},
	],
	to: [
		{
			type: 'block',
			blocks: [ CORE_BLOCK ],
			transform: ( attributes: CoreAttributes ) => createBlock( CORE_BLOCK, getSharedAttributes( attributes ) ),
		},
	],
};
