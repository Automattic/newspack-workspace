/**
 * Internal dependencies
 */
import { createLoopId, needsNewLoopId } from './loop-id';

describe( 'Content Loop v2 loop ID', () => {
	it( 'creates IDs the Load more route accepts, different each time', () => {
		const first = createLoopId();
		expect( first ).toMatch( /^[A-Za-z0-9_-]{1,64}$/ );
		expect( createLoopId() ).not.toBe( first );
	} );

	it( 'asks for an ID when the block has none', () => {
		expect( needsNewLoopId( '', [] ) ).toBe( true );
		expect( needsNewLoopId( undefined, [] ) ).toBe( true );
	} );

	it( 'asks for an ID when an earlier block already uses it, as after duplicating', () => {
		expect( needsNewLoopId( 'loop-a', [ 'loop-b', 'loop-a' ] ) ).toBe( true );
	} );

	it( 'keeps a unique ID', () => {
		expect( needsNewLoopId( 'loop-a', [ 'loop-b' ] ) ).toBe( false );
	} );
} );
