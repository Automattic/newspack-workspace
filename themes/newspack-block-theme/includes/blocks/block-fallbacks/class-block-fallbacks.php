<?php
/**
 * Stand-ins for plugin blocks the theme's markup uses.
 *
 * @package Newspack_Block_Theme
 */

namespace Newspack_Block_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Registers stand-in blocks for plugin blocks used in the theme's templates, template
 * parts and patterns, when the plugin that provides them isn't active.
 *
 * Without the plugin, the editor shows those blocks as unsupported. A stand-in takes the
 * same name, so the editor and the front end treat it as a known block, and declares the
 * same attributes, so a template saved without the plugin keeps them byte for byte and
 * the real block picks them up once the plugin is activated.
 */
final class Block_Fallbacks {
	const SCRIPT_HANDLE = 'newspack-block-theme-block-fallbacks';

	/**
	 * Initializer.
	 */
	public static function init() {
		// After plugins register the real blocks at the default priority, and before block supports add their attributes at 22.
		\add_action( 'init', [ __CLASS__, 'register_blocks' ], 20 );
	}

	/**
	 * The stand-ins, keyed by block name.
	 *
	 * Each entry takes `title`, `description`, `attributes` and `supports`, which must match the real
	 * block's so its attributes survive an editor save, and an optional `render` callback
	 * with the signature of a block render callback. Without one, the block renders nothing.
	 *
	 * @return array[] Stand-in definitions, keyed by block name.
	 */
	public static function get_fallbacks() {
		$fallbacks = [
			'newspack-ads/ad-slot' => [
				'title'       => __( 'Ad Slot', 'newspack-block-theme' ),
				'description' => __( 'Shows an ad in this spot when Newspack Ads is active.', 'newspack-block-theme' ),
				'attributes'  => [
					'placement' => [
						'type'    => 'string',
						'default' => '',
					],
				],
				'supports'    => [
					'html'       => false,
					'visibility' => false,
					'spacing'    => [
						'padding' => true,
						'margin'  => true,
					],
				],
			],
		];

		/**
		 * Filters the stand-in blocks registered when their plugin isn't active.
		 *
		 * @param array[] $fallbacks Stand-in definitions, keyed by block name.
		 */
		return \apply_filters( 'newspack_block_theme_block_fallbacks', $fallbacks );
	}

	/**
	 * Register a stand-in for each block that isn't registered yet.
	 *
	 * @return string[] Names of the stand-ins registered.
	 */
	public static function register_blocks() {
		$registry   = \WP_Block_Type_Registry::get_instance();
		$registered = [];

		foreach ( self::get_fallbacks() as $name => $fallback ) {
			if ( $registry->is_registered( $name ) ) {
				continue;
			}

			$block_type = \register_block_type(
				$name,
				[
					'api_version'           => 3,
					'title'                 => $fallback['title'] ?? $name,
					'description'           => $fallback['description'] ?? '',
					'category'              => 'widgets',
					'attributes'            => $fallback['attributes'] ?? [],
					'supports'              => array_merge(
						$fallback['supports'] ?? [],
						[
							'inserter' => false,
							'reusable' => false,
						]
					),
					'editor_script_handles' => [ self::SCRIPT_HANDLE ],
					'render_callback'       => $fallback['render'] ?? '__return_empty_string',
				]
			);

			if ( $block_type ) {
				$registered[] = $name;
			}
		}

		if ( $registered ) {
			self::register_script( $registered );
		}

		return $registered;
	}

	/**
	 * Register the editor script that gives the stand-ins an empty editor view.
	 *
	 * @param string[] $names Names of the stand-ins registered.
	 */
	private static function register_script( $names ) {
		$asset_file = \get_theme_file_path( 'dist/block-fallbacks-editor.asset.php' );
		$asset      = is_readable( $asset_file ) ? require $asset_file : [
			'dependencies' => [ 'wp-blocks' ],
			'version'      => NEWSPACK_BLOCK_THEME_VERSION,
		];

		\wp_register_script(
			self::SCRIPT_HANDLE,
			\get_theme_file_uri( 'dist/block-fallbacks-editor.js' ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		\wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'var newspackBlockThemeBlockFallbacks = ' . \wp_json_encode( array_values( $names ) ) . ';',
			'before'
		);
	}
}
Block_Fallbacks::init();
