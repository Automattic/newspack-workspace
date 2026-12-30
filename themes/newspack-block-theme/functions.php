<?php
/**
 * Newspack Block Theme functions and definitions
 * Version: 1.34.1
 *
 * @link https://developer.wordpress.org/themes/basics/theme-functions/
 *
 * @package Newspack Block Theme
 */

defined( 'ABSPATH' ) || exit;

// Define NEWSPACK_BLOCK_THEME_FILE.
if ( ! defined( 'NEWSPACK_BLOCK_THEME_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, defined immediately below.
	define( 'NEWSPACK_BLOCK_THEME_FILE', __FILE__ );
	define( 'NEWSPACK_BLOCK_THEME_FILE_PATH', plugin_dir_path( NEWSPACK_BLOCK_THEME_FILE ) );
	define( 'NEWSPACK_BLOCK_THEME_URL', plugin_dir_url( NEWSPACK_BLOCK_THEME_FILE ) );
	define( 'NEWSPACK_BLOCK_THEME_VERSION', '1.34.1' );
}


// Include theme resources.
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-core.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-contrast.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-focus-color.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-field-styles.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-button-states.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-status-colors.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-elevation.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-button-hover-guard.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-outline-button-guard.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-columns-grid.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-dark-palette.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-block-dark-colors.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-dark-mode.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-dark-mode-admin-bar.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/blocks/index.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-archive-loop.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-archive-prompts.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-patterns.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-jetpack.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-woocommerce.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-shop.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-checkout.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-newspack-newsletters.php';
require_once NEWSPACK_BLOCK_THEME_FILE_PATH . '/includes/class-template-picker.php';
