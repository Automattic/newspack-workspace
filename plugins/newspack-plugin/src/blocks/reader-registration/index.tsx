/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useInnerBlocksProps, useBlockProps } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import edit from './edit';
import metadata from './block.json';
import { readerRegistration as icon } from '../../../packages/icons';
import colors from '../../../packages/colors/colors.module.scss';

const { name } = metadata;

export { metadata, name };

export const settings = {
	icon: {
		src: icon,
		foreground: colors[ 'primary-400' ],
	},
	template: [
		// Quirk: this will only get applied to the block (as inner blocks) if it's *rendered* in the editor.
		// If the user never switches the state view, it will not be applied, so PHP code contains a fallback.
		[
			'core/paragraph',
			{
				align: 'center',
				content: __( 'Success! Your account was created and you’re signed in.', 'newspack-plugin' ),
			},
		],
	],
	edit,
	save: () => <div { ...useInnerBlocksProps.save( useBlockProps.save() ) } />,
};
