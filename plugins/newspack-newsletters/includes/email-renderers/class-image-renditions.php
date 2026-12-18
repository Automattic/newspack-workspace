<?php
/**
 * The image file an email fetches for each of its sized images.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers;

defined( 'ABSPATH' ) || exit;

/**
 * Serves each sized email image from a rendition that fits the cell holding it.
 *
 * `Image_Sizing` settles how wide an image is drawn; this settles which file is fetched to
 * draw it. The two are separate questions, and the editor answers the second one for some
 * blocks only. A `core/image` block records a size slug, so the editor writes the
 * rendition's own URL into the markup and the email fetches that file. A `core/media-text`
 * block records no slug, so core renders it `size-full` and the markup carries the original
 * upload, whatever the cell it lands in. Measured on a newsletter the NPPD-1975 client review
 * sent, a media image drawn at 286px fetched 208,568 bytes where the `large` rendition of the
 * same photo is 142,952.
 *
 * The weight lands in every subscriber's inbox, and several mail clients and gateways judge a
 * message by its total size, so the reader is better served by settling it
 * here at render time, whatever slug a block happens to record.
 *
 * Done here because the width an image is drawn at is known here and nowhere else: the package resolves it from the email's own column
 * arithmetic, which the editor cannot see. Doing it at render time also covers every
 * newsletter already saved, where a change to a block default would reach only the blocks
 * inserted after it.
 *
 * The site's own page is left alone. There the block asked for the full file, core's CSS
 * draws it to fit, and the browser has the bandwidth story in hand.
 *
 * Reaches any image in the block whose markup still names its attachment. That is the media
 * image, and also a `core/image` block an author placed in the text half, which the package
 * renders into the same table. An image block records a size slug, so its markup already
 * carries a rendition, and the pass never serves a file wider than the one it finds: a
 * narrower file is the point, and widening one would spend bytes in the name of saving them.
 * The package's gallery renderer drops the `wp-image-<id>` class, so a gallery image arrives
 * with no attachment to resolve; Test_WC_Renderer_Image_Renditions pins that, so a package
 * version that starts carrying it fails there and says the path has opened up.
 *
 * Runs inside the block override. A pass over the finished document would also meet the
 * masthead logo that `Logo_Plate` repoints at a generated plate, and the two would write the
 * same `src` over each other.
 *
 * One package behavior this rests on: core adds `srcset` and `sizes` to these images after
 * this pass has run, because `wp_filter_content_tags()` is hooked to `the_content` behind
 * `do_blocks`. A client that honors them would read the whole candidate list, the full file
 * included, and the saving would be gone. The package strips both in
 * `Post_Content::remove_web_only_image_attributes()`, too late in the pipeline for this pass
 * to do it itself, so a test asserts the rendered email carries neither.
 */
final class Image_Renditions {

	/**
	 * Pixels fetched per pixel drawn, by default.
	 *
	 * Mail is read mostly on high-density screens, where a file matched to the drawn width
	 * alone renders soft, so the rendition is picked against twice that width. Filterable
	 * through `newspack_newsletters_email_image_density` for a site that would rather trade
	 * the sharpness for the bytes.
	 */
	const DENSITY = 2;

	/**
	 * How far a rendition's proportions may drift from the full file's, as a ratio.
	 *
	 * WordPress rounds a rendition's dimensions to whole pixels, so even an uncropped
	 * rendition's proportions differ a little from the file it came from. A hard-cropped
	 * size is a different picture: a square `thumbnail` cut from a 16:9 photo holds the
	 * middle of the frame and loses the rest. Drift this small admits the rounding and keeps
	 * the crops out, so the email shows the picture the site shows.
	 */
	const RATIO_TOLERANCE = 0.02;

