/**
 * WordPress dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { createContext, useContext } from '@wordpress/element';

/**
 * Whether the item being rendered is a post whose sponsor replaces its author.
 */
export const HidesAuthorsContext = createContext( false );

const AUTHOR_BLOCKS = [ 'newspack/byline', 'newspack/avatar' ];

type BlockListBlockProps = { name: string; isSelected?: boolean };

/**
 * Filter for `editor.BlockListBlock`: leaves out the Byline and Avatar where the
 * front end leaves them out, so the blocks around them sit as they do there. A
 * selected one stays, so it can still be edited from List View.
 *
 * @param BlockListBlock The block list block component.
 * @return The filtered component.
 */
export const withHiddenAuthors = createHigherOrderComponent(
	BlockListBlock => ( props: BlockListBlockProps ) => {
		const hidesAuthors = useContext( HidesAuthorsContext );
		if ( ! hidesAuthors || props.isSelected || ! AUTHOR_BLOCKS.includes( props.name ) ) {
			return <BlockListBlock { ...props } />;
		}
		return null;
	},
	'withHiddenAuthors'
);
