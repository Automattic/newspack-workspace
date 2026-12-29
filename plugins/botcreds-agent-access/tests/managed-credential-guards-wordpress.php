<?php
/**
 * Run on disposable QA via wp eval-file. A full-scope managed credential on the
 * Standard policy cannot change what readers see or escape its own limits.
 * Every request goes through the REST server, so a guard that stops firing fails
 * here even when the class still loads.
 */
require __DIR__ . '/helper-scoped-credential.php';
$GLOBALS['aa_guard_checks'] = 0;
function aa_guard_check( $ok, $label ) { if ( ! $ok ) { throw new RuntimeException( $label ); } ++$GLOBALS['aa_guard_checks']; }
function aa_guard_code( $response ) { $data = $response->get_data(); return is_array( $data ) && isset( $data['code'] ) ? $data['code'] : $response->get_status(); }
function aa_guard_request( $method, $route, array $params = array() ) { $request = new WP_REST_Request( $method, $route ); foreach ( $params as $key => $value ) { $request->set_param( $key, $value ); } return rest_do_request( $request ); }

// A REST-enabled type with no public pages of its own, like a Campaigns prompt.
register_post_type( 'aa_guard_prompt', array( 'public' => false, 'show_in_rest' => true, 'supports' => array( 'title', 'editor' ) ) );
Agent_Access_Content_Policy::register_cpt_hooks();

