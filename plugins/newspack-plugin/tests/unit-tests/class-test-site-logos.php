<?php
/**
 * Tests for the site's logos and the Site Logo block.
 *
 * @package Newspack\Tests
 */

use Newspack\Blocks\Site_Logo\Site_Logo_Block;
use Newspack\Site_Logos;

/**
 * Site logos test case.
 *
 * @group site-logos
 * @covers \Newspack\Site_Logos
 * @covers \Newspack\Blocks\Site_Logo\Site_Logo_Block
 */
class Newspack_Test_Site_Logos extends WP_UnitTestCase {

	/**
	 * Attachment IDs by slot.
	 *
	 * @var array
	 */
	private $ids = [];

	/**
	 * Setup.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'blogname', 'The Riverbend Gazette' );
		foreach ( [ 'logo', 'logo-reversed', 'alt', 'alt-reversed' ] as $slot ) {
			$this->ids[ $slot ] = $this->create_image( $slot . '.png' );
		}
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( Site_Logo_Block::BLOCK_NAME ) ) {
			Site_Logo_Block::register_block();
		}
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_theme_mod( 'custom_logo' );
		remove_theme_support( \Newspack\Dark_Mode::THEME_SUPPORT );
		remove_theme_support( \Newspack\Newspack_UI_Theme_Style::THEME_SUPPORT );
		parent::tear_down();
	}

	/**
	 * Create an image attachment, 400 by 100 pixels.
	 *
	 * @param string $file File name.
	 * @return int Attachment ID.
	 */
	private function create_image( $file ) {
		$id = self::factory()->attachment->create_object( $file, 0, [ 'post_mime_type' => 'image/png' ] );
		wp_update_attachment_metadata(
			$id,
			[
				'file'   => $file,
				'width'  => 400,
				'height' => 100,
			]
		);
		return $id;
	}

	/**
	 * Set the logos of the given slots.
	 *
	 * @param string[] $slots Slots.
	 */
	private function set_logos( array $slots ) {
		foreach ( $slots as $slot ) {
			if ( 'logo' === $slot ) {
				set_theme_mod( 'custom_logo', $this->ids[ $slot ] );
			} else {
				update_option( Site_Logos::OPTIONS[ $slot ], $this->ids[ $slot ] );
			}
		}
	}

	/**
	 * Turn dark mode on, as a block theme that has one would.
	 */
	private function enable_dark_mode() {
		require_once dirname( __DIR__ ) . '/mocks/dark-mode-theme-mock.php';
		add_theme_support( \Newspack\Dark_Mode::THEME_SUPPORT );
		add_theme_support( \Newspack\Newspack_UI_Theme_Style::THEME_SUPPORT );
		$this->assertTrue( \Newspack\Dark_Mode::is_enabled() );
	}

	/**
	 * Render the block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	private function render( array $attributes = [] ) {
		return do_blocks( '<!-- wp:newspack/site-logo ' . ( $attributes ? wp_json_encode( $attributes ) . ' ' : '' ) . '/-->' );
	}

	/**
	 * What each slot shows, by the logos that are set.
	 *
	 * @return array
	 */
	public function data_resolve() {
		return [
			'only logo'                       => [ [ 'logo' ], [ 'logo', 'logo', 'logo', 'logo' ] ],
			'only reversed'                   => [ [ 'logo-reversed' ], [ 'logo-reversed', 'logo-reversed', null, 'logo-reversed' ] ],
			'both versions'                   => [ [ 'logo', 'logo-reversed' ], [ 'logo', 'logo-reversed', 'logo', 'logo-reversed' ] ],
			'alt without its reversed'        => [ [ 'logo', 'alt' ], [ 'logo', 'logo', 'alt', 'alt' ] ],
			'reversed is closer than the alt' => [ [ 'logo', 'logo-reversed', 'alt' ], [ 'logo', 'logo-reversed', 'alt', 'logo-reversed' ] ],
			'none'                            => [ [], [ null, null, null, null ] ],
		];
	}

