<?php
/**
 * Tests for sizing email images to the cell that holds them (NPPD-2742).
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Image_Sizing;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

/**
 * Gallery and media-text images carry a pixel width the Word engine will use.
 */
class Test_WC_Renderer_Image_Sizing extends WP_UnitTestCase {

	/**
	 * The content column the package lays a newsletter out in.
	 */
	const LAYOUT_WIDTH = 612;

	/**
	 * Boot the WC editor package so render_wc() can render newsletters.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
	}

	/**
	 * Remove uploaded images; the database rollback leaves files.
	 */
	public function tear_down() {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * A cell's declared percentage and padding resolve to a pixel width.
	 *
	 * @param string $style    Cell style.
	 * @param int    $expected Expected image width.
	 * @dataProvider cell_widths
	 */
	public function test_cell_width_resolves_to_pixels( string $style, int $expected ) {
		$html   = '<table><tr><td style="' . $style . '"><img src="https://example.test/a.jpg"></td></tr></table>';
		$sized  = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );
		$widths = [];
		preg_match_all( '/<img\b[^>]*\bwidth="(\d+)"/', $sized, $widths );
		$this->assertSame( [ (string) $expected ], $widths[1] );
	}

	/**
	 * Cell styles and the width each leaves for its image in a 612px layout.
	 *
	 * @return array<string,array{0:string,1:int}>
	 */
	public function cell_widths(): array {
		return [
			'three columns, 8px padding' => [ 'width: 33.33%; padding: 8px; vertical-align: top;', 187 ],
			'half, 10px padding'         => [ 'width: 50%; padding: 10px; vertical-align: middle;', 286 ],
			'full width, 8px padding'    => [ 'width: 100%; padding: 8px;', 596 ],
			'no padding declared'        => [ 'width: 25%;', 153 ],
			'shorthand, two values'      => [ 'width: 33.33%; padding: 8px 24px;', 155 ],
			'shorthand, four values'     => [ 'width: 50%; padding: 1px 2px 3px 4px;', 300 ],
			'longhand wins'              => [ 'width: 50%; padding: 10px; padding-left: 40px;', 256 ],
			'percentage padding'         => [ 'width: 50%; padding: 0 8%;', 208 ],
			'unresolvable padding'       => [ 'width: 50%; padding: var(--wp--preset--spacing--20);', 306 ],
		];
	}

