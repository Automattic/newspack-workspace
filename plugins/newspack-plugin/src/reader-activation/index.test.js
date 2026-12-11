import {
	store,
	attachNewsletterFormListener,
	dispatchActivity,
	getActivities,
	getUniqueActivitiesBy,
	setReaderEmail,
	setAuthenticated,
	getReader,
	register,
} from './index';
import { on, off } from './events';

describe( 'newspackReaderActivation', () => {
	it( 'should emit an event on dispatchActivity', () => {
		const callback = jest.fn();
		on( 'activity', callback );
		dispatchActivity( 'test-emit-on', { test: 'test' } );
		expect( callback ).toHaveBeenCalled();
	} );
	it( 'should not emit to removed listener', () => {
		const callback = jest.fn();
		on( 'activity', callback );
		off( 'activity', callback );
		dispatchActivity( 'test-emit-off', { test: 'test' } );
		expect( callback ).not.toHaveBeenCalled();
	} );
	it( 'should store data and emit an event when setting store key', () => {
		const callback = jest.fn();
		on( 'data', callback );
		store.set( 'test-set', 'test' );
		expect( callback ).toHaveBeenCalled();
		expect( store.get( 'test-set' ) ).toEqual( 'test' );
	} );
	it( 'should dispatchActivity activities', () => {
		const activity = {
			action: 'test',
			data: {
				test: 'test',
			},
			timestamp: 1234567890,
		};
		dispatchActivity( activity.action, activity.data, activity.timestamp );
		expect( getActivities( 'test' ) ).toEqual( [ activity ] );
	} );
	it( 'should dispatchActivity activities with a timestamp', () => {
		const activity = {
			action: 'test-timestamp',
			data: {
				test: 'test',
			},
		};
		dispatchActivity( activity.action, activity.data );
		expect( typeof getActivities( 'test-timestamp' )[ 0 ].timestamp ).toBe( 'number' );
	} );
	it( 'should get unique activities by key', () => {
		const activity1 = {
			action: 'test-unique',
			data: {
				foo: 'bar',
				test: 'test',
			},
		};
		const activity2 = {
			action: 'test-unique',
			data: {
				test: 'test',
			},
		};
		dispatchActivity( activity1.action, activity1.data );
		dispatchActivity( activity2.action, activity2.data );
		expect( getUniqueActivitiesBy( 'test-unique', 'test' ).length ).toEqual( 1 );
	} );
	it( 'should get unique activities by iteratee', () => {
		const activity1 = {
			action: 'test-unique-iteratee',
			data: {
				test: 'test',
			},
		};
		const activity2 = {
			action: 'test-unique-iteratee',
			data: {
				test: 'test',
			},
		};
		dispatchActivity( activity1.action, activity1.data );
		dispatchActivity( activity2.action, activity2.data );
		expect( getUniqueActivitiesBy( 'test-unique-iteratee', activity => activity.data.test ).length ).toEqual( 1 );
	} );
	it( 'should store reader email', () => {
		const email = 'test@example.com';
		setReaderEmail( email );
		expect( getReader().email ).toEqual( email );
	} );
	it( 'should store reader authentication', () => {
		expect( getReader().authenticated ).toBeFalsy();
		setAuthenticated( true );
		expect( getReader().authenticated ).toEqual( true );
	} );
	it( 'should emit an event when reader is updated', () => {
		const callback = jest.fn();
		on( 'reader', callback );
		setReaderEmail( 'test@example.com' );
		expect( callback ).toHaveBeenCalled();
	} );
} );

