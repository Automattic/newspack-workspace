<?php
/**
 * Stand-in for newspack-plugin's Group_Subscription_Settings, which the suite doesn't load.
 *
 * Tests set a subscription's settings in `$GLOBALS['newspack_network_test_group']['settings']`,
 * and the product whose group setting it follows in `['follows']`.
 *
 * @package Newspack_Network
 */

namespace Newspack;

if ( class_exists( 'Newspack\Group_Subscription_Settings' ) ) {
	return;
}

/**
 * Stand-in for Newspack\Group_Subscription_Settings.
 */
class Group_Subscription_Settings {
	/**
	 * The group settings of a subscription.
	 *
	 * @param object $subscription Subscription.
	 * @return array
	 */
	public static function get_subscription_settings( $subscription ) {
		return $GLOBALS['newspack_network_test_group']['settings'][ $subscription->get_id() ] ?? [ 'enabled' => true ];
	}

	/**
	 * Whether a subscription follows a product's group setting.
	 *
	 * @param object $subscription Subscription.
	 * @param int    $product_id   Product ID.
	 * @return bool
	 */
	public static function inherits_toggle_from( $subscription, $product_id ) {
		return ( $GLOBALS['newspack_network_test_group']['follows'][ $subscription->get_id() ] ?? 0 ) === $product_id;
	}

	/**
	 * Subscriptions that have members, in ID order: every registered one.
	 *
	 * @param int $after_id Return IDs above this one.
	 * @param int $limit    Most IDs to return.
	 * @return int[]
	 */
	public static function get_subscription_ids_with_members( $after_id, $limit ) {
		$ids = array_keys( $GLOBALS['newspack_network_test_group']['subscriptions'] ?? [] );
		sort( $ids );
		return array_slice( array_values( array_filter( $ids, fn( $id ) => $id > $after_id ) ), 0, $limit );
	}
}
