<?php
/**
 * Tells a reader when a renewal payment fails, with a link to pay with new details.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the "Payment failed" email when an automatic renewal payment fails, once per
 * attempt: on the first failure, and on every later attempt WooCommerce Subscriptions
 * would have emailed the reader about.
 *
 * With the retry system on, which Newspack turns on, each retry rule decides whether
 * the reader hears about an attempt, and Subscriptions sends its own "Failed order
 * retry" email for those. This email goes out for the same attempts instead, saying
 * when the next attempt is, and holds the "Failed order retry" email back. When no
 * rule applies, such as with the retry system off, Subscriptions sends its renewal
 * invoice on the failure instead, which this email replaces in the same way.
 * Subscriptions sends the invoice before this email, so an invoice for an attempt
 * this email already covered, such as one an admin resends, still goes out.
 *
 * A Stripe renewal that needs the reader to confirm the payment with their bank is
 * marked failed too, but Stripe emails the reader a link to confirm it, so this
 * email stays out of the way.
 */
final class Payment_Failed_Email {
	const EMAIL_TYPE              = 'reader-revenue-payment-failed';
	const SENT_META               = '_newspack_payment_failed_email_attempt';
	const AUTHENTICATION_META     = '_newspack_payment_failed_authentication_required';
	const RETRY_EMAIL_TEMPLATE    = 'WCS_Email_Customer_Payment_Retry';

	/**
	 * The retry rule applied to each renewal order that failed in this request, and
	 * the attempt it applied to, by order ID.
	 *
	 * @var array<int, array{attempt: int, rule: object}>
	 */
	private static array $applied_retry_rules = [];

	/**
	 * The attempt whose renewal invoice this email held back, by order ID.
	 *
	 * @var array<int, int>
	 */
	private static array $held_invoices = [];

