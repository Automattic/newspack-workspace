<?php
/**
 * Template picker tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Template_Picker;

/**
 * Tests the default template option and its REST exposure.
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
	 * Register the setting and reset the option before each test.
	 */
	public function set_up() {
		parent::set_up();
		Template_Picker::register_setting();
		delete_option( Template_Picker::OPTION_NAME );
	}

	/**
	 * The option is registered and shown in REST.
	 */
	public function test_setting_is_registered_for_rest() {
		$settings = get_registered_settings();
		$this->assertArrayHasKey( Template_Picker::OPTION_NAME, $settings );
		$this->assertNotEmpty( $settings[ Template_Picker::OPTION_NAME ]['show_in_rest'] );
	}

	/**
	 * Posts and pages have custom templates; newsletters and attachments are skipped.
	 */
	public function test_supported_post_types() {
		$this->assertTrue( Template_Picker::is_supported_post_type( 'post' ) );
		$this->assertTrue( Template_Picker::is_supported_post_type( 'page' ) );
		$this->assertFalse( Template_Picker::is_supported_post_type( 'attachment' ) );
		$this->assertFalse( Template_Picker::is_supported_post_type( 'newspack_nl_cpt' ) );
	}

	/**
	 * Sanitizing keeps existing post types and their templates only.
	 */
	public function test_sanitize_drops_unknown_post_types_and_templates() {
		$this->assertSame(
			[
				'post' => 'single/large-image',
				'page' => 'page/wide',
			],
			Template_Picker::sanitize_default_templates(
				[
					'post'    => 'single/large-image',
					'page'    => 'page/wide',
					'missing' => 'single/large-image',
					'product' => '',
				]
			)
		);
		$this->assertSame( [], Template_Picker::sanitize_default_templates( [ 'post' => 'page/wide' ] ) );
		$this->assertSame( [], Template_Picker::sanitize_default_templates( [ 'post' => '' ] ) );
		$this->assertSame( [], Template_Picker::sanitize_default_templates( 'single/large-image' ) );
	}

	/**
	 * A stored template that no longer exists falls back to the theme default.
	 */
	public function test_stored_template_that_no_longer_exists_falls_back_to_theme_default() {
		update_option( Template_Picker::OPTION_NAME, [ 'post' => 'single/large-image' ] );
		$this->assertSame( 'single/large-image', Template_Picker::get_default_template( 'post' ) );
		$this->assertSame( '', Template_Picker::get_default_template( 'page' ) );

		add_filter(
			'pre_option_' . Template_Picker::OPTION_NAME,
			function () {
				return [ 'post' => 'single/removed' ];
			}
		);
		$this->assertSame( '', Template_Picker::get_default_template( 'post' ) );
	}

	/**
	 * Administrators can save a default through the settings endpoint.
	 */
	public function test_rest_update_as_admin() {
		wp_set_current_user( self::$admin_id );
		$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params(
			[
				Template_Picker::OPTION_NAME => [
					'post'  => 'single/wide-image',
					'bogus' => 'single/wide-image',
				],
			]
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'post' => 'single/wide-image' ], get_option( Template_Picker::OPTION_NAME ) );
		$this->assertEquals( [ 'post' => 'single/wide-image' ], $response->get_data()[ Template_Picker::OPTION_NAME ] );
	}

	/**
	 * Editors cannot change the default.
	 */
	public function test_rest_update_forbidden_for_editor() {
		wp_set_current_user( self::$editor_id );
		$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( [ Template_Picker::OPTION_NAME => [ 'post' => 'single/wide-image' ] ] );
		$response = rest_do_request( $request );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( [], get_option( Template_Picker::OPTION_NAME ) );
	}

	/**
	 * Only users who can save the default are offered the choice.
	 */
	public function test_script_data_capabilities() {
		update_option( Template_Picker::OPTION_NAME, [ 'page' => 'page/blank' ] );

		wp_set_current_user( self::$admin_id );
		$data = Template_Picker::get_script_data( 'page' );
		$this->assertTrue( $data['canSetDefault'] );
		$this->assertSame( 'page/blank', $data['defaultTemplate'] );

		wp_set_current_user( self::$editor_id );
		$data = Template_Picker::get_script_data( 'page' );
		$this->assertFalse( $data['canSetDefault'] );
		$this->assertSame( 'page/blank', $data['defaultTemplate'] );
	}
}
