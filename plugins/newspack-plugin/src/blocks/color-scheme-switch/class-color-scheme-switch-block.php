<?php
/**
 * Light and Dark Switch Block.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Color_Scheme_Switch;

use Newspack\Dark_Mode;
use Newspack\Newspack_UI;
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
	 * @return string `simple`, `toggle` or `day-night`.
	 */
	private static function get_style( array $attributes ): string {
		$classes = explode( ' ', (string) ( $attributes['className'] ?? '' ) );
		foreach ( [ 'toggle', 'day-night' ] as $style ) {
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
			} elseif ( 'day-night' === $style ) {
				self::render_day_night();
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
	 * A switch labeled "Dark mode", on when the dark version is on screen.
	 *
	 * @return void
	 */
	private static function render_toggle() {
		Newspack_UI::print_switch( self::get_switch_args() );
	}

	/**
	 * A switch with no visible label: a sun when off, a moon when on.
	 *
	 * @return void
	 */
	private static function render_day_night() {
		Newspack_UI::print_switch(
			array_merge(
				self::get_switch_args(),
				[
					'hide_label' => true,
					'icon_off'   => 'shadow',
					'icon_on'    => 'moon',
				]
			)
		);
	}

	/**
	 * What the two switch styles share.
	 *
	 * @return array Arguments for Newspack_UI::get_switch().
	 */
	private static function get_switch_args(): array {
		return [
			'label' => __( 'Dark mode', 'newspack-plugin' ),
			'class' => 'newspack-ui__switch--inherit-color newspack-color-scheme-switch__toggle',
		];
	}
}

Color_Scheme_Switch_Block::init();
