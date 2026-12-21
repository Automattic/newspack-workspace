<?php
/**
 * Tests the one-way guard from Newspack Block Theme back to Newspack Theme.
 *
 * @package Newspack\Tests
 */

use Newspack\Block_Theme_Guard;
use Newspack\Plugin_Manager;
use Newspack\Setup_Wizard;
use Newspack\Starter_Content;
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
			'newspack-scott'   => 'newspack-theme',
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
		Block_Theme_Guard::reset();
		$_GET  = [];
		$_POST = [];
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
	 * Active themes on the block theme, with the theme each tries to switch to.
	 *
	 * @return array
	 */
	public function refused_switches() {
		return [
			'block theme to Newspack Theme'     => [ 'newspack-block-theme', 'newspack-theme', 'newspack-block-theme' ],
			'block theme child to a style pack' => [ 'my-block-child', 'newspack-scott', 'my-block-child' ],
		];
	}

	/**
	 * Switching to Newspack Theme or a style pack from the block theme or its child is refused.
	 *
	 * @dataProvider refused_switches
	 *
	 * @param string $active_stylesheet Active stylesheet.
	 * @param string $target            Theme to switch to.
	 * @param string $expected          Stylesheet expected afterwards.
	 */
	public function test_blocks_switch_to_classic( $active_stylesheet, $target, $expected ) {
		$this->set_active( 'newspack-block-theme', $active_stylesheet );
		switch_theme( $target );
		$this->assertSame( 'newspack-block-theme', get_option( 'template' ) );
		$this->assertSame( $expected, get_option( 'stylesheet' ) );
	}

	/**
	 * Every Newspack Theme style pack and unlisted child themes are refused.
	 *
	 * @return array
	 */
	public function classic_slugs() {
		$slugs = array_merge( Theme_Manager::$theme_slugs, [ 'my-classic-child' ] );
		return array_combine( $slugs, array_map( fn( $slug ) => [ $slug ], $slugs ) );
	}

	/**
	 * Newspack Theme, its style packs and its children are refused.
	 *
	 * @dataProvider classic_slugs
	 *
	 * @param string $slug Theme stylesheet.
	 */
	public function test_blocks_child_themes_of_classic( $slug ) {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		update_option( 'stylesheet', $slug );
		$this->assertSame( 'newspack-block-theme', get_option( 'stylesheet' ) );
	}

	/**
	 * Switching from the block theme to a child of it is allowed.
	 */
	public function test_allows_block_theme_to_block_child() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		switch_theme( 'my-block-child' );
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
	 * The active theme's mods stay autoloaded after a refusal.
	 */
	public function test_refusal_keeps_theme_mods_autoloaded() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		update_option( 'theme_mods_newspack-block-theme', [ 'a' => 1 ], true );
		update_option( 'theme_mods_newspack-scott', [ 'b' => 1 ], true );
		switch_theme( 'newspack-scott' );
		$this->assertContains( $this->get_autoload( 'theme_mods_newspack-block-theme' ), [ 'yes', 'on', 'auto-on' ] );
		$this->assertContains( $this->get_autoload( 'theme_mods_newspack-scott' ), [ 'no', 'off', 'auto-off' ] );
	}

	/**
	 * The theme root options are unchanged after a refusal.
	 */
	public function test_refusal_keeps_theme_roots() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		update_option( 'template_root', 'block-root' );
		update_option( 'stylesheet_root', 'block-root' );
		$this->assertNotSame( 'block-root', get_raw_theme_root( 'newspack-scott', true ) );
		switch_theme( 'newspack-scott' );
		$this->assertSame( 'block-root', get_option( 'template_root' ) );
		$this->assertSame( 'block-root', get_option( 'stylesheet_root' ) );
	}

	/**
	 * Read an option's autoload value.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private function get_autoload( $name ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * An allowed switch leaves core's autoload values alone.
	 */
	public function test_allowed_switch_does_not_touch_autoload() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		update_option( 'theme_mods_some-other-theme', [ 'a' => 1 ], false );
		switch_theme( 'some-other-theme' );
		$this->assertContains( $this->get_autoload( 'theme_mods_some-other-theme' ), [ 'yes', 'on', 'auto-on' ] );
	}

	/**
	 * Newspack Theme counts as active for the setup wizard on a block theme site, and nothing changes otherwise.
	 */
	public function test_managed_plugin_status_of_classic_theme() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$this->assertSame( 'active', Plugin_Manager::get_managed_plugins()['newspack-theme']['Status'] );

		$this->set_active( 'some-other-theme', 'some-other-theme' );
		$this->assertNotSame( 'active', Plugin_Manager::get_managed_plugins()['newspack-theme']['Status'] );
	}

	/**
	 * A refusal outside switch_theme() does not hold back later option updates.
	 */
	public function test_refusal_outside_switch_theme_does_not_linger() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		update_option( 'template', 'newspack-theme' );
		$this->assertSame( 'newspack-block-theme', get_option( 'template' ) );
		update_option( 'template', 'some-other-theme' );
		update_option( 'current_theme', 'Other' );
		$this->assertSame( 'Other', get_option( 'current_theme' ) );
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
		$this->assertSame( Block_Theme_Guard::ERROR_CODE, $result->get_error_code() );
	}

	/**
	 * Run a load hook and capture the redirect it issues.
	 *
	 * @param callable $hook Hook callback.
	 * @return string|null Redirect location.
	 * @throws \RuntimeException When the hook throws something other than the redirect marker.
	 */
	private function capture_redirect( $hook ) {
		$location = null;
		$filter   = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new \RuntimeException( 'newspack-guard-redirected' );
		};
		add_filter( 'wp_redirect', $filter );
		try {
			call_user_func( $hook );
		} catch ( \RuntimeException $e ) {
			if ( 'newspack-guard-redirected' !== $e->getMessage() ) {
				throw $e;
			}
		}
		remove_filter( 'wp_redirect', $filter );
		return $location;
	}

	/**
	 * Request shapes that reach a load hook.
	 *
	 * @return array
	 */
	public function refused_requests() {
		return [
			'activation link'            => [
				'refuse_activation_request',
				[
					'action'     => 'activate',
					'stylesheet' => 'newspack-theme',
				],
				[],
			],
			'customizer theme (GET)'     => [ 'refuse_customize_request', [ 'theme' => 'newspack-scott' ], [] ],
			'customizer theme (POST)'    => [ 'refuse_customize_request', [], [ 'theme' => 'newspack-scott' ] ],
			'customizer customize_theme' => [ 'refuse_customize_request', [ 'customize_theme' => 'newspack-theme' ], [] ],
			'customize_theme (POST)'     => [ 'refuse_customize_request', [], [ 'customize_theme' => 'newspack-scott' ] ],
		];
	}

	/**
	 * Activation links and Customizer previews for Newspack Theme redirect with a notice.
	 *
	 * @dataProvider refused_requests
	 *
	 * @param string $hook Guard method to call.
	 * @param array  $get  GET parameters.
	 * @param array  $post POST parameters.
	 */
	public function test_load_hooks_redirect_refused_requests( $hook, $get, $post ) {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$_GET  = $get;
		$_POST = $post;
		$this->assertSame( admin_url( 'themes.php' ), $this->capture_redirect( [ Block_Theme_Guard::class, $hook ] ) );
		$this->assertSame( Block_Theme_Guard::get_message(), get_transient( Block_Theme_Guard::NOTICE_TRANSIENT . $user_id ) );
	}

	/**
	 * A Customizer preview of an allowed theme does not hide the stored block theme from the guard.
	 */
	public function test_customize_request_ignores_previewed_theme() {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$preview = fn() => 'some-other-theme';
		add_filter( 'pre_option_template', $preview );
		add_filter( 'pre_option_stylesheet', $preview );
		$_GET = [ 'theme' => 'newspack-theme' ];
		$this->assertSame( admin_url( 'themes.php' ), $this->capture_redirect( [ Block_Theme_Guard::class, 'refuse_customize_request' ] ) );
		$this->assertTrue( Block_Theme_Guard::is_active() );
		remove_filter( 'pre_option_template', $preview );
		remove_filter( 'pre_option_stylesheet', $preview );
	}

	/**
	 * Allowed themes are not turned back.
	 */
	public function test_customize_request_allows_third_party_theme() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$_GET = [ 'theme' => 'some-other-theme' ];
		$this->assertNull( $this->capture_redirect( [ Block_Theme_Guard::class, 'refuse_customize_request' ] ) );
	}

	/**
	 * Classic themes stay hidden while an allowed theme is previewed.
	 */
	public function test_hides_classic_themes_while_previewing() {
		$list = array_map( fn( $id ) => [ 'id' => $id ], [ 'newspack-theme', 'newspack-scott', 'some-other-theme' ] );
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$preview = fn() => 'some-other-theme';
		add_filter( 'pre_option_template', $preview );
		add_filter( 'pre_option_stylesheet', $preview );
		$hidden = Block_Theme_Guard::hide_classic_themes( $list );
		remove_filter( 'pre_option_template', $preview );
		remove_filter( 'pre_option_stylesheet', $preview );
		$this->assertSame( [ 'some-other-theme' ], array_column( $hidden, 'id' ) );
	}

	/**
	 * The Customizer's switch flag is not set when the switch was refused.
	 */
	public function test_customizer_switch_flag_held_back() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		delete_option( 'theme_switched' );
		delete_option( 'theme_switched_via_customizer' );
		switch_theme( 'newspack-scott' );
		update_option( 'theme_switched_via_customizer', true );
		$this->assertEmpty( get_option( 'theme_switched_via_customizer' ) );

		switch_theme( 'some-other-theme' );
		update_option( 'theme_switched_via_customizer', true );
		$this->assertNotEmpty( get_option( 'theme_switched_via_customizer' ) );
	}

	/**
	 * Setup wizard theme update reports the refusal and leaves the theme alone.
	 */
	public function test_setup_wizard_refuses() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		new Setup_Wizard();
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-setup-wizard/theme' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'theme' => 'newspack-scott' ] ) );
		$response = rest_do_request( $request );
		$this->assertSame( Block_Theme_Guard::ERROR_CODE, $response->as_error()->get_error_code() );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'newspack-block-theme', get_option( 'stylesheet' ) );
	}

	/**
	 * The starter content theme step succeeds without touching the block theme's mods.
	 */
	public function test_initialize_theme_on_block_theme() {
		$this->set_active( 'newspack-block-theme', 'newspack-block-theme' );
		$this->assertTrue( Starter_Content::initialize_theme() );
		$this->assertNull( get_theme_mod( 'header_solid_background', null ) );
		$this->assertNull( get_theme_mod( 'header_simplified', null ) );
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
