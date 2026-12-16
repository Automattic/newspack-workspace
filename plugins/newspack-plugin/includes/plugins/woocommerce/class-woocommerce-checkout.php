<?php
/**
 * WooCommerce Checkout features.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce Checkout features.
 */
class WooCommerce_Checkout {
	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init() {
		add_action( 'woocommerce_review_order_before_payment', [ __CLASS__, 'newspack_payment_heading' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'maybe_enqueue_tokenization_script' ] );
	}

	/**
	 * Load WooCommerce's saved payment methods script on every checkout page.
	 *
	 * WooCommerce skips it when the payment fields appear after the page loads,
	 * as on One Page Checkout pages and the modal checkout with a $0 cart. Without
	 * it, a "Use a new payment method" option shows for readers with no saved
	 * payment methods and Stripe submits orders with no payment method.
	 */
	public static function maybe_enqueue_tokenization_script() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		self::enqueue_tokenization_script();
	}

	/**
	 * Enqueue the saved payment methods script through the first enabled gateway
	 * that supports saved payment methods. The script is shared by all gateways.
	 */
	public static function enqueue_tokenization_script() {
		if ( ! class_exists( 'WC_Payment_Gateways' ) ) {
			return;
		}
		foreach ( \WC_Payment_Gateways::instance()->payment_gateways() as $gateway ) {
			if ( 'yes' === $gateway->enabled && $gateway->supports( 'tokenization' ) ) {
				$gateway->tokenization_script();
				return;
			}
		}
	}

	/**
	 * Add heading above payment info form.
	 */
	public static function newspack_payment_heading() {
		?>
		<h3><?php esc_html_e( 'Payment info', 'newspack-plugin' ); ?></h3>
		<?php
	}
}

WooCommerce_Checkout::init();
