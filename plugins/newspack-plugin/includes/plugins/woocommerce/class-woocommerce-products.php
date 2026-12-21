<?php
/**
 * Extensions for WooCommerce products.
 *
 * @package Newspack
 */

namespace Newspack;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Connection with WooCommerce's features.
 */
class WooCommerce_Products {

	const DONATION_FLAG_META_KEY = '_newspack_is_donation';

	/**
	 * Product statuses that access rules and segment pickers treat as current. Private
	 * counts: sites moving from Woo Memberships keep readers on legacy products they have
	 * hidden from the storefront, and those products still have to be selectable by name.
	 * `get_product_label_with_status()` marks every status but published in picker labels,
	 * and marks the statuses outside this list by their status alone.
	 */
	const ELIGIBLE_PRODUCT_STATUSES = [ 'publish', 'private' ];

	/**
	 * Label a product for a picker, marking any status other than published. An eligible
	 * status reads "All Access [status: Private]"; any other reads "All Access [draft]". The
	 * status reads as WordPress admin names it ("scheduled" rather than `future`), in the
	 * viewer's admin language.
	 *
	 * The unpublished markers are this plugin's own strings rather than core's status labels,
	 * so a translator decides their case: a language that capitalizes nouns needs a
	 * capitalized marker. A status without its own marker falls back to core's label as it is.
	 *
	 * The private marker tells a hidden legacy tier apart from a current product of the same
	 * name. The unpublished marker keeps a saved product's name visible after it is drafted,
	 * scheduled or trashed, rather than falling back to a generic "deleted" or "not listed"
	 * stand-in. It names the status without calling it an error: subscriptions to an
	 * unpublished product still grant access.
	 *
	 * @param string $name   The product name.
	 * @param string $status The product's post status.
	 *
	 * @return string The label.
	 */
	public static function get_product_label_with_status( $name, $status ) {
		if ( 'publish' === $status ) {
			return $name;
		}
		$status_object = \get_post_status_object( $status );
		$status_label  = $status_object ? $status_object->label : $status;
		if ( in_array( $status, self::ELIGIBLE_PRODUCT_STATUSES, true ) ) {
			return sprintf(
				/* translators: 1: product name, 2: post status label, e.g. "Private". */
				__( '%1$s [status: %2$s]', 'newspack-plugin' ),
				$name,
				$status_label
			);
		}
		$unpublished_markers = [
			/* translators: Marks a product saved as a draft in a product picker, e.g. "All Access [draft]". The Access Control picker notice quotes it; keep the two in step. */
			'draft'   => _x( 'draft', 'product status marker', 'newspack-plugin' ),
			/* translators: Marks a product pending review in a product picker, e.g. "All Access [pending]". The Access Control picker notice quotes it; keep the two in step. */
			'pending' => _x( 'pending', 'product status marker', 'newspack-plugin' ),
			/* translators: Marks a product scheduled to publish in a product picker, e.g. "All Access [scheduled]". The Access Control picker notice quotes it; keep the two in step. */
			'future'  => _x( 'scheduled', 'product status marker', 'newspack-plugin' ),
			/* translators: Marks a trashed product in a product picker, e.g. "All Access [trash]". The Access Control picker notice quotes it; keep the two in step. */
			'trash'   => _x( 'trash', 'product status marker', 'newspack-plugin' ),
		];
		return sprintf(
			/* translators: 1: product name, 2: product status marker, e.g. "draft" or "trash". */
			_x( '%1$s [%2$s]', 'product label with status marker', 'newspack-plugin' ),
			$name,
			$unpublished_markers[ $status ] ?? $status_label
		);
	}

	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init() {
		\add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_enqueue_scripts' ] );
		\add_filter( 'product_type_options', [ __CLASS__, 'show_custom_product_options' ] );
		\add_action( 'woocommerce_variation_options', [ __CLASS__, 'show_custom_variation_options' ], 10, 3 );
		\add_action( 'woocommerce_product_options_pricing', [ __CLASS__, 'show_custom_product_pricing_options' ] );
		\add_action( 'woocommerce_variation_options_pricing', [ __CLASS__, 'show_custom_variation_pricing_options' ], 10, 3 );
		\add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'save_custom_product_options' ] );
		\add_action( 'woocommerce_admin_process_variation_object', [ __CLASS__, 'save_custom_variation_options' ], 30, 2 );
		\add_filter( 'woocommerce_order_item_needs_processing', [ __CLASS__, 'require_order_processing' ], 10, 2 );
		// Hooked on the data store, so a product saved through REST, WP-CLI or code clears the print lookups too.
		foreach ( [ 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation' ] as $product_saved ) {
			\add_action( $product_saved, [ Print_Products::class, 'reset_cache' ] );
		}
		\add_filter( 'woocommerce_product_description_heading', '__return_false', 10, 2 );
		\add_filter( 'woocommerce_product_additional_information_heading', '__return_false', 10, 2 );
	}

	/**
	 * Enqueue admin scripts.
	 */
	public static function admin_enqueue_scripts() {
		if ( ! function_exists( 'wcs_get_page_screen_id' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen->id !== 'product' ) {
			return;
		}
		wp_enqueue_script(
			'newspack-products-custom-options',
			Newspack::plugin_url() . '/dist/other-scripts/custom-product-options.js',
			[],
			Newspack::asset_version( 'other-scripts/custom-product-options' ),
			true
		);
	}

	/**
	 * Get custom product options. Product option values are always booleans but represented by string.
	 * See: https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/wc-formatting-functions.php#L37
	 *
	 * @return array Keyed array of custom product options.
	 */
	public static function get_custom_options() {
		$custom_options = [
			'newspack_autocomplete_orders' => [
				'id'            => '_newspack_autocomplete_orders',
				'wrapper_class' => '',
				'label'         => __( 'Auto-complete orders', 'newspack-plugin' ),
				'description'   => __( 'Allow orders containing this product to automatically complete upon successful payment.', 'newspack-plugin' ),
				'default'       => 'yes',
				'product_types' => [ 'simple', 'variation', 'subscription', 'subscription_variation' ],
				'type'          => 'boolean',
			],
			'newspack_is_donation'         => [
				'id'            => self::DONATION_FLAG_META_KEY,
				'wrapper_class' => '',
				'label'         => __( 'Donation product', 'newspack-plugin' ),
				'description'   => __( 'Flag this product as a donation. Donation products use donation-specific checkout, reporting, and Audience Management behaviors. For variable products, set on the parent and all variations inherit.', 'newspack-plugin' ),
				'default'       => 'no',
				'product_types' => [ 'simple', 'subscription', 'grouped', 'variable', 'variable-subscription' ],
				'type'          => 'boolean',
			],
			// Defaults to "no" on purpose: a shipping product may be merch, so print is never guessed from shipping.
			// A new product shows every option whatever its type, so the box hides on the types it isn't saved for;
			// otherwise a tick on a variable parent would vanish on save, while the variations carry the mark.
			// Donation products never get the box, since the exports never count them as print.
			Print_Products::OPTION         => [
				'id'            => Print_Products::META_KEY,
				'wrapper_class' => 'hide_if_virtual hide_if_variable hide_if_variable-subscription hide_if_grouped hide_if_external',
				'label'         => __( 'Includes print delivery', 'newspack-plugin' ),
				'description'   => __( 'Readers of this product get a printed copy. Subscription and reader exports use this to find print subscribers.', 'newspack-plugin' ),
				'default'       => 'no',
				'product_types' => [ 'simple', 'variation', 'subscription', 'subscription_variation' ],
				'type'          => 'boolean',
			],
		];

		/**
		 * Filters the custom product options.
		 *
		 * @param array $custom_options Keyed array of custom product options.
		 */
		return apply_filters( 'newspack_custom_product_options', $custom_options );
	}

	/**
	 * Get custom product pricing options.
	 *
	 * @return array Keyed array of custom product pricing options.
	 */
	public static function get_custom_product_pricing_options() {
		/**
		 * Filters the custom product pricing options.
		 *
		 * @param array $custom_product_pricing_options Keyed array of custom product pricing options.
		 */
		return apply_filters( 'newspack_custom_product_pricing_options', [] );
	}

	/**
	 * Get a number option's value, never below the minimum its field declares.
	 *
	 * The browser won't submit the product form while a number field sits below its `min`,
	 * even when the field is hidden and the publisher can't see or fix it. The group seat
	 * minimum is hidden that way on every product not priced per seat. A blank value takes
	 * the option's default.
	 *
	 * An option with a `legacy_min` keeps a stored value between that and its minimum, so
	 * raising a minimum never rewrites what an existing product already sells. It holds
	 * only while the value is left as stored, and only for a product the option's
	 * `keeps_legacy` callback accepts; anything else meets the current minimum.
	 *
	 * An option with `allow_empty` keeps a blank value blank, for a field whose blank means
	 * "not set" rather than its default.
	 *
	 * @param mixed $value         The stored or submitted value.
	 * @param array $option_config The option's config.
	 * @param mixed $stored        The value the product already stores, when it may be kept. Null otherwise.
	 *
	 * @return int|string The value, no lower than the field's minimum unless it is the stored legacy value, or '' for a blank `allow_empty` field.
	 */
	private static function get_number_option_value( $value, $option_config, $stored = null ) {
		if ( null === $value || '' === $value ) {
			if ( ! empty( $option_config['allow_empty'] ) ) {
				return '';
			}
			$value = $option_config['default'] ?? 0;
		}
		$value = intval( $value );
		if ( ! isset( $option_config['custom_attributes']['min'] ) ) {
			return $value;
		}
		$min    = intval( $option_config['custom_attributes']['min'] );
		$legacy = self::get_legacy_number_value( $option_config, $stored );
		if ( null !== $legacy && ( $value === $legacy || $value === intval( $stored ) ) ) {
			return $legacy;
		}
		return max( $min, $value );
	}

	/**
	 * A stored number below its field's minimum that the field still accepts, because the
	 * option declares a `legacy_min` it meets. Null when there is no such value.
	 *
	 * @param array $option_config The option's config.
	 * @param mixed $stored        The value the product already stores.
	 *
	 * @return int|null
	 */
	private static function get_legacy_number_value( $option_config, $stored ) {
		if ( ! isset( $option_config['legacy_min'], $option_config['custom_attributes']['min'] ) || null === $stored || '' === $stored ) {
			return null;
		}
		$stored = max( intval( $option_config['legacy_min'] ), intval( $stored ) );
		return $stored < intval( $option_config['custom_attributes']['min'] ) ? $stored : null;
	}

	/**
	 * The stored value of a number option that may be kept below its minimum, or null
	 * when the option has no `legacy_min` or its `keeps_legacy` callback turns the
	 * product down. Read before a save writes anything, so the callback sees the
	 * product as it was stored, not as the form is changing it.
	 *
	 * @param array       $option_config The option's config.
	 * @param \WC_Product $product       The product or variation.
	 *
	 * @return mixed The stored value, or null.
	 */
	private static function get_keepable_stored_value( $option_config, $product ) {
		if ( ! isset( $option_config['legacy_min'] ) || ! $product ) {
			return null;
		}
		if ( isset( $option_config['keeps_legacy'] ) && ( ! is_callable( $option_config['keeps_legacy'] ) || ! call_user_func( $option_config['keeps_legacy'], $product ) ) ) {
			return null;
		}
		return $product->get_meta( $option_config['id'] );
	}

	/**
	 * Lower a number field's minimum to the legacy value it shows, so the browser still
	 * submits the form with it.
	 *
	 * @param array $option_config The option's config, with its `value` set.
	 * @param mixed $stored        The value the product already stores.
	 *
	 * @return array The config.
	 */
	private static function allow_legacy_number_value( $option_config, $stored ) {
		$legacy = self::get_legacy_number_value( $option_config, $stored );
		if ( null !== $legacy && intval( $option_config['value'] ) === $legacy ) {
			$option_config['custom_attributes']['min'] = $legacy;
		}
		return $option_config;
	}

	/**
	 * A textarea option's submitted value as plain text, cut to the field's `maxlength`
	 * when it declares one.
	 *
	 * @param mixed $value         The submitted value, unslashed.
	 * @param array $option_config The option's config.
	 *
	 * @return string
	 */
	private static function get_textarea_option_value( $value, $option_config ) {
		$value = \sanitize_textarea_field( is_string( $value ) ? $value : '' );
		$max   = (int) ( $option_config['custom_attributes']['maxlength'] ?? 0 );
		return $max > 0 ? mb_substr( $value, 0, $max ) : $value;
	}

	/**
	 * Run an option's own `sanitize_callback` over the value about to be saved, for a rule
	 * its type can't express, such as a price that must be above zero.
	 *
	 * @param mixed $value         The value.
	 * @param array $option_config The option's config.
	 *
	 * @return mixed
	 */
	private static function apply_sanitize_callback( $value, $option_config ) {
		if ( isset( $option_config['sanitize_callback'] ) && is_callable( $option_config['sanitize_callback'] ) ) {
			return call_user_func( $option_config['sanitize_callback'], $value );
		}
		return $value;
	}

	/**
	 * Get config for a custom product option.
	 *
	 * @param string $option_name The name of the option.
	 *
	 * @return array|null The config for the option, or null if the option doesn't exist.
	 */
	public static function get_custom_option_config( $option_name ) {
		$custom_options = self::get_custom_options();
		return isset( $custom_options[ $option_name ] ) ? $custom_options[ $option_name ] : null;
	}

	/**
	 * Get the value of a custom product option or pricing option, taking defaults into account.
	 *
	 * @param \WC_Product|int $product The product object or ID.
	 * @param string          $option_name The name of the option.
	 *
	 * @return bool|null The value of the option as converted by wc_string_to_bool,
	 *                   or null if the product or option isn't valid.
	 */
	public static function get_custom_option_value( $product, $option_name ) {
		$custom_options = array_merge( self::get_custom_options(), self::get_custom_product_pricing_options() );
		if ( ! isset( $custom_options[ $option_name ] ) ) {
			return null;
		}

		$product = is_a( $product, 'WC_Product' ) ? $product : \wc_get_product( $product );
		if ( ! $product ) {
			return null;
		}

		$custom_option = isset( $custom_options[ $option_name ] ) ? $custom_options[ $option_name ] : null;
		if ( ! $custom_option ) {
			return null;
		}
		$meta_key      = $custom_option['id'];
		$option_value  = $product->meta_exists( $meta_key ) ? $product->get_meta( $meta_key ) : $custom_option['default'];
		$value_type    = $custom_option['type'];
		if ( $value_type === 'boolean' ) {
			return \wc_string_to_bool( $option_value );
		} elseif ( $value_type === 'number' ) {
			return intval( $option_value );
		}
		return $option_value;
	}

	/**
	 * Add custom options to the Product Data panel.
	 * See: https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/admin/wc-admin-functions.php#L574
	 *
	 * @param array $options Keyed array of product type options.
	 *
	 * @return array
	 */
	public static function show_custom_product_options( $options ) {
		$product = \wc_get_product( get_the_ID() );
		if ( ! $product ) {
			return $options;
		}

		$custom_options = self::get_custom_options();
		foreach ( $custom_options as $option_key => $option_config ) {
			$product_type   = $product->get_type();
			$is_new_product = $product_type === 'simple' && $product->get_status() === 'auto-draft' && ! $product->get_date_created() && ! $product->get_date_modified();
			if ( isset( $option_config['product_types'] ) && ! $is_new_product && ! in_array( $product_type, $option_config['product_types'], true ) ) {
				continue;
			}
			if ( Print_Products::OPTION === $option_key && Donations::is_donation_product( $product->get_id() ) ) {
				continue;
			}
			if ( ! isset( $options[ $option_key ] ) ) {
				$options[ $option_key ] = $option_config;
			}
		}
		return $options;
	}

	/**
	 * Add custom options to product variations.
	 *
	 * @param int     $loop The index of the variation within its parent product.
	 * @param array   $variation_data The variation data.
	 * @param WP_Post $variation The variation's post object.
	 */
	public static function show_custom_variation_options( $loop, $variation_data, $variation ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		$custom_options = self::get_custom_options();
		$variation      = \wc_get_product( $variation->ID );

		foreach ( $custom_options as $option_key => $option_config ) {
			if ( isset( $option_config['product_types'] ) && ! in_array( $variation->get_type(), $option_config['product_types'], true ) ) {
				continue;
			}
			// A variation takes the donation flag from its parent.
			if ( Print_Products::OPTION === $option_key && Donations::is_donation_product( $variation->get_id() ) ) {
				continue;
			}
			$meta_key = $option_config['id'];
			// A virtual variation ships nothing, so the print checkbox hides with WooCommerce's own class.
			$label_class = Print_Products::OPTION === $option_key ? 'tips hide_if_variation_virtual' : 'tips';
			?>
			<label class="<?php echo esc_attr( $label_class ); ?>" data-tip="<?php echo esc_attr( $option_config['description'] ); ?>">
				<?php echo esc_html( $option_config['label'] ); ?>
				<input
					type="checkbox" class="checkbox variable_<?php echo esc_attr( $option_key ); ?>"
					name="<?php echo esc_attr( $meta_key . '[' . $loop . ']' ); ?>"
					<?php \checked( self::get_custom_option_value( $variation, $option_key ), true ); ?>
				/>
			</label>
			<?php
		}
	}

	/**
	 * Add custom pricing options to the Product Data panel.
	 *
	 * @param array $options Keyed array of product pricing options.
	 *
	 * @return array
	 */
	public static function show_custom_product_pricing_options( $options ) {
		$product = \wc_get_product( get_the_ID() );
		if ( ! $product ) {
			return $options;
		}

		$custom_options = self::get_custom_product_pricing_options();
		foreach ( $custom_options as $option_key => $option_config ) {
			$product_type   = $product->get_type();
			$is_new_product = $product_type === 'simple' && $product->get_status() === 'auto-draft' && ! $product->get_date_created() && ! $product->get_date_modified();
			if ( isset( $option_config['product_types'] ) && ! $is_new_product && ! in_array( $product_type, $option_config['product_types'], true ) ) {
				continue;
			}
			$option_type = $option_config['type'];
			if ( $option_type === 'number' ) {
				$stored                 = self::get_keepable_stored_value( $option_config, $product );
				$option_config['value'] = self::get_number_option_value( $product->get_meta( $option_config['id'] ), $option_config, $stored );
				$option_config          = self::allow_legacy_number_value( $option_config, $stored );
			}
			if ( $option_type === 'select' && isset( $option_config['options'] ) ) {
				\woocommerce_wp_select( $option_config );
			}
			if ( $option_type === 'number' || $option_type === 'text' ) {
				\woocommerce_wp_text_input( $option_config );
			}
			if ( $option_type === 'textarea' ) {
				\woocommerce_wp_textarea_input( $option_config );
			}
		}
	}

	/**
	 * Add custom pricing options to product variations.
	 *
	 * @param int     $loop The index of the variation within its parent product.
	 * @param array   $variation_data The variation data.
	 * @param WP_Post $variation The variation's post object.
	 */
	public static function show_custom_variation_pricing_options( $loop, $variation_data, $variation ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}


		$custom_options = self::get_custom_product_pricing_options();
		$variation      = \wc_get_product( $variation->ID );
		foreach ( $custom_options as $option_key => $option_config ) {
			if ( isset( $option_config['product_types'] ) && ! in_array( $variation->get_type(), $option_config['product_types'], true ) ) {
				continue;
			}
			$option_id             = $option_config['id'];
			$option_type           = $option_config['type'];
			$option_config['value'] = isset( $variation_data[ $option_id ][0] ) ? $variation_data[ $option_id ][0] : null;
			$option_config['id']    = $option_id . '_' . $loop;
			$option_config['name']  = $option_id . '[' . $loop . ']';
			if ( $option_type === 'number' ) {
				$stored                 = self::get_keepable_stored_value( array_merge( $option_config, [ 'id' => $option_id ] ), $variation );
				$option_config['value'] = self::get_number_option_value( $option_config['value'], $option_config, $stored );
				$option_config          = self::allow_legacy_number_value( $option_config, $stored );
			}

			// Add form-row class for variations.
			$wrapper_class                  = $option_config['variation_wrapper_class'] ?? ( $option_config['wrapper_class'] ?? '' );
			$option_config['wrapper_class'] = trim( $wrapper_class . ' form-row' );

			if ( $option_type === 'select' && isset( $option_config['options'] ) ) {
				\woocommerce_wp_select( $option_config );
			}
			if ( $option_type === 'number' || $option_type === 'text' ) {
				\woocommerce_wp_text_input( $option_config );
			}
			if ( $option_type === 'textarea' ) {
				\woocommerce_wp_textarea_input( $option_config );
			}
		}
	}

	/**
	 * Save custom product option values when a product is saved.
	 *
	 * @param int $post_id The product post ID being saved.
	 */
	public static function save_custom_product_options( $post_id ) {
		if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'wc_bool_to_string' ) ) {
			return;
		}

		$product = \wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}

		// Both this handler and WC core's WC_Meta_Box_Product_Data::save are
		// hooked on `woocommerce_process_product_meta` at priority 10, so the
		// order depends on registration timing. Newspack typically registers
		// first, which means when saving a brand-new product whose type is
		// changing via the dropdown, $product->get_type() still returns the
		// auto-draft default ("simple") at this point. Read the POSTed
		// product-type as the source of truth, matching WC core's own pattern
		// in WC_Meta_Box_Product_Data::save().
		$product_type = ! empty( $_POST['product-type'] ) ? sanitize_title( wp_unslash( $_POST['product-type'] ) ) : $product->get_type(); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$custom_options = array_merge( self::get_custom_options(), self::get_custom_product_pricing_options() );
		$keepable       = array_map( fn( $option_config ) => self::get_keepable_stored_value( $option_config, $product ), $custom_options );
		foreach ( $custom_options as $option_key => $option_config ) {
			if ( isset( $option_config['product_types'] ) && ! in_array( $product_type, $option_config['product_types'], true ) ) {
				continue;
			}
			$meta_key   = $option_config['id'];
			$value_type = $option_config['type'];
			$option_value = null;
			if ( $value_type === 'boolean' ) {
				$option_value = isset( $_POST[ $meta_key ] ) ? \wc_bool_to_string( true ) : \wc_bool_to_string( false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( $value_type === 'number' ) {
				$option_value = self::get_number_option_value( isset( $_POST[ $meta_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $meta_key ] ) ) : null, $option_config, $keepable[ $option_key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( $value_type === 'textarea' ) {
				$option_value = self::get_textarea_option_value( isset( $_POST[ $meta_key ] ) ? wp_unslash( $_POST[ $meta_key ] ) : '', $option_config ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			} else {
				$option_value = isset( $_POST[ $meta_key ] ) ? sanitize_text_field( $_POST[ $meta_key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
			$product->update_meta_data( $option_config['id'], self::apply_sanitize_callback( $option_value, $option_config ) );
		}

		$product->save();
	}

	/**
	 * Save custom variation option values when a variation is saved.
	 *
	 * @param WC_Product_Variation $variation The variation object being saved.
	 * @param int                  $i The index of the variation within its parent product.
	 */
	public static function save_custom_variation_options( $variation, $i ) {
		$is_legacy = is_numeric( $variation );

		// Need to instantiate the product object on WC<3.8.
		if ( $is_legacy ) {
			$variation = \wc_get_product( $variation );
		}
		if ( ! $variation ) {
			return;
		}

		$custom_options = array_merge( self::get_custom_options(), self::get_custom_product_pricing_options() );
		$keepable       = array_map( fn( $option_config ) => self::get_keepable_stored_value( $option_config, $variation ), $custom_options );
		foreach ( $custom_options as $option_key => $option_config ) {
			if ( isset( $option_config['product_types'] ) && ! in_array( $variation->get_type(), $option_config['product_types'], true ) ) {
				continue;
			}
			$meta_key   = $option_config['id'];
			$value_type = $option_config['type'];
			$option_value = null;
			if ( $value_type === 'boolean' ) {
				$option_value = isset( $_POST[ $meta_key ][ $i ] ) && ( $_POST[ $meta_key ][ $i ] === 'yes' || $_POST[ $meta_key ][ $i ] === 'on' ) ? \wc_bool_to_string( true ) : \wc_bool_to_string( false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( $value_type === 'number' ) {
				$option_value = self::get_number_option_value( isset( $_POST[ $meta_key ][ $i ] ) ? sanitize_text_field( wp_unslash( $_POST[ $meta_key ][ $i ] ) ) : null, $option_config, $keepable[ $option_key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( $value_type === 'textarea' ) {
				$option_value = self::get_textarea_option_value( isset( $_POST[ $meta_key ][ $i ] ) ? wp_unslash( $_POST[ $meta_key ][ $i ] ) : '', $option_config ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			} else {
				$option_value = isset( $_POST[ $meta_key ][ $i ] ) ? sanitize_text_field( $_POST[ $meta_key ][ $i ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
			$variation->update_meta_data( $meta_key, self::apply_sanitize_callback( $option_value, $option_config ) );
		}

		// Save the meta on WC<3.8.
		if ( $is_legacy ) {
			$variation->save();
		}
	}

	/**
	 * If the order item is tied to a product that's set to autocomplete, then allow the order to autocomplete.
	 * By default, Woo will require processing for any order containing items that aren't both downloadable and virtual.
	 *
	 * @param boolean    $needs_proccessing If true, the item needs processing. If not, allow the order to autocomplete.
	 * @param WC_Product $product The product associated with this order item.
	 */
	public static function require_order_processing( $needs_proccessing, $product ) {
		$config = self::get_custom_option_config( 'newspack_autocomplete_orders' );
		if ( ! $config || ( isset( $config['product_types'] ) && ! in_array( $product->get_type(), $config['product_types'], true ) ) ) {
			return $needs_proccessing;
		}
		return self::get_custom_option_value( $product, 'newspack_autocomplete_orders' ) ? false : $needs_proccessing;
	}
}

WooCommerce_Products::init();
