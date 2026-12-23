/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import SortableNewsletterListControl from './';

describe( 'SortableNewsletterListControl', () => {
	it( 'names each arrow after the list it moves and marks the ones that cannot move', () => {
		const onChange = jest.fn();
		render(
			<SortableNewsletterListControl
				lists={ [
					{ id: 1, name: 'Daily', active: true },
					{ id: 2, name: 'Weekly', active: true },
				] }
				selected={ [ { id: 1 }, { id: 2 } ] }
				onChange={ onChange }
			/>
		);
		expect( screen.getByRole( 'button', { name: 'Move Daily up' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( screen.getByRole( 'button', { name: 'Move Daily down' } ) ).toHaveAttribute( 'aria-disabled', 'false' );
		expect( screen.getByRole( 'button', { name: 'Move Weekly down' } ) ).toHaveAttribute( 'aria-disabled', 'true' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Move Weekly down' } ) );
		expect( onChange ).not.toHaveBeenCalled();

		fireEvent.click( screen.getByRole( 'button', { name: 'Move Weekly up' } ) );
		expect( onChange ).toHaveBeenCalledWith( [ { id: 2 }, { id: 1 } ] );
	} );
} );
