<?php // phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed
/**
 * Tests the "cover fees" checkbox of the Checkout block.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_Cover_Fees;

require_once __DIR__ . '/../../../mocks/wc-mocks.php';

/**
 * A reader must never pay a fee they did not see ticked, and the order must match the page.
 *
 * Every test goes through the hooks WooCommerce fires. They run in separate processes
 * because the code under test reads the global WC(), which a mock may only define in a
 * process of its own.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 * @group WooCommerce_Cover_Fees
 */
class Newspack_Test_WooCommerce_Cover_Fees_Block_Checkout extends WP_UnitTestCase {
	const FIELD = 'newspack/cover-fees';
	const META  = '_wc_other/newspack/cover-fees';

	/**
	 * Define the WooCommerce functions the class calls, with a $15 cart paid by card.
	 */
	public function set_up() {
		parent::set_up();
		$GLOBALS['newspack_test_fields']   = [];
		$GLOBALS['newspack_test_endpoint'] = [];
		$GLOBALS['newspack_test_renewal']  = false;
		$GLOBALS['newspack_test_page']     = 'checkout';
		$GLOBALS['orders_database']        = [];

		// phpcs:disable WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Squiz.Commenting.FunctionComment.Missing -- Mock WooCommerce functions, isolated to a separate test process.
		if ( ! function_exists( 'WC' ) ) {
			function WC() {
				return $GLOBALS['newspack_test_wc'];
			}
		}
		if ( ! function_exists( 'is_checkout' ) ) {
			function is_checkout() {
				return 'checkout' === $GLOBALS['newspack_test_page'];
			}
		}
		if ( ! function_exists( 'is_cart' ) ) {
			function is_cart() {
				return 'cart' === $GLOBALS['newspack_test_page'];
			}
		}
		if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
			function is_wc_endpoint_url() {
				return false;
			}
		}
		if ( ! function_exists( 'wcs_cart_contains_renewal' ) ) {
			function wcs_cart_contains_renewal() {
				return $GLOBALS['newspack_test_renewal'];
			}
		}
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			function woocommerce_register_additional_checkout_field( $options ) {
				$GLOBALS['newspack_test_fields'][] = $options;
			}
		}
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			function woocommerce_store_api_register_endpoint_data( $args ) {
				$GLOBALS['newspack_test_endpoint'][ $args['namespace'] ] = $args;
			}
		}
		// phpcs:enable

		update_option( 'newspack_donations_allow_covering_fees_donations_only', 0 );
		$GLOBALS['newspack_test_wc'] = (object) [
			'session'  => new class() {
				/**
				 * Stored values.
				 *
				 * @var array
				 */
				public $data = [ 'chosen_payment_method' => 'stripe' ];

				/**
				 * Read a value.
				 *
				 * @param string $key Key.
				 * @return mixed
				 */
				public function get( $key ) {
					return $this->data[ $key ] ?? null;
				}

				/**
				 * Write a value.
				 *
				 * @param string $key   Key.
				 * @param mixed  $value Value.
				 */
				public function set( $key, $value ) {
					$this->data[ $key ] = $value;
				}
			},
			'cart'     => new class() {
				/**
				 * Cart contents.
				 *
				 * @var array
				 */
				public $cart_contents = [];

				/**
				 * Coupon discounts.
				 *
				 * @var array
				 */
				public $discounts = [];

				/**
				 * Fees added by the last calculation.
				 *
				 * @var array
				 */
				public $fees = [];

				/**
				 * Coupon discounts.
				 *
				 * @return array
				 */
				public function get_coupon_discount_totals() {
					return $this->discounts;
				}

				/**
				 * Whether the cart needs a payment.
				 *
				 * @var bool
				 */
				public $needs_payment = true;

				/**
				 * Whether the cart needs a payment.
				 *
				 * @return bool
				 */
				public function needs_payment() {
					return $this->needs_payment;
				}

				/**
				 * Cart items.
				 *
				 * @return array
				 */
				public function get_cart() {
					return $this->cart_contents;
				}

				/**
				 * Subtotal.
				 *
				 * @return float
				 */
				public function get_subtotal() {
					return 15.0;
				}

				/**
				 * Subtotal tax.
				 *
				 * @return float
				 */
				public function get_subtotal_tax() {
					return 0.0;
				}

				/**
				 * Add a fee.
				 *
				 * @param string $name   Name.
				 * @param float  $amount Amount.
				 */
				public function add_fee( $name, $amount ) {
					$this->fees[ $name ] = round( $amount, 2 );
				}

				/**
				 * Calculate the fees as WooCommerce does.
				 */
				public function calculate_totals() {
					$this->fees = [];
					do_action( 'woocommerce_cart_calculate_fees', $this );
				}
			},
			'customer' => new class() extends WC_Customer {
				/**
				 * Customer meta.
				 *
				 * @var array
				 */
				public $meta = [];

				/**
				 * Constructor.
				 */
				public function __construct() {}

				/**
				 * Delete a meta value.
				 *
				 * @param string $key Key.
				 */
				public function delete_meta_data( $key ) {
					unset( $this->meta[ $key ] );
				}
			},
		];
	}

	/**
	 * Open a page with a WooCommerce block.
	 *
	 * @param string $page checkout or cart.
	 */
	private function open_page( $page = 'checkout' ) {
		$GLOBALS['newspack_test_page'] = $page;
		$GLOBALS['post']               = self::factory()->post->create_and_get(
			[
				'post_type'    => 'page',
				'post_content' => "<!-- wp:woocommerce/$page /-->",
			]
		);
		WooCommerce_Cover_Fees::prepare_block_page();
	}

	/**
	 * Get whether the page shows the checkbox ticked.
	 *
	 * @return mixed
	 */
	private function is_ticked() {
		return apply_filters( 'woocommerce_get_default_value_for_' . self::FIELD, null, 'other', WC()->customer );
	}

	/**
	 * Build a checkout request.
	 *
	 * @param string $method HTTP method.
	 * @param array  $params Parameters.
	 * @param string $route  Route.
	 * @return WP_REST_Request
	 */
	private function get_request( $method, $params, $route = '/wc/store/v1/checkout' ) {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/**
	 * Change the form, as the Checkout block reports it.
	 *
	 * @param array $params Changed values.
	 * @return array Fees of the cart in the response.
	 */
	private function change_form( $params ) {
		if ( isset( $params['payment_method'] ) ) {
			WC()->session->set( 'chosen_payment_method', $params['payment_method'] );
		}
		if ( isset( $params['additional_fields'][ self::FIELD ] ) ) {
			WC()->customer->meta[ self::META ] = $params['additional_fields'][ self::FIELD ];
		}
		do_action( 'woocommerce_store_api_checkout_update_draft', $this->get_request( 'PUT', $params ) );
		return WC()->cart->fees;
	}

	/**
	 * Place an order.
	 *
	 * @param array  $params Request parameters.
	 * @param string $route  Route.
	 * @return WC_Order
	 */
	private function place_order( $params, $route = '/wc/store/v1/checkout' ) {
		$request = $this->get_request( 'POST', $params, $route );
		do_action( 'woocommerce_store_api_checkout_update_customer_from_request', WC()->customer, $request );
		WC()->cart->calculate_totals();
		$order = wc_create_order(
			[
				'customer_id' => 0,
				'status'      => 'pending',
				'total'       => 15,
				'meta'        => [ self::META => '1' ],
			]
		);
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		return $order;
	}

	/**
	 * Get the parameters the checkout form sends.
	 *
	 * @param bool   $ticked         Whether the checkbox is ticked.
	 * @param string $payment_method Payment method.
	 * @return array
	 */
	private function get_form( $ticked, $payment_method = 'stripe' ) {
		return [
			'expected_total'    => '1576',
			'payment_method'    => $payment_method,
			'additional_fields' => [ self::FIELD => $ticked ],
		];
	}

	/**
	 * The hooks run before WooCommerce reads what they set.
	 */
	public function test_page_and_routes_are_hooked() {
		$this->assertSame( 5, has_action( 'template_redirect', [ WooCommerce_Cover_Fees::class, 'prepare_block_page' ] ) );
		$this->assertSame( 1, has_action( 'rest_api_init', [ WooCommerce_Cover_Fees::class, 'register_api_checkout_field' ] ) );
	}

	/**
	 * The first total matches the checkbox the page opens with.
	 */
	public function test_page_opens_with_the_default() {
		$this->open_page();
		$this->assertFalse( $this->is_ticked() );
		$this->assertSame( [], WC()->cart->fees );

		update_option( 'newspack_donations_allow_covering_fees_default', 1 );
		$this->open_page();
		$this->assertTrue( $this->is_ticked() );
		$this->assertSame( [ 'Transaction fee (5%)' => 0.76 ], WC()->cart->fees );
	}

	/**
	 * The reader's choice wins over the default until the cart is emptied.
	 */
	public function test_choice_lasts_as_long_as_the_cart() {
		update_option( 'newspack_donations_allow_covering_fees_default', 1 );
		$this->open_page();
		$this->change_form( [ 'additional_fields' => [ self::FIELD => false ] ] );
		$this->open_page();
		$this->assertFalse( $this->is_ticked() );
		$this->assertSame( [], WC()->cart->fees );

		do_action( 'woocommerce_cart_emptied' );
		$this->assertTrue( $this->is_ticked() );
	}

	/**
	 * The fee follows the checkbox and the payment method while the form is filled in.
	 */
	public function test_fee_follows_the_form() {
		$this->open_page();
		$this->assertCount( 1, $this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] ), 'Ticked' );
		$this->assertCount( 0, $this->change_form( [ 'payment_method' => 'cod' ] ), 'Unsupported payment method' );
		$this->assertTrue( $this->is_ticked() );
		$this->assertCount( 1, $this->change_form( [ 'payment_method' => 'stripe' ] ), 'Supported payment method again' );
		$this->assertCount( 0, $this->change_form( [ 'additional_fields' => [ self::FIELD => false ] ] ), 'Unticked' );
	}

	/**
	 * The checkbox isn't saved to the customer, who would find it ticked on a later visit.
	 */
	public function test_checkbox_is_not_saved_to_the_customer() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$this->assertSame( [], WC()->customer->meta );
	}

	/**
	 * The Cart block has no checkbox, so it drops the fee but keeps the choice.
	 */
	public function test_cart_page_drops_the_fee_and_keeps_the_choice() {
		$this->open_page();
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$this->open_page( 'cart' );
		$this->assertSame( [], WC()->cart->fees );
		$this->open_page();
		$this->assertCount( 1, WC()->cart->fees );
	}

	/**
	 * A coupon hides the checkbox and removes the fee at the next calculation. Both come
	 * back without it.
	 */
	public function test_coupon_suspends_the_fee() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		WC()->cart->discounts = [ 'save' => 5 ];
		WC()->cart->calculate_totals();
		$this->assertSame( [], WC()->cart->fees );
		$this->assertFalse( $this->is_available() );

		WC()->cart->discounts = [];
		WC()->cart->calculate_totals();
		$this->assertCount( 1, WC()->cart->fees );
		$this->assertTrue( $this->is_available() );
	}

	/**
	 * Read the cart extension as the Store API does.
	 *
	 * @return bool
	 */
	private function is_available() {
		if ( ! $GLOBALS['newspack_test_endpoint'] ) {
			WooCommerce_Cover_Fees::register_cart_extension();
		}
		return $GLOBALS['newspack_test_endpoint'][ WooCommerce_Cover_Fees::CART_EXTENSION ]['data_callback']()['available'];
	}

	/**
	 * The checkbox isn't offered where the publisher doesn't allow it, without a payment,
	 * nor on a renewal, which keeps the fees of its order.
	 */
	public function test_checkbox_is_not_offered() {
		$this->assertTrue( $this->is_available() );

		$GLOBALS['newspack_test_renewal'] = true;
		$this->assertFalse( $this->is_available(), 'Renewal' );
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$this->assertSame( [], WC()->cart->fees, 'Renewal' );
		$GLOBALS['newspack_test_renewal'] = false;

		WC()->cart->needs_payment = false;
		$this->assertFalse( $this->is_available(), 'No payment' );
		WC()->cart->needs_payment = true;

		update_option( 'newspack_donations_allow_covering_fees_donations_only', 1 );
		$this->assertFalse( $this->is_available(), 'Not a donation' );
		update_option( 'newspack_donations_allow_covering_fees_donations_only', 0 );

		update_option( 'newspack_donations_allow_covering_fees', 0 );
		$this->assertFalse( $this->is_available(), 'Feature off' );
		$this->open_page();
		$this->assertSame( [], $GLOBALS['newspack_test_fields'], 'Feature off' );
	}

	/**
	 * The field shows the publisher's label as plain text, without an "(optional)" suffix,
	 * and stays off the order confirmation.
	 */
	public function test_field_registration() {
		update_option( 'newspack_donations_allow_covering_fees_label', 'Cover "fees" & don’t ask' );
		$this->open_page();
		$this->open_page();
		$this->assertCount( 1, $GLOBALS['newspack_test_fields'] );
		$field = $GLOBALS['newspack_test_fields'][0];
		$this->assertSame( 'Cover "fees" & don’t ask', $field['label'] );
		$this->assertSame( $field['label'], $field['optionalLabel'] );
		$this->assertFalse( $field['show_in_order_confirmation'] );

		$cart    = $field['hidden']['anyOf'][0]['properties']['cart']['properties']['extensions']['properties'];
		$gateway = $field['hidden']['anyOf'][1]['properties']['checkout']['properties']['payment_method'];
		$this->assertSame( [ 'const' => false ], $cart[ WooCommerce_Cover_Fees::CART_EXTENSION ]['properties']['available'] );
		$this->assertContains( 'stripe', $gateway['not']['enum'] );
		$this->assertNotContains( 'cod', $gateway['not']['enum'] );
	}

	/**
	 * The default label shows the amount of the fee, without the markup of a price. It also
	 * stands in for a blank one, which WooCommerce would refuse.
	 */
	public function test_default_label_shows_the_amount() {
		update_option( 'newspack_donations_allow_covering_fees_label', ' ' );
		$this->open_page();
		$label = $GLOBALS['newspack_test_fields'][0]['label'];
		$this->assertStringContainsString( '0.76', $label );
		$this->assertSame( wp_strip_all_tags( $label ), $label );
		$this->assertStringNotContainsString( '&#', $label );
	}

	/**
	 * The order follows the form it is placed with, whatever another tab stored.
	 */
	public function test_order_follows_the_submitted_form() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => false ] ] );
		$order = $this->place_order( $this->get_form( true ) );
		$this->assertCount( 1, WC()->cart->fees );
		$this->assertArrayNotHasKey( self::META, $order->meta );

		$this->place_order( $this->get_form( false ) );
		$this->assertCount( 0, WC()->cart->fees, 'Not ticked' );

		$this->place_order( $this->get_form( true, 'cod' ) );
		$this->assertCount( 0, WC()->cart->fees, 'Unsupported payment method' );

		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$form = $this->get_form( true );
		unset( $form['additional_fields'] );
		$this->place_order( $form );
		$this->assertCount( 0, WC()->cart->fees, 'A form without the checkbox' );
	}

	/**
	 * An express button charges the total it showed, although its payment method isn't the
	 * one selected in the form.
	 */
	public function test_express_order_keeps_the_total_it_showed() {
		$express = $this->get_form( true );
		unset( $express['expected_total'] );

		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$this->place_order( $express );
		$this->assertCount( 1, WC()->cart->fees, 'Fee shown' );

		$this->change_form( [ 'payment_method' => 'cod' ] );
		$this->place_order( $express );
		$this->assertCount( 0, WC()->cart->fees, 'Fee not shown because of the selected payment method' );
	}

	/**
	 * An express order without a ticked checkbox never adds a fee another tab chose, and
	 * one that sends no checkbox, as in the modal checkout, keeps the fee chosen there.
	 */
	public function test_express_order_with_a_fee_from_elsewhere() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$this->place_order( [ 'payment_method' => 'stripe' ] );
		$this->assertCount( 1, WC()->cart->fees, 'No checkbox sent' );

		$this->place_order(
			[
				'payment_method'    => 'stripe',
				'additional_fields' => [ self::FIELD => false ],
			]
		);
		$this->assertCount( 0, WC()->cart->fees, 'Not ticked' );
	}

	/**
	 * Paying for an existing order leaves the fee of the current cart, and the order, alone.
	 */
	public function test_paying_an_existing_order_changes_nothing() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$order = $this->getMockBuilder( WC_Order::class )->disableOriginalConstructor()->onlyMethods( [ 'add_order_note' ] )->getMock();
		$order->expects( $this->never() )->method( 'add_order_note' );
		$request = $this->get_request( 'POST', $this->get_form( false ), '/wc/store/v1/checkout/12' );
		do_action( 'woocommerce_store_api_checkout_update_customer_from_request', WC()->customer, $request );
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		WC()->cart->calculate_totals();
		$this->assertCount( 1, WC()->cart->fees );
	}

	/**
	 * A new order is noted once when it covers the fee, and never otherwise.
	 */
	public function test_order_note() {
		foreach ( [ 1 => true, 0 => false ] as $count => $ticked ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$request = $this->get_request( 'POST', $this->get_form( $ticked ) );
			do_action( 'woocommerce_store_api_checkout_update_customer_from_request', WC()->customer, $request );
			$order = $this->getMockBuilder( WC_Order::class )->disableOriginalConstructor()->onlyMethods( [ 'get_id', 'add_order_note' ] )->getMock();
			$order->method( 'get_id' )->willReturn( 5 );
			$order->expects( $this->exactly( $count ) )->method( 'add_order_note' );
			do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		}
	}

	/**
	 * After a failed payment the form reports changes with the unpaid order.
	 */
	public function test_changes_after_a_failed_payment() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$order = $this->getMockBuilder( WC_Order::class )->disableOriginalConstructor()->onlyMethods( [ 'add_order_note' ] )->getMock();
		$order->expects( $this->never() )->method( 'add_order_note' );
		$request = $this->get_request( 'PUT', [ 'additional_fields' => [ self::FIELD => false ] ] );
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		$this->assertCount( 0, WC()->cart->fees );
	}
}
