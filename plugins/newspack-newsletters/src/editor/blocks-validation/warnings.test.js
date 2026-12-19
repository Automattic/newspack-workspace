// The warnings these cases cover need no editor store: only `core/columns`
// reads one, and that case is not exercised here.
import { getWarnings } from './warnings';

const block = ( name, attributes = {} ) => ( {
	name,
	attributes: { content: '', ...attributes },
	block: { clientId: 'abc' },
} );

describe( 'getWarnings', () => {
	afterEach( () => {
		delete global.newspack_email_editor_data;
	} );

	describe( 'on a site still rendering through MJML', () => {
		beforeEach( () => {
			global.newspack_email_editor_data = { use_woo_renderer: false };
		} );

		it( 'warns about a nested group', () => {
			expect( getWarnings( block( 'core/group', { __nestedGroupWarning: true } ) ) ).toEqual( [ 'Nested group' ] );
		} );

		it( 'warns about nested columns', () => {
			expect( getWarnings( block( 'core/column', { __nestedColumnWarning: true } ) ) ).toEqual( [ 'Nested columns' ] );
		} );
	} );

	describe( 'on a site rendering through the WooCommerce engine', () => {
		beforeEach( () => {
			global.newspack_email_editor_data = { use_woo_renderer: true };
		} );

		// The engine renders nesting as tables inside a table, so the two
		// warnings that exist only for MJML's limit stand down.
		it( 'says nothing about a nested group', () => {
			expect( getWarnings( block( 'core/group', { __nestedGroupWarning: true } ) ) ).toEqual( [] );
		} );

		it( 'says nothing about nested columns', () => {
			expect( getWarnings( block( 'core/column', { __nestedColumnWarning: true } ) ) ).toEqual( [] );
		} );

		// Side alignment moves the image within its own row and no text flows
		// beside it, and the package centers a full-width image, so both
		// warnings hold under either engine.
		it( 'still warns about a side-aligned image', () => {
			expect( getWarnings( block( 'core/image', { align: 'left' } ) ) ).toEqual( [ 'Side alignment' ] );
		} );

		it( 'still warns about a full-width image', () => {
			expect( getWarnings( block( 'core/image', { align: 'full' } ) ) ).toEqual( [ 'Full width' ] );
		} );

		it( 'still warns about a drop cap', () => {
			expect( getWarnings( block( 'core/paragraph', { dropCap: true } ) ) ).toEqual( [ 'Drop cap' ] );
		} );
	} );

	it( 'treats a missing localized payload as the MJML renderer', () => {
		expect( getWarnings( block( 'core/column', { __nestedColumnWarning: true } ) ) ).toEqual( [ 'Nested columns' ] );
	} );
} );
