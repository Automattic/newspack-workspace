/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { HidesAuthorsContext, withHiddenAuthors } from './hides-authors';

const BlockListBlock = ( { name, wrapperProps } ) => <div data-name={ name } style={ wrapperProps?.style } />;
const Filtered = withHiddenAuthors( BlockListBlock );

const renderBlock = ( props, hidesAuthors ) =>
	render(
		<HidesAuthorsContext.Provider value={ hidesAuthors }>
			<Filtered { ...props } />
		</HidesAuthorsContext.Provider>
	).container.firstChild;

describe( 'Byline and Avatar in a sponsored item', () => {
	it( 'hides the Byline and Avatar where the sponsor replaces the author', () => {
		expect( renderBlock( { name: 'newspack/byline' }, true ).style.display ).toBe( 'none' );
		expect( renderBlock( { name: 'newspack/avatar', wrapperProps: { style: { color: 'red' } } }, true ).style.display ).toBe( 'none' );
	} );

	it( 'leaves other blocks, other posts and a selected block alone', () => {
		expect( renderBlock( { name: 'core/post-title' }, true ).style.display ).toBe( '' );
		expect( renderBlock( { name: 'newspack/byline' }, false ).style.display ).toBe( '' );
		expect( renderBlock( { name: 'newspack/byline', isSelected: true }, true ).style.display ).toBe( '' );
	} );
} );
