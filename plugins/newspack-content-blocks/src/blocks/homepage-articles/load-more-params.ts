/**
 * Most IDs the articles endpoint accepts in exclude_ids.
 */
export const MAX_EXCLUDE_IDS = 1000;

const postIds = ( elements: Iterable< Element > ): string[] =>
	Array.from( elements, el => el.getAttribute( 'data-post-id' ) ?? '' ).filter( id => /^[1-9]\d*$/.test( id ) );

/**
 * Query string a block's Load More request adds to its next URL: the posts shown
 * outside the block, and how many the block shows and which it shows last. The
 * endpoint continues the block's own posts from that count, so the request does
 * not grow as the block loads more.
 *
 * @param blockEl The block's wrapper element.
 * @param doc     Document the block is in.
 */
export const getLoadMoreParams = ( blockEl: Element, doc: Document = document ): string => {
	const ownIds = [ ...new Set( postIds( blockEl.querySelectorAll( '[data-posts] [data-post-id]' ) ) ) ];
	const own = new Set( ownIds );
	const currentPostId =
		( blockEl.querySelector( 'div[data-current-post-id]' ) ?? doc.querySelector( 'div[data-current-post-id]' ) )?.getAttribute(
			'data-current-post-id'
		) ?? '';
	const pageIds = postIds(
		doc.querySelectorAll( "[class^='wp-block-newspack-blocks'] [data-post-id], [class*=' wp-block-newspack-blocks-'] [data-post-id]" )
	);
	const otherIds = [ ...new Set( [ currentPostId, ...pageIds ] ) ]
		.filter( id => /^[1-9]\d*$/.test( id ) && ! own.has( id ) )
		.slice( 0, MAX_EXCLUDE_IDS );

	return [ 'exclude_ids=' + otherIds.join( ',' ), 'shown_count=' + ownIds.length, 'last_shown_id=' + ( ownIds[ ownIds.length - 1 ] ?? 0 ) ].join(
		'&'
	);
};
