<?php
/**
 * Tests for installing Newspack themes.
 *
 * @package Newspack\Tests
 */

use Newspack\Theme_Manager;
use Newspack\Starter_Content;
use Newspack\Setup_Wizard;

/**
 * Theme installation tests.
 */
class Newspack_Test_Theme_Manager extends WP_UnitTestCase {
	/**
	 * Package URLs the theme upgrader tried to download.
	 *
	 * @var string[]
	 */
	private $downloaded = [];

	/**
	 * Record each download and fail it, so no test touches the network.
	 */
	public function set_up() {
		parent::set_up();
		$this->downloaded = [];
		add_filter(
			'upgrader_pre_download',
			function ( $reply, $package ) {
				$this->downloaded[] = $package;
				return new WP_Error( 'download_failed', 'Download blocked in tests.' );
			},
			10,
			2
		);
	}

	/**
	 * Skip when the theme is already installed, since no download happens then.
	 *
	 * @param string $slug Theme slug.
	 */
	private function require_missing_theme( $slug ) {
		if ( wp_get_theme( $slug )->exists() ) {
			$this->markTestSkipped( "$slug is installed in the test environment." );
		}
	}

	/**
	 * Run a callback, closing any output buffer the upgrader skin leaves open on a failed download.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed The callback's return value.
	 */
	private function run_install( $callback ) {
		$level = ob_get_level();
		$value = $callback();
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		return $value;
	}

	/**
	 * Themes download from the Newspack download center, not the archived GitHub repo.
	 */
	public function test_downloads_from_newspack_download_center() {
		$this->require_missing_theme( 'newspack-scott' );
		$result = $this->run_install( fn() => Theme_Manager::install_activate_theme( 'newspack-scott' ) );
		$this->assertWPError( $result );
		$this->assertSame( [ 'https://newspack.com/downloads/newspack-scott/latest' ], $this->downloaded );
	}

	/**
	 * Starter content reports a failed theme install instead of succeeding.
	 */
	public function test_initialize_theme_returns_error_when_install_fails() {
		$this->require_missing_theme( 'newspack-theme' );
		$this->assertWPError( $this->run_install( [ Starter_Content::class, 'initialize_theme' ] ) );
	}

	/**
	 * Saving Theme and Brand on a site whose installed theme isn't a Newspack one keeps working.
	 */
	public function test_update_theme_saves_mods_for_installed_theme() {
		$stylesheet = get_option( 'stylesheet' );
		$this->assertTrue( wp_get_theme( $stylesheet )->exists() );
		$this->assertNotContains( $stylesheet, Theme_Manager::$theme_slugs );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'theme', $stylesheet );
		$request->set_param( 'theme_mods', [ 'header_color_hex' => '#123456' ] );

		$result = $this->run_install( fn() => ( new Setup_Wizard() )->api_update_theme_with_mods( $request ) );

		$this->assertNotWPError( $result );
		$this->assertSame( '#123456', get_theme_mod( 'header_color_hex' ) );
	}

	/**
	 * Picking a style pack that fails to install doesn't switch to it.
	 */
	public function test_update_theme_does_not_switch_to_missing_theme() {
		$this->require_missing_theme( 'newspack-nelson' );
		$stylesheet = get_option( 'stylesheet' );
		$request    = new WP_REST_Request( 'POST' );
		$request->set_param( 'theme', 'newspack-nelson' );
		$request->set_param( 'theme_mods', [ 'header_color_hex' => '#000000' ] );

		$result = $this->run_install( fn() => ( new Setup_Wizard() )->api_update_theme_with_mods( $request ) );

		$this->assertWPError( $result );
		$this->assertSame( $stylesheet, get_option( 'stylesheet' ) );
	}
}
