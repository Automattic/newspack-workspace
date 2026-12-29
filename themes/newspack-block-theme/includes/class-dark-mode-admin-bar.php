<?php
/**
 * Newspack Block Theme color scheme menu in the admin bar.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Lets people who edit the site look at its other version.
 *
 * The menu changes what this browser shows and nothing on the site.
 */
final class Dark_Mode_Admin_Bar {
	const NODE = 'newspack-dark-mode';

	/**
	 * Initializer.
	 */
	public static function init(): void {
		// Just before the user's name, which core adds at 9991.
		\add_action( 'admin_bar_menu', [ __CLASS__, 'add_menu' ], 9990 );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 30 );
	}

	/**
	 * Whether this request shows the menu.
	 *
	 * @return bool
	 */
	private static function is_shown(): bool {
		return ! \is_admin() && \is_admin_bar_showing() && \current_user_can( 'edit_posts' ) && Dark_Mode::is_enabled();
	}

	/**
	 * Add the menu.
	 *
	 * PHP does not know the scheme, so both icons and both checks are printed and CSS shows the ones
	 * for the version on screen. The top item is a link because core's script keeps aria-expanded
	 * only on links.
	 *
	 * @param \WP_Admin_Bar $admin_bar The admin bar.
	 */
	public static function add_menu( \WP_Admin_Bar $admin_bar ): void {
		if ( ! self::is_shown() ) {
			return;
		}

		$icon  = '<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"><path d="%s"/></svg>';
		$sun   = sprintf( $icon, 'M3 12H6M18 12H21M5.63957 5.63751L7.76089 7.75883M16.2462 16.2441L18.3675 18.3654M12.005 3.005V6.005M12.005 18.005V21.005M18.3675 5.64459L16.2462 7.76591M7.76088 16.2512L5.63956 18.3725M15.25 12C15.25 13.7949 13.7949 15.25 12 15.25C10.2051 15.25 8.75 13.7949 8.75 12C8.75 10.2051 10.2051 8.75 12 8.75C13.7949 8.75 15.25 10.2051 15.25 12Z' );
		$moon  = sprintf( $icon, 'M12 5.75A6.25 6.25 0 1 0 18.25 12A4.4194 4.4194 0 0 1 12 5.75Z' );
		$check = '<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><path d="M16.5 7.5 10 13.9l-2.5-2.4-1 1 3.5 3.6 7.5-7.6z"/></svg>';
		$name  = \__( 'Color scheme', 'newspack-block-theme' );

		$admin_bar->add_node(
			[
				'id'     => self::NODE,
				'parent' => 'top-secondary',
				'href'   => '#',
				'title'  => '<span class="newspack-dark-mode__light">' . $sun . '</span>'
					. '<span class="newspack-dark-mode__dark">' . $moon . '</span>'
					. '<span class="screen-reader-text">' . \esc_html( $name ) . '</span>',
				'meta'   => [ 'menu_title' => $name ],
			]
		);

		$choices = [
			'light' => \__( 'Light', 'newspack-block-theme' ),
			'dark'  => \__( 'Dark', 'newspack-block-theme' ),
		];
		foreach ( $choices as $scheme => $label ) {
			$admin_bar->add_node(
				[
					'id'     => self::NODE . '-' . $scheme,
					'parent' => self::NODE,
					'title'  => \esc_html( $label ) . '<span class="newspack-dark-mode__check-' . $scheme . '">' . $check . '</span>',
					'meta'   => [
						'class'    => 'newspack-dark-mode__choice',
						'tabindex' => 0,
					],
				]
			);
		}
	}

	/**
	 * Style the menu and make it work.
	 */
	public static function enqueue_assets(): void {
		if ( ! self::is_shown() ) {
			return;
		}

		$css = <<<'CSS'
#wpadminbar li#wp-admin-bar-newspack-dark-mode > .ab-item { box-sizing: border-box; height: 32px; padding: 4px 6px; }
#wpadminbar #wp-admin-bar-newspack-dark-mode svg { display: block; }
#wpadminbar .newspack-dark-mode__dark { display: none; }
#wpadminbar li.newspack-dark-mode__choice > .ab-item { align-items: center; cursor: pointer; display: flex; gap: 16px; justify-content: space-between; }
#wpadminbar .newspack-dark-mode__check-dark { visibility: hidden; }
@media screen and (max-width: 782px) {
	#wpadminbar li#wp-admin-bar-newspack-dark-mode { display: block; }
	#wpadminbar li#wp-admin-bar-newspack-dark-mode > .ab-item { height: 46px; padding: 7px 10px; width: 52px; }
	#wpadminbar #wp-admin-bar-newspack-dark-mode > .ab-item svg { height: 32px; width: 32px; }
}
@media screen and (max-width: 600px) {
	#wpadminbar li#wp-admin-bar-newspack-dark-mode { position: static; }
}
CSS;

		\wp_add_inline_style(
			'admin-bar',
			$css . "\n"
			. Dark_Mode::scope_css( 'display: none;', ' #wpadminbar .newspack-dark-mode__light' )
			. Dark_Mode::scope_css( 'display: inline;', ' #wpadminbar .newspack-dark-mode__dark' )
			. Dark_Mode::scope_css( 'visibility: hidden;', ' #wpadminbar .newspack-dark-mode__check-light' )
			. Dark_Mode::scope_css( 'visibility: visible;', ' #wpadminbar .newspack-dark-mode__check-dark' )
		);

		// Core prints every node as a menuitem, so the choices become radio items here.
		$script = <<<'JS'
( function () {
	var ID = 'wp-admin-bar-newspack-dark-mode';

	function init() {
		var menu = document.getElementById( ID );
		if ( ! menu || ! window.newspackDarkMode ) {
			return;
		}
		var toggle = menu.querySelector( '.ab-item' );
		var choices = menu.querySelectorAll( '.newspack-dark-mode__choice > .ab-item' );

		function schemeOf( choice ) {
			return choice.parentNode.id.slice( ID.length + 1 );
		}

		function update() {
			var scheme = window.newspackDarkMode.get();
			choices.forEach( function ( choice ) {
				choice.setAttribute( 'aria-checked', String( schemeOf( choice ) === scheme ) );
			} );
		}

		function choose( choice, byPointer ) {
			window.newspackDarkMode.set( schemeOf( choice ) );
			// A pointer leaves no focus ring behind. The keyboard goes back to what opened the menu.
			if ( byPointer ) {
				choice.blur();
			} else {
				toggle.focus();
			}
			menu.classList.remove( 'hover' );
			toggle.setAttribute( 'aria-expanded', 'false' );
		}

		// Core binds its own click toggle at the first touch on the bar.
		var touched = false;
		if ( 'ontouchstart' in window ) {
			document.getElementById( 'wpadminbar' ).addEventListener( 'touchstart', function () {
				touched = true;
			}, { passive: true } );
		}

		// Screen readers and voice control can click with no hover or Enter, which core does not open on.
		toggle.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			if ( touched || ( event.detail && menu.matches( ':hover' ) ) ) {
				return;
			}
			toggle.setAttribute( 'aria-expanded', String( menu.classList.toggle( 'hover' ) ) );
		} );
		choices.forEach( function ( choice ) {
			// Core wraps each item in its own group, which would split the pair.
			choice.parentNode.setAttribute( 'role', 'none' );
			choice.setAttribute( 'role', 'menuitemradio' );
			choice.addEventListener( 'click', function ( event ) {
				choose( choice, event.detail > 0 );
			} );
			choice.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Enter' || event.key === ' ' ) {
					event.preventDefault();
					choose( choice, false );
				}
			} );
		} );
		document.addEventListener( 'newspack-dark-mode-change', update );
		update();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
JS;
		\wp_add_inline_script( 'admin-bar', $script );
	}
}

Dark_Mode_Admin_Bar::init();
