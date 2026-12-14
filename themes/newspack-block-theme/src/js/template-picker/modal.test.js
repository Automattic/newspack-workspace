import { act, fireEvent, render, screen } from '@testing-library/react';
import { createReduxStore, register } from '@wordpress/data';

const mockEditPost = jest.fn();
let mockCurrentTemplate = '';

jest.mock( './hooks', () => ( {
	PREFERENCE_SCOPE: 'newspack-block-theme',
	SHOW_ON_NEW_POSTS: 'showTemplatePicker',
	selectEditor: () => ( { getEditedPostAttribute: () => mockCurrentTemplate } ),
	useShowOnNewPosts: () => true,
} ) );

jest.mock( '@wordpress/block-editor', () => {
	const BlockPreview = () => <iframe title="Editor canvas" />;
	BlockPreview.Async = ( { children } ) => children;
	return { BlockPreview };
} );

jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/preferences', () => ( { store: 'core/preferences' } ) );
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn( () => Promise.resolve( {} ) ) );
jest.mock( './style.scss', () => ( {} ) );

import TemplatePickerModal from './modal';

const registerStore = ( name, actions ) =>
	register(
		createReduxStore( name, {
			reducer: ( state = {} ) => state,
			actions: Object.fromEntries(
				Object.entries( actions ).map( ( [ key, action ] ) => [
					key,
					( ...args ) => {
						action( ...args );
						return { type: 'NOOP' };
					},
				] )
			),
		} )
	);

registerStore( 'core/editor', { editPost: ( ...args ) => mockEditPost( ...args ) } );
registerStore( 'core/preferences', { set: jest.fn() } );
registerStore( 'core/notices', { createSuccessNotice: jest.fn(), createErrorNotice: jest.fn() } );

const options = [
	{ id: '', title: 'Single Posts', blocks: [] },
	{ id: 'single/wide-image', title: 'Single - Wide Image', blocks: [] },
	{ id: 'zz-custom-wide', title: 'ZZ Custom Wide', blocks: [] },
];

const renderModal = () =>
	render( <TemplatePickerModal options={ options } postType="post" defaultTemplate="" canSetDefault onClose={ jest.fn() } /> );

describe( 'TemplatePickerModal', () => {
	beforeEach( () => {
		mockEditPost.mockClear();
		mockCurrentTemplate = '';
	} );

	it( 'selects the template the post already uses', async () => {
		mockCurrentTemplate = 'zz-custom-wide';
		renderModal();
		await act( () => Promise.resolve() );
		expect( screen.getByRole( 'radio', { name: /ZZ Custom Wide/ } ) ).toHaveAttribute( 'aria-checked', 'true' );
		expect( screen.getByRole( 'radio', { name: /Single Posts/ } ) ).toHaveAttribute( 'aria-checked', 'false' );
	} );

	it( 'selects the default template for a post without one', async () => {
		renderModal();
		await act( () => Promise.resolve() );
		expect( screen.getByRole( 'radio', { name: /Single Posts/ } ) ).toHaveAttribute( 'aria-checked', 'true' );
	} );

	it( 'leaves the template alone when confirmed without a change', async () => {
		mockCurrentTemplate = 'zz-custom-wide';
		renderModal();
		await act( () => Promise.resolve() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Use Template' } ) );
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'leaves an unlisted template alone when confirmed without a change', async () => {
		mockCurrentTemplate = 'no-longer-available';
		renderModal();
		await act( () => Promise.resolve() );
		expect( screen.queryByRole( 'radio', { checked: true } ) ).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: 'Use Template' } ) );
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'selects a card only when focus moves to it from another card', async () => {
		mockCurrentTemplate = 'zz-custom-wide';
		renderModal();
		await act( () => Promise.resolve() );
		const first = screen.getByRole( 'radio', { name: /Single Posts/ } );
		const second = screen.getByRole( 'radio', { name: /Single - Wide Image/ } );
		fireEvent.focus( first, { relatedTarget: screen.getByRole( 'button', { name: 'Use Template' } ) } );
		expect( first ).toHaveAttribute( 'aria-checked', 'false' );
		fireEvent.focus( second, { relatedTarget: first } );
		expect( second ).toHaveAttribute( 'aria-checked', 'true' );
	} );

	it( 'applies a template the user picks', async () => {
		renderModal();
		await act( () => Promise.resolve() );
		fireEvent.click( screen.getByRole( 'radio', { name: /ZZ Custom Wide/ } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Use Template' } ) );
		expect( mockEditPost ).toHaveBeenCalledWith( { template: 'zz-custom-wide' } );
	} );

	it( 'keeps previews out of the tab order and the accessibility tree', async () => {
		renderModal();
		await act( () => Promise.resolve() );
		const previews = document.querySelectorAll( '.newspack-block-theme-template-picker__preview' );
		expect( previews ).toHaveLength( options.length );
		previews.forEach( preview => {
			expect( preview.inert ).toBe( true );
			expect( preview ).toHaveAttribute( 'aria-hidden', 'true' );
		} );
		document.querySelectorAll( 'iframe' ).forEach( iframe => {
			expect( iframe.closest( '.newspack-block-theme-template-picker__preview' )?.inert ).toBe( true );
		} );
	} );
} );
