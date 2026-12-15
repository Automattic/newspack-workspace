/**
 * Flow — change the email a reader signs in with, or merge an empty account into them.
 *
 * Built for the reader whose subscription is on an account with an older email:
 * they signed in with the email they use now, and the sign-in created a second,
 * empty account that holds it. The server checks who holds the email, and the
 * dialog shows one of four outcomes:
 *
 * - nobody holds it: the email changes straight away, with no confirm step,
 *   when the admin pressed Change Email (a check that ran on open shows the
 *   email filled in instead);
 * - an empty account holds it: the two accounts side by side, the empty one deleted;
 * - an empty account holds it, and the admin may not delete accounts: who can;
 * - an account with history holds it: nothing can be deleted, so the dialog
 *   offers to move this reader's subscription to that account instead.
 *
 * Opened from an empty account's "Possible duplicate" row, the flow is a merge:
 * it starts at the check, and the account on screen is the one deleted.
 *
 * The server re-checks everything on submit, so a stale dialog can't delete an
 * account that gained an order in the meantime.
 */

/**
 * WordPress dependencies.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, InputControl, Notice, Spinner, Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { AccountCard, AccountCompare, AccountDialog, EmailChange, accountContents, accountContentsWithDate } from './AccountDialog';
import type { AccountActions, ApiError, EmailCheck } from '../types';

/** The reader whose email changes. */
export interface ReaderRef {
	id: number;
	name: string;
	email: string;
}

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
	// Pre-fills the email and goes straight to the check.
	initialEmail?: string;
	// Opened from the empty account that holds `initialEmail`.
	isMerge?: boolean;
	// The plans whose billing email follows the reader's.
	billingPlans?: string[];
	actions: AccountActions;
	// Opens the move flow for one of the reader's subscriptions, towards the account holding the email.
	onMove: ( subscription: { id: number; plan: string }, target: ReaderRef, email: string ) => void;
	onClose: () => void;
	onDone: ( message: string ) => void;
} ) {
	const [ email, setEmail ] = useState( initialEmail );
	const [ check, setCheck ] = useState< EmailCheck | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	// An opening check that found nobody holding the email: the field step shows
	// it filled in, and Change Email commits it.
	const [ unusedOnOpen, setUnusedOnOpen ] = useState( false );

	const fail = ( fallback: string ) => ( e: unknown ) => {
		// The server's message is written for a publisher; show it as-is.
		setError( ( e as ApiError )?.message || fallback );
		setBusy( false );
	};

	// Only the admin pressing Change Email commits; a check that runs on its own never does.
	const runCheck = ( value: string, commitIfUnused: boolean ) => {
		setBusy( true );
		setError( '' );
		actions
			.checkEmail( reader.id, value.trim() )
			.then( result => {
				if ( 'unused' === result.state ) {
					if ( commitIfUnused ) {
						change( value.trim(), 0 );
						return;
					}
					setUnusedOnOpen( true );
					setBusy( false );
					return;
				}
				setCheck( result );
				setBusy( false );
			} )
			.catch( fail( __( 'The email couldn’t be checked. Try again.', 'newspack-plugin' ) ) );
	};

	useEffect( () => {
		if ( initialEmail ) {
			runCheck( initialEmail, false );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const newEmail = email.trim();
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
						  sprintf( __( '%1$s now signs in with %2$s.', 'newspack-plugin' ), reader.name, result.email )
				)
			)
			.catch( fail( __( 'The email couldn’t be changed. Try again.', 'newspack-plugin' ) ) );
	}
	const back = () => {
		setCheck( null );
		setError( '' );
	};

	const title = isMerge ? __( 'Merge accounts', 'newspack-plugin' ) : __( 'Change email', 'newspack-plugin' );
	const errorNotice = error && (
		<Notice.Root intent="error" politeness="assertive">
			<Notice.Description>{ error }</Notice.Description>
		</Notice.Root>
	);
	const cancelOrBack = isMerge ? (
		<Button key="cancel" variant="minimal" size="compact" disabled={ busy } onClick={ onClose }>
			{ __( 'Cancel', 'newspack-plugin' ) }
		</Button>
	) : (
		<Button key="back" variant="minimal" size="compact" disabled={ busy } onClick={ back }>
			{ __( 'Back', 'newspack-plugin' ) }
		</Button>
	);
	const closeButton = (
		<Button key="close" variant="outline" size="compact" onClick={ onClose }>
			{ __( 'Close', 'newspack-plugin' ) }
		</Button>
	);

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

	if ( ! check ) {
		const showsField = ! isMerge || unusedOnOpen;
		if ( ! showsField && ! error ) {
			return (
				<AccountDialog title={ title } step="checking" notices={ errorNotice } footer={ cancelOrBack }>
					<Stack justify="center">
						<Spinner />
					</Stack>
				</AccountDialog>
			);
		}
		if ( ! showsField ) {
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
							<Button key="check-failed-retry" size="compact" onClick={ () => runCheck( initialEmail, false ) }>
								{ __( 'Try Again', 'newspack-plugin' ) }
							</Button>
						</>
					}
				/>
			);
		}
		return (
			<AccountDialog
				title={ title }
				step="form"
				dismissible={ ! busy }
				notices={ errorNotice }
				footer={
					<>
						<Button key="form-cancel" variant="minimal" size="compact" disabled={ busy } onClick={ onClose }>
							{ __( 'Cancel', 'newspack-plugin' ) }
						</Button>
						<Button
							key="form-submit"
							size="compact"
							loading={ busy }
							disabled={ busy || ! newEmail }
							onClick={ () => runCheck( email, true ) }
						>
							{ __( 'Change Email', 'newspack-plugin' ) }
						</Button>
					</>
				}
			>
				<InputControl
					label={ __( 'New email', 'newspack-plugin' ) }
					type="email"
					value={ email }
					onValueChange={ setEmail }
					description={ alsoUpdates }
				/>
			</AccountDialog>
		);
	}

	const plan = check.reader.plan;
	const account = check.account!;
	const target = { id: account.id, name: account.name || account.email, email: account.email };
	const keptCard = ( heading: { label?: string; badge?: { text: string; intent: 'stable' } }, showsNewEmail: boolean ) => (
		<AccountCard
			{ ...heading }
			account={ check.reader }
			isCurrent={ ! isMerge }
			rows={ [
				...( showsNewEmail
					? [ { term: __( 'Sign-in email', 'newspack-plugin' ), value: <EmailChange from={ reader.email } to={ newEmail } /> } ]
					: [] ),
				{ term: __( 'On the account', 'newspack-plugin' ), value: accountContents( check.reader ) },
			] }
		/>
	);

	if ( 'empty' === check.state && check.canDelete ) {
		let footnote: string = __( 'Stripe and your newsletter service are updated too. You can’t undo the deletion.', 'newspack-plugin' );
		if ( 1 === check.billingSubscriptions && plan ) {
			footnote = sprintf(
				// translators: %s: a subscription's plan name.
				__(
					'Receipts for %s go to the new email, and Stripe and your newsletter service are updated. You can’t undo the deletion.',
					'newspack-plugin'
				),
				plan
			);
		} else if ( check.billingSubscriptions ) {
			footnote = __(
				'Receipts go to the new email, and Stripe and your newsletter service are updated. You can’t undo the deletion.',
				'newspack-plugin'
			);
		}
		let lead: string = sprintf(
			// translators: 1: an email, 2: reader's name.
			__( 'An empty account already uses %1$s. Merging deletes that account and moves the email to %2$s.', 'newspack-plugin' ),
			newEmail,
			reader.name
		);
		if ( isMerge ) {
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
		return (
			<AccountDialog
				title={ title }
				step="merge"
				size="large"
				dismissible={ false }
				notices={ errorNotice }
				footer={
					<>
						{ cancelOrBack }
						<Button
							key="merge-submit"
							size="compact"
							loading={ busy }
							disabled={ busy }
							onClick={ () => change( newEmail, check.account?.id || 0 ) }
						>
							{ __( 'Merge Accounts', 'newspack-plugin' ) }
						</Button>
					</>
				}
			>
				<p className="newspack-subscribers__modal-text">{ lead }</p>
				<AccountCompare
					first={ keptCard( { badge: { text: __( 'Keep', 'newspack-plugin' ), intent: 'stable' } }, true ) }
					second={
						<AccountCard
							badge={ { text: __( 'Delete', 'newspack-plugin' ), intent: 'high' } }
							account={ account }
							isCurrent={ isMerge }
							rows={ [
								{ term: __( 'Sign-in email', 'newspack-plugin' ), value: account.email },
								{ term: __( 'On the account', 'newspack-plugin' ), value: accountContentsWithDate( account ) },
							] }
						/>
					}
				/>
				<p className="newspack-subscribers__muted newspack-subscribers__modal-text">{ footnote }</p>
			</AccountDialog>
		);
	}

	if ( 'empty' === check.state ) {
		const isPermission = 'permission' === check.deleteRefusalReason;
		return (
			<AccountDialog
				title={ title }
				step="refused"
				footer={ closeButton }
				notices={
					! isPermission && (
						<Notice.Root intent="warning">
							<Notice.Description>{ check.deleteRefusal }</Notice.Description>
						</Notice.Root>
					)
				}
			>
				{ isPermission && (
					<>
						<p className="newspack-subscribers__modal-text">
							{ sprintf(
								// translators: %s: an email.
								__(
									'An empty account already uses %s. Moving the email here deletes that account, and only an administrator can delete accounts.',
									'newspack-plugin'
								),
								newEmail
							) }
						</p>
						<AccountCard
							label={ __( 'Uses the email', 'newspack-plugin' ) }
							account={ account }
							isCurrent={ isMerge }
							rows={ [ { term: __( 'On the account', 'newspack-plugin' ), value: accountContentsWithDate( account ) } ] }
						/>
						<p className="newspack-subscribers__muted newspack-subscribers__modal-text">
							{ sprintf(
								// translators: %s: the name of the reader whose email changes.
								__( 'Ask an administrator to open %s and select Change Email.', 'newspack-plugin' ),
								reader.name || reader.email
							) }
						</p>
					</>
				) }
			</AccountDialog>
		);
	}

	// The email belongs to an account with history: offer to move a subscription there instead.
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
	return (
		<AccountDialog
			title={ title }
			step="has-history"
			size="large"
			footer={
				<>
					{ cancelOrBack }
					{ 1 === movable.length ? (
						<Button key="move-instead" size="compact" onClick={ () => onMove( movable[ 0 ], target, newEmail ) }>
							{ __( 'Move Subscription Instead', 'newspack-plugin' ) }
						</Button>
					) : (
						closeButton
					) }
				</>
			}
		>
			<p className="newspack-subscribers__modal-text">
				{ sprintf(
					// translators: 1: an email, 2: the name of the account that holds it.
					__( '%1$s belongs to %2$s, an account with its own orders. Accounts with orders can’t be merged.', 'newspack-plugin' ),
					newEmail,
					target.name
				) }
			</p>
			<AccountCompare
				receiver="none"
				first={ keptCard( { label: __( 'This reader', 'newspack-plugin' ) }, false ) }
				second={
					<AccountCard
						label={ __( 'Uses the email', 'newspack-plugin' ) }
						account={ account }
						rows={ [ { term: __( 'On the account', 'newspack-plugin' ), value: accountContentsWithDate( account ) } ] }
					/>
				}
			/>
			<p className="newspack-subscribers__modal-text">{ offer }</p>
			{ movable.length > 1 && (
				<Stack direction="row" gap="sm" wrap="wrap">
					{ movable.map( subscription => (
						<Button key={ subscription.id } variant="outline" size="compact" onClick={ () => onMove( subscription, target, newEmail ) }>
							{
								// translators: %s: a subscription's plan name.
								sprintf( __( 'Move %s…', 'newspack-plugin' ), subscription.plan )
							}
						</Button>
					) ) }
				</Stack>
			) }
		</AccountDialog>
	);
}