describe( 'init() post-logout clearing (NPPM-2721)', () => {
	// Exercise the real, blog-scoped namespace (np_reader_<blog_id>_*), not the
	// fallback np_reader_* prefix — the bug is specifically about the blog-scoped
	// store_prefix, so a regression in its propagation must be caught here.
	const BLOG_ID = 123;
	const STORE_PREFIX = `np_reader_${ BLOG_ID }_`;
	const storeKey = key => STORE_PREFIX + key;
	const readStore = key => localStorage.getItem( storeKey( key ) );

	beforeEach( () => {
		// Each Store() re-instantiation registers a 1s sync setInterval. Fake
		// timers keep those leaked intervals inert across isolateModules reloads.
		jest.useFakeTimers();
	} );
	afterEach( () => {
		jest.clearAllTimers();
		jest.useRealTimers();
		// Reset the global between tests so a test that throws mid-bootInit can't leak
		// newspack_reader_data (items cache / read_only_keys) into the next test.
		delete window.newspack_reader_data;
	} );

	/**
	 * Boot the reader-activation module in isolation.
	 *
	 * @param {Object}   opts
	 * @param {Object}   opts.storage       Logical store keys → values, seeded under STORE_PREFIX.
	 * @param {Object}   opts.rawStorage    Literal localStorage keys → values (e.g. a sibling namespace).
	 * @param {Object}   opts.config        newspack_ras_config overrides.
	 * @param {Object}   opts.cookies       Cookie name → value.
	 * @param {Object}   opts.serverItems   Server-localized reader-data items (key → raw value). Seeded
	 *                                      into newspack_reader_data.items as encoded values, mirroring
	 *                                      how the server localizes them for rehydrate() to consume.
	 * @param {string[]} opts.readOnlyKeys  newspack_reader_data.read_only_keys (e.g. is_donor).
	 * @param {Function} opts.beforeRequire Hook run after seeding, just before the module loads.
	 */
	function bootInit( { storage = {}, rawStorage = {}, config = {}, cookies = {}, serverItems = null, readOnlyKeys = null, beforeRequire } = {} ) {
		// Reset singleton flags and storage backing.
		delete window.newspackRASInitialized;
		delete window.newspackReaderActivation;
		localStorage.clear();
		// Expire all cookies first.
		document.cookie.split( ';' ).forEach( c => {
			const name = c.split( '=' )[ 0 ].trim();
			if ( name ) {
				document.cookie = `${ name }=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`;
			}
		} );
		// store_prefix drives the store namespace and is read by store.js at
		// module-eval time, so it must be set before the require below. Reset it
		// fresh each call so a prior test's items cache / prefix can't leak in.
		window.newspack_reader_data = { store_prefix: STORE_PREFIX };
		if ( serverItems ) {
			// The server localizes reader-data items as encoded (JSON-stringified)
			// values; store.rehydrate() decodes them. Mirror that wire shape.
			window.newspack_reader_data.items = Object.fromEntries( Object.entries( serverItems ).map( ( [ k, v ] ) => [ k, JSON.stringify( v ) ] ) );
		}
		if ( readOnlyKeys ) {
			window.newspack_reader_data.read_only_keys = readOnlyKeys;
		}
		Object.entries( storage ).forEach( ( [ k, v ] ) => {
			localStorage.setItem( storeKey( k ), JSON.stringify( v ) );
		} );
		Object.entries( rawStorage ).forEach( ( [ k, v ] ) => {
			localStorage.setItem( k, JSON.stringify( v ) );
		} );
		Object.entries( cookies ).forEach( ( [ k, v ] ) => {
			document.cookie = `${ k }=${ v }; path=/`;
		} );
		window.newspack_ras_config = { cid_cookie: 'np_cid', ...config };
		if ( beforeRequire ) {
			beforeRequire();
		}
		jest.isolateModules( () => require( './index' ) );
	}

	it( 'fresh-logout divergence triggers the clear (and leaves sibling namespaces alone)', () => {
		bootInit( {
			storage: {
				reader: { email: 'old@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
				is_donor: true,
			},
			// A different blog's namespace must NOT be wiped — guards prefix scoping.
			rawStorage: { np_reader_456_is_donor: true },
			config: { authenticated_email: '' },
		} );
		expect( readStore( 'activity' ) ).toBeNull();
		expect( readStore( 'is_donor' ) ).toBeNull();
		const reader = JSON.parse( readStore( 'reader' ) );
		expect( reader.email ).toBeUndefined();
		expect( reader.authenticated ).toBe( false );
		// Sibling blog namespace untouched.
		expect( localStorage.getItem( 'np_reader_456_is_donor' ) ).not.toBeNull();
	} );

	it( 'already-contaminated divergence triggers the clear', () => {
		// State left behind by the pre-fix init(): authenticated already false,
		// but the prior email and identity artifacts are still there.
		bootInit( {
			storage: {
				reader: { email: 'old@example.com', authenticated: false },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
				is_donor: true,
			},
			config: { authenticated_email: '' },
		} );
		expect( readStore( 'activity' ) ).toBeNull();
		expect( readStore( 'is_donor' ) ).toBeNull();
		const reader = JSON.parse( readStore( 'reader' ) );
		expect( reader.email ).toBeUndefined();
	} );

	it( 'anonymous-with-intention preserves activity (no clear)', () => {
		bootInit( {
			storage: {
				reader: { email: 'pending@example.com', authenticated: false },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
			},
			cookies: { np_auth_intention: 'pending@example.com' },
			config: { authenticated_email: '' },
		} );
		expect( readStore( 'activity' ) ).not.toBeNull();
	} );

	it( 'authenticated reader page refresh preserves activity (no clear)', () => {
		bootInit( {
			storage: {
				reader: { email: 'still@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
			},
			config: { authenticated_email: 'still@example.com' },
		} );
		expect( readStore( 'activity' ) ).not.toBeNull();
	} );

	it( 'stale anonymous config with a valid np_auth_reader cookie does NOT wipe (cached-page guard)', () => {
		// A full-page-cached anonymous config (empty authenticated_email) served to
		// a browser that now holds a valid auth cookie must not wipe the reader's
		// data — otherwise attachAuthCookiesListener() bails on the present cookie
		// and nothing rehydrates it. Regression guard for the cached-page scenario.
		bootInit( {
			storage: {
				reader: { email: 'member@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
				is_donor: true,
			},
			cookies: { np_auth_reader: 'member@example.com' },
			config: { authenticated_email: '' },
		} );
		expect( readStore( 'activity' ) ).not.toBeNull();
		expect( readStore( 'is_donor' ) ).not.toBeNull();
	} );

	it( 'a casing-only email difference does NOT wipe (email normalization)', () => {
		// Stored email and the in-progress intention cookie are the same address with
		// different casing. Comparison must be case-insensitive so this isn't treated
		// as an orphaned identity. %40 = @ (getCookie decodeURIComponent-decodes).
		bootInit( {
			storage: {
				reader: { email: 'subscriber_1@example.com', authenticated: false },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
			},
			cookies: { np_auth_intention: 'Subscriber_1%40Example.com' },
			config: { authenticated_email: '' },
		} );
		expect( readStore( 'activity' ) ).not.toBeNull();
	} );

	it( 'post-clear init() does not re-write the reader key', () => {
		// Pins the reseed double-duty invariant: clear()'s _set('reader', ...) leaves
		// init()'s equality check satisfied so the trailing store.set('reader', ...) is
		// skipped. Counting writes to the reader key survives the isolateModules
		// boundary (Storage.prototype is global), unlike the in-module event bus. A
		// regression that dropped the equality guard would write 'reader' twice.
		const setItemSpy = jest.spyOn( Storage.prototype, 'setItem' );
		bootInit( {
			storage: {
				reader: { email: 'old@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
			},
			config: { authenticated_email: '' },
			// Discard the seeding writes; count only what init()+clear() write.
			beforeRequire: () => setItemSpy.mockClear(),
		} );
		const readerWrites = setItemSpy.mock.calls.filter( call => call[ 0 ] === storeKey( 'reader' ) );
		expect( readerWrites ).toHaveLength( 1 ); // the clear() reseed only.
		setItemSpy.mockRestore();
	} );

	it( 'pure anonymous bootstrap with no prior data does not throw', () => {
		expect( () =>
			bootInit( {
				config: { authenticated_email: '' },
			} )
		).not.toThrow();
		const reader = JSON.parse( readStore( 'reader' ) );
		expect( reader.authenticated ).toBe( false );
		expect( reader.email ).toBeUndefined();
	} );

	it( 'authenticated switch A→B wipes the prior reader data', () => {
		bootInit( {
			storage: {
				reader: { email: 'a@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
				is_donor: true,
			},
			config: { authenticated_email: 'b@example.com' },
		} );
		expect( readStore( 'activity' ) ).toBeNull();
		expect( readStore( 'is_donor' ) ).toBeNull();
		const reader = JSON.parse( readStore( 'reader' ) );
		expect( reader.email ).toBe( 'b@example.com' );
		expect( reader.authenticated ).toBe( true );
	} );

	it( "authenticated switch A→B restores reader B's own server data after the clear", () => {
		// The wipe correctly drops reader A's carryover, but clearReaderStore() also
		// empties newspack_reader_data.items, which would make init()'s trailing
		// store.rehydrate() a no-op — leaving reader B briefly missing its OWN
		// server-localized read-only flags (e.g. reading as a non-donor for prompt
		// segmentation) until the next navigation. The authenticated switch pageload
		// is not full-page cached, so the server localizes B's items; they must be
		// rehydrated after the clear (NPPM-2899 inverse gap).
		bootInit( {
			storage: {
				reader: { email: 'a@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
				is_donor: true, // reader A's client-persisted flag.
			},
			// Reader B's own server-side read-only state, as localized for the switch
			// pageload. is_donor:false (≠ A's true) proves it's B's value, not A's leftover.
			serverItems: { is_donor: false, is_newsletter_subscriber: true },
			readOnlyKeys: [ 'is_donor', 'is_newsletter_subscriber' ],
			config: { authenticated_email: 'b@example.com' },
		} );
		// Reader A's writable carryover is gone — cross-reader isolation still holds.
		expect( readStore( 'activity' ) ).toBeNull();
		// Reader B's own server data is restored, not lost for the switch pageload.
		expect( JSON.parse( readStore( 'is_donor' ) ) ).toBe( false );
		expect( JSON.parse( readStore( 'is_newsletter_subscriber' ) ) ).toBe( true );
		const reader = JSON.parse( readStore( 'reader' ) );
		expect( reader.email ).toBe( 'b@example.com' );
		expect( reader.authenticated ).toBe( true );
	} );

	it( "authenticated switch A→B wipes even with reader B's np_auth_reader cookie present", () => {
		// The account-switch trigger deliberately ignores np_auth_reader — that cookie
		// only guards *anonymous* full-page-cached responses, and authenticated
		// pageloads bypass the cache. A real A→B pageload carries B's own
		// np_auth_reader cookie, so init() must wire the inputs through such that the
		// clear still fires and reader A's data can't leak to B. This is the headline
		// safety claim; the predicate suite covers it directly, this proves the call site.
		bootInit( {
			storage: {
				reader: { email: 'a@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
				is_donor: true,
			},
			cookies: { np_auth_reader: 'b@example.com' },
			config: { authenticated_email: 'b@example.com' },
		} );
		expect( readStore( 'activity' ) ).toBeNull();
		expect( readStore( 'is_donor' ) ).toBeNull();
		const reader = JSON.parse( readStore( 'reader' ) );
		expect( reader.email ).toBe( 'b@example.com' );
		expect( reader.authenticated ).toBe( true );
	} );

	it( 'logout clear does NOT restore server items even when present (authenticated gate)', () => {
		// The post-clear restore is gated on `authenticated`, so only an account
		// switch (A→B) repopulates the namespace. A logout pageload is anonymous, so
		// even if the server localized items they must NOT be restored — the namespace
		// stays empty. Guards against a regression that drops the `authenticated` gate
		// and wipes-then-repopulates on logout.
		bootInit( {
			storage: {
				reader: { email: 'a@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
				is_donor: true,
			},
			serverItems: { is_donor: true, is_newsletter_subscriber: true },
			readOnlyKeys: [ 'is_donor', 'is_newsletter_subscriber' ],
			config: { authenticated_email: '' },
		} );
		expect( readStore( 'activity' ) ).toBeNull();
		expect( readStore( 'is_donor' ) ).toBeNull();
		expect( readStore( 'is_newsletter_subscriber' ) ).toBeNull();
		const reader = JSON.parse( readStore( 'reader' ) );
		expect( reader.email ).toBeUndefined();
		expect( reader.authenticated ).toBe( false );
	} );

	it( 'same-reader re-auth (A→A) preserves activity', () => {
		bootInit( {
			storage: {
				reader: { email: 'a@example.com', authenticated: true },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
			},
			config: { authenticated_email: 'a@example.com' },
		} );
		expect( readStore( 'activity' ) ).not.toBeNull();
	} );

	it( 'unauthenticated email lead logging in under a different email preserves carryover', () => {
		bootInit( {
			storage: {
				reader: { email: 'lead@example.com', authenticated: false },
				activity: [ { action: 'article_view', data: { post_id: 1 }, timestamp: 0 } ],
			},
			config: { authenticated_email: 'different@example.com' },
		} );
		expect( readStore( 'activity' ) ).not.toBeNull();
	} );
} );

describe( 'shouldClearReaderData (NPPM-2899)', () => {
	let shouldClearReaderData;
	beforeAll( () => {
		// Pre-set the RAS-init guard so requiring the module doesn't run init().
		window.newspackRASInitialized = true;
		( { shouldClearReaderData } = require( './index' ) );
	} );
	afterAll( () => {
		delete window.newspackRASInitialized;
	} );

	const reader = ( email, authenticated ) => ( { email, authenticated } );

	it( 'clears on authenticated A→B switch', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: 'b@example.com',
				initialEmail: 'b@example.com',
				storedReader: reader( 'a@example.com', true ),
				hasAuthReaderCookie: true,
			} )
		).toBe( true );
	} );

	it( 'does NOT clear when an unauthenticated email lead logs in under a different email', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: 'b@example.com',
				initialEmail: 'b@example.com',
				storedReader: reader( 'lead@example.com', false ),
				hasAuthReaderCookie: true,
			} )
		).toBe( false );
	} );

	it( 'does NOT clear on same-reader re-auth (A→A), case-insensitively', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: 'A@Example.com',
				initialEmail: 'A@Example.com',
				storedReader: reader( 'a@example.com', true ),
				hasAuthReaderCookie: true,
			} )
		).toBe( false );
	} );

	it( 'does NOT clear on anonymous→login with no stored email', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: 'a@example.com',
				initialEmail: 'a@example.com',
				storedReader: {},
				hasAuthReaderCookie: true,
			} )
		).toBe( false );
	} );

	it( 'clears on fresh logout (server anonymous, stored still authenticated)', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: '',
				initialEmail: '',
				storedReader: reader( 'a@example.com', true ),
				hasAuthReaderCookie: false,
			} )
		).toBe( true );
	} );

	it( 'clears on orphaned leftover (server anonymous, stored email ≠ intention)', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: '',
				initialEmail: '',
				storedReader: reader( 'old@example.com', false ),
				hasAuthReaderCookie: false,
			} )
		).toBe( true );
	} );

	it( 'does NOT clear on a cached anonymous page served to a still-authenticated browser', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: '',
				initialEmail: '',
				storedReader: reader( 'a@example.com', true ),
				hasAuthReaderCookie: true,
			} )
		).toBe( false );
	} );

	it( 'does NOT clear on an orphaned email that matches the intention by casing only', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: '',
				initialEmail: 'A@Example.com',
				storedReader: reader( 'a@example.com', false ),
				hasAuthReaderCookie: false,
			} )
		).toBe( false );
	} );

	it( 'clears on authenticated A→B switch even with no auth cookie', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: 'b@example.com',
				initialEmail: 'b@example.com',
				storedReader: reader( 'a@example.com', true ),
				hasAuthReaderCookie: false,
			} )
		).toBe( true );
	} );

	it( 'treats a truthy-but-not-true authenticated flag as not authenticated', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: '',
				initialEmail: 'a@example.com',
				storedReader: { email: 'a@example.com', authenticated: 1 },
				hasAuthReaderCookie: false,
			} )
		).toBe( false );
	} );

	it( 'does NOT clear with empty inputs', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: '',
				initialEmail: '',
				storedReader: {},
				hasAuthReaderCookie: false,
			} )
		).toBe( false );
	} );

	it( 'does NOT clear when storedReader is null (fresh browser, getReader() returned null)', () => {
		// optional chaining + `|| ''` must tolerate a null storedReader on anonymous→login.
		expect(
			shouldClearReaderData( {
				authenticatedEmail: 'a@example.com',
				initialEmail: 'a@example.com',
				storedReader: null,
				hasAuthReaderCookie: false,
			} )
		).toBe( false );
	} );

	it( 'does NOT clear with null/undefined initialEmail and storedReader', () => {
		expect(
			shouldClearReaderData( {
				authenticatedEmail: '',
				initialEmail: undefined,
				storedReader: undefined,
				hasAuthReaderCookie: false,
			} )
		).toBe( false );
	} );
} );

