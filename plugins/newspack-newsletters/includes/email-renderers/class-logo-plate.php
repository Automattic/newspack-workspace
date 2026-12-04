<?php
/**
 * Opaque backing plate for a transparent masthead logo.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers;

defined( 'ABSPATH' ) || exit;

/**
 * Composites a transparent site logo onto an opaque plate in the masthead's own
 * background color, and points the rendered `<img>` at that derivative.
 *
 * Gmail (Android and iOS), Outlook 2024 for Windows and Outlook.com all force a dark
 * palette by repainting element backgrounds to near-black while leaving image pixels
 * untouched. They honor neither `color-scheme` nor a `bgcolor` attribute, so nothing
 * declared in the markup keeps the band behind the logo light: a logo whose ink is
 * dark and whose background is transparent loses its wordmark against the repainted
 * band. The only surface those clients leave alone is the image itself, so the
 * background the logo needs has to be inside the file.
 *
 * Where it runs: `Renderer_Controller::finalize_html()`, reached from the `post-html`
 * REST route that the editor refreshes after every save. The HTML it produces is stored
 * in `newspack_email_html`, which the ESP providers push as the campaign body, so this
 * pass writes during an editor request and its output is what a reader eventually
 * receives.
 *
 * Deliberately narrow:
 *
 * - Only a PNG that uses its alpha channel is plated. A JPEG, or a PNG whose
 *   alpha is unused, already carries its own background.
 * - Only a logo whose opaque pixels are dark is plated. A light or white wordmark is
 *   the inverse case: it survives the dark repaint, and plating it in the band color
 *   would make it vanish in light mode, so it is left alone.
 * - Any failure (no GD, unreadable file, unparseable band color, unwritable uploads
 *   directory) returns the markup untouched, leaving today's rendering in place.
 */
class Logo_Plate {

	/**
	 * Horizontal padding around the logo, in rendered pixels.
	 */
	const HORIZONTAL_PADDING = 32;

	/**
	 * Vertical padding around the logo, in rendered pixels.
	 */
	const VERTICAL_PADDING = 24;

	/**
	 * Mean luminance (0-255) at or above which a logo's ink is treated as light enough
	 * to survive a client's dark repaint, so it is left unplated.
	 */
	const INK_LUMINANCE_MAX = 110.0;

	/**
	 * Fraction of sampled pixels that must be transparent before a PNG counts as
	 * using its alpha channel. Guards against an opaque PNG that merely carries an
	 * unused alpha channel, and against a stray transparent pixel.
	 */
	const ALPHA_MIN_FRACTION = 0.02;

	/**
	 * Longest edge of the sampling grid used to analyze a logo's ink.
	 */
	const SAMPLE_EDGE = 120;

	/**
	 * Raster the plate at this multiple of its rendered size, for high-density screens.
	 */
	const RASTER_SCALE = 2;

	/**
	 * Uploads subdirectory holding generated plates.
	 */
	const SUBDIR = 'newspack-email-logos';

	/**
	 * Attachment meta key caching a logo's ink analysis.
	 */
	const INK_META_KEY = '_newspack_email_logo_ink';

	/**
	 * Register the housekeeping hooks.
	 *
	 * Wired from `Editor_Bootstrap::init()` with the rest of the package, so a site
	 * without the email editor registers nothing; such a site draws no plates either.
	 *
	 * @return void
	 */
	public static function init() {
		\add_action( 'delete_attachment', [ __CLASS__, 'discard_plates' ] );
	}

