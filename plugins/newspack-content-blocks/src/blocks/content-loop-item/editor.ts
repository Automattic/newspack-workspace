/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { metadata, settings } from '.';
import { isContentLoopV2Enabled } from '../content-loop/is-enabled';
import { canInsertInItem } from './allowed-blocks';

registerBlockType(
	{ ...metadata, supports: { ...metadata.supports, ...( isContentLoopV2Enabled() ? {} : { inserter: false } ) } } as never,
	settings as never
);

if ( isContentLoopV2Enabled() ) {
	addFilter( 'blockEditor.__unstableCanInsertBlockType', 'newspack-content-blocks/content-loop-item', canInsertInItem );
}
