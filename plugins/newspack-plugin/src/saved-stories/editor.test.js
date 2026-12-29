import { getBlockVariations, registerBlockType, unregisterBlockType } from '@wordpress/blocks';
import { createReduxStore, dispatch, register } from '@wordpress/data';

jest.mock( '@wordpress/block-editor', () => ( { useBlockProps: jest.fn( () => ( {} ) ) } ) );

const BLOCK = 'jetpack/sharing-button';
const names = scope => getBlockVariations( BLOCK, scope ).map( ( { title } ) => title );

describe( 'Save button in the editor', () => {
	beforeAll( () => {
		register(
			createReduxStore( 'core/editor', {
				reducer: ( state = 'post', { type, postType } ) => ( 'OPEN' === type ? postType : state ),
				actions: { open: postType => ( { type: 'OPEN', postType } ) },
				selectors: { getCurrentPostType: state => state },
			} )
		);
	} );

	beforeEach( () => {
		registerBlockType( BLOCK, { apiVersion: 3, title: 'Sharing Button', category: 'widgets', attributes: { service: { type: 'string' } } } );
	} );

	afterEach( () => {
		unregisterBlockType( BLOCK );
	} );

	const load = isSiteEditor => {
		window.newspack_saved_stories_editor = { is_site_editor: isSiteEditor, label: 'Guardar', description: 'Guarda la historia.' };
		jest.isolateModules( () => {
			jest.doMock( '@wordpress/blocks', () => mockBlocks );
			jest.doMock( '@wordpress/data', () => mockData );
			require( './editor' );
		} );
	};
	const mockBlocks = jest.requireActual( '@wordpress/blocks' );
	const mockData = jest.requireActual( '@wordpress/data' );

	it( 'is offered while a template is open and not in a story, where it would not count, but keeps its translated name', () => {
		load( '' );
		expect( names( 'inserter' ) ).toEqual( [] );
		expect( names() ).toEqual( [ 'Guardar' ] );
		expect( getBlockVariations( BLOCK )[ 0 ].description ).toBe( 'Guarda la historia.' );
		dispatch( 'core/editor' ).open( 'wp_template' );
		expect( names( 'inserter' ) ).toEqual( [ 'Guardar' ] );
		dispatch( 'core/editor' ).open( 'post' );
		expect( names( 'inserter' ) ).toEqual( [] );
	} );

	it( 'is offered in the Site Editor, except on content that is not a template', () => {
		dispatch( 'core/editor' ).open( null );
		load( '1' );
		expect( names( 'inserter' ) ).toEqual( [ 'Guardar' ] );
		dispatch( 'core/editor' ).open( 'page' );
		expect( names( 'inserter' ) ).toEqual( [] );
		expect( names() ).toEqual( [ 'Guardar' ] );
		dispatch( 'core/editor' ).open( 'wp_template_part' );
		expect( names( 'inserter' ) ).toEqual( [ 'Guardar' ] );
	} );
} );
