/**
 * Internal dependencies
 */
import { isModifiedDate, hasCustomDate, getLabelParts, getUpdatedDatePosition, getUpdatedDatePreview } from './utils';

describe( 'isModifiedDate', () => {
	it( 'detects the modified date binding', () => {
		expect( isModifiedDate( { metadata: { bindings: { datetime: { source: 'core/post-data', args: { field: 'modified' } } } } } ) ).toBe( true );
	} );

	it( 'detects the legacy displayType attribute', () => {
		expect( isModifiedDate( { displayType: 'modified' } ) ).toBe( true );
	} );

	it( 'detects the modified date class', () => {
		expect( isModifiedDate( { className: 'is-style-foo wp-block-post-date__modified-date' } ) ).toBe( true );
	} );

	it( 'ignores publish dates', () => {
		expect( isModifiedDate( {} ) ).toBe( false );
		expect( isModifiedDate( { metadata: { bindings: { datetime: { source: 'core/post-data', args: { field: 'date' } } } } } ) ).toBe( false );
	} );
} );

describe( 'hasCustomDate', () => {
	it( 'detects a date set by hand', () => {
		expect( hasCustomDate( { datetime: '2026-06-01T10:00:00' } ) ).toBe( true );
	} );

	it( 'ignores dates bound to the post', () => {
		expect( hasCustomDate( {} ) ).toBe( false );
		expect(
			hasCustomDate( {
				datetime: '2026-06-01T10:00:00',
				metadata: { bindings: { datetime: { source: 'core/post-data', args: { field: 'date' } } } },
			} )
		).toBe( false );
	} );
} );

describe( 'getLabelParts', () => {
	it( 'splits text before the date', () => {
		expect( getLabelParts( 'Updated %s' ) ).toEqual( { before: 'Updated ', after: '' } );
	} );

	it( 'splits text after the date', () => {
		expect( getLabelParts( '%s aktualisiert' ) ).toEqual( { before: '', after: ' aktualisiert' } );
	} );
} );

describe( 'getUpdatedDatePosition', () => {
	it( 'reads the saved position', () => {
		expect( getUpdatedDatePosition( { newspackUpdatedDate: 'same-line' } ) ).toBe( 'same-line' );
		expect( getUpdatedDatePosition( { newspackUpdatedDate: 'next-line' } ) ).toBe( 'next-line' );
	} );

	it( 'hides the updated date when unset or unknown', () => {
		expect( getUpdatedDatePosition( {} ) ).toBe( 'hide' );
		expect( getUpdatedDatePosition( { newspackUpdatedDate: 'sideways' } ) ).toBe( 'hide' );
	} );
} );

describe( 'getUpdatedDatePreview', () => {
	it( 'puts the updated date after a separator on the same line', () => {
		expect( getUpdatedDatePreview( 'same-line', 'Updated %s', '·', 'December 22, 2026' ) ).toBe( ' · Updated December 22, 2026' );
	} );

	it( 'puts the updated date alone on the next line', () => {
		expect( getUpdatedDatePreview( 'next-line', 'Updated %s', '·', 'December 22, 2026' ) ).toBe( 'Updated December 22, 2026' );
	} );

	it( 'previews nothing when hidden', () => {
		expect( getUpdatedDatePreview( 'hide', 'Updated %s', '·', 'December 22, 2026' ) ).toBe( '' );
	} );
} );
