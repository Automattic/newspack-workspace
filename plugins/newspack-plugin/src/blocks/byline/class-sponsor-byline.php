<?php
/**
 * Sponsor byline for the Byline and Avatar blocks.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Byline;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a post's native sponsors from newspack-sponsors and renders the
 * sponsor byline the Content Loop and the classic theme show in place of, or
 * next to, the author byline. Every method is safe when newspack-sponsors is
 * inactive: the post then has no sponsors.
 */
final class Sponsor_Byline {
	/**
	 * Logo size the Content Loop uses next to a byline.
	 */
	const LOGO_OPTIONS = [
		'maxwidth'  => 80,
		'maxheight' => 40,
	];

	/**
	 * Name of the REST field the editor previews from.
	 */
	const REST_FIELD = 'newspack_sponsor_byline';

	/**
	 * Add hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_field' ] );
	}

	/**
	 * Whether newspack-sponsors is active.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return function_exists( '\Newspack_Sponsors\get_sponsors_for_post' );
	}

	/**
	 * The post's native sponsors, honoring the post's own sponsorship scope.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public static function get_sponsors( int $post_id ) {
		if ( ! $post_id || ! self::is_available() ) {
			return [];
		}
		$scope_override = get_post_meta( $post_id, 'newspack_sponsor_sponsorship_scope', true );
		if ( 'underwritten' === $scope_override ) {
			return [];
		}
		$scope    = 'native' === $scope_override ? null : 'native';
		$sponsors = \Newspack_Sponsors\get_sponsors_for_post( $post_id, $scope, self::LOGO_OPTIONS );
		return is_array( $sponsors ) ? array_values( $sponsors ) : [];
	}

	/**
	 * Whether the authors show alongside the sponsors. The post's own setting
	 * wins; otherwise any sponsor set to show authors shows them.
	 *
	 * The newspack-sponsors version of this reads the global post, which is not
	 * the item's post inside a Content Loop.
	 *
	 * @param array[] $sponsors Sponsors.
	 * @param int     $post_id  Post ID.
	 * @return bool
	 */
	public static function shows_authors( array $sponsors, int $post_id ) {
		$override = get_post_meta( $post_id, 'newspack_sponsor_native_byline_display', true );
		if ( 'author' === $override ) {
			return true;
		}
		if ( 'sponsor' === $override ) {
			return false;
		}
		foreach ( $sponsors as $sponsor ) {
			if ( 'author' === ( $sponsor['sponsor_byline_display'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the sponsors replace the post's authors.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function replaces_authors( int $post_id ) {
		$sponsors = self::get_sponsors( $post_id );
		return ! empty( $sponsors ) && ! self::shows_authors( $sponsors, $post_id );
	}

	/**
	 * Sponsor logos and byline, with the Content Loop's markup.
	 *
	 * @param array[] $sponsors     Sponsors.
	 * @param bool    $plus_authors Whether the author byline follows.
	 * @return string
	 */
	public static function render( array $sponsors, bool $plus_authors ) {
		$logos = '';
		foreach ( $sponsors as $sponsor ) {
			if ( empty( $sponsor['sponsor_logo']['src'] ) ) {
				continue;
			}
			$image = sprintf(
				'<img src="%1$s" alt="%2$s" width="%3$s" height="%4$s">',
				esc_url( $sponsor['sponsor_logo']['src'] ),
				esc_attr( $sponsor['sponsor_name'] ),
				esc_attr( $sponsor['sponsor_logo']['img_width'] ),
				esc_attr( $sponsor['sponsor_logo']['img_height'] )
			);
			$logos .= self::maybe_link( $sponsor['sponsor_url'] ?? '', $image, true );
		}

		$names = '';
		$count = count( $sponsors );
		foreach ( $sponsors as $index => $sponsor ) {
			$names .= '<span class="author">' . self::maybe_link( $sponsor['sponsor_url'] ?? '', esc_html( $sponsor['sponsor_name'] ), false ) . '</span>';
			if ( $index === $count - 2 ) {
				/* translators: separates the last two sponsor names; needs a space on either side. */
				$names .= esc_html__( ' and ', 'newspack-plugin' );
			} elseif ( $index < $count - 2 ) {
				/* translators: separates all but the last two sponsor names; needs a space at the end. */
				$names .= esc_html__( ', ', 'newspack-plugin' );
			}
		}

		return sprintf(
			'<span class="%1$s">%2$s<span class="byline sponsor-byline">%3$s %4$s</span></span>',
			$plus_authors ? 'entry-sponsors plus-author' : 'entry-sponsors',
			'' === $logos ? '' : '<span class="sponsor-logos">' . $logos . '</span>',
			esc_html( $sponsors[0]['sponsor_byline'] ?? '' ),
			$names
		);
	}

	/**
	 * Wrap HTML in a sponsored link when the sponsor has a URL.
	 *
	 * @param string $url      Sponsor URL.
	 * @param string $html     Escaped HTML to wrap.
	 * @param bool   $is_image Whether the link wraps a logo, which takes v1's attribute order.
	 * @return string
	 */
	private static function maybe_link( string $url, string $html, bool $is_image ) {
		if ( '' === $url ) {
			return $html;
		}
		$format = $is_image ? '<a href="%1$s" target="_blank" rel="sponsored nofollow">%2$s</a>' : '<a target="_blank" rel="sponsored nofollow" href="%1$s">%2$s</a>';
		return sprintf( $format, esc_url( $url ), $html );
	}

	/**
	 * Register the REST field the editor previews the sponsor byline from.
	 */
	public static function register_rest_field() {
		if ( ! self::is_available() ) {
			return;
		}
		register_rest_field(
			apply_filters( 'newspack_sponsors_post_types', [ 'post', 'page' ] ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			self::REST_FIELD,
			[
				'get_callback' => [ __CLASS__, 'get_rest_data' ],
				'schema'       => [
					'type'    => [ 'object', 'null' ],
					'context' => [ 'view', 'edit' ],
				],
			]
		);
	}

	/**
	 * The sponsor byline as data, or null for a post without native sponsors.
	 *
	 * @param array $post Post data from the REST response.
	 * @return array|null
	 */
	public static function get_rest_data( $post ) {
		$post_id  = (int) ( $post['id'] ?? 0 );
		$sponsors = self::get_sponsors( $post_id );
		if ( empty( $sponsors ) ) {
			return null;
		}
		return [
			'show_authors' => self::shows_authors( $sponsors, $post_id ),
			'sponsors'     => array_map(
				function ( $sponsor ) {
					$logo = $sponsor['sponsor_logo'] ?? [];
					return [
						'name'   => $sponsor['sponsor_name'],
						'url'    => (string) ( $sponsor['sponsor_url'] ?? '' ),
						'byline' => (string) ( $sponsor['sponsor_byline'] ?? '' ),
						'logo'   => empty( $logo['src'] ) ? null : [
							'src'    => $logo['src'],
							'width'  => $logo['img_width'],
							'height' => $logo['img_height'],
						],
					];
				},
				$sponsors
			),
		];
	}
}

Sponsor_Byline::init();
