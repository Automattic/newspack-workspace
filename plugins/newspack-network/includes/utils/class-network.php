<?php
/**
 * Newspack Network Utils methods.
 *
 * @package Newspack
 */

namespace Newspack_Network\Utils;

use Newspack_Network\Hub\Node as Hub_Node;
use Newspack_Network\Hub\Nodes as Hub_Nodes;
use Newspack_Network\Node\Settings;
use Newspack_Network\Site_Role;

/**
 * Network.
 */
class Network {
	/**
	 * Whether the plugin's redirect guard refused a hop. Set by the guard;
	 * safe_peer_remote_request() resets it and reads it after its request. WP_Http reports the
	 * guard's exception as an `http_request_failed` WP_Error that keeps only its message,
	 * so the flag is what ties the error to the guard.
	 *
	 * @var bool
	 */
	private static bool $redirect_refused = false;

	/**
	 * Get all networked URLs - excluding url of the site where the function is called.
	 *
	 * Note that all urls have been run through untrailingslashit.
	 *
	 * @return array Array of networked URLs.
	 */
	public static function get_networked_urls(): array {
		if ( Site_Role::is_hub() ) {
			return array_map( fn( $node ) => untrailingslashit( $node->get_url() ), Hub_Nodes::get_all_nodes() );
		}
		$urls = [
			Settings::get_hub_url(),
			...array_map( fn( $node ) => $node['url'], get_option( Hub_Node::HUB_NODES_SYNCED_OPTION, [] ) ),
		];

		// Filter out empty values and apply untrailingslashit.
		return array_map( 'untrailingslashit', array_filter( $urls ) );
	}

	/**
	 * Check if a URL is networked.
	 *
	 * @param string $url URL to check.
	 *
	 * @return bool True if the URL is networked, false otherwise.
	 */
	public static function is_networked_url( string $url ): bool {
		return in_array( untrailingslashit( $url ), self::get_networked_urls(), true );
	}

	/**
	 * Get list of network URLs given a list of URLs.
	 *
	 * @param string[] $urls Array of URLs.
	 *
	 * @return string[] Array of networked URLs.
	 */
	public static function get_networked_urls_from_list( array $urls ): array {
		return array_intersect( array_map( 'untrailingslashit', $urls ), self::get_networked_urls() );
	}

	/**
	 * Get list of URLs that don't belong in the network given a list of URLs.
	 *
	 * @param string[] $urls Array of URLs.
	 *
	 * @return string[] Array of networked URLs.
	 */
	public static function get_non_networked_urls_from_list( array $urls ): array {
		return array_diff( array_map( 'untrailingslashit', $urls ), self::get_networked_urls() );
	}

