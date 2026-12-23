<?php
/**
 * Tests transactional emails with the new newsletters email renderer.
 *
 * @package Newspack\Tests
 */

use Newspack\Emails;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

require_once dirname( __DIR__ ) . '/mocks/newsletters-renderer-mock.php';

/**
 * Tests transactional emails with the new newsletters email renderer.
 *
 * @group emails-new-renderer
 */
class Newspack_Test_Emails_New_Renderer extends WP_UnitTestCase {
	const TYPE = 'test-new-renderer';

	/**
	 * Register a test email.
	 */
	public function set_up() {
		parent::set_up();
		add_filter(
			'newspack_email_configs',
			function ( $types ) {
				$types[ self::TYPE ] = [
					'name'        => self::TYPE,
					'label'       => 'Test',
					'description' => 'Test',
					'template'    => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/receipt.php',
					'category'    => 'test',
				];
				return $types;
			}
		);
		Emails::reset_email_configs_cache();
	}

	/**
	 * Turn the renderer mock back off.
	 */
	public function tear_down() {
		Renderer_Controller::$html = null;
		Emails::reset_email_configs_cache();
		parent::tear_down();
	}

	/**
	 * Change the site's brand color from #0099cc to #3366cc.
	 */
	private function change_brand_color() {
		Emails::maybe_update_email_templates(
			[
				'primary_color_hex'   => '#0099cc',
				'secondary_color_hex' => '#222222',
			],
			[
				'primary_color_hex'   => '#3366cc',
				'secondary_color_hex' => '#222222',
			]
		);
	}

	/**
	 * A new email is stored with HTML from the new renderer when it is on.
	 */
	public function test_new_email_is_rendered_with_the_new_renderer() {
		Renderer_Controller::$html = '<p>new renderer</p>';
		$this->assertSame( '<p>new renderer</p>', Emails::get_email_config_by_type( self::TYPE )['html_payload'] );
	}

	/**
	 * A new email keeps the HTML from its template file when the renderer is off or fails.
	 */
	public function test_new_email_falls_back_to_the_template_html() {
		foreach ( [ null, '' ] as $html ) {
			Renderer_Controller::$html = $html;
			$config                    = Emails::get_email_config_by_type( self::TYPE );
			$this->assertStringContainsString( '*AMOUNT*', $config['html_payload'] );
			wp_delete_post( $config['post_id'], true );
		}
	}

	/**
	 * A brand color change renders the email again. Replacing color words in the
	 * stored HTML would also change CSS such as `white-space`.
	 */
	public function test_brand_color_change_renders_the_email_again() {
		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<p style="white-space:nowrap">old</p>' );
		Renderer_Controller::$html = '<p style="white-space:nowrap;color:#3366cc">new</p>';

		$this->change_brand_color();

		$this->assertSame( Renderer_Controller::$html, get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * The theme registers its palette before the color change is saved, and the renderer
	 * reads it, so the change has to reach the palette before the email is rendered.
	 */
	public function test_brand_color_change_updates_the_theme_palette() {
		$previous = get_theme_support( 'editor-color-palette' );
		add_theme_support(
			'editor-color-palette',
			[
				[
					'name'  => 'Primary',
					'slug'  => 'primary',
					'color' => '#0099cc',
				],
				[
					'name'  => 'Accent',
					'slug'  => 'accent',
					'color' => '#abcdef',
				],
			]
		);
		Renderer_Controller::$html = '<p>new</p>';

		$this->change_brand_color();
		$palette = wp_list_pluck( get_theme_support( 'editor-color-palette' )[0], 'color', 'slug' );

		remove_theme_support( 'editor-color-palette' );
		if ( $previous ) {
			add_theme_support( 'editor-color-palette', ...$previous );
		}
		$this->assertSame(
			[
				'primary' => '#3366cc',
				'accent'  => '#abcdef',
			],
			$palette
		);
	}
}
