/**
 * The dialog the account fixes share, and the account cards they compare.
 *
 * One `AccountDialogRoot` stays open while a fix runs, so moving from Change
 * email to Move subscription swaps the dialog's content in place instead of
 * closing one dialog and opening another. Each step renders an `AccountDialog`
 * and says whether it may be dismissed: a step that deletes an account must be
 * answered with one of its buttons.
 *
 * Every step keeps the width the account comparison needs, so the dialog
 * never changes size between steps. When the content changes under an open
 * dialog, focus moves to the new step's first field, else its title, so it
 * never stays on a button whose meaning changed.
 */

/**
 * WordPress dependencies.
 */
import { createContext, useContext, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, isRTL, sprintf } from '@wordpress/i18n';
import { arrowLeft, arrowRight } from '@wordpress/icons';
import { Badge, Card, Dialog, Icon, Link, Notice, Stack, VisuallyHidden } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { cardLabel } from '../components/PaymentMethodsList';
import { fmtDate } from '../format';
import type { AccountSummary } from '../types';
import type { ReactNode } from 'react';

const DismissibleContext = createContext< ( dismissible: boolean ) => void >( () => {} );
const StepShownContext = createContext< { current: boolean } >( { current: false } );

export function AccountDialogRoot( { open, onClose, children }: { open: boolean; onClose: () => void; children: ReactNode } ) {
	const [ dismissible, setDismissible ] = useState( true );
	const stepShown = useRef( false );
	useEffect( () => {
		if ( ! open ) {
			stepShown.current = false;
		}
	}, [ open ] );
	return (
		<StepShownContext.Provider value={ stepShown }>
			<DismissibleContext.Provider value={ setDismissible }>
				<Dialog.Root
					open={ open }
					disablePointerDismissal
					onOpenChange={ isOpen => {
						if ( ! isOpen && dismissible ) {
							onClose();
						}
					} }
				>
					{ children }
				</Dialog.Root>
			</DismissibleContext.Provider>
		</StepShownContext.Provider>
	);
}

export function AccountDialog( {
	title,
	step = '',
	dismissible = true,
	notices,
	footer,
	children,
}: {
	title: string;
	// Names the step on screen; a new value moves focus as a new dialog would.
	step?: string;
	dismissible?: boolean;
	// Notices announce only when they appear inside a list that is already mounted.
	notices?: ReactNode;
	footer: ReactNode;
	children?: ReactNode;
} ) {
	const setDismissible = useContext( DismissibleContext );
	useEffect( () => setDismissible( dismissible ), [ dismissible, setDismissible ] );
	const stepShown = useContext( StepShownContext );
	const titleRef = useRef< HTMLHeadingElement >( null );
	const contentRef = useRef< HTMLDivElement >( null );
	useEffect( () => {
		// The first step gets the dialog's own initial focus.
		if ( ! stepShown.current ) {
			stepShown.current = true;
			return;
		}
		const field = contentRef.current?.querySelector< HTMLElement >(
			'input:not([type="hidden"]):not(:disabled):not([aria-hidden="true"]):not([tabindex="-1"]), textarea:not(:disabled):not([aria-hidden="true"]):not([tabindex="-1"])'
		);
		( field || titleRef.current )?.focus();
	}, [ step, stepShown ] );
	return (
		<Dialog.Popup size="large" className="newspack-subscribers__account-dialog">
			<Dialog.Header>
				<Dialog.Title ref={ titleRef } tabIndex={ -1 }>
					{ title }
				</Dialog.Title>
				{ dismissible && <Dialog.CloseIconButton /> }
			</Dialog.Header>
			<Dialog.Content>
				<Stack ref={ contentRef } direction="column" gap="lg">
					<Notice.List className="newspack-subscribers__account-dialog-notices">{ notices }</Notice.List>
					{ children }
				</Stack>
			</Dialog.Content>
			<Dialog.Footer>{ footer }</Dialog.Footer>
		</Dialog.Popup>
	);
}

/**
 * The saved card an account pays with, named as the payment-methods list names it.
 *
 * @param account The account.
 * @return The card's label, or an empty string.
 */
export const accountCardLabel = ( account: AccountSummary ) => ( account.card ? cardLabel( account.card ) : '' );

/**
 * What is on an account, in one line: "Digital Monthly, 14 orders, Visa ending in 4242".
 *
 * @param account The account.
 * @return The line.
 */
