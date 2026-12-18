/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { LoopPostsContext } from '../content-loop/context';
import ItemEdit from './edit';

jest.mock( '@wordpress/block-editor', () => {
	const { createContext, useContext } = jest.requireActual( 'react' );
	const BlockContext = createContext( {} );
	return {
		store: 'core/block-editor',
		BlockContextProvider: ( { value, children } ) => <BlockContext.Provider value={ value }>{ children }</BlockContext.Provider>,
		useBlockProps: props => props || {},
		useInnerBlocksProps: props => {
			const { postId } = useContext( BlockContext );
			return { ...props, 'data-testid': 'editable-item', 'data-post-id': postId };
		},
		__experimentalUseBlockPreview: () => {
			const { postId } = useContext( BlockContext );
			return { 'data-testid': 'preview-item', 'data-post-id': postId };
		},
	};
} );

jest.mock( '@wordpress/blocks', () => ( { getBlockType: name => ( { name } ) } ) );

jest.mock( '@wordpress/data', () => ( {
	useSelect: () => [],
} ) );

const posts = [
	{ id: 11, type: 'post' },
	{ id: 12, type: 'post' },
	{ id: 13, type: 'post' },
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

	it( 'keeps the layout editable when the query found no posts', () => {
		render(
			<LoopPostsContext.Provider value={ [] }>
				<ItemEdit clientId="item" attributes={ {} } />
			</LoopPostsContext.Provider>
		);

		expect( screen.getAllByTestId( 'editable-item' ) ).toHaveLength( 1 );
		expect( screen.queryAllByTestId( 'preview-item' ) ).toHaveLength( 0 );
	} );
} );
