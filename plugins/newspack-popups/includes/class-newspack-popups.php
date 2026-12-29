<?php
/**
 * Newspack Popups set up
 *
 * @package Newspack
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main Newspack Popups Class.
 */
final class Newspack_Popups {

	const NEWSPACK_POPUPS_CPT                   = 'newspack_popups_cpt';
	const NEWSPACK_POPUPS_TAXONOMY              = 'newspack_popups_taxonomy';
	const NEWSPACK_POPUPS_ACTIVE_CAMPAIGN_GROUP = 'newspack_popups_active_campaign_group';
	const NEWSPACK_POPUP_PREVIEW_QUERY_PARAM    = 'pid';
	const NEWSPACK_POPUP_PRESET_QUERY_PARAM     = 'preset';
	const NEWSPACK_POPUPS_TAXONOMY_STATUS       = 'newspack_popups_taxonomy_status';

	const PREVIEW_QUERY_KEYS = [
		'background_color'               => 'n_bc',
		'hide_border'                    => 'n_hb',
		'large_border'                   => 'n_lb',
		'no_padding'                     => 'n_np',
		'frequency'                      => 'n_fr',
		'frequency_max'                  => 'n_fm',
		'frequency_start'                => 'n_fs',
		'frequency_between'              => 'n_fb',
		'frequency_reset'                => 'n_ft',
		'close_button_background_color'  => 'n_cb',
		'enable_close_button_background' => 'n_cbg',
		'overlay_color'                  => 'n_oc',
		'overlay_opacity'                => 'n_oo',
		'overlay_size'                   => 'n_os',
		'no_overlay_background'          => 'n_bg',
		'placement'                      => 'n_pl',
		'trigger_type'                   => 'n_tt',
		'trigger_delay'                  => 'n_td',
		'trigger_scroll_progress'        => 'n_ts',
		'trigger_blocks_count'           => 'n_tb',
		'archive_insertion_posts_count'  => 'n_ac',
		'archive_insertion_is_repeating' => 'n_ar',
		'utm_suppression'                => 'n_ut',
		'additional_classes'             => 'n_acl',
		'show_on_gated_views'            => 'n_gv',
	];

	/**
	 * The single instance of the class.
	 *
	 * @var Newspack_Popups
	 */
	protected static $instance = null;

	/**
	 * Whether the segmentation features are enabled
	 *
	 * @var bool
	 */
	public static $segmentation_enabled;

	/**
	 * Main Newspack Ads Instance.
	 * Ensures only one instance of Newspack Ads is loaded or can be loaded.
	 *
	 * @return Newspack Ads - Main instance.
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {

		// Segmentation requires the main Newspack plugin.
		self::$segmentation_enabled = class_exists( '\Newspack\Reader_Data' );

		add_action( 'cli_init', [ __CLASS__, 'register_cli_commands' ] );

		add_action( 'init', [ __CLASS__, 'register_cpt' ] );
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_action( 'init', [ __CLASS__, 'register_taxonomy' ] );
		add_action( 'init', [ __CLASS__, 'disable_prompts_for_protected_pages' ] );
		add_action( 'init', [ __CLASS__, 'maybe_create_temp_reader_session' ] );
		add_action( 'enqueue_block_assets', [ __CLASS__, 'enqueue_block_assets' ] );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_block_editor_assets' ] );
		add_action( 'add_meta_boxes_' . self::NEWSPACK_POPUPS_CPT, [ __CLASS__, 'remove_custom_fields_meta_box' ], 99 );
		add_filter( 'display_post_states', [ __CLASS__, 'display_post_states' ], 10, 2 );
		add_action( 'save_post_' . self::NEWSPACK_POPUPS_CPT, [ __CLASS__, 'popup_default_fields' ], 10, 3 );
		add_action( 'save_post_' . self::NEWSPACK_POPUPS_CPT, [ 'Newspack_Popups_Model', 'flush_above_header_cache' ] );
		add_action( 'transition_post_status', [ __CLASS__, 'prevent_default_category_on_publish' ], 10, 3 );
		add_action( 'transition_post_status', [ __CLASS__, 'store_activation_dates' ], 10, 3 );
		add_action( 'transition_post_status', [ __CLASS__, 'flush_above_header_cache_on_transition' ], 10, 3 );
		add_action( 'before_delete_post', [ __CLASS__, 'flush_above_header_cache_on_delete' ], 10, 2 );
		add_action( 'added_post_meta', [ __CLASS__, 'flush_above_header_cache_on_meta' ], 10, 3 );
		add_action( 'updated_post_meta', [ __CLASS__, 'flush_above_header_cache_on_meta' ], 10, 3 );
		add_action( 'deleted_post_meta', [ __CLASS__, 'flush_above_header_cache_on_meta' ], 10, 3 );
		add_action( 'pre_delete_term', [ __CLASS__, 'prevent_default_category_on_term_delete' ], 10, 2 );
		add_filter( 'show_admin_bar', [ __CLASS__, 'show_admin_bar' ], 10, 2 ); // phpcs:ignore WordPressVIPMinimum.UserExperience.AdminBarRemoval.RemovalDetected
		add_filter( 'newspack_blocks_should_deduplicate', [ __CLASS__, 'newspack_blocks_should_deduplicate' ], 10, 2 );

		include_once __DIR__ . '/class-newspack-popups-logger.php';
		include_once __DIR__ . '/class-newspack-popups-model.php';
		include_once __DIR__ . '/class-newspack-segments-migration.php';
		include_once __DIR__ . '/class-newspack-segments-model.php';
		include_once __DIR__ . '/class-newspack-popups-presets.php';
		include_once __DIR__ . '/class-newspack-popups-contextual-prompt-pattern.php';
		// Registered whether or not the feature is on: rolling the flag back must
		// not leave the pattern deletable, since deleting it and re-enabling would
		// orphan every instance a site already published.
		Newspack_Popups_Contextual_Prompt_Pattern::init_protection();
		if ( self::is_contextual_prompts_enabled() ) {
			Newspack_Popups_Contextual_Prompt_Pattern::init();
		}
		include_once __DIR__ . '/class-newspack-popups-contextual-prompt-render.php';
		if ( self::is_contextual_prompts_enabled() ) {
			Newspack_Popups_Contextual_Prompt_Render::init();
		}
		// Registered whether or not the feature is on, so turning it off hides the
		// prompts a site already publishes — and so a post saved on the beta, when
		// a prompt was its own block, stops rendering an unmanaged card.
		add_filter( 'render_block_core/block', [ 'Newspack_Popups_Contextual_Prompt_Render', 'maybe_strip_instance' ], 8, 2 );
		add_filter( 'render_block', [ 'Newspack_Popups_Contextual_Prompt_Render', 'strip_legacy_block' ], 8, 2 );
		include_once __DIR__ . '/class-newspack-popups-inserter.php';
		include_once __DIR__ . '/class-newspack-popups-api.php';
		include_once __DIR__ . '/class-newspack-popups-settings.php';
		if ( self::is_contextual_prompts_enabled() ) {
			// Registered outside the admin-only Settings init: an opt-in flipped
			// over WP-CLI has to leave the same record as one flipped in the wizard.
			Newspack_Popups_Settings::register_opt_in_audit();
		}
		include_once __DIR__ . '/class-newspack-popups-segmentation.php';
		include_once __DIR__ . '/class-newspack-popups-custom-placements.php';
		include_once __DIR__ . '/class-newspack-popups-view-as.php';
		include_once __DIR__ . '/class-newspack-popups-data-api.php';
		include_once __DIR__ . '/class-newspack-popups-ab-tests.php';
		include_once __DIR__ . '/class-newspack-popups-ab-stats.php';
		include_once __DIR__ . '/interface-newspack-popups-ab-stats-provider.php';
		include_once __DIR__ . '/class-newspack-popups-ab-dashboard.php';
		include_once __DIR__ . '/class-newspack-popups-criteria.php';
		include_once __DIR__ . '/class-newspack-popups-expiry.php';
		include_once __DIR__ . '/merge-tags/class-merge-tag.php';
		include_once __DIR__ . '/merge-tags/class-merge-tags.php';
	}

	/**
	 * Permalink of the configured donor landing page, or an empty string.
	 *
	 * @return string
	 */
	public static function get_donor_landing_url() {
		$page_id = (int) Newspack_Popups_Settings::donor_landing_page();
		if ( ! $page_id || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}
		return (string) get_permalink( $page_id );
	}

