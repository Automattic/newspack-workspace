/**
 * Shared subscription-status helpers for the Subscribers wizard.
 */

/**
 * WordPress dependencies.
 */
import { __, _x } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import { statusBadgeIntent } from '../../../packages/components/src/status-badge';
import type { StatusName } from '../../../packages/components/src/status-indicator';
import type { BadgeIntent } from '../../../packages/components/src/types';

export const STATUS_LABELS: Record< string, string > = {
	active: __( 'Active', 'newspack-plugin' ),
	pending: __( 'Pending', 'newspack-plugin' ),
	'on-hold': __( 'On hold', 'newspack-plugin' ),
	cancelled: _x( 'Canceled', 'Subscription status', 'newspack-plugin' ),
};

export const STATUS_INDICATORS: Record< string, StatusName > = {
	active: 'active',
	pending: 'pending',
	// On hold is usually a payment needing attention, not a terminal state.
	'on-hold': 'attention',
	cancelled: 'cancelled',
};

// The badge colors for the headers and subscription cards, which take an intent
// rather than a component. Derived so they always match StatusBadge in the lists.
export const STATUS_BADGE_INTENT: Record< string, BadgeIntent > = Object.fromEntries(
	Object.entries( STATUS_INDICATORS ).map( ( [ status, name ] ) => [ status, statusBadgeIntent( name ) ] )
);

export const SUPPORT_LABELS: Record< string, string > = {
	active: __( 'Active', 'newspack-plugin' ),
	cancelled: _x( 'Canceled', 'Subscription status', 'newspack-plugin' ),
	lapsed: __( 'Lapsed', 'newspack-plugin' ),
	never: __( 'Never', 'newspack-plugin' ),
};

export const SUPPORT_INDICATORS: Record< string, StatusName > = { active: 'active', cancelled: 'cancelled', lapsed: 'attention', never: 'draft' };

// Active first, then on-hold, then pending, then cancelled.
export const STATUS_RANK: Record< string, number > = { active: 0, 'on-hold': 1, pending: 2, cancelled: 3 };

// Rank of a status, with anything outside the four sorting last instead of
// yielding NaN (which leaves the comparator's order implementation-defined).
// Mirrors the `?? 99` guard in Subscribers_Wizard::reduced_status().
export const statusRank = ( status?: string ): number => STATUS_RANK[ status as string ] ?? 99;

/**
 * Reduce a subscriber's many subscription statuses to the badge(s) we show.
 *
 * Distinct statuses, ordered active-first. A cancelled subscription is hidden
 * whenever the subscriber still has any live (non-cancelled) one, since a past
 * cancellation alongside an active or on-hold plan is just noise; cancelled
 * only shows when every subscription is cancelled. Falls back to the stored
 * status when there are none on file.
 *
 * SOURCE OF TRUTH — the "cancelled is dropped whenever a live status remains"
 * invariant is documented once, on the PHP side, in
 * Subscribers_Wizard::reduced_status(). It is re-encoded in three other places
 * that must stay in lockstep with it, each carrying a pointer back:
 * Subscribers_Filters::customer_ids_for_statuses() (the endpoint's status
 * filter), this function (the row's status badges), and `visiblePlanEntries`
 * in SubscriberList.jsx (the Subscription column, which leaves donations aside).
 * Change one, change all four, or the filter will contradict the badge it filters on.
 *
 * @param {string[]} statuses Per-subscription statuses (group and individual).
 * @param {string}   fallback Stored status to use when there are none.
 * @return {string[]} Ordered, distinct statuses to display.
 */
export const displayStatuses = ( statuses: Array< string | undefined | null >, fallback?: string ): string[] => {
	// filter( Boolean ) drops the blanks, leaving only real status strings.
	const present = ( statuses || [] ).filter( Boolean ) as string[];
	if ( ! present.length ) {
		return fallback ? [ fallback ] : [];
	}
	let distinct = [ ...new Set( present ) ];
	if ( distinct.some( s => s !== 'cancelled' ) ) {
		distinct = distinct.filter( s => s !== 'cancelled' );
	}
	return distinct.sort( ( a, b ) => statusRank( a ) - statusRank( b ) );
};
