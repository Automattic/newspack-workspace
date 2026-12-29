window.newspack_content_blocks_data = { assets_path: '' };

jest.mock( '@wordpress/data', () => ( { register: jest.fn(), select: jest.fn() } ) );

const { select: selectFromPage } = require( '@wordpress/data' );
const { STORE_NAMESPACE } = require( './store' );
const { queryCriteriaFromAttributes, getContextualPreviewQuery, getContextualEditorSupport, postsBlockSelector } = require( './utils' );

describe( 'queryCriteriaFromAttributes', () => {
	it( 'keeps the included post statuses in Static mode, so selected drafts can load', () => {
		const criteria = queryCriteriaFromAttributes( {
			specificMode: true,
			specificPosts: [ 12 ],
			includedPostStatuses: [ 'publish', 'draft' ],
		} );

		expect( criteria.include ).toEqual( [ 12 ] );
		expect( criteria.includedPostStatuses ).toEqual( [ 'publish', 'draft' ] );
	} );
} );

describe( 'getContextualPreviewQuery', () => {
	it( 'previews posts from the edited post categories, without the post itself', () => {
		expect( getContextualPreviewQuery( 'post', 7, [ 3, 4 ] ) ).toEqual( {
			exclude_id: 7,
			taxonomy: 'category',
			terms: [ 3, 4 ],
			post_type: [ 'post' ],
		} );
	} );

	it( 'previews the latest posts in a template, and without categories', () => {
		expect( getContextualPreviewQuery( 'wp_template', 0, [ 3 ] ) ).toBeUndefined();
		expect( getContextualPreviewQuery( 'wp_block', 0, undefined ) ).toBeUndefined();
		expect( getContextualPreviewQuery( 'page', 9, undefined ) ).toEqual( { exclude_id: 9 } );
	} );

	it( 'keeps a post type with categories to its own type, even with none picked', () => {
		expect( getContextualPreviewQuery( 'story', 5, [] ) ).toEqual( { exclude_id: 5, post_type: [ 'story' ] } );
	} );
} );

describe( 'getContextualEditorSupport', () => {
	it( 'offers archive settings where a block can render on archives', () => {
		const archive = { isArchiveContext: true, isTemplateContext: true };
		expect( getContextualEditorSupport( 'wp_template' ) ).toEqual( archive );
		expect( getContextualEditorSupport( 'wp_template_part' ) ).toEqual( archive );
		expect( getContextualEditorSupport( 'wp_block' ) ).toEqual( archive );
	} );

	it( 'treats the widgets editor as an archive without a block template', () => {
		expect( getContextualEditorSupport( null ) ).toEqual( { isArchiveContext: true, isTemplateContext: false } );
	} );

	it( 'offers neither in posts and pages', () => {
		expect( getContextualEditorSupport( 'post' ) ).toEqual( { isArchiveContext: false, isTemplateContext: false } );
	} );
} );

describe( 'postsBlockSelector', () => {
	const realPosts = [ { id: 1 }, { id: 2 } ];
	const pageBlockEditor = { getBlocks: () => [ { clientId: 'template', name: 'core/group', innerBlocks: [] } ] };

	// With the template shown, the edited post's blocks keep their own clientIds while the canvas renders clones.
	const selectFor = blockEditor => namespace =>
		( {
			'core/block-editor': blockEditor,
			'core/editor': {
				getEditedPostAttribute: attribute =>
					'blocks' === attribute ? [ { clientId: 'edited-loop', name: 'newspack-blocks/homepage-articles', innerBlocks: [] } ] : [],
			},
			[ STORE_NAMESPACE ]: { getPosts: () => realPosts, getError: () => undefined, isUIDisabled: () => false },
		} )[ namespace ];

	beforeEach( () => {
		selectFromPage.mockImplementation( namespace => ( 'core/block-editor' === namespace ? pageBlockEditor : undefined ) );
	} );

	it( 'shows real posts for a block in the page editor, even when its clientId is not in the edited post', () => {
		const props = postsBlockSelector( selectFor( pageBlockEditor ), { clientId: 'rendered-clone', attributes: { postsToShow: 2 } } );

		expect( props.isEditorBlock ).toBe( true );
		expect( props.latestPosts ).toBe( realPosts );
	} );

	it( 'shows sample posts in a block preview, which renders in a registry of its own', () => {
		const previewBlockEditor = { getBlocks: () => [] };
		const props = postsBlockSelector( selectFor( previewBlockEditor ), { clientId: 'preview-loop', attributes: { postsToShow: 3 } } );

		expect( props.isEditorBlock ).toBe( false );
		expect( props.latestPosts ).toHaveLength( 3 );
		expect( props.latestPosts[ 0 ].title.rendered ).toBe( 'Post Title' );
	} );
} );
