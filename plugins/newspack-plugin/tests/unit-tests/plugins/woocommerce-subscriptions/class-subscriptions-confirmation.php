<?php // phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed
/**
 * Tests for the subscription consent checkboxes on the block checkout.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation;
use Newspack\Subscriptions_Confirmation;

require_once __DIR__ . '/../../../mocks/wc-mocks.php';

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
		unset( $_SERVER['HTTP_REFERER'] );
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
				$GLOBALS['newspack_test_endpoint_data'][] = $args;
			}
		}
		$this->set_cart( [ true ] );
		$this->enable( true, true );
		update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_url', 'https://example.com/terms/?a=1&b=2' );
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
	 * Hand a Store API request to the class, as the REST server does before validating it.
	 *
	 * @param array  $body    Request body.
	 * @param array  $headers Request headers.
	 * @param string $method  HTTP method.
	 * @param string $route   Route.
	 */
	private function send( $body = [], $headers = [], $method = 'POST', $route = '/wc/store/v1/checkout' ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_body( wp_json_encode( $body ) );
		$this->assertNull( Subscriptions_Confirmation::check_checkout_request( null, null, $request ) );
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
			$GLOBALS['newspack_test_checkout_fields'] = [];
			$this->enable( $confirmation, $terms );
			Subscriptions_Confirmation::register_checkout_fields();
			$this->assertSame( $fields, array_keys( $GLOBALS['newspack_test_checkout_fields'] ) );
		}
	}

	/**
	 * Both fields are order checkboxes whose visibility follows the cart extension.
	 */
	public function test_fields_follow_the_cart_extension() {
		Subscriptions_Confirmation::register_checkout_fields();
		$errors = [
			self::CONFIRMATION_FIELD => 'You must agree to the subscription terms before proceeding.',
			self::TERMS_FIELD        => 'You must agree to the Terms & Conditions before proceeding.',
		];
		foreach ( $errors as $id => $error ) {
			$field = $GLOBALS['newspack_test_checkout_fields'][ $id ];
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
		Subscriptions_Confirmation::register_cart_extension();
		$this->assertCount( 1, $GLOBALS['newspack_test_endpoint_data'] );
		$registration = $GLOBALS['newspack_test_endpoint_data'][0];
		$this->assertSame( 'cart', $registration['endpoint'] );
		$this->assertSame( 'newspack-consent', $registration['namespace'] );
		$this->assertSame( 'boolean', $registration['schema_callback']()['required']['type'] );
		$this->assertSame( [ 'required' => true ], $registration['data_callback']() );

		$this->set_cart( [ false ] );
		$this->assertSame( [ 'required' => false ], $registration['data_callback']() );

		$GLOBALS['newspack_test_endpoint_data'] = [];
		$this->enable( false, false );
		Subscriptions_Confirmation::register_cart_extension();
		$this->assertSame( [], $GLOBALS['newspack_test_endpoint_data'] );
	}

	/**
	 * Consent depends on a subscription being in the cart.
	 */
	public function test_consent_required_for_subscriptions_only() {
		$this->assertTrue( Subscriptions_Confirmation::is_consent_required() );
		$this->set_cart( [ false, true ] );
		$this->assertTrue( Subscriptions_Confirmation::is_consent_required() );
		$this->set_cart( [ false ] );
		$this->assertFalse( Subscriptions_Confirmation::is_consent_required() );
		$this->set_cart( [] );
		$this->assertFalse( Subscriptions_Confirmation::is_consent_required() );
		$this->set_cart( null );
		$this->assertFalse( Subscriptions_Confirmation::is_consent_required() );
	}

	/**
	 * An order from the modal checkout is exempt. The cart loaded with the full checkout
	 * page after leaving the modal is not, or the page would open without its checkboxes.
	 */
	public function test_modal_checkout_order_is_exempt() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/?modal_checkout=1';
		$this->send( [], [], 'GET', '/wc/store/v1/cart' );
		$this->assertTrue( Subscriptions_Confirmation::is_consent_required() );
		$this->send();
		$this->assertFalse( Subscriptions_Confirmation::is_consent_required() );
	}

	/**
	 * Orders from the checkout form, and orders that name no page, must carry consent.
	 */
	public function test_checkout_form_order_is_not_exempt() {
		$checkout = wc_get_page_permalink( 'checkout' );
		$orders   = [
			'no signal'                      => [ [ 'payment_method' => 'cod' ], [] ],
			'checkout page'                  => [ [ 'payment_method' => 'stripe' ], [ 'Referer' => $checkout ] ],
			'checkout page with a query'     => [ [ 'payment_method' => 'ppcp-gateway' ], [ 'Referer' => $checkout . '?ppcp-continuation-redirect=1' ] ],
			'origin only'                    => [ [ 'payment_method' => 'cod' ], [ 'Referer' => 'https://example.com/' ] ],
			'another site'                   => [ [ 'payment_method' => 'cod' ], [ 'Referer' => 'https://elsewhere.example/cart/' ] ],
			'unticked box on another page'   => [
				[
					'payment_method'    => 'cod',
					'additional_fields' => [ self::CONFIRMATION_FIELD => false ],
				],
				[ 'Referer' => 'https://example.com/join/' ],
			],
			'wallet header, another gateway' => [ [ 'payment_method' => 'cod' ], [ 'X-WCSTRIPE-EXPRESS-CHECKOUT' => 'true' ] ],
		];
		foreach ( $orders as $case => list( $body, $headers ) ) {
			$this->send( $body, $headers );
			$this->assertTrue( Subscriptions_Confirmation::is_consent_required(), $case );
		}
	}

	/**
	 * Express buttons are exempt, on the checkout page too.
	 */
	public function test_express_order_is_exempt() {
		$orders = [
			'Stripe wallet'      => [
				[
					'payment_method'    => 'stripe',
					'additional_fields' => [ self::CONFIRMATION_FIELD => false ],
				],
				[
					'X-WCSTRIPE-EXPRESS-CHECKOUT' => 'true',
					'Referer'                     => wc_get_page_permalink( 'checkout' ),
				],
			],
			'WooPayments wallet' => [ [ 'payment_method' => 'woocommerce_payments' ], [ 'X-WooPayments-Tokenized-Cart' => 'true' ] ],
			'cart page button'   => [ [ 'payment_method' => 'ppcp-gateway' ], [ 'Referer' => 'https://example.com/cart/' ] ],
		];
		foreach ( $orders as $case => list( $body, $headers ) ) {
			$this->send( $body, $headers );
			$this->assertFalse( Subscriptions_Confirmation::is_consent_required(), $case );
			$this->send();
			$this->assertTrue( Subscriptions_Confirmation::is_consent_required(), $case );
		}
	}

	/**
	 * WooPay places the order from its own servers, which can't show the checkboxes.
	 */
	public function test_signed_woopay_order_is_exempt() {
		$session = '\WCPay\WooPay\WooPay_Session';
		if ( ! class_exists( $session ) ) {
			eval( 'namespace WCPay\WooPay; class WooPay_Session { public static $signed = false; public static function has_valid_request_signature() { return self::$signed; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged, MediaWiki.Usage.ForbiddenFunctions.eval -- A class mock defined only in this test's process.
		}
		$session::$signed = false;
		$this->send( [ 'payment_method' => 'woocommerce_payments' ] );
		$this->assertTrue( Subscriptions_Confirmation::is_consent_required() );
		$session::$signed = true;
		$this->send( [ 'payment_method' => 'woocommerce_payments' ] );
		$this->assertFalse( Subscriptions_Confirmation::is_consent_required() );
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
		$response = Subscriptions_Confirmation::uncheck_fields_on_load( new WP_REST_Response( $data ), [], $checkout );
		$this->assertEquals( (object) [ 'other/field' => 'kept' ], $response->get_data()['additional_fields'] );

		$cart     = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$response = Subscriptions_Confirmation::uncheck_fields_on_load( new WP_REST_Response( $data ), [], $cart );
		$this->assertSame( $data, $response->get_data() );
	}

	/**
	 * Field labels carry no markup, because WooCommerce escapes them.
	 */
	public function test_plain_terms_label() {
		$this->assertSame( 'I have read and accept the Terms & Conditions.', Subscriptions_Confirmation::get_terms_confirmation_plain_label() );
		update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_text', 'I accept <em>the terms</em>.' );
		$this->assertSame( 'I accept the terms.', Subscriptions_Confirmation::get_terms_confirmation_plain_label() );
	}

	/**
	 * The terms link joins the text under the Place Order button.
	 */
	public function test_terms_link_is_added() {
		$link  = '<a href="https://example.com/terms/?a=1&#038;b=2" target="_blank">Terms &amp; Conditions</a>';
		$block = [
			'blockName' => 'woocommerce/checkout-actions-block',
			'attrs'     => [
				'showTerms' => true,
				'termsText' => 'Our own text.',
			],
		];

		$result = Subscriptions_Confirmation::add_terms_link( $block );
		$this->assertTrue( $result['attrs']['showTerms'] );
		$this->assertSame( 'Our own text. ' . $link, $result['attrs']['termsText'] );

		$block['attrs'] = [];
		$result         = Subscriptions_Confirmation::add_terms_link( $block );
		$this->assertTrue( $result['attrs']['showTerms'] );
		$this->assertSame( $link, $result['attrs']['termsText'] );
	}

	/**
	 * WooCommerce's default text links the site's terms and privacy pages. Setting our
	 * own text replaces it, so those links are carried over.
	 */
	public function test_terms_link_keeps_default_links() {
		$privacy = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Privacy',
			]
		);
		update_option( 'wp_page_for_privacy_policy', $privacy );
		$text = Subscriptions_Confirmation::add_terms_link(
			[
				'blockName' => 'woocommerce/checkout-actions-block',
				'attrs'     => [ 'showTerms' => true ],
			]
		)['attrs']['termsText'];
		$this->assertStringContainsString( esc_url( get_permalink( $privacy ) ), $text );
		$this->assertStringContainsString( 'https://example.com/terms/', $text );
	}

	/**
	 * Everything else is left alone.
	 */
	public function test_terms_link_leaves_other_blocks() {
		$actions = [
			'blockName' => 'woocommerce/checkout-actions-block',
			'attrs'     => [],
		];
		$other   = [
			'blockName' => 'core/paragraph',
			'attrs'     => [],
		];
		$this->assertSame( $other, Subscriptions_Confirmation::add_terms_link( $other ) );

		$this->set_cart( [ false ] );
		$this->assertSame( $actions, Subscriptions_Confirmation::add_terms_link( $actions ) );

		$this->set_cart( [ true ] );
		$this->enable( true, false );
		$this->assertSame( $actions, Subscriptions_Confirmation::add_terms_link( $actions ) );

		$this->enable( true, true );
		update_option( Reader_Activation::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_url', '' );
		$this->assertSame( $actions, Subscriptions_Confirmation::add_terms_link( $actions ) );
	}
}
