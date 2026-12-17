<?php
/**
 * Tests for the image file an email fetches for each sized image (NPPD-2789).
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Image_Renditions;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

/**
 * A sized email image is served from a rendition that fits the cell holding it.
 */
class Test_WC_Renderer_Image_Renditions extends WP_UnitTestCase {

	/**
	 * The width a half-width media-text image is drawn at in a 612px column.
	 *
	 * Asserted by Test_WC_Renderer_Image_Sizing; repeated here because the rendition
	 * follows from it.
	 */
	const DRAWN_WIDTH = 286;

	/**
	 * A 1920x1080 upload, whose renditions this suite picks between.
	 */
	const WIDE_IMAGE = '/images/33772.jpg';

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
		remove_all_filters( 'newspack_newsletters_email_image_density' );
		remove_all_filters( 'big_image_size_threshold' );
		remove_all_filters( 'wp_get_attachment_metadata' );
		parent::tear_down();
	}

	/**
	 * A media-text image fetches a rendition of the upload.
	 *
	 * The block records no image size, so its markup carries the original file. This is the
	 * symptom NPPD-2789 was raised for, measured end to end through the renderer.
	 */
	public function test_media_text_image_is_served_from_a_rendition() {
		$id   = $this->upload();
		$html = $this->render_media_text( $id );

		$image = $this->content_image( $html );
		$this->assertNotNull( $image, 'The newsletter rendered a media image: ' . $html );
		$this->assertStringContainsString( '-768x432.jpg', $image, 'The media image fetches the 768px rendition: ' . $image );
		$this->assertStringNotContainsString( '/33772.jpg', $image, 'The media image does not fetch the 1920px original: ' . $image );
	}

	/**
	 * The drawn width is unchanged, and the height describes the same image.
	 *
	 * The width attribute is what the image is drawn at, so a rendition swap must not move
	 * it; the height is that width scaled by the rendition's own proportions. The sizing pass
	 * drops a height it cannot work out, and a `size-full` media image is that case, so this
	 * also covers the height arriving where there was none.
	 */
	public function test_drawn_size_describes_the_chosen_rendition() {
		$id    = $this->upload();
		$image = $this->content_image( $this->render_media_text( $id ) );

		$this->assertNotNull( $image, 'The newsletter rendered a media image.' );
		$this->assertSame( self::DRAWN_WIDTH, $this->attribute( $image, 'width' ), 'The drawn width is unchanged: ' . $image );
		// 286 * 432 / 768, rounded.
		$this->assertSame( 161, $this->attribute( $image, 'height' ), 'The height follows the rendition: ' . $image );
	}

	/**
	 * The rendition covers twice the drawn width, for a high-density screen.
	 */
	public function test_rendition_covers_twice_the_drawn_width() {
		$id    = $this->upload();
		$image = $this->content_image( $this->render_media_text( $id ) );

		$this->assertNotNull( $image, 'The newsletter rendered a media image.' );
		preg_match( '/-(\d+)x\d+\.jpg/', (string) $image, $matches );
		$this->assertNotEmpty( $matches, 'The src names a rendition: ' . $image );
		$this->assertGreaterThanOrEqual(
			self::DRAWN_WIDTH * 2,
			(int) $matches[1],
			'The rendition is at least twice the drawn width: ' . $image
		);
	}

	/**
	 * A site can trade the sharpness for the bytes.
	 *
	 * At one pixel per pixel drawn the narrowest rendition covering 286px is `medium`.
	 */
	public function test_density_filter_picks_a_narrower_rendition() {
		add_filter( 'newspack_newsletters_email_image_density', fn() => 1 );

		$id    = $this->upload();
		$image = $this->content_image( $this->render_media_text( $id ) );

		$this->assertNotNull( $image, 'The newsletter rendered a media image.' );
		$this->assertStringContainsString( '-300x169.jpg', $image, 'A density of 1 picks the 300px rendition: ' . $image );
	}

	/**
	 * A density below one pixel per pixel drawn is read as one.
	 *
	 * Fetching a file narrower than the image is drawn at is the blur the pass exists to
	 * avoid, so a filter cannot ask for it.
	 */
	public function test_density_below_one_is_read_as_one() {
		add_filter( 'newspack_newsletters_email_image_density', fn() => 0.25 );

		$id = $this->upload();
		// Drawn at 400px the floor decides the pick. Read as 1 the target is 400 and the
		// narrowest rendition covering it is the 768px one; honored as 0.25 the target would be
		// 100 and the pick the 300px one, which is the blur the floor exists to refuse. At the
		// 286px this suite draws at elsewhere, `medium` is the narrowest candidate either way,
		// so the floor would not be the thing under test.
		$html = Image_Renditions::downsize(
			'<img width="400" src="' . esc_url( (string) wp_get_attachment_url( $id ) ) . '" class="wp-image-' . $id . ' size-full">'
		);

		$this->assertStringContainsString( '-768x432.jpg', $html, 'The floor holds the pick at the drawn width: ' . $html );
		$this->assertStringNotContainsString( '-300x169.jpg', $html, 'A density below one fetches no narrower file: ' . $html );
	}

	/**
	 * A hard-cropped rendition is never chosen, however well it fits.
	 *
	 * A crop holds the middle of the frame and loses the rest, so choosing one would show a
	 * different picture in the email than on the site. The registered 600x600 crop covers
	 * twice the drawn width and is passed over for the uncropped 768px rendition.
	 */
	public function test_cropped_rendition_is_passed_over() {
		// 640x360 holds the upload's own proportions and covers the 572px target, so it would
		// be chosen on width alone and the proportions fallback has nothing to say about it.
		// The size stays registered through the pass, leaving the registry's crop flag as the
		// only thing that can keep it out.
		add_image_size( 'newspack-test-wide-crop', 640, 360, true );
		$id = $this->upload();

		$meta = wp_get_attachment_metadata( $id );
		$this->assertArrayHasKey( 'newspack-test-wide-crop', $meta['sizes'], 'The cropped size was generated.' );

		$sized = '<img width="' . self::DRAWN_WIDTH . '" src="' . esc_url( wp_get_attachment_url( $id ) ) . '" class="wp-image-' . $id . '">';
		$html  = Image_Renditions::downsize( $sized );

		remove_image_size( 'newspack-test-wide-crop' );

		$this->assertStringContainsString( '-768x432.jpg', $html, 'The uncropped rendition is chosen: ' . $html );
		$this->assertStringNotContainsString( '-640x360.jpg', $html, 'The crop is passed over: ' . $html );
	}

	/**
	 * An image no rendition is wide enough for is left exactly as it stands.
	 *
	 * The full file is already the best answer, so there is no file to swap, and with no swap
	 * the height stays whatever the sizing pass made of the image's own attributes.
	 */
	public function test_image_no_rendition_covers_is_left_alone() {
		$id  = $this->upload();
		$src = esc_url( wp_get_attachment_url( $id ) );

		// 1200px drawn asks for 2400, past the 1920px original.
		$html = '<img width="1200" height="9999" src="' . $src . '" class="wp-image-' . $id . '">';

		$this->assertSame( $html, Image_Renditions::downsize( $html ) );
	}

	/**
	 * An image already serving the chosen rendition is left exactly as it stands.
	 *
	 * A declared height the file does not bear out belongs to the sizing pass, so it
	 * survives a render that changes no file.
	 */
	public function test_image_already_on_the_chosen_rendition_is_left_alone() {
		$id  = $this->upload();
		$src = esc_url( (string) wp_get_attachment_image_url( $id, 'medium_large' ) );

		$html = '<img width="' . self::DRAWN_WIDTH . '" height="9999" src="' . $src . '" class="wp-image-' . $id . '">';

		$this->assertSame( $html, Image_Renditions::downsize( $html ) );
	}

	/**
	 * An image the sizing pass measured no width for is left alone.
	 */
	public function test_image_without_a_drawn_width_is_left_alone() {
		$id   = $this->upload();
		$src  = esc_url( wp_get_attachment_url( $id ) );
		$html = '<img src="' . $src . '" class="wp-image-' . $id . '">';

		$this->assertSame( $html, Image_Renditions::downsize( $html ) );
	}

	/**
	 * An image whose classes name no attachment on this site is left alone.
	 *
	 * @param string $img Image tag.
	 * @dataProvider unresolvable_images
	 */
	public function test_image_naming_no_attachment_is_left_alone( string $img ) {
		$this->assertSame( $img, Image_Renditions::downsize( $img ) );
	}

	/**
	 * Image tags carrying no attachment this pass can resolve.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function unresolvable_images(): array {
		return [
			'no class at all'     => [ '<img width="286" src="https://example.test/a.jpg">' ],
			'no wp-image class'   => [ '<img width="286" src="https://example.test/a.jpg" class="is-style-rounded">' ],
			'id of a missing row' => [ '<img width="286" src="https://example.test/a.jpg" class="wp-image-999999">' ],
			'zero id'             => [ '<img width="286" src="https://example.test/a.jpg" class="wp-image-0">' ],
			'id inside a word'    => [ '<img width="286" src="https://example.test/a.jpg" class="not-wp-image-4">' ],
			'percentage width'    => [ '<img width="100%" src="https://example.test/a.jpg" class="wp-image-4">' ],
		];
	}

	/**
	 * An attachment that is not an image is left alone.
	 *
	 * An SVG records no dimensions, so there is nothing to scale a height by and no
	 * renditions to choose between.
	 */
	public function test_attachment_without_dimensions_is_left_alone() {
		$id = self::factory()->attachment->create_object(
			[
				'file'           => 'logo.svg',
				'post_mime_type' => 'image/svg+xml',
			]
		);
		wp_update_attachment_metadata( $id, [] );

		$html = '<img width="286" src="https://example.test/logo.svg" class="wp-image-' . $id . '">';
		$this->assertSame( $html, Image_Renditions::downsize( $html ) );
	}

	/**
	 * Markup carrying no image is handed back untouched.
	 */
	public function test_markup_without_an_image_is_untouched() {
		$html = '<table><tr><td style="width: 50%;">No image here.</td></tr></table>';
		$this->assertSame( $html, Image_Renditions::downsize( $html ) );
	}

	/**
	 * One attachment used twice over is resolved for both copies.
	 *
	 * A gallery can carry the same image more than once, and the per-attachment pick is
	 * cached, so this covers the cached answer reaching every copy.
	 */
	public function test_repeated_attachment_is_resolved_every_time() {
		$id   = $this->upload();
		$src  = esc_url( wp_get_attachment_url( $id ) );
		$img  = '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . '">';
		$html = Image_Renditions::downsize( $img . $img );

		$this->assertSame( 2, substr_count( $html, '-768x432.jpg' ), 'Both copies fetch the rendition: ' . $html );
	}

	/**
	 * A gallery image arrives with no attachment to resolve, so it keeps its file.
	 *
	 * The package's gallery renderer drops the `wp-image-<id>` class core writes, which is
	 * the only place the markup names the attachment, so this pass cannot reach a gallery
	 * image at all. Pinned here on purpose: a package version that starts
	 * carrying the class fails this test, which is the signal that the gallery path has
	 * opened up and can be wired.
	 *
	 * A gallery image block records a size slug of its own, so its markup usually carries a
	 * rendition already; this forces `full` to show what the gap is.
	 */
	public function test_gallery_image_carries_no_attachment_class() {
		$id  = $this->upload();
		$src = esc_url( (string) wp_get_attachment_url( $id ) );

		$html = $this->render(
			'<!-- wp:gallery {"columns":1,"linkTo":"none"} -->'
			. '<figure class="wp-block-gallery has-nested-images columns-1">'
			. '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full"} -->'
			. '<figure class="wp-block-image size-full"><img src="' . $src . '" alt="" class="wp-image-' . $id . '"/></figure>'
			. '<!-- /wp:image -->'
			. '</figure><!-- /wp:gallery -->'
		);

		$this->assertNotSame( '', $html, 'The newsletter rendered.' );
		$image = $this->content_image( $html );
		$this->assertNotNull( $image, 'The newsletter rendered a gallery image: ' . $html );
		$this->assertStringNotContainsString( 'wp-image-', $image, 'The package dropped the attachment class: ' . $image );
		$this->assertStringContainsString( '/33772.jpg', $image, 'So the gallery image keeps the file its markup carried: ' . $image );
	}

	/**
	 * An image already on a narrower rendition is never widened.
	 *
	 * A `core/image` block records a size slug, so an author who placed one in the text half
	 * of a media-text block arrives here already on a rendition. The pass reaches it, because
	 * the package renders the text half into the same table. Serving it a wider file would add
	 * weight in a pass whose purpose is to remove it, so the file the markup carries bounds
	 * the pick.
	 */
	public function test_image_already_on_a_narrower_rendition_is_not_widened() {
		$id   = $this->upload();
		$meta = wp_get_attachment_metadata( $id );
		$src  = esc_url( (string) wp_get_attachment_image_url( $id, 'medium' ) );

		$this->assertStringContainsString( '-300x169.jpg', $src, 'The markup starts on the 300px rendition.' );

		$html = '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-medium">';

		$this->assertSame( $html, Image_Renditions::downsize( $html ), 'An image on a narrower rendition is left exactly as it stands.' );
		$this->assertSame( 1920, (int) $meta['width'], 'The attachment does hold wider files to be tempted by.' );
	}

	/**
	 * The rendered email carries neither `srcset` nor `sizes` on its media image.
	 *
	 * Core adds both after this pass runs, listing every rendition including the full file,
	 * and a client that honors them fetches whichever it likes. The package strips them
	 * further down the pipeline, too late for this pass to do it itself, so the saving rests
	 * on that cleanup. This pins it: a package version that stops stripping them fails here.
	 */
	public function test_rendered_email_carries_no_srcset_or_sizes() {
		$id    = $this->upload();
		$html  = $this->render_media_text( $id );
		$image = $this->content_image( $html );

		$this->assertNotNull( $image, 'The newsletter rendered a media image: ' . $html );
		$this->assertStringNotContainsString( 'srcset', $image, 'The media image carries no srcset: ' . $image );
		$this->assertStringNotContainsString( 'sizes=', $image, 'The media image carries no sizes attribute: ' . $image );
	}

	/**
	 * An upload over the big-image threshold is served from a rendition.
	 *
	 * Past the threshold WordPress holds the upload back and treats a `-scaled` derivative as
	 * the full file, which is the shape a publisher photo off a camera has. Both the markup's
	 * `src` and the full-size lookup resolve to that derivative, so the proportions and the
	 * comparison stay consistent, and the held-back original stays out of the email.
	 */
	public function test_scaled_original_is_served_from_a_rendition() {
		add_filter(
			'big_image_size_threshold',
			static function () {
				return 1200;
			}
		);

		$id   = $this->upload();
		$meta = wp_get_attachment_metadata( $id );

		$this->assertArrayHasKey( 'original_image', $meta, 'The upload was scaled, so an original is held back.' );
		$this->assertStringContainsString( '-scaled.jpg', (string) wp_get_attachment_url( $id ), 'The full file is the scaled derivative.' );

		$src  = esc_url( (string) wp_get_attachment_url( $id ) );
		$html = Image_Renditions::downsize( '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">' );

		$this->assertStringContainsString( '-768x432.jpg', $html, 'The image fetches the 768px rendition: ' . $html );
		$this->assertStringNotContainsString( '-scaled.jpg', $html, 'The image no longer fetches the scaled file: ' . $html );
	}

	/**
	 * A density of infinity is read as the default.
	 *
	 * Cast to an integer target, `INF` becomes 0, which every rendition covers, so a filter
	 * asking for limitless sharpness would otherwise be served the narrowest file on hand.
	 */
	public function test_infinite_density_is_read_as_the_default() {
		add_filter(
			'newspack_newsletters_email_image_density',
			static function () {
				return INF;
			}
		);

		$id   = $this->upload();
		$src  = esc_url( (string) wp_get_attachment_url( $id ) );
		$html = Image_Renditions::downsize( '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">' );

		$this->assertStringContainsString( '-768x432.jpg', $html, 'An infinite density falls back to the default: ' . $html );
	}

	/**
	 * A rendition recorded in metadata but absent from disk is passed over.
	 *
	 * Nothing in the lookup checks the file is there, and a pruned media library or a
	 * half-finished regenerate leaves entries behind. The file the markup carries is the one
	 * known to be served, so swapping to a missing one would turn a working image into a
	 * broken one in every inbox it reached.
	 */
	public function test_rendition_missing_from_disk_is_left_alone() {
		$id        = $this->upload();
		$meta      = wp_get_attachment_metadata( $id );
		$directory = dirname( (string) get_attached_file( $id ) );
		$pruned    = $directory . '/' . $meta['sizes']['medium_large']['file'];

		$this->assertFileExists( $pruned, 'The rendition this pass would choose starts out on disk.' );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink -- Removes one rendition of this test's own upload, under wp-content/uploads.
		unlink( $pruned );

		$src  = esc_url( (string) wp_get_attachment_url( $id ) );
		$html = '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">';

		$this->assertSame( $html, Image_Renditions::downsize( $html ), 'The image stays on the file that is there.' );
	}

	/**
	 * A rendition in another file format than the markup carries is passed over.
	 *
	 * A site can be set up to write its sub-sizes in a format the original is not in. Mail
	 * clients differ on which formats they render, Outlook's engine most of all, and a sent
	 * newsletter is never rendered again, so a swap is no place to change format.
	 */
	public function test_rendition_in_another_format_is_passed_over() {
		$id = $this->upload();

		add_filter(
			'wp_get_attachment_metadata',
			static function ( $meta ) {
				if ( isset( $meta['sizes']['medium_large']['file'] ) ) {
					$meta['sizes']['medium_large']['file'] = str_replace( '.jpg', '.webp', $meta['sizes']['medium_large']['file'] );
				}
				return $meta;
			}
		);

		$src  = esc_url( (string) wp_get_attachment_url( $id ) );
		$html = Image_Renditions::downsize( '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">' );

		$this->assertStringNotContainsString( '.webp', $html, 'The email does not change the image format: ' . $html );
		$this->assertStringContainsString( '-1024x576.jpg', $html, 'The next rendition in the original format is served: ' . $html );
	}

	/**
	 * A full-size animated GIF keeps its own file.
	 *
	 * WordPress flattens an animated GIF into one frame when it generates the intermediate
	 * sizes, so every rendition of one holds a still and a swap would send the animation away.
	 * The extension is all the markup carries, so this gives up the saving on static GIFs too,
	 * which is the trade core makes in `wp_calculate_image_srcset()`.
	 *
	 * The fixtures carry no GIF wide enough to have renditions, so the upload's own files are
	 * copied to GIF names and the metadata is pointed at them. The copies are what make this a
	 * test of the guard: without a file behind the pick, the disk test would refuse it and pass
	 * this for a reason that has nothing to do with the format.
	 */
	public function test_full_size_gif_is_left_alone() {
		$id        = $this->upload();
		$meta      = wp_get_attachment_metadata( $id );
		$directory = dirname( (string) get_attached_file( $id ) );
		$full      = basename( (string) $meta['file'] );
		$copies    = [];

		foreach ( [ $full, (string) $meta['sizes']['medium_large']['file'] ] as $file ) {
			$gif = $directory . '/' . str_replace( '.jpg', '.gif', $file );
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_copy -- Copies this test's own upload, under wp-content/uploads.
			copy( $directory . '/' . $file, $gif );
			$copies[] = $gif;
		}

		add_filter(
			'wp_get_attachment_metadata',
			static function ( $meta ) {
				$meta['file'] = str_replace( '.jpg', '.gif', (string) ( $meta['file'] ?? '' ) );
				foreach ( (array) ( $meta['sizes'] ?? [] ) as $slug => $size ) {
					$meta['sizes'][ $slug ]['file'] = str_replace( '.jpg', '.gif', (string) ( $size['file'] ?? '' ) );
				}
				return $meta;
			}
		);

		$src  = esc_url( dirname( (string) wp_get_attachment_url( $id ) ) . '/' . str_replace( '.jpg', '.gif', $full ) );
		$html = '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">';
		$ran  = Image_Renditions::downsize( $html );

		foreach ( $copies as $gif ) {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink -- Removes a copy this test made, under wp-content/uploads.
			unlink( $gif );
		}

		$this->assertSame( $html, $ran, 'The animated original is the file the email fetches.' );
	}

	/**
	 * An image whose `src` names none of the attachment's files is left alone.
	 *
	 * The id in the class and the file on the page then describe different pictures, which is
	 * what a crop made in the media library after the newsletter was saved leaves behind, and
	 * what markup pasted in from another site carries when its `wp-image-<id>` class resolves
	 * to an unrelated attachment here. Swapping on either would send a photo the editor never
	 * showed.
	 */
	public function test_src_naming_none_of_the_attachments_files_is_left_alone() {
		$id   = $this->upload();
		$src  = esc_url( dirname( (string) wp_get_attachment_url( $id ) ) . '/a-different-photo.jpg' );
		$html = '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">';

		$this->assertSame( $html, Image_Renditions::downsize( $html ), 'The markup keeps the file it names.' );
	}

	/**
	 * A rendition the metadata marks `virtual` is served without a file behind it.
	 *
	 * WP Cloud lists an attachment's sub-sizes in the metadata without writing them to disk and
	 * serves them on request. A disk test there rejects every pick, which turns this pass off
	 * across the whole site, so a size carrying that flag is taken at its word and the disk
	 * test is kept for the rest.
	 */
	public function test_virtual_rendition_with_no_file_is_served() {
		$id        = $this->upload();
		$meta      = wp_get_attachment_metadata( $id );
		$directory = dirname( (string) get_attached_file( $id ) );
		$absent    = $directory . '/' . $meta['sizes']['medium_large']['file'];

		add_filter(
			'wp_get_attachment_metadata',
			static function ( $meta ) {
				foreach ( (array) ( $meta['sizes'] ?? [] ) as $slug => $size ) {
					$meta['sizes'][ $slug ]['virtual'] = true;
				}
				return $meta;
			}
		);

		$this->assertFileExists( $absent, 'The rendition starts out on disk.' );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink -- Removes one rendition of this test's own upload, under wp-content/uploads.
		unlink( $absent );

		$src  = esc_url( (string) wp_get_attachment_url( $id ) );
		$html = Image_Renditions::downsize( '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">' );

		$this->assertStringContainsString( '-768x432.jpg', $html, 'The virtual rendition is served: ' . $html );
	}

	/**
	 * The served URL is built from the markup's own `src`, not from the attachment lookup.
	 *
	 * Sites filter `wp_get_attachment_image_src()`. Jetpack's image CDN answers with a CDN URL
	 * it then leaves alone, which sent a heavier file than no pass at all, and
	 * `Newspack_Image_Credits` answers with a placeholder for an uncredited image, which sends
	 * a different picture. Swapping the file name into the `src` keeps whatever host the page
	 * was rendered with and leaves a CDN to resize a local URL the way it already does.
	 */
	public function test_rendition_url_is_not_taken_from_the_filtered_lookup() {
		$id = $this->upload();

		add_filter(
			'wp_get_attachment_image_src',
			static function () {
				return [ 'https://cdn.example.org/a-filtered-answer.jpg', 768, 432 ];
			}
		);

		$src  = esc_url( (string) wp_get_attachment_url( $id ) );
		$html = Image_Renditions::downsize( '<img width="' . self::DRAWN_WIDTH . '" src="' . $src . '" class="wp-image-' . $id . ' size-full">' );

		$this->assertStringNotContainsString( 'a-filtered-answer.jpg', $html, 'The filtered answer is not what the email fetches: ' . $html );
		$this->assertStringContainsString( '-768x432.jpg', $html, 'The rendition is built from the markup it was given: ' . $html );
	}

	/**
	 * Upload the wide test image.
	 *
	 * @return int Attachment ID.
	 */
	private function upload(): int {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . self::WIDE_IMAGE );
	}

	/**
	 * Render a half-width media-text newsletter over an attachment.
	 *
	 * The markup is what the editor saves for the block: a `mediaId`, no size slug, and the
	 * full file in the `src`.
	 *
	 * @param int $id Attachment ID.
	 * @return string Rendered email HTML.
	 */
	private function render_media_text( int $id ): string {
		$src = esc_url( (string) wp_get_attachment_url( $id ) );

		return $this->render(
			'<!-- wp:media-text {"mediaId":' . $id . ',"mediaType":"image","mediaWidth":50} -->'
			. '<div class="wp-block-media-text is-stacked-on-mobile">'
			. '<figure class="wp-block-media-text__media"><img src="' . $src . '" alt="" class="wp-image-' . $id . ' size-full"/></figure>'
			. '<div class="wp-block-media-text__content"><!-- wp:paragraph --><p>Beside the image.</p><!-- /wp:paragraph --></div>'
			. '</div><!-- /wp:media-text -->'
		);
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
				'post_title'   => 'Image rendition newsletter',
				'post_content' => wp_slash( $content ),
			]
		);

		return Renderer_Controller::render_wc( get_post( $post_id ) );
	}

	/**
	 * The first block image tag in the HTML.
	 *
	 * Picked out by the responsive style the package normalizes every block image with,
	 * which the open-tracking pixel does not carry.
	 *
	 * @param string $html HTML.
	 * @return string|null
	 */
	private function content_image( string $html ): ?string {
		if ( ! preg_match( '/<img\b(?![^>]*\bclass="[^"]*custom-logo)[^>]*max-width: \d+(?:%|px)[^>]*>/i', $html, $tag ) ) {
			return null;
		}

		return $tag[0];
	}

	/**
	 * Read a pixel dimension attribute off an image tag.
	 *
	 * @param string $img  Image tag.
	 * @param string $name Attribute name.
	 * @return int|null
	 */
	private function attribute( string $img, string $name ): ?int {
		if ( ! preg_match( '/\b' . preg_quote( $name, '/' ) . '="(\d+)"/', $img, $value ) ) {
			return null;
		}

		return (int) $value[1];
	}
}
