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
 * @param {string} pageUrl     Address the reader is on.
 * @param {string} permalink   Permalink the panel's render callback prints.
 */
function renderPage( link, postContent = '', pageUrl = POST_PATH, permalink = `http://localhost${ POST_PATH }` ) {
	window.history.replaceState( {}, '', pageUrl );
	window.newspackCommentsPanel = { permalink };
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
		delete window.newspackCommentsPanel;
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

	it( 'takes the permalink from the server, not from panel markup', () => {
		window.history.replaceState( {}, '', POST_PATH );
		window.newspackCommentsPanel = { permalink: `http://localhost${ POST_PATH }` };
		// A panel that has escaped the post content wrapper comes first in the page.
		document.body.innerHTML = `
			<button class="comments-panel__trigger" type="button"></button>
			${ panelMarkup( '/2026/01/01/another-post/comment-page-2/' ).replace(
				'class="comments-panel__panel"',
				'class="escaped" data-permalink="/2026/01/01/another-post/"'
			) }
			${ panelMarkup( `${ POST_PATH }comment-page-2/` ) }`;
		jest.isolateModules( () => require( './view' ) );

		document.querySelector( '.escaped .wp-block-comments-pagination a' ).click();

		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'does not fetch from another site, even when the permalink uses another hostname', () => {
		renderPage( `https://example.test${ POST_PATH }comment-page-2/`, '', POST_PATH, `https://example.test${ POST_PATH }` );

		document.querySelector( '.wp-block-comments-pagination a' ).click();

		expect( fetch ).not.toHaveBeenCalled();
	} );

	// Plain permalinks: the post is identified by `p`, which must match exactly.
	it.each( [
		[ 'loads', '/?p=123&cpage=2', true ],
		[ 'does not load', '/?cpage=2', false ],
		[ 'does not load', '/?p=999&cpage=2', false ],
		// The first `p` matches, but WordPress reads the last one.
		[ 'does not load', '/?p=999&p=123&cpage=2', false, '/?p=123&p=999', 'http://localhost/?p=999' ],
	] )( '%s %s inline on a plain-permalink site', ( _, link, inline, pageUrl = '/?p=123', permalink = 'http://localhost/?p=123' ) => {
		fetch.mockReturnValue( new Promise( () => {} ) );
		renderPage( link, '', pageUrl, permalink );

		document.querySelector( '.wp-block-comments-pagination a' ).click();

		expect( fetch.mock.calls.length > 0 ).toBe( inline );
	} );

	it.each( [
		[ 'a REST API route', '/?rest_route=/wp/v2/posts' ],
		[ 'another post', '/2026/01/01/another-post/comment-page-2/' ],
		[ 'the post with an extra query', `${ POST_PATH }comment-page-2/?rest_route=/wp/v2/posts` ],
	] )( 'does not load %s into the panel', ( _, link ) => {
		renderPage( link );

		document.querySelector( '.wp-block-comments-pagination a' ).click();

		expect( fetch ).not.toHaveBeenCalled();
	} );

	// Core's next/previous links drop the reader's query parameters; its numbered links keep them.
	it.each( [
		[ 'without', `${ POST_PATH }comment-page-2/#comments` ],
		[ 'with', `${ POST_PATH }comment-page-2/?utm_source=example#comments` ],
	] )( "loads the post's own comment pages inline when the link is %s the reader's extra parameters", async ( _, link ) => {
		renderPage( link, '', `${ POST_PATH }?utm_source=example` );
		fetch.mockResolvedValue( {
			ok: true,
			url: `http://localhost${ POST_PATH }comment-page-2/`,
			headers: new Headers( { 'content-type': 'text/html; charset=UTF-8' } ),
			text: () => Promise.resolve( panelMarkup( `${ POST_PATH }comment-page-1/` ).replace( 'class="original"', 'class="page-two"' ) ),
		} );

		document.querySelector( '.wp-block-comments-pagination a' ).click();
		await flush();

		expect( fetch ).toHaveBeenCalledWith( `http://localhost${ link }` );
		expect( document.querySelector( '#newspack-comments-panel .page-two' ) ).not.toBeNull();
	} );

	it( 'never swaps in a page that a redirect took to another site', async () => {
		renderPage( `${ POST_PATH }comment-page-2/` );
		fetch.mockResolvedValue( {
			ok: true,
			url: `https://example.test${ POST_PATH }comment-page-2/`,
			headers: new Headers( { 'content-type': 'text/html' } ),
			text: () => Promise.resolve( panelMarkup( POST_PATH ).replace( 'class="original"', 'class="off-site"' ) ),
		} );

		document.querySelector( '.wp-block-comments-pagination a' ).click();
		await flush();

		expect( document.querySelector( '.off-site' ) ).toBeNull();
	} );

	it( 'never swaps in a response that is not HTML', async () => {
		renderPage( `${ POST_PATH }comment-page-2/` );
		fetch.mockResolvedValue( {
			ok: true,
			url: `http://localhost${ POST_PATH }comment-page-2/`,
			headers: new Headers( { 'content-type': 'application/json' } ),
			text: () => Promise.resolve( panelMarkup( POST_PATH ).replace( 'class="original"', 'class="from-json"' ) ),
		} );

		document.querySelector( '.wp-block-comments-pagination a' ).click();
		await flush();

		expect( document.querySelector( '.from-json' ) ).toBeNull();
		expect( document.querySelector( '#newspack-comments-panel .original' ) ).not.toBeNull();
	} );

	/**
	 * Add a comment form with the given action to the template's panel and submit it.
	 *
	 * @param {string} action Form action.
	 */
	function submitForm( action ) {
		renderPage( `${ POST_PATH }comment-page-2/` );
		const form = document.createElement( 'form' );
		form.id = 'commentform';
		form.action = action;
		document.querySelector( '#newspack-comments-panel' ).appendChild( form );
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
	}

	it( 'submits a comment inline to the comment handler', () => {
		fetch.mockReturnValue( new Promise( () => {} ) );

		submitForm( '/wp-comments-post.php' );

		expect( fetch ).toHaveBeenCalledWith( 'http://localhost/wp-comments-post.php', expect.objectContaining( { method: 'POST' } ) );
	} );

	it( 'does not submit inline to any other address', () => {
		submitForm( '/?rest_route=/wp/v2/comments' );

		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'shows an error, and swaps nothing in, when a comment response is not HTML', async () => {
		const text = jest.fn( () => Promise.resolve( panelMarkup( POST_PATH ).replace( 'class="original"', 'class="from-json"' ) ) );
		fetch.mockResolvedValue( {
			ok: true,
			redirected: false,
			status: 200,
			url: 'http://localhost/wp-comments-post.php',
			headers: new Headers( { 'content-type': 'application/json' } ),
			text,
		} );

		submitForm( '/wp-comments-post.php' );
		await flush();

		expect( text ).not.toHaveBeenCalled();
		expect( document.querySelector( '.from-json' ) ).toBeNull();
		expect( document.querySelector( '#commentform .newspack-ui__notice--error' ) ).not.toBeNull();
	} );

	it( 'follows the redirect, without an error, when a saved comment lands on a page that is not HTML', async () => {
		const text = jest.fn();
		fetch.mockResolvedValue( {
			ok: true,
			redirected: true,
			status: 200,
			url: 'http://localhost/thank-you.json',
			headers: new Headers( { 'content-type': 'application/json' } ),
			text,
		} );

		submitForm( '/wp-comments-post.php' );
		await flush();

		expect( text ).not.toHaveBeenCalled();
		expect( document.querySelector( '#commentform .newspack-ui__notice--error' ) ).toBeNull();
	} );
} );
