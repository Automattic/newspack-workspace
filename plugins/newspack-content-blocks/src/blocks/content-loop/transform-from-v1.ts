/**
 * WordPress dependencies
 */
import { createBlock, createBlocksFromInnerBlocksTemplate } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { ITEM_BLOCK, PARENT_BLOCK } from './layout';
import {
	bylineGroup,
	filterTemplate,
	IMAGE_SPACING,
	MEDIA_COLUMN_GAP,
	postDate,
	stack,
	type ItemTemplate,
	type ItemTemplateEntry,
} from '../content-loop-item/variations';
import { getLoadMoreBlockTemplate } from '../content-loop-load-more/template';

type Attributes = Record< string, unknown >;

export type V1Attributes = Partial< HomepageArticlesAttributes > & {
	align?: string;
	textColor?: string;
	customTextColor?: string;
	metadata?: Attributes;
	lock?: Attributes;
};

export const QUERY_ATTRIBUTES = [
	'postType',
	'postsToShow',
	'authors',
	'categories',
	'categoryJoinType',
	'includeSubcategories',
	'tags',
	'customTaxonomies',
	'tagExclusions',
	'categoryExclusions',
	'customTaxonomyExclusions',
	'specificPosts',
	'specificMode',
	'contextualMode',
	'hideOnPaged',
	'stickyFirst',
	'includedPostStatuses',
	'deduplicate',
	'moreButton',
	'infiniteScroll',
] as const;

const TITLE_FONT_SIZES: Record< number, string > = {
	1: 'x-small',
	2: 'small',
	3: 'medium',
	4: 'large',
	5: 'x-large',
	6: 'xx-large',
	7: 'xxx-large',
	8: 'xxxx-large',
	9: 'xxxxx-large',
	10: 'xxxxxx-large',
};

const TEXT_FONT_SIZES: Record< number, string > = {
	1: 'x-small',
	2: 'small',
	3: 'small',
	4: 'small',
	7: 'large',
	8: 'large',
	9: 'x-large',
	10: 'x-large',
};

const ASPECT_RATIOS: Record< string, string > = {
	landscape: '4/3',
	portrait: '3/4',
	square: '1',
};

const IMAGE_WIDTHS: Record< number, number > = { 1: 25, 2: 33.33, 3: 50, 4: 75 };

const GRID_GAPS: Record< number, string > = {
	1: 'var:preset|spacing|20',
	2: 'var:preset|spacing|30',
	3: 'var:preset|spacing|50',
};

/**
 * Size of the avatar v1 shows beside a byline without a date.
 */
const UNDATED_AVATAR_SIZE = 24;

const BORDERS_GAP = 'var:preset|spacing|30';

const INHERIT_LINK_COLOR = { elements: { link: { color: { text: 'inherit' } } } };

const JUSTIFY: Record< string, string > = { left: 'left', center: 'center', right: 'right' };

const withStyle = ( attributes: Attributes, style: Attributes ): Attributes => {
	const current = ( attributes.style as Attributes ) ?? {};
	const merged: Attributes = { ...current };
	Object.entries( style ).forEach( ( [ key, value ] ) => {
		merged[ key ] = { ...( ( current[ key ] as Attributes ) ?? {} ), ...( value as Attributes ) };
	} );
	return { ...attributes, style: merged };
};

const INHERIT_TEXT_COLOR = { color: { text: 'inherit' }, ...INHERIT_LINK_COLOR };

/**
 * Whether a v1 block converts without losing content. v2 has no block for the
 * full post content.
 *
 * @param attributes v1 block attributes.
 */
export const canConvertFromV1 = ( attributes: V1Attributes ): boolean => ! attributes.showFullContent;

const getClassNames = ( className = '' ): { borders: boolean; rest: string } => {
	const names = className.split( /\s+/ ).filter( Boolean );
	return {
		borders: names.includes( 'is-style-borders' ),
		rest: names.filter( name => ! name.startsWith( 'is-style-' ) ).join( ' ' ),
	};
};

/**
 * The text of one item, top to bottom, as v1 prints it.
 */
