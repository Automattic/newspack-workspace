/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import SiteTitle, { toCssFont, useSiteTitle } from './site-title';
import { getEditorData } from './use-site-logos';

jest.mock( './use-site-logos', () => ( { getEditorData: jest.fn() } ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

let mockState: { canEdit?: boolean; title?: string; userFont?: string; themeFont?: string } = {};

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( selector: ( select: () => unknown ) => unknown ) =>
		selector( () => ( {
			canUser: () => mockState.canEdit,
			getEditedEntityRecord: ( kind: string, name: string ) =>
				name === 'site'
					? { title: mockState.title }
					: { styles: mockState.userFont ? { elements: { heading: { typography: { fontFamily: mockState.userFont } } } } : {} },
			__experimentalGetCurrentGlobalStylesId: () => '7',
			__experimentalGetCurrentThemeBaseGlobalStyles: () => ( {
				styles: { elements: { heading: { typography: { fontFamily: mockState.themeFont } } } },
			} ),
		} ) ),
} ) );

function Probe() {
	const { title, fontFamily } = useSiteTitle();
	return <span data-font={ fontFamily ?? '' }>{ title }</span>;
}

describe( 'Site title in place of a logo', () => {
	beforeEach( () => {
		mockState = {};
		( getEditorData as jest.Mock ).mockReturnValue( {
			site_name: 'Saved Title',
			home_url: 'https://example.com/',
			heading_font: 'Georgia, serif',
		} );
	} );

	it( 'reads preset references as CSS', () => {
		expect( toCssFont( 'var:preset|font-family|fraunces' ) ).toBe( 'var(--wp--preset--font-family--fraunces)' );
		expect( toCssFont( 'var(--wp--preset--font-family--jost)' ) ).toBe( 'var(--wp--preset--font-family--jost)' );
		expect( toCssFont( undefined ) ).toBeUndefined();
	} );

	it( 'follows the title and the style variation being edited', () => {
		mockState = { canEdit: true, title: 'Edited Title', userFont: 'var:preset|font-family|fraunces', themeFont: 'var:preset|font-family|inter' };
		render( <Probe /> );
		expect( screen.getByText( 'Edited Title' ) ).toHaveAttribute( 'data-font', 'var(--wp--preset--font-family--fraunces)' );
	} );

	it( 'falls back to the theme, then to the page data', () => {
		mockState = { themeFont: 'var:preset|font-family|inter' };
		const { unmount } = render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'var(--wp--preset--font-family--inter)' );
		unmount();
		mockState = {};
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'Georgia, serif' );
	} );

	it( 'links home as core’s Site Title block does', () => {
		mockState = { canEdit: true, title: 'Edited Title' };
		const { container } = render( <SiteTitle isLink={ true } /> );
		expect( container.querySelector( 'p.wp-block-site-title > a[rel="home"]' ) ).toHaveAttribute( 'href', 'https://example.com/' );
		expect( screen.getByRole( 'link', { name: 'Edited Title' } ) ).toBeInTheDocument();
	} );
} );
