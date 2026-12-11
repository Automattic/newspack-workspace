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
	 * Theme active before the test.
	 *
	 * @var string
	 */
	private $original_theme;

	/**
	 * Simple Local Avatars stand-in, while a test has it active.
	 *
	 * @var Simple_Local_Avatars|null
	 */
	private $simple_local_avatars;

	/**
	 * Temporary files to clean up.
	 *
	 * @var string[]
	 */
	private $temp_files = [];

	/**
	 * Requests sent to Gravatar during the test.
	 *
	 * @var array[]
	 */
	private $gravatar_requests = [];

	/**
	 * How Gravatar answers during the test: a status code, or an error.
	 *
	 * @var int|WP_Error
	 */
	private $gravatar_response = 404;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		$this->original_theme = get_stylesheet();
		switch_theme( 'twentytwentyfive' );
		update_option( 'show_avatars', 1 );
		\Newspack\Reader_Activation::update_setting( My_Account_Avatar::SETTING, true );
		$this->user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->user_id );
		add_filter( 'pre_http_request', [ $this, 'answer_gravatar' ], 10, 3 );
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
		$reader_photos = get_posts(
			[
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'numberposts' => 100,
				'fields'      => 'ids',
				'meta_key'    => My_Account_Avatar::ATTACHMENT_FLAG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			]
		);
		foreach ( $reader_photos as $attachment_id ) {
			wp_delete_attachment( $attachment_id, true );
		}
		if ( $this->simple_local_avatars ) {
			$this->simple_local_avatars->remove();
			$this->simple_local_avatars = null;
		}
		unset( $GLOBALS['pagenow'], $_GET[ My_Account_Avatar::LIST_FILTER_PARAM ] );
		$_POST = [];
		switch_theme( $this->original_theme );
		parent::tear_down();
	}

	/**
	 * Answer requests to Gravatar with a status code or an error, and record them.
	 *
	 * @param mixed  $pre  Response to short-circuit with.
	 * @param array  $args Request arguments.
	 * @param string $url  Request URL.
	 *
	 * @return mixed
	 */
	public function answer_gravatar( $pre, $args, $url ) {
		if ( 'gravatar.com' !== substr( (string) wp_parse_url( $url, PHP_URL_HOST ), -12 ) ) {
			return $pre;
		}
		$this->gravatar_requests[] = [
			'url'     => $url,
			'method'  => $args['method'],
			'timeout' => $args['timeout'],
		];
		if ( is_wp_error( $this->gravatar_response ) ) {
			return $this->gravatar_response;
		}
		return [
			'headers'  => [],
			'body'     => '',
			'response' => [
				'code'    => $this->gravatar_response,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * Set how Gravatar answers.
	 *
	 * @param int|WP_Error $response Status code to answer with, or the error to fail with.
	 */
	private function mock_gravatar( $response ): void {
		$this->gravatar_response = $response;
	}

	/**
	 * The Gravatar hash WordPress prints for the user.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string
	 */
	private function get_email_hash( int $user_id ): string {
		return hash( 'sha256', strtolower( trim( get_userdata( $user_id )->user_email ) ) );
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
	 * Add an ordinary JPEG to the media library.
	 *
	 * @param int $side Width and height.
	 *
	 * @return int Attachment ID.
	 */
	private function create_library_attachment( int $side ): int {
		$path = get_temp_dir() . 'library-' . wp_generate_password( 8, false ) . '.jpg';
		copy( $this->create_image( $side, $side ), $path );
		$this->temp_files[] = $path;
		return self::factory()->attachment->create_upload_object( $path );
	}

	/**
	 * Paths of the user's stored photo: the full file and, when generated, the
	 * reader avatar size.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array<string, string>
	 */
	private function stored_files( int $user_id ): array {
		$attachment_id = My_Account_Avatar::get_attachment_id( $user_id );
		if ( ! $attachment_id ) {
			return [];
		}
		$full     = get_attached_file( $attachment_id );
		$files    = [ 'full' => $full ];
		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $metadata['sizes'][ My_Account_Avatar::IMAGE_SIZE ]['file'] ) ) {
			$files['small'] = trailingslashit( dirname( $full ) ) . $metadata['sizes'][ My_Account_Avatar::IMAGE_SIZE ]['file'];
		}
		return $files;
	}

	/**
	 * A JPEG is cropped to a centered square, resized, and added to the media
	 * library as the reader's attachment with only the reader avatar size.
	 */
	public function test_set_avatar_stores_square_crop_as_attachment() {
		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 900, 600 ), 'portrait.jpg' ) );

		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$this->assertGreaterThan( 0, $attachment_id );
		$this->assertSame( $this->user_id, (int) get_post_field( 'post_author', $attachment_id ) );
		$this->assertSame( '1', get_post_meta( $attachment_id, My_Account_Avatar::ATTACHMENT_FLAG, true ) );
		$this->assertNotEmpty( get_post_meta( $attachment_id, '_wp_attached_file', true ) );
		$this->assertSame( [ My_Account_Avatar::IMAGE_SIZE ], array_keys( wp_get_attachment_metadata( $attachment_id )['sizes'] ) );

		$files = $this->stored_files( $this->user_id );
		$this->assertStringEndsWith( '.' . $this->output_extension(), $files['full'] );
		$full = getimagesize( $files['full'] );
		$this->assertSame( [ 512, 512 ], [ $full[0], $full[1] ] );
		$small = getimagesize( $files['small'] );
		$this->assertSame( [ 128, 128 ], [ $small[0], $small[1] ] );
		$this->assertTrue( My_Account_Avatar::has_avatar( $this->user_id ) );
	}

	/**
	 * Other uploads never get the reader avatar size.
	 */
	public function test_other_uploads_skip_the_reader_avatar_size() {
		$attachment_id = $this->create_library_attachment( 600 );
		$metadata      = wp_get_attachment_metadata( $attachment_id );
		$this->assertArrayNotHasKey( My_Account_Avatar::IMAGE_SIZE, $metadata['sizes'] ?? [] );
		wp_delete_attachment( $attachment_id, true );
	}

	/**
	 * EXIF and XMP in the upload, such as a phone's GPS position, are not kept in
	 * either saved copy.
	 */
	public function test_set_avatar_strips_metadata() {
		$source = $this->create_jpeg_with_metadata( 'NEWSPACK-EXIF-MARKER', 'NEWSPACK-XMP-MARKER' );
		$this->assertStringContainsString( 'NEWSPACK-EXIF-MARKER', (string) @exif_read_data( $source )['ImageDescription'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $source, 'portrait.jpg' ) );
		$files = $this->stored_files( $this->user_id );
		$this->assertArrayHasKey( 'small', $files );

		foreach ( $files as $path ) {
			$contents = file_get_contents( $path ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$this->assertStringNotContainsString( 'NEWSPACK-EXIF-MARKER', $contents );
			$this->assertStringNotContainsString( 'NEWSPACK-XMP-MARKER', $contents );
			$this->assertStringNotContainsString( 'http://ns.adobe.com/xap/1.0/', $contents );
			$exif = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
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
	 * format, whatever it came in as.
	 */
	public function test_set_avatar_keeps_small_images_and_one_format() {
		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 80, 'png' ), 'me.png' ) );
		$files = $this->stored_files( $this->user_id );
		$this->assertStringEndsWith( '.' . $this->output_extension(), $files['full'] );
		$size = getimagesize( $files['full'] );
		$this->assertSame( [ 80, 80 ], [ $size[0], $size[1] ] );
		$this->assertStringContainsString( basename( $files['full'] ), get_avatar_url( $this->user_id, [ 'size' => 32 ] ) );

		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'me.jpg' ) );
		$this->assertStringEndsWith( '.' . $this->output_extension(), $this->stored_files( $this->user_id )['full'] );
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
		$files  = $this->stored_files( $this->user_id );
		$limits = [
			'full'  => 100 * KB_IN_BYTES,
			'small' => 20 * KB_IN_BYTES,
		];
		foreach ( $limits as $key => $limit ) {
			$path = $files[ $key ];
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

		$this->assertSame( 0, My_Account_Avatar::get_attachment_id( $this->user_id ) );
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
	 * Uploads are off until the publisher turns on Reader Profile Photos: the
	 * settings stay hidden and uploads are refused.
	 */
	public function test_reader_profile_photos_setting_gates_uploads() {
		\Newspack\Reader_Activation::update_setting( My_Account_Avatar::SETTING, false );
		$this->assertFalse( My_Account_Avatar::is_enabled() );
		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		$this->assertSame( '', ob_get_clean() );
		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 100 ), 'photo.jpg' );
		$this->assertWPError( $result );
		$this->assertSame( 'disabled', $result->get_error_code() );

		\Newspack\Reader_Activation::update_setting( My_Account_Avatar::SETTING, true );
		update_option( 'show_avatars', 0 );
		$this->assertFalse( My_Account_Avatar::is_enabled() );

		update_option( 'show_avatars', 1 );
		$this->assertTrue( My_Account_Avatar::is_enabled() );
		$this->assertTrue( My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 100 ), 'photo.jpg' ) );

		add_filter( 'newspack_my_account_avatar_enabled', '__return_false' );
		$this->assertFalse( My_Account_Avatar::is_enabled() );
		remove_filter( 'newspack_my_account_avatar_enabled', '__return_false' );
	}

	/**
	 * Since `get_avatar()` asks on every call, the settings are read once and
	 * read again only after a setting or the theme changes, while the enabled
	 * filter still runs on every call.
	 */
	public function test_enabled_check_reads_settings_once_until_they_change() {
		$setting_reads = 0;
		$count_reads   = function ( $value, $name ) use ( &$setting_reads ) {
			if ( My_Account_Avatar::SETTING === $name ) {
				++$setting_reads;
			}
			return $value;
		};
		add_filter( 'newspack_reader_activation_setting', $count_reads, 10, 2 );
		My_Account_Avatar::reset_enabled_cache();

		$this->assertTrue( My_Account_Avatar::is_enabled() );
		$this->assertTrue( My_Account_Avatar::is_enabled() );
		$this->assertTrue( My_Account_Avatar::is_enabled() );
		$this->assertSame( 1, $setting_reads );

		add_filter( 'newspack_my_account_avatar_enabled', '__return_false' );
		$this->assertFalse( My_Account_Avatar::is_enabled() );
		remove_filter( 'newspack_my_account_avatar_enabled', '__return_false' );
		$this->assertTrue( My_Account_Avatar::is_enabled() );

		$option = \Newspack\Reader_Activation::OPTIONS_PREFIX . My_Account_Avatar::SETTING;
		update_option( $option, 0 );
		$this->assertFalse( My_Account_Avatar::is_enabled(), 'Setting updated' );
		update_option( $option, 1 );
		$this->assertTrue( My_Account_Avatar::is_enabled(), 'Setting updated back' );
		delete_option( $option );
		$this->assertFalse( My_Account_Avatar::is_enabled(), 'Setting deleted' );
		add_option( $option, 1 );
		$this->assertTrue( My_Account_Avatar::is_enabled(), 'Setting added' );
		update_option( 'show_avatars', 0 );
		$this->assertFalse( My_Account_Avatar::is_enabled(), 'Show Avatars off' );
		update_option( 'show_avatars', 1 );
		$this->assertTrue( My_Account_Avatar::is_enabled(), 'Show Avatars on' );

		register_theme_directory( DIR_TESTDATA . '/themedir1' );
		search_theme_directories( true );
		switch_theme( 'theme1' );
		$this->assertFalse( My_Account_Avatar::is_enabled(), 'Classic theme' );
		switch_theme( 'twentytwentyfive' );
		$this->assertTrue( My_Account_Avatar::is_enabled(), 'Block theme' );

		remove_filter( 'newspack_reader_activation_setting', $count_reads, 10 );
	}

	/**
	 * On a classic theme uploads are off whatever the settings: a stored photo is
	 * kept but not shown, Account settings has no photo controls, and the photo
	 * shows again on a block theme.
	 */
	public function test_classic_theme_hides_photos_and_controls() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$photo_url     = wp_get_attachment_url( $attachment_id );

		register_theme_directory( DIR_TESTDATA . '/themedir1' );
		search_theme_directories( true );
		switch_theme( 'theme1' );
		$this->assertFalse( wp_is_block_theme() );

		$this->assertFalse( My_Account_Avatar::is_available() );
		$this->assertFalse( My_Account_Avatar::is_enabled() );
		$result = My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 100, 100 ), 'photo.jpg' );
		$this->assertWPError( $result );
		$this->assertSame( 'disabled', $result->get_error_code() );

		$this->assertNotSame( $photo_url, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
		$this->assertSame( $attachment_id, My_Account_Avatar::get_attachment_id( $this->user_id ), 'The photo is kept.' );
		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		$this->assertSame( '', ob_get_clean() );

		switch_theme( 'twentytwentyfive' );
		$this->assertSame( $photo_url, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
	}

	/**
	 * Returning false from `newspack_my_account_avatar_enabled` hides stored
	 * reader photos, not only the upload, and they show again once it stops.
	 */
	public function test_enabled_filter_returning_false_hides_stored_photos() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$photo_url = wp_get_attachment_url( My_Account_Avatar::get_attachment_id( $this->user_id ) );

		add_filter( 'newspack_my_account_avatar_enabled', '__return_false' );
		$this->assertNotSame( $photo_url, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
		remove_filter( 'newspack_my_account_avatar_enabled', '__return_false' );
		$this->assertSame( $photo_url, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
	}

	/**
	 * Turning Reader Profile Photos off hides stored photos and the photo
	 * controls; turning it back on shows the photos again.
	 */
	public function test_setting_off_hides_photos_until_turned_back_on() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$photo_url = wp_get_attachment_url( My_Account_Avatar::get_attachment_id( $this->user_id ) );
		\Newspack\Reader_Activation::update_setting( My_Account_Avatar::SETTING, false );

		$this->assertNotSame( $photo_url, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		$this->assertSame( '', ob_get_clean() );

		\Newspack\Reader_Activation::update_setting( My_Account_Avatar::SETTING, true );
		$this->assertSame( $photo_url, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
	}

	/**
	 * The setting is stored as 1 or 0, whatever is submitted.
	 */
	public function test_setting_sanitization() {
		$option = \Newspack\Reader_Activation::OPTIONS_PREFIX . My_Account_Avatar::SETTING;
		foreach ( [
			'yes'   => 1,
			'true'  => 1,
			'1'     => 1,
			'false' => 0,
			'0'     => 0,
			''      => 0,
		] as $submitted => $stored ) {
			update_option( $option, $submitted );
			$this->assertSame( (string) $stored, (string) get_option( $option ), "Submitted: $submitted" );
		}
		update_option( $option, [ 'nope' ] );
		$this->assertSame( '0', (string) get_option( $option ) );
	}

	/**
	 * With "Show Avatars" off, the reader's photo isn't served and Account
	 * settings has no photo controls. A remove request still works, while an
	 * upload is refused.
	 */
	public function test_show_avatars_off_hides_photos_and_controls() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$photo_url = wp_get_attachment_url( My_Account_Avatar::get_attachment_id( $this->user_id ) );
		update_option( 'show_avatars', 0 );

		$this->assertNotSame( $photo_url, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		$this->assertSame( '', ob_get_clean() );

		$_POST = [
			'action'                        => My_Account_Avatar::ACTION,
			My_Account_Avatar::NONCE_FIELD  => wp_create_nonce( My_Account_Avatar::NONCE_ACTION ),
			My_Account_Avatar::SUBMIT_FIELD => 'upload',
		];
		$this->assertSame( My_Account_Avatar::get_error_message( 'disabled' ), My_Account_Avatar::process_request()['message'] );

		$_POST[ My_Account_Avatar::SUBMIT_FIELD ] = 'remove';
		$this->assertSame( 'success', My_Account_Avatar::process_request()['type'] );
		$this->assertSame( 0, My_Account_Avatar::get_attachment_id( $this->user_id ) );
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
	 * Replacing a photo deletes the previous attachment and its files once the new
	 * one is in place.
	 */
	public function test_replace_deletes_previous_attachment() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$first_id    = My_Account_Avatar::get_attachment_id( $this->user_id );
		$first_files = $this->stored_files( $this->user_id );
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'b.jpg' );
		$second_id = My_Account_Avatar::get_attachment_id( $this->user_id );

		$this->assertNotSame( $first_id, $second_id );
		$this->assertNull( get_post( $first_id ) );
		foreach ( $first_files as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertFileExists( $this->stored_files( $this->user_id )['full'] );
	}

	/**
	 * Removing the photo deletes its attachment and files.
	 */
	public function test_remove_avatar() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$files         = $this->stored_files( $this->user_id );

		My_Account_Avatar::remove_avatar( $this->user_id );

		$this->assertEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );
		$this->assertNull( get_post( $attachment_id ) );
		foreach ( $files as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertFalse( My_Account_Avatar::has_avatar( $this->user_id ) );
	}

	/**
	 * Activate the Simple Local Avatars stand-in for this test.
	 *
	 * @param array $options Plugin settings.
	 *
	 * @return Simple_Local_Avatars
	 */
	private function activate_simple_local_avatars( array $options = [] ): Simple_Local_Avatars {
		$this->simple_local_avatars = new Simple_Local_Avatars( $options );
		return $this->simple_local_avatars;
	}

	/**
	 * Add a reader photo attachment for a user outside the upload flow, as a
	 * failed replace could leave behind.
	 *
	 * @param int $user_id Author.
	 *
	 * @return int Attachment ID.
	 */
	private function create_leftover_photo( int $user_id ): int {
		$attachment_id = $this->create_library_attachment( 200 );
		wp_update_post(
			[
				'ID'          => $attachment_id,
				'post_author' => $user_id,
				'post_status' => 'private',
			]
		);
		update_post_meta( $attachment_id, My_Account_Avatar::ATTACHMENT_FLAG, 1 );
		return $attachment_id;
	}

	/**
	 * Removing, the privacy eraser and account deletion delete every reader photo
	 * the reader authored, not only the current one, and nobody else's.
	 */
	public function test_removal_deletes_every_reader_photo_of_the_reader() {
		$other = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$others_photo = $this->create_leftover_photo( $other );

		foreach ( [ 'remove', 'erase', 'delete' ] as $path ) {
			$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
			wp_set_current_user( $reader );
			My_Account_Avatar::set_avatar( $reader, $this->create_image( 300, 300 ), 'a.jpg' );
			$current  = My_Account_Avatar::get_attachment_id( $reader );
			$leftover = $this->create_leftover_photo( $reader );

			if ( 'remove' === $path ) {
				My_Account_Avatar::remove_avatar( $reader );
			} elseif ( 'erase' === $path ) {
				$this->assertTrue( My_Account_Avatar::erase_personal_data( get_userdata( $reader )->user_email )['items_removed'] );
			} else {
				wp_set_current_user( 0 );
				wp_delete_user( $reader, $other );
			}

			$this->assertNull( get_post( $current ), "$path: current photo" );
			$this->assertNull( get_post( $leftover ), "$path: leftover photo" );
		}
		$this->assertNotNull( get_post( $others_photo ) );
	}

	/**
	 * Query filters, such as a translation plugin narrowing results to one
	 * language, do not stop Remove from finding the reader's photos.
	 */
	public function test_removal_ignores_query_filters() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$leftover = $this->create_leftover_photo( $this->user_id );
		$narrow   = function ( $where ) {
			return $where . ' AND 1 = 0';
		};
		add_filter( 'posts_where', $narrow );
		$removed = My_Account_Avatar::remove_avatar( $this->user_id );
		remove_filter( 'posts_where', $narrow );

		$this->assertSame( 2, $removed );
		$this->assertNull( get_post( $leftover ) );
	}

	/**
	 * A `pre_get_posts` filter, such as a translation plugin's language query,
	 * runs even with `suppress_filters` and can hide the reader's photos from the
	 * sweep, but Remove, the privacy eraser and account deletion still delete the
	 * current photo.
	 */
	public function test_removal_deletes_current_photo_when_the_sweep_is_narrowed() {
		$narrow_to_nothing = function ( $query ) {
			$query->set( 'post__in', [ PHP_INT_MAX ] );
		};
		foreach ( [ 'remove', 'erase', 'delete' ] as $path ) {
			$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
			wp_set_current_user( $reader );
			My_Account_Avatar::set_avatar( $reader, $this->create_image( 300, 300 ), 'a.jpg' );
			$current = My_Account_Avatar::get_attachment_id( $reader );
			$files   = $this->stored_files( $reader );

			add_action( 'pre_get_posts', $narrow_to_nothing );
			if ( 'remove' === $path ) {
				$this->assertSame( 1, My_Account_Avatar::remove_avatar( $reader ) );
			} elseif ( 'erase' === $path ) {
				$this->assertTrue( My_Account_Avatar::erase_personal_data( get_userdata( $reader )->user_email )['items_removed'] );
			} else {
				wp_set_current_user( 0 );
				wp_delete_user( $reader, $this->user_id );
			}
			remove_action( 'pre_get_posts', $narrow_to_nothing );

			$this->assertNull( get_post( $current ), "$path: current photo" );
			foreach ( $files as $file ) {
				$this->assertFileDoesNotExist( $file, "$path: current photo file" );
			}
		}
	}

	/**
	 * A `pre_get_posts` filter that widens the sweep, dropping its author and
	 * reader photo constraints, does not make Remove delete anything other than
	 * the reader's own photos.
	 */
	public function test_removal_deletes_only_reader_photos_when_the_sweep_is_widened() {
		$other         = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$others_photo  = $this->create_leftover_photo( $other );
		$library_image = $this->create_library_attachment( 200 );
		wp_update_post(
			[
				'ID'          => $library_image,
				'post_author' => $this->user_id,
			]
		);
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$leftover = $this->create_leftover_photo( $this->user_id );

		$widen = function ( $query ) {
			$query->set( 'author', '' );
			$query->set( 'meta_key', '' );
		};
		add_action( 'pre_get_posts', $widen );
		$removed = My_Account_Avatar::remove_avatar( $this->user_id );
		remove_action( 'pre_get_posts', $widen );

		$this->assertSame( 2, $removed );
		$this->assertNull( get_post( $leftover ) );
		$this->assertNotNull( get_post( $library_image ), "The reader's other upload is kept" );
		$this->assertNotNull( get_post( $others_photo ), "Another reader's photo is kept" );
		wp_delete_attachment( $library_image, true );
	}

	/**
	 * An option pointing at an attachment that is not this reader's photo is never
	 * served or deleted.
	 */
	public function test_option_pointing_elsewhere_is_ignored() {
		$other_attachment = $this->create_library_attachment( 200 );
		update_user_option( $this->user_id, My_Account_Avatar::META_KEY, $other_attachment );

		$this->assertSame( 0, My_Account_Avatar::get_attachment_id( $this->user_id ) );
		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $this->user_id ) );
		My_Account_Avatar::remove_avatar( $this->user_id );
		$this->assertNotNull( get_post( $other_attachment ) );
		wp_delete_attachment( $other_attachment, true );
	}

	/**
	 * Deleting the account deletes the photo's attachment and files, even when the
	 * account's content is reassigned to someone else.
	 */
	public function test_deleting_user_deletes_avatar() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$files         = $this->stored_files( $this->user_id );

		$reassign = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( 0 );
		wp_delete_user( $this->user_id, $reassign );

		$this->assertNull( get_post( $attachment_id ) );
		foreach ( $files as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
	}

	/**
	 * Removing a user from a site deletes their photos on it, even though the
	 * removal keeps their other content.
	 */
	public function test_removing_user_from_site_deletes_their_photos() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$current  = My_Account_Avatar::get_attachment_id( $this->user_id );
		$leftover = $this->create_leftover_photo( $this->user_id );

		do_action( 'remove_user_from_blog', $this->user_id, get_current_blog_id(), 0 );

		$this->assertNull( get_post( $current ) );
		$this->assertNull( get_post( $leftover ) );
	}

	/**
	 * A user leaving a site that has never stored a reader photo, as every member
	 * does when the site is deleted, does not search it for photos.
	 */
	public function test_user_leaving_a_site_without_reader_photos_skips_the_search() {
		delete_option( My_Account_Avatar::HAS_AVATARS_OPTION );
		$photo_searches = 0;
		$count_searches = function ( $query ) use ( &$photo_searches ) {
			if ( 'attachment' === $query->get( 'post_type' ) ) {
				++$photo_searches;
			}
		};
		add_action( 'pre_get_posts', $count_searches );
		do_action( 'remove_user_from_blog', $this->user_id, get_current_blog_id(), 0 );
		remove_action( 'pre_get_posts', $count_searches );

		$this->assertSame( 0, $photo_searches );
	}

	/**
	 * On multisite, removing a reader from a site while attributing their content
	 * to someone else deletes their photos on that site rather than handing them
	 * over: from the site's Users screen, which goes through `wp_delete_user()`,
	 * and from Network Admin, which calls `remove_user_from_blog()` directly. Runs
	 * only with `WP_MULTISITE=1`.
	 */
	public function test_multisite_removal_with_content_reassigned_deletes_photos() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$site_users_photo = My_Account_Avatar::get_attachment_id( $this->user_id );
		wp_set_current_user( 0 );
		wp_delete_user( $this->user_id, $editor );
		$this->assertNull( get_post( $site_users_photo ), 'Removed from Users with content reassigned' );

		$reader     = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$other_site = self::factory()->blog->create();
		add_user_to_blog( $other_site, $reader, 'subscriber' );
		add_user_to_blog( $other_site, $editor, 'editor' );
		switch_to_blog( $other_site );
		update_option( My_Account_Avatar::HAS_AVATARS_OPTION, 1 );
		$network_admin_photo = $this->create_leftover_photo( $reader );
		update_user_option( $reader, My_Account_Avatar::META_KEY, $network_admin_photo );
		restore_current_blog();

		remove_user_from_blog( $reader, $other_site, $editor );

		switch_to_blog( $other_site );
		$this->assertNull( get_post( $network_admin_photo ), 'Removed in Network Admin with content reassigned' );
		restore_current_blog();
	}

	/**
	 * Deleting a reader photo from the media library stops the reader's avatar
	 * pointing at it.
	 */
	public function test_deleting_attachment_clears_the_reader_option() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		wp_delete_attachment( My_Account_Avatar::get_attachment_id( $this->user_id ), true );

		$this->assertEmpty( get_user_option( My_Account_Avatar::META_KEY, $this->user_id ) );
		$this->assertFalse( My_Account_Avatar::has_avatar( $this->user_id ) );
	}

	/**
	 * The avatar filter serves the reader avatar size for small sizes and the full
	 * photo otherwise, and leaves users without one on the default.
	 */
	public function test_avatar_data_filter() {
		$other = self::factory()->user->create();
		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $this->user_id ) );

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 600, 600 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$small         = wp_get_attachment_image_url( $attachment_id, My_Account_Avatar::IMAGE_SIZE );
		$full          = wp_get_attachment_url( $attachment_id );
		$this->assertNotSame( $small, $full );

		$this->assertSame( $small, get_avatar_url( $this->user_id, [ 'size' => 64 ] ) );
		$this->assertSame( $full, get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
		$this->assertSame( $small, get_avatar_url( get_userdata( $this->user_id ), [ 'size' => 32 ] ) );
		$this->assertSame( $small, get_avatar_url( get_userdata( $this->user_id )->user_email, [ 'size' => 32 ] ) );

		$comment_id = self::factory()->comment->create( [ 'user_id' => $this->user_id ] );
		$this->assertSame( $small, get_avatar_url( get_comment( $comment_id ), [ 'size' => 32 ] ) );

		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $this->user_id, [ 'force_default' => true ] ) );
		$this->assertStringContainsString( 'gravatar.com', get_avatar_url( $other ) );
		$this->assertStringContainsString( $small, get_avatar( $this->user_id, 32 ) );
	}

	/**
	 * Reader photos are never written to Simple Local Avatars, and are served by
	 * our own filter while that plugin is active.
	 */
	public function test_reader_photos_stay_out_of_simple_local_avatars() {
		$this->activate_simple_local_avatars();
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );

		$this->assertEmpty( get_user_meta( $this->user_id, 'simple_local_avatar', true ) );
		$this->assertSame( wp_get_attachment_url( $attachment_id ), get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
	}

	/**
	 * A staff member's Simple Local Avatars avatar wins over a reader photo, and
	 * removing the reader photo leaves it alone.
	 */
	public function test_simple_local_avatar_wins_and_is_left_alone() {
		$this->activate_simple_local_avatars();
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		update_user_meta( $this->user_id, 'simple_local_avatar', [ 'full' => 'https://example.test/wp-content/uploads/staff.jpg' ] );

		$this->assertSame( 'https://example.test/wp-content/uploads/staff.jpg', get_avatar_url( $this->user_id ) );
		My_Account_Avatar::remove_avatar( $this->user_id );
		$this->assertSame( 'https://example.test/wp-content/uploads/staff.jpg', get_user_meta( $this->user_id, 'simple_local_avatar', true )['full'] );
	}

	/**
	 * With Simple Local Avatars set to local avatars only, its default avatar
	 * does not hide a reader photo, while a staff member's own Simple Local
	 * Avatars avatar wins over a reader photo of theirs, and a URL set by another
	 * filter still wins.
	 */
	public function test_reader_photo_shows_with_simple_local_avatars_local_only() {
		$simple_local_avatars = $this->activate_simple_local_avatars( [ 'only' => 1 ] );
		$staff                = self::factory()->user->create( [ 'role' => 'editor' ] );
		$no_photo             = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $staff, 'simple_local_avatar', [ 'full' => 'https://example.test/wp-content/uploads/staff.jpg' ] );
		$this->assertTrue( My_Account_Avatar::set_avatar( $staff, $this->create_image( 300, 300 ), 'staff.jpg' ) );
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );

		$this->assertSame( wp_get_attachment_url( $attachment_id ), get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
		$this->assertSame( wp_get_attachment_image_url( $attachment_id, My_Account_Avatar::IMAGE_SIZE ), get_avatar_url( $this->user_id, [ 'size' => 64 ] ) );
		$this->assertSame( 'https://example.test/wp-content/uploads/staff.jpg', get_avatar_url( $staff ) );
		$this->assertSame( $simple_local_avatars->get_default_avatar_url( 96 ), get_avatar_url( $no_photo ) );

		$other_filter = function ( $args ) {
			$args['url'] = 'https://cdn.example.test/avatar.png';
			return $args;
		};
		add_filter( 'pre_get_avatar_data', $other_filter, 15 );
		$this->assertSame( 'https://cdn.example.test/avatar.png', get_avatar_url( $this->user_id ) );
		remove_filter( 'pre_get_avatar_data', $other_filter, 15 );
	}

	/**
	 * With Simple Local Avatars set to local avatars only, a user whose own
	 * Simple Local Avatars avatar it will not serve, such as one rated above the
	 * site's avatar rating, gets their reader photo rather than its default.
	 */
	public function test_reader_photo_shows_when_simple_local_avatars_skips_its_own_avatar() {
		$this->activate_simple_local_avatars( [ 'only' => 1 ] );
		update_option( 'avatar_rating', 'G' );
		update_user_meta( $this->user_id, 'simple_local_avatar', [ 'full' => 'https://example.test/wp-content/uploads/rated.jpg' ] );
		update_user_meta( $this->user_id, 'simple_local_avatar_rating', 'X' );
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );

		$this->assertSame( wp_get_attachment_url( My_Account_Avatar::get_attachment_id( $this->user_id ) ), get_avatar_url( $this->user_id, [ 'size' => 256 ] ) );
	}

	/**
	 * With Simple Local Avatars active, a guest author lookup whose ID matches a
	 * reader's user ID never returns the reader's photo.
	 */
	public function test_guest_author_lookup_never_returns_reader_photo() {
		$this->activate_simple_local_avatars();
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$photo = pathinfo( get_attached_file( My_Account_Avatar::get_attachment_id( $this->user_id ) ), PATHINFO_FILENAME );

		foreach ( [ 32, 256 ] as $size ) {
			$url = get_avatar_url(
				$this->user_id,
				[
					'size'      => $size,
					'user_type' => 'guest-user',
				]
			);
			$this->assertStringNotContainsString( $photo, $url );
		}
	}

	/**
	 * The photo's attachment ID is stored per site, like the attachment.
	 */
	public function test_attachment_id_is_stored_per_site() {
		global $wpdb;
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$this->assertSame(
			My_Account_Avatar::get_attachment_id( $this->user_id ),
			(int) get_user_meta( $this->user_id, $wpdb->get_blog_prefix() . My_Account_Avatar::META_KEY, true )
		);
		$this->assertEmpty( get_user_meta( $this->user_id, My_Account_Avatar::META_KEY, true ) );
	}

	/**
	 * Reader photos stay out of the media modal, the Media Library list and the
	 * REST media listing, and the Reader photos filter lists only them.
	 */
	public function test_reader_photos_are_hidden_from_media_listings() {
		$library_id = $this->create_library_attachment( 200 );
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$photo_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$base     = [
			'post_type'   => 'attachment',
			'post_status' => [ 'inherit', 'private' ],
			'fields'      => 'ids',
			'numberposts' => 100,
		];

		$modal = get_posts( My_Account_Avatar::filter_media_modal_query( $base ) );
		$this->assertContains( $library_id, $modal );
		$this->assertNotContains( $photo_id, $modal );
		$moderation = get_posts( My_Account_Avatar::filter_media_modal_query( $base + [ 'post_mime_type' => My_Account_Avatar::LIBRARY_FILTER ] ) );
		$this->assertSame( [ $photo_id ], $moderation );

		$rest = get_posts( My_Account_Avatar::filter_rest_media_query( $base ) );
		$this->assertContains( $library_id, $rest );
		$this->assertNotContains( $photo_id, $rest );

		set_current_screen( 'upload' );
		$GLOBALS['pagenow'] = 'upload.php';
		$list               = new WP_Query();
		$GLOBALS['wp_the_query'] = $list;
		$list->query( $base );
		$this->assertContains( $library_id, $list->posts );
		$this->assertNotContains( $photo_id, $list->posts );

		$_GET[ My_Account_Avatar::LIST_FILTER_PARAM ] = '1';
		$list->query( $base );
		$this->assertSame( [ $photo_id ], $list->posts );
		set_current_screen( 'front' );

		wp_delete_attachment( $library_id, true );
	}

	/**
	 * Until the site stores its first reader photo, the media listing hooks are
	 * not registered; the first upload sets the flag and registers them.
	 */
	public function test_reader_avatar_hooks_wait_for_the_first_photo() {
		$this->assertFalse( My_Account_Avatar::has_reader_avatars() );
		$this->assertFalse( has_filter( 'rest_attachment_query', [ My_Account_Avatar::class, 'filter_rest_media_query' ] ) );
		$this->assertFalse( has_filter( 'ajax_query_attachments_args', [ My_Account_Avatar::class, 'filter_media_modal_query' ] ) );

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );

		$this->assertTrue( My_Account_Avatar::has_reader_avatars() );
		$this->assertArrayHasKey( My_Account_Avatar::HAS_AVATARS_OPTION, wp_load_alloptions() );
		$this->assertNotFalse( has_filter( 'rest_attachment_query', [ My_Account_Avatar::class, 'filter_rest_media_query' ] ) );
		$this->assertNotFalse( has_filter( 'ajax_query_attachments_args', [ My_Account_Avatar::class, 'filter_media_modal_query' ] ) );
	}

	/**
	 * If the flag option is lost while a reader has a photo, as a reset of
	 * Newspack options does, showing that reader's settings restores it.
	 */
	public function test_render_settings_restores_lost_flag() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		delete_option( My_Account_Avatar::HAS_AVATARS_OPTION );
		$this->assertFalse( My_Account_Avatar::has_reader_avatars() );

		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		ob_end_clean();

		$this->assertTrue( My_Account_Avatar::has_reader_avatars() );
		$this->assertArrayHasKey( My_Account_Avatar::HAS_AVATARS_OPTION, wp_load_alloptions() );
	}

	/**
	 * The listing clause is combined with an existing meta query, never appended
	 * to it, so an OR relation in the caller's query cannot let reader photos in.
	 */
	public function test_listing_clause_wraps_an_existing_meta_query() {
		$existing = [
			'relation' => 'OR',
			[
				'key'   => 'a',
				'value' => '1',
			],
			[
				'key'   => 'b',
				'value' => '1',
			],
		];
		$query    = My_Account_Avatar::filter_media_modal_query( [ 'meta_query' => $existing ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$this->assertSame( 'AND', $query['meta_query']['relation'] );
		$this->assertSame( $existing, $query['meta_query'][0] );
		$this->assertSame( My_Account_Avatar::ATTACHMENT_FLAG, $query['meta_query'][1]['key'] );
		$this->assertSame( 'NOT EXISTS', $query['meta_query'][1]['compare'] );
	}

	/**
	 * The REST media endpoint does not list reader photos.
	 */
	public function test_rest_media_listing_skips_reader_photos() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$photo_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new WP_REST_Request( 'GET', '/wp/v2/media' );
		$request->set_param( 'status', [ 'inherit', 'private' ] );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotContains( $photo_id, wp_list_pluck( $response->get_data(), 'id' ) );
	}

	/**
	 * A reader photo is never public by ID: not through the REST API, oEmbed or
	 * its attachment page, while its file and the avatar still load.
	 */
	public function test_reader_photo_is_private_by_id() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$this->assertSame( '1', get_post_meta( $attachment_id, My_Account_Avatar::ATTACHMENT_FLAG, true ) );

		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $attachment_id ) );
		$this->assertContains( $response->get_status(), [ 401, 403, 404 ] );
		$this->assertFalse( get_oembed_response_data( $attachment_id, 600 ) );
		$this->assertFalse( is_post_publicly_viewable( $attachment_id ) );

		$this->assertNotEmpty( wp_get_attachment_url( $attachment_id ) );
		$this->assertStringContainsString( pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME ), get_avatar_url( $this->user_id ) );
	}

	/**
	 * The personal data exporter includes the photo URL and the eraser deletes it.
	 */
	public function test_privacy_export_and_erase() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$attachment_id = My_Account_Avatar::get_attachment_id( $this->user_id );
		$email         = get_userdata( $this->user_id )->user_email;

		$this->assertArrayHasKey( 'newspack-reader-avatar', apply_filters( 'wp_privacy_personal_data_exporters', [] ) );
		$this->assertArrayHasKey( 'newspack-reader-avatar', apply_filters( 'wp_privacy_personal_data_erasers', [] ) );

		$export = My_Account_Avatar::export_personal_data( $email );
		$this->assertSame( wp_get_attachment_url( $attachment_id ), $export['data'][0]['data'][0]['value'] );

		$erase = My_Account_Avatar::erase_personal_data( $email );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertNull( get_post( $attachment_id ) );
		$this->assertSame( [], My_Account_Avatar::export_personal_data( $email )['data'] );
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
	 * A photo form sent with fetch gets back the notice, whether the reader has a
	 * photo, and their avatar URLs at each size the page shows, so the page can
	 * update without reloading.
	 */
	public function test_json_response_reports_photo_and_avatar_urls() {
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$small_url = wp_get_attachment_image_url( My_Account_Avatar::get_attachment_id( $this->user_id ), My_Account_Avatar::IMAGE_SIZE );

		$response = My_Account_Avatar::get_json_response(
			[
				'type'    => 'success',
				'message' => 'Profile photo updated.',
			],
			$this->user_id
		);
		$this->assertTrue( $response['success'] );
		$this->assertSame( 'Profile photo updated.', $response['message'] );
		$this->assertTrue( $response['has_avatar'] );
		$this->assertSame( [ 32, 64, 72, 144 ], array_keys( $response['avatar_urls'] ) );
		$this->assertSame( $small_url, $response['avatar_urls'][32] );
		$this->assertSame( $small_url, $response['avatar_urls'][72] );
		$this->assertSame( wp_get_attachment_url( My_Account_Avatar::get_attachment_id( $this->user_id ) ), $response['avatar_urls'][144] );

		My_Account_Avatar::remove_avatar( $this->user_id );
		$response = My_Account_Avatar::get_json_response(
			[
				'type'    => 'error',
				'message' => 'Profile photos are turned off on this site.',
			],
			$this->user_id
		);
		$this->assertFalse( $response['success'] );
		$this->assertFalse( $response['has_avatar'] );
		$this->assertSame( get_avatar_url( $this->user_id, [ 'size' => 64 ] ), $response['avatar_urls'][64] );
		$this->assertNotSame( $small_url, $response['avatar_urls'][64] );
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
		$this->assertMatchesRegularExpression( '/>Up to [^<]+\.</', $html );
		$this->assertStringNotContainsString( 'comment', $html );
		$this->assertStringNotContainsString( 'PNG', $html );
		$this->assertStringContainsString( 'for="' . My_Account_Avatar::FILE_FIELD . '"', $html );
		$this->assertStringContainsString( 'id="' . My_Account_Avatar::FILE_FIELD . '"', $html );
		$this->assertStringContainsString( 'aria-describedby="' . My_Account_Avatar::FILE_FIELD . '_hint"', $html );
		$this->assertStringContainsString( 'id="' . My_Account_Avatar::FILE_FIELD . '_hint"', $html );
		$this->assertMatchesRegularExpression( '/<img[^>]*newspack-my-account__avatar-preview[^>]*width=.72./', $html );
		$this->assertStringContainsString( 'data-label-upload="Upload photo"', $html );
		$this->assertStringContainsString( 'data-label-change="Change photo"', $html );
		$this->assertStringContainsString( 'data-error-too-large="' . esc_attr( My_Account_Avatar::get_error_message( 'too_large' ) ) . '"', $html );
		$this->assertMatchesRegularExpression( '/data-error-upload="[^"]+"/', $html );
		$this->assertMatchesRegularExpression( '/data-error-remove="[^"]+"/', $html );
		preg_match( '/<button[^>]*value="remove"[^>]*>/', $html, $remove_button );
		$this->assertNotEmpty( $remove_button, 'Remove is printed, hidden, so it can be shown after an upload.' );
		$this->assertMatchesRegularExpression( '/\shidden(\s|>)/', $remove_button[0] );
		$this->assertStringContainsString( ' hidden"', $remove_button[0] );

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		ob_start();
		My_Account_Avatar::render_settings( $user );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Change photo', $html );
		$this->assertStringContainsString( 'Remove photo', $html );
		$this->assertMatchesRegularExpression( '/<button[^>]*value="upload"[^>]*>/', $html );
		preg_match( '/<button[^>]*value="upload"[^>]*>/', $html, $upload_button );
		$this->assertStringNotContainsString( 'newspack-ui--block-on-interaction', $upload_button[0] );
		$this->assertStringContainsString( 'newspack-ui__button--outline', $upload_button[0] );
		preg_match( '/<button[^>]*value="remove"[^>]*>/', $html, $remove_button );
		$this->assertStringNotContainsString( 'destructive', $remove_button[0], 'Removing can be undone by uploading again.' );
		$this->assertStringNotContainsString( 'hidden', $remove_button[0] );
		$this->assertStringNotContainsString( 'newspack-ui--block-on-interaction', $remove_button[0] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		ob_start();
		My_Account_Avatar::render_settings( $user );
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Gravatar is asked, with a HEAD request and a short timeout, for the image
	 * `get_avatar()` would show, with a 404 in place of the default image. Only
	 * the email hash leaves the site.
	 */
	public function test_has_gravatar_asks_gravatar_for_the_avatar_shown() {
		$this->mock_gravatar( 200 );
		$this->assertTrue( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 1, $this->gravatar_requests );

		$request = $this->gravatar_requests[0];
		$this->assertSame( 'HEAD', $request['method'] );
		$this->assertLessThanOrEqual( 2, $request['timeout'] );
		$this->assertSame( 'secure.gravatar.com', wp_parse_url( $request['url'], PHP_URL_HOST ) );
		$this->assertSame( '/avatar/' . $this->get_email_hash( $this->user_id ), wp_parse_url( $request['url'], PHP_URL_PATH ) );
		parse_str( (string) wp_parse_url( $request['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( '404', $query['d'] );
		$this->assertSame( strtolower( get_option( 'avatar_rating' ) ), $query['r'] );
		$this->assertStringNotContainsString( '@', $request['url'] );
		$this->assertStringNotContainsString( rawurlencode( get_userdata( $this->user_id )->user_email ), $request['url'] );
	}

	/**
	 * A reader without a Gravatar gets false.
	 */
	public function test_has_gravatar_without_one() {
		$this->mock_gravatar( 404 );
		$this->assertFalse( My_Account_Avatar::has_gravatar( $this->user_id ) );
	}

	/**
	 * A failed or unexpected answer is unknown, and asked again soon.
	 */
	public function test_has_gravatar_failure_is_unknown() {
		$this->mock_gravatar( new WP_Error( 'http_request_failed', 'Operation timed out after 1000 milliseconds' ) );
		$this->assertNull( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$cached = get_user_option( My_Account_Avatar::GRAVATAR_META_KEY, $this->user_id );
		$this->assertSame( 'unknown', $cached['status'] );
		$this->assertGreaterThan( time(), $cached['expires'] );
		$this->assertLessThanOrEqual( time() + My_Account_Avatar::GRAVATAR_CACHE_TTL['unknown'], $cached['expires'] );

		$this->assertNull( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 1, $this->gravatar_requests );

		$cached['expires'] = time() - 1;
		update_user_option( $this->user_id, My_Account_Avatar::GRAVATAR_META_KEY, $cached );
		$this->assertNull( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 2, $this->gravatar_requests );

		delete_user_option( $this->user_id, My_Account_Avatar::GRAVATAR_META_KEY );
		$this->mock_gravatar( 503 );
		$this->assertNull( My_Account_Avatar::has_gravatar( $this->user_id ) );
	}

	/**
	 * Corrupt kept data is a miss, not an error.
	 */
	public function test_has_gravatar_ignores_corrupt_cache() {
		$this->mock_gravatar( 200 );
		update_user_option(
			$this->user_id,
			My_Account_Avatar::GRAVATAR_META_KEY,
			[
				'key'     => md5( 'x' ),
				'status'  => [ 'found' ],
				'expires' => time() + DAY_IN_SECONDS,
			]
		);
		$this->assertTrue( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 1, $this->gravatar_requests );
	}

	/**
	 * The kept answer belongs to the site, as the uploaded photo does.
	 */
	public function test_has_gravatar_cache_is_stored_per_site() {
		global $wpdb;
		$this->mock_gravatar( 200 );
		My_Account_Avatar::has_gravatar( $this->user_id );
		$this->assertNotEmpty( get_user_meta( $this->user_id, $wpdb->get_blog_prefix() . My_Account_Avatar::GRAVATAR_META_KEY, true ) );
		$this->assertSame( '', get_user_meta( $this->user_id, My_Account_Avatar::GRAVATAR_META_KEY, true ) );
	}

	/**
	 * The answer is kept per user, a day when they have a Gravatar and less when
	 * they don't, and asked again once it expires.
	 */
	public function test_has_gravatar_is_cached() {
		$this->mock_gravatar( 200 );
		$this->assertTrue( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertTrue( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 1, $this->gravatar_requests );

		$cached = get_user_option( My_Account_Avatar::GRAVATAR_META_KEY, $this->user_id );
		$this->assertSame( 'found', $cached['status'] );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - MINUTE_IN_SECONDS, $cached['expires'] );
		$this->assertStringNotContainsString( $this->get_email_hash( $this->user_id ), wp_json_encode( $cached ) );

		$cached['expires'] = time() - 1;
		update_user_option( $this->user_id, My_Account_Avatar::GRAVATAR_META_KEY, $cached );
		$this->assertTrue( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 2, $this->gravatar_requests );
	}

	/**
	 * A new email address is asked about afresh.
	 */
	public function test_has_gravatar_asks_again_after_email_change() {
		$this->mock_gravatar( 200 );
		$this->assertTrue( My_Account_Avatar::has_gravatar( $this->user_id ) );

		wp_update_user(
			[
				'ID'         => $this->user_id,
				'user_email' => 'changed-' . $this->user_id . '@example.org',
			]
		);
		$this->mock_gravatar( 404 );
		$this->assertFalse( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 2, $this->gravatar_requests );
		$this->assertSame( '/avatar/' . $this->get_email_hash( $this->user_id ), wp_parse_url( $this->gravatar_requests[1]['url'], PHP_URL_PATH ) );
	}

	/**
	 * Cases where Gravatar is never asked.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function gravatar_skip_cases() {
		return [
			'filter off'       => [ 'filter_off' ],
			'uploaded photo'   => [ 'uploaded_photo' ],
			'show_avatars off' => [ 'show_avatars_off' ],
			'setting off'      => [ 'setting_off' ],
			'non-Gravatar URL' => [ 'non_gravatar_url' ],
			'forced default'   => [ 'force_default' ],
		];
	}

	/**
	 * Gravatar is never asked when its answer could not be seen.
	 *
	 * @dataProvider gravatar_skip_cases
	 *
	 * @param string $case Case to set up.
	 */
	public function test_has_gravatar_skips_the_request( $case ) {
		$this->mock_gravatar( 200 );

		switch ( $case ) {
			case 'filter_off':
				add_filter( 'newspack_my_account_gravatar_check', '__return_false' );
				break;
			case 'uploaded_photo':
				My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
				break;
			case 'show_avatars_off':
				update_option( 'show_avatars', 0 );
				break;
			case 'setting_off':
				\Newspack\Reader_Activation::update_setting( My_Account_Avatar::SETTING, false );
				break;
			case 'non_gravatar_url':
				add_filter(
					'get_avatar_url',
					function () {
						return 'https://example.org/avatars/local.png';
					}
				);
				break;
			case 'force_default':
				add_filter(
					'pre_get_avatar_data',
					function ( $args ) {
						$args['force_default'] = true;
						return $args;
					}
				);
				break;
		}

		$this->assertNull( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertSame( [], $this->gravatar_requests );

		remove_all_filters( 'newspack_my_account_gravatar_check' );
		remove_all_filters( 'get_avatar_url' );
		remove_all_filters( 'pre_get_avatar_data' );
		update_option( 'show_avatars', 1 );
		\Newspack\Reader_Activation::update_setting( My_Account_Avatar::SETTING, true );
	}

	/**
	 * Gravatar is asked once nothing stops it.
	 */
	public function test_has_gravatar_requests_once_not_skipped() {
		$this->mock_gravatar( 200 );
		$this->assertTrue( My_Account_Avatar::has_gravatar( $this->user_id ) );
		$this->assertCount( 1, $this->gravatar_requests );
	}

	/**
	 * With a Gravatar and no uploaded photo, the row tells screen readers where
	 * the photo comes from and links to Gravatar in a new tab, next to Upload photo. Without
	 * one, or with an uploaded photo, both are printed hidden.
	 */
	public function test_render_settings_gravatar_states() {
		$user = get_userdata( $this->user_id );
		$this->mock_gravatar( 200 );

		ob_start();
		My_Account_Avatar::render_settings( $user );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Your photo comes from Gravatar. Uploading one here changes it on this site only.', $html );
		$this->assertStringContainsString( 'Upload photo', $html );
		preg_match( '/<span[^>]*id="' . My_Account_Avatar::FILE_FIELD . '_gravatar"[^>]*>/', $html, $note );
		$this->assertNotEmpty( $note );
		$this->assertStringContainsString( 'screen-reader-text', $note[0] );
		$this->assertStringNotContainsString( 'helper-text', $note[0] );
		$this->assertStringNotContainsString( 'hidden', $note[0] );
		preg_match( '/<a[^>]*newspack-my-account__avatar-gravatar-link[^>]*>.*?<\/a>/s', $html, $link );
		$this->assertNotEmpty( $link );
		$this->assertStringContainsString( 'href="' . My_Account_Avatar::GRAVATAR_MANAGE_URL . '"', $link[0] );
		$this->assertStringContainsString( 'newspack-ui__svg-icon--arrow-up-right', $link[0] );
		$this->assertMatchesRegularExpression( '/<span class="newspack-my-account__avatar-gravatar-link-end">Gravatar<svg/', $link[0] );
		$this->assertStringNotContainsString( 'newspack-ui__svg-icon--arrow-up-left', $link[0] );
		$this->assertStringContainsString( 'target="_blank"', $link[0] );
		$this->assertStringContainsString( 'rel="noopener"', $link[0] );
		$this->assertStringContainsString( 'newspack-ui__link', $link[0] );
		$this->assertSame( 'Change on Gravatar (opens in a new tab)', trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $link[0] ) ) ) );
		$this->assertStringNotContainsString( ' hidden', $link[0] );
		$this->assertStringContainsString( 'aria-describedby="' . My_Account_Avatar::FILE_FIELD . '_gravatar ' . My_Account_Avatar::FILE_FIELD . '_hint"', $html );

		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		ob_start();
		My_Account_Avatar::render_settings( $user );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Change photo', $html );
		preg_match( '/<span[^>]*id="' . My_Account_Avatar::FILE_FIELD . '_gravatar"[^>]*>/', $html, $note );
		$this->assertMatchesRegularExpression( '/\shidden(\s|>)/', $note[0] );
		preg_match( '/<a[^>]*newspack-my-account__avatar-gravatar-link[^>]*>/', $html, $link );
		$this->assertMatchesRegularExpression( '/\shidden(\s|>)/', $link[0] );
		$this->assertStringContainsString( 'aria-describedby="' . My_Account_Avatar::FILE_FIELD . '_hint"', $html );

		My_Account_Avatar::remove_avatar( $this->user_id );
		delete_user_option( $this->user_id, My_Account_Avatar::GRAVATAR_META_KEY );
		$this->mock_gravatar( 404 );
		ob_start();
		My_Account_Avatar::render_settings( $user );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Upload photo', $html );
		preg_match( '/<a[^>]*newspack-my-account__avatar-gravatar-link[^>]*>/', $html, $link );
		$this->assertMatchesRegularExpression( '/\shidden(\s|>)/', $link[0] );
	}

	/**
	 * The link's arrow points the other way in a right-to-left language.
	 */
	public function test_render_settings_gravatar_link_arrow_in_rtl() {
		$this->mock_gravatar( 200 );
		$GLOBALS['wp_locale']->text_direction = 'rtl';
		ob_start();
		My_Account_Avatar::render_settings( get_userdata( $this->user_id ) );
		$html = ob_get_clean();
		$GLOBALS['wp_locale']->text_direction = 'ltr';
		preg_match( '/<a[^>]*newspack-my-account__avatar-gravatar-link[^>]*>.*?<\/a>/s', $html, $link );
		$this->assertStringContainsString( 'newspack-ui__svg-icon--arrow-up-left', $link[0] );
	}

	/**
	 * After the reader removes their photo, the reply says the avatar shown is
	 * their Gravatar, so the row can show the Gravatar state without a reload.
	 */
	public function test_json_response_reports_gravatar_after_removal() {
		$this->mock_gravatar( 200 );
		My_Account_Avatar::set_avatar( $this->user_id, $this->create_image( 300, 300 ), 'a.jpg' );
		$result = [
			'type'    => 'success',
			'message' => 'Profile photo updated.',
		];
		$this->assertFalse( My_Account_Avatar::get_json_response( $result, $this->user_id )['has_gravatar'] );
		$this->assertSame( [], $this->gravatar_requests );

		My_Account_Avatar::remove_avatar( $this->user_id );
		$response = My_Account_Avatar::get_json_response( $result, $this->user_id );
		$this->assertFalse( $response['has_avatar'] );
		$this->assertTrue( $response['has_gravatar'] );
	}

	/**
	 * An error reply never asks Gravatar.
	 */
	public function test_json_response_error_skips_gravatar() {
		$this->mock_gravatar( 200 );
		$result = [
			'type'    => 'error',
			'message' => 'Nope.',
		];
		$this->assertFalse( My_Account_Avatar::get_json_response( $result, $this->user_id )['has_gravatar'] );
		$this->assertSame( [], $this->gravatar_requests );
	}

	/**
	 * Erasing the reader's data drops the kept Gravatar answer too.
	 */
	public function test_erase_personal_data_drops_gravatar_answer() {
		$this->mock_gravatar( 200 );
		My_Account_Avatar::has_gravatar( $this->user_id );
		$this->assertNotEmpty( get_user_option( My_Account_Avatar::GRAVATAR_META_KEY, $this->user_id ) );
		$result = My_Account_Avatar::erase_personal_data( get_userdata( $this->user_id )->user_email );
		$this->assertFalse( get_user_option( My_Account_Avatar::GRAVATAR_META_KEY, $this->user_id ) );
		$this->assertTrue( $result['items_removed'] );
	}
}
