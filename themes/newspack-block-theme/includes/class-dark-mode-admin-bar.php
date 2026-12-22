<?php
/**
 * Newspack Block Theme dark mode switch in the admin bar.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Lets people who edit the site look at its other version.
 *
 * The switch changes what this browser shows and nothing on the site.
 */
final class Dark_Mode_Admin_Bar {
	const NODE = 'newspack-dark-mode';

	/**
	 * Initializer.
	 */
	public static function init(): void {
		// Just before the user's name, which core adds at 9991.
		\add_action( 'admin_bar_menu', [ __CLASS__, 'add_switch' ], 9990 );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 30 );
	}

	/**
	 * Whether this request shows the switch.
	 *
	 * @return bool
	 */
	private static function is_shown(): bool {
		return ! \is_admin() && \is_admin_bar_showing() && \current_user_can( 'edit_posts' ) && Dark_Mode::is_enabled();
	}

	/**
	 * Add the switch.
	 *
	 * PHP does not know the scheme, so both icons and both labels are printed and CSS shows one pair.
	 * The class names the version on screen. The icon and label name the one a click switches to, like
	 * the Simple style of the Light and Dark Switch block.
	 *
	 * @param \WP_Admin_Bar $admin_bar The admin bar.
	 */
	public static function add_switch( \WP_Admin_Bar $admin_bar ): void {
		if ( ! self::is_shown() ) {
			return;
		}

		$icon  = '<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"><path d="%s"/></svg>';
		$sun   = sprintf( $icon, 'M3 12H6M18 12H21M5.63957 5.63751L7.76089 7.75883M16.2462 16.2441L18.3675 18.3654M12.005 3.005V6.005M12.005 18.005V21.005M18.3675 5.64459L16.2462 7.76591M7.76088 16.2512L5.63956 18.3725M15.25 12C15.25 13.7949 13.7949 15.25 12 15.25C10.2051 15.25 8.75 13.7949 8.75 12C8.75 10.2051 10.2051 8.75 12 8.75C13.7949 8.75 15.25 10.2051 15.25 12Z' );
		$moon  = sprintf( $icon, 'M12 5.75A6.25 6.25 0 1 0 18.25 12A4.4194 4.4194 0 0 1 12 5.75Z' );
		$label = '<span class="newspack-dark-mode-switch__%1$s">%2$s<span class="screen-reader-text">%3$s</span></span>';

		$admin_bar->add_node(
			[
				'id'     => self::NODE,
				'parent' => 'top-secondary',
				'title'  => '<button type="button" class="newspack-dark-mode-switch">'
					. sprintf( $label, 'light', $moon, \esc_html__( 'Show the dark version of this site', 'newspack-block-theme' ) )
					. sprintf( $label, 'dark', $sun, \esc_html__( 'Show the light version of this site', 'newspack-block-theme' ) )
					. '</button>',
			]
		);
	}

	/**
	 * Style the switch and make it work.
	 */
	public static function enqueue_assets(): void {
		if ( ! self::is_shown() ) {
			return;
		}

		$css = <<<'CSS'
#wpadminbar #wp-admin-bar-newspack-dark-mode > .ab-item { padding: 0; }
#wpadminbar .newspack-dark-mode-switch { all: unset; box-sizing: border-box; color: inherit; cursor: pointer; display: block; height: 32px; padding: 4px 6px; }
#wpadminbar .newspack-dark-mode-switch:is(:hover, :focus-visible) { color: #72aee6; }
#wpadminbar .newspack-dark-mode-switch:focus-visible { outline: 2px solid currentcolor; outline-offset: -3px; }
#wpadminbar .newspack-dark-mode-switch svg { display: block; }
#wpadminbar .newspack-dark-mode-switch__dark { display: none; }
@media screen and (max-width: 782px) {
	#wpadminbar li#wp-admin-bar-newspack-dark-mode { display: block; }
	#wpadminbar .newspack-dark-mode-switch { height: 46px; padding: 7px 10px; width: 52px; }
	#wpadminbar .newspack-dark-mode-switch svg { height: 32px; width: 32px; }
}
CSS;

		\wp_add_inline_style(
			'admin-bar',
			$css . "\n"
			. Dark_Mode::scope_css( 'display: none;', ' #wpadminbar .newspack-dark-mode-switch__light' )
			. Dark_Mode::scope_css( 'display: inline;', ' #wpadminbar .newspack-dark-mode-switch__dark' )
		);

		$script = <<<'JS'
document.addEventListener( 'click', function ( event ) {
	if ( event.target.closest( '.newspack-dark-mode-switch' ) ) {
		window.newspackDarkMode.set( window.newspackDarkMode.get() === 'dark' ? 'light' : 'dark' );
	}
} );
JS;
		\wp_add_inline_script( 'admin-bar', $script );
	}
}

Dark_Mode_Admin_Bar::init();
