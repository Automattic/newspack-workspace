import { act, fireEvent, render, screen } from '@testing-library/react';
import { registerPlugin } from '@wordpress/plugins';

import './index';

const mockEditPost = jest.fn();
const mockSaveStory = jest.fn();
const mockFetchStory = jest.fn();
const mockClearErrors = jest.fn();
const mockCreateErrorNotice = jest.fn();
const mockRemoveNotice = jest.fn();
let mockAnswerSave;
let mockPostId = 0;
let mockStory;
let mockStoryError;
let mockPostEdits;
let mockIsSavingPost;
let mockIsAutosavingPost;
let mockPost;

jest.mock( '../style.scss', () => ( {} ) );

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );

jest.mock( '@wordpress/editor', () => ( {
	PluginPostStatusInfo: ( { children } ) => <div>{ children }</div>,
	store: 'core/editor',
} ) );

jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );

jest.mock( 'newspack-components', () => ( {} ) );

jest.mock( '@wordpress/data', () => ( {
	useSelect: callback =>
		callback( () => ( {
			getCurrentPostId: () => mockPostId,
			getStoryError: () => mockStoryError,
			getStory: () => mockStory,
			isSavingPost: () => mockIsSavingPost,
			isAutosavingPost: () => mockIsAutosavingPost,
			getCurrentPostAttribute: attribute => mockPost[ attribute ],
			getCurrentUser: () => ( { id: 2 } ),
			getPostEdits: () => mockPostEdits,
			isDeletingPost: () => false,
			isEditedPostNew: () => false,
		} ) ),
	useDispatch: () => ( {
		createErrorNotice: mockCreateErrorNotice,
		removeNotice: mockRemoveNotice,
		saveStory: mockSaveStory,
		fetchStory: mockFetchStory,
		clearErrors: mockClearErrors,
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
		<button type="button" onClick={ () => onChange( { ...story, description: 'Edited again' } ) }>
			Change description again
		</button>
		<output>{ story.description }</output>
		<button type="button" onClick={ () => onChange( { ...story, description: 'Original' } ) }>
			Restore description
		</button>
		<button type="button" onClick={ () => onChange( { ...story, description: null } ) }>
			Clear description
		</button>
	</>
) );

// Captured once: `registerPlugin()` runs when the module loads, and `clearAllMocks()` drops its calls.
const { render: renderPanel } = registerPlugin.mock.calls[ 0 ][ 1 ];

const isMarked = () => !! mockPostEdits.newspack_story_budget_edited;

const click = name => fireEvent.click( screen.getByRole( 'button', { name } ) );

describe( 'Story Budget editor panel', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		// Each save stays open until the test answers it, as the store does: with its final action.
		mockSaveStory.mockImplementation( () => new Promise( resolve => ( mockAnswerSave = resolve ) ) );
		// A new post each time: the panel keeps a post's unsaved changes until they are saved.
		mockPostId++;
		mockStory = { id: mockPostId, name: 'A story', description: 'Original', word_count: 120 };
		mockEditPost.mockImplementation( edits => Object.assign( mockPostEdits, edits ) );
		mockPostEdits = {};
		mockStoryError = undefined;
		mockIsSavingPost = false;
		mockIsAutosavingPost = false;
		mockPost = { status: 'draft', author: 2 };
	} );

	it( 'marks the post as edited when a field changes, outside the undo history', () => {
		render( renderPanel() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Change description' } ) );

		expect( isMarked() ).toBe( true );
		expect( mockEditPost ).toHaveBeenCalledWith( expect.anything(), { undoIgnore: true } );
	} );

	it( 'shows a save error until the error is cleared', () => {
		mockStoryError = 'Not saved.';
		const { rerender } = render( renderPanel() );
		expect( mockCreateErrorNotice ).toHaveBeenCalledWith( 'Not saved.', expect.objectContaining( { id: 'newspack-story-budget-story-error' } ) );
		expect( mockRemoveNotice ).not.toHaveBeenCalled();

		mockStoryError = undefined;
		rerender( renderPanel() );
		expect( mockRemoveNotice ).toHaveBeenCalledWith( 'newspack-story-budget-story-error' );
	} );

	// The editor moves to another post when it opens the template or a synced pattern, then comes back.
	it( 'keeps an unsaved change for its own post while the editor shows another one', () => {
		const [ postId, story, postEdits ] = [ mockPostId, mockStory, mockPostEdits ];
		const { rerender } = render( renderPanel() );
		click( 'Change description' );

		mockPostId++;
		mockStory = { id: mockPostId, description: 'Other post' };
		mockPostEdits = {};
		rerender( renderPanel() );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Other post' );
		expect( isMarked() ).toBe( false );

		[ mockPostId, mockStory, mockPostEdits ] = [ postId, story, postEdits ];
		rerender( renderPanel() );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Edited' );
		expect( isMarked() ).toBe( true );
	} );

	it( 'removes the mark when the field goes back to its saved value', () => {
		render( renderPanel() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Change description' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Restore description' } ) );

		expect( isMarked() ).toBe( false );
	} );

	it( 'removes the mark when a field that was empty is cleared again', () => {
		delete mockStory.description;
		render( renderPanel() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Change description' } ) );
		expect( isMarked() ).toBe( true );

		fireEvent.click( screen.getByRole( 'button', { name: 'Clear description' } ) );
		expect( isMarked() ).toBe( false );
	} );

	it.each( [
		[ "saves the change when the author's own draft autosaves", { status: 'draft', author: 2 }, 1 ],
		[ "leaves the change for a real save when someone else's draft autosaves", { status: 'draft', author: 1 }, 0 ],
		[ 'leaves the change for a real save when a published post autosaves', { status: 'publish', author: 2 }, 0 ],
	] )( '%s', ( name, post, saves ) => {
		mockPost = post;
		const { rerender } = render( renderPanel() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Change description' } ) );

		mockIsSavingPost = true;
		mockIsAutosavingPost = true;
		rerender( renderPanel() );

		expect( mockSaveStory ).toHaveBeenCalledTimes( saves );
		expect( isMarked() ).toBe( true );
	} );

	describe( 'while and after the fields save', () => {
		let rerender;

		const update = changes => {
			( { post: mockIsSavingPost = mockIsSavingPost, story: mockStory = mockStory } = changes );
			// The editor drops the edits it saved, the mark included. An autosave of a draft keeps them.
			if ( changes.post === false && ! mockIsAutosavingPost ) {
				mockPostEdits = {};
			}
			rerender( renderPanel() );
		};
		const answer = action => act( async () => mockAnswerSave( action ) );
		const succeed = () => answer( { type: 'SAVE_STORY_SUCCESS', payload: mockStory } );
		const fail = code => answer( { type: 'SAVE_STORY_ERROR', payload: { id: mockPostId, code, message: 'Not saved.' } } );
		const stored = description => ( { ...mockStory, description } );

		beforeEach( () => {
			( { rerender } = render( renderPanel() ) );
			click( 'Change description' );
			update( { post: true } );
		} );

		it( 'saves the change with the post, then removes the mark', async () => {
			expect( mockSaveStory ).toHaveBeenCalledWith( mockPostId, { id: mockPostId, description: 'Edited' } );
			expect( isMarked() ).toBe( true );

			update( { story: stored( 'Edited' ) } );
			await succeed();
			update( { post: false } );

			expect( isMarked() ).toBe( false );
		} );

		// The editor closes its "post published" panel as soon as the post counts as edited.
		it( 'leaves the mark off while only the fields are still saving, and warns before leaving', async () => {
			const leave = () => ! window.dispatchEvent( new Event( 'beforeunload', { cancelable: true } ) );
			update( { post: false } );
			expect( isMarked() ).toBe( false );
			expect( leave() ).toBe( true );

			update( { story: stored( 'Edited' ) } );
			await succeed();
			expect( isMarked() ).toBe( false );
			expect( leave() ).toBe( false );
		} );

		it( 'keeps a change made while the fields save, and saves it next', async () => {
			click( 'Change description again' );
			update( { story: stored( 'Edited' ) } );
			await succeed();
			update( { post: false } );

			expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Edited again' );
			expect( isMarked() ).toBe( true );

			update( { post: true } );
			expect( mockSaveStory ).toHaveBeenCalledTimes( 2 );
			expect( mockSaveStory ).toHaveBeenLastCalledWith( mockPostId, { id: mockPostId, description: 'Edited again' } );
		} );

		it( 'keeps a field put back to its old value while the new one saves', async () => {
			click( 'Restore description' );
			update( { story: stored( 'Edited' ) } );
			await succeed();
			update( { post: false } );

			expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Original' );
			expect( isMarked() ).toBe( true );
		} );

		it( 'shows the stored value when the API changes what was sent', async () => {
			update( { story: stored( 'Edited by the API' ) } );
			await succeed();
			update( { post: false } );

			expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Edited by the API' );
			expect( isMarked() ).toBe( false );
		} );

		it( 'keeps the change and the mark when the fields fail to save', async () => {
			await fail( 'failed_to_update_field' );
			update( { post: false } );

			expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Edited' );
			expect( isMarked() ).toBe( true );

			// Clearing the error first lets the same one show again.
			update( { post: true } );
			expect( mockClearErrors ).toHaveBeenCalledTimes( 2 );
			expect( mockSaveStory ).toHaveBeenCalledTimes( 2 );
		} );

		// Editing the post again after each autosave makes the editor autosave again, for as long as it fails.
		it( 'does not edit the post again when the fields fail to save with an autosave', async () => {
			mockIsAutosavingPost = true;
			mockEditPost.mockClear();
			await fail( 'failed_to_update_field' );
			update( { post: false } );

			expect( isMarked() ).toBe( true );
			expect( mockEditPost ).not.toHaveBeenCalled();
		} );

		// The editor autosaves again only after another edit of the post, so a mark that stays on is not enough.
		it( 'edits the post for each change, so a change made during an autosave gets its own', () => {
			mockIsAutosavingPost = true;
			mockEditPost.mockClear();
			click( 'Change description again' );

			expect( mockEditPost ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'keeps the change and the mark when the fields fail to save after the post has saved', async () => {
			update( { post: false } );
			await fail( 'failed_to_update_field' );

			expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Edited' );
			expect( isMarked() ).toBe( true );
		} );

		// The API has nothing to update when someone else has stored the same value in the meantime.
		it( 'gets the story again when the API already has the change stored', async () => {
			mockFetchStory.mockImplementation( async () => {
				mockStory = stored( 'Edited' );
				return { type: 'STORIES_APPEND' };
			} );
			await fail( 'missing_field' );
			update( { post: false } );

			expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Edited' );
			expect( isMarked() ).toBe( false );
			// Once before the save, and once more because nothing went wrong after all.
			expect( mockClearErrors ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'keeps the change when the API has it stored but the story cannot be fetched', async () => {
			mockFetchStory.mockResolvedValue( { type: 'FETCH_STORY_ERROR' } );
			await fail( 'missing_field' );
			update( { post: false } );

			expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Edited' );
			expect( isMarked() ).toBe( true );
			// Only the one before the save, so the error stays up.
			expect( mockClearErrors ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'waits for a running save before it sends the next one', async () => {
			click( 'Change description again' );
			update( { post: false } );
			update( { post: true } );
			expect( mockSaveStory ).toHaveBeenCalledTimes( 1 );

			update( { post: false } );
			mockEditPost.mockClear();
			update( { story: stored( 'Edited' ) } );
			await succeed();
			expect( mockSaveStory ).toHaveBeenCalledTimes( 2 );
			expect( mockSaveStory ).toHaveBeenLastCalledWith( mockPostId, { id: mockPostId, description: 'Edited again' } );
			expect( mockEditPost ).not.toHaveBeenCalled();
		} );
	} );
} );
