/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { HidesSponsorBylineContext, withHiddenSponsorByline } from './hides-sponsor-byline';

const BlockListBlock = ( { name } ) => <div data-name={ name } />;
const Filtered = withHiddenSponsorByline( BlockListBlock );

const renderBlock = ( props, hidesSponsorByline ) =>
	render(
		<HidesSponsorBylineContext.Provider value={ hidesSponsorByline }>
			<Filtered { ...props } />
		</HidesSponsorBylineContext.Provider>
	).container.firstChild;

describe( 'Sponsor Byline in an item with a Byline', () => {
	it( 'leaves the Sponsor Byline out where the Byline shows the sponsors', () => {
		expect( renderBlock( { name: 'newspack-blocks/content-loop-sponsor-byline' }, true ) ).toBeNull();
	} );

	it( 'leaves the Byline, Avatar, other items and a selected Sponsor Byline alone', () => {
		expect( renderBlock( { name: 'newspack/byline' }, true ).dataset.name ).toBe( 'newspack/byline' );
		expect( renderBlock( { name: 'newspack/avatar' }, true ).dataset.name ).toBe( 'newspack/avatar' );
		expect( renderBlock( { name: 'newspack-blocks/content-loop-sponsor-byline' }, false ).dataset.name ).toBe(
			'newspack-blocks/content-loop-sponsor-byline'
		);
		expect( renderBlock( { name: 'newspack-blocks/content-loop-sponsor-byline', isSelected: true }, true ).dataset.name ).toBe(
			'newspack-blocks/content-loop-sponsor-byline'
		);
	} );
} );
