<?php
/**
 * Printable invoices and billing history statements in My Account.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Printable invoices for a reader's single payments, and billing history statements
 * of a reader's donations for a year or all time.
 *
 * Invoice:   /my-account/invoice/{order_id}/
 * Statement: /my-account/billing-statement/?period={all|YYYY}
 *
 * The Billing history section, its button and modal render at the end of the
 * Donations tab, through the `newspack_my_account_billing_history` action.
 *
 * A donation or subscription payment opens its invoice in place of WooCommerce's
 * order page, which sends the reader on to wherever the payment lives now. Other
 * orders keep their order page.
 */
class My_Account_Invoices {
	const INVOICE_ENDPOINT        = 'invoice';
	const STATEMENT_ENDPOINT      = 'billing-statement';
	const PERIOD_PARAM            = 'period';
	const ALL_TIME                = 'all';
	const FOOTER_OPTION           = 'newspack_reader_revenue_invoice_footer';
	const CANCEL_MESSAGE_OPTION   = 'newspack_reader_revenue_cancel_donation_message';
	const GIVING_SUMMARY_OPTION   = 'newspack_my_account_giving_summary';
	const STATEMENTS_OPTION       = 'newspack_my_account_donation_statements';
	const BILLING_HISTORY_ACTION  = 'newspack_my_account_billing_history';
	const BILLING_HISTORY_MODAL   = 'billing-history';
	const VISIBLE_YEARS           = 2;
	const CACHE_GROUP             = 'newspack';
	const PERIODS_CACHE_KEY       = 'my_account_statement_periods_';
	const LAST_CHANGED_KEY        = 'my_account_statement_last_changed_';
	const REWRITE_FLUSH_LOCK      = 'newspack_my_account_invoices_rewrite_flush';

	/**
	 * Whether the Billing history section has been printed on this request.
	 *
	 * @var bool
	 */
	private static bool $billing_history_printed = false;

	/**
	 * The title of the printable page being rendered, escaped.
	 *
	 * @var string
	 */
	private static string $document_title = '';

	/**
	 * Statement orders already loaded on this request, keyed by reader.
	 *
	 * @var array<int, \WC_Order[]>
	 */
	private static array $statement_orders = [];

	/**
	 * Frequency labels already worked out on this request, keyed by `order:{ID}` or `product:{ID}`.
	 *
	 * @var array<string, string>
	 */
	private static array $frequency_labels = [];

	/**
	 * Statement amounts already worked out on this request, keyed by order ID.
	 *
	 * @var array<int, array{amount: float, refunded: float}>
	 */
	private static array $statement_amounts = [];

	/**
	 * Readers whose orders are about to be written, touched again once the write is done.
	 *
	 * @var int[]
	 */
	private static array $pending_readers = [];

