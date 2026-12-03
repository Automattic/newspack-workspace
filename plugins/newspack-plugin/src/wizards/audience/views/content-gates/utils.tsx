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
 * Whether a gate actually meters, i.e. it grants at least one free view.
 *
 * Metering switched on with 0 free views gates every reader on their first view, so
 * nothing downstream of metering (the countdown banner, content gifting) has anything
 * to count. This mirrors `Newspack\Metering::is_gate_metered()` on the PHP side, which
 * is what those surfaces are gated on at render time - a section only meters while it
 * is active, has metering on, and allows a positive number of views.
 */
export const isGateMetered = ( gate: Gate, siteMeter?: SiteMeterConfig ) => {
	const meters = ( section?: Registration | CustomAccess, siteCount?: number ) =>
		Boolean( section?.active && section?.metering?.enabled && getMeteringCount( section.metering, siteCount ) > 0 );
	// Signed-out readers fall through to the paywall when there is no registration wall.
	const signedOutPath = gate.registration?.active ? gate.registration : gate.custom_access;
	return meters( signedOutPath, siteMeter?.anonymous_count ) || meters( gate.custom_access, siteMeter?.registered_count );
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
 * Whether any of a gate's audience paths keeps its own allowance.
 *
 * Scope is stored per audience path, and adoption stamps only the paths that disagree
 * with the shared allowance, so a gate can hold one of each. This answers "any path
 * opted out", which is the question for warning that a gate is not wholly governed by
 * the Metering page. It is not the complement of `hasSharedMeteredPath()`: a mixed gate
 * satisfies both.
 *
 * @param gate The gate.
 */
export const hasOwnMeter = ( gate: Gate ) => {
	const optsOut = ( section?: Registration | CustomAccess ) =>
		Boolean( section?.active && section?.metering?.enabled && section.metering.scope === 'gate' );
	return optsOut( gate.registration ) || optsOut( gate.custom_access );
};

/**
 * Whether any of a gate's audience paths still draws on the shared allowance.
 *
 * The question the Metering page needs before warning that changing the allowance
 * leaves gate wording behind: a gate with one path pinned and one path sharing still
 * quotes the shared number somewhere.
 *
 * @param gate      The gate.
 * @param siteMeter The site meter, once the wizard has loaded it.
 */
export const hasSharedMeteredPath = ( gate: Gate, siteMeter?: SiteMeterConfig ) => {
	const shares = ( section: Registration | CustomAccess | undefined, siteCount?: number ) =>
		Boolean(
			section?.active && section?.metering?.enabled && section.metering.scope !== 'gate' && getMeteringCount( section.metering, siteCount ) > 0
		);
	const signedOutPath = gate.registration?.active ? gate.registration : gate.custom_access;
	return shares( signedOutPath, siteMeter?.anonymous_count ) || shares( gate.custom_access, siteMeter?.registered_count );
};

/**
 * Whether a gate draws on the shared allowance at all, whatever that allowance is.
 *
 * Deliberately blind to the count, which is what separates it from
 * `hasSharedMeteredPath()`: the Metering page needs this to warn that an allowance of
 * 0 gates readers immediately, and at 0 the count test that helper applies is false.
 *
 * @param gate The gate.
 */
export const sharesTheSiteMeter = ( gate: Gate ) => {
	const shares = ( section?: Registration | CustomAccess ) =>
		Boolean( section?.active && section?.metering?.enabled && section.metering.scope !== 'gate' );
	return shares( gate.registration ) || shares( gate.custom_access );
};

// The two verdicts a rule's stored value can carry are shared with the block
// editor's visibility panel, which renders the same rules from the same registry.
export {
	getAccessRuleValueNotice,
	getUntrustedAccessRuleNotice,
	isAccessRulePickerInert,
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
	const rules = ( gate.content_rules ?? [] ).filter( rule => getRuleValues( rule ).length > 0 );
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
 * falling inside the other's: a category gate above an all-posts gate covers posts in both. The
 * page doesn't load the posts or terms themselves, so two things go unseen. A post filed under two
 * different categories falls under gates on each, and a parent term covers its child terms. A post
 * listed by ID counts as shared with any content the other gate covers, since its type and terms
 * aren't known here.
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

/**
 * Short label for the badge that carries a priority warning.
 */
export const getPriorityWarningLabel = () => __( 'Overrides paid access', 'newspack-plugin' );

/**
 * Warnings for gates ranked where they let readers skip a paid gate below them.
 *
 * The first gate matching a post decides access alone (NPPD-2289). A gate that asks for no paid
 * access, ranked above a paid gate on content the two share, lets readers through there without
 * paying. That is how a free section inside a paid one is built, and also how a paywall gets opened
 * by mistake, so the shape is named rather than blocked.
 *
 * @param gates The gates, in any order. Ranked like the server ranks them: priority, then age.
 *              Only published gates take part, since the server skips the rest.
 * @return Warning text keyed by the ID of the higher-ranked gate.
 */
export const getPriorityWarnings = ( gates: Gate[] ): Record< number, string > => {
	const ranked = gates.filter( gate => gate.status === 'publish' ).sort( ( a, b ) => a.priority - b.priority || a.id - b.id );
	const scopes = ranked.map( getContentScope );
	const warnings: Record< number, string > = {};
	ranked.forEach( ( gate, index ) => {
		const takesPart = gate.registration?.active || gate.custom_access?.active;
		if ( ! takesPart || requiresPaidAccess( gate ) ) {
			return;
		}
		const opensPaidContent = ranked.some(
			( lower, lowerIndex ) => lowerIndex > index && requiresPaidAccess( lower ) && sharesContent( scopes[ index ], scopes[ lowerIndex ] )
		);
		if ( opensPaidContent ) {
			warnings[ gate.id ] = __( 'This grants registered readers access to content also restricted by paid access rules.', 'newspack-plugin' );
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
	return sprintf(
		// translators: 1: free views for signed-out readers, 2: free views for signed-in readers, 3: how often the allowance resets, e.g. "monthly".
		__(
			'Free views reset %3$s: %1$d for signed-out readers, %2$d for signed-in. Every gate shares this allowance unless it keeps its own.',
			'newspack-plugin'
		),
		siteMeter.anonymous_count,
		siteMeter.registered_count,
		siteMeter.period === 'week' ? __( 'weekly', 'newspack-plugin' ) : __( 'monthly', 'newspack-plugin' )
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
