/**
 * The account fixes: a merge started from an empty account's possible-duplicate
 * notice deletes that empty account and nothing else, a merge the admin can't run
 * says who can, a check that runs on open never changes an email, and a
 * subscription move waits for the account check but never fails on it.
 */

/**
 * External dependencies
 */
import { render, act, screen, fireEvent, waitFor, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';
import { SearchableSelectControl } from '@wordpress/ui';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import PersonProfile from '../screens/PersonProfile';
import MoveSubscriptionFlow from './MoveSubscriptionFlow';
import ChangeEmailFlow from './ChangeEmailFlow';
import { AccountDialog, AccountDialogRoot } from './AccountDialog';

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
	Router: { useParams: () => ( { id: mockRouteId } ), useLocation: () => ( { search: '', pathname: '/subscribers/7' } ) },
} ) );

// The profile on screen, as the route names it.
let mockRouteId = '7';

jest.mock( '../data/use-avatars', () => ( { SHOW_AVATARS: false, useAvatars: () => ( { avatars: {}, loading: false } ) } ) );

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

const routeApi = (
	profile,
	{ changeEmail = jest.fn().mockResolvedValue( { email: EMPTY.email, deletedUserId: EMPTY.id, contactSyncFailures: [] } ) } = {}
) => {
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

const duplicatesNotice = () => document.querySelector( '.newspack-subscribers__duplicates-notice' );

describe( 'merging from the possible-duplicate notice', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		mockRouteId = '7';
	} );

	it( 'names each likely account in the header, with its own Merge Accounts', async () => {
		const other = { id: 14, name: 'Reader Casey', email: 'reader.casey@old.test', plan: 'Digital Yearly', reason: 'name' };
		routeApi( emptyProfile( { likelyAccounts: [ { ...SUBSCRIBER, plan: 'Digital Monthly', reason: 'billing-email' }, other ] } ) );
		await renderProfile();

		const notice = within( duplicatesNotice() );
		expect( notice.getByText( 'This reader may have another account' ) ).toBeInTheDocument();
		expect( notice.getByRole( 'link', { name: SUBSCRIBER.name } ) ).toHaveAttribute( 'href', `#/subscribers/${ SUBSCRIBER.id }` );
		expect( notice.getByText( 'Digital Monthly · Same billing email' ) ).toBeInTheDocument();
		expect( notice.getByText( 'Digital Yearly · Same name' ) ).toBeInTheDocument();
		expect( notice.getAllByRole( 'button' ).map( button => button.getAttribute( 'aria-label' ) ) ).toEqual( [
			`Merge Accounts: ${ SUBSCRIBER.name }`,
			'Merge Accounts: Reader Casey',
		] );
		expect( duplicatesNotice().closest( '.newspack-subscribers__profile-header' ) ).not.toBeNull();
	} );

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

	it( 'warns on the merged reader’s profile about each service that kept the old email, until dismissed', async () => {
		const { speak } = require( '@wordpress/a11y' );
		const deals = 'Email address already exists in ActiveCampaign on contact 2, which has deals';
		const profiles = { [ EMPTY.id ]: emptyProfile(), [ SUBSCRIBER.id ]: emptyProfile( { ...SUBSCRIBER, likelyAccounts: [] } ) };
		routeApi( profiles[ EMPTY.id ], {
			changeEmail: jest.fn().mockResolvedValue( {
				email: EMPTY.email,
				deletedUserId: EMPTY.id,
				contactSyncFailures: [
					{ service: 'ActiveCampaign', reason: deals, willRetry: false },
					{ service: 'Mailchimp', reason: 'Timed out.', willRetry: true },
				],
			} ),
		} );
		let view;
		await act( async () => {
			view = render( <PersonProfile /> );
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: `Merge Accounts: ${ SUBSCRIBER.name }` } ) );
		} );
		await act( async () => {
			fireEvent.click( await screen.findByRole( 'button', { name: 'Merge Accounts' } ) );
		} );
		// The account on screen was merged away, so the warning is not about it.
		expect( screen.queryByText( 'Contact not updated in ActiveCampaign' ) ).not.toBeInTheDocument();

		apiFetch.mockResolvedValue( profiles[ SUBSCRIBER.id ] );
		mockRouteId = String( SUBSCRIBER.id );
		await act( async () => {
			view.rerender( <PersonProfile /> );
		} );

		const warning = text => within( screen.getByText( text ).closest( '.newspack-subscribers__profile-notice > *' ) );
		const activeCampaign = warning( 'Contact not updated in ActiveCampaign' );
		expect( activeCampaign.getByText( `Reason: ${ deals }` ) ).toBeInTheDocument();
		expect( activeCampaign.getByText( 'Update the contact in ActiveCampaign.' ) ).toBeInTheDocument();
		expect( warning( 'Contact not updated in Mailchimp' ).getByText( 'Newspack will try again automatically.' ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledWith(
			expect.stringMatching( /^Accounts merged\..*not updated in ActiveCampaign\..*which has deals\. Update the contact.*try again/ ),
			'polite'
		);

		fireEvent.click( activeCampaign.getByRole( 'button', { name: 'Dismiss: Contact not updated in ActiveCampaign' } ) );
		expect( screen.getByRole( 'heading', { level: 2, name: SUBSCRIBER.name } ) ).toHaveFocus();
		expect( screen.queryByText( 'Contact not updated in ActiveCampaign' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Contact not updated in Mailchimp' ) ).toBeInTheDocument();
	} );

	it( 'offers no merge to an admin who may not delete accounts, and says who can', async () => {
		routeApi( emptyProfile( { canMerge: false, mergeRefusalReason: 'permission' } ) );
		await renderProfile();

		const notice = within( duplicatesNotice() );
		expect( notice.getByRole( 'link', { name: SUBSCRIBER.name } ) ).toBeInTheDocument();
		expect( notice.queryByRole( 'button' ) ).not.toBeInTheDocument();
		expect( notice.getByText( 'Ask an administrator to merge these accounts.' ) ).toBeInTheDocument();
	} );

	it( 'gives the server’s reason when nobody can merge here, instead of sending the admin to an administrator', async () => {
		const refusal = 'Deleting an account is not available on a multisite network. Delete the empty account from the network admin first.';
		routeApi( emptyProfile( { canMerge: false, mergeRefusalReason: 'unavailable', mergeRefusal: refusal } ) );
		await renderProfile();

		expect( within( duplicatesNotice() ).queryByRole( 'button' ) ).not.toBeInTheDocument();
		expect( within( duplicatesNotice() ).getByText( refusal ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Ask an administrator to merge these accounts.' ) ).not.toBeInTheDocument();
	} );
} );

describe( 'moving a subscription', () => {
	const FROM = { id: 3, name: 'Robin Old', email: 'robin@old.test' };
	const TO = { id: 4, name: 'Robin Staff', email: 'robin@staff.test' };
	const PERMISSION_WARNING = `${ TO.name } has no orders, subscriptions or saved cards. If ${ FROM.name } also uses this account, an administrator can merge the accounts.`;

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

	it( 'offers both merging and moving, with the summary, when the picked account is empty and deletable', async () => {
		const moveSubscription = jest.fn().mockResolvedValue( {} );
		const checkEmail = jest.fn().mockResolvedValue( {
			state: 'empty',
			canDelete: true,
			billingSubscriptions: 1,
			reader: summary( { ...FROM, plan: 'Digital Monthly', subscriptions: 1 } ),
			account: summary( TO ),
		} );
		let onMergeInstead;
		await act( async () => {
			( { onMergeInstead } = renderMove( { checkEmail, moveSubscription } ) );
		} );

		const merge = await screen.findByRole( 'button', { name: 'Merge Accounts Instead' } );
		expect(
			screen.getAllByText(
				`${ TO.name } has no orders, subscriptions or saved cards. If ${ FROM.name } also uses this account, merge the accounts instead. Merging deletes the empty account.`
			)[ 0 ]
		).toBeInTheDocument();
		expect( screen.getByText( /Access, future renewals and receipts move with the subscription/ ) ).toBeInTheDocument();
		fireEvent.click( merge );
		expect( onMergeInstead ).toHaveBeenCalledWith( TO.email );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Move Subscription' } ) );
		} );
		expect( moveSubscription ).toHaveBeenCalledWith( 40, FROM.id, TO.id );
	} );

	it( 'keeps Move Subscription when the picked account is empty but can’t be deleted', async () => {
		const moveSubscription = jest.fn().mockResolvedValue( {} );
		const checkEmail = jest.fn().mockResolvedValue( {
			state: 'empty',
			canDelete: false,
			deleteRefusalReason: 'permission',
			billingSubscriptions: 1,
			reader: summary( { ...FROM, plan: 'Digital Monthly', subscriptions: 1 } ),
			account: summary( TO ),
		} );
		await act( async () => {
			renderMove( { checkEmail, moveSubscription } );
		} );
		await waitFor( () => expect( checkEmail ).toHaveBeenCalled() );

		expect( screen.queryByRole( 'button', { name: 'Merge Accounts Instead' } ) ).not.toBeInTheDocument();
		expect( screen.getAllByText( PERMISSION_WARNING )[ 0 ] ).toBeInTheDocument();
		const move = screen.getByRole( 'button', { name: 'Move Subscription' } );
		expect( move ).toBeEnabled();
		await act( async () => {
			fireEvent.click( move );
		} );
		expect( moveSubscription ).toHaveBeenCalledWith( 40, FROM.id, TO.id );
	} );

	it( 'clears a failed search once a later one succeeds', async () => {
		const searchReaders = jest.fn().mockRejectedValueOnce( {} ).mockResolvedValue( [] );
		await act( async () => {
			renderMove( { searchReaders, checkEmail: jest.fn().mockRejectedValue( {} ) } );
		} );
		fireEvent.click( screen.getByRole( 'combobox' ) );
		const search = await screen.findByPlaceholderText( 'Search by name or email' );
		// The notice is also announced from a hidden live region, which can outlast it.
		const failure = () =>
			screen.queryAllByText( 'Readers couldn’t be searched. Try again.' ).filter( element => ! element.closest( '[aria-atomic]' ) );

		fireEvent.change( search, { target: { value: 'robin' } } );
		await waitFor( () => expect( failure() ).not.toHaveLength( 0 ) );
		fireEvent.change( search, { target: { value: 'robin s' } } );
		await waitFor( () => expect( searchReaders ).toHaveBeenCalledTimes( 2 ) );
		expect( failure() ).toHaveLength( 0 );
	} );

	it( 'waits for the account check before Move Subscription can be pressed', async () => {
		const moveSubscription = jest.fn();
		const checkEmail = jest.fn( () => new Promise( () => {} ) );
		await act( async () => {
			renderMove( { checkEmail, moveSubscription } );
		} );

		const move = screen.getByRole( 'button', { name: 'Move Subscription' } );
		expect( move ).toHaveAttribute( 'aria-disabled', 'true' );
		fireEvent.click( move );
		expect( moveSubscription ).not.toHaveBeenCalled();
	} );
} );

