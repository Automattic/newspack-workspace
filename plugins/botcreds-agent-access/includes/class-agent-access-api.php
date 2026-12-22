<?php
/**
 * Agent Access Application Password management.
 *
 * @package Agent Access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Application password creation and management for agents.
 */
class Agent_Access_API {

	/**
	 * The AI apps a person can connect, each with its own connection.
	 */
	const APPS = array( 'claude', 'chatgpt' );

	const APP_META_PREFIX = '_agent_access_app_';

	/**
	 * User meta prefix marking a connection made as a custom job, followed by its uuid.
	 */
	const CUSTOM_META_PREFIX = '_agent_access_custom_';

	/**
	 * Create an Agent Access Application Password for the given user (defaults to current user).
	 *
	 * @param int|null $user_id Optional. User ID. Defaults to current user.
	 * @param string   $app     Optional. The AI app it's for, one of APPS. Each app can have its own; without one, the
	 *                          person can't have any other.
	 * @return array{password: string, uuid: string, created: int}|WP_Error
	 */
	public function create_password( $user_id = null, $app = '' ) {
		$user_id  = $user_id ? (int) $user_id : get_current_user_id();
		$existing = $app ? $this->get_app_password( $user_id, $app ) : $this->get_existing_password( $user_id );

		if ( $existing ) {
			return new WP_Error(
				'agent_access_exists',
				__( 'An agent Application Password already exists. Revoke it first before creating a new one.', 'botcreds-agent-access' )
			);
		}

		$result = WP_Application_Passwords::create_new_application_password(
			$user_id,
			array(
				'name'   => AGENT_ACCESS_APP_PASSWORD_NAME,
				'app_id' => 'botcreds-agent-access',
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		list( $password, $item ) = $result;
		if ( $app ) {
			update_user_meta( $user_id, self::APP_META_PREFIX . $item['uuid'], $app );
		}

		return array(
			'password' => WP_Application_Passwords::chunk_password( $password ),
			'uuid'     => $item['uuid'],
			'created'  => $item['created'],
		);
	}

	/**
	 * Revoke the Agent Access Application Password for the given user (defaults to current user).
	 *
	 * @param int|null $user_id Optional. User ID. Defaults to current user.
	 * @param string   $uuid    Optional. Which one. Defaults to the first.
	 * @return true|WP_Error
	 */
	public function revoke_password( $user_id = null, $uuid = '' ) {
		$user_id  = $user_id ? (int) $user_id : get_current_user_id();
		$existing = $uuid ? $this->get_password( $user_id, $uuid ) : $this->get_existing_password( $user_id );

		if ( ! $existing ) {
			return new WP_Error(
				'agent_access_not_found',
				__( 'No agent Application Password found to revoke.', 'botcreds-agent-access' )
			);
		}

		$deleted = WP_Application_Passwords::delete_application_password( (int) $user_id, $existing['uuid'] );

		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		return true;
	}

	/**
	 * Get the existing Agent Access Application Password entry (without the password itself).
	 *
	 * @param int|null $user_id Optional. User ID. Defaults to current user.
	 * @return array|null The application password item or null if not found.
	 */
	public function get_existing_password( $user_id = null ) {
		$passwords = $this->get_passwords( $user_id );
		return $passwords ? $passwords[0] : null;
	}

	/**
	 * Get all of a person's Agent Access Application Password entries, one per connected AI app.
	 *
	 * @param int|null $user_id Optional. User ID. Defaults to current user.
	 * @return array[] The application password items, without the passwords themselves.
	 */
	public function get_passwords( $user_id = null ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		return array_values(
			array_filter(
				WP_Application_Passwords::get_user_application_passwords( $user_id ),
				function ( $item ) {
					return AGENT_ACCESS_APP_PASSWORD_NAME === $item['name'];
				}
			)
		);
	}

	/**
	 * Get one of a person's Agent Access Application Password entries.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Which one.
	 * @return array|null The application password item or null if not found.
	 */
	public function get_password( $user_id, $uuid ) {
		foreach ( $this->get_passwords( $user_id ) as $item ) {
			if ( $item['uuid'] === $uuid ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Get the entry a person made for an AI app.
	 *
	 * @param int    $user_id User ID.
	 * @param string $app     The app, one of APPS.
	 * @return array|null The application password item or null if not found.
	 */
	public function get_app_password( $user_id, $app ) {
		foreach ( $this->get_passwords( $user_id ) as $item ) {
			if ( self::get_app( $user_id, $item['uuid'] ) === $app ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Which AI app a connection is for.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    The application password UUID.
	 * @return string One of APPS, or empty for a connection made without choosing one.
	 */
	public static function get_app( $user_id, $uuid ) {
		return (string) get_user_meta( (int) $user_id, self::APP_META_PREFIX . $uuid, true );
	}

	/**
	 * Whether a connection was made as a custom job.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Which connection.
	 * @return bool
	 */
	public static function is_custom( $user_id, $uuid ) {
		return '1' === get_user_meta( (int) $user_id, self::CUSTOM_META_PREFIX . $uuid, true );
	}

	/**
	 * Mark a connection as a custom job.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Which connection.
	 */
	public static function set_custom( $user_id, $uuid ) {
		update_user_meta( (int) $user_id, self::CUSTOM_META_PREFIX . $uuid, '1' );
	}

	/**
	 * Clear what a connection was given, however it was revoked: here, or from WordPress's own list of passwords.
	 *
	 * @param int   $user_id User ID.
	 * @param array $item    The application password that was deleted.
	 */
	public function clear_connection( $user_id, $item ) {
		if ( AGENT_ACCESS_APP_PASSWORD_NAME !== $item['name'] ) {
			return;
		}
		$uuid = $item['uuid'];
		Agent_Access_Scope::delete( $user_id, $uuid );
		Agent_Access_Rate_Limiter::delete( $user_id, $uuid );
		Agent_Access_Content_Policy::delete( $user_id, $uuid );
		Agent_Access_Approval_Queue::delete( $user_id, $uuid );
		delete_user_meta( (int) $user_id, self::APP_META_PREFIX . $uuid );
		delete_user_meta( (int) $user_id, self::CUSTOM_META_PREFIX . $uuid );
		// Site management is stored on the person, but only a connection can use it. Once none is left, a new one asks for it again.
		if ( ! array_diff( array_column( $this->get_passwords( $user_id ), 'uuid' ), array( $uuid ) ) ) {
			delete_user_meta( (int) $user_id, Agent_Access_Site_Management::meta_key() );
		}
	}

	/**
	 * Build the connection info array for display.
	 *
	 * @param string   $password The plain-text application password.
	 * @param int|null $user_id  Optional. User ID. Defaults to current user.
	 * @param string   $uuid     Optional. Which connection the password is for. Defaults to the first.
	 * @return array{site_url: string, username: string, password: string}
	 */
	public function get_connection_info( $password, $user_id = null, $uuid = '' ) {
		$user = $user_id ? get_userdata( (int) $user_id ) : wp_get_current_user();

		$info = array(
			'site_url'            => home_url( '/' ),
			'username'            => $user->user_login,
			'password'            => $password,
			'connection_info_url' => rest_url( 'agent-access/v1/connection' ),
			'current_user_url'    => rest_url( 'wp/v2/users/me' ),
		);
		$existing = $uuid ? $this->get_password( $user->ID, $uuid ) : $this->get_existing_password( $user->ID );
		if ( $existing && in_array( Agent_Access_Authors::SCOPE, Agent_Access_Scope::get( $user->ID, $existing['uuid'] ), true ) ) {
			$info['author_assignment'] = 'Co-Authors Plus: GET /wp-json/agent-access/v1/authors/{post_id}/available?search=NAME for current author IDs; POST {"authors":[ID,...]} to /wp-json/agent-access/v1/authors/{post_id}. Ordered byline only, on already-editable content within scope. Assign last: handing off ownership may remove editing access. Do not use core author or CAP native write endpoints.';
		}
		if ( $existing && in_array( Agent_Access_User_Directory::SCOPE, Agent_Access_Scope::get( $user->ID, $existing['uuid'] ), true ) ) {
			$info['user_directory'] = 'GET /wp-json/wp/v2/users?context=view&per_page=100&page=1 to list/search users. X-WP-Total is the matching user count; X-WP-TotalPages is the page count. This permission adds no user write access.';
		}
		return $info;
	}
}
