<?php
/**
 * Tests the address rules of a Checkout block opened from My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\WooCommerce_My_Account;

/**
 * Checkout from My Account asks only for the billing fields the publisher collects. The
 * checkout form gets this from its field filters. The Checkout block and the Store API read
 * the country locale instead.
 *
 * WooCommerce isn't loaded in this suite, so each test stubs WC() and the page check. The
 * stubs run in a separate process because a global WC() would flip the
 * function_exists( 'WC' ) gates for every later test in the run.
 *
 * @group My_Account_Address_Locale
 */
class Newspack_Test_My_Account_Address_Locale extends WP_UnitTestCase {
	/**
	 * Address fields the checkout can do without.
	 */
	const OPTIONAL_FIELDS = [ 'address_1', 'city', 'state', 'postcode', 'phone' ];

	/**
	 * Country locale fixture. Brazil has no entry, as many countries in WooCommerce.
	 */
	const LOCALE = [
		'IT' => [
			'state' => [
				'required' => true,
				'label'    => 'Province',
			],
		],
		'US' => [ 'postcode' => [ 'label' => 'ZIP Code' ] ],
	];

	/**
	 * Stub WooCommerce in this process only, and open the checkout from My Account with
	 * only names and email collected.
	 */
	private function open_checkout_from_my_account() {
		if ( ! $this->isInIsolation() ) {
			$this->fail( 'open_checkout_from_my_account() may only be called from @runInSeparateProcess tests: defining WC() in the main suite process would flip function_exists( "WC" ) gates for every later test in the run.' );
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
		if ( ! function_exists( 'is_account_page' ) ) {
			/**
			 * Mock is_account_page(), false unless a test says otherwise.
			 *
			 * @return bool
			 */
			function is_account_page() {
				return $GLOBALS['newspack_test_is_account_page'] ?? false;
			}
		}
		if ( ! function_exists( 'is_checkout' ) ) {
			/**
			 * Mock is_checkout(), false unless a test says otherwise, as in a Store API request.
			 *
			 * @return bool
			 */
			function is_checkout() {
				return $GLOBALS['newspack_test_is_checkout'] ?? false;
			}
		}
		// phpcs:enable

		$GLOBALS['newspack_test_wc'] = (object) [
			'cart'      => new class() {
				/**
				 * Whether the cart holds a product to ship.
				 *
				 * @var bool
				 */
				public $needs_shipping = false;

				/**
				 * Whether the store ships to the billing address only.
				 *
				 * @var bool
				 */
				public $billing_address_only = false;

				/**
				 * Whether the cart needs shipping.
				 *
				 * @return bool
				 */
				public function needs_shipping() {
					return $this->needs_shipping;
				}

				/**
				 * Whether the cart needs a separate shipping address.
				 *
				 * @return bool
				 */
				public function needs_shipping_address() {
					return $this->needs_shipping && ! $this->billing_address_only;
				}
			},
			'countries' => new class() {
				/**
				 * All countries.
				 *
				 * @return array
				 */
				public function get_countries() {
					return [
						'BR' => 'Brazil',
						'IT' => 'Italy',
						'US' => 'United States',
					];
				}
			},
		];

		$_REQUEST['my_account_checkout'] = '1';
		$this->collect_billing_fields( [ 'billing_email', 'billing_first_name', 'billing_last_name' ] );
	}

	/**
	 * Set the billing fields the publisher collects.
	 *
	 * @param string[] $fields Billing field keys.
	 */
	private function collect_billing_fields( array $fields ) {
		remove_all_filters( 'newspack_blocks_donate_billing_fields_keys' );
		add_filter(
			'newspack_blocks_donate_billing_fields_keys',
			function () use ( $fields ) {
				return $fields;
			}
		);
	}

	/**
	 * The locale filter is registered.
	 */
	public function test_hook_is_registered() {
		$this->assertNotFalse( has_filter( 'woocommerce_get_country_locale', [ WooCommerce_My_Account::class, 'relax_address_locale' ] ) );
	}

	/**
	 * Fields that aren't collected are optional in every country, including those without
	 * their own settings, and keep their other settings.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uncollected_fields_are_optional_in_every_country() {
		$this->open_checkout_from_my_account();
		$locale = WooCommerce_My_Account::relax_address_locale( self::LOCALE );

		foreach ( [ 'BR', 'IT', 'US' ] as $country ) {
			foreach ( self::OPTIONAL_FIELDS as $field ) {
				$this->assertFalse( $locale[ $country ][ $field ]['required'], "$country $field" );
			}
		}
		$this->assertSame( 'Province', $locale['IT']['state']['label'] );
		$this->assertSame( 'ZIP Code', $locale['US']['postcode']['label'] );
	}

	/**
	 * A page with the Checkout block is relaxed. The checkout form has its own field filters,
	 * so a page with the shortcode is left alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_only_the_block_page_is_relaxed() {
		$this->open_checkout_from_my_account();
		$GLOBALS['newspack_test_is_checkout'] = true;
		do_action( 'wp' );

		$GLOBALS['post'] = self::factory()->post->create_and_get( [ 'post_content' => '<!-- wp:woocommerce/checkout /-->' ] );
		$locale          = WooCommerce_My_Account::relax_address_locale( self::LOCALE );
		$this->assertFalse( $locale['IT']['state']['required'] );

		$GLOBALS['post'] = self::factory()->post->create_and_get( [ 'post_content' => '[woocommerce_checkout]' ] );
		$this->assertSame( self::LOCALE, WooCommerce_My_Account::relax_address_locale( self::LOCALE ) );
	}

	/**
	 * A field the publisher collects keeps WooCommerce's rule.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_collected_field_is_unchanged() {
		$this->open_checkout_from_my_account();
		$this->collect_billing_fields( [ 'billing_email', 'billing_state' ] );
		$locale = WooCommerce_My_Account::relax_address_locale( self::LOCALE );

		$this->assertTrue( $locale['IT']['state']['required'] );
		$this->assertArrayNotHasKey( 'state', $locale['US'] );
		$this->assertFalse( $locale['US']['city']['required'] );
	}

	/**
	 * WooCommerce's rules stay for any other checkout, and for the account's address pages.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_locale_is_unchanged_elsewhere() {
		$this->open_checkout_from_my_account();
		$this->assertNotSame( self::LOCALE, WooCommerce_My_Account::relax_address_locale( self::LOCALE ), 'Precondition: this checkout is relaxed.' );

		WC()->cart->needs_shipping = true;
		$this->assertSame( self::LOCALE, WooCommerce_My_Account::relax_address_locale( self::LOCALE ), 'Cart to ship' );
		WC()->cart->billing_address_only = true;
		$this->assertSame( self::LOCALE, WooCommerce_My_Account::relax_address_locale( self::LOCALE ), 'Cart to ship to the billing address' );
		WC()->cart->needs_shipping = false;

		$GLOBALS['newspack_test_is_account_page'] = true;
		do_action( 'wp' );
		$this->assertSame( self::LOCALE, WooCommerce_My_Account::relax_address_locale( self::LOCALE ), 'Account page' );
		$GLOBALS['newspack_test_is_account_page'] = false;

		$this->collect_billing_fields( [] );
		$this->assertSame( self::LOCALE, WooCommerce_My_Account::relax_address_locale( self::LOCALE ), 'No billing fields setting' );

		$this->collect_billing_fields( [ 'billing_email' ] );
		unset( $_REQUEST['my_account_checkout'] );
		$this->assertSame( self::LOCALE, WooCommerce_My_Account::relax_address_locale( self::LOCALE ), 'Not from My Account' );
	}
}
