/**
 * A profile read fails three ways, and each has to say which one it was: a person
 * who does not exist, a request that errored, and one that came back empty.
 *
 * When the read succeeds, the cards carry what a gifted subscription needs: who
 * gave it, a way to open it, and no offer to touch the giver's saved cards. The
 * refund and payment-link confirmations name the giver, who still pays, rather
 * than the reader holding the gift.
 *
 * A reader can also hold subscriptions that other sites of the network manage.
 * Those render as read-only cards, and nothing on them may reach a write flow:
 * the write endpoints resolve a subscription ID against this site's own
 * subscriptions, and a network item's ID belongs to another site.
 */

/**
 * External dependencies
 */
import { render, act, screen, fireEvent, cleanup, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import PersonProfile from './PersonProfile';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

jest.mock( '../../../../packages/components/src/wizard/store', () => ( { WIZARD_STORE_NAMESPACE: 'test/person-profile' } ) );

// Button is real enough to take a ref and to name the card's "more" toggle. Card
// and Grid pass their content through so the real SubscriptionCard, with its real
// "more" menu, renders inside the profile. SplitSection.Header renders its title as
// a heading, so the sections the profile lays out can be found.
jest.mock( '../../../../packages/components/src', () => ( {
	Button: require( 'react' ).forwardRef( ( { children, label, ...props }, ref ) => {
		// Component-only props that a DOM button would warn about.
		[ 'icon', 'size', 'showTooltip', 'isBusy', 'isDestructive' ].forEach( key => delete props[ key ] );
		return require( 'react' ).createElement( 'button', { ...props, 'aria-label': label || props[ 'aria-label' ], ref }, children );
	} ),
	// Like the real core Card, the body is drawn only for truthy children.
	Card: ( { children, __experimentalCoreProps } ) =>
		require( 'react' ).createElement(
			'div',
			null,
			__experimentalCoreProps?.header,
			children ? require( 'react' ).createElement( 'div', { 'data-testid': 'card-body' }, children ) : null
		),
	Divider: () => require( 'react' ).createElement( 'hr' ),
	CollapsibleGroup: Object.assign( ( { children } ) => require( 'react' ).createElement( 'div', null, children ), {
		Item: ( { title, description, children } ) =>
			require( 'react' ).createElement(
				'div',
				null,
				require( 'react' ).createElement( 'h3', null, title ),
				require( 'react' ).createElement( 'p', null, description ),
				children
			),
	} ),
	Grid: ( { children } ) => require( 'react' ).createElement( 'div', null, children ),
	// The money flows open in a modal; this one renders inline so its copy is queryable.
	Modal: ( { title, children } ) => require( 'react' ).createElement( 'div', { role: 'dialog', 'aria-label': title }, children ),
	Notice: ( { noticeText } ) => require( 'react' ).createElement( 'div', { role: 'alert' }, noticeText ),
	SectionHeader: ( { title, heading } ) => require( 'react' ).createElement( `h${ heading }`, null, title ),
	SplitSection: {
		Root: ( { children } ) => require( 'react' ).createElement( 'div', null, children ),
		Header: ( { title } ) => require( 'react' ).createElement( 'h2', null, title ),
		Content: ( { children } ) => require( 'react' ).createElement( 'div', null, children ),
	},
	StatusBadge: ( { children } ) => require( 'react' ).createElement( 'span', null, children ),
	TableCard: ( { children, after } ) => require( 'react' ).createElement( 'div', null, children, after || null ),
	Waiting: () => null,
	Router: { useParams: () => ( { id: '1' } ), useLocation: () => ( { search: '', pathname: '/subscribers/1' } ) },
} ) );

jest.mock( '../data/use-avatars', () => ( { SHOW_AVATARS: false, useAvatars: () => ( { avatars: {}, loading: false } ) } ) );

const setHeaderData = jest.fn( () => ( { type: 'NOOP' } ) );

register(
	createReduxStore( 'test/person-profile', {
		reducer: ( state = {} ) => state,
		actions: { setHeaderData },
	} )
);

/** The profile header's lines under the name: the email, then the muted meta lines. */
const headerLines = () => Array.from( document.querySelectorAll( '.newspack-subscribers__profile-header p' ) ).map( line => line.textContent );

/** The header's Support badge. */
const headerBadge = () => document.querySelector( '.newspack-subscribers__identity-name' ).lastElementChild;

const renderProfile = async () => {
	await act( async () => {
		render( <PersonProfile /> );
	} );
};

const notFoundError = () => Object.assign( new Error( 'Not found.' ), { code: 'newspack_subscriber_not_found' } );

describe( 'the person profile failure states', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		speak.mockClear();
	} );

	it( 'names a read that failed, quoting the server', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await renderProfile();

		expect( screen.getByText( /Could not load this reader: nope/ ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledWith( 'Could not load this reader: nope', 'assertive' );
	} );

	it( 'gives a read that came back empty its own sentence', async () => {
		apiFetch.mockResolvedValue( null );
		await renderProfile();

		expect( screen.getByText( /This reader could not be loaded\./ ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledWith( 'This reader could not be loaded.', 'assertive' );
	} );

	it( 'tells a missing person apart from a failed read, and offers a way back', async () => {
		apiFetch.mockRejectedValue( notFoundError() );
		await renderProfile();

		expect( screen.getByText( /could not be found/ ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Back to the list' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Retry' } ) ).not.toBeInTheDocument();
	} );

	it( 'returns focus to Retry when a retry fails again', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await renderProfile();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		} );

		expect( screen.getByRole( 'button', { name: 'Retry' } ) ).toHaveFocus();
	} );

	it( 'returns focus to the way back when a retry turns up a missing person', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await renderProfile();

		apiFetch.mockRejectedValue( notFoundError() );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		} );

		expect( screen.getByRole( 'button', { name: 'Back to the list' } ) ).toHaveFocus();
	} );

	it( 'leaves focus alone on the first failure', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		await renderProfile();

		expect( screen.getByRole( 'button', { name: 'Retry' } ) ).not.toHaveFocus();
	} );
} );

