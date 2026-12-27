/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, dispatch, register, select } from '@wordpress/data';
import { registerPlugin } from '@wordpress/plugins';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );

const META_KEY = 'newspack_post_subtitle';

const POST = { postType: 'post', renderingMode: 'post-only', meta: { [ META_KEY ]: 'Saved subtitle' } };

register(
	createReduxStore( 'core/editor', {
		reducer: ( state = POST, action ) => ( action.type === 'SET' ? { ...state, ...action.state } : state ),
		actions: {
			setState: state => ( { type: 'SET', state } ),
			editPost: ( { meta } ) => ( { type: 'SET', state: { meta } } ),
		},
		selectors: {
			getEditedPostAttribute: ( state, attribute ) => state[ attribute ],
			getCurrentPostType: state => state.postType,
			getRenderingMode: state => state.renderingMode,
		},
	} )
);

const getField = () => document.getElementById( 'newspack-post-subtitle-element' );

/**
 * Change the editor's state and redraw the canvas as the editor does: it shows
 * the title only for a post without its template, in a new element each time.
 */
const setEditor = state =>
	act( () => {
		dispatch( 'core/editor' ).setState( state );
		const { getCurrentPostType, getRenderingMode } = select( 'core/editor' );
		const showsTitle = getCurrentPostType() === 'post' && getRenderingMode() === 'post-only';
		const canvas = document.getElementById( 'canvas' );
		canvas.querySelector( '.editor-visual-editor__post-title-wrapper' )?.remove();
		if ( showsTitle ) {
			canvas.insertAdjacentHTML( 'beforeend', '<div class="editor-visual-editor__post-title-wrapper"></div>' );
		}
	} );

const waitForField = () => act( () => jest.advanceTimersByTime( 200 ) );

describe( 'the subtitle field', () => {
	let SubtitleField;

	beforeAll( () => {
		window.newspack_block_theme_subtitle_block = { post_meta_name: META_KEY };
		require( '../post-editor' );
		SubtitleField = registerPlugin.mock.calls[ 0 ][ 1 ].render;
	} );

	beforeEach( () => {
		jest.useFakeTimers();
		document.body.innerHTML = '<div id="canvas"></div>';
		setEditor( POST );
		render( <SubtitleField />, { container: document.body.appendChild( document.createElement( 'div' ) ) } );
		waitForField();
	} );

	afterEach( () => jest.useRealTimers() );

	const expectWorkingField = subtitle => {
		expect( getField().previousElementSibling ).toHaveClass( 'editor-visual-editor__post-title-wrapper' );
		expect( getField() ).toHaveTextContent( subtitle );
		getField().textContent = 'Typed subtitle';
		fireEvent.input( getField() );
		expect( select( 'core/editor' ).getEditedPostAttribute( 'meta' )[ META_KEY ] ).toBe( 'Typed subtitle' );
	};

	it( 'is a text field named Subtitle', () => {
		expect( screen.getByRole( 'textbox', { name: 'Subtitle' } ) ).toBe( getField() );
		expect( getField() ).toHaveAttribute( 'aria-multiline', 'true' );
	} );

	it.each( [ '<br>', '\n' ] )( 'offers to add a subtitle again once deleting its text leaves %j', leftover => {
		expect( getField() ).toHaveAttribute( 'aria-placeholder', 'Add subtitle' );

		getField().innerHTML = leftover;
		fireEvent.input( getField() );
		expect( getField() ).toBeEmptyDOMElement();
		expect( select( 'core/editor' ).getEditedPostAttribute( 'meta' )[ META_KEY ] ).toBe( '' );
	} );

	it.each( [ '<br>', '\n' ] )( 'leaves %j alone while a character is being composed', leftover => {
		getField().innerHTML = leftover;
		fireEvent.input( getField(), { isComposing: true } );
		expect( getField() ).not.toBeEmptyDOMElement();

		fireEvent.compositionEnd( getField() );
		expect( getField() ).toBeEmptyDOMElement();
		expect( select( 'core/editor' ).getEditedPostAttribute( 'meta' )[ META_KEY ] ).toBe( '' );
	} );

	it( 'leaves the canvas while the template is shown', () => {
		expectWorkingField( 'Saved subtitle' );

		setEditor( { renderingMode: 'template-locked' } );
		waitForField();
		expect( getField() ).toBeNull();

		setEditor( { renderingMode: 'post-only', meta: { [ META_KEY ]: 'Changed subtitle' } } );
		waitForField();
		expectWorkingField( 'Changed subtitle' );
	} );

	it( 'comes back after the template is edited from the post', () => {
		setEditor( { postType: 'wp_template', meta: undefined } );
		waitForField();
		expect( getField() ).toBeNull();

		setEditor( POST );
		waitForField();
		expectWorkingField( 'Saved subtitle' );
	} );

	it( 'stops looking for the title once the template is shown', () => {
		const setRenderingMode = renderingMode =>
			act( () => {
				dispatch( 'core/editor' ).setState( { renderingMode } );
			} );
		setEditor( { renderingMode: 'template-locked' } );
		setRenderingMode( 'post-only' );
		waitForField();
		expect( jest.getTimerCount() ).toBe( 1 );

		setRenderingMode( 'template-locked' );
		expect( jest.getTimerCount() ).toBe( 0 );
	} );
} );
