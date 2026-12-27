<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ImageCaptionTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Blocks;

/**
 * Featured image captions in the Content Loop and Carousel blocks.
 */
class ImageCaptionTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Attachment with a Media Library caption.
	 *
	 * @var int
	 */
	private $attachment_id;

	/**
	 * Post the attachment is featured on, with a custom caption set.
	 *
	 * @var int
	 */
	private $post_id;

	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		parent::set_up();
		$this->post_id       = self::factory()->post->create();
		$this->attachment_id = self::factory()->attachment->create(
			[
				'post_excerpt' => 'Library caption',
				'post_parent'  => $this->post_id,
			]
		);
		update_post_meta( $this->post_id, 'newspack_post_featured_image_caption_enabled', true );
		update_post_meta( $this->post_id, 'newspack_post_featured_image_caption', 'Custom caption' );
	}

	public function test_custom_caption_replaces_library_caption() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		$this->assertSame( '<figcaption>Custom caption</figcaption>', Blocks::get_image_caption( $this->attachment_id, true, false, $this->post_id ) );
	}

	public function test_custom_caption_ignored_when_toggle_off() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		update_post_meta( $this->post_id, 'newspack_post_featured_image_caption_enabled', false );
		$this->assertSame( '<figcaption>Library caption</figcaption>', Blocks::get_image_caption( $this->attachment_id, true, false, $this->post_id ) );
	}

	public function test_blank_custom_caption_falls_back_to_library_caption() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		update_post_meta( $this->post_id, 'newspack_post_featured_image_caption', '   ' );
		$this->assertSame( '<figcaption>Library caption</figcaption>', Blocks::get_image_caption( $this->attachment_id, true, false, $this->post_id ) );
	}

	public function test_custom_caption_is_filtered_to_post_html() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		update_post_meta( $this->post_id, 'newspack_post_featured_image_caption', '<a href="https://example.test/">Photo desk</a><img src=x onerror="alert(1)">' );
		$this->assertSame( '<figcaption><a href="https://example.test/">Photo desk</a><img src="x"></figcaption>', Blocks::get_image_caption( $this->attachment_id, true, false, $this->post_id ) );
	}

	public function test_custom_caption_hidden_when_block_hides_captions() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		$this->assertSame( '', Blocks::get_image_caption( $this->attachment_id, false, true, $this->post_id ) );
	}
}
