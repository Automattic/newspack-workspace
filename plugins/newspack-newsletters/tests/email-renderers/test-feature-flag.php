<?php
/**
 * Class Feature Flag Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Feature_Flag;

/**
 * Feature Flag Test.
 */
class Test_Feature_Flag extends WP_UnitTestCase {
	/**
	 * Test that the Woo renderer feature flag is disabled by default.
	 */
	public function test_disabled_by_default() {
		$this->assertFalse( Feature_Flag::is_enabled() );
	}

	/**
	 * Test that the feature flag is enabled when the option is set.
	 */
	public function test_enabled_by_option() {
		update_option( 'newspack_newsletters_use_woo_renderer', '1' );
		$this->assertTrue( Feature_Flag::is_enabled() );
		delete_option( 'newspack_newsletters_use_woo_renderer' );
	}

	/**
	 * Test that the filter overrides the option value (filter wins over an enabled option).
	 */
	public function test_filter_overrides_option() {
		update_option( 'newspack_newsletters_use_woo_renderer', '1' );
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_false' );
		$this->assertFalse( Feature_Flag::is_enabled() );
		remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_false' );
		delete_option( 'newspack_newsletters_use_woo_renderer' );
	}

	/**
	 * Layouts and ads end up in newsletters, so the editor treats them alike. Other
	 * emails stay on MJML when the flag is on, unless their post type is opted in.
	 */
	public function test_editor_content_rendered_by_woo() {
		$expected = [
			'newspack_nl_cpt'      => true,
			'newspack_nl_layo_cpt' => true,
			'newspack_nl_ads_cpt'  => true,
			'newspack_rr_email'    => false,
		];
		foreach ( $expected as $post_type => $with_flag_on ) {
			$GLOBALS['post'] = self::factory()->post->create_and_get( [ 'post_type' => $post_type ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$this->assertFalse( Newspack_Newsletters_Editor::get_email_editor_data()['is_woo_rendered_content'], "$post_type, flag off" );

			add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
			$this->assertSame( $with_flag_on, Newspack_Newsletters_Editor::get_email_editor_data()['is_woo_rendered_content'], "$post_type, flag on" );
			remove_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
		}
	}

	/**
	 * Test that the NEWSPACK_NEWSLETTERS_WOO_RENDERER constant overrides the option.
	 *
	 * A constant can't be undefined once set, so run this in a separate process to
	 * keep the forced-on flag from leaking into the rest of the suite and making
	 * other tests order-dependent.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_overrides_option() {
		if ( ! defined( 'NEWSPACK_NEWSLETTERS_WOO_RENDERER' ) ) {
			define( 'NEWSPACK_NEWSLETTERS_WOO_RENDERER', true );
		}
		delete_option( 'newspack_newsletters_use_woo_renderer' );
		$this->assertTrue( Feature_Flag::is_enabled() );
	}
}
