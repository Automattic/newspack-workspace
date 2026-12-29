/**
 * Newspack dependencies
 */
import colors from 'newspack-colors';

/**
 * WordPress dependencies
 */
import { currencyDollar as icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import edit from './edit';
import metadata from './block.json';

export { metadata };

export const settings = {
	icon: { src: icon, foreground: colors[ 'primary-400' ] },
	edit,
	save: () => null,
};
