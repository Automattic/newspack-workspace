<?php
/**
 * Confirmation emails for changes a reader makes to a subscription or
 * recurring donation from My Account.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends "Payment method updated" and "Donation updated" emails.
 */
class Subscription_Update_Emails {
	const PAYMENT_METHOD_UPDATED = 'payment-method-updated';
	const DONATION_UPDATED       = 'donation-updated';

	/**
	 * IDs of subscriptions whose payment method the reader changed in this request.
	 *
	 * @var int[]
	 */
	private static $payment_method_updates = [];

	/**
	 * IDs of subscriptions switched in this request.
	 *
	 * @var int[]
	 */
	private static $switched_subscriptions = [];

	/**
	 * IDs of switch orders whose WooCommerce Subscriptions email was replaced.
	 *
	 * @var int[]
	 */
	private static $replaced_switch_emails = [];

	/**
	 * IDs of subscriptions whose payment method change form was submitted in this request.
	 *
	 * @var int[]
	 */
	private static $pay_shortcode_changes = [];

	/**
	 * IDs of subscriptions whose payment method change form was processed successfully.
	 *
	 * @var int[]
	 */
	private static $pay_shortcode_successes = [];

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init() {
		if ( ! WooCommerce_Subscriptions::is_enabled() ) {
			return;
		}
		\add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_configs' ] );
		\add_action( 'woocommerce_subscription_payment_method_updated', [ __CLASS__, 'queue_payment_method_update' ] );
		\add_action( 'woocommerce_subscription_failing_payment_method_updated', [ __CLASS__, 'unqueue_payment_method_update' ] );
		\add_action( 'woocommerce_subscription_change_payment_method_via_pay_shortcode', [ __CLASS__, 'start_pay_shortcode_change' ] );
		\add_filter( 'woocommerce_subscriptions_process_payment_for_change_method_via_pay_shortcode', [ __CLASS__, 'record_pay_shortcode_result' ], PHP_INT_MAX, 2 );
		\add_action( 'woocommerce_subscriptions_switch_completed', [ __CLASS__, 'handle_switch_completed' ], 5 );
		\add_filter( 'woocommerce_email_enabled_customer_completed_switch_order', [ __CLASS__, 'maybe_disable_switch_email' ], 10, 2 );
		\add_action( 'shutdown', [ __CLASS__, 'send_queued_payment_method_updates' ] );
	}

