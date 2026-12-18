<?php
/**
 * Class TestSiteLogos
 *
 * @package Newspack_Multibranded_Site
 */

use Newspack_Multibranded_Site\Meta\Logo;
use Newspack_Multibranded_Site\Meta\Logo_Alt;
use Newspack_Multibranded_Site\Meta\Logo_Alt_Reversed;
use Newspack_Multibranded_Site\Meta\Logo_Reversed;
use Newspack_Multibranded_Site\Taxonomy;

/**
 * A brand's logos in place of the main site's.
 */
class TestSiteLogos extends WP_UnitTestCase {

	const MAIN = [
		'logo'          => 1,
		'logo-reversed' => 2,
		'alt'           => 3,
		'alt-reversed'  => 4,
	];

	/**
	 * Open the page of a new brand.
	 *
	 * @param int[] $logos Attachment IDs keyed by meta class.
	 * @return WP_Term
	 */
	private function go_to_brand( $logos ) {
		$brand = $this->factory->term->create_and_get( [ 'taxonomy' => Taxonomy::SLUG ] );
		foreach ( $logos as $meta => $id ) {
			update_term_meta( $brand->term_id, $meta::get_key(), $id );
		}
		$this->go_to( get_term_link( $brand ) );
		return $brand;
	}

	/**
	 * The main site keeps its logos, and so does a brand without any.
	 */
	public function test_main_logos_without_brand_logos() {
		$this->go_to( home_url( '/' ) );
		$this->assertSame( self::MAIN, apply_filters( 'newspack_site_logos', self::MAIN ) );

		$this->go_to_brand( [] );
		$this->assertSame( self::MAIN, apply_filters( 'newspack_site_logos', self::MAIN ) );
		$this->assertFalse( get_theme_mod( 'custom_logo' ) );
	}

	/**
	 * A brand's logos replace all of the site's. The empty ones stay empty, so none of the site's shows.
	 */
	public function test_brand_logos_replace_the_whole_set() {
		$this->go_to_brand(
			[
				Logo::class     => 11,
				Logo_Alt::class => 13,
			]
		);
		$this->assertSame(
			[
				'logo'          => 11,
				'logo-reversed' => 0,
				'alt'           => 13,
				'alt-reversed'  => 0,
			],
			apply_filters( 'newspack_site_logos', self::MAIN )
		);
	}

	/**
	 * Core's site logo shows another of the brand's logos when the brand has no main one.
	 */
	public function test_core_logo_falls_back_within_the_brand() {
		$this->go_to_brand( [ Logo_Reversed::class => 12 ] );
		$this->assertSame( 12, get_theme_mod( 'custom_logo' ) );

		$this->go_to_brand(
			[
				Logo_Alt::class          => 13,
				Logo_Alt_Reversed::class => 14,
			]
		);
		$this->assertSame( 13, get_theme_mod( 'custom_logo' ) );
		$this->assertSame(
			[
				'logo'          => 13,
				'logo-reversed' => 14,
				'alt'           => 13,
				'alt-reversed'  => 14,
			],
			apply_filters( 'newspack_site_logos', self::MAIN )
		);
	}

	/**
	 * A deleted image leaves no logo behind.
	 */
	public function test_deleted_attachment_is_forgotten() {
		$image = $this->factory->attachment->create();
		$brand = $this->go_to_brand(
			[
				Logo::class          => 11,
				Logo_Reversed::class => $image,
			]
		);
		wp_delete_attachment( $image, true );

		$this->assertSame( '', get_term_meta( $brand->term_id, Logo_Reversed::get_key(), true ) );
		$this->assertEquals( 11, get_term_meta( $brand->term_id, Logo::get_key(), true ) );
	}
}
