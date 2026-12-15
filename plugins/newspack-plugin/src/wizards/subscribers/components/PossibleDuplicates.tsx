/**
 * The accounts an empty account most likely duplicates, each with a way to
 * merge the empty account into it. Readers who subscribed with one email and
 * signed in with another end up with an account like this, and their request to
 * support usually names its email.
 */

/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useInstanceId } from '@wordpress/compose';
import { Button, Card, Link, Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import type { LikelyAccount } from '../types';

export default function PossibleDuplicates( {
	accounts,
	canMerge,
	refusalReason,
	refusal,
	onMerge,
}: {
	accounts: LikelyAccount[];
	canMerge: boolean;
	refusalReason?: 'permission' | 'unavailable';
	// The server's explanation, shown when merging isn't available to anyone here.
	refusal?: string;
	onMerge: ( account: LikelyAccount ) => void;
} ) {
	const noteId = useInstanceId( PossibleDuplicates, 'newspack-subscribers-merge-note' );
	const reasons: Record< LikelyAccount[ 'reason' ], string > = {
		'billing-email': __( 'Same billing email', 'newspack-plugin' ),
		name: __( 'Same name', 'newspack-plugin' ),
		'email-prefix': __( 'Similar email', 'newspack-plugin' ),
	};
	return (
		<Stack direction="column" gap="sm">
			<Card.Root className="newspack-subscribers__duplicates-card">
				<Card.Content>
					<ul className="newspack-subscribers__duplicates">
						{ accounts.map( account => {
							const name = account.name || account.email;
							return (
								<li key={ account.id }>
									<Stack direction="row" align="center" justify="space-between" gap="lg">
										<div className="newspack-subscribers__duplicate-text">
											<strong>
												<Link href={ `#/subscribers/${ account.id }` }>{ name }</Link>
											</strong>
											<div className="newspack-subscribers__muted">{ account.email }</div>
											<div className="newspack-subscribers__muted">
												{ [ account.plan, reasons[ account.reason ] ].filter( Boolean ).join( ' · ' ) }
											</div>
										</div>
										<Button
											variant="outline"
											size="compact"
											disabled={ ! canMerge }
											focusableWhenDisabled
											aria-describedby={ canMerge ? undefined : noteId }
											onClick={ () => onMerge( account ) }
											// translators: %s: the name of the account this one merges into.
											aria-label={ sprintf( __( 'Merge Accounts: %s', 'newspack-plugin' ), name ) }
										>
											{ __( 'Merge Accounts…', 'newspack-plugin' ) }
										</Button>
									</Stack>
								</li>
							);
						} ) }
					</ul>
				</Card.Content>
			</Card.Root>
			{ ! canMerge && (
				<p id={ noteId } className="newspack-subscribers__muted newspack-subscribers__modal-text">
					{ 'unavailable' === refusalReason && refusal
						? refusal
						: __( 'Ask an administrator to merge these accounts.', 'newspack-plugin' ) }
				</p>
			) }
		</Stack>
	);
}
