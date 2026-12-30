<?php
/**
 * Tests attribution on orders placed through the WooCommerce Store API.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_Checkout_Attribution;

/**
 * Store API orders must carry the attribution params the checkout was opened with, as
 * orders placed with the checkout form do.
 *
 * WooCommerce isn't loaded in this suite, so each test stubs WC() and the page checks.
 * The stubs run in a separate process because a global WC() would flip the
 * function_exists( 'WC' ) gates for every later test in the run.
 *
 * @group WooCommerce_Checkout_Attribution
 */
class Newspack_Test_WooCommerce_Checkout_Attribution extends WP_UnitTestCase {
	/**
	 * Stub WC() with an empty session, and the page checks, in this process only.
	 */
	private function stub_woocommerce() {
		if ( ! $this->isInIsolation() ) {
			$this->fail( 'stub_woocommerce() may only be called from @runInSeparateProcess tests: defining WC() in the main suite process would flip function_exists( "WC" ) gates for every later test in the run.' );
		}
		require_once __DIR__ . '/../../../mocks/wc-mocks.php';
		$GLOBALS['orders_database'] = [];

		// phpcs:disable WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce globals, isolated to a separate test process.
		if ( ! function_exists( 'WC' ) ) {
			/**
			 * Mock WC() function returning a controllable container.
			 *
			 * @return object
			 */
			function WC() {
				global $newspack_test_wc;
				if ( empty( $newspack_test_wc ) ) {
					$newspack_test_wc = (object) [ 'session' => null ];
				}
				return $newspack_test_wc;
			}
		}
		if ( ! function_exists( 'is_checkout' ) ) {
			/**
			 * Mock is_checkout(), true unless a test says otherwise.
			 *
			 * @return bool
			 */
			function is_checkout() {
				return $GLOBALS['newspack_test_is_checkout'] ?? true;
			}
		}
		if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
			/**
			 * Mock is_wc_endpoint_url() with the endpoint a test sets.
			 *
			 * @param string|false $endpoint Endpoint, or false for any.
			 * @return bool
			 */
			function is_wc_endpoint_url( $endpoint = false ) {
				$current = $GLOBALS['newspack_test_wc_endpoint'] ?? null;
				return false === $endpoint ? null !== $current : $endpoint === $current;
			}
		}
		// phpcs:enable

		WC()->session = new class() {
			/**
			 * Stored session values.
			 *
			 * @var array
			 */
			public $data = [];

			/**
			 * Number of writes.
			 *
			 * @var int
			 */
			public $writes = 0;

			/**
			 * Read a session value.
			 *
			 * @param string $key           Key.
			 * @param mixed  $default_value Value when the key isn't set.
			 * @return mixed
			 */
			public function get( $key, $default_value = null ) {
				return isset( $this->data[ $key ] ) ? maybe_unserialize( $this->data[ $key ] ) : $default_value;
			}

			/**
			 * Write a session value.
			 *
			 * @param string $key   Key.
			 * @param mixed  $value Value.
			 */
			public function set( $key, $value ) {
				++$this->writes;
				$this->data[ $key ] = maybe_serialize( $value );
			}
		};
	}

	/**
	 * Load a page with a query string.
	 *
	 * @param array       $params   Query params.
	 * @param string|null $endpoint WooCommerce endpoint, if any.
	 */
	private function load_checkout( array $params, $endpoint = null ) {
		$_GET                                 = $params;
		$GLOBALS['newspack_test_wc_endpoint'] = $endpoint;
		WooCommerce_Checkout_Attribution::remember_request_params();
	}

	/**
	 * The session value for the attribution params.
	 *
	 * @return array|null
	 */
	private function stored() {
		return WC()->session->get( WooCommerce_Checkout_Attribution::SESSION_KEY );
	}

	/**
	 * Both hooks are registered, the first ahead of WooCommerce's own redirects.
	 */
	public function test_hooks_are_registered() {
		$this->assertSame( 5, has_action( 'template_redirect', [ WooCommerce_Checkout_Attribution::class, 'remember_request_params' ] ) );
		$this->assertNotFalse( has_action( 'woocommerce_store_api_checkout_update_order_from_request', [ WooCommerce_Checkout_Attribution::class, 'add_to_order' ] ) );
	}

	/**
	 * Only the known params are kept, and only when they hold text.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkout_load_stores_known_params() {
		$this->stub_woocommerce();
		$this->load_checkout(
			[
				'utm_source'     => 'newsletter',
				'utm_campaign'   => 'spring',
				'utm_medium'     => [ 'email' ],
				'utm_term'       => '',
				'referer_tags'   => 'climate',
				'modal_checkout' => '1',
			]
		);

		$this->assertSame(
			[
				'referer_tags' => 'climate',
				'utm_source'   => 'newsletter',
				'utm_campaign' => 'spring',
			],
			$this->stored()
		);
	}

	/**
	 * Each checkout load replaces the params of the one before, and an order that is
	 * placed or paid ends them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_params_do_not_outlive_their_checkout() {
		$this->stub_woocommerce();

		$this->load_checkout( [ 'utm_source' => 'newsletter' ] );
		$this->load_checkout( [] );
		$this->assertEmpty( $this->stored() );

		foreach ( [ 'order-received', 'order-pay' ] as $endpoint ) {
			$this->load_checkout( [ 'utm_source' => 'newsletter' ] );
			$this->load_checkout( [ 'utm_source' => 'receipt' ], $endpoint );
			$this->assertEmpty( $this->stored(), $endpoint );
		}
	}

	/**
	 * Other pages, and checkouts with nothing to change, don't touch the session.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_session_is_written_only_when_needed() {
		$this->stub_woocommerce();

		$this->load_checkout( [] );
		$this->assertSame( 0, WC()->session->writes );

		$GLOBALS['newspack_test_is_checkout'] = false;
		$this->load_checkout( [ 'utm_source' => 'newsletter' ] );
		$this->assertSame( 0, WC()->session->writes );

		$GLOBALS['newspack_test_is_checkout'] = true;
		$this->load_checkout( [ 'utm_source' => 'newsletter' ] );
		$this->load_checkout( [ 'utm_source' => 'newsletter' ] );
		$this->assertSame( 1, WC()->session->writes );
	}

	/**
	 * The order gets the same metas as one placed with the checkout form.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stored_params_are_added_to_the_order() {
		$this->stub_woocommerce();
		$this->load_checkout(
			[
				'utm_source'   => 'newsletter',
				'utm_campaign' => 'spring',
				'referer_tags' => 'climate',
			]
		);
		$order = new WC_Order( [ 'status' => 'pending' ] );

		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order );
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order );

		$this->assertSame(
			[
				'referer_tags' => 'climate',
				'utm_source'   => 'newsletter',
				'utm_campaign' => 'spring',
				'utm'          => [
					'source'   => 'newsletter',
					'campaign' => 'spring',
				],
			],
			$order->meta
		);
		$this->assertSame( 0, $order->save_calls, 'WooCommerce saves the order after the hook.' );
	}

	/**
	 * Nothing is written without stored params, or to an existing order being paid.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_order_is_left_alone() {
		$this->stub_woocommerce();
		$order = new WC_Order( [ 'status' => 'pending' ] );

		$this->load_checkout( [] );
		WooCommerce_Checkout_Attribution::add_to_order( $order );
		$this->assertSame( [], $order->meta );

		$this->load_checkout( [ 'utm_source' => 'newsletter' ] );
		$GLOBALS['newspack_test_wc_endpoint'] = 'order-pay';
		WooCommerce_Checkout_Attribution::add_to_order( $order );
		$this->assertSame( [], $order->meta );
	}
}
