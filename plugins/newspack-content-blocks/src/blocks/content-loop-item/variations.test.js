/**
 * Internal dependencies
 */
import { filterTemplate, getItemVariations } from './variations';

jest.mock( '@wordpress/blocks', () => ( {
	getBlockType: name => ( name === 'newspack/unregistered' ? undefined : { name } ),
} ) );

const ALL_ALLOWED = [
	'core/post-title',
	'core/post-featured-image',
	'core/post-excerpt',
	'core/post-date',
	'core/post-terms',
	'core/read-more',
	'core/group',
	'core/columns',
	'core/column',
	'core/cover',
	'core/separator',
	'core/spacer',
	'core/paragraph',
	'core/heading',
	'newspack/byline',
	'newspack/avatar',
	'newspack/featured-image-caption',
	'newspack-blocks/content-loop-sponsor',
	'newspack-blocks/content-loop-tag-labels',
	'newspack-blocks/content-loop-sponsor-byline',
];

const collect = ( template, found = [] ) => {
	for ( const [ name, attributes, inner ] of template ) {
		found.push( { name, attributes } );
		if ( inner ) {
			collect( inner, found );
		}
	}
	return found;
};

describe( 'Content Loop v2 item variations', () => {
	beforeEach( () => {
		window.newspack_content_blocks_data = { content_loop_allowed_blocks: ALL_ALLOWED };
	} );
	afterEach( () => {
		delete window.newspack_content_blocks_data;
	} );

	it( 'offers five item layouts, scoped to the layout picker', () => {
		const variations = getItemVariations();
		expect( variations.map( variation => variation.name ) ).toEqual( [
			'title-date',
			'title-excerpt',
			'image-top',
			'image-left',
			'text-over-image',
		] );
		variations.forEach( variation => {
			expect( variation.scope ).toEqual( [ 'block' ] );
			expect( variation.title ).toBeTruthy();
			expect( variation.innerBlocks.length ).toBeGreaterThan( 0 );
		} );
	} );

	it( 'builds every layout from allowed blocks only', () => {
		getItemVariations().forEach( variation => {
			collect( variation.innerBlocks ).forEach( ( { name } ) => expect( ALL_ALLOWED ).toContain( name ) );
		} );
	} );

	it( "binds every Post Date to each post's publish date", () => {
		const dates = getItemVariations().flatMap( variation =>
			collect( variation.innerBlocks ).filter( ( { name } ) => name === 'core/post-date' )
		);
		expect( dates.length ).toBeGreaterThan( 0 );
		dates.forEach( ( { attributes } ) =>
			expect( attributes?.metadata?.bindings?.datetime ).toEqual( { source: 'core/post-data', args: { field: 'date' } } )
		);
	} );

	it( 'hides the editor-only read more line on every Post Excerpt', () => {
		const excerpts = getItemVariations().flatMap( variation =>
			collect( variation.innerBlocks ).filter( ( { name } ) => name === 'core/post-excerpt' )
		);
		expect( excerpts.length ).toBeGreaterThan( 0 );
		excerpts.forEach( ( { attributes } ) => expect( attributes.showMoreOnNewLine ).toBe( false ) );
	} );

	it( 'shows the sponsor and tag labels right above every headline, as v1 does', () => {
		getItemVariations().forEach( variation => {
			const names = collect( variation.innerBlocks ).map( ( { name } ) => name );
			const title = names.indexOf( 'core/post-title' );
			expect( names.slice( title - 2, title ) ).toEqual( [
				'newspack-blocks/content-loop-sponsor',
				'newspack-blocks/content-loop-tag-labels',
			] );
		} );
	} );

	it( 'puts a Sponsor Byline right before every Byline', () => {
		let bylines = 0;
		const check = template =>
			template.forEach( ( [ name, , inner ], index ) => {
				if ( name === 'newspack/byline' ) {
					bylines++;
					expect( template[ index - 1 ] ).toEqual( [ 'newspack-blocks/content-loop-sponsor-byline' ] );
				}
				if ( inner ) {
					check( inner );
				}
			} );
		getItemVariations().forEach( variation => check( variation.innerBlocks ) );
		expect( bylines ).toBeGreaterThan( 0 );
	} );

	it( 'stacks the date under the author beside an avatar in every layout, as v1 does', () => {
		let bylines = 0;
		const check = ( template, parent, grandparent ) =>
			template.forEach( entry => {
				const [ name, , inner ] = entry;
				if ( name === 'newspack/byline' ) {
					bylines++;
					expect( parent[ 1 ].layout ).toMatchObject( { type: 'flex', orientation: 'vertical' } );
					expect( parent[ 1 ].style.spacing.blockGap ).toBe( 'var(--wp--custom--spacing--10)' );
					expect( grandparent[ 2 ][ 0 ] ).toEqual( [ 'newspack/avatar' ] );
				}
				if ( inner ) {
					check( inner, entry, parent );
				}
			} );
		getItemVariations().forEach( variation => check( variation.innerBlocks ) );
		expect( bylines ).toBeGreaterThan( 0 );
	} );

	it( 'leaves v1 space under a featured image that sits above the text', () => {
		const imageTop = getItemVariations().find( variation => variation.name === 'image-top' );
		const [ image ] = collect( imageTop.innerBlocks ).filter( ( { name } ) => name === 'core/post-featured-image' );
		expect( image.attributes.style.spacing.margin.bottom ).toBe( 'var:preset|spacing|30' );

		const imageLeft = getItemVariations().find( variation => variation.name === 'image-left' );
		const [ columns ] = collect( imageLeft.innerBlocks ).filter( ( { name } ) => name === 'core/columns' );
		expect( columns.attributes.style.spacing.blockGap.left ).toBe( 'var:preset|spacing|30' );
	} );

	it( 'leaves out blocks this site does not allow', () => {
		window.newspack_content_blocks_data.content_loop_allowed_blocks = ALL_ALLOWED.filter( name => name !== 'newspack/byline' );
		const names = getItemVariations().flatMap( variation => collect( variation.innerBlocks ).map( ( { name } ) => name ) );
		expect( names ).not.toContain( 'newspack/byline' );
		expect( names ).toContain( 'core/post-title' );
	} );

	it( 'drops unregistered blocks and their children from a template', () => {
		const template = [ [ 'core/group', {}, [ [ 'newspack/unregistered', {}, [ [ 'core/post-title' ] ] ], [ 'core/post-date' ] ] ] ];
		expect( filterTemplate( template ) ).toEqual( [ [ 'core/group', {}, [ [ 'core/post-date' ] ] ] ] );
	} );
} );
