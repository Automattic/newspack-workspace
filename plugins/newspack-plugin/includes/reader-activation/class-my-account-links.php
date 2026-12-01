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
	 * Object cache key and group for the chosen menu's links.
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
		\add_action( 'wp_update_nav_menu', [ __CLASS__, 'bust' ] );
		\add_action( 'wp_delete_nav_menu', [ __CLASS__, 'bust' ] );
		\add_action( 'wp_update_nav_menu_item', [ __CLASS__, 'bust' ] );
		\add_action( 'save_post_wp_navigation', [ __CLASS__, 'bust' ] );
		\add_action( 'deleted_post', [ __CLASS__, 'bust_for_post' ], 10, 2 );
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
	public static function sanitize( $value ): string {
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

		$current = self::sanitize( Reader_Activation::get_setting( self::SETTING ) );
		if ( $current && ! in_array( $current, array_column( $choices, 'value' ), true ) ) {
			$ref       = self::parse_ref( $current );
			$choices[] = 'nav_menu' === $ref['type'] ? self::nav_menu_choice( \wp_get_nav_menu_object( $ref['id'] ) ) : self::navigation_choice( self::get_navigation_post( $ref['id'] ) );
		}
		return $choices;
	}

	/**
	 * Links from the chosen menu, flattened and in menu order.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	public static function get_items(): array {
		$ref = self::sanitize( Reader_Activation::get_setting( self::SETTING ) );
		if ( ! $ref ) {
			return [];
		}

		$cached = \wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );
		if ( is_array( $cached ) && ( $cached['ref'] ?? null ) === $ref && is_array( $cached['items'] ?? null ) ) {
			return $cached['items'];
		}

		$parsed = self::parse_ref( $ref );
		$items  = 'nav_menu' === $parsed['type'] ? self::get_nav_menu_items( $parsed['id'] ) : self::get_navigation_items( $parsed['id'] );
		\wp_cache_set(
			self::CACHE_KEY,
			[
				'ref'   => $ref,
				'items' => $items,
			],
			self::CACHE_GROUP,
			5 * MINUTE_IN_SECONDS
		);
		return $items;
	}

	/**
	 * Add the chosen menu's links to My Account's footer links.
	 *
	 * @param mixed $items Footer links.
	 *
	 * @return array
	 */
	public static function add_footer_items( $items ): array {
		return array_merge( is_array( $items ) ? $items : [], self::get_items() );
	}

	/**
	 * Forget the cached links.
	 */
	public static function bust(): void {
		\wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}

	/**
	 * Forget the cached links when a menu item or block theme navigation is deleted.
	 *
	 * @param int           $post_id Deleted post ID.
	 * @param \WP_Post|null $post    Deleted post.
	 */
	public static function bust_for_post( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && in_array( $post->post_type, [ 'nav_menu_item', 'wp_navigation' ], true ) ) {
			self::bust();
		}
	}

	/**
	 * Split a stored reference into its menu type and ID.
	 *
	 * @param mixed $value Stored reference.
	 *
	 * @return array{type:string,id:int}|null
	 */
	private static function parse_ref( $value ): ?array {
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
			'label' => $menu->name,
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
		return [
			'value' => 'wp_navigation:' . $post->ID,
			'label' => '' !== $post->post_title ? $post->post_title : '#' . $post->ID,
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
		$items      = [];
		$menu_items = \wp_get_nav_menu_items( $id );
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
	 * Walk navigation blocks for links, depth first.
	 *
	 * @param array $blocks Parsed blocks.
	 *
	 * @return array<int,array{label:string,url:string}>
	 */
	private static function collect_link_blocks( array $blocks ): array {
		$items = [];
		foreach ( $blocks as $block ) {
			if ( in_array( $block['blockName'] ?? '', [ 'core/navigation-link', 'core/navigation-submenu' ], true ) ) {
				$attrs = $block['attrs'] ?? [];
				$item  = self::is_unpublished_post_link( $attrs ) ? null : self::make_item( $attrs['label'] ?? '', $attrs['url'] ?? '' );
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
	 * Whether a navigation link points at a post that isn't published, which the
	 * navigation block itself leaves out too.
	 *
	 * @param array $attrs Block attributes.
	 */
	private static function is_unpublished_post_link( array $attrs ): bool {
		if ( empty( $attrs['id'] ) || ! is_numeric( $attrs['id'] ) || 'post-type' !== ( $attrs['kind'] ?? '' ) ) {
			return false;
		}
		$post = \get_post( (int) $attrs['id'] );
		return ! $post || 'publish' !== $post->post_status;
	}

	/**
	 * A link with a plain-text label, or null when either part is missing.
	 *
	 * @param mixed $label Label, which may hold markup or entities.
	 * @param mixed $url   URL.
	 *
	 * @return array{label:string,url:string}|null
	 */
	private static function make_item( $label, $url ): ?array {
		$label = is_string( $label ) ? trim( html_entity_decode( \wp_strip_all_tags( $label ), ENT_QUOTES, 'UTF-8' ) ) : '';
		$url   = is_string( $url ) ? \esc_url_raw( $url ) : '';
		if ( '' === $label || '' === $url ) {
			return null;
		}
		return [
			'label' => $label,
			'url'   => $url,
		];
	}
}
My_Account_Links::init();
