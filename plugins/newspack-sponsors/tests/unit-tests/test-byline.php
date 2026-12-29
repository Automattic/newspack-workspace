<?php
/**
 * Tests for the sponsors given to the Byline and Avatar blocks.
 *
 * @package Newspack_Sponsors
 */

use Newspack_Sponsors\Byline;
use Newspack_Sponsors\Core;

/**
 * The `newspack_byline_sponsors` filter.
 */
class Newspack_Sponsors_Test_Byline extends WP_UnitTestCase {
	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		Byline::reset();
	}

	/**
	 * Create a published sponsor.
	 *
	 * @param string $name Sponsor name.
	 * @param array  $meta Sponsor meta.
	 * @return int Sponsor ID.
	 */
	private function create_sponsor( string $name, array $meta = [] ): int {
		return self::factory()->post->create(
			[
				'post_type'   => Core::NEWSPACK_SPONSORS_CPT,
				'post_title'  => $name,
				'post_status' => 'publish',
				'meta_input'  => array_merge( [ 'newspack_sponsor_url' => 'https://example.com/' . sanitize_title( $name ) ], $meta ),
			]
		);
	}

	/**
	 * Create a post sponsored directly by the given sponsors.
	 *
	 * @param int[] $sponsor_ids Sponsor IDs.
	 * @param array $meta        Post meta.
	 * @return int Post ID.
	 */
	private function create_sponsored_post( array $sponsor_ids, array $meta = [] ): int {
		$post_id = self::factory()->post->create( [ 'meta_input' => $meta ] );
		$terms   = array_map(
			fn( $sponsor_id ) => Core::get_shadow_term( get_post( $sponsor_id ) )->term_id,
			$sponsor_ids
		);
		wp_set_post_terms( $post_id, $terms, Core::NEWSPACK_SPONSORS_TAX );
		return $post_id;
	}

	/**
	 * The filter's value for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	private function get( int $post_id ) {
		return apply_filters( 'newspack_byline_sponsors', null, $post_id );
	}

	/**
	 * An unsponsored post has no byline sponsors.
	 */
	public function test_unsponsored_post_has_no_byline_sponsors() {
		$this->create_sponsor( 'Acme' );
		$this->assertNull( $this->get( self::factory()->post->create() ) );
	}

	/**
	 * A sponsor set to show only itself replaces the authors.
	 */
	public function test_sponsor_replaces_authors() {
		$post_id = $this->create_sponsored_post( [ $this->create_sponsor( 'Acme', [ 'newspack_sponsor_native_byline_display' => 'sponsor' ] ) ] );
		$data    = $this->get( $post_id );

		$this->assertFalse( $data['show_authors'] );
		$this->assertSame( 'Acme', $data['sponsors'][0]['name'] );
		$this->assertSame( 'https://example.com/acme', $data['sponsors'][0]['url'] );
		$this->assertSame( 'Sponsored by', $data['sponsors'][0]['byline'] );
		$this->assertNull( $data['sponsors'][0]['logo'] );
	}

	/**
	 * A sponsor set to show the authors sits alongside them.
	 */
	public function test_sponsor_alongside_authors() {
		$post_id = $this->create_sponsored_post( [ $this->create_sponsor( 'Globex', [ 'newspack_sponsor_native_byline_display' => 'author' ] ) ] );
		$this->assertTrue( $this->get( $post_id )['show_authors'] );
	}

	/**
	 * The post's own byline setting wins over the sponsor's.
	 */
	public function test_post_override_wins() {
		$sponsor_id = $this->create_sponsor( 'Initech', [ 'newspack_sponsor_native_byline_display' => 'author' ] );
		$post_id    = $this->create_sponsored_post( [ $sponsor_id ], [ 'newspack_sponsor_native_byline_display' => 'sponsor' ] );
		$this->assertFalse( $this->get( $post_id )['show_authors'] );
	}

	/**
	 * Underwriters never show in the byline, unless the post shows them as native sponsors.
	 */
	public function test_underwritten_scope() {
		$sponsor_id = $this->create_sponsor( 'Umbrella', [ 'newspack_sponsor_sponsorship_scope' => 'underwritten' ] );
		$this->assertNull( $this->get( $this->create_sponsored_post( [ $sponsor_id ] ) ) );
		$this->assertSame( 'Umbrella', $this->get( $this->create_sponsored_post( [ $sponsor_id ], [ 'newspack_sponsor_sponsorship_scope' => 'native' ] ) )['sponsors'][0]['name'] );

		$native_id = $this->create_sponsor( 'Hooli' );
		$this->assertNull( $this->get( $this->create_sponsored_post( [ $native_id ], [ 'newspack_sponsor_sponsorship_scope' => 'underwritten' ] ) ) );
	}

	/**
	 * A sponsor of the post's category sponsors the post.
	 */
	public function test_category_sponsor() {
		$category   = self::factory()->category->create();
		$sponsor_id = $this->create_sponsor( 'Vandelay' );
		wp_set_post_terms( $sponsor_id, [ $category ], 'category' );
		$post_id = self::factory()->post->create( [ 'post_category' => [ $category ] ] );

		$this->assertSame( 'Vandelay', $this->get( $post_id )['sponsors'][0]['name'] );
		$this->assertNull( $this->get( self::factory()->post->create() ) );
	}

	/**
	 * A sponsor given a category after the first lookup in a request sponsors
	 * that category's posts from then on.
	 */
	public function test_sponsor_gaining_a_category_mid_request_is_found() {
		$category   = self::factory()->category->create();
		$sponsor_id = $this->create_sponsor( 'Vandelay' );
		$post_id    = self::factory()->post->create( [ 'post_category' => [ $category ] ] );
		$this->assertNull( $this->get( $post_id ) );

		wp_set_post_terms( $sponsor_id, [ $category ], 'category' );

		$this->assertSame( 'Vandelay', $this->get( $post_id )['sponsors'][0]['name'] );
	}

	/**
	 * Past the most sponsors the shortcut reads, every post may have sponsors,
	 * so a category sponsor the shortcut never read is still found.
	 */
	public function test_too_many_sponsors_to_read_still_finds_category_sponsor() {
		$category   = self::factory()->category->create();
		$sponsor_id = $this->create_sponsor( 'Vandelay' );
		wp_update_post(
			[
				'ID'            => $sponsor_id,
				'post_date'     => '2001-01-01 00:00:00',
				'post_date_gmt' => '2001-01-01 00:00:00',
			]
		);
		wp_set_post_terms( $sponsor_id, [ $category ], 'category' );
		for ( $i = 0; $i < Byline::MAX_SPONSORS_LOOKUP + 1; $i++ ) {
			$this->create_sponsor( 'Sponsor ' . $i );
		}
		Byline::reset();

		$post_id = self::factory()->post->create( [ 'post_category' => [ $category ] ] );

		$this->assertSame( 'Vandelay', $this->get( $post_id )['sponsors'][0]['name'] );
	}

	/**
	 * The sponsor's logo comes with its size.
	 */
	public function test_sponsor_logo_comes_with_its_size() {
		$sponsor_id    = $this->create_sponsor( 'Stark' );
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $sponsor_id, $attachment_id );
		$logo = $this->get( $this->create_sponsored_post( [ $sponsor_id ] ) )['sponsors'][0]['logo'];

		$this->assertStringContainsString( 'canola', $logo['src'] );
		$this->assertGreaterThan( 0, $logo['width'] );
		$this->assertGreaterThan( 0, $logo['height'] );
	}

	/**
	 * A post type that can't be sponsored has no byline sponsors, even when
	 * a sponsor is assigned to it.
	 */
	public function test_unsponsorable_post_type_has_no_byline_sponsors() {
		register_post_type( 'newspack_test_type', [ 'taxonomies' => [ Core::NEWSPACK_SPONSORS_TAX ] ] );
		register_taxonomy_for_object_type( Core::NEWSPACK_SPONSORS_TAX, 'newspack_test_type' );
		$sponsor_id = $this->create_sponsor( 'Acme' );
		$post_id    = self::factory()->post->create( [ 'post_type' => 'newspack_test_type' ] );
		wp_set_post_terms( $post_id, [ Core::get_shadow_term( get_post( $sponsor_id ) )->term_id ], Core::NEWSPACK_SPONSORS_TAX );

		$this->assertNull( $this->get( $post_id ) );

		$allow = fn( $post_types ) => array_merge( $post_types, [ 'newspack_test_type' ] );
		add_filter( 'newspack_sponsors_post_types', $allow );
		$this->assertSame( 'Acme', $this->get( $post_id )['sponsors'][0]['name'] );
		remove_filter( 'newspack_sponsors_post_types', $allow );
		unregister_post_type( 'newspack_test_type' );
	}

	/**
	 * A value given by an earlier filter stands.
	 */
	public function test_keeps_earlier_value() {
		$value = [
			'show_authors' => true,
			'sponsors'     => [],
		];
		$this->assertSame( $value, Byline::filter_byline_sponsors( $value, self::factory()->post->create() ) );
	}
}
