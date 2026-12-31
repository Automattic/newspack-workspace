import { fireEvent, render, screen } from '@testing-library/react';
import { registerPlugin } from '@wordpress/plugins';

import './index';

const mockEditPost = jest.fn();
const mockSaveStory = jest.fn();
let mockStory;
let mockIsSavingPost;

jest.mock( '../style.scss', () => ( {} ) );

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );

jest.mock( '@wordpress/editor', () => ( {
	PluginPostStatusInfo: ( { children } ) => <div>{ children }</div>,
	store: 'core/editor',
} ) );

jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );

jest.mock( '@wordpress/data', () => ( {
	useSelect: callback =>
		callback( () => ( {
			getCurrentPostId: () => 7,
			getStoryError: () => null,
			getStory: () => mockStory,
			isSavingPost: () => mockIsSavingPost,
			isDeletingPost: () => false,
			isEditedPostNew: () => false,
		} ) ),
	useDispatch: () => ( {
		createErrorNotice: jest.fn(),
		saveStory: mockSaveStory,
		editPost: mockEditPost,
	} ),
} ) );

jest.mock( '../hooks', () => ( {
	useFields: () => [
		{ slug: 'name', name: 'Story Name', show_in_editor: true },
		{ slug: 'description', name: 'Description', show_in_editor: true },
		{ slug: 'word_count', name: 'Word Count', show_in_editor: false },
	],
} ) );

jest.mock( '../components/story-field-panel', () => ( { story, onChange } ) => (
	<>
		<button type="button" onClick={ () => onChange( { ...story, description: 'Edited' } ) }>
			Change description
		</button>
		<button type="button" onClick={ () => onChange( { ...story, description: 'Original' } ) }>
			Restore description
		</button>
	</>
) );

// Captured once: `registerPlugin()` runs when the module loads, and `clearAllMocks()` drops its calls.
const { render: renderPanel } = registerPlugin.mock.calls[ 0 ][ 1 ];

const MARKED = [ { newspack_story_budget_edited: true }, { undoIgnore: true } ];
const UNMARKED = [ { newspack_story_budget_edited: undefined }, { undoIgnore: true } ];

describe( 'Story Budget editor panel', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockStory = { id: 7, name: 'A story', description: 'Original', word_count: 120 };
		mockIsSavingPost = false;
	} );

	it( 'marks the post as edited when a field changes', () => {
		render( renderPanel() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Change description' } ) );

		expect( mockEditPost ).toHaveBeenLastCalledWith( ...MARKED );
	} );

	it( 'removes the mark when the field goes back to its saved value', () => {
		render( renderPanel() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Change description' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Restore description' } ) );

		expect( mockEditPost ).toHaveBeenLastCalledWith( ...UNMARKED );
	} );

	it( 'saves the change with the post, then removes the mark', () => {
		const { rerender } = render( renderPanel() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Change description' } ) );

		mockIsSavingPost = true;
		rerender( renderPanel() );

		expect( mockSaveStory ).toHaveBeenCalledWith( 7, { id: 7, description: 'Edited' } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( ...MARKED );

		mockStory = { ...mockStory, description: 'Edited' };
		mockIsSavingPost = false;
		rerender( renderPanel() );

		expect( mockEditPost ).toHaveBeenLastCalledWith( ...UNMARKED );
	} );
} );
