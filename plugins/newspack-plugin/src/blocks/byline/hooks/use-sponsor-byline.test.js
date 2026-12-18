/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { useSponsorByline } from './use-sponsor-byline';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

const sponsorByline = {
	show_authors: false,
	sponsors: [ { name: 'Example Bank', url: 'https://bank.example.test', byline: 'Sponsored by', logo: null } ],
};

const withRecord = record => useSelect.mockImplementation( callback => callback( () => ( { getEditedEntityRecord: () => record } ) ) );

describe( 'useSponsorByline', () => {
	it( 'returns the post’s sponsor byline when the block shows sponsors', () => {
		withRecord( { newspack_sponsor_byline: sponsorByline } );
		const { result } = renderHook( () => useSponsorByline( 12, 'post', true ) );
		expect( result.current ).toEqual( sponsorByline );
	} );

	it( 'ignores sponsors when the block does not show them', () => {
		withRecord( { newspack_sponsor_byline: sponsorByline } );
		const { result } = renderHook( () => useSponsorByline( 12, 'post', false ) );
		expect( result.current ).toBeNull();
	} );

	it( 'returns null when the field is missing, as it is without newspack-sponsors', () => {
		withRecord( {} );
		const { result } = renderHook( () => useSponsorByline( 12, 'post', true ) );
		expect( result.current ).toBeNull();
	} );
} );
