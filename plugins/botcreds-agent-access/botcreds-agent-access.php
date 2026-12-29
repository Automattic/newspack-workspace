<?php
/**
 * Plugin Name: BotCreds Agent Access
 * Plugin URI:  https://botcreds.com/
 * Description: Scoped, per-agent application passwords for AI agents, MCP clients, and automation tools.
 * Version:     2.4.8
 * Author:      Joe Boydston
 * Author URI:  https://botcreds.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: botcreds-agent-access
 * Requires at least: 5.7
 * Requires PHP: 7.4
 *
 * @package BotCreds Agent Access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The release tooling rewrites every copy of the version string in this file, header included.
define( 'AGENT_ACCESS_VERSION', '2.4.8' );
define( 'AGENT_ACCESS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AGENT_ACCESS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'AGENT_ACCESS_APP_PASSWORD_NAME', 'BotCreds' );

require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-role.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-api.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-admin.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-tracker.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-mentions.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-activity-log.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-scope.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-yoast-seo.php';
Agent_Access_Yoast_SEO::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-authors.php';
Agent_Access_Authors::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-site-management.php';
Agent_Access_Site_Management::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-user-directory.php';
Agent_Access_User_Directory::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-woo-read.php';
Agent_Access_Woo_Read::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-shared-patterns.php';
Agent_Access_Shared_Patterns::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-rate-limiter.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-approval-queue.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-rollback.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-content-policy.php';
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-connection.php';
Agent_Access_Connection::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-custom-css.php';
Agent_Access_Custom_CSS::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-block-preview.php';
Agent_Access_Block_Preview::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-save-guard.php';
Agent_Access_Save_Guard::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-html-text.php';
Agent_Access_HTML_Text::init();
require_once AGENT_ACCESS_PLUGIN_DIR . 'includes/class-agent-access-credential-guard.php';
Agent_Access_Credential_Guard::init();

/**
 * Initialize the plugin.
 */
function agent_access_init() {
	$api          = new Agent_Access_API();
	$admin        = new Agent_Access_Admin( $api );
	$tracker      = new Agent_Access_Tracker();
	$mentions     = new Agent_Access_Mentions();
	$activity_log = new Agent_Access_Activity_Log();
	$admin->init();
	$tracker->init();
	$mentions->init();
	$activity_log->init();

	Agent_Access_Scope::init();
	Agent_Access_Rate_Limiter::init();
	Agent_Access_Approval_Queue::init();
	Agent_Access_Rollback::init();
	Agent_Access_Content_Policy::init();
}
add_action( 'plugins_loaded', 'agent_access_init' );

/**
 * Create or upgrade the plugin's tables.
 *
 * Runs on activation and again on the first load after an update, because
 * WordPress does not fire the activation hook when a plugin updates.
 */
function agent_access_install_tables() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-agent-access-activity-log.php';
	Agent_Access_Activity_Log::install_table();

	require_once plugin_dir_path( __FILE__ ) . 'includes/class-agent-access-rollback.php';
	Agent_Access_Rollback::install_table();

	update_option( 'agent_access_db_version', AGENT_ACCESS_VERSION );
}

/**
 * Install the plugin's tables when the stored version differs from the code.
 */
function agent_access_maybe_install_tables() {
	if ( AGENT_ACCESS_VERSION !== get_option( 'agent_access_db_version' ) ) {
		agent_access_install_tables();
	}
}
add_action( 'plugins_loaded', 'agent_access_maybe_install_tables' );

/**
 * Create the tables and register the Agent role on activation.
 */
function agent_access_activate() {
	agent_access_install_tables();

	require_once plugin_dir_path( __FILE__ ) . 'includes/class-agent-access-role.php';
	Agent_Access_Role::register();
}
register_activation_hook( __FILE__, 'agent_access_activate' );

// Deactivation intentionally preserves all data and the Agent role so that
// upgrades and reactivations restore cleanly. Role removal only happens on
// full uninstall (uninstall.php).
register_deactivation_hook( __FILE__, '__return_null' );

/**
 * Defensive role re-registration on every load.
 *
 * Handles edge cases where the role was dropped without going through the
 * deactivation hook (e.g. manual DB reset, site migration). add_role() is a
 * no-op when the role already exists, so this costs effectively nothing.
 */
function agent_access_register_role() {
	Agent_Access_Role::register();
}
add_action( 'plugins_loaded', 'agent_access_register_role' );