describe( 'changing an email', () => {
	const READER = { id: 12, name: 'Casey Reader', email: 'casey@old.test' };
	const HOLDER = { id: 7, name: 'Casey New', email: 'casey@new.test' };

	const renderChange = ( props, actions ) =>
		render(
			<AccountDialogRoot open onClose={ () => {} }>
				<ChangeEmailFlow reader={ READER } onMove={ () => {} } onClose={ () => {} } onDone={ () => {} } { ...props } actions={ actions } />
			</AccountDialogRoot>
		);

	it.each( [
		[ 'from the reader', false ],
		[ 'as a merge', true ],
	] )( 'shows an unused email filled in, without changing it, when the check runs on open %s', async ( _, isMerge ) => {
		const checkEmail = jest.fn().mockResolvedValue( { state: 'unused', billingSubscriptions: 0, reader: summary( READER ) } );
		const changeEmail = jest.fn().mockResolvedValue( { email: HOLDER.email, deletedUserId: 0, contactSyncFailures: [] } );
		await act( async () => {
			renderChange( { initialEmail: HOLDER.email, isMerge }, { checkEmail, changeEmail } );
		} );

		await waitFor( () => expect( checkEmail ).toHaveBeenCalledWith( READER.id, HOLDER.email ) );
		expect( await screen.findByLabelText( 'New email' ) ).toHaveValue( HOLDER.email );
		expect( changeEmail ).not.toHaveBeenCalled();
	} );

	const emptyCheck = overrides => ( {
		state: 'empty',
		canDelete: true,
		billingSubscriptions: 1,
		reader: summary( { ...READER, plan: 'Digital Monthly', subscriptions: 1, orders: 3 } ),
		account: summary( HOLDER ),
		...overrides,
	} );

	it( 'shows both accounts with Merge Accounts disabled and explained when the admin may not delete accounts', async () => {
		const checkEmail = jest.fn().mockResolvedValue( emptyCheck( { canDelete: false, deleteRefusalReason: 'permission' } ) );
		await act( async () => {
			renderChange( { initialEmail: HOLDER.email, isMerge: true }, { checkEmail, changeEmail: jest.fn() } );
		} );

		const merge = await screen.findByRole( 'button', { name: 'Merge Accounts' } );
		expect( screen.getByRole( 'link', { name: new RegExp( READER.name ) } ) ).toBeInTheDocument();
		expect( screen.getByText( '(this account)' ).parentElement ).toHaveTextContent( HOLDER.name );
		expect( merge ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( merge ).toHaveAccessibleDescription(
			`Only an administrator can delete accounts. Ask one to open ${ READER.name } and select Change Email.`
		);
	} );

	const historyCheck = overrides => ( {
		state: 'has-history',
		billingSubscriptions: 1,
		reader: summary( { ...READER, plan: 'Digital Monthly', subscriptions: 1, orders: 3 } ),
		account: summary( { ...HOLDER, orders: 2 } ),
		movableSubscriptions: [ { id: 40, plan: 'Digital Monthly' } ],
		...overrides,
	} );

	const typeEmail = async value => {
		const field = screen.getByLabelText( 'New email' );
		field.focus();
		await act( async () => {
			fireEvent.change( field, { target: { value } } );
		} );
		return field;
	};

	it( 'keeps the field and shows the accounts under it once the typed email is checked', async () => {
		const checkEmail = jest.fn().mockResolvedValue( emptyCheck() );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail: jest.fn() } );
		} );

		const field = await typeEmail( HOLDER.email );
		expect( screen.getByText( 'Checking for an account that uses this email…' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Change Email' } ) ).toHaveAttribute( 'aria-disabled', 'true' );

		expect( await screen.findByRole( 'button', { name: 'Merge Accounts' } ) ).not.toHaveAttribute( 'aria-disabled', 'true' );
		expect( checkEmail ).toHaveBeenCalledTimes( 1 );
		expect( checkEmail ).toHaveBeenCalledWith( READER.id, HOLDER.email );
		expect( screen.getByText( 'Delete' ).compareDocumentPosition( screen.getByText( 'Keep' ) ) ).toBe( Node.DOCUMENT_POSITION_FOLLOWING );
		expect( screen.getByLabelText( 'New email' ) ).toBe( field );
		expect( field ).toHaveFocus();
		expect( screen.getByRole( 'button', { name: 'Cancel' } ) ).toBeInTheDocument();
	} );

	it( 'offers the move instead when the empty account gained history before the merge', async () => {
		const refusal = 'The account that holds this email has orders of its own.';
		const checkEmail = jest.fn().mockResolvedValueOnce( emptyCheck() ).mockResolvedValueOnce( historyCheck() );
		const changeEmail = jest.fn().mockRejectedValue( { message: refusal, data: { status: 409 } } );
		await act( async () => {
			renderChange( { initialEmail: HOLDER.email, isMerge: true }, { checkEmail, changeEmail } );
		} );

		await act( async () => {
			fireEvent.click( await screen.findByRole( 'button', { name: 'Merge Accounts' } ) );
		} );

		expect( await screen.findByRole( 'button', { name: 'Move Subscription Instead' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Merge Accounts' } ) ).not.toBeInTheDocument();
		expect( screen.getAllByText( refusal )[ 0 ] ).toBeInTheDocument();
	} );

	it( 'clears the accounts when the email is edited, and ignores an answer for an older email', async () => {
		let answerOld;
		const checkEmail = jest
			.fn()
			.mockImplementationOnce( () => new Promise( resolve => ( answerOld = resolve ) ) )
			.mockResolvedValueOnce( historyCheck() );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail: jest.fn() } );
		} );

		await typeEmail( 'casey@other.test' );
		await waitFor( () => expect( checkEmail ).toHaveBeenCalledTimes( 1 ) );
		await typeEmail( HOLDER.email );
		expect( await screen.findByRole( 'button', { name: 'Move Subscription Instead' } ) ).toBeInTheDocument();

		await act( async () => {
			answerOld( emptyCheck() );
		} );
		expect( screen.queryByRole( 'button', { name: 'Merge Accounts' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Move Subscription Instead' } ) ).toBeInTheDocument();

		await typeEmail( 'casey@' );
		expect( screen.queryByRole( 'button', { name: 'Move Subscription Instead' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Change Email' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'changes a free email only when Change Email is pressed', async () => {
		const checkEmail = jest.fn().mockResolvedValue( { state: 'unused', billingSubscriptions: 0, reader: summary( READER ) } );
		const changeEmail = jest.fn().mockResolvedValue( { email: 'casey@free.test', deletedUserId: 0, contactSyncFailures: [] } );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail } );
		} );

		await typeEmail( 'casey@free.test' );
		const button = screen.getByRole( 'button', { name: 'Change Email' } );
		await waitFor( () => expect( button ).not.toHaveAttribute( 'aria-disabled', 'true' ) );
		expect( changeEmail ).not.toHaveBeenCalled();
		await act( async () => {
			fireEvent.click( button );
		} );
		expect( changeEmail ).toHaveBeenCalledWith( READER.id, 'casey@free.test', 0 );
	} );

	it.each( [
		[ 'no other account uses the email', { state: 'unused', billingSubscriptions: 0, reader: summary( READER ) }, true ],
		[ 'an empty account uses the email', emptyCheck(), false ],
		[ 'an account with history uses the email', historyCheck(), false ],
	] )( 'says what else changes under the field only when %s', async ( _, result, shown ) => {
		const checkEmail = jest.fn().mockResolvedValue( result );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail: jest.fn() } );
		} );

		const help =
			'There’s no confirmation step, so check for typos. Also updates the email in Stripe and in your newsletter service. ' +
			'If your newsletter service already has a contact with the new email, the two may be combined. You can’t undo this.';
		expect( screen.getByText( help ) ).toBeInTheDocument();
		await typeEmail( HOLDER.email );
		await waitFor( () => expect( screen.queryByText( 'Checking for an account that uses this email…' ) ).not.toBeInTheDocument() );
		expect( checkEmail ).toHaveBeenCalled();
		if ( shown ) {
			expect( screen.getByText( help ) ).toBeInTheDocument();
		} else {
			expect( screen.queryByText( help ) ).not.toBeInTheDocument();
		}
	} );

	it.each( [
		[ 'unused', { state: 'unused', billingSubscriptions: 0, reader: summary( READER ) }, 'No other account uses this email.' ],
		[ 'empty', emptyCheck(), 'An empty account already uses this email.' ],
		[ 'has-history', historyCheck(), 'This email belongs to another account with its own history.' ],
	] )( 'announces the %s result while focus stays in the field', async ( _, result, outcome ) => {
		const checkEmail = jest.fn().mockResolvedValue( result );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail: jest.fn() } );
		} );

		const field = await typeEmail( HOLDER.email );
		const status = screen.getAllByRole( 'status' ).find( region => region.closest( 'form' ) );
		await waitFor( () => expect( status ).toHaveTextContent( outcome ) );
		expect( field ).toHaveFocus();
	} );

	it( 'keeps the email field focused but read-only while Enter commits it', async () => {
		const checkEmail = jest.fn().mockResolvedValue( { state: 'unused', billingSubscriptions: 0, reader: summary( READER ) } );
		const changeEmail = jest.fn( () => new Promise( () => {} ) );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail } );
		} );

		const field = await typeEmail( 'casey@free.test' );
		await waitFor( () => expect( screen.getByRole( 'button', { name: 'Change Email' } ) ).not.toHaveAttribute( 'aria-disabled', 'true' ) );
		expect( field ).not.toHaveAttribute( 'readonly' );
		await act( async () => {
			fireEvent.submit( field.closest( 'form' ) );
		} );
		expect( changeEmail ).toHaveBeenCalledWith( READER.id, 'casey@free.test', 0 );
		expect( field ).toHaveAttribute( 'readonly' );
		expect( field ).toBeEnabled();
		expect( field ).toHaveFocus();
	} );

	it.each( [
		[ 'can be merged', {}, true ],
		[ 'can’t be merged by this admin', { canDelete: false, deleteRefusalReason: 'permission' }, false ],
	] )( 'warns that newsletter contacts may be combined only when the accounts %s', async ( _, overrides, shown ) => {
		const checkEmail = jest.fn().mockResolvedValue( { ...emptyCheck(), ...overrides } );
		await act( async () => {
			renderChange( { initialEmail: HOLDER.email, isMerge: true }, { checkEmail, changeEmail: jest.fn() } );
		} );

		await screen.findByRole( 'button', { name: 'Merge Accounts' } );
		const warning = screen.queryByText( /already has a contact with the new email, the two may be combined\. You can’t undo the merge\.$/ );
		expect( !! warning ).toBe( shown );
	} );

	it( 'makes the email field read-only while a merge runs', async () => {
		const checkEmail = jest.fn().mockResolvedValue( emptyCheck() );
		const changeEmail = jest.fn( () => new Promise( () => {} ) );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail } );
		} );

		const field = await typeEmail( HOLDER.email );
		const merge = await screen.findByRole( 'button', { name: 'Merge Accounts' } );
		expect( field ).not.toHaveAttribute( 'readonly' );
		await act( async () => {
			fireEvent.click( merge );
		} );
		expect( changeEmail ).toHaveBeenCalled();
		expect( field ).toHaveAttribute( 'readonly' );
	} );

	it( 'commits a free email on Enter after a failed check, without waiting for the next check', async () => {
		const checkEmail = jest
			.fn()
			.mockRejectedValueOnce( { message: 'The email couldn’t be checked. Try again.' } )
			.mockResolvedValueOnce( { state: 'unused', billingSubscriptions: 0, reader: summary( READER ) } );
		const changeEmail = jest.fn().mockResolvedValue( { email: 'casey@free.test', deletedUserId: 0, contactSyncFailures: [] } );
		await act( async () => {
			renderChange( {}, { checkEmail, changeEmail } );
		} );

		const field = await typeEmail( 'casey@free.test' );
		expect( await screen.findByText( 'The email couldn’t be checked. Try again.' ) ).toBeInTheDocument();
		await act( async () => {
			fireEvent.submit( field.closest( 'form' ) );
		} );
		expect( checkEmail ).toHaveBeenCalledTimes( 2 );
		expect( changeEmail ).toHaveBeenCalledWith( READER.id, 'casey@free.test', 0 );
	} );

	it( 'keeps the close button under an empty account’s comparison, and drops it while the merge runs', async () => {
		const checkEmail = jest.fn().mockResolvedValue( emptyCheck() );
		const changeEmail = jest.fn( () => new Promise( () => {} ) );
		await act( async () => {
			renderChange( { initialEmail: HOLDER.email, isMerge: true }, { checkEmail, changeEmail } );
		} );

		const merge = await screen.findByRole( 'button', { name: 'Merge Accounts' } );
		expect( screen.getByRole( 'button', { name: 'Close' } ) ).toBeInTheDocument();
		await act( async () => {
			fireEvent.click( merge );
		} );
		expect( screen.queryByRole( 'button', { name: 'Close' } ) ).not.toBeInTheDocument();
	} );

	it( 'compares this reader with the account that uses the email, towards that account', async () => {
		const checkEmail = jest.fn().mockResolvedValue( historyCheck() );
		await act( async () => {
			renderChange( { initialEmail: HOLDER.email }, { checkEmail, changeEmail: jest.fn() } );
		} );

		await screen.findByRole( 'button', { name: 'Move Subscription Instead' } );
		expect( screen.getByText( 'This reader' ).compareDocumentPosition( screen.getByText( 'Uses the email' ) ) ).toBe(
			Node.DOCUMENT_POSITION_FOLLOWING
		);
	} );

	it( 'keeps Merge Accounts focusable while the merge runs', async () => {
		const checkEmail = jest.fn().mockResolvedValue( emptyCheck() );
		const changeEmail = jest.fn( () => new Promise( () => {} ) );
		await act( async () => {
			renderChange( { initialEmail: HOLDER.email, isMerge: true }, { checkEmail, changeEmail } );
		} );

		const merge = await screen.findByRole( 'button', { name: 'Merge Accounts' } );
		merge.focus();
		await act( async () => {
			fireEvent.click( merge );
		} );

		expect( changeEmail ).toHaveBeenCalled();
		expect( merge ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( merge ).not.toBeDisabled();
		expect( merge ).toHaveFocus();
	} );
} );

describe( 'a new step in the account dialog', () => {
	it( 'takes focus to the title, not to a picker’s hidden input', async () => {
		const reader = { value: 4, label: 'Robin Staff' };
		const Step = ( { step } ) => (
			<AccountDialogRoot open onClose={ () => {} }>
				<AccountDialog title="Move subscription" step={ step } footer={ null }>
					{ 'pick' === step && (
						<SearchableSelectControl label="Move to" items={ [ reader ] } value={ reader } onValueChange={ () => {} } />
					) }
				</AccountDialog>
			</AccountDialogRoot>
		);
		const { rerender } = render( <Step step="check" /> );
		await act( async () => {
			rerender( <Step step="pick" /> );
		} );

		expect( document.querySelector( 'input[aria-hidden="true"]' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'heading', { name: 'Move subscription' } ) ).toHaveFocus();
	} );
} );
