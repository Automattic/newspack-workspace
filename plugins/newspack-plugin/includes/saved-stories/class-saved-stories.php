<?php
/**
 * Saved stories: a reader's own list of stories to come back to.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Blocks\Avatar\Avatar_Block;
use Newspack\Blocks\Byline\Byline_Block;
use Newspack\Blocks\Byline\Byline_Sponsors;

defined( 'ABSPATH' ) || exit;

/**
 * Stores each reader's saved stories.
 *
 * Every story is its own user meta row, holding the post ID and the time it was
 * saved, so two saves arriving together both land. The rows are kept out of
 * Reader_Data on purpose: its keys can feed access rules, segments and
 * integrations, and a reading list must feed none of them.
 */
final class Saved_Stories {
	/**
	 * User meta key, prefixed per site.
	 */
	const META_KEY = 'newspack_saved_story';

	/**
	 * The most stories a reader can save. The whole list loads with the reader's
	 * user meta, so it needs a ceiling. A save past it is refused with a message:
	 * dropping the oldest story would lose something the reader chose to keep.
	 */
	const MAX_STORIES = 1000;

	/**
	 * Stories per page of the list.
	 */
	const PER_PAGE = 20;

	/**
	 * Orders the list can be read in.
	 */
	const ORDER_NEWEST = 'newest';
	const ORDER_OLDEST = 'oldest';
	const ORDER_TITLE  = 'title';

	/**
	 * Words in an excerpt made from a story's text. The page shows two lines of it.
	 */
	const EXCERPT_WORDS = 40;

	/**
	 * Size of an author's avatar, in pixels.
	 */
	const AVATAR_SIZE = 24;

	/**
	 * Personal data exporter and eraser ID.
	 */
	const PRIVACY_ID = 'newspack-saved-stories';

