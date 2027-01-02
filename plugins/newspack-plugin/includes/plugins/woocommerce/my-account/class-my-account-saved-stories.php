<?php
/**
 * My Account: the Saved stories page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the stories a reader saved.
 */
final class My_Account_Saved_Stories {
	/**
	 * Endpoint key: how WooCommerce, the menu and the page's hooks know the page.
	 */
	const ENDPOINT = 'saved-stories';

	/**
	 * Endpoint slug, in the page's URL. It stays the same whatever the publisher names
	 * the page, so links keep working.
	 */
	const SLUG = 'saved';

	/**
	 * Handle of the page's script.
	 */
	const HANDLE = 'newspack-saved-stories-page';

	/**
	 * Name of the claim that lets one request at a time flush the rewrite rules.
	 */
	const REWRITE_FLUSH_LOCK = 'newspack_my_account_saved_stories_rewrite_flush';

	/**
	 * Reader Activation settings for the page and the button that saves a story. None of
	 * them turns either on or off.
	 */
	const SETTING_NAME           = 'my_account_saved_stories_name';
	const SETTING_SAVE_LABEL     = 'my_account_saved_stories_save_label';
	const SETTING_SAVED_LABEL    = 'my_account_saved_stories_saved_label';
	const SETTING_BUTTON_LABEL   = 'my_account_saved_stories_button_label';
	const SETTING_BUTTON_URL     = 'my_account_saved_stories_button_url';
	const SETTING_IMAGE_POSITION = 'my_account_saved_stories_image_position';
	const SETTING_IMAGE_SIZE     = 'my_account_saved_stories_image_size';
	const SETTING_EXCERPT        = 'my_account_saved_stories_excerpt';
	const SETTING_AUTHOR         = 'my_account_saved_stories_author';
	const SETTING_AUTHOR_AVATAR  = 'my_account_saved_stories_author_avatar';

	/**
	 * Values of the settings that offer a choice.
	 */
	const SETTING_CHOICES = [
		self::SETTING_IMAGE_POSITION => [ 'left', 'right' ],
		self::SETTING_IMAGE_SIZE     => [ 'small', 'large' ],
	];

	/**
	 * The most characters the page's name and its button's label can have. Both sit on
	 * one line on a phone. The settings screen has the same limit.
	 */
	const MAX_TEXT_LENGTH = 40;

	/**
	 * The most characters the button that saves a story can have, before and after saving. It
	 * sits in a row with Jetpack's other sharing buttons. The settings screen has the same limit.
	 */
	const MAX_BUTTON_LENGTH = 20;

	/**
	 * Query parameters for the list's order, and how many stories it shows. The
	 * second one makes Load more work as a plain link.
	 */
	const ORDER_PARAM = 'saved_order';
	const SHOW_PARAM  = 'saved_show';

