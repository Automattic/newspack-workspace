export type PostMeta = Record< string, unknown >;

const isSame = ( a: unknown, b: unknown ) => a === b || JSON.stringify( a ) === JSON.stringify( b );

/**
 * The meta a post should be left with in the editor after some of it was saved
 * on its own. The editor keeps edited meta as one object with every key, so a
 * partial save leaves copies of the old values in it, which the next update
 * would write back. Only the values edited since `before` are kept; the rest
 * come from the server.
 *
 * @param edited The post's edited meta, after the save.
 * @param before The meta the edits were made on, with the values that were sent.
 * @param saved  The meta the server returned.
 */
export const settleMeta = ( edited: PostMeta, before: PostMeta, saved: PostMeta ): PostMeta => ( {
	...saved,
	...Object.fromEntries( Object.entries( edited ).filter( ( [ key, value ] ) => ! isSame( value, before[ key ] ) ) ),
} );
