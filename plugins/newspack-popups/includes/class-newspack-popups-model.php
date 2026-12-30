<?php
/**
 * Newspack Popups Model
 *
 * @package Newspack
 */

defined( 'ABSPATH' ) || exit;

/**
 * API endpoints
 */
final class Newspack_Popups_Model {
	/**
	 * APCA luminance below which a close button fill counts as near-black, see close_button_state_colors(). The value keeps the neutral cut between #262626 and #282828, matching the previous cut rather than any APCA guidance.
	 *
	 * @var float
	 */
	const CLOSE_BUTTON_LIGHTEN_LUMINANCE = 0.0125;

	/**
	 * The shares of the fill kept on hover and press, matching newspack-ui and the block theme.
	 *
	 * @var float[]
	 */
	const CLOSE_BUTTON_SHARES = [ 0.85, 0.75 ];

	/**
	 * The least a near-black fill lightens on hover and press: what pure black would get, as shares of black kept.
	 *
	 * @var float[]
	 */
	const CLOSE_BUTTON_LIGHTEN_FLOORS = [ 0.75, 0.6 ];

	/**
	 * Transient key caching whether the site has any published above-header prompts.
	 *
	 * @var string
	 */
	const HAS_ABOVE_HEADER_TRANSIENT = 'newspack_popups_has_above_header';

	/**
	 * Request-level memo of has_published_above_header_prompts(). Null when unresolved.
	 *
	 * @var bool|null
	 */
	private static $has_above_header_memo = null;

	/**
	 * Whether has_published_above_header_prompts() is mid-resolution, to catch a nested
	 * read triggered from within its own query.
	 *
	 * @var bool
	 */
	private static $is_resolving_above_header = false;

	/**
	 * Possible placements of overlay popups.
	 *
	 * @var array
	 */
	protected static $overlay_placements = [ 'top', 'bottom', 'center', 'bottom_right', 'bottom_left', 'top_right', 'top_left', 'center_right', 'center_left' ];

	/**
	 * Possible placements of inline popups.
	 *
	 * @var array
	 */
	protected static $inline_placements = [ 'inline', 'above_header', 'archives' ];

	/**
	 * List of hooks that can be used to insert hidden inputs in forms that will be rendered inside a popup.
	 *
	 * @var array
	 */
	protected static $form_hooks = [
		'newspack_registration_before_form_fields',
		'newspack_newsletters_subscribe_block_before_form_fields',
		'newspack_blocks_donate_before_form_fields',
		'newspack_blocks_checkout_button_hidden_fields',
	];

	/**
	 * Attribute to temporarily hold the current popup ID and use it in the form_hooks.
	 *
	 * @var ?int
	 */
	protected static $form_hooks_popup_id;

	/**
	 * The current popup.
	 *
	 * @var array|null
	 */
	protected static $current_popup = null;

	/**
	 * Override for block theme detection (used in tests).
	 *
	 * @var boolean|null
	 */
	protected static $block_theme_override = null;

	/**
	 * Retrieve all Popups (first 100).
	 *
	 * @param  boolean $include_unpublished Whether to include unpublished posts.
	 * @param  boolean $include_trash Whether to include trashed posts.
	 * @return array Array of Popup objects.
	 */
	public static function retrieve_popups( $include_unpublished = false, $include_trash = false ) {
		$args = [
			'post_type'      => Newspack_Popups::NEWSPACK_POPUPS_CPT,
			'post_status'    => $include_unpublished ? [ 'draft', 'pending', 'future', 'publish' ] : [ 'publish' ],
			'posts_per_page' => 1000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page
		];
		if ( $include_trash ) {
			$args['post_status'][] = 'trash';
		}

		$popups = self::retrieve_popups_with_query( new WP_Query( $args ), true );
		return $popups;
	}

	/**
	 * Retrieve all active popups.
	 */
	public static function retrieve_active_popups() {
		return self::retrieve_popups_with_query(
			new WP_Query(
				[
					'post_type'      => Newspack_Popups::NEWSPACK_POPUPS_CPT,
					'post_status'    => 'publish',
					'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging -- Prompt CPT; accepted cost. Unlike retrieve_popups() above this is frontend-reachable, so a cap would change which prompts render and is left to a follow-up.
				]
			),
			true
		);
	}

	/**
	 * Set terms for a Popup.
	 *
	 * @param integer $id ID of Popup.
	 * @param array   $terms Array of term objects or IDs to be set.
	 * @param string  $taxonomy Taxonomy slug.
	 */
	public static function set_popup_terms( $id, $terms, $taxonomy ) {
		$popup = self::retrieve_popup_by_id( $id, false, true );
		if ( ! $popup ) {
			return new \WP_Error(
				'newspack_popups_popup_doesnt_exist',
				esc_html__( 'The prompt specified does not exist.', 'newspack-popups' ),
				[
					'status' => 400,
					'level'  => 'fatal',
				]
			);
		}
		if ( ! in_array( $taxonomy, [ 'category', 'post_tag', Newspack_Popups::NEWSPACK_POPUPS_TAXONOMY, Newspack_Segments_Model::TAX_SLUG ] ) ) {
			return new \WP_Error(
				'newspack_popups_invalid_taxonomy',
				esc_html__( 'Invalid taxonomy.', 'newspack-popups' ),
				[
					'status' => 400,
					'level'  => 'fatal',
				]
			);
		}
		$term_ids = array_map(
			function( $term ) use ( $taxonomy ) {
				if ( is_int( $term ) ) {
					$term       = get_term_by( 'id', $term, $taxonomy, ARRAY_A );
					$term['id'] = $term['term_id'];
				}
				return $term['id'];
			},
			$terms
		);
		return wp_set_post_terms( $id, $term_ids, $taxonomy );
	}

	/**
	 * Set options for a Popup. Can be used by other plugins to set popup's options.
	 *
	 * @param integer $id ID of Popup.
	 * @param array   $options Array of options to update.
	 */
	public static function set_popup_options( $id, $options ) {
		$popup = self::retrieve_popup_by_id( $id, false, true );
		if ( ! $popup ) {
			return new \WP_Error(
				'newspack_popups_popup_doesnt_exist',
				esc_html__( 'The prompt specified does not exist.', 'newspack-popups' ),
				[
					'status' => 400,
					'level'  => 'fatal',
				]
			);
		}
		// Ahead of the loop, which writes each option as it goes, so a refused move
		// leaves every option as it was.
		$placement_error = Newspack_Popups_AB_Tests::get_placement_change_error( $id, array_intersect_key( $options, array_flip( [ 'placement', 'manual_only' ] ) ) );
		if ( $placement_error ) {
			// The wizard renders error messages as HTML. The editor shows the same
			// message as text, so the shared helper leaves it unescaped.
			return new \WP_Error( $placement_error->get_error_code(), esc_html( $placement_error->get_error_message() ), $placement_error->get_error_data() );
		}
		foreach ( $options as $key => $value ) {
			// A test's setup is written only by the A/B routes and the editor's
			// REST save, which enforce its locks; this shared save never writes it.
			// The default branch below writes any unknown key, so the keys are
			// skipped here, for prompts in a test and out of one.
			if ( in_array( $key, Newspack_Popups_AB_Tests::META_KEYS, true ) || Newspack_Popups_AB_Tests::META_REVISION === $key ) {
				continue;
			}
			switch ( $key ) {
				case 'frequency':
					if ( ! in_array( $value, [ 'once', 'weekly', 'daily', 'always', 'custom' ] ) ) {
						return new \WP_Error(
							'newspack_popups_invalid_option_value',
							esc_html__( 'Invalid frequency value.', 'newspack-popups' ),
							[
								'status' => 400,
								'level'  => 'fatal',
							]
						);
					}
					update_post_meta( $id, $key, $value );
					break;
				case 'placement':
					$valid_placements = array_merge(
						self::$overlay_placements,
						self::$inline_placements,
						Newspack_Popups_Custom_Placements::get_custom_placement_values(),
						[ 'manual' ]
					);
					if ( ! in_array( $value, $valid_placements ) ) {
						return new \WP_Error(
							'newspack_popups_invalid_option_value',
							esc_html__( 'Invalid placement value.', 'newspack-popups' ),
							[
								'status' => 400,
								'level'  => 'fatal',
							]
						);
					}
					update_post_meta( $id, $key, $value );
					break;
				case 'manual_only':
				case 'show_on_gated_views':
					update_post_meta( $id, $key, wp_validate_boolean( $value ) );
					break;
				case 'post_types':
				case 'archive_page_types':
				case 'excluded_categories':
				case 'excluded_tags':
					update_post_meta( $id, $key, $value );
					break;
				default:
					update_post_meta( $id, $key, esc_attr( $value ) );
			}
		}
	}

