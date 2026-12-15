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

/**
 * Style dependencies - will load in editor
 */
import './editor.scss';
import './view.scss';
import metadata from './block.json';
const { name, attributes, apiVersion, category } = metadata;

// Name must be exported separately.
export { name };

export const title = __( 'Content Loop', 'newspack-blocks' );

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
		__( 'posts', 'newspack-blocks' ),
		__( 'articles', 'newspack-blocks' ),
		__( 'latest', 'newspack-blocks' ),
		__( 'homepage', 'newspack-blocks' ),
		__( 'query', 'newspack-blocks' ),
		__( 'loop', 'newspack-blocks' ),
		__( 'archive', 'newspack-blocks' ),
	],
	description: __( 'Show content by category, tag, author or your own pick, or follow the page being viewed.', 'newspack-blocks' ),
	styles: [
		{
			name: 'default',
			label: _x( 'Default', 'block style', 'newspack-blocks' ),
			isDefault: true,
		},
		{
			name: 'borders',
			label: _x( 'Borders', 'block style', 'newspack-blocks' ),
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
				transform: ( {
					displayPostContent,
					displayPostDate,
					postLayout,
					columns,
					postsToShow,
					categories,
				}: {
					displayPostContent?: boolean;
					displayPostDate?: boolean;
					postLayout?: string;
					columns?: number;
					postsToShow?: number;
					categories?: string;
				} ) => {
					return createBlock( applyFilters( 'blocks.transforms_from_name', 'newspack-blocks/homepage-articles' ) as string, {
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
				blocks: [ 'core/latest-posts' ],
				transform: ( {
					showExcerpt,
					showDate,
					postLayout,
					columns,
					postsToShow,
					categories,
				}: {
					showExcerpt?: boolean;
					showDate?: boolean;
					postLayout?: string;
					columns?: number;
					postsToShow?: number;
					categories: string[];
				} ) => {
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
