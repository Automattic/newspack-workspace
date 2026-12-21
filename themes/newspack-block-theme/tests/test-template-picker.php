<?php
/**
 * Template picker tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Template_Picker;

/**
 * Tests the default template for new posts and the route that saves it.
 */
class Test_Template_Picker extends WP_UnitTestCase {
	/**
	 * Administrator user ID.
	 *
	 * @var int
	 */
	private static $admin_id;

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	private static $editor_id;

	/**
	 * Create users once for the class.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$admin_id  = $factory->user->create( [ 'role' => 'administrator' ] );
		self::$editor_id = $factory->user->create( [ 'role' => 'editor' ] );
	}

	/**
	 * Reset the stored defaults and set up REST routes before each test.
	 */
	public function set_up() {
		parent::set_up();
		remove_theme_mod( 'post_template_default' );
		remove_theme_mod( 'page_template_default' );
		remove_theme_mod( 'np_test_type_template_default' );
		( new ReflectionProperty( Template_Picker::class, 'templates' ) )->setValue( null, [] );
		global $wp_rest_server;
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Remove anything a test registered.
	 */
	public function tear_down() {
		remove_filter( 'newspack_block_theme_template_picker_excluded_post_types', '__return_empty_array' );
		remove_action( 'wp_insert_post', [ 'Newspack\Default_Templates', 'maybe_set_default_template' ], 10 );
		unregister_post_type( 'np_test_type' );
		unregister_post_type( 'newspack_nl_cpt' );
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Register a public post type that takes the theme's templates.
	 */
	private function register_test_post_type() {
		register_post_type(
			'np_test_type',
			[
				'public'   => true,
				'supports' => [ 'title', 'editor' ],
			]
		);
	}

	/**
	 * Create a site template that applies to every post type.
	 *
	 * @param string $slug    Template slug.
	 * @param string $content Template content.
	 */
	private function create_site_template( string $slug, string $content = '<!-- wp:post-content /-->' ) {
		$template_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => $slug,
				'post_title'   => 'Site template',
				'post_status'  => 'publish',
				'post_content' => $content,
			]
		);
		wp_set_post_terms( $template_id, get_stylesheet(), 'wp_theme' );
		clean_post_cache( $template_id );
	}

	/**
	 * Create the auto-draft the editor makes for a new post.
	 *
	 * @param string $post_type Post type.
	 * @return int Post ID.
	 */
	private function create_auto_draft( string $post_type ): int {
		return self::factory()->post->create(
			[
				'post_type'   => $post_type,
				'post_status' => 'auto-draft',
			]
		);
	}

	/**
	 * Save a default through the REST route.
	 *
	 * @param string $post_type Post type.
	 * @param string $template  Template slug.
	 * @return WP_REST_Response
	 */
	private function save_default( string $post_type, string $template ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/newspack-block-theme/v1/default-template' );
		$request->set_body_params(
			[
				'post_type' => $post_type,
				'template'  => $template,
			]
		);
		return rest_do_request( $request );
	}

	/**
	 * Posts and pages have custom templates; attachments are skipped.
	 */
	public function test_supported_post_types() {
		$this->assertTrue( Template_Picker::is_supported_post_type( 'post' ) );
		$this->assertTrue( Template_Picker::is_supported_post_type( 'page' ) );
		$this->assertFalse( Template_Picker::is_supported_post_type( 'attachment' ) );
	}

	/**
	 * Newsletters have templates but open their own starter modal, so they are skipped.
	 */
	public function test_newsletters_are_excluded() {
		register_post_type(
			'newspack_nl_cpt',
			[
				'public'   => true,
				'supports' => [ 'title', 'editor' ],
			]
		);
		$this->assertFalse( Template_Picker::is_supported_post_type( 'newspack_nl_cpt' ) );

		add_filter( 'newspack_block_theme_template_picker_excluded_post_types', '__return_empty_array' );
		$this->assertTrue( Template_Picker::is_supported_post_type( 'newspack_nl_cpt' ) );
	}

