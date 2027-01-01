<?php
/**
 * Connects Collections to content gates.
 *
 * @package Newspack
 */

namespace Newspack\Collections;

use Newspack\Content_Gate;
use Newspack\Content_Restriction_Control;
use Newspack\Metering;

defined( 'ABSPATH' ) || exit;

/**
 * Lets content gates cover the Collections archive page and single Collections.
 */
class Gate_Integration {

	/**
	 * Classes of the buttons a gated Collection keeps: the Subscribe and Order
	 * links, which are how a reader gets access.
	 *
	 * @var string[]
	 */
	const ACCESS_CTA_CLASSES = [ 'cta--subscribe_link', 'cta--order_link' ];

	/**
	 * Set up hooks.
	 */
	public static function init(): void {
		add_filter( 'newspack_content_gate_supported_archive_post_types', [ __CLASS__, 'add_archive_support' ] );
		add_filter( 'newspack_collections_ctas', [ __CLASS__, 'filter_ctas' ], 10, 2 );
		add_filter( 'rest_prepare_' . Post_Type::get_post_type(), [ __CLASS__, 'filter_rest_response' ], 10, 2 );
		add_filter( 'infinite_scroll_archive_supported', [ __CLASS__, 'disable_infinite_scroll_on_gated_archive' ] );
		add_filter( 'newspack_content_gate_inline_fade', [ __CLASS__, 'disable_fade_on_collections' ], 10, 2 );
	}

	/**
	 * Turn off the gate's fade on a Collection.
	 *
	 * The fade applies to the element right above the gate, and a Collection's page
	 * prints the gate with no teaser above it, so the intro would fade instead.
	 * The gate is built once for every place it appears, so REST responses and
	 * theme templates that print the Collection's content drop the fade too.
	 *
	 * @param bool           $with_fade Whether the gate uses its layout's fade.
	 * @param \WP_Post|mixed $post      The restricted post.
	 *
	 * @return bool
	 */
	public static function disable_fade_on_collections( $with_fade, $post ) {
		if ( $post instanceof \WP_Post && Post_Type::get_post_type() === $post->post_type ) {
			return false;
		}
		return $with_fade;
	}

	/**
	 * Keep Jetpack's Infinite Scroll off a gated archive, so it can't append more
	 * Collections below the gate.
	 *
	 * @param mixed $supported Whether Infinite Scroll runs on this archive.
	 *
	 * @return mixed False on a gated archive, otherwise the value given.
	 */
	public static function disable_infinite_scroll_on_gated_archive( $supported ) {
		if ( Content_Restriction_Control::get_archive_gate() ) {
			return false;
		}
		return $supported;
	}

	/**
	 * Whether a gate keeps the current reader from a Collection.
	 *
	 * On the Collection's own page, once the loop has decided whether to gate
	 * it, this is that decision, which accounts for metering. Before then
	 * (a block or widget in the header, say), and anywhere else, such as a
	 * list of Collections or REST, it is whether a gate restricts the
	 * Collection. So an answer asked for too early hides the buttons rather
	 * than showing them.
	 *
	 * @param int $collection_id Collection post ID.
	 *
	 * @return bool
	 */
	public static function is_collection_gated( int $collection_id ): bool {
		if ( is_singular( Post_Type::get_post_type() ) && get_queried_object_id() === $collection_id ) {
			$decision = Content_Gate::get_article_restriction( $collection_id );
			if ( null !== $decision ) {
				return $decision;
			}
		}
		return (bool) Content_Gate::is_post_restricted( $collection_id );
	}

	/**
	 * Whether the current page is this Collection's, and the browser meters it.
	 *
	 * The server sends such a page whole, and the meter locks it in the browser
	 * once the reader's views are spent.
	 *
	 * @param int $collection_id Collection post ID.
	 *
	 * @return bool
	 */
	private static function is_metered_in_browser( int $collection_id ): bool {
		return get_queried_object_id() === $collection_id && Metering::is_frontend_metering();
	}

	/**
	 * Hide a gated Collection's own buttons (files and custom links).
	 *
	 * Where the browser meters the Collection, they are marked instead, for the
	 * meter to remove when it locks the page.
	 *
	 * Anything other than a non-empty list comes back unchanged.
	 *
	 * @param mixed $ctas    The Collection's buttons.
	 * @param int   $post_id Collection post ID.
	 *
	 * @return mixed
	 */
	public static function filter_ctas( $ctas, $post_id ) {
		if ( ! is_array( $ctas ) || empty( $ctas ) ) {
			return $ctas;
		}
		$is_access_cta = function ( $cta ) {
			return in_array( $cta['class'] ?? '', self::ACCESS_CTA_CLASSES, true );
		};
		if ( self::is_collection_gated( (int) $post_id ) ) {
			return array_values( array_filter( $ctas, $is_access_cta ) );
		}
		if ( self::is_metered_in_browser( (int) $post_id ) ) {
			return array_map(
				function ( $cta ) use ( $is_access_cta ) {
					return $is_access_cta( $cta ) ? $cta : array_merge( $cta, [ 'is_metered' => true ] );
				},
				$ctas
			);
		}
		return $ctas;
	}

