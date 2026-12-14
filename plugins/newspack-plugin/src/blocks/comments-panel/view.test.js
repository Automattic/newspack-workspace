/**
 * The Comments Panel view script must bind only to the template's panel and
 * load only HTML from the current post's own comment pages (NPPM-3972).
 */

jest.mock( '@wordpress/dom-ready', () => callback => callback() );
jest.mock( 'newspack-motion', () => ( { travelDuration: () => 0 } ) );
jest.mock( '../../shared/js/scrollbar-gutter', () => ( { lockScrollbarGutter: jest.fn(), unlockScrollbarGutter: jest.fn() } ) );
jest.mock( '../../newspack-ui/js/icons', () => ( { getNoticeIcon: () => null } ) );
jest.mock( '../../newspack-ui/js/utils', () => ( { getTransitionTime: () => 0 } ) );

const POST_PATH = '/2026/01/01/example-post/';

const panelMarkup = link => `
	<div id="newspack-comments-panel" class="comments-panel__panel">
		<div class="wp-block-comments"><p class="original">Comments</p>
			<div class="wp-block-comments-pagination"><a href="${ link }">Older comments</a></div>
		</div>
	</div>`;

/**
 * Render a page with the template's trigger and panel, plus optional post content.
 *
 * @param {string} link        Pagination link inside the template's panel.
 * @param {string} postContent Markup placed inside the post content wrapper.
 */
function renderPage( link, postContent = '' ) {
	window.history.replaceState( {}, '', POST_PATH );
	document.body.innerHTML = `
		<div class="entry-content wp-block-post-content">${ postContent }</div>
		<button class="comments-panel__trigger" type="button"></button>
		${ panelMarkup( link ) }`;
	jest.isolateModules( () => require( './view' ) );
}

const flush = () => new Promise( resolve => setTimeout( resolve, 0 ) );

describe( 'Comments Panel view script', () => {
	beforeEach( () => {
		global.fetch = jest.fn();
		jest.spyOn( console, 'error' ).mockImplementation( () => {} ); // jsdom logs navigation as not implemented.
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		jest.restoreAllMocks();
	} );

	it( 'ignores a panel written into post content', () => {
		renderPage(
			`${ POST_PATH }comment-page-2/`,
			panelMarkup( `${ POST_PATH }comment-page-2/` ).replace( 'class="comments-panel__panel"', 'class="from-post-content"' )
		);

		document.querySelector( '.from-post-content .wp-block-comments-pagination a' ).click();

		expect( fetch ).not.toHaveBeenCalled();
		expect( document.querySelector( '.from-post-content' ).closest( '.entry-content' ) ).not.toBeNull();
	} );

	it.each( [
		[ 'a REST API route', '/?rest_route=/wp/v2/posts' ],
		[ 'another post', '/2026/01/01/another-post/comment-page-2/' ],
		[ 'another site', 'https://example.test/2026/01/01/example-post/comment-page-2/' ],
	] )( 'does not load %s into the panel', ( _, link ) => {
		renderPage( link );

		document.querySelector( '.wp-block-comments-pagination a' ).click();

		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( "loads the post's own comment pages inline", async () => {
		renderPage( `${ POST_PATH }comment-page-2/` );
		fetch.mockResolvedValue( {
			ok: true,
			url: `http://localhost${ POST_PATH }comment-page-2/`,
			headers: new Headers( { 'content-type': 'text/html; charset=UTF-8' } ),
			text: () => Promise.resolve( panelMarkup( `${ POST_PATH }comment-page-1/` ).replace( 'class="original"', 'class="page-two"' ) ),
		} );

		document.querySelector( '.wp-block-comments-pagination a' ).click();
		await flush();

		expect( fetch ).toHaveBeenCalledWith( `http://localhost${ POST_PATH }comment-page-2/` );
		expect( document.querySelector( '#newspack-comments-panel .page-two' ) ).not.toBeNull();
	} );

	it( 'never swaps in a response that is not HTML', async () => {
		renderPage( `${ POST_PATH }comment-page-2/` );
		fetch.mockResolvedValue( {
			ok: true,
			url: `http://localhost${ POST_PATH }comment-page-2/`,
			headers: new Headers( { 'content-type': 'application/json' } ),
			text: () => Promise.resolve( '<div class="wp-block-comments"><p class="from-json">x</p></div>' ),
		} );

		document.querySelector( '.wp-block-comments-pagination a' ).click();
		await flush();

		expect( document.querySelector( '.from-json' ) ).toBeNull();
		expect( document.querySelector( '#newspack-comments-panel .original' ) ).not.toBeNull();
	} );

	it( 'submits inline only to the comment handler', () => {
		renderPage( `${ POST_PATH }comment-page-2/` );
		const form = document.createElement( 'form' );
		form.id = 'commentform';
		form.action = '/?rest_route=/wp/v2/comments';
		document.querySelector( '#newspack-comments-panel' ).appendChild( form );

		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );

		expect( fetch ).not.toHaveBeenCalled();
	} );
} );
