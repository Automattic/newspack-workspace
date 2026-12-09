// @jest-environment jsdom

import Store from './store';
import { EVENTS, on, off } from './events';

describe( 'Store', () => {
	beforeEach( () => {
		// Each Store() registers a 1s sync setInterval. Fake timers keep those
		// inert (so a leaked interval from a prior spec can't fire mid-test and,
		// e.g., trip the XHR-spy clear() specs) unless a spec advances them.
		jest.useFakeTimers();
		window.newspack_reader_data = window.newspack_reader_data || {};
		localStorage.clear();
	} );
	afterEach( () => {
		jest.clearAllTimers();
		jest.useRealTimers();
	} );
	it( 'should return an object with methods', () => {
		const [ store ] = Store();
		expect( typeof store ).toBe( 'object' );
		expect( typeof store.get ).toBe( 'function' );
		expect( typeof store.getAll ).toBe( 'function' );
		expect( typeof store.set ).toBe( 'function' );
		expect( typeof store.add ).toBe( 'function' );
		expect( typeof store.delete ).toBe( 'function' );
	} );
	it( 'should store json stringified data in localStorage', () => {
		const [ store ] = Store();
		store.set( 'string', 'foo' );
		store.set( 'array', [ 1, 2, 3 ] );
		store.set( 'object', { foo: 'bar' } );
		store.set( 'empty', '' );
		store.set( 'boolean', false );
		expect( localStorage.getItem( 'np_reader_string' ) ).toEqual( '"foo"' );
		expect( localStorage.getItem( 'np_reader_array' ) ).toEqual( '[1,2,3]' );
		expect( localStorage.getItem( 'np_reader_object' ) ).toEqual( '{"foo":"bar"}' );
		expect( localStorage.getItem( 'np_reader_empty' ) ).toEqual( '""' );
		expect( localStorage.getItem( 'np_reader_boolean' ) ).toEqual( 'false' );
	} );
	it( 'should not store undefined or null values', () => {
		const [ store ] = Store();
		const storeUndefined = () => store.set( 'undefined', undefined );
		const storeNull = () => store.set( 'null', null );
		expect( storeUndefined ).toThrow( Error );
		expect( storeNull ).toThrow( Error );
		expect( localStorage.getItem( 'np_reader_undefined' ) ).toBeNull();
		expect( localStorage.getItem( 'np_reader_null' ) ).toBeNull();
	} );
	it( 'should store data and return it', () => {
		const [ store ] = Store();
		store.set( 'foo', 'bar' );
		expect( store.get( 'foo' ) ).toEqual( 'bar' );
	} );
	it( 'should delete a key', () => {
		const [ store ] = Store();
		store.set( 'foo', 'bar' );
		store.delete( 'foo' );
		expect( localStorage.getItem( 'np_reader_foo' ) ).toBeNull();
		expect( store.get( 'foo' ) ).toBeNull();
	} );
	it( 'should add to a collection', () => {
		const [ store ] = Store();
		const item = { foo: 'bar' };
		store.add( 'my-collection', item );
		expect( store.get( 'my-collection' ) ).toEqual( [ item ] );
	} );
	it( 'should not store more than 1000 items in a collection', () => {
		const [ store ] = Store();
		for ( let i = 0; i < 1001; i++ ) {
			store.add( 'my-collection', { foo: 'bar' } );
		}
		expect( store.get( 'my-collection' ).length ).toEqual( 1000 );
	} );
	it( 'should clear added items older than 30 days in a collection', () => {
		const [ store ] = Store();
		const now = Date.now();
		store.add( 'my-collection', { timestamp: 1 } ); // Old timestamp.
		store.add( 'my-collection', { timestamp: now } ); // Setting new item clears old ones.
		expect( store.get( 'my-collection' ) ).toEqual( [ { timestamp: now } ] );
	} );
	it( 'should not add to collection if key value is not an array', () => {
		const [ store ] = Store();
		store.set( 'my-collection', 'not-an-array' );
		const storeNotArray = () => store.add( 'my-collection', { foo: 'bar' } );
		expect( storeNotArray ).toThrow( Error );
		expect( store.get( 'my-collection' ) ).toEqual( 'not-an-array' );
	} );
	it( 'should not add to collection if key is empty', () => {
		const [ store ] = Store();
		const storeEmptyKey = () => store.add( undefined, { foo: 'bar' } );
		expect( storeEmptyKey ).toThrow( Error );
		expect( store.get( 'my-collection' ) ).toBeNull();
	} );
	it( 'should not add to collection if value is empty', () => {
		const [ store ] = Store();
		const storeEmptyValue = () => store.add( 'my-collection', undefined );
		expect( storeEmptyValue ).toThrow( Error );
		expect( store.get( 'my-collection' ) ).toBeNull();
	} );
	it( 'should load store with initial data', () => {
		window.newspack_reader_data = {
			items: {
				foo: '"bar"',
			},
		};
		const [ store ] = Store();
		store.rehydrate();
		expect( store.get( 'foo' ) ).toEqual( 'bar' );
	} );
	it( 'should fall back to the server value when a merge strategy throws', () => {
		window.newspack_reader_data = {
			items: {
				flaky: '"server"',
			},
		};
		const [ store ] = Store();
		store.register( 'flaky', {
			merge: () => {
				throw new Error( 'boom' );
			},
		} );
		const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		expect( () => store.rehydrate() ).not.toThrow();
		expect( store.get( 'flaky' ) ).toEqual( 'server' );
		expect( warn ).toHaveBeenCalledWith( expect.stringContaining( 'Unable to rehydrate flaky' ), expect.any( Error ) );
		warn.mockRestore();
	} );
	describe( 'getAll', () => {
		beforeEach( () => {
			window.newspack_reader_data = {};
		} );
		it( 'should return all store data as a plain object', () => {
			const [ store ] = Store();
			store.set( 'name', 'Leo' );
			store.set( 'prefs', { theme: 'dark' } );
			store.set( 'scores', [ 1, 2, 3 ] );
			const all = store.getAll();
			expect( all ).toEqual( {
				name: 'Leo',
				prefs: { theme: 'dark' },
				scores: [ 1, 2, 3 ],
			} );
		} );
		it( 'should not include internal keys in getAll', () => {
			const [ store ] = Store();
			store.set( 'visible', 'yes' );
			const all = store.getAll();
			expect( all.visible ).toEqual( 'yes' );
			expect( all ).not.toHaveProperty( 'unsynced' );
			// Verify internal key exists in storage but isn't surfaced.
			expect( localStorage.getItem( 'np_reader__unsynced' ) ).not.toBeNull();
		} );
		it( 'should return an empty object when store is empty', () => {
			const [ store ] = Store();
			expect( store.getAll() ).toEqual( {} );
		} );
		it( 'should include rehydrated server items in getAll', () => {
			window.newspack_reader_data = {
				items: {
					is_donor: 'true',
					active_memberships: '[1,2]',
				},
			};
			const [ store ] = Store();
			store.rehydrate();
			const all = store.getAll();
			expect( all.is_donor ).toEqual( true );
			expect( all.active_memberships ).toEqual( [ 1, 2 ] );
		} );
	} );
	it( 'should rehydrate remaining items when one stored value is corrupt', () => {
		window.newspack_reader_data = {
			items: {
				// A legacy comma list (NPPM-3205) — unparseable as JSON, and
				// listed first so it would abort the keys after it if the
				// decode failure escaped the rehydrate loop.
				active_memberships: '123,456',
				is_donor: 'true',
			},
		};
		const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const [ store ] = Store();
		expect( () => store.rehydrate() ).not.toThrow();
		expect( store.get( 'active_memberships' ) ).toBeNull();
		expect( store.get( 'is_donor' ) ).toEqual( true );
		expect( warn ).toHaveBeenCalledWith( expect.stringContaining( 'active_memberships' ), expect.any( SyntaxError ) );
		warn.mockRestore();
	} );
	it( 'should rehydrate remaining items when a server value is null', () => {
		window.newspack_reader_data = {
			items: {
				// A blank field pulled from an integration is stored as JSON null
				// (NPPD-2532), listed first so it would abort the keys after it
				// if the write failure escaped the rehydrate loop.
				MailingLatitude: 'null',
				accessible_gates: '[1,2]',
			},
		};
		const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const [ store ] = Store();
		const listener = jest.fn();
		on( EVENTS.data, listener );
		expect( () => store.rehydrate() ).not.toThrow();
		off( EVENTS.data, listener );
		expect( store.get( 'MailingLatitude' ) ).toBeNull();
		expect( store.get( 'accessible_gates' ) ).toEqual( [ 1, 2 ] );
		expect( warn ).not.toHaveBeenCalled();
		// Nothing was stored for the blank key, so nothing changed for listeners.
		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( listener.mock.calls[ 0 ][ 0 ].detail.key ).toEqual( 'accessible_gates' );
		warn.mockRestore();
	} );
	it( 'should clear a stale browser value when the server value is null', () => {
		localStorage.setItem( 'np_reader_MailingLatitude', '"38.9"' );
		window.newspack_reader_data = {
			items: {
				MailingLatitude: 'null',
			},
		};
		const [ store ] = Store();
		const listener = jest.fn();
		on( EVENTS.data, listener );
		store.rehydrate();
		off( EVENTS.data, listener );
		expect( store.get( 'MailingLatitude' ) ).toBeNull();
		expect( localStorage.getItem( 'np_reader_MailingLatitude' ) ).toBeNull();
		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( listener.mock.calls[ 0 ][ 0 ].detail ).toEqual( { key: 'MailingLatitude', value: undefined } );
		// The clear comes from the server, so it must not be sent back.
		expect( JSON.parse( localStorage.getItem( 'np_reader__unsynced' ) ) ).toEqual( [] );
	} );
	it( 'should fall back to the server value when a merge strategy returns null', () => {
		localStorage.setItem( 'np_reader_merged', '"client"' );
		window.newspack_reader_data = {
			items: {
				merged: '"server"',
			},
		};
		const [ store ] = Store();
		store.register( 'merged', { merge: () => null } );
		const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		expect( () => store.rehydrate() ).not.toThrow();
		expect( store.get( 'merged' ) ).toEqual( 'server' );
		expect( warn ).toHaveBeenCalledWith( expect.stringContaining( 'merged' ), expect.any( Error ) );
		warn.mockRestore();
	} );
	it( 'should keep the browser value when a merge strategy fails on a null server value', () => {
		localStorage.setItem( 'np_reader_merged_blank', '"client"' );
		window.newspack_reader_data = {
			items: {
				merged_blank: 'null',
			},
		};
		const [ store ] = Store();
		store.register( 'merged_blank', {
			merge: () => {
				throw new Error( 'boom' );
			},
		} );
		const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		expect( () => store.rehydrate() ).not.toThrow();
		expect( store.get( 'merged_blank' ) ).toEqual( 'client' );
		warn.mockRestore();
	} );
	it( 'should not remove internal keys when the server sends a null for one', () => {
		window.newspack_reader_data = {
			items: {
				_unsynced: 'null',
			},
		};
		const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const [ store ] = Store();
		store.rehydrate();
		expect( localStorage.getItem( 'np_reader__unsynced' ) ).toEqual( '[]' );
		warn.mockRestore();
	} );
	it( 'should rehydrate remaining items when one value cannot be written', () => {
		window.newspack_reader_data = {
			items: {
				// The store rejects keys with a leading underscore.
				_reserved: '"x"',
				is_donor: 'true',
			},
		};
		const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		const [ store ] = Store();
		expect( () => store.rehydrate() ).not.toThrow();
		expect( store.get( 'is_donor' ) ).toEqual( true );
		expect( warn ).toHaveBeenCalledWith( expect.stringContaining( '_reserved' ), expect.any( Error ) );
		warn.mockRestore();
	} );
	describe( 'Read-only keys', () => {
		beforeEach( () => {
			window.newspack_reader_data = {
				read_only_keys: [ 'is_donor', 'active_memberships' ],
			};
		} );
		it( 'should warn once and leave the value alone when setting a read-only key', () => {
			window.newspack_reader_data = {
				read_only_keys: [ 'is_donor', 'active_memberships' ],
				items: { is_donor: 'false' },
			};
			const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
			const [ store ] = Store();
			store.rehydrate();
			expect( () => store.set( 'is_donor', true ) ).not.toThrow();
			expect( () => store.set( 'is_donor', true ) ).not.toThrow();
			expect( store.get( 'is_donor' ) ).toEqual( false );
			expect( warn ).toHaveBeenCalledTimes( 1 );
			expect( warn ).toHaveBeenCalledWith( expect.stringContaining( 'is_donor' ) );
			warn.mockRestore();
		} );
		it( 'should throw when deleting a read-only key', () => {
			const [ store ] = Store();
			expect( () => store.delete( 'active_memberships' ) ).toThrow( "Key 'active_memberships' is read-only." );
		} );
		it( 'should warn once and leave the value alone when adding to a read-only key', () => {
			window.newspack_reader_data = {
				read_only_keys: [ 'is_donor', 'active_memberships' ],
				items: { active_memberships: '["gold"]' },
			};
			const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
			const [ store ] = Store();
			store.rehydrate();
			expect( () => store.add( 'active_memberships', 'silver' ) ).not.toThrow();
			expect( () => store.add( 'active_memberships', 'silver' ) ).not.toThrow();
			expect( store.get( 'active_memberships' ) ).toEqual( [ 'gold' ] );
			expect( warn ).toHaveBeenCalledTimes( 1 );
			expect( warn ).toHaveBeenCalledWith( expect.stringContaining( 'active_memberships' ) );
			warn.mockRestore();
		} );
		it( 'should allow getting read-only keys populated via rehydration', () => {
			window.newspack_reader_data = {
				read_only_keys: [ 'is_donor' ],
				items: {
					is_donor: true,
				},
			};
			const [ store ] = Store();
			store.rehydrate();
			expect( store.get( 'is_donor' ) ).toEqual( true );
		} );
		it( 'should not affect non-read-only keys', () => {
			const [ store ] = Store();
			store.set( 'custom_key', 'value' );
			expect( store.get( 'custom_key' ) ).toEqual( 'value' );
			store.delete( 'custom_key' );
			expect( store.get( 'custom_key' ) ).toBeNull();
		} );
		it( 'should prune read-only keys from the unsynced queue on init', () => {
			// Simulate a pre-upgrade state where a read-only key was queued for sync.
			localStorage.setItem( 'np_reader__unsynced', JSON.stringify( [ 'is_donor', 'custom_key' ] ) );
			localStorage.setItem( 'np_reader_is_donor', true );
			localStorage.setItem( 'np_reader_custom_key', '"value"' );
			Store();
			const unsynced = JSON.parse( localStorage.getItem( 'np_reader__unsynced' ) );
			expect( unsynced ).toEqual( [ 'custom_key' ] );
		} );
	} );
	describe( 'clear', () => {
		it( 'should remove every prefixed key (non-internal and internal) and leave unrelated keys alone', () => {
			localStorage.setItem( 'np_reader_reader', JSON.stringify( { email: 'old@example.com', authenticated: true } ) );
			localStorage.setItem( 'np_reader_activity', JSON.stringify( [ { action: 'article_view' } ] ) );
			localStorage.setItem( 'np_reader_pageviews', JSON.stringify( { day: { count: 1 } } ) );
			localStorage.setItem( 'np_reader__unsynced', JSON.stringify( [ 'pageviews' ] ) );
			localStorage.setItem( 'unrelated_key', 'untouched' );
			const [ , clearStore ] = Store();
			clearStore();
			expect( localStorage.getItem( 'np_reader_activity' ) ).toBeNull();
			expect( localStorage.getItem( 'np_reader_pageviews' ) ).toBeNull();
			expect( localStorage.getItem( 'unrelated_key' ) ).toEqual( 'untouched' );
		} );
		it( 'should re-seed the reader key as an anonymous stub', () => {
			localStorage.setItem( 'np_reader_reader', JSON.stringify( { email: 'old@example.com', authenticated: true } ) );
			const [ store, clearStore ] = Store();
			clearStore();
			expect( store.get( 'reader' ) ).toEqual( { authenticated: false } );
		} );
		it( 'should fire a per-key data event for each wiped key so consumer caches invalidate', () => {
			localStorage.setItem( 'np_reader_is_donor', JSON.stringify( true ) );
			const events = [];
			const callback = e => events.push( e.detail );
			on( EVENTS.data, callback );
			const [ , clearStore ] = Store();
			clearStore();
			off( EVENTS.data, callback );
			// The wiped key emits a data event with an undefined value (mirroring
			// delete()), and the reader reseed emits its own data event.
			expect( events ).toContainEqual( { key: 'is_donor', value: undefined } );
			expect( events ).toContainEqual( { key: 'reader', value: { authenticated: false } } );
		} );
		it( 'should drain the sync queue so deleted keys are not POSTed on the next tick', () => {
			jest.useFakeTimers();
			window.newspack_reader_data = { api_url: 'http://test/api', nonce: 'abc', items: {} };
			const openSpy = jest.spyOn( XMLHttpRequest.prototype, 'open' );
			const [ store, clearStore ] = Store();
			store.set( 'articles_read', 1 );
			clearStore();
			// init()'s account-switch path restores the next reader's server items
			// right after the wipe (NPPM-2899), so a stale dequeue would POST null
			// and delete that reader's value.
			window.newspack_reader_data.items = { articles_read: '99' };
			jest.advanceTimersByTime( 1500 );
			expect( openSpy ).not.toHaveBeenCalled();
			openSpy.mockRestore();
			jest.useRealTimers();
		} );
		it( 'should reseed the reader key without enqueueing a server write', () => {
			jest.useFakeTimers();
			window.newspack_reader_data = {
				api_url: 'http://test/api',
				nonce: 'abc',
				items: { reader: '{"email":"old@example.com","authenticated":true}' },
			};
			const openSpy = jest.spyOn( XMLHttpRequest.prototype, 'open' );
			const [ , clearStore ] = Store();
			clearStore();
			jest.advanceTimersByTime( 1500 );
			// Confirm no XHR targets the reseeded reader key.
			const readerOpens = openSpy.mock.calls.filter( call => /reader/.test( JSON.stringify( call ) ) );
			expect( openSpy ).not.toHaveBeenCalled();
			expect( readerOpens.length ).toBe( 0 );
			openSpy.mockRestore();
			jest.useRealTimers();
		} );
		it( 'should reset the in-memory newspack_reader_data.items cache', () => {
			window.newspack_reader_data = { items: { is_donor: '"true"', reader: '{"email":"x"}' } };
			const [ , clearStore ] = Store();
			clearStore();
			expect( window.newspack_reader_data.items ).toEqual( {} );
		} );
		it( 'should empty the persisted _unsynced array', () => {
			localStorage.setItem( 'np_reader__unsynced', JSON.stringify( [ 'pageviews' ] ) );
			const [ , clearStore ] = Store();
			clearStore();
			expect( localStorage.getItem( 'np_reader__unsynced' ) ).toEqual( '[]' );
		} );
		it( 'pins the _set no-sync contract: post-clear reseed is not enqueued in-memory or persisted', () => {
			// _set is module-private; the reseed inside clear() is the cleanest
			// observable surface for its "no server sync" contract. If _set
			// regresses to push to syncQueue or call setPendingSync, this test
			// fails by either an XHR firing or by 'reader' appearing in the
			// persisted _unsynced array.
			jest.useFakeTimers();
			window.newspack_reader_data = { api_url: 'http://test/api', nonce: 'abc', items: {} };
			const openSpy = jest.spyOn( XMLHttpRequest.prototype, 'open' );
			const [ , clearStore ] = Store();
			clearStore();
			jest.advanceTimersByTime( 1500 );
			expect( openSpy ).not.toHaveBeenCalled();
			const unsynced = JSON.parse( localStorage.getItem( 'np_reader__unsynced' ) || '[]' );
			expect( unsynced ).not.toContain( 'reader' );
			openSpy.mockRestore();
			jest.useRealTimers();
		} );
		it( 'returns a working clear() from the singleton-guard path', () => {
			// The singleton guard recovers clear() from the live store (stashed under
			// a global-registry Symbol), so a caller that re-enters Store() after init
			// still gets a functional clear — not undefined. Guards NPPM-2721's tuple
			// return against a singleton-path regression.
			const [ firstStore ] = Store();
			window.newspackRASInitialized = true;
			window.newspackReaderActivation = { store: firstStore };
			const [ , guardClear ] = Store();
			expect( typeof guardClear ).toBe( 'function' );
			localStorage.setItem( 'np_reader_is_donor', JSON.stringify( true ) );
			guardClear();
			expect( localStorage.getItem( 'np_reader_is_donor' ) ).toBeNull();
			delete window.newspackRASInitialized;
			delete window.newspackReaderActivation;
		} );
	} );
	describe( 'switched sessions', () => {
		// An admin switched into a reader's account: the reader's server items
		// must reach the browser (prompts read the stored snapshot),
		// but nothing this browser does may be written back, and nothing may
		// land in the admin's own localStorage namespace.
		afterEach( () => {
			sessionStorage.clear();
		} );
		it( 'hydrates the server items into sessionStorage and never syncs', () => {
			window.newspack_reader_data = {
				is_switched_session: true,
				api_url: 'http://test/api',
				nonce: 'abc',
				items: { matched_segments: '["3"]' },
			};
			const openSpy = jest.spyOn( XMLHttpRequest.prototype, 'open' );
			let store;
			// The storage backend is chosen when the module evaluates.
			jest.isolateModules( () => {
				store = require( './store' ).default()[ 0 ];
			} );
			store.rehydrate();
			expect( store.get( 'matched_segments' ) ).toEqual( [ '3' ] );
			expect( sessionStorage.getItem( 'np_reader_matched_segments' ) ).toEqual( '["3"]' );
			expect( localStorage.getItem( 'np_reader_matched_segments' ) ).toBeNull();
			store.set( 'articles_read', 1 );
			jest.advanceTimersByTime( 2500 );
			expect( openSpy ).not.toHaveBeenCalled();
			openSpy.mockRestore();
		} );
		it.each( [
			[ 'written', store => store.set( 'articles_read', 9 ) ],
			[ 'deleted', store => store.delete( 'articles_read' ) ],
		] )( 'still hydrates a key the switched tab has %s', ( _, write ) => {
			window.newspack_reader_data = { is_switched_session: true, items: {} };
			let store;
			jest.isolateModules( () => {
				store = require( './store' ).default()[ 0 ];
			} );
			write( store );
			// The next page load in the same tab.
			store.rehydrate( { articles_read: '1' } );
			expect( store.get( 'articles_read' ) ).toEqual( 1 );
		} );
	} );
	describe( 'server sync', () => {
		let requests;
		const originalXHR = window.XMLHttpRequest;
		const getUnsynced = () => JSON.parse( localStorage.getItem( 'np_reader__unsynced' ) || '[]' );
		const flushPromises = async () => {
			for ( let i = 0; i < 5; i++ ) {
				await Promise.resolve();
			}
		};
		beforeEach( () => {
			requests = [];
			window.XMLHttpRequest = function () {
				const req = {
					open: ( method, url ) => Object.assign( req, { method, url } ),
					setRequestHeader: () => {},
					send: body => ( req.body = JSON.parse( body ) ),
					respond: ( status, body = { success: true, errors: {} } ) => {
						Object.assign( req, { readyState: 4, status, responseText: JSON.stringify( body ) } );
						req.onreadystatechange();
					},
				};
				requests.push( req );
				return req;
			};
			window.newspack_reader_data = { api_url: 'http://test/api', nonce: 'abc', items: {} };
		} );
		afterEach( () => {
			window.XMLHttpRequest = originalXHR;
		} );
		it( 'sends every pending key in one request', async () => {
			window.newspack_reader_data.items = { is_newsletter_subscriber: 'true' };
			const [ store ] = Store();
			store.set( 'articles_read', 3 );
			store.set( 'favorite_categories', [ 1, 2 ] );
			store.set( 'is_newsletter_subscriber', false );
			jest.advanceTimersByTime( 1000 );
			expect( requests ).toHaveLength( 1 );
			expect( requests[ 0 ].method ).toEqual( 'POST' );
			// A falsy value is sent as null, which deletes the key on the server.
			expect( requests[ 0 ].body ).toEqual( {
				items: { articles_read: '3', favorite_categories: '[1,2]', is_newsletter_subscriber: null },
			} );
			requests[ 0 ].respond( 200 );
			await flushPromises();
			expect( getUnsynced() ).toEqual( [] );
			expect( window.newspack_reader_data.items.articles_read ).toEqual( '3' );
		} );
		it( 'skips values the server already holds', () => {
			window.newspack_reader_data.items = { articles_read: '3' };
			const [ store ] = Store();
			store.set( 'articles_read', 3 );
			jest.advanceTimersByTime( 1000 );
			expect( requests ).toHaveLength( 0 );
		} );
		it( 'keeps a rejected key pending for the next page load without resending it', async () => {
			const [ store ] = Store();
			store.set( 'articles_read', 3 );
			store.set( 'custom_key', 'value' );
			jest.advanceTimersByTime( 1000 );
			requests[ 0 ].respond( 200, { success: true, errors: { custom_key: 'too_many_items' } } );
			await flushPromises();
			expect( getUnsynced() ).toEqual( [ 'custom_key' ] );
			jest.advanceTimersByTime( 1000 );
			expect( requests ).toHaveLength( 1 );
		} );
		describe( 'browser-only keys', () => {
			beforeEach( () => {
				window.newspack_reader_data.local_keys = [ 'pageviews' ];
			} );
			it.each( [
				[ 'written', store => store.set( 'pageviews', { day: { count: 1 } } ) ],
				[ 'deleted', store => store.delete( 'pageviews' ) ],
			] )( 'are never sent when %s', ( _, write ) => {
				// The server holds a copy, so a delete would otherwise have something to remove.
				window.newspack_reader_data.items = { pageviews: '{"day":{"count":9}}' };
				const [ store ] = Store();
				write( store );
				jest.advanceTimersByTime( 1000 );
				expect( requests ).toHaveLength( 0 );
				expect( getUnsynced() ).toEqual( [] );
			} );
			it( 'are dropped from a queue left by an earlier version', () => {
				localStorage.setItem( 'np_reader__unsynced', JSON.stringify( [ 'pageviews', 'articles_read' ] ) );
				localStorage.setItem( 'np_reader_pageviews', '{"day":{"count":1}}' );
				localStorage.setItem( 'np_reader_articles_read', '3' );
				Store();
				jest.advanceTimersByTime( 1000 );
				expect( requests[ 0 ].body ).toEqual( { items: { articles_read: '3' } } );
			} );
			it( "keep the browser's value over the server's copy", () => {
				localStorage.setItem( 'np_reader_pageviews', '{"day":{"count":7}}' );
				window.newspack_reader_data.items = { pageviews: '{"day":{"count":1}}' };
				const [ store ] = Store();
				store.rehydrate();
				expect( store.get( 'pageviews' ) ).toEqual( { day: { count: 7 } } );
			} );
		} );
	} );
	describe( 'session change while the page is open', () => {
		const INVALID_NONCE = JSON.stringify( { code: 'rest_cookie_invalid_nonce' } );
		const NONCE_URL = `${ window.location.origin }/nonce`;
		const originalXHR = window.XMLHttpRequest;
		const originalFetch = window.fetch;
		let requests;
		let store;

		class FakeXHR {
			headers = {};
			open( method, url ) {
				this.url = url;
			}
			setRequestHeader( name, value ) {
				this.headers[ name ] = value;
			}
			send() {
				requests.push( this );
			}
			respond( status, responseText = '{}' ) {
				this.readyState = 4;
				this.status = status;
				this.responseText = responseText;
				this.onreadystatechange();
			}
		}

		const flushPromises = async () => {
			for ( let tick = 0; tick < 10; tick++ ) {
				await Promise.resolve();
			}
		};

		const mockNonceEndpoint = ( body, status = 200 ) => {
			window.fetch = jest.fn().mockResolvedValue( {
				ok: 200 === status,
				status,
				json: async () => JSON.parse( body ),
				text: async () => body,
			} );
		};
		const pageReaderNonce = JSON.stringify( { nonce: 'a1b2c3d4e5', user_id: 7 } );
		const otherReaderNonce = JSON.stringify( { nonce: 'b1b2c3d4e5', user_id: 8 } );

		// Saves one key and runs the sync interval until its POST is in flight.
		const saveKey = ( key = 'pageviews' ) => {
			store.set( key, 1 );
			jest.advanceTimersByTime( 1000 );
			return requests[ requests.length - 1 ];
		};

		const pendingKeys = () => JSON.parse( localStorage.getItem( 'np_reader__unsynced' ) );

		beforeEach( () => {
			requests = [];
			window.XMLHttpRequest = FakeXHR;
			window.newspack_reader_data = {
				api_url: 'http://test/api',
				nonce_url: NONCE_URL,
				nonce: 'pagenonce0',
				// A string, as wp_localize_script() delivers it.
				user_id: '7',
				items: {},
			};
			// A page that leaves shared storage never returns to it, so each test needs its own module.
			jest.resetModules();
			[ store ] = require( './store' ).default();
		} );
		afterEach( () => {
			window.XMLHttpRequest = originalXHR;
			window.fetch = originalFetch;
		} );

		it( 'adopts a fresh nonce and retries once, so the save survives without a reload', async () => {
			mockNonceEndpoint( pageReaderNonce );
			const firstAttempt = saveKey();
			expect( firstAttempt.headers[ 'X-WP-Nonce' ] ).toBe( 'pagenonce0' );

			firstAttempt.respond( 403, INVALID_NONCE );
			await flushPromises();

			expect( window.fetch ).toHaveBeenCalledWith( NONCE_URL, expect.objectContaining( { credentials: 'same-origin' } ) );
			expect( requests[ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'a1b2c3d4e5' );

			requests[ 1 ].respond( 200 );
			await flushPromises();

			expect( pendingKeys() ).toEqual( [] );
			// Stored where every reader-activation entry point reads it, so later saves skip the 403.
			expect( window.newspack_reader_data.nonce ).toBe( 'a1b2c3d4e5' );
		} );

		it.each( [
			[ 'the endpoint is unavailable', 'Service Unavailable', 503 ],
			[ 'the endpoint answers with something other than a nonce', '<html>', 200 ],
			[ 'something other than WordPress answers 400', '<html>Bad Request</html>', 400 ],
		] )( 'keeps the key pending without retrying when %s', async ( _case, body, status ) => {
			mockNonceEndpoint( body, status );
			saveKey().respond( 403, INVALID_NONCE );
			await flushPromises();

			expect( requests ).toHaveLength( 1 );
			expect( pendingKeys() ).toEqual( [ 'pageviews' ] );
			expect( window.newspack_reader_data.nonce ).toBe( 'pagenonce0' );
		} );

		it( 'drops pending keys once the reader has logged out', async () => {
			// A key from an earlier outage, which is pending but no longer queued.
			mockNonceEndpoint( 'Service Unavailable', 503 );
			saveKey( 'articles_read' ).respond( 403, INVALID_NONCE );
			await flushPromises();

			// admin-ajax answers a logged-out visitor with a 400 and a body of `0`.
			mockNonceEndpoint( '0', 400 );
			saveKey().respond( 403, INVALID_NONCE );
			await flushPromises();

			// Shared with whoever logs in next, whose next page load would send these keys.
			expect( pendingKeys() ).toEqual( [] );
			expect( requests ).toHaveLength( 2 );
		} );

		it( 'keeps keys pending when a cross-origin refresh gets the logged-out answer', async () => {
			// The request carries no cookies, so the answer says nothing about the reader.
			window.newspack_reader_data.nonce_url = 'http://admin.test/nonce';
			mockNonceEndpoint( '0', 400 );
			saveKey().respond( 403, INVALID_NONCE );
			await flushPromises();

			expect( pendingKeys() ).toEqual( [ 'pageviews' ] );
		} );

		it( 'recovers on a later save after a refresh fails', async () => {
			mockNonceEndpoint( '0', 400 );
			saveKey().respond( 403, INVALID_NONCE );
			await flushPromises();

			mockNonceEndpoint( pageReaderNonce );
			saveKey( 'articles_read' ).respond( 403, INVALID_NONCE );
			await flushPromises();

			expect( requests[ 2 ].headers[ 'X-WP-Nonce' ] ).toBe( 'a1b2c3d4e5' );

			// The reader is back, so an unrelated failure must not drop their keys.
			requests[ 2 ].respond( 500 );
			await flushPromises();

			expect( pendingKeys() ).toContain( 'articles_read' );
		} );

		it( 'gives up after one retry', async () => {
			mockNonceEndpoint( pageReaderNonce );
			saveKey().respond( 403, INVALID_NONCE );
			await flushPromises();
			requests[ 1 ].respond( 403, INVALID_NONCE );
			await flushPromises();

			expect( requests ).toHaveLength( 2 );
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
			expect( pendingKeys() ).toEqual( [ 'pageviews' ] );
		} );

		it( 'does not refresh the nonce for other 403s', async () => {
			mockNonceEndpoint( pageReaderNonce );
			saveKey().respond( 403, JSON.stringify( { code: 'newspack_reader_data_switched_session' } ) );
			await flushPromises();

			expect( window.fetch ).not.toHaveBeenCalled();
			expect( requests ).toHaveLength( 1 );
		} );

		it( 'leaves shared storage when another reader holds the session', async () => {
			// A key from an outage, which is pending but no longer queued.
			mockNonceEndpoint( 'Service Unavailable', 503 );
			saveKey( 'articles_read' ).respond( 403, INVALID_NONCE );
			await flushPromises();

			// The other reader's tab marks its own key in the same shared list.
			localStorage.setItem( 'np_reader__unsynced', JSON.stringify( [ ...pendingKeys(), 'other_reader_key' ] ) );

			mockNonceEndpoint( otherReaderNonce );
			saveKey().respond( 403, INVALID_NONCE );
			await flushPromises();

			store.set( 'written_after', 1 );
			jest.advanceTimersByTime( 3000 );

			expect( requests ).toHaveLength( 2 );
			expect( window.newspack_reader_data.nonce ).toBe( 'pagenonce0' );
			expect( pendingKeys() ).toEqual( [ 'other_reader_key' ] );
			expect( localStorage.getItem( 'np_reader_pageviews' ) ).toBeNull();
			expect( localStorage.getItem( 'np_reader_articles_read' ) ).toBeNull();
			expect( localStorage.getItem( 'np_reader_written_after' ) ).toBeNull();
		} );
	} );
} );
