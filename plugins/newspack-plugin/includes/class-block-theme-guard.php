<?php
/**
 * Keeps sites on the Newspack Block Theme from switching back to Newspack Theme.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Block_Theme_Guard class.
 */
class Block_Theme_Guard {

	const BLOCK_THEME_SLUG = 'newspack-block-theme';

	const CLASSIC_THEME_SLUG = 'newspack-theme';

	const ERROR_CODE = 'newspack_theme_switch_refused';

	const NOTICE_TRANSIENT = 'newspack_theme_guard_notice_';

	/**
	 * Set while a refused switch is in progress, so the options switch_theme() writes afterwards are held back too.
	 *
	 * @var bool
	 */
	private static $refusing = false;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_filter( 'pre_update_option_template', [ __CLASS__, 'guard_template' ], 10, 2 );
		add_filter( 'pre_update_option_stylesheet', [ __CLASS__, 'guard_stylesheet' ], 10, 2 );
		add_filter( 'pre_update_option_current_theme', [ __CLASS__, 'hold_back_while_refusing' ], 10, 2 );
		add_filter( 'pre_update_option_template_root', [ __CLASS__, 'hold_back_while_refusing' ], 10, 2 );
		add_filter( 'pre_update_option_stylesheet_root', [ __CLASS__, 'hold_back_while_refusing' ], 10, 2 );
		add_filter( 'pre_update_option_theme_switched', [ __CLASS__, 'hold_back_while_refusing' ], 10, 2 );
		add_action( 'switch_theme', [ __CLASS__, 'finish_refusal' ], 10, 2 );
		add_filter( 'pre_update_option_theme_switched_via_customizer', [ __CLASS__, 'hold_back_customizer_switch' ], 10, 2 );
		add_filter( 'wp_prepare_themes_for_js', [ __CLASS__, 'hide_classic_themes' ] );
		add_action( 'load-themes.php', [ __CLASS__, 'refuse_activation_request' ] );
		add_action( 'load-customize.php', [ __CLASS__, 'refuse_customize_request' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );
	}

	/**
	 * Whether the guard is in force.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return ! Newspack::is_debug_mode() && self::is_block_theme_active();
	}

	/**
	 * Whether the stored template is the block theme (or a child of it, which shares its template).
	 *
	 * @return bool
	 */
	private static function is_block_theme_active() {
		return self::BLOCK_THEME_SLUG === self::get_stored_option( 'template' );
	}

	/**
	 * Read an autoloaded option as stored, bypassing the preview filters the Customizer adds to `template` and `stylesheet` for a previewed theme.
	 *
	 * @param string $name Option name.
	 * @return mixed
	 */
	private static function get_stored_option( $name ) {
		$alloptions = wp_load_alloptions();
		return array_key_exists( $name, $alloptions ) ? maybe_unserialize( $alloptions[ $name ] ) : get_option( $name );
	}

	/**
	 * The message shown when a switch is refused.
	 *
	 * @return string
	 */
	public static function get_message() {
		return __( 'Newspack Theme can’t be activated on a site that uses Newspack Block Theme.', 'newspack-plugin' );
	}

	/**
	 * Whether a theme is Newspack Theme or one of its child themes.
	 *
	 * @param string $stylesheet Theme stylesheet (directory name).
	 * @return bool
	 */
	public static function is_classic_theme( $stylesheet ) {
		if ( ! is_string( $stylesheet ) || '' === $stylesheet ) {
			return false;
		}
		if ( in_array( $stylesheet, Theme_Manager::$theme_slugs, true ) ) {
			return true;
		}
		return self::CLASSIC_THEME_SLUG === wp_get_theme( $stylesheet )->get_template();
	}

	/**
	 * Whether switching to the given theme is refused right now.
	 *
	 * @param string $stylesheet Theme stylesheet (directory name).
	 * @return bool
	 */
	public static function is_switch_refused( $stylesheet ) {
		return self::is_active() && self::is_classic_theme( $stylesheet );
	}

	/**
	 * Refuse a change of the template option to Newspack Theme.
	 *
	 * @param mixed $value     New value.
	 * @param mixed $old_value Old value.
	 * @return mixed
	 */
	public static function guard_template( $value, $old_value ) {
		if ( self::is_switch_refused( $value ) ) {
			return self::refuse( $old_value );
		}
		self::$refusing = false;
		return $value;
	}

