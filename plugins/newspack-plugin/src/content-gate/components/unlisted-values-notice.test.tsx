/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * WordPress dependencies.
 */
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies.
 */
import UnlistedValuesNotice from './unlisted-values-notice';
import OneTimePurchaseRuleControl from './one-time-purchase-rule-control';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

// The one-time purchase picker fetches the names of the values it holds: the route names
// 188250 and cannot name 999999.
jest.mock( '../access-rule-option-sources', () => ( {
	OPTIONS_PER_PAGE: 20,
	nameAccessRuleValues: () => Promise.resolve(),
	getNamedAccessRuleOption: ( _slug: string, value: string ) => ( '188250' === String( value ) ? { value: 188250, label: 'Annual' } : null ),
	searchAccessRuleOptions: () => Promise.resolve( { options: [], hasMore: false } ),
	onAccessRuleOptionsInvalidated: () => () => {},
} ) );

const OPTIONS = [ { value: 188250, label: 'Annual' } ];

const renderOneTimePurchase = ( productIds: number[] ) =>
	render(
		<OneTimePurchaseRuleControl
			value={ { product_ids: productIds, duration_value: 0, duration_unit: 'forever' } }
			onChange={ () => {} }
			productsLabel="Products"
		/>
	);

describe( 'the caution for values no option describes', () => {
	// First, because the announcement happens once for the page and the later cases
	// mount the caution too.
	it( 'is spoken once, not again each time a picker remounts', () => {
		// The block editor's inspector unmounts on deselection, and `@wordpress/a11y`
		// forces a repeat rather than absorbing it — it appends a non-breaking space to a
		// message matching the previous one — so announcing on mount read the whole
		// paragraph out again every time a publisher clicked between two blocks.
		renderOneTimePurchase( [ 188250, 999999 ] ).unmount();
		renderOneTimePurchase( [ 188250, 999999 ] );

		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( expect.stringContaining( 'not listed' ), 'polite' );
	} );

	it( 'is a note, and appears only while a stored value has no option', () => {
		const { rerender } = render( <UnlistedValuesNotice slug="subscription" options={ OPTIONS } value={ [ 188250, 999999 ] } /> );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( /removing one widens who this gate lets in/ );

		rerender( <UnlistedValuesNotice slug="subscription" options={ OPTIONS } value={ [ 188250 ] } /> );

		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );

	it( 'is spoken again for a second rule, whose caution says something the first did not', () => {
		// The wording names what that rule's picker can fail to list — a deleted
		// institution, a product that is no longer a subscription — so suppressing the
		// second one would leave a screen reader with the wrong cause.
		( speak as jest.Mock ).mockClear();

		render( <UnlistedValuesNotice slug="institution" options={ OPTIONS } value={ [ 188250, 999999 ] } /> );

		expect( speak ).toHaveBeenCalledWith( expect.stringContaining( 'institution that was deleted or unpublished' ), 'polite' );
	} );

	it( 'reaches the one-time purchase picker', () => {
		// A one-time purchase matches past orders for a trashed product, which the option
		// list cannot describe, so the token needs the caution here too.
		renderOneTimePurchase( [ 188250, 999999 ] );

		expect( screen.getByRole( 'note' ) ).toBeInTheDocument();
	} );
} );
