<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

// WooCommerce's plugin path constant. Code under test uses it both to locate
// WC files and as an "is WooCommerce loaded" proxy; the mocks below stand in
// for the files themselves, so nothing ever reads the path.
if ( ! defined( 'WC_ABSPATH' ) ) {
	define( 'WC_ABSPATH', '/woocommerce/' );
}

/**
 * Minimal mock for WC_Payment_Token, used when WooCommerce is not loaded in the test environment.
 */
class WC_Payment_Token {
	private $gateway_id;
	public function __construct( $gateway_id ) {
		$this->gateway_id = $gateway_id;
	}
	public function get_gateway_id() {
		return $this->gateway_id;
	}
}

/**
 * Credit-card token mirroring the WC_Payment_Token_CC surface production reads.
 * Both construction styles the real class allows are supported: the positional
 * form for fixtures that stage a card inline, and the setter form for tests that
 * build one up and save() it into the store.
 */
class WC_Payment_Token_CC extends WC_Payment_Token {
	private $data = [
		'id'           => 0,
		'token'        => '',
		'gateway_id'   => '',
		'card_type'    => '',
		'last4'        => '',
		'expiry_month' => '',
		'expiry_year'  => '',
		'user_id'      => 0,
		'default'      => false,
	];
	/**
	 * Number of save() calls, so tests can assert that unchanged tokens are not written.
	 *
	 * @var int
	 */
	public $save_calls = 0;
	/**
	 * When set, save() throws the way WC_Payment_Token_Data_Store::update() does on a token that fails validation.
	 *
	 * @var bool
	 */
	public $throw_on_save = false;
	public function __construct( $card_type = '', $last4 = '', $token = '', $user_id = 0, $gateway_id = '' ) {
		parent::__construct( $gateway_id );
		$this->data['card_type']  = $card_type;
		$this->data['last4']      = $last4;
		$this->data['token']      = $token;
		$this->data['user_id']    = (int) $user_id;
		$this->data['gateway_id'] = $gateway_id;
	}
	public function get_id() {
		return $this->data['id'];
	}
	public function get_token() {
		return $this->data['token'];
	}
	public function set_token( $token ) {
		$this->data['token'] = $token;
	}
	public function get_gateway_id() {
		return $this->data['gateway_id'];
	}
	public function set_gateway_id( $gateway_id ) {
		$this->data['gateway_id'] = $gateway_id;
	}
	/**
	 * Card brand.
	 *
	 * @param string $context Unused; accepted so the 'edit'-context reads match WC_Data getters.
	 */
	public function get_card_type( $context = 'view' ) {
		return $this->data['card_type'];
	}
	public function set_card_type( $card_type ) {
		$this->data['card_type'] = $card_type;
	}
	/**
	 * Last four digits of the card.
	 *
	 * @param string $context Unused; accepted so the 'edit'-context reads match WC_Data getters.
	 */
	public function get_last4( $context = 'view' ) {
		return $this->data['last4'];
	}
	public function set_last4( $last4 ) {
		$this->data['last4'] = $last4;
	}
	/**
	 * Expiry month.
	 *
	 * @param string $context Unused; accepted so the 'edit'-context reads match WC_Data getters.
	 */
	public function get_expiry_month( $context = 'view' ) {
		return $this->data['expiry_month'];
	}
	/**
	 * WooCommerce stores the month zero-padded ('02'), so mirror that here.
	 *
	 * @param string|int $month Expiry month.
	 */
	public function set_expiry_month( $month ) {
		$this->data['expiry_month'] = str_pad( (string) $month, 2, '0', STR_PAD_LEFT );
	}
	/**
	 * Expiry year.
	 *
	 * @param string $context Unused; accepted so the 'edit'-context reads match WC_Data getters.
	 */
	public function get_expiry_year( $context = 'view' ) {
		return $this->data['expiry_year'];
	}
	public function set_expiry_year( $year ) {
		$this->data['expiry_year'] = (string) $year;
	}
	public function get_user_id() {
		return $this->data['user_id'];
	}
	public function set_user_id( $user_id ) {
		$this->data['user_id'] = (int) $user_id;
	}
	public function is_default() {
		return (bool) $this->data['default'];
	}
	public function set_default( $default ) {
		$this->data['default'] = (bool) $default;
	}
	public function get_display_name() {
		return trim( $this->data['card_type'] . ' ending in ' . $this->data['last4'] );
	}
	/**
	 * Writes the token into the store, assigning an ID the way the real data
	 * store does. A token a fixture staged into the store directly keeps the key
	 * it was staged under, so a save never duplicates it.
	 *
	 * @throws Exception When $throw_on_save is set.
	 */
	public function save() {
		if ( $this->throw_on_save ) {
			throw new Exception( 'Invalid or missing payment token fields.' );
		}
		$this->save_calls++;
		if ( ! $this->data['id'] ) {
			$staged_key       = array_search( $this, WC_Payment_Tokens::$tokens, true );
			$this->data['id'] = false !== $staged_key ? $staged_key : count( WC_Payment_Tokens::$tokens ) + 1;
		}
		WC_Payment_Tokens::$tokens[ $this->data['id'] ] = $this;
		return $this->data['id'];
	}
}

class WC_Payment_Tokens {
	public static $tokens = [];
	public static function get( $token_id ) {
		return self::$tokens[ $token_id ] ?? null;
	}
	/**
	 * Faithful to WC_Payment_Tokens::get_tokens() for the args Newspack uses.
	 * Like the real data store, a falsy user_id adds no user predicate (so every
	 * user's tokens come back), and gateway_id / type filter only when non-empty.
	 * Does not run the woocommerce_get_customer_payment_tokens filter.
	 *
	 * @param array $args Query args: user_id, gateway_id, type, limit.
	 */
	public static function get_tokens( $args ) {
		$user_id    = (int) ( $args['user_id'] ?? 0 );
		$gateway_id = (string) ( $args['gateway_id'] ?? '' );
		$type       = (string) ( $args['type'] ?? '' );
		return array_filter(
			self::$tokens,
			function ( $token ) use ( $user_id, $gateway_id, $type ) {
				if ( $user_id && ( ! method_exists( $token, 'get_user_id' ) || (int) $token->get_user_id() !== $user_id ) ) {
					return false;
				}
				if ( '' !== $gateway_id && $token->get_gateway_id() !== $gateway_id ) {
					return false;
				}
				if ( 'CC' === $type && ! $token instanceof WC_Payment_Token_CC ) {
					return false;
				}
				return true;
			}
		);
	}
	/**
	 * Faithful to WC_Payment_Tokens::get_customer_tokens(): customers below 1
	 * (guests) get an empty array, a non-empty $gateway_id restricts the result
	 * to that gateway's tokens, and the result runs through the
	 * woocommerce_get_customer_payment_tokens filter, which gateways hook.
	 *
	 * @param int    $customer_id Customer ID.
	 * @param string $gateway_id  Optional gateway ID filter.
	 */
	public static function get_customer_tokens( $customer_id, $gateway_id = '' ) {
		if ( $customer_id < 1 ) {
			return [];
		}
		$tokens = array_filter(
			self::$tokens,
			function ( $token ) use ( $customer_id, $gateway_id ) {
				if ( ! method_exists( $token, 'get_user_id' ) || (int) $token->get_user_id() !== (int) $customer_id ) {
					return false;
				}
				return '' === $gateway_id || $token->get_gateway_id() === $gateway_id;
			}
		);
		return apply_filters( 'woocommerce_get_customer_payment_tokens', $tokens, $customer_id, $gateway_id );
	}
	/**
	 * Faithful to WC_Payment_Tokens::set_users_default(): exactly one of the
	 * customer's tokens ends up flagged default, the rest are cleared.
	 *
	 * @param int $user_id  Customer ID.
	 * @param int $token_id Token ID to make default.
	 */
	public static function set_users_default( $user_id, $token_id ) {
		foreach ( self::$tokens as $token ) {
			if ( (int) $token->get_user_id() === (int) $user_id ) {
				$token->set_default( $token->get_id() === (int) $token_id );
			}
		}
	}
}

/**
 * Faithful to wc_get_credit_card_type_label(): normalizes case and -/_ to
 * spaces, maps known types through the labels array (note the real map keys on
 * "american express", not Stripe's "amex" slug), and falls back to ucwords.
 * The woocommerce_credit_card_type_labels / woocommerce_get_credit_card_type_label
 * filters are not applied.
 *
 * @param string $type Card type slug.
 */
function wc_get_credit_card_type_label( $type ) {
	$type   = strtolower( str_replace( [ '-', '_' ], ' ', (string) $type ) );
	$labels = [
		'mastercard'       => 'MasterCard',
		'visa'             => 'Visa',
		'discover'         => 'Discover',
		'american express' => 'American Express',
		'cartes bancaires' => 'Cartes Bancaires',
		'diners'           => 'Diners',
		'jcb'              => 'JCB',
	];
	return $labels[ $type ] ?? ucwords( $type );
}

class WC_Install {
	public static function create_pages() {
		return true;
	}
}

class WC_Gateway_Stripe {
	public $enabled         = 'yes';
	private static $options = [];
	public function update_option( $key, $value ) {
		self::$options[ $key ] = $value;
	}
	public static function get_option( $key ) {
		if ( isset( self::$options[ $key ] ) ) {
			return self::$options[ $key ];
		}
		return null;
	}
	public static function reset_testing_options() {
		self::$options = [];
	}
}

require_once __DIR__ . '/wc-stripe-mock.php';

class WC_Stripe_Feature_Flags {
	public static function is_upe_checkout_enabled() {
		return true;
	}
}

class WC_Stripe_Helper {
	public static $settings     = [];
	public static $update_calls = 0;
	public static function get_stripe_settings() {
		return self::$settings;
	}
	public static function update_main_stripe_settings( $options ) {
		self::$settings = $options;
		self::$update_calls++;
	}
	public static function reset_testing_settings() {
		self::$settings     = [];
		self::$update_calls = 0;
	}
}

class WC_Payment_Gateways {
	private static $gateways = [];
	public static function instance() {
		return new WC_Payment_Gateways();
	}
	public function init() {
		self::$gateways = [ 'stripe' => new WC_Gateway_Stripe() ];
	}
	public function payment_gateways() {
		return self::$gateways;
	}
}

class WC_DateTime extends DateTime {
	/**
	 * Like real WC_DateTime, format the time in its own timezone, not in UTC. A
	 * fixture date carries a timezone when it names one, as in
	 * '2025-12-31 22:00:00 America/New_York'.
	 *
	 * @param string $format Date format.
	 */
	public function date( $format ) {
		return gmdate( $format, $this->getOffsetTimestamp() );
	}
	public function date_i18n( $format = 'Y-m-d' ) {
		return $this->date( $format );
	}
	public function getOffsetTimestamp() {
		return $this->getTimestamp() + $this->getOffset();
	}
}

class WC_Customer {
	public $data = [];
	public function __construct( $user_id ) {
		// Real WC_Customer is backed by the WP user, and its date_created IS
		// that user's user_registered. Deriving it here rather than stamping
		// "now" keeps the two readings of a reader's registration date (the
		// legacy pipeline reads the customer, the new one reads the user)
		// from disagreeing by a second at a boundary.
		$user = get_userdata( $user_id );
		$this->data = [
			'user_id'      => $user_id,
			'date_created' => $user && ! empty( $user->user_registered ) ? $user->user_registered : gmdate( 'Y-m-d H:i:s' ),
		];
	}
	public function get_id() {
		return $this->data['user_id'];
	}
	public function get_date_created() {
		return new WC_DateTime( $this->data['date_created'] );
	}
	public function get_total_spent() {
		return get_user_meta( $this->get_id(), 'wc_total_spent', true );
	}
	public function get_billing_first_name() {
		return get_user_meta( $this->get_id(), 'first_name', true );
	}
	public function get_billing_last_name() {
		return get_user_meta( $this->get_id(), 'last_name', true );
	}
	public function get_email() {
		return get_userdata( $this->get_id() )->user_email;
	}
	public function get_billing_email() {
		return $this->data['billing_email'] ?? '';
	}
	public function set_billing_email( $email ) {
		$this->data['billing_email'] = $email;
	}
	public function get_billing() {
		return [];
	}
	public function get_shipping() {
		return [];
	}
	public function get_is_paying_customer() {
		return false;
	}
	public function get_shipping_address_1() {
		return (string) ( $this->data['shipping_address_1'] ?? get_user_meta( $this->get_id(), 'shipping_address_1', true ) );
	}
	public function set_shipping_address_1( $address ) {
		$this->data['shipping_address_1'] = (string) $address;
	}
	public function get_order_count() {
		// Real WC counts the orders the customer placed; the mock counts its own order store.
		global $orders_database;
		$count = 0;
		foreach ( (array) $orders_database as $order ) {
			if ( (int) $order->get_customer_id() === (int) $this->get_id() ) {
				++$count;
			}
		}
		return $count;
	}
	public function save() {}
}

$orders_database = [];
$subscriptions_database = [];
$products_database = [];
$order_items_database = [];
$wc_mock_notices = [];
// Mock registry: product_id => array of grouped-parent product IDs (NPPM-2926).
global $wcs_grouped_parents;
$wcs_grouped_parents = [];
// Whether the current mock "request" is on a single-product page. Real
// WooCommerce derives is_product() from WP_Query; standing up a full product
// page query per test is overkill, so tests toggle this flag directly instead.
$wc_mock_is_product = false;

/**
 * Reset the order-item lookup table.
 *
 * Every WC_Order_Item_Product construction across the whole suite registers
 * itself in $order_items_database (mirroring WooCommerce, where order item IDs
 * are globally unique), and test fixtures reuse low integer IDs across files.
 * Newspack_Request_Memo_Reset already clears the table before each test; call
 * this only to clear it partway through one.
 */
function wc_mocks_reset_order_items() {
	global $order_items_database;
	$order_items_database = [];
}

/**
 * Reset the notices recorded by the wc_add_notice() mock.
 *
 * The mock is defined unconditionally, which flips every
 * function_exists( 'wc_add_notice' ) gate in production code from "skip" to
 * "execute" for the whole suite — any test exercising such a path should call
 * this from set_up() so it never asserts against another test's notices.
 */
function wc_mocks_reset_notices() {
	global $wc_mock_notices;
	$wc_mock_notices = [];
}

/**
 * Mock of WooCommerce's is_product() conditional tag.
 *
 * Defined unconditionally like wc_add_notice() above, so any
 * function_exists( 'is_product' ) or direct call in production code executes
 * against this mock for the whole suite. Reads the flag tests set via
 * wc_mocks_set_is_product(); defaults to false (not a product page).
 *
 * @return bool
 */
function is_product() {
	global $wc_mock_is_product;
	return ! empty( $wc_mock_is_product );
}

/**
 * Toggle the is_product() mock for the current test.
 *
 * @param bool $is_product Whether the mock "request" is on a single-product page.
 */
function wc_mocks_set_is_product( $is_product ) {
	global $wc_mock_is_product;
	$wc_mock_is_product = $is_product;
}

/**
 * Recording mock of WooCommerce's admin meta-box error bag, the channel a save
 * handler uses to tell the admin why their edit did not take. Errors land on
 * the $wc_mock_meta_box_errors global so tests can assert them.
 *
 * Defined unconditionally, so any class_exists( 'WC_Admin_Meta_Boxes' ) gate in
 * production code executes against this mock for the whole suite; a test
 * asserting on it should call wc_mocks_reset_meta_box_errors() from set_up().
 */
class WC_Admin_Meta_Boxes {
	/**
	 * Record an error for display on the next admin screen.
	 *
	 * @param string $text Error message.
	 */
	public static function add_error( $text ) {
		global $wc_mock_meta_box_errors;
		$wc_mock_meta_box_errors[] = $text;
	}
}

/**
 * Reset the errors recorded by the WC_Admin_Meta_Boxes mock.
 */
function wc_mocks_reset_meta_box_errors() {
	global $wc_mock_meta_box_errors;
	$wc_mock_meta_box_errors = [];
}

/**
 * Stand-in for WooCommerce's WC_Data_Exception, thrown by data setters that
 * reject their input.
 */
class WC_Data_Exception extends Exception {
	/**
	 * Machine-readable error code.
	 *
	 * @var string
	 */
	private $error_code;

	/**
	 * Constructor.
	 *
	 * @param string $code    Machine-readable error code.
	 * @param string $message Human-readable message.
	 */
	public function __construct( $code, $message ) {
		$this->error_code = $code;
		parent::__construct( $message );
	}

	/**
	 * Machine-readable error code.
	 *
	 * @return string
	 */
	public function getErrorCode() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return $this->error_code;
	}
}

