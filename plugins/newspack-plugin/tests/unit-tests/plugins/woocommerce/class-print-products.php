<?php
/**
 * Tests the print product marker and the Print_Products lookups.
 *
 * @package Newspack\Tests
 */

use Newspack\Print_Products;
use Newspack\WooCommerce_Products;

require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';

/**
 * A product counts as print only when a publisher marks it and it ships.
 *
 * @group WooCommerce_Subscriptions_Integration
 * @group print-products
 */
class Test_Print_Products extends WP_UnitTestCase {

	/**
	 * Start each test with an empty mock product store and a cold cache.
	 */
	public function set_up() {
		parent::set_up();
		global $products_database, $subscriptions_database;
		$products_database      = [];
		$subscriptions_database = [];
		Print_Products::reset_cache();
	}

	/**
	 * Drop the filter and the cache a test may have set.
	 */
	public function tear_down() {
		remove_all_filters( 'newspack_is_print_product' );
		Print_Products::reset_cache();
		parent::tear_down();
	}

	/**
	 * Register a mock subscription product.
	 *
	 * @param int   $id   Product ID.
	 * @param array $data Overrides for the mock product data.
	 * @return WC_Product
	 */
	private function make_product( int $id, array $data = [] ): WC_Product {
		return wc_create_mock_product(
			array_merge(
				[
					'id'      => $id,
					'name'    => 'Product ' . $id,
					'type'    => 'subscription',
					'status'  => 'publish',
					'virtual' => false,
				],
				$data
			)
		);
	}

	/**
	 * Mark a product as print the way the editor saves it.
	 *
	 * @param int $id Product ID.
	 */
	private function mark_print( int $id ): void {
		wc_get_product( $id )->update_meta_data( Print_Products::META_KEY, 'yes' );
	}

	/**
	 * A product nobody marked is not print, even though it ships.
	 */
	public function test_unmarked_product_is_not_print() {
		$product = $this->make_product( 301 );
		$this->assertFalse( Print_Products::is_print_product( $product ) );
	}

	/**
	 * A virtual product never ships, so a stale mark doesn't make it print.
	 */
	public function test_marked_virtual_product_is_not_print() {
		$product = $this->make_product( 302, [ 'virtual' => true ] );
		$this->mark_print( 302 );
		$this->assertFalse( Print_Products::is_print_product( $product ) );
	}

	/**
	 * A marked product that ships is print.
	 */
	public function test_marked_shipping_product_is_print() {
		$product = $this->make_product( 303 );
		$this->mark_print( 303 );
		$this->assertTrue( Print_Products::is_print_product( $product ) );
	}

	/**
	 * A site's own print logic can override the answer.
	 */
	public function test_filter_can_override() {
		$product = $this->make_product( 304 );
		add_filter( 'newspack_is_print_product', '__return_true' );
		$this->assertTrue( Print_Products::is_print_product( $product ) );
	}

	/**
	 * A variation reads its own mark, not its parent's.
	 */
	public function test_variation_uses_its_own_meta() {
		$this->make_product( 310, [ 'type' => 'variable-subscription' ] );
		$marked   = $this->make_product(
			311,
			[
				'type'      => 'subscription_variation',
				'parent_id' => 310,
			]
		);
		$unmarked = $this->make_product(
			312,
			[
				'type'      => 'subscription_variation',
				'parent_id' => 310,
			]
		);
		$this->mark_print( 311 );
		$this->assertTrue( Print_Products::is_print_product( $marked ) );
		$this->assertFalse( Print_Products::is_print_product( $unmarked ) );
		$this->assertSame( [ 311 ], Print_Products::get_print_product_ids() );
	}

	/**
	 * Build a subscription holding the given products.
	 *
	 * @param int   $id          Subscription ID.
	 * @param int[] $product_ids Line item product IDs.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $id, array $product_ids ) {
		return wcs_create_subscription(
			[
				'id'          => $id,
				'customer_id' => 1,
				'status'      => 'active',
				'items'       => array_map(
					fn( $product_id ) => new WC_Order_Item_Product(
						[
							'name'       => 'Item',
							'product_id' => $product_id,
							'quantity'   => 1,
						]
					),
					$product_ids
				),
			]
		);
	}

	/**
	 * One print line item makes the whole subscription print.
	 */
	public function test_print_subscription_when_any_item_is_print() {
		$this->make_product( 321 );
		$this->make_product( 322 );
		$this->mark_print( 322 );
		$this->assertFalse( Print_Products::is_print_subscription( $this->make_subscription( 401, [ 321 ] ) ) );
		$this->assertTrue( Print_Products::is_print_subscription( $this->make_subscription( 402, [ 321, 322 ] ) ) );
	}

