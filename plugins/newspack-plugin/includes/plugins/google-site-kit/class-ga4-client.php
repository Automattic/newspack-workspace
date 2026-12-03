<?php
/**
 * Shared access to authenticated GA4 API clients.
 *
 * One auth route for every GA4 caller, read or write: prefer Newspack's own
 * Google OAuth, fall back to Site Kit's authenticated client.
 *
 * @package Newspack
 */

namespace Newspack;

use Google\Site_Kit\Context;
use Google\Site_Kit\Core\Authentication\Token;
use Google\Site_Kit\Core\Storage\User_Options;

defined( 'ABSPATH' ) || exit;

/**
 * GA4 client routing.
 */
final class GA4_Client {

	const LOGGER_HEADER = 'NEWSPACK-GA4-CLIENT';

	/**
	 * Read the connected GA4 property ID from Site Kit's stored settings.
	 *
	 * @return string|false
	 */
	public static function get_property_id(): string|false {
		$settings = get_option( 'googlesitekit_analytics-4_settings', [] );
		if ( empty( $settings['propertyID'] ) ) {
			return false;
		}
		return (string) $settings['propertyID'];
	}

	/**
	 * Run a callable with an authenticated GA4 API client.
	 *
	 * Tries Newspack's own Google OAuth first. Its tokens hit the proxy's GCP
	 * project, which has the Analytics APIs enabled. If Newspack OAuth is not
	 * configured or the callback throws/returns a WP_Error, falls back to Site
	 * Kit's client (which stores tokens keyed on user ID).
	 *
	 * Switches the current user to the Analytics module owner if none is set
	 * (e.g. in WP-Cron) so Site Kit has a user whose token to use. Restores the
	 * previous user before returning so we don't leak an unexpected identity
	 * into subsequent operations in the same process.
	 *
	 * Writes require the `analytics.edit` scope on the Newspack OAuth token,
	 * which many publishers have not granted — callers doing writes keep the
	 * default `require_edit_scope => true` so a scope-less token is skipped
	 * rather than failing with a 403. Reads are covered by the base `analytics`
	 * scope the token always carries, so read callers pass `false`.
	 *
	 * Site Kit keeps one token per user, and usually only the user who
	 * connected Site Kit holds one. Read callers pass `prefer_owner => true` to
	 * authenticate the Site Kit route as the Analytics module owner instead,
	 * on the rule in `choose_site_kit_user()`. Writes leave it off and keep
	 * acting as the current user. This router does not decide who may read:
	 * it lends the owner's token to any caller that asks, so a read caller
	 * checks the capability its own entry point requires before calling it,
	 * and that check is the only one between a user and the owner's data.
	 *
	 * The callback is invoked as `$callback( $client, $source )` where
	 * `$source` is either 'newspack' or 'sitekit'.
	 *
	 * If every route fails, the returned WP_Error names each route that was
	 * tried and why it failed, so a 403 on writes (the common "publisher never
	 * granted analytics.edit to Site Kit" case) is self-explanatory rather than
	 * buried in the log.
	 *
	 * @param callable                                              $callback Called with `( $client, string $source )`.
	 * @param array{require_edit_scope?: bool, prefer_owner?: bool} $args     Options: `require_edit_scope` defaults to true, `prefer_owner` to false.
	 * @return mixed|\WP_Error The callback's return value, or WP_Error.
	 */
	public static function with_client( callable $callback, array $args = [] ): mixed {
		$require_edit_scope = $args['require_edit_scope'] ?? true;
		$prefer_owner       = $args['prefer_owner'] ?? false;
		$previous_user_id   = get_current_user_id();
		$switched_user      = false;

		// The owner's module can write as well as read, and nothing here checks
		// who the caller is, so a caller that requires the edit scope cannot also
		// ask for the owner's token. This catches a write that keeps the default;
		// the router cannot see what a callback that declares a read goes on to do.
		if ( $prefer_owner && $require_edit_scope ) {
			return new \WP_Error( 'newspack_ga4_client', 'prefer_owner is for reads; pass require_edit_scope => false with it.' );
		}

		if ( ! $previous_user_id ) {
			$settings = get_option( 'googlesitekit_analytics-4_settings', [] );
			$owner_id = isset( $settings['ownerID'] ) ? (int) $settings['ownerID'] : 0;
			if ( $owner_id <= 0 ) {
				return new \WP_Error( 'newspack_ga4_client', 'No user context available to authenticate GA4 API calls.' );
			}
			wp_set_current_user( $owner_id );
			$switched_user = true;
		}

		// Route name => why it was skipped or failed, used to compose the error
		// if nothing works.
		$attempts = [];

		try {
			// Prefer Newspack's own OAuth. Returns null if not configured or no
			// credentials are saved; for writes, skip it outright if its token
			// predates the analytics.edit scope, since writes would just 403.
			$np_client = Google_OAuth_GA4_Client::build();
			if ( ! $np_client ) {
				$attempts['Newspack OAuth'] = 'not configured';
				Logger::log( 'Newspack OAuth not available; trying Site Kit.', self::LOGGER_HEADER );
			} elseif ( $require_edit_scope && ! Google_OAuth_GA4_Client::has_edit_scope() ) {
				$attempts['Newspack OAuth'] = 'stored token lacks the analytics.edit scope (reconnect Google in the Newspack settings to grant it)';
				Logger::log( 'Newspack OAuth token lacks analytics.edit; trying Site Kit.', self::LOGGER_HEADER );
			} else {
				try {
					$result = $callback( $np_client, 'newspack' );
					if ( ! is_wp_error( $result ) ) {
						return $result;
					}
					$attempts['Newspack OAuth'] = $result->get_error_message();
				} catch ( \Throwable $e ) {
					$attempts['Newspack OAuth'] = $e->getMessage();
				}
				Logger::log( 'Newspack OAuth path failed (' . $attempts['Newspack OAuth'] . '); trying Site Kit.', self::LOGGER_HEADER );
			}

			// Fall back to Site Kit.
			if ( ! defined( 'GOOGLESITEKIT_PLUGIN_MAIN_FILE' ) || ! class_exists( __NAMESPACE__ . '\\GoogleSiteKitAnalytics' ) ) {
				$attempts['Site Kit'] = 'not available';
				return new \WP_Error( 'newspack_ga4_client', self::describe_auth_failure( $attempts ) );
			}
			try {
				$context = new Context( GOOGLESITEKIT_PLUGIN_MAIN_FILE );
				$module  = $prefer_owner
					? new GoogleSiteKitAnalytics( $context, null, new User_Options( $context, self::site_kit_user( $context ) ) )
					: new GoogleSiteKitAnalytics( $context );
				$result = $callback( $module, 'sitekit' );
				if ( ! is_wp_error( $result ) ) {
					return $result;
				}
				$attempts['Site Kit'] = $result->get_error_message();
			} catch ( \Throwable $e ) {
				$attempts['Site Kit'] = $e->getMessage();
			}
			return new \WP_Error( 'newspack_ga4_client', self::describe_auth_failure( $attempts ) );
		} finally {
			if ( $switched_user ) {
				wp_set_current_user( $previous_user_id );
			}
		}
	}

