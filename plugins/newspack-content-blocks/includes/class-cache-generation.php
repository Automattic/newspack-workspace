<?php
/**
 * Generation of the Content Loop caches.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * A value stored with every cached Content Loop render and Load more response,
 * replaced whenever content a loop can show changes: a post published, edited,
 * unpublished, trashed or deleted, its terms or the meta its items show, a term,
 * a sponsor, or an author. An entry stored under an older generation is a miss,
 * so changes show on the next page view rather than when the entry expires.
 */
final class Cache_Generation {

	/**
	 * Object cache key of the generation, in the block cache group.
	 */
	const CACHE_KEY = 'generation';

	/**
	 * Option holding the generation where there is no persistent object cache.
	 */
	const OPTION = 'newspack_content_blocks_cache_generation';

	/**
	 * Actions that replace the generation: hook => [ method, accepted args ].
	 */
	const HOOKS = [
		'transition_post_status' => [ 'on_transition_post_status', 3 ],
		'wp_after_insert_post'   => [ 'on_after_insert_post', 4 ],
		'deleted_post'           => [ 'on_deleted_post', 2 ],
		'set_object_terms'       => [ 'on_set_object_terms', 6 ],
		'edited_term'            => [ 'on_term_change', 3 ],
		'delete_term'            => [ 'on_term_change', 3 ],
		'added_term_meta'        => [ 'on_term_meta_change', 2 ],
		'updated_term_meta'      => [ 'on_term_meta_change', 2 ],
		'deleted_term_meta'      => [ 'on_term_meta_change', 2 ],
		'added_post_meta'        => [ 'on_post_meta_change', 3 ],
		'updated_post_meta'      => [ 'on_post_meta_change', 3 ],
		'deleted_post_meta'      => [ 'on_post_meta_change', 3 ],
		'profile_update'         => [ 'on_user_change', 1 ],
		'deleted_user'           => [ 'on_user_change', 1 ],
	];

	/**
	 * Post types outside the viewable ones whose content items show: sponsors
	 * and Co-Authors Plus guest authors.
	 */
	const RELATED_POST_TYPES = [ 'newspack_spnsrs_cpt', 'guest-author' ];

	/**
	 * Taxonomies outside the viewable ones that items show: direct sponsors and
	 * Co-Authors Plus authors.
	 */
	const RELATED_TAXONOMIES = [ 'newspack_spnsrs_tax', 'author' ];

	/**
	 * Prefixes of the post meta keys items show. Other meta, such as edit locks,
	 * changes often and never shows in a loop.
	 */
	const POST_META_PREFIXES = [ '_thumbnail_id', 'newspack_post_subtitle', '_yoast_wpseo_primary_category', 'newspack_sponsor_', 'cap-' ];

	/**
	 * The generation, once read this request.
	 *
	 * @var string|null
	 */
	private static $generation = null;

	/**
	 * Add hooks.
	 */
	public static function init(): void {
		foreach ( self::HOOKS as $hook => list( $method, $args ) ) {
			add_action( $hook, [ __CLASS__, $method ], 10, $args );
		}
	}

	/**
	 * The current generation.
	 *
	 * @return string
	 */
	public static function get(): string {
		if ( null === self::$generation ) {
			$stored           = wp_using_ext_object_cache() ? wp_cache_get( self::CACHE_KEY, Caching::CACHE_GROUP ) : get_option( self::OPTION );
			self::$generation = is_string( $stored ) && '' !== $stored ? $stored : self::bump();
		}
		return self::$generation;
	}

