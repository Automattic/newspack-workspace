/**
 * Each section of the Metering page edits one audience's allowance and banner, and its
 * preview shows that audience's banner.
 */

/**
 * External dependencies
 */
import { render, screen, fireEvent, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import AudienceMeter from './audience-meter';

const SITE_METER = { anonymous_count: 3, registered_count: 10, anonymous_period: 'week', registered_period: 'month' };
const BANNER = { enabled: 1, style: 'light', cta_type: 'url', cta_url: 'https://example.com', button_label: 'Join' };

const metered = scope => ( { active: true, access_rules: [], metering: { enabled: true, count: 5, period: 'month', scope } } );
const GATE = { id: 1, title: 'Investigations', status: 'publish', registration: metered( 'site' ), custom_access: metered( 'gate' ) };

const renderSection = ( props = {} ) => {
	const onSiteMeterChange = jest.fn();
	const { container } = render(
		<AudienceMeter
			audience="anonymous"
			gates={ [ GATE ] }
			siteMeter={ SITE_METER }
			savedSiteMeter={ SITE_METER }
			onSiteMeterChange={ onSiteMeterChange }
			countdown={ BANNER }
			onCountdownChange={ jest.fn() }
			{ ...props }
		/>
	);
	return { onSiteMeterChange, preview: container.querySelector( '.newspack-countdown-banner__cta-preview' ) };
};

describe( 'AudienceMeter', () => {
	it( "previews each audience's own allowance, and a sign-in link only for signed-out readers", () => {
		const { preview: signedOut } = renderSection();
		expect( signedOut ).toHaveTextContent( '1/3 free articles this week' );
		expect( signedOut ).toHaveTextContent( 'Sign in or register' );

		const { preview: signedIn } = renderSection( { audience: 'registered' } );
		expect( signedIn ).toHaveTextContent( '1/10 free articles this month' );
		expect( signedIn ).not.toHaveTextContent( 'Sign in or register' );
	} );

	it( "changes only its own audience's allowance", () => {
		const { onSiteMeterChange } = renderSection( { audience: 'registered' } );

		fireEvent.click( screen.getByRole( 'radio', { name: 'Weekly' } ) );

		expect( onSiteMeterChange ).toHaveBeenCalledWith( { registered_period: 'week' } );
	} );

	it( 'drops the link where the button already opens the sign-in modal', () => {
		const { preview } = renderSection( { countdown: { ...BANNER, cta_type: 'signin' } } );

		expect( within( preview ).getByText( 'Join' ) ).toBeInTheDocument();
		expect( preview ).not.toHaveTextContent( 'Sign in or register' );
	} );

	it( 'does not offer signed-in readers the sign-in modal, and says so when it was already chosen', () => {
		const { preview } = renderSection( { audience: 'registered', countdown: { ...BANNER, cta_type: 'signin' } } );

		expect( screen.queryByRole( 'radio', { name: 'Sign-in modal' } ) ).not.toBeInTheDocument();
		expect( screen.getByText( /this banner has no button/ ) ).toBeInTheDocument();
		expect( within( preview ).queryByText( 'Join' ) ).not.toBeInTheDocument();
	} );

	it( 'hides the banner fields and preview while the banner is disabled', () => {
		const { preview } = renderSection( { countdown: { ...BANNER, enabled: 0 } } );

		expect( preview ).toBeNull();
		expect( screen.queryByRole( 'textbox', { name: 'Message' } ) ).not.toBeInTheDocument();
	} );

	it( 'names a gate with its own allowance only in the section of the audience it applies to', () => {
		renderSection();
		expect( screen.queryByText( /has its own allowance/ ) ).not.toBeInTheDocument();

		renderSection( { audience: 'registered' } );
		expect( screen.getByText( /The Investigations gate has its own allowance/ ) ).toBeInTheDocument();
	} );
} );
