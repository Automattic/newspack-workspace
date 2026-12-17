/**
 * Click-through targets shared by the subscriber and group lists.
 *
 * The rule both tabs follow: a row's own name goes to that row — the person on
 * the subscriber list, the group on the group list — and a plan name goes to that
 * plan. Row names are the DataViews title cell, so their target is the list's
 * `onClickItem`; plan names are ordinary cells and carry their own link.
 */

/**
 * External dependencies.
 */
import type { ReactNode } from 'react';

/**
 * Link a plan, subscription or donation to its admin edit screen, named by `label` if given.
 *
 * Renders the name unlinked when the endpoint couldn't resolve an edit URL —
 * which in practice means WooCommerce is absent, since WC_Order's
 * get_edit_order_url() performs no capability check of its own — so the column
 * never shows a dead link. Likewise when the name itself is empty (a
 * subscription whose product has since been deleted), which would otherwise
 * leave an invisible link with no accessible name.
 *
 * The click is stopped from bubbling: both lists delegate row clicks to the
 * row's own target, and a plan name must not resolve to two destinations at once.
 *
 * Keydown needs no equivalent guard, but only because of where this is used:
 * always an ordinary cell, never the DataViews title cell. That cell's
 * ItemClickWrapper fires its onClickItem on Enter/Space without checking that
 * the key originated on the wrapper itself, so a link nested there would
 * navigate to the row's target as well as its own. Keep it out of title cells —
 * see the name field in GroupList.
 */
export const SubscriptionLink = ( { href, label, children }: { href?: string; label?: string; children?: ReactNode } ) => {
	if ( ! href || ! children ) {
		return children;
	}
	return (
		<a href={ href } aria-label={ label } onClick={ event => event.stopPropagation() }>
			{ children }
		</a>
	);
};

/**
 * Where a group's name goes: the in-wizard group detail screen.
 *
 * The single switch every group affordance in the wizard follows. `/groups/:id`
 * is registered in the wizard's sections, so a group with an id resolves to the
 * detail screen; one without has nothing to open and renders unlinked.
 *
 * @param group A group entry carrying `id`.
 * @return The href, or '' when there is nothing to open.
 */
export const groupDetailHref = ( group?: { id?: number | string } | null ): string => ( group?.id ? `#/groups/${ group.id }` : '' );

/**
 * Whether a value is a safe in-wizard hash route (`#/…`).
 *
 * Guards the person profile's `?from=` origin, which is read straight from the
 * URL and placed into anchor `href`s (the back chevron, the breadcrumb, the
 * not-found button). Without this an attacker-supplied `from=javascript:…` would
 * render a live `javascript:` URL in an authenticated `manage_options` origin,
 * and `from=https://evil.example` would be a silent off-site redirect. Only a
 * value beginning `#/` — the wizard's own HashRouter paths — is accepted, and a
 * protocol-relative `#//host` (which a browser can treat as off-site) is rejected
 * by requiring a non-slash immediately after `#/`.
 *
 * @param value The candidate hash path.
 * @return Whether it is an internal wizard route.
 */
export const isInternalHashPath = ( value: unknown ): value is string => typeof value === 'string' && /^#\/(?!\/)/.test( value );
