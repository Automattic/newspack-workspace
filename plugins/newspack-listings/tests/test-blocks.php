<?php
/**
 * Class Blocks Test
 *
 * @package Newspack_Listings
 */

use Newspack_Listings\Core;
use Newspack_Listings\Utils;

/**
 * Blocks test case.
 */
class BlocksTest extends WP_UnitTestCase {
	private static $listings           = []; // phpcs:ignore Squiz.Commenting.VariableComment.Missing
	private static $default_attributes = []; // phpcs:ignore Squiz.Commenting.VariableComment.Missing

	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		// Remove any listings (from previous tests).
		foreach ( self::$listings as $listing_id ) {
			wp_delete_post( $listing_id );
		}

		// Set default block options for Curated List.
		$block_json = json_decode(
			file_get_contents( NEWSPACK_LISTINGS_PLUGIN_FILE . '/src/blocks/curated-list/block.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Reads the block's bundled block.json from the local filesystem.
			true
		);
		foreach ( $block_json['attributes'] as $attribute => $options ) {
			self::$default_attributes[ $attribute ] = $options['default'];
		}
	}

	/**
	 * Create a listing.
	 *
	 * @param string $type Listing type.
	 */
	private function create_listing( $type = 'place' ) {
		$listing_id = self::factory()->post->create(
			[
				'post_type'    => Core::NEWSPACK_LISTINGS_POST_TYPES[ $type ],
				'post_title'   => 'Listing Title: ' . $type,
				'post_content' => 'Some ' . $type . ' listing content',
			]
		);

		self::$listings[] = $listing_id;
		return $listing_id;
	}

	/**
	 * Basic Block rendering - Curated List block.
	 */
	public function test_curated_list_block_query_types() {
		$place = self::create_listing( 'place' );
		$event = self::create_listing( 'event' );

		// Curated List: query mode with all listing types.
		$query_all_block_content = Newspack_Listings\Curated_List_Block\render_block(
			wp_parse_args(
				[
					'queryMode'       => true,
					'queriedListings' => self::$listings,
				],
				self::$default_attributes
			),
			''
		);

		self::assertStringContainsString(
			get_the_title( $place ),
			$query_all_block_content,
			'Query block with type set to all contains the place listing.'
		);

		self::assertStringContainsString(
			get_the_title( $event ),
			$query_all_block_content,
			'Query block with type set to all contains the event listing.'
		);

		// Curated List: query mode with only Place listings.
		$query_place_block_content = Newspack_Listings\Curated_List_Block\render_block(
			wp_parse_args(
				[
					'queryMode'       => true,
					'queryOptions'    => [
						'type'               => Core::NEWSPACK_LISTINGS_POST_TYPES['place'],
						'authors'            => [],
						'categories'         => [],
						'tags'               => [],
						'categoryExclusions' => [],
						'tagExclusions'      => [],
						'maxItems'           => 10,
						'sortBy'             => 'date',
						'order'              => 'DESC',
					],
					'queriedListings' => self::$listings,
				],
				self::$default_attributes
			),
			''
		);

		self::assertStringContainsString(
			get_the_title( $place ),
			$query_place_block_content,
			'Query block with type set to "place" contains the place listing.'
		);

		self::assertStringNotContainsString(
			get_the_title( $event ),
			$query_place_block_content,
			'Query block with type set to "place" does not contain the event listing.'
		);
	}

	/**
	 * A listing's sponsor logo and byline links are marked as paid links, so
	 * search engines do not read them as editorial endorsements.
	 */
	public function test_listing_sponsor_links_are_marked_sponsored() {
		$place = self::create_listing( 'place' );

		$supply_sponsor = function () {
			return [
				[
					'sponsor_name'   => 'Example Sponsor',
					'sponsor_url'    => 'https://sponsor.example.test/',
					'sponsor_byline' => 'Sponsored by',
					'sponsor_logo'   => [
						'src'        => 'https://sponsor.example.test/logo.png',
						'img_width'  => 80,
						'img_height' => 40,
					],
				],
			];
		};
		// This class's set_up() skips the parent's hook backup, so remove the filter here.
		add_filter( 'newspack_listings_test_sponsors', $supply_sponsor );
		try {
			$listing_html = Newspack_Listings\Listing_Block\render_block(
				wp_parse_args( [ 'listing' => (string) $place ], self::$default_attributes )
			);
		} finally {
			remove_filter( 'newspack_listings_test_sponsors', $supply_sponsor );
		}

		preg_match_all( '#<a\b[^>]*href="https://sponsor\.example\.test/"[^>]*>#', $listing_html, $sponsor_anchors );
		self::assertCount( 2, $sponsor_anchors[0], 'The listing links the sponsor logo and the sponsor byline.' );
		foreach ( $sponsor_anchors[0] as $anchor ) {
			preg_match( '#\brel="([^"]*)"#', $anchor, $rel );
			$rel_tokens = preg_split( '/\s+/', $rel[1] ?? '', -1, PREG_SPLIT_NO_EMPTY );
			self::assertContains( 'sponsored', $rel_tokens, 'Each sponsor link is marked as a paid link.' );
			self::assertContains( 'nofollow', $rel_tokens, 'Each sponsor link asks search engines not to follow it.' );
		}
	}
}
