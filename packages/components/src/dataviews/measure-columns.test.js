/**
 * Internal dependencies
 */
import { growWidths, measureColumns } from './measure-columns';

const CHARACTER = 10;

/** A box at the start of the line, which is the right edge in a right-to-left table. */
const rect = ( width, element ) =>
	element.closest( '[dir="rtl"]' ) ? { width, left: 1000 - width, right: 1000 } : { width, left: 0, right: width };

/**
 * Stands in for the browser's layout, which jsdom doesn't do: text is 10px a
 * character, an element with `data-width` is that wide, and a range covers
 * everything in it.
 */
const mockLayout = () => {
	jest.spyOn( Element.prototype, 'getBoundingClientRect' ).mockImplementation( function () {
		return rect( this.dataset.width ? Number( this.dataset.width ) : this.textContent.length * CHARACTER, this );
	} );
	Range.prototype.getBoundingClientRect = function () {
		const declared = [ ...this.cloneContents().querySelectorAll( '[data-width]' ) ].map( element => Number( element.dataset.width ) );
		return rect( Math.max( this.toString().length * CHARACTER, ...declared ), this.startContainer );
	};
};

const buildTable = ( { rows = [ [ 'Ana', 'Active' ] ], direction = 'ltr', checkbox = false, actions = false, width = 1000 } = {} ) => {
	const wrapper = text => `<div class="dataviews-view-table__cell-content-wrapper">${ text }</div>`;
	const gutter = direction === 'rtl' ? 'padding-left' : 'padding-right';
	document.body.innerHTML = `
		<style>
			td, th { padding: 0 12px; }
			th span { display: inline; }
			td:last-child, th:last-child { ${ gutter }: 48px; }
		</style>
		<table class="dataviews-view-table" dir="${ direction }" data-width="${ width }">
			<colgroup>
				${ checkbox ? '<col class="dataviews-view-table__col-checkbox">' : '' }
				<col class="dataviews-view-table__col-first-data">
				<col class="dataviews-view-table__col-status">
				<col class="dataviews-view-table__col-plan">
				${ actions ? '<col class="dataviews-view-table__col-actions">' : '' }
			</colgroup>
			<thead><tr class="dataviews-view-table__row">
				${ checkbox ? '<th class="dataviews-view-table__checkbox-column"><div data-width="500">xx</div></th>' : '' }
				<th>Name</th><th><button>State</button></th><th>Plan</th>
				${ actions ? '<th class="dataviews-view-table__actions-column"><span data-width="74">Actions</span></th>' : '' }
			</tr></thead>
			<tbody>
				<tr class="dataviews-view-table__group-header-row"><td colspan="5">A group header far wider than any of its cells</td></tr>
				${ rows
					.map(
						( [ name, status ] ) => `<tr class="dataviews-view-table__row">
							${
								checkbox
									? '<td class="dataviews-view-table__checkbox-column"><div class="dataviews-view-table__cell-content-wrapper" data-width="500">xx</div></td>'
									: ''
							}
							<td>${ name }</td><td>${ wrapper( status ) }</td><td>${ wrapper( 'A plan with a very long name' ) }</td>
							${ actions ? '<td class="dataviews-view-table__actions-column"><div class="dataviews-item-actions" data-width="500">Edit</div></td>' : '' }
						</tr>`
					)
					.join( '' ) }
			</tbody>
		</table>`;
	return document.querySelector( 'table' );
};

