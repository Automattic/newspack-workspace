<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Tests the modal checkout's part in gift subscriptions.
 *
 * @package Newspack_Blocks
 */

use Newspack\Gift_Subscriptions;
use Newspack_Blocks\Modal_Checkout;

require_once __DIR__ . '/class-newspack-gift-subscriptions-stub.php';

/**
 * Gift subscriptions in the modal checkout.
 */
class ModalCheckoutGiftTest extends WP_UnitTestCase_Blocks { // phpcs:ignore
	/**
	 * Reset the gift stub and the request.
	 */
	public function set_up() {
		parent::set_up();
		Gift_Subscriptions::$stub_available            = true;
		Gift_Subscriptions::$stub_enabled              = true;
		Gift_Subscriptions::$stub_gift_cart            = false;
		Gift_Subscriptions::$stub_paying_gift_order    = false;
		Gift_Subscriptions::$stub_set_cart_gift_result = true;
		Gift_Subscriptions::$stub_set_cart_gift_calls  = [];
	}

	/**
	 * Clean up the request.
	 */
	public function tear_down() {
		$_POST    = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	/**
	 * Hold a cart with one plan in it. Defines WC(), so only a test running in its own
	 * process may call it.
	 */
	private function use_cart_with_one_plan() {
		if ( ! $this->isInIsolation() ) {
			$this->fail( 'use_cart_with_one_plan() defines WC(), which would leak into later tests outside a separate process.' );
		}
		if ( ! function_exists( 'WC' ) ) {
			/**
			 * Stand-in for WooCommerce's WC(), isolated to this process.
			 *
			 * @return object
			 */
			function WC() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global, isolated to a separate test process.
				return $GLOBALS['newspack_blocks_gift_test_wc'];
			}
		}
		$GLOBALS['newspack_blocks_gift_test_wc'] = (object) [
			'cart' => new class() {
				/**
				 * The cart's items.
				 *
				 * @return array
				 */
				public function get_cart() {
					return [
						'plan' => [
							'product_id'   => 12,
							'variation_id' => 0,
						],
					];
				}
			},
		];
	}

	/**
	 * Stand in for the gifting extension, recording the recipients it attaches.
	 * Defines classes, so only a test running in its own process may call it.
	 *
	 * @return object The stand-in for WCS_Gifting.
	 */
	private function use_gifting_extension() {
		if ( ! $this->isInIsolation() ) {
			$this->fail( 'use_gifting_extension() defines classes, which would leak into later tests outside a separate process.' );
		}
		$gifting = new class() {
			/**
			 * Recipients attached to cart items.
			 *
			 * @var string[]
			 */
			public static $recipients = [];

			/**
			 * Whether an email address is the reader's own.
			 *
			 * @param string $email Email address.
			 * @return bool
			 */
			public static function email_belongs_to_current_user( $email ) {
				return 'olivia.grant@yourgroovydomain.com' === $email;
			}

			/**
			 * Attach a recipient to a cart item.
			 *
			 * @param array  $item  Cart item.
			 * @param string $key   Cart item key.
			 * @param string $email Recipient's email address.
			 */
			public static function update_cart_item_recipient( $item, $key, $email ) {
				self::$recipients[ $key ] = $email;
			}
		};
		$cart    = new class() {
			/**
			 * Whether a cart item can be given.
			 *
			 * @param array $item Cart item.
			 * @return bool
			 */
			public static function is_giftable_item( $item ) {
				return ! empty( $item );
			}
		};
		class_alias( get_class( $gifting ), 'WCS_Gifting' );
		class_alias( get_class( $cart ), 'WCSG_Cart' );
		return $gifting;
	}

	/**
	 * Post a gift recipient the way the checkout form does.
	 *
	 * @param bool $ticked Whether the "This is a gift" checkbox is ticked.
	 */
	private function post_recipient( $ticked ) {
		$_POST['wcsg_gift_recipients_email'] = 'daniel.brooks@yourgroovydomain.com';
		if ( $ticked ) {
			$_POST['newspack_wcsg_is_gift'] = 'on';
		}
	}

