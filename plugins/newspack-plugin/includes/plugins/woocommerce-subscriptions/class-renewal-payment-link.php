<?php
/**
 * Lets a reader pay a renewal from an email in the modal checkout.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * The renewal emails WooCommerce Subscriptions sends, and Newspack's "Payment failed"
 * email, link to WooCommerce's payment page for the renewal order. This class gives
 * those emails a link to the homepage instead, which opens the order in the modal
 * checkout that My Account's Pay buttons open. A signed-out reader signs in first.
 *
 * Only the link in those emails changes. WooCommerce's payment page stays as it is
 * for every other visit, such as a gateway sending the reader back to it, or the
 * modal checkout loading it.
 */
final class Renewal_Payment_Link {
	const ORDER_PARAM = 'np_pay_order';
	const KEY_PARAM   = 'np_order_key';
	const KEY_PATTERN = '/^[\w-]+$/';

	/**
	 * Templates of the WooCommerce Subscriptions emails that link to the renewal payment.
	 */
	const EMAIL_TEMPLATES = [
		'emails/customer-renewal-invoice.php',
		'emails/plain/customer-renewal-invoice.php',
		'emails/customer-payment-retry.php',
		'emails/plain/customer-payment-retry.php',
	];

	/**
	 * The order whose renewal email is rendering, if any.
	 *
	 * @var int
	 */
	private static $email_order_id = 0;

	/**
	 * What the current page opens for a link: the payment, or the sign-in that comes first.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $checkout = null;

	/**
	 * Whether the email's payment URL filter is checking the order's Pay action.
	 *
	 * @var bool
	 */
	private static $is_filtering = false;

	/**
	 * Hook into WooCommerce.
	 */
	public static function init(): void {
		if ( ! WooCommerce_Subscriptions::is_active() ) {
			return;
		}
		\add_action( 'woocommerce_before_template_part', [ __CLASS__, 'start_email_template' ], 10, 4 );
		\add_action( 'woocommerce_after_template_part', [ __CLASS__, 'end_email_template' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'handle_link' ], 11 );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
	}

	/**
	 * Whether the site can open a payment in the modal checkout, after a sign-in.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return Reader_Activation::is_enabled() && method_exists( '\Newspack_Blocks\Modal_Checkout', 'enqueue_modal' );
	}

	/**
	 * Where a reader pays an order from an email.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_payment_url( \WC_Order $order ): string {
		return self::can_link( $order ) ? self::get_link( $order ) : $order->get_checkout_payment_url();
	}

	/**
	 * Give the payment link in a WooCommerce Subscriptions renewal email to the modal checkout.
	 *
	 * @param string $template_name Template name.
	 * @param string $template_path Template path.
	 * @param string $located       Located template file.
	 * @param array  $args          Template args.
	 */
	public static function start_email_template( $template_name, $template_path = '', $located = '', $args = [] ): void {
		if ( in_array( $template_name, self::EMAIL_TEMPLATES, true ) && ( $args['order'] ?? null ) instanceof \WC_Order ) {
			self::$email_order_id = $args['order']->get_id();
			\add_filter( 'woocommerce_get_checkout_payment_url', [ __CLASS__, 'filter_payment_url' ], 20, 2 );
		}
	}

	/**
	 * Stop changing payment links once the email template is done.
	 *
	 * @param string $template_name Template name.
	 */
	public static function end_email_template( $template_name ): void {
		if ( in_array( $template_name, self::EMAIL_TEMPLATES, true ) ) {
			self::$email_order_id = 0;
			\remove_filter( 'woocommerce_get_checkout_payment_url', [ __CLASS__, 'filter_payment_url' ], 20 );
		}
	}

	/**
	 * Filter the payment URL of the order the email is about to the modal checkout link.
	 *
	 * @param string         $url   Payment URL.
	 * @param \WC_Order|null $order The order.
	 * @return string
	 */
	public static function filter_payment_url( $url, $order = null ) {
		if ( self::$is_filtering || ! $order instanceof \WC_Order || $order->get_id() !== self::$email_order_id ) {
			return $url;
		}
		// WooCommerce builds the Pay action's URL through this same filter.
		self::$is_filtering = true;
		try {
			$can_link = self::can_link( $order );
		} finally {
			self::$is_filtering = false;
		}
		return $can_link ? self::get_link( $order ) : $url;
	}

	/**
	 * The link args in a query, when both are well formed.
	 *
	 * @param array<string, mixed> $query Unslashed query args, such as those of the current request.
	 * @return array<string, string> The args, or none.
	 */
	public static function get_link_args( array $query ): array {
		$order_id = $query[ self::ORDER_PARAM ] ?? '';
		$key      = $query[ self::KEY_PARAM ] ?? '';
		if ( ! is_string( $order_id ) || ! ctype_digit( $order_id ) || ! is_string( $key ) || ! preg_match( self::KEY_PATTERN, $key ) ) {
			return [];
		}
		return [
			self::ORDER_PARAM => $order_id,
			self::KEY_PARAM   => $key,
		];
	}

