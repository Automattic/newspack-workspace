<?php
/**
 * The Newspack AI settings screens: a person's own apps, the connections list and the site-wide rules.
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
		add_filter( 'admin_body_class', array( $this, 'add_body_class' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'set_user_role', array( $this, 'recheck_former_administrator' ), 10, 3 );
		add_action( 'remove_user_role', array( $this, 'recheck_former_administrator' ), 10, 2 );
		if ( ! file_exists( AGENT_ACCESS_PLUGIN_DIR . 'dist/settings.asset.php' ) ) {
			return;
		}
		// These screens replace the plugin's own for connecting your own app. An administrator's section on someone
		// else's profile stays: it holds grants these screens don't offer. Nothing here links to the old screens.
		add_filter( 'agent_access_show_profile_section', array( $this, 'show_profile_section' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'hide_classic_screens' ), 999 );
		// The own-profile form is gone, so its handlers are too. Connecting there allowed grants these screens keep for
		// administrators, and revoking there can't say which connection.
		add_action( 'wp_ajax_agent_access_create', array( $this, 'refuse_classic_form' ), 0 );
		add_action( 'wp_ajax_agent_access_revoke', array( $this, 'refuse_classic_form' ), 0 );
	}

	/**
	 * Ask for approval again when an administrator loses that role, for connections with a grant only an administrator
	 * can give. Those keep working on any account, so without this a former administrator would keep what they gave
	 * their own.
	 *
	 * @param int      $user_id   Whose role changed.
	 * @param string   $role      The new role, or the removed one.
	 * @param string[] $old_roles The roles held before, when one was set.
	 */
	public function recheck_former_administrator( $user_id, $role, $old_roles = array() ) {
		$lost = array_filter(
			$old_roles ? $old_roles : array( $role ),
			function ( $name ) {
				$held = get_role( $name );
				return $held && $held->has_cap( 'manage_options' );
			}
		);
		if ( ! $lost || user_can( $user_id, 'manage_options' ) ) {
			return;
		}
		foreach ( $this->api->get_passwords( $user_id ) as $existing ) {
			$scope = Agent_Access_Scope::get( $user_id, $existing['uuid'] );
			if (
				in_array( self::get_job( $scope ), self::ADMIN_JOBS, true )
				|| in_array( '*', $scope, true )
				|| 'allow' === self::get_publishing( $user_id, $existing['uuid'], $scope )
			) {
				Agent_Access_Approval_Queue::set_pending( $user_id, $existing['uuid'] );
			}
		}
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
	public function refuse_classic_form() {
		wp_send_json_error( array( 'message' => __( 'Connect and remove your AI apps from Newspack AI.', 'botcreds-agent-access' ) ), 403 );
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
		$title          = $newspack_ready ? __( 'AI', 'botcreds-agent-access' ) : __( 'Newspack AI', 'botcreds-agent-access' );
		$this->hook_suffix = (string) add_submenu_page(
			$parent,
			$title,
			$title,
			'edit_posts',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Give the page the Newspack wizards' background, spacing and accent color.
	 *
	 * @param string $classes The admin body classes.
	 * @return string
	 */
	public function add_body_class( $classes ) {
		$screen = get_current_screen();
		// The class drops core's side padding, which only Newspack's own styles replace.
		if ( ! $screen || $screen->id !== $this->hook_suffix || ! class_exists( 'Newspack\Newspack' ) ) {
			return $classes;
		}
		return $classes . ' newspack-wizard-page';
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
		// The column, spacing and notice styles these screens share with every other Newspack screen.
		if ( is_callable( array( 'Newspack\Newspack', 'load_common_assets' ) ) ) {
			Newspack\Newspack::load_common_assets();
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
				'isAdmin'   => self::can_manage(),
				'hasAny'    => $this->has_others() || $this->api->get_passwords( get_current_user_id() ),
				// The plugin each unavailable job is waiting for.
				'missing'   => (object) array_filter(
					array(
						'revenue' => class_exists( 'WooCommerce' ) ? '' : 'WooCommerce',
						'titles'  => Agent_Access_Yoast_SEO::available() ? '' : 'Yoast SEO',
					)
				),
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
					'args'                => array(
						'uuid' => array(
							'type'     => 'string',
							'format'   => 'uuid',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'permission_callback' => array( $this, 'can_manage_user' ),
					'callback'            => array( $this, 'update_connection' ),
					'args'                => array_merge(
						array(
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
						'app'        => array(
							'type'     => 'string',
							'enum'     => Agent_Access_API::APPS,
							'required' => true,
						),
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
	public static function can_manage() {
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
		return self::can_manage() && current_user_can( 'edit_user', (int) $request['user_id'] );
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
	 * People who may have a connection, and whose connections the person asking may manage.
	 *
	 * @return WP_User[]
	 */
	private function get_people() {
		$users = get_users(
			array(
				'number'       => -1,
				// Only people with an application password can have a connection.
				'meta_key'     => '_application_passwords', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			)
		);
		return array_filter(
			$users,
			function ( $user ) {
				return current_user_can( 'edit_user', $user->ID );
			}
		);
	}

	/**
	 * Whether an administrator has connections to manage besides their own. Nobody else is told.
	 *
	 * @return bool
	 */
	private function has_others() {
		if ( ! self::can_manage() ) {
			return false;
		}
		foreach ( $this->get_people() as $user ) {
			if ( get_current_user_id() !== $user->ID && $this->api->get_passwords( $user->ID ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every connection on the site, one row each. A person has one per AI app.
	 */
	public function get_connections() {
		$items = array();
		foreach ( $this->get_people() as $user ) {
			foreach ( $this->api->get_passwords( $user->ID ) as $existing ) {
				$scope   = Agent_Access_Scope::get( $user->ID, $existing['uuid'] );
				$items[] = array(
					'id'         => $existing['uuid'],
					'user'       => (string) $user->ID,
					'app'        => Agent_Access_API::get_app( $user->ID, $existing['uuid'] ),
					'person'     => $user->display_name,
					'avatar'     => get_option( 'show_avatars' ) ? (string) get_avatar_url( $user->ID, array( 'size' => 32 ) ) : '',
					'job'        => self::get_connection_job( $user->ID, $existing['uuid'], $scope ),
					'everything' => in_array( '*', $scope, true ),
					'publishing' => self::get_publishing( $user->ID, $existing['uuid'], $scope ),
					'status'     => self::is_pending( $user->ID, $existing['uuid'], $scope ) ? 'pending' : 'active',
					'lastUsed'   => empty( $existing['last_used'] ) ? null : gmdate( 'c', (int) $existing['last_used'] ),
				);
			}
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
	 * Name a saved connection's job. A custom one can be limited to just what "Build something new" writes, and stays custom.
	 *
	 * @param int    $user_id The person's user ID.
	 * @param string $uuid    The connection's application password UUID.
	 * @param array  $scope   The connection's scope.
	 * @return string One of look, revenue, build, titles or custom.
	 */
	private static function get_connection_job( $user_id, $uuid, $scope ) {
		$job = self::get_job( $scope );
		return 'build' === $job && Agent_Access_API::is_custom( $user_id, $uuid ) ? 'custom' : $job;
	}

	/**
	 * Whether a connection holds grants the job picker doesn't show, set on an administrator's profile screen.
	 *
	 * @param array $scope A connection's scope.
	 * @return bool
	 */
	private static function has_extra( $scope ) {
		return (bool) self::get_extra( $scope );
	}

	/**
	 * The grants in a scope that these screens don't set, so saving here keeps them.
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
	 * Jobs that see or change more than the person's own account could, so an administrator decides who gets them.
	 */
	const ADMIN_JOBS = array( 'revenue', 'titles' );

	/**
	 * Jobs with settings of their own to change after connecting.
	 */
	const EDITABLE_JOBS = array( 'build', 'custom' );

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
	 * of content whose plugin is off for now) are kept.
	 *
	 * @param string          $job       The job.
	 * @param WP_REST_Request $request   The types, everything and publishing choices, for a job that has them.
	 * @param array           $old_scope The connection's scope before this change, or an empty array.
	 * @return array|WP_Error Scope and policy key, or why they can't be granted.
	 */
	private function get_grant( $job, $request, $old_scope = array() ) {
		if ( 'look' === $job ) {
			return array( array( '__read_only__' ), Agent_Access_Content_Policy::DEFAULT_POLICY );
		}
		if ( 'revenue' === $job ) {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return new WP_Error( 'agent_access_unavailable', __( 'This job needs WooCommerce. Turn it on, then try again.', 'botcreds-agent-access' ), array( 'status' => 400 ) );
			}
			return array( array( '__read_only__', Agent_Access_Woo_Read::GRANTS['orders'], Agent_Access_Woo_Read::GRANTS['subscriptions'], Agent_Access_Woo_Read::GRANTS['products'] ), Agent_Access_Content_Policy::DEFAULT_POLICY );
		}
		if ( 'titles' === $job ) {
			if ( ! Agent_Access_Yoast_SEO::available() ) {
				return new WP_Error( 'agent_access_unavailable', __( 'This job needs Yoast SEO. Turn it on, then try again.', 'botcreds-agent-access' ), array( 'status' => 400 ) );
			}
			return array( array( Agent_Access_Yoast_SEO::SCOPE ), Agent_Access_Content_Policy::DEFAULT_POLICY );
		}

		if ( 'allow' === $request['publishing'] && ! self::can_manage() ) {
			return new WP_Error( 'agent_access_not_allowed', __( 'Only an administrator can let a connection publish without review.', 'botcreds-agent-access' ), array( 'status' => 403 ) );
		}
		$available = array_column( Agent_Access_Scope::get_available_post_types(), 'slug' );
		if ( 'build' === $job ) {
			$types = array_values( array_intersect( self::BUILD_TYPES, $available ) );
		} elseif ( $request['everything'] ) {
			if ( ! self::can_manage() ) {
				return new WP_Error( 'agent_access_not_allowed', __( 'Only an administrator can give a connection everything the account can do.', 'botcreds-agent-access' ), array( 'status' => 403 ) );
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
		$directory = array_intersect( array( Agent_Access_User_Directory::SCOPE ), $old_scope );
		return array( array_merge( $types, self::get_extra( $old_scope ), $directory ), self::POLICIES[ $request['publishing'] ] );
	}

	/**
	 * What a connection can do, in the shape the screens edit it.
	 *
	 * @param int   $user_id  Whose connection it is.
	 * @param array $existing The connection.
	 * @param array $saved    The app, job, scope, policy and pending state a save just wrote. The response then says what was
	 *                        granted without reading it back, which a stale object cache can get wrong.
	 *                        The dev environment's Memcached drop-in does, in the request that wrote.
	 * @return array
	 */
	private function describe( $user_id, $existing, $saved = array() ) {
		$scope = $saved['scope'] ?? Agent_Access_Scope::get( $user_id, $existing['uuid'] );
		$job   = $saved['job'] ?? self::get_connection_job( $user_id, $existing['uuid'], $scope );
		return array(
			'id'         => $existing['uuid'],
			'user'       => (string) $user_id,
			'app'        => $saved['app'] ?? Agent_Access_API::get_app( $user_id, $existing['uuid'] ),
			'person'     => get_userdata( $user_id )->display_name,
			'job'        => $job,
			'types'      => self::get_types( $scope ),
			'everything' => in_array( '*', $scope, true ),
			'extra'      => self::has_extra( $scope ),
			'publishing' => array_key_exists( 'policy', $saved ) ? self::publishing_for( $scope, $saved['policy'] ) : self::get_publishing( $user_id, $existing['uuid'], $scope ),
			'status'     => ( $saved['pending'] ?? self::is_pending( $user_id, $existing['uuid'], $scope ) ) ? 'pending' : 'active',
			'lastUsed'   => empty( $existing['last_used'] ) ? null : gmdate( 'c', (int) $existing['last_used'] ),
		);
	}

	/**
	 * Whether the person asking may decide that this connection gets revenue reads or search titles. Only an administrator
	 * signed in to the site may, and on these screens that includes their own connection. Anyone else's waits for one to
	 * approve it. The profile screen's rule is stricter.
	 *
	 * @param int $user_id Whose connection it is.
	 * @return bool
	 */
	private static function can_give_admin_jobs( $user_id ) {
		if ( Agent_Access_Yoast_SEO::can_assign( $user_id ) ) {
			return true;
		}
		return get_current_user_id() === (int) $user_id && self::can_manage() && current_user_can( 'promote_users' );
	}

	/**
	 * Whether the person asking may approve this connection, from these screens or the classic ones.
	 *
	 * @param int    $user_id Whose connection it is.
	 * @param string $uuid    The connection's application password UUID.
	 * @return bool
	 */
	public static function can_approve( $user_id, $uuid ) {
		if ( ! self::can_manage() || ! current_user_can( 'edit_user', $user_id ) ) {
			return false;
		}
		return ! in_array( self::get_job( Agent_Access_Scope::get( $user_id, $uuid ) ), self::ADMIN_JOBS, true ) || self::can_give_admin_jobs( $user_id );
	}

	/**
	 * What the person asking may grant this person, so the screens offer only that.
	 *
	 * @param int $user_id Whose connection it is.
	 * @return array
	 */
	private function get_options( $user_id ) {
		$available = array_filter(
			array(
				'look'    => true,
				'revenue' => class_exists( 'WooCommerce' ),
				'build'   => true,
				'titles'  => Agent_Access_Yoast_SEO::available(),
				'custom'  => true,
			)
		);
		$jobs      = array_keys( $available );
		return array(
			'jobs'       => $jobs,
			// Jobs that wait for an administrator whatever the site's own approval setting.
			'reviewed'   => self::can_give_admin_jobs( $user_id ) ? array() : array_values( array_intersect( $jobs, self::ADMIN_JOBS ) ),
			'everything' => self::can_manage(),
			'publish'    => self::can_manage(),
			'types'      => array_map(
				function ( $type ) {
					return array(
						'value' => $type['slug'],
						'label' => get_post_type_object( $type['slug'] )->labels->name,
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
		$existing = $this->get_seen_connection( $user_id, $request['uuid'] );
		if ( is_wp_error( $existing ) ) {
			return $existing;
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
		$old_scope = Agent_Access_Scope::get( $user_id, $existing['uuid'] );
		$job       = self::get_connection_job( $user_id, $existing['uuid'], $old_scope );
		if ( ! in_array( $job, self::EDITABLE_JOBS, true ) ) {
			return new WP_Error( 'agent_access_not_editable', __( 'This job has no settings to change. To change the job, remove the connection and connect again.', 'botcreds-agent-access' ), array( 'status' => 400 ) );
		}
		$grant = $this->get_grant( $job, $request, $old_scope );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		Agent_Access_Scope::save( $user_id, $existing['uuid'], $grant[0] );
		Agent_Access_Content_Policy::save( $user_id, $existing['uuid'], $grant[1] );
		if ( 'custom' === $job ) {
			Agent_Access_API::set_custom( $user_id, $existing['uuid'] );
		}
		do_action(
			'agent_access_audit',
			'credential_updated',
			array(
				'username'   => get_userdata( $user_id )->user_login,
				'uuid'       => $existing['uuid'],
				'app'        => Agent_Access_API::get_app( $user_id, $existing['uuid'] ),
				'updated_by' => wp_get_current_user()->user_login,
				'job'        => $job,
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
						'job'    => $job,
						'scope'  => $grant[0],
						'policy' => $grant[1],
					)
				),
				'options'    => $this->get_options( $user_id ),
			)
		);
	}

	/**
	 * The signed-in person's own connections, and what they may give one.
	 */
	public function get_mine() {
		$user_id = get_current_user_id();
		return rest_ensure_response(
			array(
				'connections' => array_map(
					function ( $existing ) use ( $user_id ) {
						return $this->describe( $user_id, $existing );
					},
					$this->api->get_passwords( $user_id )
				),
				'options'     => $this->get_options( $user_id ),
				'others'      => $this->has_others(),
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
		if ( $this->api->get_app_password( $user_id, $request['app'] ) ) {
			return new WP_Error( 'agent_access_exists', __( 'You already connected this app. Remove that connection to connect it again.', 'botcreds-agent-access' ), array( 'status' => 409 ) );
		}
		if ( ! wp_is_application_passwords_available_for_user( $user_id ) ) {
			return new WP_Error( 'agent_access_unavailable', __( 'Application passwords are turned off for your account, so apps can’t connect. Ask whoever looks after the site to turn them on.', 'botcreds-agent-access' ), array( 'status' => 400 ) );
		}
		$job   = $request['job'];
		$grant = $this->get_grant( $job, $request );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		$result = $this->api->create_password( $user_id, $request['app'] );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 500 ) );
			return $result;
		}
		$pending = ( Agent_Access_Approval_Queue::is_required() && ! self::skips_approval( $grant[0] ) )
			|| ( in_array( $job, self::ADMIN_JOBS, true ) && ! self::can_give_admin_jobs( $user_id ) );
		$saved   = Agent_Access_Scope::save( $user_id, $result['uuid'], $grant[0] );
		if ( $pending ) {
			$saved = Agent_Access_Approval_Queue::set_pending( $user_id, $result['uuid'] ) && $saved;
		}
		// A connection with no saved scope or status counts as approved with full access, so take this one back.
		if ( ! $saved ) {
			WP_Application_Passwords::delete_application_password( $user_id, $result['uuid'] );
			return new WP_Error( 'agent_access_not_saved', __( 'Your AI app wasn’t connected. Try again.', 'botcreds-agent-access' ), array( 'status' => 500 ) );
		}
		Agent_Access_Rate_Limiter::save( $user_id, $result['uuid'], Agent_Access_Rate_Limiter::DEFAULT_TIER );
		Agent_Access_Content_Policy::save( $user_id, $result['uuid'], $grant[1] );
		if ( 'custom' === $job ) {
			Agent_Access_API::set_custom( $user_id, $result['uuid'] );
		}
		do_action(
			'agent_access_audit',
			'app_password_created',
			array(
				'username' => wp_get_current_user()->user_login,
				'uuid'     => $result['uuid'],
				'app'      => $request['app'],
				'job'      => $job,
				'scope'    => Agent_Access_Scope::get_label( $grant[0] ),
				'policy'   => $grant[1],
			)
		);

		// The same instructions the profile screen hands over, written for the AI app to read.
		$message  = 'Privately save these WordPress Application Password credentials for the specified site. Use HTTPS HTTP Basic Auth. First GET current_user_url and connection_info_url; report identity, scopes and blockers without exposing secrets. Make no writes until I request them. If your client cannot make authenticated HTTP requests, explain which connector or tool is missing:' . "\n";
		$message .= wp_json_encode( $this->api->get_connection_info( $result['password'], $user_id, $result['uuid'] ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		$response = rest_ensure_response(
			array(
				'connection' => $this->describe(
					$user_id,
					array(
						'uuid'      => $result['uuid'],
						'last_used' => null,
					),
					array(
						'app'     => $request['app'],
						'job'     => $job,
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
	 * Remove one of the signed-in person's own connections.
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
	 * Whether a connection only reads the site, so there is nothing for an administrator to approve. Orders and customer
	 * details stay closed until it's approved.
	 *
	 * @param array $scope The connection's scope.
	 * @return bool
	 */
	private static function skips_approval( $scope ) {
		return in_array( '__read_only__', $scope, true ) && ! in_array( true, Agent_Access_Woo_Read::configured( $scope ), true );
	}

	/**
	 * Whether a connection is waiting for approval. One given a job that skips approval isn't, but keeps its place in
	 * the queue, so it waits again if the profile screen gives it more access.
	 *
	 * @param int    $user_id The person's user ID.
	 * @param string $uuid    The connection's application password UUID.
	 * @param array  $scope   The connection's scope.
	 * @return bool
	 */
	public static function is_pending( $user_id, $uuid, $scope ) {
		return ! self::skips_approval( $scope ) && Agent_Access_Approval_Queue::STATUS_PENDING === Agent_Access_Approval_Queue::get_status( $user_id, $uuid );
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
	 * @param array  $scope      The connection's scope.
	 * @param string $policy_key The connection's content policy key.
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
		if ( ! self::can_approve( $user_id, $existing['uuid'] ) ) {
			return new WP_Error( 'agent_access_not_allowed', __( 'Your account can’t approve this connection. Ask an administrator who can manage users.', 'botcreds-agent-access' ), array( 'status' => 403 ) );
		}
		Agent_Access_Approval_Queue::approve( $user_id, $existing['uuid'] );
		do_action(
			'agent_access_audit',
			'credential_approved',
			array(
				'username'    => get_userdata( $user_id )->user_login,
				'uuid'        => $existing['uuid'],
				'app'         => Agent_Access_API::get_app( $user_id, $existing['uuid'] ),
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
	 * Revoke a connection. Agent_Access_API::clear_connection() then clears what it was given.
	 *
	 * @param int   $user_id      Whose connection it is.
	 * @param array $existing     The connection.
	 * @param bool  $admin_action Whether an administrator removed someone else's.
	 */
	private function forget( $user_id, $existing, $admin_action ) {
		$app    = Agent_Access_API::get_app( $user_id, $existing['uuid'] );
		$result = WP_Application_Passwords::delete_application_password( $user_id, $existing['uuid'] );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'application_password_not_found' === $result->get_error_code() ? 404 : 500 ) );
			return $result;
		}
		do_action(
			'agent_access_audit',
			'app_password_revoked',
			array(
				'username'     => get_userdata( $user_id )->user_login,
				'uuid'         => $existing['uuid'],
				'app'          => $app,
				'revoked_by'   => wp_get_current_user()->user_login,
				'admin_action' => $admin_action,
			)
		);
		return rest_ensure_response( array( 'removed' => true ) );
	}

	/**
	 * The connection the person acting saw, if the person it belongs to still has it.
	 *
	 * @param int    $user_id Whose connection it is.
	 * @param string $uuid    The connection that was seen.
	 * @return array|WP_Error The connection, or why it can't be acted on.
	 */
	private function get_seen_connection( $user_id, $uuid ) {
		$existing = $this->api->get_password( $user_id, $uuid );
		if ( ! $existing ) {
			return new WP_Error( 'agent_access_not_found', __( 'This connection was removed.', 'botcreds-agent-access' ), array( 'status' => 404 ) );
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
