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
	 * Object cache group for a reader's My Account pages.
	 */
	const CACHE_GROUP = 'newspack';

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_action( 'wp_footer', [ __CLASS__, 'render' ] );
		\add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		\add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'bust_for_order' ], 10, 4 );
		\add_action( 'woocommerce_subscription_status_updated', [ __CLASS__, 'bust_for_owner' ] );
		\add_action( 'wc_memberships_user_membership_status_changed', [ __CLASS__, 'bust_for_owner' ] );
		\add_action( 'newspack_reader_verified', [ __CLASS__, 'bust_for_user' ] );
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
				'args'                => [
					'url' => [
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					],
				],
			]
		);
	}

	/**
	 * List the signed-in reader's My Account pages, marking the one the given page URL
	 * is on. Never cached by a proxy or the browser, as it is one reader's own data.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function api_get_items( \WP_REST_Request $request ): \WP_REST_Response {
		$page  = self::normalize_url( (string) $request->get_param( 'url' ) );
		$items = [];
		foreach ( self::get_cached_menu_items( \get_current_user_id() ) as $endpoint => $item ) {
			$items[] = [
				'endpoint' => (string) $endpoint,
				'label'    => $item['label'],
				'url'      => $item['url'],
				'current'  => '' !== $page && self::normalize_url( $item['url'] ) === $page,
			];
		}
		$response = new \WP_REST_Response( [ 'items' => $items ] );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * A URL without its fragment or trailing slash, to compare pages.
	 *
	 * @param string $url The URL.
	 * @return string
	 */
	private static function normalize_url( string $url ): string {
		return \untrailingslashit( (string) strtok( $url, '#' ) );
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
	 * A reader's My Account pages, from the object cache when they were built for
	 * this reader in this language within the last five minutes. Changes the busting
	 * hooks don't catch, like joining a group subscription, show after that. Only ever
	 * builds them for the signed-in user, as the account menu filters read the current user.
	 *
	 * @param int $user_id The signed-in reader.
	 * @return array<string, array{label: string, url: string}>
	 */
	public static function get_cached_menu_items( int $user_id ): array {
		$locale = \determine_locale();
		$cached = \wp_cache_get( self::get_cache_key( $user_id ), self::CACHE_GROUP );
		if ( is_array( $cached ) && ( $cached['locale'] ?? '' ) === $locale && isset( $cached['items'] ) && is_array( $cached['items'] ) ) {
			return $cached['items'];
		}
		$items = self::get_menu_items();
		\wp_cache_set(
			self::get_cache_key( $user_id ),
			[
				'locale' => $locale,
				'items'  => $items,
			],
			self::CACHE_GROUP,
			5 * MINUTE_IN_SECONDS
		);
		return $items;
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
	public static function bust_for_order( $order_id, $from = '', $to = '', $order = null ): void {
		if ( ! is_object( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = \wc_get_order( $order_id );
		}
		if ( is_object( $order ) && method_exists( $order, 'get_customer_id' ) ) {
			self::bust_cache( (int) $order->get_customer_id() );
		}
	}

	/**
	 * Forget the cached pages of the reader who owns a subscription or membership
	 * whose status changed.
	 *
	 * @param mixed $owned The subscription or user membership.
	 */
	public static function bust_for_owner( $owned ): void {
		if ( is_object( $owned ) && method_exists( $owned, 'get_user_id' ) ) {
			self::bust_cache( (int) $owned->get_user_id() );
		}
	}

	/**
	 * Forget the cached pages of a reader who just verified their account.
	 *
	 * @param mixed $user The reader.
	 */
	public static function bust_for_user( $user ): void {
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
		if ( \is_admin() || ! \is_user_logged_in() || ! Reader_Activation::is_enabled() ) {
			return false;
		}
		if ( ! Reader_Activation::should_render_auth_modal() ) {
			return false;
		}
		if ( My_Account::is_account_page() || empty( My_Account::get_endpoint_url() ) ) {
			return false;
		}
		/**
		 * Filters whether signed-in readers get the My Account drawer. When false, the account
		 * link and the My Account button go to the My Account page.
		 *
		 * @param bool $should_render Whether to render the drawer.
		 */
		return (bool) \apply_filters( 'newspack_my_account_drawer_enabled', true );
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
		if ( My_Account::woocommerce_owns_shell() && function_exists( 'wc_get_account_menu_items' ) ) {
			$tabs = \wc_get_account_menu_items();
		} else {
			$tabs = My_Account::get_tabs();
		}
		unset( $tabs['customer-logout'] );

		$items = [];
		foreach ( $tabs as $endpoint => $label ) {
			$items[ $endpoint ] = [
				'label' => (string) $label,
				'url'   => My_Account::get_endpoint_url( (string) $endpoint ),
			];
		}
		return $items;
	}

	/**
	 * Where signing out goes, as on the My Account page.
	 *
	 * @return string
	 */
	public static function get_sign_out_url(): string {
		if ( My_Account::woocommerce_owns_shell() && function_exists( 'wc_get_account_endpoint_url' ) ) {
			return \wp_logout_url( \wc_get_account_endpoint_url( 'customer-logout' ) );
		}
		return \wp_logout_url( \home_url( '/' ) );
	}

	/**
	 * The drawer's greeting: by first name when the reader has one, else without a name.
	 *
	 * @param \WP_User $user The reader.
	 * @return string Unescaped text.
	 */
	public static function get_greeting( \WP_User $user ): string {
		$first_name = trim( (string) $user->first_name );
		if ( '' === $first_name ) {
			return __( 'Welcome back.', 'newspack-plugin' );
		}
		/* translators: %s: the reader's first name. */
		return sprintf( __( 'Welcome back, %s.', 'newspack-plugin' ), $first_name );
	}

	/**
	 * Render the drawer.
	 */
	public static function render(): void {
		if ( ! self::should_render() ) {
			return;
		}
		$user = \wp_get_current_user();
		if ( ! $user->exists() ) {
			return;
		}
		// The drawer carries this user's name and email, so this page must never be page-cached, whatever cookies the request came with.
		if ( function_exists( 'batcache_cancel' ) ) {
			\batcache_cancel();
		}

		$greeting     = self::get_greeting( $user );
		$footer_items = \apply_filters( 'newspack_my_account_navigation_footer_items', [] );
		?>
		<dialog id="<?php echo \esc_attr( self::ELEMENT_ID ); ?>" class="newspack-ui newspack-ui__modal-container newspack-ui__modal-container--drawer newspack-reader-account-drawer" data-state="closed" aria-label="<?php \esc_attr_e( 'My Account', 'newspack-plugin' ); ?>">
			<div class="newspack-ui__modal-container__overlay"></div>
			<div class="newspack-ui__modal">
				<header class="newspack-ui__modal__header">
					<div class="newspack-reader-account-drawer__identity">
						<h2><?php echo \esc_html( $greeting ); ?></h2>
						<p class="newspack-reader-account-drawer__email newspack-ui__font--xs"><?php echo str_replace( '@', '@<wbr>', \esc_html( $user->user_email ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					</div>
					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php \esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>
				<section class="newspack-ui__modal__content">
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
				</section>
				<footer class="newspack-ui__modal__footer">
					<?php if ( ! empty( $footer_items ) && is_array( $footer_items ) ) : ?>
						<ul class="newspack-reader-account-drawer__footer-list newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
							<?php foreach ( $footer_items as $footer_item ) : ?>
								<?php
								if ( empty( $footer_item['url'] ) || empty( $footer_item['label'] ) ) {
									continue;
								}
								?>
								<li><a href="<?php echo \esc_url( $footer_item['url'] ); ?>"><?php echo \esc_html( $footer_item['label'] ); ?></a></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<div class="newspack-reader-account-drawer__sign-out">
						<a class="newspack-ui__button newspack-ui__button--ghost" href="<?php echo \esc_url( self::get_sign_out_url() ); ?>">
							<?php \esc_html_e( 'Sign out', 'newspack-plugin' ); ?>
							<?php Newspack_UI_Icons::print_svg( 'logout' ); ?>
						</a>
					</div>
				</footer>
			</div>
		</dialog>
		<?php
	}
}
My_Account_Drawer::init();
