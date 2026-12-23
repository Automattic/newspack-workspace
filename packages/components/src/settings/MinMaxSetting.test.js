/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import MinMaxSetting from './MinMaxSetting';

describe( 'MinMaxSetting', () => {
	it( 'names both number inputs', () => {
		render( <MinMaxSetting min={ 1 } max={ 5 } onChangeMin={ () => {} } onChangeMax={ () => {} } /> );
		expect( screen.getByRole( 'spinbutton', { name: 'Minimum value' } ) ).toHaveValue( 1 );
		expect( screen.getByRole( 'spinbutton', { name: 'Maximum value' } ) ).toHaveValue( 5 );
	} );
} );
