/**
 * Internal dependencies
 */
import {
	filterGates,
	getContentRuleConfig,
	getGateStatusBadgeIntent,
	getMeteringCount,
	getMeteringDescription,
	getPriorityWarnings,
	getUsefulGateFilterValues,
	hasOwnMeter,
	isGateMetered,
	isMalformedAccessRuleValue,
	isUnconfiguredAccessRuleValue,
	isUnconstrainedAccessRuleValue,
	sharesTheSiteMeter,
	switchesMeteringOn,
} from './utils';

/**
 * `isGateMetered` decides whether the Metering page warns that an audience's banner has
 * nothing to count down. It has to agree with `Newspack\Metering::offers_metering()` - a
 * gate that meters 0 free views gates every reader immediately (NPPD-2056).
 *
 * Since NPPD-2191 the count can come from the shared site meter instead of the gate,
 * so the per-gate cases below pin `scope: 'gate'` and the shared cases pass a site
 * meter in.
 */
const buildGate = ( { registration = {}, custom_access: customAccess = {} } = {} ) => ( {
	id: 1,
	registration: {
		active: false,
		metering: { enabled: false, count: 0, period: 'month', scope: 'gate' },
		...registration,
	},
	custom_access: {
		active: false,
		metering: { enabled: false, count: 0, period: 'month', scope: 'gate' },
		...customAccess,
	},
} );

describe( 'isGateMetered', () => {
	it( 'is true when an active section meters a positive number of views', () => {
		const gate = buildGate( { registration: { active: true, metering: { enabled: true, count: 3, period: 'month', scope: 'gate' } } } );

		expect( isGateMetered( gate, 'anonymous' ) ).toBe( true );
	} );

	it( 'is false when metering is on but grants 0 free views', () => {
		const gate = buildGate( { registration: { active: true, metering: { enabled: true, count: 0, period: 'month', scope: 'gate' } } } );

		expect( isGateMetered( gate, 'anonymous' ) ).toBe( false );
	} );

	it( 'is false when the section holding the metering settings is inactive', () => {
		const gate = buildGate( { custom_access: { active: false, metering: { enabled: true, count: 3, period: 'month', scope: 'gate' } } } );

		expect( isGateMetered( gate, 'anonymous' ) ).toBe( false );
	} );

	it( 'judges each audience on its own settings rather than combining them', () => {
		// Anonymous readers keep a leftover count with metering switched off; registered
		// readers meter, but with no free views to give. Neither section meters, so
		// neither may borrow the other's half of the answer.
		const gate = buildGate( {
			registration: { active: true, metering: { enabled: false, count: 3, period: 'month', scope: 'gate' } },
			custom_access: { active: true, metering: { enabled: true, count: 0, period: 'month', scope: 'gate' } },
		} );

		expect( isGateMetered( gate, 'anonymous' ) ).toBe( false );
		expect( isGateMetered( gate, 'registered' ) ).toBe( false );
	} );
} );

describe( 'getGateStatusBadgeIntent', () => {
	it( 'reads an inactive gate as a draft rather than a settled off state', () => {
		// A gate that is not published is an unsaved draft post, so it takes `draft`
		// rather than the `none` a deliberate "off" would use.
		expect( getGateStatusBadgeIntent( 'draft' ) ).toBe( 'draft' );
		expect( getGateStatusBadgeIntent( 'pending' ) ).toBe( 'draft' );
	} );

	it( 'reads a published gate as live', () => {
		expect( getGateStatusBadgeIntent( 'publish' ) ).toBe( 'stable' );
	} );
} );

/**
 * A stored value in the wrong shape for its rule denies every reader, because
 * `Newspack\Access_Rules::evaluate_rule()` fails closed on it. Both the editor and
 * the gate summary label such a value; neither may render it as a live condition
 * or as an empty selection (NPPD-2143).
 */
