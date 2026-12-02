<?php
/**
 * Tells a reader when a renewal payment fails, with a link to pay with new details.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the "Payment failed" email once per renewal order, on the first failure.
 *
 * WooCommerce Subscriptions sends the reader nothing for the first failed attempt
 * when its retry system is on, which Newspack turns on, and sends its own "Failed
 * order retry" email on later attempts. This email covers that first failure. When
 * the retry system is off, Subscriptions sends its renewal invoice on the failure
 * instead, which this email replaces for the first failure of an automatic renewal
 * so the reader gets one email, not two. Subscriptions sends the invoice before
 * this email, so a later invoice for the same order, such as the one sent once the
 * retries run out or one an admin resends, still goes out.
 *
 * A Stripe renewal that needs the reader to confirm the payment with their bank is
 * marked failed too, but Stripe emails the reader a link to confirm it, so this
 * email stays out of the way.
 */
final class Payment_Failed_Email {
	const EMAIL_TYPE              = 'reader-revenue-payment-failed';
	const SENT_META               = '_newspack_payment_failed_email_sent';
	const AUTHENTICATION_META     = '_newspack_payment_failed_authentication_required';

	/**
	 * Hook into WooCommerce Subscriptions.
	 */
	public static function init(): void {
		if ( ! WooCommerce_Subscriptions::is_enabled() ) {
			return;
		}
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_action( 'wc_gateway_stripe_process_payment_authentication_required', [ __CLASS__, 'mark_authentication_required' ] );
		add_action( 'woocommerce_subscription_renewal_payment_failed', [ __CLASS__, 'handle_payment_failed' ], 10, 2 );
		add_filter( 'woocommerce_email_enabled_customer_renewal_invoice', [ __CLASS__, 'maybe_disable_renewal_invoice' ], 10, 2 );
	}

	/**
	 * Register the email.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_config( $configs ) {
		$configs[ self::EMAIL_TYPE ] = [
			'name'                   => self::EMAIL_TYPE,
			'category'               => 'reader-revenue',
			'chip'                   => 'reader-revenue',
			'recipient'              => 'reader',
			'recommended'            => true,
			'label'                  => __( 'Payment failed', 'newspack-plugin' ),
			'description'            => __( "Email sent to the reader when a renewal payment doesn't go through.", 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent the first time a renewal payment fails.', 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/payment-failed.php',
			'editor_notice'          => __( 'This email is sent the first time a renewal payment fails. Later retries use the "Failed order retry" email.', 'newspack-plugin' ),
			'from_email'             => Reader_Revenue_Emails::get_from_email(),
			'available_placeholders' => Reader_Lifecycle_Emails::with_common_placeholders(
				[
					[
						'label'    => __( 'the customer billing first name', 'newspack-plugin' ),
						'template' => '*BILLING_FIRST_NAME*',
					],
					[
						'label'    => __( 'the payment amount', 'newspack-plugin' ),
						'template' => '*AMOUNT*',
					],
					[
						'label'    => __( '"subscription" or "donation"', 'newspack-plugin' ),
						'template' => '*RECURRING_TYPE*',
					],
					[
						'label'    => __( 'link to pay with new payment details', 'newspack-plugin' ),
						'template' => '*PAYMENT_URL*',
					],
					[
						'label'    => __( 'what failed, worded for a subscription or a donation', 'newspack-plugin' ),
						'template' => '*FAILED_MESSAGE*',
					],
					[
						'label'    => __( 'what to do next, worded for a subscription or a donation', 'newspack-plugin' ),
						'template' => '*FAILED_NEXT_STEP*',
					],
					Reader_Lifecycle_Emails::get_footer_note_placeholder(),
				]
			),
		];
		return $configs;
	}

	/**
	 * Whether a failed renewal payment gets this email.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param \WC_Order        $order        The renewal order that failed.
	 * @return bool
	 */
	public static function should_send( $subscription, $order ): bool {
		return $subscription instanceof \WC_Subscription
			&& $order instanceof \WC_Order
			&& ! $subscription->is_manual()
			&& ! $order->get_meta( self::SENT_META )
			&& ! $order->get_meta( self::AUTHENTICATION_META )
			&& ! Reader_Lifecycle_Emails::is_admin_action();
	}

