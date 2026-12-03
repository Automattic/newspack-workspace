import { render } from '@testing-library/react';

import StoriesEdit from './stories-edit';

jest.mock( '@wordpress/data', () => ( {
	useSelect: callback =>
		callback( () => ( {
			getSaveStoriesError: () => null,
			isSavingStories: () => false,
		} ) ),
	useDispatch: () => ( { saveStories: jest.fn(), clearSaveStoriesErrors: jest.fn() } ),
} ) );

jest.mock( '@wordpress/components', () => {
	const Box = ( { children } ) => <div>{ children }</div>;
	return new Proxy( {}, { get: () => Box } );
} );
jest.mock( 'newspack-components', () => ( {} ) );
jest.mock( '../store/constants', () => ( { NAMESPACE: 'newspack-story-budget' } ) );
jest.mock( './story-field-control', () => () => null );
jest.mock( '../hooks', () => ( {
	useFields: () => [],
	useStoryField: () => null,
} ) );

describe( 'StoriesEdit', () => {
	// The modal stays mounted while the table refreshes, so its selection can
	// empty out under it. The early return must not skip hooks that ran before.
	it( 'renders nothing, without crashing, when its stories go away', () => {
		const { rerender, container } = render( <StoriesEdit items={ [ { id: 12, title: 'A story' } ] } closeModal={ () => {} } /> );

		expect( () => rerender( <StoriesEdit items={ [] } closeModal={ () => {} } /> ) ).not.toThrow();
		expect( container.innerHTML ).toBe( '' );
	} );
} );
