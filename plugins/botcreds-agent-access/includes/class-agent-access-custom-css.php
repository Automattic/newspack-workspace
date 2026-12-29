<?php
/**
 * Opt-in stylesheet for basic agent-authored visual adjustments.
 *
 * @package BotCreds Agent Access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opt-in stylesheet route and front-end output.
 */
class Agent_Access_Custom_CSS {
	const FIELD  = 'agent_custom_css';
	const OPTION = 'agent_access_custom_css';
	const ROUTE  = '/agent-access/v1/custom-css';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 100 );
	}

	/**
	 * Register the custom CSS REST route.
	 */
	public static function register_route() {
		register_rest_route(
			'agent-access/v1',
			'/custom-css',
			array(
				'methods'             => 'GET, PUT',
				'permission_callback' => array( __CLASS__, 'permissions' ),
				'callback'            => array( __CLASS__, 'handle' ),
			)
		);
	}

	/**
	 * Require an explicit grant and a Full Agent Access credential.
	 *
	 * @return true|WP_Error
	 */
	public static function permissions() {
		$identity = Agent_Access_Connection::permissions();
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}

		$user = wp_get_current_user();
		$scope = Agent_Access_Scope::get( $user->ID, Agent_Access_Activity_Log::get_authenticated_botcreds_uuid() );
		if ( in_array( Agent_Access_Role::ROLE_SLUG, $user->roles, true ) &&
			Agent_Access_Site_Management::is_enabled( $user->ID, self::FIELD ) &&
			in_array( '*', $scope, true ) &&
			! in_array( '__read_only__', $scope, true ) &&
			! Agent_Access_Yoast_SEO::has_scope( $scope ) ) {
			return true;
		}

		return new WP_Error( 'agent_custom_css_forbidden', __( 'Custom CSS requires an explicit administrator grant and a Full Agent Access credential.', 'botcreds-agent-access' ), array( 'status' => 403 ) );
	}

	/**
	 * Limit this beta to basic CSS rules: no HTML, at-rules, functions, escapes
	 * or quoted strings. These restrictions exclude external resource loads and
	 * prevent a stored stylesheet from breaking out of the inline style tag.
	 *
	 * @param mixed $css Candidate stylesheet.
	 * @return bool
	 */
	public static function valid( $css ) {
		return is_string( $css ) && strlen( $css ) <= 8192 &&
			! preg_match( '/[^\x09\x0a\x0d\x20-\x7e]/', $css ) &&
			false === strpbrk( $css, "<@()\\\"'" );
	}

	/**
	 * Read or replace the plugin's stylesheet, never the theme's stylesheet.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( $request ) {
		if ( 'PUT' === $request->get_method() ) {
			$body = $request->get_json_params();
			if ( ! is_array( $body ) || array( 'css' ) !== array_keys( $body ) || ! self::valid( $body['css'] ) ) {
				return new WP_Error( 'agent_custom_css_invalid', __( 'Send only a css string (up to 8 KB). This beta allows basic CSS rules, without HTML, at-rules, functions, quotes, or escapes.', 'botcreds-agent-access' ), array( 'status' => 400 ) );
			}

			if ( '' === $body['css'] ) {
				delete_option( self::OPTION );
			} else {
				update_option( self::OPTION, $body['css'], false );
			}

			if ( $body['css'] !== get_option( self::OPTION, '' ) ) {
				return new WP_Error( 'agent_custom_css_save_failed', __( 'Could not save the stylesheet.', 'botcreds-agent-access' ), array( 'status' => 500 ) );
			}
		}

		$response = rest_ensure_response( array( 'css' => get_option( self::OPTION, '' ) ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Print the stored stylesheet on the front end.
	 */
	public static function enqueue() {
		$css = get_option( self::OPTION, '' );
		if ( '' !== $css && self::valid( $css ) ) {
			wp_register_style( 'agent-access-custom-css', false, array(), AGENT_ACCESS_VERSION );
			wp_enqueue_style( 'agent-access-custom-css' );
			wp_add_inline_style( 'agent-access-custom-css', $css );
		}
	}
}
