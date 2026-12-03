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
 * media-text images, which arrived at 1024px and 1200px inside cells a third and a half
 * that wide.
 *
 * The width each image should take is already declared on its own cell, as a percentage of
 * the block's layout width plus the cell's padding. Reading it back from the cell keeps this
 * pass clear of the package's column arithmetic and padding constants, so a change to either
 * upstream carries through on its own.
 *
 * Pure string work, with no WordPress lookups, so it is testable on fixture strings.
 */
final class Image_Sizing {

	/**
	 * Size every image to the cell that holds it.
	 *
	 * A cell qualifies when its `style` declares a percentage width. The image's height
	 * follows its own dimension attributes when it carries them, and is left to the client
	 * when it does not.
	 *
	 * @param string $html         Rendered block HTML.
	 * @param int    $layout_width Width in px the block was laid out in.
	 * @return string
	 */
	public static function size_cells( string $html, int $layout_width ): string {
		if ( $layout_width < 1 || false === strpos( $html, '<img' ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$available = null;
		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();

			if ( 'TD' === $tag || 'TH' === $tag ) {
				$available = self::cell_content_width( (string) $processor->get_attribute( 'style' ), $layout_width );
				continue;
			}

			if ( 'IMG' !== $tag || null === $available ) {
				continue;
			}

			$height = self::scaled_height( $available, self::source_ratio( $processor ) );
			$processor->set_attribute( 'width', (string) $available );
			if ( null !== $height ) {
				$processor->set_attribute( 'height', (string) $height );
			}
			$available = null;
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

		$padding = 0;
		if ( preg_match( '/(?<![\w-])padding:\s*(\d+(?:\.\d+)?)\s*px/i', $style, $matches ) ) {
			$padding = (int) round( (float) $matches[1] );
		}

		return (int) max( 1, floor( $layout_width * $percent / 100 ) - ( 2 * $padding ) );
	}

	/**
	 * Work out an image's source proportions.
	 *
	 * Its own dimension attributes come first. Failing those, WordPress names a resized file
	 * for its dimensions, so `photo-1024x683.jpg` carries the proportions of the file being
	 * served. A gallery image arrives with neither attribute, and that suffix is what lets it
	 * keep a height.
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
		if ( ! is_string( $src ) || ! preg_match( '/-(\d+)x(\d+)\.[a-z0-9]+(?:\?|#|$)/i', $src, $matches ) ) {
			return null;
		}

		return self::divide( $matches[1], $matches[2] );
	}

	/**
	 * Divide two dimension values, guarding against the unusable ones.
	 *
	 * @param mixed $width  Width value.
	 * @param mixed $height Height value.
	 * @return float|null Width over height, or null when either is not a positive number.
	 */
	private static function divide( $width, $height ): ?float {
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
