/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from './edit';
import { useBylineSponsors } from '../../shared/hooks/use-byline-sponsors';

jest.mock( '../../shared/hooks/use-custom-byline', () => ( {
	useCustomByline: () => ( { bylineActive: false, bylineContent: '' } ),
} ) );

jest.mock( '../../shared/hooks/use-coauthors', () => ( {
	useCoAuthors: () => ( { authors: [], isCapAvailable: false } ),
} ) );

jest.mock( './hooks/use-default-author', () => ( {
	useDefaultAuthor: () => ( { authorDetails: { id: 2, name: 'Jane Reporter' }, isLoading: false } ),
} ) );

jest.mock( '../../shared/hooks/use-byline-sponsors', () => ( {
	useBylineSponsors: jest.fn( () => null ),
	sponsorsReplaceAuthors: jest.requireActual( '../../shared/hooks/use-byline-sponsors' ).sponsorsReplaceAuthors,
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: () => null,
	useBlockProps: () => ( { className: 'wp-block-newspack-byline' } ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: () => null,
	Spinner: () => null,
	TextControl: () => null,
	ToggleControl: () => null,
} ) );

const sponsor = name => ( { name, url: `https://example.com/${ name.toLowerCase() }`, byline: 'Sponsored by', logo: null } );

const renderByline = () =>
	render(
		<Edit attributes={ { prefix: 'By', linkToAuthorArchive: true } } context={ { postId: 1, postType: 'post' } } setAttributes={ jest.fn() } />
	).container.firstChild;

describe( 'Byline Edit on sponsored posts', () => {
	afterEach( () => {
		useBylineSponsors.mockReturnValue( null );
	} );

	it( 'shows the author byline alone on an unsponsored post', () => {
		const byline = renderByline();

		expect( byline.textContent ).toBe( 'By Jane Reporter' );
		expect( byline.classList.contains( 'is-sponsored' ) ).toBe( false );
	} );

	it( 'shows only the sponsors where they replace the authors', () => {
		useBylineSponsors.mockReturnValue( { show_authors: false, sponsors: [ sponsor( 'Acme' ) ] } );
		const byline = renderByline();

		expect( byline.textContent ).toBe( 'Sponsored by Acme' );
		expect( byline.querySelector( '.sponsor-byline a' ).getAttribute( 'href' ) ).toBe( 'https://example.com/acme' );
		expect( byline.classList.contains( 'is-sponsored' ) ).toBe( true );
	} );

	it( 'shows the authors, then the sponsors, where they sit alongside', () => {
		useBylineSponsors.mockReturnValue( { show_authors: true, sponsors: [ sponsor( 'Acme' ), sponsor( 'Globex' ) ] } );

		const byline = renderByline();

		expect( byline.textContent ).toBe( 'By Jane Reporter · Sponsored by Acme and Globex' );
		expect( byline.querySelector( '.byline-separator' ).textContent ).toBe( '·' );
	} );
} );