	/**
	 * A slot without a logo shows the closest one.
	 *
	 * @dataProvider data_resolve
	 *
	 * @param string[] $set      Slots that are set.
	 * @param array    $expected Slot shown for each slot.
	 */
	public function test_resolve( $set, $expected ) {
		$this->set_logos( $set );
		foreach ( [ 'logo', 'logo-reversed', 'alt', 'alt-reversed' ] as $index => $slot ) {
			$shown = $expected[ $index ];
			$this->assertSame( $shown ? $this->ids[ $shown ] : 0, Site_Logos::resolve( $slot ), $slot );
		}
	}

	/**
	 * An unknown slot is the main logo.
	 */
	public function test_unknown_slot() {
		$this->set_logos( [ 'logo', 'logo-reversed' ] );
		$this->assertSame( $this->ids['logo'], Site_Logos::resolve( 'nope' ) );
		$this->assertSame( 'logo-reversed', Site_Logos::counterpart( 'nope' ) );
	}

	/**
	 * A filter can replace the whole set, and cannot add slots or leave one out.
	 */
	public function test_filter_replaces_the_set() {
		$this->set_logos( [ 'logo', 'logo-reversed', 'alt' ] );
		$brand = function () {
			return [
				'logo'  => (string) $this->ids['alt-reversed'],
				'other' => 5,
			];
		};
		add_filter( 'newspack_site_logos', $brand );
		$this->assertSame(
			[
				'logo'          => $this->ids['alt-reversed'],
				'logo-reversed' => 0,
				'alt'           => 0,
				'alt-reversed'  => 0,
			],
			Site_Logos::get_ids()
		);
		remove_filter( 'newspack_site_logos', $brand );
	}

	/**
	 * Deleting an image empties its slot.
	 */
	public function test_deleted_attachment_is_forgotten() {
		$this->set_logos( [ 'logo-reversed', 'alt' ] );
		wp_delete_attachment( $this->ids['logo-reversed'], true );
		$this->assertFalse( get_option( 'newspack_logo_reversed' ) );
		$this->assertSame( $this->ids['alt'], (int) get_option( 'newspack_logo_alt' ) );
	}

