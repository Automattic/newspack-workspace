<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ModalCheckoutTest
 *
 * @package Newspack_Blocks
 */

/**
 * Modal checkout.
 */
if ( ! function_exists( 'wcs_is_product_limited_for_user' ) ) {
	/**
	 * Mock WooCommerce Subscriptions product limiting.
	 *
	 * @param object $product Product.
	 * @param int    $user_id User ID.
	 *
	 * @return bool
	 */
	function wcs_is_product_limited_for_user( $product, $user_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce Subscriptions global.
		global $newspack_blocks_test_limited_product_id, $newspack_blocks_test_limited_user_id;

		return (
			$product &&
			method_exists( $product, 'get_id' ) &&
			(int) $product->get_id() === (int) $newspack_blocks_test_limited_product_id &&
			(int) $user_id === (int) $newspack_blocks_test_limited_user_id
		);
	}
}

if ( ! function_exists( 'wcs_get_product_limitation' ) ) {
	/**
	 * Mock WooCommerce Subscriptions product limitation type.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return string
	 */
	function wcs_get_product_limitation( $product_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce Subscriptions global.
		unset( $product_id );
		return 'any';
	}
}

require_once __DIR__ . '/mocks/newspack-plugin-mocks.php';

if ( ! function_exists( 'WC' ) ) {
	/**
	 * Mock WC() function returning a controllable container.
	 *
	 * Defining WC() makes function_exists( 'WC' ) gates pass across the whole
	 * suite, so the container must keep previously-gated paths behaving as if
	 * WooCommerce had no state: no cart and no registered payment gateways.
	 *
	 * @return object
	 */
	function WC() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		global $newspack_blocks_test_wc;
		if ( empty( $newspack_blocks_test_wc ) ) {
			$newspack_blocks_test_wc = new class() {
				/**
				 * Cart double, set by tests.
				 *
				 * @var object|null
				 */
				public $cart = null;

				/**
				 * Session double, set by tests.
				 *
				 * @var object|null
				 */
				public $session = null;

				/**
				 * Customer double, set by tests.
				 *
				 * @var object|null
				 */
				public $customer = null;

				/**
				 * Countries double exposing a US-only states list and an AU:NSW store base.
				 *
				 * @var object
				 */
				public $countries;

				/**
				 * Set up the countries double.
				 */
				public function __construct() {
					$this->countries = new class() {
						/**
						 * Get states for a country.
						 *
						 * @param string $country Country code.
						 *
						 * @return array
						 */
						public function get_states( $country ) {
							return 'US' === $country ? [ 'CA' => 'California' ] : [];
						}

						/**
						 * Get the store base country.
						 *
						 * @return string
						 */
						public function get_base_country() {
							return 'AU';
						}

						/**
						 * Get the store base state.
						 *
						 * @return string
						 */
						public function get_base_state() {
							return 'NSW';
						}

						/**
						 * Get the countries the store sells to.
						 *
						 * @return array
						 */
						public function get_allowed_countries() {
							return [
								'AU' => 'Australia',
								'US' => 'United States',
							];
						}

						/**
						 * Get every country WooCommerce knows, named the way WooCommerce names them.
						 *
						 * @return array
						 */
						public function get_countries() {
							return [
								'AU' => 'Australia',
								'AX' => 'Åland Islands',
								'CW' => 'Cura&ccedil;ao',
								'JP' => 'Japan',
								'US' => 'United States (US)',
							];
						}
					};
				}

				/**
				 * Number of times the checkout double's process_checkout() ran.
				 *
				 * @var int
				 */
				public $process_checkout_calls = 0;
				/**
				 * Mimic WC()->checkout() with a double that records process_checkout() calls.
				 *
				 * @return object
				 */
				public function checkout() {
					$container = $this;
					return new class( $container ) {
						/**
						 * The container to record on.
						 *
						 * @var object
						 */
						private $container;
						/**
						 * Keep the container.
						 *
						 * @param object $container The WC() double.
						 */
						public function __construct( $container ) {
							$this->container = $container;
						}
						/**
						 * Record the call instead of processing a checkout.
						 */
						public function process_checkout() {
							++$this->container->process_checkout_calls;
						}
					};
				}
				/**
				 * Mimic WC()->payment_gateways() with no registered gateways.
				 *
				 * @return object
				 */
				public function payment_gateways() {
					return new class() {
						/**
						 * Get registered gateways.
						 *
						 * @return array
						 */
						public function payment_gateways() {
							return [];
						}
					};
				}
			};
		}
		return $newspack_blocks_test_wc;
	}
}

if ( ! class_exists( 'WC_Validation' ) ) {
	/**
	 * Mock WooCommerce postcode validation.
	 */
	class WC_Validation {
		/**
		 * Mock postcode check: only the literal "INVALID" fails.
		 *
		 * @param string $postcode Postcode.
		 * @param string $country  Country code.
		 *
		 * @return bool
		 */
		public static function is_postcode( $postcode, $country ) {
			unset( $country );
			return 'INVALID' !== $postcode;
		}
	}
}

if ( ! function_exists( 'wc_nocache_headers' ) ) {
	/**
	 * Mock WooCommerce nocache headers as a no-op.
	 */
	function wc_nocache_headers() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
	}
}
if ( ! function_exists( 'wc_get_cart_url' ) ) {
	/**
	 * Mock WooCommerce cart URL.
	 *
	 * @return string
	 */
	function wc_get_cart_url() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		return home_url( '/cart/' );
	}
}
if ( ! function_exists( 'wc_maybe_define_constant' ) ) {
	/**
	 * Mock WooCommerce constant helper.
	 *
	 * @param string $name  Constant name.
	 * @param mixed  $value Constant value.
	 */
	function wc_maybe_define_constant( $name, $value ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		if ( ! defined( $name ) ) {
			define( $name, $value );
		}
	}
}
if ( ! function_exists( 'wc_get_checkout_url' ) ) {
	/**
	 * Mock WooCommerce checkout URL helper.
	 *
	 * @return string
	 */
	function wc_get_checkout_url() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		return 'https://example.com/checkout/';
	}
}

if ( ! function_exists( 'wc_coupons_enabled' ) ) {
	/**
	 * Mock WooCommerce coupons-enabled flag. Defaults to enabled; a test can
	 * force it off via the $newspack_blocks_test_coupons_enabled global.
	 *
	 * @return bool
	 */
	function wc_coupons_enabled() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		global $newspack_blocks_test_coupons_enabled;
		return null === $newspack_blocks_test_coupons_enabled ? true : (bool) $newspack_blocks_test_coupons_enabled;
	}
}

if ( ! function_exists( 'wc_format_coupon_code' ) ) {
	/**
	 * Mock WooCommerce coupon code formatter (lowercase + trim, as core does).
	 *
	 * @param string $code Coupon code.
	 *
	 * @return string
	 */
	function wc_format_coupon_code( $code ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		return strtolower( trim( (string) $code ) );
	}
}

if ( ! function_exists( 'wc_add_notice' ) ) {
	/**
	 * Mock WooCommerce notice queue: record notices in a global.
	 *
	 * @param string $message     Notice message.
	 * @param string $notice_type Notice type.
	 *
	 * @return void
	 */
	function wc_add_notice( $message, $notice_type = 'success' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		global $newspack_blocks_test_notices;
		if ( ! is_array( $newspack_blocks_test_notices ) ) {
			$newspack_blocks_test_notices = [];
		}
		$newspack_blocks_test_notices[] = [
			'message' => $message,
			'type'    => $notice_type,
		];
	}
}

if ( ! function_exists( 'wc_clear_notices' ) ) {
	/**
	 * Mock WooCommerce notice clearing: empty the queue and count the calls so
	 * tests can assert the auto-apply cleared the success notice.
	 *
	 * @return void
	 */
	function wc_clear_notices() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		global $newspack_blocks_test_notices, $newspack_blocks_test_cleared_notices_count;
		$newspack_blocks_test_notices               = [];
		$newspack_blocks_test_cleared_notices_count = (int) $newspack_blocks_test_cleared_notices_count + 1;
	}
}

if ( ! function_exists( 'wc_get_notices' ) ) {
	/**
	 * Mock WooCommerce notice reading: return the recorded notices of one type in
	 * WooCommerce's own shape, where each entry carries a `notice` key.
	 *
	 * @param string $notice_type Notice type.
	 *
	 * @return array
	 */
	function wc_get_notices( $notice_type = '' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global.
		global $newspack_blocks_test_notices;
		$notices = is_array( $newspack_blocks_test_notices ) ? $newspack_blocks_test_notices : [];
		$matched = [];
		foreach ( $notices as $notice ) {
			if ( $notice_type && $notice['type'] !== $notice_type ) {
				continue;
			}
			$matched[] = [
				'notice' => $notice['message'],
				'data'   => [],
			];
		}
		return $matched;
	}
}

if ( ! class_exists( 'WC_Coupon' ) ) {
	/**
	 * Minimal WooCommerce coupon stub carrying its code.
	 */
	class WC_Coupon {
		/**
		 * Coupon code.
		 *
		 * @var string
		 */
		private $code;

		/**
		 * Constructor.
		 *
		 * @param string $code Coupon code.
		 */
		public function __construct( $code = '' ) {
			$this->code = $code;
		}

		/**
		 * Get the coupon code.
		 *
		 * @return string
		 */
		public function get_code() {
			return $this->code;
		}
	}
}

if ( ! class_exists( 'WC_Discounts' ) ) {
	/**
	 * Minimal WooCommerce discounts stub. A coupon is valid only when its code
	 * is in the test-configured valid list; otherwise a WP_Error is returned,
	 * matching WC_Discounts::is_coupon_valid().
	 */
	class WC_Discounts {
		/**
		 * Constructor.
		 *
		 * @param mixed $cart Cart (unused by the stub).
		 */
		public function __construct( $cart = null ) {
			unset( $cart );
		}

		/**
		 * Whether a coupon is valid.
		 *
		 * @param WC_Coupon $coupon Coupon.
		 *
		 * @return bool|WP_Error
		 */
		public function is_coupon_valid( $coupon ) {
			global $newspack_blocks_test_valid_coupons;
			$valid = is_array( $newspack_blocks_test_valid_coupons ) ? $newspack_blocks_test_valid_coupons : [];
			if ( in_array( $coupon->get_code(), $valid, true ) ) {
				return true;
			}
			return new WP_Error( 'invalid_coupon', 'Invalid coupon.' );
		}
	}
}

// `WC_Cart` and `WC_Product` are stubbed by tests/test-modal-checkout-data.php,
// which PHPUnit loads first (it sorts ahead of this file). Guarding the subclass
// on the parent's existence keeps this file from fataling at load time if that
// ever stops being true; the tests that need it skip instead.
if ( class_exists( 'WC_Cart' ) && ! class_exists( 'Newspack_Blocks_Test_Mutable_Cart' ) ) {
	/**
	 * A cart double that actually mutates, for the empty-and-re-add round trip
	 * Modal_Checkout::update_cart_quantity() performs. Extends the WC_Cart stub so
	 * Checkout_Data::get_checkout_data()'s `instanceof \WC_Cart` branch is reached.
	 */
	class Newspack_Blocks_Test_Mutable_Cart extends WC_Cart {
		/**
		 * Cart contents, keyed by cart item key.
		 *
		 * @var array
		 */
		public $contents = [];

		/**
		 * Applied coupon codes.
		 *
		 * @var string[]
		 */
		public $applied = [];

		/**
		 * Quantities add_to_cart() should reject, as an add-to-cart guard would.
		 *
		 * @var int[]
		 */
		public $rejected_quantities = [];

		/**
		 * Counter behind the generated cart item keys.
		 *
		 * @var int
		 */
		private $key_count = 0;

		/**
		 * Constructor.
		 *
		 * @param array $contents Initial cart contents, keyed by cart item key.
		 */
		public function __construct( $contents = [] ) {
			parent::__construct( $contents );
			$this->contents = $contents;
		}

		/**
		 * Get the cart contents.
		 *
		 * @return array
		 */
		public function get_cart() {
			return $this->contents;
		}

		/**
		 * Get a single cart item.
		 *
		 * @param string $key Cart item key.
		 *
		 * @return array|false
		 */
		public function get_cart_item( $key ) {
			return isset( $this->contents[ $key ] ) ? $this->contents[ $key ] : false;
		}

		/**
		 * Empty the cart.
		 */
		public function empty_cart() {
			$this->contents = [];
			// Real WC_Cart::empty_cart() drops applied coupons too, and the code under
			// test re-applies them afterwards.
			$this->applied = [];
		}

		/**
		 * Add an item, or reject it the way a guard-thrown exception makes
		 * WC_Cart::add_to_cart() do: queue an error notice and return false.
		 *
		 * @param int   $product_id     Product ID.
		 * @param int   $quantity       Quantity.
		 * @param int   $variation_id   Variation ID.
		 * @param array $variation      Variation attributes.
		 * @param array $cart_item_data Cart item data.
		 *
		 * @return string|false Cart item key, or false when rejected.
		 */
		public function add_to_cart( $product_id, $quantity = 1, $variation_id = 0, $variation = [], $cart_item_data = [] ) {
			unset( $variation );
			if ( in_array( (int) $quantity, $this->rejected_quantities, true ) ) {
				wc_add_notice( 'Choose at least 2 seats.', 'error' );
				return false;
			}
			$key                    = 'item_' . ++$this->key_count;
			$this->contents[ $key ] = array_merge(
				$cart_item_data,
				[
					'product_id'   => (int) $product_id,
					'variation_id' => (int) $variation_id,
					'quantity'     => (int) $quantity,
					'data'         => new WC_Product( (int) $product_id, 'simple', [], '10', 'Product ' . (int) $product_id ),
				]
			);
			return $key;
		}

		/**
		 * Get the applied coupon codes.
		 *
		 * @return string[]
		 */
		public function get_applied_coupons() {
			return $this->applied;
		}

		/**
		 * Apply a coupon.
		 *
		 * @param string $code Coupon code.
		 *
		 * @return bool
		 */
		public function apply_coupon( $code ) {
			$this->applied[] = $code;
			return true;
		}
	}
}