	/**
	 * Register the email configs.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_configs( $configs ) {
		$templates = dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/';
		$common    = [
			[
				'label'    => __( 'the customer billing name', 'newspack-plugin' ),
				'template' => '*BILLING_NAME*',
			],
			[
				'label'    => __( 'the customer billing first name', 'newspack-plugin' ),
				'template' => '*BILLING_FIRST_NAME*',
			],
			[
				'label'    => __( 'the customer billing last name', 'newspack-plugin' ),
				'template' => '*BILLING_LAST_NAME*',
			],
			[
				'label'    => __( 'the product name', 'newspack-plugin' ),
				'template' => '*PRODUCT_NAME*',
			],
			[
				'label'    => __( 'the next payment date, as a sentence (empty when no payment is scheduled)', 'newspack-plugin' ),
				'template' => '*NEXT_PAYMENT*',
			],
			[
				'label'    => __( 'the link to the subscription or donation in My Account', 'newspack-plugin' ),
				'template' => '*SUBSCRIPTION_URL*',
			],
			[
				'label'    => __( 'the contact email to your site (same as the "From" email address)', 'newspack-plugin' ),
				'template' => '*CONTACT_EMAIL*',
			],
			[
				'label'    => __( 'the site title', 'newspack-plugin' ),
				'template' => '*SITE_TITLE*',
			],
			[
				'label'    => __( 'the site url', 'newspack-plugin' ),
				'template' => '*SITE_URL*',
			],
		];

		$configs[ self::PAYMENT_METHOD_UPDATED ] = [
			'name'                   => self::PAYMENT_METHOD_UPDATED,
			'category'               => 'reader-revenue',
			'label'                  => __( 'Payment method updated', 'newspack-plugin' ),
			'description'            => __( 'Email sent to the reader after they change the payment method on a subscription or donation.', 'newspack-plugin' ),
			'template'               => $templates . 'payment-method-updated.php',
			'editor_notice'          => __( 'This email will be sent to a reader after they change the payment method on a subscription or donation in My Account.', 'newspack-plugin' ),
			'from_email'             => Reader_Revenue_Emails::get_from_email(),
			'trigger_description'    => __( 'Sent when a reader changes the payment method on a subscription or donation.', 'newspack-plugin' ),
			'recommended'            => true,
			'available_placeholders' => array_merge(
				$common,
				[
					[
						'label'    => __( 'the new payment method (card brand and last four digits, when available)', 'newspack-plugin' ),
						'template' => '*PAYMENT_METHOD*',
					],
					[
						'label'    => __( 'the type of recurring payment, "subscription" or "donation"', 'newspack-plugin' ),
						'template' => '*SUBSCRIPTION_TYPE*',
					],
					[
						'label'    => __( 'the button label, "Manage subscription" or "Manage donation"', 'newspack-plugin' ),
						'template' => '*BUTTON_TEXT*',
					],
				]
			),
		];

		$configs[ self::DONATION_UPDATED ] = [
			'name'                   => self::DONATION_UPDATED,
			'category'               => 'reader-revenue',
			'label'                  => __( 'Donation updated', 'newspack-plugin' ),
			'description'            => __( 'Email sent to the reader after they change the amount or frequency of a recurring donation.', 'newspack-plugin' ),
			'template'               => $templates . 'donation-updated.php',
			'editor_notice'          => __( 'This email will be sent to a reader after they change the amount or frequency of their recurring donation in My Account.', 'newspack-plugin' ),
			'from_email'             => Reader_Revenue_Emails::get_from_email(),
			'trigger_description'    => __( 'Sent when a reader changes their recurring donation.', 'newspack-plugin' ),
			'recommended'            => true,
			'available_placeholders' => array_merge(
				$common,
				[
					[
						'label'    => __( 'the new donation amount and frequency', 'newspack-plugin' ),
						'template' => '*DONATION_AMOUNT*',
					],
					[
						'label'    => __( 'the amount charged today for the change, as a sentence (empty when nothing was charged)', 'newspack-plugin' ),
						'template' => '*AMOUNT_CHARGED*',
					],
				]
			),
		];

		return $configs;
	}

	/**
	 * Whether a change to a subscription is the reader's own, made from the
	 * front end while signed in as the subscription's owner.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function is_reader_change( $subscription ): bool {
		if ( ( \is_admin() && ! \wp_doing_ajax() ) || \wp_doing_cron() ) {
			return false;
		}
		$user_id = \get_current_user_id();
		return $user_id > 0 && $user_id === (int) $subscription->get_customer_id();
	}

	/**
	 * Note a reader's payment method change, to confirm once the request ends.
	 *
	 * The gateway saves the new card details after this hook fires, so the
	 * email waits until the end of the request to read them.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 */
	public static function queue_payment_method_update( $subscription ) {
		if ( ! $subscription instanceof \WC_Subscription || ! self::is_reader_change( $subscription ) ) {
			return;
		}
		self::$payment_method_updates[ $subscription->get_id() ] = $subscription->get_id();
	}

	/**
	 * Drop a payment method change that came with paying a failed renewal: the
	 * reader gets a receipt for that payment.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 */
	public static function unqueue_payment_method_update( $subscription ) {
		if ( $subscription instanceof \WC_Subscription ) {
			unset( self::$payment_method_updates[ $subscription->get_id() ] );
		}
	}

	/**
	 * Note that the reader submitted the change payment method form.
	 *
	 * WooCommerce Subscriptions updates the payment method before the gateway
	 * validates or charges the card, so a change made through this form is only
	 * confirmed once the gateway reports success.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 */
	public static function start_pay_shortcode_change( $subscription ) {
		if ( $subscription instanceof \WC_Subscription ) {
			self::$pay_shortcode_changes[ $subscription->get_id() ] = $subscription->get_id();
		}
	}

	/**
	 * Note a successful change made through the change payment method form.
	 *
	 * @param array            $result       Payment result.
	 * @param \WC_Subscription $subscription Subscription.
	 * @return array Unchanged payment result.
	 */
	public static function record_pay_shortcode_result( $result, $subscription ) {
		if ( $subscription instanceof \WC_Subscription && is_array( $result ) && 'success' === ( $result['result'] ?? '' ) ) {
			self::$pay_shortcode_successes[ $subscription->get_id() ] = $subscription->get_id();
		}
		return $result;
	}

