/**
 * External dependencies
 */
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { UpdatedDateControl } from './inspector';

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children, group } ) => (
		<div data-testid="inspector" data-group={ group }>
			{ children }
		</div>
	),
} ) );

describe( 'UpdatedDateControl', () => {
	it( 'offers the updated date options on a published date block', () => {
		render( <UpdatedDateControl attributes={ {} } setAttributes={ jest.fn() } /> );

		expect( screen.getByRole( 'combobox', { name: 'Updated date' } ) ).toHaveValue( 'hide' );
		expect( screen.getByRole( 'option', { name: 'Hide' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'option', { name: 'Same line' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'option', { name: 'Next line' } ) ).toBeInTheDocument();
		expect( screen.getByText( 'Shows only if the post was edited after it was published.' ) ).toBeInTheDocument();
		expect( screen.getByTestId( 'inspector' ) ).toHaveAttribute( 'data-group', 'settings' );
	} );

	it( 'shows the saved setting', () => {
		render( <UpdatedDateControl attributes={ { newspackUpdatedDate: 'next-line' } } setAttributes={ jest.fn() } /> );

		expect( screen.getByRole( 'combobox', { name: 'Updated date' } ) ).toHaveValue( 'next-line' );
	} );

	it( 'saves the chosen option to the block', () => {
		const setAttributes = jest.fn();
		render( <UpdatedDateControl attributes={ {} } setAttributes={ setAttributes } /> );

		fireEvent.change( screen.getByRole( 'combobox', { name: 'Updated date' } ), { target: { value: 'same-line' } } );

		expect( setAttributes ).toHaveBeenCalledWith( { newspackUpdatedDate: 'same-line' } );
	} );

	it( 'is not offered on an updated date block', () => {
		render(
			<UpdatedDateControl
				attributes={ { metadata: { bindings: { datetime: { source: 'core/post-data', args: { field: 'modified' } } } } } }
				setAttributes={ jest.fn() }
			/>
		);

		expect( screen.queryByTestId( 'inspector' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Updated date' ) ).not.toBeInTheDocument();
	} );

	it( 'is not offered on a date set by hand', () => {
		render( <UpdatedDateControl attributes={ { datetime: '2026-01-01T00:00:00' } } setAttributes={ jest.fn() } /> );

		expect( screen.queryByText( 'Updated date' ) ).not.toBeInTheDocument();
	} );
} );
