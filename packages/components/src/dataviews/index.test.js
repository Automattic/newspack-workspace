/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import DataViews from '.';
import { TableCardContext } from '../table-card/context';

const fields = [
	{ id: 'title', label: 'Title', enableGlobalSearch: true },
	{
		id: 'status',
		label: 'Status',
		elements: [
			{ value: 'active', label: 'Active' },
			{ value: 'cancelled', label: 'Cancelled' },
		],
		filterBy: { operators: [ 'isAny' ] },
	},
	{
		id: 'plan',
		label: 'Plan',
		elements: [ { value: 'digital', label: 'Digital' } ],
		filterBy: { operators: [ 'isAny' ] },
	},
];

const view = { type: 'table', page: 1, perPage: 10, search: '', fields: [ 'status', 'plan' ], filters: [], titleField: 'title' };

const renderDataViews = props =>
	render(
		<DataViews
			data={ [ { id: 1, title: 'One', status: 'active', plan: 'digital' } ] }
			fields={ fields }
			view={ view }
			onChangeView={ () => {} }
			paginationInfo={ { totalItems: 1, totalPages: 1 } }
			defaultLayouts={ { table: {} } }
			getItemId={ item => item.id }
			{ ...props }
		/>
	);

const filterChips = container => [ ...container.querySelectorAll( '.dataviews-filters__summary-chip' ) ].map( chip => chip.textContent );

