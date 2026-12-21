<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class CheckoutButtonBlockTest
 *
 * @package Newspack_Blocks
 */

require_once __DIR__ . '/class-newspack-donations-stub.php';
require_once __DIR__ . '/class-newspack-group-subscription-seats-stub.php';
require_once __DIR__ . '/class-newspack-gift-subscriptions-stub.php';
require_once __DIR__ . '/class-newspack-subscriptions-tiers-stub.php';
require_once NEWSPACK_BLOCKS__PLUGIN_DIR . 'src/blocks/checkout-button/view.php';

/**
 * Checkout Button Block.
 *
 * The product tests use the WC_Product stub and the wc_get_product() mock
 * defined in test-modal-checkout-data.php; the suite loads every test file,
 * so they are available here.
 */
class CheckoutButtonBlockTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Reset the Donations stub between tests.
	 */
	public function set_up() {
		parent::set_up();
		\Newspack\Donations::$stub_donation_product_ids = [];
		\Newspack\Donations::$stub_calls                = [];
		\Newspack\Gift_Subscriptions::$stub_available            = true;
		\Newspack\Gift_Subscriptions::$stub_enabled              = true;
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids  = [];
		\Newspack\Gift_Subscriptions::$stub_gift_only_product_ids = [];
		\Newspack\Subscriptions_Tiers::$stub_tiers               = [];
		\Newspack\Subscriptions_Tiers::$stub_purchasable_tiers   = [];
	}

	/**
	 * Clear product fixtures.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_blocks_test_products'] );
		parent::tear_down();
	}

	/**
	 * Register the donation REST field and return its registered definition.
	 *
	 * Only reads the REST registry — registering twice overwrites the same key,
	 * so there is nothing to reset and no global left mutated for other tests.
	 *
	 * @return array The field definition.
	 */
	private function register_donation_field() {
		\Newspack_Blocks\Checkout_Button\register_donation_rest_field();
		return $GLOBALS['wp_rest_additional_fields']['product']['newspack_is_donation'] ?? [];
	}

	/**
	 * Render the block with the given attributes merged into a minimal valid set.
	 *
	 * @param array $attributes Attributes to override.
	 * @return string Rendered HTML.
	 */
	private function render( $attributes = [] ) {
		return \Newspack_Blocks\Checkout_Button\render_callback(
			array_merge(
				[
					'product'     => '1',
					'variation'   => '',
					'text'        => 'Checkout',
					'is_variable' => false,
				],
				$attributes
			)
		);
	}

	/**
	 * Extract the class attribute value from the rendered <button> element.
	 *
	 * @param string $output Rendered HTML.
	 * @return string Class attribute value, or empty string if not found.
	 */
	private function get_button_class( $output ) {
		if ( preg_match( '/<button[^>]*class="([^"]*)"/', $output, $matches ) ) {
			return $matches[1];
		}
		return '';
	}

	/**
	 * Extract the style attribute value from the rendered <button> element.
	 *
	 * @param string $output Rendered HTML.
	 * @return string Style attribute value, or empty string if not found.
	 */
	private function get_button_style( $output ) {
		if ( preg_match( '/<button[^>]*style="([^"]*)"/', $output, $matches ) ) {
			return $matches[1];
		}
		return '';
	}

	/**
	 * Preset slugs (color, font) should emit has-{slug}-* classes and must NOT
	 * appear as literal CSS values in the inline style attribute.
	 */
	public function test_presets_emit_classes_not_inline_values() {
		$output = $this->render(
			[
				'backgroundColor' => 'primary',
				'textColor'       => 'accent',
				'fontSize'        => 'large',
				'fontFamily'      => 'system-sans-serif',
			]
		);
		$class = $this->get_button_class( $output );
		$style = $this->get_button_style( $output );

		$this->assertStringContainsString( 'has-background', $class );
		$this->assertStringContainsString( 'has-primary-background-color', $class );
		$this->assertStringContainsString( 'has-text-color', $class );
		$this->assertStringContainsString( 'has-accent-color', $class );
		$this->assertStringContainsString( 'has-large-font-size', $class );
		$this->assertStringContainsString( 'has-system-sans-serif-font-family', $class );

		$this->assertStringNotContainsString( 'background-color:primary', $style );
		$this->assertStringNotContainsString( 'color:accent', $style );
		$this->assertStringNotContainsString( 'font-size:large', $style );
		$this->assertStringNotContainsString( 'font-family:system-sans-serif', $style );
	}

	/**
	 * Custom background color via style.color.background should trigger has-background.
	 */
	public function test_custom_background_emits_has_background() {
		$output = $this->render(
			[
				'style' => [ 'color' => [ 'background' => '#ff0000' ] ],
			]
		);
		$this->assertStringContainsString( 'has-background', $this->get_button_class( $output ) );
	}

	/**
	 * Custom gradient via style.color.gradient should trigger has-background.
	 */
	public function test_custom_gradient_emits_has_background() {
		$output = $this->render(
			[
				'style' => [ 'color' => [ 'gradient' => 'linear-gradient(45deg,red,blue)' ] ],
			]
		);
		$this->assertStringContainsString( 'has-background', $this->get_button_class( $output ) );
	}

	/**
	 * Custom text color via style.color.text should trigger has-text-color
	 * (no slug class is expected for custom hex values).
	 */
	public function test_custom_text_color_emits_has_text_color() {
		$output = $this->render(
			[
				'style' => [ 'color' => [ 'text' => '#ff0000' ] ],
			]
		);
		$this->assertStringContainsString( 'has-text-color', $this->get_button_class( $output ) );
	}

	/**
	 * Class list should not have leading or trailing whitespace, or any double spaces.
	 */
	public function test_class_list_has_no_extra_whitespace() {
		$output = $this->render(
			[
				'backgroundColor' => 'primary',
				'fontSize'        => 'large',
			]
		);
		$class = $this->get_button_class( $output );

		$this->assertSame( trim( $class ), $class, 'Class list should have no leading or trailing whitespace.' );
		$this->assertStringNotContainsString( '  ', $class, 'Class list should not contain double spaces.' );
	}

	/**
	 * A `coupon` attribute should render a hidden coupon field.
	 */
	public function test_coupon_attribute_emits_hidden_field() {
		$output = $this->render( [ 'coupon' => 'SUMMER25' ] );
		$this->assertStringContainsString(
			'<input type="hidden" name="coupon" value="SUMMER25" />',
			$output
		);
	}

	/**
	 * With no coupon attribute, no coupon field should be rendered.
	 */
	public function test_no_coupon_attribute_emits_no_field() {
		$output = $this->render();
		$this->assertStringNotContainsString( 'name="coupon"', $output );
	}

	/**
	 * The coupon value must be escaped for an HTML attribute.
	 */
	public function test_coupon_value_is_escaped() {
		$output = $this->render( [ 'coupon' => 'A"B' ] );
		$this->assertStringContainsString( 'value="A&quot;B"', $output );
		$this->assertStringNotContainsString( 'value="A"B"', $output );
	}

	/**
	 * An empty coupon attribute should render no coupon field.
	 */
	public function test_empty_coupon_attribute_emits_no_field() {
		$output = $this->render( [ 'coupon' => '' ] );
		$this->assertStringNotContainsString( 'name="coupon"', $output );
	}

	/**
	 * A `price` attribute should render a hidden price field, so the custom
	 * price reaches the checkout request (NPPM-3880).
	 */
	public function test_price_attribute_emits_hidden_field() {
		$output = $this->render( [ 'price' => '50' ] );
		$this->assertStringContainsString( '<input type="hidden" name="price" value="50" />', $output );
	}

	/**
	 * With no price attribute, or an empty one, no price field should be rendered.
	 */
	public function test_no_price_attribute_emits_no_field() {
		$this->assertStringNotContainsString( 'name="price"', $this->render() );
		$this->assertStringNotContainsString( 'name="price"', $this->render( [ 'price' => '' ] ) );
	}

	/**
	 * The price value must be escaped for an HTML attribute.
	 */
	public function test_price_value_is_escaped() {
		$output = $this->render( [ 'price' => '5"><script>' ] );
		$this->assertStringContainsString( 'name="price" value="5&quot;&gt;&lt;script&gt;"', $output );
		$this->assertStringNotContainsString( '"><script>', $output );
	}

	/**
	 * A `quantity` attribute above 1 should render a hidden quantity field.
	 */
	public function test_quantity_attribute_emits_hidden_field() {
		$output = $this->render( [ 'quantity' => 5 ] );
		$this->assertStringContainsString( '<input type="hidden" name="quantity" value="5" />', $output );
	}

	/**
	 * A `quantity` attribute of 1, or no quantity attribute at all, should
	 * render no quantity field — the server already defaults to 1.
	 */
	public function test_quantity_below_two_emits_no_field() {
		$this->assertStringNotContainsString( 'name="quantity"', $this->render( [ 'quantity' => 1 ] ) );
		$this->assertStringNotContainsString( 'name="quantity"', $this->render() );
	}

	/**
	 * A gift button for a giftable product starts the gift checkout.
	 */
	public function test_gift_button_emits_gift_field_for_a_giftable_product() {
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 1 ];
		$this->assertStringContainsString( '<input type="hidden" name="newspack_gift" value="1" />', $this->render( [ 'gift' => true ] ) );
	}

	/**
	 * A button without the gift option never starts a gift checkout.
	 */
	public function test_regular_button_emits_no_gift_field() {
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 1 ];
		$this->assertStringNotContainsString( 'name="newspack_gift"', $this->render() );
		$this->assertStringNotContainsString( 'name="newspack_gift"', $this->render( [ 'gift' => false ] ) );
	}

	/**
	 * With gifts turned off, or not available on the site, a gift button falls
	 * back to a regular checkout instead of a gift checkout that would be refused.
	 */
	public function test_gift_button_falls_back_when_gifts_are_off_or_unavailable() {
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 1 ];

		\Newspack\Gift_Subscriptions::$stub_enabled = false;
		$gifts_off                                  = $this->render( [ 'gift' => true ] );
		$this->assertStringContainsString( '<button', $gifts_off );
		$this->assertStringNotContainsString( 'name="newspack_gift"', $gifts_off );

		\Newspack\Gift_Subscriptions::$stub_enabled   = true;
		\Newspack\Gift_Subscriptions::$stub_available = false;
		$this->assertStringNotContainsString( 'name="newspack_gift"', $this->render( [ 'gift' => true ] ) );
	}

	/**
	 * A gift button for a product that can't be given falls back to a regular checkout.
	 */
	public function test_gift_button_falls_back_for_a_product_that_cannot_be_gifted() {
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 2 ];
		$output = $this->render( [ 'gift' => true ] );
		$this->assertStringContainsString( '<button', $output );
		$this->assertStringNotContainsString( 'name="newspack_gift"', $output );
	}

	/**
	 * A product sold only as a gift sells only from a gift button: a regular button for
	 * it, or a gift button while gifts are off, renders nothing.
	 */
	public function test_gift_only_product_sells_only_from_a_gift_button() {
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids  = [ 1 ];
		\Newspack\Gift_Subscriptions::$stub_gift_only_product_ids = [ 1 ];
		$this->assertSame( '', $this->render() );
		$this->assertStringContainsString( 'name="newspack_gift"', $this->render( [ 'gift' => true ] ) );

		\Newspack\Gift_Subscriptions::$stub_enabled = false;
		$this->assertSame( '', $this->render( [ 'gift' => true ] ) );
	}

	/**
	 * A gift button that lets the reader pick the variation needs every variation to be
	 * giftable, or a pick that isn't would be a renewing subscription in the gift
	 * checkout. A button locked to a variation needs only that one.
	 */
	public function test_gift_button_checks_the_variations_of_a_variable_product() {
		$GLOBALS['newspack_blocks_test_products'] = [
			10 => new WC_Product( 10, 'variable-subscription', [ 11, 12 ] ),
			11 => new WC_Product( 11, 'subscription_variation', [], '5', 'Monthly', 10 ),
			12 => new WC_Product( 12, 'subscription_variation', [], '50', 'Yearly', 10 ),
		];
		$picker     = [
			'product'     => '10',
			'is_variable' => true,
			'gift'        => true,
		];
		$locked_to  = function ( $variation_id ) use ( $picker ) {
			return array_merge( $picker, [ 'variation' => (string) $variation_id ] );
		};

		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 12 ];
		$this->assertStringNotContainsString( 'name="newspack_gift"', $this->render( $picker ) );
		$this->assertStringContainsString( 'name="newspack_gift"', $this->render( $locked_to( 12 ) ) );
		$this->assertStringNotContainsString( 'name="newspack_gift"', $this->render( $locked_to( 11 ) ) );

		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 11, 12 ];
		$this->assertStringContainsString( 'name="newspack_gift"', $this->render( $picker ) );
	}

	/**
	 * The editor can still find a variable product with any giftable variation, so it
	 * can lock a gift button to that variation.
	 */
	public function test_giftable_rest_field_counts_a_variable_product_with_any_giftable_variation() {
		$GLOBALS['newspack_blocks_test_products'] = [
			10 => new WC_Product( 10, 'variable-subscription', [ 11, 12 ] ),
			11 => new WC_Product( 11, 'subscription_variation', [], '5', 'Monthly', 10 ),
			12 => new WC_Product( 12, 'subscription_variation', [], '50', 'Yearly', 10 ),
		];
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 12 ];
		$this->assertTrue( \Newspack_Blocks\Checkout_Button\is_giftable_product( 10 ) );
		$this->assertFalse( \Newspack_Blocks\Checkout_Button\is_giftable_product( 10, true ) );
	}

	/**
	 * The giftable field is only registered while readers can buy gifts.
	 */
	public function test_giftable_rest_field_is_not_registered_while_gifts_are_off() {
		unset( $GLOBALS['wp_rest_additional_fields']['product']['newspack_is_giftable'], $GLOBALS['wp_rest_additional_fields']['product_variation']['newspack_is_giftable'] );
		\Newspack\Gift_Subscriptions::$stub_enabled = false;
		\Newspack_Blocks\Checkout_Button\register_giftable_rest_field();
		$this->assertArrayNotHasKey( 'newspack_is_giftable', $GLOBALS['wp_rest_additional_fields']['product'] ?? [] );
	}

	/**
	 * The giftable field reaches products and variations, since the editor fetches the
	 * chosen variation separately from its parent.
	 */
	public function test_giftable_rest_field_registers_on_products_and_variations() {
		\Newspack_Blocks\Checkout_Button\register_giftable_rest_field();
		\Newspack\Gift_Subscriptions::$stub_giftable_product_ids = [ 61 ];

		foreach ( [ 'product', 'product_variation' ] as $object_type ) {
			$field = $GLOBALS['wp_rest_additional_fields'][ $object_type ]['newspack_is_giftable'] ?? [];
			$this->assertNotEmpty( $field, "newspack_is_giftable should be registered for the \"$object_type\" object type." );
			$this->assertSame( 'boolean', $field['schema']['type'] );
			$this->assertTrue( $field['schema']['readonly'] );
			$this->assertTrue( $field['get_callback']( [ 'id' => 61 ] ) );
			$this->assertFalse( $field['get_callback']( [ 'id' => 62 ] ) );
		}
	}

	/**
	 * The field must be registered under the 'product' object type.
	 *
	 * That string is what WooCommerce's products controller resolves to, since
	 * its schema title is the post type. If it ever stopped matching, the editor
	 * would silently never learn a product is a donation.
	 */
	public function test_donation_rest_field_registers_on_the_product_object_type() {
		$field = $this->register_donation_field();

		$this->assertNotEmpty( $field, 'newspack_is_donation should be registered for the "product" object type.' );
		$this->assertArrayHasKey( 'get_callback', $field );
		$this->assertSame( 'boolean', $field['schema']['type'] );
		$this->assertTrue( $field['schema']['readonly'] );
		$this->assertContains( 'view', $field['schema']['context'], 'The editor fetches without a context param, so it receives "view".' );
	}

	/**
	 * The seats field must reach both object types: per-seat meta lives on the
	 * variation for a tiered plan, and the editor fetches the chosen variation
	 * separately from its parent. Registered on only one of them, the editor would
	 * silently never learn that a tiered plan sells seats.
	 */
	public function test_seats_rest_field_registers_on_products_and_variations() {
		\Newspack_Blocks\Checkout_Button\register_seats_rest_field();

		\Newspack\Group_Subscription_Seats::$stub_per_seat_product_ids = [ 51 ];

		foreach ( [ 'product', 'product_variation' ] as $object_type ) {
			$field = $GLOBALS['wp_rest_additional_fields'][ $object_type ]['newspack_has_seats'] ?? [];
			$this->assertNotEmpty( $field, "newspack_has_seats should be registered for the \"$object_type\" object type." );
			$this->assertSame( 'boolean', $field['schema']['type'] );
			$this->assertTrue( $field['schema']['readonly'] );
			$this->assertContains( 'view', $field['schema']['context'], 'The editor fetches without a context param, so it receives "view".' );
			$this->assertTrue( $field['get_callback']( [ 'id' => 51 ] ) );
			$this->assertFalse( $field['get_callback']( [ 'id' => 52 ] ) );
		}
	}

	/**
	 * The field must delegate to Donations::is_donation_product() and cast to bool.
	 */
	public function test_donation_rest_field_delegates_to_donations() {
		$field = $this->register_donation_field();
		\Newspack\Donations::$stub_donation_product_ids = [ 42 ];

		$this->assertTrue( $field['get_callback']( [ 'id' => 42 ] ) );
		$this->assertFalse( $field['get_callback']( [ 'id' => 7 ] ) );
		$this->assertSame( [ 42, 7 ], \Newspack\Donations::$stub_calls );
	}

	/**
	 * Load rendered block output into a DOMDocument, leaving the libxml error
	 * buffer clean so parse errors do not leak into later tests.
	 *
	 * @param string $output Rendered HTML.
	 * @return DOMDocument The parsed document.
	 */
	private function load_dom( $output ) {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<!DOCTYPE html><html><body>' . $output . '</body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $dom;
	}

	/**
	 * Find the checkout-button container <div> within a parsed document.
	 *
	 * @param DOMDocument $dom Parsed document.
	 * @return DOMElement|null The container element, or null if absent.
	 */
	private function find_container( DOMDocument $dom ) {
		foreach ( $dom->getElementsByTagName( 'div' ) as $div ) {
			if ( false !== strpos( $div->getAttribute( 'class' ), 'wp-block-newspack-blocks-checkout-button' ) ) {
				return $div;
			}
		}
		return null;
	}

	/**
	 * Return the container <div> node from rendered output, or null.
	 *
	 * @param string $output Rendered HTML.
	 * @return DOMElement|null The container element.
	 */
	private function get_container( $output ) {
		return $this->find_container( $this->load_dom( $output ) );
	}

	/**
	 * The className is rendered inside the container's class attribute and must
	 * stay there: it cannot introduce a separate attribute on the container. A
	 * value crafted to close the attribute is escaped, so no style or
	 * event-handler attribute appears and the value remains part of the class.
	 */
	public function test_container_classname_cannot_inject_attributes() {
		$output    = $this->render( [ 'className' => 'x" style="position:fixed;inset:0" onmouseover="window.__x=1" data-x="' ] );
		$container = $this->get_container( $output );

		$this->assertNotNull( $container, 'Checkout-button container should render.' );
		$this->assertFalse( $container->hasAttribute( 'style' ), 'className must not introduce a style attribute.' );
		$this->assertFalse( $container->hasAttribute( 'onmouseover' ), 'className must not introduce an event handler.' );
		$this->assertFalse( $container->hasAttribute( 'data-x' ), 'className must not introduce arbitrary attributes.' );
		$this->assertStringContainsString(
			'style=',
			$container->getAttribute( 'class' ),
			'The className value should remain inside the class attribute.'
		);
	}

	/**
	 * The className must stay inside the class attribute even when it carries
	 * angle brackets: it cannot escape the container tag to add an element.
	 */
	public function test_container_classname_cannot_inject_elements() {
		$output = $this->render( [ 'className' => 'x"><img src=x onerror="window.__x=1">' ] );
		$dom    = $this->load_dom( $output );

		$this->assertSame( 0, $dom->getElementsByTagName( 'img' )->length, 'className must not inject an element.' );

		$container = $this->find_container( $dom );
		$this->assertNotNull( $container, 'Checkout-button container should render.' );
		$this->assertStringContainsString(
			'<img',
			$container->getAttribute( 'class' ),
			'The bracketed className value should remain inside the class attribute.'
		);
	}

	/**
	 * A product that opens the tier picker renders a button only when the picker
	 * has a tier to sell, even when the product itself has a price.
	 *
	 * @dataProvider picker_products
	 *
	 * @param string $type            Product type.
	 * @param bool   $is_variable     The block's is_variable attribute.
	 * @param bool   $has_purchasable Whether any tier can be bought.
	 */
	public function test_picker_renders_only_with_purchasable_tiers( $type, $is_variable, $has_purchasable ) {
		$GLOBALS['newspack_blocks_test_products'] = [
			11 => new WC_Product( 11, $type, [ 22 ], '10' ),
		];
		$tiers = [ 'month' => [ new WC_Product( 22, 'subscription', [], '' ) ] ];
		\Newspack\Subscriptions_Tiers::$stub_tiers             = $tiers;
		\Newspack\Subscriptions_Tiers::$stub_purchasable_tiers = $has_purchasable ? $tiers : [];

		$output = $this->render(
			[
				'product'     => '11',
				'is_variable' => $is_variable,
			]
		);

		if ( $has_purchasable ) {
			$this->assertStringContainsString( '<button', $output );
		} else {
			$this->assertSame( '', $output );
		}
	}

	/**
	 * Products that open the tier picker, with and without a tier to sell.
	 *
	 * @return array
	 */
	public function picker_products() {
		return [
			'variable subscription, nothing to sell' => [ 'variable-subscription', true, false ],
			'variable subscription, tier to sell'    => [ 'variable-subscription', true, true ],
			'grouped, nothing to sell'               => [ 'grouped', false, false ],
			'grouped, tier to sell'                  => [ 'grouped', false, true ],
		];
	}
}
