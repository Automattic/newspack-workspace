/**
 * Attributes of a core/post-date block, limited to the members read when
 * detecting a modified-date block.
 */
export type PostDateAttributes = {
	metadata?: { bindings?: { datetime?: { args?: { field?: string } } } };
	displayType?: string;
	className?: string;
	datetime?: string;
	format?: string;
	newspackUpdatedDate?: UpdatedDatePosition;
};

/**
 * Where a published date block shows the post's updated date.
 */
export type UpdatedDatePosition = 'hide' | 'same-line' | 'next-line';

export const UPDATED_DATE_POSITIONS: UpdatedDatePosition[] = [ 'hide', 'same-line', 'next-line' ];

/**
 * The block's updated date position, falling back to hidden for a missing or
 * unknown value, as Post_Date::maybe_append_updated_date() does.
 *
 * @param attributes Block attributes.
 * @return Updated date position.
 */
export const getUpdatedDatePosition = ( attributes: PostDateAttributes = {} ): UpdatedDatePosition =>
	attributes.newspackUpdatedDate && UPDATED_DATE_POSITIONS.includes( attributes.newspackUpdatedDate ) ? attributes.newspackUpdatedDate : 'hide';

/**
 * Whether a core/post-date block shows the post's modified date.
 *
 * Mirrors the detection in Post_Date::filter_post_date_block() so the editor
 * labels the same blocks the front end does.
 *
 * @param attributes Block attributes.
 * @return True for a modified date block.
 */
export const isModifiedDate = ( attributes: PostDateAttributes = {} ): boolean =>
	'modified' === attributes.metadata?.bindings?.datetime?.args?.field ||
	'modified' === attributes.displayType ||
	( attributes.className || '' ).split( ' ' ).includes( 'wp-block-post-date__modified-date' );

/**
 * Whether a core/post-date block shows a date set by hand rather than one of
 * the post's own dates, as Post_Date::maybe_append_updated_date() checks.
 *
 * @param attributes Block attributes.
 * @return True for a block with its own date.
 */
export const hasCustomDate = ( attributes: PostDateAttributes = {} ): boolean => !! attributes.datetime && ! attributes.metadata?.bindings?.datetime;

/**
 * Split the "Updated %s" label into the text before and after the date, so
 * translations that put the date first still read correctly.
 *
 * @param label Translated label containing one %s.
 * @return Text around the date.
 */
export const getLabelParts = ( label: string ): { before: string; after: string } => {
	const [ before = '', after = '' ] = label.split( '%s' );
	return { before, after };
};

/**
 * The text a published date block previews after its date in the editor, to
 * match the updated date Post_Date::maybe_append_updated_date() renders.
 *
 * @param position  Updated date position.
 * @param label     Translated "Updated %s" label.
 * @param separator Translated separator for the same line.
 * @param dateText  Formatted updated date.
 * @return Preview text, or an empty string when the updated date is hidden.
 */
export const getUpdatedDatePreview = ( position: UpdatedDatePosition, label: string, separator: string, dateText: string ): string => {
	if ( position === 'hide' || ! label ) {
		return '';
	}
	const updated = label.replace( '%s', dateText );
	return position === 'same-line' ? ` ${ separator || '·' } ${ updated }` : updated;
};
