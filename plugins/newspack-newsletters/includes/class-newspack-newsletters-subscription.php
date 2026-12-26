<?php
/**
 * Newspack Newsletters ESP-Agnostic Subscription Functionality
 *
 * @package Newspack
 */

defined( 'ABSPATH' ) || exit;

use Newspack\Newsletters\Subscription_List;
use Newspack\Newsletters\Subscription_List_Sections;
use Newspack\Newsletters\Subscription_Lists;
use Newspack\Newsletters\Reader_Activation;

/**
 * Manages Settings Subscription Class.
 */
class Newspack_Newsletters_Subscription {
	const EMAIL_VERIFIED_META    = 'newspack_newsletters_email_verified';
	const EMAIL_VERIFIED_REQUEST = 'newspack_newsletters_email_verification_request';
	const EMAIL_VERIFIED_CONFIRM = 'newspack_newsletters_email_verification';

	const WC_ENDPOINT         = 'newsletters';
	const SUBSCRIPTION_UPDATE = 'newspack_newsletters_subscription';

	const ASYNC_ACTION = 'newspack_newsletters_subscription_subscribe_contact';

	const SUBSCRIPTION_INTENT_CPT = 'np_nl_sub_intent';

	const LISTS_CACHE_PREFIX = 'newspack_newsletters_lists_';

	const MY_ACCOUNT_TITLE_OPTION = 'newspack_newsletters_my_account_title';
	const MY_ACCOUNT_INTRO_OPTION = 'newspack_newsletters_my_account_intro';
	const MY_ACCOUNT_LAYOUT_OPTION = 'newspack_newsletters_my_account_layout';

	const MY_ACCOUNT_PREMIUM_MESSAGE_OPTION      = 'newspack_newsletters_my_account_premium_message';
	const MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION   = 'newspack_newsletters_my_account_premium_link_label';
	const MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION     = 'newspack_newsletters_my_account_premium_cta_type';
	const MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION  = 'newspack_newsletters_my_account_premium_cta_product_id';
	const MY_ACCOUNT_PREMIUM_CTA_URL_OPTION      = 'newspack_newsletters_my_account_premium_cta_url';

	const LIST_ACTION_FIELD   = 'newspack_newsletters_list_action';
	const LIST_ID_FIELD       = 'newspack_newsletters_list';
	const RESPONSE_FIELD      = 'newspack_newsletters_response';
	const UNSUBSCRIBE_ALL     = 'newspack_newsletters_unsubscribe_all';
	const CONFIRM_FIELD       = 'newspack_newsletters_confirm';
	const CONFIRM_UNSUBSCRIBE = 'newspack_newsletters_confirm_unsubscribe';
	const PREMIUM_UNSUBSCRIBE = 'newspack_newsletters_premium_unsubscribe';
	const PREMIUM_CTA_MESSAGE_ID = 'newspack-newsletters-premium-cta-message';
	const NOTICE_TRANSIENT_PREFIX = 'newspack_newsletters_notice_';

	/**
	 * Memoized lists config. Null is the cache-miss sentinel (see get_lists_config()).
	 *
	 * @var array|null
	 */
	private static $lists_config;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_api_endpoints' ] );
		add_action( 'newspack_registered_reader', [ __CLASS__, 'newspack_registered_reader' ], 10, 5 );

		add_action( 'save_post_' . Subscription_Lists::CPT, [ __CLASS__, 'clear_lists_cache' ] );
		add_action( 'deleted_post', [ __CLASS__, 'clear_lists_cache_on_delete' ], 10, 2 );
		add_action( 'newspack_newsletters_provider_credentials_changed', [ __CLASS__, 'clear_lists_cache' ] );

		/** User email verification for subscription management. */
		add_action( 'resetpass_form', [ __CLASS__, 'set_current_user_email_verified' ] );
		// Newspack Plugin removes this callback by class name, at the default priority, when a reader changes
		// their password from My Account "Change password" rather than an emailed reset link. Renaming it
		// or changing its priority keeps that change verifying the email.
		add_action( 'password_reset', [ __CLASS__, 'set_current_user_email_verified' ] );
		add_action( 'newspack_magic_link_authenticated', [ __CLASS__, 'set_current_user_email_verified' ] );
		add_action( 'newspack_reader_verified', [ __CLASS__, 'set_user_email_verified' ] );
		add_action( 'template_redirect', [ __CLASS__, 'process_email_verification_request' ] );
		add_action( 'template_redirect', [ __CLASS__, 'process_email_verification' ] );