	/**
	 * Point every sized image at a rendition that covers the width it is drawn at.
	 *
	 * An image qualifies when it carries a pixel width, which `Image_Sizing` writes for the
	 * images it sizes, and a `wp-image-<id>` class naming an attachment on this site. An
	 * image sourced from somewhere else carries no such class and is left alone, as is one in
	 * a cell the sizing pass measured no width for.
	 *
	 * The height is rewritten with the source, and only with it, so the two attributes keep
	 * describing one image. It is the drawn height, scaled from the chosen rendition's own
	 * proportions, so it pairs with the drawn width the sizing pass wrote; Outlook's Word
	 * engine honors both attributes, and the rendition's own pixel height would describe a
	 * different box. A `size-full` media image is
	 * the case this matters for, because the sizing pass can read proportions off neither its
	 * attributes nor a file name with no dimensions in it, and drops the height.
	 *
	 * Where the file the markup carries is already the one this would choose, the image is
	 * left as it stands. The height then keeps whatever `Image_Sizing` made of the image's
	 * own attributes, which is that pass's answer to give: markup can declare dimensions the
	 * file does not bear out, and correcting those is a separate question from which file to
	 * fetch. The two branches hold different policies on purpose. A declared height survives a
	 * render that swaps no file, and gives way to the file's own proportions when one is
	 * swapped, because past a swap the declared height describes a file that is gone.
	 *
	 * @param string $html Rendered block HTML, after `Image_Sizing::size_cells()`.
	 * @return string
	 */
	public static function downsize( string $html ): string {
		if ( false === stripos( $html, '<img' ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$picked    = [];

		// One read for the whole document. No context is passed, so the answer cannot vary per
		// image, and reading it inside the walk would leave room for a filter that disagrees
		// with itself between two images of one block.
		$density = self::density();

		while ( $processor->next_tag( [ 'tag_name' => 'img' ] ) ) {
			$width = self::pixels( $processor->get_attribute( 'width' ) );
			$id    = self::attachment_id( $processor );
			$src   = $processor->get_attribute( 'src' );
			if ( null === $width || null === $id || ! is_string( $src ) ) {
				continue;
			}

			$target = (int) max( 1, round( $width * $density ) );
			$key    = $id . ':' . $target . ':' . $src;
			if ( ! array_key_exists( $key, $picked ) ) {
				// One attachment can appear more than once in a block, the text half's own
				// image blocks included; the pick is the same answer for each copy of it.
				$picked[ $key ] = self::rendition( $id, $target, $src );
			}
			$rendition = $picked[ $key ];
			if ( null === $rendition || $rendition['url'] === $src ) {
				// Already serving the file this pass would choose, so there is nothing to
				// swap and no new proportions to describe. Leaving the height alone keeps
				// `Image_Sizing`'s reading of the image's own attributes, which is the answer
				// wherever this pass has not replaced the file they describe.
				continue;
			}

			$processor->set_attribute( 'src', $rendition['url'] );
			$processor->set_attribute( 'height', (string) max( 1, (int) round( $width * $rendition['height'] / $rendition['width'] ) ) );
		}

		return $processor->get_updated_html();
	}

	/**
	 * Pixels fetched per pixel drawn.
	 *
	 * A value under 1 would fetch a file smaller than the image is drawn at, which is the
	 * blur this exists to avoid, so anything below 1 is read as 1. A value that is not a
	 * finite number is read as the default: `INF` would otherwise cast to a target of 0, which
	 * every rendition covers, and infinite sharpness would fetch the blurriest file on hand.
	 *
	 * @return float
	 */
	private static function density(): float {
		/**
		 * Filters the pixels an email fetches per pixel an image is drawn at.
		 *
		 * Default 2, for the high-density screens most mail is read on. Values below 1 are
		 * read as 1, so a filter cannot ask for a file smaller than the image is drawn at.
		 *
		 * @param float $density Pixels fetched per pixel drawn.
		 */
		$density = (float) \apply_filters( 'newspack_newsletters_email_image_density', (float) self::DENSITY );

		if ( ! is_finite( $density ) ) {
			$density = (float) self::DENSITY;
		}

		return max( 1.0, $density );
	}

	/**
	 * The attachment an image's classes name, when it names one on this site.
	 *
	 * WordPress writes `wp-image-<id>` onto an image it rendered from an attachment, which is
	 * the only place in the markup the id survives. An image pasted in from elsewhere, or one
	 * whose attachment has since been deleted, resolves to nothing and is left alone.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on an `img` tag.
	 * @return int|null Attachment ID, or null when the classes name none that resolves.
	 */
	private static function attachment_id( \WP_HTML_Tag_Processor $processor ): ?int {
		$class = $processor->get_attribute( 'class' );
		if ( ! is_string( $class ) || ! preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $matches ) ) {
			return null;
		}

		$id = (int) $matches[1];

		return $id > 0 && 'attachment' === \get_post_type( $id ) ? $id : null;
	}

	/**
	 * The narrowest rendition of an attachment that still covers a width.
	 *
	 * Reads the attachment's own metadata, so the sizes considered are the ones this site
	 * records. Two things stop the pick before any size is weighed: a `src` naming none of the
	 * attachment's files, which means the class and the file describe different pictures, and a
	 * full-size GIF, whose renditions are all stills.
	 *
	 * Four things keep a size out. A size the registry marks hard-cropped is a
	 * different picture, so it is passed over whatever its proportions; where the registry has
	 * forgotten a size, proportions are all there is to go on, and a drift wider than the
	 * rounding says the same thing. A size in another file format than the one the markup
	 * carries is passed over too: mail clients differ on which formats they render, and a send
	 * is never re-rendered, so this is no place to change format. And no size wider than the
	 * file the markup already carries is considered, so the pass only ever narrows.
	 *
	 * The URL is built from the markup's own `src`, by swapping in the chosen size's file name,
	 * and its dimensions are read from the metadata. `wp_get_attachment_image_src()` would be
	 * the obvious way to ask, and it is the wrong one here, because sites filter it: Jetpack's
	 * image CDN answers with a CDN URL that it then leaves alone, which on a tested render sent
	 * a heavier file than no pass at all, and `Newspack_Image_Credits` answers with a
	 * placeholder for an uncredited image, which sends a different picture. Swapping the file
	 * name keeps whatever host the page was rendered with, an offload plugin's included, and
	 * leaves a CDN to resize a local URL the way it already does in `the_content`.
	 *
	 * Where nothing covers the target the widest remaining size is the answer, which for the
	 * blocks this runs on is the file the markup already carries; it comes back all the same,
	 * so the caller can write a height from proportions the markup may not have carried.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param int    $target        Width in px the file has to cover.
	 * @param string $current_src   The `src` the markup carries, which bounds the pick.
	 * @return array{url:string,width:int,height:int}|null The rendition, or null when the
	 *                                                     attachment carries no usable image,
	 *                                                     the `src` names none of its files,
	 *                                                     or the pick has no file behind it.
	 */
	private static function rendition( int $attachment_id, int $target, string $current_src ): ?array {
		$meta = \wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) ) {
			return null;
		}

