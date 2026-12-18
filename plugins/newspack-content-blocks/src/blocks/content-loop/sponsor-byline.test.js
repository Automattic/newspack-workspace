/**
 * Internal dependencies
 */
import { getSponsorByline, hasSponsorBylineBlock, hasSponsorBylineData, replacesAuthors } from './sponsor-byline';

const sponsor = { name: 'Riverbend Bank', url: 'https://example.test/riverbend', byline: 'Sponsored by', logo: null };

describe( 'Content Loop v2 sponsor byline data', () => {
	it( 'tells whether the post data has been loaded', () => {
		expect( hasSponsorBylineData( undefined ) ).toBe( false );
		expect( hasSponsorBylineData( { title: 'From core data' } ) ).toBe( false );
		expect( hasSponsorBylineData( { newspack_sponsor_byline: null } ) ).toBe( true );
	} );

	it( 'reads the sponsors of a sponsored post only', () => {
		expect( getSponsorByline( { newspack_sponsor_byline: { show_authors: false, sponsors: [ sponsor ] } } )?.sponsors ).toEqual( [ sponsor ] );
		expect( getSponsorByline( { newspack_sponsor_byline: { show_authors: false, sponsors: [] } } ) ).toBeNull();
		expect( getSponsorByline( { newspack_sponsor_byline: null } ) ).toBeNull();
	} );

	it( 'replaces the author only when the sponsor does not show authors', () => {
		expect( replacesAuthors( { newspack_sponsor_byline: { show_authors: false, sponsors: [ sponsor ] } } ) ).toBe( true );
		expect( replacesAuthors( { newspack_sponsor_byline: { show_authors: true, sponsors: [ sponsor ] } } ) ).toBe( false );
		expect( replacesAuthors( { newspack_sponsor_byline: null } ) ).toBe( false );
		expect( replacesAuthors( undefined ) ).toBe( false );
	} );

	it( 'finds a Sponsor Byline at any depth of an item', () => {
		const nested = [ { name: 'core/group', innerBlocks: [ { name: 'newspack-blocks/content-loop-sponsor-byline', innerBlocks: [] } ] } ];
		expect( hasSponsorBylineBlock( nested ) ).toBe( true );
		expect( hasSponsorBylineBlock( [ { name: 'core/group', innerBlocks: [ { name: 'newspack/byline', innerBlocks: [] } ] } ] ) ).toBe( false );
	} );
} );
