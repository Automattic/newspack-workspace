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

type MockState = {
	canEditSite?: boolean;
	canEditStyles?: boolean;
	title?: string;
	userStyles?: object;
	themeStyles?: object;
};

let mockState: MockState = {};
const mockRequests: string[] = [];

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( selector: ( select: () => unknown ) => unknown ) =>
		selector( () => ( {
			canUser: ( action: string, resource: { name: string } ) => ( resource.name === 'site' ? mockState.canEditSite : mockState.canEditStyles ),
			getEditedEntityRecord: ( kind: string, name: string ) => {
				mockRequests.push( `edit:${ name }` );
				return name === 'site' ? { title: mockState.title } : mockState.userStyles;
			},
			getEntityRecord: ( kind: string, name: string, key: string, query: { context: string } ) => {
				mockRequests.push( `${ query.context }:${ name }` );
				return mockState.userStyles;
			},
			__experimentalGetCurrentGlobalStylesId: () => '7',
			__experimentalGetCurrentThemeBaseGlobalStyles: () => mockState.themeStyles,
		} ) ),
} ) );

const styles = ( elements: object ) => ( { styles: { elements } } );
const font = ( fontFamily: string ) => ( { typography: { fontFamily } } );

function Probe( { isShown = true }: { isShown?: boolean } ) {
	const { title, fontFamily } = useSiteTitle( isShown );
	return <span data-font={ fontFamily ?? '' }>{ title || 'none' }</span>;
}

describe( 'Site title in place of a logo', () => {
	beforeEach( () => {
		mockState = {};
		mockRequests.length = 0;
		( getEditorData as jest.Mock ).mockReturnValue( {
			site_name: 'Saved Title',
			home_url: 'https://example.com/',
			heading_font: 'Georgia, serif',
		} );
	} );

	it( 'reads preset references as core does', () => {
		expect( toCssFont( 'var:preset|font-family|fraunces' ) ).toBe( 'var(--wp--preset--font-family--fraunces)' );
		expect( toCssFont( 'var:preset|font-family|ebGaramond' ) ).toBe( 'var(--wp--preset--font-family--eb-garamond)' );
		expect( toCssFont( 'var(--wp--preset--font-family--jost)' ) ).toBe( 'var(--wp--preset--font-family--jost)' );
		expect( toCssFont( undefined ) ).toBeUndefined();
		expect( toCssFont( '' ) ).toBeUndefined();
		expect( toCssFont( { ref: 'styles.typography.fontFamily' } ) ).toBeUndefined();
	} );

	it( 'takes top-level headings first in any layer, as the merged styles do', () => {
		mockState = {
			canEditStyles: true,
			userStyles: styles( { heading: font( 'var:preset|font-family|fraunces' ) } ),
			themeStyles: styles( { h1: font( 'var:preset|font-family|jost' ) } ),
		};
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'var(--wp--preset--font-family--jost)' );
	} );

	it( 'skips a font that refers to another style instead of breaking the block', () => {
		mockState = {
			canEditStyles: true,
			userStyles: styles( { h1: { typography: { fontFamily: { ref: 'styles.typography.fontFamily' } } } } ),
			themeStyles: styles( { heading: font( 'var:preset|font-family|inter' ) } ),
		};
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'var(--wp--preset--font-family--inter)' );
	} );

	it( 'keeps the font the page came with, without a request, until it knows what the user can do', () => {
		mockState = { canEditStyles: undefined, userStyles: styles( { heading: font( 'var:preset|font-family|fraunces' ) } ) };
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'Georgia, serif' );
		expect( mockRequests ).toEqual( [] );
	} );

	it( 'keeps the font the page came with until the theme’s styles load', () => {
		mockState = { canEditStyles: true, userStyles: styles( { heading: font( 'var:preset|font-family|fraunces' ) } ) };
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'Georgia, serif' );
	} );

	it( 'follows the title and the style variation being edited, top-level headings first', () => {
		mockState = {
			canEditSite: true,
			canEditStyles: true,
			title: 'Edited Title',
			userStyles: styles( { h1: font( 'var:preset|font-family|jost' ), heading: font( 'var:preset|font-family|fraunces' ) } ),
			themeStyles: styles( { heading: font( 'var:preset|font-family|inter' ) } ),
		};
		render( <Probe /> );
		expect( screen.getByText( 'Edited Title' ) ).toHaveAttribute( 'data-font', 'var(--wp--preset--font-family--jost)' );
		expect( mockRequests ).toContain( 'edit:globalStyles' );
	} );

	it( 'falls back to the theme once the site’s styles have loaded without a font', () => {
		mockState = { canEditStyles: true, userStyles: { styles: {} }, themeStyles: styles( { heading: font( 'var:preset|font-family|inter' ) } ) };
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'var(--wp--preset--font-family--inter)' );
	} );

	it( 'keeps the font the page came with until the site’s styles load', () => {
		mockState = { canEditStyles: true, themeStyles: styles( { heading: font( 'var:preset|font-family|inter' ) } ) };
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'Georgia, serif' );
	} );

	it( 'reads the styles in view context for users who cannot change them', () => {
		mockState = { canEditStyles: false, userStyles: styles( { heading: font( 'var:preset|font-family|fraunces' ) } ), themeStyles: styles( {} ) };
		render( <Probe /> );
		expect( screen.getByText( 'Saved Title' ) ).toHaveAttribute( 'data-font', 'var(--wp--preset--font-family--fraunces)' );
		expect( mockRequests ).toEqual( [ 'view:globalStyles' ] );
	} );

	it( 'reads nothing when the block shows a logo', () => {
		render( <Probe isShown={ false } /> );
		expect( screen.getByText( 'none' ) ).toHaveAttribute( 'data-font', '' );
		expect( mockRequests ).toEqual( [] );
	} );

	it( 'links home as core’s Site Title block does', () => {
		const { container } = render( <SiteTitle title="Edited Title" isLink={ true } /> );
		expect( container.querySelector( 'p.wp-block-site-title > a[rel="home"]' ) ).toHaveAttribute( 'href', 'https://example.com/' );
		expect( screen.getByRole( 'link', { name: 'Edited Title' } ) ).toBeInTheDocument();
	} );
} );
