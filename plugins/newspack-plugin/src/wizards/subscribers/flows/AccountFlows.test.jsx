/**
 * The account fixes: a merge started from an empty account's Possible duplicate
 * row deletes that empty account and nothing else, a merge the admin can't run
 * says who can, and a subscription move never waits on the account check.
 */

/**
 * External dependencies
 */
import { render, act, screen, fireEvent, waitFor } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import PersonProfile from '../screens/PersonProfile';
import MoveSubscriptionFlow from './MoveSubscriptionFlow';
import { AccountDialogRoot } from './AccountDialog';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

jest.mock( '../../../../packages/components/src/wizard/store', () => ( { WIZARD_STORE_NAMESPACE: 'test/account-flows' } ) );

jest.mock( '../../../../packages/components/src', () => ( {
	Button: require( 'react' ).forwardRef( ( { children, label, ...props }, ref ) => {
		[ 'icon', 'size', 'showTooltip', 'isBusy', 'isDestructive' ].forEach( key => delete props[ key ] );
		return require( 'react' ).createElement( 'button', { ...props, 'aria-label': label || props[ 'aria-label' ], ref }, children );
	} ),
	Card: ( { children } ) => require( 'react' ).createElement( 'div', null, children ),
	Divider: () => null,
	Grid: ( { children } ) => require( 'react' ).createElement( 'div', null, children ),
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
	Router: { useParams: () => ( { id: '7' } ), useLocation: () => ( { search: '', pathname: '/subscribers/7' } ) },
} ) );

jest.mock( '../data/use-avatars', () => ( { SHOW_AVATARS: false, useAvatars: () => ( { avatars: {}, loading: false } ) } ) );
jest.mock( '../use-portals', () => ( { useWizardNode: () => null } ) );

register(
	createReduxStore( 'test/account-flows', {
		reducer: ( state = {} ) => state,
		actions: { setHeaderData: () => ( { type: 'NOOP' } ) },
	} )
);

const summary = overrides => ( {
	id: 0,
	name: '',
	email: '',
	registered: '2026-01-05',
	orders: 0,
	subscriptions: 0,
	cards: 0,
	plan: '',
	card: null,
	...overrides,
} );

// The empty account on screen, and the subscriber it most likely duplicates.
const EMPTY = { id: 7, name: 'Casey New', email: 'casey@new.test' };
const SUBSCRIBER = { id: 12, name: 'Casey Reader', email: 'casey@old.test' };

const emptyProfile = overrides => ( {
	...EMPTY,
	status: '',
	support: 'never',
	subscriptions: [],
	groups: [],
	paymentMethods: [],
	likelyAccounts: [ { ...SUBSCRIBER, plan: 'Digital Monthly', reason: 'billing-email' } ],
	canMerge: true,
	...overrides,
} );

const routeApi = ( profile, { changeEmail = jest.fn().mockResolvedValue( { email: EMPTY.email, deletedUserId: EMPTY.id } ) } = {} ) => {
	apiFetch.mockImplementation( ( { path, method, data } ) => {
		if ( path.includes( '/email-check' ) ) {
			return Promise.resolve( {
				state: 'empty',
				canDelete: true,
				billingSubscriptions: 1,
				reader: summary( { ...SUBSCRIBER, plan: 'Digital Monthly', subscriptions: 1, orders: 3 } ),
				account: summary( EMPTY ),
			} );
		}
		if ( 'POST' === method && path.endsWith( '/email' ) ) {
			return changeEmail( path, data );
		}
		return Promise.resolve( profile );
	} );
	return { changeEmail };
};

const renderProfile = async () => {
	await act( async () => {
		render( <PersonProfile /> );
	} );
};

