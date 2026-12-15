/**
 * Flow — change the email a reader signs in with.
 *
 * Built for the reader whose subscription is on an account with an older email:
 * they signed in with the email they use now, and the sign-in created a second,
 * empty account that holds it. The admin enters the email, the server checks
 * who holds it, and the dialog confirms one of three outcomes:
 *
 * - nobody holds it: a plain email change;
 * - an empty account holds it: that account is deleted and the email moves here;
 * - an account with history holds it: nothing can be deleted, so the dialog
 *   offers to move this reader's subscription to that account instead.
 *
 * The server re-checks everything on submit, so a stale dialog can't delete an
 * account that gained an order in the meantime.
 */

/**
 * WordPress dependencies.
 */
import { createInterpolateElement, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice, TextControl } from '@wordpress/components';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { Button, Modal } from '../../../../packages/components/src';
import AccountSummaryCard from './AccountSummaryCard';
import { StepButtons } from './steps';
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
	actions,
	onMove,
	onClose,
	onDone,
}: {
	reader: ReaderRef;
	// Pre-fills the email and skips straight to the check.
	initialEmail?: string;
	actions: AccountActions;
	// Opens the move flow for one of the reader's subscriptions, towards the account holding the email.
	onMove: ( subscription: { id: number; plan: string }, target: ReaderRef ) => void;
	onClose: () => void;
	onDone: ( message: string ) => void;
} ) {
	const [ email, setEmail ] = useState( initialEmail );
	const [ check, setCheck ] = useState< EmailCheck | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const fail = ( e: unknown ) => {
		// The server's message is written for a publisher; show it as-is.
		setError( ( e as ApiError )?.message || __( 'Something went wrong.', 'newspack-plugin' ) );
		setBusy( false );
	};

	const runCheck = ( value: string ) => {
		setBusy( true );
		setError( '' );
		actions
			.checkEmail( reader.id, value.trim() )
			.then( result => {
				setCheck( result );
				setBusy( false );
			} )
			.catch( fail );
	};

	// A pre-filled email comes from a shortcut that already knows the answer it wants.
	useEffect( () => {
		if ( initialEmail ) {
			runCheck( initialEmail );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const change = () => {
		const newEmail = email.trim();
		setBusy( true );
		setError( '' );
		actions
			.changeEmail( reader.id, newEmail, 'empty' === check?.state ? check.account?.id : 0 )
			.then( result =>
				onDone(
					result.deletedUserId
						? // translators: 1: reader's name, 2: new email.
						  sprintf( __( '%1$s now signs in with %2$s. The empty account was deleted.', 'newspack-plugin' ), reader.name, result.email )
						: // translators: 1: reader's name, 2: new email.
						  sprintf( __( '%1$s now signs in with %2$s.', 'newspack-plugin' ), reader.name, result.email )
				)
			)
			.catch( fail );
	};

	const title = __( 'Change email', 'newspack-plugin' );
	const errorNotice = error && (
		<Notice status="error" isDismissible={ false }>
			{ error }
		</Notice>
	);
	const back = () => {
		setCheck( null );
		setError( '' );
	};
	// Names are tokens, never part of a format string: a "<" in a name would otherwise be parsed as markup.
	const tokens = { email: <strong>{ email.trim() }</strong>, current: <strong>{ reader.email }</strong>, name: <>{ reader.name }</> };
	const billingLine = check?.billingSubscriptions
		? sprintf(
				// translators: %d: number of subscriptions whose billing email changes.
				_n(
					'Receipts and renewal emails go to the new email. The billing email changes on the account and on %d active subscription.',
					'Receipts and renewal emails go to the new email. The billing email changes on the account and on %d active subscriptions.',
					check.billingSubscriptions,
					'newspack-plugin'
				),
				check.billingSubscriptions
		  )
		: __( 'Receipts go to the new email too.', 'newspack-plugin' );
	const syncLine = __( 'The email is also updated in Stripe and in the newsletter service.', 'newspack-plugin' );

	if ( ! check ) {
		return (
			<Modal title={ title } onRequestClose={ onClose } size="small">
				<Stack direction="column" gap="lg">
					{ errorNotice }
					<p className="newspack-subscribers__modal-text">
						{ createInterpolateElement(
							__( '<name/> signs in with <current/>. Enter the email they want to use instead.', 'newspack-plugin' ),
							tokens
						) }
					</p>
					<TextControl
						label={ __( 'New email', 'newspack-plugin' ) }
						type="email"
						value={ email }
						onChange={ setEmail }
						help={ __( 'The email changes straight away, without a confirmation step.', 'newspack-plugin' ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<StepButtons
						leftLabel={ __( 'Cancel', 'newspack-plugin' ) }
						onLeft={ onClose }
						rightLabel={ __( 'Continue', 'newspack-plugin' ) }
						onRight={ () => runCheck( email ) }
						busy={ busy }
						disabled={ busy }
						primaryDisabled={ ! email.trim() }
					/>
				</Stack>
			</Modal>
		);
	}

	if ( 'unused' === check.state ) {
		return (
			<Modal title={ title } onRequestClose={ busy ? () => {} : onClose } size="small">
				<Stack direction="column" gap="lg">
					{ errorNotice }
					<p className="newspack-subscribers__modal-text">
						{ createInterpolateElement( __( '<name/> will sign in with <email/> instead of <current/>.', 'newspack-plugin' ), tokens ) }
					</p>
					<p className="newspack-subscribers__modal-text">{ `${ billingLine } ${ syncLine }` }</p>
					<StepButtons
						leftLabel={ __( 'Back', 'newspack-plugin' ) }
						onLeft={ back }
						rightLabel={ title }
						onRight={ change }
						busy={ busy }
						disabled={ busy }
					/>
				</Stack>
			</Modal>
		);
	}

	const account = check.account!;
	const target = { id: account.id, name: account.name || account.email, email: account.email };

	if ( 'empty' === check.state ) {
		return (
			<Modal title={ title } onRequestClose={ busy ? () => {} : onClose } size="small">
				<Stack direction="column" gap="lg">
					{ errorNotice }
					<p className="newspack-subscribers__modal-text">
						{ createInterpolateElement(
							__(
								'<email/> already belongs to another account. Nothing is on it: it was probably created when the reader signed in with this email.',
								'newspack-plugin'
							),
							tokens
						) }
					</p>
					<AccountSummaryCard account={ account } isEmpty />
					{ check.canDelete && (
						<Stack direction="column" gap="sm">
							<p className="newspack-subscribers__modal-text">{ __( 'When you confirm:', 'newspack-plugin' ) }</p>
							<ul className="newspack-subscribers__modal-list">
								<li>{ __( 'The empty account is deleted.', 'newspack-plugin' ) }</li>
								<li>
									{ createInterpolateElement(
										__(
											'<name/> signs in with <email/>. Their subscriptions, orders and saved cards stay as they are.',
											'newspack-plugin'
										),
										tokens
									) }
								</li>
								<li>{ billingLine }</li>
								<li>{ syncLine }</li>
							</ul>
						</Stack>
					) }
					{ check.canDelete ? (
						<StepButtons
							leftLabel={ __( 'Back', 'newspack-plugin' ) }
							onLeft={ back }
							rightLabel={ __( 'Delete empty account and change email', 'newspack-plugin' ) }
							onRight={ change }
							busy={ busy }
							disabled={ busy }
							isDestructive
						/>
					) : (
						<>
							<Notice status="warning" isDismissible={ false }>
								{ check.deleteRefusal }
							</Notice>
							<StepButtons
								leftLabel={ __( 'Back', 'newspack-plugin' ) }
								onLeft={ back }
								rightLabel={ __( 'Close', 'newspack-plugin' ) }
								onRight={ onClose }
							/>
						</>
					) }
				</Stack>
			</Modal>
		);
	}

	// The email belongs to an account with history: offer to move a subscription there instead.
	const movable = check.movableSubscriptions || [];
	return (
		<Modal title={ title } onRequestClose={ onClose } size="small">
			<Stack direction="column" gap="lg">
				<p className="newspack-subscribers__modal-text">
					{ createInterpolateElement(
						__(
							"<email/> belongs to another account that has history of its own, so the email can't move to <name/>.",
							'newspack-plugin'
						),
						tokens
					) }
				</p>
				<AccountSummaryCard account={ account } isEmpty={ false } />
				{ 1 === movable.length && (
					<p className="newspack-subscribers__modal-text">
						{ createInterpolateElement(
							__(
								"Move <plan/> to that account instead? The reader then signs in with <email/> and keeps that account's order history.",
								'newspack-plugin'
							),
							{ ...tokens, plan: <strong>{ movable[ 0 ].plan }</strong> }
						) }
					</p>
				) }
				{ movable.length > 1 && (
					<Stack direction="column" gap="sm">
						<p className="newspack-subscribers__modal-text">
							{ __( 'Move one of these subscriptions to that account instead:', 'newspack-plugin' ) }
						</p>
						{ movable.map( subscription => (
							<Button key={ subscription.id } variant="secondary" size="compact" onClick={ () => onMove( subscription, target ) }>
								{
									// translators: %s: a subscription's plan name.
									sprintf( __( 'Move %s…', 'newspack-plugin' ), subscription.plan )
								}
							</Button>
						) ) }
					</Stack>
				) }
				{ 0 === movable.length && (
					<p className="newspack-subscribers__modal-text">
						{ __( 'This reader has no active subscription that can move to another account.', 'newspack-plugin' ) }
					</p>
				) }
				<StepButtons
					leftLabel={ __( 'Back', 'newspack-plugin' ) }
					onLeft={ back }
					rightLabel={ 1 === movable.length ? __( 'Move subscription…', 'newspack-plugin' ) : __( 'Close', 'newspack-plugin' ) }
					onRight={ 1 === movable.length ? () => onMove( movable[ 0 ], target ) : onClose }
				/>
			</Stack>
		</Modal>
	);
}
