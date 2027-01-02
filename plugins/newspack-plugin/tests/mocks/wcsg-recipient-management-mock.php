<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName
/**
 * Mock for the WooCommerce Subscriptions Gifting WCSG_Recipient_Management class.
 *
 * @package Newspack\Tests
 */

if ( ! class_exists( 'WCSG_Recipient_Management' ) ) {
	/**
	 * Stand-in for the gifting extension's recipient handling when an order is paid for and
	 * again when it's completed: as the real one does, it finds the account by the address on
	 * the subscription each time, makes one when there is none, and copies its shipping address.
	 */
	class WCSG_Recipient_Management {
		/**
		 * Hooks, at the extension's own priority.
		 */
		public static function init() {
			add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'maybe_create_recipient' ], 8 );
			add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'maybe_create_recipient' ], 8 );
		}

		/**
		 * Find or make each gift's recipient.
		 *
		 * @param int $order_id Order ID.
		 */
		public static function maybe_create_recipient( $order_id ) {
			foreach ( wcs_get_subscriptions_for_order( $order_id ) as $subscription ) {
				$email = $subscription->get_meta( '_recipient_user_email_address' );
				if ( ! $email ) {
					continue;
				}
				$user_id = email_exists( $email );
				if ( ! $user_id ) {
					$user_id = wp_insert_user(
						[
							'user_login' => $email,
							'user_email' => $email,
							'user_pass'  => wp_generate_password(),
						]
					);
				}
				WCS_Gifting::set_recipient_user( $subscription, $user_id );
				foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ] as $field ) {
					$subscription->{ 'set_shipping_' . $field }( get_user_meta( $user_id, 'shipping_' . $field, true ) );
				}
				$subscription->save();
			}
		}
	}
	WCSG_Recipient_Management::init();
}