	/**
	 * Delete every plate drawn from an attachment that is being deleted.
	 *
	 * A plate is a derivative of one attachment, so once that attachment is gone no
	 * later render can redraw it and no masthead can legitimately point at it. Plates
	 * for a logo that was merely replaced are left where they are: a newsletter sent
	 * earlier holds the plate's URL in the HTML its ESP already has, and an archived
	 * copy opened a year from now would lose its masthead.
	 *
	 * @param int $attachment_id Attachment being deleted.
	 * @return void
	 */
	public static function discard_plates( $attachment_id ) {
		$uploads = \wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) ) {
			return;
		}
		// The name begins with the attachment ID and a hyphen, so this matches that
		// attachment's plates at every size and band color, and no others.
		$plates = glob( $uploads['basedir'] . '/' . self::SUBDIR . '/' . (int) $attachment_id . '-*.png' );
		foreach ( (array) $plates as $path ) {
			\wp_delete_file( $path );
		}
	}

	/**
	 * Point the masthead logo at an opaque plate when its ink would be lost to a dark
	 * repaint.
	 *
	 * @param string   $html Rendered email HTML.
	 * @param \WP_Post $post Newsletter post.
	 * @return string HTML with the logo `src` swapped, or the input unchanged.
	 */
	public static function apply( string $html, \WP_Post $post ): string {
		if ( false === strpos( $html, 'custom-logo' ) ) {
			return $html;
		}
		if ( ! function_exists( 'imagecreatefrompng' ) ) {
			return $html;
		}
		$attachment_id = (int) \get_theme_mod( 'custom_logo' );
		if ( ! $attachment_id ) {
			return $html;
		}

		// This runs when the editor refreshes the HTML, and that HTML is what the ESP
		// later sends, so a failure here would reach a reader list. The masthead is
		// cosmetic, so nothing here is allowed to take a newsletter down: an unreadable
		// file, an image library that throws, or an unwritable uploads directory leaves
		// today's logo in place.
		try {
			/**
			 * Whether to back this newsletter's masthead logo with an opaque plate.
			 *
			 * The luminance test deciding which logos are plated is a heuristic, and it
			 * will judge some real wordmarks wrongly: a mid-tone brand color, a two-tone
			 * mark, a dark icon beside light text. Returning false turns the pass off for
			 * a site without waiting on a release.
			 *
			 * @param bool     $enabled       Whether to plate the logo. Default true.
			 * @param \WP_Post $post          Newsletter being rendered.
			 * @param int      $attachment_id Site logo attachment ID.
			 */
			$enabled = (bool) \apply_filters( 'newspack_newsletters_logo_plate_enabled', true, $post, $attachment_id );
			if ( ! $enabled ) {
				return $html;
			}

			if ( ! self::needs_plate( $attachment_id ) ) {
				return $html;
			}

			$geometry = self::read_logo_geometry( $html, $attachment_id );
			if ( ! $geometry ) {
				return $html;
			}
			$band = self::band( $html, self::email_background( $post ) );
			if ( $band['image'] || ! $band['color'] ) {
				return $html;
			}

			$plate = self::plate( $attachment_id, $band['color'], $geometry['width'], $geometry['height'], $band['width'] );
			if ( ! $plate ) {
				return $html;
			}
			return self::point_at_plate( $html, $plate );
		} catch ( \Throwable $e ) {
			if ( class_exists( '\Newspack_Newsletters_Logger' ) ) {
				\Newspack_Newsletters_Logger::log( 'Email editor: masthead logo plate failed: ' . $e->getMessage() );
			}
			return $html;
		}
	}

	/**
	 * Whether a logo attachment is a transparent PNG with dark ink.
	 *
	 * The verdict is cached in attachment meta against the source file's modification
	 * time, so the pixel analysis runs once per logo and every send reuses it.
	 *
	 * @param int $attachment_id Logo attachment ID.
	 * @return bool
	 */
	public static function needs_plate( int $attachment_id ): bool {
		$file = (string) \get_attached_file( $attachment_id );
		if ( '' === $file || ! file_exists( $file ) ) {
			return false;
		}
		if ( 'image/png' !== \get_post_mime_type( $attachment_id ) ) {
			return false;
		}

		$mtime  = (int) filemtime( $file );
		$cached = \get_post_meta( $attachment_id, self::INK_META_KEY, true );
		if ( is_array( $cached ) && isset( $cached['mtime'] ) && (int) $cached['mtime'] === $mtime ) {
			$ink = $cached;
		} else {
			$ink = self::analyze_ink( $file );
			if ( ! $ink ) {
				return false;
			}
			$ink['mtime'] = $mtime;
			\update_post_meta( $attachment_id, self::INK_META_KEY, $ink );
		}

		if ( (float) $ink['clear'] < self::ALPHA_MIN_FRACTION ) {
			return false;
		}
		if ( null === $ink['luminance'] ) {
			return false;
		}
		return (float) $ink['luminance'] < self::INK_LUMINANCE_MAX;
	}

	/**
	 * Measure how much of a PNG is transparent and how dark its opaque pixels are.
	 *
	 * @param string $file Absolute path to a PNG.
	 * @return array{clear: float, luminance: float|null}|null Analysis, or null when the file could not be read.
	 */
	private static function analyze_ink( string $file ) {
		$image = @imagecreatefrompng( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A malformed PNG emits a warning and returns false; the null return is the error path.
		if ( ! $image ) {
			return null;
		}
		imagepalettetotruecolor( $image );

		$width  = imagesx( $image );
		$height = imagesy( $image );
		if ( $width < 1 || $height < 1 ) {
			return null;
		}

		$step_x    = max( 1, (int) floor( $width / self::SAMPLE_EDGE ) );
		$step_y    = max( 1, (int) floor( $height / self::SAMPLE_EDGE ) );
		$sampled   = 0;
		$clear     = 0;
		$ink_count = 0;
		$ink_sum   = 0.0;

		for ( $y = 0; $y < $height; $y += $step_y ) {
			for ( $x = 0; $x < $width; $x += $step_x ) {
				$rgba = imagecolorat( $image, $x, $y );
				++$sampled;

				// GD alpha runs 0 (opaque) to 127 (fully transparent).
				$alpha = ( $rgba >> 24 ) & 0x7F;
				if ( $alpha >= 120 ) {
					++$clear;
					continue;
				}
				if ( $alpha > 25 ) {
					continue;
				}

				$red   = ( $rgba >> 16 ) & 0xFF;
				$green = ( $rgba >> 8 ) & 0xFF;
				$blue  = $rgba & 0xFF;
				$ink_sum += ( 0.2126 * $red ) + ( 0.7152 * $green ) + ( 0.0722 * $blue );
				++$ink_count;
			}
		}

		if ( 0 === $sampled ) {
			return null;
		}
		return [
			'clear'     => $clear / $sampled,
			'luminance' => $ink_count ? $ink_sum / $ink_count : null,
		];
	}

	/**
	 * Read the rendered size of the masthead logo.
	 *
	 * Prefers the `width`/`height` the renderer already wrote, since that is the size
	 * the email displays, and falls back to the attachment's own dimensions capped at
	 * the email content width.
	 *
	 * @param string $html          Rendered email HTML.
	 * @param int    $attachment_id Logo attachment ID.
	 * @return array{width: int, height: int}|null Rendered geometry, or null when unknown.
	 */
	private static function read_logo_geometry( string $html, int $attachment_id ) {
		$processor = self::seek_logo( $html );
		if ( $processor ) {
			$width  = (int) $processor->get_attribute( 'width' );
			$height = (int) $processor->get_attribute( 'height' );
			if ( $width > 0 && $height > 0 ) {
				return [
					'width'  => $width,
					'height' => $height,
				];
			}
		}

		$meta = \wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return null;
		}
		$width  = (int) $meta['width'];
		$height = (int) $meta['height'];
		$limit  = Full_Bleed_Sections::CONTENT_WIDTH - ( 2 * self::HORIZONTAL_PADDING );
		if ( $width > $limit ) {
			$height = (int) round( $height * $limit / $width );
			$width  = $limit;
		}
		return [
			'width'  => $width,
			'height' => max( 1, $height ),
		];
	}

	/**
	 * Read the band the masthead logo sits on: its color, how wide it is, and whether
	 * that background is a picture.
	 *
	 * Both answers come from one ancestor walk, so the document is parsed once. The
	 * color comes from the nearest ancestor that declares a background, which varies by
	 * layout. The width starts at the content width and is narrowed on the way down by
	 * every declared width, percentage and horizontal padding, because a logo inside a
	 * column has less room than the email does.
	 *
	 * The walk stops at the first ancestor declaring a background of any kind, and
	 * reports `image` when that background is a picture or a gradient: a Cover block, or
	 * any section given a background image. No flat color can match a photograph, so the
	 * caller leaves such a logo unplated and the wordmark keeps the picture behind it.
	 * A Cover declares a fallback color alongside its image, which is why the image is
	 * read first and wins on the node carrying both.
	 *
	 * DOM is used for the walk only; the markup itself is edited with the tag
	 * processor, so the document is never re-serialized.
	 *
	 * @param string $html     Rendered email HTML.
	 * @param string $fallback Background color to use when no ancestor declares one.
	 * @return array{color: string|null, width: int, image: bool}
	 */
	public static function band( string $html, string $fallback ): array {
		$band = [
			'color' => self::normalize_color( $fallback ),
			'width' => Full_Bleed_Sections::CONTENT_WIDTH,
			'image' => false,
		];

		$dom = new \DOMDocument();
		$use = libxml_use_internal_errors( true );
		$ok  = $dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $use );
		if ( ! $ok ) {
			return $band;
		}

		$xpath = new \DOMXPath( $dom );
		$logo  = $xpath->query( "//img[contains(concat(' ', normalize-space(@class), ' '), ' custom-logo ')]" )->item( 0 );
		if ( ! $logo instanceof \DOMElement ) {
			return $band;
		}

		$ancestors = $xpath->query( 'ancestor::*', $logo );
		if ( ! $ancestors ) {
			return $band;
		}

		// The node list is in document order, so this runs root first: a percentage
		// resolves against the room its own ancestors have already left.
		$width = Full_Bleed_Sections::CONTENT_WIDTH;
		for ( $i = 0; $i < $ancestors->length; $i++ ) {
			$node = $ancestors->item( $i );
			if ( $node instanceof \DOMElement ) {
				$width = self::narrow( $width, $node );
			}
		}
		$band['width'] = max( 0, $width );

		// Nearest ancestor wins for the background, so this one runs from the logo
		// outward and stops at the first element that declares one.
		for ( $i = $ancestors->length - 1; $i >= 0; $i-- ) {
			$node = $ancestors->item( $i );
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$style = $node->getAttribute( 'style' );
			if ( self::has_background_image( $style ) ) {
				$band['image'] = true;
				$band['color'] = null;
				break;
			}
			$declared = self::style_value( $style, 'background-color' );
			if ( '' === $declared ) {
				$declared = $node->getAttribute( 'bgcolor' );
			}
			$color = self::normalize_color( $declared );
			if ( $color ) {
				$band['color'] = $color;
				break;
			}
		}
		return $band;
	}

	/**
	 * Narrow an available width by what one ancestor declares.
	 *
	 * Handles the three things the renderer emits that take room away: a `width`
	 * attribute in pixels or as a percentage of its parent, a `max-width`, and
	 * horizontal padding. A `padding` shorthand is left alone; the renderer writes the
	 * long form.
	 *
	 * @param int         $width Width available to this element's parent.
	 * @param \DOMElement $node  Element to read.
	 * @return int Width available inside it.
	 */
	private static function narrow( int $width, \DOMElement $node ): int {
		$declared = trim( $node->getAttribute( 'width' ) );
		if ( '' !== $declared && '%' === substr( $declared, -1 ) ) {
			$percent = (float) rtrim( $declared, '%' );
			if ( 0 < $percent && 100 > $percent ) {
				$width = (int) floor( $width * $percent / 100 );
			}
		} elseif ( '' !== $declared ) {
			$pixels = self::pixels( $declared );
			if ( 0 < $pixels ) {
				$width = min( $width, $pixels );
			}
		}

		$style = $node->getAttribute( 'style' );
		$max   = self::pixels( self::style_value( $style, 'max-width' ) );
		if ( 0 < $max ) {
			$width = min( $width, $max );
		}

		return $width
			- self::pixels( self::style_value( $style, 'padding-left' ) )
			- self::pixels( self::style_value( $style, 'padding-right' ) );
	}

	/**
	 * Read a pixel length, ignoring any other unit.
	 *
	 * @param string $value CSS length or HTML width value.
	 * @return int Pixels, or 0 when the value is not one.
	 */
	private static function pixels( string $value ): int {
		if ( preg_match( '/^\s*(\d+(?:\.\d+)?)\s*(px)?\s*$/i', $value, $matches ) ) {
			return (int) round( (float) $matches[1] );
		}
		return 0;
	}

	/**
	 * The newsletter's own background color, used when no ancestor declares one.
	 *
	 * @param \WP_Post $post Newsletter post.
	 * @return string Hex color.
	 */
	private static function email_background( \WP_Post $post ): string {
		$background = \sanitize_hex_color( (string) \get_post_meta( $post->ID, 'background_color', true ) );
		return $background ? $background : '#ffffff';
	}

	/**
	 * Reduce a CSS color to a six-digit hex string.
	 *
	 * Accepts three- and six-digit hex and `rgb()`. Anything else, `transparent`
	 * included, yields null so the caller keeps looking up the tree.
	 *
	 * @param string $value CSS color value.
	 * @return string|null Six-digit hex color, or null when unsupported.
	 */
	public static function normalize_color( string $value ) {
		$value = strtolower( trim( $value ) );
		if ( '' === $value || 'transparent' === $value ) {
			return null;
		}
		if ( preg_match( '/^#([0-9a-f]{3})$/', $value, $short ) ) {
			return '#' . $short[1][0] . $short[1][0] . $short[1][1] . $short[1][1] . $short[1][2] . $short[1][2];
		}
		if ( preg_match( '/^#([0-9a-f]{6})$/', $value, $full ) ) {
			return '#' . $full[1];
		}
		if ( preg_match( '/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/', $value, $rgb ) ) {
			return sprintf( '#%02x%02x%02x', min( 255, (int) $rgb[1] ), min( 255, (int) $rgb[2] ), min( 255, (int) $rgb[3] ) );
		}
		return null;
	}

	/**
	 * Generate (or reuse) the plate for a logo, band color and rendered size.
	 *
	 * @param int    $attachment_id Logo attachment ID.
	 * @param string $color         Six-digit hex band color.
	 * @param int    $width         Rendered logo width.
	 * @param int    $height        Rendered logo height.
	 * @param int    $available     Width available where the logo sits.
	 * @return array{url: string, width: int, height: int}|null Plate, or null on failure.
	 */
	private static function plate( int $attachment_id, string $color, int $width, int $height, int $available ) {
		$file = (string) \get_attached_file( $attachment_id );
		if ( '' === $file || ! file_exists( $file ) ) {
			return null;
		}

		// Rendered geometry: the plate grows around the logo, capped at the room the
		// logo has where it sits so the masthead never overflows. A logo already filling
		// that room shrinks just enough to make space for its padding, and one with no
		// room for padding at all is left unplated.
		$plate_width = min( $width + ( 2 * self::HORIZONTAL_PADDING ), $available );
		$logo_width  = min( $width, $plate_width - ( 2 * self::HORIZONTAL_PADDING ) );
		if ( $logo_width < 1 ) {
			return null;
		}
		$logo_height  = max( 1, (int) round( $height * $logo_width / $width ) );
		$plate_height = $logo_height + ( 2 * self::VERTICAL_PADDING );

		$uploads = \wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) || empty( $uploads['baseurl'] ) ) {
			return null;
		}
		$dir = $uploads['basedir'] . '/' . self::SUBDIR;
		if ( ! \wp_mkdir_p( $dir ) ) {
			return null;
		}

		$token = substr( md5( $color . '|' . filemtime( $file ) . '|' . $file ), 0, 8 );
		$name  = sprintf( '%d-%dx%d-%s.png', $attachment_id, $plate_width, $plate_height, $token );
		$path  = $dir . '/' . $name;
		$url   = $uploads['baseurl'] . '/' . self::SUBDIR . '/' . $name;

		$plate = [
			'url'    => $url,
			'width'  => $plate_width,
			'height' => $plate_height,
		];
		if ( self::is_usable( $path ) ) {
			return $plate;
		}
		return self::draw( $file, $path, $color, $logo_width, $logo_height, $plate_width, $plate_height ) ? $plate : null;
	}

	/**
	 * Composite the logo onto an opaque plate and write it out as a PNG.
	 *
	 * @param string $source       Absolute path to the logo PNG.
	 * @param string $destination  Absolute path to write.
	 * @param string $color        Six-digit hex band color.
	 * @param int    $logo_width   Rendered logo width.
	 * @param int    $logo_height  Rendered logo height.
	 * @param int    $plate_width  Rendered plate width.
	 * @param int    $plate_height Rendered plate height.
	 * @return bool Whether the plate was written.
	 */
	private static function draw( string $source, string $destination, string $color, int $logo_width, int $logo_height, int $plate_width, int $plate_height ): bool {
		$logo = @imagecreatefrompng( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A malformed PNG emits a warning and returns false; the false return is the error path.
		if ( ! $logo ) {
			return false;
		}
		imagepalettetotruecolor( $logo );

		// Raster at twice the rendered size for high-density screens, without ever
		// upscaling past the source.
		$scale        = min( (float) self::RASTER_SCALE, max( 1.0, imagesx( $logo ) / $logo_width ) );
		$raster_logo  = [ max( 1, (int) round( $logo_width * $scale ) ), max( 1, (int) round( $logo_height * $scale ) ) ];
		$raster_plate = [ max( 1, (int) round( $plate_width * $scale ) ), max( 1, (int) round( $plate_height * $scale ) ) ];

		$resized = imagecreatetruecolor( $raster_logo[0], $raster_logo[1] );
		imagealphablending( $resized, false );
		imagesavealpha( $resized, true );
		$transparent = imagecolorallocatealpha( $resized, 0, 0, 0, 127 );
		imagefilledrectangle( $resized, 0, 0, $raster_logo[0] - 1, $raster_logo[1] - 1, $transparent );
		imagecopyresampled( $resized, $logo, 0, 0, 0, 0, $raster_logo[0], $raster_logo[1], imagesx( $logo ), imagesy( $logo ) );

		$canvas = imagecreatetruecolor( $raster_plate[0], $raster_plate[1] );
		$band   = imagecolorallocate(
			$canvas,
			(int) hexdec( substr( $color, 1, 2 ) ),
			(int) hexdec( substr( $color, 3, 2 ) ),
			(int) hexdec( substr( $color, 5, 2 ) )
		);
		imagefilledrectangle( $canvas, 0, 0, $raster_plate[0] - 1, $raster_plate[1] - 1, $band );
		imagealphablending( $canvas, true );
		imagecopy(
			$canvas,
			$resized,
			(int) round( ( $raster_plate[0] - $raster_logo[0] ) / 2 ),
			(int) round( ( $raster_plate[1] - $raster_logo[1] ) / 2 ),
			0,
			0,
			$raster_logo[0],
			$raster_logo[1]
		);

		// Write to a temp file in the same directory, then rename into place. rename() is
		// atomic within one filesystem, so a render cut short by a timeout, a killed
		// worker or a full disk can never leave a partial plate at the path a later
		// render would reuse. imagepng() reports success even when the writes after the
		// first few fail, so the temp file is checked before it is moved.
		self::discard_stale_temp_files( dirname( $destination ) );
		$temp = $destination . '.' . uniqid( '', true ) . '.tmp';
		if ( ! imagepng( $canvas, $temp ) || ! self::is_usable( $temp ) ) {
			\wp_delete_file( $temp );
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_rename -- Both paths are inside wp_get_upload_dir(); a failed move emits a warning and returns false, and the false return is the error path.
		if ( ! @rename( $temp, $destination ) ) {
			\wp_delete_file( $temp );
			return false;
		}
		return true;
	}

	/**
	 * Delete temp files left behind by an interrupted write.
	 *
	 * A write that dies between `imagepng()` and `rename()` leaves its temp file in
	 * the plate directory, where nothing else would ever remove it. An hour is far
	 * longer than any render, so a temp file older than that belongs to a request that
	 * has long since stopped.
	 *
	 * @param string $dir Plate directory.
	 * @return void
	 */
	private static function discard_stale_temp_files( string $dir ) {
		$cutoff = time() - HOUR_IN_SECONDS;
		foreach ( (array) glob( $dir . '/*.tmp' ) as $path ) {
			$written = is_file( $path ) ? filemtime( $path ) : false;
			if ( false !== $written && $written < $cutoff ) {
				\wp_delete_file( $path );
			}
		}
	}

	/**
	 * Whether a path holds a complete PNG.
	 *
	 * A plate written by an earlier release, or one left behind by a write that was cut
	 * short, can sit at the path a render would otherwise reuse. PNG always ends in a
	 * 12-byte IEND chunk, so its presence distinguishes a finished file from a truncated
	 * one.
	 *
	 * @param string $path Absolute path to check.
	 * @return bool Whether the file exists and terminates as a PNG.
	 */
	private static function is_usable( string $path ): bool {
		if ( ! is_readable( $path ) ) {
			return false;
		}
		if ( 12 > (int) filesize( $path ) ) {
			return false;
		}
		$tail = file_get_contents( $path, false, null, -12, 12 ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Reads the last 12 bytes of a local file under wp_get_upload_dir(), never a remote one.
		return is_string( $tail ) && 'IEND' === substr( $tail, 4, 4 );
	}

	/**
	 * Point the masthead logo at the plate.
	 *
	 * `srcset` and `sizes` are dropped along with the swap. This renderer emits
	 * neither today, so the removal is a guard: should either reappear, a client would
	 * pick a candidate from it and never load the plate.
	 *
	 * @param string                                      $html  Rendered email HTML.
	 * @param array{url: string, width: int, height: int} $plate Generated plate.
	 * @return string
	 */
	public static function point_at_plate( string $html, array $plate ): string {
		$processor = self::seek_logo( $html );
		if ( ! $processor ) {
			return $html;
		}
		$processor->set_attribute( 'src', \esc_url_raw( $plate['url'] ) );
		$processor->set_attribute( 'width', (string) $plate['width'] );
		$processor->set_attribute( 'height', (string) $plate['height'] );
		$processor->remove_attribute( 'srcset' );
		$processor->remove_attribute( 'sizes' );
		return $processor->get_updated_html();
	}

	/**
	 * Whether a style attribute declares a background picture.
	 *
	 * Covers the `background-image` longhand the renderer writes and the `background`
	 * shorthand a publisher's own CSS may carry, and counts a gradient as a picture,
	 * because a Cover's overlay is one. `background-size` and `background-position` are
	 * written on elements that carry no image of their own, so neither counts, and
	 * `background-image: none` is a declaration that there is no picture.
	 *
	 * A color declared through the shorthand is not read for the plate, so such a band
	 * falls through to the next ancestor as it did before.
	 *
	 * @param string $style Style attribute value.
	 * @return bool
	 */
	private static function has_background_image( string $style ): bool {
		foreach ( [ 'background-image', 'background' ] as $prop ) {
			$value = strtolower( self::style_value( $style, $prop ) );
			if ( '' === $value || 'none' === $value ) {
				continue;
			}
			if ( false !== strpos( $value, 'url(' ) || false !== strpos( $value, 'gradient(' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read a single declaration value out of an inline style string.
	 *
	 * @param string $style Inline style attribute value.
	 * @param string $prop  CSS property name.
	 * @return string Trimmed value, or empty string when absent.
	 */
	private static function style_value( string $style, string $prop ): string {
		if ( preg_match( '/(?:^|;)\s*' . preg_quote( $prop, '/' ) . '\s*:\s*([^;]+)/i', $style, $matches ) ) {
			return trim( $matches[1] );
		}
		return '';
	}

	/**
	 * Park a tag processor on the masthead logo image.
	 *
	 * @param string $html Rendered email HTML.
	 * @return \WP_HTML_Tag_Processor|null Processor at the logo, or null when absent.
	 */
	private static function seek_logo( string $html ) {
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'img' ) ) {
			if ( $processor->has_class( 'custom-logo' ) ) {
				return $processor;
			}
		}
		return null;
	}
}
