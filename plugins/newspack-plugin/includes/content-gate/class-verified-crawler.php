<?php
/**
 * Full text for verified search crawlers.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a verified search crawler read a gated post in full on the post's own
 * page, so search engines index the whole article while readers still meet
 * the gate. That page carries the paywall structured data (Paywall_Schema),
 * which tells Google the difference is a paywall, not cloaking. Every other
 * view of the post (archives, loops, feeds, REST) stays gated for the crawler
 * too, because none of them carry that markup.
 *
 * PHP cannot tell a real crawler from a request that claims to be one, so the
 * verification happens before PHP: an edge rule strips the
 * X-Newspack-Verified-Crawler header from every request, then sets it to a
 * secret token on requests that both come from the IP ranges Google publishes
 * for its crawlers (googlebot.json and special-crawlers.json; never goog.json,
 * cloud.json or the user-triggered fetcher lists, which carry traffic anyone
 * can send) and carry a Googlebot User-Agent. The strip must also cover the
 * underscore spelling, X_Newspack_Verified_Crawler, which PHP reads as the
 * same header. This class trusts the header only when it matches
 * NEWSPACK_VERIFIED_CRAWLER_TOKEN. Without that constant the feature is off.
 *
 * A crawler's full-text page must never reach a reader, so it is never stored
 * by Batcache and goes out marked uncacheable for any cache after PHP. The
 * edge rule must also bypass the edge cache for crawler requests. Each
 * crawler visit to a gated post therefore costs a PHP render. In the
 * other direction, Batcache answers before plugins load, so a crawler that
 * arrives while a reader's copy of the page is cached gets that copy unless
 * the Batcache key tells crawlers apart. That vary goes in wp-config.php,
 * after the token constant and before wp-settings.php:
 *
 *     $batcache['unique']['newspack_verified_crawler'] = defined( 'NEWSPACK_VERIFIED_CRAWLER_TOKEN' )
 *         && '' !== (string) NEWSPACK_VERIFIED_CRAWLER_TOKEN
 *         && hash_equals( (string) NEWSPACK_VERIFIED_CRAWLER_TOKEN, (string) ( $_SERVER['HTTP_X_NEWSPACK_VERIFIED_CRAWLER'] ?? '' ) );
 *
 * It keys on the verdict rather than the header value, so a forged header
 * shares the readers' cache entry instead of creating a new one.
 *
 * Covers Access Control gates. On sites gating with WooCommerce Memberships,
 * Memberships restricts the content through its own hooks, and the crawler
 * still meets that gate.
 */
class Verified_Crawler {
	/**
	 * `$_SERVER` key of the X-Newspack-Verified-Crawler request header.
	 */
	const SERVER_KEY = 'HTTP_X_NEWSPACK_VERIFIED_CRAWLER';

	/**
	 * Whether this request is from a verified crawler, once worked out.
	 *
	 * @var bool|null
	 */
	private static ?bool $is_verified = null;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// Late, so a gate cannot re-restrict the crawler. Gate_Preview also runs at
		// PHP_INT_MAX and is registered later, so an editor's preview still wins.
		add_filter( 'newspack_is_post_restricted', [ __CLASS__, 'filter_is_post_restricted' ], PHP_INT_MAX, 2 );
		add_action( 'template_redirect', [ __CLASS__, 'keep_out_of_page_cache' ], 10 );
	}

	/**
	 * The site's crawler token.
	 *
	 * @return string
	 */
	protected static function get_token(): string {
		/**
		 * Secret the edge rule sends in the X-Newspack-Verified-Crawler header on
		 * requests from Google's crawler IP ranges. The edge rule must also strip
		 * that header from every other request, or anyone who learns the token
		 * reads gated posts. Use letters and digits only: WordPress slashes
		 * request values, and the comparison is exact.
		 *
		 * @constant NEWSPACK_VERIFIED_CRAWLER_TOKEN
		 * @type     string
		 * @default  Crawlers meet the gate like readers
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_VERIFIED_CRAWLER_TOKEN', 'replace-with-a-long-random-string' );
		 */
		return defined( 'NEWSPACK_VERIFIED_CRAWLER_TOKEN' ) ? (string) NEWSPACK_VERIFIED_CRAWLER_TOKEN : '';
	}

	/**
	 * Whether the current request comes from a verified crawler.
	 *
	 * @return bool
	 */
	public static function is_verified(): bool {
		if ( null === self::$is_verified ) {
			$token = static::get_token();
			$sent  = isset( $_SERVER[ self::SERVER_KEY ] ) ? (string) $_SERVER[ self::SERVER_KEY ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared as an opaque token, never output.

			/**
			 * Filters whether the current request comes from a verified crawler.
			 *
			 * Returning true lets the request read gated posts in full, so a
			 * callback must not trust anything the client can forge, such as
			 * the User-Agent. Batcache answers before plugins load, and the
			 * wp-config vary checks the header token only, so a request
			 * verified only by this filter still gets a reader's cached copy
			 * while one is warm.
			 *
			 * @param bool $is_verified Whether the marker header carries the site's token.
			 */
			self::$is_verified = (bool) apply_filters( 'newspack_is_verified_crawler', '' !== $token && '' !== $sent && hash_equals( $token, $sent ) );
		}
		return self::$is_verified;
	}

	/**
	 * Forget the answer, for a new request in the same process.
	 */
	public static function reset(): void {
		self::$is_verified = null;
	}

	/**
	 * A verified crawler reads the gated post in full on its own page, the one
	 * view that carries the paywall markup.
	 *
	 * @param int|bool $is_restricted Whether, or by which gate, the post is restricted.
	 * @param int|null $post_id       Post ID.
	 * @return int|bool
	 */
	public static function filter_is_post_restricted( $is_restricted, $post_id = null ) {
		// Memberships restricts through its own hooks, which this answer would
		// only knock out of step. A REST dispatch carries no paywall markup.
		if ( ! $is_restricted || ! self::is_verified() || Memberships::is_active() || Content_Gate::is_dispatching_rest() ) {
			return $is_restricted;
		}
		$gated_post_id = Paywall_Schema::get_gated_post_id();
		return $gated_post_id && (int) $post_id === $gated_post_id ? false : $is_restricted;
	}

	/**
	 * Keep a crawler's full-text page out of every cache, so no reader is
	 * served it.
	 *
	 * Returns whether it acted, because neither side effect is observable
	 * under PHPUnit; the action discards the value.
	 *
	 * @return bool Whether cache prevention was applied.
	 */
	public static function keep_out_of_page_cache(): bool {
		if ( ! self::is_verified() || ! Paywall_Schema::get_gated_post_id() ) {
			return false;
		}
		if ( function_exists( 'batcache_cancel' ) ) {
			batcache_cancel();
		}
		nocache_headers();
		return true;
	}
}
Verified_Crawler::init();
