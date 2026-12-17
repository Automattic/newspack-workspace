/**
 * The accounts an empty account most likely duplicates, as a notice in the
 * profile header, each with a way to merge the empty account into it. Readers
 * who subscribed with one email and signed in with another end up with an
 * account like this, and their request to support usually names its email.
 *
 * The notice is standing state rather than the result of an action, so it sits
 * outside any Notice.List and is not announced when the profile loads.
 */

/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/ui';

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
	const reasons: Record< LikelyAccount[ 'reason' ], string > = {
		'billing-email': __( 'Same billing email', 'newspack-plugin' ),
		name: __( 'Same name', 'newspack-plugin' ),
		'email-prefix': __( 'Similar email', 'newspack-plugin' ),
	};
	return (
		<Notice.Root intent="info" className="newspack-subscribers__duplicates-notice">
			<Notice.Title>{ __( 'This reader may have another account', 'newspack-plugin' ) }</Notice.Title>
			<Notice.Description>
				{ __( 'A reader who subscribed with another email may have created this one by signing in.', 'newspack-plugin' ) }
			</Notice.Description>
			<ul className="newspack-subscribers__duplicates">
				{ accounts.map( account => {
					const name = account.name || account.email;
					return (
						<li key={ account.id } className="newspack-subscribers__duplicate">
							<div className="newspack-subscribers__duplicate-text">
								<div>
									<Notice.ActionLink className="newspack-subscribers__duplicate-name" href={ `#/subscribers/${ account.id }` }>
										{ name }
									</Notice.ActionLink>
								</div>
								<div>{ account.email }</div>
								<div>{ [ account.plan, reasons[ account.reason ] ].filter( Boolean ).join( ' · ' ) }</div>
							</div>
							{ canMerge && (
								<Notice.ActionButton
									variant="outline"
									onClick={ () => onMerge( account ) }
									// translators: %s: the name of the account this one merges into.
									aria-label={ sprintf( __( 'Merge Accounts: %s', 'newspack-plugin' ), name ) }
								>
									{ __( 'Merge Accounts…', 'newspack-plugin' ) }
								</Notice.ActionButton>
							) }
						</li>
					);
				} ) }
			</ul>
			{ ! canMerge && (
				<Notice.Description className="newspack-subscribers__duplicates-note">
					{ 'unavailable' === refusalReason && refusal
						? refusal
						: __( 'Ask an administrator to merge these accounts.', 'newspack-plugin' ) }
				</Notice.Description>
			) }
		</Notice.Root>
	);
}