	/**
	 * The recipient's name and send date errors point at their fields, so the checkout can show each
	 * on its field and send the reader back to the step that holds it. The gift limit gets an id
	 * of its own, so it shows on that step too. Other errors, and data a field already has, are
	 * left alone.
	 */
	public function test_gift_recipient_name_errors_point_at_their_fields() {
		$errors = new WP_Error();
		$errors->add( 'newspack_gift_first_name', 'Enter their first name.' );
		$errors->add( 'newspack_gift_last_name', 'Enter their last name.' );
		$errors->add( 'newspack_gift_send_date', 'Choose a date to send it.' );
		$errors->add( 'newspack_gift_limit', 'You’ve given as many gifts as you can for now.' );
		$errors->add( 'billing_email', 'Enter your email address.', [ 'id' => 'billing_email' ] );

		Modal_Checkout::tag_gift_recipient_errors( [], $errors );

		$this->assertSame( [ 'id' => 'newspack_gift_recipient_first_name' ], $errors->get_error_data( 'newspack_gift_first_name' ) );
		$this->assertSame( [ 'id' => 'newspack_gift_recipient_last_name' ], $errors->get_error_data( 'newspack_gift_last_name' ) );
		$this->assertSame( [ 'id' => 'newspack_gift_send_date' ], $errors->get_error_data( 'newspack_gift_send_date' ) );
		$this->assertSame( [ 'id' => 'newspack_gift_limit' ], $errors->get_error_data( 'newspack_gift_limit' ) );
		$this->assertSame( [ 'id' => 'billing_email' ], $errors->get_error_data( 'billing_email' ) );

		$tagged = new WP_Error( 'newspack_gift_first_name', 'Enter their first name.', [ 'id' => 'somewhere_else' ] );
		Modal_Checkout::tag_gift_recipient_errors( [], $tagged );
		$this->assertSame( [ 'id' => 'somewhere_else' ], $tagged->get_error_data( 'newspack_gift_first_name' ) );
	}

	/**
	 * A gift paid for late is titled as the gift checkout is, with no gift in the cart.
	 */
	public function test_late_gift_payment_is_titled_as_a_gift() {
		Gift_Subscriptions::$stub_paying_gift_order = true;
		$this->assertSame( 'Give a subscription', Modal_Checkout::get_gift_mode_title() );
	}

	/**
	 * In gift mode, the shipping fields are headed as the gift's delivery address, in place
	 * of the gifting extension's notice about them. Outside gift mode they're left alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_mode_heads_the_shipping_fields_as_the_delivery_address() {
		$this->use_cart_with_one_plan();
		$_REQUEST['modal_checkout'] = '1';
		add_action( 'woocommerce_before_checkout_shipping_form', 'WCSG_Checkout::maybe_display_recipient_shipping_notice', 10 );

		ob_start();
		Modal_Checkout::render_gift_delivery_heading();
		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( 10, has_action( 'woocommerce_before_checkout_shipping_form', 'WCSG_Checkout::maybe_display_recipient_shipping_notice' ) );

		Gift_Subscriptions::$stub_gift_cart = true;
		ob_start();
		Modal_Checkout::render_gift_delivery_heading();
		$html = ob_get_clean();
		$this->assertStringContainsString( '<h3>Delivery address</h3>', $html );
		$this->assertFalse( has_action( 'woocommerce_before_checkout_shipping_form', 'WCSG_Checkout::maybe_display_recipient_shipping_notice' ) );
	}

	/**
	 * Gift mode asks how the gift reaches its recipient, now by default, with a date field
	 * bound to the dates a gift can be sent on.
	 */
	public function test_gift_mode_asks_how_the_gift_is_delivered() {
		$render = function ( $is_gift_mode ) {
			$email            = '';
			$is_renewal       = false;
			$gift_mode_toggle = false;
			ob_start();
			include dirname( __DIR__, 2 ) . '/src/modal-checkout/templates/form-gift-subscription.php';
			return ob_get_clean();
		};

		$html = $render( true );
		$this->assertMatchesRegularExpression( '/name="newspack_gift_delivery" value="now" checked/', $html );
		$this->assertStringContainsString( 'value="date"', $html );
		$this->assertStringContainsString( 'value="self"', $html );
		$this->assertMatchesRegularExpression( '/type="date"[^>]*min="2026-12-16" max="2027-12-15"[^>]*disabled/', $html );
		$this->assertStringContainsString( 'data-self="We use this to set up their gift."', $html );

		$this->assertStringNotContainsString( 'newspack_gift_delivery', $render( false ) );
	}

