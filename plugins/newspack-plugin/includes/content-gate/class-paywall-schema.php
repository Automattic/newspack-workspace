<?php
/**
 * Google paywall structured data for gated posts.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Marks a gated post as not free in its schema.org markup, with a `hasPart`
 * naming the gated section. Google uses this to tell a paywall apart from
 * cloaking when a page serves its crawler more text than the reader sees, as
 * front-end metering does.
 *
 * The markup describes the post, not the viewer: it is the same for a
 * subscriber and for a signed-out reader, so a cached page stays correct for
 * everyone it is served to.
 *
 * Each gated view gets the properties once. With Yoast they go on its Article
 * piece, or on its WebPage piece for a view Yoast gives no Article (pages and
 * custom post types, by default). A view where Yoast prints no graph at all
 * gets a standalone node.
 *
 * @see https://developers.google.com/search/docs/appearance/structured-data/paywalled-content
 */
class Paywall_Schema {
	/**
	 * Selector for the gated section. `.entry-content` is the post body in the
	 * classic and block themes alike (core's post-content block adds the class),
	 * and it is the container the metering script locks. A wrapper of our own
	 * would sit between `.entry-content` and its blocks, which the themes'
	 * alignment styles target as direct children.
	 */
	const DEFAULT_CSS_SELECTOR = '.entry-content';

	/**
	 * `@id` of Yoast's Article piece, once it has the properties on this request.
	 *
	 * @var string|null
	 */
	private static $marked_article_id = null;

	/**
	 * Whether Yoast built a schema graph on this request.
	 *
	 * @var bool
	 */
	private static $yoast_graph_built = false;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'wp', [ __CLASS__, 'reset' ] );
		add_filter( 'wpseo_schema_article', [ __CLASS__, 'filter_yoast_schema_article' ] );
		add_filter( 'wpseo_schema_graph', [ __CLASS__, 'filter_yoast_schema_graph' ], 10, 2 );
		// After Yoast, which prints its graph at priority 1.
		add_action( 'wp_head', [ __CLASS__, 'print_standalone_schema' ], 20 );
	}

	/**
	 * Forget what Yoast did on an earlier request in the same process.
	 */
	public static function reset(): void {
		self::$marked_article_id = null;
		self::$yoast_graph_built = false;
	}

	/**
	 * The gated post being viewed, if any.
	 *
	 * Asks whether the post has a gate at all, whoever is looking. Access
	 * Control answers it, or WooCommerce Memberships while that is active.
	 * Pages gating never restricts (privacy policy, checkout and the like)
	 * stay free whatever the gate's rules match.
	 *
	 * @return int Post ID, or 0 when the current view is not a gated post.
	 */
	public static function get_gated_post_id(): int {
		if ( ! is_singular() ) {
			return 0;
		}
		$post_id = (int) get_queried_object_id();
		if ( ! $post_id || Content_Gate::is_excluded_from_gating( $post_id ) || ! Content_Gate::post_has_restrictions( $post_id ) ) {
			return 0;
		}
		return $post_id;
	}

	/**
	 * Add the paywall properties to a schema node. A `hasPart` the node
	 * already carries is kept, with the gated section appended to it.
	 *
	 * @param array $node    Schema node.
	 * @param int   $post_id Gated post ID.
	 * @return array
	 */
	public static function add_paywall_properties( array $node, int $post_id ): array {
		/**
		 * Filters the CSS selector of the gated section in paywall structured data.
		 *
		 * @param string $selector CSS selector. Default '.entry-content'.
		 * @param int    $post_id  Gated post ID.
		 */
		$selector = (string) apply_filters( 'newspack_paywall_schema_css_selector', self::DEFAULT_CSS_SELECTOR, $post_id );

		$parts = $node['hasPart'] ?? [];
		if ( ! is_array( $parts ) || ! array_is_list( $parts ) ) {
			$parts = [ $parts ];
		}
		$parts[] = [
			'@type'               => 'WebPageElement',
			'isAccessibleForFree' => false,
			'cssSelector'         => $selector,
		];

		$node['isAccessibleForFree'] = false;
		$node['hasPart']             = $parts;
		return $node;
	}

	/**
	 * Add the paywall properties to Yoast's Article piece.
	 *
	 * @param mixed $data Article schema data; another filter may have replaced it.
	 * @return mixed
	 */
	public static function filter_yoast_schema_article( $data ) {
		$post_id = self::get_gated_post_id();
		if ( ! $post_id || ! is_array( $data ) ) {
			return $data;
		}
		self::$marked_article_id = (string) ( $data['@id'] ?? '' );
		return self::add_paywall_properties( $data, $post_id );
	}

	/**
	 * Put the properties on Yoast's WebPage piece when the final graph has no
	 * marked Article: the view has none, or a later filter dropped it.
	 *
	 * @param mixed  $graph   Schema graph.
	 * @param object $context Yoast meta tags context; its main schema ID is the WebPage piece's `@id`.
	 * @return mixed
	 */
	public static function filter_yoast_schema_graph( $graph, $context = null ) {
		self::$yoast_graph_built = true;
		$webpage_id              = is_object( $context ) ? ( $context->main_schema_id ?? null ) : null;
		if ( ! $webpage_id || ! is_array( $graph ) ) {
			return $graph;
		}
		if ( null !== self::$marked_article_id && in_array( self::$marked_article_id, array_column( $graph, '@id' ), true ) ) {
			return $graph;
		}
		$post_id = self::get_gated_post_id();
		if ( ! $post_id ) {
			return $graph;
		}
		foreach ( $graph as $index => $node ) {
			if ( is_array( $node ) && ( $node['@id'] ?? null ) === $webpage_id ) {
				$graph[ $index ] = self::add_paywall_properties( $node, $post_id );
				break;
			}
		}
		return $graph;
	}

	/**
	 * Print a standalone Article node on a gated view where Yoast printed no
	 * graph to carry the properties: Yoast is inactive, or its schema output
	 * is turned off.
	 */
	public static function print_standalone_schema(): void {
		if ( self::$yoast_graph_built ) {
			return;
		}
		$post_id = self::get_gated_post_id();
		if ( ! $post_id ) {
			return;
		}
		$schema = self::add_paywall_properties(
			[
				'@context' => 'https://schema.org',
				'@type'    => 'Article',
				'headline' => wp_strip_all_tags( get_post_field( 'post_title', $post_id ) ),
				'url'      => get_permalink( $post_id ),
			],
			$post_id
		);
		printf(
			'<script type="application/ld+json" class="newspack-paywall-schema">%s</script>' . "\n",
			wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG )
		);
	}
}
Paywall_Schema::init();
