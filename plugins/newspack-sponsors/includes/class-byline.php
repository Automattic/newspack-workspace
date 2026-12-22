<?php
/**
 * Newspack Sponsors in the Byline and Avatar blocks.
 *
 * @package Newspack_Sponsors
 */

namespace Newspack_Sponsors;

use Newspack_Sponsors\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Gives Newspack's Byline and Avatar blocks a post's native sponsors through
 * the `newspack_byline_sponsors` filter.
 */
final class Byline {
	/**
	 * Most published sponsors the sponsored terms lookup reads. Past it, every
	 * post may have sponsors.
	 */
	const MAX_SPONSORS_LOOKUP = 100;

	/**
	 * Logo bounds: large enough for the Avatar block at twice its largest size.
	 */
	const LOGO_OPTIONS = [
		'maxwidth'  => 256,
		'maxheight' => 256,
	];

	/**
	 * IDs of the categories and tags published sponsors are assigned to, as
	 * keys; false when there are too many sponsors to tell; null until looked up.
	 *
	 * @var array<int, true>|false|null
	 */
	private static array|false|null $sponsored_term_ids = null;

	/**
	 * Initializes the hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'newspack_byline_sponsors', [ __CLASS__, 'filter_byline_sponsors' ], 10, 2 );
		add_action( 'save_post_' . Core::NEWSPACK_SPONSORS_CPT, [ __CLASS__, 'reset' ] );
		add_action( 'deleted_post', [ __CLASS__, 'reset' ] );
		add_action( 'set_object_terms', [ __CLASS__, 'reset' ] );
	}

	/**
	 * Forget the sponsored terms looked up this request.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$sponsored_term_ids = null;
	}

	/**
	 * The post's byline sponsors.
	 *
	 * @param mixed      $value   Sponsors already given by another filter, or null.
	 * @param int|string $post_id Post ID.
	 * @return mixed
	 */
	public static function filter_byline_sponsors( mixed $value, int|string $post_id ): mixed {
		if ( null !== $value ) {
			return $value;
		}
		$post_id  = (int) $post_id;
		$sponsors = self::get_native_sponsors( $post_id );
		if ( empty( $sponsors ) ) {
			return null;
		}
		return [
			'show_authors' => self::shows_authors( $sponsors, $post_id ),
			'sponsors'     => array_map(
				function ( array $sponsor ) {
					$logo = $sponsor['sponsor_logo'] ?? [];
					return [
						'name'   => (string) $sponsor['sponsor_name'],
						'url'    => (string) ( $sponsor['sponsor_url'] ?? '' ),
						'byline' => (string) ( $sponsor['sponsor_byline'] ?? '' ),
						'logo'   => empty( $logo['src'] ) ? null : [
							'src'    => $logo['src'],
							'width'  => $logo['img_width'],
							'height' => $logo['img_height'],
						],
					];
				},
				$sponsors
			),
		];
	}

	/**
	 * The post's native sponsors, honoring the post's own sponsorship scope.
	 * Post types that can't be sponsored have none.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public static function get_native_sponsors( int $post_id ): array {
		if ( ! $post_id || ! self::is_sponsorable( $post_id ) || ! self::may_have_sponsors( $post_id ) ) {
			return [];
		}
		$scope_override = get_post_meta( $post_id, 'newspack_sponsor_sponsorship_scope', true );
		if ( 'underwritten' === $scope_override ) {
			return [];
		}
		$sponsors = get_sponsors_for_post( $post_id, 'native' === $scope_override ? null : 'native', self::LOGO_OPTIONS );
		return is_array( $sponsors ) ? array_values( $sponsors ) : [];
	}

	/**
	 * Whether the post's type can be sponsored.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_sponsorable( int $post_id ): bool {
		$post_types = apply_filters( 'newspack_sponsors_post_types', [ 'post', 'page' ] );
		return in_array( get_post_type( $post_id ), (array) $post_types, true );
	}

	/**
	 * Whether the authors show alongside the sponsors. The post's own setting
	 * wins; otherwise any sponsor set to show authors shows them.
	 *
	 * Unlike newspack_display_sponsors_and_authors(), reads the given post
	 * rather than the global one, so it serves posts in a loop and the REST API.
	 *
	 * @param array[] $sponsors Sponsors.
	 * @param int     $post_id  Post ID.
	 * @return bool
	 */
	public static function shows_authors( array $sponsors, int $post_id ): bool {
		$override = get_post_meta( $post_id, 'newspack_sponsor_native_byline_display', true );
		if ( 'author' === $override || 'sponsor' === $override ) {
			return 'author' === $override;
		}
		foreach ( $sponsors as $sponsor ) {
			if ( 'author' === ( $sponsor['sponsor_byline_display'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a post can have sponsors: a sponsor is assigned to it, or to one
	 * of its categories or tags. Saves the two term queries the full lookup
	 * runs for each post, which most posts in a loop don't need.
	 *
	 * @param int $post_id Post ID.
	 * @return bool False only when the post certainly has no sponsors.
	 */
	private static function may_have_sponsors( int $post_id ): bool {
		if ( ! site_has_sponsors() ) {
			return false;
		}
		$direct = get_the_terms( $post_id, Core::NEWSPACK_SPONSORS_TAX );
		if ( is_array( $direct ) && ! empty( $direct ) ) {
			return true;
		}
		$sponsored = self::get_sponsored_term_ids();
		if ( false === $sponsored ) {
			return true;
		}
		foreach ( [ 'category', 'post_tag' ] as $taxonomy ) {
			$terms = get_the_terms( $post_id, $taxonomy );
			foreach ( is_array( $terms ) ? $terms : [] as $term ) {
				if ( isset( $sponsored[ $term->term_id ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * IDs of the categories and tags published sponsors are assigned to. Doesn't
	 * reuse get_all_sponsored_terms(), which stops at 100 sponsors without
	 * saying so, so it can't tell when some sponsors' terms are missing.
	 *
	 * @return array<int, true>|false False when there are too many sponsors to tell.
	 */
	private static function get_sponsored_term_ids(): array|false {
		if ( null !== self::$sponsored_term_ids ) {
			return self::$sponsored_term_ids;
		}
		$sponsor_ids = get_posts(
			[
				'post_type'        => Core::NEWSPACK_SPONSORS_CPT,
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'posts_per_page'   => self::MAX_SPONSORS_LOOKUP + 1,
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'is_sponsors'      => 1,
			]
		);
		if ( count( $sponsor_ids ) > self::MAX_SPONSORS_LOOKUP ) {
			self::$sponsored_term_ids = false;
			return false;
		}
		$term_ids = empty( $sponsor_ids ) ? [] : wp_get_object_terms( $sponsor_ids, [ 'category', 'post_tag' ], [ 'fields' => 'ids' ] );
		if ( is_wp_error( $term_ids ) ) {
			self::$sponsored_term_ids = false;
			return false;
		}
		self::$sponsored_term_ids = array_fill_keys( array_map( 'intval', $term_ids ), true );
		return self::$sponsored_term_ids;
	}
}

Byline::init();