	/**
	 * Retrieve prompts by placement. If $placement is not given, get only prompts eligible to be
	 * programmatically inserted (not shortcoded, custom placement, or manual-only).
	 *
	 * @param  boolean     $include_unpublished Whether to include unpublished prompts.
	 * @param  int|boolean $campaign_id Campaign term ID, or false to ignore campaign.
	 * @param  array|null  $placements If given, find prompts matching these exact placements.
	 * @return array Eligible popup objects.
	 */
	public static function retrieve_eligible_popups( $include_unpublished = false, $campaign_id = false, $placements = null ) {
		$valid_placements = is_array( $placements ) ? $placements : array_merge(
			self::$overlay_placements,
			self::$inline_placements
		);
		$args             = [
			'post_type'      => Newspack_Popups::NEWSPACK_POPUPS_CPT,
			'post_status'    => $include_unpublished ? [ 'draft', 'pending', 'future', 'publish' ] : 'publish',
			'posts_per_page' => 100,
			'meta_key'       => 'placement',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'     => $valid_placements,
			'meta_compare'   => 'IN',
		];

		// If previewing specific campaign.
		if ( ! empty( $campaign_id ) ) {
			$tax_query = [ 'taxonomy' => Newspack_Popups::NEWSPACK_POPUPS_TAXONOMY ];

			if ( -1 === (int) $campaign_id ) {
				$tax_query['operator'] = 'NOT EXISTS';
			} else {
				$tax_query['field'] = 'term_id';
				$tax_query['terms'] = [ $campaign_id ];
			}

			$args['tax_query'] = [ $tax_query ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}

		$popups = self::retrieve_popups_with_query( new WP_Query( $args ) );
		if ( is_array( $placements ) ) {
			return $popups;
		}
		return array_values(
			array_filter(
				$popups,
				function( $popup ) {
					return ! self::is_manual_only( $popup );
				}
			)
		);
	}

	/**
	 * Get an array of options from abbreviated query parameters.
	 *
	 * @return array Array of options.
	 */
	public static function get_preview_query_options() {
		$options_filters = [
			'background_color'               => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'hide_border'                    => FILTER_VALIDATE_BOOLEAN,
			'large_border'                   => FILTER_VALIDATE_BOOLEAN,
			'no_padding'                     => FILTER_VALIDATE_BOOLEAN,
			'frequency'                      => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'frequency_max'                  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'frequency_start'                => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'frequency_between'              => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'frequency_reset'                => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'close_button_background_color'  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'enable_close_button_background' => FILTER_VALIDATE_BOOLEAN,
			'overlay_color'                  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'overlay_opacity'                => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'overlay_size'                   => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'no_overlay_background'          => FILTER_VALIDATE_BOOLEAN,
			'placement'                      => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'trigger_type'                   => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'trigger_delay'                  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'trigger_scroll_progress'        => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'trigger_blocks_count'           => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'archive_insertion_posts_count'  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'archive_insertion_is_repeating' => FILTER_VALIDATE_BOOLEAN,
			'utm_suppression'                => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'additional_classes'             => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			'show_on_gated_views'            => FILTER_VALIDATE_BOOLEAN,
		];

		$options = [];
		foreach ( $options_filters as $option => $filter ) {
			$options[ $option ] = filter_input( INPUT_GET, Newspack_Popups::PREVIEW_QUERY_KEYS[ $option ], $filter );
		}

		return $options;
	}

	/**
	 * Retrieve popup preview CPT post, for users who can manage prompts.
	 *
	 * Previews render unsaved prompt content, so access is restricted to users who can
	 * manage prompts and to the prompts CPT.
	 *
	 * @param int|string $post_id Post id. Often a query-parameter string.
	 * @return array|null Popup object array, or null if the current user cannot manage prompts,
	 *                    the post is not a prompt, or the id does not resolve to a post.
	 */
	public static function retrieve_preview_popup( $post_id ) {
		if ( ! Newspack_Popups::can_preview_popup( $post_id ) ) {
			return null;
		}
		// The editor's autosave only holds the freshest content while there are
		// unsaved changes. After a full save it can be OLDER than the saved post
		// (Gutenberg's autosave() no-ops on a clean post), so prefer it only when
		// it is actually newer than the saved post — otherwise a block removed
		// before the last save would linger in the preview (NPPM-2940).
		$saved       = get_post( $post_id );
		$autosave    = wp_get_post_autosave( $post_id );
		$post_object = $saved;
		if ( $autosave && ( ! $saved || strtotime( $autosave->post_modified_gmt ) > strtotime( $saved->post_modified_gmt ) ) ) {
			$post_object = $autosave;
		}
		if ( ! $post_object ) {
			return null;
		}
		// Setting proper id for correct API calls.
		$post_object->ID = $post_id;

		return self::create_popup_object( $post_object, false, self::get_preview_query_options() );
	}

	/**
	 * Retrieve popup CPT post by ID.
	 *
	 * The query for prompts relies on the dynamic default value of the post_status parameter.
	 * In admin context, it will include the drafts, and in non-admin context it will only return published posts.
	 *
	 * @param string $post_id Post id.
	 * @param bool   $use_default_status_query Whether to rely on the default behavior of the post_status parameter. If false, only published posts will be returned.
	 * @param bool   $include_unpublished Whether to include unpublished prompts. $use_default_status_query must be false.
	 * @return object Popup object.
	 */
	public static function retrieve_popup_by_id( $post_id, $use_default_status_query = false, $include_unpublished = false ) {
		$args = [
			'post_type'      => Newspack_Popups::NEWSPACK_POPUPS_CPT,
			'posts_per_page' => 1,
			'p'              => $post_id,
		];

		if ( false === $use_default_status_query ) {
			$args['post_status'] = $include_unpublished ? [ 'draft', 'pending', 'future', 'publish' ] : 'publish';
		}

		$popups = self::retrieve_popups_with_query( new WP_Query( $args ) );
		return count( $popups ) > 0 ? $popups[0] : null;
	}

	/**
	 * Retrieve popup CPT posts.
	 *
	 * @param WP_Query $query The query to use.
	 * @param boolean  $include_taxonomies If true, returned objects will include assigned categories and tags.
	 * @return array Popup objects array
	 */
	protected static function retrieve_popups_with_query( WP_Query $query, $include_taxonomies = false ) {
		$popups = [];
		if ( $query->have_posts() ) {
			foreach ( $query->posts as $popup_post ) {
				if ( Newspack_Popups::NEWSPACK_POPUPS_CPT === $popup_post->post_type ) {
					$popup = self::create_popup_object(
						$popup_post,
						$include_taxonomies
					);
					$popup = self::deprecate_test_never_manual( $popup, 'publish' === $query->get( 'post_status', null ) );

					if ( $popup ) {
						$popups[] = $popup;
					}
				}
			}
		}
		return $popups;
	}

	/**
	 * Deprecate Test Mode and Never/Manual frequencies.
	 *
	 * @param object $popup The popup.
	 * @param bool   $published_only Whether the result must be a published post.
	 * @return object|null Popup object or null.
	 */
	protected static function deprecate_test_never_manual( $popup, $published_only ) {
		$frequency = $popup['options']['frequency'];
		$placement = $popup['options']['placement'];
		if ( in_array( $frequency, [ 'never', 'test', 'manual' ] ) ) {
			if ( in_array( $placement, [ 'inline', 'above_header' ] ) ) {
				$popup['options']['frequency'] = 'always';
			} else {
				$popup['options']['frequency'] = 'daily';
			}
			update_post_meta( $popup['id'], 'frequency', $popup['options']['frequency'] );

			$post = get_post( $popup['id'] );

			// Update 'manual' prompts to a default custom placement.
			if ( 'manual' === $frequency ) {
				$popup['options']['placement'] = 'custom1';
				update_post_meta( $popup['id'], 'placement', $popup['options']['placement'] );
			}

			// Set 'never' and 'test' prompts to draft status.
			if ( in_array( $frequency, [ 'never', 'test' ] ) ) {
				$popup['status']   = 'draft';
				$post->post_status = 'draft';
			}

			wp_update_post( $post );

			if ( $published_only && 'publish' !== $popup['status'] ) {
				$popup = null;
			}
		}
		return $popup;
	}

	/**
	 * Gets the popup's segments.
	 *
	 * @param int $id ID of the prompt.
	 * @return array Array of segments.
	 */
	public static function get_popup_segments( $id ) {
		$segments = get_the_terms( $id, Newspack_Segments_Model::TAX_SLUG );
		return $segments ? $segments : [];
	}

	/**
	 * Get options for the given prompt, with defaults.
	 *
	 * @param int         $id ID of the prompt.
	 * @param object|null $options Popup options to use instead of the options retrieved from the post. Used for popup previews.
	 * @return object Array of prompt options.
	 */
	public static function get_popup_options( $id, $options = null ) {
		$post_options = isset( $options ) ? $options : [
			'background_color'               => get_post_meta( $id, 'background_color', true ),
			'hide_border'                    => get_post_meta( $id, 'hide_border', true ),
			'large_border'                   => get_post_meta( $id, 'large_border', true ),
			'no_padding'                     => get_post_meta( $id, 'no_padding', true ),
			'frequency'                      => get_post_meta( $id, 'frequency', true ),
			'frequency_max'                  => get_post_meta( $id, 'frequency_max', true ),
			'frequency_start'                => get_post_meta( $id, 'frequency_start', true ),
			'frequency_between'              => get_post_meta( $id, 'frequency_between', true ),
			'frequency_reset'                => get_post_meta( $id, 'frequency_reset', true ),
			'close_button_background_color'  => get_post_meta( $id, 'close_button_background_color', true ),
			'enable_close_button_background' => get_post_meta( $id, 'enable_close_button_background', true ),
			'overlay_color'                  => get_post_meta( $id, 'overlay_color', true ),
			'overlay_opacity'                => get_post_meta( $id, 'overlay_opacity', true ),
			'overlay_size'                   => get_post_meta( $id, 'overlay_size', true ),
			'no_overlay_background'          => get_post_meta( $id, 'no_overlay_background', true ),
			'manual_only'                    => get_post_meta( $id, 'manual_only', true ),
			'show_on_gated_views'            => get_post_meta( $id, 'show_on_gated_views', true ),
			'placement'                      => get_post_meta( $id, 'placement', true ),
			'trigger_type'                   => get_post_meta( $id, 'trigger_type', true ),
			'trigger_delay'                  => get_post_meta( $id, 'trigger_delay', true ),
			'trigger_scroll_progress'        => get_post_meta( $id, 'trigger_scroll_progress', true ),
			'trigger_blocks_count'           => get_post_meta( $id, 'trigger_blocks_count', true ),
			'archive_insertion_posts_count'  => get_post_meta( $id, 'archive_insertion_posts_count', true ),
			'archive_insertion_is_repeating' => get_post_meta( $id, 'archive_insertion_is_repeating', true ),
			'utm_suppression'                => get_post_meta( $id, 'utm_suppression', true ),
			'post_types'                     => get_post_meta( $id, 'post_types', true ),
			'archive_page_types'             => get_post_meta( $id, 'archive_page_types', true ),
			'additional_classes'             => get_post_meta( $id, 'additional_classes', true ),
			'excluded_categories'            => get_post_meta( $id, 'excluded_categories', true ),
			'excluded_tags'                  => get_post_meta( $id, 'excluded_tags', true ),
		];

		// Remove empty options, except for those whose value might actually be 0.
		$filtered_options = array_filter(
			$post_options,
			function( $value, $key ) {
				if ( 'overlay_opacity' === $key ) {
					return true;
				}

				return ! empty( $value );
			},
			ARRAY_FILTER_USE_BOTH
		);

		$popup_options = wp_parse_args(
			$filtered_options,
			[
				'background_color'               => '#FFFFFF',
				'hide_border'                    => false,
				'large_border'                   => false,
				'no_padding'                     => false,
				'frequency'                      => 'always',
				'frequency_max'                  => 0,
				'frequency_start'                => 0,
				'frequency_between'              => 0,
				'frequency_reset'                => 'month',
				'close_button_background_color'  => '#00000000',
				'enable_close_button_background' => false,
				'overlay_color'                  => '#000000',
				'overlay_opacity'                => 50,
				'overlay_size'                   => 'medium',
				'no_overlay_background'          => false,
				'manual_only'                    => false,
				'show_on_gated_views'            => false,
				'placement'                      => 'inline',
				'trigger_type'                   => 'time',
				'trigger_delay'                  => 0,
				'trigger_scroll_progress'        => 0,
				'trigger_blocks_count'           => 0,
				'archive_insertion_posts_count'  => 1,
				'archive_insertion_is_repeating' => false,
				'utm_suppression'                => null,
				'post_types'                     => self::get_default_popup_post_types(),
				'archive_page_types'             => self::get_archive_page_types_meta_default(),
				'additional_classes'             => '',
				'excluded_categories'            => [],
				'excluded_tags'                  => [],
			]
		);

		// A gate replaces the content these placements belong to. The editor shows the
		// option as off for them, but keeps the saved value in case the placement changes back.
		if ( in_array( $popup_options['placement'], [ 'inline', 'archives' ], true ) ) {
			$popup_options['show_on_gated_views'] = false;
		}

		return $popup_options;
	}

	/**
	 * Get popups placements.
	 *
	 * @return array Array of popup placements.
	 */
	public static function get_overlay_placements() {
		return self::$overlay_placements;
	}

	/**
	 * Generates the possible sizes for a popup.
	 *
	 * The extra large sizes are offered on block themes only, and are flagged
	 * with `block_theme_only`. Saved values still validate on classic themes,
	 * which render them like Large.
	 *
	 * @param bool $include_all Whether to include the block-theme-only sizes on any theme.
	 *
	 * @return array popup possible sizes
	 */
	public static function get_popup_size_options( $include_all = false ) {
		$sizes = [
			[
				'value' => 'x-small',
				'label' => __( 'Extra Small', 'newspack-popups' ),
			],
			[
				'value' => 'small',
				'label' => __( 'Small', 'newspack-popups' ),
			],
			[
				'value' => 'medium',
				'label' => __( 'Medium', 'newspack-popups' ),
			],
			[
				'value' => 'large',
				'label' => __( 'Large', 'newspack-popups' ),
			],
		];
		if ( $include_all || self::is_block_theme() ) {
			$sizes[] = [
				'value'            => 'x-large',
				'label'            => __( 'Extra Large', 'newspack-popups' ),
				'block_theme_only' => true,
			];
			$sizes[] = [
				'value'            => 'xx-large',
				'label'            => __( 'Extra Extra Large', 'newspack-popups' ),
				'block_theme_only' => true,
			];
		}
		$sizes[] = [
			'value' => 'full-width',
			'label' => __( 'Full-Width', 'newspack-popups' ),
		];

		/**
		 * Filters the list of possible popup sizes.
		 *
		 * @param array $sizes Array of possible popup sizes.
		 *     $params = [
		 *          'value'            => (string) size value.
		 *          'label'            => (string) size label to be displayed.
		 *          'block_theme_only' => (bool) Optional. Whether the size is offered on block themes only.
		 *     ]
		 * @param bool  $include_all Whether the block-theme-only sizes were included on any theme.
		 */
		return apply_filters(
			'newspack_popups_size_options',
			$sizes,
			$include_all
		);
	}

	/**
	 * Get available archive page types where to display prompts
	 */
	public static function get_available_archive_page_types() {
		return [
			[
				'name'  => 'category',
				/* translators: archive page */
				'label' => __( 'Categories', 'newspack-popups' ),
			],
			[
				'name'  => 'tag',
				/* translators: archive page */
				'label' => __( 'Tags', 'newspack-popups' ),
			],
			[
				'name'  => 'author',
				/* translators: archive page */
				'label' => __( 'Authors', 'newspack-popups' ),
			],
			[
				'name'  => 'date',
				/* translators: archive page */
				'label' => __( 'Date', 'newspack-popups' ),
			],
			[
				'name'  => 'post-type',
				/* translators: archive page */
				'label' => __( 'Custom Post Types', 'newspack-popups' ),
			],
			[
				'name'  => 'taxonomy',
				/* translators: archive page */
				'label' => __( 'Taxonomies', 'newspack-popups' ),
			],
			[
				'name'  => 'home',
				/* translators: the "Posts page" configured under Settings > Reading when a static front page is set. */
				'label' => __( 'Posts Page', 'newspack-popups' ),
			],
		];
	}

	/**
	 * Get the globally supported post types.
	 */
	public static function get_globally_supported_post_types() {
		return apply_filters(
			'newspack_campaigns_post_types_for_campaigns',
			self::get_default_popup_post_types()
		);
	}

	/**
	 * Get the supported archive page types.
	 */
	public static function get_supported_archive_page_types() {
		return apply_filters(
			'newspack_campaigns_archive_page_types_for_campaigns',
			self::get_default_popup_archive_page_types()
		);
	}

	/**
	 * Get the default supported post types.
	 */
	public static function get_default_popup_post_types() {
		// Any custom post type that is both public and has a post type archive.
		$public_post_types = array_values(
			get_post_types(
				[
					'has_archive' => true,
					'public'      => true,
				]
			)
		);

		// Default 'post' and 'page' post types actually have 'is_archive' => false, but we still want them.
		$public_post_types = array_merge( [ 'post', 'page' ], $public_post_types );

		return apply_filters(
			'newspack_campaigns_default_supported_post_types',
			$public_post_types
		);
	}

	/**
	 * Get the default supported archive page types.
	 */
	public static function get_default_popup_archive_page_types() {
		return [ 'home', 'category', 'tag', 'author', 'date', 'post-type', 'taxonomy' ];
	}

	/**
	 * Default value for the `archive_page_types` meta when a prompt has no
	 * stored value.
	 *
	 * Returns the full default set minus opt-in additions (like 'home') so that
	 * prompts created before a new page type was introduced keep their
	 * pre-existing behavior — adding a new page type should never retroactively
	 * widen where existing prompts render.
	 *
	 * Two call sites must stay in sync; both should keep calling this method
	 * rather than inlining a value:
	 *   - The `default` for the `archive_page_types` register_meta() call in
	 *     Newspack_Popups::register_meta() (class-newspack-popups.php).
	 *   - The wp_parse_args fallback in self::create_popup_options() above.
	 */
	public static function get_archive_page_types_meta_default() {
		return array_values( array_diff( self::get_default_popup_archive_page_types(), [ 'home' ] ) );
	}

	/**
	 * Create the popup object.
	 *
	 * @param WP_Post $campaign_post The prompt post object.
	 * @param boolean $include_taxonomies If true, returned objects will include assigned categories and tags.
	 * @param object  $options Popup options to use instead of the options retrieved from the post. Used for popup previews.
	 * @return object Popup object
	 */
	public static function create_popup_object( $campaign_post, $include_taxonomies = false, $options = null ) {
		$id                    = $campaign_post->ID;
		$campaign_post_options = self::get_popup_options( $id, $options );
		$popup                 = [
			'id'      => $id,
			'status'  => 'inherit' === $campaign_post->post_status ? 'preview' : $campaign_post->post_status,
			'title'   => $campaign_post->post_title,
			'content' => $campaign_post->post_content,
			'options' => $campaign_post_options,
		];

		$popup['segments'] = self::get_popup_segments( $id );

		if ( $include_taxonomies ) {
			$popup['categories']      = get_the_category( $id );
			$popup['tags']            = get_the_tags( $id );
			$popup['campaign_groups'] = get_the_terms( $id, Newspack_Popups::NEWSPACK_POPUPS_TAXONOMY );

			$all_taxonomies = self::get_custom_taxonomies();

			foreach ( $all_taxonomies as $custom_taxonomy ) {
				$popup[ $custom_taxonomy ] = get_the_terms( $id, $custom_taxonomy );
			}
		}

		$duplicate_of = get_post_meta( $id, 'duplicate_of', true );

		if ( $duplicate_of ) {
			$popup['duplicate_of'] = $duplicate_of;
		}

		$ab_fields = Newspack_Popups_AB_Tests::get_popup_ab_fields( $id, true );

		if ( $ab_fields ) {
			$popup['ab_test_id'] = $ab_fields['test_id'];
			$popup['ab_variant'] = $ab_fields['variant'];
		}

		if ( self::is_inline( $popup ) ) {
			switch ( $popup['options']['trigger_type'] ) {
				case 'blocks_count':
					$popup['options']['trigger_scroll_progress'] = 0;
					break;
				case 'scroll':
				default:
					$popup['options']['trigger_blocks_count'] = 0;
					break;
			}

			return $popup;
		}

		if ( self::is_overlay( $popup ) ) {
			switch ( $popup['options']['trigger_type'] ) {
				case 'scroll':
					$popup['options']['trigger_delay'] = 0;
					break;
				case 'blocks_count':
				case 'time':
				default:
					$popup['options']['trigger_scroll_progress'] = 0;
					break;
			}
			if ( ! in_array( $popup['options']['placement'], self::$overlay_placements, true ) ) {
				$popup['options']['placement'] = 'center';
			}
		}

		return $popup;
	}

	/**
	 * Gets custom taxonomies that are assigned to the popup post type.
	 *
	 * @return array
	 */
	public static function get_custom_taxonomies() {
		$all_taxonomies = get_object_taxonomies( Newspack_Popups::NEWSPACK_POPUPS_CPT );
		return array_diff( $all_taxonomies, [ Newspack_Popups::NEWSPACK_POPUPS_TAXONOMY, 'category', 'post_tag' ] );
	}

	/**
	 * Get the popup delay in milliseconds.
	 *
	 * @param object $popup The popup object.
	 * @return number Delay in milliseconds.
	 */
	protected static function get_delay( $popup ) {
		return intval( $popup['options']['trigger_delay'] ) * 1000 + 500;
	}

	/**
	 * Is it an inline popup or not.
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if it is an inline popup.
	 */
	public static function is_inline( $popup ) {
		if ( ! isset( $popup['options'], $popup['options']['placement'] ) ) {
			return false;
		}
		return in_array(
			$popup['options']['placement'],
			array_merge( self::$inline_placements, Newspack_Popups_Custom_Placements::get_custom_placement_values() )
		);
	}

	/**
	 * Is it a manual-only popup or not: an inline prompt with the "Manual only" placement,
	 * or an overlay with the "Manual only" toggle on. Either appears only where the
	 * Single Prompt block or the shortcode places it.
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if it is a manual-only popup.
	 */
	public static function is_manual_only( $popup ) {
		if ( ! isset( $popup['options'], $popup['options']['placement'] ) ) {
			return false;
		}

		return 'manual' === $popup['options']['placement']
			|| ( self::is_overlay( $popup ) && ! empty( $popup['options']['manual_only'] ) );
	}

	/**
	 * Get popups which should be inserted above page header.
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if the popup should be inserted above page header.
	 */
	public static function should_be_inserted_above_page_header( $popup ) {
		if ( self::is_inline( $popup ) ) {
			return 'above_header' === $popup['options']['placement'];
		} else {
			// Insert time-triggered overlay popups above the header, this way they will be
			// visible before scrolling below the fold.
			return 'time' === $popup['options']['trigger_type'];
		}
	}

	/**
	 * Get popups which should be inserted above page header.
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if the popup should be inserted above page header.
	 */
	public static function should_be_inserted_in_archive_pages( $popup ) {
		return self::is_inline( $popup ) && 'archives' === $popup['options']['placement'];
	}

	/**
	 * Get popups which should be inserted in page content.
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if the popup should be inserted in page content.
	 */
	public static function should_be_inserted_in_page_content( $popup ) {
		return self::should_be_inserted_above_page_header( $popup ) === false
			&& self::should_be_inserted_in_archive_pages( $popup ) === false;
	}

	/**
	 * Is it an overlay popup or not.
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if it is an overlay popup.
	 */
	public static function is_overlay( $popup ) {
		if ( ! $popup || ! isset( $popup['options'], $popup['options']['placement'] ) ) {
			return false;
		}
		return in_array( $popup['options']['placement'], self::$overlay_placements, true );
	}

	/**
	 * Is it an above-header popup?
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if it is an above-header popup.
	 */
	public static function is_above_header( $popup ) {
		if ( ! isset( $popup['options'], $popup['options']['placement'] ) ) {
			return false;
		}
		return 'above_header' === $popup['options']['placement'];
	}

	/**
	 * Whether the site has at least one published above-header prompt.
	 *
	 * Detection is intentionally coarse: it keys only on post status (`publish`) and
	 * placement (`above_header`), not on full display eligibility (active campaign
	 * group, activation/deactivation window, segment match). Evaluating real display
	 * eligibility would duplicate the Inserter's per-request logic and is too expensive
	 * for this path, which the Perfmatters integration reads on essentially every
	 * front-end request. The trade-off is deliberate and fail-safe: a published
	 * above-header prompt that never actually renders (parked in an inactive campaign,
	 * expired, or behind a non-matching segment) will keep the reveal-path scripts out
	 * of Perfmatters' JS delay/defer queues site-wide, forfeiting that optimization
	 * until the prompt is unpublished or deleted. Nothing breaks – it only loses a
	 * performance win – so over-counting is preferred to a delayed (invisible) prompt.
	 *
	 * The result is cached in a transient flushed via flush_above_header_cache()
	 * whenever a prompt is saved, has its status transitioned, has its `placement` meta
	 * changed, or is deleted (see Newspack_Popups). The transient flush is immediate, but
	 * on a cached page (batcache / Perfmatters page cache) the script-loading change only
	 * takes effect once that page's own cache entry is purged or expires. Publishing a
	 * prompt purges the prompt's own URL, not necessarily the article/home pages where
	 * the reveal scripts actually matter, so already-cached pages keep the old behavior
	 * until their cache entries turn over.
	 *
	 * On top of the transient, the result is memoized for the rest of the request. The
	 * Perfmatters integration reads it from `option_perfmatters_options`, which fires on
	 * every read of that option and Perfmatters reads it many times per request; without
	 * the memo each of those repeats the transient lookup (an uncached options query on
	 * sites with no persistent object cache). The memo is reset by
	 * flush_above_header_cache(), so an in-request change is still picked up.
	 *
	 * @return boolean True if at least one published above-header prompt exists.
	 */
	public static function has_published_above_header_prompts() {
		if ( null !== self::$has_above_header_memo ) {
			return self::$has_above_header_memo;
		}

		// The WP_Query below runs inside the option_perfmatters_options filter on a
		// transient miss. Anything it touches that reads perfmatters_options again would
		// re-enter this method, and with nothing memoized yet would start the query over,
		// recursing without end. Report "no prompts" to such a nested read - it resolves
		// before the outer pass has an answer to give it - and let the outer pass memoize
		// the real result.
		if ( self::$is_resolving_above_header ) {
			return false;
		}
		self::$is_resolving_above_header = true;

		// Reset the recursion guard unconditionally: if get_transient() or the WP_Query
		// throws (or a hook firing inside them does), leaving the guard set would make every
		// later call this request short-circuit to false, silently re-delaying the reveal
		// scripts - the exact symptom this path fixes.
		try {
			$cached = get_transient( self::HAS_ABOVE_HEADER_TRANSIENT );
			if ( false !== $cached ) {
				self::$has_above_header_memo = '1' === $cached;
				return self::$has_above_header_memo;
			}

			$query = new WP_Query(
				[
					'post_type'              => Newspack_Popups::NEWSPACK_POPUPS_CPT,
					'post_status'            => 'publish',
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'orderby'                => 'none', // Pure existence check - skip the default post_date filesort.
					'meta_key'               => 'placement', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'             => 'above_header', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				]
			);
			$has_above_header = $query->have_posts();

			set_transient( self::HAS_ABOVE_HEADER_TRANSIENT, $has_above_header ? '1' : '0', DAY_IN_SECONDS );

			self::$has_above_header_memo = $has_above_header;

			return $has_above_header;
		} finally {
			self::$is_resolving_above_header = false;
		}
	}

	/**
	 * Flush the cached above-header prompt detection.
	 */
	public static function flush_above_header_cache() {
		self::$has_above_header_memo = null;
		delete_transient( self::HAS_ABOVE_HEADER_TRANSIENT );
	}

	/**
	 * Does the popup have newsletter prompt?
	 *
	 * @param object $popup The popup object.
	 * @return boolean True if popup has a newsletter prompt.
	 */
	public static function has_newsletter_prompt( $popup ) {
		return (
			false !== strpos( $popup['content'], 'wp:jetpack/mailchimp' ) ||
			false !== strpos( $popup['content'], 'wp:mailchimp-for-wp/form' )
		);
	}

	/**
	 * Get a unique id.
	 *
	 * @return string Unique id.
	 */
	private static function get_uniqid() {
		return 'c' . substr( uniqid(), 10 );
	}

	/**
	 * Get a shortest possible CSS class name for a form element.
	 *
	 * @param string $type Type of the form.
	 * @param string $element_id The ID of the enclosing element.
	 */
	private static function get_form_class( $type, $element_id ) {
		if ( 'action' === $type ) {
			return $element_id; // Just use the id, since this class will be shared.
		}
		$types      = [ 'dismiss' ];
		$type_index = array_search( $type, $types );
		return $element_id . $type_index; // Use a unique class name.
	}

	/**
	 * Canonise popups id. The id from WP will be an integer, but AMP does not play well with that and needs a string.
	 *
	 * @param int $popup_id Popup id.
	 */
	public static function canonize_popup_id( $popup_id ) {
		return 'id_' . $popup_id;
	}

	/**
	 * Get data-popup-status attribute for use in previews, if viewing as an admin.
	 *
	 * @param object $popup Popup.
	 */
	public static function get_data_status_preview_attrs( $popup ) {
		if ( ! Newspack_Popups::is_user_admin() ) {
			return '';
		}
		$status = 'future' === $popup['status'] ? __( 'scheduled', 'newspack-popups' ) : $popup['status'];
		$status = 'inherit' === $popup['status'] ? __( 'draft', 'newspack-popups' ) : $popup['status']; // Avoid "inherit" status when previewing a single prompt.
		return 'data-popup-status="' . esc_attr( $status ) . '" ';
	}

	/**
	 * Adds a hook to print a hidden field with the current popup ID in forms redendered inside the popup.
	 *
	 * @param array $popup The popup data.
	 * @return void
	 */
	protected static function add_form_hooks( $popup ) {
		self::$form_hooks_popup_id = $popup['id'];
		foreach ( self::$form_hooks as $hook ) {
			add_action( $hook, [ __CLASS__, 'print_form_hidden_fields' ] );
		}
	}

	/**
	 * Removes the hook to print a hidden field with the current popup ID in forms redendered inside the popup.
	 *
	 * @param array $popup The popup data.
	 * @return void
	 */
	protected static function remove_form_hooks( $popup ) {
		self::$form_hooks_popup_id = null;
		foreach ( self::$form_hooks as $hook ) {
			remove_action( $hook, [ __CLASS__, 'print_form_hidden_fields' ] );
		}
	}

	/**
	 * Prints a hidden field with the current popup ID.
	 *
	 * @return void
	 */
	public static function print_form_hidden_fields() {
		?>
			<input
				name="newspack_popup_id"
				type="hidden"
				value="<?php echo esc_attr( self::$form_hooks_popup_id ); ?>"
			/>
			<input
				name="prompt_title"
				type="hidden"
				value="<?php echo esc_attr( get_the_title( self::$form_hooks_popup_id ) ); ?>"
			/>
		<?php
	}

	/**
	 * Get a string representing the prompt's frequency config.
	 *
	 * @param string $popup The popup object.
	 * @return string The frequency config in the following format: n1,n2,n3,s1 where n and s = the following from popup_options:
	 *   - n1: frequency_start
	 *   - n2: frequency_between
	 *   - n3: frequency_max
	 *   - s: frequency_reset ("month", "week", "day")
	 */
	private static function get_frequency_config( $popup ) {
		$frequency   = $popup['options']['frequency'];
		$freq_config = [];

		switch ( $frequency ) {
			case 'custom':
				$freq_config = [ $popup['options']['frequency_start'], $popup['options']['frequency_between'], $popup['options']['frequency_max'], $popup['options']['frequency_reset'] ];
				break;
			case 'once':
				$freq_config = [ 0, 0, 1, 'month' ];
				break;
			case 'weekly':
				$freq_config = [ 0, 0, 1, 'week' ];
				break;
			case 'daily':
				$freq_config = [ 0, 0, 1, 'day' ];
				break;
			case 'always':
				$freq_config = [ 0, 0, 0, 'month' ];
				break;
			default:
				$freq_config = [ 0, 0, 0, 'month' ];
				break;
		}

		return implode( ',', $freq_config );
	}

	/**
	 * Check if the current theme is a block theme.
	 *
	 * @return boolean True if the current theme is a block theme.
	 */
	public static function is_block_theme() {
		if ( null !== self::$block_theme_override ) {
			return self::$block_theme_override;
		}

		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	/**
	 * Override block theme detection (intended for tests).
	 *
	 * @param boolean|null $is_block_theme Override value; null resets.
	 */
	public static function set_block_theme_override( $is_block_theme ) {
		self::$block_theme_override = $is_block_theme;
	}

	/**
	 * Generate markup for an inline popup.
	 *
	 * @param string $popup The popup object.
	 * @return string The generated markup.
	 */
	public static function generate_inline_popup( $popup ) {
		global $wp;

		$blocks = parse_blocks( $popup['content'] );
		$body   = '';
		self::add_form_hooks( $popup );
		foreach ( $blocks as $block ) {
			$body .= render_block( $block );
		}
		self::remove_form_hooks( $popup );
		do_action( 'newspack_campaigns_after_campaign_render', $popup );

		$element_id           = self::canonize_popup_id( $popup['id'] );
		$hide_border          = $popup['options']['hide_border'];
		$large_border         = $popup['options']['large_border'];
		$no_padding           = $popup['options']['no_padding'];
		$is_newsletter_prompt = self::has_newsletter_prompt( $popup );
		$classes              = [ 'newspack-popup-container', 'newspack-popup', 'hidden' ];
		$classes[]            = 'above_header' === $popup['options']['placement'] ? 'newspack-above-header-popup' : null;
		$classes[]            = 'above_header' === $popup['options']['placement'] && self::is_block_theme() ? 'has-global-padding' : null;
		$classes[]            = ! self::is_above_header( $popup ) ? 'newspack-inline-popup' : null;
		$classes[]            = 'publish' !== $popup['status'] ? 'newspack-inactive-popup-status' : null;
		$classes[]            = $hide_border ? 'newspack-lightbox-no-border' : null;
		$classes[]            = $large_border ? 'newspack-lightbox-large-border' : null;
		$classes[]            = $no_padding ? 'newspack-lightbox-no-padding' : null;
		$classes[]            = $is_newsletter_prompt ? 'newspack-newsletter-prompt-inline' : null;
		$classes[]            = self::is_block_theme() ? 'is-layout-constrained' : null;
		$classes[]            = self::is_block_theme() ? 'newspack-popup--block-theme' : null;
		$classes[]            = self::keep_light_class( $popup );
		$classes              = array_merge( $classes, explode( ' ', $popup['options']['additional_classes'] ) );
		$assigned_segments    = Newspack_Segments_Model::get_popup_segments_ids_string( $popup['id'] );
		$frequency_config     = self::get_frequency_config( $popup );
		$utm_suppression      = $popup['options']['utm_suppression'];

		ob_start();
		?>
			<div
				<?php echo self::get_data_status_preview_attrs( $popup ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
				style="<?php echo esc_attr( self::container_style( $popup ) ); ?>"
				id="<?php echo esc_attr( $element_id ); ?>"
				data-segments="<?php echo esc_attr( $assigned_segments ); ?>"
				data-frequency="<?php echo esc_attr( $frequency_config ); ?>"
				<?php if ( ! empty( $utm_suppression ) ) : ?>
					data-suppression="<?php echo esc_attr( $utm_suppression ); ?>"
				<?php endif; ?>
				<?php if ( ! empty( $popup['options']['show_on_gated_views'] ) ) : ?>
					data-show-on-gated-views
				<?php endif; ?>
				<?php if ( ! empty( $popup['ab_test_id'] ) ) : ?>
					data-ab-test-id="<?php echo esc_attr( $popup['ab_test_id'] ); ?>"
					data-ab-variant="<?php echo esc_attr( $popup['ab_variant'] ); ?>"
				<?php endif; ?>
			>
				<?php echo do_shortcode( $body ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
		<?php
		self::$current_popup = null;

		/**
		 * Filters the popup content.
		 *
		 * @param string $popup_content The popup content.
		 * @param array  $popup The popup object.
		 * @param string $element_id The popup element ID.
		 */
		return apply_filters( 'newspack_popups_popup_content', ob_get_clean(), $popup, $element_id );
	}

	/**
	 * Return the current popup.
	 *
	 * @return array|null The current popup or null if it's not set.
	 */
	public static function get_current_popup() {
		return self::$current_popup;
	}

	/**
	 * Generate just the scroll-trigger page-position marker for an overlay popup.
	 *
	 * The marker is a `position: absolute; top: X%` element whose position is
	 * computed against its nearest `position: relative` ancestor (typically the
	 * post's `.entry-content`). An IntersectionObserver on this marker is what
	 * reveals the scroll-triggered overlay. The lightbox is portaled to
	 * wp_footer to escape ancestor stacking-context traps, but the marker
	 * stays inline at the article container so its percentage offset still
	 * encodes "scroll progress through the article".
	 *
	 * Returns the empty string for popups that aren't scroll-triggered overlays.
	 *
	 * @param array<string, mixed> $popup A fully-hydrated popup object as returned
	 *                                    by {@see create_popup_object()}.
	 * @return string Marker HTML, or '' when no marker is needed.
	 */
	public static function generate_position_marker( array $popup ): string {
		if ( ! self::is_overlay( $popup ) ) {
			return '';
		}
		$trigger_type = $popup['options']['trigger_type'] ?? '';
		if ( 'scroll' !== $trigger_type ) {
			return '';
		}
		$element_id = self::canonize_popup_id( $popup['id'] );
		$progress   = absint( $popup['options']['trigger_scroll_progress'] ?? 0 );
		return sprintf(
			'<div id="page-position-marker_%1$s" class="page-position-marker" style="position: absolute; top: %2$d%%"></div>',
			esc_attr( $element_id ),
			$progress
		);
	}

	/**
	 * Generate markup and styles for an overlay popup.
	 *
	 * @param array<string, mixed> $popup                    A fully-hydrated popup object.
	 * @param bool                 $include_position_marker  When true (default), the
	 *                                                       returned markup includes the
	 *                                                       scroll-trigger page-position
	 *                                                       marker. Pass false when the
	 *                                                       marker is emitted separately
	 *                                                       at the content position via
	 *                                                       {@see generate_position_marker()},
	 *                                                       so the marker's percentage `top`
	 *                                                       resolves against its
	 *                                                       `position: relative` ancestor
	 *                                                       (typically `.entry-content`)
	 *                                                       rather than against the portaled
	 *                                                       lightbox's footer position.
	 * @return string The generated markup.
	 */
	public static function generate_popup( $popup, bool $include_position_marker = true ) {
		$previewed_popup_id            = Newspack_Popups::previewed_popup_id();
		$is_manual_or_custom_placement = self::is_manual_only( $popup ) || Newspack_Popups_Custom_Placements::is_custom_placement_or_manual( $popup );

		// If previewing a single prompt, override saved settings with preview settings. Allow manual and custom placement prompts to be displayed as usual.
		if ( $previewed_popup_id && ( ! $is_manual_or_custom_placement || $popup['id'] === $previewed_popup_id ) ) {
			$preview_popup = self::retrieve_preview_popup( $previewed_popup_id );
			if ( $preview_popup ) {
				$popup = $preview_popup;
			}
		}
		if ( Newspack_Popups::preset_popup_id() ) {
			$preset_popup = Newspack_Popups_Presets::retrieve_preset_popup( Newspack_Popups::preset_popup_id() );
			if ( $preset_popup ) {
				$popup = $preset_popup;
			}
		}

		self::$current_popup = $popup;

		if ( ! self::is_overlay( $popup ) ) {
			return self::generate_inline_popup( $popup );
		}

		$blocks = parse_blocks( $popup['content'] );
		$body   = '';
		self::add_form_hooks( $popup );
		foreach ( $blocks as $block ) {
			$body .= render_block( $block );
		}
		self::remove_form_hooks( $popup );
		do_action( 'newspack_campaigns_after_campaign_render', $popup );

		$element_id                     = self::canonize_popup_id( $popup['id'] );
		$hide_border                    = $popup['options']['hide_border'];
		$large_border                   = $popup['options']['large_border'];
		$no_padding                     = $popup['options']['no_padding'];
		$overlay_opacity                = absint( $popup['options']['overlay_opacity'] ) / 100;
		$overlay_color                  = $popup['options']['overlay_color'];
		$overlay_size                   = 'full' === $popup['options']['overlay_size'] ? 'full-width' : $popup['options']['overlay_size'];
		$no_overlay_background          = $popup['options']['no_overlay_background'];
		$has_featured_image             = has_post_thumbnail( $popup['id'] ) || ! empty( $popup['options']['featured_image_id'] );
		$enable_close_button_background = $popup['options']['enable_close_button_background'];
		$close_button_background_color  = $enable_close_button_background ? $popup['options']['close_button_background_color'] : '';
		$close_follows_site             = self::uses_site_background( $popup ) && ( ! $enable_close_button_background || self::is_translucent_color( $popup['options']['close_button_background_color'] ) );
		if ( $close_follows_site ) {
			$close_button_color = 'var(--wp--preset--color--contrast, #000)';
		} elseif ( $enable_close_button_background ) {
			$close_button_color = self::close_button_icon_color( $popup['options']['close_button_background_color'], $popup['options']['background_color'] );
		} else {
			$close_button_color = self::foreground_color_for_background( $popup['options']['background_color'] );
		}
		$hidden_fields                  = self::get_hidden_fields( $popup );
		$is_newsletter_prompt           = self::has_newsletter_prompt( $popup );
		$classes                        = [ 'newspack-popup-container', 'newspack-lightbox', 'newspack-popup', 'hidden', 'newspack-lightbox-placement-' . $popup['options']['placement'], 'newspack-lightbox-size-' . $overlay_size ];
		$classes[]                      = $hide_border ? 'newspack-lightbox-no-border' : null;
		$classes[]                      = $large_border ? 'newspack-lightbox-large-border' : null;
		$classes[]                      = $no_padding ? 'newspack-lightbox-no-padding' : null;
		$classes[]                      = $is_newsletter_prompt ? 'newspack-newsletter-prompt-overlay' : null;
		$classes[]                      = $no_overlay_background ? 'newspack-lightbox-no-overlay' : null;
		$classes[]                      = $has_featured_image ? 'newspack-lightbox-featured-image' : null;
		$classes[]                      = $enable_close_button_background ? 'newspack-lightbox-close-button-background' : null;
		$classes[]                      = self::is_block_theme() ? 'newspack-popup--block-theme' : null;
		$classes                        = array_merge( $classes, explode( ' ', $popup['options']['additional_classes'] ) );
		$wrapper_classes                = [ 'newspack-popup-wrapper' ];
		$wrapper_classes[]              = 'publish' !== $popup['status'] ? 'newspack-inactive-popup-status' : null;
		$wrapper_classes[]              = self::keep_light_class( $popup );
		$is_scroll_triggered            = 'scroll' === $popup['options']['trigger_type'];
		$assigned_segments              = Newspack_Segments_Model::get_popup_segments_ids_string( $popup['id'] );
		$frequency_config               = self::get_frequency_config( $popup );
		$utm_suppression                = $popup['options']['utm_suppression'];

		$close_button_styles = 'color: ' . $close_button_color . ';';
		if ( $enable_close_button_background ) {
			$close_button_styles .= '--newspack-lightbox-close-bg: ' . $close_button_background_color . ';';
			$state_colors = $close_follows_site ? self::close_button_currentcolor_states() : self::close_button_state_colors( $popup['options']['close_button_background_color'], $popup['options']['background_color'] );
			if ( null !== $state_colors ) {
				$close_button_styles .= '--newspack-lightbox-close-bg-hover: ' . $state_colors['hover'] . '; --newspack-lightbox-close-bg-pressed: ' . $state_colors['pressed'] . ';';
			}
		} elseif ( self::is_block_theme() ) {
			$close_button_styles .= '--newspack-popup-background: ' . ( self::uses_site_background( $popup ) ? 'var(--wp--preset--color--base, #fff)' : $popup['options']['background_color'] ) . ';';
		}

		$animation_id = 'a_' . $element_id;

		ob_start();
		?>
		<div
			<?php echo self::get_data_status_preview_attrs( $popup ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
			id="<?php echo esc_attr( $element_id ); ?>"
			data-segments="<?php echo esc_attr( $assigned_segments ); ?>"
			data-frequency="<?php echo esc_attr( $frequency_config ); ?>"
			<?php if ( ! empty( $utm_suppression ) ) : ?>
				data-suppression="<?php echo esc_attr( $utm_suppression ); ?>"
			<?php endif; ?>
			<?php if ( ! empty( $popup['options']['show_on_gated_views'] ) ) : ?>
				data-show-on-gated-views
			<?php endif; ?>
			<?php if ( ! empty( $popup['ab_test_id'] ) ) : ?>
				data-ab-test-id="<?php echo esc_attr( $popup['ab_test_id'] ); ?>"
				data-ab-variant="<?php echo esc_attr( $popup['ab_variant'] ); ?>"
			<?php endif; ?>

			<?php if ( $is_scroll_triggered ) : ?>
			data-scroll="<?php echo esc_attr( $popup['options']['trigger_scroll_progress'] ); ?>"
			<?php else : ?>
			data-delay="<?php echo esc_attr( self::get_delay( $popup ) ); ?>"
			<?php endif; ?>
		>

			<div class="<?php echo esc_attr( implode( ' ', $wrapper_classes ) ); ?>" data-popup-status="<?php echo esc_attr( $popup['status'] ); ?>" style="<?php echo ! ( $hide_border && ! self::is_overlay( $popup ) ) ? esc_attr( self::container_style( $popup ) ) : ''; ?>">
				<div class="newspack-popup__content-wrapper" style="<?php echo $hide_border || $no_padding ? esc_attr( self::container_style( $popup ) ) : ''; ?>">
					<?php if ( $has_featured_image ) : ?>
						<div class="newspack-popup__featured-image">
							<?php echo ! empty( $popup['options']['featured_image_id'] ) ? wp_get_attachment_image( $popup['options']['featured_image_id'], 'large' ) : get_the_post_thumbnail( $popup['id'], 'large' ); ?>
						</div>
					<?php endif; ?>
					<div class="newspack-popup__content <?php echo esc_attr( self::is_block_theme() ? 'is-layout-flow' : '' ); ?>">
						<?php echo do_shortcode( $body ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
					<button class="newspack-lightbox__close" style="<?php echo esc_attr( $close_button_styles ); ?>" aria-label="<?php esc_html_e( 'Close Pop-up', 'newspack-popups' ); // phpcs:ignore WordPressVIPMinimum.Security.ProperEscapingFunction.htmlAttrNotByEscHTML ?>">
						<?php if ( self::is_block_theme() ) : ?>
							<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" style="fill:none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false">
								<path d="M5 19L19 5M19 19L5 5" />
							</svg>
						<?php else : ?>
							<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" role="img" aria-hidden="true" focusable="false">
								<path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12 19 6.41z"/>
							</svg>
						<?php endif; ?>
					</button>
				</div>
			</div>
			<?php if ( ! $no_overlay_background ) : ?>
				<?php if ( Newspack_Popups_Settings::enable_dismiss_overlays_on_background_tap() ) : ?>
					<button style="opacity: <?php echo floatval( $overlay_opacity ); ?>;background-color:<?php echo esc_attr( $overlay_color ); ?>;" class="newspack-lightbox-overlay" tabindex="-1" aria-hidden="true"></button>
				<?php else : ?>
					<div style="opacity: <?php echo floatval( $overlay_opacity ); ?>;background-color:<?php echo esc_attr( $overlay_color ); ?>;" class="newspack-lightbox-overlay"></div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		if ( $include_position_marker ) {
			echo self::generate_position_marker( $popup ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		?>
		<?php
		self::$current_popup = null;

		/**
		 * Filters the popup content.
		 *
		 * @param string $popup_content The popup content.
		 * @param array  $popup The popup object.
		 * @param string $element_id The popup element ID.
		 */
		return apply_filters( 'newspack_popups_popup_content', ob_get_clean(), $popup, $element_id );
	}

	/**
	 * Pick black or white for the close button icon on its fill.
	 *
	 * The fill may be translucent, so it is composited over the prompt background first.
	 * The pick follows the same rule as the prompt text: whichever of black or white reads better by APCA (ties to black).
	 *
	 * @param string $fill_color       Hex close button fill, with optional alpha.
	 * @param string $background_color Hex prompt background.
	 * @return string Either black or white hexadecimal values.
	 */
	public static function close_button_icon_color( $fill_color, $background_color ): string {
		$rgb = self::composited_close_button_fill( $fill_color, $background_color );
		if ( null === $rgb ) {
			$rgb = self::composited_close_button_fill( '#00000000', $background_color );
		}

		return 'white' === self::contrast_text_color( vsprintf( '#%02x%02x%02x', $rgb ) ) ? '#fff' : '#000';
	}

	/**
	 * The close button's hover and press fills, mixed in oklab like every other state.
	 *
	 * A filled button darkens 85% then 75% toward black. A near-black fill can't
	 * darken visibly, so it lightens toward its icon by the same shares instead,
	 * like newspack-ui's dark button, and never by less than pure black would get
	 * (25% of the icon color in on hover, 40% on press). The cut-off sits just above
	 * the theme's default contrast color (#1E1E1E), so a dark neutral lightens
	 * while a dark accent, such as #003DA5, still darkens like a button. A
	 * translucent fill must stay translucent over whatever the button sits on, so
	 * it gets no mixed colors: a near-black one (the cleared default, #00000000,
	 * over a dark prompt) gets the floor as a color-mix toward the icon that the
	 * browser resolves, and any other translucent fill is left to the stylesheet's
	 * own mix toward black.
	 *
	 * @param string $fill_color       Hex close button fill, with optional alpha.
	 * @param string $background_color Hex prompt background.
	 * @return string[]|null [ 'hover' => <css color>, 'pressed' => <css color> ], or null when the fill is left to the stylesheet or can't be parsed.
	 */
	public static function close_button_state_colors( $fill_color, $background_color ): ?array {
		$rgba = self::hex_to_rgba( $fill_color );
		if ( null === $rgba ) {
			return null;
		}
		$near_black = self::close_button_fill_luminance( $fill_color, $background_color ) < self::CLOSE_BUTTON_LIGHTEN_LUMINANCE;
		if ( $rgba[3] < 1 ) {
			if ( ! $near_black ) {
				return null;
			}
			return self::close_button_currentcolor_states();
		}
		$fill = self::composited_close_button_fill( $fill_color, $background_color );
		if ( null === $fill ) {
			return null;
		}

		if ( ! $near_black ) {
			$hover   = self::mix_oklab( $fill, [ 0, 0, 0 ], self::CLOSE_BUTTON_SHARES[0] );
			$pressed = self::mix_oklab( $fill, [ 0, 0, 0 ], self::CLOSE_BUTTON_SHARES[1] );
		} else {
			$icon    = '#fff' === self::close_button_icon_color( $fill_color, $background_color ) ? [ 255, 255, 255 ] : [ 0, 0, 0 ];
			$hover   = self::lighter_oklab( self::mix_oklab( $fill, $icon, self::CLOSE_BUTTON_SHARES[0] ), self::mix_oklab( [ 0, 0, 0 ], $icon, self::CLOSE_BUTTON_LIGHTEN_FLOORS[0] ) );
			$pressed = self::lighter_oklab( self::mix_oklab( $fill, $icon, self::CLOSE_BUTTON_SHARES[1] ), self::mix_oklab( [ 0, 0, 0 ], $icon, self::CLOSE_BUTTON_LIGHTEN_FLOORS[1] ) );
		}

		return [
			'hover'   => sprintf( '#%02x%02x%02x', ...$hover ),
			'pressed' => sprintf( '#%02x%02x%02x', ...$pressed ),
		];
	}

	/**
	 * Hover and pressed fills that mix the icon color into a translucent close button fill.
	 *
	 * Resolved by the browser, so they hold on any backdrop, including a site background PHP can't see.
	 *
	 * @return array{hover: string, pressed: string}
	 */
	private static function close_button_currentcolor_states(): array {
		return [
			'hover'   => sprintf( 'color-mix(in oklab, currentcolor %d%%, var(--newspack-lightbox-close-bg))', round( 100 * ( 1 - self::CLOSE_BUTTON_LIGHTEN_FLOORS[0] ) ) ),
			'pressed' => sprintf( 'color-mix(in oklab, currentcolor %d%%, var(--newspack-lightbox-close-bg))', round( 100 * ( 1 - self::CLOSE_BUTTON_LIGHTEN_FLOORS[1] ) ) ),
		];
	}

	/**
	 * Whether a hex color has an alpha below 1.
	 *
	 * @param string $color Hex color, with optional alpha.
	 * @return bool False for opaque or unparseable colors.
	 */
	private static function is_translucent_color( $color ): bool {
		$rgba = self::hex_to_rgba( $color );
		return null !== $rgba && $rgba[3] < 1;
	}

	/**
	 * The close button fill as painted over the prompt background, as opaque RGB.
	 *
	 * @param string $fill_color       Hex close button fill, with optional alpha.
	 * @param string $background_color Hex prompt background.
	 * @return int[]|null [ r, g, b ] in 0..255, or null when the fill is not valid hex.
	 */
	private static function composited_close_button_fill( $fill_color, $background_color ): ?array {
		$fill       = self::hex_to_rgba( $fill_color );
		$background = self::hex_to_rgba( $background_color ) ?? [ 255, 255, 255, 1 ];
		if ( null === $fill ) {
			return null;
		}

		$composite = [];
		foreach ( [ 0, 1, 2 ] as $index ) {
			$composite[ $index ] = (int) round( $fill[ $index ] * $fill[3] + $background[ $index ] * ( 1 - $fill[3] ) );
		}

		return $composite;
	}

	/**
	 * Mix two RGB colors in oklab, as color-mix( in oklab, <a> <share>, <b> ) does.
	 *
	 * @param int[] $a     [ r, g, b ] in 0..255.
	 * @param int[] $b     [ r, g, b ] in 0..255.
	 * @param float $share The first color's share, in 0..1.
	 * @return int[] [ r, g, b ] in 0..255.
	 */
	private static function mix_oklab( array $a, array $b, float $share ): array {
		$lab_a = self::rgb_to_oklab( $a );
		$lab_b = self::rgb_to_oklab( $b );
		$mixed = [];
		foreach ( $lab_a as $i => $component ) {
			$mixed[ $i ] = $share * $component + ( 1 - $share ) * $lab_b[ $i ];
		}

		return self::oklab_to_rgb( $mixed );
	}

	/**
	 * Pick the lighter of two RGB colors by oklab lightness.
	 *
	 * @param int[] $a [ r, g, b ] in 0..255.
	 * @param int[] $b [ r, g, b ] in 0..255.
	 * @return int[]
	 */
	private static function lighter_oklab( array $a, array $b ): array {
		return self::rgb_to_oklab( $b )[0] > self::rgb_to_oklab( $a )[0] ? $b : $a;
	}

	/**
	 * Convert an RGB color to oklab.
	 *
	 * @param int[] $rgb [ r, g, b ] in 0..255.
	 * @return float[] [ L, a, b ].
	 */
	private static function rgb_to_oklab( array $rgb ): array {
		[ $r, $g, $b ] = array_map( [ __CLASS__, 'srgb_channel_to_linear' ], $rgb );
		$l             = pow( 0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b, 1 / 3 );
		$m             = pow( 0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b, 1 / 3 );
		$s             = pow( 0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b, 1 / 3 );

		return [
			0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
			1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
			0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
		];
	}

	/**
	 * Convert an oklab color to RGB, clamping to the sRGB gamut.
	 *
	 * @param float[] $lab [ L, a, b ].
	 * @return int[] [ r, g, b ] in 0..255.
	 */
	private static function oklab_to_rgb( array $lab ): array {
		[ $big_l, $a, $b ] = $lab;
		$l                 = pow( $big_l + 0.3963377774 * $a + 0.2158037573 * $b, 3 );
		$m                 = pow( $big_l - 0.1055613458 * $a - 0.0638541728 * $b, 3 );
		$s                 = pow( $big_l - 0.0894841775 * $a - 1.2914855480 * $b, 3 );

		return array_map(
			[ __CLASS__, 'linear_channel_to_srgb' ],
			[
				4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
				-1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
				-0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
			]
		);
	}

	/**
	 * Decode an 8-bit sRGB channel to linear light.
	 *
	 * @param int $channel 0..255.
	 * @return float
	 */
	private static function srgb_channel_to_linear( int $channel ): float {
		$value = $channel / 255;
		return $value <= 0.04045 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
	}

	/**
	 * Encode a linear-light channel as an 8-bit sRGB channel.
	 *
	 * @param float $value Linear light, clamped to 0..1.
	 * @return int 0..255.
	 */
	private static function linear_channel_to_srgb( float $value ): int {
		$value = max( 0.0, min( 1.0, $value ) );
		return (int) round( 255 * ( $value <= 0.0031308 ? $value * 12.92 : 1.055 * pow( $value, 1 / 2.4 ) - 0.055 ) );
	}

	/**
	 * APCA luminance of the close button fill as painted over the prompt background.
	 *
	 * @param string $fill_color       Hex close button fill, with optional alpha.
	 * @param string $background_color Hex prompt background.
	 * @return float Soft-clamped luminance in the 0..1 range.
	 */
	private static function close_button_fill_luminance( $fill_color, $background_color ): float {
		$fill       = self::hex_to_rgba( $fill_color );
		$background = self::hex_to_rgba( $background_color ) ?? [ 255, 255, 255, 1 ];
		if ( null === $fill ) {
			$fill = [ 0, 0, 0, 0 ];
		}

		$channels = [];
		foreach ( [ 0, 1, 2 ] as $index ) {
			$channels[] = $fill[ $index ] * $fill[3] + $background[ $index ] * ( 1 - $fill[3] );
		}

		return self::apca_luminance( $channels );
	}

	/**
	 * Parse a 3, 4, 6 or 8 digit hex color.
	 *
	 * @param string $color Hex color.
	 * @return array|null Red, green and blue from 0 to 255 and alpha from 0 to 1, or null if the color is not valid hex.
	 */
	private static function hex_to_rgba( $color ): ?array {
		$hex = ltrim( trim( (string) $color ), '#' );
		if ( in_array( strlen( $hex ), [ 3, 4 ], true ) ) {
			$hex = implode( '', array_map( fn( $digit ) => $digit . $digit, str_split( $hex ) ) );
		}
		if ( ! in_array( strlen( $hex ), [ 6, 8 ], true ) || ! ctype_xdigit( $hex ) ) {
			return null;
		}
		$channels = array_map( 'hexdec', str_split( $hex, 2 ) );
		return [ $channels[0], $channels[1], $channels[2], isset( $channels[3] ) ? $channels[3] / 255 : 1 ];
	}

	/**
	 * Pick either white or black text for a background.
	 *
	 * Whichever of black or white reads better by APCA (ties to black).
	 *
	 * @param  string $background_color Hexadecimal value of the background color.
	 * @return string Either black or white hexadecimal values.
	 */
	public static function foreground_color_for_background( $background_color ) {
		return 'white' === self::contrast_text_color( $background_color ) ? '#fff' : '#000';
	}

	/**
	 * Parse a hex color into its 0-255 channels, as \Newspack\newspack_parse_hex_channels() does.
	 *
	 * Accepts #RGB, #RRGGBB and #RRGGBBAA (the alpha pair is stripped), with or without the leading #.
	 *
	 * @param string $hex Hexadecimal color.
	 * @return int[]|null [ $r, $g, $b ], or null when unparseable.
	 */
	private static function parse_hex_channels( $hex ): ?array {
		$hex = ltrim( trim( (string) $hex ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		} elseif ( 8 === strlen( $hex ) ) {
			$hex = substr( $hex, 0, 6 );
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return null;
		}
		return [ hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) ];
	}

	/**
	 * Pick the text color for a background, as newspack-plugin does when it is active.
	 *
	 * Whichever of black or white reads better by APCA (ties to black).
	 *
	 * Keep in sync with: \Newspack\newspack_get_color_contrast() (newspack-plugin),
	 * Newspack_Blocks::get_color_for_contrast() and getColorForContrast() in donate/utils.ts (newspack-plugin),
	 * newspack_get_color_contrast() (newspack-theme), getContrastColor() in contrast-color.js (packages/components),
	 * and Newspack_Listings\Curated_List_Block\contrast_text_color() (newspack-listings).
	 * The block theme's Newspack_Block_Theme\Contrast::get_text_color() makes the same pick (it leaves the property unset for unparseable input).
	 *
	 * @param string $hex Hexadecimal background color.
	 * @return string Either 'black' or 'white'.
	 */
	private static function contrast_text_color( $hex ): string {
		if ( function_exists( '\Newspack\newspack_get_color_contrast' ) ) {
			return \Newspack\newspack_get_color_contrast( $hex );
		}

		$channels = self::parse_hex_channels( $hex ) ?? [ 255, 255, 255 ];

		$background_y = self::apca_luminance( $channels );
		$black_lc     = self::apca_contrast( $background_y, self::apca_luminance( [ 0, 0, 0 ] ) );
		$white_lc     = self::apca_contrast( $background_y, self::apca_luminance( [ 255, 255, 255 ] ) );

		return abs( $white_lc ) > abs( $black_lc ) ? 'white' : 'black';
	}

	/**
	 * Soft-clamped APCA screen luminance (Y) of a color, as \Newspack\newspack_get_apca_luminance() computes it.
	 *
	 * @param float[]|int[] $rgb Red, green and blue from 0 to 255.
	 * @return float Luminance in the 0..1 range.
	 */
	private static function apca_luminance( array $rgb ): float {
		$y = 0.2126729 * pow( $rgb[0] / 255, 2.4 ) + 0.7151522 * pow( $rgb[1] / 255, 2.4 ) + 0.072175 * pow( $rgb[2] / 255, 2.4 );
		return $y <= 0.022 ? $y + pow( 0.022 - $y, 1.414 ) : $y;
	}

	/**
	 * APCA lightness contrast (Lc) of text on a background, as \Newspack\newspack_get_apca_contrast() computes it.
	 *
	 * @param float $background_y Soft-clamped background luminance.
	 * @param float $text_y       Soft-clamped text luminance.
	 * @return float The Lc value.
	 */
	private static function apca_contrast( float $background_y, float $text_y ): float {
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
	 * Whether the site can supply the background and text colors of an overlay prompt.
	 *
	 * Needs a block theme, and the newspack-ui Theme style when newspack-plugin provides it, so the content inside follows the same colors.
	 *
	 * @return bool
	 */
	public static function site_background_available(): bool {
		if ( ! self::is_block_theme() ) {
			return false;
		}
		if ( class_exists( '\\Newspack\\Newspack_UI_Theme_Style' ) ) {
			return \Newspack\Newspack_UI_Theme_Style::is_active();
		}
		return true;
	}

	/**
	 * Whether an overlay prompt takes the site's background and text colors.
	 *
	 * On block themes, an overlay left on the default white background follows the
	 * theme's base and contrast colors. Any other background the publisher picks wins.
	 *
	 * @param array $popup A Pop-up object.
	 * @return bool
	 */
	public static function uses_site_background( array $popup ): bool {
		return self::site_background_available()
			&& self::is_overlay( $popup )
			&& [ 255, 255, 255 ] === self::parse_hex_channels( $popup['options']['background_color'] ?? '' );
	}

	/**
	 * The class that keeps a prompt's own background, and the light colors on it, on a dark page.
	 *
	 * The block theme gives the same class to blocks whose custom background has no dark version.
	 *
	 * @param array $popup A Pop-up object.
	 * @return string The class, or an empty string when the prompt follows the page.
	 */
	public static function keep_light_class( array $popup ): string {
		if ( self::uses_site_background( $popup ) || ! class_exists( '\Newspack\Dark_Mode' ) || ! \Newspack\Dark_Mode::is_enabled() ) {
			return '';
		}

		return 'newspack-keep-light';
	}

	/**
	 * Generate inline styles for Popup element.
	 *
	 * @param  object $popup A Pop-up object.
	 * @return string Inline styles attribute.
	 */
	public static function container_style( $popup ) {
		if ( self::uses_site_background( $popup ) ) {
			return 'background-color:var(--wp--preset--color--base, #fff);color:var(--wp--preset--color--contrast, #000)';
		}
		$background_color = $popup['options']['background_color'];
		$foreground_color = self::foreground_color_for_background( $background_color );
		return 'background-color:' . $background_color . ';color:' . $foreground_color;
	}

	/**
	 * Generate hidden fields to be used in all forms.
	 *
	 * @param  object $popup A Pop-up object.
	 * @return string Hidden fields markup.
	 */
	public static function get_hidden_fields( $popup ) {
		ob_start();
		?>
		<input
			name="popup_id"
			type="hidden"
			value="<?php echo esc_attr( self::canonize_popup_id( $popup['id'] ) ); ?>"
		/>
		<input
			name="mailing_list_status"
			type="hidden"
			[value]="mailing_list_status"
		/>
		<input
			name="is_newsletter_popup"
			type="hidden"
			value="<?php echo esc_attr( self::has_newsletter_prompt( $popup ) ); ?>"
		/>
		<input
			name="dismiss"
			type="hidden"
			value="1"
		/>
		<?php
		return ob_get_clean();
	}
}
