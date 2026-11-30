/**
 * Ambient globals for republication-tracker-tool's editor and front-end scripts.
 *
 * Global script file: no top-level imports, so the augmentations below apply
 * across the unit.
 */

/**
 * Creative Commons license data injected into the editor by
 * `Republication_Tracker_Tool_Republish_Button_Block::enqueue_editor_data()`
 * (`wp_add_inline_script`, see `includes/class-republish-button-block.php`).
 * `license` is null when no recognizable license is configured for the site.
 */
interface RepublicationTrackerToolEditor {
	license: { description: string; badge: string } | null;
}

/**
 * The clipboard helper served from `assets/clipboard-utils.js`, exposed as a
 * browser global (`window.ClipboardUtils`) and also referenced unqualified in
 * the modal view script. The first argument is an element or a selector string.
 */
interface ClipboardUtilsApi {
	copyFromElement: ( elementOrSelector: string | HTMLElement | null, button?: HTMLElement ) => Promise< boolean >;
	copyHandoutFromElement: ( elementOrSelector: string | HTMLElement | null, button?: HTMLElement ) => Promise< boolean >;
}

declare const ClipboardUtils: ClipboardUtilsApi;

interface Window {
	republicationTrackerToolEditor?: RepublicationTrackerToolEditor;
	ClipboardUtils?: ClipboardUtilsApi;
}

/**
 * Expando properties the modal view script stores on the modal element to track
 * its wiring and the button that opened it.
 */
interface HTMLElement {
	rttReady?: boolean;
	rttTrigger?: HTMLElement | null;
}
