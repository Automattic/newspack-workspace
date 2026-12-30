import { select } from '@wordpress/data';
import { getWarnings } from './blocks-filters';

jest.mock( '@wordpress/data', () => ( { select: jest.fn(), useSelect: jest.fn() } ) );

const warningsFor = ( name, attributes = {} ) => getWarnings( { name, attributes: { content: '', ...attributes }, block: { clientId: 'abc' } } );

const MJML_ONLY = [
	[ 'core/group', { __nestedGroupWarning: true }, 'Nested group' ],
	[ 'core/column', { __nestedColumnWarning: true }, 'Nested columns' ],
	[ 'core/columns', {}, 'Unequal middle alignment. All or none of the columns should be middle-aligned.' ],
];

const EITHER_RENDERER = [
	[ 'core/image', { align: 'left' }, 'Side alignment' ],
	[ 'core/image', { align: 'full' }, 'Full width' ],
	[ 'core/paragraph', { content: '<img src="a.png">' }, 'Inline image' ],
	[ 'core/paragraph', { dropCap: true }, 'Drop cap' ],
];

describe( 'getWarnings', () => {
	beforeEach( () => {
		// One middle-aligned column beside one that is not.
		const innerBlocks = [ { attributes: { verticalAlignment: 'center' } }, { attributes: {} } ];
		select.mockReturnValue( { getBlock: () => ( { innerBlocks } ) } );
	} );

	afterEach( () => {
		delete global.newspack_email_editor_data;
	} );

	it.each( [ ...MJML_ONLY, ...EITHER_RENDERER ] )( 'warns about %s %j under MJML', ( name, attributes, warning ) => {
		global.newspack_email_editor_data = { is_woo_rendered_content: '' };
		expect( warningsFor( name, attributes ) ).toEqual( [ warning ] );
	} );

	it.each( MJML_ONLY )( 'allows %s %j under the new renderer', ( name, attributes ) => {
		global.newspack_email_editor_data = { is_woo_rendered_content: '1' };
		expect( warningsFor( name, attributes ) ).toEqual( [] );
	} );

	it.each( EITHER_RENDERER )( 'still warns about %s %j under the new renderer', ( name, attributes, warning ) => {
		global.newspack_email_editor_data = { is_woo_rendered_content: '1' };
		expect( warningsFor( name, attributes ) ).toEqual( [ warning ] );
	} );

	// The transactional email editor on a site that uses the new renderer for newsletters.
	it( 'keeps the warnings where only newsletters use the new renderer', () => {
		global.newspack_email_editor_data = { use_woo_renderer: '1', is_woo_rendered_content: '' };
		expect( warningsFor( 'core/column', { __nestedColumnWarning: true } ) ).toEqual( [ 'Nested columns' ] );
	} );
} );
