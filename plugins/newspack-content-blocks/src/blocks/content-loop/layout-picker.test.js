/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { blockIcon } from './icon';
import { ChangeLayoutControl, LayoutPlaceholder } from './layout-picker';

const mockDispatch = { replaceInnerBlocks: jest.fn(), updateBlockAttributes: jest.fn() };
const mockState = { patterns: [], variations: [], innerBlocks: [] };

jest.mock( '@wordpress/data', () => ( {
	useSelect: mapSelect =>
		mapSelect( store =>
			store === 'core/blocks'
				? {
						getBlockVariations: () => mockState.variations,
						getBlockType: () => ( { title: 'Content Loop' } ),
				  }
				: {
						getBlockRootClientId: () => null,
						getPatternsByBlockTypes: () => mockState.patterns,
						getBlocks: () => mockState.innerBlocks,
				  }
		),
	useDispatch: () => mockDispatch,
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	store: 'core/block-editor',
	BlockIcon: ( { icon, showColors } ) => <i data-testid="block-icon" data-foreground={ showColors ? icon.foreground : '' } />,
	BlockControls: ( { children } ) => <div data-testid="toolbar">{ children }</div>,
	__experimentalBlockPatternsList: ( { blockPatterns, onClickPattern } ) =>
		blockPatterns.map( pattern => (
			<button key={ pattern.name } onClick={ () => onClickPattern( pattern, pattern.blocks ) }>
				{ pattern.title }
			</button>
		) ),
	__experimentalBlockVariationPicker: ( { variations, onSelect } ) =>
		variations.map( variation => (
			<button key={ variation.name } onClick={ () => onSelect( variation ) }>
				{ variation.title }
			</button>
		) ),
} ) );

jest.mock( 'newspack-colors', () => ( { __esModule: true, default: { 'primary-400': '#3366ff' } } ) );

jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick } ) => <button onClick={ onClick }>{ children }</button>,
	ToolbarButton: ( { children, onClick } ) => <button onClick={ onClick }>{ children }</button>,
	Placeholder: ( { icon, label, instructions, children } ) => (
		<div>
			{ icon }
			<p>{ label }</p>
			<p>{ instructions }</p>
			{ children }
		</div>
	),
	Modal: ( { title, children } ) => (
		<div role="dialog" aria-label={ title }>
			{ children }
		</div>
	),
} ) );

jest.mock( '@wordpress/blocks', () => ( {
	store: 'core/blocks',
	getBlockType: name => ( { name } ),
	cloneBlock: block => ( { ...block, cloned: true } ),
	createBlock: ( name, attributes, innerBlocks ) => ( { name, attributes, innerBlocks } ),
	createBlocksFromInnerBlocksTemplate: template => template.map( ( [ name ] ) => ( { name, attributes: {}, innerBlocks: [] } ) ),
} ) );

const loopPattern = {
	name: 'newspack/content-loop-v2-grid',
	title: 'Grid of three',
	blocks: [
		{
			name: 'newspack-blocks/content-loop',
			attributes: { postsToShow: 3, categories: [], align: 'wide' },
			innerBlocks: [ { name: 'newspack-blocks/content-loop-item', attributes: {}, innerBlocks: [] } ],
		},
	],
};

describe( 'Content Loop v2 layout picker', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockState.patterns = [ loopPattern ];
		mockState.variations = [ { name: 'title-date', title: 'Title and Date', innerBlocks: [ [ 'core/post-title' ] ] } ];
		mockState.innerBlocks = [];
	} );

	it( 'offers a layout and a blank start', () => {
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );

		expect( screen.getByText( 'Choose Layout' ) ).toBeTruthy();
		expect( screen.getByText( 'Start Blank' ) ).toBeTruthy();
	} );

	it( "shows the block's own icon", () => {
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );

		expect( screen.getByTestId( 'block-icon' ).getAttribute( 'data-foreground' ) ).toBe( blockIcon.foreground );
	} );

	it( "fills the loop with the chosen pattern's blocks and its number of posts", () => {
		render( <LayoutPlaceholder clientId="loop" attributes={ { postsToShow: 6, categories: [ 7 ] } } /> );
		fireEvent.click( screen.getByText( 'Choose Layout' ) );
		fireEvent.click( screen.getByText( 'Grid of three' ) );

		expect( mockDispatch.updateBlockAttributes ).toHaveBeenCalledWith( 'loop', { align: 'wide', postsToShow: 3 } );
		const [ clientId, innerBlocks ] = mockDispatch.replaceInnerBlocks.mock.calls[ 0 ];
		expect( clientId ).toBe( 'loop' );
		expect( innerBlocks ).toEqual( [ { ...loopPattern.blocks[ 0 ].innerBlocks[ 0 ], cloned: true } ] );
	} );

	it( 'starts blank from the item layouts and keeps other blocks in the loop', () => {
		const heading = { name: 'core/heading', attributes: {}, innerBlocks: [] };
		mockState.innerBlocks = [ heading ];
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		fireEvent.click( screen.getByText( 'Start Blank' ) );
		fireEvent.click( screen.getByText( 'Title and Date' ) );

		expect( mockDispatch.replaceInnerBlocks ).toHaveBeenCalledWith(
			'loop',
			[
				heading,
				{
					name: 'newspack-blocks/content-loop-item',
					attributes: {},
					innerBlocks: [ { name: 'core/post-title', attributes: {}, innerBlocks: [] } ],
				},
			],
			false
		);
	} );

	it( 'changes the layout from the toolbar and keeps the query, number of posts included', () => {
		render( <ChangeLayoutControl clientId="loop" attributes={ { postsToShow: 6, categories: [ 7 ], loopId: 'abc' } } /> );
		fireEvent.click( screen.getByText( 'Change Layout' ) );
		fireEvent.click( screen.getByText( 'Grid of three' ) );

		expect( mockDispatch.updateBlockAttributes ).toHaveBeenCalledWith( 'loop', { align: 'wide' } );
		expect( mockDispatch.replaceInnerBlocks ).toHaveBeenCalled();
	} );

	it( "keeps the loop's Load more block when the layout changes", () => {
		const loadMore = { name: 'newspack-blocks/content-loop-load-more', attributes: {}, innerBlocks: [] };
		mockState.innerBlocks = [ { name: 'newspack-blocks/content-loop-item', attributes: {}, innerBlocks: [] }, loadMore ];
		render( <ChangeLayoutControl clientId="loop" attributes={ { moreButton: true } } /> );
		fireEvent.click( screen.getByText( 'Change Layout' ) );
		fireEvent.click( screen.getByText( 'Grid of three' ) );

		const [ , innerBlocks ] = mockDispatch.replaceInnerBlocks.mock.calls[ 0 ];
		expect( innerBlocks ).toEqual( [ { ...loopPattern.blocks[ 0 ].innerBlocks[ 0 ], cloned: true }, loadMore ] );
	} );

	it( 'hides Change Layout when no layouts are registered', () => {
		mockState.patterns = [];
		render( <ChangeLayoutControl clientId="loop" attributes={ {} } /> );

		expect( screen.queryByText( 'Change Layout' ) ).toBeNull();
	} );
} );
