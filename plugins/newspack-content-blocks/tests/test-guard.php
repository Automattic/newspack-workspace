<?php // phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions -- Tests create and remove a fixture plugin file.
/**
 * Tests for the load guard.
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Guard;
use Newspack_Content_Blocks\Plugin;

/**
 * Guard tests.
 */
class Newspack_Content_Blocks_Test_Guard extends WP_UnitTestCase {
	const LEGACY_PLUGIN = 'newspack-blocks/newspack-blocks.php';

	/**
	 * Fixture file created for a test, if any.
	 *
	 * @var string|null
	 */
	private $fixture_file = null;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		Guard::reset();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		delete_option( 'active_plugins' );
		if ( $this->fixture_file && file_exists( $this->fixture_file ) ) {
			unlink( $this->fixture_file );
			rmdir( dirname( $this->fixture_file ) );
		}
		$this->fixture_file = null;
		Guard::reset();
		parent::tear_down();
	}

	/**
	 * Create a placeholder legacy plugin file under the plugins directory.
	 *
	 * @param string $plugin Plugin basename to create.
	 */
	private function create_legacy_plugin_file( $plugin = self::LEGACY_PLUGIN ) {
		$file = WP_PLUGIN_DIR . '/' . $plugin;
		if ( file_exists( $file ) ) {
			$this->markTestSkipped( "A real plugin exists at {$file}; refusing to overwrite or remove it." );
		}
		$this->fixture_file = $file;
		if ( ! is_dir( dirname( $file ) ) ) {
			mkdir( dirname( $file ) );
		}
		file_put_contents( $file, "<?php\n" );
	}

	/**
	 * The plugin stays dormant when newspack-blocks is listed as active and present.
	 */
	public function test_dormant_when_legacy_plugin_listed_active() {
		$this->create_legacy_plugin_file();
		update_option( 'active_plugins', [ self::LEGACY_PLUGIN ] );
		$this->assertTrue( Guard::is_legacy_plugin_active() );
	}

	/**
	 * A newspack-blocks plugin in a non-standard directory keeps the plugin dormant.
	 */
	public function test_dormant_when_legacy_plugin_in_nonstandard_directory() {
		$plugin = 'newspack-blocks-1.2.3/newspack-blocks.php';
		$this->create_legacy_plugin_file( $plugin );
		update_option( 'active_plugins', [ $plugin ] );
		$this->assertTrue( Guard::is_legacy_plugin_active() );
	}

	/**
	 * A stale active-plugins entry does not keep the plugin dormant.
	 */
	public function test_live_when_legacy_plugin_listed_but_file_missing() {
		update_option( 'active_plugins', [ self::LEGACY_PLUGIN ] );
		$this->assertFalse( Guard::is_legacy_plugin_active() );
	}

	/**
	 * Nothing active means the plugin is live.
	 */
	public function test_live_when_legacy_plugin_not_listed() {
		update_option( 'active_plugins', [] );
		$this->assertFalse( Guard::is_legacy_plugin_active() );
	}

	/**
	 * The version constant defined by newspack-plugin's bundled copy is not newspack-blocks.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_bundled_copy_constant_does_not_keep_plugin_dormant() {
		require_once __DIR__ . '/fixtures/class-bundled-blocks-stub.php';
		define( 'NEWSPACK_BLOCKS__VERSION', '1.0.0' ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
		Guard::reset();
		$this->assertFalse( Guard::is_legacy_plugin_active() );
	}

	/**
	 * The version constant without a bundled copy means newspack-blocks loaded.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_legacy_constant_without_bundled_copy_means_active() {
		define( 'NEWSPACK_BLOCKS__VERSION', '1.0.0' ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
		Guard::reset();
		$this->assertTrue( Guard::is_legacy_plugin_active() );
	}

	/**
	 * This plugin declares no function or class outside its own namespace, and no
	 * newspack-blocks constant.
	 *
	 * The retired newspack-blocks plugin can still be installed. Activating it includes
	 * its files in a request where this plugin is already loaded, so a shared name would
	 * be fatal.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_declares_nothing_newspack_blocks_could_clash_with() {
		$this->assertTrue( Plugin::is_loaded() );
		$plugin_dir = dirname( __DIR__ ) . '/';
		$is_own     = function ( $reflection ) use ( $plugin_dir ) {
			$file = (string) $reflection->getFileName();
			return 0 === strpos( $file, $plugin_dir . 'includes/' ) || 0 === strpos( $file, $plugin_dir . 'src/' ) || $plugin_dir . 'newspack-content-blocks.php' === $file;
		};

		$declared = [];
		foreach ( get_defined_functions()['user'] as $function ) {
			$reflection = new ReflectionFunction( $function );
			if ( $is_own( $reflection ) ) {
				$declared[] = $reflection->getName();
			}
		}
		foreach ( array_merge( get_declared_classes(), get_declared_interfaces(), get_declared_traits() ) as $class ) {
			$reflection = new ReflectionClass( $class );
			if ( $is_own( $reflection ) ) {
				$declared[] = $reflection->getName();
			}
		}
		$this->assertNotEmpty( $declared );

		$outside_namespace = array_filter(
			$declared,
			function ( $name ) {
				return 0 !== strpos( $name, 'Newspack_Content_Blocks\\' );
			}
		);
		$this->assertSame( [], array_values( $outside_namespace ) );

		$legacy_constants = array_filter(
			array_keys( get_defined_constants( true )['user'] ),
			function ( $name ) {
				return 0 === strpos( $name, 'NEWSPACK_BLOCKS__' );
			}
		);
		$this->assertSame( [], array_values( $legacy_constants ) );
	}
}