const getTextBlocks = ( attributes: V1Attributes, overImage: boolean ): ItemTemplate => {
	const tinted = Boolean( attributes.textColor || attributes.customTextColor );
	const inherits = overImage || tinted;
	const textAlign = attributes.textAlign && JUSTIFY[ attributes.textAlign ] ? attributes.textAlign : '';
	const align = ( entryAttributes: Attributes ): Attributes =>
		textAlign ? withStyle( entryAttributes, { typography: { textAlign } } ) : entryAttributes;
	const onImage = ( entryAttributes: Attributes ): Attributes => ( inherits ? withStyle( entryAttributes, INHERIT_LINK_COLOR ) : entryAttributes );
	const typeScale = attributes.typeScale ?? 4;
	const showFullContent = Boolean( attributes.showFullContent );
	const textSize = TEXT_FONT_SIZES[ typeScale ] ? { fontSize: TEXT_FONT_SIZES[ typeScale ] } : {};

	const blocks: ItemTemplate = [ [ 'newspack-blocks/content-loop-sponsor', align( {} ) ] ];
	if ( attributes.showCategory ) {
		blocks.push( [ 'newspack-blocks/content-loop-category', onImage( align( {} ) ) ] );
	}
	if ( attributes.showTagLabels ?? true ) {
		blocks.push( [ 'newspack-blocks/content-loop-tag-labels', onImage( align( {} ) ) ] );
	}
	blocks.push( [
		'core/post-title',
		onImage(
			align( {
				isLink: true,
				fontSize: TITLE_FONT_SIZES[ typeScale ] ?? 'large',
				...( attributes.sectionHeader ? { level: 3 } : {} ),
			} )
		),
	] );
	if ( attributes.showSubtitle ) {
		blocks.push( [ 'newspack-block-theme/article-subtitle', align( {} ) ] );
	}
	if ( ( attributes.showExcerpt ?? true ) && ! showFullContent ) {
		blocks.push( [ 'core/post-excerpt', align( { excerptLength: attributes.excerptLength ?? 55, showMoreOnNewLine: false, ...textSize } ) ] );
	}
	if ( attributes.showReadMore && ! showFullContent ) {
		const readMore = align( { content: attributes.readMoreLabel || '', ...textSize } );
		blocks.push( [ 'core/read-more', inherits ? withStyle( readMore, { color: { text: 'inherit' } } ) : readMore ] );
	}

	const showAuthor = attributes.showAuthor ?? true;
	const byline: ItemTemplate = showAuthor ? [ [ 'newspack/byline', inherits ? { style: INHERIT_TEXT_COLOR } : {} ] ] : [];
	const showDate = attributes.showDate ?? true;
	if ( showDate ) {
		byline.push( postDate( inherits ? { style: INHERIT_TEXT_COLOR } : {} ) );
	}
	const justifyContent = textAlign ? JUSTIFY[ textAlign ] : undefined;
	const metaSize = typeScale <= 3 ? 'x-small' : 'small';
	if ( byline.length ) {
		blocks.push(
			bylineGroup( byline, {
				fontSize: metaSize,
				justifyContent,
				avatar: showAuthor && ( attributes.showAvatar ?? true ),
				avatarSize: showDate ? undefined : UNDATED_AVATAR_SIZE,
			} )
		);
	}
	return blocks;
};

const getImageBlocks = ( attributes: V1Attributes, above = false ): ItemTemplate => {
	const tinted = Boolean( attributes.textColor || attributes.customTextColor );
	const shape = attributes.imageShape ?? 'landscape';
	const image: ItemTemplateEntry = [
		'core/post-featured-image',
		{
			isLink: true,
			...( ASPECT_RATIOS[ shape ] ? { aspectRatio: ASPECT_RATIOS[ shape ] } : {} ),
			...( above ? { style: { spacing: IMAGE_SPACING } } : {} ),
		},
	];
	return attributes.showCaption || attributes.showCredit
		? [ image, [ 'newspack/featured-image-caption', tinted ? { style: INHERIT_TEXT_COLOR } : {} ] ]
		: [ image ];
};

/**
 * The item template's inner blocks for a v1 block's display settings.
 */
export const getItemTemplateFromV1 = ( attributes: V1Attributes ): ItemTemplate => {
	const showImage = attributes.showImage ?? true;
	const position = attributes.mediaPosition ?? 'top';

	if ( showImage && position === 'behind' ) {
		const minHeight = attributes.minHeight ?? 0;
		return [
			[
				'core/cover',
				{
					useFeaturedImage: true,
					dimRatio: 50,
					isUserOverlayColor: true,
					isDark: true,
					contentPosition: 'bottom left',
					...( minHeight > 0 ? { minHeight, minHeightUnit: 'vh' } : {} ),
					style: { elements: { heading: { color: { text: 'inherit' } } } },
				},
				[ stack( getTextBlocks( attributes, true ) ) ],
			],
		];
	}

	if ( showImage && ( position === 'left' || position === 'right' ) ) {
		const imageWidth = IMAGE_WIDTHS[ attributes.imageScale ?? 3 ] ?? 50;
		const imageColumn: ItemTemplateEntry = [ 'core/column', { width: `${ imageWidth }%` }, getImageBlocks( attributes ) ];
		const textColumn: ItemTemplateEntry = [
			'core/column',
			{ width: `${ Math.round( ( 100 - imageWidth ) * 100 ) / 100 }%` },
			[ stack( getTextBlocks( attributes, false ) ) ],
		];
		return [
			[
				'core/columns',
				{
					isStackedOnMobile: Boolean( attributes.mobileStack ),
					style: { spacing: { blockGap: { left: MEDIA_COLUMN_GAP }, margin: { bottom: '0' } } },
				},
				position === 'left' ? [ imageColumn, textColumn ] : [ textColumn, imageColumn ],
			],
		];
	}

	return [ stack( [ ...( showImage ? getImageBlocks( attributes, true ) : [] ), ...getTextBlocks( attributes, false ) ] ) ];
};

