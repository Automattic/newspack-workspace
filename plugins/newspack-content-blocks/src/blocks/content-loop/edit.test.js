/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from './edit';

const mockState = {
	isPreviewMode: false,
	loops: [],
	realPosts: [],
	getEntityRecords: jest.fn( () => [] ),
};
const mockReflow = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	useSelect: mapSelect =>
		mapSelect( store => {
			if ( store === 'core' ) {
				return { getEntityRecords: mockState.getEntityRecords };
			}
			return {
				getSettings: () => ( { isPreviewMode: mockState.isPreviewMode } ),
				getBlocksByName: () => mockState.loops.map( loop => loop.clientId ),
				getBlockAttributes: id => mockState.loops.find( loop => loop.clientId === id )?.attributes,
				getBlocks: () => [ { name: 'newspack-blocks/content-loop-item', innerBlocks: [ { name: 'core/post-title', innerBlocks: [] } ] } ],
			};
		} ),
	useDispatch: () => ( { reflow: mockReflow } ),
} ) );

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

jest.mock( '@wordpress/block-editor', () => ( {
	store: 'core/block-editor',
	InspectorControls: () => null,
	RichText: () => null,
	useBlockProps: props => props || {},
	useInnerBlocksProps: props => props || {},
} ) );

jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children } ) => <div>{ children }</div>,
	PanelBody: () => null,
	SelectControl: () => null,
	Spinner: () => <div data-testid="spinner" />,
	ToggleControl: () => null,
} ) );

jest.mock( '@wordpress/i18n', () => ( { __: text => text } ) );

jest.mock( '../../components/query-controls', () => () => null );
jest.mock( '../../components/editor-panels', () => ( { PostTypesPanel: () => null, PostStatusesPanel: () => null } ) );
jest.mock( '../homepage-articles/store', () => ( { STORE_NAMESPACE: 'newspack-blocks/homepage-articles' } ) );
jest.mock( '../homepage-articles/utils', () => ( {
	getContextualEditorSupport: () => ( { isArchiveContext: false, isTemplateContext: false } ),
	isBlogPrivate: () => false,
	postsBlockSelector: () => ( { isEditorBlock: true, latestPosts: mockState.realPosts, error: undefined } ),
	shouldReflow: () => false,
} ) );
jest.mock( './layout-picker', () => ( { ChangeLayoutControl: () => null, LayoutPlaceholder: () => null } ) );
jest.mock( './context', () => ( {
	LoopPostsContext: {
		Provider: ( { value, children } ) => (
			<div data-testid="loop-posts" data-ids={ value.map( post => post.id ).join( ',' ) }>
				{ children }
			</div>
		),
	},
} ) );

const attributes = { postsToShow: 3, loopId: 'loop-a', specificPosts: [], moreButton: false };

const renderLoop = ( props = {} ) => {
	render( <Edit clientId="a" attributes={ { ...attributes, ...props } } setAttributes={ jest.fn() } /> );
	return screen.getByTestId( 'loop-posts' ).getAttribute( 'data-ids' ).split( ',' ).filter( Boolean ).map( Number );
};

describe( 'Content Loop posts', () => {
	beforeEach( () => {
		mockState.isPreviewMode = false;
		mockState.loops = [ { clientId: 'a', attributes } ];
		mockState.realPosts = [
			{ id: 7, type: 'post' },
			{ id: 8, type: 'post' },
			{ id: 9, type: 'post' },
		];
		mockState.getEntityRecords.mockClear();
		mockReflow.mockClear();
	} );

	it( 'shows the real query results once the block is placed', () => {
		expect( renderLoop() ).toEqual( [ 7, 8, 9 ] );
		expect( mockReflow ).toHaveBeenCalled();
	} );

	it( 'never shows sample posts on the canvas, even before the query returns', () => {
		mockState.realPosts = null;
		expect( renderLoop() ).toEqual( [] );
		expect( screen.getByTestId( 'spinner' ) ).toBeTruthy();
	} );

	it( 'shows sample posts in a preview, without querying or reflowing the site', () => {
		mockState.isPreviewMode = true;
		const ids = renderLoop();
		expect( ids ).toHaveLength( 3 );
		expect( ids.every( id => id < 0 ) ).toBe( true );
		expect( mockState.getEntityRecords ).not.toHaveBeenCalled();
		expect( mockReflow ).not.toHaveBeenCalled();
	} );

	it( 'starts a later loop in a preview after the stories earlier loops show', () => {
		mockState.isPreviewMode = true;
		mockState.loops = [
			{ clientId: 'lead', attributes: { postsToShow: 1 } },
			{ clientId: 'a', attributes },
		];
		expect( renderLoop() ).toEqual( [ -1002, -1003, -1004 ] );
	} );
} );
