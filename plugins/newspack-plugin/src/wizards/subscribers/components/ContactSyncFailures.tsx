/**
 * The services that kept a reader's old email after Change email, each with the
 * reason and what happens next. The email change itself went through.
 *
 * These stay until dismissed or until the profile screen closes, because some ask
 * for a change in another service and the snackbar goes away by itself.
 * The profile reloads as they appear, so a Notice.List would treat them as
 * initial content and stay silent: the snackbar announces them instead, with
 * describeFailures().
 */

/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Notice, Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import type { ContactSyncFailure } from '../types';

const describe = ( { service, reason, willRetry }: ContactSyncFailure ) => {
	let nextStep: string = __( 'Update the contact in your newsletter service.', 'newspack-plugin' );
	if ( willRetry ) {
		nextStep = __( 'Newspack will try again automatically.', 'newspack-plugin' );
	} else if ( service ) {
		// translators: %s: a service that receives contacts, like Mailchimp.
		nextStep = sprintf( __( 'Update the contact in %s.', 'newspack-plugin' ), service );
	}
	return {
		title: service
			? // translators: %s: a service that receives contacts, like Mailchimp.
			  sprintf( __( 'Contact not updated in %s', 'newspack-plugin' ), service )
			: __( 'Newsletter contact not updated', 'newspack-plugin' ),
		// translators: %s: the error the service reported.
		reason: reason ? sprintf( __( 'Reason: %s', 'newspack-plugin' ), reason ) : '',
		nextStep,
	};
};

/**
 * The failures as one string, for a screen reader.
 *
 * @param failures The failures.
 *
 * @return The text.
 */
export const describeFailures = ( failures: ContactSyncFailure[] ): string =>
	failures
		.map( describe )
		.map( ( { title, reason, nextStep } ) =>
			[ title, reason, nextStep ]
				.filter( Boolean )
				// A service's own text can lack the full stop that separates it from the next step.
				.map( sentence => ( /[.!?]$/.test( sentence ) ? sentence : `${ sentence }.` ) )
				.join( ' ' )
		)
		.join( ' ' );

export default function ContactSyncFailures( {
	failures,
	onDismiss,
}: {
	failures: ContactSyncFailure[];
	onDismiss: ( failure: ContactSyncFailure ) => void;
} ) {
	return (
		<Stack direction="column" gap="sm" className="newspack-subscribers__profile-notice">
			{ failures.map( ( failure, index ) => {
				const { title, reason, nextStep } = describe( failure );
				return (
					<Notice.Root key={ `${ failure.service }-${ index }` } intent="warning">
						<Notice.Title>{ title }</Notice.Title>
						{ reason && <Notice.Description>{ reason }</Notice.Description> }
						<Notice.Description>{ nextStep }</Notice.Description>
						<Notice.CloseIconButton
							// translators: %s: the title of the warning to dismiss.
							label={ sprintf( __( 'Dismiss: %s', 'newspack-plugin' ), title ) }
							onClick={ () => onDismiss( failure ) }
						/>
					</Notice.Root>
				);
			} ) }
		</Stack>
	);
}
