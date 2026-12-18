<?php
/** Dedicated hosted-QA regression runner for the Newspack AI settings routes; not part of the distributable plugin. */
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

 echo 'PASS ' . $GLOBALS['aa_st_checks'] . " checks\n";
} finally {
 unset( $GLOBALS['_agent_access_pro_token_row'], $GLOBALS['wp_rest_application_password_uuid'], $_COOKIE[ LOGGED_IN_COOKIE ] );
 wp_set_current_user( 0 );
 update_option( 'agent_access_require_approval', $approval_before );
 require_once ABSPATH . 'wp-admin/includes/user.php';
 foreach ( $GLOBALS['aa_st_users'] as $id ) { wp_delete_user( $id ); }
}
