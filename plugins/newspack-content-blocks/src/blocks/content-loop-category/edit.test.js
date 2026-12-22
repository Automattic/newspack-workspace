/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { LoopPostsContext } from '../content-loop/context';
import Edit from './edit';

jest.mock( '@wordpress/block-editor', () => ( { useBlockProps: props => props || {} } ) );

jest.mock( '@wordpress/i18n', () => ( { __: str => str } ) );

const renderFor = ( post, isSelected = false ) =>
	render(
		<LoopPostsContext.Provider value={ [ { id: 7, type: 'post', post } ] }>
			<Edit context={ { postId: 7 } } isSelected={ isSelected } />
		</LoopPostsContext.Provider>
	).container;

describe( 'Category label in the editor', () => {
	it( 'prints the category link straight inside the label, as the front end does', () => {
		const container = renderFor( {
			newspack_post_sponsors: false,
			newspack_category_info: '<a href="https://example.test/category/arts/">Arts &amp; Culture</a>',
		} );
		const label = container.firstChild;

		expect( label.className ).toBe( 'cat-links' );
		expect( label.children ).toHaveLength( 1 );
		expect( label.firstChild.tagName ).toBe( 'A' );
		expect( label.firstChild.textContent ).toBe( 'Arts & Culture' );
	} );

	it( 'prints nothing for a post without a category until selected', () => {
		const post = { newspack_post_sponsors: false, newspack_category_info: '' };

		expect( renderFor( post ).firstChild ).toBeNull();
		expect( renderFor( post, true ).textContent ).toBe( 'This post has no category.' );
	} );
} );
