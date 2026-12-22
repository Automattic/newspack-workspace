/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, createSelector, dispatch, register, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { SidebarSubtitle } from '../components/sidebar-subtitle';
import actions from '../script-modules/entity-actions';

const META_KEY = 'newspack_post_subtitle';

const mockEditOptions = jest.fn();
const mockSave = jest.fn();
const mockNotice = jest.fn();

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );

const INITIAL = {
	record: { id: 23, status: 'publish', title: 'Saved title', meta: { [ META_KEY ]: 'Saved subtitle', views: 1 } },
	edits: {},
};

// Core drops an edit once the record has the same value. Edited meta is one object with every key.
const dropSavedEdits = ( { record, edits } ) => ( {
	record,
	edits: Object.fromEntries( Object.entries( edits ).filter( ( [ key, value ] ) => JSON.stringify( value ) !== JSON.stringify( record[ key ] ) ) ),
} );

register(
	createReduxStore( 'core', {
		reducer: ( state = INITIAL, { type, state: newState, edits, record } ) => {
			if ( type === 'SET' ) {
				return { ...state, ...newState };
			}
			if ( type === 'EDIT' ) {
				const meta = { ...state.record.meta, ...state.edits.meta, ...edits.meta };
				return dropSavedEdits( { ...state, edits: { ...state.edits, ...edits, meta } } );
			}
			if ( type === 'RECEIVE' ) {
				return dropSavedEdits( { ...state, record } );
			}
			return state;
		},
		actions: {
			setState: state => ( { type: 'SET', state } ),
			editEntityRecord:
				( kind, name, id, edits, options ) =>
				( { dispatch: storeDispatch } ) => {
					mockEditOptions( options );
					storeDispatch( { type: 'EDIT', edits } );
				},
			saveEntityRecord:
				( ...args ) =>
				async ( { select: storeSelect, dispatch: storeDispatch } ) => {
					const serverMeta = await mockSave( ...args );
					const saved = storeSelect.getEntityRecord();
					const record = { ...saved, meta: { ...saved.meta, ...args[ 2 ].meta, ...serverMeta } };
					storeDispatch( { type: 'RECEIVE', record } );
					return record;
				},
		},
		selectors: {
			getEntityRecord: state => state.record,
			getEditedEntityRecord: createSelector(
				( { record, edits } ) => ( { ...record, ...edits } ),
				state => [ state.record, state.edits ]
			),
			getEntityRecordEdits: state => state.edits,
		},
	} )
);
register(
	createReduxStore( 'core/editor', {
		reducer: ( state = 'post', action ) => ( action.type === 'SET' ? action.postType : state ),
		actions: { setPostType: postType => ( { type: 'SET', postType } ) },
		selectors: { getCurrentPostType: state => state, getCurrentPostId: () => 23 },
	} )
);
const notice = type => message => {
	mockNotice( type, message );
	return { type: 'NOTICE' };
};
register(
	createReduxStore( 'core/notices', {
		reducer: ( state = {} ) => state,
		actions: { createSuccessNotice: notice( 'success' ), createErrorNotice: notice( 'error' ) },
		selectors: {},
	} )
);

const editPost = edits =>
	act( async () => {
		await dispatch( 'core' ).editEntityRecord( 'postType', 'post', 23, edits );
	} );

beforeAll( () => {
	window.newspack_block_theme_subtitle_block = { post_meta_name: META_KEY };
} );

beforeEach( async () => {
	jest.clearAllMocks();
	mockSave.mockResolvedValue( {} );
	await act( async () => {
		await dispatch( 'core' ).setState( INITIAL );
		await dispatch( 'core/editor' ).setPostType( 'post' );
	} );
} );

describe( 'the subtitle in the sidebar', () => {
	const getCard = () => document.querySelector( '.editor-post-card-panel' );

	const openSidebar = ( actionsButton = '<button class="editor-all-actions-button"></button>' ) =>
		act( async () => {
			document.getElementById( 'sidebar' ).innerHTML = `<div class="editor-post-summary">
				<div class="editor-post-card-panel"><div id="header"><h2>Title</h2>${ actionsButton }</div></div>
			</div>`;
		} );

	const closeSidebar = () =>
		act( async () => {
			document.getElementById( 'sidebar' ).innerHTML = '';
		} );

	beforeEach( async () => {
		document.body.innerHTML = '<div id="sidebar"></div><div id="plugins"></div>';
		await openSidebar();
	} );

	const renderSubtitle = () => render( <SidebarSubtitle />, { container: document.getElementById( 'plugins' ) } );

	it( 'follows the title, is named for screen readers and includes unsaved changes', async () => {
		renderSubtitle();
		expect( document.getElementById( 'header' ).nextElementSibling ).toHaveTextContent( /^Subtitle: Saved subtitle$/ );

		await editPost( { meta: { [ META_KEY ]: 'Unsaved subtitle' } } );
		expect( getCard() ).toHaveTextContent( 'Subtitle: Unsaved subtitle' );
	} );

	it( 'comes back when the sidebar is closed and opened again', async () => {
		renderSubtitle();
		await closeSidebar();
		expect( document.body ).not.toHaveTextContent( 'Saved subtitle' );

		await openSidebar();
		expect( getCard() ).toHaveTextContent( 'Saved subtitle' );
	} );

	it( 'stays out of the revisions screen, where the title has no actions', async () => {
		renderSubtitle();
		await openSidebar( '' );
		expect( getCard() ).not.toHaveTextContent( 'Saved subtitle' );
	} );

	it.each( [ '', ' ' ] )( 'adds nothing to the card for the subtitle "%s"', async subtitle => {
		renderSubtitle();
		await editPost( { meta: { [ META_KEY ]: subtitle } } );
		expect( getCard().children ).toHaveLength( 1 );
	} );

	it( 'shows on posts only', async () => {
		await act( async () => {
			await dispatch( 'core/editor' ).setPostType( 'page' );
		} );
		renderSubtitle();
		expect( getCard().children ).toHaveLength( 1 );
	} );
} );

