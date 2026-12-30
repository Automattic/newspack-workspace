/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from './edit';

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	RichText: ( { value, placeholder } ) => <span>{ value || placeholder }</span>,
	useBlockProps: props => ( { ...props, 'data-testid': 'button' } ),
	__experimentalUseBorderProps: () => ( {} ),
	__experimentalUseColorProps: () => ( {} ),
	__experimentalGetSpacingClassesAndStyles: () => ( {} ),
} ) );

const renderEdit = () => render( <Edit attributes={ { signedInLabel: 'My Account', signedOutLabel: 'Sign in' } } setAttributes={ jest.fn() } /> );

describe( 'My Account button Edit', () => {
	afterEach( () => {
		delete window.newspack_blocks;
	} );

	it( "shows on sites with Newspack's My Account, without Reader Activation too", () => {
		window.newspack_blocks = { has_reader_activation: '', has_newspack_account: '1' };
		renderEdit();
		expect( screen.getByTestId( 'button' ) ).toBeVisible();
		expect( screen.getByText( 'Sign in' ) ).toBeVisible();
	} );

	it( "is hidden on sites with WooCommerce's own My Account", () => {
		window.newspack_blocks = { has_reader_activation: '', has_newspack_account: '' };
		renderEdit();
		expect( screen.getByTestId( 'button' ) ).not.toBeVisible();
	} );
} );
