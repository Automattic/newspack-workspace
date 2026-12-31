<?php
/**
 * Class TestProductAdmin
 *
 * @package Newspack_Network
 */

use Newspack_Network\Woocommerce\Product_Admin;

/**
 * Which products can carry a Network ID.
 */
class TestProductAdmin extends WP_UnitTestCase {

	/**
	 * A stand-in product of the given type; the suite doesn't load WooCommerce.
	 *
	 * @param string $type Product type.
	 * @return object
	 */
	private function product_of_type( $type ) {
		return new class( $type ) {
			/**
			 * Constructor.
			 *
			 * @param string $type Product type.
			 */
			public function __construct( public $type ) {}

			/**
			 * Whether the product is of one of the given types.
			 *
			 * @param string|string[] $types Types to check.
			 * @return bool
			 */
			public function is_type( $types ) {
				return in_array( $this->type, (array) $types, true );
			}
		};
	}

	/**
	 * Subscription products and the one-time products the one-time purchase rule sells
	 * (simple and variable) can be linked across sites; other types can't be gated on.
	 */
	public function test_taggable_product_types() {
		foreach ( [ 'subscription', 'variable-subscription', 'simple', 'variable' ] as $type ) {
			$this->assertTrue( Product_Admin::is_taggable( $this->product_of_type( $type ) ), $type );
		}
		foreach ( [ 'grouped', 'external' ] as $type ) {
			$this->assertFalse( Product_Admin::is_taggable( $this->product_of_type( $type ) ), $type );
		}
		$this->assertFalse( Product_Admin::is_taggable( false ) );
	}

	/**
	 * A tagged product with one variation.
	 *
	 * @param string $network_id The product's Network ID.
	 * @return int[] Product ID and variation ID.
	 */
	private function product_with_variation( $network_id ) {
		$product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $product_id, Product_Admin::NETWORK_ID_META_KEY, $network_id );
		$variation_id = self::factory()->post->create(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
			]
		);
		return [ $product_id, $variation_id ];
	}

	/**
	 * Save a variation's Network ID as the product screen posts it.
	 *
	 * @param int    $product_id   Product ID.
	 * @param int    $variation_id Variation ID.
	 * @param string $network_id   Submitted Network ID.
	 * @return int[] Products announced to the network by this save.
	 */
	private function save_variation( $product_id, $variation_id, $network_id ) {
		$announced = [];
		$listener  = function ( $id ) use ( &$announced ) {
			$announced[] = $id;
		};
		add_action( 'newspack_network_save_product', $listener );
		$_POST['newspack_network_variation_id'] = [ 3 => $network_id ];
		do_action( 'woocommerce_save_product_variation', $variation_id, 3 );
		do_action( 'woocommerce_ajax_save_product_variations', $product_id );
		unset( $_POST['newspack_network_variation_id'] );
		remove_action( 'newspack_network_save_product', $listener );
		return $announced;
	}

	/**
	 * A variation's own Network ID never replaces its product's, which purchase limits
	 * and rules that name the product rely on.
	 */
	public function test_variation_has_its_own_id_and_its_products() {
		[ $product_id, $variation_id ] = $this->product_with_variation( 'pass' );
		$this->assertSame( '', Product_Admin::get_variation_network_id( $variation_id ) );

		$this->save_variation( $product_id, $variation_id, ' pass-week ' );

		$this->assertSame( 'pass-week', Product_Admin::get_variation_network_id( $variation_id ) );
		$this->assertSame( 'pass', Product_Admin::get_network_id( $variation_id ) );
		$this->assertSame( '', Product_Admin::get_variation_network_id( $product_id ), 'A product is not a variation.' );
	}

	/**
	 * The product is announced once its variations are saved, and only when an ID changed.
	 */
	public function test_changed_variation_announces_its_product() {
		[ $product_id, $variation_id ] = $this->product_with_variation( 'pass' );

		$this->assertSame( [ $product_id ], $this->save_variation( $product_id, $variation_id, 'pass-week' ) );
		$this->assertSame( [], $this->save_variation( $product_id, $variation_id, 'pass-week' ) );
		$this->assertSame( [ $product_id ], $this->save_variation( $product_id, $variation_id, '' ) );
		$this->assertSame( '', Product_Admin::get_variation_network_id( $variation_id ) );
	}

	/**
	 * The product's own ID would link the variation to every other one, so it is refused
	 * on save and ignored if the product takes the variation's ID later.
	 */
	public function test_variation_cannot_use_its_products_id() {
		[ $product_id, $variation_id ] = $this->product_with_variation( 'pass' );
		$this->save_variation( $product_id, $variation_id, 'pass-week' );

		$this->assertSame( [], $this->save_variation( $product_id, $variation_id, 'pass' ) );
		$this->assertSame( 'pass-week', Product_Admin::get_variation_network_id( $variation_id ) );

		update_post_meta( $product_id, Product_Admin::NETWORK_ID_META_KEY, 'pass-week' );
		$this->assertSame( '', Product_Admin::get_variation_network_id( $variation_id ) );
	}

	/**
	 * Two variations with one ID can't be told apart elsewhere, so the publisher is told.
	 */
	public function test_shared_variation_id_is_reported() {
		require_once dirname( __DIR__ ) . '/mocks/class-wc-admin-meta-boxes.php';
		WC_Admin_Meta_Boxes::$errors = [];
		[ $product_id, $variation_id ] = $this->product_with_variation( 'pass' );
		$second_id                     = self::factory()->post->create(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
			]
		);
		$this->save_variation( $product_id, $variation_id, 'pass-week' );
		$this->save_variation( $product_id, $second_id, 'pass-month' );
		$this->assertSame( [], WC_Admin_Meta_Boxes::$errors );

		$this->save_variation( $product_id, $second_id, 'pass-week' );
		$this->assertCount( 1, WC_Admin_Meta_Boxes::$errors );
		$this->assertStringContainsString( "#$variation_id and #$second_id", WC_Admin_Meta_Boxes::$errors[0] );
	}
}