describe( 'the Rename subtitle action', () => {
	const { RenderModal, isEligible, label } = actions[ 'newspack-rename-subtitle' ];
	const closeModal = jest.fn();
	const onActionPerformed = jest.fn();
	const items = [ { id: 23 } ];

	const renderModal = () => render( <RenderModal items={ items } closeModal={ closeModal } onActionPerformed={ onActionPerformed } /> );
	const getInput = () => screen.getByRole( 'textbox', { name: 'Subtitle' } );
	const type = value => fireEvent.change( getInput(), { target: { value } } );
	const save = () =>
		act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );
		} );
	const getEditedPost = () => select( 'core' ).getEditedEntityRecord( 'postType', 'post', 23 );
	const getEdits = () => select( 'core' ).getEntityRecordEdits( 'postType', 'post', 23 );

	it( 'reads Add subtitle on a post without one', () => {
		const getLabel = meta => label( [ { id: 23, meta } ] );
		expect( getLabel( { [ META_KEY ]: 'A subtitle' } ) ).toBe( 'Rename subtitle' );
		expect( getLabel( { [ META_KEY ]: ' ' } ) ).toBe( 'Add subtitle' );
		expect( getLabel( {} ) ).toBe( 'Add subtitle' );
	} );

	it( 'is for posts the user can edit, outside the trash', () => {
		expect( isEligible( { id: 23, status: 'publish', permissions: { update: true } } ) ).toBe( true );
		expect( isEligible( { id: 23, status: 'trash', permissions: { update: true } } ) ).toBe( false );
		expect( isEligible( { id: 23, status: 'publish', permissions: { update: false } } ) ).toBe( false );
	} );

	it( 'saves the subtitle alone and keeps the other unsaved edits', async () => {
		await editPost( { title: 'Unsaved title', meta: { other_key: 'Unsaved', [ META_KEY ]: 'Unsaved subtitle' } } );
		renderModal();
		expect( getInput() ).toHaveValue( 'Unsaved subtitle' );

		type( 'New subtitle' );
		await save();
		expect( mockSave.mock.calls ).toEqual( [
			[ 'postType', 'post', { id: 23, meta: { [ META_KEY ]: 'New subtitle' } }, { throwOnError: true } ],
		] );
		expect( getEditedPost() ).toMatchObject( { title: 'Unsaved title', meta: { other_key: 'Unsaved', [ META_KEY ]: 'New subtitle' } } );
		expect( closeModal ).toHaveBeenCalled();
		expect( onActionPerformed ).toHaveBeenCalledWith( items );
		expect( mockNotice.mock.calls ).toEqual( [ [ 'success', 'Subtitle updated' ] ] );
	} );

	it( 'leaves nothing unsaved when the server changes other meta during the save', async () => {
		mockSave.mockResolvedValue( { views: 2 } );
		renderModal();
		type( 'New subtitle' );
		await save();
		expect( getEdits() ).toEqual( {} );
		expect( getEditedPost().meta ).toEqual( { [ META_KEY ]: 'New subtitle', views: 2 } );
	} );

	it( 'keeps an unsaved meta edit beside what the server changed', async () => {
		await editPost( { meta: { other_key: 'Unsaved' } } );
		mockSave.mockResolvedValue( { views: 2 } );
		renderModal();
		type( 'New subtitle' );
		await save();
		expect( getEdits().meta ).toEqual( { [ META_KEY ]: 'New subtitle', views: 2, other_key: 'Unsaved' } );
	} );

	it( 'keeps a subtitle typed elsewhere during the save', async () => {
		mockSave.mockImplementation( async () => {
			await dispatch( 'core' ).editEntityRecord( 'postType', 'post', 23, { meta: { [ META_KEY ]: 'Typed later' } } );
		} );
		renderModal();
		type( 'New subtitle' );
		await save();
		expect( getEdits().meta[ META_KEY ] ).toBe( 'Typed later' );
	} );

	it( 'adds no undo step', async () => {
		renderModal();
		type( 'New subtitle' );
		await save();
		mockEditOptions.mock.calls.forEach( ( [ options ] ) => expect( options ).toEqual( { undoIgnore: true } ) );
	} );

	it( 'changes nothing on Cancel', () => {
		renderModal();
		type( 'New subtitle' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( closeModal ).toHaveBeenCalled();
		expect( mockSave ).not.toHaveBeenCalled();
		expect( getEdits() ).toEqual( {} );
	} );

	it( 'reports a failed save and keeps the typed subtitle as an unsaved edit', async () => {
		mockSave.mockRejectedValue( { code: 'rest_error', message: 'Not allowed' } );
		renderModal();
		type( 'New subtitle' );
		await save();
		expect( mockNotice.mock.calls ).toEqual( [ [ 'error', 'Not allowed' ] ] );
		expect( getEditedPost().meta[ META_KEY ] ).toBe( 'New subtitle' );
	} );

	it( 'leaves the subtitle of a new post for its first save', async () => {
		await act( async () => {
			await dispatch( 'core' ).setState( { record: { ...INITIAL.record, status: 'auto-draft' } } );
		} );
		renderModal();
		type( 'New subtitle' );
		await save();
		expect( mockSave ).not.toHaveBeenCalled();
		expect( getEditedPost().meta[ META_KEY ] ).toBe( 'New subtitle' );
	} );
} );
