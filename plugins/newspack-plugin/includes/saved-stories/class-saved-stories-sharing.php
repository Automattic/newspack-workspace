<?php
/**
 * The Save button, offered as a Jetpack sharing service.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Adds Save to Jetpack's sharing buttons, on classic and block themes. Turning
 * the button on there is the publisher's only switch for saved stories.
 */
final class Saved_Stories_Sharing {
	/**
	 * Jetpack sharing service ID.
	 */
	const SERVICE = 'newspack-save-story';

	/**
	 * Handle of the button's script and styles.
	 */
	const HANDLE = 'newspack-saved-stories';

	/**
	 * Handles of the editor and Jetpack settings scripts.
	 */
	const EDITOR_HANDLE = 'newspack-saved-stories-editor';
	const ADMIN_HANDLE  = 'newspack-saved-stories-sharing-admin';

	/**
	 * ID of the template holding the icon on Jetpack's sharing settings screen.
	 */
	const ICON_TEMPLATE_ID = 'newspack-saved-stories-icon';

	/**
	 * Option caching whether the block theme's templates hold the button.
	 */
	const TEMPLATES_OPTION = 'newspack_saved_stories_in_templates';

	/**
	 * Where the button links to. The browser prefetches a link to the story when it is
	 * pressed, as the visitor still signed out, and would show that copy again when signing
	 * in reloads the page.
	 */
	const BUTTON_HREF = '#';

