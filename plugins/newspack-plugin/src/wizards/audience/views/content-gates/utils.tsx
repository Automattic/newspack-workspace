/**
 * WordPress dependencies.
 */
import { decodeEntities } from '@wordpress/html-entities';
import { __, _x, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies.
 */
import { PUBLISHED_AGE_RULE, normalizePublishedAgeValue } from '../../../../content-gate/utils/published-age';

/**
 * Get edit gate layout URL.
 */
export function getEditGateLayoutUrl( gateId: number, gateMode: string ) {
	const audienceGates = window.newspackAudienceContentGates;

	if ( ! audienceGates || typeof audienceGates.edit_gate_layout_url !== 'string' || ! audienceGates.edit_gate_layout_url ) {
		// Fallback to avoid runtime errors if the global config is not available.
		// eslint-disable-next-line no-console
		console.error( 'newspackAudienceContentGates.edit_gate_layout_url is not defined on window.' );
		return '';
	}

	let url = audienceGates.edit_gate_layout_url;
	if ( gateId ) {
		url = addQueryArgs( url, { gate_id: gateId } );
	}
	if ( gateMode ) {
		url = addQueryArgs( url, { gate_mode: gateMode } );
	}
	return url;
}

/**
 * Resolve the free-view allowance one audience path grants.
 *
 * The count lives on the site meter unless the path opts out, so a stale count
 * left on the gate must not be read while it is sharing.
 *
 * @param metering  The path's metering settings.
 * @param siteCount The site meter count governing this path.
 */
export const getMeteringCount = ( metering?: Metering, siteCount?: number ) => {
	if ( ! metering ) {
		return 0;
	}
	if ( metering.scope === 'gate' ) {
		return Number( metering.count ) || 0;
	}
	// No allowance rather than a guessed one: the summaries print this number and the
	// metered/not-metered helpers read it, so a default states an allowance nobody grants.
	return Number( siteCount ?? 0 ) || 0;
};

/**
 * The access path that meters an audience on a gate.
 *
 * Signed-out readers fall through to the paywall when there is no registration wall.
 *
 * @param gate     The gate.
 * @param audience The audience.
 */
const getAudiencePath = ( gate: Gate, audience: MeterAudience ): Registration | CustomAccess | undefined =>
	audience === 'anonymous' && gate.registration?.active ? gate.registration : gate.custom_access;

/**
 * Whether a gate meters an audience, i.e. it grants them at least one free view.
 *
 * Metering switched on with 0 free views gates every reader on their first view, so
 * the countdown banner has nothing to count. This mirrors
 * `Newspack\Metering::offers_metering()` on the PHP side: a section only meters while it
 * is active, has metering on, and allows a positive number of views.
 *
 * @param gate      The gate.
 * @param audience  The audience.
 * @param siteMeter The site meter, once the wizard has loaded it.
 */
export const isGateMetered = ( gate: Gate, audience: MeterAudience, siteMeter?: SiteMeterConfig ) => {
	const path = getAudiencePath( gate, audience );
	return Boolean( path?.active && path.metering?.enabled && getMeteringCount( path.metering, siteMeter?.[ `${ audience }_count` ] ) > 0 );
};

/**
 * Whether a gate switches metering on, whether or not it grants any free views.
 *
 * Unlike `isGateMetered()`, a 0/0 allowance still counts, so the Metering form stays
 * reachable to raise it again.
 *
 * @param gate The gate.
 */
export const switchesMeteringOn = ( gate: Gate ) =>
	[ gate.registration, gate.custom_access ].some( section => Boolean( section?.active && section.metering?.enabled ) );

/**
 * Whether a gate keeps its own allowance for an audience.
 *
 * @param gate     The gate.
 * @param audience The audience.
 */
export const hasOwnMeter = ( gate: Gate, audience: MeterAudience ) => {
	const path = getAudiencePath( gate, audience );
	return Boolean( path?.active && path.metering?.enabled && path.metering.scope === 'gate' );
};

/**
 * Whether a gate draws on an audience's shared allowance, whatever that allowance is.
 *
 * Deliberately blind to the count: the Metering page needs this to warn that an
 * allowance of 0 gates readers immediately, and at 0 `isGateMetered()` is false.
 *
 * @param gate     The gate.
 * @param audience The audience.
 */
export const sharesTheSiteMeter = ( gate: Gate, audience: MeterAudience ) => {
	const path = getAudiencePath( gate, audience );
	return Boolean( path?.active && path.metering?.enabled && path.metering.scope !== 'gate' );
};

// The two verdicts a rule's stored value can carry are shared with the block
// editor's visibility panel, which renders the same rules from the same registry.
export {
	getAccessRuleValueNotice,
	getFreeTextAccessRuleHelp,
	getUntrustedAccessRuleNotice,
	isAccessRulePickerInert,
	isDenyingEmptyAccessRuleValue,
	isMalformedAccessRuleValue,
	isUnconfiguredAccessRuleValue,
	isUnconstrainedAccessRuleValue,
} from '../../../../content-gate/utils/access-rule-value';

export const getGateStatus = ( status: GateStatus ) => {
	return status === 'publish' ? __( 'Active', 'newspack-plugin' ) : __( 'Inactive', 'newspack-plugin' );
};

// An inactive gate is an unpublished draft post, not a settled "off" state.
export const getGateStatusBadgeIntent = ( status: GateStatus ): 'stable' | 'draft' => {
	return status === 'publish' ? 'stable' : 'draft';
};

/**
 * Whether a gate asks for paid access: custom access on, with at least one rule.
 * Custom access with no rules restricts nobody.
 *
 * @param gate The gate.
 */
const requiresPaidAccess = ( gate: Gate ) =>
	Boolean( gate.custom_access?.active ) && ( gate.custom_access?.access_rules ?? [] ).some( group => group.length > 0 );

/**
 * A content rule's values as strings, so term IDs stored as numbers and as strings compare equal.
 * A single value counts as a one-item list, as the server treats taxonomy rules.
 *
 * @param rule The content rule.
 */
const getRuleValues = ( rule: GateContentRule ): string[] => {
	const value: unknown = rule.value;
	if ( value === undefined || value === null ) {
		return [];
	}
	return ( Array.isArray( value ) ? value : [ value ] ).map( String );
};

/**
 * A taxonomy rule with the child terms of the terms it names added to its values, which is how
 * the server reads it: a rule on a parent term matches, or excludes, posts filed under its
 * children. The child terms come from the server with the gate. Other rules are returned as they are.
 *
 * @param rule The content rule.
 * @param gate The gate the rule belongs to.
 */
const withChildTerms = ( rule: GateContentRule, gate: Gate ): GateContentRule => {
	const childTerms = gate.priority_hints?.term_descendants?.[ rule.slug ];
	if ( ! childTerms ) {
		return rule;
	}
	const values = getRuleValues( rule );
	return { ...rule, value: [ ...new Set( [ ...values, ...values.flatMap( value => ( childTerms[ value ] ?? [] ).map( String ) ) ] ) ] };
};

type ContentScope = {
	// Ways into the gate by rule. A post meeting every rule in any one clause is covered.
	clauses: GateContentRule[][];
	// Posts listed by ID, covered whatever the other rules say.
	specificPosts: string[];
	exclusions: GateContentRule[];
};

/**
 * Summarize which content a gate can match, following Content_Restriction_Control::get_post_gates().
 *
 * @param gate The gate.
 */
const getContentScope = ( gate: Gate ): ContentScope => {
	const rules = ( gate.content_rules ?? [] ).filter( rule => getRuleValues( rule ).length > 0 ).map( rule => withChildTerms( rule, gate ) );
	const otherRules = rules.filter( rule => rule.slug !== 'specific_posts' );
	const inclusions = otherRules.filter( rule => ! rule.exclusion );
	let clauses: GateContentRule[][] = [ inclusions ];
	if ( otherRules.length === 0 ) {
		// With no rules beyond specific posts, only the listed posts match, and with no rules at all, nothing does.
		clauses = [];
	} else if ( gate.content_rules_match === 'any' && inclusions.length > 1 ) {
		// Under "any", each inclusion rule is a way in on its own.
		clauses = inclusions.map( rule => [ rule ] );
	}
	return {
		clauses,
		specificPosts: rules.filter( rule => rule.slug === 'specific_posts' ).flatMap( getRuleValues ),
		exclusions: otherRules.filter( rule => rule.exclusion ),
	};
};

/**
 * Whether no post can be young enough for one clause's age rule and old enough for the other's at
 * the same moment, as with "less than 30 days" on one gate and "more than 30 days" on the next.
 * A post's own time window replaces both durations with one, which keeps the two apart.
 * Durations in different units are not compared, so those clauses count as overlapping.
 *
 * @param a One gate's clause.
 * @param b The other gate's clause.
 */
const ageWindowsNeverOverlap = ( a: GateContentRule[], b: GateContentRule[] ) => {
	const ages = [ a, b ]
		.flatMap( clause => clause.filter( rule => rule.slug === PUBLISHED_AGE_RULE ) )
		.map( rule => normalizePublishedAgeValue( rule.value ) );
	const older = ages.find( age => age.comparison === 'more_than' );
	const newer = ages.find( age => age.comparison === 'less_than' );
	return (
		ages.length === 2 &&
		Boolean( older && newer ) &&
		older!.duration_unit !== '' &&
		older!.duration_unit === newer!.duration_unit &&
		older!.duration_value >= newer!.duration_value
	);
};

/**
 * The values a post needs, rule by rule, to fall under two clauses at once: the shared values where
 * both clauses set a rule, and one clause's values where only it does.
 *
 * @param a One gate's clause.
 * @param b The other gate's clause.
 * @return The combined values by rule slug, or null when a rule both clauses set shares no value.
 */
const combineClauses = ( a: GateContentRule[], b: GateContentRule[] ): Map< string, string[] > | null => {
	if ( ageWindowsNeverOverlap( a, b ) ) {
		return null;
	}
	const combined = new Map< string, string[] >();
	// An age rule stores no list of values to share; ageWindowsNeverOverlap() has judged it.
	for ( const rule of [ ...a, ...b ].filter( ( { slug } ) => slug !== PUBLISHED_AGE_RULE ) ) {
		const values = getRuleValues( rule );
		const current = combined.get( rule.slug );
		const next = current ? current.filter( value => values.includes( value ) ) : values;
		if ( ! next.length ) {
			return null;
		}
		combined.set( rule.slug, next );
	}
	return combined;
};

/**
 * Whether exclusions carve out everything a post needs to fall under both clauses, which happens
 * when an exclusion covers every value a rule allows.
 *
 * @param combined   The combined values, from combineClauses().
 * @param exclusions Both gates' exclusion rules.
 */
const isCarvedOut = ( combined: Map< string, string[] >, exclusions: GateContentRule[] ) =>
	[ ...combined ].some( ( [ slug, values ] ) =>
		exclusions.some( exclusion => exclusion.slug === slug && values.every( value => getRuleValues( exclusion ).includes( value ) ) )
	);

/**
 * Whether two gates cover some of the same content, judged from the values their rules store.
 *
 * Where both gates set a rule, they must share a value. Where only one does, its content counts as
 * falling inside the other's: a category gate above an all-posts gate covers posts in both. A
 * parent term's values include its child terms, see withChildTerms(). The page doesn't load the
 * posts themselves, so one thing goes unseen: a post filed under two different terms falls under
 * gates on each. A post listed by ID counts as shared with any content the other gate covers,
 * since its type and terms aren't known here.
 *
 * @param a One gate's content scope.
 * @param b The other gate's content scope.
 */
const sharesContent = ( a: ContentScope, b: ContentScope ) => {
	if ( a.specificPosts.some( id => b.specificPosts.includes( id ) ) ) {
		return true;
	}
	if ( ( a.specificPosts.length > 0 && b.clauses.length > 0 ) || ( b.specificPosts.length > 0 && a.clauses.length > 0 ) ) {
		return true;
	}
	const exclusions = [ ...a.exclusions, ...b.exclusions ];
	return a.clauses.some( aClause =>
		b.clauses.some( bClause => {
			const combined = combineClauses( aClause, bClause );
			return combined !== null && ! isCarvedOut( combined, exclusions );
		} )
	);
};

type PaidRule = {
	isSubscription: boolean;
	// The product IDs the rule names. A subscription rule that names none passes every subscriber.
	products: string[];
};

/**
 * Read an access rule that asks for a product: a subscription or a one-time purchase.
 *
 * @param rule The access rule.
 * @return The rule's products, or null for a rule that asks for something else or that no product can meet.
 */
const getPaidRule = ( rule: GateAccessRule ): PaidRule | null => {
	const toIds = ( ids: unknown ) => ( Array.isArray( ids ) ? ids.map( String ) : [] );
	if ( rule.slug === 'subscription' ) {
		// A value that is neither a list nor empty passes no reader.
		const isUnreadable = ! Array.isArray( rule.value ) && rule.value !== null && rule.value !== undefined && rule.value !== '';
		return isUnreadable ? null : { isSubscription: true, products: toIds( rule.value ) };
	}
	if ( rule.slug === 'one_time_purchase' ) {
		const products = toIds( ( rule.value as OneTimePurchaseRuleValue | undefined )?.product_ids );
		// A purchase rule naming no product passes no reader.
		return products.length ? { isSubscription: false, products } : null;
	}
	return null;
};

/**
 * Whether the higher gate takes none of the subscriptions or purchases the lower gate takes, so a
 * reader who has only those is refused.
 *
 * Gates sharing any product stay quiet: a higher gate taking some of a lower gate's products is
 * how tiers are built. A rule naming a product also takes its variations, and one naming a
 * variation takes that variation alone, as WooCommerce matches them. Products are compared across
 * all of a gate's rules, and a subscription rule and a purchase rule naming the same product count
 * as sharing it. Rules on anything else, and rules that must be met together, are not read.
 *
 * @param higher The gate that decides first.
 * @param lower  The gate ranked below it.
 */
const refusesEveryProductOf = ( higher: Gate, lower: Gate ) => {
	const parents = { ...higher.priority_hints?.product_parents, ...lower.priority_hints?.product_parents };
	const isSameOrParent = ( a: string, b: string ) => a === b || String( parents[ a ] ?? '' ) === b || String( parents[ b ] ?? '' ) === a;
	const canMeet = ( held: PaidRule, asked: PaidRule ) => {
		if ( ! asked.products.length || ! held.products.length ) {
			// Only a subscription rule can name no product, and then any subscription meets it.
			return asked.isSubscription && held.isSubscription;
		}
		return asked.products.some( product => held.products.some( heldProduct => isSameOrParent( product, heldProduct ) ) );
	};
	const getPaidRules = ( gate: Gate ) =>
		( gate.custom_access?.access_rules ?? [] )
			.flat()
			.map( getPaidRule )
			.filter( ( rule ): rule is PaidRule => rule !== null );
	const held = getPaidRules( lower );
	const asked = getPaidRules( higher );
	return held.length > 0 && ! held.some( heldRule => asked.some( askedRule => canMeet( heldRule, askedRule ) ) );
};

export type PriorityWarning = {
	// Short text for the badge.
	label: string;
	// The full sentence, shown on hover or focus.
	tooltip: string;
};

/**
 * Warnings for gates ranked where they decide access against what a gate below them asks.
 *
 * The first gate matching a post decides access alone (NPPD-2289), which goes wrong in two shapes.
 * A gate that asks for no paid access, ranked above a paid gate on content the two share, lets
 * readers through there without paying. A paid gate ranked above a paid gate that names none of
 * the same products refuses every reader holding only the lower gate's products. Both are also how
 * a free section and a higher tier are built on purpose, so each shape is named rather than blocked.
 *
 * @param gates The gates, in any order. Ranked like the server ranks them: priority, then age.
 *              Only published gates take part, since the server skips the rest.
 * @return Warnings keyed by the ID of the higher-ranked gate.
 */
export const getPriorityWarnings = ( gates: Gate[] ): Record< number, PriorityWarning > => {
	const ranked = gates.filter( gate => gate.status === 'publish' ).sort( ( a, b ) => a.priority - b.priority || a.id - b.id );
	const scopes = ranked.map( getContentScope );
	const warnings: Record< number, PriorityWarning > = {};
	ranked.forEach( ( gate, index ) => {
		if ( ! gate.registration?.active && ! gate.custom_access?.active ) {
			return;
		}
		const paidGatesBelow = ranked.filter(
			( lower, lowerIndex ) => lowerIndex > index && requiresPaidAccess( lower ) && sharesContent( scopes[ index ], scopes[ lowerIndex ] )
		);
		if ( ! requiresPaidAccess( gate ) ) {
			if ( paidGatesBelow.length ) {
				warnings[ gate.id ] = {
					label: __( 'Overrides paid access', 'newspack-plugin' ),
					tooltip: __( 'This grants registered readers access to content also restricted by paid access rules.', 'newspack-plugin' ),
				};
			}
			return;
		}
		const lockedOut = paidGatesBelow.find( lower => refusesEveryProductOf( gate, lower ) );
		if ( lockedOut ) {
			warnings[ gate.id ] = {
				label: __( 'Overrides another gate', 'newspack-plugin' ),
				tooltip: sprintf(
					// translators: %s is the title of a lower-priority gate.
					__(
						'This gate decides access first on content it shares with “%s”, and accepts none of that gate’s subscriptions or purchases. Readers who have only those are refused access.',
						'newspack-plugin'
					),
					decodeEntities( lockedOut.title ) || `#${ lockedOut.id }`
				),
			};
		}
	} );
	return warnings;
};

/**
 * Describe the shared allowance, for the Metering page subtitle.
 *
 * @param siteMeter The site meter, once the wizard has loaded it.
 */
export const getMeteringDescription = ( siteMeter?: SiteMeterConfig ) => {
	if ( ! siteMeter ) {
		return __( 'Set how many articles readers can view for free before a gate applies.', 'newspack-plugin' );
	}
	const getPeriodLabel = ( period: SiteMeterConfig[ 'anonymous_period' ] ) =>
		period === 'week' ? __( 'week', 'newspack-plugin' ) : __( 'month', 'newspack-plugin' );
	return sprintf(
		// translators: 1: free views for signed-out readers, 2: how often they reset, "week" or "month", 3: free views for signed-in readers, 4: how often they reset, "week" or "month".
		__(
			'Free views: %1$d per %2$s for signed-out readers, %3$d per %4$s for signed-in. Every gate shares these unless it keeps its own.',
			'newspack-plugin'
		),
		siteMeter.anonymous_count,
		getPeriodLabel( siteMeter.anonymous_period ),
		siteMeter.registered_count,
		getPeriodLabel( siteMeter.registered_period )
	);
};

/**
 * The auto-signup choices for a premium newsletter gate. The first names the site-wide
 * setting's current value, so a publisher sees what "Default" means without opening
 * Advanced Settings.
 *
 * @param siteAutoSignup Whether the site-wide auto-signup setting is on. Undefined until the
 *                       wizard data has loaded, when the first choice names no value rather
 *                       than guess one.
 */
export const getAutoSignupOptions = ( siteAutoSignup?: boolean ): Array< { label: string; value: AutoSignupMode } > => {
	let siteSettingLabel: string = _x( 'Default', 'auto-signup mode that follows the site setting', 'newspack-plugin' );
	if ( typeof siteAutoSignup === 'boolean' ) {
		siteSettingLabel = siteAutoSignup
			? _x( 'Default (on)', 'auto-signup mode that follows the site setting', 'newspack-plugin' )
			: _x( 'Default (off)', 'auto-signup mode that follows the site setting', 'newspack-plugin' );
	}
	return [
		{ value: 'default', label: siteSettingLabel },
		{ value: 'on', label: _x( 'On', 'auto-signup mode', 'newspack-plugin' ) },
		{ value: 'off', label: _x( 'Off', 'auto-signup mode', 'newspack-plugin' ) },
	];
};

// "paid" uses the same test as the card's Paid Access column, which shows a dash for a
// gate whose paid access is switched on with no rules and no meter.
const GATE_FILTERS: Record< 'status' | 'access', Record< string, ( gate: Gate ) => boolean > > = {
	status: {
		active: gate => 'publish' === gate.status,
		inactive: gate => 'publish' !== gate.status,
	},
	access: {
		registered: gate => Boolean( gate.registration?.active ),
		paid: gate =>
			Boolean( gate.custom_access?.active && ( gate.custom_access.access_rules?.length > 0 || gate.custom_access.metering?.enabled ) ),
	},
};

/**
 * Narrow the gates list by the toolbar's search and filters.
 *
 * @param gates          All gates, in priority order.
 * @param filters        The toolbar's current choices.
 * @param filters.search The search term.
 * @param filters.status The chosen status, if any.
 * @param filters.access The chosen access type, if any.
 * @return The matching gates, in the same order.
 */
export const filterGates = ( gates: Gate[], { search = '', status, access }: { search?: string; status?: string; access?: string } ) => {
	const term = search.trim().toLowerCase();
	return gates.filter(
		gate =>
			( ! term || decodeEntities( gate.title ).toLowerCase().includes( term ) ) &&
			( ! status || GATE_FILTERS.status[ status ]( gate ) ) &&
			( ! access || GATE_FILTERS.access[ access ]( gate ) )
	);
};

/**
 * The values of a toolbar filter that would change the list: each matches some gates but not all.
 *
 * @param gates All gates.
 * @param field The filter.
 * @return The values to offer. Empty when the filter can do nothing.
 */
export const getUsefulGateFilterValues = ( gates: Gate[], field: 'status' | 'access' ) =>
	Object.keys( GATE_FILTERS[ field ] ).filter( value => {
		const matches = gates.filter( GATE_FILTERS[ field ][ value ] ).length;
		return matches > 0 && matches < gates.length;
	} );

/**
 * The header subtitle for a gates screen, shared by the list and the editor so the header keeps its height between them.
 *
 * @param isNewsletter Whether the screen manages premium newsletter gates.
 */
export const getGatesSubTitle = ( isNewsletter = false ) =>
	isNewsletter
		? __(
				'Choose which newsletter lists to restrict, how readers get access to them, and whether they’re signed up automatically.',
				'newspack-plugin'
		  )
		: __( 'Choose which content to restrict and how readers get access to it.', 'newspack-plugin' );

/**
 * Resolve a content rule's config. Offered rules win; rules that are only stored on a
 * gate (not offered by the editor) come from `extra_content_rules`.
 *
 * @param slug The rule slug.
 */
export const getContentRuleConfig = ( slug: string ): ( ContentRule & { unavailable?: boolean } ) | undefined => {
	const globals = window.newspackAudienceContentGates;
	return globals?.available_content_rules?.[ slug ] ?? globals?.extra_content_rules?.[ slug ];
};

export const POST_TYPE_ARCHIVES_RULE = 'post_type_archives';

/**
 * The archive pages a gate stores, whether or not the site offers them right now.
 *
 * @param rules The gate's archive rules.
 */
export const getStoredArchivePages = ( rules: GateArchiveRule[] = [] ): string[] =>
	rules.find( rule => rule.slug === POST_TYPE_ARCHIVES_RULE )?.value ?? [];

/**
 * The archive pages a gate can choose between: those of the post types it includes, and any it
 * already stores, so a stored choice stays visible and removable. Only pages the site offers
 * right now; a value it stops offering, such as the Collections archive while that module is
 * off, stays stored so the choice returns with the module.
 *
 * @param includedPostTypes The post types the gate's Post types rule includes.
 * @param rules             The gate's archive rules.
 */
export const getArchivePageOptions = ( includedPostTypes: string[], rules: GateArchiveRule[] = [] ) => {
	const stored = getStoredArchivePages( rules );
	const options = window.newspackAudienceContentGates?.available_archive_rules?.[ POST_TYPE_ARCHIVES_RULE ]?.options ?? [];
	return options.filter( option => includedPostTypes.includes( option.value ) || stored.includes( option.value ) );
};
