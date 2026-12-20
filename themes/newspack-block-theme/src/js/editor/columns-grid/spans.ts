/**
 * Mirrors Newspack_Block_Theme\Columns_Grid in includes/class-columns-grid.php,
 * so the editor canvas snaps the same Columns blocks as the front end.
 */

export const GRID_COLUMNS = 12;

type ColumnWidth = string | number | null | undefined;

type BlockLike = {
	name: string;
	attributes?: {
		width?: ColumnWidth;
		metadata?: { blockVisibility?: unknown };
	};
};

/**
 * Whether a block is hidden on any viewport: its visibility is set to
 * anything other than true.
 */
const isHidden = ( block: BlockLike ): boolean => {
	const visibility = block.attributes?.metadata?.blockVisibility;
	return visibility !== undefined && visibility !== null && visibility !== true;
};

/**
 * A column width as a percentage: null when the column has no width, false
 * when the width is not a percentage.
 */
const parsePercent = ( width: ColumnWidth ): number | null | false => {
	if ( width === null || width === undefined ) {
		return null;
	}
	if ( typeof width === 'number' ) {
		return Number.isFinite( width ) ? width : false;
	}
	const trimmed = width.trim();
	if ( trimmed === '' ) {
		return null;
	}
	const match = /^(\d+(?:\.\d+)?|\.\d+)%$/.exec( trimmed );
	return match ? parseFloat( match[ 1 ] ) : false;
};

/**
 * The grid span of each column, or null when the columns do not fit the grid.
 *
 * A percentage width spans its nearest whole number of twelfths. Columns
 * without a width share the remaining span, which must divide evenly between
 * them. Any other width unit keeps the block off the grid, as do spans that
 * would be zero or that do not add up to twelve.
 */
export const getGridSpans = ( widths: ColumnWidth[] ): number[] | null => {
	if ( ! widths.length ) {
		return null;
	}

	const spans: Array< number | null > = [];
	let auto = 0;
	let total = 0;
	for ( const width of widths ) {
		const percent = parsePercent( width );
		if ( percent === false ) {
			return null;
		}
		if ( percent === null ) {
			spans.push( null );
			auto++;
			continue;
		}
		const span = Math.round( ( percent * GRID_COLUMNS ) / 100 );
		if ( span < 1 ) {
			return null;
		}
		spans.push( span );
		total += span;
	}

	if ( auto > 0 ) {
		const remaining = GRID_COLUMNS - total;
		if ( remaining < auto || remaining % auto !== 0 ) {
			return null;
		}
		const share = remaining / auto;
		return spans.map( span => ( span === null ? share : span ) );
	}

	return total === GRID_COLUMNS ? ( spans as number[] ) : null;
};

/**
 * The grid spans for a Columns block's inner blocks, or null when any of them
 * is not a Column or is hidden, since the remaining columns would no longer
 * fill the row.
 */
export const getBlockGridSpans = ( blocks: BlockLike[] ): number[] | null => {
	if ( ! blocks.length || blocks.some( block => block.name !== 'core/column' || isHidden( block ) ) ) {
		return null;
	}
	return getGridSpans( blocks.map( block => block.attributes?.width ) );
};

type WrapperProps = {
	style?: Record< string, unknown >;
	[ key: string ]: unknown;
};

/**
 * A block's wrapper props with a grid span added to its inline style, keeping
 * any props and styles already set.
 */
export const withGridSpan = ( wrapperProps: WrapperProps | undefined, span: number ): WrapperProps => ( {
	...wrapperProps,
	style: { ...wrapperProps?.style, gridColumn: `span ${ span }` },
} );
