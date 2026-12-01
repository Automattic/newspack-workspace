<?php
/**
 * Tests for the My Account avatar upload.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Avatar;

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once __DIR__ . '/../mocks/class-simple-local-avatars.php';

/**
 * Test the My_Account_Avatar class.
 */
class Newspack_Test_My_Account_Avatar extends WP_UnitTestCase {
	/**
	 * Reader whose avatar the tests change.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Temporary files to clean up.
	 *
	 * @var string[]
	 */
	private $temp_files = [];

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'show_avatars', 1 );
		$this->user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->user_id );
		$GLOBALS['simple_local_avatars'] = null;
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$directory = My_Account_Avatar::get_directory();
		foreach ( glob( $directory['path'] . '/*' ) as $file ) {
			wp_delete_file( $file );
		}
		unset( $GLOBALS['simple_local_avatars'] );
		$_POST = [];
		parent::tear_down();
	}

	/**
	 * Create an image file.
	 *
	 * @param int    $width  Width.
	 * @param int    $height Height.
	 * @param string $type   'jpeg', 'png', 'webp' or 'gif'.
	 *
	 * @return string Path.
	 */
	private function create_image( int $width, int $height, string $type = 'jpeg' ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 200, 30, 90 ) );
		$path = wp_tempnam( 'avatar-test' );
		switch ( $type ) {
			case 'png':
				imagepng( $image, $path );
				break;
			case 'webp':
				imagewebp( $image, $path );
				break;
			case 'gif':
				imagegif( $image, $path );
				break;
			default:
				imagejpeg( $image, $path );
		}
		$this->temp_files[] = $path;
		return $path;
	}

	/**
	 * Create a JPEG carrying an EXIF description and an XMP packet.
	 *
	 * @param string $exif_text Text stored in the EXIF ImageDescription tag.
	 * @param string $xmp_text  Text stored in the XMP packet.
	 *
	 * @return string Path.
	 */
	private function create_jpeg_with_metadata( string $exif_text, string $xmp_text ): string {
		$path   = $this->create_image( 600, 400 );
		$jpeg   = file_get_contents( $path ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$ascii  = $exif_text . "\0";
		$tiff   = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvVV', 0x010E, 2, strlen( $ascii ), 26 ) . pack( 'V', 0 ) . $ascii;
		$exif   = "Exif\0\0" . $tiff;
		$xmp    = "http://ns.adobe.com/xap/1.0/\0" . '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description>' . $xmp_text . '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$app1   = static function ( string $payload ): string {
			return "\xFF\xE1" . pack( 'n', strlen( $payload ) + 2 ) . $payload;
		};
		$tagged = substr( $jpeg, 0, 2 ) . $app1( $exif ) . $app1( $xmp ) . substr( $jpeg, 2 );
		file_put_contents( $path, $tagged ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		return $path;
	}

	/**
	 * Absolute path of a stored file.
	 *
	 * @param string $relative_path Path relative to uploads.
	 *
	 * @return string
	 */
	private function uploads_path( string $relative_path ): string {
		$uploads = wp_get_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . $relative_path;
	}

	/**
	 * A JPEG is cropped to a centered square, resized, and stored in our meta.
	 */
	public function test_set_avatar_stores_square_crop() {
		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 900, 600 ), 'portrait.jpg' );
		$this->assertTrue( $result );

		$meta = get_user_option( My_Account_Avatar::META_KEY, $this->user_id );
		$this->assertIsArray( $meta );
		$this->assertStringStartsWith( My_Account_Avatar::DIRECTORY . '/', $meta['full'] );
		$this->assertStringEndsWith( '.' . $this->output_extension(), $meta['full'] );
		$this->assertFileExists( $this->uploads_path( $meta['full'] ) );
		$this->assertFileExists( $this->uploads_path( $meta['small'] ) );

		$full = getimagesize( $this->uploads_path( $meta['full'] ) );
		$this->assertSame( [ 512, 512 ], [ $full[0], $full[1] ] );
		$small = getimagesize( $this->uploads_path( $meta['small'] ) );
		$this->assertSame( [ 128, 128 ], [ $small[0], $small[1] ] );
		$this->assertTrue( My_Account_Avatar::has_avatar( $this->user_id ) );
	}

	/**
	 * EXIF and XMP in the upload, such as a phone's GPS position, are not kept in
	 * either saved copy.
	 */
	public function test_set_avatar_strips_metadata() {
		$source = $this->create_jpeg_with_metadata( 'NEWSPACK-EXIF-MARKER', 'NEWSPACK-XMP-MARKER' );
		$this->assertStringContainsString( 'NEWSPACK-EXIF-MARKER', (string) @exif_read_data( $source )['ImageDescription'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $source, 'portrait.jpg' ) );
		$paths = My_Account_Avatar::get_stored_paths( $this->user_id );
		$this->assertArrayHasKey( 'small', $paths );

		foreach ( $paths as $relative_path ) {
			$contents = file_get_contents( $this->uploads_path( $relative_path ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$this->assertStringNotContainsString( 'NEWSPACK-EXIF-MARKER', $contents );
			$this->assertStringNotContainsString( 'NEWSPACK-XMP-MARKER', $contents );
			$this->assertStringNotContainsString( 'http://ns.adobe.com/xap/1.0/', $contents );
			$exif = @exif_read_data( $this->uploads_path( $relative_path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->assertArrayNotHasKey( 'ImageDescription', is_array( $exif ) ? $exif : [] );
		}
	}

	/**
	 * The Imagick fallback, used when GD is unavailable, also saves no EXIF or XMP.
	 */
	public function test_imagick_fallback_strips_metadata() {
		My_Account_Avatar::image_editors();
		if ( ! \Newspack\My_Account_Avatar_Imagick_Editor::test() ) {
			$this->markTestSkipped( 'Imagick is not available.' );
		}
		$editor = new \Newspack\My_Account_Avatar_Imagick_Editor( $this->create_jpeg_with_metadata( 'NEWSPACK-EXIF-MARKER', 'NEWSPACK-XMP-MARKER' ) );
		$this->assertTrue( $editor->load() );
		$saved = $editor->save( get_temp_dir() . 'avatar-imagick-test.jpg', 'image/jpeg' );
		$this->assertIsArray( $saved );
		$this->temp_files[] = $saved['path'];

		$contents = file_get_contents( $saved['path'] ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$this->assertStringNotContainsString( 'NEWSPACK-EXIF-MARKER', $contents );
		$this->assertStringNotContainsString( 'NEWSPACK-XMP-MARKER', $contents );
	}

	/**
	 * The format photos are saved in: WebP where the avatar image editor writes it.
	 *
	 * @return string Extension.
	 */
	private function output_extension(): string {
		My_Account_Avatar::image_editors();
		return \Newspack\My_Account_Avatar_GD_Editor::test() && \Newspack\My_Account_Avatar_GD_Editor::supports_mime_type( 'image/webp' ) ? 'webp' : 'jpg';
	}

	/**
	 * A small image is not scaled up, and every upload is saved in the same
	 * format, whatever it came in as, with both copies.
	 */
	public function test_set_avatar_keeps_small_images_and_one_format() {
		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 80, 'png' ), 'me.png' ) );
		$paths = My_Account_Avatar::get_stored_paths( $this->user_id );
		foreach ( [ 'full', 'small' ] as $key ) {
			$this->assertStringEndsWith( '.' . $this->output_extension(), $paths[ $key ] );
			$size = getimagesize( $this->uploads_path( $paths[ $key ] ) );
			$this->assertSame( [ 80, 80 ], [ $size[0], $size[1] ] );
		}

		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'me.jpg' ) );
		$this->assertStringEndsWith( '.' . $this->output_extension(), My_Account_Avatar::get_stored_paths( $this->user_id )['full'] );
	}

	/**
	 * A large, photo-like upload is stored as two small files without metadata.
	 */
	public function test_set_avatar_stores_small_optimised_files() {
		$image = imagecreatetruecolor( 3000, 3000 );
		for ( $y = 0; $y < 3000; $y += 2 ) {
			imagefilledrectangle( $image, 0, $y, 2999, $y + 1, imagecolorallocate( $image, (int) ( $y / 12 ), 80, 255 - (int) ( $y / 12 ) ) );
		}
		for ( $i = 0; $i < 400; $i++ ) {
			$color = imagecolorallocatealpha( $image, ( $i * 53 ) % 256, ( $i * 97 ) % 256, ( $i * 151 ) % 256, 60 );
			imagefilledellipse( $image, ( $i * 7919 ) % 3000, ( $i * 104729 ) % 3000, 40 + ( $i * 13 ) % 560, 40 + ( $i * 29 ) % 560, $color );
		}
		imagefilter( $image, IMG_FILTER_GAUSSIAN_BLUR );
		$source = wp_tempnam( 'avatar-test' );
		imagepng( $image, $source, 9 );
		$this->temp_files[] = $source;
		$this->assertLessThan( 5 * MB_IN_BYTES, filesize( $source ) );

		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $source, 'detailed.png' ) );
		$paths = My_Account_Avatar::get_stored_paths( $this->user_id );
		$limits = [
			'full'  => 100 * KB_IN_BYTES,
			'small' => 20 * KB_IN_BYTES,
		];
		foreach ( $limits as $key => $limit ) {
			$path = $this->uploads_path( $paths[ $key ] );
			$this->assertStringEndsWith( '.' . $this->output_extension(), $path );
			$this->assertSame( 'webp' === $this->output_extension() ? 'image/webp' : 'image/jpeg', wp_get_image_mime( $path ) );
			$this->assertLessThan( $limit, filesize( $path ), "The $key copy is too large." );
			$contents = file_get_contents( $path ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$this->assertStringNotContainsString( 'Exif', $contents );
			$this->assertStringNotContainsString( 'http://ns.adobe.com/xap/1.0/', $contents );
		}
	}

	/**
	 * Transparency survives in WebP, and is flattened onto white, not black, in JPEG.
	 */
	public function test_transparency_is_kept_or_flattened_onto_white() {
		$image = imagecreatetruecolor( 200, 200 );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		$source = wp_tempnam( 'avatar-test' );
		imagepng( $image, $source );
		$this->temp_files[] = $source;

		My_Account_Avatar::image_editors();
		$formats = [
			'image/webp' => 'webp',
			'image/jpeg' => 'jpg',
		];
		foreach ( $formats as $mime_type => $extension ) {
			if ( ! \Newspack\My_Account_Avatar_GD_Editor::supports_mime_type( $mime_type ) ) {
				continue;
			}
			$editor = new \Newspack\My_Account_Avatar_GD_Editor( $source );
			$this->assertTrue( $editor->load() );
			$saved = $editor->save( get_temp_dir() . 'avatar-alpha-test.' . $extension, $mime_type );
			$this->temp_files[] = $saved['path'];

			$output = 'image/webp' === $mime_type ? imagecreatefromwebp( $saved['path'] ) : imagecreatefromjpeg( $saved['path'] );
			$pixel  = imagecolorsforindex( $output, imagecolorat( $output, 10, 10 ) );
			if ( 'image/webp' === $mime_type ) {
				$this->assertSame( 127, $pixel['alpha'] );
			} else {
				$this->assertGreaterThan( 245, $pixel['red'] );
				$this->assertGreaterThan( 245, $pixel['green'] );
				$this->assertGreaterThan( 245, $pixel['blue'] );
			}
		}
	}

	/**
	 * Files that are not JPEG, PNG or WebP images are refused.
	 */
	public function test_set_avatar_rejects_other_types() {
		$text = wp_tempnam( 'avatar-test' );
		file_put_contents( $text, 'not an image' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		$this->temp_files[] = $text;

		$result = My_Account_Avatar::set_avatar( $this->user_id, $text, 'photo.jpg' );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_type', $result->get_error_code() );

		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 50, 50, 'gif' ), 'photo.gif' );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_type', $result->get_error_code() );

		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 50, 50 ), 'photo.php' );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_type', $result->get_error_code() );

		$this->assertEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );
	}

	/**
	 * Write bytes to a temporary file.
	 *
	 * @param string $bytes Contents.
	 *
	 * @return string Path.
	 */
	private function write_temp( string $bytes ): string {
		$path = wp_tempnam( 'avatar-test' );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		$this->temp_files[] = $path;
		return $path;
	}

	/**
	 * A PNG chunk.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data.
	 *
	 * @return string
	 */
	private function png_chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/**
	 * Animated PNGs and WebPs are refused: only their first frame would be measured
	 * and processed.
	 */
	public function test_set_avatar_rejects_animated_images() {
		$png   = file_get_contents( $this->create_image( 100, 100, 'png' ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$ihdr  = 8 + 8 + 13 + 4;
		$apng  = substr( $png, 0, $ihdr ) . $this->png_chunk( 'acTL', pack( 'NN', 2, 0 ) ) . substr( $png, $ihdr );
		$error = My_Account_Avatar::set_avatar( $this->user_id, $this->write_temp( $apng ), 'animated.png' );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_image', $error->get_error_code() );

		$vp8x  = 'VP8X' . pack( 'V', 10 ) . chr( 0x02 ) . "\0\0\0" . substr( pack( 'V', 99 ), 0, 3 ) . substr( pack( 'V', 99 ), 0, 3 );
		$anim  = 'ANIM' . pack( 'V', 6 ) . pack( 'V', 0 ) . pack( 'v', 0 );
		$body  = 'WEBP' . $vp8x . $anim;
		$webp  = 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
		$this->assertTrue( My_Account_Avatar::is_animated( $this->write_temp( $webp ), 'image/webp' ) );
		$this->assertFalse( My_Account_Avatar::is_animated( $this->create_image( 50, 50, 'webp' ), 'image/webp' ) );
		$this->assertFalse( My_Account_Avatar::is_animated( $this->create_image( 50, 50, 'png' ), 'image/png' ) );

		$this->assertEmpty( My_Account_Avatar::get_stored_paths( $this->user_id ) );
	}

	/**
	 * An image whose header declares more pixels than the cap is refused before
	 * anything decodes it.
	 */
	public function test_set_avatar_rejects_huge_dimensions() {
		$png   = "\x89PNG\r\n\x1a\n" . $this->png_chunk( 'IHDR', pack( 'NNCCCCC', 6000, 6000, 8, 2, 0, 0, 0 ) ) . $this->png_chunk( 'IEND', '' );
		$error = My_Account_Avatar::set_avatar( $this->user_id, $this->write_temp( $png ), 'huge.png' );
		$this->assertWPError( $error );
		$this->assertSame( 'too_many_pixels', $error->get_error_code() );
	}

	/**
	 * Files over the size cap are refused.
	 */
	public function test_set_avatar_rejects_large_files() {
		$limit = function () {
			return 100;
		};
		add_filter( 'upload_size_limit', $limit );
		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'photo.jpg' );
		remove_filter( 'upload_size_limit', $limit );

		$this->assertWPError( $result );
		$this->assertSame( 'too_large', $result->get_error_code() );
	}

	/**
	 * Nothing is stored while the site does not show avatars.
	 */
	public function test_set_avatar_requires_show_avatars() {
		update_option( 'show_avatars', 0 );
		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 100 ), 'photo.jpg' );
		$this->assertWPError( $result );
		$this->assertSame( 'disabled', $result->get_error_code() );
	}

	/**
	 * With avatars turned off, a reader can still remove the photo they uploaded,
	 * and the settings offer only that.
	 */
	public function test_remove_allowed_while_avatars_are_off() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		update_option( 'show_avatars', 0 );

		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'value="remove"', $html );
		$this->assertStringNotContainsString( 'type="file"', $html );

		$_POST = [
			'action'                        => My_Account_Avatar::ACTION,
			My_Account_Avatar::NONCE_FIELD  => wp_create_nonce( My_Account_Avatar::NONCE_ACTION ),
			My_Account_Avatar::SUBMIT_FIELD => 'upload',
		];
		$this->assertSame( My_Account_Avatar::get_error_message( 'disabled' ), My_Account_Avatar::process_request()['message'] );

		$_POST[ My_Account_Avatar::SUBMIT_FIELD ] = 'remove';
		$this->assertSame( 'success', My_Account_Avatar::process_request()['type'] );
		$this->assertEmpty( My_Account_Avatar::get_stored_paths( $this->user_id ) );

		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Uploads beyond the hourly limit are refused.
	 */
	public function test_set_avatar_rate_limit() {
		$limit = function () {
			return 2;
		};
		add_filter( 'newspack_my_account_avatar_upload_limit', $limit );
		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 100 ), 'a.jpg' ) );
		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 100 ), 'b.jpg' ) );
		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 100 ), 'c.jpg' );
		remove_filter( 'newspack_my_account_avatar_upload_limit', $limit );

		$this->assertWPError( $result );
		$this->assertSame( 'rate_limited', $result->get_error_code() );
	}

	/**
	 * Upload errors from PHP map to their messages, and a file that did not come
	 * through an HTTP upload is refused.
	 */
	public function test_handle_upload_errors() {
		$this->assertSame( 'no_file', My_Account_Avatar::handle_upload( $this->user_id, [] )->get_error_code() );
		$base = [
			'name'     => 'photo.jpg',
			'tmp_name' => $this->create_image( 100, 100 ),
		];
		$this->assertSame( 'no_file', My_Account_Avatar::handle_upload( $this->user_id, $base + [ 'error' => UPLOAD_ERR_NO_FILE ] )->get_error_code() );
		$this->assertSame( 'too_large', My_Account_Avatar::handle_upload( $this->user_id, $base + [ 'error' => UPLOAD_ERR_INI_SIZE ] )->get_error_code() );
		$this->assertSame( 'upload_failed', My_Account_Avatar::handle_upload( $this->user_id, $base + [ 'error' => UPLOAD_ERR_OK ] )->get_error_code() );
		$this->assertEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );
	}

	/**
	 * Replacing a photo deletes the previous files.
	 */
	public function test_replace_deletes_previous_files() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$first = get_user_option( My_Account_Avatar::META_KEY, $this->user_id );
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'b.jpg' );
		$second = get_user_option( My_Account_Avatar::META_KEY, $this->user_id );

		$this->assertNotSame( $first['full'], $second['full'] );
		$this->assertFileDoesNotExist( $this->uploads_path( $first['full'] ) );
		$this->assertFileDoesNotExist( $this->uploads_path( $first['small'] ) );
		$this->assertFileExists( $this->uploads_path( $second['full'] ) );
	}

	/**
	 * Removing the photo deletes its files and meta.
	 */
	public function test_remove_avatar() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$meta = get_user_option( My_Account_Avatar::META_KEY, $this->user_id );

		My_Account_Avatar::remove_avatar( $this->user_id );

		$this->assertEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );
		$this->assertFileDoesNotExist( $this->uploads_path( $meta['full'] ) );
		$this->assertFileDoesNotExist( $this->uploads_path( $meta['small'] ) );
		$this->assertFalse( My_Account_Avatar::has_avatar( $this->user_id ) );
	}

	/**
	 * Meta pointing outside the photos directory is never deleted or served.
	 */
	public function test_meta_outside_directory_is_ignored() {
		$uploads = wp_get_upload_dir();
		$outside = trailingslashit( $uploads['basedir'] ) . 'keep-me.txt';
		file_put_contents( $outside, 'keep' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents
		$this->temp_files[] = $outside;
		update_user_option( $this->user_id, My_Account_Avatar::META_KEY, [ 'full' => My_Account_Avatar::DIRECTORY . '/../keep-me.txt' ] );

		$this->assertStringNotContainsString( 'keep-me', get_avatar_url( $this->user_id ) );
		My_Account_Avatar::remove_avatar( $this->user_id );
		$this->assertFileExists( $outside );
	}

	/**
	 * Deleting the account deletes the photo.
	 */
	public function test_deleting_user_deletes_avatar() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$meta = get_user_option( My_Account_Avatar::META_KEY, $this->user_id );
		$this->assertFileExists( $this->uploads_path( $meta['full'] ) );

		wp_set_current_user( 0 );
		wp_delete_user( $this->user_id );

		$this->assertFileDoesNotExist( $this->uploads_path( $meta['full'] ) );
		$this->assertFileDoesNotExist( $this->uploads_path( $meta['small'] ) );
	}

	/**
	 * The avatar filter serves the photo, picking the small copy for small sizes, and
	 * leaves users without one on the default.
	 */
	public function test_avatar_data_filter() {
		$other = self::factory()->user->create();
		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $this->user_id ) );

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 600, 600 ), 'a.jpg' );
		$meta    = get_user_option( My_Account_Avatar::META_KEY, $this->user_id );
		$uploads = wp_get_upload_dir();

		$this->assertSame( trailingslashit( $uploads['baseurl'] ) . $meta['small'], get_avatar_url( $this->user_id, [ 'size' => 64 ] ) );
		$this->assertSame( trailingslashit( $uploads['baseurl'] ) . $meta['full'], get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
		$this->assertStringContainsString( $meta['small'], get_avatar_url( get_userdata( $this->user_id ), [ 'size' => 32 ] ) );
		$this->assertStringContainsString( $meta['small'], get_avatar_url( get_userdata( $this->user_id )->user_email, [ 'size' => 32 ] ) );

		$comment_id = self::factory()->comment->create( [ 'user_id' => $this->user_id ] );
		$this->assertStringContainsString( $meta['small'], get_avatar_url( get_comment( $comment_id ), [ 'size' => 32 ] ) );

		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $this->user_id, [ 'force_default' => true ] ) );
		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $other ) );

		$avatar = get_avatar( $this->user_id, 32 );
		$this->assertStringContainsString( $meta['small'], $avatar );
	}

	/**
	 * With Simple Local Avatars active, the photo is stored in its format and our
	 * own meta and small copy are skipped.
	 */
	public function test_simple_local_avatars_storage() {
		$stub                            = new Simple_Local_Avatars();
		$GLOBALS['simple_local_avatars'] = $stub;

		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 600, 400 ), 'a.jpg' ) );
		$this->assertEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );

		$sla       = get_user_meta( $this->user_id, My_Account_Avatar::SIMPLE_LOCAL_AVATARS_META_KEY, true );
		$directory = My_Account_Avatar::get_directory();
		$this->assertStringStartsWith( $directory['url'] . '/', $sla['full'] );
		$this->assertArrayNotHasKey( 'media_id', $sla );
		$this->assertTrue( My_Account_Avatar::has_avatar( $this->user_id ) );
		$this->assertCount( 1, glob( $directory['path'] . '/*' ) );

		$full_path = str_replace( $directory['url'], $directory['path'], $sla['full'] );
		$this->assertFileExists( $full_path );

		My_Account_Avatar::remove_avatar( $this->user_id );
		$this->assertContains( $this->user_id, $stub->deleted );
		$this->assertEmpty( get_user_meta( $this->user_id, My_Account_Avatar::SIMPLE_LOCAL_AVATARS_META_KEY, true ) );
		$this->assertFileDoesNotExist( $full_path );
	}

	/**
	 * Deleting an account removes our Simple Local Avatars photo, but an avatar
	 * someone assigned from the media library is left to that plugin.
	 */
	public function test_simple_local_avatars_user_deletion() {
		$stub                            = new Simple_Local_Avatars();
		$GLOBALS['simple_local_avatars'] = $stub;

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$sla       = get_user_meta( $this->user_id, My_Account_Avatar::SIMPLE_LOCAL_AVATARS_META_KEY, true );
		$directory = My_Account_Avatar::get_directory();
		$full_path = str_replace( $directory['url'], $directory['path'], $sla['full'] );

		My_Account_Avatar::delete_user_avatar( $this->user_id );
		$this->assertFileDoesNotExist( $full_path );

		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		update_user_meta(
			$author,
			My_Account_Avatar::SIMPLE_LOCAL_AVATARS_META_KEY,
			[
				'media_id' => 123,
				'full'     => 'https://example.test/wp-content/uploads/2026/12/author.jpg',
			]
		);
		$stub->deleted = [];
		My_Account_Avatar::delete_user_avatar( $author );
		$this->assertNotContains( $author, $stub->deleted );
	}

	/**
	 * A photo stored through Simple Local Avatars keeps showing after that plugin
	 * is deactivated, while an avatar it holds from the media library does not.
	 */
	public function test_photo_survives_simple_local_avatars_deactivation() {
		$GLOBALS['simple_local_avatars'] = new Simple_Local_Avatars();
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$full = get_user_meta( $this->user_id, My_Account_Avatar::SIMPLE_LOCAL_AVATARS_META_KEY, true )['full'];

		$GLOBALS['simple_local_avatars'] = null;
		$this->assertTrue( My_Account_Avatar::has_avatar( $this->user_id ) );
		$this->assertSame( $full, get_avatar_url( $this->user_id ) );

		update_user_meta(
			$this->user_id,
			My_Account_Avatar::SIMPLE_LOCAL_AVATARS_META_KEY,
			[
				'media_id' => 123,
				'full'     => 'https://example.test/wp-content/uploads/2026/12/library.jpg',
			]
		);
		$this->assertFalse( My_Account_Avatar::has_avatar( $this->user_id ) );
		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $this->user_id ) );
	}

	/**
	 * The fallback photo is stored per site, like its files.
	 */
	public function test_fallback_paths_are_stored_per_site() {
		global $wpdb;
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$this->assertNotEmpty( get_user_meta( $this->user_id, $wpdb->get_blog_prefix() . My_Account_Avatar::META_KEY, true ) );
		$this->assertEmpty( get_user_meta( $this->user_id, My_Account_Avatar::META_KEY, true ) );
	}

	/**
	 * A Simple Local Avatars avatar wins over our fallback.
	 */
	public function test_fallback_steps_aside_for_existing_url() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$args = My_Account_Avatar::filter_avatar_data(
			[
				'size' => 96,
				'url'  => 'https://example.test/local.jpg',
			],
			$this->user_id
		);
		$this->assertSame( 'https://example.test/local.jpg', $args['url'] );

		$args = My_Account_Avatar::filter_avatar_data(
			[
				'size' => 96,
				'url'  => false,
			],
			$this->user_id
		);
		$this->assertFalse( $args['url'] );
	}

	/**
	 * A reader can change only their own photo.
	 */
	public function test_can_change_only_own_avatar() {
		$other = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->assertTrue( My_Account_Avatar::can_change( $this->user_id ) );
		$this->assertFalse( My_Account_Avatar::can_change( $other ) );

		wp_set_current_user( 0 );
		$this->assertFalse( My_Account_Avatar::can_change( $this->user_id ) );
	}

	/**
	 * An unverified reader cannot change their photo while My Account is locked.
	 */
	public function test_can_change_requires_verified_reader() {
		$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $reader, \Newspack\Reader_Activation::READER, true );
		wp_set_current_user( $reader );
		$this->assertFalse( My_Account_Avatar::can_change( $reader ) );

		\Newspack\Reader_Activation::set_reader_verified( $reader, false );
		$this->assertTrue( My_Account_Avatar::can_change( $reader ) );
	}

	/**
	 * The form acts on the signed-in user only, ignoring any user ID in the request.
	 */
	public function test_process_request_ignores_posted_user() {
		$other = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $other );
		My_Account_Avatar::set_avatar( $other, $this->create_image( 300, 300 ), 'a.jpg' );
		wp_set_current_user( $this->user_id );

		$_POST = [
			'action'                        => My_Account_Avatar::ACTION,
			My_Account_Avatar::NONCE_FIELD  => wp_create_nonce( My_Account_Avatar::NONCE_ACTION ),
			My_Account_Avatar::SUBMIT_FIELD => 'remove',
			'user_id'                       => $other,
			'user'                          => $other,
		];
		$result = My_Account_Avatar::process_request();

		$this->assertSame( 'success', $result['type'] );
		$this->assertNotEmpty( get_user_option( My_Account_Avatar::META_KEY, $other ) );
	}

	/**
	 * A bad nonce changes nothing, and other forms are left alone.
	 */
	public function test_process_request_nonce() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );

		$_POST  = [
			'action'                        => My_Account_Avatar::ACTION,
			My_Account_Avatar::NONCE_FIELD  => 'nope',
			My_Account_Avatar::SUBMIT_FIELD => 'remove',
		];
		$result = My_Account_Avatar::process_request();
		$this->assertSame( 'error', $result['type'] );
		$this->assertNotEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );

		$_POST = [ 'action' => 'save_account_details' ];
		$this->assertNull( My_Account_Avatar::process_request() );

		$_POST = [
			'action'                        => My_Account_Avatar::ACTION,
			My_Account_Avatar::NONCE_FIELD  => wp_create_nonce( My_Account_Avatar::NONCE_ACTION ),
			My_Account_Avatar::SUBMIT_FIELD => 'remove',
		];
		$result = My_Account_Avatar::process_request();
		$this->assertSame( 'success', $result['type'] );
		$this->assertEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );
	}

	/**
	 * The settings render only for the signed-in owner, with Remove only when
	 * there is a photo to remove.
	 */
	public function test_render_settings() {
		$user = get_userdata( $this->user_id );

		ob_start();
		My_Account_Avatar::render_settings( $user );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'enctype="multipart/form-data"', $html );
		$this->assertStringContainsString( 'Upload photo', $html );
		$this->assertStringNotContainsString( 'Remove photo', $html );

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		ob_start();
		My_Account_Avatar::render_settings( $user );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Change photo', $html );
		$this->assertStringContainsString( 'Remove photo', $html );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		ob_start();
		My_Account_Avatar::render_settings( $user );
		$this->assertSame( '', ob_get_clean() );
	}
}
