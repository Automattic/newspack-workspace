/**
 * JavaScript parts of the newsletter fields, registered in
 * Newspack_Newsletters_Editor::register_entity_fields() (WP 7.2+), keyed by field id.
 *
 * Visibility is a boolean in post meta, shown as the `public` / `private`
 * choice of the field's radio control.
 *
 * Hand-written ES module, not built by webpack.
 */
export default {
	is_public: {
		getValue: ( { item } ) => ( item.meta?.is_public ? 'public' : 'private' ),
		setValue: ( { value } ) => ( { meta: { is_public: 'public' === value } } ),
	},
};
