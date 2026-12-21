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

jest.mock( '@wordpress/block-editor', () => {
	const { createContext, useContext } = jest.requireActual( 'react' );
	const { HidesAuthorsContext } = jest.requireActual( '../content-loop/hides-authors' );
	const BlockContext = createContext( {} );
	return {
		store: 'core/block-editor',
		BlockContextProvider: ( { value, children } ) => <BlockContext.Provider value={ value }>{ children }</BlockContext.Provider>,
		useBlockProps: props => props || {},
		useInnerBlocksProps: props => {
			const { postId } = useContext( BlockContext );
			return { ...props, 'data-testid': 'editable-item', 'data-post-id': postId, 'data-hides-authors': useContext( HidesAuthorsContext ) };
		},
		__experimentalUseBlockPreview: () => {
			const { postId } = useContext( BlockContext );
			return { 'data-testid': 'preview-item', 'data-post-id': postId, 'data-hides-authors': useContext( HidesAuthorsContext ) };
		},
	};
} );

jest.mock( '@wordpress/blocks', () => ( { getBlockType: name => ( { name } ) } ) );

jest.mock( '@wordpress/i18n', () => ( {
	__: str => str,
	sprintf: ( format, ...args ) => args.reduce( ( text, arg ) => text.replace( '%s', arg ), format ),
} ) );

jest.mock( '@wordpress/data', () => ( {
	useSelect: () => mockItemBlocks,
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

	describe( 'on posts whose sponsor replaces the author', () => {
		const sponsored = {
			newspack_sponsor_byline: { show_authors: false, sponsors: [ { name: 'Riverbend Bank', url: '', byline: 'Sponsored by', logo: null } ] },
		};
		const withAuthors = { newspack_sponsor_byline: { ...sponsored.newspack_sponsor_byline, show_authors: true } };
		const sponsoredPosts = [
			{ id: 21, type: 'post', post: sponsored },
			{ id: 22, type: 'post', post: { newspack_sponsor_byline: null } },
			{ id: 23, type: 'post', post: sponsored },
			{ id: 24, type: 'post', post: withAuthors },
		];
		const hidesAuthorsByPost = () =>
			Object.fromEntries(
				[ ...screen.getAllByTestId( 'editable-item' ), ...screen.getAllByTestId( 'preview-item' ) ]
					.filter( element => element.getAttribute( 'data-testid' ) === 'editable-item' || element.style.display !== 'none' )
					.map( element => [ element.getAttribute( 'data-post-id' ), element.getAttribute( 'data-hides-authors' ) ] )
			);

		afterEach( () => {
			mockItemBlocks = [];
		} );

		it( 'hides the author in the editable item and previews when the item has a Sponsor Byline', () => {
			mockItemBlocks = [ { name: 'core/group', innerBlocks: [ { name: 'newspack-blocks/content-loop-sponsor-byline', innerBlocks: [] } ] } ];
			render(
				<LoopPostsContext.Provider value={ sponsoredPosts }>
					<ItemEdit clientId="item" attributes={ {} } />
				</LoopPostsContext.Provider>
			);

			expect( hidesAuthorsByPost() ).toEqual( { 21: 'true', 22: 'false', 23: 'true', 24: 'false' } );
		} );

		it( 'keeps the author when the item has no Sponsor Byline', () => {
			mockItemBlocks = [ { name: 'newspack/byline', innerBlocks: [] } ];
			render(
				<LoopPostsContext.Provider value={ sponsoredPosts }>
					<ItemEdit clientId="item" attributes={ {} } />
				</LoopPostsContext.Provider>
			);

			expect( hidesAuthorsByPost() ).toEqual( { 21: 'false', 22: 'false', 23: 'false', 24: 'false' } );
		} );
	} );
} );
