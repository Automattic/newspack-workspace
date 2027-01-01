<?php
/**
 * Newspack Network Admin customizations for WooCommerce products.
 *
 * @package Newspack
 */

namespace Newspack_Network\Woocommerce;

/**
 * Handles admin tweaks for WooCommerce products.
 *
 * Adds a metabox to the product edit screen to allow the user to add a network id metadata.
 */
class Product_Admin {

	/**
	 * The network id meta key.
	 *
	 * @var string
	 */
	const NETWORK_ID_META_KEY = '_newspack_network_product_id';

	/**
	 * Product types that can carry a Network ID: subscription products, and the
	 * simple and variable products the one-time purchase rule sells.
	 */
	const TAGGABLE_PRODUCT_TYPES = [ 'subscription', 'variable-subscription', 'simple', 'variable' ];

	/**
	 * Products whose variations' Network IDs changed in this request, to announce to the
	 * network once WooCommerce has saved them all. Keyed by product ID.
	 *
	 * @var array<int, true>
	 */
	private static $changed_variation_parents = [];

	/**
	 * Get the Network ID for a product. A variation answers with its product's, whether
	 * or not it has one of its own (see get_variation_network_id()).
	 *
	 * @param int $product_id The product ID.
	 * @return string The Network ID, or empty string if not set.
	 */
	public static function get_network_id( $product_id ) {
		if ( 'product_variation' === get_post_type( $product_id ) ) {
			$product_id = wp_get_post_parent_id( $product_id );
		}
		return $product_id ? (string) get_post_meta( $product_id, self::NETWORK_ID_META_KEY, true ) : '';
	}

	/**
	 * Get a variation's own Network ID, which links it to the matching variation on other sites.
	 *
	 * It counts only within a linked product, and never when it equals the product's own ID:
	 * that would link the variation to every variation of the product.
	 *
	 * @param int $variation_id The variation ID.
	 * @return string The Network ID, or empty string if it has none or isn't a variation.
	 */
	public static function get_variation_network_id( $variation_id ) {
		if ( 'product_variation' !== get_post_type( $variation_id ) ) {
			return '';
		}
		$product_network_id = self::get_network_id( $variation_id );
		$network_id         = (string) get_post_meta( $variation_id, self::NETWORK_ID_META_KEY, true );
		return '' === $product_network_id || $network_id === $product_network_id ? '' : $network_id;
	}

	/**
	 * Whether a product can carry a Network ID.
	 *
	 * @param \WC_Product|false|null $product Product.
	 * @return bool
	 */
	public static function is_taggable( $product ) {
		return $product && $product->is_type( self::TAGGABLE_PRODUCT_TYPES );
	}

