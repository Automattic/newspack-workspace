<?php
/**
 * Newspack Custom Bylines.
 *
 * @package Newspack
 */

namespace Newspack;

/**
 * Class to handle custom bylines.
 */
class Bylines {
	/**
	 * Meta key for the active flag.
	 *
	 * @var string
	 */
	const META_KEY_ACTIVE = '_newspack_byline_active';

	/**
	 * Meta key for the byline.
	 *
	 * @var string
	 */
	const META_KEY_BYLINE = '_newspack_byline';

	/**
	 * Initializes the class.
	 */
	public static function init() {
		if ( ! self::is_enabled() ) {
			return;
		}
		add_action( 'init', [ __CLASS__, 'register_post_meta' ] );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_block_editor_assets' ] );
		add_filter( 'pre_newspack_posted_by', [ __CLASS__, 'pre_newspack_posted_by' ] );
		add_filter( 'newspack_blocks_post_authors', [ __CLASS__, 'newspack_blocks_post_authors' ] );
		add_filter( 'newspack_blocks_post_byline', [ __CLASS__, 'newspack_blocks_post_byline' ] );

		// Newspack Network compatibility.
		add_filter( 'newspack_network_distributed_post_meta', [ __CLASS__, 'newspack_network_distributed_post_meta' ], 10, 2 );
		add_action( 'newspack_network_incoming_post_inserted', [ __CLASS__, 'newspack_network_incoming_post_inserted' ], 10, 3 );
		add_filter( 'the_author', [ __CLASS__, 'replace_feed_author' ], 99, 1 );
	}

	/**
	 * Checks if the feature is enabled.
	 *
	 * True when:
	 * - NEWSPACK_CUSTOM_BYLINES_DISABLED is not defined or is false.
	 *
	 * @return bool True if the feature is enabled, false otherwise.
	 */
	public static function is_enabled() {
		/**
		 * Disables Newspack's custom bylines feature which provides enhanced
		 * author attribution capabilities beyond standard WordPress.
		 *
		 * @constant NEWSPACK_CUSTOM_BYLINES_DISABLED
		 * @type     bool
		 * @default  Custom bylines feature enabled
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_CUSTOM_BYLINES_DISABLED', true );
		 */
		return ! defined( 'NEWSPACK_CUSTOM_BYLINES_DISABLED' ) || ! NEWSPACK_CUSTOM_BYLINES_DISABLED;
	}


	/**
	 * Get the post types that support custom bylines.
	 *
	 * @return string[] Post type slugs.
	 */
	public static function get_post_types(): array {
		/**
		 * Filters the post types that support custom bylines.
		 *
		 * Runs on `init`, so add to it before then. A post type added here needs
		 * `custom-fields` support for the editor to read and save the byline over
		 * REST, and `author` support for the byline to start from the post author.
		 *
		 * @param string[] $post_types Post type slugs. Default `[ 'post' ]`.
		 */
		$post_types = \apply_filters( 'newspack_bylines_post_types', [ 'post' ] );
		return array_values( array_unique( array_filter( (array) $post_types, 'is_string' ) ) );
	}

	/**
	 * Enqueue block editor scripts and styles.
	 */
	public static function enqueue_block_editor_assets() {
		if ( ! is_admin() ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! $screen->is_block_editor() || ! \registered_meta_key_exists( 'post', self::META_KEY_ACTIVE, $screen->post_type ) ) {
			return;
		}
		\wp_enqueue_script(
			'newspack-bylines',
			Newspack::plugin_url() . '/dist/bylines.js',
			[],
			Newspack::asset_version( 'bylines' ),
			true
		);
		\wp_localize_script(
			'newspack-bylines',
			'newspackBylines',
			[
				'metaKeyActive' => self::META_KEY_ACTIVE,
				'metaKeyByline' => self::META_KEY_BYLINE,
				'siteUrl'       => \get_site_url(),
			]
		);
		\wp_enqueue_style(
			'newspack-bylines',
			Newspack::plugin_url() . '/dist/bylines.css',
			[],
			Newspack::asset_version( 'bylines' )
		);
	}