class WC_Order_Item_Product implements ArrayAccess {
	private $data = [];
	private $meta = [];
	public function __construct( $data = [] ) {
		$this->data = $data;
		if ( isset( $data['meta'] ) ) {
			$this->meta = $data['meta'];
		}
		// Mirror wc_order_items: order item IDs are globally unique, and
		// WC_Order_Factory::get_order_item() resolves them without an order scope.
		if ( ! empty( $data['id'] ) ) {
			global $order_items_database;
			$order_items_database[ (int) $data['id'] ] = $this;
		}
	}
	/**
	 * Real WC_Order_Item implements ArrayAccess with an asymmetry this mock
	 * must preserve: offsetGet() resolves getter-backed virtual keys (so
	 * `$item['type']` returns 'line_item'), but offsetExists() reports only
	 * keys actually present in the item's data — `isset( $item['type'] )` is
	 * FALSE on a real order item. Consumers must therefore read such keys
	 * bare, never behind isset()/`??`.
	 *
	 * @param mixed $offset Array key.
	 */
	#[\ReturnTypeWillChange]
	public function offsetExists( $offset ) {
		return array_key_exists( $offset, $this->data );
	}
	/**
	 * Array read, delegated to the matching getter like real WC_Order_Item.
	 *
	 * @param mixed $offset Array key.
	 */
	#[\ReturnTypeWillChange]
	public function offsetGet( $offset ) {
		if ( is_callable( [ $this, "get_$offset" ] ) ) {
			return $this->{"get_$offset"}();
		}
		return $this->data[ $offset ] ?? null;
	}
	/**
	 * Array write, stored on the raw data like real WC_Order_Item's setters.
	 *
	 * @param mixed $offset Array key.
	 * @param mixed $value  Value to set.
	 */
	#[\ReturnTypeWillChange]
	public function offsetSet( $offset, $value ) {
		$this->data[ $offset ] = $value;
	}
	/**
	 * Array unset.
	 *
	 * @param mixed $offset Array key.
	 */
	#[\ReturnTypeWillChange]
	public function offsetUnset( $offset ) {
		unset( $this->data[ $offset ] );
	}
	/**
	 * Real WC_Order_Item_Product::get_type() is always 'line_item'.
	 */
	public function get_type() {
		return $this->data['type'] ?? 'line_item';
	}
	public function get_name() {
		return $this->data['name'] ?? '';
	}
	public function get_product_id() {
		return $this->data['product_id'] ?? 0;
	}
	public function get_variation_id() {
		return $this->data['variation_id'] ?? 0;
	}
	/**
	 * Real WC_Order_Item_Product::set_product_id() rejects any ID that is not a
	 * `product` post — a variation is `product_variation` — by throwing
	 * WC_Data_Exception *before* assigning the prop, so the ID is silently
	 * dropped rather than stored. Modelling that here is what lets a test catch
	 * a variation ID being passed where a parent product ID belongs (NPPD-1876);
	 * a mock that accepted anything made the bug invisible to the suite.
	 *
	 * IDs with no registered mock product are left alone, so fixtures that use
	 * arbitrary product IDs keep working.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @throws WC_Data_Exception If the ID belongs to a variation.
	 */
	public function set_product_id( $product_id ) {
		global $products_database;
		$product = $products_database[ (int) $product_id ] ?? null;
		if ( $product_id > 0 && $product && $product->is_type( 'variation' ) ) {
			throw new WC_Data_Exception( 'order_item_product_invalid_product_id', 'Invalid product ID' );
		}
		$this->data['product_id'] = (int) $product_id;
	}
	public function set_variation_id( $variation_id ) {
		$this->data['variation_id'] = (int) $variation_id;
	}
	public function set_name( $name ) {
		$this->data['name'] = $name;
	}
	public function set_taxes( $taxes ) {
		$this->data['taxes'] = $taxes;
	}
	/**
	 * Mirror of WC_Data::set_props(): call each matching setter, collect any
	 * WC_Data_Exception into a returned WP_Error rather than letting it bubble.
	 * That swallowing is exactly how an invalid product ID reaches the database
	 * as 0 without the caller noticing.
	 *
	 * @param array $props Property => value pairs.
	 *
	 * @return true|WP_Error
	 */
	public function set_props( $props ) {
		$errors = false;
		foreach ( $props as $prop => $value ) {
			$setter = "set_$prop";
			if ( ! is_callable( [ $this, $setter ] ) ) {
				continue;
			}
			try {
				$this->{$setter}( $value );
			} catch ( WC_Data_Exception $e ) {
				if ( ! $errors ) {
					$errors = new WP_Error();
				}
				$errors->add( $e->getErrorCode(), $e->getMessage(), [ 'property_name' => $prop ] );
			}
		}
		return $errors ? $errors : true;
	}
	public function save() {
		return true;
	}
	public function get_id() {
		return $this->data['id'] ?? 0;
	}
	public function get_quantity() {
		return $this->data['quantity'] ?? 1;
	}
	public function get_subtotal() {
		return $this->data['subtotal'] ?? 0;
	}
	public function get_total() {
		return $this->data['total'] ?? 0;
	}
	public function get_total_tax() {
		return array_sum( (array) ( $this->data['taxes']['total'] ?? [] ) );
	}
	public function get_taxes() {
		return $this->data['taxes'] ?? [
			'total'    => [],
			'subtotal' => [],
		];
	}
	/**
	 * Like the real getter, resolve the variation first and fall back to the
	 * parent product, so an item linked to a variation returns the variation.
	 */
	public function get_product() {
		global $products_database;
		$product_id = $this->get_variation_id() ? $this->get_variation_id() : $this->get_product_id();
		return $products_database[ $product_id ] ?? false;
	}
	/**
	 * Real WC_Order_Item_Product::set_product() splits a variation into parent
	 * product ID + variation ID; anything else sets the product ID alone. This
	 * is the only setter that handles a variation correctly, which is why the
	 * migration CLI uses it rather than assigning `product_id` directly.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function set_product( $product ) {
		if ( $product->is_type( 'variation' ) ) {
			$this->set_product_id( $product->get_parent_id() );
			$this->set_variation_id( $product->get_id() );
		} else {
			$this->set_product_id( $product->get_id() );
		}
		$this->set_name( $product->get_name() );
	}
	public function set_quantity( $quantity ) {
		$this->data['quantity'] = $quantity;
	}
	public function set_subtotal( $subtotal ) {
		$this->data['subtotal'] = $subtotal;
	}
	public function set_total( $total ) {
		$this->data['total'] = $total;
	}
	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}
	public function add_meta_data( $key, $value, $unique = false ) {
		$this->meta[ $key ] = $value;
	}
	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}
}

class WC_Product {
	private $data = [];
	private $meta = [];
	public function __construct( $data = [] ) {
		$this->data = $data;
		if ( isset( $data['meta'] ) ) {
			$this->meta = $data['meta'];
		}
	}
	public function get_id() {
		return $this->data['id'] ?? 0;
	}
	public function get_name() {
		return $this->data['name'] ?? '';
	}
	/**
	 * WC_Product::get_title() is the post title, which for a product is its name.
	 * Rendering code reaches for the title rather than the name, so the mock has
	 * to answer both or a rendered card would fatal where production works.
	 */
	public function get_title() {
		return $this->get_name();
	}
	public function get_description() {
		return $this->data['description'] ?? '';
	}
	/**
	 * Keyed by attribute slug, as WooCommerce stores it. An "Any <attribute>"
	 * variation keeps the key with an empty value rather than dropping it.
	 */
	public function get_variation_attributes() {
		return $this->data['variation_attributes'] ?? [];
	}
	public function get_category_ids() {
		return $this->data['category_ids'] ?? [];
	}
	public function get_status() {
		return $this->data['status'] ?? 'publish';
	}
	public function is_purchasable() {
		return $this->data['purchasable'] ?? true;
	}
	public function get_type() {
		return $this->data['type'] ?? 'simple';
	}
	/**
	 * WC_Product_Subscription_Variation overrides is_type() so a
	 * `subscription_variation` answers true to `is_type( 'variation' )`. Production
	 * code relies on that alias — WC_Order_Item_Product::set_product() branches on
	 * `is_type( 'variation' )` alone — so the mock has to model it, or a test would
	 * take a different branch than the real code does.
	 *
	 * @param string|string[] $types Type or types to test.
	 *
	 * @return bool
	 */
	public function is_type( $types ) {
		$types = (array) $types;
		if ( 'subscription_variation' === $this->get_type() && in_array( 'variation', $types, true ) ) {
			return true;
		}
		return in_array( $this->get_type(), $types, true );
	}
	public function get_parent_id() {
		return $this->data['parent_id'] ?? 0;
	}
	/**
	 * WC_Product_Variation resolves its permalink through the parent, whose page
	 * is the only one a reader can buy from — the variation post has none. Code
	 * that links a product goes through here rather than get_permalink( $id ),
	 * so the mock has to model that or a test would see a URL production never
	 * emits.
	 *
	 * @return string
	 */
	public function get_permalink() {
		$parent_id = $this->get_parent_id();
		return get_permalink( $parent_id ? $parent_id : $this->get_id() );
	}
	public function get_children() {
		return $this->data['children'] ?? [];
	}
	/**
	 * Real WooCommerce lists only purchasable, visible variations, each as an array
	 * carrying its `variation_id`; every mock child counts as available.
	 */
	public function get_available_variations() {
		return array_map(
			function ( $id ) {
				return [ 'variation_id' => $id ];
			},
			$this->get_children()
		);
	}
	/**
	 * The product's data, current meta included, so a subclass constructed by ID
	 * can re-hydrate from the mock products database.
	 */
	public function get_mock_data() {
		return array_merge( $this->data, [ 'meta' => $this->meta ] );
	}
	public function get_regular_price() {
		return $this->data['regular_price'] ?? ( $this->meta['_regular_price'] ?? 0 );
	}
	/**
	 * Price reads apply their WooCommerce filters, as WC_Data::get_prop() does
	 * in `view` context. Without this, code that filters a price and code that
	 * reads one can disagree with no test able to see it. `edit` context returns
	 * the stored price unfiltered, as WC_Data::get_prop() does.
	 *
	 * @param string $context `view` or `edit`.
	 */
	public function get_price( $context = 'view' ) {
		$price = $this->data['price'] ?? ( $this->meta['_price'] ?? $this->get_regular_price() );
		if ( 'edit' === $context ) {
			return $price;
		}
		return apply_filters( 'woocommerce_product_get_price', $price, $this );
	}
	public function set_price( $price ) {
		$this->data['price'] = $price;
	}
	public function get_sale_price() {
		$sale_price = $this->data['sale_price'] ?? ( $this->meta['_sale_price'] ?? '' );
		return apply_filters( 'woocommerce_product_get_sale_price', $sale_price, $this );
	}
	/**
	 * Mirrors WC_Product::is_on_sale() — a sale price is set and undercuts the
	 * regular price.
	 */
	public function is_on_sale() {
		$sale_price = $this->get_sale_price();
		$on_sale    = '' !== (string) $sale_price && (float) $this->get_regular_price() > (float) $sale_price;
		return apply_filters( 'woocommerce_product_is_on_sale', $on_sale, $this );
	}
	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}
	/**
	 * Whether the meta key has a stored value, as WC_Data::meta_exists() answers.
	 * A stored empty string still exists, which is what tells "unset" from "no".
	 *
	 * @param string $key Meta key.
	 */
	public function meta_exists( $key ) {
		return array_key_exists( $key, $this->meta );
	}
	/**
	 * Whether the product is virtual (nothing ships). Set with the `virtual` data key.
	 */
	public function is_virtual() {
		return (bool) ( $this->data['virtual'] ?? false );
	}
	/**
	 * Stage a meta value in memory, as WC_Data::update_meta_data() does before a
	 * save(). Kept minimal — no meta-id bookkeeping — because callers read the
	 * value straight back with get_meta().
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Meta value.
	 */
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}
	/**
	 * Drop a meta value in memory, as WC_Data::delete_meta_data() does before a save().
	 *
	 * @param string $key Meta key.
	 */
	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}
	/**
	 * Persist the product back into the mock store. The object is already held by
	 * reference, so this only matters for a product built and saved without being
	 * registered first; it mirrors WC_Product::save() returning the product ID.
	 * Fires the before-save action WC_Data::save() fires, so code that adjusts a
	 * product as it is saved runs here too.
	 *
	 * @return int The product ID.
	 */
	public function save() {
		do_action( 'woocommerce_before_product_object_save', $this, null );
		global $products_database;
		$products_database[ $this->get_id() ] = $this;
		return $this->get_id();
	}
	/**
	 * Setters Donations::update_donation_product() calls on an existing product.
	 * They store into the same data the getters above read, so a test can run
	 * that method against mock products and read the results back.
	 *
	 * @param string $value Product name.
	 */
	public function set_name( $value ) {
		$this->data['name'] = $value;
	}
	public function set_regular_price( $value ) {
		$this->data['regular_price'] = $value;
	}
	public function set_children( $value ) {
		$this->data['children'] = $value;
	}
	public function set_status( $value ) {
		$this->data['status'] = $value;
	}
	public function set_virtual( $value ) {
		$this->data['virtual'] = $value;
	}
	public function set_downloadable( $value ) {
		$this->data['downloadable'] = $value;
	}
	public function set_catalog_visibility( $value ) {
		$this->data['catalog_visibility'] = $value;
	}
	public function get_catalog_visibility( $context = 'view' ) {
		return $this->data['catalog_visibility'] ?? 'visible';
	}
	public function set_sold_individually( $value ) {
		$this->data['sold_individually'] = $value;
	}
}

if ( ! function_exists( 'wc_format_decimal' ) ) {
	/**
	 * Minimal stand-in for WooCommerce's wc_format_decimal(): normalizes a numeric
	 * value to a string without trailing zeros, which is all the donation code needs.
	 *
	 * @param mixed $number Number to format.
	 * @return string
	 */
	function wc_format_decimal( $number ) {
		if ( '' === $number || null === $number ) {
			return '';
		}
		return (string) ( 0 + $number );
	}
}

class WC_Cart {
	public $cart_contents = [];
	public $needs_shipping_address = false;
	public function __construct( $cart_contents = [] ) {
		$this->cart_contents = $cart_contents;
	}
	public function needs_shipping_address() {
		return $this->needs_shipping_address;
	}
	public function get_cart() {
		return $this->cart_contents;
	}
	public function get_cart_item( $key ) {
		return $this->cart_contents[ $key ] ?? [];
	}
	public function remove_cart_item( $key ) {
		unset( $this->cart_contents[ $key ] );
		return true;
	}
}

if ( ! class_exists( 'WC_Subscriptions_Cart' ) ) {
	/**
	 * Minimal WCS cart shim: only the calculation-type flag the dynamic-pricing
	 * surface reads to distinguish the main cart pass from the recurring-totals
	 * projection pass. Deliberately omits get_recurring_cart_key — code paths
	 * guard on method_exists and skip when absent.
	 */
	class WC_Subscriptions_Cart {
		public static $calculation_type = 'none';
		public static function get_calculation_type() {
			return self::$calculation_type;
		}
		public static function set_calculation_type( $type ) {
			self::$calculation_type = $type;
			return $type;
		}
	}
}

/**
 * The post statuses `WC_Product_Query` searches when a query passes no `status`.
 */
const WC_PRODUCT_QUERY_DEFAULT_STATUSES = [ 'draft', 'pending', 'private', 'publish' ];

/**
 * Register a mock product in the global products database.
 *
 * @param array $data Product data including 'id', 'type', 'name', 'status', 'price', 'children'.
 * @return WC_Product
 */
function wc_create_mock_product( $data = [] ) {
	global $products_database;
	$product = new WC_Product( $data );
	$products_database[ $product->get_id() ] = $product;
	return $product;
}

if ( ! class_exists( 'WC_Product_Variation' ) ) {
	/**
	 * `new WC_Product_Variation( $id )` loads the variation by ID, as the real
	 * constructor does, which is how Subscriptions_Tiers rebuilds a variable
	 * subscription's variations.
	 */
	class WC_Product_Variation extends WC_Product {
		public function __construct( $id = 0 ) {
			global $products_database;
			$existing = $products_database[ $id ] ?? null;
			parent::__construct( $existing ? $existing->get_mock_data() : [ 'id' => $id ] );
		}
	}
}

/**
 * Query the mock products database.
 *
 * Supports the arguments Newspack's callers actually pass: `type` (one type or a list of
 * them), `status`, `exclude`, `limit` and `return`. Registration order stands in for real
 * WooCommerce's ordering, which none of the callers depend on. Any other filtering
 * argument is fatal rather than ignored: this mock is defined unconditionally, so a
 * caller silently getting an unfiltered result is a test that passes for the wrong reason.
 *
 * Omitting `status` is not "no status filter": `WC_Product_Query` defaults it to draft,
 * pending, private and publish, and callers rely on that default — the access-rule
 * subscription picker lists a drafted product deliberately, because readers still hold
 * subscriptions to it. Applying the same default here is what lets a test tell that
 * behaviour apart from a mock that never filtered.
 *
 * Arguments real WooCommerce discards are the exception — neither a `WC_Product_Query`
 * default var nor a mapped meta key, so ignoring one is what production does too.
 *
 * @param array $args Query args.
 * @return WC_Product[]|int[] Matching products, or their IDs with `return => 'ids'`.
 * @throws InvalidArgumentException When passed a filtering argument the mock does not implement.
 */
function wc_get_products( $args = [] ) {
	global $products_database;
	// Not every consumer of this file registers a product, and the mock is defined
	// unconditionally, so the global may still be unset when a caller lands here.
	$products_database = $products_database ?? [];
	$supported         = [ 'type', 'status', 'exclude', 'include', 'limit', 'return', 's', 'sentence', 'search_columns', 'title', 'orderby', 'order' ];
	// Passed by Donations, discarded by WooCommerce.
	$inert             = [ 'only_get_newspack_subscriptions' ];
	$unknown           = array_diff( array_keys( $args ), $supported, $inert );
	if ( ! empty( $unknown ) ) {
		throw new InvalidArgumentException(
			esc_html( 'wc_get_products mock does not implement: ' . implode( ', ', $unknown ) . '. Add it to tests/mocks/wc-mocks.php.' )
		);
	}
	$types    = isset( $args['type'] ) ? (array) $args['type'] : [];
	$statuses = isset( $args['status'] ) ? (array) $args['status'] : WC_PRODUCT_QUERY_DEFAULT_STATUSES;
	$exclude  = $args['exclude'] ?? [];
	$include  = isset( $args['include'] ) ? array_map( 'intval', (array) $args['include'] ) : null;
	// The mock matches a search as one phrase against the product name, which is how its
	// one caller searches (`sentence` on, `search_columns` set to the title).
	$search = (string) ( $args['s'] ?? '' );
	// WooCommerce passes `title` through to `WP_Query`, which matches the whole post title.
	$name = $args['title'] ?? null;
	$products = array_values(
		array_filter(
			$products_database,
			function ( $product ) use ( $types, $statuses, $exclude, $include, $search, $name ) {
				if ( ! empty( $types ) && ! $product->is_type( $types ) ) {
					return false;
				}
				if ( null !== $include && ! in_array( $product->get_id(), $include, true ) ) {
					return false;
				}
				if ( '' !== $search && false === stripos( $product->get_name(), $search ) ) {
					return false;
				}
				if ( null !== $name && 0 !== strcasecmp( $product->get_name(), $name ) ) {
					return false;
				}
				return in_array( $product->get_status(), $statuses, true ) && ! in_array( $product->get_id(), $exclude, true );
			}
		)
	);
	if ( 'title' === ( $args['orderby'] ?? '' ) ) {
		usort(
			$products,
			function ( $a, $b ) {
				return strcasecmp( $a->get_name(), $b->get_name() );
			}
		);
		if ( 'DESC' === strtoupper( $args['order'] ?? 'ASC' ) ) {
			$products = array_reverse( $products );
		}
	}
	$limit    = isset( $args['limit'] ) ? (int) $args['limit'] : -1;
	$products = $limit > 0 ? array_slice( $products, 0, $limit ) : $products;
	if ( isset( $args['return'] ) && 'ids' === $args['return'] ) {
		return array_map(
			function ( $product ) {
				return $product->get_id();
			},
			$products
		);
	}
	return $products;
}

