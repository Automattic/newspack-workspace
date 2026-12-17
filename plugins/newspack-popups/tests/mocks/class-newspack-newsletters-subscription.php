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
		 * @param string $email_address  Email address.
		 * @param bool   $return_details Whether to include the metadata of each list.
		 * @return array|WP_Error
		 */
		public static function get_contact_data( $email_address, $return_details = false ) {
			$contact = self::$contacts[ $email_address ] ?? new WP_Error( 'newspack_newsletters_mailchimp_contact_not_found' );
			if ( ! $return_details && is_array( $contact ) ) {
				unset( $contact['metadata_by_list'] );
			}
			return $contact;
		}
	}
}