		if ( ! \wp_image_file_matches_image_meta( $current_src, $meta, $attachment_id ) ) {
			// The `src` names none of this attachment's files, so the id in the class and the
			// file on the page describe different pictures. That happens when an image is
			// cropped in the media library after it was inserted, which leaves the newsletter
			// naming the file it was saved with, and when markup carrying a `wp-image-<id>`
			// class is pasted in from another site, where the id resolves to whatever this
			// site holds at that number. Swapping a file on either would send a photo the
			// editor never showed, so the pick is refused and the markup keeps its own file.
			return null;
		}

		$full_width  = (int) ( $meta['width'] ?? 0 );
		$full_height = (int) ( $meta['height'] ?? 0 );
		if ( $full_width < 1 || $full_height < 1 ) {
			// A file with no dimensions recorded, an SVG for instance, has no renditions to
			// choose between and no proportions to scale a height by.
			return null;
		}

		$ratio      = $full_width / $full_height;
		$format     = self::format( $current_src );
		$registered = \wp_get_registered_image_subsizes();

		$candidates = [ 'full' => $full_width ];
		$files      = [ 'full' => self::basename( (string) ( $meta['file'] ?? '' ) ) ];
		$heights    = [ 'full' => $full_height ];
		$virtual    = [ 'full' => ! empty( $meta['virtual'] ) ];

