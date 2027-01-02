/**
 * Ambient declarations for the saved stories scripts.
 *
 * Global script file: no top-level imports or exports.
 */

/** Data localized as `newspack_saved_stories` for the story button and the My Account page. */
interface NewspackSavedStoriesData {
	api_url: string;
	/** The story being read. Only on a story. */
	post_id?: string;
	/** '1' when the signed-in reader saved the story. Empty for everyone else, whose page may be cached. */
	is_saved?: string;
	button?: {
		save: string;
		saved: string;
		save_name: string;
		saved_name: string;
	};
	labels: {
		saved: string;
		removed: string;
		undo: string;
		save_failed: string;
		remove_failed: string;
		load_failed: string;
		signed_out: string;
		account_changed: string;
		sign_in_title: string;
		sign_in_text: string;
	};
}

/** Data localized as `newspack_saved_stories_editor` for the block editor. */
interface NewspackSavedStoriesEditorData {
	/** '1' in the Site Editor. */
	is_site_editor: string;
	/** The button's name, which is what it says. */
	label: string;
	description: string;
}

interface Window {
	newspack_saved_stories_editor?: NewspackSavedStoriesEditorData;
	newspack_saved_stories?: NewspackSavedStoriesData;
}
