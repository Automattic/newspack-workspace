<?php
/**
 * Tests the AMP Polyfills.
 *
 * @package Newspack\Tests
 */

use Newspack\AMP_Polyfills;

/**
 * Tests the AMP Polyfills.
 */
class Newspack_AMP_Polyfills extends WP_UnitTestCase {

	/**
	 * Data provider for test_amp_polyfills_image.
	 *
	 * @return array
	 */
	public function image_data() {
		return [
			[
				'<amp-img src="https://example.com/image.jpg" width="100" height="100"></amp-img>',
				'<img src="https://example.com/image.jpg" width="100" height="100" />',
			],
			[
				'<amp-img class="test" src="https://example.com/image.jpg" width="100" height="100">something inside</amp-img>',
				'<img class="test" src="https://example.com/image.jpg" width="100" height="100" />',
			],
			[
				'<amp-img src="https://example.com/image.jpg"></amp-img><p>something</p><amp-img src="https://example.com/image.jpg"></amp-img>something',
				'<img src="https://example.com/image.jpg" /><p>something</p><img src="https://example.com/image.jpg" />something',
			],

		];
	}

	/**
	 * Tests the image polyfill.
	 *
	 * @param string $input Input content.
	 * @param string $expected Expected output.
	 * @return void
	 * @dataProvider image_data
	 */
	public function test_amp_polyfills_image( $input, $expected ) {
		$this->assertSame( $expected, AMP_Polyfills::amp_tags( $input ) );
	}

	/**
	 * Data provider for test_amp_polyfills_iframe.
	 *
	 * @return array
	 */
	public function iframe_data() {
		return [
			[
				'<amp-iframe src="https://example.com/image.jpg" width="100" height="100"></amp-iframe>',
				'<iframe src="https://example.com/image.jpg" width="100" height="100"></iframe>',
			],
			[
				'<amp-iframe class="test" src="https://example.com/image.jpg" width="100" height="100"></amp-iframe>',
				'<iframe class="test" src="https://example.com/image.jpg" width="100" height="100"></iframe>',
			],
			[
				'<amp-iframe src="https://example.com/image.jpg"></amp-iframe><p>something</p><amp-iframe src="https://example.com/image.jpg"></amp-iframe>something',
				'<iframe src="https://example.com/image.jpg"></iframe><p>something</p><iframe src="https://example.com/image.jpg"></iframe>something',
			],
			[
				'<amp-iframe src="https://example.com/image.jpg" width="100" height="100"><amp-img src="https://example.com/image.jpg" width="100" height="100"></amp-img></amp-iframe>',
				'<iframe src="https://example.com/image.jpg" width="100" height="100"></iframe>',
			],
		];
	}

	/**
	 * Tests the image polyfill.
	 *
	 * @param string $input Input content.
	 * @param string $expected Expected output.
	 * @return void
	 * @dataProvider iframe_data
	 */
	public function test_amp_polyfills_iframe( $input, $expected ) {
		$this->assertSame( $expected, AMP_Polyfills::amp_tags( $input ) );
	}

	/**
	 * Data provider for test_amp_polyfills_youtube.
	 *
	 * @return array
	 */
	public function youtube_data() {
		return [
			[
				'<amp-youtube data-videoid="mGENRKrdoGY" layout="responsive" width="480" height="270" ></amp-youtube>',
				'<div><div><!-- wp:embed {"url":"https://www.youtube.com/watch?v=mGENRKrdoGY","type":"video","providerNameSlug":"youtube","responsive":true,"className":"wp-embed-aspect-16-9 wp-has-aspect-ratio"} -->
                            <figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">
                            https://www.youtube.com/watch?v=mGENRKrdoGY
                            </div></figure>
                        <!-- /wp:embed --></div></div>',
			],

		];
	}

	/**
	 * Tests the image polyfill.
	 *
	 * @param string $input Input content.
	 * @param string $expected Expected output.
	 * @return void
	 * @dataProvider youtube_data
	 */
	public function test_amp_polyfills_youtube( $input, $expected ) {
		$actual = preg_replace( '/\s+/', '', AMP_Polyfills::amp_tags( $input ) );
		$this->assertSame( preg_replace( '/\s+/', '', $expected ), $actual );
	}

	/**
	 * An image block with the AMP lightbox and core's lightbox set as given.
	 *
	 * @param bool $core_lightbox Whether core's lightbox is enabled on the block.
	 * @return string Rendered block.
	 */
	private function render_amp_lightbox_image( $core_lightbox ) {
		$attrs = wp_json_encode(
			[
				'ampLightbox' => true,
				'lightbox'    => [ 'enabled' => $core_lightbox ],
			]
		);
		return do_blocks( '<!-- wp:image ' . $attrs . ' --><figure class="wp-block-image"><img src="https://example.com/image.jpg" alt=""/></figure><!-- /wp:image -->' );
	}

	/**
	 * An image core already opens in its lightbox doesn't get the AMP lightbox too.
	 */
	public function test_amp_lightbox_skips_core_lightbox_images() {
		$html = $this->render_amp_lightbox_image( true );

		$this->assertStringContainsString( 'wp-lightbox-container', $html );
		$this->assertStringNotContainsString( 'data-lightbox', $html );
	}

	/**
	 * An image without core's lightbox still gets the AMP lightbox.
	 */
	public function test_amp_lightbox_without_core_lightbox() {
		$html = $this->render_amp_lightbox_image( false );

		$this->assertStringNotContainsString( 'wp-lightbox-container', $html );
		$this->assertStringContainsString( '<figure data-lightbox', $html );
	}

	/**
	 * A link in the caption, such as a linked image credit, doesn't stop the AMP lightbox.
	 */
	public function test_amp_lightbox_with_linked_credit() {
		$attachment_id = self::factory()->attachment->create_object( 'image.jpg', 0, [ 'post_mime_type' => 'image/jpeg' ] );
		update_post_meta( $attachment_id, '_media_credit', 'Jane Doe' );
		update_post_meta( $attachment_id, '_media_credit_url', 'https://example.com/jane' );
		$attrs = wp_json_encode(
			[
				'id'          => $attachment_id,
				'ampLightbox' => true,
				'lightbox'    => [ 'enabled' => false ],
			]
		);
		$html  = do_blocks( '<!-- wp:image ' . $attrs . ' --><figure class="wp-block-image"><img src="https://example.com/image.jpg" alt="" class="wp-image-' . $attachment_id . '"/></figure><!-- /wp:image -->' );

		$this->assertStringContainsString( 'href="https://example.com/jane"', $html );
		$this->assertStringContainsString( '<figure data-lightbox', $html );
	}

	/**
	 * An image wrapped in a link doesn't get the AMP lightbox.
	 */
	public function test_amp_lightbox_skips_linked_images() {
		$html = do_blocks( '<!-- wp:image {"ampLightbox":true,"linkDestination":"custom"} --><figure class="wp-block-image"><a href="https://example.com/"><img src="https://example.com/image.jpg" alt=""/></a></figure><!-- /wp:image -->' );

		$this->assertStringNotContainsString( 'data-lightbox', $html );
	}
}
