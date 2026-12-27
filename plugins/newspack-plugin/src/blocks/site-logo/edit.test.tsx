/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';

/**
 * Internal dependencies
 */
import Edit from './edit';
import type { LogoImages } from '../../site-logos';
import useSiteLogos, { getEditorData } from './use-site-logos';

jest.mock( './use-site-logos', () => ( { __esModule: true, default: jest.fn(), getEditorData: jest.fn() } ) );
const mockSiteTitle = { title: 'The Riverbend Gazette', fontFamily: 'var(--wp--preset--font-family--fraunces)' };
const mockUseSiteTitle = jest.fn( ( isShown: boolean ) => ( isShown ? mockSiteTitle : { title: '', fontFamily: undefined } ) );
jest.mock( './site-title', () => ( {
	__esModule: true,
	...jest.requireActual( './site-title' ),
	useSiteTitle: ( isShown: boolean ) => mockUseSiteTitle( isShown ),
} ) );
jest.mock( '@wordpress/blocks', () => ( { getBlockType: jest.fn(), switchToBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	store: 'core/block-editor',
	useBlockProps: ( props = {} ) => props,
	BlockControls: ( { children }: { children: React.ReactNode } ) => <div>{ children }</div>,
	useSettings: () => [ undefined ],
	InspectorControls: ( { children }: { children: React.ReactNode } ) => <div>{ children }</div>,
	BlockSettingsMenuControls: () => null,
} ) );

register(
	createReduxStore( 'core/block-editor', {
		reducer: ( state = {} ) => state,
		actions: {
			replaceBlocks: () => ( { type: 'REPLACE' } ),
			__unstableMarkNextChangeAsNotPersistent: () => ( { type: 'MARK' } ),
		},
		selectors: { wasBlockJustInserted: () => false, canRemoveBlock: () => false, getBlock: () => null },
	} )
);

const logo = { id: 1, url: 'logo.png', alt: 'Gazette' };
const reversed = { id: 2, url: 'logo-reversed.png', alt: 'Gazette' };
const attributes = { logo: 'logo', inDarkMode: 'switch', isLink: true, linkTarget: '_self' } as const;

const setup = ( {
	logos = {},
	data = {},
	setLogo = jest.fn(),
	...overrides
}: { logos?: LogoImages; data?: object; setLogo?: jest.Mock | null; inDarkMode?: 'keep' } = {} ) => {
	( useSiteLogos as jest.Mock ).mockReturnValue( { logos, setLogo: setLogo ?? undefined } );
	( getEditorData as jest.Mock ).mockReturnValue( { has_dark_mode: true, is_email: false, home_url: 'https://example.com/', ...data } );
	const setAttributes = jest.fn();
	const { container } = render(
		<Edit attributes={ { ...attributes, ...overrides } } setAttributes={ setAttributes } clientId="1" isSelected={ true } />
	);
	return { setAttributes, preview: [ ...container.querySelectorAll( 'img[class*="preview"]' ) ].map( image => image.getAttribute( 'src' ) ) };
};

describe( 'Site Logo block', () => {
	beforeEach( () => {
		mockUseSiteTitle.mockImplementation( ( isShown: boolean ) => ( isShown ? mockSiteTitle : { title: '', fontFamily: undefined } ) );
	} );

	it( 'previews both versions of a logo that switches', () => {
		expect( setup( { logos: { logo, 'logo-reversed': reversed } } ).preview ).toEqual( [ 'logo.png', 'logo-reversed.png' ] );
	} );

	it( 'previews one when the logo is kept', () => {
		expect( setup( { logos: { logo, 'logo-reversed': reversed }, inDarkMode: 'keep' } ).preview ).toEqual( [] );
	} );

	it( 'does not switch in an email', () => {
		expect( setup( { logos: { logo, 'logo-reversed': reversed }, data: { is_email: true } } ).preview ).toEqual( [] );
		expect( screen.queryByText( 'In dark mode' ) ).not.toBeInTheDocument();
	} );

	it( 'picks a logo and keeps its image for when the plugin is off', () => {
		const { setAttributes } = setup( { logos: { logo, 'logo-reversed': reversed } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Logo, reversed' } ) );
		expect( setAttributes ).toHaveBeenCalledWith( {
			logo: 'logo-reversed',
			fallbackUrl: 'logo-reversed.png',
			fallbackAlt: 'Gazette',
			fallbackHref: 'https://example.com/',
		} );
	} );

	it( 'lets users who cannot change site settings pick a logo, not change one', () => {
		setup( { logos: { logo, 'logo-reversed': reversed }, setLogo: null } );
		expect( screen.getByRole( 'button', { name: 'Logo, reversed' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: /Actions for/ } ) ).not.toBeInTheDocument();
	} );

	it( 'shows the site title in the heading font when the site has no logo', () => {
		setup();
		expect( screen.getByRole( 'link', { name: 'The Riverbend Gazette' } ) ).toBeInTheDocument();
		expect( document.querySelector( '.wp-block-site-title' )?.parentElement ).toHaveStyle( {
			fontFamily: 'var(--wp--preset--font-family--fraunces)',
		} );
		expect( screen.getByRole( 'button', { name: 'Add Logo' } ) ).toBeInTheDocument();
	} );

	it( 'leaves out the image settings while it shows the title, and keeps the logo picker', () => {
		setup();
		expect( screen.queryByText( 'In dark mode' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'slider', { name: 'Image width' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'group', { name: 'Logo' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'checkbox', { name: 'Link to Home' } ) ).toBeInTheDocument();
	} );

	it( 'shows the title as plain text when the block does not link', () => {
		( useSiteLogos as jest.Mock ).mockReturnValue( { logos: {}, setLogo: undefined } );
		( getEditorData as jest.Mock ).mockReturnValue( { has_dark_mode: false, is_email: false } );
		render( <Edit attributes={ { ...attributes, isLink: false } } setAttributes={ jest.fn() } clientId="1" isSelected={ false } /> );
		expect( screen.getByText( 'The Riverbend Gazette' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Add Logo' } ) ).not.toBeInTheDocument();
	} );

	it( 'asks for a logo in an email, which prints nothing without one', () => {
		setup( { data: { is_email: true } } );
		expect( screen.queryByText( 'The Riverbend Gazette' ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Add Logo' } ) ).toBeInTheDocument();
	} );

	it( 'asks for a logo when the site has no title either, as the page shows nothing', () => {
		mockUseSiteTitle.mockReturnValue( { title: ' ', fontFamily: undefined } );
		setup();
		expect( document.querySelector( '.wp-block-site-title' ) ).not.toBeInTheDocument();
		expect( screen.getAllByRole( 'button', { name: 'Add Logo' } ) ).toHaveLength( 1 );
	} );

	it( 'shows the logo, not the title, once one is set', () => {
		mockUseSiteTitle.mockClear();
		setup( { logos: { logo } } );
		expect( screen.getByRole( 'slider', { name: 'Image width' } ) ).toBeInTheDocument();
		expect( screen.getByText( 'In dark mode' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'checkbox', { name: 'Link image to home' } ) ).toBeInTheDocument();
		expect( mockUseSiteTitle ).toHaveBeenCalledWith( false );
		expect( screen.queryByText( 'The Riverbend Gazette' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Add Logo' } ) ).not.toBeInTheDocument();
	} );
} );
