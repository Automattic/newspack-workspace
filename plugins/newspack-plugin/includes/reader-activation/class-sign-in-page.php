<?php
/**
 * Signs readers in on a full-screen page instead of the modal.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Publishers choose whether readers sign in through the modal or on a page,
 * which is the signed-out My Account page, with an optional logo and image.
 */
final class Sign_In_Page {
	/**
	 * Readers sign in through the modal.
	 */
	const DISPLAY_MODAL = 'modal';

	/**
	 * Readers sign in on the page.
	 */
	const DISPLAY_PAGE = 'page';

	/**
	 * Sides of the form the image can sit on.
	 */
	const POSITIONS = [ 'left', 'right' ];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_filter( 'wp_robots', [ __CLASS__, 'add_noindex' ] );
	}

	/**
	 * Whether readers sign in on the page.
	 *
	 * Only where the modal would otherwise sign them in, so WooCommerce My
	 * Account v0 keeps its own form.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return Reader_Activation::is_enabled()
			&& self::DISPLAY_PAGE === Reader_Activation::get_setting( 'sign_in_display' )
			&& My_Account_Sign_In_Redirect::signs_in_with_modal();
	}

	/**
	 * Whether a signed-in reader who must verify their email does it on the page.
	 *
	 * A request carrying `verify` is the account page's own prompt to email a link.
	 *
	 * @return bool
	 */
	public static function is_verify_request(): bool {
		return self::is_active()
			&& My_Account_Sign_In_Redirect::is_account_page_request()
			&& My_Account_Sign_In_Redirect::reader_must_verify()
			&& empty( $_GET['verify'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether the argument is there.
	}

	/**
	 * The logo and image the page shows.
	 *
	 * @return array{logo: ?array{id:int,url:string}, image: ?array{id:int,url:string}}
	 */
	public static function get_media(): array {
		return [
			'logo'  => self::get_attachment( (int) Reader_Activation::get_setting( 'sign_in_logo' ) ),
			'image' => self::get_attachment( (int) Reader_Activation::get_setting( 'sign_in_image' ) ),
		];
	}

	/**
	 * Get a same-site URL to return the reader to after signing in.
	 *
	 * @param array $query_args Unslashed query arguments.
	 *
	 * @return string The URL, or '' when the arguments carry none that stays on the site.
	 */
	public static function get_return_url_from_query( array $query_args ): string {
		$param = My_Account_Sign_In_Redirect::RETURN_PARAM;
		if ( empty( $query_args[ $param ] ) || ! is_string( $query_args[ $param ] ) ) {
			return '';
		}
		$url = preg_replace_callback(
			'#^([a-z][a-z0-9+.-]*://)([^/?\#]*)#i',
			fn( $matches ) => strtolower( $matches[0] ),
			\sanitize_url( $query_args[ $param ] )
		);
		if ( '' === $url || '' === \wp_validate_redirect( $url, '' ) ) {
			return '';
		}
		$parts = \wp_parse_url( $url );
		$home  = \wp_parse_url( \home_url() );
		if (
			! is_array( $parts )
			|| ! is_array( $home )
			|| ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| empty( $parts['host'] )
			|| empty( $home['host'] )
			|| strtolower( $parts['host'] ) !== strtolower( $home['host'] )
			|| ( $parts['port'] ?? null ) !== ( $home['port'] ?? null )
			|| preg_match( '#(^|/)(\.|%2e){2}(/|$)#i', $parts['path'] ?? '' )
		) {
			return '';
		}
		$url = \set_url_scheme( $url, $home['scheme'] ?? null );
		if ( isset( $parts['query'] ) && self::is_account_url( $url ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Get the same-site URL the current request returns the reader to after signing in.
	 *
	 * @return string The URL, or ''.
	 */
	public static function get_return_url(): string {
		return self::get_return_url_from_query( \wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only; the URL is validated.
	}

	/**
	 * Get the URL being viewed, to return the reader to after signing in.
	 *
	 * @return string The URL, or '' outside a page view and on the account page.
	 */
	public static function get_current_url(): string {
		if (
			\wp_doing_ajax()
			|| \wp_doing_cron()
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| \wp_is_serving_rest_request()
			|| empty( $_SERVER['HTTP_HOST'] )
			|| ! isset( $_SERVER['REQUEST_URI'] )
		) {
			return '';
		}
		$host = \sanitize_text_field( \wp_unslash( $_SERVER['HTTP_HOST'] ) );
		$uri  = \esc_url_raw( \wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$url  = \remove_query_arg( My_Account_Sign_In_Redirect::RETURN_PARAM, \set_url_scheme( 'http://' . $host . $uri ) );
		if ( self::is_account_url( $url ) ) {
			return '';
		}
		return self::get_return_url_from_query( [ My_Account_Sign_In_Redirect::RETURN_PARAM => $url ] );
	}

	/**
	 * Get the sign-in page URL, returning the reader to the given URL after signing in.
	 *
	 * @param string $return_url URL to return to; dropped unless it stays on the site.
	 *
	 * @return string
	 */
	public static function get_url( string $return_url = '' ): string {
		$account_url = My_Account::get_endpoint_url();
		$return_url  = self::get_return_url_from_query( [ My_Account_Sign_In_Redirect::RETURN_PARAM => $return_url ] );
		if ( '' === $account_url || '' === $return_url ) {
			return $account_url;
		}
		return \add_query_arg( My_Account_Sign_In_Redirect::RETURN_PARAM, rawurlencode( $return_url ), $account_url );
	}

	/**
	 * Get the URL a signed-out reader's sign-in link goes to: the page, returning
	 * them to the page they are on, or on the page itself, to where it returns them.
	 *
	 * @return string
	 */
	public static function get_link_url(): string {
		$return_url = self::get_current_url();
		if ( '' === $return_url ) {
			$return_url = self::get_return_url();
		}
		return self::get_url( $return_url );
	}

	/**
	 * Keep the sign-in page out of search results when it carries a page to return to.
	 *
	 * @param array $robots Robots directives.
	 *
	 * @return array
	 */
	public static function add_noindex( $robots ) {
		if ( self::is_active() && My_Account_Sign_In_Redirect::is_account_page_request() && '' !== self::get_return_url() ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}

	/**
	 * Whether a URL is the account page or one of its endpoints, whatever its query.
	 *
	 * @param string $url URL.
	 *
	 * @return bool
	 */
	private static function is_account_url( string $url ): bool {
		return My_Account_Sign_In_Redirect::is_account_url( strtok( $url, '?#' ) );
	}

	/**
	 * An image attachment's ID and full-size URL.
	 *
	 * @param int $id Attachment ID.
	 *
	 * @return ?array{id:int,url:string} Null when the attachment has no image.
	 */
	private static function get_attachment( int $id ): ?array {
		if ( ! $id ) {
			return null;
		}
		$url = \wp_get_attachment_image_url( $id, 'full' );
		if ( ! $url ) {
			return null;
		}
		return [
			'id'  => $id,
			'url' => $url,
		];
	}
}

Sign_In_Page::init();
