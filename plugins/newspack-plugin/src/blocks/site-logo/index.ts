/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { siteLogo as icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import edit from './edit';
import save from './save';
import transforms from './transforms';
import colors from '../../../packages/colors/colors.module.scss';
import './style.scss';

const { name } = metadata;

export { metadata, name };

export const settings = {
	title: __( 'Site Logo', 'newspack-plugin' ),
	description: __( 'One of the site’s logos, which can switch to its other version when the site is dark.', 'newspack-plugin' ),
	icon: {
		src: icon,
		foreground: colors[ 'primary-400' ],
	},
	keywords: [ __( 'brand', 'newspack-plugin' ), __( 'dark', 'newspack-plugin' ), __( 'newspack', 'newspack-plugin' ) ],
	edit,
	save,
	transforms,
};
