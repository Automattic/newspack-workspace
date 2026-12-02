<?php
/**
 * Confirms to a reader that their account was deleted.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the "Account deleted" email after a reader deletes their own account from
 * My Account. The address, name and language are read just before the account is
 * removed, since none of them can be looked up afterwards.
 *
 * Only the reader's own deletion sends it. An admin deleting a user in wp-admin
 * gets no email here: that is how spam and test accounts are cleared out, and a
 * reader's privacy erasure request already gets WordPress's own confirmation.
 */
final class Account_Deleted_Email {
	const EMAIL_TYPE = 'reader-activation-account-deleted';

	/**
	 * Readers about to be deleted in this request, by user ID.
	 *
	 * @var array[]
	 */
	private static $pending = [];

	/**
	 * Hook the email.
	 */
	public static function init(): void {
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_action( 'delete_user', [ __CLASS__, 'remember_reader' ], 10, 3 );
		add_action( 'newspack_after_delete_account', [ __CLASS__, 'send' ], 5 );
	}

	/**
	 * Register the email.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_config( $configs ) {
		$configs[ self::EMAIL_TYPE ] = [
			'name'                   => self::EMAIL_TYPE,
			'category'               => 'reader-activation',
			'recipient'              => 'reader',
			'recommended'            => true,
			'label'                  => __( 'Account Deleted', 'newspack-plugin' ),
			'description'            => __( 'Email confirming a reader deleted their account.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent after a reader deletes their account.', 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-activation-emails/account-deleted.php',
			'editor_notice'          => __( 'This email is sent to a reader after they delete their account. Accounts deleted by an admin get no email.', 'newspack-plugin' ),
			'available_placeholders' => Reader_Lifecycle_Emails::with_common_placeholders( [] ),
		];
		return $configs;
	}

	/**
	 * Keep a reader's address and language before their account is deleted.
	 *
	 * @param int           $user_id  User ID.
	 * @param int|null      $reassign Unused.
	 * @param \WP_User|null $user     User being deleted.
	 */
	public static function remember_reader( $user_id, $reassign = null, $user = null ): void {
		if ( ! $user instanceof \WP_User ) {
			$user = get_userdata( (int) $user_id );
		}
		if ( ! $user || ! $user->user_email ) {
			return;
		}
		self::$pending[ (int) $user_id ] = [
			'email'  => $user->user_email,
			'locale' => get_user_locale( $user ),
		];
	}

	/**
	 * Send the email once the account is gone.
	 *
	 * @param int $user_id ID of the deleted user.
	 * @return bool Whether the email was sent.
	 */
	public static function send( $user_id ): bool {
		$user_id = (int) $user_id;
		if ( empty( self::$pending[ $user_id ] ) || get_userdata( $user_id ) ) {
			return false;
		}
		$reader = self::$pending[ $user_id ];
		unset( self::$pending[ $user_id ] );

		return Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			$reader['email'],
			$reader['locale'],
			function () {
				return [];
			}
		);
	}

	/**
	 * Forget the readers kept in this request.
	 */
	public static function reset(): void {
		self::$pending = [];
	}
}
Account_Deleted_Email::init();
