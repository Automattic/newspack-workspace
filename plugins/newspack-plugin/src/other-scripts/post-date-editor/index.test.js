/**
 * External dependencies
 */
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';

const mockEditPost = jest.fn( () => ( { type: 'EDIT_POST' } ) );
let mockMeta = {};
let Panel;

jest.mock( '@wordpress/editor', () => ( { PluginPostStatusInfo: ( { children } ) => children } ) );
jest.mock( '@wordpress/plugins', () => ( {
	registerPlugin: ( _name, { render: component } ) => {
		Panel = component;
	},
} ) );

register(
	createReduxStore( 'core/editor', {
		reducer: ( state = {} ) => state,
		actions: { editPost: mockEditPost },
		selectors: {
			getCurrentPostType: () => 'post',
			getEditedPostAttribute: () => mockMeta,
		},
	} )
);

require( './index' );

const open = () => {
	fireEvent.click( screen.getByRole( 'button', { name: 'Edit updated date' } ) );
};

describe( 'post date editor row', () => {
	beforeEach( () => {
		mockEditPost.mockClear();
		mockMeta = {};
	} );

	it.each( [
		[ 'show', {}, 'Hidden', 'Shown', { newspack_show_updated_date: true } ],
		[ 'show', { newspack_show_updated_date: true }, 'Shown', 'Hidden', { newspack_show_updated_date: false } ],
		[ 'hide', {}, 'Shown', 'Hidden', { newspack_hide_updated_date: true } ],
		[ 'hide', { newspack_hide_updated_date: true }, 'Hidden', 'Shown', { newspack_hide_updated_date: false } ],
	] )( 'in %s mode with meta %j reads %s and writes the meta for %s', ( mode, meta, current, choice, expected ) => {
		window.newspackPostDate = { mode, postTypes: [ 'post' ], threshold: '24' };
		mockMeta = meta;
		render( <Panel /> );

		expect( screen.getByRole( 'button', { name: 'Edit updated date' } ) ).toHaveAccessibleDescription( current );
		open();
		fireEvent.click( screen.getByRole( 'radio', { name: choice } ) );

		expect( mockEditPost ).toHaveBeenCalledWith( { meta: expected } );
	} );

	it.each( [
		[ 'hide', '48', 'Readers see the updated date if the post was edited at least 48 hours after it was published.' ],
		[ 'hide', '1', 'Readers see the updated date if the post was edited at least 1 hour after it was published.' ],
		[ 'hide', '0', 'Readers see the date the post was last updated.' ],
		[ 'show', '24', 'Readers see the date the post was last updated.' ],
	] )( 'describes Shown in %s mode with a %s hour threshold', ( mode, threshold, description ) => {
		window.newspackPostDate = { mode, postTypes: [ 'post' ], threshold, hasOverride: '' };
		render( <Panel /> );

		open();

		expect( screen.getByRole( 'radio', { name: 'Shown' } ) ).toHaveAccessibleDescription( description );
	} );

	it.each( [
		[ 'show', '1', 'Another plugin can still show the updated date on this post.' ],
		[ 'show', '', '' ],
		[ 'hide', '1', '' ],
	] )( 'in %s mode with override flag "%s" describes Hidden as "%s"', ( mode, hasOverride, description ) => {
		window.newspackPostDate = { mode, postTypes: [ 'post' ], threshold: '24', hasOverride };
		render( <Panel /> );

		open();

		expect( screen.getByRole( 'radio', { name: 'Hidden' } ) ).toHaveAccessibleDescription( description );
	} );
} );
