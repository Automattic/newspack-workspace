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
	 *
	 * @param \WP_Admin_Bar $admin_bar The admin bar.
	 */
	public static function add_switch( \WP_Admin_Bar $admin_bar ): void {
		if ( ! self::is_shown() ) {
			return;
		}

		$icon  = '<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">%s</svg>';
		$sun   = sprintf( $icon, '<circle cx="12" cy="12" r="4"/><path d="M12 3v1.5M12 19.5V21M3 12h1.5M19.5 12H21M5.6 5.6l1.1 1.1M17.3 17.3l1.1 1.1M5.6 18.4l1.1-1.1M17.3 6.7l1.1-1.1"/>' );
		$moon  = sprintf( $icon, '<path d="M19.5 14.2A8 8 0 0 1 9.8 4.5a8 8 0 1 0 9.7 9.7Z"/>' );
		$label = '<span class="newspack-dark-mode-switch__%1$s">%2$s<span class="screen-reader-text">%3$s</span></span>';

		$admin_bar->add_node(
			[
				'id'     => self::NODE,
				'parent' => 'top-secondary',
				'title'  => '<button type="button" class="newspack-dark-mode-switch">'
					. sprintf( $label, 'light', $sun, \esc_html__( 'Show the dark version of this site', 'newspack-block-theme' ) )
					. sprintf( $label, 'dark', $moon, \esc_html__( 'Show the light version of this site', 'newspack-block-theme' ) )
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
#wpadminbar .newspack-dark-mode-switch { all: unset; box-sizing: border-box; color: inherit; cursor: pointer; display: block; height: 32px; padding: 6px 8px; }
#wpadminbar .newspack-dark-mode-switch:is(:hover, :focus-visible) { color: #72aee6; }
#wpadminbar .newspack-dark-mode-switch:focus-visible { outline: 2px solid currentcolor; outline-offset: -3px; }
#wpadminbar .newspack-dark-mode-switch svg { display: block; }
#wpadminbar .newspack-dark-mode-switch__dark { display: none; }
@media screen and (max-width: 782px) {
	#wpadminbar li#wp-admin-bar-newspack-dark-mode { display: block; }
	#wpadminbar .newspack-dark-mode-switch { height: 46px; padding: 10px 13px; width: 52px; }
	#wpadminbar .newspack-dark-mode-switch svg { height: 26px; width: 26px; }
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
