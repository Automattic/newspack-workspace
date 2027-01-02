<?php
/**
 * Functions which enhance the theme by hooking into WordPress
 *
 * @package Newspack
 */

if ( ! function_exists( 'newspack_featured_image_position' ) ) :
	/**
	 * Returns current post's featured image position.
	 *
	 * @return string
	 */
	function newspack_featured_image_position() {
		// If we're not on a single page, or if there's no thumbnail, return.
		if ( ( ! is_single() && ! is_page() ) || ! has_post_thumbnail() ) {
			return '';
		}

		$position = is_single() ? get_theme_mod( 'featured_image_default', 'large' ) : get_theme_mod( 'page_featured_image_default', 'small' );

		// Get per-post image position setting.
		$image_pos = get_post_meta( get_the_ID(), 'newspack_featured_image_position', true );
		if ( '' !== $image_pos ) {
			$position = $image_pos;
		}

		// Get thumbnail
		$thumbnail_info = wp_get_attachment_metadata( get_post_thumbnail_id() );
		if ( false === $thumbnail_info ) {
			return $position;
		}

		$image_wide_width = 1200;
		if ( (
			'large' === $position && $image_wide_width > $thumbnail_info['width'] )
			|| ! in_array( get_post_type(), newspack_get_featured_image_post_types(), true )
		) {
			$position = 'small';
		}

		return $position;
	}
endif;

if ( ! function_exists( 'newspack_is_default_template' ) ) :
	/**
	 * Returns whether or not the current post/page is using hte default template.
	 *
	 * @return bool
	 */
	function newspack_is_default_template() {
		$default_template = true;
		// Check against templates assigned in the Newspack theme, to rule out any other non-default _wp_page_template values.
		if ( is_page_template( array( 'no-header-footer.php', 'single-feature.php', 'single-wide.php' ) ) ) {
			$default_template = false;
		}
		return $default_template;
	}
endif;

/**
 * Adds check for pages that technically pass is_archive() checks but shouldn't get the classes.
 *
 * Inspects queried object + meta only — does not check is_feed()/is_admin().
 * Safe for body_class (doesn't run on feeds); reuse elsewhere with care.
 *
 * @return bool
 */
function newspack_should_skip_archive_layout() {
	if ( ! is_archive() && ! is_home() ) {
		return false;
	}

	// Multibranded brand front page replaces a brand taxonomy archive with a page.
	if (
		class_exists( '\Newspack_Multibranded_Site\Meta\Show_Page_On_Front' )
		&& class_exists( '\Newspack_Multibranded_Site\Taxonomy' )
	) {
		$queried_object = get_queried_object();
		if (
			$queried_object instanceof WP_Term
			&& \Newspack_Multibranded_Site\Taxonomy::SLUG === $queried_object->taxonomy
			&& ! empty( get_term_meta( $queried_object->term_id, \Newspack_Multibranded_Site\Meta\Show_Page_On_Front::get_key(), true ) )
		) {
			return true;
		}
	}

	// Collections post type archive uses its own custom rendering.
	if (
		class_exists( '\Newspack\Collections\Post_Type' )
		&& is_post_type_archive( \Newspack\Collections\Post_Type::get_post_type() )
	) {
		return true;
	}

	return false;
}

/**
 * Adds custom classes to the array of body classes.
 *
 * @param array $classes Classes for the body element.
 * @return array
 */