if ( ! class_exists( 'WC_Subscriptions_Cart' ) ) {
	/**
	 * Double for the WooCommerce Subscriptions cart helper, so a test can say whether the
	 * current cart holds a subscription. Set the static before the call, reset in tear_down.
	 */
	class WC_Subscriptions_Cart { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WooCommerce Subscriptions global.
		/**
		 * What cart_contains_subscription() returns.
		 *
		 * @var bool
		 */
		public static $contains = false;

		/**
		 * Whether the cart holds a subscription product.
		 *
		 * @return bool
		 */
		public static function cart_contains_subscription() {
			return self::$contains;
		}
	}
}

class ModalCheckoutTest extends WP_UnitTestCase_Blocks { // phpcs:ignore
	/**
	 * Reset coupon/notice test state to deterministic defaults before each test.
	 */
	public function set_up() {
		parent::set_up();
		global $newspack_blocks_test_notices, $newspack_blocks_test_cleared_notices_count, $newspack_blocks_test_valid_coupons, $newspack_blocks_test_coupons_enabled;
		$newspack_blocks_test_notices               = [];
		$newspack_blocks_test_cleared_notices_count = 0;
		$newspack_blocks_test_valid_coupons         = [];
		$newspack_blocks_test_coupons_enabled       = null;
	}

	/**
	 * Clean up request data.
	 */
	public function tear_down() {
		global $newspack_blocks_test_limited_product_id, $newspack_blocks_test_limited_user_id, $newspack_blocks_test_wc, $newspack_blocks_test_notices, $newspack_blocks_test_cleared_notices_count, $newspack_blocks_test_valid_coupons, $newspack_blocks_test_coupons_enabled;
		$newspack_blocks_test_limited_product_id    = null;
		$newspack_blocks_test_limited_user_id       = null;
		$newspack_blocks_test_wc                    = null;
		$newspack_blocks_test_notices               = [];
		$newspack_blocks_test_cleared_notices_count = 0;
		$newspack_blocks_test_valid_coupons         = [];
		$newspack_blocks_test_coupons_enabled       = null;
		if ( property_exists( \Newspack\WooCommerce_My_Account::class, 'is_from_my_account' ) ) {
			\Newspack\WooCommerce_My_Account::$is_from_my_account = false;
		}
		$session_before_validation = new \ReflectionProperty( \Newspack_Blocks\Modal_Checkout::class, 'session_before_validation' );
		$session_before_validation->setAccessible( true );
		$session_before_validation->setValue( null, null );
		remove_all_filters( 'woocommerce_cart_item_removed_message' );
		remove_all_filters( 'newspack_blocks_donate_billing_fields_keys' );
		remove_all_filters( 'newspack_blocks_modal_checkout_quantity_field' );
		remove_all_filters( 'newspack_blocks_modal_checkout_quantity' );
		// skip_account_creation() adds this at priority 9999; drop it so it never leaks
		// into a later test's checkout.
		remove_all_filters( 'woocommerce_checkout_registration_required' );
		\WC_Subscriptions_Cart::$contains = false;
		unset(
			$_SERVER['HTTP_X_NEWSPACK_CART_SETUP'],
			$_POST['billing_email'],
			$_POST['post_data'],
			$_POST['express_payment_type'],
			$_POST['quantity'],
			$_POST['is_validation_only'],
			$_POST['newspack_blocks_checkout_action'],
			$_POST['newspack_checkout_nonce'],
			$_POST['woocommerce_checkout_update_totals'],
			$_GET['quantity'],
			$_REQUEST['modal_checkout'],
			$_REQUEST['post_data'],
			$_REQUEST['quantity'],
			$_REQUEST['woocommerce-process-checkout-nonce'],
			$_SERVER['HTTP_REFERER']
		);
		$this->reset_validation_only_request();
		if ( isset( $GLOBALS['wp'] ) ) {
			unset( $GLOBALS['wp']->query_vars['rest_route'] );
		}
		parent::tear_down();
	}

	/**
	 * A requested quantity, once a plugin has claimed the product's quantity rules.
	 *
	 * @return array<string,array{0:?string,1:int}>
	 */
	public function requested_quantity_provider() {
		return [
			'absent'   => [ null, 1 ],
			'zero'     => [ '0', 1 ],
			// (int), not absint(): absint() takes the absolute value, so ?quantity=-5
			// would become 5 rather than flooring at 1 like any other out-of-range ask.
			'negative' => [ '-5', 1 ],
			'in range' => [ '7', 7 ],
		];
	}

	/**
	 * @dataProvider requested_quantity_provider
	 *
	 * @param string|null $requested The quantity in the request, or null for none.
	 * @param int         $expected  The quantity the checkout will use.
	 */
	public function test_requested_quantity_is_floored_at_one( $requested, $expected ) {
		$this->vouch_for_requested_quantity();
		if ( null === $requested ) {
			unset( $_GET['quantity'], $_REQUEST['quantity'] );
		} else {
			$_GET['quantity']     = $requested;
			$_REQUEST['quantity'] = $requested;
		}

		$this->assertSame( $expected, \Newspack_Blocks\Modal_Checkout::get_requested_quantity( 920 ) );

		unset( $_GET['quantity'], $_REQUEST['quantity'] );
	}

	/**
	 * `newspack_checkout=1` needs no nonce, so a quantity in the request is the
	 * caller's claim and nothing more. Without a plugin vouching for it, a crafted
	 * link would otherwise multiply what the reader pays.
	 */
	public function test_requested_quantity_is_one_when_nobody_vouches_for_it() {
		$_GET['quantity']     = '250';
		$_REQUEST['quantity'] = '250';

		$this->assertSame( 1, \Newspack_Blocks\Modal_Checkout::get_requested_quantity( 920 ) );

		unset( $_GET['quantity'], $_REQUEST['quantity'] );
	}

	/**
	 * Set serialized checkout data in the request.
	 *
	 * @param string $post_data Serialized checkout data.
	 */
	private function set_serialized_post_data( $post_data ) {
		$_POST['post_data']    = $post_data;
		$_REQUEST['post_data'] = $post_data;
	}

