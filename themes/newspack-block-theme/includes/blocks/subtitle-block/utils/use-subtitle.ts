/**
 * WordPress dependencies
 */
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';

/**
 * The post's subtitle, with its unsaved changes.
 */
export const useSubtitle = ( postId: number ): string =>
	useSelect(
		select => {
			const post = select( coreStore ).getEditedEntityRecord( 'postType', 'post', postId ) as
				| { meta?: Record< string, string | undefined > }
				| false
				| undefined;
			return ( post && post.meta?.[ newspack_block_theme_subtitle_block.post_meta_name ] ) || '';
		},
		[ postId ]
	);