function newspack_body_classes( $classes ) {

	if ( is_singular() ) {
		// Adds `singular` to singular pages.
		$classes[] = 'singular';
	} else {
		// Adds `hfeed` to non singular pages.
		$classes[] = 'hfeed';
	}

	// Add class on front page.
	if ( is_front_page() && 'posts' !== get_option( 'show_on_front' ) ) {
		$classes[] = 'newspack-front-page';
	}

	// Adds a class when in the Customizer.
	if ( is_customize_preview() ) :
		$classes[] = 'newspack-customizer';
	endif;

	// Hide homepage title.
	$hide_title = get_theme_mod( 'hide_front_page_title', false );
	if ( true === $hide_title ) {
		$classes[] = 'hide-homepage-title';
	}

	// Make the homepage a splash page.
	$splash_page_home = get_theme_mod( 'splash_page_home', false );
	if ( true === $splash_page_home && is_front_page() ) {
		$classes[] = 'splash-page-home';
	}

	// Hide specific page title.
	$page_id         = get_queried_object_id();
	$page_hide_title = get_post_meta( $page_id, 'newspack_hide_page_title', true );
	if ( $page_hide_title && is_page() ) {
		$classes[] = 'hide-page-title';
	}

	$show_tagline = get_theme_mod( 'header_display_tagline', true );
	if ( ! ( $show_tagline ) ) {
		$classes[] = 'hide-site-tagline';
	} else {
		$classes[] = 'show-site-tagline';
	}

	// Adds classes to reflect the header layout
	$header_sub_simplified = get_theme_mod( 'header_sub_simplified', false );
	if ( true === $header_sub_simplified && ! is_front_page() ) {
		$classes[] = 'h-sub';
	} else {
		$classes[] = 'h-nsub';
	}

	$header_solid_background = get_theme_mod( 'header_solid_background', false );
	if ( true === $header_solid_background ) {
		$classes[] = 'h-sb'; // header - solid background.
	} else {
		$classes[] = 'h-db'; // header - default background.
	}

	$header_center_logo = get_theme_mod( 'header_center_logo', false );
	if ( true === $header_center_logo ) {
		$classes[] = 'h-cl'; // Header - center-align logo.
	} else {
		$classes[] = 'h-ll'; // Header - left-align logo.
	}

	$header_simplified = get_theme_mod( 'header_simplified', false );
	if ( true === $header_simplified ) {
		$classes[] = 'h-sh'; // Header short height.
	} else {
		$classes[] = 'h-dh'; // Header default height.
	}

	$header_sticky = get_theme_mod( 'header_sticky', false );
	if ( true === $header_sticky ) {
		$classes[] = 'h-stk'; // Header sticky.
	}

	$cta_show  = get_theme_mod( 'show_header_cta', false );
	$cta_url   = get_theme_mod( 'header_cta_url', '' );
	$cta_in_sh = get_theme_mod( 'cta_in_simplified_header', false );
	if ( true === $cta_show && '' !== $cta_url ) {
		$classes[] = 'h-cta'; // Mobile CTA is showing.
		if ( true === $cta_in_sh && true === $header_sub_simplified && ! is_front_page() ) {
			$classes[] = 'h-sub-cta'; // Mobile CTA is showing always in simplified subheader.
		}
	}

	// Adds classes if menus are assigned
	if ( has_nav_menu( 'tertiary-menu' ) ) {
		$classes[] = 'has-tertiary-menu';
	}

	if ( has_nav_menu( 'highlight-menu' ) ) {
		$classes[] = 'has-highlight-menu';
	}

	// Adds a class of has-sidebar when there is a sidebar present and populated.
	if ( is_active_sidebar( 'sidebar-1' )
		&& ( ( ! is_archive() && newspack_is_default_template() && ! ( is_front_page() && 'posts' !== get_option( 'show_on_front' ) ) )
		|| ( ( is_archive() || is_home() ) && 'default' === get_theme_mod( 'archive_layout', 'default' ) ) )
	) {
		$classes[] = 'has-sidebar';
	} else {
		$classes[] = 'no-sidebar';
	}

	// Core names template classes after the post type, but the one-column styles only target posts and pages.
	if ( is_singular( 'newspack_nl_cpt' ) ) {
		if ( is_page_template( 'single-feature.php' ) ) {
			$classes[] = 'post-template-single-feature';
		} elseif ( is_page_template( 'single-wide.php' ) ) {
			$classes[] = 'post-template-single-wide';
		}
	}

	// Adds a class of has-afw when there is an above footer widget.
	if ( is_active_sidebar( 'footer-3' ) ) {
		$classes[] = 'af-widget';
	}

	// Add classes for each category assigned to a single post.
	if ( is_single() ) {
		// Legacy `cat-<slug>` classes that would match a class the theme styles, such
		// as the category list's `cat-links`, which a category slugged "links" would put
		// on `body` and so restyle the whole post. These categories get only the
		// `newspack-cat-<slug>` class. No test covers this list: keep it when refactoring,
		// and add to it when adding a theme class of the form `cat-<word>`.
		$reserved_category_classes = array( 'cat-links' );

		foreach ( ( get_the_category( $page_id ) ) as $category ) {
			$category_class = sanitize_html_class( $category->category_nicename, $category->term_id );
			if ( is_numeric( $category_class ) || ! trim( $category_class, '-' ) ) {
				$category_class = $category->term_id;
			}
			$classes[] = 'newspack-cat-' . $category_class;

			$legacy_class = 'cat-' . $category->category_nicename;
			if ( ! in_array( $legacy_class, $reserved_category_classes, true ) ) {
				$classes[] = $legacy_class;
			}
		}
	}

	// Add a special class for the single post's primary category.
	if ( is_single() && class_exists( 'Newspack\Primary_Category' ) ) {
		$primary = \Newspack\Primary_Category::get( $page_id );
		if ( $primary ) {
			$classes[] = 'primary-cat-' . $primary->slug;
		}
	}

	// Adds class if singular post or page has a featured image.
	if ( is_singular() && has_post_thumbnail() && 'hidden' !== newspack_featured_image_position() ) {
		$classes[] = 'has-featured-image';
	}

	// Adds special classes, depending on the featured image position.
	if ( 'behind' === newspack_featured_image_position() ) {
		$classes[] = 'single-featured-image-behind';
	} elseif ( 'beside' === newspack_featured_image_position() ) {
		$classes[] = 'single-featured-image-beside';
	} elseif ( 'above' === newspack_featured_image_position() ) {
		$classes[] = 'single-featured-image-above';
	} elseif ( is_single() ) {
		$classes[] = 'single-featured-image-default';
	}

	// Adds a class if singular post has a large featured image
	if ( in_array( newspack_featured_image_position(), array( 'large', 'behind', 'beside' ), true ) ) {
		$classes[] = 'has-large-featured-image';
	}

	// Add a class if the post has a summary.
	if ( '' !== newspack_has_post_summary() ) {
		$classes[] = 'has-summary';
	}

	$skip_archive_layout = newspack_should_skip_archive_layout();

	if ( is_home() && ! $skip_archive_layout ) {
		$classes[] = 'archive';
	}

	// Adds a class for the archive page layout.
	$archive_layout = get_theme_mod( 'archive_layout', 'default' );
	if ( ( is_archive() || is_home() ) && ! $skip_archive_layout && 'default' !== $archive_layout ) {
		$classes[] = 'archive-' . esc_attr( $archive_layout );
	}

	// Adds a class for the archive page layout.
	$archive_list_or_grid = get_theme_mod( 'archive_list_or_grid', 'list' );

	// Keep the Corrections archive as a list, since the grid squeezes its short text entries.
	$is_corrections_archive = class_exists( 'Newspack\Corrections' ) && is_post_type_archive( \Newspack\Corrections::POST_TYPE );
	if ( ( is_archive() || is_home() ) && ! $skip_archive_layout && ! $is_corrections_archive && 'list' !== $archive_list_or_grid ) {
		$classes[] = 'archive-grid';
	}

	// Add a class when using the 'featured latest' archive layout.
	$feature_latest_post = get_theme_mod( 'archive_feature_latest_post', true );
	if ( ( is_archive() || is_home() ) && ! $skip_archive_layout && true === $feature_latest_post && ! is_post_type_archive( 'tribe_events' ) ) {
		$classes[] = 'feature-latest';
	}

	// Add a class when there's an ad background color, and another when there's an ad above the footer to remove the space.
	$ads_background_color = get_theme_mod( 'ads_color', 'default' );
	$above_footer_ad      = method_exists( 'Newspack_Ads\Placements', 'can_display_ad_unit' ) && \Newspack_Ads\Placements::can_display_ad_unit( 'global_above_footer' );
	if ( 'custom' === $ads_background_color ) {
		$classes[] = 'custom-ad-bg';

		if ( true === $above_footer_ad ) {
			$classes[] = 'ad-above-footer';
		}
	}

	// Add a class for the footer logo size.
	$footer_logo_size = get_theme_mod( 'footer_logo_size', 'medium' );
	if ( 'medium' !== $footer_logo_size ) {
		$classes[] = 'footer-logo-' . esc_attr( $footer_logo_size );
	}

	// Add a class for the footer widget layout.
	$footer_widget_layout = get_theme_mod( 'footer_widget_layout', 'columns' );
	if ( 'stacked' === $footer_widget_layout ) {
		$classes[] = 'fw-stacked';
	}

	// If custom fonts are used, add a class indicating that fonts will be loaded. The class will be removed by JS.
	if ( ! empty( newspack_get_used_custom_fonts() ) ) {
		$classes[] = 'newspack--font-loading';
	}

	return $classes;
}
add_filter( 'body_class', 'newspack_body_classes' );

