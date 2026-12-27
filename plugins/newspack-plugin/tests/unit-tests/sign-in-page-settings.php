<?php
/**
 * Tests for the sign-in page settings.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\Reader_Activation;
use Newspack\Sign_In_Page;

/**
 * Publishers choose whether readers sign in through the modal or on a page,
 * and which logo and image that page shows.
 *
 * @group Sign_In_Page
 */
class Newspack_Test_Sign_In_Page_Settings extends WP_UnitTestCase {
	/**
	 * Set up a native account page.
	 */
	public function set_up() {
		parent::set_up();
		if ( My_Account::woocommerce_owns_shell() ) {
			$this->markTestSkipped( 'WooCommerce is active; native path not exercised.' );
		}
		$this->set_permalink_structure( '/%postname%/' );
		$account_page_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_name'  => 'my-account',
				'post_title' => 'My Account',
			]
		);
		update_option( My_Account::PAGE_ID_OPTION, $account_page_id );
	}

	/**
	 * Create an image attachment.
	 *
	 * @return int Attachment ID.
	 */
	private function create_image() {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	/**
	 * The modal stays the default, with no logo or image and the image on the right.
	 */
	public function test_defaults() {
		$this->assertSame( 'modal', Reader_Activation::get_setting( 'sign_in_display' ) );
		$this->assertSame( 0, Reader_Activation::get_setting( 'sign_in_logo' ) );
		$this->assertSame( 0, Reader_Activation::get_setting( 'sign_in_image' ) );
		$this->assertSame( 'right', Reader_Activation::get_setting( 'sign_in_image_position' ) );
	}

	/**
	 * Only the modal and the page are valid displays.
	 */
	public function test_display_rejects_unknown_values() {
		Reader_Activation::update_setting( 'sign_in_display', 'popup' );
		$this->assertSame( 'modal', Reader_Activation::get_setting( 'sign_in_display' ) );

		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$this->assertSame( 'page', Reader_Activation::get_setting( 'sign_in_display' ) );

		Reader_Activation::update_setting( 'sign_in_display', 'popup' );
		$this->assertSame( 'page', Reader_Activation::get_setting( 'sign_in_display' ) );
	}

	/**
	 * Only left and right are valid image positions.
	 */
	public function test_position_rejects_unknown_values() {
		Reader_Activation::update_setting( 'sign_in_image_position', 'top' );
		$this->assertSame( 'right', Reader_Activation::get_setting( 'sign_in_image_position' ) );

		Reader_Activation::update_setting( 'sign_in_image_position', 'left' );
		$this->assertSame( 'left', Reader_Activation::get_setting( 'sign_in_image_position' ) );

		Reader_Activation::update_setting( 'sign_in_image_position', 'top' );
		$this->assertSame( 'left', Reader_Activation::get_setting( 'sign_in_image_position' ) );
	}

	/**
	 * The logo and image only store image attachments.
	 */
	public function test_images_must_be_image_attachments() {
		$document_id = self::factory()->attachment->create(
			[
				'post_mime_type' => 'application/pdf',
				'file'           => 'document.pdf',
			]
		);
		$post_id     = self::factory()->post->create();
		$image_id    = $this->create_image();

		foreach ( [ 'sign_in_logo', 'sign_in_image' ] as $key ) {
			foreach ( [ $document_id, $post_id, -3 ] as $invalid ) {
				Reader_Activation::update_setting( $key, $invalid );
				$this->assertSame( 0, Reader_Activation::get_setting( $key ), "$key stored $invalid" );
			}

			Reader_Activation::update_setting( $key, $image_id );
			$this->assertSame( $image_id, Reader_Activation::get_setting( $key ) );
		}
	}

	/**
	 * The page is only active in page mode with Audience Management on.
	 */
	public function test_is_active_needs_page_mode_and_reader_activation() {
		$this->assertFalse( Sign_In_Page::is_active() );

		Reader_Activation::update_setting( 'sign_in_display', 'page' );
		$this->assertTrue( Sign_In_Page::is_active() );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertFalse( Sign_In_Page::is_active() );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
	}

	/**
	 * The media carries each attachment's ID and full-size URL.
	 */
	public function test_get_media_returns_ids_and_urls() {
		$this->assertSame(
			[
				'logo'  => null,
				'image' => null,
			],
			Sign_In_Page::get_media()
		);

		$logo_id  = $this->create_image();
		$image_id = $this->create_image();
		Reader_Activation::update_setting( 'sign_in_logo', $logo_id );
		Reader_Activation::update_setting( 'sign_in_image', $image_id );

		$this->assertSame(
			[
				'logo'  => [
					'id'  => $logo_id,
					'url' => wp_get_attachment_image_url( $logo_id, 'full' ),
				],
				'image' => [
					'id'  => $image_id,
					'url' => wp_get_attachment_image_url( $image_id, 'full' ),
				],
			],
			Sign_In_Page::get_media()
		);
	}
}
