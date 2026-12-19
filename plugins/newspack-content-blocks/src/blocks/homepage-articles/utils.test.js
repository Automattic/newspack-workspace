window.newspack_content_blocks_data = { assets_path: '' };

const { queryCriteriaFromAttributes, getContextualPreviewQuery, getContextualEditorSupport } = require( './utils' );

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
