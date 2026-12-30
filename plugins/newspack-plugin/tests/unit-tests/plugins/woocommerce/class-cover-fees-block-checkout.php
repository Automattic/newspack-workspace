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
				$GLOBALS['newspack_test_endpoint'][ $args['endpoint'] ] = $args;
			}
		}
		// phpcs:enable

		update_option( 'newspack_donations_allow_covering_fees_donations_only', 0 );
		$GLOBALS['newspack_test_wc'] = new class() {
			/**
			 * Session.
			 *
			 * @var object
			 */
			public $session;

			/**
			 * Cart.
			 *
			 * @var object
			 */
			public $cart;

			/**
			 * Customer.
			 *
			 * @var object
			 */
			public $customer;

			/**
			 * Payment gateways.
			 *
			 * @return object
			 */
			public function payment_gateways() {
				return new class() {
					/**
					 * All gateways, by ID.
					 *
					 * @return array
					 */
					public function payment_gateways() {
						return [
							'stripe' => (object) [ 'enabled' => 'yes' ],
							'cod'    => (object) [ 'enabled' => 'yes' ],
							'cheque' => (object) [ 'enabled' => 'no' ],
						];
					}
				};
			}
		};

		$doubles = [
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
				 * Subtotal.
				 *
				 * @var float
				 */
				public $subtotal = 15.0;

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
				 * Whether the cart is empty.
				 *
				 * @return bool
				 */
				public function is_empty() {
					return ! $this->cart_contents;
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
					return $this->subtotal;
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
		foreach ( $doubles as $name => $double ) {
			WC()->$name = $double;
		}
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
	 * The page and the Store API routes find the field registered.
	 */
	public function test_hook_priorities() {
		$this->assertSame( 5, has_action( 'template_redirect', [ WooCommerce_Cover_Fees::class, 'prepare_block_page' ] ) );
		$this->assertSame( 1, has_action( 'rest_api_init', [ WooCommerce_Cover_Fees::class, 'register_api_checkout_field' ] ) );
	}

	/**
	 * The first total matches the checkbox the page opens with.
	 */
	public function test_page_opens_with_the_default() {
		WC()->session->set( WooCommerce_Cover_Fees::CUSTOM_FIELD_NAME, 1 );
		WC()->cart->calculate_totals();
		$this->assertCount( 1, WC()->cart->fees );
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
	 * The next cart starts without the fee, because it may be bought with an express
	 * button on a product page, which shows no checkbox.
	 */
	public function test_next_cart_starts_without_the_fee() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		do_action( 'woocommerce_cart_emptied' );
		$this->place_order( [ 'payment_method' => 'stripe' ] );
		$this->assertSame( [], WC()->cart->fees, 'Cart emptied' );

		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		WC()->cart->cart_contents = [ 'left' => [] ];
		do_action( 'woocommerce_cart_item_removed', 'gone', WC()->cart );
		WC()->cart->calculate_totals();
		$this->assertCount( 1, WC()->cart->fees, 'One of two items removed' );

		WC()->cart->cart_contents = [];
		do_action( 'woocommerce_cart_item_removed', 'left', WC()->cart );
		$this->place_order( [ 'payment_method' => 'stripe' ] );
		$this->assertSame( [], WC()->cart->fees, 'Last item removed' );
	}

	/**
	 * WooCommerce empties the checkbox while it is hidden, which isn't the reader's choice.
	 */
	public function test_hidden_checkbox_does_not_replace_the_choice() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$this->change_form( [ 'payment_method' => 'cod' ] );
		$this->change_form( [ 'additional_fields' => [ self::FIELD => false ] ] );
		$this->assertTrue( $this->is_ticked(), 'Unsupported payment method' );
		$this->assertCount( 1, $this->change_form( [ 'payment_method' => 'stripe' ] ) );

		WC()->cart->discounts = [ 'save' => 5 ];
		$this->change_form( [ 'additional_fields' => [ self::FIELD => false ] ] );
		$this->assertTrue( $this->is_ticked(), 'Coupon' );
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
			WooCommerce_Cover_Fees::register_store_api_extension();
		}
		return $GLOBALS['newspack_test_endpoint']['cart']['data_callback']()['available'];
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
		update_option( 'newspack_donations_allow_covering_fees_label', ' Cover "fees" & don’t ask ' );
		$this->open_page();
		$this->open_page();
		$this->assertCount( 1, $GLOBALS['newspack_test_fields'] );
		$field = $GLOBALS['newspack_test_fields'][0];
		$this->assertSame( 'Cover "fees" & don’t ask', $field['label'] );
		$this->assertSame( $field['label'], $field['optionalLabel'] );
		$this->assertFalse( $field['show_in_order_confirmation'] );

		$cart    = $field['hidden']['anyOf'][0]['properties']['cart']['properties']['extensions']['properties'];
		$gateway = $field['hidden']['anyOf'][1]['properties']['checkout']['properties']['payment_method'];
		$this->assertSame( [ 'const' => false ], $cart[ WooCommerce_Cover_Fees::STORE_API_EXTENSION ]['properties']['available'] );
		$this->assertSame( [ 'enum' => [ 'cod' ] ], $gateway, 'Only enabled gateways without a fee hide it, so an express button does not.' );
	}

	/**
	 * The default label has no amount, which could change after the page loads, and also
	 * stands in for a blank one, which WooCommerce would refuse.
	 */
	public function test_default_label() {
		update_option( 'newspack_donations_allow_covering_fees_label', ' ' );
		update_option( 'blogname', 'Bee & Co' );
		$this->open_page();
		$this->assertSame( 'I’d like to cover the transaction fee so my full donation goes to Bee & Co.', $GLOBALS['newspack_test_fields'][0]['label'] );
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
	 * An express payment method that hides the checkbox empties it. The page still tells
	 * whether it showed the box ticked.
	 */
	public function test_express_payment_method_that_hides_the_checkbox() {
		$order_with = fn( $is_ticked ) => $this->place_order(
			[
				'payment_method'    => 'stripe',
				'additional_fields' => [ self::FIELD => false ],
				'extensions'        => [ WooCommerce_Cover_Fees::STORE_API_EXTENSION => [ 'is_ticked' => $is_ticked ] ],
			]
		);
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		$order_with( true );
		$this->assertCount( 1, WC()->cart->fees );
		$order_with( false );
		$this->assertCount( 0, WC()->cart->fees );
		$order_with( true );
		$this->assertCount( 0, WC()->cart->fees, 'The page alone does not add a fee.' );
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
	 * An order is noted once, however many attempts its payment takes, and loses the note
	 * when it ends up without the fee.
	 */
	public function test_order_note() {
		if ( ! function_exists( 'wc_delete_order_note' ) ) {
			/**
			 * Record a deleted order note.
			 *
			 * @param int $note_id Note ID.
			 */
			function wc_delete_order_note( $note_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock of a WooCommerce function, isolated to a separate test process.
				$GLOBALS['newspack_test_deleted_notes'][] = $note_id;
			}
		}
		$GLOBALS['newspack_test_deleted_notes'] = [];

		$order = wc_create_order(
			[
				'customer_id' => 0,
				'status'      => 'pending',
				'total'       => 15,
			]
		);
		$place = function ( $ticked ) use ( $order ) {
			$request = $this->get_request( 'POST', $this->get_form( $ticked ) );
			do_action( 'woocommerce_store_api_checkout_update_customer_from_request', WC()->customer, $request );
			do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
			return count( $order->data['order_notes'] ?? [] );
		};
		$this->assertSame( 0, $place( false ) );
		$this->assertSame( 1, $place( true ) );
		$this->assertSame( 1, $place( true ) );
		$this->assertSame( [], $GLOBALS['newspack_test_deleted_notes'] );
		$place( false );
		$this->assertSame( [ 1 ], $GLOBALS['newspack_test_deleted_notes'] );
		$this->assertSame( 2, $place( true ), 'Ticked again' );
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

	/**
	 * A renewal made from a noted order must not hold the ID of that order's note, which
	 * it would delete when it is paid without the fee.
	 */
	public function test_note_is_not_copied_to_subscriptions() {
		$data = [
			WooCommerce_Cover_Fees::NOTE_META => 12,
			'_payment_method'                 => 'stripe',
		];
		$this->assertSame( [ '_payment_method' => 'stripe' ], apply_filters( 'wc_subscriptions_object_data', $data ) );
	}

	/**
	 * Nothing to pay has no fee, not even its fixed part.
	 */
	public function test_free_cart_has_no_fee() {
		$this->change_form( [ 'additional_fields' => [ self::FIELD => true ] ] );
		WC()->cart->subtotal = 0.0;
		WC()->cart->calculate_totals();
		$this->assertSame( [], WC()->cart->fees );
	}

	/**
	 * The Cart block tells the server that it showed no ticked checkbox.
	 */
	public function test_cart_page_reports_no_ticked_checkbox() {
		wp_register_script( 'wc-blocks-data-store', false, [], '1', true );
		$this->open_page( 'cart' );
		WooCommerce_Cover_Fees::mark_cart_block_unticked();
		$this->assertNotFalse( has_action( 'wp_enqueue_scripts', [ WooCommerce_Cover_Fees::class, 'mark_cart_block_unticked' ] ) );
		$this->assertStringContainsString(
			"setExtensionData( 'newspack-cover-fees', { is_ticked: false } )",
			implode( '', wp_scripts()->get_data( 'wc-blocks-data-store', 'after' ) )
		);
	}
}
