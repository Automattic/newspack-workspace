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
 * Whether an item holds both a Sponsor Byline and a Byline, which shows the
 * sponsors itself, so the Sponsor Byline would repeat them.
 *
 * @param blocks The item's blocks.
 * @return True when the item's Sponsor Byline is left out.
 */
export const isSponsorBylineSuperseded = ( blocks: BlockNode[] ): boolean =>
	hasBlock( blocks, SPONSOR_BYLINE_BLOCK ) && hasBlock( blocks, 'newspack/byline' );
