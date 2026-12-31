<?php
/**
 * Tests the text color contrast helper.
 *
 * @package Newspack\Tests
 */

use Newspack\Emails;

require_once __DIR__ . '/../mocks/newsletters-mocks.php';

/**
 * Tests the text color contrast helper.
 */
class Newspack_Test_Color_Contrast extends WP_UnitTestCase {
	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function color_provider() {
		return [
			'black background' => [ '#000000', 'white' ],
			'white background' => [ '#ffffff', 'black' ],
			'light gray'       => [ '#f0f0f0', 'black' ],
			'yellow'           => [ '#ffcc00', 'black' ],
			'green'            => [ '#178f15', 'white' ],
			'blue'             => [ '#3366cc', 'white' ],
			'red'              => [ '#dd3333', 'white' ],
			'short white'      => [ '#fff', 'black' ],
			'short blue'       => [ '#36c', 'white' ],
			'not a color'      => [ 'not-a-color', 'black' ],
			'empty'            => [ '', 'black' ],
			'alpha channel'    => [ '#33333380', 'white' ],
			'uppercase'        => [ '#FFCC00', 'black' ],
			'unprefixed blue'  => [ '3366cc', 'white' ],
			'unprefixed green' => [ '178f15', 'white' ],
			'padded'           => [ ' #178f15 ', 'white' ],
			'orange'           => [ '#e65100', 'white' ],
		];
	}

	/**
	 * Test the picked text color.
	 *
	 * @dataProvider color_provider
	 *
	 * @param string $hex      Background color.
	 * @param string $expected Expected text color.
	 */
	public function test_get_color_contrast( $hex, $expected ) {
		$this->assertSame( $expected, \Newspack\newspack_get_color_contrast( $hex ) );
	}

