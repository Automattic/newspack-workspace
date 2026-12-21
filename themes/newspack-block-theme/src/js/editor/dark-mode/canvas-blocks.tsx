/**
 * WordPress dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { getDarkWrapperProps, type ColorAttributes } from './block-colors';
import { getColorRowSupport } from './block-support';

type BlockListBlockProps = {
	name: string;
	attributes: ColorAttributes;
	wrapperProps?: { className?: string; style?: Record< string, unknown >; [ key: string ]: unknown };
	[ key: string ]: unknown;
};

/**
 * Give blocks in the canvas the classes and custom properties that the front
 * end adds when it renders them.
 */
export const addCanvasClasses = () =>
	addFilter(
		'editor.BlockListBlock',
		'newspack-block-theme/dark-mode-classes',
		createHigherOrderComponent(
			( BlockListBlock: React.ComponentType< BlockListBlockProps > ) => ( props: BlockListBlockProps ) => {
				const { name, attributes, wrapperProps } = props;
				const { className, style } = getDarkWrapperProps( name, attributes, !! getColorRowSupport( name ) );
				if ( ! className ) {
					return <BlockListBlock { ...props } />;
				}
				return (
					<BlockListBlock
						{ ...props }
						wrapperProps={ {
							...wrapperProps,
							className: [ wrapperProps?.className, className ].filter( Boolean ).join( ' ' ),
							style: { ...wrapperProps?.style, ...style },
						} }
					/>
				);
			},
			'withDarkClasses'
		)
	);
