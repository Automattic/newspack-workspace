<?php
/**
 * The Newspack AI settings screens: a start page, the connections list and the house rules.
 *
 * @package BotCreds Agent Access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the settings page, its script and the REST routes it reads and writes.
 */
class Agent_Access_Settings {

	/**
	 * Admin page slug.
	 */
	const PAGE = 'newspack-ai';

	/**
	 * REST namespace, shared with the plugin's other routes.
	 */
	const NAMESPACE = 'agent-access/v1';

	/**
	 * Hook suffix of the page, so the app loads there and nowhere else.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Plugin API, for revoking a connection the same way the profile screen does.
	 *
	 * @var Agent_Access_API
	 */
	private $api;

	/**
	 * Constructor.
	 *
	 * @param Agent_Access_API $api Plugin API.
	 */
	public function __construct( Agent_Access_API $api ) {
		$this->api = $api;
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Add the page under the Newspack menu when Newspack is active, or under Tools.
	 */
	public function add_page() {
		// Newspack hides its menu items until setup is finished, so the page waits under Tools until then.
		$newspack_ready = menu_page_url( 'newspack-dashboard', false ) && get_option( 'newspack_setup_complete' );
		$parent         = $newspack_ready ? 'newspack-dashboard' : 'tools.php';
		$this->hook_suffix = (string) add_submenu_page(
			$parent,
			__( 'Newspack AI', 'botcreds-agent-access' ),
			__( 'Newspack AI', 'botcreds-agent-access' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * The React app mounts here.
	 */
	public function render_page() {
		if ( ! file_exists( AGENT_ACCESS_PLUGIN_DIR . 'dist/settings.asset.php' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This page needs its scripts built. Run the plugin build, then reload.', 'botcreds-agent-access' ) . '</p></div>';
			return;
		}
		echo '<div id="newspack-ai-settings"></div>';
	}

	/**
	 * Enqueue the app on its own page only.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}
		$asset_file = AGENT_ACCESS_PLUGIN_DIR . 'dist/settings.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		wp_enqueue_script( 'agent-access-settings', AGENT_ACCESS_PLUGIN_URL . 'dist/settings.js', $asset['dependencies'], $asset['version'], true );
		if ( file_exists( AGENT_ACCESS_PLUGIN_DIR . 'dist/settings.css' ) ) {
			wp_enqueue_style( 'agent-access-settings', AGENT_ACCESS_PLUGIN_URL . 'dist/settings.css', array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( 'agent-access-settings', 'rtl', 'replace' );
		}
		wp_set_script_translations( 'agent-access-settings', 'botcreds-agent-access', AGENT_ACCESS_PLUGIN_DIR . 'languages' );
		wp_localize_script(
			'agent-access-settings',
			'newspackAiSettings',
			array(
				'imagesUrl'  => AGENT_ACCESS_PLUGIN_URL . 'assets/images/',
				// Connecting still happens on the profile screen until sign-in from the app is built.
				'connectUrl' => admin_url( 'profile.php#agent-access' ),
			)
		);
	}

	/**
	 * Register the routes.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/settings/connections',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => array( $this, 'can_manage' ),
				'callback'            => array( $this, 'get_connections' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings/connections/(?P<user_id>[1-9]\d*)/approve',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( $this, 'can_manage_user' ),
				'callback'            => array( $this, 'approve_connection' ),
				'args'                => array(
					'user_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					// The connection the administrator saw, so a newer one isn't acted on by mistake.
					'uuid'    => array(
						'type'     => 'string',
						'format'   => 'uuid',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings/connections/(?P<user_id>[1-9]\d*)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'permission_callback' => array( $this, 'can_manage_user' ),
				'callback'            => array( $this, 'remove_connection' ),
				'args'                => array(
					'user_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					// The connection the administrator saw, so a newer one isn't acted on by mistake.
					'uuid'    => array(
						'type'     => 'string',
						'format'   => 'uuid',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings/rules',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => array( $this, 'can_manage' ),
					'callback'            => array( $this, 'get_rules' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'permission_callback' => array( $this, 'can_manage' ),
					'callback'            => array( $this, 'update_rules' ),
					'args'                => array(
						'require_approval' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Only a person signed in as an administrator manages connections. An agent
	 * credential never does, even one on an administrator's account or one
	 * granted manage_options, so it can't approve itself or turn approval off.
	 */
	public function can_manage() {
		if ( ! current_user_can( 'manage_options' ) || in_array( Agent_Access_Role::ROLE_SLUG, wp_get_current_user()->roles, true ) ) {
			return false;
		}
		if ( null !== Agent_Access_Scope::get_slugs_for_current_request() || ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) ) {
			return false;
		}
		return (int) wp_validate_auth_cookie( '', 'logged_in' ) === get_current_user_id();
	}

	/**
	 * An administrator who can also edit the person whose connection it is.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function can_manage_user( $request ) {
		return $this->can_manage() && current_user_can( 'edit_user', (int) $request['user_id'] );
	}

	/**
	 * Every person with a connection, one row each.
	 */
	public function get_connections() {
		$items = array();
		$users = get_users(
			array(
				'number'       => -1,
				// Only people with an application password can have a connection.
				'meta_key'     => '_application_passwords', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			)
		);
		foreach ( $users as $user ) {
			$existing = $this->api->get_existing_password( $user->ID );
			if ( ! $existing || ! current_user_can( 'edit_user', $user->ID ) ) {
				continue;
			}
			$scope   = Agent_Access_Scope::get( $user->ID, $existing['uuid'] );
			$items[] = array(
				'id'         => (string) $user->ID,
				'uuid'       => $existing['uuid'],
				'person'     => $user->display_name,
				'editUrl'    => get_edit_user_link( $user->ID ) . '#agent-access',
				'job'        => self::get_job( $scope ),
				'scopeLabel' => Agent_Access_Scope::get_label( $scope ),
				'status'     => Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $user->ID, $existing['uuid'] ) ? 'pending' : 'active',
				'connected'  => gmdate( 'c', (int) $existing['created'] ),
				'lastUsed'   => empty( $existing['last_used'] ) ? null : gmdate( 'c', (int) $existing['last_used'] ),
			);
		}
		return rest_ensure_response( $items );
	}

	/**
	 * Name the job a connection's scope matches, or 'custom' when it matches none.
	 *
	 * @param array $scope The connection's scope.
	 * @return string One of look, revenue, titles or custom.
	 */
	public static function get_job( $scope ) {
		if ( in_array( '__read_only__', $scope, true ) ) {
			return in_array( true, Agent_Access_Woo_Read::configured( $scope ), true ) ? 'revenue' : 'look';
		}
		if ( Agent_Access_Yoast_SEO::has_scope( $scope ) ) {
			return 'titles';
		}
		return 'custom';
	}

	/**
	 * Approve a connection that is waiting for approval.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function approve_connection( $request ) {
		$user_id  = (int) $request['user_id'];
		$existing = $this->get_seen_connection( $user_id, $request['uuid'] );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( Agent_Access_Approval_Queue::STATUS_PENDING !== Agent_Access_Approval_Queue::get_status( $user_id, $existing['uuid'] ) ) {
			return new WP_Error( 'agent_access_not_pending', __( 'This connection is already approved.', 'botcreds-agent-access' ), array( 'status' => 409 ) );
		}
		Agent_Access_Approval_Queue::approve( $user_id, $existing['uuid'] );
		do_action(
			'agent_access_audit',
			'credential_approved',
			array(
				'username'    => get_userdata( $user_id )->user_login,
				'approved_by' => wp_get_current_user()->user_login,
			)
		);
		return rest_ensure_response( array( 'approved' => true ) );
	}

	/**
	 * Remove a connection and what it was given.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function remove_connection( $request ) {
		$user_id  = (int) $request['user_id'];
		$existing = $this->get_seen_connection( $user_id, $request['uuid'] );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		$result = $this->api->revoke_password( $user_id );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'agent_access_not_found' === $result->get_error_code() ? 404 : 500 ) );
			return $result;
		}
		// Clear what the connection was given, as rejecting a pending one does.
		Agent_Access_Scope::delete( $user_id, $existing['uuid'] );
		Agent_Access_Rate_Limiter::delete( $user_id, $existing['uuid'] );
		Agent_Access_Content_Policy::delete( $user_id, $existing['uuid'] );
		Agent_Access_Approval_Queue::delete( $user_id, $existing['uuid'] );
		// The site management grant belongs to the person, not the credential, so it goes too.
		delete_user_meta( $user_id, Agent_Access_Site_Management::meta_key() );
		do_action(
			'agent_access_audit',
			'app_password_revoked',
			array(
				'username'     => get_userdata( $user_id )->user_login,
				'revoked_by'   => wp_get_current_user()->user_login,
				'admin_action' => true,
			)
		);
		return rest_ensure_response( array( 'removed' => true ) );
	}

	/**
	 * The person's connection, if it is still the one the administrator saw.
	 *
	 * @param int    $user_id The person.
	 * @param string $uuid    The connection the administrator acted on.
	 * @return array|WP_Error The connection, or why it can't be acted on.
	 */
	private function get_seen_connection( $user_id, $uuid ) {
		$existing = $this->api->get_existing_password( $user_id );
		if ( ! $existing ) {
			return new WP_Error( 'agent_access_not_found', __( 'This connection was removed.', 'botcreds-agent-access' ), array( 'status' => 404 ) );
		}
		if ( $existing['uuid'] !== $uuid ) {
			return new WP_Error( 'agent_access_changed', __( 'This connection changed. Check what it can do now before you act on it.', 'botcreds-agent-access' ), array( 'status' => 409 ) );
		}
		return $existing;
	}

	/**
	 * The site-wide rules every connection follows.
	 */
	public function get_rules() {
		return rest_ensure_response( array( 'require_approval' => Agent_Access_Approval_Queue::is_required() ) );
	}

	/**
	 * Save the site-wide rules.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function update_rules( $request ) {
		Agent_Access_Approval_Queue::set_required( (bool) $request['require_approval'] );
		return $this->get_rules();
	}
}
