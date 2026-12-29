/**
 * External dependencies
 */
import fs from 'fs';
import path from 'path';

/**
 * Internal dependencies
 */
import { QUERY_ATTRIBUTES, canConvertFromV1, getV2BlockFromV1, transformFromV1 } from './transform-from-v1';

jest.mock( '@wordpress/blocks', () => ( {
	getBlockType: name => ( name === 'newspack-block-theme/article-subtitle' ? undefined : { name } ),
	createBlock: ( name, attributes = {}, innerBlocks = [] ) => ( { name, attributes, innerBlocks } ),
	createBlocksFromInnerBlocksTemplate: template =>
		template.map( ( [ name, attributes = {}, innerBlocks = [] ] ) => ( {
			name,
			attributes,
			innerBlocks: jest.requireMock( '@wordpress/blocks' ).createBlocksFromInnerBlocksTemplate( innerBlocks ),
		} ) ),
} ) );

const V1_DEFAULTS = {
	showExcerpt: true,
	showFullContent: false,
	excerptLength: 55,
	showReadMore: false,
	readMoreLabel: 'Keep reading',
	showDate: true,
	showImage: true,
	showCaption: false,
	showCredit: false,
	imageShape: 'landscape',
	minHeight: 0,
	showAuthor: true,
	showAvatar: true,
	showCategory: false,
	showTagLabels: true,
	postLayout: 'list',
	columns: 3,
	colGap: 3,
	postsToShow: 3,
	mediaPosition: 'top',
	typeScale: 4,
	imageScale: 3,
	mobileStack: false,
	sectionHeader: '',
	textAlign: '',
};

const keepAll = () => true;

const convert = ( attributes = {}, keep = keepAll ) => getV2BlockFromV1( { ...V1_DEFAULTS, ...attributes }, keep );

const getItem = result => result.innerBlocks.find( ( [ name ] ) => name === 'newspack-blocks/content-loop-item' );

/** Every entry in a template, depth first. */
const flatten = template => template.flatMap( entry => [ entry, ...flatten( entry[ 2 ] ?? [] ) ] );

const find = ( result, blockName ) => flatten( result.innerBlocks ).filter( ( [ name ] ) => name === blockName );

const names = result => flatten( getItem( result )[ 2 ] ).map( ( [ name ] ) => name );

const blockAttributes = dir => Object.keys( JSON.parse( fs.readFileSync( path.join( __dirname, '..', dir, 'block.json' ), 'utf8' ) ).attributes );

