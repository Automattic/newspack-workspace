<?php
/**
 * Content Policy — govern what agents can publish and how much they can create.
 *
 * Hooks rest_pre_insert_post / rest_pre_insert_attachment to intercept the
 * prepared post object before it is written to the database.  This lets the
 * policy silently downgrade a 'publish' status to 'draft' or 'pending', and
 * block creation once a daily post cap is reached.
 *
 * Post counts are tracked via transients keyed to the credential UUID, not the
 * user, so separate credentials for the same user are governed independently.
 *
 * Predefined tiers:
 *   strict   — publish → pending review; live posts locked; max 10 posts/day
 *   standard — publish → draft (default); live posts locked; unlimited
 *   open     — publish allowed; unlimited
 *
 * @package BotCreds Agent Access
 * @since   2.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-credential content policy tiers, such as publish gating and daily post limits.
 */
class Agent_Access_Content_Policy {

	/**
	 * Post types that are always published and that their own scopes control.
	 */
	const STRUCTURAL_POST_TYPES = array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'nav_menu_item' );


	const META_PREFIX    = '_agent_access_cp_';
	const DEFAULT_POLICY = 'standard';

	/**
	 * Register hooks.
	 *
	 * Hooks rest_pre_insert_{post_type} and rest_after_insert_{post_type} for
	 * every public, REST-enabled post type so custom CPTs (e.g. newspack_nl_cpt)
	 * are governed by content policy just like core post types.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt_hooks' ), 999 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'block_live_delete' ), 10, 3 );
	}

	/**
	 * Register rest_pre_insert / rest_after_insert hooks for all public CPTs.
	 * Called late on 'init' so all post types are registered first.
	 */
	public static function register_cpt_hooks() {
		$post_types = get_post_types( array( 'show_in_rest' => true ), 'names' );
		foreach ( $post_types as $post_type ) {
			add_filter( "rest_pre_insert_{$post_type}", array( __CLASS__, 'apply' ), 10, 2 );
			add_action( "rest_after_insert_{$post_type}", array( __CLASS__, 'record_creation' ), 10, 3 );
		}
	}

	// ──────────────────────────────────────────────
	// Policy enforcement
	// ──────────────────────────────────────────────

	/**
	 * Apply content policy to a prepared post object.
	 *
	 * Called by rest_pre_insert_{post_type} — returning WP_Error aborts the write.
	 *
	 * @param stdClass        $prepared_post The prepared post object.
	 * @param WP_REST_Request $request The REST request.
	 * @return stdClass|WP_Error
	 */
	public static function apply( $prepared_post, $request ) {
		// Only govern Agent Access credentials.
		$source = Agent_Access_Activity_Log::detect_source();
		if ( null === $source || Agent_Access_Activity_Log::SOURCE_AA !== $source['source'] ) {
			return $prepared_post;
		}

		$uuid = function_exists( 'rest_get_authenticated_app_password' )
			? rest_get_authenticated_app_password()
			: null;

		if ( ! $uuid ) {
			return $prepared_post;
		}

		$user_id    = get_current_user_id();
		$policy_key = self::get( $user_id, $uuid );
		$policy     = self::get_policy( $policy_key );

		if ( ! $policy ) {
			return $prepared_post;
		}

		$is_create = empty( $prepared_post->ID );

		// ── Daily post cap (new posts only) ────────
		if ( $is_create && $policy['max_daily_posts'] > 0 ) {
			$today_count = self::get_daily_count( $uuid );
			if ( $today_count >= $policy['max_daily_posts'] ) {
				return new WP_Error(
					'agent_daily_post_limit',
					sprintf(
						/* translators: %d: daily post limit */
						__( 'This agent has reached its daily post limit of %d. Try again tomorrow.', 'botcreds-agent-access' ),
						$policy['max_daily_posts']
					),
					array( 'status' => 429 )
				);
			}
		}

		// ── Publish gating (applies on both create AND update) ────────────
		if ( 'allow' !== $policy['publish_gating'] ) {
			$existing       = $is_create ? null : get_post( $prepared_post->ID );
			$current_status = $existing ? $existing->post_status : null;

			// Editing a live post would change what readers see without review.
			if ( $existing && self::is_live( $existing ) && ! self::is_autosave( $request ) ) {
				return self::live_post_error();
			}

			// A scheduled post publishes at its date with nobody reviewing it again,
			// so changing its content or date would publish the change unreviewed.
			if ( 'future' === $current_status && ! self::is_autosave( $request ) ) {
				return self::scheduled_post_error();
			}

			// Allow only unpublished statuses. WordPress turns "future" into "publish"
			// when the date is not ahead, and custom statuses may be public. Repeating
			// an unpublished post's current status changes nothing, so it is left alone.
			$allowed = array( 'draft', 'pending' );
			if ( 'publish' !== $current_status ) {
				$allowed[] = $current_status;
			}
			foreach ( array( $prepared_post->post_status ?? null, $request->get_param( 'status' ) ) as $status ) {
				if ( null !== $status && ! in_array( $status, $allowed, true ) ) {
					$prepared_post->post_status = $policy['publish_gating']; // 'draft' | 'pending'
					// Also lock the request param so the REST layer can't bypass via status field.
					$request->set_param( 'status', $policy['publish_gating'] );
					break;
				}
			}
		}

		return $prepared_post;
	}

	/**
	 * Stop a gated credential from trashing or deleting a live post.
	 *
	 * Checks the matched controller, so it covers every post type and route.
	 *
	 * @param mixed           $response Current response.
	 * @param array           $handler  Matched route handler.
	 * @param WP_REST_Request $request  The REST request.
	 * @return mixed
	 */
	public static function block_live_delete( $response, $handler, $request ) {
		$callback = $handler['callback'] ?? null;
		if ( is_wp_error( $response ) || ! is_array( $callback ) || ! isset( $callback[0], $callback[1] ) ||
			! $callback[0] instanceof WP_REST_Posts_Controller || 'delete_item' !== $callback[1] ) {
			return $response;
		}

		$post  = get_post( (int) $request['id'] );
		$error = $post ? self::locked_post_error( $post ) : null;
		return $error ? $error : $response;
	}

	/**
	 * The error to return when the current gated credential may not change a post.
	 *
	 * Live and scheduled posts are locked under the Standard and Strict policies.
	 * Endpoints that change a post outside the core posts controller, such as
	 * author assignment, call this too.
	 *
	 * @param WP_Post $post The post about to change.
	 * @return WP_Error|null Null when the change is allowed.
	 */
	public static function locked_post_error( $post ) {
		$uuid = Agent_Access_Activity_Log::get_authenticated_botcreds_uuid();
		if ( ! $uuid ) {
			return null;
		}

		$policy = self::get_policy( self::get( get_current_user_id(), $uuid ) );
		if ( ! $policy || 'allow' === $policy['publish_gating'] ) {
			return null;
		}

		if ( self::is_live( $post ) ) {
			return self::live_post_error();
		}
		return 'future' === $post->post_status ? self::scheduled_post_error() : null;
	}

	/**
	 * Build the error for a blocked change to a scheduled post.
	 *
	 * @return WP_Error
	 */
	private static function scheduled_post_error() {
		return new WP_Error(
			'agent_schedule_locked',
			__( 'This agent cannot change or delete a scheduled post. Ask a person to make the change.', 'botcreds-agent-access' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Build the error for a blocked change to a live post.
	 *
	 * @return WP_Error
	 */
	private static function live_post_error() {
		return new WP_Error(
			'agent_live_post_locked',
			__( 'This agent cannot change or delete content that is already published. Ask a person to make the change.', 'botcreds-agent-access' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Whether readers can see this post now.
	 *
	 * Covers post types with their own pages and REST-enabled types that readers
	 * see elsewhere, such as Newspack Campaigns prompts. Patterns, templates and
	 * menus are always "published" and are controlled by their own scopes.
	 *
	 * @param WP_Post $post The post.
	 * @return bool
	 */
	private static function is_live( $post ) {
		$status = get_post_status_object( $post->post_status );
		if ( ! $status || ! $status->public ) {
			return false;
		}
		if ( is_post_type_viewable( $post->post_type ) ) {
			return true;
		}
		$type = get_post_type_object( $post->post_type );
		return $type && $type->show_in_rest && ! in_array( $post->post_type, self::STRUCTURAL_POST_TYPES, true );
	}

	/**
	 * Whether the request saves an autosave, which on a live post is stored as a
	 * revision and does not change what readers see.
	 *
	 * @param WP_REST_Request $request The REST request.
	 * @return bool
	 */
	private static function is_autosave( $request ) {
		return 1 === preg_match( '#/autosaves/?$#i', $request->get_route() );
	}

	/**
	 * Increment the daily creation counter after a successful REST insert.
	 *
	 * @param WP_Post         $post The post.
	 * @param WP_REST_Request $request The REST request.
	 * @param bool            $creating True on create, false on update.
	 */
	public static function record_creation( $post, $request, $creating ) {
		if ( ! $creating ) {
			return;
		}

		$source = Agent_Access_Activity_Log::detect_source();
		if ( null === $source || Agent_Access_Activity_Log::SOURCE_AA !== $source['source'] ) {
			return;
		}

		$uuid = function_exists( 'rest_get_authenticated_app_password' )
			? rest_get_authenticated_app_password()
			: null;

		if ( $uuid ) {
			self::increment_daily_count( $uuid );
		}
	}

	// ──────────────────────────────────────────────
	// Daily count helpers
	// ──────────────────────────────────────────────

	/**
	 * Transient key for the current UTC day + uuid.
	 *
	 * @param string $uuid The application password UUID.
	 * @return string
	 */
	private static function daily_key( $uuid ) {
		return 'aa_cp_' . substr( md5( $uuid ), 0, 12 ) . '_' . gmdate( 'Ymd' );
	}

	/**
	 * Get the number of posts created by this credential today.
	 *
	 * @param string $uuid The application password UUID.
	 * @return int
	 */
	public static function get_daily_count( $uuid ) {
		return (int) get_transient( self::daily_key( $uuid ) );
	}

	/**
	 * Increment today's creation counter. TTL = rest of day + 5 min buffer.
	 *
	 * @param string $uuid The application password UUID.
	 */
	private static function increment_daily_count( $uuid ) {
		$key   = self::daily_key( $uuid );
		$count = (int) get_transient( $key );
		$ttl   = strtotime( 'tomorrow' ) - time() + 300;
		set_transient( $key, $count + 1, $ttl );
	}

	// ──────────────────────────────────────────────
	// Policy storage
	// ──────────────────────────────────────────────

	/**
	 * Save a content policy tier for a credential.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $uuid The application password UUID.
	 * @param string $policy_key The policy key.
	 */
	public static function save( $user_id, $uuid, $policy_key ) {
		$allowed = array_keys( self::get_policies() );
		if ( ! in_array( $policy_key, $allowed, true ) ) {
			$policy_key = self::DEFAULT_POLICY;
		}
		update_user_meta( (int) $user_id, self::META_PREFIX . $uuid, $policy_key );
	}

	/**
	 * Get the saved policy key for a user+UUID pair.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $uuid The application password UUID.
	 * @return string
	 */
	public static function get( $user_id, $uuid ) {
		$key = get_user_meta( (int) $user_id, self::META_PREFIX . $uuid, true );
		return $key ? $key : self::DEFAULT_POLICY;
	}

	/**
	 * Delete policy meta when a credential is revoked.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $uuid The application password UUID.
	 */
	public static function delete( $user_id, $uuid ) {
		delete_user_meta( (int) $user_id, self::META_PREFIX . $uuid );
	}

	// ──────────────────────────────────────────────
	// Policy definitions
	// ──────────────────────────────────────────────

	/**
	 * Return all content policy tiers.
	 *
	 * The publish_gating value is one of 'allow', 'draft' or 'pending'.
	 * A max_daily_posts value of 0 means unlimited.
	 *
	 * @return array
	 */
	public static function get_policies() {
		return array(
			'strict'   => array(
				'label'           => __( 'Strict (pending review, 10/day)', 'botcreds-agent-access' ),
				'description'     => __( 'Agent posts go to Pending Review. Published posts cannot be edited or deleted. Max 10 posts per day. Good for untrusted or new agents.', 'botcreds-agent-access' ),
				'publish_gating'  => 'pending',
				'max_daily_posts' => 10,
			),
			'standard' => array(
				'label'           => __( 'Standard (draft, unlimited)', 'botcreds-agent-access' ),
				'description'     => __( 'Agent posts are saved as drafts. A human publishes. Published posts cannot be edited or deleted. Recommended default.', 'botcreds-agent-access' ),
				'publish_gating'  => 'draft',
				'max_daily_posts' => 0,
			),
			'open'     => array(
				'label'           => __( 'Open (publish allowed)', 'botcreds-agent-access' ),
				'description'     => __( 'Agent may publish directly, and edit or delete published posts. Use only for fully trusted, supervised agents.', 'botcreds-agent-access' ),
				'publish_gating'  => 'allow',
				'max_daily_posts' => 0,
			),
		);
	}

	/**
	 * Return a single policy by key, or null.
	 *
	 * @param string $key The policy key.
	 * @return array|null
	 */
	public static function get_policy( $key ) {
		$policies = self::get_policies();
		return $policies[ $key ] ?? null;
	}

	/**
	 * Return the display label for a policy key.
	 *
	 * @param string $key The policy key.
	 * @return string
	 */
	public static function get_label( $key ) {
		$policy = self::get_policy( $key );
		return $policy ? $policy['label'] : ucfirst( $key );
	}
}