/**
 * Adds the 'entry' class to posts, and drops 'hentry' from the post being viewed on single views.
 *
 * @param string[] $classes An array of post class names.
 * @param string[] $css_class An array of additional class names added to the post.
 * @param int      $post_id The post ID.
 */
function newspack_post_classes( $classes, $css_class = [], $post_id = 0 ) {
	$classes[] = 'entry';

	// On single views the title, byline and date aren't all inside the post_class()
	// element, so 'hentry' there would be wrong or incomplete. Other loops keep it.
	if ( is_singular() && (int) $post_id === get_queried_object_id() ) {
		$classes = array_values( array_diff( $classes, [ 'hentry' ] ) );
	}

	return $classes;
}
add_filter( 'post_class', 'newspack_post_classes', 10, 3 );

/**
 * Gets the category and tag classes from the post.
 */
function newspack_get_category_tag_classes( $post_id ) {
	$post_classes    = get_post_class( '', $post_id );
	$cat_tag_classes = array();
	foreach ( $post_classes as $post_class ) {
		if ( 0 === strpos( $post_class, 'category-' ) || 0 === strpos( $post_class, 'tag-' ) ) {
			$cat_tag_classes[] = $post_class;
		}
	}
	return implode( ' ', $cat_tag_classes );
}

/**
 * Add a pingback url auto-discovery header for single posts, pages, or attachments.
 */