describe( 'isMalformedAccessRuleValue', () => {
	const optionsBacked = { name: 'Institutional access', has_options: true };
	const freeText = { name: 'Whitelisted email domain', has_options: false };

	it( 'reads free text on an options-backed rule as malformed', () => {
		expect( isMalformedAccessRuleValue( optionsBacked, 'Springfield University' ) ).toBe( true );
		expect( isMalformedAccessRuleValue( optionsBacked, [ 12 ] ) ).toBe( false );
	} );

	it( 'reads a list on a free-text rule as malformed', () => {
		expect( isMalformedAccessRuleValue( freeText, [ 'example.com' ] ) ).toBe( true );
		// Bounds left behind when a field's operator moves from Number to Text.
		expect( isMalformedAccessRuleValue( freeText, { min: 50 } ) ).toBe( true );
		expect( isMalformedAccessRuleValue( freeText, 'example.com' ) ).toBe( false );
	} );

	it( 'reads an unset value as not configured rather than malformed', () => {
		// An unset value is not a shape the rule can't use: `Institution::evaluate()`
		// reads it as "not configured" and grants every reader, so calling it
		// malformed would tell the operator the rule denies everyone at the moment
		// it grants everyone.
		expect( isMalformedAccessRuleValue( optionsBacked, '' ) ).toBe( false );
		expect( isMalformedAccessRuleValue( optionsBacked, null ) ).toBe( false );
	} );

	it( 'leaves boolean rules alone, which carry no value to judge', () => {
		expect( isMalformedAccessRuleValue( { name: 'Has donated', is_boolean: true, has_options: false }, true ) ).toBe( false );
	} );
} );

describe( 'switchesMeteringOn', () => {
	it( 'is true for a 0/0 allowance, which isGateMetered rejects', () => {
		const gate = buildGate( { registration: { active: true, metering: { enabled: true, count: 0, period: 'month', scope: 'gate' } } } );

		expect( switchesMeteringOn( gate ) ).toBe( true );
		expect( isGateMetered( gate, 'anonymous' ) ).toBe( false );
	} );

	it( 'is false when metering is off or its section is inactive', () => {
		expect(
			switchesMeteringOn(
				buildGate( { registration: { active: true, metering: { enabled: false, count: 3, period: 'month', scope: 'gate' } } } )
			)
		).toBe( false );
		expect(
			switchesMeteringOn(
				buildGate( { custom_access: { active: false, metering: { enabled: true, count: 3, period: 'month', scope: 'gate' } } } )
			)
		).toBe( false );
	} );
} );

describe( 'isGateMetered with a shared site meter', () => {
	const siteMeter = { anonymous_count: 3, registered_count: 0, anonymous_period: 'month', registered_period: 'month' };

	it( 'reads the allowance off the site meter, not a stale count left on the gate', () => {
		const gate = buildGate( { registration: { active: true, metering: { enabled: true, count: 0, period: 'month' } } } );

		expect( isGateMetered( gate, 'anonymous', siteMeter ) ).toBe( true );
	} );

	it( 'is false when the site meter grants the audience 0 free views', () => {
		const gate = buildGate( {
			registration: { active: true, metering: { enabled: false, count: 0, period: 'month' } },
			custom_access: { active: true, metering: { enabled: true, count: 9, period: 'month' } },
		} );

		expect( isGateMetered( gate, 'registered', siteMeter ) ).toBe( false );
	} );

	it( 'meters signed-out readers through the paywall when there is no registration wall', () => {
		const gate = buildGate( { custom_access: { active: true, metering: { enabled: true, count: 9, period: 'month' } } } );

		expect( isGateMetered( gate, 'anonymous', siteMeter ) ).toBe( true );
	} );

	it( 'keeps reading the gate when it opted out of the site meter', () => {
		const gate = buildGate( {
			custom_access: { active: true, metering: { enabled: true, count: 9, period: 'month', scope: 'gate' } },
		} );

		expect( isGateMetered( gate, 'registered', siteMeter ) ).toBe( true );
	} );
} );

