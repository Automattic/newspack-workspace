<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Universal.Files.SeparateFunctionsFromOO.Mixed
/**
 * Mocks for WooCommerce Subscriptions Gifting's WCSG_Recipient_Addresses class
 * (9.3's billing-page filter and 9.4's recipient address privacy), and the
 * view-order endpoint check that decides when the privacy check applies.
 *
 * WCSG_Recipient_Addresses::$withheld and $GLOBALS['newspack_test_wc_endpoint']
 * are global and shared across test classes: reset them in set_up() and tear_down().
 *
 * @package Newspack\Tests
 */

if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
	/**
	 * Stub for WooCommerce is_wc_endpoint_url(): the endpoint a test sets.
	 *
	 * @param string $endpoint Endpoint.
	 * @return bool
	 */
	function is_wc_endpoint_url( $endpoint = false ) {
		return $endpoint === ( $GLOBALS['newspack_test_wc_endpoint'] ?? null );
	}
}

if ( ! class_exists( 'WCSG_Recipient_Addresses' ) ) {
	/**
	 * Recipient address handling stub.
	 *
	 * Defining the class registers nothing. To use get_users_subscriptions(),
	 * register it as WooCommerce Subscriptions does, by name at priority 100:
	 * add_filter( 'wcs_get_users_subscriptions', 'WCSG_Recipient_Addresses::get_users_subscriptions', 100, 2 ).
	 */
	class WCSG_Recipient_Addresses {
		/**
		 * Map of order ID => user IDs the shipping address is withheld from.
		 *
		 * @var array
		 */
		public static $withheld = [];

		/**
		 * Stand-in for 9.4's check: whether the order's shipping address is
		 * withheld from the user.
		 *
		 * @param object $order   Order.
		 * @param int    $user_id User ID.
		 * @return bool
		 */
		public static function is_shipping_address_withheld( $order, $user_id ) {
			return in_array( (int) $user_id, self::$withheld[ $order->get_id() ] ?? [], true );
		}

		/**
		 * Stand-in for the billing half of get_users_subscriptions(), as 9.3.0
		 * ships it. On the billing edit-address endpoint, with no `?subscription=`
		 * query arg, it drops every subscription the user received as a gift, so
		 * the address form can't overwrite the purchaser's billing details.
		 *
		 * @param array $subscriptions Subscriptions keyed by ID.
		 * @param int   $user_id       User ID.
		 * @return array
		 */
		public static function get_users_subscriptions( $subscriptions, $user_id ) {
			if ( 'billing' !== get_query_var( 'edit-address' ) || isset( $_GET['subscription'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return $subscriptions;
			}
			foreach ( $subscriptions as $subscription_id => $subscription ) {
				if ( (int) WCS_Gifting::get_recipient_user( $subscription ) === (int) $user_id ) {
					unset( $subscriptions[ $subscription_id ] );
				}
			}
			return $subscriptions;
		}
	}
}
