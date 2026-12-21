jest.mock( './preview-blocks', () => ( { getPreviewBlocks: jest.fn( () => [] ) } ) );

import { buildTemplateOptions } from './template-options';

const template = ( slug, title, content = '<!-- wp:post-content /-->', isCustom = true ) => ( {
	slug,
	is_custom: isCustom,
	title: { rendered: title },
	content: { raw: content },
} );

describe( 'buildTemplateOptions', () => {
	it( 'lists the default template first, then custom templates by title', () => {
		const options = buildTemplateOptions(
			[ template( 'single/wide-image', 'Single - Wide Image' ), template( 'single/large-image', 'Single - Large Image' ) ],
			[],
			template( 'single', 'Single Posts', undefined, false )
		);
		expect( options.map( option => option.id ) ).toEqual( [ '', 'single/large-image', 'single/wide-image' ] );
	} );

	it( 'includes custom templates made in the Site Editor that have no content yet', () => {
		const options = buildTemplateOptions(
			[ template( 'zz-custom-wide', 'ZZ Custom Wide', '' ), template( 'wp-custom-template-zz-saved', 'ZZ Saved' ) ],
			[],
			undefined
		);
		expect( options.map( option => option.id ) ).toEqual( [ 'zz-custom-wide', 'wp-custom-template-zz-saved' ] );
		expect( options[ 0 ].blocks ).toEqual( [] );
	} );

	it( 'leaves out templates that are not custom', () => {
		const options = buildTemplateOptions( [ template( 'single', 'Single Posts', undefined, false ) ], [], undefined );
		expect( options ).toEqual( [] );
	} );
} );