	/**
	 * Stories per page of the personal data export.
	 */
	const EXPORT_PER_PAGE = 100;

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'newspack_session_hydration_response', [ __CLASS__, 'add_to_hydration' ], 10, 2 );
		\add_action( 'remove_user_from_blog', [ __CLASS__, 'delete_for_site' ], 10, 2 );
		\add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporter' ] );
		\add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_eraser' ] );
	}

	/**
	 * Whether saving can work on this site: readers need accounts, and My Account
	 * v1 to find their stories in.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return Reader_Activation::is_enabled()
			&& function_exists( 'wc_get_account_endpoint_url' )
			&& version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' );
	}

	/**
	 * Post types a reader can save.
	 *
	 * @return string[]
	 */
	public static function get_post_types(): array {
		$post_types = array_diff(
			array_filter( \get_post_types( [ 'public' => true ] ), 'is_post_type_viewable' ),
			[ 'page', 'attachment', 'product' ]
		);

		/**
		 * Filters the post types a reader can save. Pages, media and products are
		 * left out by default, since they aren't stories.
		 *
		 * @param string[] $post_types Post type names.
		 */
		return array_values( (array) \apply_filters( 'newspack_saved_stories_post_types', array_values( $post_types ) ) );
	}

	/**
	 * Whether a post is a story readers can save: published, public, and of a type
	 * that can be saved. A gate in front of the story makes no difference.
	 *
	 * @param \WP_Post|int|null $post Post.
	 * @return bool
	 */
	public static function can_save_post( $post ): bool {
		$post = $post ? \get_post( $post ) : null;
		return $post instanceof \WP_Post
			&& 'publish' === $post->post_status
			&& \is_post_publicly_viewable( $post )
			&& in_array( $post->post_type, self::get_post_types(), true );
	}

	/**
	 * The user meta key for a site. User meta is shared across a network, and post
	 * IDs aren't.
	 *
	 * @param int|null $site_id Site ID. Defaults to the current site.
	 * @return string
	 */
	public static function get_meta_key( ?int $site_id = null ): string {
		global $wpdb;
		return $wpdb->get_blog_prefix( $site_id ) . self::META_KEY;
	}

	/**
	 * Every story a reader saved, published or not.
	 *
	 * @param int    $user_id User ID.
	 * @param string $order   ORDER_NEWEST or ORDER_OLDEST, by when they were saved.
	 * @return array<int, int> Timestamps, keyed by post ID.
	 */
	public static function get_saved( int $user_id, string $order = self::ORDER_NEWEST ): array {
		$saved = [];
		foreach ( self::get_rows( $user_id ) as $row ) {
			[ $post_id, $saved_at ] = self::parse_row( $row );
			if ( $post_id && ! isset( $saved[ $post_id ] ) ) {
				$saved[ $post_id ] = $saved_at;
			}
		}
		$saved = array_reverse( $saved, true );
		arsort( $saved );
		return self::ORDER_OLDEST === $order ? array_reverse( $saved, true ) : $saved;
	}

	/**
	 * Whether any reader of this site has saved stories.
	 *
	 * @return bool
	 */
	public static function has_any(): bool {
		return ! empty(
			\get_users(
				[
					'meta_key'    => self::get_meta_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row, on a settings screen.
					'number'      => 1,
					'fields'      => 'ID',
					'count_total' => false,
				]
			)
		);
	}

	/**
	 * Whether a reader saved a story.
	 *
	 * @param int $user_id User ID.
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_saved( int $user_id, int $post_id ): bool {
		return isset( self::get_saved( $user_id )[ $post_id ] );
	}

	/**
	 * Save a story. Saving one that is already saved keeps its original date.
	 *
	 * @param int $user_id  User ID.
	 * @param int $post_id  Post ID.
	 * @param int $saved_at When it was saved, to put back a story the reader just removed. Defaults to now.
	 * @return int|\WP_Error When the story was saved, or why it wasn't.
	 */
	public static function save( int $user_id, int $post_id, int $saved_at = 0 ) {
		if ( ! self::can_save_post( $post_id ) ) {
			return new \WP_Error( 'newspack_saved_stories_invalid_story', __( 'This story can\'t be saved.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		$saved = self::get_saved( $user_id );
		if ( isset( $saved[ $post_id ] ) ) {
			return $saved[ $post_id ];
		}
		if ( count( $saved ) >= self::MAX_STORIES && ! self::prune_deleted_posts( $user_id, array_keys( $saved ) ) ) {
			return new \WP_Error(
				'newspack_saved_stories_limit',
				sprintf(
					/* translators: %s: the most stories a reader can save. */
					__( 'You\'ve saved %s stories, which is the limit. Remove one in My Account to save another.', 'newspack-plugin' ),
					\number_format_i18n( self::MAX_STORIES )
				),
				[ 'status' => 409 ]
			);
		}
		$now      = time();
		$saved_at = $saved_at > 0 ? min( $saved_at, $now ) : $now;
		if ( ! \add_user_meta( $user_id, self::get_meta_key(), $post_id . ':' . $saved_at ) ) {
			return new \WP_Error( 'newspack_saved_stories_failed', __( 'Couldn\'t save this story. Try again.', 'newspack-plugin' ), [ 'status' => 500 ] );
		}
		return $saved_at;
	}

	/**
	 * Remove a saved story. Removing one that isn't saved does nothing.
	 *
	 * @param int $user_id User ID.
	 * @param int $post_id Post ID.
	 * @return int When it had been saved, or 0 if it wasn't.
	 */
	public static function remove( int $user_id, int $post_id ): int {
		$saved_at = self::get_saved( $user_id )[ $post_id ] ?? 0;
		foreach ( self::get_rows( $user_id ) as $row ) {
			if ( self::parse_row( $row )[0] === $post_id ) {
				\delete_user_meta( $user_id, self::get_meta_key(), $row );
			}
		}
		return $saved_at;
	}

	/**
	 * Part of a reader's list, with what a page needs to show each story. Stories
	 * that are no longer published are left out, but stay saved.
	 *
	 * @param int    $user_id User ID.
	 * @param string $order   ORDER_NEWEST, ORDER_OLDEST or ORDER_TITLE.
	 * @param int    $offset  Stories to skip.
	 * @param int    $number  Stories to return.
	 * @return array{stories: array[], total: int} The stories, and how many the list holds in all.
	 */
	public static function get_stories( int $user_id, string $order = self::ORDER_NEWEST, int $offset = 0, int $number = self::PER_PAGE ): array {
		$by_title  = self::ORDER_TITLE === $order;
		$saved     = self::get_saved( $user_id, $order );
		$published = $saved ? array_flip( self::get_published_ids( array_keys( $saved ), $by_title ) ) : [];
		$visible   = $by_title ? array_replace( $published, array_intersect_key( $saved, $published ) ) : array_intersect_key( $saved, $published );
		$slice     = array_slice( $visible, max( 0, $offset ), max( 0, $number ), true );
		if ( $slice ) {
			\_prime_post_caches( array_keys( $slice ), true, true );
			\_prime_post_caches( array_values( array_filter( array_map( 'get_post_thumbnail_id', array_keys( $slice ) ) ) ), false, true );
		}
		$stories = [];
		foreach ( $slice as $post_id => $saved_at ) {
			$stories[] = self::get_story_data( \get_post( $post_id ), $saved_at );
		}
		return [
			'stories' => $stories,
			'total'   => count( $visible ),
		];
	}

	/**
	 * What a page or the API needs to show a saved story. Text is plain, not HTML.
	 *
	 * @param \WP_Post $post     The story.
	 * @param int      $saved_at When it was saved.
	 * @return array{id: int, title: string, url: string, section: array|null, byline: string, avatars: string[], excerpt: string, published_at: int, published_date: string, saved_at: int, saved_date: string, image: array|null}
	 */
	public static function get_story_data( \WP_Post $post, int $saved_at ): array {
		$title        = self::to_text( \get_the_title( $post ) );
		$published_at = (int) \get_post_timestamp( $post );
		$date_format  = (string) \get_option( 'date_format' );
		return [
			'id'             => (int) $post->ID,
			'title'          => '' !== $title ? $title : __( '(no title)', 'newspack-plugin' ),
			'url'            => (string) \get_permalink( $post ),
			'section'        => self::get_section( $post ),
			'byline'         => self::to_text( Byline_Block::get_byline( [], (int) $post->ID )['html'] ),
			'avatars'        => self::get_avatars( (int) $post->ID ),
			'excerpt'        => self::get_excerpt( $post ),
			'published_at'   => $published_at,
			'published_date' => (string) \wp_date( $date_format, $published_at ),
			'saved_at'       => $saved_at,
			'saved_date'     => (string) \wp_date( $date_format, $saved_at ),
			'image'          => self::get_image( $post ),
		];
	}

	/**
	 * Add the IDs of the reader's saved stories to the session hydration response,
	 * so a page they sign in on can show what they saved.
	 *
	 * @param array $data    Response data.
	 * @param int   $user_id User ID.
	 * @return array
	 */
	public static function add_to_hydration( $data, $user_id ) {
		if ( self::is_available() ) {
			$data['saved_stories'] = array_keys( self::get_saved( (int) $user_id ) );
		}
		return $data;
	}

	/**
	 * Delete a reader's list when they are removed from a site of a network.
	 * Deleting the account deletes its user meta, this list included.
	 *
	 * @param int $user_id User ID.
	 * @param int $site_id Site ID.
	 */
	public static function delete_for_site( $user_id, $site_id ): void {
		\delete_user_meta( (int) $user_id, self::get_meta_key( (int) $site_id ) );
	}

	/**
	 * Register the personal data exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters[ self::PRIVACY_ID ] = [
			'exporter_friendly_name' => __( 'Saved Stories', 'newspack-plugin' ),
			'callback'               => [ __CLASS__, 'export_personal_data' ],
		];
		return $exporters;
	}

	/**
	 * Register the personal data eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers[ self::PRIVACY_ID ] = [
			'eraser_friendly_name' => __( 'Saved Stories', 'newspack-plugin' ),
			'callback'             => [ __CLASS__, 'erase_personal_data' ],
		];
		return $erasers;
	}

	/**
	 * Export the stories a reader saved. A story that is no longer published is
	 * listed by its ID alone, since its title is no longer public.
	 *
	 * @param string $email_address Email address of the reader.
	 * @param int    $page          Page of the export.
	 * @return array
	 */
	public static function export_personal_data( $email_address, $page = 1 ): array {
		$user   = \get_user_by( 'email', (string) $email_address );
		$saved  = $user ? self::get_saved( (int) $user->ID ) : [];
		$offset = ( max( 1, (int) $page ) - 1 ) * self::EXPORT_PER_PAGE;
		$data   = [];
		foreach ( array_slice( $saved, $offset, self::EXPORT_PER_PAGE, true ) as $post_id => $saved_at ) {
			$fields = [
				[
					'name'  => __( 'Story ID', 'newspack-plugin' ),
					'value' => $post_id,
				],
			];
			if ( self::can_save_post( $post_id ) ) {
				$fields[] = [
					'name'  => __( 'Title', 'newspack-plugin' ),
					'value' => self::to_text( \get_the_title( $post_id ) ),
				];
				$fields[] = [
					'name'  => __( 'URL', 'newspack-plugin' ),
					'value' => (string) \get_permalink( $post_id ),
				];
			}
			$fields[] = [
				'name'  => __( 'Date Saved', 'newspack-plugin' ),
				'value' => (string) \wp_date( \get_option( 'date_format' ) . ' ' . \get_option( 'time_format' ), $saved_at ),
			];
			$data[]   = [
				'group_id'    => self::PRIVACY_ID,
				'group_label' => __( 'Saved Stories', 'newspack-plugin' ),
				'item_id'     => 'saved-story-' . $post_id,
				'data'        => $fields,
			];
		}
		return [
			'data' => $data,
			'done' => count( $saved ) <= $offset + self::EXPORT_PER_PAGE,
		];
	}

	/**
	 * Erase the stories a reader saved.
	 *
	 * @param string $email_address Email address of the reader.
	 * @return array
	 */
	public static function erase_personal_data( $email_address ): array {
		$user = \get_user_by( 'email', (string) $email_address );
		return [
			'items_removed'  => $user && \delete_user_meta( (int) $user->ID, self::get_meta_key() ),
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
	}

	/**
	 * A reader's stored rows, oldest first.
	 *
	 * @param int $user_id User ID.
	 * @return string[]
	 */
	private static function get_rows( int $user_id ): array {
		$rows = $user_id > 0 ? \get_user_meta( $user_id, self::get_meta_key(), false ) : [];
		return is_array( $rows ) ? array_filter( $rows, 'is_string' ) : [];
	}

	/**
	 * Read a stored row.
	 *
	 * @param string $row Row, as 'post ID:timestamp'.
	 * @return int[] Post ID and timestamp, or zeros when the row is unreadable.
	 */
	private static function parse_row( string $row ): array {
		return preg_match( '/^(\d+):(\d+)$/', $row, $matches ) ? [ (int) $matches[1], (int) $matches[2] ] : [ 0, 0 ];
	}

	/**
	 * Which of some posts are published stories.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @param bool  $by_title Whether to order them by title.
	 * @return int[]
	 */
	private static function get_published_ids( array $post_ids, bool $by_title = false ): array {
		return array_map(
			'intval',
			\get_posts(
				[
					'post__in'            => $post_ids,
					'post_type'           => self::get_post_types(),
					'post_status'         => 'publish',
					'posts_per_page'      => count( $post_ids ),
					'orderby'             => $by_title ? 'title' : 'none',
					'order'               => 'ASC',
					'fields'              => 'ids',
					'ignore_sticky_posts' => true,
				]
			)
		);
	}

	/**
	 * Forget saved stories whose posts were permanently deleted, which the reader
	 * can no longer see or remove.
	 *
	 * @param int   $user_id  User ID.
	 * @param int[] $post_ids The reader's saved post IDs.
	 * @return bool Whether any were removed.
	 */
	private static function prune_deleted_posts( int $user_id, array $post_ids ): bool {
		\_prime_post_caches( $post_ids, false, false );
		$deleted = array_filter( $post_ids, fn( $post_id ) => ! \get_post( $post_id ) );
		foreach ( $deleted as $post_id ) {
			self::remove( $user_id, $post_id );
		}
		return ! empty( $deleted );
	}

	/**
	 * The story's section: its primary category, or else its first.
	 *
	 * @param \WP_Post $post The story.
	 * @return array{name: string, url: string}|null
	 */
	private static function get_section( \WP_Post $post ): ?array {
		$category = Primary_Category::get( (int) $post->ID );
		if ( ! $category ) {
			$categories = \get_the_category( $post->ID );
			$category   = $categories ? $categories[0] : null;
		}
		if ( ! $category instanceof \WP_Term ) {
			return null;
		}
		return [
			'name' => self::to_text( $category->name ),
			'url'  => (string) \get_category_link( $category ),
		];
	}

	/**
	 * The avatars of the authors the story credits: none when a sponsor takes their
	 * place, or when the site doesn't show avatars.
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Image URLs.
	 */
	private static function get_avatars( int $post_id ): array {
		if ( ! \get_option( 'show_avatars' ) || Byline_Sponsors::replaces_authors( Byline_Sponsors::get( $post_id ) ) ) {
			return [];
		}
		$urls = array_map(
			fn( $author ) => \get_avatar_url(
				$author->ID,
				[ 'size' => 2 * self::AVATAR_SIZE ] + ( 'guest-author' === ( $author->type ?? '' ) ? [ 'user_type' => 'guest-user' ] : [] )
			),
			Avatar_Block::get_avatar_authors( $post_id )
		);
		return array_values( array_filter( $urls ) );
	}

	/**
	 * The story's excerpt. A story behind a gate only gets one written by hand, never
	 * one made from its text, whoever is reading. Blocks hidden from the public are
	 * left out of the text for the same reason.
	 *
	 * @param \WP_Post $post The story.
	 * @return string
	 */
	private static function get_excerpt( \WP_Post $post ): string {
		if ( '' !== $post->post_password ) {
			return '';
		}
		if ( '' !== trim( $post->post_excerpt ) ) {
			return self::to_text( \strip_shortcodes( $post->post_excerpt ) );
		}
		if ( Content_Gate::post_has_restrictions( $post->ID ) || Content_Gate::is_post_restricted( $post->ID ) ) {
			return '';
		}
		$content = \excerpt_remove_blocks( \strip_shortcodes( Block_Visibility::strip_blocks_hidden_from_public( $post->post_content ) ) );
		return self::to_text( \wp_trim_words( $content, self::EXCERPT_WORDS, '…' ) );
	}

	/**
	 * The story's featured image.
	 *
	 * @param \WP_Post $post The story.
	 * @return array{id: int, url: string, alt: string}|null
	 */
	private static function get_image( \WP_Post $post ): ?array {
		$image_id = (int) \get_post_thumbnail_id( $post );
		$url      = $image_id ? \wp_get_attachment_image_url( $image_id, 'medium' ) : false;
		if ( ! $url ) {
			return null;
		}
		return [
			'id'  => $image_id,
			'url' => $url,
			'alt' => (string) \get_post_meta( $image_id, '_wp_attachment_image_alt', true ),
		];
	}

	/**
	 * Turn HTML into plain text.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function to_text( $html ): string {
		return trim( html_entity_decode( \wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' ) );
	}
}
Saved_Stories::init();
