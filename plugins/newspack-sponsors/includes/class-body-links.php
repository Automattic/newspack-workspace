<?php
/**
 * Newspack Sponsors: links in the body of sponsored posts.
 *
 * @package Newspack_Sponsors
 */

namespace Newspack_Sponsors;

defined( 'ABSPATH' ) || exit;

/**
 * Marks outbound links in the body of sponsored posts as paid links for search
 * engines, on sites that turn the setting on. Saved posts aren't changed.
 */
final class Body_Links {
	/**
	 * Values a paid link's `rel` needs.
	 */
	const REL_VALUES = [ 'sponsored', 'nofollow' ];

	/**
	 * Initializes the hooks.
	 *
	 * Runs after two things that would otherwise go wrong: Newspack Campaigns
	 * shows no prompts in a body that differs from the saved post (priority 1),
	 * and a content gate swaps in the free part of the post (priority 999).
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'the_content', [ __CLASS__, 'filter_content' ], 1000 );
	}

	/**
	 * Mark the outbound links in the body of the sponsored post being viewed.
	 *
	 * @param mixed $content Post body.
	 * @return mixed
	 */
	public static function filter_content( mixed $content ): mixed {
		if ( ! is_string( $content ) || false === stripos( $content, '<a' ) || ! self::should_mark_links() ) {
			return $content;
		}
		// The saved row, because a content gate puts rendered content in the post object.
		$saved_content = get_post_field( 'post_content', get_queried_object_id(), 'raw' );
		return self::mark_links( $content, self::get_outbound_urls( $saved_content ) );
	}

	/**
	 * Whether the setting is on and a paid post is being viewed on its own page.
	 * Archives and feeds don't count.
	 *
	 * Goes by the page rather than the current post, which a loop in the body can
	 * leave set to another one.
	 *
	 * @return bool
	 */
	private static function should_mark_links(): bool {
		if ( is_feed() || ! is_singular() ) {
			return false;
		}
		return Settings::get_settings( 'mark_body_links' ) && self::has_direct_native_sponsor( get_queried_object_id() );
	}

	/**
	 * Whether a native sponsor is assigned to the post itself. A category or tag
	 * sponsor pays for the section rather than for the links in each post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function has_direct_native_sponsor( int $post_id ): bool {
		return in_array( 'direct', array_column( Byline::get_native_sponsors( $post_id ), 'sponsor_type' ), true );
	}

	/**
	 * The outbound URLs that editors linked to in a saved body. Prompts, share
	 * buttons and anything else added on display aren't in it, so their links
	 * can be told apart.
	 *
	 * @param string $saved_content Saved post body.
	 * @return array<string, true> Normalized URLs, as keys.
	 */
	private static function get_outbound_urls( string $saved_content ): array {
		$urls = [];
		$tags = new \WP_HTML_Tag_Processor( $saved_content );
		while ( $tags->next_tag( 'A' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( is_string( $href ) && self::is_outbound( $href ) ) {
				$urls[ self::normalize_url( $href ) ] = true;
			}
		}
		return $urls;
	}

	/**
	 * Add the paid link values to the `rel` of each link to the given URLs,
	 * keeping the values it already has.
	 *
	 * @param string              $content Post body.
	 * @param array<string, true> $urls    Normalized URLs, as keys.
	 * @return string
	 */
	private static function mark_links( string $content, array $urls ): string {
		$tags = new \WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag( 'A' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) || ! isset( $urls[ self::normalize_url( $href ) ] ) ) {
				continue;
			}
			$rel     = $tags->get_attribute( 'rel' );
			$values  = is_string( $rel ) ? preg_split( '/\s+/', $rel, -1, PREG_SPLIT_NO_EMPTY ) : [];
			$missing = array_diff( self::REL_VALUES, array_map( 'strtolower', $values ) );
			if ( ! empty( $missing ) ) {
				$tags->set_attribute( 'rel', implode( ' ', array_merge( $values, $missing ) ) );
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * A URL in the form used to compare links. A content gate sanitizes the free
	 * part of a post, which turns `Https://` into `https://` and trims spaces.
	 * Case is ignored only up to the end of the domain, because paths and queries
	 * that differ in case can lead to different pages.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function normalize_url( string $url ): string {
		return preg_replace_callback( '~^([a-z][a-z0-9+.-]*:)?//[^/?#]*~i', fn( $matches ) => strtolower( $matches[0] ), trim( $url ) );
	}

	/**
	 * Whether a URL leads to another site. Relative, email and phone links have no
	 * host, so they don't. The site's own address counts as internal with or
	 * without `www`, which wp_is_internal_link() doesn't allow for.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_outbound( string $url ): bool {
		$host = wp_parse_url( trim( $url ), PHP_URL_HOST );
		if ( empty( $host ) ) {
			return false;
		}
		$without_www = fn( $name ) => preg_replace( '/^www\./', '', strtolower( (string) $name ) );
		return ! in_array( $without_www( $host ), array_map( $without_www, wp_internal_hosts() ), true );
	}
}

Body_Links::init();
