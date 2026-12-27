/**
 * Internal dependencies
 */
import type { InserterPost } from './utils';

/** The subset of `core`-store selectors this lookup uses. */
interface CoreDataSelectors {
	getEntityRecords: ( kind: string, name: string, query?: object ) => InserterPost[] | null | undefined;
	hasFinishedResolution: ( selectorName: string, args: unknown[] ) => boolean;
}

type DataSelect = ( storeName: string ) => CoreDataSelectors;

/**
 * Posts for a block's automatic query, and whether that query is still loading.
 *
 * The resolution is looked up with the same arguments as the records, so the two stay
 * keyed on one request. A failed request also has no records, but it has finished, so it
 * reads as empty rather than loading.
 *
 * @param select   Data registry `select`.
 * @param postType Post type slug.
 * @param query    `getEntityRecords` query args.
 * @return Posts, empty while loading, and whether the query is still loading.
 */
export const selectAutoPosts = ( select: DataSelect, postType: string, query: object ): { posts: InserterPost[]; isLoading: boolean } => {
	const { getEntityRecords, hasFinishedResolution } = select( 'core' );
	const records = getEntityRecords( 'postType', postType, query );

	return {
		posts: records || [],
		isLoading: ! records && ! hasFinishedResolution( 'getEntityRecords', [ 'postType', postType, query ] ),
	};
};
