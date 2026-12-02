<?php
/**
 * Newspack Newsletters Subscription List Sections
 *
 * @package Newspack
 */

namespace Newspack\Newsletters;

use Newspack_Newsletters;
use Newspack_Newsletters_Subscription;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The sections that group Subscription Lists on the reader's Newsletters page.
 *
 * A section is a term in a private taxonomy on the Subscription List post type:
 * the term holds its name and description, and term meta holds the order the
 * publisher set. Lists keep their own order, within a section, in `menu_order`.
 */
class Subscription_List_Sections {

	/**
	 * Taxonomy that holds the sections.
	 */
	const TAXONOMY = 'newspack_nl_list_section';

	/**
	 * Term meta key with the section's position, starting at 1.
	 */
	const ORDER_META = 'newspack_nl_section_order';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_taxonomy' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_api_endpoints' ] );

		add_action( 'created_' . self::TAXONOMY, [ __CLASS__, 'flush_list_caches' ] );
		add_action( 'edited_' . self::TAXONOMY, [ __CLASS__, 'flush_list_caches' ] );
		add_action( 'delete_' . self::TAXONOMY, [ __CLASS__, 'flush_list_caches' ] );
		add_action( 'set_object_terms', [ __CLASS__, 'maybe_flush_list_caches_for_terms' ], 10, 6 );
	}

	/**
	 * Register the private sections taxonomy.
	 *
	 * @return void
	 */
	public static function register_taxonomy(): void {
		register_taxonomy(
			self::TAXONOMY,
			Subscription_Lists::CPT,
			[
				'labels'             => [
					'name'          => _x( 'Newsletter Sections', 'taxonomy general name', 'newspack-newsletters' ),
					'singular_name' => _x( 'Newsletter Section', 'taxonomy singular name', 'newspack-newsletters' ),
				],
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => false,
				'show_in_menu'       => false,
				'show_in_nav_menus'  => false,
				'show_in_rest'       => false,
				'show_tagcloud'      => false,
				'show_admin_column'  => false,
				'hierarchical'       => false,
				'rewrite'            => false,
				'query_var'          => false,
				'capabilities'       => [
					'manage_terms' => 'manage_options',
					'edit_terms'   => 'manage_options',
					'delete_terms' => 'manage_options',
					'assign_terms' => 'manage_options',
				],
			]
		);
	}

	/**
	 * Flush the cached lists, which carry each list's section name.
	 *
	 * @return void
	 */
	public static function flush_list_caches(): void {
		Subscription_Lists::flush_cache();
		Newspack_Newsletters_Subscription::clear_lists_cache();
	}

	/**
	 * Flush the cached lists when a list moves between sections.
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms. Unused.
	 * @param array  $tt_ids     Term taxonomy IDs. Unused.
	 * @param string $taxonomy   Taxonomy slug.
	 * @return void
	 */
	public static function maybe_flush_list_caches_for_terms( int $object_id, array $terms, array $tt_ids, string $taxonomy ): void {
		if ( self::TAXONOMY === $taxonomy ) {
			self::flush_list_caches();
		}
	}

	/**
	 * A section name as core stores it in the term: sanitized, then escaped.
	 *
	 * @param string $name Section name.
	 * @return string
	 */
	private static function stored_name( string $name ): string {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return '';
		}
		return trim( wp_unslash( sanitize_term_field( 'name', wp_slash( $name ), 0, self::TAXONOMY, 'db' ) ) );
	}

	/**
	 * Convert a term to the section shape used by the REST API and the reader's page.
	 *
	 * @param \WP_Term $term Section term.
	 * @return array {
	 *     @type int    $id          Term ID.
	 *     @type string $name        Section name, unescaped.
	 *     @type string $description Section description, unescaped.
	 *     @type int    $order       Position, starting at 1. 0 when never ordered.
	 * }
	 */
	private static function term_to_array( \WP_Term $term ): array {
		return [
			'id'          => (int) $term->term_id,
			'name'        => wp_specialchars_decode( $term->name, ENT_QUOTES ),
			'description' => wp_specialchars_decode( $term->description, ENT_QUOTES ),
			'order'       => (int) get_term_meta( $term->term_id, self::ORDER_META, true ),
		];
	}

	/**
	 * Get every section, in the order the publisher set.
	 *
	 * @return array[] Sections, see term_to_array().
	 */
	public static function get_sections(): array {
		$terms = get_terms(
			[
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			]
		);
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return [];
		}
		$sections = array_map( [ __CLASS__, 'term_to_array' ], $terms );
		usort(
			$sections,
			function ( $a, $b ) {
				$a_order = $a['order'] > 0 ? $a['order'] : PHP_INT_MAX;
				$b_order = $b['order'] > 0 ? $b['order'] : PHP_INT_MAX;
				if ( $a_order !== $b_order ) {
					return $a_order <=> $b_order;
				}
				return $a['id'] <=> $b['id'];
			}
		);
		return $sections;
	}

	/**
	 * Get one section.
	 *
	 * @param int $id Term ID.
	 * @return array|null Section, see term_to_array(), or null when there is none.
	 */
	public static function get_section( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$term = get_term( $id, self::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		return self::term_to_array( $term );
	}

	/**
	 * Find a section by name, ignoring case and surrounding spaces.
	 *
	 * @param string $name       Section name.
	 * @param int    $exclude_id Term ID to skip, e.g. the section being renamed.
	 * @return int Term ID, or 0 when no section has that name.
	 */
	public static function find_by_name( string $name, int $exclude_id = 0 ): int {
		$stored = mb_strtolower( self::stored_name( $name ) );
		if ( '' === $stored ) {
			return 0;
		}
		$terms = get_terms(
			[
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			]
		);
		if ( is_wp_error( $terms ) ) {
			return 0;
		}
		foreach ( $terms as $term ) {
			if ( $exclude_id !== (int) $term->term_id && mb_strtolower( $term->name ) === $stored ) {
				return (int) $term->term_id;
			}
		}
		return 0;
	}

	/**
	 * Validate a section name.
	 *
	 * @param string $name       Section name.
	 * @param int    $exclude_id Term ID allowed to hold the name already.
	 * @return string|WP_Error Sanitized name, or error.
	 */
	private static function validate_name( string $name, int $exclude_id = 0 ): string|WP_Error {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return new WP_Error(
				'newspack_newsletters_section_invalid_name',
				__( 'Enter a section name.', 'newspack-newsletters' ),
				[ 'status' => 400 ]
			);
		}
		if ( self::find_by_name( $name, $exclude_id ) ) {
			return new WP_Error(
				'newspack_newsletters_section_exists',
				__( 'A section with this name already exists. Enter a different name.', 'newspack-newsletters' ),
				[ 'status' => 400 ]
			);
		}
		return $name;
	}

	/**
	 * Create a section at the end of the order.
	 *
	 * @param string $name        Section name.
	 * @param string $description Optional description.
	 * @return array|WP_Error The section, or error.
	 */
	public static function create_section( string $name, string $description = '' ): array|WP_Error {
		$name = self::validate_name( $name );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$result = wp_insert_term(
			wp_slash( $name ),
			self::TAXONOMY,
			[ 'description' => wp_slash( sanitize_textarea_field( $description ) ) ]
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$term_id = (int) $result['term_id'];
		update_term_meta( $term_id, self::ORDER_META, self::get_next_section_order() );
		return self::get_section( $term_id );
	}

	/**
	 * Rename a section or change its description.
	 *
	 * @param int         $id          Term ID.
	 * @param string      $name        Section name.
	 * @param string|null $description Description, or null to keep the current one.
	 * @return array|WP_Error The section, or error.
	 */
	public static function update_section( int $id, string $name, ?string $description = null ): array|WP_Error {
		$section = self::get_section( $id );
		if ( ! $section ) {
			return self::not_found_error();
		}
		$name = self::validate_name( $name, $id );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$result = wp_update_term(
			$id,
			self::TAXONOMY,
			[
				'name'        => wp_slash( $name ),
				'description' => wp_slash( sanitize_textarea_field( $description ?? $section['description'] ) ),
			]
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return self::get_section( $id );
	}

	/**
	 * Delete a section. Its lists stay, without a section.
	 *
	 * @param int $id Term ID.
	 * @return bool|WP_Error True, or error.
	 */
	public static function delete_section( int $id ): bool|WP_Error {
		if ( ! self::get_section( $id ) ) {
			return self::not_found_error();
		}
		$result = wp_delete_term( $id, self::TAXONOMY );
		if ( true !== $result ) {
			return new WP_Error(
				'newspack_newsletters_section_delete_failed',
				__( 'The section couldn’t be deleted. Try again.', 'newspack-newsletters' ),
				[ 'status' => 500 ]
			);
		}
		self::normalize_section_order();
		return true;
	}

	/**
	 * Put the sections in a new order. Sections missing from `$ids` follow, in
	 * their current order.
	 *
	 * @param int[] $ids Term IDs, in their new order.
	 * @return array[] Sections in their new order.
	 */
	public static function reorder_sections( array $ids ): array {
		$current = wp_list_pluck( self::get_sections(), 'id' );
		$ids     = array_values( array_intersect( array_unique( array_map( 'absint', $ids ) ), $current ) );
		$ordered = array_merge( $ids, array_values( array_diff( $current, $ids ) ) );
		foreach ( $ordered as $index => $term_id ) {
			update_term_meta( $term_id, self::ORDER_META, $index + 1 );
		}
		self::flush_list_caches();
		return self::get_sections();
	}

	/**
	 * Renumber the sections from 1, keeping their order.
	 *
	 * @return void
	 */
	private static function normalize_section_order(): void {
		foreach ( self::get_sections() as $index => $section ) {
			if ( $index + 1 !== $section['order'] ) {
				update_term_meta( $section['id'], self::ORDER_META, $index + 1 );
			}
		}
	}

	/**
	 * The position for a section added at the end.
	 *
	 * @return int
	 */
	private static function get_next_section_order(): int {
		$orders = wp_list_pluck( self::get_sections(), 'order' );
		return empty( $orders ) ? 1 : max( $orders ) + 1;
	}

	/**
	 * Put lists in a new order. Lists missing from `$ids` keep their position.
	 *
	 * @param int[] $ids Subscription List post IDs, in their new order.
	 * @return bool|WP_Error True, or error.
	 */
	public static function reorder_lists( array $ids ): bool|WP_Error {
		$ids = array_values( array_unique( array_map( 'absint', $ids ) ) );
		foreach ( $ids as $id ) {
			if ( Subscription_Lists::CPT !== get_post_type( $id ) ) {
				return new WP_Error(
					'newspack_newsletters_list_not_found',
					__( 'Subscription list not found.', 'newspack-newsletters' ),
					[ 'status' => 400 ]
				);
			}
		}
		$positions = array_map(
			function ( $id ) {
				return (int) get_post_field( 'menu_order', $id );
			},
			$ids
		);
		sort( $positions );
		foreach ( $ids as $index => $id ) {
			$position = $positions[ $index ];
			if ( $index > 0 && $position <= $positions[ $index - 1 ] ) {
				$position = $positions[ $index - 1 ] + 1;
			}
			$positions[ $index ] = $position;
			if ( (int) get_post_field( 'menu_order', $id ) !== $position ) {
				self::set_list_order( $id, $position );
			}
		}
		self::flush_list_caches();
		return true;
	}

	/**
	 * Set a list's position.
	 *
	 * @param int $id       Subscription List post ID.
	 * @param int $position New `menu_order`.
	 * @return void
	 */
	public static function set_list_order( int $id, int $position ): void {
		global $wpdb;
		// wp_update_post() would bump post_modified and fire save_post for every list on each drag.
		$wpdb->update( $wpdb->posts, [ 'menu_order' => $position ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		clean_post_cache( $id );
	}

	/**
	 * The position for a list added at the end of every list.
	 *
	 * @return int
	 */
	public static function get_next_list_order(): int {
		global $wpdb;
		$max = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT MAX(menu_order) FROM $wpdb->posts WHERE post_type = %s", Subscription_Lists::CPT )
		);
		return (int) $max + 1;
	}

	/**
	 * Error for a section that doesn't exist.
	 *
	 * @return WP_Error
	 */
	private static function not_found_error(): WP_Error {
		return new WP_Error(
			'newspack_newsletters_section_not_found',
			__( 'Section not found.', 'newspack-newsletters' ),
			[ 'status' => 404 ]
		);
	}

	/**
	 * Register the REST endpoints for sections and list order.
	 *
	 * @return void
	 */
	public static function register_api_endpoints(): void {
		$permission = [ 'Newspack_Newsletters', 'api_administration_permissions_check' ];
		$fields     = [
			'name'        => [
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			],
			'description' => [
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_textarea_field',
			],
		];
		$ids        = [
			'type'     => 'array',
			'required' => true,
			'items'    => [ 'type' => 'integer' ],
		];

		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/sections',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ __CLASS__, 'api_get_sections' ],
					'permission_callback' => $permission,
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ __CLASS__, 'api_create_section' ],
					'permission_callback' => $permission,
					'args'                => $fields,
				],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/sections/order',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_reorder_sections' ],
				'permission_callback' => $permission,
				'args'                => [ 'ids' => $ids ],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/sections/(?P<id>\d+)',
			[
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => [ __CLASS__, 'api_update_section' ],
					'permission_callback' => $permission,
					'args'                => [
						'id' => [
							'type'     => 'integer',
							'required' => true,
						],
					] + $fields,
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ __CLASS__, 'api_delete_section' ],
					'permission_callback' => $permission,
					'args'                => [
						'id' => [
							'type'     => 'integer',
							'required' => true,
						],
					],
				],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/order',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_reorder_lists' ],
				'permission_callback' => $permission,
				'args'                => [ 'ids' => $ids ],
			]
		);
	}

	/**
	 * GET /lists/sections.
	 *
	 * @return \WP_REST_Response
	 */
	public static function api_get_sections(): \WP_REST_Response {
		return rest_ensure_response( self::get_sections() );
	}

	/**
	 * POST /lists/sections.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function api_create_section( WP_REST_Request $request ): \WP_REST_Response|WP_Error {
		return rest_ensure_response( self::create_section( (string) $request->get_param( 'name' ), (string) $request->get_param( 'description' ) ) );
	}

	/**
	 * PATCH /lists/sections/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function api_update_section( WP_REST_Request $request ): \WP_REST_Response|WP_Error {
		return rest_ensure_response(
			self::update_section(
				(int) $request->get_param( 'id' ),
				(string) $request->get_param( 'name' ),
				$request->has_param( 'description' ) ? (string) $request->get_param( 'description' ) : null
			)
		);
	}

	/**
	 * DELETE /lists/sections/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function api_delete_section( WP_REST_Request $request ): \WP_REST_Response|WP_Error {
		$result = self::delete_section( (int) $request->get_param( 'id' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( [ 'deleted' => true ] );
	}

	/**
	 * PUT /lists/sections/order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function api_reorder_sections( WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( self::reorder_sections( (array) $request->get_param( 'ids' ) ) );
	}

	/**
	 * PUT /lists/order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function api_reorder_lists( WP_REST_Request $request ): \WP_REST_Response|WP_Error {
		$result = self::reorder_lists( (array) $request->get_param( 'ids' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( [ 'reordered' => true ] );
	}
}