class WC_Order {
	public $data = [];
	public $meta = [];
	public function __construct( $data ) {
		global $orders_database;
		// Real WC supports `new WC_Order( $order_id )` — re-hydrate from the mock DB.
		if ( is_numeric( $data ) ) {
			foreach ( $orders_database as $order ) {
				if ( $order->get_id() === (int) $data ) {
					$this->data = $order->data;
					$this->meta = $order->meta;
					return;
				}
			}
			$this->data = [
				'id'     => (int) $data,
				'status' => '',
				'items'  => [],
			];
			return;
		}
		$data['id'] = count( $orders_database ) + 1;
		if ( ! isset( $data['date_paid'] ) ) {
			$data['date_paid'] = gmdate( 'Y-m-d H:i:s' );
		}
		if ( ! isset( $data['items'] ) ) {
			$data['items'] = [];
		}
		$this->data = $data;
		if ( $data['status'] === 'completed' ) {
			// Update customer's total spent.
			$customer = new WC_Customer( $this->get_customer_id() );
			$total_spent = (float) $customer->get_total_spent() + (float) $this->get_total();
			update_user_meta( $customer->get_id(), 'wc_total_spent', $total_spent );
			// Add the order to the mock DB.
		}
		if ( isset( $data['meta'] ) ) {
			$this->meta = $data['meta'];
		}
		$orders_database[] = $this;
	}
	public function get_id() {
		return $this->data['id'];
	}
	public function get_edit_order_url() {
		return admin_url( 'post.php?post=' . $this->get_id() . '&action=edit' );
	}
	/**
	 * Unsaved changes, as WC_Data keeps them apart from the stored data.
	 *
	 * @var array
	 */
	public $changes = [];
	public function get_changes() {
		return $this->changes;
	}
	public function get_data() {
		return $this->data;
	}
	/**
	 * Like WC_Data, read an unsaved change before the stored value. Real WC returns
	 * 0 for a guest order; a fixture built without a customer must read the same
	 * way when another suite's query walks it.
	 */
	public function get_customer_id() {
		return $this->changes['customer_id'] ?? $this->data['customer_id'] ?? 0;
	}
	/**
	 * Like WC_Data::set_prop() on an order already read, hold the new customer as an
	 * unsaved change until save(), so get_data() keeps the stored one.
	 *
	 * @param int $customer_id Customer ID.
	 */
	public function set_customer_id( $customer_id ) {
		$customer_id = (int) $customer_id;
		if ( $customer_id !== ( $this->data['customer_id'] ?? 0 ) || array_key_exists( 'customer_id', $this->changes ) ) {
			$this->changes['customer_id'] = $customer_id;
		}
	}
	/**
	 * Billing setters, as flat data keys the getters read back.
	 *
	 * @param string $name      Method name.
	 * @param array  $arguments Arguments.
	 *
	 * @throws BadMethodCallException For any other undefined method.
	 */
	public function __call( $name, $arguments ) {
		if ( 0 === strpos( $name, 'set_billing_' ) || 0 === strpos( $name, 'set_shipping_' ) ) {
			$this->data[ substr( $name, 4 ) ] = $arguments[0] ?? '';
			return;
		}
		if ( 0 === strpos( $name, 'get_shipping_' ) ) {
			return $this->data[ substr( $name, 4 ) ] ?? '';
		}
		throw new BadMethodCallException( sprintf( 'Call to undefined method %s::%s()', __CLASS__, $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
	/**
	 * An address, from the flat data keys the setters write.
	 *
	 * @param string $type 'billing' or 'shipping'.
	 * @return array
	 */
	public function get_address( $type = 'billing' ) {
		$address = [];
		foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ] as $field ) {
			$address[ $field ] = (string) ( $this->data[ $type . '_' . $field ] ?? '' );
		}
		return $address;
	}
	public function get_user() {
		return $this->get_customer_id() ? get_user_by( 'id', $this->get_customer_id() ) : false;
	}
	public function get_meta( $field_name ) {
		return isset( $this->meta[ $field_name ] ) ? $this->meta[ $field_name ] : '';
	}
	public function has_status( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			$statuses = [ $statuses ];
		}
		return in_array( $this->data['status'], $statuses, true );
	}
	/**
	 * Like the real getter, return only the item types asked for, line items by
	 * default. A fixture item without a type reads as a line item.
	 *
	 * @param string|string[] $types Item types.
	 */
	public function get_items( $types = 'line_item' ) {
		$types = (array) $types;
		return array_filter(
			(array) ( $this->data['items'] ?? [] ),
			function ( $item ) use ( $types ) {
				return in_array( is_object( $item ) && method_exists( $item, 'get_type' ) ? $item->get_type() : 'line_item', $types, true );
			}
		);
	}
	/**
	 * Whether the order holds an item of a type, as real WC finds a refund's line by
	 * the refunded item's ID among refund lines of that type.
	 *
	 * @param int    $item_id   Item ID.
	 * @param string $item_type Item type.
	 */
	private function has_item( $item_id, $item_type ) {
		foreach ( $this->get_items( $item_type ) as $item ) {
			if ( is_object( $item ) && (int) $item->get_id() === (int) $item_id ) {
				return true;
			}
		}
		return false;
	}
	public function get_date_paid() {
		if ( empty( $this->data['date_paid'] ) ) {
			return null;
		}
		return new WC_DateTime( $this->data['date_paid'] );
	}
	public function get_date_created() {
		// Fall back to date_paid like fixtures that predate the date_created key.
		$date_created = $this->data['date_created'] ?? $this->data['date_paid'];
		if ( empty( $date_created ) ) {
			return null;
		}
		return new WC_DateTime( $date_created );
	}
	public function get_date_completed() {
		return new WC_DateTime( $this->data['date_completed'] );
	}
	/**
	 * Real WC_Abstract_Order returns '0' for an order with no total set; without
	 * a default a fixture that omits it raises an undefined-key warning instead.
	 */
	public function get_total() {
		return $this->data['total'] ?? 0;
	}
	public function get_subtotal() {
		return $this->data['subtotal'] ?? 0;
	}
	public function get_status() {
		return $this->data['status'];
	}
	public function get_type() {
		return 'shop_order';
	}
	public function get_coupon_codes() {
		return $this->data['coupon_codes'] ?? [];
	}
	public function update_meta_data( $field_name, $value ) {
		$this->meta[ $field_name ] = $value;
	}
	public function add_meta_data( $field_name, $value, $unique = false ) {
		if ( $unique || ! isset( $this->meta[ $field_name ] ) ) {
			$this->meta[ $field_name ] = $value;
		}
	}
	public function delete_meta_data( $field_name ) {
		unset( $this->meta[ $field_name ] );
	}
	public function meta_exists( $field_name ) {
		return isset( $this->meta[ $field_name ] );
	}
	/**
	 * Counts calls so tests can pin that a meta write is followed by persistence.
	 * The mock cannot model real persistence: wc_get_order() hands back the same
	 * instance, so unsaved meta looks saved. Real WC hydrates a fresh order per
	 * lookup and discards unsaved meta at end of request.
	 *
	 * @var int
	 */
	public $save_calls = 0;
	/**
	 * Counts the call and, like WC_Data::apply_changes(), stores the unsaved changes.
	 */
	public function save() {
		$this->save_calls++;
		$this->data    = array_replace( $this->data, $this->changes );
		$this->changes = [];
		return true;
	}
	/**
	 * Counts calls like save(), for code that persists meta alone.
	 *
	 * @var int
	 */
	public $save_meta_data_calls = 0;
	public function save_meta_data() {
		$this->save_meta_data_calls++;
	}
	public function get_billing_email() {
		return $this->data['billing_email'] ?? '';
	}
	public function get_currency() {
		return $this->data['currency'] ?? '';
	}
	public function get_total_refunded() {
		return (float) ( $this->data['total_refunded'] ?? 0 );
	}
	/**
	 * The amount refunded on an item of a type, before tax, from `refunded_items` keyed by item ID.
	 *
	 * @param int    $item_id   Item ID.
	 * @param string $item_type Item type.
	 */
	public function get_total_refunded_for_item( $item_id, $item_type = 'line_item' ) {
		return $this->has_item( $item_id, $item_type ) ? (float) ( $this->data['refunded_items'][ $item_id ] ?? 0 ) : 0.0;
	}
	/**
	 * The tax refunded on an item of a type for a tax rate, from `refunded_item_taxes` keyed by item ID, then rate ID.
	 *
	 * @param int    $item_id   Item ID.
	 * @param int    $tax_id    Tax rate ID.
	 * @param string $item_type Item type.
	 */
	public function get_tax_refunded_for_item( $item_id, $tax_id, $item_type = 'line_item' ) {
		return $this->has_item( $item_id, $item_type ) ? (float) ( $this->data['refunded_item_taxes'][ $item_id ][ $tax_id ] ?? 0 ) : 0.0;
	}
	public function is_paid() {
		// Real wc_order_is_paid_statuses(): processing and completed.
		return $this->has_status( [ 'processing', 'completed' ] );
	}
	public function add_order_note( $note ) {
		$this->data['order_notes'][] = $note;
		return count( $this->data['order_notes'] );
	}
	/**
	 * Whether the order ships, staged by `needs_shipping_address`.
	 */
	public function needs_shipping_address() {
		return ! empty( $this->data['needs_shipping_address'] );
	}
	/**
	 * Faithful to WC_Order::needs_payment(): an order awaits payment while it is
	 * pending or failed and there is an amount to pay.
	 */
	public function needs_payment() {
		return in_array( $this->data['status'], [ 'pending', 'failed' ], true ) && (float) $this->get_total() > 0;
	}
	public function get_checkout_payment_url() {
		return 'https://example.test/checkout/order-pay/' . $this->get_id() . '/?pay_for_order=true&key=' . $this->get_order_key();
	}
	public function get_order_key() {
		return $this->data['order_key'] ?? 'wc_order_' . $this->get_id();
	}
	public function get_order_number() {
		// Real WC filters the number (woocommerce_order_number), which sequential
		// numbering plugins use to make it differ from the ID.
		return (string) ( $this->data['order_number'] ?? $this->get_id() );
	}
	/**
	 * Accepts a gateway object or id string, like the real setter.
	 *
	 * @param object|string $payment_method Gateway instance (with an `id`) or gateway id.
	 */
	public function set_payment_method( $payment_method ) {
		$this->data['payment_method'] = is_object( $payment_method ) ? $payment_method->id : (string) $payment_method;
	}
	public function get_payment_method() {
		return $this->data['payment_method'] ?? '';
	}
	public function get_payment_method_title() {
		return $this->data['payment_method_title'] ?? '';
	}
	public function get_payment_tokens() {
		return $this->data['payment_tokens'] ?? [];
	}
	public function get_billing_first_name() {
		return $this->data['billing_first_name'] ?? '';
	}
	public function get_billing_last_name() {
		return $this->data['billing_last_name'] ?? '';
	}
	public function get_billing_address_1() {
		return $this->data['billing_address_1'] ?? '';
	}
	public function get_billing_address_2() {
		return $this->data['billing_address_2'] ?? '';
	}
	public function get_billing_city() {
		return $this->data['billing_city'] ?? '';
	}
	public function get_billing_postcode() {
		return $this->data['billing_postcode'] ?? '';
	}
	public function get_billing_country() {
		return $this->data['billing_country'] ?? '';
	}
	/**
	 * Like the real method, strike the total through and follow it with what's left
	 * once anything was refunded, unless asked not to, and state the tax a total
	 * includes when tax is displayed inclusively.
	 *
	 * @param string $tax_display      `incl` to state the tax included.
	 * @param bool   $display_refunded Whether to show refunds.
	 */
	public function get_formatted_order_total( $tax_display = '', $display_refunded = true ) {
		$total = '$' . number_format( (float) $this->get_total(), 2 );
		$tax   = 'incl' === $tax_display && $this->get_total_tax() > 0 ? ' <small class="includes_tax">(includes $' . number_format( $this->get_total_tax(), 2 ) . ' Tax)</small>' : '';
		if ( $display_refunded && $this->get_total_refunded() > 0 ) {
			return '<del>' . $total . '</del> <ins>$' . number_format( (float) $this->get_total() - $this->get_total_refunded(), 2 ) . $tax . '</ins>';
		}
		return $total . $tax;
	}
	public function get_total_tax() {
		return (float) ( $this->data['total_tax'] ?? 0 );
	}
	/**
	 * The order's refunds, newest first, from the mock DB.
	 */
	public function get_refunds() {
		global $orders_database;
		$refunds = array_values(
			array_filter(
				(array) $orders_database,
				function ( $order ) {
					return $order instanceof WC_Order_Refund && $order->get_parent_id() === (int) $this->get_id();
				}
			)
		);
		usort(
			$refunds,
			function ( $a, $b ) {
				return $b->get_date_created()->getTimestamp() <=> $a->get_date_created()->getTimestamp();
			}
		);
		return $refunds;
	}
	public function get_view_order_url() {
		return apply_filters( 'woocommerce_get_view_order_url', $this->data['view_order_url'] ?? 'https://example.test/my-account/view-order/' . $this->get_id(), $this );
	}
	public function get_transaction_id() {
		return $this->data['transaction_id'] ?? '';
	}
	public function set_transaction_id( $transaction_id ) {
		$this->data['transaction_id'] = (string) $transaction_id;
	}
	/**
	 * Stand-in for WC_Order::update_status(): records the note and fires the status hook.
	 *
	 * @param string $status New status.
	 * @param string $note   Note.
	 */
	public function update_status( $status, $note = '' ) {
		$this->data['status'] = $status;
		if ( $note ) {
			$this->add_order_note( $note );
		}
		do_action( 'woocommerce_order_status_' . $status, $this->get_id(), $this );
		return true;
	}
	public function get_created_via() {
		return $this->data['created_via'] ?? 'checkout';
	}
	public function get_item_count() {
		return count( $this->get_items() );
	}
	public function get_date_modified() {
		return empty( $this->data['date_modified'] ) ? null : new WC_DateTime( $this->data['date_modified'] );
	}
}

/**
 * Real WC_Order_Refund extends WC_Abstract_Order, not WC_Order, so it has no
 * customer or billing getters. Its status is always 'completed', a line-item
 * refund copies the refunded items with their product IDs, and order queries
 * return refunds unless they ask for 'shop_order' only.
 */
class WC_Order_Refund {
	public $data = [];
	public function __construct( $data ) {
		global $orders_database;
		$data['id']        = count( $orders_database ) + 1;
		$this->data        = $data;
		$orders_database[] = $this;
	}
	public function get_id() {
		return $this->data['id'];
	}
	public function get_type() {
		return 'shop_order_refund';
	}
	public function get_parent_id() {
		return (int) ( $this->data['parent_id'] ?? 0 );
	}
	public function get_status() {
		return 'completed';
	}
	public function has_status( $statuses ) {
		return in_array( 'completed', (array) $statuses, true );
	}
	public function get_items() {
		return $this->data['items'] ?? [];
	}
	public function get_date_created() {
		return new WC_DateTime( $this->data['date_created'] );
	}
	public function get_date_paid() {
		return $this->get_date_created();
	}
	public function get_meta( $field_name ) {
		return $this->data['meta'][ $field_name ] ?? '';
	}
	public function update_meta_data( $field_name, $value ) {
		$this->data['meta'][ $field_name ] = $value;
	}
	public function get_amount() {
		return (string) ( $this->data['amount'] ?? 0 );
	}
	public function get_currency() {
		return $this->data['currency'] ?? 'USD';
	}
	public function get_refunded_payment() {
		return ! empty( $this->data['refunded_payment'] );
	}
}