// An active, refundable plan whose data would normally allow a payment-method
// change: it charges a saved card and the reader holds a second usable one.
const subscription = overrides => ( {
	id: 31,
	plan: 'Weekly digest',
	status: 'active',
	startDate: '2026-01-05',
	lastPayment: '2026-02-05',
	nextBillingDate: '2026-03-05',
	amount: 10,
	currency: 'USD',
	billingPeriod: 'month',
	billingInterval: 1,
	refundableAmount: 10,
	paymentTokenId: 11,
	paymentGatewayId: 'stripe',
	isManual: false,
	editUrl: '/wp-admin/post.php?post=31&action=edit',
	giftedBy: null,
	...overrides,
} );

const profile = overrides => ( {
	id: 1,
	name: 'Rae Reader',
	email: 'rae@example.com',
	status: 'active',
	groups: [],
	subscriptions: [ subscription() ],
	paymentMethods: [
		{ id: 11, gatewayId: 'stripe', isExpired: false, isDefault: true },
		{ id: 12, gatewayId: 'stripe', isExpired: false, isDefault: false },
	],
	...overrides,
} );

const giver = { id: 7, name: 'Gale Giver', editUrl: '/wp-admin/user-edit.php?user_id=7' };

const renderCards = async data => {
	apiFetch.mockResolvedValue( data );
	await renderProfile();
};

/** Open a card's "more" menu and return its items. */
const openCardMenu = async name => {
	await act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name } ) );
	} );
	return screen.queryAllByRole( 'menuitem' );
};

describe( 'a gifted subscription on the profile', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'renders a Gifted by row on the gift only, linking to the giver', async () => {
		const own = subscription( { id: 32, plan: 'Annual supporter' } );
		await renderCards( profile( { subscriptions: [ subscription( { giftedBy: giver } ), own ] } ) );

		expect( screen.getByText( 'Annual supporter' ) ).toBeInTheDocument();
		expect( screen.getAllByText( 'Gifted by' ) ).toHaveLength( 1 );
		expect( screen.getByRole( 'link', { name: 'Gale Giver' } ) ).toHaveAttribute( 'href', giver.editUrl );
	} );

	it( 'names the giver without a link when their edit page is unknown', async () => {
		await renderCards( profile( { subscriptions: [ subscription( { giftedBy: { ...giver, editUrl: '' } } ) ] } ) );

		expect( screen.getByText( 'Gale Giver' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link', { name: 'Gale Giver' } ) ).not.toBeInTheDocument();
	} );

	it( 'never offers to change the payment method, since the saved cards are the giver’s', async () => {
		await renderCards( profile( { subscriptions: [ subscription( { giftedBy: giver } ) ] } ) );

		const labels = ( await openCardMenu( 'Subscription actions: Weekly digest' ) ).map( item => item.textContent );
		expect( labels ).toEqual( [ 'View subscription', 'Refund or cancel' ] );
	} );

	it( 'still offers the change on the same data when the subscription is not a gift', async () => {
		await renderCards( profile() );

		const labels = ( await openCardMenu( 'Subscription actions: Weekly digest' ) ).map( item => item.textContent );
		expect( labels ).toEqual( [ 'View subscription', 'Change payment method', 'Refund or cancel' ] );
	} );
} );

/** Open a card's "more" menu and choose the item with the given label. */
const chooseCardAction = async ( card, label ) => {
	const items = await openCardMenu( `Subscription actions: ${ card }` );
	await act( async () => {
		fireEvent.click( items.find( item => item.textContent === label ) );
	} );
};