	/**
	 * Whether each order opens its invoice in place of an order page, keyed by order ID.
	 *
	 * @var array<int, bool>
	 */
	private static array $opens_invoice = [];

	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'sanitize_option_' . self::FOOTER_OPTION, [ __CLASS__, 'sanitize_footer' ] );
		\add_filter( 'sanitize_option_' . self::CANCEL_MESSAGE_OPTION, [ __CLASS__, 'sanitize_cancel_message' ] );
		\add_filter( 'sanitize_option_' . self::GIVING_SUMMARY_OPTION, [ __CLASS__, 'sanitize_toggle' ] );
		\add_filter( 'sanitize_option_' . self::STATEMENTS_OPTION, [ __CLASS__, 'sanitize_toggle' ] );
		\add_action( 'init', [ __CLASS__, 'register_hooks' ], 0 );
	}

	/**
	 * Register the endpoints and hooks once plugins have had the chance to choose the
	 * My Account version. Runs before WooCommerce registers its endpoints.
	 *
	 * @codeCoverageIgnore
	 */
	public static function register_hooks(): void {
		if ( ! Reader_Activation::is_enabled() || ! self::is_available() ) {
			return;
		}
		\add_filter( 'woocommerce_get_query_vars', [ __CLASS__, 'add_query_vars' ] );
		\add_action( 'wp_loaded', [ __CLASS__, 'maybe_flush_rewrite_rules' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'handle_request' ], 5 );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_view_order' ], 5 );
		\add_filter( 'woocommerce_get_view_order_url', [ __CLASS__, 'filter_view_order_url' ], 10, 2 );
		\add_filter( 'woocommerce_my_account_my_orders_actions', [ __CLASS__, 'add_invoice_action' ], 20, 2 );
		\add_action( self::BILLING_HISTORY_ACTION, [ __CLASS__, 'render_billing_history' ] );
		foreach ( [ 'woocommerce_order_status_changed', 'woocommerce_order_refunded', 'woocommerce_trash_order', 'woocommerce_untrash_order' ] as $order_hook ) {
			\add_action( $order_hook, [ __CLASS__, 'flush_statement_cache' ] );
		}
		foreach ( [ 'woocommerce_new_order', 'woocommerce_update_order' ] as $order_hook ) {
			\add_action( $order_hook, [ __CLASS__, 'flush_statement_cache' ], 10, 2 );
		}
		\add_action( 'woocommerce_refund_deleted', [ __CLASS__, 'flush_statement_cache_for_refund' ], 10, 2 );
		foreach ( [ 'trashed_post', 'untrashed_post' ] as $post_hook ) {
			\add_action( $post_hook, [ __CLASS__, 'flush_statement_cache_for_post' ] );
		}
		\add_action( 'woocommerce_before_order_object_save', [ __CLASS__, 'flush_previous_customer' ] );
		\add_action( 'woocommerce_before_delete_order', [ __CLASS__, 'flush_before_order_deletion' ], 10, 2 );
		\add_action( 'before_delete_post', [ __CLASS__, 'flush_before_post_deletion' ] );
		foreach ( [ 'woocommerce_after_order_object_save', 'woocommerce_delete_order', 'deleted_post' ] as $after_hook ) {
			\add_action( $after_hook, [ __CLASS__, 'touch_pending_readers' ] );
		}
	}

	/**
	 * Whether the Newspack My Account UI v1, which these pages build on, is active.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return function_exists( 'wc_get_orders' ) && version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' );
	}

	/**
	 * Register the invoice and statement endpoints with WooCommerce.
	 *
	 * @param array $query_vars WooCommerce query vars, keyed by endpoint.
	 * @return array
	 */
	public static function add_query_vars( $query_vars ) {
		$query_vars[ self::INVOICE_ENDPOINT ]   = self::INVOICE_ENDPOINT;
		$query_vars[ self::STATEMENT_ENDPOINT ] = self::STATEMENT_ENDPOINT;
		return $query_vars;
	}

	/**
	 * Generate the endpoints' rewrite rules whenever the stored rules lack them.
	 *
	 * Checks for the rules rather than recording that a flush ran, because any later
	 * flush while the endpoints are not registered drops them again. Skips when the
	 * endpoints are not registered, which would otherwise flush on every request, and
	 * flushes at most once every ten minutes, so rules that something else keeps
	 * dropping don't regenerate on every request either.
	 */
	public static function maybe_flush_rewrite_rules(): void {
		global $wp_rewrite;
		$registered = $wp_rewrite instanceof \WP_Rewrite ? array_column( (array) $wp_rewrite->endpoints, 1 ) : [];
		$endpoints  = [ self::INVOICE_ENDPOINT, self::STATEMENT_ENDPOINT ];
		if ( array_diff( $endpoints, $registered ) ) {
			return;
		}
		$rules = \get_option( 'rewrite_rules' );
		if ( empty( $rules ) || ! is_array( $rules ) ) {
			return;
		}
		$patterns = implode( "\n", array_map( 'strval', array_keys( $rules ) ) );
		foreach ( $endpoints as $endpoint ) {
			if ( ! str_contains( $patterns, '/' . $endpoint . '(' ) ) {
				if ( ! self::claim_rewrite_flush() ) {
					return;
				}
				\flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
				return;
			}
		}
	}

	/**
	 * Claim the right to flush the rewrite rules for the next ten minutes. The claim is
	 * atomic, so requests racing to heal the same missing rules flush once. Where an
	 * object cache persists, it is an add to that cache, which only one request wins.
	 * Otherwise it is a row in the options table holding the claim's time, inserted only
	 * when none exists; once that claim is ten minutes old, a later request takes it over
	 * only by replacing that exact time.
	 *
	 * @return bool Whether this request may flush.
	 */
	private static function claim_rewrite_flush(): bool {
		if ( \wp_using_ext_object_cache() ) {
			return \wp_cache_add( self::REWRITE_FLUSH_LOCK, 1, self::CACHE_GROUP, 10 * MINUTE_IN_SECONDS );
		}
		global $wpdb;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic claim, which the options API can't make.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::REWRITE_FLUSH_LOCK, (string) $now ) );
		if ( 1 === $inserted ) {
			self::forget_cached_flush_claim();
			return true;
		}
		$claimed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::REWRITE_FLUSH_LOCK ) );
		if ( $now - $claimed < 10 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$taken = 1 === $wpdb->update(
			$wpdb->options,
			[ 'option_value' => (string) $now ],
			[
				'option_name'  => self::REWRITE_FLUSH_LOCK,
				'option_value' => (string) $claimed,
			]
		);
		// phpcs:enable
		self::forget_cached_flush_claim();
		return $taken;
	}

	/**
	 * Drop any cached read of the flush claim's option, which the claim writes directly.
	 */
	private static function forget_cached_flush_claim(): void {
		\wp_cache_delete( self::REWRITE_FLUSH_LOCK, 'options' );
		\wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * The URL of an order's printable invoice.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_invoice_url( \WC_Order $order ): string {
		return \wc_get_endpoint_url( self::INVOICE_ENDPOINT, (string) $order->get_id(), \wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * The statement endpoint's URL, without a period.
	 *
	 * @return string
	 */
	private static function get_statement_base_url(): string {
		return \wc_get_endpoint_url( self::STATEMENT_ENDPOINT, '', \wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * The URL of a reader's statement for a period.
	 *
	 * @param string $period A year, or 'all' for all time.
	 * @return string
	 */
	public static function get_statement_url( string $period ): string {
		return \add_query_arg( self::PERIOD_PARAM, $period, self::get_statement_base_url() );
	}

	/**
	 * Add "View invoice" to an order's actions. The order page header opens it in a new
	 * tab and says so; WooCommerce's orders list prints no target, so it gets neither.
	 *
	 * @param array     $actions Order actions.
	 * @param \WC_Order $order   The order.
	 * @return array
	 */
	public static function add_invoice_action( $actions, $order ) {
		if ( ! self::is_available() || ! $order || ! self::get_viewable_order( $order->get_id() ) ) {
			return $actions;
		}
		$actions[ self::INVOICE_ENDPOINT ] = [
			'url'               => self::get_invoice_url( $order ),
			'name'              => __( 'View invoice', 'newspack-plugin' ),
			'target'            => '_blank',
			'target-aria-label' => __( 'View invoice (opens in a new tab)', 'newspack-plugin' ),
		];
		return $actions;
	}

	/**
	 * Whether an order is a donation or a payment for a subscription, which open their
	 * invoice in place of an order page. Other orders, such as a shop product or an
	 * order that buys one alongside a donation, keep their order page.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function opens_invoice( \WC_Order $order ): bool {
		$order_id = (int) $order->get_id();
		if ( $order_id && isset( self::$opens_invoice[ $order_id ] ) ) {
			return self::$opens_invoice[ $order_id ];
		}
		$opens_invoice = 'shop_order' === $order->get_type()
			&& (
				My_Account_Donations::is_donation_only_order( $order )
				|| ( function_exists( 'wcs_order_contains_subscription' ) && \wcs_order_contains_subscription( $order, [ 'parent', 'renewal', 'resubscribe', 'switch' ] ) )
			);

		/**
		 * Filters whether an order opens its invoice in My Account in place of its order page.
		 * Return false to keep the order page for an order a plugin adds its own details
		 * or actions to.
		 *
		 * @param bool      $opens_invoice Whether the order is a donation or a subscription payment.
		 * @param \WC_Order $order         The order.
		 */
		$opens_invoice = (bool) \apply_filters( 'newspack_my_account_order_opens_invoice', $opens_invoice, $order );
		if ( $order_id ) {
			self::$opens_invoice[ $order_id ] = $opens_invoice;
		}
		return $opens_invoice;
	}

	/**
	 * The invoice a donation or subscription payment row links to: its URL when the
	 * current reader may see it, or an empty string when the row has nothing to open.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_row_invoice_url( \WC_Order $order ): string {
		return self::opens_invoice( $order ) && self::get_viewable_order( $order->get_id() ) ? self::get_invoice_url( $order ) : '';
	}

	/**
	 * Point links to a paid donation or subscription payment at its invoice. Links to any
	 * other order keep the order page's URL: an unpaid payment's page sends the reader on
	 * when the link is followed, so a link in an email still leads somewhere useful after
	 * the payment goes through.
	 *
	 * @param string $url   The order page's URL.
	 * @param mixed  $order The order.
	 * @return string
	 */
	public static function filter_view_order_url( $url, $order ) {
		if ( ! $order instanceof \WC_Order || ! self::is_paid_order( $order ) || ! self::opens_invoice( $order ) ) {
			return $url;
		}
		return self::get_invoice_url( $order );
	}

	/**
	 * Where one of the current reader's donations or subscription payments lives without
	 * an order page: its invoice once paid, else the page to pay for it, else the
	 * subscription it belongs to, else the My Account section that lists it.
	 *
	 * @param \WC_Order $order The order, which must be the current reader's.
	 * @return string URL.
	 */
	private static function get_order_destination( \WC_Order $order ): string {
		if ( self::get_viewable_order( $order->get_id() ) ) {
			return self::get_invoice_url( $order );
		}
		if ( My_Account_UI_V1::order_can_be_paid( $order ) ) {
			return $order->get_checkout_payment_url();
		}
		$subscriptions = function_exists( 'wcs_get_subscriptions_for_order' ) ? \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] ) : [];
		foreach ( $subscriptions as $subscription ) {
			if ( \current_user_can( 'view_order', $subscription->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-subscription endpoint.
				return $subscription->get_view_order_url();
			}
		}
		return \wc_get_account_endpoint_url( My_Account_Donations::get_section( $order ) );
	}

	/**
	 * Where the invoice's back link goes, for the reader who owns the order: the page of
	 * the donation or subscription it pays for (the one it starts, when it starts one),
	 * else the My Account list that holds it, else the My Account dashboard. Only pages
	 * the reader can already open.
	 *
	 * @param \WC_Order $order The order, which must be the current reader's.
	 * @return array{url: string, label: string}
	 */
	public static function get_back_link( \WC_Order $order ): array {
		$subscriptions = function_exists( 'wcs_get_subscriptions_for_order' ) ? \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] ) : [];
		usort(
			$subscriptions,
			function ( $a, $b ) use ( $order ) {
				return ( (int) $b->get_parent_id() === (int) $order->get_id() ) <=> ( (int) $a->get_parent_id() === (int) $order->get_id() );
			}
		);
		foreach ( $subscriptions as $subscription ) {
			$owns = (int) $subscription->get_customer_id() === (int) $order->get_customer_id() || Gift_Subscriptions::is_giver( $subscription, (int) $order->get_customer_id() );
			if ( ! $owns || ! \current_user_can( 'view_order', $subscription->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-subscription endpoint.
				continue;
			}
			if ( Gift_Subscriptions::is_gift( $subscription ) ) {
				$label = __( 'Back to gift', 'newspack-plugin' );
			} elseif ( My_Account_Donations::is_donation_subscription( $subscription ) ) {
				$label = __( 'Back to donation', 'newspack-plugin' );
			} else {
				$label = __( 'Back to subscription', 'newspack-plugin' );
			}
			return [
				'url'   => $subscription->get_view_order_url(),
				'label' => $label,
			];
		}
		$list = My_Account_UI_V1::get_back_link( $order );
		if ( $list ) {
			return $list;
		}
		return [
			'url'   => \wc_get_page_permalink( 'myaccount' ),
			'label' => __( 'Back to My Account', 'newspack-plugin' ),
		];
	}

	/**
	 * Send a reader who opens the order page of their own donation or subscription payment
	 * to get_order_destination(), and the order page of a subscription to the
	 * subscription's own page. Someone else's donation or subscription payment answers
	 * with a 404, as its invoice does, even for a visitor WooCommerce lets view it. Any
	 * other order keeps WooCommerce's order page.
	 */
	public static function redirect_view_order(): void {
		global $wp;
		if ( ! isset( $wp->query_vars['view-order'] ) || ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		// Signed-out readers get the account page's sign-in form, which returns them here.
		if ( ! \is_user_logged_in() || ! self::is_available() ) {
			return;
		}
		$order_id = \absint( $wp->query_vars['view-order'] );
		$order    = $order_id ? \wc_get_order( $order_id ) : null;
		if ( function_exists( 'wcs_is_subscription' ) && $order && \wcs_is_subscription( $order ) ) {
			if ( \current_user_can( 'view_order', $order_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-subscription endpoint.
				\wp_safe_redirect( $order->get_view_order_url() );
				exit;
			}
			return;
		}
		if ( ! $order instanceof \WC_Order || ! self::opens_invoice( $order ) ) {
			return;
		}
		$user_id = \get_current_user_id();
		if ( (int) $order->get_customer_id() !== $user_id ) {
			self::not_found();
			return;
		}
		if ( WooCommerce_My_Account::is_account_locked_for_user( $user_id ) ) {
			\wp_safe_redirect( \wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
		\wp_safe_redirect( self::get_order_destination( $order ) );
		exit;
	}

	/**
	 * Order statuses WooCommerce counts as paid.
	 *
	 * @return string[] Statuses, without the `wc-` prefix.
	 */
	public static function get_paid_statuses(): array {
		return function_exists( 'wc_get_is_paid_statuses' ) ? (array) \wc_get_is_paid_statuses() : [ 'processing', 'completed' ];
	}

	/**
	 * Whether an order was paid: it has a paid status, or it was paid and later refunded in full.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function is_paid_order( \WC_Order $order ): bool {
		if ( $order->has_status( self::get_paid_statuses() ) ) {
			return true;
		}
		return $order->has_status( 'refunded' ) && (bool) $order->get_date_paid();
	}

	/**
	 * The status invoices and statements give an order. They only list paid orders, so
	 * every paid status reads "Paid", including an order WooCommerce is still processing.
	 * So does an order paid and later refunded in full: the document records the payment,
	 * and lists each refund in a row of its own. Any other status keeps its own name.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_status_label( \WC_Order $order ): string {
		return self::is_paid_order( $order ) ? __( 'Paid', 'newspack-plugin' ) : My_Account_UI_V1::get_order_status_label( $order );
	}

	/**
	 * An order the current reader may see an invoice for: their own paid order, not a
	 * subscription or a refund, and one WooCommerce lets them view.
	 *
	 * @param int $order_id Order ID.
	 * @return \WC_Order|null The order, or null when the reader may not see it.
	 */
	public static function get_viewable_order( $order_id ): ?\WC_Order {
		$order_id = \absint( $order_id );
		$user_id  = \get_current_user_id();
		if ( ! $order_id || ! $user_id || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return null;
		}
		// view_order alone is not enough: group members are granted it for the group owner's orders.
		if ( (int) $order->get_customer_id() !== $user_id ) {
			return null;
		}
		if ( ! \current_user_can( 'view_order', $order_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-order endpoint.
			return null;
		}
		if ( ! self::is_paid_order( $order ) ) {
			return null;
		}
		return $order;
	}

	/**
	 * Render the invoice or statement page when one is requested, then stop.
	 */
	public static function handle_request(): void {
		global $wp;
		$is_invoice   = isset( $wp->query_vars[ self::INVOICE_ENDPOINT ] );
		$is_statement = isset( $wp->query_vars[ self::STATEMENT_ENDPOINT ] );
		if ( ( ! $is_invoice && ! $is_statement ) || ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		// Signed-out readers get the account page's sign-in form, which returns them here.
		if ( ! \is_user_logged_in() || ! self::is_available() ) {
			return;
		}
		if ( WooCommerce_My_Account::is_account_locked_for_user( \get_current_user_id() ) ) {
			\wp_safe_redirect( \wc_get_page_permalink( 'myaccount' ) );
			exit;
		}

		if ( $is_invoice ) {
			$order = self::get_viewable_order( $wp->query_vars[ self::INVOICE_ENDPOINT ] );
			if ( ! $order ) {
				self::not_found();
				return;
			}
			self::send_headers();
			echo self::render_invoice( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.
			exit;
		}

		if ( ! self::offers_statements() ) {
			\wp_safe_redirect( \wc_get_endpoint_url( My_Account_Donations::get_host_endpoint(), '', \wc_get_page_permalink( 'myaccount' ) ) );
			exit;
		}

		$period = self::sanitize_period( \wp_unslash( $_GET[ self::PERIOD_PARAM ] ?? self::ALL_TIME ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only, sanitized by sanitize_period().
		if ( null === $period ) {
			self::not_found();
			return;
		}
		self::send_headers();
		echo self::render_statement( \get_current_user_id(), $period ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.
		exit;
	}

	/**
	 * Answer with the theme's 404 page.
	 */
	private static function not_found(): void {
		global $wp_query;
		$wp_query->set_404();
		\status_header( 404 );
		\nocache_headers();
		// Canonical redirects guess a page for a 404, which would answer with a cacheable 301 to My Account.
		\remove_action( 'template_redirect', 'redirect_canonical' );
	}

	/**
	 * Keep the printable pages out of caches and search engines.
	 */
	private static function send_headers(): void {
		\nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		\add_filter( 'wp_robots', 'wp_robots_no_robots' );
	}

	/**
	 * A statement period: 'all', or a four-digit year up to the current one.
	 *
	 * @param mixed $period Requested period.
	 * @return string|null The period, or null when it isn't one.
	 */
	public static function sanitize_period( $period ): ?string {
		$period = is_scalar( $period ) ? trim( (string) $period ) : '';
		if ( self::ALL_TIME === $period ) {
			return self::ALL_TIME;
		}
		return preg_match( '/^\d{4}$/', $period ) && (int) $period <= (int) \wp_date( 'Y' ) ? $period : null;
	}

	/**
	 * Whether an order belongs in a billing statement: a donation, unless filtered.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function is_statement_order( \WC_Order $order ): bool {
		/**
		 * Filters whether an order belongs in the reader's billing statement.
		 *
		 * @param bool      $include Whether to include the order. Defaults to whether it's a donation.
		 * @param \WC_Order $order   The order.
		 */
		return (bool) \apply_filters( 'newspack_my_account_statement_include_order', Donations::is_donation_order( $order ), $order );
	}

	/**
	 * When an order was paid, or placed when it has no payment date.
	 *
	 * @param \WC_Order $order The order.
	 * @return \WC_DateTime|null
	 */
	public static function get_payment_date( \WC_Order $order ): ?\WC_DateTime {
		$date = $order->get_date_paid();
		return $date ? $date : $order->get_date_created();
	}

	/**
	 * The amount an order paid, after refunds.
	 *
	 * @param \WC_Order $order The order.
	 * @return float
	 */
	public static function get_net_amount( \WC_Order $order ): float {
		return round( (float) $order->get_total() - (float) $order->get_total_refunded(), self::get_price_decimals() );
	}

	/**
	 * What a statement counts for an order. The invoice covers the whole payment.
	 *
	 * An order that holds nothing but donations counts its net total: fees, such as a
	 * covered transaction fee, and shipping included, after every refund. So does an
	 * order the statement filter adds without a donation in it.
	 *
	 * An order mixing donations with other products counts the donation lines alone,
	 * with their own tax: never the other products, their tax, fees or shipping. Refunds
	 * on the donation lines come off them, and so does any refund of an amount rather
	 * than of lines, up to the donation's amount, so a tax document errs low rather
	 * than high. Refunds on other lines leave the donation whole. The amount never
	 * exceeds what the order took, so a discount such as a gift card can lower it
	 * without showing as a refund.
	 *
	 * @param \WC_Order $order The order.
	 * @return array {
	 *     @type float $amount   The amount after refunds.
	 *     @type float $refunded The amount refunded.
	 * }
	 */
	public static function get_statement_amounts( \WC_Order $order ): array {
		$order_id = (int) $order->get_id();
		if ( isset( self::$statement_amounts[ $order_id ] ) ) {
			return self::$statement_amounts[ $order_id ];
		}
		$decimals        = self::get_price_decimals();
		$donation_items  = [];
		$has_other_items = false;
		foreach ( $order->get_items() as $item ) {
			if ( Donations::is_donation_product( $item->get_product_id() ) ) {
				$donation_items[] = $item;
			} else {
				$has_other_items = true;
			}
		}
		if ( ! $donation_items || ! $has_other_items ) {
			$amounts = [
				'amount'   => self::get_net_amount( $order ),
				'refunded' => round( (float) $order->get_total_refunded(), $decimals ),
			];
		} else {
			$paid              = 0.0;
			$donation_refunded = 0.0;
			foreach ( $donation_items as $item ) {
				$paid              += (float) $item->get_total() + (float) $item->get_total_tax();
				$donation_refunded += self::get_item_refund( $order, $item );
			}
			$allocated = 0.0;
			foreach ( $order->get_items( [ 'line_item', 'shipping', 'fee' ] ) as $item ) {
				$allocated += self::get_item_refund( $order, $item );
			}
			$unallocated = max( 0, (float) $order->get_total_refunded() - $allocated );
			$refunded    = min( $paid, $donation_refunded + $unallocated );
			$amount      = round( max( 0, min( $paid - $refunded, self::get_net_amount( $order ) ) ), $decimals );
			$amounts     = [
				'amount'   => $amount,
				'refunded' => round( $refunded, $decimals ),
			];
		}
		self::$statement_amounts[ $order_id ] = $amounts;
		return $amounts;
	}

	/**
	 * What was refunded on one of an order's lines, its tax included.
	 *
	 * @param \WC_Order      $order The order.
	 * @param \WC_Order_Item $item  The line.
	 * @return float
	 */
	private static function get_item_refund( \WC_Order $order, $item ): float {
		$item_id   = (int) $item->get_id();
		$item_type = (string) $item->get_type();
		$refunded  = (float) $order->get_total_refunded_for_item( $item_id, $item_type );
		foreach ( array_keys( (array) ( $item->get_taxes()['total'] ?? [] ) ) as $tax_id ) {
			$refunded += (float) $order->get_tax_refunded_for_item( $item_id, $tax_id, $item_type );
		}
		return $refunded;
	}

	/**
	 * The amount a statement counts for an order, after refunds.
	 *
	 * @param \WC_Order $order The order.
	 * @return float
	 */
	public static function get_statement_amount( \WC_Order $order ): float {
		return self::get_statement_amounts( $order )['amount'];
	}

	/**
	 * Price decimals to round totals to.
	 *
	 * @return int
	 */
	private static function get_price_decimals(): int {
		return function_exists( 'wc_get_price_decimals' ) ? (int) \wc_get_price_decimals() : 2;
	}

	/**
	 * The paid orders a reader's statement lists for a period, newest first: one-off
	 * donations, the first payments of recurring donations and their renewals. Orders
	 * whose donation was refunded in full, and failed, pending or cancelled orders, are
	 * left out.
	 *
	 * @param int        $user_id The reader.
	 * @param string|int $period  A year, or 'all' for all time.
	 * @return \WC_Order[]
	 */
	public static function get_statement_orders( int $user_id, $period = self::ALL_TIME ): array {
		if ( ! $user_id || ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}
		if ( ! isset( self::$statement_orders[ $user_id ] ) ) {
			$orders = array_filter(
				(array) \wc_get_orders(
					[
						'customer_id' => $user_id,
						'type'        => 'shop_order',
						'status'      => array_map(
							function( $status ) {
								return 'wc-' . $status;
							},
							self::get_paid_statuses()
						),
						'limit'       => -1,
					]
				),
				function( $order ) use ( $user_id ) {
					return $order instanceof \WC_Order
						&& (int) $order->get_customer_id() === $user_id
						&& self::is_statement_order( $order )
						&& self::get_statement_amount( $order ) > 0
						&& self::get_payment_date( $order );
				}
			);
			usort(
				$orders,
				function( $a, $b ) {
					return self::get_payment_date( $b )->getTimestamp() <=> self::get_payment_date( $a )->getTimestamp();
				}
			);
			self::$statement_orders[ $user_id ] = array_values( $orders );
		}
		if ( self::ALL_TIME === (string) $period ) {
			return self::$statement_orders[ $user_id ];
		}
		$year = (int) $period;
		return array_values(
			array_filter(
				self::$statement_orders[ $user_id ],
				function( $order ) use ( $year ) {
					return (int) self::get_payment_date( $order )->date( 'Y' ) === $year;
				}
			)
		);
	}

	/**
	 * Forget the statement orders, amounts and frequency labels loaded on this request,
	 * so a job that walks many readers doesn't hold every reader's orders in memory.
	 */
	public static function reset_request_cache(): void {
		self::$statement_orders  = [];
		self::$statement_amounts = [];
		self::$frequency_labels  = [];
	}

	/**
	 * Totals of the amounts a statement counts for orders, by currency, the store's
	 * currency first. Amounts in different currencies are never added together.
	 *
	 * @param \WC_Order[] $orders Orders.
	 * @return float[] Totals keyed by currency code.
	 */
	public static function get_totals( array $orders ): array {
		$totals = [];
		foreach ( $orders as $order ) {
			$currency            = $order->get_currency();
			$totals[ $currency ] = ( $totals[ $currency ] ?? 0 ) + self::get_statement_amount( $order );
		}
		$store_currency = function_exists( 'get_woocommerce_currency' ) ? \get_woocommerce_currency() : '';
		uksort(
			$totals,
			function( $a, $b ) use ( $store_currency ) {
				return [ $a !== $store_currency, $a ] <=> [ $b !== $store_currency, $b ];
			}
		);
		$decimals = self::get_price_decimals();
		return array_map(
			function( $total ) use ( $decimals ) {
				return round( $total, $decimals );
			},
			$totals
		);
	}

	/**
	 * The periods a reader can get a statement for, with their totals: all time, then
	 * each year they paid in, newest first. Kept in the object cache for each reader,
	 * since the Donations tab asks on every view and working it out loads every paid
	 * order. Any change to one of the reader's orders or refunds starts a new entry, as
	 * does a change of site timezone. A change to a product's donation flag, to what the
	 * statement filter includes, or to the store's currency or price decimals does not;
	 * the entry expires after a day.
	 *
	 * @param int $user_id The reader.
	 * @return array {
	 *     Empty when the reader has no payments to list.
	 *
	 *     @type float[]   $all   All-time totals by currency.
	 *     @type float[][] $years Totals by currency, keyed by year.
	 * }
	 */
	public static function get_statement_periods( int $user_id ): array {
		return self::get_statement_overview( $user_id )['periods'];
	}

	/**
	 * A reader's statement periods and the time of their first payment, from the object
	 * cache when it holds them; see get_statement_periods() for when an entry expires.
	 *
	 * @param int $user_id The reader.
	 * @return array {
	 *     @type array $periods    Periods, as get_statement_periods() returns them.
	 *     @type int   $first_paid Timestamp of the first payment, or 0.
	 * }
	 */
	private static function get_statement_overview( int $user_id ): array {
		$timezone  = \wp_timezone_string();
		$cache_key = self::get_periods_cache_key( $user_id );
		$cached    = \wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) && ( $cached['timezone'] ?? null ) === $timezone && is_array( $cached['periods'] ?? null ) && is_int( $cached['first_paid'] ?? null ) ) {
			return [
				'periods'    => $cached['periods'],
				'first_paid' => $cached['first_paid'],
			];
		}
		$periods    = [];
		$first_paid = 0;
		$orders     = self::get_statement_orders( $user_id );
		if ( $orders ) {
			$by_year = [];
			foreach ( $orders as $order ) {
				$by_year[ (int) self::get_payment_date( $order )->date( 'Y' ) ][] = $order;
			}
			krsort( $by_year );
			$periods    = [
				'all'   => self::get_totals( $orders ),
				'years' => array_map( [ __CLASS__, 'get_totals' ], $by_year ),
			];
			$first_paid = self::get_payment_date( end( $orders ) )->getTimestamp();
		}
		\wp_cache_set(
			$cache_key,
			[
				'timezone'   => $timezone,
				'periods'    => $periods,
				'first_paid' => $first_paid,
			],
			self::CACHE_GROUP,
			DAY_IN_SECONDS
		);
		return [
			'periods'    => $periods,
			'first_paid' => $first_paid,
		];
	}

	/**
	 * Whether the publisher shows readers a summary of their giving at the top of the
	 * Donations page. On by default.
	 *
	 * @return bool
	 */
	public static function shows_giving_summary(): bool {
		return \wp_validate_boolean( \get_option( self::GIVING_SUMMARY_OPTION, true ) );
	}

	/**
	 * Whether the publisher offers donors statements of their donations: the Billing
	 * history section, the statement links and pages, and the yearly statement email.
	 * On by default. Invoices don't depend on it.
	 *
	 * @return bool
	 */
	public static function offers_statements(): bool {
		return \wp_validate_boolean( \get_option( self::STATEMENTS_OPTION, true ) );
	}

	/**
	 * Sanitize the giving summary and statements settings to 1 or 0, so a value such as
	 * "false" saved from the command line turns them off.
	 *
	 * @param mixed $value Setting.
	 * @return int
	 */
	public static function sanitize_toggle( $value ): int {
		return \rest_sanitize_boolean( $value ) ? 1 : 0;
	}

	/**
	 * What the giving summary at the top of the Donations page shows a reader. It counts
	 * what their statements count, so its totals always match them, and it follows the
	 * `newspack_my_account_statement_include_order` filter as they do.
	 *
	 * Null when the publisher turned it off, when an integration's page hosts donations,
	 * since a total of the WooCommerce donations alone would leave out the integration's,
	 * and for a reader with no paid donation.
	 *
	 * @param int $user_id The reader.
	 * @return array|null {
	 *     @type float[] $all            All-time totals by currency.
	 *     @type float[] $this_year      This year's totals by currency; empty when there are
	 *                                   none, or when they equal the all-time totals.
	 *     @type int     $since          Timestamp of the first payment.
	 *     @type int     $statement_year The latest year with a payment, whose statement it links
	 *                                   to when the publisher offers statements.
	 * }
	 */
	public static function get_giving_summary( int $user_id ): ?array {
		if ( ! $user_id || ! self::is_available() || ! self::shows_giving_summary() || My_Account_Donations::is_hosted_by_integration() ) {
			return null;
		}
		$overview = self::get_statement_overview( $user_id );
		$periods  = $overview['periods'];
		if ( empty( $periods['all'] ) || empty( $periods['years'] ) || ! $overview['first_paid'] ) {
			return null;
		}
		$this_year = $periods['years'][ (int) \wp_date( 'Y' ) ] ?? [];
		return [
			'all'            => $periods['all'],
			'this_year'      => $this_year === $periods['all'] ? [] : $this_year,
			'since'          => $overview['first_paid'],
			'statement_year' => (int) array_key_first( $periods['years'] ),
		];
	}

	/**
	 * The cache key of a reader's statement periods. It carries when the reader's orders
	 * last changed, and every change moves that time once the order is written, so
	 * totals a request works out from orders read before the write land under a key no
	 * later request reads. A change announced before the write, such as moving an order
	 * to another reader or deleting it, moves the time then and again after the write.
	 *
	 * @param int $user_id The reader.
	 * @return string
	 */
	private static function get_periods_cache_key( int $user_id ): string {
		$last_changed = \wp_cache_get( self::LAST_CHANGED_KEY . $user_id, self::CACHE_GROUP );
		if ( ! $last_changed ) {
			$last_changed = self::new_last_changed( $user_id );
		}
		return self::PERIODS_CACHE_KEY . $user_id . ':' . $last_changed;
	}

	/**
	 * Store a new time a reader's orders last changed, to the microsecond and never the
	 * one already stored, so two changes close together still give two keys.
	 *
	 * @param int $user_id The reader.
	 * @return string The time, as a cache key part.
	 */
	private static function new_last_changed( int $user_id ): string {
		$previous = \wp_cache_get( self::LAST_CHANGED_KEY . $user_id, self::CACHE_GROUP );
		do {
			[ $microseconds, $seconds ] = explode( ' ', microtime() );
			$last_changed               = $seconds . substr( $microseconds, 2, 6 );
		} while ( $last_changed === $previous );
		\wp_cache_set( self::LAST_CHANGED_KEY . $user_id, $last_changed, self::CACHE_GROUP );
		return $last_changed;
	}

	/**
	 * Record that a reader's orders changed, so their statement periods are worked out again.
	 *
	 * @param int $user_id The reader.
	 */
	private static function touch_reader( int $user_id ): void {
		unset( self::$statement_orders[ $user_id ] );
		self::new_last_changed( $user_id );
	}

	/**
	 * Forget a reader's statement periods and loaded statement orders when one of their
	 * orders, or a refund of one, changes.
	 *
	 * @param int                     $order_id The order's or refund's ID.
	 * @param \WC_Abstract_Order|null $order    The order, when the hook passes it.
	 * @return int The reader whose periods were forgotten, or 0.
	 */
	public static function flush_statement_cache( $order_id, $order = null ): int {
		if ( ! $order instanceof \WC_Order && ! $order instanceof \WC_Order_Refund ) {
			$order = \wc_get_order( \absint( $order_id ) );
		}
		if ( $order instanceof \WC_Order_Refund ) {
			$order = \wc_get_order( $order->get_parent_id() );
		}
		if ( ! $order instanceof \WC_Order ) {
			return 0;
		}
		unset( self::$statement_amounts[ (int) $order->get_id() ], self::$frequency_labels[ 'order:' . $order->get_id() ], self::$opens_invoice[ (int) $order->get_id() ] );
		$user_id = (int) $order->get_customer_id();
		if ( $user_id ) {
			self::touch_reader( $user_id );
		}
		return $user_id;
	}

	/**
	 * Forget the statement periods of a refunded order's reader when the refund is deleted.
	 *
	 * @param int $refund_id Refund ID.
	 * @param int $order_id  ID of the order it refunded.
	 */
	public static function flush_statement_cache_for_refund( $refund_id, $order_id ): void {
		self::flush_statement_cache( (int) $order_id );
	}

	/**
	 * Forget the statement periods of an order's previous reader when it moves to another one.
	 *
	 * @param \WC_Abstract_Order $order The order about to be saved.
	 */
	public static function flush_previous_customer( $order ): void {
		if ( ! $order instanceof \WC_Order || ! array_key_exists( 'customer_id', (array) $order->get_changes() ) ) {
			return;
		}
		$previous = (int) ( $order->get_data()['customer_id'] ?? 0 );
		if ( $previous ) {
			self::touch_reader( $previous );
			self::$pending_readers[ $previous ] = $previous;
		}
	}

	/**
	 * Forget the statement periods of an order's reader before the order is deleted, and
	 * again once it is.
	 *
	 * @param int            $order_id The order's ID.
	 * @param \WC_Order|null $order    The order.
	 */
	public static function flush_before_order_deletion( $order_id, $order = null ): void {
		$user_id = self::flush_statement_cache( $order_id, $order );
		if ( $user_id ) {
			self::$pending_readers[ $user_id ] = $user_id;
		}
	}

	/**
	 * Forget the statement periods of an order's reader before the order's post is
	 * deleted, while the order can still be read, and again once it is, for stores that
	 * keep orders as posts.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function flush_before_post_deletion( $post_id ): void {
		if ( function_exists( 'wc_get_order_types' ) && in_array( \get_post_type( $post_id ), (array) \wc_get_order_types(), true ) ) {
			self::flush_before_order_deletion( (int) $post_id );
		}
	}

	/**
	 * Forget again the statement periods of readers whose orders were just written.
	 */
	public static function touch_pending_readers(): void {
		foreach ( self::$pending_readers as $user_id ) {
			self::touch_reader( $user_id );
		}
		self::$pending_readers = [];
	}

	/**
	 * Forget the statement periods of an order's reader when the order's post is trashed
	 * or restored, for stores that keep orders as posts.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function flush_statement_cache_for_post( $post_id ): void {
		if ( function_exists( 'wc_get_order_types' ) && in_array( \get_post_type( $post_id ), (array) \wc_get_order_types(), true ) ) {
			self::flush_statement_cache( (int) $post_id );
		}
	}

	/**
	 * Format totals by currency, as one string per currency.
	 *
	 * @param float[] $totals Totals keyed by currency code.
	 * @return string[] Formatted prices, as markup from wc_price().
	 */
	public static function format_totals( array $totals ): array {
		$formatted = [];
		foreach ( $totals as $currency => $total ) {
			$formatted[] = \wc_price( $total, [ 'currency' => $currency ] );
		}
		return $formatted;
	}

	/**
	 * How often a statement order's donation recurs, named as the rest of the product
	 * names it. Read from the order's own donation line item when its product is a
	 * subscription product, so a payment keeps the frequency it was made at after the
	 * reader switches. Otherwise read from a subscription the order paid for that holds
	 * the line's product, which covers a deleted product and a subscription built by hand
	 * or migrated with a simple product. One-time otherwise, as for a one-time donation
	 * bought alongside a subscription.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_frequency_label( \WC_Order $order ): string {
		$order_key = 'order:' . $order->get_id();
		if ( isset( self::$frequency_labels[ $order_key ] ) ) {
			return self::$frequency_labels[ $order_key ];
		}
		$item    = self::get_statement_item( $order );
		$product = $item && method_exists( $item, 'get_product' ) ? $item->get_product() : null;
		if ( $product instanceof \WC_Product && class_exists( 'WC_Subscriptions_Product' ) && \WC_Subscriptions_Product::is_subscription( $product ) ) {
			$label = self::get_product_frequency_label( $product );
		} else {
			$label = $item ? self::get_subscription_frequency_label( $order, $item ) : __( 'One-time', 'newspack-plugin' );
		}
		self::$frequency_labels[ $order_key ] = $label;
		return $label;
	}

	/**
	 * How an invoice names a line item: a donation by how often it recurs, as the Donations
	 * page names it, and anything else by its product name.
	 *
	 * @param \WC_Order      $order The order.
	 * @param \WC_Order_Item $item  The line item.
	 * @return string
	 */
	public static function get_item_name( \WC_Order $order, $item ): string {
		if ( ! $item instanceof \WC_Order_Item_Product || ! Donations::is_donation_product( $item->get_product_id() ) ) {
			return (string) $item->get_name();
		}
		$product = $item->get_product();
		if ( $product instanceof \WC_Product && class_exists( 'WC_Subscriptions_Product' ) && \WC_Subscriptions_Product::is_subscription( $product ) ) {
			return self::get_donation_name( (string) \WC_Subscriptions_Product::get_period( $product ), (int) \WC_Subscriptions_Product::get_interval( $product ) );
		}
		$subscription = self::get_item_subscription( $order, $item );
		if ( $subscription ) {
			return self::get_donation_name( (string) $subscription->get_billing_period(), (int) $subscription->get_billing_interval() );
		}
		return __( 'One-time donation', 'newspack-plugin' );
	}

	/**
	 * A recurring donation's name for its billing schedule.
	 *
	 * @param string $period   Billing period.
	 * @param int    $interval Billing interval.
	 * @return string
	 */
	private static function get_donation_name( string $period, int $interval ): string {
		return My_Account_Donations::get_donation_label_for_period( 1 === $interval ? $period : '' );
	}

	/**
	 * An order's first donation line item, or its first line item when it holds no donation.
	 *
	 * @param \WC_Order $order The order.
	 * @return \WC_Order_Item_Product|null
	 */
	private static function get_statement_item( \WC_Order $order ) {
		$items     = array_values( $order->get_items() );
		$donations = array_values(
			array_filter(
				$items,
				function( $item ) {
					return Donations::is_donation_product( $item->get_product_id() );
				}
			)
		);
		return $donations[0] ?? $items[0] ?? null;
	}

	/**
	 * How often a subscription product recurs.
	 *
	 * @param \WC_Product $product The subscription product.
	 * @return string
	 */
	private static function get_product_frequency_label( \WC_Product $product ): string {
		$product_key = 'product:' . $product->get_id();
		if ( ! isset( self::$frequency_labels[ $product_key ] ) ) {
			self::$frequency_labels[ $product_key ] = WooCommerce_Subscriptions::get_frequency_label( (string) \WC_Subscriptions_Product::get_period( $product ), (int) \WC_Subscriptions_Product::get_interval( $product ) );
		}
		return self::$frequency_labels[ $product_key ];
	}

	/**
	 * How often the subscription an order paid for recurs, as its first payment, a
	 * renewal, a switch or a resubscribe, when that subscription holds the line's
	 * product; one-time otherwise.
	 *
	 * @param \WC_Order              $order The order.
	 * @param \WC_Order_Item_Product $item  The order's donation line.
	 * @return string
	 */
	private static function get_subscription_frequency_label( \WC_Order $order, $item ): string {
		$subscription = self::get_item_subscription( $order, $item );
		if ( $subscription ) {
			return WooCommerce_Subscriptions::get_frequency_label( (string) $subscription->get_billing_period(), (int) $subscription->get_billing_interval() );
		}
		return __( 'One-time', 'newspack-plugin' );
	}

	/**
	 * The subscription an order paid for that holds a line's product, as its first payment, a
	 * renewal, a switch or a resubscribe.
	 *
	 * @param \WC_Order              $order The order.
	 * @param \WC_Order_Item_Product $item  The order's line.
	 * @return \WC_Subscription|null
	 */
	private static function get_item_subscription( \WC_Order $order, $item ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return null;
		}
		$product_ids = array_filter( [ (int) $item->get_product_id(), (int) $item->get_variation_id() ] );
		foreach ( (array) \wcs_get_subscriptions_for_order( $order, [ 'order_type' => [ 'parent', 'renewal', 'switch', 'resubscribe' ] ] ) as $subscription ) {
			foreach ( $product_ids as $product_id ) {
				if ( $subscription->has_product( $product_id ) ) {
					return $subscription;
				}
			}
		}
		return null;
	}

	/**
	 * The publisher's name, address and contact email, for the top of invoices and statements.
	 *
	 * @return array {
	 *     @type string   $name    Site title.
	 *     @type string[] $address Address lines, escaped.
	 *     @type string   $email   Contact email.
	 * }
	 */
	public static function get_publisher_details(): array {
		$address = [];
		if ( function_exists( 'WC' ) && \WC()->countries ) {
			$countries = \WC()->countries;
			$address   = self::get_address_lines(
				[
					'address_1' => $countries->get_base_address(),
					'address_2' => $countries->get_base_address_2(),
					'city'      => $countries->get_base_city(),
					'state'     => $countries->get_base_state(),
					'postcode'  => $countries->get_base_postcode(),
					'country'   => $countries->get_base_country(),
				]
			);
		}
		return [
			'name'    => \get_bloginfo( 'name' ),
			'address' => $address,
			'email'   => Emails::get_reply_to_email(),
		];
	}

	/**
	 * The lines of the address an order is billed to, with the reader's name first.
	 *
	 * @param \WC_Order $order The order.
	 * @return string[] Address lines, escaped.
	 */
	public static function get_billing_lines( \WC_Order $order ): array {
		$lines = [];
		if ( method_exists( $order, 'get_address' ) ) {
			$lines = self::get_address_lines( $order->get_address( 'billing' ) );
		}
		if ( empty( $lines ) ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			if ( $name ) {
				$lines[] = \esc_html( $name );
			}
		}
		return $lines;
	}

	/**
	 * Format an address in its country's format, country included, as lines.
	 *
	 * @param array $address Address parts, as WooCommerce names them.
	 * @return string[] Address lines, escaped.
	 */
	private static function get_address_lines( array $address ): array {
		if ( ! function_exists( 'WC' ) || ! \WC()->countries ) {
			return [];
		}
		\add_filter( 'woocommerce_formatted_address_force_country_display', '__return_true' );
		$formatted = \WC()->countries->get_formatted_address( $address, "\n" );
		\remove_filter( 'woocommerce_formatted_address_force_country_display', '__return_true' );
		return array_values( array_filter( array_map( 'trim', explode( "\n", $formatted ) ) ) );
	}

	/**
	 * The footer the publisher set for invoices and statements.
	 *
	 * @return string Footer HTML, sanitized.
	 */
	public static function get_footer(): string {
		return self::sanitize_footer( \get_option( self::FOOTER_OPTION, '' ) );
	}

	/**
	 * Sanitize the footer setting.
	 *
	 * @param mixed $value Footer.
	 * @return string
	 */
	public static function sanitize_footer( $value ): string {
		return is_string( $value ) ? trim( \wp_kses_post( $value ) ) : '';
	}

	/**
	 * The message shown when a reader cancels a recurring donation: the publisher's
	 * own, or the default when they set none.
	 *
	 * @return string Plain text.
	 */
	public static function get_cancel_message(): string {
		$message = self::sanitize_cancel_message( \get_option( self::CANCEL_MESSAGE_OPTION, '' ) );
		return '' !== $message ? $message : self::get_default_cancel_message();
	}

	/**
	 * The message shown when a reader cancels a recurring donation and the publisher set none.
	 *
	 * @return string
	 */
	public static function get_default_cancel_message(): string {
		return __( 'Thank you for your support, even if you can\'t keep donating right now.', 'newspack-plugin' );
	}

	/**
	 * Sanitize the cancel message setting to plain text.
	 *
	 * @param mixed $value Message.
	 * @return string
	 */
	public static function sanitize_cancel_message( $value ): string {
		return is_string( $value ) ? trim( \sanitize_textarea_field( $value ) ) : '';
	}

	/**
	 * The site icon for the top of invoices and statements, from the same source as
	 * My Account's navigation, at a size that stays crisp in print.
	 *
	 * @return string Image URL, or an empty string when the site has no icon.
	 */
	public static function get_site_icon_url(): string {
		/**
		 * Filters the site icon URL My Account shows, here and in its navigation. The sign-in page
		 * shows it too when no sign-in logo is chosen.
		 *
		 * @param string $url Site icon URL, or an empty string.
		 */
		$url = \apply_filters( 'newspack_my_account_site_logo_url', \get_site_icon_url( 192 ) );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * The invoice and statement settings, for the Audience wizard.
	 *
	 * @return array {
	 *     @type string $footer         Footer HTML.
	 *     @type string $cancel_message         Message shown when a reader cancels a recurring donation, empty for the default.
	 *     @type string $cancel_message_default The default message.
	 *     @type bool   $giving_summary         Whether the Donations page opens with a giving summary.
	 *     @type bool   $statements             Whether donors get statements of their donations.
	 * }
	 */
	public static function get_settings(): array {
		return [
			'footer'                 => self::get_footer(),
			'cancel_message'         => self::sanitize_cancel_message( \get_option( self::CANCEL_MESSAGE_OPTION, '' ) ),
			'cancel_message_default' => self::get_default_cancel_message(),
			'giving_summary'         => self::shows_giving_summary(),
			'statements'             => self::offers_statements(),
			'donations_for_everyone' => My_Account_Donations::shows_to_every_reader(),
		];
	}

	/**
	 * Save the invoice and statement settings. Missing keys are left as they are.
	 *
	 * @param array $settings Settings: `footer` HTML, `cancel_message` text, `giving_summary`, `statements` and `donations_for_everyone`.
	 * @return array The saved settings.
	 */
	public static function update_settings( array $settings ): array {
		if ( array_key_exists( 'footer', $settings ) ) {
			\update_option( self::FOOTER_OPTION, self::sanitize_footer( $settings['footer'] ), false );
		}
		if ( array_key_exists( 'cancel_message', $settings ) ) {
			\update_option( self::CANCEL_MESSAGE_OPTION, self::sanitize_cancel_message( $settings['cancel_message'] ), false );
		}
		if ( array_key_exists( 'giving_summary', $settings ) ) {
			\update_option( self::GIVING_SUMMARY_OPTION, self::sanitize_toggle( $settings['giving_summary'] ), false );
		}
		if ( array_key_exists( 'statements', $settings ) ) {
			\update_option( self::STATEMENTS_OPTION, self::sanitize_toggle( $settings['statements'] ), false );
		}
		if ( array_key_exists( 'donations_for_everyone', $settings ) ) {
			\update_option( My_Account_Donations::EVERY_READER_OPTION, self::sanitize_toggle( $settings['donations_for_everyone'] ), false );
		}
		return self::get_settings();
	}

	/**
	 * Render a printable page in the Neutral newspack-ui style rather than the theme's
	 * styles, since it is printed and filed. Its title is the saved PDF's default file
	 * name, so it takes precedence over SEO plugins' titles.
	 *
	 * @param string $template Body template, in templates/v1.
	 * @param array  $args     Template arguments, including `document_title`, `heading`,
	 *                         `details` (pairs of a label and escaped value markup),
	 *                         `customer`, `totals` (rows of `label` and `value` markup)
	 *                         and `page_footer`.
	 * @return string The page markup.
	 */
	private static function render_document( string $template, array $args ): string {
		\add_filter( 'newspack_ui_theme_style_active', '__return_false' );
		\add_filter( 'newspack_dark_mode_enabled', '__return_false' );
		self::$document_title = \esc_html( $args['document_title'] );
		\add_filter( 'pre_get_document_title', [ __CLASS__, 'filter_document_title' ], PHP_INT_MAX );
		if ( ! self::theme_prints_title_tag() ) {
			\add_action( 'wp_head', [ __CLASS__, 'print_title_tag' ], 1 );
		}
		ob_start();
		\load_template(
			__DIR__ . '/templates/v1/billing-document.php',
			false,
			array_merge(
				$args,
				[
					'body_template' => __DIR__ . '/templates/v1/' . $template,
					'publisher'     => self::get_publisher_details(),
					'site_icon_url' => self::get_site_icon_url(),
					'footer'        => self::get_footer(),
					'page_css'      => self::get_page_footer_css( $args['page_footer'] ?? '' ),
				]
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * The printable page's title, which is also the saved PDF's default file name.
	 *
	 * @return string The title, escaped.
	 */
	public static function filter_document_title(): string {
		return self::$document_title;
	}

	/**
	 * Whether wp_head() prints a title tag by itself: on themes that support `title-tag`,
	 * through core or an SEO plugin that replaces core's tag, or from a block template.
	 * Block themes print theirs only when a block template is rendered, which these pages
	 * never are.
	 *
	 * @return bool
	 */
	public static function theme_prints_title_tag(): bool {
		return \current_theme_supports( 'title-tag' ) || false !== \has_action( 'wp_head', '_block_template_render_title_tag' );
	}

	/**
	 * Print the page's title tag, for themes that don't print one here.
	 */
	public static function print_title_tag(): void {
		echo '<title>' . \wp_get_document_title() . '</title>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the pre_get_document_title filter render_document() adds, as core's _wp_render_title_tag() relies on.
	}

	/**
	 * Print styles for the document's pages: their margins, and a line of text and the
	 * page count in the margin of every page. They print inline on the document's own
	 * page, so other pages keep the browser's margins. Browsers without page margin
	 * boxes leave the line and the count out.
	 *
	 * @param string $text Plain text for the start of the page footer.
	 * @return string CSS.
	 */
	public static function get_page_footer_css( string $text ): string {
		/* translators: 1: the current page number. 2: the number of pages. */
		$parts   = preg_split( '/(%1\$s|%2\$s)/', __( 'Page %1$s of %2$s', 'newspack-plugin' ), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$counter = [];
		foreach ( (array) $parts as $part ) {
			$counter[] = match ( $part ) {
				'%1$s'  => 'counter(page)',
				'%2$s'  => 'counter(pages)',
				default => self::css_string( $part ),
			};
		}
		$box_style = 'color:var(--newspack-ui-color-text);font-family:var(--newspack-ui-font-family-body);font-size:var(--newspack-ui-font-size-2xs)';
		$css       = '@bottom-right{content:' . implode( ' ', $counter ) . ';' . $box_style . '}';
		if ( '' !== trim( $text ) ) {
			$css = '@bottom-left{content:' . self::css_string( $text ) . ';' . $box_style . '}' . $css;
		}
		return '@media print{@page{margin:16mm 14mm 20mm;' . $css . '}}';
	}

	/**
	 * Quote text as a CSS string, escaping everything but letters, digits and spaces so
	 * it can't close the string or the style element. Each escape ends in a space, which
	 * CSS consumes as its terminator, so a real space after it survives.
	 *
	 * @param string $text Text.
	 * @return string The quoted string.
	 */
	private static function css_string( string $text ): string {
		return '"' . preg_replace_callback(
			'/[^\p{L}\p{N} ]/u',
			function( $matches ) {
				return sprintf( '\\%X ', mb_ord( $matches[0], 'UTF-8' ) );
			},
			$text
		) . '"';
	}

	/**
	 * Price markup as plain text, for the printed page footer.
	 *
	 * @param string $markup Markup from wc_price().
	 * @return string
	 */
	private static function price_text( string $markup ): string {
		return trim( html_entity_decode( \wp_strip_all_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * An invoice's totals rows, as WooCommerce lists them, without the payment method,
	 * which the invoice states above, and without a subtotal that only repeats the total.
	 * Once anything was refunded, the total is what was paid, and right after it come
	 * each refund and what was paid after refunds.
	 *
	 * @param \WC_Order $order The order.
	 * @return array[] Rows with `label` and `value` markup, keyed by WooCommerce's row key.
	 */
	public static function get_invoice_totals( \WC_Order $order ): array {
		$totals = method_exists( $order, 'get_order_item_totals' ) ? (array) $order->get_order_item_totals() : [];
		unset( $totals['payment_method'] );
		$totals = array_filter(
			$totals,
			function( $key ) {
				return 0 !== strpos( (string) $key, 'refund_' );
			},
			ARRAY_FILTER_USE_KEY
		);
		$refunds = isset( $totals['order_total'] ) ? self::get_refund_totals( $order ) : [];
		if ( $refunds ) {
			$totals['order_total']['value'] = $order->get_formatted_order_total( (string) \get_option( 'woocommerce_tax_display_cart' ), false );
			$position                       = array_search( 'order_total', array_keys( $totals ), true ) + 1;
			$totals                         = array_slice( $totals, 0, $position, true ) + $refunds + array_slice( $totals, $position, null, true );
		}
		if ( isset( $totals['cart_subtotal'], $totals['order_total'] ) && $totals['cart_subtotal']['value'] === $totals['order_total']['value'] ) {
			unset( $totals['cart_subtotal'] );
		}
		return $totals;
	}

	/**
	 * An invoice's rows for an order's refunds, oldest first, each dated and shown as a
	 * negative amount, then what was paid after them, and last any refund a canceled
	 * gift is still owed. A refund's reason is the publisher's note, so it stays off
	 * the invoice.
	 *
	 * @param \WC_Order $order The order.
	 * @return array[] Rows with `label` and `value` markup, or none when nothing was or is to be refunded.
	 */
	private static function get_refund_totals( \WC_Order $order ): array {
		$rows    = [];
		$pending = null;
		foreach ( array_reverse( My_Account_UI_V1::get_billing_rows( [ $order ] ) ) as $row ) {
			if ( 'refund-pending' === $row['type'] ) {
				$pending = $row;
			}
			if ( 'refund' !== $row['type'] ) {
				continue;
			}
			$rows[ 'refund_' . count( $rows ) ] = [
				/* translators: %s: the date of the refund. */
				'label' => \esc_html( sprintf( __( 'Refund on %s', 'newspack-plugin' ), \wp_date( \wc_date_format(), $row['timestamp'] ) ) ),
				'value' => My_Account_UI_V1::get_refund_amount_markup( $row ),
			];
		}
		if ( $rows ) {
			$rows['net_paid'] = [
				'label' => \esc_html__( 'Paid after refunds', 'newspack-plugin' ),
				'value' => \wc_price( self::get_net_amount( $order ), [ 'currency' => $order->get_currency() ] ),
			];
		}
		if ( $pending ) {
			$rows['refund_pending'] = [
				'label' => \esc_html__( 'Refund pending', 'newspack-plugin' ),
				'value' => My_Account_UI_V1::get_refund_amount_markup( $pending ),
			];
		}
		return $rows;
	}

	/**
	 * The lines an invoice shows for a line item: its name, and any details below it.
	 *
	 * @param \WC_Order      $order The order.
	 * @param \WC_Order_Item $item  The line item.
	 * @return string[] Plain text; the first line names the item.
	 */
	public static function get_item_lines( \WC_Order $order, $item ): array {
		/**
		 * Filters the lines an invoice shows for a line item. The first line names the
		 * item, and any others show below it.
		 *
		 * @param string[]       $lines Plain text lines, the item's name by default.
		 * @param \WC_Order_Item $item  The line item.
		 * @param \WC_Order      $order The order.
		 */
		$name  = self::get_item_name( $order, $item );
		$lines = (array) \apply_filters( 'newspack_my_account_invoice_item_lines', [ $name ], $item, $order );
		$lines = array_values( array_filter( array_map( 'strval', $lines ), 'strlen' ) );
		return $lines ? $lines : [ $name ];
	}

	/**
	 * Render an order's invoice.
	 *
	 * @param \WC_Order $order The order.
	 * @return string The page markup.
	 */
	public static function render_invoice( \WC_Order $order ): string {
		$number         = _x( '#', 'hash before order number', 'newspack-plugin' ) . $order->get_order_number();
		$date_created   = $order->get_date_created();
		$payment_method = $order->get_payment_method_title();
		$details = [
			[ __( 'Invoice number', 'newspack-plugin' ), \esc_html( $number ) ],
		];
		if ( $date_created ) {
			$details[] = [ __( 'Invoice date', 'newspack-plugin' ), \esc_html( \wc_format_datetime( $date_created ) ) ];
		}
		$details[] = [ __( 'Status', 'newspack-plugin' ), \esc_html( self::get_status_label( $order ) ) ];
		if ( $payment_method ) {
			$details[] = [ __( 'Payment method', 'newspack-plugin' ), \esc_html( $payment_method ) ];
		}
		return self::render_document(
			'invoice.php',
			[
				'document_title' => sprintf(
					/* translators: 1: the invoice number. 2: the site name. Also the saved PDF's default file name. */
					__( 'Invoice #%1$s, %2$s', 'newspack-plugin' ),
					$order->get_order_number(),
					\get_bloginfo( 'name' )
				),
				'heading'        => __( 'Invoice', 'newspack-plugin' ),
				'details'        => $details,
				'customer'       => [
					'lines' => self::get_billing_lines( $order ),
					'email' => $order->get_billing_email(),
				],
				'totals'         => self::get_invoice_totals( $order ),
				'page_footer'    => $number . ' · ' . self::price_text( \wc_price( self::get_net_amount( $order ), [ 'currency' => $order->get_currency() ] ) ),
				'order'          => $order,
				'back_link'      => self::get_back_link( $order ),
			]
		);
	}

	/**
	 * The dates a statement covers: the year, up to today for the current year, or from
	 * the first payment to today for all time.
	 *
	 * @param string      $period A year, or 'all' for all time.
	 * @param \WC_Order[] $orders The statement's orders, newest first.
	 * @return string The period, or "All time" when there are no payments to date it from.
	 */
	public static function get_period_label( string $period, array $orders ): string {
		$timezone = \wp_timezone();
		$today    = new \DateTimeImmutable( 'now', $timezone );
		if ( self::ALL_TIME === $period ) {
			$first = $orders ? self::get_payment_date( end( $orders ) ) : null;
			if ( ! $first ) {
				return __( 'All time', 'newspack-plugin' );
			}
			$start = $first;
			$end   = $today;
		} else {
			$start = new \DateTimeImmutable( $period . '-01-01', $timezone );
			$end   = min( new \DateTimeImmutable( $period . '-12-31', $timezone ), $today );
		}
		return sprintf(
			/* translators: 1: the first date of a statement period. 2: its last date. */
			__( '%1$s – %2$s', 'newspack-plugin' ),
			\wp_date( \wc_date_format(), $start->getTimestamp(), $timezone ),
			\wp_date( \wc_date_format(), $end->getTimestamp(), $timezone )
		);
	}

	/**
	 * Render a reader's statement for a period.
	 *
	 * @param int    $user_id The reader.
	 * @param string $period  A year, or 'all' for all time.
	 * @return string The page markup.
	 */
	public static function render_statement( int $user_id, string $period ): string {
		$orders = self::get_statement_orders( $user_id, $period );
		$totals = self::get_totals( $orders );
		$site   = \get_bloginfo( 'name' );
		if ( self::ALL_TIME === $period ) {
			$heading = __( 'All-time statement', 'newspack-plugin' );
			/* translators: %s: the site name. Also the saved PDF's default file name. */
			$title = sprintf( __( 'All-time statement, %s', 'newspack-plugin' ), $site );
		} else {
			/* translators: %s: a year. */
			$heading = sprintf( __( '%s statement', 'newspack-plugin' ), $period );
			/* translators: 1: a year. 2: the site name. Also the saved PDF's default file name. */
			$title = sprintf( __( '%1$s statement, %2$s', 'newspack-plugin' ), $period, $site );
		}
		$formatted_totals = $totals ? self::format_totals( $totals ) : [ \wc_price( 0 ) ];
		return self::render_document(
			'billing-statement.php',
			[
				'document_title'   => $title,
				'heading'          => $heading,
				'details'          => [
					[ __( 'Statement date', 'newspack-plugin' ), \esc_html( \wp_date( \wc_date_format() ) ) ],
					[ __( 'Period', 'newspack-plugin' ), \esc_html( self::get_period_label( $period, $orders ) ) ],
				],
				'page_footer'      => implode( ' · ', array_merge( [ $heading ], array_map( [ __CLASS__, 'price_text' ], $formatted_totals ) ) ),
				'orders'           => $orders,
				'formatted_totals' => $formatted_totals,
				'totals'           => $orders ? [
					'order_total' => [
						'label' => _x( 'Total', 'statement total', 'newspack-plugin' ),
						'value' => implode( '<br />', $formatted_totals ),
					],
				] : [],
				'customer'         => self::get_statement_customer( $user_id, $orders ),
			]
		);
	}

	/**
	 * Who a statement is billed to: the details on the reader's latest order, else their account.
	 *
	 * @param int         $user_id The reader.
	 * @param \WC_Order[] $orders  The statement's orders, newest first.
	 * @return array {
	 *     @type string[] $lines Name and address lines, escaped.
	 *     @type string   $email Email address.
	 * }
	 */
	private static function get_statement_customer( int $user_id, array $orders ): array {
		if ( ! empty( $orders ) ) {
			return [
				'lines' => self::get_billing_lines( $orders[0] ),
				'email' => $orders[0]->get_billing_email(),
			];
		}
		$user = \get_userdata( $user_id );
		return [
			'lines' => $user ? [ \esc_html( $user->display_name ) ] : [],
			'email' => $user ? $user->user_email : '',
		];
	}

	/**
	 * Render the Billing history section, with its button and modal, for a reader with
	 * donations to list, when the publisher offers statements. Prints once per request,
	 * wherever the action fires first.
	 *
	 * @param int $heading_level Level of the section heading: 2, or 3 under a host page's own title.
	 */
	public static function render_billing_history( $heading_level = 2 ): void {
		if ( self::$billing_history_printed || ! self::is_available() || ! self::offers_statements() || ! \is_user_logged_in() ) {
			return;
		}
		$periods = self::get_statement_periods( \get_current_user_id() );
		if ( empty( $periods ) ) {
			return;
		}
		self::$billing_history_printed = true;
		$heading_level                 = 3 === (int) $heading_level ? 3 : 2;
		?>
		<section id="billing-history" class="newspack-my-account__billing-history newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-start newspack-ui__stack--gap-3">
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
				<?php
				printf(
					'<h%1$d%2$s>%3$s</h%1$d>',
					(int) $heading_level,
					3 === $heading_level ? ' class="newspack-ui__font--m"' : '',
					\esc_html__( 'Billing history', 'newspack-plugin' )
				);
				?>
				<p class="newspack-ui__color-text-gray"><?php \esc_html_e( 'Print or save a statement of your donations for a year, or for all time.', 'newspack-plugin' ); ?></p>
			</div>
			<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--medium-on-mobile newspack-my-account__billing-history-button" aria-haspopup="dialog" data-newspack-billing-history>
				<?php \esc_html_e( 'View statements', 'newspack-plugin' ); ?>
			</button>
		</section>
		<?php
		self::render_billing_history_modal( $periods );
	}

	/**
	 * Render the modal that picks a statement period.
	 *
	 * @param array $periods Periods, from get_statement_periods().
	 */
	private static function render_billing_history_modal( array $periods ): void {
		ob_start();
		\load_template(
			__DIR__ . '/templates/v1/billing-history-modal.php',
			false,
			[
				'periods'       => $periods,
				'action'        => self::get_statement_base_url(),
				'visible_years' => self::VISIBLE_YEARS,
			]
		);
		Newspack_UI::generate_modal(
			[
				'id'              => self::BILLING_HISTORY_MODAL,
				'title'           => __( 'Billing history', 'newspack-plugin' ),
				'content'         => ob_get_clean(),
				'content_is_safe' => true,
			]
		);
	}
}
My_Account_Invoices::init();
