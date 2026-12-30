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
		if ( ! is_string( $content ) || false === stripos( $content, '<a' ) || ! self::is_viewing_paid_post() ) {
			return $content;
		}
		return self::mark_links( $content, self::get_outbound_urls( get_post()->post_content ) );
	}

	/**
	 * Whether the current post is a paid post on its own page. Other posts shown
	 * on that page, archives and feeds don't count.
	 *
	 * @return bool
	 */
	private static function is_viewing_paid_post(): bool {
		if ( is_feed() || ! is_singular() || get_the_ID() !== get_queried_object_id() ) {
			return false;
		}
		return Settings::get_settings( 'mark_body_links' ) && self::has_direct_native_sponsor( get_the_ID() );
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
	 * can be told apart. On a gated post, the content gate has already cut the
	 * body down to its free part.
	 *
	 * @param string $saved_content Saved post body.
	 * @return array<string, true> URLs, as keys.
	 */
	private static function get_outbound_urls( string $saved_content ): array {
		$urls = [];
		$tags = new \WP_HTML_Tag_Processor( $saved_content );
		while ( $tags->next_tag( 'A' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( is_string( $href ) && self::is_outbound( $href ) ) {
				$urls[ $href ] = true;
			}
		}
		return $urls;
	}

	/**
	 * Add the paid link values to the `rel` of each link to the given URLs,
	 * keeping the values it already has.
	 *
	 * @param string              $content Post body.
	 * @param array<string, true> $urls    URLs, as keys.
	 * @return string
	 */
	private static function mark_links( string $content, array $urls ): string {
		$tags = new \WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag( 'A' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) || ! isset( $urls[ $href ] ) ) {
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
