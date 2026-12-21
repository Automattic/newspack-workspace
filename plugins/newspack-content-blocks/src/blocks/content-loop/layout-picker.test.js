/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { blockIcon } from './icon';
import { ChangeLayoutControl, focusBlockOnceDetached, getFitWidth, isWidthChange, LayoutPlaceholder } from './layout-picker';

const mockDispatch = { replaceBlocks: jest.fn(), replaceInnerBlocks: jest.fn(), selectBlock: jest.fn(), updateBlockAttributes: jest.fn() };
const mockState = { patterns: [], variations: [], innerBlocks: [], layoutParents: [], hasStage: true };

// A lazy fallback, not a spread of `jest.requireActual`: @wordpress/data imports itself through `../../`, which
// resolves to this mock, so reading its exports while it loads would re-enter this factory mid-load.
jest.mock( '@wordpress/data', () => {
	const mocked = {
		useSelect: mapSelect =>
			mapSelect( store =>
				store === 'core/blocks'
					? {
							getBlockVariations: () => mockState.variations,
							getBlockType: () => ( { title: 'Content Loop' } ),
					  }
					: {
							getBlockParentsByBlockName: () => mockState.layoutParents,
							getBlockRootClientId: () => null,
							__experimentalGetAllowedPatterns: () => mockState.patterns,
							getBlocks: () => mockState.innerBlocks,
					  }
			),
		useDispatch: () => mockDispatch,
	};
	return new Proxy( mocked, { get: ( target, key ) => ( key in target ? target[ key ] : jest.requireActual( '@wordpress/data' )[ key ] ) } );
} );

jest.mock( '@wordpress/block-editor', () => {
	const BlockPreview = ( { blocks } ) => <div data-testid="preview" data-blocks={ blocks.map( block => block.name ).join( ',' ) } />;
	BlockPreview.Async = ( { children } ) => children;
	return {
		store: 'core/block-editor',
		BlockPreview,
		BlockIcon: ( { icon, showColors } ) => <i data-testid="block-icon" data-foreground={ showColors ? icon.foreground : '' } />,
		BlockControls: ( { children } ) => <div data-testid="toolbar">{ children }</div>,
		__experimentalBlockVariationPicker: ( { variations, onSelect } ) =>
			variations.map( variation => (
				<button key={ variation.name } onClick={ () => onSelect( variation ) }>
					{ variation.title }
				</button>
			) ),
	};
} );

jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useViewportMatch: () => mockState.hasStage,
} ) );

jest.mock( 'newspack-colors', () => ( { __esModule: true, default: { 'primary-400': '#3366ff' } } ) );

