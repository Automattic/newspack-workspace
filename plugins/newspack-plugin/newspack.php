<?php
/**
 * Plugin Name: Newspack
 * Description: An advanced open-source publishing and revenue-generating platform for news organizations.
 * Version: 6.61.2
 * Requires PHP: 8.1
 * Author: Automattic
 * Author URI: https://newspack.com/
 * License: GPL2
 * Text Domain: newspack-plugin
 * Domain Path: /languages/
 *
 * @package         Newspack_Plugin
 */

defined( 'ABSPATH' ) || exit;

// No-op touch to trigger the E2E release gate for a first end-to-end run (Part of NPPM-2919). Revert before merge.

define( 'NEWSPACK_PLUGIN_VERSION', '6.61.2' );

// Path to the main Newspack plugin file.
if ( ! defined( 'NEWSPACK_PLUGIN_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, defined immediately below.
	define( 'NEWSPACK_PLUGIN_FILE', __FILE__ );
}

// Base directory name for the Newspack plugin.
if ( ! defined( 'NEWSPACK_PLUGIN_BASEDIR' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, defined immediately below.
	define( 'NEWSPACK_PLUGIN_BASEDIR', dirname( plugin_basename( NEWSPACK_PLUGIN_FILE ) ) );
}

require_once __DIR__ . '/vendor/autoload.php';

// Action Scheduler.
require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';

// Include the main Newspack class.
if ( ! class_exists( 'Newspack' ) ) {
	include_once __DIR__ . '/includes/class-newspack.php';
}
