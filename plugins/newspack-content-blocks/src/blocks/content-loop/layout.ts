/**
 * Internal dependencies
 */
import metadata from './block.json';

export const PARENT_BLOCK = 'newspack-blocks/content-loop';
export const ITEM_BLOCK = 'newspack-blocks/content-loop-item';
const LOAD_MORE_BLOCK = 'newspack-blocks/content-loop-load-more';
export const PATTERN_CATEGORY = 'newspack-content-loop-v2';

export type LayoutBlock = {
	clientId?: string;
	name: string;
	attributes: Record< string, unknown >;
	innerBlocks: LayoutBlock[];
};

export type LayoutPattern = {
	name: string;
	title: string;
	blocks?: LayoutBlock[];
	blockTypes?: string[];
	categories?: string[];
	viewportWidth?: number;
};

const OWN_ATTRIBUTES = Object.keys( metadata.attributes );

// A pattern's `metadata` names the pattern it came from, which would make the
// editor treat the whole loop as an inserted pattern.
const KEPT_ATTRIBUTES = [ ...OWN_ATTRIBUTES, 'metadata', 'lock' ];

/**
 * Whether the loop has an item template with blocks in it. Until it does, the
 * block offers the layout picker.
 */
export const hasItemLayout = ( innerBlocks: Pick< LayoutBlock, 'name' | 'innerBlocks' >[] ): boolean =>
	innerBlocks.some( block => block.name === ITEM_BLOCK && block.innerBlocks.length > 0 );

export const findLoops = ( blocks: LayoutBlock[] ): LayoutBlock[] =>
	blocks.flatMap( block => ( block.name === PARENT_BLOCK ? [ block ] : findLoops( block.innerBlocks ?? [] ) ) );

/**
 * Whether the pattern is one Content Loop, so picking it changes this loop
 * only. Other layouts replace the loop with the pattern's blocks.
 */
export const isSingleLoopPattern = ( pattern: LayoutPattern ): boolean => pattern.blocks?.length === 1 && pattern.blocks[ 0 ].name === PARENT_BLOCK;

// The Homepage Posts patterns share the category so the inserter lists them
// together, but they are page sections rather than layouts for one block.
const HOMEPAGE_POSTS_PREFIX = 'newspack/homepage-posts-';

/**
 * Patterns the layout picker offers: those made for the Content Loop that hold
 * one or more loops, such as a lead story beside a numbered list.
 */
export const getLayoutPatterns = ( patterns: LayoutPattern[] ): LayoutPattern[] =>
	patterns.filter(
		pattern =>
			! pattern.name.startsWith( HOMEPAGE_POSTS_PREFIX ) &&
			( pattern.blockTypes?.includes( PARENT_BLOCK ) || pattern.categories?.includes( PATTERN_CATEGORY ) ) &&
			findLoops( pattern.blocks ?? [] ).length > 0
	);

/**
 * How many stories a layout shows, across all of its loops.
 */
export const getStoryCount = ( pattern: LayoutPattern ): number =>
	findLoops( pattern.blocks ?? [] ).reduce(
		( total, loop ) =>
			total + ( typeof loop.attributes?.postsToShow === 'number' ? loop.attributes.postsToShow : metadata.attributes.postsToShow.default ),
		0
	);

/**
 * Attributes to set when a layout pattern is applied. The loop keeps its query,
 * loop ID and metadata; the pattern brings its look (alignment, colors, spacing).
 * A loop that had no layout yet also takes the pattern's number of posts,
 * since that number is part of how the layout reads. A single-story layout
 * always does, as it is only a design for one post, and a loop left at one
 * post takes the new layout's number, so leaving a single-story layout
 * doesn't strand a grid on one post.
 */
export const getLayoutAttributes = (
	current: Record< string, unknown >,
	pattern: Record< string, unknown >,
	{ isFirstLayout }: { isFirstLayout: boolean }
): Record< string, unknown > => {
	const attributes: Record< string, unknown > = {};
	Object.keys( current ).forEach( key => {
		if ( ! KEPT_ATTRIBUTES.includes( key ) ) {
			attributes[ key ] = undefined;
		}
	} );
	Object.keys( pattern ).forEach( key => {
		if ( ! KEPT_ATTRIBUTES.includes( key ) ) {
			attributes[ key ] = pattern[ key ];
		}
	} );
	if ( typeof pattern.postsToShow === 'number' && ( isFirstLayout || pattern.postsToShow === 1 || current.postsToShow === 1 ) ) {
		attributes.postsToShow = pattern.postsToShow;
	}
	return attributes;
};

/**
 * Inner blocks with the item template swapped for a new one, in the same place.
 * Other blocks, such as a section heading, stay.
 */
export const withItem = < T extends { name: string } >( innerBlocks: T[], item: T ): T[] => {
	const index = innerBlocks.findIndex( block => block.name === ITEM_BLOCK );
	if ( index < 0 ) {
		return [ ...innerBlocks, item ];
	}
	return [ ...innerBlocks.slice( 0, index ), item, ...innerBlocks.slice( index + 1 ) ];
};

/**
 * A layout's blocks with the loop's own Load more block last, since the
 * Pagination setting depends on it and the front end prints it after the posts.
 * A Load more block the layout brings is dropped.
 */
export const withLoadMore = < T extends { name: string } >( layoutBlocks: T[], currentBlocks: T[] ): T[] => [
	...layoutBlocks.filter( block => block.name !== LOAD_MORE_BLOCK ),
	...currentBlocks.filter( block => block.name === LOAD_MORE_BLOCK ),
];

/**
 * A layout's blocks with its first loop swapped for what `replaceLoop` returns.
 */
export const withFirstLoop = < T extends LayoutBlock >( blocks: T[], replaceLoop: ( loop: T ) => T ): T[] => {
	let isReplaced = false;
	const visit = ( list: T[] ): T[] =>
		list.map( block => {
			if ( isReplaced ) {
				return block;
			}
			if ( block.name === PARENT_BLOCK ) {
				isReplaced = true;
				return replaceLoop( block );
			}
			return { ...block, innerBlocks: visit( ( block.innerBlocks ?? [] ) as T[] ) };
		} );
	return visit( blocks );
};

/**
 * A pattern's top-level block without the `metadata` the editor adds to name
 * the pattern it came from, which would make it treat the inserted blocks as
 * one pattern to edit as a whole.
 */
export const withoutPatternMetadata = < T extends LayoutBlock >( block: T, pattern: LayoutPattern ): T => {
	const { patternName, categories, name, ...rest } = ( block.attributes?.metadata ?? {} ) as Record< string, unknown >;
	if ( patternName !== pattern.name ) {
		return block;
	}
	const kept = name === undefined || name === pattern.title ? rest : { ...rest, name };
	return { ...block, attributes: { ...block.attributes, metadata: Object.keys( kept ).length ? kept : undefined } };
};
