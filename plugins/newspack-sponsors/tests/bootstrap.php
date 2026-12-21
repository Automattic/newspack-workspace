<?php
/**
 * PHPUnit bootstrap file.
 *
 * @package Newspack_Sponsors
 */

$test_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $test_dir ) {
	$test_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( "{$test_dir}/includes/functions.php" ) ) {
	echo "Could not find {$test_dir}/includes/functions.php, have you run bin/install-wp-tests.sh ?" . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// Give access to tests_add_filter() function.
require_once "{$test_dir}/includes/functions.php";

/**
 * Manually load the plugin being tested.
 */
function newspack_sponsors_manually_load_plugin() {
	require dirname( __DIR__ ) . '/newspack-sponsors.php';
}

tests_add_filter( 'muplugins_loaded', 'newspack_sponsors_manually_load_plugin' );

// Load the composer autoloader, which loads the PHPUnit polyfills. Use the
// plugin's own vendor directory if available, otherwise the monorepo root's.
$autoloader_paths  = [
	__DIR__ . '/../vendor/autoload.php',
	dirname( __DIR__, 3 ) . '/vendor/autoload.php',
];
$autoloader_loaded = false;
foreach ( $autoloader_paths as $autoloader_path ) {
	if ( file_exists( $autoloader_path ) ) {
		require_once $autoloader_path;
		$autoloader_loaded = true;
		break;
	}
}
if ( ! $autoloader_loaded ) {
	fwrite( STDERR, "Composer autoloader not found. Run `composer install` in plugins/newspack-sponsors or at the monorepo root.\n" ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite
	exit( 1 );
}

// Start up the WP testing environment.
require "{$test_dir}/includes/bootstrap.php";