	/**
	 * It finds users from a top-level billing email field.
	 */
	public function test_get_user_id_from_email_reads_top_level_billing_email() {
		$user_id = self::factory()->user->create(
			[
				'user_email' => 'repeat@example.com',
			]
		);

		$_POST['billing_email'] = 'repeat@example.com';

		$this->assertSame( $user_id, \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * It finds users from WooCommerce's serialized order review post_data.
	 */
	public function test_get_user_id_from_email_reads_serialized_post_data() {
		$user_id = self::factory()->user->create(
			[
				'user_email' => 'repeat@example.com',
			]
		);

		$this->set_serialized_post_data( 'billing_first_name=Repeat&billing_email=repeat%40example.com&modal_checkout=1' );

		$this->assertSame( $user_id, \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * It preserves plus-addresses in WooCommerce's serialized order review post_data.
	 */
	public function test_get_user_id_from_email_reads_plus_address_from_serialized_post_data() {
		$user_id = self::factory()->user->create(
			[
				'user_email' => 'admin+donationsrecaptcha@example.com',
			]
		);

		$this->set_serialized_post_data( 'billing_first_name=Repeat&billing_email=admin%2Bdonationsrecaptcha%40example.com&modal_checkout=1' );

		$this->assertSame( $user_id, \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * It prefers a top-level billing email over serialized post_data.
	 */
	public function test_get_user_id_from_email_prefers_top_level_billing_email() {
		$top_level_user_id = self::factory()->user->create(
			[
				'user_email' => 'top-level@example.com',
			]
		);
		self::factory()->user->create(
			[
				'user_email' => 'serialized@example.com',
			]
		);

		$_POST['billing_email'] = 'top-level@example.com';
		$this->set_serialized_post_data( 'billing_first_name=Repeat&billing_email=serialized%40example.com&modal_checkout=1' );

		$this->assertSame( $top_level_user_id, \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * It returns false when no billing email is present.
	 */
	public function test_get_user_id_from_email_returns_false_without_email() {
		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * It returns false when serialized post_data has no billing email.
	 */
	public function test_get_user_id_from_email_returns_false_for_post_data_without_billing_email() {
		$this->set_serialized_post_data( 'billing_first_name=Repeat&modal_checkout=1' );

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * It ignores non-string request data.
	 */
	public function test_get_user_id_from_email_ignores_non_string_request_data() {
		$_POST['billing_email'] = [ 'repeat@example.com' ];
		$_POST['post_data']     = [ 'billing_email=repeat%40example.com&modal_checkout=1' ];

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * Unknown emails should not resolve to a user.
	 */
	public function test_get_user_id_from_email_returns_false_for_unknown_email() {
		$this->set_serialized_post_data( 'billing_first_name=New&billing_email=fresh%40example.com&modal_checkout=1' );

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::get_user_id_from_email() );
	}

	/**
	 * A logged-out checkout stays a guest order even when its billing email belongs
	 * to an account.
	 */
	public function test_associate_existing_user_does_not_adopt_account_for_logged_out_request() {
		self::factory()->user->create(
			[
				'user_email' => 'repeat@example.com',
			]
		);
		wp_set_current_user( 0 );
		$this->set_serialized_post_data( 'billing_first_name=Repeat&billing_email=repeat%40example.com&modal_checkout=1' );

		$this->assertSame( 0, \Newspack_Blocks\Modal_Checkout::associate_existing_user( 0 ) );
	}

	/**
	 * A signed-in reader's order stays on their own account, whatever billing email
	 * they enter.
	 */
	public function test_associate_existing_user_does_not_rebind_to_a_different_account() {
		$signed_in = self::factory()->user->create(
			[
				'user_email' => 'signed-in@example.com',
			]
		);
		self::factory()->user->create(
			[
				'user_email' => 'someone-else@example.com',
			]
		);
		wp_set_current_user( $signed_in );
		$this->set_serialized_post_data( 'billing_first_name=Other&billing_email=someone-else%40example.com&modal_checkout=1' );

		$this->assertSame( $signed_in, \Newspack_Blocks\Modal_Checkout::associate_existing_user( $signed_in ) );
	}

	/**
	 * It does not associate standard checkout requests with users from serialized post_data.
	 */
	public function test_associate_existing_user_ignores_serialized_post_data_outside_modal_checkout() {
		self::factory()->user->create(
			[
				'user_email' => 'repeat@example.com',
			]
		);

		$this->set_serialized_post_data( 'billing_first_name=Repeat&billing_email=repeat%40example.com' );

		$this->assertSame( 123, \Newspack_Blocks\Modal_Checkout::associate_existing_user( 123 ) );
	}

	/**
	 * It keeps the current customer ID when serialized post_data has a fresh email.
	 */
	public function test_associate_existing_user_keeps_customer_id_for_fresh_email() {
		$this->set_serialized_post_data( 'billing_first_name=New&billing_email=fresh%40example.com&modal_checkout=1' );

		$this->assertSame( 123, \Newspack_Blocks\Modal_Checkout::associate_existing_user( 123 ) );
	}

	/**
	 * It resolves subscription limits from serialized post_data outside modal checkout.
	 */
	public function test_subscriptions_product_limited_for_user_resolves_serialized_post_data_outside_modal_checkout() {
		global $newspack_blocks_test_limited_product_id, $newspack_blocks_test_limited_user_id;

		$user_id = self::factory()->user->create(
			[
				'user_email' => 'repeat@example.com',
			]
		);
		$product = new class() {
			/**
			 * Get product ID.
			 *
			 * @return int
			 */
			public function get_id() {
				return 123;
			}
		};

		$newspack_blocks_test_limited_product_id = 123;
		$newspack_blocks_test_limited_user_id    = $user_id;
		$this->set_serialized_post_data( 'billing_first_name=Repeat&billing_email=repeat%40example.com' );

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::subscriptions_product_limited_for_user( false, $product, 0 ) );
	}

	/**
	 * Set WC()->cart to a cart double with a controllable needs_shipping_address().
	 *
	 * @param bool $needs_shipping Whether the cart needs a shipping address.
	 */
	private function set_mock_checkout_cart( $needs_shipping = false ) {
		WC()->cart = new class( $needs_shipping ) {
			/**
			 * Whether the cart needs a shipping address.
			 *
			 * @var bool
			 */
			private $needs_shipping;

			/**
			 * Constructor.
			 *
			 * @param bool $needs_shipping Whether the cart needs a shipping address.
			 */
			public function __construct( $needs_shipping ) {
				$this->needs_shipping = $needs_shipping;
			}

			/**
			 * Whether the cart needs a shipping address.
			 *
			 * @return bool
			 */
			public function needs_shipping_address() {
				return $this->needs_shipping;
			}
		};
	}

	/**
	 * Configure the billing fields returned by the config filter.
	 *
	 * @param string[] $billing_fields Billing field keys.
	 */
	private function set_configured_billing_fields( $billing_fields ) {
		add_filter(
			'newspack_blocks_donate_billing_fields_keys',
			function() use ( $billing_fields ) {
				return $billing_fields;
			}
		);
	}

	/**
	 * Mark the current request as a modal checkout request.
	 */
	private function set_modal_checkout_request() {
		$_REQUEST['modal_checkout'] = '1';
	}

	/**
	 * Set a referer pointing at the modal checkout iframe, as express checkout
	 * Store API requests carry.
	 */
	private function set_modal_checkout_referer() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/?modal_checkout=1';
	}

	/**
	 * Checkout fields fixture resembling the WooCommerce default structure.
	 *
	 * @return array
	 */
	private function get_checkout_fields_fixture() {
		return [
			'billing'  => [
				'billing_first_name' => [ 'label' => 'First name' ],
				'billing_last_name'  => [ 'label' => 'Last name' ],
				'billing_country'    => [ 'label' => 'Country' ],
				'billing_state'      => [ 'label' => 'State' ],
				'billing_phone'      => [ 'label' => 'Phone' ],
				'billing_email'      => [ 'label' => 'Email' ],
			],
			'shipping' => [
				'shipping_first_name' => [ 'label' => 'First name' ],
			],
			'order'    => [
				'order_comments' => [ 'label' => 'Order notes' ],
			],
		];
	}

	/**
	 * Configured-off billing fields are removed on modal checkout requests.
	 */
	public function test_checkout_fields_removes_configured_off_fields_on_modal_requests() {
		$this->set_modal_checkout_request();
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$fields = \Newspack_Blocks\Modal_Checkout::woocommerce_checkout_fields( $this->get_checkout_fields_fixture() );

		$this->assertSame(
			[ 'billing_first_name', 'billing_email' ],
			array_keys( $fields['billing'] ),
			'Billing fields not in the configured list should be removed.'
		);
		$this->assertArrayHasKey(
			'shipping_first_name',
			$fields['shipping'],
			'Shipping fields should be untouched.'
		);
	}

	/**
	 * Hooks that carry the wallet button params.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function express_checkout_hook_provider() {
		return [
			'Stripe'      => [ 'wc_stripe_express_checkout_params' ],
			'WooPayments'      => [ 'wcpay_express_checkout_js_params' ],
		];
	}

	/**
	 * Wallet buttons take the Newspack UI button radius on modal checkout requests.
	 *
	 * @dataProvider express_checkout_hook_provider
	 *
	 * @param string $hook Filter name.
	 */
	public function test_express_checkout_button_radius_on_modal_checkout( $hook ) {
		$_REQUEST['modal_checkout'] = '1';
		$params                     = apply_filters( $hook, [ 'button' => [ 'radius' => '4', 'height' => '48' ] ] );

		$this->assertSame( 8, $params['button']['radius'] );
		$this->assertSame( '48', $params['button']['height'] );
	}

	/**
	 * A missing or non-array button param still receives the radius.
	 *
	 * @dataProvider express_checkout_hook_provider
	 *
	 * @param string $hook Filter name.
	 */
	public function test_express_checkout_button_radius_handles_odd_shapes( $hook ) {
		$_REQUEST['modal_checkout'] = '1';
		$missing                    = apply_filters( $hook, [ 'foo' => 'bar' ] );
		$odd                        = apply_filters( $hook, [ 'button' => 'x' ] );

		$this->assertSame( 8, $missing['button']['radius'] );
		$this->assertSame( 'bar', $missing['foo'] );
		$this->assertSame( 8, $odd['button']['radius'] );
	}

	/**
	 * Non-array params are returned untouched. Called directly: the hooks always pass arrays.
	 */
	public function test_express_checkout_button_radius_returns_non_array_untouched() {
		$_REQUEST['modal_checkout'] = '1';
		$this->assertNull( \Newspack_Blocks\Modal_Checkout::set_express_checkout_button_radius( null ) );
	}

	/**
	 * Regular checkout pages keep the gateway's radius.
	 *
	 * @dataProvider express_checkout_hook_provider
	 *
	 * @param string $hook Filter name.
	 */
	public function test_express_checkout_button_radius_noop_outside_modal_checkout( $hook ) {
		$params = [ 'button' => [ 'radius' => '4' ] ];
		$this->assertSame( $params, apply_filters( $hook, $params ) );
	}

	/**
	 * Standard (non-modal) Woo checkouts keep the stock field set, by design:
	 * publisher flows that predate Audience Management must not change.
	 */
	public function test_checkout_fields_noop_on_standard_checkout() {
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$fields = $this->get_checkout_fields_fixture();

		$this->assertSame(
			$fields,
			\Newspack_Blocks\Modal_Checkout::woocommerce_checkout_fields( $fields ),
			'Fields should be unchanged on standard checkout requests.'
		);
	}

	/**
	 * With no custom billing fields configured, checkout fields are unchanged.
	 */
	public function test_checkout_fields_noop_when_no_fields_configured() {
		$this->set_modal_checkout_request();
		$this->set_mock_checkout_cart();

		$fields = $this->get_checkout_fields_fixture();

		$this->assertSame(
			$fields,
			\Newspack_Blocks\Modal_Checkout::woocommerce_checkout_fields( $fields ),
			'Fields should be unchanged when no custom billing fields are configured.'
		);
	}

	/**
	 * Carts that need a shipping address keep the full field set.
	 */
	public function test_checkout_fields_noop_when_cart_needs_shipping() {
		$this->set_modal_checkout_request();
		$this->set_mock_checkout_cart( true );
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$fields = $this->get_checkout_fields_fixture();

		$this->assertSame(
			$fields,
			\Newspack_Blocks\Modal_Checkout::woocommerce_checkout_fields( $fields ),
			'Fields should be unchanged when the cart needs a shipping address.'
		);
	}

	/**
	 * Contexts without a cart keep the full field set.
	 */
	public function test_checkout_fields_noop_when_cart_unavailable() {
		$this->set_modal_checkout_request();
		WC()->cart = null;
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$fields = $this->get_checkout_fields_fixture();

		$this->assertSame(
			$fields,
			\Newspack_Blocks\Modal_Checkout::woocommerce_checkout_fields( $fields ),
			'Fields should be unchanged when no cart is available.'
		);
	}

	/**
	 * My Account checkouts keep the full field set (they relax required flags
	 * instead of removing fields).
	 */
	public function test_checkout_fields_noop_for_my_account_checkout() {
		if ( ! property_exists( \Newspack\WooCommerce_My_Account::class, 'is_from_my_account' ) ) {
			$this->markTestSkipped( 'The WooCommerce_My_Account mock is not in use.' );
		}

		$this->set_modal_checkout_request();
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );
		\Newspack\WooCommerce_My_Account::$is_from_my_account = true;

		$fields = $this->get_checkout_fields_fixture();

		$this->assertSame(
			$fields,
			\Newspack_Blocks\Modal_Checkout::woocommerce_checkout_fields( $fields ),
			'Fields should be unchanged for My Account checkouts.'
		);
	}

	/**
	 * The billing phone field gets the form-row-last class when configured.
	 */
	public function test_checkout_fields_billing_phone_gets_form_row_last_class() {
		$this->set_modal_checkout_request();
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email', 'billing_phone' ] );

		$fields = \Newspack_Blocks\Modal_Checkout::woocommerce_checkout_fields( $this->get_checkout_fields_fixture() );

		$this->assertSame(
			'form-row-last',
			$fields['billing']['billing_phone']['class'],
			'The billing phone field should get the form-row-last class.'
		);
	}

	/**
	 * Build a Store API checkout request with the given billing address.
	 *
	 * @param array $billing_address Billing address.
	 *
	 * @return WP_REST_Request
	 */
	private function get_store_api_checkout_request( $billing_address ) {
		$this->set_modal_checkout_referer();

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param( 'billing_address', $billing_address );

		return $request;
	}

	/**
	 * An invalid state is scrubbed from Store API checkout requests when the
	 * state field is configured off.
	 */
	public function test_store_api_scrub_drops_invalid_state_when_configured_off() {
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$request = $this->get_store_api_checkout_request(
			[
				'country'  => 'US',
				'state'    => 'REMUERA',
				'postcode' => '94043',
			]
		);

		\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

		$address = $request->get_param( 'billing_address' );

		$this->assertSame( '', $address['state'], 'An invalid state should be scrubbed.' );
		$this->assertSame( '94043', $address['postcode'], 'A valid postcode should be kept.' );
	}

	/**
	 * Valid state values pass through untouched, whether provided as a code or
	 * a name.
	 */
	public function test_store_api_scrub_keeps_valid_state_values() {
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		foreach ( [ 'CA', 'ca', 'California' ] as $state ) {
			$request = $this->get_store_api_checkout_request(
				[
					'country' => 'US',
					'state'   => $state,
				]
			);

			\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

			$this->assertSame(
				$state,
				$request->get_param( 'billing_address' )['state'],
				"A valid state value ({$state}) should be left untouched."
			);
		}
	}

	/**
	 * An invalid postcode is scrubbed when the postcode field is configured off.
	 */
	public function test_store_api_scrub_drops_invalid_postcode_when_configured_off() {
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$request = $this->get_store_api_checkout_request(
			[
				'country'  => 'US',
				'postcode' => 'INVALID',
			]
		);

		\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

		$this->assertSame( '', $request->get_param( 'billing_address' )['postcode'], 'An invalid postcode should be scrubbed.' );
	}

	/**
	 * Nothing is scrubbed when the fields are part of the configured list.
	 */
	public function test_store_api_scrub_noop_when_fields_configured_on() {
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email', 'billing_state', 'billing_postcode' ] );

		$address = [
			'country'  => 'US',
			'state'    => 'REMUERA',
			'postcode' => 'INVALID',
		];
		$request = $this->get_store_api_checkout_request( $address );

		\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

		$this->assertSame( $address, $request->get_param( 'billing_address' ), 'Configured-on fields should never be scrubbed.' );
	}

	/**
	 * Nothing is scrubbed with the default (empty) configuration.
	 */
	public function test_store_api_scrub_noop_for_default_config() {
		$this->set_mock_checkout_cart();

		$address = [
			'country' => 'US',
			'state'   => 'REMUERA',
		];
		$request = $this->get_store_api_checkout_request( $address );

		\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

		$this->assertSame( $address, $request->get_param( 'billing_address' ), 'Default configuration should never be scrubbed.' );
	}

	/**
	 * Carts needing a shipping address are never scrubbed.
	 */
	public function test_store_api_scrub_bails_for_shipping_carts() {
		$this->set_mock_checkout_cart( true );
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$address = [
			'country' => 'US',
			'state'   => 'REMUERA',
		];
		$request = $this->get_store_api_checkout_request( $address );

		\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

		$this->assertSame( $address, $request->get_param( 'billing_address' ), 'Shipping carts should never be scrubbed.' );
	}

	/**
	 * Requests not originating from the modal checkout are never scrubbed,
	 * keeping standard Woo and blocks checkout flows stock.
	 */
	public function test_store_api_scrub_noop_without_modal_referer() {
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$address = [
			'country' => 'US',
			'state'   => 'REMUERA',
		];
		$request = $this->get_store_api_checkout_request( $address );
		unset( $_SERVER['HTTP_REFERER'] );

		\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

		$this->assertSame( $address, $request->get_param( 'billing_address' ), 'Requests without a modal checkout referer should never be scrubbed.' );
	}

	/**
	 * Array-valued state/postcode do not trigger a fatal on the string transforms;
	 * the schema is left to reject them with its own clean error.
	 */
	public function test_store_api_scrub_ignores_non_string_values() {
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$address = [
			'country'  => 'US',
			'state'    => [ 'REMUERA' ],
			'postcode' => [ 'INVALID' ],
		];
		$request = $this->get_store_api_checkout_request( $address );

		\Newspack_Blocks\Modal_Checkout::scrub_store_api_checkout_address( null, null, $request );

		$this->assertSame( $address, $request->get_param( 'billing_address' ), 'Non-string address values should be left for the schema to reject.' );
	}

	/**
	 * Locale required flags are relaxed for configured-off state and postcode.
	 */
	public function test_locale_relaxation_for_configured_off_fields() {
		$this->set_modal_checkout_referer();
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );

		$locale = [
			'US' => [
				'state'    => [ 'required' => true ],
				'postcode' => [ 'required' => true ],
				'city'     => [ 'required' => true ],
			],
		];

		$relaxed = \Newspack_Blocks\Modal_Checkout::relax_configured_off_locale_fields( $locale );

		$this->assertFalse( $relaxed['US']['state']['required'], 'Configured-off state should not be required.' );
		$this->assertFalse( $relaxed['US']['postcode']['required'], 'Configured-off postcode should not be required.' );
		$this->assertTrue( $relaxed['US']['city']['required'], 'Fields without Store API validation should be untouched.' );
	}

	/**
	 * Locale required flags are untouched outside modal requests and, within
	 * them, for shipping carts, configured-on fields, and the default
	 * configuration.
	 */
	public function test_locale_relaxation_noop_cases() {
		$locale = [
			'US' => [ 'state' => [ 'required' => true ] ],
		];

		// No modal checkout referer or request param.
		$this->set_mock_checkout_cart();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );
		$this->assertSame( $locale, \Newspack_Blocks\Modal_Checkout::relax_configured_off_locale_fields( $locale ), 'Non-modal requests should not relax locale fields.' );
		remove_all_filters( 'newspack_blocks_donate_billing_fields_keys' );

		// Default (empty) configuration.
		$this->set_modal_checkout_referer();
		$this->assertSame( $locale, \Newspack_Blocks\Modal_Checkout::relax_configured_off_locale_fields( $locale ), 'Default configuration should not relax locale fields.' );

		// Configured-on fields.
		$this->set_configured_billing_fields( [ 'billing_state', 'billing_postcode' ] );
		$this->assertSame( $locale, \Newspack_Blocks\Modal_Checkout::relax_configured_off_locale_fields( $locale ), 'Configured-on fields should not be relaxed.' );

		// Shipping carts.
		remove_all_filters( 'newspack_blocks_donate_billing_fields_keys' );
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );
		$this->set_mock_checkout_cart( true );
		$this->assertSame( $locale, \Newspack_Blocks\Modal_Checkout::relax_configured_off_locale_fields( $locale ), 'Shipping carts should not be relaxed.' );
	}

	/**
	 * WooCommerce refuses a checkout that has no billing country. When the
	 * modal's configured billing fields leave the country out, the reader has
	 * nowhere to enter one, so the store base becomes the default customer
	 * location and the session customer carries a country.
	 */
	public function test_base_default_customer_address_when_country_field_is_off() {
		$this->set_modal_checkout_request();
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email' ] );
		$this->assertSame( 'base', \Newspack_Blocks\Modal_Checkout::ensure_base_default_customer_address( '' ), 'Without a country field, "No location by default" should resolve to the store base.' );

		// The country field is shown, so the reader supplies the country.
		remove_all_filters( 'newspack_blocks_donate_billing_fields_keys' );
		$this->set_configured_billing_fields( [ 'billing_first_name', 'billing_email', 'billing_country' ] );
		$this->assertSame( '', \Newspack_Blocks\Modal_Checkout::ensure_base_default_customer_address( '' ), 'A shown country field should leave the option alone.' );

		// The default (empty) configuration shows every WooCommerce field, country included.
		remove_all_filters( 'newspack_blocks_donate_billing_fields_keys' );
		$this->assertSame( '', \Newspack_Blocks\Modal_Checkout::ensure_base_default_customer_address( '' ), 'The default configuration should leave the option alone.' );
	}

	/**
	 * Set WC()->customer to a session customer double.
	 *
	 * @param string $billing_country The billing country the customer starts with.
	 *
	 * @return object The customer double.
	 */
	private function set_mock_session_customer( $billing_country ) {
		$session_customer = new class() {
			/**
			 * Billing country.
			 *
			 * @var string
			 */
			public $billing_country = '';

			/**
			 * Billing state.
			 *
			 * @var string
			 */
			public $billing_state = '';

			/**
			 * Get the billing country.
			 *
			 * @return string
			 */
			public function get_billing_country() {
				return $this->billing_country;
			}

			/**
			 * Set the billing country.
			 *
			 * @param string $country Country code.
			 */
			public function set_billing_country( $country ) {
				$this->billing_country = $country;
			}

			/**
			 * Set the billing state.
			 *
			 * @param string $state State code.
			 */
			public function set_billing_state( $state ) {
				$this->billing_state = $state;
			}
		};
		$session_customer->billing_country = $billing_country;
		WC()->customer                     = $session_customer;
		return $session_customer;
	}

	/**
	 * Any code can remove the country field from the checkout form, not only
	 * the configured billing fields. A submission that posts no country, from
	 * a customer who has none, takes the store base so WooCommerce accepts it.
	 */
	public function test_submission_without_country_field_takes_store_base() {
		$this->set_modal_checkout_request();
		$posted_data_without_country = [ 'billing_email' => 'reader@example.test' ];

		$customer_without_country = $this->set_mock_session_customer( '' );
		$this->assertSame( $posted_data_without_country, \Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country ), 'The posted data should pass through unchanged.' );
		$this->assertSame( [ 'AU', 'NSW' ], [ $customer_without_country->billing_country, $customer_without_country->billing_state ], 'A customer with no country should take the store base.' );

		$customer_with_country = $this->set_mock_session_customer( 'US' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country );
		$this->assertSame( 'US', $customer_with_country->billing_country, 'A country the customer already has should be kept.' );

		$customer_outside_store_countries = $this->set_mock_session_customer( 'JP' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country );
		$this->assertSame( 'JP', $customer_outside_store_countries->get_billing_country(), "A country the store doesn't sell to should be kept, not swapped for the store base." );

		// The form has a country field, so an empty value is the reader's to fix.
		$customer_with_country_field = $this->set_mock_session_customer( '' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( [ 'billing_country' => '' ] );
		$this->assertSame( '', $customer_with_country_field->billing_country, 'A form with a country field should leave the customer alone.' );
	}

	/**
	 * Imported reader data can store a country's name where WooCommerce expects
	 * its two-letter code, and WooCommerce refuses the name. Without a country
	 * field the reader can't correct it, so the name becomes its code.
	 */
	public function test_submission_without_country_field_converts_stored_country_name() {
		$this->set_modal_checkout_request();
		$posted_data_without_country = [ 'billing_email' => 'reader@example.test' ];

		$customer = $this->set_mock_session_customer( 'United States' );
		$this->assertSame( $posted_data_without_country, \Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country ), 'The posted data should pass through unchanged.' );
		$this->assertSame( [ 'US', '' ], [ $customer->billing_country, $customer->billing_state ], 'A country name should become its code, leaving the state alone.' );

		$customer = $this->set_mock_session_customer( ' japan ' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country );
		$this->assertSame( 'JP', $customer->billing_country, 'Case and surrounding spaces should not matter.' );

		$customer = $this->set_mock_session_customer( 'CURAÇAO' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country );
		$this->assertSame( 'CW', $customer->billing_country, 'Case should not matter in an accented name, which WooCommerce stores with HTML entities.' );

		$customer = $this->set_mock_session_customer( 'åland islands' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country );
		$this->assertSame( 'AX', $customer->get_billing_country(), 'Case should not matter on the WooCommerce side either, where an accented name starts with a capital.' );
	}

	/**
	 * A stored value that is neither a country code nor a country name is
	 * treated like no country at all: the customer takes the store base.
	 */
	public function test_submission_without_country_field_replaces_unrecognized_country() {
		$this->set_modal_checkout_request();

		$customer = $this->set_mock_session_customer( 'Narnia' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( [ 'billing_email' => 'reader@example.test' ] );
		$this->assertSame( [ 'AU', 'NSW' ], [ $customer->billing_country, $customer->billing_state ], 'An unrecognized country should be replaced by the store base.' );
	}

	/**
	 * A stored code in the wrong case or with spaces around it is still a
	 * country code, so the customer keeps that country.
	 */
	public function test_submission_without_country_field_normalizes_stored_country_code() {
		$this->set_modal_checkout_request();

		$customer = $this->set_mock_session_customer( ' us ' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( [ 'billing_first_name' => 'Reader' ] );
		$this->assertSame( [ 'US', '' ], [ $customer->get_billing_country(), $customer->billing_state ], 'A code in the wrong case should become the code, leaving the state alone.' );
	}

	/**
	 * The opt-out constant keeps the store base out of the session customer,
	 * but a stored country name still becomes its code. Runs in its own
	 * process, since a constant can't be undefined.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_opt_out_constant_still_converts_stored_country_name() {
		define( 'NEWSPACK_PREVENT_FORCE_BASE_DEFAULT_CUSTOMER_ADDRESS', true );
		$this->set_modal_checkout_request();
		$posted_data_without_country = [ 'billing_first_name' => 'Reader' ];

		$customer = $this->set_mock_session_customer( 'United States' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country );
		$this->assertSame( 'US', $customer->get_billing_country(), 'A country name should still become its code.' );

		$customer = $this->set_mock_session_customer( '' );
		\Newspack_Blocks\Modal_Checkout::ensure_customer_billing_country( $posted_data_without_country );
		$this->assertSame( [ '', '' ], [ $customer->get_billing_country(), $customer->billing_state ], 'The store base should not be applied.' );
	}

	/**
	 * Set WC()->cart to a coupon-aware cart double.
	 *
	 * @param string[] $applied Initially-applied coupon codes.
	 */
	private function set_mock_coupon_cart( $applied = [] ) {
		WC()->cart = new class( $applied ) {
			/**
			 * Applied coupon codes.
			 *
			 * @var string[]
			 */
			private $applied;

			/**
			 * Constructor.
			 *
			 * @param string[] $applied Applied coupon codes.
			 */
			public function __construct( $applied ) {
				$this->applied = $applied;
			}

			/**
			 * Apply a coupon: record it (formatted) and queue a success notice,
			 * mirroring WC_Cart::apply_coupon().
			 *
			 * @param string $code Coupon code.
			 *
			 * @return bool
			 */
			public function apply_coupon( $code ) {
				$this->applied[] = wc_format_coupon_code( $code );
				wc_add_notice( 'Coupon code applied successfully.', 'success' );
				return true;
			}

			/**
			 * Get the applied coupon codes.
			 *
			 * @return string[]
			 */
			public function get_applied_coupons() {
				return $this->applied;
			}
		};
	}

	/**
	 * Set WC()->session to an array-backed session double. Like WC_Session_Handler,
	 * it keeps this request's values apart from what is stored.
	 *
	 * @param array $data Initial session data, loaded and stored alike.
	 *
	 * @return object The session double; `stored` holds the serialized stored values.
	 */
	private function set_mock_session( $data = [] ) {
		WC()->session = new class( $data ) {
			/**
			 * Stored values, serialized as WC_Session_Handler stores them.
			 *
			 * @var array
			 */
			public $stored;

			/**
			 * Session data.
			 *
			 * @var array
			 */
			private $data;

			/**
			 * Constructor.
			 *
			 * @param array $data Session data.
			 */
			public function __construct( $data ) {
				$this->data   = $data;
				$this->stored = array_map( 'maybe_serialize', $data );
			}

			/**
			 * Stored values, as this request loaded them.
			 *
			 * @return array
			 */
			public function get_session_data() {
				return $this->stored;
			}

			/**
			 * Stored values, read past any cache (WooCommerce 11.3+).
			 *
			 * @return array
			 */
			public function get_session_data_from_storage() {
				return $this->stored;
			}

			/**
			 * Remove a session value.
			 *
			 * @param string $key Key.
			 */
			public function __unset( $key ) {
				unset( $this->data[ $key ] );
			}

			/**
			 * Get a session value.
			 *
			 * @param string $key           Key.
			 * @param mixed  $default_value Default value.
			 *
			 * @return mixed
			 */
			public function get( $key, $default_value = null ) {
				return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $default_value;
			}

			/**
			 * Set a session value.
			 *
			 * @param string $key   Key.
			 * @param mixed  $value Value.
			 */
			public function set( $key, $value ) {
				$this->data[ $key ] = $value;
			}
		};
		return WC()->session;
	}

	/**
	 * Configure which coupon codes the WC_Discounts stub treats as valid.
	 *
	 * @param string[] $codes Valid coupon codes.
	 */
	private function set_valid_coupons( $codes ) {
		global $newspack_blocks_test_valid_coupons;
		$newspack_blocks_test_valid_coupons = $codes;
	}

	/**
	 * A valid attached coupon is applied to the cart, tracked in the session
	 * (formatted), and its success notice is cleared so the auto-apply is silent.
	 */
	public function test_auto_apply_valid_coupon_applies_and_tracks_silently() {
		global $newspack_blocks_test_notices, $newspack_blocks_test_cleared_notices_count;
		$this->set_mock_coupon_cart();
		$this->set_mock_session();
		$this->set_valid_coupons( [ 'SUMMER25' ] );

		\Newspack_Blocks\Modal_Checkout::maybe_auto_apply_coupon( 'SUMMER25' );

		$this->assertContains( 'summer25', WC()->cart->get_applied_coupons(), 'A valid coupon should be applied to the cart.' );
		$this->assertSame(
			'summer25',
			WC()->session->get( \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY ),
			'The applied coupon should be tracked in the session as the formatted code.'
		);
		$this->assertSame( [], $newspack_blocks_test_notices, 'The success notice should be cleared so the auto-apply is silent.' );
		$this->assertSame( 1, $newspack_blocks_test_cleared_notices_count, 'wc_clear_notices() should be called once on a successful auto-apply.' );
	}

	/**
	 * An invalid coupon (one that fails validation) is never applied, tracks
	 * nothing, and surfaces no error notice — the reader never typed it.
	 */
	public function test_auto_apply_invalid_coupon_is_skipped_silently() {
		global $newspack_blocks_test_notices;
		$this->set_mock_coupon_cart();
		$this->set_mock_session();
		$this->set_valid_coupons( [ 'SUMMER25' ] );

		\Newspack_Blocks\Modal_Checkout::maybe_auto_apply_coupon( 'BOGUS' );

		$this->assertSame( [], WC()->cart->get_applied_coupons(), 'An invalid coupon should not be applied.' );
		$this->assertNull(
			WC()->session->get( \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY ),
			'No coupon should be tracked for an invalid code.'
		);
		$this->assertSame( [], $newspack_blocks_test_notices, 'No error notice should be shown for a coupon the reader never typed.' );
	}

	/**
	 * An empty coupon code applies nothing and clears any prior auto-apply
	 * marker from the session.
	 */
	public function test_auto_apply_empty_coupon_resets_tracking() {
		$this->set_mock_coupon_cart();
		$this->set_mock_session( [ \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY => 'stale' ] );
		$this->set_valid_coupons( [ 'SUMMER25' ] );

		\Newspack_Blocks\Modal_Checkout::maybe_auto_apply_coupon( '' );

		$this->assertNull(
			WC()->session->get( \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY ),
			'An empty coupon should clear any prior auto-apply marker.'
		);
	}

	/**
	 * When coupons are disabled site-wide, no coupon is applied or tracked.
	 */
	public function test_auto_apply_skipped_when_coupons_disabled() {
		global $newspack_blocks_test_coupons_enabled;
		$newspack_blocks_test_coupons_enabled = false;
		$this->set_mock_coupon_cart();
		$this->set_mock_session();
		$this->set_valid_coupons( [ 'SUMMER25' ] );

		\Newspack_Blocks\Modal_Checkout::maybe_auto_apply_coupon( 'SUMMER25' );

		$this->assertSame( [], WC()->cart->get_applied_coupons(), 'No coupon should be applied when coupons are disabled.' );
		$this->assertNull(
			WC()->session->get( \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY ),
			'No coupon should be tracked when coupons are disabled.'
		);
	}

	/**
	 * The coupon form is hidden when an auto-applied coupon is still on the cart.
	 */
	public function test_should_hide_coupon_form_true_when_auto_applied_and_in_cart() {
		$this->set_mock_coupon_cart( [ 'summer25' ] );
		$this->set_mock_session( [ \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY => 'summer25' ] );

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::should_hide_coupon_form() );
	}

	/**
	 * The coupon form reappears when the reader removes the auto-applied coupon.
	 */
	public function test_should_hide_coupon_form_false_when_auto_applied_coupon_removed() {
		$this->set_mock_coupon_cart( [] );
		$this->set_mock_session( [ \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY => 'summer25' ] );

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::should_hide_coupon_form() );
	}

	/**
	 * A coupon the reader typed themselves (no session marker) does not hide the
	 * form, even though it is applied to the cart.
	 */
	public function test_should_hide_coupon_form_false_without_auto_applied_marker() {
		$this->set_mock_coupon_cart( [ 'summer25' ] );
		$this->set_mock_session();

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::should_hide_coupon_form() );
	}

	/**
	 * With no session, the form is shown (never hidden).
	 */
	public function test_should_hide_coupon_form_false_without_session() {
		$this->set_mock_coupon_cart( [ 'summer25' ] );
		WC()->session = null;

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::should_hide_coupon_form() );
	}

	/**
	 * With no cart, the form is shown (never hidden).
	 */
	public function test_should_hide_coupon_form_false_without_cart() {
		$this->set_mock_session( [ \Newspack_Blocks\Modal_Checkout::AUTO_APPLIED_COUPON_SESSION_KEY => 'summer25' ] );
		WC()->cart = null;

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::should_hide_coupon_form() );
	}