	/**
	 * Refuse a change of the stylesheet option to Newspack Theme or one of its children.
	 *
	 * @param mixed $value     New value.
	 * @param mixed $old_value Old value.
	 * @return mixed
	 */
	public static function guard_stylesheet( $value, $old_value ) {
		if ( self::is_switch_refused( $value ) ) {
			return self::refuse( $old_value );
		}
		return $value;
	}

	/**
	 * Keep the side-effect options of switch_theme() unchanged once a switch was refused.
	 *
	 * @param mixed $value     New value.
	 * @param mixed $old_value Old value.
	 * @return mixed
	 */
	public static function hold_back_while_refusing( $value, $old_value ) {
		return self::$refusing ? $old_value : $value;
	}

	/**
	 * Keep the Customizer's switch flag unset when no switch happened.
	 *
	 * @param mixed $value     New value.
	 * @param mixed $old_value Old value.
	 * @return mixed
	 */
	public static function hold_back_customizer_switch( $value, $old_value ) {
		return self::is_active() && empty( get_option( 'theme_switched' ) ) ? $old_value : $value;
	}

	/**
	 * Stop holding options back once switch_theme() has finished, and restore the autoload values it changed.
	 *
	 * @param string         $new_name  Name of the refused theme.
	 * @param \WP_Theme|null $new_theme The refused theme.
	 */
	public static function finish_refusal( $new_name = '', $new_theme = null ) {
		if ( ! self::$refusing ) {
			return;
		}
		self::$refusing = false;
		$autoload       = [ 'theme_mods_' . get_option( 'stylesheet' ) => 'yes' ];
		if ( $new_theme instanceof \WP_Theme ) {
			$autoload[ 'theme_mods_' . $new_theme->get_stylesheet() ] = 'no';
		}
		wp_set_option_autoload_values( $autoload );
	}

	/**
	 * Clear the refusal state.
	 */
	public static function reset() {
		self::$refusing = false;
	}

	/**
	 * Record the refusal and, under WP-CLI, stop with an error.
	 *
	 * @param mixed $old_value Value to keep.
	 * @return mixed
	 */
	private static function refuse( $old_value ) {
		self::$refusing = true;
		$message        = self::get_message();
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::error( $message );
		}
		if ( is_admin() && get_current_user_id() ) {
			set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		}
		return $old_value;
	}

	/**
	 * Remove Newspack Theme and its children from the Themes screen.
	 *
	 * @param array $themes Prepared themes, each with an `id` holding its stylesheet.
	 * @return array
	 */
	public static function hide_classic_themes( $themes ) {
		if ( ! self::is_active() || ! is_array( $themes ) ) {
			return $themes;
		}
		return array_filter(
			$themes,
			fn( $theme ) => ! self::is_classic_theme( (string) ( $theme['id'] ?? '' ) )
		);
	}

	/**
	 * Turn back an activation link for Newspack Theme before core processes it.
	 */
	public static function refuse_activation_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['action'], $_GET['stylesheet'] ) || 'activate' !== $_GET['action'] ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		self::redirect_if_refused( sanitize_text_field( wp_unslash( $_GET['stylesheet'] ) ) );
	}

	/**
	 * Turn back a Customizer preview of Newspack Theme, whose Activate button would switch to it.
	 *
	 * Mirrors how core resolves the theme: GET and POST are merged with POST winning, and `theme` is read before `customize_theme`.
	 */
	public static function refuse_customize_request() {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$input = array_merge( $_GET, $_POST );
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$theme = $input['theme'] ?? $input['customize_theme'] ?? null;
		if ( ! is_string( $theme ) ) {
			return;
		}
		self::redirect_if_refused( sanitize_text_field( wp_unslash( $theme ) ) );
	}

	/**
	 * Redirect to the Themes screen with the refusal notice when switching to the theme is refused.
	 *
	 * @param string $stylesheet Theme stylesheet (directory name).
	 */
	private static function redirect_if_refused( $stylesheet ) {
		if ( ! self::is_switch_refused( $stylesheet ) ) {
			return;
		}
		set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), self::get_message(), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'themes.php' ) );
		exit;
	}

	/**
	 * Show the refusal message once.
	 */
	public static function render_notice() {
		$key     = self::NOTICE_TRANSIENT . get_current_user_id();
		$message = get_transient( $key );
		if ( ! $message ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $message ) );
	}
}
Block_Theme_Guard::init();
