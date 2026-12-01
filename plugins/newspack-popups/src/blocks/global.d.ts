/**
 * Unit-local window global for the Custom Placement and Single Prompt block
 * editor scripts (`src/blocks`), localized by
 * `Newspack_Popups::enqueue_block_assets()`.
 *
 * This is a global script (no top-level imports/exports); inline `import()`
 * types only.
 */

/** Localized data for the Campaigns blocks (`newspack-popups-blocks`). */
interface NewspackPopupsBlocksData {
	/** Custom placement slug to label. */
	custom_placements: Record< string, string >;
	/** REST route for fetching inline/manual prompts. */
	endpoint: string;
	/** The Campaigns/prompt custom post type slug. */
	post_type: string;
	/** Whether the current post being edited is itself a prompt. */
	is_prompt: boolean;
	/** Whether the Contextual Prompt feature is enabled (localized as `'1'`/`''`). */
	contextual_prompts_enabled?: boolean | string;
	/** The Contextual Prompt synced-pattern post id (as a string or number). */
	contextual_prompts_pattern_id?: number | string;
	/** The edited content's post-type label, lowercased for sentence use. */
	post_type_label?: string;
	/** The edited content's post-type label in heading case. */
	post_type_heading?: string;
}

/**
 * Localized data for the Contextual Prompt block editor and document-settings
 * panel (`window.newspackPopupsContextualPrompt`). Separate entries localize
 * separate copies, so either may be the one present on a given screen.
 */
interface NewspackPopupsContextualPrompt {
	patternId?: number | string;
	/** Whether an administrator has opted the site into AI copy generation. */
	enabled?: boolean;
	postTypeLabel?: string;
	postTypeHeading?: string;
	/** The server-computed copy condition: `'generic_control'`, `'override'`, or absent. */
	condition?: string;
	controlSettingsUrl?: string;
	[ key: string ]: unknown;
}

interface Window {
	newspack_popups_blocks_data?: NewspackPopupsBlocksData;
	newspackPopupsContextualPrompt?: NewspackPopupsContextualPrompt;
}
