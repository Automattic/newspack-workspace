/**
 * WordPress dependencies
 */
import { InnerBlocks } from '@wordpress/block-editor';
import { createElement } from '@wordpress/element';
import { layout as icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import edit from './edit';
import metadata from './block.json';

export { metadata };

export const settings = {
	icon,
	edit,
	save: () => createElement( InnerBlocks.Content ),
};