	/**
	 * While gifts are on, ticking "This is a gift" outside gift mode attaches no
	 * recipient, so no gift that renews on the giver's card can be bought.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_renewing_gift_outside_gift_mode_while_gifts_are_on() {
		$this->use_cart_with_one_plan();
		$gifting = $this->use_gifting_extension();
		$this->post_recipient( true );

		Modal_Checkout::wcsg_apply_gift_subscription();

		$this->assertSame( [], $gifting::$recipients );
	}

	/**
	 * In gift mode, the recipient is attached to the plan.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_mode_attaches_the_recipient() {
		$this->use_cart_with_one_plan();
		$gifting = $this->use_gifting_extension();
		Gift_Subscriptions::$stub_gift_cart = true;
		$this->post_recipient( false );

		Modal_Checkout::wcsg_apply_gift_subscription();

		$this->assertSame( [ 'plan' => 'daniel.brooks@yourgroovydomain.com' ], $gifting::$recipients );
	}

	/**
	 * With gifts off, the checkbox makes the gifting extension's own gift, as before.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkbox_makes_the_extension_gift_while_gifts_are_off() {
		$this->use_cart_with_one_plan();
		$gifting                          = $this->use_gifting_extension();
		Gift_Subscriptions::$stub_enabled = false;

		$this->post_recipient( false );
		Modal_Checkout::wcsg_apply_gift_subscription();
		$this->assertSame( [], $gifting::$recipients, 'An unticked box gives nothing.' );

		$this->post_recipient( true );
		Modal_Checkout::wcsg_apply_gift_subscription();
		$this->assertSame( [ 'plan' => 'daniel.brooks@yourgroovydomain.com' ], $gifting::$recipients );
	}

	/**
	 * Run the "This is a gift" request the checkbox sends.
	 *
	 * @param string $gift  The posted value.
	 * @param string $nonce The posted nonce.
	 *
	 * @return array{0: array|null, 1: string} The JSON response, and what the request died with.
	 */
	private function request_gift_mode( $gift, $nonce ) {
		$_POST['gift']           = $gift;
		$_REQUEST['_ajax_nonce'] = $nonce;
		$died                    = '';
		ob_start();
		try {
			Modal_Checkout::process_gift_mode_request();
		} catch ( \RuntimeException $e ) {
			$died = $e->getMessage();
		}
		return [ json_decode( (string) ob_get_clean(), true ), $died ];
	}

