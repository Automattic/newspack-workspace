<?php
/**
 * Light and Dark Switch Block.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Color_Scheme_Switch;

use Newspack\Dark_Mode;
use Newspack\Newspack_UI_Icons;
use Newspack\Site_Logos;

defined( 'ABSPATH' ) || exit;

/**
 * Light and Dark Switch Block.
 */
final class Color_Scheme_Switch_Block {
	/**
	 * Initialize the block.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_block' ] );
	}

	/**
	 * Register the block, on a theme that has a dark mode.
	 *
	 * @return void
	 */
	public static function register_block() {
		if ( ! Dark_Mode::is_supported() ) {
			return;
		}
		\register_block_type_from_metadata(
			__DIR__ . '/block.json',
			[
				'render_callback' => [ __CLASS__, 'render_block' ],
			]
		);
	}

	/**
	 * Render the block.
	 *
	 * Pages are cached for every reader, so the markup leaves both options unchecked. The stylesheet shows
	 * which one is on screen, and the script checks it.
	 *
	 * @param array $attributes Block attributes.
	 * @return string Block HTML. Empty in feeds and emails, and when the page has no dark version.
	 */
	public static function render_block( array $attributes ): string {
		if ( ! Site_Logos::can_switch() ) {
			return '';
		}

		$is_icon_only = in_array( 'is-style-icon-only', explode( ' ', (string) ( $attributes['className'] ?? '' ) ), true );
		$label_class  = 'newspack-color-scheme-switch__label' . ( $is_icon_only ? ' screen-reader-text' : '' );
		$name         = \wp_unique_id( 'newspack-color-scheme-switch-' );
		$options      = [
			'light' => [
				'label' => __( 'Light', 'newspack-plugin' ),
				'icon'  => 'shadow',
			],
			'dark'  => [
				'label' => __( 'Dark', 'newspack-plugin' ),
				'icon'  => 'moon',
			],
		];

		ob_start();
		?>
		<div <?php echo \get_block_wrapper_attributes( [ 'class' => 'newspack-color-scheme-switch' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<div class="newspack-color-scheme-switch__options" role="radiogroup" aria-label="<?php \esc_attr_e( 'Appearance', 'newspack-plugin' ); ?>">
				<?php foreach ( $options as $scheme => $option ) : ?>
					<label class="newspack-color-scheme-switch__option newspack-color-scheme-switch__option--<?php echo \esc_attr( $scheme ); ?>">
						<input type="radio" name="<?php echo \esc_attr( $name ); ?>" value="<?php echo \esc_attr( $scheme ); ?>" autocomplete="off" />
						<?php Newspack_UI_Icons::print_svg( $option['icon'] ); ?>
						<span class="<?php echo \esc_attr( $label_class ); ?>"><?php echo \esc_html( $option['label'] ); ?></span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}

Color_Scheme_Switch_Block::init();
