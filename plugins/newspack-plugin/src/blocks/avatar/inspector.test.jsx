/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import AvatarInspectorControls from './inspector';

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <div>{ children }</div>,
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => <div>{ children }</div>,
	RangeControl: () => null,
	ToggleControl: ( { label } ) => <span>{ label }</span>,
} ) );

jest.mock( '@wordpress/i18n', () => ( {
	__: str => str,
} ) );

describe( 'AvatarInspectorControls', () => {
	const attributes = { size: 48, linkToAuthorArchive: false, hideOnSponsoredPosts: false };

	beforeEach( () => {
		global.newspack_blocks = { has_sponsors: true };
	} );

	afterEach( () => {
		delete global.newspack_blocks;
	} );

	it( 'offers hiding on sponsored posts when the avatar reads the post authors', () => {
		render( <AvatarInspectorControls attributes={ attributes } setAttributes={ jest.fn() } /> );

		expect( screen.getByText( 'Hide on sponsored posts' ) ).toBeInTheDocument();
	} );

	it( 'leaves the toggle out when the avatar shows an author from its parent block', () => {
		render( <AvatarInspectorControls attributes={ attributes } setAttributes={ jest.fn() } isNested /> );

		expect( screen.queryByText( 'Hide on sponsored posts' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Link to author archive' ) ).toBeInTheDocument();
	} );
} );