	/**
	 * An image's own dimensions set the proportions of its new height.
	 */
	public function test_height_follows_the_source_proportions() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;"><img width="1200" height="800" src="https://example.test/a.jpg"></td></tr></table>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertSame( 1, preg_match( '/<img\b[^>]*\bwidth="(\d+)"[^>]*\bheight="(\d+)"|<img\b[^>]*\bheight="(\d+)"[^>]*\bwidth="(\d+)"/', $sized ), 'The image carries both dimensions: ' . $sized );
		preg_match( '/\bwidth="(\d+)"/', $sized, $width );
		preg_match( '/\bheight="(\d+)"/', $sized, $height );
		$this->assertSame( '286', $width[1], 'Width is the cell content width.' );
		$this->assertSame( '191', $height[1], 'Height keeps the 3:2 proportions.' );
	}

	/**
	 * A resized file's name supplies proportions when the image carries no dimensions.
	 */
	public function test_height_falls_back_to_the_resized_file_name() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/photo-1024x683.jpg"></td></tr></table>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="187"', $sized );
		$this->assertStringContainsString( 'height="125"', $sized, 'Height keeps the 1024x683 proportions: ' . $sized );
	}

	/**
	 * An image's own dimensions win over its file name.
	 */
	public function test_own_dimensions_win_over_the_file_name() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;"><img width="1200" height="800" src="https://example.test/photo-1024x683.jpg"></td></tr></table>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'height="191"', $sized, 'Height follows the 3:2 attributes, not the 1024x683 name: ' . $sized );
	}

	/**
	 * An image with no dimensions of its own gets a width and no height.
	 */
	public function test_image_without_dimensions_gets_width_only() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/a.jpg"></td></tr></table>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="187"', $sized );
		$this->assertDoesNotMatchRegularExpression( '/<img\b[^>]*\bheight=/', $sized, 'No height is invented without proportions to use.' );
	}

	/**
	 * A cell's width stops at the cell's closing tag.
	 */
	public function test_cell_width_does_not_outlive_its_cell() {
		$html  = '<table><tr><td style="width: 50%;"><img src="https://example.test/a.jpg"></td></tr></table>'
			. '<img src="https://example.test/b.jpg">';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertSame( 1, preg_match_all( '/<img\b[^>]*\bwidth=/', $sized ), 'Only the image inside the cell is sized: ' . $sized );
	}

	/**
	 * Every image in a cell takes the cell's width.
	 */
	public function test_every_image_in_a_cell_is_sized() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;">'
			. '<img src="https://example.test/a.jpg"><img src="https://example.test/b.jpg">'
			. '</td></tr></table>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );
		$widths = [];
		preg_match_all( '/<img\b[^>]*\bwidth="(\d+)"/', $sized, $widths );

		$this->assertSame( [ '187', '187' ], $widths[1], 'Both images are sized: ' . $sized );
	}

	/**
	 * Upper-case markup is sized like any other.
	 */
	public function test_upper_case_markup_is_sized() {
		$html  = '<TABLE><TR><TD STYLE="width: 50%; padding: 10px;"><IMG SRC="https://example.test/a.jpg"></TD></TR></TABLE>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="286"', $sized, 'The pass does not skip on tag case: ' . $sized );
	}

	/**
	 * A query string can resize the bytes served, so the file name supplies no proportions.
	 */
	public function test_resizing_query_string_leaves_the_height_alone() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/photo-1024x683.jpg?resize=400,400&crop=1"></td></tr></table>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="187"', $sized );
		$this->assertDoesNotMatchRegularExpression( '/<img\b[^>]*\bheight=/', $sized, 'No height is taken from a file name the query string overrides: ' . $sized );
	}

	/**
	 * Markup the pass has no business touching is returned as it came.
	 *
	 * @param string $html         HTML.
	 * @param int    $layout_width Layout width.
	 * @dataProvider untouched
	 */
	public function test_unqualified_markup_is_untouched( string $html, int $layout_width ) {
		$this->assertSame( $html, Image_Sizing::size_cells( $html, $layout_width ) );
	}

	/**
	 * Cases the pass leaves alone.
	 *
	 * @return array<string,array{0:string,1:int}>
	 */
	public function untouched(): array {
		return [
			'cell width in px, not a percentage' => [ '<td style="width: 200px;"><img src="https://example.test/a.jpg"></td>', self::LAYOUT_WIDTH ],
			'no cell at all'                     => [ '<div><img src="https://example.test/a.jpg"></div>', self::LAYOUT_WIDTH ],
			'no images'                          => [ '<td style="width: 50%;"><p>Text.</p></td>', self::LAYOUT_WIDTH ],
			'unknown layout width'               => [ '<td style="width: 50%;"><img src="https://example.test/a.jpg"></td>', 0 ],
		];
	}

	/**
	 * A gallery's images are sized to their cells, not to the source files.
	 */
	public function test_gallery_images_are_sized_to_their_cells() {
		$html = $this->render( $this->gallery_markup( 3 ) );

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$widths = $this->content_image_widths( $html );
		$this->assertSame( [ 187, 187, 187 ], $widths, 'Each gallery image fills its padded third of the 612px column: ' . $html );
	}

	/**
	 * A gallery inside a column is sized to that column.
	 *
	 * The engine resolves a width per block instance, so a nested gallery's cells are a
	 * share of the column. Resolving them against the whole email instead leaves the images
	 * about twice the width of the column they sit in.
	 */
	public function test_nested_gallery_images_are_sized_to_their_column() {
		$html = $this->render(
			'<!-- wp:columns --><div class="wp-block-columns">'
			. '<!-- wp:column --><div class="wp-block-column">' . $this->gallery_markup( 3 ) . '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>Beside the gallery.</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
		);

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$widths = $this->content_image_widths( $html );
		// The engine resolves the nested gallery at 290px, half of 612 less the 32px block
		// gap, so each cell's padded third leaves 80.
		$this->assertSame( [ 80, 80, 80 ], $widths, 'Each nested gallery image fills its padded third of the 290px column: ' . $html );
	}

	/**
	 * A media-text image is sized to its half of the row.
	 */
	public function test_media_text_image_is_sized_to_its_cell() {
		$id  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$src = esc_url( wp_get_attachment_url( $id ) );

		$html = $this->render(
			'<!-- wp:media-text {"mediaId":' . $id . ',"mediaType":"image","mediaWidth":50} -->'
			. '<div class="wp-block-media-text is-stacked-on-mobile">'
			. '<figure class="wp-block-media-text__media"><img width="1200" height="800" src="' . $src . '" alt="" class="wp-image-' . $id . ' size-full"/></figure>'
			. '<div class="wp-block-media-text__content"><!-- wp:paragraph --><p>Beside the image.</p><!-- /wp:paragraph --></div>'
			. '</div><!-- /wp:media-text -->'
		);

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$widths = $this->content_image_widths( $html );
		$this->assertSame( [ 286 ], $widths, 'The media image fills its padded half of the 612px column: ' . $html );
	}

	/**
	 * Gallery markup over freshly uploaded attachments.
	 *
	 * @param int $columns Columns, one image each.
	 * @return string Block markup.
	 */
	private function gallery_markup( int $columns ): string {
		$images = [];
		foreach ( range( 1, $columns ) as $ignored ) {
			$id       = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
			$src      = esc_url( wp_get_attachment_url( $id ) );
			$images[] = '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full"} --><figure class="wp-block-image size-full"><img src="' . $src . '" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		}

		return '<!-- wp:gallery {"columns":' . $columns . ',"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-' . $columns . '">'
			. implode( '', $images )
			. '</figure><!-- /wp:gallery -->';
	}

	/**
	 * Render newsletter content through the WC engine.
	 *
	 * @param string $content Block markup.
	 * @return string Rendered email HTML.
	 */
	private function render( string $content ): string {
		$post_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_title'   => 'Image sizing newsletter',
				'post_content' => wp_slash( $content ),
			]
		);
		return Renderer_Controller::render_wc( get_post( $post_id ) );
	}

	/**
	 * Widths of every `<img>` in the HTML, less the open-tracking pixel and the site logo.
	 *
	 * @param string $html HTML.
	 * @return int[]
	 */
	private function content_image_widths( string $html ): array {
		preg_match_all( '/<img\b(?![^>]*\bclass="[^"]*custom-logo)[^>]*\bwidth="(\d+)"/', $html, $matches );
		return array_values( array_filter( array_map( 'intval', $matches[1] ), fn( $width ) => $width > 1 ) );
	}
}
