<?php
/**
 * Tests transactional emails with the new newsletters email renderer.
 *
 * @package Newspack\Tests
 */

use Newspack\Emails;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

require_once dirname( __DIR__ ) . '/mocks/newsletters-mocks.php';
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
		delete_option( Emails::RENDERER_OPTION );
		remove_action( 'shutdown', [ Emails::class, 'render_emails_again' ] );
		Emails::reset_email_configs_cache();
		parent::tear_down();
	}

	/**
	 * Create an email with old HTML.
	 *
	 * @param string $status Post status. A deactivated email is a draft.
	 */
	private function create_email( $status = 'publish' ) {
		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => $status,
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<p style="white-space:nowrap">old</p>' );
		return $post_id;
	}

	/**
	 * Run what the site does at the end of the request.
	 */
	private function end_request() {
		if ( has_action( 'shutdown', [ Emails::class, 'render_emails_again' ] ) ) {
			Emails::render_emails_again();
		}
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
	 * The sign-in template's HTML has a backslash that must not reach readers.
	 */
	public function test_new_sign_in_email_has_no_stray_backslash() {
		add_filter(
			'newspack_email_configs',
			function ( $types ) {
				$types[ self::TYPE ]['template'] = dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-activation-emails/magic-link.php';
				return $types;
			}
		);
		Emails::reset_email_configs_cache();
		$html = Emails::get_email_config_by_type( self::TYPE )['html_payload'];
		$this->assertStringContainsString( '*MAGIC_LINK_URL*', $html );
		$this->assertStringNotContainsString( '\\', $html );
	}

	/**
	 * The template's HTML is stored before the first render, so an email whose render
	 * never finishes can still be sent.
	 */
	public function test_new_email_has_html_before_it_is_rendered() {
		$html_during_render        = null;
		Renderer_Controller::$html = function ( $post ) use ( &$html_during_render ) {
			$html_during_render = get_post_meta( $post->ID, \Newspack_Newsletters::EMAIL_HTML_META, true );
			return '<p>new renderer</p>';
		};
		Emails::get_email_config_by_type( self::TYPE );
		$this->assertStringContainsString( '*AMOUNT*', $html_during_render );
	}

	/**
	 * Each brand color is saved on its own. The renderer keeps the first palette it reads
	 * in a request, so emails are rendered once, after every color is saved.
	 */
	public function test_emails_are_rendered_after_all_colors_are_saved() {
		$post_id                   = $this->create_email();
		Renderer_Controller::$html = '<p>new</p>';

		$this->change_brand_color();
		$this->change_brand_color();
		$this->assertStringContainsString( 'old', get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ) );

		$this->end_request();
		$this->assertSame( '<p>new</p>', get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * The new renderer writes the logo's address into the email, so setting, replacing
	 * or removing the site logo has to render it again.
	 */
	public function test_logo_change_renders_the_email_again() {
		$changes = [
			'set'     => fn() => set_theme_mod( 'custom_logo', 11 ),
			'replace' => fn() => set_theme_mod( 'custom_logo', 12 ),
			'remove'  => fn() => set_theme_mod( 'custom_logo', '' ),
		];
		foreach ( $changes as $name => $change ) {
			$post_id                   = $this->create_email();
			Renderer_Controller::$html = "<p>$name</p>";
			$change();
			$this->end_request();
			remove_action( 'shutdown', [ Emails::class, 'render_emails_again' ] );
			$this->assertSame( "<p>$name</p>", get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ), $name );
		}
	}

	/**
	 * Reactivating an email only changes its status, so a deactivated email has to be kept
	 * current too.
	 */
	public function test_deactivated_email_is_rendered_again() {
		$post_id                   = $this->create_email( 'draft' );
		Renderer_Controller::$html = '<p>new</p>';

		set_theme_mod( 'custom_logo', 11 );
		$this->end_request();

		$this->assertSame( '<p>new</p>', get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ) );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}

	/**
	 * Each of these changes the colors a site shows, so the emails have to follow.
	 */
	public function test_brand_color_change_renders_the_email_again() {
		$custom  = [
			'theme_colors'        => 'custom',
			'primary_color_hex'   => '#3366cc',
			'secondary_color_hex' => '#222222',
		];
		$changes = [
			'first custom color'         => [ [], [ 'primary_color_hex' => '#3366cc' ] ],
			'from custom to the default' => [ $custom, array_merge( $custom, [ 'theme_colors' => 'default' ] ) ],
		];
		foreach ( $changes as $name => $theme_mods ) {
			$post_id                   = $this->create_email();
			Renderer_Controller::$html = "<p>$name</p>";
			Emails::maybe_update_email_templates( ...$theme_mods );
			$this->end_request();
			remove_action( 'shutdown', [ Emails::class, 'render_emails_again' ] );
			$this->assertSame( "<p>$name</p>", get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ), $name );
		}
	}

	/**
	 * Theme settings are saved for many reasons, and rendering every email is slow.
	 */
	public function test_other_theme_changes_do_not_render_emails() {
		Renderer_Controller::$html = '<p>new</p>';
		Emails::maybe_update_email_templates(
			[ 'primary_color_hex' => '#3366cc' ],
			[
				'primary_color_hex'  => '#3366cc',
				'header_center_logo' => true,
			]
		);
		$this->assertFalse( has_action( 'shutdown', [ Emails::class, 'render_emails_again' ] ) );
	}

	/**
	 * Get the theme's palette after a change to the site.
	 *
	 * @param callable $change Makes the change.
	 * @return string[] Colors by slug.
	 */
	private function get_theme_palette_after( $change ) {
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

		$change();
		$this->end_request();
		$palette = wp_list_pluck( get_theme_support( 'editor-color-palette' )[0], 'color', 'slug' );

		remove_theme_support( 'editor-color-palette' );
		if ( $previous ) {
			add_theme_support( 'editor-color-palette', ...$previous );
		}
		return $palette;
	}

	/**
	 * The theme registers its palette before the color change is saved, and the renderer
	 * reads it, so the change has to reach the palette before the email is rendered.
	 */
	public function test_brand_color_change_updates_the_theme_palette() {
		$this->assertSame(
			[
				'primary' => '#3366cc',
				'accent'  => '#abcdef',
			],
			$this->get_theme_palette_after( fn() => $this->change_brand_color() )
		);
	}

	/**
	 * The theme's palette has no text colors, so the renderer gets them from the newsletters
	 * palette. Without them, text can be unreadable on the new brand color.
	 */
	public function test_brand_color_change_updates_the_text_color() {
		\Newspack_Newsletters::update_color_palette( [ 'primary-text' => 'black' ] );
		Renderer_Controller::$html = '<p>new</p>';
		Emails::maybe_update_email_templates( [ 'primary_color_hex' => '#ffffff' ], [ 'primary_color_hex' => '#000066' ] );
		$palette = json_decode( get_option( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_PALETTE_META ), true );
		$this->assertSame( 'white', $palette['primary-text'] );
	}

	/**
	 * The stored newsletters palette can be older than the theme's, so a logo change must
	 * not copy it over the theme's current colors.
	 */
	public function test_logo_change_keeps_the_theme_palette() {
		\Newspack_Newsletters::update_color_palette( [ 'primary' => '#111111' ] );
		$palette = $this->get_theme_palette_after( fn() => set_theme_mod( 'custom_logo', 11 ) );
		$this->assertSame( '#0099cc', $palette['primary'] );
	}

	/**
	 * Get an email's saved HTML.
	 *
	 * @param int $post_id Email post ID.
	 */
	private function get_html( $post_id ) {
		return get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true );
	}

	/**
	 * Turn the new renderer on or off, then load an admin page.
	 *
	 * @param string|null $html HTML the renderer returns, or null when it is off.
	 */
	private function switch_renderer( $html ) {
		Renderer_Controller::$html = $html;
		Emails::maybe_switch_renderer();
	}

	/**
	 * Emails are rarely edited, so without this they would keep the old design after the
	 * renderer is turned on, and the new one after it is turned off.
	 */
	public function test_saved_emails_follow_the_renderer() {
		$legacy = '<p style="content:\'\\201C\'">legacy</p>';
		foreach ( [ 'publish', 'draft' ] as $status ) {
			$post_id = $this->create_email( $status );
			update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, wp_slash( $legacy ) );

			$this->switch_renderer( '<p>new</p>' );
			$this->assertSame( '<p>new</p>', $this->get_html( $post_id ) );

			$this->switch_renderer( null );
			$this->assertSame( $legacy, $this->get_html( $post_id ) );
		}
	}

	/**
	 * Turning the renderer off must not undo a change made while it was on.
	 */
	public function test_turning_the_renderer_off_keeps_later_changes() {
		$post_id = $this->create_email();
		$this->switch_renderer( '<p>new</p>' );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Edited',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<p>edited</p>' );
		$this->switch_renderer( null );
		$this->assertSame( '<p>edited</p>', $this->get_html( $post_id ) );
	}

	/**
	 * Saving an email renders it again, and the output is never quite the same. Without an
	 * edit, that must not stop the email from going back to its legacy HTML.
	 */
	public function test_saving_without_an_edit_does_not_count_as_a_change() {
		$post_id = $this->create_email();
		$legacy  = $this->get_html( $post_id );
		$this->switch_renderer( '<p class="wp-elements-1">new</p>' );
		wp_update_post( [ 'ID' => $post_id ] );
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<p class="wp-elements-3">new</p>' );
		$this->switch_renderer( null );
		$this->assertSame( $legacy, $this->get_html( $post_id ) );
	}

	/**
	 * The legacy HTML has the old branding, so it must not replace an email that was
	 * updated for a new logo or color.
	 */
	public function test_turning_the_renderer_off_keeps_new_branding() {
		$post_id = $this->create_email();
		$this->switch_renderer( '<p>new</p>' );
		Renderer_Controller::$html = '<p>new branding</p>';
		$this->change_brand_color();
		$this->end_request();
		$this->switch_renderer( null );
		$this->assertSame( '<p>new branding</p>', $this->get_html( $post_id ) );
	}

	/**
	 * An email first created under the new renderer has legacy HTML too, from its template.
	 * A reader's sign-in can create it before the first admin request switches the others.
	 */
	public function test_email_created_with_the_renderer_on_can_be_switched_back() {
		Renderer_Controller::$html = '<p>new</p>';
		$post_id                   = Emails::get_email_config_by_type( self::TYPE )['post_id'];
		$this->switch_renderer( '<p>new</p>' );
		$this->assertSame( '<p>new</p>', $this->get_html( $post_id ) );
		$this->switch_renderer( null );
		$this->assertStringContainsString( '*AMOUNT*', $this->get_html( $post_id ) );
	}

	/**
	 * Rendering every email is slow, so it must not happen on each admin page.
	 */
	public function test_emails_are_switched_once() {
		$this->create_email();
		$renders = 0;
		$render  = function () use ( &$renders ) {
			$renders++;
			return '<p>new</p>';
		};
		$this->switch_renderer( $render );
		$this->switch_renderer( $render );
		$this->assertSame( 1, $renders );
	}

	/**
	 * An email that cannot be rendered has to keep HTML that can be sent.
	 */
	public function test_failed_render_keeps_the_legacy_html() {
		$post_id = $this->create_email();
		$html    = $this->get_html( $post_id );
		$this->switch_renderer( '' );
		$this->assertSame( $html, $this->get_html( $post_id ) );
	}

	/**
	 * With the renderer off, a color change swaps color words in the saved HTML. An email
	 * edited while it was on still has CSS that contains one of them.
	 */
	public function test_color_change_after_turning_the_renderer_off_keeps_the_css() {
		$post_id = $this->create_email();
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, wp_slash( '<p style="white-space:nowrap;color:white;content:\'\\201C\'">new</p>' ) );
		\Newspack_Newsletters::update_color_palette(
			[
				'primary-text'   => 'white',
				'secondary-text' => 'white',
			]
		);
		Emails::maybe_update_email_templates(
			[
				'primary_color_hex'   => '#000066',
				'secondary_color_hex' => '#222222',
			],
			[
				'primary_color_hex'   => '#ffffcc',
				'secondary_color_hex' => '#222222',
			]
		);
		$this->assertStringContainsString( 'white-space:nowrap;color:black;content:\'\\201C\'', $this->get_html( $post_id ) );
	}
}
