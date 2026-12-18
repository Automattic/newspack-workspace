/**
 * WordPress dependencies
 */
import { registerBlockType, registerBlockVariation } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { metadata, settings } from '.';
import { isContentLoopV2Enabled } from '../content-loop/is-enabled';
import { withHiddenAuthors } from '../content-loop/hides-authors';
import { canInsertInItem } from './allowed-blocks';
import { getItemVariations } from './variations';

registerBlockType(
	{ ...metadata, supports: { ...metadata.supports, ...( isContentLoopV2Enabled() ? {} : { inserter: false } ) } } as never,
	settings as never
);

if ( isContentLoopV2Enabled() ) {
	addFilter( 'blockEditor.__unstableCanInsertBlockType', 'newspack-content-blocks/content-loop-item', canInsertInItem );
	addFilter( 'editor.BlockListBlock', 'newspack-content-blocks/content-loop-item/hidden-authors', withHiddenAuthors );
	getItemVariations().forEach( variation => registerBlockVariation( metadata.name, variation as never ) );
}
