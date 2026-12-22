<?php
/**
 * WooCommerce Content Gate metering countdown banner.
 *
 * @package Newspack
 */

namespace Newspack;

/**
 * WooCommerce Content Gate metering countdown banner class.
 */
class Metering_Countdown {

	/**
	 * Option prefix. Each audience's settings are at `<prefix><audience>_<key>`. A bare
	 * `<prefix><key>` holds one setting for both audiences, and stands in for an audience
	 * that has not saved its own.
	 */
	const OPTION_PREFIX = 'np_countdown_banner_';

	/**
	 * Whether the countdown banner is enabled.
	 *
	 * @var bool
	 */
	private static $is_enabled = null;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'wp_footer', [ __CLASS__, 'print_cta' ] );
		add_filter( 'body_class', [ __CLASS__, 'filter_body_class' ] );
		add_filter( 'newspack_ads_placement_data', [ __CLASS__, 'filter_ads_placement_data' ], 10, 2 );
	}

	/**
	 * Get all settings with default values for the countdown banner.
	 *
	 * @return array Default countdown settings.
	 */
	public static function get_default_settings() {
		$primary_product = Subscriptions_Tiers::get_primary_subscription_tier_product();
		return [
			'enabled'           => false,
			'style'             => 'light',
			'cta_label'         => __( 'Subscribe now and get unlimited access.', 'newspack-plugin' ),
			'button_label'      => __( 'Subscribe now', 'newspack-plugin' ),
			'cta_type'          => 'product',
			'cta_product_id'    => $primary_product ? $primary_product->get_id() : 0,
			'cta_url'           => '',
			'bg_color'          => '',
			'button_color'      => '',
			'text_color'        => '',
			'button_text_color' => '',
			'shadow'            => true,
		];
	}

	/**
	 * Get all settings for one audience's countdown banner.
	 *
	 * @param string      $audience One of Site_Meter::AUDIENCES.
	 * @param string|null $key Optional key to get a specific setting. If not provided, all settings will be returned.
	 *
	 * @return array|mixed Countdown banner settings, or a specific setting if a key is provided.
	 */
	public static function get_settings( string $audience, ?string $key = null ): mixed {
		$settings = self::get_default_settings();
		if ( $key && isset( $settings[ $key ] ) ) {
			return self::read_setting( $audience, $key, $settings[ $key ] );
		}
		foreach ( $settings as $key => $value ) {
			$settings[ $key ] = self::read_setting( $audience, $key, $value );
		}
		return $settings;
	}

	/**
	 * Get every audience's countdown banner settings.
	 *
	 * @return array{anonymous: array, registered: array} Settings keyed by audience.
	 */
	public static function get_settings_by_audience(): array {
		return [
			Site_Meter::AUDIENCE_ANONYMOUS  => self::get_settings( Site_Meter::AUDIENCE_ANONYMOUS ),
			Site_Meter::AUDIENCE_REGISTERED => self::get_settings( Site_Meter::AUDIENCE_REGISTERED ),
		];
	}

	/**
	 * Read one audience's setting, falling back to the one saved for both audiences.
	 *
	 * @param string $audience      One of Site_Meter::AUDIENCES.
	 * @param string $key           The setting key.
	 * @param mixed  $default_value The setting's default.
	 *
	 * @return mixed The sanitized setting value.
	 */
	private static function read_setting( string $audience, string $key, mixed $default_value ): mixed {
		$shared_value = get_option( self::OPTION_PREFIX . $key, $default_value );
		return self::sanitize_setting( $key, get_option( self::OPTION_PREFIX . $audience . '_' . $key, $shared_value ) );
	}

	/**
	 * Sanitize a setting.
	 *
	 * @param string $key The setting key.
	 * @param mixed  $value The setting value.
	 *
	 * @return mixed The sanitized setting value or WP_Error if setting key is invalid.
	 */
	public static function sanitize_setting( $key, $value ) {
		$default_settings = self::get_default_settings();
		if ( ! isset( $default_settings[ $key ] ) ) {
			// translators: %s is the setting key.
			return new \WP_Error( 'newspack_countdown_banner_invalid_setting', sprintf( __( 'Invalid setting key: %s.', 'newspack-plugin' ), $key ) );
		}
		if ( $key === 'style' ) {
			return Content_Banner_Style::sanitize_style( $value );
		}
		if ( in_array( $key, [ 'bg_color', 'button_color', 'text_color', 'button_text_color' ], true ) ) {
			return Content_Banner_Style::sanitize_color( $value );
		}
		if ( $key === 'shadow' ) {
			return (int) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
		}
		if ( $key === 'cta_type' && ! in_array( $value, [ 'product', 'url', 'signin' ], true ) ) {
			return $default_settings[ $key ];
		}
		if ( $key === 'cta_product_id' && ! is_numeric( $value ) ) {
			return $default_settings[ $key ];
		}
		if ( $key === 'cta_url' ) {
			return sanitize_url( $value );
		}
		if ( is_bool( $default_settings[ $key ] ) || is_numeric( $default_settings[ $key ] ) ) {
			return (int) $value;
		}
		return sanitize_text_field( $value );
	}

	/**
	 * Update settings for one audience's countdown banner.
	 *
	 * @param string $audience One of Site_Meter::AUDIENCES.
	 * @param array  $settings New countdown settings.
	 *
	 * @return array|\WP_Error Updated countdown settings or error if update fails.
	 */
	public static function update_settings( string $audience, array $settings ): array|\WP_Error {
		$current_settings = self::get_settings( $audience );
		foreach ( $settings as $key => $value ) {
			if ( ! isset( $current_settings[ $key ] ) ) {
				continue;
			}
			$sanitized = self::sanitize_setting( $key, $value );
			if ( is_wp_error( $sanitized ) ) {
				return $sanitized;
			}
			if ( $sanitized === $current_settings[ $key ] ) {
				continue;
			}
			$updated = update_option( self::OPTION_PREFIX . $audience . '_' . $key, $sanitized );
			if ( ! $updated ) {
				return new \WP_Error( 'newspack_countdown_banner_update_failed', __( 'Failed to update countdown banner settings.', 'newspack-plugin' ) );
			}
			$current_settings[ $key ] = $sanitized;
		}
		return $current_settings;
	}

	/**
	 * Whether the countdown banner should be displayed.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( is_bool( self::$is_enabled ) ) {
			return self::$is_enabled;
		}
		// Only when singular and if enabled in the settings for this reader's audience.
		self::$is_enabled = ! is_admin() && is_singular() && self::get_settings( self::get_current_audience(), 'enabled' );
		if ( false === self::$is_enabled ) {
			return self::$is_enabled;
		}

		// In customizer preview.
		if ( self::$is_enabled && is_customize_preview() ) {
			return self::$is_enabled;
		}

		// In the frontend only when the post is metered.
		if ( ! Metering::is_metering() || ! Content_Gate::is_post_restricted() ) {
			self::$is_enabled = false;
			return self::$is_enabled;
		}

		return self::$is_enabled;
	}

	/**
	 * The audience whose banner the current reader gets.
	 *
	 * @return string One of Site_Meter::AUDIENCES.
	 */
	private static function get_current_audience(): string {
		return Metering::get_current_audience( Content_Gate::get_gate_post_id() );
	}

	/**
	 * Print the subscribe button.
	 */
	public static function print_subscribe_button() {
		$settings     = self::get_settings( self::get_current_audience() );
		$button_label = $settings['button_label'];
		$button_class = Content_Banner_Style::get_button_class( Content_Banner_Style::get_render_style( $settings['style'] ) );
		$cta_type     = $settings['cta_type'];

		// Opening the sign-in modal needs no checkout, only the modal on the page and a signed-out reader.
		if ( $cta_type === 'signin' ) {
			if ( ! \is_user_logged_in() && Reader_Activation::should_render_auth_modal() ) {
				?>
				<a href="#register_modal" class="newspack-ui__button <?php echo esc_attr( $button_class ); ?>"><?php echo esc_html( $button_label ); ?></a>
				<?php
			}
			return;
		}

		if ( ! class_exists( 'Newspack_Blocks' ) || ! class_exists( 'Newspack_Blocks\Modal_Checkout' ) || ! class_exists( 'Newspack_Blocks\Modal_Checkout\Checkout_Data' ) || ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		if ( $cta_type === 'url' ) {
			$cta_url = $settings['cta_url'];
			if ( $cta_url ) {
				?>
				<a href="<?php echo esc_url( $cta_url ); ?>" class="newspack-ui__button <?php echo esc_attr( $button_class ); ?>"><?php echo esc_html( $button_label ); ?></a>
				<?php
				return;
			}
		}

		// If CTA type is 'product', try a modal checkout using the primary subscription tier product.
		if ( $cta_type === 'product' ) {
			$product_id = $settings['cta_product_id'];
			$product    = function_exists( 'wc_get_product' ) ? \wc_get_product( $product_id ) : null;
			if ( ! $product ) {
				return;
			}
			echo Content_Gate::get_modal_checkout_button( $product, (string) $button_label, 'newspack-ui__button ' . $button_class ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Print the countdown banner.
	 *
	 * @return void
	 */
	public static function print_cta() {
		if ( ! self::is_enabled() ) {
			return;
		}
		$audience     = self::get_current_audience();
		$settings     = self::get_settings( $audience );
		$style        = Content_Banner_Style::get_render_style( $settings['style'] );
		$inline_style = Content_Banner_Style::get_inline_style( $style, $settings['bg_color'], $settings['button_color'], $settings['text_color'], $settings['button_text_color'], $settings['style'] );
		$classes      = array_filter(
			[
				sprintf( 'is-style-%s', $style ),
				Content_Banner_Style::get_shadow_class( $style, (bool) $settings['shadow'], $settings['style'] ),
			]
		);
		$total_views = Metering::get_total_metered_views( \is_user_logged_in() );
		if ( false === $total_views ) {
			return;
		}
		$views = min( Metering::get_current_user_metered_views(), $total_views );
		if ( $views === 0 || Metering::is_frontend_metering() ) {
			$classes[] = 'newspack-countdown-banner__cta--hidden';
		}
		?>
		<div class="newspack-ui">
			<div class="banner newspack-countdown-banner__cta <?php echo esc_attr( implode( ' ', $classes ) ); ?>"<?php echo $inline_style ? ' style="' . esc_attr( $inline_style ) . '"' : ''; ?>>
				<div class="wrapper newspack-countdown-banner__cta__content">
					<div class="newspack-countdown-banner__cta__content__wrapper">
						<span class="newspack-countdown-banner__cta__content__countdown newspack-ui__font--s">
							<strong>
							<?php
								echo wp_kses_post(
									/**
									 * Filter the countdown message that shows how many metered articles the user has viewed.
									 * Sanitized via wp_kses_post, so basic HTML is allowed.
									 *
									 * @param string $message The countdown message HTML string.
									 * @param int $views The current number of metered views.
									 * @param int $total_views The total number of allowed views per period.
									 * @param string $metering_period The metering period.
									 * @param string $audience Whose banner this is: 'anonymous' for the signed-out one, 'registered' for the signed-in one.
									 * @return string The filtered countdown message HTML string.
									 */
									apply_filters(
										'newspack_countdown_banner_countdown_message',
										sprintf(
											/* translators: 1: current number of metered views, 2: total metered views, 3: the metering period. */
											__( '<span class="newspack-countdown-banner__views">%1$d</span>/<span class="newspack-countdown-banner__total_views">%2$d</span> free articles this %3$s', 'newspack-plugin' ),
											$views,
											$total_views,
											Metering::get_period_label( Metering::get_metering_period() )
										),
										$views,
										$total_views,
										Metering::get_metering_period(),
										$audience
									)
								);
							?>
							</strong>
						</span>
						<span class="newspack-countdown-banner__cta__content__message newspack-ui__font--xs">
							<?php echo esc_html( $settings['cta_label'] ); ?>
							<?php // A button that opens the sign-in modal makes the link a second way to the same form. ?>
							<?php if ( ! \is_user_logged_in() && 'signin' !== $settings['cta_type'] ) : ?>
								<a href="#signin_modal"><?php echo esc_html( __( 'Sign in or register', 'newspack-plugin' ) ); ?></a>.
							<?php endif; ?>
						</span>
					</div>
					<?php self::print_subscribe_button(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Filter the body class.
	 *
	 * @param array $classes The body classes.
	 *
	 * @return array The filtered body classes.
	 */
	public static function filter_body_class( $classes ) {
		if ( self::is_enabled() ) {
			$classes[] = 'newspack-has-countdown-banner';
		}
		return $classes;
	}

	/**
	 * Disable the sticky footer ad placement when rendering the countdown banner.
	 *
	 * @param array  $data          The ads placement data.
	 * @param string $placement_key The placement key.
	 *
	 * @return array The filtered ads placement data.
	 */
	public static function filter_ads_placement_data( $data, $placement_key ) {
		if ( ! self::is_enabled() ) {
			return $data;
		}
		if ( $placement_key === 'sticky' ) {
			$data['enabled'] = false;
		}
		return $data;
	}
}
Metering_Countdown::init();
