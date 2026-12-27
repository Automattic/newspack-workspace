/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { applyFilters } from '@wordpress/hooks';
import { useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import './index';

jest.mock( './inspector', () => ( {
	UpdatedDateControl: () => null,
} ) );

jest.mock( '@wordpress/data', () => ( {
	useSelect: callback =>
		callback( store => {
			if ( store === 'core/editor' ) {
				return { getCurrentPostType: () => 'post', getEditedPostAttribute: () => '2026-12-22T10:00:00' };
			}
			if ( store === 'core' ) {
				return { getEntityRecord: () => ( { date_format: 'F j, Y' } ) };
			}
			return { getBlockParentsByBlockName: () => [] };
		} ),
} ) );

let mounts = 0;

const BlockListBlock = ( { wrapperProps } ) => {
	useEffect( () => {
		mounts++;
	}, [] );
	return <div data-testid="block" { ...wrapperProps } />;
};

const PostDateBlock = applyFilters( 'editor.BlockListBlock', BlockListBlock );

const props = attributes => ( { name: 'core/post-date', clientId: 'date', attributes } );

describe( 'Published date block preview', () => {
	beforeAll( () => {
		window.newspack_blocks = { post_date_updated_label: 'Updated %s', post_date_separator: '·' };
	} );

	afterAll( () => {
		delete window.newspack_blocks;
	} );

	beforeEach( () => {
		mounts = 0;
	} );

	it( 'previews the updated date on the same line', () => {
		const { getByTestId } = render( <PostDateBlock { ...props( { newspackUpdatedDate: 'same-line' } ) } /> );

		expect( getByTestId( 'block' ) ).toHaveAttribute( 'data-newspack-updated-date', 'same-line' );
		expect( getByTestId( 'block' ).style.getPropertyValue( '--newspack-updated-date' ) ).toBe( '" · Updated December 22, 2026"' );
	} );

	it( 'previews nothing on a date set by hand', () => {
		const { getByTestId } = render( <PostDateBlock { ...props( { newspackUpdatedDate: 'same-line', datetime: '2026-06-01T10:00:00' } ) } /> );

		expect( getByTestId( 'block' ) ).not.toHaveAttribute( 'data-newspack-updated-date' );
	} );

	it( 'keeps the block mounted when the setting changes', () => {
		const { getByTestId, rerender } = render( <PostDateBlock { ...props( {} ) } /> );
		expect( getByTestId( 'block' ) ).not.toHaveAttribute( 'data-newspack-updated-date' );

		rerender( <PostDateBlock { ...props( { newspackUpdatedDate: 'next-line' } ) } /> );
		expect( getByTestId( 'block' ) ).toHaveAttribute( 'data-newspack-updated-date', 'next-line' );

		rerender( <PostDateBlock { ...props( { newspackUpdatedDate: 'hide' } ) } /> );
		expect( getByTestId( 'block' ) ).not.toHaveAttribute( 'data-newspack-updated-date' );

		expect( mounts ).toBe( 1 );
	} );
} );