	/**
	 * Replace the generation, so every cached entry is a miss.
	 *
	 * @return string The new generation.
	 */
	public static function bump(): string {
		$generation = wp_generate_uuid4();
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( self::CACHE_KEY, $generation, Caching::CACHE_GROUP );
		} else {
			update_option( self::OPTION, $generation, true );
		}
		self::$generation = $generation;
		Blocks::reset_sponsored_terms();
		return $generation;
	}

	/**
	 * Whether a post's changes can show in a loop.
	 *
	 * @param \WP_Post|int|null $post Post.
	 * @return bool
	 */
	private static function is_related_post( $post ): bool {
		$post = get_post( $post );
		if ( ! $post || 'revision' === $post->post_type ) {
			return false;
		}
		return in_array( $post->post_type, self::RELATED_POST_TYPES, true ) || is_post_type_viewable( $post->post_type );
	}

	/**
	 * Whether a post shows in loops now: related and published.
	 *
	 * @param \WP_Post|int|null $post Post.
	 * @return bool
	 */
	private static function is_shown_post( $post ): bool {
		$post = get_post( $post );
		return $post && 'publish' === $post->post_status && self::is_related_post( $post );
	}

	/**
	 * Whether a taxonomy's terms show in loop items.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	private static function is_related_taxonomy( $taxonomy ): bool {
		return is_string( $taxonomy ) && ( in_array( $taxonomy, self::RELATED_TAXONOMIES, true ) || is_taxonomy_viewable( $taxonomy ) );
	}

	/**
	 * A post entered, left or changed while published.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post ): void {
		if ( ( 'publish' === $new_status || 'publish' === $old_status ) && self::is_related_post( $post ) ) {
			self::bump();
		}
	}

	/**
	 * A post finished saving, its terms and meta included. The status change
	 * replaced the generation before those were saved, so a render in between
	 * may have cached the post without them.
	 *
	 * @param int           $post_id     Post ID.
	 * @param \WP_Post      $post        Post.
	 * @param bool          $update      Whether this is an update.
	 * @param \WP_Post|null $post_before The post before the update.
	 */
	public static function on_after_insert_post( $post_id, $post, $update, $post_before ): void {
		$was_published = $post_before instanceof \WP_Post && 'publish' === $post_before->post_status;
		if ( ( $was_published || ( $post instanceof \WP_Post && 'publish' === $post->post_status ) ) && self::is_related_post( $post ) ) {
			self::bump();
		}
	}

	/**
	 * A post was deleted without passing through the trash.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 */
	public static function on_deleted_post( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && self::is_related_post( $post ) ) {
			self::bump();
		}
	}

	/**
	 * A post's terms were set.
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms.
	 * @param array  $tt_ids     Term taxonomy IDs now set.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Whether terms were appended.
	 * @param array  $old_tt_ids Term taxonomy IDs set before.
	 */
	public static function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		$new = array_map( 'intval', (array) $tt_ids );
		$old = array_map( 'intval', (array) $old_tt_ids );
		sort( $new );
		sort( $old );
		if ( $new !== $old && self::is_related_taxonomy( $taxonomy ) && self::is_shown_post( $object_id ) ) {
			self::bump();
		}
	}

	/**
	 * A term was edited or deleted.
	 *
	 * @param mixed  $term     Term ID or object.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_term_change( $term, $tt_id, $taxonomy ): void {
		if ( self::is_related_taxonomy( $taxonomy ) ) {
			self::bump();
		}
	}

	/**
	 * A term's meta changed, such as its tag label.
	 *
	 * @param mixed $meta_ids Meta ID or IDs.
	 * @param int   $term_id  Term ID.
	 */
	public static function on_term_meta_change( $meta_ids, $term_id ): void {
		$term = get_term( (int) $term_id );
		if ( $term instanceof \WP_Term && self::is_related_taxonomy( $term->taxonomy ) ) {
			self::bump();
		}
	}

	/**
	 * Post meta an item shows changed on a published post.
	 *
	 * @param mixed  $meta_ids  Meta ID or IDs.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 */
	public static function on_post_meta_change( $meta_ids, $object_id, $meta_key ): void {
		if ( ! is_string( $meta_key ) ) {
			return;
		}
		foreach ( self::POST_META_PREFIXES as $prefix ) {
			if ( str_starts_with( $meta_key, $prefix ) ) {
				if ( self::is_shown_post( $object_id ) ) {
					self::bump();
				}
				return;
			}
		}
	}

	/**
	 * A user who can write posts changed, or a user was deleted.
	 *
	 * @param int $user_id User ID.
	 */
	public static function on_user_change( $user_id ): void {
		if ( 'deleted_user' === current_action() || user_can( (int) $user_id, 'edit_posts' ) ) {
			self::bump();
		}
	}
}
