/**
 * Ambient declarations for the `post-date-editor` entry. Global-script form
 * (no top-level imports/exports) so the Window merge applies globally.
 */

interface Window {
	/** Data localized by Post_Date (includes/class-post-date.php). */
	newspackPostDate?: {
		/** The updated-date display mode: 'hide' or 'show'. */
		mode: string;
		/** Post types the per-post updated date setting applies to. */
		postTypes: string[];
		/** Minimum hours between publishing and the last edit before the sitewide setting shows the date. */
		threshold: string;
		/** '1' when something is hooked on newspack_updated_date_override, '' otherwise. */
		hasOverride: string;
	};
}
