/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { HidesAuthorsContext, withHiddenAuthors } from './hides-authors';

const BlockListBlock = ( { name } ) => <div data-name={ name } />;
const Filtered = withHiddenAuthors( BlockListBlock );

const renderBlock = ( props, hidesAuthors ) =>
	render(
		<HidesAuthorsContext.Provider value={ hidesAuthors }>
			<Filtered { ...props } />
		</HidesAuthorsContext.Provider>
	).container.firstChild;

describe( 'Byline and Avatar in a sponsored item', () => {
	it( 'leaves the Byline and Avatar out where the sponsor replaces the author', () => {
		expect( renderBlock( { name: 'newspack/byline' }, true ) ).toBeNull();
		expect( renderBlock( { name: 'newspack/avatar' }, true ) ).toBeNull();
	} );

	it( 'leaves other blocks, other posts and a selected block alone', () => {
		expect( renderBlock( { name: 'core/post-title' }, true ).dataset.name ).toBe( 'core/post-title' );
		expect( renderBlock( { name: 'newspack/byline' }, false ).dataset.name ).toBe( 'newspack/byline' );
		expect( renderBlock( { name: 'newspack/byline', isSelected: true }, true ).dataset.name ).toBe( 'newspack/byline' );
	} );
} );