	/**
	 * The checkbox's request turns the cart into a gift, or back, and reports whether
	 * it did. A request without a valid nonce changes nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_mode_request_switches_the_cart() {
		define( 'DOING_AJAX', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- WordPress's own constant.
		$this->use_cart_with_one_plan();
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function ( $message ) {
					throw new \RuntimeException( (string) $message );
				};
			}
		);
		$nonce = wp_create_nonce( 'newspack_checkout_gift_mode' );

		[ $response ] = $this->request_gift_mode( '1', $nonce );
		$this->assertTrue( $response['success'] );
		[ $response ] = $this->request_gift_mode( '0', $nonce );
		$this->assertTrue( $response['success'] );
		$this->assertSame( [ true, false ], Gift_Subscriptions::$stub_set_cart_gift_calls );

		Gift_Subscriptions::$stub_set_cart_gift_result = false;
		[ $response ] = $this->request_gift_mode( '1', $nonce );
		$this->assertFalse( $response['success'], 'A plan that can’t be given stays as it was.' );

		Gift_Subscriptions::$stub_set_cart_gift_calls = [];
		[ $response, $died ] = $this->request_gift_mode( '1', 'not-a-nonce' );
		$this->assertNull( $response );
		$this->assertSame( '-1', $died );
		$this->assertSame( [], Gift_Subscriptions::$stub_set_cart_gift_calls );
	}

	/**
	 * A gift button gets a variation picker of its own, which shows each variation's gift
	 * price and groups them by gift length, beside the regular picker other buttons for
	 * the product use.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gift_button_gets_a_variation_picker_with_gift_prices() {
		if ( ! function_exists( 'WC' ) ) {
			/**
			 * Stand-in for WooCommerce's WC(), isolated to this process.
			 *
			 * @return object
			 */
			function WC() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce global, isolated to a separate test process.
				return (object) [];
			}
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			/**
			 * Stand-in for WooCommerce's wc_get_product(), isolated to this process.
			 *
			 * @param int $product_id Product ID.
			 * @return object|null
			 */
			function wc_get_product( $product_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mock WooCommerce function, isolated to a separate test process.
				return $GLOBALS['newspack_blocks_test_products'][ $product_id ] ?? null;
			}
		}
		$product = function ( $id ) {
			return new class( $id ) {
				/**
				 * Product ID.
				 *
				 * @var int
				 */
				private $id;

				/**
				 * Constructor.
				 *
				 * @param int $id Product ID.
				 */
				public function __construct( $id ) {
					$this->id = $id;
				}

				/**
				 * Product ID.
				 *
				 * @return int
				 */
				public function get_id() {
					return $this->id;
				}

				/**
				 * Whether the product is of a type: always a variable subscription.
				 *
				 * @param string|string[] $type Type or types.
				 * @return bool
				 */
				public function is_type( $type ) {
					return in_array( 'variable-subscription', (array) $type, true );
				}
			};
		};
		$GLOBALS['newspack_blocks_test_products'] = [
			10 => $product( 10 ),
			20 => $product( 20 ),
		];
		$tiers = new class() {
			/**
			 * Print one card's price line, as the tiers form does.
			 *
			 * @param object $product Product.
			 */
			public static function render_form( $product ) {
				$tiers = apply_filters( 'newspack_subscriptions_tiers_form_tiers', [ 'month_1' => [ 'Plan tiers' ] ], $product );
				echo '<span class="tiers">' . esc_html( implode( ',', array_keys( $tiers ) ) . ':' . $tiers[ array_key_first( $tiers ) ][0] ) . '</span>';
				echo '<span class="price">' . esc_html( wp_strip_all_tags( apply_filters( 'newspack_subscriptions_tiers_card_price_html', null, $product ) ?? 'Plan price' ) ) . '</span>';
			}
		};
		class_alias( get_class( $tiers ), 'Newspack\Subscriptions_Tiers' );
		foreach ( [
			'products'      => [ 10 => true ],
			'gift_products' => [
				10 => true,
				20 => true,
			],
		] as $property => $value ) {
			$reflection = new ReflectionProperty( Modal_Checkout::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, $value );
		}

		ob_start();
		Modal_Checkout::render_variation_selection();
		$html = ob_get_clean();

		preg_match_all( '/<dialog[^>]*data-product-id="(\d+)"\s*(data-gift="1")?.*?<span class="tiers">([^<]*)<\/span><span class="price">([^<]*)<\/span>/s', $html, $matches, PREG_SET_ORDER );
		$this->assertSame(
			[
				[ '10', '', 'month_1:Plan tiers', 'Plan price' ],
				[ '10', 'data-gift="1"', 'all:Gift tiers of 10', 'Gift price of 10' ],
				[ '20', 'data-gift="1"', 'all:Gift tiers of 20', 'Gift price of 20' ],
			],
			array_map( fn( $match ) => array_slice( $match, 1 ), $matches )
		);
		$this->assertNull( apply_filters( 'newspack_subscriptions_tiers_card_price_html', null, $product( 10 ) ), 'Gift prices stay inside the gift picker.' );
		$this->assertSame( [], apply_filters( 'newspack_subscriptions_tiers_form_tiers', [], $product( 10 ) ), 'Gift tiers stay inside the gift picker.' );
	}
}
