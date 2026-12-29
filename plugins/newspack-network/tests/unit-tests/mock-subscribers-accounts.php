<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Minimal stand-in for \Newspack\Subscribers_Accounts, which lives in
 * newspack-plugin and is not loaded by this plugin's test bootstrap.
 *
 * Like mock-reader-activation.php, it stays defined for every later test in the
 * same PHPUnit process. Only User_Updated calls it.
 *
 * @package Newspack_Network
 */

namespace Newspack;

if ( ! class_exists( '\Newspack\Subscribers_Accounts' ) ) {
	/**
	 * Stand-in for the real class, which decides emptiness with its own checks.
	 * Here an account is empty only when a test lists it in $empty, so a test
	 * that never opts in deletes nothing.
	 */
	class Subscribers_Accounts {
		/**
		 * IDs of the accounts the stand-in treats as empty.
		 *
		 * @var int[]
		 */
		public static $empty = [];

		/**
		 * IDs of the accounts free_email() was asked about, in order.
		 *
		 * @var int[]
		 */
		public static $asked = [];

		/**
		 * Delete the account when it is empty.
		 *
		 * @param \WP_User $account The account holding the email.
		 * @return bool Whether the account was deleted.
		 */
		public static function free_email( \WP_User $account ): bool {
			self::$asked[] = (int) $account->ID;
			if ( ! in_array( (int) $account->ID, self::$empty, true ) ) {
				return false;
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			return (bool) \wp_delete_user( (int) $account->ID );
		}
	}
}
