<?php
/**
 * Content_Loop_Controller file.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks\REST;

use Newspack_Content_Blocks\Blocks;
use Newspack_Content_Blocks\Cache_Generation;
use Newspack_Content_Blocks\Caching;
use Newspack_Content_Blocks\Content_Loop;
use Newspack_Content_Blocks\Contextual_Query;
use Newspack_Content_Blocks\Load_More;

defined( 'ABSPATH' ) || exit;

/**
 * Load more posts for a Content Loop v2 block. The block is looked up by its
 * loop ID in saved content; nothing about its query or layout comes from the
 * request.
 */
final class Content_Loop_Controller extends \WP_REST_Controller {

	/**
	 * Cache group of Load more responses.
	 */
	const CACHE_GROUP = 'newspack_blocks-load-more';

	/**
	 * Parsed saved content of the places blocks live looked at this request,
	 * by post ID or template ID.
	 *
	 * @var array<string, array>
	 */
	private static $locations = [];

	/**
	 * Register the route on `rest_api_init`.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
	}

	/**
	 * Register the route.
	 */
	public static function register_route(): void {
		( new self() )->register_routes();
	}

	/**
	 * Constructs the controller.
	 */
	public function __construct() {
		$this->namespace = 'newspack-content-blocks/v1';
		$this->rest_base = 'content-loop';
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'loop_id'          => [
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Za-z0-9_-]{1,64}$',
						],
						'post_id'          => [
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						],
						'template'         => [
							'type'    => 'string',
							'pattern' => '^([^/]+//[^/]+)?$',
							'default' => '',
						],
						'source'           => [
							'type'    => 'string',
							'enum'    => [ '', 'post', 'template' ],
							'default' => '',
						],
						'exclude_ids'      => [
							'type'     => 'array',
							'default'  => [],
							'maxItems' => 1000,
							'items'    => [
								'type' => 'integer',
							],
						],
						'shown_count'      => [
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => Load_More::MAX_SHOWN_COUNT,
							'default' => 0,
						],
						'last_shown_id'    => [
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => PHP_INT_MAX,
							'default' => 0,
						],
						'contextualQuery'  => [
							'type'              => 'object',
							'default'           => [],
							'sanitize_callback' => [ Contextual_Query::class, 'sanitize_context' ],
						],
						'contextualOffset' => [
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => Load_More::MAX_CONTEXTUAL_OFFSET,
							'default' => 0,
						],
					],
				],
			]
		);
	}

	/**
	 * Render the posts after those a block shows.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ): \WP_REST_Response|\WP_Error {
		$generation   = Cache_Generation::get();
		$location_key = self::get_location_cache_key( $request );
		if ( null !== $location_key ) {
			$location = self::get_valid_entry( Caching::get_entry( $location_key, self::CACHE_GROUP ), $generation );
			if ( null !== $location && is_array( $location['data'] ?? null ) ) {
				$cached = self::get_valid_entry( Caching::get_entry( self::get_response_cache_key( $request, $location['data'] ), self::CACHE_GROUP ), $generation );
				if ( null !== $cached && is_array( $cached['data'] ?? null ) ) {
					return self::with_cache_headers( rest_ensure_response( $cached['data'] ), $request, self::get_remaining_lifetime( $cached ) );
				}
			}
		}

		$post_id     = (int) $request->get_param( 'post_id' );
		$template_id = (string) $request->get_param( 'template' );
		$contents    = self::get_location_contents( $post_id, $template_id );
		$source      = self::get_source_content( $post_id, $template_id, self::get_source( $request ) );
		$block       = null === $source ? null : Content_Loop::find_block( parse_blocks( $source ), (string) $request->get_param( 'loop_id' ) );
		$item_block  = $block ? self::get_item_block( $block ) : null;
		if ( ! $item_block ) {
			return new \WP_Error( 'newspack_content_blocks_loop_not_found', __( 'Content Loop not found.', 'newspack-content-blocks' ), [ 'status' => 404 ] );
		}

		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( Content_Loop::PARENT_BLOCK );
		$attributes = $block_type->prepare_attributes_for_render( $block['attrs'] ?? [] );

		$is_contextual = Contextual_Query::is_contextual( $attributes );
		$offset        = 0;
		if ( $is_contextual ) {
			$attributes['contextualQuery'] = $request->get_param( 'contextualQuery' );
			$stack                         = [];
			foreach ( $contents as $content ) {
				$stack = array_merge( $stack, Contextual_Query::get_contextual_blocks_in( $content ) );
			}
			$attributes = Contextual_Query::with_stack_order( $attributes, $stack );
			$offset     = (int) $request->get_param( 'contextualOffset' );
		}
		$deduplicate = Blocks::should_deduplicate_block( $attributes );
		$exclude_ids = $deduplicate ? array_map( 'intval', (array) $request->get_param( 'exclude_ids' ) ) : [];

		$args        = Blocks::build_articles_query( $attributes, Content_Loop::PARENT_BLOCK );
		$shown_count = (int) $request->get_param( 'shown_count' );
		$ids         = [];
		$items       = [];
		$next        = '';
		if ( $offset + $shown_count < Load_More::count_posts( $args ) ) {
			list( $query, $offset ) = Load_More::continue_after_shown( $args, $exclude_ids, $shown_count, (int) $request->get_param( 'last_shown_id' ), $offset );
			$posts_query            = new \WP_Query( $query );
			Content_Loop::prime_items( $posts_query, $item_block['innerBlocks'] ?? [] );

			$ids = array_map( 'intval', wp_list_pluck( $posts_query->posts, 'ID' ) );
			foreach ( $ids as $id ) {
				$items[] = [ 'html' => Content_Loop::render_items( [ $id ], $item_block, true ) ];
			}
		}

		if ( isset( $posts_query ) && $posts_query->found_posts > $offset + $posts_query->post_count ) {
			$next = add_query_arg(
				map_deep(
					array_filter(
						[
							'loop_id'          => $request->get_param( 'loop_id' ),
							'post_id'          => $request->get_param( 'post_id' ),
							'template'         => $request->get_param( 'template' ),
							'source'           => self::get_source( $request ),
							'contextualQuery'  => $is_contextual ? $request->get_param( 'contextualQuery' ) : null,
							'contextualOffset' => $is_contextual ? $request->get_param( 'contextualOffset' ) : null,
						],
						function ( $value ) {
							return null !== $value && '' !== $value && [] !== $value;
						}
					),
					'rawurlencode'
				),
				rest_url( Content_Loop::REST_ROUTE )
			);
		}

		$data = [
			'items' => $items,
			'ids'   => $ids,
			'next'  => $next,
		];
		if ( null !== $location_key ) {
			$uses = [
				'contextual'  => $is_contextual,
				'deduplicate' => $deduplicate,
			];
			foreach ( [
				$location_key => $uses,
				self::get_response_cache_key( $request, $uses ) => $data,
			] as $key => $value ) {
				Caching::set_entry(
					$key,
					[
						'timestamp_generated' => time(),
						'generation'          => $generation,
						'data'                => $value,
					],
					self::CACHE_GROUP,
					Caching::get_cache_time()
				);
			}
		}
		return self::with_cache_headers( rest_ensure_response( $data ), $request, Caching::get_cache_time() );
	}

	/**
	 * A cache entry, if it was stored under the generation and hasn't expired.
	 *
	 * @param mixed  $entry      Cache entry.
	 * @param string $generation Current generation.
	 * @return array|null
	 */
	private static function get_valid_entry( $entry, string $generation ): ?array {
		if ( ! is_array( $entry ) || ( $entry['generation'] ?? null ) !== $generation || self::get_remaining_lifetime( $entry ) <= 0 ) {
			return null;
		}
		return $entry;
	}

	/**
	 * Seconds a cache entry has left.
	 *
	 * @param array $entry Cache entry.
	 * @return int
	 */
	private static function get_remaining_lifetime( array $entry ): int {
		return max( 0, (int) ( $entry['timestamp_generated'] ?? 0 ) + Caching::get_cache_time() - time() );
	}

	/**
	 * Cache key of what a request's location says about its block: whether it
	 * is contextual and deduplicates, which decides the parameters its
	 * responses depend on. Null when responses aren't cached: for signed-in
	 * visitors, where Content Loop v2 isn't available, when block caching is
	 * off, without a persistent object cache, as each entry would add option
	 * rows any visitor could mint, and for a password-protected post, whose
	 * blocks a cached response would show to visitors without the password.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return string|null
	 */
	private static function get_location_cache_key( $request ): ?string {
		if ( is_user_logged_in() || Caching::get_cache_time() <= 0 || ! wp_using_ext_object_cache() || ! Content_Loop::is_available() ) {
			return null;
		}
		if ( self::has_password( $request ) ) {
			return null;
		}
		$location = [
			(string) $request->get_param( 'loop_id' ),
			(int) $request->get_param( 'post_id' ),
			(string) $request->get_param( 'template' ),
			self::get_source( $request ),
		];
		return 'np_load_more_loop_' . md5( (string) wp_json_encode( $location ) );
	}

	/**
	 * Whether the post a request names is password-protected.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	private static function has_password( $request ): bool {
		$post_id = (int) $request->get_param( 'post_id' );
		$post    = $post_id ? get_post( $post_id ) : null;
		return $post && '' !== $post->post_password;
	}

	/**
	 * Cache key of a request's response, from the parameters its block uses.
	 * A response depends only on those and the site's content, which the cache
	 * generation follows.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param array            $uses    Whether the block is contextual and deduplicates.
	 * @return string
	 */
	private static function get_response_cache_key( $request, array $uses ): string {
		$exclude_ids = [];
		if ( ! empty( $uses['deduplicate'] ) ) {
			$exclude_ids = array_values( array_unique( array_map( 'intval', (array) $request->get_param( 'exclude_ids' ) ) ) );
			sort( $exclude_ids );
		}
		$is_contextual = ! empty( $uses['contextual'] );
		$params        = [
			(string) $request->get_param( 'loop_id' ),
			(int) $request->get_param( 'post_id' ),
			(string) $request->get_param( 'template' ),
			self::get_source( $request ),
			$exclude_ids,
			(int) $request->get_param( 'shown_count' ),
			(int) $request->get_param( 'last_shown_id' ),
			$is_contextual ? $request->get_param( 'contextualQuery' ) : [],
			$is_contextual ? (int) $request->get_param( 'contextualOffset' ) : 0,
		];
		return 'np_load_more_' . md5( (string) wp_json_encode( $params ) );
	}

	/**
	 * Let browsers and caching proxies keep a response for signed-out visitors
	 * as long as the server would keep it, unless the post it names is
	 * password-protected. A page cache such as Batcache keeps responses for its
	 * own max_age, which can outlast this one.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_REST_Request  $request  Request object.
	 * @param int               $max_age  Seconds.
	 * @return \WP_REST_Response
	 */
	private static function with_cache_headers( \WP_REST_Response $response, $request, int $max_age ): \WP_REST_Response {
		if ( ! is_user_logged_in() && Caching::get_cache_time() > 0 && Content_Loop::is_available() && ! self::has_password( $request ) ) {
			$response->header( 'Cache-Control', 'public, max-age=' . $max_age );
		}
		return $response;
	}

	/**
	 * Whether the route can find a block where a request says it lives.
	 *
	 * @param int    $post_id     Post ID, or 0.
	 * @param string $template_id Block template ID, or ''.
	 * @param string $source      Where the block lives: 'post' or 'template'.
	 * @param string $loop_id     Loop ID.
	 * @return bool
	 */
	public static function can_find_block( int $post_id, string $template_id, string $source, string $loop_id ): bool {
		$key = 'template' === $source ? 'template|' . $template_id : 'post|' . $post_id;
		if ( ! array_key_exists( $key, self::$locations ) ) {
			$content                 = self::get_source_content( $post_id, $template_id, $source );
			self::$locations[ $key ] = null === $content ? [] : parse_blocks( $content );
		}
		return null !== Content_Loop::find_block( self::$locations[ $key ], $loop_id );
	}

	/**
	 * Where a request says its block lives: 'post' or 'template'. Requests that
	 * don't say, made before blocks named it, mean the post when they name one.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return string
	 */
	private static function get_source( $request ): string {
		$source = (string) $request->get_param( 'source' );
		if ( '' !== $source ) {
			return $source;
		}
		return (int) $request->get_param( 'post_id' ) > 0 ? 'post' : 'template';
	}

	/**
	 * Saved content of the place a block lives: the post a single view shows,
	 * if the visitor can read it, or the block template.
	 *
	 * @param int    $post_id     Post ID, or 0.
	 * @param string $template_id Block template ID, or ''.
	 * @param string $source      'post' or 'template'.
	 * @return string|null
	 */
	private static function get_source_content( int $post_id, string $template_id, string $source ): ?string {
		return 'template' === $source ? self::get_template_content( $template_id ) : self::get_post_content( $post_id );
	}

	/**
	 * Saved content around the block: the post a single view shows, if the
	 * visitor can read it, and the block template. A contextual block's place
	 * among contextual blocks spans both.
	 *
	 * @param int    $post_id     Post ID, or 0.
	 * @param string $template_id Block template ID, or ''.
	 * @return string[]
	 */
	private static function get_location_contents( int $post_id, string $template_id ): array {
		return array_values( array_filter( [ self::get_post_content( $post_id ), self::get_template_content( $template_id ) ], 'is_string' ) );
	}

	/**
	 * Saved content of the post a single view shows, if the visitor can read it.
	 *
	 * @param int $post_id Post ID, or 0.
	 * @return string|null
	 */
	private static function get_post_content( int $post_id ): ?string {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( $post && ( ( is_post_publicly_viewable( $post ) && ! post_password_required( $post ) ) || current_user_can( 'read_post', $post->ID ) ) ) {
			return $post->post_content;
		}
		return null;
	}

	/**
	 * Saved content of a block template.
	 *
	 * @param string $template_id Block template ID, or ''.
	 * @return string|null
	 */
	private static function get_template_content( string $template_id ): ?string {
		if ( '' === $template_id || ! function_exists( 'get_block_template' ) ) {
			return null;
		}
		$template = get_block_template( $template_id, 'wp_template' );
		return $template && is_string( $template->content ) ? $template->content : null;
	}

	/**
	 * The item template of a parsed v2 block.
	 *
	 * @param array $block Parsed v2 block.
	 * @return array|null
	 */
	private static function get_item_block( array $block ) {
		foreach ( $block['innerBlocks'] ?? [] as $inner_block ) {
			if ( Content_Loop::ITEM_BLOCK === $inner_block['blockName'] ) {
				return $inner_block;
			}
		}
		return null;
	}
}
