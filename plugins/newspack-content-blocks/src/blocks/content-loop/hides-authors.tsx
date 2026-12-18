/**
 * External dependencies
 */
import type { ComponentType } from 'react';

/**
 * WordPress dependencies
 */
import { createContext, useContext } from '@wordpress/element';

/**
 * Whether the item being rendered is a post whose sponsor replaces its author.
 */
export const HidesAuthorsContext = createContext( false );

const AUTHOR_BLOCKS = [ 'newspack/byline', 'newspack/avatar' ];

type BlockListBlockProps = { name: string; isSelected?: boolean; wrapperProps?: { style?: Record< string, unknown > } };

/**
 * Filter for `editor.BlockListBlock`: hides the Byline and Avatar where the
 * front end leaves them out. A selected one stays visible, so it can still be
 * edited from List View.
 *
 * @param BlockListBlock The block list block component.
 * @return The filtered component.
 */
export const withHiddenAuthors = < P extends BlockListBlockProps >( BlockListBlock: ComponentType< P > ) => {
	const WithHiddenAuthors = ( props: P ) => {
		const hidesAuthors = useContext( HidesAuthorsContext );
		if ( ! hidesAuthors || props.isSelected || ! AUTHOR_BLOCKS.includes( props.name ) ) {
			return <BlockListBlock { ...props } />;
		}
		const wrapperProps = { ...props.wrapperProps, style: { ...props.wrapperProps?.style, display: 'none' } };
		return <BlockListBlock { ...props } wrapperProps={ wrapperProps } />;
	};
	return WithHiddenAuthors;
};
