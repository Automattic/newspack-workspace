<?php
/** Disposable QA: wp --skip-plugins eval-file with candidate extracted beside this file. */
require __DIR__ . '/botcreds-agent-access/botcreds-agent-access.php';
define( 'REST_REQUEST', true );
Agent_Access_Scope::init();
$GLOBALS['woo_checks'] = 0;
function woo_assert( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$GLOBALS['woo_checks'];
}
$id = wp_insert_user( array( 'user_login' => 'aawoo_' . wp_generate_password( 14, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
woo_assert( ! is_wp_error( $id ), 'fixture user' );
try {
	wp_set_current_user( $id );
	$mk = static function () use ( $id ) {
		$p = WP_Application_Passwords::create_new_application_password( $id, array( 'name' => AGENT_ACCESS_APP_PASSWORD_NAME ) );
		return $p[1]['uuid'];
	};
	$a = $mk();
	$b = $mk();
	Agent_Access_Scope::save( $id, $b, array( '__read_only__' ) );
	$routes = array();
	foreach ( Agent_Access_Woo_Read::CAPS as $kind => $cap ) {
		$routes[ "/wc/v3/$kind" ] = $cap;
		$routes[ "/wc/v3/$kind/42" ] = $cap;
	}
	$routes['/wc/v1/subscriptions'] = 'read_private_shop_orders';
	$routes['/wc/v1/orders'] = 'read_private_shop_orders';
	$routes['/wp/v2/users'] = 'list_users';
	$routes['/wc/v3/orders/42/refunds'] = 'read_private_shop_orders';
	add_action( 'rest_api_init', static function () use ( $routes ) {
		foreach ( $routes as $path => $cap ) {
			$namespace = str_starts_with( $path, '/wp/' ) ? 'wp/v2' : substr( $path, 1, 5 );
			register_rest_route( $namespace, substr( $path, strlen( $namespace ) + 1 ), array(
				'methods' => 'GET, HEAD, POST',
				'permission_callback' => static function () use ( $cap ) {
					return current_user_can( $cap ) ? true : new WP_Error( 'denied', 'Denied', array( 'status' => 403 ) );
				},
				'callback' => static function () { return array( 'ok' => true ); },
			), true );
		}
	} );
	$status = static function ( $route, $method = 'GET' ) { return rest_do_request( new WP_REST_Request( $method, $route ) )->get_status(); };
	foreach ( Agent_Access_Woo_Read::GRANTS as $kind => $marker ) {
		$GLOBALS['wp_rest_application_password_uuid'] = $a;
		Agent_Access_Scope::save( $id, $a, array( '__read_only__', $marker ) );
		foreach ( $routes as $path => $cap ) {
			$expected = preg_match( "#^/wc/v3/$kind(?:/42)?$#", $path ) || ( 'subscriptions' === $kind && '/wc/v1/subscriptions' === $path );
			woo_assert( ( $expected ? 200 : 403 ) === $status( $path ), "$kind GET $path" );
		}
		$path = "/wc/v3/$kind";
		woo_assert( 200 === $status( $path, 'HEAD' ), 'HEAD' );
		woo_assert( 403 === $status( $path, 'POST' ), 'POST denied' );
		woo_assert( ! current_user_can( Agent_Access_Woo_Read::CAPS[ $kind ] ), 'no ambient grant' );
		Agent_Access_Approval_Queue::set_pending( $id, $a );
		woo_assert( 403 === $status( $path ), 'pending denied' );
		Agent_Access_Approval_Queue::approve( $id, $a );
		$GLOBALS['wp_rest_application_password_uuid'] = $b;
		woo_assert( 403 === $status( $path ), 'other UUID denied' );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		woo_assert( 403 === $status( $path ), 'no managed UUID denied' );
		$GLOBALS['wp_rest_application_password_uuid'] = $a;
		Agent_Access_Scope::save( $id, $a, array( '__read_only__' ) );
		woo_assert( 403 === $status( $path ), 'revoked' );
	}
} finally {
	unset( $GLOBALS['wp_rest_application_password_uuid'] );
	wp_set_current_user( 0 );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $id );
}
printf( "PASS %d WordPress REST-dispatch assertions\n", $GLOBALS['woo_checks'] );
