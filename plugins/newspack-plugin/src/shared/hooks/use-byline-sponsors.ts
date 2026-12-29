/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

export type BylineSponsor = {
	name: string;
	url: string;
	byline: string;
	logo: { src: string; width: number; height: number } | null;
};

export type BylineSponsors = {
	show_authors: boolean;
	sponsors: BylineSponsor[];
};

/**
 * Whether the post's sponsors stand in for its authors.
 *
 * @param sponsors The post's byline sponsors.
 * @return True when the sponsors replace the authors.
 */
export const sponsorsReplaceAuthors = ( sponsors: BylineSponsors | null ): boolean => Boolean( sponsors ) && ! sponsors?.show_authors;

/**
 * Hook to get the sponsors a post's byline shows, from the post's saved REST record.
 *
 * @param postId   Post ID.
 * @param postType Post type.
 * @return The post's byline sponsors, or null when it has none.
 */
export function useBylineSponsors( postId: number | null | undefined, postType: string | undefined ): BylineSponsors | null {
	return useSelect(
		select => {
			if ( ! postId || ! postType ) {
				return null;
			}
			const record = select( coreStore ).getEditedEntityRecord( 'postType', postType, postId ) as {
				newspack_byline_sponsors?: BylineSponsors | null;
			} | null;
			const sponsors = record?.newspack_byline_sponsors;
			return sponsors?.sponsors?.length ? sponsors : null;
		},
		[ postId, postType ]
	);
}