	/**
	 * Per-request memo of the list the page shows, which the sort menu also needs.
	 *
	 * @var array<string, array>
	 */
	private static $lists = [];

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_action( 'init', [ __CLASS__, 'register_hooks' ], 0 );
		foreach ( [ self::SETTING_EXCERPT, self::SETTING_AUTHOR, self::SETTING_AUTHOR_AVATAR ] as $setting ) {
			\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . $setting, [ __CLASS__, 'sanitize_checkbox' ] );
		}
		foreach ( [ self::SETTING_NAME, self::SETTING_BUTTON_LABEL ] as $setting ) {
			\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . $setting, [ __CLASS__, 'sanitize_text' ] );
		}
		foreach ( [ self::SETTING_SAVE_LABEL, self::SETTING_SAVED_LABEL ] as $setting ) {
			\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . $setting, [ __CLASS__, 'sanitize_button_text' ] );
		}
		\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . self::SETTING_BUTTON_URL, [ __CLASS__, 'sanitize_url' ] );
	}

	/**
	 * Register hooks once plugins have had the chance to choose the My Account version.
	 * Runs before WooCommerce registers its endpoints, so this one is among them.
	 */
	public static function register_hooks(): void {
		if ( ! Saved_Stories::is_available() ) {
			return;
		}
		\add_filter( 'woocommerce_get_query_vars', [ __CLASS__, 'add_query_var' ] );
		\add_action( 'parse_request', [ __CLASS__, 'ignore_stray_query_var' ], 1 );
		\add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'add_menu_item' ], 999 );
		\add_action( 'wp_loaded', [ __CLASS__, 'maybe_flush_rewrite_rules' ] );
		\add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', [ __CLASS__, 'get_title' ], 10, 0 );
		\add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', [ __CLASS__, 'render' ], 10, 0 );
		\add_filter( 'newspack_my_account_page_title_actions', [ __CLASS__, 'add_sort_menu' ], 10, 2 );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_hidden_endpoint' ] );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 12 );
	}

	/**
	 * Generate the endpoint's rewrite rule whenever the stored rules lack one, so the
	 * page works on a site that has just updated.
	 *
	 * Checks for the rule rather than recording that a flush ran, because any later
	 * flush while the endpoint is not registered drops the rule again.
	 */
	public static function maybe_flush_rewrite_rules(): void {
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! in_array( self::SLUG, array_column( (array) $wp_rewrite->endpoints, 1 ), true ) ) {
			return;
		}
		$rules = \get_option( 'rewrite_rules' );
		if ( empty( $rules ) || ! is_array( $rules ) ) {
			return;
		}
		foreach ( array_keys( $rules ) as $pattern ) {
			if ( str_contains( (string) $pattern, '/' . self::SLUG . '(' ) ) {
				return;
			}
		}
		if ( ! WooCommerce_My_Account::claim_rewrite_flush( self::REWRITE_FLUSH_LOCK ) ) {
			return;
		}
		\flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
	}

	/**
	 * Add the endpoint to WooCommerce's account query vars.
	 *
	 * @param array $query_vars Query vars.
	 * @return array
	 */
	public static function add_query_var( $query_vars ) {
		$query_vars[ self::ENDPOINT ] = self::SLUG;
		return $query_vars;
	}

	/**
	 * Drop the endpoint's query vars unless the request is for the page's own URL.
	 *
	 * WordPress and WooCommerce also read endpoints from the query string, and the slug
	 * is a common word, so a link such as `/my-account/?saved=1` would open the page.
	 * Without pretty permalinks the query string is the page's own URL, and then it has
	 * no value.
	 *
	 * WooCommerce adds its endpoints to every page, so the site's own page at a URL such as
	 * `/guides/saved/` would show its parent. That page opens instead.
	 *
	 * @param \WP $wp The request.
	 */
	public static function ignore_stray_query_var( $wp ): void {
		\wp_parse_str( (string) $wp->matched_query, $matched );
		$is_own_url = \get_option( 'permalink_structure' ) ? isset( $matched[ self::SLUG ] ) : '' === ( $wp->query_vars[ self::SLUG ] ?? null );
		if ( ! $is_own_url || self::open_page_with_same_slug( $wp, (string) ( $matched['pagename'] ?? '' ), (string) ( $matched[ self::SLUG ] ?? '' ) ) ) {
			unset( $wp->query_vars[ self::SLUG ], $wp->query_vars[ self::ENDPOINT ] );
		}
	}

	/**
	 * Open the site's own page at the requested URL, if there is one outside My Account.
	 *
	 * The path comes from the matched query, since the requested one can start with a language.
	 * What follows the slug is a page under it or, for a number, a part of a page split into several.
	 *
	 * @param \WP    $wp     The request.
	 * @param string $parent Path of the page the endpoint was matched on.
	 * @param string $value  What follows the slug in the URL.
	 * @return bool Whether there is such a page.
	 */
	private static function open_page_with_same_slug( $wp, string $parent, string $value ): bool {
		$parent_page = '' !== $parent ? \get_page_by_path( $parent ) : null;
		if ( ! $parent_page || \wc_get_page_id( 'myaccount' ) === $parent_page->ID ) {
			return false;
		}
		$path  = $parent . '/' . self::SLUG;
		$value = trim( $value, '/' );
		if ( '' !== $value && \get_page_by_path( $path . '/' . $value ) ) {
			$wp->query_vars['pagename'] = $path . '/' . $value;
			return true;
		}
		if ( ( '' !== $value && ! ctype_digit( $value ) ) || ! \get_page_by_path( $path ) ) {
			return false;
		}
		$wp->query_vars['pagename'] = $path;
		if ( '' !== $value ) {
			$wp->query_vars['page'] = $value;
		}
		return true;
	}

	/**
	 * Whether a reader has the page: while the publisher's Save button is on, and
	 * after it is turned off for a reader who has saved stories.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_has_page( int $user_id ): bool {
		return $user_id > 0 && ( ! empty( Saved_Stories::get_saved( $user_id ) ) || Saved_Stories_Sharing::is_button_enabled() );
	}

	/**
	 * Whether the page can appear on this site, so its settings are worth offering.
	 *
	 * @return bool
	 */
	public static function can_appear(): bool {
		return Saved_Stories::is_available() && ( Saved_Stories_Sharing::is_button_enabled() || Saved_Stories::has_any() );
	}

	/**
	 * Store a checkbox setting as 1 or 0.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */
	public static function sanitize_checkbox( $value ): int {
		return \rest_sanitize_boolean( $value ) ? 1 : 0;
	}

	/**
	 * Store a name or label as short plain text.
	 *
	 * @param mixed $value      Submitted value.
	 * @param int   $max_length The most characters to keep.
	 * @return string
	 */
	public static function sanitize_text( $value, int $max_length = self::MAX_TEXT_LENGTH ): string {
		return is_string( $value ) ? trim( mb_substr( \sanitize_text_field( $value ), 0, $max_length ) ) : '';
	}

	/**
	 * Store what the button that saves a story says.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_button_text( $value ): string {
		return self::sanitize_text( $value, self::MAX_BUTTON_LENGTH );
	}

	/**
	 * The publisher's own words for the button that saves a story, as plain text. Escape them
	 * on output.
	 *
	 * @return array{save: string, saved: string} Before and after saving. Empty for the default.
	 */
	public static function get_button_text(): array {
		$get = fn( $setting ) => html_entity_decode( self::sanitize_button_text( Reader_Activation::get_setting( $setting ) ), ENT_QUOTES, 'UTF-8' );
		return [
			'save'  => $get( self::SETTING_SAVE_LABEL ),
			'saved' => $get( self::SETTING_SAVED_LABEL ),
		];
	}

	/**
	 * Store an http(s) or root-relative URL, or nothing.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_url( $value ): string {
		return is_string( $value ) ? \esc_url_raw( trim( $value ), [ 'http', 'https' ] ) : '';
	}

	/**
	 * Where the empty page sends the reader, and what the button says.
	 *
	 * @return array{label: string, url: string}
	 */
	public static function get_empty_button(): array {
		$label = self::sanitize_text( Reader_Activation::get_setting( self::SETTING_BUTTON_LABEL ) );
		$url   = self::sanitize_url( Reader_Activation::get_setting( self::SETTING_BUTTON_URL ) );
		return [
			'label' => '' !== $label ? $label : __( 'Start reading', 'newspack-plugin' ),
			'url'   => '' !== $url ? $url : \home_url( '/' ),
		];
	}

	/**
	 * How the publisher wants the page to look.
	 *
	 * The image's side follows the reading direction, so Left is where a line starts
	 * and Right is where it ends.
	 *
	 * @return array{image_side: string, image_size: string, excerpt: bool, author: bool, avatar: bool}
	 */
	public static function get_display(): array {
		$has_author = (bool) Reader_Activation::get_setting( self::SETTING_AUTHOR );
		return [
			'image_side' => 'left' === Reader_Activation::get_setting( self::SETTING_IMAGE_POSITION ) ? 'start' : 'end',
			'image_size' => 'large' === Reader_Activation::get_setting( self::SETTING_IMAGE_SIZE ) ? 'large' : 'small',
			'excerpt'    => (bool) Reader_Activation::get_setting( self::SETTING_EXCERPT ),
			'author'     => $has_author,
			'avatar'     => $has_author && Reader_Activation::get_setting( self::SETTING_AUTHOR_AVATAR ) && \get_option( 'show_avatars' ),
		];
	}

	/**
	 * The parts of a story the page shows beyond the basics.
	 *
	 * @return string[] Any of 'byline', 'avatars' and 'excerpt'.
	 */
	public static function get_story_parts(): array {
		$display = self::get_display();
		return array_keys(
			array_filter(
				[
					'byline'  => $display['author'],
					'avatars' => $display['avatar'],
					'excerpt' => $display['excerpt'],
				]
			)
		);
	}

	/**
	 * Add the menu item. The v1 menu filter then places it.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function add_menu_item( $items ) {
		if ( self::user_has_page( \get_current_user_id() ) ) {
			$items[ self::ENDPOINT ] = self::get_title();
		}
		return $items;
	}

	/**
	 * Place the menu item directly after Newsletters or, without Newsletters, after
	 * Account settings.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function position_menu_item( array $items ): array {
		if ( ! isset( $items[ self::ENDPOINT ] ) ) {
			return $items;
		}
		$entry = [ self::ENDPOINT => $items[ self::ENDPOINT ] ];
		unset( $items[ self::ENDPOINT ] );
		$keys     = array_keys( $items );
		$position = 0;
		foreach ( [ 'newsletters', 'edit-account' ] as $candidate ) {
			$index = array_search( $candidate, $keys, true );
			if ( false !== $index ) {
				$position = $index + 1;
				break;
			}
		}
		return array_merge( array_slice( $items, 0, $position, true ), $entry, array_slice( $items, $position, null, true ) );
	}

	/**
	 * The page's name, in the menu, on the page and on the Overview: the publisher's own,
	 * or else the default. Escape it on output.
	 *
	 * @return string
	 */
	public static function get_title(): string {
		$name = self::sanitize_text( Reader_Activation::get_setting( self::SETTING_NAME ) );
		return '' !== $name ? $name : __( 'Saved stories', 'newspack-plugin' );
	}

	/**
	 * Send a reader who doesn't have the page to My Account.
	 */
	public static function redirect_hidden_endpoint(): void {
		if ( self::is_current_page() && \is_user_logged_in() && ! self::user_has_page( \get_current_user_id() ) ) {
			\wp_safe_redirect( \wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
	}

	/**
	 * Whether the current request is for the page.
	 *
	 * @return bool
	 */
	private static function is_current_page(): bool {
		global $wp;
		return function_exists( 'is_account_page' ) && \is_account_page() && isset( $wp->query_vars[ self::ENDPOINT ] );
	}

	/**
	 * Load the page's script.
	 */
	public static function enqueue_assets(): void {
		if ( ! self::is_current_page() || ! \is_user_logged_in() ) {
			return;
		}
		\wp_enqueue_script(
			self::HANDLE,
			Newspack::plugin_url() . '/dist/saved-stories-page.js',
			[ Reader_Activation::SCRIPT_HANDLE, 'newspack-ui' ],
			Newspack::asset_version( 'saved-stories-page' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		\wp_localize_script(
			self::HANDLE,
			'newspack_saved_stories',
			[
				'api_url' => \rest_url( NEWSPACK_API_NAMESPACE . Saved_Stories_API::ROUTE ),
				'labels'  => Saved_Stories_Sharing::get_messages(),
			]
		);
	}

	/**
	 * The orders the list can be read in, and their names.
	 *
	 * @return array<string, string>
	 */
	public static function get_orders(): array {
		return [
			Saved_Stories::ORDER_NEWEST => __( 'Recently saved', 'newspack-plugin' ),
			Saved_Stories::ORDER_OLDEST => __( 'Oldest saved', 'newspack-plugin' ),
			Saved_Stories::ORDER_TITLE  => __( 'Title A to Z', 'newspack-plugin' ),
		];
	}

	/**
	 * What the current request lists.
	 *
	 * @return array{stories: array[], total: int, order: string, url: string}
	 */
	private static function get_current_list(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only listing options.
		$order = isset( $_GET[ self::ORDER_PARAM ] ) ? \sanitize_key( \wp_unslash( $_GET[ self::ORDER_PARAM ] ) ) : '';
		$show  = isset( $_GET[ self::SHOW_PARAM ] ) ? \absint( $_GET[ self::SHOW_PARAM ] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( self::get_orders()[ $order ] ) ) {
			$order = Saved_Stories::ORDER_NEWEST;
		}
		$show = min( Saved_Stories::MAX_STORIES, max( Saved_Stories::PER_PAGE, $show ) );
		$key  = implode( ':', [ \get_current_user_id(), $order, $show ] );
		if ( ! isset( self::$lists[ $key ] ) ) {
			self::$lists[ $key ] = Saved_Stories::get_stories( \get_current_user_id(), $order, 0, $show, self::get_story_parts() );
		}
		return self::$lists[ $key ] + [
			'order' => $order,
			'url'   => \wc_get_account_endpoint_url( self::ENDPOINT ),
		];
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$lists = [];
	}

	/**
	 * Render the page.
	 */
	public static function render(): void {
		self::load_template( 'saved-stories.php', self::get_current_list() );
	}

	/**
	 * Put the sort menu beside the page's title. It is there but hidden for a reader
	 * with a single story, who may get a second one back with Undo.
	 *
	 * @param string $actions  Markup beside the title.
	 * @param string $endpoint The page's endpoint.
	 * @return string
	 */
	public static function add_sort_menu( $actions, $endpoint ): string {
		if ( self::ENDPOINT !== $endpoint ) {
			return (string) $actions;
		}
		ob_start();
		self::load_template( 'saved-stories-sort.php', self::get_current_list() );
		return $actions . ob_get_clean();
	}

	/**
	 * The markup of one story in the list.
	 *
	 * @param array $story The story, from Saved_Stories::get_story_data().
	 * @return string
	 */
	public static function get_row_html( array $story ): string {
		ob_start();
		self::load_template(
			'saved-story.php',
			[
				'story'   => $story,
				'display' => self::get_display(),
			]
		);
		return trim( (string) ob_get_clean() );
	}

	/**
	 * Load one of the page's templates.
	 *
	 * @param string $template Template file.
	 * @param array  $args     Template arguments.
	 */
	private static function load_template( string $template, array $args ): void {
		\load_template( __DIR__ . '/templates/v1/' . $template, false, $args );
	}

	/**
	 * The Overview's card for the page.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $menu_label What the menu calls the page.
	 * @return array
	 */
	public static function get_overview_card( int $user_id, string $menu_label ): array {
		$latest = Saved_Stories::get_stories( $user_id, Saved_Stories::ORDER_NEWEST, 0, 1 )['stories'][0] ?? null;
		if ( $latest ) {
			/* translators: %s: title of the story the reader saved last. */
			$line = sprintf( __( 'Last saved: %s', 'newspack-plugin' ), $latest['title'] );
		} else {
			/* translators: %s: what the button that saves a story says, such as "Save" or "Bookmark". */
			$line = sprintf( __( 'Select %s as you read to come back to it later.', 'newspack-plugin' ), Saved_Stories_Sharing::get_button_labels()['save'] );
		}
		return [
			'key'     => 'saved-stories',
			'title'   => \esc_html( $menu_label ),
			'lines'   => [ \esc_html( $line ) ],
			'actions' => [
				[
					'url'   => \wc_get_account_endpoint_url( self::ENDPOINT ),
					'label' => __( 'View all', 'newspack-plugin' ),
				],
			],
		];
	}
}
My_Account_Saved_Stories::init();
