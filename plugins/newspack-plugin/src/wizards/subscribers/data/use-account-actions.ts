/**
 * The person profile's account-fix calls: change a reader's email (deleting an
 * empty account that holds it), and move a subscription to another reader.
 *
 * They follow the wizard's write conventions (see data/use-group.js): errors
 * come back written for a publisher and are shown verbatim, and the caller
 * refetches the profile afterwards rather than trusting the request.
 */

/**
 * WordPress dependencies.
 */
import { useMemo } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies.
 */
import type { AccountActions, EmailCheck, PagedListResponse } from '../types';

const BASE = '/newspack/v1/wizard/newspack-subscribers';

// How many readers the move picker offers per search.
const SEARCH_LIMIT = 10;

/**
 * The account-fix calls, each returning a promise.
 *
 * @return The calls.
 */
export function useAccountActions(): AccountActions {
	return useMemo(
		() => ( {
			checkEmail: ( readerId: number, email: string ) =>
				apiFetch< EmailCheck >( { path: addQueryArgs( `${ BASE }/subscribers/${ readerId }/email-check`, { email } ) } ),
			changeEmail: ( readerId: number, email: string, replaceUserId = 0 ) =>
				apiFetch< { email: string; deletedUserId: number } >( {
					path: `${ BASE }/subscribers/${ readerId }/email`,
					method: 'POST',
					data: { email, replace_user_id: replaceUserId },
				} ),
			moveSubscription: ( subscriptionId: number, customerId: number, toUserId: number ) =>
				apiFetch( {
					path: `${ BASE }/subscriptions/${ subscriptionId }/move`,
					method: 'POST',
					data: { customer_id: customerId, to_user_id: toUserId },
				} ),
			searchReaders: ( search: string ) =>
				apiFetch< PagedListResponse< { id: number; name?: string; email?: string } > >( {
					path: addQueryArgs( `${ BASE }/subscribers`, { search, per_page: SEARCH_LIMIT, page: 1 } ),
				} ).then( response => response?.items || [] ),
		} ),
		[]
	);
}
