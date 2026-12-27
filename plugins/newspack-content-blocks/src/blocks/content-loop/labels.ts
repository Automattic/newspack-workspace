export type TagLabel = { flag?: string; link?: string };

export type LoopPostLabels = {
	newspack_post_sponsors?: { flag?: string }[] | false;
	newspack_sponsors_show_categories?: boolean;
	newspack_category_info?: string;
	newspack_tag_labels?: TagLabel[] | false;
};

export const hasLabelData = ( post?: LoopPostLabels ): boolean => Boolean( post ) && 'newspack_post_sponsors' in ( post as object );

export const getSponsorFlag = ( post?: LoopPostLabels ): string => ( post?.newspack_post_sponsors || [] )[ 0 ]?.flag || '';

export const getCategoryLabel = ( post?: LoopPostLabels ): string => {
	if ( ( post?.newspack_post_sponsors || [] ).length && ! post?.newspack_sponsors_show_categories ) {
		return '';
	}
	return post?.newspack_category_info || '';
};

export const getTagLabels = ( post?: LoopPostLabels ): TagLabel[] => ( post?.newspack_tag_labels || [] ).filter( label => Boolean( label?.flag ) );
