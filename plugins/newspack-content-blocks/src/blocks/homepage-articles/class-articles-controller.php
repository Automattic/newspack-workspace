<?php
/**
 * Articles_Controller file.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks\REST;

use Newspack_Content_Blocks\API;
use Newspack_Content_Blocks\Blocks;
use Newspack_Content_Blocks\Contextual_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Class Articles_Controller.
 */
class Articles_Controller extends \WP_REST_Controller {

	/**
	 * How far either side of where Load More expects to continue it looks for the
	 * last post a block shows.
	 */
	const CONTINUATION_WINDOW = 20;

	/**
	 * Largest number of posts one block can have shown that the articles route accepts.
	 */
	const MAX_SHOWN_COUNT = 10000;

	/**
	 * Largest contextual offset the articles route accepts. Deep archive pages
	 * reach large offsets; the cap only keeps offset arithmetic in integers.
	 */
	const MAX_CONTEXTUAL_OFFSET = 1000000;

	/**
	 * Most posts the public articles route renders in one request.
	 *
	 * In its normal query mode the editor caps a block at 30 posts, but before 2025 it
	 * allowed up to 100, so saved blocks can ask for that many. The clamp in get_items()
	 * stops request input from raising the cap; site code still can, since
	 * newspack_blocks_build_articles_query runs after the clamp and may change posts_per_page.
	 */
	const MAX_POSTS_TO_SHOW = 100;

	/**
	 * Register the routes on `rest_api_init`.
	 */
	public static function init() {
		add_action(
			'rest_api_init',
			function() {
				( new self() )->register_routes();
			}
		);
	}

	/**
	 * Attribute schema.
	 *
	 * @var array
	 */
	public $attribute_schema;

	/**
	 * Constructs the controller.
	 *
	 * @access public
	 */
	public function __construct() {
		$this->namespace = 'newspack-blocks/v1';
	}

