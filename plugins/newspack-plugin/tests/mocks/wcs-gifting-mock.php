<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName
/**
 * Mock for the WooCommerce Subscriptions Gifting WCS_Gifting class.
 *
 * @package Newspack\Tests
 */

/**
 * Minimal WCS_Gifting stub mirroring the static methods the plugin's gift-aware
 * code calls: is_gifted_subscription(), get_recipient_user(), set_recipient_user()
 * and email_belongs_to_current_user(). A subscription is "gifted" when an entry
 * exists in $recipients. The stub has no reset method, and the store is static
 * and shared across test classes: reset WCS_Gifting::$recipients in set_up(),
 * and in tear_down() so a later class that never touches the stub doesn't
 * inherit a gift.
 */
if ( ! class_exists( 'WCS_Gifting' ) ) {
	/**
	 * Recording WCS_Gifting stub: gifted iff an entry exists in $recipients.
	 */
	class WCS_Gifting {
		/**
		 * Map of subscription ID => recipient user ID.
		 *
		 * @var array
		 */
		public static $recipients = [];

		/**
		 * Whether the subscription was purchased as a gift.
		 *
		 * @param object $subscription Subscription object.
		 * @return bool
		 */
		public static function is_gifted_subscription( $subscription ) {
			return isset( self::$recipients[ $subscription->get_id() ] );
		}

		/**
		 * The recipient user ID for a gifted subscription.
		 *
		 * @param object $subscription Subscription object.
		 * @return int
		 */
		public static function get_recipient_user( $subscription ) {
			return (int) ( self::$recipients[ $subscription->get_id() ] ?? 0 );
		}

		/**
		 * Set a gift's recipient, as the real method does when saving: it updates the
		 * `_recipient_user` meta and announces the change.
		 *
		 * @param object $subscription Subscription object.
		 * @param int    $user_id      Recipient user ID.
		 */
		public static function set_recipient_user( &$subscription, $user_id ) {
			$previous                                    = self::get_recipient_user( $subscription );
			self::$recipients[ $subscription->get_id() ] = (int) $user_id;
			$subscription->update_meta_data( '_recipient_user', (string) $user_id );
			$subscription->save();
			do_action( 'woocommerce_subscriptions_gifting_recipient_changed', $subscription, (int) $user_id, $previous );
		}

		/**
		 * Whether an email address is the signed-in user's own.
		 *
		 * @param string $email Email address.
		 * @return bool
		 */
		public static function email_belongs_to_current_user( $email ) {
			$user = wp_get_current_user();
			return $user->exists() && 0 === strcasecmp( (string) $user->user_email, (string) $email );
		}
	}
}
