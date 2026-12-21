<?php
/**
 * Load More continuation shared by the Content Loop routes.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Where a block's Load More continues: after the posts it shows, by count.
 */
final class Load_More {

	/**
	 * How far either side of where Load More expects to continue it looks for the
	 * last post a block shows.
	 */
	const CONTINUATION_WINDOW = 20;

	/**
	 * Largest number of posts one block can have shown that the Content Loop v2
	 * route accepts: a hundred loads of ten posts.
	 */
	const MAX_SHOWN_COUNT = 1000;

	/**
	 * Largest contextual offset the Content Loop v2 route accepts: page 1,000 of
	 * an archive showing ten posts a page.
	 */
	const MAX_CONTEXTUAL_OFFSET = 10000;

	/**
	 * How many posts a block's query matches, from one cheap query. A request
	 * whose shown posts reach past it has nothing to load.
	 *
	 * @param array $args Query arguments of the block.
	 * @return int
	 */
	public static function count_posts( array $args ): int {
		$query = new \WP_Query(
			array_merge(
				$args,
				[
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'offset'         => 0,
					'no_found_rows'  => false,
				]
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Query for the posts after those a block shows. The script sends only posts
	 * shown outside the block, and how many the block shows, so the request stays
	 * the same size however many pages load.
	 *
	 * @param array $args          Query arguments of the block.
	 * @param int[] $exclude_ids   IDs of posts shown outside the block.
	 * @param int   $shown_count   Number of posts the block shows.
	 * @param int   $last_shown_id ID of the last post the block shows, or 0.
	 * @param int   $offset        Where the block's sequence starts: a contextual offset, or 0.
	 * @return array{0: array, 1: int} Query arguments, and the offset they use.
	 */
	public static function continue_after_shown( array $args, array $exclude_ids, int $shown_count, int $last_shown_id, int $offset = 0 ): array {
		if ( $offset > 0 && ! empty( $exclude_ids ) ) {
			$offset -= self::count_shown_before_offset( $args, $offset, $exclude_ids );
		}
		$query                  = array_merge(
			$args,
			[
				'post__not_in' => array_values( array_unique( array_merge( $args['post__not_in'] ?? [], $exclude_ids ) ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			]
		);
		$offset                 = self::find_continuation( $query, $offset + $shown_count, $last_shown_id );
		$query['offset']        = $offset;
		$query['no_found_rows'] = false;
		return [ $query, $offset ];
	}

	/**
	 * Count the posts already on the page that a contextual block's sequence
	 * places before the offset. Each would otherwise shift the offset by one,
	 * as Load More leaves shown posts out of its query.
	 *
	 * Bounded whatever the offset: one query reads the post at the offset's
	 * edge, and a second orders the shown posts and that edge post the way the
	 * block does, so only the shown posts are ever loaded.
	 *
	 * @param array $args        Query arguments of the block.
	 * @param int   $offset      Offset into the block's sequence.
	 * @param int[] $exclude_ids IDs of the posts already on the page.
	 * @return int
	 */
	public static function count_shown_before_offset( array $args, int $offset, array $exclude_ids ): int {
		$edge = ( new \WP_Query(
			array_merge(
				$args,
				[
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'offset'         => $offset - 1,
					'no_found_rows'  => true,
				]
			)
		) )->posts;
		if ( empty( $edge ) ) {
			return 0;
		}
		$edge_id = (int) $edge[0];

		$ids = array_diff( array_merge( $exclude_ids, [ $edge_id ] ), array_map( 'intval', (array) ( $args['post__not_in'] ?? [] ) ) );
		if ( ! empty( $args['post__in'] ) ) {
			$ids = array_intersect( $ids, array_map( 'intval', (array) $args['post__in'] ) );
		}
		$ids = array_values( array_unique( $ids ) );

		$ordered = array_map(
			'intval',
			( new \WP_Query(
				array_merge(
					$args,
					[
						'post__in'       => $ids,
						'posts_per_page' => count( $ids ),
						'offset'         => 0,
						'fields'         => 'ids',
						'no_found_rows'  => true,
					]
				)
			) )->posts
		);
		$edge_position = array_search( $edge_id, $ordered, true );
		if ( false === $edge_position ) {
			return 0;
		}
		return count( array_intersect( array_slice( $ordered, 0, $edge_position + 1 ), $exclude_ids ) );
	}

	/**
	 * Find where a block's posts continue, from the position its shown posts imply.
	 * A post published or removed since the page loaded shifts that position, so the
	 * last shown post is looked for in a bounded window around it.
	 *
	 * @param array $args     Query arguments of the block's sequence.
	 * @param int   $expected Position the block's shown posts imply.
	 * @param int   $anchor   ID of the last post the block shows, or 0.
	 * @return int
	 */
	private static function find_continuation( array $args, int $expected, int $anchor ): int {
		if ( $expected < 1 || $anchor < 1 ) {
			return $expected;
		}
		$start  = max( 0, $expected - self::CONTINUATION_WINDOW );
		$window = array_map(
			'intval',
			( new \WP_Query(
				array_merge(
					$args,
					[
						'fields'         => 'ids',
						'offset'         => $start,
						'posts_per_page' => $expected - $start + self::CONTINUATION_WINDOW,
						'no_found_rows'  => true,
					]
				)
			) )->posts
		);
		$position = array_search( $anchor, $window, true );
		return false === $position ? $expected : $start + $position + 1;
	}
}
