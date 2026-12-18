/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { SponsorByline } from './sponsor-byline';

const sponsor = ( name, overrides = {} ) => ( {
	name,
	url: '',
	byline: 'Sponsored by',
	logo: null,
	...overrides,
} );

describe( 'SponsorByline', () => {
	it( 'lists every sponsor after the first sponsor’s prefix, as the front end does', () => {
		const { container } = render(
			<SponsorByline sponsors={ [ sponsor( 'Example Bank' ), sponsor( 'Example Cafe' ), sponsor( 'Example Gym' ) ] } plusAuthors={ false } />
		);
		expect( container.querySelector( '.sponsor-byline' ).textContent ).toBe( 'Sponsored by Example Bank, Example Cafe and Example Gym' );
	} );

	it( 'shows logos only for sponsors that have one, linked to the sponsor', () => {
		const { container } = render(
			<SponsorByline
				sponsors={ [
					sponsor( 'Example Bank', {
						url: 'https://bank.example.test',
						logo: { src: 'https://bank.example.test/logo.png', width: 80, height: 40 },
					} ),
					sponsor( 'Example Cafe' ),
				] }
				plusAuthors={ false }
			/>
		);
		const logos = container.querySelectorAll( '.sponsor-logos img' );
		expect( logos ).toHaveLength( 1 );
		expect( logos[ 0 ].closest( 'a' ).getAttribute( 'href' ) ).toBe( 'https://bank.example.test' );
	} );

	it( 'marks the byline when the authors follow it', () => {
		const { container } = render( <SponsorByline sponsors={ [ sponsor( 'Example Bank' ) ] } plusAuthors /> );
		expect( container.firstChild.className ).toBe( 'entry-sponsors plus-author' );
	} );
} );