describe( 'the money flows on a gifted subscription', () => {
	const gift = overrides => subscription( { giftedBy: giver, billingEmail: 'gale-billing@example.com', ...overrides } );
	const onHold = overrides => gift( { status: 'on-hold', canReactivate: true, canCharge: false, ...overrides } );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'says the refund goes to the giver, not to the reader holding the gift', async () => {
		await renderCards( profile( { subscriptions: [ gift() ] } ) );
		await chooseCardAction( 'Weekly digest', 'Refund or cancel' );

		expect(
			screen.getByText( /^Gale Giver will be refunded .*\. Rae Reader’s access continues and the gift renews normally\.$/ )
		).toBeInTheDocument();
		expect( screen.queryByText( /Rae Reader will be refunded/ ) ).not.toBeInTheDocument();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'radio', { name: 'Refund and cancel subscription' } ) );
		} );
		expect( screen.getByText( /^Gale Giver will be refunded .* and Rae Reader’s access ends immediately\.$/ ) ).toBeInTheDocument();
	} );

	it( 'names the reader whose gift is already ending when it is set to cancel', async () => {
		await renderCards( profile( { subscriptions: [ gift( { isPendingCancel: true } ) ] } ) );
		await chooseCardAction( 'Weekly digest', 'Refund or cancel' );

		expect(
			screen.getByText( /^Gale Giver will be refunded .*\. Rae Reader’s gift is already ending; a full refund may cancel it immediately\.$/ )
		).toBeInTheDocument();
	} );

	it( 'still names the reader where the line is about their access ending', async () => {
		await renderCards( profile( { subscriptions: [ gift() ] } ) );
		await chooseCardAction( 'Weekly digest', 'Refund or cancel' );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'radio', { name: 'Cancel only (no refund)' } ) );
		} );
		expect( screen.getByText( 'Rae Reader’s access ends immediately. No refund is issued.' ) ).toBeInTheDocument();
	} );

	it( 'names the reader as refunded when they paid for the subscription themselves', async () => {
		await renderCards( profile() );
		await chooseCardAction( 'Weekly digest', 'Refund or cancel' );

		expect( screen.getByText( /^Rae Reader will be refunded .* Their access continues/ ) ).toBeInTheDocument();
	} );

	it( "shows the giver's billing email as where the payment link goes, and confirms it", async () => {
		apiFetch.mockImplementation( ( { method } ) =>
			Promise.resolve( 'POST' === method ? { emailSent: true } : profile( { subscriptions: [ onHold() ] } ) )
		);
		await renderProfile();
		await chooseCardAction( 'Weekly digest', 'Reactivate' );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Continue' } ) );
		} );
		expect( screen.getByText( /A payment link will be emailed to gale-billing@example\.com\./ ) ).toBeInTheDocument();
		expect( within( screen.getByRole( 'dialog' ) ).queryByText( /rae@example\.com/ ) ).not.toBeInTheDocument();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Confirm' } ) );
		} );
		expect( screen.getByText( 'Payment link sent to gale-billing@example.com.' ) ).toBeInTheDocument();
	} );

	it( 'names the giver in the manual-return note when the gateway cannot refund on its own', async () => {
		apiFetch.mockImplementation( ( { method } ) =>
			Promise.resolve( 'POST' === method ? { refunded: 10, cancelled: false, gatewayRefund: false } : profile( { subscriptions: [ gift() ] } ) )
		);
		await renderProfile();
		await chooseCardAction( 'Weekly digest', 'Refund or cancel' );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Confirm' } ) );
		} );
		expect(
			screen.getByText( /The gateway does not refund automatically, so the payment must be returned to Gale Giver manually\./ )
		).toBeInTheDocument();
		expect( screen.queryByText( /returned to the subscriber manually/ ) ).not.toBeInTheDocument();
	} );

	it( 'names the giver in the help text of the payment-link option', async () => {
		await renderCards( profile( { subscriptions: [ onHold() ] } ) );
		await chooseCardAction( 'Weekly digest', 'Reactivate' );

		expect( screen.getByText( 'Email Gale Giver a link to pay. The subscription stays on hold until they pay.' ) ).toBeInTheDocument();
		expect( screen.queryByText( /Email the subscriber a link to pay/ ) ).not.toBeInTheDocument();
	} );

	it( 'keeps the subscriber wording in the payment-link option when the subscription is not a gift', async () => {
		await renderCards( profile( { subscriptions: [ subscription( { status: 'on-hold', canReactivate: true } ) ] } ) );
		await chooseCardAction( 'Weekly digest', 'Reactivate' );

		expect( screen.getByText( 'Email the subscriber a link to pay. Stays on hold until they pay.' ) ).toBeInTheDocument();
	} );

	it( 'names the giver when the payment link email could not be sent', async () => {
		apiFetch.mockImplementation( ( { method } ) =>
			Promise.resolve(
				'POST' === method ? { emailSent: false, paymentUrl: 'https://example.test/pay/31' } : profile( { subscriptions: [ onHold() ] } )
			)
		);
		await renderProfile();
		await chooseCardAction( 'Weekly digest', 'Reactivate' );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Continue' } ) );
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Confirm' } ) );
		} );
		expect(
			screen.getByText( 'The email could not be sent. Share this payment link with Gale Giver directly: https://example.test/pay/31' )
		).toBeInTheDocument();
	} );

	it( 'names no address when the subscription reports no billing email', async () => {
		await renderCards( profile( { subscriptions: [ subscription( { status: 'on-hold', canReactivate: true, billingEmail: '' } ) ] } ) );
		await chooseCardAction( 'Weekly digest', 'Reactivate' );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Continue' } ) );
		} );
		expect( screen.getByText( /No billing email is on file, so you'll get a payment link to share instead\./ ) ).toBeInTheDocument();
		expect( within( screen.getByRole( 'dialog' ) ).queryByText( /rae@example\.com/ ) ).not.toBeInTheDocument();
	} );
} );

describe( 'the View subscription menu item', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'leads the card menu as a link to the subscription', async () => {
		const sub = subscription();
		await renderCards( profile( { subscriptions: [ sub ] } ) );

		const [ first, ...rest ] = await openCardMenu( 'Subscription actions: Weekly digest' );
		expect( first ).toHaveTextContent( 'View subscription' );
		expect( first ).toHaveAttribute( 'href', sub.editUrl );
		expect( rest[ rest.length - 1 ] ).toHaveTextContent( 'Refund or cancel' );
	} );

	it( 'is left out when the subscription has no edit screen', async () => {
		await renderCards( profile( { subscriptions: [ subscription( { editUrl: '' } ) ] } ) );

		const labels = ( await openCardMenu( 'Subscription actions: Weekly digest' ) ).map( item => item.textContent );
		expect( labels ).not.toContain( 'View subscription' );
	} );

	it( 'is the one item on a group card that has an editUrl', async () => {
		const group = {
			id: 5,
			plan: 'Team plan',
			status: 'active',
			role: 'owner',
			members: 2,
			seatLimit: 5,
			createdAt: '2026-01-01',
			editUrl: '/wp-admin/post.php?post=5&action=edit',
		};
		await renderCards( profile( { groups: [ group ], subscriptions: [] } ) );

		const items = await openCardMenu( 'Subscription actions: Team plan' );
		expect( items ).toHaveLength( 1 );
		expect( items[ 0 ] ).toHaveTextContent( 'View subscription' );
		expect( items[ 0 ] ).toHaveAttribute( 'href', group.editUrl );
	} );

	it( 'gives a group card without an editUrl no menu at all', async () => {
		const group = { id: 5, plan: 'Team plan', status: 'active', role: 'owner', members: 2, seatLimit: 5, createdAt: '2026-01-01' };
		await renderCards( profile( { groups: [ group ], subscriptions: [] } ) );

		expect( screen.queryByRole( 'button', { name: 'Subscription actions: Team plan' } ) ).not.toBeInTheDocument();
	} );
} );

const REMOTE_EDIT_URL = 'https://node-b.example.test/wp-admin/post.php?post=500&action=edit';

