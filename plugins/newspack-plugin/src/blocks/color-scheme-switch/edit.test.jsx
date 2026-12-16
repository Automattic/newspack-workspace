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

	it( 'shows both options', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '1' };
		render( <Edit attributes={ {} } /> );
		expect( screen.getByText( 'Light' ) ).not.toHaveClass( 'screen-reader-text' );
		expect( screen.getByText( 'Dark' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );

	it( 'hides the labels in the Icon only style', () => {
		window.newspack_blocks = { is_dark_mode_enabled: '1' };
		render( <Edit attributes={ { className: 'is-style-icon-only' } } /> );
		expect( screen.getByText( 'Light' ) ).toHaveClass( 'screen-reader-text' );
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
