/**
 * Front-end globals for the admin-bar distribution modal.
 *
 * Global script file: no top-level imports, so the `Window` augmentation below
 * applies across the unit.
 */

/**
 * Localized by `Admin_Bar::enqueue_scripts()`
 * (`wp_localize_script( ..., 'newspack_network_admin_bar', ... )`, see
 * `includes/content-distribution/class-admin-bar.php`).
 */
interface NewspackNetworkAdminBarConfig {
	restUrl: string;
	nonce: string;
	defaultStatus: string;
}

/**
 * The newspack-ui snackbar API (`window.newspackUI`), provided by newspack-plugin
 * when present. Only the notice members this unit calls are declared.
 */
interface NewspackUINotices {
	createNotice: ( message: string, type: string ) => HTMLElement;
	closeNotice: ( notice: HTMLElement ) => void;
}

interface NewspackUI {
	notices?: NewspackUINotices;
}

interface Window {
	newspack_network_admin_bar?: NewspackNetworkAdminBarConfig;
	newspackUI?: NewspackUI;
}
