/**
 * Measures the columns of a DataViews table that are sized to their content.
 */

/**
 * WordPress dependencies.
 */
import { flushSync, useLayoutEffect, useState } from '@wordpress/element';

/** The widths of the columns on show. */
type MeasuredWidths = {
	/** Each fitted column's width in pixels, by field id. */
	fitted: Record< string, number >;
	/** The checkbox column's width, 0 when there is none. */
	checkbox: number;
	/** The row actions column's width, 0 when there is none. */
	actions: number;
};

/** The widest each column has been, whether or not it's on show. */
export type ColumnWidths = MeasuredWidths & {
	/** The room the checkbox and row actions columns on show take together. */
	controls: number;
};

const NO_WIDTHS: ColumnWidths = { fitted: {}, checkbox: 0, actions: 0, controls: 0 };

// What is finer than a hundredth goes first, so a floating point error never adds a pixel.
const wholePixels = ( width: number ) => Math.ceil( Math.round( width * 100 ) / 100 );

/**
 * The width of what is inside an element, which can be narrower or wider than
 * the element itself. What is taken out of the flow, such as a checkbox's hidden
 * input, can sit anywhere on the page, so it doesn't count.
 *
 * @param element The element.
 * @return The width in pixels.
 */
function contentWidth( element: Element ): number {
	const range = element.ownerDocument.createRange();
	const boxes = Array.from( element.childNodes ).flatMap( node => {
		if ( node instanceof Element ) {
			return [ 'absolute', 'fixed' ].includes( window.getComputedStyle( node ).position ) ? [] : [ node.getBoundingClientRect() ];
		}
		range.selectNode( node );
		return [ range.getBoundingClientRect() ];
	} );
	const filled = boxes.filter( ( { width } ) => width > 0 );
	return filled.length ? Math.max( ...filled.map( ( { right } ) => right ) ) - Math.min( ...filled.map( ( { left } ) => left ) ) : 0;
}

/**
 * A fitted cell's content: its wrapper, which is as wide as what it holds
 * whatever the column's width, or the header's label.
 *
 * @param cell The cell.
 * @return The width in pixels.
 */
const fittedContent = ( cell: HTMLTableCellElement ) =>
	cell.tagName === 'TD' && cell.firstElementChild ? cell.firstElementChild.getBoundingClientRect().width : contentWidth( cell );

/**
 * A checkbox or actions cell's controls. Most sit in a container that fills the
 * cell, so the container's own width says nothing about them.
 *
 * @param cell The cell.
 * @return The width in pixels.
 */
function controlsContent( cell: HTMLTableCellElement ): number {
	const container = cell.firstElementChild;
	const fillsCell = container && ! window.getComputedStyle( container ).display.startsWith( 'inline' );
	return contentWidth( fillsCell ? container : cell );
}

/**
 * Measures the columns whose width follows their content: the fitted ones, and
 * the checkbox and row actions columns. A column is as wide as its widest cell,
 * the header included, plus that cell's own padding, whichever side the text
 * starts from.
 *
 * @param table      The table.
 * @param fitColumns Columns sized to their content.
 * @return The widths, or undefined while the table isn't laid out, such as in a
 *         hidden tab.
 */