describe( 'getMeteringCount', () => {
	it( 'reads the site meter for a path that shares the allowance', () => {
		expect( getMeteringCount( { enabled: true, count: 9, period: 'month', scope: 'site' }, 3 ) ).toBe( 3 );
	} );

	it( 'reads the gate for a path keeping its own allowance', () => {
		expect( getMeteringCount( { enabled: true, count: 9, period: 'month', scope: 'gate' }, 3 ) ).toBe( 9 );
	} );

	it( 'grants nothing where the shared allowance is unknown, rather than guessing one', () => {
		expect( getMeteringCount( { enabled: true, count: 9, period: 'month', scope: 'site' } ) ).toBe( 0 );
	} );
} );

/**
 * A rule left with no value is doing something, and the two predicates answer
 * different questions about it. `isUnconfigured` decides whether the wizard
 * cautions at all; `isUnconstrained` decides only which way the caution reads.
 * Keeping them apart is what lets `institution` be refused a save while matching
 * nobody (NPPD-2217), where the free-text rules match everybody (NPPD-2143).
 */
describe( 'isUnconstrainedAccessRuleValue and isUnconfiguredAccessRuleValue', () => {
	const institution = { name: 'Institutional access', has_options: true, requires_value: true };
	const emailDomain = { name: 'Whitelisted email domain', has_options: false, empty_grants_access: true, requires_value: true };
	const subscription = { name: 'Active subscription', has_options: true };

	it( 'reads an empty value as unconfigured whichever way the rule then evaluates', () => {
		expect( isUnconfiguredAccessRuleValue( institution, [] ) ).toBe( true );
		expect( isUnconfiguredAccessRuleValue( institution, '' ) ).toBe( true );
		expect( isUnconfiguredAccessRuleValue( emailDomain, '' ) ).toBe( true );
	} );

	it( 'calls only the rules that grant everyone unconstrained', () => {
		expect( isUnconstrainedAccessRuleValue( emailDomain, '' ) ).toBe( true );
		// An institution rule naming nothing matches nobody, the opposite verdict.
		expect( isUnconstrainedAccessRuleValue( institution, [] ) ).toBe( false );
	} );

	it( 'leaves a populated rule alone', () => {
		expect( isUnconfiguredAccessRuleValue( institution, [ 12 ] ) ).toBe( false );
		expect( isUnconstrainedAccessRuleValue( emailDomain, 'example.com' ) ).toBe( false );
	} );

	it( 'is not about emptiness alone: a rule that still constrains when empty is a configuration', () => {
		// `subscription` naming no product requires any active subscription.
		expect( isUnconfiguredAccessRuleValue( subscription, [] ) ).toBe( false );
		expect( isUnconstrainedAccessRuleValue( subscription, [] ) ).toBe( false );
	} );
} );

describe( 'range rule values', () => {
	const range = { name: 'Donation total', has_options: false, is_range: true, empty_grants_access: true, requires_value: true };

	it( 'reads text saved before the min/max control as malformed, since the rule denies on it', () => {
		expect( isMalformedAccessRuleValue( range, '50' ) ).toBe( true );
		expect( isMalformedAccessRuleValue( range, [ 50 ] ) ).toBe( true );
		expect( isMalformedAccessRuleValue( range, { min: 50 } ) ).toBe( false );
		expect( isMalformedAccessRuleValue( range, { minimum: 50 } ) ).toBe( true );
		expect( isMalformedAccessRuleValue( range, { min: true } ) ).toBe( true );
		expect( isMalformedAccessRuleValue( range, { min: null, max: '' } ) ).toBe( false );
		expect( isMalformedAccessRuleValue( range, '' ) ).toBe( false );
	} );

	it( 'reads bounds with neither side set as unconfigured, which grants every reader holding a number', () => {
		expect( isUnconfiguredAccessRuleValue( range, {} ) ).toBe( true );
		expect( isUnconfiguredAccessRuleValue( range, { min: '', max: '' } ) ).toBe( true );
		expect( isUnconstrainedAccessRuleValue( range, {} ) ).toBe( true );
		expect( isUnconfiguredAccessRuleValue( range, { min: 0 } ) ).toBe( false );
		expect( isUnconfiguredAccessRuleValue( range, { max: 10 } ) ).toBe( false );
	} );
} );

