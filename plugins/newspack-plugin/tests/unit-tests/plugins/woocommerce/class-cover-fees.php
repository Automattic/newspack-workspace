<?php
/**
 * Tests clearing the "cover fees" selection where the reader can't change it.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_Cover_Fees;

/**
 * The checkbox to cover the transaction fee exists only in the checkout form. A selection
 * made there, in the modal for example, must not add a fee to the Checkout or Cart block,
 * where the reader has no way to remove it.
 *
 * WooCommerce isn't loaded in this suite, so each test stubs WC() and the page checks.
 * The stubs run in a separate process because a global WC() would flip the
 * function_exists( 'WC' ) gates for every later test in the run.
 *
 * @group WooCommerce_Cover_Fees
 */
class Newspack_Test_WooCommerce_Cover_Fees extends WP_UnitTestCase {
	/**
	 * Stub WC() with a session and a cart, and the page checks, in this process only.
	 *
	 * @param mixed $selection Stored fee selection.
	 */
	private function stub_woocommerce( $selection ) {
		if ( ! $this->isInIsolation() ) {
			$this->fail( 'stub_woocommerce() may only be called from @runInSeparateProcess tests: defining WC() in the main suite process would flip function_exists( "WC" ) gates for every later test in the run.' );
		}

		// phpcs:disable WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce globals, isolated to a separate test process.
		if ( ! function_exists( 'WC' ) ) {
			/**
			 * Mock WC() function returning a controllable container.
			 *
			 * @return object
			 */
			function WC() {
				global $newspack_test_wc;
				return $newspack_test_wc;
			}
		}
		if ( ! function_exists( 'is_checkout' ) ) {
			/**
			 * Mock is_checkout().
			 *
			 * @return bool
			 */
			function is_checkout() {
				return 'checkout' === $GLOBALS['newspack_test_wc_page'];
			}
		}
		if ( ! function_exists( 'is_cart' ) ) {
			/**
			 * Mock is_cart().
			 *
			 * @return bool
			 */
			function is_cart() {
				return 'cart' === $GLOBALS['newspack_test_wc_page'];
			}
		}
		if ( ! function_exists( 'is_wc_endpoint_url' ) ) {
			/**
			 * Mock is_wc_endpoint_url().
			 *
			 * @return bool
			 */
			function is_wc_endpoint_url() {
				return $GLOBALS['newspack_test_is_endpoint'];
			}
		}
		// phpcs:enable

		$GLOBALS['newspack_test_wc'] = (object) [
			'session' => new class( $selection ) {
				/**
				 * Stored session values.
				 *
				 * @var array
				 */
				public $data;

				/**
				 * Constructor.
				 *
				 * @param mixed $selection Stored fee selection.
				 */
				public function __construct( $selection ) {
					$this->data = [ WooCommerce_Cover_Fees::CUSTOM_FIELD_NAME => $selection ];
				}

				/**
				 * Read a session value.
				 *
				 * @param string $key Key.
				 * @return mixed
				 */
				public function get( $key ) {
					return $this->data[ $key ] ?? null;
				}

				/**
				 * Write a session value.
				 *
				 * @param string $key   Key.
				 * @param mixed  $value Value.
				 */
				public function set( $key, $value ) {
					$this->data[ $key ] = $value;
				}
			},
			'cart'    => new class() {
				/**
				 * Number of recalculations.
				 *
				 * @var int
				 */
				public $calculations = 0;

				/**
				 * Count a recalculation.
				 */
				public function calculate_totals() {
					++$this->calculations;
				}
			},
		];
	}

	/**
	 * Open a page and run the check.
	 *
	 * @param string $wc_page     WooCommerce page: checkout, cart or none.
	 * @param string $content     Page content.
	 * @param bool   $is_endpoint Whether the page is a WooCommerce endpoint.
	 */
	private function open_page( $wc_page, $content, $is_endpoint = false ) {
		$GLOBALS['newspack_test_wc_page']     = $wc_page;
		$GLOBALS['newspack_test_is_endpoint'] = $is_endpoint;
		$GLOBALS['post']                      = self::factory()->post->create_and_get(
			[
				'post_type'    => 'page',
				'post_content' => $content,
			]
		);
		WooCommerce_Cover_Fees::clear_unavailable_selection();
	}

	/**
	 * Assert the stored selection and the number of cart recalculations.
	 *
	 * @param mixed  $selection    Expected selection.
	 * @param int    $calculations Expected recalculations.
	 * @param string $message      Failure message.
	 */
	private function assert_fee_state( $selection, $calculations, $message = '' ) {
		$this->assertSame( $selection, WC()->session->get( WooCommerce_Cover_Fees::CUSTOM_FIELD_NAME ), $message );
		$this->assertSame( $calculations, WC()->cart->calculations, $message );
	}

	/**
	 * The check runs before the page renders.
	 */
	public function test_hook_is_registered() {
		$this->assertSame( 5, has_action( 'template_redirect', [ WooCommerce_Cover_Fees::class, 'clear_unavailable_selection' ] ) );
	}

	/**
	 * The Checkout and Cart blocks drop the fee.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_block_pages_clear_the_selection() {
		foreach ( [ 'checkout', 'cart' ] as $page ) {
			$this->stub_woocommerce( 1 );
			$this->open_page( $page, "<!-- wp:woocommerce/$page /-->" );
			$this->assert_fee_state( 0, 1, $page );
		}
	}

	/**
	 * A cart without the fee isn't recalculated.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_nothing_happens_without_a_selection() {
		foreach ( [ 0, null ] as $selection ) {
			$this->stub_woocommerce( $selection );
			$this->open_page( 'checkout', '<!-- wp:woocommerce/checkout /-->' );
			$this->assert_fee_state( $selection, 0 );
		}
	}

	/**
	 * The selection stays wherever the checkbox can still be changed, and on pages that don't
	 * show the cart.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_selection_is_kept_elsewhere() {
		$this->stub_woocommerce( 1 );

		$this->open_page( 'checkout', '[woocommerce_checkout]' );
		$this->assert_fee_state( 1, 0, 'Shortcode checkout' );

		$this->open_page( 'cart', '[woocommerce_cart]' );
		$this->assert_fee_state( 1, 0, 'Shortcode cart' );

		$this->open_page( 'checkout', '<!-- wp:woocommerce/checkout /-->', true );
		$this->assert_fee_state( 1, 0, 'Order received' );

		$this->open_page( 'none', '<!-- wp:woocommerce/checkout /-->' );
		$this->assert_fee_state( 1, 0, 'Another page' );

		$_REQUEST['modal_checkout'] = '1';
		$this->open_page( 'checkout', '<!-- wp:woocommerce/checkout /-->' );
		$this->assert_fee_state( 1, 0, 'Modal checkout' );
	}
}
