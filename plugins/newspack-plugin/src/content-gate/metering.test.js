/**
 * The meter reads its allowance from a `type="application/json"` element the server
 * prints, and reads it when it runs rather than when the file loads. A performance
 * optimizer can hold an inline script back while letting the metering file through, and
 * a meter running without its allowance leaves every metered article readable, because
 * metering makes the server send the whole article.
 */

const SETTINGS = {
	count: 2,
	period: 'month',
	gate_id: 84,
	meter_key: 'news',
	post_id: 32,
	excerpt: '<p>Teaser.</p>',
};

/**
 * Render the page the server sends for a metered post: the whole article, the gate
 * hidden, and optionally the allowance element.
 *
 * @param {Object|null} settings Allowance to print, or null to print none.
 */
function renderMeteredPage( settings ) {
	document.body.innerHTML =
		'<div class="entry-content"><p>Full article.</p></div>' +
		'<div style="display:none"><div class="newspack-content-gate__gate newspack-content-gate__inline-gate">Gate</div></div>';
	document.body.className = '';
	if ( settings ) {
		printSettings( settings );
	}
}

/**
 * Append the allowance element to the page.
 *
 * @param {Object} settings Allowance to print.
 */
function printSettings( settings ) {
	const element = document.createElement( 'script' );
	element.type = 'application/json';
	element.id = 'newspack-content-gate-metering-settings';
	element.textContent = JSON.stringify( settings );
	document.body.appendChild( element );
}

/**
 * Load metering.js fresh and return the callback it queued on window.newspackRAS.
 *
 * @return {Function} The queued meter callback.
 */
function loadMeterCallback() {
	jest.isolateModules( () => {
		require( './metering' );
	} );
	return window.newspackRAS[ window.newspackRAS.length - 1 ];
}

/**
 * A reader-activation double with an in-memory store.
 *
 * @param {Object} stored Initial store contents, keyed by store key.
 *
 * @return {Object} The double, with a `store` and recorded `activities`.
 */
function createRAS( stored = {} ) {
	const activities = [];
	return {
		activities,
		store: {
			get: key => stored[ key ],
			set: ( key, value ) => {
				stored[ key ] = value;
			},
		},
		dispatchActivity: ( action, data ) => activities.push( { action, data } ),
	};
}