	/**
	 * Test that a brand color change swaps the text color that was actually rendered.
	 */
	public function test_email_template_swap_uses_rendered_text_colors() {
		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<a style="background:#0099cc;color:black">Go</a>' );
		\Newspack_Newsletters::update_color_palette(
			[
				'primary-text'   => 'black',
				'secondary-text' => 'white',
			]
		);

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

		$this->assertSame(
			'<a style="background:#3366cc;color:white">Go</a>',
			get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true )
		);
	}

	/**
	 * Data provider: saved email HTML before and after a brand color change.
	 *
	 * @return array[]
	 */
	public function email_color_swap_provider() {
		$two_sections = '<div style="background:%1$s"><p style="color:%2$s">A</p></div><div style="background:%3$s"><p style="color:%4$s">B</p></div>';
		$icon_section = '<div style="background:%1$s"><table style="background:transparent"><tr><td><img src="/wp-content/plugins/newspack-newsletters/assets/%2$s-facebook.png"></td></tr></table></div>';
		return [
			'primary and secondary trade places'         => [
				[ '#ffcc00', '#222222' ],
				[ '#222222', '#ffcc00' ],
				sprintf( $two_sections, '#ffcc00', 'black', '#222222', 'white' ),
				sprintf( $two_sections, '#222222', 'white', '#ffcc00', 'black' ),
			],
			'shared text color, only primary changes'    => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				sprintf( $two_sections, '#3366cc', 'white', '#222222', 'white' ),
				sprintf( $two_sections, '#ffcc00', 'black', '#222222', 'white' ),
			],
			'shared text color, only secondary changes'  => [
				[ '#3366cc', '#222222' ],
				[ '#3366cc', '#ffcc00' ],
				sprintf( $two_sections, '#3366cc', 'white', '#222222', 'white' ),
				sprintf( $two_sections, '#3366cc', 'white', '#ffcc00', 'black' ),
			],
			'secondary button inside a primary section'  => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				'<div style="background:#3366cc"><br><a style="background:#222222;color:white">Go</a><p style="color:white">A</p></div>',
				'<div style="background:#ffcc00"><br><a style="background:#222222;color:white">Go</a><p style="color:black">A</p></div>',
			],
			'social icons follow their section'          => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				sprintf( $icon_section, '#3366cc', 'white' ) . sprintf( $icon_section, '#222222', 'white' ),
				sprintf( $icon_section, '#ffcc00', 'black' ) . sprintf( $icon_section, '#222222', 'white' ),
			],
			'publisher images keep their file name'      => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				'<div style="background:#3366cc"><img src="/wp-content/uploads/white-house.png"></div>',
				'<div style="background:#ffcc00"><img src="/wp-content/uploads/white-house.png"></div>',
			],
			'neutral section keeps its text color'       => [
				[ '#ffcc00', '#222222' ],
				[ '#3366cc', '#222222' ],
				'<div style="background:#ffffff"><p style="color:black">A</p></div>',
				'<div style="background:#ffffff"><p style="color:black">A</p></div>',
			],
			'near-black brand color leaves body text'    => [
				[ '#222222', '#3366cc' ],
				[ '#ffcc00', '#3366cc' ],
				'<div style="background:#222222"></div><p style="color:#000000">A</p>',
				'<div style="background:#ffcc00"></div><p style="color:#000000">A</p>',
			],
			'secondary equal to the darkened primary'    => [
				[ '#335577', '#0b2d4f' ],
				[ '#335577', '#ffcc00' ],
				sprintf( $two_sections, '#335577', 'white', '#0b2d4f', 'white' ),
				sprintf( $two_sections, '#335577', 'white', '#ffcc00', 'black' ),
			],
			'important background without a space'       => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				'<div style="background:#3366cc!important"><p style="color:white">A</p></div>',
				'<div style="background:#ffcc00!important"><p style="color:black">A</p></div>',
			],
			'escaped characters survive'                 => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				'<style>q::before { content: "\\201C"; color: #3366cc; }</style>',
				'<style>q::before { content: "\\201C"; color: #ffcc00; }</style>',
			],
			'shared text color away from brand sections' => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				'<div style="background:#3366cc"><div style="background:#444444"><p style="color:white">A</p></div></div>',
				'<div style="background:#ffcc00"><div style="background:#444444"><p style="color:white">A</p></div></div>',
			],
			'Outlook markup and style rules'             => [
				[ '#ffcc00', '#222222' ],
				[ '#222222', '#ffcc00' ],
				'<style>a > b { color: #ffcc00; }</style><!--[if mso | IE]><table bgcolor="#222222"><tr><td><![endif]--><p>A</p><!--[if mso | IE]></td></tr></table><![endif]-->',
				'<style>a > b { color: #222222; }</style><!--[if mso | IE]><table bgcolor="#ffcc00"><tr><td><![endif]--><p>A</p><!--[if mso | IE]></td></tr></table><![endif]-->',
			],
			'palette rules follow their class name'      => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#222222' ],
				'<style>.has-primary-text-color { color: white; } .has-secondary-text-color { color: white; }</style>',
				'<style>.has-primary-text-color { color: black; } .has-secondary-text-color { color: white; }</style>',
			],
			'words and properties are not colors'        => [
				[ '#3366cc', '#222222' ],
				[ '#ffcc00', '#eeeeee' ],
				'<p class="has-white-color" style="white-space:nowrap">A white paper</p>',
				'<p class="has-white-color" style="white-space:nowrap">A white paper</p>',
			],
			'short hex is not a prefix of a longer one'  => [
				[ '#fff', '#222222' ],
				[ '#ffcc00', '#222222' ],
				'<p style="background:#fff">A</p><p style="background:#ffffff">B</p>',
				'<p style="background:#ffcc00">A</p><p style="background:#ffffff">B</p>',
			],
		];
	}

	/**
	 * Test that each color in a saved email follows its own brand color.
	 *
	 * @dataProvider email_color_swap_provider
	 *
	 * @param string[] $previous Previous primary and secondary colors.
	 * @param string[] $updated  Updated primary and secondary colors.
	 * @param string   $html     Saved email HTML.
	 * @param string   $expected Expected email HTML.
	 */
	public function test_email_template_color_swap( $previous, $updated, $html, $expected ) {
		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, wp_slash( $html ) );
		\Newspack_Newsletters::update_color_palette(
			[
				'primary-text'   => \Newspack\newspack_get_color_contrast( $previous[0] ),
				'secondary-text' => \Newspack\newspack_get_color_contrast( $previous[1] ),
			]
		);

		Emails::maybe_update_email_templates(
			[
				'primary_color_hex'   => $previous[0],
				'secondary_color_hex' => $previous[1],
			],
			[
				'primary_color_hex'   => $updated[0],
				'secondary_color_hex' => $updated[1],
			]
		);

		$this->assertSame( $expected, get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * Test that colors saved one theme mod at a time, as the Customizer and the
	 * setup wizard do, update the emails as one change.
	 */
	public function test_email_template_color_swap_across_theme_mod_saves() {
		set_theme_mod( 'primary_color_hex', '#ffcc00' );
		set_theme_mod( 'secondary_color_hex', '#222222' );
		Emails::update_queued_email_templates();

		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<a style="background:#ffcc00;color:black">A</a><a style="background:#222222;color:white">B</a>' );

		set_theme_mod( 'primary_color_hex', '#222222' );
		set_theme_mod( 'secondary_color_hex', '#ffcc00' );
		$this->assertNotFalse( has_action( 'shutdown', [ Emails::class, 'update_queued_email_templates' ] ) );
		Emails::update_queued_email_templates();

		$this->assertSame(
			'<a style="background:#222222;color:white">A</a><a style="background:#ffcc00;color:black">B</a>',
			get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true )
		);
	}

	/**
	 * Test that emails showing the default secondary color follow the first one a site saves.
	 */
	public function test_email_template_color_swap_from_default_secondary() {
		$default = function_exists( 'newspack_get_secondary_color' ) ? newspack_get_secondary_color() : '#666666';
		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<a style="background:' . $default . '">A</a>' );

		Emails::maybe_update_email_templates(
			[ 'primary_color_hex' => '#3366cc' ],
			[
				'primary_color_hex'   => '#3366cc',
				'secondary_color_hex' => '#ffcc00',
			]
		);

		$this->assertSame( '<a style="background:#ffcc00">A</a>', get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * Test that emails showing the Newspack theme's default colors follow the first
	 * primary and secondary colors a site saves, one theme mod at a time.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_email_template_color_swap_from_default_colors() {
		require_once __DIR__ . '/../mocks/newspack-theme-colors-mock.php';
		remove_theme_mods();
		set_theme_mod( 'header_solid_background', true );
		Emails::update_queued_email_templates();

		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<a style="background:#003da5">A</a><a style="background:#555555">B</a>' );

		set_theme_mod( 'theme_colors', 'custom' );
		set_theme_mod( 'primary_color_hex', '#cc0000' );
		set_theme_mod( 'secondary_color_hex', '#00aa00' );
		Emails::update_queued_email_templates();

		$this->assertSame(
			'<a style="background:#cc0000">A</a><a style="background:#00aa00">B</a>',
			get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true )
		);
	}

	/**
	 * Test that emails follow the first primary color a site saves when it has no
	 * theme mods yet, so WordPress adds the option instead of updating it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_email_template_color_swap_when_theme_mods_are_added() {
		require_once __DIR__ . '/../mocks/newspack-theme-colors-mock.php';
		remove_theme_mods();

		$post_id = self::factory()->post->create(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, '<a style="background:#003da5">A</a>' );

		set_theme_mod( 'primary_color_hex', '#cc0000' );
		Emails::update_queued_email_templates();

		$this->assertSame( '<a style="background:#cc0000">A</a>', get_post_meta( $post_id, \Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * Test that theme mods saved on a theme without default brand colors queue no
	 * update of the emails.
	 */
	public function test_email_templates_update_not_queued_without_default_colors() {
		if ( function_exists( 'newspack_get_primary_color' ) ) {
			$this->markTestSkipped( 'The Newspack theme is loaded.' );
		}
		remove_theme_mods();

		set_theme_mod( 'header_textcolor', '000000' );
		set_theme_mod( 'header_textcolor', 'ffffff' );

		$this->assertFalse( has_action( 'shutdown', [ Emails::class, 'update_queued_email_templates' ] ) );
	}

	/**
	 * Test that the queued update keeps the permissions of the user who saved the colors.
	 *
	 * A scheduled Customizer changeset only acts as that user while it saves each setting.
	 */
	public function test_queued_email_template_update_runs_as_saving_user() {
		$content = '<!-- wp:html --><style>a{color:red}</style><!-- /wp:html -->';
		$admin   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$post_id = self::factory()->post->create(
			[
				'post_type'    => Emails::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			]
		);
		set_theme_mod( 'primary_color_hex', '#ffcc00' );
		set_theme_mod( 'primary_color_hex', '#222222' );

		wp_set_current_user( 0 );
		Emails::update_queued_email_templates();

		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertSame( 0, get_current_user_id() );
	}
}