function newspack_pingback_header() {
	if ( is_singular() && pings_open() ) {
		echo '<link rel="pingback" href="', esc_url( get_bloginfo( 'pingback_url' ) ), '">';
	}
}
add_action( 'wp_head', 'newspack_pingback_header' );

/**
 * Changes comment form default fields.
 */
function newspack_comment_form_defaults( $defaults ) {
	$comment_field = $defaults['comment_field'];

	// Adjust height of comment form.
	$defaults['comment_field'] = preg_replace( '/rows="\d+"/', 'rows="5"', $comment_field );

	return $defaults;
}
add_filter( 'comment_form_defaults', 'newspack_comment_form_defaults' );

/**
 * Filters the default archive titles.
 */
function newspack_get_the_archive_title() {
	if ( is_category() ) {
		$title = esc_html__( 'Category: ', 'newspack-theme' ) . '<span class="page-description">' . single_term_title( '', false ) . '</span>';
	} elseif ( is_tag() ) {
		$title = esc_html__( 'Tag: ', 'newspack-theme' ) . '<span class="page-description">' . single_term_title( '', false ) . '</span>';
	} elseif ( is_author() ) {
		$title = esc_html__( 'Author Archives: ', 'newspack-theme' ) . '<span class="page-description">' . get_the_author_meta( 'display_name' ) . '</span>';
	} elseif ( is_year() ) {
		$title = esc_html__( 'Yearly Archives: ', 'newspack-theme' ) . '<span class="page-description">' . get_the_date( _x( 'Y', 'yearly archives date format', 'newspack-theme' ) ) . '</span>';
	} elseif ( is_month() ) {
		$title = esc_html__( 'Monthly Archives: ', 'newspack-theme' ) . '<span class="page-description">' . get_the_date( _x( 'F Y', 'monthly archives date format', 'newspack-theme' ) ) . '</span>';
	} elseif ( is_day() ) {
		$title = esc_html__( 'Daily Archives: ', 'newspack-theme' ) . '<span class="page-description">' . get_the_date() . '</span>';
	} elseif ( is_post_type_archive() ) {
		$title = esc_html__( 'Post Type Archives: ', 'newspack-theme' ) . '<span class="page-description">' . post_type_archive_title( '', false ) . '</span>';
	} elseif ( is_tax() ) {
		$tax  = get_taxonomy( get_queried_object()->taxonomy );
		$term = get_queried_object();

		/* translators: %s: Taxonomy singular name */
		$title = sprintf( esc_html__( '%s Archives:', 'newspack-theme' ), $tax->labels->singular_name ) . '<span class="page-description">' . $term->name . '</span>';
	} else {
		$title = esc_html__( 'Archives:', 'newspack-theme' );
	}
	return $title;
}
add_filter( 'get_the_archive_title', 'newspack_get_the_archive_title' );

/**
 * Determines if post thumbnail can be displayed.
 */
function newspack_can_show_post_thumbnail() {
	return apply_filters( 'newspack_can_show_post_thumbnail', ! post_password_required() && ! is_attachment() && has_post_thumbnail() );
}

/**
 * Add custom sizes attribute to responsive image functionality for post thumbnails.
 *
 * @origin Newspack Theme 1.0
 *
 * @param array $attr  Attributes for the image markup.
 * @return array Value for use in post thumbnail 'sizes' attribute.
 */
function newspack_post_thumbnail_sizes_attr( $attr ) {

	if ( is_admin() ) {
		return $attr;
	}

	if ( ! is_singular() ) {
		$attr['sizes'] = '(max-width: 34.9rem) calc(100vw - 2rem), (max-width: 53rem) calc(8 * (100vw / 12)), (min-width: 53rem) calc(6 * (100vw / 12)), 100vw';
	}

	return $attr;
}
add_filter( 'wp_get_attachment_image_attributes', 'newspack_post_thumbnail_sizes_attr', 10, 1 );

