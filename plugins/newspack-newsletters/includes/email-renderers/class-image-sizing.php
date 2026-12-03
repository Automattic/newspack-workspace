<?php
/**
 * Pixel width and height attributes for the images in a rendered email.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers;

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
 * Pure string work, with no WordPress lookups, so it is testable on fixture strings.
 */
final class Image_Sizing {

	/**
	 * Size every image to the cell that holds it.
	 *
	 * A cell qualifies when its `style` declares a percentage width, and every image up to
	 * that cell's closing tag takes the width the cell leaves. A cell that declares no
	 * percentage width, and the end of a cell, both clear the pending width, so an image
	 * only ever takes a width from a cell that sizes it. The image's height follows its own
	 * dimension attributes where it carries them, and is left to the client where it does not.
	 *
	 * @param string $html         Rendered block HTML.
	 * @param int    $layout_width Width in px the block was laid out in.
	 * @return string
	 */
	public static function size_cells( string $html, int $layout_width ): string {
		if ( $layout_width < 1 || false === stripos( $html, '<img' ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$available = null;
		while ( $processor->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
			$tag = $processor->get_tag();

			if ( 'TD' === $tag || 'TH' === $tag ) {
				$available = null;
				if ( ! $processor->is_tag_closer() ) {
					$available = self::cell_content_width( (string) $processor->get_attribute( 'style' ), $layout_width );
				}
				continue;
			}

			if ( 'IMG' !== $tag || null === $available || $processor->is_tag_closer() ) {
				continue;
			}

			$height = self::scaled_height( $available, self::source_ratio( $processor ) );
			$processor->set_attribute( 'width', (string) $available );
			if ( null !== $height ) {
				$processor->set_attribute( 'height', (string) $height );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * The px width a block's own contents are laid out in.
	 *
	 * The engine resolves a width for every block instance and stores it on the parsed block,
	 * so a block nested in a column carries that column's width. The package's own image
	 * renderer reads the same key. The block's own horizontal padding and border sit inside
	 * that width, so they come off here; a value written as a preset reference carries no
	 * pixel number and is skipped.
	 *
	 * @param array $parsed_block Parsed block, as the engine hands it to a renderer.
	 * @param int   $fallback     Width in px to fall back on when the engine resolved none.
	 * @return int
	 */
	public static function block_width( array $parsed_block, int $fallback ): int {
		$width = self::pixels( $parsed_block['email_attrs']['width'] ?? null );
		if ( null === $width ) {
			$width = $fallback;
		}

		$padding = $parsed_block['attrs']['style']['spacing']['padding'] ?? null;
		$border  = $parsed_block['attrs']['style']['border'] ?? null;
		foreach ( [ 'left', 'right' ] as $side ) {
			if ( is_array( $padding ) ) {
				$width -= (int) self::pixels( $padding[ $side ] ?? null );
			}
			if ( is_array( $border ) ) {
				$side_border = is_array( $border[ $side ] ?? null ) ? ( $border[ $side ]['width'] ?? null ) : null;
				$width      -= (int) self::pixels( $side_border ?? $border['width'] ?? null );
			}
		}

		return (int) max( 1, $width );
	}

	/**
	 * Read a pixel length.
	 *
	 * @param mixed $value Style value.
	 * @return int|null Length in px, or null when the value does not carry one.
	 */
	private static function pixels( $value ): ?int {
		if ( ! is_string( $value ) || ! preg_match( '/^\s*(\d+(?:\.\d+)?)\s*px\s*$/', $value, $matches ) ) {
			return null;
		}

		return (int) round( (float) $matches[1] );
	}

	/**
	 * The width available to a cell's contents, from the cell's own declared style.
	 *
	 * @param string $style        Cell `style` attribute.
	 * @param int    $layout_width Width in px the block was laid out in.
	 * @return int|null Width in px, at least 1, or null when the style declares no percentage width.
	 */
	private static function cell_content_width( string $style, int $layout_width ): ?int {
		if ( ! preg_match( '/(?<![\w-])width:\s*(\d+(?:\.\d+)?)\s*%/i', $style, $width ) ) {
			return null;
		}

		$percent = (float) $width[1];
		if ( $percent <= 0 ) {
			return null;
		}

		// Round the share down, so a cell resolving to a fraction of a pixel stays inside it.
		$cell = (int) floor( $layout_width * $percent / 100 );

		return (int) max( 1, $cell - self::horizontal_padding( $style, $layout_width ) );
	}

	/**
	 * The padding a cell's style reserves on its left and right, in px.
	 *
	 * Reads the `padding` shorthand's horizontal positions and the `padding-left` and
	 * `padding-right` longhands, which win where both appear. A `px` or `%` value resolves;
	 * anything else, a preset reference for instance, counts as nothing, which leaves the
	 * image at the full cell width.
	 *
	 * A percentage resolves against the containing block's width, which for these cells is
	 * the width the block is laid out in, so media-text's `padding: 0 8%` on a half-width
	 * text cell reserves 8% of the whole row on each side.
	 *
	 * @param string $style Cell `style` attribute.
	 * @param int    $base  Width in px a percentage resolves against.
	 * @return int
	 */
	private static function horizontal_padding( string $style, int $base ): int {
		$sides = [
			'left'  => 0,
			'right' => 0,
		];

		if ( preg_match( '/(?<![\w-])padding:\s*([^;]+)/i', $style, $shorthand ) ) {
			$values = preg_split( '/\s+/', trim( $shorthand[1] ), -1, PREG_SPLIT_NO_EMPTY );
			if ( is_array( $values ) && count( $values ) > 0 ) {
				// One value covers all four sides, two or three put the horizontal pair
				// second, and four spell every side out in clockwise order.
				$sides['right'] = self::length( $values[ min( 1, count( $values ) - 1 ) ], $base );
				$sides['left']  = 4 === count( $values ) ? self::length( $values[3], $base ) : $sides['right'];
			}
		}

		foreach ( array_keys( $sides ) as $side ) {
			if ( preg_match( '/(?<![\w-])padding-' . $side . ':\s*([^;]+)/i', $style, $longhand ) ) {
				$sides[ $side ] = self::length( trim( $longhand[1] ), $base );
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
	 * Work out an image's source proportions.
	 *
	 * Its own dimension attributes come first. Failing those, WordPress names a resized file
	 * for its dimensions, so `photo-1024x683.jpg` carries the proportions of the file being
	 * served. A gallery image arrives with neither attribute, and that suffix is what lets it
	 * keep a height.
	 *
	 * The suffix has to end the URL. A query string can resize or crop the bytes a CDN
	 * serves, as Photon's does, leaving the file name describing something else; Outlook
	 * honors the `height` attribute with no CSS to correct it, so a wrong ratio would arrive
	 * as a squashed image. Returning nothing there leaves the height to the client.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on an `img` tag.
	 * @return float|null Source width over source height, or null when neither source is usable.
	 */
	private static function source_ratio( \WP_HTML_Tag_Processor $processor ): ?float {
		$ratio = self::divide( $processor->get_attribute( 'width' ), $processor->get_attribute( 'height' ) );
		if ( null !== $ratio ) {
			return $ratio;
		}

		$src = $processor->get_attribute( 'src' );
		if ( ! is_string( $src ) || ! preg_match( '/-(\d+)x(\d+)\.[a-z0-9]+$/i', $src, $matches ) ) {
			return null;
		}

		return self::divide( $matches[1], $matches[2] );
	}

	/**
	 * Divide two dimension values, guarding against the unusable ones.
	 *
	 * @param string|bool|null $width  Width value, as an attribute read returns it.
	 * @param string|bool|null $height Height value, as an attribute read returns it.
	 * @return float|null Width over height, or null when either is not a positive number.
	 */
	private static function divide( string|bool|null $width, string|bool|null $height ): ?float {
		if ( ! is_string( $width ) || ! is_string( $height ) ) {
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
