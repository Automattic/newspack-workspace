/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { LoopPostsContext } from '../content-loop/context';
import Edit from './edit';

jest.mock( '@wordpress/block-editor', () => ( { useBlockProps: props => props || {} } ) );

jest.mock( '@wordpress/i18n', () => ( { __: str => str } ) );

const logo = { src: 'https://example.test/logo.png', width: 80, height: 20 };
const sponsors = [
	{ name: 'Alpha', url: 'https://example.test/alpha', byline: 'Sponsored by', logo },
	{ name: 'Bravo', url: '', byline: 'Presented by', logo: null },
	{ name: 'Charlie', url: 'https://example.test/charlie', byline: 'Sponsored by', logo },
];

const renderFor = ( post, isSelected = false ) =>
	render(
		<LoopPostsContext.Provider value={ post ? [ { id: 7, type: 'post', post } ] : [] }>
			<Edit context={ { postId: 7 } } isSelected={ isSelected } />
		</LoopPostsContext.Provider>
	).container.firstChild;

describe( 'Sponsor Byline in the editor', () => {
	it( 'previews the sponsor byline with the front end markup', () => {
		const block = renderFor( { newspack_sponsor_byline: { show_authors: false, sponsors } } );

		expect( block.className ).toBe( 'entry-sponsors' );
		expect( block.querySelectorAll( '.sponsor-logos img' ) ).toHaveLength( 2 );
		expect( block.querySelector( '.sponsor-logos a' ).getAttribute( 'rel' ) ).toContain( 'sponsored nofollow' );
		expect( block.querySelector( '.byline.sponsor-byline' ).textContent ).toBe( 'Sponsored by Alpha, Bravo and Charlie' );
	} );

	it( 'marks a sponsor byline the author byline follows', () => {
		expect( renderFor( { newspack_sponsor_byline: { show_authors: true, sponsors } } ).className ).toBe( 'entry-sponsors plus-author' );
	} );

	it( 'takes no room on a post without sponsors until selected', () => {
		expect( renderFor( { newspack_sponsor_byline: null } ).style.display ).toBe( 'none' );
		expect( renderFor( { newspack_sponsor_byline: null }, true ).textContent ).toBe( "This post isn't sponsored." );
	} );

	it( 'shows sponsor names and bylines with their entities decoded', () => {
		const encoded = [ { name: 'Riverbend &amp; Co', url: '', byline: 'Sponsored &#8212; by', logo: { ...logo } } ];
		const block = renderFor( { newspack_sponsor_byline: { show_authors: false, sponsors: encoded } } );

		expect( block.querySelector( '.byline.sponsor-byline' ).textContent ).toBe( 'Sponsored \u2014 by Riverbend & Co' );
		expect( block.querySelector( '.sponsor-logos img' ).getAttribute( 'alt' ) ).toBe( 'Riverbend & Co' );
	} );

	it( 'shows a sample byline before post data is loaded', () => {
		expect( renderFor( undefined ).textContent ).toBe( 'Sponsored by Sponsor Name' );
	} );
} );
