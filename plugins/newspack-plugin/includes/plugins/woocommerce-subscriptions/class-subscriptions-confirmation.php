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
	private static $is_exempt_request = false;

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
		add_filter( 'rest_pre_dispatch', [ __CLASS__, 'check_checkout_request' ], 10, 3 );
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
				wp_strip_all_tags( Reader_Activation::get_subscription_confirmation_text() ),
				__( 'You must agree to the subscription terms before proceeding.', 'newspack-plugin' )
			);
		}

		if ( Reader_Activation::is_terms_confirmation_enabled() ) {
			self::register_checkout_field(
				self::TERMS_FIELD,
				self::get_terms_confirmation_plain_label(),
				__( 'You must agree to the Terms & Conditions before proceeding.', 'newspack-plugin' )
			);
		}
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
					return [ 'required' => self::is_consent_required() ];
				},
			]
		);
	}

	/**
	 * Whether the Checkout block has to collect consent.
	 *
	 * @return bool
	 */
	public static function is_consent_required(): bool {
		return ! self::$is_exempt_request && self::has_subscription_in_cart();
	}

	/**
	 * Note whether a Store API order is exempt from consent.
	 *
	 * WooCommerce refuses every Store API order that lacks a required field, and these
	 * buyers never see the checkboxes. Runs on rest_pre_dispatch because the fields are
	 * validated during dispatch.
	 *
	 * @param mixed                 $result  Response to replace the requested version with.
	 * @param \WP_REST_Server|null  $server  Server instance.
	 * @param \WP_REST_Request|null $request Request used to generate the response.
	 *
	 * @return mixed
	 */
	public static function check_checkout_request( $result, $server, $request ) {
		if (
			$request instanceof \WP_REST_Request &&
			'POST' === $request->get_method() &&
			1 === preg_match( '#^/wc/store(/v\d+)?/checkout/?$#i', $request->get_route() )
		) {
			self::$is_exempt_request = self::is_exempt_request( $request );
		}
		return $result;
	}

	/**
	 * Whether an order comes from an express button or the modal checkout, rather than
	 * from the Checkout block's form.
	 *
	 * The signals are set by the client and can be forged. They decide who is asked for
	 * consent, never who may place an order.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return bool
	 */
	private static function is_exempt_request( $request ): bool {
		$modal_checkout = [ 'Newspack_Blocks\Modal_Checkout', 'is_modal_checkout_origin' ];
		if ( is_callable( $modal_checkout ) && $modal_checkout() ) {
			return true;
		}

		$wallet = WooCommerce_Store_API_Checkout_Protection::WALLETS[ (string) $request['payment_method'] ] ?? null;
		if ( $wallet && 'true' === $request->get_header( $wallet['header'] ) ) {
			return true;
		}

		return WooCommerce_Store_API_Checkout_Protection::is_signed_woopay_request( $request ) || self::is_from_another_page( $request );
	}

	/**
	 * Whether an order was placed on a page without the checkboxes, which is where the
	 * express buttons of the Cart block are.
	 *
	 * An absent referer, or one cut back to the site's origin, names no page and is not
	 * exempt.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return bool
	 */
	private static function is_from_another_page( $request ): bool {
		$fields = (array) $request['additional_fields'];
		if ( isset( $fields[ self::CONFIRMATION_FIELD ] ) || isset( $fields[ self::TERMS_FIELD ] ) ) {
			return false;
		}

		$referer  = wp_parse_url( (string) $request->get_header( 'referer' ) );
		$checkout = wp_parse_url( \wc_get_page_permalink( 'checkout' ) );
		if ( empty( $referer['host'] ) || empty( $checkout['host'] ) || $referer['host'] !== $checkout['host'] ) {
			return false;
		}

		$referer_path  = trailingslashit( $referer['path'] ?? '' );
		$checkout_path = trailingslashit( $checkout['path'] ?? '' );
		return '/' !== $referer_path && 0 !== strpos( $referer_path, $checkout_path );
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
	 * Get the Terms & Conditions label without a link, for the Checkout block, which
	 * escapes field labels.
	 *
	 * @return string
	 */
	public static function get_terms_confirmation_plain_label(): string {
		return wp_strip_all_tags( str_replace( [ '{{', '}}' ], '', Reader_Activation::get_terms_confirmation_text() ) );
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
		$text  = 1 === preg_match( '/{{(.+?)}}/', $label, $matches ) ? $matches[1] : $label;
		$link  = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( $url ), esc_html( wp_strip_all_tags( $text ) ) );

		$attrs    = $parsed_block['attrs'] ?? [];
		$existing = ! empty( $attrs['showTerms'] ) ? trim( $attrs['termsText'] ?? '' ) : '';
		if ( ! empty( $attrs['showTerms'] ) && ! $existing ) {
			$existing = self::get_default_terms_text();
		}

		$parsed_block['attrs']['showTerms'] = true;
		$parsed_block['attrs']['termsText'] = trim( $existing . ' ' . $link );
		return $parsed_block;
	}

	/**
	 * Get the text WooCommerce shows when the publisher set none, limited to the pages
	 * the site has.
	 *
	 * @return string
	 */
	private static function get_default_terms_text(): string {
		$links         = [];
		$terms_page_id = function_exists( 'wc_terms_and_conditions_page_id' ) ? \wc_terms_and_conditions_page_id() : 0;
		if ( $terms_page_id && 'publish' === get_post_status( $terms_page_id ) ) {
			$links[] = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( get_permalink( $terms_page_id ) ), esc_html( get_the_title( $terms_page_id ) ) );
		}
		$links[] = get_the_privacy_policy_link();
		$links   = array_filter( $links );
		if ( ! $links ) {
			return '';
		}
		return sprintf(
			/* translators: %s: links to the site's terms and privacy pages. */
			__( 'By proceeding with your purchase you agree to our %s.', 'newspack-plugin' ),
			wp_sprintf( '%l', $links )
		);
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