/**
 * Returns the size for avatars used in the theme.
 */
function newspack_get_avatar_size() {
	return 60;
}


/**
 * Returns true if comment is by author of the post.
 *
 * @see get_comment_class()
 */
function newspack_is_comment_by_post_author( $comment = null ) {
	if ( is_object( $comment ) && $comment->user_id > 0 ) {
		$user = get_userdata( $comment->user_id );
		$post = get_post( $comment->comment_post_ID );
		if ( ! empty( $user ) && ! empty( $post ) ) {
			return $comment->user_id === $post->post_author;
		}
	}
	return false;
}

/**
 * Returns information about the current post's discussion, with cache support.
 */
function newspack_get_discussion_data() {
	static $discussion, $post_id;

	$current_post_id = get_the_ID();
	if ( $current_post_id === $post_id ) {
		return $discussion; /* If we have discussion information for post ID, return cached object */
	} else {
		$post_id = $current_post_id;
	}

	$comments = get_comments(
		array(
			'post_id' => $current_post_id,
			'orderby' => 'comment_date_gmt',
			'order'   => get_option( 'comment_order', 'asc' ), /* Respect comment order from Settings » Discussion. */
			'status'  => 'approve',
			'number'  => 20, /* Only retrieve the last 20 comments, as the end goal is just 6 unique authors */
		)
	);

	$authors = array();
	foreach ( $comments as $comment ) {
		$authors[] = ( (int) $comment->user_id > 0 ) ? (int) $comment->user_id : $comment->comment_author_email;
	}

	$authors    = array_unique( $authors );
	$discussion = (object) array(
		'authors'   => array_slice( $authors, 0, 6 ),           /* Six unique authors commenting on the post. */
		'responses' => get_comments_number( $current_post_id ), /* Number of responses. */
	);

	return $discussion;
}

/**
 * Add a dropdown icon to top-level menu items.
 *
 * @param string $output Nav menu item start element.
 * @param object $item   Nav menu item.
 * @param int    $depth  Depth.
 * @param object $args   Nav menu args.
 * @return string Nav menu item start element.
 */
function newspack_add_dropdown_icons( $output, $item, $depth, $args ) {

	// Only add class to 'top level' items on the 'primary' menu.
	if ( ! isset( $args->theme_location ) || ( 'primary-menu' !== $args->theme_location && 'secondary-menu' !== $args->theme_location ) ) {
		return $output;
	}

	if ( in_array( 'menu-item-has-children', $item->classes, true ) ) {

		// Add SVG icon to parent items.
		$icon       = newspack_get_icon_svg( 'keyboard_arrow_down', 24 );
		$menu_state = 'setState' . $item->ID;

		$output .= sprintf(
			'<button aria-expanded="false" class="submenu-expand" [class]="' . $menu_state . ' ? \'submenu-expand open-dropdown\' : \'submenu-expand\'" [aria-expanded]="' . $menu_state . ' ? \'true\' : \'false\'" on="tap:AMP.setState( { ' . $menu_state . ': !' . $menu_state . ' } )" aria-haspopup="true" data-toggle-parent-id="toggle-' . $item->ID . '">
					%1$s
					<span class="screen-reader-text" [text]="' . $menu_state . ' ? \'%3$s\' : \'%2$s\'">%2$s</span>
				</button>',
			$icon,
			esc_html__( 'Open dropdown menu', 'newspack-theme' ),
			esc_html__( 'Close dropdown menu', 'newspack-theme' )
		);
	}

	// tap:AMP.setState( { searchVisible: !searchVisible

	return $output;
}
add_filter( 'walker_nav_menu_start_el', 'newspack_add_dropdown_icons', 10, 4 );

/**
 * The default color used for the primary color throughout this theme
 *
 * @return string the default hexidecimal color.
 */
function newspack_get_primary_color() {
	return '#003da5';
}

/**
 * The default color used for the secondary color throughout this theme
 *
 * @return string the default hexidecimal color.
 */
function newspack_get_secondary_color() {
	return '#555555';
}

/**
 * The default color used for the mobile cta in the header.
 *
 * @return string the default hexidecimal color.
 */
function newspack_get_mobile_cta_color() {
	return '#dd3333';
}

/**
 * Adjust a hexidecimal colour value to lighten or darken it.
 *
 * @param  string $hex Hexidecimal value of the color to adjust.
 * @param  string $steps Number of 'steps' to adjust the hexidecimal value's brightness.
 * @return string Updated hexidecimal value.
 */
