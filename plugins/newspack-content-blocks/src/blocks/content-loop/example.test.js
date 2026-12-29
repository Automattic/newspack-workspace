import metadata from './block.json';

const collect = blocks => blocks.flatMap( ( { name, innerBlocks = [] } ) => [ name, ...collect( innerBlocks ) ] );

describe( 'content-loop inserter example', () => {
	it( 'previews an item layout with sample content', () => {
		const names = collect( metadata.example.innerBlocks );

		expect( metadata.example.innerBlocks[ 0 ].name ).toBe( 'newspack-blocks/content-loop-item' );
		expect( names ).toEqual( expect.arrayContaining( [ 'core/post-featured-image', 'core/post-title', 'core/post-excerpt', 'core/post-date' ] ) );
	} );

	it( 'only uses blocks the loop allows at its top level', () => {
		metadata.example.innerBlocks.forEach( ( { name } ) => expect( metadata.allowedBlocks ).toContain( name ) );
	} );
} );