describe( 'merging from a Possible duplicate row', () => {
	beforeEach( () => apiFetch.mockReset() );

	it( 'changes the subscriber’s email and deletes the empty account on screen, and only that one', async () => {
		const { changeEmail } = routeApi( emptyProfile() );
		await renderProfile();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: `Merge Accounts: ${ SUBSCRIBER.name }` } ) );
		} );
		const merge = await screen.findByRole( 'button', { name: 'Merge Accounts' } );
		await act( async () => {
			fireEvent.click( merge );
		} );

		await waitFor( () => expect( changeEmail ).toHaveBeenCalled() );
		const [ path, data ] = changeEmail.mock.calls[ 0 ];
		expect( path ).toContain( `/subscribers/${ SUBSCRIBER.id }/email` );
		expect( data ).toEqual( { email: EMPTY.email, replace_user_id: EMPTY.id } );
	} );

	it( 'disables Merge Accounts for an admin who may not delete accounts, and says who can', async () => {
		routeApi( emptyProfile( { canMerge: false, mergeRefusalReason: 'permission' } ) );
		await renderProfile();

		const button = screen.getByRole( 'button', { name: `Merge Accounts: ${ SUBSCRIBER.name }` } );
		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( button ).toHaveAccessibleDescription( 'Ask an administrator to merge these accounts.' );
	} );

	it( 'gives the server’s reason when nobody can merge here, instead of sending the admin to an administrator', async () => {
		const refusal = 'Deleting an account is not available on a multisite network. Delete the empty account from the network admin first.';
		routeApi( emptyProfile( { canMerge: false, mergeRefusalReason: 'unavailable', mergeRefusal: refusal } ) );
		await renderProfile();

		const button = screen.getByRole( 'button', { name: `Merge Accounts: ${ SUBSCRIBER.name }` } );
		expect( button ).toHaveAccessibleDescription( refusal );
		expect( screen.queryByText( 'Ask an administrator to merge these accounts.' ) ).not.toBeInTheDocument();
	} );
} );

describe( 'moving a subscription', () => {
	const FROM = { id: 3, name: 'Robin Old', email: 'robin@old.test' };
	const TO = { id: 4, name: 'Robin Staff', email: 'robin@staff.test' };

	const renderMove = actions => {
		const onMergeInstead = jest.fn();
		render(
			<AccountDialogRoot open onClose={ () => {} }>
				<MoveSubscriptionFlow
					subscription={ { id: 40, plan: 'Digital Monthly' } }
					from={ FROM }
					target={ TO }
					actions={ { searchReaders: jest.fn().mockResolvedValue( [] ), ...actions } }
					onMergeInstead={ onMergeInstead }
					onClose={ () => {} }
					onDone={ () => {} }
				/>
			</AccountDialogRoot>
		);
		return { onMergeInstead };
	};

	it( 'still moves the subscription when the account check fails', async () => {
		const moveSubscription = jest.fn().mockResolvedValue( {} );
		const checkEmail = jest.fn().mockRejectedValue( { message: 'This is a staff account. Change its email in Users instead.' } );
		await act( async () => {
			renderMove( { checkEmail, moveSubscription } );
		} );
		await waitFor( () => expect( checkEmail ).toHaveBeenCalled() );

		const button = screen.getByRole( 'button', { name: 'Move Subscription' } );
		expect( button ).toBeEnabled();
		await act( async () => {
			fireEvent.click( button );
		} );
		expect( moveSubscription ).toHaveBeenCalledWith( 40, FROM.id, TO.id );
		expect( screen.queryByText( /staff account/ ) ).not.toBeInTheDocument();
	} );

	it( 'offers to merge instead of moving when the picked account is empty', async () => {
		const checkEmail = jest.fn().mockResolvedValue( {
			state: 'empty',
			canDelete: true,
			billingSubscriptions: 1,
			reader: summary( { ...FROM, plan: 'Digital Monthly', subscriptions: 1 } ),
			account: summary( TO ),
		} );
		let onMergeInstead;
		await act( async () => {
			( { onMergeInstead } = renderMove( { checkEmail, moveSubscription: jest.fn() } ) );
		} );

		const merge = await screen.findByRole( 'button', { name: 'Merge Accounts Instead' } );
		expect( screen.queryByRole( 'button', { name: 'Move Subscription' } ) ).not.toBeInTheDocument();
		fireEvent.click( merge );
		expect( onMergeInstead ).toHaveBeenCalledWith( TO.email );
	} );
} );
