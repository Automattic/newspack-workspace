/* globals newspack_block_theme_subtitle_block */

/**
 * Newspack dependencies
 */
import colors from 'newspack-colors';

/**
 * WordPress dependencies
 */
import { registerBlockType, type BlockConfiguration } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';
import { title as icon } from '@wordpress/icons';
import { useEntityProp } from '@wordpress/core-data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import { canInsertSubtitle } from './utils/can-insert';

const EditComponent = ( { context: { postType, postId } = {} }: { context?: { postType?: string; postId?: number } } ) => {
	const blockProps = useBlockProps();
	// `postType` is cast to `string`: `useEntityProp()` requires it, and this block's `usesContext`
	// (block.json) means the block editor always provides it once the block is actually rendered
	// in a post/template context -- the `= {}` default above only covers the (context-less) case
	// where this Edit component is instantiated outside that flow.
	const [ postMeta = {} ] = useEntityProp( 'postType', postType as string, 'meta', postId );
	const subtitle = postMeta[ newspack_block_theme_subtitle_block.post_meta_name ]?.trim() || __( 'Article subtitle', 'newspack-block-theme' );
	return <p { ...blockProps }>{ subtitle }</p>;
};

const blockData = {
	// block.json's untranslated title comes first so the translated one below wins.
	...( metadata as BlockConfiguration ),
	title: __( 'Article Subtitle', 'newspack-block-theme' ),
	icon: {
		src: icon,
		foreground: colors[ 'primary-400' ],
	},
	edit: EditComponent,
};

registerBlockType( metadata.name, blockData );

addFilter( 'blockEditor.__unstableCanInsertBlockType', 'newspack-block-theme/article-subtitle', canInsertSubtitle );
