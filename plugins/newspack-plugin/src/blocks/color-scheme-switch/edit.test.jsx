/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from './edit';

jest.mock( '@wordpress/block-editor', () => ( {
	useBlockProps: props => props,
	Warning: ( { actions, children } ) => (
		<div role="note">
			{ children }
			{ actions }
		</div>
	),
} ) );

describe( 'Light and Dark Switch edit', () => {
	afterEach( () => {
		delete window.newspack_blocks;
	} );

	it( 'shows the Simple style by default, with both icons for the stylesheet to pick from', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '1' };
		const { container } = render( <Edit attributes={ {} } /> );
		expect( screen.getByText( 'Switch to light mode' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Switch to dark mode' ) ).toBeInTheDocument();
		expect( container.querySelectorAll( 'svg' ) ).toHaveLength( 2 );
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );

	it( 'shows a labeled switch in the Toggle style', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '1' };
		const { container } = render( <Edit attributes={ { className: 'is-style-toggle' } } /> );
		expect( screen.getByText( 'Dark mode' ) ).toBeInTheDocument();
		const toggle = container.querySelector( '.newspack-ui__switch' );
		expect( toggle ).toHaveClass( 'newspack-ui__switch--inherit-color' );
		expect( toggle ).not.toHaveClass( 'newspack-ui__switch--icons' );
		expect( screen.getByText( 'Dark mode' ) ).not.toHaveClass( 'screen-reader-text' );
	} );

	it( 'shows the sun and moon switch, labeled only for screen readers, in the Day and night style', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '1' };
		const { container } = render( <Edit attributes={ { className: 'is-style-day-night' } } /> );
		const toggle = container.querySelector( '.newspack-ui__switch' );
		expect( toggle ).toHaveClass( 'newspack-ui__switch--icons' );
		expect( screen.getByText( 'Dark mode' ) ).toHaveClass( 'screen-reader-text' );
		const SUN_RAY = encodeURIComponent( 'M3 12' );
		expect( toggle.style.getPropertyValue( '--newspack-ui-switch-icon-off' ) ).toContain( SUN_RAY );
		expect( toggle.style.getPropertyValue( '--newspack-ui-switch-icon-on' ) ).toContain( 'data:image/svg+xml' );
		expect( toggle.style.getPropertyValue( '--newspack-ui-switch-icon-on' ) ).not.toContain( SUN_RAY );
	} );

	it( 'shows the Simple style for an unknown style', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '1' };
		render( <Edit attributes={ { className: 'is-style-unknown' } } /> );
		expect( screen.getByText( 'Switch to dark mode' ) ).toBeInTheDocument();
	} );

	it( 'shows a notice with a link to the setting when dark mode is off', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '', dark_mode_settings_url: '/settings' };
		render( <Edit attributes={ {} } /> );
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Dark mode is off' );
		expect( screen.getByRole( 'link', { name: /Open settings/ } ) ).toHaveAttribute( 'href', '/settings' );
	} );

	it( 'leaves the link out for users who cannot change the setting', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '', dark_mode_settings_url: '' };
		render( <Edit attributes={ {} } /> );
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
	} );
} );