	/**
	 * Send one "Payment method updated" email for the request's changes.
	 * Choosing to use the new card for every subscription updates them all in
	 * one request, which is still one change, confirmed on the first changed
	 * subscription with a payment scheduled.
	 *
	 * Leaving out subscriptions switched in the same request is defensive: no
	 * switch in WooCommerce Subscriptions or Stripe changes the payment method
	 * in the same request today.
	 *
	 * @return bool Whether an email was sent.
	 */
	public static function send_queued_payment_method_updates(): bool {
		$ids                           = array_diff( self::$payment_method_updates, self::$switched_subscriptions );
		$failed_change                 = ! empty( array_diff( self::$pay_shortcode_changes, self::$pay_shortcode_successes ) );
		self::$payment_method_updates  = [];
		self::$pay_shortcode_changes   = [];
		self::$pay_shortcode_successes = [];
		if ( empty( $ids ) || $failed_change || ! function_exists( 'wcs_get_subscription' ) ) {
			return false;
		}
		$first = null;
		foreach ( $ids as $id ) {
			$subscription = \wcs_get_subscription( $id );
			if ( ! $subscription instanceof \WC_Subscription ) {
				continue;
			}
			if ( $subscription->get_time( 'next_payment' ) > 0 ) {
				return self::send_payment_method_updated_email( $subscription );
			}
			$first = $first ?? $subscription;
		}
		return $first ? self::send_payment_method_updated_email( $first ) : false;
	}