describe( 'measureColumns', () => {
	beforeEach( mockLayout );

	afterEach( () => {
		jest.restoreAllMocks();
		delete Range.prototype.getBoundingClientRect;
	} );

	it( 'measures a fitted column’s widest cell with its padding', () => {
		const table = buildTable( {
			rows: [
				[ 'Ana', 'Active' ],
				[ 'Ben', 'Cancelled' ],
			],
		} );
		expect( measureColumns( table, [ 'status' ] ).fitted ).toEqual( { status: 9 * CHARACTER + 24 } );
	} );

	it( 'is never narrower than the header label', () => {
		const table = buildTable( { rows: [ [ 'Ana', 'On' ] ] } );
		expect( measureColumns( table, [ 'status' ] ).fitted ).toEqual( { status: 5 * CHARACTER + 24 } );
	} );

	it( 'includes the gutter when the fitted column is last', () => {
		expect( measureColumns( buildTable(), [ 'plan' ] ).fitted ).toEqual( { plan: 28 * CHARACTER + 60 } );
	} );

	it( 'measures the same widths in a right-to-left table', () => {
		const ltr = measureColumns( buildTable( { checkbox: true, actions: true } ), [ 'status' ] );
		const rtl = measureColumns( buildTable( { checkbox: true, actions: true, direction: 'rtl' } ), [ 'status' ] );
		expect( rtl ).toEqual( ltr );
	} );

	it( 'measures the checkbox and action columns from their controls, not the cell they fill', () => {
		const { fitted, checkbox, actions } = measureColumns( buildTable( { checkbox: true, actions: true } ), [ 'status' ] );
		expect( fitted ).toEqual( { status: 6 * CHARACTER + 24 } );
		expect( checkbox ).toBe( 2 * CHARACTER + 24 );
		expect( actions ).toBe( 74 + 60 );
	} );

	it( 'leaves out what a control takes out of the flow, such as a checkbox’s hidden input', () => {
		const table = buildTable( { checkbox: true } );
		table.querySelectorAll( '.dataviews-view-table__checkbox-column > div' ).forEach( control => {
			control.innerHTML = '<span>xx</span><input style="position: fixed" data-width="900"><input style="position: absolute" data-width="900">';
		} );
		expect( measureColumns( table, [ 'status' ] ).checkbox ).toBe( 2 * CHARACTER + 24 );
	} );

	it( 'measures a header label that is plain text', () => {
		const table = buildTable( { rows: [ [ 'Ana', 'On' ] ] } );
		table.querySelectorAll( 'th' )[ 1 ].textContent = 'Current state';
		expect( measureColumns( table, [ 'status' ] ).fitted ).toEqual( { status: 13 * CHARACTER + 24 } );
	} );

	it( 'has no checkbox or action width without those columns', () => {
		expect( measureColumns( buildTable(), [ 'status' ] ) ).toMatchObject( { checkbox: 0, actions: 0 } );
	} );

	it( 'ignores a fitted column the table does not show', () => {
		expect( measureColumns( buildTable(), [ 'status', 'hidden' ] ).fitted ).toEqual( { status: 6 * CHARACTER + 24 } );
	} );

	it( 'rounds up to a whole pixel, so a fraction never wraps the text', () => {
		const table = buildTable();
		table.querySelector( 'tbody .dataviews-view-table__cell-content-wrapper' ).dataset.width = '72.2';
		expect( measureColumns( table, [ 'status' ] ).fitted ).toEqual( { status: 97 } );
	} );

	it( 'does not round a whole pixel up on a floating point error', () => {
		const table = buildTable();
		table.querySelector( 'tbody .dataviews-view-table__cell-content-wrapper' ).dataset.width = '73.0000001';
		expect( measureColumns( table, [ 'status' ] ).fitted ).toEqual( { status: 97 } );
	} );

	it( 'measures a scaled table, such as one in a modal that is opening, at its full size', () => {
		const table = buildTable( { rows: [ [ 'Ana', 'Cancelled' ] ], width: 500 } );
		Object.defineProperty( table, 'offsetWidth', { value: 1000 } );
		expect( measureColumns( table, [ 'status' ] ).fitted ).toEqual( { status: 18 * CHARACTER + 24 } );
	} );

	it( 'does not take a fraction of a pixel for a scale', () => {
		const table = buildTable( { width: 948.8 } );
		Object.defineProperty( table, 'offsetWidth', { value: 949 } );
		expect( measureColumns( table, [ 'status' ] ).fitted ).toEqual( { status: 6 * CHARACTER + 24 } );
	} );

	it( 'measures nothing while the table has no width, such as in a hidden tab', () => {
		expect( measureColumns( buildTable( { width: 0 } ), [ 'status' ] ) ).toBeUndefined();
	} );
} );

describe( 'growWidths', () => {
	const widths = { fitted: { status: 97 }, checkbox: 40, actions: 80, controls: 120 };

	it( 'takes a wider column', () => {
		expect( growWidths( widths, { fitted: { status: 120 }, checkbox: 40, actions: 90 } ) ).toEqual( {
			fitted: { status: 120 },
			checkbox: 40,
			actions: 90,
			controls: 130,
		} );
	} );

	it( 'never narrows a column', () => {
		expect( growWidths( widths, { fitted: { status: 60 }, checkbox: 20, actions: 10 } ) ).toBe( widths );
	} );

	it( 'keeps a column that is no longer shown', () => {
		expect( growWidths( widths, { fitted: { count: 50 }, checkbox: 40, actions: 80 } ).fitted ).toEqual( { status: 97, count: 50 } );
	} );

	it( 'counts the checkbox and actions columns only while they are shown, and gives them back the width they had', () => {
		const hidden = growWidths( widths, { fitted: { status: 97 }, checkbox: 0, actions: 80 } );
		expect( hidden ).toEqual( { ...widths, controls: 80 } );
		expect( growWidths( hidden, { fitted: { status: 97 }, checkbox: 20, actions: 80 } ) ).toEqual( widths );
		expect( growWidths( widths, { fitted: { status: 97 }, checkbox: 40, actions: 0 } ).controls ).toBe( 40 );
	} );

	it( 'returns the same widths when nothing grew or nothing was measured', () => {
		expect( growWidths( widths, { fitted: { status: 97 }, checkbox: 40, actions: 80 } ) ).toBe( widths );
		expect( growWidths( widths, undefined ) ).toBe( widths );
	} );
} );
