<?php
/**
 * Credential Guard — keep managed credentials inside the controls set for them.
 *
 * Scope, approval, content policy, rate limits and logging all run on REST
 * hooks and apply to a recognized credential. This class recognizes managed
 * credentials, refuses them where those hooks do not run, and stops them from
 * changing the account or credential that the controls are attached to.
 *
 * @package BotCreds Agent Access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Identifies managed application passwords and blocks ways around their limits.
 */
class Agent_Access_Credential_Guard {

	/**
	 * User fields that would give a credential's holder another way to sign in,
	 * or a different set of capabilities.
	 */
	const PROTECTED_USER_FIELDS = array( 'password', 'email', 'roles' );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'reject_xmlrpc' ), 10, 3 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'enforce' ), 4, 3 );
	}

	/**
	 * Whether an application password is managed by this plugin.
	 *
	 * The name alone is not enough: core lets the password's own user rename it.
	 * The settings stored against the UUID survive a rename.
	 *
	 * @param int   $user_id The password's user ID.
	 * @param array $item    The application password item.
	 * @return bool
	 */
	public static function is_managed( $user_id, $item ) {
		if ( ! is_array( $item ) || empty( $item['uuid'] ) ) {
			return false;
		}
		if ( isset( $item['name'] ) && AGENT_ACCESS_APP_PASSWORD_NAME === $item['name'] ) {
			return true;
		}
		$prefixes = array(
			Agent_Access_Scope::META_PREFIX,
			Agent_Access_Approval_Queue::META_PREFIX,
			Agent_Access_Content_Policy::META_PREFIX,
			Agent_Access_Rate_Limiter::META_PREFIX,
		);
		foreach ( $prefixes as $prefix ) {
			if ( metadata_exists( 'user', (int) $user_id, $prefix . $item['uuid'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse managed credentials over XML-RPC, where no control is enforced.
	 *
	 * @param WP_Error $error Error object that fails the sign-in when filled.
	 * @param WP_User  $user  The user signing in.
	 * @param array    $item  The application password item.
	 */
	public static function reject_xmlrpc( $error, $user, $item ) {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && self::is_managed( $user->ID, $item ) ) {
			$error->add( 'agent_access_rest_only', __( 'Agent Access credentials only work with the REST API.', 'botcreds-agent-access' ) );
		}
	}

	/**
	 * Block writes that would let a managed credential escape its limits.
	 *
	 * Applies to every scope, including full write access.
	 *
	 * @param mixed           $result  The current dispatch result.
	 * @param WP_REST_Server  $server  The REST server.
	 * @param WP_REST_Request $request The REST request.
	 * @return mixed
	 */
	public static function enforce( $result, $server, $request ) {
		if ( null !== $result || in_array( strtoupper( $request->get_method() ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $result;
		}
		if ( ! Agent_Access_Activity_Log::get_authenticated_botcreds_uuid() ) {
			return $result;
		}

		// Core matches routes without regard to case.
		$route = strtolower( $request->get_route() );

		if ( preg_match( '#^/wp/v2/users/[^/]+/application-passwords(?:/|$)#', $route ) ) {
			return self::error( __( 'Agent credentials cannot create, change or delete application passwords.', 'botcreds-agent-access' ) );
		}

		if ( preg_match( '#^/wp/v2/users(?:/|$)#', $route ) ) {
			foreach ( self::PROTECTED_USER_FIELDS as $field ) {
				if ( $request->has_param( $field ) ) {
					return self::error( __( 'Agent credentials cannot create users or change passwords, email addresses or roles.', 'botcreds-agent-access' ) );
				}
			}
		}

		// Installing or activating any plugin would let it remove these limits, so
		// managed credentials cannot change plugins at all.
		if ( preg_match( '#^/wp/v2/plugins(?:/|$)#', $route ) ) {
			return self::error( __( 'Agent credentials cannot install, activate, deactivate or delete plugins.', 'botcreds-agent-access' ) );
		}

		return $result;
	}

	/**
	 * Build the 403 response.
	 *
	 * Returned as a response, not a WP_Error: WordPress 7.2 fails with a fatal
	 * error when a request inside a batch is short-circuited with a WP_Error.
	 *
	 * @param string $message The error message.
	 * @return WP_REST_Response
	 */
	private static function error( $message ) {
		return rest_convert_error_to_response( new WP_Error( 'agent_credential_protected', $message, array( 'status' => 403 ) ) );
	}
}
