/**
 * Unit-local window global for the admin screens, localized as `agentAccess`
 * by Agent_Access_Admin::enqueue_assets().
 *
 * This is a global script (no top-level imports/exports).
 */

interface AgentAccessConfig {
	ajax_url: string;
	create_nonce: string;
	revoke_nonce: string;
	/** Empty for users without manage_options. */
	admin_create_nonce: string;
	admin_revoke_nonce: string;
	admin_update_nonce: string;
	confirm_msg: string;
	confirm_admin_msg: string;
	creating_text: string;
	revoking_text: string;
	copied_text: string;
	copy_text: string;
	/** Presentation strings from Agent_Access_Admin::get_ui_text(), keyed by message ID. */
	ui_text?: Partial< Record< string, string > >;
}

declare const agentAccess: AgentAccessConfig;