		if ( 'gif' === $format && $files['full'] === self::basename( $current_src ) ) {
			// WordPress flattens an animated GIF into one frame when it generates the
			// intermediate sizes, so every rendition of this file holds a still. Core makes the
			// same trade in `wp_calculate_image_srcset()`, which generates no `srcset` at all
			// for a full-size GIF. The extension is all there is to read here, so this gives up
			// the saving on static GIFs too, and an animation surviving the send is worth more
			// than the bytes.
			return null;
		}

		foreach ( (array) ( $meta['sizes'] ?? [] ) as $slug => $size ) {
			$width  = (int) ( $size['width'] ?? 0 );
			$height = (int) ( $size['height'] ?? 0 );
			$file   = self::basename( (string) ( $size['file'] ?? '' ) );
			if ( ! is_string( $slug ) || $width < 1 || $height < 1 || '' === $file ) {
				continue;
			}
			if ( isset( $registered[ $slug ] ) ) {
				if ( ! empty( $registered[ $slug ]['crop'] ) ) {
					continue;
				}
			} elseif ( abs( ( $width / $height ) - $ratio ) > $ratio * self::RATIO_TOLERANCE ) {
				// The registry has forgotten this size, so its proportions are all there is to
				// judge it by, and a drift wider than the rounding says the frame was cut.
				continue;
			}
			if ( '' !== $format && self::format( $file ) !== $format ) {
				continue;
			}
			$candidates[ $slug ] = $width;
			$files[ $slug ]      = $file;
			$heights[ $slug ]    = $height;
			$virtual[ $slug ]    = ! empty( $size['virtual'] );
		}

		$candidates = self::no_wider_than_current( $candidates, $files, $current_src );
		if ( [] === $candidates ) {
			return null;
		}

		// Narrowest first, so the first one that covers the target is the one to serve, and
		// the last is the widest to fall back on when none of them does.
		asort( $candidates );
		$chosen = (string) array_key_last( $candidates );
		foreach ( $candidates as $slug => $width ) {
			if ( $width >= $target ) {
				$chosen = (string) $slug;
				break;
			}
		}

		$url    = self::swap_basename( $current_src, $files[ $chosen ] );
		$height = (int) ( $heights[ $chosen ] ?? 0 );
		if ( '' === $url || $height < 1 ) {
			return null;
		}
		if ( empty( $virtual[ $chosen ] ) && self::missing_locally( $url ) ) {
			// Metadata records a size this site has no file for, which a pruned media library
			// or a half-finished regenerate leaves behind. The file the markup carries is the
			// one known to be served, so the image is left on it. A size the metadata marks
			// `virtual` is exempt: WP Cloud lists its sub-sizes without writing them to disk
			// and serves them on request, so a disk test there rejects every pick and turns
			// this pass off on the whole site.
			return null;
		}

