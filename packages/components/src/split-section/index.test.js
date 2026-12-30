/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import SplitSection from '.';
import Page from '../page';

const renderSection = ( headerProps = {}, headerChildren = null ) =>
	render(
		<SplitSection.Root data-testid="root">
			<SplitSection.Header
				title="Group Names"
				description="Choose how a group bought at checkout is named."
				data-testid="header"
				{ ...headerProps }
			>
				{ headerChildren }
			</SplitSection.Header>
			<SplitSection.Content data-testid="content">
				<input aria-label="Name" />
			</SplitSection.Content>
		</SplitSection.Root>
	);

describe( 'SplitSection', () => {
	it( 'names its parts for React DevTools', () => {
		expect( SplitSection.Root.displayName ).toBe( 'SplitSection.Root' );
		expect( SplitSection.Header.displayName ).toBe( 'SplitSection.Header' );
		expect( SplitSection.Content.displayName ).toBe( 'SplitSection.Content' );
	} );

	it( 'renders a two-column grid with no outer margin', () => {
		renderSection();
		const root = screen.getByTestId( 'root' );
		expect( root ).toHaveClass(
			'newspack-split-section',
			'newspack-grid',
			'newspack-grid__columns-2',
			'newspack-grid__gutter-32',
			'newspack-grid--no-margin'
		);
	} );

	it( 'puts the header first and the fields second', () => {
		renderSection();
		const root = screen.getByTestId( 'root' );
		expect( root.children ).toHaveLength( 2 );
		expect( root.children[ 0 ] ).toBe( screen.getByTestId( 'header' ) );
		expect( root.children[ 1 ] ).toBe( screen.getByTestId( 'content' ) );
		expect( screen.getByTestId( 'content' ) ).toContainElement( screen.getByRole( 'textbox', { name: 'Name' } ) );
	} );

	it( 'spaces the items of both columns 24px apart', () => {
		renderSection();
		expect( screen.getByTestId( 'content' ).style.gap ).toContain( '--wpds-dimension-gap-xl' );
		expect( screen.getByTestId( 'header' ).style.gap ).toContain( '--wpds-dimension-gap-xl' );
	} );

	it( 'keeps its layout when a caller passes layout props', () => {
		render(
			<SplitSection.Root data-testid="root" columns={ 1 } gutter={ 16 }>
				<SplitSection.Header title="Title" data-testid="header" gap="sm" direction="row" />
				<SplitSection.Content data-testid="content" gap="sm" direction="row" />
			</SplitSection.Root>
		);
		expect( screen.getByTestId( 'root' ) ).toHaveClass( 'newspack-grid__columns-2', 'newspack-grid__gutter-32' );
		expect( screen.getByTestId( 'content' ).style.gap ).toContain( '--wpds-dimension-gap-xl' );
		expect( screen.getByTestId( 'content' ).style.flexDirection ).toBe( 'column' );
		expect( screen.getByTestId( 'header' ).style.gap ).toContain( '--wpds-dimension-gap-xl' );
		expect( screen.getByTestId( 'header' ).style.flexDirection ).toBe( 'column' );
	} );

	it( 'shows a back link before the title when given one', () => {
		renderSection( { backNav: '#/experimental-tools' } );
		expect( screen.getByRole( 'link', { name: 'Go back' } ) ).toHaveAttribute( 'href', '#/experimental-tools' );
		expect( screen.getByRole( 'link', { name: 'Go back' } ).closest( '.newspack-section-header__container' ) ).toHaveClass(
			'newspack-section-header--full-width-text'
		);
	} );

	it( 'renders the title as an h2 by default, with the description', () => {
		renderSection();
		expect( screen.getByRole( 'heading', { level: 2, name: 'Group Names' } ) ).toBeInTheDocument();
		expect( screen.getByText( 'Choose how a group bought at checkout is named.' ) ).toBeInTheDocument();
	} );

	it( 'takes another heading level', () => {
		renderSection( { heading: 3 } );
		expect( screen.getByRole( 'heading', { level: 3, name: 'Group Names' } ) ).toBeInTheDocument();
	} );

	it( 'drops the section header margins', () => {
		renderSection();
		const heading = screen.getByRole( 'heading', { name: 'Group Names' } );
		expect( heading.closest( '.newspack-section-header' ) ).toHaveClass( 'newspack-section-header--no-margin' );
	} );

	it( 'places the id on the section header', () => {
		renderSection( { id: 'group-names' } );
		expect( document.getElementById( 'group-names' ) ).toContainElement( screen.getByRole( 'heading', { name: 'Group Names' } ) );
	} );

	it( 'shows header children below the title and description', () => {
		renderSection( {}, <button type="button">Add Label</button> );
		const header = screen.getByTestId( 'header' );
		const button = screen.getByRole( 'button', { name: 'Add Label' } );
		expect( header ).toContainElement( button );
		expect( header.lastElementChild ).toBe( button );
	} );

	it( 'merges class names onto each part', () => {
		render(
			<SplitSection.Root className="extra-root" data-testid="root">
				<SplitSection.Header title="Title" className="extra-header" />
				<SplitSection.Content className="extra-content" data-testid="content" />
			</SplitSection.Root>
		);
		expect( screen.getByTestId( 'root' ) ).toHaveClass( 'newspack-split-section', 'extra-root' );
		expect( screen.getByTestId( 'content' ) ).toHaveClass( 'newspack-split-section__content', 'extra-content' );
		expect( screen.getByRole( 'heading', { name: 'Title' } ).closest( '.newspack-split-section__header' ) ).toHaveClass( 'extra-header' );
	} );

	describe( 'when scrolling', () => {
		const STICKY = 'newspack-split-section__header--is-sticky';
		const setHeights = ( { section, header } ) =>
			jest.spyOn( HTMLElement.prototype, 'offsetHeight', 'get' ).mockImplementation( function () {
				return this.classList.contains( 'newspack-split-section' ) ? section : header;
			} );

		afterEach( () => jest.restoreAllMocks() );

		it.each( [
			[ 'sticks when the section does not fit below the offset', { section: -10, header: -100 }, true ],
			[ 'does not stick when the section fits below the offset', { section: -60, header: -100 }, false ],
			[ 'does not stick when the header does not fit either', { section: 100, header: -10 }, false ],
		] )( '%s', ( name, difference, expected ) => {
			setHeights( { section: window.innerHeight + difference.section, header: window.innerHeight + difference.header } );
			renderSection( { style: { top: '50px' } } );
			expect( screen.getByTestId( 'header' ).classList.contains( STICKY ) ).toBe( expected );
		} );

		it( 'checks again when the window is resized', () => {
			setHeights( { section: 200, header: 100 } );
			renderSection();
			expect( screen.getByTestId( 'header' ) ).not.toHaveClass( STICKY );
			setHeights( { section: window.innerHeight + 1, header: 100 } );
			fireEvent( window, new Event( 'resize' ) );
			expect( screen.getByTestId( 'header' ) ).toHaveClass( STICKY );
		} );

		it( 'checks again when the section grows', () => {
			const OriginalResizeObserver = window.ResizeObserver;
			const observers = [];
			window.ResizeObserver = class {
				constructor( callback ) {
					this.callback = callback;
					this.elements = [];
					observers.push( this );
				}
				observe( element ) {
					this.elements.push( element );
				}
				disconnect() {}
			};
			try {
				setHeights( { section: 200, header: 100 } );
				renderSection();
				setHeights( { section: window.innerHeight + 1, header: 100 } );
				act( () => observers.filter( ( { elements } ) => elements.includes( screen.getByTestId( 'root' ) ) ).forEach( o => o.callback() ) );
				expect( screen.getByTestId( 'header' ) ).toHaveClass( STICKY );
			} finally {
				window.ResizeObserver = OriginalResizeObserver;
			}
		} );

		it( 'sits below the header of the page around it', () => {
			setHeights( { section: 200, header: 90 } );
			render(
				<Page breadcrumbItems={ [ { label: 'Settings' } ] }>
					<SplitSection.Root>
						<SplitSection.Header title="Title" data-testid="header" style={ { color: 'red' } } />
					</SplitSection.Root>
				</Page>
			);
			const { style } = screen.getByTestId( 'header' );
			expect( style.getPropertyValue( '--newspack-split-section-page-header-height' ) ).toBe( '90px' );
			expect( style.color ).toBe( 'red' );
		} );
	} );
} );
