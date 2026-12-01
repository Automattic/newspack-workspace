/**
 * Localized by `Block_Theme\Editor_Notices::enqueue()`
 * (`wp_localize_script( ..., 'newspackBrandSiteEditorNotices', ... )`, see
 * `includes/block-theme/class-editor-notices.php`) in the Site Editor.
 *
 * Global script file: no top-level imports — an import would turn this file
 * into a module and strip the declaration below of its global scope.
 */
declare const newspackBrandSiteEditorNotices: {
	/**
	 * Notice per editable entity, keyed by `${ postType }:${ postId }`. The
	 * status values are the WordPress notice statuses `createNotice` accepts.
	 */
	notices: Record< string, { status: 'error' | 'info' | 'success' | 'warning'; text: string } >;
	backUrl: string;
	backLabel: string;
};
