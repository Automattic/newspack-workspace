<?php
/**
 * Tests loading WooCommerce's saved payment methods script on checkout pages.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_Checkout;

require_once __DIR__ . '/../../../mocks/wc-mocks.php';

/**
 * Tests for WooCommerce_Checkout::enqueue_tokenization_script().
 *
 * @group WooCommerce_Checkout
 */
class Newspack_Test_Checkout_Tokenization_Script extends WP_UnitTestCase {
	/**
	 * A gateway double that records calls to tokenization_script().
	 *
	 * @param string $enabled      'yes' or 'no'.
	 * @param bool   $tokenization Whether the gateway supports saved payment methods.
	 * @return object
	 */
	private function make_gateway( $enabled, $tokenization ) {
		return new class( $enabled, $tokenization ) {
			/**
			 * Whether the gateway is turned on.
			 *
			 * @var string
			 */
			public $enabled;

			/**
			 * Whether the gateway supports saved payment methods.
			 *
			 * @var bool
			 */
			private $tokenization;

			/**
			 * How many times tokenization_script() ran.
			 *
			 * @var int
			 */
			public $script_calls = 0;

			/**
			 * Constructor.
			 *
			 * @param string $enabled      'yes' or 'no'.
			 * @param bool   $tokenization Whether the gateway supports saved payment methods.
			 */
			public function __construct( $enabled, $tokenization ) {
				$this->enabled      = $enabled;
				$this->tokenization = $tokenization;
			}

			/**
			 * Whether the gateway supports a feature.
			 *
			 * @param string $feature Feature name.
			 * @return bool
			 */
			public function supports( $feature ) {
				return 'tokenization' === $feature && $this->tokenization;
			}

			/**
			 * Record the call.
			 */
			public function tokenization_script() {
				++$this->script_calls;
			}
		};
	}

	/**
	 * Set the gateways the WC_Payment_Gateways mock returns.
	 *
	 * @param array $gateways Gateways keyed by ID.
	 */
	private function set_gateways( $gateways ) {
		$property = new ReflectionProperty( 'WC_Payment_Gateways', 'gateways' );
		$property->setValue( null, $gateways );
	}

	/**
	 * Restore the mock's default gateways.
	 */
	public function tear_down() {
		$this->set_gateways( [] );
		parent::tear_down();
	}

	/**
	 * The script loads once, through the first enabled gateway that supports saved payment methods.
	 */
	public function test_loads_script_through_first_enabled_tokenization_gateway() {
		$disabled       = $this->make_gateway( 'no', true );
		$no_saved_cards = $this->make_gateway( 'yes', false );
		$stripe         = $this->make_gateway( 'yes', true );
		$other          = $this->make_gateway( 'yes', true );
		$this->set_gateways(
			[
				'disabled' => $disabled,
				'cod'      => $no_saved_cards,
				'stripe'   => $stripe,
				'other'    => $other,
			]
		);

		WooCommerce_Checkout::enqueue_tokenization_script();

		$this->assertSame( 0, $disabled->script_calls );
		$this->assertSame( 0, $no_saved_cards->script_calls );
		$this->assertSame( 1, $stripe->script_calls );
		$this->assertSame( 0, $other->script_calls );
	}

	/**
	 * Without a gateway that supports saved payment methods, nothing loads.
	 */
	public function test_skips_script_without_tokenization_gateway() {
		$gateway = $this->make_gateway( 'yes', false );
		$this->set_gateways( [ 'cod' => $gateway ] );

		WooCommerce_Checkout::enqueue_tokenization_script();

		$this->assertSame( 0, $gateway->script_calls );
	}
}
