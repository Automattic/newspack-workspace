/**
 * Internal dependencies
 */
import { getSponsorByline, hasSponsorBylineData, isSponsorBylineSuperseded } from './sponsor-byline';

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

	it( 'leaves a Sponsor Byline out only of an item that also has a Byline, at any depth', () => {
		const sponsorByline = { name: 'newspack-blocks/content-loop-sponsor-byline', innerBlocks: [] };
		const byline = { name: 'newspack/byline', innerBlocks: [] };
		expect(
			isSponsorBylineSuperseded( [
				{ name: 'core/group', innerBlocks: [ sponsorByline ] },
				{ name: 'core/group', innerBlocks: [ byline ] },
			] )
		).toBe( true );
		expect( isSponsorBylineSuperseded( [ { name: 'core/group', innerBlocks: [ sponsorByline ] } ] ) ).toBe( false );
		expect( isSponsorBylineSuperseded( [ byline ] ) ).toBe( false );
	} );
} );