class WC_Subscription {
	public $data = [];
	public $meta = [];
	public $orders = [];
	public $products = [];
	public function __construct( $data ) {
		$this->data = array_merge( $data, $this->data );
		if ( isset( $data['meta'] ) ) {
			$this->meta = $data['meta'];
		}
		if ( isset( $data['orders'] ) ) {
			$this->orders = $data['orders'];
			usort(
				$this->orders,
				function( $a, $b ) {
					return $b->get_date_paid()->getTimestamp() <=> $a->get_date_paid()->getTimestamp();
				}
			);
		}
		if ( isset( $data['products'] ) ) {
			$this->products = $data['products'];
		}
	}
	public function get_id() {
		return $this->data['id'];
	}
	public function get_customer_id() {
		return $this->data['customer_id'] ?? null;
	}
	public function get_user_id() {
		return $this->data['customer_id'] ?? null;
	}
	public function set_customer_id( $customer_id ) {
		$this->data['customer_id'] = (int) $customer_id;
	}
	public function get_payment_method() {
		return $this->data['payment_method'] ?? '';
	}
	/**
	 * Like WC_Subscription::set_payment_method(): an empty gateway also makes the
	 * subscription manual-renewal.
	 *
	 * @param string $payment_method Gateway ID.
	 */
	public function set_payment_method( $payment_method = '' ) {
		$this->data['payment_method'] = (string) $payment_method;
		if ( '' === (string) $payment_method ) {
			$this->data['requires_manual_renewal'] = true;
		}
	}
	public function get_payment_method_title() {
		return $this->data['payment_method_title'] ?? '';
	}
	public function get_payment_method_to_display( $context = 'view' ) {
		$label = $this->get_payment_method_title();
		return 'customer' === $context ? apply_filters( 'woocommerce_my_subscriptions_payment_method', $label, $this ) : $label;
	}
	public function get_payment_tokens() {
		return $this->data['payment_tokens'] ?? [];
	}
	/**
	 * Stageable stand-in for WC_Subscription::payment_method_supports(): pass a
	 * `payment_method_supports` array of supported features to restrict them;
	 * without it every feature is supported.
	 *
	 * @param string $feature Payment gateway feature to check.
	 */
	public function payment_method_supports( $feature ) {
		if ( isset( $this->data['payment_method_supports'] ) ) {
			return in_array( $feature, (array) $this->data['payment_method_supports'], true );
		}
		return true;
	}
	/**
	 * Real WC_Subscription::has_product() walks the line items and matches either
	 * the product ID or the variation ID — which is what lets a rule naming a
	 * variable subscription's parent accept any of its variations. Check the items
	 * first so code depending on that matching behaves as it does in production,
	 * then fall back to the fixture-supplied `products` list, which many tests use
	 * to declare coverage without building line items.
	 *
	 * @param int $product_id Product or variation ID.
	 *
	 * @return bool
	 */
	public function has_product( $product_id ) {
		$product_id = (int) $product_id;
		foreach ( $this->get_items() as $item ) {
			if ( ! method_exists( $item, 'get_product_id' ) ) {
				continue;
			}
			if ( (int) $item->get_product_id() === $product_id || (int) $item->get_variation_id() === $product_id ) {
				return true;
			}
		}
		return in_array( $product_id, $this->products, true );
	}
	public function get_meta( $field_name ) {
		return isset( $this->meta[ $field_name ] ) ? $this->meta[ $field_name ] : '';
	}
	public function update_meta_data( $field_name, $value ) {
		$this->meta[ $field_name ] = $value;
	}
	/**
	 * Real WC_Subscription inherits this from WC_Order via WC_Data; the mock
	 * hierarchy is flat, so it needs its own copy. Matches WC_Order's above.
	 *
	 * @param string $field_name Meta key.
	 * @param mixed  $value      Meta value.
	 * @param bool   $unique     Whether to overwrite an existing value.
	 */
	public function add_meta_data( $field_name, $value, $unique = false ) {
		if ( $unique || ! isset( $this->meta[ $field_name ] ) ) {
			$this->meta[ $field_name ] = $value;
		}
	}
	public function delete_meta_data( $field_name ) {
		unset( $this->meta[ $field_name ] );
	}
	public function meta_exists( $field_name ) {
		return isset( $this->meta[ $field_name ] );
	}
	public function has_status( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			$statuses = [ $statuses ];
		}
		return apply_filters( 'woocommerce_order_has_status', in_array( $this->data['status'], $statuses, true ), $this, $statuses );
	}
	public function get_date_created() {
		return new WC_DateTime( $this->data['date_created'] ?? 'now' );
	}
	public function get_edit_order_url() {
		return admin_url( 'post.php?post=' . $this->get_id() . '&action=edit' );
	}
	public function get_date_paid() {
		return new WC_DateTime( $this->data['date_paid'] );
	}
	/**
	 * Real WC_Abstract_Order returns '0' when no total is set; without a default
	 * a fixture that omits it raises an undefined-key warning instead. Production
	 * code now reads this for every reused subscription.
	 */
	public function get_total() {
		return $this->data['total'] ?? 0;
	}
	/**
	 * Pre-discount total. Distinguishes a fully-discounted subscription, which
	 * still carries a subtotal, from a $0 migration subscription, which does not.
	 */
	public function get_subtotal() {
		return $this->data['subtotal'] ?? 0;
	}
	public function get_status() {
		return $this->data['status'];
	}
	/**
	 * Stand-in for WC_Subscription::set_status(). Unlike update_status(), the
	 * real method skips the can_be_updated_to() check. The transition and its
	 * note are recorded on `status_sets` so tests can assert on them.
	 *
	 * @param string $status        New status.
	 * @param string $note          Optional transition note.
	 * @param bool   $manual_update Whether an admin made the change.
	 */
	public function set_status( $status, $note = '', $manual_update = false ) {
		$this->data['status_sets'][] = [
			'from'   => $this->data['status'] ?? '',
			'to'     => $status,
			'note'   => $note,
			'manual' => $manual_update,
		];
		$this->data['status'] = $status;
	}
	public function get_created_via() {
		return $this->data['created_via'] ?? '';
	}
	public function set_total( $total ) {
		$this->data['total'] = $total;
	}
	/**
	 * Real WC_Abstract_Order keys its items by order-item ID, which is what makes
	 * `remove_item( $item->get_id() )` work. Preserve that when the fixture gave
	 * the item an ID; fall back to appending for the many fixtures that don't, so
	 * their positional keys keep working.
	 *
	 * @param WC_Order_Item_Product $item Line item.
	 */
	public function add_item( $item ) {
		$item_id = method_exists( $item, 'get_id' ) ? (int) $item->get_id() : 0;
		if ( $item_id ) {
			$this->data['items'][ $item_id ] = $item;
			return;
		}
		$this->data['items'][] = $item;
	}
	/**
	 * Stageable stand-in for WC_Subscription::can_be_updated_to(): pass a
	 * `can_update_to` array of allowed target statuses to restrict transitions;
	 * without it every transition is allowed, except that, as in WCS, a
	 * subscription holding a product that is no longer published can't become
	 * active. The result runs through WCS's per-status filter.
	 *
	 * @param string $status Target status.
	 */
	public function can_be_updated_to( $status ) {
		if ( isset( $this->data['can_update_to'] ) ) {
			$can = in_array( $status, (array) $this->data['can_update_to'], true );
		} else {
			$can = 'active' !== $status || ! $this->contains_unavailable_product();
		}
		return apply_filters( 'woocommerce_can_subscription_be_updated_to_' . $status, $can, $this );
	}
	/**
	 * Mirror of WC_Subscription::contains_unavailable_product(), for products the
	 * mock store holds: true when one of them, or a variation's parent, isn't published.
	 */
	public function contains_unavailable_product() {
		foreach ( $this->get_items() as $item ) {
			$product = is_object( $item ) && method_exists( $item, 'get_product_id' ) ? wc_get_product( $item->get_product_id() ) : null;
			if ( $product && $product->get_parent_id() ) {
				$product = wc_get_product( $product->get_parent_id() );
			}
			if ( $product && 'publish' !== $product->get_status() ) {
				return true;
			}
		}
		return false;
	}
	/**
	 * Recording stand-in for WC_Subscription::update_status(): applies the
	 * status, records the transition with its note on `status_updates`, and
	 * fires `woocommerce_subscription_status_{$status}` as the real method does.
	 * Faithful to the real method's refusal: when `can_update_to` is staged and
	 * disallows the target, it throws instead of applying.
	 *
	 * @param string $status New status.
	 * @param string $note   Optional transition note.
	 *
	 * @throws Exception When the staged `can_update_to` forbids the transition.
	 */
	public function update_status( $status, $note = '' ) {
		do_action( 'woocommerce_subscription_pre_update_status', $this->data['status'], $status, $this );
		if ( ! $this->can_be_updated_to( $status ) ) {
			throw new Exception( sprintf( 'Unable to change subscription status to "%s".', esc_html( $status ) ) );
		}
		$this->data['status']           = $status;
		$this->data['status_updates'][] = [
			'status' => $status,
			'note'   => $note,
		];
		do_action( 'woocommerce_subscription_status_' . $status, $this );
	}
	public function add_order_note( $note ) {
		$this->data['order_notes'][] = $note;
	}
	public function get_billing_period() {
		return $this->data['billing_period'];
	}
	public function get_billing_interval() {
		return $this->data['billing_interval'];
	}
	public function get_billing_email() {
		return $this->data['billing_email'] ?? '';
	}
	public function set_billing_email( $email ) {
		$this->data['billing_email'] = (string) $email;
	}
	/**
	 * Like the real WC_Subscription, so wc_get_orders() can tell a subscription
	 * apart from an order when a test stages one in the order store.
	 */
	public function get_type() {
		return 'shop_subscription';
	}
	public function get_currency() {
		return $this->data['currency'] ?? '';
	}
	public function get_last_order( $output = 'all', $types = [], $exclude_statuses = [] ) {
		// Faithful to the real method when asked for renewal orders ONLY: the
		// newest related renewal order, paid or not, staged via
		// `related_orders`. Mixed-type calls (e.g. parent + renewal) keep the
		// legacy `orders`-array behavior below.
		if ( 'any' === $types && isset( $this->data['related_orders'] ) ) {
			// Faithful to real WCS for fixtures staged via `related_orders`: 'any'
			// expands to parent, renewal and switch orders, and the one with the
			// highest ID wins. Fixtures staged via `orders` keep the legacy path below.
			$newest = false;
			foreach ( [ 'parent', 'renewal', 'switch' ] as $type ) {
				foreach ( $this->data['related_orders'][ $type ] ?? [] as $order ) {
					if ( ! is_object( $order ) || ( ! empty( $exclude_statuses ) && $order->has_status( $exclude_statuses ) ) ) {
						continue;
					}
					if ( ! $newest || $order->get_id() > $newest->get_id() ) {
						$newest = $order;
					}
				}
			}
			return $newest;
		}
		if ( [ 'renewal' ] === (array) $types ) {
			$renewals = $this->data['related_orders']['renewal'] ?? [];
			$newest   = false;
			foreach ( $renewals as $order ) {
				if ( is_object( $order ) && ( ! $newest || $order->get_id() > $newest->get_id() ) ) {
					$newest = $order;
				}
			}
			return $newest;
		}
		if ( empty( $this->orders ) ) {
			return false;
		}
		if ( ! empty( $exclude_statuses ) ) {
			foreach ( $this->orders as $order ) {
				if ( ! $order->has_status( $exclude_statuses ) ) {
					return $order;
				}
			}
			return false;
		}
		return reset( $this->orders );
	}
	public function get_related_orders( $output = 'all', $type = [ 'parent', 'renewal', 'switch' ] ) {
		// Real WCS expands 'any' to parent/renewal/resubscribe/switch; mirror it
		// so staging per-type fixtures still reaches production code asking 'any'.
		if ( 'any' === $type ) {
			$orders = array_merge( ...array_values( array_map( 'array_values', $this->data['related_orders'] ?? [ [] ] ) ) );
		} elseif ( is_array( $type ) ) {
			$orders = [];
			foreach ( $type as $order_type ) {
				$orders = array_merge( $orders, array_values( $this->data['related_orders'][ $order_type ] ?? [] ) );
			}
			// Real WCS returns related orders newest first, by ID.
			usort(
				$orders,
				function ( $a, $b ) {
					return $b->get_id() <=> $a->get_id();
				}
			);
		} else {
			$orders = $this->data['related_orders'][ $type ] ?? [];
		}
		if ( 'ids' === $output ) {
			return array_map(
				function ( $order ) {
					return $order->get_id();
				},
				$orders
			);
		}
		return $orders;
	}
	public function get_coupon_codes() {
		return $this->data['coupon_codes'] ?? [];
	}
	public function get_parent() {
		return $this->data['parent_order'] ?? null;
	}
	public function get_date( $type ) {
		return $this->data['dates'][ $type ] ?? 0;
	}
	public function get_time( $type, $timezone = 'gmt' ) {
		unset( $timezone );
		return $this->data['times'][ $type ] ?? 0;
	}

	public function get_date_to_display( $type ) {
		$timestamp = $this->get_time( $type );
		if ( 'next_payment' === $type && ! $this->has_status( 'active' ) ) {
			$timestamp = 0;
		}
		if ( $timestamp > 0 ) {
			$time_diff = $timestamp - time();
			if ( $time_diff > 0 && $time_diff < WEEK_IN_SECONDS ) {
				$display = 'In ' . human_time_diff( time(), $timestamp );
			} elseif ( $time_diff < 0 && abs( $time_diff ) < WEEK_IN_SECONDS ) {
				$display = human_time_diff( time(), $timestamp ) . ' ago';
			} else {
				$display = date_i18n( wc_date_format(), $timestamp );
			}
		} else {
			$placeholders = [
				'end'       => 'Not yet ended',
				'cancelled' => 'Not cancelled',
			];
			$display      = $placeholders[ $type ] ?? '-';
		}
		return apply_filters( 'woocommerce_subscription_date_to_display', $display, $type, $this );
	}

	public function is_one_payment() {
		return ! empty( $this->data['is_one_payment'] );
	}

	public function calculate_date() {
		$start    = strtotime( $this->get_date( 'start' ) );
		$interval = $this->get_billing_interval();
		$period   = $this->get_billing_period();
		$end      = time();

		while ( $start <= $end ) {
			$start = strtotime( "+$interval $period", $start );
		}
		return gmdate( 'Y-m-d H:i:s', $start );
	}
	public function update_dates( $dates ) {
		foreach ( $dates as $type => $date ) {
			$this->data['dates'][ $type ] = $date;
			$this->data['times'][ $type ] = $date ? strtotime( $date . ' UTC' ) : 0;
		}
	}
	public function delete_date( $type ) {
		unset( $this->data['dates'][ $type ], $this->data['times'][ $type ] );
	}
	public function get_formatted_billing_full_name() {
		$first = $this->data['billing_first_name'] ?? '';
		$last  = $this->data['billing_last_name'] ?? '';
		return trim( "$first $last" );
	}
	/**
	 * Faithful to WC_Abstract_Order::get_items(): defaults to line items only;
	 * other types (coupon/fee/shipping) come from `<type>_items` data keys.
	 *
	 * @param string|array $types Item type(s) to return.
	 */
	public function get_items( $types = 'line_item' ) {
		$types = (array) $types;
		$out   = [];
		foreach ( $types as $type ) {
			$typed = 'line_item' === $type ? ( $this->data['items'] ?? [] ) : ( $this->data[ $type . '_items' ] ?? [] );
			$out   = array_replace( $out, $typed );
		}
		return $out;
	}
	/**
	 * Keyed by item ID like WC_Abstract_Order::remove_item().
	 *
	 * @param int $item_id Order item ID.
	 */
	public function remove_item( $item_id ) {
		unset( $this->data['items'][ $item_id ] );
	}
	/**
	 * An address, from the flat data keys the setters write.
	 *
	 * @param string $type 'billing' or 'shipping'.
	 * @return array
	 */
	public function get_address( $type = 'billing' ) {
		$address = [];
		foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ] as $field ) {
			$address[ $field ] = (string) ( $this->data[ $type . '_' . $field ] ?? '' );
		}
		return $address;
	}
	/**
	 * Address setter. The mock stores address fields flat, matching how the
	 * address getters in __call() read them.
	 *
	 * @param array  $address Address fields.
	 * @param string $type    'billing' or 'shipping'.
	 */
	public function set_address( $address, $type = 'billing' ) {
		foreach ( $address as $field => $value ) {
			$this->data[ $type . '_' . $field ] = $value;
		}
	}
	public function set_billing_period( $period ) {
		$this->data['billing_period'] = $period;
	}
	public function get_item( $item_id, $load_from_db = true ) {
		// Faithful to WC_Abstract_Order::get_item(): the default delegates to
		// WC_Order_Factory::get_order_item(), a *global* lookup that resolves an
		// order item belonging to any order — only $load_from_db = false scopes
		// the search to this order's own items.
		if ( $load_from_db ) {
			global $order_items_database;
			return $order_items_database[ (int) $item_id ] ?? false;
		}
		foreach ( $this->get_items() as $item ) {
			if ( (int) $item->get_id() === (int) $item_id ) {
				return $item;
			}
		}
		return false;
	}
	public function get_items_sign_up_fee( $item, $tax = 'exclusive_of_tax' ) {
		global $wcs_mock_items_sign_up_fee, $wcs_mock_last_items_sign_up_fee_tax;
		$wcs_mock_last_items_sign_up_fee_tax = $tax;
		if ( is_object( $item ) && method_exists( $item, 'get_meta' ) ) {
			$meta_value = $item->get_meta( '_subscription_sign_up_fee' );
			if ( $meta_value !== '' && $meta_value !== null ) {
				return (float) $meta_value;
			}
		}
		return (float) ( $wcs_mock_items_sign_up_fee ?? 0 );
	}
	public function needs_payment() {
		return ! empty( $this->data['needs_payment'] );
	}
	public function get_parent_id() {
		return $this->data['parent_id'] ?? 0;
	}
	public function get_order_number() {
		return (string) ( $this->data['order_number'] ?? $this->get_id() );
	}
	public function is_manual() {
		// Real WC_Subscription keys this 'requires_manual_renewal'; fixtures also stage the shorter 'is_manual'.
		return ! empty( $this->data['requires_manual_renewal'] ) || ! empty( $this->data['is_manual'] );
	}
	/**
	 * Unlike is_manual(), reads only the stored property. Fixtures staging
	 * `is_manual` alone model a subscription that is manual only for now, such
	 * as one whose gateway is unavailable.
	 */
	public function get_requires_manual_renewal() {
		return ! empty( $this->data['requires_manual_renewal'] );
	}
	public function set_requires_manual_renewal( $value ) {
		$this->data['requires_manual_renewal'] = (bool) $value;
	}
	public function get_cancelled_email_sent() {
		return $this->data['cancelled_email_sent'] ?? '';
	}
	public function set_cancelled_email_sent( $value ) {
		$this->data['cancelled_email_sent'] = $value;
	}
	public function __call( $name, $arguments ) {
		// Address getters: get_billing_first_name(), get_shipping_city(), etc.
		// resolve to flat data keys ('billing_first_name'), matching how the
		// fixtures stage address data.
		if ( 0 === strpos( $name, 'get_billing_' ) || 0 === strpos( $name, 'get_shipping_' ) || in_array( $name, [ 'get_customer_ip_address', 'get_customer_user_agent' ], true ) ) {
			return $this->data[ substr( $name, 4 ) ] ?? '';
		}
		if ( 0 === strpos( $name, 'set_billing_' ) || 0 === strpos( $name, 'set_shipping_' ) || in_array( $name, [ 'set_customer_ip_address', 'set_customer_user_agent' ], true ) ) {
			$this->data[ substr( $name, 4 ) ] = $arguments[0] ?? '';
			return;
		}
		throw new BadMethodCallException( sprintf( 'Call to undefined method %s::%s()', __CLASS__, $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
	public function get_formatted_order_total() {
		return '$' . number_format( (float) $this->get_total(), 2 );
	}
	public function get_view_order_url() {
		return $this->data['view_order_url'] ?? 'https://example.test/my-account/view-order/' . $this->get_id();
	}
	/**
	 * Append a product line item, recording the call like real add_product().
	 *
	 * @param WC_Product $product  The product.
	 * @param int        $quantity Quantity.
	 */
	public function add_product( $product, $quantity = 1 ) {
		$item_id = 9000 + count( $this->data['added_products'] ?? [] );
		$this->data['added_products'][] = [
			'product_id' => $product->get_id(),
			'quantity'   => $quantity,
		];
		$this->data['items'][ $item_id ] = new WC_Order_Item_Product(
			[
				'id'         => $item_id,
				'product_id' => $product->get_id(),
				'name'       => $product->get_name(),
				'quantity'   => $quantity,
			]
		);
		return $item_id;
	}
	public function set_billing_interval( $interval ) {
		$this->data['billing_interval'] = (int) $interval;
	}
	/**
	 * Recompute the order total. Products staged via add_product() price from
	 * the subscription price; otherwise the line items are summed, like
	 * WC_Abstract_Order does. Records that the recalculation ran.
	 */
	public function calculate_totals() {
		$this->data['calculated_totals'] = true;
		$total                           = 0;
		if ( ! empty( $this->data['added_products'] ) ) {
			foreach ( $this->data['added_products'] as $added ) {
				$product = wc_get_product( $added['product_id'] );
				if ( $product ) {
					$price  = (float) $product->get_price();
					$price  = $price ? $price : (float) $product->get_meta( '_subscription_price' );
					$total += $price * $added['quantity'];
				}
			}
		} else {
			foreach ( $this->get_items() as $item ) {
				$total += (float) $item->get_total();
			}
		}
		$this->data['total'] = $total;
		return $total;
	}
	/**
	 * Records the status and cancelled-email flag at each save on `saves`. The
	 * real save() is what persists changes and fires the status hooks, so tests
	 * can assert a change was saved, not just set.
	 */
	public function save() {
		$this->data['saves'][] = [
			'status'               => $this->data['status'] ?? '',
			'cancelled_email_sent' => $this->data['cancelled_email_sent'] ?? '',
		];
		return true;
	}
	/**
	 * Counts calls, matching WC_Order's above.
	 *
	 * @var int
	 */
	public $save_meta_data_calls = 0;
	public function save_meta_data() {
		$this->save_meta_data_calls++;
	}
}

class WC_Subscriptions {
}

if ( ! class_exists( 'WCS_My_Account_Auto_Renew_Toggle' ) ) {
	class WCS_My_Account_Auto_Renew_Toggle {
		public static function is_enabled() {
			return false;
		}

		public static function can_user_toggle_auto_renewal( $subscription ) {
			return false;
		}
	}
}

if ( ! function_exists( 'wcs_get_users_change_status_link' ) ) {
	function wcs_get_users_change_status_link( $subscription_id, $status ) {
		return 'https://example.test/?change_subscription_to=' . $status . '&subscription_id=' . $subscription_id;
	}
}

if ( ! class_exists( 'WC_Subscriptions_Switcher' ) ) {
	/**
	 * Mock of WC_Subscriptions_Switcher.
	 *
	 * The calculate_total_paid_since_last_order() method returns the value of
	 * the $wcs_mock_total_paid_including_signup_fee global so tests can drive
	 * it, and records the arguments it was called with on
	 * $wcs_mock_last_calculate_total_paid_args so tests can assert that the
	 * caller passed the expected sign-up-fee mode and orders_to_include list.
	 */
	class WC_Subscriptions_Switcher {
		/**
		 * Stageable: set the $wcs_mock_cart_switches global to an array of
		 * switch-details arrays (keyed by cart item key, each carrying at least
		 * `subscription_id`) to simulate a cart holding switch items. Defaults
		 * to false — no switches — like an empty cart.
		 *
		 * @param string $item_action Type of switch items to include (ignored).
		 */
		/**
		 * WooCommerce Subscriptions' own switch-URL builder, which appends the
		 * `_wcsnonce` its switch handler refuses a request without.
		 *
		 * @param int                   $item_id      Line item ID.
		 * @param WC_Order_Item_Product $item         Line item.
		 * @param WC_Subscription       $subscription Subscription the item belongs to.
		 *
		 * @return string
		 */
		public static function get_switch_url( $item_id, $item, $subscription ) {
			return add_query_arg(
				[
					'switch-subscription' => $subscription->get_id(),
					'item'                => $item_id,
					'_wcsnonce'           => wp_create_nonce( 'wcs_switch_request' ),
				],
				'https://example.org/product/'
			);
		}

		public static function cart_contains_switches( $item_action = 'any' ) {
			unset( $item_action );
			global $wcs_mock_cart_switches;
			return $wcs_mock_cart_switches ?? false;
		}

		/**
		 * Stageable: set the $wcs_mock_item_switchable global to false to simulate
		 * WooCommerce Subscriptions refusing a switch — switching turned off, a
		 * gateway that can't change the billed amount, a subscription with no
		 * parent order. Defaults to true, like an ordinary switchable line item.
		 *
		 * @param WC_Order_Item_Product $item         Item to switch (ignored).
		 * @param WC_Subscription       $subscription Subscription the item belongs to (ignored).
		 * @param int                   $user_id      User performing the switch (ignored).
		 */
		public static function can_item_be_switched_by_user( $item, $subscription, $user_id = 0 ) {
			unset( $item, $subscription, $user_id );
			global $wcs_mock_item_switchable;
			return $wcs_mock_item_switchable ?? true;
		}

		/**
		 * Print a switch link the way WooCommerce Subscriptions does: only for an item the
		 * user can switch, with the filterable classes and text.
		 *
		 * @param int                   $item_id      Line item ID.
		 * @param WC_Order_Item_Product $item         Line item.
		 * @param WC_Subscription       $subscription Subscription the item belongs to.
		 */
		public static function print_switch_link( $item_id, $item, $subscription ) {
			if ( ! self::can_item_be_switched_by_user( $item, $subscription ) ) {
				return;
			}
			$classes = apply_filters( 'woocommerce_subscriptions_switch_link_classes', [ 'wcs-switch-link', 'button' ], $item_id, $item, $subscription );
			$text    = apply_filters( 'woocommerce_subscriptions_switch_link_text', 'Upgrade or downgrade', $item_id, $item, $subscription );
			printf( '<a href="%s" class="%s">%s</a>', esc_url( self::get_switch_url( $item_id, $item, $subscription ) ), esc_attr( implode( ' ', (array) $classes ) ), esc_html( $text ) );
		}

		public static function calculate_total_paid_since_last_order( $subscription, $subscription_item, $include_sign_up_fees = 'include_sign_up_fees', $orders_to_include = [] ) {
			global $wcs_mock_total_paid_including_signup_fee, $wcs_mock_last_calculate_total_paid_args;
			$wcs_mock_last_calculate_total_paid_args = [
				'subscription'         => $subscription,
				'subscription_item'    => $subscription_item,
				'include_sign_up_fees' => $include_sign_up_fees,
				'orders_to_include'    => $orders_to_include,
			];
			return $wcs_mock_total_paid_including_signup_fee ?? 0;
		}
	}
}

if ( ! class_exists( 'WC_Subscriptions_Product' ) ) {
	/**
	 * Mock of WC_Subscriptions_Product.
	 *
	 * The get_sign_up_fee() method reads the `_subscription_sign_up_fee` meta
	 * from the product so tests can stage variations with specific sign-up fees.
	 */
	class WC_Subscriptions_Product {
		public static function get_sign_up_fee( $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) ) {
				return 0;
			}
			return (float) $product->get_meta( '_subscription_sign_up_fee' );
		}
		public static function get_price( $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) ) {
				return 0;
			}
			return (float) $product->get_meta( '_subscription_price' );
		}
		public static function get_visible_grouped_parent_product_ids( $product ) {
			global $wcs_grouped_parents;
			$id = is_object( $product ) ? $product->get_id() : (int) $product;
			return $wcs_grouped_parents[ $id ] ?? [];
		}
		/**
		 * Real WCS passes its type check through `woocommerce_is_subscription`, which is
		 * the seam subscription plans use to mark a cart item with a chosen plan. The mock
		 * applies it too, or no test could see a plan purchase.
		 *
		 * @param mixed $product Product.
		 */
		public static function is_subscription( $product ) {
			$is_subscription = is_object( $product ) && method_exists( $product, 'get_type' )
				&& in_array( $product->get_type(), [ 'subscription', 'variable-subscription', 'subscription_variation' ], true );
			$product_id      = is_object( $product ) && method_exists( $product, 'get_id' ) ? $product->get_id() : 0;
			return apply_filters( 'woocommerce_is_subscription', $is_subscription, $product_id, $product );
		}
		public static function get_period( $product ) {
			$period = is_object( $product ) && method_exists( $product, 'get_meta' ) ? $product->get_meta( '_subscription_period' ) : '';
			return $period ? $period : 'month';
		}
		public static function get_interval( $product ) {
			$interval = is_object( $product ) && method_exists( $product, 'get_meta' ) ? (int) $product->get_meta( '_subscription_period_interval' ) : 0;
			return $interval > 0 ? $interval : 1;
		}
		/**
		 * Number of billing periods before the subscription ends, 0 for never-ending.
		 *
		 * @param mixed $product Product.
		 */
		public static function get_length( $product ) {
			return is_object( $product ) && method_exists( $product, 'get_meta' ) ? (int) $product->get_meta( '_subscription_length' ) : 0;
		}
		/**
		 * Length of the free trial, in trial periods.
		 *
		 * @param mixed $product Product.
		 */
		public static function get_trial_length( $product ) {
			return is_object( $product ) && method_exists( $product, 'get_meta' ) ? (int) $product->get_meta( '_subscription_trial_length' ) : 0;
		}
		/**
		 * The free trial's period (day/week/month/year).
		 *
		 * @param mixed $product Product.
		 */
		public static function get_trial_period( $product ) {
			return is_object( $product ) && method_exists( $product, 'get_meta' ) ? (string) $product->get_meta( '_subscription_trial_period' ) : '';
		}
		/**
		 * Mirror of WCS's expiration-date resolver: `_subscription_length`
		 * periods from the given start, or 0 for a never-expiring product.
		 *
		 * @param int|WC_Product $product_id The product (ID).
		 * @param string         $from_date  GMT datetime to count from.
		 */
		public static function get_expiration_date( $product_id, $from_date = '' ) {
			$product = is_object( $product_id ) ? $product_id : wc_get_product( $product_id );
			$length  = $product ? (int) $product->get_meta( '_subscription_length' ) : 0;
			if ( $length <= 0 ) {
				return 0;
			}
			$base = $from_date ? strtotime( $from_date ) : time();
			return gmdate( 'Y-m-d H:i:s', strtotime( sprintf( '+%d %s', $length, self::get_period( $product ) ), $base ) );
		}
		/**
		 * Minimal mirror of WCS's price-string builder — enough to derive a
		 * locale-stable suffix in tests. Real WCS returns localized text via
		 * `wcs_price_string`; we just need a placeholder-substitutable format.
		 *
		 * @param WC_Product $product The subscription product.
		 * @param array      $include Optional. Price-string options ('price', 'subscription_period').
		 * @return string
		 */
		public static function get_price_string( $product, $include = [] ) {
			// Real WCS renders the price itself when the caller does not supply
			// one, so a caller that asks only for the cadence still gets the
			// amount in front of it.
			if ( isset( $include['price'] ) ) {
				$price = (string) $include['price'];
			} else {
				$raw   = self::get_price( $product );
				$price = function_exists( 'wc_price' ) ? wc_price( $raw ) : (string) $raw;
			}
			$include_period = ! array_key_exists( 'subscription_period', $include ) || $include['subscription_period'];
			$suffix = '';
			if ( $include_period ) {
				$interval = self::get_interval( $product );
				$period   = self::get_period( $product );
				$suffix   = 1 === $interval ? sprintf( ' / %s', $period ) : sprintf( ' every %d %ss', $interval, $period );
			}
			return $price . $suffix;
		}
	}
}