	/**
	 * Registers custom byline post meta.
	 */
	public static function register_post_meta() {
		foreach ( self::get_post_types() as $post_type ) {
			\register_post_meta(
				$post_type,
				self::META_KEY_ACTIVE,
				[
					'default'       => false,
					'description'   => 'Whether custom bylines is enabled for the post.',
					'show_in_rest'  => true,
					'single'        => true,
					'type'          => 'boolean',
					'auth_callback' => [ __CLASS__, 'auth_callback' ],
				]
			);
			\register_post_meta(
				$post_type,
				self::META_KEY_BYLINE,
				[
					'default'           => '',
					'description'       => 'A custom byline for the post',
					'show_in_rest'      => [
						'prepare_callback' => [ __CLASS__, 'sanitize_byline' ],
					],
					'single'            => true,
					'type'              => 'string',
					'auth_callback'     => [ __CLASS__, 'auth_callback' ],
					'sanitize_callback' => [ __CLASS__, 'sanitize_byline' ],
				]
			);
		}
	}

	/**
	 * Limit a byline to the markup allowed in post content.
	 *
	 * The byline is rendered as HTML in the editor as well as on the front end, so it
	 * is limited on save, and again in REST responses and the byline HTML, which also
	 * covers values written outside the meta API. Author tokens pass through as text.
	 *
	 * @param mixed $byline Byline.
	 *
	 * @return string The byline, limited to the post allowlist.
	 */
	public static function sanitize_byline( mixed $byline ): string {
		return is_string( $byline ) ? wp_kses_post( $byline ) : '';
	}

	/**
	 * Auth callback for custom post meta.
	 *
	 * Checks the post itself, so post types with their own capabilities are respected.
	 *
	 * @param bool   $allowed   Whether the user can add the post meta.
	 * @param string $meta_key  The meta key.
	 * @param int    $object_id Post ID.
	 * @param int    $user_id   User ID.
	 *
	 * @return bool True if the user can edit the post, false otherwise.
	 */
	public static function auth_callback( $allowed = false, $meta_key = '', $object_id = 0, $user_id = 0 ): bool {
		$user_id = $user_id > 0 ? $user_id : \get_current_user_id();
		if ( empty( $object_id ) ) {
			return \user_can( $user_id, 'edit_posts' );
		}
		return \user_can( $user_id, 'edit_post', $object_id );
	}

	/**
	 * Get the post custom byline HTML markup.
	 *
	 * @param bool $include_avatars Whether to include avatars in the markup.
	 * @param bool $byline_wrapper Whether to wrap the byline in a span element.
	 * @param int  $post_id Optional post ID. Defaults to current post.
	 *
	 * @return false|string The post custom byline HTML markup or false if not available.
	 */
	public static function get_post_byline_html( $include_avatars = true, $byline_wrapper = true, $post_id = null ) {
		if ( ! $post_id ) {
			$post_id = \get_the_ID();
		}

		$byline_is_active = \get_post_meta( $post_id, self::META_KEY_ACTIVE, true );
		if ( ! $byline_is_active ) {
			return false;
		}

		$byline = self::sanitize_byline( \get_post_meta( $post_id, self::META_KEY_BYLINE, true ) );
		if ( ! $byline ) {
			return false;
		}

		$byline_html = self::replace_author_shortcodes( $byline );
		if ( $byline_wrapper ) {
			$byline_html = '<span class="byline">' . $byline_html . '</span>';
		}
		if ( $include_avatars ) {
			$byline_html = self::get_authors_avatars( $byline ) . $byline_html;
		}
		return $byline_html;
	}

	/**
	 * Get the custom byline HTML for a specific post.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string|null The custom byline HTML or null if not active.
	 */
	public static function get_custom_byline_html( $post_id = null ) {
		if ( ! self::is_enabled() ) {
			return null;
		}

		// Get byline HTML without avatars or wrapper.
		$byline_html = self::get_post_byline_html( false, false, $post_id );

		// Convert false to null for consistency.
		return $byline_html === false ? null : $byline_html;
	}

