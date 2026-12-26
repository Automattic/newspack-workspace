<?php
/**
 * Newspack Magic Links functionality.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Newspack Magic Links class.
 */
final class Magic_Link {

	const ADMIN_ACTIONS = [
		'send'    => 'np_magic_link_send',
		'clear'   => 'np_magic_link_clear',
		'disable' => 'np_magic_link_disable',
		'enable'  => 'np_magic_link_enable',
	];

	const TOKENS_META      = 'np_magic_link_tokens';
	const DISABLED_META    = 'np_magic_link_disabled';
	const USER_SECRET_META = 'np_magic_link_secret';

	const AUTH_ACTION        = 'np_auth_link';
	const AUTH_ACTION_RESULT = 'np_auth_link_result';
	const COOKIE             = 'np_auth_link';

	const RATE_INTERVAL = 60; // Interval in seconds to rate limit token generation.

	const OTP_LENGTH       = 6;
	const OTP_MAX_ATTEMPTS = 5;
	const OTP_AUTH_ACTION  = 'np_otp_auth';
	const OTP_HASH_COOKIE  = 'np_otp_hash';
	const ACCEPTED_PARAMS  = [
		'checkout',
	];

	/**
	 * Current session secret.
	 *
	 * @var string
	 */
	private static $session_secret = '';

	/**
	 * Initialize hooks.
	 */
	public static function init() {

		/** Authentication hooks */
		\add_action( 'clear_auth_cookie', [ __CLASS__, 'clear_token_cookies' ] );
		\add_action( 'set_auth_cookie', [ __CLASS__, 'clear_token_cookies' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'process_token_request' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'process_otp_request' ] );

		/** Admin functionality */
		\add_action( 'init', [ __CLASS__, 'wp_cli' ] );
		\add_action( 'admin_init', [ __CLASS__, 'process_admin_action' ] );
		\add_filter( 'user_row_actions', [ __CLASS__, 'user_row_actions' ], 10, 2 );
		\add_action( 'edit_user_profile', [ __CLASS__, 'edit_user_profile' ] );

		/** Replace Newspack Newsletters Verification Email */
		\add_filter( 'newspack_newsletters_email_verification_email', [ __CLASS__, 'newsletters_email_verification_email' ], 10, 3 );
		\add_action( 'wp_logout', [ __CLASS__, 'clear_user_tokens' ], 10, 1 );
	}

	/**
	 * Whether a user can use magic links.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool Whether the user can use magic links.
	 */
	public static function can_magic_link( $user_id ) {
		if ( ! Reader_Activation::is_enabled() ) {
			return false;
		}

		$user = \get_user_by( 'id', $user_id );

		if ( ! $user || \is_wp_error( $user ) ) {
			return false;
		}

		if ( ! Reader_Activation::is_user_reader( $user ) ) {
			return false;
		}

		$can_magic_link = ! (bool) \get_user_meta( $user_id, self::DISABLED_META, true );

		/**
		 * Filters whether the user can use magic links.
		 *
		 * @param bool     $can_magic_link Whether the user can use magic links.
		 * @param \WP_User $user           User object.
		 */
		return \apply_filters( 'newspack_can_magic_link', $can_magic_link, $user );
	}

	/**
	 * Whether OTP is enabled given a user.
	 *
	 * @param \WP_User $user User object.
	 *
	 * @return bool Whether OTP is enabled.
	 */
	public static function is_otp_enabled( $user ) {
		/**
		 * Filters whether OTP is enabled.
		 *
		 * @param bool $is_enabled Whether OTP is enabled.
		 * @param \WP_User $user User object.
		 */
		$is_enabled = apply_filters( 'newspack_magic_link_otp_enabled', true, $user );

		/** Only use OTP if it's a self-served authentication request. */
		if ( true === $is_enabled && \is_user_logged_in() && \get_current_user_id() !== $user->ID ) {
			return false;
		}

		return $is_enabled;
	}

	/**
	 * Get magic link token expiration period.
	 *
	 * @return int Expiration in seconds.
	 */
	private static function get_token_expiration_period() {
		/**
		 * Filters the duration of the magic link token expiration period.
		 *
		 * @param int    $length Duration of the expiration period in seconds.
		 */
		return \apply_filters( 'newspack_magic_link_token_expiration', 30 * MINUTE_IN_SECONDS );
	}

	/**
	 * Clear token cookies.
	 */
	public static function clear_token_cookies() {
		/** This filter is documented in wp-includes/pluggable.php */
		if ( ! apply_filters( 'send_auth_cookies', true ) ) {
			return;
		}

		if ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
			setcookie( self::COOKIE, ' ', time() - YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN );
		}

