/**
 * WordPress dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { createContext, useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { SPONSOR_BYLINE_BLOCK } from './sponsor-byline';

/**
 * Whether the item being rendered leaves its Sponsor Byline out, because its Byline shows the sponsors.
 */
export const HidesSponsorBylineContext = createContext( false );

type BlockListBlockProps = { name: string; isSelected?: boolean };

/**
 * Filter for `editor.BlockListBlock`: leaves out a Sponsor Byline where the
 * front end leaves it out. A selected one stays, so it can still be removed
 * from List View.
 *
 * @param BlockListBlock The block list block component.
 * @return The filtered component.
 */
export const withHiddenSponsorByline = createHigherOrderComponent(
	BlockListBlock => ( props: BlockListBlockProps ) => {
		const hidesSponsorByline = useContext( HidesSponsorBylineContext );
		if ( ! hidesSponsorByline || props.isSelected || props.name !== SPONSOR_BYLINE_BLOCK ) {
			return <BlockListBlock { ...props } />;
		}
		return null;
	},
	'withHiddenSponsorByline'
);
