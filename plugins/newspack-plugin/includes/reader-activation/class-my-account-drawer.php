<?php
/**
 * My Account drawer: the side drawer a signed-in user opens from the account
 * link or the My Account button, instead of going to the My Account page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My Account drawer.
 */
final class My_Account_Drawer {
	/**
	 * The drawer's element ID, which its triggers point to with aria-controls.
	 */
	const ELEMENT_ID = 'newspack-reader-account-drawer';

	/**
	 * REST route, under NEWSPACK_API_NAMESPACE, that lists the reader's My Account pages.
	 */
	const REST_ROUTE = '/my-account/drawer-items';

	/**
	 * REST route, under NEWSPACK_API_NAMESPACE, that gives the drawer's markup to a
	 * reader who signed in on a page that was rendered for them signed out.
	 */
	const MARKUP_ROUTE = '/my-account/drawer';

	/**
	 * Query argument on the markup route naming the page Sign out returns to.
	 */
	const RETURN_ARG = 'return_to';

	/**
	 * Query arguments that open the modal checkout, dropped from the Sign out return
	 * URL when `checkout` is among them.
	 */
	const CHECKOUT_TRIGGER_PARAMS = [ 'checkout', 'type', 'layout', 'frequency', 'amount', 'other', 'product_id', 'variation_id' ];

	/**
	 * Object cache group for a reader's My Account pages.
	 */
	const CACHE_GROUP = 'newspack';

