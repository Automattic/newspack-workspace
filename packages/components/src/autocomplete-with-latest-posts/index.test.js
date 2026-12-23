/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import AutocompleteWithLatestPosts from './';

describe( 'AutocompleteWithLatestPosts', () => {
	it( 'selects a post that was loaded with Load more', async () => {
		const onChange = jest.fn();
		const fetchSuggestions = async ( search, offset ) => [ { value: offset + 1, label: `Story ${ offset + 1 }` } ];
		render( <AutocompleteWithLatestPosts fetchSuggestions={ fetchSuggestions } maxItemsToSuggest={ 2 } onChange={ onChange } /> );

		fireEvent.click( await screen.findByRole( 'button', { name: 'Load more' } ) );
		fireEvent.click( await screen.findByRole( 'button', { name: 'Story 2' } ) );

		expect( onChange ).toHaveBeenCalledWith( [ { value: 2, label: 'Story 2', postType: 'post' } ] );
	} );
} );