/**
 * The item template's own attributes: grid or list, and the Borders style. A
 * list stacks its posts, and with Borders puts a Separator block between them;
 * a grid has no separators, so it drops Borders.
 */
export const getItemAttributesFromV1 = ( attributes: V1Attributes ): Attributes => {
	const itemAttributes: Attributes = {};
	if ( attributes.postLayout === 'grid' ) {
		const columnCount = attributes.columns ?? 3;
		itemAttributes.layout = { type: 'grid', columnCount, minimumColumnWidth: columnCount > 3 ? '8rem' : '12rem' };
		itemAttributes.style = { spacing: { blockGap: GRID_GAPS[ attributes.colGap ?? 3 ] ?? GRID_GAPS[ 3 ] } };
		return itemAttributes;
	}
	if ( getClassNames( attributes.className ).borders ) {
		itemAttributes.className = 'is-style-borders';
		itemAttributes.style = { spacing: { blockGap: BORDERS_GAP } };
	}
	return itemAttributes;
};

/**
 * The parent block's attributes: the query, as is, and the block's own
 * alignment, class names and text color.
 */
export const getParentAttributesFromV1 = ( attributes: V1Attributes ): Attributes => {
	const parentAttributes: Attributes = {};
	QUERY_ATTRIBUTES.forEach( key => {
		if ( attributes[ key ] !== undefined ) {
			parentAttributes[ key ] = attributes[ key ];
		}
	} );
	if ( attributes.align ) {
		parentAttributes.align = attributes.align;
	}
	const { rest } = getClassNames( attributes.className );
	if ( rest ) {
		parentAttributes.className = rest;
	}
	if ( attributes.metadata?.name || attributes.metadata?.noteId ) {
		parentAttributes.metadata = {
			...( attributes.metadata.name ? { name: attributes.metadata.name } : {} ),
			...( attributes.metadata.noteId ? { noteId: attributes.metadata.noteId } : {} ),
		};
	}
	if ( attributes.lock ) {
		parentAttributes.lock = attributes.lock;
	}
	if ( attributes.textColor ) {
		parentAttributes.textColor = attributes.textColor;
	} else if ( attributes.customTextColor ) {
		parentAttributes.style = { color: { text: attributes.customTextColor } };
	}
	return parentAttributes;
};

/**
 * Everything a v2 block needs to stand in for a v1 block: the parent's
 * attributes, and its inner blocks as a template: an optional heading above the
 * item template, and the Load more block below it when v1 had a Load more
 * button, with v1's button text.
 *
 * @param attributes v1 block attributes.
 * @param keep       Whether a block in the item is kept. By default, blocks this site lacks are left out.
 */
export const getV2BlockFromV1 = (
	attributes: V1Attributes,
	keep?: ( name: string ) => boolean
): { attributes: Attributes; innerBlocks: ItemTemplate } => {
	const heading: ItemTemplate = attributes.sectionHeader
		? [ [ 'core/heading', { content: attributes.sectionHeader, fontSize: 'medium', style: { typography: { fontWeight: '400' } } } ] ]
		: [];
	return {
		attributes: getParentAttributesFromV1( attributes ),
		innerBlocks: [
			...heading,
			[ ITEM_BLOCK, getItemAttributesFromV1( attributes ), filterTemplate( getItemTemplateFromV1( attributes ), keep ) ],
			...( attributes.moreButton ? [ getLoadMoreBlockTemplate( attributes.moreButtonText ) as ItemTemplateEntry ] : [] ),
		],
	};
};

/**
 * Convert a v1 Content Loop block to a v2 one.
 *
 * @param attributes v1 block attributes.
 */
export const transformFromV1 = ( attributes: V1Attributes ) => {
	const { attributes: parentAttributes, innerBlocks } = getV2BlockFromV1( attributes );
	return createBlock( PARENT_BLOCK, parentAttributes, createBlocksFromInnerBlocksTemplate( innerBlocks as never ) );
};