// A subscription another site of the network manages, as the profile endpoint
// shapes it before the network has stored its billing: no billing fields, no
// capability flags, and a `managedOn` that the client tells it apart by.
const networkSubscription = {
	id: 500,
	plan: 'Fan Membership (Node Daily)',
	planName: 'Fan Membership',
	status: 'active',
	editUrl: REMOTE_EDIT_URL,
	isComplimentary: false,
	managedOn: { name: 'Node Daily', url: 'https://node-b.example.test' },
};

// A subscription on this site that happens to share the network one's number.
const localSubscription = {
	id: 500,
	plan: 'Fan Membership',
	status: 'active',
	startDate: '2026-01-05',
	editUrl: 'https://hub.example.test/wp-admin/post.php?post=500&action=edit',
	amount: 12,
	currency: 'USD',
	billingPeriod: 'month',
	billingInterval: 1,
	isManual: true,
	canReactivate: false,
	canChangePlan: true,
	refundableAmount: 12,
};

const reader = overrides => ( {
	id: 1,
	name: 'Casey Reader',
	email: 'casey@example.test',
	status: 'active',
	support: 'active',
	subscriptions: [],
	groups: [],
	paymentMethods: [],
	...overrides,
} );

/**
 * A profile opens from the list of every reader, so its header cannot assume a
 * subscription: the date on it is when the account was created.
 */
describe( 'the profile of a reader with no subscription', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		setHeaderData.mockClear();
	} );

	it( 'sits under Readers and says when their account was created', async () => {
		await renderCards( reader( { status: '', support: 'never', memberSince: '2026-01-05T00:00:00Z' } ) );

		const { sectionName } = setHeaderData.mock.calls.at( -1 )[ 0 ];
		expect( sectionName[ 0 ].label ).toBe( 'Readers' );
		expect( screen.getByRole( 'heading', { level: 2, name: 'Casey Reader' } ) ).toBeInTheDocument();
		expect( headerLines().join( '\n' ) ).toMatch( /Registered/ );
		expect( headerLines().join( '\n' ) ).not.toMatch( /Subscriber/ );
		expect( headerBadge() ).toHaveTextContent( 'Never' );
		expect( headerBadge().className ).toContain( 'is-draft-intent' );
	} );
} );

