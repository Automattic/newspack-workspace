/**
 * The Memberships warning on the Access Control screens.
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
	window.newspackAudienceContentGates = { feeds_governed_by_memberships: value };
};

describe( 'withMembershipsNotice', () => {
	afterEach( () => {
		delete window.newspackAudienceContentGates;
	} );

	it( 'warns above the section while Memberships is active', () => {
		setMembershipsActive( '1' );
		render( <WrappedSection /> );

		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( 'Content gates set up here won’t restrict any content' );
		expect( screen.getByText( 'the real section' ) ).toBeInTheDocument();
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
