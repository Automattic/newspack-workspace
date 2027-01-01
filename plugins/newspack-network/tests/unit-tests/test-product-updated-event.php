<?php
/**
 * Class TestProductUpdatedEvent
 *
 * @package Newspack_Network
 */

use Newspack_Network\Incoming_Events\Product_Updated;
use Newspack_Network\Woocommerce\Events;
use Newspack_Network\Woocommerce\Product_Admin;

/**
 * What a site stores about another site's products.
 */
class TestProductUpdatedEvent extends WP_UnitTestCase {

	const SITE = 'https://other.example.test';

	/**
	 * Clean up.
	 */
	public function tear_down() {
		delete_option( Product_Updated::OPTION_NAME );
		parent::tear_down();
	}

	/**
	 * Receive a product event as it arrives: decoded from JSON.
	 *
	 * @param array $data Event data on top of a product with variations 31 and 32.
	 * @return array The stored products of the site.
	 */
	private function receive( $data ) {
		$data += [
			'id'            => 30,
			'name'          => 'Pass',
			'slug'          => 'pass',
			'network_id'    => 'pass',
			'variation_ids' => [ 31, 32 ],
		];
		( new Product_Updated( self::SITE, json_decode( wp_json_encode( $data ) ), time() ) )->update_option();
		return get_option( Product_Updated::OPTION_NAME )[ self::SITE ];
	}

	/**
	 * A variation keeps its product's Network ID next to its own, and loses its own when
	 * the other site clears it.
	 */
	public function test_variation_ids_are_stored_beside_the_products() {
		$products = $this->receive( [ 'variation_network_ids' => [ 31 => 'pass-week' ] ] );
		$this->assertSame( [ 'pass', 'pass' ], [ $products[31]['network_id'], $products[32]['network_id'] ] );
		$this->assertSame( 30, $products[31]['parent_id'] );
		$this->assertSame( 'pass-week', $products[31]['variation_network_id'] );
		$this->assertSame( '', $products[32]['variation_network_id'] );

		$products = $this->receive( [ 'variation_network_ids' => [] ] );
		$this->assertSame( '', $products[31]['variation_network_id'] );
	}

	/**
	 * A deleted variation stays for the readers who bought it, and follows its product to
	 * another Network ID.
	 */
	public function test_deleted_variation_follows_its_products_link() {
		$this->receive( [ 'variation_network_ids' => [ 31 => 'pass-week' ] ] );
		$products = $this->receive(
			[
				'variation_ids' => [ 32 ],
				'network_id'    => 'archive',
			]
		);

		$this->assertSame( [ 32 ], $products[30]['variation_ids'] );
		$this->assertSame( [ 'archive', 'pass-week' ], [ $products[31]['network_id'], $products[31]['variation_network_id'] ] );
	}

	/**
	 * What a site sends for a one-time or subscription product gives every variation an
	 * entry on the receiving site, with the ID of those that have one.
	 *
	 * @dataProvider data_variable_types
	 *
	 * @param string $type Product type.
	 */
	public function test_variation_ids_are_sent_with_the_product( $type ) {
		$product_id    = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$variation_ids = self::factory()->post->create_many(
			2,
			[
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
			]
		);
		update_post_meta( $product_id, Product_Admin::NETWORK_ID_META_KEY, 'pass' );
		// An ID like any other, though PHP treats it as empty.
		update_post_meta( $variation_ids[0], Product_Admin::NETWORK_ID_META_KEY, '0' );
		$products = $this->receive( Events::get_product_data( $this->product( $product_id, $type, $variation_ids ) ) );

		$this->assertSame( $variation_ids, $products[ $product_id ]['variation_ids'] );
		$this->assertSame( [ 'pass', '0' ], [ $products[ $variation_ids[0] ]['network_id'], $products[ $variation_ids[0] ]['variation_network_id'] ] );
		$this->assertSame( '', $products[ $variation_ids[1] ]['variation_network_id'] );
	}

	/**
	 * A product without variations says so, which tells it from one whose site doesn't
	 * report them.
	 */
	public function test_product_without_variations_is_stored_as_such() {
		$product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$products   = $this->receive( Events::get_product_data( $this->product( $product_id, 'simple', [] ) ) );
		$this->assertSame( [], $products[ $product_id ]['variation_ids'] );
	}

	/**
	 * Stand-in for a WooCommerce product.
	 *
	 * @param int    $product_id    Product ID.
	 * @param string $type          Product type.
	 * @param int[]  $variation_ids Its variations.
	 * @return object
	 */
	private function product( $product_id, $type, $variation_ids ) {
		return new class( $product_id, $type, $variation_ids ) {
			// phpcs:disable Squiz.Commenting
			public function __construct( private $id, private $type, private $children ) {}
			public function get_id() {
				return $this->id;
			}
			public function get_name() {
				return 'Pass';
			}
			public function get_slug() {
				return 'pass';
			}
			public function get_children() {
				return $this->children;
			}
			public function is_type( $types ) {
				return in_array( $this->type, (array) $types, true );
			}
			// phpcs:enable
		};
	}

	/**
	 * Product types with variations.
	 *
	 * @return array[]
	 */
	public function data_variable_types() {
		return [ [ 'variable' ], [ 'variable-subscription' ] ];
	}
}
