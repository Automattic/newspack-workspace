/**
 * Pure helpers for the Webhooks tab, kept out of the components so the
 * wording and the request shape can be tested without rendering a table.
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { isEmail } from '@wordpress/url';

/**
 * Internal dependencies
 */
import type { LogsView, WebhookLogItem, WebhookLogRetentionDays } from './constants';

// How long the log is kept when the server did not say.
const DEFAULT_RETENTION_DAYS = { success: 30, failed: 90 };

const getFilterValue = ( view: LogsView, field: string ): unknown => view.filters?.find( filter => filter.field === field )?.value;

const formatRetentionDuration = ( days: number ): string =>
	/* translators: %d: number of days in the window. */
	sprintf( _n( '%d day', '%d days', days, 'newspack-plugin' ), days );

/**
 * The REST args for a DataViews view. Undefined args are left out of the URL.
 *
 * @param view The DataViews view.
 * @return Args for the webhook-log route.
 */
export function buildWebhookLogQuery( view: LogsView ) {
	return {
		page: view.page,
		per_page: view.perPage,
		order: ( view.sort?.direction || 'desc' ).toUpperCase(),
		search: view.search || undefined,
		status: getFilterValue( view, 'status' ) || undefined,
		endpoint: getFilterValue( view, 'endpoint' ) || undefined,
	};
}

/**
 * A result named with what it is about: the reader when the row has one, and
 * otherwise the code that says why nothing was done.
 *
 * @param label The result.
 * @param item  A webhook log item.
 * @return "Stored · reader@example.com", or the label alone.
 */
const withSubject = ( label: string, item: WebhookLogItem ): string => {
	const subject = item.email || item.error_code;
	return subject ? `${ label } · ${ subject }` : label;
};

/**
 * What a request led to, in a line: the action and the reader, the size of a
 * batch, or how many times a rejection repeated.
 *
 * @param item A webhook log item.
 * @return The label for the Result column.
 */
export function getWebhookResultLabel( item: WebhookLogItem ): string {
	if ( item.status === 'rejected' ) {
		return item.repeat_count > 0
			? /* translators: %d: how many identical requests were rejected. */
			  sprintf( __( 'Rejected ×%d', 'newspack-plugin' ), item.repeat_count + 1 )
			: __( 'Rejected', 'newspack-plugin' );
	}

	if ( item.action === 'queue_pull' ) {
		const queued = sprintf(
			/* translators: %d: number of readers queued for a pull. */
			_n( '%d reader queued', '%d readers queued', item.readers_count, 'newspack-plugin' ),
			item.readers_count
		);
		return item.readers_unknown > 0
			? /* translators: 1: "3 readers queued". 2: number of entries that matched no reader. */
			  sprintf( __( '%1$s, %2$d unknown', 'newspack-plugin' ), queued, item.readers_unknown )
			: queued;
	}

	if ( item.action === 'store' ) {
		if ( item.status !== 'success' ) {
			return withSubject( __( 'Not stored', 'newspack-plugin' ), item );
		}
		return withSubject( item.reader_created ? __( 'Created reader', 'newspack-plugin' ) : __( 'Stored', 'newspack-plugin' ), item );
	}

	if ( item.action === 'pull' ) {
		if ( item.status === 'success' ) {
			return withSubject( __( 'Pulled', 'newspack-plugin' ), item );
		}
		// A queued pull names the reader: the code says why it waited, which
		// the details show.
		return item.status === 'queued'
			? `${ __( 'Pull queued', 'newspack-plugin' ) } · ${ item.email }`
			: withSubject( __( 'Not pulled', 'newspack-plugin' ), item );
	}

	return item.error_code || '—';
}

/**
 * What an empty table says: nothing arrived yet, nothing matches, or the
 * reader searched for has no request in the log.
 *
 * @param view          The DataViews view.
 * @param retentionDays How long rows are kept, as the server reported it.
 * @return The message.
 */
export function getWebhookEmptyMessage( view: LogsView, retentionDays?: WebhookLogRetentionDays ): string {
	if ( getFilterValue( view, 'status' ) || getFilterValue( view, 'endpoint' ) ) {
		return __( 'No requests match these filters.', 'newspack-plugin' );
	}
	// The server matches anything short of a full address on its start only,
	// and trims the search before telling the two apart.
	const search = ( view.search || '' ).trim();
	if ( search && ! isEmail( search ) ) {
		/* translators: %s: the text searched for. */
		return sprintf( __( 'No address in the log starts with “%s”.', 'newspack-plugin' ), search );
	}
	if ( search ) {
		return sprintf(
			/* translators: 1: how long a request is kept, e.g. "30 days". 2: how long a rejected or failed request is kept, e.g. "90 days". */
			__(
				'No requests recorded for this reader. Requests are kept for %1$s, and for %2$s when they were rejected or failed.',
				'newspack-plugin'
			),
			formatRetentionDuration( retentionDays?.success ?? DEFAULT_RETENTION_DAYS.success ),
			formatRetentionDuration( retentionDays?.failed ?? DEFAULT_RETENTION_DAYS.failed )
		);
	}
	return __( 'No requests received yet.', 'newspack-plugin' );
}
