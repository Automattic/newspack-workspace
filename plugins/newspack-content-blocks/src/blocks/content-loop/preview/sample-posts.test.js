/**
 * External dependencies
 */
import fs from 'fs';
import path from 'path';

/**
 * Internal dependencies
 */
import { getSamplePosts, getSampleRecord, sampleRecordsMiddleware } from './sample-posts';
import { SAMPLE_AUTHORS, SAMPLE_STORIES } from './stories';

const NOW = Date.UTC( 2026, 11, 20, 12 );

describe( 'Content Loop sample posts', () => {
	beforeEach( () => {
		window.newspack_content_blocks_data = { assets_path: 'https://example.test/wp-content/plugins/newspack-content-blocks/src/assets' };
	} );

	afterEach( () => {
		delete window.newspack_content_blocks_data;
	} );

	it( 'gives as many posts as the loop shows, with IDs no real post can have', () => {
		const posts = getSamplePosts( 4, 0, NOW );
		expect( posts ).toHaveLength( 4 );
		posts.forEach( post => {
			expect( post.id ).toBeLessThan( 0 );
			expect( post.type ).toBe( 'post' );
			expect( post.post.id ).toBe( post.id );
		} );
	} );

	it( 'starts at the offset and wraps around the stories', () => {
		const ids = getSamplePosts( 3, SAMPLE_STORIES.length - 1, NOW ).map( post => post.id );
		expect( ids ).toEqual( [ -1000 - SAMPLE_STORIES.length, -1001, -1002 ] );
	} );

	it( 'fills every field the item blocks read', () => {
		const [ { post } ] = getSamplePosts( 1, 0, NOW );
		expect( post.title.rendered ).toBe( SAMPLE_STORIES[ 0 ].title );
		expect( post.excerpt.rendered ).toContain( SAMPLE_STORIES[ 0 ].excerpt );
		expect( post.link ).toMatch( /^https:\/\/yourgroovydomain\.com\// );
		expect( post.date ).toMatch( /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/ );
		expect( post.featured_media ).toBeLessThan( 0 );
		expect( post.author ).toBeLessThan( 0 );
		expect( post.newspack_category_info ).toBe( SAMPLE_STORIES[ 0 ].category );
		expect( post.newspack_tag_labels ).toBe( false );
		expect( post.newspack_post_sponsors ).toBe( false );
		expect( post.newspack_sponsor_byline ).toBeNull();
	} );

	it( 'dates the stories newest first', () => {
		const dates = getSamplePosts( SAMPLE_STORIES.length, 0, NOW ).map( post => post.post.date_gmt );
		expect( [ ...dates ].sort().reverse() ).toEqual( dates );
	} );

	it( 'ships exactly the story photos, each credited', () => {
		const dir = path.join( __dirname, '../../../assets/content-loop-previews' );
		const credits = fs.readFileSync( path.join( dir, 'CREDITS.md' ), 'utf8' );
		const photos = fs
			.readdirSync( dir )
			.filter( file => file.endsWith( '.webp' ) && ! file.startsWith( 'avatar-' ) )
			.map( file => file.replace( /\.webp$/, '' ) );
		const credited = [ ...credits.matchAll( /^\| `([^`]+)\.webp` \|/gm ) ].map( match => match[ 1 ] );
		const images = SAMPLE_STORIES.map( story => story.image );
		expect( [ ...photos ].sort() ).toEqual( [ ...new Set( images ) ].sort() );
		expect( [ ...credited ].sort() ).toEqual( [ ...photos ].sort() );
	} );

	it( 'ships an avatar for every author, and every author writes a story', () => {
		const dir = path.join( __dirname, '../../../assets/content-loop-previews' );
		SAMPLE_AUTHORS.forEach( author => expect( fs.existsSync( path.join( dir, `avatar-${ author.slug }.webp` ) ) ).toBe( true ) );
		expect( new Set( SAMPLE_STORIES.map( story => story.author ) ) ).toEqual( new Set( SAMPLE_AUTHORS ) );
	} );

	it( 'answers the REST paths core-data requests for a sample post, its image and its author', () => {
		const [ { post } ] = getSamplePosts( 1, 0, NOW );
		expect( getSampleRecord( `/wp/v2/posts/${ post.id }?context=edit`, NOW ) ).toEqual( post );

		const media = getSampleRecord( `/wp/v2/media/${ post.featured_media }?context=view` );
		expect( media.source_url ).toBe(
			'https://example.test/wp-content/plugins/newspack-content-blocks/src/assets/content-loop-previews/rivermill.webp'
		);
		expect( media.alt_text ).toBe( SAMPLE_STORIES[ 0 ].alt );

		const user = getSampleRecord( `/wp/v2/users/${ post.author }` );
		expect( user.name ).toBe( SAMPLE_STORIES[ 0 ].author.name );
		expect( user.avatar_urls[ 96 ] ).toMatch( /content-loop-previews\/avatar-james-smith\.webp$/ );
	} );

	it( 'leaves every other path alone', () => {
		expect( getSampleRecord( '/wp/v2/posts/12?context=edit' ) ).toBeUndefined();
		expect( getSampleRecord( '/wp/v2/posts?per_page=3' ) ).toBeUndefined();
		expect( getSampleRecord( '/wp/v2/posts/-1' ) ).toBeUndefined();
		expect( getSampleRecord( `/wp/v2/posts/${ -1001 - SAMPLE_STORIES.length }` ) ).toBeUndefined();
		expect( getSampleRecord( `/wp/v2/users/${ -3001 - SAMPLE_AUTHORS.length }` ) ).toBeUndefined();
		expect( getSampleRecord( '/wp/v2/pages/-1001' ) ).toBeUndefined();
		expect( getSampleRecord( '/wp/v2/posts/-1001/autosaves' ) ).toBeUndefined();
		expect( getSampleRecord( '/wp/v2/posts/-1001/revisions?per_page=1' ) ).toBeUndefined();
		expect( getSampleRecord( '/wp/v2/posts/-1001/' ) ).toBeUndefined();
		expect( getSampleRecord( '/newspack-blocks/v1/newspack-blocks-posts?postsToShow=3' ) ).toBeUndefined();
	} );
} );

describe( 'Content Loop sample records middleware', () => {
	beforeEach( () => {
		window.Response = class {
			constructor( body, init ) {
				this.body = body;
				this.status = init.status;
				this.headers = { get: name => init.headers[ name ] };
			}
		};
	} );

	afterEach( () => {
		delete window.Response;
	} );

	it( 'passes requests for real content to the next middleware', async () => {
		const next = jest.fn( () => Promise.resolve( 'real' ) );
		const options = { path: '/wp/v2/posts/12?context=edit' };
		await expect( sampleRecordsMiddleware( options, next ) ).resolves.toBe( 'real' );
		expect( next ).toHaveBeenCalledWith( options );
	} );

	it( 'answers a sample record without a request', async () => {
		const next = jest.fn();
		const record = await sampleRecordsMiddleware( { path: '/wp/v2/posts/-1001?context=edit' }, next );
		expect( record.id ).toBe( -1001 );
		expect( next ).not.toHaveBeenCalled();
	} );

	it( 'answers a permission check with a response that allows reading only', async () => {
		const next = jest.fn();
		const response = await sampleRecordsMiddleware( { path: '/wp/v2/posts/-1001', method: 'OPTIONS', parse: false }, next );
		expect( response.status ).toBe( 200 );
		expect( response.headers.get( 'Allow' ) ).toBe( 'GET' );
		expect( next ).not.toHaveBeenCalled();
	} );

	it( 'reads the request method in any case', async () => {
		const next = jest.fn();
		await expect( sampleRecordsMiddleware( { path: '/wp/v2/posts/-1001', method: 'get' }, next ) ).resolves.toEqual(
			expect.objectContaining( { id: -1001 } )
		);
		await expect( sampleRecordsMiddleware( { path: '/wp/v2/posts/-1001', method: 'delete' }, next ) ).rejects.toEqual(
			expect.objectContaining( { code: 'rest_forbidden' } )
		);
		expect( next ).not.toHaveBeenCalled();
	} );

	it( 'refuses an unparsed write with an error body, not the record', async () => {
		const next = jest.fn();
		const response = await sampleRecordsMiddleware( { path: '/wp/v2/posts/-1001', method: 'POST', data: {}, parse: false }, next );
		expect( response.status ).toBe( 403 );
		expect( JSON.parse( response.body ) ).toEqual( { code: 'rest_forbidden', message: '' } );
		expect( next ).not.toHaveBeenCalled();
	} );

	it( 'refuses to change a sample record', async () => {
		const next = jest.fn();
		await expect( sampleRecordsMiddleware( { path: '/wp/v2/posts/-1001', method: 'POST', data: {} }, next ) ).rejects.toEqual(
			expect.objectContaining( { code: 'rest_forbidden' } )
		);
		expect( next ).not.toHaveBeenCalled();
	} );
} );
