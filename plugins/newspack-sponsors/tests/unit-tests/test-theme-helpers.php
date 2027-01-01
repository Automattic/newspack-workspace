<?php
/**
 * Tests for the theme helpers that find sponsors for archives.
 *
 * @package Newspack_Sponsors
 */

use Newspack_Sponsors\Core;

/**
 * Archive sponsor lookups.
 */
class Newspack_Sponsors_Test_Theme_Helpers extends WP_UnitTestCase {
	/**
	 * Create a published sponsor of the given term.
	 *
	 * @param string $name     Sponsor name.
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy of the term.
	 * @return int Sponsor ID.
	 */
	private function create_term_sponsor( string $name, int $term_id, string $taxonomy ): int {
		$sponsor_id = self::factory()->post->create(
			[
				'post_type'   => Core::NEWSPACK_SPONSORS_CPT,
				'post_title'  => $name,
				'post_status' => 'publish',
			]
		);
		wp_set_post_terms( $sponsor_id, [ $term_id ], $taxonomy );
		return $sponsor_id;
	}

	/**
	 * Create a term whose term ID differs from its term taxonomy ID, as on
	 * older or migrated sites.
	 *
	 * @param string $taxonomy Taxonomy of the term.
	 * @return WP_Term The term.
	 */
	private function create_term_with_differing_ids( string $taxonomy ): WP_Term {
		global $wpdb;

		$term = get_term( self::factory()->term->create( [ 'taxonomy' => $taxonomy ] ), $taxonomy );
		if ( $term->term_id === $term->term_taxonomy_id ) {
			// A term row with no taxonomy row moves the term ID ahead of the term taxonomy ID.
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->terms,
				[
					'name' => 'Gap',
					'slug' => 'gap',
				]
			);
			$term = get_term( self::factory()->term->create( [ 'taxonomy' => $taxonomy ] ), $taxonomy );
		}
		return $term;
	}

	/**
	 * A category archive's sponsors are found by its term ID, even when that
	 * differs from its term taxonomy ID.
	 */
	public function test_category_archive_sponsors_found_by_term_id_when_ids_differ() {
		$category = $this->create_term_with_differing_ids( 'category' );
		$this->assertNotSame( $category->term_id, $category->term_taxonomy_id );
		$this->create_term_sponsor( 'Vandelay', $category->term_id, 'category' );

		$sponsors = \Newspack_Sponsors\get_sponsors_for_archive( $category->term_id );
		$this->assertSame( 'Vandelay', $sponsors[0]['sponsor_name'] );
		$this->assertSame( 'category', $sponsors[0]['sponsor_type'] );

		$sponsors = \Newspack_Sponsors\get_all_sponsors( $category->term_id, 'native', 'archive' );
		$this->assertSame( 'Vandelay', $sponsors[0]['sponsor_name'] );
	}

	/**
	 * A tag archive's sponsors are found by its term ID, even when that
	 * differs from its term taxonomy ID.
	 */
	public function test_tag_archive_sponsors_found_by_term_id_when_ids_differ() {
		$tag = $this->create_term_with_differing_ids( 'post_tag' );
		$this->assertNotSame( $tag->term_id, $tag->term_taxonomy_id );
		$this->create_term_sponsor( 'Kramerica', $tag->term_id, 'post_tag' );

		$sponsors = \Newspack_Sponsors\get_sponsors_for_archive( $tag->term_id );
		$this->assertSame( 'Kramerica', $sponsors[0]['sponsor_name'] );
		$this->assertSame( 'tag', $sponsors[0]['sponsor_type'] );

		$sponsors = \Newspack_Sponsors\get_all_sponsors( $tag->term_id, 'native', 'archive' );
		$this->assertSame( 'Kramerica', $sponsors[0]['sponsor_name'] );
	}

	/**
	 * A term ID that matches no term has no sponsors.
	 */
	public function test_unknown_term_id_has_no_archive_sponsors() {
		$category = self::factory()->category->create();
		$this->create_term_sponsor( 'Vandelay', $category, 'category' );
		wp_delete_term( $category, 'category' );

		$this->assertFalse( \Newspack_Sponsors\get_sponsors_for_archive( $category ) );
	}
}
