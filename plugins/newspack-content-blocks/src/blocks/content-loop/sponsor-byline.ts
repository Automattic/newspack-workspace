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

export const replacesAuthors = ( post?: LoopPostSponsorByline ): boolean => {
	const sponsorByline = getSponsorByline( post );
	return Boolean( sponsorByline ) && ! sponsorByline?.show_authors;
};

export const hasSponsorBylineBlock = ( blocks: BlockNode[] ): boolean =>
	blocks.some( block => block.name === SPONSOR_BYLINE_BLOCK || hasSponsorBylineBlock( block.innerBlocks ?? [] ) );