export const accountContents = ( account: AccountSummary, { skipPlan = false } = {} ) => {
	// `plan` names only a subscription the account pays for, so a received gift or an ended subscription is counted instead.
	const subscriptions =
		! account.plan && account.subscriptions
			? // translators: %d: number of subscriptions.
			  sprintf( _n( '%d subscription', '%d subscriptions', account.subscriptions, 'newspack-plugin' ), account.subscriptions )
			: '';
	const parts = [
		skipPlan ? '' : account.plan || subscriptions,
		// translators: %d: number of orders.
		account.orders ? sprintf( _n( '%d order', '%d orders', account.orders, 'newspack-plugin' ), account.orders ) : '',
		accountCardLabel( account ),
	].filter( Boolean );
	if ( skipPlan ) {
		return parts.join( ', ' );
	}
	return parts.length ? parts.join( ', ' ) : __( 'No orders or subscriptions', 'newspack-plugin' );
};

/**
 * What is on an account, followed by when it registered.
 *
 * @param account The account.
 * @return The line.
 */
export const accountContentsWithDate = ( account: AccountSummary ) =>
	account.registered
		? sprintf(
				// translators: 1: what is on the account, e.g. "1 order", 2: the date it registered.
				__( '%1$s. Registered %2$s', 'newspack-plugin' ),
				accountContents( account ),
				fmtDate( account.registered )
		  )
		: accountContents( account );

/**
 * A reader's profile, as a link that opens in a new tab so the dialog and its decision stay put.
 */
function ProfileLink( { account }: { account: AccountSummary } ) {
	const href = `${ window.location.pathname }${ window.location.search }#/subscribers/${ account.id }`;
	return (
		<Link href={ href } openInNewTab>
			{ account.name || account.email }
		</Link>
	);
}

/**
 * One account in a fix dialog: what happens to it, who it is, and what is on it.
 *
 * `isCurrent` marks the account the profile is open on, which is named rather
 * than linked, since a link would open the same page.
 */
export function AccountCard( {
	label,
	badge,
	account,
	isCurrent = false,
	rows,
}: {
	label?: string;
	badge?: { text: string; intent: 'stable' | 'high' };
	account: AccountSummary;
	isCurrent?: boolean;
	rows: Array< { term: string; value: ReactNode } >;
} ) {
	return (
		<Card.Root className="newspack-subscribers__account-card">
			<Card.Content>
				<Stack direction="column" gap="sm">
					{ label && <span className="newspack-subscribers__account-card-label">{ label }</span> }
					{ badge && (
						<span>
							<Badge intent={ badge.intent }>{ badge.text }</Badge>
						</span>
					) }
					<strong className="newspack-subscribers__account-card-name">
						{ isCurrent ? (
							<>
								{ account.name || account.email }{ ' ' }
								<span className="newspack-subscribers__muted">{ __( '(this account)', 'newspack-plugin' ) }</span>
							</>
						) : (
							<ProfileLink account={ account } />
						) }
					</strong>
					<dl className="newspack-subscribers__account-card-rows">
						{ rows.map( row => (
							<div key={ row.term }>
								<dt>{ row.term }</dt>
								<dd>{ row.value }</dd>
							</div>
						) ) }
					</dl>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}

/**
 * Two accounts side by side, with an arrow pointing at the one that receives
 * what moves: the first for an email, the second for a subscription.
 */
export function AccountCompare( {
	first,
	second,
	receiver = 'first',
}: {
	first: ReactNode;
	second: ReactNode;
	receiver?: 'first' | 'second' | 'none';
} ) {
	const pointsLeft = 'first' === receiver ? ! isRTL() : isRTL();
	return (
		<div className="newspack-subscribers__account-compare">
			{ first }
			<span className="newspack-subscribers__account-compare-arrow" aria-hidden="true">
				{ 'none' !== receiver && <Icon icon={ pointsLeft ? arrowLeft : arrowRight } /> }
			</span>
			{ second }
		</div>
	);
}

/**
 * An email that changes, old above new.
 */
export function EmailChange( { from, to }: { from: string; to: string } ) {
	return (
		<>
			<del className="newspack-subscribers__email-old">
				<VisuallyHidden>{ __( 'Previous email:', 'newspack-plugin' ) } </VisuallyHidden>
				{ from }
			</del>
			<br />
			<ins className="newspack-subscribers__email-new">
				<VisuallyHidden>{ __( 'New email:', 'newspack-plugin' ) } </VisuallyHidden>
				{ to }
			</ins>
		</>
	);
}
