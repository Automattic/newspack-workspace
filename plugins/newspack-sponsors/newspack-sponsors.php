<?php
/**
 * Plugin Name:     Newspack Sponsors
 * Plugin URI:      https://newspack.com
 * Description:     Add sponsors and sponsor info to posts. Allows special visual treatment for sponsored content.
 * Author:          Automattic
 * Author URI:      https://newspack.com
 * Text Domain:     newspack-sponsors
 * Domain Path:     /languages
 * Version:         2.2.5
 * Requires PHP:    8.1
 *
 * @package         Newspack_Sponsors
 */

defined( 'ABSPATH' ) || exit;

// Define NEWSPACK_SPONSORS_PLUGIN_FILE.
if ( ! defined( 'NEWSPACK_SPONSORS_PLUGIN_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, defined immediately below.
	define( 'NEWSPACK_SPONSORS_PLUGIN_FILE', plugin_dir_path( __FILE__ ) );
	define( 'NEWSPACK_SPONSORS_URL', plugin_dir_url( __FILE__ ) );
}

// Include plugin resources.
require_once NEWSPACK_SPONSORS_PLUGIN_FILE . '/vendor/autoload.php';
require_once NEWSPACK_SPONSORS_PLUGIN_FILE . '/includes/class-core.php';
require_once NEWSPACK_SPONSORS_PLUGIN_FILE . '/includes/class-settings.php';
require_once NEWSPACK_SPONSORS_PLUGIN_FILE . '/includes/class-editor.php';
require_once NEWSPACK_SPONSORS_PLUGIN_FILE . '/includes/theme-helpers.php';
require_once NEWSPACK_SPONSORS_PLUGIN_FILE . '/includes/class-byline.php';
require_once NEWSPACK_SPONSORS_PLUGIN_FILE . '/includes/class-body-links.php';
