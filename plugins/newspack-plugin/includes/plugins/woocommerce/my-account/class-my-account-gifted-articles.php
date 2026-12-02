<?php
/**
 * My Account: the Gifted articles page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Shows a reader how many articles they can still gift in the current period,
 * and the articles they have gifted.
 *
 * Reads the per-reader data Content_Gifting keeps in user meta. That data holds
 * one link per article, and Content_Gifting drops expired links the next time
 * the reader gifts an article, so the list holds the reader's recent gifts
 * rather than a full history.
 */
class My_Account_Gifted_Articles {
	/**
	 * Gifted articles endpoint slug.
	 */
	const ENDPOINT = 'gifted-articles';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}
		\add_action( 'init', [ __CLASS__, 'register_hooks' ], 0 );
	}

	/**
	 * Register hooks once plugins have had the chance to choose the My Account version.
	 * Runs before WooCommerce registers its endpoints, so this endpoint is among them.
	 */
	public static function register_hooks() {
		if ( version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '<' ) ) {
			return;
		}
		\add_filter( 'woocommerce_get_query_vars', [ __CLASS__, 'add_query_var' ] );
		\add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'add_menu_item' ], 999 );
		\add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'position_menu_item' ], 1002 );
		\add_action( 'wp_loaded', [ __CLASS__, 'maybe_flush_rewrite_rules' ] );
		\add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', [ __CLASS__, 'endpoint_title' ] );
		\add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', [ __CLASS__, 'render_endpoint' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_unavailable_endpoint' ] );
	}

	/**
	 * Whether gifting is on for a signed-in reader, so the page is theirs to see. It does
	 * not say whether the reader can gift a given article.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_available( int $user_id ): bool {
		$available = $user_id > 0 && Content_Gifting::can_use_gifting();
		/**
		 * Filters whether the Gifted articles page is available to a reader.
		 *
		 * @param bool $available Whether gifting is on for a signed-in reader.
		 * @param int  $user_id   User ID.
		 */
		return (bool) \apply_filters( 'newspack_my_account_gifted_articles_available', $available, $user_id );
	}

	/**
	 * Add the endpoint to WooCommerce's account query vars.
	 *
	 * @param array $query_vars Query vars.
	 * @return array
	 */
	public static function add_query_var( $query_vars ) {
		$query_vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $query_vars;
	}

	/**
	 * Add "Gifted articles" for a reader who can gift. Runs before Newspack's base
	 * menu filter, so the verification gate and `newspack_my_account_disabled_pages`
	 * apply to it like any other item.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function add_menu_item( $items ) {
		if ( self::is_available( \get_current_user_id() ) ) {
			$items[ self::ENDPOINT ] = self::endpoint_title();
		}
		return $items;
	}

	/**
	 * Place "Gifted articles" after the pages about the reader's own access, and
	 * before Orders and Payment information. Runs after the v1 menu filter, which
	 * places Donations and the group page.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function position_menu_item( $items ) {
		if ( ! is_array( $items ) || ! isset( $items[ self::ENDPOINT ] ) ) {
			return $items;
		}
		$entry = [ self::ENDPOINT => $items[ self::ENDPOINT ] ];
		unset( $items[ self::ENDPOINT ] );
		$keys     = array_keys( $items );
		$position = 0;
		foreach ( [ 'edit-account', 'newsletters', My_Account_Donations::get_host_endpoint(), 'subscriptions', 'group' ] as $preceding ) {
			$index = array_search( $preceding, $keys, true );
			if ( false !== $index ) {
				$position = max( $position, $index + 1 );
			}
		}
		return array_merge(
			array_slice( $items, 0, $position, true ),
			$entry,
			array_slice( $items, $position, null, true )
		);
	}

	/**
	 * Generate the endpoint's rewrite rule whenever the stored rules lack one.
	 *
	 * Checks for the rule rather than recording that a flush ran, because any later
	 * flush while the endpoint is not registered drops the rule again. Skips when the
	 * endpoint is not registered, which would otherwise flush on every request.
	 */
	public static function maybe_flush_rewrite_rules() {
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! in_array( self::ENDPOINT, array_column( (array) $wp_rewrite->endpoints, 1 ), true ) ) {
			return;
		}
		$rules = \get_option( 'rewrite_rules' );
		if ( empty( $rules ) || ! is_array( $rules ) ) {
			return;
		}
		$needle = '/' . self::ENDPOINT . '(';
		foreach ( array_keys( $rules ) as $pattern ) {
			if ( str_contains( (string) $pattern, $needle ) ) {
				return;
			}
		}
		\flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
	}

	/**
	 * Title of the page, and its menu label.
	 *
	 * @return string
	 */
	public static function endpoint_title() {
		return __( 'Gifted articles', 'newspack-plugin' );
	}

	/**
	 * Send a reader who can't gift from the page to My Account.
	 */
	public static function redirect_unavailable_endpoint() {
		if ( ! \is_user_logged_in() || ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		global $wp;
		if ( ! isset( $wp->query_vars[ self::ENDPOINT ] ) || self::is_available( \get_current_user_id() ) ) {
			return;
		}
		\wp_safe_redirect( \wc_get_page_permalink( 'myaccount' ) );
		exit;
	}

	/**
	 * The reader's gifting data, as Content_Gifting stores it.
	 *
	 * @param int $user_id User ID.
	 * @return array{keys: array, limits: array}
	 */
	private static function get_user_data( int $user_id ): array {
		$data = \get_user_meta( $user_id, Content_Gifting::META, true );
		$data = is_array( $data ) ? $data : [];
		return [
			'keys'   => is_array( $data['keys'] ?? null ) ? $data['keys'] : [],
			'limits' => is_array( $data['limits'] ?? null ) ? $data['limits'] : [],
		];
	}

	/**
	 * How many articles the reader can still gift in the current period, and when the
	 * count resets, by the same period Content_Gifting counts against.
	 *
	 * @param int $user_id User ID.
	 * @return array{limit: int, used: int, remaining: int, resets_at: int} `resets_at` is 0
	 *               when the period has no end.
	 */
	public static function get_allowance( int $user_id ): array {
		$period = Content_Gifting::get_current_expiration_timestamp();
		$limit  = Content_Gifting::get_gifting_limit();
		$used   = (int) ( self::get_user_data( $user_id )['limits'][ $period ] ?? 0 );
		return [
			'limit'     => $limit,
			'used'      => $used,
			'remaining' => max( 0, $limit - $used ),
			'resets_at' => (int) $period,
		];
	}

	/**
	 * The articles the reader has gifted, newest first. An article that is no longer
	 * published is left out, since its link no longer opens it.
	 *
	 * @param int $user_id User ID.
	 * @return array[] {
	 *     @type int    $post_id    Post ID.
	 *     @type string $title      Post title.
	 *     @type string $url        Post permalink.
	 *     @type int    $gifted_at  When the gift link was made.
	 *     @type int    $expires_at When the gift link stops working.
	 *     @type bool   $is_expired Whether the gift link has stopped working.
	 * }
	 */
	public static function get_gifts( int $user_id ): array {
		$lifetime = Content_Gifting::get_expiration_time_in_seconds();
		$now      = time();
		$gifts    = [];
		$keys     = self::get_user_data( $user_id )['keys'];
		\_prime_post_caches( array_map( 'intval', array_keys( $keys ) ) );
		foreach ( $keys as $post_id => $key ) {
			$post = \get_post( (int) $post_id );
			if ( ! $post || 'publish' !== $post->post_status || ! isset( $key['timestamp'] ) ) {
				continue;
			}
			$gifted_at = (int) $key['timestamp'];
			$gifts[]   = [
				'post_id'    => (int) $post->ID,
				'title'      => \get_the_title( $post ),
				'url'        => (string) \get_permalink( $post ),
				'gifted_at'  => $gifted_at,
				'expires_at' => $gifted_at + $lifetime,
				// Same test as Content_Gifting::get_key_data(), so the label agrees with what the link does.
				'is_expired' => $gifted_at + $lifetime < $now,
			];
		}
		usort( $gifts, fn( $a, $b ) => [ $b['gifted_at'], $b['post_id'] ] <=> [ $a['gifted_at'], $a['post_id'] ] );
		return $gifts;
	}

	/**
	 * A gift date, with the time of day when links last hours rather than days.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string
	 */
	public static function format_time( int $timestamp ): string {
		if ( 'hours' !== Content_Gifting::get_expiration_time_unit() ) {
			return My_Account_Donations::format_timestamp( $timestamp );
		}
		/* translators: 1: date, 2: time of day */
		return sprintf( _x( '%1$s, %2$s', 'gift link expiry date and time', 'newspack-plugin' ), \wp_date( \wc_date_format(), $timestamp ), \wp_date( \wc_time_format(), $timestamp ) );
	}

	/**
	 * Render the page.
	 */
	public static function render_endpoint() {
		$user_id = \get_current_user_id();
		if ( ! self::is_available( $user_id ) ) {
			return;
		}
		\load_template(
			__DIR__ . '/templates/v1/gifted-articles.php',
			false,
			[
				'allowance'     => self::get_allowance( $user_id ),
				'gifts'         => self::get_gifts( $user_id ),
				'interval'      => Content_Gifting::get_gifting_reset_interval(),
				'link_lifetime' => Content_Gifting::get_expiration_time_label(),
			]
		);
	}
}
My_Account_Gifted_Articles::init();