function newspack_adjust_brightness( $hex, $steps ) {

	$steps = max( -255, min( 255, $steps ) );

	$hex = str_replace( '#', '', $hex );
	if ( 3 === strlen( $hex ) ) {
		$hex = str_repeat( substr( $hex, 0, 1 ), 2 ) . str_repeat( substr( $hex, 1, 1 ), 2 ) . str_repeat( substr( $hex, 2, 1 ), 2 );
	}

	// Split into three parts: R, G and B
	$color_parts = str_split( $hex, 2 );
	$new_shade   = '#';

	foreach ( $color_parts as $color ) {
		$color      = hexdec( $color ); // Convert to decimal
		$color      = max( 0, min( 255, $color + $steps ) ); // Adjust color
		$new_shade .= str_pad( dechex( $color ), 2, '0', STR_PAD_LEFT ); // Make two char hex code
	}

	return $new_shade;
}

/**
 * Parse a hex color into its 0-255 channels.
 *
 * Accepts #RGB, #RRGGBB and #RRGGBBAA (the alpha pair is stripped), with or
 * without the leading #, case-insensitively. Unparseable input returns null.
 *
 * @param string $hex Hexadecimal color.
 * @return int[]|null [ $r, $g, $b ] as 0..255 integers, or null when unparseable.
 */
function newspack_parse_hex_channels( $hex ): ?array {
	$hex = ltrim( trim( (string) $hex ), '#' );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	} elseif ( 8 === strlen( $hex ) ) {
		$hex = substr( $hex, 0, 6 );
	}
	if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
		return null;
	}

	return [
		hexdec( substr( $hex, 0, 2 ) ),
		hexdec( substr( $hex, 2, 2 ) ),
		hexdec( substr( $hex, 4, 2 ) ),
	];
}

/**
 * Compute the soft-clamped APCA screen luminance (Y) of a hex color.
 *
 * Unparseable input is treated as white (luminance 1.0) so callers fall back
 * to black text.
 *
 * @param string $hex Hexadecimal color.
 * @return float Soft-clamped luminance in the 0..1 range.
 */
function newspack_get_apca_luminance( $hex ): float {
	$channels = newspack_parse_hex_channels( $hex );
	if ( null === $channels ) {
		return 1.0;
	}

	list( $r, $g, $b ) = array_map(
		function ( $channel ) {
			return $channel / 255;
		},
		$channels
	);

	$y = 0.2126729 * pow( $r, 2.4 ) + 0.7151522 * pow( $g, 2.4 ) + 0.0721750 * pow( $b, 2.4 );

	if ( $y <= 0.022 ) {
		$y += pow( 0.022 - $y, 1.414 );
	}

	return $y;
}

/**
 * Compute the APCA lightness contrast (Lc) of text on a background.
 *
 * Positive values are dark text on a lighter background; negative values are
 * light text on a darker background. Both luminances must already be
 * soft-clamped.
 *
 * @param float $background_y Soft-clamped background luminance.
 * @param float $text_y       Soft-clamped text luminance.
 * @return float The Lc value.
 */
function newspack_get_apca_contrast( float $background_y, float $text_y ): float {
	if ( abs( $background_y - $text_y ) < 0.0005 ) {
		return 0.0;
	}

	if ( $background_y > $text_y ) {
		$sapc = ( pow( $background_y, 0.56 ) - pow( $text_y, 0.57 ) ) * 1.14;
		return $sapc < 0.1 ? 0.0 : ( $sapc - 0.027 ) * 100;
	}

	$sapc = ( pow( $background_y, 0.65 ) - pow( $text_y, 0.62 ) ) * 1.14;
	return $sapc > -0.1 ? 0.0 : ( $sapc + 0.027 ) * 100;
}

/**
 * Pick either black or white text, whichever reads better on the given background.
 *
 * Scores pure black and pure white as text against the background and returns
 * whichever reads better by APCA: the greater lightness contrast (Lc), ties to
 * black. The constants are the SA98G set from apca-w3 0.1.9.
 *
 * Keep in sync with: Newspack_Blocks::get_color_for_contrast() and getColorForContrast() in donate/utils.ts
 * (newspack-plugin), \Newspack\newspack_get_color_contrast() (newspack-plugin), getContrastColor() in
 * contrast-color.js (packages/components), Newspack_Popups_Model::contrast_text_color() (newspack-popups)
 * and Newspack_Listings\Curated_List_Block\contrast_text_color() (newspack-listings). The block theme's
 * Newspack_Block_Theme\Contrast::get_text_color() makes the same pick (it leaves the property unset for unparseable input).
 *
 * @param string $hex Hexadecimal background color (#RGB, #RRGGBB or #RRGGBBAA, with or without #).
 * @return string Either 'black' or 'white' (literal CSS color keywords).
 */
