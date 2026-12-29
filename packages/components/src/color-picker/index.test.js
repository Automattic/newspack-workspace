/**
 * External dependencies
 */
import { render, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ColorPicker from './';

describe( 'ColorPicker', () => {
	it( 'should render the label', () => {
		const { getByText } = render( <ColorPicker label="Background color" onChange={ () => {} } /> );
		expect( getByText( 'Background color' ) ).toBeInTheDocument();
	} );

	it( 'should render help text', () => {
		const { getByText } = render( <ColorPicker label="Background color" help="Choose a color" onChange={ () => {} } /> );
		expect( getByText( 'Choose a color' ) ).toBeInTheDocument();
	} );

	it( 'should start collapsed', () => {
		const { getByRole } = render( <ColorPicker label="Background color" onChange={ () => {} } /> );
		expect( getByRole( 'button' ) ).toHaveAttribute( 'aria-expanded', 'false' );
	} );

	it( 'should expand when the expander is clicked', () => {
		const { getByRole } = render( <ColorPicker label="Background color" onChange={ () => {} } /> );
		const expander = getByRole( 'button' );
		fireEvent.click( expander );
		expect( expander ).toHaveAttribute( 'aria-expanded', 'true' );
	} );

	it( 'should pick white expander text on orange and black on yellow', () => {
		const orange = render( <ColorPicker label="Background color" color="#e65100" onChange={ () => {} } /> );
		expect( orange.getByRole( 'button' ).style.color ).toBe( 'white' );
		orange.unmount();
		const yellow = render( <ColorPicker label="Background color" color="#ffcc00" onChange={ () => {} } /> );
		expect( yellow.getByRole( 'button' ).style.color ).toBe( 'black' );
	} );

	it( 'should associate label via aria-labelledby', () => {
		const { getByRole, getByText } = render( <ColorPicker label="Background color" onChange={ () => {} } /> );
		const expander = getByRole( 'button' );
		const label = getByText( 'Background color' );
		expect( expander.getAttribute( 'aria-labelledby' ) ).toBe( label.id );
	} );

	it( 'should associate help text via aria-describedby when help is provided', () => {
		const { getByRole, getByText } = render( <ColorPicker label="Background color" help="Choose a color" onChange={ () => {} } /> );
		const expander = getByRole( 'button' );
		const help = getByText( 'Choose a color' );
		expect( expander.getAttribute( 'aria-describedby' ) ).toBe( help.id );
	} );

	it( 'should keep help attached to the swatch when an action sits beside it', () => {
		const { getByRole, getByText } = render(
			<ColorPicker label="Background color" help="Choose a color" action={ <button>Reset</button> } onChange={ () => {} } />
		);
		expect( getByRole( 'button', { name: 'Background color' } ).getAttribute( 'aria-describedby' ) ).toBe( getByText( 'Choose a color' ).id );
		expect( getByRole( 'button', { name: 'Reset' } ) ).toBeInTheDocument();
	} );

	it( 'should not set aria-describedby when no help is provided', () => {
		const { getByRole } = render( <ColorPicker label="Background color" onChange={ () => {} } /> );
		expect( getByRole( 'button' ) ).not.toHaveAttribute( 'aria-describedby' );
	} );

	describe( 'when disabled', () => {
		it( 'should not open on click', () => {
			const { getByRole } = render( <ColorPicker label="Background color" disabled onChange={ () => {} } /> );
			const expander = getByRole( 'button' );
			fireEvent.click( expander );
			expect( expander ).toHaveAttribute( 'aria-expanded', 'false' );
			expect( expander ).toHaveAttribute( 'aria-disabled', 'true' );
		} );

		it( 'should not open on Enter', () => {
			const { getByRole } = render( <ColorPicker label="Background color" disabled onChange={ () => {} } /> );
			const expander = getByRole( 'button' );
			fireEvent.keyDown( expander, { key: 'Enter', keyCode: 13 } );
			expect( expander ).toHaveAttribute( 'aria-expanded', 'false' );
		} );

		it( 'should stay closed once re-enabled if it was open when disabled', () => {
			const { getByRole, rerender } = render( <ColorPicker label="Background color" onChange={ () => {} } /> );
			fireEvent.click( getByRole( 'button' ) );
			rerender( <ColorPicker label="Background color" disabled onChange={ () => {} } /> );
			rerender( <ColorPicker label="Background color" onChange={ () => {} } /> );
			expect( getByRole( 'button' ) ).toHaveAttribute( 'aria-expanded', 'false' );
		} );
	} );

	it( 'should close when the open swatch is pressed, and on a press elsewhere', () => {
		const { getByRole } = render( <ColorPicker label="Background color" onChange={ () => {} } /> );
		const expander = getByRole( 'button', { name: 'Background color' } );
		const press = element => {
			fireEvent.mouseDown( element );
			fireEvent.click( element );
		};
		press( expander );
		expect( expander ).toHaveAttribute( 'aria-expanded', 'true' );
		press( expander );
		expect( expander ).toHaveAttribute( 'aria-expanded', 'false' );
		press( expander );
		press( document.body );
		expect( expander ).toHaveAttribute( 'aria-expanded', 'false' );
	} );

	describe( 'Escape', () => {
		const renderInHost = () => {
			const onHostKeyDown = jest.fn();
			const utils = render(
				// eslint-disable-next-line jsx-a11y/no-static-element-interactions
				<div onKeyDown={ onHostKeyDown }>
					<ColorPicker label="Background color" onChange={ () => {} } />
				</div>
			);
			return { ...utils, onHostKeyDown, expander: utils.getByRole( 'button', { name: 'Background color' } ) };
		};

		it( 'should close the picker from inside it, focus the swatch, and keep the key from the host', () => {
			const { container, expander, onHostKeyDown } = renderInHost();
			fireEvent.click( expander );
			const input = container.querySelector( '.newspack-color-picker__main input' );
			input.focus();
			const notPrevented = fireEvent.keyDown( input, { key: 'Escape' } );
			expect( expander ).toHaveAttribute( 'aria-expanded', 'false' );
			expect( expander ).toHaveFocus();
			expect( notPrevented ).toBe( false );
			expect( onHostKeyDown ).not.toHaveBeenCalled();
		} );

		it( 'should close the picker when pressed on the swatch', () => {
			const { expander, onHostKeyDown } = renderInHost();
			fireEvent.click( expander );
			fireEvent.keyDown( expander, { key: 'Escape' } );
			expect( expander ).toHaveAttribute( 'aria-expanded', 'false' );
			expect( onHostKeyDown ).not.toHaveBeenCalled();
		} );

		it( 'should reach the host while the picker is closed', () => {
			const { expander, onHostKeyDown } = renderInHost();
			const notPrevented = fireEvent.keyDown( expander, { key: 'Escape' } );
			expect( notPrevented ).toBe( true );
			expect( onHostKeyDown ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'should ignore an Escape that cancels an IME composition', () => {
			const { expander } = renderInHost();
			fireEvent.click( expander );
			fireEvent.keyDown( expander, { key: 'Escape', isComposing: true } );
			expect( expander ).toHaveAttribute( 'aria-expanded', 'true' );
		} );
	} );
} );
