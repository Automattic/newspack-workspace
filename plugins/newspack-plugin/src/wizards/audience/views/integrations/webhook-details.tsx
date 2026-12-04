/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { WEBHOOK_LOG_STATUS_MAP, formatTimestamp } from './constants';
import type { WebhookLogItem } from './constants';
import { getWebhookResultLabel } from './webhook-log-utils';

const ACTION_LABELS: Record< string, string > = {
	store: __( 'Store values from the request', 'newspack-plugin' ),
	pull: __( 'Pull the reader from the platform', 'newspack-plugin' ),
	queue_pull: __( 'Queue readers for a pull', 'newspack-plugin' ),
};

/**
 * The heading over the code and message. Only a rejected or failed request is
 * an error; on any other row they explain what happened, or warn about the
 * integration's handler.
 *
 * @param entry The webhook log entry.
 * @return The heading.
 */
const getNoteHeading = ( entry: WebhookLogItem ): string =>
	[ 'rejected', 'failed' ].includes( entry.status ) ? __( 'Error', 'newspack-plugin' ) : __( 'Note', 'newspack-plugin' );

/**
 * One webhook log entry: what was received, what it led to and which fields
 * it changed. The log keeps field keys only, so there is no request body or
 * value to show.
 *
 * @param props       Props.
 * @param props.entry The entry, as the list returned it.
 */
export const WebhookDetails = ( { entry }: { entry: WebhookLogItem } ) => {
	const status = WEBHOOK_LOG_STATUS_MAP[ entry.status ] || { label: entry.status, intent: 'none' as const };
	const hasNote = Boolean( entry.error_code || entry.error_message );
	const isBatch = entry.action === 'queue_pull';
	// Only a request about one reader that went through can have changed fields.
	const showsFields = [ 'store', 'pull' ].includes( entry.action ) && entry.status === 'success';

	return (
		<Stack direction="column" gap="xl">
			<div className="newspack-integration-log-details__header">
				<h3>{ getWebhookResultLabel( entry ) }</h3>
				<Badge intent={ status.intent }>{ status.label }</Badge>
			</div>

			<dl className="newspack-integration-log-details__meta">
				<dt>{ __( 'Endpoint', 'newspack-plugin' ) }</dt>
				<dd>
					<code>{ entry.endpoint }</code>
				</dd>

				<dt>{ __( 'Method', 'newspack-plugin' ) }</dt>
				<dd>{ entry.method }</dd>

				<dt>{ __( 'Response code', 'newspack-plugin' ) }</dt>
				<dd>{ entry.http_status }</dd>

				<dt>{ __( 'Duration', 'newspack-plugin' ) }</dt>
				<dd>
					{ sprintf(
						/* translators: %d: how long the request took, in milliseconds. */
						__( '%d ms', 'newspack-plugin' ),
						entry.duration_ms
					) }
				</dd>

				{ entry.action && (
					<>
						<dt>{ __( 'Action', 'newspack-plugin' ) }</dt>
						<dd>{ ACTION_LABELS[ entry.action ] || entry.action }</dd>
					</>
				) }

				{ entry.email && (
					<>
						<dt>{ __( 'Reader', 'newspack-plugin' ) }</dt>
						<dd>{ entry.email }</dd>
					</>
				) }

				{ entry.reader_created > 0 && (
					<>
						<dt>{ __( 'New reader', 'newspack-plugin' ) }</dt>
						<dd>{ __( 'This request created the reader account.', 'newspack-plugin' ) }</dd>
					</>
				) }

				{ isBatch && (
					<>
						<dt>{ __( 'Readers queued', 'newspack-plugin' ) }</dt>
						<dd>{ entry.readers_count }</dd>
						<dt>{ __( 'Not matched', 'newspack-plugin' ) }</dt>
						<dd>{ entry.readers_unknown }</dd>
					</>
				) }

				<dt>{ entry.repeat_count > 0 ? __( 'First received', 'newspack-plugin' ) : __( 'Received', 'newspack-plugin' ) }</dt>
				<dd>{ formatTimestamp( entry.created_at ) }</dd>

				{ entry.repeat_count > 0 && (
					<>
						<dt>{ __( 'Last received', 'newspack-plugin' ) }</dt>
						<dd>{ formatTimestamp( entry.updated_at ) }</dd>
						<dt>{ __( 'Repeats', 'newspack-plugin' ) }</dt>
						<dd>
							{ sprintf(
								/* translators: %d: how many identical requests this row stands for. */
								_n( 'Received %d time', 'Received %d times', entry.repeat_count + 1, 'newspack-plugin' ),
								entry.repeat_count + 1
							) }
						</dd>
					</>
				) }
			</dl>

			{ hasNote && (
				<section className="newspack-integration-log-details__section">
					<h4>{ getNoteHeading( entry ) }</h4>
					<dl className="newspack-integration-log-details__meta">
						{ entry.error_code && (
							<>
								<dt>{ __( 'Code', 'newspack-plugin' ) }</dt>
								<dd>
									<code>{ entry.error_code }</code>
								</dd>
							</>
						) }
						{ entry.error_message && (
							<>
								<dt>{ __( 'Message', 'newspack-plugin' ) }</dt>
								<dd>{ entry.error_message }</dd>
							</>
						) }
					</dl>
				</section>
			) }

			{ ( showsFields || entry.fields.length > 0 ) && (
				<section className="newspack-integration-log-details__section">
					<h4>{ __( 'Fields changed', 'newspack-plugin' ) }</h4>
					{ entry.fields.length === 0 ? (
						<p>{ __( 'No stored value changed.', 'newspack-plugin' ) }</p>
					) : (
						<>
							<ul className="newspack-integration-log-details__field-keys">
								{ entry.fields.map( field => (
									<li key={ field }>
										<code>{ field }</code>
									</li>
								) ) }
							</ul>
							<p className="newspack-integration-logs__status-note">
								{ __( 'Field values are not kept in the log.', 'newspack-plugin' ) }
							</p>
						</>
					) }
				</section>
			) }
		</Stack>
	);
};