function newspack_get_color_contrast( $hex ): string {
	$background_y = newspack_get_apca_luminance( $hex );
	$black_lc     = newspack_get_apca_contrast( $background_y, newspack_get_apca_luminance( '#000000' ) );
	$white_lc     = newspack_get_apca_contrast( $background_y, newspack_get_apca_luminance( '#ffffff' ) );

	return abs( $white_lc ) > abs( $black_lc ) ? 'white' : 'black';
}

/**
 * Checks if color has sufficient contrast against white; if no, replaces it.
 *
 * Scores the color as text on white by APCA and replaces it with dimgray below Lc 60, the minimum for non-body content text (APCA body text is Lc 75). That keeps brand link colors, such as #dd3333 and #3366cc, and replaces light ones, such as #ff9800 and #ffcc00.
 *
 * @param string $color Hexadecimal color.
 *
 * @return string The color, or 'dimgray' when it is too light to read on white.
 */
function newspack_color_with_contrast( $color ) {
	if ( null === newspack_parse_hex_channels( $color ) ) {
		return $color;
	}
	$lc = newspack_get_apca_contrast( newspack_get_apca_luminance( '#ffffff' ), newspack_get_apca_luminance( $color ) );
	return abs( $lc ) < 60 ? 'dimgray' : $color;
}

/**
 * Turns hex color value into RGB.
 */
function newspack_hex_to_rgb( $hex ) {
	list( $r, $g, $b ) = sscanf( $hex, '#%02x%02x%02x' );
	return 'rgb( ' . $r . ', ' . $g . ', ' . $b . ')';
}

/**
 * Decides which logo to use, based on Customizer settings and current post.
 */
function newspack_the_custom_logo() {
	// By default, don't use the alternative logo.
	$use_alternative_logo = false;
	// Check if the site is set to use the simplified header:
	$simplified_header_subpages = get_theme_mod( 'header_sub_simplified', false );
	// Check if an alternative logo has been set:
	$has_alternative_logo = ( '' !== get_theme_mod( 'newspack_alternative_logo', '' ) && 0 !== get_theme_mod( 'newspack_alternative_logo', '' ) );

	// Check if we're currently on a page where the alternative logo should be used in the short header, if set:
	if ( $simplified_header_subpages && $has_alternative_logo && in_array( newspack_featured_image_position(), array( 'behind', 'beside' ), true ) ) :
		$use_alternative_logo = true;
	endif;

	if ( $use_alternative_logo ) : ?>
		<a class="custom-logo-link alternative-logo" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home">
			<?php
			echo wp_get_attachment_image(
				get_theme_mod( 'newspack_alternative_logo', '' ),
				'newspack-alternative-logo',
				'',
				array( 'class' => 'custom-logo' )
			);
			?>
		</a>
		<?php
	endif;

	// Otherwise, return the regular logo:
	if ( has_custom_logo() ) {
		the_custom_logo();
	}
}

/**
 * Customize the site title.
 * This is the one that is displayed in the header, next to the logo, when "Display Site Title" is enabled in Appearance > Customize > Site Identity.
 * If not enabled, this site title is still rendered, but hidden via CSS.
 *
 * @return string The site title.
 */
function newspack_site_title() {
	/**
	 * Filters the site name.
	 *
	 * @param string $blog_name The site name.
	 */
	$blog_name = apply_filters( 'newspack_site_title_name', get_bloginfo( 'name' ) );

	if ( empty( $blog_name ) ) {
		return;
	}

	/**
	 * Filters the site URL.
	 *
	 * @param string $site_url The site URL.
	 */
	$site_url = apply_filters( 'newspack_site_title_url', home_url( '/' ) );

	if ( is_front_page() && is_home() ) {
		$tag = 'h1';
	} else {
		$tag = 'p';
	}

	$site_title = sprintf(
		'<%1$s class="site-title"><a href="%2$s" rel="home">%3$s</a></%1$s>',
		esc_html( $tag ),
		esc_url( $site_url ),
		esc_html( $blog_name )
	);

	/**
	 * Filters the site title.
	 *
	 * @param string $site_title The site title.
	 */
	return apply_filters( 'newspack_site_title', $site_title );
}

/**
 * Display the custom site title.
 */
function newspack_the_site_title() {
	echo wp_kses_post( newspack_site_title() );
}