	/**
	 * Set WC()->cart to a mutable cart double holding one line item.
	 *
	 * @param int   $product_id Product ID of the line item.
	 * @param int   $quantity   Quantity of the line item.
	 * @param array $extra      Extra cart item data (e.g. preserved keys).
	 *
	 * @return Newspack_Blocks_Test_Mutable_Cart
	 */
	private function set_mutable_cart( $product_id = 920, $quantity = 2, $extra = [] ) {
		if ( ! class_exists( 'Newspack_Blocks_Test_Mutable_Cart' ) ) {
			$this->markTestSkipped( 'Requires the WC_Cart stub from test-modal-checkout-data.php.' );
		}
		$cart = new Newspack_Blocks_Test_Mutable_Cart(
			[
				'existing' => array_merge(
					$extra,
					[
						'product_id'   => $product_id,
						'variation_id' => 0,
						'quantity'     => $quantity,
						'data'         => new WC_Product( $product_id, 'simple', [], '10', 'Product ' . $product_id ),
					]
				),
			]
		);
		WC()->cart = $cart;
		return $cart;
	}

	/**
	 * Hook the quantity field filter, returning the given args.
	 *
	 * @param array $args Field args to return.
	 */
	private function set_quantity_field_args( $args ) {
		add_filter(
			'newspack_blocks_modal_checkout_quantity_field',
			function () use ( $args ) {
				return $args;
			}
		);
	}

