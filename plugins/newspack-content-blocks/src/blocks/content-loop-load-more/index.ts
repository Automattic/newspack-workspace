/**
 * Newspack dependencies
 */
import colors from 'newspack-colors';

/**
 * WordPress dependencies
 */
import { InnerBlocks } from '@wordpress/block-editor';
import { createElement } from '@wordpress/element';
import { button as icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import edit from './edit';
import metadata from './block.json';

export { metadata };

export const settings = {
	icon: { src: icon, foreground: colors[ 'primary-400' ] },
	edit,
	save: () => createElement( InnerBlocks.Content ),
};
