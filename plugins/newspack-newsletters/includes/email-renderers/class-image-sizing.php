<?php
/**
 * Pixel width and height attributes for the images in a rendered email.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preset_Variable_Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Sizes an email's images to the cell that holds them.
 *
 * The package sizes images with `max-width: 100%` and leaves the `width` attribute at the
 * source file's own width, or off it entirely. Outlook's Word engine does not apply
 * `max-width`, so an image with no usable width attribute renders at its source size and
 * stretches the table around it. The NPPD-1975 client review found this on gallery and
 * media-text images: a gallery image carries no width at all and a media-text image carries
 * its source file's 1200px, inside cells a third and a half that wide.
 *
 * The width each image should take is already declared on its own cell, as a percentage of
 * the width the block is laid out in plus the cell's padding. Reading it back from the cell
 * keeps this pass clear of the package's column arithmetic and padding constants, so a
 * change to either upstream carries through on its own.
 *
 * Pure string and array work, with no WordPress lookups of its own, so it is testable on
 * fixture strings; the email theme's variable values are passed in by the callers.
 */
final class Image_Sizing {

	/**
	 * Size every image to the cell that holds it.
	 *
	 * A cell qualifies when it declares a percentage width, in its `style` or in the `width`
	 * attribute, and an image whose nearest open cell is a qualifying one takes the width that
	 * cell leaves. Qualifying does not reach down through another cell: a cell nested inside a
	 * qualifying one takes its width, as a share or in full, and sizes images itself only
	 * where it declares a percentage of its own. The package wraps each block in a cell
	 * carrying the pixel width the engine resolved for that block, so an image inside a block
	 * keeps to the width of the block. An image sitting straight in a cell that declares no
	 * percentage is left alone, so an image only ever takes a width from a cell that sizes it.
	 * The image's height is scaled to keep the proportions its own attributes or its file name
	 * give it, and comes off where neither gives any, so the two attributes always describe
	 * the same image.
	 *
	 * Cells nest: a gallery dropped into a media-text column is a table of cells inside that
	 * column's cell, and the package wraps each block in a cell of its own besides. A cell is
	 * never wider than the one holding it, and a percentage is a share of it, so the open
	 * cells are kept as a stack and each one's width is measured against the one above it.
	 * Resolving every percentage against the whole block instead sizes a nested gallery to
	 * the row, several times the column it sits in.
	 *
	 * Whether an image may be widened follows core's CSS for the block, which is what the
	 * editor and the site show. With `$fill`, an image takes its cell's width whatever its
	 * file's size, as core's `width: 100%` does for media-text and for a gallery that crops
	 * its images (the default). Without it, as for a gallery with cropping off, core shows
	 * the image at its own size, so its source's width caps the width written on. That
	 * source width comes from the image's `width` attribute, then its file name's `-WxH`
	 * suffix, then `$source_widths`, which the block overrides build from the attachments
	 * their blocks name (see source_widths()). An image none of those can measure is left
	 * as rendered, rather than guessed at.
	 *
	 * A table's own horizontal padding comes off the width its cells share, so a padded
	 * gallery inside a column sizes its images to what is left inside the padding.
	 *
	 * Two kinds of cell the walk cannot read. A cell inside an Outlook conditional comment,
	 * `<!--[if mso | IE]><td ...><![endif]-->`, is one comment token to the tag processor, so
	 * an image inside one takes the width of the nearest cell the walk can see; the package
	 * wraps inner blocks and social icons that way, and none of those cells declares a
	 * percentage width, so the enclosing visible cell is the right answer anyway. A cell whose
	 * width comes from a stylesheet is invisible too: this reads the `style` attribute the
	 * package writes, which is the only place a width is visible without a CSS engine.
	 *
	 * @param string $html          Rendered block HTML.
	 * @param int    $layout_width  Width in px the block was laid out in.
	 * @param bool   $fill          Whether images fill their cells whatever their file's size.
	 * @param array  $source_widths Map of image `src` to the width in px of the file it serves,
	 *                              used to cap an image when `$fill` is off.
	 * @return string
	 */
	public static function size_cells( string $html, int $layout_width, bool $fill = false, array $source_widths = [] ): string {
		if ( $layout_width < 1 || false === stripos( $html, '<img' ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$open      = [];
		$tables    = [];
		while ( $processor->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
			$tag = $processor->get_tag();

			if ( 'TABLE' === $tag ) {
				// A table's own cells all close before it does, so anything still open at its
				// closing tag came from markup that never closed a cell. Winding back to the
				// depth the table opened at keeps a stale width from leaving the table.
				if ( $processor->is_tag_closer() ) {
					$table = array_pop( $tables );
					$open  = array_slice( $open, 0, $table['depth'] ?? 0 );
					continue;
				}
				$outer    = [] === $open ? $layout_width : end( $open )['width'];
				$tables[] = [
					'depth' => count( $open ),
					'inset' => self::horizontal_padding( (string) $processor->get_attribute( 'style' ), $outer ),
				];
				continue;
			}

			if ( 'TD' === $tag || 'TH' === $tag ) {
				if ( $processor->is_tag_closer() ) {
					array_pop( $open );
					continue;
				}
				$parent = [] === $open ? $layout_width : end( $open )['width'];
				$table  = [] === $tables ? null : end( $tables );
				if ( null !== $table && count( $open ) === $table['depth'] ) {
					// The cell belongs to the innermost table, whose padding sits between them.
					$parent = max( 0, $parent - $table['inset'] );
				}
				$open[] = self::cell(
					(string) $processor->get_attribute( 'style' ),
					$processor->get_attribute( 'width' ),
					$parent
				);
				continue;
			}

			$cell = [] === $open ? null : end( $open );
			if ( 'IMG' !== $tag || null === $cell || ! $cell['sizes'] || $processor->is_tag_closer() ) {
				continue;
			}

			$width = $cell['width'];
			if ( ! $fill ) {
				$source = self::source_width( $processor, $source_widths );
				if ( null === $source ) {
					continue;
				}
				$width = min( $width, $source );
			}
			$height = self::scaled_height( $width, self::source_ratio( $processor ) );
			$processor->set_attribute( 'width', (string) $width );
			if ( null !== $height ) {
				$processor->set_attribute( 'height', (string) $height );
				continue;
			}
			// Nothing here can work out a height to go with the width just written, so any
			// height already on the image belongs to a width that is no longer there. Outlook
			// honors both attributes, so leaving it would stretch the image; dropping it hands
			// the height back to the client, which takes it from the file.
			$processor->remove_attribute( 'height' );
		}

		return $processor->get_updated_html();
	}

	/**
	 * The px width a block's own contents are laid out in.
	 *
	 * The engine resolves a width for every block instance and stores it on the parsed block,
	 * so a block nested in a column carries that column's width. The package's own image
	 * renderer reads the same key. The block's own horizontal padding and border sit inside
	 * that width, so they come off here.
	 *
	 * The editor writes spacing a theme offers as a preset reference, `var:preset|spacing|50`,
	 * which carries no pixel number of its own. Pass the email theme's variable values and
	 * those resolve to the px the email is laid out with; without them a preset counts as
	 * nothing, leaving the images as wide as the cell they pad.
	 *
	 * Spacing can take the whole width: `email_attrs['width']` is net of the parent's padding
	 * and not of the block's own, so a narrow nested column with heavy padding can resolve to
	 * nothing left. That returns 0, which stands `size_cells()` down at its own guard, leaving
	 * the images as the package rendered them. The package takes a parent's padding off
	 * without a floor, so the width it resolves can be negative; that is read as the nothing
	 * it describes and returns 0 too. Reading it as no width at all would fall back to the
	 * whole layout width and hand the images more room than the block has.
	 *
	 * @param array $parsed_block Parsed block, as the engine hands it to a renderer.
	 * @param int   $fallback     Width in px to fall back on when the engine resolved none.
	 * @param array $variables    Map of CSS variable names to values, for preset references.
	 * @return int Width in px, or 0 when the block's own spacing leaves nothing.
	 */
	public static function block_width( array $parsed_block, int $fallback, array $variables = [] ): int {
		$width = self::signed_pixels( $parsed_block['email_attrs']['width'] ?? null );
		if ( null === $width ) {
			$width = $fallback;
		}

		$padding = $parsed_block['attrs']['style']['spacing']['padding'] ?? null;
		$border  = $parsed_block['attrs']['style']['border'] ?? null;
		if ( is_string( $padding ) ) {
			// One value covers all four sides, as it does in CSS.
			$padding = [
				'left'  => $padding,
				'right' => $padding,
			];
		}
		foreach ( [ 'left', 'right' ] as $side ) {
			if ( is_array( $padding ) ) {
				$width -= (int) self::pixels( self::resolved( $padding[ $side ] ?? null, $variables ) );
			}
			if ( is_array( $border ) ) {
				$side_border = is_array( $border[ $side ] ?? null ) ? ( $border[ $side ]['width'] ?? null ) : null;
				$width      -= (int) self::pixels( self::resolved( $side_border ?? $border['width'] ?? null, $variables ) );
			}
		}

		return (int) max( 0, $width );
	}

	/**
	 * Resolve a preset reference to the value the email theme gives it.
	 *
	 * Anything that is not a preset reference, and any reference the map does not carry,
	 * comes back as it went in.
	 *
	 * @param mixed $value     Style value.
	 * @param array $variables Map of CSS variable names to values.
	 * @return mixed
	 */
	private static function resolved( $value, array $variables ) {
		if ( ! is_string( $value ) || [] === $variables || ! class_exists( Preset_Variable_Resolver::class ) ) {
			return $value;
		}

		return Preset_Variable_Resolver::resolve( $value, $variables );
	}

	/**
	 * Read a pixel length, of the width or padding an author can declare.
	 *
	 * A negative length is not one of those, so it comes back as no length at all.
	 *
	 * @param mixed $value Style value.
	 * @return int|null Length in px, or null when the value does not carry one.
	 */
	private static function pixels( $value ): ?int {
		$pixels = self::signed_pixels( $value );

		return null === $pixels || $pixels < 0 ? null : $pixels;
	}

	/**
	 * Read a pixel length that may be negative.
	 *
	 * The engine's own resolved width is the one length here that arrives signed, because the
	 * package takes a parent's padding off it without a floor.
	 *
	 * @param mixed $value Style value.
	 * @return int|null Length in px, or null when the value does not carry one.
	 */
	private static function signed_pixels( $value ): ?int {
		if ( ! is_string( $value ) || ! preg_match( '/^\s*(-?\d+(?:\.\d+)?)\s*px\s*$/i', $value, $matches ) ) {
			return null;
		}

		return (int) round( (float) $matches[1] );
	}

	/**
	 * Measure a cell: the width it leaves its contents, and whether it sizes its own images.
	 *
	 * A percentage is a share of the cell holding it, in the cell's style or in the `width`
	 * attribute: the package's column renderer puts a column's percentage on the attribute,
	 * and the `core/column` override restores it on the package versions that strip it. A
	 * pixel width, in the style or in the attribute, is read as a width the renderer chose,
	 * capped at the containing cell: the engine resolves a block's width against the email, so
	 * a block nested in a column arrives claiming more room than the column has. A cell
	 * declaring neither is as wide as the cell holding it allows. Where the style and the
	 * attribute both carry a width the style wins, as it does in a browser.
	 *
	 * Only a percentage marks a cell as one that sizes its own images. That is what the
	 * package uses for the cells it lays a row out with, gallery and media-text included,
	 * and keeping to it leaves the single-block cells it wraps everything else in alone,
	 * whose width attribute carries the engine's own figure for the block.
	 *
	 * @param string           $style     Cell `style` attribute.
	 * @param string|bool|null $attribute Cell `width` attribute, as an attribute read returns it.
	 * @param int              $parent    Width in px the containing cell leaves, or the block's own.
	 * @return array{width:int,sizes:bool}
	 */
	private static function cell( string $style, string|bool|null $attribute, int $parent ): array {
		$sizes    = false;
		$width    = $parent;
		$declared = preg_match( '/(?<![\w-])width:\s*([^;]+)/i', $style, $matches ) ? trim( $matches[1] ) : null;
		$pixels   = self::pixels( $declared );
		$percent  = preg_match( '/(?<![\w-])width:\s*(\d+(?:\.\d+)?)\s*%/i', $style, $matches ) ? (float) $matches[1] : 0.0;
		if ( 0.0 === $percent && null === $pixels && is_string( $attribute ) && preg_match( '/^\s*(\d+(?:\.\d+)?)\s*%\s*$/', $attribute, $matches ) ) {
			// A percentage the style does not carry: the package writes a column's width onto
			// the attribute, where it means the same share of the cell holding it.
			$percent = (float) $matches[1];
		}
		if ( $percent > 0 ) {
			$sizes = true;
			// Round the share down, so a cell resolving to a fraction of a pixel stays inside it.
			$width = (int) floor( $parent * $percent / 100 );
		} else {
			if ( null === $pixels && is_string( $attribute ) ) {
				// The attribute arrives bare, `612`, or with the unit the package writes, `612px`.
				$pixels = self::pixels( $attribute ) ?? self::pixels( $attribute . 'px' );
			}
			if ( null !== $pixels ) {
				$width = $pixels;
			}
		}

		// Padding can take the whole cell, in which case there is no width to hand on and
		// nothing to size: writing the 1px floor onto an image would make it disappear.
		$content = min( $parent, $width ) - self::horizontal_padding( $style, $parent );

		return [
			'width' => (int) max( 0, $content ),
			'sizes' => $sizes && $content > 0,
		];
	}

	/**
	 * The padding a cell's style reserves on its left and right, in px.
	 *
	 * Reads the `padding` shorthand's horizontal positions and the `padding-left` and
	 * `padding-right` longhands. Where a side is declared more than once the last declaration
	 * wins, as it does in CSS, so a longhand only beats the shorthand when it comes after it.
	 * A `px` or `%` value resolves; anything else, a preset reference for instance, counts as
	 * nothing, which leaves the image at the full cell width.
	 *
	 * A percentage resolves against the containing block's width, which for these cells is
	 * the width the block is laid out in, so media-text's `padding: 0 8%` on a half-width
	 * text cell reserves 8% of the whole row on each side.
	 *
	 * The shorthand is split on whitespace, which reads the spellings the package writes,
	 * `padding: 8px` and `padding: 0 8%`. It is not a general CSS parser: the spaces inside a
	 * function value would split it, so `padding: 0 calc(8px + 1%)` reads as the four-value
	 * form and resolves to nothing.
	 *
	 * @param string $style Cell `style` attribute.
	 * @param int    $base  Width in px a percentage resolves against.
	 * @return int
	 */
	private static function horizontal_padding( string $style, int $base ): int {
		// `!important` changes which declaration wins between stylesheets, which is nothing
		// this inline style has to weigh; dropping it keeps it out of the value.
		$style = preg_replace( '/\s*!\s*important/i', '', $style ) ?? $style;
		$sides = [
			'left'  => 0,
			'right' => 0,
		];
		$at    = [
			'left'  => -1,
			'right' => -1,
		];

		if ( preg_match_all( '/(?<![\w-])padding:\s*([^;]+)/i', $style, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			$shorthand = end( $matches );
			$values    = preg_split( '/\s+/', trim( $shorthand[1][0] ), -1, PREG_SPLIT_NO_EMPTY );
			if ( is_array( $values ) && count( $values ) > 0 ) {
				// One value covers all four sides, two or three put the horizontal pair
				// second, and four spell every side out in clockwise order.
				$sides['right'] = self::length( $values[ min( 1, count( $values ) - 1 ) ], $base );
				$sides['left']  = 4 === count( $values ) ? self::length( $values[3], $base ) : $sides['right'];
				$at['left']     = $shorthand[0][1];
				$at['right']    = $shorthand[0][1];
			}
		}

		foreach ( array_keys( $sides ) as $side ) {
			if ( ! preg_match_all( '/(?<![\w-])padding-' . $side . ':\s*([^;]+)/i', $style, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
				continue;
			}
			$longhand = end( $matches );
			if ( $longhand[0][1] > $at[ $side ] ) {
				$sides[ $side ] = self::length( trim( $longhand[1][0] ), $base );
			}
		}

		return $sides['left'] + $sides['right'];
	}

	/**
	 * Resolve one style length to px.
	 *
	 * @param string $value Style value.
	 * @param int    $base  Width a percentage resolves against.
	 * @return int Length in px, or 0 for a value carrying no resolvable length.
	 */
	private static function length( string $value, int $base ): int {
		if ( preg_match( '/^\s*(\d+(?:\.\d+)?)\s*%\s*$/', $value, $percent ) ) {
			return (int) round( $base * (float) $percent[1] / 100 );
		}

		return (int) self::pixels( $value );
	}

	/**
	 * The width of the file an image is serving, where the markup says what it is.
	 *
	 * Its own width attribute comes first, and has to be a plain number: `width="100%"` says
	 * nothing about the file behind it. Failing that, WordPress names a resized file for its
	 * dimensions, so `photo-1024x683.jpg` is serving 1024px of image. The same suffix caveat
	 * as `source_ratio()` applies, and a cap read from a resized file name is the more
	 * cautious reading either way: the file is no wider than its name says.
	 *
	 * Failing both, an unsuffixed original names no size, so `$source_widths` is asked for
	 * the file at that `src`.
	 *
	 * @param \WP_HTML_Tag_Processor $processor     Processor positioned on an `img` tag.
	 * @param array                  $source_widths Map of image `src` to file width in px.
	 * @return int|null Source width in px, or null when nothing says.
	 */
	private static function source_width( \WP_HTML_Tag_Processor $processor, array $source_widths = [] ): ?int {
		$attribute = $processor->get_attribute( 'width' );
		$width     = null;
		if ( self::is_number( $attribute ) ) {
			$width = (int) (float) $attribute;
		} else {
			$suffix = self::suffix_dimensions( $processor->get_attribute( 'src' ) );
			if ( null !== $suffix ) {
				$width = (int) $suffix[0];
			} else {
				$width = (int) ( $source_widths[ (string) $processor->get_attribute( 'src' ) ] ?? 0 );
			}
		}

		return null !== $width && $width > 0 ? $width : null;
	}

	/**
	 * Map each image a block names to the width of the file it serves, for `size_cells()`.
	 *
	 * The one WordPress lookup in this class, kept apart so the walk stays testable on
	 * strings. Reads a gallery's inner image blocks, each at its own size slug, and keys
	 * the width by the URL WordPress serves for that size, which is the `src` the package
	 * writes. The package drops the `wp-image-{id}` class, so the URL is the join.
	 *
	 * @param array $parsed_block Parsed block.
	 * @return array<string,int> Map of image URL to width in px.
	 */
	public static function source_widths( array $parsed_block ): array {
		$images = [];
		foreach ( $parsed_block['innerBlocks'] ?? [] as $inner ) {
			if ( 'core/image' === ( $inner['blockName'] ?? '' ) && ! empty( $inner['attrs']['id'] ) ) {
				$images[] = [ (int) $inner['attrs']['id'], $inner['attrs']['sizeSlug'] ?? 'full' ];
			}
		}

		$widths = [];
		foreach ( $images as list( $id, $size ) ) {
			$source = wp_get_attachment_image_src( $id, (string) $size );
			if ( is_array( $source ) && ! empty( $source[0] ) && (int) $source[1] > 0 ) {
				$widths[ (string) $source[0] ] = (int) $source[1];
			}
		}

		return $widths;
	}

	/**
	 * Work out an image's source proportions.
	 *
	 * Its own dimension attributes come first. Failing those, a resized file's name carries
	 * the proportions of the file being served; a gallery image arrives with neither
	 * attribute, and that suffix is what lets it keep a height. Where neither says, the
	 * height is left to the client.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on an `img` tag.
	 * @return float|null Source width over source height, or null when neither source is usable.
	 */
	private static function source_ratio( \WP_HTML_Tag_Processor $processor ): ?float {
		$ratio = self::divide( $processor->get_attribute( 'width' ), $processor->get_attribute( 'height' ) );
		if ( null !== $ratio ) {
			return $ratio;
		}

		$suffix = self::suffix_dimensions( $processor->get_attribute( 'src' ) );
		if ( null === $suffix ) {
			return null;
		}

		return self::divide( $suffix[0], $suffix[1] );
	}

	/**
	 * The dimensions a resized file's name ends with.
	 *
	 * WordPress names a resized file for its dimensions, so `photo-1024x683.jpg` is serving
	 * 1024 by 683. A name can end that way without describing pixels, `plan-16x9.jpg` or
	 * `grid-4x3.png` for instance, and Outlook honors a `height` with no CSS to correct it,
	 * so a ratio read off a label arrives as a squashed image. Both numbers have to be at
	 * least 10, which every size WordPress registers clears and a label of that shape does not.
	 *
	 * The suffix also has to end the URL. A query string can resize or crop the bytes a CDN
	 * serves, as Photon's does, leaving the file name describing something else.
	 *
	 * @param string|bool|null $src Image `src`, as an attribute read returns it.
	 * @return array{0:string,1:string}|null Width and height, or null when the name gives none.
	 */
	private static function suffix_dimensions( string|bool|null $src ): ?array {
		if ( ! is_string( $src ) || ! preg_match( '/-(\d{2,})x(\d{2,})\.[a-z0-9]+$/i', $src, $matches ) ) {
			return null;
		}

		return [ $matches[1], $matches[2] ];
	}

	/**
	 * Divide two dimension values, guarding against the unusable ones.
	 *
	 * @param string|bool|null $width  Width value, as an attribute read returns it.
	 * @param string|bool|null $height Height value, as an attribute read returns it.
	 * @return float|null Width over height, or null when either is not a plain positive number.
	 */
	private static function divide( string|bool|null $width, string|bool|null $height ): ?float {
		// Both have to be plain numbers. A cast would read `100%` as 100 and `auto` as 0, and
		// the first of those yields a ratio that has nothing to do with the file.
		if ( ! self::is_number( $width ) || ! self::is_number( $height ) ) {
			return null;
		}

		$width  = (float) $width;
		$height = (float) $height;
		if ( $width <= 0 || $height <= 0 ) {
			return null;
		}

		return $width / $height;
	}

	/**
	 * Whether a dimension value is a plain number, as an HTML dimension attribute must be.
	 *
	 * @param mixed $value Attribute value.
	 * @return bool
	 */
	private static function is_number( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^\s*\d+(?:\.\d+)?\s*$/', $value );
	}

	/**
	 * Scale a height to a target width, keeping the source proportions.
	 *
	 * @param int        $width Target width in px.
	 * @param float|null $ratio Source width over source height.
	 * @return int|null Height in px, at least 1, or null when there is no usable ratio.
	 */
	private static function scaled_height( int $width, ?float $ratio ): ?int {
		if ( null === $ratio || $ratio <= 0 ) {
			return null;
		}

		return (int) max( 1, round( $width / $ratio ) );
	}
}
