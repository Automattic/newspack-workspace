/**
 * Internal dependencies
 */
import { getGateRuleWarnings } from './gate-rule-warnings';

const NOBODY = 'Rule grants access to nobody';
const PASSES = 'Rule lets readers through';

const LIBRARY = { value: 12, label: 'City Library' };
const RULELESS = { value: 34, label: 'State University', grants_nobody: true };
const options = { institution: [ LIBRARY, RULELESS ] };

const gateWith = ( ...groups ) => ( {
	id: 1,
	status: 'publish',
	registration: { active: false, access_rules: [] },
	custom_access: { active: true, access_rules: groups },
} );
const institutions = value => [ { slug: 'institution', value } ];
const purchase = value => [ { slug: 'one_time_purchase', value: { product_ids: [ 5 ], duration_value: 0, duration_unit: 'forever', ...value } } ];
const labels = gate => getGateRuleWarnings( gate, options ).map( ( { label } ) => label );

describe( 'getGateRuleWarnings', () => {
	beforeEach( () => {
		window.newspackAudienceContentGates = {
			available_access_rules: {
				subscription: { name: 'Active subscription', has_options: true },
				institution: { name: 'Institutional access', has_options: true, requires_value: true, supports_anonymous: true },
				one_time_purchase: { name: 'One-time purchase', has_options: true },
				email_domain: { name: 'Whitelisted email domain', has_options: false, requires_value: true, empty_grants_access: true },
				reader_data: { name: 'Reader data', has_options: false, requires_value: true, empty_grants_access: true, trusted_keys: [ 'org' ] },
				esp_list: { name: 'ESP list', has_options: true, empty_denies_access: true },
				age: { name: 'Age', is_range: true, requires_value: true, empty_grants_access: true },
			},
		};
	} );

	it( 'warns on an institution rule only when none of its institutions can match a reader', () => {
		const deleted = 99;
		expect( labels( gateWith( institutions( [ 34, deleted ] ) ) ) ).toEqual( [ NOBODY ] );
		expect( labels( gateWith( institutions( [] ) ) ) ).toEqual( [ NOBODY ] );
		// Stored IDs can be strings.
		expect( labels( gateWith( institutions( [ '12', 34, deleted ] ) ) ) ).toEqual( [] );
	} );

	// The page-load list lacks institutions added since, so only a fetched one shows an ID is gone.
	it( 'does not judge the institutions named until the current list arrives', () => {
		expect( getGateRuleWarnings( gateWith( institutions( [ 34 ] ) ), {} ) ).toEqual( [] );
		expect( getGateRuleWarnings( gateWith( institutions( [] ) ), {} ) ).toHaveLength( 1 );
	} );

	it( 'sends the publisher to the institution when that is what lacks rules', () => {
		expect( getGateRuleWarnings( gateWith( institutions( [ 34 ] ) ), options )[ 0 ].tooltip ).toContain( 'Add access rules to the institutions' );
		expect( getGateRuleWarnings( gateWith( institutions( [] ) ), options )[ 0 ].tooltip ).toContain( 'Edit the gate' );
	} );

	it.each( [
		[ 'an integration field with nothing chosen', [ { slug: 'esp_list', value: [] } ] ],
		[ 'free text on a rule that takes a list', [ { slug: 'subscription', value: 'gold' } ] ],
		[ 'a list on the email domain rule, which takes text', [ { slug: 'email_domain', value: [ 'example.com' ] } ] ],
		[ 'a list on the reader data rule, which takes text', [ { slug: 'reader_data', value: [ 'org=uni' ] } ] ],
		[ 'a reader data item that is not key=value', [ { slug: 'reader_data', value: 'org=uni; staff' } ] ],
		[ 'reader data the browser can also set', [ { slug: 'reader_data', value: 'nickname=x' } ] ],
		[ 'a range whose minimum is above its maximum', [ { slug: 'age', value: { min: 9, max: 1 } } ] ],
		[ 'a purchase rule naming no product', purchase( { product_ids: [] } ) ],
		[ 'a purchase rule with an unknown duration', purchase( { duration_unit: 'years' } ) ],
		[ 'a purchase rule lasting no time', purchase( { duration_unit: 'days' } ) ],
	] )( 'warns that %s grants nobody', ( _description, group ) => {
		expect( labels( gateWith( group ) ) ).toEqual( [ NOBODY ] );
	} );

	it( 'warns on a rule the site doesn’t register, naming it by its slug', () => {
		const [ warning, ...rest ] = getGateRuleWarnings( gateWith( [ { slug: 'esp_field', value: 'x' } ] ), options );

		expect( rest ).toEqual( [] );
		expect( warning.label ).toBe( PASSES );
		expect( warning.tooltip ).toContain( '“esp_field”' );
	} );

	it( 'warns on an empty value that lets readers through, and on an empty group', () => {
		expect( labels( gateWith( [ { slug: 'email_domain', value: '' } ] ) ) ).toEqual( [ PASSES ] );
		expect( labels( gateWith( [ { slug: 'reader_data', value: ' ; ' } ] ) ) ).toEqual( [ PASSES ] );
		expect( labels( gateWith( institutions( [ 12 ] ), [] ) ) ).toEqual( [ PASSES ] );
	} );

	it( 'stays quiet about usable rules, a subscription naming no product included', () => {
		expect(
			labels(
				gateWith(
					institutions( [ 12 ] ),
					[ { slug: 'subscription', value: [] } ],
					// The server still matches text stored on an integration field that takes a list.
					[ { slug: 'esp_list', value: 'gold' } ],
					// The picker can't list every product a purchase matches, so an unlisted ID proves nothing.
					purchase( { product_ids: [ 777 ] } ),
					[ { slug: 'email_domain', value: 'example.com' } ],
					[ { slug: 'reader_data', value: ' org = a=b ;' } ],
					[ { slug: 'age', value: { min: 18 } } ]
				)
			)
		).toEqual( [] );
	} );

	it( 'puts rules with the same problem in one warning, and different problems in two', () => {
		const warnings = getGateRuleWarnings(
			gateWith( institutions( [ 34 ] ), purchase( { product_ids: [] } ), [ { slug: 'esp_field', value: 'x' } ] ),
			options
		);

		expect( warnings.map( ( { label } ) => label ) ).toEqual( [ NOBODY, PASSES ] );
		expect( warnings[ 0 ].tooltip ).toContain( '“Institutional access”' );
		expect( warnings[ 0 ].tooltip ).toContain( '“One-time purchase”' );
	} );

	it( 'reads only rules in force: published gates, and sections that are on', () => {
		const dead = [ institutions( [ 34 ] ) ];
		const gate = gateWith( ...dead );

		expect( labels( { ...gate, status: 'draft' } ) ).toEqual( [] );
		expect( labels( { ...gate, custom_access: { active: false, access_rules: dead } } ) ).toEqual( [] );
	} );

	// The server drops these groups for a signed-out visitor, so what passes readers under
	// Paid Access lets nobody skip registration here.
	it.each( [
		[ 'a rule-less institution', institutions( [ 34 ] ) ],
		[ 'an unregistered rule', [ { slug: 'esp_field', value: 'x' } ] ],
		[ 'a rule that can’t judge signed-out visitors', [ { slug: 'email_domain', value: 'example.com' } ] ],
		[ 'an empty group', [] ],
	] )( 'says %s under Registered Access lets nobody skip registration', ( _description, group ) => {
		const warnings = getGateRuleWarnings( { ...gateWith(), registration: { active: true, access_rules: [ group ] } }, options );

		expect( warnings ).toEqual( [ { label: NOBODY, tooltip: expect.stringContaining( 'skip registration' ) } ] );
	} );
} );