	/**
	 * Readers keep subscriptions to products that were later trashed, so those still count.
	 */
	public function test_trashed_print_product_still_counts() {
		$this->make_product( 331, [ 'status' => 'trash' ] );
		$this->mark_print( 331 );
		$this->assertSame( [ 331 ], Print_Products::get_print_product_ids() );
		$this->assertTrue( Print_Products::is_print_subscription( $this->make_subscription( 403, [ 331 ] ) ) );
	}

	/**
	 * Given a set of print product IDs, a subscription is checked against that
	 * set rather than the live one, as an export run checks against the set it
	 * pinned at step 1. Without one, the live set is read.
	 */
	public function test_print_subscription_against_a_given_set() {
		$this->make_product( 351 );
		$this->make_product( 352 );
		$this->mark_print( 352 );
		$on_351 = $this->make_subscription( 404, [ 351 ] );
		$on_352 = $this->make_subscription( 405, [ 352 ] );

		$this->assertTrue( Print_Products::is_print_subscription( $on_351, [ 351 ] ) );
		$this->assertFalse( Print_Products::is_print_subscription( $on_352, [ 351 ] ) );
		$this->assertFalse( Print_Products::is_print_subscription( $on_352, [] ) );
		$this->assertTrue( Print_Products::is_print_subscription( $on_352 ) );
	}

	/**
	 * Only subscription products are evaluated; a marked simple product is ignored.
	 */
	public function test_only_subscription_types_are_evaluated() {
		$this->make_product( 341, [ 'type' => 'simple' ] );
		$this->mark_print( 341 );
		$this->make_product( 342, [ 'type' => 'variable-subscription' ] );
		$this->mark_print( 342 );
		$this->assertSame( [], Print_Products::get_print_product_ids() );
	}

