/**
 * WordPress dependencies
 */
import { registerBlockType, registerBlockVariation } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { metadata, settings } from '.';
import { isContentLoopV2Available } from '../content-loop/is-available';
import { withHiddenSponsorByline } from '../content-loop/hides-sponsor-byline';
import { canInsertInItem } from './allowed-blocks';
import { getItemVariations } from './variations';

registerBlockType(
	{ ...metadata, supports: { ...metadata.supports, ...( isContentLoopV2Available() ? {} : { inserter: false } ) } } as never,
	settings as never
);

addFilter( 'blockEditor.__unstableCanInsertBlockType', 'newspack-content-blocks/content-loop-item', canInsertInItem );
addFilter( 'editor.BlockListBlock', 'newspack-content-blocks/content-loop-item/hidden-sponsor-byline', withHiddenSponsorByline );
getItemVariations().forEach( variation => registerBlockVariation( metadata.name, variation as never ) );
