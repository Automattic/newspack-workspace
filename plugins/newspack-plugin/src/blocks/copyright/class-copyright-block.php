<?php
/**
 * Copyright block.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Copyright;

defined( 'ABSPATH' ) || exit;

/**
 * Copyright_Block Class
 */
final class Copyright_Block {

	/**
	 * Block name.
	 */
	public const BLOCK_NAME = 'newspack/copyright';

	/**
	 * Initializes the block.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_block' ] );
	}

	/**
	 * Register the Copyright block.
	 *
	 * @return void
	 */
	public static function register_block() {
		register_block_type_from_metadata(
			__DIR__ . '/block.json',
			[
				'render_callback' => [ __CLASS__, 'render_block' ],
			]
		);
	}

	/**
	 * Allowed HTML for prefix and suffix fields (links only).
	 */
	public const ALLOWED_HTML = [
		'a' => [
			'href'   => true,
			'class'  => true,
			'target' => true,
			'rel'    => true,
		],
	];

	/**
	 * Block render callback.
	 *
	 * @param array $attributes The block attributes.
	 *
	 * @return string The block HTML.
	 */
	public static function render_block( array $attributes ) {
		$prefix      = $attributes['prefix'] ?? '';
		$suffix      = $attributes['suffix'] ?? '';
		$year        = wp_date( 'Y' );
		$block_class = wp_get_block_default_classname( self::BLOCK_NAME );

		$inner = '';

		if ( '' !== $prefix ) {
			$inner .= sprintf(
				'<span class="%s__prefix">%s</span>',
				$block_class,
				wp_kses( $prefix, self::ALLOWED_HTML )
			);
		}

		$inner .= sprintf(
			'<span class="%s__year">%s</span>',
			$block_class,
			esc_html( $year )
		);

		$site_title = ! empty( $attributes['showSiteTitle'] ) ? esc_html( get_bloginfo( 'name' ) ) : '';
		if ( '' !== $site_title ) {
			if ( $attributes['linkSiteTitle'] ?? true ) {
				// Multibranded Site filters this to the current brand's page.
				$site_url = apply_filters( 'newspack_site_title_url', home_url( '/' ) );
				if ( ! is_string( $site_url ) || '' === $site_url ) {
					// A brand's term link can be a WP_Error.
					$site_url = home_url( '/' );
				}
				$site_title = sprintf( '<a href="%s" rel="home">%s</a>', esc_url( $site_url ), $site_title );
			}
			$inner .= sprintf(
				' <span class="%s__site-title">%s</span>',
				$block_class,
				$site_title
			);
		}

		if ( '' !== $suffix ) {
			$separator = preg_match( '/^[,.;:!?)]/u', wp_strip_all_tags( $suffix ) ) ? '' : ' ';
			$inner    .= sprintf(
				'%s<span class="%s__suffix">%s</span>',
				$separator,
				$block_class,
				wp_kses( $suffix, self::ALLOWED_HTML )
			);
		}

		$wrapper_attributes = get_block_wrapper_attributes();

		return sprintf(
			'<div %1$s>%2$s</div>',
			$wrapper_attributes,
			$inner
		);
	}
}

Copyright_Block::init();