describe( 'a subscription managed on another network site', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		setHeaderData.mockClear();
	} );

	it( 'names the site a reader signed up on in the header, with no badge for it', async () => {
		await renderCards(
			reader( { signedUpOn: { name: 'Node Daily', url: 'https://node-b.example.test' }, subscriptions: [ networkSubscription ] } )
		);

		expect( headerLines() ).toContain( 'Signed up on Node Daily' );
		expect( document.querySelectorAll( '.newspack-subscribers__identity-name > :not(h2)' ) ).toHaveLength( 1 );
		expect( headerBadge() ).toHaveTextContent( 'Active' );
	} );

	it( 'leaves the signed-up line off a reader who signed up on this site', async () => {
		await renderCards( reader( { subscriptions: [ networkSubscription ] } ) );

		expect( headerLines().join( '\n' ) ).not.toContain( 'Signed up on' );
	} );

	it( 'titles the card with the plan alone, linked to the subscription on the site that manages it', async () => {
		await renderCards( reader( { subscriptions: [ networkSubscription ] } ) );

		const title = screen.getByRole( 'button', { name: 'View subscription: Fan Membership (Node Daily)' } );
		expect( title ).toHaveTextContent( /^Fan Membership$/ );
		expect( title ).toHaveAttribute( 'href', REMOTE_EDIT_URL );
	} );

	it( 'names the managing site once, as plain text under the title', async () => {
		await renderCards( reader( { subscriptions: [ networkSubscription ] } ) );

		expect( screen.getByText( 'Managed on Node Daily' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link', { name: /Node Daily/ } ) ).not.toBeInTheDocument();
	} );

	it( 'offers one menu item, a link to the subscription named for its site, and no write action', async () => {
		await renderCards( reader( { subscriptions: [ networkSubscription ] } ) );

		const items = await openCardMenu( 'Subscription actions: Fan Membership (Node Daily)' );

		expect( items ).toHaveLength( 1 );
		expect( items[ 0 ] ).toHaveTextContent( 'View on Node Daily' );
		expect( items[ 0 ] ).toHaveAttribute( 'href', REMOTE_EDIT_URL );
		expect( screen.queryByRole( 'menuitem', { name: /refund|cancel|change|reactivate/i } ) ).not.toBeInTheDocument();
	} );

	it( 'shows the billing rows a local card shows once the other site has sent them', async () => {
		await renderCards(
			reader( {
				subscriptions: [
					{
						...networkSubscription,
						startDate: '2026-03-14',
						amount: 12,
						currency: 'GBP',
						billingPeriod: 'month',
						billingInterval: 1,
						lastPayment: '2026-10-14',
						nextBillingDate: '2026-11-14',
					},
				],
			} )
		);

		[ 'First subscribed', 'Billing', 'Last payment', 'Next billing' ].forEach( label => expect( screen.getByText( label ) ).toBeInTheDocument() );
		expect( screen.getByText( '£12.00 / month' ) ).toBeInTheDocument();
	} );

	it( 'shows the card header alone when the other site sent no billing', async () => {
		await renderCards( reader( { subscriptions: [ networkSubscription ] } ) );

		expect( screen.getByText( 'Managed on Node Daily' ) ).toBeInTheDocument();
		expect( screen.queryByTestId( 'card-body' ) ).not.toBeInTheDocument();

		expect( screen.queryByText( 'Billing' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'First subscribed' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Last payment' ) ).not.toBeInTheDocument();
	} );

	it( 'drops the Payment methods section for a reader with only network subscriptions and no card', async () => {
		await renderCards( reader( { subscriptions: [ networkSubscription ] } ) );

		// The section headings render, so the absence below is not just a blank mock.
		expect( screen.getByRole( 'heading', { name: 'Subscriptions' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'heading', { name: 'Payment methods' } ) ).not.toBeInTheDocument();
	} );

	it( 'renders a local and a network subscription with the same number as two cards without a duplicate key', async () => {
		const consoleError = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		try {
			await renderCards( reader( { subscriptions: [ localSubscription, networkSubscription ] } ) );

			expect( screen.getByRole( 'button', { name: 'View subscription: Fan Membership' } ) ).toBeInTheDocument();
			expect( screen.getByRole( 'button', { name: 'View subscription: Fan Membership (Node Daily)' } ) ).toBeInTheDocument();
			const keyWarnings = consoleError.mock.calls.filter( ( [ message ] ) => /same key/.test( String( message ) ) );
			expect( keyWarnings ).toHaveLength( 0 );
		} finally {
			consoleError.mockRestore();
		}
	} );

	it( 'keys cards from two sites apart by site name when neither carries a site URL', async () => {
		const consoleError = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		try {
			await renderCards(
				reader( {
					subscriptions: [
						{ ...networkSubscription, managedOn: { name: 'Node Daily', url: '' } },
						{ ...networkSubscription, plan: 'Fan Membership (Hub Gazette)', managedOn: { name: 'Hub Gazette', url: '' } },
					],
				} )
			);

			expect( screen.getByRole( 'button', { name: 'View subscription: Fan Membership (Node Daily)' } ) ).toBeInTheDocument();
			expect( screen.getByRole( 'button', { name: 'View subscription: Fan Membership (Hub Gazette)' } ) ).toBeInTheDocument();
			const keyWarnings = consoleError.mock.calls.filter( ( [ message ] ) => /same key/.test( String( message ) ) );
			expect( keyWarnings ).toHaveLength( 0 );
		} finally {
			consoleError.mockRestore();
		}
	} );

	it( 'keeps the write actions off a network card even when the item carries write flags', async () => {
		// The server sends none of these for a network item. If a flag ever reached the
		// client, it must still not open a flow: the write endpoints would resolve this
		// remote ID against a local subscription that happens to share the number.
		const flagged = {
			...networkSubscription,
			canReactivate: true,
			canChangePlan: true,
			refundableAmount: 12,
			isManual: false,
			paymentTokenId: 'pm_1',
			paymentGatewayId: 'stripe',
		};
		const paymentMethods = [
			{ id: 'pm_1', gatewayId: 'stripe', brand: 'visa', last4: '4242', isDefault: true },
			{ id: 'pm_2', gatewayId: 'stripe', brand: 'visa', last4: '1881' },
		];
		await renderCards( reader( { subscriptions: [ flagged ], paymentMethods } ) );

		const items = await openCardMenu( 'Subscription actions: Fan Membership (Node Daily)' );

		expect( items.map( item => item.textContent ) ).toEqual( [ 'View on Node Daily' ] );
		// Only the profile read went out; no write was sent.
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ] ).not.toHaveProperty( 'method' );
	} );

	it( 'leaves a dead link off the card when the other site gave no subscription URL', async () => {
		await renderCards( reader( { subscriptions: [ { ...networkSubscription, editUrl: '' } ] } ) );

		expect( screen.queryByRole( 'button', { name: 'Subscription actions: Fan Membership (Node Daily)' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'View subscription: Fan Membership (Node Daily)' } ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Managed on Node Daily' ) ).toBeInTheDocument();
	} );
} );

describe( 'a subscription on this site', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		setHeaderData.mockClear();
	} );

	it( 'keeps its own actions, and no link out to another site', async () => {
		await renderCards( reader( { subscriptions: [ localSubscription ] } ) );

		const items = await openCardMenu( 'Subscription actions: Fan Membership' );

		expect( items.map( item => item.textContent ) ).toEqual( [ 'View subscription', 'Change subscription', 'Refund or cancel' ] );
		expect( screen.queryByText( /Managed on/ ) ).not.toBeInTheDocument();
	} );

	it( 'keeps the Payment methods section', async () => {
		await renderCards( reader( { subscriptions: [ localSubscription ], paymentMethods: [ { id: 7, brand: 'visa', last4: '4242' } ] } ) );

		expect( screen.getByRole( 'heading', { name: 'Payment methods' } ) ).toBeInTheDocument();
	} );

	it( 'leaves out sections with nothing in them', async () => {
		await renderCards( reader( { subscriptions: [], paymentMethods: [] } ) );

		expect( screen.queryByRole( 'heading', { name: 'Subscriptions' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'heading', { name: 'Payment methods' } ) ).not.toBeInTheDocument();
	} );
} );

describe( 'the numbers on a card', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	/** The value of the card row with this label. */
	const rowValue = label => screen.getByText( label ).nextElementSibling;

	it( 'shows the subscription number and links its latest order', async () => {
		await renderCards(
			profile( {
				subscriptions: [
					subscription( { number: '1001', lastOrder: { number: '2002', editUrl: '/wp-admin/post.php?post=2002&action=edit' } } ),
				],
			} )
		);

		expect( screen.getByRole( 'link', { name: '#1001' } ) ).toHaveAttribute( 'href', '/wp-admin/post.php?post=31&action=edit' );
		expect( screen.getByRole( 'link', { name: '#2002' } ) ).toHaveAttribute( 'href', '/wp-admin/post.php?post=2002&action=edit' );
	} );

	it( 'shows a group card its numbers, and leaves out the latest order the server sends no member', async () => {
		const group = {
			id: 5,
			number: '5',
			plan: 'Team plan',
			status: 'active',
			members: 2,
			seatLimit: 5,
			createdAt: '2026-01-01',
			lastOrder: { number: '6', editUrl: '/wp-admin/post.php?post=6&action=edit' },
		};
		await renderCards( profile( { groups: [ { ...group, role: 'owner' } ], subscriptions: [] } ) );
		expect( rowValue( 'Subscription number' ) ).toHaveTextContent( '#5' );
		expect( screen.getByRole( 'link', { name: '#6' } ) ).toBeInTheDocument();

		cleanup();
		await renderCards(
			profile( { groups: [ { ...group, role: 'member', lastOrder: null, owner: { name: 'Olive Owner' } } ], subscriptions: [] } )
		);
		expect( rowValue( 'Subscription number' ) ).toHaveTextContent( '#5' );
		expect( screen.queryByText( 'Latest order' ) ).not.toBeInTheDocument();
	} );
} );

