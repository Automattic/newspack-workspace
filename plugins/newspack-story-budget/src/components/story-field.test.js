import { render } from '@testing-library/react';

import StoryField from './story-field';

jest.mock( '@wordpress/data', () => ( {
	useSelect: callback =>
		callback( () => ( {
			isLoadingStory: () => false,
			canEditStory: () => true,
			getFieldError: () => null,
		} ) ),
	useDispatch: () => ( {} ),
} ) );

jest.mock( '@wordpress/block-editor', () => ( {} ) );
jest.mock( 'newspack-components', () => ( { StatusIndicator: () => null } ) );
jest.mock( '@wordpress/components', () => {
	const Box = ( { children } ) => <div>{ children }</div>;
	return new Proxy( {}, { get: () => Box } );
} );
jest.mock( '../store/constants', () => ( { NAMESPACE: 'newspack-story-budget' } ) );
jest.mock( './story-field-control', () => () => null );
jest.mock( '../utils', () => ( {
	__esModule: true,
	default: { fields: { getDisplayValue: () => null } },
} ) );

jest.mock( '../hooks', () => ( {
	useStory: () => ( { id: 12 } ),
	useStoryField: () => null,
} ) );

describe( 'StoryField', () => {
	// `useStoryField()` returns null for a slug the store has no field for, for
	// example a table column whose field a filter has since removed.
	it( 'renders nothing for a field the store does not know', () => {
		const { container } = render( <StoryField fieldId="removed_field" storyId={ 12 } /> );

		expect( container.innerHTML ).toBe( '' );
	} );
} );
