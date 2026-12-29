/**
 * Closing an overlay on a gated page is reported as the reader dismissing the
 * gate's sign-in or checkout modal. A campaign prompt can be open over the gate
 * too, and closing it must not be counted as a gate dismissal.
 */

const mockSendEvent = jest.fn();

jest.mock( './preview-links', () => ( { propagateGatePreviewParams: jest.fn() } ) );
jest.mock( '../reader-activation/analytics', () => ( {
	getEventPayload: payload => payload,
	sendEvent: ( ...args ) => mockSendEvent( ...args ),
} ) );
jest.mock( '../reader-activation/utils', () => ( { debugLog: jest.fn() } ) );
jest.mock( '../shared/js/cta-attribution', () => ( { persistCtaAttribution: jest.fn() } ) );
jest.mock( './gate.scss', () => ( {} ), { virtual: true } );

it( 'reports a closed modal as a gate dismissal, but not a closed prompt', () => {
	global.newspack_content_gate = { metadata: { gate_post_id: 123 } };
	window.newspackRAS = [];
	window.gtag = jest.fn();
	window.newspackReaderActivation = { getActivities: () => [], getPendingCheckout: () => null };
	document.body.innerHTML = '<div class="newspack-content-gate__gate"></div>';
	require( './gate' );

	const listeners = {};
	const ras = {
		on: ( event, listener ) => ( listeners[ event ] = listener ),
		overlays: { get: () => [] },
		store: { get: () => 0, set: () => {} },
	};
	window.newspackRAS.forEach( callback => callback( ras ) );
	const countDismissals = () => mockSendEvent.mock.calls.filter( ( [ payload ] ) => 'dismissed' === payload.action ).length;

	listeners.overlay( { detail: { overlays: [], removed: 'prompt_id_1' } } );
	expect( countDismissals() ).toBe( 0 );

	listeners.overlay( { detail: { overlays: [], removed: 'auth-modal' } } );
	expect( countDismissals() ).toBe( 1 );
} );
