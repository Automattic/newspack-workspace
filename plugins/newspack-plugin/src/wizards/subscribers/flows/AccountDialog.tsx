/**
 * The dialog the account fixes share, and the account cards they compare.
 *
 * One `AccountDialogRoot` stays open while a fix runs, so moving from Change
 * email to Move subscription swaps the dialog's content in place instead of
 * closing one dialog and opening another. Each step renders an `AccountDialog`
 * and says whether it may be dismissed: a step that deletes an account must be
 * answered with one of its buttons.
 */

/**
 * WordPress dependencies.
 */
import { createContext, useContext, useEffect, useState } from '@wordpress/element';
import { __, _n, isRTL, sprintf } from '@wordpress/i18n';
import { arrowLeft, arrowRight } from '@wordpress/icons';
import { Badge, Card, Dialog, Icon, Link, Notice, Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { cardLabel } from '../components/PaymentMethodsList';
import { fmtDate } from '../format';
import type { AccountSummary, PaymentMethod } from '../types';
import type { ReactNode } from 'react';

const DismissibleContext = createContext< ( dismissible: boolean ) => void >( () => {} );

export function AccountDialogRoot( { open, onClose, children }: { open: boolean; onClose: () => void; children: ReactNode } ) {
	const [ dismissible, setDismissible ] = useState( true );
	return (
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
	);
}

export function AccountDialog( {
	title,
	size = 'small',
	dismissible = true,
	notices,
	footer,
	children,
}: {
	title: string;
	size?: 'small' | 'medium' | 'large';
	dismissible?: boolean;
	// Notices announce only when they appear inside a list that is already mounted.
	notices?: ReactNode;
	footer: ReactNode;
	children: ReactNode;
} ) {
	const setDismissible = useContext( DismissibleContext );
	useEffect( () => setDismissible( dismissible ), [ dismissible, setDismissible ] );
	return (
		<Dialog.Popup size={ size } className="newspack-subscribers__account-dialog">
			<Dialog.Header>
				<Dialog.Title>{ title }</Dialog.Title>
				{ dismissible && <Dialog.CloseIconButton /> }
			</Dialog.Header>
			<Dialog.Content>
				<Stack direction="column" gap="lg">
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
export const accountCardLabel = ( account: AccountSummary ) =>
	account.card ? cardLabel( { id: 0, brand: account.card.brand, last4: account.card.last4 } as PaymentMethod ) : '';

/**
 * What is on an account, in one line: "Digital Monthly, 14 orders, Visa ending in 4242".
 *
 * @param account The account.
 * @return The line.
 */
export const accountContents = ( account: AccountSummary, { skipPlan = false } = {} ) => {
	const parts = [
		skipPlan ? '' : account.plan,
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
			<del className="newspack-subscribers__email-old">{ from }</del>
			<br />
			<ins className="newspack-subscribers__email-new">{ to }</ins>
		</>
	);
}
