/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { LoopPostsContext } from '../content-loop/context';
import ItemEdit from './edit';

let mockItemBlocks = [];
let mockPostRecord = {};

jest.mock( '@wordpress/block-editor', () => {
	const { createContext, useContext } = jest.requireActual( 'react' );
	const { HidesSponsorBylineContext } = jest.requireActual( '../content-loop/hides-sponsor-byline' );
	const BlockContext = createContext( {} );
	return {
		store: 'core/block-editor',
		BlockContextProvider: ( { value, children } ) => <BlockContext.Provider value={ value }>{ children }</BlockContext.Provider>,
		useBlockProps: props => props || {},
		useInnerBlocksProps: props => {
			const { postId } = useContext( BlockContext );
			return {
				...props,
				'data-testid': 'editable-item',
				'data-post-id': postId,
				'data-hides-sponsor-byline': useContext( HidesSponsorBylineContext ),
			};
		},
		__experimentalUseBlockPreview: () => {
			const { postId } = useContext( BlockContext );
			return { 'data-testid': 'preview-item', 'data-post-id': postId, 'data-hides-sponsor-byline': useContext( HidesSponsorBylineContext ) };
		},
	};
} );

jest.mock( '@wordpress/blocks', () => ( { getBlockType: name => ( { name } ) } ) );

jest.mock( '@wordpress/i18n', () => ( {
	__: str => str,
	sprintf: ( format, ...args ) => args.reduce( ( text, arg ) => text.replace( '%s', arg ), format ),
} ) );

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

jest.mock( '@wordpress/data', () => ( {
	useSelect: callback =>
		callback( store => ( store === 'core' ? { getEditedEntityRecord: () => mockPostRecord } : { getBlocks: () => mockItemBlocks } ) ),
} ) );

const posts = [
	{ id: 11, type: 'post', post: { title: { rendered: 'First' } } },
	{ id: 12, type: 'post', post: { title: { rendered: 'Fish &amp; <em>chips</em>' } } },
	{ id: 13, type: 'post', post: { title: { rendered: '' } } },
];