	/**
	 * A variable donation product carries its donation flag on the parent, so its
	 * variations are left out too: never print, and never on the unmarked list.
	 */
	public function test_variations_of_a_donation_product_are_left_out() {
		$this->make_product( 360, [ 'type' => 'variable-subscription' ] );
		update_post_meta( 360, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		foreach ( [ 361, 362 ] as $variation_id ) {
			$this->make_product(
				$variation_id,
				[
					'type'      => 'subscription_variation',
					'parent_id' => 360,
				]
			);
		}
		$this->mark_print( 361 );

		$this->assertSame( [], Print_Products::get_print_product_ids() );
		$this->assertSame( 0, Print_Products::get_unmarked_shipping_products()['total'] );
	}

	/**
	 * The unmarked list stops at the limit but still counts every candidate.
	 */
	public function test_unmarked_shipping_products_lists_ten_and_counts_the_rest() {
		for ( $id = 501; $id <= 512; $id++ ) {
			$this->make_product( $id );
		}
		// A marked product, a virtual one and a trashed unmarked one stay off the list or count.
		$this->make_product( 520 );
		$this->mark_print( 520 );
		$this->make_product( 521, [ 'virtual' => true ] );
		// Its edit link would open a trashed post.
		$this->make_product( 522, [ 'status' => 'trash' ] );

		$result = Print_Products::get_unmarked_shipping_products();
		$this->assertCount( 10, $result['items'] );
		$this->assertSame( 12, $result['total'] );
		$this->assertSame( 501, $result['items'][0]['id'] );
		$this->assertSame( 'Product 501', $result['items'][0]['name'] );
		$this->assertStringContainsString( 'post=501', $result['items'][0]['editUrl'] );
	}

	/**
	 * A variation's edit link opens its parent, the only screen that edits it.
	 */
	public function test_unmarked_variation_links_to_its_parent() {
		$this->make_product( 530, [ 'type' => 'variable-subscription' ] );
		$this->make_product(
			531,
			[
				'type'      => 'subscription_variation',
				'parent_id' => 530,
			]
		);
		$result = Print_Products::get_unmarked_shipping_products();
		$this->assertSame( 1, $result['total'] );
		$this->assertStringContainsString( 'post=530', $result['items'][0]['editUrl'] );
	}

	/**
	 * The product types the print checkbox is offered and saved for.
	 *
	 * @return array[]
	 */
	public function offered_types_provider() {
		return [
			'simple'                 => [ 'simple' ],
			'subscription'           => [ 'subscription' ],
			'variation'              => [ 'variation' ],
			'subscription_variation' => [ 'subscription_variation' ],
		];
	}

	/**
	 * The option lists exactly the four shippable types, not the variable parents,
	 * and the editor hides it on every type it isn't saved for. A new product shows
	 * every option, so without the hide classes a tick on a variable parent would be
	 * dropped on save.
	 */
	public function test_option_is_offered_for_exactly_the_shippable_types() {
		$config = WooCommerce_Products::get_custom_option_config( Print_Products::OPTION );
		$this->assertSame( [ 'simple', 'variation', 'subscription', 'subscription_variation' ], $config['product_types'] );
		$classes = explode( ' ', $config['wrapper_class'] );
		foreach ( [ 'virtual', 'variable', 'variable-subscription', 'grouped', 'external' ] as $hidden_on ) {
			$this->assertContains( 'hide_if_' . $hidden_on, $classes );
		}
	}

	/**
	 * Product-level types get the checkbox in the product editor.
	 *
	 * @dataProvider offered_types_provider
	 * @param string $type Product type.
	 */
	public function test_checkbox_is_shown_and_saved_for_product_types( $type ) {
		if ( in_array( $type, [ 'variation', 'subscription_variation' ], true ) ) {
			$this->make_product( 700, [ 'type' => 'variable-subscription' ] );
			$product = $this->make_product(
				701,
				[
					'type'      => $type,
					'parent_id' => 700,
				]
			);
			// The variation editor echoes the checkbox, with WooCommerce's hide class.
			ob_start();
			WooCommerce_Products::show_custom_variation_options( 2, [], (object) [ 'ID' => 701 ] );
			$html = ob_get_clean();
			$this->assertStringContainsString( 'name="' . Print_Products::META_KEY . '[2]"', $html );
			$this->assertStringContainsString( 'hide_if_variation_virtual', $html );

			// phpcs:disable WordPress.Security.NonceVerification.Missing
			$_POST = [ Print_Products::META_KEY => [ 2 => 'on' ] ];
			WooCommerce_Products::save_custom_variation_options( $product, 2 );
			$_POST = [];
			// phpcs:enable
		} else {
			$product = $this->make_product( 701, [ 'type' => $type ] );
			// A published product isn't "new", so the type list decides.
			$GLOBALS['post'] = (object) [ 'ID' => 701 ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$options = WooCommerce_Products::show_custom_product_options( [] );
			unset( $GLOBALS['post'] );
			$this->assertArrayHasKey( Print_Products::OPTION, $options );

			// phpcs:disable WordPress.Security.NonceVerification.Missing
			$_POST = [
				'product-type'           => $type,
				Print_Products::META_KEY => 'on',
			];
			WooCommerce_Products::save_custom_product_options( 701 );
			$_POST = [];
			// phpcs:enable
		}
		$this->assertSame( 'yes', $product->get_meta( Print_Products::META_KEY ) );
	}

	/**
	 * Variable parents don't carry the mark, so they don't get the checkbox.
	 */
	public function test_checkbox_is_not_shown_for_variable_parents() {
		$this->make_product( 710, [ 'type' => 'variable-subscription' ] );
		$GLOBALS['post'] = (object) [ 'ID' => 710 ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$options = WooCommerce_Products::show_custom_product_options( [] );
		unset( $GLOBALS['post'] );
		$this->assertArrayNotHasKey( Print_Products::OPTION, $options );
	}

	/**
	 * The exports never count a donation product as print, so neither editor offers
	 * the checkbox on one: not on a flagged product, and not on a variation of one.
	 */
	public function test_checkbox_is_not_shown_for_donation_products() {
		$this->make_product( 720 );
		update_post_meta( 720, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		$GLOBALS['post'] = (object) [ 'ID' => 720 ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$options = WooCommerce_Products::show_custom_product_options( [] );
		unset( $GLOBALS['post'] );
		$this->assertArrayNotHasKey( Print_Products::OPTION, $options );

		$this->make_product( 730, [ 'type' => 'variable-subscription' ] );
		update_post_meta( 730, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		$this->make_product(
			731,
			[
				'type'      => 'subscription_variation',
				'parent_id' => 730,
			]
		);
		ob_start();
		WooCommerce_Products::show_custom_variation_options( 0, [], (object) [ 'ID' => 731 ] );
		$this->assertStringNotContainsString( Print_Products::META_KEY, ob_get_clean() );
	}
}
