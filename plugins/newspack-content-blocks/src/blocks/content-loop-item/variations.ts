/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { getBlockType } from '@wordpress/blocks';
import { cover, mediaAndText, postExcerpt, postFeaturedImage, title } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { getAllowedBlocks } from './allowed-blocks';

export type ItemTemplateEntry = [ string, Record< string, unknown >?, ItemTemplateEntry[]? ];

export type ItemTemplate = ItemTemplateEntry[];

export type ItemVariation = {
	name: string;
	title: string;
	description: string;
	icon: unknown;
	attributes?: Record< string, unknown >;
	innerBlocks: ItemTemplate;
	scope: string[];
};

const POST_DATE_BINDING = { metadata: { bindings: { datetime: { source: 'core/post-data', args: { field: 'date' } } } } };

export const postDate = ( attributes: Record< string, unknown > = {} ): ItemTemplateEntry => [
	'core/post-date',
	{ ...attributes, ...POST_DATE_BINDING },
];

const meta = ( fontSize = 'small' ): ItemTemplateEntry => [
	'core/group',
	{ layout: { type: 'flex', flexWrap: 'wrap' }, style: { spacing: { blockGap: 'var:preset|spacing|20' } }, fontSize },
	[ [ 'newspack-blocks/content-loop-sponsor-byline' ], [ 'newspack/byline' ], postDate() ],
];

export const stack = ( innerBlocks: ItemTemplate, attributes: Record< string, unknown > = {} ): ItemTemplateEntry => [
	'core/group',
	{ layout: { type: 'default' }, style: { spacing: { blockGap: 'var:preset|spacing|20' } }, ...attributes },
	innerBlocks,
];

const LABELS: ItemTemplate = [ [ 'newspack-blocks/content-loop-sponsor' ], [ 'newspack-blocks/content-loop-tag-labels' ] ];

const withLabels = ( template: ItemTemplate ): ItemTemplate =>
	template.flatMap( ( [ name, attributes, innerBlocks ] ): ItemTemplate => {
		const entry: ItemTemplateEntry = innerBlocks ? [ name, attributes, withLabels( innerBlocks ) ] : [ name, attributes ];
		return name === 'core/post-title' ? [ ...LABELS, entry ] : [ entry ];
	} );

const isAllowed = ( name: string ): boolean => {
	const allowed = getAllowedBlocks();
	return ! allowed.length || allowed.includes( name );
};

const isAvailable = ( name: string ): boolean => isAllowed( name ) && Boolean( getBlockType( name ) );

/**
 * Template without blocks this site lacks or does not allow in an item.
 * A missing block takes its children with it.
 */
export const filterTemplate = ( template: ItemTemplate, keep: ( name: string ) => boolean = isAvailable ): ItemTemplate =>
	template
		.filter( ( [ name ] ) => keep( name ) )
		.map( ( [ name, attributes, innerBlocks ] ): ItemTemplateEntry => {
			if ( innerBlocks ) {
				return [ name, attributes, filterTemplate( innerBlocks, keep ) ];
			}
			return attributes ? [ name, attributes ] : [ name ];
		} );

export const getItemVariations = (): ItemVariation[] =>
	[
		{
			name: 'title-date',
			title: __( 'Title and Date', 'newspack-content-blocks' ),
			description: __( 'Headline and publish date.', 'newspack-content-blocks' ),
			icon: title,
			innerBlocks: [ stack( [ [ 'core/post-title', { isLink: true, fontSize: 'medium' } ], postDate( { fontSize: 'small' } ) ] ) ],
		},
		{
			name: 'title-excerpt',
			title: __( 'Title and Excerpt', 'newspack-content-blocks' ),
			description: __( 'Headline and a short summary.', 'newspack-content-blocks' ),
			icon: postExcerpt,
			innerBlocks: [
				stack( [
					[ 'core/post-title', { isLink: true, fontSize: 'large' } ],
					[ 'core/post-excerpt', { excerptLength: 25, showMoreOnNewLine: false } ],
					meta(),
				] ),
			],
		},
		{
			name: 'image-top',
			title: __( 'Image on Top', 'newspack-content-blocks' ),
			description: __( 'Featured image above the headline.', 'newspack-content-blocks' ),
			icon: postFeaturedImage,
			attributes: { layout: { type: 'grid', columnCount: 3, minimumColumnWidth: '12rem' } },
			innerBlocks: [
				stack( [
					[ 'core/post-featured-image', { isLink: true, aspectRatio: '3/2' } ],
					[ 'core/post-title', { isLink: true, fontSize: 'medium' } ],
					meta(),
				] ),
			],
		},
		{
			name: 'image-left',
			title: __( 'Image on Left', 'newspack-content-blocks' ),
			description: __( 'Featured image beside the headline.', 'newspack-content-blocks' ),
			icon: mediaAndText,
			innerBlocks: [
				[
					'core/columns',
					{ style: { spacing: { blockGap: { left: 'var:preset|spacing|40' } } } },
					[
						[ 'core/column', { width: '33.33%' }, [ [ 'core/post-featured-image', { isLink: true, aspectRatio: '3/2' } ] ] ],
						[
							'core/column',
							{ width: '66.66%' },
							[
								stack( [
									[ 'core/post-title', { isLink: true, fontSize: 'large' } ],
									[ 'core/post-excerpt', { excerptLength: 25, showMoreOnNewLine: false } ],
									meta(),
								] ),
							],
						],
					],
				],
			],
		},
		{
			name: 'text-over-image',
			title: __( 'Text over Image', 'newspack-content-blocks' ),
			description: __( 'Headline on top of the featured image.', 'newspack-content-blocks' ),
			icon: cover,
			attributes: { layout: { type: 'grid', columnCount: 2, minimumColumnWidth: '16rem' } },
			innerBlocks: [
				[
					'core/cover',
					{ useFeaturedImage: true, dimRatio: 50, isUserOverlayColor: true, isDark: true, minHeight: 320, contentPosition: 'bottom left' },
					[ stack( [ [ 'core/post-title', { isLink: true, fontSize: 'x-large' } ], meta() ] ) ],
				],
			],
		},
	].map( variation => ( {
		...variation,
		scope: [ 'block' ],
		innerBlocks: filterTemplate( withLabels( variation.innerBlocks as ItemTemplate ), isAllowed ),
	} ) );
