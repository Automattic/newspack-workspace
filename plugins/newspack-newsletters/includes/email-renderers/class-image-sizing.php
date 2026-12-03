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
	 * A cell qualifies when its `style` declares a percentage width, and every image up to
	 * that cell's closing tag takes the width the cell leaves. An image sitting straight in a
	 * cell that declares no percentage width is left alone, so an image only ever takes a
	 * width from a cell that sizes it. The image's height follows its own dimension attributes
	 * where it carries them, and is left to the client where it does not.
	 *
	 * Cells nest: a gallery dropped into a media-text column is a table of cells inside that
	 * column's cell, and the package wraps each block in a cell of its own besides. A cell is
	 * never wider than the one holding it, and a percentage is a share of it, so the open
	 * cells are kept as a stack and each one's width is measured against the one above it.
	 * Resolving every percentage against the whole block instead sizes a nested gallery to
	 * the row, several times the column it sits in.
	 *
	 * An image is never widened: where its source's own width is known, that caps the width
	 * written on, so a small image stays small inside a wide cell.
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
		$open      = [];
		while ( $processor->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
			$tag = $processor->get_tag();

			if ( 'TD' === $tag || 'TH' === $tag ) {
				if ( $processor->is_tag_closer() ) {
					array_pop( $open );
					continue;
				}
				$parent = [] === $open ? $layout_width : end( $open )['width'];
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

			$source = self::source_width( $processor );
			$width  = null === $source ? $cell['width'] : min( $cell['width'], $source );
			$height = self::scaled_height( $width, self::source_ratio( $processor ) );
			$processor->set_attribute( 'width', (string) $width );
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
	 * that width, so they come off here.
	 *
	 * The editor writes spacing a theme offers as a preset reference, `var:preset|spacing|50`,
	 * which carries no pixel number of its own. Pass the email theme's variable values and
	 * those resolve to the px the email is laid out with; without them a preset counts as
	 * nothing, leaving the images as wide as the cell they pad.
	 *
	 * @param array $parsed_block Parsed block, as the engine hands it to a renderer.
	 * @param int   $fallback     Width in px to fall back on when the engine resolved none.
	 * @param array $variables    Map of CSS variable names to values, for preset references.
	 * @return int
	 */
	public static function block_width( array $parsed_block, int $fallback, array $variables = [] ): int {
		$width = self::pixels( $parsed_block['email_attrs']['width'] ?? null );
		if ( null === $width ) {
			$width = $fallback;
		}

		$padding = $parsed_block['attrs']['style']['spacing']['padding'] ?? null;
		$border  = $parsed_block['attrs']['style']['border'] ?? null;
		foreach ( [ 'left', 'right' ] as $side ) {
			if ( is_array( $padding ) ) {
				$width -= (int) self::pixels( self::resolved( $padding[ $side ] ?? null, $variables ) );
			}
			if ( is_array( $border ) ) {
				$side_border = is_array( $border[ $side ] ?? null ) ? ( $border[ $side ]['width'] ?? null ) : null;
				$width      -= (int) self::pixels( self::resolved( $side_border ?? $border['width'] ?? null, $variables ) );
			}
		}

		return (int) max( 1, $width );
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
	 * Measure a cell: the width it leaves its contents, and whether it sizes its own images.
	 *
	 * A percentage in the cell's style is a share of the cell holding it. A pixel width, in
	 * the style or in the `width` attribute the package writes there, is read as a width the
	 * renderer chose, capped at the containing cell: the engine resolves a block's width
	 * against the email, so a block nested in a column arrives claiming more room than the
	 * column has. A cell declaring neither is as wide as the cell holding it allows.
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
		$sizes   = false;
		$width   = $parent;
		$percent = preg_match( '/(?<![\w-])width:\s*(\d+(?:\.\d+)?)\s*%/i', $style, $matches ) ? (float) $matches[1] : 0.0;
		if ( $percent > 0 ) {
			$sizes = true;
			// Round the share down, so a cell resolving to a fraction of a pixel stays inside it.
			$width = (int) floor( $parent * $percent / 100 );
		} else {
			$pixels = self::pixels( preg_match( '/(?<![\w-])width:\s*([^;]+)/i', $style, $matches ) ? trim( $matches[1] ) : null );
			if ( null === $pixels && is_string( $attribute ) ) {
				// The attribute arrives bare, `612`, or with the unit the package writes, `612px`.
				$pixels = self::pixels( $attribute ) ?? self::pixels( $attribute . 'px' );
			}
			if ( null !== $pixels ) {
				$width = $pixels;
			}
		}

		return [
			'width' => (int) max( 1, min( $parent, $width ) - self::horizontal_padding( $style, $parent ) ),
			'sizes' => $sizes,
		];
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
	 * The width of the file an image is serving, where the markup says what it is.
	 *
	 * Its own width attribute comes first, and has to be a plain number: `width="100%"` says
	 * nothing about the file behind it. Failing that, WordPress names a resized file for its
	 * dimensions, so `photo-1024x683.jpg` is serving 1024px of image. The same suffix caveat
	 * as `source_ratio()` applies, and a cap read from a resized file name is the more
	 * cautious reading either way: the file is no wider than its name says.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on an `img` tag.
	 * @return int|null Source width in px, or null when the markup does not say.
	 */
	private static function source_width( \WP_HTML_Tag_Processor $processor ): ?int {
		$attribute = $processor->get_attribute( 'width' );
		$src       = $processor->get_attribute( 'src' );
		if ( is_string( $attribute ) && preg_match( '/^\s*(\d+)\s*$/', $attribute, $matches ) ) {
			$width = (int) $matches[1];
		} elseif ( is_string( $src ) && preg_match( '/-(\d+)x\d+\.[a-z0-9]+$/i', $src, $matches ) ) {
			$width = (int) $matches[1];
		} else {
			return null;
		}

		return $width > 0 ? $width : null;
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
