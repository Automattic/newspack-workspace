/* global newspack_email_editor_data */

/**
 * Which rendering engine the newsletter will be sent through.
 *
 * The editor's unsupported-feature warnings were written against the MJML
 * renderer, where an `mj-section` could not sit inside another one. The
 * WooCommerce email-editor engine renders a nested arrangement as tables
 * inside a table, so the warnings that exist only for that MJML limit have to
 * stand down wherever it is active, or an author flattens a layout that would
 * have rendered.
 */

/**
 * Whether the WooCommerce email-editor engine renders this site's newsletters.
 *
 * @return {boolean} True when the engine is active for this site.
 */
export const isWooRendererActive = (): boolean =>
	Boolean( typeof newspack_email_editor_data !== 'undefined' && newspack_email_editor_data?.use_woo_renderer );