describe( 'register() transport options', () => {
	beforeEach( () => {
		// A prior describe block's afterEach deletes window.newspack_reader_data
		// and doesn't restore it; re-seed it so dispatchActivity()'s store.add()
		// (via assertNotReadOnly's bare newspack_reader_data reference) doesn't
		// throw a ReferenceError on the register() success path.
		global.newspack_reader_data = {};
		global.newspack_ras_config = {
			frontend_registration_url: 'https://test.test/wp-json/newspack/v1/reader-activation/register',
			frontend_registration_integrations: {
				'form-capture': { key: 'test-key', label: 'Form Capture' },
			},
		};
		global.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: true,
				json: () => Promise.resolve( { success: true, status: 'created', email: 'a@b.co', skipped_metadata_keys: [] } ),
			} )
		);
	} );
	afterEach( () => {
		delete global.newspack_reader_data;
		delete global.newspack_ras_config;
		delete global.fetch;
	} );
	it( 'passes keepalive to fetch when requested', async () => {
		await register( 'a@b.co', 'form-capture', {}, { keepalive: true } );
		expect( global.fetch ).toHaveBeenCalledWith( expect.any( String ), expect.objectContaining( { keepalive: true } ) );
	} );
	it( 'does not set keepalive by default', async () => {
		await register( 'a@b.co', 'form-capture' );
		expect( global.fetch.mock.calls[ 0 ][ 1 ].keepalive ).toBe( false );
	} );
	it( 'uses a pre-acquired captcha token without invoking grecaptcha', async () => {
		global.newspack_ras_config.captcha_site_key = 'site-key';
		global.newspack_ras_config.captcha_version = 'v3';
		// No window.grecaptcha stub: acquisition would reject if attempted.
		await register( 'a@b.co', 'form-capture', {}, { captchaToken: 'warm-token' } );
		const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );
		expect( body[ 'g-recaptcha-response' ] ).toBe( 'warm-token' );
	} );
	describe( 'metadata the server did not store', () => {
		let warn;
		beforeEach( () => {
			warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		} );
		afterEach( () => {
			warn.mockRestore();
		} );
		it( 'warns with the skipped keys, since the request still succeeds', async () => {
			global.fetch = jest.fn( () =>
				Promise.resolve( {
					ok: true,
					json: () =>
						Promise.resolve( {
							success: true,
							status: 'created',
							email: 'a@b.co',
							skipped_metadata_keys: [ 'favorite_color' ],
						} ),
				} )
			);
			await register( 'a@b.co', 'form-capture', { metadata: { favorite_color: 'blue' } } );
			expect( warn ).toHaveBeenCalledWith( expect.stringContaining( 'form-capture' ), [ 'favorite_color' ] );
		} );
		it( 'stays quiet when nothing was skipped', async () => {
			await register( 'a@b.co', 'form-capture' );
			expect( warn ).not.toHaveBeenCalled();
		} );
	} );
	it( 'treats an existing-reader 409 as a successful capture client-side', async () => {
		global.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: false,
				status: 409,
				json: () => Promise.resolve( { code: 'reader_already_exists', message: 'Exists.' } ),
			} )
		);
		// The promise still rejects — callers distinguish created from existing…
		await expect( register( 'known@example.com', 'form-capture' ) ).rejects.toMatchObject( { code: 'reader_already_exists' } );
		// …but the captured identity reaches the client store (read by targeting)…
		expect( getReader().email ).toBe( 'known@example.com' );
		// …and the activity stream records a registration with 'existing' status,
		// not a failure — on sites with returning readers this is the routine outcome.
		const registered = getActivities( 'reader_registered' ).filter( a => a.data.email === 'known@example.com' );
		expect( registered ).toHaveLength( 1 );
		expect( registered[ 0 ].data.status ).toBe( 'existing' );
		expect( getActivities( 'reader_registration_failed' ).filter( a => a.data.email === 'known@example.com' ) ).toHaveLength( 0 );
	} );
	it( 'still records a failure activity for non-conflict errors', async () => {
		global.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: false,
				status: 429,
				json: () => Promise.resolve( { code: 'rate_limit_exceeded', message: 'Too many.' } ),
			} )
		);
		await expect( register( 'limited@example.com', 'form-capture' ) ).rejects.toMatchObject( { code: 'rate_limit_exceeded' } );
		expect( getReader().email ).not.toBe( 'limited@example.com' );
		const failed = getActivities( 'reader_registration_failed' ).filter( a => a.data.email === 'limited@example.com' );
		expect( failed ).toHaveLength( 1 );
	} );
} );