describe( 'content gate metering', () => {
	beforeEach( () => {
		window.newspackRAS = [];
	} );

	it( 'reads the allowance that only reaches the page after the module has loaded', () => {
		// The page the optimizer serves: the article and the gate, no allowance yet.
		renderMeteredPage( null );
		const meter = loadMeterCallback();

		printSettings( SETTINGS );
		const ras = createRAS();
		meter( ras );

		expect( ras.store.get( 'metering-news' ).content ).toEqual( [ 32 ] );
		expect( document.querySelector( '.newspack-content-gate__gate' ) ).toBeNull();
	} );

	it( 'locks the article once the allowance is spent', () => {
		renderMeteredPage( SETTINGS );
		const meter = loadMeterCallback();
		// An allowance that has not rolled over yet, so the two recorded views stand.
		const unexpired = Math.floor( Date.now() / 1000 ) + 400 * 86400;

		meter( createRAS( { 'metering-news': { content: [ 1, 2 ], expiration: unexpired } } ) );

		expect( document.body.classList.contains( 'newspack-content-locked' ) ).toBe( true );
		expect( document.querySelector( '.entry-content' ).innerHTML ).toContain( 'Teaser.' );
		// The fade applies to the element right before the gate, so the gate has to follow the teaser.
		expect( document.querySelector( '.newspack-content-gate__gate' ).previousElementSibling.textContent ).toBe( 'Teaser.' );
	} );

	it( 'removes marked content outside the article only when it locks', () => {
		const marked = '<a data-newspack-metered-content>Download PDF</a>';
		const unexpired = Math.floor( Date.now() / 1000 ) + 400 * 86400;
		const meterWithViews = content => {
			renderMeteredPage( SETTINGS );
			document.body.insertAdjacentHTML( 'afterbegin', marked + '<a>Subscribe</a>' );
			loadMeterCallback()( createRAS( { 'metering-news': { content, expiration: unexpired } } ) );
			return [ ...document.querySelectorAll( 'a' ) ].map( link => link.textContent );
		};

		expect( meterWithViews( [ 1 ] ) ).toEqual( [ 'Download PDF', 'Subscribe' ] );
		expect( meterWithViews( [ 1, 2 ] ) ).toEqual( [ 'Subscribe' ] );
	} );

	it( 'removes marked content from a page with no article element', () => {
		renderMeteredPage( SETTINGS );
		document.querySelector( '.entry-content' ).outerHTML = '<a data-newspack-metered-content>Download PDF</a>';
		loadMeterCallback()( createRAS( { 'metering-news': { content: [ 1, 2 ], expiration: Math.floor( Date.now() / 1000 ) + 400 * 86400 } } ) );

		expect( document.querySelector( 'a' ) ).toBeNull();
	} );

	it( 'removes prompts from a locked article, except the ones set to show on gated content', () => {
		renderMeteredPage( SETTINGS );
		document
			.querySelector( '.entry-content' )
			.insertAdjacentHTML(
				'beforeend',
				'<div id="page-position-marker_default" class="page-position-marker"></div><div id="page-position-marker_kept" class="page-position-marker"></div>'
			);
		document.body.insertAdjacentHTML(
			'beforeend',
			'<div id="default" class="newspack-popup"></div><div id="kept" class="newspack-popup" data-show-on-gated-views></div>'
		);
		const openOverlays = [ 'prompt_default', 'prompt_kept', 'auth-modal' ];
		const ras = {
			...createRAS( { 'metering-news': { content: [ 1, 2 ], expiration: Math.floor( Date.now() / 1000 ) + 400 * 86400 } } ),
			overlays: {
				get: () => openOverlays,
				remove: overlay => openOverlays.splice( openOverlays.indexOf( overlay ), 1 ),
			},
		};

		loadMeterCallback()( ras );

		const ids = selector => [ ...document.querySelectorAll( selector ) ].map( element => element.id );
		expect( ids( '.newspack-popup' ) ).toEqual( [ 'kept' ] );
		expect( openOverlays ).toEqual( [ 'prompt_kept', 'auth-modal' ] );
		// Without its marker, a scroll-triggered prompt would never be revealed.
		expect( ids( '.entry-content .page-position-marker' ) ).toEqual( [ 'page-position-marker_kept' ] );
	} );

	describe( 'reset', () => {
		const now = () => Math.floor( Date.now() / 1000 );

		it( "clears the views once the stored reset passes and moves to the server's next reset", () => {
			const nextReset = now() + 86400;
			renderMeteredPage( { ...SETTINGS, expiration: nextReset } );
			const ras = createRAS( { 'metering-news': { content: [ 1, 2 ], expiration: now() - 60 } } );

			loadMeterCallback()( ras );

			expect( ras.store.get( 'metering-news' ) ).toEqual( { content: [ 32 ], expiration: nextReset } );
		} );

		it( 'keeps the views and adopts an earlier server reset that is still ahead', () => {
			const earlierReset = now() + 3600;
			renderMeteredPage( { ...SETTINGS, expiration: earlierReset } );
			const ras = createRAS( { 'metering-news': { content: [ 1, 2 ], expiration: now() + 86400 } } );

			loadMeterCallback()( ras );

			expect( document.body.classList.contains( 'newspack-content-locked' ) ).toBe( true );
			expect( ras.store.get( 'metering-news' ).expiration ).toBe( earlierReset );
		} );

		it( 'resets on a page cached before the reset, using the reset after it', () => {
			const passedReset = now() - 60;
			const followingReset = now() + 7 * 86400;
			renderMeteredPage( { ...SETTINGS, expiration: passedReset, next_expiration: followingReset } );
			const meter = loadMeterCallback();

			const lastPeriodRAS = createRAS( { 'metering-news': { content: [ 1, 2 ], expiration: passedReset } } );
			meter( lastPeriodRAS );
			expect( lastPeriodRAS.store.get( 'metering-news' ) ).toEqual( { content: [ 32 ], expiration: followingReset } );

			// A reader already counting against the new period keeps their views.
			const thisPeriodRAS = createRAS( { 'metering-news': { content: [ 1 ], expiration: followingReset } } );
			meter( thisPeriodRAS );
			expect( thisPeriodRAS.store.get( 'metering-news' ) ).toEqual( { content: [ 1, 32 ], expiration: followingReset } );
		} );
	} );

	it( 'leaves an unmetered page alone when no allowance element is present', () => {
		renderMeteredPage( null );
		const meter = loadMeterCallback();

		meter( createRAS() );

		expect( document.querySelector( '.newspack-content-gate__gate' ) ).not.toBeNull();
		expect( document.querySelector( '.entry-content' ).textContent ).toBe( 'Full article.' );
	} );
} );