	/**
	 * Post types a block theme's templates are built from.
	 */
	const TEMPLATE_POST_TYPES = [ 'wp_template', 'wp_template_part', 'wp_block' ];

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'sharing_services', [ __CLASS__, 'register_service' ] );
		\add_filter( 'sharing_enabled', [ __CLASS__, 'filter_enabled_services' ] );
		\add_filter( 'render_block_jetpack/sharing-button', [ __CLASS__, 'render_block_button' ], 20, 3 );
		\add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_editor_script' ] );
		\add_action( 'enqueue_block_assets', [ __CLASS__, 'enqueue_editor_style' ] );
		\add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_settings_assets' ] );
		\add_action( 'switch_theme', [ __CLASS__, 'reset_templates_cache' ], 10, 0 );
		\add_action( 'deleted_post', [ __CLASS__, 'handle_deleted_post' ], 10, 2 );
		foreach ( self::TEMPLATE_POST_TYPES as $post_type ) {
			\add_action( 'save_post_' . $post_type, [ __CLASS__, 'reset_templates_cache' ], 10, 0 );
		}
	}

	/**
	 * Offer the button in Jetpack's sharing settings.
	 *
	 * @param array $services Sharing service classes, keyed by service ID.
	 * @return array
	 */
	public static function register_service( $services ) {
		if ( ! class_exists( 'Sharing_Source' ) || ! Saved_Stories::is_available() ) {
			return $services;
		}
		require_once __DIR__ . '/class-newspack-jetpack-save-story.php';
		$services[ self::SERVICE ] = 'Newspack_Jetpack_Save_Story';
		return $services;
	}

	/**
	 * Leave the button out where it can't be shown. Jetpack prints a list item for
	 * every enabled service, so an empty one would leave a gap.
	 *
	 * @param array $enabled Enabled services, grouped as visible, hidden and all.
	 * @return array
	 */
	public static function filter_enabled_services( $enabled ) {
		if ( ! is_array( $enabled ) || self::should_display( \get_post() ) ) {
			return $enabled;
		}
		foreach ( [ 'visible', 'hidden', 'all' ] as $group ) {
			if ( isset( $enabled[ $group ] ) && is_array( $enabled[ $group ] ) ) {
				unset( $enabled[ $group ][ self::SERVICE ] );
			}
		}
		return $enabled;
	}

	/**
	 * Whether the button may be shown for a post: only on the story's own page.
	 *
	 * @param mixed $post The post.
	 * @return bool
	 */
	public static function should_display( $post ): bool {
		return $post instanceof \WP_Post
			&& \is_singular()
			&& \get_queried_object_id() === $post->ID
			&& ! ( function_exists( 'is_amp_endpoint' ) && \is_amp_endpoint() )
			&& Saved_Stories::is_available()
			&& Saved_Stories::can_save_post( $post );
	}

	/**
	 * Name of the service in Jetpack's settings and the editor: what the button says.
	 *
	 * @return string
	 */
	public static function get_service_name(): string {
		return self::get_button_labels()['save'];
	}

	/**
	 * The service's name on Jetpack's settings screen, which marks services only by name. It
	 * ends with a word joiner, a character that takes no space, so the script that adds the
	 * icon can't take another service or button with the same words for this one.
	 *
	 * @return string
	 */
	public static function get_settings_name(): string {
		return self::get_service_name() . "\u{2060}";
	}

	/**
	 * What the button says before and after saving: the publisher's words, or else the
	 * defaults. Escape them on output.
	 *
	 * The names assistive technology reads start with the visible words, so readers
	 * who speak to their device can use what they see.
	 *
	 * @return array{save: string, saved: string, save_name: string, saved_name: string}
	 */
	public static function get_button_labels(): array {
		$custom = My_Account_Saved_Stories::get_button_text();
		return [
			'save'       => '' !== $custom['save'] ? $custom['save'] : _x( 'Save', 'save a story to read later', 'newspack-plugin' ),
			'saved'      => '' !== $custom['saved'] ? $custom['saved'] : _x( 'Saved', 'the story is saved', 'newspack-plugin' ),
			'save_name'  => '' !== $custom['save'] ? $custom['save'] : __( 'Save this story', 'newspack-plugin' ),
			'saved_name' => '' !== $custom['saved'] ? $custom['saved'] : __( 'Saved story', 'newspack-plugin' ),
		];
	}

	/**
	 * The attributes that make a link the Save button.
	 *
	 * The page may come from a cache, so the button always starts as Save, and the
	 * script turns it to Saved for a reader who saved the story.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string>
	 */
	public static function get_button_attributes( int $post_id ): array {
		return [
			'role'                     => 'button',
			'aria-pressed'             => 'false',
			'aria-label'               => self::get_button_labels()['save_name'],
			'data-newspack-save-story' => (string) $post_id,
		];
	}

	/**
	 * Both icons. The button's pressed state decides which one shows.
	 *
	 * @return string
	 */
	public static function get_icons(): string {
		return Newspack_UI_Icons::get_svg( 'bookmark' ) . Newspack_UI_Icons::get_svg( 'bookmarkFilled' );
	}

	/**
	 * Render the button in Jetpack's Sharing Buttons block.
	 *
	 * Jetpack renders nothing for services it doesn't know, so this supplies markup matching its own buttons,
	 * while Jetpack's block is there to hold it.
	 *
	 * @param string         $block_content The block's rendered content.
	 * @param array          $parsed_block  The parsed block.
	 * @param \WP_Block|null $block         The block instance.
	 * @return string
	 */
	public static function render_block_button( $block_content, $parsed_block = [], ?\WP_Block $block = null ): string {
		if ( self::SERVICE !== ( $parsed_block['attrs']['service'] ?? '' ) ) {
			return (string) $block_content;
		}
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'jetpack/sharing-button' ) ) {
			return '';
		}
		$context = $block ? $block->context : [];
		$post    = \get_post( $context['postId'] ?? \get_the_ID() );
		if ( ! self::should_display( $post ) ) {
			return '';
		}
		self::enqueue_button_assets( $post );
		if ( is_callable( [ 'Jetpack_Gutenberg', 'load_styles_as_required' ] ) ) {
			\Jetpack_Gutenberg::load_styles_as_required( 'sharing-button' );
		}

		$style_type = $context['styleType'] ?? 'icon-text';
		$styles     = '';
		if ( ! empty( $context['iconColorValue'] ) ) {
			$styles .= 'color:' . $context['iconColorValue'] . ';';
		}
		if ( ! empty( $context['iconBackgroundColorValue'] ) ) {
			$styles .= 'background-color:' . $context['iconBackgroundColorValue'] . ';';
		}
		$attributes = '';
		foreach ( self::get_button_attributes( $post->ID ) as $name => $value ) {
			$attributes .= sprintf( ' %s="%s"', $name, \esc_attr( $value ) );
		}

		$labels = self::get_button_labels();
		return sprintf(
			'<li class="jetpack-sharing-button__list-item"><a href="%1$s" class="%2$s" style="%3$s" data-service="%4$s"%5$s>%6$s<span class="jetpack-sharing-button__service-label newspack-save-story__label" data-save="%8$s" data-saved="%9$s">%7$s</span></a></li>',
			\esc_attr( self::BUTTON_HREF ),
			\esc_attr( sprintf( 'jetpack-sharing-button__button style-%1$s share-%2$s', $style_type, self::SERVICE ) ),
			\esc_attr( $styles ),
			\esc_attr( self::SERVICE ),
			$attributes,
			'text' === $style_type ? '' : self::get_icons(),
			\esc_html( $labels['save'] ),
			\esc_attr( $labels['save'] ),
			\esc_attr( $labels['saved'] )
		);
	}

	/**
	 * Load the button's styles.
	 */
	public static function enqueue_button_style(): void {
		\wp_enqueue_style( self::HANDLE, Newspack::plugin_url() . '/dist/saved-stories.css', [], Newspack::asset_version( 'saved-stories' ) );
	}

	/**
	 * Load what the button needs on a story.
	 *
	 * @param \WP_Post $post The story.
	 */
	public static function enqueue_button_assets( \WP_Post $post ): void {
		self::enqueue_button_style();
		if ( \wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		\wp_enqueue_script(
			self::HANDLE,
			Newspack::plugin_url() . '/dist/saved-stories.js',
			[ Reader_Activation::SCRIPT_HANDLE, 'newspack-ui' ],
			Newspack::asset_version( 'saved-stories' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		\wp_localize_script( self::HANDLE, 'newspack_saved_stories', self::get_script_data( $post ) );
	}

	/**
	 * What the button's script needs. Only a signed-in reader's page, which isn't
	 * cached, says whether they saved the story.
	 *
	 * @param \WP_Post $post The story.
	 * @return array
	 */
	public static function get_script_data( \WP_Post $post ): array {
		return [
			'api_url'  => \rest_url( NEWSPACK_API_NAMESPACE . Saved_Stories_API::ROUTE ),
			'post_id'  => $post->ID,
			'is_saved' => \is_user_logged_in() && Saved_Stories::is_saved( \get_current_user_id(), $post->ID ) ? '1' : '',
			'button'   => self::get_button_labels(),
			'labels'   => self::get_messages(),
		];
	}

	/**
	 * The messages the button and the My Account page show.
	 *
	 * @return array<string, string>
	 */
	public static function get_messages(): array {
		$page_name = html_entity_decode( My_Account_Saved_Stories::get_title(), ENT_QUOTES, 'UTF-8' );
		return [
			/* translators: %s: the name of the page listing saved stories, such as "Saved stories" or "Bookmarks". */
			'saved'           => sprintf( __( 'Added to %s.', 'newspack-plugin' ), $page_name ),
			/* translators: %s: the name of the page listing saved stories, such as "Saved stories" or "Bookmarks". */
			'removed'         => sprintf( __( 'Removed from %s.', 'newspack-plugin' ), $page_name ),
			'undo'            => __( 'Undo', 'newspack-plugin' ),
			'save_failed'     => __( 'Couldn\'t save this story. Try again.', 'newspack-plugin' ),
			'remove_failed'   => __( 'Couldn\'t remove this story. Try again.', 'newspack-plugin' ),
			'load_failed'     => __( 'Couldn\'t load more stories. Try again.', 'newspack-plugin' ),
			'signed_out'      => __( 'You\'re signed out. Sign in and try again.', 'newspack-plugin' ),
			'account_changed' => __( 'You\'re signed in to a different account now. Reload the page and try again.', 'newspack-plugin' ),
			'sign_in_title'   => __( 'Sign in or register to save this story', 'newspack-plugin' ),
			'sign_in_text'    => __( 'You\'ll find it in My Account on any device you sign in on.', 'newspack-plugin' ),
		];
	}

	/**
	 * What the editor's script needs.
	 *
	 * @return array{is_site_editor: string, label: string, description: string}
	 */
	public static function get_editor_data(): array {
		$screen = function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
		return [
			'is_site_editor' => $screen && 'site-editor' === $screen->base ? '1' : '',
			'label'          => self::get_service_name(),
			'description'    => __( 'Lets readers save the story and find it later in My Account.', 'newspack-plugin' ),
		];
	}

	/**
	 * Offer the button as a Sharing Buttons block variation in the editor. The script says
	 * where: a button placed in a story doesn't turn saved stories on.
	 */
	public static function enqueue_editor_script(): void {
		$asset_file = dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/saved-stories-editor.asset.php';
		if ( ! Saved_Stories::is_available() || ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		\wp_enqueue_script( self::EDITOR_HANDLE, Newspack::plugin_url() . '/dist/saved-stories-editor.js', $asset['dependencies'], $asset['version'], true );
		\wp_localize_script( self::EDITOR_HANDLE, 'newspack_saved_stories_editor', self::get_editor_data() );
	}

	/**
	 * Load the button's styles in the editor, including its iframe.
	 */
	public static function enqueue_editor_style(): void {
		if ( \is_admin() && Saved_Stories::is_available() ) {
			self::enqueue_button_style();
		}
	}

	/**
	 * Show the button's icon on Jetpack's sharing settings screen.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue_settings_assets( $hook_suffix ): void {
		if ( 'settings_page_sharing' !== $hook_suffix || ! Saved_Stories::is_available() ) {
			return;
		}
		self::enqueue_button_style();
		\wp_enqueue_script(
			self::ADMIN_HANDLE,
			Newspack::plugin_url() . '/dist/saved-stories-sharing-admin.js',
			[],
			Newspack::asset_version( 'saved-stories-sharing-admin' ),
			[ 'in_footer' => true ]
		);
		\add_action( 'admin_footer', [ __CLASS__, 'print_icon_template' ] );
	}

	/**
	 * Print the icon for the settings script to copy into the button.
	 *
	 * From Jetpack 16.3 the screen gives services it doesn't know a generic share
	 * icon, so the template carries the name to look for.
	 */
	public static function print_icon_template(): void {
		printf(
			'<template id="%1$s" data-service-name="%2$s">%3$s</template>',
			\esc_attr( self::ICON_TEMPLATE_ID ),
			\esc_attr( self::get_settings_name() ),
			Newspack_UI_Icons::get_svg( 'bookmark' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static icon markup.
		);
	}

	/**
	 * Whether the publisher turned the button on.
	 *
	 * @return bool
	 */
	public static function is_button_enabled(): bool {
		return Saved_Stories::is_available() && ( self::is_enabled_in_settings() || self::is_enabled_in_templates() );
	}

	/**
	 * Whether the button is on in Jetpack's sharing settings, while Jetpack's
	 * sharing buttons are on.
	 *
	 * @return bool
	 */
	private static function is_enabled_in_settings(): bool {
		if ( ! class_exists( 'Jetpack' ) || ! \Jetpack::is_module_active( 'sharedaddy' ) ) {
			return false;
		}
		$services = \get_option( 'sharing-services' );
		if ( ! is_array( $services ) ) {
			return false;
		}
		return in_array( self::SERVICE, array_merge( (array) ( $services['visible'] ?? [] ), (array) ( $services['hidden'] ?? [] ) ), true );
	}

	/**
	 * Whether a block theme's templates hold the button, while Jetpack's block is
	 * there to show it.
	 *
	 * Reading every template is slow, so the answer is kept until a template, a
	 * synced pattern or the theme changes. The theme's version is part of the
	 * cache, because an update can change its template files.
	 *
	 * @return bool
	 */
	private static function is_enabled_in_templates(): bool {
		if ( ! \wp_is_block_theme() || ! \WP_Block_Type_Registry::get_instance()->is_registered( 'jetpack/sharing-button' ) ) {
			return false;
		}
		$version = implode( '|', [ \get_stylesheet(), \wp_get_theme()->get( 'Version' ), \wp_get_theme( \get_template() )->get( 'Version' ) ] );
		$cached  = \get_option( self::TEMPLATES_OPTION );
		if ( is_array( $cached ) && ( $cached['version'] ?? '' ) === $version ) {
			return ! empty( $cached['found'] );
		}
		$found = self::templates_contain_button();
		\update_option(
			self::TEMPLATES_OPTION,
			[
				'version' => $version,
				'found'   => $found,
			],
			false
		);
		return $found;
	}

	/**
	 * Forget whether the templates hold the button.
	 */
	public static function reset_templates_cache(): void {
		\delete_option( self::TEMPLATES_OPTION );
	}

	/**
	 * Check again after a template is deleted, which is also how the Site Editor
	 * puts a template back to the theme's own.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 */
	public static function handle_deleted_post( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && in_array( $post->post_type, self::TEMPLATE_POST_TYPES, true ) ) {
			self::reset_templates_cache();
		}
	}

	/**
	 * Look for the button in the theme's templates and template parts.
	 *
	 * @return bool
	 */
	private static function templates_contain_button(): bool {
		$seen = [];
		foreach ( [ 'wp_template', 'wp_template_part' ] as $type ) {
			foreach ( \get_block_templates( [], $type ) as $template ) {
				if ( self::blocks_contain_button( \parse_blocks( (string) $template->content ), $seen ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Look for the button in blocks, and in the patterns they refer to.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param array   $seen   Patterns already checked, as keys.
	 * @return bool
	 */
	private static function blocks_contain_button( array $blocks, array &$seen ): bool {
		foreach ( $blocks as $block ) {
			$attrs = $block['attrs'] ?? [];
			if ( 'jetpack/sharing-button' === $block['blockName'] && self::SERVICE === ( $attrs['service'] ?? '' ) ) {
				return true;
			}
			$inner_blocks = $block['innerBlocks'] ?? [];
			$pattern      = '';
			if ( 'core/pattern' === $block['blockName'] ) {
				$pattern = (string) ( $attrs['slug'] ?? '' );
			} elseif ( 'core/block' === $block['blockName'] ) {
				$pattern = (string) ( $attrs['ref'] ?? '' );
			}
			if ( '' !== $pattern && ! isset( $seen[ $pattern ] ) ) {
				$seen[ $pattern ] = true;
				$inner_blocks     = array_merge( $inner_blocks, \parse_blocks( self::get_pattern_content( $pattern ) ) );
			}
			if ( $inner_blocks && self::blocks_contain_button( $inner_blocks, $seen ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The markup of a pattern the theme registers, or of a synced pattern.
	 *
	 * @param string $pattern Pattern slug, or the ID of a synced pattern.
	 * @return string
	 */
	private static function get_pattern_content( string $pattern ): string {
		if ( ctype_digit( $pattern ) ) {
			$post = \get_post( (int) $pattern );
			return $post && 'publish' === $post->post_status ? $post->post_content : '';
		}
		$registered = \WP_Block_Patterns_Registry::get_instance()->get_registered( $pattern );
		return (string) ( $registered['content'] ?? '' );
	}
}
Saved_Stories_Sharing::init();