/**
 * Test double for WCS_Switch_Cart_Item exposing only the surface that the
 * stepped-pricing sign-up fee filter reads from.
 */
class Mock_WCS_Switch_Cart_Item_For_Stepped_Pricing {
	public $subscription;
	public $existing_item;
	public $product;
	private $values;
	public function __construct( $sub, $item, $product, $values ) {
		$this->subscription  = $sub;
		$this->existing_item = $item;
		$this->product       = $product;
		$this->values        = $values;
	}
	public function get_total_paid_for_current_period() {
		return (float) $this->values['total_paid'];
	}
	public function get_days_in_old_cycle() {
		return (int) $this->values['days_in_old_cycle'];
	}
	public function get_days_until_next_payment() {
		return (int) $this->values['days_until_next'];
	}
	public function trial_periods_match() {
		return ! empty( $this->values['trial_periods_match'] );
	}
	public function is_switch_to_one_payment_subscription() {
		return ! empty( $this->values['one_payment'] );
	}
}

/**
 * Test double for an older WCS_Switch_Cart_Item that predates the
 * trial_periods_match() and is_switch_to_one_payment_subscription() methods.
 * Used to verify the integration fails safe (passes through) when it cannot
 * confirm those conditions on the running WCS version.
 */
class Mock_WCS_Switch_Cart_Item_Legacy {
	public $subscription;
	public $existing_item;
	public $product;
	private $values;
	public function __construct( $sub, $item, $product, $values = [] ) {
		$this->subscription  = $sub;
		$this->existing_item = $item;
		$this->product       = $product;
		$this->values        = $values;
	}
	public function get_total_paid_for_current_period() {
		return (float) ( $this->values['total_paid'] ?? 0 );
	}
	public function get_days_in_old_cycle() {
		return (int) ( $this->values['days_in_old_cycle'] ?? 30 );
	}
	public function get_days_until_next_payment() {
		return (int) ( $this->values['days_until_next'] ?? 30 );
	}
}

function wc_create_order( $data ) {
	return new WC_Order( $data );
}
function wc_get_checkout_url() {
	return 'https://example.com/checkout';
}
// Guarded, unlike the rest of this file: these two names are also declared by
// tests/unit-tests/my-account.php and the group-subscription my-account tests.
// Nothing is broken today only because include order happens to reach this file
// first; a new file declaring either name at file scope and sorting earlier
// would fatal the suite on redeclare.
if ( ! function_exists( 'wc_get_page_permalink' ) ) {
	function wc_get_page_permalink( $page ) {
		return 'https://example.com/' . $page;
	}
}
if ( ! function_exists( 'wc_get_endpoint_url' ) ) {
	function wc_get_endpoint_url( $endpoint, $value = '', $permalink = '' ) {
		$permalink = $permalink ? $permalink : 'https://example.com/';
		return \trailingslashit( $permalink ) . $endpoint . ( $value ? '/' . $value : '' );
	}
}
if ( ! function_exists( 'wc_get_page_id' ) ) {
	/**
	 * Mirrors real WooCommerce: -1 when the page is not configured, otherwise
	 * the configured post ID. Content_Gate::is_excluded_from_gating() relies
	 * on -1 never matching a real post ID (post IDs are always positive).
	 *
	 * @param string $page WooCommerce page slug (e.g. 'myaccount', 'cart').
	 * @return int
	 */
	function wc_get_page_id( $page ) {
		$page_id = get_option( 'woocommerce_' . $page . '_page_id' );
		return $page_id ? absint( $page_id ) : -1;
	}
}
/**
 * Mirror of WCS's wcs_get_datetime_from(): a MySQL date string or timestamp in,
 * a WC_DateTime out, and null for anything empty — which is what an unset
 * subscription date (`get_date( 'end' )` on a subscription with no end) returns.
 *
 * @param string|int $variable Date string or timestamp.
 *
 * @return WC_DateTime|null
 */
function wcs_get_datetime_from( $variable ) {
	if ( empty( $variable ) ) {
		return null;
	}
	return new WC_DateTime( is_numeric( $variable ) ? '@' . $variable : $variable );
}

/**
 * Mirror of WCS's wcs_format_datetime(): a formatted date, or an empty string
 * when there is no date to format.
 *
 * @param WC_DateTime|null $date   Date to format.
 * @param string           $format Optional. Date format; defaults to the site's.
 *
 * @return string
 */
function wcs_format_datetime( $date, $format = '' ) {
	if ( ! is_a( $date, 'DateTime' ) ) {
		return '';
	}
	return $date->format( $format ? $format : get_option( 'date_format', 'F j, Y' ) );
}

function wcs_is_subscription( $order ) {
	global $subscriptions_database;
	// Mirror real WooCommerce Subscriptions: only an actual WC_Subscription object
	// (or a numeric ID present in the store) counts as a subscription. In particular
	// a WP_Post — which WP core passes as the second `add_meta_boxes` argument on the
	// classic (non-HPOS) order editor — is NOT a subscription here, just as it isn't
	// under real WCS. That distinction is what the metabox-registration guard must
	// resolve, so the mock must not paper over it.
	if ( is_object( $order ) ) {
		if ( ! $order instanceof WC_Subscription ) {
			return false;
		}
		$id = $order->get_id();
	} else {
		$id = (int) $order;
	}
	return isset( $subscriptions_database[ $id ] );
}
function wcs_create_subscription( $data = [] ) {
	global $subscriptions_database;
	// Auto-generate an ID if not provided.
	if ( ! isset( $data['id'] ) ) {
		$data['id'] = count( $subscriptions_database ) + 1;
	}
	$subscription = new WC_Subscription( $data );
	$subscriptions_database[ $subscription->get_id() ] = $subscription;
	// The mock reuses subscription IDs across tests (each test resets
	// $subscriptions_database, so IDs restart at 1). Group_Subscription memoizes
	// managers/members per request keyed by subscription ID, so a (re)created
	// subscription must invalidate that cache or a later test reading the reused ID
	// would see the previous test's cached data. No-op in production, where
	// subscription IDs are unique post IDs that are never reissued.
	if ( class_exists( '\Newspack\Group_Subscription' ) ) {
		\Newspack\Group_Subscription::reset_cache();
	}
	return $subscription;
}
function wcs_get_product_limitation( $product ) {
	// Real WCS reads the product's _subscription_limit setting: 'no' | 'active' | 'any'.
	$limitation = is_object( $product ) && method_exists( $product, 'get_meta' ) ? $product->get_meta( '_subscription_limit' ) : '';
	return '' !== $limitation ? $limitation : 'no';
}
function wcs_get_subscription( $subscription_id ) {
	global $subscriptions_database;
	return $subscriptions_database[ $subscription_id ] ?? null;
}
function wcs_get_objects_property( $object, $property ) {
	if ( ! is_object( $object ) ) {
		return null;
	}
	if ( method_exists( $object, 'get_meta' ) ) {
		// Real WC convention: _subscription_switch_data => 'subscription_switch_data'.
		$meta = $object->get_meta( '_' . $property );
		if ( ! empty( $meta ) ) {
			return $meta;
		}
	}
	return null;
}
function wcs_get_subscriptions_for_order( $order, $args = [] ) {
	global $subscriptions_database;
	if ( is_numeric( $order ) ) {
		$order = new \WC_Order( (int) $order );
	}
	if ( ! $order instanceof \WC_Order ) {
		return [];
	}
	// Real WCS returns the union of the relationships `order_type` asks for. A renewal
	// match is the subscription the order's `_subscription_renewal` meta points at, a
	// switch match the one its `_subscription_switch` meta points at, and a parent
	// match one whose parent ID is this order. Renewal comes first so callers
	// reading the first result keep getting it.
	$order_types = (array) ( $args['order_type'] ?? [ 'parent', 'switch' ] );
	$wants_any   = in_array( 'any', $order_types, true );
	$matches     = [];
	if ( $wants_any || in_array( 'renewal', $order_types, true ) ) {
		$subscription_id = (int) $order->get_meta( '_subscription_renewal' );
		if ( $subscription_id > 0 && isset( $subscriptions_database[ $subscription_id ] ) ) {
			$matches[ $subscription_id ] = $subscriptions_database[ $subscription_id ];
		}
	}
	if ( $wants_any || in_array( 'switch', $order_types, true ) ) {
		$subscription_id = (int) $order->get_meta( '_subscription_switch' );
		if ( $subscription_id > 0 && isset( $subscriptions_database[ $subscription_id ] ) ) {
			$matches[ $subscription_id ] = $subscriptions_database[ $subscription_id ];
		}
	}
	if ( $wants_any || in_array( 'resubscribe', $order_types, true ) ) {
		$subscription_id = (int) $order->get_meta( '_subscription_resubscribe' );
		if ( $subscription_id > 0 && isset( $subscriptions_database[ $subscription_id ] ) ) {
			$matches[ $subscription_id ] = $subscriptions_database[ $subscription_id ];
		}
	}
	if ( $wants_any || in_array( 'parent', $order_types, true ) ) {
		foreach ( (array) $subscriptions_database as $id => $subscription ) {
			if ( (int) $subscription->get_parent_id() === (int) $order->get_id() ) {
				$matches[ $id ] = $subscription;
			}
		}
	}
	return array_values( $matches );
}

function wcs_is_order_last_renewal_of_subscription( $order, $subscription ) {
	global $orders_database;
	$last = 0;
	foreach ( (array) $orders_database as $candidate ) {
		if ( (int) $candidate->get_meta( '_subscription_renewal' ) === (int) $subscription->get_id() ) {
			$last = max( $last, (int) $candidate->get_id() );
		}
	}
	return $last === (int) $order->get_id();
}

function wcs_can_user_resubscribe_to( $subscription, $user_id = '' ) {
	global $subscriptions_database;
	if ( is_numeric( $subscription ) ) {
		$subscription = $subscriptions_database[ (int) $subscription ] ?? null;
	}
	if ( ! $subscription || ! $user_id ) {
		return false;
	}
	return (int) $subscription->get_user_id() === (int) $user_id && $subscription->has_status( [ 'cancelled', 'expired' ] );
}

