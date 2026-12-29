<?php
/**
 * Gift subscriptions: a plan for one billing period, or the gift length the
 * publisher sets on it, paid once by the giver, that starts when the recipient
 * opens it and never renews.
 *
 * Built on the gifting that WooCommerce Subscriptions bundles, which records
 * the recipient on the subscription. A gift stays `pending`, with its parent
 * order paid, until the recipient opens it. Opening it sets its start to now and
 * its end one billing period later, with no next payment, so WooCommerce
 * Subscriptions expires it at the end and never creates a renewal.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Gift subscriptions.
 */
final class Gift_Subscriptions {
	const ENABLE_OPTION         = 'newspack_gift_subscriptions_enabled';
	const META_GIFT             = '_newspack_gift';
	const META_RECIPIENT_NAME   = '_newspack_gift_recipient_name';
	const META_RECIPIENT_FIRST  = '_newspack_gift_recipient_first_name';
	const META_RECIPIENT_LAST   = '_newspack_gift_recipient_last_name';
	const META_RECIPIENT_EMAIL  = '_newspack_gift_recipient_email';
	const META_NOTE             = '_newspack_gift_note';
	const META_PAID             = '_newspack_gift_paid';
	const META_OPENED           = '_newspack_gift_opened';
	const META_KEY              = '_newspack_gift_key';
	const META_EMAIL_SENT       = '_newspack_gift_email_sent';
	const META_CREATED_ACCOUNT  = '_newspack_gift_created_account';
	const META_RESENDS          = '_newspack_gift_resends';
	const META_BUYER_DELETED    = '_newspack_gift_buyer_deleted';
	const USER_META_SIGNED_IN   = '_newspack_gift_account_signed_in';
	const CART_ITEM_KEY         = 'newspack_gift';
	const CART_ITEM_CHECKBOX    = 'newspack_gift_from_checkbox';
	const FIELD_FIRST_NAME      = 'newspack_gift_recipient_first_name';
	const FIELD_LAST_NAME       = 'newspack_gift_recipient_last_name';
	const FIELD_NOTE            = 'newspack_gift_note';
	const NOTE_MAX_LENGTH       = 500;
	const NOTE_PARAGRAPH_CLASS  = 'newspack-gift-note';
	const GROUP_PARAGRAPH_CLASS = 'newspack-gift-group-line';
	const RESEND_INTERVAL       = 5 * MINUTE_IN_SECONDS;
	const RESEND_LIMIT          = 5;
	const EMAIL_RECEIVED        = 'gift-subscription-received';
	const EMAIL_OPENED          = 'gift-subscription-opened';
	const EMAIL_ENDING          = 'gift-subscription-ending';
	const ENDING_ACTION         = 'newspack_gift_subscription_ending';
	const ACTION_GROUP          = 'newspack';
	const ENDING_EMAIL_DAYS     = 7;
	const ENDING_RETRY_DELAY    = 6 * HOUR_IN_SECONDS;
	const META_ENDING_SENT      = '_newspack_gift_ending_sent';
	const OPEN_ACTION           = 'newspack_gift_open';
	const LINK_GIFT_ARG         = 'newspack_gift_id';
	const LINK_KEY_ARG          = 'newspack_gift_key';
	const START_QUERY_ARG       = 'newspack_gift_start';
	const LINK_COOKIE           = 'newspack_gift_link';
	const SESSION_RECIPIENT     = 'newspack_gift_recipient';
	const LINK_COOKIE_TTL       = HOUR_IN_SECONDS;
	const FORM_ACTION_FIELD     = 'newspack_gift_action';
	const NOTICE_QUERY_ARG      = 'newspack_gift_notice';
	const REGISTRATION_METHOD   = 'gift-subscription';
	const SETTING               = 'gift_subscriptions';
	const DESCRIPTION_SETTING   = 'gift_subscriptions_description';
	const DESCRIPTION_OPTION    = 'newspack_reader_activation_gift_subscriptions_description';
	const OFFER_SETTING         = 'gift_subscriptions_offer_coupon';
	const OFFER_OPTION          = 'newspack_reader_activation_gift_subscriptions_offer_coupon';
	const OFFER_PARAGRAPH_CLASS = 'newspack-gift-offer';
	const OFFER_COUPON_LIMIT    = 200;
	const OFFER_PERCENT_TYPES   = [ 'percent', 'recurring_percent' ];
	const OFFER_FIXED_TYPES     = [ 'fixed_cart', 'fixed_product', 'recurring_fee' ];
	const OFFER_RECURRING_TYPES = [ 'recurring_percent', 'recurring_fee' ];
	const OFFER_PAYMENTS_META   = '_wcs_number_payments';
	const OFFER_DAYS            = 14;
	const EXTENSION_ERASER      = 'woocommerce-gifted-subscriptions-data';
	const CUSTOMER_ERASER       = 'woocommerce-subscriptions-data';
	const EXTENSION_EXPORTERS   = [ 'woocommerce-gifted-subscriptions-data', 'woocommerce-gifted-order-data' ];
	const META_TERMS            = '_newspack_gift_terms';
	const PRODUCT_PRICE         = '_newspack_gift_price';
	const PRODUCT_LENGTH        = '_newspack_gift_length';
	const PRODUCT_LENGTH_PERIOD = '_newspack_gift_length_period';
	const PRODUCT_EMAIL_MESSAGE = '_newspack_gift_email_message';
	const PRODUCT_GIFT_ONLY     = '_newspack_gift_only';
	const PRODUCT_KEPT_VISIBILITY = '_newspack_gift_only_kept_visibility';
	const LENGTH_MAX            = 24;
	const EMAIL_MESSAGE_MAX     = 1000;
	const LENGTH_PERIODS        = [ 'day', 'week', 'month', 'year' ];
	const FIELD_DELIVERY        = 'newspack_gift_delivery';
	const FIELD_SEND_DATE       = 'newspack_gift_send_date';
	const META_DELIVERY         = '_newspack_gift_delivery';
	const META_SEND_AT          = '_newspack_gift_send_at';
	const DELIVERY_EMAIL        = 'email';
	const DELIVERY_SCHEDULED    = 'scheduled';
	const DELIVERY_SELF         = 'self';
	const DELIVERY_CHOICES      = [
		'now'  => self::DELIVERY_EMAIL,
		'date' => self::DELIVERY_SCHEDULED,
		'self' => self::DELIVERY_SELF,
	];
	const SEND_TIME             = '08:00';
	const SHIPPING_FIELDS       = [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ];
	const META_DELIVERED        = '_newspack_gift_delivered';
	const META_LINK_KEY         = '_newspack_gift_link_key';

	/**
	 * The delivery address the giver typed, kept until the recipient starts the gift.
	 */
	const META_SHIPPING         = '_newspack_gift_shipping';
	const USER_META_UNANNOUNCED = '_newspack_gift_registration_pending';
	const EMAIL_REMINDER        = 'gift-subscription-reminder';
	const SEND_ACTION           = 'newspack_gift_subscription_send';
	const SEND_RETRY_DELAY      = HOUR_IN_SECONDS;
	const SEND_RETRY_LIMIT      = 3;
	const REMINDER_ACTION       = 'newspack_gift_subscription_reminder';
	const REMINDER_DAYS         = [ 7, 30 ];
	const KEY_LIMIT             = 3;
	const MESSAGE_CLASS         = 'newspack-gift-message';
	const META_CANCELLED        = '_newspack_gift_cancelled';
	const META_CHANGED          = '_newspack_gift_changed';
	const ORDER_META_REFUND     = '_newspack_gift_refund_needed';
	const ORDER_META_REPORTED   = '_newspack_gift_purchase_reported';
	const REFUND_QUERY_ARG      = 'newspack_gift_refund_needed';
	const FIELD_NEW_EMAIL       = 'newspack_gift_new_email';
	const GIVER_ACTIONS         = [ 'resend', 'send-now', 'change-recipient', 'cancel' ];
	const UNPAID_ACTION         = 'newspack_gift_subscription_unpaid_check';
	const UNPAID_DAYS           = 7;
	const META_UNPAID_CANCELLED = '_newspack_gift_unpaid_cancelled';
	const GIVER_DAILY_LIMIT     = 5;
	const FREE_DAILY_LIMIT      = 2;
	const UNOPENED_LIMIT        = 3;
	const IP_TRANSIENT_PREFIX   = 'newspack_gift_ip_';

	/**
	 * Whether the "Start gift" form is signing the recipient in on this request.
	 *
	 * @var bool
	 */
	private static $signing_in_from_link = false;

	/**
	 * Gifts looked up this request, by reader and direction.
	 *
	 * @var array<string, \WC_Subscription[]>
	 */
	private static array $gifts_cache = [];

	/**
	 * The user being deleted while their bought gifts are held back.
	 *
	 * @var int
	 */
	private static int $deleting_buyer = 0;

	/**
	 * The gifting extension's own eraser for subscriptions someone received.
	 *
	 * @var callable|null
	 */
	private static $extension_gift_eraser = null;

	/**
	 * WooCommerce Subscriptions' own eraser for the subscriptions a person bought.
	 *
	 * @var callable|null
	 */
	private static $customer_eraser = null;

	/**
	 * Whether the REST request being served places an order through the Store API.
	 *
	 * @var bool
	 */
	private static bool $placing_store_api_order = false;

	/**
	 * Whether the order the Store API is placing ships a gift to its recipient, so its
	 * delivery address isn't the giver's.
	 *
	 * @var bool
	 */
	private static bool $placing_shipped_gift = false;

	/**
	 * Gift length and period each product or variation stored before the request saving it.
	 *
	 * @var array<int, array{0: mixed, 1: mixed}>
	 */
	private static array $saved_gift_lengths = [];

