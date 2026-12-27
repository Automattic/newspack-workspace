/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from './edit';
import { useUserAvatar, usePostAuthors, useDefaultAvatar } from './hooks';
import { useCustomByline } from '../../shared/hooks/use-custom-byline';
import { useBylineSponsors } from '../../shared/hooks/use-byline-sponsors';

jest.mock( './hooks', () => ( {
	useUserAvatar: jest.fn(),
	usePostAuthors: jest.fn(),
	useDefaultAvatar: jest.fn( () => '' ),
} ) );

jest.mock( '../../shared/hooks/use-custom-byline', () => ( {
	useCustomByline: jest.fn(),
	extractAuthorIdsFromByline: jest.requireActual( '../../shared/hooks/use-custom-byline' ).extractAuthorIdsFromByline,
} ) );

jest.mock( '../../shared/hooks/use-byline-sponsors', () => ( {
	useBylineSponsors: jest.fn( () => null ),
	sponsorsReplaceAuthors: jest.requireActual( '../../shared/hooks/use-byline-sponsors' ).sponsorsReplaceAuthors,
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <div data-testid="inspector">{ children }</div>,
	useBlockProps: () => ( {} ),
	__experimentalUseBorderProps: () => ( { className: '', style: {} } ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => <div>{ children }</div>,
	RangeControl: () => null,
	ToggleControl: () => null,
} ) );

jest.mock( '@wordpress/i18n', () => ( {
	__: str => str,
} ) );

jest.mock( '@wordpress/url', () => ( {
	addQueryArgs: ( url, args ) => `${ url }?s=${ args.s }`,
	removeQueryArgs: url => url,
} ) );

const defaultProps = {
	attributes: { size: 48, linkToAuthorArchive: false },
	context: { postId: 1, postType: 'post' },
	setAttributes: jest.fn(),
};

const mockSingleAuthorAvatar = {
	src: 'https://example.com/author-avatar.jpg',
	alt: 'Author Avatar',
	minSize: 16,
	maxSize: 128,
};

describe( 'Avatar Edit', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'should show placeholder when custom byline is text-only (no author shortcodes)', () => {
		usePostAuthors.mockReturnValue( [] );
		useUserAvatar.mockReturnValue( mockSingleAuthorAvatar );
		useCustomByline.mockReturnValue( {
			bylineActive: true,
			bylineContent: 'By Staff Reporter',
		} );

		render( <Edit { ...defaultProps } /> );

		expect( screen.queryByRole( 'img', { name: 'No avatar available' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'img', { name: 'Author Avatar' } ) ).not.toBeInTheDocument();
	} );

	it( 'should render the single author avatar when no custom byline and no coauthors', () => {
		usePostAuthors.mockReturnValue( [] );
		useUserAvatar.mockReturnValue( mockSingleAuthorAvatar );
		useCustomByline.mockReturnValue( {
			bylineActive: false,
			bylineContent: '',
		} );

		render( <Edit { ...defaultProps } /> );

		expect( screen.getByRole( 'img' ) ).toBeInTheDocument();
	} );

	it( 'should render avatars when custom byline has author shortcodes', () => {
		const mockAuthors = [ { id: 1, name: 'Jane Doe', avatarSrc: 'https://example.com/jane.jpg' } ];
		usePostAuthors.mockReturnValue( mockAuthors );
		useUserAvatar.mockReturnValue( mockSingleAuthorAvatar );
		useCustomByline.mockReturnValue( {
			bylineActive: true,
			bylineContent: 'By [Author id=1]Jane Doe[/Author]',
		} );

		render( <Edit { ...defaultProps } /> );

		expect( screen.getByRole( 'img' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'img', { name: 'No avatar available' } ) ).not.toBeInTheDocument();
	} );

	describe( 'on a sponsored post', () => {
		const sponsor = ( name, logo = true ) => ( {
			name,
			url: `https://example.com/${ name.toLowerCase() }`,
			byline: 'Sponsored by',
			logo: logo ? { src: `https://example.com/${ name.toLowerCase() }.png`, width: 120, height: 40 } : null,
		} );

		beforeEach( () => {
			usePostAuthors.mockReturnValue( [] );
			useUserAvatar.mockReturnValue( mockSingleAuthorAvatar );
			useCustomByline.mockReturnValue( { bylineActive: false, bylineContent: '' } );
		} );

		afterEach( () => {
			useBylineSponsors.mockReturnValue( null );
		} );

		it( "shows the sponsor's logo, linked to the sponsor, where the sponsor replaces the authors", () => {
			useBylineSponsors.mockReturnValue( { show_authors: false, sponsors: [ sponsor( 'Acme' ) ] } );

			render( <Edit { ...defaultProps } attributes={ { ...defaultProps.attributes, linkToAuthorArchive: true } } /> );

			const logo = screen.getByRole( 'img', { name: 'Acme' } );
			expect( logo.getAttribute( 'src' ) ).toBe( 'https://example.com/acme.png' );
			expect( logo.classList.contains( 'is-sponsor-logo' ) ).toBe( true );
			expect( logo.closest( 'a' ).getAttribute( 'href' ) ).toBe( 'https://example.com/acme' );
			expect( screen.queryByRole( 'img', { name: 'Author Avatar' } ) ).not.toBeInTheDocument();
		} );

		it( "leaves the sponsor's logo unlinked when the block's links are off", () => {
			useBylineSponsors.mockReturnValue( { show_authors: false, sponsors: [ sponsor( 'Acme' ) ] } );

			render( <Edit { ...defaultProps } attributes={ { ...defaultProps.attributes, linkToAuthorArchive: false } } /> );

			expect( screen.getByRole( 'img', { name: 'Acme' } ).closest( 'a' ) ).toBeNull();
		} );

		it( 'shows the placeholder where the replacing sponsor has no logo', () => {
			useBylineSponsors.mockReturnValue( { show_authors: false, sponsors: [ sponsor( 'Acme', false ) ] } );

			render( <Edit { ...defaultProps } /> );

			expect( screen.getByRole( 'img', { name: 'No avatar available' } ) ).toBeInTheDocument();
		} );

		it( "keeps the author's avatar where the sponsor sits alongside the authors", () => {
			useBylineSponsors.mockReturnValue( { show_authors: true, sponsors: [ sponsor( 'Acme' ) ] } );

			render( <Edit { ...defaultProps } /> );

			expect( screen.getByRole( 'img', { name: 'Author Avatar' } ) ).toBeInTheDocument();
			expect( screen.queryByRole( 'img', { name: 'Acme' } ) ).not.toBeInTheDocument();
		} );
	} );

	describe( 'inside Author Profile', () => {
		const nestedProps = author => ( { ...defaultProps, context: { ...defaultProps.context, 'newspack-blocks/author': author } } );

		beforeEach( () => {
			usePostAuthors.mockReturnValue( [] );
			useUserAvatar.mockReturnValue( null );
			useCustomByline.mockReturnValue( {
				bylineActive: false,
				bylineContent: '',
			} );
			useDefaultAvatar.mockReturnValue( 'https://example.com/default-avatar.png' );
		} );

		it( 'should render the default avatar when the author has none', () => {
			render( <Edit { ...nestedProps( { id: 5, name: 'Jane Doe' } ) } /> );

			expect( screen.getByRole( 'img', { name: 'Jane Doe' } ) ).toBeInTheDocument();
		} );

		it( 'should render a placeholder instead of the default avatar when default avatars are hidden', () => {
			render( <Edit { ...nestedProps( { id: 5, name: 'Jane Doe', avatarHideDefault: true } ) } /> );

			expect( screen.getByRole( 'img', { name: 'No avatar available' } ) ).toBeInTheDocument();
			expect( screen.queryByRole( 'img', { name: 'Jane Doe' } ) ).not.toBeInTheDocument();
		} );

		it( 'should render the author avatar when default avatars are hidden', () => {
			render( <Edit { ...nestedProps( { id: 5, name: 'Jane Doe', avatar: 'https://example.com/jane.jpg', avatarHideDefault: true } ) } /> );

			expect( screen.getByRole( 'img', { name: 'Jane Doe' } ) ).toBeInTheDocument();
		} );
	} );
} );