	/**
	 * Initializer.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', [ __CLASS__, 'add_meta_box' ] );
		add_action( 'save_post_product', [ __CLASS__, 'save_meta_box' ] );
		add_action( 'woocommerce_product_after_variable_attributes', [ __CLASS__, 'render_variation_field' ], 10, 3 );
		add_action( 'woocommerce_save_product_variation', [ __CLASS__, 'save_variation_field' ], 10, 2 );
		// WooCommerce saves variations over AJAX, also when the publisher updates the whole product.
		add_action( 'woocommerce_ajax_save_product_variations', [ __CLASS__, 'announce_changed_variations' ] );
	}

	/**
	 * Adds a meta box to the product edit screen.
	 */
	public static function add_meta_box() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		global $post;
		$product = wc_get_product( $post );
		if ( ! self::is_taggable( $product ) ) {
			return;
		}
		add_meta_box(
			'newspack-network-product-meta-box',
			__( 'Newspack Network', 'newspack-network' ),
			[ __CLASS__, 'render_meta_box' ],
			'product',
			'side'
		);
	}

	/**
	 * Renders the meta box.
	 *
	 * @param \WP_Post $post The post object.
	 */
	public static function render_meta_box( $post ) {
		$network_id = get_post_meta( $post->ID, self::NETWORK_ID_META_KEY, true );
		wp_nonce_field( 'newspack_network_save_product', 'newspack_network_save_product_nonce' );
		?>
		<label for="newspack-network-product-id"><?php esc_html_e( 'Network ID', 'newspack-network' ); ?></label>
		<input type="text" id="newspack-network-product-id" name="newspack_network_product_id" value="<?php echo esc_attr( $network_id ); ?>" style="width:100%;" />
		<p class="description"><?php esc_html_e( 'If set, this product will be linked to products with the same Network ID on other sites in the network. Users with an active subscription to, or a paid one-time purchase of, any linked product will be granted access across all sites.', 'newspack-network' ); ?></p>
		<?php
	}

	/**
	 * Saves the meta box.
	 *
	 * @param int $post_id The post ID.
	 */
	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['newspack_network_save_product_nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( $_POST['newspack_network_save_product_nonce'] ), 'newspack_network_save_product' )
		) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$product = wc_get_product( $post_id );
		if ( ! self::is_taggable( $product ) ) {
			return;
		}

		$network_id = sanitize_text_field( wp_unslash( $_POST['newspack_network_product_id'] ?? '' ) );

		update_post_meta( $post_id, self::NETWORK_ID_META_KEY, $network_id );

		// Variations are saved first, so one can already have the ID the product is given here.
		if ( '' !== $network_id && $product->is_type( [ 'variable', 'variable-subscription' ] ) ) {
			foreach ( $product->get_children() as $variation_id ) {
				if ( (string) get_post_meta( $variation_id, self::NETWORK_ID_META_KEY, true ) === $network_id ) {
					self::add_same_id_error( $variation_id );
				}
			}
		}

		/**
		 * Triggers an action when a product's network id is saved.
		 *
		 * @param int $post_id The product post ID.
		 */
		do_action( 'newspack_network_save_product', $post_id );
	}

	/**
	 * Renders a variation's Network ID field.
	 *
	 * @param int      $loop           Position of the variation in the form.
	 * @param array    $variation_data Variation data.
	 * @param \WP_Post $variation      The variation.
	 */
	public static function render_variation_field( $loop, $variation_data, $variation ) {
		woocommerce_wp_text_input(
			[
				'id'            => 'newspack_network_variation_id_' . $loop,
				'name'          => 'newspack_network_variation_id[' . $loop . ']',
				'value'         => (string) get_post_meta( $variation->ID, self::NETWORK_ID_META_KEY, true ),
				'label'         => __( 'Network ID', 'newspack-network' ),
				'description'   => __( 'Links this variation to the matching variation on other sites in the network. Enter the same ID on each site. It must differ from the Network ID of the product, which must also be set.', 'newspack-network' ),
				'wrapper_class' => 'form-row form-row-full',
			]
		);
	}

	/**
	 * Saves a variation's Network ID.
	 *
	 * WooCommerce checks its nonce and the edit_products capability before it fires this hook.
	 *
	 * @param int $variation_id The variation ID.
	 * @param int $loop         Position of the variation in the form.
	 */
	public static function save_variation_field( $variation_id, $loop ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['newspack_network_variation_id'][ $loop ] ) ) {
			return;
		}
		$network_id = sanitize_text_field( wp_unslash( $_POST['newspack_network_variation_id'][ $loop ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( (string) get_post_meta( $variation_id, self::NETWORK_ID_META_KEY, true ) === $network_id ) {
			return;
		}
		if ( '' !== $network_id && self::get_network_id( $variation_id ) === $network_id ) {
			self::add_same_id_error( $variation_id );
			return;
		}
		if ( '' === $network_id ) {
			delete_post_meta( $variation_id, self::NETWORK_ID_META_KEY );
		} else {
			update_post_meta( $variation_id, self::NETWORK_ID_META_KEY, $network_id );
		}
		self::$changed_variation_parents[ wp_get_post_parent_id( $variation_id ) ] = true;
	}

	/**
	 * Tells the publisher that a variation can't share its product's Network ID.
	 *
	 * @param int $variation_id The variation ID.
	 */
	private static function add_same_id_error( $variation_id ) {
		self::add_error(
			sprintf(
				/* translators: %d: variation ID */
				__( 'The Network ID entered for variation #%d is not used. It must differ from the Network ID of the product.', 'newspack-network' ),
				$variation_id
			)
		);
	}

	/**
	 * Tells the publisher which of a product's variations share a Network ID.
	 *
	 * Not refused, because the IDs of two variations can be swapped in one save.
	 *
	 * @param int $product_id The product ID.
	 */
	private static function report_shared_variation_ids( $product_id ) {
		$variations = [];
		foreach ( get_children(
			[
				'post_parent' => $product_id,
				'post_type'   => 'product_variation',
				'fields'      => 'ids',
			] 
		) as $variation_id ) {
			$variations[ self::get_variation_network_id( $variation_id ) ][] = '#' . $variation_id;
		}
		unset( $variations[''] );
		foreach ( $variations as $network_id => $variation_names ) {
			if ( count( $variation_names ) > 1 ) {
				self::add_error(
					sprintf(
						/* translators: 1: list of variation IDs, 2: Network ID */
						__( 'Variations %1$s have the same Network ID, "%2$s". On other sites, a content gate rule for one of them admits buyers of any of them.', 'newspack-network' ),
						wp_sprintf( '%l', $variation_names ),
						$network_id
					)
				);
			}
		}
	}

	/**
	 * Shows an error on the product screen.
	 *
	 * @param string $message The message.
	 */
	private static function add_error( $message ) {
		if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			\WC_Admin_Meta_Boxes::add_error( $message );
		}
	}

	/**
	 * Announces a product to the network if the Network ID of any of its variations changed.
	 *
	 * @param int $product_id The product ID.
	 */
	public static function announce_changed_variations( $product_id ) {
		if ( ! isset( self::$changed_variation_parents[ $product_id ] ) ) {
			return;
		}
		unset( self::$changed_variation_parents[ $product_id ] );
		self::report_shared_variation_ids( $product_id );
		/** This action is documented in includes/woocommerce/class-product-admin.php */
		do_action( 'newspack_network_save_product', $product_id );
	}
}
