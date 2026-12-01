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
 */
class My_Account_Invoices {
	const INVOICE_ENDPOINT        = 'invoice';
	const STATEMENT_ENDPOINT      = 'billing-statement';
	const PERIOD_PARAM            = 'period';
	const ALL_TIME                = 'all';
	const FOOTER_OPTION           = 'newspack_reader_revenue_invoice_footer';
	const LOGO_OPTION             = 'newspack_reader_revenue_invoice_logo';
	const BILLING_HISTORY_ACTION  = 'newspack_my_account_billing_history';
	const BILLING_HISTORY_MODAL   = 'billing-history';
	const VISIBLE_YEARS           = 2;

	/**
	 * Whether the Billing history section has been printed on this request.
	 *
	 * @var bool
	 */
	private static bool $billing_history_printed = false;

	/**
	 * Statement orders already loaded on this request, keyed by reader.
	 *
	 * @var array<int, \WC_Order[]>
	 */
	private static array $statement_orders = [];

	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'sanitize_option_' . self::FOOTER_OPTION, [ __CLASS__, 'sanitize_footer' ] );
		\add_filter( 'sanitize_option_' . self::LOGO_OPTION, [ __CLASS__, 'sanitize_logo' ] );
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
		\add_filter( 'woocommerce_my_account_my_orders_actions', [ __CLASS__, 'add_invoice_action' ], 20, 2 );
		\add_action( self::BILLING_HISTORY_ACTION, [ __CLASS__, 'render_billing_history' ] );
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
	 * endpoints are not registered, which would otherwise flush on every request.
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
				\flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
				return;
			}
		}
	}

	/**
	 * The URL of an order's printable invoice.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_invoice_url( $order ): string {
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
	public static function is_paid_order( $order ): bool {
		if ( $order->has_status( self::get_paid_statuses() ) ) {
			return true;
		}
		return $order->has_status( 'refunded' ) && (bool) $order->get_date_paid();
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
	 * A statement period: 'all', or a four-digit year.
	 *
	 * @param mixed $period Requested period.
	 * @return string|null The period, or null when it isn't one.
	 */
	public static function sanitize_period( $period ): ?string {
		$period = is_scalar( $period ) ? trim( (string) $period ) : '';
		if ( self::ALL_TIME === $period ) {
			return self::ALL_TIME;
		}
		return preg_match( '/^\d{4}$/', $period ) ? $period : null;
	}

	/**
	 * Whether an order belongs in a billing statement: a donation, unless filtered.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function is_statement_order( $order ): bool {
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
	public static function get_payment_date( $order ): ?\WC_DateTime {
		$date = $order->get_date_paid();
		return $date ? $date : $order->get_date_created();
	}

	/**
	 * The amount an order paid, after refunds.
	 *
	 * @param \WC_Order $order The order.
	 * @return float
	 */
	public static function get_net_amount( $order ): float {
		return round( (float) $order->get_total() - (float) $order->get_total_refunded(), self::get_price_decimals() );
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
	 * refunded in full, failed, pending or cancelled are left out.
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
						&& self::get_net_amount( $order ) > 0
						&& self::is_statement_order( $order )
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
	 * Totals of orders, by currency, the store's currency first. Amounts in different
	 * currencies are never added together.
	 *
	 * @param \WC_Order[] $orders Orders.
	 * @return float[] Totals keyed by currency code.
	 */
	public static function get_totals( array $orders ): array {
		$totals = [];
		foreach ( $orders as $order ) {
			$currency            = $order->get_currency();
			$totals[ $currency ] = ( $totals[ $currency ] ?? 0 ) + self::get_net_amount( $order );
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
	 * each year they paid in, newest first.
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
		$orders = self::get_statement_orders( $user_id );
		if ( empty( $orders ) ) {
			return [];
		}
		$by_year = [];
		foreach ( $orders as $order ) {
			$by_year[ (int) self::get_payment_date( $order )->date( 'Y' ) ][] = $order;
		}
		krsort( $by_year );
		return [
			'all'   => self::get_totals( $orders ),
			'years' => array_map( [ __CLASS__, 'get_totals' ], $by_year ),
		];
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
	 * How often a statement order's donation recurs: the subscription's period for a
	 * first payment or renewal, one-time otherwise.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_frequency_label( $order ): string {
		$period = 'once';
		if ( function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			$subscriptions = \wcs_get_subscriptions_for_order( $order, [ 'order_type' => [ 'parent', 'renewal' ] ] );
			$subscription  = $subscriptions ? reset( $subscriptions ) : null;
			if ( $subscription ) {
				$period = 1 === (int) $subscription->get_billing_interval() ? $subscription->get_billing_period() : 'recurring';
			}
		}
		return match ( $period ) {
			'once'  => __( 'One-time', 'newspack-plugin' ),
			'day'   => __( 'Daily', 'newspack-plugin' ),
			'week'  => __( 'Weekly', 'newspack-plugin' ),
			'month' => __( 'Monthly', 'newspack-plugin' ),
			'year'  => __( 'Annual', 'newspack-plugin' ),
			default => __( 'Recurring', 'newspack-plugin' ),
		};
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
	public static function get_billing_lines( $order ): array {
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
	 * Sanitize the logo setting: an image attachment ID, or 0.
	 *
	 * @param mixed $value Attachment ID.
	 * @return int
	 */
	public static function sanitize_logo( $value ): int {
		$attachment_id = is_numeric( $value ) ? \absint( $value ) : 0;
		return $attachment_id && \wp_attachment_is_image( $attachment_id ) ? $attachment_id : 0;
	}

	/**
	 * The logo the publisher set for invoices and statements.
	 *
	 * @return int Attachment ID, or 0 when there is none.
	 */
	public static function get_logo_id(): int {
		return self::sanitize_logo( \get_option( self::LOGO_OPTION, 0 ) );
	}

	/**
	 * The logo's image markup.
	 *
	 * @return string Image markup, or an empty string when there is no logo.
	 */
	public static function get_logo_html(): string {
		$logo_id = self::get_logo_id();
		if ( ! $logo_id ) {
			return '';
		}
		return \wp_get_attachment_image(
			$logo_id,
			'medium_large',
			false,
			[
				'class'   => 'newspack-billing-document__logo',
				'alt'     => \get_bloginfo( 'name' ),
				'loading' => 'eager',
			]
		);
	}

	/**
	 * The invoice and statement settings, for the Audience wizard.
	 *
	 * @return array {
	 *     @type string     $footer Footer HTML.
	 *     @type array|null $logo   The logo's `id` and `url`, or null.
	 * }
	 */
	public static function get_settings(): array {
		$logo_id = self::get_logo_id();
		return [
			'footer' => self::get_footer(),
			'logo'   => $logo_id ? [
				'id'  => $logo_id,
				'url' => \wp_get_attachment_image_url( $logo_id, 'medium' ),
			] : null,
		];
	}

	/**
	 * Save the invoice and statement settings. Missing keys are left as they are.
	 *
	 * @param array $settings Settings: `footer` HTML, and `logo` as the attachment, its ID, or empty to remove it.
	 * @return array The saved settings.
	 */
	public static function update_settings( array $settings ): array {
		if ( array_key_exists( 'footer', $settings ) ) {
			\update_option( self::FOOTER_OPTION, self::sanitize_footer( $settings['footer'] ), false );
		}
		if ( array_key_exists( 'logo', $settings ) ) {
			$logo = $settings['logo'];
			\update_option( self::LOGO_OPTION, self::sanitize_logo( is_array( $logo ) ? ( $logo['id'] ?? 0 ) : $logo ), false );
		}
		return self::get_settings();
	}

	/**
	 * Render a printable page, in the Neutral newspack-ui style whatever the theme's
	 * colors, since it is printed and filed. Its title is the saved PDF's default file
	 * name, so it takes precedence over SEO plugins' titles.
	 *
	 * @param string $template Body template, in templates/v1.
	 * @param array  $args     Template arguments.
	 * @return string The page markup.
	 */
	private static function render_document( string $template, array $args ): string {
		\add_filter( 'newspack_ui_theme_style_active', '__return_false' );
		$document_title = \esc_html( $args['document_title'] );
		\add_filter(
			'pre_get_document_title',
			function() use ( $document_title ) {
				return $document_title;
			},
			PHP_INT_MAX
		);
		ob_start();
		\load_template(
			__DIR__ . '/templates/v1/billing-document.php',
			false,
			array_merge(
				$args,
				[
					'body_template' => __DIR__ . '/templates/v1/' . $template,
					'publisher'     => self::get_publisher_details(),
					'logo'          => self::get_logo_html(),
					'footer'        => self::get_footer(),
				]
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Render an order's invoice.
	 *
	 * @param \WC_Order $order The order.
	 * @return string The page markup.
	 */
	public static function render_invoice( $order ): string {
		return self::render_document(
			'invoice.php',
			[
				/* translators: %s: the invoice number. */
				'document_title' => sprintf( __( 'Invoice #%s', 'newspack-plugin' ), $order->get_order_number() ) . ' – ' . \get_bloginfo( 'name' ),
				'heading'        => __( 'Invoice', 'newspack-plugin' ),
				'order'          => $order,
			]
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
		$orders  = self::get_statement_orders( $user_id, $period );
		$heading = self::ALL_TIME === $period
			? __( 'All-time billing history', 'newspack-plugin' )
			/* translators: %s: a year. */
			: sprintf( __( '%s billing history', 'newspack-plugin' ), $period );
		$title   = sprintf(
			/* translators: 1: a year, or "All-time". 2: the site name. Also the saved PDF's default file name. */
			__( '%1$s billing history, %2$s', 'newspack-plugin' ),
			self::ALL_TIME === $period ? _x( 'All-time', 'statement period in the page title', 'newspack-plugin' ) : $period,
			\get_bloginfo( 'name' )
		);
		return self::render_document(
			'billing-statement.php',
			[
				'document_title' => $title,
				'heading'        => $heading,
				'orders'         => $orders,
				'totals'         => self::get_totals( $orders ),
				'customer'       => self::get_statement_customer( $user_id, $orders ),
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
	 * donations to list. Prints once per request, wherever the action fires first.
	 *
	 * @param int $heading_level Level of the section heading: 2, or 3 under a host page's own title.
	 */
	public static function render_billing_history( $heading_level = 2 ): void {
		if ( self::$billing_history_printed || ! self::is_available() || ! \is_user_logged_in() ) {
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