	/**
	 * Transient that counts the gifts bought from the signed-out giver's IP address on this
	 * request, once the gift limits have been checked for them.
	 *
	 * @var string
	 */
	private static string $guest_ip_transient = '';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		\add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_configs' ] );
		\add_filter( 'newspack_reader_activation_settings_config', [ __CLASS__, 'add_setting_config' ] );
		\add_filter( 'newspack_reader_activation_setting', [ __CLASS__, 'filter_setting_value' ], 10, 2 );
		\add_action( 'newspack_reader_activation_update_setting', [ __CLASS__, 'save_setting' ], 10, 2 );
		\add_filter( 'sanitize_option_' . self::DESCRIPTION_OPTION, [ __CLASS__, 'sanitize_description' ] );
		\add_filter( 'sanitize_option_' . self::OFFER_OPTION, [ __CLASS__, 'sanitize_offer_code' ] );
		\add_filter( 'woocommerce_add_cart_item_data', [ __CLASS__, 'add_cart_item_data' ], 10, 3 );
		\add_filter( 'newspack_custom_product_options', [ __CLASS__, 'add_product_options' ] );
		\add_filter( 'newspack_custom_product_pricing_options', [ __CLASS__, 'add_product_pricing_options' ] );
		\add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'remember_gift_length' ], 5 );
		\add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'require_gift_price' ], 30 );
		\add_action( 'woocommerce_admin_process_variation_object', [ __CLASS__, 'remember_gift_length' ], 25 );
		\add_action( 'woocommerce_save_product_variation', [ __CLASS__, 'require_gift_price' ], 30 );
		\add_filter( 'woocommerce_add_cart_item', [ __CLASS__, 'apply_gift_terms' ] );
		\add_filter( 'woocommerce_get_cart_item_from_session', [ __CLASS__, 'apply_gift_terms' ], 20 );
		\add_filter( 'woocommerce_product_is_visible', [ __CLASS__, 'hide_gift_only_product' ], 10, 2 );
		\add_action( 'woocommerce_after_product_object_save', [ __CLASS__, 'sync_gift_only_visibility' ] );
		\add_action( 'woocommerce_product_set_visibility', [ __CLASS__, 'sync_gift_only_visibility' ] );
		\add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'refuse_gift_only_purchase' ], 10, 4 );
		\add_action( 'woocommerce_check_cart_items', [ __CLASS__, 'check_cart_items' ] );
		\add_filter( 'woocommerce_cart_needs_payment', [ __CLASS__, 'free_gift_needs_no_payment' ], 20, 2 );
		\add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate_checkout' ], 10, 2 );
		\add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'save_checkout_recipient' ], 100, 2 );
		\add_action( 'woocommerce_before_pay_action', [ __CLASS__, 'check_late_payment' ] );
		\add_action( 'woocommerce_checkout_validate_order_before_payment', [ __CLASS__, 'check_store_api_late_payment' ], 10, 2 );
		\add_action( 'woocommerce_add_to_cart', [ __CLASS__, 'clear_saved_recipient' ] );
		\add_action( 'woocommerce_cart_item_removed', [ __CLASS__, 'clear_saved_recipient' ] );
		\add_action( 'woocommerce_cart_emptied', [ __CLASS__, 'clear_saved_recipient' ] );
		\add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'mark_line_item' ], 20, 3 );
		\add_action( 'woocommerce_checkout_subscription_created', [ __CLASS__, 'mark_gift' ], 20 );
		\add_filter( 'wcs_is_subscription_order_completed', [ __CLASS__, 'keep_waiting_gifts_pending' ], 10, 4 );
		\add_action( 'woocommerce_subscription_status_active', [ __CLASS__, 'start_unopened_gift' ] );
		\add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'prepare_paid_gifts' ], 7 );
		\add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'prepare_paid_gifts' ], 7 );
		\add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'restore_gift_shipping' ], 9 );
		\add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'restore_gift_shipping' ], 9 );
		\add_filter( 'woocommerce_payment_complete_order_status', [ __CLASS__, 'keep_shipped_gift_in_processing' ], 100, 3 );
		\add_filter( 'woocommerce_ship_to_different_address_checked', [ __CLASS__, 'ship_gift_to_recipient' ], 110 );
		\add_action( 'woocommerce_checkout_process', [ __CLASS__, 'post_gift_shipping' ], 1 );
		\add_filter( 'woocommerce_checkout_get_value', [ __CLASS__, 'blank_gift_shipping_field' ], 10, 2 );
		\add_action( 'woocommerce_checkout_update_customer', [ __CLASS__, 'keep_giver_shipping' ] );
		\add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'apply_saved_shipping' ], 20 );
		\add_action( 'woocommerce_store_api_cart_update_customer_from_request', [ __CLASS__, 'price_on_saved_shipping' ] );
		\add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ __CLASS__, 'price_on_saved_shipping' ] );
		\add_action( 'woocommerce_before_customer_object_save', [ __CLASS__, 'keep_giver_shipping_from_wallet' ] );
		\add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'send_paid_gift_emails' ], 20 );
		\add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'send_paid_gift_emails' ], 20 );
		\add_filter( 'wcsg_is_giftable_product', [ __CLASS__, 'filter_giftable_product' ], 20, 2 );
		\add_filter( 'wcsg_enable_gifting', [ __CLASS__, 'force_extension_on' ], 20 );
		\add_filter( 'wcsg_is_enabled_for_all_products', [ __CLASS__, 'force_extension_on' ], 20 );
		\add_filter( 'woocommerce_subscription_settings', [ __CLASS__, 'explain_extension_setting' ], 20 );
		\add_filter( 'wcs_view_subscription_actions', [ __CLASS__, 'remove_actions' ], 20, 2 );
		\add_filter( 'woocommerce_subscriptions_can_item_be_switched', [ __CLASS__, 'deny_for_gift' ], 20, 3 );
		\add_filter( 'wcs_can_user_resubscribe_to_subscription', [ __CLASS__, 'deny_for_gift' ], 20, 2 );
		\add_filter( 'woocommerce_subscriptions_can_user_renew_early', [ __CLASS__, 'deny_for_gift' ], 20, 2 );
		\add_filter( 'wcs_my_account_redirect_to_single_subscription', [ __CLASS__, 'keep_subscriptions_list' ] );
		\add_action( 'delete_user', [ __CLASS__, 'hold_gifts_of_deleted_buyer' ], 5 );
		\add_action( 'delete_user', [ __CLASS__, 'release_gifts_of_deleted_buyer' ], 11 );
		\add_action( 'wpmu_delete_user', [ __CLASS__, 'hold_gifts_of_deleted_buyer' ], 5 );
		\add_action( 'wpmu_delete_user', [ __CLASS__, 'release_gifts_of_deleted_buyer' ], 11 );
		\add_action( 'plugins_loaded', [ __CLASS__, 'register_front_end_hooks' ], 20 );
		\add_action( 'init', [ __CLASS__, 'hide_extension_gift_options' ], 20 );
		\add_filter( 'wcsg_compatible_blocks', [ __CLASS__, 'filter_extension_blocks' ] );
		\add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'refuse_extension_cart_update' ], 10, 3 );
		\add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'note_store_api_order_request' ], 5, 3 );
		\add_filter( 'rest_request_after_callbacks', [ __CLASS__, 'forget_store_api_order_request' ] );
		\add_action( self::ENDING_ACTION, [ __CLASS__, 'send_ending_email' ], 10, 2 );
		\add_action( self::SEND_ACTION, [ __CLASS__, 'send_scheduled_gift' ], 10, 2 );
		\add_action( self::REMINDER_ACTION, [ __CLASS__, 'send_reminder' ], 10, 2 );
		\add_action( self::UNPAID_ACTION, [ __CLASS__, 'cancel_unpaid_gift' ] );
		\add_filter( 'woocommerce_cancel_unpaid_order', [ __CLASS__, 'keep_unpaid_gift_order' ], 10, 2 );
		\add_filter( 'wcs_setup_cart_for_subscription_initial_payment', [ __CLASS__, 'pay_gift_order_as_placed' ], 10, 2 );
		\add_filter( 'woocommerce_pay_order_button_text', [ __CLASS__, 'label_gift_pay_button' ] );
		\add_action( 'woocommerce_subscription_status_updated', [ __CLASS__, 'stop_delivery_of_unwaiting_gift' ] );
		\add_action( 'woocommerce_order_status_refunded', [ __CLASS__, 'stop_delivery_of_order_gifts' ] );
		\add_action( 'woocommerce_order_status_cancelled', [ __CLASS__, 'stop_delivery_of_order_gifts' ] );
		\add_action( 'woocommerce_order_status_failed', [ __CLASS__, 'stop_delivery_of_order_gifts' ] );
		\add_action( 'woocommerce_subscription_date_updated', [ __CLASS__, 'reschedule_ending_email' ], 10, 2 );
		\add_filter( 'woocommerce_email_enabled_customer_notification_subscription_expiry', [ __CLASS__, 'hold_back_expiry_reminder' ], 20, 2 );
		\add_filter( 'newspack_action_scheduler_hook_labels', [ __CLASS__, 'register_hook_labels' ] );
		\add_filter( 'newspack_my_account_invoice_item_lines', [ __CLASS__, 'filter_invoice_item_lines' ], 10, 3 );
		\add_filter( 'newspack_my_account_sign_in_return_query_args', [ __CLASS__, 'allow_sign_in_return_args' ] );
		\add_action( 'admin_notices', [ __CLASS__, 'render_refund_notice' ] );
		\add_filter( 'woocommerce_order_list_table_prepare_items_query_args', [ __CLASS__, 'filter_refund_needed_orders' ] );
		\add_action( 'pre_get_posts', [ __CLASS__, 'filter_refund_needed_order_posts' ] );
		\add_action( 'woocommerce_order_refunded', [ __CLASS__, 'clear_refund_needed' ] );
		\add_action( 'wp_login', [ __CLASS__, 'note_other_sign_in' ], 10, 2 );
		\add_action( 'woocommerce_privacy_before_remove_subscription_personal_data', [ __CLASS__, 'remove_personal_data' ] );
		\add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporter' ], 100 );
		\add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_recipient_eraser' ] );
		\add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'wrap_extension_gift_eraser' ], 100 );
		\add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'wrap_customer_eraser' ], 100 );
		\add_filter( 'newspack_reader_activation_verification_redirect_url', [ __CLASS__, 'return_to_gift_after_verification' ], 10, 2 );
	}

	/**
	 * Name the scheduled ending email in the Action Scheduler list.
	 *
	 * @param array $labels Hook slug => label pairs.
	 * @return array
	 */
	public static function register_hook_labels( $labels ) {
		$labels[ self::ENDING_ACTION ]   = __( 'Gift Ending Reminder', 'newspack-plugin' );
		$labels[ self::SEND_ACTION ]     = __( 'Scheduled Gift Email', 'newspack-plugin' );
		$labels[ self::REMINDER_ACTION ] = __( 'Unopened Gift Reminder', 'newspack-plugin' );
		$labels[ self::UNPAID_ACTION ]   = __( 'Unpaid Gift Cancellation', 'newspack-plugin' );
		return $labels;
	}

	/**
	 * Schedule the email that tells a gift's recipient it ends soon, a week before it ends,
	 * in place of any scheduled before. A gift that ends sooner than that gets none.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return int When it goes out, or 0 when nothing is scheduled.
	 */
	public static function schedule_ending_email( \WC_Subscription $subscription ): int {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return 0;
		}
		$args = [ (int) $subscription->get_id() ];
		\as_unschedule_all_actions( self::ENDING_ACTION, $args, self::ACTION_GROUP );
		\as_unschedule_all_actions( self::ENDING_ACTION, array_merge( $args, [ true ] ), self::ACTION_GROUP );
		$end = (int) $subscription->get_time( 'end' );
		if ( ! self::is_gift( $subscription ) || ! $end ) {
			return 0;
		}
		$send_time = $end - self::ENDING_EMAIL_DAYS * DAY_IN_SECONDS;
		if ( $send_time <= time() ) {
			return 0;
		}
		\as_schedule_single_action( $send_time, self::ENDING_ACTION, $args, self::ACTION_GROUP );
		return $send_time;
	}

	/**
	 * Move the ending email when a running gift's end date changes, by an admin for example.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param string           $date_type    Which date changed.
	 */
	public static function reschedule_ending_email( $subscription, $date_type ): void {
		if ( 'end' === $date_type && self::is_gift( $subscription ) && $subscription->has_status( 'active' ) ) {
			self::schedule_ending_email( $subscription );
		}
	}

	/**
	 * Tell a gift's recipient their gift ends soon, and offer them its plan. It goes out once
	 * for the end date, while the gift still runs, and not to a recipient who already pays
	 * for the plan. One that fails to send is tried once more, a few hours later.
	 *
	 * @param int  $subscription_id Gift ID.
	 * @param bool $is_retry        Whether this is the second try.
	 * @return bool Whether the email was sent.
	 */
	public static function send_ending_email( $subscription_id, $is_retry = false ): bool {
		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( (int) $subscription_id ) : null;
		if ( ! self::is_gift( $subscription ) || ! $subscription->has_status( 'active' ) || ! $subscription->get_meta( self::META_OPENED ) ) {
			return false;
		}
		$end = (int) $subscription->get_time( 'end' );
		if ( ! $end || $end <= time() || (int) $subscription->get_meta( self::META_ENDING_SENT ) === $end ) {
			return false;
		}
		$recipient_id = WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription );
		$product      = self::get_subscribe_product( $subscription );
		$plan_id      = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		$plan         = $plan_id ? \wc_get_product( $plan_id ) : null;
		$email        = self::get_recipient_email( $subscription );
		if ( ! $recipient_id || ! $email || ! $product || self::has_own_subscription( $recipient_id, array_filter( [ $plan, $product ] ) ) ) {
			return false;
		}

		$subscription->update_meta_data( self::META_ENDING_SENT, $end );
		$subscription->save();
		$giver  = self::get_giver_name( $subscription );
		$coupon = self::get_offer_coupon( $product, $recipient_id );
		$sent   = self::send_email(
			self::EMAIL_ENDING,
			$email,
			[
				'*GIVER_NAME*'       => $giver,
				'*GIVER_FIRST_NAME*' => self::get_first_word( $giver ),
				'*GIFT_DESCRIPTION*' => self::get_description( $subscription ),
				'*END_DATE*'         => My_Account_Donations::format_timestamp( $end ),
				'*SUBSCRIBE_URL*'    => \add_query_arg( My_Account_Gift_Subscriptions::SUBSCRIBE_QUERY_ARG, 1, $subscription->get_view_order_url() ),
				'*GROUP_LABEL*'      => Group_Subscription::get_label_lower( 'singular' ),
				/* translators: %s: discount, such as "20% off your first payment". */
				'*GIFT_OFFER*'       => $coupon ? sprintf( __( 'Subscribe before it ends and you’ll get %s.', 'newspack-plugin' ), self::get_offer_label( $coupon ) ) : '',
			],
			Group_Subscription::is_group( $subscription )
		);
		if ( ! $sent ) {
			$subscription->delete_meta_data( self::META_ENDING_SENT );
			$subscription->save();
			if ( ! $is_retry && function_exists( 'as_schedule_single_action' ) ) {
				\as_schedule_single_action( time() + self::ENDING_RETRY_DELAY, self::ENDING_ACTION, [ (int) $subscription->get_id(), true ], self::ACTION_GROUP );
			}
			return false;
		}
		/* translators: %s: email address. */
		$subscription->add_order_note( sprintf( __( 'Gift ending email sent to %s.', 'newspack-plugin' ), $email ) );
		return true;
	}

	/**
	 * Hold back WooCommerce Subscriptions' expiration reminder for a gift. It would go to the
	 * giver, who has nothing to do, while the recipient gets the gift's own ending email.
	 *
	 * @param bool                  $enabled      Whether the reminder is enabled.
	 * @param \WC_Subscription|null $subscription Subscription the reminder is for.
	 * @return bool
	 */
	public static function hold_back_expiry_reminder( $enabled, $subscription = null ) {
		return self::is_gift( $subscription ) ? false : $enabled;
	}

	/**
	 * Keep the gifts a reader bought out of what WooCommerce Subscriptions reads when it
	 * deletes their subscriptions. A gift is a one-off purchase, so it is never ended by
	 * the buyer deleting their account, or by their personal data erasure (see
	 * erase_customer_subscription_data()). It takes every gifted subscription of the deleted user
	 * for one they received, and removes the recipient, so a deleted buyer would leave their
	 * recipient with no gift. A gift doesn't renew, so there is nothing left to charge and it
	 * runs on until its end date.
	 *
	 * Each gift they bought is marked, since WooCommerce then clears its customer, and the
	 * gift must never name or email the buyer by the billing address left on it.
	 *
	 * @param int $user_id The user being deleted.
	 */
	public static function hold_gifts_of_deleted_buyer( $user_id ): void {
		self::$deleting_buyer = (int) $user_id;
		self::end_gifts_of_deleted_recipient( (int) $user_id );
		if ( function_exists( 'wcs_get_users_subscriptions' ) ) {
			foreach ( \wcs_get_users_subscriptions( (int) $user_id ) as $subscription ) {
				if ( self::is_giver( $subscription, (int) $user_id ) ) {
					$subscription->delete_meta_data( self::META_SHIPPING );
					$subscription->update_meta_data( self::META_BUYER_DELETED, time() );
					$subscription->save();
				}
			}
		}
		\add_filter( 'wcs_get_users_subscriptions', [ __CLASS__, 'leave_out_bought_gifts' ], 10, 2 );
	}

	/**
	 * End the gifts a recipient started when their account is deleted, since nobody is left to
	 * use them. One still waiting stops being delivered, and its giver can send it to someone
	 * else or cancel it (see has_lost_recipient()).
	 *
	 * @param int $user_id The user being deleted.
	 */
	private static function end_gifts_of_deleted_recipient( int $user_id ): void {
		self::flush_cache();
		foreach ( self::get_received_gifts( $user_id ) as $gift ) {
			if ( ! $gift->get_meta( self::META_OPENED ) ) {
				self::unschedule_delivery( $gift );
				continue;
			}
			if ( $gift->has_status( [ 'active', 'on-hold', 'pending-cancel' ] ) ) {
				try {
					$gift->update_status( 'cancelled', __( 'Gift ended: its recipient’s account was deleted.', 'newspack-plugin' ) );
				} catch ( \Exception $e ) {
					Logger::error( 'Gift subscription could not be ended: ' . $e->getMessage() );
				}
			}
		}
	}

	/**
	 * Whether a waiting gift has nobody to go to, because its recipient's account was deleted.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function has_lost_recipient( \WC_Subscription $subscription ): bool {
		return self::is_waiting( $subscription ) && '' === self::get_recipient_email( $subscription );
	}

	/**
	 * Let WooCommerce Subscriptions read the user's subscriptions as usual again.
	 */
	public static function release_gifts_of_deleted_buyer(): void {
		\remove_filter( 'wcs_get_users_subscriptions', [ __CLASS__, 'leave_out_bought_gifts' ], 10 );
		self::$deleting_buyer = 0;
	}

	/**
	 * Drop the gifts the user being deleted bought from their subscriptions.
	 *
	 * @param array $subscriptions The user's subscriptions.
	 * @param int   $user_id       The user.
	 * @return array
	 */
	public static function leave_out_bought_gifts( $subscriptions, $user_id ) {
		if ( ! self::$deleting_buyer || (int) $user_id !== self::$deleting_buyer ) {
			return $subscriptions;
		}
		return array_filter(
			(array) $subscriptions,
			function ( $subscription ) use ( $user_id ) {
				return ! self::is_giver( $subscription, (int) $user_id );
			}
		);
	}

	/**
	 * Hooks that open and start gifts. They need WooCommerce Subscriptions and
	 * its gifting, but not the setting: gifts already bought keep opening when
	 * it is off.
	 */
	public static function register_front_end_hooks(): void {
		if ( ! WooCommerce_Subscriptions_Gifting::is_active() ) {
			return;
		}
		\add_action( 'admin_post_' . self::OPEN_ACTION, [ __CLASS__, 'process_open_link' ] );
		\add_action( 'admin_post_nopriv_' . self::OPEN_ACTION, [ __CLASS__, 'process_open_link' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'process_account_requests' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'process_homepage_link_visit' ] );
	}

	/**
	 * Whether gift subscriptions can be offered on this site: Newspack content
	 * gating, without WooCommerce Memberships, on version 1 of My Account.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return '' === self::get_unavailable_reason();
	}

	/**
	 * Why gift subscriptions can't be offered on this site, for the publisher: the
	 * first requirement the site doesn't meet, or empty when it meets them all.
	 *
	 * @return string
	 */
	public static function get_unavailable_reason(): string {
		$reason = self::get_unmet_requirement();

		/**
		 * Filters whether gift subscriptions can be offered on this site.
		 *
		 * @param bool $available Whether the site meets the requirements.
		 */
		if ( \apply_filters( 'newspack_gift_subscriptions_available', '' === $reason ) ) {
			return '';
		}
		return '' !== $reason ? $reason : __( 'Gifts aren’t available on this site.', 'newspack-plugin' );
	}

	/**
	 * The first requirement for gift subscriptions the site doesn't meet, or empty.
	 *
	 * @return string
	 */
	private static function get_unmet_requirement(): string {
		if ( ! WooCommerce_Subscriptions::is_active() || ! WooCommerce_Subscriptions_Gifting::is_active() ) {
			return __( 'Install and activate WooCommerce Subscriptions to offer gifts.', 'newspack-plugin' );
		}
		if ( version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '<' ) ) {
			return __( 'Gifts need Newspack’s My Account pages, and this site uses WooCommerce’s own.', 'newspack-plugin' );
		}
		if ( ! Reader_Activation::is_enabled() ) {
			return __( 'Turn on Audience Management to offer gifts.', 'newspack-plugin' );
		}
		if ( Memberships::is_active() ) {
			return __( 'Gifts aren’t available while WooCommerce Memberships is active.', 'newspack-plugin' );
		}
		return '';
	}

	/**
	 * Whether the publisher turned gift subscriptions on, in our own setting. The
	 * gifting extension's own switch is left as the publisher set it.
	 *
	 * @return bool
	 */
	public static function get_setting(): bool {
		return 'yes' === \get_option( self::ENABLE_OPTION, 'no' );
	}

	/**
	 * Turn gift subscriptions on or off.
	 *
	 * @param bool $enabled Whether gifts are on.
	 */
	public static function update_setting( bool $enabled ): void {
		\update_option( self::ENABLE_OPTION, $enabled ? 'yes' : 'no' );
	}

	/**
	 * While gifts are on, keep the gifting extension running, whatever its own switch
	 * says, since our gifts record their recipient through it, and have every plan that
	 * follows its default count as giftable. With gifts off, the extension decides.
	 *
	 * @param bool $enabled What the extension's own setting says.
	 * @return bool
	 */
	public static function force_extension_on( $enabled ) {
		return self::is_enabled() ? true : $enabled;
	}

	/**
	 * While gifts are on, say on the gifting extension's own switch that it has no effect.
	 *
	 * @param array $settings WooCommerce Subscriptions settings.
	 * @return array
	 */
	public static function explain_extension_setting( $settings ) {
		if ( ! is_array( $settings ) || ! self::is_enabled() ) {
			return $settings;
		}
		foreach ( $settings as $index => $setting ) {
			if ( is_array( $setting ) && 'woocommerce_subscriptions_gifting_enable_gifting' === ( $setting['id'] ?? '' ) ) {
				$settings[ $index ]['desc_tip'] = __( 'Newspack gift subscriptions are on, so this setting is ignored. To use it, turn them off in Audience > My Account.', 'newspack-plugin' );
			}
		}
		return $settings;
	}

	/**
	 * Expose the setting with the Audience Management settings, which the My
	 * Account settings screen saves.
	 *
	 * @param array $config Settings and their default values.
	 * @return array
	 */
	public static function add_setting_config( $config ) {
		$config[ self::SETTING ]             = false;
		$config[ self::DESCRIPTION_SETTING ] = '';
		$config[ self::OFFER_SETTING ]       = '';
		return $config;
	}

	/**
	 * Keep the offer setting to a coupon code.
	 *
	 * @param mixed $value Value to save.
	 * @return string
	 */
	public static function sanitize_offer_code( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$code = \sanitize_text_field( $value );
		return function_exists( 'wc_format_coupon_code' ) ? \wc_format_coupon_code( $code ) : trim( $code );
	}

	/**
	 * The coupons a publisher can offer gift recipients: published coupons that take money
	 * off a plan's price, as options for the settings screen.
	 *
	 * @return array<int, array{value: string, label: string}>
	 */
	public static function get_offer_coupon_options(): array {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return [];
		}
		$posts   = \get_posts(
			[
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'posts_per_page' => self::OFFER_COUPON_LIMIT,
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		);
		$options = [];
		foreach ( $posts as $post ) {
			$coupon = new \WC_Coupon( $post->ID );
			$label  = self::get_offer_label( $coupon );
			if ( '' === $label ) {
				continue;
			}
			$options[] = [
				'value' => $coupon->get_code(),
				/* translators: 1: coupon code, 2: its discount, such as "20% off". */
				'label' => sprintf( __( '%1$s (%2$s)', 'newspack-plugin' ), $coupon->get_code(), $label ),
			];
		}
		return $options;
	}

	/**
	 * The coupon offered to a gift's recipient when they subscribe to a plan: the one the
	 * publisher chose, while it can still be used on the plan, and by the reader when given.
	 *
	 * @param \WC_Product $product Plan.
	 * @param int         $user_id Reader, or 0 to skip their own limits.
	 * @return \WC_Coupon|null
	 */
	public static function get_offer_coupon( \WC_Product $product, int $user_id = 0 ): ?\WC_Coupon {
		$code = self::sanitize_offer_code( \get_option( self::OFFER_OPTION, '' ) );
		if ( '' === $code || ! class_exists( 'WC_Coupon' ) ) {
			return null;
		}
		try {
			$coupon = new \WC_Coupon( $code );
		} catch ( \Exception $e ) {
			return null;
		}
		if ( ! $coupon->get_id() || 'publish' !== $coupon->get_status() || '' === self::get_offer_label( $coupon ) ) {
			return null;
		}
		$expires = $coupon->get_date_expires();
		if ( $expires && $expires->getTimestamp() <= time() ) {
			return null;
		}
		if ( $coupon->get_usage_limit() && $coupon->get_usage_count() >= $coupon->get_usage_limit() ) {
			return null;
		}
		$ids     = array_filter( [ (int) $product->get_id(), (int) $product->get_parent_id() ] );
		$allowed = array_map( 'intval', (array) $coupon->get_product_ids() );
		if ( ( $allowed && ! array_intersect( $ids, $allowed ) ) || array_intersect( $ids, array_map( 'intval', (array) $coupon->get_excluded_product_ids() ) ) ) {
			return null;
		}
		$categories = function_exists( 'wc_get_product_cat_ids' ) ? array_map( 'intval', \wc_get_product_cat_ids( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ) : [];
		$included   = array_map( 'intval', (array) $coupon->get_product_categories() );
		if ( ( $included && ! array_intersect( $categories, $included ) ) || array_intersect( $categories, array_map( 'intval', (array) $coupon->get_excluded_product_categories() ) ) ) {
			return null;
		}
		if ( $coupon->get_exclude_sale_items() && $product->is_on_sale() ) {
			return null;
		}
		$spend   = self::get_first_payment( $product );
		$minimum = (float) $coupon->get_minimum_amount();
		$maximum = (float) $coupon->get_maximum_amount();
		if ( ( $minimum && $spend < $minimum ) || ( $maximum && $spend > $maximum ) ) {
			return null;
		}
		$user = $user_id ? \get_userdata( $user_id ) : null;
		if ( $user ) {
			$per_user = (int) $coupon->get_usage_limit_per_user();
			if ( $per_user && count( array_keys( array_map( 'strval', (array) $coupon->get_used_by() ), (string) $user_id, true ) ) >= $per_user ) {
				return null;
			}
			$restrictions = array_filter( (array) $coupon->get_email_restrictions() );
			if ( $restrictions && ! self::email_matches( (string) $user->user_email, $restrictions ) ) {
				return null;
			}
		}
		return $coupon;
	}

	/**
	 * What a reader spends when they subscribe to a plan, which a coupon's spend limits are
	 * checked against: its first payment, unless a free trial puts that off, and any sign-up fee.
	 *
	 * @param \WC_Product $product Plan.
	 * @return float
	 */
	private static function get_first_payment( \WC_Product $product ): float {
		$has_trial = 0 < (int) \WC_Subscriptions_Product::get_trial_length( $product );
		$price     = ( $has_trial ? 0.0 : (float) $product->get_price() ) + (float) \WC_Subscriptions_Product::get_sign_up_fee( $product );
		return (float) \wc_get_price_to_display( $product, [ 'price' => $price ] );
	}

	/**
	 * Whether an email address matches one of a coupon's allowed addresses, which can hold
	 * a `*` wildcard.
	 *
	 * @param string   $email   Address.
	 * @param string[] $allowed Allowed addresses.
	 * @return bool
	 */
	private static function email_matches( string $email, array $allowed ): bool {
		$email = strtolower( $email );
		foreach ( $allowed as $pattern ) {
			$regex = '/^' . str_replace( '\\*', '.*', preg_quote( strtolower( trim( (string) $pattern ) ), '/' ) ) . '$/';
			if ( preg_match( $regex, $email ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a coupon takes off, such as "20% off" or "$5 off your first payment", or an empty
	 * string for a coupon that doesn't take money off a plan's price, such as one for a
	 * sign-up fee.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return string Plain text.
	 */
	public static function get_offer_label( \WC_Coupon $coupon ): string {
		$amount = (float) $coupon->get_amount();
		if ( 0 >= $amount ) {
			return '';
		}
		$type     = $coupon->get_discount_type();
		$decimals = floor( $amount ) === $amount ? 0 : 2;
		if ( in_array( $type, self::OFFER_PERCENT_TYPES, true ) ) {
			/* translators: %s: percentage taken off, such as "20". */
			$discount = sprintf( __( '%s%%', 'newspack-plugin' ), \number_format_i18n( $amount, $decimals ) );
		} elseif ( in_array( $type, self::OFFER_FIXED_TYPES, true ) ) {
			$discount = html_entity_decode( \wp_strip_all_tags( \wc_price( $amount, [ 'decimals' => $decimals ] ) ), ENT_QUOTES, 'UTF-8' );
		} else {
			return '';
		}
		$payments = self::get_offer_payments( $coupon );
		if ( 0 === $payments ) {
			/* translators: %s: amount taken off every payment, such as "20%" or "$5". */
			return sprintf( __( '%s off', 'newspack-plugin' ), $discount );
		}
		if ( 1 === $payments ) {
			/* translators: %s: amount taken off, such as "20%" or "$5". */
			return sprintf( __( '%s off your first payment', 'newspack-plugin' ), $discount );
		}
		return sprintf(
			/* translators: 1: amount taken off each payment, such as "20%" or "$5", 2: number of payments. */
			_n( '%1$s off your first %2$d payment', '%1$s off your first %2$d payments', $payments, 'newspack-plugin' ),
			$discount,
			$payments
		);
	}

	/**
	 * How many of a subscription's payments a coupon takes money off: a WooCommerce coupon
	 * only the first, a recurring one each payment up to its limit, and 0 for every payment.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return int
	 */
	public static function get_offer_payments( \WC_Coupon $coupon ): int {
		if ( ! in_array( $coupon->get_discount_type(), self::OFFER_RECURRING_TYPES, true ) ) {
			return 1;
		}
		return max( 0, (int) $coupon->get_meta( self::OFFER_PAYMENTS_META ) );
	}

	/**
	 * The line My Account shows under "Give a subscription" until the publisher writes their own.
	 *
	 * @return string
	 */
	public static function get_default_description(): string {
		return __( 'You pay once, and it doesn’t renew. They start it when they’re ready.', 'newspack-plugin' );
	}

	/**
	 * The line My Account shows under "Give a subscription": the publisher's, or the default.
	 *
	 * @return string Plain text.
	 */
	public static function get_description_text(): string {
		$description = self::sanitize_description( \get_option( self::DESCRIPTION_OPTION, '' ) );
		return '' === $description ? self::get_default_description() : $description;
	}

	/**
	 * Keep the publisher's description to one line of plain text.
	 *
	 * @param mixed $value Value to save.
	 * @return string
	 */
	public static function sanitize_description( $value ): string {
		return is_string( $value ) ? trim( \sanitize_text_field( $value ) ) : '';
	}

	/**
	 * Read the setting, which reads as off while the site can't offer gifts.
	 *
	 * @param mixed  $value Setting value.
	 * @param string $name  Setting name.
	 * @return mixed
	 */
	public static function filter_setting_value( $value, $name ) {
		return self::SETTING === $name ? self::is_enabled() : $value;
	}

	/**
	 * Save the setting. It can't be turned on while the site can't offer gifts.
	 *
	 * @param string $key   Setting name.
	 * @param mixed  $value Setting value.
	 */
	public static function save_setting( $key, $value ): void {
		if ( self::SETTING === $key ) {
			self::update_setting( (bool) $value && self::is_available() );
		}
	}

	/**
	 * Title of the checkout that buys a gift, wherever the reader starts it.
	 *
	 * @return string
	 */
	public static function get_checkout_title(): string {
		return __( 'Give a subscription', 'newspack-plugin' );
	}

	/**
	 * Whether readers can buy new gifts. Gifts already bought keep working
	 * when this turns off, and run out on their own.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return self::is_available() && self::get_setting();
	}

	/**
	 * Whether a product can be bought as a gift: a published subscription that
	 * is not a donation, with no synced renewal date, subscription limit or
	 * name-your-price amount, so one payment buys exactly one billing period at
	 * a set price, whose own gifting option doesn't turn gifting off. A plan's
	 * free trial doesn't apply to a gift of it. A group plan qualifies only
	 * when the product sets its number of seats, never unlimited or chosen by
	 * the buyer as with per-seat pricing, and where its recipient can manage
	 * the group.
	 *
	 * @param \WC_Product|int $product Product or product ID.
	 * @return bool
	 */
	public static function is_giftable_product( $product ): bool {
		if ( ! class_exists( 'WC_Subscriptions_Product' ) ) {
			return false;
		}
		$product = \wc_get_product( $product );
		if ( ! $product || ! \WC_Subscriptions_Product::is_subscription( $product ) ) {
			return false;
		}
		$parent = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : $product;
		if ( ! $parent || 'publish' !== $parent->get_status() ) {
			return false;
		}
		if ( Donations::is_donation_product( $parent->get_id() ) ) {
			return false;
		}
		if ( class_exists( 'WC_Subscriptions_Synchroniser' ) && \WC_Subscriptions_Synchroniser::is_product_synced( $product ) ) {
			return false;
		}
		$group = Group_Subscription_Settings::get_product_settings( $parent );
		if ( $group['enabled'] && ( (int) $group['limit'] <= 0 || Group_Subscription_Settings::is_per_seat( $parent ) || ! Gift_Group_Subscriptions::is_available() ) ) {
			return false;
		}
		if ( function_exists( 'wcs_get_product_limitation' ) && ( 'no' !== \wcs_get_product_limitation( $product ) || 'no' !== \wcs_get_product_limitation( $parent ) ) ) {
			return false;
		}
		if ( self::is_name_your_price( $product ) ) {
			return false;
		}
		$gifting = self::get_product_gifting( $product, $parent );
		if ( '' !== $gifting ) {
			return 'enabled' === $gifting;
		}
		return self::is_enabled();
	}

	/**
	 * Whether the reader names the price of a product.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	private static function is_name_your_price( \WC_Product $product ): bool {
		return class_exists( '\WC_Name_Your_Price_Helpers' )
			? (bool) \WC_Name_Your_Price_Helpers::is_nyp( $product )
			: 'yes' === $product->get_meta( '_nyp' );
	}

	/**
	 * The gifting option a product sets for itself, or its parent does:
	 * `enabled`, `disabled`, or empty when it follows the store default.
	 *
	 * @param \WC_Product $product Product.
	 * @param \WC_Product $parent  Its parent, or itself.
	 * @return string
	 */
	private static function get_product_gifting( \WC_Product $product, \WC_Product $parent ): string {
		foreach ( $product === $parent ? [ $product ] : [ $product, $parent ] as $candidate ) {
			$gifting = method_exists( 'WC_Subscriptions_Product', 'get_gifting' )
				? (string) \WC_Subscriptions_Product::get_gifting( $candidate )
				: (string) $candidate->get_meta( '_subscription_gifting' );
			if ( '' !== $gifting ) {
				return $gifting;
			}
		}
		return '';
	}

	/**
	 * Plans offered as gifts, as the gift picker lays them out. When every gift lasts one
	 * month or one year, the picker keeps its Monthly and Yearly tabs (`tabs`, grouped
	 * under `month_1` and `year_1`); otherwise every plan is in one list (`list`), the
	 * shortest gift first, then the cheapest. A plan hidden from the shop is offered only
	 * when it's sold only as a gift.
	 *
	 * @return array{layout: string, groups: array<string, \WC_Product[]>}
	 */
	public static function get_plans(): array {
		$products = [];
		foreach ( Subscriptions_Tiers::get_tiers_by_frequency( null, null, true ) as $tier_products ) {
			foreach ( $tier_products as $product ) {
				if ( self::is_giftable_product( $product ) && self::is_offered_in_gift_picker( $product ) ) {
					$products[] = $product;
				}
			}
		}
		return self::group_plans( $products );
	}

	/**
	 * Tiers a gift button's variation picker offers for a product, laid out like the gift
	 * picker: by gift length rather than billing frequency, so a 3-month gift of a monthly
	 * plan never sits under a Monthly tab. Plans sold only as a gift are kept.
	 *
	 * @param \WC_Product|null $product Variable or grouped product the button sells.
	 * @return array<string, \WC_Product[]>
	 */
	public static function get_gift_form_tiers( $product ): array {
		if ( ! $product instanceof \WC_Product ) {
			return [];
		}
		$products = [];
		foreach ( Subscriptions_Tiers::get_tiers_by_frequency( $product, null, true ) as $tier_products ) {
			foreach ( $tier_products as $tier_product ) {
				if ( self::is_giftable_product( $tier_product ) ) {
					$products[] = $tier_product;
				}
			}
		}
		return self::group_plans( $products )['groups'];
	}

	/**
	 * Lay out plans as a gift picker shows them. When every gift lasts one month or one
	 * year, `tabs` grouped under `month_1` and `year_1`; otherwise `list`, one group with
	 * the shortest gift first, then the cheapest.
	 *
	 * @param \WC_Product[] $products Plans.
	 * @return array{layout: string, groups: array<string, \WC_Product[]>}
	 */
	private static function group_plans( array $products ): array {
		$plans = [];
		foreach ( $products as $product ) {
			$terms   = self::get_gift_terms( $product );
			$plans[] = [
				'product' => $product,
				'length'  => $terms['period'] . '_' . $terms['interval'],
				'days'    => self::get_length_in_days( $terms['period'], $terms['interval'] ),
				'price'   => (float) ( $terms['price'] ?? $product->get_price() ),
			];
		}
		usort( $plans, fn( $a, $b ) => [ $a['days'], $a['price'] ] <=> [ $b['days'], $b['price'] ] );
		$tabbed = ! array_diff( array_column( $plans, 'length' ), [ 'month_1', 'year_1' ] );
		$groups = [];
		foreach ( $plans as $plan ) {
			$groups[ $tabbed ? $plan['length'] : 'all' ][] = $plan['product'];
		}
		return [
			'layout' => $tabbed ? 'tabs' : 'list',
			'groups' => $groups,
		];
	}

	/**
	 * Whether the gift picker offers a plan: one the shop shows, or one sold only as a gift.
	 * A variation follows its plan.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return bool
	 */
	private static function is_offered_in_gift_picker( \WC_Product $product ): bool {
		if ( self::is_gift_only( $product ) ) {
			return true;
		}
		$parent = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : $product;
		return $parent instanceof \WC_Product && in_array( $parent->get_catalog_visibility( 'edit' ), [ 'visible', 'catalog' ], true );
	}

	/**
	 * Roughly how many days a length lasts, to put gifts in order.
	 *
	 * @param string $period   Period.
	 * @param int    $interval Number of periods.
	 * @return int
	 */
	private static function get_length_in_days( string $period, int $interval ): int {
		$days = [
			'day'   => 1,
			'week'  => 7,
			'month' => 30,
			'year'  => 365,
		];
		return ( $days[ $period ] ?? 30 ) * max( 1, $interval );
	}

	/**
	 * Price line of a plan bought as a gift, such as "3 months for $45.00": the gift price
	 * and length the publisher set, or else the plan's price and one billing period.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string Escaped.
	 */
	public static function get_gift_price_label( \WC_Product $product ): string {
		$terms = self::get_gift_terms( $product );
		$price = null === $terms['price'] ? \wc_get_price_to_display( $product ) : \wc_get_price_to_display( $product, [ 'price' => $terms['price'] ] );
		/* translators: 1: how long the gift lasts, such as "1 month", 2: price. */
		return wp_kses_post( sprintf( __( '%1$s for %2$s', 'newspack-plugin' ), esc_html( self::get_length_label( $terms['period'], $terms['interval'] ) ), \wc_price( $price ) ) );
	}

	/**
	 * What a gift of a product sells for and how long it lasts, as plain text, when the
	 * product or its plan sets a gift price or length. Null otherwise.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string|null
	 */
	public static function get_gift_summary( \WC_Product $product ): ?string {
		$parent     = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : null;
		$has_length = false;
		foreach ( array_filter( [ $product, $parent ] ) as $candidate ) {
			$has_length = $has_length || ( (int) $candidate->get_meta( self::PRODUCT_LENGTH ) > 0 && in_array( $candidate->get_meta( self::PRODUCT_LENGTH_PERIOD ), self::LENGTH_PERIODS, true ) );
		}
		if ( ! $has_length && null === self::get_gift_terms( $product )['price'] ) {
			return null;
		}
		return html_entity_decode( wp_strip_all_tags( self::get_gift_price_label( $product ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}

	/**
	 * The publisher's gift fields on a subscription product: Gift Only on the plan, and
	 * on each plan or variation its gift price, length and email message.
	 *
	 * @param array $options Keyed array of custom product options.
	 * @return array
	 */
	public static function add_product_options( $options ) {
		if ( ! self::is_available() ) {
			return $options;
		}
		$options['newspack_gift_only'] = [
			'id'            => self::PRODUCT_GIFT_ONLY,
			'wrapper_class' => 'show_if_subscription show_if_variable-subscription',
			'label'         => __( 'Gift Only', 'newspack-plugin' ),
			'description'   => __( 'Hides this plan from the shop and sells it only as a gift.', 'newspack-plugin' ),
			'default'       => 'no',
			'product_types' => [ 'subscription', 'variable-subscription' ],
			'type'          => 'boolean',
		];
		if ( self::is_enabled() && isset( $options['newspack_autocomplete_orders'] ) ) {
			$options['newspack_autocomplete_orders']['description'] .= ' ' . __( 'If a gift ships, its order stays in Processing until you complete it.', 'newspack-plugin' );
		}
		return $options;
	}

	/**
	 * The gift price, length and email message fields, beside a plan's own pricing.
	 *
	 * @param array $options Keyed array of custom product pricing options.
	 * @return array
	 */
	public static function add_product_pricing_options( $options ) {
		if ( ! self::is_available() ) {
			return $options;
		}
		$common = [
			'wrapper_class'           => 'show_if_subscription',
			'variation_wrapper_class' => '',
			'desc_tip'                => true,
			'default'                 => '',
			'product_types'           => [ 'subscription', 'subscription_variation' ],
		];
		$options['newspack_gift_price']         = [ 'desc_tip' => false ] + $common + [
			'id'                => self::PRODUCT_PRICE,
			'label'             => function_exists( 'get_woocommerce_currency_symbol' ) ? __( 'Gift Price', 'newspack-plugin' ) . ' (' . \get_woocommerce_currency_symbol() . ')' : __( 'Gift Price', 'newspack-plugin' ),
			'description'       => __( 'Leave empty to charge the plan’s price. A gift price replaces any sign-up fee.', 'newspack-plugin' ),
			'type'              => 'text',
			'data_type'         => 'price',
			'sanitize_callback' => [ __CLASS__, 'sanitize_gift_price' ],
		];
		$options['newspack_gift_length']        = [ 'desc_tip' => false ] + $common + [
			'id'                => self::PRODUCT_LENGTH,
			'label'             => __( 'Gift Length', 'newspack-plugin' ),
			'description'       => __( 'Leave empty for one billing period. Any other length needs a Gift Price.', 'newspack-plugin' ),
			'type'              => 'number',
			'allow_empty'       => true,
			'custom_attributes' => [
				'step' => 1,
				'min'  => 1,
				'max'  => self::LENGTH_MAX,
			],
			'sanitize_callback' => [ __CLASS__, 'sanitize_gift_length' ],
		];
		$options['newspack_gift_length_period'] = $common + [
			'id'      => self::PRODUCT_LENGTH_PERIOD,
			'label'   => __( 'Gift Length Period', 'newspack-plugin' ),
			'type'    => 'select',
			'default' => 'month',
			'options' => [
				'day'   => __( 'Days', 'newspack-plugin' ),
				'week'  => __( 'Weeks', 'newspack-plugin' ),
				'month' => __( 'Months', 'newspack-plugin' ),
				'year'  => __( 'Years', 'newspack-plugin' ),
			],
		];
		$options['newspack_gift_email_message'] = $common + [
			'id'                => self::PRODUCT_EMAIL_MESSAGE,
			'label'             => __( 'Gift Email Message', 'newspack-plugin' ),
			'description'       => __( 'Shown to the recipient in their gift email, such as what the plan includes. Leave empty to add nothing.', 'newspack-plugin' ),
			'type'              => 'textarea',
			'custom_attributes' => [ 'maxlength' => self::EMAIL_MESSAGE_MAX ],
		];
		return $options;
	}

	/**
	 * A gift price as saved: a decimal above zero, or empty for the plan's own price. Only
	 * a coupon makes a gift free.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_gift_price( $value ): string {
		$price = \wc_format_decimal( is_scalar( $value ) ? (string) $value : '' );
		return is_numeric( $price ) && (float) $price > 0 ? (string) $price : '';
	}

	/**
	 * A gift length as saved: from 1 to the most a gift can last, or empty for one
	 * billing period.
	 *
	 * @param mixed $value Submitted value.
	 * @return int|string
	 */
	public static function sanitize_gift_length( $value ) {
		if ( '' === $value || null === $value || (int) $value <= 0 ) {
			return '';
		}
		return min( self::LENGTH_MAX, (int) $value );
	}

	/**
	 * Note the gift length a product or variation stores before its save request changes
	 * it, so a length that can't be saved goes back to it.
	 *
	 * @param \WC_Product|int $product Product, variation or ID.
	 */
	public static function remember_gift_length( $product ): void {
		$product = $product instanceof \WC_Product ? $product : \wc_get_product( $product );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		self::$saved_gift_lengths[ $product->get_id() ] = [ $product->get_meta( self::PRODUCT_LENGTH ), $product->get_meta( self::PRODUCT_LENGTH_PERIOD ) ];
	}

	/**
	 * Refuse a gift length other than one billing period of the plan when the plan has no
	 * gift price, since the gift would sell at the price of one billing period. The length
	 * goes back to what it was, or to one billing period when that needs a gift price too,
	 * and the publisher is told why.
	 *
	 * @param int $product_id Product or variation ID, once every field of it is saved.
	 */
	public static function require_gift_price( $product_id ): void {
		$product = \wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || ! self::needs_gift_price( $product ) ) {
			return;
		}
		[ $length, $period ] = self::$saved_gift_lengths[ $product->get_id() ] ?? [ '', '' ];
		if ( self::needs_gift_price( $product, $length, $period ) ) {
			$length = '';
		}
		$product->update_meta_data( self::PRODUCT_LENGTH, $length );
		$product->update_meta_data( self::PRODUCT_LENGTH_PERIOD, '' === $length ? ( $period ? $period : 'month' ) : $period );
		$product->save();
		if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			\WC_Admin_Meta_Boxes::add_error(
				sprintf(
					/* translators: %s: product or variation name. */
					__( 'Gift Length wasn’t saved for %s. Add a Gift Price to sell a gift that’s longer or shorter than one billing period.', 'newspack-plugin' ),
					esc_html( $product->get_name() )
				)
			);
		}
	}

	/**
	 * Whether a product's own gift length, or the one given, is something other than one
	 * billing period of its plan while it has no gift price.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param mixed       $length  Gift length, or null for the product's own.
	 * @param mixed       $period  Gift length period, or null for the product's own.
	 * @return bool
	 */
	private static function needs_gift_price( \WC_Product $product, $length = null, $period = null ): bool {
		if ( ! class_exists( 'WC_Subscriptions_Product' ) || null !== self::get_gift_terms( $product )['price'] ) {
			return false;
		}
		$length = (int) ( $length ?? $product->get_meta( self::PRODUCT_LENGTH ) );
		$period = (string) ( $period ?? $product->get_meta( self::PRODUCT_LENGTH_PERIOD ) );
		if ( $length <= 0 || ! in_array( $period, self::LENGTH_PERIODS, true ) ) {
			return false;
		}
		$plan_period   = (string) \WC_Subscriptions_Product::get_period( $product );
		$plan_interval = max( 1, (int) \WC_Subscriptions_Product::get_interval( $product ) );
		return self::get_length_in_months( $period, $length ) !== self::get_length_in_months( $plan_period, $plan_interval )
			|| ( null === self::get_length_in_months( $period, $length ) && [ $period, $length ] !== [ $plan_period, $plan_interval ] );
	}

	/**
	 * A length in months, so 12 months and 1 year compare equal, or null for days and weeks.
	 *
	 * @param string $period   Period.
	 * @param int    $interval Number of periods.
	 * @return int|null
	 */
	private static function get_length_in_months( string $period, int $interval ): ?int {
		if ( 'year' === $period ) {
			return 12 * $interval;
		}
		return 'month' === $period ? $interval : null;
	}

	/**
	 * What a gift of a product sells for and how long it lasts, as the publisher set them
	 * on the variation or else its plan. A null price is the plan's own price; without a
	 * gift length, the gift lasts one billing period.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array{price: ?float, interval: int, period: string, message: string, gift_only: bool}
	 */
	public static function get_gift_terms( \WC_Product $product ): array {
		$parent     = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : null;
		$candidates = array_filter( [ $product, $parent ] );
		$terms      = [
			'price'     => null,
			'interval'  => 0,
			'period'    => '',
			'message'   => '',
			'gift_only' => self::is_gift_only( $product ),
		];
		foreach ( $candidates as $candidate ) {
			$price = $candidate->get_meta( self::PRODUCT_PRICE );
			if ( null === $terms['price'] && is_numeric( $price ) && (float) $price > 0 ) {
				$terms['price'] = (float) $price;
			}
			$length = (int) $candidate->get_meta( self::PRODUCT_LENGTH );
			$period = (string) $candidate->get_meta( self::PRODUCT_LENGTH_PERIOD );
			if ( ! $terms['interval'] && $length > 0 && in_array( $period, self::LENGTH_PERIODS, true ) ) {
				$terms['interval'] = min( self::LENGTH_MAX, $length );
				$terms['period']   = $period;
			}
			$message = trim( (string) $candidate->get_meta( self::PRODUCT_EMAIL_MESSAGE ) );
			if ( '' === $terms['message'] && '' !== $message ) {
				$terms['message'] = $message;
			}
		}
		if ( ! $terms['interval'] ) {
			$terms['interval'] = class_exists( 'WC_Subscriptions_Product' ) ? max( 1, (int) \WC_Subscriptions_Product::get_interval( $product ) ) : 1;
			$terms['period']   = class_exists( 'WC_Subscriptions_Product' ) ? (string) \WC_Subscriptions_Product::get_period( $product ) : 'month';
		}
		return $terms;
	}

	/**
	 * Whether a plan is sold only as a gift. A variation follows its plan.
	 *
	 * @param \WC_Product|int $product Product, variation or ID.
	 * @return bool
	 */
	public static function is_gift_only( $product ): bool {
		$product = $product instanceof \WC_Product ? $product : \wc_get_product( $product );
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		$parent = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : $product;
		return $parent instanceof \WC_Product && 'yes' === $parent->get_meta( self::PRODUCT_GIFT_ONLY );
	}

	/**
	 * Keep a gift-only plan out of the shop, search results and related products, whatever
	 * its catalog visibility.
	 *
	 * @param bool $visible    Whether the product is visible.
	 * @param int  $product_id Product ID.
	 * @return bool
	 */
	public static function hide_gift_only_product( $visible, $product_id ) {
		return $visible && self::is_gift_only( (int) $product_id ) ? false : $visible;
	}

	/**
	 * Keep a gift-only plan out of every catalog that queries products rather than asking
	 * each one whether it's visible, such as the product blocks and the Store API: it gets
	 * the visibility terms of a hidden product. WooCommerce reads a product's catalog
	 * visibility back from those terms, so the visibility the plan had is kept aside and
	 * put back once it stops being gift-only. Runs after WooCommerce sets a product's
	 * visibility terms, which replaces them.
	 *
	 * @param \WC_Product|int $product Product or ID.
	 */
	public static function sync_gift_only_visibility( $product ): void {
		$product = $product instanceof \WC_Product ? $product : \wc_get_product( $product );
		if ( ! $product instanceof \WC_Product || $product->get_parent_id() || ! \taxonomy_exists( 'product_visibility' ) ) {
			return;
		}
		$gift_only = self::is_gift_only( $product );
		$kept      = (string) \get_post_meta( $product->get_id(), self::PRODUCT_KEPT_VISIBILITY, true );
		if ( $gift_only && '' === $kept ) {
			\update_post_meta( $product->get_id(), self::PRODUCT_KEPT_VISIBILITY, $product->get_catalog_visibility( 'edit' ) );
		} elseif ( ! $gift_only && '' !== $kept ) {
			\delete_post_meta( $product->get_id(), self::PRODUCT_KEPT_VISIBILITY );
			$product->set_catalog_visibility( $kept );
		}
		$hidden        = [ 'exclude-from-catalog', 'exclude-from-search' ];
		$by_visibility = [
			'hidden'  => $hidden,
			'catalog' => [ 'exclude-from-search' ],
			'search'  => [ 'exclude-from-catalog' ],
		];
		$required      = $gift_only ? $hidden : ( $by_visibility[ $product->get_catalog_visibility( 'edit' ) ] ?? [] );
		$current       = \wp_get_object_terms( $product->get_id(), 'product_visibility', [ 'fields' => 'slugs' ] );
		$current       = is_array( $current ) ? array_intersect( $hidden, $current ) : [];
		$add           = array_diff( $required, $current );
		$remove        = array_diff( $current, $required );
		if ( $add ) {
			\wp_add_object_terms( $product->get_id(), array_values( $add ), 'product_visibility' );
		}
		if ( $remove ) {
			\wp_remove_object_terms( $product->get_id(), array_values( $remove ), 'product_visibility' );
		}
	}

	/**
	 * Refuse a gift-only plan added to the cart from the shop, unless it is added as a gift.
	 *
	 * @param bool $passed       Whether the product can be added.
	 * @param int  $product_id   Product ID.
	 * @param int  $quantity     Quantity.
	 * @param int  $variation_id Variation ID, or 0.
	 * @return bool
	 */
	public static function refuse_gift_only_purchase( $passed, $product_id, $quantity = 1, $variation_id = 0 ) {
		if ( ! $passed || ! self::is_gift_only( (int) $product_id ) ) {
			return $passed;
		}
		$requested = isset( $_GET[ self::CART_ITEM_KEY ] ) && absint( $_GET[ self::CART_ITEM_KEY ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether a gift was asked for; checkout checks the gift.
		if ( $requested && self::is_enabled() && self::is_giftable_product( $variation_id ? (int) $variation_id : (int) $product_id ) ) {
			return $passed;
		}
		if ( function_exists( 'wc_add_notice' ) ) {
			\wc_add_notice( self::get_gift_only_notice(), 'error' );
		}
		return false;
	}

	/**
	 * What a reader is told when they try to buy a gift-only plan for themselves.
	 *
	 * @return string
	 */
	private static function get_gift_only_notice(): string {
		return __( 'This plan can only be given as a gift. Remove it from your cart to continue.', 'newspack-plugin' );
	}

	/**
	 * Whether a subscription is a gift bought through this feature.
	 *
	 * @param \WC_Subscription|mixed $subscription Subscription.
	 * @return bool
	 */
	public static function is_gift( $subscription ): bool {
		return $subscription instanceof \WC_Subscription && (bool) $subscription->get_meta( self::META_GIFT );
	}

	/**
	 * Whether a gift hasn't been started by its recipient, delivered to them or not. Until
	 * it starts, nothing about it reaches the recipient's contact in the ESP, where a
	 * campaign could spoil a gift that's still a surprise.
	 *
	 * @param \WC_Subscription|mixed $subscription Subscription.
	 * @return bool
	 */
	public static function is_unstarted( $subscription ): bool {
		return self::is_gift( $subscription ) && ! $subscription->get_meta( self::META_OPENED );
	}

	/**
	 * Whether a gift's giver canceled it before it was opened. Its recipient never sees it.
	 *
	 * @param \WC_Subscription|mixed $subscription Subscription.
	 * @return bool
	 */
	public static function is_canceled_by_giver( $subscription ): bool {
		return self::is_gift( $subscription ) && $subscription->get_meta( self::META_CANCELLED ) && ! $subscription->get_meta( self::META_OPENED );
	}

	/**
	 * Whether a gift was canceled before it was ever paid for, because its order wasn't
	 * paid in time or was canceled. It never reached its recipient.
	 *
	 * @param \WC_Subscription|mixed $subscription Subscription.
	 * @return bool
	 */
	public static function is_canceled_unpaid( $subscription ): bool {
		if ( ! self::is_gift( $subscription ) || $subscription->get_meta( self::META_PAID ) || $subscription->get_meta( self::META_OPENED ) ) {
			return false;
		}
		if ( $subscription->get_meta( self::META_UNPAID_CANCELLED ) ) {
			return true;
		}
		$order = $subscription->get_parent();
		return $order && $order->has_status( 'cancelled' );
	}

	/**
	 * When a gift was canceled, by its giver or for not being paid, or 0.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return int
	 */
	public static function get_canceled_time( \WC_Subscription $subscription ): int {
		return (int) ( $subscription->get_meta( self::META_CANCELLED ) ? $subscription->get_meta( self::META_CANCELLED ) : $subscription->get_meta( self::META_UNPAID_CANCELLED ) );
	}

	/**
	 * Whether a gift is paid for and waiting for its recipient to open it. A
	 * gift whose order was refunded, or is no longer paid, can't be opened.
	 *
	 * @param \WC_Subscription|mixed $subscription Subscription.
	 * @return bool
	 */
	public static function is_waiting( $subscription ): bool {
		if ( ! self::is_gift( $subscription )
			|| ! $subscription->has_status( 'pending' )
			|| ! $subscription->get_meta( self::META_PAID )
			|| $subscription->get_meta( self::META_OPENED ) ) {
			return false;
		}
		$order = $subscription->get_parent();
		return $order && $order->has_status( \wc_get_is_paid_statuses() );
	}

	/**
	 * The state of a gift as its giver sees it: `unpaid`, `sent`, `active` (opened),
	 * `suspended` (opened, then put on hold), `canceled` (canceled by its giver before it
	 * was opened) or `ended`. Besides the state, the giver sees only when an opened gift
	 * started and when it ends or ended, never anything else about the recipient's account.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_giver_state( \WC_Subscription $subscription ): string {
		if ( self::is_canceled_by_giver( $subscription ) || self::is_canceled_unpaid( $subscription ) ) {
			return 'canceled';
		}
		if ( ! $subscription->get_meta( self::META_OPENED ) && $subscription->has_status( 'pending' ) ) {
			$order = $subscription->get_parent();
			if ( $order && ( $order->has_status( [ 'refunded', 'cancelled' ] ) || ( $order->has_status( 'failed' ) && ! $order->needs_payment() ) ) ) {
				return 'ended';
			}
			return $order && $subscription->get_meta( self::META_PAID ) && $order->has_status( \wc_get_is_paid_statuses() ) ? 'sent' : 'unpaid';
		}
		if ( $subscription->has_status( 'on-hold' ) ) {
			return 'suspended';
		}
		if ( $subscription->has_status( [ 'active', 'pending-cancel' ] ) ) {
			return 'active';
		}
		return 'ended';
	}

	/**
	 * Color of a gift's state, as a `newspack-ui__status` or `newspack-ui__badge` modifier:
	 * an opened gift reads as success and an unpaid one as a warning. A suspended gift is a
	 * warning for the recipient, who has lost access, as their own on-hold subscriptions
	 * are; for the giver it is still opened. A gift its giver sees as canceled is an error,
	 * as canceled subscriptions are elsewhere in My Account. Anything else, an ended gift
	 * included, is neutral.
	 *
	 * @param string $state     State from get_giver_state().
	 * @param bool   $for_giver Whether the giver is the one reading it.
	 * @return string Modifier, or an empty string for neutral.
	 */
	public static function get_state_modifier( string $state, bool $for_giver = true ): string {
		$modifiers = [
			'active'    => 'success',
			'unpaid'    => 'warning',
			'suspended' => 'warning',
		];
		if ( $for_giver ) {
			$modifiers['suspended'] = 'success';
			$modifiers['canceled']  = 'error';
		}
		return $modifiers[ $state ] ?? '';
	}

	/**
	 * Label of a gift's state. The giver sees whether the gift is paid for, unopened,
	 * opened or ended; an opened gift reads as opened rather than active, suspended or
	 * not, and its page gives the dates it runs between. The recipient sees whether it
	 * has started, runs, is on hold or has ended, with the on-hold label of their own
	 * subscriptions.
	 *
	 * @param string $state     State from get_giver_state().
	 * @param bool   $for_giver Whether the giver is the one reading it.
	 * @return string
	 */
	public static function get_state_label( string $state, bool $for_giver = true ): string {
		$labels = $for_giver
			? [
				'unpaid'    => __( 'Unpaid', 'newspack-plugin' ),
				'sent'      => __( 'Unopened', 'newspack-plugin' ),
				'active'    => __( 'Opened', 'newspack-plugin' ),
				'suspended' => __( 'Opened', 'newspack-plugin' ),
				'canceled'  => __( 'Canceled', 'newspack-plugin' ),
				'ended'     => __( 'Ended', 'newspack-plugin' ),
			]
			: [
				'sent'      => __( 'Not started', 'newspack-plugin' ),
				'active'    => __( 'Active', 'newspack-plugin' ),
				'suspended' => \wcs_get_subscription_status_name( 'on-hold' ),
				'ended'     => __( 'Ended', 'newspack-plugin' ),
			];
		return $labels[ $state ] ?? $labels['ended'];
	}

	/**
	 * How long a gift of a plan lasts, such as "1 month".
	 *
	 * @param string $period   Billing period: day, week, month or year.
	 * @param int    $interval Billing interval.
	 * @return string
	 */
	public static function get_length_label( string $period, int $interval ): string {
		$interval = max( 1, $interval );
		$count    = number_format_i18n( $interval );
		switch ( $period ) {
			case 'day':
				/* translators: %s: number of days. */
				return sprintf( _n( '%s day', '%s days', $interval, 'newspack-plugin' ), $count );
			case 'week':
				/* translators: %s: number of weeks. */
				return sprintf( _n( '%s week', '%s weeks', $interval, 'newspack-plugin' ), $count );
			case 'year':
				/* translators: %s: number of years. */
				return sprintf( _n( '%s year', '%s years', $interval, 'newspack-plugin' ), $count );
			default:
				/* translators: %s: number of months. */
				return sprintf( _n( '%s month', '%s months', $interval, 'newspack-plugin' ), $count );
		}
	}

	/**
	 * How long a gift of a product lasts.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function get_product_length_label( \WC_Product $product ): string {
		$terms = self::get_gift_terms( $product );
		return self::get_length_label( $terms['period'], $terms['interval'] );
	}

	/**
	 * How long a gift lasts.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_subscription_length_label( \WC_Subscription $subscription ): string {
		return self::get_length_label( (string) $subscription->get_billing_period(), (int) $subscription->get_billing_interval() );
	}

	/**
	 * Name of the plan a gift is for.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_plan_name( \WC_Subscription $subscription ): string {
		$product_id = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		$product    = $product_id ? \wc_get_product( $product_id ) : null;
		if ( $product && $product->get_parent_id() ) {
			$product = \wc_get_product( $product->get_parent_id() );
		}
		return $product ? (string) $product->get_name() : My_Account_Subscriptions::get_name( $subscription );
	}

	/**
	 * A gift's title on cards and its page, such as "Digital access, 1 month".
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_title( \WC_Subscription $subscription ): string {
		/* translators: 1: plan name, 2: how long the gift lasts, such as "1 month". */
		return sprintf( __( '%1$s, %2$s', 'newspack-plugin' ), self::get_plan_name( $subscription ), self::get_subscription_length_label( $subscription ) );
	}

	/**
	 * What a gift buys, such as "1 month of Digital access".
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_description( \WC_Subscription $subscription ): string {
		/* translators: 1: how long the gift lasts, such as "1 month", 2: plan name. */
		return sprintf( __( '%1$s of %2$s', 'newspack-plugin' ), self::get_subscription_length_label( $subscription ), self::get_plan_name( $subscription ) );
	}

	/**
	 * Email address to send the gift to: its recipient's account address.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_recipient_email( \WC_Subscription $subscription ): string {
		$recipient_id = WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription );
		$user         = $recipient_id ? \get_userdata( $recipient_id ) : null;
		return $user ? (string) $user->user_email : (string) $subscription->get_meta( '_recipient_user_email_address' );
	}

	/**
	 * Email address the giver sent the gift to, as they entered it. The giver
	 * only ever sees this one, never the address the recipient's account
	 * has now.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_gift_email( \WC_Subscription $subscription ): string {
		$email = (string) $subscription->get_meta( self::META_RECIPIENT_EMAIL );
		if ( '' === $email ) {
			$email = (string) $subscription->get_meta( '_recipient_user_email_address' );
		}
		return $email;
	}

	/**
	 * Name the giver gave the recipient, falling back to their email address.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_recipient_name( \WC_Subscription $subscription ): string {
		$name = trim( self::get_entered_first_name( $subscription ) . ' ' . self::get_entered_last_name( $subscription ) );
		return '' !== $name ? $name : self::get_gift_email( $subscription );
	}

	/**
	 * First name of the recipient, for copy that addresses them by name.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_recipient_first_name( \WC_Subscription $subscription ): string {
		$first_name = self::get_entered_first_name( $subscription );
		return '' !== $first_name ? $first_name : self::get_first_word( self::get_recipient_name( $subscription ) );
	}

	/**
	 * First name the giver entered for the recipient. A gift bought when checkout asked
	 * for one full name gives its first word.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string Empty when the giver entered no name.
	 */
	private static function get_entered_first_name( \WC_Subscription $subscription ): string {
		$first_name = trim( (string) $subscription->get_meta( self::META_RECIPIENT_FIRST ) );
		if ( '' !== $first_name || '' !== trim( (string) $subscription->get_meta( self::META_RECIPIENT_LAST ) ) ) {
			return $first_name;
		}
		return self::split_full_name( (string) $subscription->get_meta( self::META_RECIPIENT_NAME ) )[0];
	}

	/**
	 * Last name the giver entered for the recipient. A gift bought when checkout asked
	 * for one full name gives what follows its first word.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string Empty when the giver entered no last name.
	 */
	private static function get_entered_last_name( \WC_Subscription $subscription ): string {
		$last_name = trim( (string) $subscription->get_meta( self::META_RECIPIENT_LAST ) );
		if ( '' !== $last_name || '' !== trim( (string) $subscription->get_meta( self::META_RECIPIENT_FIRST ) ) ) {
			return $last_name;
		}
		return self::split_full_name( (string) $subscription->get_meta( self::META_RECIPIENT_NAME ) )[1];
	}

	/**
	 * A full name split at its first space, as Reader_Activation::canonize_user_data() does.
	 *
	 * @param string $name Full name.
	 * @return array{0: string, 1: string} First and last name.
	 */
	private static function split_full_name( string $name ): array {
		$parts = preg_split( '/\s+/', trim( $name ), 2 );
		return [ (string) ( $parts[0] ?? '' ), (string) ( $parts[1] ?? '' ) ];
	}

	/**
	 * Name of the reader who bought a gift.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_giver_name( \WC_Subscription $subscription ): string {
		$record = Gift_Group_Subscriptions::get_giver_record( $subscription );
		$name   = $record ? trim( $record->get_billing_first_name() . ' ' . $record->get_billing_last_name() ) : '';
		$user   = self::is_buyer_deleted( $subscription ) ? false : \get_userdata( Gift_Group_Subscriptions::get_giver_id( $subscription ) );
		if ( '' === $name && $user ) {
			$name = trim( (string) $user->display_name );
		}
		if ( '' !== $name ) {
			return $name;
		}
		return self::is_buyer_deleted( $subscription ) || ! $record ? _x( 'someone', 'name of a gift giver whose account no longer exists', 'newspack-plugin' ) : (string) $record->get_billing_email();
	}

	/**
	 * Whether the reader who bought a gift deleted their account.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function is_buyer_deleted( \WC_Subscription $subscription ): bool {
		$customer_id = Gift_Group_Subscriptions::get_giver_id( $subscription );
		return (bool) $subscription->get_meta( self::META_BUYER_DELETED ) || ( $customer_id && ! \get_userdata( $customer_id ) );
	}

	/**
	 * First word of a name, or the whole string when it has none.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function get_first_word( string $name ): string {
		if ( false !== strpos( $name, '@' ) ) {
			return $name;
		}
		$parts = preg_split( '/\s+/', trim( $name ) );
		return $parts && '' !== $parts[0] ? $parts[0] : $name;
	}

	/**
	 * Gifts a reader bought for someone else.
	 *
	 * @param int $user_id Reader.
	 * @return \WC_Subscription[]
	 */
	public static function get_given_gifts( int $user_id ): array {
		if ( ! $user_id || ! function_exists( 'wcs_get_subscriptions' ) ) {
			return [];
		}
		$cache_key = 'given_' . $user_id;
		if ( isset( self::$gifts_cache[ $cache_key ] ) ) {
			return self::$gifts_cache[ $cache_key ];
		}
		$gifts = (array) \wcs_get_subscriptions(
			[
				'customer_id'            => $user_id,
				'subscriptions_per_page' => -1,
				'subscription_status'    => 'any',
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::META_GIFT,
						'value' => '1',
					],
				],
			]
		);
		$handed_over = Gift_Group_Subscriptions::get_handed_over_gifts( $user_id );
		if ( $handed_over ) {
			$gifts += $handed_over;
			krsort( $gifts );
		}
		self::$gifts_cache[ $cache_key ] = array_values(
			array_filter(
				$gifts,
				function ( $subscription ) use ( $user_id ) {
					return self::is_gift( $subscription ) && WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) !== $user_id;
				}
			)
		);
		return self::$gifts_cache[ $cache_key ];
	}

	/**
	 * Gifts a reader received, leaving out any their giver canceled before they opened it.
	 *
	 * @param int $user_id Reader.
	 * @return \WC_Subscription[]
	 */
	public static function get_received_gifts( int $user_id ): array {
		if ( ! $user_id || ! function_exists( 'wcs_get_subscriptions' ) ) {
			return [];
		}
		$cache_key = 'received_' . $user_id;
		if ( isset( self::$gifts_cache[ $cache_key ] ) ) {
			return self::$gifts_cache[ $cache_key ];
		}
		$gifts = \wcs_get_subscriptions(
			[
				'subscriptions_per_page' => -1,
				'subscription_status'    => 'any',
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => '_recipient_user',
						'value' => (string) $user_id,
					],
					[
						'key'   => self::META_GIFT,
						'value' => '1',
					],
				],
			]
		);
		$gifts = array_values(
			array_filter(
				$gifts,
				function ( $subscription ) {
					return self::is_gift( $subscription ) && ! self::is_canceled_by_giver( $subscription );
				}
			)
		);
		usort(
			$gifts,
			function ( $a, $b ) {
				return $a->get_id() <=> $b->get_id();
			}
		);
		self::$gifts_cache[ $cache_key ] = $gifts;
		return $gifts;
	}

	/**
	 * Forget the gifts looked up this request, after one is bought or changes
	 * state. WooCommerce Subscriptions loads a new object on each lookup, so
	 * the cached ones would still show the old state.
	 */
	public static function flush_cache(): void {
		self::$gifts_cache = [];
	}

	/**
	 * Gifts waiting for a reader to open them, oldest first. A gift that hasn't reached them
	 * yet isn't among them, so it isn't spoiled before its send date or before its giver
	 * hands it over.
	 *
	 * @param int $user_id Reader.
	 * @return \WC_Subscription[]
	 */
	public static function get_waiting_gifts( int $user_id ): array {
		return array_values(
			array_filter(
				self::get_received_gifts( $user_id ),
				function ( $subscription ) {
					return self::is_waiting( $subscription ) && self::is_delivered( $subscription );
				}
			)
		);
	}

	/**
	 * Whether the reader is the recipient of a gift.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      Reader.
	 * @return bool
	 */
	public static function is_recipient( \WC_Subscription $subscription, int $user_id ): bool {
		return $user_id && self::is_gift( $subscription ) && WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) === $user_id;
	}

	/**
	 * Whether the reader bought a gift for someone else.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      Reader.
	 * @return bool
	 */
	public static function is_giver( \WC_Subscription $subscription, int $user_id ): bool {
		return $user_id && self::is_gift( $subscription ) && Gift_Group_Subscriptions::get_giver_id( $subscription ) === $user_id && ! self::is_recipient( $subscription, $user_id );
	}

	/**
	 * Whether a reader already has a subscription that gives access, other than
	 * a donation. A waiting gift never counts, since it is still pending.
	 *
	 * @param int $user_id Reader.
	 * @return bool
	 */
	public static function user_has_access( int $user_id ): bool {
		foreach ( WooCommerce_Connection::get_active_subscriptions_for_user( $user_id ) as $subscription_id ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( $subscription && ! My_Account_Donations::is_donation_subscription( $subscription ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a gift's recipient can subscribe to as their gift runs out: from a couple of weeks
	 * before it ends, and once it has ended. It offers the gift's own plan, or the primary
	 * product when that plan can't be bought, and nothing to a recipient who already pays
	 * for either.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      Reader.
	 * @return array{product: \WC_Product, end: int, ended: bool, coupon: \WC_Coupon|null}|null
	 */
	public static function get_subscribe_offer( \WC_Subscription $subscription, int $user_id ): ?array {
		if ( ! self::is_recipient( $subscription, $user_id ) || ! $subscription->get_meta( self::META_OPENED ) ) {
			return null;
		}
		$ended = ! $subscription->has_status( [ 'active', 'pending-cancel', 'on-hold' ] );
		$end   = $ended ? My_Account_Subscriptions::get_end_timestamp( $subscription ) : (int) $subscription->get_time( 'end' );
		if ( ! $ended && ( ! $end || $end - time() > self::OFFER_DAYS * DAY_IN_SECONDS ) ) {
			return null;
		}
		$product = self::get_subscribe_product( $subscription );
		if ( ! $product ) {
			return null;
		}
		$plan_id = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		$plan    = $plan_id ? \wc_get_product( $plan_id ) : null;
		if ( self::has_own_subscription( $user_id, array_filter( [ $plan, $product ] ) ) ) {
			return null;
		}
		return [
			'product' => $product,
			'end'     => $end,
			'ended'   => $ended,
			'coupon'  => self::get_offer_coupon( $product, $user_id ),
		];
	}

	/**
	 * The plan a gift's recipient can subscribe to: the gift's own, or the primary product
	 * when the gift's plan can't be bought.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return \WC_Product|null
	 */
	public static function get_subscribe_product( \WC_Subscription $subscription ): ?\WC_Product {
		$plan_id    = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		$candidates = [
			$plan_id ? \wc_get_product( $plan_id ) : null,
			Subscriptions_Tiers::get_primary_subscription_tier_product(),
		];
		foreach ( $candidates as $product ) {
			if ( $product instanceof \WC_Product && self::can_subscribe_to( $product ) ) {
				return $product;
			}
		}
		return null;
	}

	/**
	 * Whether a reader can buy a product as their own subscription: a published, purchasable
	 * subscription that isn't a donation or sold only as a gift.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	private static function can_subscribe_to( \WC_Product $product ): bool {
		if ( ! class_exists( 'WC_Subscriptions_Product' ) || ! \WC_Subscriptions_Product::is_subscription( $product ) ) {
			return false;
		}
		$parent = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : $product;
		return $parent
			&& 'publish' === $parent->get_status()
			&& ! Donations::is_donation_product( $parent->get_id() )
			&& ! self::is_gift_only( $product )
			&& $product->is_purchasable();
	}

	/**
	 * Whether a reader pays for a running subscription of their own to one of the products.
	 * Gifts don't count, whoever bought them.
	 *
	 * @param int           $user_id  Reader.
	 * @param \WC_Product[] $products Products, or their variations.
	 * @return bool
	 */
	public static function has_own_subscription( int $user_id, array $products ): bool {
		$ids = [];
		foreach ( $products as $product ) {
			$ids[] = (int) $product->get_id();
			$ids[] = (int) $product->get_parent_id();
		}
		$ids = array_filter( $ids );
		if ( ! $user_id || ! $ids || ! function_exists( 'wcs_get_users_subscriptions' ) ) {
			return false;
		}
		foreach ( \wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			if ( self::is_gift( $subscription ) || (int) $subscription->get_customer_id() !== $user_id || ! $subscription->has_status( [ 'active', 'pending-cancel' ] ) ) {
				continue;
			}
			foreach ( $subscription->get_items() as $item ) {
				if ( array_intersect( [ (int) $item->get_product_id(), (int) $item->get_variation_id() ], $ids ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Where the button that offers a gift's recipient a subscription goes: the modal
	 * checkout for the product, with the offer's coupon when there is one.
	 *
	 * @param \WC_Product     $product Product.
	 * @param \WC_Coupon|null $coupon  Coupon to apply.
	 * @return string
	 */
	public static function get_subscribe_url( \WC_Product $product, ?\WC_Coupon $coupon = null ): string {
		$args = [
			'newspack_checkout' => 1,
			'product_id'        => $product->get_id(),
		];
		if ( $coupon ) {
			$args['coupon'] = rawurlencode( $coupon->get_code() );
		}
		return \add_query_arg( $args, \home_url( '/' ) );
	}

	/**
	 * Mark a cart item added with the gift field, from the gift plan picker or a gift
	 * Checkout Button, as a gift.
	 *
	 * @param array $cart_item_data Cart item data.
	 * @param int   $product_id     Product ID.
	 * @param int   $variation_id   Variation ID, or 0.
	 * @return array
	 */
	public static function add_cart_item_data( $cart_item_data, $product_id, $variation_id = 0 ) {
		$requested = isset( $_GET[ self::CART_ITEM_KEY ] ) && absint( $_GET[ self::CART_ITEM_KEY ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only flags the cart item; checkout checks the gift.
		if ( $requested && self::is_enabled() ) {
			if ( self::is_giftable_product( $variation_id ? (int) $variation_id : (int) $product_id ) ) {
				$cart_item_data[ self::CART_ITEM_KEY ] = 1;
			}
		}
		return $cart_item_data;
	}

	/**
	 * Sell a cart item bought as a gift on the plan's gift terms. The gift has no free
	 * trial and none of the plan's own fixed length, since it ends when activate() says, its billing period is the gift length, so the subscription carries how long
	 * the gift lasts, and a gift price replaces the plan's price and any sign-up fee. Only
	 * the cart's copy of the plan changes.
	 *
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public static function apply_gift_terms( $cart_item ) {
		if ( ! is_array( $cart_item ) || empty( $cart_item[ self::CART_ITEM_KEY ] ) || ! ( $cart_item['data'] ?? null ) instanceof \WC_Product ) {
			return $cart_item;
		}
		$product = $cart_item['data'];
		$terms   = self::get_gift_terms( $product );
		$product->update_meta_data( '_subscription_trial_length', 0 );
		$product->update_meta_data( '_subscription_length', 0 );
		$product->update_meta_data( '_subscription_period', $terms['period'] );
		$product->update_meta_data( '_subscription_period_interval', $terms['interval'] );
		if ( null !== $terms['price'] ) {
			$product->set_price( $terms['price'] );
			$product->update_meta_data( '_subscription_price', $terms['price'] );
			$product->update_meta_data( '_subscription_sign_up_fee', 0 );
		}
		return $cart_item;
	}

	/**
	 * The plan's own terms, back on a cart item that is no longer a gift.
	 *
	 * @param array $cart_item Cart item.
	 */
	private static function restore_plan_terms( array $cart_item ): void {
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof \WC_Product || ! class_exists( 'WC_Subscriptions_Product' ) ) {
			return;
		}
		$plan = \wc_get_product( $product->get_id() );
		if ( ! $plan instanceof \WC_Product ) {
			$product->update_meta_data( '_subscription_trial_length', 0 );
			return;
		}
		$product->update_meta_data( '_subscription_trial_length', \WC_Subscriptions_Product::get_trial_length( $plan ) );
		$product->update_meta_data( '_subscription_length', \WC_Subscriptions_Product::get_length( $plan ) );
		$product->update_meta_data( '_subscription_period', \WC_Subscriptions_Product::get_period( $plan ) );
		$product->update_meta_data( '_subscription_period_interval', \WC_Subscriptions_Product::get_interval( $plan ) );
		if ( null !== self::get_gift_terms( $plan )['price'] ) {
			$product->set_price( $plan->get_price( 'edit' ) );
			$product->update_meta_data( '_subscription_price', $plan->get_meta( '_subscription_price' ) );
			$product->update_meta_data( '_subscription_sign_up_fee', $plan->get_meta( '_subscription_sign_up_fee' ) );
		}
	}

	/**
	 * The cart item bought as a gift, if the cart holds one.
	 *
	 * @return array|null
	 */
	public static function get_cart_gift_item(): ?array {
		if ( ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return null;
		}
		foreach ( \WC()->cart->get_cart() as $cart_item ) {
			if ( ! empty( $cart_item[ self::CART_ITEM_KEY ] ) || ! empty( $cart_item['wcsg_gift_recipients_email'] ) ) {
				return $cart_item;
			}
		}
		return null;
	}

	/**
	 * Whether the cart is in gift mode: its one item is bought as a gift, from the gift
	 * plan picker, a gift Checkout Button or the "This is a gift" checkbox.
	 *
	 * @return bool
	 */
	public static function is_gift_cart(): bool {
		$item = self::get_cart_gift_item();
		return $item && ! empty( $item[ self::CART_ITEM_KEY ] ) && self::is_enabled();
	}

	/**
	 * Whether the cart is in gift mode because the reader ticked the gifting
	 * extension's "This is a gift" checkbox, rather than through the gift plan picker.
	 *
	 * @return bool
	 */
	public static function is_checkbox_gift_cart(): bool {
		$item = self::get_cart_gift_item();
		return self::is_gift_cart() && ! empty( $item[ self::CART_ITEM_CHECKBOX ] );
	}

	/**
	 * Turn the cart's one item into a gift, or back, from the "This is a gift" checkbox.
	 * Only a plan that can be given becomes a gift, and only a gift made with the
	 * checkbox can be turned back, so a gift from the plan picker, or of a plan sold
	 * only as a gift, stays one.
	 *
	 * @param bool $gift Whether the item becomes a gift.
	 * @return bool Whether the cart now matches the request.
	 */
	public static function set_cart_gift( bool $gift ): bool {
		if ( ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return false;
		}
		$items = \WC()->cart->get_cart();
		if ( 1 !== count( $items ) ) {
			return false;
		}
		$key  = array_key_first( $items );
		$item = $items[ $key ];
		if ( isset( $item['subscription_renewal'] ) || isset( $item['subscription_resubscribe'] ) || isset( $item['subscription_switch'] ) ) {
			return false;
		}
		if ( $gift ) {
			$product_id = ! empty( $item['variation_id'] ) ? (int) $item['variation_id'] : (int) ( $item['product_id'] ?? 0 );
			if ( ! self::is_enabled() || ! self::is_giftable_product( $product_id ) ) {
				return false;
			}
			\WC()->cart->cart_contents[ $key ][ self::CART_ITEM_KEY ]      = 1;
			\WC()->cart->cart_contents[ $key ][ self::CART_ITEM_CHECKBOX ] = 1;
			self::apply_gift_terms( \WC()->cart->cart_contents[ $key ] );
		} else {
			if ( ! empty( $item[ self::CART_ITEM_KEY ] ) && empty( $item[ self::CART_ITEM_CHECKBOX ] ) ) {
				return false;
			}
			if ( self::is_gift_only( ! empty( $item['variation_id'] ) ? (int) $item['variation_id'] : (int) ( $item['product_id'] ?? 0 ) ) ) {
				return false;
			}
			unset(
				\WC()->cart->cart_contents[ $key ][ self::CART_ITEM_KEY ],
				\WC()->cart->cart_contents[ $key ][ self::CART_ITEM_CHECKBOX ],
				\WC()->cart->cart_contents[ $key ]['wcsg_gift_recipients_email']
			);
			self::restore_plan_terms( \WC()->cart->cart_contents[ $key ] );
		}
		if ( method_exists( \WC()->cart, 'set_session' ) ) {
			\WC()->cart->set_session();
		}
		self::clear_saved_recipient();
		return true;
	}

	/**
	 * The gift bought in an order, if it holds one.
	 *
	 * @param \WC_Order|int $order Order or order ID.
	 * @return \WC_Subscription|null
	 */
	public static function get_order_gift( $order ): ?\WC_Subscription {
		if ( ! $order || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return null;
		}
		foreach ( \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] ) as $subscription ) {
			if ( self::is_gift( $subscription ) ) {
				return $subscription;
			}
		}
		return null;
	}

	/**
	 * On the invoice for a gift, name the line item as a gift and say who it's for, as
	 * the giver entered them at checkout.
	 *
	 * @param string[]       $lines Lines for the line item.
	 * @param \WC_Order_Item $item  Line item.
	 * @param \WC_Order      $order Order.
	 * @return string[]
	 */
	public static function filter_invoice_item_lines( $lines, $item, $order ) {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $item->get_meta( self::META_GIFT ) ) {
			return $lines;
		}
		$gift = self::get_order_gift( $order );
		if ( ! $gift ) {
			return $lines;
		}
		return [
			/* translators: %s: what the gift is, such as "Digital access, 1 year". */
			sprintf( __( 'Gift: %s', 'newspack-plugin' ), self::get_title( $gift ) ),
			/* translators: %s: name or email address of the person the gift is for, as the giver entered it. */
			sprintf( __( 'For %s', 'newspack-plugin' ), html_entity_decode( self::get_recipient_name( $gift ), ENT_QUOTES, 'UTF-8' ) ),
		];
	}

	/**
	 * A gift is bought on its own, and only while its plan can still be given. A plan sold
	 * only as a gift is bought as nothing else, though an earlier subscription to it renews. Through the
	 * Store API, which express checkout uses, only once the checkout's recipient step has
	 * passed, since that request never sends who the gift is for. Runs for the classic and
	 * the block checkout.
	 */
	public static function check_cart_items(): void {
		if ( ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return;
		}
		if ( self::has_extension_gift_in_cart() ) {
			\wc_add_notice( __( 'This gift can’t be bought this way. Remove it from your cart, then add it again.', 'newspack-plugin' ), 'error' );
		}
		foreach ( \WC()->cart->get_cart() as $cart_item ) {
			if ( empty( $cart_item[ self::CART_ITEM_KEY ] ) && ! isset( $cart_item['subscription_renewal'] ) && self::is_gift_only( ! empty( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : (int) ( $cart_item['product_id'] ?? 0 ) ) ) {
				\wc_add_notice( self::get_gift_only_notice(), 'error' );
				break;
			}
		}
		$item     = null;
		$item_key = '';
		foreach ( \WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( ! empty( $cart_item[ self::CART_ITEM_KEY ] ) ) {
				$item     = $cart_item;
				$item_key = (string) $cart_item_key;
				break;
			}
		}
		if ( ! $item ) {
			return;
		}
		if ( ! self::is_enabled() || ! self::is_giftable_product( $item['variation_id'] ? $item['variation_id'] : $item['product_id'] ) ) {
			\wc_add_notice( __( 'This plan can’t be given as a gift anymore. Choose another plan.', 'newspack-plugin' ), 'error' );
			return;
		}
		if ( 1 < count( \WC()->cart->get_cart() ) ) {
			\wc_add_notice( __( 'Buy a gift on its own. Remove the other items from your cart, then try again.', 'newspack-plugin' ), 'error' );
		}
		if ( self::is_store_api_checkout_request() ) {
			self::check_store_api_gift( $item_key );
		}
	}

	/**
	 * A free gift needs no card. WooCommerce Subscriptions asks for one at $0 to charge
	 * later renewals, but a gift never renews.
	 *
	 * @param bool          $needs_payment Whether the cart needs payment.
	 * @param \WC_Cart|null $cart          Cart.
	 * @return bool
	 */
	public static function free_gift_needs_no_payment( $needs_payment, $cart = null ) {
		if ( ! $needs_payment || ! $cart || 0 < (float) $cart->get_total( 'edit' ) || ! self::is_gift_cart() ) {
			return $needs_payment;
		}
		return false;
	}

	/**
	 * Whether the REST request being served places an order through the Store API, which
	 * express checkout does. The Store API's cart routes, which the Cart block and mini-cart
	 * read, don't, and neither does updating the checkout's totals.
	 *
	 * @return bool
	 */
	private static function is_store_api_checkout_request(): bool {
		return self::$placing_store_api_order;
	}

	/**
	 * Note whether the REST request about to be served places an order through the Store
	 * API. Each request in a Store API batch comes through here with its own route, so a
	 * checkout sent in a batch is caught too.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function note_store_api_order_request( $response, $handler, $request ) {
		$is_post = $request instanceof \WP_REST_Request && 'POST' === strtoupper( $request->get_method() );

		self::$placing_store_api_order = $is_post && (bool) preg_match( '#^/wc/store(/v\d+)?/checkout/?$#i', $request->get_route() );
		self::$placing_shipped_gift    = false;
		if ( $is_post && preg_match( '#^/wc/store(/v\d+)?/checkout/(\d+)/?$#i', $request->get_route(), $matches ) ) {
			self::keep_delivery_address( $request, (int) $matches[2] );
		}
		return $response;
	}

	/**
	 * Keep the delivery address of a gift's order paid late with a wallet, which sends its own.
	 *
	 * @param \WP_REST_Request $request  Request that pays the order.
	 * @param int              $order_id Order ID.
	 */
	private static function keep_delivery_address( \WP_REST_Request $request, int $order_id ): void {
		$order   = self::get_order_gift( $order_id ) ? \wc_get_order( $order_id ) : null;
		$address = $order ? $order->get_address( 'shipping' ) : [];
		if ( empty( $address['address_1'] ) ) {
			return;
		}
		self::$placing_shipped_gift = true;
		$request->set_param( 'shipping_address', $address );
	}

	/**
	 * Forget it once the REST request is served.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public static function forget_store_api_order_request( $response ) {
		self::$placing_store_api_order = false;
		self::$placing_shipped_gift    = false;
		return $response;
	}

	/**
	 * The checks the classic checkout runs on a gift, for one bought through the Store API,
	 * which only has what the recipient step kept: who it's for, that it isn't the buyer's
	 * own address, the gift limits, and where a plan that ships goes.
	 *
	 * @param string $item_key Cart item key of the gift.
	 */
	private static function check_store_api_gift( string $item_key ): void {
		$recipient = self::get_saved_recipient();
		if ( ! $recipient ) {
			\wc_add_notice( __( 'Fill in who this gift is for first, then try again.', 'newspack-plugin' ), 'error' );
			return;
		}
		$billing_email = ! empty( \WC()->customer ) && is_callable( [ \WC()->customer, 'get_billing_email' ] ) ? (string) \WC()->customer->get_billing_email() : '';
		if ( '' !== $billing_email && 0 === strcasecmp( $billing_email, $recipient['email'] ) ) {
			\wc_add_notice( __( 'Enter someone else’s email address. You can’t send a gift to yourself.', 'newspack-plugin' ), 'error' );
			return;
		}
		$limit_error = self::get_limit_error( $recipient['email'], $billing_email, 0 >= (float) \WC()->cart->get_total( 'edit' ) );
		if ( '' !== $limit_error ) {
			\wc_add_notice( $limit_error, 'error' );
			return;
		}
		if ( \WC()->cart->needs_shipping_address() && empty( $recipient['shipping'] ) ) {
			\wc_add_notice( __( 'Fill in the delivery address first, then try again.', 'newspack-plugin' ), 'error' );
			return;
		}
		\WC()->cart->cart_contents[ $item_key ]['wcsg_gift_recipients_email'] = $recipient['email'];
	}

	/**
	 * Whether the cart holds a new gift made with the gifting extension alone, which
	 * would renew on the giver's card. While gifts are on, every new gift is one of
	 * ours. Renewals and resubscriptions of gifts made before keep their recipient.
	 *
	 * @return bool
	 */
	private static function has_extension_gift_in_cart(): bool {
		if ( ! self::is_enabled() ) {
			return false;
		}
		foreach ( \WC()->cart->get_cart() as $cart_item ) {
			if (
				! empty( $cart_item['wcsg_gift_recipients_email'] ) &&
				empty( $cart_item[ self::CART_ITEM_KEY ] ) &&
				! isset( $cart_item['subscription_renewal'] ) &&
				! isset( $cart_item['subscription_resubscribe'] ) &&
				! isset( $cart_item['subscription_switch'] )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check the gift fields at checkout.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public static function validate_checkout( $data, $errors ): void {
		if ( ! self::is_gift_cart() ) {
			return;
		}
		$fields = self::get_posted_fields();
		if ( '' === $fields['first_name'] ) {
			$errors->add( 'newspack_gift_first_name', __( 'Enter their first name.', 'newspack-plugin' ) );
		}
		if ( '' === $fields['last_name'] ) {
			$errors->add( 'newspack_gift_last_name', __( 'Enter their last name.', 'newspack-plugin' ) );
		}
		$send_date_error = self::get_send_date_error( $fields );
		if ( '' !== $send_date_error ) {
			$errors->add( 'newspack_gift_send_date', $send_date_error );
		}
		$email = isset( $_POST['wcsg_gift_recipients_email'] ) ? \sanitize_email( \wp_unslash( $_POST['wcsg_gift_recipients_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce checks the checkout nonce; sanitize_email() sanitizes it.
		$free  = 0 >= (float) \WC()->cart->get_total( 'edit' );
		$error = self::get_giver_limit_error( (string) ( $data['billing_email'] ?? '' ), $free );
		if ( '' !== $error ) {
			$errors->add( 'newspack_gift_limit', $error );
		} elseif ( '' !== $email && self::has_reached_unopened_limit( $email ) ) {
			$errors->add( 'newspack_gift_recipient_limit', self::get_unopened_limit_notice(), [ 'id' => 'wcsg_gift_recipients_email' ] );
		}
	}

	/**
	 * Check the gift limits again when a gift's unpaid order is paid from its payment page.
	 * WooCommerce charges nothing once there is an error notice.
	 *
	 * @param \WC_Order|mixed $order Order being paid.
	 */
	public static function check_late_payment( $order ): void {
		$error = self::get_late_payment_error( $order );
		if ( '' !== $error ) {
			\wc_add_notice( $error, 'error' );
		}
	}

	/**
	 * The same check for an unpaid order paid through the Store API.
	 *
	 * @param \WC_Order|mixed $order  Order being paid.
	 * @param \WP_Error       $errors Errors.
	 */
	public static function check_store_api_late_payment( $order, $errors ): void {
		if ( self::is_store_api_checkout_request() ) {
			return;
		}
		$error = self::get_late_payment_error( $order );
		if ( '' !== $error ) {
			$errors->add( 'newspack_gift_limit', $error );
		}
	}

	/**
	 * What stops a gift's unpaid order being paid now, if anything. Unpaid gifts don't count
	 * toward the limits, so the one being paid never counts against itself.
	 *
	 * @param \WC_Order|mixed $order Order being paid.
	 * @return string Error, or an empty string.
	 */
	private static function get_late_payment_error( $order ): string {
		$gift = $order instanceof \WC_Order && $order->needs_payment() ? self::get_order_gift( $order ) : null;
		if ( ! $gift ) {
			return '';
		}
		$error = self::get_limit_error( self::get_gift_email( $gift ), (string) $order->get_billing_email(), false );
		if ( '' === $error ) {
			self::count_guest_ip_gift( $gift );
		}
		return $error;
	}

	/**
	 * What stops a new gift going through for the limits on gifts, if anything.
	 *
	 * @param string $recipient_email Address the gift goes to.
	 * @param string $billing_email   Giver's billing address.
	 * @param bool   $free            Whether the gift costs nothing.
	 * @return string Error, or an empty string.
	 */
	private static function get_limit_error( string $recipient_email, string $billing_email, bool $free ): string {
		$error = self::get_giver_limit_error( $billing_email, $free );
		if ( '' === $error && self::has_reached_unopened_limit( $recipient_email ) ) {
			$error = self::get_unopened_limit_notice();
		}
		return $error;
	}

	/**
	 * Whether the giver has given as many gifts as allowed in the last 24 hours, or as many
	 * free ones when this one is free. A signed-in giver is counted by account; a signed-out
	 * one by the account with their billing address and by their IP address. Gifts whose
	 * order isn't paid, failed or was canceled don't count, so a giver can finish one they started,
	 * and one paid later counts from when it was paid.
	 *
	 * @param string $billing_email Giver's billing address.
	 * @param bool   $free          Whether the gift costs nothing.
	 * @return string Error, or an empty string.
	 */
	public static function get_giver_limit_error( string $billing_email, bool $free ): string {
		$user_id = \get_current_user_id();
		$guest   = ! $user_id;
		if ( $guest && \is_email( $billing_email ) ) {
			$user_id = (int) \email_exists( $billing_email );
		}
		$since = time() - DAY_IN_SECONDS;
		$sets  = [];
		if ( $user_id && function_exists( 'wcs_get_subscriptions' ) ) {
			$sets[] = (array) \wcs_get_subscriptions(
				[
					'customer_id'            => $user_id,
					'subscriptions_per_page' => -1,
					'subscription_status'    => 'any',
					'date_created'           => '>=' . ( $since - self::UNPAID_DAYS * DAY_IN_SECONDS ),
					'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						[
							'key'   => self::META_GIFT,
							'value' => '1',
						],
					],
				]
			);
		}
		self::$guest_ip_transient = '';
		if ( $guest ) {
			$ip = self::get_client_ip();
			if ( $ip ) {
				self::$guest_ip_transient = self::IP_TRANSIENT_PREFIX . \wp_hash( $ip, 'auth', 'sha256' );
				$sets[]                   = array_filter( array_map( 'wcs_get_subscription', array_keys( self::get_ip_gifts( self::$guest_ip_transient ) ) ) );
			}
		}
		/**
		 * Filters how many gifts one giver can give in 24 hours.
		 *
		 * @param int $limit   Gifts.
		 * @param int $user_id Giver, or 0 when signed out without an account.
		 */
		$limit = (int) \apply_filters( 'newspack_gift_subscriptions_giver_daily_limit', self::GIVER_DAILY_LIMIT, $user_id );
		/**
		 * Filters how many free gifts one giver can give in 24 hours.
		 *
		 * @param int $limit   Free gifts.
		 * @param int $user_id Giver, or 0 when signed out without an account.
		 */
		$free_limit = (int) \apply_filters( 'newspack_gift_subscriptions_free_daily_limit', self::FREE_DAILY_LIMIT, $user_id );
		foreach ( $sets as $gifts ) {
			$count      = 0;
			$free_count = 0;
			foreach ( $gifts as $gift ) {
				$created = self::is_gift( $gift ) ? $gift->get_date_created() : null;
				if ( ! $created || max( $created->getTimestamp(), (int) $gift->get_meta( self::META_PAID ) ) < $since ) {
					continue;
				}
				$order = $gift->get_parent();
				if ( $order && ! $gift->get_meta( self::META_CANCELLED ) && ( $order->has_status( [ 'failed', 'cancelled' ] ) || $order->needs_payment() ) ) {
					continue;
				}
				++$count;
				if ( $order && 0 >= (float) $order->get_total() ) {
					++$free_count;
				}
			}
			if ( $count >= $limit || ( $free && $free_count >= $free_limit ) ) {
				return __( 'You’ve given as many gifts as you can for now. Try again in 24 hours.', 'newspack-plugin' );
			}
		}
		return '';
	}

	/**
	 * The IP address a signed-out giver's gifts are counted against: the address the request
	 * came from, since forwarding headers can be set by anyone.
	 *
	 * @return string IP address, or an empty string.
	 */
	private static function get_client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? \sanitize_text_field( \wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Counts gifts per address; not used for caching.
		/**
		 * Filters the IP address a signed-out giver's gifts are counted against, for a site
		 * behind a trusted proxy that passes on the client's own address.
		 *
		 * @param string $ip IP address the request came from.
		 */
		$ip = (string) \apply_filters( 'newspack_gift_subscriptions_client_ip', $ip );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Gifts bought from an IP address in the last 24 hours.
	 *
	 * @param string $transient Transient name for the address.
	 * @return array<int, int> Gift ID => when it was bought.
	 */
	private static function get_ip_gifts( string $transient ): array {
		$gifts = \get_transient( $transient );
		$since = time() - DAY_IN_SECONDS;
		return is_array( $gifts ) ? array_filter(
			$gifts,
			function ( $time ) use ( $since ) {
				return (int) $time >= $since;
			}
		) : [];
	}

	/**
	 * Count a new gift against its signed-out giver's IP address.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	private static function count_guest_ip_gift( \WC_Subscription $subscription ): void {
		if ( '' === self::$guest_ip_transient ) {
			return;
		}
		$gifts                              = self::get_ip_gifts( self::$guest_ip_transient );
		$gifts[ (int) $subscription->get_id() ] = time();
		\set_transient( self::$guest_ip_transient, $gifts, DAY_IN_SECONDS );
	}

	/**
	 * Whether an address already has as many unopened gifts waiting as allowed, from any giver.
	 *
	 * @param string $email Recipient's address.
	 * @return bool
	 */
	public static function has_reached_unopened_limit( string $email ): bool {
		if ( ! \is_email( $email ) ) {
			return false;
		}
		/**
		 * Filters how many unopened gifts can wait for one email address.
		 *
		 * @param int    $limit Gifts.
		 * @param string $email Recipient's address.
		 */
		$limit   = (int) \apply_filters( 'newspack_gift_subscriptions_unopened_limit', self::UNOPENED_LIMIT, $email );
		$waiting = array_filter( self::get_gifts_received_by_email( $email ), [ __CLASS__, 'is_waiting' ] );
		return count( $waiting ) >= $limit;
	}

	/**
	 * The error for an address with too many unopened gifts. It says nothing about the
	 * address or whether it has an account.
	 *
	 * @return string
	 */
	private static function get_unopened_limit_notice(): string {
		return __( 'We can’t send a gift to this email address right now. Try another address, or try again later.', 'newspack-plugin' );
	}

	/**
	 * Carry the cart item's gift mark to the order and subscription line items, so only
	 * items bought as gifts become gifts. A gift has no free trial, so its line item
	 * loses the trial flag WooCommerce Subscriptions sets from the plan, which would
	 * count the whole payment as a sign-up fee.
	 *
	 * @param \WC_Order_Item_Product $item     Line item.
	 * @param string                 $cart_key Cart item key.
	 * @param array                  $values   Cart item.
	 */
	public static function mark_line_item( $item, $cart_key, $values ): void {
		if ( ! empty( $values[ self::CART_ITEM_KEY ] ) && $item instanceof \WC_Order_Item_Product ) {
			$item->add_meta_data( self::META_GIFT, '1', true );
			$item->delete_meta_data( '_has_trial' );
		}
	}

	/**
	 * Whether a subscription holds a line item bought through the gift picker.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	private static function has_gift_line_item( \WC_Subscription $subscription ): bool {
		foreach ( $subscription->get_items() as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_meta' ) && $item->get_meta( self::META_GIFT ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The recipient's name, the note and how the gift reaches them, as the giver entered
	 * them at checkout. `delivery` is `now`, `date` or `self`; `send_date` is only kept for
	 * `date`.
	 *
	 * @return array{first_name: string, last_name: string, note: string, delivery: string, send_date: string}
	 */
	public static function get_posted_fields(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Read during WooCommerce checkout, which checks its own nonce.
		$first_name = isset( $_POST[ self::FIELD_FIRST_NAME ] ) ? \sanitize_text_field( \wp_unslash( $_POST[ self::FIELD_FIRST_NAME ] ) ) : '';
		$last_name  = isset( $_POST[ self::FIELD_LAST_NAME ] ) ? \sanitize_text_field( \wp_unslash( $_POST[ self::FIELD_LAST_NAME ] ) ) : '';
		$note       = isset( $_POST[ self::FIELD_NOTE ] ) ? \sanitize_textarea_field( \wp_unslash( $_POST[ self::FIELD_NOTE ] ) ) : '';
		$delivery   = isset( $_POST[ self::FIELD_DELIVERY ] ) ? \sanitize_key( \wp_unslash( $_POST[ self::FIELD_DELIVERY ] ) ) : '';
		$send_date  = isset( $_POST[ self::FIELD_SEND_DATE ] ) ? \sanitize_text_field( \wp_unslash( $_POST[ self::FIELD_SEND_DATE ] ) ) : '';
		// phpcs:enable
		$delivery = isset( self::DELIVERY_CHOICES[ $delivery ] ) ? $delivery : 'now';
		return [
			'first_name' => trim( $first_name ),
			'last_name'  => trim( $last_name ),
			'note'       => trim( mb_substr( $note, 0, self::NOTE_MAX_LENGTH ) ),
			'delivery'   => $delivery,
			'send_date'  => 'date' === $delivery ? trim( $send_date ) : '',
		];
	}

	/**
	 * The dates a gift can be sent on, in the site's time zone: from tomorrow to a year
	 * from today.
	 *
	 * @return array{min: string, max: string} Dates as Y-m-d.
	 */
	public static function get_send_date_range(): array {
		$today = new \DateTimeImmutable( 'today', \wp_timezone() );
		return [
			'min' => $today->modify( '+1 day' )->format( 'Y-m-d' ),
			'max' => $today->modify( '+1 year' )->format( 'Y-m-d' ),
		];
	}

	/**
	 * What's wrong with the date a gift is to be sent on, if anything.
	 *
	 * @param array $fields Gift fields, as get_posted_fields() returns them.
	 * @return string Error message, or '' when the date is fine or none is needed.
	 */
	private static function get_send_date_error( array $fields ): string {
		if ( 'date' !== ( $fields['delivery'] ?? '' ) ) {
			return '';
		}
		$date = (string) ( $fields['send_date'] ?? '' );
		if ( '' === $date ) {
			return __( 'Choose a date to send it.', 'newspack-plugin' );
		}
		$range  = self::get_send_date_range();
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, \wp_timezone() );
		if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date || $date < $range['min'] || $date > $range['max'] ) {
			$max = \DateTimeImmutable::createFromFormat( '!Y-m-d', $range['max'], \wp_timezone() );
			/* translators: %s: the last date a gift can be sent on. */
			return sprintf( __( 'Choose a date between tomorrow and %s.', 'newspack-plugin' ), \wp_date( (string) \get_option( 'date_format' ), $max->getTimestamp() ) );
		}
		return '';
	}

	/**
	 * When a gift sent on a date goes out: that morning in the site's time zone.
	 *
	 * @param string $date Date, Y-m-d.
	 * @return int Timestamp.
	 */
	public static function get_send_time( string $date ): int {
		return ( new \DateTimeImmutable( $date . ' ' . self::SEND_TIME, \wp_timezone() ) )->getTimestamp();
	}

	/**
	 * The delivery address the giver typed, from the posted checkout data, when the gift
	 * ships.
	 *
	 * @param array $data Posted checkout data.
	 * @return array<string, string> Shipping fields without their prefix, or [] when there's none.
	 */
	private static function get_posted_shipping( array $data ): array {
		if ( ! \WC()->cart || ! \WC()->cart->needs_shipping_address() ) {
			return [];
		}
		$shipping = [];
		foreach ( self::SHIPPING_FIELDS as $field ) {
			if ( isset( $data[ 'shipping_' . $field ] ) && '' !== (string) $data[ 'shipping_' . $field ] ) {
				$shipping[ $field ] = (string) $data[ 'shipping_' . $field ];
			}
		}
		return empty( $shipping['address_1'] ) ? [] : $shipping;
	}

	/**
	 * A gift that ships always goes to the address the giver types for its recipient.
	 *
	 * @param bool $checked Whether the checkout ships to a different address.
	 * @return bool
	 */
	public static function ship_gift_to_recipient( $checked ) {
		return self::is_gift_cart() ? true : $checked;
	}

	/**
	 * Read the delivery address for a gift that ships, whatever the checkbox the checkout
	 * hides in gift mode sends: without it, WooCommerce ships to the billing address.
	 */
	public static function post_gift_shipping(): void {
		if ( self::is_gift_cart() && \WC()->cart->needs_shipping_address() ) {
			$_POST['ship_to_different_address'] = '1';
		}
	}

	/**
	 * Start a gift's delivery address empty rather than filled with the giver's own, so the
	 * giver doesn't send it to themselves by mistake. The country stays, as the store's or
	 * the giver's, since most gifts ship within it.
	 *
	 * @param mixed  $value Value, or null to let WooCommerce fill it in.
	 * @param string $input Field name.
	 * @return mixed
	 */
	public static function blank_gift_shipping_field( $value, $input ) {
		if ( null !== $value || ! is_string( $input ) || 0 !== strpos( $input, 'shipping_' ) || 'shipping_country' === $input || ! self::is_gift_cart() ) {
			return $value;
		}
		return '';
	}

	/**
	 * Keep the giver's own shipping address on their account when they buy a gift that
	 * ships: the address they typed is the recipient's.
	 *
	 * @param \WC_Customer $customer Giver's account, about to be saved.
	 */
	public static function keep_giver_shipping( $customer ): void {
		if ( ! $customer instanceof \WC_Customer || ! $customer->get_id() || ! self::is_gift_cart() ) {
			return;
		}
		self::restore_stored_shipping( $customer );
	}

	/**
	 * Keep the giver's own shipping address on their account when a wallet pays for a gift
	 * that ships: the Store API copies the order's address, the recipient's, to it. The
	 * visit's own customer keeps it, since the cart is priced on it.
	 *
	 * @param \WC_Customer $customer Customer about to be saved.
	 */
	public static function keep_giver_shipping_from_wallet( $customer ): void {
		if ( self::$placing_shipped_gift && $customer instanceof \WC_Customer && $customer->get_id() && \WC()->customer !== $customer ) {
			self::restore_stored_shipping( $customer );
		}
	}

	/**
	 * Put the shipping address an account has stored back on its customer object.
	 *
	 * @param \WC_Customer $customer Customer about to be saved.
	 */
	private static function restore_stored_shipping( \WC_Customer $customer ): void {
		$stored = new \WC_Customer( $customer->get_id() );
		foreach ( self::SHIPPING_FIELDS as $field ) {
			$getter = 'get_shipping_' . $field;
			$setter = 'set_shipping_' . $field;
			if ( is_callable( [ $stored, $getter ] ) && is_callable( [ $customer, $setter ] ) ) {
				$customer->$setter( $stored->$getter() );
			}
		}
	}

	/**
	 * Ship a gift bought through the Store API, which express checkout uses, to the
	 * address the giver typed, rather than to the one a wallet sends.
	 *
	 * @param \WC_Order $order Order being placed.
	 */
	public static function apply_saved_shipping( $order ): void {
		if ( ! $order instanceof \WC_Order || ! \WC()->cart || ! \WC()->cart->needs_shipping_address() ) {
			return;
		}
		$recipient = self::get_saved_recipient( false );
		if ( empty( $recipient['shipping'] ) ) {
			return;
		}
		self::$placing_shipped_gift = true;
		self::set_shipping( $order, $recipient['shipping'] );
	}

	/**
	 * Price a gift that ships on the address the giver typed, in a wallet's payment sheet and
	 * in the order it places, whatever address the wallet sends.
	 *
	 * @param \WC_Customer $customer Customer the cart is priced for.
	 */
	public static function price_on_saved_shipping( $customer ): void {
		if ( ! $customer instanceof \WC_Customer || ! \WC()->cart || ! \WC()->cart->needs_shipping_address() ) {
			return;
		}
		$recipient = self::get_saved_recipient( false );
		if ( ! empty( $recipient['shipping'] ) ) {
			self::set_shipping( $customer, $recipient['shipping'] );
		}
	}

	/**
	 * Set a whole shipping address, emptying the fields it leaves out.
	 *
	 * @param \WC_Data $item     Order, subscription or customer.
	 * @param array    $shipping Shipping fields without their prefix.
	 */
	private static function set_shipping( $item, array $shipping ): void {
		foreach ( self::SHIPPING_FIELDS as $field ) {
			$setter = 'set_shipping_' . $field;
			if ( is_callable( [ $item, $setter ] ) ) {
				$item->$setter( (string) ( $shipping[ $field ] ?? '' ) );
			}
		}
	}

	/**
	 * Keep who the gift is for once the checkout's recipient step passes, for this cart's
	 * gift only, so express checkout, which never sends it, can still make the gift.
	 * Anything that doesn't pass the same checks clears what was kept.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public static function save_checkout_recipient( $data, $errors ): void {
		if ( ! self::is_gift_cart() || self::is_store_api_request() || empty( \WC()->session ) ) {
			return;
		}
		$email     = isset( $_POST['wcsg_gift_recipients_email'] ) ? \sanitize_email( \wp_unslash( $_POST['wcsg_gift_recipients_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce checks the checkout nonce; sanitize_email() sanitizes it.
		$recipient = array_merge(
			self::get_posted_fields(),
			[
				'email'    => $email,
				'shipping' => self::get_posted_shipping( is_array( $data ) ? $data : [] ),
			]
		);
		$failed    = $errors instanceof \WP_Error && ( $errors->get_error_message( 'newspack_gift_first_name' ) || $errors->get_error_message( 'newspack_gift_last_name' ) || $errors->get_error_message( 'newspack_gift_send_date' ) );
		if ( $failed || ! self::is_valid_recipient( $recipient ) ) {
			self::clear_saved_recipient();
			return;
		}
		$item = self::get_cart_gift_item();
		\WC()->session->set( self::SESSION_RECIPIENT, array_merge( $recipient, [ 'cart_item_key' => (string) ( $item['key'] ?? '' ) ] ) );
	}

	/**
	 * Who the gift in the cart is for, as kept when the checkout's recipient step passed.
	 *
	 * @param bool $check Whether to check it again. Once the order exists, the buyer may be
	 *                    signed in to a new account, so a check could disagree with the one
	 *                    that let the order through.
	 * @return array{first_name: string, last_name: string, note: string, email: string, delivery: string, send_date: string, shipping: array}|null Null when nothing valid was kept for this cart's gift.
	 */
	public static function get_saved_recipient( bool $check = true ): ?array {
		if ( ! function_exists( 'WC' ) || empty( \WC()->session ) || ! self::is_gift_cart() ) {
			return null;
		}
		$saved = \WC()->session->get( self::SESSION_RECIPIENT );
		$item  = self::get_cart_gift_item();
		if ( ! is_array( $saved ) || empty( $saved['cart_item_key'] ) || ( $item['key'] ?? '' ) !== $saved['cart_item_key'] ) {
			return null;
		}
		$recipient = [
			'first_name' => (string) ( $saved['first_name'] ?? '' ),
			'last_name'  => (string) ( $saved['last_name'] ?? '' ),
			'note'       => (string) ( $saved['note'] ?? '' ),
			'email'      => (string) ( $saved['email'] ?? '' ),
			'delivery'   => isset( self::DELIVERY_CHOICES[ $saved['delivery'] ?? '' ] ) ? (string) $saved['delivery'] : 'now',
			'send_date'  => (string) ( $saved['send_date'] ?? '' ),
			'shipping'   => is_array( $saved['shipping'] ?? null ) ? $saved['shipping'] : [],
		];
		if ( ! $check ) {
			return '' !== $recipient['email'] ? $recipient : null;
		}
		return self::is_valid_recipient( $recipient ) ? $recipient : null;
	}

	/**
	 * Forget who the gift in the cart is for, when the cart or its gift changes.
	 */
	public static function clear_saved_recipient(): void {
		if ( function_exists( 'WC' ) && ! empty( \WC()->session ) ) {
			\WC()->session->set( self::SESSION_RECIPIENT, null );
		}
	}

	/**
	 * Whether a recipient passes the checkout's checks: both names, a valid email address
	 * that isn't the giver's own, and a date to send it on that can be used.
	 *
	 * @param array $recipient Recipient fields.
	 * @return bool
	 */
	private static function is_valid_recipient( array $recipient ): bool {
		$email = (string) ( $recipient['email'] ?? '' );
		if ( '' === (string) ( $recipient['first_name'] ?? '' ) || '' === (string) ( $recipient['last_name'] ?? '' ) || ! \is_email( $email ) || '' !== self::get_send_date_error( $recipient ) ) {
			return false;
		}
		return ! ( method_exists( 'WCS_Gifting', 'email_belongs_to_current_user' ) && \WCS_Gifting::email_belongs_to_current_user( $email ) );
	}

	/**
	 * Make a subscription bought through the gift picker a fixed-length gift: it
	 * never renews, and it has no dates until its recipient opens it. A gift
	 * made with the gifting extension's own checkbox keeps renewing as before.
	 *
	 * @param \WC_Subscription $subscription Subscription created at checkout.
	 */
	public static function mark_gift( $subscription ): void {
		if ( ! $subscription instanceof \WC_Subscription || ! self::is_enabled() || ! self::has_gift_line_item( $subscription ) ) {
			return;
		}
		$product_id = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		if ( ! $product_id || ! self::is_giftable_product( $product_id ) ) {
			return;
		}
		$saved = self::is_store_api_request() ? self::get_saved_recipient( false ) : null;
		if ( $saved && ! $subscription->get_meta( '_recipient_user_email_address' ) && ! WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) ) {
			$subscription->update_meta_data( '_recipient_user_email_address', $saved['email'] );
		}
		if ( ! $subscription->get_meta( '_recipient_user_email_address' ) && ! WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) ) {
			return;
		}
		$fields = $saved ?? self::get_posted_fields();
		$subscription->update_meta_data( self::META_GIFT, '1' );
		$subscription->update_meta_data( self::META_RECIPIENT_EMAIL, self::get_recipient_email( $subscription ) );
		if ( '' !== $fields['first_name'] ) {
			$subscription->update_meta_data( self::META_RECIPIENT_FIRST, $fields['first_name'] );
		}
		if ( '' !== $fields['last_name'] ) {
			$subscription->update_meta_data( self::META_RECIPIENT_LAST, $fields['last_name'] );
		}
		if ( '' !== $fields['note'] ) {
			$subscription->update_meta_data( self::META_NOTE, $fields['note'] );
		}
		$delivery = self::DELIVERY_CHOICES[ $fields['delivery'] ?? 'now' ] ?? self::DELIVERY_EMAIL;
		$subscription->update_meta_data( self::META_DELIVERY, $delivery );
		if ( self::DELIVERY_SCHEDULED === $delivery && '' !== ( $fields['send_date'] ?? '' ) ) {
			$subscription->update_meta_data( self::META_SEND_AT, self::get_send_time( $fields['send_date'] ) );
		}
		$product = \wc_get_product( $product_id );
		$subscription->update_meta_data(
			self::META_TERMS,
			[
				'price'    => $product ? self::get_gift_terms( $product )['price'] : null,
				'interval' => (int) $subscription->get_billing_interval(),
				'period'   => (string) $subscription->get_billing_period(),
			]
		);
		$subscription->set_requires_manual_renewal( true );
		$subscription->save();
		$subscription->delete_date( 'next_payment' );
		self::flush_cache();
		self::count_guest_ip_gift( $subscription );
		self::schedule_unpaid_check( $subscription );
		/* translators: %s: how long the gift lasts, such as "6 months". */
		$subscription->add_order_note( sprintf( __( 'Gift of %s, paid once. The recipient chooses when it starts, and it doesn’t renew.', 'newspack-plugin' ), self::get_subscription_length_label( $subscription ) ) );
	}

	/**
	 * Keep an order of gifts from activating them when it is paid, so a gift
	 * gives no access until its recipient opens it.
	 *
	 * @param bool               $order_completed  Whether the order counts as completed.
	 * @param string             $new_order_status New order status.
	 * @param string             $old_order_status Old order status.
	 * @param \WC_Subscription[] $subscriptions    Subscriptions of the order.
	 * @return bool
	 */
	public static function keep_waiting_gifts_pending( $order_completed, $new_order_status, $old_order_status, $subscriptions ) {
		if ( ! $order_completed || empty( $subscriptions ) ) {
			return $order_completed;
		}
		foreach ( $subscriptions as $subscription ) {
			if ( ! self::is_gift( $subscription ) || $subscription->get_meta( self::META_OPENED ) ) {
				return $order_completed;
			}
		}
		return false;
	}

	/**
	 * Whether an order holds a gift that ships. The gift is read from the line items, because
	 * WooCommerce can ask while it loads the order, when loading its subscriptions would loop.
	 *
	 * @param \WC_Order|mixed $order Order.
	 * @return bool
	 */
	public static function is_shipped_gift_order( $order ): bool {
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return false;
		}
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && $item->get_meta( self::META_GIFT ) ) {
				return $order->needs_shipping_address();
			}
		}
		return false;
	}

	/**
	 * A reader's most recent order that is paid for, holds a gift that ships and still waits
	 * for the publisher to complete it.
	 *
	 * @param int $user_id Reader.
	 * @return \WC_Order|null
	 */
	public static function get_latest_unshipped_order( int $user_id ): ?\WC_Order {
		if ( ! $user_id || ! function_exists( 'wc_get_orders' ) || false === \get_option( self::ENABLE_OPTION ) ) {
			return null;
		}
		$orders = \wc_get_orders(
			[
				'customer_id' => $user_id,
				'type'        => 'shop_order',
				'status'      => [ 'wc-processing' ],
				'limit'       => 20,
				'order'       => 'DESC',
				'orderby'     => 'date',
			]
		);
		foreach ( $orders as $order ) {
			if ( self::is_shipped_gift_order( $order ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Keep a paid gift that ships in processing, even when its plan auto-completes orders, so
	 * completing the order means it was shipped (see can_cancel()).
	 *
	 * @param string          $status   Status the paid order gets.
	 * @param int             $order_id Order ID.
	 * @param \WC_Order|mixed $order    Order.
	 * @return string
	 */
	public static function keep_shipped_gift_in_processing( $status, $order_id, $order = null ) {
		return 'completed' === $status && self::is_shipped_gift_order( $order ) ? 'processing' : $status;
	}

	/**
	 * Whether a gift order's purchase was already reported when it was paid for. Marks it as
	 * reported when it wasn't.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $event Data Event it is reported as.
	 * @return bool
	 */
	public static function mark_purchase_reported( \WC_Order $order, string $event ): bool {
		$key = self::ORDER_META_REPORTED . '_' . $event;
		if ( $order->get_meta( $key ) ) {
			return true;
		}
		$order->update_meta_data( $key, time() );
		$order->save_meta_data();
		return false;
	}

	/**
	 * A gift made active some other way than its recipient opening it, by an
	 * admin for example, still runs one billing period from now and never
	 * renews. Its delivery address stays off the account, which nobody has
	 * proven is the recipient's.
	 *
	 * @param \WC_Subscription $subscription Subscription made active.
	 */
	public static function start_unopened_gift( $subscription ): void {
		if ( ! self::is_gift( $subscription ) || $subscription->get_meta( self::META_OPENED ) ) {
			return;
		}
		$now = time();
		$end = self::get_end_time( $subscription, $now );
		$subscription->update_meta_data( self::META_OPENED, $now );
		$subscription->delete_meta_data( self::META_KEY );
		$subscription->delete_meta_data( self::META_LINK_KEY );
		$subscription->set_requires_manual_renewal( true );
		try {
			$subscription->delete_date( 'next_payment' );
			$subscription->update_dates(
				[
					'start' => gmdate( 'Y-m-d H:i:s', $now ),
					'end'   => gmdate( 'Y-m-d H:i:s', $end ),
				]
			);
		} catch ( \Exception $e ) {
			Logger::error( 'Gift subscription dates could not be set: ' . $e->getMessage() );
		}
		$subscription->save();
		self::flush_cache();
		self::forget_typed_shipping( $subscription );
		Gift_Group_Subscriptions::hand_over( $subscription );
		self::unschedule_delivery( $subscription );
		self::schedule_ending_email( $subscription );
		/* translators: %s: date the gift ends. */
		$subscription->add_order_note( sprintf( __( 'Gift started by someone other than the recipient. It runs until %s.', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $end ) ) );
	}

	/**
	 * Gifts bought in an order, not yet opened.
	 *
	 * @param int $order_id Order ID.
	 * @return \WC_Subscription[]
	 */
	private static function get_unopened_order_gifts( int $order_id ): array {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return [];
		}
		return array_values(
			array_filter(
				\wcs_get_subscriptions_for_order( $order_id, [ 'order_type' => 'parent' ] ),
				function ( $subscription ) {
					return self::is_gift( $subscription ) && $subscription->has_status( 'pending' ) && ! $subscription->get_meta( self::META_OPENED );
				}
			)
		);
	}

	/**
	 * Once a gift is paid for, record it and give its recipient a reader account,
	 * so the gifting extension doesn't make one with its own account email.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function prepare_paid_gifts( $order_id ): void {
		self::flag_late_payment( (int) $order_id );
		self::settle_recipients( (int) $order_id );
		foreach ( self::get_unopened_order_gifts( (int) $order_id ) as $subscription ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				\as_unschedule_all_actions( self::UNPAID_ACTION, [ (int) $subscription->get_id() ], self::ACTION_GROUP );
			}
			if ( ! $subscription->get_meta( self::META_PAID ) ) {
				$subscription->update_meta_data( self::META_PAID, time() );
				$subscription->save();
			}
			$email   = (string) $subscription->get_meta( '_recipient_user_email_address' );
			$user_id = $email ? (int) \email_exists( $email ) : 0;
			if ( $email && ! $user_id ) {
				$user_id = self::create_recipient_account( $email );
				if ( $user_id ) {
					$subscription->update_meta_data( self::META_CREATED_ACCOUNT, $user_id );
					$subscription->save();
				}
			}
		}
	}

	/**
	 * Drop the address the gifting extension finds the recipient by from gifts that have their
	 * recipient, or were canceled. The extension looks it up each time the order is paid or
	 * completed, so a recipient who changed their email address since would lose the gift to a
	 * new account for the old address.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function settle_recipients( int $order_id ): void {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}
		foreach ( \wcs_get_subscriptions_for_order( $order_id, [ 'order_type' => 'parent' ] ) as $subscription ) {
			if ( ! self::is_gift( $subscription ) || ! $subscription->get_meta( '_recipient_user_email_address' ) ) {
				continue;
			}
			if ( $subscription->get_meta( self::META_OPENED )
				|| $subscription->has_status( [ 'cancelled', 'pending-cancel', 'expired' ] )
				|| \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) ) ) {
				self::settle_recipient( $subscription );
			}
		}
	}

	/**
	 * Drop the address the gifting extension finds a gift's recipient by, and keep the one the
	 * giver sees.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	private static function settle_recipient( \WC_Subscription $subscription ): void {
		$subscription->update_meta_data( self::META_RECIPIENT_EMAIL, self::get_gift_email( $subscription ) );
		$subscription->delete_meta_data( '_recipient_user_email_address' );
		$subscription->save();
	}

	/**
	 * Ask the publisher to refund a payment that arrives after its gift was canceled for not
	 * being paid, since it buys nothing. The recipient's address goes from the gift, or the
	 * gifting extension would make them an account and email them about it.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function flag_late_payment( int $order_id ): void {
		$order = function_exists( 'wcs_get_subscriptions_for_order' ) ? \wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		foreach ( \wcs_get_subscriptions_for_order( $order_id, [ 'order_type' => 'parent' ] ) as $subscription ) {
			if ( ! self::is_gift( $subscription ) || $subscription->get_meta( self::META_PAID ) || $subscription->get_meta( self::META_OPENED ) || ! $subscription->has_status( [ 'cancelled', 'pending-cancel', 'expired' ] ) ) {
				continue;
			}
			$subscription->delete_meta_data( '_recipient_user_email_address' );
			$subscription->save();
			if ( $order->get_meta( self::ORDER_META_REFUND ) || 0 >= self::get_refundable_amount( $subscription ) ) {
				return;
			}
			$order->update_meta_data( self::ORDER_META_REFUND, 1 );
			$order->save();
			/* translators: %s: amount to refund. */
			$order->add_order_note( sprintf( __( 'This payment arrived after the gift was canceled, so nothing was sent. Refund %s by hand.', 'newspack-plugin' ), self::format_refund_amount( $subscription ) ) );
			return;
		}
	}

	/**
	 * Give a started gift's recipient the delivery address the giver typed, only when their
	 * account has no shipping address yet, so an address they keep themselves is never
	 * overwritten or mixed with another. A field the giver left empty keeps the account's. It waits for the start because
	 * only then is the account proven to be the recipient's. The address is the one kept
	 * when the gift was paid for, never the gift's own, which the gifting extension may have
	 * given another account's address, and never one whose giver's data was erased.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	private static function fill_recipient_shipping( \WC_Subscription $subscription ): void {
		$user_id  = WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription );
		$shipping = (array) $subscription->get_meta( self::META_SHIPPING );
		self::forget_typed_shipping( $subscription );
		if ( $subscription->get_meta( self::META_BUYER_DELETED ) || ! $user_id || empty( $shipping['address_1'] ) || '' !== (string) \get_user_meta( $user_id, 'shipping_address_1', true ) ) {
			return;
		}
		foreach ( self::SHIPPING_FIELDS as $field ) {
			$value = (string) ( $shipping[ $field ] ?? '' );
			if ( '' !== $value ) {
				\update_user_meta( $user_id, 'shipping_' . $field, $value );
			}
		}
	}

	/**
	 * Drop the delivery address the giver typed from a gift.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	private static function forget_typed_shipping( \WC_Subscription $subscription ): void {
		if ( $subscription->get_meta( self::META_SHIPPING ) ) {
			$subscription->delete_meta_data( self::META_SHIPPING );
			$subscription->save();
		}
	}

	/**
	 * Put the delivery address the giver typed back on each gift once it's paid, and keep it
	 * for the recipient's account. The gifting extension, just before, copies the recipient
	 * account's own shipping address onto the subscription, which is empty for a new account
	 * and may be another address for an existing one. This runs again when the order is
	 * completed, so an address erased or dropped since stays off the gift. A gift that doesn't
	 * ship has none to keep: a wallet's order for it carries the giver's own billing address.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function restore_gift_shipping( $order_id ): void {
		$order = \wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( ! $order->needs_shipping_address() ) {
			self::clear_order_gift_shipping( $order );
			return;
		}
		$shipping = $order->get_address( 'shipping' );
		$typed    = [];
		foreach ( self::SHIPPING_FIELDS as $field ) {
			$value = (string) ( $shipping[ $field ] ?? '' );
			if ( '' !== $value ) {
				$typed[ $field ] = $value;
			}
		}
		foreach ( self::get_unopened_order_gifts( (int) $order_id ) as $subscription ) {
			if ( self::has_dropped_shipping( $subscription ) ) {
				self::set_shipping( $subscription, [] );
				$subscription->save();
				continue;
			}
			if ( empty( $shipping['address_1'] ) ) {
				continue;
			}
			self::set_shipping( $subscription, $shipping );
			if ( ! $subscription->get_meta( self::META_BUYER_DELETED ) ) {
				$subscription->update_meta_data( self::META_SHIPPING, $typed );
			}
			$subscription->save();
		}
	}

	/**
	 * Clear the shipping address of an order's gifts, opened or not.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function clear_order_gift_shipping( \WC_Order $order ): void {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}
		foreach ( \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] ) as $subscription ) {
			if ( self::is_gift( $subscription ) ) {
				self::set_shipping( $subscription, [] );
				$subscription->save();
			}
		}
	}

	/**
	 * Whether a gift's shipping address was removed for good: its recipient's or its giver's
	 * data was erased, or the giver changed who it's for.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	private static function has_dropped_shipping( \WC_Subscription $subscription ): bool {
		return '' === self::get_gift_email( $subscription )
			|| $subscription->get_meta( self::META_CHANGED )
			|| ( $subscription->get_meta( self::META_BUYER_DELETED ) && '' === (string) $subscription->get_billing_email() );
	}

	/**
	 * Check, a week after its order was placed, that a gift was paid for.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	private static function schedule_unpaid_check( \WC_Subscription $subscription ): void {
		$order = $subscription->get_parent();
		if ( ! $order || ! $order->needs_payment() || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$created = $order->get_date_created();
		$from    = $created ? $created->getTimestamp() : time();
		$args    = [ (int) $subscription->get_id() ];
		\as_unschedule_all_actions( self::UNPAID_ACTION, $args, self::ACTION_GROUP );
		\as_schedule_single_action( $from + self::UNPAID_DAYS * DAY_IN_SECONDS, self::UNPAID_ACTION, $args, self::ACTION_GROUP );
	}

	/**
	 * Cancel a gift, and its order, still unpaid a week after the order was placed. Its giver
	 * then sees it as canceled, and no longer sees the alert asking them to pay.
	 *
	 * @param int $subscription_id Gift ID.
	 * @return bool Whether it was canceled.
	 */
	public static function cancel_unpaid_gift( $subscription_id ): bool {
		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( (int) $subscription_id ) : null;
		if ( ! self::is_gift( $subscription ) || 'unpaid' !== self::get_giver_state( $subscription ) ) {
			return false;
		}
		$order = $subscription->get_parent();
		if ( ! $order || ! $order->needs_payment() ) {
			return false;
		}
		$created = $order->get_date_created();
		if ( $created && time() < $created->getTimestamp() + self::UNPAID_DAYS * DAY_IN_SECONDS ) {
			self::schedule_unpaid_check( $subscription );
			return false;
		}
		$subscription->update_meta_data( self::META_UNPAID_CANCELLED, time() );
		$subscription->save();
		/* translators: %d: number of days the giver has to pay. */
		$order->update_status( 'cancelled', sprintf( __( 'Gift order canceled: not paid within %d days.', 'newspack-plugin' ), self::UNPAID_DAYS ) );
		$subscription = \wcs_get_subscription( (int) $subscription_id );
		if ( $subscription && ! $subscription->has_status( 'cancelled' ) ) {
			try {
				/* translators: %d: number of days the giver has to pay. */
				$subscription->update_status( 'cancelled', sprintf( __( 'Gift canceled: its order wasn’t paid within %d days.', 'newspack-plugin' ), self::UNPAID_DAYS ) );
			} catch ( \Exception $e ) {
				Logger::error( 'Unpaid gift subscription could not be canceled: ' . $e->getMessage() );
			}
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Keep WooCommerce from canceling an unpaid order of gifts when it holds stock, for the
	 * week its giver has to pay for it.
	 *
	 * @param bool            $cancel Whether WooCommerce cancels the order.
	 * @param \WC_Order|mixed $order  Order.
	 * @return bool
	 */
	public static function keep_unpaid_gift_order( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof \WC_Order || ! self::get_unopened_order_gifts( (int) $order->get_id() ) ) {
			return $cancel;
		}
		$created = $order->get_date_created();
		return $created && time() >= $created->getTimestamp() + self::UNPAID_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Take a late payment for a gift on its own order. WooCommerce Subscriptions would put
	 * the plan back in the cart instead, which loses who the gift is for and its terms, so
	 * the giver would buy a renewing subscription for themselves.
	 *
	 * @param bool            $recreate_cart Whether the order is paid through a new cart.
	 * @param \WC_Order|mixed $order         Order being paid.
	 * @return bool
	 */
	public static function pay_gift_order_as_placed( $recreate_cart, $order ) {
		return self::get_order_gift( $order ) ? false : $recreate_cart;
	}

	/**
	 * Whether the page being viewed takes a late payment for a gift's order.
	 *
	 * @return bool
	 */
	public static function is_paying_gift_order(): bool {
		$order_id = absint( \get_query_var( 'order-pay' ) );
		return $order_id && self::get_order_gift( $order_id );
	}

	/**
	 * Label the button that pays a gift's order as the gift checkout does.
	 *
	 * @param string $text Button text.
	 * @return string
	 */
	public static function label_gift_pay_button( $text ) {
		$order = self::is_paying_gift_order() ? \wc_get_order( absint( \get_query_var( 'order-pay' ) ) ) : null;
		if ( ! $order ) {
			return $text;
		}
		$total = \wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] );
		/* translators: %s: order total. */
		return sprintf( __( 'Pay %s', 'newspack-plugin' ), html_entity_decode( \wp_strip_all_tags( $total ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Create a reader account for a gift recipient. It has no password:
	 * opening the gift from its email signs them in. The checkout that paid
	 * for the gift doesn't claim it as the buyer's registration, and it is
	 * announced as a new reader only once the gift reaches them (see
	 * mark_delivered()). The account gets the name the giver entered only
	 * once its owner opens the gift.
	 *
	 * @param string $email Email address.
	 * @return int User ID, or 0 on failure.
	 */
	public static function create_recipient_account( string $email ): int {
		if ( ! function_exists( 'wc_create_new_customer' ) ) {
			return 0;
		}
		$user_data = Reader_Activation::canonize_user_data( [ 'user_email' => $email ] );
		$claim     = [ Data_Events\Woo_User_Registration::class, 'created_customer' ];
		$unhooked  = \remove_action( 'woocommerce_created_customer', $claim, 1 );
		// Canonized once already: a second pass would turn the generated display name into a first name.
		$canonize           = [ Reader_Activation::class, 'canonize_user_data' ];
		$canonize_unhooked  = \remove_filter( 'woocommerce_new_customer_data', $canonize );
		try {
			$user_id = \wc_create_new_customer( $email, $user_data['user_login'], $user_data['user_pass'], $user_data );
		} finally {
			if ( $unhooked ) {
				\add_action( 'woocommerce_created_customer', $claim, 1 );
			}
			if ( $canonize_unhooked ) {
				\add_filter( 'woocommerce_new_customer_data', $canonize );
			}
		}
		if ( \is_wp_error( $user_id ) ) {
			Logger::error( 'Gift recipient account failed: ' . $user_id->get_error_message() );
			return 0;
		}
		Reader_Activation::add_default_reader_metadata( $user_id );
		\update_user_meta( $user_id, Reader_Activation::REGISTRATION_METHOD, self::REGISTRATION_METHOD );
		\update_user_meta( $user_id, self::USER_META_UNANNOUNCED, 1 );
		return (int) $user_id;
	}

	/**
	 * Deliver each gift once it is paid for, the way its giver chose: by email now, by email
	 * on the date they picked, or by a link they give the recipient themselves.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function send_paid_gift_emails( $order_id ): void {
		foreach ( self::get_unopened_order_gifts( (int) $order_id ) as $subscription ) {
			if ( $subscription->get_meta( self::META_PAID ) && ! $subscription->get_meta( self::META_EMAIL_SENT ) && ! $subscription->get_meta( self::META_DELIVERED ) && ! self::has_lost_recipient( $subscription ) ) {
				self::deliver( $subscription );
			}
		}
	}

	/**
	 * Deliver a paid gift: email it now, schedule its email for the date the giver picked (or
	 * email it now once that date has passed), or make the link the giver hands over.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool Whether it was emailed, scheduled or given its link.
	 */
	public static function deliver( \WC_Subscription $subscription ): bool {
		$delivery = self::get_delivery( $subscription );
		if ( self::DELIVERY_SELF === $delivery ) {
			return '' !== self::create_link_key( $subscription );
		}
		$send_at = (int) $subscription->get_meta( self::META_SEND_AT );
		if ( self::DELIVERY_SCHEDULED === $delivery && $send_at > time() && function_exists( 'as_schedule_single_action' ) ) {
			$args = [ (int) $subscription->get_id() ];
			if ( ! \as_next_scheduled_action( self::SEND_ACTION, $args, self::ACTION_GROUP ) ) {
				\as_schedule_single_action( $send_at, self::SEND_ACTION, $args, self::ACTION_GROUP );
			}
			return true;
		}
		if ( self::send_received_email( $subscription ) ) {
			return true;
		}
		self::schedule_send_retry( $subscription, 1 );
		return false;
	}

	/**
	 * Try a gift email that failed again an hour later, a few times. After the last one, a
	 * note on the gift tells the publisher.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $attempt      Retry to schedule, from 1.
	 */
	private static function schedule_send_retry( \WC_Subscription $subscription, int $attempt ): void {
		if ( $attempt > self::SEND_RETRY_LIMIT ) {
			/* translators: %s: email address. */
			$subscription->add_order_note( sprintf( __( 'The gift email couldn’t be sent to %s. Its giver can send it again or change the address.', 'newspack-plugin' ), self::get_recipient_email( $subscription ) ) );
			return;
		}
		$args = [ (int) $subscription->get_id(), $attempt ];
		if ( function_exists( 'as_schedule_single_action' ) && ! \as_next_scheduled_action( self::SEND_ACTION, $args, self::ACTION_GROUP ) ) {
			\as_schedule_single_action( time() + self::SEND_RETRY_DELAY, self::SEND_ACTION, $args, self::ACTION_GROUP );
		}
	}

	/**
	 * Whether a gift its giver chose to email now is still waiting for that email to go out,
	 * because sending it failed.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function is_email_failing( \WC_Subscription $subscription ): bool {
		return self::is_waiting( $subscription ) && self::DELIVERY_EMAIL === self::get_delivery( $subscription ) && ! $subscription->get_meta( self::META_EMAIL_SENT );
	}

	/**
	 * How a gift reaches its recipient: `email`, `scheduled` or `self`. Gifts bought before
	 * the giver could choose went by email.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_delivery( \WC_Subscription $subscription ): string {
		$delivery = (string) $subscription->get_meta( self::META_DELIVERY );
		return in_array( $delivery, [ self::DELIVERY_SCHEDULED, self::DELIVERY_SELF ], true ) ? $delivery : self::DELIVERY_EMAIL;
	}

	/**
	 * Whether a gift has reached its recipient. One that waits for its send date, or for its
	 * giver to hand over its link, hasn't, so its recipient doesn't see it yet. A gift sent by
	 * email counts as delivered once paid for.
	 *
	 * @param \WC_Subscription|mixed $subscription Gift.
	 * @return bool
	 */
	public static function is_delivered( $subscription ): bool {
		if ( ! self::is_gift( $subscription ) ) {
			return false;
		}
		if ( $subscription->get_meta( self::META_DELIVERED ) || $subscription->get_meta( self::META_OPENED ) || $subscription->get_meta( self::META_EMAIL_SENT ) ) {
			return true;
		}
		return self::DELIVERY_EMAIL === self::get_delivery( $subscription );
	}

	/**
	 * When a waiting gift's email is due to go out, or 0 when it isn't waiting for a date.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return int
	 */
	public static function get_send_at( \WC_Subscription $subscription ): int {
		if ( self::DELIVERY_SCHEDULED !== self::get_delivery( $subscription ) || self::is_delivered( $subscription ) || ! self::is_waiting( $subscription ) ) {
			return 0;
		}
		return (int) $subscription->get_meta( self::META_SEND_AT );
	}

	/**
	 * Send a scheduled gift's email on its date, or any gift email that failed before. A send
	 * that fails is tried again (see schedule_send_retry()).
	 *
	 * @param int $subscription_id Gift ID.
	 * @param int $attempt         Retries made so far.
	 * @return bool Whether the email was sent.
	 */
	public static function send_scheduled_gift( $subscription_id, $attempt = 0 ): bool {
		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( (int) $subscription_id ) : null;
		if ( ! self::is_waiting( $subscription ) || ( self::is_delivered( $subscription ) && ! self::is_email_failing( $subscription ) ) ) {
			return false;
		}
		if ( self::send_received_email( $subscription ) ) {
			return true;
		}
		self::schedule_send_retry( $subscription, (int) $attempt + 1 );
		return false;
	}

	/**
	 * Record that a gift reached its recipient, the first time it does: by its first email,
	 * or by the first visit of the link its giver handed over. That's when an emailed gift's
	 * reminders are scheduled, and when the account the gift made for its recipient is
	 * announced as a new reader, so nothing reaches them before the gift does.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function mark_delivered( \WC_Subscription $subscription ): void {
		if ( $subscription->get_meta( self::META_DELIVERED ) ) {
			return;
		}
		$now = time();
		$subscription->update_meta_data( self::META_DELIVERED, $now );
		$subscription->save();
		self::flush_cache();
		if ( self::DELIVERY_SELF !== self::get_delivery( $subscription ) ) {
			self::schedule_reminders( $subscription, $now );
		}
		$recipient = \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) );
		if ( $recipient ) {
			self::announce_registration( $recipient );
		}
	}

	/**
	 * Schedule the reminders to a recipient who hasn't started their gift, a week and a
	 * month after it reached them.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $from         When it reached them.
	 */
	private static function schedule_reminders( \WC_Subscription $subscription, int $from ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		foreach ( self::REMINDER_DAYS as $days ) {
			$args = [ (int) $subscription->get_id(), $days ];
			\as_unschedule_all_actions( self::REMINDER_ACTION, $args, self::ACTION_GROUP );
			\as_schedule_single_action( $from + $days * DAY_IN_SECONDS, self::REMINDER_ACTION, $args, self::ACTION_GROUP );
		}
	}

	/**
	 * Remind the recipient their gift is waiting, while it still is. A gift handed over by its
	 * giver gets no reminder.
	 *
	 * @param int $subscription_id Gift ID.
	 * @param int $days            Days since it reached them.
	 * @return bool Whether the reminder was sent.
	 */
	public static function send_reminder( $subscription_id, $days = 0 ): bool {
		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( (int) $subscription_id ) : null;
		if ( ! self::is_waiting( $subscription ) || ! $subscription->get_meta( self::META_DELIVERED ) || self::DELIVERY_SELF === self::get_delivery( $subscription ) ) {
			return false;
		}
		return self::send_gift_email( $subscription, self::EMAIL_REMINDER );
	}

	/**
	 * Cancel a gift's scheduled email and reminders.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function unschedule_delivery( \WC_Subscription $subscription ): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		$id = (int) $subscription->get_id();
		\as_unschedule_all_actions( self::SEND_ACTION, [ $id ], self::ACTION_GROUP );
		for ( $attempt = 1; $attempt <= self::SEND_RETRY_LIMIT; $attempt++ ) {
			\as_unschedule_all_actions( self::SEND_ACTION, [ $id, $attempt ], self::ACTION_GROUP );
		}
		foreach ( self::REMINDER_DAYS as $days ) {
			\as_unschedule_all_actions( self::REMINDER_ACTION, [ $id, $days ], self::ACTION_GROUP );
		}
	}

	/**
	 * Stop delivering a gift once it stops waiting: started, canceled or no longer paid. A
	 * gift that ended unstarted drops the delivery address the giver typed.
	 *
	 * @param \WC_Subscription|mixed $subscription Subscription whose status changed.
	 */
	public static function stop_delivery_of_unwaiting_gift( $subscription ): void {
		if ( self::is_gift( $subscription ) && ! self::is_waiting( $subscription ) ) {
			self::unschedule_delivery( $subscription );
			if ( $subscription->has_status( [ 'cancelled', 'pending-cancel', 'expired' ] ) ) {
				self::forget_typed_shipping( $subscription );
			}
		}
	}

	/**
	 * Stop delivering the gifts of an order that was refunded, canceled or failed, and drop
	 * the delivery address the giver typed for the unstarted ones.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function stop_delivery_of_order_gifts( $order_id ): void {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}
		foreach ( \wcs_get_subscriptions_for_order( (int) $order_id, [ 'order_type' => 'parent' ] ) as $subscription ) {
			self::stop_delivery_of_unwaiting_gift( $subscription );
			if ( self::is_gift( $subscription ) && ! $subscription->get_meta( self::META_OPENED ) ) {
				self::forget_typed_shipping( $subscription );
			}
		}
	}

	/**
	 * Announce the account a gift made for its recipient as a new reader, once the gift
	 * reaches them or they sign in. It goes out once, and never for an account they already
	 * had. It isn't the giver's registration, so nobody is signed in by it.
	 *
	 * @param \WP_User $user Recipient.
	 */
	private static function announce_registration( \WP_User $user ): void {
		if ( ! \get_user_meta( $user->ID, self::USER_META_UNANNOUNCED, true ) ) {
			return;
		}
		\delete_user_meta( $user->ID, self::USER_META_UNANNOUNCED );
		/** This action is documented in includes/reader-activation/class-reader-activation.php */
		\do_action(
			'newspack_registered_reader',
			$user->user_email,
			false,
			(int) $user->ID,
			false,
			[
				'registration_method' => self::REGISTRATION_METHOD,
				'current_page_url'    => \home_url(),
			]
		);
	}

	/**
	 * The key of the link a giver hands over themselves, made once the gift is paid for.
	 * It's kept readable so the giver can copy the link again.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string Key, or an empty string when the gift has none.
	 */
	private static function create_link_key( \WC_Subscription $subscription ): string {
		$key = (string) $subscription->get_meta( self::META_LINK_KEY );
		if ( '' !== $key ) {
			return $key;
		}
		$key = \wp_generate_password( 32, false );
		$subscription->update_meta_data( self::META_LINK_KEY, $key );
		self::add_key( $subscription, $key );
		$subscription->save();
		/* translators: %s: email address. */
		$subscription->add_order_note( sprintf( __( 'Gift link ready for the giver to hand to %s.', 'newspack-plugin' ), self::get_recipient_email( $subscription ) ) );
		return $key;
	}

	/**
	 * The link a giver who delivers the gift themselves hands over, while the gift waits.
	 * Following it signs no one in: the recipient signs in with their own address.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string URL, or an empty string.
	 */
	public static function get_gift_link( \WC_Subscription $subscription ): string {
		$key = (string) $subscription->get_meta( self::META_LINK_KEY );
		if ( '' === $key || self::DELIVERY_SELF !== self::get_delivery( $subscription ) || ! self::is_valid_key( $subscription, $key ) ) {
			return '';
		}
		return self::get_open_url( $subscription, $key );
	}

	/**
	 * Hashes of the keys that open a gift, newest first. A gift stored before it kept
	 * several had one.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string[]
	 */
	private static function get_key_hashes( \WC_Subscription $subscription ): array {
		$stored = $subscription->get_meta( self::META_KEY );
		$hashes = is_array( $stored ) ? $stored : [ $stored ];
		return array_values( array_filter( array_map( 'strval', $hashes ) ) );
	}

	/**
	 * Hash a gift key with the address it's emailed to, so a link stops working once the
	 * recipient's account has another address: whoever reads the old inbox may not be them.
	 * A link the giver hands over is sent to no address, and signs no one in.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $key          Key.
	 * @return string
	 */
	private static function hash_key( \WC_Subscription $subscription, string $key ): string {
		$email = self::DELIVERY_SELF === self::get_delivery( $subscription ) ? '' : strtolower( self::get_recipient_email( $subscription ) );
		return \wp_hash( $key . '|' . $email, 'auth', 'sha256' );
	}

	/**
	 * Let a new key open the gift beside the last few, so a reminder doesn't stop the link
	 * in an earlier email working.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $key          New key.
	 */
	private static function add_key( \WC_Subscription $subscription, string $key ): void {
		$hashes = self::get_key_hashes( $subscription );
		array_unshift( $hashes, self::hash_key( $subscription, $key ) );
		$subscription->update_meta_data( self::META_KEY, array_slice( $hashes, 0, self::KEY_LIMIT ) );
	}

	/**
	 * Email the recipient a link to open the gift. Its link opens the gift beside the links
	 * of the last few emails; if sending fails, those keep working.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool Whether the email was sent.
	 */
	public static function send_received_email( \WC_Subscription $subscription ): bool {
		if ( ! self::send_gift_email( $subscription, self::EMAIL_RECEIVED ) ) {
			return false;
		}
		$subscription->update_meta_data( self::META_EMAIL_SENT, time() );
		$subscription->save();
		self::mark_delivered( $subscription );
		return true;
	}

	/**
	 * Send the recipient the gift email or a reminder, with a new key to open the gift.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $type         Email type.
	 * @return bool Whether the email was sent.
	 */
	private static function send_gift_email( \WC_Subscription $subscription, string $type ): bool {
		$email = self::get_recipient_email( $subscription );
		if ( ! $email ) {
			return false;
		}
		$key     = \wp_generate_password( 32, false );
		$note    = (string) $subscription->get_meta( self::META_NOTE );
		$giver   = self::get_giver_name( $subscription );
		$plan_id = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		$plan    = $plan_id ? \wc_get_product( $plan_id ) : null;
		$sent    = self::send_email(
			$type,
			$email,
			[
				'*GIVER_NAME*'       => $giver,
				'*GIVER_FIRST_NAME*' => self::get_first_word( $giver ),
				'*GIFT_DESCRIPTION*' => self::get_description( $subscription ),
				'*GIFT_NOTE*'        => '' === $note ? '' : sprintf(
					/* translators: 1: first name of the giver, 2: the note they wrote. */
					__( '%1$s wrote: “%2$s”', 'newspack-plugin' ),
					self::get_first_word( $giver ),
					$note
				),
				'*GIFT_MESSAGE*'     => $plan ? self::get_gift_terms( $plan )['message'] : '',
				'*GIFT_URL*'         => self::get_open_url( $subscription, $key ),
				'*GIFT_SIGN_IN*'     => self::get_sign_in_text( $subscription, $email ),
				'*RECIPIENT_EMAIL*'  => $email,
			]
		);
		if ( ! $sent ) {
			return false;
		}
		self::add_key( $subscription, $key );
		$subscription->save();
		$subscription->add_order_note(
			sprintf(
				self::EMAIL_REMINDER === $type
					/* translators: %s: email address. */
					? __( 'Gift reminder sent to %s.', 'newspack-plugin' )
					/* translators: %s: email address. */
					: __( 'Gift email sent to %s.', 'newspack-plugin' ),
				$email
			)
		);
		return true;
	}

	/**
	 * How the recipient signs in from the gift email: by starting the gift, for an
	 * account the gift created, or by signing in to the account they already had.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $email        Address the email goes to.
	 * @return string
	 */
	public static function get_sign_in_text( \WC_Subscription $subscription, string $email ): string {
		$recipient = \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) );
		return $recipient && self::can_sign_in_from_link( $subscription, $recipient )
			/* translators: %s: recipient email address. */
			? sprintf( __( 'Starting the gift signs you in as %s, so don’t forward this email.', 'newspack-plugin' ), $email )
			/* translators: %s: recipient email address. */
			: sprintf( __( 'To see the gift, sign in with %s.', 'newspack-plugin' ), $email );
	}

	/**
	 * URL of the link in the gift email. It lands on My Account, which takes
	 * the key off the address and shows the reader where to start the gift
	 * (see handle_link_visit()): following the link signs no one in and starts
	 * nothing by itself.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $key          Key emailed to the recipient.
	 * @return string
	 */
	public static function get_open_url( \WC_Subscription $subscription, string $key ): string {
		return \add_query_arg(
			[
				self::LINK_GIFT_ARG => $subscription->get_id(),
				self::LINK_KEY_ARG  => $key,
			],
			\wc_get_account_endpoint_url( 'subscriptions' )
		);
	}

	/**
	 * Whether a key opens a gift that is still waiting for its recipient.
	 *
	 * @param \WC_Subscription|mixed $subscription Gift.
	 * @param string                 $key          Key from the gift email.
	 * @return bool
	 */
	public static function is_valid_key( $subscription, string $key ): bool {
		if ( '' === $key || ! self::is_waiting( $subscription ) || ! WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) ) {
			return false;
		}
		$hash = self::hash_key( $subscription, $key );
		foreach ( self::get_key_hashes( $subscription ) as $stored ) {
			if ( hash_equals( $stored, $hash ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send a gift email. Values are plain text, since names and notes come from readers:
	 * they're escaped here, and the note keeps the giver's line breaks. A note paragraph
	 * left empty is taken out of the message, and so is the group paragraph unless the
	 * gift is a group.
	 *
	 * @param string $type         Email type.
	 * @param string $to           Recipient.
	 * @param array  $placeholders Plain-text values keyed by placeholder.
	 * @param bool   $is_group     Whether the gift is a group plan.
	 * @return bool
	 */
	private static function send_email( string $type, string $to, array $placeholders, bool $is_group = false ): bool {
		$tidy_message = function ( $args ) use ( $is_group ) {
			if ( isset( $args['message'] ) && is_string( $args['message'] ) ) {
				$args['message'] = self::remove_empty_paragraph( $args['message'], self::NOTE_PARAGRAPH_CLASS );
				$args['message'] = self::remove_empty_paragraph( $args['message'], self::MESSAGE_CLASS );
				$args['message'] = self::remove_empty_paragraph( $args['message'], self::OFFER_PARAGRAPH_CLASS );
				if ( ! $is_group ) {
					$args['message'] = self::remove_group_line( $args['message'] );
				}
			}
			return $args;
		};
		$values = [];
		foreach ( $placeholders as $template => $value ) {
			if ( '_URL*' === substr( $template, -5 ) ) {
				$value = \esc_url( $value );
			} elseif ( in_array( $template, [ '*GIFT_NOTE*', '*GIFT_MESSAGE*' ], true ) ) {
				$value = \nl2br( \esc_html( $value ), false );
			} else {
				$value = \esc_html( $value );
			}
			$values[] = [
				'template' => $template,
				'value'    => $value,
			];
		}
		\add_filter( 'wp_mail', $tidy_message );
		try {
			return (bool) Emails::send_email( $type, $to, $values );
		} finally {
			\remove_filter( 'wp_mail', $tidy_message );
		}
	}

	/**
	 * Take a paragraph left empty out of an email, such as the note's when the giver wrote
	 * none, so the email has no empty paragraph or gap where it would be.
	 *
	 * @param string $html       Email body.
	 * @param string $class_name Class of the paragraph.
	 * @return string
	 */
	public static function remove_empty_paragraph( string $html, string $class_name ): string {
		$pattern = '#<p\b[^>]*\bclass="[^"]*\b' . preg_quote( $class_name, '#' ) . '\b[^"]*"[^>]*>\s*</p>#';
		return (string) preg_replace( $pattern, '', $html );
	}

	/**
	 * Take the group paragraph out of an email sent for a gift that isn't a group.
	 *
	 * @param string $html Email body.
	 * @return string
	 */
	public static function remove_group_line( string $html ): string {
		$pattern = '#<p\b[^>]*\bclass="[^"]*\b' . preg_quote( self::GROUP_PARAGRAPH_CLASS, '#' ) . '\b[^"]*"[^>]*>.*?</p>\s*#s';
		return (string) preg_replace( $pattern, '', $html );
	}

	/**
	 * Start a gift: its one billing period runs from now, then it expires.
	 *
	 * A gift starts even if its plan was unpublished after it was bought, since
	 * it was paid for. A start that fails leaves the gift as it was, with its
	 * link still working.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool Whether the gift started.
	 */
	public static function activate( \WC_Subscription $subscription ): bool {
		if ( ! self::is_waiting( $subscription ) ) {
			return false;
		}
		$allow_start = function ( $can, $candidate ) use ( $subscription ) {
			return $candidate instanceof \WC_Subscription && $candidate->get_id() === $subscription->get_id() ? true : $can;
		};
		\add_filter( 'woocommerce_can_subscription_be_updated_to_active', $allow_start, 10, 2 );
		try {
			if ( ! $subscription->can_be_updated_to( 'active' ) ) {
				return false;
			}
			self::apply_recipient_names( $subscription );
			$now      = time();
			$end      = self::get_end_time( $subscription, $now );
			$previous = [
				'start'        => $subscription->get_date( 'start' ),
				'end'          => $subscription->get_date( 'end' ),
				'next_payment' => $subscription->get_date( 'next_payment' ),
			];
			$subscription->update_meta_data( self::META_OPENED, $now );
			try {
				// WCS works out the next payment from these dates while activating,
				// so they go in first, and come back out if activation fails.
				$subscription->delete_date( 'next_payment' );
				$subscription->update_dates(
					[
						'start' => gmdate( 'Y-m-d H:i:s', $now ),
						'end'   => gmdate( 'Y-m-d H:i:s', $end ),
					]
				);
				$subscription->update_status(
					'active',
					/* translators: %s: date the gift ends. */
					sprintf( __( 'The recipient started the gift. It runs until %s.', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $end ) )
				);
			} catch ( \Exception $e ) {
				self::restore_dates( $subscription, $previous );
				$subscription->delete_meta_data( self::META_OPENED );
				$subscription->save();
				Logger::error( 'Gift subscription could not start: ' . $e->getMessage() );
				return false;
			}
		} finally {
			\remove_filter( 'woocommerce_can_subscription_be_updated_to_active', $allow_start, 10 );
		}
		$subscription->delete_meta_data( self::META_KEY );
		$subscription->delete_meta_data( self::META_LINK_KEY );
		$subscription->set_requires_manual_renewal( true );
		$subscription->save();
		self::flush_cache();
		self::fill_recipient_shipping( $subscription );
		Gift_Group_Subscriptions::hand_over( $subscription );
		self::unschedule_delivery( $subscription );
		self::schedule_ending_email( $subscription );
		self::send_opened_email( $subscription );

		/**
		 * Fires when a gift recipient opens their gift.
		 *
		 * @param \WC_Subscription $subscription Gift.
		 */
		\do_action( 'newspack_gift_subscription_started', $subscription );
		return true;
	}

	/**
	 * Give the recipient's account the name the giver entered, as they open the gift. Only
	 * empty first and last names are filled, and the display name changes only while it's
	 * still the one made from the email address, so nothing the reader chose is replaced.
	 * Billing names are left alone.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function apply_recipient_names( \WC_Subscription $subscription ): void {
		$user = \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) );
		if ( ! $user ) {
			return;
		}
		$first_name = '' !== trim( (string) $user->first_name ) ? (string) $user->first_name : self::get_entered_first_name( $subscription );
		$last_name  = '' !== trim( (string) $user->last_name ) ? (string) $user->last_name : self::get_entered_last_name( $subscription );
		$update     = [];
		if ( $first_name !== (string) $user->first_name ) {
			$update['first_name'] = $first_name;
		}
		if ( $last_name !== (string) $user->last_name ) {
			$update['last_name'] = $last_name;
		}
		$display_name = trim( $first_name . ' ' . $last_name );
		if ( '' !== $display_name && Reader_Activation::has_email_derived_display_name( $user ) ) {
			$update['display_name'] = $display_name;
		}
		if ( empty( $update ) ) {
			return;
		}
		$updated = \wp_update_user( array_merge( [ 'ID' => $user->ID ], $update ) );
		if ( \is_wp_error( $updated ) ) {
			Logger::error( 'Gift recipient name could not be saved: ' . $updated->get_error_message() );
		}
	}

	/**
	 * When a gift started at a given time ends: one billing period later.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $from         Start time.
	 * @return int
	 */
	public static function get_end_time( \WC_Subscription $subscription, int $from ): int {
		return (int) \wcs_add_time( max( 1, (int) $subscription->get_billing_interval() ), (string) $subscription->get_billing_period(), $from );
	}

	/**
	 * Put back the dates a gift had before a failed start.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param array            $dates        Dates by type, 0 for none.
	 */
	private static function restore_dates( \WC_Subscription $subscription, array $dates ): void {
		foreach ( $dates as $type => $date ) {
			try {
				if ( $date ) {
					$subscription->update_dates( [ $type => $date ] );
				} else {
					$subscription->delete_date( $type );
				}
			} catch ( \Exception $e ) {
				Logger::error( 'Gift subscription date could not be restored: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Let the giver know the gift was opened.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	private static function send_opened_email( \WC_Subscription $subscription ): bool {
		if ( self::is_buyer_deleted( $subscription ) ) {
			return false;
		}
		$giver  = \get_userdata( Gift_Group_Subscriptions::get_giver_id( $subscription ) );
		$record = Gift_Group_Subscriptions::get_giver_record( $subscription );
		$to     = $giver ? $giver->user_email : ( $record ? $record->get_billing_email() : '' );
		if ( ! $to ) {
			return false;
		}
		return self::send_email(
			self::EMAIL_OPENED,
			$to,
			[
				'*RECIPIENT_NAME*'       => self::get_recipient_name( $subscription ),
				'*RECIPIENT_FIRST_NAME*' => self::get_recipient_first_name( $subscription ),
				'*GIFT_DESCRIPTION*'     => self::get_description( $subscription ),
				'*GIFT_URL*'             => $subscription->get_view_order_url(),
			]
		);
	}

	/**
	 * Handle the "Start gift" form the gift link shows. The key comes from the
	 * gift link cookie, never from the form, so no page carries it. The cookie
	 * is SameSite=Lax, so a form posted from another site arrives without it
	 * and opens nothing.
	 */
	public static function process_open_link(): void {
		$subscription_id = isset( $_POST[ self::LINK_GIFT_ARG ] ) ? absint( $_POST[ self::LINK_GIFT_ARG ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The gift link cookie is the check.
		$link            = self::get_link();
		if ( ! $subscription_id || $link['gift'] !== $subscription_id ) {
			\wp_safe_redirect( \add_query_arg( self::NOTICE_QUERY_ARG, 'link-expired', \wc_get_account_endpoint_url( 'subscriptions' ) ) );
			exit;
		}
		\wp_safe_redirect( self::open_gift( $subscription_id, $link['key'] ) );
		exit;
	}

	/**
	 * Start a gift from the "Start gift" dialog its link shows, with the key from its email,
	 * and say where to send the reader.
	 *
	 * The key is spent once the gift starts; a start that fails leaves the link working. A
	 * reader signed in to another account is refused, so a link can't switch accounts. A
	 * signed-out reader is signed in here, in the same step that starts the gift, and only
	 * to an account this gift created; if signing in fails, nothing starts and they're sent
	 * to sign in. Anyone else signed out is sent to sign in (see get_sign_in_url()), and
	 * lands on the gift with its "Start gift" confirmation open. A recipient signed in to an
	 * account that still has to verify its email address lands on the gift too, where My
	 * Account asks them to verify first.
	 *
	 * @param int    $subscription_id Gift ID.
	 * @param string $key             Key from the gift email.
	 * @return string URL to send the reader to.
	 */
	public static function open_gift( int $subscription_id, string $key ): string {
		$account_url  = \wc_get_account_endpoint_url( 'subscriptions' );
		$subscription = $subscription_id ? \wcs_get_subscription( $subscription_id ) : null;
		$recipient_id = self::is_gift( $subscription ) ? WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) : 0;
		$current_id   = \get_current_user_id();

		if ( ! self::is_valid_key( $subscription, $key ) ) {
			return $recipient_id && $current_id === $recipient_id ? $account_url : \add_query_arg( self::NOTICE_QUERY_ARG, 'link-used', $account_url );
		}
		$recipient = \get_userdata( $recipient_id );
		if ( ! $recipient ) {
			return $account_url;
		}
		if ( $current_id && $current_id !== $recipient_id ) {
			return \add_query_arg( self::NOTICE_QUERY_ARG, 'signed-in', $account_url );
		}
		if ( ! $current_id && ! self::can_sign_in_from_link( $subscription, $recipient ) ) {
			return self::get_sign_in_url( $subscription );
		}
		if ( $current_id && self::must_verify( $current_id ) ) {
			return self::get_start_url( $subscription );
		}
		if ( ! $current_id && ! self::sign_in_from_link( $recipient ) ) {
			return self::get_sign_in_url( $subscription );
		}

		if ( self::DELIVERY_SELF !== self::get_delivery( $subscription ) ) {
			Reader_Activation::set_reader_verified( $recipient );
		}
		$started = self::activate( $subscription );
		self::forget_link();
		return \add_query_arg(
			[
				self::NOTICE_QUERY_ARG => $started ? 'started' : 'start-failed',
				'gift'                 => $subscription->get_id(),
			],
			$started ? Gift_Group_Subscriptions::get_started_url( $subscription, $account_url ) : $account_url
		);
	}

	/**
	 * Where a signed-out recipient signs in before starting their gift: the homepage with
	 * the Audience Management sign-in modal open, the sign-in page when the publisher chose
	 * it, or My Account's own form when neither is available. Either way they come back to the gift with its "Start gift"
	 * confirmation open, since signing in starts nothing by itself. Neither address
	 * carries the gift's key: once signed in, the recipient's own account is what lets
	 * them start it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_sign_in_url( \WC_Subscription $subscription ): string {
		$account_url = \wc_get_account_endpoint_url( 'subscriptions' );
		$return_url  = self::get_start_url( $subscription );
		if ( Sign_In_Page::is_active() ) {
			return Sign_In_Page::get_url( $return_url );
		}
		if ( self::is_sign_in_modal_available() ) {
			return \add_query_arg( My_Account_Sign_In_Redirect::RETURN_PARAM, rawurlencode( $return_url ), \home_url( '/' ) ) . '#' . My_Account_Sign_In_Redirect::MODAL_HASH;
		}
		return \add_query_arg(
			[
				self::NOTICE_QUERY_ARG => 'sign-in',
				'redirect'             => rawurlencode( $return_url ),
			],
			$account_url
		);
	}

	/**
	 * Address of the gift with its "Start gift" confirmation open, where a recipient
	 * lands once they've signed in, or verified their email address.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_start_url( \WC_Subscription $subscription ): string {
		return \add_query_arg(
			[
				self::LINK_GIFT_ARG   => $subscription->get_id(),
				self::START_QUERY_ARG => $subscription->get_id(),
			],
			\wc_get_account_endpoint_url( 'subscriptions' )
		);
	}

	/**
	 * Whether a signed-in reader has to verify their email address before they can start
	 * a gift: My Account shows them only the prompt to verify, so a gift waits too.
	 *
	 * @param int $user_id Reader.
	 * @return bool
	 */
	public static function must_verify( int $user_id ): bool {
		return class_exists( __NAMESPACE__ . '\\WooCommerce_My_Account' ) && WooCommerce_My_Account::is_account_locked_for_user( $user_id );
	}

	/**
	 * Send the recipient who followed the gift link back to their gift once the email
	 * that verifies their account is used: the gift link cookie says which gift.
	 * The gift's address goes in the `redirect` argument rather than being the link
	 * itself, because the magic link handler only keeps a redirect's query string,
	 * and would drop the gift's own arguments from the link's address.
	 *
	 * @param string   $redirect_to Where the verification email takes the reader.
	 * @param \WP_User $user        Reader being verified.
	 * @return string
	 */
	public static function return_to_gift_after_verification( $redirect_to, $user ) {
		$link         = self::get_link();
		$subscription = $link['gift'] && function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $link['gift'] ) : null;
		if ( ! $subscription || ! $user instanceof \WP_User || ! self::is_recipient( $subscription, $user->ID ) || ! self::is_waiting( $subscription ) ) {
			return $redirect_to;
		}
		return \add_query_arg( 'redirect', rawurlencode( self::get_start_url( $subscription ) ), (string) $redirect_to );
	}

	/**
	 * Whether signed-out readers sign in through the Audience Management modal on the
	 * homepage, by the same test My Account uses for its own sign-in.
	 *
	 * @return bool
	 */
	private static function is_sign_in_modal_available(): bool {
		return My_Account_Sign_In_Redirect::signs_in_with_modal();
	}

	/**
	 * Let the gift's return URL through the sign-in modal, which otherwise only
	 * returns readers to account URLs with no query string.
	 *
	 * @param string[] $args Allowed query arguments.
	 * @return string[]
	 */
	public static function allow_sign_in_return_args( $args ): array {
		return array_merge( (array) $args, [ self::LINK_GIFT_ARG, self::START_QUERY_ARG ] );
	}

	/**
	 * Address of the homepage with a gift's "Start gift" dialog open over it. It carries the
	 * gift's ID only: its key stays in the gift link cookie.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_open_dialog_url( \WC_Subscription $subscription ): string {
		return \add_query_arg( self::LINK_GIFT_ARG, $subscription->get_id(), \home_url( '/' ) );
	}

	/**
	 * Whether a signed-out recipient following the gift link gets its "Start gift" dialog
	 * over the homepage: the link can sign them in, and the site signs readers in there
	 * rather than on My Account.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	private static function opens_over_homepage( \WC_Subscription $subscription ): bool {
		$recipient = \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) );
		return $recipient && self::can_sign_in_from_link( $subscription, $recipient ) && self::is_sign_in_modal_available();
	}

	/**
	 * Whether a signed-out recipient following the gift link goes to the sign-in modal
	 * rather than seeing the "Start gift" dialog: the link can't sign them in, and the
	 * site shows the modal.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	private static function signs_in_with_modal( \WC_Subscription $subscription ): bool {
		$recipient = \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) );
		return $recipient && ! self::can_sign_in_from_link( $subscription, $recipient ) && self::is_sign_in_modal_available();
	}

	/**
	 * Sign in the recipient the gift link was made for, without counting it as the account
	 * being used another way.
	 *
	 * @param \WP_User $recipient Recipient.
	 * @return bool Whether the recipient is signed in.
	 */
	private static function sign_in_from_link( \WP_User $recipient ): bool {
		self::$signing_in_from_link = true;
		try {
			$signed_in = Reader_Activation::set_current_reader( $recipient );
		} finally {
			self::$signing_in_from_link = false;
		}
		return ! \is_wp_error( $signed_in );
	}

	/**
	 * Whether the gift link may sign its recipient in: only to the account this
	 * gift created, only while that account can use magic links, and only until
	 * the account is used another way, by setting a password or signing in other
	 * than through the gift link. After that the link still shows the gift, and
	 * the reader signs in as usual. A link the giver hands over never signs anyone
	 * in, since the giver holds it too.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param \WP_User         $recipient    Recipient.
	 * @return bool
	 */
	private static function can_sign_in_from_link( \WC_Subscription $subscription, \WP_User $recipient ): bool {
		return self::DELIVERY_SELF !== self::get_delivery( $subscription )
			&& (int) $subscription->get_meta( self::META_CREATED_ACCOUNT ) === (int) $recipient->ID
			&& Magic_Link::can_magic_link( $recipient->ID )
			&& true === Reader_Activation::is_reader_without_password( $recipient )
			&& ! \get_user_meta( $recipient->ID, self::USER_META_SIGNED_IN, true );
	}

	/**
	 * Erase what the giver entered about the recipient when a gift's personal data is
	 * removed, as the gifting extension does for its own recipient data.
	 *
	 * @param \WC_Subscription|mixed $subscription Subscription.
	 */
	public static function remove_personal_data( $subscription ): void {
		if ( ! self::is_gift( $subscription ) ) {
			return;
		}
		foreach ( [ self::META_RECIPIENT_FIRST, self::META_RECIPIENT_LAST, self::META_RECIPIENT_NAME, self::META_RECIPIENT_EMAIL, self::META_NOTE, self::META_SHIPPING, '_recipient_user_email_address' ] as $key ) {
			$subscription->delete_meta_data( $key );
		}
		self::set_shipping( $subscription, [] );
		$subscription->save();
	}

	/**
	 * Add the exporter for what gifts hold beyond what WooCommerce Subscriptions exports, and
	 * keep the gifting extension's exporters from telling someone about a gift that hasn't
	 * reached them.
	 *
	 * @param array $exporters Personal data exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		foreach ( self::EXTENSION_EXPORTERS as $key ) {
			$callback = $exporters[ $key ]['callback'] ?? null;
			if ( is_callable( $callback ) ) {
				$exporters[ $key ]['callback'] = function ( $email_address, $page = 1 ) use ( $callback ) {
					return self::leave_out_undelivered_gifts( call_user_func( $callback, $email_address, $page ) );
				};
			}
		}
		$exporters['newspack-gift-subscriptions'] = [
			'exporter_friendly_name' => __( 'Gift subscriptions', 'newspack-plugin' ),
			'callback'               => [ __CLASS__, 'export_gift_data' ],
		];
		return $exporters;
	}

	/**
	 * Whether a gift has reached its recipient for sure: its email went out, its link was
	 * followed or it was started, and its giver didn't cancel it before that.
	 *
	 * @param \WC_Subscription|mixed $subscription Gift.
	 * @return bool
	 */
	private static function has_reached_recipient( $subscription ): bool {
		return self::is_gift( $subscription ) && ! self::is_canceled_by_giver( $subscription )
			&& ( $subscription->get_meta( self::META_DELIVERED ) || $subscription->get_meta( self::META_EMAIL_SENT ) || $subscription->get_meta( self::META_OPENED ) );
	}

	/**
	 * Take the gifts that haven't reached their recipient, and their orders, out of what the
	 * gifting extension exports about the recipient.
	 *
	 * @param array $response Exporter response.
	 * @return array
	 */
	private static function leave_out_undelivered_gifts( $response ) {
		if ( ! is_array( $response ) || empty( $response['data'] ) ) {
			return $response;
		}
		$response['data'] = array_values(
			array_filter(
				$response['data'],
				function ( $item ) {
					$parts = explode( '-', (string) ( $item['item_id'] ?? '' ) );
					$id    = absint( end( $parts ) );
					$gift  = 'order' === $parts[0] ? self::get_order_gift( $id ) : \wcs_get_subscription( $id );
					return ! self::is_gift( $gift ) || self::has_reached_recipient( $gift );
				}
			)
		);
		return $response;
	}

	/**
	 * Export the details a gift keeps: for its recipient, what its giver entered about them,
	 * once the gift has reached them; for its giver, who they gave it to and their note.
	 * Group gifts handed to their recipient have an exporter of their own for the giver.
	 *
	 * @param string $email_address Email address of the person to export.
	 * @param int    $page          Page of results, unused: every gift is exported at once.
	 * @return array Exporter response.
	 */
	public static function export_gift_data( $email_address, $page = 1 ): array {
		$user     = \get_user_by( 'email', (string) $email_address );
		$received = array_filter( self::get_gifts_received_by_email( (string) $email_address ), [ __CLASS__, 'has_reached_recipient' ] );
		$given    = array_filter(
			$user ? self::get_given_gifts( (int) $user->ID ) : [],
			fn( $gift ) => ! Gift_Group_Subscriptions::is_handed_over( $gift )
		);
		return [
			'data' => array_merge(
				array_map( fn( $gift ) => self::get_export_item( $gift, 'received', __( 'Gift subscriptions received', 'newspack-plugin' ) ), array_values( $received ) ),
				array_map( fn( $gift ) => self::get_export_item( $gift, 'given', __( 'Gift subscriptions given', 'newspack-plugin' ) ), array_values( $given ) )
			),
			'done' => true,
		];
	}

	/**
	 * A gift's entry in a personal data export.
	 *
	 * @param \WC_Subscription $gift  Gift.
	 * @param string           $side  `received` or `given`.
	 * @param string           $label Heading of the gifts on that side.
	 * @return array
	 */
	private static function get_export_item( \WC_Subscription $gift, string $side, string $label ): array {
		$shipping = (array) $gift->get_meta( self::META_SHIPPING );
		$fields   = [
			[ __( 'Subscription Number', 'newspack-plugin' ), (string) $gift->get_order_number() ],
			[ __( 'Gift', 'newspack-plugin' ), self::get_title( $gift ) ],
			[ __( 'Recipient name', 'newspack-plugin' ), trim( self::get_entered_first_name( $gift ) . ' ' . self::get_entered_last_name( $gift ) ) ],
			[ __( 'Recipient email', 'newspack-plugin' ), self::get_gift_email( $gift ) ],
			[ __( 'Gift note', 'newspack-plugin' ), (string) $gift->get_meta( self::META_NOTE ) ],
			[ __( 'Delivery address', 'newspack-plugin' ), implode( ', ', array_filter( array_map( 'strval', $shipping ) ) ) ],
		];
		$data     = [];
		foreach ( $fields as [ $name, $value ] ) {
			if ( '' !== $value ) {
				$data[] = [
					'name'  => $name,
					'value' => $value,
				];
			}
		}
		return [
			'group_id'    => 'newspack_gift_subscriptions_' . $side,
			'group_label' => $label,
			'item_id'     => 'subscription-' . $gift->get_id(),
			'data'        => $data,
		];
	}

	/**
	 * Add the eraser for gifts someone received. The gifting extension's own eraser, which
	 * would cancel the gift the giver paid for, leaves gifts alone (see
	 * erase_extension_gift_data()), so this one clears what a gift holds about its recipient.
	 *
	 * @param array $erasers Personal data erasers.
	 * @return array
	 */
	public static function register_recipient_eraser( $erasers ) {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		$erasers['newspack-gift-subscriptions-recipient'] = [
			'eraser_friendly_name' => __( 'Gift subscriptions received', 'newspack-plugin' ),
			'callback'             => [ __CLASS__, 'erase_recipient_data' ],
		];
		return $erasers;
	}

	/**
	 * Erase what the gifts someone received hold about them: the name, email address and note
	 * the giver entered. Follows the store's setting for erasing subscription data, as
	 * WooCommerce Subscriptions does for the subscriptions a person bought. The gift itself
	 * stays, since the giver paid for it. A gift that can still be paid for keeps the
	 * recipient's details, since once paid it has to be sent to them.
	 *
	 * @param string $email_address Email address of the person to erase.
	 * @param int    $page          Page of results, unused: every gift is handled at once.
	 * @return array Eraser response.
	 */
	public static function erase_recipient_data( $email_address, $page = 1 ): array {
		$response = [
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
		$gifts    = self::get_gifts_received_by_email( (string) $email_address );
		if ( ! $gifts ) {
			return $response;
		}
		$erasure_enabled = function_exists( 'wc_string_to_bool' ) && \wc_string_to_bool( \get_option( 'woocommerce_erasure_request_removes_subscription_data', 'no' ) );
		foreach ( $gifts as $gift ) {
			if ( ! $gift->get_meta( self::META_PAID ) && 'unpaid' === self::get_giver_state( $gift ) && $gift->get_parent() ) {
				/* translators: %s: subscription number. */
				$response['messages'][]     = sprintf( __( 'Kept the recipient’s personal data in gift subscription %s, which isn’t paid for yet.', 'newspack-plugin' ), $gift->get_order_number() );
				$response['items_retained'] = true;
				continue;
			}
			/** This filter is documented in WooCommerce Subscriptions' WCS_Privacy_Erasers. */
			if ( \apply_filters( 'woocommerce_privacy_erase_subscription_personal_data', $erasure_enabled, $gift ) ) {
				self::remove_personal_data( $gift );
				/* translators: %s: subscription number. */
				$response['messages'][]    = sprintf( __( 'Removed the recipient’s personal data from gift subscription %s.', 'newspack-plugin' ), $gift->get_order_number() );
				$response['items_removed'] = true;
			} else {
				/* translators: %s: subscription number. */
				$response['messages'][]     = sprintf( __( 'Kept the recipient’s personal data in gift subscription %s.', 'newspack-plugin' ), $gift->get_order_number() );
				$response['items_retained'] = true;
			}
		}
		self::$gifts_cache = [];
		return $response;
	}

	/**
	 * Run the gifting extension's eraser for subscriptions someone received through
	 * erase_extension_gift_data(). A gift is a one-off purchase, so neither side's erasure
	 * ends it.
	 *
	 * @param array $erasers Personal data erasers.
	 * @return array
	 */
	public static function wrap_extension_gift_eraser( $erasers ) {
		$callback = is_array( $erasers ) ? ( $erasers[ self::EXTENSION_ERASER ]['callback'] ?? null ) : null;
		if ( ! is_callable( $callback ) || [ __CLASS__, 'erase_extension_gift_data' ] === $callback ) {
			return $erasers;
		}
		self::$extension_gift_eraser                    = $callback;
		$erasers[ self::EXTENSION_ERASER ]['callback'] = [ __CLASS__, 'erase_extension_gift_data' ];
		return $erasers;
	}

	/**
	 * The gifting extension's eraser for subscriptions someone received, minus gifts. It
	 * cancels and anonymizes each one, which would take a gift from the giver who paid for
	 * it; erase_recipient_data() clears what a gift holds about its recipient instead, and
	 * reports it, so the extension's own report leaves gifts out.
	 *
	 * @param string $email_address Email address of the person to erase.
	 * @param int    $page          Page of results.
	 * @return array Eraser response.
	 */
	public static function erase_extension_gift_data( $email_address, $page = 1 ) {
		if ( ! is_callable( self::$extension_gift_eraser ) ) {
			return [
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => [],
				'done'           => true,
			];
		}
		$skipped        = [];
		$retained_other = false;
		$keep_gifts     = function ( $erase, $subscription ) use ( &$skipped, &$retained_other ) {
			if ( self::is_gift( $subscription ) ) {
				/* translators: %s: subscription number. */
				$skipped[] = sprintf( __( 'Personal data within subscription %s has been retained.', 'woocommerce-subscriptions' ), $subscription->get_order_number() ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Matches the extension's own message, to leave it out.
				return false;
			}
			$retained_other = $retained_other || ! $erase;
			return $erase;
		};
		\add_filter( 'woocommerce_privacy_erase_subscription_personal_data', $keep_gifts, PHP_INT_MAX, 2 );
		try {
			$response = call_user_func( self::$extension_gift_eraser, $email_address, $page );
		} finally {
			\remove_filter( 'woocommerce_privacy_erase_subscription_personal_data', $keep_gifts, PHP_INT_MAX );
		}
		if ( $skipped && is_array( $response ) ) {
			$response['messages']       = array_values( array_diff( (array) ( $response['messages'] ?? [] ), $skipped ) );
			$response['items_retained'] = $retained_other;
		}
		return $response;
	}

	/**
	 * Run WooCommerce Subscriptions' eraser for the subscriptions a person bought through
	 * erase_customer_subscription_data().
	 *
	 * @param array $erasers Personal data erasers.
	 * @return array
	 */
	public static function wrap_customer_eraser( $erasers ) {
		$callback = is_array( $erasers ) ? ( $erasers[ self::CUSTOMER_ERASER ]['callback'] ?? null ) : null;
		if ( ! is_callable( $callback ) || [ __CLASS__, 'erase_customer_subscription_data' ] === $callback ) {
			return $erasers;
		}
		self::$customer_eraser                      = $callback;
		$erasers[ self::CUSTOMER_ERASER ]['callback'] = [ __CLASS__, 'erase_customer_subscription_data' ];
		return $erasers;
	}

	/**
	 * WooCommerce Subscriptions' eraser for the subscriptions a person bought, minus ending
	 * their gifts. A gift is a one-off purchase, so the giver's erasure never ends it: the
	 * eraser would cancel it, which would take it from the recipient. When the store erases
	 * subscription data, the giver's own details on a gift are removed instead (see
	 * erase_giver_data()) and reported here. A gift that can still be paid for keeps them.
	 * A group gift handed to its recipient is no longer the giver's subscription, so it
	 * is looked up by its giver here: their details go (see
	 * Gift_Group_Subscriptions::erase_giver_data()), and the recipient keeps the group.
	 * The recipient's own erasure clears their details from it, and it keeps running.
	 *
	 * @param string $email_address Email address of the person to erase.
	 * @param int    $page          Page of results.
	 * @return array Eraser response.
	 */
	public static function erase_customer_subscription_data( $email_address, $page = 1 ) {
		if ( ! is_callable( self::$customer_eraser ) ) {
			return [
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => [],
				'done'           => true,
			];
		}
		$skipped         = [];
		$messages        = [];
		$retained        = false;
		$removed         = false;
		$erasure_enabled = function_exists( 'wc_string_to_bool' ) && \wc_string_to_bool( \get_option( 'woocommerce_erasure_request_removes_subscription_data', 'no' ) );
		$handle          = function ( $erase, $subscription ) use ( &$skipped, &$messages, &$retained, &$removed ) {
			if ( ! self::is_gift( $subscription ) ) {
				$retained = $retained || ! $erase;
				$removed  = $removed || $erase;
				return $erase;
			}
			if ( ! $erase ) {
				$retained = true;
				return false;
			}
			/* translators: %s: subscription number. */
			$skipped[] = sprintf( __( 'Personal data within subscription %s has been retained.', 'woocommerce-subscriptions' ), $subscription->get_order_number() ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Matches the extension's own message, to leave it out.
			if ( Gift_Group_Subscriptions::is_handed_over( $subscription ) ) {
				Gift_Group_Subscriptions::erase_owner_data( $subscription );
				/* translators: %s: subscription number. */
				$messages[] = sprintf( __( 'Removed the owner’s personal data from gift subscription %s. The gift keeps running.', 'newspack-plugin' ), $subscription->get_order_number() );
				$removed    = true;
				return false;
			}
			if ( ! $subscription->get_meta( self::META_PAID ) && 'unpaid' === self::get_giver_state( $subscription ) && $subscription->get_parent() ) {
				/* translators: %s: subscription number. */
				$messages[] = sprintf( __( 'Kept the giver’s personal data in gift subscription %s, which isn’t paid for yet.', 'newspack-plugin' ), $subscription->get_order_number() );
				$retained   = true;
				return false;
			}
			self::erase_giver_data( $subscription );
			/* translators: %s: subscription number. */
			$messages[] = sprintf( __( 'Removed the giver’s personal data from gift subscription %s. The gift keeps running.', 'newspack-plugin' ), $subscription->get_order_number() );
			$removed    = true;
			return false;
		};
		\add_filter( 'woocommerce_privacy_erase_subscription_personal_data', $handle, PHP_INT_MAX, 2 );
		try {
			$response = call_user_func( self::$customer_eraser, $email_address, $page );
		} finally {
			\remove_filter( 'woocommerce_privacy_erase_subscription_personal_data', $handle, PHP_INT_MAX );
		}
		if ( 1 === (int) $page ) {
			$user = \get_user_by( 'email', (string) $email_address );
			foreach ( $user ? Gift_Group_Subscriptions::get_handed_over_gifts( (int) $user->ID ) : [] as $gift ) {
				/** This filter is documented in WooCommerce Subscriptions' WCS_Privacy_Erasers. */
				if ( \apply_filters( 'woocommerce_privacy_erase_subscription_personal_data', $erasure_enabled, $gift ) ) {
					Gift_Group_Subscriptions::erase_giver_data( $gift );
					/* translators: %s: subscription number. */
					$messages[] = sprintf( __( 'Removed the giver’s personal data from gift subscription %s. The gift keeps running.', 'newspack-plugin' ), $gift->get_order_number() );
					$removed    = true;
				} else {
					/* translators: %s: subscription number. */
					$messages[] = sprintf( __( 'Kept the giver’s personal data in gift subscription %s.', 'newspack-plugin' ), $gift->get_order_number() );
					$retained   = true;
				}
			}
		}
		if ( is_array( $response ) ) {
			$response['messages']       = array_values( array_merge( array_diff( (array) ( $response['messages'] ?? [] ), $skipped ), $messages ) );
			$response['items_removed']  = $removed;
			$response['items_retained'] = $retained;
		}
		return $response;
	}

	/**
	 * Erase what a gift holds about the reader who bought it, as far as WooCommerce
	 * Subscriptions does for a subscription it erases: the billing and shipping details, the
	 * IP address and the user agent. The gift carries on for its recipient, who no longer
	 * sees the giver's name or email, and the giver is no longer told when it is opened, as
	 * when the giver deletes their account. The note is the giver's own writing, so it goes.
	 * The recipient's details stay, so an unopened gift can still be delivered, but not the
	 * delivery address the giver typed.
	 *
	 * Not touched: the subscription's order notes, which can name the giver; what other
	 * extensions erase through their own hooks, which don't fire for a gift; and the
	 * payment gateway's own data.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function erase_giver_data( \WC_Subscription $subscription ): void {
		if ( ! self::is_gift( $subscription ) ) {
			return;
		}
		foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode', 'state', 'country' ] as $field ) {
			$subscription->{"set_billing_$field"}( '' );
			$subscription->{"set_shipping_$field"}( '' );
		}
		$subscription->set_billing_phone( '' );
		$subscription->set_billing_email( '' );
		$subscription->set_customer_ip_address( '' );
		$subscription->set_customer_user_agent( '' );
		// WooCommerce's own mark of an erased record. Newspack Network checks it before it tells other sites who had a subscription.
		$subscription->update_meta_data( '_anonymized', 'yes' );
		$subscription->set_customer_id( 0 );
		$subscription->delete_meta_data( self::META_NOTE );
		$subscription->delete_meta_data( self::META_SHIPPING );
		$subscription->update_meta_data( self::META_BUYER_DELETED, time() );
		$subscription->save();
		// Left on, WooCommerce Subscriptions' retention clean-up would skip the gift, and the network would miss its next owner.
		$subscription->delete_meta_data( '_anonymized' );
		$subscription->save();
		self::flush_cache();
	}

	/**
	 * Gifts sent to an email address, or received by the account that has it now.
	 *
	 * @param string $email_address Email address.
	 * @return \WC_Subscription[]
	 */
	private static function get_gifts_received_by_email( string $email_address ): array {
		$email_address = \sanitize_email( $email_address );
		if ( '' === $email_address || ! function_exists( 'wcs_get_subscriptions' ) ) {
			return [];
		}
		$gifts = [];
		$user  = \get_user_by( 'email', $email_address );
		if ( $user ) {
			foreach ( self::get_received_gifts( (int) $user->ID ) as $gift ) {
				$gifts[ $gift->get_id() ] = $gift;
			}
		}
		foreach ( [ self::META_RECIPIENT_EMAIL, '_recipient_user_email_address' ] as $key ) {
			$found = \wcs_get_subscriptions(
				[
					'subscriptions_per_page' => -1,
					'subscription_status'    => 'any',
					'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						[
							'key'   => $key,
							'value' => $email_address,
						],
						[
							'key'   => self::META_GIFT,
							'value' => '1',
						],
					],
				]
			);
			foreach ( $found as $gift ) {
				if ( self::is_gift( $gift ) ) {
					$gifts[ $gift->get_id() ] = $gift;
				}
			}
		}
		ksort( $gifts );
		return array_values( $gifts );
	}

	/**
	 * Note that an account a gift created signed in other than through the gift link,
	 * so the link stops signing it in. Its owner is a reader from then on, whether or not the
	 * gift has reached them, so the account is announced if it wasn't yet.
	 *
	 * @param string        $user_login User login.
	 * @param \WP_User|null $user       User.
	 */
	public static function note_other_sign_in( $user_login, $user = null ): void {
		if ( self::$signing_in_from_link || ! $user instanceof \WP_User ) {
			return;
		}
		if ( self::REGISTRATION_METHOD === \get_user_meta( $user->ID, Reader_Activation::REGISTRATION_METHOD, true ) ) {
			\update_user_meta( $user->ID, self::USER_META_SIGNED_IN, time() );
			self::announce_registration( $user );
		}
	}

	/**
	 * Show what the gift link leads to. The recipient sees their gift, waiting for them to
	 * start it, or, while their account still has to verify its email address, is asked to
	 * verify, and the gift link cookie stays so that verifying brings them back. Following
	 * the link signs no one in and starts nothing. Anyone signed out whom the link can sign
	 * in, to an account the gift created, gets the "Start gift" dialog, which signs them in
	 * and starts the gift in one step: over the homepage when the site has the sign-in
	 * modal, otherwise on My Account. Anyone else signed out goes straight to the sign-in
	 * modal on the homepage, when the site has it, and comes back to the gift. Anyone
	 * signed in to another account is asked to sign out. Without the gift link cookie,
	 * which lasts an hour, the reader is asked to follow the link in the email again. The
	 * link of a gift its giver canceled only says the gift is no longer available.
	 *
	 * @param int $user_id Current reader.
	 */
	private static function handle_link_visit( int $user_id ): void {
		$subscription_id = isset( $_GET[ self::LINK_GIFT_ARG ] ) ? absint( $_GET[ self::LINK_GIFT_ARG ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only; nothing changes on this request.
		if ( ! $subscription_id ) {
			return;
		}
		self::prevent_caching();
		$link         = self::get_link();
		$subscription = \wcs_get_subscription( $subscription_id );
		if ( self::is_canceled_by_giver( $subscription ) && ! self::is_giver( $subscription, $user_id ) && ( $link['gift'] === $subscription_id || self::is_recipient( $subscription, $user_id ) ) ) {
			\wc_add_notice( self::get_link_notice( 'gift-canceled' ), 'notice' );
			if ( $link['gift'] === $subscription_id ) {
				self::forget_link();
			}
			return;
		}
		$handed_over = $subscription && self::DELIVERY_SELF === self::get_delivery( $subscription );
		if ( $handed_over && $link['gift'] === $subscription_id && ! self::is_giver( $subscription, $user_id ) && self::is_valid_key( $subscription, $link['key'] ) ) {
			self::mark_delivered( $subscription );
		}
		if ( $subscription && self::is_recipient( $subscription, $user_id ) ) {
			if ( ! $handed_over && self::must_verify( $user_id ) && $link['gift'] === $subscription_id && self::is_valid_key( $subscription, $link['key'] ) ) {
				// The key only ever reaches the recipient's inbox, so it proves access to their address.
				Reader_Activation::set_reader_verified( $user_id );
			}
			if ( self::must_verify( $user_id ) ) {
				if ( self::is_waiting( $subscription ) ) {
					$verify_url = My_Account_Sign_In_Redirect::get_verify_url( self::get_start_url( $subscription ) );
					if ( '' !== $verify_url ) {
						\wp_safe_redirect( $verify_url );
						exit;
					}
				}
			} elseif ( $link['gift'] === $subscription_id ) {
				self::forget_link();
			}
			return;
		}
		if ( $link['gift'] !== $subscription_id ) {
			\wc_add_notice( self::get_link_notice( $user_id ? 'signed-in' : 'link-expired' ), 'notice' );
		} elseif ( ! self::is_valid_key( $subscription, $link['key'] ) ) {
			\wc_add_notice( self::get_link_notice( 'link-used', (bool) $user_id ), 'notice' );
		} elseif ( $user_id ) {
			\wc_add_notice( self::get_link_notice( 'signed-in' ), 'notice' );
		} elseif ( ! \is_front_page() && self::opens_over_homepage( $subscription ) ) {
			\wp_safe_redirect( self::get_open_dialog_url( $subscription ) );
			exit;
		} elseif ( self::signs_in_with_modal( $subscription ) ) {
			\wp_safe_redirect( self::get_sign_in_url( $subscription ) );
			exit;
		} else {
			\add_action(
				'wp_footer',
				function () use ( $subscription ) {
					My_Account_Gift_Subscriptions::render_open_dialog( $subscription );
				}
			);
		}
	}

	/**
	 * Show a gift's "Start gift" dialog over the homepage, for the signed-out recipient
	 * who just followed its link (see handle_link_visit()). Anyone else who reaches the
	 * homepage with a gift's ID, such as a reader who has signed in since or whose gift
	 * link cookie expired, goes to My Account, which says what to do.
	 */
	public static function process_homepage_link_visit(): void {
		$subscription_id = isset( $_GET[ self::LINK_GIFT_ARG ] ) ? absint( $_GET[ self::LINK_GIFT_ARG ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only; nothing changes on this request.
		if ( ! $subscription_id || ! \is_front_page() || ( function_exists( 'is_account_page' ) && \is_account_page() ) ) {
			return;
		}
		self::prevent_caching();
		$link         = self::get_link();
		$subscription = \wcs_get_subscription( $subscription_id );
		$recipient    = $subscription ? \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) ) : false;
		if ( \is_user_logged_in() || $link['gift'] !== $subscription_id || ! self::is_valid_key( $subscription, $link['key'] ) || ! $recipient || ! self::can_sign_in_from_link( $subscription, $recipient ) ) {
			\wp_safe_redirect( \add_query_arg( self::LINK_GIFT_ARG, $subscription_id, \wc_get_account_endpoint_url( 'subscriptions' ) ) );
			exit;
		}
		\add_filter( 'newspack_popups_assess_has_disabled_popups', '__return_true' );
		\add_action(
			'wp_footer',
			function () use ( $subscription ) {
				My_Account_Gift_Subscriptions::render_open_dialog( $subscription );
			}
		);
	}

	/**
	 * Take the key off a gift link the reader just followed and keep it in a
	 * cookie for the visit, so no page address carries it, where analytics
	 * and browser history would record it. Once headers are sent, neither the
	 * cookie nor a redirect can go out, so the key stays where it is.
	 *
	 * @return string Address to send the reader to, or empty when the request carries no key.
	 */
	public static function take_key_off_link(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The key is checked when the gift opens.
		$subscription_id = isset( $_GET[ self::LINK_GIFT_ARG ] ) ? absint( $_GET[ self::LINK_GIFT_ARG ] ) : 0;
		$key             = isset( $_GET[ self::LINK_KEY_ARG ] ) ? \sanitize_text_field( \wp_unslash( $_GET[ self::LINK_KEY_ARG ] ) ) : '';
		// phpcs:enable
		if ( ! $subscription_id || '' === $key || headers_sent() ) {
			return '';
		}
		self::set_link_cookie( $subscription_id . ':' . $key, time() + self::LINK_COOKIE_TTL );
		return \remove_query_arg( self::LINK_KEY_ARG );
	}

	/**
	 * Keep a page that depends on the gift link cookie out of page caches, so
	 * no visitor is served what another one saw.
	 */
	private static function prevent_caching(): void {
		if ( function_exists( 'batcache_cancel' ) ) {
			\batcache_cancel();
		}
		\nocache_headers();
	}

	/**
	 * The gift link the reader followed this visit.
	 *
	 * @return array{gift: int, key: string}
	 */
	private static function get_link(): array {
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Set on the uncached My Account page.
		$value = isset( $_COOKIE[ self::LINK_COOKIE ] ) ? \sanitize_text_field( \wp_unslash( $_COOKIE[ self::LINK_COOKIE ] ) ) : '';
		$parts = explode( ':', $value, 2 );
		return [
			'gift' => absint( $parts[0] ),
			'key'  => $parts[1] ?? '',
		];
	}

	/**
	 * Forget the gift link once it did its job.
	 */
	private static function forget_link(): void {
		self::set_link_cookie( '', time() - YEAR_IN_SECONDS );
	}

	/**
	 * Set or clear the gift link cookie, for this request and the next.
	 *
	 * @param string $value   Gift ID and key, joined by a colon.
	 * @param int    $expires When the cookie expires.
	 */
	private static function set_link_cookie( string $value, int $expires ): void {
		if ( ! headers_sent() ) {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
			setcookie(
				self::LINK_COOKIE,
				$value,
				[
					'expires'  => $expires,
					'path'     => COOKIEPATH,
					'domain'   => COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				]
			);
		}
		if ( '' === $value ) {
			unset( $_COOKIE[ self::LINK_COOKIE ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		} else {
			$_COOKIE[ self::LINK_COOKIE ] = $value; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		}
	}

	/**
	 * Notice for where the gift link led.
	 *
	 * @param string $notice    Notice name.
	 * @param bool   $signed_in Whether the reader is signed in.
	 * @return string
	 */
	public static function get_link_notice( string $notice, bool $signed_in = false ): string {
		$notices = [
			'link-used'     => $signed_in
				? __( 'This gift link no longer works. To find the gift, sign out, then sign in with the address it was sent to.', 'newspack-plugin' )
				: __( 'This gift link no longer works. Sign in to see your gift.', 'newspack-plugin' ),
			'link-expired'  => __( 'To see your gift, use the link in the gift email again.', 'newspack-plugin' ),
			'signed-in'     => __( 'You’re signed in to a different account. Sign out, then use the gift link again.', 'newspack-plugin' ),
			'sign-in'       => __( 'Sign in to see your gift.', 'newspack-plugin' ),
			'gift-canceled' => __( 'This gift is no longer available.', 'newspack-plugin' ),
		];
		return $notices[ $notice ] ?? '';
	}

	/**
	 * Take the key off a gift link, handle the "Start gift" and "Resend email"
	 * forms, and show notices carried over from the gift link. A gift only ever
	 * starts from one of those forms.
	 */
	public static function process_account_requests(): void {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		$clean_url = self::take_key_off_link();
		if ( $clean_url ) {
			self::prevent_caching();
			\wp_safe_redirect( $clean_url );
			exit;
		}
		$user_id = \get_current_user_id();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only: these pick which notice to show.
		$notice      = isset( $_GET[ self::NOTICE_QUERY_ARG ] ) ? \sanitize_key( \wp_unslash( $_GET[ self::NOTICE_QUERY_ARG ] ) ) : '';
		$notice_gift = isset( $_GET['gift'] ) && $user_id ? \wcs_get_subscription( absint( $_GET['gift'] ) ) : null;
		// phpcs:enable
		if ( $notice_gift && ! self::is_recipient( $notice_gift, $user_id ) ) {
			$notice_gift = null;
		}
		if ( in_array( $notice, [ 'link-used', 'link-expired', 'signed-in', 'sign-in' ], true ) && ( ! $user_id || 'signed-in' === $notice ) ) {
			\wc_add_notice( self::get_link_notice( $notice ), 'notice' );
		} elseif ( 'started' === $notice && $notice_gift && $notice_gift->has_status( 'active' ) ) {
			self::add_started_notice( $notice_gift );
		}
		self::handle_link_visit( $user_id );
		if ( ! $user_id ) {
			return;
		}

		$action = isset( $_POST[ self::FORM_ACTION_FIELD ] ) ? \sanitize_key( \wp_unslash( $_POST[ self::FORM_ACTION_FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked per action below.
		if ( $action ) {
			$subscription_id = isset( $_POST['subscription_id'] ) ? absint( $_POST['subscription_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$nonce           = isset( $_POST['_wpnonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['_wpnonce'] ) ) : '';
			if ( ! \wp_verify_nonce( $nonce, self::FORM_ACTION_FIELD . '_' . $action . '_' . $subscription_id ) ) {
				return;
			}
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( 'start' === $action ) {
				self::handle_start( $subscription, $user_id );
			} elseif ( in_array( $action, self::GIVER_ACTIONS, true ) ) {
				self::handle_giver_action( $action, $subscription, $user_id );
			}
			return;
		}

		if ( 'start-failed' === $notice && $notice_gift && self::is_waiting( $notice_gift ) ) {
			self::add_start_failed_notice();
		}
	}

	/**
	 * Add the notice that a gift started.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	private static function add_started_notice( \WC_Subscription $subscription ): void {
		\wc_add_notice(
			/* translators: %s: date the gift ends. */
			sprintf( __( 'Your gift has started. It runs until %s.', 'newspack-plugin' ), My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'end' ) ) ),
			'success'
		);
	}

	/**
	 * Add the notice that a gift couldn't start.
	 */
	private static function add_start_failed_notice(): void {
		\wc_add_notice( __( 'We couldn’t start your gift. Try again later.', 'newspack-plugin' ), 'error' );
	}

	/**
	 * Start a gift the recipient chose to run beside their own subscription.
	 *
	 * @param \WC_Subscription|false $subscription Gift.
	 * @param int                    $user_id      Reader.
	 */
	private static function handle_start( $subscription, int $user_id ): void {
		if ( ! $subscription || ! self::is_recipient( $subscription, $user_id ) ) {
			return;
		}
		$account_url = \wc_get_account_endpoint_url( 'subscriptions' );
		\wp_safe_redirect( self::start_gift( $subscription, $user_id ) ? Gift_Group_Subscriptions::get_started_url( $subscription, $account_url ) : $account_url );
		exit;
	}

	/**
	 * Start a waiting gift for its recipient, and say so. A recipient who still has to
	 * verify their email address can't start it yet.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      Reader asking.
	 * @return bool Whether the gift started.
	 */
	public static function start_gift( \WC_Subscription $subscription, int $user_id ): bool {
		if ( ! self::is_recipient( $subscription, $user_id ) || ! self::is_waiting( $subscription ) || self::must_verify( $user_id ) ) {
			return false;
		}
		if ( ! self::activate( $subscription ) ) {
			self::add_start_failed_notice();
			return false;
		}
		self::add_started_notice( $subscription );
		return true;
	}

	/**
	 * Handle a giver's form on an unopened gift's page: send its email again, send it now,
	 * change the address it goes to, or cancel it. Each one says how it went, back on the
	 * gift's page.
	 *
	 * @param string                 $action       Action.
	 * @param \WC_Subscription|false $subscription Gift.
	 * @param int                    $user_id      Reader.
	 */
	private static function handle_giver_action( string $action, $subscription, int $user_id ): void {
		if ( ! $subscription || ! self::is_giver( $subscription, $user_id ) ) {
			return;
		}
		if ( 'resend' === $action ) {
			self::resend_email( $subscription, $user_id );
		} elseif ( 'send-now' === $action ) {
			self::send_now( $subscription, $user_id );
		} elseif ( 'change-recipient' === $action ) {
			$email = isset( $_POST[ self::FIELD_NEW_EMAIL ] ) ? \sanitize_email( \wp_unslash( $_POST[ self::FIELD_NEW_EMAIL ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in process_account_requests().
			self::change_recipient( $subscription, $email, $user_id );
		} elseif ( 'cancel' === $action ) {
			self::cancel_gift( $subscription, $user_id );
		}
		\wp_safe_redirect( $subscription->get_view_order_url() );
		exit;
	}

	/**
	 * Whether the giver can send the gift email again: they can, up to a few
	 * times, while the gift waits.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function can_resend( \WC_Subscription $subscription ): bool {
		return self::is_waiting( $subscription ) && (int) $subscription->get_meta( self::META_RESENDS ) < self::RESEND_LIMIT;
	}

	/**
	 * Send the gift email again for its giver, at most once every few minutes
	 * and a few times in all, and say how it went.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      Reader asking.
	 * @return bool Whether the email was sent.
	 */
	public static function resend_email( \WC_Subscription $subscription, int $user_id ): bool {
		if ( ! self::is_giver( $subscription, $user_id ) || ! self::is_waiting( $subscription ) || ! self::is_delivered( $subscription ) || self::DELIVERY_SELF === self::get_delivery( $subscription ) ) {
			return false;
		}
		if ( ! self::can_resend( $subscription ) ) {
			\wc_add_notice( self::get_resend_limit_text( $subscription ), 'notice' );
			return false;
		}
		$last_sent = (int) $subscription->get_meta( self::META_EMAIL_SENT );
		if ( $last_sent && time() - $last_sent < self::RESEND_INTERVAL ) {
			\wc_add_notice( __( 'You sent this email a few minutes ago. Try again later.', 'newspack-plugin' ), 'notice' );
			return false;
		}
		if ( ! self::send_received_email( $subscription ) ) {
			\wc_add_notice( __( 'We couldn’t send the email. Try again later.', 'newspack-plugin' ), 'error' );
			return false;
		}
		$subscription->update_meta_data( self::META_RESENDS, (int) $subscription->get_meta( self::META_RESENDS ) + 1 );
		$subscription->save();
		\wc_add_notice( __( 'We sent the gift email again.', 'newspack-plugin' ), 'success' );
		return true;
	}

	/**
	 * What a giver can do once they can't resend the gift email.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_resend_limit_text( \WC_Subscription $subscription ): string {
		return sprintf(
			/* translators: 1: first name of the person the gift is for, 2: email address the gift was sent to. */
			__( 'You can’t send the email again. Ask %1$s to sign in with %2$s to find the gift.', 'newspack-plugin' ),
			self::get_recipient_first_name( $subscription ),
			self::get_gift_email( $subscription )
		);
	}

	/**
	 * Whether the giver can have a gift emailed now: one they meant to hand over
	 * themselves, or one whose email waits for its date.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function can_send_now( \WC_Subscription $subscription ): bool {
		if ( ! self::is_waiting( $subscription ) ) {
			return false;
		}
		$delivery = self::get_delivery( $subscription );
		return self::DELIVERY_SELF === $delivery || ( self::DELIVERY_SCHEDULED === $delivery && ! $subscription->get_meta( self::META_EMAIL_SENT ) );
	}

	/**
	 * Email a gift now for its giver, in place of the link they were to hand over or of the
	 * email waiting for its date. A link they copied stops working once the email is sent.
	 * Within the same limits as sending the email again.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      Reader asking.
	 * @return bool Whether the email was sent.
	 */
	public static function send_now( \WC_Subscription $subscription, int $user_id ): bool {
		if ( ! self::is_giver( $subscription, $user_id ) || ! self::can_send_now( $subscription ) ) {
			return false;
		}
		if ( ! self::can_resend( $subscription ) ) {
			\wc_add_notice( self::get_resend_limit_text( $subscription ), 'notice' );
			return false;
		}
		$delivery      = self::get_delivery( $subscription );
		$link_key      = (string) $subscription->get_meta( self::META_LINK_KEY );
		$hashes        = $subscription->get_meta( self::META_KEY );
		$was_delivered = (bool) $subscription->get_meta( self::META_DELIVERED );
		self::unschedule_delivery( $subscription );
		$subscription->update_meta_data( self::META_DELIVERY, self::DELIVERY_EMAIL );
		if ( self::DELIVERY_SELF === $delivery ) {
			$subscription->delete_meta_data( self::META_LINK_KEY );
			$subscription->delete_meta_data( self::META_KEY );
		}
		$subscription->save();
		if ( ! self::send_received_email( $subscription ) ) {
			$subscription->update_meta_data( self::META_DELIVERY, $delivery );
			if ( '' !== $link_key ) {
				$subscription->update_meta_data( self::META_LINK_KEY, $link_key );
				$subscription->update_meta_data( self::META_KEY, $hashes );
			}
			$subscription->save();
			if ( self::DELIVERY_SCHEDULED === $delivery ) {
				self::deliver( $subscription );
			}
			\wc_add_notice( __( 'We couldn’t send the email. Try again later.', 'newspack-plugin' ), 'error' );
			return false;
		}
		if ( $was_delivered ) {
			self::schedule_reminders( $subscription, time() );
		}
		/* translators: %s: email address the gift went to. */
		\wc_add_notice( sprintf( __( 'We emailed the gift to %s.', 'newspack-plugin' ), self::get_gift_email( $subscription ) ), 'success' );
		return true;
	}

	/**
	 * Why a giver can't send an unopened gift to a new address, or an empty string when they
	 * can. It never says whether the address has an account. Changing the address counts
	 * towards the times the gift email can be sent again, and waits a few minutes after the
	 * last change.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $email        New address.
	 * @param int              $user_id      Giver.
	 * @return string
	 */
	public static function get_new_recipient_error( \WC_Subscription $subscription, string $email, int $user_id ): string {
		if ( ! \is_email( $email ) ) {
			return __( 'Enter a valid email address.', 'newspack-plugin' );
		}
		$giver = \get_userdata( $user_id );
		$current = self::has_lost_recipient( $subscription ) ? [] : [ self::get_gift_email( $subscription ), self::get_recipient_email( $subscription ) ];
		foreach ( [ ...$current, $giver ? $giver->user_email : '' ] as $taken ) {
			if ( '' !== (string) $taken && 0 === strcasecmp( $email, (string) $taken ) ) {
				return __( 'Enter a different email address.', 'newspack-plugin' );
			}
		}
		if ( (int) $subscription->get_meta( self::META_RESENDS ) >= self::RESEND_LIMIT ) {
			return __( 'You can’t change this gift’s email address again.', 'newspack-plugin' );
		}
		$changed = (int) $subscription->get_meta( self::META_CHANGED );
		if ( $changed && time() - $changed < self::RESEND_INTERVAL ) {
			return __( 'You changed this gift a few minutes ago. Try again later.', 'newspack-plugin' );
		}
		if ( self::has_reached_unopened_limit( $email ) ) {
			return self::get_unopened_limit_notice();
		}
		return '';
	}

	/**
	 * Send an unopened gift to a new address for its giver. The gift moves to the account
	 * with that address, or to a new one, and reaches it the way the giver chose: emailed
	 * now, emailed on its date, or by a new link for the giver to hand over. Links to the
	 * old address stop working, and the account the gift made for it is removed if it was
	 * never used.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $email        New address.
	 * @param int              $user_id      Reader asking.
	 * @return bool Whether the gift moved to the new address.
	 */
	public static function change_recipient( \WC_Subscription $subscription, string $email, int $user_id ): bool {
		if ( ! self::is_giver( $subscription, $user_id ) || ! self::is_waiting( $subscription ) ) {
			return false;
		}
		$error = self::get_new_recipient_error( $subscription, $email, $user_id );
		if ( '' !== $error ) {
			\wc_add_notice( $error, 'error' );
			return false;
		}
		$old_email = self::get_gift_email( $subscription );
		$old_id    = WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription );
		$created   = (int) $subscription->get_meta( self::META_CREATED_ACCOUNT );
		$new_id    = (int) \email_exists( $email );
		$is_new    = false;
		if ( ! $new_id ) {
			$new_id = self::create_recipient_account( $email );
			$is_new = (bool) $new_id;
		}
		if ( ! $new_id || ! class_exists( 'WCS_Gifting' ) ) {
			\wc_add_notice( __( 'We couldn’t change the email address. Try again later.', 'newspack-plugin' ), 'error' );
			return false;
		}
		self::unschedule_delivery( $subscription );
		foreach ( [ self::META_KEY, self::META_LINK_KEY, self::META_DELIVERED, self::META_EMAIL_SENT ] as $key ) {
			$subscription->delete_meta_data( $key );
		}
		$subscription->update_meta_data( '_recipient_user_email_address', $email );
		$subscription->update_meta_data( self::META_RECIPIENT_EMAIL, $email );
		if ( $is_new ) {
			$subscription->update_meta_data( self::META_CREATED_ACCOUNT, $new_id );
		} else {
			$subscription->delete_meta_data( self::META_CREATED_ACCOUNT );
		}
		$subscription->update_meta_data( self::META_CHANGED, time() );
		$subscription->update_meta_data( self::META_RESENDS, (int) $subscription->get_meta( self::META_RESENDS ) + 1 );
		self::set_shipping( $subscription, [] );
		$subscription->save();
		\WCS_Gifting::set_recipient_user( $subscription, $new_id );
		self::flush_cache();
		/* translators: 1: email address the gift was for, 2: email address it is for now. */
		$subscription->add_order_note( sprintf( __( 'Gift recipient changed from %1$s to %2$s by the giver.', 'newspack-plugin' ), $old_email, $email ) );
		if ( $old_id && $old_id !== $new_id ) {
			self::maybe_remove_unused_recipient_account( $old_id, $created, $subscription );
		}
		$delivered = self::deliver( $subscription );
		$send_at   = self::get_send_at( $subscription );
		if ( self::DELIVERY_SELF === self::get_delivery( $subscription ) ) {
			$delivered
				? \wc_add_notice( __( 'Email address changed. Copy the new link to give them.', 'newspack-plugin' ), 'success' )
				: \wc_add_notice( __( 'We couldn’t change the email address. Try again later.', 'newspack-plugin' ), 'error' );
		} elseif ( $send_at ) {
			/* translators: 1: email address the gift goes to, 2: date it is emailed. */
			\wc_add_notice( sprintf( __( 'We’ll email the gift to %1$s on %2$s.', 'newspack-plugin' ), $email, My_Account_Donations::format_timestamp( $send_at ) ), 'success' );
		} elseif ( $delivered ) {
			/* translators: %s: email address the gift went to. */
			\wc_add_notice( sprintf( __( 'We emailed the gift to %s.', 'newspack-plugin' ), $email ), 'success' );
		} else {
			\wc_add_notice( __( 'We changed the email address but couldn’t send the email. Try again later.', 'newspack-plugin' ), 'error' );
		}
		return true;
	}

	/**
	 * Delete the account a gift made for its recipient once the gift no longer goes to it,
	 * when nobody ever used it: it was never signed in to, never verified, never given a
	 * password, never announced as a new reader, and holds no order, subscription or other
	 * gift. Any other account is kept, just without the gift.
	 *
	 * @param int              $user_id      Account the gift went to.
	 * @param int              $created      Account the gift made, if any.
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool Whether the account was deleted.
	 */
	public static function maybe_remove_unused_recipient_account( int $user_id, int $created, \WC_Subscription $subscription ): bool {
		$user = $user_id && $created === $user_id ? \get_userdata( $user_id ) : false;
		if ( ! $user || ! Reader_Activation::is_user_reader( $user ) ) {
			return false;
		}
		if ( \get_user_meta( $user_id, self::USER_META_SIGNED_IN, true )
			|| ! \get_user_meta( $user_id, self::USER_META_UNANNOUNCED, true )
			|| \get_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true )
			|| true !== Reader_Activation::is_reader_without_password( $user ) ) {
			return false;
		}
		if ( function_exists( 'wc_get_orders' ) && \wc_get_orders(
			[
				'customer_id' => $user_id,
				'limit'       => 1,
				'return'      => 'ids',
			]
		) ) {
			return false;
		}
		self::flush_cache();
		$others = function ( $subscriptions ) use ( $subscription ) {
			foreach ( (array) $subscriptions as $other ) {
				if ( $other && (int) $other->get_id() !== (int) $subscription->get_id() ) {
					return true;
				}
			}
			return false;
		};
		if ( ( function_exists( 'wcs_get_users_subscriptions' ) && $others( \wcs_get_users_subscriptions( $user_id ) ) ) || $others( self::get_received_gifts( $user_id ) ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		// Nobody ever used the account, so its email's ESP contact and its accounts on other
		// network sites aren't this deletion's to remove or blank.
		\add_filter( 'newspack_reader_delete_sync', '__return_false' );
		\add_filter( 'newspack_network_process_user_deleted', '__return_false' );
		$watcher = class_exists( '\Newspack_Network\User_Update_Watcher' );
		if ( $watcher ) {
			$watching = \Newspack_Network\User_Update_Watcher::$enabled;
			\Newspack_Network\User_Update_Watcher::$enabled = false;
		}
		try {
			$deleted = \wp_delete_user( $user_id );
		} finally {
			\remove_filter( 'newspack_reader_delete_sync', '__return_false' );
			\remove_filter( 'newspack_network_process_user_deleted', '__return_false' );
			if ( $watcher ) {
				\Newspack_Network\User_Update_Watcher::$enabled = $watching;
			}
		}
		if ( ! $deleted ) {
			return false;
		}
		self::flush_cache();
		/* translators: %s: email address. */
		$subscription->add_order_note( sprintf( __( 'The unused account made for %s was deleted.', 'newspack-plugin' ), $user->user_email ) );
		return true;
	}

	/**
	 * Whether the giver can still cancel a gift: while it waits, and until the publisher
	 * completes an order that ships, since something may be on its way by then.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function can_cancel( \WC_Subscription $subscription ): bool {
		if ( ! self::is_waiting( $subscription ) ) {
			return false;
		}
		$order = $subscription->get_parent();
		return ! ( $order->has_status( 'completed' ) && $order->needs_shipping_address() );
	}

	/**
	 * Cancel an unopened gift for its giver, and refund its payment: through the payment
	 * gateway when it can refund, otherwise by flagging the order for the publisher to
	 * refund by hand. Its links stop working, and the account the gift made for its
	 * recipient is removed if it was never used.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      Reader asking.
	 * @return string `refunded`, `refund-needed` or `free` once canceled, or an empty string.
	 */
	public static function cancel_gift( \WC_Subscription $subscription, int $user_id ): string {
		if ( ! self::is_giver( $subscription, $user_id ) || ! self::can_cancel( $subscription ) ) {
			return '';
		}
		$recipient_id = WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription );
		$created      = (int) $subscription->get_meta( self::META_CREATED_ACCOUNT );
		$subscription->update_meta_data( self::META_CANCELLED, time() );
		$subscription->save();
		try {
			$subscription->update_status( 'cancelled', __( 'Gift canceled by the giver.', 'newspack-plugin' ) );
		} catch ( \Exception $e ) {
			Logger::error( 'Gift subscription could not be canceled: ' . $e->getMessage() );
			$subscription->delete_meta_data( self::META_CANCELLED );
			$subscription->save();
			\wc_add_notice( __( 'We couldn’t cancel the gift. Try again later.', 'newspack-plugin' ), 'error' );
			return '';
		}
		$subscription->delete_meta_data( self::META_KEY );
		$subscription->delete_meta_data( self::META_LINK_KEY );
		$subscription->save();
		self::unschedule_delivery( $subscription );
		$price   = self::format_refund_amount( $subscription );
		$outcome = self::refund_canceled_gift( $subscription );
		self::maybe_remove_unused_recipient_account( $recipient_id, $created, $subscription );
		self::settle_recipient( $subscription );
		self::flush_cache();
		$notices = [
			/* translators: %s: amount refunded. */
			'refunded'      => sprintf( __( 'Gift canceled. We’ve refunded your %s.', 'newspack-plugin' ), $price ),
			/* translators: %s: amount to be refunded. */
			'refund-needed' => sprintf( __( 'Gift canceled. You’ll get your %s back.', 'newspack-plugin' ), $price ),
			'free'          => __( 'Gift canceled.', 'newspack-plugin' ),
		];
		\wc_add_notice( $notices[ $outcome ], 'success' );
		return $outcome;
	}

	/**
	 * A gift's refundable amount as plain text in the order's currency, for reader copy.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function format_refund_amount( \WC_Subscription $subscription ): string {
		$order    = $subscription->get_parent();
		$currency = $order ? $order->get_currency() : '';
		return html_entity_decode( \wp_strip_all_tags( \wc_price( self::get_refundable_amount( $subscription ), [ 'currency' => $currency ] ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * How much of a gift's payment can be refunded.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return float
	 */
	public static function get_refundable_amount( \WC_Subscription $subscription ): float {
		$order = $subscription->get_parent();
		return $order ? max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() ) : 0.0;
	}

	/**
	 * Whether the payment gateway of a gift's order can refund it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function can_refund_automatically( \WC_Subscription $subscription ): bool {
		$order   = $subscription->get_parent();
		$gateway = $order && function_exists( 'wc_get_payment_gateway_by_order' ) ? \wc_get_payment_gateway_by_order( $order ) : false;
		return $gateway && is_callable( [ $gateway, 'supports' ] ) && $gateway->supports( 'refunds' ) && function_exists( 'wc_create_refund' );
	}

	/**
	 * Refund what was paid for a canceled gift, or flag its order for a refund by hand when
	 * the gateway can't refund it or the refund fails. An order that ships and has nothing to
	 * refund is canceled, so nobody sends it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string `refunded`, `refund-needed` or `free`.
	 */
	private static function refund_canceled_gift( \WC_Subscription $subscription ): string {
		$order  = $subscription->get_parent();
		$amount = self::get_refundable_amount( $subscription );
		if ( ! $order || $amount <= 0 ) {
			if ( self::is_shipped_gift_order( $order ) && $order->has_status( 'processing' ) ) {
				$order->update_status( 'cancelled', __( 'Gift canceled by the giver.', 'newspack-plugin' ) );
			}
			return 'free';
		}
		if ( self::can_refund_automatically( $subscription ) ) {
			try {
				$refund = \wc_create_refund(
					[
						'order_id'       => $order->get_id(),
						'amount'         => $amount,
						'reason'         => __( 'Gift canceled by the giver.', 'newspack-plugin' ),
						'refund_payment' => true,
						'restock_items'  => false,
					]
				);
			} catch ( \Exception $e ) {
				$refund = new \WP_Error( 'newspack_gift_refund', $e->getMessage() );
			}
			if ( ! \is_wp_error( $refund ) ) {
				return 'refunded';
			}
			Logger::error( 'Gift refund failed: ' . $refund->get_error_message() );
		}
		$order->update_meta_data( self::ORDER_META_REFUND, 1 );
		$order->save();
		$note = self::is_shipped_gift_order( $order )
			/* translators: %s: amount to refund. */
			? __( 'The giver canceled this gift. Don’t ship it, and refund %s by hand.', 'newspack-plugin' )
			/* translators: %s: amount to refund. */
			: __( 'The giver canceled this gift. Refund %s by hand.', 'newspack-plugin' );
		$order->add_order_note( sprintf( $note, self::format_refund_amount( $subscription ) ) );
		return 'refund-needed';
	}

	/**
	 * How many orders of canceled gifts still need a refund by hand. None on a site that never
	 * turned gifts on. wc_get_orders() drops the meta query on a store that keeps orders as
	 * posts, so it would count every order there.
	 *
	 * @return int
	 */
	public static function count_refund_needed_orders(): int {
		if ( ! function_exists( 'wcs_get_orders_with_meta_query' ) || false === \get_option( self::ENABLE_OPTION ) ) {
			return 0;
		}
		$result = \wcs_get_orders_with_meta_query(
			[
				'limit'      => 1,
				'paginate'   => true,
				'return'     => 'ids',
				'type'       => 'shop_order',
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::ORDER_META_REFUND,
						'value' => '1',
					],
				],
			]
		);
		return is_object( $result ) ? (int) $result->total : 0;
	}

	/**
	 * Orders screen listing only the orders of canceled gifts that need a refund.
	 *
	 * @return string
	 */
	public static function get_refund_needed_orders_url(): string {
		$uses_hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return \add_query_arg( self::REFUND_QUERY_ARG, '1', \admin_url( $uses_hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' ) );
	}

	/**
	 * Tell the publisher, on the dashboard and the orders screen, how many canceled gifts
	 * they still have to refund by hand.
	 */
	public static function render_refund_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'dashboard', 'woocommerce_page_wc-orders', 'edit-shop_order' ], true ) || ! \current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$count = self::count_refund_needed_orders();
		if ( ! $count ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<?php
				/* translators: %s: number of canceled gifts. */
				echo esc_html( sprintf( _n( '%s canceled gift needs a refund.', '%s canceled gifts need a refund.', $count, 'newspack-plugin' ), number_format_i18n( $count ) ) );
				?>
			</p>
			<p><a class="button" href="<?php echo esc_url( self::get_refund_needed_orders_url() ); ?>"><?php esc_html_e( 'View Orders', 'newspack-plugin' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Whether the orders screen is asked for the orders of canceled gifts that need a refund.
	 *
	 * @return bool
	 */
	private static function is_refund_needed_filter(): bool {
		return \is_admin() && isset( $_GET[ self::REFUND_QUERY_ARG ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only: it filters a list.
	}

	/**
	 * List only the orders of canceled gifts that need a refund, on the orders screen.
	 *
	 * @param array $args Order query arguments.
	 * @return array
	 */
	public static function filter_refund_needed_orders( $args ) {
		if ( ! self::is_refund_needed_filter() ) {
			return $args;
		}
		$args['meta_query']   = (array) ( $args['meta_query'] ?? [] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args['meta_query'][] = [
			'key'   => self::ORDER_META_REFUND,
			'value' => '1',
		];
		return $args;
	}

	/**
	 * The same, on the orders screen of a site that keeps orders as posts.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_refund_needed_order_posts( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) || ! self::is_refund_needed_filter() ) {
			return;
		}
		$query->set( 'meta_key', self::ORDER_META_REFUND ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$query->set( 'meta_value', '1' ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	}

	/**
	 * Stop asking for a refund once the refunds recorded on the order cover what was paid.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function clear_refund_needed( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? \wc_get_order( $order_id ) : null;
		if ( ! $order || ! $order->get_meta( self::ORDER_META_REFUND ) ) {
			return;
		}
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) \wc_get_price_decimals() : 2;
		if ( round( (float) $order->get_total() - (float) $order->get_total_refunded(), $decimals ) <= 0 ) {
			$order->delete_meta_data( self::ORDER_META_REFUND );
			$order->save();
		}
	}

	/**
	 * While gifts are on, we decide which plans can be given, whatever the gifting
	 * extension's own default says: its "This is a gift" checkbox shows only on plans
	 * that can be given, and ticking it makes one of our gifts. A variable plan keeps it
	 * while any of its variations can be given; each variation is checked on its own.
	 * With gifts off, the extension decides as before.
	 *
	 * @param bool        $is_giftable Whether the product is giftable.
	 * @param \WC_Product $product     Product.
	 * @return bool
	 */
	public static function filter_giftable_product( $is_giftable, $product ) {
		if ( ! self::is_enabled() || ! $product instanceof \WC_Product ) {
			return $is_giftable;
		}
		if ( $product->is_type( 'variable-subscription' ) ) {
			foreach ( $product->get_children() as $variation_id ) {
				if ( self::is_giftable_product( $variation_id ) ) {
					return true;
				}
			}
			return false;
		}
		return self::is_giftable_product( $product );
	}

	/**
	 * Whether the request comes through the Store API, which express checkout and the cart
	 * and checkout blocks use. A gift bought this way needs the details the modal checkout's
	 * recipient step kept.
	 *
	 * @return bool
	 */
	private static function is_store_api_request(): bool {
		return function_exists( 'WC' ) && is_callable( [ \WC(), 'is_store_api_request' ] ) && \WC()->is_store_api_request();
	}

	/**
	 * While gifts are on, keep the gifting extension's gift option out of the cart and
	 * checkout blocks, for the same reason as hide_extension_gift_options().
	 *
	 * @param string[] $blocks Blocks the extension adds its option to.
	 * @return string[]
	 */
	public static function filter_extension_blocks( $blocks ) {
		return self::is_enabled() ? [] : $blocks;
	}

	/**
	 * While gifts are on, refuse the gifting extension's Store API update, which sets a
	 * recipient on a cart item from the cart and checkout blocks without checking that the
	 * item can be given.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function refuse_extension_cart_update( $response, $handler, $request ) {
		if (
			! $request instanceof \WP_REST_Request
			|| ! preg_match( '#^/wc/store(/v\d+)?/cart/extensions$#i', $request->get_route() )
			|| 'wcsg-cart' !== $request->get_param( 'namespace' )
			|| ! self::is_enabled()
		) {
			return $response;
		}
		return new \WP_Error( 'newspack_gift_extension_disabled', __( 'This gift can’t be bought this way. Remove it from your cart, then add it again.', 'newspack-plugin' ), [ 'status' => 400 ] );
	}

	/**
	 * While gifts are on, take the gifting extension's own gift options off the product
	 * page, the cart and the classic checkout. They only ask for an email, so they can't
	 * make one of our gifts, and would make a gift that renews on the giver's card. The
	 * blocks lose theirs through filter_extension_blocks() and refuse_extension_cart_update().
	 * Gifts are given from the gift plan picker, a gift Checkout Button, or the checkbox in
	 * the modal checkout.
	 */
	public static function hide_extension_gift_options(): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		\remove_action( 'woocommerce_before_add_to_cart_button', 'WCSG_Product::add_gifting_option_product' );
		\remove_action( 'woocommerce_after_cart_item_name', 'WCSG_Cart::print_gifting_option_cart', 10 );
		\remove_filter( 'woocommerce_checkout_cart_item_quantity', 'WCSG_Checkout::add_gifting_option_checkout', 1 );
		\remove_filter( 'woocommerce_get_item_data', 'WCSG_Checkout::woocommerce_get_item_data', 10 );
	}

	/**
	 * Gifts can't be canceled, renewed, switched or resubscribed to.
	 *
	 * @param array            $actions      Actions.
	 * @param \WC_Subscription $subscription Subscription.
	 * @return array
	 */
	public static function remove_actions( $actions, $subscription ) {
		return self::is_gift( $subscription ) ? [] : $actions;
	}

	/**
	 * Deny a subscription action for gifts.
	 *
	 * @param bool  $can  Whether the action is allowed.
	 * @param mixed $arg2 Item or subscription, depending on the filter.
	 * @param mixed $arg3 Subscription or user ID, depending on the filter.
	 * @return bool
	 */
	public static function deny_for_gift( $can, $arg2 = null, $arg3 = null ) {
		if ( self::is_gift( $arg2 ) || self::is_gift( $arg3 ) ) {
			return false;
		}
		return $can;
	}

	/**
	 * Keep the Subscriptions page a list when it offers gifts or lists given
	 * ones, rather than opening the reader's only subscription.
	 *
	 * @param bool $redirect Whether to open the only subscription.
	 * @return bool
	 */
	public static function keep_subscriptions_list( $redirect ) {
		if ( ! $redirect ) {
			return $redirect;
		}
		$user_id = \get_current_user_id();
		if ( self::is_enabled() || ( $user_id && ( self::get_given_gifts( $user_id ) || self::get_received_gifts( $user_id ) ) ) ) {
			return false;
		}
		return $redirect;
	}

	/**
	 * Register the gift emails.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_configs( $configs ) {
		if ( ! self::is_available() ) {
			return $configs;
		}
		$templates = dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-activation-emails/';
		$common    = [
			[
				'label'    => __( 'the site title', 'newspack-plugin' ),
				'template' => '*SITE_TITLE*',
			],
			[
				'label'    => __( 'the site url', 'newspack-plugin' ),
				'template' => '*SITE_URL*',
			],
			[
				'label'    => __( 'what the gift is, such as "1 month of Digital access"', 'newspack-plugin' ),
				'template' => '*GIFT_DESCRIPTION*',
			],
		];

		$received_placeholders = array_merge(
			$common,
			[
				[
					'label'    => __( 'the giver name', 'newspack-plugin' ),
					'template' => '*GIVER_NAME*',
				],
				[
					'label'    => __( 'the giver first name', 'newspack-plugin' ),
					'template' => '*GIVER_FIRST_NAME*',
				],
				[
					'label'    => __( 'the note from the giver, if they wrote one', 'newspack-plugin' ),
					'template' => '*GIFT_NOTE*',
				],
				[
					'label'    => __( 'the plan’s gift email message, if it has one', 'newspack-plugin' ),
					'template' => '*GIFT_MESSAGE*',
				],
				[
					'label'    => __( 'the link to see the gift', 'newspack-plugin' ),
					'template' => '*GIFT_URL*',
				],
				[
					'label'    => __( 'how the recipient signs in to see the gift', 'newspack-plugin' ),
					'template' => '*GIFT_SIGN_IN*',
				],
				[
					'label'    => __( 'the recipient email address', 'newspack-plugin' ),
					'template' => '*RECIPIENT_EMAIL*',
				],
			]
		);

		$configs[ self::EMAIL_RECEIVED ] = [
			'name'                   => self::EMAIL_RECEIVED,
			'category'               => 'reader-revenue',
			'label'                  => __( 'Gift Subscription Received', 'newspack-plugin' ),
			'description'            => __( 'Sent to the person who receives a gift subscription, with a link to see it and start it.', 'newspack-plugin' ),
			'template'               => $templates . 'gift-subscription-received.php',
			'editor_notice'          => __( 'This email is sent when a reader buys a gift subscription, or on the date the buyer chose, and again each time the buyer resends it. The plan’s gift email message paragraph is left out when the plan has none.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent when a gift subscription is paid for, or on the date the buyer chose.', 'newspack-plugin' ),
			'available_placeholders' => $received_placeholders,
		];

		$configs[ self::EMAIL_REMINDER ] = [
			'name'                   => self::EMAIL_REMINDER,
			'category'               => 'reader-revenue',
			'label'                  => __( 'Gift Subscription Reminder', 'newspack-plugin' ),
			'description'            => __( 'Sent to the person who received a gift subscription when they haven’t started it a week, and again a month, after it reached them.', 'newspack-plugin' ),
			'template'               => $templates . 'gift-subscription-reminder.php',
			'editor_notice'          => __( 'This email is sent a week and a month after a gift subscription reaches its recipient, until they start it. Gifts the buyer hands over in person don’t get it.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent a week and a month after an unstarted gift subscription reaches its recipient.', 'newspack-plugin' ),
			'available_placeholders' => $received_placeholders,
		];

		$configs[ self::EMAIL_OPENED ] = [
			'name'                   => self::EMAIL_OPENED,
			'category'               => 'reader-revenue',
			'label'                  => __( 'Gift Subscription Opened', 'newspack-plugin' ),
			'description'            => __( 'Sent to the reader who bought a gift when the recipient starts it.', 'newspack-plugin' ),
			'template'               => $templates . 'gift-subscription-opened.php',
			'editor_notice'          => __( 'This email is sent when the recipient starts a gift subscription.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent when a gift subscription starts.', 'newspack-plugin' ),
			'available_placeholders' => array_merge(
				$common,
				[
					[
						'label'    => __( 'the recipient name', 'newspack-plugin' ),
						'template' => '*RECIPIENT_NAME*',
					],
					[
						'label'    => __( 'the recipient first name', 'newspack-plugin' ),
						'template' => '*RECIPIENT_FIRST_NAME*',
					],
					[
						'label'    => __( 'the link to the gift in My Account', 'newspack-plugin' ),
						'template' => '*GIFT_URL*',
					],
				]
			),
		];

		$configs[ self::EMAIL_ENDING ] = [
			'name'                   => self::EMAIL_ENDING,
			'category'               => 'reader-revenue',
			'label'                  => __( 'Gift Subscription Ending', 'newspack-plugin' ),
			'description'            => __( 'Sent to the person who received a gift subscription a week before it ends, with a link to subscribe.', 'newspack-plugin' ),
			'template'               => $templates . 'gift-subscription-ending.php',
			'editor_notice'          => __( 'This email is sent once, a week before a gift subscription ends. It isn’t sent to a recipient who already pays for the plan. The paragraph about the people the recipient added is sent only for a group plan, and the offer only when one is set in the My Account settings.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent a week before a gift subscription ends.', 'newspack-plugin' ),
			'available_placeholders' => array_merge(
				$common,
				[
					[
						'label'    => __( 'the giver name', 'newspack-plugin' ),
						'template' => '*GIVER_NAME*',
					],
					[
						'label'    => __( 'the giver first name', 'newspack-plugin' ),
						'template' => '*GIVER_FIRST_NAME*',
					],
					[
						'label'    => __( 'the date the gift ends', 'newspack-plugin' ),
						'template' => '*END_DATE*',
					],
					[
						'label'    => __( 'the link to subscribe to the plan', 'newspack-plugin' ),
						'template' => '*SUBSCRIBE_URL*',
					],
					[
						'label'    => __( 'the offer for subscribing, when there is one', 'newspack-plugin' ),
						'template' => '*GIFT_OFFER*',
					],
					Group_Subscription::get_label_placeholder(),
				]
			),
		];
		return $configs;
	}
}
Gift_Subscriptions::init();