	/**
	 * Lowercased singular label of the post type being edited, for prompt UI
	 * strings ("post", "page", "listing"…). Falls back to "post".
	 *
	 * @return string
	 */
	public static function get_current_post_type_label() {
		$post_type_object = get_post_type_object( (string) get_post_type() );
		if ( $post_type_object && ! empty( $post_type_object->labels->singular_name ) ) {
			$label = $post_type_object->labels->singular_name;
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $label ) : strtolower( $label );
		}
		return __( 'post', 'newspack-popups' );
	}

	/**
	 * The post being edited, on the editor screen: `get_the_ID()` covers it,
	 * including the first paint of a new post, which has an id from the auto-draft
	 * the screen was opened on.
	 *
	 * @return int
	 */
	private static function get_current_post_id() {
		return (int) get_the_ID();
	}

	/**
	 * The singular label as the post type declares it, for headings ("Top of
	 * Post"). Kept as-is: recasing it would mis-case some locales.
	 *
	 * @return string
	 */
	public static function get_current_post_type_heading() {
		$post_type_object = get_post_type_object( (string) get_post_type() );
		if ( $post_type_object && ! empty( $post_type_object->labels->singular_name ) ) {
			return (string) $post_type_object->labels->singular_name;
		}
		return __( 'Post', 'newspack-popups' );
	}

	/**
	 * Handle deduplication of the Content Loop and Carousel blocks.
	 *
	 * @param boolean $deduplicate Whether to deduplicate.
	 * @param array   $attributes  Block attributes.
	 *
	 * @return boolean
	 */
	public static function newspack_blocks_should_deduplicate( $deduplicate, $attributes ) {
		$current_popup = Newspack_Popups_Model::get_current_popup();
		if ( $current_popup && Newspack_Popups_Model::is_overlay( $current_popup ) ) {
			$deduplicate = false;
		}
		return $deduplicate;
	}

	/**
	 * Register CLI commands.
	 *
	 * @return void
	 */
	public static function register_cli_commands() {
		WP_CLI::add_command( 'newspack-popups export', 'Newspack\Campaigns\CLI\Export' );
		WP_CLI::add_command( 'newspack-popups import', 'Newspack\Campaigns\CLI\Import' );
		WP_CLI::add_command( 'newspack-popups prune-data', 'Newspack\Campaigns\CLI\Prune_Data' );
		WP_CLI::add_command( 'newspack-popups delete-all', 'Newspack\Campaigns\CLI\Delete_All' );
	}

	/**
	 * Register the custom post type.
	 */
	public static function register_cpt() {
		$labels = [
			'name'               => _x( 'Prompts', 'post type general name', 'newspack-popups' ),
			'singular_name'      => _x( 'Prompt', 'post type singular name', 'newspack-popups' ),
			'menu_name'          => _x( 'Prompts', 'admin menu', 'newspack-popups' ),
			'name_admin_bar'     => _x( 'Prompt', 'add new on admin bar', 'newspack-popups' ),
			'add_new'            => _x( 'Add New', 'popup', 'newspack-popups' ),
			'add_new_item'       => __( 'Add New Prompt', 'newspack-popups' ),
			'new_item'           => __( 'New Prompt', 'newspack-popups' ),
			'edit_item'          => __( 'Edit Prompt', 'newspack-popups' ),
			'view_item'          => __( 'View Prompt', 'newspack-popups' ),
			'all_items'          => __( 'All Prompts', 'newspack-popups' ),
			'search_items'       => __( 'Search Prompts', 'newspack-popups' ),
			'parent_item_colon'  => __( 'Parent Prompts:', 'newspack-popups' ),
			'not_found'          => __( 'No Prompts found.', 'newspack-popups' ),
			'not_found_in_trash' => __( 'No Prompts found in Trash.', 'newspack-popups' ),
		];

		$cpt_args = [
			'labels'       => $labels,
			'public'       => false,
			'show_in_menu' => false,
			'show_ui'      => true,
			'show_in_rest' => true,
			'supports'     => [ 'editor', 'title', 'custom-fields', 'thumbnail', 'revisions' ],
			'taxonomies'   => [ 'category', 'post_tag' ],
			'menu_icon'    => 'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMjQiIGhlaWdodD0iMjQiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyIgdmlld0JveD0iMCAwIDI0IDI0IiByb2xlPSJpbWciIGFyaWEtaGlkZGVuPSJ0cnVlIiBmb2N1c2FibGU9ImZhbHNlIj48cGF0aCBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Ik02Ljg2MyAxMy42NDRMNSAxMy4yNWgtLjVhLjUuNSAwIDAxLS41LS41di0zYS41LjUgMCAwMS41LS41SDVMMTggNi41aDJWMTZoLTJsLTMuODU0LS44MTUuMDI2LjAwOGEzLjc1IDMuNzUgMCAwMS03LjMxLTEuNTQ5em0xLjQ3Ny4zMTNhMi4yNTEgMi4yNTEgMCAwMDQuMzU2LjkyMWwtNC4zNTYtLjkyMXptLTIuODQtMy4yOEwxOC4xNTcgOGguMzQzdjYuNWgtLjM0M0w1LjUgMTEuODIzdi0xLjE0NnoiIGNsaXAtcnVsZT0iZXZlbm9kZCIgZmlsbD0id2hpdGUiPjwvcGF0aD48L3N2Zz4K',
		];
		\register_post_type( self::NEWSPACK_POPUPS_CPT, $cpt_args );
	}

	/**
	 * Remove the core Custom Fields metabox from the Prompt editor.
	 *
	 * @param WP_Post $post The current post object.
	 */
	public static function remove_custom_fields_meta_box( $post ) {
		remove_meta_box( 'postcustom', self::NEWSPACK_POPUPS_CPT, 'normal' );
	}

	/**
	 * Register custom fields.
	 */
	public static function register_meta() {
		\register_meta(
			'post',
			'trigger_type',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'trigger_scroll_progress',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			// Not really a "trigger", since this meta applies only to inline prompts. Keeping the "trigger"-based naming for consistency.
			'trigger_blocks_count',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'archive_insertion_posts_count',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'archive_insertion_is_repeating',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'trigger_delay',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'frequency',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'frequency_max',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'default'        => 0,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'frequency_start',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'default'        => 0,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'frequency_between',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'default'        => 0,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'frequency_reset',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'default'        => 'month',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'placement',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'utm_suppression',
			[
				'object_subtype'    => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'      => true,
				'type'              => 'string',
				'single'            => true,
				'auth_callback'     => '__return_true',
				'sanitize_callback' => function( $input ) {
					if ( empty( $input ) ) {
						return '';
					}
					return preg_replace( '~[^-\w0-9_\s]+~', '', $input );
				},
			]
		);

		\register_meta(
			'post',
			'background_color',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'close_button_background_color',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'enable_close_button_background',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'default'        => false,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'overlay_color',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'overlay_opacity',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'overlay_size',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'default'        => 'medium',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'no_overlay_background',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'default'        => false,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			// Applies only to overlays. Inline prompts use the "manual" placement instead.
			'manual_only',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'default'        => false,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'show_on_gated_views',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'default'        => false,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'hide_border',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'large_border',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'no_padding',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'boolean',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'duplicate_of',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'integer',
				'default'        => 0,
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'post_types',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => [
					'schema' => [
						'items' => [
							'type' => 'string',
						],
					],
				],
				'type'           => 'array',
				'default'        => Newspack_Popups_Model::get_default_popup_post_types(),
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'archive_page_types',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => [
					'schema' => [
						'items' => [
							'type' => 'string',
						],
					],
				],
				'type'           => 'array',
				// Must match the wp_parse_args fallback in Newspack_Popups_Model::create_popup_options().
				'default'        => Newspack_Popups_Model::get_archive_page_types_meta_default(),
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'additional_classes',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'default'        => '',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'excluded_categories',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => [
					'schema' => [
						'items' => [
							'type' => 'integer',
						],
					],
				],
				'type'           => 'array',
				'default'        => [],
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'excluded_tags',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => [
					'schema' => [
						'items' => [
							'type' => 'integer',
						],
					],
				],
				'type'           => 'array',
				'default'        => [],
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'expiration_date',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'activation_date',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		\register_meta(
			'post',
			'deactivation_date',
			[
				'object_subtype' => self::NEWSPACK_POPUPS_CPT,
				'show_in_rest'   => true,
				'type'           => 'string',
				'single'         => true,
				'auth_callback'  => '__return_true',
			]
		);

		// Meta field for all post types.
		\register_meta(
			'post',
			'newspack_popups_has_disabled_popups',
			[
				'show_in_rest'  => true,
				'type'          => 'boolean',
				'single'        => true,
				'auth_callback' => '__return_true',
			]
		);
	}

	/**
	 * Register Campaigns taxonomy.
	 */
	public static function register_taxonomy() {
		$taxonomy_args = [
			'labels'        => [
				'name'          => __( 'Campaigns', 'newspack-popups' ),
				'singular_name' => __( 'Campaign', 'newspack-popups' ),
				'add_new_item'  => __( 'Add Campaign', 'newspack-popups' ),
			],
			'hierarchical'  => true,
			'public'        => false,
			'rewrite'       => false, // phpcs:ignore Squiz.PHP.CommentedOutCode.Found [ 'hierarchical' => true, 'slug' => $prefix . '/category' ]
			'show_in_menu'  => false,
			'show_in_rest'  => true,
			'show_tagcloud' => false,
			'show_ui'       => true,
		];

		register_taxonomy( self::NEWSPACK_POPUPS_TAXONOMY, [ self::NEWSPACK_POPUPS_CPT ], $taxonomy_args );

		// Better safe than sorry: https://developer.wordpress.org/reference/functions/register_taxonomy/#more-information.
		register_taxonomy_for_object_type( self::NEWSPACK_POPUPS_TAXONOMY, [ self::NEWSPACK_POPUPS_CPT ] );
	}

	/**
	 * Get preview post permalink.
	 */
	public static function preview_post_permalink() {
		$query        = new WP_Query(
			[
				'posts_per_page' => 1,
				'post_status'    => 'publish',
				'has_password'   => false,
				'orderby'        => 'post_date',
				'order'          => 'DESC',
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'OR',
					[
						'key'     => 'newspack_popups_has_disabled_popups',
						'compare' => 'NOT EXISTS',
					],
					[
						'key'   => 'newspack_popups_has_disabled_popups',
						'value' => '',
					],
				],
			]
		);
		$recent_posts = $query->get_posts();
		return $recent_posts && count( $recent_posts ) > 0 ? get_the_permalink( $recent_posts[0] ) : '';
	}

	/**
	 * Get preview archive permalink. Used to preview prompts in archive pages in the popup wizard.
	 *
	 * @return string
	 */
	public static function preview_archive_permalink() {
		$categories = array_values( get_categories() );

		return count( $categories ) > 0 ? get_category_link( $categories[0] ) : '';
	}

	/**
	 * Whether A/B testing is enabled. newspack-plugin reads this to show the
	 * A/B Tests tab in Campaigns, and its presence tells it this version has
	 * the tab's list route.
	 *
	 * @return bool
	 */
	public static function is_ab_testing_enabled() {
		return Newspack_Popups_AB_Tests::is_enabled();
	}

	/**
	 * Whether the Contextual Prompts feature is enabled.
	 *
	 * @return bool
	 */
	public static function is_contextual_prompts_enabled() {
		/**
		 * Enables the Contextual Prompts feature, which lets editors generate
		 * story-specific donation call-to-action copy with AI.
		 *
		 * @constant NEWSPACK_CONTEXTUAL_PROMPTS
		 * @type     bool
		 * @default  Contextual Prompts disabled
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_CONTEXTUAL_PROMPTS', true );
		 */
		if ( defined( 'IS_TEST_ENV' ) && IS_TEST_ENV ) {
			return defined( 'NEWSPACK_CONTEXTUAL_PROMPTS' ) && NEWSPACK_CONTEXTUAL_PROMPTS;
		}
		static $enabled = null;
		if ( null === $enabled ) {
			$enabled = defined( 'NEWSPACK_CONTEXTUAL_PROMPTS' ) && NEWSPACK_CONTEXTUAL_PROMPTS;
		}
		return $enabled;
	}

	/**
	 * Load block assets in the editor.
	 */
	public static function enqueue_block_assets() {
		if ( ! is_admin() ) {
			return;
		}

		// Block assets for Custom Placement and Prompt blocks.
		$dist_dir           = dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist';
		$blocks_asset_path  = trailingslashit( $dist_dir ) . 'blocks.asset.php';
		$blocks_script_path = trailingslashit( $dist_dir ) . 'blocks.js';
		if ( ! self::build_assets_exist( [ $blocks_asset_path, $blocks_script_path ] ) ) {
			return;
		}

		// The rollout flag plus the admin opt-in: nothing Contextual Prompts is
		// exposed, and no pattern is seeded, before the AI disclosure is accepted.
		$contextual_prompts_enabled = self::is_contextual_prompts_enabled() && Newspack_Popups_Settings::is_ai_copy_assistant_enabled();

		$blocks_asset = require $blocks_asset_path;
		\wp_enqueue_script(
			'newspack-popups-blocks',
			plugins_url( '../dist/blocks.js', __FILE__ ),
			$blocks_asset['dependencies'] ?? [],
			$blocks_asset['version'] ?? filemtime( $blocks_script_path ),
			true
		);

		\wp_localize_script(
			'newspack-popups-blocks',
			'newspack_popups_blocks_data',
			[
				'custom_placements'             => Newspack_Popups_Custom_Placements::get_custom_placements(),
				'endpoint'                      => '/newspack-popups/v1/prompts',
				'post_type'                     => self::NEWSPACK_POPUPS_CPT,
				'is_prompt'                     => self::NEWSPACK_POPUPS_CPT == get_post_type(),
				// Gates the Contextual Prompt inspector on the client.
				'contextual_prompts_enabled'    => $contextual_prompts_enabled,
				// The pattern every Contextual Prompt instance references, which is
				// how the editor recognizes one.
				'contextual_prompts_pattern_id' => $contextual_prompts_enabled ? Newspack_Popups_Contextual_Prompt_Pattern::get_pattern_id() : 0,
				// The edited content's own noun ("post", "page", "listing"…), so
				// prompt UI strings speak the publisher's language.
				'post_type_label'               => self::get_current_post_type_label(),
				// The label as the post type declares it, for headings; recasing
				// the lowercased noun client-side would mis-case some locales.
				'post_type_heading'             => self::get_current_post_type_heading(),
			]
		);

		$blocks_style_path = trailingslashit( $dist_dir ) . 'blocks.css';
		if ( self::build_assets_exist( [ $blocks_style_path ] ) ) {
			\wp_register_style(
				'newspack-popups-blocks',
				plugins_url( '../dist/blocks.css', __FILE__ ),
				[],
				$blocks_asset['version'] ?? filemtime( $blocks_style_path )
			);
			wp_style_add_data( 'newspack-popups-blocks', 'rtl', 'replace' );
			wp_enqueue_style( 'newspack-popups-blocks' );
		}
	}

	/**
	 * Check that generated build assets exist.
	 *
	 * @param string[] $asset_paths Build asset paths.
	 *
	 * @return bool Whether all assets exist.
	 */
	private static function build_assets_exist( $asset_paths ) {
		$missing_asset_paths = array_filter(
			$asset_paths,
			function ( $asset_path ) {
				return ! file_exists( $asset_path );
			}
		);

		if ( empty( $missing_asset_paths ) ) {
			return true;
		}

		$plugin_dir     = trailingslashit( dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) );
		$relative_paths = array_map(
			function ( $asset_path ) use ( $plugin_dir ) {
				return str_replace( $plugin_dir, '', $asset_path );
			},
			$missing_asset_paths
		);

		error_log( sprintf( 'Newspack Popups build assets missing: %s', implode( ', ', $relative_paths ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		return false;
	}

	/**
	 * Load prompt editor UI assets.
	 */
	public static function enqueue_block_editor_assets() {
		if ( ! is_admin() ) {
			return;
		}

		$screen = get_current_screen();

		// Don't enqueue Prompt editor files if we don't have a valid post type or ID (e.g. on the Widget Blocks screen).
		if ( empty( $screen->post_type ) || empty( get_the_ID() ) ) {
			return;
		}

		if ( self::NEWSPACK_POPUPS_CPT !== $screen->post_type ) {
			// It's not a popup CPT.

			$supported_post_types = Newspack_Popups_Model::get_default_popup_post_types();
			if ( in_array( $screen->post_type, $supported_post_types, true ) ) {
				// But it's a supported post type.
				$document_settings_asset_path  = dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/documentSettings.asset.php';
				$document_settings_script_path = dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/documentSettings.js';
				if ( ! self::build_assets_exist( [ $document_settings_asset_path, $document_settings_script_path ] ) ) {
					return;
				}

				$document_settings_asset = require $document_settings_asset_path;
				\wp_enqueue_script(
					'newspack-popups',
					plugins_url( '../dist/documentSettings.js', __FILE__ ),
					$document_settings_asset['dependencies'] ?? [],
					$document_settings_asset['version'] ?? filemtime( $document_settings_script_path ),
					true
				);
				// The script also carries the long-standing "Disable prompts" panel,
				// so only the Contextual Prompt data is gated on the rollout flag.
				if ( self::is_contextual_prompts_enabled() ) {
					$opted_in = Newspack_Popups_Settings::is_ai_copy_assistant_enabled();
					\wp_localize_script(
						'newspack-popups',
						'newspackPopupsContextualPrompt',
						[
							'enabled'            => $opted_in,
							// The pattern instances the panel inserts and updates.
							// Reading the id seeds it, so it is only asked for once
							// the site has opted in.
							'patternId'          => $opted_in ? Newspack_Popups_Contextual_Prompt_Pattern::get_pattern_id() : 0,
							'postTypeLabel'      => self::get_current_post_type_label(),
							'postTypeHeading'    => self::get_current_post_type_heading(),
							// Which condition this post's card renders under, so the
							// editor can say when readers are seeing the control copy.
							'condition'          => $opted_in ? Newspack_Popups_Contextual_Prompt_Render::get_condition( self::get_current_post_id() ) : '',
							'controlSettingsUrl' => admin_url( 'admin.php?page=newspack-audience-campaigns#/contextual-prompts' ),
						]
					);
				}
			}

			return;
		}

		$editor_asset_path  = dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/editor.asset.php';
		$editor_script_path = dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/editor.js';
		if ( ! self::build_assets_exist( [ $editor_asset_path, $editor_script_path ] ) ) {
			return;
		}

		$editor_asset = require $editor_asset_path;
		\wp_enqueue_script(
			'newspack-popups',
			plugins_url( '../dist/editor.js', __FILE__ ),
			$editor_asset['dependencies'] ?? [],
			$editor_asset['version'] ?? filemtime( $editor_script_path ),
			true
		);

		\wp_localize_script(
			'newspack-popups',
			'newspack_popups_data',
			[
				'preview_post'                 => self::preview_post_permalink(),
				'preview_archive'              => self::preview_archive_permalink(),
				'custom_placements'            => Newspack_Popups_Custom_Placements::get_custom_placements(),
				'overlay_placements'           => Newspack_Popups_Model::get_overlay_placements(),
				'is_block_theme'               => Newspack_Popups_Model::is_block_theme(),
				'site_background_available'    => Newspack_Popups_Model::site_background_available(),
				'popup_size_options'           => Newspack_Popups_Model::get_popup_size_options( true ),
				'available_archive_page_types' => Newspack_Popups_Model::get_available_archive_page_types(),
				'taxonomy'                     => self::NEWSPACK_POPUPS_TAXONOMY,
				'is_prompt'                    => self::NEWSPACK_POPUPS_CPT == get_post_type(),
				'segments_taxonomy'            => Newspack_Segments_Model::TAX_SLUG,
				'segments_admin_url'           => admin_url( 'admin.php?page=newspack-audience-campaigns#/segments' ),
				'available_post_types'         => array_values(
					get_post_types(
						[
							'public'       => true,
							'show_in_rest' => true,
							'_builtin'     => false,
						],
						'objects'
					)
				),
				'preview_query_keys'           => self::PREVIEW_QUERY_KEYS,
				'segmentation_enabled'         => self::$segmentation_enabled,
				'ab_testing'                   => Newspack_Popups_AB_Tests::get_editor_data( get_the_ID() ? (int) get_the_ID() : 0 ),
			]
		);
		$editor_style_path = dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/editor.css';
		if ( self::build_assets_exist( [ $editor_style_path ] ) ) {
			\wp_enqueue_style(
				'newspack-popups-editor',
				plugins_url( '../dist/editor.css', __FILE__ ),
				[],
				$editor_asset['version'] ?? filemtime( $editor_style_path )
			);
		}
	}

	/**
	 * Display popup states by the pop-ups.
	 *
	 * @param array   $post_states An array of post display states.
	 * @param WP_Post $post        The current post object.
	 */
	public static function display_post_states( $post_states, $post ) {
		if ( self::NEWSPACK_POPUPS_CPT !== $post->post_type ) {
			return $post_states;
		}
		$post_status_object = get_post_status_object( $post->post_status );
		$is_inline          = get_post_meta( $post->ID, 'placement', true ) == 'inline';

		if ( $is_inline ) {
			$post_states[ $post_status_object->name ] = __( 'Inline', 'newspack-popups' );
		}

		return $post_states;
	}

	/**
	 * Should admin bar be shown.
	 *
	 * @param bool $show Whether to show admin bar.
	 * @return boolean Whether admin bar should be shown.
	 */
	public static function show_admin_bar( $show ) {
		if ( $show ) {
			return ! self::is_preview_request();
		}
		return $show;
	}

	/**
	 * Is it a preview request – a single popup preview or using "view as" feature.
	 *
	 * @return boolean Whether it's a preview request.
	 */
	public static function is_preview_request() {
		$is_customizer_preview = is_customize_preview();
		// Used by the Newspack Plugin's Campaigns Wizard.
		$is_view_as_preview = false != Newspack_Popups_View_As::viewing_as_spec();
		return ! empty( self::previewed_popup_id() ) || ! empty( self::preset_popup_id() ) || $is_view_as_preview || $is_customizer_preview;
	}

	/**
	 * Whether the current user may preview a given prompt.
	 *
	 * Previews render unsaved, request-supplied prompt content, so both halves
	 * matter: the capability, and the id actually naming a prompt. Shared so the
	 * renderer (Newspack_Popups_Model::retrieve_preview_popup) and the front-end
	 * param list (Newspack_Popups_Inserter::preview_param_names) cannot drift apart
	 * — a gate stricter than the renderer would produce a preview whose links go
	 * nowhere, and one looser would leak preview state onto ordinary pages.
	 *
	 * @param int|string $post_id Prompt ID from the request.
	 * @return bool
	 */
	public static function can_preview_popup( $post_id ) {
		return self::is_user_admin() && self::NEWSPACK_POPUPS_CPT === get_post_type( $post_id );
	}

	/**
	 * Get previewed popup id from the URL.
	 *
	 * @return number|null Popup id, if found in the URL
	 */
	public static function previewed_popup_id() {
		// Not using filter_input since it's not playing well with phpunit.
		if ( isset( $_GET[ self::NEWSPACK_POPUP_PREVIEW_QUERY_PARAM ] ) && $_GET[ self::NEWSPACK_POPUP_PREVIEW_QUERY_PARAM ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return sanitize_text_field( $_GET[ self::NEWSPACK_POPUP_PREVIEW_QUERY_PARAM ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		return null;
	}

	/**
	 * Get preset popup slug from the URL.
	 *
	 * @return string|null Popup slug, if found in the URL
	 */
	public static function preset_popup_id() {
		// Param first, so a normal request does not pay for a capability check.
		// Not using filter_input since it's not playing well with phpunit.
		if ( ! isset( $_GET[ self::NEWSPACK_POPUP_PRESET_QUERY_PARAM ] ) || ! $_GET[ self::NEWSPACK_POPUP_PRESET_QUERY_PARAM ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return null;
		}
		// Ignored for everyone else: preview mode suppresses prompts and swaps the
		// reader data store.
		if ( ! self::is_user_admin() ) {
			return null;
		}
		return sanitize_text_field( $_GET[ self::NEWSPACK_POPUP_PRESET_QUERY_PARAM ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Set default fields when Pop-up is created.
	 *
	 * @param int     $post_id ID of post being saved.
	 * @param WP_POST $post The post being saved.
	 * @param bool    $update True if this is an update, false if a newly created post.
	 */
	public static function popup_default_fields( $post_id, $post, $update ) {
		// Set meta only if this is a newly created post.
		if ( $update ) {
			return;
		}
		$type      = isset( $_GET['placement'] ) ? sanitize_text_field( $_GET['placement'] ) : null; //phpcs:ignore
		$segment   = isset( $_GET['segment'] ) ? sanitize_text_field( $_GET['segment'] ) : ''; //phpcs:ignore
		$group     = isset( $_GET['group'] ) ? absint( $_GET['group'] ) : null; //phpcs:ignore
		$frequency    = 'daily';
		$overlay_size = 'medium';

		switch ( $type ) {
			case 'overlay-center':
				$placement = 'center';
				break;
			case 'overlay-top':
				$placement    = 'top';
				$overlay_size = 'full-width';
				break;
			case 'overlay-bottom':
				$placement    = 'bottom';
				$overlay_size = 'full-width';
				break;
			case 'archives':
				$placement = 'archives';
				$frequency = 'always';
				break;
			case 'above-header':
				$placement = 'above_header';
				$frequency = 'always';
				break;
			case 'custom':
				$placement = 'custom1';
				$frequency = 'always';
				break;
			case 'manual':
				$placement = 'manual';
				$frequency = 'always';
				break;
			default:
				$placement = 'inline';
				$frequency = 'always';
				break;
		}

		switch ( $type ) {
			case 'overlay-center':
			case 'overlay-top':
			case 'overlay-bottom':
				$trigger_type = 'time';
				break;
			case 'above-header':
			case 'custom':
			default:
				$trigger_type = 'scroll';
				break;
		}

		update_post_meta( $post_id, 'background_color', '#FFFFFF' );
		update_post_meta( $post_id, 'hide_border', false );
		update_post_meta( $post_id, 'large_border', false );
		update_post_meta( $post_id, 'no_padding', false );
		update_post_meta( $post_id, 'frequency', $frequency );
		update_post_meta( $post_id, 'close_button_background_color', '#00000000' );
		update_post_meta( $post_id, 'enable_close_button_background', false );
		update_post_meta( $post_id, 'overlay_color', '#000000' );
		update_post_meta( $post_id, 'overlay_opacity', 50 );
		update_post_meta( $post_id, 'overlay_size', $overlay_size );
		update_post_meta( $post_id, 'no_overlay_background', false );
		update_post_meta( $post_id, 'placement', $placement );
		update_post_meta( $post_id, 'trigger_type', $trigger_type );
		update_post_meta( $post_id, 'trigger_delay', 3 );
		update_post_meta( $post_id, 'trigger_scroll_progress', 30 );
		update_post_meta( $post_id, 'trigger_blocks_count', 3 );
		update_post_meta( $post_id, 'archive_insertion_posts_count', 0 );
		update_post_meta( $post_id, 'archive_insertion_is_repeating', false );
		update_post_meta( $post_id, 'archive_page_types', Newspack_Popups_Model::get_default_popup_archive_page_types() );
		update_post_meta( $post_id, 'utm_suppression', '' );

		if ( $group ) {
			wp_set_post_terms( $post_id, [ $group ], self::NEWSPACK_POPUPS_TAXONOMY );
		}

		if ( $segment && ! wp_get_post_terms( $post_id, Newspack_Segments_Model::TAX_SLUG ) ) {
			wp_set_post_terms( $post_id, [ $segment ], Newspack_Segments_Model::TAX_SLUG );
		}
	}

	/**
	 * Is the user an admin or editor user?
	 * If so, prompts will be shown to these users while logged in, but analytics
	 * will not be fired for them.
	 *
	 * This also gates the prompt and preset preview paths, which render
	 * request-supplied content, so widening it widens who can reach those.
	 */
	public static function is_user_admin() {
		/**
		 * Filter to allow other plugins to decide which capability should be checked
		 * to determine whether a user's activity should be tracked via Google Analytics.
		 *
		 * Also gates the prompt and preset previews, so widening this widens who can
		 * render request-supplied content through them.
		 *
		 * @param string $capability Capability to check. Default: edit_others_pages.
		 * @return string Filtered capability string.
		 */
		$capability = apply_filters( 'newspack_popups_admin_user_capability', 'edit_others_pages' );
		return is_user_logged_in() && current_user_can( $capability );
	}

	/**
	 * Is the post related to the user account.
	 *
	 * @param WP_Post $post The prompt post object.
	 */
	public static function is_account_related_post( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		return has_shortcode( $post->post_content, 'woocommerce_my_account' );
	}

	/**
	 * Create campaign.
	 *
	 * @param string $name New campaign name.
	 */
	public static function create_campaign( $name ) {
		$term = wp_insert_term( $name, self::NEWSPACK_POPUPS_TAXONOMY );
		if ( is_wp_error( $term ) ) {
			$term = get_term_by( 'name', $name, self::NEWSPACK_POPUPS_TAXONOMY );
		}
		$term = (object) $term;
		return $term->term_id;
	}

	/**
	 * Delete campaign.
	 *
	 * @param int $id Campaign ID.
	 */
	public static function delete_campaign( $id ) {
		wp_delete_term( $id, self::NEWSPACK_POPUPS_TAXONOMY );
	}

	/**
	 * Duplicate campaign.
	 *
	 * @param int    $id Campaign ID.
	 * @param string $name New campaign name.
	 */
	public static function duplicate_campaign( $id, $name ) {
		$term = wp_insert_term( $name, self::NEWSPACK_POPUPS_TAXONOMY );
		if ( is_wp_error( $term ) ) {
			$term = get_term_by( 'name', $name, self::NEWSPACK_POPUPS_TAXONOMY );
		}
		$term = (object) $term;
		$args = [
			'post_type'      => self::NEWSPACK_POPUPS_CPT,
			'posts_per_page' => 100,
			'fields'         => 'ids',
			'post_status'    => [ 'publish', 'pending', 'draft', 'future' ],
			'tax_query'      => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				[
					'taxonomy' => self::NEWSPACK_POPUPS_TAXONOMY,
					'field'    => 'term_id',
					'terms'    => [ $id ],
				],
			],
		];

		$query = new WP_Query( $args );
		foreach ( $query->posts as $id ) {
			wp_set_post_terms( $id, $term->term_id, self::NEWSPACK_POPUPS_TAXONOMY, true );
		}
		return $term->term_id;
	}

	/**
	 * Rename campaign.
	 *
	 * @param int    $id Campaign ID.
	 * @param string $name New campaign name.
	 */
	public static function rename_campaign( $id, $name ) {
		wp_update_term(
			$id,
			self::NEWSPACK_POPUPS_TAXONOMY,
			[
				'name' => $name,
			]
		);
	}

	/**
	 * Archive campaign.
	 *
	 * @param int  $id Campaign ID.
	 * @param bool $status Whether to archive or unarchive (true = archive, false = unarchive).
	 */
	public static function archive_campaign( $id, $status ) {
		update_term_meta( $id, self::NEWSPACK_POPUPS_TAXONOMY_STATUS, $status ? 'archive' : '' );
	}

	/**
	 * Remove the default category from the given post, if it's the only category applied to that post.
	 *
	 * @param int $post_id ID of the post.
	 */
	private static function remove_default_category( $post_id ) {
		$default_category_id = (int) get_option( 'default_category', 0 );
		if ( empty( $default_category_id ) ) {
			return;
		}

		$post_categories = wp_get_post_categories( $post_id );
		if ( 1 === count( $post_categories ) && reset( $post_categories ) === $default_category_id ) {
			wp_remove_object_terms( $post_id, $default_category_id, 'category' );
		}
	}

	/**
	 * Prevent setting the default category when publishing.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param bool   $post Post.
	 */
	public static function prevent_default_category_on_publish( $new_status, $old_status, $post ) {
		if ( self::NEWSPACK_POPUPS_CPT === $post->post_type && 'publish' !== $old_status && 'publish' === $new_status ) {
			self::remove_default_category( $post->ID );
		}
	}

	/**
	 * Stores the activation date of the prompt.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param bool   $post Post.
	 */
	public static function store_activation_dates( $new_status, $old_status, $post ) {
		if ( self::NEWSPACK_POPUPS_CPT !== $post->post_type ) {
			return;
		}
		if ( 'publish' !== $old_status && 'publish' === $new_status ) {
			update_post_meta( $post->ID, 'activation_date', gmdate( 'Y-m-d H:i:s' ) );
		}
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			update_post_meta( $post->ID, 'deactivation_date', gmdate( 'Y-m-d H:i:s' ) );
		}
	}

	/**
	 * Flush the above-header prompt detection cache when a prompt's status changes.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function flush_above_header_cache_on_transition( $new_status, $old_status, $post ) {
		if ( self::NEWSPACK_POPUPS_CPT === $post->post_type ) {
			Newspack_Popups_Model::flush_above_header_cache();
		}
	}

	/**
	 * Flush the above-header prompt detection cache when a prompt is permanently deleted.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 */
	public static function flush_above_header_cache_on_delete( $post_id, $post = null ) {
		$post_type = $post instanceof WP_Post ? $post->post_type : get_post_type( $post_id );
		if ( self::NEWSPACK_POPUPS_CPT === $post_type ) {
			Newspack_Popups_Model::flush_above_header_cache();
		}
	}

	/**
	 * Flush the above-header prompt detection cache when a prompt's placement meta
	 * changes outside of a post save (e.g. a CLI/importer/programmatic meta update).
	 *
	 * Shared handler for added_post_meta / updated_post_meta / deleted_post_meta, whose
	 * second and third arguments are the object ID and meta key in every case. WordPress
	 * offers no post-type-scoped variant of these hooks, so the post type is checked here;
	 * the meta key is compared first to keep that check off the path of unrelated writes.
	 *
	 * @param int|int[] $meta_id   Meta ID (or IDs, for deleted_post_meta). Unused.
	 * @param int       $object_id Post ID the meta belongs to.
	 * @param string    $meta_key  Meta key being changed.
	 */
	public static function flush_above_header_cache_on_meta( $meta_id, $object_id, $meta_key ) {
		if ( 'placement' === $meta_key && self::NEWSPACK_POPUPS_CPT === get_post_type( $object_id ) ) {
			Newspack_Popups_Model::flush_above_header_cache();
		}
	}

	/**
	 * When a category is deleted, any posts that have only that category assigned
	 * are automatically assigned the site's default category (usually "Uncategorized").
	 * We want to prevent this behavior for prompts, as prompts with the default
	 * category will only appear on posts with that category.
	 *
	 * @param int    $deleted_term ID of the term being deleted.
	 * @param string $taxonomy Name of the taxonomy the term belongs to.
	 *
	 * @return int The number of prompts affected by this callback.
	 */
	public static function prevent_default_category_on_term_delete( $deleted_term, $taxonomy ) {
		// We only care about categories.
		if ( 'category' !== $taxonomy ) {
			return;
		}

		$default_category_id = (int) get_option( 'default_category', 0 );
		if ( empty( $default_category_id ) ) {
			return;
		}

		$prompts_with_deleted_category = get_posts(
			[
				'category__in'     => $deleted_term,
				'category__not_in' => $default_category_id, // We don't want to remove the default category if it was intentionally added.
				'fields'           => 'ids',
				'post_status'      => 'any',
				'post_type'        => self::NEWSPACK_POPUPS_CPT,
				'posts_per_page'   => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging -- Prompt CPT; config-scale.
			]
		);

		if ( empty( $prompts_with_deleted_category ) ) {
			return;
		}

		// When the default category is assigned to a prompt and it wasn't previously assigned, remove it.
		add_action(
			'set_object_terms',
			// Use an anonymous function that can read the variables above in its closure.
			function( $post_id, $terms, $tt_ids, $taxonomy ) use ( $default_category_id, $prompts_with_deleted_category ) {
				if (
					self::NEWSPACK_POPUPS_CPT === get_post_type( $post_id ) &&
					in_array( $post_id, $prompts_with_deleted_category, true ) &&
					in_array( $default_category_id, $terms, true ) &&
					'category' === $taxonomy
				) {
					self::remove_default_category( $post_id );
				}
			},
			10,
			4
		);
	}

	/**
	 * Retrieve campaigns.
	 *
	 * @return WP_Term[] An array of WP_Term objects.
	 */
	public static function get_groups() {
		$terms = get_terms( // phpcs:ignore WordPress.WP.DeprecatedParameters.Get_termsParam2Found
			self::NEWSPACK_POPUPS_TAXONOMY,
			[
				'hide_empty' => false,
			]
		);
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return [];
		}

		$groups = array_map(
			function( $group ) {
				$group->status = get_term_meta(
					$group->term_id,
					self::NEWSPACK_POPUPS_TAXONOMY_STATUS,
					true
				);
				return $group;
			},
			$terms
		);
		return $groups;
	}

	/**
	 * Generate the duplicated post title base.
	 *
	 * @param string $original_title Original post title.
	 * @param string $parent_title Post to duplicate title.
	 * @return string
	 */
	private static function get_duplicated_post_base_title( $original_title, $parent_title ) {
		/* translators: %s: Duplicate prompt title */
		$original_base_title = sprintf( __( '%s copy', 'newspack-popups' ), $original_title );

		// Prepend ` copy` only if it's not already on the post title.
		return preg_match( '/^' . preg_quote( $original_base_title, '/' ) . '\s*\d*$/', $parent_title )
		? $original_base_title
		/* translators: %s: Duplicate prompt title */
		: sprintf( __( '%s copy', 'newspack-popups' ), $parent_title );
	}

	/**
	 * Get a default title for duplicated prompts.
	 *
	 * @param int $original_id The ID of the original prompt.
	 * @param int $parent_id The ID of the prompt being duplicated.
	 * @return string The title for the duplicated prompt.
	 */
	public static function get_duplicate_title( $original_id, $parent_id ) {
		$original_title  = get_the_title( $original_id );
		$duplicate_title = self::get_duplicated_post_base_title( $original_title, get_the_title( $parent_id ) );

		$duplicated_posts = new \WP_Query(
			[
				'post_status' => [ 'publish', 'draft', 'pending', 'future' ],
				'post_type'   => self::NEWSPACK_POPUPS_CPT,
				'meta_key'    => 'duplicate_of', // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'  => $original_id,
			]
		);

		$duplicated_posts_with_same_title = array_filter(
			$duplicated_posts->get_posts(),
			function( $prompt ) use ( $original_title ) {
				/* translators: %s: Duplicate prompt title */
				$original_prompt_title = sprintf( __( '%s copy', 'newspack-popups' ), $original_title );
				// Filter duplicated posts with a duplicate count postponed to the same title.
				return preg_match( '/^' . preg_quote( $original_prompt_title, '/' ) . '\s*\d*$/', $prompt->post_title );
			}
		);

		$duplicate_count = count( $duplicated_posts_with_same_title );

		// Append iterator to title if there are already copies.
		if ( 0 < $duplicate_count ) {
			$duplicate_title .= ' ' . strval( $duplicate_count + 1 );
		}

		return $duplicate_title;
	}

	/**
	 * Duplicate a prompt. Duplicates are created with all the same content and options
	 * as the source prompt, but are always set to draft status at first.
	 *
	 * @param int    $id Prompt ID to duplicate.
	 * @param string $title Title to give to the duplicate, unslashed.
	 * @return int|boolean|WP_Error The copy's post ID, false if the ID to copy isn't a valid prompt, or WP_Error if the operation failed.
	 */
	public static function duplicate_popup( $id, $title = '' ) {
		$old_popup    = get_post( $id );
		$new_popup_id = false;

		if ( is_a( $old_popup, 'WP_Post' ) && self::NEWSPACK_POPUPS_CPT === $old_popup->post_type ) {
			$duplicate_of        = get_post_meta( $id, 'duplicate_of', true );
			$original_id         = 0 < $duplicate_of ? $duplicate_of : $id; // If the post we're duplicating is itself a copy, inherit the 'duplicate_of' value. Otherwise, set the value to the post we're duplicating.
			$original_title_base = self::get_duplicated_post_base_title( get_the_title( $original_id ), $title );
			$new_popup           = [
				'post_type'     => self::NEWSPACK_POPUPS_CPT,
				'post_status'   => 'draft',
				'post_title'    => ! empty( $title ) ? $title : self::get_duplicate_title( $duplicate_of, $id ),
				'post_author'   => $old_popup->post_author,
				'post_content'  => $old_popup->post_content,
				'post_excerpt'  => $old_popup->post_excerpt,
				'post_category' => wp_get_post_categories( $id, [ 'fields' => 'ids' ] ),
				'tags_input'    => wp_get_post_tags( $id, [ 'fields' => 'ids' ] ),
				'meta_input'    => [
					// A campaign is set as the origin of another one, if the later have the same title with the count of occurences suffixed (e.g. my prompt 3).
					'duplicate_of' => empty( $title ) || preg_match( '/^' . preg_quote( $original_title_base, '/' ) . '\s*\d*$/', $title )
									? $original_id : 0,
				],
			];

			// Create the copy. wp_insert_post() and update_post_meta() unslash what they
			// are given, and these values arrive unslashed (read from the database, or the
			// caller's title), so without wp_slash() the copy loses every backslash (block
			// attributes store quotes and angle brackets as \u0022, \u003c and so on).
			$new_popup_id = wp_insert_post( wp_slash( $new_popup ) );

			// Apply campaign taxonomy.
			$old_campaigns = wp_get_post_terms(
				$id,
				self::NEWSPACK_POPUPS_TAXONOMY,
				[ 'fields' => 'ids' ]
			);
			wp_set_post_terms( $new_popup_id, $old_campaigns, self::NEWSPACK_POPUPS_TAXONOMY );

			// Apply segment terms.
			$old_segments = wp_get_post_terms(
				$id,
				Newspack_Segments_Model::TAX_SLUG,
				[ 'fields' => 'ids' ]
			);
			wp_set_post_terms( $new_popup_id, $old_segments, Newspack_Segments_Model::TAX_SLUG );

			// Set prompt options to match old prompt.
			$old_popup_options = Newspack_Popups_Model::get_popup_options( $id );
			foreach ( $old_popup_options as $key => $value ) {
				update_post_meta( $new_popup_id, $key, wp_slash( $value ) );
			}
		}

		return $new_popup_id;
	}

	/**
	 * Disable prompts by default if the given post ID is a protected page,
	 * e.g. My Account, Donate, Privacy Policy, etc. other than the homepage or blog page.
	 * Protected pages are defined in the \Newspack\Patches class.
	 */
	public static function disable_prompts_for_protected_pages() {
		if ( class_exists( '\Newspack\Patches' ) ) {
			$protected_page_ids = \Newspack\Patches::get_protected_page_ids();
			$front_page_id      = intval( get_option( 'page_on_front', -1 ) );
			$blog_posts_id      = intval( get_option( 'page_for_posts', -1 ) );
			foreach ( $protected_page_ids as $page_id ) {
				if (
					$page_id !== $front_page_id &&
					$page_id !== $blog_posts_id &&
					! in_array( 'newspack_popups_has_disabled_popups', array_keys( get_post_meta( $page_id ) ), true )
				) {
					update_post_meta( $page_id, 'newspack_popups_has_disabled_popups', true );
				}
			}
		}
	}

	/**
	 * If the current session is a preview, ensure that reader data does not persist past the session.
	 */
	public static function maybe_create_temp_reader_session() {
		$is_preview = self::is_preview_request();
		if ( ! $is_preview ) {
			return;
		}

		// For one-off previews, just generate a random number.
		$session_id = \wp_rand( 0, 9999 );

		// If a view_as session, parse the spec for an ID that can be passed between pageviews in the session.
		$view_as_spec = Newspack_Popups_View_As::parse_view_as();
		if ( ! empty( $view_as_spec['session_id'] ) ) {
			$session_id = $view_as_spec['session_id'];
		}

		// Tell the reader store to use sessionStorage instead of localStorage, and tie the reader prefix to the session.
		\add_filter( 'newspack_reader_data_store_is_temp_session', '__return_true' );
		\add_filter(
			'newspack_reader_data_store_prefix',
			function() use ( $session_id ) {
				return sprintf( 'np_temp_session_%d_', $session_id );
			}
		);
	}
}
Newspack_Popups::instance();