/**
 * Each audience's section of the Metering page names the gates that ignore its free
 * views, and warns when the gates sharing them give those readers none.
 */
describe( 'hasOwnMeter and sharesTheSiteMeter', () => {
	const metered = scope => ( { active: true, metering: { enabled: true, count: 5, period: 'month', scope } } );

	it( 'answers for each audience by the path that meters it', () => {
		const gate = buildGate( { registration: metered( 'gate' ), custom_access: metered( 'site' ) } );

		expect( hasOwnMeter( gate, 'anonymous' ) ).toBe( true );
		expect( sharesTheSiteMeter( gate, 'anonymous' ) ).toBe( false );
		expect( hasOwnMeter( gate, 'registered' ) ).toBe( false );
		expect( sharesTheSiteMeter( gate, 'registered' ) ).toBe( true );
	} );

	it( 'answers for signed-out readers by the paywall when there is no registration wall', () => {
		const gate = buildGate( { registration: { ...metered( 'site' ), active: false }, custom_access: metered( 'gate' ) } );

		expect( hasOwnMeter( gate, 'anonymous' ) ).toBe( true );
		expect( sharesTheSiteMeter( gate, 'anonymous' ) ).toBe( false );
	} );

	it( 'is false for a path that is inactive or does not meter', () => {
		const inactive = buildGate( { custom_access: { ...metered( 'gate' ), active: false } } );
		const unmetered = buildGate( { custom_access: { active: true, metering: { enabled: false, count: 5, period: 'month', scope: 'site' } } } );

		expect( hasOwnMeter( inactive, 'registered' ) ).toBe( false );
		expect( sharesTheSiteMeter( unmetered, 'registered' ) ).toBe( false );
	} );
} );

describe( 'getMeteringDescription', () => {
	it( 'describes the allowance in general terms until the wizard has loaded it', () => {
		expect( getMeteringDescription() ).toContain( 'before a gate applies' );
	} );

	it( "names each audience's count and reset period once it has", () => {
		const description = getMeteringDescription( {
			anonymous_count: 2,
			registered_count: 5,
			anonymous_period: 'week',
			registered_period: 'month',
		} );

		expect( description ).toContain( '2 per week for signed-out readers' );
		expect( description ).toContain( '5 per month for signed-in' );
	} );
} );

/**
 * The first gate matching a post decides access alone (NPPD-2289), so a gate
 * that asks for no paid access, ranked above a paid gate on the same content,
 * opens that content to readers without paid access. The warning names that
 * shape; it has to stay quiet when the two gates provably never meet, or it
 * trains publishers to ignore it.
 */