	/**
	 * Send the "Payment method updated" email.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool Whether the email was sent.
	 */
	public static function send_payment_method_updated_email( $subscription ): bool {
		if ( ! Emails::can_send_email( self::PAYMENT_METHOD_UPDATED ) ) {
			return false;
		}
		$is_donation  = WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription );
		$placeholders = array_merge(
			self::get_common_placeholders( $subscription, $is_donation ),
			[
				[
					'template' => '*PAYMENT_METHOD*',
					'value'    => \esc_html( WooCommerce_Connection::get_payment_method_label( $subscription, true ) ),
				],
				[
					'template' => '*SUBSCRIPTION_TYPE*',
					'value'    => $is_donation ? __( 'donation', 'newspack-plugin' ) : __( 'subscription', 'newspack-plugin' ),
				],
				[
					'template' => '*BUTTON_TEXT*',
					'value'    => $is_donation ? __( 'Manage donation', 'newspack-plugin' ) : __( 'Manage subscription', 'newspack-plugin' ),
				],
			]
		);
		return self::send( self::PAYMENT_METHOD_UPDATED, $subscription, $placeholders );
	}

	/**
	 * Confirm a completed switch of a recurring donation. WooCommerce
	 * Subscriptions' own switch email stands down only when every subscription
	 * in the order is a donation that got the "Donation updated" email.
	 *
	 * @param \WC_Order $order Switch order.
	 */
	public static function handle_switch_completed( $order ) {
		if ( ! $order instanceof \WC_Order || ! function_exists( 'wcs_get_objects_property' ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return;
		}
		$switch_data = \wcs_get_objects_property( $order, 'subscription_switch_data' );
		if ( empty( $switch_data ) || ! is_array( $switch_data ) ) {
			return;
		}
		$amount_charged = (float) $order->get_total() > 0 ? \wp_strip_all_tags( \wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ) ) : '';
		$replaced       = true;
		foreach ( array_keys( $switch_data ) as $subscription_id ) {
			self::$switched_subscriptions[ $subscription_id ] = (int) $subscription_id;
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( ! $subscription instanceof \WC_Subscription || ! WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription ) ) {
				$replaced = false;
				continue;
			}
			try {
				$sent = self::send_donation_updated_email( $subscription, $amount_charged );
			} catch ( \Throwable $e ) {
				Logger::log(
					sprintf(
						'Donation updated email failed for subscription %d: %s',
						$subscription->get_id(),
						$e->getMessage()
					),
					'NEWSPACK-SUBSCRIPTION-UPDATE-EMAILS',
					'error'
				);
				$sent = false;
			}
			$replaced = $replaced && $sent;
		}
		if ( $replaced ) {
			self::$replaced_switch_emails[ $order->get_id() ] = $order->get_id();
			$order->add_order_note( __( 'Sent the "Donation updated" email in place of "Subscription switch complete".', 'newspack-plugin' ) );
		}
	}

	/**
	 * Send the "Donation updated" email.
	 *
	 * @param \WC_Subscription $subscription   Donation subscription.
	 * @param string           $amount_charged Formatted amount charged today for the change, if any.
	 * @return bool Whether the email was sent.
	 */
	public static function send_donation_updated_email( $subscription, string $amount_charged = '' ): bool {
		if ( ! Emails::can_send_email( self::DONATION_UPDATED ) ) {
			return false;
		}
		$placeholders = array_merge(
			self::get_common_placeholders( $subscription, true ),
			[
				[
					'template' => '*DONATION_AMOUNT*',
					'value'    => \wp_strip_all_tags( $subscription->get_formatted_order_total() ),
				],
				[
					'template' => '*AMOUNT_CHARGED*',
					'value'    => '' === $amount_charged ? '' : \esc_html(
						sprintf(
							/* translators: %s: amount charged today, such as "$5.00". */
							__( 'You paid %s today for this change.', 'newspack-plugin' ),
							$amount_charged
						)
					),
				],
			]
		);
		return self::send( self::DONATION_UPDATED, $subscription, $placeholders );
	}

	/**
	 * Stand down WooCommerce Subscriptions' "Subscription switch complete" email
	 * for a donation switch that got a "Donation updated" email instead.
	 *
	 * @param bool           $enabled Whether the email is enabled.
	 * @param \WC_Order|null $order   Switch order.
	 * @return bool
	 */
	public static function maybe_disable_switch_email( $enabled, $order = null ) {
		if ( $enabled && $order instanceof \WC_Order && isset( self::$replaced_switch_emails[ $order->get_id() ] ) ) {
			return false;
		}
		return $enabled;
	}

	/**
	 * Placeholders both emails share.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param bool             $is_donation  Whether the subscription is a donation.
	 * @return array
	 */
	private static function get_common_placeholders( $subscription, bool $is_donation ): array {
		$items        = array_values( $subscription->get_items() );
		$next_payment = '';
		if ( $subscription->get_time( 'next_payment' ) > 0 ) {
			$date         = \wp_date( \get_option( 'date_format', 'F j, Y' ), $subscription->get_time( 'next_payment' ) );
			$next_payment = $is_donation
				/* translators: %s: date of the next donation. */
				? sprintf( __( 'Your next donation is on %s.', 'newspack-plugin' ), $date )
				/* translators: %s: date of the next payment. */
				: sprintf( __( 'Your next payment is on %s.', 'newspack-plugin' ), $date );
		}
		return [
			[
				'template' => '*BILLING_NAME*',
				'value'    => \esc_html( trim( $subscription->get_billing_first_name() . ' ' . $subscription->get_billing_last_name() ) ),
			],
			[
				'template' => '*BILLING_FIRST_NAME*',
				'value'    => \esc_html( $subscription->get_billing_first_name() ),
			],
			[
				'template' => '*BILLING_LAST_NAME*',
				'value'    => \esc_html( $subscription->get_billing_last_name() ),
			],
			[
				'template' => '*PRODUCT_NAME*',
				'value'    => empty( $items ) ? '' : \esc_html( $items[0]->get_name() ),
			],
			[
				'template' => '*NEXT_PAYMENT*',
				'value'    => \esc_html( $next_payment ),
			],
			[
				'template' => '*SUBSCRIPTION_URL*',
				'value'    => \esc_url( $subscription->get_view_order_url() ),
			],
		];
	}

	/**
	 * Send an email to a subscription's owner.
	 *
	 * @param string           $type         Email type.
	 * @param \WC_Subscription $subscription Subscription.
	 * @param array            $placeholders Placeholders.
	 * @return bool Whether the email was sent.
	 */
	private static function send( string $type, $subscription, array $placeholders ): bool {
		$recipient = $subscription->get_billing_email();
		if ( ! \is_email( $recipient ) ) {
			$user      = \get_userdata( (int) $subscription->get_customer_id() );
			$recipient = $user ? $user->user_email : '';
		}
		if ( ! \is_email( $recipient ) ) {
			return false;
		}
		return (bool) Emails::send_email( $type, $recipient, $placeholders );
	}
}
