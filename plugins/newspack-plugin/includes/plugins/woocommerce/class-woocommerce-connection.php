<?php
/**
 * Connection with WooCommerce's features.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Connection with WooCommerce's features.
 */
class WooCommerce_Connection {
	/**
	 * Statuses considered active.
	 */
	const ACTIVE_SUBSCRIPTION_STATUSES = [ 'active', 'pending-cancel' ];
	const ACTIVE_ORDER_STATUSES = [ 'processing', 'completed' ];


	/**
	 * These are the status a subscription can have for us to consider it from a former subscriber.
	 */
	const FORMER_SUBSCRIBER_STATUSES = [ 'on-hold', 'cancelled', 'expired' ];

	/**
	 * Subscription meta marking that the customizable cancellation email was sent.
	 */
	const CANCELLATION_EMAIL_SENT_META = '_newspack_subscription_cancelled_email_sent';

	/**
	 * IDs of subscriptions being cancelled in this request to erase their personal data.
	 *
	 * @var int[]
	 */
	private static $subscriptions_being_erased = [];

	/**
	 * IDs of subscriptions the customizable cancellation email went to for the status change being dispatched.
	 *
	 * @var int[]
	 */
	private static $cancellation_emails_sent = [];

	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init() {
		include_once __DIR__ . '/class-woocommerce-logs.php';
		include_once __DIR__ . '/class-woocommerce-cli.php';
		include_once __DIR__ . '/class-woocommerce-cover-fees.php';
		include_once __DIR__ . '/class-woocommerce-emails.php';
		include_once __DIR__ . '/class-woocommerce-email-style-sync.php';
		include_once __DIR__ . '/class-woocommerce-order-utm.php';
		include_once __DIR__ . '/class-woocommerce-products.php';
		include_once __DIR__ . '/class-woocommerce-checkout.php';
		include_once __DIR__ . '/class-woocommerce-store-api-free-products.php';
		include_once __DIR__ . '/class-woocommerce-store-api-checkout-protection.php';
		include_once __DIR__ . '/class-woocommerce-product-validator.php';
		include_once __DIR__ . '/class-woocommerce-duplicate-orders.php';
		include_once __DIR__ . '/class-woocommerce-update-payment-notice.php';
		include_once __DIR__ . '/class-woocommerce-custom-currency-symbol.php';
		include_once __DIR__ . '/class-woocommerce-cart-session.php';
		include_once __DIR__ . '/class-woocommerce-coupon-cache.php';

		\add_action( 'admin_init', [ __CLASS__, 'disable_woocommerce_setup' ] );
		// Newspack configures WooCommerce itself; suppress WC's first-run setup-wizard
		// redirect (runs before WC's admin_redirects at the default priority of 10).
		\add_action( 'admin_init', [ __CLASS__, 'prevent_setup_wizard_redirect' ], 1 );
		\add_filter( 'woocommerce_prevent_automatic_wizard_redirect', '__return_true' );
		\add_action( 'wp_loaded', [ __CLASS__, 'disable_legacy_form_checkout' ], 1 );
		\add_filter( 'option_woocommerce_subscriptions_allow_switching', [ __CLASS__, 'force_allow_subscription_switching' ], 10, 2 );
		\add_filter( 'option_woocommerce_subscriptions_allow_switching_nyp_price', [ __CLASS__, 'force_allow_subscription_switching' ], 10, 2 );
		\add_filter( 'option_woocommerce_subscriptions_enable_retry', [ __CLASS__, 'force_allow_failed_payment_retry' ] );
		\add_filter( 'default_option_woocommerce_subscriptions_allow_switching', [ __CLASS__, 'force_allow_subscription_switching' ], 10, 2 );
		\add_filter( 'default_option_woocommerce_subscriptions_allow_switching_nyp_price', [ __CLASS__, 'force_allow_subscription_switching' ], 10, 2 );
		\add_filter( 'default_option_woocommerce_subscriptions_enable_retry', [ __CLASS__, 'force_allow_failed_payment_retry' ] );
		\add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'maybe_update_reader_display_name' ], 10, 2 );
		\add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'maybe_update_giver_display_name' ], 10, 2 );
		\add_filter( 'woocommerce_related_products', [ __CLASS__, 'disable_related_products' ] );
		\add_action( 'cli_init', [ __CLASS__, 'register_cli_commands' ] );

		// Emails.
		/**
		 * Priority 5, ahead of WooCommerce's own Completed Order email at 10.
		 * disable_duplicate_wc_completed_order_email() decides by reading the
		 * sent marker this call writes, so the send has to have happened —
		 * or failed — before WooCommerce asks whether its email is enabled.
		 */
		\add_filter( 'woocommerce_order_status_completed_notification', [ __CLASS__, 'send_customizable_receipt_email' ], 5 );
		\add_filter( 'woocommerce_email_enabled_customer_completed_order', [ __CLASS__, 'disable_duplicate_wc_completed_order_email' ], 10, 2 );
		/**
		 * Priority 5, ahead of the Customer Cancelled Subscription email that
		 * WooCommerce Subscriptions 9.4 hooks at 10, for the same reason as the
		 * receipt above: disable_duplicate_wcs_cancelled_subscription_email()
		 * stands down only for a subscription this call has already emailed.
		 */
		\add_action( 'cancelled_subscription_notification', [ __CLASS__, 'send_customizable_cancellation_email' ], 5 );
		\add_filter( 'woocommerce_email_enabled_customer_cancelled_subscription', [ __CLASS__, 'disable_duplicate_wcs_cancelled_subscription_email' ], 10, 2 );
		// Priority 11, after WooCommerce Subscriptions' email at 10 has read the list.
		\add_action( 'cancelled_subscription_notification', [ __CLASS__, 'forget_cancellation_email_sent' ], 11 );
		\add_action( 'woocommerce_privacy_before_remove_subscription_personal_data', [ __CLASS__, 'flag_subscription_being_erased' ] );
		\add_action( 'woocommerce_subscription_status_pending-cancel_to_active', [ __CLASS__, 'clear_cancellation_email_sent_marker' ] );

		// woocommerce-memberships-for-teams plugin.
		\add_filter( 'wc_memberships_for_teams_product_team_user_input_fields', [ __CLASS__, 'wc_memberships_for_teams_product_team_user_input_fields' ] );
		\add_filter( 'woocommerce_form_field_args', [ __CLASS__, 'wc_memberships_for_teams_filter_team_name_in_form' ], 10, 3 );

		\add_action( 'woocommerce_payment_complete', [ __CLASS__, 'order_paid' ], 101 );
		\add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'rate_limit_checkout' ], 10, 2 );
		\add_filter( 'woocommerce_add_payment_method_form_is_valid', [ __CLASS__, 'rate_limit_payment_methods' ] );

		// Always save Stripe payment method to existing subscriptions and set as default.
		\add_filter( 'wc_stripe_save_to_subs_checked', '__return_true' );
		\add_action( 'woocommerce_new_payment_token', [ __CLASS__, 'set_payment_method_as_default' ], 10, 2 );
		\add_action( 'wc_stripe_payment_fields_stripe', [ __CLASS__, 'add_payment_method_form_notice' ], 5 );

		\add_filter( 'page_template', [ __CLASS__, 'page_template' ] );
		\add_filter( 'get_post_metadata', [ __CLASS__, 'get_post_metadata' ], 10, 3 );
	}

	/**
	 * Check if the given status is considered active in Woo Subscriptions.
	 *
	 * @param string $status Subscription status.
	 *
	 * @return boolean
	 */
	public static function is_subscription_active( $status ) {
		$status = str_replace( 'wc-', '', $status ); // Normalize status strings.
		return in_array( $status, self::ACTIVE_SUBSCRIPTION_STATUSES, true );
	}

	/**
	 * Whether a subscription's move from one status to another can change what its
	 * readers are entitled to. Only a move between two statuses that both grant
	 * access, such as Active to Pending cancel, leaves it as it was. A plan switch
	 * keeps the status but may change the products, so the same status on both
	 * sides counts as a change. On hold to Active after a retry counts too: the
	 * status pair can't show payment recovery.
	 *
	 * @param string $before Status before the change.
	 * @param string $after  Status after the change.
	 *
	 * @return bool
	 */
	public static function status_change_affects_access( string $before, string $after ): bool {
		if ( $before === $after ) {
			return true;
		}
		return ! ( self::is_subscription_active( $before ) && self::is_subscription_active( $after ) );
	}

	/**
	 * Whether a subscription is in payment recovery: on-hold after a failed
	 * renewal payment, with a retry still outstanding in the Woo Subscriptions
	 * failed-payment retry system (the dunning window).
	 *
	 * The presence of a `payment_retry` date is the signal, not whether that
	 * date is still in the future. Woo Subscriptions sets the date when it
	 * applies a retry rule and deletes it as soon as the retry leaves
	 * pending/processing without a successor being scheduled
	 * (`WCS_Retry_Manager::maybe_delete_payment_retry_date()`), so the date
	 * exists exactly while a retry is outstanding and the recovery window
	 * closes on its own once retries are exhausted. Comparing against the
	 * current time would instead deny access whenever the Action Scheduler
	 * queue runs behind — an overdue retry is still a pending one. This matches
	 * how the rest of the plugin reads the date (see `On_Hold_Duration` and the
	 * subscription-cleanup CLI command).
	 *
	 * One residual case does not self-close: if the scheduled retry action fails
	 * permanently at the Action Scheduler level, Woo Subscriptions only logs it
	 * (`WCS_Failed_Scheduled_Action_Manager`) — the retry record stays `pending`,
	 * so the date is never deleted and recovery persists for as long as the
	 * subscription stays on-hold. Reading the retry store's status instead would
	 * not help: the record it would read is the one left pending. Any touch of the
	 * subscription's status clears the date (`WCS_Retry_Manager::maybe_cancel_retry()`),
	 * so this only bites a subscription nothing ever touches again. Closing it
	 * properly needs a bound the retry system does not provide — e.g. capping the
	 * grace at the configured on-hold duration.
	 *
	 * @param \WC_Subscription|false $subscription Subscription object.
	 *
	 * @return bool
	 */
	public static function is_subscription_in_payment_recovery( $subscription ) {
		$in_payment_recovery = $subscription
			&& $subscription->has_status( 'on-hold' )
			&& (int) $subscription->get_time( 'payment_retry' ) > 0;

		/**
		 * Filters whether a subscription counts as being in payment recovery.
		 *
		 * Note the `payment_retry` date is only set by the Woo Subscriptions retry
		 * system, which is OFF by default (`woocommerce_subscriptions_enable_retry`
		 * defaults to 'no'; Newspack force-enables it via
		 * `force_allow_failed_payment_retry`). Sites relying on gateway-managed
		 * retries instead (e.g. Stripe smart retries) get no recovery window from
		 * the default logic and should hook this filter to define their own.
		 *
		 * Whatever signal a filter uses must be self-closing. Returning true for
		 * any on-hold subscription — without checking that a retry is genuinely
		 * outstanding — grants paid access indefinitely to every subscription
		 * that is parked on-hold, including ones the retry system gave up on long
		 * ago. Gate custom logic on a real pending-retry record (e.g. the
		 * gateway's own dunning state), not on the status alone.
		 *
		 * @param bool                   $in_payment_recovery Whether the subscription is in payment recovery.
		 * @param \WC_Subscription|false $subscription        Subscription object.
		 */
		return (bool) apply_filters( 'newspack_is_subscription_in_payment_recovery', $in_payment_recovery, $subscription );
	}

	/**
	 * Register CLI command
	 *
	 * @return void
	 */
	public static function register_cli_commands() {
		\WP_CLI::add_command( 'newspack-woocommerce', 'Newspack\\WooCommerce_Cli' );
	}

	/**
	 * Hide WooCommerce's setup task list. Newspack does the setup behind the scenes.
	 */
	public static function disable_woocommerce_setup() {
		if ( class_exists( '\Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists' ) ) {
			$task_list = \Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists::get_list( 'setup' );
			if ( $task_list ) {
				$task_list->hide();
			}
		}
	}

	/**
	 * Prevent WooCommerce from redirecting to its setup wizard after activation.
	 *
	 * WC sets the `_wc_activation_redirect` transient on activation and consumes it on
	 * the next admin page load to redirect to the onboarding/setup wizard. Newspack
	 * installs and configures WooCommerce as part of Audience Management setup, so this
	 * redirect would yank the admin out of the Newspack flow. Clearing the transient
	 * (the common trigger across WC versions) suppresses the redirect; the wizard is
	 * still reachable manually.
	 */
	public static function prevent_setup_wizard_redirect() {
		if ( \get_transient( '_wc_activation_redirect' ) ) {
			\delete_transient( '_wc_activation_redirect' );
		}
	}

	/**
	 * Remove support for the legacy form-based checkout.
	 * It's not necessary because all sites use modal or ajax checkout.
	 */
	public static function disable_legacy_form_checkout() {
		/**
		 * Re-enables the legacy WooCommerce form-based checkout process.
		 * By default, Newspack uses modal or AJAX checkout for better UX.
		 *
		 * @constant NEWSPACK_ALLOW_LEGACY_FORM_CHECKOUT
		 * @type     bool
		 * @default  Legacy form checkout disabled (uses modal/ajax checkout)
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_ALLOW_LEGACY_FORM_CHECKOUT', true );
		 */
		if ( defined( 'NEWSPACK_ALLOW_LEGACY_FORM_CHECKOUT' ) && NEWSPACK_ALLOW_LEGACY_FORM_CHECKOUT ) {
			return;
		}

		if ( class_exists( 'WC_Form_Handler' ) ) {
			\remove_action( 'wp_loaded', [ 'WC_Form_Handler', 'checkout_action' ], 20 );

			// Throw error if someone attempts a POST to the Checkout.
			if ( filter_input( INPUT_POST, 'woocommerce_checkout_place_order', FILTER_SANITIZE_SPECIAL_CHARS ) ) {
				http_response_code( 403 );
				exit();
			}
		}
	}

	/**
	 * Disable related products on product pages.
	 *
	 * @param array $related_products Related products.
	 *
	 * @return array
	 */
	public static function disable_related_products( $related_products ) {
		/**
		 * Re-enables WooCommerce related products display on product pages.
		 * Newspack disables these by default for a cleaner donation/membership experience.
		 *
		 * @constant NEWSPACK_ALLOW_RELATED_PRODUCTS
		 * @type     bool
		 * @default  Related products disabled on product pages
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_ALLOW_RELATED_PRODUCTS', true );
		 */
		if ( defined( 'NEWSPACK_ALLOW_RELATED_PRODUCTS' ) && NEWSPACK_ALLOW_RELATED_PRODUCTS ) {
			return $related_products;
		}
		return [];
	}

	/**
	 * Donations actions when order is processed.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function order_paid( $order_id ) {
		$product_id = Donations::get_order_donation_product_id( $order_id );

		/** Bail if not a donation order. */
		if ( false === $product_id ) {
			return;
		}

		/**
		 * Fires when a donation order is processed.
		 *
		 * @param int $order_id   Order post ID.
		 * @param int $product_id Donation product post ID.
		 */
		\do_action( 'newspack_donation_order_processed', $order_id, $product_id );
	}

	/**
	 * Get client IP.
	 *
	 * @return string|null Client IP.
	 */
	private static function get_client_ip() {
		foreach ( array( 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR' ) as $key ) {
			if ( array_key_exists( $key, $_SERVER ) === true ) {
				foreach ( explode( ',', $_SERVER[ $key ] ) as $ip ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below
					$ip = trim( $ip );

					if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) !== false ) {
						return $ip;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Check if rate limiting by user should be enabled for checkout and payment methods.
	 *
	 * @return bool
	 */
	public static function rate_limiting_enabled() {
		/**
		 * Number of seconds to wait before allowing the same user to attempt
		 * another checkout action. Set to 0 to disable rate limiting.
		 * Helps prevent duplicate orders and abuse.
		 *
		 * @constant NEWSPACK_CHECKOUT_RATE_LIMIT
		 * @type     int
		 * @default  Rate limiting disabled (0)
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_CHECKOUT_RATE_LIMIT', 90 );
		 */
		return defined( 'NEWSPACK_CHECKOUT_RATE_LIMIT' ) && is_int( NEWSPACK_CHECKOUT_RATE_LIMIT ) && 0 !== NEWSPACK_CHECKOUT_RATE_LIMIT && class_exists( 'WC_Rate_Limiter' );
	}

	/**
	 * Check the rate limit for the current user or IP.
	 * Currently locked behind a NEWSPACK_CHECKOUT_RATE_LIMIT environment constant, for controlled rollout.
	 *
	 * @param string $action_name   The action the user is trying to perform.
	 * @param string $error_message Error message to display or return if the user should be rate-limited.
	 * @param bool   $return_error  If true and the user should be rate-limited, return a WP_Error with the given message instead of a boolean value.
	 *
	 * @return bool|WP_Error True or WP_Error if the rate limit is exceeded, false otherwise.
	 */
	public static function rate_limit_by_user( $action_name, $error_message = '', $return_error = false ) {
		$rate_limited = false;
		if ( ! self::rate_limiting_enabled() ) {
			return $rate_limited;
		}
		if ( ! $error_message ) {
			$error_message = __( 'Please wait a moment before trying again.', 'newspack-plugin' );
		}
		$user_id    = get_current_user_id();
		$now        = time();
		$rate_limit = defined( 'NEWSPACK_CHECKOUT_RATE_LIMIT' ) ? (int) NEWSPACK_CHECKOUT_RATE_LIMIT : 90; // Number of seconds to wait before allowing the same user to attempt another checkout action. Default: 90.
		if ( 0 === $rate_limit ) {
			return $rate_limited; // If $rate_limit is 0 seconds, no need to proceed.
		}

		// If not logged in, use IP.
		if ( ! $user_id ) {
			$user_id = self::get_client_ip();
		}
		if ( ! $user_id ) {
			return $rate_limited;
		}
		$hashed_user_id = \wp_hash( $user_id, 'nonce', 'sha256' );
		$user_action    = "{$action_name}_{$hashed_user_id}";
		$rate_limited   = \WC_Rate_Limiter::retried_too_soon( $user_action );
		if ( $rate_limited ) {
			if ( $return_error ) {
				return new \WP_Error( 'newspack_rate_limit', $error_message );
			} else {
				self::add_wc_notice( $error_message, 'error' );
			}
		}

		\WC_Rate_Limiter::set_rate_limit( $user_action, $rate_limit );
		return $rate_limited;
	}

	/**
	 * Rate limit checkout attempts per user.
	 *
	 * @param  array    $posted_data An array of posted data.
	 * @param  WP_Error $errors Validation error.
	 */
	public static function rate_limit_checkout( $posted_data, $errors ) {
		// Don't rate limit if there are other checkout errors.
		if ( $errors->has_errors() ) {
			return;
		}
		self::rate_limit_by_user( 'checkout', __( 'Please wait a moment before trying to complete this transaction again.', 'newspack-plugin' ) );
	}

	/**
	 * Rate limit new payment methods per user.
	 *
	 * @param bool $is_valid Whether the form is valid.
	 *
	 * @return bool
	 */
	public static function rate_limit_payment_methods( $is_valid ) {
		if ( self::rate_limit_by_user( 'add_payment_method', __( 'Please wait a moment before trying to add a new payment method.', 'newspack-plugin' ) ) ) {
			return false;
		}

		return $is_valid;
	}

	/**
	 * Set newly added Stripe payment method as default and update all active
	 * subscriptions.
	 *
	 * @param int               $token_id Payment token ID.
	 * @param \WC_Payment_Token $token    Payment token object.
	 */
	public static function set_payment_method_as_default( $token_id, $token ) {
		// Bail if not in the payment methods page.
		if ( ! function_exists( 'is_payment_methods_page' ) || ! is_payment_methods_page() ) {
			return;
		}

		// Bail if not a Stripe token.
		if ( 'stripe' !== $token->get_gateway_id() ) {
			return;
		}

		// Set as default payment method for the customer.
		$token->set_default( true );
		$token->save();
		\WC_Payment_Tokens::set_users_default( $token->get_user_id(), $token_id );
	}

	/**
	 * Add a notice to the Stripe gateway when adding a new payment method.
	 */
	public static function add_payment_method_form_notice() {
		// Bail if not in the payment methods page.
		if ( ! function_exists( 'is_payment_methods_page' ) || ! is_payment_methods_page() ) {
			return;
		}

		// Check if user has active subscriptions.
		$has_active_subscriptions = false;
		if ( function_exists( 'wcs_get_users_subscriptions' ) ) {
			$subscriptions = wcs_get_users_subscriptions( get_current_user_id() );
			foreach ( $subscriptions as $subscription ) {
				if ( $subscription->has_status( self::ACTIVE_SUBSCRIPTION_STATUSES ) ) {
					$has_active_subscriptions = true;
					break;
				}
			}
		}
		if ( ! $has_active_subscriptions ) {
			return;
		}
		?>
		<p class="newspack-new-payment-method-notice">
			<?php
			\esc_html_e( 'The card will be automatically saved to your active subscriptions and set as your default payment method.', 'newspack-plugin' );
			?>
		</p>
		<?php
	}

	/**
	 * Does the given user have any subscriptions with an active status?
	 * Can optionally pass an array of product IDs. If given, only subscriptions
	 * that have at least one of the given product IDs will be returned.
	 *
	 * If the subscription was a gift, it will return true only if the given user is the recipient.
	 *
	 * @param int   $user_id User ID.
	 * @param array $product_ids Optional array of product IDs to filter by.
	 * @param bool  $include_payment_recovery Whether to also count on-hold subscriptions in payment recovery (see is_subscription_in_payment_recovery()).
	 *
	 * @return int[] Array of active subscription IDs.
	 */
	public static function get_active_subscriptions_for_user( $user_id, $product_ids = [], $include_payment_recovery = false ) {
		if ( ! function_exists( 'wcs_get_users_subscriptions' ) ) {
			return [];
		}
		// WooCommerce Subscriptions Gifting hides a recipient's gifts while the
		// billing address form is on screen, so the form can't change the
		// purchaser's billing details. What a reader holds doesn't depend on the
		// page, so the lookup steps around that filter and puts it back for the
		// form. Without this, any check on that page, such as the reader data
		// refresh, misses the gifts.
		$gifting_address_filter   = 'WCSG_Recipient_Addresses::get_users_subscriptions';
		$gifting_address_priority = \has_filter( 'wcs_get_users_subscriptions', $gifting_address_filter );
		if ( false !== $gifting_address_priority ) {
			\remove_filter( 'wcs_get_users_subscriptions', $gifting_address_filter, $gifting_address_priority );
		}
		try {
			$user_subscriptions = \wcs_get_users_subscriptions( $user_id );
		} finally {
			if ( false !== $gifting_address_priority ) {
				\add_filter( 'wcs_get_users_subscriptions', $gifting_address_filter, $gifting_address_priority, 2 );
			}
		}
		$subcriptions = array_reduce(
			array_keys( $user_subscriptions ),
			function( $acc, $subscription_id ) use ( $product_ids, $user_id, $include_payment_recovery ) {
				$subscription = \wcs_get_subscription( $subscription_id );
				// wcs_get_subscription() returns false when the subscription post is
				// gone (deleted, or a stale ID left behind on the user).
				if ( ! $subscription ) {
					return $acc;
				}
				$has_required_products = false;
				if (
					$subscription->has_status( self::ACTIVE_SUBSCRIPTION_STATUSES )
					|| ( $include_payment_recovery && self::is_subscription_in_payment_recovery( $subscription ) )
				) {
					if ( ! empty( $product_ids ) ) {
						foreach ( $product_ids as $product_id ) {
							if ( $subscription->has_product( $product_id ) ) {
								$has_required_products = true;
								break;
							}
						}
					} else {
						$has_required_products = true;
					}
				}
				if ( $has_required_products ) {
					if ( ! class_exists( 'WCS_Gifting' ) || ! \WCS_Gifting::is_gifted_subscription( $subscription ) || (int) \WCS_Gifting::get_recipient_user( $subscription ) === (int) $user_id ) {
						$acc[] = $subscription_id;
					}
				}
				return $acc;
			},
			[]
		);

		return $subcriptions;
	}

	/**
	 * Force values for subscription switching options to ON unless the
	 * NEWSPACK_PREVENT_WC_SUBS_ALLOW_SWITCHING_OVERRIDE constant is set.
	 * This affects the following "Allow Switching" options:
	 *
	 * - Between Subscription Variations
	 * - Between Grouped Subscriptions
	 * - Change Name Your Price subscription amount
	 *
	 * @param bool   $can_switch Whether the subscription amount can be switched.
	 * @param string $option_name The name of the option.
	 *
	 * @return string Option value.
	 */
	public static function force_allow_subscription_switching( $can_switch, $option_name ) {
		/**
		 * Prevents Newspack from forcing subscription switching options to ON.
		 * By default, Newspack enables switching between variations, grouped
		 * subscriptions, and Name Your Price amounts.
		 *
		 * @constant NEWSPACK_PREVENT_WC_SUBS_ALLOW_SWITCHING_OVERRIDE
		 * @type     bool
		 * @default  Subscription switching forced ON
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_PREVENT_WC_SUBS_ALLOW_SWITCHING_OVERRIDE', true );
		 */
		if ( defined( 'NEWSPACK_PREVENT_WC_SUBS_ALLOW_SWITCHING_OVERRIDE' ) && NEWSPACK_PREVENT_WC_SUBS_ALLOW_SWITCHING_OVERRIDE ) {
			return $can_switch;
		}

		// Subscriptions' default switching options are combined into a single options row with possible values 'no', 'variable', 'grouped', or 'variable_grouped'.
		if ( 'woocommerce_subscriptions_allow_switching' === $option_name ) {
			return 'variable_grouped';
		}

		// Other options added by the woocommerce_subscriptions_allow_switching_options filter are either 'yes' or 'no'.
		return 'yes';
	}

	/**
	 * Force option for allowing retries for failed payments to ON unless the
	 * NEWSPACK_PREVENT_WC_ALLOW_FAILED_PAYMENT_RETRIES_OVERRIDE constant is set.
	 *
	 * See: https://woo.com/document/subscriptions/failed-payment-retry/
	 *
	 * @param bool $should_retry Whether WooCommerce should automatically retry failed payments.
	 *
	 * @return string Option value.
	 */
	public static function force_allow_failed_payment_retry( $should_retry ) {
		/**
		 * Prevents Newspack from forcing failed payment automatic retries to ON.
		 * By default, Newspack enables automatic retry of failed subscription payments.
		 *
		 * @constant NEWSPACK_PREVENT_WC_ALLOW_FAILED_PAYMENT_RETRIES_OVERRIDE
		 * @type     bool
		 * @default  Failed payment retries forced ON
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_PREVENT_WC_ALLOW_FAILED_PAYMENT_RETRIES_OVERRIDE', true );
		 */
		if ( defined( 'NEWSPACK_PREVENT_WC_ALLOW_FAILED_PAYMENT_RETRIES_OVERRIDE' ) && NEWSPACK_PREVENT_WC_ALLOW_FAILED_PAYMENT_RETRIES_OVERRIDE ) {
			return $should_retry;
		}

		return 'yes';
	}

	/**
	 * The link a receipt email gives for a copy of the receipt: the order's printable
	 * invoice where My Account offers one, else the order's page.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return string URL.
	 */
	public static function get_receipt_url( $order ) {
		return self::has_invoice() ? My_Account_Invoices::get_invoice_url( $order ) : $order->get_view_order_url();
	}

	/**
	 * Whether My Account offers printable invoices, which receipt emails link to.
	 *
	 * @return bool
	 */
	private static function has_invoice(): bool {
		return Reader_Activation::is_enabled() && My_Account_Invoices::is_available();
	}

	/**
	 * The text of a receipt email's link to the invoice. Emails saved before the link
	 * pointed to the invoice still read "…a copy of this receipt at %s", so they keep
	 * "My Account", which reads correctly there.
	 *
	 * @param string $email_type Email type.
	 *
	 * @return string
	 */
	private static function get_receipt_link_text( $email_type ) {
		if ( self::has_invoice() && Emails::supports_emails() ) {
			$email_config = Emails::get_email_config_by_type( $email_type );
			$sentence     = sprintf(
				/* Translators: 1: site admin email address. 2: a link reading "your invoice", or "My Account" on sites without invoices. */
				__( 'If you have any questions, you can reach us at %1$s. You can download a copy of this receipt from %2$s.', 'newspack-plugin' ),
				'*CONTACT_EMAIL*',
				'*RECEIPT_URL*'
			);
			if ( ! empty( $email_config['html_payload'] ) && str_contains( $email_config['html_payload'], $sentence ) ) {
				/* Translators: link text completing "You can download a copy of this receipt from %s." */
				return __( 'your invoice', 'newspack-plugin' );
			}
		}
		return __( 'My Account', 'newspack-plugin' );
	}

	/**
	 * Get a human-readable payment method label for an order.
	 *
	 * Prefers the card brand and last four digits from a saved payment token —
	 * read from the order's own tokens (as WooPayments attaches them), or
	 * recovered from the customer's saved tokens via the gateway reference the
	 * Stripe gateway stores in order meta. Falls back to the payment gateway's
	 * customer-facing title (e.g. "Credit / Debit Card"), since the card details
	 * of a plain one-time payment are not stored locally at all.
	 *
	 * @param \WC_Order $order          The order.
	 * @param bool      $prefer_current Whether to name the card the order charges now
	 *                                  first: the saved card matching the gateway
	 *                                  reference, then the newest attached token.
	 *                                  Stripe only rewrites attached tokens when a new
	 *                                  card is saved, so after switching back to an
	 *                                  older card the first token can be a replaced one.
	 *
	 * @return string Payment method label.
	 */
	public static function get_payment_method_label( $order, $prefer_current = false ) {
		if ( class_exists( 'WC_Payment_Tokens' ) && $prefer_current ) {
			$label = self::get_gateway_reference_label( $order );
			if ( $label ) {
				return $label;
			}
			$token_ids = $order->get_payment_tokens();
			$label     = empty( $token_ids ) ? false : self::get_card_token_label( \WC_Payment_Tokens::get( end( $token_ids ) ) );
			if ( $label ) {
				return $label;
			}
		}
		if ( class_exists( 'WC_Payment_Tokens' ) ) {
			// First attempt: tokens attached to the order itself, as WooPayments does.
			foreach ( $order->get_payment_tokens() as $token_id ) {
				$label = self::get_card_token_label( \WC_Payment_Tokens::get( $token_id ) );
				if ( $label ) {
					return $label;
				}
			}
			/**
			 * Second attempt: gateways like Stripe save cards against the customer,
			 * not the order — the order carries only the gateway's payment method
			 * reference in meta. Match that reference to the customer's saved
			 * tokens to recover the card.
			 */
			$label = self::get_gateway_reference_label( $order );
			if ( $label ) {
				return $label;
			}
		}
		$title = $order->get_payment_method_title();
		if ( ! empty( $title ) ) {
			return \wp_strip_all_tags( $title );
		}
		return __( 'Card', 'newspack-plugin' );
	}

	/**
	 * Label the customer's saved card that matches the gateway payment method
	 * reference in the order's meta.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return string|false The label, or false when no saved card matches.
	 */
	private static function get_gateway_reference_label( $order ) {
		$source_id   = $order->get_meta( '_stripe_source_id' );
		$customer_id = $order->get_customer_id();
		if ( ! $source_id || ! $customer_id ) {
			return false;
		}
		foreach ( \WC_Payment_Tokens::get_customer_tokens( $customer_id, $order->get_payment_method() ) as $customer_token ) {
			if ( $customer_token->get_token() !== $source_id ) {
				continue;
			}
			$label = self::get_card_token_label( $customer_token );
			if ( $label ) {
				return $label;
			}
		}
		return false;
	}

	/**
	 * Build a "<Brand> ending in <last4>" label from a saved credit card token.
	 *
	 * @param \WC_Payment_Token|null $token The token, or null.
	 *
	 * @return string|false The label, or false when the token isn't a credit
	 *                      card or is missing its brand or last four digits —
	 *                      some gateways store tokens without either, and a
	 *                      partial label would be worse than the gateway title.
	 */
	private static function get_card_token_label( $token ) {
		if ( ! $token || ! is_a( $token, 'WC_Payment_Token_CC' ) ) {
			return false;
		}
		$last4 = $token->get_last4();
		$type  = $token->get_card_type();
		if ( ! $last4 || ! $type ) {
			return false;
		}
		$brand = function_exists( 'wc_get_credit_card_type_label' ) ? \wc_get_credit_card_type_label( $type ) : ucwords( str_replace( [ '-', '_' ], ' ', (string) $type ) );
		// The label lands in the email HTML unescaped, and the brand passes
		// through a public filter — strip HTML tags, the same treatment the
		// *AMOUNT* placeholder gets. Placeholder literals are a separate,
		// negligible concern handled by substitution order, not by this strip.
		return \wp_strip_all_tags(
			sprintf(
				/* translators: 1: card brand, e.g. "Visa". 2: the card's last four digits. */
				__( '%1$s ending in %2$s', 'newspack-plugin' ),
				$brand,
				$last4
			)
		);
	}

	/**
	 * Which customizable reader-revenue email, if any, applies to an order.
	 *
	 * Both emails describe the same moment — a completed purchase — and differ
	 * only in whether the reader also gained an account on the way through
	 * checkout. Neither is scoped to donations: a membership or subscription
	 * purchase is exactly the transaction the Welcome email's own editor notice
	 * describes, and the Receipt template's copy ("a receipt for your recent
	 * transaction") reads correctly for any product.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return string|false One of Reader_Revenue_Emails::EMAIL_TYPES, or false.
	 */
	private static function get_customizable_email_type_for_order( $order ) {
		if ( empty( $order ) || ! is_a( $order, 'WC_Order' ) ) {
			return false;
		}

		// Both templates describe the order's first line item, so an order with
		// no items has nothing to describe.
		if ( empty( $order->get_items() ) ) {
			return false;
		}

		// A reader who registered during checkout gets the welcome, which carries
		// the receipt details too. With it switched off, they still get a receipt.
		if ( $order->get_meta( '_newspack_checkout_registration_meta' ) && Emails::can_send_email( Reader_Revenue_Emails::EMAIL_TYPES['WELCOME'] ) ) {
			return Reader_Revenue_Emails::EMAIL_TYPES['WELCOME'];
		}

		if ( Emails::can_send_email( Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'] ) ) {
			return Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'];
		}

		return false;
	}

	/**
	 * Stand WooCommerce's Completed Order email down when Newspack sends its own.
	 *
	 * Scoped deliberately to `customer_completed_order` — the reader's copy, and
	 * the only one a Newspack email replaces. The store owner's notifications
	 * (`new_order` and friends) serve a different audience and are left alone,
	 * as is the gift recipient's `recipient_completed_order`.
	 *
	 * Only ever suppresses: an email another filter has already disabled stays
	 * disabled, and one Newspack has not replaced is left enabled.
	 *
	 * The decision reads the sent marker rather than recomputing whether an
	 * email applies, so that a Newspack send which fails — a mailer error, a
	 * filtered-out recipient — does not wave WooCommerce off and leave the
	 * reader with no receipt at all. This depends on the Newspack send running
	 * first, which its priority 5 registration guarantees.
	 *
	 * @param bool           $enabled Whether the email is enabled.
	 * @param \WC_Order|null $object  The order the email is being sent for, if any.
	 *
	 * @return bool
	 */
	public static function disable_duplicate_wc_completed_order_email( $enabled, $object = null ) {
		// WooCommerce also evaluates this filter with no order in hand — on the
		// email settings screen, for one — where the publisher's own setting is
		// the only honest answer.
		if ( ! $enabled || ! is_a( $object, 'WC_Order' ) ) {
			return $enabled;
		}

		// Read the marker from the data store rather than from the order handed
		// in. WooCommerce carries one instance from the status transition all
		// the way into the email trigger, and that instance was hydrated before
		// the Newspack send wrote its marker on an instance of its own — its
		// in-memory meta is stale, and trusting it lets the duplicate through.
		$order = \wc_get_order( $object->get_id() );
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return $enabled;
		}

		$already_sent = $order->get_meta( '_newspack_welcome_email_sent', true )
			|| $order->get_meta( '_newspack_receipt_email_sent', true );
		return ! $already_sent;
	}

	/**
	 * The billing frequency an order line item bills at, as reader-facing text.
	 *
	 * Read from the product's own subscription period rather than a map of the
	 * Newspack donation product IDs, so a yearly membership is described as
	 * yearly instead of falling through to the one-time default.
	 *
	 * @param \WC_Order_Item_Product $item The order line item.
	 *
	 * @return string
	 */
	private static function get_item_billing_frequency( $item ) {
		$one_time = __( 'One-time', 'newspack-plugin' );

		if ( ! class_exists( 'WC_Subscriptions_Product' ) ) {
			return $one_time;
		}

		$product = $item->get_product();
		if ( ! $product || ! \WC_Subscriptions_Product::is_subscription( $product ) ) {
			return $one_time;
		}

		// Periods WooCommerce Subscriptions supports. An interval greater than
		// one ("every 3 months") has no single-word label, so it keeps the
		// period's own — the placeholder is documented as one-time, monthly or
		// annual, and a longer phrase would not substitute cleanly into copy
		// written around those.
		$labels = [
			'day'   => __( 'Daily', 'newspack-plugin' ),
			'week'  => __( 'Weekly', 'newspack-plugin' ),
			'month' => __( 'Monthly', 'newspack-plugin' ),
			'year'  => __( 'Yearly', 'newspack-plugin' ),
		];

		return $labels[ \WC_Subscriptions_Product::get_period( $product ) ] ?? $one_time;
	}

	/**
	 * Send the customizable receipt or welcome email instead of WooCommerce's default receipt.
	 *
	 * @param int $order_id The order ID.
	 *
	 * @return bool True if the email was sent.
	 */
	public static function send_customizable_receipt_email( $order_id ) {
		$order = \wc_get_order( $order_id );

		$email_type = self::get_customizable_email_type_for_order( $order );
		if ( ! $email_type ) {
			return false;
		}

		$email_sent_meta = Reader_Revenue_Emails::EMAIL_TYPES['WELCOME'] === $email_type
			? '_newspack_welcome_email_sent'
			: '_newspack_receipt_email_sent';

		if ( $order->get_meta( $email_sent_meta, true ) ) {
			return false;
		}

		$items = $order->get_items();
		$item  = array_shift( $items );

		// Replace content placeholders.
		$placeholders = [
			[
				'template' => '*BILLING_NAME*',
				'value'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			],
			[
				'template' => '*BILLING_FIRST_NAME*',
				'value'    => $order->get_billing_first_name(),
			],
			[
				'template' => '*BILLING_LAST_NAME*',
				'value'    => $order->get_billing_last_name(),
			],
			[
				'template' => '*BILLING_FREQUENCY*',
				'value'    => self::get_item_billing_frequency( $item ),
			],
			[
				'template' => '*PRODUCT_NAME*',
				'value'    => $item->get_name(),
			],
			[
				'template' => '*AMOUNT*',
				'value'    => \wp_strip_all_tags( $order->get_formatted_order_total() ),
			],
			[
				'template' => '*DATE*',
				'value'    => \wc_format_datetime( $order->get_date_created() ),
			],
			[
				'template' => '*PAYMENT_METHOD*',
				'value'    => self::get_payment_method_label( $order ),
			],
			[
				'template' => '*RECEIPT_URL*',
				'value'    => sprintf( '<a href="%s">%s</a>', esc_url( self::get_receipt_url( $order ) ), self::get_receipt_link_text( $email_type ) ),
			],
			[
				'template' => '*ACCOUNT_URL*',
				'value'    => function_exists( '\wc_get_account_endpoint_url' ) ? \wc_get_account_endpoint_url( 'dashboard' ) : get_bloginfo( 'wpurl' ),
			],
		];

		$sent = Emails::send_email(
			$email_type,
			$order->get_billing_email(),
			$placeholders
		);
		if ( $sent ) {
			$order->add_meta_data( $email_sent_meta, true, true );
			// Persist the marker: this hook fires after the status transition has
			// already saved the order, on a freshly hydrated instance, so without
			// an explicit save the already-sent guard never holds across requests.
			$order->save();
			return true;
		}
		return false;
	}

	/**
	 * Stop WooCommerce Subscriptions' Customer Cancelled Subscription email for
	 * a subscription the customizable cancellation email has already covered.
	 *
	 * WooCommerce Subscriptions 9.4 added this email for the reader, off by
	 * default. A site that turns it on would otherwise send the reader two
	 * emails per cancellation. Only the status change the Newspack email went
	 * out for is covered, so a failed Newspack send leaves the reader with
	 * WooCommerce's email instead of none, and WooCommerce's later notice that
	 * a pending cancellation ended early still reaches them. The store owner's
	 * Cancelled Subscription email is a different email and is left alone.
	 *
	 * @param bool                  $enabled Whether the email is enabled.
	 * @param \WC_Subscription|null $object  The subscription the email is being sent for, if any.
	 *
	 * @return bool
	 */
	public static function disable_duplicate_wcs_cancelled_subscription_email( $enabled, $object = null ) {
		if ( ! $enabled || ! is_a( $object, 'WC_Subscription' ) ) {
			return $enabled;
		}

		return ! in_array( $object->get_id(), self::$cancellation_emails_sent, true );
	}

	/**
	 * Limit disable_duplicate_wcs_cancelled_subscription_email() to the status
	 * change the Newspack email went out for, once WooCommerce Subscriptions'
	 * own email has decided.
	 *
	 * @param \WC_Subscription $subscription The subscription whose status changed.
	 */
	public static function forget_cancellation_email_sent( $subscription ) {
		if ( is_a( $subscription, 'WC_Subscription' ) ) {
			self::$cancellation_emails_sent = array_values( array_diff( self::$cancellation_emails_sent, [ $subscription->get_id() ] ) );
		}
	}

	/**
	 * Let a reactivated subscription's next cancellation send the email again,
	 * as WooCommerce Subscriptions does for its own sent flag.
	 *
	 * @param \WC_Subscription $subscription The reactivated subscription.
	 */
	public static function clear_cancellation_email_sent_marker( $subscription ) {
		if ( ! is_a( $subscription, 'WC_Subscription' ) ) {
			return;
		}
		$subscription->delete_meta_data( self::CANCELLATION_EMAIL_SENT_META );
		$subscription->save_meta_data();
	}

	/**
	 * Note a subscription that WooCommerce Subscriptions is about to cancel
	 * while erasing the reader's personal data, so that the cancellation sends
	 * the reader no email.
	 *
	 * @param \WC_Subscription $subscription The subscription being erased.
	 */
	public static function flag_subscription_being_erased( $subscription ) {
		if ( is_a( $subscription, 'WC_Subscription' ) ) {
			self::$subscriptions_being_erased[] = $subscription->get_id();
		}
	}

	/**
	 * Send the customizable cancellation email in addition to WooCommerce Subscription's default.
	 * We still want to allow WCS to send its cancellation email since this targets the store admin.
	 * WooCommerce Subscriptions 9.4's email for the reader is stopped by
	 * disable_duplicate_wcs_cancelled_subscription_email().
	 *
	 * @param WC_Subscription $subscription  The order object for the cancellation email.
	 *
	 * @return bool True if the email was sent.
	 */
	public static function send_customizable_cancellation_email( $subscription ) {
		// If we don't have a valid subscription, or the customizable email isn't enabled, bail.
		if (
			! is_a( $subscription, 'WC_Subscription' )
			|| ! Emails::can_send_email( Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'] )
			|| ! $subscription->has_status( [ 'pending-cancel', 'cancelled' ] )
		) {
			return false;
		}

		// The subscription is being cancelled to erase the reader's personal data.
		$erased = array_search( $subscription->get_id(), self::$subscriptions_being_erased, true );
		if ( false !== $erased ) {
			unset( self::$subscriptions_being_erased[ $erased ] );
			return false;
		}

		if ( $subscription->get_meta( self::CANCELLATION_EMAIL_SENT_META, true ) ) {
			return false;
		}

		$items = $subscription->get_items();

		if ( ! empty( $items ) ) {
			$item         = array_shift( $items );
			$is_donation  = Donations::is_donation_product( $item->get_product_id() );
			// Replace content placeholders.
			$placeholders = [
				[
					'template' => '*BILLING_NAME*',
					'value'    => trim( $subscription->get_billing_first_name() . ' ' . $subscription->get_billing_last_name() ),
				],
				[
					'template' => '*BILLING_FIRST_NAME*',
					'value'    => $subscription->get_billing_first_name(),
				],
				[
					'template' => '*BILLING_LAST_NAME*',
					'value'    => $subscription->get_billing_last_name(),
				],
				[
					'template' => '*BILLING_FREQUENCY*',
					'value'    => self::get_item_billing_frequency( $item ),
				],
				[
					'template' => '*PRODUCT_NAME*',
					'value'    => $item->get_name(),
				],
				[
					'template' => '*END_DATE*',
					'value'    => wcs_format_datetime( wcs_get_datetime_from( $subscription->get_date( 'end' ) ) ),
				],
				[
					'template' => '*BUTTON_TEXT*',
					'value'    => $is_donation ? __( 'Restart Donation', 'newspack-plugin' ) : __( 'Restart Subscription', 'newspack-plugin' ),
				],
				[
					'template' => '*CANCELLATION_DATE*',
					'value'    => wcs_format_datetime( wcs_get_datetime_from( $subscription->get_date( 'cancelled' ) ) ),
				],
				[
					'template' => '*CANCELLATION_TITLE*',
					'value'    => $is_donation ? __( 'Donation Canceled', 'newspack-plugin' ) : __( 'Subscription Canceled', 'newspack-plugin' ),
				],
				[
					'template' => '*CANCELLATION_TYPE*',
					'value'    => $is_donation ? __( 'recurring donation', 'newspack-plugin' ) : __( 'subscription', 'newspack-plugin' ),
				],
				[
					'template' => '*SUBSCRIPTION_URL*',
					'value'    => $subscription->get_view_order_url(),
				],
			];

			$sent = Emails::send_email(
				Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'],
				$subscription->get_billing_email(),
				$placeholders
			);
			if ( $sent ) {
				$subscription->add_meta_data( self::CANCELLATION_EMAIL_SENT_META, true, true );
				// Persist the marker: the status change has already saved the
				// subscription by the time this hook fires.
				$subscription->save_meta_data();
				self::$cancellation_emails_sent[] = $subscription->get_id();
				return true;
			}
		}
		return false;
	}

	/**
	 * If the reader completes an order, check if they have a generic display name.
	 * If they do and they also have a billing first and/or last name, we can upgrade
	 * the display name to match their provided billing name.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order Completed order.
	 */
	public static function maybe_update_reader_display_name( $order_id, $order ) {
		$customer_id = $order->get_customer_id();
		if ( ! Reader_Activation::reader_has_generic_display_name( $customer_id ) ) {
			return;
		}

		// If they have a generated display name, construct it from billing name.
		$first_name = $order->get_billing_first_name();
		$last_name  = $order->get_billing_last_name();
		if ( ! empty( $first_name ) || ! empty( $last_name ) ) {
			$display_name = trim( "$first_name $last_name" );
			\wp_update_user(
				[
					'ID'           => $customer_id,
					'display_name' => $display_name,
				]
			);
		}
	}

	/**
	 * The same for the giver of a gift that ships, whose order is only completed once it's sent.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order Paid order.
	 */
	public static function maybe_update_giver_display_name( $order_id, $order ) {
		if ( Gift_Subscriptions::is_shipped_gift_order( $order ) ) {
			self::maybe_update_reader_display_name( $order_id, $order );
		}
	}

	/**
	 * Get an array of product IDs associated with the given order ID.
	 *
	 * @param int     $order_id Order ID.
	 * @param boolean $include_donations If true, include donation products, otherwise omit them.
	 * @return array Array of product IDs associated with this order.
	 */
	public static function get_products_for_order( $order_id, $include_donations = false ) {
		$product_ids = [];
		if ( ! function_exists( 'wc_get_order' ) ) {
			return $product_ids;
		}

		$order       = \wc_get_order( $order_id );
		$order_items = $order->get_items();

		foreach ( $order_items as $item ) {
			$product_id = $item->get_product_id();
			if ( $include_donations || ! Donations::is_donation_product( $product_id ) ) {
				$product_ids[] = $product_id;
			}
		}

		return $product_ids;
	}

	/**
	 * Add a WC notice.
	 *
	 * @param string $message Message to display.
	 * @param string $type Type of notice.
	 */
	public static function add_wc_notice( $message, $type ) {
		if ( ! function_exists( '\wc_add_notice' ) || ! function_exists( 'WC' ) ) {
			return;
		}
		if ( ! WC()->session ) {
			return;
		}
		\wc_add_notice( $message, $type );
	}

	/**
	 * Should override the template for the given page?
	 */
	private static function should_override_template() {
		/**
		 * Disables Newspack's WooCommerce template overrides for checkout,
		 * cart, and my-account pages. Set to true to use default WC templates.
		 *
		 * @constant NEWSPACK_DISABLE_WC_TEMPLATE_OVERRIDE
		 * @type     bool
		 * @default  WooCommerce template overrides enabled
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_DISABLE_WC_TEMPLATE_OVERRIDE', true );
		 */
		if ( defined( 'NEWSPACK_DISABLE_WC_TEMPLATE_OVERRIDE' ) && NEWSPACK_DISABLE_WC_TEMPLATE_OVERRIDE ) {
			return false;
		}
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}
		if ( wp_is_block_theme() ) {
			return false;
		}
		return is_checkout() || is_cart() || is_account_page();
	}

	/**
	 * Override page templates for WC pages.
	 *
	 * @param string $template Template path.
	 */
	public static function page_template( $template ) {
		if ( self::should_override_template() ) {
			return get_theme_file_path( '/single-wide.php' );
		}
		return $template;
	}

	/**
	 * Override post meta for WC pages.
	 *
	 * @param mixed  $value    Meta value to return.
	 * @param int    $id       Post ID.
	 * @param string $meta_key Meta key.
	 */
	public static function get_post_metadata( $value, $id, $meta_key ) {
		if (
			'_wp_page_template' === $meta_key &&
			self::should_override_template() &&
			'page' === get_post_type( $id )
		) {
			return 'single-wide';
		}
		return $value;
	}

	/**
	 * Fix woocommerce-memberships-for-teams when on /order-pay page. This page is available
	 * from edit order screen -> "Customer payment page" link when the order is pending payment.
	 * It allows the customer to pay for the order.
	 * If woocommerce-memberships-for-teams is used, a cart validation error prevents the customer from
	 * paying for the order because the team name is not set. This filter sets the team name from the order item.
	 *
	 * @param array $fields associative array of user input fields.
	 */
	public static function wc_memberships_for_teams_product_team_user_input_fields( $fields ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $fields['team_name'] ) || ! empty( $_REQUEST['team_name'] ) ) {
			return $fields;
		}
		global $wp;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['resubscribe'] ) && 'my-account' === $wp->query_vars['pagename'] ) {
			$order_id_to_fix = sanitize_text_field( $_GET['resubscribe'] );
		} elseif ( isset( $wp->query_vars['order-pay'] ) ) {
			$order_id_to_fix = sanitize_text_field( $wp->query_vars['order-pay'] );
		} elseif ( isset( $_REQUEST['subscription_renewal_early'] ) ) {
			$order_id_to_fix = sanitize_text_field( $_REQUEST['subscription_renewal_early'] );
		} else {
			return $fields;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$team_name = self::get_membership_team_name_from_order_id( $order_id_to_fix );
		if ( ! empty( $team_name ) ) {
			$_REQUEST['team_name'] = $team_name;
		}

		return $fields;
	}

	/**
	 * Get the membership team name associated with an order ID (if any).
	 *
	 * Attempts to find the team name by checking the order items for team
	 * membership information. If no team is found in the order items, it falls
	 * back to retrieving the team name from the user associated with the order.
	 *
	 * @param int $order_id The ID of the order to retrieve the team name from.
	 *
	 * @return string The membership team name if found, or an empty string if
	 *                  not found or if required functions are not available.
	 */
	public static function get_membership_team_name_from_order_id( $order_id ): string {
		if ( empty( $order_id ) || ! function_exists( '\wc_get_order' ) || ! function_exists( '\wc_memberships_for_teams_get_team_for_order_item' ) ) {
			return '';
		}

		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return '';
		}

		foreach ( $order->get_items() as $item ) {
			try {
				$team = \wc_memberships_for_teams_get_team_for_order_item( $item );
				if ( $team ) {
					return $team->get_name();
				}
			} catch ( \Exception $e ) {
				Logger::log( 'Exception thrown when trying to get team name from order: ' . $e->getMessage() );
			}
		}

		$user = $order->get_user();
		if ( $user ) {
			return self::get_membership_team_name_from_user( $user->ID );
		}

		return '';
	}

	/**
	 * Retrieves the membership team name for a given user.
	 *
	 * This function attempts to find an appropriate team name for a user based on their
	 * billing information or display name. It first checks for a billing company name,
	 * then falls back to billing first and last name, and finally uses the user's display name.
	 *
	 * @param int $user_id The ID of the user for whom to retrieve the team name.
	 *
	 * @return string The determined team name. Returns an empty string if the user is not found.
	 */
	public static function get_membership_team_name_from_user( $user_id ): string {
		$team_user = get_user_by( 'ID', $user_id );
		if ( ! $team_user ) {
			return '';
		}

		$company = get_user_meta( $user_id, 'billing_company', true );
		if ( ! empty( $company ) ) {
			return $company;
		}

		$billing_first_name = get_user_meta( $user_id, 'billing_first_name', true );
		$billing_last_name  = get_user_meta( $user_id, 'billing_last_name', true );
		if ( ! empty( $billing_first_name ) || ! empty( $billing_last_name ) ) {
			$team_name = trim( $billing_first_name . ' ' . $billing_last_name );
		} else {
			$team_name = $team_user->display_name;
		}

		// Translators: %s is the user's billing first and last name – or company name.
		return sprintf( __( "%s's Team", 'newspack-plugin' ), $team_name );
	}


	/**
	 * Filter callback for the team name in WooCommerce forms.
	 *
	 * This is only relevant for the "team_name" field. It will try to figure out if we need to
	 * fix the team name – and if we do, then get it from the order if it's available.
	 *
	 * @param array  $args  The original arguments for the form field.
	 * @param string $key   The key of the form field.
	 * @param mixed  $value The value of the form field.
	 *
	 * @return array The arguments for the form field.
	 */
	public static function wc_memberships_for_teams_filter_team_name_in_form( $args, $key, $value ) {
		if ( 'team_name' !== $key || ! empty( $args['default'] ) || ! empty( $value ) || is_admin() ) {
			return $args;
		}
		global $wp;
		// Try to figure out if we need to fix the team name – and if we do, then grab the order ID
		// from the relevant param.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $wp->query_vars['order-pay'] ) ) {
			$order_id_to_fix = sanitize_text_field( $wp->query_vars['order-pay'] );
		} elseif ( ! empty( $_GET['switch-subscription'] ) && $wp->query_vars['product'] ) {
			$order_id_to_fix = sanitize_text_field( $_GET['switch-subscription'] );
		} else {
			return $args;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$team_name = self::get_membership_team_name_from_order_id( $order_id_to_fix );
		if ( ! empty( $team_name ) ) {
			$args['default'] = $team_name;
		}

		return $args;
	}
}

WooCommerce_Connection::init();
