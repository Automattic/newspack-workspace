<?php
/**
 * Post Date features: time-ago and modified date.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Post Date class.
 */
class Post_Date {

	/**
	 * Default number of days for the time-ago cutoff.
	 * Posts older than this show the full date instead.
	 *
	 * @var int
	 */
	const DEFAULT_TIME_AGO_CUTOFF_DAYS = 14;

	/**
	 * Default time-ago cutoff in days when the updated date feature is enabled.
	 *
	 * @var int
	 */
	const DEFAULT_UPDATED_DATE_TIME_AGO_CUTOFF_DAYS = 1;

	/**
	 * Block attribute that places the updated date in a published date block.
	 *
	 * @var string
	 */
	const UPDATED_DATE_ATTRIBUTE = 'newspackUpdatedDate';

	/**
	 * Values of the updated date attribute.
	 *
	 * @var string[]
	 */
	const UPDATED_DATE_POSITIONS = [ 'hide', 'same-line', 'next-line' ];

	/**
	 * Id of the script module holding the JavaScript parts of the post summary field.
	 *
	 * @var string
	 */
	const FIELD_SCRIPT_MODULE = '@newspack/updated-date-field';

	/**
	 * Theme mod keys to migrate on theme switch.
	 *
	 * @var string[]
	 */
	const THEME_MOD_KEYS = [
		'post_time_ago',
		'post_time_ago_cut_off',
		'post_updated_date',
		'post_updated_date_threshold',
	];

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_filter( 'is_protected_meta', [ __CLASS__, 'protect_toggle_meta' ], 10, 3 );
		add_action( 'after_switch_theme', [ __CLASS__, 'migrate_date_settings' ], 10, 2 );
		add_filter( 'register_block_type_args', [ __CLASS__, 'register_block_type_args' ], 10, 2 );
		add_filter( 'render_block_core/post-date', [ __CLASS__, 'filter_post_date_block' ], 10, 3 );
		add_filter( 'get_the_date', [ __CLASS__, 'filter_get_the_date' ], 10, 3 );
		add_filter( 'newspack_blocks_formatted_displayed_post_date', [ __CLASS__, 'filter_blocks_formatted_date' ], 10, 2 );
		add_filter( 'newspack_blocks_formatted_displayed_updated_date', [ __CLASS__, 'filter_blocks_formatted_updated_date' ], 10, 2 );
		// After other plugins have asked, so these rules have the last word.
		add_filter( 'newspack_blocks_display_updated_date', [ __CLASS__, 'filter_blocks_display_updated_date' ], 100, 2 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
		add_action( 'init', [ __CLASS__, 'register_field_script_module' ] );
		add_action( 'wp_entity_fields_api_init', [ __CLASS__, 'register_updated_date_field' ] );
		add_filter( 'rest_post_dispatch', [ __CLASS__, 'add_field_to_post_summary' ], 10, 3 );
		add_action( 'enqueue_block_assets', [ __CLASS__, 'enqueue_block_assets' ] );
		add_action( 'newspack_theme_posted_on', [ __CLASS__, 'render_updated_date_classic' ] );
		add_filter( 'body_class', [ __CLASS__, 'add_body_show_updated' ] );
		add_filter( 'newspack_theme_include_hidden_updated_time', [ __CLASS__, 'suppress_theme_hidden_updated_time' ] );
	}

	/**
	 * Convert a date string to "X ago" format if within cutoff.
	 *
	 * @param string $date_string Date in 'Y-m-d H:i:s' format (GMT).
	 * @param int    $cutoff_days Number of days for cutoff.
	 * @return string|null Relative date string or null if beyond cutoff.
	 */
	public static function convert_to_time_ago( $date_string, $cutoff_days ) {
		$timestamp = strtotime( $date_string );
		if ( false === $timestamp ) {
			return null;
		}
		$now    = time();
		$diff   = $now - $timestamp;
		$cutoff = $cutoff_days * DAY_IN_SECONDS;

		if ( $diff < 0 || $diff >= $cutoff ) {
			return null;
		}

		/* translators: %s: Human-readable time difference. */
		return sprintf( __( '%s ago', 'newspack-plugin' ), human_time_diff( $timestamp, $now ) );
	}

