/**
 * Newspack dependencies
 */
import colors from 'newspack-colors';

/**
 * WordPress dependencies
 */
import { createBlock } from '@wordpress/blocks';
import { applyFilters } from '@wordpress/hooks';
import { __, _x } from '@wordpress/i18n';
import { pages as icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import edit from './edit';
import { isContentLoopV2Available } from '../content-loop/is-available';
import { canConvertFromV1, transformFromV1 } from '../content-loop/transform-from-v1';

/**
 * Style dependencies - will load in editor
 */
import './editor.scss';
import './view.scss';
import metadata from './block.json';
const { name, attributes, apiVersion, category } = metadata;

// Name must be exported separately.
export { name };

export const title = __( 'Content Loop', 'newspack-content-blocks' );

export const settings = {
	apiVersion,
	title,
	icon: {
		src: icon,
		foreground: colors[ 'primary-400' ],
	},
	attributes,
	category,
	keywords: [
		__( 'posts', 'newspack-content-blocks' ),
		__( 'articles', 'newspack-content-blocks' ),
		__( 'latest', 'newspack-content-blocks' ),
		__( 'homepage', 'newspack-content-blocks' ),
		__( 'query', 'newspack-content-blocks' ),
		__( 'loop', 'newspack-content-blocks' ),
		__( 'archive', 'newspack-content-blocks' ),
	],
	description: __( 'Show content by category, tag, author or your own pick, or follow the page being viewed.', 'newspack-content-blocks' ),
	styles: [
		{
			name: 'default',
			label: _x( 'Default', 'block style', 'newspack-content-blocks' ),
			isDefault: true,
		},
		{
			name: 'borders',
			label: _x( 'Borders', 'block style', 'newspack-content-blocks' ),
		},
	],
	supports: {
		html: false,
		align: [ 'wide', 'full' ],
		default: '',
	},
	edit,
	save: () => null, // to use view.php
	transforms: {
		from: [
			{
				type: 'block',
				blocks: [ 'core/latest-posts' ],
				transform: ( { displayPostContent, displayPostDate, postLayout, columns, postsToShow, categories } ) => {
					return createBlock( applyFilters( 'blocks.transforms_from_name', 'newspack-blocks/homepage-articles' ), {
						showExcerpt: displayPostContent,
						showDate: displayPostDate,
						postLayout,
						columns,
						postsToShow,
						showAuthor: false,
						categories: categories ? [ categories ] : [],
					} );
				},
			},
		],
		to: [
			{
				type: 'block',
				blocks: [ 'newspack-blocks/content-loop' ],
				isMatch: blockAttributes => isContentLoopV2Available() && canConvertFromV1( blockAttributes ),
				transform: transformFromV1,
			},
			{
				type: 'block',
				blocks: [ 'core/latest-posts' ],
				transform: ( { showExcerpt, showDate, postLayout, columns, postsToShow, categories } ) => {
					return createBlock( 'core/latest-posts', {
						displayPostContent: showExcerpt,
						displayPostDate: showDate,
						postLayout,
						columns,
						postsToShow,
						categories: categories[ 0 ] || '',
					} );
				},
			},
		],
	},
};
