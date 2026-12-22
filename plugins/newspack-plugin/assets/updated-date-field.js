/**
 * JavaScript parts of the "Updated date" field, registered in
 * Post_Date::register_updated_date_field() (WP 7.2+), keyed by field id.
 *
 * Each id is the post meta the field writes, shown as the `shown` / `hidden`
 * choice of its radio control. Which of the two is registered depends on the
 * sitewide setting.
 *
 * Hand-written ES module, not built by webpack.
 */
export default {
	newspack_show_updated_date: {
		getValue: ( { item } ) => ( item.meta?.newspack_show_updated_date ? 'shown' : 'hidden' ),
		setValue: ( { value } ) => ( { meta: { newspack_show_updated_date: 'shown' === value } } ),
	},
	newspack_hide_updated_date: {
		getValue: ( { item } ) => ( item.meta?.newspack_hide_updated_date ? 'hidden' : 'shown' ),
		setValue: ( { value } ) => ( { meta: { newspack_hide_updated_date: 'hidden' === value } } ),
	},
};