	/**
	 * Determine whether the updated date should be displayed for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function should_display_updated_date( $post_id = 0 ) {
		if ( ! $post_id ) {
			$post_id = get_the_ID();
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		/** This filter is documented in includes/class-post-date.php */
		$post_types = apply_filters( 'newspack_updated_date_supported_post_types', [ 'post' ] );
		if ( ! in_array( $post->post_type, $post_types, true ) ) {
			return false;
		}

		$sitewide  = get_theme_mod( 'post_updated_date', false );
		$show_meta = get_post_meta( $post_id, 'newspack_show_updated_date', true );
		$hide_meta = get_post_meta( $post_id, 'newspack_hide_updated_date', true );

		// Per-post show override bypasses threshold (matches classic theme behavior).
		if ( ! $sitewide && $show_meta ) {
			return true;
		}

		// The editor offers this flag only while the sitewide setting is on, so
		// a flag saved before the setting was turned off can't hide anything.
		if ( $sitewide && $hide_meta ) {
			return false;
		}

		/**
		 * Filters whether a post shows its updated date, before the sitewide
		 * setting and its threshold decide. The per-post choice the editor
		 * offers still wins: "Shown" while the setting is off, "Hidden"
		 * while it is on.
		 *
		 * @param bool|null $override True to show the updated date, false to hide it, or null to leave it to the site's settings.
		 * @param \WP_Post  $post     Post.
		 */
		$override = apply_filters( 'newspack_updated_date_override', null, $post );
		if ( null !== $override ) {
			return (bool) $override;
		}

		if ( ! $sitewide ) {
			return false;
		}

		// Apply threshold.
		$threshold = (int) get_theme_mod( 'post_updated_date_threshold', 24 );
		$published = self::get_timestamp( $post, 'date' );
		$modified  = self::get_timestamp( $post, 'modified' );

		if ( false === $published || false === $modified ) {
			return false;
		}

		if ( ( $modified - $published ) < $threshold * HOUR_IN_SECONDS ) {
			return false;
		}