	/**
	 * The stored default uses the Newspack theme mods, with 'default' as the theme template.
	 */
	public function test_default_template_reads_theme_mods() {
		$this->assertSame( '', Template_Picker::get_default_template( 'post' ) );

		set_theme_mod( 'post_template_default', 'default' );
		$this->assertSame( '', Template_Picker::get_default_template( 'post' ) );

		set_theme_mod( 'post_template_default', 'single/large-image' );
		$this->assertSame( 'single/large-image', Template_Picker::get_default_template( 'post' ) );

		set_theme_mod( 'post_template_default', 'page/wide' );
		$this->assertSame( '', Template_Picker::get_default_template( 'post' ) );

		set_theme_mod( 'post_template_default', 'single/removed' );
		$this->assertSame( '', Template_Picker::get_default_template( 'post' ) );
	}

	/**
	 * A new post of a supported type starts with the stored default.
	 */
	public function test_new_post_gets_default_template() {
		set_theme_mod( 'post_template_default', 'single/large-image' );
		$post_id = $this->create_auto_draft( 'post' );
		$this->assertSame( 'single/large-image', get_post_meta( $post_id, '_wp_page_template', true ) );

		$this->register_test_post_type();
		$this->create_site_template( 'np-test-template' );
		set_theme_mod( 'np_test_type_template_default', 'np-test-template' );
		$post_id = $this->create_auto_draft( 'np_test_type' );
		$this->assertSame( 'np-test-template', get_post_meta( $post_id, '_wp_page_template', true ) );
	}

	/**
	 * Updates, other statuses and the theme default leave the template alone.
	 */
	public function test_default_template_only_applies_to_new_auto_drafts() {
		set_theme_mod( 'page_template_default', 'page/wide' );

		$draft_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		$this->assertSame( '', get_post_meta( $draft_id, '_wp_page_template', true ) );

		$post_id = $this->create_auto_draft( 'page' );
		update_post_meta( $post_id, '_wp_page_template', 'page/blank' );
		wp_update_post(
			[
				'ID'          => $post_id,
				'post_status' => 'auto-draft',
			]
		);
		$this->assertSame( 'page/blank', get_post_meta( $post_id, '_wp_page_template', true ) );

		set_theme_mod( 'page_template_default', 'default' );
		$post_id = $this->create_auto_draft( 'page' );
		$this->assertSame( '', get_post_meta( $post_id, '_wp_page_template', true ) );
	}

	/**
	 * When Newspack applies defaults to posts and pages, the theme leaves those to it.
	 */
	public function test_newspack_applies_post_and_page_defaults() {
		require_once __DIR__ . '/mocks/class-default-templates.php';
		add_action( 'wp_insert_post', [ 'Newspack\Default_Templates', 'maybe_set_default_template' ], 10, 3 );

		set_theme_mod( 'post_template_default', 'single/large-image' );
		$post_id = $this->create_auto_draft( 'post' );
		$this->assertSame( '', get_post_meta( $post_id, '_wp_page_template', true ) );

		$this->register_test_post_type();
		$this->create_site_template( 'np-test-template' );
		set_theme_mod( 'np_test_type_template_default', 'np-test-template' );
		$post_id = $this->create_auto_draft( 'np_test_type' );
		$this->assertSame( 'np-test-template', get_post_meta( $post_id, '_wp_page_template', true ) );
	}

