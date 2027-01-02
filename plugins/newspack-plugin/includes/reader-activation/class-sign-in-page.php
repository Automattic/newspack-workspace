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
	 * Width the site's logo is sized for: the form's width, newspack-ui's `--newspack-ui-width-s`.
	 */
	const LOGO_WIDTH = 384;

	/**
	 * Narrowest viewport, in pixels, that shows the image: newspack-ui's tablet breakpoint.
	 */
	const IMAGE_MIN_WIDTH = 782;

	/**
	 * What narrower viewports load in place of the image, which they hide: a transparent pixel.
	 */
	const BLANK_IMAGE = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

	/**
	 * Field the page's form carries until the auth form script starts, so a submit without it is the browser's own.
	 */
	const NO_JS_FIELD = 'newspack_no_js';

	/**
	 * Query argument carrying the message for a reader returned to the page after a submit without JavaScript.
	 */
	const NOTICE_PARAM = 'newspack_auth_notice';

	/**
	 * Messages the page shows a reader returned to it: notice code => whether it is an error.
	 */
	const NOTICES = [
		'sent'          => false,
		'invalid_email' => true,
		'captcha'       => true,
		'error'         => true,
	];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_filter( 'wp_robots', [ __CLASS__, 'add_noindex' ] );
		\add_filter( 'template_include', [ __CLASS__, 'template_include' ], 100 );
		\add_filter( 'body_class', [ __CLASS__, 'body_class' ], 20 );
	}

	/**
	 * Whether the request shows the sign-in page: the account page in page mode,
	 * for a signed-out reader or one who must verify their email.
	 *
	 * @return bool
	 */
	public static function is_page_request(): bool {
		return self::is_active()
			&& My_Account_Sign_In_Redirect::is_account_page_request()
			&& ( ! \is_user_logged_in() || self::is_verify_request() );
	}

	/**
	 * Whether the sign-in page shows the lost password form, in any of its steps.
	 *
	 * @return bool
	 */
	public static function is_lost_password_request(): bool {
		return self::is_page_request() && function_exists( 'WC' ) && 'lost-password' === \WC()->query->get_current_endpoint();
	}

	/**
	 * Path of the sign-in page template.
	 *
	 * @return string
	 */
	public static function get_template_path(): string {
		return NEWSPACK_ABSPATH . 'includes/templates/reader-activation/sign-in-page.php';
	}

	/**
	 * Load the sign-in page template, without the theme's header, footer or sidebar.
	 *
	 * Runs after the account page's own template filters.
	 *
	 * @param string $template Template path.
	 *
	 * @return string
	 */
	public static function template_include( $template ) {
		return self::is_page_request() ? self::get_template_path() : $template;
	}

	/**
	 * Add the sign-in page's body classes, which say where the image sits.
	 *
	 * @param array $classes Body classes.
	 *
	 * @return array
	 */
	public static function body_class( $classes ) {
		if ( ! self::is_page_request() ) {
			return $classes;
		}
		$classes   = array_values( array_diff( (array) $classes, [ 'has-sidebar' ] ) );
		$classes[] = 'newspack-ui';
		$classes[] = 'newspack-sign-in-page';
		$side      = 'none';
		if ( null !== self::get_media()['image'] ) {
			$side = 'left' === Reader_Activation::get_setting( 'sign_in_image_position' ) ? 'start' : 'end';
		}
		$classes[] = 'newspack-sign-in-page--image-' . $side;
		return $classes;
	}

	/**
	 * Get the link back to where the reader was.
	 *
	 * Without a page to return to it goes home, and the reader-activation script
	 * points it at the story the reader came from, when there is one.
	 *
	 * @return array{url:string,label:string,story_label:string}
	 */
	public static function get_back_link(): array {
		$home_label = \__( 'Back to homepage', 'newspack-plugin' );
		$return_url = self::get_return_url();
		if ( '' === $return_url ) {
			return array_merge( My_Account::get_exit_link(), [ 'label' => $home_label ] );
		}
		$label = \__( 'Back to previous page', 'newspack-plugin' );
		if ( \trailingslashit( $return_url ) === \trailingslashit( \home_url( '/' ) ) ) {
			$label = $home_label;
		} else {
			/** This filter is documented in includes/reader-activation/class-my-account.php */
			$story_post_types = (array) \apply_filters( 'newspack_my_account_exit_link_story_post_types', [ 'post' ] );
			$post_id          = \function_exists( 'wpcom_vip_url_to_postid' ) ? \wpcom_vip_url_to_postid( $return_url ) : \url_to_postid( $return_url ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.url_to_postid_url_to_postid
			if ( $post_id && in_array( \get_post_type( $post_id ), $story_post_types, true ) ) {
				$label = \_x( 'Continue reading', 'My Account link back to the story the reader came from', 'newspack-plugin' );
			}
		}
		return [
			'url'         => $return_url,
			'label'       => $label,
			'story_label' => '',
		];
	}

	/**
	 * Get the logo the page shows: the one chosen for it, else My Account's site icon,
	 * else the site's logo, else the site's title.
	 *
	 * @return string HTML, or '' when the site has none of them.
	 */
	public static function get_logo_html(): string {
		$logo = self::get_media()['logo'];
		if ( null !== $logo ) {
			return (string) \wp_get_attachment_image( $logo['id'], 'full', false, [ 'alt' => Site_Logos::get_alt( $logo['id'] ) ] );
		}
		$site_icon_url = My_Account_Invoices::get_site_icon_url();
		if ( '' !== $site_icon_url ) {
			return '<img src="' . \esc_url( $site_icon_url ) . '" alt="' . \esc_attr( \get_bloginfo( 'name' ) ) . '" width="192" height="192" />';
		}
		$site_logo = Site_Logos::get_images( 'logo', self::LOGO_WIDTH );
		if ( '' !== $site_logo ) {
			return $site_logo;
		}
		$site_name = \get_bloginfo( 'name' );
		if ( '' === $site_name ) {
			return '';
		}
		return '<span class="newspack-sign-in-page__site-name">' . \esc_html( $site_name ) . '</span>';
	}

	/**
	 * Whether logo markup names the site, as text or alt text, so it can be the page's heading.
	 *
	 * @param string $html Logo HTML.
	 *
	 * @return bool
	 */
	public static function logo_has_name( string $html ): bool {
		return '' !== trim( \wp_strip_all_tags( $html ) ) || 1 === preg_match( '/\salt="[^"]*[^"\s][^"]*"/', $html );
	}

	/**
	 * Get the image the page shows beside the form, which phones do not download.
	 *
	 * @return string HTML, or '' when there is none.
	 */
	public static function get_image_html(): string {
		$image = self::get_media()['image'];
		if ( null === $image ) {
			return '';
		}
		$html = (string) \wp_get_attachment_image(
			$image['id'],
			'full',
			false,
			[
				'alt'           => '',
				'loading'       => 'eager',
				'fetchpriority' => 'high',
				'sizes'         => '50vw',
				'class'         => 'newspack-sign-in-page__image',
			]
		);
		if ( '' === $html ) {
			return '';
		}
		return sprintf(
			'<picture><source media="(max-width: %dpx)" srcset="%s" />%s</picture>',
			self::IMAGE_MIN_WIDTH - 1,
			\esc_attr( self::BLANK_IMAGE ),
			$html
		);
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
			|| preg_match( '#(^|/)(\.|%2e){1,2}(/|$)#i', $parts['path'] ?? '' )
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
	 * Get the same-site URL a sign-in page URL returns the reader to.
	 *
	 * @param string $page_url URL of the page the reader signs in on.
	 *
	 * @return string The URL, or '' outside page mode or when the URL is not the sign-in page.
	 */
	public static function get_return_url_from_page_url( string $page_url ): string {
		if ( '' === $page_url || ! self::is_active() || ! self::is_account_url( $page_url ) ) {
			return '';
		}
		$query = [];
		\wp_parse_str( (string) \wp_parse_url( $page_url, PHP_URL_QUERY ), $query );
		return self::get_return_url_from_query( $query );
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
	 * Get the account endpoint the page is shown on, to return the reader to
	 * when the request carries no page to return to.
	 *
	 * @return string The URL, or '' outside page mode, on the account root and on endpoints for signed-out readers.
	 */
	public static function get_endpoint_return_url(): string {
		if ( ! self::is_active() || ! My_Account_Sign_In_Redirect::is_account_page_request() ) {
			return '';
		}
		return My_Account_Sign_In_Redirect::get_requested_endpoint_url();
	}

	/**
	 * Get the URL the current request returns the reader to after signing in:
	 * the page it carries, else the account endpoint the page is shown on.
	 *
	 * @return string The URL, or ''.
	 */
	public static function get_return_or_endpoint_url(): string {
		$return_url = self::get_return_url();
		return '' !== $return_url ? $return_url : self::get_endpoint_return_url();
	}

	/**
	 * Get the URL of the sign-in page the current request shows, keeping the
	 * page to return to, or the account endpoint it is shown on.
	 *
	 * @return string
	 */
	public static function get_current_page_url(): string {
		$return_url = self::get_return_url();
		if ( '' !== $return_url ) {
			return self::get_url( $return_url );
		}
		$endpoint_url = self::get_endpoint_return_url();
		return '' !== $endpoint_url ? $endpoint_url : self::get_url();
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
	 * Whether the auth form was submitted from the page by the browser, without the auth form script.
	 *
	 * @return bool
	 */
	public static function is_no_js_submit(): bool {
		return isset( $_POST[ self::NO_JS_FIELD ] ) && self::is_active() && ! \wp_is_json_request(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only checks whether the field is there.
	}

	/**
	 * Get the URL to send the reader to after a submit without JavaScript.
	 *
	 * A signed-in reader goes where they were headed; anyone else back to the
	 * page, keeping the page to return to, with the notice to show.
	 *
	 * @param array|\WP_Error $data The auth form's response data.
	 *
	 * @return string
	 */
	public static function get_no_js_redirect_url( $data ): string {
		$page_url = self::get_current_page_url();
		if ( \is_wp_error( $data ) ) {
			$notices = [
				'invalid_email'                    => 'invalid_email',
				'newspack_recaptcha_invalid_token' => 'captcha',
			];
			return \add_query_arg( self::NOTICE_PARAM, $notices[ $data->get_error_code() ] ?? 'error', $page_url );
		}
		if ( \is_user_logged_in() ) {
			if ( ! empty( $data['redirect_to'] ) ) {
				return (string) \wp_validate_redirect( (string) $data['redirect_to'], My_Account::get_endpoint_url() );
			}
			$return_url = self::get_return_or_endpoint_url();
			return '' !== $return_url ? $return_url : My_Account::get_endpoint_url();
		}
		return \add_query_arg( self::NOTICE_PARAM, 'sent', $page_url );
	}

	/**
	 * Get the notice code the page was loaded with.
	 *
	 * @return string The code, or '' when there is none the page knows.
	 */
	public static function get_notice(): string {
		$code = isset( $_GET[ self::NOTICE_PARAM ] ) ? \sanitize_key( \wp_unslash( $_GET[ self::NOTICE_PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; only known codes are used.
		return isset( self::NOTICES[ $code ] ) ? $code : '';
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
