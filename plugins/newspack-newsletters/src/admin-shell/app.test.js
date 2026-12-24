import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';
import { useMemo } from '@wordpress/element';
import App from './app';
import HeaderCount from './components/header-count';
import { useHeaderActions } from './header-actions-context';

jest.mock( 'newspack-components', () => ( {
	Page: require( 'newspack-components/src/page' ).default,
	formatCount: require( 'newspack-components/src/breadcrumbs/format-count' ).formatCount,
} ) );

const NoopScreen = () => <div data-testid="noop-screen">noop</div>;

describe( 'admin-shell App chrome', () => {
	let originalGlobal;
	let originalWasDefined;

	beforeEach( () => {
		originalWasDefined = Object.prototype.hasOwnProperty.call( window, 'newspackNewslettersAdmin' );
		originalGlobal = window.newspackNewslettersAdmin;
	} );

	afterEach( () => {
		if ( originalWasDefined ) {
			window.newspackNewslettersAdmin = originalGlobal;
		} else {
			delete window.newspackNewslettersAdmin;
		}
	} );

	it( 'mounts the provided screen component', () => {
		render( <App label="Layouts" Screen={ NoopScreen } /> );
		expect( screen.getByTestId( 'noop-screen' ) ).toBeInTheDocument();
	} );

	it( 'renders the chrome inside a main landmark region', () => {
		render( <App label="Settings" Screen={ NoopScreen } /> );
		expect( screen.getByRole( 'main' ) ).toBeInTheDocument();
	} );

	it( 'renders an h1 with the page label', () => {
		render( <App label="Newsletters" Screen={ NoopScreen } /> );
		expect( screen.getByRole( 'heading', { level: 1, name: 'Newsletters' } ) ).toBeInTheDocument();
	} );

	// `wp_localize_script()` string-casts: the wire values are `'1'` and `''`.
	it( 'renders no h1 in bundled mode (newspack-plugin admin-header owns the breadcrumb)', () => {
		window.newspackNewslettersAdmin = { bundledMode: '1' };
		const { container } = render( <App label="Newsletters" Screen={ NoopScreen } /> );
		expect( container.querySelector( 'h1' ) ).toBeNull();
	} );

	it( 'places the page under a plain-text Newsletters crumb, without the Newspack icon, in standalone mode', () => {
		window.newspackNewslettersAdmin = { bundledMode: '' };
		const { container } = render( <App label="Settings" Screen={ NoopScreen } /> );
		expect( screen.getByRole( 'navigation' ) ).toHaveTextContent( 'Newsletters/Settings' );
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
		expect( container.querySelector( '.newspack-page__header-visual' ) ).toBeNull();
	} );

	it( 'shows the actions and the count of the screen in the standalone header', () => {
		const ListScreen = () => {
			useHeaderActions( useMemo( () => [ { type: 'primary', label: 'Add Ad', href: '#' } ], [] ) );
			return <HeaderCount count={ 12 } />;
		};
		const { container } = render( <App label="Ads" Screen={ ListScreen } /> );
		expect( container.querySelector( '.newspack-page__header' ) ).toContainElement( screen.getByRole( 'link', { name: 'Add Ad' } ) );
		expect( screen.getByRole( 'heading', { level: 1 } ) ).toHaveTextContent( '(12)' );
	} );

	it( 'shows no count in the standalone header for an empty list', () => {
		const EmptyScreen = () => <HeaderCount count={ 0 } />;
		render( <App label="Ads" Screen={ EmptyScreen } /> );
		expect( screen.getByRole( 'heading', { level: 1 } ).textContent ).toBe( 'Ads' );
	} );
} );
