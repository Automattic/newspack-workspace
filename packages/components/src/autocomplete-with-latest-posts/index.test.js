/**
 * External dependencies
 */
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import AutocompleteWithLatestPosts from './';

jest.mock( '@wordpress/api-fetch' );

describe( 'AutocompleteWithLatestPosts', () => {
	it( 'selects a post that was loaded with Load more', async () => {
		const onChange = jest.fn();
		const fetchSuggestions = async ( search, offset ) => [ { value: offset + 1, label: `Story ${ offset + 1 }` } ];
		render( <AutocompleteWithLatestPosts fetchSuggestions={ fetchSuggestions } maxItemsToSuggest={ 2 } onChange={ onChange } /> );

		fireEvent.click( await screen.findByRole( 'button', { name: 'Load more' } ) );
		fireEvent.click( await screen.findByRole( 'button', { name: 'Story 2' } ) );

		expect( onChange ).toHaveBeenCalledWith( [ { value: 2, label: 'Story 2', postType: 'post' } ] );
	} );

	it( 'keeps Load more after a search with fewer results', async () => {
		apiFetch.mockImplementation( async ( { path } ) => {
			const isSearch = path.includes( 'search=Story' );
			return {
				headers: new Map( [ [ 'x-wp-total', isSearch ? '1' : '30' ] ] ),
				json: async () => [ { id: isSearch ? 9 : 1, title: { rendered: isSearch ? 'Story 9' : 'Story 1' } } ],
			};
		} );
		render( <AutocompleteWithLatestPosts onChange={ () => {} } /> );
		await screen.findByRole( 'button', { name: 'Load more' } );

		fireEvent.change( screen.getByRole( 'combobox' ), { target: { value: 'Story' } } );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 2 ), { timeout: 2000 } );
		expect( await screen.findByRole( 'option', { name: /Story 9/ } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Load more' } ) ).toBeInTheDocument();
	} );
} );
