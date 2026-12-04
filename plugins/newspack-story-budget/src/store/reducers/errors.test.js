import errors from './errors';
import { clearSaveStoriesErrors } from '../actions';

// Importing the actions loads the real control, which reads a page global on import.
jest.mock( '../controls', () => ( {
	apiFetch: request => ( { type: 'STORY_BUDGET_FETCH', request } ),
} ) );

describe( 'errors reducer', () => {
	// The edit modal closes only once the save error is gone, so a retry after a
	// failed save can succeed only if this action actually clears it.
	it( 'clears the save error with the action the edit modal dispatches', () => {
		const failed = errors( {}, { type: 'SAVE_STORIES_ERROR', payload: { message: 'Save failed.' } } );
		expect( failed[ 'save-stories' ] ).toBe( 'Save failed.' );

		expect( errors( failed, clearSaveStoriesErrors() )[ 'save-stories' ] ).toBeNull();
	} );
} );