		return [
			'url'    => $url,
			'width'  => $candidates[ $chosen ],
			'height' => $height,
		];
	}

	/**
	 * Drop every candidate wider than the file the markup already carries.
	 *
	 * The width that bounds the pick is read off the markup's own `src`, by finding it among
	 * the candidates' file names. A `src` that matches none of them, which is what an image
	 * CDN rewriting the URL leaves behind, bounds nothing: there is no width to read, and the
	 * target is a better guide than a guess.
	 *
	 * @param array<string,int>    $candidates Width in px, by size slug.
	 * @param array<string,string> $files      File name, by size slug.
	 * @param string               $current_src The `src` the markup carries.
	 * @return array<string,int> The candidates that are no wider.
	 */
	private static function no_wider_than_current( array $candidates, array $files, string $current_src ): array {
		$current = self::basename( $current_src );
		if ( '' === $current ) {
			return $candidates;
		}

		$ceiling = null;
		foreach ( $files as $slug => $file ) {
			if ( $file === $current && isset( $candidates[ $slug ] ) ) {
				$ceiling = $candidates[ $slug ];
				break;
			}
		}
		if ( null === $ceiling ) {
			return $candidates;
		}

		return array_filter(
			$candidates,
			static function ( $width ) use ( $ceiling ) {
				return $width <= $ceiling;
			}
		);
	}

	/**
	 * A URL pointing at a different file in the same directory.
	 *
	 * The query and the fragment are dropped with the old file name, because they described
	 * the file being replaced: an image CDN's `?fit=768,432` carries the dimensions of the
	 * rendition it was asked for, and carrying it onto another file would ask for a size that
	 * file is not.
	 *
	 * @param string $url  The URL to rebase.
	 * @param string $file The file name to put in place of the one it carries.
	 * @return string The rebased URL, or an empty string when there is no file name to use.
	 */
	private static function swap_basename( string $url, string $file ): string {
		if ( '' === $file ) {
			return '';
		}

		$path  = (string) preg_replace( '/[?#].*$/', '', $url );
		$slash = strrpos( $path, '/' );

		return false === $slash ? $file : substr( $path, 0, $slash + 1 ) . $file;
	}

	/**
	 * The file name at the end of a URL or a path, without its query or fragment.
	 *
	 * @param string $path URL or path.
	 * @return string File name, or an empty string when there is none to read.
	 */
	private static function basename( string $path ): string {
		$path = (string) preg_replace( '/[?#].*$/', '', $path );

		return basename( $path );
	}

	/**
	 * A file's format, read off its extension.
	 *
	 * @param string $path URL, path or file name.
	 * @return string Lowercase extension, or an empty string when there is none.
	 */
	private static function format( string $path ): string {
		$name = self::basename( $path );
		$dot  = strrpos( $name, '.' );

		return false === $dot ? '' : strtolower( substr( $name, $dot + 1 ) );
	}

	/**
	 * Whether a URL points inside this site's uploads and the file is not there.
	 *
	 * A URL somewhere else is somebody else's to serve, an offload plugin's or a CDN's, and
	 * nothing local says whether it resolves, so it is taken at its word.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private static function missing_locally( string $url ): bool {
		$uploads = \wp_get_upload_dir();
		$baseurl = (string) ( $uploads['baseurl'] ?? '' );
		$basedir = (string) ( $uploads['basedir'] ?? '' );
		if ( '' === $baseurl || '' === $basedir || ! str_starts_with( $url, $baseurl ) ) {
			return false;
		}

		$relative = (string) preg_replace( '/[?#].*$/', '', substr( $url, strlen( $baseurl ) ) );

		return ! file_exists( $basedir . $relative );
	}

	/**
	 * Read a plain pixel count off an attribute.
	 *
	 * An HTML dimension attribute is a bare number. A cast would read `100%` as 100 and
	 * `auto` as 0, so anything else comes back as no width at all.
	 *
	 * @param string|bool|null $value Attribute value, as an attribute read returns it.
	 * @return int|null Width in px, or null when the value carries none.
	 */
	private static function pixels( string|bool|null $value ): ?int {
		if ( ! is_string( $value ) || ! preg_match( '/^\s*(\d+)\s*$/', $value, $matches ) ) {
			return null;
		}

		$pixels = (int) $matches[1];

		return $pixels > 0 ? $pixels : null;
	}
}