		/** Subscription management through WC's "My Account".  */
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
		add_filter( 'woocommerce_get_query_vars', [ __CLASS__, 'add_query_var' ] );
		add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'add_menu_item' ], 20 );
		add_action( 'woocommerce_account_newsletters_endpoint', [ __CLASS__, 'endpoint_content' ] );

		/** Subscription management through Newspack's native My Account (no WooCommerce). */
		add_filter( 'newspack_my_account_endpoints', [ __CLASS__, 'add_native_my_account_endpoint' ] );
		add_action( 'newspack_my_account_content', [ __CLASS__, 'render_native_my_account_content' ] );
		add_action( 'template_redirect', [ __CLASS__, 'process_subscription_update' ] );
		add_action( 'template_redirect', [ __CLASS__, 'show_update_notice' ] );
		add_action( 'init', [ __CLASS__, 'flush_rewrite_rules' ] );

		// The Newspack wizard saves these with update_option(), which skips the settings API.
		add_filter( 'sanitize_option_' . self::MY_ACCOUNT_LAYOUT_OPTION, [ __CLASS__, 'sanitize_my_account_layout' ] );
		add_filter( 'sanitize_option_' . self::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION, 'sanitize_textarea_field' );
		add_filter( 'sanitize_option_' . self::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION, 'sanitize_text_field' );
		add_filter( 'sanitize_option_' . self::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION, [ __CLASS__, 'sanitize_premium_cta_type' ] );
		add_filter( 'sanitize_option_' . self::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION, 'absint' );
		add_filter( 'sanitize_option_' . self::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION, [ __CLASS__, 'sanitize_premium_cta_url' ] );

		/** Subscription intents */
		add_action( 'wp_ajax_' . self::ASYNC_ACTION, [ __CLASS__, 'handle_async_subscribe' ] );
		add_action( 'wp_ajax_nopriv_' . self::ASYNC_ACTION, [ __CLASS__, 'handle_async_subscribe' ] );
		add_action( 'init', [ __CLASS__, 'register_subscription_intents' ] );
	}

	/**
	 * Register API endpoints.
	 */
	public static function register_api_endpoints() {
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists_config',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_get_lists_config' ],
				'permission_callback' => [ __CLASS__, 'api_lists_config_permissions_check' ],
				'args'                => [
					'context' => [
						'type'    => 'string',
						'enum'    => [ 'view', 'edit' ],
						'default' => 'view',
					],
				],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_get_lists' ],
				'permission_callback' => [ 'Newspack_Newsletters', 'api_administration_permissions_check' ],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_update_lists' ],
				'permission_callback' => [ 'Newspack_Newsletters', 'api_administration_permissions_check' ],
				'args'                => [
					'lists' => [
						'type'     => 'array',
						'required' => true,
						'items'    => [
							'type'       => 'object',
							'properties' => [
								'id'          => [
									'type' => 'string',
								],
								'active'      => [
									'type' => 'boolean',
								],
								'title'       => [
									'type' => 'string',
								],
								'description' => [
									'type' => 'string',
								],
							],
						],
					],
				],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/local',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_create_local_list' ],
				'permission_callback' => [ 'Newspack_Newsletters', 'api_administration_permissions_check' ],
				'args'                => [
					'title'       => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'description' => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'audience'    => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
				] + self::get_list_display_args(),
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/local/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ __CLASS__, 'api_update_local_list' ],
					'permission_callback' => [ 'Newspack_Newsletters', 'api_administration_permissions_check' ],
					'args'                => [
						'id'          => [
							'type'     => 'integer',
							'required' => true,
						],
						'title'       => [
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						],
						'description' => [
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_textarea_field',
						],
						'audience'    => [
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_text_field',
						],
					] + self::get_list_display_args(),
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ __CLASS__, 'api_delete_local_list' ],
					'permission_callback' => [ 'Newspack_Newsletters', 'api_administration_permissions_check' ],
					'args'                => [
						'id' => [
							'type'     => 'integer',
							'required' => true,
						],
					],
				],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/audiences',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_get_audiences' ],
				'permission_callback' => [ 'Newspack_Newsletters', 'api_administration_permissions_check' ],
			]
		);
		register_rest_route(
			Newspack_Newsletters::API_NAMESPACE,
			'/lists/(?P<id>\d+)',
			[
				'methods'             => 'PATCH',
				'callback'            => [ __CLASS__, 'api_patch_list' ],
				'permission_callback' => [ 'Newspack_Newsletters', 'api_administration_permissions_check' ],
				'args'                => [
					'id'          => [
						'type'     => 'integer',
						'required' => true,
					],
					'active'      => [
						'type'     => 'boolean',
						'required' => false,
					],
					'title'       => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'description' => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_textarea_field',
					],
				] + self::get_list_display_args(),
			]
		);
	}

	/**
	 * REST args for the list fields shown to readers.
	 *
	 * @return array[]
	 */
	private static function get_list_display_args() {
		return [
			'image_id'   => [
				'type'              => 'integer',
				'required'          => false,
				'minimum'           => 0,
				'validate_callback' => function ( $value, $request, $param ) {
					$valid = rest_validate_request_arg( $value, $request, $param );
					if ( true !== $valid ) {
						return $valid;
					}
					return 0 === (int) $value || wp_attachment_is_image( (int) $value );
				},
			],
			'category'   => [
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			],
			'frequency'  => [
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			],
			'section_id' => [
				'type'     => 'integer',
				'required' => false,
				'minimum'  => 0,
			],
		];
	}

	/**
	 * Apply the reader-facing display fields present in a REST request to a list.
	 *
	 * @param Subscription_List $list    The list.
	 * @param WP_REST_Request   $request The request.
	 *
	 * @return bool|WP_Error Whether any field changed, or error.
	 */
	private static function apply_list_display_fields( Subscription_List $list, $request ) {
		$fields = [];
		foreach ( array_keys( self::get_list_display_args() ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$fields[ $key ] = in_array( $key, [ 'image_id', 'section_id' ], true ) ? absint( $request->get_param( $key ) ) : (string) $request->get_param( $key );
			}
		}
		return empty( $fields ) ? false : $list->update( $fields );
	}

	/**
	 * Who may read the lists config in the requested context.
	 *
	 * `view` is public and lists what the requester may sign up for. `edit` is
	 * for someone editing a post. They need every list, so a block's saved
	 * selection survives lists they could not join as a reader.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return true|WP_Error
	 */
	public static function api_lists_config_permissions_check( $request ) {
		if ( 'edit' !== $request['context'] || current_user_can( 'edit_posts' ) ) {
			return true;
		}
		return new WP_Error(
			'newspack_newsletters_rest_forbidden_context',
			__( 'Sorry, you are not allowed to edit posts.', 'newspack-newsletters' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * API method to retrieve the lists configuration.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error WP_REST_Response on success, or WP_Error object on failure.
	 */
	public static function api_get_lists_config( $request ) {
		$lists_config = 'edit' === $request['context'] ? self::get_unfiltered_lists_config() : self::get_lists_config();
		return \rest_ensure_response( $lists_config );
	}

	/**
	 * API method to retrieve the current ESP lists.
	 *
	 * @return WP_REST_Response|WP_Error WP_REST_Response on success, or WP_Error object on failure.
	 */
	public static function api_get_lists() {
		return \rest_ensure_response( self::get_lists() );
	}

	/**
	 * API method to update the list configuration.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error WP_REST_Response on success, or WP_Error object on failure.
	 */
	public static function api_update_lists( $request ) {
		$lists = $request['lists'];
		if ( ! is_array( $lists ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'The "lists" parameter must be an array.', 'newspack-newsletters' ),
				[ 'status' => 400 ]
			);
		}
		$update = self::update_lists( $lists );
		if ( is_wp_error( $update ) ) {
			return \rest_ensure_response( $update );
		}
		return \rest_ensure_response( self::get_lists() );
	}

	/**
	 * API method to create a single local subscription list.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error WP_REST_Response on success, or WP_Error object on failure.
	 */
	public static function api_create_local_list( $request ) {
		// Mirror the React shell's CTA gate so a stale page (provider
		// switched in another tab) cannot create an unreachable list.
		$provider = Newspack_Newsletters::get_service_provider();
		if (
			empty( $provider )
			|| 'manual' === Newspack_Newsletters::service_provider()
			|| ! Newspack_Newsletters::is_service_provider_configured()
			|| empty( $provider::$support_local_lists )
		) {
			return \rest_ensure_response(
				new WP_Error(
					'newspack_newsletters_local_lists_unavailable',
					__( 'Local lists are not available for the configured provider.', 'newspack-newsletters' ),
					[ 'status' => 400 ]
				)
			);
		}

		$list = Subscription_Lists::create_local_list(
			(string) $request->get_param( 'title' ),
			(string) $request->get_param( 'description' ),
			(string) $request->get_param( 'audience' )
		);
		if ( is_wp_error( $list ) ) {
			return \rest_ensure_response( $list );
		}
		$display = self::apply_list_display_fields( $list, $request );
		if ( is_wp_error( $display ) ) {
			return \rest_ensure_response( $display );
		}
		return \rest_ensure_response( $list->to_array() );
	}

	/**
	 * API method to update a single local subscription list.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error WP_REST_Response on success, or WP_Error object on failure.
	 */
	public static function api_update_local_list( $request ) {
		$list = Subscription_Lists::update_local_list(
			(int) $request->get_param( 'id' ),
			(string) $request->get_param( 'title' ),
			(string) $request->get_param( 'description' ),
			(string) $request->get_param( 'audience' )
		);
		if ( is_wp_error( $list ) ) {
			return \rest_ensure_response( $list );
		}
		$display = self::apply_list_display_fields( $list, $request );
		if ( is_wp_error( $display ) ) {
			return \rest_ensure_response( $display );
		}
		return \rest_ensure_response( $list->to_array() );
	}

	/**
	 * API method to update a single subscription list. Locals must use
	 * /lists/local/{id} for title/description — that path also handles
	 * audience binding.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function api_patch_list( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post || Subscription_Lists::CPT !== $post->post_type ) {
			return \rest_ensure_response(
				new WP_Error(
					'newspack_newsletters_list_not_found',
					__( 'Subscription list not found.', 'newspack-newsletters' ),
					[ 'status' => 404 ]
				)
			);
		}

		$list   = new Subscription_List( $post );
		$fields = [];

		if ( null !== $request->get_param( 'active' ) ) {
			$active = (bool) $request->get_param( 'active' );
			// Mirror the bulk path: signup forms can't see unconfigured locals, so don't let them be active.
			if ( $active && $list->is_local() && ! $list->is_configured_for_current_provider() ) {
				$active = false;
			}
			$fields['active'] = $active;
		}

		$has_title       = null !== $request->get_param( 'title' );
		$has_description = null !== $request->get_param( 'description' );
		if ( $has_title || $has_description ) {
			if ( $list->is_local() ) {
				return \rest_ensure_response(
					new WP_Error(
						'newspack_newsletters_local_list_use_local_endpoint',
						__( 'Local lists must be edited via /lists/local/{id}.', 'newspack-newsletters' ),
						[ 'status' => 400 ]
					)
				);
			}
			if ( $has_title ) {
				$title = trim( (string) $request->get_param( 'title' ) );
				if ( '' === $title ) {
					return \rest_ensure_response(
						new WP_Error(
							'newspack_newsletters_list_invalid_title',
							__( 'List title is required.', 'newspack-newsletters' ),
							[ 'status' => 400 ]
						)
					);
				}
				$fields['title'] = $title;
			}
			if ( $has_description ) {
				$fields['description'] = (string) $request->get_param( 'description' );
			}
		}

		if ( ! empty( $fields ) ) {
			$updated = $list->update( $fields );
			if ( is_wp_error( $updated ) ) {
				return \rest_ensure_response( $updated );
			}
		}

		$display = self::apply_list_display_fields( $list, $request );
		if ( is_wp_error( $display ) ) {
			return \rest_ensure_response( $display );
		}

		return \rest_ensure_response( $list->to_array() );
	}

	/**
	 * API method to delete a single local subscription list.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response|WP_Error WP_REST_Response on success, or WP_Error object on failure.
	 */
	public static function api_delete_local_list( $request ) {
		$result = Subscription_Lists::delete_local_list( (int) $request->get_param( 'id' ) );
		if ( is_wp_error( $result ) ) {
			return \rest_ensure_response( $result );
		}
		return \rest_ensure_response( [ 'deleted' => true ] );
	}

	/**
	 * API method to fetch native audiences from the active provider, plus
	 * the provider-aware labels the modal needs for its picker.
	 *
	 * @return WP_REST_Response
	 */
	public static function api_get_audiences() {
		$payload = [
			'audiences'        => [],
			'audience_label'   => __( 'List', 'newspack-newsletters' ),
			'help_before_save' => '',
		];

		$provider = Newspack_Newsletters::get_service_provider();
		if ( empty( $provider ) ) {
			return \rest_ensure_response( $payload );
		}

		$payload['audience_label']   = $provider::label( 'List' );
		$payload['help_before_save'] = $provider::label( 'tag_metabox_before_save' );

		if ( ! method_exists( $provider, 'get_lists' ) ) {
			return \rest_ensure_response( $payload );
		}

		$lists = $provider->get_lists();
		if ( is_wp_error( $lists ) || ! is_array( $lists ) ) {
			return \rest_ensure_response( $payload );
		}

		$audiences = [];
		foreach ( $lists as $list ) {
			// Native audiences only — providers (Mailchimp) tack groups
			// and tags onto the same payload with a non-empty `type`,
			// which would point our auto-generated tag at another tag.
			if ( ! empty( $list['type'] ) ) {
				continue;
			}
			if ( empty( $list['id'] ) || empty( $list['name'] ) ) {
				continue;
			}
			$audiences[] = [
				'id'   => (string) $list['id'],
				'name' => (string) $list['name'],
			];
		}
		$payload['audiences'] = $audiences;
		return \rest_ensure_response( $payload );
	}

	/**
	 * Get the lists available for subscription.
	 *
	 * @return array|WP_Error Lists or error.
	 */
	public static function get_lists() {
		$provider = Newspack_Newsletters::get_service_provider();
		if ( empty( $provider ) ) {
			return new WP_Error( 'newspack_newsletters_invalid_provider', __( 'Provider is not set.' ) );
		}
		$cache_key = self::LISTS_CACHE_PREFIX . Newspack_Newsletters::service_provider();
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		try {
			$lists = $provider->get_lists();
			if ( is_wp_error( $lists ) ) {
				return $lists;
			}
			/**
			 * We loop through the lists returned by the ESP.
			 * Only remote lists that still exist in the ESP will be returned.
			 *
			 * Lists missing a name or an ID are dropped, and the array is then
			 * reindexed: a sparse array is serialized as a JSON object, and the
			 * admin screens map over the REST response as an array.
			 */
			$return_lists = array_values(
				array_filter(
					array_map(
						function ( $list ) {
							// Mirror the validation in Subscription_Lists::get_or_create_remote_list():
							// it throws on a blank title rather than returning a WP_Error, and the
							// outer catch would turn that into a WP_Error for the whole payload. It
							// also accepts a title of "0", which `empty()` would reject.
							if ( ! isset( $list['id'], $list['name'] ) || empty( $list['id'] ) || ! is_string( $list['name'] ) || '' === trim( $list['name'] ) ) {
								return;
							}

							// The ESP calls this field 'name'; our own UIs call it 'title'. We need both.
							$list['title'] = $list['name'];

							$stored_list = Subscription_Lists::get_or_create_remote_list( $list );

							if ( is_wp_error( $stored_list ) ) {
								return;
							}

							return $stored_list->to_array();
						},
						$lists
					)
				)
			);

			/**
			 * Remove from the local DB lists that no longer exist in the ESP.
			 * This also cleans up the DB in case we accidentally created more than one list for the same ESP list.
			 */
			Subscription_Lists::garbage_collector( wp_list_pluck( $return_lists, 'db_id' ) );

			foreach ( Subscription_Lists::get_locals_for_current_provider() as $local_list ) {
				$return_lists[] = $local_list->to_array();
			}
			$positions = array_flip(
				array_map(
					function ( $list ) {
						return $list->get_id();
					},
					Subscription_Lists::get_all()
				)
			);
			usort(
				$return_lists,
				function ( $a, $b ) use ( $positions ) {
					$a_position = $positions[ $a['db_id'] ] ?? PHP_INT_MAX;
					$b_position = $positions[ $b['db_id'] ] ?? PHP_INT_MAX;
					return $a_position <=> $b_position;
				}
			);
			set_transient( $cache_key, $return_lists, self::get_lists_cache_ttl() );
			return $return_lists;
		} catch ( \Exception $e ) {
			return new WP_Error(
				'newspack_newsletters_get_lists',
				$e->getMessage()
			);
		}
		return [];
	}

	/**
	 * TTL, in seconds, for the cached subscription lists.
	 *
	 * @return int
	 */
	private static function get_lists_cache_ttl() {
		return (int) apply_filters( 'newspack_newsletters_lists_cache_ttl', 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Clear the cached subscription lists for every registered provider.
	 */
	public static function clear_lists_cache() {
		foreach ( array_keys( Newspack_Newsletters::get_registered_providers() ) as $slug ) {
			delete_transient( self::LISTS_CACHE_PREFIX . $slug );
		}
	}

	/**
	 * Clear the cache when a subscription list post is deleted.
	 *
	 * @param int           $post_id Deleted post ID.
	 * @param \WP_Post|null $post   Deleted post object.
	 */
	public static function clear_lists_cache_on_delete( $post_id, $post = null ) {
		if ( $post instanceof \WP_Post && Subscription_Lists::CPT === $post->post_type ) {
			self::clear_lists_cache();
		}
	}

	/**
	 * Get the lists configuration for the active provider.
	 *
	 * Note: on sites with premium newsletter gates, the result is filtered per the
	 * current user (via the newspack_newsletters_subscription_lists filter →
	 * Premium_Newsletters::filter_subscription_lists()). The per-request memo
	 * therefore bakes in the current user's view; a caller that changes the current
	 * user mid-request must call reset_lists_config_cache() before re-reading.
	 *
	 * @return array[]|WP_Error Associative array with list configuration keyed by list ID or error.
	 */
	public static function get_lists_config() {
		// Skip the memo under PHPUnit, mirroring Subscription_Lists::get_all():
		// static memos persist across the DB rollback between tests.
		$use_cache = ! ( defined( 'IS_TEST_ENV' ) && IS_TEST_ENV );
		if ( $use_cache && null !== self::$lists_config ) {
			return self::$lists_config;
		}
		$active_lists = self::build_lists_config( true );
		if ( $use_cache && ! is_wp_error( $active_lists ) ) {
			self::$lists_config = $active_lists;
		}
		return $active_lists;
	}

	/**
	 * Get the lists configuration for the active provider, without the
	 * `newspack_newsletters_subscription_lists` filter.
	 *
	 * Note: get_lists_config() drops lists the current reader is restricted from, which
	 * makes a restricted list indistinguishable from a missing one. Comparing the
	 * two reads is how a caller finds the lists hidden from this reader. Never use
	 * this to decide what a reader may sign up for.
	 * The result is not memoized, so read it once per render.
	 *
	 * @return array[]|WP_Error Associative array with list configuration keyed by list ID or error.
	 */
	public static function get_unfiltered_lists_config() {
		return self::build_lists_config( false );
	}

	/**
	 * Build the lists configuration for the active provider.
	 *
	 * Shared by get_lists_config() and get_unfiltered_lists_config(), which differ
	 * only in whether the `newspack_newsletters_subscription_lists` filter runs.
	 *
	 * @param bool $apply_filters Whether to apply that filter to the lists first.
	 *
	 * @return array[]|WP_Error Associative array with list configuration keyed by list ID or error.
	 */
	private static function build_lists_config( $apply_filters ) {
		$provider = Newspack_Newsletters::get_service_provider();
		if ( empty( $provider ) ) {
			return new WP_Error( 'newspack_newsletters_invalid_provider', __( 'Provider is not set.', 'newspack-newsletters' ) );
		}

		$active_lists = [];
		foreach ( Subscription_Lists::get_configured_for_current_provider( $apply_filters ) as $list ) {
			if ( ! $list->is_active() ) {
				continue;
			}
			$active_lists[ $list->get_public_id() ] = $list->to_array();
		}
		return $active_lists;
	}

	/**
	 * Reset the memoized lists config so the next get_lists_config() call rebuilds
	 * it. Called when a subscription list changes within the same request.
	 *
	 * @return void
	 */
	public static function reset_lists_config_cache() {
		self::$lists_config = null;
	}

	/**
	 * Update the lists settings.
	 *
	 * @param array[] $lists {
	 *    Array of list configuration.
	 *
	 *    @type string  id          The list id in the ESP (not the ID in the DB)
	 *    @type boolean active      Whether the list is available for subscription.
	 *    @type string  title       The list title.
	 *    @type string  description The list description.
	 * }
	 *
	 * @return boolean|WP_Error Whether the lists were updated or error.
	 */
	public static function update_lists( $lists ) {
		$provider = Newspack_Newsletters::get_service_provider();
		if ( empty( $provider ) ) {
			return new WP_Error( 'newspack_newsletters_invalid_provider', __( 'Provider is not set.', 'newspack-newsletters' ) );
		}
		$lists = self::sanitize_lists( $lists );
		if ( empty( $lists ) ) {
			return new WP_Error( 'newspack_newsletters_invalid_lists', __( 'Invalid list configuration.', 'newspack-newsletters' ) );
		}

		return Subscription_Lists::update_lists( $lists );
	}

	/**
	 * Sanitize an array of list configuration.
	 *
	 * @param array[] $lists Array of list configuration.
	 *
	 * @return array[] Sanitized associative array of list configuration keyed by the list ID.
	 */
	public static function sanitize_lists( $lists ) {
		$sanitized = [];
		foreach ( $lists as $list ) {
			if ( ! isset( $list['id'] ) || empty( $list['id'] ) ) {
				continue;
			}
			$entry = [
				'id'     => $list['id'],
				'active' => isset( $list['active'] ) ? (bool) $list['active'] : false,
			];
			// Omit null/non-string title and description so update() no-ops the field.
			if ( isset( $list['title'] ) && is_string( $list['title'] ) ) {
				$title = trim( $list['title'] );
				if ( '' !== $title ) {
					$entry['title'] = $title;
				}
			}
			if ( isset( $list['description'] ) && is_string( $list['description'] ) ) {
				$entry['description'] = $list['description'];
			}
			$sanitized[] = $entry;
		}
		return $sanitized;
	}

	/**
	 * Whether the current provider setup support subscription management.
	 *
	 * @return boolean
	 */
	public static function has_subscription_management() {
		$provider = Newspack_Newsletters::get_service_provider();
		if ( empty( $provider ) ) {
			return false;
		}
		return self::supports_subscription_management( $provider );
	}

	/**
	 * Whether a provider can read and update a contact's lists.
	 *
	 * @param object|string $provider Provider instance or class name.
	 *
	 * @return boolean
	 */
	private static function supports_subscription_management( object|string $provider ): bool {
		return method_exists( $provider, 'get_contact_lists' ) && method_exists( $provider, 'update_contact_lists' );
	}

	/**
	 * Whether the selected provider supports subscription management, answered
	 * from the provider's class so it holds before the provider is loaded.
	 *
	 * Safe before `init` priority 10, when no provider instance exists and
	 * has_subscription_management() is false.
	 *
	 * @return boolean
	 */
	private static function selected_provider_supports_subscription_management(): bool {
		if ( Newspack_Newsletters::get_service_provider() ) {
			return self::has_subscription_management();
		}
		$provider_class = Newspack_Newsletters::get_provider_class( Newspack_Newsletters::service_provider() );
		return ! empty( $provider_class ) && self::supports_subscription_management( $provider_class );
	}

	/**
	 * Get contact data by email.
	 *
	 * @param string $email_address Email address.
	 * @param bool   $return_details Fetch full contact data.
	 *
	 * @return array|WP_Error Response or error.
	 */
	public static function get_contact_data( $email_address, $return_details = false ) {
		if ( ! $email_address || empty( $email_address ) ) {
			return new WP_Error( 'newspack_newsletters_invalid_email', __( 'Missing email address.', 'newspack-newsletters' ) );
		}

		$provider = Newspack_Newsletters::get_service_provider();
		if ( empty( $provider ) ) {
			return new WP_Error( 'newspack_newsletters_invalid_provider', __( 'Provider is not set.', 'newspack-newsletters' ) );
		}

		if ( ! method_exists( $provider, 'get_contact_data' ) ) {
			return new WP_Error( 'newspack_newsletters_not_implemented', __( 'Provider does not handle the contact-exists check.', 'newspack-newsletters' ) );
		}

		return $provider->get_contact_data( $email_address, $return_details );
	}

	/**
	 * Upserts a contact to lists.
	 *
	 * A contact can be added asynchronously, which means the request will return
	 * immediately and the contact will be added in the background. In this case
	 * the response will be `true` and the caller must handle it optimistically.
	 *
	 * @param array          $contact {
	 *          Contact information.
	 *
	 *    @type string   $email    Contact email address.
	 *    @type string   $name     Contact name. Optional.
	 *    @type string[] $metadata Contact additional metadata. Optional.
	 * }
	 * @param string[]|false $lists   Array of list IDs to subscribe the contact to. If empty or false, contact will be created but not subscribed to any lists.
	 * @param bool           $async   Whether to add the contact asynchronously. Default is false.
	 *
	 * @return array|WP_Error|true Contact data if it was added, or error otherwise. True if async.
	 */
	public static function add_contact( $contact, $lists = false, $async = false ) {
		_deprecated_function( __METHOD__, '2.21', 'Newspack_Newsletters_Contacts::subscribe' );
		return Newspack_Newsletters_Contacts::subscribe( $contact, $lists, $async, 'deprecated' );
	}

	/**
	 * Register a subscription intent and dispatches a async request to process it.
	 *
	 * @param array  $contact     Contact information.
	 * @param array  $lists       Array of list IDs to subscribe the contact to.
	 * @param string $context Context of the update for logging purposes.
	 *
	 * @return int|WP_Error Subscription intent ID or error.
	 */
	public static function add_subscription_intent( $contact, $lists, $context = '' ) {
		$intent_id = \wp_insert_post(
			[
				'post_type'   => self::SUBSCRIPTION_INTENT_CPT,
				'post_status' => 'publish',
				'meta_input'  => [
					'contact' => $contact,
					'lists'   => $lists,
					'errors'  => [],
					'context' => $context,
				],
			]
		);
		if ( is_wp_error( $intent_id ) ) {
			Newspack_Newsletters_Logger::log( 'Error adding subscription intent: ' . $intent_id->get_error_message() );
		}

		$nonce     = wp_create_nonce( self::ASYNC_ACTION );
		$url       = admin_url( 'admin-ajax.php?action=' . self::ASYNC_ACTION . '&nonce=' . $nonce );
		$args      = [
			'timeout'   => 0.01,
			'blocking'  => false,
			'cookies'   => $_COOKIE, // phpcs:ignore
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'body'      => [
				'action_name' => self::ASYNC_ACTION,
				'intent_id'   => $intent_id,
			],
		];
		wp_remote_post( $url, $args );

		return $intent_id;
	}

	/**
	 * Get subscription intent.
	 *
	 * @param int|\WP_Post $intent_id_or_post Intent ID or post object.
	 *
	 * @return array|false Subscription intent data or false if not found.
	 */
	private static function get_subscription_intent( $intent_id_or_post ) {
		if ( is_numeric( $intent_id_or_post ) ) {
			$intent = \get_post( $intent_id_or_post );
		} else {
			$intent = $intent_id_or_post;
		}
		if ( ! $intent ) {
			return false;
		}
		// Replaying an intent skips the sign-up lists filter, so nothing but a real
		// intent may be read as one.
		if ( ! $intent instanceof \WP_Post || self::SUBSCRIPTION_INTENT_CPT !== $intent->post_type ) {
			return false;
		}
		return [
			'id'      => $intent->ID,
			'contact' => get_post_meta( $intent->ID, 'contact', true ),
			'lists'   => get_post_meta( $intent->ID, 'lists', true ),
			'errors'  => get_post_meta( $intent->ID, 'errors', true ),
			'context' => get_post_meta( $intent->ID, 'context', true ),
		];
	}

	/**
	 * Remove subscription intent.
	 *
	 * @param int $intent_id Intent ID.
	 *
	 * @return void
	 */
	private static function remove_subscription_intent( $intent_id ) {
		$intent = \get_post( $intent_id );
		if ( ! $intent || self::SUBSCRIPTION_INTENT_CPT !== $intent->post_type ) {
			return;
		}
		\wp_delete_post( $intent_id, true );
	}

	/**
	 * Process subscription intent.
	 *
	 * @param int|null $intent_id Optional intent ID. If not provided, all intents will be processed.
	 *
	 * @return void
	 */
	public static function process_subscription_intents( $intent_id = null ) {
		if ( $intent_id ) {
			$intents = [ self::get_subscription_intent( $intent_id ) ];
		} else {
			$intents = \get_posts(
				[
					'post_type'   => self::SUBSCRIPTION_INTENT_CPT,
					'numberposts' => 3, // Limit to 3 intents per request.
				]
			);
		}

		$provider = Newspack_Newsletters::get_service_provider();
		foreach ( $intents as $intent ) {
			if ( empty( $intent ) ) {
				continue;
			}
			if ( is_object( $intent ) || is_numeric( $intent ) ) {
				$intent = self::get_subscription_intent( $intent );
			}
			// An intent's `contact` meta can be missing or corrupted (e.g. cleared by
			// a third party, or never written due to a wp_insert_post race). Without a
			// valid contact array we have nothing to subscribe; remove the intent so
			// it doesn't keep throwing on every cron tick. Done regardless of provider
			// availability so a missing provider can't strand bad intents in the queue.
			if ( ! is_array( $intent ) || ! isset( $intent['id'] ) || ! is_array( $intent['contact'] ) || empty( $intent['contact']['email'] ) ) {
				if ( is_array( $intent ) && ! empty( $intent['id'] ) ) {
					Newspack_Newsletters_Logger::log( 'Removing malformed subscription intent ' . $intent['id'] . ' (missing or invalid contact data).' );
					self::remove_subscription_intent( $intent['id'] );
				}
				continue;
			}
			// No provider configured: leave valid intents queued for a later cron run.
			if ( empty( $provider ) ) {
				continue;
			}
			if ( is_array( $intent['errors'] ) && count( $intent['errors'] ) > 3 ) {
				Newspack_Newsletters_Logger::log( 'Too many errors for contact ' . $intent['contact']['email'] . '. Removing intent.' );
				self::remove_subscription_intent( $intent['id'] );
				continue;
			}

			$contact = $intent['contact'];
			$email   = $contact['email'];
			// Stored lists come back from post meta, where "no lists" (false) is saved
			// as an empty string. The replay skips the sign-up check, so it only ever
			// passes on an array of lists or false.
			$lists   = is_array( $intent['lists'] ) ? $intent['lists'] : false;
			$context = $intent['context'];

			// The lists were filtered when the intent was queued, in the reader's own
			// request. The replay arrives by a loopback request or from cron, and neither
			// can be relied on to carry the reader's session, so a check that judges the
			// session would refuse lists the reader may join.
			$result = Newspack_Newsletters_Contacts::subscribe( $contact, $lists, false, $context . ' (ASYNC)', true );

			$user = get_user_by( 'email', $email );
			if ( \is_wp_error( $result ) ) {
				$email = $contact['email'];
				if ( $user ) {
					update_user_meta( $user->ID, 'newspack_newsletters_subscription_error', $result->get_error_message() );
				}
				if ( ! is_array( $intent['errors'] ) ) {
					$intent['errors'] = [];
				}
				$intent['errors'][] = $result->get_error_message();
				\update_post_meta( $intent['id'], 'errors', $intent['errors'] );
				Newspack_Newsletters_Logger::log( 'Error adding contact: ' . $result->get_error_message() );
			} else {
				self::remove_subscription_intent( $intent['id'] );
				if ( $user ) {
					delete_user_meta( $user->ID, 'newspack_newsletters_subscription_error' );
				}
			}
		}
	}

	/**
	 * Get a user subscription intent error.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string|false Error message or false if not found.
	 */
	private static function get_user_subscription_intent_error( $user_id ) {
		return get_user_meta( $user_id, 'newspack_newsletters_subscription_error', true );
	}

	/**
	 * Register subscription intent custom post type
	 */
	public static function register_subscription_intents() {
		\register_post_type( self::SUBSCRIPTION_INTENT_CPT );
		$intents = get_posts( [ 'post_type' => self::SUBSCRIPTION_INTENT_CPT ] );
		if ( ! empty( $intents ) && ! \wp_next_scheduled( 'newspack_newsletters_process_subscription_intents' ) ) {
			\wp_schedule_single_event( time() + 5 * 60, 'newspack_newsletters_process_subscription_intents' );
		}
		add_action( 'newspack_newsletters_process_subscription_intents', [ __CLASS__, 'process_subscription_intents' ] );
	}

	/**
	 * Handle async strategy for `add_contact` method.
	 */
	public static function handle_async_subscribe() {
		// Don't lock up other requests while processing.
		session_write_close(); // phpcs:ignore

		if ( ! isset( $_REQUEST['nonce'] ) || ! \wp_verify_nonce( \sanitize_text_field( $_REQUEST['nonce'] ), self::ASYNC_ACTION ) ) {
			\wp_die( 'Invalid nonce.', '', 400 );
		}

		$intent_id = $_POST['intent_id'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$intent_id = \absint( $intent_id );

		if ( empty( $intent_id ) ) {
			\wp_die( 'Invalid intent ID.', '', 400 );
		}

		self::process_subscription_intents( $intent_id );
		\wp_die( 'OK', '', 200 );
	}

	/**
	 * Add a contact to ESP when a reader is registered.
	 *
	 * @param string         $email         Email address.
	 * @param bool           $authenticate  Whether to authenticate after registering.
	 * @param false|int      $user_id       The created user id.
	 * @param false|\WP_User $existing_user The existing user object.
	 * @param array          $metadata      Metadata.
	 */
	public static function newspack_registered_reader( $email, $authenticate, $user_id, $existing_user, $metadata ) {
		// Prevent double-syncing to audience if the registration method was through a Newsletter Subscription Form block.
		if ( isset( $metadata['registration_method'] ) && 'newsletters-subscription' === $metadata['registration_method'] ) {
			return;
		}

		if ( empty( $metadata['lists'] ) ) {
			return;
		}

		$lists = $metadata['lists'];
		unset( $metadata['lists'] );

		$metadata['newsletters_subscription_method'] = 'reader-registration';

		// Adding is actually upserting, so no need to check if the hook is called for an existing user.
		try {
			Newspack_Newsletters_Contacts::subscribe(
				[
					'email'    => $email,
					'metadata' => $metadata,
				],
				$lists,
				true, // Async.
				'Reader registration hook on Newsletters plugin'
			);
		} catch ( \Exception $e ) {
			// Avoid breaking the registration process.
			Newspack_Newsletters_Logger::log( 'Error adding contact: ' . $e->getMessage() );
		}
	}

	/**
	 * Update a contact lists subscription.
	 *
	 * This method will remove the contact from all subscription lists and add
	 * them to the specified lists.
	 *
	 * @param string   $email Contact email address.
	 * @param string[] $lists Array of list IDs to subscribe the contact to.
	 *
	 * @return bool|WP_Error Whether the contact was updated or error.
	 */
	private static function update_contact_lists( $email, $lists = [] ) {
		_deprecated_function( __METHOD__, '2.21', 'Newspack_Newsletters_Contacts::update_lists' );
		return Newspack_Newsletters_Contacts::update_lists( $email, $lists, 'deprecated' );
	}

	/**
	 * Get a contact status.
	 *
	 * @param string $email The contact email.
	 *
	 * @return string[]|false|WP_Error Contact subscribed list names keyed by ID, false if not found or error.
	 */
	public static function get_contact_lists( $email ) {
		if ( ! self::has_subscription_management() ) {
			return new WP_Error( 'newspack_newsletters_not_supported', __( 'Not supported for this provider', 'newspack-newsletters' ) );
		}
		return Newspack_Newsletters::get_service_provider()->get_contact_combined_lists( $email );
	}

	/**
	 * Whether the contact is a newsletter subscriber.
	 *
	 * This method will only check against the subscription lists configured in
	 * the plugin, not all lists in the ESP.
	 *
	 * @param string $email The contact email.
	 *
	 * @return bool|WP_Error Whether the contact is a newsletter subscriber or error.
	 */
	public static function is_newsletter_subscriber( $email ) {
		$list_config = self::get_lists_config();
		if ( is_wp_error( $list_config ) ) {
			return $list_config;
		}
		if ( empty( $list_config ) ) {
			return false;
		}
		$lists = self::get_contact_lists( $email );
		if ( is_wp_error( $lists ) ) {
			return $lists;
		}
		if ( empty( $lists ) ) {
			return false;
		}
		$lists = array_flip( $lists );
		foreach ( $list_config as $list ) {
			if ( isset( $lists[ $list['id'] ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the current user has its email verified in order to manage their
	 * newletters subscriptions.
	 *
	 * @param int    $user_id User ID. Default is the current user ID.
	 * @param string $email   Email address being verified. Default is the current user email.
	 *
	 * @return bool
	 */
	public static function is_email_verified( $user_id = 0, $email = '' ) {
		if ( empty( $user_id ) ) {
			$user_id = get_current_user_id();
		}
		if ( ! $user_id ) {
			return false;
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return false;
		}

		if ( empty( $email ) ) {
			$email = $user->user_email;
		}

		$verified_emails = get_user_meta( $user_id, self::EMAIL_VERIFIED_META, true );
		if ( ! is_array( $verified_emails ) ) {
			$verified_emails = [];
		}

		$verified = in_array( $email, $verified_emails, true );

		/**
		 * Filters whether the current user has its email verified.
		 *
		 * @param bool    $verified Whether the current user has its email verified.
		 * @param WP_User $user     User object.
		 * @param string  $email    Email address being verified.
		 */
		return (bool) apply_filters( 'newspack_newsletters_is_email_verified', $verified, $user, $email );
	}

	/**
	 * Set email as verified for a user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Email address being verified. Default is the current user's email.
	 *
	 * @return bool Wether the email was marked as verified successfully.
	 */
	public static function set_email_verified( $user_id, $email = '' ) {
		$verified_emails = get_user_meta( $user_id, self::EMAIL_VERIFIED_META, true );
		if ( ! is_array( $verified_emails ) ) {
			$verified_emails = [];
		}
		if ( empty( $email ) ) {
			$email = get_user_by( 'id', $user_id )->user_email;
		}
		if ( ! in_array( $email, $verified_emails, true ) ) {
			$verified_emails[] = $email;
			return update_user_meta( $user_id, self::EMAIL_VERIFIED_META, $verified_emails );
		}
		return false;
	}

	/**
	 * Set the user's email as verified.
	 *
	 * @param WP_User $user User.
	 */
	public static function set_user_email_verified( $user ) {
		if ( ! $user instanceof WP_User ) {
			return;
		}
		self::set_email_verified( $user->ID, $user->user_email );
	}

	/**
	 * Set current user's email as verified.
	 *
	 * @param WP_User|null $user Optional. The user the triggering action is for. When given,
	 *                           the email is verified only if that user is the current user.
	 */
	public static function set_current_user_email_verified( $user = null ) {
		if ( ! is_user_logged_in() ) {
			return;
		}
		if ( $user instanceof WP_User && get_current_user_id() !== $user->ID ) {
			return;
		}
		self::set_user_email_verified( wp_get_current_user() );
	}

	/**
	 * Get current user email verification transient key.
	 *
	 * @param string $email Email address being verified. Default is the current user's email.
	 * @param string $algo  HMAC algorithm for the email hash. Links are stored under the SHA-256
	 *                      name; process_email_verification() also accepts the MD5 name.
	 */
	private static function get_email_verification_transient_key( $email = '', $algo = 'sha256' ) {
		$user_id = get_current_user_id();
		if ( empty( $email ) ) {
			$email = get_user_by( 'id', $user_id )->user_email;
		}
		return sprintf( 'newspack_newsletters_email_verification_%s_%s', $user_id, wp_hash( $email, 'auth', $algo ) );
	}

	/**
	 * The URL of the Newsletters page in My Account, or the home page when there is none.
	 *
	 * @return string
	 */
	private static function get_newsletters_page_url(): string {
		if ( function_exists( 'wc_get_account_endpoint_url' ) ) {
			return (string) wc_get_account_endpoint_url( self::WC_ENDPOINT );
		}
		if ( class_exists( 'Newspack\My_Account' ) ) {
			$native_url = \Newspack\My_Account::get_endpoint_url( self::WC_ENDPOINT );
			if ( $native_url ) {
				return (string) $native_url;
			}
		}
		return home_url();
	}

	/**
	 * Process request to verify a user's email.
	 *
	 * A 1-day transient will hold a token to verify the email.
	 */
	public static function process_email_verification_request() {
		if ( ! isset( $_GET[ self::EMAIL_VERIFIED_REQUEST ] ) || ! wp_verify_nonce( sanitize_text_field( $_GET[ self::EMAIL_VERIFIED_REQUEST ] ), self::EMAIL_VERIFIED_REQUEST ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			wp_die( esc_html( __( 'Invalid request.', 'newspack-newsletters' ) ), '', 400 );
		}

		$user               = wp_get_current_user();
		$transient_key      = self::get_email_verification_transient_key();
		$token              = \wp_generate_password( 43, false, false );
		$verification_nonce = wp_create_nonce( self::EMAIL_VERIFIED_CONFIRM );

		$url = add_query_arg(
			[
				self::EMAIL_VERIFIED_CONFIRM => $verification_nonce,
				'token'                      => $token,
			],
			self::get_newsletters_page_url()
		);

		set_transient( $transient_key, $token, DAY_IN_SECONDS );

		$blogname = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );

		$switched_locale = switch_to_locale( get_user_locale( $user ) );

		/* translators: %s: User display name. */
		$message  = sprintf( __( 'Hello, %s!', 'newspack-newsletters' ), $user->display_name ) . "\r\n\r\n";
		$message .= __( 'Verify your email address by visiting the following address:', 'newspack-newsletters' ) . "\r\n\r\n";
		$message .= $url . "\r\n";
		$headers  = '';

		if ( method_exists( '\Newspack\Emails', 'get_from_email' ) && method_exists( '\Newspack\Emails', 'get_from_name' ) ) {
			$headers = [
				sprintf(
					'From: %1$s <%2$s>',
					\Newspack\Emails::get_from_name(),
					\Newspack\Emails::get_from_email()
				),
			];
		}

		$email = [
			'to'      => $user->user_email,
			/* translators: %s Site title. */
			'subject' => __( '[%s] Verify your email', 'newspack-newsletters' ),
			'message' => $message,
			'headers' => $headers,
		];

		/**
		 * Filters the email verification email.
		 *
		 * @param array    $email          Email arguments. {
		 *   Used to build wp_mail().
		 *
		 *   @type string $to      The intended recipient - New user email address.
		 *   @type string $subject The subject of the email.
		 *   @type string $message The body of the email.
		 *   @type string $headers The headers of the email.
		 * }
		 * @param \WP_User $user           User to send the magic link to.
		 * @param string   $magic_link_url Magic link url.
		 */
		$email = \apply_filters( 'newspack_newsletters_email_verification_email', $email, $user, $url );

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail
		$sent = \wp_mail(
			$email['to'],
			\wp_specialchars_decode( sprintf( $email['subject'], $blogname ) ),
			$email['message'],
			$email['headers']
		);

		if ( $switched_locale ) {
			\restore_previous_locale();
		}

		self::add_account_notice( __( 'Check your email address for a verification link.', 'newspack-newsletters' ), 'success' );
		wp_safe_redirect( add_query_arg( [ 'verification_sent' => 1 ], remove_query_arg( self::EMAIL_VERIFIED_REQUEST, wp_get_referer() ) ) );
		exit;
	}

	/**
	 * Process email verification.
	 */
	public static function process_email_verification() {
		if ( ! isset( $_GET[ self::EMAIL_VERIFIED_CONFIRM ] ) || ! wp_verify_nonce( sanitize_text_field( $_GET[ self::EMAIL_VERIFIED_CONFIRM ] ), self::EMAIL_VERIFIED_CONFIRM ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html( __( 'You\'re not logged in.', 'newspack-newsletters' ) ), '', 401 );
		}
		$transient_key = self::get_email_verification_transient_key();
		$token         = get_transient( $transient_key );
		if ( ! $token ) {
			$transient_key = self::get_email_verification_transient_key( '', 'md5' );
			$token         = get_transient( $transient_key );
		}
		if ( ! $token ) {
			wp_die( esc_html( __( 'Invalid request.', 'newspack-newsletters' ) ), '', 400 );
		}
		if ( ! isset( $_GET['token'] ) || sanitize_text_field( $_GET['token'] ) !== $token ) {
			wp_die( esc_html( __( 'Invalid request.', 'newspack-newsletters' ) ), '', 400 );
		}

		self::set_email_verified( get_current_user_id() );

		delete_transient( $transient_key );

		self::add_account_notice( __( 'Your email has been verified.', 'newspack-newsletters' ), 'success' );
		wp_safe_redirect( remove_query_arg( [ self::EMAIL_VERIFIED_CONFIRM, 'token' ] ) );
		exit;
	}

	/**
	 * Enqueue the Newsletters page styles on My Account pages.
	 */
	public static function enqueue_scripts() {
		if ( ! self::is_account_request() ) {
			return;
		}
		wp_enqueue_style(
			'newspack-newsletters-subscriptions',
			plugins_url( '../dist/subscriptions.css', __FILE__ ),
			[],
			filemtime( NEWSPACK_NEWSLETTERS_PLUGIN_FILE . 'dist/subscriptions.css' )
		);
	}

	/**
	 * Add query var
	 *
	 * @param array $vars Query var.
	 *
	 * @return array
	 */
	public static function add_query_var( $vars ) {
		$vars[] = self::WC_ENDPOINT;
		return $vars;
	}

	/**
	 * Flush rewrite rules for WC_ENDPOINT.
	 */
	public static function flush_rewrite_rules() {
		$option_name = 'newspack_newsletters_has_flushed_rewrite_rules';
		if ( ! get_option( $option_name ) ) {
			flush_rewrite_rules(); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
			update_option( $option_name, true );
		}
	}

	/**
	 * Insert the new endpoint into the My Account menu.
	 *
	 * @param array $menu_items Menu items.
	 *
	 * @return array
	 */
	public static function add_menu_item( $menu_items ) {
		if ( ! self::has_subscription_management() ) {
			return $menu_items;
		}
		$position       = -1;
		$menu_item_name = __( 'Newsletters', 'newspack-newsletters' );
		return array_slice( $menu_items, 0, $position, true ) + [ self::WC_ENDPOINT => $menu_item_name ] + array_slice( $menu_items, $position, null, true );
	}

	/**
	 * Add the Newsletters endpoint to the native My Account nav (used when
	 * WooCommerce is not active). Mirrors add_menu_item()'s gating.
	 *
	 * The check must not need a provider instance: newspack-plugin builds its
	 * rewrite rules from this list before the provider is loaded, and without
	 * the rule the Newsletters tab links to a 404.
	 *
	 * A provider must be registered before those rules are built to get one,
	 * so one added to `newspack_newsletters_registered_providers` on `init`
	 * at priority 7 or later still gets the tab without a working link.
	 *
	 * @param array $endpoints Map of slug => label.
	 * @return array
	 */
	public static function add_native_my_account_endpoint( $endpoints ) {
		if ( self::selected_provider_supports_subscription_management() ) {
			$endpoints[ self::WC_ENDPOINT ] = __( 'Newsletters', 'newspack-newsletters' );
		}
		return $endpoints;
	}

	/**
	 * Render the Newsletters tab content on the native My Account page.
	 *
	 * @param string $endpoint Current My Account endpoint slug.
	 */
	public static function render_native_my_account_content( $endpoint ) {
		if ( self::WC_ENDPOINT === $endpoint ) {
			self::endpoint_content();
		}
	}

	/**
	 * Add a My Account notice, using WooCommerce notices when available and
	 * falling back to Newspack UI snackbars on the native (no-WooCommerce) page.
	 *
	 * @param string $message Notice message.
	 * @param string $type    Notice type: 'success' | 'error' | 'notice'.
	 */
	private static function add_account_notice( $message, $type = 'success' ) {
		// Prefer the shared newspack-plugin helper so the WooCommerce / native
		// notice fallback lives in one place. Fall back to a local implementation
		// when newspack-plugin is absent (this plugin must work standalone).
		if ( method_exists( 'Newspack\My_Account', 'add_notice' ) ) {
			\Newspack\My_Account::add_notice( $message, $type );
			return;
		}
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, $type );
			return;
		}
		if ( class_exists( 'Newspack\Newspack_UI' ) ) {
			\Newspack\Newspack_UI::add_notice(
				$message,
				[
					'type'           => $type,
					'autohide'       => true,
					'active_on_load' => true,
				]
			);
		}
	}

	/**
	 * Endpoint content.
	 */
	public static function endpoint_content() {
		if ( ! self::has_subscription_management() ) {
			return;
		}
		$user_id  = get_current_user_id();
		$email    = get_userdata( $user_id )->user_email;
		$verified = self::is_email_verified();
		?>
			<?php if ( ! $verified && ! isset( $_GET['verification_sent'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p>
					<?php esc_html_e( 'Please verify your email address before managing your newsletters subscriptions.', 'newspack-newsletters' ); ?>
				</p>
				<p>
					<a href="<?php echo esc_url( wp_nonce_url( remove_query_arg( self::EMAIL_VERIFIED_REQUEST ), self::EMAIL_VERIFIED_REQUEST, self::EMAIL_VERIFIED_REQUEST ) ); ?>" class="newspack-ui__button newspack-ui__button--primary">
						<?php esc_html_e( 'Verify Email', 'newspack-newsletters' ); ?>
					</a>
				</p>
			<?php endif; ?>
			<?php
			if ( $verified ) :
				$intent_error = self::get_user_subscription_intent_error( $user_id );
				if ( $intent_error ) :
					?>
					<ul class="woocommerce-error" role="alert">
						<li>
							<?php
							printf(
								// translators: %s: Error message.
								esc_html__( 'Error while attempting to subscribe: %s', 'newspack-newsletters' ),
								esc_html( $intent_error )
							);
							?>
						</li>
					</ul>
					<?php
				endif;
				$user_lists = self::get_contact_lists( $email );
				if ( is_array( $user_lists ) ) {
					self::render_manage_lists( self::get_page_lists(), $user_lists );
				} else {
					self::render_contact_lists_error();
				}
				?>
			<?php endif; ?>
		<?php
	}

	/**
	 * Render the error that stands in for the lists when the ESP can't say which
	 * lists the reader is on, so the page never shows them as on none.
	 */
	private static function render_contact_lists_error() {
		self::render_manage_header();
		?>
		<div class="newspack-ui__notice newspack-ui__notice--error" role="alert">
			<?php
			if ( method_exists( 'Newspack\Newspack_UI', 'print_notice_icon' ) ) {
				\Newspack\Newspack_UI::print_notice_icon( 'error' );
			}
			?>
			<p class="newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--0"><?php esc_html_e( "We couldn't load your newsletters. Reload the page and try again.", 'newspack-newsletters' ); ?></p>
		</div>
		<?php
	}

	/**
	 * The lists a reader can manage on the Newsletters page.
	 *
	 * @return array|WP_Error Associative array with list configuration keyed by list ID, or error.
	 */
	public static function get_manageable_lists() {
		/**
		 * Filters the available lists for the user to manage in the Manage Newsletters page under My Account.
		 *
		 * @param array|WP_Error $lists_config Associative array with list configuration keyed by list ID or WP_Error.
		 */
		return apply_filters( 'newspack_newsletters_manage_newsletters_available_lists', self::get_lists_config() );
	}

	/**
	 * Public IDs of the lists an access gate restricts, whether or not the current
	 * reader gets past the gate.
	 *
	 * Read from the same gate map as the Subscribe block, so a list counts only when
	 * its entry holds at least one gate.
	 *
	 * @return bool[] True for each premium list, keyed by public ID.
	 */
	public static function get_premium_list_ids(): array {
		if ( ! class_exists( 'Newspack_Newsletters_Blocks' ) ) {
			return [];
		}
		$premium = [];
		foreach ( Newspack_Newsletters_Blocks::get_list_gates() as $list_id => $gates ) {
			if ( is_array( $gates ) && ! empty( $gates ) ) {
				$premium[ (string) $list_id ] = true;
			}
		}
		return $premium;
	}

	/**
	 * The lists the Newsletters page shows the current reader.
	 *
	 * That is every list the reader can manage, plus the premium lists they can see
	 * but not join. Access Control withholds those from the filtered config and Woo
	 * Memberships removes them from the manageable lists, so they are the premium
	 * lists the unfiltered config has and the manageable lists lack. A list no gate
	 * reports stays hidden, whatever removed it: a gate that hides its lists from
	 * readers leaves them out of the gate map too.
	 *
	 * Locked lists are for display, and for leaving: a reader can unsubscribe from one
	 * they are still on, but never sign up for one.
	 *
	 * @return array|WP_Error {
	 *     @type array[] $lists   List configuration keyed by public ID, in list order.
	 *     @type bool[]  $premium True for each premium list on the page, keyed by public ID.
	 *     @type bool[]  $locked  True for each premium list the reader can't join, keyed by public ID.
	 * }
	 */
	public static function get_page_lists() {
		$lists = self::get_manageable_lists();
		if ( is_wp_error( $lists ) ) {
			return $lists;
		}
		$lists   = is_array( $lists ) ? $lists : [];
		$premium = self::get_premium_list_ids();
		$locked  = [];
		if ( ! empty( $premium ) ) {
			$all_lists = self::get_unfiltered_lists_config();
			if ( ! is_wp_error( $all_lists ) ) {
				$ordered = [];
				foreach ( $all_lists as $list_id => $list ) {
					if ( isset( $lists[ $list_id ] ) ) {
						$ordered[ $list_id ] = $lists[ $list_id ];
					} elseif ( isset( $premium[ (string) $list_id ] ) ) {
						$ordered[ $list_id ]           = $list;
						$locked[ (string) $list_id ] = true;
					}
				}
				$lists = $ordered + $lists;
			}
		}
		return [
			'lists'   => $lists,
			'premium' => array_intersect_key( $premium, array_flip( array_map( 'strval', array_keys( $lists ) ) ) ),
			'locked'  => $locked,
		];
	}

	/**
	 * Whether unsubscribing from a list needs the reader to confirm first: a premium
	 * list the reader has access to, which comes with their subscription.
	 *
	 * @param array  $page_lists The page's lists, from get_page_lists().
	 * @param string $list_id    Public ID of the list.
	 *
	 * @return bool
	 */
	private static function is_included_premium_list( array $page_lists, string $list_id ): bool {
		$list_id = (string) $list_id;
		return isset( $page_lists['premium'][ $list_id ] ) && ! isset( $page_lists['locked'][ $list_id ] );
	}

	/**
	 * Whether the reader may sign up for a list: the page offers it, and no access
	 * gate keeps them out of it.
	 *
	 * @param array  $page_lists The page's lists, from get_page_lists().
	 * @param string $list_id    Public ID of the list.
	 *
	 * @return bool
	 */
	private static function can_join_list( array $page_lists, string $list_id ): bool {
		return isset( $page_lists['lists'][ $list_id ] ) && ! isset( $page_lists['locked'][ $list_id ] );
	}

	/**
	 * Sanitize the subscribe link URL: an http(s) or root-relative URL, or empty.
	 *
	 * @param mixed $url Submitted URL.
	 *
	 * @return string
	 */
	public static function sanitize_premium_cta_url( $url ) {
		if ( ! is_string( $url ) ) {
			return '';
		}
		return esc_url_raw( trim( $url ), [ 'http', 'https' ] );
	}

	/**
	 * Sanitize what the subscribe link does: start a product checkout, or go to a URL.
	 *
	 * @param mixed $type Submitted type.
	 *
	 * @return string 'product' or 'url'.
	 */
	public static function sanitize_premium_cta_type( $type ) {
		return 'url' === $type ? 'url' : 'product';
	}

	/**
	 * Sanitize how the Newsletters page lays out its lists.
	 *
	 * @param mixed $layout Submitted layout.
	 *
	 * @return string 'list' or 'grid'.
	 */
	public static function sanitize_my_account_layout( mixed $layout ): string {
		return 'grid' === $layout ? 'grid' : 'list';
	}

	/**
	 * How the Newsletters page lays out its lists, 'list' unless the publisher chose 'grid'.
	 *
	 * @return string
	 */
	public static function get_my_account_layout(): string {
		return self::sanitize_my_account_layout( get_option( self::MY_ACCOUNT_LAYOUT_OPTION, 'list' ) );
	}

	/**
	 * The character a list's image placeholder shows: the first letter or digit of
	 * its name, with any accents, or its first character when it has neither.
	 *
	 * @param string $name List name.
	 *
	 * @return string One character, or '' for an empty name.
	 */
	public static function get_list_initial( string $name ): string {
		$name = trim( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $name ) {
			return '';
		}
		if ( preg_match( '/[\p{L}\p{N}]\p{M}*/u', $name, $match ) ) {
			return $match[0];
		}
		preg_match( '/\X/u', $name, $match );
		return $match[0] ?? '';
	}

	/**
	 * The message readers without access see when the publisher hasn't set one.
	 *
	 * @return string
	 */
	public static function get_premium_cta_default_message(): string {
		return __( 'With a subscription, you can sign up for the newsletters below.', 'newspack-newsletters' );
	}

	/**
	 * The subscribe link's label when the publisher hasn't set one.
	 *
	 * @return string
	 */
	public static function get_premium_cta_default_label(): string {
		return __( 'Subscribe', 'newspack-newsletters' );
	}

	/**
	 * The product the subscribe link checks out when the publisher hasn't picked one.
	 *
	 * @return int Product ID, or 0 for none.
	 */
	public static function get_premium_cta_default_product(): int {
		/**
		 * Filters the product the Newsletters page's subscribe link checks out
		 * when the publisher hasn't picked one.
		 *
		 * @param int $product_id Product ID, or 0 for none.
		 */
		return absint( apply_filters( 'newspack_newsletters_my_account_premium_cta_default_product', 0 ) );
	}

	/**
	 * The products the publisher can pick for the subscribe link.
	 *
	 * @return array[] Each with a `label` and a `value` (the product ID).
	 */
	public static function get_premium_cta_products(): array {
		/**
		 * Filters the products the publisher can pick for the Newsletters page's
		 * subscribe link.
		 *
		 * @param array[] $products Each with a `label` and a `value` (the product ID).
		 */
		$products = apply_filters( 'newspack_newsletters_my_account_premium_cta_products', [] );
		return is_array( $products ) ? $products : [];
	}

	/**
	 * The product choices for the subscribe link, led by the "0" choice that
	 * follows the primary subscription. Builds a product query, so call it only
	 * where the choices are shown.
	 *
	 * @return array[] Each with a `name` and a `value` (the product ID, as a string).
	 */
	public static function get_premium_cta_product_options(): array {
		$options = array_map(
			function ( $product ) {
				return [
					'name'  => isset( $product['label'] ) ? (string) $product['label'] : '',
					'value' => isset( $product['value'] ) ? (string) $product['value'] : '',
				];
			},
			self::get_premium_cta_products()
		);
		$default = self::get_premium_cta_default_product();
		$name    = '';
		foreach ( $options as $option ) {
			if ( (string) $default === $option['value'] ) {
				$name = $option['name'];
				break;
			}
		}
		if ( $default && '' === $name ) {
			$name = html_entity_decode( get_post_field( 'post_title', $default, 'raw' ), ENT_QUOTES, 'UTF-8' );
		}
		array_unshift(
			$options,
			[
				/* translators: %s: name of the site's primary subscription product. */
				'name'  => $default ? sprintf( __( '%s (primary subscription)', 'newspack-newsletters' ), $name ) : __( 'Select a product', 'newspack-newsletters' ),
				'value' => '0',
			]
		);
		return $options;
	}

	/**
	 * The message and link shown to readers who can't sign up for some premium lists.
	 *
	 * @return array {
	 *     @type string $message    Message, as plain text.
	 *     @type string $label      Link label.
	 *     @type string $type       'product' to start a checkout, 'url' to go to a URL.
	 *     @type int    $product_id Product the link checks out: the one picked, or the primary subscription.
	 *     @type string $url        URL the link goes to.
	 * }
	 */
	public static function get_premium_cta(): array {
		$message    = trim( sanitize_textarea_field( (string) get_option( self::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION, '' ) ) );
		$label      = trim( sanitize_text_field( (string) get_option( self::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION, '' ) ) );
		$type       = self::sanitize_premium_cta_type( get_option( self::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION, 'product' ) );
		$product_id = 'product' === $type ? absint( get_option( self::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION, 0 ) ) : 0;
		if ( 'product' === $type && ! $product_id ) {
			$product_id = self::get_premium_cta_default_product();
		}
		return [
			'message'    => '' !== $message ? $message : self::get_premium_cta_default_message(),
			'label'      => '' !== $label ? $label : self::get_premium_cta_default_label(),
			'type'       => $type,
			'product_id' => $product_id,
			'url'        => self::sanitize_premium_cta_url( (string) get_option( self::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION, '' ) ),
		];
	}

	/**
	 * The subscribe link's markup, or an empty string when it has nowhere to go.
	 *
	 * @param array $cta The message and link, from get_premium_cta().
	 *
	 * @return string
	 */
	public static function get_premium_cta_link( array $cta ): string {
		$classes = 'newspack-ui__link newspack-newsletters__manage-premium-cta-link';
		if ( 'product' === $cta['type'] ) {
			if ( ! $cta['product_id'] ) {
				return '';
			}
			/**
			 * Filters the markup of the button that starts a checkout for the
			 * Newsletters page's subscribe link. Empty hides the link.
			 *
			 * @param string $button     Button markup.
			 * @param int    $product_id Product ID: the one picked, or the primary subscription.
			 * @param string $label      Link label, as plain text.
			 * @param string $classes    Link classes.
			 * @param string $page_url   URL of the Newsletters page in My Account.
			 */
			return (string) apply_filters( 'newspack_newsletters_my_account_premium_cta_product_button', '', $cta['product_id'], $cta['label'], $classes, self::get_newsletters_page_url() );
		}
		if ( '' === $cta['url'] ) {
			return '';
		}
		return sprintf(
			'<a href="%1$s" class="%2$s">%3$s</a>',
			esc_url( $cta['url'] ),
			esc_attr( $classes ),
			self::get_premium_cta_label_html( $cta['label'] )
		);
	}

	/**
	 * The subscribe link's label with the arrow icon kept on the line of its last word.
	 *
	 * @param string $label Link label, as plain text.
	 *
	 * @return string
	 */
	private static function get_premium_cta_label_html( string $label ): string {
		$icon = method_exists( 'Newspack\Newspack_UI_Icons', 'get_svg' ) ? (string) \Newspack\Newspack_UI_Icons::get_svg( 'arrowRight' ) : '';
		if ( '' === $icon ) {
			return esc_html( $label );
		}
		$words = preg_split( '/\s+/u', trim( $label ) );
		$last  = array_pop( $words );
		return ( $words ? esc_html( implode( ' ', $words ) ) . ' ' : '' ) . '<span>' . esc_html( $last ) . wp_kses( $icon, \Newspack\Newspack_UI_Icons::sanitize_svgs() ) . '</span>';
	}

	/**
	 * Group lists by their section: the lists without a section first, then the
	 * sections in the order the publisher set. Lists keep the order they come in.
	 *
	 * @param array $lists Associative array with list configuration keyed by list ID.
	 *
	 * @return array[] Groups in display order, each with a `title` and `description`
	 *                 ('' for the lists without a section) and its `lists`.
	 */
	public static function group_lists_by_section( $lists ) {
		$groups = [
			'' => [
				'title'       => '',
				'description' => '',
				'lists'       => [],
			],
		];
		foreach ( Subscription_List_Sections::get_sections() as $section ) {
			$groups[ 'id:' . $section['id'] ] = [
				'title'       => $section['name'],
				'description' => $section['description'],
				'lists'       => [],
			];
		}
		foreach ( $lists as $list_id => $list ) {
			$key = ! empty( $list['section_id'] ) ? 'id:' . (int) $list['section_id'] : '';
			if ( ! isset( $groups[ $key ] ) ) {
				$key = '';
			}
			$groups[ $key ]['lists'][ $list_id ] = $list;
		}
		return array_values(
			array_filter(
				$groups,
				function ( $group ) {
					return ! empty( $group['lists'] );
				}
			)
		);
	}

	/**
	 * Render the publisher's title and intro for the Newsletters page, if set.
	 */
	private static function render_manage_header() {
		$page_title = trim( sanitize_text_field( (string) get_option( self::MY_ACCOUNT_TITLE_OPTION, '' ) ) );
		$page_intro = trim( sanitize_textarea_field( (string) get_option( self::MY_ACCOUNT_INTRO_OPTION, '' ) ) );
		if ( '' === $page_title && '' === $page_intro ) {
			return;
		}
		?>
		<div class="newspack-newsletters__manage-header">
			<?php if ( '' !== $page_title ) : ?>
				<h2 class="newspack-ui__font--m"><?php echo esc_html( $page_title ); ?></h2>
			<?php endif; ?>
			<?php if ( '' !== $page_intro ) : ?>
				<p class="newspack-newsletters__manage-intro"><?php echo nl2br( esc_html( $page_intro ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the lists a reader can sign up for or unsubscribe from, one button per list.
	 *
	 * @param array|WP_Error $page_lists The page's lists, from get_page_lists().
	 * @param string[]       $user_lists Public IDs of the lists the reader is on.
	 */
	private static function render_manage_lists( $page_lists, $user_lists ) {
		$user_lists = is_array( $user_lists ) ? array_flip( array_map( 'strval', $user_lists ) ) : [];
		$nonce      = wp_create_nonce( self::SUBSCRIPTION_UPDATE );
		$lists      = is_wp_error( $page_lists ) ? $page_lists : $page_lists['lists'];

		self::enqueue_manage_lists_script();
		self::render_manage_header();

		if ( empty( $lists ) || is_wp_error( $lists ) ) :
			?>
			<p class="newspack-newsletters__manage-empty"><?php esc_html_e( 'No newsletters are available yet.', 'newspack-newsletters' ); ?></p>
			<?php
			return;
		endif;

		$image_ids = array_filter( array_map( 'intval', wp_list_pluck( $lists, 'image_id' ) ) );
		if ( ! empty( $image_ids ) ) {
			_prime_post_caches( array_unique( $image_ids ), false, true );
		}
		$with_image_column = false;
		foreach ( $lists as $list ) {
			if ( ! empty( $list['image_id'] ) && wp_attachment_is_image( (int) $list['image_id'] ) ) {
				$with_image_column = true;
				break;
			}
		}

		$layout     = self::get_my_account_layout();
		$locked     = $page_lists['locked'];
		$cta_shown  = empty( $locked );
		$confirming = isset( $_GET[ self::CONFIRM_UNSUBSCRIBE ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::CONFIRM_UNSUBSCRIBE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$on_premium = false;

		foreach ( self::group_lists_by_section( $lists ) as $index => $group ) :
			$heading_id      = sprintf( 'newspack-newsletters-section-%d', $index );
			$description_id  = $heading_id . '-description';
			$has_description = '' !== $group['title'] && '' !== trim( $group['description'] );
			?>
			<section class="newspack-newsletters__manage-section"<?php echo '' !== $group['title'] ? ' aria-labelledby="' . esc_attr( $heading_id ) . '"' : ''; ?><?php echo $has_description ? ' aria-describedby="' . esc_attr( $description_id ) . '"' : ''; ?>>
				<?php if ( '' !== $group['title'] ) : ?>
					<h2 id="<?php echo esc_attr( $heading_id ); ?>" class="newspack-ui__font--m"><?php echo esc_html( $group['title'] ); ?></h2>
					<?php if ( $has_description ) : ?>
						<p id="<?php echo esc_attr( $description_id ); ?>" class="newspack-newsletters__manage-section-description"><?php echo nl2br( esc_html( trim( $group['description'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<?php
				if ( ! $cta_shown && ! empty( array_intersect_key( $locked, array_flip( array_map( 'strval', array_keys( $group['lists'] ) ) ) ) ) ) {
					self::render_premium_cta();
					$cta_shown = true;
				}
				?>
				<ul class="newspack-newsletters__manage-lists newspack-newsletters__manage-lists--<?php echo esc_attr( $layout ); ?>" role="list">
					<?php
					foreach ( $group['lists'] as $list_id => $list ) {
						$subscribed  = isset( $user_lists[ (string) $list_id ] );
						$is_included = self::is_included_premium_list( $page_lists, $list_id );
						$on_premium  = $on_premium || ( $subscribed && $is_included );
						self::render_manage_list_item(
							$list_id,
							$list,
							$subscribed,
							$nonce,
							$with_image_column,
							[
								'premium'    => isset( $page_lists['premium'][ (string) $list_id ] ),
								'locked'     => isset( $locked[ (string) $list_id ] ),
								'confirming' => $subscribed && $is_included && (string) $list_id === $confirming,
							],
							$layout
						);
					}
					?>
				</ul>
			</section>
			<?php
		endforeach;

		$on_shown_list = ! empty( array_intersect_key( $user_lists, array_flip( array_map( 'strval', array_keys( $lists ) ) ) ) );
		self::render_unsubscribe_all( $on_shown_list, $nonce, $on_premium );
		if ( ! empty( $page_lists['premium'] ) && count( $page_lists['premium'] ) > count( $locked ) ) {
			self::render_premium_unsubscribe_dialog( $nonce );
		}
	}

	/**
	 * Render the message and subscribe link for readers who can't sign up for some
	 * premium lists, as the intro of the first section that has one.
	 */
	private static function render_premium_cta(): void {
		$cta = self::get_premium_cta();
		?>
		<div class="newspack-newsletters__manage-premium-cta">
			<span id="<?php echo esc_attr( self::PREMIUM_CTA_MESSAGE_ID ); ?>"><?php echo nl2br( esc_html( $cta['message'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<?php echo self::get_premium_cta_link( $cta ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</div>
		<?php
	}

	/**
	 * The text explaining what unsubscribing from a premium list means.
	 *
	 * @return string
	 */
	private static function get_premium_unsubscribe_description(): string {
		return __( 'This newsletter is included in your subscription, which stays active. You can sign up again here at any time.', 'newspack-newsletters' );
	}

	/**
	 * Render the dialog that confirms unsubscribing from a premium list. The page
	 * script fills in the list and the title when it opens it.
	 *
	 * @param string $nonce Subscription update nonce.
	 */
	private static function render_premium_unsubscribe_dialog( string $nonce ): void {
		if ( ! method_exists( 'Newspack\Newspack_UI', 'generate_modal' ) ) {
			return;
		}
		$fields = sprintf(
			'<input type="hidden" name="%1$s" value="%2$s" /><input type="hidden" name="%3$s" value="" /><input type="hidden" name="%4$s" value="unsubscribe" /><input type="hidden" name="%5$s" value="1" />%6$s',
			esc_attr( self::SUBSCRIPTION_UPDATE ),
			esc_attr( $nonce ),
			esc_attr( self::LIST_ID_FIELD ),
			esc_attr( self::LIST_ACTION_FIELD ),
			esc_attr( self::CONFIRM_FIELD ),
			wp_referer_field( false )
		);
		\Newspack\Newspack_UI::generate_modal(
			[
				'id'          => self::PREMIUM_UNSUBSCRIBE,
				'title'       => __( 'Unsubscribe', 'newspack-newsletters' ),
				'content'     => '<p class="newspack-newsletters__manage-premium-unsubscribe-description">' . esc_html( self::get_premium_unsubscribe_description() ) . '</p>' . $fields,
				'form'        => 'post',
				'form_action' => remove_query_arg( [ self::CONFIRM_UNSUBSCRIBE, self::UNSUBSCRIBE_ALL, self::SUBSCRIPTION_UPDATE . '_subscribed' ] ),
				'form_class'  => 'newspack-newsletters__manage-premium-unsubscribe-form',
				'size'        => 'small',
				'actions'     => [
					'cancel'  => [
						'label'  => __( 'Cancel', 'newspack-newsletters' ),
						'type'   => 'outline',
						'action' => 'close',
					],
					'confirm' => [
						'label' => __( 'Unsubscribe', 'newspack-newsletters' ),
						'type'  => 'primary',
					],
				],
			]
		);
	}

	/**
	 * Render the "Unsubscribe from all" section, its confirmation dialog, and the
	 * confirmation step that stands in for the dialog without JavaScript.
	 *
	 * @param bool   $has_lists  Whether the reader is on any list the page shows.
	 * @param string $nonce      Subscription update nonce.
	 * @param bool   $on_premium Whether the reader is on a premium list that comes with their subscription.
	 */
	private static function render_unsubscribe_all( $has_lists, $nonce, $on_premium = false ) {
		$confirming = $has_lists && isset( $_GET[ self::UNSUBSCRIBE_ALL ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page_url   = remove_query_arg( [ self::UNSUBSCRIBE_ALL, self::CONFIRM_UNSUBSCRIBE, self::SUBSCRIPTION_UPDATE . '_subscribed' ] );
		$fields     = sprintf(
			'<input type="hidden" name="%1$s" value="%2$s" /><input type="hidden" name="%3$s" value="1" />%4$s',
			esc_attr( self::SUBSCRIPTION_UPDATE ),
			esc_attr( $nonce ),
			esc_attr( self::UNSUBSCRIBE_ALL ),
			wp_referer_field( false )
		);
		$body       = sprintf(
			'%1$s <span class="newspack-newsletters__manage-unsubscribe-all-premium"%2$s>%3$s</span> %4$s',
			esc_html__( "You'll stop getting every newsletter on this page.", 'newspack-newsletters' ),
			$on_premium ? '' : ' hidden',
			esc_html__( 'This includes subscriber-only newsletters, but your subscription stays active.', 'newspack-newsletters' ),
			esc_html__( 'You can sign up again at any time.', 'newspack-newsletters' )
		);
		$confirm    = __( 'Unsubscribe from all', 'newspack-newsletters' );
		$cancel     = __( 'Cancel', 'newspack-newsletters' );
		?>
		<section class="newspack-newsletters__manage-section newspack-newsletters__manage-unsubscribe-all" aria-labelledby="newspack-newsletters-unsubscribe-all-heading"<?php echo $has_lists ? '' : ' hidden'; ?>>
			<div>
				<h2 id="newspack-newsletters-unsubscribe-all-heading" class="newspack-ui__font--m"><?php esc_html_e( 'Unsubscribe from all', 'newspack-newsletters' ); ?></h2>
				<p class="newspack-newsletters__manage-intro">
					<?php
					/* translators: %s: Site name. */
					echo esc_html( sprintf( __( "Don't want any newsletters from %s?", 'newspack-newsletters' ), get_bloginfo( 'name' ) ) );
					?>
				</p>
			</div>
			<?php if ( $confirming ) : ?>
				<form method="post" action="<?php echo esc_url( $page_url ); ?>" class="newspack-newsletters__manage-unsubscribe-all-confirm">
					<p><?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
					<?php echo $fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide-on-mobile"><span><?php echo esc_html( $confirm ); ?></span></button>
					<a href="<?php echo esc_url( $page_url ); ?>" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--wide-on-mobile"><span><?php echo esc_html( $cancel ); ?></span></a>
				</form>
			<?php else : ?>
				<a
					href="<?php echo esc_url( add_query_arg( self::UNSUBSCRIBE_ALL, '1', $page_url ) . '#newspack-newsletters-unsubscribe-all-heading' ); ?>"
					class="newspack-ui__button newspack-ui__button--secondary newspack-ui__button--wide-on-mobile newspack-newsletters__manage-unsubscribe-all-button"
				><span><?php echo esc_html( $confirm ); ?></span></a>
			<?php endif; ?>
		</section>
		<?php
		if ( $confirming || ! method_exists( 'Newspack\Newspack_UI', 'generate_modal' ) ) {
			return;
		}
		\Newspack\Newspack_UI::generate_modal(
			[
				'id'          => self::UNSUBSCRIBE_ALL,
				'title'       => __( 'Unsubscribe from all newsletters?', 'newspack-newsletters' ),
				'content'     => '<p class="newspack-newsletters__manage-unsubscribe-all-description">' . $body . '</p>' . $fields,
				'form'        => 'post',
				'form_action' => $page_url,
				'form_class'  => 'newspack-newsletters__manage-unsubscribe-all-form',
				'size'        => 'small',
				'actions'     => [
					'cancel'  => [
						'label'  => $cancel,
						'type'   => 'outline',
						'action' => 'close',
					],
					'confirm' => [
						'label' => $confirm,
						'type'  => 'primary',
					],
				],
			]
		);
	}

	/**
	 * Unsubscribe the reader from every list the Newsletters page shows, in one
	 * contact update so the ESP sync and Data Events see a single change. That
	 * includes premium lists, those the reader has access to and those they are still
	 * on without it. Lists the page doesn't show are kept.
	 *
	 * @param string $email Reader email address.
	 *
	 * @return array|WP_Error {
	 *     @type string[] $removed Lists the reader left.
	 *     @type string   $message Confirmation for the reader.
	 * } On error, the error data carries `removed`: the lists the ESP did drop before failing.
	 */
	public static function unsubscribe_reader_from_all( $email ) {
		$page_lists    = self::get_page_lists();
		$lists         = is_wp_error( $page_lists ) ? $page_lists : $page_lists['lists'];
		$current_lists = self::get_contact_lists( $email );
		if ( is_wp_error( $lists ) || ! is_array( $current_lists ) ) {
			return new WP_Error( 'newspack_newsletters_contact_lists_unavailable', __( "We couldn't update your newsletters. Reload the page and try again.", 'newspack-newsletters' ), [ 'removed' => [] ] );
		}

		$to_remove = array_values( array_intersect( array_map( 'strval', $current_lists ), array_map( 'strval', array_keys( $lists ) ) ) );
		if ( empty( $to_remove ) ) {
			if ( empty( $current_lists ) ) {
				Newspack_Newsletters_Logger::log( 'Unsubscribe from all not confirmed: the ESP reported no lists for this contact.' );
				do_action(
					'newspack_log',
					'newspack_newsletters_unsubscribe_not_confirmed',
					'The ESP reported no lists for this contact',
					[
						'type'       => 'debug',
						'data'       => [ 'lists' => 'all' ],
						'user_email' => $email,
						'file'       => 'newspack_esp_sync',
					]
				);
			}
			return new WP_Error( 'newspack_newsletters_no_lists_to_remove', __( "We couldn't find any newsletters to unsubscribe you from. Reload the page to check your newsletters.", 'newspack-newsletters' ), [ 'removed' => [] ] );
		}

		$context = 'User unsubscribed from all lists on My Account page';
		$result  = Newspack_Newsletters_Contacts::add_and_remove_lists( $email, [], $to_remove, $context );
		if ( is_wp_error( $result ) ) {
			$lists_after = self::get_contact_lists( $email );
			// Providers report a failed read as no lists, so an empty read can't confirm a removal.
			$removed  = is_array( $lists_after ) && ! empty( $lists_after ) ? array_values( array_diff( $to_remove, array_map( 'strval', $lists_after ) ) ) : [];
			$provider = Newspack_Newsletters::get_service_provider();
			if ( ! empty( $removed ) && $provider ) {
				// The failed update fired no `newsletter_updated` Data Event, so report the lists the ESP did drop.
				/** This action is documented in includes/class-newspack-newsletters-contacts.php */
				do_action( 'newspack_newsletters_update_contact_lists', $provider->service, $email, [], $removed, true, $context );
			}
			if ( empty( $removed ) ) {
				$message = $provider
					? $provider->get_reader_error_message(
						[
							'email' => $email,
							'lists' => $to_remove,
						],
						$result
					)
					: $result->get_error_message();
			} else {
				$message = __( "We couldn't unsubscribe you from every newsletter. The ones still showing Unsubscribe weren't changed.", 'newspack-newsletters' );
			}
			return new WP_Error( $result->get_error_code(), $message, [ 'removed' => $removed ] );
		}

		return [
			'removed' => $to_remove,
			'message' => __( "You've unsubscribed from all newsletters.", 'newspack-newsletters' ),
		];
	}

	/**
	 * Render one list on the Newsletters page.
	 *
	 * @param string $list_id    Public ID of the list.
	 * @param array  $list       List configuration.
	 * @param bool   $subscribed Whether the reader is on the list.
	 * @param string $nonce      Subscription update nonce.
	 * @param bool   $with_image_column Whether other lists on the page have an image, so a list without one keeps its place.
	 * @param array  $gate_state {
	 *     How the list is gated, if it is.
	 *
	 *     @type bool $premium    Whether an access gate restricts the list.
	 *     @type bool $locked     Whether the reader can't sign up for it.
	 *     @type bool $confirming Whether to show the step that confirms unsubscribing, in place of the button.
	 * }
	 * @param string $layout     The page layout, 'list' or 'grid'.
	 */
	private static function render_manage_list_item( $list_id, $list, $subscribed, $nonce, $with_image_column = false, $gate_state = [], string $layout = 'list' ) {
		$gate_state = wp_parse_args(
			$gate_state,
			[
				'premium'    => false,
				'locked'     => false,
				'confirming' => false,
			]
		);
		$title     = (string) $list['title'];
		$category  = isset( $list['category'] ) ? trim( (string) $list['category'] ) : '';
		$frequency = isset( $list['frequency'] ) ? trim( (string) $list['frequency'] ) : '';
		$image_id  = isset( $list['image_id'] ) ? (int) $list['image_id'] : 0;
		$labels    = [
			'subscribe'   => __( 'Sign up', 'newspack-newsletters' ),
			'unsubscribe' => __( 'Unsubscribe', 'newspack-newsletters' ),
		];
		$names     = [
			/* translators: %s: Newsletter name. */
			'subscribe'   => sprintf( __( 'Sign up for %s', 'newspack-newsletters' ), $title ),
			/* translators: %s: Newsletter name. */
			'unsubscribe' => sprintf( __( 'Unsubscribe from %s', 'newspack-newsletters' ), $title ),
		];
		$action    = $subscribed ? 'unsubscribe' : 'subscribe';
		$image     = $image_id ? wp_get_attachment_image(
			$image_id,
			'grid' === $layout ? 'medium' : 'thumbnail',
			false,
			[
				'class'   => 'newspack-newsletters__manage-list-image',
				'alt'     => '',
				'loading' => 'lazy',
			]
		) : '';
		if ( ! $image && $with_image_column ) {
			$image = '<span class="newspack-newsletters__manage-list-image newspack-newsletters__manage-list-image--placeholder" aria-hidden="true">' . esc_html( self::get_list_initial( $title ) ) . '</span>';
		}
		static $badge_count = 0;
		$badge_id  = $gate_state['premium'] ? 'newspack-newsletters-premium-badge-' . ( ++$badge_count ) : '';
		$form_data = '';
		if ( $gate_state['locked'] ) {
			$form_data = ' data-locked="true"';
		} elseif ( $gate_state['premium'] ) {
			/* translators: %s: Newsletter name. */
			$form_data = ' data-premium-title="' . esc_attr( sprintf( __( 'Unsubscribe from %s?', 'newspack-newsletters' ), $title ) ) . '"';
		}
		?>
		<li class="newspack-newsletters__manage-list<?php echo $image ? ' newspack-newsletters__manage-list--has-image' : ''; ?>">
			<?php echo $image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<div class="newspack-newsletters__manage-list-details">
				<?php if ( '' !== $category ) : ?>
					<p class="newspack-newsletters__manage-list-category newspack-ui__font--2xs"><?php echo esc_html( $category ); ?></p>
				<?php endif; ?>
				<p class="newspack-newsletters__manage-list-heading">
					<span class="newspack-newsletters__manage-list-title"><?php echo esc_html( $title ); ?></span>
					<?php if ( '' !== $frequency ) : ?>
						<span class="newspack-ui__badge newspack-ui__badge--outline"><?php echo esc_html( $frequency ); ?></span>
					<?php endif; ?>
					<?php if ( $gate_state['premium'] ) : ?>
						<span id="<?php echo esc_attr( $badge_id ); ?>" class="newspack-ui__badge newspack-ui__badge--secondary"><?php esc_html_e( 'Subscriber-only', 'newspack-newsletters' ); ?></span>
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $list['description'] ) ) : ?>
					<p class="newspack-newsletters__manage-list-description newspack-ui__font--xs"><?php echo esc_html( $list['description'] ); ?></p>
				<?php endif; ?>
			</div>
			<?php
			if ( $gate_state['locked'] ) {
				self::render_locked_sign_up( $names['subscribe'], $labels['subscribe'], $badge_id, $subscribed );
			}
			if ( $gate_state['locked'] && ! $subscribed ) :
				?>
			</li>
				<?php
				return;
			endif;
			if ( $gate_state['confirming'] ) :
				$page_url = remove_query_arg( [ self::CONFIRM_UNSUBSCRIBE, self::UNSUBSCRIBE_ALL, self::SUBSCRIPTION_UPDATE . '_subscribed' ] );
				?>
				<form method="post" action="<?php echo esc_url( $page_url ); ?>" id="newspack-newsletters-confirm-unsubscribe" class="newspack-newsletters__manage-list-confirm">
					<p><?php echo esc_html( self::get_premium_unsubscribe_description() ); ?></p>
					<input type="hidden" name="<?php echo esc_attr( self::SUBSCRIPTION_UPDATE ); ?>" value="<?php echo esc_attr( $nonce ); ?>" />
					<?php wp_referer_field(); ?>
					<input type="hidden" name="<?php echo esc_attr( self::LIST_ID_FIELD ); ?>" value="<?php echo esc_attr( $list_id ); ?>" />
					<input type="hidden" name="<?php echo esc_attr( self::LIST_ACTION_FIELD ); ?>" value="unsubscribe" />
					<input type="hidden" name="<?php echo esc_attr( self::CONFIRM_FIELD ); ?>" value="1" />
					<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide-on-mobile" aria-label="<?php echo esc_attr( $names['unsubscribe'] ); ?>"><span><?php echo esc_html( $labels['unsubscribe'] ); ?></span></button>
					<a href="<?php echo esc_url( $page_url ); ?>" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--wide-on-mobile"><span><?php esc_html_e( 'Cancel', 'newspack-newsletters' ); ?></span></a>
				</form>
			</li>
				<?php
				return;
			endif;
			?>
			<form method="post" class="newspack-newsletters__manage-list-form"<?php echo $form_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
				<input type="hidden" name="<?php echo esc_attr( self::SUBSCRIPTION_UPDATE ); ?>" value="<?php echo esc_attr( $nonce ); ?>" />
				<?php wp_referer_field(); ?>
				<input type="hidden" name="<?php echo esc_attr( self::LIST_ID_FIELD ); ?>" value="<?php echo esc_attr( $list_id ); ?>" />
				<input type="hidden" name="<?php echo esc_attr( self::LIST_ACTION_FIELD ); ?>" value="<?php echo esc_attr( $action ); ?>" />
				<button
					type="submit"
					class="newspack-ui__button newspack-ui__button--small newspack-ui__button--wide-on-mobile <?php echo $subscribed ? 'newspack-ui__button--secondary' : 'newspack-ui__button--outline'; ?>"
					aria-label="<?php echo esc_attr( $names[ $action ] ); ?>"
					data-subscribe-label="<?php echo esc_attr( $labels['subscribe'] ); ?>"
					data-subscribe-name="<?php echo esc_attr( $names['subscribe'] ); ?>"
					data-unsubscribe-label="<?php echo esc_attr( $labels['unsubscribe'] ); ?>"
					data-unsubscribe-name="<?php echo esc_attr( $names['unsubscribe'] ); ?>"
				><span><?php echo esc_html( $labels[ $action ] ); ?></span></button>
			</form>
		</li>
		<?php
	}

	/**
	 * Render the Sign up button of a list the reader can't join, disabled. It sits
	 * outside any form and carries no list ID, so it can't post anything. A reader
	 * still on the list gets it hidden, behind their Unsubscribe button.
	 *
	 * @param string $name     Accessible name of the button.
	 * @param string $label    Visible label of the button.
	 * @param string $badge_id ID of the row's Subscriber-only badge.
	 * @param bool   $hidden   Whether to hide it for now.
	 */
	private static function render_locked_sign_up( string $name, string $label, string $badge_id, bool $hidden ): void {
		?>
		<div class="newspack-newsletters__manage-list-locked"<?php echo $hidden ? ' hidden' : ''; ?>>
			<button
				type="button"
				class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--wide-on-mobile"
				aria-disabled="true"
				aria-label="<?php echo esc_attr( $name ); ?>"
				aria-describedby="<?php echo esc_attr( trim( $badge_id . ' ' . self::PREMIUM_CTA_MESSAGE_ID ) ); ?>"
			><span><?php echo esc_html( $label ); ?></span></button>
		</div>
		<?php
	}

	/**
	 * Enqueue the script that signs readers up or unsubscribes them without a page reload.
	 */
	private static function enqueue_manage_lists_script() {
		$asset_file = NEWSPACK_NEWSLETTERS_PLUGIN_FILE . 'dist/manage-lists.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		wp_enqueue_script(
			'newspack-newsletters-manage-lists',
			plugins_url( '../dist/manage-lists.js', __FILE__ ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
	}

	/**
	 * Process user newsletters subscription update.
	 *
	 * Handles both the single-list buttons on the Newsletters page and the
	 * full list of lists posted by older custom forms.
	 */
	public static function process_subscription_update() {
		if ( ! isset( $_POST[ self::SUBSCRIPTION_UPDATE ] ) ) {
			return;
		}
		// Scope to the My Account page so this template_redirect handler doesn't
		// process the POST on unrelated requests.
		if ( ! self::is_account_request() ) {
			return;
		}
		$wants_json = isset( $_POST[ self::RESPONSE_FIELD ] ) && 'json' === $_POST[ self::RESPONSE_FIELD ];
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::SUBSCRIPTION_UPDATE ] ) ), self::SUBSCRIPTION_UPDATE ) ) {
			$message = __( 'Your session has expired. Reload the page and try again.', 'newspack-newsletters' );
			if ( $wants_json ) {
				wp_send_json_error( [ 'message' => $message ], 403 );
			}
			if ( is_user_logged_in() ) {
				self::redirect_to_newsletters_page( $message, 'error' );
			}
			self::add_account_notice( $message, 'error' );
			return;
		}
		if ( ! self::has_subscription_management() ) {
			return;
		}
		if ( ! is_user_logged_in() || ! self::is_email_verified() ) {
			$message = is_user_logged_in()
				? __( 'Verify your email address to change your newsletters.', 'newspack-newsletters' )
				: __( 'Sign in to change your newsletters.', 'newspack-newsletters' );
			if ( $wants_json ) {
				wp_send_json_error( [ 'message' => $message ], 403 );
			}
			if ( is_user_logged_in() ) {
				self::redirect_to_newsletters_page( $message, 'error' );
			}
			self::add_account_notice( $message, 'error' );
			return;
		}

		$email = get_userdata( get_current_user_id() )->user_email;

		if ( isset( $_POST[ self::UNSUBSCRIBE_ALL ] ) ) {
			$result = self::unsubscribe_reader_from_all( $email );
			if ( $wants_json ) {
				if ( is_wp_error( $result ) ) {
					$data = (array) $result->get_error_data();
					wp_send_json_error(
						[
							'message' => $result->get_error_message(),
							'removed' => isset( $data['removed'] ) ? $data['removed'] : [],
						],
						400
					);
				}
				wp_send_json_success( $result );
			}
			if ( is_wp_error( $result ) ) {
				self::redirect_to_newsletters_page( $result->get_error_message(), 'error' );
			}
			self::redirect_to_newsletters_page( $result['message'] );
		}

		if ( isset( $_POST[ self::LIST_ID_FIELD ], $_POST[ self::LIST_ACTION_FIELD ] ) ) {
			$list_id = sanitize_text_field( wp_unslash( $_POST[ self::LIST_ID_FIELD ] ) );
			$result  = self::update_reader_list(
				$email,
				$list_id,
				sanitize_text_field( wp_unslash( $_POST[ self::LIST_ACTION_FIELD ] ) ),
				! empty( $_POST[ self::CONFIRM_FIELD ] )
			);
			if ( $wants_json ) {
				if ( is_wp_error( $result ) ) {
					wp_send_json_error( [ 'message' => $result->get_error_message() ], 400 );
				}
				wp_send_json_success( $result );
			}
			if ( is_wp_error( $result ) && 'newspack_newsletters_confirm_required' === $result->get_error_code() ) {
				self::redirect_to_newsletters_page( '', 'success', [ self::CONFIRM_UNSUBSCRIBE => rawurlencode( $list_id ) ], '#newspack-newsletters-confirm-unsubscribe' );
			}
			if ( is_wp_error( $result ) ) {
				self::redirect_to_newsletters_page( $result->get_error_message(), 'error' );
			}
			self::redirect_to_newsletters_page( $result['message'], 'success', self::get_subscribed_query_args( $result['lists_to_add'] ) );
		}

		$lists  = isset( $_POST['lists'] ) && is_array( $_POST['lists'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['lists'] ) ) : [];
		$result = self::save_reader_lists( $email, $lists );
		if ( is_wp_error( $result ) ) {
			self::redirect_to_newsletters_page( $result->get_error_message(), 'error' );
		}
		if ( false === $result['result'] ) {
			self::redirect_to_newsletters_page( __( 'You must select newsletters to update.', 'newspack-newsletters' ), 'error' );
		}
		self::redirect_to_newsletters_page( __( 'Newsletters updated.', 'newspack-newsletters' ), 'success', self::get_subscribed_query_args( $result['lists_to_add'] ) );
	}

	/**
	 * The query args that flag the lists a reader just joined, so the page can
	 * report the sign-up activity.
	 *
	 * @param string[] $lists_to_add Lists the reader just joined.
	 *
	 * @return array
	 */
	private static function get_subscribed_query_args( $lists_to_add ) {
		return empty( $lists_to_add ) ? [] : [ self::SUBSCRIPTION_UPDATE . '_subscribed' => implode( ',', array_map( 'rawurlencode', $lists_to_add ) ) ];
	}

	/**
	 * Finish an update posted without JavaScript: keep its notice for the next page
	 * load and redirect to the Newsletters page, so a reload can't post it again.
	 *
	 * @param string $message    Notice for the reader, or '' for none.
	 * @param string $type       Notice type: 'success' | 'error'.
	 * @param array  $query_args Query args to add to the page URL.
	 * @param string $fragment   Fragment to add to the page URL, with its `#`.
	 */
	private static function redirect_to_newsletters_page( $message, $type = 'success', $query_args = [], $fragment = '' ): never {
		if ( '' !== $message ) {
			set_transient(
				self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
				[
					'message' => $message,
					'type'    => $type,
				],
				MINUTE_IN_SECONDS
			);
		}
		wp_safe_redirect( add_query_arg( $query_args, self::get_newsletters_page_url() ) . $fragment );
		exit;
	}

	/**
	 * Whether this request is for the My Account page. My_Account::is_account_page()
	 * covers both the WooCommerce and native shells; without newspack-plugin,
	 * WooCommerce's own check applies.
	 *
	 * @return bool
	 */
	private static function is_account_request(): bool {
		if ( method_exists( 'Newspack\My_Account', 'is_account_page' ) ) {
			return \Newspack\My_Account::is_account_page();
		}
		return ! function_exists( 'is_account_page' ) || is_account_page();
	}

	/**
	 * Show the notice an update left before its redirect.
	 */
	public static function show_update_notice(): void {
		if ( ! is_user_logged_in() || ! self::is_account_request() ) {
			return;
		}
		$key    = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );
		self::add_account_notice( (string) $notice['message'], isset( $notice['type'] ) ? (string) $notice['type'] : 'success' );
	}

	/**
	 * Sign the reader up for one list, or unsubscribe them from it, leaving
	 * their other lists untouched.
	 *
	 * Only the one list is sent to the ESP, so two requests in flight at once
	 * cannot undo each other the way a full-set update would.
	 *
	 * A premium list the reader can't join is shown on the page but refused here
	 * like any list the page doesn't offer; the reader can only leave it. Leaving a
	 * premium list that comes with their subscription needs `$confirmed`.
	 *
	 * @param string $email     Reader email address.
	 * @param string $list_id   Public ID of the list.
	 * @param string $action    'subscribe' or 'unsubscribe'.
	 * @param bool   $confirmed Whether the reader confirmed leaving a premium list.
	 *
	 * @return array|WP_Error {
	 *     @type bool     $subscribed   Whether the reader is now on the list.
	 *     @type string   $message      Confirmation for the reader.
	 *     @type string[] $lists_to_add Lists the reader just joined.
	 * }
	 */
	public static function update_reader_list( $email, $list_id, $action, $confirmed = false ) {
		$page_lists = self::get_page_lists();
		$lists      = is_wp_error( $page_lists ) ? $page_lists : $page_lists['lists'];
		if ( is_wp_error( $lists ) || ! isset( $lists[ $list_id ] ) || ! in_array( $action, [ 'subscribe', 'unsubscribe' ], true ) || ( 'subscribe' === $action && ! self::can_join_list( $page_lists, $list_id ) ) ) {
			return new WP_Error( 'newspack_newsletters_invalid_list', __( "This newsletter isn't available anymore. Reload the page to see the current list.", 'newspack-newsletters' ) );
		}

		$current_lists = self::get_contact_lists( $email );
		if ( ! is_array( $current_lists ) ) {
			return new WP_Error( 'newspack_newsletters_contact_lists_unavailable', __( "We couldn't update your newsletters. Reload the page and try again.", 'newspack-newsletters' ) );
		}

		$list_id      = (string) $list_id;
		$subscribe    = 'subscribe' === $action;
		$title        = wp_specialchars_decode( (string) $lists[ $list_id ]['title'], ENT_QUOTES );
		$is_on_list   = in_array( $list_id, array_map( 'strval', $current_lists ), true );
		$lists_to_add = [];

		if ( ! $subscribe && $is_on_list && ! $confirmed && self::is_included_premium_list( $page_lists, $list_id ) ) {
			return new WP_Error(
				'newspack_newsletters_confirm_required',
				/* translators: %s: Newsletter name. */
				sprintf( __( 'Confirm you want to unsubscribe from %s.', 'newspack-newsletters' ), $title )
			);
		}

		if ( $subscribe && ! $is_on_list ) {
			$lists_config = self::get_lists_config();
			$is_new       = is_wp_error( $lists_config ) || empty( array_intersect( array_map( 'strval', $current_lists ), array_map( 'strval', array_keys( $lists_config ) ) ) );
			$result       = self::add_reader_to_list( $email, $list_id, $is_new );
			$lists_to_add = [ $list_id ];
		} elseif ( ! $subscribe && $is_on_list ) {
			$result = Newspack_Newsletters_Contacts::add_and_remove_lists( $email, [], [ $list_id ], 'User unsubscribed from a list on My Account page' );
		} elseif ( ! $subscribe && empty( $current_lists ) ) {
			// Providers report a failed read as no lists, so this can't be confirmed as done.
			Newspack_Newsletters_Logger::log( 'Unsubscribe not confirmed: the ESP reported no lists for this contact.' );
			do_action(
				'newspack_log',
				'newspack_newsletters_unsubscribe_not_confirmed',
				'The ESP reported no lists for this contact',
				[
					'type'       => 'debug',
					'data'       => [ 'list' => $list_id ],
					'user_email' => $email,
					'file'       => 'newspack_esp_sync',
				]
			);
			return new WP_Error(
				'newspack_newsletters_unsubscribe_not_confirmed',
				/* translators: %s: Newsletter name. */
				sprintf( __( "We couldn't confirm you're unsubscribed from %s. Reload the page to check your newsletters.", 'newspack-newsletters' ), $title )
			);
		} else {
			$result = true;
		}

		if ( is_wp_error( $result ) ) {
			$provider = Newspack_Newsletters::get_service_provider();
			$message  = $provider
				? $provider->get_reader_error_message(
					[
						'email' => $email,
						'lists' => [ $list_id ],
					],
					$result
				)
				: $result->get_error_message();
			return new WP_Error( $result->get_error_code(), $message );
		}

		return [
			'subscribed'   => $subscribe,
			'message'      => $subscribe
				/* translators: %s: Newsletter name. */
				? sprintf( __( "You're signed up for %s.", 'newspack-newsletters' ), $title )
				/* translators: %s: Newsletter name. */
				: sprintf( __( "You've unsubscribed from %s.", 'newspack-newsletters' ), $title ),
			'lists_to_add' => $lists_to_add,
		];
	}

	/**
	 * Add a reader to one list. A reader on none of the site's lists goes through
	 * Contacts::subscribe(), as on every sign-up form, so their first newsletter
	 * fires the sign-up hook even when the ESP already has them on unrelated lists.
	 * Anyone else gets the one list added, after the same sign-up gate.
	 *
	 * @param string $email   Reader email address.
	 * @param string $list_id Public ID of the list.
	 * @param bool   $is_new  Whether the reader is on none of the site's lists.
	 *
	 * @return bool|WP_Error
	 */
	private static function add_reader_to_list( $email, $list_id, $is_new ) {
		$context = 'User subscribed to a list on My Account page';
		if ( $is_new ) {
			return Newspack_Newsletters_Contacts::subscribe( [ 'email' => $email ], [ $list_id ], false, $context );
		}
		$allowed = Newspack_Newsletters_Contacts::get_allowed_lists( [ $list_id ], [ 'email' => $email ], $context );
		Newspack_Newsletters_Contacts::log_sign_up_lists( [ $list_id ], $allowed, $email, $context );
		if ( ! in_array( $list_id, $allowed, true ) ) {
			return self::get_lists_not_allowed_error();
		}
		return Newspack_Newsletters_Contacts::add_and_remove_lists( $email, [ $list_id ], [], $context );
	}

	/**
	 * The error for a sign-up the access rules refuse.
	 *
	 * @return WP_Error
	 */
	private static function get_lists_not_allowed_error() {
		return new WP_Error( 'newspack_newsletters_lists_not_allowed', __( "The selected newsletters aren't available for this email address.", 'newspack-newsletters' ) );
	}

	/**
	 * Save the full set of lists a reader wants, through the same contact
	 * methods (and so the same ESP sync and Data Events) as every other
	 * My Account update.
	 *
	 * A list is added only when the page's own buttons could add it: Woo
	 * Memberships gates lists on the page's lists, not on the lists config the
	 * contact update reads.
	 *
	 * @param string   $email Reader email address.
	 * @param string[] $lists Public IDs of every list the reader should be on.
	 *
	 * @return array|WP_Error {
	 *     @type bool          $result       Result of the contact update. False when nothing changed.
	 *     @type string[]      $lists_to_add Lists the reader just joined.
	 * }
	 */
	private static function save_reader_lists( $email, $lists ) {
		$page_lists = self::get_page_lists();
		if ( is_wp_error( $page_lists ) ) {
			return $page_lists;
		}
		$lists        = array_map( 'strval', $lists );
		$lists_to_add = [];
		foreach ( array_keys( $page_lists['lists'] ) as $list_id ) {
			if ( in_array( (string) $list_id, $lists, true ) && self::can_join_list( $page_lists, (string) $list_id ) ) {
				$lists_to_add[] = (string) $list_id;
			}
		}
		$is_subscriber = false !== self::is_newsletter_subscriber( $email );
		$context       = $is_subscriber ? 'User updated their subscriptions on My Account page' : 'User subscribed on My Account page';
		$current_lists = [];
		if ( $is_subscriber ) {
			$current_lists = self::get_contact_lists( $email );
			if ( ! is_array( $current_lists ) ) {
				return new WP_Error( 'newspack_newsletters_contact_lists_unavailable', __( "We couldn't update your newsletters. Reload the page and try again.", 'newspack-newsletters' ) );
			}
			$current_lists = array_map( 'strval', $current_lists );
		}
		$requested    = array_values( array_diff( $lists_to_add, $current_lists ) );
		$lists_to_add = Newspack_Newsletters_Contacts::get_allowed_lists( $requested, [ 'email' => $email ], $context );
		Newspack_Newsletters_Contacts::log_sign_up_lists( $requested, $lists_to_add, $email, $context );
		if ( ! empty( $requested ) && empty( $lists_to_add ) ) {
			return self::get_lists_not_allowed_error();
		}
		if ( ! $is_subscriber ) {
			$result = empty( $lists_to_add ) ? false : Newspack_Newsletters_Contacts::subscribe( [ 'email' => $email ], $lists_to_add, false, $context, true );
		} else {
			$result = Newspack_Newsletters_Contacts::update_lists( $email, array_merge( array_intersect( $lists, $current_lists ), $lists_to_add ), $context );
		}
		if ( is_wp_error( $result ) ) {
			$provider = Newspack_Newsletters::get_service_provider();
			$message  = $provider
				? $provider->get_reader_error_message(
					[
						'email' => $email,
						'lists' => $lists,
					],
					$result
				)
				: $result->get_error_message();
			return new WP_Error( $result->get_error_code(), $message );
		}
		return [
			'result'       => $result,
			'lists_to_add' => $lists_to_add,
		];
	}
}
// Boot only when the main plugin file loaded this, not another plugin's autoloader.
if ( defined( 'NEWSPACK_NEWSLETTERS_PLUGIN_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, set by the main plugin file.
	Newspack_Newsletters_Subscription::init();
}