	/**
	 * Registers the necessary REST API routes.
	 *
	 * @access public
	 */
	public function register_routes() {
		// Endpoint to get articles on the front-end.
		register_rest_route(
			$this->namespace,
			'/articles',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'args'                => array_merge(
						$this->get_attribute_schema(),
						[
							'shown_count'   => [
								'type'    => 'integer',
								'minimum' => 0,
								'maximum' => self::MAX_SHOWN_COUNT,
							],
							'last_shown_id' => [
								'type'    => 'integer',
								'minimum' => 0,
								'maximum' => PHP_INT_MAX,
							],
						]
					),
					'permission_callback' => '__return_true',
				],
			]
		);

		// Endpoint to get articles in the editor, in regular/query mode.
		register_rest_route(
			$this->namespace,
			'/newspack-blocks-posts',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ API::class, 'posts_endpoint' ],
				'args'                => array_merge(
					$this->get_attribute_schema(),
					[
						'exclude' => [ // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude
							'type'    => 'array',
							'items'   => array(
								'type' => 'integer',
							),
							'default' => array(),
						],
						'include' => [
							'type'    => 'array',
							'items'   => array(
								'type' => 'integer',
							),
							'default' => array(),
						],
					]
				),
				'permission_callback' => function() {
					return current_user_can( 'edit_posts' );
				},
			]
		);

		// Endpoint to get articles for every block on a page in one request, in document order.
		register_rest_route(
			$this->namespace,
			'/newspack-blocks-posts-batch',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ API::class, 'posts_batch_endpoint' ],
				'args'                => [
					'queries'            => [
						'type'     => 'array',
						'required' => true,
						'maxItems' => API::POSTS_BATCH_MAX_QUERIES,
						// Core fills defaults for top-level args only, so the handler supplies its
						// own for these two rather than relying on the schema.
						'items'    => [
							'type'       => 'object',
							'properties' => [
								'clientId'    => [
									'type'     => 'string',
									'required' => true,
								],
								'postsQuery'  => [
									'type' => 'object',
								],
								'deduplicate' => [
									'type' => 'boolean',
								],
							],
						],
					],
					'exclude'            => [ // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude
						'type'     => 'array',
						'items'    => [
							'type' => 'integer',
						],
						// Every deduplicating query carries this list plus everything the batch has
						// matched so far, so an unbounded list here is work every query pays for.
						'maxItems' => API::POSTS_BATCH_MAX_EXCLUDE,
						'default'  => [],
					],
					'contextual_exclude' => [
						'type'     => 'array',
						'items'    => [
							'type' => 'integer',
						],
						'maxItems' => API::POSTS_BATCH_MAX_EXCLUDE,
					],
				],
				'permission_callback' => function() {
					return current_user_can( 'edit_posts' );
				},
			]
		);

		// Endpoint to get articles in the editor, in specific posts mode.
		register_rest_route(
			$this->namespace,
			'/newspack-blocks-specific-posts',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ API::class, 'specific_posts_endpoint' ],
				'args'                => [
					'search'               => [
						'sanitize_callback' => 'sanitize_text_field',
					],
					'postsToShow'          => [
						'sanitize_callback' => 'absint',
					],
					'postType'             => [
						'type'    => 'array',
						'items'   => array(
							'type' => 'string',
						),
						'default' => array(),
					],
					'includedPostStatuses' => [
						'type'    => 'array',
						'items'   => array(
							'type' => 'string',
						),
						'default' => array(),
					],
				],
				'permission_callback' => function() {
					return current_user_can( 'edit_posts' );
				},
			]
		);
	}

	/**
	 * Returns a list of rendered posts.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$page        = max( 1, (int) $request->get_param( 'page' ) );
		$exclude_ids = $request->get_param( 'exclude_ids' ) ?? [];
		$next_page   = $page + 1;
		$attributes  = wp_parse_args(
			$request->get_params() ?? [],
			wp_list_pluck( $this->get_attribute_schema(), 'default' )
		);

		// Clamp here rather than bounding the route args: an out-of-range arg is a 400, which
		// would break Load More for saved blocks, and bounds in block.json reset saved blocks.
		$attributes['postsToShow'] = min( self::MAX_POSTS_TO_SHOW, max( 1, (int) $attributes['postsToShow'] ) );
		if ( is_array( $attributes['specificPosts'] ) ) {
			$attributes['specificPosts'] = array_slice( $attributes['specificPosts'], 0, self::MAX_POSTS_TO_SHOW );
		}

		$deduplicate = $request->get_param( 'deduplicate' ) ?? 1;
		if ( ! $deduplicate ) {
			$exclude_ids = [];
		}

		// Answer early when no requested post type is allowed, and keep disallowed types
		// out of the next-page URL below.
		$attributes['postType'] = Blocks::filter_viewable_post_types( $attributes['postType'] );
		if ( empty( $attributes['postType'] ) ) {
			return self::articles_response();
		}

		$article_query_args = Blocks::build_articles_query( $attributes, apply_filters( 'newspack_blocks_block_name', 'newspack-blocks/homepage-articles' ) );

		$is_contextual = Contextual_Query::is_contextual( $attributes );
		$offset        = $is_contextual ? absint( $attributes['contextualOffset'] ?? 0 ) : 0;
		$shown_count   = $deduplicate ? $request->get_param( 'shown_count' ) : null;
		$uses_offset   = $is_contextual || null !== $shown_count;

		if ( null !== $shown_count ) {
			// The script sends only posts shown outside the block, and how many the block
			// shows, so the request stays the same size however many pages load.
			$exclude_ids = array_map( 'intval', $exclude_ids );
			if ( $is_contextual && $offset > 0 && ! empty( $exclude_ids ) ) {
				$offset -= self::count_shown_before_offset( $article_query_args, $offset, $exclude_ids );
			}
			$query  = array_merge(
				$article_query_args,
				[
					'post__not_in' => array_values( array_unique( array_merge( $article_query_args['post__not_in'] ?? [], $exclude_ids ) ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				]
			);
			$offset = self::find_continuation( $query, $offset + absint( $shown_count ), absint( $request->get_param( 'last_shown_id' ) ) );
		} elseif ( ! empty( $exclude_ids ) ) {
			// Kept for cached front-end scripts that predate shown_count.
			// If using exclude_ids, don't worry about pagination. Just get the next postsToShow number of results without the excluded posts. Otherwise, use standard WP pagination.
			$exclude_ids = array_map( 'intval', $exclude_ids );
			if ( $is_contextual && $offset > 0 ) {
				$offset -= self::count_shown_before_offset( $article_query_args, $offset, $exclude_ids );
			}
			$query = array_merge(
				$article_query_args,
				[
					'post__not_in' => $is_contextual ? array_merge( $article_query_args['post__not_in'] ?? [], $exclude_ids ) : $exclude_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				]
			);
		} elseif ( $is_contextual ) {
			$offset += ( $page - 1 ) * max( 1, (int) $attributes['postsToShow'] );
			$query   = $article_query_args;
		} else {
			$query = array_merge(
				$article_query_args,
				[
					'paged' => $page,
				]
			);
		}
		if ( $uses_offset ) {
			$query['offset']        = $offset;
			$query['no_found_rows'] = false;
		}

		// Run Query.
		$article_query = new \WP_Query( $query );

		// Defaults.
		$items    = [];
		$ids      = [];
		$next_url = '';

		Blocks::filter_excerpt( $attributes );

		// The Loop.
		while ( $article_query->have_posts() ) {
			$article_query->the_post();
			$html = Blocks::template_inc(
				__DIR__ . '/templates/article.php',
				[
					'attributes' => $attributes,
				]
			);

			$items[]['html'] = $html;
			$ids[]           = get_the_ID();
		}

		Blocks::remove_excerpt_filter();

		// Offset queries compare the total with the offset; paged ones count pages, with exclude_ids leaving only unseen posts.
		if ( $uses_offset ) {
			$show_next_button = $article_query->found_posts > $offset + $article_query->post_count;
		} else {
			$show_next_button = ! empty( $exclude_ids ) ? $article_query->max_num_pages > 1 : $article_query->max_num_pages > $page;
		}
		if ( $show_next_button ) {
			$next_url = add_query_arg(
				array_merge(
					array_map(
						function( $attribute ) {
							return false === $attribute ? '0' : $attribute;
						},
						$attributes
					),
					[
						'exclude_ids'     => false,
						'shown_count'     => false,
						'last_shown_id'   => false,
						'page'            => $next_page,
						'contextualQuery' => $is_contextual && ! empty( $attributes['contextualQuery'] ) ? map_deep( $attributes['contextualQuery'], 'rawurlencode' ) : false,
					]
				),
				rest_url( '/newspack-blocks/v1/articles' )
			);
		}

		return self::articles_response( $items, $ids, $next_url );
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
	private static function count_shown_before_offset( array $args, int $offset, array $exclude_ids ): int {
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

	/**
	 * Build the articles endpoint response.
	 *
	 * @param array  $items Rendered article items.
	 * @param array  $ids   Post ids in the response.
	 * @param string $next  URL for the next page, or empty string when there is none.
	 * @return \WP_REST_Response
	 */
	private static function articles_response( $items = [], $ids = [], $next = '' ) {
		return rest_ensure_response(
			[
				'items' => $items,
				'ids'   => $ids,
				'next'  => $next,
			]
		);
	}

	/**
	 * Sets up and returns attribute schema.
	 *
	 * @return array
	 */
	public function get_attribute_schema() {
		if ( empty( $this->attribute_schema ) ) {
			$block_json = json_decode(
				file_get_contents( __DIR__ . '/block.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				true
			);

			$this->attribute_schema = array_merge(
				$block_json['attributes'],
				[
					'exclude_ids'      => [
						'type'     => 'array',
						'default'  => [],
						'maxItems' => 1000,
						'items'    => [
							'type' => 'integer',
						],
					],
					'contextualQuery'  => [
						'type'              => 'object',
						'default'           => [],
						'sanitize_callback' => [ Contextual_Query::class, 'sanitize_context' ],
					],
					'contextualOffset' => [
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => self::MAX_CONTEXTUAL_OFFSET,
						'default' => 0,
					],
				]
			);
		}
		return $this->attribute_schema;
	}
}