	/**
	 * Remove the raw button data from a gated Collection's REST response.
	 *
	 * The raw meta holds attachment IDs and link URLs. The `ctas` field is
	 * covered by {@see self::filter_ctas()}. Anything other than a response for a
	 * post comes back unchanged.
	 *
	 * @param \WP_REST_Response|mixed $response The response.
	 * @param \WP_Post|mixed          $post     The Collection.
	 *
	 * @return \WP_REST_Response|mixed
	 */
	public static function filter_rest_response( $response, $post ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post ) {
			return $response;
		}
		$data     = $response->get_data();
		$meta_key = Collection_Meta::$prefix . 'ctas';
		if ( ! is_array( $data['meta'] ?? null ) || ! array_key_exists( $meta_key, $data['meta'] ) ) {
			return $response;
		}
		if ( ! self::is_collection_gated( $post->ID ) ) {
			return $response;
		}
		unset( $data['meta'][ $meta_key ] );
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Print the gate on a gated single Collection page.
	 *
	 * Called by the single Collection template inside its loop, which skips
	 * the section lists when this returns true. No teaser: the intro above
	 * already shows the excerpt, and a Collection's body is never shown to
	 * a reader with access either.
	 *
	 * Prints the gate restrict_post() already rendered, without the fade
	 * ({@see self::disable_fade_on_collections()}), rather than rendering it again.
	 *
	 * @param int $collection_id Collection post ID.
	 *
	 * @return bool Whether the gate was printed.
	 */
	public static function render_single_gate( int $collection_id ): bool {
		// Not is_collection_gated(), which fails closed before the loop has
		// decided: print the gate only once the loop restricted the Collection.
		if ( ! Content_Gate::did_restrict_post( $collection_id ) ) {
			return false;
		}
		// The inline gate. Empty for an overlay layout.
		echo '<div class="entry-content">';
		echo Content_Gate::get_article_gate_html( $collection_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered gate layout, as for posts.
		echo '</div>';
		self::maybe_render_overlay_gate();
		return true;
	}

	/**
	 * Print the element the meter puts the gate in, on a single Collection page
	 * that the browser meters.
	 *
	 * Called by the single Collection template above the section lists, which carry
	 * {@see Metering::METERED_CONTENT_ATTRIBUTE} when this returns true. The element
	 * stays empty until the meter locks the page. Then the page matches the one
	 * {@see self::render_single_gate()} prints.
	 *
	 * @param int $collection_id Collection post ID.
	 *
	 * @return bool Whether the browser meters the page.
	 */
	public static function render_metering_slot( int $collection_id ): bool {
		if ( ! self::is_metered_in_browser( $collection_id ) ) {
			return false;
		}
		echo '<div class="entry-content"></div>';
		// This page never prints the Collection's body, so the browser must not get
		// it as a teaser to show above the gate.
		add_filter( 'newspack_content_gate_metered_excerpt', '__return_empty_string' );
		self::maybe_render_overlay_gate();
		return true;
	}

	/**
	 * Print an overlay gate where the theme doesn't.
	 *
	 * Classic themes print it from get_footer. Block themes print it after a post
	 * content block, which the single Collection template doesn't have.
	 */
	private static function maybe_render_overlay_gate(): void {
		if ( ! has_action( 'get_footer', [ Content_Gate::class, 'render_overlay_gate' ] ) ) {
			Content_Gate::render_overlay_gate();
		}
	}

	/**
	 * Offer the Collection post type to content gates as an archive.
	 *
	 * @param mixed $post_types Post types whose archive a gate can restrict. A non-array passes through.
	 *
	 * @return mixed The post types, or whatever a filter handed in that wasn't a list.
	 */
	public static function add_archive_support( $post_types ) {
		if ( ! is_array( $post_types ) ) {
			return $post_types;
		}
		$post_types[] = Post_Type::get_post_type();
		return $post_types;
	}

	/**
	 * Print the gate in place of the archive's list, if a gate covers it.
	 *
	 * Called by the archive template, which skips the list when this returns true.
	 *
	 * @return bool Whether the gate was printed.
	 */
	public static function maybe_render_archive_gate(): bool {
		$archive_gate = Content_Restriction_Control::get_archive_gate();
		if ( ! $archive_gate ) {
			return false;
		}
		// The lock is claimed for parity with the other gate render paths. Nothing
		// on an archive reads it today.
		Content_Gate::mark_gate_as_rendered();
		echo Content_Gate::get_archive_gate_html( $archive_gate['gate_layout_id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered gate layout, as for posts.
		return true;
	}
}
