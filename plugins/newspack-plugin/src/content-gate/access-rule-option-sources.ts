/**
 * The options of access rules whose choices are too many to print into the page — products,
 * institutions — shared by the Audience wizard's gate editor and the block editor's
 * visibility panel.
 *
 * A picker never holds such a rule's whole list. It asks the options route two things:
 * which options match what the publisher typed, one page at a time, and what the values a
 * rule already stores are called. Both answers are kept here for the life of the page, so
 * the many readers of one rule — a picker per active rule, a summary card per gate, the
 * block inspector remounting on every block selection — share one request per question,
 * and the values asked about in one tick go out together.
 * A write to the things a rule lists drops its answers through
 * `invalidateAccessRuleOptions()`.
 */

/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies.
 */
import type { AccessRuleOption } from './access-rule-options';

type OptionValue = string | number;

type OptionsResponse = { options: AccessRuleOption[]; has_more: boolean };

/**
 * One page of the options matching a search, and whether the search matched more.
 */
export type AccessRuleOptionSearch = { options: AccessRuleOption[]; hasMore: boolean };

/**
 * Slug of the institution access rule, whose options are the site's published
 * institutions. Exported so the views that write them can invalidate what was fetched.
 */
export const INSTITUTION_RULE_SLUG = 'institution';

/**
 * How many suggestions a search returns. The suggestion list is not virtualised, so this
 * is also how many nodes it renders at most.
 */
export const OPTIONS_PER_PAGE = 20;

/**
 * How many stored values one request names. Matches the route's `maxItems`; a rule holding
 * more is named over several requests.
 */
const VALUES_PER_REQUEST = 100;

/**
 * What the page knows about one rule's options.
 *
 * `named` holds every option an answer carried, keyed by value, and `null` for a stored
 * value the route could not name. The difference between `null` and absent is the
 * difference between "not listed" and "not asked yet", and only the first may be shown
 * to a publisher as such: that wording reads as a value that may be safe to remove.
 */
type RuleOptions = {
	named: Map< string, AccessRuleOption | null >;
	naming: Map< string, Promise< void > >;
	searches: Map< string, Promise< AccessRuleOptionSearch > >;
	// The values waiting for the end of the tick, and the requests they will go out in.
	queued: Set< string >;
	sending?: Promise< Map< string, Promise< void > > >;
};

const rules = new Map< string, RuleOptions >();

const listeners = new Set< () => void >();

function getRuleOptions( slug: string ): RuleOptions {
	let rule = rules.get( slug );
	if ( ! rule ) {
		rule = { named: new Map(), naming: new Map(), searches: new Map(), queued: new Set() };
		rules.set( slug, rule );
	}
	return rule;
}

const getPath = ( slug: string, query: Record< string, unknown > ) =>
	addQueryArgs( `/newspack/v1/content-gate/access-rule-options/${ encodeURIComponent( slug ) }`, query );

/**
 * Drops everything fetched for a rule, so its readers ask again.
 *
 * The Audience wizard creates, edits and deletes institutions without a page load, so
 * its institution views call this after a write to keep the pickers and summaries naming
 * what the site now has.
 *
 * @param slug The rule slug.
 */
export function invalidateAccessRuleOptions( slug: string ): void {
	rules.delete( slug );
	listeners.forEach( listener => listener() );
}

/**
 * Calls a listener whenever a rule's fetched options are dropped.
 *
 * @param listener The listener.
 *
 * @return A function that removes the listener.
 */
export function onAccessRuleOptionsInvalidated( listener: () => void ): () => void {
	listeners.add( listener );
	return () => {
		listeners.delete( listener );
	};
}

/**
 * Whether a rule's values are picked from a list rather than typed as free text.
 *
 * Asked of the rule, not of the list it currently holds. A list is legitimately empty for
 * a moment — every institution deleted, a shop with no subscription products yet — and a
 * picker that read that as "this rule has no options" would drop to the free-text
 * control, which writes a string over the IDs the rule still stores.
 *
 * `declaresOptions` is the rule's own answer, from `Access_Rules::register_rule()`, and it
 * settles the question either way: it is drawn from the rule's value type rather than from
 * whatever its options callback returned on this page load. `register_rule()` is a public
 * extension point and its `has_options` may be declared `false` alongside an options list,
 * so an explicit `false` decides too — otherwise this picker would render tokens for a rule
 * whose save `sanitize_access_rule()` then refuses. Only where the caller has no registry
 * entry to read does the list stand in for it.
 *
 * @param localisedOptions The rule's options as localised with the page.
 * @param declaresOptions  The rule's registered `has_options`, where the caller has it.
 *
 * @return Whether the rule is backed by an option list.
 */
