/**
 * Regression tests (NPPM-3193): the load-more handler must only ever fetch
 * and inject content from this site's own articles endpoint - never a URL
 * taken from an element matched purely by CSS class, rendered inside the
 * post content area, or one that merely looks right.
 */

describe( 'homepage-articles load more', () => {
	const BUTTON_NEXT_URL = '/wp-json/newspack-blocks/v1/articles?page=2';
	const OTHER_ORIGIN_NEXT_URL = 'https://example.test/other-origin';
	// Matches what add_query_arg() actually renders for this block's default
	// attributes (postType and includedPostStatuses both default to a
	// one-item array), captured from a real rendered page.
	const SERVER_RENDERED_NEXT_URL = '/wp-json/newspack-blocks/v1/articles?postType%5B0%5D=post&includedPostStatuses%5B0%5D=publish&page=2';

	let requestedUrls;
	let responses;

	// Answers each request with the next queued payload, or never answers
	// when none is queued.
	class FakeXMLHttpRequest {
		open( method, url ) {
			requestedUrls.push( url );
		}
		send() {
			if ( ! responses.length ) {
				return;
			}
			this.readyState = 4;
			this.status = 200;
			this.responseText = JSON.stringify( responses.shift() );
			this.onreadystatechange();
		}
	}

	// The endpoint as the server localizes it onto the script.
	const setArticlesUrl = url => {
		window.newspackBlocksHomepageArticles = { articlesUrl: url };
	};

	const clickLoadMore = nextUrl => {
		document.body.innerHTML = `
			<div class="wp-block-newspack-blocks-homepage-articles has-more-button">
				<div data-posts data-current-post-id="1"></div>
				<button type="button" class="wp-block-button__link" data-next="${ nextUrl }">
					<span class="label">Load more posts</span>
				</button>
			</div>
		`;

		require( './view.js' );

		document.querySelector( 'button[data-next]' ).click();
	};

	beforeEach( () => {
		jest.resetModules();
		requestedUrls = [];
		responses = [];
		window.newspackBlocksIsFetching = false;
		window.newspackBlocksFetchQueue = [];
		global.XMLHttpRequest = FakeXMLHttpRequest;
		document.head.innerHTML = '';
		setArticlesUrl( `${ window.location.origin }/wp-json/newspack-blocks/v1/articles` );
	} );

	it( "binds the click handler to the block's own button, not an element rendered earlier in the content area", () => {
		// An element carrying `data-next` can be rendered inside the content
		// area, ahead of the real button in document order.
		document.body.innerHTML = `
			<div class="wp-block-newspack-blocks-homepage-articles has-more-button">
				<div data-posts data-current-post-id="1">
					<div data-next="${ OTHER_ORIGIN_NEXT_URL }"></div>
				</div>
				<button type="button" class="wp-block-button__link" data-next="${ BUTTON_NEXT_URL }">
					<span class="label">Load more posts</span>
				</button>
			</div>
		`;

		require( './view.js' );

		document.querySelector( 'button[data-next]' ).click();

		expect( requestedUrls ).toHaveLength( 1 );
		expect( requestedUrls[ 0 ] ).toContain( BUTTON_NEXT_URL );
	} );

	it( 'refuses to fetch a next URL that is not this site, whatever element it came from', () => {
		// The block is matched by CSS class, and a page can contain more than
		// one self-contained copy of that markup.
		document.body.innerHTML = `
			<div class="wp-block-newspack-blocks-homepage-articles has-more-button">
				<div data-posts data-current-post-id="1">
					<div class="wp-block-newspack-blocks-homepage-articles has-more-button">
						<div data-posts data-current-post-id="2"></div>
						<button type="button" class="wp-block-button__link" data-next="${ OTHER_ORIGIN_NEXT_URL }">
							<span class="label">Load more posts</span>
						</button>
					</div>
				</div>
				<button type="button" class="wp-block-button__link" data-next="${ BUTTON_NEXT_URL }">
					<span class="label">Load more posts</span>
				</button>
			</div>
		`;

		require( './view.js' );

		document.querySelector( `button[data-next="${ OTHER_ORIGIN_NEXT_URL }"]` ).click();

		expect( requestedUrls ).toHaveLength( 0 );
	} );

	it( 'refuses a same-origin URL whose path is not the REST root, even with a route-naming query parameter', () => {
		clickLoadMore( `${ window.location.origin }/wp-content/uploads/payload.txt?rest_route=/newspack-blocks/v1/articles` );

		expect( requestedUrls ).toHaveLength( 0 );
	} );

	it( 'refuses a URL whose path names the articles endpoint but whose query string names a different route', () => {
		clickLoadMore( `${ window.location.origin }/wp-json/newspack-blocks/v1/articles?rest_route=/wp/v2/types/post` );

		expect( requestedUrls ).toHaveLength( 0 );
	} );

	it( 'refuses a route override under an unusual query-key spelling', () => {
		clickLoadMore( `${ window.location.origin }/wp-json/newspack-blocks/v1/articles?${ encodeURIComponent( ' rest_route' ) }=/wp/v2/types/post` );

		expect( requestedUrls ).toHaveLength( 0 );
	} );

	it( 'does not let a stray data-post-id value smuggle an extra query parameter into the request', () => {
		document.body.innerHTML = `
			<div class="wp-block-newspack-blocks-homepage-articles has-more-article-ids">
				<span data-post-id="1&amp;rest_route=/wp/v2/types/post"></span>
			</div>
			<div class="wp-block-newspack-blocks-homepage-articles has-more-button">
				<div data-posts data-current-post-id="2"></div>
				<button type="button" class="wp-block-button__link" data-next="${ BUTTON_NEXT_URL }">
					<span class="label">Load more posts</span>
				</button>
			</div>
		`;

		require( './view.js' );

		document.querySelector( 'button[data-next]' ).click();

		expect( requestedUrls ).toHaveLength( 1 );
		expect( requestedUrls[ 0 ] ).not.toContain( 'rest_route' );
	} );

	it( 'accepts a real server-rendered next URL carrying the array-valued block attributes WordPress always encodes', () => {
		clickLoadMore( SERVER_RENDERED_NEXT_URL );

		expect( requestedUrls ).toHaveLength( 1 );
		expect( requestedUrls[ 0 ] ).toContain( 'postType' );
	} );

	it( 'accepts a server-rendered next URL for a block with a custom-taxonomy filter configured', () => {
		// add_query_arg() nests an array-of-objects attribute (this block's
		// customTaxonomies filter) two levels deep: name[0][slug] and
		// name[0][terms][0].
		clickLoadMore(
			'/wp-json/newspack-blocks/v1/articles?customTaxonomies%5B0%5D%5Bslug%5D=format&customTaxonomies%5B0%5D%5Bterms%5D%5B0%5D=5&page=2'
		);

		expect( requestedUrls ).toHaveLength( 1 );
		expect( requestedUrls[ 0 ] ).toContain( 'customTaxonomies' );
	} );

	describe( "the response's next URL", () => {
		const ITEMS = [ { html: '<article data-post-id="5"></article>' } ];

		it( 'does not store or fetch a next URL on another origin', () => {
			responses.push( { items: ITEMS, next: `${ OTHER_ORIGIN_NEXT_URL }/wp-json/newspack-blocks/v1/articles?page=3` } );

			clickLoadMore( BUTTON_NEXT_URL );
			document.querySelector( 'button[data-next]' ).click();

			expect( requestedUrls ).toHaveLength( 1 );
			expect( document.querySelector( 'button' ).getAttribute( 'data-next' ) ).toBe( BUTTON_NEXT_URL );
			expect( document.querySelector( '.wp-block-newspack-blocks-homepage-articles' ).classList.contains( 'has-more-button' ) ).toBe( false );
		} );

		it( 'follows a next URL shaped like the endpoint returns it, with an encoded "&" in a text attribute', () => {
			// The endpoint encodes each attribute value, so a section header
			// of "News & Events" travels as one value, not as a stray key.
			const ENDPOINT_NEXT_URL = `${ window.location.origin }/wp-json/newspack-blocks/v1/articles?sectionHeader=News%20%26%20Events&postType%5B0%5D=post&page=3`;
			responses.push( { items: ITEMS, next: ENDPOINT_NEXT_URL } );

			clickLoadMore( BUTTON_NEXT_URL );
			document.querySelector( 'button[data-next]' ).click();

			expect( requestedUrls ).toHaveLength( 2 );
			const followedParams = new URL( requestedUrls[ 1 ] ).searchParams;
			expect( followedParams.get( 'sectionHeader' ) ).toBe( 'News & Events' );
			expect( followedParams.get( 'page' ) ).toBe( '3' );
		} );
	} );

	describe( 'URL shapes', () => {
		const usePlainPermalinks = () => {
			setArticlesUrl( `${ window.location.origin }/index.php?rest_route=/newspack-blocks/v1/articles` );
		};

		it( 'accepts a plain-permalink next URL that names the articles route', () => {
			usePlainPermalinks();

			clickLoadMore( '/index.php?rest_route=/newspack-blocks/v1/articles&amp;postType%5B0%5D=post&amp;page=2' );

			expect( requestedUrls ).toHaveLength( 1 );
			expect( requestedUrls[ 0 ] ).toContain( 'rest_route' );
		} );

		it( 'accepts a plain-permalink next URL whose route is percent-encoded, as the endpoint builds it', () => {
			usePlainPermalinks();

			clickLoadMore( '/index.php?rest_route=%2Fnewspack-blocks%2Fv1%2Farticles&amp;page=3' );

			expect( requestedUrls ).toHaveLength( 1 );
		} );

		it( 'refuses a plain-permalink next URL naming more than one route, even when the last names the articles route', () => {
			usePlainPermalinks();

			clickLoadMore( '/index.php?rest_route=/wp/v2/types/post&amp;rest_route=/newspack-blocks/v1/articles' );

			expect( requestedUrls ).toHaveLength( 0 );
		} );

		it( 'accepts a next URL for a block with a large selection of terms', () => {
			const categories = Array.from( { length: 400 }, ( _, i ) => `categories%5B${ i }%5D=${ i + 1 }` ).join( '&amp;' );

			clickLoadMore( `/wp-json/newspack-blocks/v1/articles?${ categories }&amp;page=2` );

			expect( requestedUrls ).toHaveLength( 1 );
		} );

		it( 'refuses a same-origin page whose permalink merely ends in the articles route', () => {
			clickLoadMore( '/some-page/newspack-blocks/v1/articles' );

			expect( requestedUrls ).toHaveLength( 0 );
		} );

		it( 'accepts the articles route under a non-default REST prefix', () => {
			setArticlesUrl( `${ window.location.origin }/api/newspack-blocks/v1/articles` );

			clickLoadMore( '/api/newspack-blocks/v1/articles?page=2' );

			expect( requestedUrls ).toHaveLength( 1 );
		} );

		it( 'refuses the default REST path when the endpoint lives under a different prefix', () => {
			setArticlesUrl( `${ window.location.origin }/api/newspack-blocks/v1/articles` );

			clickLoadMore( '/wp-json/newspack-blocks/v1/articles?page=2' );

			expect( requestedUrls ).toHaveLength( 0 );
		} );

		it( 'accepts the articles route when the endpoint carries an unrelated query parameter', () => {
			setArticlesUrl( `${ window.location.origin }/wp-json/newspack-blocks/v1/articles?lang=fr` );

			clickLoadMore( '/wp-json/newspack-blocks/v1/articles?lang=fr&amp;page=2' );

			expect( requestedUrls ).toHaveLength( 1 );
		} );

		it( "accepts the endpoint's own origin when it differs from the page's", () => {
			setArticlesUrl( 'https://news.example.test/wp-json/newspack-blocks/v1/articles' );

			clickLoadMore( 'https://news.example.test/wp-json/newspack-blocks/v1/articles?page=2' );

			expect( requestedUrls ).toHaveLength( 1 );
		} );

		it( 'ignores a REST link in the page, which no longer anchors the check', () => {
			document.head.innerHTML = '<link rel="https://api.w.org/" href="https://example.test/wp-json/" />';

			clickLoadMore( 'https://example.test/wp-json/newspack-blocks/v1/articles?page=2' );

			expect( requestedUrls ).toHaveLength( 0 );
		} );

		it( 'refuses every URL when the endpoint was not printed with the script', () => {
			delete window.newspackBlocksHomepageArticles;

			clickLoadMore( BUTTON_NEXT_URL );

			expect( requestedUrls ).toHaveLength( 0 );
		} );
	} );
} );