	/**
	 * Hook into WooCommerce Subscriptions.
	 */
	public static function init(): void {
		if ( ! WooCommerce_Subscriptions::is_enabled() ) {
			return;
		}
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_filter( 'newspack_email_configs', [ __CLASS__, 'describe_replaced_retry_email' ], 20 );
		add_action( 'wc_gateway_stripe_process_payment_authentication_required', [ __CLASS__, 'mark_authentication_required' ] );
		add_action( 'woocommerce_subscriptions_before_apply_retry_rule', [ __CLASS__, 'record_retry_rule' ], 10, 2 );
		add_action( 'woocommerce_subscription_renewal_payment_failed', [ __CLASS__, 'handle_payment_failed' ], 20, 2 );
		add_filter( 'woocommerce_email_enabled_customer_renewal_invoice', [ __CLASS__, 'maybe_disable_renewal_invoice' ], 10, 2 );
		add_filter( 'woocommerce_email_enabled_customer_payment_retry', [ __CLASS__, 'maybe_disable_payment_retry_email' ], 10, 2 );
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
			'trigger_description'    => __( 'Sent when an automatic renewal payment fails, and again on later retries (timing depends on WooCommerce Subscriptions settings).', 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/payment-failed.php',
			'editor_notice'          => __( 'Sent when an automatic renewal payment fails, and again on later retries, following the WooCommerce Subscriptions retry schedule. While this email is on, readers don\'t get the "Failed order retry" email.', 'newspack-plugin' ),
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
						'label'    => __( 'the date of the next payment attempt, when one is scheduled, and what to do next, worded for a subscription or a donation', 'newspack-plugin' ),
						'template' => '*FAILED_NEXT_STEP*',
					],
					Reader_Lifecycle_Emails::get_footer_note_placeholder(),
				]
			),
		];
		return $configs;
	}

	/**
	 * Say on the "Failed order retry" row of the emails list that this email replaces
	 * it, while this email is on.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function describe_replaced_retry_email( $configs ) {
		if ( ! isset( $configs['customer_payment_retry'], $configs[ self::EMAIL_TYPE ] ) ) {
			return $configs;
		}
		$posts = get_posts(
			[
				'post_type'      => Emails::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_key'       => Emails::EMAIL_CONFIG_NAME_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => self::EMAIL_TYPE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		if ( $posts && 'publish' !== $posts[0]->post_status ) {
			return $configs;
		}
		$description = $configs['customer_payment_retry']['trigger_description'] . ' ' . __( 'Replaced by the "Payment failed" email while that email is on.', 'newspack-plugin' );

		$configs['customer_payment_retry']['trigger_description'] = $description;
		$configs['customer_payment_retry']['description']         = $description;
		return $configs;
	}

	/**
	 * Whether this email covers a renewal: an automatic one, not awaiting the reader's
	 * confirmation with their bank, and not changed by an admin.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param \WC_Order        $order        The renewal order.
	 * @return bool
	 */
	public static function covers( $subscription, $order ): bool {
		return $subscription instanceof \WC_Subscription
			&& $order instanceof \WC_Order
			&& ! $subscription->is_manual()
			&& ! $order->get_meta( self::AUTHENTICATION_META )
			&& ! Reader_Lifecycle_Emails::is_admin_action();
	}

	/**
	 * Whether the current failed attempt of a renewal still needs this email.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param \WC_Order        $order        The renewal order that failed.
	 * @return bool
	 */
	public static function should_send( $subscription, $order ): bool {
		return self::covers( $subscription, $order ) && ! self::was_sent( $order, self::get_attempt( $order ) );
	}

	/**
	 * Which attempt at paying a renewal order this is, counting from 0 for the first.
	 *
	 * Each retry rule WooCommerce Subscriptions applies is stored as a retry, so the
	 * retries already stored count the attempts before this one.
	 *
	 * @param \WC_Order $order The renewal order.
	 * @return int
	 */
	public static function get_attempt( $order ): int {
		if ( isset( self::$applied_retry_rules[ $order->get_id() ] ) ) {
			return self::$applied_retry_rules[ $order->get_id() ]['attempt'];
		}
		if ( ! class_exists( 'WCS_Retry_Manager' ) || ! \WCS_Retry_Manager::is_retry_enabled() ) {
			return 0;
		}
		return (int) \WCS_Retry_Manager::store()->get_retry_count_for_order( $order->get_id() );
	}

	/**
	 * Whether this email went out for an attempt.
	 *
	 * @param \WC_Order $order   The renewal order.
	 * @param int       $attempt The attempt.
	 * @return bool
	 */
	private static function was_sent( $order, int $attempt ): bool {
		$last = $order->get_meta( self::SENT_META );
		return is_numeric( $last ) && (int) $last >= $attempt;
	}

	/**
	 * Whether WooCommerce Subscriptions would have emailed the reader about a failed
	 * attempt, which is when this email goes out, along with the first failure.
	 *
	 * @param \WC_Order $order   The renewal order that failed.
	 * @param int       $attempt The attempt.
	 * @return bool
	 */
	private static function is_due( $order, int $attempt ): bool {
		$applied  = self::$applied_retry_rules[ $order->get_id() ] ?? null;
		$template = $applied ? (string) $applied['rule']->get_email_template( 'customer' ) : '';
		if ( '' !== $template && self::RETRY_EMAIL_TEMPLATE !== $template ) {
			return false;
		}
		if ( 0 === $attempt ) {
			return true;
		}
		if ( $applied ) {
			return self::RETRY_EMAIL_TEMPLATE === $template;
		}
		return ( self::$held_invoices[ $order->get_id() ] ?? null ) === $attempt;
	}

	/**
	 * When the payment will be tried again, if a retry rule just scheduled another
	 * attempt.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param \WC_Order        $order        The renewal order that failed.
	 * @return int Timestamp, or 0 when no attempt is scheduled.
	 */
	private static function get_next_retry_time( $subscription, $order ): int {
		$applied = self::$applied_retry_rules[ $order->get_id() ] ?? null;
		if ( ! $applied || $applied['rule']->get_retry_interval() <= 0 || ! $subscription instanceof \WC_Subscription ) {
			return 0;
		}
		$time = (int) $subscription->get_time( 'payment_retry' );
		return $time > time() ? $time : 0;
	}

	/**
	 * Note the retry rule WooCommerce Subscriptions applies to a failed attempt, before
	 * it stores the rule as a retry.
	 *
	 * @param object    $retry_rule The rule being applied.
	 * @param \WC_Order $order      The renewal order that failed.
	 */
	public static function record_retry_rule( $retry_rule, $order ): void {
		if ( is_object( $retry_rule ) && $order instanceof \WC_Order ) {
			self::$applied_retry_rules[ $order->get_id() ] = [
				'attempt' => self::get_attempt( $order ),
				'rule'    => $retry_rule,
			];
		}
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
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}
		$attempt    = self::get_attempt( $order );
		$due        = self::is_due( $order, $attempt );
		$next_retry = self::get_next_retry_time( $subscription, $order );
		unset( self::$applied_retry_rules[ $order->get_id() ], self::$held_invoices[ $order->get_id() ] );

		if ( ! $due || ! self::covers( $subscription, $order ) || self::was_sent( $order, $attempt ) ) {
			return false;
		}

		$previous = $order->get_meta( self::SENT_META );
		$order->update_meta_data( self::SENT_META, $attempt );
		$order->save_meta_data();

		$sent = Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			Reader_Lifecycle_Emails::get_recipient( $subscription ),
			function () use ( $subscription, $order, $next_retry ) {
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
				if ( $next_retry ) {
					/* translators: %s: date of the next payment attempt. */
					$next = sprintf( __( "We'll try again on %s.", 'newspack-plugin' ), esc_html( Reader_Lifecycle_Emails::format_date( $next_retry ) ) ) . ' ' . $next;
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
					self::get_button_label_placeholder( $order ),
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
			if ( is_numeric( $previous ) ) {
				$order->update_meta_data( self::SENT_META, (int) $previous );
			} else {
				$order->delete_meta_data( self::SENT_META );
			}
			$order->save_meta_data();
		}
		return $sent;
	}

	/**
	 * Where the reader pays: the failed order, in the modal checkout where the site
	 * has one, while My Account would offer to pay it, otherwise the subscription in My Account.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param \WC_Order        $order        The renewal order that failed.
	 * @return string
	 */
	public static function get_payment_url( $subscription, $order ): string {
		return Renewal_Payment_Link::can_be_paid( $order ) ? Renewal_Payment_Link::get_payment_url( $order ) : $subscription->get_view_order_url();
	}

	/**
	 * Relabel the button from "Update payment method" to "Pay now" when it pays the
	 * order, in the saved email as well as the default template. A button the
	 * publisher reworded no longer matches, and keeps their wording.
	 *
	 * @param \WC_Order $order The renewal order that failed.
	 * @return array Placeholder.
	 */
	private static function get_button_label_placeholder( $order ): array {
		$label = __( 'Update payment method', 'newspack-plugin' );
		return [
			'template' => '>' . $label . '</a>',
			'value'    => Renewal_Payment_Link::can_be_paid( $order ) ? '>' . __( 'Pay now', 'newspack-plugin' ) . '</a>' : '>' . $label . '</a>',
		];
	}

	/**
	 * Keep WooCommerce Subscriptions' renewal invoice from going out for a failed
	 * attempt at an automatic renewal, which this email covers.
	 *
	 * @param bool           $enabled Whether the renewal invoice is enabled.
	 * @param \WC_Order|null $order   The renewal order.
	 * @return bool
	 */
	public static function maybe_disable_renewal_invoice( $enabled, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			return $enabled;
		}
		if ( ! $enabled || ! $order->has_status( 'failed' ) || ! function_exists( 'wcs_get_subscriptions_for_order' ) || ! function_exists( 'wcs_is_order_last_renewal_of_subscription' ) || ! Emails::can_send_email( self::EMAIL_TYPE ) ) {
			self::forget_order( $order );
			return $enabled;
		}
		foreach ( wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'renewal' ] ) as $subscription ) {
			if ( wcs_is_order_last_renewal_of_subscription( $order, $subscription ) && self::should_send( $subscription, $order ) && self::can_reach_reader( $subscription ) ) {
				self::$held_invoices[ $order->get_id() ] = self::get_attempt( $order );
				return false;
			}
		}
		self::forget_order( $order );
		return $enabled;
	}

	/**
	 * Drop what was noted about a renewal order during this request.
	 *
	 * @param \WC_Order $order The renewal order.
	 */
	private static function forget_order( $order ): void {
		unset( self::$applied_retry_rules[ $order->get_id() ], self::$held_invoices[ $order->get_id() ] );
	}

	/**
	 * Whether an email for a subscription has an address to go to.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	private static function can_reach_reader( $subscription ): bool {
		return '' !== Reader_Lifecycle_Emails::get_recipient( $subscription );
	}

	/**
	 * Keep WooCommerce Subscriptions' "Failed order retry" email from going out for an
	 * automatic renewal this email covers, while this email is on.
	 *
	 * @param bool           $enabled Whether the "Failed order retry" email is enabled.
	 * @param \WC_Order|null $order   The renewal order.
	 * @return bool
	 */
	public static function maybe_disable_payment_retry_email( $enabled, $order = null ) {
		if ( ! $enabled || ! $order instanceof \WC_Order || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return $enabled;
		}
		if ( ! Emails::can_send_email( self::EMAIL_TYPE ) ) {
			return $enabled;
		}
		foreach ( wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'renewal' ] ) as $subscription ) {
			if ( self::covers( $subscription, $order ) && self::can_reach_reader( $subscription ) ) {
				return false;
			}
		}
		return $enabled;
	}
}
