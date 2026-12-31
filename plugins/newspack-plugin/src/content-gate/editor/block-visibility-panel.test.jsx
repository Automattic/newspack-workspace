/**
 * The inspector panel's copy of the option pickers. The attribute-registration filter is
 * covered separately in `block-visibility.test.ts`, which mocks `@wordpress/components`
 * away; this suite renders the real controls instead.
 */

/**
 * External dependencies
 */
import { cleanup, render, screen, fireEvent, waitFor, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { INSTITUTION_RULE_SLUG, invalidateAccessRuleOptions } from '../access-rule-option-sources';

const registeredFilters = {};

// FormTokenField scrolls the highlighted suggestion into view, which jsdom has no
// implementation for.
Element.prototype.scrollIntoView = jest.fn();

jest.mock( '@wordpress/hooks', () => ( {
	addFilter: ( _hook, namespace, callback ) => {
		registeredFilters[ namespace ] = callback;
	},
} ) );
// `@wordpress/components` reads `observableMap` from compose, so keep the real module
// and override only the HOC wrapper, whose display-name plumbing the panel doesn't need.
jest.mock( '@wordpress/compose', () => ( { ...jest.requireActual( '@wordpress/compose' ), createHigherOrderComponent: fn => fn } ) );
jest.mock( '@wordpress/block-editor', () => ( { InspectorControls: ( { children } ) => children } ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => {
	const actual = jest.requireActual( '@wordpress/a11y' );
	return { ...actual, speak: jest.fn( actual.speak ) };
} );

/**
 * Three products sharing a display name, as sites end up with when a name is reused
 * across legacy and current product tiers.
 */
const DUPLICATE_NAME_PRODUCTS = [
	{ value: 188250, label: 'Annual' },
	{ value: 200014, label: 'Annual' },
	{ value: 205482, label: 'Annual' },
];

window.newspackBlockVisibility = {
	target_blocks: [ 'core/group' ],
	available_gates: [
		{ id: 12, title: 'Members only' },
		{ id: 34, title: 'Members only' },
	],
	available_access_rules: {
		subscription: { name: 'Active subscription', description: '', default: [], options: DUPLICATE_NAME_PRODUCTS },
		flag_untrusted: { name: 'Flag field', description: '', default: true, is_boolean: true, is_untrusted: true },
		reader_data: { name: 'Reader data', description: '', default: '', has_options: false, trusted_keys: [ 'plan' ] },
		// A rule whose options are fetched as the publisher types, not localised.
		institution: {
			name: 'Institutional access',
			description: '',
			default: [],
			has_options: true,
			has_remote_options: true,
			requires_value: true,
		},
		// Rules that declare options and have none to offer on this site.
		needs_a_value: { name: 'Needs a value', description: '', default: [], has_options: true, requires_value: true, options: [] },
		constrains_when_empty: { name: 'Constrains when empty', description: '', default: [], has_options: true, options: [] },
		email_domain: { name: 'Whitelisted email domain', description: '', default: '', has_options: false, options: [] },
	},
};

require( './block-visibility' );

const BlockEditWithPanel = registeredFilters[ 'newspack-plugin/block-visibility/inspector' ]( () => null );

const renderPanel = attributes => {
	const setAttributes = jest.fn();
	render( <BlockEditWithPanel name="core/group" attributes={ attributes } setAttributes={ setAttributes } /> );
	return setAttributes;
};

const removeToken = label => {
	const token = screen.getByText( label ).closest( '.components-form-token-field__token' );
	fireEvent.click( within( token ).getByRole( 'button' ) );
};

describe( 'block visibility panel, gate picker', () => {
	it( 'identifies same-named gates by ID, and removes only the one whose token was removed', () => {
		const setAttributes = renderPanel( { newspackAccessControlMode: 'gate', newspackAccessControlGateIds: [ 12, 34 ] } );

		expect( screen.getByText( 'Members only (#12)' ) ).toBeInTheDocument();

		removeToken( 'Members only (#12)' );

		expect( setAttributes ).toHaveBeenCalledWith( { newspackAccessControlGateIds: [ 34 ] } );
	} );

	it( 'keeps a gate no option describes, and stores it as an integer', () => {
		// The attribute is declared as integers, so the string a preserved token carries
		// has to be coerced on the way back out.
		const setAttributes = renderPanel( { newspackAccessControlMode: 'gate', newspackAccessControlGateIds: [ 12, '99' ] } );

		expect( screen.getByText( '(gate not listed) (#99)' ) ).toBeInTheDocument();

		removeToken( 'Members only (#12)' );

		expect( setAttributes ).toHaveBeenCalledWith( { newspackAccessControlGateIds: [ 99 ] } );
	} );
} );

describe( 'block visibility panel, access rule picker', () => {
	const renderSubscriptionRule = value =>
		renderPanel( {
			newspackAccessControlMode: 'custom',
			newspackAccessControlRules: { custom_access: { active: true, access_rules: [ [ { slug: 'subscription', value } ] ] } },
		} );

	it( 'removes only the product whose token was removed, not every product sharing its name', () => {
		const setAttributes = renderSubscriptionRule( [ 188250, 200014, 205482 ] );

		removeToken( 'Annual (#200014)' );

		expect( setAttributes ).toHaveBeenCalledWith(
			expect.objectContaining( {
				newspackAccessControlRules: expect.objectContaining( {
					custom_access: expect.objectContaining( { access_rules: [ [ { slug: 'subscription', value: [ 188250, 205482 ] } ] ] } ),
				} ),
			} )
		);
	} );

	it( 'cautions that a value no option describes is still granting access', () => {
		// The token reads like a stale entry, and removing it widens the gate — an empty
		// value list applies no filter at all.
		renderSubscriptionRule( [ 188250, 999999 ] );

		expect( screen.getByText( '(product not listed) (#999999)' ) ).toBeInTheDocument();
		// By role, not by text: the caution is also spoken, and `speak()` leaves a copy
		// of it in its live region for the rest of the suite.
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( /still checked when access is evaluated/ );
	} );

	it( 'gives no caution when every value resolves', () => {
		renderSubscriptionRule( [ 188250 ] );

		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );
} );

/**
 * The control branches on the rule's `has_options` declaration, never on how many options
 * happen to be loaded. Branching on the loaded list is what let a gate on a site with no
 * institutions published render a free-text box, so an editor could type a name into a
 * rule whose value must be an array of IDs, and that value granted access to everyone.
 */
describe( 'block visibility panel, which control a rule gets', () => {
	const renderRule = ( slug, value ) =>
		renderPanel( {
			newspackAccessControlMode: 'custom',
			newspackAccessControlRules: { custom_access: { active: true, access_rules: [ [ { slug, value } ] ] } },
		} );

	it( 'gives an options-backed rule the picker even when its option list is empty', () => {
		// Naming no option is a configuration a publisher may choose for this rule, so
		// the picker stays usable.
		renderRule( 'constrains_when_empty', [] );

		expect( screen.getByRole( 'combobox' ) ).toBeEnabled();
	} );

	it( 'takes the picker out of play when the rule needs a value it cannot offer', () => {
		// An interactive picker with no options offers one answer, and it is the one that
		// leaves the rule describing nobody.
		renderRule( 'needs_a_value', [] );

		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
	} );

	it( 'gives a rule that declares no options the free-text box', () => {
		renderRule( 'email_domain', 'example.test' );

		expect( screen.getByRole( 'textbox' ) ).toHaveValue( 'example.test' );
	} );

	it( 'names a stored value the picker cannot show', () => {
		// A legacy string denies every reader but holds no token, so without the notice
		// the control reads as an empty selection, and saving it writes `[]` over a value
		// that was failing closed.
		renderRule( 'subscription', 'Shelbyville University' );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( /Shelbyville University.*grants no access/ );
	} );
} );

describe( 'block visibility panel, a rule whose options are fetched', () => {
	const renderInstitutionRule = value =>
		renderPanel( {
			newspackAccessControlMode: 'custom',
			newspackAccessControlRules: { custom_access: { active: true, access_rules: [ [ { slug: 'institution', value } ] ] } },
		} );

	const INSTITUTIONS = [
		{ value: 12, label: 'City Library' },
		{ value: 34, label: 'State University' },
	];

	/**
	 * Answers like the options route: names the institutions asked for, or offers the
	 * ones whose name holds the search.
	 */
	const answerLikeTheRoute = ( { path } ) => {
		const query = new URL( path, 'https://example.test' ).searchParams;
		const included = [ ...query.entries() ].filter( ( [ key ] ) => key.startsWith( 'include' ) ).map( ( [ , id ] ) => Number( id ) );
		const options = included.length
			? INSTITUTIONS.filter( option => included.includes( option.value ) )
			: INSTITUTIONS.filter( option => option.label.toLowerCase().includes( query.get( 'search' ) ) );
		// An empty search offers the first option only, so anything else has to be searched for.
		return Promise.resolve( { options: included.length || query.get( 'search' ) ? options : options.slice( 0, 1 ), has_more: false } );
	};

	beforeEach( () => {
		// Answers are kept for the page's lifetime, so each case starts without any.
		invalidateAccessRuleOptions( INSTITUTION_RULE_SLUG );
		apiFetch.mockReset();
		apiFetch.mockImplementation( answerLikeTheRoute );
	} );

	it( 'names the stored values, and calls "not listed" only the one the server cannot name', async () => {
		renderInstitutionRule( [ 12, 99 ] );

		// Before the answer a value has a stand-in: "not listed" would invite removing it.
		expect( screen.getByText( 'Loading… (#99)' ) ).toBeInTheDocument();

		expect( await screen.findByText( 'City Library (#12)' ) ).toBeInTheDocument();
		expect( screen.getByText( '(institution not listed) (#99)' ) ).toBeInTheDocument();
	} );

	it( 'searches as the publisher types, and stores the option picked next to the ones already there', async () => {
		const setAttributes = renderInstitutionRule( [ 12 ] );
		await screen.findByText( 'City Library (#12)' );

		fireEvent.change( screen.getByRole( 'combobox' ), { target: { value: 'univ' } } );
		fireEvent.click( await screen.findByRole( 'option', { name: 'State University (#34)' } ) );

		expect( apiFetch ).toHaveBeenCalledWith( { path: expect.stringContaining( 'search=univ' ) } );
		expect( setAttributes ).toHaveBeenCalledWith(
			expect.objectContaining( {
				newspackAccessControlRules: expect.objectContaining( {
					custom_access: expect.objectContaining( { access_rules: [ [ { slug: 'institution', value: [ 12, 34 ] } ] ] } ),
				} ),
			} )
		);
	} );

	it( 'takes the picker out of play once the server says the rule has nothing to offer', async () => {
		apiFetch.mockResolvedValue( { options: [], has_more: false } );

		renderInstitutionRule( [] );

		// Usable until then: an unanswered request is not an empty list.
		expect( screen.getByRole( 'combobox' ) ).toBeEnabled();
		await waitFor( () => expect( screen.getByRole( 'combobox' ) ).toBeDisabled() );
	} );

	it( 'says when the names could not be loaded, without calling the stored values "not listed"', async () => {
		apiFetch.mockRejectedValue( new Error( 'Network error' ) );

		renderInstitutionRule( [ 12 ] );

		expect( await screen.findByRole( 'note' ) ).toHaveTextContent( /Failed to load options/ );
		await waitFor( () => expect( screen.getByText( '(name not loaded) (#12)' ) ).toBeInTheDocument() );
		expect( screen.getAllByRole( 'note' ) ).toHaveLength( 1 );

		// The inspector remounts on every block selection and asks again. While the
		// requests keep failing, the line is said once, not once per selection.
		cleanup();
		renderInstitutionRule( [ 12 ] );
		await screen.findByRole( 'note' );
		expect( speak.mock.calls.filter( ( [ message ] ) => /Failed to load options/.test( message ) ) ).toHaveLength( 1 );
	} );
} );

describe( 'block visibility panel, reader data rule', () => {
	const renderReaderData = value =>
		renderPanel( {
			newspackAccessControlMode: 'custom',
			newspackAccessControlRules: { custom_access: { active: true, access_rules: [ [ { slug: 'reader_data', value } ] ] } },
		} );

	it( 'says a key the browser can also set matches no reader', () => {
		renderReaderData( 'utm_source=x' );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( /The browser can also set utm_source, so this rule matches no reader/ );
	} );

	it( 'says nothing about a key the server sets', () => {
		renderReaderData( 'plan=x' );

		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );
} );

describe( 'block visibility panel, untrusted boolean field', () => {
	it( 'says the field matches no reader even though it has no control', () => {
		renderPanel( {
			newspackAccessControlMode: 'custom',
			newspackAccessControlRules: { custom_access: { active: true, access_rules: [ [ { slug: 'flag_untrusted', value: true } ] ] } },
		} );

		expect( screen.getByText( /can also set this field’s value, so this rule matches no reader/ ) ).toBeInTheDocument();
	} );
} );
