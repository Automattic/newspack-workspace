/**
 * Flow — change the email a reader signs in with, or merge an empty account into them.
 *
 * Built for the reader whose subscription is on an account with an older email:
 * they signed in with the email they use now, and the sign-in created a second,
 * empty account that holds it. The email field stays on screen, and the server
 * checks who holds the email as it is typed, with the result shown under the
 * field:
 *
 * - nobody holds it: no accounts to compare, and Change Email commits it;
 * - an empty account holds it: the two accounts side by side, the empty one deleted;
 * - an empty account holds it, and the admin may not delete accounts: the same
 *   comparison, with Merge Accounts disabled and a note on who can;
 * - an account with history holds it: nothing can be deleted, so the dialog
 *   offers to move this reader's subscription to that account instead.
 *
 * A check that runs on its own never commits: only the admin pressing Change
 * Email does.
 *
 * Opened from the notice on an empty account's profile, the flow is a merge:
 * there is no field, it starts at the check, and the account on screen is the
 * one deleted.
 *
 * The server re-checks everything on submit, so a stale dialog can't delete an
 * account that gained an order in the meantime.
 */

/**
 * WordPress dependencies.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useInstanceId } from '@wordpress/compose';
import { Button, InputControl, Notice, Spinner, Stack, VisuallyHidden } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { AccountCard, AccountCompare, AccountDialog, EmailChange, accountContents, accountContentsWithDate } from './AccountDialog';
import type { AccountActions, ApiError, ContactSyncFailure, EmailCheck } from '../types';
import type { FormEvent } from 'react';

/** The reader whose email changes. */
export interface ReaderRef {
	id: number;
	name: string;
	email: string;
}