describe( 'the Donations section', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	const donation = overrides => ( {
		id: 40,
		number: '40',
		editUrl: '/wp-admin/post.php?post=40&action=edit',
		date: '2026-03-01',
		amount: 25,
		currency: 'USD',
		status: 'completed',
		...overrides,
	} );

	it( 'lists one-time donations beside the subscriptions, each linked to its order', async () => {
		await renderCards(
			profile( {
				donations: [ donation( { refunded: 10 } ), donation( { id: 41, number: '41', status: 'refunded', refunded: 25 } ) ],
				donationsMore: false,
			} )
		);

		expect( screen.getByRole( 'heading', { name: 'Donations' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'link', { name: '#40' } ) ).toHaveAttribute( 'href', '/wp-admin/post.php?post=40&action=edit' );
		expect( screen.getByText( 'Refunded' ) ).toBeInTheDocument();
		expect( screen.getAllByText( '$25.00' ) ).toHaveLength( 2 );
		expect( screen.getAllByText( '$10.00 refunded' ) ).toHaveLength( 1 );
		expect( screen.queryByText( /most recent/ ) ).not.toBeInTheDocument();
	} );

	it( 'says it lists the most recent only when the reader has older ones', async () => {
		await renderCards( profile( { donations: [ donation(), donation( { id: 41, number: '41' } ) ], donationsMore: true } ) );

		expect( screen.getByText( 'Showing the 2 most recent one-time donations.' ) ).toBeInTheDocument();
	} );

	it( 'is left out for a reader who never donated once', async () => {
		await renderCards( profile( { donations: [], donationsMore: false } ) );

		expect( screen.queryByRole( 'heading', { name: 'Donations' } ) ).not.toBeInTheDocument();
	} );
} );

