<?php
/**
 * Per-credential WooCommerce read permissions.
 *
 * @package BotCreds Agent Access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Agent_Access_Woo_Read {
	const GRANTS = array(
		'customers'     => '__woo_read_customers__',
		'orders'        => '__woo_read_orders__',
		'subscriptions' => '__woo_read_subscriptions__',
		'products'      => '__woo_read_products__',
	);

	const CAPS = array(
		'customers'     => 'list_users',
		'orders'        => 'read_private_shop_orders',
		'subscriptions' => 'read_private_shop_orders',
		'products'      => 'read_private_products',
	);

	private static $requests = array();

	public static function init() {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'begin' ), 1, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'end' ), PHP_INT_MAX, 3 );
		add_filter( 'user_has_cap', array( __CLASS__, 'apply' ), 10, 4 );
	}

	public static function begin( $response, $handler, $request ) {
		self::$requests[] = $request;
		return $response;
	}

	public static function end( $response, $handler, $request ) {
		array_pop( self::$requests );
		return $response;
	}

	public static function configured( $scope ) {
		$result = array();
		foreach ( self::GRANTS as $kind => $marker ) {
			$result[ $kind ] = in_array( '__read_only__', $scope, true ) && in_array( $marker, $scope, true );
		}
		return $result;
	}

	public static function apply( $allcaps, $caps, $args, $user ) {
		$request = end( self::$requests );
		if ( ! $request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ||
			( ! empty( $args[0] ) && ! in_array( $args[0], self::CAPS, true ) ) ||
			(int) $user->ID !== get_current_user_id() || (int) $user->get_site_id() !== get_current_blog_id() ||
			empty( $allcaps['read'] ) || ! empty( $GLOBALS['_agent_access_pro_token_row'] ) ) {
			return $allcaps;
		}

		if ( ! preg_match( '#^/wc/(v3|v1)/(customers|orders|subscriptions|products)(?:/[1-9][0-9]*)?/?$#D', $request->get_route(), $match ) ||
			( 'v1' === $match[1] && 'subscriptions' !== $match[2] ) ) {
			return $allcaps;
		}

		$kind = $match[2];
		$cap  = self::CAPS[ $kind ];
		if ( ! in_array( $cap, $caps, true ) ) {
			return $allcaps;
		}

		$uuid = Agent_Access_Activity_Log::get_authenticated_botcreds_uuid();
		if ( ! $uuid || Agent_Access_Approval_Queue::STATUS_APPROVED !== Agent_Access_Approval_Queue::get_status( $user->ID, $uuid ) ) {
			return $allcaps;
		}

		$scope = Agent_Access_Scope::get( $user->ID, $uuid );
		if ( in_array( '__read_only__', $scope, true ) && in_array( self::GRANTS[ $kind ], $scope, true ) ) {
			$allcaps[ $cap ] = true;
		}
		return $allcaps;
	}
}