	/**
	 * Short-circuit the "posted by" text to render the custom byline.
	 *
	 * @return string
	 */
	public static function pre_newspack_posted_by() {
		$byline = self::get_post_byline_html();
		if ( ! $byline ) {
			return false;
		}
		return wp_kses_post( $byline );
	}

	/**
	 * Replace author shortcodes on byline for HTML markup.
	 *
	 * @param string $byline Byline with author shortcodes on it.
	 *
	 * @return string
	 */
	public static function replace_author_shortcodes( $byline ) {
		return preg_replace_callback(
			'/\[Author id=(\d+)\](.*?)\[\/Author\]/',
			function( $matches ) {
				$author_id = $matches[1];

				$author = get_user_by( 'id', $author_id );
				if ( ! $author ) {
					return $matches[2];
				}

				return sprintf(
					/* translators: 1: Author avatar. 2: author link. */
					'<span class="author vcard"><a class="url fn n" href="%1$s">%2$s</a></span>',
					esc_url( get_author_posts_url( $author_id ) ),
					esc_html( get_the_author_meta( 'display_name', $author_id ) )
				);
			},
			$byline
		);
	}

	/**
	 * Return author avatars for authors present in the byline.
	 *
	 * @param string $byline Byline with author shortcodes on it.
	 *
	 * @return string
	 */
	public static function get_authors_avatars( $byline ) {
		$author_ids = self::extract_author_ids_from_shortcode( $byline );
		$avatars = '';

		foreach ( $author_ids as $author_id ) {
			$author = get_user_by( 'id', $author_id );
			if ( ! $author ) {
				continue;
			}

			$avatars .= '<span class="author-avatar">' . get_avatar( $author->ID ) . '</span>';
		}

		return $avatars;
	}

	/**
	 * Return all author ID's from shortcode.
	 *
	 * @param string $byline  Byline with author shortcodes on it.
	 */
	public static function extract_author_ids_from_shortcode( $byline ) {
		preg_match_all( '/\[Author\s+id\s*=\s*(\d+)\]/i', $byline, $matches );
		return array_map( 'intval', $matches[1] );
	}

	/**
	 * Return post authors according to the byline.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array $authors The authors.
	 */
	public static function get_post_byline_authors( $post_id = null ) {
		if ( ! $post_id ) {
			$post_id = \get_the_ID();
		}

		$byline_is_active = \get_post_meta( $post_id, self::META_KEY_ACTIVE, true );
		if ( ! $byline_is_active ) {
			return [];
		}

		$byline = \get_post_meta( $post_id, self::META_KEY_BYLINE, true );
		if ( ! $byline ) {
			return [];
		}

		$author_ids = self::extract_author_ids_from_shortcode( $byline );
		return array_map(
			function( $author_id ) {
				return get_user_by( 'id', $author_id );
			},
			$author_ids
		);
	}

	/**
	 * Filter Newspack Blocks Authors.
	 *
	 * @param object[] $authors The authors.
	 *
	 * @return object[] $authors The authors.
	 */
	public static function newspack_blocks_post_authors( $authors ) {
		if ( ! self::is_enabled() ) {
			return $authors;
		}

		$byline_authors = self::get_post_byline_authors();
		if ( empty( $byline_authors ) ) {
			return $authors;
		}

		$authors = [];
		foreach ( $byline_authors as $author ) {
			$authors[] = (object) [
				'ID'            => $author->ID,
				'avatar'        => get_avatar( $author->ID, 48 ),
				'url'           => get_author_posts_url( $author->ID ),
				'user_nicename' => $author->user_nicename,
				'display_name'  => $author->display_name,
			];
		}

		return $authors;
	}

	/**
	 * Filter Newspack Blocks Byline.
	 *
	 * @param string $byline The byline.
	 *
	 * @return string $byline The byline.
	 */
	public static function newspack_blocks_post_byline( $byline ) {
		if ( ! self::is_enabled() ) {
			return $byline;
		}

		$custom_byline = self::get_post_byline_html( false, false );

		if ( ! $custom_byline ) {
			return $byline;
		}

		return $custom_byline;
	}

