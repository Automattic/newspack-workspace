/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { metadata, settings } from '.';
import { isContentLoopV2Enabled } from '../content-loop/is-enabled';

registerBlockType(
	{ ...metadata, supports: { ...metadata.supports, ...( isContentLoopV2Enabled() ? {} : { inserter: false } ) } } as never,
	settings as never
);