describe( 'getPriorityWarnings', () => {
	const allPosts = [ { slug: 'post_types', value: [ 'post' ] } ];
	const registrationGate = ( id, contentRules = allPosts, match = 'all' ) => ( {
		id,
		title: `Registration ${ id }`,
		status: 'publish',
		content_rules: contentRules,
		content_rules_match: match,
		registration: { active: true },
		custom_access: { active: false, access_rules: [] },
	} );
	const subscriptionRules = products => [ [ { slug: 'subscription', value: products } ] ];
	const paidGate = ( id, contentRules = allPosts, products = [ '10' ] ) => ( {
		id,
		title: `Paid ${ id }`,
		status: 'publish',
		content_rules: contentRules,
		content_rules_match: 'all',
		registration: { active: true },
		custom_access: { active: true, access_rules: subscriptionRules( products ) },
	} );
	// Priority follows array position, the way the priority modal reindexes a drag.
	const rank = gates => gates.map( ( gate, priority ) => ( { ...gate, priority } ) );

	const warning = {
		label: 'Overrides paid access',
		tooltip: 'This grants registered readers access to content also restricted by paid access rules.',
	};
	const lockoutWarning = lowerTitle => ( {
		label: 'Overrides another gate',
		tooltip: `This gate decides access first on content it shares with “${ lowerTitle }”, and accepts none of that gate’s subscriptions or purchases. Readers who have only those are refused access.`,
	} );

	it( 'warns on a gate without paid access ranked above a paid gate on the same content', () => {
		const warnings = getPriorityWarnings( rank( [ registrationGate( 1 ), paidGate( 2 ) ] ) );

		expect( warnings ).toEqual( { 1: warning } );
	} );

	it( 'stays quiet when the paid gate ranks first', () => {
		expect( getPriorityWarnings( rank( [ paidGate( 2 ), registrationGate( 1 ) ] ) ) ).toEqual( {} );
	} );

	it( 'warns about a gate with paid access on but no rules, which admits every reader', () => {
		const openGate = { ...paidGate( 1 ), custom_access: { active: true, access_rules: [] } };

		expect( getPriorityWarnings( rank( [ openGate, paidGate( 2 ) ] ) ) ).toHaveProperty( '1' );
	} );

	it( 'stays quiet when the gates cover different categories', () => {
		const warnings = getPriorityWarnings(
			rank( [ registrationGate( 1, [ { slug: 'category', value: [ '7' ] } ] ), paidGate( 2, [ { slug: 'category', value: [ '8' ] } ] ) ] )
		);

		expect( warnings ).toEqual( {} );
	} );

	it( 'warns when the gates share a category', () => {
		const warnings = getPriorityWarnings(
			rank( [ registrationGate( 1, [ { slug: 'category', value: [ '7' ] } ] ), paidGate( 2, [ { slug: 'category', value: [ '7', '8' ] } ] ) ] )
		);

		expect( warnings ).toEqual( { 1: warning } );
	} );

	it( 'warns on a category gate above a paid gate on all posts, since that category sits inside it', () => {
		const warnings = getPriorityWarnings( rank( [ registrationGate( 1, [ { slug: 'category', value: [ '7' ] } ] ), paidGate( 2 ) ] ) );

		expect( warnings ).toEqual( { 1: warning } );
	} );

	it( 'stays quiet when every rule the gates share keeps them apart', () => {
		const warnings = getPriorityWarnings(
			rank( [
				registrationGate( 1, [
					{ slug: 'post_types', value: [ 'post' ] },
					{ slug: 'post_tag', value: [ '3' ] },
				] ),
				paidGate( 2, [
					{ slug: 'post_types', value: [ 'post' ] },
					{ slug: 'post_tag', value: [ '4' ] },
				] ),
			] )
		);

		expect( warnings ).toEqual( {} );
	} );

	it( 'stays quiet when the gates cover different post types', () => {
		const warnings = getPriorityWarnings( rank( [ registrationGate( 1, [ { slug: 'post_types', value: [ 'page' ] } ] ), paidGate( 2 ) ] ) );

		expect( warnings ).toEqual( {} );
	} );

	it( 'stays quiet when the paid gate excludes everything the higher gate requires', () => {
		const warnings = getPriorityWarnings(
			rank( [
				registrationGate( 1, [ { slug: 'category', value: [ '7' ] } ] ),
				paidGate( 2, [ { slug: 'category', value: [ '7', '9' ], exclusion: true } ] ),
			] )
		);

		expect( warnings ).toEqual( {} );
	} );

	it( 'does not treat a post type as required when the higher gate matches any rule', () => {
		const warnings = getPriorityWarnings(
			rank( [
				registrationGate(
					1,
					[
						{ slug: 'post_types', value: [ 'page' ] },
						{ slug: 'category', value: [ '7' ] },
					],
					'any'
				),
				paidGate( 2 ),
			] )
		);

		expect( warnings ).toHaveProperty( '1' );
	} );

	it( 'stays quiet about a gate with no content rules, which matches nothing', () => {
		expect( getPriorityWarnings( rank( [ registrationGate( 1, [] ), paidGate( 2 ) ] ) ) ).toEqual( {} );
	} );

	it( 'warns once when several paid gates rank below on the same content', () => {
		const warnings = getPriorityWarnings( rank( [ registrationGate( 1 ), paidGate( 2 ), paidGate( 3 ) ] ) );

		expect( warnings ).toEqual( { 1: warning } );
	} );

	it( 'warns when either gate lists a post by ID, since its type and terms are unknown here', () => {
		const specific = [ { slug: 'specific_posts', value: [ '42' ] } ];

		expect( getPriorityWarnings( rank( [ registrationGate( 1, specific ), paidGate( 2 ) ] ) ) ).toEqual( { 1: warning } );
		expect( getPriorityWarnings( rank( [ registrationGate( 1 ), paidGate( 2, specific ) ] ) ) ).toEqual( { 1: warning } );
	} );

	it( 'stays quiet when both gates list only different posts', () => {
		const warnings = getPriorityWarnings(
			rank( [
				registrationGate( 1, [ { slug: 'specific_posts', value: [ '42' ] } ] ),
				paidGate( 2, [ { slug: 'specific_posts', value: [ '43' ] } ] ),
			] )
		);

		expect( warnings ).toEqual( {} );
	} );

	it( 'stays quiet about a draft, which decides nothing until it is published', () => {
		const draft = { ...registrationGate( 1 ), status: 'draft' };

		expect( getPriorityWarnings( rank( [ draft, paidGate( 2 ) ] ) ) ).toEqual( {} );
	} );

	it( 'reads a taxonomy rule value stored as a single string, as the server does', () => {
		const warnings = getPriorityWarnings(
			rank( [
				registrationGate( 1, [
					{ slug: 'post_types', value: [ 'post' ] },
					{ slug: 'category', value: '7' },
				] ),
				paidGate( 2, [
					{ slug: 'post_types', value: [ 'post' ] },
					{ slug: 'category', value: [ '7' ], exclusion: true },
				] ),
			] )
		);

		// The higher gate only covers category 7, which the paid gate carves out.
		expect( warnings ).toEqual( {} );
	} );

	it( 'ranks gates by priority, not by their order in the list', () => {
		const warnings = getPriorityWarnings( [
			{ ...paidGate( 2 ), priority: 1 },
			{ ...registrationGate( 1 ), priority: 0 },
		] );

		expect( warnings ).toHaveProperty( '1' );
	} );

	it( 'stays quiet when the two gates cover posts of ages that never meet', () => {
		const ageRule = ( comparison, days ) => ( { slug: 'published_age', value: { comparison, duration_value: days, duration_unit: 'days' } } );
		const freeFirstMonth = registrationGate( 1, [ ...allPosts, ageRule( 'less_than', 30 ) ] );

		expect( getPriorityWarnings( rank( [ freeFirstMonth, paidGate( 2, [ ...allPosts, ageRule( 'more_than', 30 ) ] ) ] ) ) ).toEqual( {} );
		// From day 7 to day 30, a post falls under both.
		expect( getPriorityWarnings( rank( [ freeFirstMonth, paidGate( 2, [ ...allPosts, ageRule( 'more_than', 7 ) ] ) ] ) ) ).toEqual( {
			1: warning,
		} );
	} );

	// The server matches a parent term's rule against posts filed under its child terms, and
	// sends the child terms along with each gate so the warning can read rules the same way.
	describe( 'with child terms', () => {
		const news = '7';
		const elections = '12';
		const withChildTerms = gate => ( { ...gate, priority_hints: { term_descendants: { category: { [ news ]: [ Number( elections ) ] } } } } );

		it( 'warns on a gate on a child category ranked above a paid gate on its parent', () => {
			const freeElections = registrationGate( 1, [ { slug: 'category', value: [ elections ] } ] );
			const paidNews = paidGate( 2, [ { slug: 'category', value: [ news ] } ] );

			expect( getPriorityWarnings( rank( [ freeElections, paidNews ] ) ) ).toEqual( {} );
			expect( getPriorityWarnings( rank( [ freeElections, withChildTerms( paidNews ) ] ) ) ).toEqual( { 1: warning } );
		} );

		it( 'stays quiet when the paid gate excludes the parent of the category the higher gate covers', () => {
			const freeElections = registrationGate( 1, [ { slug: 'category', value: [ elections ] } ] );
			const paidOutsideNews = withChildTerms( paidGate( 2, [ ...allPosts, { slug: 'category', value: [ news ], exclusion: true } ] ) );

			expect( getPriorityWarnings( rank( [ freeElections, paidOutsideNews ] ) ) ).toEqual( {} );
		} );
	} );

	// A paid gate ranked first also refuses alone: readers whose products only a lower gate
	// names never reach that gate.
	describe( 'lockout', () => {
		it( 'warns on a paid gate ranked above a paid gate with none of the same products, and names it', () => {
			const warnings = getPriorityWarnings( rank( [ paidGate( 1, allPosts, [ '10' ] ), paidGate( 2, allPosts, [ '20', '21' ] ) ] ) );

			expect( warnings ).toEqual( { 1: lockoutWarning( 'Paid 2' ) } );
		} );

		const purchaseRule = products => ( { slug: 'one_time_purchase', value: { product_ids: products } } );
		const withRules = ( gate, accessRules ) => ( { ...gate, custom_access: { active: true, access_rules: accessRules } } );

		it( 'stays quiet when the higher gate takes one of the lower gate’s products, as tiers do', () => {
			expect( getPriorityWarnings( rank( [ paidGate( 1, allPosts, [ '10' ] ), paidGate( 2, allPosts, [ '10', '20' ] ) ] ) ) ).toEqual( {} );
		} );

		it( 'stays quiet when the gates share no content', () => {
			const warnings = getPriorityWarnings(
				rank( [
					paidGate( 1, [ { slug: 'category', value: [ '7' ] } ], [ '10' ] ),
					paidGate( 2, [ { slug: 'category', value: [ '8' ] } ], [ '20' ] ),
				] )
			);

			expect( warnings ).toEqual( {} );
		} );

		it( 'counts a product and its variation as one, but keeps two variations of a product apart', () => {
			const hints = { priority_hints: { product_parents: { 11: 10, 12: 10 } } };
			const product = paidGate( 1, allPosts, [ '10' ] );
			const monthly = { ...paidGate( 2, allPosts, [ '11' ] ), ...hints };
			const yearly = { ...paidGate( 3, allPosts, [ '12' ] ), ...hints };

			expect( getPriorityWarnings( rank( [ product, monthly ] ) ) ).toEqual( {} );
			expect( getPriorityWarnings( rank( [ monthly, product ] ) ) ).toEqual( {} );
			// A subscription to the yearly variation doesn't pass a rule on the monthly one.
			expect( getPriorityWarnings( rank( [ monthly, yearly ] ) ) ).toEqual( { 2: lockoutWarning( 'Paid 3' ) } );
		} );

		it( 'reads a subscription rule naming no product as taking any subscription, and no purchase', () => {
			const anySubscription = paidGate( 1, allPosts, [] );
			const purchaseOnly = withRules( paidGate( 2 ), [ [ purchaseRule( [ 30 ] ) ] ] );

			expect( getPriorityWarnings( rank( [ anySubscription, paidGate( 2, allPosts, [ '20' ] ) ] ) ) ).toEqual( {} );
			expect( getPriorityWarnings( rank( [ anySubscription, purchaseOnly ] ) ) ).toHaveProperty( '1' );
			expect(
				getPriorityWarnings(
					rank( [
						{ ...purchaseOnly, id: 1 },
						{ ...anySubscription, id: 2 },
					] )
				)
			).toHaveProperty( '1' );
		} );

		it( 'stays quiet about a purchase rule that names no product, which no reader can hold', () => {
			const emptyPurchase = withRules( paidGate( 2 ), [ [ purchaseRule( [] ) ] ] );

			expect( getPriorityWarnings( rank( [ paidGate( 1 ), emptyPurchase ] ) ) ).toEqual( {} );
		} );

		it( 'warns when the higher gate names no products at all', () => {
			const domainGate = {
				...paidGate( 1 ),
				custom_access: { active: true, access_rules: [ [ { slug: 'email_domain', value: 'example.com' } ] ] },
			};

			expect( getPriorityWarnings( rank( [ domainGate, paidGate( 2 ) ] ) ) ).toEqual( { 1: lockoutWarning( 'Paid 2' ) } );
		} );
	} );
} );