	/**
	 * Filters the post meta data for distribution and add a new method with a mapping of author IDs to author emails.
	 *
	 * @param array   $meta The post meta data.
	 * @param WP_Post $post The post object.
	 */
	public static function newspack_network_distributed_post_meta( $meta, $post ) {
		$byline_is_active = \get_post_meta( $post->ID, self::META_KEY_ACTIVE, true );
		if ( ! $byline_is_active ) {
			return $meta;
		}

		$byline = \get_post_meta( $post->ID, self::META_KEY_BYLINE, true );

		$author_ids = self::extract_author_ids_from_shortcode( $byline );

		if ( empty( $author_ids ) ) {
			return $meta;
		}

		$mapping = [];
		// create a mapping of author IDs to author emails.
		foreach ( $author_ids as $author_id ) {
			$mapping[ $author_id ] = get_the_author_meta( 'user_email', $author_id );
		}

		$meta['_newspack_byline_network_authors'] = [ wp_json_encode( $mapping ) ];

		return $meta;
	}

	/**
	 * After an incoming post is inserted, update the IDs with the IDs in the target site, based on the mapping that was sent.
	 * If an author ID is not found in the mapping, remove the entire author shortcode and keep only the author name.
	 *
	 * @param int   $post_id   The post ID.
	 * @param bool  $is_linked Whether the post is linked.
	 * @param array $payload   The post payload.
	 */
	public static function newspack_network_incoming_post_inserted( $post_id, $is_linked, $payload ) {
		if ( ! $is_linked ) {
			return;
		}

		$byline = get_post_meta( $post_id, self::META_KEY_BYLINE, true );
		if ( empty( $byline ) ) {
			return;
		}

		$mapping = get_post_meta( $post_id, '_newspack_byline_network_authors', true );
		$mapping = json_decode( $mapping, true );

		// If mapping is empty, set it to empty array so we still process shortcodes.
		if ( empty( $mapping ) ) {
			$mapping = [];
		}

		// Process all author shortcodes in one pass.
		$byline = preg_replace_callback(
			'/\[Author id=(\d+)\](.*?)\[\/Author\]/',
			function( $matches ) use ( $mapping ) {
				$author_id = $matches[1];
				$author_name = $matches[2];

				// If the author ID is not in the mapping, return just the author name.
				if ( ! array_key_exists( $author_id, $mapping ) ) {
					return $author_name;
				}

				// If the author ID is in the mapping but no local user found, return just the author name.
				$author_email = $mapping[ $author_id ];
				$local_user = get_user_by( 'email', $author_email );
				if ( ! $local_user ) {
					return $author_name;
				}

				// Return the original shortcode with updated ID.
				return sprintf( '[Author id=%d]%s[/Author]', $local_user->ID, $author_name );
			},
			$byline
		);

		update_post_meta( $post_id, self::META_KEY_BYLINE, $byline );
	}

	/**
	 * Replace feed author with byline.
	 *
	 * @param string $display_name The author display name.
	 */
	public static function replace_feed_author( $display_name ) {
		if ( is_feed() ) {
			$byline = self::get_post_byline_html( false, false );
			if ( $byline ) {
				// Feed templates print the author as-is: bare in Atom, and inside CDATA in RSS2 and
				// RDF, where a `]]>` would end the section. So the decoded text has `&`, `<` and `>`
				// escaped: esc_html() would keep HTML-only entities such as `&nbsp;`, which XML does
				// not define. Quotes stay literal, as core prints them in author names, since CDATA
				// readers would otherwise show `&#039;`.
				$display_name = htmlspecialchars( html_entity_decode( wp_strip_all_tags( $byline ), ENT_QUOTES | ENT_HTML5 ), ENT_NOQUOTES, 'UTF-8' );
			}
		}
		return $display_name;
	}
}
Bylines::init();