/**
 * Faithful to wc_get_payment_gateway_by_order() in shape: a gateway object for
 * an order/subscription whose payment method id is set, false otherwise.
 *
 * A test can stage a specific gateway for an order in
 * $wc_mock_gateways_by_order[ order_id ] (e.g. one exposing supports( 'refunds' ));
 * that wins. Otherwise the object carries the method `id` and supports nothing.
 *
 * @param WC_Order|WC_Subscription $order The order or subscription.
 *
 * @return object|false
 */
function wc_get_payment_gateway_by_order( $order ) {
	global $wc_mock_gateways_by_order;
	$order_id = is_object( $order ) ? $order->get_id() : (int) $order;
	if ( isset( $wc_mock_gateways_by_order[ $order_id ] ) ) {
		return $wc_mock_gateways_by_order[ $order_id ];
	}
	$method = is_object( $order ) && method_exists( $order, 'get_payment_method' ) ? (string) $order->get_payment_method() : '';
	if ( '' === $method ) {
		return false;
	}
	return new class( $method ) {
		/**
		 * Gateway id.
		 *
		 * @var string
		 */
		public $id;
		/**
		 * Constructor.
		 *
		 * @param string $id Gateway id.
		 */
		public function __construct( $id ) {
			$this->id = $id;
		}
		/**
		 * No optional gateway features.
		 *
		 * @param string $feature Feature name.
		 */
		public function supports( $feature ) {
			return false;
		}
	};
}

/**
 * Faithful in shape to wcs_create_renewal_order(): a pending order for the
 * subscription's recurring total, linked back via `_subscription_renewal` meta
 * and registered on the subscription's renewal related-orders.
 *
 * @param WC_Subscription $subscription The subscription to renew.
 *
 * @return WC_Order The pending renewal order.
 */
function wcs_create_renewal_order( $subscription ) {
	$order = new WC_Order(
		[
			'status'        => 'pending',
			'customer_id'   => $subscription->get_customer_id(),
			'total'         => $subscription->get_total(),
			'currency'      => $subscription->get_currency(),
			'billing_email' => $subscription->get_billing_email(),
		]
	);
	$order->update_meta_data( '_subscription_renewal', $subscription->get_id() );

	$subscription->data['related_orders']['renewal'][ $order->get_id() ] = $order;
	return $order;
}

function wcs_order_contains_renewal( $order ) {
	// @todo Migrate `teams-for-memberships-mocks.php` to set `_subscription_renewal` meta on its
	// fixture orders, then drop this $GLOBALS shim. Until then, honor the legacy global so
	// existing teams tests keep passing.
	if ( isset( $GLOBALS['teams_mock_is_renewal'] ) ) {
		return ! empty( $GLOBALS['teams_mock_is_renewal'] );
	}
	if ( ! $order instanceof \WC_Order ) {
		return false;
	}
	return (int) $order->get_meta( '_subscription_renewal' ) > 0;
}
/**
 * Real WCS reads the `_subscription_renewal_early` meta it stores on an early renewal order.
 *
 * @param WC_Order|int $order Order or order ID.
 *
 * @return bool
 */
function wcs_order_contains_early_renewal( $order ) {
	if ( is_int( $order ) ) {
		$order = wc_get_order( $order );
	}
	return $order instanceof \WC_Order && wcs_order_contains_renewal( $order ) && (bool) $order->get_meta( '_subscription_renewal_early' );
}
/**
 * Real WCS accepts a type or a list of types, with 'any' standing for all four.
 * Renewal, resubscribe and switch orders are linked by the `_subscription_<type>`
 * meta real WCS stores on them; a parent order is one a subscription names as
 * its parent. Real WCS defaults to parent, resubscribe and switch.
 *
 * @param WC_Order|int $order      Order or order ID.
 * @param string|array $order_type Relationship type(s).
 *
 * @return bool
 */
function wcs_order_contains_subscription( $order, $order_type = [ 'parent', 'resubscribe', 'switch' ] ) {
	global $subscriptions_database;
	if ( is_int( $order ) ) {
		$order = wc_get_order( $order );
	}
	if ( ! $order instanceof \WC_Order ) {
		return false;
	}
	$order_types = (array) $order_type;
	$wants       = function( $type ) use ( $order_types ) {
		return in_array( 'any', $order_types, true ) || in_array( $type, $order_types, true );
	};
	if ( $wants( 'renewal' ) && wcs_order_contains_renewal( $order ) ) {
		return true;
	}
	foreach ( [ 'resubscribe', 'switch' ] as $type ) {
		if ( $wants( $type ) && (int) $order->get_meta( '_subscription_' . $type ) > 0 ) {
			return true;
		}
	}
	if ( $wants( 'parent' ) ) {
		foreach ( (array) $subscriptions_database as $subscription ) {
			if ( (int) $subscription->get_parent_id() === (int) $order->get_id() ) {
				return true;
			}
		}
	}
	return false;
}
function wcs_get_users_subscriptions( $user_id ) {
	global $subscriptions_database;
	$user_subscriptions = [];
	foreach ( $subscriptions_database as $id => $subscription ) {
		if ( $subscription->get_customer_id() === $user_id ) {
			$user_subscriptions[ $id ] = $subscription;
		}
	}
	// Mirror the production filter so callers see the same surface the live
	// WCS function exposes (e.g. inject_member_group_subscriptions can inject
	// subs the user is only a member of). Tests that need ownership semantics
	// must guard against this just like production code.
	return apply_filters( 'wcs_get_users_subscriptions', $user_subscriptions, $user_id );
}
function wcs_get_subscriptions( $args = [] ) {
	// Minimal mock: implements the `customer_id`, `order_id` and `subscription_status` filters
	// plus `subscriptions_per_page`/`offset` paging — the args the code under test
	// passes. `subscription_status` accepts a single status or an array; 'any' (or
	// unset) means no status filter. `meta_query` clauses comparing with `=` (the
	// default) or `LIKE` (a substring match, as WP_Meta_Query wraps the value in
	// wildcards) are honored; other compares and `orderby` are still ignored —
	// extend here rather than relying on this returning the full set if a test
	// needs them.
	//
	// `paged` is deliberately NOT implemented: the real wcs_get_subscriptions()
	// declares it among its own defaults and strips it before building the query,
	// so a mock that honored it would make a broken caller look correct.
	global $subscriptions_database;
	// Every call's args are recorded so tests can pin the query contract itself
	// (e.g. that a paginating caller requests a deterministic sort).
	global $wcs_mock_query_log;
	$wcs_mock_query_log[] = $args;
	$customer_id = $args['customer_id'] ?? null;
	$order_id    = isset( $args['order_id'] ) ? (int) $args['order_id'] : null;
	$statuses    = $args['subscription_status'] ?? 'any';
	$per_page    = isset( $args['subscriptions_per_page'] ) ? (int) $args['subscriptions_per_page'] : 0;
	// Stageable: set $wcs_mock_ignore_offset to reproduce a query that never advances —
	// what the real function does when handed `paged`, and what a third-party
	// `woocommerce_get_subscriptions_query_args` filter dropping `offset` would do.
	global $wcs_mock_ignore_offset;
	$offset = ( isset( $args['offset'] ) && empty( $wcs_mock_ignore_offset ) ) ? max( 0, (int) $args['offset'] ) : 0;
	if ( 'any' === $statuses ) {
		$statuses = null;
	} elseif ( null !== $statuses ) {
		$statuses = (array) $statuses;
	}
	$matches = [];
	foreach ( $subscriptions_database as $id => $subscription ) {
		if ( null !== $customer_id && $subscription->get_customer_id() !== $customer_id ) {
			continue;
		}
		// Real WCS matches `order_id` against the subscription's parent order.
		if ( null !== $order_id && (int) $subscription->get_parent_id() !== $order_id ) {
			continue;
		}
		if ( null !== $statuses && ! $subscription->has_status( $statuses ) ) {
			continue;
		}
		foreach ( $args['meta_query'] ?? [] as $clause ) {
			if ( ! is_array( $clause ) || ! isset( $clause['key'], $clause['value'] ) ) {
				continue;
			}
			$meta_value = (string) $subscription->get_meta( $clause['key'], true );
			$compare    = $clause['compare'] ?? '=';
			if ( ( '=' === $compare && $meta_value !== (string) $clause['value'] )
				|| ( 'LIKE' === $compare && ( '' === $meta_value || false === strpos( $meta_value, (string) $clause['value'] ) ) ) ) {
				continue 2;
			}
		}
		$matches[ $id ] = $subscription;
	}
	// Page the results so a caller looping `offset` terminates on a short final page.
	if ( $per_page > 0 || $offset > 0 ) {
		$matches = array_slice( $matches, $offset, $per_page > 0 ? $per_page : null, true );
	}
	return $matches;
}
function wcs_get_subscriptions_for_product( $product_ids, $fields = 'ids', $args = [] ) {
	// Minimal mock mirroring the real return shape: subscriptions keyed by their
	// ID (so array_keys() yields subscription IDs), matched via WC_Subscription's
	// `products` array (has_product()), ordered by ID as the real function's
	// `ORDER BY order_items.order_id` does. `limit` is honoured because the plan
	// filter relies on it to bound its scan in SQL; `offset` and
	// `subscription_status` are ignored — extend here if a test needs them.
	global $subscriptions_database;
	$product_ids   = array_map( 'absint', (array) $product_ids );
	$limit         = isset( $args['limit'] ) ? (int) $args['limit'] : -1;
	$subscriptions = [];
	foreach ( $subscriptions_database as $id => $subscription ) {
		if ( ! method_exists( $subscription, 'has_product' ) ) {
			continue;
		}
		foreach ( $product_ids as $product_id ) {
			if ( $subscription->has_product( $product_id ) ) {
				$subscriptions[ $id ] = ( 'ids' !== $fields ) ? $subscription : $id;
				break;
			}
		}
	}
	ksort( $subscriptions );
	if ( $limit > 0 ) {
		$subscriptions = array_slice( $subscriptions, 0, $limit, true );
	}
	return $subscriptions;
}
/**
 * Records each user ID passed, in the order received, on the
 * $wcs_mock_made_active_user_ids global. The real function restores the
 * subscriber role that cancelling a subscription can take away.
 *
 * @param int $user_id User ID.
 */
function wcs_make_user_active( $user_id ) {
	global $wcs_mock_made_active_user_ids;
	$wcs_mock_made_active_user_ids[] = $user_id;
}
/**
 * Whether a user holds a subscription, optionally to a given product and in a
 * given set of statuses. Mirrors the real helper closely enough for the
 * `function_exists()` gates production code puts in front of it, which is what
 * decides whether a WCS-dependent code path runs at all.
 *
 * @param int             $user_id    User ID.
 * @param int|string      $product_id Optional product the subscription must hold.
 * @param string|string[] $status     Optional status or statuses; 'any' matches all.
 * @param int[]           $excluded_subscription_ids Optional subscriptions to ignore, as WCS 9+ accepts.
 *
 * @return bool
 */
function wcs_user_has_subscription( $user_id = 0, $product_id = '', $status = 'any', $excluded_subscription_ids = [] ) {
	foreach ( wcs_get_users_subscriptions( (int) $user_id ) as $subscription ) {
		if ( in_array( $subscription->get_id(), $excluded_subscription_ids, true ) ) {
			continue;
		}
		if ( $product_id && ! $subscription->has_product( (int) $product_id ) ) {
			continue;
		}
		if ( 'any' !== $status && ! $subscription->has_status( $status ) ) {
			continue;
		}
		return true;
	}
	return false;
}
/**
 * Build a recurring price string. Real WCS returns localized markup; the mock
 * returns a plain, assertable equivalent from the same argument keys.
 *
 * @param array $args Price string args: recurring_amount, subscription_period,
 *                    subscription_interval.
 *
 * @return string
 */
function wcs_price_string( $args = [] ) {
	$amount   = isset( $args['recurring_amount'] ) ? (string) $args['recurring_amount'] : '';
	$period   = ! empty( $args['subscription_period'] ) ? $args['subscription_period'] : 'month';
	$interval = max( 1, (int) ( $args['subscription_interval'] ?? 1 ) );
	return 1 === $interval
		? sprintf( '%s / %s', $amount, $period )
		: sprintf( '%s every %d %ss', $amount, $interval, $period );
}
if ( ! function_exists( 'wcs_add_time' ) ) {
	/**
	 * Mirror of wcs_add_time(): a number of periods added to a timestamp.
	 *
	 * @param int    $number_of_periods Number of periods.
	 * @param string $period            day, week, month or year.
	 * @param int    $from_timestamp    Timestamp to count from.
	 */
	function wcs_add_time( $number_of_periods, $period, $from_timestamp ) {
		return strtotime( sprintf( '+%d %s', $number_of_periods, $period ), $from_timestamp );
	}
}
function wc_get_price_decimals() {
	return 2;
}
function wcs_get_canonical_product_id( $item ) {
	if ( is_object( $item ) && method_exists( $item, 'get_product_id' ) ) {
		// Real WCS: the variation ID is the canonical ID when present.
		if ( method_exists( $item, 'get_variation_id' ) && $item->get_variation_id() ) {
			return $item->get_variation_id();
		}
		return $item->get_product_id();
	}
	return null;
}
/**
 * Stageable: set the $wcs_mock_product_switchable global to false to simulate
 * a product type that WCS does not allow switching (real WCS checks the
 * product type against the store's switching settings).
 *
 * @param WC_Product|int $product Product to check (ignored).
 */
function wcs_is_product_switchable_type( $product ) {
	unset( $product );
	global $wcs_mock_product_switchable;
	return $wcs_mock_product_switchable ?? true;
}
function wcs_get_days_in_cycle( $period, $interval ) {
	$days_per_period = [
		'day'   => 1,
		'week'  => 7,
		'month' => 30,
		'year'  => 365,
	];
	return ( $days_per_period[ $period ] ?? 0 ) * (int) $interval;
}
function wcs_get_order_item( $item_id, $subscription ) {
	global $wcs_mock_order_items;
	return $wcs_mock_order_items[ $item_id ] ?? null;
}
function wc_string_to_bool( $string ) {
	return is_bool( $string ) ? $string : ( 'yes' === strtolower( $string ) || '1' === $string || 'true' === strtolower( $string ) );
}
function wc_bool_to_string( $bool ) {
	return $bool ? 'yes' : 'no';
}
function wc_clean( $var ) {
	if ( is_array( $var ) ) {
		return array_map( 'wc_clean', $var );
	}
	return is_scalar( $var ) ? sanitize_text_field( $var ) : $var;
}
function wc_price( $price, $args = [] ) {
	return '<span class="woocommerce-Price-amount amount"><bdi><span class="woocommerce-Price-currencySymbol">&#36;</span>' . number_format( (float) $price, 2 ) . '</bdi></span>';
}
if ( ! function_exists( 'wc_get_price_to_display' ) ) {
	function wc_get_price_to_display( $product, $args = [] ) {
		return (float) ( $args['price'] ?? $product->get_price() );
	}
}
function wc_prices_include_tax() {
	global $wcs_mock_prices_include_tax;
	return ! empty( $wcs_mock_prices_include_tax );
}
if ( ! function_exists( 'wc_date_format' ) ) {
	function wc_date_format() {
		$format = get_option( 'date_format' );
		return apply_filters( 'woocommerce_date_format', $format ? $format : 'F j, Y' );
	}
}

if ( ! function_exists( 'wc_time_format' ) ) {
	function wc_time_format() {
		$format = get_option( 'time_format' );
		return apply_filters( 'woocommerce_time_format', $format ? $format : 'g:i a' );
	}
}

if ( ! function_exists( 'wc_format_datetime' ) ) {
	/**
	 * Mirror of WC's wc_format_datetime(): a date in the given format, or in
	 * the site's date format by default. An empty string when there is no
	 * date to format.
	 *
	 * @param WC_DateTime|null $date   Date to format.
	 * @param string           $format Optional. Date format; defaults to the site's.
	 *
	 * @return string
	 */
	function wc_format_datetime( $date, $format = '' ) {
		if ( ! $format ) {
			$format = wc_date_format();
		}
		if ( ! is_a( $date, 'WC_DateTime' ) ) {
			return '';
		}
		return $date->date_i18n( $format );
	}
}

/**
 * Real WC: order statuses considered "paid" (payment received).
 */
