<?php
/**
 * Tests the "cover fees" selection on WooCommerce's pages and in the checkout form.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_Cover_Fees;

/**
 * A selection to cover the transaction fee must not add a fee to a page where the reader
 * doesn't see it ticked. The Cart block has no checkbox, and the Checkout block shows
 * its own.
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
				 * Carts of the renewals, as WooCommerce Subscriptions adds them.
				 *
				 * @var array
				 */
				public $recurring_carts = [];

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
				 * Coupon discounts applied to the cart.
				 *
				 * @return array
				 */
				public function get_coupon_discount_totals() {
					return $this->discounts;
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
		WooCommerce_Cover_Fees::prepare_block_page();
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
		$this->assertSame( 5, has_action( 'template_redirect', [ WooCommerce_Cover_Fees::class, 'prepare_block_page' ] ) );
	}

	/**
	 * The Cart block drops the fee.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cart_block_clears_the_selection() {
		$this->stub_woocommerce( 1 );
		$this->open_page( 'cart', '<!-- wp:woocommerce/cart /-->' );
		$this->assert_fee_state( 0, 1 );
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
			$this->open_page( 'cart', '<!-- wp:woocommerce/cart /-->' );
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

	/**
	 * Submit the checkout form.
	 *
	 * @param mixed $selection Fee selection stored when the form is submitted.
	 * @param array $form      Submitted fields.
	 * @param array $discounts Coupon discounts applied to the cart.
	 * @return mixed Fee selection the order is placed with.
	 */
	private function submit_checkout( $selection, array $form, array $discounts = [] ) {
		$this->stub_woocommerce( $selection );
		WC()->cart->discounts             = $discounts;
		$GLOBALS['newspack_test_wc_page'] = 'checkout';
		update_option( 'newspack_donations_allow_covering_fees_donations_only', 0 );
		$_POST = $form;
		WooCommerce_Cover_Fees::persist_submitted_fee_selection();
		$_POST = [];
		return WC()->session->get( WooCommerce_Cover_Fees::CUSTOM_FIELD_NAME );
	}

	/**
	 * The order follows the checkbox the reader submits, whatever another tab stored.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_order_follows_the_submitted_checkbox() {
		$this->assertNotFalse( has_action( 'woocommerce_checkout_process', [ WooCommerce_Cover_Fees::class, 'persist_submitted_fee_selection' ] ) );

		$ticked = [
			'payment_method'                          => 'stripe',
			WooCommerce_Cover_Fees::CUSTOM_FIELD_NAME => '1',
		];
		$this->assertSame( 1, $this->submit_checkout( 0, $ticked ), 'Ticked here, cleared by another tab.' );
		$this->assertSame( 0, $this->submit_checkout( 1, [ 'payment_method' => 'stripe' ] ), 'Not ticked here, ticked in another tab.' );
	}

	/**
	 * No fee applies where the checkbox isn't offered.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_submitted_checkbox_is_ignored_where_it_is_not_offered() {
		$ticked = [
			'payment_method'                          => 'cod',
			WooCommerce_Cover_Fees::CUSTOM_FIELD_NAME => '1',
		];
		$this->assertSame( 0, $this->submit_checkout( 1, $ticked ), 'Payment method without the checkbox' );
		$ticked['payment_method'] = 'stripe';
		$this->assertSame( 0, $this->submit_checkout( 1, $ticked, [ 'SAVE' => 5 ] ), 'Cart with a coupon' );
	}

	/**
	 * Wallet buttons that place the order without the form keep the total the reader approved.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_order_without_the_form_keeps_the_selection() {
		$this->assertSame( 1, $this->submit_checkout( 1, [ 'caller_page' => 'checkout' ] ) );
	}

	/**
	 * The Checkout block starts from what the reader last chose in the form, also when the
	 * payment method selected there has no fee.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_form_choice_is_remembered_apart_from_the_fee() {
		$this->submit_checkout(
			0,
			[
				'payment_method'                          => 'cod',
				WooCommerce_Cover_Fees::CUSTOM_FIELD_NAME => '1',
			]
		);
		$this->assertSame( 1, WC()->session->get( WooCommerce_Cover_Fees::CHOICE_SESSION_KEY ) );
		$this->submit_checkout( 1, [ 'payment_method' => 'stripe' ] );
		$this->assertSame( 0, WC()->session->get( WooCommerce_Cover_Fees::CHOICE_SESSION_KEY ) );
	}

	/**
	 * A renewal's fee is based on what the renewal costs, not on what is due today.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fee_is_based_on_the_cart_being_calculated() {
		update_option( 'newspack_donations_allow_covering_fees_donations_only', 0 );
		$this->stub_woocommerce( 1 );
		$recurring = new class() {
			/**
			 * Fees added to the cart.
			 *
			 * @var array
			 */
			public $fees = [];

			/**
			 * Subtotal.
			 *
			 * @var float
			 */
			public $subtotal = 10.0;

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
		};
		do_action( 'woocommerce_cart_calculate_fees', $recurring );
		$this->assertSame( [ 'Transaction fee (6.1%)' => 0.61 ], $recurring->fees );
	}

	/**
	 * Render the checkbox for a $15 cart.
	 *
	 * @param float[] $recurring_subtotals Subtotals of the renewals.
	 * @return string Text of the label.
	 */
	private function get_form_label( array $recurring_subtotals ) {
		$this->stub_woocommerce( 0 );
		$GLOBALS['newspack_test_wc_page'] = 'checkout';
		update_option( 'newspack_donations_allow_covering_fees_donations_only', 0 );
		foreach ( $recurring_subtotals as $subtotal ) {
			$recurring = $this->getMockBuilder( stdClass::class )->addMethods( [ 'get_subtotal', 'get_subtotal_tax' ] )->getMock();
			$recurring->method( 'get_subtotal' )->willReturn( $subtotal );
			$recurring->method( 'get_subtotal_tax' )->willReturn( 0.0 );
			WC()->cart->recurring_carts[] = $recurring;
		}
		ob_start();
		do_action( 'newspack_blocks_after_payment_fields', 'stripe' );
		return trim( wp_strip_all_tags( ob_get_clean() ) );
	}

	/**
	 * The label names an amount only when today's fee and the renewals' are the same.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_form_label_names_only_an_amount_that_recurs() {
		$this->assertStringContainsString( '0.76', $this->get_form_label( [] ), 'One-time' );
		$this->assertStringContainsString( '0.76', $this->get_form_label( [ 15.0 ] ), 'Same renewal' );

		$label = $this->get_form_label( [ 10.0 ] );
		$this->assertStringStartsWith( 'I’d like to cover the transaction fee so my full donation goes to ', $label );
		$this->assertSame( $label, $this->get_form_label( [ 15.0, 10.0 ] ), 'One of two renewals differs' );

		update_option( 'newspack_donations_allow_covering_fees_label', 'Cover our fees' );
		$this->assertSame( 'Cover our fees', $this->get_form_label( [ 10.0 ] ) );
	}
}
