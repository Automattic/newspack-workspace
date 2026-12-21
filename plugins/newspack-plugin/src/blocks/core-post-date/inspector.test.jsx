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

		expect( screen.getByText( 'Updated date' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'radio', { name: 'Hide' } ) ).toBeChecked();
		expect( screen.getByRole( 'radio', { name: 'Same line' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'radio', { name: 'Next line' } ) ).toBeInTheDocument();
		expect( screen.getByText( 'Shows only if the post was edited after it was published.' ) ).toBeInTheDocument();
		expect( screen.getByTestId( 'inspector' ) ).toHaveAttribute( 'data-group', 'settings' );
	} );

	it( 'shows the saved setting', () => {
		render( <UpdatedDateControl attributes={ { newspackUpdatedDate: 'next-line' } } setAttributes={ jest.fn() } /> );

		expect( screen.getByRole( 'radio', { name: 'Next line' } ) ).toBeChecked();
	} );

	it( 'saves the chosen option to the block', () => {
		const setAttributes = jest.fn();
		render( <UpdatedDateControl attributes={ {} } setAttributes={ setAttributes } /> );

		fireEvent.click( screen.getByRole( 'radio', { name: 'Same line' } ) );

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
} );
