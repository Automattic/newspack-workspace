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
		expect( container.querySelector( '.newspack-color-scheme-switch__thumb' ) ).toBeInTheDocument();
	} );

	it( 'uses the Newspack UI segmented control in the Segmented style', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '1' };
		const { container } = render( <Edit attributes={ { className: 'is-style-segmented' } } /> );
		expect( screen.getByText( 'Light' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Dark' ) ).toBeInTheDocument();
		expect( container.querySelectorAll( '.newspack-ui__segmented-control__tabs .newspack-ui__button' ) ).toHaveLength( 2 );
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
