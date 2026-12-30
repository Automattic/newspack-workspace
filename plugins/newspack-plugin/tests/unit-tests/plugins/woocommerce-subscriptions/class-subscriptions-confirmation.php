<?php // phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed
/**
 * Tests for the subscription consent checkboxes on the block checkout.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation;
use Newspack\Subscriptions_Confirmation;

require_once __DIR__ . '/../../../mocks/wc-mocks.php';

if ( ! function_exists( 'wc_terms_and_conditions_page_id' ) ) {
	/**
	 * The shop's terms page.
	 *
	 * @return int
	 */
	function wc_terms_and_conditions_page_id() {
		return max( 0, (int) wc_get_page_id( 'terms' ) );
	}
}

/**
 * Pins which checkouts must collect consent, and what the Checkout block shows.
 *
 * Runs in separate processes because the code under test reads the global WC(),
 * which a mock may only define in a process of its own.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 * @group Subscriptions_Confirmation
 */
class Newspack_Test_Subscriptions_Confirmation extends WP_UnitTestCase {
	const CONFIRMATION_FIELD = 'newspack/subscription-confirmation';
	const TERMS_FIELD        = 'newspack/subscription-terms';

	/**
	 * Define the WooCommerce functions the class calls, and enable both checkboxes.
	 */
	public function set_up() {
		parent::set_up();
		$GLOBALS['newspack_test_checkout_fields'] = [];
		$GLOBALS['newspack_test_endpoint_data']   = [];

		if ( ! function_exists( 'WC' ) ) {
			/**
			 * Mock WooCommerce global.
			 */
			function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global, isolated to a separate test process.
				return $GLOBALS['newspack_test_wc'];
			}
		}
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			/**
			 * Record a registered checkout field.
			 *
			 * @param array $options Field options.
			 */
			function woocommerce_register_additional_checkout_field( $options ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirrors WooCommerce's own function.
				$GLOBALS['newspack_test_checkout_fields'][ $options['id'] ] = $options;
			}
		}
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			/**
			 * Record registered Store API extension data.
			 *
			 * @param array $args Registration.
			 */
			function woocommerce_store_api_register_endpoint_data( $args ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirrors WooCommerce's own function.
				$GLOBALS['newspack_test_endpoint_data'][ $args['namespace'] ] = $args;
			}
		}
		$this->set_cart( [ true ] );
		$this->enable( true, true );
		update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_url', 'https://example.com/terms/?a=1&b=2' );
		Subscriptions_Confirmation::init();
	}

	/**
	 * Fire the hooks WooCommerce's startup fires, and return what the class registered.
	 *
	 * @return array Checkout fields, keyed by ID.
	 */
	private function start_woocommerce() {
		$GLOBALS['newspack_test_checkout_fields'] = [];
		$GLOBALS['newspack_test_endpoint_data']   = [];
		do_action( 'woocommerce_blocks_loaded' );
		do_action( 'woocommerce_init' );
		return $GLOBALS['newspack_test_checkout_fields'];
	}

	/**
	 * Read the cart extension as the Store API does.
	 *
	 * @return bool
	 */
	private function is_required() {
		if ( ! isset( $GLOBALS['newspack_test_endpoint_data']['newspack-consent'] ) ) {
			$this->start_woocommerce();
		}
		return $GLOBALS['newspack_test_endpoint_data']['newspack-consent']['data_callback']()['required'];
	}

	/**
	 * Get the text beside the Place Order button after our filter ran.
	 *
	 * @param array  $attrs Block attributes.
	 * @param string $name  Block name.
	 * @return array Filtered block.
	 */
	private function filter_block( $attrs, $name = 'woocommerce/checkout-actions-block' ) {
		return apply_filters(
			'render_block_data',
			[
				'blockName' => $name,
				'attrs'     => $attrs,
			],
			[],
			null
		);
	}

	/**
	 * Set which checkboxes are enabled.
	 *
	 * @param bool $confirmation Subscription confirmation.
	 * @param bool $terms        Terms & Conditions.
	 */
	private function enable( $confirmation, $terms ) {
		update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_enable_subscription_confirmation', $confirmation );
		update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_enable_terms_confirmation', $terms );
	}

	/**
	 * Put products in the cart.
	 *
	 * @param bool[]|null $items One entry per product, true for a subscription. Null for no cart.
	 */
	private function set_cart( $items ) {
		$cart = null;
		if ( null !== $items ) {
			$contents = array_map(
				function ( $is_subscription ) {
					return [
						'data' => new WC_Product(
							[
								'id'   => $is_subscription ? 1 : 2,
								'type' => $is_subscription ? 'subscription' : 'simple',
							]
						),
					];
				},
				$items
			);

			$cart = new class( $contents ) {
				/**
				 * Cart items.
				 *
				 * @var array
				 */
				private $contents;

				/**
				 * Constructor.
				 *
				 * @param array $contents Cart items.
				 */
				public function __construct( $contents ) {
					$this->contents = $contents;
				}

				/**
				 * Get the cart items.
				 */
				public function get_cart() {
					return $this->contents;
				}
			};
		}
		$GLOBALS['newspack_test_wc'] = (object) [ 'cart' => $cart ];
	}

	/**
	 * Run a Store API request through the REST server's hooks.
	 *
	 * @param array  $body     Request body.
	 * @param string $method   HTTP method.
	 * @param string $route    Route.
	 * @param mixed  $response Response of the route.
	 * @return array Whether consent was required while the route ran, and the filtered response.
	 */
	private function send( $body = [], $method = 'POST', $route = '/wc/store/v1/checkout', $response = null ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		$this->assertNull( apply_filters( 'rest_request_before_callbacks', null, [], $request ) );
		$required = $this->is_required();
		return [ $required, apply_filters( 'rest_request_after_callbacks', $response, [], $request ) ];
	}

	/**
	 * Each option registers only its own field.
	 */
	public function test_each_option_registers_its_own_field() {
		$expected = [
			[ true, true, [ self::CONFIRMATION_FIELD, self::TERMS_FIELD ] ],
			[ true, false, [ self::CONFIRMATION_FIELD ] ],
			[ false, true, [ self::TERMS_FIELD ] ],
			[ false, false, [] ],
		];
		foreach ( $expected as list( $confirmation, $terms, $fields ) ) {
			$this->enable( $confirmation, $terms );
			$this->assertSame( $fields, array_keys( $this->start_woocommerce() ) );
		}
	}

	/**
	 * Both fields are order checkboxes whose visibility follows the cart extension.
	 */
	public function test_fields_follow_the_cart_extension() {
		$fields = $this->start_woocommerce();
		$errors = [
			self::CONFIRMATION_FIELD => 'You must agree to the subscription terms before proceeding.',
			self::TERMS_FIELD        => 'You must agree to the Terms & Conditions before proceeding.',
		];
		foreach ( $errors as $id => $error ) {
			$field = $fields[ $id ];
			$this->assertSame( 'order', $field['location'] );
			$this->assertSame( 'checkbox', $field['type'] );
			$this->assertFalse( $field['show_in_order_confirmation'] );
			$this->assertSame( $error, $field['error_message'] );
			foreach ( [ 'required' => true, 'hidden' => false ] as $option => $value ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$this->assertSame(
					[ 'const' => $value ],
					$field[ $option ]['cart']['properties']['extensions']['properties']['newspack-consent']['properties']['required']
				);
			}
		}
	}

	/**
	 * The cart extension reports the requirement, and is absent when both options are off.
	 */
	public function test_cart_extension() {
		$this->start_woocommerce();
		$registration = $GLOBALS['newspack_test_endpoint_data']['newspack-consent'];
		$this->assertSame( 'cart', $registration['endpoint'] );
		$this->assertSame( 'boolean', $registration['schema_callback']()['required']['type'] );
		$this->assertSame( [ 'required' => true ], $registration['data_callback']() );

		$this->set_cart( [ false ] );
		$this->assertSame( [ 'required' => false ], $registration['data_callback']() );

		$this->enable( false, false );
		$this->start_woocommerce();
		$this->assertArrayNotHasKey( 'newspack-consent', $GLOBALS['newspack_test_endpoint_data'] );
	}

	/**
	 * Consent depends on a subscription being in the cart.
	 */
	public function test_consent_required_for_subscriptions_only() {
		$carts = [
			[ [ true ], true ],
			[ [ false, true ], true ],
			[ [ false ], false ],
			[ [], false ],
			[ null, false ],
		];
		foreach ( $carts as list( $items, $expected ) ) {
			$this->set_cart( $items );
			$this->assertSame( $expected, $this->is_required() );
			$this->assertSame( $expected, $this->send( [ 'expected_total' => '1000' ] )[0] );
		}
	}

	/**
	 * The checkout form sends the total it showed, also when that is zero.
	 */
	public function test_checkout_form_order_needs_consent() {
		$this->assertTrue( $this->send( [ 'expected_total' => '1000' ] )[0] );
		$this->assertTrue( $this->send( [ 'expected_total' => '0' ] )[0] );
	}

	/**
	 * An express button sends no total, whichever gateway it belongs to.
	 */
	public function test_order_without_the_form_needs_no_consent() {
		$bodies = [
			[],
			[ 'payment_method' => 'ppcp-gateway' ],
			[
				'payment_method'    => 'stripe',
				'additional_fields' => [ self::CONFIRMATION_FIELD => false ],
			],
		];
		foreach ( $bodies as $body ) {
			$this->assertFalse( $this->send( $body )[0] );
			$this->assertTrue( $this->is_required(), 'The requirement returns with the next request.' );
		}
	}

	/**
	 * Only a request that places an order can waive consent.
	 */
	public function test_other_requests_report_the_requirement() {
		$this->assertTrue( $this->send( [], 'GET', '/wc/store/v1/cart' )[0] );
		$this->assertTrue( $this->send( [], 'PUT' )[0] );
		$this->assertTrue( $this->send( [], 'POST', '/wc/store/v1/checkout/12' )[0] );
	}

	/**
	 * A refused express order hands the cart to the Checkout block, which must keep its boxes.
	 */
	public function test_error_cart_reports_the_requirement() {
		$error    = new WP_REST_Response(
			[
				'code' => 'woocommerce_rest_cart_error',
				'data' => [
					'status' => 409,
					'cart'   => [
						'items'      => [ 'kept' ],
						'extensions' => (object) [
							'other'            => 'kept',
							'newspack-consent' => (object) [ 'required' => false ],
						],
					],
				],
			],
			409
		);
		$response = $this->send( [], 'POST', '/wc/store/v1/checkout', $error )[1];
		$cart     = $response->get_data()['data']['cart'];
		$this->assertTrue( $cart['extensions']->{'newspack-consent'}->required );
		$this->assertSame( 'kept', $cart['extensions']->other );
		$this->assertSame( [ 'kept' ], $cart['items'] );
	}

	/**
	 * Get an order or customer double holding both consent values and another field.
	 *
	 * @return object
	 */
	private function object_with_consent() {
		return new class() {
			/**
			 * Meta.
			 *
			 * @var array
			 */
			public $meta = [
				'_wc_other/newspack/subscription-confirmation' => '1',
				'_wc_other/newspack/subscription-terms' => '1',
				'_wc_other/other/field'                 => '1',
			];

			/**
			 * Meta as last saved.
			 *
			 * @var array|null
			 */
			public $saved = null;

			/**
			 * Delete meta.
			 *
			 * @param string $key Meta key.
			 */
			public function delete_meta_data( $key ) {
				unset( $this->meta[ $key ] );
			}

			/**
			 * Save.
			 */
			public function save() {
				$this->saved = $this->meta;
			}
		};
	}

	/**
	 * Get the consent left on an order that already carried both values.
	 *
	 * @param array  $body  Request body.
	 * @param string $route Route.
	 * @return array Meta keys left.
	 */
	private function get_consent_left( $body, $route = '/wc/store/v1/checkout' ) {
		$order   = $this->object_with_consent();
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		return array_keys( $order->meta );
	}

	/**
	 * Paying for an existing order keeps the consent given when it was placed.
	 */
	public function test_paying_for_an_order_keeps_consent() {
		$this->set_cart( [] );
		$this->assertCount( 3, $this->get_consent_left( [], '/wc/store/v1/checkout/12' ) );
		$this->assertCount( 1, $this->get_consent_left( [] ) );
	}

	/**
	 * Consent saved to the customer while they fill in the form is removed again.
	 */
	public function test_customer_consent_is_forgotten() {
		$customer                              = $this->object_with_consent();
		$GLOBALS['newspack_test_wc']->customer = $customer;
		do_action( 'woocommerce_store_api_checkout_update_draft', new WP_REST_Request( 'PUT', '/wc/store/v1/checkout' ) );
		$this->assertSame( [ '_wc_other/other/field' => '1' ], $customer->saved );
	}

	/**
	 * Consent saved on an earlier visit is not claimed by a later order.
	 */
	public function test_saved_consent_is_not_copied_to_orders() {
		$ticked = [
			'additional_fields' => [
				self::CONFIRMATION_FIELD => true,
				self::TERMS_FIELD        => true,
			],
		];
		$other  = '_wc_other/other/field';
		$both   = [ '_wc_other/' . self::CONFIRMATION_FIELD, '_wc_other/' . self::TERMS_FIELD, $other ];
		$this->assertSame( $both, $this->get_consent_left( $ticked ) );
		$this->assertSame( [ $other ], $this->get_consent_left( [] ), 'Express order.' );
		$ticked['additional_fields'][ self::TERMS_FIELD ] = false;
		$this->assertSame( [ $both[0], $other ], $this->get_consent_left( $ticked ) );

		$this->set_cart( [ false ] );
		$this->assertSame( [ $other ], $this->get_consent_left( $ticked ), 'No subscription in the cart.' );
	}

	/**
	 * A box checked on an earlier visit is not checked again. Other saved fields are.
	 */
	public function test_boxes_open_unchecked() {
		$data     = [
			'additional_fields' => (object) [
				self::CONFIRMATION_FIELD => true,
				self::TERMS_FIELD        => true,
				'other/field'            => 'kept',
			],
		];
		$checkout = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );
		$response = apply_filters( 'woocommerce_hydration_request_after_callbacks', new WP_REST_Response( $data ), [], $checkout );
		$this->assertEquals( (object) [ 'other/field' => 'kept' ], $response->get_data()['additional_fields'] );

		$cart     = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$response = apply_filters( 'woocommerce_hydration_request_after_callbacks', new WP_REST_Response( $data ), [], $cart );
		$this->assertSame( $data, $response->get_data() );
	}

	/**
	 * Field labels carry no markup, because WooCommerce escapes them, and are never
	 * empty, because WooCommerce refuses a field without one.
	 */
	public function test_labels() {
		$confirmation = 'I understand this is a recurring subscription and that I can cancel anytime through the My Account Page.';
		$terms        = 'I have read and accept the Terms & Conditions.';
		$labels       = [
			[ null, null, $confirmation, $terms ],
			[ 'It <b>renews</b>.', 'I accept <em>{{the terms}}</em>.', 'It renews.', 'I accept the terms.' ],
			[ '   ', '   ', $confirmation, $terms ],
			[ '', '{{ }}', $confirmation, $terms ],
		];
		foreach ( $labels as list( $saved_confirmation, $saved_terms, $expected_confirmation, $expected_terms ) ) {
			if ( null !== $saved_terms ) {
				update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_subscription_confirmation_text', $saved_confirmation );
				update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_text', $saved_terms );
			}
			$fields = $this->start_woocommerce();
			$this->assertSame( $expected_confirmation, $fields[ self::CONFIRMATION_FIELD ]['label'] );
			$this->assertSame( $expected_terms, $fields[ self::TERMS_FIELD ]['label'] );
		}
	}

	/**
	 * The terms link joins the publisher's text, and never adds a third checkbox.
	 */
	public function test_terms_link_is_added() {
		$link  = '<a href="https://example.com/terms/?a=1&#038;b=2" target="_blank">Terms &amp; Conditions</a>';
		$attrs = [
			'showTerms'     => true,
			'termsCheckbox' => true,
			'termsText'     => 'Our own text.',
		];
		$this->assertSame( array_merge( $attrs, [ 'termsText' => 'Our own text. ' . $link ] ), $this->filter_block( $attrs )['attrs'] );

		$hidden = [
			'showTerms'     => true,
			'termsCheckbox' => false,
			'termsText'     => $link,
		];
		$this->assertEquals( $hidden, $this->filter_block( [] )['attrs'] );
		$this->assertEquals( $hidden, $this->filter_block( array_merge( $attrs, [ 'showTerms' => false ] ) )['attrs'] );
	}

	/**
	 * WooCommerce's default text differs for its checkbox, and links the site's pages.
	 * Setting our own text replaces it, so both are carried over.
	 */
	public function test_terms_link_keeps_default_text() {
		$link     = '<a href="https://example.com/terms/?a=1&#038;b=2" target="_blank">Terms &amp; Conditions</a>';
		$text     = [ 'showTerms' => true ];
		$checkbox = [
			'showTerms'     => true,
			'termsCheckbox' => true,
		];
		$this->assertSame( "By proceeding with your purchase you agree to our $link.", $this->filter_block( $text )['attrs']['termsText'] );
		$filtered = $this->filter_block( $checkbox )['attrs'];
		$this->assertSame( "You must accept our $link to continue with your purchase.", $filtered['termsText'] );
		$this->assertTrue( $filtered['termsCheckbox'] );

		update_option(
			'wp_page_for_privacy_policy',
			self::factory()->post->create(
				[
					'post_type'  => 'page',
					'post_title' => 'Privacy',
				]
			)
		);
		$privacy = sprintf( '<a href="%s" target="_blank">Privacy</a>', esc_url( get_privacy_policy_url() ) );
		$this->assertSame( "You must accept our $link and $privacy to continue with your purchase.", $this->filter_block( $checkbox )['attrs']['termsText'] );
	}

	/**
	 * A shop's own terms page is linked too, but only once when it is also our terms page.
	 */
	public function test_terms_link_is_not_repeated() {
		$terms_page_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Shop terms',
			]
		);
		$terms_url     = get_permalink( $terms_page_id );
		$url_option    = Reader_Activation::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_url';
		update_option( 'woocommerce_terms_page_id', $terms_page_id );
		update_option( 'wp_page_for_privacy_policy', 0 );

		$ours = '<a href="https://example.com/terms/?a=1&#038;b=2" target="_blank">Terms &amp; Conditions</a>';
		$shop = sprintf( '<a href="%s" target="_blank">Shop terms</a>', esc_url( $terms_url ) );
		$this->assertSame( "By proceeding with your purchase you agree to our $shop and $ours.", $this->filter_block( [ 'showTerms' => true ] )['attrs']['termsText'] );

		update_option( $url_option, $terms_url );
		$ours = sprintf( '<a href="%s" target="_blank">Terms &amp; Conditions</a>', esc_url( $terms_url ) );
		$this->assertSame( "By proceeding with your purchase you agree to our $ours.", $this->filter_block( [ 'showTerms' => true ] )['attrs']['termsText'] );
	}

	/**
	 * Everything else is left alone.
	 */
	public function test_terms_link_leaves_other_blocks() {
		$this->assertSame( [], $this->filter_block( [], 'core/paragraph' )['attrs'] );

		$this->set_cart( [ false ] );
		$this->assertSame( [], $this->filter_block( [] )['attrs'] );

		$this->set_cart( [ true ] );
		$this->enable( true, false );
		$this->assertSame( [], $this->filter_block( [] )['attrs'] );

		$this->enable( true, true );
		update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_url', '' );
		$this->assertSame( [], $this->filter_block( [] )['attrs'] );
	}
}
