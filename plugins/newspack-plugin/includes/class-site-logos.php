<?php
/**
 * The site's logos.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and prints the site's logos: the logo, an optional alt logo, and a reversed version of each for dark
 * backgrounds.
 *
 * The 'logo' slot is core's site logo, so themes and plugins that read the site logo still get the main one.
 */
final class Site_Logos {

	/**
	 * Option of each slot that core does not store.
	 */
	const OPTIONS = [
		'logo-reversed' => 'newspack_logo_reversed',
		'alt'           => 'newspack_logo_alt',
		'alt-reversed'  => 'newspack_logo_alt_reversed',
	];

	/**
	 * What each slot shows when it has no logo of its own, closest first.
	 */
	const FALLBACKS = [
		'logo'          => [ 'logo-reversed' ],
		'logo-reversed' => [ 'logo' ],
		'alt'           => [ 'logo' ],
		'alt-reversed'  => [ 'logo-reversed', 'alt', 'logo' ],
	];

	/**
	 * The other version of each slot's logo.
	 */
	const COUNTERPARTS = [
		'logo'          => 'logo-reversed',
		'logo-reversed' => 'logo',
		'alt'           => 'alt-reversed',
		'alt-reversed'  => 'alt',
	];

	/**
	 * Width of a logo without one, in pixels. Core's Site Logo block uses the same.
	 */
	const DEFAULT_WIDTH = 120;

	/**
	 * Classes of the two images of a logo that switches. The Site Logo block's stylesheet shows one of them.
	 */
	const LIGHT_CLASS = 'newspack-logo-light';
	const DARK_CLASS  = 'newspack-logo-dark';

	/**
	 * Handle WordPress gives the Site Logo block's stylesheet.
	 */
	const STYLE_HANDLE = 'newspack-site-logo-style';

