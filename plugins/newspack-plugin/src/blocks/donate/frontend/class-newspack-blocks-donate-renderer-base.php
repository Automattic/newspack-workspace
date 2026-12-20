<?php
/**
 * Server-side rendering of the `newspack-blocks/donate` block.
 *
 * @package WordPress
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles the Donate block rendering functionality.
 */
abstract class Newspack_Blocks_Donate_Renderer_Base {
	const FREQUENCY_PARAM   = 'donation_frequency';
	const TIER_PARAM_PREFIX = 'donation_value_';

	/**
	 * Marks an outline button whose own color is too faint on the dark page.
	 */
	const DARK_OUTLINE_CLASS = 'wpbnbd__button--dark-outline';

	private static $configurations_cache = []; // phpcs:ignore Squiz.Commenting.VariableComment.Missing

	/**
	 * Get translatable frequency label.
	 *
	 * @param string $frequency_slug Frequency slug.
	 * @param bool   $hide_once_label Whether to hide the "once" label.
	 *
	 * @return string
	 */
	public static function get_frequency_label( $frequency_slug, $hide_once_label = false ) {
		switch ( $frequency_slug ) {
			case 'once':
				return $hide_once_label ? '' : ' ' . __( 'once', 'newspack-plugin' );
			case 'month':
				return ' ' . __( 'per month', 'newspack-plugin' );
			case 'year':
				return ' ' . __( 'per year', 'newspack-plugin' );
		}
	}

	/**
	 * Get configuration, based on block attributes and global settings.
	 *
	 * @param array $attributes Block attributes.
	 */
	public static function get_configuration( $attributes = [] ) {
		$attributes_hash = md5( wp_json_encode( $attributes ) );
		if ( isset( self::$configurations_cache[ $attributes_hash ] ) ) {
			return self::$configurations_cache[ $attributes_hash ];
		}
		$configuration = Newspack\Donations::get_donation_settings();
		if ( is_wp_error( $configuration ) ) {
			return new \WP_Error( 'newspack_blocks_donation', __( 'Could not retrieve donation settings.', 'newspack-plugin' ) );
		}

		$configuration['defaultFrequency'] = $attributes['defaultFrequency'];

		/* If block is in "manual" mode, override certain state properties with values stored in attributes */
		if ( Newspack_Blocks::can_use_name_your_price() && ! empty( $attributes['manual'] ) ) {
			// Migrate old attributes.
			if ( empty( $attributes['amounts'] ) && isset( $attributes['suggestedAmounts'] ) ) {
				$other_amount = $configuration['amounts']['month'][3];
				if ( isset( $attributes['suggestedAmountUntiered'] ) ) {
					$other_amount = $attributes['suggestedAmountUntiered'];
				}
				$suggested_amounts     = $attributes['suggestedAmounts'];
				$multiplied_amounts    = [
					$suggested_amounts[0] * 12,
					$suggested_amounts[1] * 12,
					$suggested_amounts[2] * 12,
					$other_amount * 12,
				];
				$attributes['amounts'] = [
					'once'  => $multiplied_amounts,
					'month' => [
						$suggested_amounts[0],
						$suggested_amounts[1],
						$suggested_amounts[2],
						$other_amount,
					],
					'year'  => $multiplied_amounts,
				];
			}
			$configuration['tiered'] = $attributes['tiered'] && Newspack_Blocks::can_use_name_your_price();
			if ( isset( $attributes['amounts'] ) && ! empty( $attributes['amounts'] ) ) {
				$configuration['amounts'] = $attributes['amounts'];
			}

			// Blocks saved by earlier editors can hold an empty string, which would
			// remove the floor; only a number replaces the site-wide minimum.
			if ( isset( $attributes['minimumDonation'] ) && is_numeric( $attributes['minimumDonation'] ) ) {
				$configuration['minimumDonation'] = $attributes['minimumDonation'];
			}

			// Override defaults with manual config.
			$configuration['defaultFrequency']    = $attributes['defaultFrequency'];
			$configuration['disabledFrequencies'] = $attributes['disabledFrequencies'];
		}

		// Ensure default frequency is valid (not disabled).
		foreach ( array_keys( $configuration['disabledFrequencies'] ) as $frequency_slug ) {
			if ( $configuration['defaultFrequency'] === $frequency_slug && $configuration['disabledFrequencies'][ $frequency_slug ] ) {
				$non_disabled_frequencies          = array_keys(
					array_filter(
						$configuration['disabledFrequencies'],
						function ( $item ) {
							return ! $item;
						}
					)
				);
				$configuration['defaultFrequency'] = $non_disabled_frequencies[0];
			}
		}

		$is_tiers_based                        = $configuration['tiered'] && 'tiers' === $attributes['layoutOption'];
		$configuration['is_tier_based_layout'] = $is_tiers_based;
		$tier_style                            = $attributes['tierStyle'];

		$frequencies = [
			'once'  => __( 'One-time', 'newspack-plugin' ),
			'month' => __( 'Monthly', 'newspack-plugin' ),
			'year'  => __( 'Annually', 'newspack-plugin' ),
		];
		foreach ( array_keys( $frequencies ) as $frequency_slug ) {
			if ( $configuration['disabledFrequencies'][ $frequency_slug ] ) {
				unset( $frequencies[ $frequency_slug ] );
			}
		}
		$configuration['frequencies'] = $frequencies;

		/* If block has additional CSS class(es)  */
		if ( isset( $attributes['className'] ) ) {
			$classname = $attributes['className'];
		} else {
			$classname = 'is-style-default';
		}

		$layout_version = ( $is_tiers_based ? 'tiers' : 'frequency' );
		$class_names    = [
			'wp-block-newspack-blocks-donate',
			'wpbnbd',
			'wpbnbd--' . $layout_version . '-based',
			'wpbnbd--platform-' . $configuration['platform'],
			$classname,
			'wpbnbd-frequencies--' . count( $configuration['frequencies'] ),
			$is_tiers_based ? 'wpbnbd--tier-style-' . $tier_style : null,
		];
		if ( ! Newspack_Blocks::can_use_name_your_price() ) {
			$class_names[] = 'wpbnbd--nyp-disabled';
		}
		if ( wp_is_block_theme() ) {
			$class_names[] = 'wpbnbd--site-theme';
		}
		$configuration['container_classnames'] = implode( ' ', $class_names );

		if ( isset( $configuration['minimumDonation'] ) ) {
			foreach ( $configuration['amounts'] as $frequency => $amounts ) {
				foreach ( $amounts as $index => $amount ) {
					$configuration['amounts'][ $frequency ][ $index ] = max( (float) $configuration['minimumDonation'], $amount );
				}
			}
		}

		$configuration['uid'] = uniqid();

		self::$configurations_cache[ $attributes_hash ] = $configuration;

		return $configuration;
	}