export function isOptionBackedAccessRule( localisedOptions: AccessRuleOption[], declaresOptions?: boolean ): boolean {
	return declaresOptions ?? localisedOptions.length > 0;
}

/**
 * Asks for one page of the options matching what a publisher typed. An empty search
 * returns the first page of everything the rule offers.
 *
 * A failed request is dropped, so the next reader asks again.
 *
 * @param slug   The rule slug.
 * @param search The text typed.
 *
 * @return The matching options.
 */
export function searchAccessRuleOptions( slug: string, search: string ): Promise< AccessRuleOptionSearch > {
	const rule = getRuleOptions( slug );
	const term = search.trim();
	const existing = rule.searches.get( term );
	if ( existing ) {
		return existing;
	}
	const request: Promise< AccessRuleOptionSearch > = apiFetch< OptionsResponse >( {
		path: getPath( slug, { search: term, per_page: OPTIONS_PER_PAGE } ),
	} ).then(
		response => {
			// What a search offers can be picked, and a picked option has to be named
			// the moment it becomes a token.
			response.options.forEach( option => rule.named.set( String( option.value ), option ) );
			return { options: response.options, hasMore: response.has_more };
		},
		error => {
			rule.searches.delete( term );
			throw error;
		}
	);
	rule.searches.set( term, request );
	return request;
}

/**
 * Sends the values queued for a rule, a hundred to a request.
 *
 * @param slug The rule slug.
 * @param rule What the page knows about the rule.
 *
 * @return The request each value went out in.
 */
function sendQueuedValues( slug: string, rule: RuleOptions ): Map< string, Promise< void > > {
	const keys = [ ...rule.queued ];
	rule.queued.clear();
	rule.sending = undefined;
	const requests = new Map< string, Promise< void > >();
	for ( let start = 0; start < keys.length; start += VALUES_PER_REQUEST ) {
		const batch = keys.slice( start, start + VALUES_PER_REQUEST );
		const request = apiFetch< OptionsResponse >( { path: getPath( slug, { include: batch } ) } ).then( response => {
			const answered = new Map( response.options.map( option => [ String( option.value ), option ] ) );
			batch.forEach( key => rule.named.set( key, answered.get( key ) ?? null ) );
		} );
		batch.forEach( key => requests.set( key, request ) );
	}
	return requests;
}

/**
 * Asks what the values a rule stores are called, skipping the ones already asked about.
 *
 * The values every reader asks about in one tick go out together: a page of gate cards
 * mounts in one commit, and each card asks about its own gate.
 *
 * Resolves once every value has an answer: its option, or none, which is a value the rule
 * cannot name. Rejects once every request has settled if one failed, and that request's
 * values are asked about again by the next reader.
 *
 * @param slug   The rule slug.
 * @param values The stored values.
 */
export function nameAccessRuleValues( slug: string, values: readonly OptionValue[] ): Promise< void > {
	const rule = getRuleOptions( slug );
	const keys = [ ...new Set( values.map( String ) ) ];
	const unasked = keys.filter( key => ! rule.named.has( key ) && ! rule.naming.has( key ) );
	if ( unasked.length ) {
		unasked.forEach( key => rule.queued.add( key ) );
		rule.sending = rule.sending ?? Promise.resolve().then( () => sendQueuedValues( slug, rule ) );
		const sending = rule.sending;
		unasked.forEach( key =>
			rule.naming.set(
				key,
				sending.then( requests => requests.get( key ) ).finally( () => rule.naming.delete( key ) )
			)
		);
	}
	return Promise.allSettled( keys.map( key => rule.naming.get( key ) ) ).then( results => {
		const failure = results.find( ( result ): result is PromiseRejectedResult => 'rejected' === result.status );
		if ( failure ) {
			throw failure.reason;
		}
	} );
}

/**
 * What is known about a stored value: its option, `null` for a value the rule cannot name,
 * or `undefined` while nobody has an answer yet.
 *
 * @param slug  The rule slug.
 * @param value The stored value.
 */
export function getNamedAccessRuleOption( slug: string, value: OptionValue ): AccessRuleOption | null | undefined {
	return rules.get( slug )?.named.get( String( value ) );
}
