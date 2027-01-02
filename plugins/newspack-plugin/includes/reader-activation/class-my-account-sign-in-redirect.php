<?php
/**
 * Sends signed-out readers from My Account to the sign-in modal, and signed-in
 * readers who still need to verify their email to its verification step.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * A signed-out reader who asks for My Account signs in through the modal on
 * the homepage, and a signed-in reader who must verify their email does so
 * there. Either way the modal returns them to the account page they asked for.
 */
final class My_Account_Sign_In_Redirect {
	/**
	 * Query argument that carries the requested account URL to the homepage.
	 * The auth form reads it as the page to return to after signing in.
	 */
	const RETURN_PARAM = 'redirect';

	/**
	 * URL fragment that opens the sign-in modal on page load.
	 */
	const MODAL_HASH = 'signin_modal';

	/**
	 * URL fragment that opens the modal on its email verification step for a
	 * signed-in reader who has not verified their email.
	 */
	const VERIFY_MODAL_HASH = 'verify_modal';

	/**
	 * Endpoints that keep My Account as it is.
	 */
	const SIGNED_OUT_ENDPOINTS = [ 'lost-password', 'customer-logout' ];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_reader' ], 20 );
		\add_filter( 'wp_robots', [ __CLASS__, 'add_noindex' ] );
		\add_action( 'wp_body_open', [ __CLASS__, 'render_noscript_link' ] );
	}

	/**
	 * Whether signed-out readers sign in through the Audience Management modal
	 * instead of on My Account.
	 *
	 * The modal must render, and My Account must use Newspack's own (v1)
	 * templates.
	 *
	 * @return bool
	 */
	public static function signs_in_with_modal(): bool {
		if ( ! Reader_Activation::should_render_auth_modal() ) {
			return false;
		}
		if ( ! My_Account::woocommerce_owns_shell() ) {
			return true;
		}
		return \class_exists( 'Newspack\WooCommerce_My_Account' ) && version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' );
	}

	/**
	 * Whether the signed-in reader must verify their email before My Account
	 * shows them anything but the verification prompt.
	 *
	 * @return bool
	 */
	public static function reader_must_verify(): bool {
		return \is_user_logged_in()
			&& \class_exists( 'Newspack\WooCommerce_My_Account' )
			&& WooCommerce_My_Account::is_account_locked_for_user( \get_current_user_id() );
	}

	/**
	 * Whether the request is for the My Account page itself.
	 *
	 * WooCommerce's is_account_page() is also true on any page that carries the
	 * account shortcode, which is not where a reader asks for their account.
	 *
	 * @return bool
	 */
	public static function is_account_page_request(): bool {
		if ( My_Account::woocommerce_owns_shell() ) {
			return \function_exists( 'wc_get_page_id' ) && \is_page( \wc_get_page_id( 'myaccount' ) );
		}
		return My_Account::is_account_page();
	}

	/**
	 * Get the endpoint slug of the account page being viewed.
	 *
	 * My_Account::get_current_endpoint() knows only the native shell's
	 * endpoints, so this asks WooCommerce when it renders the account page.
	 *
	 * @return string Endpoint slug, or '' for the account root.
	 */
	private static function get_requested_endpoint(): string {
		if ( My_Account::woocommerce_owns_shell() && \function_exists( 'WC' ) ) {
			return (string) \WC()->query->get_current_endpoint();
		}
		return My_Account::get_current_endpoint();
	}

	/**
	 * Get the URL of the account page or endpoint being viewed.
	 *
	 * @return string URL, or '' if the account page is not set.
	 */
	private static function get_requested_url(): string {
		$endpoint = self::get_requested_endpoint();
		if ( '' === $endpoint ) {
			return My_Account::get_endpoint_url();
		}
		return My_Account::get_endpoint_url( $endpoint, (string) \get_query_var( $endpoint ) );
	}

	/**
	 * Get the URL of the account endpoint being viewed, to return a reader to once they sign in.
	 *
	 * @return string The URL, or '' on the account root and on the endpoints a signed-out reader uses.
	 */
	public static function get_requested_endpoint_url(): string {
		$endpoint = self::get_requested_endpoint();
		if ( '' === $endpoint || in_array( $endpoint, self::get_signed_out_endpoints(), true ) ) {
			return '';
		}
		$url = self::get_requested_url();
		return self::is_account_url( $url ) ? $url : '';
	}

	/**
	 * Get the endpoints that keep My Account as it is.
	 *
	 * @return string[]
	 */
	private static function get_signed_out_endpoints(): array {
		$endpoints = self::SIGNED_OUT_ENDPOINTS;
		if ( \class_exists( 'Newspack\Group_Subscription_Teams_Invite' ) ) {
			$endpoints[] = Group_Subscription_Teams_Invite::get_endpoint();
		}
		return $endpoints;
	}

	/**
	 * Whether a URL is this site's My Account page or one of its endpoints.
	 *
	 * The URL must carry nothing that could act on the account once the reader
	 * lands there: no fragment or credentials, no path that steps out of the
	 * account page, and no query string other than allowed arguments with numeric
	 * values. A site whose account page is the homepage has no account URL to
	 * tell apart from the rest of the site.
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	public static function is_account_url( string $url ): bool {
		$account_url = My_Account::get_endpoint_url();
		if ( '' === $url || '' === $account_url || '' === \wp_validate_redirect( $url, '' ) ) {
			return false;
		}
		$parts   = \wp_parse_url( $url );
		$account = \wp_parse_url( $account_url );
		if ( ! is_array( $parts ) || ! is_array( $account ) || empty( $parts['host'] ) || empty( $account['host'] ) ) {
			return false;
		}
		foreach ( [ 'fragment', 'user', 'pass' ] as $part ) {
			if ( isset( $parts[ $part ] ) ) {
				return false;
			}
		}
		if ( isset( $parts['query'] ) && ! self::has_allowed_query( $parts['query'] ) ) {
			return false;
		}
		if (
			strtolower( $parts['host'] ) !== strtolower( $account['host'] )
			|| ( $parts['scheme'] ?? '' ) !== ( $account['scheme'] ?? '' )
			|| ( $parts['port'] ?? null ) !== ( $account['port'] ?? null )
		) {
			return false;
		}
		$account_path = \untrailingslashit( $account['path'] ?? '' );
		if ( '' === $account_path ) {
			return false;
		}
		$path = $parts['path'] ?? '';
		if ( preg_match( '#(^|/)\.\.?(/|$)|%2e|\\\\#i', $path ) ) {
			return false;
		}
		return $path === $account_path || 0 === strpos( $path, $account_path . '/' );
	}

	/**
	 * Whether a return URL's query string holds only allowed arguments, each with a
	 * numeric value, such as the ID of a gift to show once the reader signs in.
	 *
	 * @param string $query Query string.
	 * @return bool
	 */
	private static function has_allowed_query( string $query ): bool {
		/**
		 * Filters the query arguments a sign-in return URL may carry. Their values must be numeric.
		 *
		 * @param string[] $args Argument names.
		 */
		$allowed = (array) \apply_filters( 'newspack_my_account_sign_in_return_query_args', [] );
		parse_str( $query, $args );
		if ( '' === $query || empty( $args ) ) {
			return false;
		}
		foreach ( $args as $key => $value ) {
			if ( ! in_array( $key, $allowed, true ) || ! is_string( $value ) || ! ctype_digit( $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Get where to send a reader who asks for My Account and has to sign in or
	 * verify their email first.
	 *
	 * That is the homepage, with the sign-in modal open, on its verification
	 * step for a signed-in reader, and the requested account URL to return to.
	 *
	 * Only a plain GET for the account page is sent there. Every link that acts
	 * on an account carries a key, token or message in its query string: password
	 * resets, email verification and change, account deletion, magic links and
	 * invitations. So any query string keeps the account page, and as
	 * the homepage URL always has one, the redirect can't loop.
	 *
	 * @return string The homepage URL, or '' to keep the account page as it is.
	 */
	public static function get_redirect_url(): string {
		if ( ! self::is_account_page_request() || ! self::signs_in_with_modal() || Sign_In_Page::is_active() ) {
			return '';
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			return '';
		}
		if ( ! empty( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether there is a query string.
			return '';
		}
		if ( in_array( self::get_requested_endpoint(), self::get_signed_out_endpoints(), true ) ) {
			return '';
		}
		$must_verify = self::reader_must_verify();
		if ( \is_user_logged_in() && ! $must_verify ) {
			return '';
		}
		$return_url = self::get_requested_url();
		if ( ! self::is_account_url( $return_url ) ) {
			return '';
		}
		$url = self::build_modal_url( $return_url, $must_verify ? self::VERIFY_MODAL_HASH : self::MODAL_HASH );

		/**
		 * Filters where a reader who asks for My Account is sent to sign in or to
		 * verify their email.
		 *
		 * The URL must be on this site. Return an empty string to keep the
		 * account page as it is.
		 *
		 * @param string $url         The homepage URL that opens the modal.
		 * @param string $return_url  The My Account URL the reader returns to afterwards.
		 * @param bool   $must_verify Whether the reader is signed in and has to verify their email.
		 */
		$url = (string) \apply_filters( 'newspack_my_account_sign_in_redirect_url', $url, $return_url, $must_verify );
		return '' === $url ? '' : (string) \wp_validate_redirect( $url, '' );
	}

	/**
	 * Get where a signed-out reader signs in before returning to an account URL: the
	 * homepage modal, or the account URL itself where readers sign in on the page.
	 *
	 * @param string $return_url The My Account URL to return to.
	 * @param array  $query_args Query arguments to add, for the page the reader signs in on.
	 * @return string
	 */
	public static function get_sign_in_url( string $return_url, array $query_args = [] ): string {
		$url = '';
		if ( self::signs_in_with_modal() && ! Sign_In_Page::is_active() && self::is_account_url( $return_url ) ) {
			/** This filter is documented in get_redirect_url(). */
			$url = (string) \apply_filters( 'newspack_my_account_sign_in_redirect_url', self::build_modal_url( $return_url, self::MODAL_HASH ), $return_url, false );
			$url = '' === $url ? '' : (string) \wp_validate_redirect( $url, '' );
		}
		if ( '' === $url ) {
			return \add_query_arg( $query_args, $return_url );
		}
		$fragment = (string) \wp_parse_url( $url, PHP_URL_FRAGMENT );
		$url      = \add_query_arg( $query_args, strtok( $url, '#' ) );
		return '' === $fragment ? $url : $url . '#' . $fragment;
	}

	/**
	 * Get the homepage URL that opens the sign-in modal on a hash, with the
	 * account URL to return to.
	 *
	 * @param string $return_url The My Account URL the reader returns to.
	 * @param string $hash       The modal hash.
	 * @return string
	 */
	private static function build_modal_url( string $return_url, string $hash ): string {
		return \add_query_arg( self::RETURN_PARAM, rawurlencode( $return_url ), \home_url( '/' ) ) . '#' . $hash;
	}

	/**
	 * Whether a signed-in reader who has to verify their email does it in the
	 * homepage modal: the site has the modal, the account page is somewhere it
	 * can return the reader to, and the request is not the account page's own
	 * verification prompt, which the modal sends readers to when it fails.
	 *
	 * @return bool
	 */
	public static function verifies_with_modal(): bool {
		return self::reader_must_verify()
			&& empty( $_GET['verify'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether the argument is there.
			&& self::signs_in_with_modal()
			&& self::is_account_url( My_Account::get_endpoint_url() );
	}

	/**
	 * Get the homepage URL that opens the verify modal for a signed-in reader
	 * who has to verify their email, or the sign-in page where readers verify on it.
	 *
	 * @param string $return_url The account URL to return to once verified. Defaults to My Account.
	 * @return string The URL, or '' when the reader does not verify in the modal or the return URL is not an account URL.
	 */
	public static function get_verify_url( string $return_url = '' ): string {
		if ( '' === $return_url ) {
			$return_url = My_Account::get_endpoint_url();
		}
		if ( ! self::verifies_with_modal() || ! self::is_account_url( $return_url ) ) {
			return '';
		}
		if ( Sign_In_Page::is_active() ) {
			return My_Account::get_endpoint_url() === $return_url ? $return_url : Sign_In_Page::get_url( $return_url );
		}
		return self::build_modal_url( $return_url, self::VERIFY_MODAL_HASH );
	}

	/**
	 * Get the link that emails a signed-in reader the means to verify their email.
	 *
	 * @return string
	 */
	private static function get_send_link_url(): string {
		return \add_query_arg(
			WooCommerce_My_Account::SEND_MAGIC_LINK_PARAM,
			\wp_create_nonce( WooCommerce_My_Account::SEND_MAGIC_LINK_PARAM ),
			My_Account::get_endpoint_url( My_Account::ENDPOINT_EDIT_ACCOUNT )
		);
	}

	/**
	 * Print the card that asks a reader who has not verified their email to do it,
	 * on the My Account page, since every My Account page sends them to verify
	 * first. The action opens the verify modal, or emails the reader a link when
	 * the modal can't verify them. Prints nothing for a verified reader.
	 */
	public static function print_verify_card(): void {
		if ( ! self::reader_must_verify() ) {
			return;
		}
		$url       = self::get_verify_url();
		$with_link = '' === $url;
		if ( $with_link ) {
			$url = self::get_send_link_url();
		}
		?>
		<div class="newspack-ui newspack-ui__box newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__verify-card">
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
				<h2 class="newspack-ui__font--m"><?php \esc_html_e( 'Verify your email', 'newspack-plugin' ); ?></h2>
				<p class="newspack-ui__color-text-gray">
					<?php
					if ( $with_link ) {
						\esc_html_e( 'We\'ll email you a link to verify your email and open your account pages.', 'newspack-plugin' );
					} else {
						\esc_html_e( 'Verify your email to open your account pages.', 'newspack-plugin' );
					}
					?>
				</p>
			</div>
			<div>
				<a class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--small newspack-ui__button--wide-on-mobile" href="<?php echo \esc_url( $url ); ?>"><?php echo $with_link ? \esc_html__( 'Send me a link', 'newspack-plugin' ) : \esc_html__( 'Verify email', 'newspack-plugin' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * Send a reader who asks for My Account to sign in, or to verify their
	 * email, in the modal on the homepage.
	 */
	public static function redirect_reader(): void {
		$url = self::get_redirect_url();
		if ( '' === $url ) {
			return;
		}
		// The redirect depends on the sign-in cookie, so no browser or proxy may keep it.
		\nocache_headers();
		\wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Print a link to the account page for a reader who has to verify their email
	 * and whose browser can't open the modal that does it.
	 *
	 * The query string keeps the account page's own verification prompt.
	 */
	public static function render_noscript_link(): void {
		$return_url = Sign_In_Page::is_verify_request() ? My_Account::get_endpoint_url() : self::get_sign_in_return_url();
		if ( '' === $return_url || ! self::reader_must_verify() ) {
			return;
		}
		?>
		<noscript>
			<p><a href="<?php echo \esc_url( \add_query_arg( 'verify', 'manual', $return_url ) ); ?>"><?php \esc_html_e( 'Go to My Account to verify your email address.', 'newspack-plugin' ); ?></a></p>
		</noscript>
		<?php
	}

	/**
	 * Get the account URL that a set of query arguments returns the reader to.
	 *
	 * @param array $query_args Query arguments, unslashed.
	 * @return string The account URL, or '' when the arguments carry none.
	 */
	public static function get_return_url_from_query( array $query_args ): string {
		if ( empty( $query_args[ self::RETURN_PARAM ] ) || ! is_string( $query_args[ self::RETURN_PARAM ] ) ) {
			return '';
		}
		$url = \sanitize_url( $query_args[ self::RETURN_PARAM ] );
		return self::is_account_url( $url ) ? $url : '';
	}

	/**
	 * Get the account URL that the page being viewed returns the reader to after signing in.
	 *
	 * @return string The account URL, or '' when the request carries none.
	 */
	public static function get_sign_in_return_url(): string {
		return self::get_return_url_from_query( \wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only; the URL is validated.
	}

	/**
	 * Keep the sign-in page for My Account out of search results.
	 *
	 * @param array $robots Robots directives.
	 * @return array
	 */
	public static function add_noindex( $robots ) {
		if ( '' !== self::get_sign_in_return_url() ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}
}

My_Account_Sign_In_Redirect::init();