function wc_get_is_paid_statuses() {
	return [ 'processing', 'completed' ];
}
if ( ! function_exists( 'wc_get_order_statuses' ) ) {
	function wc_get_order_statuses() {
		return [
			'wc-pending'        => 'Pending payment',
			'wc-processing'     => 'Processing',
			'wc-on-hold'        => 'On hold',
			'wc-completed'      => 'Completed',
			'wc-cancelled'      => 'Cancelled',
			'wc-refunded'       => 'Refunded',
			'wc-failed'         => 'Failed',
			'wc-checkout-draft' => 'Draft',
		];
	}
}
function wc_get_orders( $args ) {
	global $orders_database, $wc_mocks_get_orders_calls, $wc_mocks_orders_ignore_page, $wc_mocks_get_orders_last_args;
	$wc_mocks_get_orders_calls     = (int) $wc_mocks_get_orders_calls + 1;
	$wc_mocks_get_orders_last_args = $args;
	$orders                    = $orders_database;
	if ( isset( $args['type'] ) ) {
		// Real WC defaults to every order type, refunds included; a caller has to ask
		// for 'shop_order' to leave them out.
		$types  = (array) $args['type'];
		$orders = array_filter(
			$orders,
			function( $order ) use ( $types ) {
				return in_array( method_exists( $order, 'get_type' ) ? $order->get_type() : 'shop_order', $types, true );
			}
		);
	}
	if ( isset( $args['parent'] ) ) {
		$orders = array_filter(
			$orders,
			function( $order ) use ( $args ) {
				return method_exists( $order, 'get_parent_id' ) && (int) $order->get_parent_id() === (int) $args['parent'];
			}
		);
	}
	if ( isset( $args['customer_id'] ) ) {
		// Filter by customer. A refund has no customer, so it never matches.
		$orders = array_filter(
			$orders,
			function( $order ) use ( $args ) {
				return method_exists( $order, 'get_customer_id' ) && $order->get_customer_id() === $args['customer_id'];
			}
		);
	}
	if ( ! empty( $args['customer'] ) ) {
		// Real WC: 'customer' accepts a user ID or billing email (or an array of
		// either) and matches orders belonging to ANY of the values — guest
		// orders (customer_id 0) match via their billing email. Email matching
		// happens in SQL under a case-insensitive collation, so compare with
		// strcasecmp() rather than a strict string comparison.
		//
		// The `! empty()` gate is deliberate: both order stores test the query var
		// with `! empty()` too, so an empty value drops the constraint entirely and
		// matches EVERY customer's orders. Guarding with isset() here would invert
		// that and make callers passing an empty customer look safe.
		$customer_values = (array) $args['customer'];
		$orders          = array_filter(
			$orders,
			function( $order ) use ( $customer_values ) {
				if ( ! method_exists( $order, 'get_customer_id' ) ) {
					return false;
				}
				foreach ( $customer_values as $customer_value ) {
					if ( is_numeric( $customer_value ) && $order->get_customer_id() === (int) $customer_value ) {
						return true;
					}
					if ( is_string( $customer_value ) && ! is_numeric( $customer_value ) && 0 === strcasecmp( (string) $order->get_billing_email(), $customer_value ) ) {
						return true;
					}
				}
				return false;
			}
		);
	}
	if ( ! empty( $args['exclude'] ) ) {
		// Both order stores leave out the given order IDs.
		$excluded = array_map( 'intval', (array) $args['exclude'] );
		$orders   = array_filter(
			$orders,
			function( $order ) use ( $excluded ) {
				return ! in_array( (int) $order->get_id(), $excluded, true );
			}
		);
	}
	if ( isset( $args['status'] ) ) {
		// Filter by status. Real wc_get_orders accepts statuses with or without
		// the 'wc-' prefix; normalize both sides so either form matches.
		$statuses = array_map(
			function( $status ) {
				return preg_replace( '/^wc-/', '', $status );
			},
			(array) $args['status']
		);
		$orders   = array_filter(
			$orders,
			function( $order ) use ( $statuses ) {
				return in_array( $order->get_status(), $statuses, true );
			}
		);
	}
	if ( isset( $args['date_created'] ) && is_string( $args['date_created'] ) && str_starts_with( $args['date_created'], '>' ) ) {
		// Support the '>{timestamp}' comparison form used by date-bounded queries.
		$cutoff = (int) substr( $args['date_created'], 1 );
		$orders = array_filter(
			$orders,
			function( $order ) use ( $cutoff ) {
				$date_created = $order->get_date_created();
				return $date_created && $date_created->getTimestamp() > $cutoff;
			}
		);
	}
	if ( isset( $args['date_created'] ) && is_string( $args['date_created'] ) && str_starts_with( $args['date_created'], '<' ) ) {
		// Support the '<{timestamp}' comparison form.
		$cutoff = (int) substr( $args['date_created'], 1 );
		$orders = array_filter(
			$orders,
			function( $order ) use ( $cutoff ) {
				$date_created = $order->get_date_created();
				return $date_created && $date_created->getTimestamp() < $cutoff;
			}
		);
	}
	if ( isset( $args['date_created'] ) && is_string( $args['date_created'] ) && str_contains( $args['date_created'], '...' ) ) {
		// Support the '{timestamp}...{timestamp}' range form. Real WC includes both ends.
		[ $start, $end ] = array_map( 'intval', explode( '...', $args['date_created'], 2 ) );
		$orders          = array_filter(
			$orders,
			function( $order ) use ( $start, $end ) {
				$date_created = $order->get_date_created();
				return $date_created && $date_created->getTimestamp() >= $start && $date_created->getTimestamp() <= $end;
			}
		);
	}
	if ( isset( $args['date_paid'] ) && is_string( $args['date_paid'] ) && str_contains( $args['date_paid'], '...' ) ) {
		// Support the '{timestamp}...{timestamp}' range form. Real WC includes both ends.
		[ $start, $end ] = array_map( 'intval', explode( '...', $args['date_paid'], 2 ) );
		$orders          = array_filter(
			$orders,
			function( $order ) use ( $start, $end ) {
				$date_paid = $order->get_date_paid();
				return $date_paid && $date_paid->getTimestamp() >= $start && $date_paid->getTimestamp() <= $end;
			}
		);
	}
	if ( ! empty( $args['newspack_donation_statement_after'] ) ) {
		// The custom-post-type store has no `field_query`; the caller narrows the query with a `posts_where` filter on this query var.
		$after  = (int) $args['newspack_donation_statement_after'];
		$orders = array_filter(
			$orders,
			function( $order ) use ( $after ) {
				return (int) $order->get_id() > $after;
			}
		);
	}
	// The posts store drops meta_query; wcs_get_orders_with_meta_query() is how a caller keeps it.
	foreach ( (array) ( empty( $GLOBALS['wc_mock_keeps_meta_query'] ) && ! wcs_is_custom_order_tables_usage_enabled() ? [] : ( $args['meta_query'] ?? [] ) ) as $clause ) {
		// Only `=` clauses on a key and value, compared as strings as SQL does.
		if ( is_array( $clause ) && isset( $clause['key'] ) && '=' === ( $clause['compare'] ?? '=' ) ) {
			$orders = array_filter(
				$orders,
				function( $order ) use ( $clause ) {
					return method_exists( $order, 'get_meta' ) && '' !== (string) $order->get_meta( $clause['key'] ) && (string) $order->get_meta( $clause['key'] ) === (string) ( $clause['value'] ?? '' );
				}
			);
		}
	}
	foreach ( (array) ( $args['field_query'] ?? [] ) as $clause ) {
		// HPOS's `field_query`, here only for the order ID compared with '>'.
		if ( is_array( $clause ) && 'id' === ( $clause['field'] ?? '' ) && '>' === ( $clause['compare'] ?? '' ) ) {
			$after  = (int) $clause['value'];
			$orders = array_filter(
				$orders,
				function( $order ) use ( $after ) {
					return (int) $order->get_id() > $after;
				}
			);
		}
	}
	// Real WC sorts by creation date, newest first unless `order` says ASC. The ID
	// tie-breaker stands in for `'orderby' => 'date ID'`; with `date` alone real WC
	// leaves orders created in the same second in no fixed order. `'orderby' => 'ID'`
	// sorts by ID alone.
	$descending = 'ASC' !== strtoupper( (string) ( $args['order'] ?? '' ) );
	$by_id      = in_array( $args['orderby'] ?? '', [ 'ID', 'id' ], true );
	$sort_key   = function( $order ) use ( $by_id ) {
		if ( $by_id ) {
			return [ $order->get_id() ];
		}
		$date_created = $order->get_date_created();
		return [ $date_created ? $date_created->getTimestamp() : 0, $order->get_id() ];
	};
	usort(
		$orders,
		function( $a, $b ) use ( $descending, $sort_key ) {
			$comparison = $sort_key( $a ) <=> $sort_key( $b );
			return $descending ? -$comparison : $comparison;
		}
	);
	$total = count( $orders );
	if ( isset( $args['limit'] ) && (int) $args['limit'] > 0 ) {
		// Real WC pages with `page` as a 1-based offset into the limited set. A test
		// can set $wc_mocks_orders_ignore_page to model a store (or a filter on the
		// query args) that hands back the same rows for every page.
		$page   = ( empty( $wc_mocks_orders_ignore_page ) && isset( $args['page'] ) ) ? max( 1, (int) $args['page'] ) : 1;
		$orders = array_slice( $orders, ( $page - 1 ) * (int) $args['limit'], (int) $args['limit'] );
	}
	if ( 'ids' === ( $args['return'] ?? '' ) ) {
		$orders = array_map(
			function( $order ) {
				return $order->get_id();
			},
			array_values( $orders )
		);
	}
	if ( ! empty( $args['paginate'] ) ) {
		$limit = isset( $args['limit'] ) && (int) $args['limit'] > 0 ? (int) $args['limit'] : max( 1, $total );
		return (object) [
			'orders'        => $orders,
			'total'         => $total,
			'max_num_pages' => (int) ceil( $total / $limit ),
		];
	}
	return $orders;
}

function wc_customer_bought_product( $customer_email, $user_id, $product_id ) {
	global $orders_database;
	// Real WC hands the question to third parties first and returns whatever they
	// answer verbatim, ahead of its own identity check.
	$filtered = apply_filters( 'woocommerce_pre_customer_bought_product', null, $customer_email, $user_id, $product_id );
	if ( null !== $filtered ) {
		return $filtered;
	}
	foreach ( $orders_database as $order ) {
		// Real WC matches the customer user ID OR the billing email, so guest
		// orders count toward the buyer's history. The email comparison runs in
		// SQL under a case-insensitive collation.
		if ( ! method_exists( $order, 'get_customer_id' ) ) {
			continue; // A refund belongs to no customer.
		}
		$matches_user  = $user_id && $order->get_customer_id() === $user_id;
		$matches_email = $customer_email && 0 === strcasecmp( (string) $order->get_billing_email(), (string) $customer_email );
		if ( ! $matches_user && ! $matches_email ) {
			continue;
		}
		// Real WC only counts orders in paid statuses (processing/completed).
		if ( ! $order->has_status( wc_get_is_paid_statuses() ) ) {
			continue;
		}
		foreach ( $order->get_items() as $item ) {
			// Real WC matches both _product_id and _variation_id order item meta.
			if ( $item->get_product_id() === $product_id || ( $item->get_variation_id() && $item->get_variation_id() === $product_id ) ) {
				return true;
			}
		}
	}
	return false;
}
if ( ! class_exists( 'WC_Order_Factory' ) ) {
	class WC_Order_Factory {
		/**
		 * Order IDs requested through get_orders(), for tests.
		 *
		 * @var int[]
		 */
		public static $requested = [];
		/**
		 * Whether a missing ID throws, as the posts data store does for a deleted post.
		 *
		 * @var bool
		 */
		public static $throw_on_missing = false;
		public static function get_orders( $order_ids = [], $skip_invalid = false ) {
			$orders = [];
			foreach ( $order_ids as $order_id ) {
				self::$requested[] = (int) $order_id;
				if ( self::$throw_on_missing && ! wc_get_order( (int) $order_id ) ) {
					throw new \Error( 'Cannot instantiate an order for a missing ID.' );
				}
				$order = wc_get_order( (int) $order_id );
				if ( $order ) {
					$orders[] = $order;
				}
			}
			return $orders;
		}
	}
}
function wc_get_order( $order_id ) {
	global $orders_database, $subscriptions_database;
	// Real WC: an order object passes through as itself.
	if ( is_object( $order_id ) ) {
		return $order_id;
	}
	foreach ( $orders_database as $order ) {
		if ( $order->get_id() === $order_id ) {
			return $order;
		}
	}
	// Real WC: WC_Subscription extends WC_Order, so wc_get_order resolves a subscription ID too.
	if ( isset( $subscriptions_database[ $order_id ] ) ) {
		return $subscriptions_database[ $order_id ];
	}
	return false;
}
function wc_get_product( $product_id ) {
	global $products_database;
	if ( $product_id instanceof WC_Product ) {
		return $product_id;
	}
	return $products_database[ $product_id ] ?? false;
}
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency() {
		return 'USD';
	}
}
/**
 * Minimal stand-in for WooCommerce's admin field renderer. The input is always `type="text"`
 * and custom attributes such as `min` are not printed, so a test can't assert on them.
 *
 * Without a `value`, WooCommerce reads the field's meta off the global post, so the product
 * editor shows whatever was last saved. The mock does the same, or a test of what the editor
 * shows would see an empty field where production shows the stored value.
 *
 * @param array $field The field definition.
 */
function woocommerce_wp_text_input( $field ) {
	global $post;
	$value      = $field['value'] ?? ( $post ? get_post_meta( $post->ID, $field['id'] ?? '', true ) : '' );
	$attributes = '';
	foreach ( (array) ( $field['custom_attributes'] ?? [] ) as $attribute => $attribute_value ) {
		$attributes .= ' ' . esc_attr( $attribute ) . '="' . esc_attr( $attribute_value ) . '"';
	}
	printf(
		'<p class="form-field %1$s"><label for="%2$s">%3$s</label><input type="text" id="%2$s" name="%4$s" value="%5$s"%6$s /></p>',
		esc_attr( $field['wrapper_class'] ?? '' ),
		esc_attr( $field['id'] ?? '' ),
		esc_html( $field['label'] ?? '' ),
		esc_attr( $field['name'] ?? ( $field['id'] ?? '' ) ),
		esc_attr( $value ),
		$attributes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	);
}
/**
 * Minimal stand-in for WooCommerce's admin select renderer, so a callback that renders a select
 * beside text fields can run end to end. The options themselves are not rendered.
 *
 * @param array $field The field definition.
 */
function woocommerce_wp_select( $field ) {
	printf(
		'<p class="form-field %1$s"><label for="%2$s">%3$s</label><select id="%2$s" name="%4$s"></select></p>',
		esc_attr( $field['wrapper_class'] ?? '' ),
		esc_attr( $field['id'] ?? '' ),
		esc_html( $field['label'] ?? '' ),
		esc_attr( $field['name'] ?? ( $field['id'] ?? '' ) )
	);
}
/**
 * Textarea counterpart of woocommerce_wp_text_input(), same caveat.
 *
 * @param array $field The field definition.
 */
function woocommerce_wp_textarea_input( $field ) {
	printf(
		'<p class="form-field %1$s"><label for="%2$s">%3$s</label><textarea id="%2$s" name="%4$s">%5$s</textarea></p>',
		esc_attr( $field['wrapper_class'] ?? '' ),
		esc_attr( $field['id'] ?? '' ),
		esc_html( $field['label'] ?? '' ),
		esc_attr( $field['name'] ?? ( $field['id'] ?? '' ) ),
		esc_textarea( $field['value'] ?? '' )
	);
}
/**
 * Recording mock: notices land on the $wc_mock_notices global so tests can
 * assert the reader-facing half of code paths gated on
 * function_exists( 'wc_add_notice' ).
 *
 * @param string $message     Notice message.
 * @param string $notice_type Notice type: 'success' | 'error' | 'notice'.
 * @param array  $data        Extra notice data (unused).
 */
function wc_add_notice( $message, $notice_type = 'success', $data = [] ) {
	global $wc_mock_notices;
	$wc_mock_notices[] = [
		'notice' => $message,
		'type'   => $notice_type,
	];
}
function wc_get_notices() {
	return $GLOBALS['newspack_test_wc_notices'] ?? [];
}
function wc_set_notices( $notices ) {
	$GLOBALS['newspack_test_wc_notices'] = $notices;
}
function wc_print_notices() {}
/**
 * Print one notice.
 *
 * @param string $message     Notice message.
 * @param string $notice_type Notice type.
 */
