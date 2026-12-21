/**
 * Flow — move one individual subscription to another reader.
 *
 * For the rare case where the subscription is on the wrong account and both
 * accounts have history, so neither can be deleted to free an email. The admin
 * picks the reader (or arrives with one picked, from Change email), and the same
 * screen shows both accounts with the subscription moving between them: past
 * orders and the saved card stay on the previous account. When the picked
 * account turns out to be empty and the admin may delete it, the flow also
 * offers to merge the accounts, which keeps the reader's orders and cards
 * together. Move stays available, because an empty account can belong to
 * someone else, such as a partner the reader hands the subscription to.
 *
 * The profile offers this only where the server's move rules allow it.
 */

/**
 * WordPress dependencies.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useDebounce } from '@wordpress/compose';
import { Button, Notice, SearchableSelectControl, Spinner, Stack, VisuallyHidden } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { AccountCard, AccountCompare, AccountDialog, accountContents } from './AccountDialog';
import type { ReaderRef } from './ChangeEmailFlow';
import type { AccountActions, AccountSummary, ApiError, EmailCheck } from '../types';
import type { ReactNode } from 'react';

// The shortest search the picker sends.
const MIN_SEARCH_LENGTH = 2;

type TargetItem = { value: string; label: string; description: string; name: string; email: string };

const toItem = ( reader: ReaderRef ): TargetItem => ( {
	value: String( reader.id ),
	label: reader.name || reader.email,
	description: reader.email,
	name: reader.name || reader.email,
	email: reader.email,
} );

export default function MoveSubscriptionFlow( {
	subscription,
	from,
	target,
	cardLabel,
	actions,
	onBack,
	onMergeInstead,
	onClose,
	onDone,
}: {
	subscription: { id: number; plan: string };
	from: ReaderRef;
	// A reader already picked, when the flow continues from Change email.
	target?: ReaderRef;
	// The saved card the subscription charges, e.g. "Visa ending in 4242".
	cardLabel?: string;
	actions: AccountActions;
	// Returns to the step that opened this one.
	onBack?: () => void;
	// Opens Change email for `from`, pre-filled with the picked reader's email.
	onMergeInstead: ( email: string ) => void;
	onClose: () => void;
	onDone: ( message: string ) => void;
} ) {
	const [ chosen, setChosen ] = useState< TargetItem | null >( target ? toItem( target ) : null );
	const [ search, setSearch ] = useState( '' );
	const [ readers, setReaders ] = useState< TargetItem[] >( [] );
	const [ check, setCheck ] = useState< EmailCheck | null >( null );
	const [ checkFailed, setCheckFailed ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const setSearchDebounced = useDebounce( setSearch, 300 );

	useEffect( () => {
		if ( search.trim().length < MIN_SEARCH_LENGTH ) {
			setReaders( [] );
			return;
		}
		let cancelled = false;
		setError( '' );
		actions
			.searchReaders( search.trim() )
			.then( matches => {
				if ( ! cancelled ) {
					setReaders(
						matches
							.filter( match => match.id !== from.id && match.email )
							.map( match => toItem( { id: match.id, name: match.name || '', email: match.email as string } ) )
					);
				}
			} )
			.catch(
				e => ! cancelled && setError( ( e as ApiError )?.message || __( 'Readers couldn’t be searched. Try again.', 'newspack-plugin' ) )
			);
		return () => {
			cancelled = true;
		};
	}, [ search, actions, from.id ] );

	// The email check from the current reader's side says whether the picked
	// account is empty, and how many orders stay behind. The move doesn't need
	// it: the check refuses staff and some emails that a move accepts, so a
	// failed check falls back to what the dialog already knows.
	useEffect( () => {
		setCheck( null );
		setCheckFailed( false );
		if ( ! chosen ) {
			return;
		}
		let cancelled = false;
		actions
			.checkEmail( from.id, chosen.email )
			.then( result => ! cancelled && setCheck( result ) )
			.catch( () => ! cancelled && setCheckFailed( true ) );
		return () => {
			cancelled = true;
		};
	}, [ chosen, actions, from.id ] );

	const items = useMemo(
		() => ( chosen && ! readers.some( item => item.value === chosen.value ) ? [ chosen, ...readers ] : readers ),
		[ readers, chosen ]
	);

	const isEmpty = 'empty' === check?.state;
	const move = () => {
		if ( ! chosen ) {
			return;
		}
		setBusy( true );
		setError( '' );
		actions
			.moveSubscription( subscription.id, from.id, Number( chosen.value ) )
			.then( () =>
				// translators: 1: plan name, 2: the reader it moved to.
				onDone( sprintf( __( '%1$s moved to %2$s.', 'newspack-plugin' ), subscription.plan, chosen.name ) )
			)
			.catch( e => {
				setError( ( e as ApiError )?.message || __( 'The subscription couldn’t be moved. Try again.', 'newspack-plugin' ) );
				setBusy( false );
			} );
	};

	const withPlan = ( plan: ReactNode, rest: string ) => (
		<>
			{ plan }
			{ rest ? `, ${ rest }` : '' }
		</>
	);
	const known = ( reader: ReaderRef ): AccountSummary => ( {
		...reader,
		orders: 0,
		subscriptions: 0,
		plan: '',
		card: null,
	} );
	const holder = check?.account;
	const fromAccount = check?.reader;
	const checking = !! chosen && ! check && ! checkFailed;
	const offersMerge = isEmpty && !! check?.canDelete;
	const showsSummary = !! chosen && ( !! holder || checkFailed );
	let emptyWarning = '';
	if ( chosen && offersMerge ) {
		emptyWarning = sprintf(
			// translators: 1: the picked account's name, 2: the current reader's name.
			__(
				'%1$s has no orders, subscriptions or saved cards. If %2$s also uses this account, merge the accounts instead. Merging deletes the empty account.',
				'newspack-plugin'
			),
			chosen.name,
			from.name
		);
	} else if ( chosen && isEmpty && 'permission' === check?.deleteRefusalReason ) {
		emptyWarning = sprintf(
			// translators: 1: the picked account's name, 2: the current reader's name.
			__(
				'%1$s has no orders, subscriptions or saved cards. If %2$s also uses this account, an administrator can merge the accounts.',
				'newspack-plugin'
			),
			chosen.name,
			from.name
		);
	} else if ( chosen && isEmpty ) {
		// translators: %s: the picked account's name.
		emptyWarning = sprintf( __( '%s has no orders, subscriptions or saved cards.', 'newspack-plugin' ), chosen.name );
	}

	return (
		<AccountDialog
			title={ __( 'Move subscription', 'newspack-plugin' ) }
			dismissible={ ! busy }
			notices={
				error && (
					<Notice.Root intent="error" politeness="assertive">
						<Notice.Description>{ error }</Notice.Description>
					</Notice.Root>
				)
			}
			footer={
				<>
					<Button variant="minimal" size="compact" disabled={ busy } onClick={ onBack || onClose }>
						{ onBack ? __( 'Back', 'newspack-plugin' ) : __( 'Cancel', 'newspack-plugin' ) }
					</Button>
					<Button
						key="move"
						variant={ chosen && offersMerge ? 'outline' : undefined }
						size="compact"
						loading={ busy }
						disabled={ busy || ! chosen || checking }
						onClick={ move }
					>
						{ __( 'Move Subscription', 'newspack-plugin' ) }
					</Button>
					{ chosen && offersMerge && (
						<Button key="merge-instead" size="compact" disabled={ busy } onClick={ () => onMergeInstead( chosen.email ) }>
							{ __( 'Merge Accounts Instead', 'newspack-plugin' ) }
						</Button>
					) }
				</>
			}
		>
			<SearchableSelectControl
				label={
					// translators: %s: a subscription's plan name.
					sprintf( __( 'Move %s to', 'newspack-plugin' ), subscription.plan )
				}
				placeholder={ __( 'Search by name or email', 'newspack-plugin' ) }
				searchPlaceholder={ __( 'Search by name or email', 'newspack-plugin' ) }
				items={ items }
				filter={ null }
				value={ chosen }
				onValueChange={ value => setChosen( ( value as TargetItem | null ) || null ) }
				onInputValueChange={ setSearchDebounced }
				popupWidth="anchor"
			/>
			<div role="status">
				{ checking && (
					<Stack className="newspack-subscribers__email-check" direction="row" gap="sm" align="center">
						<Spinner />
						<span className="newspack-subscribers__muted">{ __( 'Checking this account…', 'newspack-plugin' ) }</span>
					</Stack>
				) }
			</div>
			<Notice.List className="newspack-subscribers__account-dialog-notices">
				{ emptyWarning && (
					<Notice.Root intent="warning">
						<Notice.Description>{ emptyWarning }</Notice.Description>
					</Notice.Root>
				) }
			</Notice.List>
			{ chosen && showsSummary && (
				<>
					<AccountCompare
						first={
							<AccountCard
								badge={ { text: __( 'From', 'newspack-plugin' ), intent: 'none' } }
								account={ fromAccount || known( from ) }
								isCurrent
								rows={ [
									{ term: __( 'Sign-in email', 'newspack-plugin' ), value: from.email },
									{
										term: __( 'On the account', 'newspack-plugin' ),
										value: withPlan(
											<del className="newspack-subscribers__email-old">
												<VisuallyHidden>{ __( 'Removed:', 'newspack-plugin' ) } </VisuallyHidden>
												{ subscription.plan }
											</del>,
											fromAccount ? accountContents( fromAccount, { skipPlan: true } ) : ''
										),
									},
								] }
							/>
						}
						second={
							<AccountCard
								badge={ { text: __( 'To', 'newspack-plugin' ), intent: 'none' } }
								account={ holder || known( { id: Number( chosen.value ), name: chosen.name, email: chosen.email } ) }
								rows={ [
									{ term: __( 'Sign-in email', 'newspack-plugin' ), value: holder?.email || chosen.email },
									{
										term: __( 'On the account', 'newspack-plugin' ),
										value: withPlan(
											<ins className="newspack-subscribers__email-new">
												<VisuallyHidden>{ __( 'Added:', 'newspack-plugin' ) } </VisuallyHidden>
												{ subscription.plan }
											</ins>,
											holder
												? [ holder.plan, accountContents( holder, { skipPlan: true } ) ].filter( Boolean ).join( ', ' )
												: ''
										),
									},
								] }
							/>
						}
					/>
					<p className="newspack-subscribers__muted newspack-subscribers__modal-text">
						{ cardLabel
							? sprintf(
									// translators: 1: a saved card, e.g. "Visa ending in 4242", 2: the reader it moves from, 3: the reader it moves to.
									__(
										'Access, future renewals and receipts move with the subscription. Renewals keep charging the %1$s. If %2$s removes it, renewals stop until %3$s adds a card in My Account.',
										'newspack-plugin'
									),
									cardLabel,
									from.name,
									chosen.name
							  )
							: __( 'Access, future renewals and receipts move with the subscription.', 'newspack-plugin' ) }
					</p>
				</>
			) }
		</AccountDialog>
	);
}
