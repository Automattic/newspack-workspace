<?php
/**
 * Newspack Multibranded site taxonomy.
 *
 * @package Newspack
 */

namespace Newspack_Multibranded_Site\Customizations;

use Newspack_Multibranded_Site\Meta\Logo as Logo_Meta;
use Newspack_Multibranded_Site\Meta\Logo_Alt;
use Newspack_Multibranded_Site\Meta\Logo_Alt_Reversed;
use Newspack_Multibranded_Site\Meta\Logo_Reversed;
use Newspack_Multibranded_Site\Taxonomy;

/**
 * Class to handle the Logo Customization
 */
class Logo {

	/**
	 * Initializes
	 */
	public static function init() {
		add_filter( 'theme_mod_custom_logo', [ __CLASS__, 'filter_logo' ] );
		add_filter( 'get_custom_logo', [ __CLASS__, 'get_custom_logo' ] );
		add_filter( 'newspack_site_logos', [ __CLASS__, 'filter_site_logos' ] );
		add_action( 'delete_attachment', [ __CLASS__, 'forget_attachment' ] );
	}

	/**
	 * The meta class of each of newspack-plugin's logo slots.
	 *
	 * @return string[]
	 */
	private static function get_metas() {
		return [
			'logo'          => Logo_Meta::class,
			'logo-reversed' => Logo_Reversed::class,
			'alt'           => Logo_Alt::class,
			'alt-reversed'  => Logo_Alt_Reversed::class,
		];
	}

	/**
	 * A brand's own logos.
	 *
	 * @param \WP_Term $brand Brand.
	 * @return int[] Attachment ID, or 0, by slot. Empty when the brand has no logo at all.
	 */
	public static function get_brand_logos( $brand ) {
		$ids = [];
		foreach ( self::get_metas() as $slot => $meta ) {
			$ids[ $slot ] = absint( get_term_meta( $brand->term_id, $meta::get_key(), true ) );
		}
		if ( ! array_filter( $ids ) ) {
			return [];
		}
		// The main pair never falls back to the alt one, so a brand with only an alt logo would show none.
		if ( ! $ids['logo'] && ! $ids['logo-reversed'] ) {
			$ids['logo']          = $ids['alt'];
			$ids['logo-reversed'] = $ids['alt-reversed'];
		}
		return $ids;
	}

	/**
	 * Replaces the site's logos with the brand's, so an empty slot falls back to another of the brand's own.
	 *
	 * @param int[] $ids Attachment IDs by slot.
	 * @return int[]
	 */
	public static function filter_site_logos( $ids ) {
		$brand = Taxonomy::get_current();
		$own   = $brand ? self::get_brand_logos( $brand ) : [];
		return $own ? $own : $ids;
	}

	/**
	 * Clears the brand logos that held a deleted attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function forget_attachment( $attachment_id ) {
		foreach ( self::get_metas() as $meta ) {
			delete_metadata( 'term', 0, $meta::get_key(), $attachment_id, true );
		}
	}

	/**
	 * Filters the logo
	 *
	 * @param int $logo_id The logo ID.
	 * @return int
	 */
	public static function filter_logo( $logo_id ) {
		$brand = Taxonomy::get_current();
		if ( ! $brand ) {
			return $logo_id;
		}
		$custom_logo = get_term_meta( $brand->term_id, Logo_Meta::get_key(), true );
		if ( $custom_logo ) {
			return $custom_logo;
		}
		$own = self::get_brand_logos( $brand );
		if ( $own ) {
			return $own['logo'] ? $own['logo'] : $own['logo-reversed'];
		}
		return $logo_id;
	}

	/**
	 * Filters the html output of the custom logo
	 *
	 * @param string $html The custom logo html.
	 * @return string
	 */
	public static function get_custom_logo( $html ) {
		$brand = Taxonomy::get_current();
		if ( ! $brand ) {
			return $html;
		}

		$html = preg_replace( '|href="[^"]+"|', 'href="' . get_term_link( $brand ) . '"', $html );

		return $html;
	}
}