jest.mock( '@wordpress/components', () => ( {
	Composite: jest.requireActual( '@wordpress/components' ).Composite,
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
	blockTypes: [ 'newspack-blocks/content-loop' ],
	blocks: [
		{
			name: 'newspack-blocks/content-loop',
			attributes: { postsToShow: 3, categories: [], align: 'wide' },
			innerBlocks: [ { name: 'newspack-blocks/content-loop-item', attributes: {}, innerBlocks: [] } ],
		},
	],
};

const loop = ( attributes, innerBlocks = [ { name: 'newspack-blocks/content-loop-item', attributes: {}, innerBlocks: [] } ] ) => ( {
	name: 'newspack-blocks/content-loop',
	attributes,
	innerBlocks,
} );

const railPattern = {
	name: 'newspack/content-loop-v2-featured-story-with-numbered-rail',
	title: 'Featured story with numbered rail',
	categories: [ 'newspack-content-loop-v2' ],
	blocks: [
		{
			name: 'core/columns',
			attributes: {
				metadata: { patternName: 'newspack/content-loop-v2-featured-story-with-numbered-rail', name: 'Featured story with numbered rail' },
			},
			innerBlocks: [
				{
					name: 'core/column',
					attributes: {},
					innerBlocks: [ { ...loop( { postsToShow: 5, className: 'is-style-featured' } ), clientId: 'lead-loop' } ],
				},
				{ name: 'core/column', attributes: {}, innerBlocks: [ loop( { postsToShow: 4, className: 'is-style-numbered' } ) ] },
			],
		},
	],
};

const unrelatedPattern = {
	name: 'core/query-standard',
	title: 'Standard query',
	categories: [ 'query' ],
	blocks: [ { name: 'core/query', attributes: {}, innerBlocks: [] } ],
};

const settle = () => act( () => new Promise( resolve => setTimeout( resolve, 20 ) ) );

const openPicker = async () => {
	fireEvent.click( screen.getByText( 'Choose Layout' ) );
	await settle();
};

const stageTitle = () => document.querySelector( '.newspack-content-loop-layout-picker__stage-title' )?.textContent;

describe( 'Content Loop v2 layout picker', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockState.patterns = [ loopPattern ];
		mockState.variations = [ { name: 'title-date', title: 'Title and Date', innerBlocks: [ [ 'core/post-title' ] ] } ];
		mockState.innerBlocks = [];
		mockState.layoutParents = [];
		mockState.hasStage = true;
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
		fireEvent.click( screen.getByRole( 'option', { name: 'Grid of three' } ) );

		expect( mockDispatch.updateBlockAttributes ).toHaveBeenCalledWith( 'loop', { align: 'wide', postsToShow: 3 } );
		const [ clientId, innerBlocks ] = mockDispatch.replaceInnerBlocks.mock.calls[ 0 ];
		expect( clientId ).toBe( 'loop' );
		expect( innerBlocks ).toEqual( [ { ...loopPattern.blocks[ 0 ].innerBlocks[ 0 ], cloned: true } ] );
		expect( mockDispatch.selectBlock ).toHaveBeenCalledWith( 'loop', 0 );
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
		fireEvent.click( screen.getByRole( 'option', { name: 'Grid of three' } ) );

		expect( mockDispatch.updateBlockAttributes ).toHaveBeenCalledWith( 'loop', { align: 'wide' } );
		expect( mockDispatch.replaceInnerBlocks ).toHaveBeenCalled();
	} );

	it( "keeps the loop's Load more block when the layout changes", () => {
		const loadMore = { name: 'newspack-blocks/content-loop-load-more', attributes: {}, innerBlocks: [] };
		mockState.innerBlocks = [ { name: 'newspack-blocks/content-loop-item', attributes: {}, innerBlocks: [] }, loadMore ];
		render( <ChangeLayoutControl clientId="loop" attributes={ { moreButton: true } } /> );
		fireEvent.click( screen.getByText( 'Change Layout' ) );
		fireEvent.click( screen.getByRole( 'option', { name: 'Grid of three' } ) );

		const [ , innerBlocks ] = mockDispatch.replaceInnerBlocks.mock.calls[ 0 ];
		expect( innerBlocks ).toEqual( [ { ...loopPattern.blocks[ 0 ].innerBlocks[ 0 ], cloned: true }, loadMore ] );
	} );

	it( 'lists one-loop and multi-loop layouts with their names and story counts', async () => {
		mockState.patterns = [ loopPattern, railPattern, unrelatedPattern ];
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		await openPicker();

		const listbox = screen.getByRole( 'listbox', { name: 'Layouts' } );
		const options = screen.getAllByRole( 'option' );
		expect( listbox.contains( options[ 0 ] ) ).toBe( true );
		expect( options.map( option => option.textContent ) ).toEqual( [ 'Grid of three3 stories', 'Featured story with numbered rail9 stories' ] );
		expect( screen.getByRole( 'option', { name: 'Featured story with numbered rail' } ).getAttribute( 'aria-describedby' ) ).toBeTruthy();
		expect( document.getElementById( options[ 1 ].getAttribute( 'aria-describedby' ) ).textContent ).toBe( '9 stories' );
	} );

	it( 'stages the focused layout and moves the stage with the arrow keys and Home and End', async () => {
		mockState.patterns = [ loopPattern, railPattern ];
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		await openPicker();
		const [ grid, rail ] = screen.getAllByRole( 'option' );

		expect( stageTitle() ).toBe( 'Grid of three' );
		expect( grid.getAttribute( 'aria-selected' ) ).toBe( 'true' );

		act( () => grid.focus() );
		fireEvent.keyDown( grid, { key: 'ArrowDown' } );
		await settle();
		expect( stageTitle() ).toBe( 'Featured story with numbered rail' );
		expect( rail.getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect( grid.getAttribute( 'aria-selected' ) ).toBe( 'false' );
		expect(
			document.querySelector( '.newspack-content-loop-layout-picker__sheet-preview [data-testid="preview"]' ).getAttribute( 'data-blocks' )
		).toBe( 'core/columns' );

		fireEvent.keyDown( document.activeElement, { key: 'Home' } );
		await settle();
		expect( stageTitle() ).toBe( 'Grid of three' );

		fireEvent.keyDown( document.activeElement, { key: 'End' } );
		await settle();
		expect( stageTitle() ).toBe( 'Featured story with numbered rail' );
	} );

	it( 'moves focus to the layout under the pointer, so Enter and the arrow keys carry on from it', async () => {
		mockState.patterns = [ loopPattern, railPattern, { ...loopPattern, name: 'newspack/content-loop-v2-third', title: 'Third' } ];
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		await openPicker();
		const [ grid, rail, third ] = screen.getAllByRole( 'option' );
		act( () => grid.focus() );

		fireEvent.mouseMove( rail, { clientX: 10, clientY: 10 } );
		fireEvent.mouseMove( rail, { clientX: 12, clientY: 14 } );
		await settle();
		expect( document.activeElement ).toBe( rail );
		expect( rail.getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect( stageTitle() ).toBe( 'Featured story with numbered rail' );

		fireEvent.keyDown( rail, { key: 'ArrowDown' } );
		await settle();
		expect( document.activeElement ).toBe( third );
		fireEvent.keyDown( third, { key: 'ArrowUp' } );
		await settle();
		fireEvent.keyDown( rail, { key: 'Enter' } );
		fireEvent.keyUp( rail, { key: 'Enter' } );
		await settle();

		expect( mockDispatch.replaceBlocks ).toHaveBeenCalled();
		expect( mockDispatch.updateBlockAttributes ).not.toHaveBeenCalled();
	} );

	it( 'ignores pointer events that come from the rail scrolling under a still pointer', async () => {
		mockState.patterns = [ loopPattern, railPattern ];
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		await openPicker();
		const [ grid, rail ] = screen.getAllByRole( 'option' );
		act( () => grid.focus() );

		fireEvent.mouseMove( grid, { clientX: 10, clientY: 10 } );
		fireEvent.mouseMove( rail, { clientX: 10, clientY: 10 } );
		await settle();

		expect( document.activeElement ).toBe( grid );
		expect( stageTitle() ).toBe( 'Grid of three' );
	} );

	it( 'offers only single-loop layouts to a loop that is already inside columns', async () => {
		mockState.patterns = [ loopPattern, railPattern ];
		mockState.layoutParents = [ 'column' ];
		render( <ChangeLayoutControl clientId="loop" attributes={ {} } /> );
		fireEvent.click( screen.getByText( 'Change Layout' ) );
		await settle();

		expect( screen.getAllByRole( 'option' ).map( option => option.querySelector( '[id$="-name"]' ).textContent ) ).toEqual( [ 'Grid of three' ] );
	} );

	it( 'keeps one stage preview while moving through the layouts', async () => {
		mockState.patterns = [ loopPattern, railPattern ];
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		await openPicker();
		const [ grid ] = screen.getAllByRole( 'option' );
		const stagePreview = () => document.querySelector( '.newspack-content-loop-layout-picker__sheet-preview [data-testid="preview"]' );
		const before = stagePreview();

		act( () => grid.focus() );
		fireEvent.keyDown( grid, { key: 'ArrowDown' } );
		await settle();

		expect( stagePreview() ).toBe( before );
		expect( stagePreview().getAttribute( 'data-blocks' ) ).toBe( 'core/columns' );
	} );

	it( 'focuses the loop once a single-loop layout has replaced the placeholder', async () => {
		const { container, rerender } = render(
			<div data-block="loop" tabIndex={ -1 }>
				<LayoutPlaceholder clientId="loop" attributes={ {} } />
			</div>
		);
		await openPicker();
		fireEvent.click( screen.getByRole( 'option', { name: 'Grid of three' } ) );
		rerender( <div data-block="loop" tabIndex={ -1 } /> );
		await settle();

		expect( document.activeElement ).toBe( container.firstChild );
	} );

	it( 'applies the layout on Enter and closes the picker', async () => {
		mockState.patterns = [ railPattern, loopPattern ];
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		await openPicker();
		const [ rail, grid ] = screen.getAllByRole( 'option' );
		act( () => rail.focus() );
		fireEvent.keyDown( rail, { key: 'ArrowDown' } );
		await settle();
		expect( document.activeElement ).toBe( grid );
		fireEvent.keyDown( grid, { key: 'Enter' } );
		fireEvent.keyUp( grid, { key: 'Enter' } );
		await settle();

		expect( mockDispatch.updateBlockAttributes ).toHaveBeenCalledWith( 'loop', { align: 'wide', postsToShow: 3 } );
		expect( mockDispatch.replaceBlocks ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( "replaces the loop with a multi-loop layout's blocks and carries the loop's query into its first loop", async () => {
		const loadMore = { name: 'newspack-blocks/content-loop-load-more', attributes: {}, innerBlocks: [] };
		mockState.innerBlocks = [ { name: 'newspack-blocks/content-loop-item', attributes: {}, innerBlocks: [] }, loadMore ];
		mockState.patterns = [ railPattern ];
		render( <LayoutPlaceholder clientId="loop" attributes={ { postsToShow: 3, categories: [ 7 ], loopId: 'abc' } } /> );
		await openPicker();
		fireEvent.click( screen.getByRole( 'option', { name: 'Featured story with numbered rail' } ) );

		expect( mockDispatch.updateBlockAttributes ).not.toHaveBeenCalled();
		expect( mockDispatch.replaceInnerBlocks ).not.toHaveBeenCalled();
		const [ clientId, [ columns ] ] = mockDispatch.replaceBlocks.mock.calls[ 0 ];
		expect( clientId ).toBe( 'loop' );
		expect( columns.name ).toBe( 'core/columns' );
		expect( columns.attributes.metadata ).toBeUndefined();
		const [ first, second ] = columns.innerBlocks.map( column => column.innerBlocks[ 0 ] );
		expect( first.attributes ).toEqual( { postsToShow: 5, categories: [ 7 ], loopId: 'abc', className: 'is-style-featured' } );
		expect( first.innerBlocks.map( block => block.name ) ).toEqual( [
			'newspack-blocks/content-loop-item',
			'newspack-blocks/content-loop-load-more',
		] );
		expect( second.attributes ).toEqual( { postsToShow: 4, className: 'is-style-numbered' } );
		expect( mockDispatch.selectBlock ).toHaveBeenCalledWith( 'lead-loop', 0 );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( "keeps the loop's number of stories when Change Layout picks a multi-loop layout", async () => {
		mockState.patterns = [ railPattern ];
		render( <ChangeLayoutControl clientId="loop" attributes={ { postsToShow: 8, className: 'is-style-ruled', loopId: 'abc' } } /> );
		fireEvent.click( screen.getByText( 'Change Layout' ) );
		await act( () => Promise.resolve() );
		fireEvent.click( screen.getByRole( 'option', { name: 'Featured story with numbered rail' } ) );

		const [ , [ columns ] ] = mockDispatch.replaceBlocks.mock.calls[ 0 ];
		expect( columns.innerBlocks[ 0 ].innerBlocks[ 0 ].attributes ).toEqual( { postsToShow: 8, loopId: 'abc', className: 'is-style-featured' } );
	} );

	it( 'shows no stage on narrow screens, where a tap applies the layout', async () => {
		mockState.hasStage = false;
		render( <LayoutPlaceholder clientId="loop" attributes={ {} } /> );
		await openPicker();

		expect( stageTitle() ).toBeUndefined();
		fireEvent.click( screen.getByRole( 'option', { name: 'Grid of three' } ) );
		expect( mockDispatch.updateBlockAttributes ).toHaveBeenCalledWith( 'loop', { align: 'wide', postsToShow: 3 } );
	} );

	it( 'hides Change Layout when no layouts are registered', () => {
		mockState.patterns = [];
		render( <ChangeLayoutControl clientId="loop" attributes={ {} } /> );

		expect( screen.queryByText( 'Change Layout' ) ).toBeNull();
	} );
} );

describe( 'getFitWidth', () => {
	it( 'narrows a tall layout so its whole height fits the box', () => {
		expect( getFitWidth( { width: 120, height: 80, ratio: 2 } ) ).toBe( 40 );
	} );

	it( 'keeps a short layout at the full width of the box', () => {
		expect( getFitWidth( { width: 120, height: 80, ratio: 0.25 } ) ).toBe( 120 );
	} );

	it( 'fits the preview inside an inset and never past its own width', () => {
		expect( getFitWidth( { width: 2000, height: 548, ratio: 0.5, inset: 48 } ) ).toBe( 1048 );
		expect( getFitWidth( { width: 2000, height: 2000, ratio: 0.5, inset: 48, max: 1200 } ) ).toBe( 1248 );
	} );
} );

describe( 'isWidthChange', () => {
	it( 'applies the first width and real changes, and ignores a pixel of rounding', () => {
		expect( isWidthChange( undefined, 400 ) ).toBe( true );
		expect( isWidthChange( 400, 401 ) ).toBe( false );
		expect( isWidthChange( 400, 399 ) ).toBe( false );
		expect( isWidthChange( 400, 402 ) ).toBe( true );
	} );
} );

describe( 'focusBlockOnceDetached', () => {
	const setup = () => {
		document.body.innerHTML = '<div data-block="loop" tabindex="-1"><button>Choose Layout</button></div>';
		return { block: document.querySelector( '[data-block]' ), opener: document.querySelector( 'button' ) };
	};
	const nextFrame = () => act( () => new Promise( resolve => window.requestAnimationFrame( resolve ) ) );

	it( 'focuses the block once its opener is gone', async () => {
		const { block, opener } = setup();
		focusBlockOnceDetached( opener, 'loop' );
		opener.remove();
		await nextFrame();

		expect( document.activeElement ).toBe( block );
	} );

	it( 'leaves focus alone when the opener is still there, as after Escape', async () => {
		const { opener } = setup();
		document.activeElement?.blur();
		focusBlockOnceDetached( opener, 'loop' );
		await nextFrame();

		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'leaves focus alone when it is already inside the block', async () => {
		const { block, opener } = setup();
		const field = document.createElement( 'input' );
		block.appendChild( field );
		focusBlockOnceDetached( opener, 'loop' );
		opener.remove();
		field.focus();
		await nextFrame();

		expect( document.activeElement ).toBe( field );
	} );
} );
