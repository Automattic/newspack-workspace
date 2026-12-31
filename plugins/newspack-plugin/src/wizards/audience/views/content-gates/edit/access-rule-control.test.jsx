/**
 * External dependencies
 */
import { render, screen, fireEvent, waitFor, within, act } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import AccessRuleControl from './access-rule-control';
import { INSTITUTION_RULE_SLUG, invalidateAccessRuleOptions } from '../../../../../content-gate/access-rule-option-sources';
import registerWizardStore, { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// The control dispatches notices through the wizard store, which registers on demand.
// `@wordpress/data` itself is left real — `@wordpress/components` needs it — and the
// guard keeps a second suite in the same worker from re-registering.
if ( ! select( WIZARD_STORE_NAMESPACE ) ) {
	registerWizardStore();
}

// FormTokenField scrolls the auto-selected suggestion into view, which jsdom has no
// implementation for.
Element.prototype.scrollIntoView = jest.fn();

/**
 * Three subscription products sharing a display name, plus one that doesn't. This is the
 * shape that made the picker ambiguous: on real sites the same name is reused across
 * legacy and current product tiers.
 */
const DUPLICATE_NAME_PRODUCTS = [
	{ value: 188250, label: 'Annual' },
	{ value: 200014, label: 'Annual' },
	{ value: 205482, label: 'Annual' },
	{ value: 300000, label: 'Monthly' },
];

const renderControl = ( { slug = 'subscription', name = 'Active subscription', options, value, onChange } ) => {
	window.newspackAudienceContentGates = {
		available_access_rules: {
			[ slug ]: { name, options },
		},
	};
	return render( <AccessRuleControl slug={ slug } value={ value } onChange={ onChange } /> );
};

describe( 'AccessRuleControl option picker', () => {
	it( 'labels each selected option with its ID so same-named products are distinguishable', () => {
		renderControl( {
			options: DUPLICATE_NAME_PRODUCTS,
			value: [ 188250, 205482 ],
			onChange: jest.fn(),
		} );

		expect( screen.getByText( 'Annual (#188250)' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Annual (#205482)' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Annual (#200014)' ) ).not.toBeInTheDocument();
	} );

	it( 'removes only the product whose token was removed, not every product sharing its name', () => {
		const onChange = jest.fn();
		renderControl( {
			options: DUPLICATE_NAME_PRODUCTS,
			value: [ 188250, 200014, 205482 ],
			onChange,
		} );

		// Every token's remove button carries the same generic label, so reach it through
		// the token that names the product being removed.
		const token = screen.getByText( 'Annual (#200014)' ).closest( '.components-form-token-field__token' );
		fireEvent.click( within( token ).getByRole( 'button' ) );

		expect( onChange ).toHaveBeenCalledWith( [ 188250, 205482 ] );
	} );

	it( 'suggests a product when its ID is typed', () => {
		renderControl( {
			options: DUPLICATE_NAME_PRODUCTS,
			value: [],
			onChange: jest.fn(),
		} );

		const input = screen.getByRole( 'combobox' );
		fireEvent.focus( input );
		fireEvent.change( input, { target: { value: '205482' } } );

		const suggestions = screen.getAllByRole( 'option' ).map( option => option.textContent );
		expect( suggestions ).toEqual( [ 'Annual (#205482)' ] );
	} );

	it( 'selects the highlighted suggestion when a product name is typed and Enter pressed', () => {
		// A typed name is not a token — tokens carry the ID — so without an auto-selected
		// first match Enter falls through to the input validator, which rejects it and
		// renders nothing. From the keyboard the field appeared to do nothing at all.
		const onChange = jest.fn();
		renderControl( {
			options: DUPLICATE_NAME_PRODUCTS,
			value: [],
			onChange,
		} );

		const input = screen.getByRole( 'combobox' );
		fireEvent.focus( input );
		fireEvent.change( input, { target: { value: 'Monthly' } } );
		fireEvent.keyDown( input, { keyCode: 13 } );

		expect( onChange ).toHaveBeenCalledWith( [ 300000 ] );
	} );

	it( 'shows a stored product no option describes, cautions about it, and keeps it through an unrelated edit', () => {
		// An option list cannot describe every product a rule still matches, such as one
		// that is no longer a subscription. The token must not read as safe to delete.
		const onChange = jest.fn();
		renderControl( {
			options: DUPLICATE_NAME_PRODUCTS,
			value: [ 188250, 999999 ],
			onChange,
		} );

		expect( screen.getByText( '(product not listed) (#999999)' ) ).toBeInTheDocument();
		// By role, not by text: the caution is also spoken, and `speak()` leaves a copy of
		// it in its live region for the rest of the suite.
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( /still checked when access is evaluated/ );

		const token = screen.getByText( 'Annual (#188250)' ).closest( '.components-form-token-field__token' );
		fireEvent.click( within( token ).getByRole( 'button' ) );

		expect( onChange ).toHaveBeenCalledWith( [ 999999 ] );
	} );

	it( 'falls back to a free-text control when the rule has no options', () => {
		renderControl( { options: [], value: 'example.com', onChange: jest.fn() } );

		expect( screen.getByDisplayValue( 'example.com' ) ).toBeInTheDocument();
	} );
} );

describe( 'AccessRuleControl, a rule whose options are fetched', () => {
	const PRODUCTS = [
		{ value: 111, label: 'Day pass' },
		{ value: 222, label: 'Archive pass' },
		{ value: 223, label: 'Archive pass - Week' },
	];

	/**
	 * Answers like the options route: names the products asked for, or offers the ones
	 * whose name holds the search.
	 */
	const answerLikeTheRoute = ( { path } ) => {
		const query = new URL( path, 'https://example.test' ).searchParams;
		const included = [ ...query.entries() ].filter( ( [ key ] ) => key.startsWith( 'include' ) ).map( ( [ , id ] ) => Number( id ) );
		const options = included.length
			? PRODUCTS.filter( option => included.includes( option.value ) )
			: PRODUCTS.filter( option => option.label.toLowerCase().includes( query.get( 'search' ) ) );
		// An empty search offers the first option only, so anything else has to be searched for.
		return Promise.resolve( { options: included.length || query.get( 'search' ) ? options : options.slice( 0, 1 ), has_more: false } );
	};

	const renderOneTimePurchase = ( value, onChange = jest.fn() ) => {
		window.newspackAudienceContentGates = {
			available_access_rules: {
				one_time_purchase: { name: 'One-time purchase', has_options: true, has_remote_options: true },
			},
		};
		render( <AccessRuleControl slug="one_time_purchase" value={ value } onChange={ onChange } /> );
		return onChange;
	};

	beforeEach( () => {
		// Answers are kept for the app's lifetime, so each case starts without any.
		invalidateAccessRuleOptions( 'one_time_purchase' );
		apiFetch.mockReset();
		apiFetch.mockImplementation( answerLikeTheRoute );
	} );

	// The rule a gate saved before the picker searched: its products, a variation among
	// them, keep their names, and an edit writes back the same IDs.
	it( 'names the products a saved rule holds, and keeps their IDs when one is added by search', async () => {
		const saved = { product_ids: [ 111, 223, 999999 ], duration_value: 30, duration_unit: 'days' };
		const onChange = renderOneTimePurchase( saved );

		expect( await screen.findByText( 'Day pass (#111)' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Archive pass - Week (#223)' ) ).toBeInTheDocument();
		expect( screen.getByText( '(product not listed) (#999999)' ) ).toBeInTheDocument();

		const input = screen.getAllByRole( 'combobox' )[ 0 ];
		fireEvent.change( input, { target: { value: 'archive' } } );
		fireEvent.click( await screen.findByRole( 'option', { name: 'Archive pass (#222)' } ) );

		expect( onChange ).toHaveBeenCalledWith( { ...saved, product_ids: [ 111, 223, 999999, 222 ] } );
	} );

	it( 'says when the names could not be loaded, without calling the stored products "not listed"', async () => {
		apiFetch.mockRejectedValue( new Error( 'Network error' ) );

		renderOneTimePurchase( { product_ids: [ 111 ], duration_value: 0, duration_unit: 'forever' } );

		expect( await screen.findByRole( 'note' ) ).toHaveTextContent( /Failed to load options/ );
		await waitFor( () => expect( screen.getByText( '(name not loaded) (#111)' ) ).toBeInTheDocument() );
		expect( screen.getAllByRole( 'note' ) ).toHaveLength( 1 );
	} );

	// The field empties its input after a pick without saying so, and the list has to
	// follow it back to the first options.
	it( 'says when there are more options than it shows, for a search and again once a pick empties the field', async () => {
		apiFetch.mockResolvedValue( { options: PRODUCTS, has_more: true } );
		renderOneTimePurchase( { product_ids: [], duration_value: 0, duration_unit: 'forever' } );

		fireEvent.change( screen.getAllByRole( 'combobox' )[ 0 ], { target: { value: 'pass' } } );
		expect( await screen.findByRole( 'note' ) ).toHaveTextContent( /Showing the first matches/ );

		fireEvent.click( screen.getByRole( 'option', { name: 'Day pass (#111)' } ) );
		await waitFor( () => expect( screen.getByRole( 'note' ) ).toHaveTextContent( /Showing the first options/ ) );
	} );

	// The server matches names, and the field filters what it is given by the whole token,
	// ID included. An option already fetched stays on offer while the publisher types on.
	it( 'keeps offering a fetched option while the text typed goes past what the server matches', async () => {
		renderOneTimePurchase( { product_ids: [], duration_value: 0, duration_unit: 'forever' } );
		const input = screen.getAllByRole( 'combobox' )[ 0 ];

		fireEvent.change( input, { target: { value: 'archive' } } );
		await screen.findByRole( 'option', { name: 'Archive pass - Week (#223)' } );
		fireEvent.change( input, { target: { value: 'week (#22' } } );
		await waitFor( () => expect( apiFetch.mock.calls.some( ( [ { path } ] ) => path.includes( 'week' ) ) ).toBe( true ) );

		expect( screen.getByRole( 'option', { name: 'Archive pass - Week (#223)' } ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Searching…' ) ).not.toBeInTheDocument();
	} );
} );

describe( 'AccessRuleControl suggestion cap', () => {
	it( 'offers every option on focus, past the field default of 100', async () => {
		const manyProducts = Array.from( { length: 105 }, ( _, i ) => ( { value: i + 1, label: `Product ${ i + 1 }` } ) );
		renderControl( { options: manyProducts, value: [], onChange: jest.fn() } );

		const input = await screen.findByRole( 'combobox' );
		// A real focus, not a synthetic event: `__experimentalExpandOnFocus` only expands
		// when the input is the document's active element.
		act( () => input.focus() );

		// Cut to 100, the rest read to a publisher as not existing — the list on focus is
		// unfiltered, so nothing they could type would be ranked in front of the cap.
		const suggestions = await screen.findAllByRole( 'option' );
		expect( suggestions ).toHaveLength( manyProducts.length );
		expect( suggestions[ 104 ] ).toHaveTextContent( 'Product 105 (#105)' );
	} );
} );

describe( 'AccessRuleControl, a rule whose value would let everyone through', () => {
	const renderRule = ( slug, config, value ) => {
		window.newspackAudienceContentGates = { available_access_rules: { [ slug ]: config } };
		return render( <AccessRuleControl slug={ slug } value={ value } onChange={ jest.fn() } /> );
	};

	beforeEach( () => {
		invalidateAccessRuleOptions( INSTITUTION_RULE_SLUG );
		apiFetch.mockResolvedValue( [] );
	} );

	it( 'names a stored value the picker cannot show, instead of rendering as an empty selection', () => {
		// A legacy string on an options-backed rule denies every reader, but the picker can
		// hold no token for it — so on its own it would read as "no constraint", and an
		// editor who ends the edit here writes `[]` over it and opens the gate.
		renderRule( 'institution', { name: 'Institutional access', has_options: true, options: [] }, 'Springfield University' );

		expect( screen.getByText( /Springfield University/ ) ).toHaveTextContent( 'grants no access' );
	} );

	it( 'disables the picker and says why when the rule has nothing to select and nothing selected', async () => {
		// The seeded default is an empty array, so an interactive picker with no options
		// offers exactly one expressible answer — and it is the one that stops the rule
		// describing anybody.
		renderRule( 'institution', { name: 'Institutional access', has_options: true, requires_value: true, options: [] }, [] );

		expect( await screen.findByText( /matches no reader/ ) ).toBeInTheDocument();
		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
		// And the reason is tied to the field. A disabled control is out of the tab order,
		// so an adjacent paragraph the field does not point at reaches nobody arriving by
		// keyboard.
		expect( screen.getByRole( 'group' ) ).toHaveAttribute( 'aria-describedby', screen.getByRole( 'note' ).id );
	} );

	it( 'says nothing about an unconfigured rule while it still names something', async () => {
		// The institutions a rule names can be deleted after it is saved. The value is
		// then populated, and disabling the field would leave deleting the whole rule as
		// the only way to clear the stale tokens.
		renderRule( 'institution', { name: 'Institutional access', has_options: true, requires_value: true, options: [] }, [ 12 ] );

		expect( await screen.findByText( '(institution not listed) (#12)' ) ).toBeInTheDocument();
		expect( screen.queryByText( /matches no reader/ ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'combobox' ) ).not.toBeDisabled();
	} );

	it( 'tells a blank free-text integration field that it matches no reader', () => {
		renderRule( 'esp__CITY', { name: 'City', has_options: false, empty_denies_access: true }, '' );

		expect( screen.getByText( /matches no reader/ ) ).toBeInTheDocument();
	} );

	it( 'tells a free-text rule left blank that it grants everyone, not that it matches nobody', async () => {
		// The two rules that need a value disagree about what happens without one, and the
		// caution is where an editor learns which symptom to look for.
		renderRule( 'email_domain', { name: 'Whitelisted email domain', has_options: false, empty_grants_access: true, requires_value: true }, '' );

		expect( await screen.findByText( /grants access to everyone/ ) ).toBeInTheDocument();
	} );

	it( 'keeps the picker for a rule that still constrains when empty, and for one with nothing to select', () => {
		// `subscription` naming no product requires any active subscription, so an empty
		// value is a configuration a publisher chooses. It has no options source either, so
		// a shop with no products yet is where the control used to fall through to free
		// text — which writes a string over a value that must be an array of IDs.
		renderRule( 'subscription', { name: 'Active subscription', has_options: true, options: [] }, [] );

		expect( screen.getByRole( 'combobox' ) ).not.toBeDisabled();
		expect( screen.queryByText( /matches no reader/ ) ).not.toBeInTheDocument();
		expect( screen.queryByText( /grants access to everyone/ ) ).not.toBeInTheDocument();
	} );
} );

describe( 'AccessRuleControl reader data rule', () => {
	const renderReaderData = ( value, onChange = jest.fn() ) => {
		window.newspackAudienceContentGates = {
			available_access_rules: { reader_data: { name: 'Reader data', has_options: false, trusted_keys: [ 'plan' ] } },
		};
		render( <AccessRuleControl slug="reader_data" value={ value } onChange={ onChange } /> );
		return onChange;
	};

	it( 'says a key the browser can also set matches no reader, and still lets the value change', () => {
		const onChange = renderReaderData( 'utm_source=x' );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( /The browser can also set utm_source, so this rule matches no reader/ );
		fireEvent.change( screen.getByRole( 'textbox' ), { target: { value: 'utm_source=y' } } );
		expect( onChange ).toHaveBeenCalledWith( 'utm_source=y' );
	} );

	it( 'says nothing about a key the server sets', () => {
		renderReaderData( 'plan=x' );

		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );
} );

describe( 'AccessRuleControl untrusted boolean field', () => {
	it( 'says the field matches no reader even though it has no control', () => {
		window.newspackAudienceContentGates = {
			available_access_rules: { flag: { name: 'Flag', is_boolean: true, is_untrusted: true } },
		};
		render( <AccessRuleControl slug="flag" value={ true } onChange={ jest.fn() } /> );

		expect( screen.getByText( /can also set this field’s value, so this rule matches no reader/ ) ).toBeInTheDocument();
	} );
} );
