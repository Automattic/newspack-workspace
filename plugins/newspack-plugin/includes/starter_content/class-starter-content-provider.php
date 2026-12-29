<?php
/**
 * Abstract class for a source of starter content.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Abstract class for a starter content provider.
 * Extend this to add other starter content approaches (non-WP site import, file import, etc.).
 */
abstract class Starter_Content_Provider {

	/**
	 * Meta key to mark a post as starter content homepage.
	 *
	 * @var string
	 */
	protected static $starter_homepage_meta = '_newspack_starter_content_homepage';

	/**
	 * Meta key prefix to mark posts as starter content posts.
	 *
	 * @var string
	 */
	protected static $starter_post_meta_prefix = '_newspack_starter_content_post_';

	/**
	 * Initialize a starter content provider.
	 *
	 * @param array $args Optional or required arguments (depends on provider).
	 * @return bool|WP_Error True on success. WP_Error on failure.
	 */
	abstract public static function initialize( $args = [] );

	/**
	 * Create a starter post.
	 *
	 * @param int $post_index Number of post to create (1st, second, etc.).
	 * @return int Post ID of created post.
	 */
	abstract public static function create_post( $post_index );

	/**
	 * Create the starter homepage.
	 *
	 * @return int Post ID of created homepage.
	 */
	abstract public static function create_homepage();

	/**
	 * The starter homepage's markup with Content Loop v2 blocks where the site
	 * offers them, and the v1 blocks as they are elsewhere. Only a block's look
	 * is looked up among the v2 replacements: its categories, number of posts
	 * and section header are carried over.
	 *
	 * @param string $content Homepage markup.
	 * @return string
	 */
	protected static function with_content_loop_v2( string $content ): string {
		return preg_replace_callback(
			'#<!-- wp:newspack-blocks/homepage-articles (\{.*?\}) /-->#',
			function ( array $matches ): string {
				$attributes = json_decode( $matches[1], true );
				$header     = $attributes['sectionHeader'] ?? '';
				$query      = array_intersect_key( $attributes, array_flip( [ 'postsToShow', 'categories' ] ) );
				$look       = array_diff_key( $attributes, array_flip( [ 'categories', 'sectionHeader' ] ) );
				// A single bordered post has a line under it, so it is a look of its own.
				if ( 1 !== ( $look['postsToShow'] ?? null ) ) {
					unset( $look['postsToShow'] );
				}
				$v1_block = get_comment_delimited_block_content( 'newspack-blocks/homepage-articles', $look, '' );
				$v2_block = Starter_Content::with_content_loop_v2( [ 'content' => $v1_block ] )['content'];
				if ( $v1_block === $v2_block ) {
					return $matches[0];
				}

				if ( '' !== $header ) {
					$heading  = '<!-- wp:heading {"style":{"spacing":{"margin":{"top":"0"}},"typography":{"fontWeight":"400"}},"fontSize":"medium"} -->' . "\n"
						. '<h2 class="wp-block-heading has-medium-font-size" style="margin-top:0;font-weight:400">' . $header . "</h2>\n"
						. "<!-- /wp:heading -->\n\n";
					$v2_block = str_replace(
						[ '<!-- wp:newspack-blocks/content-loop-item ', '<!-- wp:post-title {' ],
						[ $heading . '<!-- wp:newspack-blocks/content-loop-item ', '<!-- wp:post-title {"level":3,' ],
						$v2_block
					);
				}
				return preg_replace_callback(
					'#^<!-- wp:newspack-blocks/content-loop (\{.*?\} )?-->#',
					fn( array $opening ): string => '<!-- wp:newspack-blocks/content-loop ' . serialize_block_attributes( $query + (array) json_decode( $opening[1] ?? '', true ) ) . ' -->',
					$v2_block
				);
			},
			$content
		);
	}

	/**
	 * Determine whether starter content has been created.
	 *
	 * @return bool True if yes. False if no.
	 */
	public static function has_created_starter_content() {
		global $wpdb;
		$post_ids = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
			$wpdb->prepare(
				"SELECT post_id FROM $wpdb->postmeta WHERE meta_key LIKE %s",
				self::$starter_post_meta_prefix . '%'
			),
			ARRAY_A
		);
		return ! empty( $post_ids );
	}

	/**
	 * Delete all starter content.
	 */
	public static function remove_starter_content() {
		global $wpdb;

		$post_ids = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
			$wpdb->prepare(
				"SELECT post_id FROM $wpdb->postmeta WHERE meta_key LIKE %s",
				self::$starter_post_meta_prefix . '%'
			),
			ARRAY_A
		);

		if ( ! empty( $post_ids ) ) {
			foreach ( $post_ids as $post_id ) {
				wp_delete_post( $post_id['post_id'], true );
			}
		}
	}

	/**
	 * Mark a post as a starter post.
	 *
	 * @param int $post_id Post ID of post to mark as starter post.
	 * @param int $post_index Number of post to mark it as (1st, second, etc.).
	 */
	protected static function mark_starter_post( $post_id, $post_index ) {
		$meta_key = self::$starter_post_meta_prefix . (int) $post_index;
		update_post_meta( $post_id, $meta_key, true );
	}

	/**
	 * Mark a post as the starter homepage.
	 *
	 * @param int $post_id Post ID of post to mark as starter homepage.
	 */
	protected static function mark_starter_homepage( $post_id ) {
		$meta_key = self::$starter_homepage_meta;
		update_post_meta( $post_id, $meta_key, true );
	}

	/**
	 * Whether a post is the starter homepage.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_starter_homepage( $post_id ) {
		return (bool) get_post_meta( $post_id, self::$starter_homepage_meta, true );
	}

	/**
	 * Get post ID of Xth starter post.
	 *
	 * @param int $post_index Index of a starter post to get.
	 * @return bool|int False if not found. Post ID if found.
	 */
	protected static function get_starter_post( $post_index ) {
		global $wpdb;
		$meta_key         = self::$starter_post_meta_prefix . $post_index;
		$existing_post_id = $wpdb->get_row( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key=%s;", $meta_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $existing_post_id ) {
			return $existing_post_id->post_id;
		}
		return false;
	}

	/**
	 * Get post ID of starter homepage.
	 *
	 * @return bool|int False if homepage hasn't been created. Post ID if it has.
	 */
	protected static function get_starter_homepage() {
		global $wpdb;
		$meta_key         = self::$starter_homepage_meta;
		$existing_post_id = $wpdb->get_row( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key=%s;", $meta_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $existing_post_id ) {
			return $existing_post_id->post_id;
		}
		return false;
	}
}