describe( 'Content Loop item template editor', () => {
	it( 'renders one editable item and previews for the other posts', () => {
		render(
			<LoopPostsContext.Provider value={ posts }>
				<ItemEdit clientId="item" attributes={ {} } />
			</LoopPostsContext.Provider>
		);

		const editable = screen.getAllByTestId( 'editable-item' );
		expect( editable ).toHaveLength( 1 );
		expect( editable[ 0 ].getAttribute( 'data-post-id' ) ).toBe( '11' );

		const visiblePreviews = screen.getAllByTestId( 'preview-item' ).filter( element => element.style.display !== 'none' );
		expect( visiblePreviews.map( element => element.getAttribute( 'data-post-id' ) ) ).toEqual( [ '12', '13' ] );
	} );

	it.each( [
		[ 'puts a wide Separator between stacked posts with the Borders style', { className: 'is-style-borders' }, 2 ],
		[ 'leaves separators out without the Borders style', {}, 0 ],
		[ 'leaves separators out of a grid', { className: 'is-style-borders', layout: { type: 'grid' } }, 0 ],
		[ 'leaves separators out of a row', { className: 'is-style-borders', layout: { type: 'flex' } }, 0 ],
		[ 'puts separators between posts of a flow layout', { className: 'is-style-borders', layout: { type: 'default' } }, 2 ],
	] )( '%s', ( _name, attributes, count ) => {
		const { container } = render(
			<LoopPostsContext.Provider value={ posts }>
				<ItemEdit clientId="item" attributes={ attributes } />
			</LoopPostsContext.Provider>
		);

		const separators = container.querySelectorAll( 'hr.wp-block-separator.is-style-wide' );
		expect( separators ).toHaveLength( count );
		separators.forEach( separator => expect( separator.previousElementSibling ).not.toBeNull() );
		expect( container.firstElementChild.lastElementChild.tagName ).not.toBe( 'HR' );
	} );

	it( 'keeps the layout editable when the query found no posts', () => {
		render(
			<LoopPostsContext.Provider value={ [] }>
				<ItemEdit clientId="item" attributes={ {} } />
			</LoopPostsContext.Provider>
		);

		expect( screen.getAllByTestId( 'editable-item' ) ).toHaveLength( 1 );
		expect( screen.queryAllByTestId( 'preview-item' ) ).toHaveLength( 0 );
	} );

	it( 'names each preview after its post', () => {
		render(
			<LoopPostsContext.Provider value={ posts }>
				<ItemEdit clientId="item" attributes={ {} } />
			</LoopPostsContext.Provider>
		);

		const labels = screen.getAllByTestId( 'preview-item' ).map( element => element.getAttribute( 'aria-label' ) );
		expect( labels ).toEqual( [ 'Edit the layout on “First”', 'Edit the layout on “Fish & chips”', 'Edit the layout on an untitled post' ] );
	} );

	it.each( [ 'Enter', ' ' ] )( 'makes a preview editable with the %p key', key => {
		render(
			<LoopPostsContext.Provider value={ posts }>
				<ItemEdit clientId="item" attributes={ {} } />
			</LoopPostsContext.Provider>
		);

		fireEvent.keyDown( screen.getAllByTestId( 'preview-item' )[ 2 ], { key } );

		expect( screen.getByTestId( 'editable-item' ).getAttribute( 'data-post-id' ) ).toBe( '13' );
	} );

	it( 'ignores other keys on a preview', () => {
		render(
			<LoopPostsContext.Provider value={ posts }>
				<ItemEdit clientId="item" attributes={ {} } />
			</LoopPostsContext.Provider>
		);

		fireEvent.keyDown( screen.getAllByTestId( 'preview-item' )[ 2 ], { key: 'a' } );

		expect( screen.getByTestId( 'editable-item' ).getAttribute( 'data-post-id' ) ).toBe( '11' );
	} );

	describe( 'with a saved Sponsor Byline', () => {
		const hidesSponsorBylineByPost = () =>
			Object.fromEntries(
				[ ...screen.getAllByTestId( 'editable-item' ), ...screen.getAllByTestId( 'preview-item' ) ]
					.filter( element => element.getAttribute( 'data-testid' ) === 'editable-item' || element.style.display !== 'none' )
					.map( element => [ element.getAttribute( 'data-post-id' ), element.getAttribute( 'data-hides-sponsor-byline' ) ] )
			);
		const renderItem = () =>
			render(
				<LoopPostsContext.Provider value={ posts }>
					<ItemEdit clientId="item" attributes={ {} } />
				</LoopPostsContext.Provider>
			);

		const itemWithByline = [
			{
				name: 'core/group',
				innerBlocks: [
					{ name: 'newspack-blocks/content-loop-sponsor-byline', innerBlocks: [] },
					{ name: 'newspack/byline', innerBlocks: [] },
				],
			},
		];

		beforeEach( () => {
			mockPostRecord = { newspack_byline_sponsors: null };
		} );

		afterEach( () => {
			mockItemBlocks = [];
			mockPostRecord = {};
		} );

		it( 'leaves it out of every post when the item also has a Byline, which shows the sponsors', () => {
			mockItemBlocks = itemWithByline;
			renderItem();

			expect( hidesSponsorBylineByPost() ).toEqual( { 11: 'true', 12: 'true', 13: 'true' } );
		} );

		it( 'keeps it beside a Byline that cannot show sponsors', () => {
			mockItemBlocks = itemWithByline;
			mockPostRecord = { title: 'No sponsors field' };
			renderItem();

			expect( hidesSponsorBylineByPost() ).toEqual( { 11: 'false', 12: 'false', 13: 'false' } );
		} );

		it( 'keeps it when the item has no Byline', () => {
			mockItemBlocks = [ { name: 'newspack-blocks/content-loop-sponsor-byline', innerBlocks: [] } ];
			renderItem();

			expect( hidesSponsorBylineByPost() ).toEqual( { 11: 'false', 12: 'false', 13: 'false' } );
		} );
	} );
} );
