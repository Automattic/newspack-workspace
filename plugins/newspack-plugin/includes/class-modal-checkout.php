<?php
/**
 * Newspack Blocks Modal Checkout
 *
 * @package Newspack_Blocks
 */

namespace Newspack_Blocks;

use Newspack_Blocks\Modal_Checkout\Checkout_Data;

defined( 'ABSPATH' ) || exit;

/**
 * Modal Checkout Class.
 */
final class Modal_Checkout {
	/**
	 * Whether the current request is a validation-only checkout that process_checkout_action()
	 * accepted. Set true only alongside the woocommerce_checkout_update_totals write, which is
	 * what stops process_checkout() from creating an order — that coupling is the guarantee, not
	 * the nonce, which is only a CSRF check. Request-scoped on purpose: the filters that consult
	 * it run on every checkout request, so the request flag on its own is never enough.
	 *
	 * @var bool
	 */
	private static $is_validation_only_request = false;

	/**
	 * WooCommerce session values as a validation-only request loaded them, in their
	 * stored (serialized) form, keyed by session key. Null outside such a request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $session_before_validation = null;

	/**
	 * Checkout registration flag.
	 *
	 * @var string
	 */
	const CHECKOUT_REGISTRATION_FLAG = '_newspack_checkout_registration';

	/**
	 * Checkout registration order meta key.
	 *
	 * @var string
	 */
	const CHECKOUT_REGISTRATION_ORDER_META_KEY = '_newspack_checkout_registration_meta';

	/**
	 * Session key tracking a coupon auto-applied from a Checkout Button block,
	 * used to hide the in-modal coupon form for that coupon.
	 *
	 * @var string
	 */
	const AUTO_APPLIED_COUPON_SESSION_KEY = 'newspack_blocks_auto_applied_coupon';

	/**
	 * Billing fields with server-side format validation in the Store API,
	 * mapped from their classic checkout keys to Store API address keys.
	 *
	 * @var string[]
	 */
	const STORE_API_VALIDATED_ADDRESS_FIELDS = [
		'billing_state'    => 'state',
		'billing_postcode' => 'postcode',
	];

	/**
	 * Cart item keys carrying the contextual prompt source a donation or
	 * purchase started from: which story, placement and test condition.
	 * Shared by `PRESERVED_CART_ITEM_KEYS`, `pass_url_param_on_redirect()`,
	 * and `Checkout_Data`, so the three stay in lockstep.
	 *
	 * @var string[]
	 */
	const CONTEXTUAL_PROMPT_KEYS = [
		'contextual_prompt_post_id',
		'contextual_prompt_placement',
		'contextual_prompt_condition',
	];

	/**
	 * Order meta key marking an order as placed through the modal checkout.
	 *
	 * Modal origin is otherwise only knowable from the request that creates the
	 * order, and a wallet request can arrive with its referer query stripped,
	 * while payment can complete in a later request with no modal signal at
	 * all. Tracking and the thank-you redirect read this marker instead.
	 */
	const ORDER_META_KEY = '_newspack_modal_checkout';

	/**
	 * Cart item keys the in-modal quantity form carries over when it re-adds the
	 * product at a new quantity.
	 *
	 * WC_Cart has no "change this line item's quantity, keep everything else"
	 * path that also re-runs the add-to-cart guards, so the item is emptied and
	 * re-added. Anything the original add attached to it — the name-your-price
	 * amount, the prompt/gate attribution the Data Events layer reads back at
	 * checkout — would be lost without this.
	 *
	 * @var string[]
	 */
	const PRESERVED_CART_ITEM_KEYS = [
		'nyp',
		'base_price',
		'referer',
		'gate_post_id',
		'newspack_popup_id',
		'prompt_title',
		'newspack_modal_checkout_url',
		...self::CONTEXTUAL_PROMPT_KEYS,
	];

	/**
	 * Cart item keys by which WooCommerce Subscriptions marks a cart it built to
	 * change or take payment for a subscription the reader already has. Each is
	 * written from the request that started it, so a cart rebuilt without that
	 * request loses it -- and the checkout then raises a new subscription instead.
	 *
	 * Taken from the `$cart_item_key` property of the class that sets each one.
	 *
	 * @var string[]
	 */
	const WCS_SUBSCRIPTION_CART_ITEM_KEYS = [
		'subscription_switch',
		'subscription_renewal',
		'subscription_resubscribe',
		'subscription_initial_payment',
	];

	/**
	 * Request header, as PHP names it, that marks a request made only to build the cart
	 * before the modal checkout opens. A header survives the redirects from the payment
	 * page to the cart page, unlike a query arg. Sent by fetchCartSetup() in src/utils.
	 *
	 * @var string
	 */
	const CART_SETUP_HEADER = 'HTTP_X_NEWSPACK_CART_SETUP';

	/**
	 * Action types that open the modal checkout to pay an existing order.
	 *
	 * @var string[]
	 */
	const PAY_ORDER_ACTION_TYPES = [ 'pay_order', 'subscription_renewal', 'donation_renewal' ];

	/**
	 * Whether the modal checkout has been enqueued.
	 *
	 * @var boolean
	 */
	private static $has_modal = false;

	/**
	 * Block markup synthesized from URL trigger params, echoed (hidden) in the
	 * footer. Empty when the request carries no valid trigger.
	 *
	 * @var string
	 */
	private static $url_triggered_block_html = '';

	/**
	 * Products that are being rendered a checkout modal for.
	 *
	 * @var true[] Product IDs as keys.
	 */
	private static $products = [];

	/**
	 * Products that are being rendered a gift checkout modal for.
	 *
	 * @var true[] Product IDs as keys.
	 */
	private static $gift_products = [];

	/**
	 * Labels for the modal checkout UI.
	 *
	 * @var mixed[]
	 */
	private static $modal_checkout_labels = [];

	/**
	 * Allowed assets for modal checkout.
	 *
	 * @var string[]
	 */
	private static $allowed_scripts = [
		'jquery',
		'google_gtagjs',
		// Newspack.
		'newspack_commons',
		'newspack-newsletters-',
		'newspack-blocks-modal',
		'newspack-blocks-modal-checkout',
		'newspack-wc',
		'newspack-ui',
		'newspack-style',
		'newspack-recaptcha',
		'newspack-woocommerce-style',
		'newspack-reader-activation',
		'newspack-my-account',
		// Woo.
		'woocommerce',
		'WCPAY',
		'Woo',
		'wc-',
		'wc_',
		'wcs-',
		'stripe',
		'select2',
		'selectWoo',
		// Metorik.
		'metorik',
	];

	/**
	 * Allowed styles for modal checkout.
	 *
	 * @var string[]
	 */
	private static $allowed_styles = [
		// Newspack.
		'newspack-newsletters-',
		'newspack-blocks-modal',
		'newspack-blocks-modal-checkout',
		'newspack-wc',
		'newspack-ui',
		'newspack-style',
		'newspack-recaptcha',
		'newspack-woocommerce-style',
		// Woo.
		'woocommerce',
		'WCPAY',
		'Woo',
		'wc-',
		'wc_',
		'wcs-',
		'stripe',
		'select2',
		'selectWoo',
		// Metorik.
		'metorik',
	];

