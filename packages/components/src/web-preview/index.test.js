/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import WebPreview from './';

describe( 'WebPreview', () => {
	it.each( [
		[ 'its title', { title: 'Homepage' }, 'Homepage' ],
		[ 'a default name', {}, 'Preview' ],
	] )( 'opens in a dialog with %s', ( _, props, name ) => {
		render( <WebPreview url="about:blank" label="Open" { ...props } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Open' } ) );
		expect( screen.getByRole( 'dialog', { name } ) ).toBeInTheDocument();
	} );
} );
