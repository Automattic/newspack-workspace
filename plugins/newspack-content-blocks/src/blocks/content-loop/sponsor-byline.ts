export const SPONSOR_BYLINE_BLOCK = 'newspack-blocks/content-loop-sponsor-byline';

export type BylineSponsor = {
	name: string;
	url: string;
	byline: string;
	logo: { src: string; width: number; height: number } | null;
};

export type SponsorBylineData = { show_authors: boolean; sponsors: BylineSponsor[] };

export type LoopPostSponsorByline = { newspack_sponsor_byline?: SponsorBylineData | null };

type BlockNode = { name: string; innerBlocks?: BlockNode[] };

export const hasSponsorBylineData = ( post?: LoopPostSponsorByline ): boolean => Boolean( post ) && 'newspack_sponsor_byline' in ( post as object );

export const getSponsorByline = ( post?: LoopPostSponsorByline ): SponsorBylineData | null =>
	post?.newspack_sponsor_byline?.sponsors?.length ? post.newspack_sponsor_byline : null;

const hasBlock = ( blocks: BlockNode[], name: string ): boolean =>
	blocks.some( block => block.name === name || hasBlock( block.innerBlocks ?? [], name ) );

/**
 * Whether the Byline can show a post's sponsors: newspack-plugin registers the
 * `newspack_byline_sponsors` REST field only when a sponsorship plugin gives them.
 *
 * @param record The post's REST record.
 * @return True when the record carries the field.
 */
export const canBylineShowSponsors = ( record?: object | null ): boolean => Boolean( record ) && 'newspack_byline_sponsors' in ( record as object );

/**
 * Whether an item holds both a Sponsor Byline and a Byline that shows the
 * sponsors itself, so the Sponsor Byline would repeat them.
 *
 * @param blocks                The item's blocks.
 * @param bylineCanShowSponsors Whether the Byline can show sponsors.
 * @return True when the item's Sponsor Byline is left out.
 */
export const isSponsorBylineSuperseded = ( blocks: BlockNode[], bylineCanShowSponsors: boolean ): boolean =>
	bylineCanShowSponsors && hasBlock( blocks, SPONSOR_BYLINE_BLOCK ) && hasBlock( blocks, 'newspack/byline' );