/**
 * If available, returns a link to the accessibility statement page.
 */
function newspack_accessibility_page_link() {
	// Check if the Newspack Accessibility Statement Page class exists.
	if ( class_exists( '\Newspack\Accessibility_Statement_Page' ) ) {
		$page_data = \Newspack\Accessibility_Statement_Page::get_page();
		// If an Accessibility Statement page exists and is published, display a link to it.
		if ( $page_data && ( $page_data['pageUrl'] ?? '' ) && 'publish' === ( $page_data['status'] ?? '' ) ) {
			echo '<a class="accessibility-statement-link" href="' . esc_url( $page_data['pageUrl'] ) . '">' . esc_html( $page_data['title'] ?? '' ) . '</a>';
		}
	}
}

/**
 * Create a predictable unique ID for the search forms.
 *
 * @param string $prefix Text to prepend the ID with.
 */
function newspack_search_id( $prefix = '' ) {
	static $id_counter = 0;
	return $prefix . (string) ++$id_counter;
}

/**
 * Check whether there's a Post Summary, and return it.
 */
function newspack_has_post_summary() {
	if ( ! is_singular( 'post' ) ) {
		return;
	}

	$post    = get_post();
	$summary = get_post_meta( $post->ID, 'newspack_article_summary', true );

	return trim( $summary );
}

/**
 * Give the post summary some markup, and run it through wpautop().
 *
 * @param string $summary The post summary.
 */
function newspack_post_summary_markup( $summary ) {
	$post          = get_post();
	$summary_title = get_post_meta( $post->ID, 'newspack_article_summary_title', true );
	ob_start();
	?>
	<div class="article-summary">
		<?php if ( '' !== $summary_title ) { ?>
			<h2 class="article-summary-title"><?php echo esc_html( $summary_title ); ?></h2>
		<?php } ?>
		<?php echo wp_kses_post( wpautop( $summary ) ); ?>
	</div>
	<?php
	return ob_get_clean();
}

/**
 * Inject the post summary at the top of a post.
 *
 * @param string $content The post content.
 */
function newspack_inject_post_summary( $content ) {
	if ( ! is_singular( 'post' ) ) {
		return $content;
	}
	$summary = newspack_has_post_summary();
	if ( ! $summary ) {
		return $content;
	}

	return newspack_post_summary_markup( $summary ) . $content;
}
add_filter( 'the_content', 'newspack_inject_post_summary', 11 );

/**
 * Change the number of corrections per page for the Corrections archive.
 *
 * @param WP_Query $query The WP_Query instance.
 */
function newspack_corrections_per_page( $query ) { // phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.VoidReturn -- This is an action callback, not a filter.
	if (
		! class_exists( 'Newspack\Corrections' )
		|| is_admin()
		|| ! $query->is_main_query()
		|| ! is_post_type_archive( \Newspack\Corrections::POST_TYPE )
	) {
		return;
	}

	/**
	 * Sets the number of corrections to display per page on the corrections
	 * archive page. Must be an integer value.
	 *
	 * @constant NEWSPACK_CORRECTIONS_ARCHIVE_PER_PAGE
	 * @type     int
	 * @default  20 items per page
	 * @status   draft
	 *
	 * @example define( 'NEWSPACK_CORRECTIONS_ARCHIVE_PER_PAGE', 50 );
	 */
	$per_page = defined( 'NEWSPACK_CORRECTIONS_ARCHIVE_PER_PAGE' ) && is_int( NEWSPACK_CORRECTIONS_ARCHIVE_PER_PAGE ) ? NEWSPACK_CORRECTIONS_ARCHIVE_PER_PAGE : 20;

	$query->set( 'posts_per_page', $per_page );

	return $query;
}
add_filter( 'pre_get_posts', 'newspack_corrections_per_page' );

/**
 * Get a post's custom featured image caption.
 *
 * Returns the caption only when the per-post override is enabled. The
 * "Include image credit" toggle is not applied here: single posts apply it
 * themselves, and archives follow the Customizer's credit setting.
 *
 * @param int $post_id Post ID.
 * @return string The custom caption, or an empty string when there is none.
 */
function newspack_get_featured_image_custom_caption( $post_id ) {
	if ( ! $post_id || ! get_post_meta( $post_id, 'newspack_post_featured_image_caption_enabled', true ) ) {
		return '';
	}

	// Trim so a whitespace-only caption counts as blank and falls through to the defaults, matching the editor's check.
	return trim( (string) get_post_meta( $post_id, 'newspack_post_featured_image_caption', true ) );
}