describe( 'DataViews', () => {
	beforeAll( () => {
		global.ResizeObserver =
			global.ResizeObserver ||
			class {
				observe() {}
				unobserve() {}
				disconnect() {}
			};
	} );

	it( 'keeps filters behind the toggle by default', () => {
		const { container } = renderDataViews();

		expect( filterChips( container ) ).toEqual( [] );
		expect( screen.getByRole( 'button', { name: /filter/i } ) ).toBeInTheDocument();
	} );

	it( 'shows every filter as a chip beside the search with inlineFilters', () => {
		const { container } = renderDataViews( { inlineFilters: true } );
		const searchRow = container.querySelector( '.dataviews__search' );

		expect( searchRow.querySelector( 'input[type="search"]' ) ).toBeInTheDocument();
		expect( filterChips( searchRow ) ).toEqual( [ 'Plan', 'Status' ] );
		expect( screen.queryByRole( 'button', { name: /^filter/i } ) ).not.toBeInTheDocument();
	} );

	it( 'keeps the header content beside the view settings with inlineFilters', () => {
		const { container } = renderDataViews( { inlineFilters: true, header: <button type="button">Settings</button> } );

		expect( container.querySelector( '.newspack-dataviews__view-config' ) ).toContainElement(
			screen.getByRole( 'button', { name: 'Settings' } )
		);
	} );

	it( 'gives the title column its width through a custom property', () => {
		const { container } = renderDataViews();
		const wrapper = container.querySelector( '.newspack-dataviews' );

		expect( wrapper.style.getPropertyValue( '--newspack-dataviews-title-width' ) ).toBe( '33.33%' );
	} );

	it( 'gives the other columns their share through a custom property', () => {
		const { container } = renderDataViews();

		expect( container.querySelector( '.newspack-dataviews' ).style.getPropertyValue( '--newspack-dataviews-column-width' ) ).toBe( '33.33cqi' );
	} );

	it( 'sets no title width for a grid', () => {
		const { container } = renderDataViews( { view: { ...view, type: 'grid' }, defaultLayouts: { grid: {} } } );

		expect( container.querySelector( '.newspack-dataviews' ).style.getPropertyValue( '--newspack-dataviews-title-width' ) ).toBe( '' );
	} );

	it( 'shows the title even when a stored view hid it', () => {
		renderDataViews( { view: { ...view, showTitle: false } } );

		expect( screen.getByText( 'One' ) ).toBeInTheDocument();
	} );

	it( 'leaves the search out when search is off', () => {
		const { container } = renderDataViews( { inlineFilters: true, search: false } );

		expect( container.querySelector( 'input[type="search"]' ) ).not.toBeInTheDocument();
		expect( filterChips( container ) ).toEqual( [ 'Plan', 'Status' ] );
	} );

	describe( 'fitColumns', () => {
		const CHARACTER = 10;
		const CHECKBOX = 20;
		const rect = width => ( { width, left: 0, right: width } );
		const statusHeader = container => container.querySelectorAll( 'thead th' )[ 1 ];
		const planHeader = container => container.querySelectorAll( 'thead th' )[ 2 ];
		const wrapperOf = container => container.querySelector( '.newspack-dataviews' );
		const rows = ( ...statuses ) =>
			statuses.map( ( status, index ) => ( { id: index + 1, title: `Row ${ index + 1 }`, status, plan: 'digital' } ) );
		const plainFields = [
			{ id: 'title', label: 'Title' },
			{ id: 'status', label: 'Status' },
			{ id: 'plan', label: 'Plan' },
		];
		const fitted = props => ( {
			data: rows( 'Active' ),
			fields: plainFields,
			view,
			onChangeView: () => {},
			paginationInfo: { totalItems: 1, totalPages: 1 },
			defaultLayouts: { table: {}, grid: {} },
			getItemId: item => item.id,
			fitColumns: [ 'status' ],
			...props,
		} );

		// Stands in for the browser's layout, which jsdom doesn't do: text is 10px a
		// character, and a checkbox, which has no text, is 20px.
		beforeEach( () => {
			jest.spyOn( Element.prototype, 'getBoundingClientRect' ).mockImplementation( function () {
				if ( this.closest( '.dataviews-view-table__checkbox-column' ) ) {
					return rect( CHECKBOX );
				}
				return rect( this.tagName === 'TABLE' ? 1000 : this.textContent.length * CHARACTER );
			} );
			Range.prototype.getBoundingClientRect = function () {
				return rect( this.toString().length * CHARACTER );
			};
		} );

		afterEach( () => {
			jest.restoreAllMocks();
			delete Range.prototype.getBoundingClientRect;
		} );

		it( 'sizes the fitted column to its content and leaves the other columns to the browser', () => {
			const { container } = render( <DataViews { ...fitted( { data: rows( 'Cancelled' ) } ) } /> );

			expect( wrapperOf( container ) ).toHaveClass( 'newspack-dataviews--fixed' );
			expect( statusHeader( container ) ).toHaveStyle( { width: '90px' } );
			expect( planHeader( container ).style.width ).toBe( '' );
			expect( wrapperOf( container ).style.getPropertyValue( '--newspack-dataviews-title-width' ) ).toBe( '50%' );
		} );

		it( 'gives the table what it needs to work out its minimum width', () => {
			const actions = [ { id: 'remove', label: 'Remove', supportsBulk: true, callback: () => {} } ];
			const { container } = render( <DataViews { ...fitted( { actions } ) } /> );
			const { style } = wrapperOf( container );
			const px = name => parseInt( style.getPropertyValue( name ), 10 );

			expect( style.getPropertyValue( '--newspack-dataviews-columns' ) ).toBe( '1' );
			expect( style.getPropertyValue( '--newspack-dataviews-title-share' ) ).toBe( '0.5' );
			expect( px( '--newspack-dataviews-actions-width' ) ).toBe( 'Actions'.length * CHARACTER );
			expect( px( '--newspack-dataviews-checkbox-width' ) ).toBe( CHECKBOX );
			expect( px( '--newspack-dataviews-fixed-width' ) ).toBe( 60 + CHECKBOX + 'Actions'.length * CHARACTER );
		} );

		it( 'gives the title no share when the list has none', () => {
			const { container } = render(
				<DataViews { ...fitted( { view: { ...view, titleField: undefined, fields: [ 'title', 'status', 'plan' ] } } ) } />
			);
			const { style } = wrapperOf( container );

			expect( wrapperOf( container ) ).toHaveClass( 'newspack-dataviews--fixed' );
			expect( style.getPropertyValue( '--newspack-dataviews-columns' ) ).toBe( '2' );
			expect( style.getPropertyValue( '--newspack-dataviews-title-share' ) ).toBe( '' );
		} );

		it( 'grows the column for a wider page and never narrows it again', async () => {
			const { container, rerender } = render( <DataViews { ...fitted() } /> );
			expect( statusHeader( container ) ).toHaveStyle( { width: '60px' } );

			await act( async () => rerender( <DataViews { ...fitted( { data: rows( 'Cancelled' ) } ) } /> ) );
			expect( statusHeader( container ) ).toHaveStyle( { width: '90px' } );

			await act( async () => rerender( <DataViews { ...fitted() } /> ) );
			expect( statusHeader( container ) ).toHaveStyle( { width: '90px' } );
		} );

		it( 'grows the column when a cell changes without the list rendering again', async () => {
			const { container } = render( <DataViews { ...fitted() } /> );

			await act( async () => {
				container.querySelectorAll( 'tbody td' )[ 1 ].firstElementChild.textContent = 'Pending review';
			} );

			expect( statusHeader( container ) ).toHaveStyle( { width: '140px' } );
		} );

		it( 'measures rows that arrive after the list has loaded', async () => {
			const { container, rerender } = render( <DataViews { ...fitted( { data: [], isLoading: true } ) } /> );
			await act( async () => rerender( <DataViews { ...fitted() } /> ) );

			expect( statusHeader( container ) ).toHaveStyle( { width: '60px' } );
		} );

		it( 'measures a fitted column the viewer switches on', () => {
			const { container, rerender } = render( <DataViews { ...fitted( { view: { ...view, fields: [ 'plan' ] } } ) } /> );
			expect( wrapperOf( container ) ).not.toHaveClass( 'newspack-dataviews--fixed' );

			rerender( <DataViews { ...fitted() } /> );
			expect( statusHeader( container ) ).toHaveStyle( { width: '60px' } );
		} );

		it( 'keeps the widths when a column is moved', () => {
			const { container, rerender } = render( <DataViews { ...fitted( { data: rows( 'Cancelled' ) } ) } /> );
			rerender( <DataViews { ...fitted( { data: rows( 'Cancelled' ), view: { ...view, fields: [ 'plan', 'status' ] } } ) } /> );

			expect( container.querySelectorAll( 'thead th' )[ 2 ] ).toHaveStyle( { width: '90px' } );
		} );

		it( 'settles when the list passes a new fitColumns array on every render', () => {
			const { MutationObserver: Observer } = global;
			const observers = jest.spyOn( global, 'MutationObserver' ).mockImplementation( callback => new Observer( callback ) );
			const list = () => <DataViews { ...fitted( { fitColumns: [ 'status' ] } ) } />;
			const { container, rerender } = render( list() );
			const built = observers.mock.calls.length;
			rerender( list() );
			rerender( list() );

			expect( statusHeader( container ) ).toHaveStyle( { width: '60px' } );
			expect( built ).toBeGreaterThan( 0 );
			expect( observers ).toHaveBeenCalledTimes( built );
		} );

		it( 'leaves out an id the list has no field for, fitted or not', () => {
			const { container } = render(
				<DataViews { ...fitted( { fitColumns: [ 'status', 'stale' ], view: { ...view, fields: [ 'status', 'stale', 'plan', 'old' ] } } ) } />
			);
			const { style } = wrapperOf( container );

			expect( wrapperOf( container ) ).toHaveClass( 'newspack-dataviews--fixed' );
			expect( style.getPropertyValue( '--newspack-dataviews-columns' ) ).toBe( '1' );
			expect( style.getPropertyValue( '--newspack-dataviews-title-share' ) ).toBe( '0.5' );
		} );

		it( 'counts every id in the view until the table can be measured', () => {
			Element.prototype.getBoundingClientRect.mockImplementation( () => rect( 0 ) );
			const { container } = render(
				<DataViews { ...fitted( { fitColumns: [ 'status', 'stale' ], view: { ...view, fields: [ 'status', 'stale', 'plan', 'old' ] } } ) } />
			);
			const { style } = wrapperOf( container );

			expect( planHeader( container ) ).toHaveStyle( { width: '33.33%' } );
			expect( style.getPropertyValue( '--newspack-dataviews-title-width' ) ).toBe( '33.33%' );
			expect( style.getPropertyValue( '--newspack-dataviews-column-width' ) ).toBe( '17.5cqi' );
		} );

		it( 'leaves room for the checkbox column only while the table shows it', async () => {
			const bulk = ( { status } ) => status === 'Active';
			const actions = [ { id: 'remove', label: 'Remove', supportsBulk: true, isEligible: bulk, callback: () => {} } ];
			const { container, rerender } = render( <DataViews { ...fitted( { actions } ) } /> );
			const px = name => parseInt( wrapperOf( container ).style.getPropertyValue( name ), 10 );
			const others = () => parseInt( statusHeader( container ).style.width, 10 ) + px( '--newspack-dataviews-actions-width' );
			const withCheckbox = px( '--newspack-dataviews-fixed-width' );

			await act( async () => rerender( <DataViews { ...fitted( { actions, data: rows( 'Paused' ) } ) } /> ) );
			expect( container.querySelector( '.dataviews-view-table__checkbox-column' ) ).not.toBeInTheDocument();
			expect( px( '--newspack-dataviews-fixed-width' ) ).toBe( others() );
			expect( withCheckbox ).toBe( others() + CHECKBOX );

			await act( async () => rerender( <DataViews { ...fitted( { actions } ) } /> ) );
			expect( px( '--newspack-dataviews-fixed-width' ) ).toBe( withCheckbox );
		} );

		it( 'keeps the percentage widths until the table can be measured', () => {
			Element.prototype.getBoundingClientRect.mockImplementation( () => rect( 0 ) );
			const { container } = render( <DataViews { ...fitted() } /> );

			expect( wrapperOf( container ) ).not.toHaveClass( 'newspack-dataviews--fixed' );
			expect( statusHeader( container ) ).toHaveStyle( { width: '1%' } );
			expect( planHeader( container ) ).toHaveStyle( { width: '50%' } );
		} );

		it( 'keeps the percentage widths without a fitted column', () => {
			const { container } = render( <DataViews { ...fitted( { fitColumns: undefined } ) } /> );

			expect( wrapperOf( container ) ).not.toHaveClass( 'newspack-dataviews--fixed' );
			expect( statusHeader( container ) ).toHaveStyle( { width: '33.33%' } );
		} );

		it( 'changes nothing that is stored with the view', () => {
			const onChangeView = jest.fn();
			const stored = { ...view, fields: [ 'status', 'plan', 'old' ] };
			render(
				<DataViews
					{ ...fitted( {
						onChangeView,
						view: stored,
						data: rows( 'Active', 'Cancelled' ),
						paginationInfo: { totalItems: 20, totalPages: 2 },
					} ) }
				/>
			);
			fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );

			expect( onChangeView ).toHaveBeenCalledTimes( 1 );
			expect( onChangeView.mock.calls[ 0 ][ 0 ] ).toMatchObject( { fields: stored.fields, page: 2 } );
			expect( onChangeView.mock.calls[ 0 ][ 0 ].layout ).toEqual( {} );
		} );

		it( 'holds the columns of an in-card list too', () => {
			const { container } = render(
				<TableCardContext.Provider value={ true }>
					<DataViews { ...fitted() } />
				</TableCardContext.Provider>
			);

			expect( wrapperOf( container ) ).toHaveClass( 'newspack-dataviews--in-card', 'newspack-dataviews--fixed' );
			expect( statusHeader( container ) ).toHaveStyle( { width: '60px' } );
		} );
	} );

	describe( 'countLabel', () => {
		const bulkActions = [ { id: 'remove', label: 'Remove', supportsBulk: true, callback: () => {} } ];
		const rows = count => Array.from( { length: count }, ( _, index ) => ( { id: index + 1, title: `Row ${ index + 1 }` } ) );
		const memberLabel = ( count, formatted ) =>
			// translators: %s is the number of members.
			sprintf( _n( '%s member', '%s members', count ), formatted );
		const footerCount = container => container.querySelector( '.dataviews-footer__item-count' )?.textContent;

		it( 'names a single item in the singular', () => {
			const { container } = renderDataViews( { actions: bulkActions, countLabel: memberLabel } );

			expect( footerCount( container ) ).toBe( '1 member' );
		} );

		it( 'names several items in the plural', () => {
			const { container } = renderDataViews( {
				actions: bulkActions,
				countLabel: memberLabel,
				data: rows( 6 ),
				paginationInfo: { totalItems: 6, totalPages: 1 },
			} );

			expect( footerCount( container ) ).toBe( '6 members' );
		} );

		it( 'counts the page against the named total when the list spans pages', () => {
			const { container } = renderDataViews( {
				actions: bulkActions,
				countLabel: memberLabel,
				data: rows( 10 ),
				paginationInfo: { totalItems: 1200, totalPages: 120 },
			} );

			expect( footerCount( container ) ).toBe( '10 of 1,200 members' );
		} );

		it( 'counts the page with the caller’s label when one is set', () => {
			const { container } = renderDataViews( {
				actions: bulkActions,
				countLabel: memberLabel,
				partialCountLabel: ( shown, total ) => `${ shown } sur ${ total }`,
				data: rows( 10 ),
				paginationInfo: { totalItems: 1200, totalPages: 120 },
			} );

			expect( footerCount( container ) ).toBe( '10 sur 1,200 members' );
		} );

		it( 'keeps the default page count when the caller’s label comes back empty', () => {
			const { container } = renderDataViews( {
				actions: bulkActions,
				countLabel: memberLabel,
				partialCountLabel: () => '',
				data: rows( 10 ),
				paginationInfo: { totalItems: 1200, totalPages: 120 },
			} );

			expect( footerCount( container ) ).toBe( '10 of 1,200 members' );
		} );

		it( 'keeps the whole list’s count when it fits on the page, whatever the page label', () => {
			const { container } = renderDataViews( {
				actions: bulkActions,
				countLabel: memberLabel,
				partialCountLabel: ( shown, total ) => `${ shown } sur ${ total }`,
				data: rows( 6 ),
				paginationInfo: { totalItems: 6, totalPages: 1 },
			} );

			expect( footerCount( container ) ).toBe( '6 members' );
		} );

		it( 'keeps core’s count when no label is set', () => {
			const { container } = renderDataViews( { actions: bulkActions } );

			expect( footerCount( container ) ).toBe( '1 item' );
		} );

		it( 'shows no count when no row has a bulk action, as core does', () => {
			const { container } = renderDataViews( { countLabel: memberLabel } );

			expect( container.querySelector( '.dataviews-footer' ) ).not.toBeInTheDocument();
		} );

		it( 'names the count in a custom layout that renders DataViews.Footer', () => {
			const { container } = renderDataViews( {
				actions: bulkActions,
				countLabel: memberLabel,
				data: rows( 6 ),
				paginationInfo: { totalItems: 6, totalPages: 1 },
				children: <DataViews.Footer />,
			} );

			expect( footerCount( container ) ).toBe( '6 members' );
		} );

		it( 'keeps core’s count in a custom layout without a label', () => {
			const { container } = renderDataViews( { actions: bulkActions, children: <DataViews.Footer /> } );

			expect( footerCount( container ) ).toBe( '1 item' );
		} );
	} );
} );