	/**
	 * Which user's Site Kit token an owner-first read should use.
	 *
	 * @param int      $owner_id  The Analytics module owner, zero when none is recorded.
	 * @param callable $has_token Whether a user ID holds a Site Kit token.
	 * @return int The owner's ID, or zero for the current user.
	 */
	public static function choose_site_kit_user( int $owner_id, callable $has_token ): int {
		// No capability check here: the caller's entry point decides who may
		// read, so a role it lets in reads the same numbers as the owner rather
		// than failing on a token it was never going to have.
		if ( $owner_id > 0 && $has_token( $owner_id ) ) {
			return $owner_id;
		}
		return 0;
	}

	/**
	 * Resolve `choose_site_kit_user()` against Site Kit's stored settings and tokens.
	 *
	 * @param Context $context Site Kit context.
	 * @return int The owner's ID, or zero for the current user.
	 */
	private static function site_kit_user( Context $context ): int {
		$settings = get_option( 'googlesitekit_analytics-4_settings', [] );
		$owner_id = is_array( $settings ) && ! empty( $settings['ownerID'] ) ? (int) $settings['ownerID'] : 0;
		return self::choose_site_kit_user(
			$owner_id,
			fn( int $user_id ) => ( new Token( new User_Options( $context, $user_id ) ) )->has()
		);
	}

	/**
	 * Compose a human-readable failure message from a map of auth route =>
	 * failure reason.
	 *
	 * @param array<string,string> $attempts Route name => reason.
	 * @return string
	 */
	private static function describe_auth_failure( array $attempts ): string {
		$parts = [];
		foreach ( $attempts as $route => $reason ) {
			$parts[] = "$route – $reason";
		}
		return 'Could not reach the GA4 API. Tried: ' . implode( '; ', $parts ) . '.';
	}
}