	/**
	 * Mark a renewal order whose payment Stripe holds for the reader to confirm with
	 * their bank, before Stripe marks it failed.
	 *
	 * @param \WC_Order $order The renewal order.
	 */
	public static function mark_authentication_required( $order ): void {
		if ( $order instanceof \WC_Order && ! $order->get_meta( self::AUTHENTICATION_META ) ) {
			$order->update_meta_data( self::AUTHENTICATION_META, time() );
			$order->save_meta_data();
		}
	}

	/**
	 * Send the email when a renewal payment fails.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param \WC_Order        $order        The renewal order that failed.
	 * @return bool Whether the email was sent.
	 */
	public static function handle_payment_failed( $subscription, $order ): bool {
		if ( ! self::should_send( $subscription, $order ) ) {
			return false;
		}

		$order->update_meta_data( self::SENT_META, time() );
		$order->save_meta_data();

		$sent = Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			Reader_Lifecycle_Emails::get_recipient( $subscription ),
			function () use ( $subscription, $order ) {
				$amount     = wc_price( (float) $order->get_total(), [ 'currency' => $order->get_currency() ] );
				$site_title = Reader_Lifecycle_Emails::get_site_title();
				if ( Reader_Lifecycle_Emails::is_donation( $subscription ) ) {
					/* translators: 1: payment amount. 2: site title. */
					$message = sprintf( __( "We couldn't take %1\$s for your donation to %2\$s. This often happens when a card has expired.", 'newspack-plugin' ), $amount, $site_title );
					$next    = __( 'To keep your donation going, update your payment details.', 'newspack-plugin' );
				} else {
					/* translators: 1: payment amount. 2: site title. */
					$message = sprintf( __( "We couldn't take %1\$s for your subscription to %2\$s. This often happens when a card has expired.", 'newspack-plugin' ), $amount, $site_title );
					$next    = __( 'To keep your subscription going, update your payment details.', 'newspack-plugin' );
				}
				return [
					[
						'template' => '*BILLING_FIRST_NAME*',
						'value'    => esc_html( Reader_Lifecycle_Emails::get_first_name( $subscription ) ),
					],
					[
						'template' => '*AMOUNT*',
						'value'    => $amount,
					],
					[
						'template' => '*RECURRING_TYPE*',
						'value'    => Reader_Lifecycle_Emails::get_recurring_type( $subscription ),
					],
					[
						'template' => '*PAYMENT_URL*',
						'value'    => esc_url( self::get_payment_url( $subscription, $order ) ),
					],
					[
						'template' => '*FAILED_MESSAGE*',
						'value'    => $message,
					],
					[
						'template' => '*FAILED_NEXT_STEP*',
						'value'    => $next,
					],
					[
						'template' => '*FOOTER_NOTE*',
						'value'    => Reader_Lifecycle_Emails::get_footer_note( $subscription ),
					],
				];
			}
		);

		if ( ! $sent ) {
			$order->delete_meta_data( self::SENT_META );
			$order->save_meta_data();
		}
		return $sent;
	}

	/**
	 * Where the reader pays: the failed order's payment page while it still awaits
	 * payment, otherwise the subscription in My Account.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param \WC_Order        $order        The renewal order that failed.
	 * @return string
	 */
	public static function get_payment_url( $subscription, $order ): string {
		return $order->needs_payment() ? $order->get_checkout_payment_url() : $subscription->get_view_order_url();
	}

	/**
	 * Keep WooCommerce Subscriptions' renewal invoice from going out for the first
	 * failure of an automatic renewal, which this email covers.
	 *
	 * @param bool           $enabled Whether the renewal invoice is enabled.
	 * @param \WC_Order|null $order   The renewal order.
	 * @return bool
	 */
	public static function maybe_disable_renewal_invoice( $enabled, $order = null ) {
		if ( ! $enabled || ! $order instanceof \WC_Order || ! $order->has_status( 'failed' ) || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return $enabled;
		}
		if ( ! Emails::can_send_email( self::EMAIL_TYPE ) ) {
			return $enabled;
		}
		foreach ( wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'renewal' ] ) as $subscription ) {
			if ( self::should_send( $subscription, $order ) ) {
				return false;
			}
		}
		return $enabled;
	}
}
