<?php
/**
 * Returns a reader who resets their password to the page they were signing in for.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * The sign-in form sends readers on to the `redirect` in its page's URL, such as
 * a group invite. A reader who resets their password leaves that page, and
 * WooCommerce drops any extra argument from the emailed link, so the redirect is
 * saved for the user when they ask for the reset and followed once it succeeds.
 */
final class Password_Reset_Redirect {
	/**
	 * User meta holding where to send the reader after the reset they last asked for.
	 */
	const REDIRECT_META = 'np_password_reset_redirect';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'retrieve_password_key', [ __CLASS__, 'save_redirect' ] );
		// After the callbacks that sign readers in and send everyone else to wp-login.php.
		\add_action( 'woocommerce_customer_reset_password', [ __CLASS__, 'follow_redirect' ], 20 );
	}

	/**
	 * Get the lost password page's URL, carrying where to send the reader afterwards.
	 *
	 * @param string $redirect Where to send the reader. Left out unless it is on this site.
	 * @return string
	 */
	public static function get_lost_password_url( string $redirect ): string {
		$url      = \wp_lostpassword_url();
		$redirect = Sign_In_Page::get_return_url_from_query( [ My_Account_Sign_In_Redirect::RETURN_PARAM => $redirect ] );
		return '' === $redirect ? $url : \add_query_arg( My_Account_Sign_In_Redirect::RETURN_PARAM, rawurlencode( $redirect ), $url );
	}

	/**
	 * Save the redirect of a reset requested on WooCommerce's lost password form,
	 * which posts to its own URL, query string included.
	 *
	 * Runs for every new reset key and clears the saved redirect when the request
	 * has none. Only the latest key works, so a redirect is only followed by the
	 * reset it was requested with, and is no use once that key expires.
	 *
	 * @param string $user_login The user's login.
	 */
	public static function save_redirect( $user_login ): void {
		$user = \get_user_by( 'login', $user_login );
		if ( ! $user ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only tells WooCommerce's form from other sources of a key; the URL is validated.
		$redirect = isset( $_POST['wc_reset_password'], $_POST['user_login'] ) ? Sign_In_Page::get_return_url() : '';
		if ( '' === $redirect ) {
			\delete_user_meta( $user->ID, self::REDIRECT_META );
		} else {
			\update_user_meta( $user->ID, self::REDIRECT_META, \wp_slash( $redirect ) );
		}
	}

	/**
	 * Send a reader to the saved redirect, in place of WooCommerce's own redirect
	 * to My Account.
	 *
	 * @param \WP_User $user The user whose password was reset.
	 */
	public static function follow_redirect( $user ): void {
		$redirect = Sign_In_Page::get_return_url_from_query( [ My_Account_Sign_In_Redirect::RETURN_PARAM => \get_user_meta( $user->ID, self::REDIRECT_META, true ) ] );
		\delete_user_meta( $user->ID, self::REDIRECT_META );
		if ( '' === $redirect || ! Reader_Activation::is_enabled() || ! Reader_Activation::is_user_reader( $user ) ) {
			return;
		}
		\wp_safe_redirect( $redirect );
		exit;
	}
}

Password_Reset_Redirect::init();
