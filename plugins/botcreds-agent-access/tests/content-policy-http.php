<?php
/** Dedicated hosted-QA regression runner: a connection that can't publish has no way to put something live. Run via wp eval-file on disposable QA that can request itself. */
$GLOBALS['aa_cp_checks'] = 0;
function cp_check( $ok, $label ) { if ( ! $ok ) { throw new RuntimeException( 'FAIL: ' . $label ); } ++$GLOBALS['aa_cp_checks']; }
$uid  = wp_insert_user( array( 'user_login' => 'aa_cp_qa_' . strtolower( wp_generate_password( 10, false ) ), 'user_pass' => wp_generate_password( 32 ), 'role' => 'editor' ) );
$ids  = array();
$past = '2020-01-01T00:00:00';
try {
 $credential = ( new Agent_Access_API() )->create_password( $uid );
 if ( is_wp_error( $credential ) ) { throw new RuntimeException( 'Credential fixture failed' ); }
 $uuid = $credential['uuid']; $login = get_userdata( $uid )->user_login;
 $send = function ( $url, $type, $body ) use ( $login, $credential ) {
  $response = wp_remote_post( $url, array( 'sslverify' => false, 'timeout' => 20, 'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $login . ':' . $credential['password'] ), 'Content-Type' => $type ), 'body' => $body ) );
  if ( is_wp_error( $response ) ) { throw new RuntimeException( $response->get_error_message() ); }
  return wp_remote_retrieve_body( $response );
 };
 $post = function ( $args, $id = '' ) use ( $send, &$ids ) {
  $data = json_decode( $send( rest_url( 'wp/v2/posts/' . $id ), 'application/json', wp_json_encode( $args ) ), true );
  if ( empty( $data['id'] ) ) { throw new RuntimeException( 'Write failed: ' . ( $data['code'] ?? 'no response' ) ); }
  $ids[] = $data['id']; clean_post_cache( $data['id'] );
  return get_post( $data['id'] );
 };
 Agent_Access_Scope::save( $uid, $uuid, array( 'post' ) );
 foreach ( array( 'standard' => 'draft', 'strict' => 'pending', 'open' => null ) as $policy => $held ) {
  Agent_Access_Content_Policy::save( $uid, $uuid, $policy );
  foreach ( array( 'publish' => array( 'status' => 'publish' ), 'private' => array( 'status' => 'private' ), 'future' => array( 'status' => 'future', 'date' => '2040-01-01T00:00:00' ) ) as $status => $args ) {
   cp_check( ( $held ?? $status ) === $post( $args + array( 'title' => 'QA' ) )->post_status, "$policy: a new post sent as $status" );
  }
  cp_check( ( $held ?? 'publish' ) === $post( array( 'title' => 'QA', 'status' => 'future', 'date' => $past ) )->post_status, "$policy: a post scheduled in the past" );
  $live  = wp_insert_post( array( 'post_title' => 'QA', 'post_status' => 'publish', 'post_author' => $uid ) ); $ids[] = $live;
  $saved = $post( array( 'content' => 'Edited', 'status' => 'publish' ), $live );
  cp_check( 'publish' === $saved->post_status && 'Edited' === $saved->post_content, "$policy: editing a live post keeps it live" );
  if ( $held ) {
   foreach ( array( array( 'date' => '2040-01-01T00:00:00' ), array( 'date_gmt' => '2040-01-01T00:00:00', 'status' => 'publish' ), array( 'date' => '2040-01-01T00:00:00', 'status' => 'future' ) ) as $args ) {
    cp_check( 'publish' === $post( $args, $live )->post_status, "$policy: a future date doesn't take a live post down" );
   }
   cp_check( '2020-01-01 00:00:00' === $post( array( 'date' => $past ), $live )->post_date, "$policy: a live post's date can be corrected" );
  }
  $scheduled = wp_insert_post( array( 'post_title' => 'QA', 'post_status' => 'future', 'post_date' => '2040-01-01 00:00:00', 'post_author' => $uid ) ); $ids[] = $scheduled;
  if ( ! $held ) { continue; }
  foreach ( array( array( 'date' => $past ), array( 'date' => $past, 'status' => 'future' ), array( 'date_gmt' => $past ) ) as $args ) {
   $saved = $post( $args + array( 'content' => 'Edited' ), $scheduled );
   cp_check( 'future' === $saved->post_status && '2040-01-01 00:00:00' === $saved->post_date && 'Edited' === $saved->post_content, "$policy: a scheduled post keeps its date" );
  }
  cp_check( $held === $post( array( 'status' => 'publish' ), $scheduled )->post_status, "$policy: publishing a scheduled post" );
 }
 require_once ABSPATH . WPINC . '/class-IXR.php';
 $xmlrpc = function ( $password ) use ( $send, $login ) {
  $request = new IXR_Request( 'wp.getProfile', array( 1, $login, $password ) );
  return $send( site_url( 'xmlrpc.php' ), 'text/xml', $request->getXml() );
 };
 cp_check( false !== strpos( $xmlrpc( $credential['password'] ), 'faultCode' ), 'a connection is refused over XML-RPC' );
 $other = WP_Application_Passwords::create_new_application_password( $uid, array( 'name' => 'Unrelated QA client' ) );
 cp_check( false === strpos( $xmlrpc( $other[0] ), 'faultCode' ), 'an unrelated application password still works over XML-RPC' );
 echo 'PASS ' . $GLOBALS['aa_cp_checks'] . " checks\n";
} finally {
 foreach ( array_unique( $ids ) as $id ) { wp_delete_post( $id, true ); }
 require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $uid );
}
