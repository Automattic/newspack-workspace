/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

export const LOAD_MORE_BLOCK = 'newspack-blocks/content-loop-load-more';

type Template = [ string, Record< string, unknown >, Template[]? ];

/**
 * The Load more block's inner blocks: one Buttons block holding one Button
 * block printed as a `<button>`, so readers activate it with the keyboard like
 * any button and the theme's button styles apply.
 *
 * @param text Button text. Defaults to "Load more posts".
 */
export const getLoadMoreTemplate = ( text?: string ): Template[] => [
	[ 'core/buttons', {}, [ [ 'core/button', { tagName: 'button', text: text || __( 'Load more posts', 'newspack-content-blocks' ) } ] ] ],
];

/**
 * The Load more block, with its inner blocks, as a block template entry. It
 * can't be moved because the front end always prints it after the posts.
 *
 * @param text Button text. Defaults to "Load more posts".
 */
export const getLoadMoreBlockTemplate = ( text?: string ): Template => [ LOAD_MORE_BLOCK, { lock: { move: true } }, getLoadMoreTemplate( text ) ];
