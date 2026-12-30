<?php
/**
 * WooCommerce Subscriptions Confirmation class for FTC compliance.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Main class.
 */
class Subscriptions_Confirmation {
	/**
	 * Checkout block field ID of the subscription confirmation.
	 */
	const CONFIRMATION_FIELD = 'newspack/subscription-confirmation';

	/**
	 * Checkout block field ID of the Terms & Conditions confirmation.
	 */
	const TERMS_FIELD = 'newspack/subscription-terms';

	/**
	 * Store API cart extension that tells the Checkout block whether to ask for consent.
	 */
	const CART_EXTENSION = 'newspack-consent';

	/**
	 * Whether the current request places an order without the checkout form.
	 *
	 * @var bool
	 */
	private static $is_order_without_form = false;

	/**
	 * Initialize hooks and filters.
	 */
	public static function init() {
		if ( ! class_exists( '\Newspack\WooCommerce_Subscriptions' ) || ! WooCommerce_Subscriptions::is_active() ) {
			return;
		}
		add_action( 'woocommerce_review_order_before_submit', [ __CLASS__, 'add_subscription_confirmation_checkboxes' ] );
		add_action( 'woocommerce_checkout_process', [ __CLASS__, 'validate_subscription_confirmation_checkboxes' ] );

		if ( did_action( 'woocommerce_init' ) ) {
			self::register_checkout_fields();
		} else {
			add_action( 'woocommerce_init', [ __CLASS__, 'register_checkout_fields' ] );
		}
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_cart_extension();
		} else {
			add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'register_cart_extension' ] );
		}
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'start_checkout_request' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ __CLASS__, 'end_checkout_request' ], 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'remove_unconfirmed_consent' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_draft', [ __CLASS__, 'forget_customer_consent' ] );
		add_filter( 'woocommerce_hydration_request_after_callbacks', [ __CLASS__, 'uncheck_fields_on_load' ], 10, 3 );
		add_filter( 'render_block_data', [ __CLASS__, 'add_terms_link' ] );
	}

	/**
	 * Check if the cart contains any subscription products.
	 *
	 * @return boolean Returns whether or not the cart contains a subscription product.
	 */
	private static function has_subscription_in_cart() {
		if ( ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( \WC_Subscriptions_Product::is_subscription( $cart_item['data'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Register the checkboxes as fields of the Checkout block.
	 */
	public static function register_checkout_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		if ( Reader_Activation::is_subscription_confirmation_enabled() ) {
			self::register_checkout_field(
				self::CONFIRMATION_FIELD,
				self::get_plain_label(
					Reader_Activation::get_subscription_confirmation_text(),
					__( 'I understand this is a recurring subscription and that I can cancel anytime through the My Account Page.', 'newspack-plugin' )
				),
				__( 'You must agree to the subscription terms before proceeding.', 'newspack-plugin' )
			);
		}

		if ( Reader_Activation::is_terms_confirmation_enabled() ) {
			self::register_checkout_field(
				self::TERMS_FIELD,
				self::get_plain_label(
					Reader_Activation::get_terms_confirmation_text(),
					__( 'I have read and accept the {{Terms & Conditions}}.', 'newspack-plugin' )
				),
				__( 'You must agree to the Terms & Conditions before proceeding.', 'newspack-plugin' )
			);
		}
	}

	/**
	 * Get a checkbox label without markup, which the Checkout block escapes, or link
	 * markers. WooCommerce refuses a field without a label, so an empty one falls back
	 * to the default.
	 *
	 * @param string $text         Saved text.
	 * @param string $default_text Default text.
	 *
	 * @return string
	 */
	private static function get_plain_label( $text, string $default_text ): string {
		foreach ( [ (string) $text, $default_text ] as $candidate ) {
			$label = trim( wp_strip_all_tags( str_replace( [ '{{', '}}' ], '', $candidate ) ) );
			if ( '' !== $label ) {
				return $label;
			}
		}
		return '';
	}

	/**
	 * Register a checkbox that is required when the cart needs consent, and hidden otherwise.
	 *
	 * @param string $id            Field ID.
	 * @param string $label         Label, without markup.
	 * @param string $error_message Message shown when the box is not checked.
	 */
	private static function register_checkout_field( string $id, string $label, string $error_message ): void {
		\woocommerce_register_additional_checkout_field(
			[
				'id'                         => $id,
				'label'                      => $label,
				'location'                   => 'order',
				'type'                       => 'checkbox',
				'required'                   => self::get_consent_rule( true ),
				'hidden'                     => self::get_consent_rule( false ),
				'show_in_order_confirmation' => false,
				'error_message'              => $error_message,
			]
		);
	}

	/**
	 * Get the JSON schema that matches a cart by whether it needs consent.
	 *
	 * @param bool $is_required Whether the cart needs consent.
	 *
	 * @return array
	 */
	private static function get_consent_rule( bool $is_required ): array {
		$rule = [ 'const' => $is_required ];
		foreach ( [ 'required', self::CART_EXTENSION, 'extensions' ] as $property ) {
			$rule = [
				'type'       => 'object',
				'properties' => [ $property => $rule ],
			];
		}
		return [ 'cart' => $rule ];
	}

	/**
	 * Add to the Store API cart whether it needs consent.
	 */
	public static function register_cart_extension(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		if ( ! Reader_Activation::is_subscription_confirmation_enabled() && ! Reader_Activation::is_terms_confirmation_enabled() ) {
			return;
		}
		\woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => 'cart', // CartSchema::IDENTIFIER.
				'namespace'       => self::CART_EXTENSION,
				'schema_callback' => function () {
					return [
						'required' => [
							'description' => __( 'Whether the cart needs consent to a subscription.', 'newspack-plugin' ),
							'type'        => 'boolean',
							'context'     => [ 'view', 'edit' ],
							'readonly'    => true,
						],
					];
				},
				'data_callback'   => function () {
					return [ 'required' => ! self::$is_order_without_form && self::has_subscription_in_cart() ];
				},
			]
		);
	}

	/**
	 * Whether a request places a Store API order.
	 *
	 * @param mixed $request Request.
	 *
	 * @return bool
	 */
	private static function is_checkout_request( $request ): bool {
		return $request instanceof \WP_REST_Request &&
			'POST' === $request->get_method() &&
			1 === preg_match( '#^/wc/store(/v\d+)?/checkout/?$#i', $request->get_route() );
	}

	/**
	 * Ask for consent only when an order is placed with the Checkout block's form.
	 *
	 * Orders not placed with the checkout form are not asked for consent. These are the
	 * orders from express buttons, on any page, and from anything else that calls the
	 * Store API directly. WooCommerce would refuse them after the buyer approved the
	 * payment. A gateway can still ask: on the checkout page, PayPal Payments with Pay
	 * Now on sends its buyers back to the form while a box is unchecked.
	 *
	 * The form is recognized by the total it sends for WooCommerce to compare. Since
	 * WooCommerce 11.1.0 the block's client always sends one, zero included, and leaves
	 * it out while an express payment method is active. Before 11.1.0 nothing tells the
	 * two apart, so only the form itself asks. The total is set by the client and can be
	 * left out on purpose, so this must never decide who may place an order.
	 *
	 * @param mixed                 $response Response to send instead of handling the request.
	 * @param mixed                 $handler  Route handler.
	 * @param \WP_REST_Request|null $request  Request.
	 *
	 * @return mixed
	 */
	public static function start_checkout_request( $response, $handler, $request ) {
		if ( self::is_checkout_request( $request ) ) {
			self::$is_order_without_form = null === $request['expected_total'];
		}
		return $response;
	}

	/**
	 * Restore the requirement once an order is handled. An error can carry the cart, and
	 * the Checkout block would hide its boxes if that cart needed no consent.
	 *
	 * @param mixed                 $response Response.
	 * @param mixed                 $handler  Route handler.
	 * @param \WP_REST_Request|null $request  Request.
	 *
	 * @return mixed
	 */
	public static function end_checkout_request( $response, $handler, $request ) {
		if ( ! self::$is_order_without_form || ! self::is_checkout_request( $request ) ) {
			return $response;
		}
		self::$is_order_without_form = false;

		if ( $response instanceof \WP_REST_Response ) {
			$data = $response->get_data();
			if ( isset( $data['data']['cart']['extensions'] ) ) {
				$extensions = (array) $data['data']['cart']['extensions'];
				if ( isset( $extensions[ self::CART_EXTENSION ] ) ) {
					$extensions[ self::CART_EXTENSION ]  = (object) [ 'required' => self::has_subscription_in_cart() ];
					$data['data']['cart']['extensions'] = (object) $extensions;
					$response->set_data( $data );
				}
			}
		}
		return $response;
	}

	/**
	 * Keep consent on an order only where this request gave it.
	 *
	 * WooCommerce saves a checked box to the customer and copies it to their later
	 * orders, whichever way those are placed and whatever they contain. WooCommerce saves
	 * the order after this action.
	 *
	 * A request that pays for an existing order leaves it alone, because consent was
	 * given when that order was placed.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Checkout request.
	 */
	public static function remove_unconfirmed_consent( $order, $request ): void {
		if ( 1 === preg_match( '#/checkout/\d+/?$#i', $request->get_route() ) ) {
			return;
		}
		$fields           = (array) $request['additional_fields'];
		$has_subscription = self::has_subscription_in_cart();
		foreach ( [ self::CONFIRMATION_FIELD, self::TERMS_FIELD ] as $field ) {
			if ( ! $has_subscription || empty( $fields[ $field ] ) ) {
				$order->delete_meta_data( '_wc_other/' . $field );
			}
		}
	}

	/**
	 * Remove consent from the customer as soon as WooCommerce saves it there.
	 *
	 * Reloading the checkout after a failed payment copies the customer's values to the
	 * unpaid order, which can then be paid without the Checkout block. The form keeps its
	 * own state and sends it with the order.
	 */
	public static function forget_customer_consent(): void {
		$customer = WC()->customer;
		if ( ! $customer ) {
			return;
		}
		$customer->delete_meta_data( '_wc_other/' . self::CONFIRMATION_FIELD );
		$customer->delete_meta_data( '_wc_other/' . self::TERMS_FIELD );
		$customer->save();
	}

	/**
	 * Open the Checkout block with its boxes unchecked.
	 *
	 * WooCommerce saves a checked box to the customer while they fill in the form, and
	 * would check it for them on their next visit, whatever is in the cart by then.
	 *
	 * @param mixed                 $response Store API response printed with the page.
	 * @param mixed                 $handler  Route handler.
	 * @param \WP_REST_Request|null $request  Store API request.
	 *
	 * @return mixed
	 */
	public static function uncheck_fields_on_load( $response, $handler, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request || '/wc/store/v1/checkout' !== $request->get_route() ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['additional_fields'] ) ) {
			$fields = (array) $data['additional_fields'];
			unset( $fields[ self::CONFIRMATION_FIELD ], $fields[ self::TERMS_FIELD ] );
			$data['additional_fields'] = (object) $fields;
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Make sure the subscription confirmation or Terms & Conditions checkboxes are checked before checkout can be completed.
	 */
	public static function validate_subscription_confirmation_checkboxes() {
		// Skip validation if we don't have a subscription in the cart, or if we're on the first screen of the modal checkout.
		if ( ! self::has_subscription_in_cart() || ( isset( $_POST['is_validation_only'] ) && '1' === $_POST['is_validation_only'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		if ( Reader_Activation::is_subscription_confirmation_enabled() ) {
			if ( ! isset( $_POST['newspack_subscription_confirmation'] ) || '1' !== $_POST['newspack_subscription_confirmation'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				wc_add_notice( esc_html__( 'You must agree to the subscription terms before proceeding.', 'newspack-plugin' ), 'error' );
			}
		}

		if ( Reader_Activation::is_terms_confirmation_enabled() ) {
			if ( ! isset( $_POST['newspack_subscription_terms_confirmation'] ) || '1' !== $_POST['newspack_subscription_terms_confirmation'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				wc_add_notice( esc_html__( 'You must agree to the Terms & Conditions before proceeding.', 'newspack-plugin' ), 'error' );
			}
		}
	}

	/**
	 * Generate the label for the Terms & Conditions confirmation checkbox.
	 *
	 * @return string Returns the label for the Terms & Conditions confirmation checkbox.
	 */
	public static function generate_terms_confirmation_label() {
		$label = Reader_Activation::get_terms_confirmation_text();
		$url = Reader_Activation::get_terms_confirmation_url();
		if ( $url ) {
			if ( strpos( $label, '{{' ) !== false && strpos( $label, '}}' ) !== false ) {
				// If the text includes {{ }}, replace it with the link.
				$label = str_replace( '{{', '<a target="_blank" href="' . $url . '">', $label );
				$label = str_replace( '}}', '</a>', $label );
			} else {
				// If the text doesn't include {{ }}, link the whole text string.
				$label = '<a target="_blank" href="' . $url . '">' . $label . '</a>';
			}
		}
		return $label;
	}

	/**
	 * Add the Terms & Conditions link to the text beside the Checkout block's Place
	 * Order button, because the checkbox label can't hold it.
	 *
	 * @param array $parsed_block Parsed block.
	 *
	 * @return array
	 */
	public static function add_terms_link( $parsed_block ) {
		if ( 'woocommerce/checkout-actions-block' !== ( $parsed_block['blockName'] ?? '' ) || ! Reader_Activation::is_terms_confirmation_enabled() ) {
			return $parsed_block;
		}
		$url = Reader_Activation::get_terms_confirmation_url();
		if ( ! $url || ! self::has_subscription_in_cart() ) {
			return $parsed_block;
		}

		$label = Reader_Activation::get_terms_confirmation_text();
		$text  = 1 === preg_match( '/{{(.+?)}}/', $label, $matches ) ? trim( wp_strip_all_tags( $matches[1] ) ) : '';
		$text  = '' !== $text ? $text : __( 'Terms & Conditions', 'newspack-plugin' );
		$link  = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( $url ), esc_html( $text ) );
		$attrs = $parsed_block['attrs'] ?? [];

		if ( empty( $attrs['showTerms'] ) ) {
			$attrs['showTerms']     = true;
			$attrs['termsCheckbox'] = false;
			$attrs['termsText']     = $link;
		} elseif ( '' !== trim( $attrs['termsText'] ?? '' ) ) {
			$attrs['termsText'] = trim( $attrs['termsText'] ) . ' ' . $link;
		} else {
			$attrs['termsText'] = self::get_default_terms_text( $link, $url, ! empty( $attrs['termsCheckbox'] ) );
		}

		$parsed_block['attrs'] = $attrs;
		return $parsed_block;
	}

	/**
	 * Get WooCommerce's default terms text with our link added. WooCommerce only shows
	 * its own text while none is set, so the links it would show are repeated here. A
	 * shop's terms page is left out when our link already goes to it.
	 *
	 * @param string $link        Our link.
	 * @param string $url         Where our link goes.
	 * @param bool   $is_checkbox Whether the text is the label of WooCommerce's own checkbox.
	 *
	 * @return string
	 */
	private static function get_default_terms_text( string $link, string $url, bool $is_checkbox ): string {
		$links         = [];
		$terms_page_id = function_exists( 'wc_terms_and_conditions_page_id' ) ? \wc_terms_and_conditions_page_id() : 0;
		$terms_url     = $terms_page_id && 'publish' === get_post_status( $terms_page_id ) ? get_permalink( $terms_page_id ) : '';
		if ( $terms_url && untrailingslashit( $terms_url ) !== untrailingslashit( $url ) ) {
			$links[] = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( $terms_url ), esc_html( get_the_title( $terms_page_id ) ) );
		}
		$links[]     = $link;
		$privacy_url = get_privacy_policy_url();
		if ( $privacy_url ) {
			$links[] = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( $privacy_url ), esc_html( get_the_title( get_option( 'wp_page_for_privacy_policy' ) ) ) );
		}
		$agreed = wp_sprintf( '%l', $links );
		return $is_checkbox
			/* translators: %s: links to the site's terms and privacy pages. */
			? sprintf( __( 'You must accept our %s to continue with your purchase.', 'newspack-plugin' ), $agreed )
			/* translators: %s: links to the site's terms and privacy pages. */
			: sprintf( __( 'By proceeding with your purchase you agree to our %s.', 'newspack-plugin' ), $agreed );
	}

	/**
	 * Add either the Subscription Confirmation or Terms & Conditions checkbox to the WooCommerce checkout form when enabled and when the cart contains a subscription product.
	 */
	public static function add_subscription_confirmation_checkboxes() {
		if ( ! self::has_subscription_in_cart() ) {
			return;
		}

		if ( Reader_Activation::is_subscription_confirmation_enabled() ) {
			woocommerce_form_field(
				'newspack_subscription_confirmation',
				array(
					'type'     => 'checkbox',
					'class'    => array( 'form-row-wide', 'newspack-subscription-confirmation-checkbox' ),
					'label'    => Reader_Activation::get_subscription_confirmation_text(),
					'required' => true,
				)
			);
		}

		if ( Reader_Activation::is_terms_confirmation_enabled() ) {
			woocommerce_form_field(
				'newspack_subscription_terms_confirmation',
				array(
					'type'     => 'checkbox',
					'class'    => array( 'form-row-wide', 'newspack-subscription-confirmation-checkbox' ),
					'label'    => self::generate_terms_confirmation_label(),
					'required' => true,
				)
			);
		}
	}
}
