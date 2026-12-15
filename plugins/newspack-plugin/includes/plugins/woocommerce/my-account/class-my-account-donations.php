<?php
/**
 * My Account: the Donations page, and keeping donations out of the Subscriptions and Orders pages.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Splits a reader's donations from their subscriptions and orders in My Account.
 */
class My_Account_Donations {
	/**
	 * Donations endpoint slug.
	 */
	const ENDPOINT = 'donations';

	/**
	 * Subscription statuses that still count as a recurring donation in progress.
	 */
	const LIVE_STATUSES = [ 'active', 'on-hold', 'pending-cancel', 'pending' ];

	/**
	 * Option: whether readers who haven't donated see the Donations page too.
	 */
	const EVERY_READER_OPTION = 'newspack_my_account_donations_for_everyone';

	/**
	 * Donation frequencies the Donate button offers, in order of preference.
	 */
	const DONATE_FREQUENCIES = [ 'month', 'once', 'year' ];

	/**
	 * Per-request memo of each reader's subscriptions, split by type.
	 *
	 * @var array<int, array{donations: \WC_Subscription[], subscriptions: \WC_Subscription[]}>
	 */
	private static $subscriptions_cache = [];

	/**
	 * Per-request memo of each reader's orders, split by where My Account lists them.
	 *
	 * @var array<int, array{donations: \WC_Order[], orders: \WC_Order[], excluded_ids: int[]}>
	 */
	private static $orders_cache = [];

	/**
	 * Per-request memo of each reader's listed donations.
	 *
	 * @var array<int, array{recurring: \WC_Subscription[], previous: array<\WC_Order|\WC_Subscription>}>
	 */
	private static $listed_cache = [];

	/**
	 * Per-request memo of when each past donation happened, by donation ID.
	 *
	 * @var array<int, int>
	 */
	private static $history_cache = [];