describe( 'Content Loop v1 to v2 conversion', () => {
	it( 'copies exactly the v2 query attributes, all of which v1 has', () => {
		const v2 = blockAttributes( 'content-loop' ).filter( key => key !== 'loopId' );
		const v1 = blockAttributes( 'homepage-articles' );

		expect( [ ...QUERY_ATTRIBUTES ].sort() ).toEqual( v2.sort() );
		QUERY_ATTRIBUTES.forEach( key => expect( v1 ).toContain( key ) );
	} );

	it( 'carries every query attribute over by name', () => {
		const query = {
			postType: [ 'post', 'page' ],
			postsToShow: 7,
			authors: [ 3 ],
			categories: [ 4, 5 ],
			categoryJoinType: 'all',
			includeSubcategories: false,
			tags: [ 6 ],
			customTaxonomies: [ { slug: 'genre', terms: [ 8 ] } ],
			tagExclusions: [ 9 ],
			categoryExclusions: [ 10 ],
			customTaxonomyExclusions: [ { slug: 'genre', terms: [ 11 ] } ],
			specificPosts: [ 12, 13 ],
			specificMode: true,
			contextualMode: false,
			hideOnPaged: true,
			stickyFirst: true,
			includedPostStatuses: [ 'publish', 'future' ],
			deduplicate: false,
			moreButton: true,
			infiniteScroll: true,
		};
		expect( Object.keys( query ).sort() ).toEqual( [ ...QUERY_ATTRIBUTES ].sort() );

		const { attributes } = convert( query );

		expect( attributes ).toEqual( query );
	} );

	it( 'leaves display settings off the parent', () => {
		const { attributes } = convert( { showAvatar: false, typeScale: 7, postLayout: 'grid' } );

		expect( attributes ).not.toHaveProperty( 'showAvatar' );
		expect( attributes ).not.toHaveProperty( 'typeScale' );
		expect( attributes ).not.toHaveProperty( 'postLayout' );
	} );

	it( 'keeps alignment, custom classes and text color on the parent', () => {
		expect( convert( { align: 'wide', className: 'my-loop is-style-borders', textColor: 'primary' } ).attributes ).toMatchObject( {
			align: 'wide',
			className: 'my-loop',
			textColor: 'primary',
		} );
		expect( convert( { customTextColor: '#123456' } ).attributes.style ).toEqual( { color: { text: '#123456' } } );
	} );

	it( 'moves the Borders style of a list to the item template, stacked with the separator gap', () => {
		const item = getItem( convert( { className: 'is-style-borders' } ) )[ 1 ];
		expect( item.className ).toBe( 'is-style-borders' );
		expect( item.style ).toEqual( { spacing: { blockGap: 'var:preset|spacing|30' } } );
		expect( item ).not.toHaveProperty( 'layout' );
		expect( getItem( convert() )[ 1 ] ).not.toHaveProperty( 'className' );
	} );

	it( 'drops the Borders style of a grid, which has no separators', () => {
		const item = getItem( convert( { className: 'is-style-borders', postLayout: 'grid' } ) )[ 1 ];
		expect( item ).not.toHaveProperty( 'className' );
		expect( item.layout ).toMatchObject( { type: 'grid' } );
	} );

	it( 'builds the default v1 item: image, labels, title, excerpt, then avatar beside byline and date', () => {
		expect( names( convert() ) ).toEqual( [
			'core/group',
			'core/post-featured-image',
			'newspack-blocks/content-loop-sponsor',
			'newspack-blocks/content-loop-tag-labels',
			'core/post-title',
			'core/post-excerpt',
			'core/group',
			'newspack/avatar',
			'core/group',
			'newspack/byline',
			'core/post-date',
		] );
	} );

	it( 'stacks the date under the author with v1 spacing, beside the avatar or alone', () => {
		[ true, false ].forEach( showAvatar => {
			const result = convert( { showAvatar } );
			const [ stack ] = find( result, 'core/group' ).filter( ( [ , , inner ] ) => inner.some( ( [ name ] ) => name === 'newspack/byline' ) );

			expect( stack[ 1 ].layout ).toMatchObject( { type: 'flex', orientation: 'vertical' } );
			expect( stack[ 1 ].style.spacing.blockGap ).toBe( '0.25rem' );
			expect( stack[ 2 ].map( ( [ name ] ) => name ) ).toEqual( [ 'newspack/byline', 'core/post-date' ] );
		} );
	} );

	it( 'leaves v1 space under a top image, and the default gap between an image column and the text', () => {
		expect( find( convert(), 'core/post-featured-image' )[ 0 ][ 1 ].style.spacing.margin.bottom ).toBe( 'var:preset|spacing|30' );

		const columns = find( convert( { mediaPosition: 'left' } ), 'core/columns' )[ 0 ];
		expect( columns[ 1 ].style.spacing ).not.toHaveProperty( 'blockGap' );
		expect( find( convert( { mediaPosition: 'left' } ), 'core/post-featured-image' )[ 0 ][ 1 ] ).not.toHaveProperty( 'style' );
	} );

	it( 'adds no space of its own under the columns, so the gap between posts stays as set', () => {
		[ 'left', 'right' ].forEach( mediaPosition => {
			const [ [ , attributes ] ] = find( convert( { mediaPosition } ), 'core/columns' );

			expect( attributes.style.spacing.margin ).toEqual( { bottom: '0' } );
		} );
	} );

	it( 'shows the small avatar v1 shows beside a byline without a date', () => {
		expect( find( convert( { showDate: false } ), 'newspack/avatar' )[ 0 ][ 1 ] ).toEqual( { size: 24 } );
		expect( find( convert(), 'newspack/avatar' )[ 0 ][ 1 ]?.size ).toBeUndefined();
	} );

	it( 'drops the avatar when showAvatar is off', () => {
		const result = convert( { showAvatar: false } );

		expect( find( result, 'newspack/avatar' ) ).toHaveLength( 0 );
		expect( find( result, 'newspack/byline' ) ).toHaveLength( 1 );
	} );

	it( 'leaves out the Byline and avatar when v1 hid the author', () => {
		const result = convert( { showAuthor: false } );

		expect( find( result, 'newspack/byline' ) ).toHaveLength( 0 );
		expect( find( result, 'newspack/avatar' ) ).toHaveLength( 0 );
		expect( find( result, 'core/post-date' ) ).toHaveLength( 1 );
	} );

	it( 'maps each display toggle to its block', () => {
		const off = convert( { showImage: false, showExcerpt: false, showDate: false, showTagLabels: false } );
		expect( find( off, 'core/post-featured-image' ) ).toHaveLength( 0 );
		expect( find( off, 'core/post-excerpt' ) ).toHaveLength( 0 );
		expect( find( off, 'core/post-date' ) ).toHaveLength( 0 );
		expect( find( off, 'newspack-blocks/content-loop-tag-labels' ) ).toHaveLength( 0 );

		const on = convert( { showCategory: true, showCaption: true, showReadMore: true, readMoreLabel: 'Read on', excerptLength: 20 } );
		expect( find( on, 'newspack-blocks/content-loop-category' ) ).toHaveLength( 1 );
		expect( find( on, 'newspack/featured-image-caption' ) ).toHaveLength( 1 );
		expect( find( on, 'core/read-more' )[ 0 ][ 1 ] ).toEqual( { content: 'Read on', fontSize: 'small' } );
		expect( find( on, 'core/post-excerpt' )[ 0 ][ 1 ] ).toEqual( { excerptLength: 20, showMoreOnNewLine: false, fontSize: 'small' } );
	} );

	it( 'shows the caption block for credits alone too', () => {
		expect( find( convert( { showCredit: true } ), 'newspack/featured-image-caption' ) ).toHaveLength( 1 );
	} );

	it( 'does not offer a conversion that would drop the full content', () => {
		expect( canConvertFromV1( { ...V1_DEFAULTS, showFullContent: true } ) ).toBe( false );
		expect( canConvertFromV1( V1_DEFAULTS ) ).toBe( true );
	} );

	it( 'maps the image shape to an aspect ratio', () => {
		const ratio = imageShape => find( convert( { imageShape } ), 'core/post-featured-image' )[ 0 ][ 1 ].aspectRatio;

		expect( ratio( 'landscape' ) ).toBe( '4/3' );
		expect( ratio( 'portrait' ) ).toBe( '3/4' );
		expect( ratio( 'square' ) ).toBe( '1' );
		expect( ratio( 'uncropped' ) ).toBeUndefined();
	} );

	it( 'puts the image behind the text in a cover for mediaPosition behind', () => {
		const result = convert( { mediaPosition: 'behind', minHeight: 40 } );
		const [ [ name, attributes ] ] = getItem( result )[ 2 ];

		expect( name ).toBe( 'core/cover' );
		expect( attributes ).toMatchObject( { useFeaturedImage: true, minHeight: 40, minHeightUnit: 'vh', isDark: true, isUserOverlayColor: true } );
		expect( attributes.contentPosition ).toBe( 'bottom center' );
		expect( find( result, 'core/post-featured-image' ) ).toHaveLength( 0 );
		expect( find( result, 'core/post-title' )[ 0 ][ 1 ].style.elements.link.color.text ).toBe( 'inherit' );
	} );

	it( 'leaves the cover at its own height when v1 has no minimum height', () => {
		const [ [ , attributes ] ] = getItem( convert( { mediaPosition: 'behind', minHeight: 0 } ) )[ 2 ];

		expect( attributes ).not.toHaveProperty( 'minHeight' );
	} );

	it( 'puts the image in a column on the left or right, sized by image scale', () => {
		const left = getItem( convert( { mediaPosition: 'left', imageScale: 1, mobileStack: true } ) )[ 2 ][ 0 ];
		expect( left[ 0 ] ).toBe( 'core/columns' );
		expect( left[ 1 ].isStackedOnMobile ).toBe( true );
		expect( left[ 2 ].map( column => column[ 1 ].width ) ).toEqual( [ '25%', '75%' ] );
		expect( left[ 2 ][ 0 ][ 2 ][ 0 ][ 0 ] ).toBe( 'core/post-featured-image' );

		const right = getItem( convert( { mediaPosition: 'right', imageScale: 2 } ) )[ 2 ][ 0 ];
		expect( right[ 1 ].isStackedOnMobile ).toBe( false );
		expect( right[ 2 ].map( column => column[ 1 ].width ) ).toEqual( [ '66.67%', '33.33%' ] );
		expect( right[ 2 ][ 1 ][ 2 ][ 0 ][ 0 ] ).toBe( 'core/post-featured-image' );
	} );

	it( 'turns the grid layout into a grid item template with the column count and gap', () => {
		const [ , attributes ] = getItem( convert( { postLayout: 'grid', columns: 4, colGap: 1 } ) );

		expect( attributes.layout ).toEqual( { type: 'grid', columnCount: 4, minimumColumnWidth: '8rem' } );
		expect( attributes.style ).toEqual( { spacing: { blockGap: 'var:preset|spacing|20' } } );
		expect( getItem( convert() )[ 1 ] ).not.toHaveProperty( 'layout' );
	} );

	it.each( [
		[ 1, 'x-small', 'x-small' ],
		[ 2, 'small', 'small' ],
		[ 3, 'medium', 'small' ],
		[ 4, 'large', 'small' ],
		[ 5, 'x-large', undefined ],
		[ 6, 'xx-large', undefined ],
		[ 7, 'xxx-large', 'large' ],
		[ 8, 'xxxx-large', 'large' ],
		[ 9, 'xxxxx-large', 'x-large' ],
		[ 10, 'xxxxxx-large', 'x-large' ],
	] )( 'sizes type scale %i as v1 does: title %s, excerpt and read more %s', ( typeScale, title, text ) => {
		const result = convert( { typeScale, showReadMore: true } );

		expect( find( result, 'core/post-title' )[ 0 ][ 1 ].fontSize ).toBe( title );
		expect( find( result, 'core/post-excerpt' )[ 0 ][ 1 ].fontSize ).toBe( text );
		expect( find( result, 'core/read-more' )[ 0 ][ 1 ].fontSize ).toBe( text );
	} );

	it( 'turns the section header into a heading and the titles into level 3', () => {
		const result = convert( { sectionHeader: 'Latest <em>news</em>' } );

		expect( result.innerBlocks[ 0 ] ).toEqual( [
			'core/heading',
			{ content: 'Latest <em>news</em>', fontSize: 'medium', style: { typography: { fontWeight: '400' } } },
		] );
		expect( find( result, 'core/post-title' )[ 0 ][ 1 ].level ).toBe( 3 );
		expect( find( convert(), 'core/post-title' )[ 0 ][ 1 ] ).not.toHaveProperty( 'level' );
		expect( find( convert(), 'core/heading' ) ).toHaveLength( 0 );
	} );

	it( 'aligns the text and the meta row', () => {
		const result = convert( { textAlign: 'center', showAvatar: false } );

		expect( find( result, 'core/post-title' )[ 0 ][ 1 ].style.typography.textAlign ).toBe( 'center' );
		expect( find( result, 'core/post-excerpt' )[ 0 ][ 1 ].style.typography.textAlign ).toBe( 'center' );
		expect( find( result, 'core/group' ).pop()[ 1 ].layout.justifyContent ).toBe( 'center' );
	} );

	it( 'shows the subtitle only where the theme has the subtitle block', () => {
		expect( find( convert( { showSubtitle: true } ), 'newspack-block-theme/article-subtitle' ) ).toHaveLength( 1 );
		expect( find( getV2BlockFromV1( { ...V1_DEFAULTS, showSubtitle: true } ), 'newspack-block-theme/article-subtitle' ) ).toHaveLength( 0 );
	} );

	it( 'colours meta, date, byline, labels and caption like the text colour', () => {
		const result = convert( { textColor: 'primary', showCategory: true, showCaption: true, showReadMore: true } );
		const inherits = entry => entry[ 1 ].style.elements.link.color.text === 'inherit';
		const dates = find( result, 'core/post-date' );

		expect( dates ).toHaveLength( 1 );
		expect( dates.every( entry => entry[ 1 ].style.color.text === 'inherit' ) ).toBe( true );
		[ 'newspack/byline', 'newspack/featured-image-caption', 'newspack-blocks/content-loop-category', 'core/post-title' ].forEach( name =>
			expect( inherits( find( result, name )[ 0 ] ) ).toBe( true )
		);
		expect( find( result, 'core/read-more' )[ 0 ][ 1 ].style.color.text ).toBe( 'inherit' );
		expect( find( result, 'core/read-more' )[ 0 ][ 1 ].style ).not.toHaveProperty( 'elements' );
		expect( find( convert( { showCaption: true } ), 'newspack/byline' )[ 0 ][ 1 ] ).toEqual( {} );
	} );

	it( 'colours the byline row and read more on the image in the cover', () => {
		const result = convert( { mediaPosition: 'behind', showReadMore: true } );

		[ 'newspack/byline', 'core/post-date' ].forEach( name => {
			const [ [ , attributes ] ] = find( result, name );
			expect( attributes.style.color.text ).toBe( 'inherit' );
			expect( attributes.style.elements.link.color.text ).toBe( 'inherit' );
		} );
		expect( find( result, 'core/read-more' )[ 0 ][ 1 ].style.color.text ).toBe( 'inherit' );
	} );

	it( 'leaves the byline row uncoloured without a text colour or cover', () => {
		const result = convert();

		expect( find( result, 'newspack/byline' )[ 0 ][ 1 ] ).toEqual( {} );
	} );

	it( 'aligns the read more link and the subtitle', () => {
		const result = convert( { textAlign: 'right', showReadMore: true, showSubtitle: true }, () => true );

		expect( find( result, 'core/read-more' )[ 0 ][ 1 ].style.typography.textAlign ).toBe( 'right' );
		expect( find( result, 'newspack-block-theme/article-subtitle' )[ 0 ][ 1 ].style.typography.textAlign ).toBe( 'right' );
	} );

	it( 'carries only the block name and note, and the lock, to the parent', () => {
		const lock = { move: true };
		const { attributes } = convert( { metadata: { name: 'Top stories', noteId: 7, bindings: { x: 1 } }, lock } );

		expect( attributes ).toMatchObject( { metadata: { name: 'Top stories', noteId: 7 }, lock } );
		expect( attributes.metadata ).not.toHaveProperty( 'bindings' );
		expect( convert().attributes ).not.toHaveProperty( 'metadata' );
	} );

	it( 'creates a v2 parent holding the item template', () => {
		const block = transformFromV1( { ...V1_DEFAULTS, categories: [ 4 ] } );

		expect( block.name ).toBe( 'newspack-blocks/content-loop' );
		expect( block.attributes.categories ).toEqual( [ 4 ] );
		expect( block.innerBlocks.map( ( { name } ) => name ) ).toEqual( [ 'newspack-blocks/content-loop-item' ] );
		expect( block.innerBlocks[ 0 ].innerBlocks[ 0 ].name ).toBe( 'core/group' );
	} );

	it( 'puts a Load more block holding a button element with the v1 text after the item template', () => {
		const { innerBlocks } = convert( { moreButton: true, moreButtonText: 'More stories', sectionHeader: 'Latest' } );

		expect( innerBlocks.map( ( [ name ] ) => name ) ).toEqual( [
			'core/heading',
			'newspack-blocks/content-loop-item',
			'newspack-blocks/content-loop-load-more',
		] );
		expect( innerBlocks[ 2 ][ 2 ] ).toEqual( [ [ 'core/buttons', {}, [ [ 'core/button', { tagName: 'button', text: 'More stories' } ] ] ] ] );
	} );

	it( 'gives the Load more button the default text when v1 had none', () => {
		const [ button ] = find( convert( { moreButton: true, moreButtonText: '' } ), 'core/button' );

		expect( button[ 1 ] ).toEqual( { tagName: 'button', text: 'Load more posts' } );
	} );

	it( 'adds no Load more block without a v1 Load more button', () => {
		expect( find( convert( { moreButton: false, moreButtonText: 'More stories' } ), 'newspack-blocks/content-loop-load-more' ) ).toHaveLength(
			0
		);
	} );
} );