	/**
	 * How many email renders are running, one inside another.
	 *
	 * @var int
	 */
	private static $email_renders = 0;

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		// Only for REST, as core does for the site logo: a setting in the 'general' group is cleared
		// when the General Settings screen is saved without it.
		\add_action( 'rest_api_init', [ __CLASS__, 'register_settings' ] );
		\add_action( 'delete_attachment', [ __CLASS__, 'forget_attachment' ] );
		\add_filter( 'render_block_core/site-logo', [ __CLASS__, 'switch_core_logo' ], 10, 2 );
		\add_filter( 'newspack_setup_wizard_settings', [ __CLASS__, 'add_wizard_settings' ] );
		\add_filter( 'newspack_setup_wizard_update_setting', [ __CLASS__, 'update_wizard_setting' ], 10, 3 );
		\add_action( 'woocommerce_email_editor_render_start', [ __CLASS__, 'start_email_render' ], 1 );
		\add_action( 'woocommerce_email_editor_render_end', [ __CLASS__, 'end_email_render' ] );
	}

	/**
	 * Register the logos as site settings, so the editor saves them under Site.
	 */
	public static function register_settings(): void {
		$labels = [
			'logo-reversed' => __( 'Logo, reversed', 'newspack-plugin' ),
			'alt'           => __( 'Alt logo', 'newspack-plugin' ),
			'alt-reversed'  => __( 'Alt logo, reversed', 'newspack-plugin' ),
		];
		foreach ( self::OPTIONS as $slot => $option ) {
			\register_setting(
				'general',
				$option,
				[
					'type'              => 'integer',
					'label'             => $labels[ $slot ],
					'sanitize_callback' => 'absint',
					'show_in_rest'      => true,
					'default'           => 0,
				]
			);
		}
	}

	/**
	 * The attachment ID in each slot, or 0.
	 *
	 * @return array<string,int>
	 */
	public static function get_ids(): array {
		$ids = [ 'logo' => (int) \get_theme_mod( 'custom_logo' ) ];
		foreach ( self::OPTIONS as $slot => $option ) {
			$ids[ $slot ] = (int) \get_option( $option, 0 );
		}

		/**
		 * Filters the site's logos, to show other ones on part of the site.
		 *
		 * @param array<string,int> $ids Attachment ID by slot: 'logo', 'logo-reversed', 'alt' and 'alt-reversed'.
		 */
		$filtered = (array) \apply_filters( 'newspack_site_logos', $ids );

		return array_map( 'intval', array_intersect_key( $filtered, $ids ) ) + array_fill_keys( array_keys( $ids ), 0 );
	}

	/**
	 * The logo a slot shows: its own, or the closest one that is set.
	 *
	 * @param string $slot Slot.
	 *
	 * @return int Attachment ID, or 0 when the site has no logo to show.
	 */
	public static function resolve( string $slot ): int {
		if ( ! isset( self::FALLBACKS[ $slot ] ) ) {
			$slot = 'logo';
		}
		$ids = self::get_ids();
		foreach ( array_merge( [ $slot ], self::FALLBACKS[ $slot ] ) as $candidate ) {
			if ( $ids[ $candidate ] ) {
				return $ids[ $candidate ];
			}
		}
		return 0;
	}

	/**
	 * The slot of a logo's other version.
	 *
	 * @param string $slot Slot.
	 *
	 * @return string
	 */
	public static function counterpart( string $slot ): string {
		return self::COUNTERPARTS[ $slot ] ?? self::COUNTERPARTS['logo'];
	}

	/**
	 * A logo's file, for the editor and the settings screen.
	 *
	 * @param int $id Attachment ID.
	 *
	 * @return array|null Null when there is no image.
	 */
	public static function get_image_data( int $id ): ?array {
		$image = $id ? \wp_get_attachment_image_src( $id, 'full' ) : false;
		if ( ! $image ) {
			return null;
		}
		return [
			'id'     => $id,
			'url'    => $image[0],
			'width'  => $image[1] ? (int) $image[1] : null,
			'height' => $image[2] ? (int) $image[2] : null,
			'alt'    => self::get_alt( $id ),
		];
	}

	/**
	 * The image markup of a slot's logo: one image, or two when it switches in dark mode.
	 *
	 * @param string $slot    Slot.
	 * @param int    $width   Width in pixels.
	 * @param bool   $switch_in_dark Whether to show the other version in dark mode.
	 *
	 * @return string Empty when the site has no logo to show.
	 */
	public static function get_images( string $slot, int $width = self::DEFAULT_WIDTH, bool $switch_in_dark = true ): string {
		$id   = self::resolve( $slot );
		$alt  = self::get_alt( $id );
		$dark = $switch_in_dark ? self::get_dark_image( $slot, $width, $alt ) : '';
		if ( '' === $dark ) {
			return self::get_image( $id, $width, [ 'alt' => $alt ] );
		}

		$light = self::get_image(
			$id,
			$width,
			[
				'alt'     => $alt,
				'class'   => self::LIGHT_CLASS,
				'loading' => 'lazy',
			]
		);
		return '' === $light ? '' : $light . $dark;
	}

	/**
	 * Print the reversed logo beside core's, for the stylesheet to switch to in dark mode.
	 *
	 * Headers that ship with the theme use core's block, so they work once a reversed logo is set.
	 *
	 * @param string $content Block markup.
	 * @param array  $block   Parsed block.
	 *
	 * @return string
	 */
	public static function switch_core_logo( $content, $block ) {
		if ( ! is_string( $content ) || ! preg_match( '/<img\b[^>]*>/i', $content, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $content;
		}

		[ $tag, $offset ] = $matches[0];

		$light = new \WP_HTML_Tag_Processor( $tag );
		$light->next_tag( 'img' );
		$dark = self::get_dark_image(
			'logo',
			(int) ( $block['attrs']['width'] ?? self::DEFAULT_WIDTH ),
			(string) $light->get_attribute( 'alt' )
		);
		if ( '' === $dark ) {
			return $content;
		}

		$light->add_class( self::LIGHT_CLASS );
		$light->set_attribute( 'loading', 'lazy' );
		$light->remove_attribute( 'fetchpriority' );

		return substr_replace( $content, $light->get_updated_html() . $dark, $offset, strlen( $tag ) );
	}

	/**
	 * The image a slot switches to in dark mode.
	 *
	 * Both images of a pair load lazily. The page is cached for every reader, so the server cannot know which of
	 * the two is hidden, and a hidden image is only left alone by the browser when it is lazy.
	 *
	 * @param string $slot  Slot.
	 * @param int    $width Width in pixels.
	 * @param string $alt   Alt text. Both images share one, so the logo keeps its name when it switches.
	 *
	 * @return string Empty when the logo does not switch.
	 */
	private static function get_dark_image( string $slot, int $width, string $alt ): string {
		if ( ! self::can_switch() ) {
			return '';
		}
		$id = self::resolve( self::counterpart( $slot ) );
		if ( $id === self::resolve( $slot ) ) {
			return '';
		}
		$image = self::get_image(
			$id,
			$width,
			[
				'alt'     => $alt,
				'class'   => self::DARK_CLASS,
				'loading' => 'lazy',
			]
		);
		if ( '' !== $image ) {
			\wp_enqueue_style( self::STYLE_HANDLE );
		}
		return $image;
	}

	/**
	 * Whether anything can switch here. Feeds and emails have no stylesheet to hide one of two logos, or to draw a switch.
	 *
	 * @return bool
	 */
	public static function can_switch(): bool {
		return ! self::$email_renders && ! \is_feed() && class_exists( __NAMESPACE__ . '\Dark_Mode' ) && Dark_Mode::is_enabled();
	}

	/**
	 * The image markup of one logo.
	 *
	 * @param int   $id    Attachment ID.
	 * @param int   $width Width in pixels.
	 * @param array $attr  Image attributes.
	 *
	 * @return string
	 */
	private static function get_image( int $id, int $width, array $attr ): string {
		if ( ! $id ) {
			return '';
		}
		// Core's class for the site logo. The newsletters plugin reads it to find that logo in an email.
		if ( (int) \get_theme_mod( 'custom_logo' ) === $id ) {
			$attr['class'] = trim( 'custom-logo ' . ( $attr['class'] ?? '' ) );
		}

		// Sized before the markup is made, so `sizes` matches the width too.
		$set_size = static function ( $image ) use ( $width ) {
			if ( $image && $width > 0 ) {
				$image[2] = $image[1] && $image[2] ? (int) round( $width * $image[2] / $image[1] ) : 0;
				$image[1] = $width;
			}
			return $image;
		};
		\add_filter( 'wp_get_attachment_image_src', $set_size, 99 );
		$html = \wp_get_attachment_image(
			$id,
			'full',
			false,
			$attr + [
				'class'   => '',
				'loading' => false,
			]
		);
		\remove_filter( 'wp_get_attachment_image_src', $set_size, 99 );

		return $html;
	}

	/**
	 * A logo's alt text, or the site's name.
	 *
	 * @param int $id Attachment ID.
	 *
	 * @return string
	 */
	public static function get_alt( int $id ): string {
		$alt = trim( (string) \get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		return '' === $alt ? \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES ) : $alt;
	}

	/**
	 * Clear the slots that held a deleted attachment. Core does this for the site logo.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function forget_attachment( $id ): void {
		foreach ( self::OPTIONS as $option ) {
			if ( (int) \get_option( $option, 0 ) === (int) $id ) {
				\delete_option( $option );
			}
		}
	}

	/**
	 * Add the logos to the data of Newspack > Settings > Theme and Brand.
	 *
	 * @param array $settings The settings.
	 *
	 * @return array
	 */
	public static function add_wizard_settings( $settings ) {
		foreach ( self::OPTIONS as $option ) {
			$settings[ $option ] = self::get_image_data( (int) \get_option( $option, 0 ) );
		}
		// A logo set in the editor is saved in core's option only, so the stored theme mod can be older.
		if ( \wp_is_block_theme() ) {
			$settings['custom_logo'] = self::get_image_data( (int) \get_theme_mod( 'custom_logo' ) );
		}
		return $settings;
	}

	/**
	 * Save a logo from Theme and Brand.
	 *
	 * @param bool   $handled Whether another callback saved the setting.
	 * @param string $key     The setting's key.
	 * @param mixed  $value   The setting's value.
	 *
	 * @return bool
	 */
	public static function update_wizard_setting( $handled, $key, $value ) {
		if ( ! in_array( $key, self::OPTIONS, true ) ) {
			return $handled;
		}
		$id = \absint( is_array( $value ) ? ( $value['id'] ?? 0 ) : $value );
		if ( $id ) {
			\update_option( $key, $id );
		} else {
			\delete_option( $key );
		}
		return true;
	}

	/**
	 * Note that an email is being rendered.
	 */
	public static function start_email_render(): void {
		++self::$email_renders;
	}

	/**
	 * Note that an email is done.
	 */
	public static function end_email_render(): void {
		self::$email_renders = max( 0, self::$email_renders - 1 );
	}
}
Site_Logos::init();
