<?php
/**
 * Tests the one-way guard from Newspack Block Theme back to Newspack Theme.
 *
 * @package Newspack\Tests
 */

use Newspack\Block_Theme_Guard;
use Newspack\Theme_Manager;

/**
 * Test the Block_Theme_Guard class.
 *
 * @group block-theme-guard
 */
class Newspack_Test_Block_Theme_Guard extends WP_UnitTestCase {

	/**
	 * Temporary theme root holding fake child themes.
	 *
	 * @var string
	 */
	private $theme_root;

	/**
	 * Create fake themes: a child of each Newspack theme and a third-party theme.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->theme_root = sys_get_temp_dir() . '/newspack-guard-themes-' . uniqid();
		$themes           = [
			'my-classic-child' => 'newspack-theme',
			'my-block-child'   => 'newspack-block-theme',
			'some-other-theme' => '',
		];
		foreach ( $themes as $slug => $template ) {
			mkdir( $this->theme_root . '/' . $slug, 0777, true ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.directory_mkdir
			$header = "/*\nTheme Name: $slug\n" . ( $template ? "Template: $template\n" : '' ) . "*/\n";
			file_put_contents( $this->theme_root . '/' . $slug . '/style.css', $header ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
			file_put_contents( $this->theme_root . '/' . $slug . '/index.php', '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		}
		register_theme_directory( $this->theme_root );
		wp_clean_themes_cache();
	}

	/**
	 * Remove fake themes.
	 */
	public function tear_down(): void {
		foreach ( glob( $this->theme_root . '/*' ) as $dir ) {
			unlink( $dir . '/style.css' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
			unlink( $dir . '/index.php' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
			rmdir( $dir ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir
		}
		rmdir( $this->theme_root ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir
		global $wp_theme_directories;
		$wp_theme_directories = array_values( array_diff( $wp_theme_directories, [ $this->theme_root ] ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		delete_option( 'template' );
		delete_option( 'stylesheet' );
		wp_clean_themes_cache();
		parent::tear_down();
	}

	/**
	 * Set the stored active theme without going through the guard.
	 *
	 * @param string $template   Template slug.
	 * @param string $stylesheet Stylesheet slug.
	 */
	private function set_active( $template, $stylesheet ) {
		remove_filter( 'pre_update_option_template', [ Block_Theme_Guard::class, 'guard_template' ], 10 );
		remove_filter( 'pre_update_option_stylesheet', [ Block_Theme_Guard::class, 'guard_stylesheet' ], 10 );
		update_option( 'template', $template );
		update_option( 'stylesheet', $stylesheet );
		add_filter( 'pre_update_option_template', [ Block_Theme_Guard::class, 'guard_template' ], 10, 2 );
		add_filter( 'pre_update_option_stylesheet', [ Block_Theme_Guard::class, 'guard_stylesheet' ], 10, 2 );
	}

	/**
	 * Switching from the block theme to Newspack Theme is refused.
	 */
	public function test_blocks_switch_from_block_theme_to_classic() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		switch_theme( 'newspack-theme' );
		$this->assertSame( 'newspack-block-theme', get_option( 'template' ) );
		$this->assertSame( 'newspack-block-theme', get_option( 'stylesheet' ) );
	}

	/**
	 * Every Newspack Theme style pack and unlisted child themes are refused.
	 */
	public function test_blocks_child_themes_of_classic() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		foreach ( array_merge( Theme_Manager::$theme_slugs, [ 'my-classic-child' ] ) as $slug ) {
			update_option( 'stylesheet', $slug );
			$this->assertSame( 'newspack-block-theme', get_option( 'stylesheet' ), $slug );
		}
	}

	/**
	 * A child of the block theme counts as being on the block theme.
	 */
	public function test_blocks_when_on_block_theme_child() {
		$this->set_active( 'newspack-block-theme', 'my-block-child' );
		switch_theme( 'newspack-scott' );
		$this->assertSame( 'newspack-block-theme', get_option( 'template' ) );
		$this->assertSame( 'my-block-child', get_option( 'stylesheet' ) );
	}

	/**
	 * Side effects of switch_theme() are held back after a refusal.
	 */
	public function test_refusal_keeps_current_theme_option() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		update_option( 'current_theme', 'Newspack Block Theme' );
		switch_theme( 'newspack-theme' );
		$this->assertSame( 'Newspack Block Theme', get_option( 'current_theme' ) );
	}

	/**
	 * A site on Newspack Theme can move to the block theme.
	 */
	public function test_allows_classic_to_block() {
		$this->set_active( 'newspack-theme', 'newspack-theme' );
		switch_theme( 'newspack-block-theme' );
		$this->assertSame( 'newspack-block-theme', get_option( 'template' ) );
		$this->assertSame( 'newspack-block-theme', get_option( 'stylesheet' ) );
	}

	/**
	 * A site not on the block theme is unaffected.
	 */
	public function test_allows_classic_children_when_not_on_block_theme() {
		$this->set_active( 'newspack-theme', 'newspack-theme' );
		switch_theme( 'newspack-scott' );
		$this->assertSame( 'newspack-scott', get_option( 'stylesheet' ) );
	}

	/**
	 * Third-party themes are never blocked.
	 */
	public function test_third_party_themes_unaffected() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		switch_theme( 'some-other-theme' );
		$this->assertSame( 'some-other-theme', get_option( 'template' ) );
		$this->assertSame( 'some-other-theme', get_option( 'stylesheet' ) );
	}

	/**
	 * Newspack Theme and children are hidden from the Themes screen only while guarded.
	 */
	public function test_hides_classic_themes_from_list() {
		$list = array_map(
			fn( $id ) => [ 'id' => $id ],
			[ 'newspack-theme', 'my-classic-child', 'newspack-scott', 'my-block-child', 'some-other-theme' ]
		);
		$ids  = fn( $themes ) => array_column( $themes, 'id' );
		$this->set_active( 'newspack-theme', 'newspack-theme' );
		$this->assertSame( $list, Block_Theme_Guard::hide_classic_themes( $list ) );

		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$this->assertSame( [ 'my-block-child', 'some-other-theme' ], $ids( Block_Theme_Guard::hide_classic_themes( $list ) ) );
	}

	/**
	 * The setup flow reports the refusal instead of installing.
	 */
	public function test_theme_manager_refuses() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$result = Theme_Manager::install_activate_theme( 'newspack-theme' );
		$this->assertWPError( $result );
		$this->assertSame( 'newspack_theme_switch_refused', $result->get_error_code() );
	}

	/**
	 * Debug mode turns the guard off.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_debug_mode_disables_guard() {
		define( 'WP_NEWSPACK_DEBUG', true );
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$this->assertFalse( Block_Theme_Guard::is_active() );
		switch_theme( 'newspack-theme' );
		$this->assertSame( 'newspack-theme', get_option( 'stylesheet' ) );
		$this->assertCount( 1, Block_Theme_Guard::hide_classic_themes( [ [ 'id' => 'newspack-theme' ] ] ) );
	}
}