describe( 'gate toolbar filters', () => {
	const gate = ( id, overrides = {} ) => ( { id, title: `Gate ${ id }`, status: 'publish', ...overrides } );
	const ids = gates => gates.map( ( { id } ) => id );
	const noMeter = { enabled: false };
	const paid = { active: true, access_rules: [ [ { slug: 'subscription' } ] ], metering: noMeter };

	it( 'returns every gate, in order, with nothing chosen', () => {
		expect( ids( filterGates( [ gate( 2 ), gate( 1 ) ], {} ) ) ).toEqual( [ 2, 1 ] );
	} );

	it( 'searches decoded titles, ignoring case and outer spaces', () => {
		const gates = [ gate( 1, { title: 'Sport &amp; Culture' } ), gate( 2, { title: 'News' } ) ];
		expect( ids( filterGates( gates, { search: ' sport & ' } ) ) ).toEqual( [ 1 ] );
	} );

	it( 'treats every unpublished status as inactive', () => {
		const gates = [ gate( 1 ), gate( 2, { status: 'draft' } ), gate( 3, { status: 'pending' } ) ];
		expect( ids( filterGates( gates, { status: 'active' } ) ) ).toEqual( [ 1 ] );
		expect( ids( filterGates( gates, { status: 'inactive' } ) ) ).toEqual( [ 2, 3 ] );
	} );

	it( 'lists a gate with both access types under each', () => {
		const gates = [
			gate( 1, { registration: { active: true }, custom_access: paid } ),
			gate( 2, { registration: { active: true } } ),
			gate( 3, { custom_access: paid } ),
		];
		expect( ids( filterGates( gates, { access: 'registered' } ) ) ).toEqual( [ 1, 2 ] );
		expect( ids( filterGates( gates, { access: 'paid' } ) ) ).toEqual( [ 1, 3 ] );
	} );

	it( 'matches the Paid Access column: a meter counts, an empty switched-on section does not', () => {
		const gates = [
			gate( 1, { custom_access: { active: true, access_rules: [], metering: { enabled: true } } } ),
			gate( 2, { custom_access: { active: true, access_rules: [], metering: noMeter } } ),
			gate( 3, { custom_access: { active: false, access_rules: [ [ { slug: 'subscription' } ] ], metering: noMeter } } ),
		];
		expect( ids( filterGates( gates, { access: 'paid' } ) ) ).toEqual( [ 1 ] );
	} );

	it( 'offers only values that match some gates but not all', () => {
		expect( getUsefulGateFilterValues( [ gate( 1 ), gate( 2 ) ], 'status' ) ).toEqual( [] );
		expect( getUsefulGateFilterValues( [ gate( 1 ), gate( 2, { status: 'draft' } ) ], 'status' ) ).toEqual( [ 'active', 'inactive' ] );
		expect(
			getUsefulGateFilterValues(
				[ gate( 1, { registration: { active: true }, custom_access: paid } ), gate( 2, { registration: { active: true } } ) ],
				'access'
			)
		).toEqual( [ 'paid' ] );
	} );
} );

describe( 'getContentRuleConfig', () => {
	afterEach( () => {
		delete window.newspackAudienceContentGates;
	} );

	it( 'prefers the available config, falls back to the extra one, and returns undefined for unknown slugs', () => {
		window.newspackAudienceContentGates = {
			available_content_rules: { category: { name: 'Categories', default: [] }, both: { name: 'Offered', default: [] } },
			extra_content_rules: { np_section: { name: 'Sections', default: [] }, both: { name: 'Extra', default: [] } },
		};
		expect( getContentRuleConfig( 'category' ).name ).toBe( 'Categories' );
		expect( getContentRuleConfig( 'both' ).name ).toBe( 'Offered' );
		expect( getContentRuleConfig( 'np_section' ).name ).toBe( 'Sections' );
		expect( getContentRuleConfig( 'nope' ) ).toBeUndefined();
	} );

	it( 'tolerates missing config maps', () => {
		window.newspackAudienceContentGates = {};
		expect( getContentRuleConfig( 'category' ) ).toBeUndefined();
	} );
} );