	/**
	 * Vouch for whatever quantity the request asks for, as a plugin that owns a
	 * product's quantity rules would.
	 */
	private function vouch_for_requested_quantity() {
		add_filter(
			'newspack_blocks_modal_checkout_quantity',
			function ( $vouched, $product_id, $requested ) {
				return $requested;
			},
			10,
			3
		);
	}

	/**
	 * Field args a per-seat product's filter callback would return.
	 *
	 * @return array
	 */
	private function get_quantity_field_args_fixture() {
		return [
			'label' => 'Number of team seats',
			'min'   => 2,
			'max'   => 10,
			'help'  => 'Seats include the team owner.',
		];
	}

	/**
	 * A filter returning field args renders the quantity form, seeded with the
	 * quantity already in the cart.
	 */
	public function test_quantity_form_renders_when_filter_returns_args() {
		$this->set_modal_checkout_request();
		$this->set_mutable_cart( 920, 2 );
		$this->set_quantity_field_args( $this->get_quantity_field_args_fixture() );

		ob_start();
		\Newspack_Blocks\Modal_Checkout::render_quantity_form();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'form class="modal_checkout_quantity"', $output );
		$this->assertStringContainsString( 'name="quantity"', $output );
		$this->assertStringContainsString( 'value="2"', $output );
		$this->assertStringContainsString( 'min="2"', $output );
		$this->assertStringContainsString( 'max="10"', $output );
		$this->assertStringContainsString( 'Number of team seats', $output );
		$this->assertStringContainsString( 'Seats include the team owner.', $output );
		$this->assertStringContainsString( 'name="product_id" value="920"', $output );
		// The label is associated with the input, not just placed near it: a screen
		// reader landing on the number field must hear what the number means.
		$this->assertStringContainsString( '<label for="modal_checkout_quantity">Number of team seats</label>', $output );
		$this->assertStringContainsString( 'id="modal_checkout_quantity"', $output );
	}

	/**
	 * An unlimited maximum omits the max attribute rather than emitting max="0".
	 */
	public function test_quantity_form_omits_max_when_unlimited() {
		$this->set_modal_checkout_request();
		$this->set_mutable_cart( 920, 3 );
		$args        = $this->get_quantity_field_args_fixture();
		$args['max'] = 0;
		$this->set_quantity_field_args( $args );

		ob_start();
		\Newspack_Blocks\Modal_Checkout::render_quantity_form();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'form class="modal_checkout_quantity"', $output );
		$this->assertStringNotContainsString( 'max=', $output );
	}

	/**
	 * Without a filter enabling it, the form is not rendered at all: the modal
	 * stays single-quantity for every product that has no opinion about seats.
	 */
	public function test_quantity_form_renders_nothing_without_filter() {
		$this->set_modal_checkout_request();
		$this->set_mutable_cart( 920, 2 );

		ob_start();
		\Newspack_Blocks\Modal_Checkout::render_quantity_form();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Outside modal checkout the form never renders, even with the filter on.
	 */
	public function test_quantity_form_renders_nothing_outside_modal_checkout() {
		$this->set_mutable_cart( 920, 2 );
		$this->set_quantity_field_args( $this->get_quantity_field_args_fixture() );

		ob_start();
		\Newspack_Blocks\Modal_Checkout::render_quantity_form();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * The filter receives the cart's product and cart item, so a consumer can
	 * decide per product whether the field applies.
	 */
	public function test_quantity_form_filter_receives_product_and_cart_item() {
		$this->set_modal_checkout_request();
		$this->set_mutable_cart( 920, 2 );

		$received = [];
		add_filter(
			'newspack_blocks_modal_checkout_quantity_field',
			function ( $args, $product, $cart_item ) use ( &$received ) {
				$received = [
					'product_id' => $product->get_id(),
					'quantity'   => $cart_item['quantity'],
				];
				return $args;
			},
			10,
			3
		);

		ob_start();
		\Newspack_Blocks\Modal_Checkout::render_quantity_form();
		ob_get_clean();

		$this->assertSame(
			[
				'product_id' => 920,
				'quantity'   => 2,
			],
			$received
		);
	}

	/**
	 * WooCommerce Subscriptions writes these onto the cart item from the request that
	 * started the switch, renewal, resubscribe or first payment, and the quantity
	 * AJAX carries no such request. Re-adding would drop the record, and the checkout
	 * would raise a second full-price subscription while the one the reader meant to
	 * pay for or change stays as it was -- so the rebuild is refused and the cart is
	 * left exactly as it was.
	 *
	 * @dataProvider wcs_subscription_cart_item_key_provider
	 *
	 * @param string $key The cart item key WooCommerce Subscriptions writes.
	 */
	public function test_update_cart_quantity_refuses_a_subscription_cart( $key ) {
		$this->vouch_for_requested_quantity();
		$cart = $this->set_mutable_cart( 920, 4, [ $key => [ 'subscription_id' => 77 ] ] );

		$result = \Newspack_Blocks\Modal_Checkout::update_cart_quantity( 920, 8 );

		$this->assertWPError( $result );
		$this->assertSame( 'newspack_blocks_quantity_subscription_cart', $result->get_error_code() );
		$item = reset( $cart->contents );
		$this->assertSame( 4, $item['quantity'], 'The cart item is untouched.' );
		$this->assertSame( [ 'subscription_id' => 77 ], $item[ $key ] );
	}

	/**
	 * The keys WooCommerce Subscriptions writes onto a cart it built to change or
	 * take payment for a subscription the reader already has.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function wcs_subscription_cart_item_key_provider() {
		return [
			'switch'          => [ 'subscription_switch' ],
			'renewal'         => [ 'subscription_renewal' ],
			'resubscribe'     => [ 'subscription_resubscribe' ],
			'initial payment' => [ 'subscription_initial_payment' ],
		];
	}

	/**
	 * A control the reader could use on such a cart would only ever produce the
	 * refusal above, so it is not offered.
	 *
	 * @dataProvider wcs_subscription_cart_item_key_provider
	 *
	 * @param string $key The cart item key WooCommerce Subscriptions writes.
	 */
	public function test_quantity_form_is_not_rendered_on_a_subscription_cart( $key ) {
		$this->set_modal_checkout_request();
		$this->set_mutable_cart( 920, 4, [ $key => [ 'subscription_id' => 77 ] ] );
		$this->set_quantity_field_args( $this->get_quantity_field_args_fixture() );

		ob_start();
		\Newspack_Blocks\Modal_Checkout::render_quantity_form();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * The happy path: the line item comes back at the new quantity, the data the
	 * original add attached survives the round trip, and coupons are re-applied.
	 */
	public function test_update_cart_quantity_re_adds_at_the_new_quantity() {
		$this->vouch_for_requested_quantity();
		$cart          = $this->set_mutable_cart( 920, 2, [ 'gate_post_id' => 55 ] );
		$cart->applied = [ 'summer25' ];

		$result = \Newspack_Blocks\Modal_Checkout::update_cart_quantity( 920, 5 );

		$this->assertIsString( $result );
		$this->assertCount( 1, $cart->get_cart() );
		$item = reset( $cart->contents );
		$this->assertSame( 5, $item['quantity'] );
		$this->assertSame( 55, $item['gate_post_id'] );
		$this->assertSame( [ 'summer25' ], $cart->applied, 'The saved coupon should be re-applied to the rebuilt cart.' );
	}

	/**
	 * Changing the quantity in the modal keeps the modal stamp, though the
	 * quantity request itself carries no modal signal: without it, a wallet
	 * payment under a strict Referrer-Policy would not be recognized as modal.
	 */
	public function test_update_cart_quantity_keeps_the_modal_stamp() {
		$this->vouch_for_requested_quantity();
		$cart = $this->set_mutable_cart( 920, 2, [ 'newspack_modal_checkout_url' => 'https://example.com/?modal_checkout=1' ] );

		\Newspack_Blocks\Modal_Checkout::update_cart_quantity( 920, 5 );

		$item = reset( $cart->contents );
		$this->assertSame( 'https://example.com/?modal_checkout=1', $item['newspack_modal_checkout_url'] ?? null );
	}

	/**
	 * The helper the name-your-price handler re-adds an item through copies the
	 * item's modal stamp across, for the same reason as a quantity change.
	 */
	public function test_carry_modal_checkout_stamp_copies_an_existing_stamp() {
		$cart_item_data = \Newspack_Blocks\Modal_Checkout::carry_modal_checkout_stamp(
			[ 'nyp' => 25 ],
			[ 'newspack_modal_checkout_url' => 'https://example.com/?modal_checkout=1' ]
		);

		$this->assertSame( 'https://example.com/?modal_checkout=1', $cart_item_data['newspack_modal_checkout_url'] ?? null );
		$this->assertSame( 25, $cart_item_data['nyp'] );
	}

	/**
	 * An item that never carried the stamp does not gain one.
	 */
	public function test_carry_modal_checkout_stamp_adds_nothing_without_one() {
		$cart_item_data = \Newspack_Blocks\Modal_Checkout::carry_modal_checkout_stamp( [ 'nyp' => 25 ], [ 'nyp' => 20 ] );

		$this->assertSame( [ 'nyp' => 25 ], $cart_item_data );
	}

	/**
	 * A donation added to the cart from the modal carries the modal stamp,
	 * like the modal's own cart paths, so the order it becomes is marked.
	 */
	public function test_modal_donation_cart_item_carries_modal_stamp() {
		$this->set_modal_checkout_request();

		$cart_item_data = apply_filters( 'newspack_donations_cart_item_data', [ 'referer' => '' ] );

		$this->assertNotEmpty( $cart_item_data['newspack_modal_checkout_url'] ?? '' );
	}

	/**
	 * A donation added outside the modal carries no modal stamp.
	 */
	public function test_non_modal_donation_cart_item_has_no_modal_stamp() {
		$cart_item_data = apply_filters( 'newspack_donations_cart_item_data', [ 'referer' => '' ] );

		$this->assertArrayNotHasKey( 'newspack_modal_checkout_url', $cart_item_data );
	}

	/**
	 * A rejected re-add must not leave the cart empty. WooCommerce answers
	 * update_order_review on an empty cart by replacing the whole checkout form
	 * with a session-expired notice, so the reader's original line item has to go
	 * back before the rejection is reported.
	 */
	public function test_update_cart_quantity_restores_the_original_item_when_rejected() {
		$this->vouch_for_requested_quantity();
		$cart                      = $this->set_mutable_cart( 920, 2, [ 'gate_post_id' => 55 ] );
		$cart->applied             = [ 'summer25' ];
		$cart->rejected_quantities = [ 99 ];

		$result = \Newspack_Blocks\Modal_Checkout::update_cart_quantity( 920, 99 );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'Choose at least 2 seats.', $result->get_error_message(), 'The cart\'s own rejection notice should be surfaced.' );
		$this->assertCount( 1, $cart->get_cart(), 'The cart must not be left empty.' );
		$item = reset( $cart->contents );
		$this->assertSame( 2, $item['quantity'], 'The original quantity should be restored.' );
		$this->assertSame( 55, $item['gate_post_id'], 'The restored item should keep its preserved data.' );
		$this->assertSame( [ 'summer25' ], $cart->applied, 'Coupons should survive a rejected change.' );
	}

	/**
	 * A product that is not in the cart is not a quantity change: emptying the
	 * cart for it would destroy whatever the reader is actually buying.
	 */
	public function test_update_cart_quantity_bails_when_the_product_is_not_in_the_cart() {
		$cart = $this->set_mutable_cart( 920, 2 );

		$result = \Newspack_Blocks\Modal_Checkout::update_cart_quantity( 999, 5 );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'newspack_blocks_quantity_not_in_cart', $result->get_error_code() );
		$this->assertCount( 1, $cart->get_cart() );
		$item = reset( $cart->contents );
		$this->assertSame( 920, $item['product_id'], 'The untouched cart should still hold the original product.' );
		$this->assertSame( 2, $item['quantity'] );
	}

	/**
	 * The payload the AJAX handler returns alongside its message reports the new
	 * seat count. `update_checkout` replaces only the review-order table and the
	 * payment box, so `#modal-checkout-product-details` — which carries this data
	 * to the GA4 events — has to be rewritten from the response instead.
	 */
	public function test_update_cart_quantity_payload_reports_the_new_quantity() {
		$this->vouch_for_requested_quantity();
		$cart = $this->set_mutable_cart( 920, 2 );

		\Newspack_Blocks\Modal_Checkout::update_cart_quantity( 920, 5 );
		$data = \Newspack_Blocks\Modal_Checkout\Checkout_Data::get_checkout_data( $cart );

		$this->assertSame( 5, $data['quantity'] );
	}

	/**
	 * The modal checkout doesn't know which products may be sold in multiples, so
	 * a requested quantity is offered to whoever does — with the product it is for
	 * — and their answer is the one used.
	 */
	public function test_requested_quantity_is_filtered_with_the_product() {
		$_GET['quantity']     = '5';
		$_REQUEST['quantity'] = '5';
		$seen                 = [];

		$filter = function ( $vouched, $product_id, $requested ) use ( &$seen ) {
			$seen[] = [ $vouched, $product_id, $requested ];
			return 920 === $product_id ? $requested : $vouched;
		};
		add_filter( 'newspack_blocks_modal_checkout_quantity', $filter, 10, 3 );

		$this->assertSame( 5, \Newspack_Blocks\Modal_Checkout::get_requested_quantity( 920 ) );
		$this->assertSame(
			[ [ null, 920, 5 ] ],
			$seen,
			'The callback should see nothing vouched for yet, the product, and the floored request.'
		);

		remove_filter( 'newspack_blocks_modal_checkout_quantity', $filter, 10 );
		unset( $_GET['quantity'], $_REQUEST['quantity'] );
	}

	/**
	 * A callback cannot push the quantity below one: the floor is re-applied to
	 * whatever it returns, so a stray 0 can't reach the cart as a silent removal.
	 */
	public function test_filtered_quantity_is_floored_at_one() {
		$_GET['quantity']     = '4';
		$_REQUEST['quantity'] = '4';

		$filter = function () {
			return 0;
		};
		add_filter( 'newspack_blocks_modal_checkout_quantity', $filter );

		$this->assertSame( 1, \Newspack_Blocks\Modal_Checkout::get_requested_quantity( 920 ) );

		remove_filter( 'newspack_blocks_modal_checkout_quantity', $filter );
		unset( $_GET['quantity'], $_REQUEST['quantity'] );
	}

	/**
	 * The in-modal quantity form runs through the same clamp as the initial add,
	 * so a product that may not be sold in multiples cannot be raised past one
	 * from inside the modal either.
	 */
	public function test_update_cart_quantity_respects_the_filter() {
		$cart = $this->set_mutable_cart( 920, 1 );

		$filter = function () {
			return 1;
		};
		add_filter( 'newspack_blocks_modal_checkout_quantity', $filter );

		\Newspack_Blocks\Modal_Checkout::update_cart_quantity( 920, 5 );

		$item = reset( $cart->contents );
		$this->assertSame( 1, $item['quantity'], 'The clamped quantity should be the one added.' );

		remove_filter( 'newspack_blocks_modal_checkout_quantity', $filter );
	}

	/**
	 * The modal_checkout request param marks a request as modal-origin.
	 */
	public function test_is_modal_checkout_origin_true_for_request_param() {
		$this->set_modal_checkout_request();

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_origin() );
	}

	/**
	 * A modal-checkout referer alone marks a request as modal-origin. This is
	 * the shape of an express-wallet (Apple Pay / Google Pay) Store API
	 * submission: JSON body, no request params, referer set to the modal
	 * checkout iframe URL.
	 */
	public function test_is_modal_checkout_origin_true_for_modal_referer_only() {
		$this->set_modal_checkout_referer();

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_origin() );
	}

	/**
	 * A classic express-checkout submission (express_payment_type in POST plus
	 * the modal referer, no modal_checkout param) is modal-origin.
	 */
	public function test_is_modal_checkout_origin_true_for_express_post_with_modal_referer() {
		$_POST['express_payment_type'] = 'apple_pay';
		$this->set_modal_checkout_referer();

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_origin() );
	}

	/**
	 * With no modal signals at all, a request is not modal-origin.
	 */
	public function test_is_modal_checkout_origin_false_without_signals() {
		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_origin() );
	}

	/**
	 * A referer pointing at the standard checkout page (no modal_checkout
	 * query) is not modal-origin — a block-based /checkout/ purchase keeps
	 * vanilla behavior.
	 */
	public function test_is_modal_checkout_origin_false_for_plain_checkout_referer() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/';

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_origin() );
	}

	/**
	 * When a request presents as My Account-originated and its only modal
	 * signal is the request param, the My Account exclusion inside
	 * is_modal_checkout() still applies to the origin check.
	 */
	public function test_is_modal_checkout_origin_respects_my_account_exclusion_for_param_only() {
		if ( ! property_exists( \Newspack\WooCommerce_My_Account::class, 'is_from_my_account' ) ) {
			$this->markTestSkipped( 'The WooCommerce_My_Account mock is not in use.' );
		}

		\Newspack\WooCommerce_My_Account::$is_from_my_account = true;
		$this->set_modal_checkout_request();

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_origin() );
	}

	/**
	 * A modal-checkout referer marks a request as modal-origin even when the
	 * request also presents as My Account-originated. No real flow produces
	 * this shape since #2121 strips the my_account_checkout marker from every
	 * URL the modal opens; the My Account exclusion targets the legacy
	 * non-modal flows, whose referers never carry modal_checkout.
	 */
	public function test_is_modal_checkout_origin_true_for_modal_referer_despite_my_account_flag() {
		if ( ! property_exists( \Newspack\WooCommerce_My_Account::class, 'is_from_my_account' ) ) {
			$this->markTestSkipped( 'The WooCommerce_My_Account mock is not in use.' );
		}

		\Newspack\WooCommerce_My_Account::$is_from_my_account = true;
		$this->set_modal_checkout_referer();

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_origin() );
	}

	/**
	 * The order-received URL is decorated with the modal params for a
	 * modal-origin Store API request (express wallet shape: modal referer,
	 * no request params), so the wallet's follow-up page load renders the
	 * modal thank-you and fires the front-end GA4 purchase event.
	 */
	public function test_return_url_decorated_for_modal_origin_store_api_request() {
		$this->set_modal_checkout_referer();
		$order = new WC_Order( 123, 'wc_order_testkey' );

		$url = \Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order );

		$query = [];
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '1', $query['modal_checkout'] ?? null );
		$this->assertSame( '123', $query['order_id'] ?? null );
		$this->assertSame( 'wc_order_testkey', $query['key'] ?? null );
	}

	/**
	 * A destination carrying its own query string reaches the thank-you page
	 * whole, instead of its second param becoming a param of the thank-you URL.
	 */
	public function test_return_url_keeps_a_destination_that_carries_its_own_query_string() {
		$this->set_modal_checkout_referer();
		$destination                        = home_url( '/thanks/?src=a&ref=b' );
		$_REQUEST['after_success_behavior'] = 'custom';
		$_REQUEST['after_success_url']      = $destination;
		$order                              = new WC_Order( 123, 'wc_order_testkey' );

		$url = \Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order );
		unset( $_REQUEST['after_success_behavior'], $_REQUEST['after_success_url'] );

		$query = [];
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( $destination, $query['after_success_url'] ?? null );
		$this->assertArrayNotHasKey( 'ref', $query );
	}

	/**
	 * The order-received URL is untouched when a request carries no modal
	 * signals.
	 */
	public function test_return_url_untouched_without_modal_signals() {
		$order = new WC_Order( 123, 'wc_order_testkey' );

		$this->assertSame(
			'https://example.com/checkout/order-received/123/',
			\Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order )
		);
	}

	/**
	 * The order-received URL is untouched for a standard checkout-page
	 * referer — a block-based /checkout/ purchase keeps its vanilla
	 * thank-you page.
	 */
	public function test_return_url_untouched_for_plain_checkout_referer() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/';
		$order                   = new WC_Order( 123, 'wc_order_testkey' );

		$this->assertSame(
			'https://example.com/checkout/order-received/123/',
			\Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order )
		);
	}

	/**
	 * Simulate a Store API checkout request on the given REST route that has
	 * reached its pre-payment hook, as it has by the time the gateway asks for
	 * the return URL.
	 *
	 * @param string   $rest_route REST route of the request.
	 * @param WC_Order $order      Order being checked out.
	 */
	private function set_store_api_checkout_request( $rest_route, $order ) {
		$GLOBALS['wp']->query_vars['rest_route'] = $rest_route;
		do_action( 'woocommerce_store_api_checkout_order_processed', $order );
	}

	/**
	 * A wallet checkout whose referer query was stripped still lands on the
	 * modal thank-you, where the GA4 purchase event fires: the Store API
	 * checkout request falls back to the order's modal marker.
	 */
	public function test_return_url_decorated_for_marked_order_in_store_api_checkout_without_referer() {
		$order = new WC_Order( 123, 'wc_order_testkey', [], [ \Newspack_Blocks\Modal_Checkout::ORDER_META_KEY => 1 ] );
		$this->set_store_api_checkout_request( '/wc/store/v1/checkout', $order );

		$url = \Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order );

		$query = [];
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '1', $query['modal_checkout'] ?? null );
		$this->assertSame( '123', $query['order_id'] ?? null );
		$this->assertSame( 'wc_order_testkey', $query['key'] ?? null );
	}

	/**
	 * A referer cut back to the site's origin, as a strict-origin policy sends
	 * it, still falls back to the order's modal marker.
	 */
	public function test_return_url_decorated_for_marked_order_in_store_api_checkout_with_origin_only_referer() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/';
		$order                   = new WC_Order( 123, 'wc_order_testkey', [], [ \Newspack_Blocks\Modal_Checkout::ORDER_META_KEY => 1 ] );
		$this->set_store_api_checkout_request( '/wc/store/v1/checkout', $order );

		$url = \Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order );

		$query = [];
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '1', $query['modal_checkout'] ?? null );
	}

	/**
	 * A Store API checkout made from another page keeps the standard thank-you
	 * page, though the order is marked: a reader who left the modal without
	 * closing it still has the modal stamp in the cart. A referer that kept its
	 * path is one no query-stripping policy produced.
	 */
	public function test_return_url_untouched_for_marked_order_in_store_api_checkout_from_another_page() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/';
		$order                   = new WC_Order( 123, 'wc_order_testkey', [], [ \Newspack_Blocks\Modal_Checkout::ORDER_META_KEY => 1 ] );
		$this->set_store_api_checkout_request( '/wc/store/v1/checkout', $order );

		$this->assertSame(
			'https://example.com/checkout/order-received/123/',
			\Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order )
		);
	}

	/**
	 * Outside a Store API checkout submission, a marked order's URL is left
	 * alone: WooCommerce builds the same URL for the order-received page
	 * itself, emails and classic order-pay, none of which are inside the modal.
	 */
	public function test_return_url_untouched_for_marked_order_outside_store_api_checkout() {
		$order = new WC_Order( 123, 'wc_order_testkey', [], [ \Newspack_Blocks\Modal_Checkout::ORDER_META_KEY => 1 ] );

		$this->assertSame(
			'https://example.com/checkout/order-received/123/',
			\Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order )
		);
	}

	/**
	 * A request on the checkout route that has not reached its pre-payment
	 * hook, such as the Store API's read of the draft order, leaves a marked
	 * order's URL alone: the route alone does not make it a submission.
	 */
	public function test_return_url_untouched_for_marked_order_on_checkout_route_before_its_hook() {
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';
		$order                                   = new WC_Order( 123, 'wc_order_testkey', [], [ \Newspack_Blocks\Modal_Checkout::ORDER_META_KEY => 1 ] );

		$this->assertSame(
			'https://example.com/checkout/order-received/123/',
			\Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order )
		);
	}

	/**
	 * Paying for a marked order on the standalone order-pay page keeps the
	 * standard thank-you page, as classic order-pay does: that page is not
	 * inside the modal.
	 */
	public function test_return_url_untouched_for_marked_order_on_store_api_pay_for_order() {
		$order = new WC_Order( 123, 'wc_order_testkey', [], [ \Newspack_Blocks\Modal_Checkout::ORDER_META_KEY => 1 ] );
		$this->set_store_api_checkout_request( '/wc/store/v1/checkout/123', $order );

		$this->assertSame(
			'https://example.com/checkout/order-received/123/',
			\Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order )
		);
	}

	/**
	 * A Store API checkout of an order that is not marked, with no modal
	 * referer, is a standard checkout and keeps the standard thank-you page.
	 */
	public function test_return_url_untouched_for_unmarked_order_in_store_api_checkout() {
		$order = new WC_Order( 123, 'wc_order_testkey' );
		$this->set_store_api_checkout_request( '/wc/store/v1/checkout', $order );

		$this->assertSame(
			'https://example.com/checkout/order-received/123/',
			\Newspack_Blocks\Modal_Checkout::woocommerce_get_return_url( 'https://example.com/checkout/order-received/123/', $order )
		);
	}

	/**
	 * A cart item carrying the modal stamp marks the order even when the
	 * request carries no modal signal: the wallet shape where a
	 * Referrer-Policy stripped the referer query.
	 */
	public function test_mark_order_from_cart_stamp_without_request_signals() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/';
		$order                   = new WC_Order( 123 );

		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'key', [ 'newspack_modal_checkout_url' => 'https://example.com/checkout/?modal_checkout=1' ], $order );

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $order ) );
	}

	/**
	 * A modal referer marks the order when the cart item carries no stamp
	 * (express wallet shape: JSON body, no request params).
	 */
	public function test_mark_order_from_modal_referer() {
		$this->set_modal_checkout_referer();
		$order = new WC_Order( 123 );

		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'key', [], $order );

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $order ) );
	}

	/**
	 * The modal_checkout request param marks the order (classic card shape).
	 */
	public function test_mark_order_from_modal_request_param() {
		$this->set_modal_checkout_request();
		$order = new WC_Order( 123 );

		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'key', [], $order );

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $order ) );
	}

	/**
	 * A standard checkout order is not marked: no stamp, and a referer with
	 * no modal_checkout query.
	 */
	public function test_standard_checkout_order_is_not_marked() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/';
		$order                   = new WC_Order( 123 );

		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'key', [], $order );

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $order ) );
	}

	/**
	 * Set WC()->cart to a cart double holding the given items.
	 *
	 * @param array $items Cart items, keyed by cart item key.
	 */
	private function set_cart_items( $items ) {
		WC()->cart = new class( $items ) {
			/**
			 * Cart items.
			 *
			 * @var array
			 */
			private $items;

			/**
			 * Constructor.
			 *
			 * @param array $items Cart items.
			 */
			public function __construct( $items ) {
				$this->items = $items;
			}

			/**
			 * Get the cart items.
			 *
			 * @return array
			 */
			public function get_cart() {
				return $this->items;
			}
		};
	}

	/**
	 * A Store API draft order is reused with a different cart, and its line
	 * items are rebuilt from that cart. When nothing in the new cart came from
	 * the modal, and the request is not modal, the old marker is cleared, so
	 * the purchase is not reported as a modal one.
	 */
	public function test_mark_order_clears_marker_when_rebuilt_from_a_non_modal_cart() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/';
		$this->set_cart_items( [ 'key' => [ 'product_id' => 34 ] ] );
		$order = new WC_Order( 123, 'wc_order_testkey', [], [ \Newspack_Blocks\Modal_Checkout::ORDER_META_KEY => 1 ] );

		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'key', [ 'product_id' => 34 ], $order );

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $order ) );
	}

	/**
	 * The marker reflects the whole cart, not the line item being built: an
	 * unstamped item built after a stamped one leaves the order marked.
	 */
	public function test_mark_order_keeps_marker_when_any_cart_item_is_stamped() {
		$_SERVER['HTTP_REFERER'] = 'https://example.com/checkout/';
		$stamped                 = [
			'product_id'                  => 34,
			'newspack_modal_checkout_url' => 'https://example.com/checkout/?modal_checkout=1',
		];
		$unstamped               = [ 'product_id' => 35 ];
		$this->set_cart_items(
			[
				'stamped'   => $stamped,
				'unstamped' => $unstamped,
			]
		);
		$order = new WC_Order( 123 );

		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'stamped', $stamped, $order );
		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'unstamped', $unstamped, $order );

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $order ) );
	}

	/**
	 * A subscription bought in the modal is not marked, though WooCommerce
	 * Subscriptions builds its line items from the same stamped cart through
	 * the same hook: the marker records a purchase, and renewal and resubscribe
	 * orders take their meta from the subscription.
	 */
	public function test_mark_order_skips_subscriptions() {
		$subscription = new WC_Subscription( [], false, 902 );

		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'key', [ 'newspack_modal_checkout_url' => 'https://example.com/checkout/?modal_checkout=1' ], $subscription );

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $subscription ) );
	}

	/**
	 * Values that are not a WC_Order are ignored, never marked or reported as
	 * modal orders, and never fatal.
	 */
	public function test_mark_order_ignores_non_order_values() {
		\Newspack_Blocks\Modal_Checkout::mark_order( null, 'key', [ 'newspack_modal_checkout_url' => 'https://example.com/checkout/?modal_checkout=1' ], null );

		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( null ) );
		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( 'not-an-order' ) );
	}

	/**
	 * The marker is written while WooCommerce builds the order's line items,
	 * which both the classic and the Store API checkout do, and the hook hands
	 * mark_order() all four of the arguments it needs.
	 */
	public function test_mark_order_is_hooked_on_line_item_creation() {
		$order = new WC_Order( 123 );

		do_action( 'woocommerce_checkout_create_order_line_item', null, 'key', [ 'newspack_modal_checkout_url' => 'https://example.com/checkout/?modal_checkout=1' ], $order );

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::is_modal_checkout_order( $order ) );
	}

	/**
	 * The modal's validation-only request runs while WooCommerce's own checkout
	 * refresh may store to the session, e.g. the Stripe Checkout Session that
	 * Adaptive Pricing mounts the payment form on. Saved whole, last writer wins,
	 * the validation request would erase it and the payment form would show
	 * "We couldn't update your order total".
	 */
	public function test_validation_request_keeps_what_a_concurrent_refresh_stored() {
		$session = $this->set_mock_session(
			[
				'customer'               => [ 'email' => '' ],
				'order_awaiting_payment' => 123,
			]
		);
		$snapshot_session_method = new \ReflectionMethod( \Newspack_Blocks\Modal_Checkout::class, 'snapshot_session_before_validation' );
		$snapshot_session_method->setAccessible( true );
		$snapshot_session_method->invoke( null );

		// Validation writes the reader's details. Meanwhile the refresh stores Stripe's
		// Checkout Session and drops another key.
		$session->set( 'customer', [ 'email' => 'reader@example.test' ] );
		$session->stored['wc_stripe_checkout_session'] = maybe_serialize( [ 'session_id' => 'cs_test_concurrent' ] );
		unset( $session->stored['order_awaiting_payment'] );

		\Newspack_Blocks\Modal_Checkout::merge_concurrent_session_writes();

		$this->assertSame(
			[ 'session_id' => 'cs_test_concurrent' ],
			$session->get( 'wc_stripe_checkout_session' ),
			'The validation request must not erase what a concurrent refresh stored.'
		);
		$this->assertNull( $session->get( 'order_awaiting_payment' ), 'Nor restore what it removed.' );
		$this->assertSame( [ 'email' => 'reader@example.test' ], $session->get( 'customer' ), 'Validation keeps what it wrote.' );
	}

	/**
	 * An empty storage read at shutdown means another request destroyed the
	 * session, which the merge respects, unless the query failed: merging a failed
	 * read would unset the reader's cart.
	 *
	 * @dataProvider empty_storage_reads
	 *
	 * @param string     $db_error      The read's database error, if any.
	 * @param array|null $expected_cart The cart after the merge.
	 */
	public function test_validation_request_merges_an_empty_read_only_without_a_db_error( $db_error, $expected_cart ) {
		global $wpdb;
		$session                 = $this->set_mock_session( [ 'cart' => [ 'line' => 1 ] ] );
		$snapshot_session_method = new \ReflectionMethod( \Newspack_Blocks\Modal_Checkout::class, 'snapshot_session_before_validation' );
		$snapshot_session_method->setAccessible( true );
		$snapshot_session_method->invoke( null );

		$session->stored     = [];
		$previous_last_error = $wpdb->last_error;
		$wpdb->last_error    = $db_error;
		try {
			\Newspack_Blocks\Modal_Checkout::merge_concurrent_session_writes();
		} finally {
			$wpdb->last_error = $previous_last_error;
		}

		$this->assertSame( $expected_cart, $session->get( 'cart' ) );
	}

	/**
	 * Empty storage reads: a concurrent session destroy, and a failed query.
	 *
	 * @return array
	 */
	public function empty_storage_reads() {
		return [
			'session destroyed by another request' => [ '', null ],
			'failed query'                         => [ 'Lost connection to server', [ 'line' => 1 ] ],
		];
	}

	/**
	 * Helper: clear the request-scoped validation-only trust between tests.
	 */
	private function reset_validation_only_request() {
		$property = new \ReflectionProperty( \Newspack_Blocks\Modal_Checkout::class, 'is_validation_only_request' );
		$property->setAccessible( true );
		$property->setValue( null, false );
	}

	/**
	 * Helper: run the three filters that consult the validation-only state.
	 *
	 * @return array{needs_payment: bool, verify_captcha: bool, createaccount: int}
	 */
	private function checkout_filter_outcomes() {
		$data = \Newspack_Blocks\Modal_Checkout::skip_account_creation(
			[
				'createaccount' => 1,
				'billing_email' => 'nobody-' . wp_rand() . '@example.com',
			]
		);
		return [
			'needs_payment'  => \Newspack_Blocks\Modal_Checkout::cart_needs_payment( true ),
			'verify_captcha' => \Newspack_Blocks\Modal_Checkout::recaptcha_verify_captcha( true, '', 'checkout' ),
			'createaccount'  => $data['createaccount'],
		];
	}

	public function test_validation_only_request_flags_alone_change_nothing() {
		$_REQUEST['modal_checkout']  = '1';
		$_POST['is_validation_only'] = '1';

		$this->assertSame(
			[
				'needs_payment'  => true,
				'verify_captcha' => true,
				'createaccount'  => 1,
			],
			$this->checkout_filter_outcomes()
		);
	}

	public function test_validation_only_flag_is_not_set_outside_the_handler() {
		// Belt to the filter check above: assert the stored flag directly, not only the
		// filters that read it. A request shaped like the original exploit — the raw
		// flags present, process_checkout_action() never reached — must leave the flag
		// false. Bites against any future code that sets it from the raw request rather
		// than from the nonce-verified handler.
		$_REQUEST['modal_checkout']  = '1';
		$_POST['is_validation_only'] = '1';

		$property = new \ReflectionProperty( \Newspack_Blocks\Modal_Checkout::class, 'is_validation_only_request' );
		$property->setAccessible( true );
		$this->assertFalse(
			$property->getValue(),
			'The validation-only flag must be set only by the nonce-verified handler.'
		);
	}

	public function test_checkout_action_with_invalid_nonce_does_not_trust_validation_only() {
		$_REQUEST['modal_checkout']               = '1';
		$_POST['is_validation_only']              = '1';
		$_POST['newspack_blocks_checkout_action'] = '1';
		$_POST['newspack_checkout_nonce']         = 'not-a-nonce';
		$this->set_mock_session();

		// Outside AJAX, wp_send_json_error() calls the plain PHP die() and would halt the test
		// runner; forcing AJAX routes it through wp_die(), which this handler turns into a
		// catchable exception. Both filters are removed in the finally so they cannot leak
		// wp_doing_ajax()==true or this handler into later tests.
		$doing_ajax  = '__return_true';
		$die_handler = function () {
			return function () {
				throw new \WPDieException( 'wp_die' );
			};
		};
		add_filter( 'wp_doing_ajax', $doing_ajax );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		try {
			\Newspack_Blocks\Modal_Checkout::process_checkout_action();
			$this->fail( 'An invalid nonce should stop the handler.' );
		} catch ( \WPDieException $e ) {
			// Expected: the handler ended the request before trusting the flag.
		} finally {
			remove_filter( 'wp_doing_ajax', $doing_ajax );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
		}

		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::cart_needs_payment( true ) );
		$this->assertArrayNotHasKey( 'woocommerce_checkout_update_totals', $_POST );
		$this->assertFalse( has_action( 'shutdown', [ \Newspack_Blocks\Modal_Checkout::class, 'merge_concurrent_session_writes' ] ) );
	}

	/**
	 * A logged-out reader whose cart holds a subscription has to register or sign in:
	 * WooCommerce Subscriptions needs a customer on the order, so the purchase cannot
	 * complete as a guest. This backstops the modal's own auth prompt for a request that
	 * reaches checkout without it.
	 */
	public function test_skip_account_creation_requires_registration_for_logged_out_subscription() {
		$_REQUEST['modal_checkout']       = '1';
		\WC_Subscriptions_Cart::$contains = true;
		wp_set_current_user( 0 );

		\Newspack_Blocks\Modal_Checkout::skip_account_creation( [ 'createaccount' => 1 ] );

		$this->assertTrue(
			(bool) apply_filters( 'woocommerce_checkout_registration_required', false ),
			'A logged-out subscription checkout must require registration.'
		);
	}

	/**
	 * The subscription gate is for logged-out readers only. A signed-in subscriber already
	 * has a customer to bill against, so registration is not forced on them.
	 */
	public function test_skip_account_creation_does_not_require_registration_for_logged_in_subscriber() {
		$subscriber_id                    = self::factory()->user->create( [ 'user_email' => 'subscriber@example.test' ] );
		$_REQUEST['modal_checkout']       = '1';
		\WC_Subscriptions_Cart::$contains = true;
		wp_set_current_user( $subscriber_id );

		// No billing_email: posting the subscriber's own existing address would let the
		// generic existing-email branch skip registration too, masking whether the
		// logged-out guard is what holds. Omitting it isolates the subscription gate.
		\Newspack_Blocks\Modal_Checkout::skip_account_creation( [ 'createaccount' => 1 ] );

		$this->assertFalse(
			(bool) apply_filters( 'woocommerce_checkout_registration_required', false ),
			'A signed-in subscriber must not be forced to register.'
		);
	}

	/**
	 * A one-time purchase on an email that already has an account still completes as a guest
	 * order; only a subscription forces authentication. Nothing joins that order to the
	 * account automatically.
	 */
	public function test_skip_account_creation_keeps_guest_checkout_for_non_subscription_existing_email() {
		self::factory()->user->create( [ 'user_email' => 'returning@example.test' ] );
		$_REQUEST['modal_checkout']       = '1';
		\WC_Subscriptions_Cart::$contains = false;
		wp_set_current_user( 0 );

		$data = \Newspack_Blocks\Modal_Checkout::skip_account_creation(
			[
				'createaccount' => 1,
				'billing_email' => 'returning@example.test',
			]
		);

		$this->assertSame( 0, $data['createaccount'] );
		$this->assertFalse(
			(bool) apply_filters( 'woocommerce_checkout_registration_required', false ),
			'A one-time existing-email checkout stays a guest order.'
		);
	}

	/**
	 * The subscription gate takes precedence over the guest-checkout path. A logged-out
	 * reader buying a subscription whose email already has an account must still be required
	 * to register, so the order never reaches WooCommerce Subscriptions without a customer.
	 */
	public function test_skip_account_creation_requires_registration_for_logged_out_subscription_with_existing_account() {
		self::factory()->user->create( [ 'user_email' => 'returning@example.test' ] );
		$_REQUEST['modal_checkout']       = '1';
		\WC_Subscriptions_Cart::$contains = true;
		wp_set_current_user( 0 );

		\Newspack_Blocks\Modal_Checkout::skip_account_creation(
			[
				'createaccount' => 1,
				'billing_email' => 'returning@example.test',
			]
		);

		$this->assertTrue(
			(bool) apply_filters( 'woocommerce_checkout_registration_required', false ),
			'A logged-out subscription checkout must require registration even when the email already has an account.'
		);
	}

	// Runs the handler to completion, which defines WOOCOMMERCE_CHECKOUT process-globally
	// via wc_maybe_define_constant(). That define cannot be undone in tear_down(), so any
	// later test that drives process_checkout_action() would hit the defined() early-return
	// at class-modal-checkout.php and never reach process_checkout(). Keep this test last,
	// or give a future full-flow test its own process.
	public function test_checkout_action_with_valid_nonce_trusts_validation_only() {
		$_REQUEST['modal_checkout']               = '1';
		$_POST['is_validation_only']              = '1';
		$_POST['newspack_blocks_checkout_action'] = '1';
		$_POST['newspack_checkout_nonce']         = wp_create_nonce( 'newspack_modal_checkout_nonce' );

		WC()->cart = new class() {
			/**
			 * The cart has items.
			 *
			 * @return bool
			 */
			public function is_empty() {
				return false;
			}
		};

		$this->set_mock_session();

		\Newspack_Blocks\Modal_Checkout::process_checkout_action();

		// The merge must run before WooCommerce saves the session at shutdown priority 20.
		$this->assertSame( 19, has_action( 'shutdown', [ \Newspack_Blocks\Modal_Checkout::class, 'merge_concurrent_session_writes' ] ) );
		$this->assertSame( 1, WC()->process_checkout_calls );
		$this->assertSame( '1', $_POST['woocommerce_checkout_update_totals'] );
		$this->assertSame(
			[
				'needs_payment'  => false,
				'verify_captcha' => false,
				'createaccount'  => 0,
			],
			$this->checkout_filter_outcomes()
		);
	}

	/**
	 * Replace the cart with one that is empty or not.
	 *
	 * @param bool $is_empty Whether the cart is empty.
	 */
	private function mock_cart( $is_empty ) {
		WC()->cart = new class( $is_empty ) {
			/**
			 * Whether the cart is empty.
			 *
			 * @var bool
			 */
			private $is_empty;
			/**
			 * Keep the state.
			 *
			 * @param bool $is_empty Whether the cart is empty.
			 */
			public function __construct( $is_empty ) {
				$this->is_empty = $is_empty;
			}
			/**
			 * Whether the cart is empty.
			 *
			 * @return bool
			 */
			public function is_empty() {
				return $this->is_empty;
			}
		};
	}

	/**
	 * Rendering the cart page prints and forgets WooCommerce's notices, so the request that
	 * only prepares the cart must not render it when there are errors for the modal to show.
	 */
	public function test_cart_setup_request_keeps_the_errors_of_an_empty_cart() {
		$this->assertSame( PHP_INT_MAX, has_action( 'template_redirect', [ \Newspack_Blocks\Modal_Checkout::class, 'keep_cart_errors_for_modal' ] ) );

		$this->mock_cart( true );
		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::should_keep_cart_errors(), 'A reader opening the cart page sees it as usual.' );

		$_SERVER['HTTP_X_NEWSPACK_CART_SETUP'] = '1';
		$this->assertTrue( \Newspack_Blocks\Modal_Checkout::should_keep_cart_errors() );

		$this->mock_cart( false );
		$this->assertFalse( \Newspack_Blocks\Modal_Checkout::should_keep_cart_errors(), 'A cart that was built goes on to the checkout.' );
	}

	/**
	 * The modal shows each of WooCommerce's errors once, as text, and no later page repeats them.
	 */
	public function test_modal_error_messages_are_woocommerce_errors() {
		wc_add_notice( '&quot;Plan&quot; could not be added. Please enter at least <span class="amount">&#36;100.00</span>.', 'error' );
		wc_add_notice( 'Order #12 has not been added to the cart.', 'error' );
		wc_add_notice( 'Order #12 has not been added to the cart.', 'error' );
		wc_add_notice( 'Your cart is empty.', 'notice' );

		$this->assertSame(
			[
				'&quot;Plan&quot; could not be added. Please enter at least &#36;100.00.',
				'Order #12 has not been added to the cart.',
			],
			\Newspack_Blocks\Modal_Checkout::take_error_messages( 'pay_order' )
		);
		$this->assertSame( [], wc_get_notices() );
	}

	/**
	 * Without a WooCommerce error, only an order payment is a dead end: trying it again
	 * can't succeed, while another checkout might.
	 */
	public function test_modal_error_message_without_a_woocommerce_error() {
		foreach ( [ 'pay_order', 'subscription_renewal', 'donation_renewal' ] as $action_type ) {
			$this->assertStringContainsString( 'contact us', \Newspack_Blocks\Modal_Checkout::take_error_messages( $action_type )[0] );
		}
		$this->assertStringContainsString( 'try again', \Newspack_Blocks\Modal_Checkout::take_error_messages( '' )[0] );
	}
}
