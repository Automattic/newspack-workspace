<?php
/**
 * Answers which products, and which subscriptions, include print delivery.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Print products are the ones a publisher marks with the "Includes print delivery" checkbox.
 */
final class Print_Products {

	/**
	 * Key of the custom product option, in WooCommerce_Products::get_custom_options().
	 */
	const OPTION = 'newspack_includes_print';

	/**
	 * Meta key the checkbox is stored under, on the product or variation.
	 */
	const META_KEY = '_newspack_includes_print';

	/**
	 * Statuses to evaluate. Trash is in on purpose: readers keep subscriptions to products
	 * that were trashed later, and those subscriptions are still printed and mailed.
	 */
	const STATUSES = [ 'publish', 'private', 'draft', 'pending', 'trash' ];

	/**
	 * Evaluated products for this request, keyed by ID. Null until first needed.
	 *
	 * @var \WC_Product[]|null
	 */
	private static ?array $evaluated = null;

	/**
	 * Print product IDs for this request. Null until first needed.
	 *
	 * @var int[]|null
	 */
	private static ?array $print_ids = null;

	/**
	 * Whether a product includes print delivery.
	 *
	 * The mark defaults to "no". Shipping alone says nothing, since merch ships too, so
	 * a product is never guessed to be print. A virtual product never ships, so it is
	 * not print whatever the mark says (a product may be marked, then made virtual).
	 *
	 * @param \WC_Product $product The product or variation.
	 *
	 * @return bool
	 */
	public static function is_print_product( \WC_Product $product ): bool {
		$value = ! $product->is_virtual() && (bool) WooCommerce_Products::get_custom_option_value( $product, self::OPTION );

		/**
		 * Filters whether a product includes print delivery.
		 *
		 * Lets a site's own print logic replace the default, which is the product's mark.
		 *
		 * @param bool        $value   Whether the product is print.
		 * @param \WC_Product $product The product or variation.
		 */
		return (bool) apply_filters( 'newspack_is_print_product', $value, $product );
	}

	/**
	 * Get the products to evaluate, keyed by ID.
	 *
	 * Only subscription products and subscription variations are evaluated: the exports
	 * are about subscriptions, and a variable product's variations carry the mark, not
	 * the parent. Donation products are left out, and so are a variable donation
	 * product's variations, which take the donation flag from their parent.
	 *
	 * @return \WC_Product[]
	 */
	private static function get_evaluated_products(): array {
		if ( null !== self::$evaluated ) {
			return self::$evaluated;
		}
		self::$evaluated = [];
		if ( ! function_exists( 'wc_get_products' ) ) {
			return self::$evaluated;
		}
		$products = array_merge(
			\wc_get_products(
				[
					'type'   => 'subscription',
					'status' => self::STATUSES,
					'limit'  => -1,
				]
			),
			// WooCommerce can't filter by the `subscription_variation` type, so take every variation and keep those.
			array_filter(
				\wc_get_products(
					[
						'type'   => 'variation',
						'status' => self::STATUSES,
						'limit'  => -1,
					]
				),
				fn( $product ) => 'subscription_variation' === $product->get_type()
			)
		);
		$excluded = array_flip( Subscribers_Index::donation_product_ids() );
		foreach ( $products as $product ) {
			if ( ! isset( $excluded[ $product->get_id() ] ) && ! isset( $excluded[ $product->get_parent_id() ] ) ) {
				self::$evaluated[ $product->get_id() ] = $product;
			}
		}
		return self::$evaluated;
	}

	/**
	 * Get the IDs of all print products and variations. Memoized per request.
	 *
	 * @return int[]
	 */
	public static function get_print_product_ids(): array {
		if ( null === self::$print_ids ) {
			self::$print_ids = array_values(
				array_map(
					'intval',
					array_keys( array_filter( self::get_evaluated_products(), [ __CLASS__, 'is_print_product' ] ) )
				)
			);
		}
		return self::$print_ids;
	}

	/**
	 * Whether any line item of a subscription is a print product.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param int[]|null       $print_ids    The print product IDs to check against, such as the set an
	 *                                       export run pinned. Null reads the live set.
	 *
	 * @return bool
	 */
	public static function is_print_subscription( \WC_Subscription $subscription, ?array $print_ids = null ): bool {
		$print_ids = array_flip( $print_ids ?? self::get_print_product_ids() );
		if ( empty( $print_ids ) ) {
			return false;
		}
		foreach ( $subscription->get_items() as $item ) {
			if ( isset( $print_ids[ (int) \wcs_get_canonical_product_id( $item ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * List shipping products that nobody marked as print, to nudge publishers to review them.
	 *
	 * @param int $limit How many to return in `items`. `total` counts all of them.
	 *
	 * @return array{items: array<int, array{id: int, name: string, editUrl: string}>, total: int}
	 */
	public static function get_unmarked_shipping_products( int $limit = 10 ): array {
		$print_ids = array_flip( self::get_print_product_ids() );
		$items     = [];
		$total     = 0;
		foreach ( self::get_evaluated_products() as $id => $product ) {
			// A trashed product still counts as print, for the readers who hold it,
			// but there is nothing to review: its edit link opens a trashed post.
			if ( $product->is_virtual() || isset( $print_ids[ $id ] ) || 'trash' === $product->get_status() ) {
				continue;
			}
			$total++;
			if ( count( $items ) < $limit ) {
				// A variation is edited on its parent's screen.
				$edit_id = $product->get_parent_id() ? $product->get_parent_id() : $id;
				$items[] = [
					'id'      => (int) $id,
					'name'    => $product->get_name(),
					'editUrl' => admin_url( 'post.php?post=' . (int) $edit_id . '&action=edit' ),
				];
			}
		}
		return [
			'items' => $items,
			'total' => $total,
		];
	}

	/**
	 * Forget the memoized lookups. Runs whenever a product or variation is created or saved.
	 */
	public static function reset_cache(): void {
		self::$evaluated = null;
		self::$print_ids = null;
	}
}
