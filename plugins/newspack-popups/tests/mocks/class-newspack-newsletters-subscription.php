<?php
/**
 * Mock of the newspack-newsletters subscription class for popups tests.
 *
 * @package Newspack_Popups
 */

if ( ! class_exists( 'Newspack_Newsletters_Subscription' ) ) {
	/**
	 * Minimal stand-in for the contact lookup.
	 */
	class Newspack_Newsletters_Subscription {
		/**
		 * Email address => contact data.
		 *
		 * @var array
		 */
		public static $contacts = [];

		/**
		 * Get contact data by email.
		 *
		 * @param string $email_address Email address.
		 * @return array|WP_Error
		 */
		public static function get_contact_data( $email_address ) {
			return self::$contacts[ $email_address ] ?? new WP_Error( 'newspack_newsletters_mailchimp_contact_not_found' );
		}
	}
}
