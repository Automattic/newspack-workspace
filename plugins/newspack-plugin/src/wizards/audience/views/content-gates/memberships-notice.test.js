/**
 * The Memberships warning on the screens that edit content gates.
 *
 * Reads the flag in the wire format `wp_localize_script()` produces ('1' / ''),
 * not as a JS boolean, so a check that compared against `true` would fail here.
 */

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { withMembershipsNotice } from './memberships-notice';

// The real @wordpress/components cannot load in jsdom, and the banner is a slot
// fill with no slot here, so both pass their children straight through.
jest.mock( '@wordpress/components', () => {
	const React = require( 'react' );
	return {
		Notice: ( { children } ) => React.createElement( 'div', { role: 'alert' }, children ),
	};
} );

jest.mock( '../../../../../packages/components/src', () => ( {
	WizardBanner: ( { children } ) => children,
} ) );

const Section = () => <div>the real section</div>;
const WrappedSection = withMembershipsNotice( Section );

const setMembershipsActive = value => {
	window.newspackAudienceContentGates = { memberships_active: value };
};

describe( 'withMembershipsNotice', () => {
	afterEach( () => {
		delete window.newspackAudienceContentGates;
	} );

	it( 'warns alongside the section while Memberships is active', () => {
		setMembershipsActive( '1' );
		render( <WrappedSection /> );

		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( 'Some Access Control settings won’t take effect' );
		expect( screen.getByText( 'the real section' ) ).toBeInTheDocument();
	} );

	// Premium newsletter gates take no effect at all under Memberships, so that screen
	// supplies its own wording instead of the Access Control one.
	it( "shows the screen's own message in place of the Access Control wording", () => {
		setMembershipsActive( '1' );
		const ScreenSection = withMembershipsNotice( Section, 'Newsletter gates restrict nothing yet.' );
		render( <ScreenSection /> );

		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( 'Newsletter gates restrict nothing yet.' );
		expect( screen.getByRole( 'alert' ) ).not.toHaveTextContent( 'Some Access Control settings' );
	} );

	it.each( [
		[ 'inactive', '' ],
		[ 'not reported', undefined ],
	] )( 'renders only the section while Memberships is %s', ( _label, value ) => {
		setMembershipsActive( value );
		render( <WrappedSection /> );

		expect( screen.queryByRole( 'alert' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'the real section' ) ).toBeInTheDocument();
	} );
} );
