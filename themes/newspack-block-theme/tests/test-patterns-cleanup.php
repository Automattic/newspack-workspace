<?php
/**
 * Pattern cleanup tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Tests where the unwanted pattern cleanup runs.
 */
class Test_Patterns_Cleanup extends WP_UnitTestCase {
	/**
	 * Fixture patterns registered by the tests.
	 *
	 * @var string[]
	 */
	const FIXTURES = [
		'core/test-cleanup',
		'jetpack/test-cleanup',
		'newspack-block-theme/test-cleanup',
		'test/featured-cleanup',
		'woocommerce/test-hidden',
		'woocommerce/test-insertable',
	];

	/**
	 * Whether the theme supported core block patterns before the test.
	 *
	 * @var bool
	 */
	private $had_core_block_patterns;

	/**
	 * Logs in an administrator and starts each test without a REST server, so `rest_api_init`
	 * fires inside the test.
	 */
	public function set_up() {
		parent::set_up();
		$this->had_core_block_patterns = current_theme_supports( 'core-block-patterns' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Unregisters the fixtures, whether or not the test removed them.
	 */
	public function tear_down() {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		foreach ( self::FIXTURES as $name ) {
			if ( $registry->is_registered( $name ) ) {
				unregister_block_pattern( $name );
			}
		}
		$GLOBALS['wp_rest_server'] = null;
		set_current_screen( 'front' );
		if ( $this->had_core_block_patterns ) {
			add_theme_support( 'core-block-patterns' );
		}
		parent::tear_down();
	}

	/**
	 * Registers a fixture pattern.
	 *
	 * @param string $name       Pattern name.
	 * @param array  $categories Pattern categories.
	 */
	private function register_fixture( $name, $categories = [] ) {
		register_block_pattern(
			$name,
			[
				'title'      => $name,
				'content'    => '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->',
				'categories' => $categories,
			]
		);
	}

	/**
	 * Registers one WooCommerce pattern for the inserter and one kept out of it.
	 */
	private function register_woocommerce_fixtures() {
		$this->register_fixture( 'woocommerce/test-insertable' );
		register_block_pattern(
			'woocommerce/test-hidden',
			[
				'title'    => 'Hidden',
				'inserter' => false,
				'content'  => '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->',
			]
		);
	}

	/**
	 * Registers a pattern that only the registry cleanup removes. The patterns route's own
	 * prefix filter keeps it, so it shows whether the cleanup ran.
	 */
	private function register_featured_fixture() {
		$this->register_fixture( 'test/featured-cleanup', [ 'featured' ] );
	}

	/**
	 * Whether the featured fixture is still registered.
	 *
	 * @return bool
	 */
	private function featured_fixture_registered() {
		return \WP_Block_Patterns_Registry::get_instance()->is_registered( 'test/featured-cleanup' );
	}

	/**
	 * The cleanup loads every pattern file, so it is not hooked to every request.
	 */
	public function test_cleanup_is_not_hooked_to_every_request() {
		$callback = [ \Newspack_Block_Theme\Patterns::class, 'remove_registered_patterns' ];

		$this->assertFalse( has_action( 'init', $callback ) );
		$this->assertFalse( has_action( 'admin_init', $callback ) );
		$this->assertFalse( has_action( 'rest_api_init', $callback ) );
	}

	/**
	 * Listing patterns over REST runs the cleanup.
	 */
	public function test_cleanup_runs_for_patterns_route() {
		$this->register_featured_fixture();

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/block-patterns/patterns' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $this->featured_fixture_registered() );
		$this->assertNotContains( 'test/featured-cleanup', wp_list_pluck( $response->get_data(), 'name' ) );
	}

	/**
	 * Preloading the patterns route for an editor runs the cleanup too.
	 */
	public function test_cleanup_runs_for_preloaded_patterns_route() {
		$this->register_featured_fixture();

		$preloaded = rest_preload_api_request( [], '/wp/v2/block-patterns/patterns' );

		$this->assertArrayHasKey( '/wp/v2/block-patterns/patterns', $preloaded );
		$this->assertFalse( $this->featured_fixture_registered() );
	}

	/**
	 * Other REST requests leave the registry alone.
	 */
	public function test_cleanup_skipped_for_other_rest_routes() {
		$this->register_featured_fixture();

		rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/block-patterns/categories' ) );

		$this->assertTrue( $this->featured_fixture_registered() );
	}

	/**
	 * Admin screens outside the block editor leave the registry alone.
	 */
	public function test_cleanup_skipped_on_other_admin_screens() {
		$this->register_featured_fixture();

		set_current_screen( 'dashboard' );

		$this->assertTrue( $this->featured_fixture_registered() );
	}

	/**
	 * The post editor runs the cleanup before it reads patterns for its settings.
	 */
	public function test_cleanup_runs_on_post_editor_screen() {
		$this->register_featured_fixture();

		set_current_screen( 'post' );

		$this->assertTrue( get_current_screen()->is_block_editor() );
		$this->assertFalse( $this->featured_fixture_registered() );
	}

	/**
	 * The Site Editor runs the cleanup before it reads patterns for its settings.
	 */
	public function test_cleanup_runs_on_site_editor_screen() {
		$this->register_featured_fixture();

		set_current_screen( 'site-editor' );

		$this->assertFalse( $this->featured_fixture_registered() );
	}

	/**
	 * Core, Jetpack and WooCommerce patterns are unregistered, and the theme's own stay.
	 */
	public function test_cleanup_unregisters_external_patterns_only() {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		$this->register_fixture( 'core/test-cleanup' );
		$this->register_fixture( 'jetpack/test-cleanup' );
		$this->register_fixture( 'newspack-block-theme/test-cleanup' );

		\Newspack_Block_Theme\Patterns::remove_registered_patterns();

		$this->assertFalse( $registry->is_registered( 'core/test-cleanup' ) );
		$this->assertFalse( $registry->is_registered( 'jetpack/test-cleanup' ) );
		$this->assertTrue( $registry->is_registered( 'newspack-block-theme/test-cleanup' ) );
	}

	/**
	 * The patterns WooCommerce's templates and default pages reference stay registered,
	 * so order confirmation headings and the empty cart have their content.
	 */
	public function test_woocommerce_internal_patterns_are_registered() {
		require_once __DIR__ . '/mocks/class-blocktypescontroller.php';
		require_once __DIR__ . '/mocks/class-cart.php';

		$controller = new \Automattic\WooCommerce\Blocks\BlockTypesController();
		$cart       = new \Automattic\WooCommerce\Blocks\BlockTypes\Cart();
		add_action( 'wp_loaded', [ $controller, 'register_block_patterns' ] );
		add_action( 'wp_loaded', [ $cart, 'register_patterns' ] );

		do_action( 'wp_loaded' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		$registry = \WP_Block_Patterns_Registry::get_instance();
		$names    = array_merge( $controller::PATTERNS, [ 'woocommerce/cart-heading' ] );
		$missing  = array_values( array_filter( $names, fn( $name ) => ! $registry->is_registered( $name ) ) );
		foreach ( array_diff( $names, $missing ) as $name ) {
			unregister_block_pattern( $name );
		}

		$this->assertSame( [], $missing );
	}

	/**
	 * An editor screen keeps patterns that are out of the inserter and removes the rest of WooCommerce's.
	 */
	public function test_editor_screen_keeps_patterns_hidden_from_the_inserter() {
		$this->register_woocommerce_fixtures();

		set_current_screen( 'site-editor' );

		$registry = \WP_Block_Patterns_Registry::get_instance();
		$this->assertTrue( $registry->is_registered( 'woocommerce/test-hidden' ) );
		$this->assertFalse( $registry->is_registered( 'woocommerce/test-insertable' ) );
	}

	/**
	 * The patterns route keeps patterns that are out of the inserter and removes the rest of WooCommerce's.
	 */
	public function test_patterns_route_keeps_patterns_hidden_from_the_inserter() {
		$this->register_woocommerce_fixtures();

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/block-patterns/patterns' ) );
		$listed   = array_column( $response->get_data(), null, 'name' );

		$this->assertArrayHasKey( 'woocommerce/test-hidden', $listed );
		$this->assertFalse( $listed['woocommerce/test-hidden']['inserter'] );
		$this->assertArrayNotHasKey( 'woocommerce/test-insertable', $listed );
	}
}
