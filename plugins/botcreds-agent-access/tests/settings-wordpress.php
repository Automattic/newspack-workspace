<?php
/** Dedicated hosted-QA regression runner for the Newspack AI settings routes; not part of the distributable plugin. Needs WooCommerce active for the revenue checks. */
$GLOBALS['aa_st_checks'] = 0;
$GLOBALS['aa_st_users']  = array();
function st_check( $ok, $label ) {
 if ( ! $ok ) { throw new RuntimeException( 'FAIL: ' . $label ); }
 ++$GLOBALS['aa_st_checks'];
}
function st_user( $role ) {
 $id = wp_insert_user( array( 'user_login' => 'aa_st_qa_' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password( 32 ), 'role' => $role ) );
 if ( is_wp_error( $id ) ) { throw new RuntimeException( 'User fixture failed' ); }
 $GLOBALS['aa_st_users'][] = $id; return $id;
}
function st_actor( $id, $cookie = true ) {
 unset( $GLOBALS['_agent_access_pro_token_row'], $GLOBALS['wp_rest_application_password_uuid'] );
 unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
 wp_set_current_user( 0 ); wp_set_current_user( $id );
 if ( $cookie ) { $_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $id, time() + HOUR_IN_SECONDS, 'logged_in' ); }
}
function st_rest( $method, $route, $params = array() ) {
 $request = new WP_REST_Request( $method, '/agent-access/v1' . $route );
 foreach ( $params as $key => $value ) { $request->set_param( $key, $value ); }
 return rest_do_request( $request );
}
function st_connect( $api, $user_id, $pending ) {
 $created = $api->create_password( $user_id );
 if ( is_wp_error( $created ) ) { throw new RuntimeException( 'Connection fixture failed' ); }
 Agent_Access_Scope::save( $user_id, $created['uuid'], array( '__read_only__' ) );
 if ( $pending ) { Agent_Access_Approval_Queue::set_pending( $user_id, $created['uuid'] ); }
 return $created['uuid'];
}
$approval_before = get_option( 'agent_access_require_approval' );
try {
 rest_get_server();
 $api   = new Agent_Access_API();
 $admin = st_user( 'administrator' ); $agent = st_user( 'agent' ); $person = st_user( 'contributor' ); $editor = st_user( 'editor' );

 // Only a person signed in as an administrator gets through.
 st_actor( $admin );
 st_check( 200 === st_rest( 'GET', '/settings/rules' )->get_status(), 'cookie administrator reads rules' );
 st_actor( $admin, false );
 st_check( 200 !== st_rest( 'GET', '/settings/rules' )->get_status(), 'administrator without a cookie is refused' );
 st_actor( $admin ); $GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
 st_check( 200 !== st_rest( 'POST', '/settings/rules', array( 'require_approval' => false ) )->get_status(), 'application password on an administrator is refused' );
 st_actor( $admin ); $GLOBALS['_agent_access_pro_token_row'] = (object) array( 'scope' => '["*"]' );
 st_check( 200 !== st_rest( 'POST', '/settings/rules', array( 'require_approval' => false ) )->get_status(), 'scoped token on an administrator is refused' );
 Agent_Access_Site_Management::save( $agent, true );
 st_actor( $agent );
 st_check( 200 !== st_rest( 'POST', '/settings/rules', array( 'require_approval' => false ) )->get_status(), 'agent with site management is refused' );
 st_actor( $editor );
 st_check( 200 !== st_rest( 'GET', '/settings/connections' )->get_status(), 'editor is refused' );

 // Every role with a connection is listed, with the credential it holds.
 $first = st_connect( $api, $person, true );
 st_actor( $admin );
 $rows  = wp_list_pluck( st_rest( 'GET', '/settings/connections' )->get_data(), 'uuid', 'id' );
 st_check( isset( $rows[ (string) $person ] ) && $first === $rows[ (string) $person ], 'contributor connection is listed with its uuid' );

 // Approve and Remove act only on the connection the administrator saw.
 $api->revoke_password( $person );
 $second = st_connect( $api, $person, true );
 st_check( 409 === st_rest( 'POST', '/settings/connections/' . $person . '/approve', array( 'uuid' => $first ) )->get_status(), 'approve with a replaced connection is refused' );
 st_check( Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $person, $second ), 'the newer connection stays pending' );
 st_check( 409 === st_rest( 'DELETE', '/settings/connections/' . $person, array( 'uuid' => $first ) )->get_status(), 'remove with a replaced connection is refused' );
 st_check( null !== $api->get_existing_password( $person ), 'the newer connection is kept' );
 st_check( 200 === st_rest( 'POST', '/settings/connections/' . $person . '/approve', array( 'uuid' => $second ) )->get_status(), 'approve with the current connection works' );
 st_check( 409 === st_rest( 'POST', '/settings/connections/' . $person . '/approve', array( 'uuid' => $second ) )->get_status(), 'approving twice is refused' );

 // Remove takes what the connection was given.
 Agent_Access_Site_Management::save( $person, true );
 st_check( 200 === st_rest( 'DELETE', '/settings/connections/' . $person, array( 'uuid' => $second ) )->get_status(), 'remove with the current connection works' );
 st_check( null === $api->get_existing_password( $person ), 'the connection is gone' );
 st_check( '' === get_user_meta( $person, Agent_Access_Scope::META_PREFIX . $second, true ), 'its scope is gone' );
 st_check( ! Agent_Access_Site_Management::is_enabled( $person ), 'site management is gone' );
 st_check( 404 === st_rest( 'DELETE', '/settings/connections/' . $person, array( 'uuid' => $second ) )->get_status(), 'removing again is not found' );

 // Anyone who writes connects their own app, within what they may grant themselves.
 update_option( 'agent_access_require_approval', true );
 st_actor( $editor, false );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'look' ) )->get_status(), 'connecting without a cookie is refused' );
 st_actor( $editor ); $GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'look' ) )->get_status(), 'a connection cannot make another' );
 st_actor( $editor );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'revenue' ) )->get_status(), 'a person cannot give themselves revenue reads' );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'titles' ) )->get_status(), 'a person cannot give themselves search titles' );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'custom', 'types' => array( 'post' ), 'publishing' => 'allow' ) )->get_status(), 'a person cannot let their connection publish' );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'custom', 'everything' => true ) )->get_status(), 'a person cannot give their connection everything' );
 st_check( 400 === st_rest( 'POST', '/settings/me', array( 'job' => 'custom', 'types' => array( 'not_a_type' ) ) )->get_status(), 'unknown kinds of content are refused' );
 st_check( null === $api->get_existing_password( $editor ), 'refused attempts leave no connection' );
 $made = st_rest( 'POST', '/settings/me', array( 'job' => 'custom', 'types' => array( 'post' ), 'publishing' => 'pending' ) );
 st_check( 200 === $made->get_status(), 'a person connects with drafts sent for review' );
 $mine = $api->get_existing_password( $editor );
 st_check( false !== strpos( $made->get_data()['message'], '"password"' ) && 'no-store' === ( $made->get_headers()['Cache-Control'] ?? '' ), 'the message is handed over once and not cached' );
 st_check( array( 'post' ) === Agent_Access_Scope::get( $editor, $mine['uuid'] ) && 'strict' === Agent_Access_Content_Policy::get( $editor, $mine['uuid'] ), 'its scope and policy are what was chosen' );
 st_check( Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $editor, $mine['uuid'] ), 'it waits for approval' );
 $told = $made->get_data()['connection'];
 st_check( 'custom' === $told['job'] && 'pending' === $told['publishing'] && 'pending' === $told['status'] && $mine['uuid'] === $told['uuid'], 'the response describes the connection that was made' );
 st_check( 409 === st_rest( 'POST', '/settings/me', array( 'job' => 'look' ) )->get_status(), 'connecting twice is refused' );

 // An administrator changes what it can do, only on the connection they saw, keeping grants set elsewhere.
 Agent_Access_Scope::save( $editor, $mine['uuid'], array( 'post', Agent_Access_Authors::SCOPE ) );
 st_actor( $admin );
 st_check( 409 === st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => wp_generate_uuid4(), 'job' => 'look' ) )->get_status(), 'changing a replaced connection is refused' );
 $changed = st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'], 'job' => 'custom', 'types' => array( 'post', 'page' ), 'publishing' => 'allow' ) );
 st_check( 200 === $changed->get_status() && 'allow' === $changed->get_data()['connection']['publishing'], 'an administrator lets it publish' );
 st_check( in_array( Agent_Access_Authors::SCOPE, Agent_Access_Scope::get( $editor, $mine['uuid'] ), true ), 'author assignment set elsewhere is kept' );
 st_check( 200 === st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'], 'job' => 'revenue' ) )->get_status(), 'an administrator gives revenue reads' );
 st_check( 'revenue' === Agent_Access_Settings::get_job( Agent_Access_Scope::get( $editor, $mine['uuid'] ) ), 'it reads as a revenue job' );
 st_check( Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $editor, $mine['uuid'] ), 'changing it does not approve it' );
 st_actor( $editor );
 st_check( 403 === st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'], 'job' => 'look' ) )->get_status(), 'a person cannot change their own through the administrator route' );

 // A person removes their own, only the one they saw.
 st_check( 409 === st_rest( 'DELETE', '/settings/me', array( 'uuid' => wp_generate_uuid4() ) )->get_status(), 'removing a replaced connection of your own is refused' );
 st_check( 200 === st_rest( 'DELETE', '/settings/me', array( 'uuid' => $mine['uuid'] ) )->get_status(), 'a person removes their own' );
 st_check( null === $api->get_existing_password( $editor ) && '' === get_user_meta( $editor, Agent_Access_Scope::META_PREFIX . $mine['uuid'], true ), 'it and its scope are gone' );

 // Revenue and search titles go to someone else's connection, even from an administrator.
 st_actor( $admin );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'revenue' ) )->get_status(), 'an administrator cannot give their own connection revenue reads' );

 // Changing a job keeps what an administrator set on the profile screen.
 $kept = st_connect( $api, $person, false );
 Agent_Access_Scope::save( $person, $kept, array( 'attachment', 'page', 'post', 'st_plugin_off', Agent_Access_Authors::SCOPE ) );
 st_check( 'custom' === Agent_Access_Settings::get_job( Agent_Access_Scope::get( $person, $kept ) ), 'a build connection with more grants does not read as build' );
 $details = st_rest( 'GET', '/settings/connections/' . $person . '/details' )->get_data();
 st_check( true === $details['connection']['extra'], 'the drawer is told about grants it does not show' );
 $drops = $details['connection']['dropsExtra'];
 st_check( false === $drops['build'] && false === $drops['custom'] && true === $drops['revenue'] && true === $drops['look'] && true === $drops['titles'], 'the drawer is told only build and custom keep profile-screen grants' );
 // Serve the pre-save scope to every read, as a stale object cache does, so the response has to come from the save.
 $old = array(
  Agent_Access_Scope::META_PREFIX . $kept          => wp_json_encode( Agent_Access_Scope::get( $person, $kept ) ),
  Agent_Access_Content_Policy::META_PREFIX . $kept => Agent_Access_Content_Policy::get( $person, $kept ),
 );
 $stale = function ( $value, $user_id, $key ) use ( $person, $old ) {
  return $person === (int) $user_id && isset( $old[ $key ] ) ? array( $old[ $key ] ) : $value;
 };
 add_filter( 'get_user_metadata', $stale, 10, 3 );
 $told = st_rest( 'POST', '/settings/connections/' . $person . '/details', array( 'uuid' => $kept, 'job' => 'custom', 'types' => array( 'post' ), 'publishing' => 'pending' ) )->get_data()['connection'];
 remove_filter( 'get_user_metadata', $stale, 10 );
 st_check( 'custom' === $told['job'] && array( 'post' ) === $told['types'] && 'pending' === $told['publishing'], 'the save response describes what was saved, even over a stale read' );
 $scope = Agent_Access_Scope::get( $person, $kept );
 st_check( in_array( 'st_plugin_off', $scope, true ) && in_array( Agent_Access_Authors::SCOPE, $scope, true ) && ! in_array( 'page', $scope, true ), 'an inactive kind of content and author assignment are kept' );
 Agent_Access_Scope::save( $person, $kept, array( '__read_only__', Agent_Access_Woo_Read::GRANTS['customers'] ) );
 $drops = st_rest( 'GET', '/settings/connections/' . $person . '/details' )->get_data()['connection']['dropsExtra'];
 st_check( false === $drops['revenue'] && true === $drops['build'] && true === $drops['look'], 'the drawer is told a revenue save keeps customer reads and a build save drops them' );
 $saved = st_rest( 'POST', '/settings/connections/' . $person . '/details', array( 'uuid' => $kept, 'job' => 'revenue' ) )->get_status();
 st_check( 200 === $saved && in_array( Agent_Access_Woo_Read::GRANTS['customers'], Agent_Access_Scope::get( $person, $kept ), true ), 'customer reads are kept on a revenue save' );
 Agent_Access_Scope::save( $person, $kept, array( Agent_Access_Yoast_SEO::LEGACY_SCOPE ) );
 $saved = st_rest( 'POST', '/settings/connections/' . $person . '/details', array( 'uuid' => $kept, 'job' => 'titles' ) )->get_status();
 st_check( 200 === $saved && array( Agent_Access_Yoast_SEO::LEGACY_SCOPE ) === Agent_Access_Scope::get( $person, $kept ), 'the narrower search-title grant is not widened by a save' );

 // An Agent account is connected by an administrator on its profile, never from these screens.
 st_actor( $agent );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'job' => 'look' ) )->get_status(), 'an Agent account cannot connect itself' );

 // Your own profile no longer offers the old form, and its handler refuses; someone else's profile keeps the administrator's section.
 // These hooks are added only when the screens are built, so this part needs dist/.
 st_actor( $admin );
 st_check( false === apply_filters( 'agent_access_show_profile_section', true, get_userdata( $admin ) ), 'your own profile hides the section' );
 st_check( true === apply_filters( 'agent_access_show_profile_section', true, get_userdata( $person ) ), 'someone else\'s profile keeps it for an administrator' );
 st_actor( $editor );
 add_filter( 'wp_doing_ajax', '__return_true' );
 $die = function () {
  return function () {
   throw new RuntimeException( 'ajax ended' );
  };
 };
 add_filter( 'wp_die_ajax_handler', $die );
 $_POST = array( 'scope_full' => '1', 'content_policy' => 'open', 'nonce' => wp_create_nonce( 'agent_access_create' ) );
 $_REQUEST = $_POST;
 ob_start();
 try { do_action( 'wp_ajax_agent_access_create' ); } catch ( RuntimeException $e ) { unset( $e ); }
 $said = ob_get_clean();
 remove_filter( 'wp_die_ajax_handler', $die );
 remove_filter( 'wp_doing_ajax', '__return_true' );
 $_POST = array(); $_REQUEST = array();
 st_check( false !== strpos( $said, 'Connect your AI app from Newspack AI.' ) && null === $api->get_existing_password( $editor ), 'the old own-profile connect is refused' );

 echo 'PASS ' . $GLOBALS['aa_st_checks'] . " checks\n";
} finally {
 unset( $GLOBALS['_agent_access_pro_token_row'], $GLOBALS['wp_rest_application_password_uuid'], $_COOKIE[ LOGGED_IN_COOKIE ] );
 wp_set_current_user( 0 );
 update_option( 'agent_access_require_approval', $approval_before );
 require_once ABSPATH . 'wp-admin/includes/user.php';
 foreach ( $GLOBALS['aa_st_users'] as $id ) { wp_delete_user( $id ); }
}