	/**
	 * Supported Payment Gateways
	 *
	 * @var string[]
	 */
	private static $supported_gateways = [
		'bacs', // Direct bank transfer.
		'cheque',
		'cod', // Cash on delivery.
		'ppcp-gateway', // PayPal Payments.
		'stripe',
		'stripe_link', // Stripe Link.
		'stripe_amazon_pay', // Stripe Amazon Pay.
		'woocommerce_payments',
		'woocommerce_payments_apple_pay', // WooPayments Apple Pay.
		'woocommerce_payments_google_pay', // WooPayments Google Pay.
		'ppcp-axo-gateway', // PayPal Accelerated Checkout, used by WooPayments.

	];

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		// Process checkout request.
		add_action( 'wp_ajax_modal_checkout_request', [ __CLASS__, 'process_checkout_request' ] );
		add_action( 'wp_ajax_nopriv_modal_checkout_request', [ __CLASS__, 'process_checkout_request' ] );
		add_action( 'wp', [ __CLASS__, 'process_checkout_request' ] );
		add_action( 'wp_ajax_abandon_modal_checkout', [ __CLASS__, 'process_abandon_checkout' ] );
		add_action( 'wp_ajax_nopriv_abandon_modal_checkout', [ __CLASS__, 'process_abandon_checkout' ] );
		add_action( 'wp_loaded', [ __CLASS__, 'process_checkout_action' ], 21 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'mark_order' ], 10, 4 );
		// Donations are added to the cart by newspack-plugin, through this filter.
		add_filter( 'newspack_donations_cart_item_data', [ __CLASS__, 'amend_cart_item_data' ] );

		add_filter( 'wp_redirect', [ __CLASS__, 'pass_url_param_on_redirect' ] );
		add_filter( 'woocommerce_cart_product_cannot_be_purchased_message', [ __CLASS__, 'woocommerce_cart_product_cannot_be_purchased_message' ], 10, 2 );
		add_filter( 'woocommerce_add_error', [ __CLASS__, 'hide_expiry_message_shop_link' ] );
		add_action( 'wp', [ __CLASS__, 'maybe_setup_url_triggered_checkout' ], 11 );
		add_action( 'wp_footer', [ __CLASS__, 'render_modal_markup' ], 100 );
		add_action( 'wp_footer', [ __CLASS__, 'render_variation_selection' ], 100 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
		add_filter( 'show_admin_bar', [ __CLASS__, 'show_admin_bar' ] ); // phpcs:ignore WordPressVIPMinimum.UserExperience.AdminBarRemoval.RemovalDetected
		// Last, so whatever redirects from the cart page has run.
		add_action( 'template_redirect', [ __CLASS__, 'keep_cart_errors_for_modal' ], PHP_INT_MAX );
		add_action( 'template_include', [ __CLASS__, 'get_checkout_template' ] );
		add_filter( 'woocommerce_get_return_url', [ __CLASS__, 'woocommerce_get_return_url' ], 10, 2 );
		add_filter( 'woocommerce_get_checkout_order_received_url', [ __CLASS__, 'woocommerce_get_return_url' ], 10, 2 );
		add_filter( 'wc_get_template', [ __CLASS__, 'wc_get_template' ], 10, 2 );
		add_filter( 'woocommerce_checkout_fields', [ __CLASS__, 'woocommerce_checkout_fields' ] );
		add_filter( 'rest_pre_dispatch', [ __CLASS__, 'scrub_store_api_checkout_address' ], 10, 3 );
		add_filter( 'woocommerce_get_country_locale', [ __CLASS__, 'relax_configured_off_locale_fields' ] );
		add_filter( 'woocommerce_update_order_review_fragments', [ __CLASS__, 'order_review_fragments' ] );
		add_filter( 'woocommerce_cart_needs_payment', [ __CLASS__, 'cart_needs_payment' ] );
		add_filter( 'newspack_recaptcha_verify_captcha', [ __CLASS__, 'recaptcha_verify_captcha' ], 10, 3 );
		add_filter( 'woocommerce_enqueue_styles', [ __CLASS__, 'dequeue_woocommerce_styles' ] );
		add_filter( 'wcs_place_subscription_order_text', [ __CLASS__, 'order_button_text' ], 5 );
		add_filter( 'woocommerce_order_button_text', [ __CLASS__, 'order_button_text' ], 5 );
		add_filter( 'option_woocommerce_subscriptions_order_button_text', [ __CLASS__, 'order_button_text' ], 5 );
		add_action( 'woocommerce_before_checkout_form', [ __CLASS__, 'render_before_checkout_form' ] );
		add_action( 'woocommerce_before_checkout_form', [ __CLASS__, 'render_name_your_price_form' ], 11 );
		add_action( 'woocommerce_before_checkout_form', [ __CLASS__, 'render_quantity_form' ], 12 );
		add_action( 'woocommerce_checkout_before_customer_details', [ __CLASS__, 'render_before_customer_details' ] );
		add_filter( 'woocommerce_enable_order_notes_field', [ __CLASS__, 'enable_order_notes_field' ] );
		add_action( 'woocommerce_checkout_process', [ __CLASS__, 'wcsg_apply_gift_subscription' ] );
		add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'tag_gift_recipient_errors' ], 20, 2 );
		add_action( 'woocommerce_before_checkout_shipping_form', [ __CLASS__, 'render_gift_delivery_heading' ], 5 );
		add_filter( 'woocommerce_subscriptions_display_recurring_totals', [ __CLASS__, 'gift_hide_recurring_totals' ] );
		add_filter( 'woocommerce_cart_item_subtotal', [ __CLASS__, 'gift_cart_item_subtotal' ], 99, 3 );
		add_filter( 'wcs_cart_totals_order_total_html', [ __CLASS__, 'gift_order_total_html' ], 99, 2 );
		add_action( 'woocommerce_review_order_before_order_total', [ __CLASS__, 'gift_start_total_label' ] );
		add_action( 'woocommerce_review_order_after_order_total', [ __CLASS__, 'gift_stop_total_label' ], 1 );
		add_filter( 'woocommerce_order_received_verify_known_shoppers', '__return_false' );
		add_filter( 'woocommerce_order_button_html', [ __CLASS__, 'order_button_html' ], 10, 1 );
		add_action( 'option_woocommerce_default_customer_address', [ __CLASS__, 'ensure_base_default_customer_address' ] );
		add_action( 'default_option_woocommerce_default_customer_address', [ __CLASS__, 'ensure_base_default_customer_address' ] );
		add_filter( 'woocommerce_checkout_posted_data', [ __CLASS__, 'ensure_customer_billing_country' ] );
		add_action( 'wp_ajax_process_name_your_price_request', [ __CLASS__, 'process_name_your_price_request' ] );
		add_action( 'wp_ajax_nopriv_process_name_your_price_request', [ __CLASS__, 'process_name_your_price_request' ] );
		add_action( 'wp_ajax_process_quantity_request', [ __CLASS__, 'process_quantity_request' ] );
		add_action( 'wp_ajax_nopriv_process_quantity_request', [ __CLASS__, 'process_quantity_request' ] );
		add_action( 'wp_ajax_newspack_modal_checkout_gift_mode', [ __CLASS__, 'process_gift_mode_request' ] );
		add_action( 'wp_ajax_nopriv_newspack_modal_checkout_gift_mode', [ __CLASS__, 'process_gift_mode_request' ] );
		add_filter( 'option_woocommerce_woocommerce_payments_settings', [ __CLASS__, 'filter_woocommerce_payments_settings' ] );
		add_action( 'init', [ __CLASS__, 'unhook_woocommerce_payments_update_billing_fields' ] );
		add_action( 'init', [ __CLASS__, 'unhook_woocommerce_payments_express_checkout_buttons' ], 20 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'update_password_strength_message' ], 9999 );
		add_filter( 'woocommerce_enforce_password_strength_meter_on_checkout', '__return_true' );

		/** Custom handling for registered users. */
		add_filter( 'woocommerce_checkout_customer_id', [ __CLASS__, 'associate_existing_user' ] );
		add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'maybe_reset_checkout_registration_flag' ], 10, 2 );
		add_filter( 'woocommerce_checkout_posted_data', [ __CLASS__, 'skip_account_creation' ], 11 );
		add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'maybe_add_checkout_registration_order_meta' ], 10, 1 );
		add_action( 'newpack_blocks_modal_checkout_thankyou', [ __CLASS__, 'reset_checkout_registration_flag' ] );

		// Remove some stuff from the modal checkout page. It's displayed in an iframe, so it should not be treated as a separate page.
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'dequeue_scripts' ], PHP_INT_MAX );
		add_filter( 'newspack_reader_activation_should_render_auth', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'newspack_enqueue_reader_activation_block', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'newspack_enqueue_memberships_block_patterns', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'newspack_ads_should_show_ads', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'newspack_theme_enqueue_js', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'newspack_theme_enqueue_print_styles', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'cmplz_site_needs_cookiewarning', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'googlesitekit_adsense_tag_blocked', [ __CLASS__, 'is_modal_checkout' ] );
		add_filter( 'jetpack_active_modules', [ __CLASS__, 'jetpack_active_modules' ] );
		add_filter( 'woocommerce_checkout_update_order_review_expired', [ __CLASS__, 'is_not_modal_checkout_filter' ] );
		add_filter( 'woocommerce_checkout_registration_enabled', [ __CLASS__, 'is_modal_checkout_filter' ] );
		add_filter( 'wc_stripe_express_checkout_params', [ __CLASS__, 'set_express_checkout_button_radius' ] );
		add_filter( 'wcpay_express_checkout_js_params', [ __CLASS__, 'set_express_checkout_button_radius' ] );

		// Make the current cart price available to the JavaScript.
		add_action( 'wp_ajax_get_cart_total', [ __CLASS__, 'get_cart_total_js' ] );
		add_action( 'wp_ajax_nopriv_get_cart_total', [ __CLASS__, 'get_cart_total_js' ] );

		// Wrap required checkbox text in a span so it works nicely with the Newspack UI grid layout.
		add_filter( 'woocommerce_form_field_checkbox', [ __CLASS__, 'wrap_required_checkbox_text' ], 10, 4 );

		/**
		 * Ensure that options to limit the number of subscriptions per product are respected.
		 * Note: This is normally called only for regular checkout pages and REST API requests,
		 * so we need to add the filters for modal checkout.
		 *
		 * See: https://github.com/Automattic/woocommerce-subscriptions-core/blob/trunk/includes/class-wcs-limiter.php#L23
		*/
		if ( self::is_modal_checkout() && class_exists( 'WCS_Limiter' ) ) {
			add_filter( 'woocommerce_subscription_is_purchasable', [ 'WCS_Limiter', 'is_purchasable_switch' ], 12, 2 );
			add_filter( 'woocommerce_subscription_variation_is_purchasable', [ 'WCS_Limiter', 'is_purchasable_switch' ], 12, 2 );
			add_filter( 'woocommerce_subscription_is_purchasable', [ 'WCS_Limiter', 'is_purchasable_renewal' ], 12, 2 );
			add_filter( 'woocommerce_subscription_variation_is_purchasable', [ 'WCS_Limiter', 'is_purchasable_renewal' ], 12, 2 );
			add_filter( 'woocommerce_valid_order_statuses_for_order_again', [ 'WCS_Limiter', 'filter_order_again_statuses_for_limited_subscriptions' ] );
		}
		add_filter( 'woocommerce_subscriptions_product_limited_for_user', [ __CLASS__, 'subscriptions_product_limited_for_user' ], 10, 3 );
		add_filter( 'woocommerce_get_privacy_policy_text', [ __CLASS__, 'woocommerce_get_privacy_policy_text' ], 10, 2 );

		// Remove any hooks that aren't supported by the modal checkout.
		add_action( 'wp_loaded', [ __CLASS__, 'remove_hooks' ] );

		// Exclude the modal checkout from 'Coming Soon' mode.
		add_action( 'plugins_loaded', [ __CLASS__, 'disable_coming_soon' ] );
		add_filter( 'woocommerce_coming_soon_exclude', [ __CLASS__, 'disable_coming_soon' ] );
	}

	/**
	 * Add information about modal checkout to cart item data.
	 *
	 * @param array $cart_item_data Cart item data.
	 */
	public static function amend_cart_item_data( $cart_item_data ) {
		if ( self::is_modal_checkout() ) {
			$cart_item_data['newspack_modal_checkout_url'] = \home_url( \add_query_arg( null, null ) );
		}
		return $cart_item_data;
	}

	/**
	 * Mark an order as placed through the modal checkout while WooCommerce
	 * builds its line items, which the classic and the Store API checkout both
	 * do.
	 *
	 * The cart stamp outlives the request that added the item, so it marks a
	 * wallet order whose referer query was stripped. The request check covers
	 * modal checkouts whose cart was filled without the stamp. WooCommerce saves
	 * the order after its line items, so the meta is only set here.
	 *
	 * The decision covers the whole cart, and an order with nothing modal left
	 * loses its marker. The Store API reuses a draft order from an earlier
	 * submission (`DraftOrderTrait::is_valid_draft_order()`) and, when the cart
	 * has changed since, rebuilds its line items from the current cart
	 * (`OrderController::update_line_items_from_cart()`), which may no longer
	 * hold anything from the modal.
	 *
	 * WooCommerce Subscriptions builds a new subscription's line items through
	 * the same hook and from the same cart. The subscription is left unmarked:
	 * the marker records a purchase, and renewal and resubscribe orders take
	 * their meta from the subscription.
	 *
	 * @param \WC_Order_Item_Product $item          Order line item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array                  $values        Cart item data.
	 * @param \WC_Order              $order         Order being built.
	 */
	public static function mark_order( $item, $cart_item_key, $values, $order ) {
		if ( ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Subscription' ) ) {
			return;
		}
		if ( ! empty( $values['newspack_modal_checkout_url'] ) || self::is_modal_checkout_origin() || self::cart_has_modal_checkout_stamp() ) {
			$order->update_meta_data( self::ORDER_META_KEY, 1 );
		} else {
			$order->delete_meta_data( self::ORDER_META_KEY );
		}
	}

	/**
	 * Whether any item in the current cart carries the modal stamp.
	 *
	 * @return bool
	 */
	private static function cart_has_modal_checkout_stamp() {
		if ( ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return false;
		}
		foreach ( \WC()->cart->get_cart() as $cart_item ) {
			if ( ! empty( $cart_item['newspack_modal_checkout_url'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Carry an existing cart item's modal stamp into the data it is re-added
	 * with.
	 *
	 * The in-modal price change empties the cart and re-adds the item, and its
	 * request carries no modal signal, so amend_cart_item_data() cannot stamp
	 * the new item. Without this, a reader who changes the amount and then pays
	 * by wallet under a strict Referrer-Policy is not recognized as modal.
	 *
	 * @param array $cart_item_data Data the item is about to be re-added with.
	 * @param array $cart_item      The cart item being replaced.
	 *
	 * @return array
	 */
	public static function carry_modal_checkout_stamp( $cart_item_data, $cart_item ) {
		if ( ! empty( $cart_item['newspack_modal_checkout_url'] ) ) {
			$cart_item_data['newspack_modal_checkout_url'] = $cart_item['newspack_modal_checkout_url'];
		}
		return $cart_item_data;
	}

	/**
	 * Whether an order was placed through the modal checkout.
	 *
	 * The marker can be set from a client-controlled referer, so this gates
	 * analytics and presentation decisions only — never authorization.
	 *
	 * @param mixed $order Order object; anything else is not a modal order.
	 *
	 * @return bool
	 */
	public static function is_modal_checkout_order( $order ) {
		return is_a( $order, 'WC_Order' ) && (bool) $order->get_meta( self::ORDER_META_KEY );
	}

	/**
	 * Dequeue WC styles if on modal checkout.
	 *
	 * @param array $enqueue_styles Array of styles to enqueue.
	 */
	public static function dequeue_woocommerce_styles( $enqueue_styles ) {
		if ( ! self::is_modal_checkout() ) {
			return $enqueue_styles;
		}
		unset( $enqueue_styles['woocommerce-general'] );
		unset( $enqueue_styles['woocommerce-smallscreen'] );
		return $enqueue_styles;
	}

	/**
	 * Get list of supported payment gateways for Modal Checkout.
	 *
	 * @return string[] Supported payment gateways.
	 */
	public static function get_supported_payment_gateways() {
		/**
		 * Filters the list of supported gateways in modal checkout.
		 *
		 * @param array $supported_gateways
		 */
		return apply_filters( 'newspack_blocks_modal_checkout_supported_gateways', self::$supported_gateways );
	}

	/**
	 * Whether any enabled payment gateways are not supported in modal checkout.
	 *
	 * @return bool
	 */
	public static function has_unsupported_payment_gateway() {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}

		$supported_gateways = self::get_supported_payment_gateways();
		$all_gateways       = \WC()->payment_gateways()->payment_gateways();

		// Check unsupported gateways directly against admin settings. Some gateways
		// can be omitted from runtime availability due to constraints (like Wompi).
		foreach ( array_keys( $all_gateways ) as $id ) {
			if ( in_array( $id, $supported_gateways, true ) ) {
				continue;
			}
			$settings = get_option( 'woocommerce_' . $id . '_settings', [] );
			if ( is_array( $settings ) && isset( $settings['enabled'] ) && 'yes' === $settings['enabled'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Process checkout handler for form validation and order complete.
	 */
	public static function process_checkout_action() {
		if ( ! self::is_modal_checkout() || ! isset( $_POST['newspack_blocks_checkout_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		$nonce = isset( $_POST['newspack_checkout_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['newspack_checkout_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'newspack_modal_checkout_nonce' ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid nonce.', 'newspack-plugin' ) ] );
			wp_die();
		}

		wc_nocache_headers();

		if ( \WC()->cart->is_empty() ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		// If checkout is already defined as being processed, don't run process_checkout().
		if ( defined( 'WOOCOMMERCE_CHECKOUT' ) && WOOCOMMERCE_CHECKOUT ) {
			return;
		}

		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		// Generate a fresh WC nonce so process_checkout() passes its internal verification.
		// We take this approach to ensure compatibility with block theme which causes WC to no longer
		// rely on this checkout nonce requried by process checkout.
		$_REQUEST['woocommerce-process-checkout-nonce'] = wp_create_nonce( 'woocommerce-process_checkout' );

		// Accept the validation-only flag here, coupled with the update-totals write
		// in the same branch. That write is what actually stops process_checkout()
		// from creating an order, so the flag must never be true without it. Setting
		// it before the WOOCOMMERCE_CHECKOUT early return above would let the two
		// diverge on a request where WooCommerce has already defined the constant.
		if ( isset( $_POST['is_validation_only'] ) ) {
			self::$is_validation_only_request              = true;
			$_POST['woocommerce_checkout_update_totals'] = '1';
			self::snapshot_session_before_validation();
		}

		\WC()->checkout()->process_checkout();
	}

	/**
	 * Remember the session as this validation-only request found it, so its
	 * shutdown save can keep what other requests stored meanwhile.
	 *
	 * The modal sends this request while WooCommerce's own checkout refresh
	 * (update_order_review) may still be running. Before 11.4, WooCommerce saves
	 * the whole session at shutdown, last writer wins, so a validation request finishing
	 * last would erase what the refresh stored. One such value is the Stripe
	 * Checkout Session that Adaptive Pricing mounts the payment form on; losing
	 * it makes the payment form show "We couldn't update your order total".
	 *
	 * This narrows the race rather than closing it: a save that lands between
	 * the merge's read (shutdown 19) and WooCommerce's save (shutdown 20) is
	 * still lost.
	 */
	private static function snapshot_session_before_validation(): void {
		$session = \WC()->session;
		if ( ! $session || ! method_exists( $session, 'get_session_data' ) ) {
			return;
		}
		// WooCommerce 11.4+ saves only the keys a request changed, which is this merge.
		if ( class_exists( 'Automattic\WooCommerce\Internal\Session\SessionDataWriter' ) ) {
			return;
		}
		// This read is normally served from the copy the session handler cached when
		// it loaded the session for this request (WordPress's runtime cache and the
		// memcached drop-in keep one), so it is the session as loaded. If nothing was
		// cached, it can return a newer stored state; keys that differ then count as
		// this request's own, and its value wins, as it did before this merge existed.
		self::$session_before_validation = (array) $session->get_session_data();
		add_action( 'shutdown', [ __CLASS__, 'merge_concurrent_session_writes' ], 19 );
	}

	/**
	 * Before WooCommerce saves the session (shutdown, priority 20): for every value
	 * this validation-only request left unchanged since loading the session, take
	 * the stored one. The save then writes back only what this request changed,
	 * such as the reader's billing details and cleared notices.
	 */
	public static function merge_concurrent_session_writes(): void {
		$session                         = \WC()->session;
		$session_before_validation       = self::$session_before_validation;
		self::$session_before_validation = null;
		if ( null === $session_before_validation || ! $session ) {
			return;
		}
		if ( method_exists( $session, 'get_session_data_from_storage' ) ) {
			// WooCommerce 11.3.1+: a fresh read that skips this request's cached copy.
			$stored = (array) $session->get_session_data_from_storage();
		} else {
			// Older versions read the cached copy first, which would hide what
			// another request stored. Drop it so the read reaches the database.
			self::delete_cached_session( $session );
			$stored = (array) $session->get_session_data();
		}
		// An empty read is either another request destroying the session (logout),
		// after which the save keeps only this request's own changes, or a failed
		// query, which would make the merge unset the reader's cart. Both reads above
		// always query, and $wpdb clears last_error before each query, so a recorded
		// error means the latter.
		global $wpdb;
		if ( empty( $stored ) && ! empty( $session_before_validation ) && ! empty( $wpdb->last_error ) ) {
			// The failed read cached an empty session; drop it so the next request
			// reads the stored one.
			self::delete_cached_session( $session );
			return;
		}
		$keys = array_unique( array_merge( array_keys( $session_before_validation ), array_keys( $stored ) ) );
		foreach ( $keys as $key ) {
			$changed_by_this_request = maybe_serialize( $session->get( $key ) ) !== ( $session_before_validation[ $key ] ?? null );
			if ( $changed_by_this_request ) {
				continue;
			}
			if ( array_key_exists( $key, $stored ) ) {
				$session->set( $key, maybe_unserialize( $stored[ $key ] ) );
			} else {
				$session->__unset( $key );
			}
		}
	}

	/**
	 * Drop WooCommerce's cached copy of a session, so its next read reaches the database.
	 *
	 * @param object $session The WooCommerce session.
	 */
	private static function delete_cached_session( $session ): void {
		if ( $session instanceof \WC_Session_Handler && class_exists( 'WC_Cache_Helper' ) ) {
			wp_cache_delete( \WC_Cache_Helper::get_cache_prefix( WC_SESSION_CACHE_GROUP ) . $session->get_customer_id(), WC_SESSION_CACHE_GROUP );
		}
	}

	/**
	 * Seats (line-item quantity) requested when the modal checkout is opened.
	 * Reads $_GET and $_POST, since a Checkout Button sends its default seats as a
	 * query argument and the tier picker posts them as a form field.
	 *
	 * @param int $product_id Product the quantity is for (variation preferred), 0 when unknown.
	 *
	 * @return int
	 */
	public static function get_requested_quantity( $product_id = 0 ) {
		// intval(), not absint(): absint() takes the absolute value, so a negative
		// request (e.g. ?quantity=-5) would floor at 5 instead of 1.
		$quantity = isset( $_REQUEST['quantity'] ) ? intval( wp_unslash( $_REQUEST['quantity'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return self::clamp_quantity( $quantity, $product_id );
	}

	/**
	 * Floor a quantity at one and let the product's owner clamp it further.
	 *
	 * The one place a requested quantity becomes the quantity actually added to
	 * the cart, so every path shares one rule: the initial request via
	 * get_requested_quantity(), and the in-modal seats form via
	 * update_cart_quantity().
	 *
	 * @param int $quantity   Requested quantity.
	 * @param int $product_id Product the quantity is for (variation preferred), 0 when unknown.
	 *
	 * @return int
	 */
	private static function clamp_quantity( $quantity, $product_id ) {
		$quantity = max( 1, (int) $quantity );
		/**
		 * Filters the line-item quantity the modal checkout will use for a product.
		 *
		 * The modal is single-quantity by default. A quantity arrives in the request,
		 * and `newspack_checkout=1` needs no nonce, so on its own it is the caller's
		 * claim about how many of something to charge for — which is what makes a
		 * crafted link a multiplier on the price. Answering this filter is how a
		 * plugin that owns the product's quantity rules vouches for one. Null —
		 * nobody has claimed this product — means one, whatever the request asked for.
		 *
		 * @param null|int $vouched    The quantity to use, or null for the default of one.
		 * @param int      $product_id Product the quantity is for (variation preferred), 0 when unknown.
		 * @param int      $requested  Requested quantity, at least 1.
		 */
		$vouched = apply_filters( 'newspack_blocks_modal_checkout_quantity', null, (int) $product_id, $quantity );
		return null === $vouched ? 1 : max( 1, (int) $vouched );
	}

	/**
	 * Process checkout request for modal.
	 */
	public static function process_checkout_request() {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		$is_newspack_checkout = filter_input( INPUT_GET, 'newspack_checkout', FILTER_SANITIZE_NUMBER_INT );

		if ( ! $is_newspack_checkout ) {
			return;
		}

		$product_id                 = filter_input( INPUT_GET, 'product_id', FILTER_SANITIZE_NUMBER_INT );
		$variation_id               = filter_input( INPUT_GET, 'variation_id', FILTER_SANITIZE_NUMBER_INT );
		$after_success_behavior     = filter_input( INPUT_GET, 'after_success_behavior', FILTER_SANITIZE_SPECIAL_CHARS );
		$after_success_url          = filter_input( INPUT_GET, 'after_success_url', FILTER_SANITIZE_URL );
		$after_success_button_label = filter_input( INPUT_GET, 'after_success_button_label', FILTER_SANITIZE_SPECIAL_CHARS );
		$after_success_token        = filter_input( INPUT_GET, 'after_success_token', FILTER_SANITIZE_SPECIAL_CHARS );

		if ( $variation_id ) {
			$product_id = $variation_id;
		}

		if ( ! $product_id ) {
			return;
		}

		$referer    = wp_get_referer();
		$params     = [];
		$parsed_url = wp_parse_url( $referer );

		// Get URL params appended to the referer URL.
		if ( ! empty( $parsed_url['query'] ) ) {
			wp_parse_str( $parsed_url['query'], $params );
		}

		$params = array_merge( $params, compact( 'after_success_behavior', 'after_success_url', 'after_success_button_label', 'after_success_token' ) );
		$params = self::merge_request_utm_params( $params );

		if ( function_exists( 'wpcom_vip_url_to_postid' ) ) {
			$referer_post_id = wpcom_vip_url_to_postid( $referer );
		} else {
			$referer_post_id = url_to_postid( $referer ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.url_to_postid_url_to_postid
		}

		$referer_tags       = [];
		$referer_categories = [];
		$tags               = get_the_tags( $referer_post_id );
		if ( $tags && ! empty( $tags ) ) {
			$referer_tags = array_map(
				function ( $item ) {
					return $item->slug;
				},
				$tags
			);
		}

		$categories = get_the_category( $referer_post_id );
		if ( $categories && ! empty( $categories ) ) {
			$referer_categories = array_map(
				function ( $item ) {
					return $item->slug;
				},
				$categories
			);
		}

		$cart_item_data = self::amend_cart_item_data( [ 'referer' => $referer ] );

		/** Apply NYP custom price */
		$price = filter_input( INPUT_GET, 'price', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( \Newspack_Blocks::can_use_name_your_price() ? \WC_Name_Your_Price_Helpers::is_nyp( $product_id ) : false ) {
			if ( empty( $price ) ) {
				$price = \WC_Name_Your_Price_Helpers::get_suggested_price( $product_id );
			}
			$min_price = \WC_Name_Your_Price_Helpers::get_minimum_price( $product_id );
			$max_price = \WC_Name_Your_Price_Helpers::get_maximum_price( $product_id );
			$price     = ! empty( $max_price ) ? min( $price, $max_price ) : $price;
			$price     = ! empty( $min_price ) ? max( $price, $min_price ) : $price;

			$cart_item_data['nyp'] = (float) \WC_Name_Your_Price_Helpers::standardize_number( $price );
		}

		/**
		* Filters the cart item data for the modal checkout.
		*
		* @param array $cart_item_data Cart item data.
		*/
		$cart_item_data = apply_filters( 'newspack_blocks_modal_checkout_cart_item_data', $cart_item_data );

		\WC()->cart->empty_cart();
		$cart_item_key = \WC()->cart->add_to_cart( $product_id, self::get_requested_quantity( $product_id ), 0, [], $cart_item_data );

		// Auto-apply a coupon attached to the Checkout Button block, if present and
		// valid. Read with a sanitizing filter (satisfies input-sanitization
		// checks); the validate-and-apply gate lives in maybe_auto_apply_coupon()
		// so it can be unit-tested in isolation.
		$coupon_code = (string) filter_input( INPUT_GET, 'coupon', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		self::maybe_auto_apply_coupon( $coupon_code );

		// Set checkout registration flag if user is logged not logged in.
		if ( ! is_user_logged_in() ) {
			self::set_checkout_registration_flag();
		}

		$query_args = [];
		if ( ! empty( $referer_tags ) ) {
			$query_args['referer_tags'] = implode( ',', $referer_tags );
		}
		if ( ! empty( $referer_categories ) ) {
			$query_args['referer_categories'] = implode( ',', $referer_categories );
		}

		if ( ! self::has_unsupported_payment_gateway() ) {
			$query_args['modal_checkout'] = 1;
		}

		// Pass through UTM and after_success params so they can be forwarded to the WooCommerce checkout flow.
		// Values are encoded here because add_query_arg() does not encode them:
		// an ampersand or space in a campaign name would otherwise split into a
		// stray param or be dropped by the redirect sanitizer.
		foreach ( $params as $param => $value ) {
			if ( 'utm' === substr( $param, 0, 3 ) || 'after_success' === substr( $param, 0, 13 ) ) {
				if ( ! empty( $value ) ) {
					$param                = sanitize_text_field( $param );
					$query_args[ $param ] = rawurlencode( sanitize_text_field( $value ) );
				}
			}
		}

		$checkout_url = add_query_arg(
			$query_args,
			\wc_get_page_permalink( 'checkout' )
		);

		// Get data to send for this purchase.
		$checkout_button_metadata = [
			'currency'   => function_exists( 'get_woocommerce_currency' ) ? \get_woocommerce_currency() : 'USD',
			'amount'     => $price,
			'product_id' => $product_id,
			'referrer'   => $referer,
		];

		if ( $cart_item_key ) {
			/**
			 * Action to fire for checkout button block modal.
			 *
			 * Fires only when the product actually entered the cart, so consumers
			 * recording checkout-initiated events stay in step with adds rejected
			 * by an add-to-cart guard.
			 */
			\do_action( 'newspack_blocks_checkout_button_modal', $checkout_button_metadata );
		}

		$checkout_url = apply_filters( 'newspack_blocks_checkout_url', $checkout_url );

		// If the product could not be added (e.g. rejected by an add-to-cart guard),
		// the cart is empty and the checkout would render blank: point the modal at
		// its error screen, which prints the queued error notice and a back button.
		// Like the success path above, an unsupported payment gateway means a
		// full-page rather than iframed checkout, so modal_checkout is omitted.
		if ( ! $cart_item_key ) {
			$checkout_url = \wc_get_cart_url();
			if ( ! self::has_unsupported_payment_gateway() ) {
				$checkout_url = add_query_arg( 'modal_checkout', 1, $checkout_url );
			}
		}

		if ( defined( 'DOING_AJAX' ) ) {
			echo wp_json_encode( [ 'url' => $checkout_url ] );
			exit;
		} else {
			// Redirect to checkout.
			\wp_safe_redirect( $checkout_url );
			exit;
		}
	}

	/**
	 * Merge utm_* parameters from the current request into a params array.
	 *
	 * The modal form's own submission is what carries a promo link's values here:
	 * appendUtmFields() in modal.js copies the landing page's utm params onto the
	 * form as hidden fields before it GET-submits into the checkout iframe, so
	 * they arrive in this request's $_GET rather than depending on the referer.
	 * Request params win over referer params.
	 *
	 * @param array $params Params parsed from the referer query string.
	 * @return array Params with the request's utm_* params merged in.
	 */
	public static function merge_request_utm_params( $params ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		foreach ( wp_unslash( $_GET ) as $key => $value ) {
			if ( 'utm' === substr( $key, 0, 3 ) && is_string( $value ) && '' !== $value ) {
				$params[ sanitize_text_field( $key ) ] = sanitize_text_field( $value );
			}
		}
		return $params;
	}

	/**
	 * Serve a `?checkout=1&type=…` trigger on any front-end URL by rendering the
	 * block it needs into the footer (hidden), so no page has to carry one.
	 * Rendering the real block brings everything the trigger relies on: the form
	 * it submits, the variation/tiers picker modals, and the modal assets. A page
	 * that does carry a matching block still wins — its form comes first in DOM
	 * order, so block-level context such as a coupon keeps applying.
	 *
	 * Runs on `wp` so the render-time asset enqueues land in the normal queue.
	 */
	public static function maybe_setup_url_triggered_checkout() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		// The trigger-param test is the cheapest and most selective guard, so it
		// runs first: nearly all traffic carries no trigger, and is_checkout()
		// below is the one call here that touches WooCommerce page-type state
		// and its filters.
		if ( ! isset( $_GET['checkout'] ) || ! isset( $_GET['type'] ) || ! is_string( $_GET['type'] ) ) {
			return;
		}
		if ( is_admin() || wp_doing_ajax() || is_feed() || ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$type = sanitize_text_field( wp_unslash( $_GET['type'] ) );
		if ( 'donate' === $type ) {
			// The trigger script only fires when layout, frequency and amount are
			// all present, so a request missing any of them would render a form
			// nothing ever submits. Donations must also be on the WooCommerce
			// platform for the block to produce a servable form.
			if ( empty( $_GET['layout'] ) || empty( $_GET['frequency'] ) || empty( $_GET['amount'] ) ) {
				return;
			}
			if ( ! method_exists( '\Newspack\Donations', 'is_platform_wc' ) || ! \Newspack\Donations::is_platform_wc() ) {
				return;
			}
			// Defaults resolve to the site's donation settings, which is what the
			// generator derived its frequency/amount options from.
			self::$url_triggered_block_html = do_blocks( '<!-- wp:newspack-blocks/donate /-->' );
		} elseif ( 'checkout_button' === $type ) {
			$attrs = self::build_url_triggered_button_attrs_from_request();
			if ( empty( $attrs ) ) {
				return;
			}
			self::$url_triggered_block_html = do_blocks( '<!-- wp:newspack-blocks/checkout-button ' . serialize_block_attributes( $attrs ) . ' /-->' );
		} else {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== self::$url_triggered_block_html ) {
			add_action( 'wp_footer', [ __CLASS__, 'render_url_triggered_block' ], 1 );
		}
	}

	/**
	 * Resolve checkout button attributes from the current request, validating the
	 * product and variation. Returns [] when the request can't be served.
	 *
	 * Reads $_GET rather than filter_input(): the guard in
	 * maybe_setup_url_triggered_checkout() tests $_GET, and filter_input()
	 * consults PHP's request snapshot instead — anything that adjusts the
	 * superglobal after parsing (a test, a mu-plugin rewriting the query) would
	 * pass the guard and read back empty.
	 *
	 * @return array Block attributes.
	 */
	public static function build_url_triggered_button_attrs_from_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$product_id   = isset( $_GET['product_id'] ) && is_scalar( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
		$variation_id = isset( $_GET['variation_id'] ) && is_scalar( $_GET['variation_id'] ) ? absint( $_GET['variation_id'] ) : 0;
		if ( ! $product_id ) {
			return [];
		}
		$product = wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() ) {
			return [];
		}
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || $variation->get_parent_id() !== $product_id || 'publish' !== $variation->get_status() ) {
				return [];
			}
		}
		// The coupon and label are non-HTML text values: sanitize_text_field()
		// keeps their raw characters, where an entity-encoding filter would break
		// the coupon's title lookup and show readers an encoded label. Escaping
		// happens at output (view.php / the thank-you template). The destination
		// is a URL: esc_url_raw() keeps its query intact and drops disallowed
		// schemes before sanitize_after_success_url() validates the host.
		$coupon       = isset( $_GET['coupon'] ) && is_string( $_GET['coupon'] ) ? sanitize_text_field( wp_unslash( $_GET['coupon'] ) ) : '';
		$button_label = isset( $_GET['after_success_button_label'] ) && is_string( $_GET['after_success_button_label'] ) ? sanitize_text_field( wp_unslash( $_GET['after_success_button_label'] ) ) : '';
		$behavior     = isset( $_GET['after_success_behavior'] ) && is_string( $_GET['after_success_behavior'] ) ? sanitize_text_field( wp_unslash( $_GET['after_success_behavior'] ) ) : '';
		$after_url    = isset( $_GET['after_success_url'] ) && is_string( $_GET['after_success_url'] ) ? esc_url_raw( wp_unslash( $_GET['after_success_url'] ) ) : '';
		$gift         = isset( $_GET['newspack_gift'] ) && is_scalar( $_GET['newspack_gift'] ) && absint( $_GET['newspack_gift'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$attrs = self::build_url_triggered_button_attrs(
			$product->get_type(),
			$product_id,
			$variation_id,
			$coupon,
			[
				'behavior'     => $behavior,
				'url'          => $after_url,
				'button_label' => $button_label,
			]
		);
		// The block decides whether the gift can be sold, as it does for one an editor added.
		if ( $attrs && $gift ) {
			$attrs['gift'] = true;
		}
		return $attrs;
	}

	/**
	 * Block attributes serving a URL trigger for the given product shape.
	 *
	 * Mirrors what the block editor stores: a variable product carries
	 * `is_variable` with the parent as `product` and any lock as `variation`
	 * (view.php collapses the pair onto the variation), while grouped parents
	 * and specific products are `product` alone. A variation lock on a
	 * non-variable product has no serving form, so it is rejected.
	 *
	 * A coupon and after-success settings become block attributes, so they ride to
	 * the checkout as hidden fields exactly as block-configured ones do.
	 *
	 * Only `custom` after-success is accepted: `referrer` returns the reader where
	 * they came from, which a link opened from an email or a QR code has no
	 * referrer or history entry to satisfy.
	 *
	 * @param string $product_type  Product type slug from WC_Product::get_type().
	 * @param int    $product_id    Requested product ID.
	 * @param int    $variation_id  Requested variation ID (0 for none).
	 * @param string $coupon        Requested coupon code ('' for none).
	 * @param array  $after_success {
	 *     Optional. Requested after-checkout behavior.
	 *     @type string $behavior     'custom' to send the reader onward; anything
	 *                                else leaves the thank-you screen alone.
	 *     @type string $url          Destination for the 'custom' behavior.
	 *     @type string $button_label Label for the continue button.
	 * }
	 * @return array Block attributes, or [] when the combination can't be served.
	 */
	public static function build_url_triggered_button_attrs( $product_type, $product_id, $variation_id = 0, $coupon = '', $after_success = [] ) {
		$is_variable = in_array( $product_type, [ 'variable', 'variable-subscription' ], true );
		if ( $variation_id && ! $is_variable ) {
			return [];
		}
		$attrs = [
			'product' => (string) $product_id,
			// The button is submitted programmatically and never shown.
			'text'    => __( 'Complete your purchase', 'newspack-plugin' ),
		];
		if ( $is_variable ) {
			$attrs['is_variable'] = true;
			if ( $variation_id ) {
				$attrs['variation'] = (string) $variation_id;
			}
		}
		// Strict check so a coupon code of "0" still rides along.
		if ( '' !== $coupon ) {
			$attrs['coupon'] = $coupon;
		}
		// The destination is restricted to allowed hosts here (sanitize_after_success_url()
		// with no token), before it becomes a block attribute. view.php mints an
		// after_success_token for any afterSuccessURL it renders — including this
		// synthesized one — so that token only ever vouches for a destination this
		// pre-validation already accepts. Loosening the check here would widen what
		// the minted token blesses; an off-site destination still has to come from
		// a block an editor authored.
		$after_success_url = isset( $after_success['url'] ) ? self::sanitize_after_success_url( $after_success['url'] ) : '';
		if ( isset( $after_success['behavior'] ) && 'custom' === $after_success['behavior'] && '' !== $after_success_url ) {
			$attrs['afterSuccessBehavior'] = 'custom';
			$attrs['afterSuccessURL']      = $after_success_url;
			if ( ! empty( $after_success['button_label'] ) ) {
				$attrs['afterSuccessButtonLabel'] = $after_success['button_label'];
			}
		}
		return $attrs;
	}

	/**
	 * Output the synthesized block, hidden. The URL trigger drives it
	 * programmatically; any picker modals render separately via
	 * render_variation_selection(), outside this hidden wrapper.
	 */
	public static function render_url_triggered_block() {
		if ( '' === self::$url_triggered_block_html ) {
			return;
		}
		echo '<div class="newspack-blocks__url-triggered-checkout" style="display:none">' . self::$url_triggered_block_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Process abandon checkout for modal.
	 */
	public static function process_abandon_checkout() {
		if ( ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		if ( ! self::is_modal_checkout() ) {
			return;
		}

		if ( ! check_ajax_referer( 'newspack_modal_checkout_nonce' ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid nonce.', 'newspack-plugin' ) ] );
			wp_die();
		}

		$cart = \WC()->cart;
		if ( $cart && ! $cart->is_empty() ) {
			$cart->empty_cart();
		}
		self::reset_checkout_registration_flag();

		wp_send_json_success( [ 'message' => __( 'Cart has been emptied.', 'newspack-plugin' ) ] );
		wp_die();
	}

	/**
	 * Filter unsupported Woo Payments features.
	 *
	 * @param array $settings WooCommerce Payments settings.
	 *
	 * @return array Filtered WooCommerce Payments settings.
	 */
	public static function filter_woocommerce_payments_settings( $settings ) {
		if ( ! self::is_modal_checkout() ) {
			return $settings;
		}
		if ( isset( $settings['platform_checkout'] ) ) {
			$settings['platform_checkout'] = 'no';
		}
		return $settings;
	}

	/**
	 * Unhook WooCommerce Payments billing fields update.
	 *
	 * The WC_Payment_Gateway_WCPay->checkout_update_email_field_priority() hook
	 * changes the position of the email address field in the checkout form and
	 * appends a broken Stripelink button to the email input.
	 */
	public static function unhook_woocommerce_payments_update_billing_fields() {
		if ( ! self::is_modal_checkout() ) {
			return;
		}
		if ( ! class_exists( 'WC_Payments' ) ) {
			return;
		}
		$gateway = \WC_Payments::get_gateway();
		if ( ! $gateway ) {
			return;
		}
		$filters = $GLOBALS['wp_filter']['woocommerce_billing_fields'];
		foreach ( $filters as $index => $filter ) {
			$keys = array_keys( $filter );
			foreach ( $keys as $key ) {
				if ( strpos( $key, 'checkout_update_email_field_priority' ) !== false ) {
					remove_filter( 'woocommerce_billing_fields', $key, $index );
				}
			}
		}
	}

	/**
	 * Unhook WooCommerce Payments' express checkout buttons during modal checkout.
	 *
	 * WooPayments 10.4 split Apple Pay / Google Pay into separate gateways. The display
	 * handler attaches display_express_checkout_buttons to woocommerce_checkout_before_customer_details
	 * at init priority 15; when Stripe's express checkout is also active the modal renders
	 * duplicate Apple Pay / Google Pay rows. Removing the hook here suppresses WooPayments'
	 * buttons while leaving Stripe's intact. Hooked on init at priority 20 so WooPayments'
	 * init callback has already attached its actions.
	 */
	public static function unhook_woocommerce_payments_express_checkout_buttons() {
		if ( ! self::is_modal_checkout() ) {
			return;
		}
		if ( ! class_exists( 'WC_Payments' ) || ! class_exists( 'WC_Stripe' ) ) {
			return;
		}
		// Only suppress WooPayments when Stripe is also providing express checkout. Otherwise
		// WooPayments is the only source of Apple Pay / Google Pay in the modal and must render.
		$stripe_settings = get_option( 'woocommerce_stripe_settings', [] );
		if ( 'yes' !== ( $stripe_settings['enabled'] ?? '' )
			|| 'yes' !== ( $stripe_settings['express_checkout'] ?? '' ) ) {
			return;
		}
		if ( ! isset( $GLOBALS['wp_filter']['woocommerce_checkout_before_customer_details'] ) ) {
			return;
		}
		$hook      = $GLOBALS['wp_filter']['woocommerce_checkout_before_customer_details'];
		$callbacks = $hook instanceof \WP_Hook ? $hook->callbacks : (array) $hook;
		foreach ( $callbacks as $priority => $priority_callbacks ) {
			foreach ( array_keys( $priority_callbacks ) as $key ) {
				if ( strpos( $key, 'display_express_checkout_buttons' ) !== false ) {
					remove_action( 'woocommerce_checkout_before_customer_details', $key, $priority );
				}
			}
		}
	}

	/**
	 * Process name your price request for modal.
	 */
	public static function process_name_your_price_request() {
		if ( ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! \Newspack_Blocks::can_use_name_your_price() || ! method_exists( '\WC_Name_Your_Price_Helpers', 'is_nyp' ) ) {
			return;
		}

		check_ajax_referer( 'newspack_checkout_name_your_price' );

		$is_newspack_checkout_nyp = filter_input( INPUT_POST, 'newspack_checkout_name_your_price', FILTER_SANITIZE_NUMBER_INT );
		$product_id               = filter_input( INPUT_POST, 'product_id', FILTER_SANITIZE_NUMBER_INT );

		if ( ! $is_newspack_checkout_nyp || ! $product_id ) {
			return;
		}

		$price     = \WC_Name_Your_Price_Helpers::standardize_number( filter_input( INPUT_POST, 'price', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION ) );
		$max_price = \WC_Name_Your_Price_Helpers::get_maximum_price( $product_id );

		if ( ! empty( $max_price ) && $price > $max_price ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						// Translators: %s is the maximum price.
						__( 'Adjusted price must be less than the maximum of %s.', 'newspack-plugin' ),
						\wc_price( $max_price )
					),
				]
			);

			wp_die();
		}

		$cart_item_data = self::amend_cart_item_data( [ 'referer' => wp_get_referer() ] );

		$quantity = 1;
		foreach ( \WC()->cart->get_cart() as $cart_item_key => $cart_item ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
			if ( $cart_item['product_id'] !== (int) $product_id && $cart_item['variation_id'] !== (int) $product_id ) {
				continue;
			}

			// Re-adding the item for the adjusted price must not silently drop the
			// seats already in the cart.
			$quantity = max( 1, (int) $cart_item['quantity'] );

			$cart_item_data['nyp'] = $price;
			$cart_item_data['base_price'] = isset( $cart_item['base_price'] ) ? $cart_item['base_price'] : $cart_item['nyp'];
			$cart_item_data = self::carry_modal_checkout_stamp( $cart_item_data, $cart_item );

			if ( $price < $cart_item_data['base_price'] ) {
				wp_send_json_error(
					[
						'message' => sprintf(
							// Translators: %s is the name-your-price custom price.
							__( 'Adjusted price must be greater than base price of %s.', 'newspack-plugin' ),
							\wc_price( $cart_item_data['base_price'] )
						),
					]
				);

				wp_die();
			}
		}

		$coupons = \WC()->cart->get_applied_coupons();

		\WC()->cart->empty_cart();
		$cart_item_key = \WC()->cart->add_to_cart( $product_id, $quantity, 0, [], $cart_item_data );

		// A rejected add (e.g. an add-to-cart guard) must not report success: surface
		// the error notice the cart queued for it instead of a thank-you message.
		// The consumer appends this message as an HTML string, and unlike template-
		// rendered notices it never passes through kses on output — so filter any
		// third-party notice content here.
		if ( ! $cart_item_key ) {
			$error_notices = \wc_get_notices( 'error' );
			\wc_clear_notices( 'error' );
			wp_send_json_error(
				[
					'message' => ! empty( $error_notices[0]['notice'] )
						? wp_kses_post( $error_notices[0]['notice'] )
						: __( 'This product could not be added to the cart.', 'newspack-plugin' ),
				]
			);

			wp_die();
		}

		if ( ! empty( $coupons ) ) {
			foreach ( $coupons as $coupon ) {
				\WC()->cart->apply_coupon( $coupon );
			}
		}

		wp_send_json_success(
			[
				'message' => self::get_modal_checkout_labels( 'checkout_nyp_thankyou' ),
				'price'   => \wc_price( $price ),
			]
		);

		wp_die();
	}

	/**
	 * Re-add the cart's product at a new quantity, preserving the line item's data.
	 *
	 * WC_Cart offers no "change this quantity and re-run the add-to-cart guards"
	 * path, so the item is emptied and re-added. That makes the rejected case
	 * dangerous: an add_to_cart() a guard turned down leaves the cart empty, and
	 * WooCommerce answers update_order_review on an empty cart by replacing the
	 * whole checkout form with a "your session has expired" notice
	 * (WC_AJAX::update_order_review_expired()). So a rejection puts the reader's
	 * original line item back before it reports anything.
	 *
	 * Separate from the AJAX handler so it can be tested: filter_input( INPUT_POST )
	 * reads the real request body, which a PHPUnit process does not have.
	 *
	 * @param int $product_id Product ID of the cart's line item.
	 * @param int $quantity   Requested quantity.
	 *
	 * @return string|\WP_Error New cart item key, or a WP_Error carrying the message to show the reader.
	 */
	public static function update_cart_quantity( $product_id, $quantity ) {
		// Same clamp the initial add goes through, so a product that may not be sold
		// in multiples cannot be raised past one from inside the modal either.
		$quantity       = self::clamp_quantity( $quantity, $product_id );
		$cart           = \WC()->cart;
		$cart_item_data = self::amend_cart_item_data( [ 'referer' => wp_get_referer() ] );

		$original_quantity = 0;
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( (int) $cart_item['product_id'] !== (int) $product_id && (int) $cart_item['variation_id'] !== (int) $product_id ) {
				continue;
			}
			// WooCommerce Subscriptions writes these onto the cart item from the request
			// that started the switch, renewal, resubscribe or first payment, and this
			// rebuild has no such request behind it. Re-adding would drop the record and
			// raise a second full-price subscription at checkout. A switch chooses its
			// seat count in the tier picker, which submits the whole switch again.
			foreach ( self::WCS_SUBSCRIPTION_CART_ITEM_KEYS as $wcs_key ) {
				if ( ! empty( $cart_item[ $wcs_key ] ) ) {
					return new \WP_Error(
						'newspack_blocks_quantity_subscription_cart',
						__( 'Go back and choose the number you want before changing your subscription.', 'newspack-plugin' )
					);
				}
			}
			$original_quantity = max( 1, (int) $cart_item['quantity'] );
			foreach ( self::get_preserved_cart_item_keys() as $key ) {
				if ( isset( $cart_item[ $key ] ) ) {
					$cart_item_data[ $key ] = $cart_item[ $key ];
				}
			}
		}

		// Nothing to change, and emptying the cart for a product that was never in
		// it would destroy whatever the reader is actually buying.
		if ( ! $original_quantity ) {
			return new \WP_Error(
				'newspack_blocks_quantity_not_in_cart',
				__( 'This product is not in the cart.', 'newspack-plugin' )
			);
		}

		$coupons = $cart->get_applied_coupons();

		$cart->empty_cart();
		$cart_item_key = $cart->add_to_cart( $product_id, $quantity, 0, [], $cart_item_data );

		if ( ! $cart_item_key ) {
			// Read the rejection before restoring, so the restore's own notices
			// cannot be mistaken for it.
			$error_notices = \wc_get_notices( 'error' );
			\wc_clear_notices( 'error' );
			$cart->add_to_cart( $product_id, $original_quantity, 0, [], $cart_item_data );
			self::reapply_coupons( $coupons );

			// The consumer appends this message as an HTML string, and unlike
			// template-rendered notices it never passes through kses on output — so
			// filter any third-party notice content here.
			return new \WP_Error(
				'newspack_blocks_quantity_rejected',
				! empty( $error_notices[0]['notice'] )
					? wp_kses_post( $error_notices[0]['notice'] )
					: __( 'This product could not be added to the cart.', 'newspack-plugin' )
			);
		}

		self::reapply_coupons( $coupons );

		return $cart_item_key;
	}

	/**
	 * Re-apply coupons to the cart after it has been emptied and rebuilt.
	 *
	 * @param string[] $coupons Coupon codes.
	 */
	private static function reapply_coupons( $coupons ) {
		if ( empty( $coupons ) ) {
			return;
		}
		foreach ( $coupons as $coupon ) {
			\WC()->cart->apply_coupon( $coupon );
		}
	}

	/**
	 * Process an in-modal quantity change: re-add the cart's single product at
	 * the requested quantity.
	 */
	public static function process_quantity_request() {
		if ( ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return;
		}

		check_ajax_referer( 'newspack_checkout_quantity' );

		$product_id = filter_input( INPUT_POST, 'product_id', FILTER_SANITIZE_NUMBER_INT );
		$quantity   = filter_input( INPUT_POST, 'quantity', FILTER_SANITIZE_NUMBER_INT );

		// A missing quantity is a malformed request. "0" is a real value the floor
		// below handles, so it must not be mistaken for an absent one.
		if ( ! $product_id || ! is_string( $quantity ) || '' === $quantity ) {
			return;
		}

		// The real bounds check belongs to whoever hooked the field filter and runs
		// inside add_to_cart(). This only keeps a 0 or negative from reaching the
		// cart as a silent item removal.
		$quantity = max( 1, (int) $quantity );

		$result = self::update_cart_quantity( (int) $product_id, $quantity );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );

			wp_die();
		}

		wp_send_json_success(
			[
				'message'       => __( 'Updated.', 'newspack-plugin' ),
				// update_order_review only returns the review-order table and payment-box
				// fragments, so the #modal-checkout-product-details data carrier — which
				// sits outside the checkout form and feeds the GA4 events — would keep
				// reporting the page-load quantity.
				'checkout_data' => Checkout_Data::get_checkout_data( \WC()->cart ),
			]
		);

		wp_die();
	}

	/**
	 * The cart item keys a quantity change carries over.
	 *
	 * @return string[]
	 */
	private static function get_preserved_cart_item_keys() {
		/**
		 * Filters the cart item keys the in-modal quantity form carries over when it
		 * re-adds the product at a new quantity. A plugin that turned the quantity
		 * field on for a product is the one that knows what its cart item holds.
		 *
		 * @param string[] $keys Cart item keys to preserve.
		 */
		return (array) apply_filters( 'newspack_blocks_modal_checkout_preserved_cart_item_keys', self::PRESERVED_CART_ITEM_KEYS );
	}

	/**
	 * Render the markup necessary for the modal checkout.
	 */
	public static function render_modal_markup() {
		if ( ! self::$has_modal ) {
			return;
		}
		// Never inside the iframe this markup creates: the container would nest in
		// itself, putting a second "Complete your transaction" dialog in the
		// reader's checkout (NPPD-2170).
		if ( self::is_modal_checkout() ) {
			return;
		}
		/**
		* Filters the header title for the modal checkout.
		*
		* @param string $title The title.
		*/
		$title        = self::get_modal_checkout_labels( 'checkout_modal_title' );
		$class_prefix = self::get_class_prefix();
		?>
		<dialog id="newspack_modal_checkout" class="<?php echo esc_attr( "$class_prefix {$class_prefix}__modal-container" ); ?>" aria-labelledby="newspack-modal-checkout-label">
			<div class="<?php echo esc_attr( "{$class_prefix}__modal-container__overlay" ); ?>"></div>
			<div class="<?php echo esc_attr( "{$class_prefix}__modal" ); ?>">
				<header class="<?php echo esc_attr( "{$class_prefix}__modal__header" ); ?>">
					<h2 id="newspack-modal-checkout-label"><?php echo esc_html( $title ); ?></h2>
					<button class="<?php echo esc_attr( "{$class_prefix}__button {$class_prefix}__button--icon {$class_prefix}__button--ghost {$class_prefix}__modal__close" ); ?>">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" role="img" aria-hidden="true" focusable="false">
							<path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12 19 6.41z"/>
						</svg>
					</button>
				</header>
				<section class="<?php echo esc_attr( "{$class_prefix}__modal__content" ); ?>">
					<div class="<?php echo esc_attr( "{$class_prefix}__spinner" ); ?>">
						<span></span>
					</div>
				</section>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Update product price string for subscriptions to use "per" instead of "/".
	 *
	 * @param string $price_string The price string.
	 */
	public static function update_subscriptions_product_price_string( $price_string ) {
		$price_string = str_replace( ' / ', ' ' . __( 'per', 'newspack-plugin' ) . ' ', $price_string );
		return $price_string;
	}

	/**
	 * Update price to remove empty decimals (.00) if over three digits.
	 *
	 * @param string $price_string The price string.
	 */
	public static function maybe_remove_decimal_spaces( $price_string ) {
		$decimal_separator = wc_get_price_decimal_separator();
		$pattern           = '/\b\d{3,}' . preg_quote( $decimal_separator, '/' ) . '00\b/';
		preg_match( $pattern, $price_string, $matches );
		if ( ! empty( $matches ) ) {
			$replace_pattern = '/' . preg_quote( $decimal_separator, '/' ) . '00$/';
			$price_string    = preg_replace( $pattern, preg_replace( $replace_pattern, '', $matches[0] ), $price_string );
		}
		return $price_string;
	}

	/**
	 * Render variation selection modal for variable products.
	 */
	public static function render_variation_selection() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		if ( ! class_exists( 'Newspack\Subscriptions_Tiers' ) || ! method_exists( 'Newspack\Subscriptions_Tiers', 'render_form' ) ) {
			return;
		}

		add_filter( 'woocommerce_subscriptions_product_price_string', [ __CLASS__, 'update_subscriptions_product_price_string' ], 10, 1 );
		add_filter( 'formatted_woocommerce_price', [ __CLASS__, 'maybe_remove_decimal_spaces' ], 10, 1 );
		foreach ( array_unique( array_merge( array_keys( self::$products ), array_keys( self::$gift_products ) ) ) as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product || ( ! $product->is_type( 'variable' ) && ! $product->is_type( 'variable-subscription' ) && ! $product->is_type( 'grouped' ) ) ) {
				continue;
			}
			if ( isset( self::$products[ $product_id ] ) ) {
				self::render_variation_modal( $product, false );
			}
			if ( isset( self::$gift_products[ $product_id ] ) ) {
				self::render_variation_modal( $product, true );
			}
		}
	}

	/**
	 * Render the modal a reader picks a product's variation in. A gift button's own
	 * modal shows each variation's gift price and length, grouped as the gift picker
	 * groups them.
	 *
	 * @param \WC_Product $product Variable or grouped product.
	 * @param bool        $gift    Whether the modal is for a gift button.
	 */
	private static function render_variation_modal( $product, $gift ) {
		/**
		* Filters the header title for the modal checkout.
		*
		* @param string $title The title.
		*/
		$title        = self::get_modal_checkout_labels( 'variation_modal_title' );
		$class_prefix = self::get_class_prefix();
		$product_id   = $product->get_id();
		$label_id     = 'newspack-modal-variation-label-' . $product_id . ( $gift ? '-gift' : '' );
		$gift_price   = $gift && method_exists( '\Newspack\Gift_Subscriptions', 'get_gift_price_label' )
			? function ( $price_html, $card_product ) {
				return \Newspack\Gift_Subscriptions::get_gift_price_label( $card_product );
			}
			: null;
		$gift_tiers   = $gift && method_exists( '\Newspack\Gift_Subscriptions', 'get_gift_form_tiers' )
			? function ( $tiers, $form_product ) {
				return \Newspack\Gift_Subscriptions::get_gift_form_tiers( $form_product );
			}
			: null;
		?>
		<dialog
			class="<?php echo esc_attr( "$class_prefix {$class_prefix}__modal-container newspack-blocks__modal-variation" ); ?>"
			data-product-id="<?php echo esc_attr( $product_id ); ?>"
			<?php echo $gift ? 'data-gift="1"' : ''; ?>
			aria-labelledby="<?php echo esc_attr( $label_id ); ?>"
		>
			<div class="<?php echo esc_attr( "{$class_prefix}__modal-container__overlay" ); ?>"></div>
			<div class="<?php echo esc_attr( "{$class_prefix}__modal {$class_prefix}__modal--small" ); ?>">
				<header class="<?php echo esc_attr( "{$class_prefix}__modal__header" ); ?>">
					<h2 id="<?php echo esc_attr( $label_id ); ?>"><?php echo esc_html( $title ); ?></h2>
					<button class="<?php echo esc_attr( "{$class_prefix}__button {$class_prefix}__button--icon {$class_prefix}__button--ghost {$class_prefix}__modal__close" ); ?>">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" role="img" aria-hidden="true" focusable="false">
							<path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12 19 6.41z"/>
						</svg>
					</button>
				</header>
				<section class="<?php echo esc_attr( "{$class_prefix}__modal__content" ); ?>">
					<?php
					if ( $gift_price ) {
						add_filter( 'newspack_subscriptions_tiers_card_price_html', $gift_price, 10, 2 );
					}
					if ( $gift_tiers ) {
						add_filter( 'newspack_subscriptions_tiers_form_tiers', $gift_tiers, 10, 2 );
					}
					\Newspack\Subscriptions_Tiers::render_form( $product );
					if ( $gift_tiers ) {
						remove_filter( 'newspack_subscriptions_tiers_form_tiers', $gift_tiers, 10 );
					}
					if ( $gift_price ) {
						remove_filter( 'newspack_subscriptions_tiers_card_price_html', $gift_price, 10 );
					}
					?>
				</section>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Enqueue scripts for the checkout page rendered in a modal.
	 */
	public static function enqueue_scripts() {
		if (
			( ! function_exists( 'is_checkout' ) || ! is_checkout() ) &&
			( ! function_exists( 'is_cart' ) || ! is_cart() ) &&
			( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() )
		) {
			return;
		}

		if ( ! self::is_modal_checkout() ) {
			return;
		}

		$dependencies = [ 'jquery', 'wc-checkout' ];
		// Add support reCAPTCHA dependencies, if connected.
		if ( class_exists( 'Newspack\Recaptcha' ) && \Newspack\Recaptcha::can_use_captcha() ) {
			$dependencies[] = \Newspack\Recaptcha::SCRIPT_HANDLE;
		}

		wp_enqueue_script(
			'newspack-blocks-modal-checkout',
			plugins_url( 'dist/modalCheckout.js', \NEWSPACK_BLOCKS__PLUGIN_FILE ),
			$dependencies,
			\Newspack_Blocks::asset_version( 'modalCheckout' ),
			[
				'strategy'  => 'async',
				'in_footer' => true,
			]
		);
		wp_localize_script(
			'newspack-blocks-modal-checkout',
			'newspackBlocksModalCheckout',
			[
				'ajax_url'              => admin_url( 'admin-ajax.php' ),
				'nyp_nonce'             => wp_create_nonce( 'newspack_checkout_name_your_price' ),
				'quantity_nonce'        => wp_create_nonce( 'newspack_checkout_quantity' ),
				'gift_mode_nonce'       => wp_create_nonce( 'newspack_checkout_gift_mode' ),
				'quantity_error'        => __( 'Something went wrong. Please try again.', 'newspack-plugin' ),
				'checkout_nonce'        => wp_create_nonce( 'newspack_modal_checkout_nonce' ),
				'newspack_class_prefix' => self::get_class_prefix(),
				'is_checkout_complete'  => function_exists( 'is_order_received_page' ) && is_order_received_page(),
				'divider_text'          => esc_html__( 'Or', 'newspack-plugin' ),
				'error_icon'            => method_exists( '\Newspack\Newspack_UI', 'get_notice_icons' ) ? \Newspack\Newspack_UI_Icons::get_svg( \Newspack\Newspack_UI::get_notice_icons()['error'] ) : '',
				'is_error'              => ! is_checkout() && ! is_order_received_page(),
				'labels'                => [
					'billing_details'          => self::get_modal_checkout_labels( 'billing_details' ),
					'shipping_details'         => self::get_modal_checkout_labels( 'shipping_details' ),
					'gift_recipient'           => self::get_modal_checkout_labels( 'gift_recipient' ),
					'gift_for'                 => self::get_modal_checkout_labels( 'gift_for' ),
					'gift_first_name_required' => self::get_modal_checkout_labels( 'gift_first_name_required' ),
					'gift_last_name_required'  => self::get_modal_checkout_labels( 'gift_last_name_required' ),
					'gift_email_required'      => self::get_modal_checkout_labels( 'gift_email_required' ),
					'gift_email_invalid'       => self::get_modal_checkout_labels( 'gift_email_invalid' ),
					'gift_send_date_required'  => self::get_modal_checkout_labels( 'gift_send_date_required' ),
					'gift_delivery_address'    => self::get_modal_checkout_labels( 'gift_delivery_address' ),
					'critical_error'           => self::get_modal_checkout_labels( 'checkout_critical_error' ),
					'complete_button'          => self::order_button_text_with_price(),
				],
			]
		);
		wp_enqueue_style(
			'newspack-blocks-modal-checkout',
			plugins_url( 'dist/modalCheckout.css', \NEWSPACK_BLOCKS__PLUGIN_FILE ),
			[],
			\Newspack_Blocks::asset_version( 'modalCheckout' )
		);
	}

	/**
	 * Dequeue scripts not needed in the modal checkout.
	 */
	public static function dequeue_scripts() {
		/**
		 * Prevents dequeuing of scripts in modal checkout. By default,
		 * Newspack removes unnecessary scripts to improve modal checkout performance.
		 *
		 * @constant NEWSPACK_ALLOW_ALL_CHECKOUT_SCRIPTS
		 * @type     bool
		 * @default  Unnecessary scripts dequeued in modal checkout
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_ALLOW_ALL_CHECKOUT_SCRIPTS', true );
		 */
		if (
			! self::is_modal_checkout() ||
			( defined( 'NEWSPACK_ALLOW_ALL_CHECKOUT_SCRIPTS' ) && NEWSPACK_ALLOW_ALL_CHECKOUT_SCRIPTS )
		) {
			return;
		}

		global $wp_scripts, $wp_styles;

		$payment_gateways       = \WC()->payment_gateways->get_available_payment_gateways();
		$allowed_gateway_assets = [];
		if ( ! empty( $payment_gateways ) ) {
			foreach ( array_keys( $payment_gateways ) as $gateway ) {
				$class                    = get_class( $payment_gateways[ $gateway ] );
				$plugin_file              = ( new \ReflectionClass( $class ) )->getFileName();
				$plugin_base              = \plugin_basename( $plugin_file );
				$plugin_slug              = explode( '/', $plugin_base )[0];
				$allowed_gateway_assets[] = $plugin_slug;
			}
		}

		/**
		 * Filters the allowed styles to render in the modal checkout
		 *
		 * @param string[] $allowed_styles Array of allowed assets handles.
		 */
		$allowed_styles = apply_filters( 'newspack_blocks_modal_checkout_allowed_styles', self::$allowed_styles );
		foreach ( $wp_styles->registered as $handle => $wp_style ) {
			$allowed = false;
			foreach ( $allowed_styles as $allowed_style ) {
				if ( 0 === strpos( $handle, $allowed_style ) ) {
					$allowed = true;
					break;
				}
			}
			if ( ! empty( $payment_gateways ) ) {
				foreach ( $allowed_gateway_assets as $gateway ) {
					if ( false !== strpos( $wp_style->src, $gateway ) ) {
						$allowed = true;
						break;
					}
				}
			}
			if ( ! $allowed ) {
				wp_dequeue_style( $handle );
			}
		}

		/**
		 * Filters the allowed scripts to render in the modal checkout
		 *
		 * @param string[] $allowed_scripts Array of allowed assets handles.
		 */
		$allowed_scripts = apply_filters( 'newspack_blocks_modal_checkout_allowed_scripts', self::$allowed_scripts );
		foreach ( $wp_scripts->registered as $handle => $wp_script ) {
			$allowed = false;
			foreach ( $allowed_scripts as $allowed_script ) {
				if ( 0 === strpos( $handle, $allowed_script ) ) {
					$allowed = true;
					break;
				}
			}
			foreach ( $allowed_gateway_assets as $gateway ) {
				if ( $wp_script->src !== null && false !== strpos( $wp_script->src, $gateway ) ) {
					$allowed = true;
					break;
				}
			}
			if ( ! $allowed ) {
				wp_dequeue_script( $handle );
			}
		}
	}

	/**
	 * Remove any hooks that may not work nicely with the modal checkout.
	 */
	public static function remove_hooks() {
		if ( ! self::is_modal_checkout() ) {
			return;
		}

		$remove_list = [];

		// reCaptcha for WooCommerce.
		if ( class_exists( 'I13_Woo_Recpatcha' ) ) {
			global $i13_woo_recpatcha;
			array_push(
				$remove_list,
				[
					'hook'     => 'woocommerce_review_order_before_payment',
					'callback' => array( $i13_woo_recpatcha, 'i13woo_extra_checkout_fields' ),
				],
				[
					'hook'     => 'woocommerce_after_checkout_validation',
					'callback' => array( $i13_woo_recpatcha, 'i13_woocomm_validate_checkout_captcha' ),
				],
				[
					'hook'     => 'woocommerce_pay_order_before_submit',
					'callback' => array( $i13_woo_recpatcha, 'i13woo_extra_checkout_fields' ),
				],
				[
					'hook'     => 'woocommerce_review_order_before_submit',
					'callback' => array( $i13_woo_recpatcha, 'i13woo_extra_checkout_fields' ),
				],
				[
					'hook'     => 'woocommerce_pay_order_before_submit',
					'callback' => array( $i13_woo_recpatcha, 'i13woo_extra_checkout_fields_pay_order' ),
				],
				[
					'hook'     => 'woocommerce_proceed_to_checkout',
					'callback' => array( $i13_woo_recpatcha, 'i13_woocommerce_payment_request_btn_captcha' ),
				],
				[
					'hook'     => 'wp_head',
					'callback' => array( $i13_woo_recpatcha, 'i13_add_header_metadata' ),
				]
			);
		}
		// OneSignal.
		if ( class_exists( 'OneSignal_Public' ) ) {
			array_push(
				$remove_list,
				[
					'hook'     => 'wp_head',
					'callback' => 'onesignal_init', // V3.
				],
				[
					'hook'     => 'wp_head',
					'callback' => array( 'OneSignal_Public', 'onesignal_header' ), // V2.
				]
			);
		}

		/**
		 * Filters the hooks to remove from the modal checkout.
		 *
		 * @param string[] $remove_list Array of hooks to remove.
		 */
		$remove_list = apply_filters( 'newspack_blocks_modal_checkout_remove_hooks', $remove_list );

		foreach ( $remove_list as $remove ) {
			$priority = has_action( $remove['hook'], $remove['callback'] );
			remove_action( $remove['hook'], $remove['callback'], $priority );
		}
	}

	/**
	 * Exclude the Modal Checkout from 'Coming Soon' mode.
	 */
	public static function disable_coming_soon() {
		return self::is_modal_checkout();
	}

	/**
	 * Enqueue script for triggering modal checkout.
	 *
	 * @param int  $product_id Product ID (optional).
	 * @param bool $gift       Whether a gift button sells the product (optional).
	 */
	public static function enqueue_modal( $product_id = null, $gift = false ) {
		// Don't enqueue the modal if WooCommerce is not available.
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		self::$has_modal = true;
		if ( ! empty( $product_id ) && $gift ) {
			self::$gift_products[ $product_id ] = true;
		} elseif ( ! empty( $product_id ) ) {
			self::$products[ $product_id ] = true;
		}
		wp_enqueue_script(
			'newspack-blocks-modal',
			plugins_url( 'dist/modal.js', \NEWSPACK_BLOCKS__PLUGIN_FILE ),
			[],
			\Newspack_Blocks::asset_version( 'modal' ),
			[
				'strategy'  => 'async',
				'in_footer' => true,
			]
		);
		wp_localize_script(
			'newspack-blocks-modal',
			'newspackBlocksModal',
			[
				'ajax_url'                        => admin_url( 'admin-ajax.php' ),
				'checkout_registration_flag'      => self::CHECKOUT_REGISTRATION_FLAG,
				'newspack_class_prefix'           => self::get_class_prefix(),
				'is_registration_required'        => self::is_registration_required(),
				'has_unsupported_payment_gateway' => self::has_unsupported_payment_gateway(),
				'checkout_url'                    => remove_query_arg( 'my_account_checkout', add_query_arg( 'modal_checkout', '1', wc_get_checkout_url() ) ),
				'labels'                          => [
					'auth_modal_title'     => self::get_modal_checkout_labels( 'auth_modal_title' ),
					'checkout_modal_title' => self::get_modal_checkout_labels( 'checkout_modal_title' ),
					'register_modal_title' => self::get_modal_checkout_labels( 'register_modal_title' ),
					'signin_modal_title'   => self::get_modal_checkout_labels( 'signin_modal_title' ),
					'thankyou_modal_title' => self::get_modal_checkout_labels( 'checkout_success' ),
					'critical_error'       => self::get_modal_checkout_labels( 'checkout_critical_error' ),
				],

				'processing_payment_messages'     => [
					[
						'text'  => __( 'Processing payment...', 'newspack-plugin' ),
						'delay' => 0,
					],
					[
						'text'  => __( 'Processing payment...', 'newspack-plugin' ),
						'delay' => 250,
					],
					[
						'text'  => __( 'Verifying details...', 'newspack-plugin' ),
						'delay' => 8000,
					],
					[
						'text'  => __( 'Finalizing transaction...', 'newspack-plugin' ),
						'delay' => 14000,
					],
				],
			]
		);
		wp_enqueue_style(
			'newspack-blocks-modal',
			plugins_url( 'dist/modal.css', \NEWSPACK_BLOCKS__PLUGIN_FILE ),
			[],
			\Newspack_Blocks::asset_version( 'modal' )
		);
	}

	/**
	 * Whether this request was meant to build the cart for a modal checkout, and failed to.
	 *
	 * @return bool
	 */
	public static function should_keep_cart_errors(): bool {
		return ! empty( $_SERVER[ self::CART_SETUP_HEADER ] ) && function_exists( 'WC' ) && \WC()->cart && \WC()->cart->is_empty();
	}

	/**
	 * Skip rendering the cart page for a request that only builds the cart. WooCommerce
	 * forgets its notices once a page prints them, and nobody sees this page: the reader
	 * sees the modal checkout, which loads next and has to say what went wrong.
	 */
	public static function keep_cart_errors_for_modal(): void {
		if ( function_exists( 'is_cart' ) && \is_cart() && self::should_keep_cart_errors() ) {
			nocache_headers();
			exit;
		}
	}

	/**
	 * What to tell the reader when the modal checkout has no checkout to show:
	 * WooCommerce's errors, or a general message if it gave none.
	 *
	 * Clears every WooCommerce notice, not only the errors: the rest are about the checkout
	 * that failed ("Complete checkout to renew your subscription"), so no later page should
	 * show them.
	 *
	 * @param string $action_type What the modal checkout was opened for.
	 *
	 * @return string[] Messages, without markup.
	 */
	public static function take_error_messages( string $action_type = '' ): array {
		$messages = [];
		foreach ( \wc_get_notices( 'error' ) as $error ) {
			$messages[] = wp_strip_all_tags( $error['notice'] ?? '' );
		}
		\wc_clear_notices();
		// Each failed attempt queues the same errors again.
		$messages = array_values( array_unique( array_filter( $messages ) ) );
		if ( ! empty( $messages ) ) {
			return $messages;
		}
		if ( in_array( $action_type, self::PAY_ORDER_ACTION_TYPES, true ) ) {
			return [ __( "We're sorry, this order can't be paid online. Please contact us for help.", 'newspack-plugin' ) ];
		}
		return [ __( "We're sorry, there was an unexpected error. Please try again in a few minutes.", 'newspack-plugin' ) ];
	}

	/**
	 * Use stripped down template for modal checkout.
	 *
	 * @param string $template The template to render.
	 *
	 * @return string
	 */
	public static function get_checkout_template( $template ) {
		if ( ! self::is_modal_checkout() ) {
			return $template;
		}
		// Ensure we are on a wc page or endpoint.
		if (
			( ! function_exists( 'is_checkout' ) && ! is_checkout() ) &&
			( ! function_exists( 'is_cart' ) && ! is_cart() ) &&
			( ! function_exists( 'is_wc_endpoint_url' ) && ! is_wc_endpoint_url() )
		) {
			return $template;
		}
		$class_prefix = self::get_class_prefix();
		$gift_title   = is_checkout() && ! is_order_received_page() ? self::get_gift_mode_title() : '';
		ob_start();
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>" />
			<meta name="viewport" content="width=device-width, initial-scale=1" />
			<link rel="profile" href="https://gmpg.org/xfn/11" />
			<?php wp_head(); ?>
		</head>
		<body <?php body_class( "$class_prefix {$class_prefix}__modal__content" ); ?> id="newspack_modal_checkout_container"<?php echo $gift_title ? ' data-modal-title="' . esc_attr( $gift_title ) . '"' : ''; ?>>
			<?php
			if ( is_checkout() || is_order_received_page() ) {
				echo do_shortcode( '[woocommerce_checkout]' );
			} else {
				// If template is not checkout or order received we want to render an error and back button in modal checkout context.
				?>
				<div class="newspack-ui__notice newspack-ui__notice--error">
					<?php
					if ( method_exists( '\Newspack\Newspack_UI', 'print_notice_icon' ) ) {
						\Newspack\Newspack_UI::print_notice_icon( 'error' );
					}
					?>
					<div>
						<?php
						$action_type = isset( $_REQUEST['action_type'] ) ? sanitize_key( $_REQUEST['action_type'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
						foreach ( self::take_error_messages( $action_type ) as $message ) {
							printf( '<p>%s</p>', esc_html( $message ) );
						}
						?>
					</div>
				</div>
				<button class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" id="checkout_error_back" type="submit"><?php esc_html_e( 'Go back', 'newspack-plugin' ); ?></button>
				<?php
			}
				wp_footer();
			?>
		</body>
		</html>
		<?php
		ob_end_flush();
	}

	/**
	 * Behaviors that have somewhere to go once checkout finishes.
	 *
	 * Anything else leaves the reader in a modal that won't move and won't close, so it is
	 * treated as "close the modal" instead.
	 *
	 * @var string[]
	 */
	const AFTER_SUCCESS_BEHAVIORS = [ 'custom', 'referrer' ];

	/**
	 * Reduce a post-checkout destination to a single comparable form.
	 *
	 * Signing and verifying have to agree on the exact string, and the value passes through
	 * sanitising on its way between them, so both sides normalise here rather than each
	 * doing their own.
	 *
	 * @param string $url The requested destination.
	 *
	 * @return string The normalised destination, or an empty string.
	 */
	public static function normalize_after_success_url( $url ) {
		$url = sanitize_url( (string) $url );

		if ( empty( $url ) ) {
			return '';
		}

		// Core compares hosts case-sensitively; host names aren't. Rebuild from the parsed
		// parts rather than replacing the host in the string: the host can appear again
		// inside a query parameter, and a `user@host` authority never matches `://host` at
		// all, so a string replacement either rewrites too much or nothing.
		$parts = wp_parse_url( $url );
		if ( ! empty( $parts['host'] ) && strtolower( $parts['host'] ) !== $parts['host'] ) {
			$parts['host'] = strtolower( $parts['host'] );
			$url           = self::build_url( $parts );
		}

		return $url;
	}

	/**
	 * Reassemble a URL from `wp_parse_url()` parts.
	 *
	 * @param array $parts Parsed URL parts.
	 *
	 * @return string
	 */
	private static function build_url( $parts ) {
		$user = $parts['user'] ?? '';
		$pass = isset( $parts['pass'] ) ? ':' . $parts['pass'] : '';
		$auth = $user ? $user . $pass . '@' : '';

		// A destination with a host but no scheme is protocol-relative. Losing the `//` here
		// would turn it into a relative path, which changes where the reader lands and makes
		// this function non-idempotent — and the token signs a normalised value at mint and
		// normalises again at read, so idempotence is what makes it verify.
		$prefix = isset( $parts['scheme'] )
			? $parts['scheme'] . '://'
			: ( isset( $parts['host'] ) ? '//' : '' );

		return $prefix
			. $auth
			. ( $parts['host'] ?? '' )
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
			. ( $parts['path'] ?? '' )
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' )
			. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
	}

	/**
	 * Whether a post is published, read from the stored status.
	 *
	 * `get_post_status()` reports an attachment as `publish` whatever its stored status, so a
	 * token could be minted from one and could not be revoked by unpublishing. Reading the
	 * field directly returns the real status, and also steps around the `get_post_status`
	 * filter, which would otherwise let any plugin move this gate.
	 *
	 * @param int $post_id The post to check.
	 *
	 * @return boolean
	 */
	private static function is_published_post( $post_id ) {
		return 'publish' === get_post_field( 'post_status', (int) $post_id );
	}

	/**
	 * The post a block is being rendered for.
	 *
	 * `get_the_ID()` is empty outside the loop, which is where a block in a widget or a footer
	 * template part renders. The queried object covers that, but only when it is a post: on an
	 * archive it is a term, whose ID would otherwise be read as an unrelated post's.
	 *
	 * @return int Post ID, or 0.
	 */
	private static function get_after_success_post_id() {
		$post_id = (int) get_the_ID();

		if ( $post_id ) {
			return $post_id;
		}

		$queried = get_queried_object();

		return $queried instanceof \WP_Post ? (int) $queried->ID : 0;
	}

	/**
	 * Sign a value for the post-checkout destination it belongs to.
	 *
	 * Namespaced so this never produces the same digest as another use of the same key —
	 * `wp_hash()` with the auth salt also backs the magic-link and email-change secrets, and
	 * these signatures are published in page HTML.
	 *
	 * @param string $payload The value to sign.
	 *
	 * @return string
	 */
	private static function sign_after_success_payload( $payload ) {
		// The namespace prefix is what separates this from every other use of the same key and
		// algorithm. `Reader_Registration::get_frontend_registration_key()` also produces
		// `hash_hmac( 'sha256', …, wp_salt( 'auth' ) )` and publishes the result to the front
		// end, so nothing but this prefix distinguishes the two. Never register an integration
		// ID that begins with it.
		//
		// The blog ID is included because `wp_salt()` is network-scoped: without it, a token
		// minted on one site of a network verifies on every other site in that network.
		$namespace = 'newspack_blocks_after_success|' . get_current_blog_id() . '|';

		return hash_hmac( 'sha256', $namespace . $payload, wp_salt( 'auth' ) );
	}

	/**
	 * Mint a token vouching for a post-checkout destination a block was configured with.
	 *
	 * Minted where the block renders, which is the last point this site knows the destination
	 * came from its own content rather than from the request. Two properties matter:
	 *
	 * The destination travels *inside* the token rather than beside it. The token's alphabet
	 * is URL-safe base64 plus a dot, so the sanitising the value meets in transit — which
	 * variously deletes percent-encoded octets, drops non-ASCII bytes and HTML-encodes `&`
	 * and `'` — cannot alter it. Signing the bare URL and hoping every transit point leaves
	 * it alone is what this avoids.
	 *
	 * The token is bound to the post being rendered, and only published posts are signed, so
	 * a token cannot be minted through the block-renderer REST route or a draft preview by
	 * someone who can edit posts but not publish them.
	 *
	 * `hash_hmac` rather than a nonce: the token has to survive page caching and a reader who
	 * signs in partway through checkout, and a nonce is bound to a user and a time window.
	 *
	 * @param string $url     The destination to vouch for.
	 * @param int    $post_id The post being rendered. Defaults to the current post.
	 *
	 * @return string The token, or an empty string if there is nothing to vouch for.
	 */
	public static function get_after_success_token( $url, $post_id = 0 ) {
		$url = self::normalize_after_success_url( $url );

		if ( '' === $url ) {
			return '';
		}

		$post_id = $post_id ? (int) $post_id : self::get_after_success_post_id();

		if ( ! $post_id || ! self::is_published_post( $post_id ) ) {
			return '';
		}

		$payload = self::encode_after_success_payload(
			[
				'u' => $url,
				'p' => $post_id,
			]
		);

		return $payload . '.' . self::sign_after_success_payload( $payload );
	}

	/**
	 * Read a destination back out of a token, if this site vouched for it.
	 *
	 * @param string $token The token offered with the request.
	 *
	 * @return string The destination, or an empty string if the token is not this site's.
	 */
	public static function parse_after_success_token( $token ) {
		$token = (string) $token;

		if ( '' === $token || false === strpos( $token, '.' ) ) {
			return '';
		}

		list( $payload, $signature ) = explode( '.', $token, 2 );

		if ( '' === $payload || '' === $signature ) {
			return '';
		}

		if ( ! hash_equals( self::sign_after_success_payload( $payload ), $signature ) ) {
			return '';
		}

		$claims = self::decode_after_success_payload( $payload );

		if ( empty( $claims['u'] ) || empty( $claims['p'] ) ) {
			return '';
		}

		// Checked at read time as well as at mint time: a post that has since been
		// unpublished should stop vouching for its destination.
		if ( ! self::is_published_post( (int) $claims['p'] ) ) {
			return '';
		}

		return self::normalize_after_success_url( $claims['u'] );
	}

	/**
	 * Encode token claims into a form transit cannot alter.
	 *
	 * @param array $claims The claims to encode.
	 *
	 * @return string URL-safe base64.
	 */
	private static function encode_after_success_payload( $claims ) {
		return rtrim( strtr( base64_encode( (string) wp_json_encode( $claims ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decode token claims.
	 *
	 * @param string $payload URL-safe base64.
	 *
	 * @return array The claims, or an empty array if the payload is unreadable.
	 */
	private static function decode_after_success_payload( $payload ) {
		$json = base64_decode( strtr( $payload, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $json ) {
			return [];
		}

		$claims = json_decode( $json, true );

		return is_array( $claims ) ? $claims : [];
	}

	/**
	 * Reduce a post-checkout destination to one this site is willing to send readers to.
	 *
	 * The destination reaches the thank-you page through the request, whether it came from
	 * the block's own settings or from the link the reader followed, and by that point the
	 * two look alike. A signature tells them apart: one is minted when a block renders a
	 * destination a publisher configured, so a destination carrying a valid one is this
	 * site's own and is honoured wherever it points.
	 *
	 * Everything else falls to core's redirect validation, which accepts what
	 * `allowed_redirect_hosts` reports — this site's own host, plus whatever a publisher
	 * adds through that filter, plus anything another plugin has added (`Newspack\NRH`
	 * registers one). A destination arriving in a link with no signature has to clear that
	 * bar, which is what keeps a crafted link from choosing where a reader lands.
	 *
	 * @param string $url   The requested destination.
	 * @param string $token Token offered with the request, if any.
	 *
	 * @return string The destination, or an empty string if it is not allowed.
	 */
	public static function sanitize_after_success_url( $url, $token = '' ) {
		// A token carries its own destination, so a mutated `after_success_url` alongside it
		// is ignored rather than compared against.
		$vouched = self::parse_after_success_token( $token );

		if ( '' !== $vouched ) {
			// Returned as verified. `wp_sanitize_redirect()` is deliberately not applied to
			// this branch: it strips `'` and percent-encodes non-ASCII, so it would rewrite a
			// destination this site has already established is the publisher's own — the same
			// drift the token exists to prevent. The untrusted branch below still gets it, via
			// `wp_validate_redirect()`. Both have been through `sanitize_url()` in normalising.
			return $vouched;
		}

		$url = self::normalize_after_success_url( $url );

		if ( empty( $url ) ) {
			return '';
		}

		$validated = (string) wp_validate_redirect( $url, '' );

		if ( '' === $validated ) {
			/**
			 * Fires when a post-checkout destination is refused.
			 *
			 * The reader is sent nowhere and the modal simply closes, which looks the same
			 * as a publisher not configuring a destination at all. This is the hook to
			 * watch if you need to tell those two apart.
			 *
			 * @param string $url The refused destination.
			 */
			do_action( 'newspack_blocks_modal_checkout_after_success_url_rejected', $url );
		}

		return $validated;
	}

	/**
	 * Drop an after-success behavior the reader can't act on.
	 *
	 * A behavior with nowhere to go renders a modal that neither navigates nor closes, so
	 * the destination, the behavior and its button label all fall away together and the
	 * reader gets the ordinary "close" button instead of one labelled for a page they
	 * won't be taken to.
	 *
	 * @param array $params After-success params.
	 *
	 * @return array The params, less any the reader can't act on.
	 */
	public static function filter_after_success_params( $params ) {
		$behavior = $params['after_success_behavior'] ?? '';

		if ( '' === $behavior ) {
			return $params;
		}

		$is_unknown  = ! in_array( $behavior, self::AFTER_SUCCESS_BEHAVIORS, true );
		$has_nowhere = 'custom' === $behavior && empty( $params['after_success_url'] );

		if ( $is_unknown || $has_nowhere ) {
			unset(
				$params['after_success_behavior'],
				$params['after_success_url'],
				$params['after_success_button_label'],
				$params['after_success_token']
			);
		}

		return $params;
	}

	/**
	 * Get after success button params.
	 */
	private static function get_after_success_params() {
		$request_params = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::is_express_checkout() ) {
			$request_params = [];
			$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? \esc_url_raw( \wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( $referrer ) {
				$referrer_query = \wp_parse_url( $referrer, PHP_URL_QUERY );
				\wp_parse_str( $referrer_query, $request_params );
			}
		}
		$token = isset( $request_params['after_success_token'] ) ? sanitize_text_field( wp_unslash( $request_params['after_success_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$params = array_filter(
			[
				'after_success_behavior'     => isset( $request_params['after_success_behavior'] ) ? sanitize_text_field( wp_unslash( $request_params['after_success_behavior'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'after_success_url'          => isset( $request_params['after_success_url'] ) ? self::sanitize_after_success_url( wp_unslash( $request_params['after_success_url'] ), $token ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'after_success_button_label' => isset( $request_params['after_success_button_label'] ) ? sanitize_text_field( wp_unslash( $request_params['after_success_button_label'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'after_success_token'        => $token,
				'action_type'                => isset( $request_params['action_type'] ) ? sanitize_text_field( wp_unslash( $request_params['action_type'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			]
		);

		return self::filter_after_success_params( $params );
	}

	/**
	 * Render hidden inputs to pass some params along.
	 */
	private static function render_hidden_inputs() {
		foreach ( self::get_after_success_params() as $key => $value ) {
			?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>" />
			<?php
		}
	}

	/**
	 * Whether the current request is a Store API checkout submission that has
	 * reached its pre-payment hook, which is where a wallet's redirect URL is
	 * built.
	 *
	 * WooCommerce builds the same order-received URL for the order-received
	 * page itself, for emails and for order-pay. Limiting the marker fallback
	 * to this request keeps the modal thank-you out of those pages. Store API
	 * pay-for-order (`/checkout/<id>`) fires the same hook from the standalone
	 * order-pay page, which is not inside the modal, so its route is excluded.
	 *
	 * @return bool
	 */
	private static function is_store_api_checkout_submission() {
		if ( ! did_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
			return false;
		}
		$rest_route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		return (bool) preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', $rest_route );
	}

	/**
	 * Whether the request's referer names a page, rather than being absent or
	 * cut back to the site's origin.
	 *
	 * A Referrer-Policy that strips the modal's query (strict-origin, origin,
	 * no-referrer) leaves the origin at most. A referer that kept a path or a
	 * query, and that is_modal_checkout_origin() did not read as modal, came
	 * from a page outside the modal, such as the regular checkout page paid
	 * with a cart the modal stamped earlier. A browser set to trim referers to
	 * their path is the exception: it sends the modal's own path.
	 *
	 * @return bool
	 */
	private static function has_page_referer() {
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $referer ) {
			return false;
		}

		$path  = (string) \wp_parse_url( $referer, PHP_URL_PATH );
		$query = (string) \wp_parse_url( $referer, PHP_URL_QUERY );

		return ( '' !== $path && '/' !== $path ) || '' !== $query;
	}

	/**
	 * Return URL for modal checkout "thank you" page.
	 *
	 * Origin detection covers the referer so that express-wallet (Apple Pay /
	 * Google Pay) Store API submissions — JSON bodies with no request params —
	 * get a decorated return URL and land on the modal thank-you, where the
	 * front-end GA4 purchase event fires. A Referrer-Policy can strip that
	 * referer's query, so a Store API checkout whose referer names no page
	 * also falls back to the order's modal marker.
	 *
	 * @param string   $url The URL to redirect to.
	 * @param WC_Order $order The order related to the transaction.
	 *
	 * @return string
	 */
	public static function woocommerce_get_return_url( $url, $order ) {
		$is_modal_checkout = self::is_modal_checkout_origin() || ( self::is_store_api_checkout_submission() && self::is_modal_checkout_order( $order ) && ! self::has_page_referer() );
		if ( ! $is_modal_checkout || self::has_unsupported_payment_gateway() ) {
			return $url;
		}

		// Encoded because add_query_arg() does not encode what it is given: a
		// destination carrying its own query string would otherwise split, and
		// its second param would become a param of the thank-you URL.
		$args = array_merge(
			[
				'modal_checkout' => '1',
				'email'          => isset( $_REQUEST['billing_email'] ) ? rawurlencode( \sanitize_email( \wp_unslash( $_REQUEST['billing_email'] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			],
			array_map( 'rawurlencode', self::get_after_success_params() )
		);

		// Pass order ID for modal checkout templates.
		if ( $order && is_a( $order, 'WC_Order' ) ) {
			$args['order_id'] = $order->get_id();
			$args['key']      = $order->get_order_key();
		}

		// Pass checkout registration flag.
		if ( isset( $_REQUEST[ self::CHECKOUT_REGISTRATION_FLAG ] ) && $_REQUEST[ self::CHECKOUT_REGISTRATION_FLAG ] ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$args[ self::CHECKOUT_REGISTRATION_FLAG ] = '1';
		}
		return add_query_arg(
			$args,
			$url
		);
	}

	/**
	 * Update the text used for the Password Strength message from WooCommerce.
	 */
	public static function update_password_strength_message() {
		wp_localize_script(
			'wc-password-strength-meter',
			'pwsL10n',
			array(
				'mismatch' => __( 'Password mismatch', 'newspack-plugin' ),
				'short'    => __( 'Password strength: Very weak', 'newspack-plugin' ),
				'bad'      => __( 'Password strength: Weak', 'newspack-plugin' ),
				'good'     => __( 'Password strength: Medium', 'newspack-plugin' ),
				'strong'   => __( 'Password strength: Strong', 'newspack-plugin' ),
			)
		);
	}

	/**
	 * Use modal checkout template when rendering the checkout form.
	 *
	 * @param string $located       Template file.
	 * @param string $template_name Template name.
	 *
	 * @return string Template file.
	 */
	public static function wc_get_template( $located, $template_name ) {
		if ( ! self::is_modal_checkout() ) {
			return $located;
		}

		$custom_templates = [
			'checkout/form-coupon.php'            => 'src/modal-checkout/templates/form-coupon.php',
			'checkout/form-gift-subscription.php' => 'src/modal-checkout/templates/form-gift-subscription.php',
		];

		// If Newspack UI is present, use our templates.
		if ( self::get_class_prefix() === 'newspack-ui' ) {
			// Replace the login form with the order summary if using the modal checkout. This is
			// for the case where the reader used an existing email address.
			$custom_templates['global/form-login.php']       = 'src/modal-checkout/templates/thankyou.php';
			$custom_templates['checkout/form-checkout.php']  = 'src/modal-checkout/templates/form-checkout.php';
			$custom_templates['checkout/payment-method.php'] = 'src/modal-checkout/templates/payment-method.php';
			$custom_templates['checkout/form-change-payment-method.php'] = 'src/modal-checkout/templates/form-change-payment-method.php';
			$custom_templates['checkout/thankyou.php']       = 'src/modal-checkout/templates/thankyou.php';
		}

		// Only show the woocommerce-subscriptions-gifting fields when we want to.
		if ( 'html-add-recipient.php' === $template_name ) {
			$cart_items = \WC()->cart->get_cart();

			// If there's only one cart item, prefer our custom gift UI. Otherwise, use the default.
			if ( 1 === count( array_values( $cart_items ) ) && class_exists( 'WCS_Gifting' ) ) {
				$custom_templates['html-add-recipient.php'] = 'src/modal-checkout/templates/empty-html-add-recipient.php';
			}
		}

		foreach ( $custom_templates as $original_template => $custom_template ) {
			if ( $template_name === $original_template ) {
				$located = NEWSPACK_BLOCKS__PLUGIN_DIR . $custom_template;
			}
		}

		// This is for the initial display – the markup will be refetched on cart updates (e.g. applying a coupon).
		// Then it'd be handled by the `woocommerce_update_order_review_fragments` filter.
		if ( 'checkout/review-order.php' === $template_name && ! self::should_show_order_details() ) {
			$located = NEWSPACK_BLOCKS__PLUGIN_DIR . 'src/modal-checkout/templates/empty-order-details.php';
		}

		return $located;
	}

	/**
	 * Disable admin bar for modal checkout.
	 *
	 * @param bool $show Whether to show the admin bar.
	 *
	 * @return bool
	 */
	public static function show_admin_bar( $show ) {
		if ( ! self::is_modal_checkout() ) {
			return $show;
		}
		return false;
	}

	/**
	 * Remove the configured-off billing fields from modal checkout requests.
	 *
	 * Deliberately scoped to modal checkout: some publishers rely on standard
	 * Woo checkout flows that predate Audience Management, so those keep the
	 * stock field set. The express checkout gap this leaves (wallets submitting
	 * values for fields the buyer cannot see) is handled for modal-originated
	 * requests by scrub_store_api_checkout_address() below.
	 *
	 * @param array $fields Checkout fields.
	 *
	 * @return array
	 */
	public static function woocommerce_checkout_fields( $fields ) {
		if ( ! self::is_modal_checkout() ) {
			return $fields;
		}
		$cart = \WC()->cart;
		// Don't modify fields if there is no cart or shipping is required.
		if ( ! $cart || $cart->needs_shipping_address() ) {
			return $fields;
		}
		/**
		 * Temporarily use the same fields as the donation checkout.
		 *
		 * This should soon be replaced with a logic that allows the customization
		 * at the Checkout Button Block level.
		 */
		$billing_fields = apply_filters( 'newspack_blocks_donate_billing_fields_keys', [] );
		if ( empty( $billing_fields ) ) {
			return $fields;
		}
		$billing_keys = array_keys( $fields['billing'] );
		foreach ( $billing_keys as $key ) {
			if ( in_array( $key, $billing_fields, true ) ) {
				continue;
			}
			unset( $fields['billing'][ $key ] );
		}

		/**
		 * Add the form-row-last CSS class to billing phone field.
		 */
		if ( in_array( 'billing_phone', $billing_fields, true ) ) {
			$fields['billing']['billing_phone']['class'] = 'form-row-last';
		}

		return $fields;
	}

	/**
	 * Scrub invalid address values from Store API checkout requests when the
	 * corresponding billing fields are configured off.
	 *
	 * Express checkout wallets submit to wc/store/v1/checkout and can supply
	 * values the buyer never sees or corrects (e.g. Apple Pay sending a suburb
	 * as the state), which hard-fails Store API address validation. Values the
	 * validation would accept are left untouched, and only the billing address
	 * is scrubbed. Runs on rest_pre_dispatch because the validation happens
	 * during dispatch.
	 *
	 * The shipping address is intentionally out of scope. Carts that need a
	 * shipping address bail below, and wallets return only billing contact when
	 * shipping is not requested, so a virtual-cart request carries no shipping
	 * address to scrub.
	 *
	 * Scoped to requests originating from the modal checkout, so any Store API
	 * checkout outside the modal (e.g. the blocks checkout page or express
	 * buttons on product pages) keeps stock behavior.
	 *
	 * @param mixed            $result  Response to replace the requested version with.
	 * @param \WP_REST_Server  $server  Server instance.
	 * @param \WP_REST_Request $request Request used to generate the response.
	 *
	 * @return mixed
	 */
	public static function scrub_store_api_checkout_address( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}

		if (
			! $request instanceof \WP_REST_Request ||
			'POST' !== $request->get_method() ||
			0 !== strpos( $request->get_route(), '/wc/store/v1/checkout' )
		) {
			return $result;
		}

		if ( ! self::is_modal_checkout_referer() ) {
			return $result;
		}

		if ( ! function_exists( 'WC' ) || ! class_exists( 'WC_Validation' ) ) {
			return $result;
		}

		$billing_fields = apply_filters( 'newspack_blocks_donate_billing_fields_keys', [] );

		if ( empty( $billing_fields ) ) {
			return $result;
		}

		// Physical-goods flows are never modified. The cart is not always
		// initialized this early in Store API requests; when it is, bail for
		// carts that need a shipping address. Only the billing address is
		// scrubbed, so shipping data is never touched either way.
		if ( \WC()->cart && \WC()->cart->needs_shipping_address() ) {
			return $result;
		}

		$address = $request->get_param( 'billing_address' );

		if ( is_array( $address ) ) {
			$scrubbed = self::scrub_invalid_address_values( $address, $billing_fields );

			if ( $scrubbed !== $address ) {
				$request->set_param( 'billing_address', $scrubbed );
			}
		}

		return $result;
	}

	/**
	 * Whether the current request originates from the modal checkout, based on
	 * the referer.
	 *
	 * Express checkout submissions go to the Store API as JSON, so the usual
	 * modal_checkout request params are absent. The requests are made from the
	 * modal checkout iframe, whose URL carries modal_checkout=1, so it shows up
	 * as the (same-origin) referer.
	 *
	 * @return bool
	 */
	private static function is_modal_checkout_referer() {
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $referer ) {
			return false;
		}

		$query_string = \wp_parse_url( $referer, PHP_URL_QUERY );
		\wp_parse_str( (string) $query_string, $query_params );

		return ! empty( $query_params['modal_checkout'] );
	}

	/**
	 * Drop configured-off address values that would fail Store API validation.
	 *
	 * @param array    $address        Store API address (billing or shipping).
	 * @param string[] $billing_fields Configured billing field keys.
	 *
	 * @return array Scrubbed address.
	 */
	private static function scrub_invalid_address_values( $address, $billing_fields ) {
		$country = isset( $address['country'] ) ? $address['country'] : '';

		if (
			! in_array( 'billing_state', $billing_fields, true ) &&
			! empty( $address['state'] ) &&
			is_string( $address['state'] ) &&
			$country
		) {
			$states = \WC()->countries->get_states( $country );

			if ( is_array( $states ) && ! empty( $states ) ) {
				$code_match = array_key_exists( strtoupper( $address['state'] ), array_change_key_case( $states, CASE_UPPER ) );
				$name_match = in_array( strtolower( $address['state'] ), array_map( 'strtolower', $states ), true );

				if ( ! $code_match && ! $name_match ) {
					$address['state'] = '';
				}
			}
		}

		if (
			! in_array( 'billing_postcode', $billing_fields, true ) &&
			! empty( $address['postcode'] ) &&
			is_string( $address['postcode'] ) &&
			! \WC_Validation::is_postcode( $address['postcode'], $country )
		) {
			$address['postcode'] = '';
		}

		return $address;
	}

	/**
	 * Relax locale-required flags for configured-off billing fields.
	 *
	 * After an invalid wallet value is scrubbed (see
	 * scrub_store_api_checkout_address), the Store API order validation would
	 * still reject the checkout when the country locale marks the field as
	 * required. A field the site is configured not to collect cannot be
	 * required.
	 *
	 * Scoped to modal-originated requests so standard Woo flows keep the stock
	 * locale rules.
	 *
	 * @param array $locale Country locale field settings.
	 *
	 * @return array
	 */
	public static function relax_configured_off_locale_fields( $locale ) {
		if ( ! self::is_modal_checkout_origin() ) {
			return $locale;
		}

		$billing_fields = apply_filters( 'newspack_blocks_donate_billing_fields_keys', [] );

		if ( empty( $billing_fields ) ) {
			return $locale;
		}

		// Never relax requirements when the cart needs a shipping address:
		// physical-goods flows keep the full locale rules.
		if ( function_exists( 'WC' ) && \WC()->cart && \WC()->cart->needs_shipping_address() ) {
			return $locale;
		}

		$off = [];

		foreach ( self::STORE_API_VALIDATED_ADDRESS_FIELDS as $config_key => $address_key ) {
			if ( ! in_array( $config_key, $billing_fields, true ) ) {
				$off[] = $address_key;
			}
		}

		if ( empty( $off ) ) {
			return $locale;
		}

		foreach ( array_keys( $locale ) as $country ) {
			foreach ( $off as $address_key ) {
				$locale[ $country ][ $address_key ]['required'] = false;
			}
		}

		return $locale;
	}

	/**
	 * Turn the checkout into a gift, or back, when the reader ticks or unticks the
	 * "This is a gift" checkbox. The checkout then reloads, so gift mode renders
	 * exactly as it does for a gift from the gift plan picker.
	 */
	public static function process_gift_mode_request() {
		if ( ! defined( 'DOING_AJAX' ) || ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return;
		}

		check_ajax_referer( 'newspack_checkout_gift_mode' );

		$gift = ! empty( $_POST['gift'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by check_ajax_referer() above.
		if ( ! method_exists( '\Newspack\Gift_Subscriptions', 'set_cart_gift' ) || ! \Newspack\Gift_Subscriptions::set_cart_gift( $gift ) ) {
			wp_send_json_error();
		}
		wp_send_json_success();
	}

	/**
	 * If WooCommerce Subscriptions Gifting extension is available, render its fields.
	 * While gift subscriptions are on, its checkbox switches the checkout to gift mode,
	 * so it sits above the billing fields, ahead of the recipient fields it brings in.
	 *
	 * @param bool $before_billing Whether this is the call above the billing fields.
	 *
	 * @return string HTML for the WooCommerce Subscriptions Gifting fields.
	 */
	public static function maybe_show_wcs_gifting_fields( $before_billing = false ) {
		if ( ! self::is_modal_checkout() ) {
			return;
		}

		if ( self::is_gift_mode() || (bool) $before_billing !== self::gift_subscriptions_enabled() ) {
			return;
		}

		// Add custom Gift Subscriptions fields if needed.
		$cart_items = array_values( \WC()->cart->get_cart() );
		if (
			1 === count( $cart_items ) &&
			method_exists( 'WCSG_Cart', 'is_giftable_item' ) &&
			method_exists( 'WCSG_Cart', 'contains_gifted_renewal' ) &&
			function_exists( 'wcs_cart_contains_renewal' )
		) {
			$cart_item = reset( $cart_items );
			if ( \WCSG_Cart::is_giftable_item( $cart_item ) ) {
				$email = ( empty( $cart_item['wcsg_gift_recipients_email'] ) ) ? '' : $cart_item['wcsg_gift_recipients_email'];
				$args  = [
					'email'            => $email,
					'is_renewal'       => false,
					'is_gift_mode'     => false,
					'gift_mode_toggle' => self::gift_subscriptions_enabled(),
				];

				if ( \WCSG_Cart::contains_gifted_renewal() ) {
					$recipient_user_id = \WCSG_Cart::get_recipient_from_cart_item( \wcs_cart_contains_renewal() );
					$recipient_user    = \get_userdata( $recipient_user_id );
					if ( $recipient_user && isset( $recipient_user->email ) ) {
						$args['email']      = $recipient_user->user_email;
						$args['is_renewal'] = true;
					}
				}

				\wc_get_template( 'checkout/form-gift-subscription.php', $args );
			}
		}
	}

	/**
	 * Whether the gift subscriptions feature is on.
	 *
	 * @return bool
	 */
	private static function gift_subscriptions_enabled() {
		return class_exists( '\Newspack\Gift_Subscriptions' ) &&
			method_exists( '\Newspack\Gift_Subscriptions', 'is_enabled' ) &&
			\Newspack\Gift_Subscriptions::is_enabled();
	}

	/**
	 * Whether the cart holds a gift, from the gift plan picker, a gift Checkout Button
	 * or the "This is a gift" checkbox.
	 *
	 * @return bool
	 */
	public static function is_gift_mode() {
		return self::gift_subscriptions_enabled() &&
			method_exists( '\Newspack\Gift_Subscriptions', 'is_gift_cart' ) &&
			\WC()->cart &&
			\Newspack\Gift_Subscriptions::is_gift_cart();
	}

	/**
	 * Title of the modal while the cart holds a gift, the same however the reader
	 * started it, so the title can't disagree with the checkout under it. The same goes for
	 * a gift ordered earlier and paid for now.
	 *
	 * @return string Empty when no gift is being bought.
	 */
	public static function get_gift_mode_title(): string {
		$is_paying_gift = method_exists( '\Newspack\Gift_Subscriptions', 'is_paying_gift_order' ) && \Newspack\Gift_Subscriptions::is_paying_gift_order();
		if ( ! method_exists( '\Newspack\Gift_Subscriptions', 'get_checkout_title' ) || ( ! $is_paying_gift && ! self::is_gift_mode() ) ) {
			return '';
		}
		return (string) \Newspack\Gift_Subscriptions::get_checkout_title();
	}

	/**
	 * Head the shipping fields as the gift's delivery address in gift mode, where they're a
	 * step of their own, in place of the gifting extension's notice about them.
	 */
	public static function render_gift_delivery_heading() {
		if ( ! self::is_modal_checkout() || ! self::is_gift_mode() ) {
			return;
		}
		remove_action( 'woocommerce_before_checkout_shipping_form', 'WCSG_Checkout::maybe_display_recipient_shipping_notice', 10 );
		?>
		<div class="newspack-wcsg--delivery-heading">
			<h3><?php echo esc_html( self::get_modal_checkout_labels( 'gift_delivery_address' ) ); ?></h3>
			<p class="newspack-ui__helper-text"><?php esc_html_e( 'We’ll ship the gift here and won’t use it for anything else.', 'newspack-plugin' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the recipient fields ahead of the billing fields in gift mode.
	 */
	public static function maybe_show_gift_mode_fields() {
		if ( ! self::is_modal_checkout() || ! self::is_gift_mode() ) {
			return;
		}
		\wc_get_template(
			'checkout/form-gift-subscription.php',
			[
				'email'            => '',
				'is_renewal'       => false,
				'is_gift_mode'     => true,
				'gift_mode_toggle' => method_exists( '\Newspack\Gift_Subscriptions', 'is_checkbox_gift_cart' ) && \Newspack\Gift_Subscriptions::is_checkbox_gift_cart(),
			]
		);
	}

	/**
	 * Get the line under the order summary that explains a gift.
	 *
	 * The named line holds a `{name}` placeholder for the recipient's first
	 * name, filled in client-side. The unnamed line is shown until there's one.
	 *
	 * @param bool $named Whether to get the line that names the recipient.
	 * @return string Empty when the cart is not a gift.
	 */
	public static function get_gift_summary_note( $named = true ) {
		if ( ! self::is_gift_mode() ) {
			return '';
		}
		$cart_item = \Newspack\Gift_Subscriptions::get_cart_gift_item();
		$product   = $cart_item['data'] ?? null;
		if ( ! $product instanceof \WC_Product ) {
			return '';
		}
		$plan_product = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : $product;
		$length       = \Newspack\Gift_Subscriptions::get_product_length_label( $product );
		$plan_name    = $plan_product ? $plan_product->get_name() : $product->get_name();
		if ( ! $named ) {
			return sprintf(
				/* translators: 1: length of the gift, such as "1 month". 2: plan name. */
				__( 'One payment for %1$s of %2$s. They start it when they’re ready, and it doesn’t renew.', 'newspack-plugin' ),
				$length,
				$plan_name
			);
		}
		return sprintf(
			/* translators: 1: length of the gift, such as "1 month". 2: plan name. 3: recipient first name. */
			__( 'One payment for %1$s of %2$s. %3$s chooses when it starts, and it doesn’t renew.', 'newspack-plugin' ),
			$length,
			$plan_name,
			'{name}'
		);
	}

	/**
	 * Hide the recurring totals block for gifts, which never renew.
	 *
	 * @param bool $display Whether to display.
	 * @return bool
	 */
	public static function gift_hide_recurring_totals( $display ) {
		return self::is_modal_checkout() && self::is_gift_mode() ? false : $display;
	}

	/**
	 * Show the one-off price for a gift line item.
	 *
	 * @param string $subtotal      Subtotal HTML.
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public static function gift_cart_item_subtotal( $subtotal, $cart_item, $cart_item_key = '' ) {
		if ( ! self::is_modal_checkout() || ! self::is_gift_mode() ) {
			return $subtotal;
		}
		$gift_item = \Newspack\Gift_Subscriptions::get_cart_gift_item();
		if ( ! $gift_item || ! isset( $cart_item['line_subtotal'] ) || ( $gift_item['key'] ?? $cart_item_key ) !== $cart_item_key ) {
			return $subtotal;
		}
		$amount = (float) $cart_item['line_subtotal'];
		if ( \WC()->cart->display_prices_including_tax() ) {
			$amount += (float) ( $cart_item['line_subtotal_tax'] ?? 0 );
		}
		return \wc_price( $amount );
	}

	/**
	 * Show the plain total for a gift, without recurrence text.
	 *
	 * @param string   $html Total HTML.
	 * @param \WC_Cart $cart Cart.
	 * @return string
	 */
	public static function gift_order_total_html( $html, $cart = null ) {
		if ( ! self::is_modal_checkout() || ! self::is_gift_mode() ) {
			return $html;
		}
		$cart = $cart ? $cart : \WC()->cart;
		return '<strong>' . \wc_price( $cart->total ) . '</strong>';
	}

	/**
	 * Relabel the order total row for gifts.
	 */
	public static function gift_start_total_label() {
		if ( self::is_modal_checkout() && self::is_gift_mode() ) {
			add_filter( 'gettext', [ __CLASS__, 'gift_total_label' ], 10, 3 );
		}
	}

	/**
	 * Stop relabeling.
	 */
	public static function gift_stop_total_label() {
		remove_filter( 'gettext', [ __CLASS__, 'gift_total_label' ], 10 );
	}

	/**
	 * Filter the "Total" string.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Original text.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function gift_total_label( $translation, $text, $domain ) {
		if ( 'Total' === $text && 'woocommerce' === $domain ) {
			return __( 'Total today', 'newspack-plugin' );
		}
		return $translation;
	}

	/**
	 * If the WooCommerce Subscriptions Gifting extension is available, handle custom form inputs.
	 */
	public static function wcsg_apply_gift_subscription() {
		$cart_items = \WC()->cart->get_cart();
		if (
			1 === count( array_values( $cart_items ) ) &&
			method_exists( 'WCS_Gifting', 'email_belongs_to_current_user' ) &&
			method_exists( 'WCS_Gifting', 'update_cart_item_recipient' ) &&
			method_exists( 'WCSG_Cart', 'is_giftable_item' )
		) {
			$is_gift_mode = self::is_gift_mode();
			// While gifts are on, the checkbox switches the checkout to gift mode, so a gift outside it would renew.
			if ( ! $is_gift_mode && self::gift_subscriptions_enabled() ) {
				return;
			}
			$is_gift       = $is_gift_mode || ! empty( $_POST['newspack_wcsg_is_gift'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the checkout nonce before this hook.
			$cart_item_key = array_keys( $cart_items )[0];
			$cart_item     = array_values( $cart_items )[0];
			if ( $is_gift && ( $is_gift_mode || \WCSG_Cart::is_giftable_item( $cart_item ) ) ) {
				$recipient_email = isset( $_POST['wcsg_gift_recipients_email'] ) ? \sanitize_email( \wp_unslash( $_POST['wcsg_gift_recipients_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce checks the checkout nonce before this hook; sanitize_email() sanitizes it.
				$self_gifting    = \WCS_Gifting::email_belongs_to_current_user( $recipient_email );
				$is_valid_email  = ! $self_gifting && \is_email( $recipient_email );

				// If no errors, attach the recipient's email address to the subscription item.
				if ( $is_valid_email ) {
					\WCS_Gifting::update_cart_item_recipient( $cart_item, $cart_item_key, $recipient_email );
				} else {
					if ( $self_gifting ) {
						$notice = __( 'Enter someone else’s email address. You can’t send a gift to yourself.', 'newspack-plugin' );
					} elseif ( $is_gift_mode ) {
						$notice = '' === $recipient_email ? __( 'Enter their email address.', 'newspack-plugin' ) : __( 'Enter a valid email address for them.', 'newspack-plugin' );
					} else {
						$notice = __( 'Please enter a valid email address to receive this gift.', 'newspack-plugin' );
					}

					// Handle email validation errors.
					\wc_add_notice(
						$notice,
						'error',
						[ 'id' => 'wcsg_gift_recipients_email' ]
					);
				}
			}
		}
	}

	/**
	 * Tie the gift recipient's errors to their fields, so the checkout can show each
	 * error on its field and send the reader back to the step that holds it. The giver's
	 * gift limit has no field: its id keeps it on the recipient step, as a notice.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function tag_gift_recipient_errors( $data, $errors ) {
		$fields = [
			'newspack_gift_first_name' => 'newspack_gift_recipient_first_name',
			'newspack_gift_last_name'  => 'newspack_gift_recipient_last_name',
			'newspack_gift_send_date'  => 'newspack_gift_send_date',
			'newspack_gift_limit'      => 'newspack_gift_limit',
		];
		foreach ( $fields as $code => $field_id ) {
			if ( $errors->get_error_message( $code ) && null === $errors->get_error_data( $code ) ) {
				$errors->add_data( [ 'id' => $field_id ], $code );
			}
		}
	}

	/**
	 * Auto-apply a coupon attached to a Checkout Button block to the current
	 * cart, gated on validation.
	 *
	 * The reader never typed the code, so anything that would surface it is kept
	 * silent: an invalid, expired, restricted or usage-capped coupon is skipped
	 * with no error notice (validation runs before apply), and the "applied
	 * successfully" success notice that WC_Cart::apply_coupon() queues is
	 * cleared. A successful application is tracked in the session so the modal
	 * can hide its coupon form for that coupon (see should_hide_coupon_form());
	 * any prior marker is reset first.
	 *
	 * @param string $coupon_code Raw coupon code from the request (already
	 *                            sanitized by the caller, e.g. via filter_input()).
	 *
	 * @return void
	 */
	public static function maybe_auto_apply_coupon( $coupon_code ) {
		if ( ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return;
		}
		if ( \WC()->session ) {
			\WC()->session->set( self::AUTO_APPLIED_COUPON_SESSION_KEY, null );
		}
		// Decode entities so a literal code (e.g. one containing "&") still
		// matches. The strict empty-string check keeps a coupon code of "0" valid.
		$coupon_code = html_entity_decode( (string) $coupon_code, ENT_QUOTES );
		if ( '' === $coupon_code || ! function_exists( 'wc_coupons_enabled' ) || ! \wc_coupons_enabled() ) {
			return;
		}
		try {
			$coupon    = new \WC_Coupon( $coupon_code );
			$discounts = new \WC_Discounts( \WC()->cart );
			$applied   = true === $discounts->is_coupon_valid( $coupon ) && \WC()->cart->apply_coupon( $coupon_code );
		} catch ( \Exception $e ) {
			// A persistent object cache can hold a code-to-ID mapping that
			// outlives the coupon post, and WooCommerce's data store throws
			// when it reads the missing post. Skip the coupon rather than
			// fataling the checkout the reader is standing on — but leave a
			// trail: without it, a cache stuck in this state silently charges
			// every reader on the promo link full price.
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning(
					sprintf( 'Modal checkout: skipped auto-applying coupon "%s": %s', $coupon_code, $e->getMessage() ),
					[ 'source' => 'newspack-blocks' ]
				);
			}
			return;
		}
		if ( $applied ) {
			// apply_coupon() queues a "Coupon code applied successfully." success
			// notice; clear it so the auto-apply stays silent for the reader.
			if ( function_exists( 'wc_clear_notices' ) ) {
				\wc_clear_notices();
			}
			if ( \WC()->session ) {
				\WC()->session->set( self::AUTO_APPLIED_COUPON_SESSION_KEY, \wc_format_coupon_code( $coupon_code ) );
			}
		}
	}

	/**
	 * Whether the in-modal coupon form should be hidden.
	 *
	 * True when a coupon was auto-applied from a Checkout Button block (tracked
	 * in the session) and is still applied to the cart. The reader never entered
	 * the code, so they should not be prompted to add or stack coupons. If they
	 * remove the auto-applied coupon, the form is shown again.
	 *
	 * @return bool
	 */
	public static function should_hide_coupon_form() {
		if ( ! function_exists( 'WC' ) || ! \WC()->session || ! \WC()->cart ) {
			return false;
		}
		$auto_applied = \WC()->session->get( self::AUTO_APPLIED_COUPON_SESSION_KEY );
		return ! empty( $auto_applied ) && in_array( $auto_applied, \WC()->cart->get_applied_coupons(), true );
	}

	/**
	 * Whether to show order details table.
	 *
	 * @return bool
	 */
	public static function should_show_order_details() {
		// The transaction details table is always shown for any non-empty cart. Simple
		// single-item carts previously hid it and relied on the static price-summary card
		// above the form; that card was removed, so the real, deal-accurate order details
		// must always be visible. Guard against a missing cart (early hooks / edge AJAX).
		$cart = \WC()->cart;
		return $cart && ! $cart->is_empty();
	}

	/**
	 * Customize order review fragments on cart updates.
	 *
	 * @param array $fragments Fragments.
	 *
	 * @return array
	 */
	public static function order_review_fragments( $fragments ) {
		if ( ! self::is_modal_checkout() ) {
			return $fragments;
		}
		if ( ! self::should_show_order_details() ) {
			// Render an empty table so WC knows how to replace it on updates.
			$fragments['.woocommerce-checkout-review-order-table'] = '<table class="shop_table woocommerce-checkout-review-order-table empty"></table>';
		}
		return $fragments;
	}

	/**
	 * Render a generic button to close the modal.
	 *
	 * @param string $button_label The button label.
	 */
	private static function render_close_button( $button_label = '' ) {
		if ( ! $button_label ) {
			$button_label = __( 'Close window', 'newspack-plugin' );
		}
		?>
			<div class="button-container">
				<a
					onclick="parent.newspackCloseModalCheckout(this);"
					class="button close-button"
				>
					<?php echo esc_html( $button_label ); ?>
				</a>
			</div>
		<?php
	}

	/**
	 * Is the current request only to validate billing field inputs on the first modal screen?
	 *
	 * True only for a request whose nonce process_checkout_action() has verified and
	 * which it accepted as validation-only.
	 *
	 * @return bool True if the request is for validation only.
	 */
	private static function is_validation_only() {
		return self::$is_validation_only_request;
	}

	/**
	 * Determine if the request needs payment.
	 * If we're just validating billing fields at the first modal screen, this should always be false.
	 *
	 * @param bool $needs_payment Whether the cart needs payment.
	 *
	 * @return bool False if we're in modal checkout and validating billing fields.
	 */
	public static function cart_needs_payment( $needs_payment ) {
		if ( self::is_modal_checkout() && self::is_validation_only() ) {
			return false;
		}
		return $needs_payment;
	}

	/**
	 * Prevent reCAPTCHA from being verified for AJAX checkout (e.g. Apple Pay).
	 *
	 * @param bool   $should_verify Whether to verify the captcha.
	 * @param string $url The URL from which the verification request originated.
	 * @param string $context The context that triggered the verification request.
	 */
	public static function recaptcha_verify_captcha( $should_verify, $url, $context = 'unknown' ) {
		if ( 'checkout' !== $context ) {
			return $should_verify;
		}
		// The validation pass never creates an order on the classic checkout, which is
		// what makes skipping reCAPTCHA safe there. A REST request can carry the same
		// flag into the Store API checkout, which does create one, so it never qualifies.
		if ( self::is_validation_only() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return $should_verify;
	}

	/**
	 * Ensure that the modal_checkout param is passed if we get redirected while inside the modal.
	 * This is so that we can continue hiding site elements that we don't want to show inside the modal.
	 *
	 * @param string $location The path or URL to redirect to.
	 *
	 * @return string
	 */
	public static function pass_url_param_on_redirect( $location ) {
		if ( self::is_modal_checkout() ) {
			$params = [ 'modal_checkout' => 1 ];
			$newspack_popup_id = filter_input( INPUT_GET, 'newspack_popup_id', FILTER_SANITIZE_NUMBER_INT );
			$prompt_title = filter_input( INPUT_GET, 'prompt_title', FILTER_SANITIZE_SPECIAL_CHARS );
			$gate_post_id      = filter_input( INPUT_GET, 'gate_post_id', FILTER_SANITIZE_NUMBER_INT );
			$action_type       = filter_input( INPUT_GET, 'action_type', FILTER_SANITIZE_SPECIAL_CHARS );
			if ( $newspack_popup_id ) {
				$params['newspack_popup_id'] = $newspack_popup_id;
			}
			if ( $prompt_title ) {
				$params['prompt_title'] = $prompt_title;
			}
			if ( $gate_post_id ) {
				$params['gate_post_id'] = $gate_post_id;
			}
			// The error for an order that can't be paid depends on it.
			if ( in_array( $action_type, self::PAY_ORDER_ACTION_TYPES, true ) ) {
				$params['action_type'] = $action_type;
			}
			foreach ( self::CONTEXTUAL_PROMPT_KEYS as $key ) {
				$value = filter_input( INPUT_GET, $key, FILTER_SANITIZE_SPECIAL_CHARS );
				if ( $value ) {
					$params[ $key ] = $value;
				}
			}
			$location = \add_query_arg( $params, $location );
		}
		return $location;
	}

	/**
	 * Alternative error message to show when limiting a subscription product's purchase to only one active subscription.
	 *
	 * @return string
	 */
	public static function get_subscription_limited_message() {
		return sprintf(
			// translators: %s: Site name.
			__( "You're already a subscriber! You can only have one active subscription at a time. Thank you for supporting %s.", 'newspack-plugin' ),
			get_bloginfo( 'name' )
		);
	}

	/**
	 * Alternative error message to show when limiting a subscription product's purchase to one of any status.
	 *
	 * @return string
	 */
	public static function get_subscription_limited_message_any() {
		return __( "You're already a subscriber! You can only have one subscription at a time. If you wish to renew an expired subscription, please sign in and visit the subscriptions page on your account.", 'newspack-plugin' );
	}

	/**
	 * Filters the error message shown when a product can't be added to the cart.
	 *
	 * @param string     $message Message.
	 * @param WC_Product $product_data Product data.
	 *
	 * @return string
	 */
	public static function woocommerce_cart_product_cannot_be_purchased_message( $message, $product_data ) {
		if ( method_exists( 'WCS_Limiter', 'is_purchasable' ) ) {
			$product            = \wc_get_product( $product_data->get_id() );
			$product_limitation = wcs_get_product_limitation( $product->get_id() );

			if ( ! \WCS_Limiter::is_purchasable( false, $product ) ) {
				if ( 'active' === $product_limitation ) {
					$message = self::get_subscription_limited_message();
				} else {
					$message = self::get_subscription_limited_message_any();
				}
			}
		}

		return $message;
	}

	/**
	 * We don't want to show the Shop page link in modal checkout because the Shop page doesn't work well inside.
	 * Unfortunately Woo doesn't provide a filter for this message, so we need to detect it by string matching.
	 * May not work if the message has been translated or modified elsewhere.
	 *
	 * @param string $message The message.
	 * @return string
	 */
	public static function hide_expiry_message_shop_link( $message ) {
		if ( self::is_modal_checkout() && strpos( $message, 'Sorry, your session has expired' ) !== false ) {
			return self::get_modal_checkout_labels( 'checkout_critical_error' );
		}
		return $message;
	}

	/**
	 * Is this request using the modal checkout?
	 *
	 * Detects modal request *data* (request params, serialized post_data, or a
	 * classic express-checkout submission). For origin detection that also
	 * covers parameter-less Store API JSON submissions, see
	 * is_modal_checkout_origin().
	 */
	public static function is_modal_checkout() {
		// Until we use the modal checkout flow from My Account, we don't want to show the modal checkout thank you template for checkouts originating from My Account.
		if ( method_exists( 'Newspack\WooCommerce_My_Account', 'is_from_my_account' ) && \Newspack\WooCommerce_My_Account::is_from_my_account() ) {
			return false;
		}

		$is_modal_checkout = isset( $_REQUEST['modal_checkout'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $is_modal_checkout && isset( $_REQUEST['post_data'] ) && is_string( $_REQUEST['post_data'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$is_modal_checkout = strpos( $_REQUEST['post_data'], 'modal_checkout=1' ) !== false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		if ( self::is_express_checkout() ) {
			$is_modal_checkout = true;
		}

		return $is_modal_checkout;
	}

	/**
	 * Match the express checkout wallet buttons (Apple Pay, Google Pay) to the Newspack UI button radius.
	 *
	 * The buttons are drawn by Stripe inside its own iframes, so CSS can't reach them. The value
	 * mirrors --newspack-ui-radius-button.
	 *
	 * @param mixed $params Express checkout script params from WooCommerce Stripe Gateway or WooPayments.
	 *
	 * @return mixed Params with the button radius set on modal checkout requests.
	 */
	public static function set_express_checkout_button_radius( $params ) {
		if ( ! is_array( $params ) || ! self::is_modal_checkout() ) {
			return $params;
		}
		$params['button']           = isset( $params['button'] ) && is_array( $params['button'] ) ? $params['button'] : [];
		$params['button']['radius'] = self::get_express_checkout_button_radius();
		return $params;
	}

	/**
	 * The express checkout button radius in pixels.
	 *
	 * Follows the Theme style's button radius when it is a px or rem length (rem at a 16px root),
	 * and keeps the Neutral 8 for anything else.
	 *
	 * @return int
	 */
	public static function get_express_checkout_button_radius(): int {
		$radius = 8;
		if (
			class_exists( 'Newspack\Newspack_UI_Theme_Style' )
			&& method_exists( 'Newspack\Newspack_UI_Theme_Style', 'get_button_radius' )
			&& \Newspack\Newspack_UI_Theme_Style::is_active()
			&& 1 === preg_match( '/^(\d+(?:\.\d+)?)(px|rem)$/D', \Newspack\Newspack_UI_Theme_Style::get_button_radius(), $matches )
		) {
			$radius = (int) round( (float) $matches[1] * ( 'rem' === $matches[2] ? 16 : 1 ) );
		}
		return $radius;
	}

	/**
	 * Does this request originate from the modal checkout?
	 *
	 * Superset of is_modal_checkout(): additionally true for Store API JSON
	 * submissions (express wallets such as Apple Pay and Google Pay) whose only
	 * modal signal is the referer query, since JSON bodies carry no request
	 * params and leave $_POST empty.
	 *
	 * The referer is client-controlled, so this gates analytics and
	 * presentation decisions only — never authorization.
	 *
	 * Known edge: a wallet submission from the My Account-origin modal reads as
	 * modal-origin, because the modal strips the my_account_checkout marker
	 * from every URL it opens (src/modal-checkout/modal.js). Since #2121 that
	 * is also how My Account card checkouts behave, so wallet and card flows
	 * stay in parity; the My Account exclusion inside is_modal_checkout()
	 * continues to govern the legacy non-modal flows, whose referers never
	 * carry modal_checkout.
	 *
	 * @return bool
	 */
	public static function is_modal_checkout_origin() {
		return self::is_modal_checkout() || self::is_modal_checkout_referer();
	}

	/**
	 * Is this transaction using an express checkout method?
	 */
	public static function is_express_checkout() {
		// Get express_payment_type in a way that works for both Stripe and WooPayments.
		$express_payment_info = isset( $_POST['express_payment_type'] ) ? sanitize_text_field( wp_unslash( $_POST['express_payment_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		$is_express_checkout = ! empty( $express_payment_info ) && in_array( $express_payment_info, [ 'apple_pay', 'google_pay', 'payment_request_api', 'link' ], true );  // Validate payment request types: https://github.com/woocommerce/woocommerce-gateway-stripe/blob/develop/includes/payment-methods/class-wc-stripe-payment-request.php#L557-L586.

		if ( $is_express_checkout ) {
			$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? \esc_url_raw( \wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( $referrer ) {
				$referrer_query = \wp_parse_url( $referrer, PHP_URL_QUERY );
				\wp_parse_str( $referrer_query, $referrer_query_params );
				if ( isset( $referrer_query_params['modal_checkout'] ) && $referrer_query_params['modal_checkout'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Set the "Place order" button text.
	 *
	 * @param string $text The button text.
	 */
	public static function order_button_text( $text ) {
		if ( ! self::is_modal_checkout() ) {
			return $text;
		}
		$cart = \WC()->cart;
		if ( ! $cart || $cart->is_empty() ) {
			return $text;
		}

		if ( self::is_gift_mode() ) {
			return sprintf(
				/* translators: %s: order total. */
				__( 'Pay %s', 'newspack-plugin' ),
				html_entity_decode( \wp_strip_all_tags( \wc_price( $cart->total ) ), ENT_COMPAT )
			);
		}

		return self::get_modal_checkout_labels( 'checkout_confirm' );
	}

	/**
	 * Get the updated "Place order" button text for JS updates.
	 */
	public static function order_button_text_with_price() {
		$cart = \WC()->cart;
		$is_donation = method_exists( 'Newspack\Donations', 'is_donation_cart' ) && \Newspack\Donations::is_donation_cart();

		// If this isn't a cart, if the cart is empty, or if this is a donation product, bail.
		if ( ! $cart || $cart->is_empty() || $is_donation ) {
			return;
		}

		// Bail if this is a subscription switch.
		if ( method_exists( 'WC_Subscriptions_Switcher', 'cart_contains_switches' ) && \WC_Subscriptions_Switcher::cart_contains_switches( 'any' ) ) {
			return;
		}

		$total = \wp_strip_all_tags( \wc_price( $cart->total ) );

		if ( self::is_gift_mode() ) {
			return sprintf(
				/* translators: %s: order total. */
				__( 'Pay %s', 'newspack-plugin' ),
				'<span class="cart-price">' . html_entity_decode( $total, ENT_COMPAT ) . '</span>'
			);
		}

		return sprintf(
			/* translators: 1: Checkout button confirmation text. 2: Order total. */
			__( '%1$s: %2$s', 'newspack-plugin' ),
			self::get_modal_checkout_labels( 'checkout_confirm' ),
			'<span class="cart-price">' . html_entity_decode( $total, ENT_COMPAT ) . '</span>'
		);
	}

	/**
	 * Get the updated price for updating the "Place order" button.
	 */
	public static function get_cart_total_js() {
		$cart = \WC()->cart;
		if ( ! $cart || $cart->is_empty() ) {
			return;
		}
		$total = \wp_strip_all_tags( \wc_price( $cart->total ) );
		echo esc_html( html_entity_decode( $total, ENT_COMPAT ) );
		wp_die();
	}

	/**
	 * Render before the checkout form.
	 *
	 * This will render the order summary card.
	 */
	public static function render_before_checkout_form() {
		if ( ! self::is_modal_checkout() ) {
			return;
		}
		$cart = \WC()->cart;
		// Line-item count, not get_cart_contents_count(): that sums quantities, which
		// would hide this order-summary data carrier for any multi-seat purchase.
		if ( 1 !== count( $cart->get_cart() ) ) {
			return;
		}
		$cart_item_key = array_key_first( $cart->get_cart() );
		$cart_item = $cart->get_cart_item( $cart_item_key );
		?>
			<?php
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hooks.
			$_product = apply_filters( 'woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key );
			// Hidden data carrier only — the visible price-summary card was removed. The modal
			// dialog (modal.js) still reads this element's data-checkout for the RAS
			// checkout_completed event and post-auth checkout routing. It is intentionally not
			// gated on woocommerce_checkout_cart_item_visible (it carries data, not a visible
			// row), so the JS anchor and analytics survive a plugin hiding the cart item.
			if ( $_product && $_product->exists() && $cart_item['quantity'] > 0 ) :
				?>
				<p id="modal-checkout-product-details" <?php Checkout_Data::print_data_checkout_attr( Checkout_Data::get_checkout_data( $cart ) ); ?> hidden></p>
				<?php
			endif;
			?>
		<?php
	}

	/**
	 * Render name your price form if nyp is active and available.
	 */
	public static function render_name_your_price_form() {
		if ( ! self::is_modal_checkout() || ! function_exists( 'WC' ) || ! method_exists( '\WC_Name_Your_Price_Helpers', 'is_nyp' ) ) {
			return;
		}

		// Only show nyp form for checkout button modal checkout.
		$is_donation = method_exists( 'Newspack\Donations', 'is_donation_cart' ) && \Newspack\Donations::is_donation_cart();
		if ( $is_donation ) {
			return;
		}

		$cart = \WC()->cart;
		// Line-item count, not get_cart_contents_count(): that sums quantities, which
		// would hide this order-summary data carrier for any multi-seat purchase.
		if ( 1 !== count( $cart->get_cart() ) ) {
			return;
		}
		$class_prefix = self::get_class_prefix();
		?>
			<div class="name-your-price">
				<?php
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hooks.
				foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) :
					$_product = apply_filters( 'woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key );
					if ( ! $_product || ! $_product->exists() || $cart_item['quantity'] <= 0 || ! \WC_Name_Your_Price_Helpers::is_nyp( $_product ) || ! apply_filters( 'woocommerce_checkout_cart_item_visible', true, $cart_item, $cart_item_key ) ) {
						continue;
					}
					$currency_symbol = \get_woocommerce_currency_symbol();
					$product_id      = $_product->get_id();
					$price           = $_product->get_price();
					?>
					<form class="modal_checkout_nyp">
						<h3><?php echo esc_html( self::get_modal_checkout_labels( 'checkout_nyp_title' ) ); ?></h3>
						<input type="hidden" name="newspack_checkout_name_your_price" value="1" />
						<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>" />
						<p class="input-price" >
							<label for="price">
								<span class="currency"><?php echo esc_html( $currency_symbol ); ?></span>
								<input type="number" min="0" step=".01" name="price" placeholder="<?php echo esc_attr( $price ); ?>" onwheel="return false" />
							</label>
							<button type="submit" class="<?php echo esc_attr( "{$class_prefix}__button {$class_prefix}__button--secondary" ); ?>">
								<?php echo esc_html( self::get_modal_checkout_labels( 'checkout_nyp_apply' ) ); ?>
							</button>
						</p>
						<p class="result <?php echo esc_attr( "{$class_prefix}__helper-text" ); ?>">
							<?php echo esc_attr( self::get_modal_checkout_labels( 'checkout_nyp' ) ); ?>
						</p>
					</form>
					<?php
				endforeach;
				// phpcs:enable
				?>
			</div>
		<?php
	}

	/**
	 * Render the in-modal quantity form, when a plugin has asked for one.
	 *
	 * The modal is single-quantity by default, and stays that way unless a
	 * consumer of the field filter below returns arguments for this product.
	 * The label and bounds all come from the filter.
	 */
	public static function render_quantity_form() {
		if ( ! self::is_modal_checkout() || ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return;
		}

		// Donation carts have their own amount controls; a quantity field on top of
		// them would be a second, conflicting way to change what the reader pays.
		$is_donation = method_exists( 'Newspack\Donations', 'is_donation_cart' ) && \Newspack\Donations::is_donation_cart();
		if ( $is_donation ) {
			return;
		}

		$cart = \WC()->cart;
		// Line-item count, not get_cart_contents_count(): that sums quantities, so a
		// multi-seat purchase would fail this guard and hide its own field.
		if ( 1 !== count( $cart->get_cart() ) ) {
			return;
		}
		$cart_item_key = array_key_first( $cart->get_cart() );
		$cart_item     = $cart->get_cart_item( $cart_item_key );
		$product       = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
		// The filter's consumers are handed this product to decide on.
		if ( ! $product || ! method_exists( $product, 'get_id' ) ) {
			return;
		}
		// A cart WooCommerce Subscriptions is holding for an existing subscription
		// cannot be rebuilt at a new quantity without losing that record (see
		// update_cart_quantity()), so it gets no control that would invite one.
		if ( array_intersect_key( array_filter( $cart_item ), array_flip( self::WCS_SUBSCRIPTION_CART_ITEM_KEYS ) ) ) {
			return;
		}

		/**
		 * Lets a plugin turn on a quantity field for this purchase. Null keeps the
		 * modal single-quantity. Array keys: label, min, max (0 = none), help.
		 *
		 * @param null|array  $args      Field arguments or null.
		 * @param \WC_Product $product   The product in the cart.
		 * @param array       $cart_item The cart item.
		 */
		$args = apply_filters( 'newspack_blocks_modal_checkout_quantity_field', null, $product, $cart_item );
		if ( empty( $args ) ) {
			return;
		}
		$args = wp_parse_args(
			$args,
			[
				'label' => '',
				'min'   => 1,
				'max'   => 0,
				'help'  => '',
			]
		);

		$class_prefix = self::get_class_prefix();
		$quantity     = max( 1, (int) $cart_item['quantity'] );
		?>
		<form class="modal_checkout_quantity">
			<?php // A single line item per modal, so one fixed input id cannot collide. ?>
			<h3><label for="modal_checkout_quantity"><?php echo esc_html( $args['label'] ); ?></label></h3>
			<input type="hidden" name="product_id" value="<?php echo esc_attr( $product->get_id() ); ?>" />
			<p class="input-quantity">
				<input type="number" id="modal_checkout_quantity" name="quantity" step="1" min="<?php echo esc_attr( $args['min'] ); ?>" <?php echo $args['max'] > 0 ? 'max="' . esc_attr( $args['max'] ) . '"' : ''; ?> value="<?php echo esc_attr( $quantity ); ?>" onwheel="return false" />
				<button type="submit" class="<?php echo esc_attr( "{$class_prefix}__button {$class_prefix}__button--secondary" ); ?>"><?php esc_html_e( 'Update', 'newspack-plugin' ); ?></button>
			</p>
			<p class="result <?php echo esc_attr( "{$class_prefix}__helper-text" ); ?>"><?php echo esc_html( $args['help'] ); ?></p>
		</form>
		<?php
	}

	/**
	 * Render before customer details.
	 *
	 * This will render the hidden inputs necessary for the modal checkout.
	 */
	public static function render_before_customer_details() {
		if ( ! self::is_modal_checkout() ) {
			return;
		}
		?>
		<input type="hidden" name="modal_checkout" value="1" />
		<?php self::render_hidden_inputs(); ?>
		<?php
	}

	/**
	 * Maybe disable order notes in the modal checkout.
	 *
	 * @param bool $enable Whether to enable the order notes field.
	 *
	 * @return bool
	 */
	public static function enable_order_notes_field( $enable ) {
		if ( self::is_modal_checkout() ) {
			$cart = \WC()->cart;
			$billing_fields = apply_filters( 'newspack_blocks_donate_billing_fields_keys', [], $cart );
			return in_array( 'order_comments', $billing_fields, true );
		}
		return $enable;
	}

	/**
	 * Use the store base as the default customer location in modal checkout
	 * when the configured billing fields leave the country out, unless the
	 * NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS constant is set.
	 *
	 * WooCommerce refuses a checkout that has no billing country, and falls
	 * back to the session customer's country when the form posts none. With
	 * "No location by default" that customer has no country either, and the
	 * reader has no field to enter one in.
	 *
	 * The session customer is set up before the cart loads, so this cannot
	 * tell a cart that needs shipping apart. Such a cart keeps the country
	 * field, which then opens with the store base selected.
	 *
	 * See Default Customer Location in: https://woo.com/document/configuring-woocommerce-settings/#general-options
	 *
	 * @param string $option_value The value of the default customer address option.
	 *
	 * @return string Option value.
	 */
	public static function ensure_base_default_customer_address( $option_value ) {
		// If the option is set, we're good.
		if ( ! empty( $option_value ) ) {
			return $option_value;
		}

		// Only in modal checkout.
		if ( ! self::is_modal_checkout() ) {
			return $option_value;
		}

		/**
		 * Prevents forcing the WooCommerce base location as the default customer
		 * address in modal checkout. Also keeps the base out of a submitted
		 * checkout whose stored country is missing or unrecognized. WooCommerce
		 * then refuses the checkout when the stored value is neither a country code
		 * nor a country name it lists, and the form has no field to fix it. Use to
		 * keep WooCommerce's "No location by default" setting in modal checkout.
		 *
		 * @constant NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS
		 * @type     bool
		 * @default  Base address forced in modal checkout
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS', true );
		 */
		if ( defined( 'NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS' ) && NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS ) {
			return $option_value;
		}

		// An empty configuration keeps every WooCommerce billing field, country included.
		$billing_fields = apply_filters( 'newspack_blocks_donate_billing_fields_keys', [] );
		if ( ! empty( $billing_fields ) && ! in_array( 'billing_country', $billing_fields, true ) ) {
			return 'base';
		}

		return $option_value;
	}

	/**
	 * Give the session customer a country WooCommerce accepts when a modal
	 * checkout is submitted from a form that has no country field.
	 *
	 * Since WooCommerce 11.3.1, a checkout that posts no country is refused
	 * when the customer's stored country is missing or isn't a country code.
	 * Without the field, the reader can't fix it. Any code can remove the
	 * field, so this looks at what was posted rather than at the configured
	 * billing fields.
	 *
	 * Imported reader data can store a code in the wrong case, or a country's
	 * name instead of its code, so either becomes the code. A name matches
	 * only as WooCommerce lists it, in the site's language. Anything else
	 * takes the store base, unless the
	 * NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS constant is set, or
	 * the store doesn't sell to its own base country and WooCommerce would
	 * refuse that too.
	 *
	 * A country WooCommerce knows but the store doesn't sell to is kept, and
	 * WooCommerce refuses the order. The store base in its place would let the
	 * reader buy from a country the store has ruled out.
	 *
	 * Only the session customer changes, never the reader's account.
	 *
	 * @param array $data Posted checkout data.
	 *
	 * @return array Posted checkout data, unchanged.
	 */
	public static function ensure_customer_billing_country( $data ) {
		if ( isset( $data['billing_country'] ) || ! self::is_modal_checkout() ) {
			return $data;
		}
		$customer = \WC()->customer;
		if ( ! $customer ) {
			return $data;
		}
		$countries      = (array) \WC()->countries->get_countries();
		$stored_country = (string) $customer->get_billing_country();
		$country_code   = strtoupper( trim( $stored_country ) );
		if ( ! isset( $countries[ $country_code ] ) ) {
			$country_code = self::get_country_code_from_name( $stored_country, $countries );
		}
		if ( $country_code ) {
			if ( $country_code !== $stored_country ) {
				$customer->set_billing_country( $country_code );
			}
			return $data;
		}
		if ( defined( 'NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS' ) && NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS ) {
			return $data;
		}
		$base_country = \WC()->countries->get_base_country();
		if ( array_key_exists( $base_country, (array) \WC()->countries->get_allowed_countries() ) ) {
			$customer->set_billing_country( $base_country );
			$customer->set_billing_state( \WC()->countries->get_base_state() );
		}
		return $data;
	}

	/**
	 * The code of the country WooCommerce gives this name. Case and surrounding
	 * spaces don't count, nor does the code WooCommerce adds after some names,
	 * as in "United States (US)".
	 *
	 * @param string $name      A country name.
	 * @param array  $countries Country names keyed by code, as WooCommerce lists them.
	 *
	 * @return string The country code, or an empty string when no country has this name.
	 */
	private static function get_country_code_from_name( string $name, array $countries ): string {
		// strtolower() leaves accented capitals alone.
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $name ) ) : strtolower( trim( $name ) );
		if ( '' === $name ) {
			return '';
		}
		foreach ( $countries as $code => $country_name ) {
			$country_name = html_entity_decode( (string) $country_name, ENT_QUOTES, 'UTF-8' );
			$country_name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $country_name ) : strtolower( $country_name );
			if ( $name === $country_name || $name === preg_replace( '/\s*\([a-z]{2}\)$/', '', $country_name ) ) {
				return (string) $code;
			}
		}
		return '';
	}

	/**
	 * Get user from email.
	 *
	 * @return false|int User ID if found by email address, false otherwise.
	 */
	public static function get_user_id_from_email() {
		$billing_email = '';
		if ( isset( $_POST['billing_email'] ) && is_string( $_POST['billing_email'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$billing_email = sanitize_email( wp_unslash( $_POST['billing_email'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		if ( ! $billing_email ) {
			$post_data = '';
			if ( isset( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$post_data = wp_unslash( $_POST['post_data'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed and sanitized below.
			}

			// WooCommerce order-review requests send checkout fields serialized in post_data.
			if ( $post_data ) {
				wp_parse_str( $post_data, $parsed_post_data );
				if ( isset( $parsed_post_data['billing_email'] ) && is_string( $parsed_post_data['billing_email'] ) ) {
					$billing_email = sanitize_email( $parsed_post_data['billing_email'] );
				}
			}
		}
		if ( $billing_email ) {
			$customer = \get_user_by( 'email', $billing_email );
			if ( $customer ) {
				return $customer->ID;
			}
		}
		return false;
	}

	/**
	 * If a reader tries to make a purchase with an email address that
	 * has been previously registered, automatically associate the transaction
	 * with the user.
	 *
	 * @param int $customer_id Current customer ID.
	 *
	 * @return int Modified $customer_id
	 */
	public static function associate_existing_user( $customer_id ) {
		if ( ! self::is_modal_checkout() ) {
			return $customer_id;
		}
		$id_from_email = self::get_user_id_from_email();
		if ( $id_from_email ) {
			return $id_from_email;
		}
		return $customer_id;
	}

	/**
	 * Don't force account registration/login on Woo purchases for existing users.
	 *
	 * @param array $data Array of Woo checkout data.
	 *
	 * @return array Modified $data.
	 */
	public static function skip_account_creation( $data ) {
		$should_skip_account_creation = false;

		// Always skip account creation during validation-only requests.
		if ( self::is_validation_only() ) {
			$should_skip_account_creation = true;
		} elseif ( self::is_modal_checkout() && ! empty( $data['billing_email'] ) ) {
			$customer = \get_user_by( 'email', $data['billing_email'] );
			if ( $customer ) {
				$should_skip_account_creation = true;
			}
		}

		if ( $should_skip_account_creation ) {
			$data['createaccount'] = 0;
			\add_filter( 'woocommerce_checkout_registration_required', '__return_false', 9999 );
		}

		return $data;
	}

	/**
	 * The value for the custom WooCommerce Subscriptions Gifting Extension checkbox label.
	 *
	 * @return string Gift checkbox label.
	 */
	public static function subscriptions_gifting_label() {
		$is_donation = method_exists( 'Newspack\Donations', 'is_donation_cart' ) && \Newspack\Donations::is_donation_cart();
		$label       = $is_donation ? self::get_modal_checkout_labels( 'donation_gift_details' ) : self::get_modal_checkout_labels( 'purchase_gift_details' );
		return \apply_filters( 'wcsg_enable_gifting_checkbox_label', $label ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hooks.
	}

	/**
	 * Wrap required checkbox text in a span so it works nicely with the Newspack UI grid layout.
	 *
	 * @param string $field The field HTML.
	 * @param string $key The field key.
	 * @param array  $args The field arguments.
	 * @param string $value The field value.
	 * @return string Modified field HTML.
	 */
	public static function wrap_required_checkbox_text( $field, $key, $args, $value ) {
		if ( ! self::is_modal_checkout() ) {
			return $field;
		}

		if ( ! empty( $args['required'] ) && $args['type'] === 'checkbox' ) {
			// Wrap the label's text and required asterisk in a span.
			$field = preg_replace(
				'/(<label[^>]*>.*?<input[^>]*>)(.*?)(<\/label>)/s',
				'$1<span>$2</span>$3',
				$field
			);
		}
		return $field;
	}

	/**
	 * Filter a value to true dependent on the page not being modal checkout.
	 *
	 * @param bool $value The value.
	 */
	public static function is_modal_checkout_filter( $value ) {
		if ( self::is_modal_checkout() ) {
			return true;
		}
		return $value;
	}

	/**
	 * Filter a value to false dependent on the page not being modal checkout.
	 *
	 * @param bool $value The value.
	 */
	public static function is_not_modal_checkout_filter( $value ) {
		if ( self::is_modal_checkout() ) {
			return false;
		}
		return $value;
	}

	/**
	 * Deactivate all Jetpack modules on the modal checkout.
	 *
	 * @param bool $modules JP modules.
	 */
	public static function jetpack_active_modules( $modules ) {
		if ( self::is_modal_checkout() ) {
			return [];
		}
		return $modules;
	}

	/**
	 * Get the relevant class prefix (newspack-blocks or newspack-ui) depending on whether Newpack plugin is active.
	 */
	private static function get_class_prefix() {
		return class_exists( '\Newspack\Newspack_UI' ) ? 'newspack-ui' : 'newspack-blocks';
	}

	/**
	 * Add newspack ui classes to the "Place order" button html.
	 *
	 * @param string $html The button html.
	 *
	 * @return string The modified button html.
	 */
	public static function order_button_html( $html ) {
		if ( ! self::is_modal_checkout() ) {
			return $html;
		}

		$class_prefix      = self::get_class_prefix();
		$newspack_ui_html = preg_replace( '/class=".*?"/', "class='{$class_prefix}__button {$class_prefix}__button--primary {$class_prefix}__button--wide'", $html );

		return $newspack_ui_html;
	}

	/**
	 * Get modal checkout flow labels.
	 *
	 * @param string|null $key Key of the label to return (optional).
	 *
	 * @return string[]|string The label string or an array of labels keyed by string.
	 */
	public static function get_modal_checkout_labels( $key = null ) {
		if ( empty( self::$modal_checkout_labels ) ) {
			$default_labels = [
				'billing_details'            => __( 'Billing details', 'newspack-plugin' ),
				'shipping_details'           => __( 'Shipping details', 'newspack-plugin' ),
				'gift_recipient'             => __( 'Gift recipient', 'newspack-plugin' ),
				/* translators: %s: gift recipient name. */
				'gift_for'                   => __( 'Gift for %s', 'newspack-plugin' ),
				'gift_first_name_required'   => __( 'Enter their first name.', 'newspack-plugin' ),
				'gift_last_name_required'    => __( 'Enter their last name.', 'newspack-plugin' ),
				'gift_email_required'        => __( 'Enter their email address.', 'newspack-plugin' ),
				'gift_email_invalid'         => __( 'Enter a valid email address for them.', 'newspack-plugin' ),
				'gift_send_date_required'    => __( 'Choose a date to send it.', 'newspack-plugin' ),
				'gift_delivery_address'      => __( 'Delivery address', 'newspack-plugin' ),
				'checkout_modal_title'       => __( 'Complete your transaction', 'newspack-plugin' ),
				'variation_modal_title'      => __( 'Complete your transaction', 'newspack-plugin' ),
				'auth_modal_title'           => __( 'Complete your transaction', 'newspack-plugin' ),
				'signin_modal_title'         => _x(
					'Sign in or create an account to continue',
					'Title of the email step shown when a logged-out reader starts checkout. The same step signs in existing readers and registers new ones.',
					'newspack-plugin'
				),
				'register_modal_title'       => _x(
					'Register to complete transaction',
					'Login modal title when unregistered user attempts to checkout',
					'newspack-plugin'
				),
				'after_success'              => __( 'Continue browsing', 'newspack-plugin' ),
				'donation_gift_details'      => __( 'This donation is a gift', 'newspack-plugin' ),
				'purchase_gift_details'      => get_option(
					'woocommerce_subscriptions_gifting_gifting_checkbox_text',
					method_exists( 'Newspack\WooCommerce_Subscriptions_Gifting', 'default_gifting_checkbox_text' ) ?
						\Newspack\WooCommerce_Subscriptions_Gifting::default_gifting_checkbox_text() :
						__( 'This purchase is a gift', 'newspack-plugin' )
				),
				'checkout_confirm'           => __( 'Complete transaction', 'newspack-plugin' ),
				'checkout_confirm_variation' => __( 'Purchase', 'newspack-plugin' ),
				'checkout_edit_billing'      => __( 'Edit billing information', 'newspack-plugin' ),
				'checkout_edit_gift'         => __( 'Edit gift details', 'newspack-plugin' ),
				'checkout_success'           => __( 'Transaction successful', 'newspack-plugin' ),
				'checkout_nyp'               => __( "Your contribution directly funds our work. If you're moved to do so, you can opt to pay more than the standard rate.", 'newspack-plugin' ),
				'checkout_nyp_thankyou'      => __( "Thank you for your generosity! We couldn't do this without you!", 'newspack-plugin' ),
				'checkout_nyp_title'         => __( 'Increase your support', 'newspack-plugin' ),
				'checkout_nyp_apply'         => __( 'Apply', 'newspack-plugin' ),
				'checkout_critical_error'    => __( 'We ran into a problem processing this request. Please try again.', 'newspack-plugin' ),
			];

			/**
			* Filters the global labels for modal checkout flow.
			*
			* @param mixed[] $labels Labels keyed by name.
			*/
			$filtered_labels = apply_filters( 'newspack_blocks_modal_checkout_labels', $default_labels );

			// Merge the default and filtered labels to ensure there are no missing labels.
			self::$modal_checkout_labels = array_merge( $default_labels, $filtered_labels );
		}

		if ( ! $key ) {
			return self::$modal_checkout_labels;
		}

		return self::$modal_checkout_labels[ $key ] ?? '';
	}

	/**
	 * Set the checkout registration flag to WC session.
	 */
	public static function set_checkout_registration_flag() {
		\WC()->session->set( self::CHECKOUT_REGISTRATION_FLAG, true );
	}

	/**
	 * Reset the checkout registration flag from WC session.
	 */
	public static function reset_checkout_registration_flag() {
		if ( self::is_checkout_registration() ) {
			\WC()->session->set( self::CHECKOUT_REGISTRATION_FLAG, null );
		}
	}

	/**
	 * Conditionally reset the checkout registration flag from WC session if user exists.
	 *
	 * @param array    $data  Checkout data.
	 * @param WP_Error $error Checkout errors.
	 */
	public static function maybe_reset_checkout_registration_flag( $data, $error ) {
		if ( ! self::is_checkout_registration() || ! isset( $data['billing_email'] ) ) {
			return;
		}

		if ( get_user_by( 'email', $data['billing_email'] ) ) {
			self::reset_checkout_registration_flag();
		}
	}

	/**
	 * Whether the WC session is for checkout registration.
	 */
	public static function is_checkout_registration() {
		return \WC()->session->get( self::CHECKOUT_REGISTRATION_FLAG, false );
	}

	/**
	 * Conditionally adds the checkout registration order meta flag.
	 *
	 * @param WC_Order $order    The order object.
	 *
	 * @return void.
	 */
	public static function maybe_add_checkout_registration_order_meta( $order ) {
		if ( ! self::is_modal_checkout() ) {
			return;
		}

		if ( self::is_checkout_registration() ) {
			$order->add_meta_data( self::CHECKOUT_REGISTRATION_ORDER_META_KEY, true, true );
		}
	}

	/**
	 * Trigger the subscriptions-limiting logic, using the user gleaned from the email address.
	 *
	 * @param bool           $is_limited_for_user If the subscription should be limited.
	 * @param int|WC_Product $product A WC_Product object or the ID of a product.
	 * @param int            $user_id The user ID.
	 */
	public static function subscriptions_product_limited_for_user( $is_limited_for_user, $product, $user_id ) {
		if ( $user_id !== 0 ) {
			return $is_limited_for_user;
		}
		// Standard and modal checkout refreshes can both carry guest emails in serialized post_data.
		$id_from_email = self::get_user_id_from_email();
		if ( $id_from_email ) {
			$is_limited_for_user = wcs_is_product_limited_for_user( $product, $id_from_email );
			$product_limitation  = wcs_get_product_limitation( $product->get_id() );
			$callback = 'active' === $product_limitation ? 'get_subscription_limited_message' : 'get_subscription_limited_message_any';
			if ( $is_limited_for_user ) {
				add_filter( 'woocommerce_cart_item_removed_message', [ __CLASS__, $callback ], 10, 2 );
			}
		}
		return $is_limited_for_user;
	}

	/**
	 * Whether modal checkout requires registration.
	 *
	 * @return bool
	 */
	public static function is_registration_required() {
		if ( ! class_exists( '\Newspack\Reader_Activation' ) ) {
			return false;
		}

		return \Newspack\Reader_Activation::is_woocommerce_registration_required();
	}

	/**
	 * Filters the WooCommerce registration privacy policy text.
	 *
	 * @param string $text Privacy policy text.
	 * @param string $type Privacy policy text type.
	 *
	 * @return string Privacy policy text.
	 */
	public static function woocommerce_get_privacy_policy_text( $text, $type ) {
		if ( ! self::is_modal_checkout() || ! class_exists( '\Newspack\Reader_Activation' ) ) {
			return $text;
		}

		return \Newspack\Reader_Activation::get_checkout_privacy_policy_text();
	}

	/**
	 * Get post checkout success message text.
	 *
	 * @return string Post checkout success message text.
	 */
	public static function get_post_checkout_success_text() {
		$text = sprintf(
			// Translators: %s is the site name.
			__( 'Thank you for supporting %s. Your transaction was completed successfully.', 'newspack-plugin' ),
			get_option( 'blogname' )
		);

		if ( class_exists( '\Newspack\Reader_Activation' ) && \Newspack\Reader_Activation::is_enabled() ) {
			if ( ! self::is_registration_required() && self::is_checkout_registration() ) {
				$text = \Newspack\Reader_Activation::get_post_checkout_registration_success_text();
			} else {
				$text = \Newspack\Reader_Activation::get_post_checkout_success_text();
			}
		}

		/**
		 * Filters the post checkout success message text.
		 *
		 * @param string $text The post checkout success message text.
		 */
		return apply_filters( 'newspack_modal_checkout_success_text', $text );
	}
}
Modal_Checkout::init();