		return true;
	}

	/**
	 * Get when a post was published or last modified, as plugins report it.
	 *
	 * Reads through `get_the_date()` and `get_the_modified_date()` rather than
	 * the stored columns, so a plugin that dates a post by something saved
	 * elsewhere (a live blog's newest update, for example) is respected.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string   $field 'date' or 'modified'.
	 * @return int|false Unix timestamp, or false when the post has no such date.
	 */
	private static function get_timestamp( $post, $field ) {
		$date = 'modified' === $field ? get_the_modified_date( DATE_W3C, $post ) : get_the_date( DATE_W3C, $post );
		return is_string( $date ) && '' !== $date ? strtotime( $date ) : false;
	}

	/**
	 * Convert a post's modified date to "X ago" format if within cutoff.
	 *
	 * @param \WP_Post $post Post.
	 * @return string|null Relative date string or null if beyond cutoff.
	 */
	private static function modified_time_ago( $post ) {
		$modified = self::get_timestamp( $post, 'modified' );
		if ( false === $modified ) {
			return null;
		}
		return self::convert_to_time_ago( gmdate( 'Y-m-d H:i:s', $modified ), self::get_time_ago_cutoff_days() );
	}

	/**
	 * Get the effective time-ago cutoff in days. Reduced to 1 day when the
	 * updated date feature is also enabled.
	 *
	 * @return int Cutoff in days.
	 */
	public static function get_time_ago_cutoff_days() {
		$cutoff = get_theme_mod( 'post_updated_date', false )
			? self::DEFAULT_UPDATED_DATE_TIME_AGO_CUTOFF_DAYS
			: (int) get_theme_mod( 'post_time_ago_cut_off', self::DEFAULT_TIME_AGO_CUTOFF_DAYS );

		return (int) apply_filters( 'newspack_time_ago_cutoff_days', $cutoff );
	}

	/**
	 * Replace the text content of a <time> tag, preserving any <a> wrapper.
	 *
	 * @param string $block_content Block HTML containing a <time> tag.
	 * @param string $new_text      Replacement text (should already be escaped).
	 * @return string Modified block content, or original if no <time> tag found.
	 */
	private static function replace_time_text( $block_content, $new_text ) {
		return preg_replace_callback(
			'/(<time[^>]*>)(.*?)(<\/time>)/s',
			function ( $matches ) use ( $new_text ) {
				// Preserve <a> wrapper when isLink is enabled.
				if ( preg_match( '/^(\s*<a\s[^>]*>).*?(<\/a>\s*)$/s', $matches[2], $link ) ) {
					return $matches[1] . $link[1] . $new_text . $link[2] . $matches[3];
				}
				return $matches[1] . $new_text . $matches[3];
			},
			$block_content,
			1
		) ?? $block_content;
	}

	/**
	 * Apply time-ago conversion to block content if enabled and within cutoff.
	 *
	 * @param string $block_content Rendered block content containing a <time> tag.
	 * @return string Block content with time-ago applied, or unchanged.
	 */
	private static function maybe_apply_time_ago_to_block( $block_content ) {
		if ( ! get_theme_mod( 'post_time_ago', false ) || str_contains( $block_content, 'data-newspack-absolute-date' ) ) {
			return $block_content;
		}

		if ( ! preg_match( '/datetime="([^"]+)"/', $block_content, $matches ) ) {
			return $block_content;
		}

		$cutoff_days = self::get_time_ago_cutoff_days();
		$gmt_date    = gmdate( 'Y-m-d H:i:s', strtotime( $matches[1] ) );
		$time_ago    = self::convert_to_time_ago( $gmt_date, $cutoff_days );

		if ( null === $time_ago ) {
			return $block_content;
		}

		return self::replace_time_text( $block_content, esc_html( $time_ago ) );
	}

	/**
	 * Register the updated date attribute on core/post-date.
	 *
	 * @param array  $args       Block type arguments.
	 * @param string $block_type Block type name.
	 * @return array
	 */
	public static function register_block_type_args( $args, $block_type ) {
		if ( 'core/post-date' !== $block_type ) {
			return $args;
		}
		$args['attributes'] = array_merge(
			$args['attributes'] ?? [],
			[
				self::UPDATED_DATE_ATTRIBUTE => [
					'type'    => 'string',
					'enum'    => self::UPDATED_DATE_POSITIONS,
					'default' => 'hide',
				],
			]
		);
		return $args;
	}

	/**
	 * Append the post's updated date to a published date block, on the same
	 * line or the next one, as the block's updated date setting asks. A block
	 * showing a date set by hand rather than the post's is left alone.
	 *
	 * @param string         $block_content Rendered block content.
	 * @param array          $block         Block data.
	 * @param \WP_Block|null $instance      Block instance, when available.
	 * @return string Block content with the updated date, or unchanged.
	 */
	private static function maybe_append_updated_date( string $block_content, array $block, ?\WP_Block $instance = null ): string {
		$position = $block['attrs'][ self::UPDATED_DATE_ATTRIBUTE ] ?? 'hide';
		if ( ! in_array( $position, [ 'same-line', 'next-line' ], true ) || '' === $block_content ) {
			return $block_content;
		}
		if ( isset( $block['attrs']['datetime'] ) && ! isset( $block['attrs']['metadata']['bindings']['datetime'] ) ) {
			return $block_content;
		}

		$post_id = $instance instanceof \WP_Block && ! empty( $instance->context['postId'] ) ? (int) $instance->context['postId'] : get_the_ID();
		if ( ! $post_id || ! self::should_display_updated_date( $post_id ) ) {
			return $block_content;
		}
		$post = get_post( $post_id );

		$format = $block['attrs']['format'] ?? '';
		if ( 'human-diff' === $format ) {
			$modified = self::get_timestamp( $post, 'modified' );
			/* translators: %s: Human-readable time difference. */
			$date_text = sprintf( __( '%s ago', 'newspack-plugin' ), human_time_diff( $modified ) );
		} else {
			$date_text = get_the_modified_date( $format, $post );
		}
		if ( get_theme_mod( 'post_time_ago', false ) && ! str_contains( $block_content, 'data-newspack-absolute-date' ) ) {
			$time_ago = self::modified_time_ago( $post );
			if ( null !== $time_ago ) {
				$date_text = $time_ago;
			}
		}

		$updated = sprintf(
			'<time class="wp-block-post-date__updated" datetime="%1$s" data-newspack-modified>%2$s</time>',
			esc_attr( get_the_modified_date( DATE_W3C, $post ) ),
			/* translators: %s: Modified date. */
			esc_html( sprintf( __( 'Updated %s', 'newspack-plugin' ), $date_text ) )
		);
		if ( 'same-line' === $position ) {
			$updated = sprintf(
				' <span class="wp-block-post-date__separator" aria-hidden="true">%s</span> ',
				esc_html_x( '·', 'separates the published and updated dates', 'newspack-plugin' )
			) . $updated;
		} else {
			$updated = '<div class="wp-block-post-date__updated-line">' . $updated . '</div>';
		}

		$closing = strrpos( $block_content, '</div>' );
		if ( false === $closing ) {
			return $block_content;
		}
		return substr_replace( $block_content, $updated, $closing, 0 );
	}

	/**
	 * Filter the render output of core/post-date blocks.
	 * Handles time-ago conversion, modified date visibility, and "Updated" label.
	 *
	 * Other plugins can keep a block's absolute date by putting a data-newspack-absolute-date
	 * attribute on the block's wrapper or its <time> element in a render_block_core/post-date
	 * filter that runs before this one (priority 10). The relative-time script honors the
	 * same attribute on cached pages.
	 *
	 * @param string         $block_content Rendered block content.
	 * @param array          $block         Block data.
	 * @param \WP_Block|null $instance      Block instance.
	 * @return string Filtered block content.
	 */
	public static function filter_post_date_block( $block_content, $block, $instance = null ) {
		// Detect modified date blocks via CSS class or block bindings attributes.
		$is_modified = str_contains( $block_content, 'wp-block-post-date__modified-date' )
			|| ( isset( $block['attrs']['metadata']['bindings']['datetime']['args']['field'] )
				&& 'modified' === $block['attrs']['metadata']['bindings']['datetime']['args']['field'] )
			|| ( isset( $block['attrs']['displayType'] ) && 'modified' === $block['attrs']['displayType'] );

		// Handle modified date visibility.
		if ( $is_modified ) {
			$post_id = get_the_ID();
			if ( ! self::should_display_updated_date( $post_id ) ) {
				return '';
			}
			if ( empty( $block_content ) ) {
				return '';
			}

			$block_content = self::maybe_apply_time_ago_to_block( $block_content );

			// Wrap the date text with a translatable "Updated %s" label.
			$date_text = wp_strip_all_tags( preg_match( '/(<time[^>]*>)(.*?)(<\/time>)/s', $block_content, $m ) ? $m[2] : '' );
			/* translators: %s: Modified date. */
			$label = sprintf( esc_html__( 'Updated %s', 'newspack-plugin' ), $date_text );
			$block_content = self::replace_time_text( $block_content, $label );

			// Mark as modified so the relative-time JS can skip text replacement,
			// even when core omits the wp-block-post-date__modified-date class (block bindings path).
			$processor = new \WP_HTML_Tag_Processor( $block_content );
			if ( $processor->next_tag() ) {
				$processor->set_attribute( 'data-newspack-modified', '' );
				$block_content = $processor->get_updated_html();
			}
			return $block_content;
		}

		$block_content = self::maybe_apply_time_ago_to_block( $block_content );
		return self::maybe_append_updated_date( (string) $block_content, $block, $instance );
	}

	/**
	 * Filter get_the_date() for classic theme support.
	 *
	 * @param string   $the_date Formatted date.
	 * @param string   $format   Date format.
	 * @param \WP_Post $post     Post object.
	 * @return string
	 */
	public static function filter_get_the_date( $the_date, $format, $post ) {
		if ( ! get_theme_mod( 'post_time_ago', false ) ) {
			return $the_date;
		}

		// Only convert the default date format (empty string). Explicit formats must be preserved
		// because they may be machine-readable (ISO 8601, Unix) or requested by templates/blocks.
		if ( ! empty( $format ) ) {
			return $the_date;
		}

		// Only convert dates in the loop to avoid affecting archive titles
		// (e.g. "Daily Archives: 2 days ago") and other contexts.
		if ( ! in_the_loop() ) {
			return $the_date;
		}

		$time_ago = self::convert_to_time_ago( $post->post_date_gmt, self::get_time_ago_cutoff_days() );

		return null !== $time_ago ? $time_ago : $the_date;
	}

	/**
	 * Filter formatted date for Newspack Blocks Homepage Posts.
	 *
	 * @param string   $date Formatted date.
	 * @param \WP_Post $post Post object.
	 * @return string
	 */
	public static function filter_blocks_formatted_date( $date, $post ) {
		if ( ! get_theme_mod( 'post_time_ago', false ) ) {
			return $date;
		}

		$time_ago = self::convert_to_time_ago( $post->post_date_gmt, self::get_time_ago_cutoff_days() );

		return null !== $time_ago ? $time_ago : $date;
	}

	/**
	 * Keeps a Homepage Posts card from showing an updated date its byline
	 * wouldn't (should_display_updated_date()), such as one the editor hid.
	 * Only a `newspack_blocks_display_updated_date` callback turns it on; the
	 * sitewide setting alone leaves cards on their publish date.
	 *
	 * @param bool     $display Whether the card shows the post's updated date.
	 * @param \WP_Post $post    Post object.
	 * @return bool
	 */
	public static function filter_blocks_display_updated_date( $display, $post ) {
		return $display && $post instanceof \WP_Post && self::should_display_updated_date( $post->ID );
	}

	/**
	 * Filter formatted updated date for Newspack Blocks Homepage Posts.
	 *
	 * @param string   $date Formatted date.
	 * @param \WP_Post $post Post object.
	 * @return string
	 */
	public static function filter_blocks_formatted_updated_date( $date, $post ) {
		if ( ! get_theme_mod( 'post_time_ago', false ) || ! $post instanceof \WP_Post ) {
			return $date;
		}

		$time_ago = self::modified_time_ago( $post );

		return null !== $time_ago ? $time_ago : $date;
	}

	/**
	 * Render updated date for classic (non-block) themes.
	 * Hooked to `newspack_theme_posted_on` which fires inside `newspack_posted_on()`.
	 */
	public static function render_updated_date_classic() {
		if ( wp_is_block_theme() || ! is_singular() ) {
			return;
		}

		$post_id = get_the_ID();
		if ( ! self::should_display_updated_date( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$modified_date = get_the_modified_date( '', $post );
		if ( get_theme_mod( 'post_time_ago', false ) ) {
			$time_ago = self::modified_time_ago( $post );
			if ( null !== $time_ago ) {
				$modified_date = $time_ago;
			}
		}

		printf(
			'<span class="updated-label">%1$s </span><time class="updated" datetime="%2$s">%3$s</time>',
			esc_html__( 'Updated', 'newspack-plugin' ),
			esc_attr( get_the_modified_date( DATE_W3C, $post ) ),
			esc_html( $modified_date )
		);
	}

	/**
	 * Add 'show-updated' body class when the updated date should display on classic themes.
	 *
	 * @param string[] $classes Body CSS classes.
	 * @return string[]
	 */
	public static function add_body_show_updated( $classes ) {
		if ( wp_is_block_theme() || ! is_singular() ) {
			return $classes;
		}
		if ( self::should_display_updated_date() ) {
			$classes[] = 'show-updated';
		}
		return $classes;
	}

	/**
	 * Suppress the theme's hidden <time class="updated"> when the plugin handles it.
	 *
	 * @param bool $include Whether to include the hidden updated time.
	 * @return bool
	 */
	public static function suppress_theme_hidden_updated_time( $include ) {
		if ( wp_is_block_theme() || ! is_singular() ) {
			return $include;
		}
		if ( self::should_display_updated_date() ) {
			return false;
		}
		return $include;
	}

	/**
	 * Register per-post meta for the updated date choice.
	 */
	public static function register_meta() {
		/**
		 * Filters the post types that support the updated date feature.
		 *
		 * @param string[] $post_types Array of post type slugs. Default: [ 'post' ].
		 */
		$post_types = apply_filters( 'newspack_updated_date_supported_post_types', [ 'post' ] );
		foreach ( $post_types as $post_type ) {
			register_post_meta(
				$post_type,
				'newspack_hide_updated_date',
				[
					'show_in_rest'  => true,
					'single'        => true,
					'type'          => 'boolean',
					'default'       => false,
					'auth_callback' => [ __CLASS__, 'auth_callback' ],
				]
			);
			register_post_meta(
				$post_type,
				'newspack_show_updated_date',
				[
					'show_in_rest'  => true,
					'single'        => true,
					'type'          => 'boolean',
					'default'       => false,
					'auth_callback' => [ __CLASS__, 'auth_callback' ],
				]
			);
		}
	}

	/**
	 * Auth callback for post meta.
	 *
	 * @param bool   $allowed  Whether the user can add the post meta.
	 * @param string $meta_key The meta key.
	 * @param int    $post_id  Post ID.
	 * @return bool
	 */
	public static function auth_callback( $allowed, $meta_key, $post_id ) {
		return current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Keep the updated-date meta out of the block editor's Custom Fields panel.
	 *
	 * The panel posts the value each field had when the editor loaded, after the
	 * post itself saves. Left unprotected, that stale value overwrites whatever the
	 * sidebar just saved. Protected meta is neither listed in the panel nor written
	 * from its form, while the sidebar's REST saves still answer to the
	 * auth_callback registered in register_meta().
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $meta_key     Meta key.
	 * @param string $meta_type    Object type the meta belongs to.
	 * @return bool
	 */
	public static function protect_toggle_meta( $is_protected, $meta_key, $meta_type ) {
		if ( 'post' === $meta_type && in_array( $meta_key, [ 'newspack_hide_updated_date', 'newspack_show_updated_date' ], true ) ) {
			return true;
		}
		return $is_protected;
	}

	/**
	 * Migrate date settings from old theme to new theme on theme switch.
	 *
	 * @param string    $old_name  Old theme name.
	 * @param \WP_Theme $old_theme Old theme object.
	 */
	public static function migrate_date_settings( $old_name, $old_theme ) {
		$old_stylesheet = $old_theme->get_stylesheet();
		$old_mods       = get_option( "theme_mods_$old_stylesheet", [] );

		foreach ( self::THEME_MOD_KEYS as $key ) {
			if ( isset( $old_mods[ $key ] ) && false === get_theme_mod( $key, false ) ) {
				set_theme_mod( $key, $old_mods[ $key ] );
			}
		}
	}

	/**
	 * Enqueue relative-time script on frontend.
	 */
	public static function enqueue_scripts() {
		if ( ! get_theme_mod( 'post_time_ago', false ) ) {
			return;
		}

		$handle = 'newspack-relative-time';
		$path   = NEWSPACK_ABSPATH . 'dist/other-scripts/relative-time.js';
		$url    = plugins_url( 'dist/other-scripts/relative-time.js', NEWSPACK_PLUGIN_FILE );

		if ( ! file_exists( $path ) ) {
			return;
		}

		$asset = include NEWSPACK_ABSPATH . 'dist/other-scripts/relative-time.asset.php';

		wp_enqueue_script(
			$handle,
			$url,
			$asset['dependencies'] ?? [],
			$asset['version'] ?? false,
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		wp_localize_script(
			$handle,
			'newspackRelativeTime',
			[
				'cutoff' => self::get_time_ago_cutoff_days() * DAY_IN_SECONDS,
				'locale' => get_locale(),
			]
		);
	}

	/**
	 * Register the script module of the post summary field. The editor script
	 * imports it on demand, as a dependency WordPress adds for every registered
	 * field module.
	 */
	public static function register_field_script_module() {
		$path = NEWSPACK_ABSPATH . 'dist/script-modules/updated-date-field.js';
		if ( ! function_exists( 'wp_register_script_module' ) || ! file_exists( $path ) ) {
			return;
		}

		$asset = include NEWSPACK_ABSPATH . 'dist/script-modules/updated-date-field.asset.php';

		wp_register_script_module(
			self::FIELD_SCRIPT_MODULE,
			plugins_url( 'dist/script-modules/updated-date-field.js', NEWSPACK_PLUGIN_FILE ),
			[],
			$asset['version'] ?? false
		);
	}

	/**
	 * Get the definition of the "Updated date" field for the current settings.
	 *
	 * The field is named after the meta key it writes, which tells the script
	 * module whether the date is shown or hidden by default.
	 *
	 * @return array Field definition for the Entity Fields API.
	 */
	public static function get_updated_date_field() {
		$sitewide  = (bool) get_theme_mod( 'post_updated_date', false );
		$threshold = (int) get_theme_mod( 'post_updated_date_threshold', 24 );

		$shown  = [
			'value' => 'shown',
			'label' => __( 'Shown', 'newspack-plugin' ),
		];
		$hidden = [
			'value' => 'hidden',
			'label' => __( 'Hidden', 'newspack-plugin' ),
		];

		// Only the sitewide setting applies the minimum age; the per-post "show" flag skips it.
		if ( $sitewide && $threshold > 0 ) {
			$shown['description'] = sprintf(
				/* translators: %d: Minimum number of hours between publishing and the last edit. */
				_n(
					'Readers see the updated date if the post was edited at least %d hour after it was published.',
					'Readers see the updated date if the post was edited at least %d hours after it was published.',
					$threshold,
					'newspack-plugin'
				),
				$threshold
			);
		} else {
			$shown['description'] = __( 'Readers see the date the post was last updated.', 'newspack-plugin' );
		}

		// With the sitewide setting on, "Hidden" is final; the override filter only outranks it while the setting is off.
		if ( ! $sitewide && has_filter( 'newspack_updated_date_override' ) ) {
			$hidden['description'] = __( 'Another plugin can still show the updated date on this post.', 'newspack-plugin' );
		}

		return [
			'id'            => $sitewide ? 'newspack_hide_updated_date' : 'newspack_show_updated_date',
			'type'          => 'text',
			'label'         => __( 'Updated date', 'newspack-plugin' ),
			'Edit'          => 'radio',
			'elements'      => [ $shown, $hidden ],
			'enableSorting' => false,
			'enableHiding'  => false,
			'filterBy'      => false,
		];
	}

	/**
	 * Register the "Updated date" field on each supported post type.
	 */
	public static function register_updated_date_field() {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			return;
		}

		/** This filter is documented in includes/class-post-date.php */
		$post_types = apply_filters( 'newspack_updated_date_supported_post_types', [ 'post' ] );
		foreach ( $post_types as $post_type ) {
			wp_register_entity_fields( 'newspack-plugin', 'postType', $post_type, [ self::get_updated_date_field() ], self::FIELD_SCRIPT_MODULE );
		}
	}

	/**
	 * Place the "Updated date" field right after core's date field in the post
	 * summary.
	 *
	 * Done on the REST response because a view config filter can only append to
	 * the form's fields: it cannot read them or insert between them. The editor
	 * preloads go through the same filter.
	 *
	 * @param mixed            $response Response.
	 * @param \WP_REST_Server  $server   Server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function add_field_to_post_summary( $response, $server, $request ) {
		if ( ! function_exists( 'wp_register_entity_fields' ) || '/wp/v2/view-config' !== $request->get_route() || 'postType' !== $request['kind'] ) {
			return $response;
		}

		/** This filter is documented in includes/class-post-date.php */
		$post_types = apply_filters( 'newspack_updated_date_supported_post_types', [ 'post' ] );
		if ( ! in_array( $request['name'], $post_types, true ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( empty( $data['form']['fields'] ) ) {
			return $response;
		}

		$field_id = self::get_updated_date_field()['id'];
		$ids      = array_map(
			function ( $field ) {
				return is_array( $field ) ? ( $field['id'] ?? '' ) : $field;
			},
			$data['form']['fields']
		);
		if ( in_array( $field_id, $ids, true ) ) {
			return $response;
		}

		$date = array_search( 'date', $ids, true );
		array_splice( $data['form']['fields'], false === $date ? count( $ids ) : $date + 1, 0, [ $field_id ] );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Draw the "Updated" label on modified dates, and the updated date a
	 * published date block adds, in the editor, from the data attributes
	 * src/blocks/core-post-date adds, so the preview matches what
	 * filter_post_date_block() renders on the front end.
	 *
	 * Hooked to `enqueue_block_assets` so it also reaches the iframed editor.
	 */
	public static function enqueue_block_assets() {
		if ( ! is_admin() ) {
			return;
		}
		$handle = 'newspack-post-date-editor-label';
		wp_register_style( $handle, false, [], NEWSPACK_PLUGIN_VERSION );
		wp_enqueue_style( $handle );
		wp_add_inline_style(
			$handle,
			'.wp-block-post-date[data-newspack-updated-before]::before{content:attr(data-newspack-updated-before)}' .
			'.wp-block-post-date[data-newspack-updated-after]::after{content:attr(data-newspack-updated-after)}' .
			'.wp-block-post-date[data-newspack-updated-date] time::after{content:var(--newspack-updated-date)}' .
			'.wp-block-post-date[data-newspack-updated-date="next-line"] time::after{display:block}'
		);
	}
}
Post_Date::init();
