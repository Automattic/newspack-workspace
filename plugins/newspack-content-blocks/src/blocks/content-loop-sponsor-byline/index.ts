/**
 * WordPress dependencies
 */
import { postAuthor as icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import edit from './edit';
import metadata from './block.json';

export { metadata };

export const settings = {
	icon,
	edit,
	save: () => null,
};
