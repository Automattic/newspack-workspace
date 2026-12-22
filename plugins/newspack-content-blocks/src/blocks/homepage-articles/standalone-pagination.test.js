window.newspack_content_blocks_data = { assets_path: '' };

const { canInsertPagination, liftPaginationAncestor, PAGINATION_BLOCK } = require( './standalone-pagination' );

const tree = {
	query: { name: 'core/query', parents: [] },
	group: { name: 'core/group', parents: [] },
	'group-in-query': { name: 'core/group', parents: [ 'query' ] },
};

const selectors = {
	getBlock: clientId => ( tree[ clientId ] ? { name: tree[ clientId ].name } : null ),
	getBlockParentsByBlockName: ( clientId, blockName ) =>
		( tree[ clientId ]?.parents || [] ).filter( parentId => tree[ parentId ].name === blockName ),
};

const pagination = { name: PAGINATION_BLOCK };

describe( 'liftPaginationAncestor', () => {
	it( 'drops the Query Loop ancestor of the Pagination block only', () => {
		expect( liftPaginationAncestor( { ancestor: [ 'core/query' ], title: 'Pagination' }, PAGINATION_BLOCK ) ).toEqual( {
			ancestor: undefined,
			title: 'Pagination',
		} );
		const numbers = { parent: [ PAGINATION_BLOCK ] };
		expect( liftPaginationAncestor( numbers, 'core/query-pagination-numbers' ) ).toBe( numbers );
		const title = { ancestor: [ 'core/query' ] };
		expect( liftPaginationAncestor( title, 'core/post-title' ) ).toBe( title );
	} );
} );

describe( 'canInsertPagination', () => {
	it( 'allows the Pagination block at the top level or in any block of a template', () => {
		expect( canInsertPagination( true, pagination, undefined, selectors, 'wp_template' ) ).toBe( true );
		expect( canInsertPagination( true, pagination, 'group', selectors, 'wp_template_part' ) ).toBe( true );
		expect( canInsertPagination( true, pagination, '', selectors, 'wp_block' ) ).toBe( true );
	} );

	it( 'keeps the Pagination block inside a Query Loop in posts, pages and widgets', () => {
		expect( canInsertPagination( true, pagination, undefined, selectors, 'post' ) ).toBe( false );
		expect( canInsertPagination( true, pagination, 'group', selectors, 'page' ) ).toBe( false );
		expect( canInsertPagination( true, pagination, undefined, selectors, null ) ).toBe( false );
		expect( canInsertPagination( true, pagination, 'query', selectors, 'post' ) ).toBe( true );
		expect( canInsertPagination( true, pagination, 'group-in-query', selectors, 'page' ) ).toBe( true );
	} );

	it( 'leaves other blocks and refused insertions alone', () => {
		expect( canInsertPagination( true, { name: 'core/paragraph' }, undefined, selectors, 'post' ) ).toBe( true );
		expect( canInsertPagination( false, pagination, undefined, selectors, 'wp_template' ) ).toBe( false );
	} );
} );