// How long typing must pause before the email is checked.
const CHECK_DELAY = 400;
const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export default function ChangeEmailFlow( {
	reader,
	initialEmail = '',
	isMerge = false,
	billingPlans = [],
	actions,
	onMove,
	onClose,
	onDone,
}: {
	reader: ReaderRef;
	// Pre-fills the email and checks it straight away.
	initialEmail?: string;
	// Opened from the empty account that holds `initialEmail`.
	isMerge?: boolean;
	// The plans whose billing email follows the reader's.
	billingPlans?: string[];
	actions: AccountActions;
	// Opens the move flow for one of the reader's subscriptions, towards the account holding the email.
	onMove: ( subscription: { id: number; plan: string }, target: ReaderRef, email: string ) => void;
	onClose: () => void;
	// `failures` lists the newsletter services that kept the old email.
	onDone: ( message: string, failures: ContactSyncFailure[] ) => void;
} ) {
	const [ email, setEmail ] = useState( initialEmail );
	const [ check, setCheck ] = useState< EmailCheck | null >( null );
	const [ checking, setChecking ] = useState( false );
	const [ checkFailed, setCheckFailed ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	// A merge whose email turned out to be free shows the field, like Change email.
	const [ unusedOnOpen, setUnusedOnOpen ] = useState( false );
	const refusalNoteId = useInstanceId( ChangeEmailFlow, 'newspack-subscribers-merge-refusal' );
	const historyNoteId = useInstanceId( ChangeEmailFlow, 'newspack-subscribers-email-history' );
	// Each check gets a number, so a slower, older answer never replaces a newer one.
	const latestCheck = useRef( 0 );
	const pendingCheck = useRef< ReturnType< typeof setTimeout > | undefined >( undefined );
	const opened = useRef( false );

	const newEmail = email.trim();
	const isValid = EMAIL_PATTERN.test( newEmail );
	const showsField = ! isMerge || unusedOnOpen;
	// Once the field shows, the email can be one that another empty account holds.
	const mergesThisAccount = isMerge && ! unusedOnOpen;

	function change( value: string, replaceUserId: number ) {
		setBusy( true );
		setError( '' );
		actions
			.changeEmail( reader.id, value, replaceUserId )
			.then( result =>
				onDone(
					result.deletedUserId
						? // translators: 1: reader's name, 2: new email.
						  sprintf( __( 'Accounts merged. %1$s now signs in with %2$s.', 'newspack-plugin' ), reader.name, result.email )
						: // translators: 1: reader's name, 2: new email.
						  sprintf( __( '%1$s now signs in with %2$s.', 'newspack-plugin' ), reader.name, result.email ),
					result.contactSyncFailures
				)
			)
			.catch( e => {
				// The server's message is written for a publisher; show it as-is.
				const message = ( e as ApiError )?.message || __( 'The email couldn’t be changed. Try again.', 'newspack-plugin' );
				setBusy( false );
				// A conflict means the account changed since the check, so what the
				// dialog offers is out of date.
				if ( 409 === ( e as ApiError )?.data?.status ) {
					runCheck( value, { reason: message } );
				} else {
					setError( message );
				}
			} );
	}

	// `reason` is why the check runs again, and stays on screen with the new result.
	function runCheck( value: string, { commitIfUnused = false, reason = '' } = {} ) {
		clearTimeout( pendingCheck.current );
		const request = ++latestCheck.current;
		setChecking( true );
		setCheckFailed( false );
		setError( reason );
		actions
			.checkEmail( reader.id, value )
			.then( result => {
				if ( request !== latestCheck.current ) {
					return;
				}
				setChecking( false );
				if ( 'unused' === result.state ) {
					if ( commitIfUnused ) {
						change( value, 0 );
						return;
					}
					setUnusedOnOpen( true );
				}
				setCheck( result );
			} )
			.catch( e => {
				if ( request !== latestCheck.current ) {
					return;
				}
				setChecking( false );
				setCheckFailed( true );
				setCheck( null );
				setError( ( e as ApiError )?.message || __( 'The email couldn’t be checked. Try again.', 'newspack-plugin' ) );
			} );
	}

	useEffect( () => {
		const opening = ! opened.current;
		opened.current = true;
		latestCheck.current++;
		clearTimeout( pendingCheck.current );
		setCheck( null );
		setCheckFailed( false );
		setChecking( false );
		if ( ! opening ) {
			setError( '' );
		}
		if ( ! EMAIL_PATTERN.test( newEmail ) ) {
			return;
		}
		if ( opening ) {
			runCheck( newEmail );
			return;
		}
		setChecking( true );
		pendingCheck.current = setTimeout( () => runCheck( newEmail ), CHECK_DELAY );
		return () => clearTimeout( pendingCheck.current );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ newEmail ] );

	const title = isMerge ? __( 'Merge accounts', 'newspack-plugin' ) : __( 'Change email', 'newspack-plugin' );
	const errorNotice = error && (
		<Notice.Root intent="error" politeness="assertive">
			<Notice.Description>{ error }</Notice.Description>
		</Notice.Root>
	);
	const cancel = (
		<Button key="cancel" variant="minimal" size="compact" disabled={ busy } onClick={ onClose }>
			{ __( 'Cancel', 'newspack-plugin' ) }
		</Button>
	);

	if ( ! check && ! showsField ) {
		if ( ! checkFailed ) {
			return (
				<AccountDialog title={ title } step="checking" notices={ errorNotice } footer={ cancel }>
					<Stack justify="center">
						<Spinner />
						<VisuallyHidden role="status">{ __( 'Checking for an account that uses this email…', 'newspack-plugin' ) }</VisuallyHidden>
					</Stack>
				</AccountDialog>
			);
		}
		return (
			<AccountDialog
				title={ title }
				step="check-failed"
				notices={ errorNotice }
				footer={
					<>
						<Button key="check-failed-close" variant="minimal" size="compact" onClick={ onClose }>
							{ __( 'Close', 'newspack-plugin' ) }
						</Button>
						<Button key="check-failed-retry" size="compact" onClick={ () => runCheck( initialEmail.trim() ) }>
							{ __( 'Try Again', 'newspack-plugin' ) }
						</Button>
					</>
				}
			/>
		);
	}

	// The check only looks at accounts on this site, and the new email can also be a
	// newsletter contact with no account, so this shows even when no account uses it.
	const combinesContacts = __( 'If your newsletter service already has a contact with the new email, the two may be combined.', 'newspack-plugin' );
	let alsoUpdates: string = __( 'Also updates the email in Stripe and in your newsletter service.', 'newspack-plugin' );
	if ( 1 === billingPlans.length ) {
		alsoUpdates = sprintf(
			// translators: %s: a subscription's plan name.
			__( 'Also updates the billing email on %s, in Stripe and in your newsletter service.', 'newspack-plugin' ),
			billingPlans[ 0 ]
		);
	} else if ( billingPlans.length ) {
		alsoUpdates = __( 'Also updates the billing email on their subscriptions, in Stripe and in your newsletter service.', 'newspack-plugin' );
	}

	const account = check?.account;
	const target = account ? { id: account.id, name: account.name || account.email, email: account.email } : null;
	const keptCard = ( heading: { badge?: { text: string; intent: 'stable' | 'none' } }, showsNewEmail: boolean ) =>
		check && (
			<AccountCard
				{ ...heading }
				account={ check.reader }
				isCurrent={ ! mergesThisAccount }
				rows={ [
					...( showsNewEmail
						? [ { term: __( 'Sign-in email', 'newspack-plugin' ), value: <EmailChange from={ reader.email } to={ newEmail } /> } ]
						: [] ),
					{ term: __( 'On the account', 'newspack-plugin' ), value: accountContents( check.reader ) },
				] }
			/>
		);

	let result = null;
	let primary = (
		<Button
			key="change-submit"
			size="compact"
			loading={ busy }
			disabled={ busy || checking || ! isValid || ( ! check && ! checkFailed ) || ( !! check && 'unused' !== check.state ) }
			onClick={ () => ( check ? change( newEmail, 0 ) : runCheck( newEmail, { commitIfUnused: true } ) ) }
		>
			{ __( 'Change Email', 'newspack-plugin' ) }
		</Button>
	);
	let canMerge = false;

	if ( check && account && target && 'empty' === check.state ) {
		const plan = check.reader.plan;
		canMerge = !! check.canDelete;
		let footnote: string = __( 'Stripe and your newsletter service are updated too.', 'newspack-plugin' );
		if ( 1 === check.billingSubscriptions && plan ) {
			footnote = sprintf(
				// translators: %s: a subscription's plan name.
				__( 'Receipts for %s go to the new email, and Stripe and your newsletter service are updated.', 'newspack-plugin' ),
				plan
			);
		} else if ( check.billingSubscriptions ) {
			footnote = __( 'Receipts go to the new email, and Stripe and your newsletter service are updated.', 'newspack-plugin' );
		}
		footnote = `${ footnote } ${ combinesContacts } ${ __( 'You can’t undo the merge.', 'newspack-plugin' ) }`;
		let lead: string = sprintf(
			// translators: 1: an email, 2: reader's name.
			__( 'An empty account already uses %1$s. Merging deletes that account and moves the email to %2$s.', 'newspack-plugin' ),
			newEmail,
			reader.name
		);
		if ( mergesThisAccount ) {
			lead = plan
				? sprintf(
						// translators: 1: reader's name, 2: their plan, 3: an email.
						__( '%1$s keeps %2$s and signs in with %3$s from now on. This empty account is deleted.', 'newspack-plugin' ),
						reader.name,
						plan,
						newEmail
				  )
				: sprintf(
						// translators: 1: reader's name, 2: an email.
						__( '%1$s signs in with %2$s from now on. This empty account is deleted.', 'newspack-plugin' ),
						reader.name,
						newEmail
				  );
		}
		if ( ! canMerge ) {
			footnote =
				'permission' === check.deleteRefusalReason || ! check.deleteRefusal
					? sprintf(
							// translators: %s: the name of the reader whose email changes.
							__( 'Only an administrator can delete accounts. Ask one to open %s and select Change Email.', 'newspack-plugin' ),
							reader.name || reader.email
					  )
					: check.deleteRefusal;
		}
		primary = (
			<Button
				key="merge-submit"
				size="compact"
				loading={ busy }
				disabled={ busy || checking || ! canMerge }
				aria-describedby={ canMerge ? undefined : refusalNoteId }
				onClick={ () => change( newEmail, account.id ) }
			>
				{ __( 'Merge Accounts', 'newspack-plugin' ) }
			</Button>
		);
		result = (
			<>
				<p className="newspack-subscribers__modal-text">{ lead }</p>
				<AccountCompare
					first={
						<AccountCard
							badge={ { text: __( 'Delete', 'newspack-plugin' ), intent: 'high' } }
							account={ account }
							isCurrent={ mergesThisAccount }
							rows={ [
								{ term: __( 'Sign-in email', 'newspack-plugin' ), value: account.email },
								{ term: __( 'On the account', 'newspack-plugin' ), value: accountContentsWithDate( account ) },
							] }
						/>
					}
					second={ keptCard( { badge: { text: __( 'Keep', 'newspack-plugin' ), intent: 'stable' } }, true ) }
				/>
				<p id={ canMerge ? undefined : refusalNoteId } className="newspack-subscribers__muted newspack-subscribers__modal-text">
					{ footnote }
				</p>
			</>
		);
	} else if ( check && account && target && 'has-history' === check.state ) {
		const movable = check.movableSubscriptions || [];
		let offer: string = sprintf(
			// translators: %s: reader's name.
			__( '%s has no subscription that can move to another account.', 'newspack-plugin' ),
			reader.name
		);
		if ( 1 === movable.length ) {
			offer = sprintf(
				// translators: 1: a plan name, 2: the other account's name, 3: reader's name, 4: the other account's email.
				__( 'Instead, move %1$s to %2$s. %3$s then signs in with %4$s to keep their access.', 'newspack-plugin' ),
				movable[ 0 ].plan,
				target.name,
				reader.name,
				account.email
			);
		} else if ( movable.length > 1 ) {
			offer = sprintf(
				// translators: %s: the other account's name.
				__( 'Instead, move one of this reader’s subscriptions to %s.', 'newspack-plugin' ),
				target.name
			);
		}
		if ( 1 === movable.length ) {
			primary = (
				<Button key="move-instead" size="compact" onClick={ () => onMove( movable[ 0 ], target, newEmail ) }>
					{ __( 'Move Subscription Instead', 'newspack-plugin' ) }
				</Button>
			);
		} else {
			primary = (
				<Button key="change-submit" size="compact" disabled aria-describedby={ historyNoteId }>
					{ __( 'Change Email', 'newspack-plugin' ) }
				</Button>
			);
		}
		result = (
			<>
				<p id={ historyNoteId } className="newspack-subscribers__modal-text">
					{ sprintf(
						// translators: 1: an email, 2: the name of the account that holds it.
						__( '%1$s belongs to %2$s, which has its own history, so the accounts can’t be merged.', 'newspack-plugin' ),
						newEmail,
						target.name
					) }
				</p>
				<AccountCompare
					first={ keptCard( { badge: { text: __( 'This reader', 'newspack-plugin' ), intent: 'none' } }, false ) }
					second={
						<AccountCard
							badge={ { text: __( 'Uses the email', 'newspack-plugin' ), intent: 'none' } }
							account={ account }
							rows={ [ { term: __( 'On the account', 'newspack-plugin' ), value: accountContentsWithDate( account ) } ] }
						/>
					}
				/>
				<p className="newspack-subscribers__modal-text">{ offer }</p>
				{ movable.length > 1 && (
					<Stack direction="row" gap="sm" wrap="wrap">
						{ movable.map( subscription => (
							<Button
								key={ subscription.id }
								variant="outline"
								size="compact"
								onClick={ () => onMove( subscription, target, newEmail ) }
							>
								{
									// translators: %s: a subscription's plan name.
									sprintf( __( 'Move %s…', 'newspack-plugin' ), subscription.plan )
								}
							</Button>
						) ) }
					</Stack>
				) }
			</>
		);
	}

	const footer = (
		<>
			{ cancel }
			{ primary }
		</>
	);

	if ( ! showsField ) {
		return (
			<AccountDialog
				title={ title }
				step={ check?.state || 'checking' }
				dismissible={ ! busy }
				notices={ errorNotice }
				footer={
					'has-history' === check?.state && 1 !== ( check.movableSubscriptions || [] ).length ? (
						<Button key="close" variant="outline" size="compact" onClick={ onClose }>
							{ __( 'Close', 'newspack-plugin' ) }
						</Button>
					) : (
						footer
					)
				}
			>
				{ result }
			</AccountDialog>
		);
	}

	const outcomes = {
		unused: __( 'No other account uses this email.', 'newspack-plugin' ),
		empty: __( 'An empty account already uses this email.', 'newspack-plugin' ),
		'has-history': __( 'This email belongs to another account with its own history.', 'newspack-plugin' ),
	};

	const submit = ( event: FormEvent ) => {
		event.preventDefault();
		if ( busy || ! isValid || ( checking && check ) ) {
			return;
		}
		if ( 'unused' === check?.state ) {
			change( newEmail, 0 );
		} else if ( ! check ) {
			runCheck( newEmail, { commitIfUnused: checkFailed } );
		}
	};

	return (
		<AccountDialog title={ title } step="form" dismissible={ ! busy } notices={ errorNotice } footer={ footer }>
			<form onSubmit={ submit }>
				<InputControl
					label={ __( 'New email', 'newspack-plugin' ) }
					type="email"
					value={ email }
					readOnly={ busy }
					onValueChange={ setEmail }
					description={
						! check || 'unused' === check.state
							? `${ __(
									'There’s no confirmation step, so check for typos.',
									'newspack-plugin'
							  ) } ${ alsoUpdates } ${ combinesContacts } ${ __( 'You can’t undo this.', 'newspack-plugin' ) }`
							: undefined
					}
				/>
				<div role="status">
					{ checking && (
						<Stack className="newspack-subscribers__email-check" direction="row" gap="sm" align="center">
							<Spinner />
							<span className="newspack-subscribers__muted">
								{ __( 'Checking for an account that uses this email…', 'newspack-plugin' ) }
							</span>
						</Stack>
					) }
					{ ! checking && check && <VisuallyHidden>{ outcomes[ check.state ] }</VisuallyHidden> }
				</div>
			</form>
			{ result }
		</AccountDialog>
	);
}