	/**
	 * Sideload a peer-supplied image, refusing the initial URL or any redirect hop that
	 * resolves into a blocked range.
	 *
	 * The fetch (media_sideload_image() -> download_url()) follows redirects inside the bundled
	 * Requests library, which never re-enters WP_Http::request() — so a pre_http_request or
	 * http_request_args filter would only ever see the initial URL. Core re-validates each
	 * hop through the Requests before_redirect bridge, but with wp_http_validate_url(), the
	 * same weak check this guard exists to strengthen, so on older WordPress a 302 to
	 * 169.254.169.254 still lands. This registers on that bridge and re-checks every redirect
	 * target with is_safe_sideload_url(), and validates the initial URL up front so the
	 * wrapper holds even if a caller skips its own pre-check. Legitimate images behind a
	 * redirect still load; only hops into a blocked range are stopped.
	 *
	 * @param mixed       $url     External image URL. Comes straight from a peer payload,
	 *                             so a non-string is refused here rather than raising a
	 *                             TypeError before the guard can run.
	 * @param int         $post_id Parent post ID (0 for none).
	 * @param string|null $desc    Image description.
	 * @param string      $return  media_sideload_image return type ('html', 'src' or 'id').
	 *
	 * @return int|string|\WP_Error Whatever media_sideload_image returns; WP_Error if a hop is refused.
	 */
	public static function sideload_peer_image( $url, int $post_id = 0, ?string $desc = null, string $return = 'html' ): int|string|\WP_Error {
		if ( ! self::is_safe_sideload_url( $url ) ) {
			return new \WP_Error( 'newspack_network_unsafe_sideload_url', __( 'Refused a sideload request to a private or reserved address.', 'newspack-network' ) );
		}

		if ( ! function_exists( 'media_sideload_image' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		// Requests fires this bridge action before following each redirect; the callback
		// throws on an unsafe target. Requests only propagates it — WP_Http::request()
		// is what catches it and hands the caller a WP_Error, which is where the
		// no-fatal behaviour actually comes from.
		$added_guard = self::add_redirect_guard();
		try {
			return media_sideload_image( $url, $post_id, $desc, $return );
		} finally {
			if ( $added_guard ) {
				self::remove_redirect_guard();
			}
		}
	}

	/**
	 * GET a URL on a peer site, refusing private and reserved addresses.
	 *
	 * For requests to a peer's stored URL, which is site configuration rather than a
	 * known-good constant. Applies the same address rules as sideload_peer_image(), to the
	 * initial URL and to every redirect hop, and sends the request with core's own
	 * reject_unsafe_urls check on as well.
	 *
	 * @param mixed $url  URL to request.
	 * @param array $args wp_safe_remote_get() arguments.
	 *
	 * @return array|\WP_Error The response, or WP_Error if the address or a redirect is refused.
	 */
	public static function safe_peer_remote_get( $url, array $args = [] ): array|\WP_Error {
		return self::safe_peer_remote_request( 'wp_safe_remote_get', $url, $args );
	}

	/**
	 * POST to a URL on a peer site, under the same address rules as safe_peer_remote_get().
	 *
	 * Redirects are not followed: the target would get a request that can change data, and
	 * a redirected POST can be repeated or turned into a GET.
	 *
	 * @param mixed $url  URL to request.
	 * @param array $args wp_safe_remote_post() arguments.
	 *
	 * @return array|\WP_Error The response, or WP_Error if the address is refused.
	 */
	public static function safe_peer_remote_post( $url, array $args = [] ): array|\WP_Error {
		return self::safe_peer_remote_request( 'wp_safe_remote_post', $url, array_merge( $args, [ 'redirection' => 0 ] ) );
	}

	/**
	 * Request a URL on a peer site, refusing private and reserved addresses.
	 *
	 * @param callable $request wp_safe_remote_get() or wp_safe_remote_post().
	 * @param mixed    $url     URL to request.
	 * @param array    $args    The request's arguments.
	 *
	 * @return array|\WP_Error
	 */
	private static function safe_peer_remote_request( callable $request, $url, array $args ): array|\WP_Error {
		if ( ! self::is_safe_sideload_url( $url ) ) {
			self::log_peer_refusal( $url, 'Refused a request to a peer: the URL is not http(s) on an allowed port, resolves to a private or reserved address, or its lookup failed.' );
			return new \WP_Error( 'newspack_network_unsafe_peer_url', __( 'Refused a request to a URL that is not a public http(s) address on an allowed port.', 'newspack-network' ) );
		}

		// Saved and restored so a peer request nested inside this one cannot
		// change what this one reports.
		$outer_refused          = self::$redirect_refused;
		self::$redirect_refused = false;
		$added_guard            = self::add_redirect_guard();
		try {
			$response = $request( $url, $args );
			$refused  = self::$redirect_refused;
		} finally {
			self::$redirect_refused = $outer_refused;
			if ( $added_guard ) {
				self::remove_redirect_guard();
			}
		}
		// Core checks each hop before the plugin's guard does and refuses most unsafe ones
		// itself, leaving only its message on the error. The URL has already passed the
		// check above, so that message means a hop was refused, or a second lookup of the
		// host failed or gave a different answer, which is a refusal too.
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own string, matched in core's domain.
		$core_refused = is_wp_error( $response ) && __( 'A valid URL was not provided.' ) === $response->get_error_message();
		if ( is_wp_error( $response ) && ( $refused || $core_refused ) ) {
			self::log_peer_refusal( $url, 'Refused a request to a peer: it, or a URL it redirected to, is not http(s) on an allowed port, resolves to a private or reserved address, or its lookup failed.' );
		}
		return $response;
	}

	/**
	 * Record a refused peer request.
	 *
	 * Callers turn the refusal into empty data, so without a record a Node that resolves
	 * privately just shows blank site info. Debugger::log() is silent unless
	 * NEWSPACK_NETWORK_DEBUG is defined; newspack_log reaches production.
	 *
	 * @param mixed  $url     The peer URL that was requested.
	 * @param string $message Why it was refused.
	 */
	private static function log_peer_refusal( $url, string $message ): void {
		if ( ! method_exists( 'Newspack\Logger', 'newspack_log' ) ) {
			return;
		}
		$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : null;
		$port = is_string( $url ) ? wp_parse_url( $url, PHP_URL_PORT ) : null;
		if ( null === $port && is_string( $url ) ) {
			// A URL with no explicit port uses its scheme's default.
			$port = [
				'http'  => 80,
				'https' => 443,
			][ strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ] ?? null;
		}
		\Newspack\Logger::newspack_log(
			'newspack_network_peer_request',
			$message,
			[
				'host' => $host,
				'port' => $port,
			],
			'error'
		);
	}

	/**
	 * Register the redirect guard, unless it is already registered.
	 *
	 * WordPress keeps one registration per callback and priority, so a request started while
	 * another holds the guard must leave it in place for the outer request's remaining hops.
	 *
	 * @return bool Whether this call registered it, and so must remove it.
	 */
	private static function add_redirect_guard(): bool {
		if ( false !== has_action( 'requests-requests.before_redirect', [ __CLASS__, 'assert_safe_redirect' ] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		add_action( 'requests-requests.before_redirect', [ __CLASS__, 'assert_safe_redirect' ] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return true;
	}

	/**
	 * Remove the redirect guard registered by add_redirect_guard().
	 */
	private static function remove_redirect_guard(): void {
		remove_action( 'requests-requests.before_redirect', [ __CLASS__, 'assert_safe_redirect' ] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Refuse a redirect whose target resolves into a private or reserved range.
	 *
	 * Registered on the Requests before_redirect bridge during a peer sideload or peer
	 * request (safe_peer_remote_get()). Throwing aborts the redirect the way core's own
	 * reject_unsafe_urls check does, but through is_safe_sideload_url(), which blocks the
	 * ranges core misses on older WordPress.
	 *
	 * @param string $location Redirect target URL.
	 *
	 * Throwing out of a do_action callback skips the array_pop() in do_action_ref_array(),
	 * so current_filter() keeps reporting this hook for the rest of the request, once per
	 * refused hop. Accepted rather than worked around: every current_filter() check in the
	 * workspace tests a named hook, the request is already failing, and core's
	 * $options['hooks']->register() route is not reachable from a plugin.
	 *
	 * @throws \WpOrg\Requests\Exception If the target is unsafe, on WordPress 6.2+.
	 * @throws \Requests_Exception       If the target is unsafe, on WordPress < 6.2.
	 */
	public static function assert_safe_redirect( $location ): void {
		if ( is_string( $location ) && ! self::is_safe_sideload_url( $location ) ) {
			self::$redirect_refused = true;
			// The namespaced Requests exception only exists on WordPress 6.2+, but this guard
			// protects older versions too, where the class is Requests_Exception. Throw whichever
			// the running core provides so WP_Http catches it and returns a WP_Error, rather than
			// fataling with class-not-found on the exact versions we target.
			if ( class_exists( '\WpOrg\Requests\Exception' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message is not output, and escaping it corrupts the translated string.
				throw new \WpOrg\Requests\Exception( __( 'Refused a sideload redirect to a private or reserved address.', 'newspack-network' ), 'newspack_network_unsafe_sideload_redirect' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- as above.
			throw new \Requests_Exception( __( 'Refused a sideload redirect to a private or reserved address.', 'newspack-network' ), 'newspack_network_unsafe_sideload_redirect' );
		}
	}

	/**
	 * Whether a peer-supplied URL is safe to fetch server-side with media_sideload_image.
	 *
	 * The one place the reasoning for this guard is written down; callers name it rather
	 * than restating it. The sideload runs through wp_safe_remote_get, which blocks RFC1918
	 * and loopback. WordPress 7.1 rejects 169.254.0.0/16 too, but older versions do not, and
	 * nothing in core covers CGNAT 100.64.0.0/10 or benchmarking 198.18.0.0/15 — so a peer
	 * could otherwise point this site at an internal address (SSRF). This adds the ranges
	 * core misses, and resolves hostnames (both A and AAAA) so a name pointing at a blocked
	 * address is refused as well as a literal IP.
	 *
	 * Residual: this validates the address at resolve time, and the fetch re-resolves at
	 * connect time, so a peer that controls a short-TTL record could rebind between the two
	 * (a DNS-rebinding window core shares and does not close either). Closing it fully needs
	 * pinning the connection to the validated IP, which is out of scope for this helper.
	 *
	 * @param mixed $url Candidate URL from the network payload.
	 *
	 * @return bool True only for a valid external http(s) URL clear of private/reserved ranges.
	 */
	public static function is_safe_sideload_url( $url ): bool {
		// wp_http_validate_url enforces the http(s) scheme, the allowed ports, and core's
		// own RFC1918/loopback checks, and rejects any host containing ':' — so IPv6-literal
		// URLs never reach the resolution below. The reserved-range check covers what it misses.
		if ( ! is_string( $url ) || ! wp_http_validate_url( $url ) ) {
			return false;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		// A bracketed IPv6 literal keeps its brackets through wp_parse_url(), so strip them
		// before validating. Unreachable today — wp_http_validate_url() above rejects any
		// host containing ':' — and kept as the thing that would be needed first if core
		// ever relaxed that check.
		$host = trim( $host, '[]' );

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips = [ $host ];
		} else {
			$ips = self::resolve_host( $host );
			if ( null === $ips || empty( $ips ) ) {
				// Unresolvable host, or a lookup we could not complete: fail closed rather
				// than let the fetch resolve it later.
				return false;
			}
		}

		foreach ( $ips as $ip ) {
			if ( self::is_blocked_sideload_ip( $ip ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Resolve a hostname to every IPv4 and IPv6 address it advertises.
	 *
	 * Both families are needed: a host with a public A record and an internal AAAA record
	 * (::1, fe80::, fd00::) would otherwise clear an IPv4-only check while happy-eyeballs
	 * connects over v6.
	 *
	 * @param string $host Hostname to resolve.
	 *
	 * @return string[]|null Resolved IP addresses, empty if the host resolves to none,
	 *                       or null if a lookup failed and the answer is unknown.
	 */
	private static function resolve_host( string $host ): ?array {
		$ips = gethostbynamel( $host );
		$ips = ( false === $ips ) ? [] : $ips;

		// Peers control the hostname, so an unresolvable one would emit an E_WARNING per event;
		// the empty/false return is handled fail-closed below, so the warning carries nothing.
		$aaaa = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		// A query error and "no AAAA records" are different answers, and only the second is
		// safe to act on: false means we never learned the host's v6 addresses, so approving
		// it on its A record alone would skip the v6 half of this check entirely. A host with
		// a public A record and an internal AAAA record clears the guard that way, which is
		// the case this function exists to catch. Absent records return an empty array, so
		// the ordinary A-only host is unaffected.
		if ( false === $aaaa ) {
			return null;
		}

		foreach ( $aaaa as $record ) {
			if ( ! empty( $record['ipv6'] ) ) {
				$ips[] = $record['ipv6'];
			}
		}

		return $ips;
	}

	/**
	 * Whether an IP address falls in a range we refuse to sideload from.
	 *
	 * Covers loopback, the RFC1918 private ranges and the reserved ranges — including
	 * 169.254.0.0/16, which wp_safe_remote_get does not block — plus two ranges PHP's
	 * filter flags omit: RFC6598 CGNAT (100.64.0.0/10, which reaches some cloud metadata
	 * endpoints) and RFC2544 benchmarking (198.18.0.0/15). Kept I/O-free and separate from
	 * is_safe_sideload_url() so the range logic is unit-testable without DNS. A value that
	 * is not a valid IP is treated as blocked, so the guard fails closed.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 *
	 * @return bool True if the address is private or reserved and must be refused.
	 */
	public static function is_blocked_sideload_ip( string $ip ): bool {
		$blocked_early = false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );

		if ( ! $blocked_early ) {
			foreach ( [ '100.64.0.0/10', '198.18.0.0/15' ] as $cidr ) {
				if ( self::ipv4_in_cidr( $ip, $cidr ) ) {
					$blocked_early = true;
					break;
				}
			}
		}

		// PHP's reserved-range flags understand ::ffff:0:0/96 and nothing else, so the other
		// ways of writing a v4 address in v6 slip past: 64:ff9b::a9fe:a9fe and 2002:a9fe:a9fe::
		// both name 169.254.169.254. Neither prefix is routable from our hosts, which have no
		// NAT64 gateway or 6to4 relay, so this is the same defence-in-depth as the CGNAT and
		// benchmarking entries above rather than a reachable hole.
		$blocked = $blocked_early;
		if ( ! $blocked ) {
			foreach ( [ '64:ff9b::/96', '2002::/16' ] as $cidr ) {
				if ( self::ipv6_in_cidr( $ip, $cidr ) ) {
					$blocked = true;
					break;
				}
			}
		}

		/**
		 * Filters whether a resolved address is refused for a peer image sideload, or for
		 * a request to a peer's stored URL (safe_peer_remote_get()).
		 *
		 * This check runs after wp_http_validate_url() and overrides it, so a network
		 * that answers `http_request_host_is_external` to allow its own private
		 * addressing still loses avatar and thumbnail sync, and the Hub's requests to
		 * its Nodes, here. This filter is how such a network opts an address back in;
		 * the default is to refuse. Such a network needs both answers, since the
		 * request itself also goes through core's check.
		 *
		 * @param bool   $blocked Whether the address is refused.
		 * @param string $ip      The resolved IPv4 or IPv6 address.
		 */
		return (bool) apply_filters( 'newspack_network_blocked_sideload_ip', $blocked, $ip );
	}

	/**
	 * Whether an IPv6 address sits inside a CIDR block. Non-IPv6 input returns false.
	 *
	 * @param string $ip   IP address to test.
	 * @param string $cidr CIDR block, e.g. '64:ff9b::/96'.
	 *
	 * @return bool True if $ip is IPv6 and within $cidr.
	 */
	private static function ipv6_in_cidr( string $ip, string $cidr ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return false;
		}
		list( $subnet, $bits ) = explode( '/', $cidr );
		$ip_bytes     = inet_pton( $ip );
		$subnet_bytes = inet_pton( $subnet );
		if ( false === $ip_bytes || false === $subnet_bytes ) {
			return false;
		}
		$bits      = (int) $bits;
		$whole     = intdiv( $bits, 8 );
		$remainder = $bits % 8;
		if ( 0 !== strncmp( $ip_bytes, $subnet_bytes, $whole ) ) {
			return false;
		}
		if ( 0 === $remainder ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $remainder ) ) & 0xff;
		return ( ord( $ip_bytes[ $whole ] ) & $mask ) === ( ord( $subnet_bytes[ $whole ] ) & $mask );
	}

	/**
	 * Whether an IPv4 address sits inside a CIDR block. Non-IPv4 input returns false.
	 *
	 * @param string $ip   IP address to test.
	 * @param string $cidr CIDR block, e.g. '100.64.0.0/10'.
	 *
	 * @return bool True if $ip is IPv4 and within $cidr.
	 */
	private static function ipv4_in_cidr( string $ip, string $cidr ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return false;
		}
		list( $subnet, $bits ) = explode( '/', $cidr );
		$mask = -1 << ( 32 - (int) $bits );
		return ( ip2long( $ip ) & $mask ) === ( ip2long( $subnet ) & $mask );
	}
}
