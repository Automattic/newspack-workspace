/**
 * Another reader's account, as the account-fix dialogs show it: who it is, and
 * whether anything is on it. The admin decides from this whether the account is
 * the stray one a sign-in created, so it states what is on the account plainly.
 */

/**
 * WordPress dependencies.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { VisuallyHidden } from '@wordpress/components';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { Button } from '../../../../packages/components/src';
import { fmtDate } from '../format';
import type { AccountSummary } from '../types';

/**
 * What is on the account, in one line.
 *
 * @param account               The account.
 * @param account.orders        Its order count.
 * @param account.subscriptions Its subscription count.
 * @param account.cards         Its saved-card count.
 * @return The line.
 */
const contentsLine = ( { orders, subscriptions, cards }: AccountSummary ) =>
	[
		// translators: %d: number of orders.
		orders ? sprintf( _n( '%d order', '%d orders', orders, 'newspack-plugin' ), orders ) : '',
		// translators: %d: number of subscriptions.
		subscriptions ? sprintf( _n( '%d subscription', '%d subscriptions', subscriptions, 'newspack-plugin' ), subscriptions ) : '',
		// translators: %d: number of saved cards.
		cards ? sprintf( _n( '%d saved card', '%d saved cards', cards, 'newspack-plugin' ), cards ) : '',
	]
		.filter( Boolean )
		.join( ' · ' ) || __( 'Has access or history that this screen does not list', 'newspack-plugin' );

export default function AccountSummaryCard( { account, isEmpty }: { account: AccountSummary; isEmpty: boolean } ) {
	// The profile opens in a new tab, so the dialog and its decision stay put.
	const profileHref = `${ window.location.pathname }${ window.location.search }#/subscribers/${ account.id }`;
	return (
		<Stack align="center" justify="space-between" gap="lg" className="newspack-subscribers__account-summary">
			<div>
				<strong>{ account.name || account.email }</strong>
				<div className="newspack-subscribers__muted">
					{ [
						account.email,
						account.registered
							? // translators: %s: a date.
							  sprintf( __( 'Registered %s', 'newspack-plugin' ), fmtDate( account.registered ) )
							: '',
					]
						.filter( Boolean )
						.join( ' · ' ) }
				</div>
				<div className="newspack-subscribers__muted">
					{ isEmpty ? __( 'No orders, subscriptions or saved cards', 'newspack-plugin' ) : contentsLine( account ) }
				</div>
			</div>
			<Button variant="link" href={ profileHref } target="_blank" rel="noopener noreferrer">
				{ __( 'View profile', 'newspack-plugin' ) }
				<VisuallyHidden>
					{
						/* translators: accessibility text for a link that opens in a new tab. */
						__( '(opens in a new tab)', 'newspack-plugin' )
					}
				</VisuallyHidden>
			</Button>
		</Stack>
	);
}
