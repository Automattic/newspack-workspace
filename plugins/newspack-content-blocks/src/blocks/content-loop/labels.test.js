/**
 * Internal dependencies
 */
import { getCategoryLabel, getSponsorFlag, getTagLabels, hasLabelData } from './labels';

const sponsored = {
	newspack_post_sponsors: [ { flag: 'Paid Content' }, { flag: 'Other' } ],
	newspack_sponsors_show_categories: false,
	newspack_category_info: '<a href="https://example.test/category/alpha/">Alpha</a>',
	newspack_tag_labels: false,
};

describe( 'Content Loop v2 labels in the editor', () => {
	it( 'shows the first sponsor flag', () => {
		expect( getSponsorFlag( sponsored ) ).toBe( 'Paid Content' );
		expect( getSponsorFlag( { newspack_post_sponsors: false } ) ).toBe( '' );
	} );

	it( 'hides the category of a sponsored post unless the sponsor shows categories', () => {
		expect( getCategoryLabel( sponsored ) ).toBe( '' );
		expect( getCategoryLabel( { ...sponsored, newspack_sponsors_show_categories: true } ) ).toContain( '>Alpha</a>' );
		expect( getCategoryLabel( { ...sponsored, newspack_post_sponsors: false } ) ).toContain( '>Alpha</a>' );
	} );

	it( 'lists tag labels that have a flag', () => {
		expect( getTagLabels( { newspack_tag_labels: [ { flag: 'Opinion', link: 'https://example.test/tag/opinion/' }, { link: 'x' } ] } ) ).toEqual(
			[ { flag: 'Opinion', link: 'https://example.test/tag/opinion/' } ]
		);
		expect( getTagLabels( { newspack_tag_labels: false } ) ).toEqual( [] );
	} );

	it( 'knows when a post carries no label data, such as a preview post from core', () => {
		expect( hasLabelData( undefined ) ).toBe( false );
		expect( hasLabelData( { id: 1, title: {} } ) ).toBe( false );
		expect( hasLabelData( sponsored ) ).toBe( true );
	} );
} );
