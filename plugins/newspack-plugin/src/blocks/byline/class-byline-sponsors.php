<?php
/**
 * Sponsors shown by the Byline and Avatar blocks.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Byline;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a post's sponsors from the `newspack_byline_sponsors` filter, which
 * Newspack Sponsors hooks. Without it, every post has no sponsors.
 */
final class Byline_Sponsors {
	/**
	 * Filter a sponsorship plugin hooks to give a post's byline sponsors.
	 */
	const FILTER = 'newspack_byline_sponsors';

	/**
	 * REST field carrying the same data to the editor.
	 */
	const REST_FIELD = 'newspack_byline_sponsors';

	/**
	 * Initializes the REST field.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_field' ] );
	}

	/**
	 * Register the read-only REST field on every post type with authors but
	 * attachments, when a sponsorship plugin hooks the filter. The editor
	 * reads the field's presence as the Byline being able to show sponsors.
	 *
	 * @return void
	 */
	public static function register_rest_field(): void {
		if ( ! has_filter( self::FILTER ) ) {
			return;
		}
		$post_types = array_values(
			array_filter(
				get_post_types_by_support( 'author' ),
				fn( $post_type ) => 'attachment' !== $post_type && (bool) get_post_type_object( $post_type )?->show_in_rest
			)
		);
		if ( empty( $post_types ) ) {
			return;
		}
		register_rest_field(
			$post_types,
			self::REST_FIELD,
			[
				'get_callback' => fn( array $post ) => self::get( (int) ( $post['id'] ?? 0 ) ),
				'schema'       => [
					'description' => __( 'Sponsors shown in the post byline.', 'newspack-plugin' ),
					'type'        => [ 'object', 'null' ],
					'context'     => [ 'view', 'edit' ],
					'readonly'    => true,
					'properties'  => [
						'show_authors' => [
							'description' => __( 'Whether the authors show alongside the sponsors.', 'newspack-plugin' ),
							'type'        => 'boolean',
						],
						'sponsors'     => [
							'description' => __( 'Sponsors, in byline order.', 'newspack-plugin' ),
							'type'        => 'array',
							'items'       => [
								'type'       => 'object',
								'properties' => [
									'name'   => [
										'description' => __( 'Sponsor name.', 'newspack-plugin' ),
										'type'        => 'string',
									],
									'url'    => [
										'description' => __( 'Sponsor website URL.', 'newspack-plugin' ),
										'type'        => 'string',
									],
									'byline' => [
										'description' => __( 'Label before the sponsor name, such as "Sponsored by".', 'newspack-plugin' ),
										'type'        => 'string',
									],
									'logo'   => [
										'description' => __( 'Sponsor logo, or null without one.', 'newspack-plugin' ),
										'type'        => [ 'object', 'null' ],
										'properties'  => [
											'src'    => [
												'type' => 'string',
											],
											'width'  => [
												'type' => 'integer',
											],
											'height' => [
												'type' => 'integer',
											],
										],
									],
								],
							],
						],
					],
				],
			]
		);
	}

	/**
	 * The post's byline sponsors, or null when it has none.
	 *
	 * @param int $post_id Post ID.
	 * @return array{show_authors: bool, sponsors: array<int, array{name: string, url: string, byline: string, logo: ?array{src: string, width: int, height: int}}>}|null
	 */
	public static function get( int $post_id ): ?array {
		if ( ! $post_id ) {
			return null;
		}

		/**
		 * Filters the sponsors a post's Byline and Avatar blocks show.
		 *
		 * @param array|null $sponsors Null for no sponsors, or an array with `show_authors` (bool: whether
		 *                             the authors show alongside the sponsors) and `sponsors`, a list of
		 *                             arrays with `name`, `url`, `byline` (label such as "Sponsored by")
		 *                             and `logo` (null, or an array with `src`, `width` and `height`).
		 * @param int        $post_id  Post ID.
		 */
		$data = apply_filters( self::FILTER, null, $post_id );
		if ( ! is_array( $data ) || empty( $data['sponsors'] ) || ! is_array( $data['sponsors'] ) ) {
			return null;
		}

		$sponsors = [];
		foreach ( $data['sponsors'] as $sponsor ) {
			if ( ! is_array( $sponsor ) || ! self::has_scalar_fields( $sponsor ) || '' === (string) ( $sponsor['name'] ?? '' ) ) {
				continue;
			}
			$logo       = $sponsor['logo'] ?? null;
			$sponsors[] = [
				'name'   => (string) $sponsor['name'],
				'url'    => sanitize_url( (string) ( $sponsor['url'] ?? '' ) ),
				'byline' => (string) ( $sponsor['byline'] ?? '' ),
				'logo'   => is_array( $logo ) && ! empty( $logo['src'] ) && is_scalar( $logo['src'] ) ? [
					'src'    => sanitize_url( (string) $logo['src'] ),
					'width'  => (int) round( (float) ( $logo['width'] ?? 0 ) ),
					'height' => (int) round( (float) ( $logo['height'] ?? 0 ) ),
				] : null,
			];
		}
		if ( empty( $sponsors ) ) {
			return null;
		}

		return [
			'show_authors' => ! empty( $data['show_authors'] ),
			'sponsors'     => $sponsors,
		];
	}

	/**
	 * Whether a sponsor's text fields, where set, are scalar values.
	 *
	 * @param array $sponsor Sponsor from the filter.
	 * @return bool
	 */
	private static function has_scalar_fields( array $sponsor ): bool {
		foreach ( [ 'name', 'url', 'byline' ] as $key ) {
			if ( isset( $sponsor[ $key ] ) && ! is_scalar( $sponsor[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a post's sponsors replace its authors.
	 *
	 * @param array|null $sponsors The post's sponsors, from get().
	 * @return bool
	 */
	public static function replaces_authors( ?array $sponsors ): bool {
		return null !== $sponsors && empty( $sponsors['show_authors'] );
	}
}

Byline_Sponsors::init();
