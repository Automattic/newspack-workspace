/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { metadata, settings } from '.';
import { isContentLoopV2Available } from './is-available';
import './editor.scss';

registerBlockType(
	{ ...metadata, supports: { ...metadata.supports, ...( isContentLoopV2Available() ? {} : { inserter: false } ) } } as never,
	settings as never
);
