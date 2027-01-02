<?php
/**
 * Where a reader lands after paying for a donation or subscription from My Account.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a reader who pays from My Account back to the donation or subscription the
 * payment is for, with a message that says what changed.
 *
 * My Account's checkouts end on /my-account/?newspack_payment_return={order_id}: the
 * modal checkout sends the reader there when it closes, and a paid checkout outside the
 * modal returns there in place of the order received page. Checkouts started anywhere
 * else never reach it, so they keep WooCommerce's own return.
 */
final class My_Account_Payment_Return {
	const QUERY_ARG = 'newspack_payment_return';

	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_action( 'init', [ __CLASS__, 'register_hooks' ], 0 );
	}

	/**
	 * Register the hooks once plugins have had the chance to choose the My Account version.
	 *
	 * @codeCoverageIgnore
	 */
	public static function register_hooks(): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		\add_action( 'template_redirect', [ __CLASS__, 'handle_return' ], 4 );
		\add_filter( 'woocommerce_get_return_url', [ __CLASS__, 'filter_return_url' ], 20, 2 );
	}

	/**
	 * Whether My Account handles the return, which needs the Newspack My Account UI v1.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return Reader_Activation::is_enabled() && version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' );
	}

	/**
	 * The URL My Account's checkouts return to, without an order, or an empty string when
	 * My Account doesn't handle the return. The front end adds the order once the checkout
	 * is done.
	 *
	 * @return string
	 */
	public static function get_base_url(): string {
		return self::is_enabled() && function_exists( 'wc_get_page_permalink' ) ? (string) \wc_get_page_permalink( 'myaccount' ) : '';
	}

	/**
	 * The URL a checkout for an order returns to.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_return_url( \WC_Order $order ): string {
		return \add_query_arg( self::QUERY_ARG, $order->get_id(), self::get_base_url() );
	}

	/**
	 * Return a checkout started from My Account outside the modal to My Account, when it
	 * has paid for a reader's existing subscription: a resubscribe, a renewal or a switch.
	 * An order that isn't paid yet keeps the order received page, where gateways that
	 * redirect off-site confirm the payment and offline gateways show their instructions.
	 * The modal checkout keeps its own thank-you step, which sends the reader on when
	 * it closes.
	 *
	 * @param string         $url   The return URL.
	 * @param \WC_Order|null $order The order.
	 * @return string
	 */
	public static function filter_return_url( $url, $order ) {
		if (
			! $order instanceof \WC_Order
			|| ! \is_user_logged_in()
			|| (int) $order->get_customer_id() !== \get_current_user_id()
			|| str_contains( (string) $url, 'modal_checkout=' )
			|| ! My_Account_Invoices::is_paid_order( $order )
			|| ! WooCommerce_My_Account::is_from_my_account()
			|| ! function_exists( 'wcs_order_contains_subscription' )
			|| ! \wcs_order_contains_subscription( $order, [ 'resubscribe', 'renewal', 'switch' ] )
		) {
			return $url;
		}
		return self::get_return_url( $order );
	}

	/**
	 * Send a reader returning from a payment to get_destination(), with its message.
	 * Anyone else's order, or one that doesn't exist, leaves the reader on My Account.
	 */
	public static function handle_return(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only redirects, and only to the reader's own pages.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) || ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		// Signed-out readers get the account page's sign-in form, which returns them here.
		if ( ! \is_user_logged_in() ) {
			return;
		}
		$order_id = \absint( \wp_unslash( $_GET[ self::QUERY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order    = $order_id ? \wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || (int) $order->get_customer_id() !== \get_current_user_id() ) {
			\wp_safe_redirect( self::get_base_url() );
			exit;
		}
		$destination = self::get_destination( $order );
		if ( '' !== $destination['message'] ) {
			\wc_add_notice( $destination['message'], $destination['notice_type'] );
		}
		\wp_safe_redirect( $destination['url'] );
		exit;
	}

	/**
	 * Where a reader goes after paying for one of their orders from My Account, and what
	 * the message there says: a snackbar once the payment is through, a notice while it
	 * is still processing. A payment for a subscription leads to that subscription: the
	 * new one for a resubscribe, the one renewed or switched otherwise. Any other order
	 * goes where My Account sent it before: back to the page the reader paid from for a
	 * donation, else the order's page. A gift's page and the checkout's last step already say
	 * what happens to it, so it gets no message.
	 *
	 * @param \WC_Order $order The order, which must be the current reader's.
	 * @return array{url: string, message: string, notice_type: string}
	 */
	public static function get_destination( \WC_Order $order ): array {
		$subscription = self::get_subscription( $order );
		if ( ! $subscription ) {
			return [
				'url'         => self::get_fallback_url( $order ),
				'message'     => '',
				'notice_type' => '',
			];
		}
		if ( Gift_Subscriptions::is_gift( $subscription ) ) {
			return [
				'url'         => $subscription->get_view_order_url(),
				'message'     => '',
				'notice_type' => '',
			];
		}
		$is_paid = My_Account_Invoices::is_paid_order( $order );
		return [
			'url'         => $subscription->get_view_order_url(),
			'message'     => $is_paid || $order->has_status( [ 'on-hold', 'pending' ] ) ? self::get_message( $order, $subscription, $is_paid ) : '',
			'notice_type' => $is_paid ? 'success' : 'notice',
		];
	}

	/**
	 * The subscription a payment is for, when the current reader may see it. A resubscribe
	 * order is the parent of the subscription it starts, so the new subscription comes first.
	 *
	 * @param \WC_Order $order The order.
	 * @return \WC_Subscription|null
	 */
	private static function get_subscription( \WC_Order $order ): ?\WC_Subscription {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return null;
		}
		foreach ( [ 'parent', 'renewal', 'switch' ] as $order_type ) {
			foreach ( (array) \wcs_get_subscriptions_for_order( $order, [ 'order_type' => $order_type ] ) as $subscription ) {
				if ( \current_user_can( 'view_order', $subscription->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-subscription endpoint.
					return $subscription;
				}
			}
		}
		return null;
	}

	/**
	 * Where an order that isn't for a subscription returns to: for a donation, the page the
	 * reader paid from, else their Donations; for anything else, the order's page.
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	private static function get_fallback_url( \WC_Order $order ): string {
		if ( ! My_Account_Donations::is_donation_only_order( $order ) ) {
			return $order->get_view_order_url();
		}
		$referer = \wp_get_referer();
		if ( $referer && ! str_contains( $referer, self::QUERY_ARG . '=' ) ) {
			return $referer;
		}
		return \wc_get_account_endpoint_url( My_Account_Donations::get_section( $order ) );
	}

	/**
	 * The message for a payment toward a subscription. A payment that hasn't cleared yet,
	 * such as a bank transfer awaiting confirmation, says so rather than claim the change.
	 *
	 * @param \WC_Order        $order        The order.
	 * @param \WC_Subscription $subscription The subscription it pays for.
	 * @param bool             $is_paid      Whether the order is paid.
	 * @return string
	 */
	private static function get_message( \WC_Order $order, \WC_Subscription $subscription, bool $is_paid ): string {
		$is_donation    = My_Account_Donations::is_donation_subscription( $subscription );
		$is_resubscribe = \wcs_order_contains_subscription( $order, 'resubscribe' );
		if ( ! $is_paid ) {
			if ( $is_resubscribe ) {
				return $is_donation
					? __( 'Your payment is processing. Your donation will restart once it goes through.', 'newspack-plugin' )
					: __( 'Your payment is processing. Your subscription will restart once it goes through.', 'newspack-plugin' );
			}
			return $is_donation
				? __( "Your payment is processing. We'll update your donation once it goes through.", 'newspack-plugin' )
				: __( "Your payment is processing. We'll update your subscription once it goes through.", 'newspack-plugin' );
		}
		if ( $is_resubscribe ) {
			return $is_donation ? __( 'Your donation has restarted.', 'newspack-plugin' ) : __( 'Your subscription has restarted.', 'newspack-plugin' );
		}
		if ( \wcs_order_contains_subscription( $order, 'switch' ) ) {
			return $is_donation ? __( 'Your donation has been updated.', 'newspack-plugin' ) : __( 'Your subscription has been updated.', 'newspack-plugin' );
		}
		if ( function_exists( 'wcs_order_contains_early_renewal' ) && \wcs_order_contains_early_renewal( $order ) ) {
			return $is_donation ? __( 'Payment received. Thank you for your donation.', 'newspack-plugin' ) : __( 'Payment received. Your subscription has been renewed.', 'newspack-plugin' );
		}
		if ( \wcs_order_contains_subscription( $order, 'renewal' ) ) {
			return $is_donation ? __( 'Payment received. Your donation is active again.', 'newspack-plugin' ) : __( 'Payment received. Your subscription is active again.', 'newspack-plugin' );
		}
		return $is_donation ? __( 'Payment received. Your donation is active.', 'newspack-plugin' ) : __( 'Payment received. Your subscription is active.', 'newspack-plugin' );
	}
}
My_Account_Payment_Return::init();