export function measureColumns( table: HTMLTableElement, fitColumns: string[] ): MeasuredWidths | undefined {
	const tableWidth = table.getBoundingClientRect().width;
	if ( ! tableWidth ) {
		return undefined;
	}
	// A modal that is opening scales what is in it, and rects are read after the
	// scale. Within a pixel, the two widths differ only by rounding.
	const scale = table.offsetWidth && Math.abs( tableWidth - table.offsetWidth ) >= 1 ? tableWidth / table.offsetWidth : 1;
	const rows = Array.from( table.rows ).filter( row => row.classList.contains( 'dataviews-view-table__row' ) );
	const columns = Array.from( table.querySelectorAll( ':scope > colgroup > col' ) );
	const headers = Array.from( rows[ 0 ]?.cells ?? [] );

	const widest = ( index: number, content: ( cell: HTMLTableCellElement ) => number ) =>
		index < 0
			? 0
			: Math.max(
					0,
					...rows.map( ( { cells } ) => {
						const cell = cells[ index ];
						if ( ! cell ) {
							return 0;
						}
						const { paddingLeft, paddingRight } = window.getComputedStyle( cell );
						return wholePixels( content( cell ) / scale + ( parseFloat( paddingLeft ) || 0 ) + ( parseFloat( paddingRight ) || 0 ) );
					} )
			  );

	const controls = ( className: string ) =>
		widest(
			headers.findIndex( header => header.classList.contains( className ) ),
			controlsContent
		);

	const fitted: MeasuredWidths[ 'fitted' ] = {};
	fitColumns.forEach( id => {
		const index = columns.findIndex( column => column.classList.contains( `dataviews-view-table__col-${ id }` ) );
		if ( index >= 0 ) {
			fitted[ id ] = widest( index, fittedContent );
		}
	} );

	return {
		fitted,
		checkbox: controls( 'dataviews-view-table__checkbox-column' ),
		actions: controls( 'dataviews-view-table__actions-column' ),
	};
}

/**
 * Takes each measured width that is wider than the one before it. A width never
 * shrinks, so a column doesn't jump back when the viewer pages or filters. The
 * checkbox column comes and goes with the page's bulk actions, so its room counts
 * only while it shows.
 *
 * @param widths   The widths so far.
 * @param measured The widths just measured.
 * @return The widths, the same object when nothing changed.
 */
export function growWidths( widths: ColumnWidths, measured?: MeasuredWidths ): ColumnWidths {
	if ( ! measured ) {
		return widths;
	}
	const grown = Object.entries( measured.fitted ).filter( ( [ id, width ] ) => width > ( widths.fitted[ id ] ?? 0 ) );
	const checkbox = Math.max( widths.checkbox, measured.checkbox );
	const actions = Math.max( widths.actions, measured.actions );
	const controls = ( measured.checkbox ? checkbox : 0 ) + ( measured.actions ? actions : 0 );
	if ( ! grown.length && checkbox === widths.checkbox && actions === widths.actions && controls === widths.controls ) {
		return widths;
	}
	return { fitted: { ...widths.fitted, ...Object.fromEntries( grown ) }, checkbox, actions, controls };
}

/**
 * The widths of a list's content-sized columns, measured before the browser
 * paints and again whenever the table's content or the space around it changes.
 *
 * @param listRef    The element holding the list.
 * @param fitColumns The columns to size to their content.
 * @param isFixed    Whether the table takes a fixed layout with no fitted column,
 *                   so its checkbox and row actions columns still need measuring.
 * @return The widths, 0 or absent for a column not measured yet.
 */
export function useColumnWidths( listRef: React.RefObject< HTMLElement >, fitColumns: string[], isFixed = false ): ColumnWidths {
	const [ widths, setWidths ] = useState( NO_WIDTHS );
	const fitKey = JSON.stringify( fitColumns );

	useLayoutEffect( () => {
		const list = listRef.current;
		const ids: string[] = JSON.parse( fitKey );
		if ( ! list || ( ! ids.length && ! isFixed ) ) {
			return;
		}
		const measure = () => {
			const table = list.querySelector< HTMLTableElement >( '.dataviews-view-table' );
			if ( table ) {
				const measured = measureColumns( table, ids );
				setWidths( previous => growWidths( previous, measured ) );
			}
		};
		measure();

		// DataViews renders rows without rendering this component, such as after
		// the first load, and a cell can change on its own. Flushing keeps the new
		// widths in the same paint as the content they were measured from.
		const contentObserver = new MutationObserver( () => flushSync( measure ) );
		contentObserver.observe( list, { childList: true, characterData: true, subtree: true } );

		// The gutters follow the container's width, and a hidden list has none.
		const sizeObserver = new ResizeObserver( measure );
		sizeObserver.observe( list );

		return () => {
			contentObserver.disconnect();
			sizeObserver.disconnect();
		};
	}, [ listRef, fitKey, isFixed ] );

	return widths;
}
