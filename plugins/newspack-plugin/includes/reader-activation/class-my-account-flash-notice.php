<?php
/**
 * My Account flash notices: a one-time message shown after a redirect.
 *
 * The URL carries an opaque token, never the text, so a crafted link can't make the
 * page show a message its author chose. The text lives in a short-lived transient
 * that only the server writes. A token is used instead of My_Account::set_notice() because it
 * scopes the notice to one redirect rather than the next account page load, works on both
 * My Account shells and the v0 template, and lets the REST bulk invite hand it to JS.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My Account flash notices.
 */
final class My_Account_Flash_Notice {
	/**
	 * Query arg that carries the token.
	 */
	const QUERY_ARG = 'newspack_notice';

	/**
	 * Transient prefix; the key also holds the user ID and the token.
	 */
	const TRANSIENT_PREFIX = 'newspack_my_account_flash_';

	/**
	 * Notice types.
	 */
	const TYPES = [ 'success', 'error', 'notice' ];

	/**
	 * Notices read in this request, by token, so a second reader sees the same one.
	 *
	 * @var array<string, array{message: string, type: string}|null>
	 */
	private static array $read = [];

	/**
	 * Store a notice for the current user and return the query args that point at it.
	 *
	 * @param string $message Plain-text message.
	 * @param string $type    'success' | 'error' | 'notice'.
	 *
	 * @return string[] Query args to add to the redirect URL; empty when nothing was stored.
	 */
	public static function query_args( string $message, string $type = 'notice' ): array {
		$user_id = \get_current_user_id();
		$message = \wp_strip_all_tags( $message );
		if ( ! $user_id || '' === $message ) {
			return [];
		}
		$token = bin2hex( random_bytes( 10 ) );
		\set_transient(
			self::TRANSIENT_PREFIX . $user_id . '_' . $token,
			[
				'message' => $message,
				'type'    => in_array( $type, self::TYPES, true ) ? $type : 'notice',
			],
			5 * \MINUTE_IN_SECONDS
		);
		return [ self::QUERY_ARG => $token ];
	}

	/**
	 * The notice the current request points at, if the server stored one for this user.
	 *
	 * @return array|null Array with 'message' and 'type', or null.
	 */
	public static function get_current(): ?array {
		$user_id = \get_current_user_id();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$token = isset( $_GET[ self::QUERY_ARG ] ) && is_string( $_GET[ self::QUERY_ARG ] ) ? \wp_unslash( $_GET[ self::QUERY_ARG ] ) : '';
		// phpcs:enable
		if ( ! $user_id || ! preg_match( '/^[a-f0-9]{20}$/', $token ) ) {
			return null;
		}
		$cache_key = $user_id . '_' . $token;
		if ( array_key_exists( $cache_key, self::$read ) ) {
			return self::$read[ $cache_key ];
		}
		$key    = self::TRANSIENT_PREFIX . $cache_key;
		$stored = \get_transient( $key );
		\delete_transient( $key );
		$notice = null;
		if ( is_array( $stored ) && ! empty( $stored['message'] ) && is_string( $stored['message'] ) ) {
			$notice = [
				'message' => $stored['message'],
				'type'    => isset( $stored['type'] ) && in_array( $stored['type'], self::TYPES, true ) ? $stored['type'] : 'notice',
			];
		}
		self::$read[ $cache_key ] = $notice;
		return $notice;
	}
}