	/**
	 * Administrators save a default, and the route returns the stored value.
	 */
	public function test_rest_saves_default_as_admin() {
		wp_set_current_user( self::$admin_id );

		$response = $this->save_default( 'post', 'single/wide-image' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'single/wide-image', $response->get_data()['template'] );
		$this->assertSame( 'single/wide-image', get_theme_mod( 'post_template_default' ) );

		$response = $this->save_default( 'post', '' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', $response->get_data()['template'] );
		$this->assertSame( 'default', get_theme_mod( 'post_template_default' ) );
	}

	/**
	 * Unknown templates and post types are rejected.
	 */
	public function test_rest_rejects_unknown_template_and_post_type() {
		wp_set_current_user( self::$admin_id );

		$this->assertSame( 400, $this->save_default( 'post', 'page/wide' )->get_status() );
		$this->assertSame( 400, $this->save_default( 'post', 'single/removed' )->get_status() );
		$this->assertSame( 400, $this->save_default( 'attachment', 'single/wide-image' )->get_status() );
		$this->assertSame( 400, $this->save_default( 'missing', 'single/wide-image' )->get_status() );
		$this->assertFalse( get_theme_mod( 'post_template_default' ) );
	}

	/**
	 * Users who can't edit theme options can't change the default.
	 */
	public function test_rest_forbidden_without_edit_theme_options() {
		wp_set_current_user( self::$editor_id );
		$this->assertSame( 403, $this->save_default( 'post', 'single/wide-image' )->get_status() );
		$this->assertFalse( get_theme_mod( 'post_template_default' ) );
	}

	/**
	 * A slug with percent-encoded characters is stored as is.
	 */
	public function test_rest_keeps_percent_encoded_slug() {
		$this->create_site_template( 'caf%c3%a9' );
		wp_set_current_user( self::$admin_id );

		$response = $this->save_default( 'post', 'caf%c3%a9' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'caf%c3%a9', $response->get_data()['template'] );
		$this->assertSame( 'caf%c3%a9', get_theme_mod( 'post_template_default' ) );
	}

	/**
	 * Only users who can save the default are offered the choice.
	 */
	public function test_script_data_capabilities() {
		set_theme_mod( 'page_template_default', 'page/blank' );

		wp_set_current_user( self::$admin_id );
		$data = Template_Picker::get_script_data( 'page' );
		$this->assertTrue( $data['canSetDefault'] );
		$this->assertSame( 'page/blank', $data['defaultTemplate'] );

		wp_set_current_user( self::$editor_id );
		$data = Template_Picker::get_script_data( 'page' );
		$this->assertFalse( $data['canSetDefault'] );
		$this->assertSame( 'page/blank', $data['defaultTemplate'] );
	}

	/**
	 * A custom template made in the Site Editor has no content until it is
	 * edited, and still works as the default for posts and pages.
	 */
	public function test_site_editor_template_without_content_works_as_default() {
		$slug = 'wp-custom-template-zz-custom-wide';
		$this->create_site_template( $slug, '' );
		wp_set_current_user( self::$admin_id );

		foreach ( [ 'post', 'page' ] as $post_type ) {
			$response = $this->save_default( $post_type, $slug );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $slug, get_theme_mod( $post_type . '_template_default' ) );
			$this->assertSame( $slug, Template_Picker::get_script_data( $post_type )['defaultTemplate'] );

			$post_id = $this->create_auto_draft( $post_type );
			$this->assertSame( $slug, get_post_meta( $post_id, '_wp_page_template', true ) );
		}
	}

	/**
	 * Every template Newspack's Default Template setting lists can be saved as
	 * the default here, and is stored under the same slug.
	 */
	public function test_accepts_every_template_newspack_lists() {
		$this->create_site_template( 'wp-custom-template-zz-listed', '' );
		wp_set_current_user( self::$admin_id );

		foreach ( [ 'post', 'page' ] as $post_type ) {
			$slugs = wp_list_pluck( get_block_templates( [ 'post_type' => $post_type ], 'wp_template' ), 'slug' );
			$this->assertContains( 'wp-custom-template-zz-listed', $slugs );
			foreach ( $slugs as $slug ) {
				$response = $this->save_default( $post_type, $slug );
				$this->assertSame( 200, $response->get_status(), $slug );
				$this->assertSame( $slug, $response->get_data()['template'] );
			}
		}
	}
}
