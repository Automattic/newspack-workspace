/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

/**
 * A sponsor as the `newspack_sponsor_byline` REST field describes it.
 */
export type BylineSponsor = {
	name: string;
	url: string;
	byline: string;
	logo: { src: string; width: number; height: number } | null;
};

/**
 * The sponsor byline of a post: null when the post has no native sponsors.
 */
export type SponsorByline = {
	show_authors: boolean;
	sponsors: BylineSponsor[];
} | null;

/**
 * Read the post's sponsor byline from the `newspack_sponsor_byline` REST field.
 *
 * @param postId   Post ID.
 * @param postType Post type.
 * @param enabled  Whether the block shows sponsors at all.
 * @return The sponsor byline, or null.
 */
export function useSponsorByline( postId: number | undefined, postType: string | undefined, enabled: boolean ): SponsorByline {
	return useSelect(
		select => {
			if ( ! enabled || ! postId || ! postType ) {
				return null;
			}
			const record = select( coreStore ).getEditedEntityRecord( 'postType', postType, postId ) as {
				newspack_sponsor_byline?: SponsorByline;
			} | null;
			const sponsorByline = record?.newspack_sponsor_byline;
			return sponsorByline?.sponsors?.length ? sponsorByline : null;
		},
		[ postId, postType, enabled ]
	);
}