function wc_print_notice( $message, $notice_type = 'success' ) {
	echo '<div class="woocommerce-' . esc_attr( $notice_type ) . '">' . wp_kses_post( $message ) . '</div>';
}
function wcs_get_subscription_status_name( $status ) {
	if ( 'cancelled' === $status ) {
		return _x( 'Cancelled', 'Subscription status', 'woocommerce-subscriptions' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
	}
	if ( 'pending-cancel' === $status ) {
		return _x( 'Pending Cancellation', 'Subscription status', 'woocommerce-subscriptions' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
	}
	return ucfirst( $status );
}
if ( ! function_exists( 'wc_get_account_orders_actions' ) ) {
	/**
	 * Stub for WooCommerce wc_get_account_orders_actions(): Pay for an order awaiting
	 * payment, its URL filtered as real WC_Order::get_checkout_payment_url() filters it,
	 * View for every order, then the filter plugins use to change them.
	 *
	 * @param WC_Order $order Order.
	 * @return array[]
	 */
	function wc_get_account_orders_actions( $order ) {
		$actions = [];
		if ( $order->needs_payment() ) {
			$actions['pay'] = [
				'url'  => apply_filters( 'woocommerce_get_checkout_payment_url', $order->get_checkout_payment_url(), $order ),
				'name' => 'Pay',
			];
		}
		$actions['view'] = [
			'url'  => $order->get_view_order_url(),
			'name' => 'View',
		];
		return apply_filters( 'woocommerce_my_account_my_orders_actions', $actions, $order );
	}
}

function wcs_get_all_user_actions_for_subscription( $subscription, $user_id ) {
	return apply_filters( 'wcs_view_subscription_actions', [], $subscription, $user_id );
}
if ( ! class_exists( 'WC_CSV_Exporter' ) ) {
	/**
	 * Mock of WooCommerce's WC_CSV_Exporter abstract (includes/export/abstract-wc-csv-exporter.php).
	 *
	 * Replicates the column handling, escaping, and row-formatting semantics of the
	 * real class so Newspack exporter subclasses can be unit-tested without WC.
	 * File-writing and header-sending surfaces are intentionally omitted; the
	 * mock_export_rows() / get_prepared_row_data() / get_mock_total_rows() helpers
	 * are test-only accessors that do not exist on the real class.
	 */
	abstract class WC_CSV_Exporter {
		protected $export_type       = '';
		protected $filename          = 'wc-export.csv';
		protected $limit             = 50;
		protected $exported_row_count = 0;
		protected $row_data          = [];
		protected $total_rows        = 0;
		protected $column_names      = [];
		protected $columns_to_export = [];
		protected $delimiter         = ',';

		abstract public function prepare_data_to_export();

		public function get_column_names() {
			return apply_filters( "woocommerce_{$this->export_type}_export_column_names", $this->column_names, $this );
		}
		public function set_column_names( $column_names ) {
			$this->column_names = [];
			foreach ( $column_names as $column_id => $column_name ) {
				$this->column_names[ wc_clean( $column_id ) ] = wc_clean( $column_name );
			}
		}
		public function get_columns_to_export() {
			return $this->columns_to_export;
		}
		public function get_delimiter() {
			return apply_filters( "woocommerce_{$this->export_type}_export_delimiter", $this->delimiter );
		}
		public function set_columns_to_export( $columns ) {
			$this->columns_to_export = array_map( 'wc_clean', $columns );
		}
		public function is_column_exporting( $column_id ) {
			$column_id         = strstr( $column_id, ':' ) ? current( explode( ':', $column_id ) ) : $column_id;
			$columns_to_export = $this->get_columns_to_export();
			if ( empty( $columns_to_export ) ) {
				return true;
			}
			return in_array( $column_id, $columns_to_export, true ) || 'meta' === $column_id;
		}
		public function get_default_column_names() {
			return [];
		}
		public function set_filename( $filename ) {
			$this->filename = sanitize_file_name( str_replace( '.csv', '', $filename ) . '.csv' );
		}
		public function get_filename() {
			return sanitize_file_name( apply_filters( "woocommerce_{$this->export_type}_export_get_filename", $this->filename ) );
		}
		protected function get_csv_data() {
			return $this->export_rows();
		}
		protected function export_column_headers() {
			$columns    = $this->get_column_names();
			$export_row = [];
			$buffer     = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen
			ob_start();
			foreach ( $columns as $column_id => $column_name ) {
				if ( ! $this->is_column_exporting( $column_id ) ) {
					continue;
				}
				$export_row[] = $this->format_data( $column_name );
			}
			$this->fputcsv( $buffer, $export_row );
			return ob_get_clean();
		}
		protected function get_data_to_export() {
			return $this->row_data;
		}
		protected function export_rows() {
			$data   = $this->get_data_to_export();
			$buffer = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen
			ob_start();
			array_walk( $data, [ $this, 'export_row' ], $buffer );
			return apply_filters( "woocommerce_{$this->export_type}_export_rows", ob_get_clean(), $this );
		}
		protected function export_row( $row_data, $key, $buffer ) {
			$columns    = $this->get_column_names();
			$export_row = [];
			foreach ( $columns as $column_id => $column_name ) {
				if ( ! $this->is_column_exporting( $column_id ) ) {
					continue;
				}
				if ( isset( $row_data[ $column_id ] ) ) {
					$export_row[] = $this->format_data( $row_data[ $column_id ] );
				} else {
					$export_row[] = '';
				}
			}
			$this->fputcsv( $buffer, $export_row );
			++$this->exported_row_count;
		}
		public function get_limit() {
			return apply_filters( "woocommerce_{$this->export_type}_export_batch_limit", $this->limit, $this );
		}
		public function set_limit( $limit ) {
			$this->limit = absint( $limit );
		}
		public function get_total_exported() {
			return $this->exported_row_count;
		}
		public function escape_data( $data ) {
			$active_content_triggers = [ '=', '+', '-', '@', chr( 0x09 ), chr( 0x0d ) ];
			if ( is_int( $data ) || is_float( $data ) ) {
				return $data;
			}
			if ( in_array( mb_substr( $data, 0, 1 ), $active_content_triggers, true ) ) {
				$data = "'" . $data;
			}
			return $data;
		}
		public function format_data( $data ) {
			if ( ! is_scalar( $data ) ) {
				if ( is_a( $data, 'WC_Datetime' ) ) {
					$data = $data->date( 'Y-m-d G:i:s' );
				} else {
					$data = '';
				}
			} elseif ( is_bool( $data ) ) {
				$data = $data ? 1 : 0;
			}
			return $this->escape_data( $data );
		}
		protected function implode_values( $values ) {
			$values_to_implode = [];
			foreach ( $values as $value ) {
				$value               = (string) is_scalar( $value ) ? html_entity_decode( $value, ENT_QUOTES ) : '';
				$values_to_implode[] = str_replace( ',', '\\,', $value );
			}
			return implode( ', ', $values_to_implode );
		}
		protected function fputcsv( $buffer, $export_row ) {
			fputcsv( $buffer, $export_row, $this->get_delimiter(), '"', "\0" ); // phpcs:ignore
		}

		/** Test-only accessors below (not present on the real WC_CSV_Exporter). */
		public function mock_export_rows() {
			return $this->export_rows();
		}
		public function test_set_row_data( $rows ) {
			$this->row_data = $rows;
		}
		public function get_prepared_row_data() {
			return $this->row_data;
		}
		public function get_mock_total_rows() {
			return $this->total_rows;
		}
	}
}

if ( ! class_exists( 'WC_CSV_Batch_Exporter' ) ) {
	/**
	 * Mock of WC_CSV_Batch_Exporter (includes/export/abstract-wc-csv-batch-exporter.php).
	 * Paging/percent semantics match the real class, and generate_file() appends
	 * each page to the data file as the real class does — the export file is the
	 * only evidence the AJAX handler has that a page was written, so a mock that
	 * skipped it could not exercise that path. Use
	 * newspack_test_remove_export_files() to clear the staged files.
	 */
	abstract class WC_CSV_Batch_Exporter extends WC_CSV_Exporter {
		protected $page = 1;
		public function __construct() {
			$this->column_names = $this->get_default_column_names();
		}
		public function get_page() {
			return $this->page;
		}
		public function set_page( $page ) {
			$this->page = absint( $page );
		}
		public function get_total_exported() {
			return ( ( $this->get_page() - 1 ) * $this->get_limit() ) + $this->exported_row_count;
		}
		public function get_percent_complete() {
			return $this->total_rows ? (int) floor( ( $this->get_total_exported() / $this->total_rows ) * 100 ) : 100;
		}
		public function generate_file() {
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
			if ( 1 === $this->get_page() ) {
				// A run starts from a clean file, as in the real class.
				foreach ( [ $this->get_file_path(), $this->get_headers_row_file_path() ] as $temp_file ) {
					if ( file_exists( $temp_file ) ) {
						unlink( $temp_file );
					}
				}
			}
			$this->prepare_data_to_export();
			file_put_contents( $this->get_file_path(), $this->export_rows(), FILE_APPEND );
			// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
		}
		public function get_headers_row_file() {
			$file = chr( 239 ) . chr( 187 ) . chr( 191 ) . $this->export_column_headers();
			if ( file_exists( $this->get_headers_row_file_path() ) ) {
				$file = file_get_contents( $this->get_headers_row_file_path() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			}
			return $file;
		}
		protected function get_headers_row_file_path() {
			return $this->get_file_path() . '.headers';
		}
		protected function get_file_path() {
			return trailingslashit( sys_get_temp_dir() ) . $this->get_filename();
		}
	}
}

if ( ! class_exists( 'WCS_Customer_Store' ) ) {
	/**
	 * Mock of WCS_Customer_Store. Drive get_users_subscription_ids() via the
	 * static $mock_user_subscription_ids fixture map ( user_id => int[] ).
	 */
	class WCS_Customer_Store {
		public static $mock_user_subscription_ids = [];
		public static function instance() {
			return new self();
		}
		public function get_users_subscription_ids( $user_id ) {
			return self::$mock_user_subscription_ids[ $user_id ] ?? [];
		}
	}
}

if ( ! class_exists( 'WCS_Retry_Manager' ) ) {
	/**
	 * Mock of WCS_Retry_Manager. Retries are on when the real setting is 'yes'; drive
	 * the store's retry counts via the static $mock_retry_counts map ( order_id => int ).
	 */
	class WCS_Retry_Manager {
		public static $mock_retry_counts = [];
		public static function is_retry_enabled() {
			return 'yes' === get_option( 'woocommerce_subscriptions_enable_retry', 'no' );
		}
		public static function store() {
			return new class() {
				public function get_retry_count_for_order( $order_id ) {
					return WCS_Retry_Manager::$mock_retry_counts[ $order_id ] ?? 0;
				}
			};
		}
	}
}

if ( ! class_exists( 'WCS_Retry_Rule' ) ) {
	/**
	 * Mock of WCS_Retry_Rule, read from the same raw rule data as the real class.
	 */
	class WCS_Retry_Rule {
		protected $data;
		public function __construct( $rule_data ) {
			$this->data = $rule_data;
		}
		public function get_retry_interval() {
			return $this->data['retry_after_interval'] ?? 0;
		}
		public function has_email_template( $recipient = 'customer' ) {
			return ! empty( $this->data[ 'email_template_' . $recipient ] );
		}
		public function get_email_template( $recipient = 'customer' ) {
			return $this->data[ 'email_template_' . $recipient ] ?? '';
		}
	}
}

if ( ! class_exists( 'WCS_Admin_Post_Types' ) ) {
	/**
	 * Mock of WCS_Admin_Post_Types exposing set_post__in_query_var() with the
	 * real class's intersect/none semantics ($post__in_none = [ 0 ]).
	 */
	class WCS_Admin_Post_Types {
		public static function set_post__in_query_var( $query_vars, $post_ids ) {
			$post__in_none = [ 0 ];
			if ( empty( $post_ids ) ) {
				$query_vars['post__in'] = $post__in_none;
			} elseif ( ! isset( $query_vars['post__in'] ) ) {
				$query_vars['post__in'] = $post_ids;
			} elseif ( $post__in_none !== $query_vars['post__in'] ) {
				$intersecting_post_ids  = array_intersect( $query_vars['post__in'], $post_ids );
				$query_vars['post__in'] = empty( $intersecting_post_ids ) ? $post__in_none : $intersecting_post_ids;
			}
			return $query_vars;
		}
	}
}

function wcs_get_subscription_statuses() {
	return [
		'wc-pending'        => 'Pending',
		'wc-active'         => 'Active',
		'wc-on-hold'        => 'On hold',
		'wc-cancelled'      => 'Cancelled',
		'wc-switched'       => 'Switched',
		'wc-expired'        => 'Expired',
		'wc-pending-cancel' => 'Pending Cancellation',
	];
}
function wcs_sanitize_subscription_status_key( $status_key ) {
	$status_key = sanitize_key( $status_key );
	return 'wc-' === substr( $status_key, 0, 3 ) ? $status_key : 'wc-' . $status_key;
}
function wcs_subscription_search( $term ) {
	global $wcs_mock_subscription_search_results;
	return $wcs_mock_subscription_search_results[ $term ] ?? [];
}
function wcs_is_custom_order_tables_usage_enabled() {
	global $wcs_mock_hpos_enabled;
	return ! empty( $wcs_mock_hpos_enabled );
}
function wcs_get_orders_with_meta_query( $args ) {
	global $wcs_mock_orders_with_meta_query_args, $wcs_mock_orders_with_meta_query_result, $subscriptions_database;
	$wcs_mock_orders_with_meta_query_args = $args;
	if ( isset( $wcs_mock_orders_with_meta_query_result ) ) {
		return $wcs_mock_orders_with_meta_query_result;
	}
	if ( 'shop_order' === ( $args['type'] ?? '' ) ) {
		$GLOBALS['wc_mock_keeps_meta_query'] = true;
		try {
			return wc_get_orders( $args );
		} finally {
			$GLOBALS['wc_mock_keeps_meta_query'] = false;
		}
	}
	// Default: page the mock subscriptions database honoring limit/offset,
	// mirroring wc_get_orders' paginate => true return shape. Meta query clauses
	// comparing with `=` (the default) are honored; other compares are ignored.
	// `post__in` is honored too, [ 0 ] (WCS's "no results" sentinel) included.
	$ids = [];
	foreach ( $subscriptions_database as $id => $subscription ) {
		if ( isset( $args['post__in'] ) && ! in_array( (int) $id, array_map( 'intval', (array) $args['post__in'] ), true ) ) {
			continue;
		}
		foreach ( $args['meta_query'] ?? [] as $clause ) {
			if ( is_array( $clause ) && isset( $clause['key'], $clause['value'] ) && '=' === ( $clause['compare'] ?? '=' )
				&& (string) $subscription->get_meta( $clause['key'], true ) !== (string) $clause['value'] ) {
				continue 2;
			}
		}
		$ids[] = $id;
	}
	$total  = count( $ids );
	$offset = isset( $args['offset'] ) ? (int) $args['offset'] : 0;
	$limit  = isset( $args['limit'] ) && (int) $args['limit'] > 0 ? (int) $args['limit'] : $total;
	$ids    = array_slice( $ids, $offset, $limit );
	if ( ! empty( $args['paginate'] ) ) {
		return (object) [
			'orders'        => $ids,
			'total'         => $total,
			'max_num_pages' => $limit > 0 ? (int) ceil( $total / $limit ) : 1,
		];
	}
	return $ids;
}

/**
 * Delete the CSV export temp files staged by the batch-exporter mock, so a
 * test class that drives generate_file() leaves the uploads dir as it found
 * it. No-op unless the exporter base class is loaded.
 */
function newspack_test_remove_export_files() {
	if ( ! class_exists( '\Newspack\CSV_Batch_Exporter' ) ) {
		return;
	}
	$files = glob( trailingslashit( \Newspack\CSV_Batch_Exporter::get_exports_dir() ) . '*.csv*' );
	// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
	foreach ( (array) $files as $file ) {
		unlink( $file );
	}
	// phpcs:enable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
}

function wc_get_template( $template_name, $args = [] ) {
	$plugin_dir   = dirname( __DIR__, 2 );
	$templates_dir = $plugin_dir . '/includes/plugins/woocommerce/my-account/templates/v1/';
	$map = [
		'myaccount/group-picker.php'               => $templates_dir . 'group-picker.php',
		'myaccount/group-subscription-members.php' => $templates_dir . 'group-subscription-members.php',
		'myaccount/group.php'                      => $templates_dir . 'group.php',
		'myaccount/my-donations.php'               => $templates_dir . 'my-donations.php',
		'myaccount/my-subscriptions.php'           => $templates_dir . 'my-subscriptions.php',
		'myaccount/related-orders.php'             => $templates_dir . 'related-orders.php',
	];
	if ( isset( $map[ $template_name ] ) && file_exists( $map[ $template_name ] ) ) {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		extract( $args );
		include $map[ $template_name ];
	}
}

/**
 * Minimal mock for WC_Webhook. generate_signature() mirrors the real
 * WC_Webhook::generate_signature() (default sha256; the
 * woocommerce_webhook_hash_algorithm filter is not applied) so signature
 * verification can be tested.
 */
class WC_Webhook {
	public static $registry = [];
	private $id     = 0;
	private $secret = '';
	public function set_name( $value ) {}
	public function set_topic( $value ) {}
	public function set_status( $value ) {}
	public function set_delivery_url( $value ) {}
	public function set_user_id( $value ) {}
	public function set_secret( $value ) {
		$this->secret = $value;
	}
	public function delete( $force = false ) {
		unset( self::$registry[ $this->id ] );
	}
	public function get_id() {
		return $this->id;
	}
	public function get_secret() {
		return $this->secret;
	}
	public function save() {
		if ( ! $this->id ) {
			$this->id = count( self::$registry ) + 1;
		}
		self::$registry[ $this->id ] = $this;
		return $this->id;
	}
	public function generate_signature( $payload ) {
		return base64_encode( hash_hmac( 'sha256', $payload, wp_specialchars_decode( $this->secret, ENT_QUOTES ), true ) );
	}
}
function wc_get_webhook( $id ) {
	return isset( WC_Webhook::$registry[ (int) $id ] ) ? WC_Webhook::$registry[ (int) $id ] : null;
}

/**
 * Mirror of the mock subscriptions and orders into WooCommerce's HPOS order tables.
 *
 * Code that answers subscription questions in SQL (Subscribers_Index)
 * cannot see the in-memory $subscriptions_database. While $wcs_mock_hpos_enabled
 * is set, any query touching the order tables first rewrites them from the mock
 * database, so such code reads what the test set up. The tables are created
 * when this file loads, outside the test transaction, so they are real tables:
 * MySQL cannot reference a temporary table twice in one query. Rows written
 * inside a test roll back with it.
 */
function wc_mocks_create_order_tables() {
	global $wpdb;
	$charset = $wpdb->get_charset_collate();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// A test database may hold the table from before a column was added.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wc_orders" );
	$wpdb->query( "CREATE TABLE {$wpdb->prefix}wc_orders ( id bigint(20) unsigned NOT NULL, type varchar(20), status varchar(20), customer_id bigint(20) unsigned, parent_order_id bigint(20) unsigned, date_created_gmt datetime, date_updated_gmt datetime, PRIMARY KEY (id) ) {$charset}" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wc_orders_meta ( id bigint(20) unsigned NOT NULL AUTO_INCREMENT, order_id bigint(20) unsigned, meta_key varchar(255), meta_value longtext, PRIMARY KEY (id), KEY order_id (order_id) ) {$charset}" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}woocommerce_order_items ( order_item_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, order_item_name text, order_item_type varchar(200), order_id bigint(20) unsigned, PRIMARY KEY (order_item_id), KEY order_id (order_id) ) {$charset}" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}woocommerce_order_itemmeta ( meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, order_item_id bigint(20) unsigned, meta_key varchar(255), meta_value longtext, PRIMARY KEY (meta_id), KEY order_item_id (order_item_id) ) {$charset}" );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Rewrite the mirrored order tables from $subscriptions_database and $orders_database.
 */
function wc_mocks_sync_order_tables() {
	global $wpdb, $subscriptions_database, $orders_database;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// DELETE, not TRUNCATE: TRUNCATE commits the test's open transaction.
	foreach ( [ 'wc_orders', 'wc_orders_meta', 'woocommerce_order_items', 'woocommerce_order_itemmeta' ] as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table}" );
	}
	// The mocks number orders and subscriptions apart. An order whose ID matches a subscription's is
	// dropped, so fixtures needing both give the subscription its own ID.
	$orders = (array) $subscriptions_database;
	foreach ( (array) $orders_database as $order ) {
		$orders += [ $order->get_id() => $order ];
	}
	foreach ( $orders as $id => $subscription ) {
		$is_order = $subscription instanceof WC_Order;
		if ( ! $is_order && ! $subscription instanceof WC_Subscription ) {
			continue;
		}
		$created = $subscription->get_date_created();
		$wpdb->insert(
			$wpdb->prefix . 'wc_orders',
			[
				'id'               => (int) $id,
				'type'             => $is_order ? 'shop_order' : 'shop_subscription',
				// Post statuses WooCommerce does not prefix, such as trash, keep their own name.
				'status'           => in_array( $subscription->get_status(), [ 'trash', 'draft', 'auto-draft' ], true ) ? $subscription->get_status() : 'wc-' . $subscription->get_status(),
				'customer_id'      => (int) $subscription->get_customer_id(),
				'parent_order_id'  => $is_order ? 0 : (int) $subscription->get_parent_id(),
				'date_created_gmt' => gmdate( 'Y-m-d H:i:s', $created ? $created->getTimestamp() : time() ),
				'date_updated_gmt' => $subscription->data['date_modified'] ?? gmdate( 'Y-m-d H:i:s', $created ? $created->getTimestamp() : time() ),
			]
		);
		$meta = $subscription->meta;
		foreach ( $subscription->data['dates'] ?? [] as $type => $date ) {
			$meta[ '_schedule_' . $type ] = $date;
		}
		// The gifting stub keeps recipients in a static map; real WCS stores them as this meta.
		if ( class_exists( 'WCS_Gifting' ) && isset( WCS_Gifting::$recipients[ $id ] ) ) {
			$meta['_recipient_user'] = WCS_Gifting::$recipients[ $id ];
		}
		foreach ( $meta as $key => $value ) {
			$wpdb->insert(
				$wpdb->prefix . 'wc_orders_meta',
				[
					'order_id'   => (int) $id,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => maybe_serialize( $value ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				]
			);
		}
		foreach ( $subscription->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
				continue;
			}
			$wpdb->insert(
				$wpdb->prefix . 'woocommerce_order_items',
				[
					'order_item_type' => 'line_item',
					'order_id'        => (int) $id,
				]
			);
			$item_id = (int) $wpdb->insert_id;
			$product = [
				'_product_id'   => (int) $item->get_product_id(),
				'_variation_id' => method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0,
			];
			foreach ( $product as $key => $value ) {
				$wpdb->insert(
					$wpdb->prefix . 'woocommerce_order_itemmeta',
					[
						'order_item_id' => $item_id,
						'meta_key'      => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value'    => (string) $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					]
				);
			}
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

wc_mocks_create_order_tables();
add_filter(
	'query',
	function ( $query ) {
		global $wpdb, $wcs_mock_hpos_enabled;
		static $syncing = false;
		if ( empty( $wcs_mock_hpos_enabled ) || $syncing || ( false === strpos( $query, $wpdb->prefix . 'wc_orders' ) && false === strpos( $query, $wpdb->prefix . 'woocommerce_order_item' ) ) ) {
			return $query;
		}
		$syncing = true;
		wc_mocks_sync_order_tables();
		$syncing = false;
		return $query;
	}
);
