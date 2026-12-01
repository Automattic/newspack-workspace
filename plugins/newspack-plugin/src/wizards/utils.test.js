import { formatList } from './utils';

describe( 'formatList', () => {
	afterEach( () => {
		document.documentElement.lang = '';
	} );

	it( 'joins a list in the page language', () => {
		expect( formatList( [ 'A' ] ) ).toBe( 'A' );
		expect( formatList( [ 'A', 'B' ] ) ).toBe( 'A and B' );
		expect( formatList( [ 'A', 'B', 'C' ] ) ).toBe( 'A, B, and C' );
	} );

	it( 'falls back to commas when the locale tag is rejected by Intl', () => {
		document.documentElement.lang = 'pt-PT-ao90';
		expect( formatList( [ 'A', 'B' ] ) ).toBe( 'A, B' );
	} );
} );
