/* eslint-disable @typescript-eslint/no-explicit-any */

/**
 * WordPress dependencies
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import { select as selectFromPage } from '@wordpress/data';

/**
 * Whether a block renders in the page's own block editor, such as the editor
 * canvas, rather than in a BlockPreview, which renders into a sub-registry
 * with a block-editor store of its own.
 *
 * @param registry The data registry the block renders in.
 */
export const isInPageEditor = ( registry: any ): boolean => registry.select( blockEditorStore ) === selectFromPage( blockEditorStore );

/**
 * Whether a Content Loop renders inside a block preview, such as an inserter
 * or pattern preview or the layout picker, and so shows sample stories.
 *
 * `isPreviewMode` alone is not enough: the Site Editor's view canvas and the
 * editor's Revisions mode set it on the page's own block editor, where the
 * loop is a placed block. Site Editor template thumbnails are BlockPreviews of
 * placed blocks too, but they render under an editor provider that is itself
 * in preview mode.
 *
 * @param registry The data registry the block renders in.
 */
export const isSamplePreview = ( registry: any ): boolean => {
	if ( ! registry.select( blockEditorStore )?.getSettings()?.isPreviewMode || isInPageEditor( registry ) ) {
		return false;
	}
	return ! registry.select( 'core/editor' )?.getEditorSettings?.()?.isPreviewMode;
};