describe( 'newsletter form listener', () => {
	let requests;
	beforeEach( () => {
		window.newspack_reader_data = {
			api_url: 'http://test/wp-json/newspack/v1/reader-data',
			nonce: 'abc',
			read_only_keys: [ 'is_newsletter_subscriber' ],
		};
		window.newspack_ras_config = { is_logged_in: true };
		localStorage.clear();
		requests = [];
		global.fetch = jest.fn(
			( url, options ) =>
				new Promise( resolve => {
					requests.push( { url, options, resolve } );
				} )
		);
		document.body.innerHTML = '';
	} );
	afterEach( () => {
		jest.restoreAllMocks();
		document.body.innerHTML = '';
		delete window.newspack_reader_data;
		delete window.newspack_ras_config;
		delete global.fetch;
	} );
	const settle = () => new Promise( resolve => setTimeout( resolve, 0 ) );
	// The hint is the signup time in seconds, which campaigns read as recent or not.
	const expectRecentSignupHint = () => {
		const hint = store.get( 'newsletter_signup_client' );
		expect( typeof hint ).toBe( 'number' );
		expect( Math.abs( Date.now() / 1000 - hint ) ).toBeLessThan( 5 );
	};
	const respond = ( request, status, responseText ) => {
		request.resolve( { status, json: () => Promise.resolve( JSON.parse( responseText ) ) } );
		return settle();
	};
	const addForm = markup => {
		document.body.insertAdjacentHTML( 'beforeend', markup );
		attachNewsletterFormListener();
		return document.body.lastElementChild;
	};
	const submit = form => form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );

	it( 'sets the client signal on the first-party success event', () => {
		const wrap = addForm( '<div class="newspack-newsletters-subscribe"><form></form></div>' );
		wrap.querySelector( 'form' ).dispatchEvent( new Event( 'newspack-newsletters-subscribe-success' ) );
		expectRecentSignupHint();
		expect( store.get( 'is_newsletter_subscriber' ) ).toBeNull();
		expect( requests ).toEqual( [] );
	} );
	it( 'sets the client signal on a mc4wp submit without calling the endpoint', () => {
		const form = addForm( '<form class="mc4wp-form"></form>' );
		submit( form );
		expectRecentSignupHint();
		expect( requests ).toEqual( [] );
	} );
	it( 'sets the client signal in the Gravity Forms filter and returns the data', async () => {
		let filter;
		window.gform = { utils: { addAsyncFilter: ( name, fn ) => ( filter = fn ) } };
		addForm( '<form class="newspack-subscribe-form" id="gform_1" data-formid="1"></form>' );
		document.dispatchEvent( new CustomEvent( 'gform/post_render', { detail: { formId: 1 } } ) );
		const data = { a: 1 };
		await expect( filter( data ) ).resolves.toBe( data );
		expectRecentSignupHint();
		expect( requests ).toEqual( [] );
		delete window.gform;
	} );
	it( 'checks the server when a Gravity Forms form with the subscribe class submits', async () => {
		let filter;
		window.gform = { utils: { addAsyncFilter: ( name, fn ) => ( filter = fn ) } };
		const subscribeForm = addForm( '<form class="newspack-subscribe-form" id="gform_1" data-formid="1"></form>' );
		document.dispatchEvent( new CustomEvent( 'gform/post_render', { detail: { formId: 1 } } ) );
		const data = { form: subscribeForm };
		await expect( filter( data ) ).resolves.toBe( data );
		expectRecentSignupHint();
		expect( requests ).toHaveLength( 1 );
		expect( requests[ 0 ].url ).toBe( 'http://test/wp-json/newspack/v1/reader-data/newsletter-check' );

		// Another Gravity Forms form on the page goes through the same filter.
		const otherData = { form: addForm( '<form id="gform_2" data-formid="2"></form>' ) };
		await expect( filter( otherData ) ).resolves.toBe( otherData );
		expect( requests ).toHaveLength( 1 );
		delete window.gform;
	} );
	it( 'checks the server after a newspack-subscribe-form submit while logged in', async () => {
		const form = addForm( '<form class="newspack-subscribe-form"></form>' );
		store.set( 'custom_other', 'keep', false );
		submit( form );
		expectRecentSignupHint();
		expect( requests ).toHaveLength( 1 );
		expect( requests[ 0 ].url ).toBe( 'http://test/wp-json/newspack/v1/reader-data/newsletter-check' );
		// keepalive lets the check outlive a submit that navigates away.
		expect( requests[ 0 ].options ).toEqual( {
			method: 'POST',
			keepalive: true,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': 'abc' },
		} );
		await respond( requests[ 0 ], 200, JSON.stringify( { items: { is_newsletter_subscriber: 'true' } } ) );
		expect( store.get( 'is_newsletter_subscriber' ) ).toBe( true );
		expect( store.get( 'custom_other' ) ).toBe( 'keep' );
	} );
	it( 'does not store a null result from the server', async () => {
		const form = addForm( '<form class="newspack-subscribe-form"></form>' );
		submit( form );
		await respond( requests[ 0 ], 200, JSON.stringify( { items: { is_newsletter_subscriber: null } } ) );
		expect( store.get( 'is_newsletter_subscriber' ) ).toBeNull();
	} );
	it( 'swallows a rate-limited or failed check', async () => {
		const err = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		const form = addForm( '<form class="newspack-subscribe-form"></form>' );
		submit( form );
		await respond( requests[ 0 ], 429, '{"code":"x"}' );
		expect( store.get( 'is_newsletter_subscriber' ) ).toBeNull();
		submit( form );
		requests[ 1 ].resolve( Promise.reject( new Error( 'network' ) ) );
		await settle();
		expect( err ).not.toHaveBeenCalled();
	} );
	it( 'sends no request while logged out', () => {
		window.newspack_ras_config = { is_logged_in: false };
		const form = addForm( '<form class="newspack-subscribe-form"></form>' );
		submit( form );
		expectRecentSignupHint();
		expect( requests ).toEqual( [] );
	} );
	it( 'checks the server after a sign-in on the same page', () => {
		window.newspack_ras_config = { is_logged_in: false };
		setReaderEmail( 'reader@example.test' );
		setAuthenticated( true );
		const form = addForm( '<form class="newspack-subscribe-form"></form>' );
		submit( form );
		expect( requests ).toHaveLength( 1 );
	} );
} );
