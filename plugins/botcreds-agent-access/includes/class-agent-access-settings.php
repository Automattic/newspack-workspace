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
		if ( ! file_exists( AGENT_ACCESS_PLUGIN_DIR . 'dist/settings.asset.php' ) ) {
			return;
		}
		// These screens replace the plugin's own for connecting your own app. An administrator's section on someone
		// else's profile stays: it holds grants these screens don't offer. Nothing here links to the old screens.
		add_filter( 'agent_access_show_profile_section', array( $this, 'show_profile_section' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'hide_classic_screens' ), 999 );
		// The own-profile form is gone, so its handler is too. It allowed grants these screens keep for administrators.
		add_action( 'wp_ajax_agent_access_create', array( $this, 'refuse_classic_connect' ), 0 );
	}

	/**
	 * Hide the section on your own profile, where Newspack AI replaces it.
	 *
	 * @param bool    $show Whether to show the section.
	 * @param WP_User $user The profile being viewed.
	 * @return bool
	 */
	public function show_profile_section( $show, $user ) {
		return $show && get_current_user_id() !== $user->ID;
	}

	/**
	 * Send anyone still posting the old own-profile form to Newspack AI.
	 */
	public function refuse_classic_connect() {
		wp_send_json_error( array( 'message' => __( 'Connect your AI app from Newspack AI.', 'botcreds-agent-access' ) ), 403 );
	}

	/**
	 * Take the plugin's Tools page and Add Agent page out of the menu.
	 */
	public function hide_classic_screens() {
		remove_submenu_page( 'tools.php', 'agent-access' );
		remove_submenu_page( 'users.php', 'agent-access-add-agent' );
	}

	/**
	 * Add the page under the Newspack menu when Newspack is active, or under Tools.
	 */
	public function add_page() {
		// Newspack hides its menu items until setup is finished, so the page waits under Tools until then.
		// Anyone who writes can connect their own AI app. People who can't see the Newspack menu find it under Tools.
		$newspack_ready = current_user_can( 'manage_options' ) && menu_page_url( 'newspack-dashboard', false ) && get_option( 'newspack_setup_complete' );
		$parent         = $newspack_ready ? 'newspack-dashboard' : 'tools.php';
		$this->hook_suffix = (string) add_submenu_page(
			$parent,
			__( 'Newspack AI', 'botcreds-agent-access' ),
			__( 'Newspack AI', 'botcreds-agent-access' ),
			'edit_posts',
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
				'imagesUrl' => AGENT_ACCESS_PLUGIN_URL . 'assets/images/',
				'isAdmin'   => $this->can_manage(),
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
			'/settings/connections/(?P<user_id>[1-9]\d*)/details',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => array( $this, 'can_manage_user' ),
					'callback'            => array( $this, 'get_connection' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'permission_callback' => array( $this, 'can_manage_user' ),
					'callback'            => array( $this, 'update_connection' ),
					'args'                => array_merge(
						array(
							'job'        => array(
								'type'     => 'string',
								'enum'     => array( 'look', 'revenue', 'build', 'titles', 'custom' ),
								'required' => true,
							),
							'types'      => array(
								'type'    => 'array',
								'items'   => array( 'type' => 'string' ),
								'default' => array(),
							),
							'everything' => array(
								'type'    => 'boolean',
								'default' => false,
							),
							'publishing' => array(
								'type'    => 'string',
								'enum'    => array( 'draft', 'pending', 'allow' ),
								'default' => 'draft',
							),
						),
						array(
							// The connection the administrator saw, so a newer one isn't changed by mistake.
							'uuid' => array(
								'type'     => 'string',
								'format'   => 'uuid',
								'required' => true,
							),
						)
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings/me',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => array( $this, 'can_connect' ),
					'callback'            => array( $this, 'get_mine' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => array( $this, 'can_connect' ),
					'callback'            => array( $this, 'connect_mine' ),
					'args'                => array(
						'job'        => array(
							'type'     => 'string',
							'enum'     => array( 'look', 'revenue', 'build', 'titles', 'custom' ),
							'required' => true,
						),
						'types'      => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						'everything' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'publishing' => array(
							'type'    => 'string',
							'enum'    => array( 'draft', 'pending', 'allow' ),
							'default' => 'draft',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'permission_callback' => array( $this, 'can_connect' ),
					'callback'            => array( $this, 'remove_mine' ),
					'args'                => array(
						'uuid' => array(
							'type'     => 'string',
							'format'   => 'uuid',
							'required' => true,
						),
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
	 * A person signed in to the site, who writes for it, connecting their own AI app. A connection
	 * can't make another one: an agent account or credential is refused, as on the administrator routes.
	 */
	public function can_connect() {
		if ( ! current_user_can( 'edit_posts' ) || in_array( Agent_Access_Role::ROLE_SLUG, wp_get_current_user()->roles, true ) ) {
			return false;
		}
		if ( null !== Agent_Access_Scope::get_slugs_for_current_request() || ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) ) {
			return false;
		}
		return (int) wp_validate_auth_cookie( '', 'logged_in' ) === get_current_user_id();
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
				'job'        => self::get_job( $scope ),
				'everything' => in_array( '*', $scope, true ),
				'publishing' => self::get_publishing( $user->ID, $existing['uuid'], $scope ),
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
	 * @return string One of look, revenue, build, titles or custom.
	 */
	public static function get_job( $scope ) {
		if ( in_array( '__read_only__', $scope, true ) ) {
			return in_array( true, Agent_Access_Woo_Read::configured( $scope ), true ) ? 'revenue' : 'look';
		}
		if ( Agent_Access_Yoast_SEO::has_scope( $scope ) ) {
			return 'titles';
		}
		// Build means stories, pages and images and nothing more, so a connection holding other grants never reads as one.
		$writes = array_values( array_diff( $scope, array( Agent_Access_User_Directory::SCOPE ) ) );
		sort( $writes );
		return self::BUILD_TYPES === $writes ? 'build' : 'custom';
	}

	/**
	 * Whether a connection holds grants the job picker doesn't show, set on an administrator's profile screen.
	 *
	 * @param array $scope A connection's scope.
	 * @return bool
	 */
	private static function has_extra( $scope ) {
		return (bool) self::get_extra( $scope ) || in_array( Agent_Access_Woo_Read::GRANTS['customers'], $scope, true );
	}

	/**
	 * For each job, whether saving the connection with it drops some of the grants has_extra() counts, so the drawer can say so.
	 * Mirrors get_grant(): revenue keeps customer reads, build and custom keep the profile-screen grants.
	 *
	 * @param array $scope A connection's scope.
	 * @return array<string, bool>
	 */
	private static function get_extra_dropped( $scope ) {
		$extra     = (bool) self::get_extra( $scope );
		$customers = in_array( Agent_Access_Woo_Read::GRANTS['customers'], $scope, true );
		return array(
			'look'    => $extra || $customers,
			'revenue' => $extra,
			'build'   => $customers,
			'titles'  => $extra || $customers,
			'custom'  => $customers,
		);
	}

	/**
	 * The grants in a scope that the job picker doesn't set, so changing the job keeps them.
	 *
	 * @param array $scope A connection's scope.
	 * @return array
	 */
	private static function get_extra( $scope ) {
		$picked = array_merge(
			array_column( Agent_Access_Scope::get_available_post_types(), 'slug' ),
			array( '*', '__read_only__', Agent_Access_Yoast_SEO::SCOPE, Agent_Access_Yoast_SEO::LEGACY_SCOPE, Agent_Access_User_Directory::SCOPE ),
			array_values( Agent_Access_Woo_Read::GRANTS )
		);
		return array_values( array_diff( $scope, $picked ) );
	}

	/**
	 * What "Build something new" can write: stories, pages and images. Sorted, to compare with a saved scope.
	 */
	const BUILD_TYPES = array( 'attachment', 'page', 'post' );

	/**
	 * Content policy key for each publishing choice.
	 */
	const POLICIES = array(
		'draft'   => 'standard',
		'pending' => 'strict',
		'allow'   => 'open',
	);

	/**
	 * The post types a scope can write, without the plugin's other grants.
	 *
	 * @param array $scope A connection's scope.
	 * @return string[]
	 */
	private static function get_types( $scope ) {
		$available = array_column( Agent_Access_Scope::get_available_post_types(), 'slug' );
		return array_values( array_intersect( $scope, $available ) );
	}

	/**
	 * Turn a job and its choices into a scope and content policy, within what the person asking may grant.
	 *
	 * Grants set on an administrator's profile screen (author assignment, user listing, custom routes, kinds
	 * of content whose plugin is off for now, customer reads) are kept where the new job can hold them.
	 *
	 * @param WP_REST_Request $request   The job, types, everything and publishing choices.
	 * @param int             $user_id   Whose connection it is.
	 * @param array           $old_scope The connection's scope before this change, or an empty array.
	 * @return array|WP_Error Scope and policy key, or why they can't be granted.
	 */
	private function get_grant( $request, $user_id, $old_scope ) {
		$job       = $request['job'];
		$directory = in_array( Agent_Access_User_Directory::SCOPE, $old_scope, true ) ? array( Agent_Access_User_Directory::SCOPE ) : array();
		$forbidden = new WP_Error( 'agent_access_not_allowed', __( 'An administrator sets up this job for someone else. Ask one to give it to your connection.', 'botcreds-agent-access' ), array( 'status' => 403 ) );

		if ( 'look' === $job ) {
			return array( array_merge( array( '__read_only__' ), $directory ), Agent_Access_Content_Policy::DEFAULT_POLICY );
		}
		if ( 'revenue' === $job ) {
			if ( ! Agent_Access_Yoast_SEO::can_assign( $user_id ) || ! class_exists( 'WooCommerce' ) ) {
				return $forbidden;
			}
			$reads = array( Agent_Access_Woo_Read::GRANTS['orders'], Agent_Access_Woo_Read::GRANTS['subscriptions'], Agent_Access_Woo_Read::GRANTS['products'] );
			if ( in_array( Agent_Access_Woo_Read::GRANTS['customers'], $old_scope, true ) ) {
				$reads[] = Agent_Access_Woo_Read::GRANTS['customers'];
			}
			return array( array_merge( array( '__read_only__' ), $reads, $directory ), Agent_Access_Content_Policy::DEFAULT_POLICY );
		}
		if ( 'titles' === $job ) {
			if ( ! Agent_Access_Yoast_SEO::can_assign( $user_id ) ) {
				return $forbidden;
			}
			// A connection saved before the wider grant keeps the narrower one. Only the profile screen widens it.
			$legacy = in_array( Agent_Access_Yoast_SEO::LEGACY_SCOPE, $old_scope, true ) && ! in_array( Agent_Access_Yoast_SEO::SCOPE, $old_scope, true );
			return array( array_merge( array( $legacy ? Agent_Access_Yoast_SEO::LEGACY_SCOPE : Agent_Access_Yoast_SEO::SCOPE ), $directory ), Agent_Access_Content_Policy::DEFAULT_POLICY );
		}

		if ( 'allow' === $request['publishing'] && ! $this->can_manage() ) {
			return new WP_Error( 'agent_access_not_allowed', __( 'Only an administrator can let a connection publish on its own.', 'botcreds-agent-access' ), array( 'status' => 403 ) );
		}
		$available = array_column( Agent_Access_Scope::get_available_post_types(), 'slug' );
		if ( 'build' === $job ) {
			$types = array_values( array_intersect( self::BUILD_TYPES, $available ) );
		} elseif ( $request['everything'] ) {
			if ( ! $this->can_manage() ) {
				return new WP_Error( 'agent_access_not_allowed', __( 'Only an administrator can give a connection everything its person can do.', 'botcreds-agent-access' ), array( 'status' => 403 ) );
			}
			$types = array( '*' );
		} else {
			$types = array_values( array_unique( array_intersect( (array) $request['types'], $available ) ) );
			if ( count( $types ) !== count( array_unique( (array) $request['types'] ) ) ) {
				return new WP_Error( 'agent_access_invalid_types', __( 'Choose from the kinds of content listed.', 'botcreds-agent-access' ), array( 'status' => 400 ) );
			}
		}
		if ( ! $types ) {
			return new WP_Error( 'agent_access_no_types', __( 'Choose at least one thing it can change.', 'botcreds-agent-access' ), array( 'status' => 400 ) );
		}
		return array( array_merge( $types, self::get_extra( $old_scope ), $directory ), self::POLICIES[ $request['publishing'] ] );
	}

	/**
	 * What a connection can do, in the shape the screens edit it.
	 *
	 * @param int   $user_id  Whose connection it is.
	 * @param array $existing The connection.
	 * @param array $saved    The scope, policy and pending state a save just wrote. The response then says what was
	 *                        granted without reading it back, which a stale object cache can get wrong.
	 *                        The dev environment's Memcached drop-in does, in the request that wrote.
	 * @return array
	 */
	private function describe( $user_id, $existing, $saved = array() ) {
		$scope = $saved['scope'] ?? Agent_Access_Scope::get( $user_id, $existing['uuid'] );
		$job   = self::get_job( $scope );
		return array(
			'id'         => (string) $user_id,
			'uuid'       => $existing['uuid'],
			'person'     => get_userdata( $user_id )->display_name,
			'job'        => $job,
			'types'      => self::get_types( $scope ),
			'everything' => in_array( '*', $scope, true ),
			'extra'      => self::has_extra( $scope ),
			'dropsExtra' => self::get_extra_dropped( $scope ),
			'publishing' => array_key_exists( 'policy', $saved ) ? self::publishing_for( $scope, $saved['policy'] ) : self::get_publishing( $user_id, $existing['uuid'], $scope ),
			'status'     => ( $saved['pending'] ?? Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $user_id, $existing['uuid'] ) ) ? 'pending' : 'active',
			'connected'  => gmdate( 'c', (int) $existing['created'] ),
			'lastUsed'   => empty( $existing['last_used'] ) ? null : gmdate( 'c', (int) $existing['last_used'] ),
		);
	}

	/**
	 * What the person asking may grant this person, so the screens offer only that.
	 *
	 * @param int $user_id Whose connection it is.
	 * @return array
	 */
	private function get_options( $user_id ) {
		$admin_jobs = Agent_Access_Yoast_SEO::can_assign( $user_id );
		$revenue    = $admin_jobs && class_exists( 'WooCommerce' );
		return array(
			'jobs'       => array_values( array_filter( array( 'look', $revenue ? 'revenue' : '', 'build', $admin_jobs ? 'titles' : '', 'custom' ) ) ),
			'everything' => $this->can_manage(),
			'publish'    => $this->can_manage(),
			'types'      => array_map(
				function ( $type ) {
					return array(
						'value' => $type['slug'],
						'label' => $type['label'],
					);
				},
				Agent_Access_Scope::get_available_post_types()
			),
		);
	}

	/**
	 * One connection, for the administrator changing what it can do.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function get_connection( $request ) {
		$user_id  = (int) $request['user_id'];
		$existing = $this->api->get_existing_password( $user_id );
		if ( ! $existing ) {
			return new WP_Error( 'agent_access_not_found', __( 'This connection was removed.', 'botcreds-agent-access' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response(
			array(
				'connection' => $this->describe( $user_id, $existing ),
				'options'    => $this->get_options( $user_id ),
			)
		);
	}

	/**
	 * Change what a connection can do.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function update_connection( $request ) {
		$user_id  = (int) $request['user_id'];
		$existing = $this->get_seen_connection( $user_id, $request['uuid'] );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		$grant = $this->get_grant( $request, $user_id, Agent_Access_Scope::get( $user_id, $existing['uuid'] ) );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		Agent_Access_Scope::save( $user_id, $existing['uuid'], $grant[0] );
		Agent_Access_Content_Policy::save( $user_id, $existing['uuid'], $grant[1] );
		do_action(
			'agent_access_audit',
			'credential_updated',
			array(
				'username'   => get_userdata( $user_id )->user_login,
				'updated_by' => wp_get_current_user()->user_login,
				'scope'      => Agent_Access_Scope::get_label( $grant[0] ),
				'policy'     => $grant[1],
			)
		);
		return rest_ensure_response(
			array(
				'connection' => $this->describe(
					$user_id,
					$existing,
					array(
						'scope'  => $grant[0],
						'policy' => $grant[1],
					)
				),
				'options'    => $this->get_options( $user_id ),
			)
		);
	}

	/**
	 * The signed-in person's own connection, and what they may give it.
	 */
	public function get_mine() {
		$user_id  = get_current_user_id();
		$existing = $this->api->get_existing_password( $user_id );
		return rest_ensure_response(
			array(
				'connection' => $existing ? $this->describe( $user_id, $existing ) : null,
				'options'    => $this->get_options( $user_id ),
			)
		);
	}

	/**
	 * Connect the signed-in person's AI app, and hand back the one message that sets it up.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function connect_mine( $request ) {
		$user_id = get_current_user_id();
		if ( $this->api->get_existing_password( $user_id ) ) {
			return new WP_Error( 'agent_access_exists', __( 'You already have a connection. Remove it to connect again.', 'botcreds-agent-access' ), array( 'status' => 409 ) );
		}
		$grant = $this->get_grant( $request, $user_id, array() );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		$result = $this->api->create_password( $user_id );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 500 ) );
			return $result;
		}
		Agent_Access_Scope::save( $user_id, $result['uuid'], $grant[0] );
		Agent_Access_Rate_Limiter::save( $user_id, $result['uuid'], Agent_Access_Rate_Limiter::DEFAULT_TIER );
		Agent_Access_Content_Policy::save( $user_id, $result['uuid'], $grant[1] );
		$pending = Agent_Access_Approval_Queue::is_required();
		if ( $pending ) {
			Agent_Access_Approval_Queue::set_pending( $user_id, $result['uuid'] );
		}
		do_action( 'agent_access_audit', 'app_password_created', array( 'username' => wp_get_current_user()->user_login ) );

		// The same instructions the profile screen hands over, written for the AI app to read.
		$message  = 'Privately save these WordPress Application Password credentials for the specified site. Use HTTPS HTTP Basic Auth. First GET current_user_url and connection_info_url; report identity, scopes and blockers without exposing secrets. Make no writes until I request them. If your client cannot make authenticated HTTP requests, explain which connector or tool is missing:' . "\n";
		$message .= wp_json_encode( $this->api->get_connection_info( $result['password'], $user_id ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		$response = rest_ensure_response(
			array(
				'connection' => $this->describe(
					$user_id,
					array(
						'uuid'      => $result['uuid'],
						'created'   => $result['created'],
						'last_used' => null,
					),
					array(
						'scope'   => $grant[0],
						'policy'  => $grant[1],
						'pending' => $pending,
					)
				),
				'message'    => $message,
			)
		);
		// The message holds a password. It is shown once and never stored.
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Remove the signed-in person's own connection.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function remove_mine( $request ) {
		$user_id  = get_current_user_id();
		$existing = $this->get_seen_connection( $user_id, $request['uuid'] );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		return $this->forget( $user_id, $existing, false );
	}

	/**
	 * Say what a connection's posts do, so an administrator can see who can publish without opening each profile.
	 *
	 * @param int    $user_id The person's user ID.
	 * @param string $uuid    The connection's application password UUID.
	 * @param array  $scope   The connection's scope.
	 * @return string none when it can't write posts, otherwise draft, pending or allow.
	 */
	public static function get_publishing( $user_id, $uuid, $scope ) {
		return self::publishing_for( $scope, Agent_Access_Content_Policy::get( $user_id, $uuid ) );
	}

	/**
	 * What a scope and content policy mean for a connection's posts.
	 *
	 * @param array       $scope      The connection's scope.
	 * @param string|null $policy_key The connection's content policy key.
	 * @return string none when it can't write posts, otherwise draft, pending or allow.
	 */
	private static function publishing_for( $scope, $policy_key ) {
		if ( ! in_array( self::get_job( $scope ), array( 'build', 'custom' ), true ) ) {
			return 'none';
		}
		$policy = Agent_Access_Content_Policy::get_policy( $policy_key );
		return $policy ? $policy['publish_gating'] : 'draft';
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
		return $this->forget( $user_id, $existing, true );
	}

	/**
	 * Revoke a connection and clear what it was given.
	 *
	 * @param int   $user_id      Whose connection it is.
	 * @param array $existing     The connection.
	 * @param bool  $admin_action Whether an administrator removed someone else's.
	 */
	private function forget( $user_id, $existing, $admin_action ) {
		// Revoke the credential that was checked, never whichever one the person holds by now.
		$result = WP_Application_Passwords::delete_application_password( $user_id, $existing['uuid'] );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'application_password_not_found' === $result->get_error_code() ? 404 : 500 ) );
			return $result;
		}
		// Clear what the connection was given, as rejecting a pending one does.
		Agent_Access_Scope::delete( $user_id, $existing['uuid'] );
		Agent_Access_Rate_Limiter::delete( $user_id, $existing['uuid'] );
		Agent_Access_Content_Policy::delete( $user_id, $existing['uuid'] );
		Agent_Access_Approval_Queue::delete( $user_id, $existing['uuid'] );
		// Site management is stored on the person, but only a connection can use it. A new connection asks for it again.
		delete_user_meta( $user_id, Agent_Access_Site_Management::meta_key() );
		do_action(
			'agent_access_audit',
			'app_password_revoked',
			array(
				'username'     => get_userdata( $user_id )->user_login,
				'revoked_by'   => wp_get_current_user()->user_login,
				'admin_action' => $admin_action,
			)
		);
		return rest_ensure_response( array( 'removed' => true ) );
	}

	/**
	 * The person's connection, if it is still the one the person acting saw.
	 *
	 * @param int    $user_id Whose connection it is.
	 * @param string $uuid    The connection that was seen.
	 * @return array|WP_Error The connection, or why it can't be acted on.
	 */
	private function get_seen_connection( $user_id, $uuid ) {
		$existing = $this->api->get_existing_password( $user_id );
		if ( ! $existing ) {
			return new WP_Error( 'agent_access_not_found', __( 'This connection was removed.', 'botcreds-agent-access' ), array( 'status' => 404 ) );
		}
		if ( $existing['uuid'] !== $uuid ) {
			return new WP_Error( 'agent_access_changed', __( 'This connection changed since it was shown. Check what it can do now.', 'botcreds-agent-access' ), array( 'status' => 409 ) );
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
