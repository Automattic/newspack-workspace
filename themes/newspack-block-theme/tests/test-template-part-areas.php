<?php
/**
 * Template part area tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Core;
use Newspack_Block_Theme\WooCommerce;

/**
 * Tests the theme's template part areas and the migration of saved parts into them.
 */
class Test_Template_Part_Areas extends WP_UnitTestCase {
	/**
	 * Saves a template part for the active theme.
	 *
	 * @param string $slug Slug.
	 * @param string $area Area.
	 * @return int Post ID.
	 */
	private function make_part( $slug, $area ) {
		$id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template_part',
				'post_name'    => $slug,
				'post_title'   => $slug,
				'post_content' => '<!-- wp:paragraph --><p>Part</p><!-- /wp:paragraph -->',
			]
		);
		wp_set_post_terms( $id, get_stylesheet(), 'wp_theme' );
		wp_set_post_terms( $id, $area, 'wp_template_part_area' );
		return $id;
	}

	/**
	 * Area of a saved part.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private function area_of( $id ) {
		return wp_get_post_terms( $id, 'wp_template_part_area', [ 'fields' => 'names' ] )[0];
	}

	/**
	 * The desktop and mobile parts each have their own area, apart from the Header and Footer.
	 */
	public function test_desktop_and_mobile_parts_have_their_own_areas() {
		$areas = wp_list_pluck( get_allowed_block_template_part_areas(), 'area' );
		foreach ( [ 'header-desktop', 'header-mobile', 'footer-desktop', 'footer-mobile', 'sidebar' ] as $area ) {
			$this->assertContains( $area, $areas );
		}

		$this->assertSame( 'header', get_block_template( get_stylesheet() . '//header', 'wp_template_part' )->area );
		$this->assertSame( 'footer', get_block_template( get_stylesheet() . '//footer', 'wp_template_part' )->area );
		foreach ( [ 'header-desktop', 'header-mobile', 'footer-desktop', 'footer-mobile' ] as $slug ) {
			$this->assertSame( $slug, get_block_template( get_stylesheet() . '//' . $slug, 'wp_template_part' )->area );
		}
	}

	/**
	 * Each desktop or mobile design is offered only for its own part.
	 */
	public function test_patterns_target_their_own_area() {
		$found = 0;
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			if ( ! preg_match( '#^newspack-block-theme/((header|footer)-(desktop|mobile))-style-#', $pattern['name'], $matches ) ) {
				continue;
			}
			++$found;
			$this->assertSame( [ 'core/template-part/' . $matches[1] ], $pattern['blockTypes'], $pattern['name'] );
		}
		$this->assertGreaterThan( 0, $found );
	}

	/**
	 * Parts saved in the Header or Footer area move to their own area, copies included;
	 * the Header, Footer and other parts stay where they are.
	 */
	public function test_migration_moves_saved_parts() {
		remove_theme_mod( Core::TEMPLATE_PART_AREAS_MIGRATED );
		$desktop = $this->make_part( 'header-desktop', 'header' );
		$copy    = $this->make_part( 'header-mobile-brand-a', 'header' );
		$footer  = $this->make_part( 'footer-desktop', 'footer' );
		$header  = $this->make_part( 'header', 'header' );
		$other   = $this->make_part( 'header-desktopish', 'header' );

		Core::migrate_template_part_areas();

		$this->assertSame( 'header-desktop', $this->area_of( $desktop ) );
		$this->assertSame( 'header-mobile', $this->area_of( $copy ) );
		$this->assertSame( 'footer-desktop', $this->area_of( $footer ) );
		$this->assertSame( 'header', $this->area_of( $header ) );
		$this->assertSame( 'header', $this->area_of( $other ) );
		$this->assertTrue( (bool) get_theme_mod( Core::TEMPLATE_PART_AREAS_MIGRATED ) );
	}

	/**
	 * Parts past the first page of results are migrated too.
	 */
	public function test_migration_pages_through_every_part() {
		remove_theme_mod( Core::TEMPLATE_PART_AREAS_MIGRATED );
		for ( $i = 0; $i < Core::MIGRATION_PAGE_SIZE; $i++ ) {
			$this->make_part( 'header-mobile-copy-' . $i, 'header' );
		}
		$oldest = $this->make_part( 'footer-mobile', 'footer' );
		wp_update_post(
			[
				'ID'            => $oldest,
				'post_date'     => '2000-01-01 00:00:00',
				'post_date_gmt' => '2000-01-01 00:00:00',
			]
		);

		Core::migrate_template_part_areas();

		$this->assertSame( 'footer-mobile', $this->area_of( $oldest ) );
	}

	/**
	 * The migration runs once.
	 */
	public function test_migration_runs_once() {
		set_theme_mod( Core::TEMPLATE_PART_AREAS_MIGRATED, true );
		$part = $this->make_part( 'header-desktop', 'header' );

		Core::migrate_template_part_areas();

		$this->assertSame( 'header', $this->area_of( $part ) );
	}

	/**
	 * WooCommerce's Checkout Header leaves the Header area for General.
	 */
	public function test_checkout_header_moves_to_general() {
		$checkout       = new WP_Block_Template();
		$checkout->slug = 'checkout-header';
		$checkout->area = 'header';
		$header         = new WP_Block_Template();
		$header->slug   = 'header';
		$header->area   = 'header';

		$this->assertSame( [ $header ], WooCommerce::move_checkout_header_out_of_header_area( [ $header, clone $checkout ], [ 'area' => 'header' ], 'wp_template_part' ) );

		$all = WooCommerce::move_checkout_header_out_of_header_area( [ $header, clone $checkout ], [], 'wp_template_part' );
		$this->assertSame( WP_TEMPLATE_PART_AREA_UNCATEGORIZED, $all[1]->area );
		$this->assertSame( 'header', $all[0]->area );

		$this->assertSame( WP_TEMPLATE_PART_AREA_UNCATEGORIZED, WooCommerce::move_checkout_header_to_general_area( clone $checkout, 'woocommerce/woocommerce//checkout-header', 'wp_template_part' )->area );
	}
}