	/**
	 * Act on a link: open the payment for the reader whose order it is, ask a signed-out
	 * reader to sign in first, and send anyone else to My Account. Runs after
	 * Magic_Link::process_token_request(), so a sign-in link that carries these args
	 * signs the reader in before this handler can redirect them.
	 */
	public static function handle_link(): void {
		$args = self::get_link_args( \wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $args ) ) {
			return;
		}
		\nocache_headers();

		$order       = \wc_get_order( (int) $args[ self::ORDER_PARAM ] );
		$is_payable  = $order instanceof \WC_Order && hash_equals( (string) $order->get_order_key(), $args[ self::KEY_PARAM ] ) && self::can_be_paid( $order );
		$destination = \wc_get_page_permalink( 'myaccount' );
		if ( $is_payable && ( ! \is_user_logged_in() || self::is_readers_order( $order ) ) ) {
			if ( self::is_available() && ( \is_user_logged_in() || Reader_Activation::should_render_auth_modal() ) ) {
				self::$checkout = \is_user_logged_in() ? self::get_checkout( $order ) : [ 'signIn' => true ];
				return;
			}
			$destination = $order->get_checkout_payment_url();
		}
		\wp_safe_redirect( $destination );
		exit;
	}

	/**
	 * What the current page opens for a link, if anything.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get_pending_checkout(): ?array {
		return self::$checkout;
	}

	/**
	 * Load the modal checkout, and the script that opens it, on a page opened from a link.
	 */
	public static function enqueue_scripts(): void {
		if ( null === self::$checkout ) {
			return;
		}
		if ( empty( self::$checkout['signIn'] ) ) {
			\Newspack_Blocks\Modal_Checkout::enqueue_modal();
		}
		Newspack::load_common_assets();
		\wp_enqueue_script(
			'newspack-renewal-payment-link',
			Newspack::plugin_url() . '/dist/other-scripts/renewal-payment-link.js',
			[ 'newspack_commons' ],
			Newspack::asset_version( 'other-scripts/renewal-payment-link' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		\wp_localize_script(
			'newspack-renewal-payment-link',
			'newspackRenewalPaymentLink',
			array_merge(
				self::$checkout,
				[
					'params'       => [ self::ORDER_PARAM, self::KEY_PARAM ],
					'loadingLabel' => __( 'Opening your payment…', 'newspack-plugin' ),
				]
			)
		);
	}

	/**
	 * Whether an email can link to the order's payment in the modal checkout: the site
	 * has one, the reader can pay the order, and its key is one the link handler reads.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	private static function can_link( \WC_Order $order ): bool {
		return self::is_available() && preg_match( self::KEY_PATTERN, (string) $order->get_order_key() ) && self::can_be_paid( $order );
	}

	/**
	 * Whether the order can be paid, as My Account's Pay button decides it: WooCommerce's
	 * own condition, after WooCommerce Subscriptions has filtered the order actions.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function can_be_paid( \WC_Order $order ): bool {
		return isset( \wc_get_account_orders_actions( $order )['pay'] );
	}

	/**
	 * The link to pay an order in the modal checkout.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	private static function get_link( \WC_Order $order ): string {
		return \add_query_arg(
			[
				self::ORDER_PARAM => $order->get_id(),
				self::KEY_PARAM   => rawurlencode( (string) $order->get_order_key() ),
			],
			\home_url( '/' )
		);
	}

	/**
	 * Whether the order is the signed-in reader's to pay.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	private static function is_readers_order( \WC_Order $order ): bool {
		$user_id = \get_current_user_id();
		return $user_id > 0 && (int) $order->get_customer_id() === $user_id && \current_user_can( 'pay_for_order', $order->get_id() ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the order-pay endpoint.
	}

	/**
	 * The modal checkout for an order, as My Account's Pay button opens it.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, string>
	 */
	private static function get_checkout( \WC_Order $order ): array {
		$checkout      = [
			'paymentUrl'     => $order->get_checkout_payment_url(),
			'actionType'     => 'pay_order',
			'subscriptionId' => '',
		];
		$subscriptions = function_exists( 'wcs_get_subscriptions_for_order' ) ? \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'renewal' ] ) : [];
		$subscription  = reset( $subscriptions );
		if ( $subscription instanceof \WC_Subscription ) {
			$checkout['actionType']     = WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription ) ? 'donation_renewal' : 'subscription_renewal';
			$checkout['subscriptionId'] = (string) $subscription->get_id();
		}
		return $checkout;
	}
}
