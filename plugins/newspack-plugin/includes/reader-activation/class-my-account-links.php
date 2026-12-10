<?php
/**
 * My Account links: the links from a site menu, chosen in the Audience settings,
 * that My Account and the My Account drawer show above Sign out.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My Account links.
 */
final class My_Account_Links {
	/**
	 * Reader Activation setting that holds the chosen menu, as "nav_menu:<term ID>"
	 * or "wp_navigation:<post ID>", or an empty string for none.
	 */
	const SETTING = 'my_account_links_menu';

	/**
	 * Object cache key and group for the chosen block theme navigation's links.
	 */
	const CACHE_KEY   = 'my_account_links';
	const CACHE_GROUP = 'newspack';

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'sanitize_option_' . self::get_option_name(), [ __CLASS__, 'sanitize' ] );
		\add_filter( 'newspack_my_account_navigation_footer_items', [ __CLASS__, 'add_footer_items' ] );
		\add_action( 'save_post_wp_navigation', [ __CLASS__, 'flush_cache' ] );
		\add_action( 'deleted_post', [ __CLASS__, 'flush_cache_for_deleted_post' ], 10, 2 );
		\add_action( 'transition_post_status', [ __CLASS__, 'flush_cache_for_status_change' ], 10, 2 );
		\add_action( 'post_updated', [ __CLASS__, 'flush_cache_for_published_post' ], 10, 3 );
	}

	/**
	 * The option the setting is stored in.
	 */
	public static function get_option_name(): string {
		return Reader_Activation::OPTIONS_PREFIX . self::SETTING;
	}

	/**
	 * Keep only a reference to a menu that exists: a classic menu, or a published
	 * block theme navigation.
	 *
	 * @param mixed $value Submitted value.
	 *
	 * @return string The reference, or an empty string for none.
	 */
	public static function sanitize( mixed $value ): string {
		$ref = self::parse_ref( $value );
		if ( ! $ref ) {
			return '';
		}
		if ( 'nav_menu' === $ref['type'] ) {
			return \wp_get_nav_menu_object( $ref['id'] ) ? 'nav_menu:' . $ref['id'] : '';
		}
		return self::get_navigation_post( $ref['id'] ) ? 'wp_navigation:' . $ref['id'] : '';
	}

	/**
	 * Menus a publisher can choose from: block theme navigations on a block theme,
	 * classic menus otherwise. The current choice stays listed after a theme switch.
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	public static function get_choices(): array {
		$choices = [];
		if ( \wp_is_block_theme() ) {
			$posts = \get_posts(
				[
					'post_type'      => 'wp_navigation',
					'post_status'    => 'publish',
					'posts_per_page' => 100,
					'orderby'        => 'title',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				]
			);
			foreach ( $posts as $post ) {
				$choices[] = self::navigation_choice( $post );
			}
		} else {
			foreach ( \wp_get_nav_menus() as $menu ) {
				$choices[] = self::nav_menu_choice( $menu );
			}
		}

		$current = self::get_current_ref();
		if ( $current && ! in_array( $current, array_column( $choices, 'value' ), true ) ) {
			$ref = self::parse_ref( $current );
			if ( 'nav_menu' === $ref['type'] ) {
				$choices[] = self::nav_menu_choice( \wp_get_nav_menu_object( $ref['id'] ) );
			} else {
				$choices[] = self::navigation_choice( self::get_navigation_post( $ref['id'] ) );
			}
		}
		return $choices;
	}

	/**
	 * The chosen menu, if it still exists.
	 *
	 * @return string The reference, or an empty string for none.
	 */
	public static function get_current_ref(): string {
		return self::sanitize( Reader_Activation::get_setting( self::SETTING ) );
	}

	/**
	 * Links from the chosen menu, flattened and in menu order. A classic menu is
	 * read on every request, because plugins filter its items per reader (by role or
	 * language, for example); a block theme navigation is the same for everyone, so
	 * it is cached for the site.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	public static function get_items(): array {
		$setting = Reader_Activation::get_setting( self::SETTING );
		$parsed  = self::parse_ref( $setting );
		if ( ! $parsed ) {
			return [];
		}
		if ( 'nav_menu' === $parsed['type'] ) {
			return self::get_nav_menu_items( $parsed['id'] );
		}

		$cached = \wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );
		if ( is_array( $cached ) && ( $cached['ref'] ?? null ) === $setting && is_array( $cached['items'] ?? null ) ) {
			return $cached['items'];
		}

		$items = self::get_navigation_items( $parsed['id'] );

		// A Customizer preview or an admin screen can see unsaved or unpublished content, which readers must never get.
		if ( ! \is_customize_preview() && ! \is_admin() ) {
			\wp_cache_set(
				self::CACHE_KEY,
				[
					'ref'   => $setting,
					'items' => $items,
				],
				self::CACHE_GROUP,
				5 * MINUTE_IN_SECONDS
			);
		}
		return $items;
	}

	/**
	 * Links to show above Sign out: the footer links filter, which carries the
	 * chosen menu's links, keeping only items with both a URL and a label.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	public static function get_footer_items(): array {
		/**
		 * Filters the links My Account and the My Account drawer show above Sign out.
		 *
		 * @param array $items Links, each with `url` and `label`.
		 */
		$items = \apply_filters( 'newspack_my_account_navigation_footer_items', [] );
		return array_values(
			array_filter(
				is_array( $items ) ? $items : [],
				function ( $item ) {
					return is_array( $item ) && ! empty( $item['url'] ) && ! empty( $item['label'] );
				}
			)
		);
	}

	/**
	 * Add the chosen menu's links to My Account's footer links.
	 *
	 * @param mixed $items Footer links.
	 *
	 * @return array
	 */
	public static function add_footer_items( mixed $items ): array {
		return array_merge( is_array( $items ) ? $items : [], self::get_items() );
	}

	/**
	 * Forget the cached links.
	 */
	public static function flush_cache(): void {
		\wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}

	/**
	 * Forget the cached links when a block theme navigation or a post is deleted.
	 *
	 * @param int           $post_id Deleted post ID.
	 * @param \WP_Post|null $post    Deleted post.
	 */
	public static function flush_cache_for_deleted_post( int $post_id, ?\WP_Post $post = null ): void {
		if ( $post && ( 'wp_navigation' === $post->post_type || 'publish' === $post->post_status ) ) {
			self::flush_cache();
		}
	}

	/**
	 * Forget the cached links when a post is published or unpublished, since a
	 * menu leaves out links to unpublished posts.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 */
	public static function flush_cache_for_status_change( string $new_status, string $old_status ): void {
		if ( $new_status !== $old_status && in_array( 'publish', [ $new_status, $old_status ], true ) ) {
			self::flush_cache();
		}
	}

	/**
	 * Forget the cached links when a published post's title or slug changes, since
	 * a menu link to it can carry either.
	 *
	 * @param int      $post_id     Post ID.
	 * @param \WP_Post $post_after  Post after the update.
	 * @param \WP_Post $post_before Post before the update.
	 */
	public static function flush_cache_for_published_post( int $post_id, \WP_Post $post_after, \WP_Post $post_before ): void {
		if ( 'publish' === $post_after->post_status && ( $post_after->post_name !== $post_before->post_name || $post_after->post_title !== $post_before->post_title ) ) {
			self::flush_cache();
		}
	}

	/**
	 * Split a stored reference into its menu type and ID.
	 *
	 * @param mixed $value Stored reference.
	 *
	 * @return array{type:string,id:int}|null
	 */
	private static function parse_ref( mixed $value ): ?array {
		if ( ! is_string( $value ) || ! preg_match( '/^(nav_menu|wp_navigation):([1-9]\d*)$/', $value, $matches ) ) {
			return null;
		}
		return [
			'type' => $matches[1],
			'id'   => (int) $matches[2],
		];
	}

	/**
	 * A published block theme navigation.
	 *
	 * @param int $id Post ID.
	 *
	 * @return \WP_Post|null
	 */
	private static function get_navigation_post( int $id ): ?\WP_Post {
		$post = \get_post( $id );
		return $post && 'wp_navigation' === $post->post_type && 'publish' === $post->post_status ? $post : null;
	}

	/**
	 * A classic menu as a choice.
	 *
	 * @param \WP_Term $menu Menu.
	 *
	 * @return array{value:string,label:string}
	 */
	private static function nav_menu_choice( \WP_Term $menu ): array {
		return [
			'value' => 'nav_menu:' . $menu->term_id,
			'label' => self::plain_text( $menu->name ),
		];
	}

	/**
	 * A block theme navigation as a choice.
	 *
	 * @param \WP_Post $post Navigation.
	 *
	 * @return array{value:string,label:string}
	 */
	private static function navigation_choice( \WP_Post $post ): array {
		$title = self::plain_text( $post->post_title );
		return [
			'value' => 'wp_navigation:' . $post->ID,
			'label' => '' !== $title ? $title : \__( '(no title)', 'newspack-plugin' ),
		];
	}

	/**
	 * Links from a classic menu, nested items included.
	 *
	 * @param int $id Menu term ID.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	private static function get_nav_menu_items( int $id ): array {
		$items = [];

		// WooCommerce rewrites the first `the_title` it sees on an account endpoint, and a classic menu item's title goes through that filter.
		$endpoint_title_filter = false !== \has_filter( 'the_title', 'wc_page_endpoint_title' );
		if ( $endpoint_title_filter ) {
			\remove_filter( 'the_title', 'wc_page_endpoint_title' );
		}
		try {
			$menu_items = \wp_get_nav_menu_items( $id );
		} finally {
			if ( $endpoint_title_filter ) {
				\add_filter( 'the_title', 'wc_page_endpoint_title', 10, 2 );
			}
		}
		foreach ( is_array( $menu_items ) ? $menu_items : [] as $menu_item ) {
			$item = self::make_item( $menu_item->title ?? '', $menu_item->url ?? '' );
			if ( $item ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	/**
	 * Links from a block theme navigation. Only link and submenu blocks count; a
	 * page list, search or social links block is left out.
	 *
	 * @param int $id Navigation post ID.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	private static function get_navigation_items( int $id ): array {
		$post = self::get_navigation_post( $id );
		return $post ? self::collect_link_blocks( \parse_blocks( $post->post_content ) ) : [];
	}

	/**
	 * Walk navigation blocks for links, depth first, leaving out what the
	 * navigation block itself would not show: a link to an unpublished post, or a
	 * submenu without a label along with everything in it.
	 *
	 * @param array $blocks Parsed blocks.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	private static function collect_link_blocks( array $blocks ): array {
		$items = [];
		foreach ( $blocks as $block ) {
			$name  = $block['blockName'] ?? '';
			$attrs = $block['attrs'] ?? [];
			if ( in_array( $name, [ 'core/navigation-link', 'core/navigation-submenu' ], true ) ) {
				if ( ! self::link_block_should_render( $block ) ) {
					continue;
				}
				if ( 'core/navigation-submenu' === $name && empty( $attrs['label'] ) ) {
					continue;
				}
				$item = self::make_item( $attrs['label'] ?? '', self::get_link_block_url( $attrs ) );
				if ( $item ) {
					$items[] = $item;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$items = array_merge( $items, self::collect_link_blocks( $block['innerBlocks'] ) );
			}
		}
		return $items;
	}

	/**
	 * Whether the navigation block would show a link or submenu block: not when it
	 * points at a post whose status isn't allowed. Uses the navigation block's own
	 * check where WordPress has it.
	 *
	 * @param array $block Parsed block.
	 */
	private static function link_block_should_render( array $block ): bool {
		$attrs = $block['attrs'] ?? [];
		if ( function_exists( 'block_core_shared_navigation_item_should_render' ) ) {
			return \block_core_shared_navigation_item_should_render( $attrs, new \WP_Block( $block ) );
		}
		return self::link_block_post_is_allowed( $attrs, $block );
	}

	/**
	 * The navigation block's post status check, for WordPress versions without its
	 * shared helper: a link to a post or page by ID renders only when that post
	 * exists and has an allowed status.
	 *
	 * @param array $attrs Block attributes.
	 * @param array $block Parsed block.
	 */
	private static function link_block_post_is_allowed( array $attrs, array $block ): bool {
		$is_post = 'post-type' === ( $attrs['kind'] ?? '' ) || in_array( $attrs['type'] ?? '', [ 'post', 'page' ], true );
		if ( ! $is_post || ! isset( $attrs['id'] ) || ! is_numeric( $attrs['id'] ) ) {
			return true;
		}
		$post = \get_post( (int) $attrs['id'] );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The navigation block's own filter.
		$allowed = (array) \apply_filters( 'render_block_core_navigation_link_allowed_post_status', [ 'publish' ], $attrs, new \WP_Block( $block ) );
		return $post && in_array( $post->post_status, $allowed, true );
	}

	/**
	 * A navigation link's current address: the live permalink of the post or term
	 * it points at, so a changed slug doesn't leave a stale saved URL, else the URL
	 * saved in the block.
	 *
	 * @param array $attrs Block attributes.
	 */
	private static function get_link_block_url( array $attrs ): string {
		$id   = isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) ? (int) $attrs['id'] : 0;
		$kind = $attrs['kind'] ?? '';
		if ( $id && 'post-type' === $kind ) {
			$permalink = \get_permalink( $id );
			if ( $permalink ) {
				return $permalink;
			}
		}
		if ( $id && 'taxonomy' === $kind ) {
			$term_link = \get_term_link( $id );
			if ( is_string( $term_link ) ) {
				return $term_link;
			}
		}
		return is_string( $attrs['url'] ?? null ) ? $attrs['url'] : '';
	}

	/**
	 * A link with a plain-text label, or null when either part is missing or the
	 * URL only points within the page, as a classic menu's placeholder parent does.
	 *
	 * @param mixed $label Label, which may hold markup or entities.
	 * @param mixed $url   URL.
	 *
	 * @return array{label:string,url:string}|null
	 */
	private static function make_item( mixed $label, mixed $url ): ?array {
		$label = is_string( $label ) ? self::plain_text( \wp_strip_all_tags( $label ) ) : '';
		$url   = is_string( $url ) ? \esc_url_raw( $url ) : '';
		if ( '' === $label || '' === $url || str_starts_with( $url, '#' ) ) {
			return null;
		}
		return [
			'label' => $label,
			'url'   => $url,
		];
	}

	/**
	 * Decode the entities WordPress stores titles and names with.
	 *
	 * @param string $text Stored text.
	 */
	private static function plain_text( string $text ): string {
		return trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}
}
My_Account_Links::init();
