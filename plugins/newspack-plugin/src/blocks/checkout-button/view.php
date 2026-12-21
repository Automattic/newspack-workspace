<?php
/**
 * Checkout Button Block Front-End Functions
 *
 * @package Newspack_Blocks
 */

namespace Newspack_Blocks\Checkout_Button;

use Newspack_Blocks;
use Newspack_Blocks\Modal_Checkout;
use Newspack_Blocks\Modal_Checkout\Checkout_Data;

/**
 * Register the block.
 */
function register_block() {
	register_block_type_from_metadata(
		__DIR__ . '/block.json',
		[
			'render_callback' => __NAMESPACE__ . '\\render_callback',
		]
	);
}
add_action( 'init', __NAMESPACE__ . '\\register_block' );

/**
 * Expose whether a product is a donation to the products REST response.
 *
 * The block editor needs this to tell the publisher that an attached coupon
 * will not be applied: Newspack disables coupons for any cart containing a
 * donation (see Newspack\Donations::disable_coupons()). It cannot be derived
 * from the product meta alone, because the legacy donation product and its
 * children are matched by ID rather than by the donation flag, so the answer
 * is delegated to Donations::is_donation_product().
 */
function register_donation_rest_field() {
	if ( ! class_exists( '\Newspack\Donations' ) || ! method_exists( '\Newspack\Donations', 'is_donation_product' ) ) {
		return;
	}
	register_rest_field(
		'product',
		'newspack_is_donation',
		[
			'get_callback' => function ( $product ) {
				return (bool) \Newspack\Donations::is_donation_product( $product['id'] );
			},
			'schema'       => [
				'description' => __( 'Whether the product is treated as a donation by Newspack.', 'newspack-plugin' ),
				'type'        => 'boolean',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
		]
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\\register_donation_rest_field' );

/**
 * Expose whether a product is sold per seat on the products REST response.
 *
 * The block editor needs this to decide whether to offer a default seat count:
 * a quantity on any other product is discarded at checkout, so a control for one
 * would invite the publisher to set a number that never takes effect.
 */
function register_seats_rest_field() {
	if ( ! class_exists( '\Newspack\Group_Subscription_Seats' ) || ! method_exists( '\Newspack\Group_Subscription_Seats', 'get_field_args' ) ) {
		return;
	}
	// Both object types: per-seat meta lives on the variation for a tiered plan, and
	// the editor fetches the chosen variation separately from its parent.
	register_rest_field(
		[ 'product', 'product_variation' ],
		'newspack_has_seats',
		[
			'get_callback' => function ( $product ) {
				return ! empty( \Newspack\Group_Subscription_Seats::get_field_args( $product['id'] ) );
			},
			'schema'       => [
				'description' => __( 'Whether the product is sold per seat, so a seat count can be chosen for it.', 'newspack-plugin' ),
				'type'        => 'boolean',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
		]
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\\register_seats_rest_field' );

/**
 * Whether the Newspack plugin supports gift subscriptions, whether or not this
 * site can offer them or has them switched on.
 *
 * @return bool
 */
function has_gift_subscriptions(): bool {
	return class_exists( '\Newspack\Gift_Subscriptions' )
		&& method_exists( '\Newspack\Gift_Subscriptions', 'is_available' )
		&& method_exists( '\Newspack\Gift_Subscriptions', 'is_enabled' )
		&& method_exists( '\Newspack\Gift_Subscriptions', 'is_giftable_product' );
}

/**
 * Whether readers can buy new gift subscriptions right now.
 *
 * @return bool
 */
function are_gifts_enabled(): bool {
	return has_gift_subscriptions() && \Newspack\Gift_Subscriptions::is_enabled();
}

/**
 * The variations of a variable product a reader can pick at checkout: those with
 * a price, or a name-your-price amount.
 *
 * @param \WC_Product $product Variable product.
 * @return int[]
 */
function get_priced_variation_ids( $product ): array {
	$ids = [];
	foreach ( $product->get_children() as $variation_id ) {
		$variation = \wc_get_product( $variation_id );
		if ( ! $variation ) {
			continue;
		}
		$is_nyp = class_exists( '\WC_Name_Your_Price_Helpers' ) && \WC_Name_Your_Price_Helpers::is_nyp( $variation );
		if ( '' !== (string) $variation->get_price() || $is_nyp ) {
			$ids[] = (int) $variation_id;
		}
	}
	return $ids;
}

/**
 * Whether a product can be bought as a gift. For a variable product, either any
 * variation can be, so it can be picked for a gift button and locked to one, or,
 * with $every_variation, all the variations a reader can pick at checkout can be.
 *
 * @param int|string $product_id      Product or variation ID.
 * @param bool       $every_variation Whether every priced variation must be giftable.
 * @return bool
 */
function is_giftable_product( $product_id, bool $every_variation = false ): bool {
	if ( ! has_gift_subscriptions() || ! $product_id ) {
		return false;
	}
	$product = function_exists( 'wc_get_product' ) ? \wc_get_product( $product_id ) : null;
	if ( $product && $product->is_type( [ 'variable', 'variable-subscription' ] ) ) {
		if ( ! $every_variation ) {
			foreach ( $product->get_children() as $variation_id ) {
				if ( \Newspack\Gift_Subscriptions::is_giftable_product( (int) $variation_id ) ) {
					return true;
				}
			}
			return false;
		}
		$variation_ids = get_priced_variation_ids( $product );
		$giftable_ids  = array_filter( $variation_ids, [ '\Newspack\Gift_Subscriptions', 'is_giftable_product' ] );
		return $variation_ids && count( $giftable_ids ) === count( $variation_ids );
	}
	return \Newspack\Gift_Subscriptions::is_giftable_product( (int) $product_id );
}

/**
 * Name of the checkout request field that starts a gift checkout.
 *
 * @return string
 */
function get_gift_field_name(): string {
	return \Newspack\Gift_Subscriptions::CART_ITEM_KEY;
}

/**
 * Whether the button opens a gift checkout. Falls back to a regular checkout when
 * gifts are off or the product can't be given. A button that lets the reader pick
 * the variation needs every variation to be giftable, since a pick that isn't
 * would otherwise be a renewing subscription in the gift checkout.
 *
 * @param array      $attributes Block attributes.
 * @param int|string $product_id Product or variation the button adds to the cart.
 * @return bool
 */
function is_gift_checkout( array $attributes, $product_id ): bool {
	return ! empty( $attributes['gift'] ) && are_gifts_enabled() && is_giftable_product( $product_id, true );
}

/**
 * Expose whether a product can be bought as a gift on the products REST response,
 * so the block editor can offer only those products for a gift button.
 */
function register_giftable_rest_field(): void {
	if ( ! are_gifts_enabled() ) {
		return;
	}
	register_rest_field(
		[ 'product', 'product_variation' ],
		'newspack_is_giftable',
		[
			'get_callback' => function ( $product ) {
				return is_giftable_product( $product['id'] );
			},
			'schema'       => [
				'description' => __( 'Whether the product can be bought as a gift subscription.', 'newspack-plugin' ),
				'type'        => 'boolean',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
		]
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\\register_giftable_rest_field' );

/**
 * Expose whether a product is sold only as a gift on the products REST response, so
 * the block editor can leave it out of a button that isn't a gift button.
 */
function register_gift_only_rest_field(): void {
	if ( ! has_gift_subscriptions() || ! method_exists( '\Newspack\Gift_Subscriptions', 'is_gift_only' ) ) {
		return;
	}
	register_rest_field(
		[ 'product', 'product_variation' ],
		'newspack_is_gift_only',
		[
			'get_callback' => function ( $product ) {
				return \Newspack\Gift_Subscriptions::is_gift_only( (int) $product['id'] );
			},
			'schema'       => [
				'description' => __( 'Whether the product is sold only as a gift subscription.', 'newspack-plugin' ),
				'type'        => 'boolean',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
		]
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\\register_gift_only_rest_field' );

/**
 * Expose what a gift of a product sells for and how long it lasts, such as "3 months for
 * $45.00", on the products REST response, so the block editor shows what a gift button
 * sells. Null when the product sets no gift price or length of its own.
 */
function register_gift_summary_rest_field(): void {
	if ( ! has_gift_subscriptions() || ! method_exists( '\Newspack\Gift_Subscriptions', 'get_gift_summary' ) ) {
		return;
	}
	register_rest_field(
		[ 'product', 'product_variation' ],
		'newspack_gift_summary',
		[
			'get_callback' => function ( $product ) {
				$product = \wc_get_product( (int) $product['id'] );
				return $product ? \Newspack\Gift_Subscriptions::get_gift_summary( $product ) : null;
			},
			'schema'       => [
				'description' => __( 'What a gift of the product sells for and how long it lasts, when the product sets its own gift terms.', 'newspack-plugin' ),
				'type'        => [ 'string', 'null' ],
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
		]
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\\register_gift_summary_rest_field' );

/**
 * Whether a product is sold only as a gift, so a button that isn't a gift button can't
 * sell it.
 *
 * @param int|string $product_id Product or variation ID.
 */
function is_gift_only_product( $product_id ): bool {
	return has_gift_subscriptions()
		&& method_exists( '\Newspack\Gift_Subscriptions', 'is_gift_only' )
		&& \Newspack\Gift_Subscriptions::is_gift_only( (int) $product_id );
}

/**
 * Render the block.
 *
 * @param array $attributes Block attributes.
 *
 * @return string
 */
function render_callback( $attributes ) {
	$product_id   = $attributes['product'] ?? '';
	$variation_id = $attributes['variation'] ?? '';
	$text         = $attributes['text'] ?? '';

	if ( ( ! $product_id && ! $variation_id ) || ! $text ) {
		return '';
	}
	$product_id = $attributes['product'];
	if ( $attributes['is_variable'] && ! empty( $attributes['variation'] ) ) {
		$product_id = $attributes['variation'];
	}
	$is_gift = is_gift_checkout( $attributes, $product_id );
	if ( ! $is_gift && is_gift_only_product( $product_id ) ) {
		return '';
	}
	// Register the parent for variable buttons so the picker is rendered.
	// The form still carries any locked variation for direct clicks.
	$modal_product_id = ! empty( $attributes['is_variable'] ) && ! empty( $attributes['product'] )
		? $attributes['product']
		: $product_id;
	\Newspack_Blocks\Modal_Checkout::enqueue_modal( $modal_product_id, $is_gift );
	\Newspack_Blocks::enqueue_view_assets( 'checkout-button', 'defer' );

	$background_color           = $attributes['backgroundColor'] ?? '';
	$text_color                 = $attributes['textColor'] ?? '';
	$gradient                   = $attributes['gradient'] ?? '';
	$font_size                  = $attributes['fontSize'] ?? '';
	$font_family                = $attributes['fontFamily'] ?? '';
	$style                      = $attributes['style'] ?? [];
	$text_align                 = $attributes['textAlign'] ?? '';
	$width                      = $attributes['width'] ?? '';
	$after_success_behavior     = $attributes['afterSuccessBehavior'] ?? '';
	$after_success_button_label = $attributes['afterSuccessButtonLabel'] ?? '';
	$after_success_url          = $attributes['afterSuccessURL'] ?? '';
	$coupon                     = $attributes['coupon'] ?? '';
	$quantity                   = absint( $attributes['quantity'] ?? 0 );
	$is_variable                = $attributes['is_variable'];

	if ( $is_variable && $variation_id ) {
		$product_id = $variation_id;
	}

	// Generate the button.
	// Fall back to the legacy link-color storage path if textColor isn't set.
	if ( ! $text_color && isset( $style['elements']['link']['color']['text'] ) ) {
		$color = explode( '|', $style['elements']['link']['color']['text'] );
		if ( isset( $color[2] ) ) {
			$text_color = $color[2];
		}
	}
	$button_styles = Newspack_Blocks::block_styles(
		$attributes,
		[
			$width ? 'width:' . esc_attr( $width ) . '%;' : '',
		]
	);

	$button_classes = Newspack_Blocks::block_classes(
		'button',
		$attributes,
		[
			'wp-block-button__link',
			( $background_color || $gradient || isset( $style['color']['background'] ) || isset( $style['color']['gradient'] ) ) ? 'has-background' : '',
			$background_color ? 'has-' . esc_attr( $background_color ) . '-background-color' : '',
			$gradient ? 'has-' . esc_attr( $gradient ) . '-gradient-background' : '',
			$font_size ? 'has-' . esc_attr( $font_size ) . '-font-size' : '',
			$font_family ? 'has-' . esc_attr( $font_family ) . '-font-family' : '',
			$text_align ? 'has-text-align-' . esc_attr( $text_align ) : '',
			isset( $style['border']['radius'] ) && $style['border']['radius'] === 0 ? 'no-border-radius' : '',
			( $text_color || isset( $style['color']['text'] ) ) ? 'has-text-color' : '',
			$text_color ? 'has-' . esc_attr( $text_color ) . '-color' : '',
		]
	);

	$button = sprintf(
		'<button class="%1$s" style="%2$s" type="submit">%3$s</button>',
		esc_attr( $button_classes ),
		esc_attr( $button_styles ),
		wp_kses_post( $text )
	);

	// Generate hidden fields for the form.
	$hidden_fields = '<input type="hidden" name="newspack_checkout" value="1" />';
	if ( ! Modal_Checkout::has_unsupported_payment_gateway() ) {
		$hidden_fields .= $after_success_behavior ? '<input type="hidden" name="after_success_behavior" value="' . esc_attr( $after_success_behavior ) . '" />' : '';
		$hidden_fields .= $after_success_button_label ? '<input type="hidden" name="after_success_button_label" value="' . esc_attr( $after_success_button_label ) . '" />' : '';
		$hidden_fields .= $after_success_url ? '<input type="hidden" name="after_success_url" value="' . esc_attr( $after_success_url ) . '" />' : '';
		// Vouched for here because this is the last point the destination is known to
		// come from the block's own settings — or, for a URL-triggered render, from a
		// value already restricted to allowed hosts (see
		// Modal_Checkout::build_url_triggered_button_attrs()).
		$after_success_token = $after_success_url ? Modal_Checkout::get_after_success_token( $after_success_url ) : '';
		$hidden_fields      .= $after_success_token ? '<input type="hidden" name="after_success_token" value="' . esc_attr( $after_success_token ) . '" />' : '';
	}
	// Always emit the coupon field (not gated on the gateway check): it is
	// applied server-side for both the modal and the redirect checkout flows.
	// Strict check so a coupon code of "0" is still emitted.
	if ( '' !== $coupon ) {
		$hidden_fields .= '<input type="hidden" name="coupon" value="' . esc_attr( $coupon ) . '" />';
	}
	// Pass the block's custom price to the checkout request, which applies it
	// to Name Your Price products (clamped to the product's min/max).
	if ( ! empty( $attributes['price'] ) ) {
		$hidden_fields .= '<input type="hidden" name="price" value="' . esc_attr( $attributes['price'] ) . '" />';
	}
	// Only emitted above 1: the server already defaults to a single seat, and a
	// reader-editable field inside the modal wins over this default anyway.
	if ( $quantity > 1 ) {
		$hidden_fields .= '<input type="hidden" name="quantity" value="' . esc_attr( $quantity ) . '" />';
	}
	if ( $is_gift ) {
		$hidden_fields .= '<input type="hidden" name="' . esc_attr( get_gift_field_name() ) . '" value="1" />';
	}

	ob_start();
	/**
	 * Fires when generating hidden fields for the checkout button.
	 *
	 * @param array $attributes Block attributes.
	 */
	do_action( 'newspack_blocks_checkout_button_hidden_fields', $attributes );
	$hidden_fields .= ob_get_clean();

	// Generate the form.
	if ( function_exists( 'wc_get_product' ) ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return '';
		}

		$price     = $product->get_price();
		$min_price = '';
		if ( ! empty( $attributes['price'] ) ) {
			// Default to the price set in the block attributes.
			$price = $attributes['price'];
		} elseif ( class_exists( '\WC_Name_Your_Price_Helpers' ) && \WC_Name_Your_Price_Helpers::is_nyp( $product_id ) ) {
			// Use suggested price if NYP is active and set for variation.
			$price     = \WC_Name_Your_Price_Helpers::get_suggested_price( $product_id );
			$min_price = \WC_Name_Your_Price_Helpers::get_minimum_price( $product_id );
		}

		// Check if the button should be output: it needs a price, or needs to be a product with variations to pick.
		if ( $min_price && ! $price ) {
			$price = $min_price;
		}
		if ( ( ! $is_variable && ! $variation_id && ! $price ) || ( $variation_id && ! $price ) ) {
			return '';
		}
		// The same rule for a picker: it leaves out unpriced Name Your Price tiers,
		// so a product with no other tiers has nothing to offer.
		if (
			( $is_variable || $product->is_type( 'grouped' ) )
			&& ! $variation_id
			&& method_exists( '\Newspack\Subscriptions_Tiers', 'get_purchasable_tiers' )
			&& empty( \Newspack\Subscriptions_Tiers::get_purchasable_tiers( $product ) )
			&& ! empty( \Newspack\Subscriptions_Tiers::get_tiers_by_frequency( $product ) )
		) {
			return '';
		}

		$checkout_data = Checkout_Data::get_checkout_data( $product );

		$form = sprintf(
			'<form %1$s>%2$s %3$s</form>',
			Checkout_Data::data_checkout_attr( $checkout_data ),
			$button,
			$hidden_fields
		);
	} else {
		$form = sprintf(
			'<form>%1$s %2$s</form>',
			$button,
			$hidden_fields
		);
	}

	$container_classes = Newspack_Blocks::block_classes(
		'checkout-button',
		$attributes,
		[
			'wp-block-button',
			( $font_size || isset( $style['typography']['fontSize'] ) ) ? 'has-custom-font-size' : '',
			$width ? 'has-custom-width wp-block-button__width-' . esc_attr( $width ) : '',
		]
	);
	return sprintf(
		'<div class="%1$s">%2$s</div>',
		esc_attr( $container_classes ),
		$form
	);
}