	/**
	 * Per-request memo of the section each single subscription or order page belongs to.
	 *
	 * @var array<string, string|null>
	 */
	private static $section_cache = [];

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		\add_filter( 'sanitize_option_' . self::EVERY_READER_OPTION, [ My_Account_Invoices::class, 'sanitize_toggle' ] );
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}
		\add_action( 'init', [ __CLASS__, 'register_hooks' ], 0 );
	}

	/**
	 * Register hooks once plugins have had the chance to choose the My Account version.
	 * Runs before WooCommerce registers its endpoints, so the Donations endpoint is among them.
	 */
	public static function register_hooks() {
		if ( ! function_exists( 'wc_get_orders' ) || version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '<' ) ) {
			return;
		}
		\add_filter( 'woocommerce_get_query_vars', [ __CLASS__, 'add_query_var' ] );
		\add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'add_menu_item' ], 999 );
		\add_action( 'wp_loaded', [ __CLASS__, 'maybe_flush_rewrite_rules' ] );
		\add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', [ __CLASS__, 'endpoint_title' ] );
		\add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', [ __CLASS__, 'render_endpoint' ] );
		\add_action( 'woocommerce_account_subscriptions_endpoint', [ __CLASS__, 'start_excluding_donation_subscriptions' ], 1 );
		\add_action( 'woocommerce_account_subscriptions_endpoint', [ __CLASS__, 'stop_excluding_donation_subscriptions' ], PHP_INT_MAX );
		\add_filter( 'woocommerce_my_account_my_orders_query', [ __CLASS__, 'filter_orders_query' ] );
		\add_filter( 'wcs_my_account_redirect_to_single_subscription', [ __CLASS__, 'redirect_to_single_subscription' ], PHP_INT_MAX );
		\add_filter( 'woocommerce_get_endpoint_url', [ __CLASS__, 'subscriptions_endpoint_url' ], 11, 2 );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_hidden_endpoints' ] );
		\add_action( 'init', [ __CLASS__, 'register_host_endpoint_hooks' ], 7 );
	}

	/**
	 * The endpoint that hosts a reader's donations: an integration's page that
	 * declares the `donations` section, or else the Donations endpoint.
	 *
	 * @return string
	 */
	public static function get_host_endpoint(): string {
		$host = Reader_Activation\Integrations::get_my_account_section_endpoint( self::ENDPOINT );
		return $host ? $host : self::ENDPOINT;
	}

	/**
	 * Whether an integration's page hosts the reader's donations.
	 *
	 * @return bool
	 */
	public static function is_hosted_by_integration(): bool {
		return self::ENDPOINT !== self::get_host_endpoint();
	}

	/**
	 * List the reader's donations after the content of the integration page that
	 * hosts them. Runs once integrations have registered their endpoints.
	 */
	public static function register_host_endpoint_hooks() {
		if ( self::is_hosted_by_integration() ) {
			\add_action( 'woocommerce_account_' . self::get_host_endpoint() . '_endpoint', [ __CLASS__, 'render_host_endpoint' ], 20 );
		}
	}

	/**
	 * Generate the Donations endpoint's rewrite rule whenever the stored rules lack one.
	 *
	 * Checks for the rule rather than recording that a flush ran, because any later
	 * flush while the endpoint is not registered drops the rule again. Skips when the
	 * endpoint is not registered, which would otherwise flush on every request.
	 */
	public static function maybe_flush_rewrite_rules() {
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! in_array( self::ENDPOINT, array_column( (array) $wp_rewrite->endpoints, 1 ), true ) ) {
			return;
		}
		$rules = \get_option( 'rewrite_rules' );
		if ( empty( $rules ) || ! is_array( $rules ) ) {
			return;
		}
		$needle = '/' . self::ENDPOINT . '(';
		foreach ( array_keys( $rules ) as $pattern ) {
			if ( str_contains( (string) $pattern, $needle ) ) {
				return;
			}
		}
		\flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
	}

	/**
	 * Add the Donations endpoint to WooCommerce's account query vars.
	 *
	 * @param array $query_vars Query vars.
	 * @return array
	 */
	public static function add_query_var( $query_vars ) {
		$query_vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $query_vars;
	}

	/**
	 * Whether the publisher shows the Donations page to readers who haven't donated, with
	 * a way to donate. Off by default, so only donors see it.
	 *
	 * @return bool
	 */
	public static function shows_to_every_reader(): bool {
		return Donations::is_platform_wc() && \wp_validate_boolean( \get_option( self::EVERY_READER_OPTION, false ) );
	}

	/**
	 * Whether the current reader sees the Donations page: they have a donation to list,
	 * or the publisher shows the page to every reader.
	 *
	 * @return bool
	 */
	public static function current_user_has_donations_page(): bool {
		return self::shows_to_every_reader() || self::user_has_donations( \get_current_user_id() );
	}

	/**
	 * Where the Donate button on an empty Donations page goes: the site's donation page
	 * when it has a published one, where the reader picks an amount, or else the modal
	 * checkout for the first donation frequency the site offers.
	 *
	 * @return array{url: string, checkout: bool}|null Null when there's nowhere to donate.
	 */
	public static function get_donate_link(): ?array {
		$page_id = (int) \get_option( Donations::DONATION_PAGE_ID_OPTION, 0 );
		if ( $page_id && 'page' === \get_post_type( $page_id ) && 'publish' === \get_post_status( $page_id ) ) {
			return [
				'url'      => (string) \get_permalink( $page_id ),
				'checkout' => false,
			];
		}
		$settings = \get_option( Donations::DONATION_SETTINGS_OPTION, [] );
		$disabled = is_array( $settings ) ? (array) ( $settings['disabledFrequencies'] ?? [] ) : [];
		$products = Donations::get_donation_product_child_products_ids();
		foreach ( self::DONATE_FREQUENCIES as $frequency ) {
			$product = empty( $disabled[ $frequency ] ) && ! empty( $products[ $frequency ] ) ? \wc_get_product( $products[ $frequency ] ) : null;
			if ( $product && 'publish' === $product->get_status() ) {
				return [
					'url'      => \add_query_arg(
						[
							'newspack_checkout' => 1,
							'product_id'        => $product->get_id(),
						],
						\home_url( '/' )
					),
					'checkout' => true,
				];
			}
		}
		return null;
	}

	/**
	 * For a reader who hasn't donated: a line saying so, and a Donate button when the site
	 * has somewhere to donate.
	 */
	public static function render_donate_callout(): void {
		$link   = self::get_donate_link();
		$action = '';
		if ( $link ) {
			if ( $link['checkout'] && class_exists( '\Newspack_Blocks\Modal_Checkout' ) ) {
				\Newspack_Blocks\Modal_Checkout::enqueue_modal();
			}
			$action = sprintf(
				'<a href="%1$s" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--small newspack-ui__button--medium-on-mobile%2$s" data-title="%3$s">%4$s</a>',
				esc_url( $link['url'] ),
				$link['checkout'] ? ' newspack-my-account__donate' : '',
				esc_attr__( 'Donate', 'newspack-plugin' ),
				esc_html__( 'Donate', 'newspack-plugin' )
			);
		}
		echo '<section class="newspack-my-account__donations newspack-my-account__donations--empty">';
		My_Account_Gift_Subscriptions::render_callout( '', __( 'You haven’t made a donation yet.', 'newspack-plugin' ), $action );
		echo '</section>';
	}

	/**
	 * Add "Donations" for a reader who has a donation to list, or for every reader when the
	 * publisher shows the page to everyone, unless an integration's page hosts donations. Runs before Newspack's base menu filter, so the
	 * verification gate and `newspack_my_account_disabled_pages` apply to it like any
	 * other item; the v1 menu filter then places it.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function add_menu_item( $items ) {
		if ( ! self::is_hosted_by_integration() && self::current_user_has_donations_page() ) {
			$items[ self::ENDPOINT ] = __( 'Donations', 'newspack-plugin' );
		}
		return $items;
	}

	/**
	 * Title of the Donations page.
	 *
	 * @return string
	 */
	public static function endpoint_title() {
		return __( 'Donations', 'newspack-plugin' );
	}

	/**
	 * Clear the per-request memos.
	 */
	public static function reset_cache() {
		self::$subscriptions_cache = [];
		self::$orders_cache        = [];
		self::$listed_cache        = [];
		self::$history_cache       = [];
		self::$section_cache       = [];
		My_Account_Subscriptions::reset_cache();
		My_Account_One_Time_Access::reset_cache();
		My_Account_Institution_Access::reset_cache();
	}

	/**
	 * Whether a subscription is a recurring donation.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function is_donation_subscription( $subscription ): bool {
		return WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription );
	}

	/**
	 * A reader's subscriptions, recurring donations apart from the rest.
	 *
	 * Includes what WooCommerce Subscriptions lists for the reader, such as a group
	 * subscription they belong to.
	 *
	 * @param int $user_id User ID.
	 * @return array{donations: \WC_Subscription[], subscriptions: \WC_Subscription[]}
	 */
	public static function get_user_subscriptions( int $user_id ): array {
		if ( isset( self::$subscriptions_cache[ $user_id ] ) ) {
			return self::$subscriptions_cache[ $user_id ];
		}
		$split = [
			'donations'     => [],
			'subscriptions' => [],
		];
		foreach ( self::get_users_subscriptions_with_donations( $user_id ) as $subscription_id => $subscription ) {
			$split[ self::is_donation_subscription( $subscription ) ? 'donations' : 'subscriptions' ][ $subscription_id ] = $subscription;
		}
		self::$subscriptions_cache[ $user_id ] = $split;
		return $split;
	}

	/**
	 * Every subscription WooCommerce Subscriptions lists for the reader, whichever
	 * page is rendering.
	 *
	 * Two filters change that list by page: the Subscriptions page leaves recurring
	 * donations out, and WooCommerce Subscriptions Gifting leaves a recipient's gifts
	 * off the billing address form. Both are lifted for this lookup and put back for
	 * the page. Use it when an answer about the reader, such as whether they are a
	 * donor, must not change with the page it is asked on.
	 *
	 * @param int $user_id User ID.
	 * @return \WC_Subscription[] Keyed by subscription ID.
	 */
	public static function get_users_subscriptions_with_donations( int $user_id ): array {
		if ( $user_id <= 0 || ! function_exists( 'wcs_get_users_subscriptions' ) ) {
			return [];
		}
		// Callback and accepted-args count, in the order the filters are registered.
		$page_filters = [
			[ 'WCSG_Recipient_Addresses::get_users_subscriptions', 2 ],
			[ [ __CLASS__, 'exclude_donation_subscriptions' ], 1 ],
		];
		$lifted       = [];
		foreach ( $page_filters as [ $callback, $accepted_args ] ) {
			$priority = \has_filter( 'wcs_get_users_subscriptions', $callback );
			if ( false !== $priority ) {
				\remove_filter( 'wcs_get_users_subscriptions', $callback, $priority );
				$lifted[] = [ $callback, $priority, $accepted_args ];
			}
		}
		try {
			$subscriptions = \wcs_get_users_subscriptions( $user_id );
		} finally {
			foreach ( $lifted as [ $callback, $priority, $accepted_args ] ) {
				\add_filter( 'wcs_get_users_subscriptions', $callback, $priority, $accepted_args );
			}
		}
		return (array) $subscriptions;
	}

	/**
	 * A reader's orders: one-off donations, the orders the Orders page lists, and the
	 * IDs it leaves out. It leaves out donations and every payment for a subscription,
	 * which the subscription's own page lists in its billing history.
	 *
	 * @param int $user_id User ID.
	 * @return array{donations: \WC_Order[], orders: \WC_Order[], excluded_ids: int[]}
	 */
	public static function get_user_orders( int $user_id ): array {
		if ( isset( self::$orders_cache[ $user_id ] ) ) {
			return self::$orders_cache[ $user_id ];
		}
		$split = [
			'donations'    => [],
			'orders'       => [],
			'excluded_ids' => [],
		];
		if ( ! $user_id || ! function_exists( 'wc_get_orders' ) ) {
			self::$orders_cache[ $user_id ] = $split;
			return $split;
		}

		$subscription_order_ids = [];
		$user_subscriptions     = self::get_user_subscriptions( $user_id );
		foreach ( array_merge( $user_subscriptions['donations'], $user_subscriptions['subscriptions'] ) as $subscription ) {
			foreach ( $subscription->get_related_orders( 'ids', 'any' ) as $order_id ) {
				$subscription_order_ids[ (int) $order_id ] = true;
			}
		}
		$split['excluded_ids'] = array_keys( $subscription_order_ids );

		$query = [
			'customer_id' => $user_id,
			'status'      => array_values( array_diff( array_keys( \wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ) ),
			'limit'       => -1,
		];
		if ( ! empty( $split['excluded_ids'] ) ) {
			$query['exclude'] = $split['excluded_ids']; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Only the reader's own subscription orders, within a query already limited to that reader.
		}
		foreach ( \wc_get_orders( $query ) as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$order_id = (int) $order->get_id();
			if ( function_exists( 'wcs_order_contains_renewal' ) && \wcs_order_contains_renewal( $order ) ) {
				$split['excluded_ids'][] = $order_id;
			} elseif ( self::is_donation_only_order( $order ) ) {
				$split['donations'][]    = $order;
				$split['excluded_ids'][] = $order_id;
			} else {
				$split['orders'][] = $order;
			}
		}
		self::$orders_cache[ $user_id ] = $split;
		return $split;
	}

	/**
	 * Whether the reader has subscriptions other than recurring donations.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_has_subscriptions( int $user_id ): bool {
		return ! empty( self::get_user_subscriptions( $user_id )['subscriptions'] );
	}

	/**
	 * Whether the Subscriptions page shows the current reader: every signed-in reader
	 * while the site has plans to subscribe to, which the page offers a reader who has
	 * nothing there yet. Without plans, only a reader the page has something for.
	 *
	 * @return bool
	 */
	public static function current_user_has_subscriptions_page(): bool {
		$user_id = \get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		return self::current_user_has_subscriptions_listed() || ! empty( My_Account_Subscriptions::get_subscribe_tiers() );
	}

	/**
	 * Whether the Subscriptions page lists anything for the current reader: a subscription
	 * other than a recurring donation, a gift they gave or a way to give one, access from
	 * a one-time purchase or an institution, or a membership that no subscription granted,
	 * which the page lists when the site shows those memberships there.
	 *
	 * @return bool
	 */
	public static function current_user_has_subscriptions_listed(): bool {
		$user_id = \get_current_user_id();
		if ( self::user_has_subscriptions( $user_id ) || Gift_Subscriptions::get_given_gifts( $user_id ) || My_Account_Gift_Subscriptions::can_give( $user_id ) || My_Account_One_Time_Access::user_has_entries( $user_id ) || My_Account_Institution_Access::user_has_entries( $user_id ) ) {
			return true;
		}
		return Memberships::get_show_on_subscription_tab_setting() && ! empty( WooCommerce_My_Account::get_memberships_without_subs() );
	}

	/**
	 * Whether the reader has a donation to list, recurring or one-off.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_has_donations( int $user_id ): bool {
		return ! empty( self::get_user_subscriptions( $user_id )['donations'] ) || ! empty( self::get_user_orders( $user_id )['donations'] );
	}

	/**
	 * Whether the reader's WooCommerce donations are listed after the content of an
	 * integration's My Account page. True only on the page that hosts the donations
	 * section, while this class lists donations there, for a reader who has a donation to list.
	 *
	 * A host can check it to leave out its own empty state, so the page reads as one
	 * list of donations. A host can also hold its donations back with the
	 * `newspack_my_account_append_donations` filter, which makes this false.
	 *
	 * @param string $endpoint The integration page's endpoint slug.
	 * @param int    $user_id  User ID.
	 * @return bool
	 */
	public static function appends_donations_to( string $endpoint, int $user_id ): bool {
		return self::is_hosted_by_integration()
			&& self::get_host_endpoint() === $endpoint
			&& false !== \has_action( 'woocommerce_account_' . $endpoint . '_endpoint', [ __CLASS__, 'render_host_endpoint' ] )
			&& ! self::host_holds_back_donations( $user_id )
			&& self::user_has_donations( $user_id );
	}

	/**
	 * Whether the integration page that hosts donations asks for the reader's WooCommerce
	 * donations to be left off it, such as while it asks the reader to confirm their email.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function host_holds_back_donations( int $user_id ): bool {
		/**
		 * Filters whether the reader's WooCommerce donations are listed after the content of
		 * the integration page that hosts them.
		 *
		 * @param bool   $append   Whether to list them. Default true.
		 * @param string $endpoint The hosting page's endpoint slug.
		 * @param int    $user_id  User ID.
		 */
		return ! \apply_filters( 'newspack_my_account_append_donations', true, self::get_host_endpoint(), $user_id );
	}

	/**
	 * Whether the Orders page has anything to list for the reader.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_has_listed_orders( int $user_id ): bool {
		return ! empty( self::get_user_orders( $user_id )['orders'] );
	}

	/**
	 * The subscription the Subscriptions page sends the reader to, when they have exactly
	 * one subscription other than recurring donations.
	 *
	 * @param int $user_id User ID.
	 * @return \WC_Subscription|null
	 */
	public static function get_single_subscription( int $user_id ) {
		$subscriptions = self::get_user_subscriptions( $user_id )['subscriptions'];
		if ( 1 !== count( $subscriptions ) || ! \apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) ) {
			return null;
		}
		return reset( $subscriptions );
	}

	/**
	 * Remove recurring donations from a list of subscriptions.
	 *
	 * @param \WC_Subscription[] $subscriptions Subscriptions.
	 * @return \WC_Subscription[]
	 */
	public static function exclude_donation_subscriptions( $subscriptions ) {
		return array_filter(
			(array) $subscriptions,
			function( $subscription ) {
				return ! self::is_donation_subscription( $subscription );
			}
		);
	}

	/**
	 * Leave recurring donations out of the Subscriptions page's list, and its pagination.
	 * Scoped to the page, since the same function feeds emails and access checks.
	 */
	public static function start_excluding_donation_subscriptions() {
		\add_filter( 'wcs_get_users_subscriptions', [ __CLASS__, 'exclude_donation_subscriptions' ], 100 );
	}

	/**
	 * Stop leaving recurring donations out once the Subscriptions page has rendered.
	 */
	public static function stop_excluding_donation_subscriptions() {
		\remove_filter( 'wcs_get_users_subscriptions', [ __CLASS__, 'exclude_donation_subscriptions' ], 100 );
	}

	/**
	 * Leave donations and subscription payments out of the Orders page's query.
	 *
	 * @param array $args Query args for wc_get_orders().
	 * @return array
	 */
	public static function filter_orders_query( $args ) {
		$user_id = isset( $args['customer'] ) && is_numeric( $args['customer'] ) ? (int) $args['customer'] : \get_current_user_id();
		$exclude = self::get_user_orders( $user_id )['excluded_ids'];
		if ( ! empty( $exclude ) ) {
			$args['exclude'] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $args['exclude'] ?? [] ) ), $exclude ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Only the reader's own orders, within a query already limited to that reader.
		}
		return $args;
	}

	/**
	 * Count only subscriptions other than recurring donations when WooCommerce Subscriptions
	 * decides whether to send the reader straight to their only subscription.
	 *
	 * WooCommerce Subscriptions asks only when the reader has exactly one subscription, so
	 * this declines when that one is a donation; `subscriptions_endpoint_url()` covers a
	 * single subscription alongside donations.
	 *
	 * @param bool $redirect Whether to redirect.
	 * @return bool
	 */
	public static function redirect_to_single_subscription( $redirect ) {
		if ( ! $redirect ) {
			return false;
		}
		return 1 === count( self::get_user_subscriptions( \get_current_user_id() )['subscriptions'] );
	}

	/**
	 * Point the Subscriptions page at the reader's only subscription other than donations.
	 *
	 * @param string $url      Endpoint URL.
	 * @param string $endpoint Endpoint.
	 * @return string
	 */
	public static function subscriptions_endpoint_url( $url, $endpoint ) {
		if ( 'subscriptions' !== $endpoint || ! function_exists( 'is_account_page' ) || ! ( \is_account_page() || ( function_exists( 'is_order_received_page' ) && \is_order_received_page() ) ) ) {
			return $url;
		}
		$subscription = self::get_single_subscription( \get_current_user_id() );
		return $subscription ? $subscription->get_view_order_url() : $url;
	}

	/**
	 * The section of My Account a subscription or order belongs to: the endpoint that
	 * hosts donations, `subscriptions` or `orders`.
	 *
	 * @param \WC_Order|\WC_Subscription $order Order or subscription.
	 * @return string
	 */
	public static function get_section( $order ): string {
		if ( function_exists( 'wcs_is_subscription' ) && \wcs_is_subscription( $order ) ) {
			return self::is_donation_subscription( $order ) ? self::get_host_endpoint() : 'subscriptions';
		}
		$subscriptions = function_exists( 'wcs_get_subscriptions_for_order' ) ? \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] ) : [];
		if ( ! empty( $subscriptions ) ) {
			foreach ( $subscriptions as $subscription ) {
				if ( ! self::is_donation_subscription( $subscription ) ) {
					return 'subscriptions';
				}
			}
			return self::get_host_endpoint();
		}
		return self::is_donation_only_order( $order ) ? self::get_host_endpoint() : 'orders';
	}

	/**
	 * Whether every line item in an order is a donation. An order that also buys
	 * something else stays on the Orders page, since its total is not all a donation.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function is_donation_only_order( $order ): bool {
		$items = $order->get_items();
		if ( empty( $items ) ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( ! Donations::is_donation_product( $item->get_product_id() ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The section the current single subscription or order page belongs to.
	 *
	 * @return string|null The section, or null when the page is not a single subscription or order.
	 */
	public static function get_current_section(): ?string {
		if ( ! function_exists( 'WC' ) || ! isset( \WC()->query ) ) {
			return null;
		}
		$endpoint = \WC()->query->get_current_endpoint();
		if ( ! in_array( $endpoint, [ 'view-subscription', 'view-order' ], true ) ) {
			return null;
		}
		$id        = \absint( \get_query_var( $endpoint ) );
		$cache_key = $endpoint . ':' . $id;
		if ( array_key_exists( $cache_key, self::$section_cache ) ) {
			return self::$section_cache[ $cache_key ];
		}
		if ( ! $id || ! \current_user_can( 'view_order', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-order and view-subscription endpoints.
			self::$section_cache[ $cache_key ] = null;
			return null;
		}
		if ( 'view-subscription' === $endpoint ) {
			$object = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $id ) : null;
		} else {
			$object = \wc_get_order( $id );
		}
		self::$section_cache[ $cache_key ] = $object ? self::get_section( $object ) : null;
		return self::$section_cache[ $cache_key ];
	}

	/**
	 * How the Donations page names a recurring donation: by how often it renews.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function get_frequency_label( $subscription ): string {
		return self::get_donation_label_for_period( self::get_single_period( $subscription ) );
	}

	/**
	 * How My Account names a recurring donation that renews over a period.
	 *
	 * @param string $period One of day, week, month or year; anything else, such as an empty string for a
	 *                       donation that renews every two months, reads as recurring.
	 * @return string
	 */
	public static function get_donation_label_for_period( string $period ): string {
		switch ( $period ) {
			case 'day':
				return __( 'Daily donation', 'newspack-plugin' );
			case 'week':
				return __( 'Weekly donation', 'newspack-plugin' );
			case 'month':
				return __( 'Monthly donation', 'newspack-plugin' );
			case 'year':
				return __( 'Yearly donation', 'newspack-plugin' );
			default:
				return __( 'Recurring donation', 'newspack-plugin' );
		}
	}

	/**
	 * The period a subscription renews over when it renews every single period, such as
	 * `month` for monthly; an empty string for every two months, say, or longer.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function get_single_period( $subscription ): string {
		return 1 === (int) $subscription->get_billing_interval() ? (string) $subscription->get_billing_period() : '';
	}

	/**
	 * The reader's donations as listed on the Donations page: recurring donations
	 * still in progress, and previous donations (every one-time order except checkout drafts,
	 * and every recurring donation that has ended, whatever its status), newest first.
	 *
	 * @param int $user_id User ID.
	 * @return array{recurring: \WC_Subscription[], previous: array<\WC_Order|\WC_Subscription>}
	 */
	public static function get_listed_donations( int $user_id ): array {
		if ( isset( self::$listed_cache[ $user_id ] ) ) {
			return self::$listed_cache[ $user_id ];
		}
		$recurring = [];
		$previous  = [];
		foreach ( self::get_user_orders( $user_id )['donations'] as $order ) {
			$previous[] = [ self::get_history_timestamp( $order ), $order ];
		}
		foreach ( self::get_user_subscriptions( $user_id )['donations'] as $subscription ) {
			if ( $subscription->has_status( self::LIVE_STATUSES ) ) {
				$recurring[] = $subscription;
			} else {
				$previous[] = [ self::get_history_timestamp( $subscription ), $subscription ];
			}
		}
		usort(
			$previous,
			function ( $a, $b ) {
				return $b[0] <=> $a[0];
			}
		);
		self::$listed_cache[ $user_id ] = [
			'recurring' => $recurring,
			'previous'  => array_column( $previous, 1 ),
		];
		return self::$listed_cache[ $user_id ];
	}

	/**
	 * Order statuses that mean a payment was taken: the paid statuses, and refunded.
	 *
	 * @return string[]
	 */
	private static function get_paid_order_statuses(): array {
		return array_merge( \wc_get_is_paid_statuses(), [ 'refunded' ] );
	}

	/**
	 * When a past donation happened: the date of a subscription's latest paid parent,
	 * renewal or switch order, or its start (else its creation date) when it was never paid; an order's date.
	 * Memoised per donation.
	 *
	 * @param \WC_Order|\WC_Subscription $donation Order or subscription.
	 * @return int Timestamp, or 0 when an order has no date.
	 */
	public static function get_history_timestamp( $donation ): int {
		$id = (int) $donation->get_id();
		if ( isset( self::$history_cache[ $id ] ) ) {
			return self::$history_cache[ $id ];
		}
		if ( is_a( $donation, 'WC_Subscription' ) ) {
			$timestamp = self::get_last_payment_timestamp( $donation );
			if ( ! $timestamp ) {
				$timestamp = (int) $donation->get_time( 'start' );
			}
			if ( ! $timestamp ) {
				$timestamp = (int) $donation->get_time( 'date_created' );
			}
		} else {
			$created   = $donation->get_date_created();
			$timestamp = $created ? $created->getTimestamp() : 0;
		}
		self::$history_cache[ $id ] = $timestamp;
		return $timestamp;
	}

	/**
	 * When a subscription last took a payment: the date of its newest paid parent,
	 * renewal or switch order. Orders are loaded newest first and the walk stops at the
	 * first paid one, so a long-running donor costs a few loads, not one per payment.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param bool             $kept_only    Whether to skip refunded and zero-total orders, which took no money.
	 * @return int Timestamp, or 0 when no order was ever paid, or none kept money when `$kept_only`.
	 */
	public static function get_last_payment_timestamp( $subscription, bool $kept_only = false ): int {
		foreach ( (array) $subscription->get_related_orders( 'ids', [ 'parent', 'renewal', 'switch' ] ) as $order_id ) {
			$order = \wc_get_order( $order_id );
			if ( $order && $kept_only && ( $order->has_status( 'refunded' ) || (float) $order->get_total() <= 0 ) ) {
				continue;
			}
			if ( $order && $order->has_status( self::get_paid_order_statuses() ) ) {
				$paid_on = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
				return $paid_on ? $paid_on->getTimestamp() : 0;
			}
		}
		return 0;
	}

	/**
	 * The date of a past donation, formatted for the site.
	 *
	 * @param \WC_Order|\WC_Subscription $donation Order or subscription.
	 * @return string
	 */
	public static function get_history_date_label( $donation ): string {
		return self::format_timestamp( self::get_history_timestamp( $donation ) );
	}

	/**
	 * A timestamp as an absolute date in the site's format and timezone.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string Empty when there is no timestamp.
	 */
	public static function format_timestamp( int $timestamp ): string {
		if ( ! $timestamp ) {
			return '';
		}
		return \wp_date( \wc_date_format(), $timestamp );
	}

	/**
	 * A timestamp as an absolute date and time in the site's formats and timezone.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string Empty when there is no timestamp.
	 */
	public static function format_timestamp_with_time( int $timestamp ): string {
		if ( ! $timestamp ) {
			return '';
		}
		return sprintf(
			/* translators: 1: date, 2: time. */
			_x( '%1$s at %2$s', 'date and time', 'newspack-plugin' ),
			\wp_date( \wc_date_format(), $timestamp ),
			\wp_date( \wc_time_format(), $timestamp )
		);
	}

	/**
	 * A note's date and time in the site's formats and timezone.
	 *
	 * @param string $gmt_date MySQL date in UTC, as in a note's comment_date_gmt.
	 * @return string Empty when there is no date or it cannot be parsed.
	 */
	public static function format_note_date( string $gmt_date ): string {
		$timestamp = $gmt_date ? strtotime( $gmt_date . ' UTC' ) : false;
		return $timestamp ? self::format_timestamp_with_time( $timestamp ) : '';
	}

	/**
	 * A subscription date as an absolute date in the site's format, never as relative wording.
	 *
	 * Dates a subscription does not have fall back to WooCommerce Subscriptions' own text for them.
	 * So does the next payment of a subscription that is not active, as in WooCommerce Subscriptions.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param string           $date_type    Date type, such as 'next_payment' or 'end'.
	 * @return string
	 */
	public static function format_subscription_date( \WC_Subscription $subscription, string $date_type ): string {
		$timestamp = (int) $subscription->get_time( $date_type );
		if ( $timestamp > 0 && ( 'next_payment' !== $date_type || $subscription->has_status( 'active' ) ) ) {
			return (string) \apply_filters( 'woocommerce_subscription_date_to_display', self::format_timestamp( $timestamp ), $date_type, $subscription );
		}
		return (string) $subscription->get_date_to_display( $date_type );
	}

	/**
	 * A subscription date as escaped HTML, relative within 30 days of now and absolute beyond.
	 *
	 * A relative date is a time element carrying the full date in the site's format as its title.
	 * Dates a subscription does not have, and the next payment of one that is not active, fall back as in format_subscription_date().
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param string           $date_type    Date type, such as 'next_payment' or 'last_order_date_created'.
	 * @return string
	 */
	public static function format_subscription_date_html( \WC_Subscription $subscription, string $date_type ): string {
		$timestamp = (int) $subscription->get_time( $date_type );
		$now       = time();
		if ( $timestamp <= 0 || ( 'next_payment' === $date_type && ! $subscription->has_status( 'active' ) ) || abs( $timestamp - $now ) >= 30 * DAY_IN_SECONDS ) {
			return \esc_html( self::format_subscription_date( $subscription, $date_type ) );
		}
		$difference = \human_time_diff( $now, $timestamp );
		$relative   = $timestamp > $now
			/* translators: %s: human time difference, such as "3 days". */
			? sprintf( __( 'In %s', 'woocommerce-subscriptions' ), $difference )
			/* translators: %s: human time difference, such as "3 days". */
			: sprintf( __( '%s ago', 'woocommerce-subscriptions' ), $difference );
		$relative = \apply_filters( 'woocommerce_subscription_date_to_display', $relative, $date_type, $subscription );
		return sprintf(
			'<time datetime="%1$s" title="%2$s">%3$s</time>',
			\esc_attr( \wp_date( 'c', $timestamp ) ),
			\esc_attr( self::format_timestamp( $timestamp ) ),
			\esc_html( $relative )
		);
	}

	/**
	 * How often a past donation recurs, for the Frequency column.
	 *
	 * @param \WC_Order|\WC_Subscription $donation Order or subscription.
	 * @return string
	 */
	public static function get_frequency_column_label( $donation ): string {
		if ( ! is_a( $donation, 'WC_Subscription' ) ) {
			return __( 'One-time', 'newspack-plugin' );
		}
		return WooCommerce_Subscriptions::get_frequency_label( $donation->get_billing_period(), (int) $donation->get_billing_interval() );
	}

	/**
	 * Render the Donations page: the giving summary on its first page, live recurring
	 * donations, then previous donations, paginated.
	 *
	 * @param int|string $current_page Page number, from the endpoint's value.
	 */
	public static function render_endpoint( $current_page = 1 ) {
		self::render_donations( $current_page, 2, true );
	}

	/**
	 * Render a page of the reader's donations.
	 *
	 * @param int|string $current_page        Page number, from the endpoint's value.
	 * @param int        $heading_level       Level of the section headings: 2 on the Donations page, 3 under a host page's own title.
	 * @param bool       $with_giving_summary Whether the first page opens with the giving summary.
	 */
	private static function render_donations( $current_page, int $heading_level, bool $with_giving_summary = false ) {
		$user_id        = \get_current_user_id();
		$current_page   = max( 1, \absint( $current_page ) );
		$per_page       = max( 1, (int) \get_option( 'posts_per_page' ) );
		$donations      = self::get_listed_donations( $user_id );
		$recurring      = $donations['recurring'];
		$previous       = $donations['previous'];
		$max_num_pages = (int) max( 1, ceil( count( $previous ) / $per_page ) );
		$recurring     = 1 === $current_page ? $recurring : [];
		$previous      = array_slice( $previous, ( $current_page - 1 ) * $per_page, $per_page );
		$giving_summary = $with_giving_summary && 1 === $current_page ? My_Account_Invoices::get_giving_summary( $user_id ) : null;

		\wc_get_template(
			'myaccount/my-donations.php',
			[
				'recurring_donations' => $recurring,
				'previous_donations'  => $previous,
				'current_page'        => $current_page,
				'max_num_pages'       => $max_num_pages,
				'heading_level'       => $heading_level,
				'giving_summary'      => $giving_summary,
			]
		);
	}

	/**
	 * Render the reader's donations after the content of the integration page that
	 * hosts them, when they have made a donation through WooCommerce.
	 *
	 * @param int|string $current_page Page number, from the endpoint's value.
	 */
	public static function render_host_endpoint( $current_page = 1 ) {
		$user_id = \get_current_user_id();
		if ( self::host_holds_back_donations( $user_id ) ) {
			return;
		}
		if ( self::user_has_donations( $user_id ) ) {
			self::render_donations( $current_page, 3 );
		}
	}

	/**
	 * Send readers away from My Account pages whose tab is hidden: the Donations page to
	 * the integration page that hosts donations, or, when none does, to My Account for a
	 * reader who doesn't see it; and the Subscriptions page to My Account when it has
	 * nothing for the reader.
	 */
	public static function redirect_hidden_endpoints() {
		if ( ! \is_user_logged_in() || ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		global $wp;
		$current_url = \trailingslashit( \home_url( $wp->request ) );
		if ( isset( $wp->query_vars[ self::ENDPOINT ] ) && self::is_hosted_by_integration() ) {
			\wp_safe_redirect( \wc_get_account_endpoint_url( self::get_host_endpoint() ) );
			exit;
		}
		if ( \trailingslashit( \wc_get_account_endpoint_url( self::ENDPOINT ) ) === $current_url && ! self::current_user_has_donations_page() ) {
			\wp_safe_redirect( \wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
		if ( isset( $wp->query_vars['subscriptions'] ) && ! self::current_user_has_subscriptions_page() ) {
			\wp_safe_redirect( \wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
	}
}
My_Account_Donations::init();