	/**
	 * The Reader Activation setting that turns the drawer on for a classic theme. Off
	 * unless saved on. Block themes always get the drawer, whatever it holds.
	 */
	const SETTING = 'my_account_drawer';

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . self::SETTING, [ __CLASS__, 'sanitize' ] );
		\add_action( 'wp_footer', [ __CLASS__, 'render' ] );
		\add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		\add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'bust_for_order' ], 10, 4 );
		\add_action( 'woocommerce_subscription_status_updated', [ __CLASS__, 'bust_for_owner' ] );
		\add_action( 'woocommerce_subscription_payment_method_updated', [ __CLASS__, 'bust_for_owner' ] );
		\add_action( 'wc_memberships_user_membership_status_changed', [ __CLASS__, 'bust_for_owner' ] );
		\add_action( 'newspack_reader_verified', [ __CLASS__, 'bust_for_user' ] );
		\add_action( 'woocommerce_customer_save_address', [ __CLASS__, 'bust_cache' ] );
	}

	/**
	 * Store the setting as 1 or 0.
	 *
	 * @param mixed $value Submitted value.
	 *
	 * @return int
	 */
	public static function sanitize( mixed $value ): int {
		return \rest_sanitize_boolean( $value ) ? 1 : 0;
	}

	/**
	 * Whether the theme and the setting turn the drawer on: always on a block theme,
	 * and only when saved on for a classic theme.
	 *
	 * @return bool
	 */
	public static function is_setting_enabled(): bool {
		return \wp_is_block_theme() || (bool) Reader_Activation::get_setting( self::SETTING );
	}

	/**
	 * Register the route the drawer loads the reader's My Account pages from.
	 */
	public static function register_routes(): void {
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::REST_ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_get_items' ],
				'permission_callback' => 'is_user_logged_in',
			]
		);
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::MARKUP_ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_get_markup' ],
				'permission_callback' => 'is_user_logged_in',
				'args'                => [
					self::RETURN_ARG => [
						'type'              => 'string',
						'required'          => false,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'esc_url_raw',
					],
				],
			]
		);
	}

	/**
	 * The drawer's markup, for a reader who signed in without leaving the page, so
	 * the account link opens the drawer rather than the My Account page. Empty when
	 * the drawer is off for them. Never cached, as it carries the reader's own
	 * details and nonces. Sign out returns to the page that asked, when it is on this site.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function api_get_markup( \WP_REST_Request $request ): \WP_REST_Response {
		$html = '';
		if ( self::is_available() ) {
			$return_url = (string) $request->get_param( self::RETURN_ARG );
			ob_start();
			self::print_markup( '' === $return_url ? \home_url( '/' ) : $return_url );
			$html = (string) ob_get_clean();
		}
		$response = new \WP_REST_Response( [ 'html' => $html ] );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * List the signed-in reader's My Account pages, the Sign out label the My Account
	 * sidebar shows them (null when it shows none), and the alert the drawer leads with
	 * (null when nothing needs the reader), which the drawer's script fills into a
	 * notice. Never cached by a proxy or the browser, as it is one reader's own data.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_get_items(): \WP_REST_Response {
		$menu  = self::get_cached_account_menu();
		$items = [];
		foreach ( $menu['items'] as $endpoint => $item ) {
			$url = \esc_url_raw( $item['url'] );
			if ( '' === $url || '' === $item['label'] ) {
				continue;
			}
			$items[] = [
				'endpoint' => (string) $endpoint,
				'label'    => $item['label'],
				'url'      => $url,
			];
		}
		$response = new \WP_REST_Response(
			[
				'items'    => $items,
				'sign_out' => $menu['sign_out'],
				'alert'    => $menu['alert'],
			]
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Object cache key for a reader's My Account pages.
	 *
	 * @param int $user_id The reader.
	 * @return string
	 */
	private static function get_cache_key( int $user_id ): string {
		return 'my_account_drawer_items_' . $user_id;
	}

	/**
	 * The signed-in reader's My Account pages and alerts, cached per reader and sign-in
	 * session because an alert's button can carry a nonce that only works in the session
	 * that built it. Rebuilt after five minutes or when a busting hook fires, so changes
	 * those hooks don't catch show up after that. Only ever for the signed-in user, as the
	 * account menu filters read the current user.
	 *
	 * @return array{items: array<string, array{label: string, url: string}>, sign_out: ?string, alert: ?array}
	 */
	private static function get_cached_account_menu(): array {
		$user_id = \get_current_user_id();
		$locale  = \determine_locale();
		$alerts   = My_Account_Alerts::is_enabled();
		$overview = My_Account_Overview::is_enabled();
		$session = \wp_hash( \wp_get_session_token() );
		$cached  = \wp_cache_get( self::get_cache_key( $user_id ), self::CACHE_GROUP );
		if (
			is_array( $cached )
			&& ( $cached['locale'] ?? '' ) === $locale
			&& ( $cached['session'] ?? '' ) === $session
			&& ( $cached['alerts'] ?? null ) === $alerts
			&& ( $cached['overview'] ?? null ) === $overview
			&& is_array( $cached['menu']['items'] ?? null )
			&& array_key_exists( 'sign_out', $cached['menu'] )
			&& array_key_exists( 'alert', $cached['menu'] )
			&& ( null === $cached['menu']['alert'] || is_array( $cached['menu']['alert'] ) )
		) {
			return $cached['menu'];
		}
		$menu          = self::get_account_menu();
		$menu['alert'] = My_Account_Alerts::get_drawer_alert();
		\wp_cache_set(
			self::get_cache_key( $user_id ),
			[
				'locale'   => $locale,
				'session'  => $session,
				'alerts'   => $alerts,
				'overview' => $overview,
				'menu'     => $menu,
			],
			self::CACHE_GROUP,
			5 * MINUTE_IN_SECONDS
		);
		return $menu;
	}

	/**
	 * Forget a reader's cached My Account pages, so the next drawer shows the change.
	 *
	 * @param int $user_id The reader.
	 */
	public static function bust_cache( int $user_id ): void {
		if ( $user_id ) {
			\wp_cache_delete( self::get_cache_key( $user_id ), self::CACHE_GROUP );
		}
	}

	/**
	 * Forget the cached pages of the reader whose order changed status.
	 *
	 * @param int    $order_id The order.
	 * @param string $from     Previous status.
	 * @param string $to       New status.
	 * @param mixed  $order    The order object, when WooCommerce passes it.
	 */
	public static function bust_for_order( int $order_id, string $from = '', string $to = '', mixed $order = null ): void {
		if ( ! is_object( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = \wc_get_order( $order_id );
		}
		if ( is_object( $order ) && method_exists( $order, 'get_customer_id' ) ) {
			self::bust_cache( (int) $order->get_customer_id() );
		}
	}

	/**
	 * Forget the cached pages of the reader who owns a subscription or membership
	 * whose status changed, or a subscription whose payment method changed, which
	 * can clear a card alert.
	 *
	 * @param mixed $owned The subscription or user membership.
	 */
	public static function bust_for_owner( mixed $owned ): void {
		if ( is_object( $owned ) && method_exists( $owned, 'get_user_id' ) ) {
			self::bust_cache( (int) $owned->get_user_id() );
		}
	}

	/**
	 * Forget the cached pages of a reader who just verified their account.
	 *
	 * @param mixed $user The reader.
	 */
	public static function bust_for_user( mixed $user ): void {
		if ( $user instanceof \WP_User ) {
			self::bust_cache( $user->ID );
		}
	}

	/**
	 * Whether the current request gets the drawer: any signed-in user, as anyone
	 * signed in sees the My Account button. The drawer's script ships with the sign-in
	 * modal's, so a page without the sign-in modal gets no drawer either.
	 *
	 * @return bool
	 */
	public static function should_render(): bool {
		return \is_user_logged_in() && self::is_available_on_page();
	}

	/**
	 * Where a signed-out visitor's page can fetch the drawer from once they sign in
	 * without leaving it, or an empty string when the page would have no drawer for
	 * them. The page is the same for every signed-out visitor, so it can be cached.
	 *
	 * @return string
	 */
	public static function get_markup_url(): string {
		if ( \is_user_logged_in() || ! self::is_available_on_page() ) {
			return '';
		}
		return \rest_url( NEWSPACK_API_NAMESPACE . self::MARKUP_ROUTE );
	}

	/**
	 * Whether the current page gets the drawer once someone is signed in.
	 *
	 * @return bool
	 */
	private static function is_available_on_page(): bool {
		if ( \is_admin() || ! Reader_Activation::should_render_auth_modal() || My_Account::is_account_page() ) {
			return false;
		}
		return self::is_available();
	}

	/**
	 * Whether Audience Management, the My Account page and the setting give the
	 * drawer, whatever the page.
	 *
	 * @return bool
	 */
	private static function is_available(): bool {
		if ( ! Reader_Activation::is_enabled() || empty( My_Account::get_endpoint_url() ) ) {
			return false;
		}
		/**
		 * Filters whether signed-in readers get the My Account drawer. It starts as the
		 * My Account Side Panel setting, and has the final say. When false, the account
		 * link and the My Account button go to the My Account page.
		 *
		 * It also runs with no one signed in, to decide whether a page can load the
		 * drawer once a visitor signs in on it. A callback that decides per reader
		 * should return true then; the drawer's route runs it again for the reader
		 * who signed in.
		 *
		 * @param bool $should_render Whether to render the drawer.
		 */
		return (bool) \apply_filters( 'newspack_my_account_drawer_enabled', self::is_setting_enabled() );
	}

	/**
	 * The My Account pages the reader can go to, in the order of the My Account
	 * navigation, keyed by endpoint. Tabs the My Account page hides from this reader
	 * are left out here too. Building them runs the account menu filters, which can
	 * load every order the reader has, so pages load them through the drawer's route
	 * rather than on every page view.
	 *
	 * @return array<string, array{label: string, url: string}>
	 */
	public static function get_menu_items(): array {
		return self::get_account_menu()['items'];
	}

	/**
	 * The reader's My Account pages, and the Sign out label the My Account sidebar
	 * shows them: always "Sign out" where WooCommerce runs the page, else the
	 * Sign out tab's label, or null when the tabs leave Sign out out.
	 *
	 * @return array{items: array<string, array{label: string, url: string}>, sign_out: ?string}
	 */
	public static function get_account_menu(): array {
		$woocommerce = My_Account::woocommerce_owns_shell() && function_exists( 'wc_get_account_menu_items' );
		$tabs        = $woocommerce ? \wc_get_account_menu_items() : My_Account::get_tabs();
		if ( $woocommerce ) {
			$sign_out = \__( 'Sign out', 'newspack-plugin' );
		} else {
			$sign_out = isset( $tabs['customer-logout'] ) ? (string) $tabs['customer-logout'] : null;
		}
		unset( $tabs['customer-logout'] );

		$items = [];
		foreach ( $tabs as $endpoint => $label ) {
			$items[ $endpoint ] = [
				'label' => (string) $label,
				'url'   => My_Account::get_endpoint_url( (string) $endpoint ),
			];
		}
		return [
			'items'    => $items,
			'sign_out' => $sign_out,
		];
	}

	/**
	 * Where signing out goes: back to the page the reader is on, signed out, less
	 * the one-shot arguments that page was reached with.
	 *
	 * Core logout is used rather than WooCommerce's customer-logout endpoint, which
	 * always sends the reader away from that page.
	 *
	 * @param string $return_url The page to return to. Defaults to the current request, or the homepage when that is a REST request.
	 * @return string
	 */
	public static function get_sign_out_url( string $return_url = '' ): string {
		$serving_rest = \wp_is_serving_rest_request();
		if ( '' === $return_url && ! $serving_rest && isset( $_SERVER['REQUEST_URI'] ) ) {
			$return_url = \esc_url_raw( \wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}
		$home       = \home_url( '/' );
		$return_url = \wp_validate_redirect( $return_url, $home );
		if ( '' === $return_url ) {
			$return_url = $home;
		}
		$params = [
			Renewal_Payment_Link::ORDER_PARAM,
			Renewal_Payment_Link::KEY_PARAM,
			Magic_Link::AUTH_ACTION_RESULT,
			Group_Subscription_Invite::RESULT_QUERY_ARG,
		];
		\wp_parse_str( (string) \wp_parse_url( $return_url, PHP_URL_QUERY ), $query );
		if ( isset( $query['checkout'] ) ) {
			$params = array_merge( $params, self::CHECKOUT_TRIGGER_PARAMS );
		}
		$return_url = \remove_query_arg( $params, $return_url );
		return \wp_logout_url( $return_url );
	}

	/**
	 * Render the drawer.
	 *
	 * The markup is written here rather than through Newspack_UI::generate_modal(),
	 * which takes no aria-label, prefixes the dialog ID with "newspack-my-account__"
	 * (the triggers point at ELEMENT_ID) and has no argument for the dialog's own
	 * classes.
	 */
	public static function render(): void {
		if ( ! self::should_render() ) {
			return;
		}
		// The drawer carries this user's email address and nonces, so this page must never be page-cached, whatever cookies the request came with.
		if ( function_exists( 'batcache_cancel' ) ) {
			\batcache_cancel();
		}
		self::print_markup();
	}

	/**
	 * Print the drawer's markup for the signed-in user.
	 *
	 * @param string $return_url The page Sign out returns to. Defaults to the current request.
	 */
	private static function print_markup( string $return_url = '' ): void {
		?>
		<dialog id="<?php echo \esc_attr( self::ELEMENT_ID ); ?>" class="newspack-ui newspack-ui__modal-container newspack-ui__modal-container--drawer newspack-reader-account-drawer" data-state="closed" aria-label="<?php \esc_attr_e( 'My Account', 'newspack-plugin' ); ?>">
			<div class="newspack-ui__modal-container__overlay"></div>
			<div class="newspack-ui__modal">
				<header class="newspack-ui__modal__header">
					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php \esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>
				<section class="newspack-ui__modal__content">
					<?php if ( ! My_Account_Sign_In_Redirect::print_verify_card() ) : ?>
						<div class="newspack-reader-account-drawer__alert" hidden></div>
						<nav
							class="newspack-reader-account-drawer__nav"
							aria-label="<?php \esc_attr_e( 'Account pages', 'newspack-plugin' ); ?>"
							data-items-url="<?php echo \esc_url( \rest_url( NEWSPACK_API_NAMESPACE . self::REST_ROUTE ) ); ?>"
							data-nonce="<?php echo \esc_attr( \wp_create_nonce( 'wp_rest' ) ); ?>"
							data-account-url="<?php echo \esc_url( My_Account::get_endpoint_url() ); ?>"
							data-account-label="<?php \esc_attr_e( 'My Account', 'newspack-plugin' ); ?>"
						>
							<div class="newspack-ui__spinner">
								<span></span>
								<p class="screen-reader-text"><?php \esc_html_e( 'Loading…', 'newspack-plugin' ); ?></p>
							</div>
						</nav>
						<template class="newspack-reader-account-drawer__list-template">
							<?php
							$nav_items = [
								[
									'url'        => '',
									'label'      => '',
									'classes'    => 'woocommerce-MyAccount-navigation-link',
									'is_current' => false,
								],
							];
							include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/navigation-list.php';
							?>
						</template>
						<?php My_Account_Alerts::print_drawer_templates(); ?>
					<?php endif; ?>
				</section>
				<footer class="newspack-reader-account-drawer__footer">
					<?php
					$sign_out_url   = self::get_sign_out_url( $return_url );
					$sign_out_label = \__( 'Sign out', 'newspack-plugin' );
					include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/navigation-footer.php';
					?>
				</footer>
			</div>
		</dialog>
		<?php
	}
}
My_Account_Drawer::init();
