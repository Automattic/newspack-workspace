<?php
/**
 * Add ability to cover transaction fees for donations completed via supported payment gateways.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce Order UTM class.
 */
class WooCommerce_Cover_Fees {
	const CUSTOM_FIELD_NAME = 'newspack-wc-pay-fees';

	/**
	 * Checkout block field ID of the checkbox.
	 */
	const CHECKOUT_FIELD = 'newspack/cover-fees';

	/**
	 * Session key of the reader's last choice, ticked or not. It is kept apart from
	 * whether the fee applies, which also depends on the cart and the payment method.
	 */
	const CHOICE_SESSION_KEY = 'newspack-cover-fees-choice';

	/**
	 * Store API extension. The cart tells the Checkout block whether to offer the checkbox,
	 * and a checkout request tells whether the page showed it ticked.
	 */
	const STORE_API_EXTENSION = 'newspack-cover-fees';

	/**
	 * Order meta key of the ID of the note that the order covers the fee.
	 */
	const NOTE_META = '_newspack_cover_fees_note';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		\add_filter( 'woocommerce_checkout_fields', [ __CLASS__, 'add_checkout_fields' ] );
		\add_action( 'woocommerce_checkout_update_order_review', [ __CLASS__, 'persist_fee_selection' ] );
		\add_action( 'woocommerce_checkout_process', [ __CLASS__, 'persist_submitted_fee_selection' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'prepare_block_page' ], 5 );
		\add_action( 'woocommerce_cart_calculate_fees', [ __CLASS__, 'add_transaction_fee' ] );
		\add_action( 'woocommerce_checkout_order_processed', [ __CLASS__, 'add_order_note' ], 1, 3 );
		\add_action( 'newspack_blocks_after_payment_fields', [ __CLASS__, 'render_transaction_fee_input' ] );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'print_checkout_helper_script' ] );

		\add_action( 'rest_api_init', [ __CLASS__, 'register_api_checkout_field' ], 1 );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api_extension();
		} else {
			\add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'register_store_api_extension' ] );
		}
		\add_filter( 'woocommerce_get_default_value_for_' . self::CHECKOUT_FIELD, [ __CLASS__, 'get_checkbox_value' ], 10, 3 );
		\add_action( 'woocommerce_store_api_checkout_update_draft', [ __CLASS__, 'persist_block_selection' ] );
		\add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ __CLASS__, 'persist_submitted_block_selection' ], 10, 2 );
		\add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'update_block_order' ], 10, 2 );
		\add_filter( 'wc_subscriptions_object_data', [ __CLASS__, 'exclude_note_from_subscription_copy' ] );
		\add_action( 'woocommerce_cart_emptied', [ __CLASS__, 'forget_selection' ] );
		\add_action( 'woocommerce_cart_item_removed', [ __CLASS__, 'forget_selection_without_items' ], 10, 2 );
	}

	/**
	 * Add the "cover fees" checkout field.
	 *
	 * @param array $fields Checkout fields.
	 *
	 * @return array
	 */
	public static function add_checkout_fields( $fields ) {
		if ( ! self::should_allow_covering_fees() ) {
			return $fields;
		}
		$fields['newspack'] = [
			self::CUSTOM_FIELD_NAME => [
				'type'    => 'checkbox',
				'default' => intval( get_option( 'newspack_donations_allow_covering_fees_default', false ) ),
			],
		];
		return $fields;
	}

	/**
	 * Persist the transaction fee selection in the Woo sesion when updating the
	 * order review.
	 *
	 * @param string $posted_data Posted posted_data.
	 */
	public static function persist_fee_selection( $posted_data ) {
		$data = [];
		parse_str( $posted_data, $data );
		self::store_form_selection( $data );
	}

	/**
	 * Persist the transaction fee selection submitted with the checkout form.
	 *
	 * The session is shared between tabs, so another tab can change the stored selection
	 * while this form is open. WooCommerce calculates the order's totals right after this
	 * hook. Wallet buttons that place an order without the form submit no payment method,
	 * and keep the total the reader approved.
	 */
	public static function persist_submitted_fee_selection(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before this hook.
		if ( ! isset( $_POST['payment_method'] ) ) {
			return;
		}
		self::store_form_selection( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Store the selection made in the checkout form.
	 *
	 * @param array $data Posted data.
	 */
	private static function store_form_selection( $data ): void {
		if ( self::should_allow_covering_fees() ) {
			\WC()->session->set( self::CHOICE_SESSION_KEY, '1' === ( $data[ self::CUSTOM_FIELD_NAME ] ?? '' ) ? 1 : 0 );
		}
		\WC()->session->set( self::CUSTOM_FIELD_NAME, self::should_apply_fee( $data ) ? 1 : 0 );
	}

	/**
	 * Match the fee to what the Checkout or Cart block is about to show.
	 *
	 * The Checkout block shows the checkbox with the reader's choice, or the publisher's
	 * default, so its first total must include the fee when the box is ticked. The Cart
	 * block has no checkbox, so it must not include a fee the reader can't remove.
	 */
	public static function prepare_block_page(): void {
		if ( ! function_exists( 'WC' ) || ! \WC()->session || ! \WC()->cart ) {
			return;
		}
		if ( method_exists( '\Newspack_Blocks\Modal_Checkout', 'is_modal_checkout' ) && \Newspack_Blocks\Modal_Checkout::is_modal_checkout() ) {
			return;
		}
		if ( \is_cart() && \has_block( 'woocommerce/cart' ) ) {
			self::set_block_fee( false );
			\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'mark_cart_block_unticked' ] );
			return;
		}
		if ( ! \is_checkout() || \is_wc_endpoint_url() || ! \has_block( 'woocommerce/checkout' ) ) {
			return;
		}
		self::register_checkout_field( self::get_payment_gateways_without_fee() );
		self::set_block_fee( self::is_offered_in_block( self::get_chosen_payment_method() ) && self::is_choice_ticked() );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_checkout_block_script' ] );
	}

	/**
	 * Make express orders from the Cart block tell that the page showed no ticked checkbox,
	 * in case the reader ticks it in another tab.
	 */
	public static function mark_cart_block_unticked(): void {
		\wp_add_inline_script(
			'wc-blocks-data-store',
			sprintf( "wp.data.dispatch( 'wc/store/checkout' ).setExtensionData( '%s', { is_ticked: false } );", self::STORE_API_EXTENSION )
		);
	}

	/**
	 * Enqueue the script that updates the total as soon as the checkbox changes in the
	 * Checkout block.
	 */
	public static function enqueue_checkout_block_script(): void {
		if ( ! self::is_feature_enabled() ) {
			return;
		}
		Newspack::load_common_assets();
		$handle = 'newspack-cover-fees-checkout-block';
		\wp_enqueue_script(
			$handle,
			Newspack::plugin_url() . '/dist/other-scripts/cover-fees-checkout-block.js',
			[ 'newspack_commons', 'wc-blocks-data-store', 'wc-price-format', 'wp-a11y', 'wp-data' ],
			Newspack::asset_version( 'other-scripts/cover-fees-checkout-block' ),
			true
		);
		\wp_localize_script(
			$handle,
			'newspack_cover_fees_checkout_block',
			[
				'is_ticked'            => self::is_choice_ticked() ? '1' : '',
				'has_fee'              => \WC()->session->get( self::CUSTOM_FIELD_NAME ) && self::is_allowed_for_cart() ? '1' : '',
				'payment_method'       => self::get_chosen_payment_method(),
				'gateways_without_fee' => self::get_payment_gateways_without_fee(),
				'total_label'          => __( 'Total', 'newspack-plugin' ),
			]
		);
	}

	/**
	 * Register the checkbox for Store API requests, before their routes. The payment
	 * methods that hide it only matter to the page.
	 */
	public static function register_api_checkout_field(): void {
		if ( \wp_is_serving_rest_request() ) {
			self::register_checkout_field( [] );
		}
	}

	/**
	 * Register the checkbox as a field of the Checkout block.
	 *
	 * WooCommerce empties a field while it is hidden. Express buttons make their own name
	 * the active payment method, so only payment methods known to have no fee hide it.
	 *
	 * @param string[] $gateways_without_fee Payment methods that hide the checkbox.
	 */
	private static function register_checkout_field( array $gateways_without_fee ): void {
		static $is_registered = false;
		if ( $is_registered || ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! self::is_feature_enabled() ) {
			return;
		}
		$is_registered = true;
		$label         = self::get_block_label();
		$hidden        = [ self::get_rule( [ 'cart', 'extensions', self::STORE_API_EXTENSION, 'available' ], [ 'const' => false ] ) ];
		if ( $gateways_without_fee ) {
			$hidden[] = self::get_rule( [ 'checkout', 'payment_method' ], [ 'enum' => $gateways_without_fee ] );
		}
		\woocommerce_register_additional_checkout_field(
			[
				'id'                         => self::CHECKOUT_FIELD,
				'label'                      => $label,
				'optionalLabel'              => $label,
				'location'                   => 'order',
				'type'                       => 'checkbox',
				'hidden'                     => [ 'anyOf' => $hidden ],
				'show_in_order_confirmation' => false,
			]
		);
	}

	/**
	 * Get the JSON schema that applies a rule to a nested property. It also matches when
	 * the property is missing.
	 *
	 * @param string[] $path Path to the property.
	 * @param array    $rule Rule.
	 *
	 * @return array
	 */
	private static function get_rule( array $path, array $rule ): array {
		foreach ( array_reverse( $path ) as $property ) {
			$rule = [
				'type'       => 'object',
				'properties' => [ $property => $rule ],
			];
		}
		return $rule;
	}

	/**
	 * Extend the Store API cart and checkout requests.
	 */
	public static function register_store_api_extension(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		\woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => 'cart', // CartSchema::IDENTIFIER.
				'namespace'       => self::STORE_API_EXTENSION,
				'schema_callback' => function () {
					return [
						'available' => [
							'description' => 'Whether the reader can cover the transaction fee of this cart.',
							'type'        => 'boolean',
							'context'     => [ 'view', 'edit' ],
							'readonly'    => true,
						],
					];
				},
				'data_callback'   => function () {
					return [ 'available' => self::is_available_for_block_cart() ];
				},
			]
		);
		\woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => 'checkout', // CheckoutSchema::IDENTIFIER.
				'namespace'       => self::STORE_API_EXTENSION,
				'schema_callback' => function () {
					return [
						'is_ticked' => [
							'description' => 'Whether the page shows the checkbox to cover the transaction fee ticked.',
							'type'        => [ 'boolean', 'null' ],
							'context'     => [],
							'optional'    => true,
						],
					];
				},
			]
		);
	}

	/**
	 * Get whether the Checkout block shows the checkbox ticked.
	 *
	 * @param mixed  $value  Default value.
	 * @param string $group  Field group.
	 * @param mixed  $holder Customer or order the value is read for.
	 *
	 * @return mixed
	 */
	public static function get_checkbox_value( $value, $group, $holder ) {
		return $holder instanceof \WC_Customer && \WC()->session ? self::is_choice_ticked() : $value;
	}

	/**
	 * Whether the checkbox is ticked: the reader's last choice for this cart, or the
	 * publisher's default.
	 *
	 * @return bool
	 */
	private static function is_choice_ticked(): bool {
		return boolval( \WC()->session->get( self::CHOICE_SESSION_KEY ) ?? get_option( 'newspack_donations_allow_covering_fees_default', false ) );
	}

	/**
	 * Forget the reader's choice, and the fee, with the cart they were made for. The next
	 * cart may be bought without a form that shows the checkbox.
	 */
	public static function forget_selection(): void {
		if ( \WC()->session ) {
			\WC()->session->set( self::CHOICE_SESSION_KEY, null );
			\WC()->session->set( self::CUSTOM_FIELD_NAME, null );
		}
	}

	/**
	 * Forget the selection when the last item is removed, which express buttons do before
	 * they add the product they sell.
	 *
	 * @param string   $cart_item_key Cart item key.
	 * @param \WC_Cart $cart          Cart.
	 */
	public static function forget_selection_without_items( $cart_item_key, $cart ): void {
		if ( $cart->is_empty() ) {
			self::forget_selection();
		}
	}

	/**
	 * Update the fee when the reader changes the checkbox or the payment method in the
	 * Checkout block, which sends only what changed. WooCommerce returns the cart
	 * right after.
	 *
	 * A checkbox hidden by the payment method or the cart arrives empty. That isn't the
	 * reader's choice, which applies again once it is shown.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 */
	public static function persist_block_selection( $request ): void {
		$fields         = (array) $request['additional_fields'];
		$payment_method = self::get_chosen_payment_method();
		$is_offered     = self::is_offered_in_block( $payment_method );
		if ( $is_offered && isset( $fields[ self::CHECKOUT_FIELD ] ) ) {
			\WC()->session->set( self::CHOICE_SESSION_KEY, $fields[ self::CHECKOUT_FIELD ] ? 1 : 0 );
		}
		self::set_block_fee( $is_offered && self::is_choice_ticked() );

		// WooCommerce would tick the box again on the reader's next visit.
		\WC()->customer->delete_meta_data( '_wc_other/' . self::CHECKOUT_FIELD );
		\WC()->customer->save();
	}

	/**
	 * Make the order follow the checkbox submitted with it, whatever another tab stored.
	 * WooCommerce calculates the totals right after, and refuses the order if they exceed
	 * the total the form shows.
	 *
	 * Express buttons send no total to compare, and their payment method is not the one
	 * selected in the form. The fee stays as it was when the button showed the total,
	 * except that an unticked box never adds one. An express payment method can hide the
	 * box, which empties it, so the page's own account of it comes first.
	 *
	 * @param \WC_Customer     $customer Customer.
	 * @param \WP_REST_Request $request  Checkout request.
	 */
	public static function persist_submitted_block_selection( $customer, $request ): void {
		if ( ! self::is_new_order_request( $request ) ) {
			return;
		}
		$fields    = (array) $request['additional_fields'];
		$is_ticked = ! empty( $fields[ self::CHECKOUT_FIELD ] );
		if ( null === $request['expected_total'] ) {
			$is_shown_ticked = $request['extensions'][ self::STORE_API_EXTENSION ]['is_ticked'] ?? $fields[ self::CHECKOUT_FIELD ] ?? null;
			if ( null !== $is_shown_ticked && ! $is_shown_ticked ) {
				\WC()->session->set( self::CUSTOM_FIELD_NAME, 0 );
			}
			return;
		}
		$is_offered = self::is_offered_in_block( (string) $request['payment_method'] );
		if ( $is_offered ) {
			\WC()->session->set( self::CHOICE_SESSION_KEY, $is_ticked ? 1 : 0 );
		}
		\WC()->session->set( self::CUSTOM_FIELD_NAME, $is_offered && $is_ticked ? 1 : 0 );
	}

	/**
	 * Keep the checkbox itself off the order, where the fee and a note already tell.
	 * Changes made in the form after a failed payment also arrive here.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Checkout request.
	 */
	public static function update_block_order( $order, $request ): void {
		$order->delete_meta_data( '_wc_other/' . self::CHECKOUT_FIELD );
		if ( 'POST' !== $request->get_method() ) {
			self::persist_block_selection( $request );
		} elseif ( self::is_new_order_request( $request ) ) {
			self::update_block_order_note( $order );
		}
	}

	/**
	 * Note once on an order that it covers the fee, and remove the note if a new attempt
	 * after a failed payment doesn't. WooCommerce saves the order right after.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function update_block_order_note( $order ): void {
		$note_id = (int) $order->get_meta( self::NOTE_META );
		$has_fee = \WC()->session->get( self::CUSTOM_FIELD_NAME ) && self::is_allowed_for_cart();
		if ( $has_fee && ! $note_id ) {
			$order->update_meta_data( self::NOTE_META, $order->add_order_note( self::get_order_note() ) );
		} elseif ( ! $has_fee && $note_id ) {
			\wc_delete_order_note( $note_id );
			$order->delete_meta_data( self::NOTE_META );
		}
	}

	/**
	 * Keep the note's ID out of the order meta WooCommerce Subscriptions copies to the
	 * subscription and its renewals. The note stays with the order it was added to.
	 *
	 * @param array $data Meta to copy, keyed by meta key.
	 *
	 * @return array
	 */
	public static function exclude_note_from_subscription_copy( $data ) {
		if ( is_array( $data ) ) {
			unset( $data[ self::NOTE_META ] );
		}
		return $data;
	}

	/**
	 * Whether a request places the order of the current cart, rather than pays for an
	 * existing one.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return bool
	 */
	private static function is_new_order_request( $request ): bool {
		return 1 === preg_match( '#/checkout/?$#i', $request->get_route() );
	}

	/**
	 * Whether the Checkout block offers the checkbox for a payment method.
	 *
	 * @param string $payment_method Payment method.
	 *
	 * @return bool
	 */
	private static function is_offered_in_block( string $payment_method ): bool {
		return self::is_available_for_block_cart() && in_array( $payment_method, self::get_supported_payment_gateways(), true );
	}

	/**
	 * Add or remove the fee.
	 *
	 * @param bool $is_applied Whether the fee applies.
	 */
	private static function set_block_fee( bool $is_applied ): void {
		if ( boolval( \WC()->session->get( self::CUSTOM_FIELD_NAME ) ) === $is_applied ) {
			return;
		}
		\WC()->session->set( self::CUSTOM_FIELD_NAME, $is_applied ? 1 : 0 );
		\WC()->cart->calculate_totals();
	}

	/**
	 * Get the payment method selected in the Checkout block, or the one it starts with.
	 *
	 * @return string
	 */
	private static function get_chosen_payment_method(): string {
		$payment_utils = '\Automattic\WooCommerce\StoreApi\Utilities\PaymentUtils';
		return method_exists( $payment_utils, 'get_checkout_payment_method' )
			? $payment_utils::get_checkout_payment_method()
			: (string) \WC()->session->get( 'chosen_payment_method' );
	}

	/**
	 * Get the payment gateways whose fee can be covered.
	 *
	 * @return string[]
	 */
	private static function get_supported_payment_gateways(): array {
		return Configuration_Managers::configuration_manager_class_for_plugin_slug( 'woocommerce' )->get_supported_payment_gateways();
	}

	/**
	 * Get the enabled payment gateways whose fee can't be covered.
	 *
	 * @return string[]
	 */
	private static function get_payment_gateways_without_fee(): array {
		$enabled = array_keys( wp_list_filter( \WC()->payment_gateways()->payment_gateways(), [ 'enabled' => 'yes' ] ) );
		return array_values( array_diff( $enabled, self::get_supported_payment_gateways() ) );
	}

	/**
	 * Whether the Checkout block can offer to cover the fee of the current cart.
	 *
	 * Without a payment there is no payment method to have a fee. WooCommerce
	 * Subscriptions gives a renewal the fees of its order and drops any other, so the
	 * checkbox would do nothing there.
	 *
	 * @return bool
	 */
	private static function is_available_for_block_cart(): bool {
		return \WC()->cart
			&& self::is_allowed_for_cart()
			&& \WC()->cart->needs_payment()
			&& ! ( function_exists( 'wcs_cart_contains_renewal' ) && \wcs_cart_contains_renewal() );
	}

	/**
	 * Add fee.
	 *
	 * WooCommerce Subscriptions calculates a cart per billing schedule as well, whose
	 * totals are those of the renewals. Its fee follows that cart, so a renewal isn't
	 * charged for a one-time item, a sign-up fee or a free trial.
	 *
	 * @param \WC_Cart $cart Cart object.
	 */
	public static function add_transaction_fee( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		if ( ! \WC()->session->get( self::CUSTOM_FIELD_NAME ) || ! self::is_allowed_for_cart() ) {
			return;
		}
		$fee = self::get_cart_fee_value( $cart );
		if ( ! $fee ) {
			return;
		}
		$cart->add_fee(
			sprintf(
				// Translators: %s is the fee percentage.
				__( 'Transaction fee (%s)', 'newspack-plugin' ),
				self::get_cart_fee_percentage( $cart )
			),
			$fee
		);
	}

	/**
	 * Add an order note.
	 *
	 * @param int       $order_id Order ID.
	 * @param array     $posted_data Posted data.
	 * @param \WC_Order $order Order object.
	 */
	public static function add_order_note( $order_id, $posted_data, $order ) {
		if ( \WC()->session->get( self::CUSTOM_FIELD_NAME ) ) {
			$order->add_order_note( self::get_order_note() );
		}
	}

	/**
	 * Get the note of an order that covers the fee.
	 *
	 * @return string
	 */
	private static function get_order_note(): string {
		return __( 'The donor opted to cover transaction fees.', 'newspack-plugin' );
	}

	/**
	 * Should this feature be active?
	 *
	 * Some of this code is taken from Newspack Blocks, but can't be reused directly because
	 * WC renders the checkout form before Blocks' code is available.
	 */
	private static function should_allow_covering_fees() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return false;
		}
		return self::is_allowed_for_cart();
	}

	/**
	 * Whether the publisher lets readers cover fees.
	 *
	 * @return bool
	 */
	private static function is_feature_enabled(): bool {
		return true === boolval( get_option( 'newspack_donations_allow_covering_fees', true ) );
	}

	/**
	 * Whether the fee of the current cart can be covered.
	 *
	 * @return bool
	 */
	private static function is_allowed_for_cart(): bool {
		if ( 0 < count( WC()->cart->get_coupon_discount_totals() ) ) {
			// If the checkout has coupons applied, bail. This can be develped in the future,
			// but at this point handling coupons + covering fees is an edge case.
			return false;
		}
		if ( ! self::is_feature_enabled() ) {
			return false;
		}
		if ( ! Donations::is_donation_cart() && true == boolval( get_option( 'newspack_donations_allow_covering_fees_donations_only', true ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether to apply the fee in the current request.
	 *
	 * @param array $data Posted data.
	 *
	 * @return bool
	 */
	private static function should_apply_fee( $data ) {
		if ( ! self::should_allow_covering_fees() ) {
			return false;
		}
		$wc_configuration_manager = Configuration_Managers::configuration_manager_class_for_plugin_slug( 'woocommerce' );
		if ( ! isset( $data['payment_method'] ) || ! in_array( $data['payment_method'], $wc_configuration_manager->get_supported_payment_gateways(), true ) ) {
			return false;
		}
		if ( ! isset( $data[ self::CUSTOM_FIELD_NAME ] ) || '1' !== $data[ self::CUSTOM_FIELD_NAME ] ) {
			return false;
		}
		return true;
	}

	/**
	 * Render the "cover transaction fees" input for supported payment gateways.
	 *
	 * @param string $payment_gateway The slug for the payment gateway rendering these payment fields.
	 */
	public static function render_transaction_fee_input( $payment_gateway ) {
		$wc_configuration_manager = Configuration_Managers::configuration_manager_class_for_plugin_slug( 'woocommerce' );
		if ( ! self::should_allow_covering_fees() || ! in_array( $payment_gateway, $wc_configuration_manager->get_supported_payment_gateways(), true ) ) {
			return;
		}
		?>
		<fieldset>
			<p class="form-row newspack-cover-fees" style="display: flex;">
				<input
					id="<?php echo esc_attr( self::CUSTOM_FIELD_NAME . '_' . $payment_gateway ); ?>"
					name="<?php echo esc_attr( self::CUSTOM_FIELD_NAME ); ?>"
					type="checkbox"
					value="1"
					<?php if ( boolval( get_option( 'newspack_donations_allow_covering_fees_default', false ) ) ) : ?>
						checked
					<?php endif; ?>
				/>
				<label for=<?php echo esc_attr( self::CUSTOM_FIELD_NAME . '_' . $payment_gateway ); ?> style="display:inline;">
					<?php
					$custom_message = get_option( 'newspack_donations_allow_covering_fees_label', '' );
					if ( ! empty( $custom_message ) ) {
						echo esc_html( $custom_message );
					} elseif ( self::has_different_recurring_fee() ) {
						echo esc_html( self::get_label_without_amount() );
					} else {
						printf(
							// Translators: %s is the possessive form of the site name.
							esc_html__(
								'I’d like to cover the %1$s transaction fee to ensure my full donation goes towards %2$s mission.',
								'newspack-plugin'
							),
							wp_kses_post( self::get_cart_fee_display_value() ),
							esc_html( self::get_possessive( get_option( 'blogname' ) ) )
						);
					}
					?>
				</label>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Get the checkbox label for the Checkout block, which escapes it. It can't change
	 * with the cart, so it leaves the amount to the order summary beside it.
	 *
	 * @return string
	 */
	private static function get_block_label(): string {
		$custom_message = trim( (string) get_option( 'newspack_donations_allow_covering_fees_label', '' ) );
		return '' !== $custom_message ? $custom_message : self::get_label_without_amount();
	}

	/**
	 * Whether renewals of the current cart have another fee than today's, because of a
	 * free trial, a sign-up fee or a one-time item. No single amount is right then.
	 *
	 * @return bool
	 */
	private static function has_different_recurring_fee(): bool {
		$fee = round( self::get_cart_fee_value(), 2 );
		foreach ( WC()->cart->recurring_carts ?? [] as $recurring_cart ) {
			if ( round( self::get_cart_fee_value( $recurring_cart ), 2 ) !== $fee ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the default checkbox label without the amount of the fee.
	 *
	 * @return string
	 */
	private static function get_label_without_amount(): string {
		return sprintf(
			// Translators: %s is the site name.
			__( 'I’d like to cover the transaction fee so my full donation goes to %s.', 'newspack-plugin' ),
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES )
		);
	}

	/**
	 * Get possessive form of the given string. Proper nouns ending in S should not have a trailing S.
	 *
	 * @param string $string String to modify.
	 * @return string Modified string.
	 */
	private static function get_possessive( $string ) {
		return $string . '’' . ( 's' !== $string[ strlen( $string ) - 1 ] ? 's' : '' );
	}

	/**
	 * Print the checkout helper JS script.
	 */
	public static function print_checkout_helper_script() {
		if ( ! self::should_allow_covering_fees() ) {
			return;
		}
		$handler = 'newspack-wc-cover-fees';
		wp_enqueue_script(
			$handler,
			\Newspack\Newspack::plugin_url() . '/dist/other-scripts/wc-cover-fees.js',
			[ 'jquery' ],
			\Newspack\Newspack::asset_version( 'other-scripts/wc-cover-fees' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
	}

	/**
	 * Get the fee multiplier value.
	 */
	private static function get_fee_multiplier_value() {
		return floatval( get_option( 'newspack_blocks_donate_fee_multiplier', '2.9' ) );
	}

	/**
	 * Get the fee static portion value.
	 */
	private static function get_fee_static_value() {
		return floatval( get_option( 'newspack_blocks_donate_fee_static', '0.3' ) );
	}

	/**
	 * Get the fee display value.
	 *
	 * @param float $subtotal The subtotal to calculate the fee for.
	 */
	public static function get_fee_display_value( $subtotal ) {
		$total = self::get_total_with_fee( $subtotal );
		if ( ! function_exists( 'wc_price' ) ) {
			$donation_settings = Donations::get_donation_settings();
			$currency_symbol   = is_wp_error( $donation_settings ) ? '$' : $donation_settings['currencySymbol'];
			// Just one decimal place, please.
			return $currency_symbol . ( (float) number_format( $total - $subtotal, 2 ) );
		}
		return \wc_price( $total - $subtotal );
	}

	/**
	 * Get the fee value.
	 *
	 * @param float $subtotal The subtotal to calculate the fee for.
	 */
	public static function get_fee_value( $subtotal ) {
		$fee_multiplier = self::get_fee_multiplier_value();
		$fee_static     = self::get_fee_static_value();
		$fee            = ( ( ( $subtotal + $fee_static ) / ( 100 - $fee_multiplier ) ) * 100 - $subtotal );
		return $fee;
	}

	/**
	 * Get the fee percentage.
	 *
	 * @param float $subtotal The subtotal to calculate the fee for.
	 *
	 * @return string
	 */
	public static function get_fee_percentage( $subtotal ) {
		$flat_percentage = 0;
		if ( is_numeric( $subtotal ) && (float) $subtotal > 0 ) {
			$total = self::get_total_with_fee( $subtotal );
			// Just one decimal place, please.
			$flat_percentage = (float) number_format( ( ( $total - $subtotal ) * 100 ) / $subtotal, 1 );
		}
		return $flat_percentage . '%';
	}

	/**
	 * Calculate the adjusted total, taking the fee into account.
	 *
	 * @param float $subtotal The subtotal to calculate the total for.
	 *
	 * @return float
	 */
	public static function get_total_with_fee( $subtotal ) {
		return $subtotal + self::get_fee_value( $subtotal );
	}

	/**
	 * Get the fee value for a cart. Nothing to pay has no fee, not even its fixed part.
	 *
	 * @param \WC_Cart|null $cart Cart. Defaults to the current cart.
	 *
	 * @return float
	 */
	public static function get_cart_fee_value( $cart = null ) {
		$cart     = $cart ?? WC()->cart;
		$subtotal = $cart->get_subtotal() + ( $cart->get_subtotal_tax() ?? 0 );
		return $subtotal > 0 ? self::get_fee_value( $subtotal ) : 0.0;
	}

	/**
	 * Get the fee percentage for a cart.
	 *
	 * @param \WC_Cart|null $cart Cart. Defaults to the current cart.
	 *
	 * @return string
	 */
	public static function get_cart_fee_percentage( $cart = null ) {
		$cart = $cart ?? WC()->cart;
		return self::get_fee_percentage( $cart->get_subtotal() + ( $cart->get_subtotal_tax() ?? 0 ) );
	}

	/**
	 * Get the fee display value for the current cart.
	 *
	 * @return string
	 */
	public static function get_cart_fee_display_value() {
		return self::get_fee_display_value( WC()->cart->get_subtotal() + ( WC()->cart->get_subtotal_tax() ?? 0 ) );
	}

	/**
	 * Get the total with fee for the current cart.
	 *
	 * @return float
	 */
	public static function get_cart_total_with_fee() {
		return self::get_total_with_fee( WC()->cart->get_subtotal() + ( WC()->cart->get_subtotal_tax() ?? 0 ) );
	}
}
WooCommerce_Cover_Fees::init();
