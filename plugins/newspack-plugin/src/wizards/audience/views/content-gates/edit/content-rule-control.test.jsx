/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

jest.mock( '@wordpress/api-fetch', () => jest.fn( () => Promise.resolve( [] ) ) );

// The module reads the rule configs through window as it renders.
window.newspackAudienceContentGates = {
	available_content_rules: {
		newsletters: { name: 'Lists', default: [], endpoint: 'newspack-newsletters/v1/lists', include_only: true },
	},
	extra_content_rules: { np_noresttax: { name: 'Private sections', default: [] } },
};
const ContentRuleControl = require( './content-rule-control' ).default;

describe( 'ContentRuleControl static summary', () => {
	it( 'prints term IDs without a request for a stored rule with no REST route', () => {
		const { container } = render(
			<ContentRuleControl slug="np_noresttax" value={ [ '3', '4' ] } exclusion={ false } onChange={ () => {} } isStatic />
		);
		expect( container.textContent ).toContain( 'Private sections include:' );
		expect( container.textContent ).toContain( '3, 4' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'says exclude for an exclusion rule', () => {
		const { container } = render( <ContentRuleControl slug="np_noresttax" value={ [ '3' ] } exclusion onChange={ () => {} } isStatic /> );
		expect( container.textContent ).toContain( 'Private sections exclude:' );
	} );

	it( 'says a premium newsletter gate with no list IDs covers all lists', () => {
		const { container } = render( <ContentRuleControl slug="newsletters" value={ [] } onChange={ () => {} } isStatic /> );
		expect( container.textContent ).toBe( 'Lists include: All lists' );
	} );

	it( 'says so while the email provider’s lists can’t be loaded, when the site offers no lists rule', () => {
		const { available_content_rules: offered } = window.newspackAudienceContentGates;
		window.newspackAudienceContentGates.available_content_rules = [];
		try {
			const { container } = render( <ContentRuleControl slug="newsletters" value={ [] } onChange={ () => {} } isStatic /> );
			expect( container.textContent ).toBe( 'Lists include: All lists' );
		} finally {
			window.newspackAudienceContentGates.available_content_rules = offered;
		}
	} );
} );

describe( 'ContentRuleControl editor', () => {
	beforeEach( () => apiFetch.mockClear() );

	it( 'prints the stored term IDs without a request for a stored-only rule with no REST route', () => {
		const { container } = render( <ContentRuleControl slug="np_noresttax" value={ [ '3', '4' ] } exclusion={ false } onChange={ () => {} } /> );
		expect( container.textContent ).toContain( 'Stored terms: 3, 4' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
