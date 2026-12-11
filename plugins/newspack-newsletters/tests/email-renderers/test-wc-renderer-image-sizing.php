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
	 * Run the sizing pass, measuring every fixture image as a 4000px original: the large
	 * unsuffixed file the fixtures stand in for.
	 *
	 * @param string $html         Markup.
	 * @param int    $layout_width Layout width in px.
	 * @return string
	 */
	private function size_cells( string $html, int $layout_width ): string {
		preg_match_all( '/\bsrc="(https:\/\/example\.test\/[^"]+)"/i', $html, $srcs );

		return Image_Sizing::size_cells( $html, $layout_width, false, array_fill_keys( $srcs[1], 4000 ) );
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
		$sized  = $this->size_cells( $html, self::LAYOUT_WIDTH );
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
			'upper-case unit'            => [ 'width: 50%; padding: 10PX;', 286 ],
			'last shorthand wins'        => [ 'width: 50%; padding: 10px; padding: 40px;', 226 ],
			'shorthand after a longhand' => [ 'width: 50%; padding-left: 40px; padding: 10px;', 286 ],
			'important is dropped'       => [ 'width: 50%; padding: 8px !important;', 290 ],
		];
	}

	/**
	 * An image's own dimensions set the proportions of its new height.
	 */
	public function test_height_follows_the_source_proportions() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;"><img width="1200" height="800" src="https://example.test/a.jpg"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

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
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="187"', $sized );
		$this->assertStringContainsString( 'height="125"', $sized, 'Height keeps the 1024x683 proportions: ' . $sized );
	}

	/**
	 * An image's own dimensions win over its file name.
	 */
	public function test_own_dimensions_win_over_the_file_name() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;"><img width="1200" height="800" src="https://example.test/photo-1024x683.jpg"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'height="191"', $sized, 'Height follows the 3:2 attributes, not the 1024x683 name: ' . $sized );
	}

	/**
	 * An image with no dimensions of its own gets a width and no height.
	 */
	public function test_image_without_dimensions_gets_width_only() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/a.jpg"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="187"', $sized );
		$this->assertDoesNotMatchRegularExpression( '/<img\b[^>]*\bheight=/', $sized, 'No height is invented without proportions to use.' );
	}

	/**
	 * A cell's width stops at the cell's closing tag.
	 */
	public function test_cell_width_does_not_outlive_its_cell() {
		$html  = '<table><tr><td style="width: 50%;"><img src="https://example.test/a.jpg"></td></tr></table>'
			. '<img src="https://example.test/b.jpg">';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertSame( 1, preg_match_all( '/<img\b[^>]*\bwidth=/', $sized ), 'Only the image inside the cell is sized: ' . $sized );
	}

	/**
	 * Every image in a cell takes the cell's width.
	 */
	public function test_every_image_in_a_cell_is_sized() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;">'
			. '<img src="https://example.test/a.jpg"><img src="https://example.test/b.jpg">'
			. '</td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );
		$widths = [];
		preg_match_all( '/<img\b[^>]*\bwidth="(\d+)"/', $sized, $widths );

		$this->assertSame( [ '187', '187' ], $widths[1], 'Both images are sized: ' . $sized );
	}

	/**
	 * Upper-case markup is sized like any other.
	 */
	public function test_upper_case_markup_is_sized() {
		$html  = '<TABLE><TR><TD STYLE="width: 50%; padding: 10px;"><IMG SRC="https://example.test/a.jpg"></TD></TR></TABLE>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="286"', $sized, 'The pass does not skip on tag case: ' . $sized );
	}

	/**
	 * A query string can resize the bytes served, so the file name supplies no proportions.
	 */
	public function test_resizing_query_string_leaves_the_height_alone() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/photo-1024x683.jpg?resize=400,400&crop=1"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="187"', $sized );
		$this->assertDoesNotMatchRegularExpression( '/<img\b[^>]*\bheight=/', $sized, 'No height is taken from a file name the query string overrides: ' . $sized );
	}

	/**
	 * A cell wider than the image leaves the image at its own size.
	 *
	 * @param string $img      Image tag.
	 * @param string $expected Expected width attribute.
	 * @dataProvider small_sources
	 */
	public function test_image_is_never_widened_past_its_source( string $img, string $expected ) {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;">' . $img . '</td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		preg_match( '/<img\b[^>]*\bwidth="(\d+)"/', $sized, $width );
		$this->assertSame( $expected, $width[1] ?? '', 'The image keeps its own width inside a 286px cell: ' . $sized );
	}

	/**
	 * Images whose source is narrower than the 286px cell they sit in.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public function small_sources(): array {
		return [
			'own dimensions'         => [ '<img width="150" height="150" src="https://example.test/a.jpg">', '150' ],
			'resized file name'      => [ '<img src="https://example.test/icon-120x80.jpg">', '120' ],
			'source wider than cell' => [ '<img width="1200" height="800" src="https://example.test/a.jpg">', '286' ],
			'percentage width'       => [ '<img width="100%" src="https://example.test/a.jpg">', '286' ],
		];
	}

	/**
	 * A small image keeps its own height along with its own width.
	 */
	public function test_height_follows_a_width_left_at_the_source_size() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;"><img width="150" height="100" src="https://example.test/a.jpg"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="150"', $sized );
		$this->assertStringContainsString( 'height="100"', $sized, 'The height is scaled to the width written on, not to the cell: ' . $sized );
	}

	/**
	 * A cell inside a cell takes its share of the cell above it.
	 */
	public function test_nested_cell_resolves_against_its_parent_cell() {
		$html  = '<table><tr><td style="width: 50%; padding: 0 8%;">'
			. '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/a.jpg"></td></tr></table>'
			. '</td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		// The outer cell leaves 208px (half of 612, less 8% of 612 on each side); a third of
		// that, less 8px of padding on each side, leaves 53.
		$this->assertStringContainsString( 'width="53"', $sized, 'The inner cell takes a third of the outer cell, not of the row: ' . $sized );
	}

	/**
	 * A cell's width comes back once a nested cell closes.
	 */
	public function test_parent_cell_width_returns_after_a_nested_cell() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;">'
			. '<table><tr><td style="width: 50%;"><img src="https://example.test/a.jpg"></td></tr></table>'
			. '<img src="https://example.test/b.jpg">'
			. '</td></tr></table>';
		$sized  = $this->size_cells( $html, self::LAYOUT_WIDTH );
		$widths = [];
		preg_match_all( '/<img\b[^>]*\bwidth="(\d+)"/', $sized, $widths );

		$this->assertSame( [ '143', '286' ], $widths[1], 'The second image is back on the outer cell width: ' . $sized );
	}

	/**
	 * A cell declaring no width of its own is as wide as the cell holding it allows.
	 */
	public function test_cell_without_a_width_passes_its_parent_s_width_down() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;">'
			. '<table><tr><td style="vertical-align: top;">'
			. '<table><tr><td style="width: 50%;"><img src="https://example.test/a.jpg"></td></tr></table>'
			. '</td></tr></table></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="143"', $sized, 'The middle cell hands the outer 286px down, so the inner half is 143: ' . $sized );
	}

	/**
	 * A cell is never read as wider than the cell holding it.
	 *
	 * The engine resolves each block's width against the email, so the cell the package wraps
	 * a nested block in can claim the whole row. Capping it at the containing cell is what
	 * keeps a gallery inside a column off the row's width.
	 */
	public function test_cell_width_is_capped_at_its_parent() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;">'
			. '<table><tr><td width="612px">'
			. '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/a.jpg"></td></tr></table>'
			. '</td></tr></table></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		// The 612px cell is capped at the 286px cell holding it; a padded third of that is 79.
		$this->assertStringContainsString( 'width="79"', $sized, 'The nested width claim is capped at the parent cell: ' . $sized );
	}

	/**
	 * A cell carrying its percentage on the `width` attribute sizes its images.
	 *
	 * The package's column renderer puts a column's width on the attribute, and the
	 * `core/column` override restores the percentage on the versions that strip the unit. A
	 * percentage there is the same share of the containing cell as one in the style.
	 */
	public function test_percentage_on_the_width_attribute_sizes_its_images() {
		$html  = '<table><tr><td width="50%" style="padding: 10px;"><img src="https://example.test/a.jpg"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="286"', $sized, 'The image fills the padded half of the layout: ' . $sized );
	}

	/**
	 * A percentage on the attribute narrows the cells nested inside it.
	 */
	public function test_percentage_attribute_narrows_a_nested_cell() {
		$html  = '<table><tr><td width="50%">'
			. '<table><tr><td style="width: 100%;"><img src="https://example.test/a.jpg"></td></tr></table>'
			. '</td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="306"', $sized, 'The nested cell is a share of the column and not of the email: ' . $sized );
	}

	/**
	 * An image in a cell that declares no percentage width is left alone.
	 *
	 * The package wraps every block in a cell carrying the engine's own width. Those are not
	 * cells it measured a row with, so images sitting straight in one keep the responsive
	 * behavior the package gave them.
	 *
	 * @param string $html HTML.
	 * @dataProvider unmeasured_cells
	 */
	public function test_image_in_an_unmeasured_cell_is_left_alone( string $html ) {
		$this->assertSame( $html, $this->size_cells( $html, self::LAYOUT_WIDTH ) );
	}

	/**
	 * Cells carrying the engine's own figure for a block's width.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function unmeasured_cells(): array {
		return [
			'px width in the style'     => [ '<table><tr><td style="width: 200px;"><img src="https://example.test/a.jpg"></td></tr></table>' ],
			'px width attribute'        => [ '<table><tr><td width="612px"><img src="https://example.test/a.jpg"></td></tr></table>' ],
			'no width declared at all'  => [ '<table><tr><td style="vertical-align: top;"><img src="https://example.test/a.jpg"></td></tr></table>' ],
			'style px over attribute %' => [ '<table><tr><td width="50%" style="width: 200px;"><img src="https://example.test/a.jpg"></td></tr></table>' ],
		];
	}

	/**
	 * An unclosed cell does not carry its width out of the table.
	 */
	public function test_unclosed_cell_does_not_leave_its_table() {
		$html  = '<table><tr><td style="width: 50%;"><img src="https://example.test/a.jpg"></tr></table>'
			. '<img src="https://example.test/b.jpg">';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertSame( 1, preg_match_all( '/<img\b[^>]*\bwidth=/', $sized ), 'Only the image inside the table is sized: ' . $sized );
		$this->assertStringContainsString( 'width="306"', $sized );
	}

	/**
	 * A file name ending in something dimension-shaped supplies no proportions.
	 */
	public function test_dimension_shaped_label_is_not_read_as_pixels() {
		$html  = '<table><tr><td style="width: 33.33%; padding: 8px;"><img src="https://example.test/plan-16x9.jpg"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="187"', $sized, 'The label caps nothing, so the cell width stands: ' . $sized );
		$this->assertDoesNotMatchRegularExpression( '/<img\b[^>]*\bheight=/', $sized, 'And gives no height: ' . $sized );
	}

	/**
	 * A dimension attribute that is not a plain number supplies no proportions.
	 *
	 * A cast would read `100%` as 100 and `auto` as 0, and the first of those gives a ratio
	 * with nothing behind it. The height that came with it goes, since it describes a width
	 * the image no longer carries.
	 *
	 * @param string $img Image tag.
	 * @dataProvider unusable_dimensions
	 */
	public function test_unusable_dimensions_drop_the_height( string $img ) {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;">' . $img . '</td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="286"', $sized );
		$this->assertDoesNotMatchRegularExpression( '/<img\b[^>]*\bheight=/', $sized, 'The height that no longer matches the width is gone: ' . $sized );
	}

	/**
	 * Dimension attributes a cast would turn into a number.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function unusable_dimensions(): array {
		return [
			'percentage width'  => [ '<img width="100%" height="200" src="https://example.test/a.jpg">' ],
			'auto width'        => [ '<img width="auto" height="200" src="https://example.test/a.jpg">' ],
			'percentage height' => [ '<img width="300" height="50%" src="https://example.test/a.jpg">' ],
		];
	}

	/**
	 * A block's padding and border come off the width its images are sized to.
	 *
	 * @param array $parsed_block Parsed block.
	 * @param array $variables    Theme variable values.
	 * @param int   $expected     Expected width.
	 * @dataProvider block_widths
	 */
	public function test_block_width_takes_off_the_block_s_own_spacing( array $parsed_block, array $variables, int $expected ) {
		$this->assertSame( $expected, Image_Sizing::block_width( $parsed_block, self::LAYOUT_WIDTH, $variables ) );
	}

	/**
	 * Parsed blocks and the width each leaves its contents.
	 *
	 * @return array<string,array{0:array,1:array,2:int}>
	 */
	public function block_widths(): array {
		$preset = [
			'attrs' => [
				'style' => [
					'spacing' => [
						'padding' => [
							'left'  => 'var:preset|spacing|50',
							'right' => 'var:preset|spacing|50',
						],
					],
				],
			],
		];

		return [
			'no width resolved, no spacing' => [ [], [], self::LAYOUT_WIDTH ],
			'engine width wins'             => [ [ 'email_attrs' => [ 'width' => '290px' ] ], [], 290 ],
			'px padding'                    => [
				[
					'attrs' => [
						'style' => [
							'spacing' => [
								'padding' => [
									'left'  => '20px',
									'right' => '20px',
								],
							],
						],
					],
				],
				[],
				572,
			],
			'border width'                  => [
				[ 'attrs' => [ 'style' => [ 'border' => [ 'width' => '2px' ] ] ] ],
				[],
				608,
			],
			'scalar padding covers a side'  => [
				[ 'attrs' => [ 'style' => [ 'spacing' => [ 'padding' => '20px' ] ] ] ],
				[],
				572,
			],
			'upper-case unit'               => [
				[
					'attrs' => [
						'style' => [
							'spacing' => [
								'padding' => [
									'left'  => '20PX',
									'right' => '20PX',
								],
							],
						],
					],
				],
				[],
				572,
			],
			'spacing takes the whole width' => [
				[
					'email_attrs' => [ 'width' => '100px' ],
					'attrs'       => [
						'style' => [
							'spacing' => [
								'padding' => [
									'left'  => '60px',
									'right' => '60px',
								],
							],
						],
					],
				],
				[],
				0,
			],
			'negative engine width'         => [ [ 'email_attrs' => [ 'width' => '-20px' ] ], [], 0 ],
			'negative padding counts as 0'  => [
				[
					'email_attrs' => [ 'width' => '300px' ],
					'attrs'       => [ 'style' => [ 'spacing' => [ 'padding' => '-20px' ] ] ],
				],
				[],
				300,
			],
			'preset padding resolves'       => [ $preset, [ '--wp--preset--spacing--50' => '32px' ], 548 ],
			'preset padding, no map'        => [ $preset, [], self::LAYOUT_WIDTH ],
			'preset the map does not carry' => [ $preset, [ '--wp--preset--spacing--20' => '8px' ], self::LAYOUT_WIDTH ],
		];
	}

	/**
	 * Markup the pass has no business touching is returned as it came.
	 *
	 * @param string $html         HTML.
	 * @param int    $layout_width Layout width.
	 * @dataProvider untouched
	 */
	public function test_unqualified_markup_is_untouched( string $html, int $layout_width ) {
		$this->assertSame( $html, $this->size_cells( $html, $layout_width ) );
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
			'padding wider than the cell'        => [ '<table><tr><td style="width: 5%; padding: 20px;"><img src="https://example.test/a.jpg"></td></tr></table>', self::LAYOUT_WIDTH ],
			'source width unknown'               => [ '<td style="width: 50%;"><img src="https://example.org/unmeasured.jpg"></td>', self::LAYOUT_WIDTH ],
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

		// What the column resolves to is three layers down in the engine, in the column gap
		// constant meeting the width preprocessor, and the package version is not fully this
		// plugin's to pin. Read the column's own width and the cell style out of the render,
		// so a shift there fails naming the column and not this expectation.
		$expected = $this->derived_cell_width( $html );
		$this->assertNotNull( $expected, 'The gallery declares a column width and a cell share: ' . $html );
		$this->assertLessThan( 187, $expected, 'The column is narrower than the email, so its cells are narrower than 187: ' . $html );
		$this->assertSame(
			[ $expected, $expected, $expected ],
			$this->content_image_widths( $html ),
			'Each nested gallery image fills its padded share of the column: ' . $html
		);
	}

	/**
	 * The width a gallery's own cells leave, worked out from the rendered markup.
	 *
	 * Reads the px width on the cell the gallery table sits in, then the percentage and
	 * padding its first image cell declares.
	 *
	 * @param string $html Rendered email HTML.
	 * @return int|null Width in px, or null when the markup carries neither.
	 */
	private function derived_cell_width( string $html ): ?int {
		if ( ! preg_match( '/<td[^>]*\bwidth="(\d+)(?:px)?"[^>]*>\s*<table[^>]*table-layout: fixed/', $html, $column ) ) {
			return null;
		}
		if ( ! preg_match( '/width: ([\d.]+)%; padding: (\d+)px/', $html, $cell ) ) {
			return null;
		}

		return (int) floor( (int) $column[1] * (float) $cell[1] / 100 ) - ( 2 * (int) $cell[2] );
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
	 * With `$fill`, an image takes its cell's width whatever its own, and an unmeasurable
	 * one is sized too, as core's `width: 100%` would show them.
	 */
	public function test_fill_sizes_every_image_to_its_cell() {
		$html  = '<table><tr><td style="width: 50%; padding: 10px;"><img width="150" height="100" src="https://example.org/small.jpg"><img src="https://example.org/unmeasured.jpg"></td></tr></table>';
		$sized = Image_Sizing::size_cells( $html, self::LAYOUT_WIDTH, true );

		$this->assertSame( 2, substr_count( $sized, 'width="286"' ), 'Both images fill the 286px cell: ' . $sized );
		$this->assertStringContainsString( 'height="191"', $sized, 'The measured one keeps its proportions: ' . $sized );
	}

	/**
	 * A table's own padding comes off the width its cells share.
	 *
	 * A gallery dropped into a padded cell renders as a table whose padding sits between
	 * the cell and the gallery's own cells, so the images get what is left inside it.
	 */
	public function test_table_padding_comes_off_its_cells() {
		$html  = '<table style="padding: 16px;"><tr><td style="width: 50%;"><img src="https://example.test/a.jpg"></td></tr></table>';
		$sized = $this->size_cells( $html, self::LAYOUT_WIDTH );

		$this->assertStringContainsString( 'width="290"', $sized, 'Half of the 580px left inside 16px of padding each side: ' . $sized );
	}

	/**
	 * A small full-size image follows core's gallery CSS: a cropped gallery stretches it
	 * to its cell, and an uncropped one shows it at its own width.
	 *
	 * An unsuffixed original names no size in its URL and the package writes no width
	 * attribute, so in the uncropped case only the attachment says how wide the file is.
	 */
	public function test_small_full_size_gallery_image_follows_the_crop_setting() {
		$file = wp_tempnam( 'small.png' );
		$im   = imagecreatetruecolor( 150, 100 );
		imagepng( $im, $file );
		$copy = sys_get_temp_dir() . '/small-gallery-image.png';
		copy( $file, $copy );

		$cropped = $this->render( $this->gallery_markup( 3, '', 'full', $copy ) );
		$this->assertSame( [ 187, 187, 187 ], $this->content_image_widths( $cropped ), 'A cropped gallery stretches each image to its third, as core does: ' . $cropped );

		$uncropped = $this->render( $this->gallery_markup( 3, ',"imageCrop":false', 'full', $copy ) );
		$this->assertSame( [ 150, 150, 150 ], $this->content_image_widths( $uncropped ), 'An uncropped gallery keeps each image at its 150px file width: ' . $uncropped );
	}

	/**
	 * An uncropped gallery image serving a file narrower than its cell keeps the file's width.
	 *
	 * A gallery at a smaller size slug serves `*-150x150.jpg`, so the file's own width is
	 * there to be read and caps the cell's, as core's `width: auto` does with cropping off.
	 */
	public function test_uncropped_gallery_image_narrower_than_its_cell_is_not_widened() {
		$html = $this->render( $this->gallery_markup( 3, ',"imageCrop":false', 'thumbnail' ) );

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$this->assertSame( [ 150, 150, 150 ], $this->content_image_widths( $html ), 'Each image keeps its 150px file width, not the 187px cell: ' . $html );
	}

	/**
	 * A media-text image smaller than its cell fills it, as core's `width: 100%` does.
	 */
	public function test_media_text_image_smaller_than_its_cell_fills_it() {
		$id  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$src = esc_url( wp_get_attachment_url( $id ) );

		$html = $this->render(
			'<!-- wp:media-text {"mediaId":' . $id . ',"mediaType":"image","mediaWidth":50} -->'
			. '<div class="wp-block-media-text is-stacked-on-mobile">'
			. '<figure class="wp-block-media-text__media"><img width="150" height="100" src="' . $src . '" alt="" class="wp-image-' . $id . '"/></figure>'
			. '<div class="wp-block-media-text__content"><!-- wp:paragraph --><p>Beside the image.</p><!-- /wp:paragraph --></div>'
			. '</div><!-- /wp:media-text -->'
		);

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$this->assertSame( [ 286 ], $this->content_image_widths( $html ), 'The image fills its 286px half, as in the editor: ' . $html );
		$this->assertStringContainsString( 'height="191"', $html, 'Its height keeps the 3:2 proportions: ' . $html );
	}

	/**
	 * A gallery inside a media-text column is sized to that column, not to the row.
	 */
	public function test_gallery_in_a_media_text_column_is_sized_to_the_column() {
		$id  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$src = esc_url( wp_get_attachment_url( $id ) );

		$html = $this->render(
			'<!-- wp:media-text {"mediaId":' . $id . ',"mediaType":"image","mediaWidth":50} -->'
			. '<div class="wp-block-media-text is-stacked-on-mobile">'
			. '<figure class="wp-block-media-text__media"><img width="1200" height="800" src="' . $src . '" alt="" class="wp-image-' . $id . ' size-full"/></figure>'
			. '<div class="wp-block-media-text__content">' . $this->gallery_markup( 3 ) . '</div>'
			. '</div><!-- /wp:media-text -->'
		);

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$widths = $this->content_image_widths( $html );
		$this->assertSame( [ 286, 53, 53, 53 ], $widths, 'The gallery cells take a third of the text column, not of the row: ' . $html );
	}

	/**
	 * A parent padded wider than the email leaves its images as the package sized them.
	 *
	 * The engine takes a parent's padding off its children's layout width with no floor, so a
	 * gallery in a group padded wider than the content column resolves to a negative width.
	 * Reading that as no width at all falls back to the email's content width and stamps the
	 * images at a padded third of the whole row, inside a group with no room for them.
	 */
	public function test_group_padded_past_the_email_leaves_its_images_alone() {
		$html = $this->render(
			'<!-- wp:group {"style":{"spacing":{"padding":{"left":"400px","right":"400px"}}}} -->'
			. '<div class="wp-block-group" style="padding-left:400px;padding-right:400px">' . $this->gallery_markup( 3 ) . '</div>'
			. '<!-- /wp:group -->'
		);

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$this->assertCount( 3, $this->content_images( $html ), 'The three gallery images rendered: ' . $html );
		$this->assertSame( [], $this->content_image_widths( $html ), 'None of them carries a width, so the pass stood down: ' . $html );
	}

	/**
	 * A gallery's preset padding comes off the width its images are sized to.
	 *
	 * The editor writes a theme's own spacing as `var:preset|spacing|*`. Counting that as
	 * nothing leaves every image as wide as the unpadded column, so they overflow by the
	 * padding the email is rendered with. The theme's value for the preset is read back from
	 * the rendered document, which is where the email's own figure for it ends up.
	 */
	public function test_gallery_preset_padding_narrows_its_images() {
		$html = $this->render(
			$this->gallery_markup( 3, ',"style":{"spacing":{"padding":{"left":"var:preset|spacing|50","right":"var:preset|spacing|50"}}}' )
		);

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$this->assertSame(
			1,
			preg_match( '/email-block-gallery[^"]*"[^>]*padding-left: (\d+)px/', $html, $padding ),
			'The gallery carries the theme\'s pixel value for the preset: ' . $html
		);

		$padded   = self::LAYOUT_WIDTH - ( 2 * (int) $padding[1] );
		$expected = (int) floor( $padded * 33.33 / 100 ) - 16;
		$this->assertLessThan( 187, $expected, 'The preset leaves less room than an unpadded column.' );
		$this->assertSame(
			[ $expected, $expected, $expected ],
			$this->content_image_widths( $html ),
			'Each image fills a padded third of the ' . $padded . 'px the preset leaves: ' . $html
		);
	}

	/**
	 * Gallery markup over freshly uploaded attachments.
	 *
	 * @param int    $columns Columns, one image each.
	 * @param string $attrs   Extra block attributes, as JSON to append inside the comment.
	 * @param string $size    Image size slug the images are served at.
	 * @param string $file    Image file to upload, or '' for the bundled canola.jpg.
	 * @return string Block markup.
	 */
	private function gallery_markup( int $columns, string $attrs = '', string $size = 'full', string $file = '' ): string {
		$images = [];
		$file   = '' === $file ? DIR_TESTDATA . '/images/canola.jpg' : $file;
		foreach ( range( 1, $columns ) as $ignored ) {
			$id       = self::factory()->attachment->create_upload_object( $file );
			$src      = esc_url( (string) wp_get_attachment_image_url( $id, $size ) );
			$images[] = '<!-- wp:image {"id":' . $id . ',"sizeSlug":"' . $size . '"} --><figure class="wp-block-image size-' . $size . '"><img src="' . $src . '" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		}

		return '<!-- wp:gallery {"columns":' . $columns . ',"linkTo":"none"' . $attrs . '} --><figure class="wp-block-gallery has-nested-images columns-' . $columns . '">'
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
	 * Widths of the block images in the HTML, in document order.
	 *
	 * The package normalizes every block image with its own responsive style, which the
	 * open-tracking pixel does not carry and the site logo is excluded from by class. Picking
	 * images out by that style keeps a future non-content image carrying a width out of the
	 * array, so the end-to-end tests keep failing about image sizing and not about length.
	 *
	 * An image the pass left alone contributes nothing, which shortens the array.
	 *
	 * @param string $html HTML.
	 * @return int[]
	 */
	private function content_image_widths( string $html ): array {
		$widths = [];
		foreach ( $this->content_images( $html ) as $tag ) {
			if ( preg_match( '/\bwidth="(\d+)"/', $tag, $width ) ) {
				$widths[] = (int) $width[1];
			}
		}

		return $widths;
	}

	/**
	 * The block image tags in the HTML, in document order.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private function content_images( string $html ): array {
		preg_match_all( '/<img\b(?![^>]*\bclass="[^"]*custom-logo)[^>]*max-width: 100%[^>]*>/i', $html, $tags );

		return $tags[0];
	}
}
