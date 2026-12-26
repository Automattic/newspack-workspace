/**
 * Internal dependencies
 */
import fields from '../../assets/updated-date-field';

describe( 'updated date field', () => {
	it.each( [
		[ 'newspack_show_updated_date', undefined, 'hidden' ],
		[ 'newspack_show_updated_date', false, 'hidden' ],
		[ 'newspack_show_updated_date', true, 'shown' ],
		[ 'newspack_hide_updated_date', undefined, 'shown' ],
		[ 'newspack_hide_updated_date', false, 'shown' ],
		[ 'newspack_hide_updated_date', true, 'hidden' ],
	] )( '%s reads meta %s as %s', ( id, flag, value ) => {
		expect( fields[ id ].getValue( { item: { meta: { [ id ]: flag } } } ) ).toBe( value );
	} );

	it.each( [
		[ 'newspack_show_updated_date', 'shown', true ],
		[ 'newspack_show_updated_date', 'hidden', false ],
		[ 'newspack_hide_updated_date', 'hidden', true ],
		[ 'newspack_hide_updated_date', 'shown', false ],
	] )( '%s writes %s as meta %s', ( id, value, flag ) => {
		expect( fields[ id ].setValue( { value } ) ).toEqual( { meta: { [ id ]: flag } } );
	} );
} );
