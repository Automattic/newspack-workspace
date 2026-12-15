<?php
/**
 * Tests for the opaque masthead-logo plate (NPPD-2741).
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Logo_Plate;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

/**
 * A transparent logo with dark ink is composited onto an opaque plate in the
 * masthead's own background color, and every other logo is left alone.
 */
class Test_Logo_Plate extends WP_UnitTestCase {

	/**
	 * Boot the WC editor package so render_wc() can render newsletters.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
	}

	/**
	 * Drop the logo, the uploaded sources and any plates written during the test.
	 */
	public function tear_down() {
		remove_theme_mod( 'custom_logo' );
		$this->remove_added_uploads();
		$dir = wp_get_upload_dir()['basedir'] . '/' . Logo_Plate::SUBDIR;
		foreach ( (array) glob( $dir . '/*' ) as $plate ) {
			wp_delete_file( $plate );
		}
		parent::tear_down();
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Write a logo image: a block of ink on a transparent or opaque background.
	 *
	 * @param array $ink         Ink color as [ R, G, B ].
	 * @param bool  $transparent Whether the background is transparent.
	 * @param int   $width       Image width.
	 * @param int   $height      Image height.
	 * @param bool  $png         Whether to write a PNG (false writes a JPEG).
	 * @return string Absolute path to the written file.
	 */
	private function logo_file( array $ink, bool $transparent, int $width = 192, int $height = 48, bool $png = true ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		$background = $transparent
			? imagecolorallocatealpha( $image, 0, 0, 0, 127 )
			: imagecolorallocate( $image, 255, 255, 255 );
		imagefilledrectangle( $image, 0, 0, $width - 1, $height - 1, $background );
		imagefilledrectangle(
			$image,
			(int) round( $width / 4 ),
			(int) round( $height / 4 ),
			(int) round( 3 * $width / 4 ),
			(int) round( 3 * $height / 4 ),
			imagecolorallocate( $image, $ink[0], $ink[1], $ink[2] )
		);

		$path = get_temp_dir() . uniqid( 'newspack-logo-' ) . ( $png ? '.png' : '.jpg' );
		if ( $png ) {
			imagepng( $image, $path );
		} else {
			imagejpeg( $image, $path );
		}
		return $path;
	}

	/**
	 * Upload a logo image and make it the site logo.
	 *
	 * @param array $ink         Ink color as [ R, G, B ].
	 * @param bool  $transparent Whether the background is transparent.
	 * @param int   $width       Image width.
	 * @param int   $height      Image height.
	 * @param bool  $png         Whether to write a PNG (false writes a JPEG).
	 * @return int Attachment ID.
	 */
	private function set_logo( array $ink, bool $transparent, int $width = 192, int $height = 48, bool $png = true ): int {
		$id = self::factory()->attachment->create_upload_object( $this->logo_file( $ink, $transparent, $width, $height, $png ) );
		set_theme_mod( 'custom_logo', $id );
		return $id;
	}

	/**
	 * Upload a flat light photograph, for use as a section background.
	 *
	 * @return int Attachment ID.
	 */
	private function upload_photo(): int {
		$image = imagecreatetruecolor( 1200, 600 );
		imagefilledrectangle( $image, 0, 0, 1199, 599, imagecolorallocate( $image, 230, 225, 210 ) );
		$path = get_temp_dir() . uniqid( 'newspack-photo-' ) . '.jpg';
		imagejpeg( $image, $path );
		return self::factory()->attachment->create_upload_object( $path );
	}

	/**
	 * Block markup for a Cover with a background photo and a dark overlay.
	 *
	 * @param string $inner Block markup to place inside the Cover.
	 * @return string
	 */
	private function cover_block( string $inner ): string {
		$photo = $this->upload_photo();
		$url   = wp_get_attachment_url( $photo );
		return '<!-- wp:cover {"url":"' . $url . '","id":' . $photo . ',"dimRatio":30,"overlayColor":"black","isUserOverlayColor":true,"minHeight":300} -->'
			. '<div class="wp-block-cover">'
			. '<span aria-hidden="true" class="wp-block-cover__background has-black-background-color has-background-dim-30 has-background-dim"></span>'
			. '<img class="wp-block-cover__image-background wp-image-' . $photo . '" alt="" src="' . $url . '" data-object-fit="cover"/>'
			. '<div class="wp-block-cover__inner-container">' . $inner . '</div>'
			. '</div><!-- /wp:cover -->';
	}

	/**
	 * Render a newsletter whose content is the given block markup.
	 *
	 * @param string $content Block markup.
	 * @return string Rendered email HTML.
	 */
	private function render( string $content ): string {
		$post_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_title'   => 'Logo plate newsletter',
				'post_content' => wp_slash( $content ),
			]
		);
		return Renderer_Controller::render_wc( get_post( $post_id ) );
	}

	/**
	 * Render a newsletter holding just the site logo.
	 *
	 * @param string $group_background Optional background color for an enclosing group.
	 * @return string Rendered email HTML.
	 */
	private function render_logo( string $group_background = '' ): string {
		$logo = '<!-- wp:site-logo {"width":192} /-->';
		if ( '' === $group_background ) {
			return $this->render( $logo );
		}
		return $this->render(
			'<!-- wp:group {"style":{"color":{"background":"' . $group_background . '"}}} -->'
			. '<div class="wp-block-group has-background" style="background-color:' . $group_background . '">'
			. $logo
			. '</div><!-- /wp:group -->'
		);
	}

	/**
	 * The masthead logo's `<img>` tag.
	 *
	 * @param string $html Rendered email HTML.
	 * @return string The tag, or an empty string when absent.
	 */
	private static function logo_tag( string $html ): string {
		preg_match( '/<img\b[^>]*\bclass="[^"]*custom-logo[^"]*"[^>]*>/', $html, $matches );
		return $matches[0] ?? '';
	}

	/**
	 * The `src` of the masthead logo.
	 *
	 * @param string $html Rendered email HTML.
	 * @return string
	 */
	private static function logo_src( string $html ): string {
		preg_match( '/\bsrc="([^"]+)"/', self::logo_tag( $html ), $matches );
		return $matches[1] ?? '';
	}

	/**
	 * Read a pixel out of a generated plate.
	 *
	 * @param string $url   Plate URL.
	 * @param int    $x     X coordinate.
	 * @param int    $y     Y coordinate.
	 * @return array{hex: string, alpha: int} Color and GD alpha (0 opaque, 127 clear).
	 */
	private static function plate_pixel( string $url, int $x = 0, int $y = 0 ): array {
		$path = wp_get_upload_dir()['basedir'] . '/' . Logo_Plate::SUBDIR . '/' . basename( $url );
		$image = imagecreatefrompng( $path );
		$rgba  = imagecolorat( $image, $x, $y );
		return [
			'hex'   => sprintf( '#%02x%02x%02x', ( $rgba >> 16 ) & 0xFF, ( $rgba >> 8 ) & 0xFF, $rgba & 0xFF ),
			'alpha' => ( $rgba >> 24 ) & 0x7F,
		];
	}

	// ------------------------------------------------------------------
	// Which logos get plated
	// ------------------------------------------------------------------

	/**
	 * A transparent logo with dark ink is pointed at an opaque plate.
	 */
	public function test_dark_transparent_logo_is_plated() {
		$this->set_logo( [ 17, 17, 17 ], true );

		$src = self::logo_src( $this->render_logo() );

		$this->assertStringContainsString( '/' . Logo_Plate::SUBDIR . '/', $src );
		$this->assertSame( 0, self::plate_pixel( $src )['alpha'], 'The plate must be fully opaque.' );
	}

	/**
	 * A white wordmark survives a client's dark repaint and would vanish on a light
	 * plate, so it is left as it is.
	 */
	public function test_white_transparent_logo_is_untouched() {
		$this->set_logo( [ 255, 255, 255 ], true );

		$src = self::logo_src( $this->render_logo() );

		$this->assertStringContainsString( '/uploads/', $src, 'The logo must have rendered for this to mean anything.' );
		$this->assertStringNotContainsString( Logo_Plate::SUBDIR, $src );
	}

	/**
	 * A logo that carries its own background needs no plate.
	 */
	public function test_opaque_logo_is_untouched() {
		$this->set_logo( [ 17, 17, 17 ], false );

		$src = self::logo_src( $this->render_logo() );

		$this->assertStringContainsString( '/uploads/', $src, 'The logo must have rendered for this to mean anything.' );
		$this->assertStringNotContainsString( Logo_Plate::SUBDIR, $src );
	}

	/**
	 * A JPEG has no alpha channel to begin with.
	 */
	public function test_jpeg_logo_is_untouched() {
		$this->set_logo( [ 17, 17, 17 ], false, 192, 48, false );

		$src = self::logo_src( $this->render_logo() );

		$this->assertStringContainsString( '/uploads/', $src, 'The logo must have rendered for this to mean anything.' );
		$this->assertStringNotContainsString( Logo_Plate::SUBDIR, $src );
	}

	/**
	 * A dark PNG that carries its own opaque background is refused on the alpha test,
	 * before ink darkness is ever consulted.
	 */
	public function test_opaque_dark_logo_is_refused_on_alpha() {
		$id = self::factory()->attachment->create_upload_object( $this->dark_opaque_logo_file() );

		$this->assertFalse( Logo_Plate::needs_plate( $id ) );
	}

	/**
	 * A PNG that is dark all over with no transparency: a logo with its background
	 * already baked in.
	 *
	 * @return string Absolute path to the written file.
	 */
	private function dark_opaque_logo_file(): string {
		$image = imagecreatetruecolor( 192, 48 );
		imagefilledrectangle( $image, 0, 0, 191, 47, imagecolorallocate( $image, 17, 17, 17 ) );
		imagefilledrectangle( $image, 48, 12, 144, 36, imagecolorallocate( $image, 34, 34, 34 ) );
		$path = get_temp_dir() . uniqid( 'newspack-logo-' ) . '.png';
		imagepng( $image, $path );
		return $path;
	}

	/**
	 * The ink-darkness threshold decides it: #666 is plated, #777 is not.
	 */
	public function test_ink_luminance_threshold() {
		$dark = $this->set_logo( [ 0x66, 0x66, 0x66 ], true );
		$this->assertTrue( Logo_Plate::needs_plate( $dark ) );

		$light = $this->set_logo( [ 0x77, 0x77, 0x77 ], true );
		$this->assertFalse( Logo_Plate::needs_plate( $light ) );
	}

	/**
	 * A newsletter with no logo in it is left alone.
	 */
	public function test_newsletter_without_a_logo_is_untouched() {
		$this->set_logo( [ 17, 17, 17 ], true );

		$html = $this->render( '<!-- wp:paragraph --><p>No masthead here.</p><!-- /wp:paragraph -->' );

		$this->assertStringNotContainsString( Logo_Plate::SUBDIR, $html );
	}

	// ------------------------------------------------------------------
	// What the plate looks like
	// ------------------------------------------------------------------

	/**
	 * The plate takes the background color of the band the logo sits on.
	 */
	public function test_plate_takes_the_enclosing_band_color() {
		$this->set_logo( [ 17, 17, 17 ], true );

		$src = self::logo_src( $this->render_logo( '#ffcc00' ) );

		$this->assertStringContainsString( '/' . Logo_Plate::SUBDIR . '/', $src );
		$this->assertSame( '#ffcc00', self::plate_pixel( $src )['hex'] );
	}

	/**
	 * A logo on a background picture is left alone.
	 *
	 * A Cover declares a flat fallback color next to its image, so a walk that read
	 * only colors plated the logo in that fallback and painted the result over the
	 * photograph, in light mode and in every client. No flat color can stand in for a
	 * picture, so the logo keeps the photograph behind it instead.
	 */
	public function test_logo_on_a_background_image_is_left_unplated() {
		$this->set_logo( [ 14, 28, 66 ], true );

		$html = $this->render( $this->cover_block( '<!-- wp:site-logo {"width":192} /-->' ) );

		$this->assertStringContainsString( 'background-image:', $html, 'The Cover should render a background image.' );
		$this->assertNotSame( '', self::logo_tag( $html ), 'The masthead logo should still render.' );
		$this->assertStringNotContainsString( Logo_Plate::SUBDIR, self::logo_tag( $html ) );
		$this->assertTrue( Logo_Plate::band( $html, '#ffffff' )['image'] );
	}

	/**
	 * A solid band inside a Cover is still plated.
	 *
	 * The walk stops at the nearest ancestor declaring a background. The logo sits on
	 * the group's own color, which a plate can match, while the picture further out
	 * stays behind the group.
	 */
	public function test_solid_band_inside_a_cover_is_still_plated() {
		$this->set_logo( [ 17, 17, 17 ], true );
		$group = '<!-- wp:group {"style":{"color":{"background":"#ffcc00"}}} -->'
			. '<div class="wp-block-group has-background" style="background-color:#ffcc00">'
			. '<!-- wp:site-logo {"width":192} /-->'
			. '</div><!-- /wp:group -->';

		$src = self::logo_src( $this->render( $this->cover_block( $group ) ) );

		$this->assertStringContainsString( '/' . Logo_Plate::SUBDIR . '/', $src );
		$this->assertSame( '#ffcc00', self::plate_pixel( $src )['hex'] );
	}

	/**
	 * The image grows by the padding, so the logo inside keeps its rendered size.
	 */
	public function test_plate_grows_by_its_padding() {
		$this->set_logo( [ 17, 17, 17 ], true );

		$tag = self::logo_tag( $this->render_logo() );

		preg_match( '/\bwidth="(\d+)"/', $tag, $width );
		preg_match( '/\bheight="(\d+)"/', $tag, $height );
		// 192 x 48 of logo, plus 32px of padding each side and 24px top and bottom.
		$this->assertSame( 256, (int) $width[1] );
		$this->assertSame( 96, (int) $height[1] );
	}

	/**
	 * A logo rendered edge to edge keeps its plate inside the room it has.
	 *
	 * The email is 660px wide and its root cell carries 24px of padding each side, so a
	 * top-level logo has 612px to sit in however wide it is drawn.
	 */
	public function test_plate_is_capped_at_the_room_the_logo_has() {
		$this->set_logo( [ 17, 17, 17 ], true, 1320, 200 );
		$content = '<!-- wp:group {"style":{"color":{"background":"#fafafa"}}} -->'
			. '<div class="wp-block-group has-background" style="background-color:#fafafa">'
			. '<!-- wp:site-logo {"width":660} /-->'
			. '</div><!-- /wp:group -->';

		$tag = self::logo_tag( $this->render( $content ) );
		preg_match( '/\bwidth="(\d+)"/', $tag, $width );

		$this->assertStringContainsString( Logo_Plate::SUBDIR, $tag, 'The logo should point at a plate.' );
		$this->assertSame( 612, (int) $width[1] );
	}

	/**
	 * A logo in a column is capped by that column's width.
	 *
	 * A publisher can put the Site Logo block in a columns block, where the room it has
	 * is a fraction of the content width. The same logo at the top level has more room,
	 * so the two renders differ.
	 */
	public function test_plate_is_capped_at_its_own_column() {
		$this->set_logo( [ 17, 17, 17 ], true, 800, 200 );
		$logo    = '<!-- wp:site-logo {"width":400} /-->';
		$columns = '<!-- wp:columns --><div class="wp-block-columns">'
			. '<!-- wp:column {"width":"66.66%"} --><div class="wp-block-column" style="flex-basis:66.66%">'
			. $logo
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column {"width":"33.33%"} --><div class="wp-block-column" style="flex-basis:33.33%">'
			. '<!-- wp:paragraph --><p>Alongside</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->';

		preg_match( '/\bwidth="(\d+)"/', self::logo_tag( $this->render( $columns ) ), $in_column );
		preg_match( '/\bwidth="(\d+)"/', self::logo_tag( $this->render( $logo ) ), $full_width );

		// Two thirds of the 612px a top-level logo has, against 400 plus 32px each side.
		$this->assertSame( 407, (int) $in_column[1] );
		$this->assertSame( 464, (int) $full_width[1] );
	}

	/**
	 * The swap replaces the source and its dimensions, and drops `srcset`/`sizes` so
	 * no client can pick a candidate that bypasses the plate.
	 */
	public function test_swap_replaces_the_source_and_drops_srcset() {
		$html = '<div class="wp-block-site-logo"><a href="/"><img width="192" height="38" '
			. 'src="https://example.org/logo.png" srcset="https://example.org/logo-2x.png 2x" '
			. 'sizes="(max-width: 192px) 100vw, 192px" class="custom-logo" alt="Example"></a></div>';

		$swapped = Logo_Plate::point_at_plate(
			$html,
			[
				'url'    => 'https://example.org/plate.png',
				'width'  => 256,
				'height' => 86,
			]
		);

		$this->assertStringContainsString( 'src="https://example.org/plate.png"', $swapped );
		$this->assertStringContainsString( 'width="256"', $swapped );
		$this->assertStringContainsString( 'height="86"', $swapped );
		$this->assertStringNotContainsString( 'srcset', $swapped );
		$this->assertStringNotContainsString( 'sizes', $swapped );
		$this->assertStringContainsString( 'alt="Example"', $swapped );
	}

	/**
	 * A logo big enough for WordPress to offer a `srcset` still ships one plate.
	 */
	public function test_large_logo_is_plated() {
		$this->set_logo( [ 17, 17, 17 ], true, 1320, 330 );

		$tag = self::logo_tag( $this->render_logo() );

		$this->assertStringContainsString( Logo_Plate::SUBDIR, $tag );
		$this->assertStringNotContainsString( 'srcset', $tag );
	}

	// ------------------------------------------------------------------
	// Caching
	// ------------------------------------------------------------------

	/**
	 * The ink analysis is cached on the attachment against the file's mtime.
	 */
	public function test_ink_analysis_is_cached_on_the_attachment() {
		$id = $this->set_logo( [ 17, 17, 17 ], true );

		$this->assertSame( '', get_post_meta( $id, Logo_Plate::INK_META_KEY, true ) );
		Logo_Plate::needs_plate( $id );
		$cached = get_post_meta( $id, Logo_Plate::INK_META_KEY, true );

		$this->assertIsArray( $cached );
		$this->assertSame( (int) filemtime( get_attached_file( $id ) ), (int) $cached['mtime'] );
		$this->assertLessThan( Logo_Plate::INK_LUMINANCE_MAX, (float) $cached['luminance'] );
	}

	/**
	 * A cached verdict stands in for the pixels, and a touched file retires it.
	 *
	 * The analysis is cached against the source file's modification time, so a stored
	 * verdict that contradicts the pixels is the only way to tell a read from a fresh
	 * analysis: this logo's ink is dark, and a stored luminance of 250 says it is light.
	 * Honoring the cache leaves it unplated. Moving the file's mtime on makes the entry
	 * stale, and the pixels decide again.
	 */
	public function test_the_cached_ink_verdict_is_read_and_retired() {
		$id   = $this->set_logo( [ 17, 17, 17 ], true );
		$file = get_attached_file( $id );

		update_post_meta(
			$id,
			Logo_Plate::INK_META_KEY,
			[
				'clear'     => 0.75,
				'luminance' => 250.0,
				'mtime'     => (int) filemtime( $file ),
			]
		);

		$this->assertFalse( Logo_Plate::needs_plate( $id ), 'The stored verdict should decide.' );
		$this->assertStringNotContainsString( Logo_Plate::SUBDIR, self::logo_tag( $this->render_logo() ), 'A logo the cache calls light should go unplated.' );

		touch( $file, (int) filemtime( $file ) + 10 ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_touch -- The logo is an uploaded attachment, and retiring the cache means moving its modification time.
		clearstatcache( true, $file );

		$this->assertTrue( Logo_Plate::needs_plate( $id ), 'A newer file should retire the stored verdict.' );
		$this->assertStringContainsString( Logo_Plate::SUBDIR, self::logo_tag( $this->render_logo() ), 'The re-read pixels should bring the plate back.' );
	}

	/**
	 * Two sends of the same logo reuse one plate file.
	 *
	 * A redraw writes the same deterministic name over the first file, so counting
	 * files or comparing the `src` cannot tell a reuse from a second draw. The first
	 * plate is stamped with an old modification time instead: a second render that
	 * leaves that stamp alone never opened the file for writing.
	 */
	public function test_plate_is_reused_across_renders() {
		$this->set_logo( [ 17, 17, 17 ], true );

		$first = self::logo_src( $this->render_logo() );
		$this->assertStringContainsString( '/' . Logo_Plate::SUBDIR . '/', $first );
		$path = wp_get_upload_dir()['basedir'] . '/' . Logo_Plate::SUBDIR . '/' . basename( $first );

		$stamp = time() - 3600;
		touch( $path, $stamp ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_touch -- The plate is inside wp_get_upload_dir(), and the stamp is how a redraw is detected.
		clearstatcache( true, $path );

		$second = self::logo_src( $this->render_logo() );

		$this->assertSame( $first, $second );
		clearstatcache( true, $path );
		$this->assertSame( $stamp, (int) filemtime( $path ), 'The second render should reuse the plate it found.' );
		$dir = wp_get_upload_dir()['basedir'] . '/' . Logo_Plate::SUBDIR;
		$this->assertCount( 1, (array) glob( $dir . '/*.png' ) );
	}

	// ------------------------------------------------------------------
	// Color parsing
	// ------------------------------------------------------------------

	/**
	 * Color values the renderer can emit reduce to six-digit hex, and anything else
	 * is refused so the caller keeps looking up the tree.
	 *
	 * @param string      $value    CSS color value.
	 * @param string|null $expected Expected hex, or null when unsupported.
	 * @dataProvider color_values
	 */
	public function test_normalize_color( string $value, $expected ) {
		$this->assertSame( $expected, Logo_Plate::normalize_color( $value ) );
	}

	/**
	 * Color values and their normalized form.
	 *
	 * @return array[]
	 */
	public function color_values(): array {
		return [
			'six-digit hex'   => [ '#FAFAFA', '#fafafa' ],
			'three-digit hex' => [ '#fc0', '#ffcc00' ],
			'padded'          => [ '  #112233  ', '#112233' ],
			'rgb'             => [ 'rgb(255, 204, 0)', '#ffcc00' ],
			'rgba'            => [ 'rgba(17,17,17,0.5)', '#111111' ],
			'transparent'     => [ 'transparent', null ],
			'keyword'         => [ 'white', null ],
			'empty'           => [ '', null ],
			'gradient'        => [ 'linear-gradient(#fff,#000)', null ],
		];
	}

	// ------------------------------------------------------------------
	// The plate file is written whole or not at all
	// ------------------------------------------------------------------

	/**
	 * Absolute path of the plate a rendered masthead points at.
	 *
	 * @param string $html Rendered email HTML.
	 * @return string
	 */
	private static function plate_path( string $html ): string {
		return wp_get_upload_dir()['basedir'] . '/' . Logo_Plate::SUBDIR . '/' . basename( self::logo_src( $html ) );
	}

	/**
	 * A plate left damaged by an interrupted write is redrawn.
	 *
	 * PHP reports a successful write even when the writes after the first few fail, and
	 * the plate name is derived from the logo, so without a check on the file itself a
	 * partial plate would be served to every later send for that logo.
	 *
	 * @dataProvider damaged_plates
	 * @param int $keep Bytes of the original plate to leave in place.
	 */
	public function test_a_damaged_plate_is_redrawn( int $keep ) {
		$this->set_logo( [ 17, 17, 17 ], true );
		$path  = self::plate_path( $this->render_logo() );
		$whole = (int) filesize( $path );
		$this->assertGreaterThan( $keep, $whole, 'The plate should be larger than the damaged copy.' );

		// Damages a fixture under wp_get_upload_dir(); WP_Filesystem cannot truncate.
		$handle = fopen( $path, 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		ftruncate( $handle, $keep ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_ftruncate
		fclose( $handle );
		clearstatcache( true, $path );
		$this->assertSame( $keep, (int) filesize( $path ), 'The plate should be damaged before the second render.' );

		$html = $this->render_logo();
		clearstatcache( true, $path );
		$this->assertSame( $path, self::plate_path( $html ), 'The plate name is derived from the logo, so the damaged file is the one a render would reuse.' );
		$this->assertSame( $whole, (int) filesize( $path ), 'The damaged plate should have been redrawn.' );
	}

	/**
	 * Damaged plates: an empty file, and one cut off part way through.
	 *
	 * @return array[]
	 */
	public static function damaged_plates(): array {
		return [
			'empty'     => [ 0 ],
			'truncated' => [ 40 ],
		];
	}

	// ------------------------------------------------------------------
	// Turning the pass off
	// ------------------------------------------------------------------

	/**
	 * A site can refuse the plate for a logo the luminance test would take.
	 */
	public function test_the_filter_can_turn_the_pass_off() {
		$this->set_logo( [ 17, 17, 17 ], true );
		$plated = self::logo_src( $this->render_logo() );
		$this->assertStringContainsString( Logo_Plate::SUBDIR, $plated, 'This logo should be plated without the filter.' );

		add_filter( 'newspack_newsletters_logo_plate_enabled', '__return_false' );
		$src = self::logo_src( $this->render_logo() );
		remove_filter( 'newspack_newsletters_logo_plate_enabled', '__return_false' );

		$this->assertStringContainsString( '/uploads/', $src, 'The logo should still render.' );
		$this->assertStringNotContainsString( Logo_Plate::SUBDIR, $src, 'The filter should leave the uploaded logo in place.' );
	}

	/**
	 * The filter is handed the newsletter and the logo it is being asked about.
	 */
	public function test_the_filter_receives_the_post_and_the_logo() {
		$attachment_id = $this->set_logo( [ 17, 17, 17 ], true );
		$seen          = [];

		$capture = function ( $enabled, $post, $logo_id ) use ( &$seen ) {
			$seen[] = [ $post, $logo_id ];
			return $enabled;
		};
		add_filter( 'newspack_newsletters_logo_plate_enabled', $capture, 10, 3 );
		$this->render_logo();
		remove_filter( 'newspack_newsletters_logo_plate_enabled', $capture, 10 );

		$this->assertCount( 1, $seen, 'The filter should run once per render.' );
		$this->assertInstanceOf( WP_Post::class, $seen[0][0] );
		$this->assertSame( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, $seen[0][0]->post_type );
		$this->assertSame( $attachment_id, $seen[0][1] );
	}

	/**
	 * A finished render leaves no temp file behind.
	 */
	public function test_rendering_leaves_no_temp_file() {
		$this->set_logo( [ 17, 17, 17 ], true );
		$this->render_logo();
		$dir = wp_get_upload_dir()['basedir'] . '/' . Logo_Plate::SUBDIR;
		$this->assertSame( [], (array) glob( $dir . '/*.tmp' ), 'The plate is renamed into place, so nothing temporary should remain.' );
	}
	/**
	 * The plate directory.
	 *
	 * @return string
	 */
	private static function plate_dir(): string {
		return wp_get_upload_dir()['basedir'] . '/' . Logo_Plate::SUBDIR;
	}

	/**
	 * Deleting a logo takes its plates with it, and leaves other logos' plates alone.
	 *
	 * A plate is a derivative of one attachment, so it is dead weight once that
	 * attachment is gone.
	 */
	public function test_plates_go_when_their_attachment_does() {
		Logo_Plate::init();

		$first  = $this->set_logo( [ 17, 17, 17 ], true );
		$kept   = self::plate_path( $this->render_logo() );
		$second = $this->set_logo( [ 34, 34, 34 ], true );
		$doomed = self::plate_path( $this->render_logo() );
		$this->assertNotSame( $kept, $doomed, 'The two logos should have their own plates.' );
		$this->assertFileExists( $doomed );

		wp_delete_attachment( $second, true );
		clearstatcache();

		$this->assertFileDoesNotExist( $doomed, "The deleted logo's plate should go with it." );
		$this->assertFileExists( $kept, "Another logo's plate should survive." );
	}

	/**
	 * A temp file orphaned by an interrupted write is swept on the next draw.
	 */
	public function test_an_orphaned_temp_file_is_swept() {
		$dir = self::plate_dir();
		wp_mkdir_p( $dir );
		$stale = $dir . '/orphan.png.stale.tmp';
		$fresh = $dir . '/orphan.png.fresh.tmp';
		file_put_contents( $stale, 'partial' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Writes a fixture under wp_get_upload_dir().
		file_put_contents( $fresh, 'partial' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Writes a fixture under wp_get_upload_dir().
		// Ages a fixture under wp_get_upload_dir() so the sweep sees an abandoned write.
		touch( $stale, time() - ( 2 * HOUR_IN_SECONDS ) ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_touch
		clearstatcache();

		$this->set_logo( [ 17, 17, 17 ], true );
		$this->render_logo();

		$this->assertFileDoesNotExist( $stale, 'A temp file older than an hour belongs to a request that has stopped.' );
		$this->assertFileExists( $fresh, 'A temp file that may still be being written should be left alone.' );
	}
}