		if ( isset( $_COOKIE[ self::OTP_HASH_COOKIE ] ) ) {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
			setcookie( self::OTP_HASH_COOKIE, ' ', time() - YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN );
		}
	}

	/**
	 * Get locally stored secret to be used as part of the client hash.
	 *
	 * @param bool $reset Whether to generate a new secret.
	 */
	private static function get_client_secret( $reset = false ) {
		$secret = self::$session_secret;

		/** Fetch cookie if available. */
		if ( empty( $secret ) && isset( $_COOKIE[ self::COOKIE ] ) ) {
			// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			$secret = \sanitize_text_field( \wp_unslash( $_COOKIE[ self::COOKIE ] ) );
		}

		/** Regenerate if empty or resetting. */
		if ( empty( $secret ) || true === $reset ) {
			$secret = \wp_generate_password( 43, false, false );
		}

		self::$session_secret = $secret;

		/** This filter is documented in wp-includes/pluggable.php */
		if ( \apply_filters( 'send_auth_cookies', true ) ) {
			/** Add an extra 5 minutes to the client secret cookie expiration. */
			$expiration = time() + self::get_token_expiration_period() + ( 5 * MINUTE_IN_SECONDS );

			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
			setcookie( self::COOKIE, $secret, $expiration, COOKIEPATH, COOKIE_DOMAIN, true );
		}

		return $secret;
	}

	/**
	 * Get client hash for the current session, if self-served.
	 *
	 * @param \WP_User $user         User the client hash is being generated for.
	 * @param bool     $reset_secret Whether to reset the stored client secret.
	 *
	 * @return string|null Client hash or null if unable to generate one.
	 */
	private static function get_client_hash( $user, $reset_secret = false ) {
		/** Don't return client hash from CLI command */
		if ( defined( 'WP_CLI' ) ) {
			return null;
		}

		/** Return client hash only if it's self-served. */
		if ( \is_user_logged_in() && \get_current_user_id() !== $user->ID ) {
			return null;
		}

		$hash_args = [];

		/**
		 * Filters whether to use IP as hash argument.
		 *
		 * @param bool $use_ip
		 */
		if ( true === \apply_filters( 'newspack_magic_link_hash_use_ip', true ) ) {
			// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
			if ( isset( $_SERVER['REMOTE_ADDR'] ) && ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
				// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
				$hash_args['ip'] = \wp_unslash( $_SERVER['REMOTE_ADDR'] );
			}
		}

		/**
		 * Filters whether to use user agent as hash argument.
		 *
		 * @param bool $use_user_agent
		 */
		if ( true === \apply_filters( 'newspack_magic_link_hash_use_user_agent', false ) ) {
			if ( isset( $_SERVER['HTTP_USER_AGENT'] ) && ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__HTTP_USER_AGENT__
				$hash_args['user_agent'] = \wp_unslash( $_SERVER['HTTP_USER_AGENT'] );
			}
		}

		/**
		 * Filters whether to use a locally stored secret as a client hash argument.
		 *
		 * @param bool $use_secret
		 */
		if ( true === \apply_filters( 'newspack_magic_link_hash_use_secret', false ) ) {
			$hash_args['secret'] = self::get_client_secret( $reset_secret );
		}

		/**
		 * Filters the client hash arguments for the current session.
		 *
		 * @param string[] $hash_args Client hash arguments.
		 */
		$hash_args = \apply_filters( 'newspack_magic_link_client_hash_args', $hash_args );

		return ! empty( $hash_args ) ? \wp_hash( implode( '', $hash_args ), 'auth', 'sha256' ) : null;
	}

	/**
	 * Clear all user tokens.
	 *
	 * @param \WP_User|int $user User or user ID to clear tokens for.
	 */
	public static function clear_user_tokens( $user ) {
		$user_id = $user instanceof \WP_User ? $user->ID : $user;
		\delete_user_meta( $user_id, self::TOKENS_META );

		/**
		 * Fires after all user tokens are cleared.
		 *
		 * @param \WP_User $user User for which tokens were cleared.
		 */
		do_action( 'newspack_magic_link_user_tokens_cleared', $user );
	}

	/**
	 * Get a random OTP code.
	 *
	 * @return string Random OTP code.
	 */
	private static function get_random_otp_code() {
		$length = self::OTP_LENGTH;
		$otp    = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$otp .= strval( \wp_rand( 0, 9 ) );
		}
		return $otp;
	}

	/**
	 * Get an OTP code as email HTML, in two groups like the sign-in form shows it.
	 *
	 * The digits stay one unbroken string, so copying the code and one-time-code
	 * autofill on phones still read the plain code. The gap is wider letter spacing
	 * on the last digit of the first group, which email clients support more widely
	 * than margins or padding on inline elements.
	 *
	 * This is what *MAGIC_LINK_OTP* expands to, so the placeholder belongs in an
	 * email's text, never inside an attribute.
	 *
	 * @param string $code OTP code.
	 *
	 * @return string The code as HTML.
	 */
	public static function get_otp_code_html( string $code ): string {
		$length = strlen( $code );
		if ( $length < 2 ) {
			return esc_html( $code );
		}
		$split = (int) ceil( $length / 2 );
		return esc_html( substr( $code, 0, $split - 1 ) )
			. '<span style="letter-spacing:0.75em">' . esc_html( $code[ $split - 1 ] ) . '</span>'
			. esc_html( substr( $code, $split ) );
	}

	/**
	 * Generate an OTP to be used as part of a token.
	 *
	 * @param \WP_User $user User to generate OTP for.
	 *
	 * @return array|null {
	 *   OTP or null if unable to generate one.
	 *
	 *   @type string $code     OTP code.
	 *   @type string $hash     OTP Hash.
	 *   @type int    $attempts Initial value for OTP authentication attempts.
	 * }
	 */
	private static function generate_otp( $user ) {
		if ( ! self::is_otp_enabled( $user ) ) {
			return null;
		}
		$code = self::get_random_otp_code();
		$hash = \wp_generate_password( 60, false, false );

		/** This filter is documented in wp-includes/pluggable.php */
		if ( \apply_filters( 'send_auth_cookies', true ) ) {
			/** Subtract 1 minute from the OTP hash cookie expiration. */
			$expiration = time() + self::get_token_expiration_period() - MINUTE_IN_SECONDS;

			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
			setcookie( self::OTP_HASH_COOKIE, $hash, $expiration, COOKIEPATH, COOKIE_DOMAIN, true );
		}

		return [
			'code'     => $code,
			'hash'     => $hash,
			'attempts' => 0,
		];
	}

	/**
	 * Generate magic link token.
	 *
	 * @param \WP_User $user User to generate the magic link token for.
	 *
	 * @return array|\WP_Error {
	 *   Magic link token data.
	 *
	 *   @type string     $token  The token.
	 *   @type string     $client Client hash.
	 *   @type string     $time   Token creation time.
	 *   @type array|null $otp    The OTP data or null if unavailable.
	 * }
	 */
	public static function generate_token( $user ) {
		if ( ! self::can_magic_link( $user->ID ) ) {
			return new \WP_Error( 'newspack_magic_link_invalid_user', __( 'Invalid user.', 'newspack-plugin' ) );
		}

		$now    = time();
		$tokens = \get_user_meta( $user->ID, self::TOKENS_META, true );
		if ( empty( $tokens ) ) {
			$tokens = [];
		}

		$expire = $now - self::get_token_expiration_period();
		if ( ! empty( $tokens ) ) {

			/**
			 * Filters the magic link rate interval.
			 *
			 * @param int $rate_interval Magic link rate interval.
			 */
			$rate_interval = apply_filters( 'newspack_magic_link_rate_interval', self::RATE_INTERVAL );

			/** Limit maximum tokens to 5. */
			$tokens = array_slice( $tokens, -4, 4 );
			foreach ( $tokens as $index => $token_data ) {
				/** Clear expired tokens. */
				if ( $token_data['time'] < $expire ) {
					unset( $tokens[ $index ] );
				}
				/** Rate limit token generation. */
				if ( $token_data['time'] + $rate_interval > $now ) {
					return new \WP_Error( 'rate_limit_exceeded', __( 'Please wait a minute before requesting another authorization code.', 'newspack-plugin' ) );
				}
			}
			$tokens = array_values( $tokens );
		}

		/** Generate the new token. */
		$token       = \wp_generate_password( 60, false, false );
		$client_hash = self::get_client_hash( $user, true );
		$token_data  = [
			'token'  => $token,
			'client' => ! empty( $client_hash ) ? $client_hash : '',
			'time'   => $now,
			'otp'    => self::generate_otp( $user ),
		];
		$tokens[]    = $token_data;
		\update_user_meta( $user->ID, self::TOKENS_META, $tokens );
		return $token_data;
	}

	/**
	 * Generate secret.
	 *
	 * @param \WP_User $user User to generate the secret for.
	 *
	 * @return string
	 */
	public static function generate_secret( $user ) {
		$secret = \get_user_meta( $user->ID, self::USER_SECRET_META, true );
		if ( ! empty( $secret ) ) {
			return $secret;
		}
		$secret = wp_hash( $user->user_email, 'auth', 'sha256' );
		\update_user_meta( $user->ID, self::USER_SECRET_META, $secret );
		return $secret;
	}

	/**
	 * Restrict a magic-link base URL to the site's own origin.
	 *
	 * The base becomes the reader's authentication link, so it must resolve to
	 * the site itself. Core's wp_validate_redirect does the parse-hardening — it
	 * rejects mailto:/javascript: and other schemeful-but-host-less URLs,
	 * protocol-relative //host bases, and backslash authorities a browser would
	 * read as a host. On top of that, this re-checks the FULL origin (scheme,
	 * host, port) against home_url(), which is stricter than wp_validate_redirect
	 * in two ways that matter here: it does not inherit the platform-wide
	 * allowed_redirect_hosts list (which other flows populate for browser
	 * navigation, e.g. donation checkout — a broader allowance than an
	 * authentication link should take), and it pins the scheme, so an http://
	 * base cannot downgrade an https link.
	 *
	 * @param string $url Candidate base URL.
	 * @return string An absolute same-origin base, or home_url() when $url is off-origin or empty.
	 */
	private static function restrict_redirect_to_origin( $url ) {
		// A non-string base (a wp_parse_url() array reaching a caller with
		// neither a redirect_url nor a Referer) would fatal inside
		// wp_validate_redirect()'s trim(). Normalising here rather than at each
		// entry point is what makes the fail-closed guarantee above uniform:
		// both builders funnel through this helper, only one used to guard.
		if ( ! \is_string( $url ) ) {
			$url = '';
		}

		if ( empty( $url ) ) {
			return \home_url();
		}

		// Core parser-hardening. An empty fallback lets us distinguish rejection
		// (mailto:, javascript:, //host, backslash authorities, malformed) from a
		// value we then origin-check ourselves.
		$candidate = \wp_validate_redirect( $url, '' );
		if ( empty( $candidate ) ) {
			return \home_url();
		}

		$target = \wp_parse_url( $candidate );

		// wp_parse_url() returns false on a malformed URL. wp_validate_redirect()
		// should already have rejected anything that would reach this point
		// malformed, but this is a security helper, so its fail-closed guarantee
		// must hold even if that upstream assumption ever changes.
		if ( false === $target ) {
			return \home_url();
		}

		$home = \wp_parse_url( \home_url() );

		// A host-less result is a same-site path; wp_validate_redirect has already
		// rejected the protocol-relative and backslash shapes that only look
		// path-like. Anything carrying a host has to match ours exactly.
		if ( ! empty( $target['host'] )
			&& self::url_origin( $target, $home['scheme'] ) !== self::url_origin( $home, $home['scheme'] ) ) {
			return \home_url();
		}

		// Rebuild from the path onward instead of returning the candidate as it
		// arrived. Three things fall out of that: the result is absolute, which
		// matters because this value is emailed and a relative URL has nothing
		// to resolve against in a mail client; any user:pass segment is dropped,
		// which the origin comparison reads past; and the port is spelled the
		// way home_url() spells it.
		$path = isset( $target['path'] ) ? $target['path'] : '';
		if ( isset( $target['query'] ) ) {
			$path .= '?' . $target['query'];
		}
		if ( isset( $target['fragment'] ) ) {
			$path .= '#' . $target['fragment'];
		}

		return \home_url( $path );
	}

	/**
	 * Build a comparable scheme://host:port origin from wp_parse_url() parts.
	 *
	 * A URL that spells out its scheme's default port is the same origin as one
	 * that omits it, so `https://example.org:443` must not compare unequal to
	 * `https://example.org` and send a legitimate destination to the home page.
	 *
	 * @param array  $parts          Output of wp_parse_url().
	 * @param string $default_scheme Scheme to assume when the URL omits one.
	 * @return string Normalised origin.
	 */
	private static function url_origin( $parts, $default_scheme ) {
		$scheme = \strtolower( isset( $parts['scheme'] ) ? $parts['scheme'] : $default_scheme );
		$host   = \strtolower( isset( $parts['host'] ) ? $parts['host'] : '' );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : null;

		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = null;
		}

		return $scheme . '://' . $host . ( null !== $port ? ':' . $port : '' );
	}

	/**
	 * Check for active magic link tokens.
	 *
	 * @param \WP_User $user User to check the active magic link token for.
	 *
	 * @return bool|\WP_Error
	 */
	public static function has_active_token( $user ) {
		if ( ! self::can_magic_link( $user->ID ) ) {
			return new \WP_Error( 'newspack_magic_link_invalid_user', __( 'Invalid user.', 'newspack-plugin' ) );
		}

		// If an OTP hash cookie is not set, ignore any active tokens.
		if ( ! isset( $_COOKIE[ self::OTP_HASH_COOKIE ] ) ) {
			return false;
		}

		$now    = time();
		$tokens = \get_user_meta( $user->ID, self::TOKENS_META, true );

		$expire = $now - self::get_token_expiration_period();
		if ( ! empty( $tokens ) ) {
			foreach ( $tokens as $index => $token_data ) {
				/** Clear expired tokens. */
				if ( $token_data['time'] < $expire ) {
					unset( $tokens[ $index ] );
				}
			}
		}

		if ( empty( $tokens ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Generate a magic link.
	 *
	 * @param \WP_User $user User to generate the magic link for.
	 * @param string   $url  Destination url. Default is home_url(). Must be
	 *                       same-origin; an off-origin value is silently replaced
	 *                       by home_url(). A cross-domain destination is still
	 *                       supported after sign-in, as a `redirect` query
	 *                       parameter inside the same-site link.
	 *
	 * @return string|\WP_Error Magic link url or WP_Error if token generation failed.
	 */
	public static function generate_url( $user, $url = '' ) {
		$token_data = self::generate_token( $user );

		if ( \is_wp_error( $token_data ) ) {
			return $token_data;
		}

		return \add_query_arg(
			[
				'action' => self::AUTH_ACTION,
				'token'  => $token_data['token'],
				'secret' => self::generate_secret( $user ),
			],
			self::restrict_redirect_to_origin( $url )
		);
	}

	/**
	 * Send magic link email to reader.
	 *
	 * @param \WP_User $user        User to send the magic link to.
	 * @param string   $redirect_to Which page to redirect the reader after
	 *                              authenticating. Must be same-origin; an
	 *                              off-origin value is silently replaced by
	 *                              home_url().
	 * @param boolean  $use_otp     Whether to attempt the use of OTP.
	 *
	 * @return bool|\WP_Error Whether the email was sent or WP_Error if sending failed.
	 */
	public static function send_email( $user, $redirect_to = '', $use_otp = true ) {
		// Send reminder to non-reader accounts to use standard WP login.
		if ( ! Reader_Activation::is_user_reader( $user ) ) {
			return Reader_Activation::send_non_reader_login_reminder( $user );
		}
		$token_data = self::generate_token( $user );
		if ( \is_wp_error( $token_data ) ) {
			return $token_data;
		}

		$key = \get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$url = \add_query_arg(
			[
				'action' => self::AUTH_ACTION,
				'token'  => $token_data['token'],
				'secret' => self::generate_secret( $user ),
			],
			self::restrict_redirect_to_origin( $redirect_to )
		);
		$email_type         = 'MAGIC_LINK';
		$email_placeholders = [
			[
				'template' => '*MAGIC_LINK_URL*',
				'value'    => $url,
			],
			[
				'template' => '*SET_PASSWORD_LINK*',
				'value'    => Emails::get_password_reset_url( $user, $key ),
			],
		];
		if ( $use_otp && ! empty( $token_data['otp'] ) ) {
			$email_type           = 'OTP_AUTH';
			$email_placeholders[] = [
				'template' => '*MAGIC_LINK_OTP*',
				'value'    => self::get_otp_code_html( $token_data['otp']['code'] ),
			];
		}

		/**
		 * Filters the email config name for magic link/OTP authentication emails.
		 * Allows overriding the email template used based on the current context.
		 *
		 * @param string   $email_config_name The email config name (e.g., 'reader-activation-otp-authentication').
		 * @param string   $email_type        The email type key (e.g., 'OTP_AUTH', 'MAGIC_LINK').
		 * @param \WP_User $user              The user receiving the email.
		 * @param string   $redirect_to       The redirect URL after authentication.
		 * @param array    $token_data        The token data including OTP information.
		 */
		$email_config_name = \apply_filters(
			'newspack_magic_link_email_config',
			Reader_Activation_Emails::EMAIL_TYPES[ $email_type ],
			$email_type,
			$user,
			$redirect_to,
			$token_data
		);

		return Emails::send_email( $email_config_name, $user->user_email, $email_placeholders );
	}

	/**
	 * Verify and returns the valid token given a user, token and client.
	 *
	 * This method cleans up expired tokens and returns the token data for
	 * immediate use.
	 *
	 * @param int    $user_id User ID.
	 * @param string $client  Client hash.
	 * @param string $token   Token to verify.
	 *
	 * @return array|\WP_Error {
	 *   Token data.
	 *
	 *   @type string     $token  The token.
	 *   @type string     $client Client hash.
	 *   @type string     $time   Token creation time.
	 *   @type array|null $otp    The OTP data or null if unavailable.
	 * }
	 */
	public static function validate_token( $user_id, $client, $token ) {
		$errors = new \WP_Error();
		$user   = \get_user_by( 'id', $user_id );

		if ( ! $user ) {
			$errors->add( 'invalid_user', __( 'User not found.', 'newspack-plugin' ) );
		} elseif ( ! self::can_magic_link( $user->ID ) ) {
			$errors->add( 'invalid_user_type', __( 'Not allowed for this user', 'newspack-plugin' ) );
		} else {
			$tokens = \get_user_meta( $user->ID, self::TOKENS_META, true );
			if ( empty( $tokens ) || empty( $token ) ) {
				$errors->add( 'invalid_token', __( 'Invalid token.', 'newspack-plugin' ) );
			}
		}

		$valid_token = false;

		if ( $errors->has_errors() ) {
			return $errors;
		}

		$expire = time() - self::get_token_expiration_period();

		foreach ( $tokens as $index => $token_data ) {
			if ( $token_data['time'] < $expire ) {
				unset( $tokens[ $index ] );

			} elseif ( hash_equals( (string) ( $token_data['token'] ?? '' ), (string) $token ) ) {
				$valid_token = $token_data;

				/** If token data has a client hash, it must be equal to the user's. */
				if ( ! empty( $token_data['client'] ) && $token_data['client'] !== $client ) {
					$errors->add( 'invalid_client', __( 'Invalid client.', 'newspack-plugin' ) );
				}

				unset( $tokens[ $index ] );
				break;
			}
		}

		if ( empty( $valid_token ) ) {
			$errors->add( 'invalid_token', __( 'Invalid token.', 'newspack-plugin' ) );
		}
		self::clear_token_cookies();

		$tokens = array_values( $tokens );
		\update_user_meta( $user->ID, self::TOKENS_META, $tokens );

		return $errors->has_errors() ? $errors : $valid_token;
	}

	/**
	 * Verify and returns the valid token given a user and an OTP hash and code.
	 *
	 * This method cleans up expired tokens and returns the token data for
	 * immediate use.
	 *
	 * @param int    $user_id User ID.
	 * @param string $hash    OTP hash.
	 * @param string $code    OTP code. Anything but digits is ignored, so a code pasted with a space or a dash still matches.
	 *
	 * @return array|\WP_Error {
	 *   Token data.
	 *
	 *   @type string     $token  The token.
	 *   @type string     $client Client hash.
	 *   @type string     $time   Token creation time.
	 *   @type array|null $otp    The OTP data or null if unavailable.
	 * }
	 */
	public static function validate_otp( $user_id, $hash, $code ) {
		$code   = preg_replace( '/\D/', '', (string) $code );
		$errors = new \WP_Error();
		$user   = \get_user_by( 'id', $user_id );

		if ( ! $user ) {
			$errors->add( 'invalid_user', __( 'User not found.', 'newspack-plugin' ) );
		} elseif ( ! self::can_magic_link( $user->ID ) ) {
			$errors->add( 'invalid_user_type', __( 'Not allowed for this user', 'newspack-plugin' ) );
		} elseif ( ! self::is_otp_enabled( $user ) ) {
			$errors->add( 'invalid_otp', __( 'OTP is not enabled.', 'newspack-plugin' ) );
		} else {
			$tokens = \get_user_meta( $user->ID, self::TOKENS_META, true );
			if ( empty( $tokens ) || empty( $hash ) ) {
				$errors->add( 'invalid_hash', __( 'Invalid hash.', 'newspack-plugin' ) );
			} elseif ( empty( $code ) ) {
				$errors->add( 'invalid_otp', __( 'Invalid OTP.', 'newspack-plugin' ) );
			}
		}

		$valid_token = false;

		if ( $errors->has_errors() ) {
			return $errors;
		}

		$expire = time() - self::get_token_expiration_period();

		foreach ( $tokens as $index => $token_data ) {
			if ( $token_data['time'] < $expire ) {
				unset( $tokens[ $index ] );

			} elseif ( ! empty( $token_data['otp'] ) && hash_equals( (string) ( $token_data['otp']['hash'] ?? '' ), (string) $hash ) ) {
				$valid_token = $token_data;

				if ( hash_equals( (string) ( $token_data['otp']['code'] ?? '' ), (string) $code ) ) {
					unset( $tokens[ $index ] );
					self::clear_token_cookies();
				} else {
					// Handle OTP attempts from given hash.
					$tokens[ $index ]['otp']['attempts']++;
					if ( $token_data['otp']['attempts'] >= self::OTP_MAX_ATTEMPTS ) {
						$errors->add( 'max_otp_attempts', __( 'Maximum OTP attempts reached.', 'newspack-plugin' ) );
						unset( $tokens[ $index ] );
						self::clear_token_cookies();
					}
					$errors->add( 'invalid_otp', __( 'Invalid OTP.', 'newspack-plugin' ) );
				}
				break;
			}
		}

		if ( empty( $valid_token ) ) {
			$errors->add( 'invalid_hash', __( 'Invalid hash.', 'newspack-plugin' ) );
		}

		$tokens = array_values( $tokens );
		\update_user_meta( $user->ID, self::TOKENS_META, $tokens );

		return $errors->has_errors() ? $errors : $valid_token;
	}

	/**
	 * Handle a reader authentication attempt using magic link token.
	 *
	 * @param int    $user_id           User ID.
	 * @param string $token_or_otp_hash Either token or OTP hash. OTP hash will
	 *                                  be used if $otp_code is provided.
	 * @param string $otp_code          OTP code to authenticate.
	 *
	 * @return bool|\WP_Error Whether the user was authenticated or WP_Error.
	 */
	private static function authenticate( $user_id, $token_or_otp_hash, $otp_code = null ) {
		$token    = '';
		$otp_hash = '';
		if ( ! empty( $otp_code ) ) {
			$otp_hash = $token_or_otp_hash;
		} else {
			$token = $token_or_otp_hash;
		}

		/** Refresh reader session if same reader is already authenticated. */
		if ( \is_user_logged_in() && \get_current_user_id() !== $user_id ) {
			return false;
		}

		$user = \get_user_by( 'id', $user_id );

		if ( ! $user ) {
			return new \WP_Error( 'invalid_user', __( 'User not found.', 'newspack-plugin' ) );
		}

		if ( ! empty( $otp_hash ) ) {
			if ( ! self::is_otp_enabled( $user ) ) {
				return new \WP_Error( 'invalid_otp', __( 'OTP is not enabled.', 'newspack-plugin' ) );
			}
			$token_data = self::validate_otp( $user_id, $otp_hash, $otp_code );
		} else {
			$client_hash = self::get_client_hash( $user );
			$token_data  = self::validate_token( $user_id, $client_hash, $token );
		}

		if ( empty( $token_data ) ) {
			return false;
		}

		if ( \is_wp_error( $token_data ) ) {
			return $token_data;
		}

		// Authenticate the reader.
		Reader_Activation::set_current_reader( $user->ID );

		/**
		 * Fires after a reader has been authenticated via magic link.
		 *
		 * @param \WP_User $user User that has been authenticated.
		 */
		do_action( 'newspack_magic_link_authenticated', $user );

		return true;
	}

	/**
	 * Process magic link token from request.
	 */
	public static function process_token_request() {
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET[ self::AUTH_ACTION_RESULT ] ) && 0 === \absint( $_GET[ self::AUTH_ACTION_RESULT ] ) ) {
			\add_action(
				'after_header',
				function () {
					?>
					<div class="newspack-ui newspack-magic-link-error">
						<div class="wrapper">
							<div class="newspack-ui__notice newspack-ui__notice--error newspack-ui__spacing-top--5 newspack-ui__spacing-bottom--0" role="alert">
								<?php Newspack_UI::print_notice_icon( 'error' ); ?>
								<div>
									<p><?php \esc_html_e( 'We were not able to authenticate your account. Please try logging in again.', 'newspack-plugin' ); ?></p>
								</div>
							</div>
						</div>
					</div>
					<?php
				},
				1
			);
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['action'] ) || self::AUTH_ACTION !== $_GET['action'] ) {
			return;
		}
		$errored = false;
		$user    = false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['token'] ) || ! isset( $_GET['secret'] ) ) {
			$errored = true;
		}
		if ( ! $errored ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$secret = filter_input( INPUT_GET, 'secret', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
			if ( $secret ) {
				$user_query = new \WP_User_Query(
					[
						'meta_key'    => self::USER_SECRET_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value'  => $secret, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						'number'      => 1,
						'count_total' => false,
					]
				);
				$users      = $user_query->get_results();
				if ( empty( $users ) ) {
					$errored = true;
				} else {
					$user = $users[0];
				}
			} else {
				$errored = true;
			}
		}
		$authenticated = false;
		if ( ! $errored && ! empty( $user ) ) {
			$token         = \sanitize_text_field( \wp_unslash( $_GET['token'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$authenticated = self::authenticate( $user->ID, $token );
		}
		$query_args = [ self::AUTH_ACTION_RESULT => true === $authenticated ? '1' : '0' ];
		foreach ( self::ACCEPTED_PARAMS as $param ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET[ $param ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$query_args[ $param ] = \sanitize_text_field( \wp_unslash( $_GET[ $param ] ) );
			}
		}
		$query_args = array_merge( $query_args, Renewal_Payment_Link::get_link_args( \wp_unslash( $_GET ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$redirect   = \sanitize_url( \wp_unslash( $_GET['redirect'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$redirect   = \wp_validate_redirect(
			\add_query_arg( $query_args, $redirect ),
			\remove_query_arg( [ 'action', 'secret', 'token' ] )
		);
		\wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Send JSON response to an OTP authentication request.
	 *
	 * @param string $message Message to display to the user.
	 * @param bool   $success Whether the request was successful.
	 * @param array  $data    Optional data to send.
	 */
	private static function send_otp_request_response( $message = '', $success = false, $data = [] ) {
		if ( ! \wp_is_json_request() ) {
			\wp_die( \esc_html__( 'Unsupported request method', 'newspack-plugin' ) );
		}
		\wp_send_json(
			[
				'message' => $message,
				'success' => (bool) $success,
				'data'    => $data,
			],
			$success ? 200 : 400
		);
	}

	/**
	 * Process OTP request.
	 */
	public static function process_otp_request() {
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}
		// Allow logged-in unverified readers to verify via OTP.
		if ( \is_user_logged_in() ) {
			$current_user = \wp_get_current_user();
			if ( ! Reader_Activation::is_user_reader( $current_user ) || Reader_Activation::is_reader_verified( $current_user ) ) {
				return;
			}
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['action'] ) || self::OTP_AUTH_ACTION !== $_POST['action'] ) {
			return;
		}
		$hash  = isset( $_POST['hash'] ) ? \sanitize_text_field( \wp_unslash( $_POST['hash'] ) ) : '';
		$code  = isset( $_POST['code'] ) ? \sanitize_text_field( \wp_unslash( $_POST['code'] ) ) : '';
		$email = isset( $_POST['email'] ) ? \sanitize_email( $_POST['email'] ) : '';
		// phpcs:enable

		if ( ! \wp_is_json_request() ) {
			\wp_die( \esc_html__( 'Unsupported request method', 'newspack-plugin' ) );
		}

		if ( empty( $hash ) || empty( $code ) || empty( $email ) ) {
			return self::send_otp_request_response( __( 'Missing required parameters', 'newspack-plugin' ), false );
		}

		$user = \get_user_by( 'email', $email );
		if ( ! $user ) {
			return self::send_otp_request_response( __( 'Invalid user', 'newspack-plugin' ), false );
		}
		if ( ! self::is_otp_enabled( $user ) ) {
			return;
		}

		$authenticated = self::authenticate( $user->ID, $hash, $code );

		if ( is_wp_error( $authenticated ) ) {
			if ( 'max_otp_attempts' === $authenticated->get_error_code() ) {
				return self::send_otp_request_response( __( "You've reached the maximum attempts for this code, try again.", 'newspack-plugin' ), false, [ 'expired' => true ] );
			}
			if ( 'invalid_otp' === $authenticated->get_error_code() ) {
				return self::send_otp_request_response( __( "That code isn't right.", 'newspack-plugin' ), false, [ 'invalid_code' => true ] );
			}
		}

		if ( true !== $authenticated ) {
			return self::send_otp_request_response( __( 'Unable to authenticate, try again.', 'newspack-plugin' ), false, [ 'expired' => true ] );
		}

		/**
		 * Filters the metadata to be saved for a reader logged in via OTP.
		 *
		 * @param array  $metadata Metadata.
		 * @param string $email    Email address of the reader.
		 */
		$metadata = apply_filters(
			'newspack_otp_login_metadata',
			[
				'login_method' => 'otp',
			],
			$email
		);

		$data = [
			'email'         => $email,
			'existing_user' => true,
			'metadata'      => $metadata,
			'verified'      => Reader_Activation::is_reader_verified( $user ),
		];

		return self::send_otp_request_response( __( 'Login successful!', 'newspack-plugin' ), true, $data );
	}

	/**
	 * WP CLI Commands.
	 */
	public static function wp_cli() {
		if ( ! defined( 'WP_CLI' ) ) {
			return;
		}
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}

		/**
		 * Sends a magic link to a reader.
		 *
		 * ## OPTIONS
		 *
		 * <email_or_id>
		 * : The email address or user ID of the reader.
		 *
		 * ## EXAMPLES
		 *
		 *     wp newspack magic-link send 12
		 *     wp newspack magic-link send john@doe.com
		 *
		 * @when after_wp_load
		 */
		$send = function( $args, $assoc_args ) {
			if ( ! isset( $args[0] ) ) {
				\WP_CLI::error( 'Please provide a user email or ID.' );
			}
			$id_or_email = $args[0];

			if ( \absint( $id_or_email ) ) {
				$user = \get_user_by( 'id', $id_or_email );
			} else {
				$user = \get_user_by( 'email', $id_or_email );
			}

			if ( ! $user || \is_wp_error( $user ) ) {
				\WP_CLI::error( __( 'User not found.', 'newspack-plugin' ) );
			}

			$result = self::send_email( $user );

			if ( \is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}

			// translators: %s is the email address of the user.
			\WP_CLI::success( sprintf( __( 'Email sent to %s.', 'newspack-plugin' ), $user->user_email ) );
		};
		\WP_CLI::add_command(
			'newspack magic-link send',
			$send,
			[
				'shortdesc' => __( 'Send a magic link to a reader.', 'newspack-plugin' ),
			]
		);
	}

	/**
	 * Get url for an admin action.
	 *
	 * @param string $action  Which admin action get the URL for.
	 * @param int    $user_id User to get the URL for.
	 *
	 * @return string Admin URL to perform an admin action. Built from the current
	 *                request, so callers must escape it with esc_url() when
	 *                rendering it into markup.
	 */
	private static function get_admin_action_url( $action, $user_id ) {
		if ( ! \is_admin() ) {
			return '';
		}
		if ( ! isset( self::ADMIN_ACTIONS[ $action ] ) ) {
			return '';
		}
		$admin_action = self::ADMIN_ACTIONS[ $action ];
		return \add_query_arg(
			[
				'action'   => $admin_action,
				'uid'      => $user_id,
				'_wpnonce' => \wp_create_nonce( $admin_action ),
			]
		);
	}

	/**
	 * Adds magic link send action to user row actions.
	 *
	 * @param string[] $actions User row actions.
	 * @param \WP_User $user    User object.
	 *
	 * @return string[] User row actions.
	 */
	public static function user_row_actions( $actions, $user ) {
		if ( ! Reader_Activation::is_enabled() ) {
			return $actions;
		}
		if ( self::can_magic_link( $user->ID ) && \current_user_can( 'edit_user', $user->ID ) ) {
			$url                                 = self::get_admin_action_url( 'send', $user->ID );
			$actions['newspack-magic-link-send'] = '<a href="' . \esc_url( $url ) . '">' . \esc_html__( 'Send authentication link', 'newspack-plugin' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Process admin action request.
	 */
	public static function process_admin_action() {
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}

		$actions = self::ADMIN_ACTIONS;

		/** Add notice if admin action was successful. */
		if ( isset( $_GET['update'] ) && in_array( $_GET['update'], $actions, true ) ) {
			$update  = \sanitize_text_field( \wp_unslash( $_GET['update'] ) );
			$message = '';
			switch ( $update ) {
				case $actions['send']:
					$message = __( 'Authentication link sent.', 'newspack-plugin' );
					break;
				case $actions['clear']:
					$message = __( 'All authentication link tokens were removed.', 'newspack-plugin' );
					break;
				case $actions['disable']:
					$message = __( 'Authentication links are now disabled.', 'newspack-plugin' );
					break;
				case $actions['enable']:
					$message = __( 'Authentication links are now enabled.', 'newspack-plugin' );
					break;
			}
			if ( ! empty( $message ) ) {
				\add_action(
					'admin_notices',
					function() use ( $message ) {
						?>
						<div id="message" class="updated notice is-dismissible"><p><?php echo \esc_html( $message ); ?></p></div>
						<?php
					}
				);
			}
		}

		if ( ! isset( $_GET['action'] ) || ! in_array( $_GET['action'], $actions, true ) ) {
			return;
		}

		$action = \sanitize_text_field( \wp_unslash( $_GET['action'] ) );

		if ( ! isset( $_GET['uid'] ) ) {
			\wp_die( \esc_html__( 'Invalid request.', 'newspack-plugin' ) );
		}

		if ( ! \check_admin_referer( $action ) ) {
			\wp_die( \esc_html__( 'Invalid request.', 'newspack-plugin' ) );
		}

		$user_id = \absint( \wp_unslash( $_GET['uid'] ) );

		if ( ! \current_user_can( 'edit_user', $user_id ) ) {
			\wp_die( \esc_html__( 'You do not have permission to do that.', 'newspack-plugin' ) );
		}

		$user = \get_user_by( 'id', $user_id );

		if ( ! $user || \is_wp_error( $user ) ) {
			\wp_die( \esc_html__( 'User not found.', 'newspack-plugin' ) );
		}

		switch ( $action ) {
			case $actions['send']:
				$result = self::send_email( $user );
				if ( \is_wp_error( $result ) ) {
					\wp_die( $result ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				break;
			case $actions['clear']:
				self::clear_user_tokens( $user );
				break;
			case $actions['disable']:
				self::clear_user_tokens( $user );
				\update_user_meta( $user_id, self::DISABLED_META, true );
				break;
			case $actions['enable']:
				\delete_user_meta( $user_id, self::DISABLED_META );
				break;
		}

		$redirect = \add_query_arg( [ 'update' => $action ], \remove_query_arg( [ 'action', 'uid', '_wpnonce' ] ) );
		\wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Magic link management for the user profile editor page.
	 *
	 * @param WP_User $user The current WP_User object.
	 */
	public static function edit_user_profile( $user ) {
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}

		if ( ! Reader_Activation::is_user_reader( $user ) ) {
			return;
		}

		$disabled = (bool) \get_user_meta( $user->ID, self::DISABLED_META, true );
		?>
		<div class="newspack-magic-link-management">
			<h2><?php _e( 'Passwordless Authentication Management', 'newspack-plugin' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr id="newspack-magic-link-support">
					<th><label><?php _e( 'Authentication Link Support', 'newspack-plugin' ); ?></label></th>
					<td>
						<?php if ( $disabled ) : ?>
							<a class="button" href="<?php echo \esc_url( self::get_admin_action_url( 'enable', $user->ID ) ); ?>"><?php _e( 'Enable Authentication Links' ); ?></a>
						<?php else : ?>
							<a class="button" href="<?php echo \esc_url( self::get_admin_action_url( 'disable', $user->ID ) ); ?>"><?php _e( 'Disable Authentication Links' ); ?></a>
						<?php endif; ?>
						<p class="description">
								<?php
								printf(
									/* translators: %1$s: Disabled or enabled. %2$s: User's display name. */
									\esc_html__( 'Authentication links support is currently %1$s for %2$s.', 'newspack-plugin' ),
									$disabled ? \esc_html__( 'disabled', 'newspack-plugin' ) : \esc_html__( 'enabled', 'newspack-plugin' ),
									\esc_html( $user->display_name )
								);
								?>
							</p>
					</td>
				</tr>
				<?php if ( ! $disabled ) : ?>
					<tr id="newspack-magic-link-send">
						<th><label><?php _e( 'Send Authentication Link', 'newspack-plugin' ); ?></label></th>
						<td>
							<a class="button" href="<?php echo \esc_url( self::get_admin_action_url( 'send', $user->ID ) ); ?>"><?php _e( 'Send Authentication Link' ); ?></a>
							<p class="description">
								<?php
								printf(
									/* translators: %1$s: User's display name. %2$d is the expiration period in minutes. */
									\esc_html__( 'Generate and send a new link to %1$s, which will authenticate them instantly. The link will be valid for %2$d minutes after its creation.', 'newspack-plugin' ),
									\esc_html( $user->display_name ),
									\esc_html( \absint( self::get_token_expiration_period() ) / MINUTE_IN_SECONDS )
								);
								?>
							</p>
						</td>
					</tr>
					<tr id="newspack-magic-link-clear">
						<th><label><?php _e( 'Clear All Tokens', 'newspack-plugin' ); ?></label></th>
						<td>
							<a class="button" href="<?php echo \esc_url( self::get_admin_action_url( 'clear', $user->ID ) ); ?>"><?php _e( 'Clear All Tokens' ); ?></a>
							<p class="description">
								<?php
								printf(
									/* translators: %s: User's display name. */
									\esc_html__( 'Clear all existing authentication link tokens for %s.', 'newspack-plugin' ),
									\esc_html( $user->display_name )
								);
								?>
							</p>
						</td>
					</tr>
				<?php endif; ?>
			</table>
		</div>
		<?php
	}

	/**
	 * Replace Newspack Newsletters verification email with a magic link.
	 *
	 * @param array    $email Email arguments. {
	 *   Used to build wp_mail().
	 *
	 *   @type string $to      The intended recipient - New user email address.
	 *   @type string $subject The subject of the email.
	 *   @type string $message The body of the email.
	 *   @type string $headers The headers of the email.
	 * }
	 * @param \WP_User $user  User to send the magic link to.
	 * @param string   $url   Magic link url.
	 *
	 * @return array Modified email arguments.
	 */
	public static function newsletters_email_verification_email( $email, $user, $url ) {
		if ( ! self::can_magic_link( $user->ID ) ) {
			return $email;
		}
		$token_data = self::generate_token( $user );
		if ( \is_wp_error( $token_data ) ) {
			return $email;
		}
		$verification_url   = \add_query_arg(
			[
				'action'   => self::AUTH_ACTION,
				'secret'   => self::generate_secret( $user ),
				'token'    => $token_data['token'],
				'redirect' => urlencode( $url ),
			],
			\home_url()
		);
		$email['message']   = Emails::get_email_payload(
			Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'],
			[
				[
					'template' => '*VERIFICATION_URL*',
					'value'    => $verification_url,
				],
			]
		);
		$email['headers'][] = 'Content-Type: text/html; charset=UTF-8';
		return $email;
	}
}
Magic_Link::init();