describe( 'support and donations on the profile', () => {
	const team = { id: 5, plan: 'Team plan', status: 'on-hold', role: 'owner', createdAt: '2025-12-02', joinedAt: '2026-02-02' };
	const gift = { id: 40, number: '40', status: 'completed', date: '2026-03-01' };
	const recurring = overrides => subscription( { id: 50, plan: 'Monthly gift', isDonation: true, ...overrides } );
	const ended = ( date, reason = 'cancelled' ) => ( { status: 'cancelled', ended: { reason, date } } );

	const section = name => within( screen.getByRole( 'heading', { level: 2, name } ).parentElement );
	/** The group labels and card titles in a section, in order. */
	const titles = name => {
		const headings = section( name ).getAllByRole( 'heading', { level: 3 } );
		return headings.map( heading => heading.textContent );
	};

	beforeEach( () => {
		apiFetch.mockReset();
		setHeaderData.mockClear();
	} );

	it( 'shows one Support badge, whatever the reader holds', async () => {
		await renderCards( profile( { support: 'lapsed', groups: [ team ] } ) );

		expect( headerBadge() ).toHaveTextContent( 'Lapsed' );
		expect( headerBadge().className ).toContain( 'is-medium-intent' );
	} );

	const cancelledPlan = subscription( { id: 32, ...ended( '2026-02-20' ), lastPayment: '2026-02-20' } );
	it.each( [
		[ 'no dates', {}, '' ],
		[
			'every date',
			{ memberSince: '2025-11-01', subscriptions: [ subscription() ], donations: [ gift ] },
			'Registered November 1, 2025 · Subscribed January 5, 2026 · Last donation March 1, 2026',
		],
		[
			'the earliest live plan, on hold or not',
			{ subscriptions: [ subscription() ], groups: [ { ...team, id: 6, createdAt: '2026-01-01' }, team ] },
			'Subscribed December 2, 2025',
		],
		[
			'when a team member joined, if known',
			{ groups: [ team, { ...team, id: 6, joinedAt: null } ].map( group => ( { ...group, role: 'member' } ) ) },
			'Subscribed February 2, 2026',
		],
		[
			'a donation but no live plan',
			{ subscriptions: [ cancelledPlan, subscription( { id: 33, status: 'pending' } ), recurring() ] },
			'Last donation February 5, 2026',
		],
		[
			'a recurring payment newer than the latest gift',
			{ donations: [ gift ], subscriptions: [ recurring( { lastPayment: '2026-04-01' } ), recurring( { id: 51, lastPayment: null } ) ] },
			'Last donation April 1, 2026',
		],
		[
			'a gift, not a newer refunded one',
			{ donations: [ { ...gift, id: 41, date: '2026-05-01', status: 'refunded' }, gift ], subscriptions: [ recurring() ] },
			'Last donation March 1, 2026',
		],
	] )( 'dates the header with %s', async ( name, overrides, line ) => {
		await renderCards( profile( { subscriptions: [], signedUpOn: { name: 'Node Daily' }, ...overrides } ) );

		expect( headerLines() ).toEqual( [ 'rae@example.com', line, 'Signed up on Node Daily' ].filter( Boolean ) );
	} );

	it.each( [
		[ 'plan', 'Lapsed', 'medium', { subscriptions: [ subscription( ended( '2026-02-05', 'lapsed' ) ) ] } ],
		[ 'plan', 'Canceled', 'high', { subscriptions: [ cancelledPlan ] } ],
		[ 'network plan', 'Lapsed', 'medium', { subscriptions: [ { ...networkSubscription, ...ended( null, 'lapsed' ) } ] } ],
		[ 'team', 'Lapsed', 'medium', { groups: [ { ...team, ...ended( '2026-02-05', 'lapsed' ) } ], subscriptions: [] } ],
	] )( 'badges an ended %s %s', async ( name, label, intent, overrides ) => {
		await renderCards( profile( overrides ) );

		expect( screen.getByText( /^(Canceled|Lapsed)$/ ) ).toHaveTextContent( label );
		expect( screen.getByText( label ).className ).toContain( `is-${ intent }-intent` );
	} );

	it.each( [
		[ 'recurring', { subscriptions: [ subscription(), recurring() ] }, [ 'Recurring', 'Monthly gift' ] ],
		[ 'one-time', { donations: [ gift ] }, [ 'One-time' ] ],
		[ 'both', { subscriptions: [ recurring(), subscription() ], donations: [ gift ] }, [ 'Recurring', 'Monthly gift', 'One-time' ] ],
	] )( 'groups donations apart from the plans: %s', async ( name, overrides, expected ) => {
		await renderCards( profile( overrides ) );

		expect( titles( 'Subscriptions' ) ).toEqual( [ 'Weekly digest' ] );
		expect( titles( 'Donations' ) ).toEqual( expected );
	} );

	it( 'keeps a recurring donation its actions, beside no plan', async () => {
		await renderCards( profile( { subscriptions: [ recurring() ] } ) );

		expect( screen.queryByRole( 'heading', { name: 'Subscriptions' } ) ).not.toBeInTheDocument();
		const labels = ( await openCardMenu( 'Subscription actions: Monthly gift' ) ).map( item => item.textContent );
		expect( labels ).toEqual( [ 'View subscription', 'Change payment method', 'Refund or cancel' ] );
	} );

	it( 'leaves the last donation out on a site that does not track donations', async () => {
		window.newspackSubscribers = { tracksDonations: false };
		await renderCards( profile( { subscriptions: [], donations: [ gift ] } ) );
		delete window.newspackSubscribers;

		expect( headerLines() ).toEqual( [ 'rae@example.com' ] );
	} );

	it( 'orders cards by status, then newest first, by end date once ended', async () => {
		const plans = [
			{ plan: 'Ended first', startDate: '2026-03-01', ...ended( '2026-04-01' ) },
			{ plan: 'Ended last', startDate: '2025-01-01', ...ended( '2026-07-01' ) },
			{ plan: 'Pending', status: 'pending' },
			{ plan: 'Older', startDate: '2025-01-01' },
			{ plan: 'On hold', status: 'on-hold' },
			{ plan: 'Newer' },
		].map( ( overrides, id ) => subscription( { id, ...overrides } ) );
		const network = { ...networkSubscription, startDate: '2025-02-01', ...ended( '2026-06-01' ) };
		const groups = [ { ...team, createdAt: '2025-03-01', ...ended( '2026-05-01' ) } ];
		await renderCards( profile( { subscriptions: [ ...plans, network ], groups } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Show 4 more canceled subscriptions' } ) );

		const ordered = [ 'Newer', 'Older', 'On hold', 'Pending', 'Ended last', 'Fan Membership', 'Team plan\u00a0(Group)', 'Ended first' ];
		expect( titles( 'Subscriptions' ) ).toEqual( ordered );
	} );

	it( 'folds plans only, and only beside a live plan', async () => {
		const pair = [ 1, 2 ].map( id => subscription( { id, plan: `Ended ${ id }`, ...ended( `2026-01-0${ 3 - id }` ) } ) );
		const gifts = [ recurring(), ...pair.map( entry => ( { ...entry, id: entry.id + 2, isDonation: true } ) ) ];
		await renderCards( profile( { subscriptions: [ ...pair, ...gifts ] } ) );
		expect( titles( 'Subscriptions' ) ).toEqual( [ 'Ended 1', 'Ended 2' ] );

		cleanup();
		await renderCards( profile( { subscriptions: [ subscription(), ...pair, ...gifts ] } ) );
		expect( titles( 'Subscriptions' ) ).toEqual( [ 'Weekly digest' ] );
		expect( titles( 'Donations' ) ).toEqual( [ 'Recurring', 'Monthly gift', 'Ended 1', 'Ended 2' ] );
	} );
} );

describe( 'the profile header', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'ends the dates with when the reader was last seen', async () => {
		await renderCards( profile( { memberSince: '2025-11-01', lastSeen: '2026-12-14' } ) );

		expect( headerLines() ).toEqual( [
			'rae@example.com',
			'Registered November 1, 2025 · Subscribed January 5, 2026 · Last seen December 14, 2026',
		] );
	} );

	it( 'says nothing about last seen when it is not known', async () => {
		await renderCards( profile( { memberSince: '2025-11-01', lastSeen: null } ) );

		expect( headerLines() ).toEqual( [ 'rae@example.com', 'Registered November 1, 2025 · Subscribed January 5, 2026' ] );
	} );

	it( 'closes the header with a rule before the first section', async () => {
		await renderCards( profile() );

		const header = document.querySelector( '.newspack-subscribers__profile-header' );
		const rule = header.nextElementSibling;
		expect( rule.tagName ).toBe( 'HR' );
		const subscriptions = screen.getByRole( 'heading', { level: 2, name: 'Subscriptions' } );
		const order = Array.from( document.querySelectorAll( '.newspack-subscribers__profile-header, hr, h2' ) );
		expect( order.indexOf( rule ) ).toBeLessThan( order.indexOf( subscriptions ) );
	} );
} );