	/**
	 * Whether the block uses the Modern style, which is built from newspack-ui components.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return bool
	 */
	protected static function is_modern_style( array $attributes ): bool {
		$class_names = isset( $attributes['className'] ) ? preg_split( '/\s+/', (string) $attributes['className'] ) : [];
		return in_array( 'is-style-modern', $class_names, true );
	}

	/**
	 * Get the raw style for a button.
	 *
	 * @param array $attributes Block attributes.
	 * @param bool  $is_reverse_style Reverse background/foreground colors.
	 * @return string
	 */
	protected static function get_button_style( array $attributes, bool $is_reverse_style = false ): string {
		if ( Newspack_Blocks::donate_button_uses_site_style( $attributes ) ) {
			return '';
		}

		$button_color      = $attributes['buttonColor'];
		$button_text_color = Newspack_Blocks::get_color_for_contrast( $button_color );
		if ( $is_reverse_style ) {
			return 'border-color: ' . $button_color . '; color: ' . $button_color . '; background: transparent;';
		}

		return 'border-color: ' . $button_color . '; background-color: ' . $button_color . '; color: ' . $button_text_color . ';';
	}

	/**
	 * Get the raw style and class values for a button.
	 *
	 * @param array $attributes Block attributes.
	 * @param bool  $is_reverse_style Reverse background/foreground colors.
	 * @return array{style: string, class: string}
	 */
	protected static function get_button_attrs( array $attributes, bool $is_reverse_style = false ): array {
		return [
			'style' => self::get_button_style( $attributes, $is_reverse_style ),
			'class' => self::get_button_class( $attributes, $is_reverse_style ),
		];
	}