$uid   = wp_insert_user( array( 'user_login' => 'aa_guard_regression', 'user_pass' => wp_generate_password( 40 ), 'role' => 'editor' ) );
$posts = array();
try {
	$post = function ( $status, $type = 'post', $extra = array() ) use ( $uid, &$posts ) {
		$id = wp_insert_post( array_merge( array( 'post_type' => $type, 'post_status' => $status, 'post_author' => $uid, 'post_title' => "aa guard $status", 'post_content' => 'original' ), $extra ) );
		$posts[] = $id;
		return $id;
	};
	$live      = $post( 'publish' );
	$draft     = $post( 'draft' );
	$scheduled = $post( 'future', 'post', array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) ) );
	$prompt    = $post( 'publish', 'aa_guard_prompt' );

	aa_use_scope( $uid, array( '*' ) );
	$uuid = $GLOBALS['wp_rest_application_password_uuid'];
	Agent_Access_Content_Policy::save( $uid, $uuid, 'standard' );

	// Content policy: live and scheduled posts are locked, drafts stay editable.
	aa_guard_check( 'agent_live_post_locked' === aa_guard_code( aa_guard_request( 'POST', "/wp/v2/posts/$live", array( 'content' => 'changed' ) ) ), 'live post edit refused' );
	aa_guard_check( 'agent_live_post_locked' === aa_guard_code( aa_guard_request( 'DELETE', "/wp/v2/posts/$live" ) ), 'live post trash refused' );
	aa_guard_check( 'agent_live_post_locked' === aa_guard_code( aa_guard_request( 'POST', "/wp/v2/aa_guard_prompt/$prompt", array( 'content' => 'changed' ) ) ), 'published prompt edit refused' );
	aa_guard_check( 'agent_schedule_locked' === aa_guard_code( aa_guard_request( 'POST', "/wp/v2/posts/$scheduled", array( 'content' => 'changed' ) ) ), 'scheduled post edit refused' );
	aa_guard_check( 'agent_schedule_locked' === aa_guard_code( aa_guard_request( 'DELETE', "/wp/v2/posts/$scheduled" ) ), 'scheduled post trash refused' );
	foreach ( array( $live, $prompt, $scheduled ) as $id ) {
		aa_guard_check( 'original' === get_post( $id )->post_content, "content of $id unchanged" );
	}
	aa_guard_check( 200 === aa_guard_request( 'POST', "/wp/v2/posts/$draft", array( 'content' => 'agent draft' ) )->get_status(), 'draft stays editable' );
	aa_guard_check( 'draft' === get_post_status( $draft ), 'draft not published' );

	// Rollback captures a POST update, the way most clients send one.
	global $wpdb;
	$snapshots = $wpdb->prefix . Agent_Access_Rollback::TABLE_SUFFIX;
	$before    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$snapshots` WHERE post_id = %d", $draft ) ); // phpcs:ignore
	aa_guard_request( 'POST', "/wp/v2/posts/$draft", array( 'content' => 'agent draft again' ) );
	aa_guard_check( $before + 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$snapshots` WHERE post_id = %d", $draft ) ), 'POST update snapshotted' ); // phpcs:ignore

	// Open policy lifts the content lock.
	Agent_Access_Content_Policy::save( $uid, $uuid, 'open' );
	aa_guard_check( 200 === aa_guard_request( 'POST', "/wp/v2/posts/$live", array( 'content' => 'open edit' ) )->get_status(), 'open policy may edit live posts' );
	Agent_Access_Content_Policy::save( $uid, $uuid, 'standard' );

	// Credential guard: applies to full scope too.
	aa_guard_check( 'agent_credential_protected' === aa_guard_code( aa_guard_request( 'POST', "/wp/v2/users/$uid/application-passwords", array( 'name' => 'second' ) ) ), 'cannot mint application passwords' );
	aa_guard_check( 'agent_credential_protected' === aa_guard_code( aa_guard_request( 'POST', "/wp/v2/users/$uid", array( 'roles' => array( 'administrator' ) ) ) ), 'cannot change its role' );
	aa_guard_check( 'agent_credential_protected' === aa_guard_code( aa_guard_request( 'POST', "/wp/v2/users/$uid", array( 'email' => 'aa-guard@example.com' ) ) ), 'cannot change its email' );
	aa_guard_check( 'agent_credential_protected' === aa_guard_code( aa_guard_request( 'POST', '/wp/v2/plugins', array( 'slug' => 'hello-dolly' ) ) ), 'cannot install a plugin' );
	aa_guard_check( 'agent_credential_protected' === aa_guard_code( aa_guard_request( 'POST', '/wp/v2/Plugins/akismet/akismet', array( 'status' => 'active' ) ) ), 'cannot activate another plugin, any case' );
	$self = strtolower( preg_replace( '/\.php$/', '', plugin_basename( AGENT_ACCESS_PLUGIN_DIR . 'botcreds-agent-access.php' ) ) );
	aa_guard_check( 'agent_credential_protected' === aa_guard_code( aa_guard_request( 'POST', "/wp/v2/plugins/$self", array( 'status' => 'inactive' ) ) ), 'cannot deactivate Agent Access' );
	aa_guard_check( 200 === aa_guard_request( 'GET', "/wp/v2/users/$uid" )->get_status(), 'reads are not guarded' );
	// Code-running capabilities are gone for the credential, so other plugin and theme endpoints refuse too.
	$user = wp_get_current_user();
	$user->add_cap( 'install_plugins' );
	$user->add_cap( 'switch_themes' );
	aa_guard_check( ! current_user_can( 'install_plugins' ), 'credential holds no plugin capability' );
	aa_guard_check( in_array( 'do_not_allow', map_meta_cap( 'activate_plugin', $uid, 'akismet/akismet.php' ), true ), 'refusal also binds multisite super admins' );
	aa_guard_check( ! current_user_can( 'switch_themes' ) && ! current_user_can( 'edit_files' ), 'theme and file capabilities refused too' );
	unset( $GLOBALS['wp_rest_application_password_uuid'] );
	aa_guard_check( current_user_can( 'install_plugins' ), 'the same user keeps it outside the credential' );
	$GLOBALS['wp_rest_application_password_uuid'] = $uuid;
	$user->remove_cap( 'install_plugins' );
	$user->remove_cap( 'switch_themes' );

	// A full-scope credential cannot use the SEO endpoint to change live posts.
	if ( Agent_Access_Yoast_SEO::available() ) {
		aa_guard_check( 'agent_live_post_locked' === aa_guard_code( aa_guard_request( 'POST', "/agent-access/v1/yoast-seo/$live", array( 'title' => 'changed' ) ) ), 'SEO fields of live post locked' );
	} else {
		echo "skip SEO endpoint: Yoast SEO is not active\n";
	}

	// Author assignment follows the same lock, when Co-Authors Plus is there to test it.
	if ( Agent_Access_Authors::available() ) {
		aa_use_scope( $uid, array( '*', Agent_Access_Authors::SCOPE ) );
		Agent_Access_Content_Policy::save( $uid, $uuid, 'standard' );
		aa_guard_check( 'agent_live_post_locked' === aa_guard_code( aa_guard_request( 'POST', "/agent-access/v1/authors/$live", array( 'authors' => array( 'aa_guard_regression' ) ) ) ), 'byline of live post locked' );
	} else {
		echo "skip author assignment: Co-Authors Plus is not active\n";
	}

	// Tables are installed on the first load after an update, not only on activation.
	delete_option( 'agent_access_db_version' );
	agent_access_maybe_install_tables();
	aa_guard_check( AGENT_ACCESS_VERSION === get_option( 'agent_access_db_version' ), 'tables installed after update' );

	// XML-RPC never accepts a managed credential.
	if ( ! defined( 'XMLRPC_REQUEST' ) ) { define( 'XMLRPC_REQUEST', true ); }
	$error = new WP_Error();
	$item  = WP_Application_Passwords::get_user_application_password( $uid, $uuid );
	Agent_Access_Credential_Guard::reject_xmlrpc( $error, get_userdata( $uid ), $item );
	aa_guard_check( $error->has_errors(), 'managed credential refused over XML-RPC' );

	echo 'PASS ' . $GLOBALS['aa_guard_checks'] . " managed-credential guard assertions\n";
} finally {
	unset( $GLOBALS['wp_rest_application_password_uuid'] );
	foreach ( $posts as $id ) { wp_delete_post( $id, true ); }
	WP_Application_Passwords::delete_all_application_passwords( $uid );
	wp_set_current_user( 0 ); require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $uid );
}
