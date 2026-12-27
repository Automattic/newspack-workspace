<?php
/**
 * Opt-in, credential-local access to edit shared patterns.
 *
 * @package BotCreds Agent Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Grants a credential temporary capability to edit one shared pattern.
 */
class Agent_Access_Shared_Patterns {
	const SCOPE = '__shared_patterns__';
	/**
	 * Per-request grants, innermost last.
	 *
	 * @var array
	 */
	private static $stack = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'begin' ), 1, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'end' ), PHP_INT_MAX, 3 );
		add_filter( 'user_has_cap', array( __CLASS__, 'caps' ), 10, 4 );
	}

	/**
	 * Whether a scope allows shared pattern edits.
	 *
	 * @param array $scope Credential scope.
	 * @return bool
	 */
	public static function enabled( $scope ) {
		return in_array( self::SCOPE, $scope, true ) && in_array( 'wp_block', $scope, true ) &&
			! in_array( '__read_only__', $scope, true ) && ! Agent_Access_Yoast_SEO::has_scope( $scope );
	}

	/**
	 * Open a grant before a pattern route runs.
	 *
	 * @param mixed           $response Current response.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  REST request.
	 * @return mixed
	 */
	public static function begin( $response, $handler, $request ) {
		self::$stack[] = null;
		$route = $request->get_route();
		$method = $request->get_method();
		$preview = preg_match( '#^/agent-access/v1/blocks/([1-9][0-9]*)/html-text/(map|preview)$#D', $route, $matches ) &&
			( 'map' === $matches[2] ? in_array( $method, array( 'GET', 'HEAD' ), true ) : 'POST' === $method );
		if ( null !== $response || ( ! $preview && ! preg_match( '#^/wp/v2/blocks/([1-9][0-9]*)/?$#D', $route, $matches ) ) ||
			! in_array( $request->get_method(), array( 'GET', 'HEAD', 'POST', 'PUT', 'PATCH' ), true ) ||
			! empty( $GLOBALS['_agent_access_pro_token_row'] ) ) {
			return $response;
		}
		$id = (int) $matches[1];
		$user_id = get_current_user_id();
		$uuid = Agent_Access_Activity_Log::get_authenticated_botcreds_uuid();
		if ( ! $uuid || ! current_user_can( 'edit_posts' ) ||
			Agent_Access_Approval_Queue::STATUS_APPROVED !== Agent_Access_Approval_Queue::get_status( $user_id, $uuid ) ||
			! self::enabled( Agent_Access_Scope::get( $user_id, $uuid ) ) ) {
			return $response;
		}
		$post = get_post( $id );
		if ( ! $post || 'wp_block' !== $post->post_type || (int) $post->post_author === $user_id ||
			in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return $response;
		}

		// Don't let parameter precedence redirect a grant or change ownership/status.
		if ( (string) $request->get_param( 'id' ) !== (string) $id ||
			( ! $preview && ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) &&
			array_diff( array_keys( $request->get_params() ), array( 'id', 'title', 'content', 'excerpt', 'context', '_locale', '_fields', 'rest_route' ) ) ) ) {
			return new WP_Error( 'agent_shared_pattern_fields', __( 'Shared pattern edits may only change title, content, or excerpt.', 'botcreds-agent-access' ), array( 'status' => 403 ) );
		}

		self::$stack[ count( self::$stack ) - 1 ] = array( $id, $user_id, get_current_blog_id() );
		return $response;
	}

	/**
	 * Close the grant after the route runs.
	 *
	 * @param mixed           $response Current response.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  REST request.
	 * @return mixed
	 */
	public static function end( $response, $handler, $request ) {
		array_pop( self::$stack );
		return $response;
	}

	/**
	 * Apply the open grant to capability checks.
	 *
	 * @param array   $allcaps User capabilities.
	 * @param array   $caps    Required primitive capabilities.
	 * @param array   $args    Capability check arguments.
	 * @param WP_User $user    User being checked.
	 * @return array
	 */
	public static function caps( $allcaps, $caps, $args, $user ) {
		$grant = end( self::$stack );
		if ( $grant && in_array( $args[0], array( 'edit_post', 'edit_block', 'read_post', 'read_block' ), true ) &&
			(int) ( $args[2] ?? 0 ) === $grant[0] && (int) $user->ID === $grant[1] &&
			get_current_user_id() === $grant[1] && get_current_blog_id() === $grant[2] &&
			(int) $user->get_site_id() === $grant[2] ) {
			if ( in_array( 'edit_others_posts', $caps, true ) ) {
				$allcaps['edit_others_posts'] = true;
			}
			if ( in_array( $args[0], array( 'read_post', 'read_block' ), true ) && in_array( 'read_private_posts', $caps, true ) ) {
				$allcaps['read_private_posts'] = true;
			}
		}
		return $allcaps;
	}
}