	/**
	 * Get the raw class list for a button.
	 *
	 * @param array $attributes Block attributes.
	 * @param bool  $is_reverse_style Reverse background/foreground colors.
	 * @return string
	 */
	private static function get_button_class( array $attributes, bool $is_reverse_style ): string {
		if ( ! Newspack_Blocks::donate_button_uses_site_style( $attributes ) ) {
			if ( $is_reverse_style && Newspack_Blocks::donate_outline_fades_in_dark( $attributes['buttonColor'] ) ) {
				self::add_dark_outline_style();
				return self::DARK_OUTLINE_CLASS;
			}
			return '';
		}
		return $is_reverse_style ? 'wp-element-button wpbnbd__tiers__outline' : 'wp-element-button';
	}

	/**
	 * Print, once, the dark rule that gives a faint outline button the page's text color.
	 */
	private static function add_dark_outline_style(): void {
		static $added = false;
		if ( $added ) {
			return;
		}
		$added = true;
		\wp_add_inline_style(
			'newspack-blocks-donate',
			\Newspack\Dark_Mode::scope_css(
				'border-color: var(--newspack-ui-color-text) !important; color: var(--newspack-ui-color-text) !important;',
				' .' . self::DARK_OUTLINE_CLASS . ':not(.newspack-keep-light *)'
			)
		);
	}

	/**
	 * Print the style and class attributes for a button.
	 *
	 * @param array $button_attrs Values from get_button_attrs().
	 */
	protected static function print_button_attrs( array $button_attrs ): void {
		if ( '' !== $button_attrs['style'] ) {
			echo ' style="' . esc_attr( $button_attrs['style'] ) . '"';
		}
		if ( '' !== $button_attrs['class'] ) {
			echo ' class="' . esc_attr( $button_attrs['class'] ) . '"';
		}
	}

	/**
	 * Render hidden form inputs.
	 *
	 * @param array $attributes The block attributes.
	 */
	protected static function render_hidden_form_inputs( $attributes ) {
		ob_start();
		/**
		 * Action to add custom fields before the form fields of the donation block.
		 */
		do_action( 'newspack_blocks_donate_before_form_fields' );

		$currency = function_exists( 'get_woocommerce_currency' ) ? \get_woocommerce_currency() : 'USD';

		$donate_child_ids = [];
		if ( method_exists( 'Newspack\Donations', 'get_donation_product' ) ) {
			$donate_child_ids['year']  = Newspack\Donations::get_donation_product( 'year' );
			$donate_child_ids['month'] = Newspack\Donations::get_donation_product( 'month' );
			$donate_child_ids['once']  = Newspack\Donations::get_donation_product( 'once' );
		}
		// Core's referer field, with square brackets encoded so the later content filters
		// keep the address as plain text. The browser decodes them on submit.
		$referer = str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], esc_url( remove_query_arg( '_wp_http_referer' ) ) );
		?>
			<input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr( $referer ); ?>" />
			<input type='hidden' name='newspack_donate' value='1' />
			<input type='hidden' name='donation_currency' value='<?php echo esc_attr( $currency ); ?>' />
			<input type='hidden' name='frequency_ids' value='<?php echo esc_attr( wp_json_encode( $donate_child_ids ) ); ?>' />
		<?php

		if ( ! \Newspack_Blocks\Modal_Checkout::has_unsupported_payment_gateway() ) {
			foreach ( [ [ 'afterSuccessBehavior', 'after_success_behavior' ], [ 'afterSuccessButtonLabel', 'after_success_button_label' ], [ 'afterSuccessURL', 'after_success_url' ] ] as $attribute ) {
				$attribute_name = $attribute[0];
				$param_name     = $attribute[1];
				$value          = isset( $attributes[ $attribute_name ] ) ? $attributes[ $attribute_name ] : '';
				?>
					<input type='hidden' name='<?php echo esc_attr( $param_name ); ?>' value='<?php echo esc_attr( $value ); ?>' />
				<?php
			}

			// Vouched for here because this is the last point the destination is known to come
			// from the block's own settings rather than from the request.
			$after_success_url   = isset( $attributes['afterSuccessURL'] ) ? $attributes['afterSuccessURL'] : '';
			$after_success_token = $after_success_url ? \Newspack_Blocks\Modal_Checkout::get_after_success_token( $after_success_url ) : '';
			if ( $after_success_token ) {
				?>
					<input type='hidden' name='after_success_token' value='<?php echo esc_attr( $after_success_token ); ?>' />
				<?php
			}
		}
		return ob_get_clean();
	}

	/**
	 * Render the block HTML.
	 *
	 * @param array $attributes Block attributes.
	 */
	abstract public static function render( $attributes );
}
