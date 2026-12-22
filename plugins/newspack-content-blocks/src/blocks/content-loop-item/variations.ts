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

/**
 * Space under a featured image that stacks above the text, as v1 leaves it.
 */
export const IMAGE_SPACING = { margin: { bottom: 'var:preset|spacing|30' } };

/**
 * Space between a featured image column and the text beside it, as v1 leaves it.
 */
export const MEDIA_COLUMN_GAP = 'var:preset|spacing|30';

/**
 * Space between the author and the date under it. This equals v1's custom
 * spacing step, which has no preset. It stays a literal length because the
 * custom property exists only in Newspack Block Theme, and WordPress drops a
 * block gap that is a var() with a fallback.
 */
export const BYLINE_STACK_GAP = '0.25rem';

/**
 * The byline as v1 prints it: the author over the date, with the avatar beside
 * them when there is one. The blocks stay unlocked, so a publisher can still
 * put the date on the author's line.
 *
 * @param byline                 Sponsor byline, byline and date blocks, top to bottom.
 * @param options                Group settings.
 * @param options.fontSize       Font size preset of the byline.
 * @param options.justifyContent Horizontal alignment, when the text is aligned.
 * @param options.avatar         Whether the avatar shows beside the byline.
 * @param options.avatarSize     Avatar size in pixels. Defaults to the Avatar block's own size.
 */
export const bylineGroup = (
	byline: ItemTemplate,
	{
		fontSize = 'small',
		justifyContent,
		avatar = true,
		avatarSize,
	}: { fontSize?: string; justifyContent?: string; avatar?: boolean; avatarSize?: number } = {}
): ItemTemplateEntry => {
	const stacked: Record< string, unknown > = {
		layout: { type: 'flex', orientation: 'vertical', ...( justifyContent ? { justifyContent } : {} ) },
		style: { spacing: { blockGap: BYLINE_STACK_GAP } },
	};
	if ( ! avatar ) {
		return [ 'core/group', { ...stacked, fontSize }, byline ];
	}
	return [
		'core/group',
		{
			layout: { type: 'flex', flexWrap: 'nowrap', verticalAlignment: 'center', ...( justifyContent ? { justifyContent } : {} ) },
			style: { spacing: { blockGap: 'var:preset|spacing|20' } },
			fontSize,
		},
		[ avatarSize ? [ 'newspack/avatar', { size: avatarSize } ] : [ 'newspack/avatar' ], [ 'core/group', stacked, byline ] ],
	];
};

const meta = ( fontSize = 'small' ): ItemTemplateEntry => bylineGroup( [ [ 'newspack/byline' ], postDate() ], { fontSize } );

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
					[ 'core/post-featured-image', { isLink: true, aspectRatio: '3/2', style: { spacing: IMAGE_SPACING } } ],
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
					{ style: { spacing: { blockGap: { left: MEDIA_COLUMN_GAP }, margin: { bottom: '0' } } } },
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
