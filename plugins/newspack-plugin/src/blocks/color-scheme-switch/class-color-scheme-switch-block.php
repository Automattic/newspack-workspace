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
	 * The block style chosen in the editor.
	 *
	 * @param array $attributes Block attributes.
	 * @return string `simple`, `toggle` or `segmented`.
	 */
	private static function get_style( array $attributes ): string {
		$classes = explode( ' ', (string) ( $attributes['className'] ?? '' ) );
		foreach ( [ 'toggle', 'segmented' ] as $style ) {
			if ( in_array( 'is-style-' . $style, $classes, true ) ) {
				return $style;
			}
		}
		return 'simple';
	}

	/**
	 * Render the block.
	 *
	 * Pages are cached for every reader, so the markup can't say which scheme is on screen. It holds both
	 * states, the stylesheet shows the right one, and the script then sets the state for screen readers.
	 *
	 * @param array $attributes Block attributes.
	 * @return string Block HTML. Empty in feeds and emails, and when the page has no dark version.
	 */
	public static function render_block( array $attributes ): string {
		if ( ! Site_Logos::can_switch() ) {
			return '';
		}

		$style = self::get_style( $attributes );

		ob_start();
		?>
		<div <?php echo \get_block_wrapper_attributes( [ 'class' => 'newspack-color-scheme-switch' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php
			if ( 'toggle' === $style ) {
				self::render_toggle();
			} elseif ( 'segmented' === $style ) {
				self::render_segmented();
			} else {
				self::render_simple();
			}
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * One button that shows the icon of the scheme it switches to.
	 *
	 * @return void
	 */
	private static function render_simple() {
		$targets = [
			'light' => [
				'label' => __( 'Switch to light mode', 'newspack-plugin' ),
				'icon'  => 'shadow',
			],
			'dark'  => [
				'label' => __( 'Switch to dark mode', 'newspack-plugin' ),
				'icon'  => 'moon',
			],
		];
		?>
		<button type="button" class="newspack-color-scheme-switch__button">
			<?php foreach ( $targets as $scheme => $target ) : ?>
				<span class="newspack-color-scheme-switch__to-<?php echo \esc_attr( $scheme ); ?>">
					<?php Newspack_UI_Icons::print_svg( $target['icon'] ); ?>
					<span class="screen-reader-text"><?php echo \esc_html( $target['label'] ); ?></span>
				</span>
			<?php endforeach; ?>
		</button>
		<?php
	}

	/**
	 * A switch that is on when the dark version is on screen.
	 *
	 * @return void
	 */
	private static function render_toggle() {
		?>
		<button type="button" class="newspack-color-scheme-switch__toggle" role="switch" aria-checked="false">
			<span class="newspack-color-scheme-switch__track" aria-hidden="true"><span class="newspack-color-scheme-switch__thumb"></span></span>
			<span class="newspack-color-scheme-switch__label"><?php \esc_html_e( 'Dark mode', 'newspack-plugin' ); ?></span>
		</button>
		<?php
	}

	/**
	 * Newspack UI's segmented control, with a radio button per scheme.
	 *
	 * @return void
	 */
	private static function render_segmented() {
		$name    = \wp_unique_id( 'newspack-color-scheme-switch-' );
		$options = [
			'light' => [
				'label' => __( 'Light', 'newspack-plugin' ),
				'icon'  => 'shadow',
			],
			'dark'  => [
				'label' => __( 'Dark', 'newspack-plugin' ),
				'icon'  => 'moon',
			],
		];
		?>
		<div class="newspack-ui newspack-ui__segmented-control__tabs newspack-color-scheme-switch__options" role="radiogroup" aria-label="<?php \esc_attr_e( 'Appearance', 'newspack-plugin' ); ?>">
			<?php foreach ( $options as $scheme => $option ) : ?>
				<label class="newspack-ui__button newspack-ui__button--small newspack-color-scheme-switch__option newspack-color-scheme-switch__option--<?php echo \esc_attr( $scheme ); ?>">
					<input type="radio" name="<?php echo \esc_attr( $name ); ?>" value="<?php echo \esc_attr( $scheme ); ?>" autocomplete="off" />
					<?php Newspack_UI_Icons::print_svg( $option['icon'] ); ?>
					<span><?php echo \esc_html( $option['label'] ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
		<?php
	}
}

Color_Scheme_Switch_Block::init();
