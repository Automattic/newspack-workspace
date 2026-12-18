<?php
/**
 * Content_Loop_Controller file.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks\REST;

use Newspack_Content_Blocks\Blocks;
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
	 * Register the route on `rest_api_init`.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
	}

	/**
	 * Register the route, while v2 is on.
	 */
	public static function register_route(): void {
		if ( Content_Loop::is_enabled() ) {
			( new self() )->register_routes();
		}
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
		$contents   = self::get_location_contents( (int) $request->get_param( 'post_id' ), (string) $request->get_param( 'template' ) );
		$block      = self::find_block_in( $contents, (string) $request->get_param( 'loop_id' ) );
		$item_block = $block ? self::get_item_block( $block ) : null;
		if ( ! $item_block ) {
			return new \WP_Error( 'newspack_content_blocks_loop_not_found', __( 'Content Loop not found.', 'newspack-content-blocks' ), [ 'status' => 400 ] );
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
		$exclude_ids = Blocks::should_deduplicate_block( $attributes ) ? array_map( 'intval', (array) $request->get_param( 'exclude_ids' ) ) : [];

		$args                   = Blocks::build_articles_query( $attributes, Content_Loop::PARENT_BLOCK );
		list( $query, $offset ) = Load_More::continue_after_shown( $args, $exclude_ids, (int) $request->get_param( 'shown_count' ), (int) $request->get_param( 'last_shown_id' ), $offset );
		$posts_query            = new \WP_Query( $query );

		$ids   = array_map( 'intval', wp_list_pluck( $posts_query->posts, 'ID' ) );
		$items = [];
		foreach ( $ids as $id ) {
			$items[] = [ 'html' => Content_Loop::render_items( [ $id ], $item_block ) ];
		}

		$next = '';
		if ( $posts_query->found_posts > $offset + $posts_query->post_count ) {
			$next = add_query_arg(
				map_deep(
					array_filter(
						[
							'loop_id'          => $request->get_param( 'loop_id' ),
							'post_id'          => $request->get_param( 'post_id' ),
							'template'         => $request->get_param( 'template' ),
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

		return rest_ensure_response(
			[
				'items' => $items,
				'ids'   => $ids,
				'next'  => $next,
			]
		);
	}

	/**
	 * Whether the route can find a block where a request says it lives.
	 *
	 * @param int    $post_id     Post ID, or 0.
	 * @param string $template_id Block template ID, or ''.
	 * @param string $loop_id     Loop ID.
	 * @return bool
	 */
	public static function can_find_block( int $post_id, string $template_id, string $loop_id ): bool {
		return null !== self::find_block_in( self::get_location_contents( $post_id, $template_id ), $loop_id );
	}

	/**
	 * Find a v2 block by its loop ID in saved contents.
	 *
	 * @param string[] $contents Saved contents, searched in order.
	 * @param string   $loop_id  Loop ID.
	 * @return array|null Parsed block.
	 */
	private static function find_block_in( array $contents, string $loop_id ): ?array {
		foreach ( $contents as $content ) {
			$block = Content_Loop::find_block( parse_blocks( $content ), $loop_id );
			if ( $block ) {
				return $block;
			}
		}
		return null;
	}

	/**
	 * Saved content where the block may live: the post a single view shows, if
	 * the visitor can read it, and the block template.
	 *
	 * @param int    $post_id     Post ID, or 0.
	 * @param string $template_id Block template ID, or ''.
	 * @return string[]
	 */
	private static function get_location_contents( int $post_id, string $template_id ): array {
		$contents = [];
		$post     = $post_id ? get_post( $post_id ) : null;
		if ( $post && ( ( is_post_publicly_viewable( $post ) && ! post_password_required( $post ) ) || current_user_can( 'read_post', $post->ID ) ) ) {
			$contents[] = $post->post_content;
		}
		if ( '' !== $template_id && function_exists( 'get_block_template' ) ) {
			$template = get_block_template( $template_id, 'wp_template' );
			if ( $template && is_string( $template->content ) ) {
				$contents[] = $template->content;
			}
		}
		return $contents;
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
