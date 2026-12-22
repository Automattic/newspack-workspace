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
/** Call an admin-ajax action and return what it printed. */
function st_ajax( $action, $post ) {
 $die = function () { return function () { throw new RuntimeException( 'ajax ended' ); }; };
 add_filter( 'wp_doing_ajax', '__return_true' ); add_filter( 'wp_die_ajax_handler', $die );
 $_POST = $post; $_REQUEST = $post;
 ob_start();
 try { do_action( 'wp_ajax_' . $action ); } catch ( RuntimeException $e ) { unset( $e ); }
 $said = ob_get_clean();
 remove_filter( 'wp_die_ajax_handler', $die ); remove_filter( 'wp_doing_ajax', '__return_true' );
 $_POST = array(); $_REQUEST = array();
 return $said;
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
 $rows  = wp_list_pluck( st_rest( 'GET', '/settings/connections' )->get_data(), 'id', 'user' );
 st_check( isset( $rows[ (string) $person ] ) && $first === $rows[ (string) $person ], 'contributor connection is listed with its uuid' );

 // Approve and Remove act only on the connection the administrator saw.
 $api->revoke_password( $person );
 $second = st_connect( $api, $person, true );
 st_check( 404 === st_rest( 'POST', '/settings/connections/' . $person . '/approve', array( 'uuid' => $first ) )->get_status(), 'approve with a replaced connection is refused' );
 st_check( Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $person, $second ), 'the newer connection stays pending' );
 st_check( 404 === st_rest( 'DELETE', '/settings/connections/' . $person, array( 'uuid' => $first ) )->get_status(), 'remove with a replaced connection is refused' );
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

 // Search titles need Yoast SEO, so without it nobody is offered them.
 if ( ! Agent_Access_Yoast_SEO::available() ) {
  st_actor( $admin );
  $options = st_rest( 'GET', '/settings/me' )->get_data()['options'];
  st_check( ! in_array( 'titles', $options['jobs'], true ), 'search titles are not offered without Yoast SEO' );
  st_check( 400 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'titles' ) )->get_status(), 'search titles are refused without Yoast SEO' );
  define( 'WPSEO_VERSION', 'test' );
  if ( ! class_exists( 'WPSEO_Meta' ) ) { class_alias( 'stdClass', 'WPSEO_Meta' ); }
 }

 // A password that can't sign in is never handed over.
 st_actor( $admin ); add_filter( 'wp_is_application_passwords_available_for_user', '__return_false' );
 st_check( 400 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'look' ) )->get_status() && array() === $api->get_passwords( $admin ), 'connecting is refused where application passwords are off' );
 remove_filter( 'wp_is_application_passwords_available_for_user', '__return_false' );
 // Nor is one whose limits weren't saved, since a connection without any counts as having full access.
 $lose_scope = function ( $check, $id, $key ) { return 0 === strpos( $key, Agent_Access_Scope::META_PREFIX ) ? false : $check; };
 add_filter( 'update_user_metadata', $lose_scope, 10, 3 );
 st_check( 500 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'look' ) )->get_status() && array() === $api->get_passwords( $admin ), 'a connection whose job could not be saved is taken back' );
 remove_filter( 'update_user_metadata', $lose_scope, 10 );

 // Anyone who writes connects their own app, within what they may grant themselves.
 update_option( 'agent_access_require_approval', true );
 st_actor( $editor, false );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'look' ) )->get_status(), 'connecting without a cookie is refused' );
 st_actor( $editor ); $GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'look' ) )->get_status(), 'a connection cannot make another' );
 st_actor( $editor );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'custom', 'types' => array( 'post' ), 'publishing' => 'allow' ) )->get_status(), 'a person cannot let their connection publish' );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'custom', 'everything' => true ) )->get_status(), 'a person cannot give their connection everything' );
 st_check( 400 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'custom', 'types' => array( 'not_a_type' ) ) )->get_status(), 'unknown kinds of content are refused' );
 st_check( null === $api->get_existing_password( $editor ), 'refused attempts leave no connection' );
 $made = st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'custom', 'types' => array( 'post' ), 'publishing' => 'pending' ) );
 st_check( 200 === $made->get_status(), 'a person connects with drafts sent for review' );
 $mine = $api->get_existing_password( $editor );
 st_check( false !== strpos( $made->get_data()['message'], '"password"' ) && 'no-store' === ( $made->get_headers()['Cache-Control'] ?? '' ), 'the message is handed over once and not cached' );
 st_check( array( 'post' ) === Agent_Access_Scope::get( $editor, $mine['uuid'] ) && 'strict' === Agent_Access_Content_Policy::get( $editor, $mine['uuid'] ), 'its scope and policy are what was chosen' );
 st_check( Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $editor, $mine['uuid'] ), 'it waits for approval' );
 $told = $made->get_data()['connection'];
 st_check( 'custom' === $told['job'] && 'pending' === $told['publishing'] && 'pending' === $told['status'] && $mine['uuid'] === $told['id'] && 'claude' === $told['app'], 'the response describes the connection that was made' );
 st_check( 409 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'look' ) )->get_status(), 'connecting the same app twice is refused' );
 $second_app = st_rest( 'POST', '/settings/me', array( 'app' => 'chatgpt', 'job' => 'look' ) );
 st_check( 200 === $second_app->get_status(), 'a second app gets its own connection' );
 $chatgpt = $second_app->get_data()['connection']['id'];
 st_check( $chatgpt !== $mine['uuid'] && array( 'claude', 'chatgpt' ) === array_column( st_rest( 'GET', '/settings/me' )->get_data()['connections'], 'app' ), 'both are listed, each for its app' );
 st_check( false === st_rest( 'GET', '/settings/me' )->get_data()['others'], 'an editor is not told whether anyone else has a connection' );
 st_actor( $admin ); st_check( true === st_rest( 'GET', '/settings/me' )->get_data()['others'], 'an administrator is told someone else has one' ); st_actor( $editor );
 st_check( array( 'post' ) === Agent_Access_Scope::get( $editor, $mine['uuid'] ) && array( '__read_only__' ) === Agent_Access_Scope::get( $editor, $chatgpt ), 'each keeps its own job' );
 st_check( 'active' === $second_app->get_data()['connection']['status'] && Agent_Access_Approval_Queue::STATUS_PENDING !== Agent_Access_Approval_Queue::get_status( $editor, $chatgpt ), 'one that only reads needs no approval' );
 st_check( 400 === st_rest( 'POST', '/settings/me', array( 'app' => 'other', 'job' => 'look' ) )->get_status(), 'an unknown app is refused' );
 st_actor( $admin );
 Agent_Access_Approval_Queue::set_pending( $editor, $chatgpt );
 $status = function () use ( $editor, $chatgpt ) { return st_rest( 'GET', '/settings/connections/' . $editor . '/details', array( 'uuid' => $chatgpt ) )->get_data()['connection']['status']; };
 st_check( 'active' === $status(), 'one that only reads never shows as waiting' );
 st_check( 400 === st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $chatgpt, 'types' => array( 'post' ) ) )->get_status() && array( '__read_only__' ) === Agent_Access_Scope::get( $editor, $chatgpt ), 'a job without settings cannot be changed' );
 Agent_Access_Scope::save( $editor, $chatgpt, array( 'post' ) );
 st_check( 'pending' === $status(), 'it waits again once the profile screen lets it write' );
 st_check( 200 === st_rest( 'POST', '/settings/connections/' . $editor . '/approve', array( 'uuid' => $chatgpt ) )->get_status() && Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $editor, $mine['uuid'] ), 'approving one leaves the other waiting' );
 st_actor( $editor );
 st_check( 200 === st_rest( 'DELETE', '/settings/me', array( 'uuid' => $chatgpt ) )->get_status() && null !== $api->get_password( $editor, $mine['uuid'] ) && '' === Agent_Access_API::get_app( $editor, $chatgpt ), 'removing one leaves the other' );

 // An administrator changes what it can do, only on the connection they saw, keeping grants set elsewhere.
 Agent_Access_Scope::save( $editor, $mine['uuid'], array( 'post', Agent_Access_Authors::SCOPE ) );
 st_actor( $admin );
 st_check( 404 === st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => wp_generate_uuid4(), 'job' => 'look' ) )->get_status(), 'changing a replaced connection is refused' );
 $changed = st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'], 'job' => 'custom', 'types' => array( 'post', 'page' ), 'publishing' => 'allow' ) );
 st_check( 200 === $changed->get_status() && 'allow' === $changed->get_data()['connection']['publishing'], 'an administrator lets it publish' );
 st_check( in_array( Agent_Access_Authors::SCOPE, Agent_Access_Scope::get( $editor, $mine['uuid'] ), true ), 'author assignment set elsewhere is kept' );
 st_check( Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $editor, $mine['uuid'] ), 'changing it does not approve it' );
 $same = st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'], 'job' => 'revenue', 'types' => array( 'post' ) ) );
 st_check( 'custom' === $same->get_data()['connection']['job'] && ! in_array( '__read_only__', Agent_Access_Scope::get( $editor, $mine['uuid'] ), true ), 'saving never changes the job' );
 st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'], 'types' => array( 'post', 'page', 'attachment' ) ) );
 Agent_Access_Scope::save( $editor, $mine['uuid'], array( 'attachment', 'page', 'post' ) );
 st_check( 'custom' === st_rest( 'GET', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'] ) )->get_data()['connection']['job'], 'a custom job limited to what build writes stays custom, so its settings can still be changed' );
 st_actor( $editor );
 st_check( 403 === st_rest( 'POST', '/settings/connections/' . $editor . '/details', array( 'uuid' => $mine['uuid'], 'job' => 'look' ) )->get_status(), 'a person cannot change their own through the administrator route' );

 // A person removes their own, only the one they saw.
 st_check( 404 === st_rest( 'DELETE', '/settings/me', array( 'uuid' => wp_generate_uuid4() ) )->get_status(), 'removing a replaced connection of your own is refused' );
 st_check( 200 === st_rest( 'DELETE', '/settings/me', array( 'uuid' => $mine['uuid'] ) )->get_status(), 'a person removes their own' );
 st_check( null === $api->get_existing_password( $editor ) && '' === get_user_meta( $editor, Agent_Access_Scope::META_PREFIX . $mine['uuid'], true ), 'it and its scope are gone' );

 // Anyone can ask for revenue and search titles, but an administrator decides, even on a site that doesn't require approval.
 st_actor( $editor ); foreach ( $api->get_passwords( $editor ) as $item ) { st_rest( 'DELETE', '/settings/me', array( 'uuid' => $item['uuid'] ) ); }
 $options = st_rest( 'GET', '/settings/me' )->get_data()['options'];
 st_check( array( 'look', 'revenue', 'build', 'titles', 'custom' ) === $options['jobs'] && array( 'revenue', 'titles' ) === $options['reviewed'], 'a person is told which jobs an administrator has to approve' );
 Agent_Access_Approval_Queue::set_required( false );
 $asked = array( 'revenue' => st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'revenue' ) )->get_data()['connection'], 'titles' => st_rest( 'POST', '/settings/me', array( 'app' => 'chatgpt', 'job' => 'titles' ) )->get_data()['connection'] );
 foreach ( $asked as $job => $told ) {
  st_check( $job === $told['job'] && 'pending' === $told['status'] && 'pending' === Agent_Access_Approval_Queue::get_status( $editor, $told['id'] ), $job . ' waits for an administrator when the site does not require approval' );
  st_check( 403 === st_rest( 'POST', '/settings/connections/' . $editor . '/approve', array( 'uuid' => $told['id'] ) )->get_status(), 'the person who asked for ' . $job . ' cannot approve it' );
 }
 st_rest( 'DELETE', '/settings/me', array( 'uuid' => $asked['titles']['id'] ) );
 st_check( 'active' === st_rest( 'POST', '/settings/me', array( 'app' => 'chatgpt', 'job' => 'build' ) )->get_data()['connection']['status'], 'other jobs start at once there' );
 $no_users = function ( $caps ) { unset( $caps['promote_users'] ); return $caps; };
 st_actor( $admin ); add_filter( 'user_has_cap', $no_users );
 st_check( 403 === st_rest( 'POST', '/settings/connections/' . $editor . '/approve', array( 'uuid' => $asked['revenue']['id'] ) )->get_status(), 'nor can an administrator who cannot manage users' );
 $classic = array( 'user_id' => $editor, 'uuid' => $asked['revenue']['id'], 'nonce' => wp_create_nonce( 'agent_access_approve_' . $asked['revenue']['id'] ) );
 $refusal = json_decode( st_ajax( 'agent_access_approve', $classic ), true );
 st_check( false === ( $refusal['success'] ?? null ) && 'pending' === Agent_Access_Approval_Queue::get_status( $editor, $asked['revenue']['id'] ), 'nor through the classic screen' );
 remove_filter( 'user_has_cap', $no_users );
 st_check( 200 === st_rest( 'POST', '/settings/connections/' . $editor . '/approve', array( 'uuid' => $asked['revenue']['id'] ) )->get_status() && 'approved' === Agent_Access_Approval_Queue::get_status( $editor, $asked['revenue']['id'] ), 'an administrator can' );
 $own_open = st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'revenue' ) )->get_data()['connection'];
 st_check( 'active' === $own_open['status'], 'an administrator\'s own starts at once there' );
 st_rest( 'DELETE', '/settings/me', array( 'uuid' => $own_open['id'] ) );
 Agent_Access_Approval_Queue::set_required( true );
 st_actor( $editor ); foreach ( $api->get_passwords( $editor ) as $item ) { st_rest( 'DELETE', '/settings/me', array( 'uuid' => $item['uuid'] ) ); }
 st_actor( $admin ); $GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'revenue' ) )->get_status(), 'an application password on an administrator cannot give revenue reads' );
 Agent_Access_Site_Management::save( $agent, true );
 st_actor( $agent );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'revenue' ) )->get_status(), 'an agent account with site management cannot give itself revenue reads' );
 Agent_Access_Site_Management::save( $agent, false );
 st_actor( $admin );
 st_check( array() === st_rest( 'GET', '/settings/me' )->get_data()['options']['reviewed'], 'an administrator has nobody to ask' );
 $own = st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'revenue' ) );
 st_check( 200 === $own->get_status() && 'revenue' === $own->get_data()['connection']['job'], 'an administrator gives their own connection revenue reads' );
 st_check( 'pending' === $own->get_data()['connection']['status'], 'it still waits for approval when the site requires it' );
 st_check( 200 === st_rest( 'POST', '/settings/me', array( 'app' => 'chatgpt', 'job' => 'titles' ) )->get_status(), 'an administrator gives their own connection search titles' );
 st_check( false === Agent_Access_Yoast_SEO::can_assign( $admin ), 'the profile screen still refuses it for yourself' );
 // Losing the administrator role puts what only an administrator can give back up for approval.
 $own_first = $own->get_data()['connection']['id']; $own_second = $api->get_app_password( $admin, 'chatgpt' )['uuid'];
 $step_down = function ( $scopes, $policy = 'standard' ) use ( $admin, $own_first, $own_second ) {
  foreach ( array_combine( array( $own_first, $own_second ), $scopes ) as $uuid => $scope ) {
   Agent_Access_Scope::save( $admin, $uuid, $scope ); Agent_Access_Content_Policy::save( $admin, $uuid, $policy ); Agent_Access_Approval_Queue::approve( $admin, $uuid );
  }
  get_userdata( $admin )->set_role( 'editor' );
  $after = array( Agent_Access_Approval_Queue::get_status( $admin, $own_first ), Agent_Access_Approval_Queue::get_status( $admin, $own_second ) );
  get_userdata( $admin )->set_role( 'administrator' );
  return $after;
 };
 $revenue_scope = array( '__read_only__', Agent_Access_Woo_Read::GRANTS['orders'] );
 st_check( array( 'pending', 'pending' ) === $step_down( array( $revenue_scope, array( Agent_Access_Yoast_SEO::SCOPE ) ) ), 'a former administrator\'s revenue and search titles wait for approval again' );
 st_check( array( 'pending', 'approved' ) === $step_down( array( array( '*' ), array( 'post' ) ) ), 'so does everything, but not a connection that saves drafts' );
 st_check( array( 'pending', 'approved' ) === $step_down( array( array( 'post' ), array( '__read_only__' ) ), 'open' ), 'so does publishing without review, but not one that only looks things up' );
 $given = st_connect( $api, $editor, false );
 Agent_Access_Scope::save( $editor, $given, array( Agent_Access_Yoast_SEO::SCOPE ) );
 get_userdata( $editor )->set_role( 'author' );
 st_check( 'approved' === Agent_Access_Approval_Queue::get_status( $editor, $given ), 'what an administrator gave someone else survives a role change' );

 // Search titles stay closed until approved, reads included.
 if ( ! defined( 'REST_REQUEST' ) ) { define( 'REST_REQUEST', true ); }
 $draft = wp_insert_post( array( 'post_title' => 'st draft', 'post_status' => 'draft', 'post_author' => $admin ) );
 $seo   = new WP_REST_Request( 'GET', '/agent-access/v1/yoast-seo/' . $draft ); $seo->set_url_params( array( 'id' => $draft ) );
 st_actor( $editor, false ); $GLOBALS['wp_rest_application_password_uuid'] = $given;
 st_check( true === Agent_Access_Yoast_SEO::permissions( $seo ), 'an approved search titles connection reads any post\'s search fields' );
 Agent_Access_Approval_Queue::set_pending( $editor, $given );
 st_check( is_wp_error( Agent_Access_Yoast_SEO::permissions( $seo ) ), 'one waiting for approval does not' );
 wp_delete_post( $draft, true ); WP_Application_Passwords::delete_application_password( $editor, $given );
 get_userdata( $editor )->set_role( 'editor' ); st_actor( $admin );
 foreach ( $api->get_passwords( $admin ) as $made_own ) { st_rest( 'DELETE', '/settings/me', array( 'uuid' => $made_own['uuid'] ) ); }

 // Changing a connection keeps what an administrator set on the profile screen.
 $kept = st_connect( $api, $person, false );
 Agent_Access_Scope::save( $person, $kept, array( 'attachment', 'page', 'post', 'st_plugin_off', Agent_Access_Authors::SCOPE ) );
 st_check( 'custom' === Agent_Access_Settings::get_job( Agent_Access_Scope::get( $person, $kept ) ), 'a build connection with more grants does not read as build' );
 $details = st_rest( 'GET', '/settings/connections/' . $person . '/details', array( 'uuid' => $kept ) )->get_data();
 st_check( true === $details['connection']['extra'], 'the drawer is told about grants it does not show' );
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

 // An Agent account is connected by an administrator on its profile, never from these screens.
 st_actor( $agent );
 st_check( 403 === st_rest( 'POST', '/settings/me', array( 'app' => 'claude', 'job' => 'look' ) )->get_status(), 'an Agent account cannot connect itself' );

 // Your own profile no longer offers the old form, and its handler refuses; someone else's profile keeps the administrator's section.
 // These hooks are added only when the screens are built, so this part needs dist/.
 st_actor( $admin );
 st_check( false === apply_filters( 'agent_access_show_profile_section', true, get_userdata( $admin ) ), 'your own profile hides the section' );
 st_check( true === apply_filters( 'agent_access_show_profile_section', true, get_userdata( $person ) ), 'someone else\'s profile keeps it for an administrator' );
 st_actor( $editor );
 $said = st_ajax( 'agent_access_create', array( 'scope_full' => '1', 'content_policy' => 'open', 'nonce' => wp_create_nonce( 'agent_access_create' ) ) );
 st_check( false !== strpos( $said, 'Connect and remove your AI apps from Newspack AI.' ) && null === $api->get_existing_password( $editor ), 'the old own-profile connect is refused' );

 echo 'PASS ' . $GLOBALS['aa_st_checks'] . " checks\n";
} finally {
 unset( $GLOBALS['_agent_access_pro_token_row'], $GLOBALS['wp_rest_application_password_uuid'], $_COOKIE[ LOGGED_IN_COOKIE ] );
 wp_set_current_user( 0 );
 update_option( 'agent_access_require_approval', $approval_before );
 require_once ABSPATH . 'wp-admin/includes/user.php';
 foreach ( $GLOBALS['aa_st_users'] as $id ) { wp_delete_user( $id ); }
}