describe( 'a reader with nothing on file', () => {
	const likely = [
		{ id: 12, name: 'Casey Old', email: 'casey@old.test', plan: 'Digital Monthly', reason: 'billing-email' },
		{ id: 14, name: 'Old Casey', email: 'old.casey@old.test', plan: 'Digital Monthly', reason: 'name' },
	];
	const empty = () => screen.queryByRole( 'heading', { name: 'No subscriptions or donations' } );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it.each( [
		[ 'a subscription', { subscriptions: [ subscription() ] } ],
		[ 'a donation', { donations: [ { id: 40, number: '40', status: 'completed', date: '2026-03-01' } ] } ],
		[ 'a saved card', { paymentMethods: [ { id: 11, gatewayId: 'stripe', isExpired: false, isDefault: true } ] } ],
	] )( 'shows no empty state beside %s', async ( name, overrides ) => {
		await renderCards( reader( overrides ) );

		expect( empty() ).not.toBeInTheDocument();
	} );

	it( 'says the reader has paid for nothing, below the header rule, and offers the reader search', async () => {
		await renderCards( reader( { firstName: 'Casey', isEmptyAccount: true } ) );

		expect( empty() ).toBeInTheDocument();
		expect(
			screen.getByText( 'Casey hasn’t paid for anything on this site. If they say they did, the payment may be under another email.' )
		).toBeInTheDocument();
		expect( screen.getByRole( 'link', { name: 'Search Readers' } ) ).toHaveAttribute( 'href', '#/' );
		const order = Array.from( document.querySelectorAll( 'hr, h2' ) );
		expect( order.indexOf( document.querySelector( 'hr' ) ) ).toBeLessThan( order.indexOf( empty() ) );
	} );

	it( 'leaves donations out of the title on a site that does not track them', async () => {
		window.newspackSubscribers = { tracksDonations: false };
		await renderCards( reader( { isEmptyAccount: true } ) );
		delete window.newspackSubscribers;

		expect( empty() ).not.toBeInTheDocument();
		expect( screen.getByRole( 'heading', { name: 'No subscriptions' } ) ).toBeInTheDocument();
	} );

	it( 'falls back to the display name without a first name', async () => {
		await renderCards( reader( { isEmptyAccount: true } ) );

		expect( screen.getByText( /^Casey Reader hasn’t paid for anything/ ) ).toBeInTheDocument();
	} );

	it( 'says the account has orders the profile does not list, and links to the orders', async () => {
		const ordersUrl = 'https://example.test/wp-admin/edit.php?post_type=shop_order&_customer_user=7';
		await renderCards( reader( { firstName: 'Casey', isEmptyAccount: false, historyReason: 'orders', ordersUrl } ) );

		expect( empty() ).toBeInTheDocument();
		expect( screen.getByText( 'Casey has orders this profile doesn’t list.' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'link', { name: 'View Orders' } ) ).toHaveAttribute( 'href', ordersUrl );
		expect( screen.queryByText( /hasn’t paid for anything/ ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'link', { name: 'Search Readers' } ) ).not.toBeInTheDocument();
	} );

	it( 'leaves out the orders link when the admin may not see orders', async () => {
		await renderCards( reader( { firstName: 'Casey', isEmptyAccount: false, historyReason: 'orders' } ) );

		expect( screen.getByText( 'Casey has orders this profile doesn’t list.' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link', { name: 'View Orders' } ) ).not.toBeInTheDocument();
	} );

	it.each( [
		[ 'subscriptions', 'Casey’s access comes from a subscription this profile doesn’t list, like a gift or a group plan.' ],
		[ 'memberships', 'Casey has a membership added without an order.' ],
		[ 'network', 'Casey has a subscription on another site in the network.' ],
		[ 'staff', 'This is a staff account.' ],
		[ 'posts', 'Casey has authored content on this site.' ],
	] )( 'says why a %s account is not empty, without an orders link', async ( historyReason, line ) => {
		const ordersUrl = 'https://example.test/wp-admin/edit.php?post_type=shop_order&_customer_user=7';
		await renderCards( reader( { firstName: 'Casey', isEmptyAccount: false, historyReason, ordersUrl } ) );

		expect( empty() ).toBeInTheDocument();
		expect( screen.getByText( line ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link', { name: 'View Orders' } ) ).not.toBeInTheDocument();
		expect( screen.queryByText( /hasn’t paid for anything|has orders this profile doesn’t list/ ) ).not.toBeInTheDocument();
	} );

	it.each( [
		[ 'account', likely.slice( 0, 1 ) ],
		[ 'accounts', likely ],
	] )( 'points to the likely %s instead of the search', async ( noun, likelyAccounts ) => {
		await renderCards( reader( { firstName: 'Casey', likelyAccounts, canMerge: true, isEmptyAccount: true } ) );

		expect( empty() ).toBeInTheDocument();
		expect( screen.getByText( `If Casey says they paid, check the ${ noun } above.` ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link', { name: 'Search Readers' } ) ).not.toBeInTheDocument();
	} );
} );

describe( 'the integration data on the profile', () => {
	const integration = overrides => ( {
		id: 'esp',
		name: 'Newsletters',
		syncing: true,
		fields: [
			{ key: 'CITY', name: 'City', value: 'Lisbon' },
			{ key: 'VIP', name: 'VIP', value: null },
		],
		...overrides,
	} );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'lists every field, including the ones with no value', async () => {
		await renderCards( profile( { integrations: [ integration() ] } ) );

		expect( screen.getByRole( 'heading', { level: 2, name: 'Integrations' } ) ).toBeInTheDocument();
		expect( screen.getByText( '1 of 2 fields have a value.' ) ).toBeInTheDocument();
		expect( screen.getAllByRole( 'term' ).map( term => term.textContent ) ).toEqual( expect.arrayContaining( [ 'CityCITY', 'VIP' ] ) );
		expect( screen.getByText( 'Lisbon' ) ).toBeInTheDocument();
		expect( screen.getByText( 'No value' ) ).toBeInTheDocument();
	} );

	it( 'says when an integration is not syncing', async () => {
		await renderCards( profile( { integrations: [ integration( { syncing: false } ) ] } ) );

		expect( screen.getByText( '1 of 2 fields have a value. Not syncing, so values may be out of date.' ) ).toBeInTheDocument();
	} );

	it.each( [ [ undefined ], [ [] ] ] )( 'leaves the section out when no integration has fields: %p', async integrations => {
		await renderCards( profile( { integrations } ) );

		expect( screen.queryByRole( 'heading', { name: 'Integrations' } ) ).not.toBeInTheDocument();
	} );
} );