	/**
	 * The logos can be saved through the site settings endpoint, by administrators only.
	 */
	public function test_settings_endpoint() {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_param( 'newspack_logo_reversed', $this->ids['logo-reversed'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		$this->assertSame( 0, (int) get_option( 'newspack_logo_reversed' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( $this->ids['logo-reversed'], rest_do_request( $request )->get_data()['newspack_logo_reversed'] );

		$request->set_param( 'newspack_logo_reversed', null );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 0, (int) get_option( 'newspack_logo_reversed' ) );
		$wp_rest_server = null;
	}

	/**
	 * Theme and Brand reads and saves the logos.
	 */
	public function test_wizard_settings() {
		$this->assertTrue( Site_Logos::update_wizard_setting( false, 'newspack_logo_alt', [ 'id' => $this->ids['alt'] ] ) );
		$settings = Site_Logos::add_wizard_settings( [] );
		$this->assertSame( $this->ids['alt'], $settings['newspack_logo_alt']['id'] );
		$this->assertSame( 400, $settings['newspack_logo_alt']['width'] );
		$this->assertNull( $settings['newspack_logo_reversed'] );

		$this->assertTrue( Site_Logos::update_wizard_setting( false, 'newspack_logo_alt', null ) );
		$this->assertFalse( get_option( 'newspack_logo_alt' ) );
		$this->assertFalse( Site_Logos::update_wizard_setting( false, 'custom_logo', [ 'id' => 1 ] ) );
	}

	/**
	 * Without dark mode the block prints the logo it shows, once.
	 */
	public function test_block_prints_one_image_without_dark_mode() {
		$this->set_logos( [ 'logo', 'logo-reversed' ] );
		$html = $this->render( [ 'logo' => 'logo-reversed' ] );
		$this->assertSame( 1, substr_count( $html, '<img' ) );
		$this->assertStringContainsString( 'logo-reversed.png', $html );
		$this->assertStringContainsString( 'alt="The Riverbend Gazette"', $html );
		$this->assertStringContainsString( 'width="120"', $html );
		$this->assertStringContainsString( 'height="30"', $html );
		$this->assertStringNotContainsString( Site_Logos::LIGHT_CLASS, $html );
	}

	/**
	 * The block shows nothing until the site has a logo.
	 */
	public function test_block_without_a_logo() {
		$this->assertSame( '', $this->render() );
	}

	/**
	 * The link follows the block's settings and the home page filter.
	 */
	public function test_block_link() {
		$this->set_logos( [ 'logo' ] );
		$brand_home = function () {
			return 'https://example.com/brand/';
		};
		add_filter( 'newspack_site_title_url', $brand_home );
		$html = $this->render( [ 'linkTarget' => '_blank' ] );
		remove_filter( 'newspack_site_title_url', $brand_home );

		$this->assertStringContainsString( 'href="https://example.com/brand/"', $html );
		$this->assertStringContainsString( 'target="_blank"', $html );
		$this->assertStringContainsString( 'aria-label="The Riverbend Gazette (opens in a new tab)"', $html );
		$this->assertStringNotContainsString( '<a', $this->render( [ 'isLink' => false ] ) );
	}

	/**
	 * With dark mode the block prints both versions, under one name.
	 */
	public function test_block_switches_in_dark_mode() {
		$this->enable_dark_mode();
		$this->set_logos( [ 'logo', 'logo-reversed' ] );

		$html = $this->render( [ 'width' => 200 ] );
		$this->assertSame( 2, substr_count( $html, '<img' ) );
		$this->assertSame( 2, substr_count( $html, 'loading="lazy"' ) );
		$this->assertSame( 2, substr_count( $html, 'alt="The Riverbend Gazette"' ) );
		$this->assertSame( 2, substr_count( $html, 'height="50"' ) );
		$this->assertLessThan( strpos( $html, Site_Logos::DARK_CLASS ), strpos( $html, Site_Logos::LIGHT_CLASS ) );

		$kept = $this->render( [ 'inDarkMode' => 'keep' ] );
		$this->assertSame( 1, substr_count( $kept, '<img' ) );
	}

	/**
	 * A logo without another version does not switch.
	 */
	public function test_block_with_one_logo_does_not_switch() {
		$this->enable_dark_mode();
		$this->set_logos( [ 'logo' ] );
		$this->assertSame( 1, substr_count( $this->render(), '<img' ) );
	}

	/**
	 * Core's block switches too.
	 */
	public function test_core_block_switches() {
		$this->set_logos( [ 'logo' ] );
		$block = '<!-- wp:site-logo {"width":100} /-->';
		$this->assertSame( 1, substr_count( do_blocks( $block ), '<img' ) );

		$this->enable_dark_mode();
		$this->set_logos( [ 'logo-reversed' ] );
		$html = do_blocks( $block );
		$this->assertSame( 2, substr_count( $html, '<img' ) );
		$this->assertSame( 1, substr_count( $html, '<a ' ) );
		$this->assertStringContainsString( 'logo-reversed.png', $html );
	}

	/**
	 * An email gets one image.
	 */
	public function test_email_gets_one_image() {
		$this->enable_dark_mode();
		$this->set_logos( [ 'logo', 'logo-reversed' ] );
		Site_Logos::start_email_render();
		$html = $this->render();
		$core = do_blocks( '<!-- wp:site-logo /-->' );
		Site_Logos::end_email_render();
		$this->assertSame( 1, substr_count( $html, '<img' ) );
		$this->assertSame( 1, substr_count( $core, '<img' ) );
		$this->assertSame( 2, substr_count( $this->render(), '<img' ) );
	}

	/**
	 * Newsletters accept the block, and leave other blocks to their own renderer.
	 */
	public function test_newsletters_hooks() {
		$this->assertSame( [ 'core/image', 'newspack/site-logo' ], Site_Logo_Block::allow_in_newsletters( [ 'core/image' ] ) );
		$this->assertNull( Site_Logo_Block::render_mjml( null, [ 'blockName' => 'core/image' ] ) );
		$this->assertSame( '<x/>', Site_Logo_Block::render_mjml( '<x/>', [ 'blockName' => 'newspack/site-logo' ] ) );
	}
}
