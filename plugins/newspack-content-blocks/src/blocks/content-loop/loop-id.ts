/**
 * A new ID that tells the Load more route which block on a page to continue.
 */
export const createLoopId = (): string => 'loop-' + Math.random().toString( 36 ).slice( 2, 10 ) + Date.now().toString( 36 );

/**
 * Whether a block needs a new loop ID: it has none, or an earlier block in the
 * editor has the same one, as a duplicated block does.
 *
 * @param loopId         The block's loop ID.
 * @param earlierLoopIds Loop IDs of the blocks before it.
 */
export const needsNewLoopId = ( loopId: string | undefined, earlierLoopIds: string[] ): boolean => ! loopId || earlierLoopIds.includes( loopId );
