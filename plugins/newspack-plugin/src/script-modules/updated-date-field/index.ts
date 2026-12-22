/**
 * The JavaScript parts of the "Updated date" post summary field, loaded by the
 * editor as a script module. Everything else is declared by Post_Date
 * (includes/class-post-date.php), which registers one of these two ids
 * depending on the sitewide setting.
 */

type Item = { meta?: Record< string, unknown > };

const createField = ( metaKey: string, flaggedValue: string, defaultValue: string ) => ( {
	getValue: ( { item }: { item: Item } ) => ( item.meta?.[ metaKey ] ? flaggedValue : defaultValue ),
	setValue: ( { value }: { value: string } ) => ( { meta: { [ metaKey ]: value === flaggedValue } } ),
} );

export default {
	newspack_show_updated_date: createField( 'newspack_show_updated_date', 'shown', 'hidden' ),
	newspack_hide_updated_date: createField( 'newspack_hide_updated_date', 'hidden', 'shown' ),
};
