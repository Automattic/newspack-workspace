/**
 * Internal dependencies
 */
import metadata from './block.json';

type Layout = { type?: string; orientation?: string };

export type ItemAttributes = { className?: string; layout?: Layout };

/**
 * Markup core's Separator block saves with the Wide Line style.
 */
export const SEPARATOR_CLASS_NAME = 'wp-block-separator has-alpha-channel-opacity is-style-wide';

/**
 * Whether the item template prints a Separator block between posts: it has the
 * Borders style and stacks its posts. A grid or a row would give the separator
 * a cell or a column of its own.
 *
 * @param attributes Item template attributes.
 */
export const hasSeparators = ( attributes: ItemAttributes = {} ): boolean => {
	if ( ! ( attributes.className ?? '' ).split( /\s+/ ).includes( 'is-style-borders' ) ) {
		return false;
	}
	const layout: Layout = attributes.layout ?? metadata.supports.layout.default;
	const type = layout.type ?? 'default';
	if ( type === 'flex' ) {
		return ( layout.orientation ?? 'horizontal' ) === 'vertical';
	}
	return type === 'default' || type === 'constrained';
};
