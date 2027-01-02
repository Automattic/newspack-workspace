<?php
/**
 * Reader Activation (publicly rebranded as "Audience Management").
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Recaptcha;
use Newspack\Reader_Activation\Sync;
use Newspack\Renewal;
use Newspack\WooCommerce_My_Account;

defined( 'ABSPATH' ) || exit;

/**
 * Reader Activation Class.
 *
 * "Reader Activation" (RAS) is the code name for the product feature called
 * "Audience Management". The two mean the same thing. Public identifiers keep the
 * code name because sites and other plugins depend on them: this class, the
 * `newspack_reader_activation_*` options and hooks, and the
 * `window.newspackReaderActivation` JS API. The wp-admin "Audience" menu is
 * wider than this feature: it also holds Campaigns, Donations and Subscriptions.
 */
final class Reader_Activation {

	const OPTIONS_PREFIX = 'newspack_reader_activation_';

	const AUTH_READER_COOKIE        = 'np_auth_reader';
	const AUTH_INTENTION_COOKIE     = 'np_auth_intention';
	const SCRIPT_HANDLE             = 'newspack-reader-activation';
	const AUTH_SCRIPT_HANDLE        = 'newspack-reader-auth';
	const NEWSLETTERS_SCRIPT_HANDLE = 'newspack-newsletters-signup';

	/**
	 * Transient that caches the list of published content gates currently forcing
	 * post-registration verification on. Recomputed lazily and invalidated whenever
	 * a gate post is saved or deleted.
	 */
	const VERIFICATION_REQUIRED_GATES_TRANSIENT = 'newspack_verification_required_gates';

	/**
	 * Reader user meta keys.
	 */
	const READER                            = 'np_reader';
	const EMAIL_VERIFIED                    = 'np_reader_email_verified';
	const WITHOUT_PASSWORD                  = 'np_reader_without_password';
	const REGISTRATION_METHOD               = 'np_reader_registration_method';
	const REGISTRATION_PAGE                 = 'np_reader_registration_page';
	const REGISTRATION_UTM_SOURCE           = 'np_reader_registration_utm_source';
	const REGISTRATION_UTM_MEDIUM           = 'np_reader_registration_utm_medium';
	const REGISTRATION_UTM_CAMPAIGN         = 'np_reader_registration_utm_campaign';
	const CONNECTED_ACCOUNT                 = 'np_reader_connected_account';
	const READER_SAVED_GENERIC_DISPLAY_NAME = 'np_reader_saved_generic_display_name';

	/**
	 * Unverified email rate limiting
	 */
	const LAST_EMAIL_DATE = 'np_reader_last_email_date';
	const EMAIL_INTERVAL  = 10; // 10 seconds

	/**
	 * Auth form.
	 */
	const AUTH_FORM_ACTION  = 'reader-activation-auth-form';
	const AUTH_FORM_OPTIONS = [
		'signin',
		'register',
		'link',
		'pwd',
	];

	/**
	 * Field an auth form sends when it has a step for the site's custom registration fields.
	 */
	const AUTH_FORM_REGISTRATION_STEP = 'registration_step';

	/**
	 * Registration methods that don't require account verification.
	 */
	const SSO_REGISTRATION_METHODS = [ 'google' ];

	/**
	 * OAuth routes to intercept for RAS login redirection.
	 */
	const OAUTH_REDIRECT_ROUTES = [ '/oauth/authorize' ];

	/**
	 * Newsletters signup form.
	 */
	const NEWSLETTERS_SIGNUP_FORM_ACTION = 'reader-activation-newsletters-signup';

	/**
	 * Whether the session is authenticating a newly registered reader
	 *
	 * @var bool
	 */
	private static $is_new_reader_auth = false;

	/**
	 * UI labels for reader activation flows.
	 *
	 * @var mixed[]
	 */
	private static $reader_activation_labels = [];

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
		\add_action( 'wp_footer', [ __CLASS__, 'render_auth_modal' ] );
		\add_action( 'wp_footer', [ __CLASS__, 'render_verification_modal' ] );
		\add_action( 'wp_footer', [ __CLASS__, 'render_confirmation_modal' ] );
		\add_action( 'wp_footer', [ __CLASS__, 'render_newsletters_signup_modal' ] );

		// Invalidate the verification-required-gates cache whenever a gate post changes.
		// Hooked at class-load time (not gated by is_enabled()) so the cache stays correct
		// for sites that toggle RAS on/off and edit gates while it's disabled.
		if ( class_exists( 'Newspack\Content_Gate' ) ) {
			\add_action( 'save_post_' . \Newspack\Content_Gate::GATE_CPT, [ __CLASS__, 'flush_verification_required_gates_cache' ] );
			\add_action( 'deleted_post', [ __CLASS__, 'maybe_flush_verification_required_gates_cache' ], 10, 2 );
		}
		\add_action( 'wp_ajax_newspack_reader_activation_newsletters_signup', [ __CLASS__, 'newsletters_signup' ] );
		\add_action( 'woocommerce_customer_reset_password', [ __CLASS__, 'login_after_password_reset' ] );

		if ( self::is_enabled() ) {
			\add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
			\add_action( 'clear_auth_cookie', [ __CLASS__, 'clear_auth_intention_cookie' ] );
			\add_action( 'clear_auth_cookie', [ __CLASS__, 'clear_auth_reader_cookie' ] );
			\add_action( 'set_auth_cookie', [ __CLASS__, 'clear_auth_intention_cookie' ] );
			\add_filter( 'login_form_defaults', [ __CLASS__, 'add_auth_intention_to_login_form' ], 20 );
			\add_action( 'wp_login', [ __CLASS__, 'login_set_reader_cookie' ], 10, 2 );
			\add_action( 'resetpass_form', [ __CLASS__, 'set_reader_verified' ] );
			\add_action( 'password_reset', [ __CLASS__, 'set_reader_verified' ] );
			\add_action( 'password_reset', [ __CLASS__, 'set_reader_has_password' ] );
			\add_action( 'profile_update', [ __CLASS__, 'maybe_set_reader_has_password' ], 10, 3 );
			\add_action( 'newspack_magic_link_authenticated', [ __CLASS__, 'set_reader_verified' ] );
			\add_action( 'auth_cookie_expiration', [ __CLASS__, 'auth_cookie_expiration' ], 10, 3 );
			\add_action( 'init', [ __CLASS__, 'setup_nav_menu' ] );
			\add_action( 'wc_get_template', [ __CLASS__, 'replace_woocommerce_auth_form' ], 10, 2 );
			\add_action( 'template_redirect', [ __CLASS__, 'process_auth_form' ] );
			\add_filter( 'woocommerce_new_customer_data', [ __CLASS__, 'canonize_user_data' ] );
			\add_filter( 'wp_pre_insert_user_data', [ __CLASS__, 'validate_user_data' ], 10, 4 );
			\add_filter( 'woocommerce_add_error', [ __CLASS__, 'better_display_name_error' ] );
			\add_filter( 'amp_native_post_form_allowed', '__return_true' );
			\add_filter( 'woocommerce_email_actions', [ __CLASS__, 'disable_woocommerce_new_user_email' ] );
			\add_filter( 'retrieve_password_notification_email', [ __CLASS__, 'password_reset_configuration' ], 10, 4 );
			\add_action( 'lostpassword_post', [ __CLASS__, 'set_password_reset_mail_content_type' ] );
			\add_filter( 'lostpassword_errors', [ __CLASS__, 'rate_limit_lost_password' ], 10, 2 );
			\add_filter( 'newspack_esp_sync_contact', [ __CLASS__, 'set_mailchimp_sync_contact_status' ], 10, 2 );
			\add_filter( 'login_url', [ __CLASS__, 'redirect_oauth_to_ras_login' ], 10, 3 );
			\add_filter( 'show_admin_bar', [ __CLASS__, 'hide_admin_bar_for_readers' ] ); // phpcs:ignore WordPressVIPMinimum.UserExperience.AdminBarRemoval.RemovalDetected

			/**
			 * If RAS is enabled, we assume that any user created by Woo is a reader, without a password and unverified.
			 */
			\add_action( 'woocommerce_created_customer', [ __CLASS__, 'add_default_reader_metadata' ] );
			\add_action( 'woocommerce_payment_complete', [ __CLASS__, 'verify_reader_account' ] );
		}
	}

	/**
	 * Enqueue front-end scripts.
	 */
	public static function enqueue_scripts() {
		$authenticated_email = \is_user_logged_in() && self::is_user_reader( \wp_get_current_user() ) ? \wp_get_current_user()->user_email : '';
		// `newspack_commons` holds the shared (code-split) modules these scripts
		// depend on at runtime, so it must load first. Declaring it as a dependency
		// (combined with `defer` instead of `async` below) guarantees the load order
		// even when an optimization plugin (e.g. Perfmatters) delays the scripts. See NPPM-2951.
		$script_dependencies = [ 'newspack_commons' ];
		$script_data         = [
			'auth_intention_cookie'      => self::AUTH_INTENTION_COOKIE,
			'cid_cookie'                 => NEWSPACK_CLIENT_ID_COOKIE_NAME,
			'is_logged_in'               => \is_user_logged_in(),
			'authenticated_email'        => $authenticated_email,
			'otp_auth_action'            => Magic_Link::OTP_AUTH_ACTION,
			'otp_rate_interval'          => Magic_Link::RATE_INTERVAL,
			'auth_action_result'         => Magic_Link::AUTH_ACTION_RESULT,
			'account_url'                => My_Account::get_endpoint_url(),
			'exit_link_page_role'        => My_Account::get_exit_link_page_role(),
			'exit_link_story_url'        => My_Account::get_exit_link_story_url(),
			'is_ras_enabled'             => self::is_enabled(),
			'verify_new_reader_accounts' => self::show_post_registration_verification(),
			'verification_url'           => \admin_url( 'admin-ajax.php' ),
			'check_email_url'            => \rest_url( NEWSPACK_API_NAMESPACE . '/reader-activation/check-email' ),
			'sign_in_display'            => Sign_In_Page::is_active() ? Sign_In_Page::DISPLAY_PAGE : Sign_In_Page::DISPLAY_MODAL,
			'sign_in_page'               => Sign_In_Page::is_page_request() ? '1' : '',
			'sign_in_lost_password'      => Sign_In_Page::is_lost_password_request() ? '1' : '',
		];

		$script_data = array_merge( $script_data, Reader_Registration::get_script_data() );

		$account_return_url = My_Account_Sign_In_Redirect::get_sign_in_return_url();
		if ( \is_user_logged_in() && '' !== $account_return_url ) {
			$script_data['account_return_url'] = $account_return_url;
			if ( My_Account_Sign_In_Redirect::reader_must_verify() ) {
				$script_data['account_verification_nonce'] = \wp_create_nonce( 'newspack_reader_registration_verification' );
			}
		}
		if ( Sign_In_Page::is_verify_request() ) {
			$sign_in_return_url                        = Sign_In_Page::get_return_or_endpoint_url();
			$script_data['account_verification_nonce'] = \wp_create_nonce( 'newspack_reader_registration_verification' );
			$script_data['sign_in_return_url']         = '' !== $sign_in_return_url ? $sign_in_return_url : My_Account::get_endpoint_url();
		}

		if ( Recaptcha::can_use_captcha() ) {
			$recaptcha_version                = Recaptcha::get_setting( 'version' );
			$script_dependencies[]            = Recaptcha::SCRIPT_HANDLE;
			$script_data['captcha_site_key']  = Recaptcha::get_site_key();
			$script_data['captcha_version']   = $recaptcha_version;
		}

		Newspack::load_common_assets();

		/**
		* Reader Activation Frontend Library.
		*/
		\wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Newspack::plugin_url() . '/dist/reader-activation.js',
			$script_dependencies,
			Newspack::asset_version( 'reader-activation' ),
			[
				'strategy'  => 'defer',
				'in_footer' => true,
			]
		);
		\wp_localize_script(
			self::SCRIPT_HANDLE,
			'newspack_ras_config',
			$script_data
		);
		\wp_script_add_data( self::SCRIPT_HANDLE, 'defer', true );
		\wp_script_add_data( self::SCRIPT_HANDLE, 'amp-plus', true );

		/**
		 * Filters whether to enqueue the reader auth scripts.
		 *
		 * @param bool $allow_reg_block_render Whether to allow the registration block to render.
		 */
		if ( apply_filters( 'newspack_reader_activation_should_render_auth', true ) ) {
			/**
			* Reader Authentication
			*/
			\wp_enqueue_script(
				self::AUTH_SCRIPT_HANDLE,
				Newspack::plugin_url() . '/dist/reader-auth.js',
				\wp_script_is( 'newspack-ui', 'registered' ) ? [ self::SCRIPT_HANDLE, 'newspack-ui' ] : [ self::SCRIPT_HANDLE ],
				Newspack::asset_version( 'reader-auth' ),
				[
					'strategy'  => 'defer',
					'in_footer' => true,
				]
			);
			\wp_localize_script( self::AUTH_SCRIPT_HANDLE, 'newspack_reader_activation_labels', self::get_reader_activation_labels() );
			\wp_script_add_data( self::AUTH_SCRIPT_HANDLE, 'defer', true );
			\wp_script_add_data( self::AUTH_SCRIPT_HANDLE, 'amp-plus', true );
			\wp_enqueue_style(
				self::AUTH_SCRIPT_HANDLE,
				Newspack::plugin_url() . '/dist/reader-auth.css',
				\wp_style_is( 'newspack-ui', 'registered' ) ? [ 'newspack-ui' ] : [],
				Newspack::asset_version( 'reader-auth' )
			);
		}

		if ( self::is_newsletters_signup_available() ) {
			/**
			* Newsletters Signup.
			*/
			\wp_enqueue_script(
				self::NEWSLETTERS_SCRIPT_HANDLE,
				Newspack::plugin_url() . '/dist/newsletters-signup.js',
				[ self::SCRIPT_HANDLE ],
				Newspack::asset_version( 'newsletters-signup' ),
				[
					'strategy'  => 'defer',
					'in_footer' => true,
				]
			);

			\wp_localize_script(
				self::NEWSLETTERS_SCRIPT_HANDLE,
				'newspack_reader_activation_newsletters',
				[
					'newspack_ajax_url' => admin_url( 'admin-ajax.php' ),
					'newsletters_url'   => \get_rest_url( null, NEWSPACK_API_NAMESPACE . '/reader-newsletter-signup-lists' ),
				]
			);

			\wp_script_add_data( self::NEWSLETTERS_SCRIPT_HANDLE, 'defer', true );
			\wp_enqueue_style(
				self::NEWSLETTERS_SCRIPT_HANDLE,
				Newspack::plugin_url() . '/dist/newsletters-signup.css',
				[],
				Newspack::asset_version( 'newsletters-signup' )
			);
		}
	}

	/**
	 * Register routes.
	 */
	public static function register_routes() {
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/reader-newsletter-signup-lists',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_render_newsletters_signup_form' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Get labels for reader activation flows.
	 *
	 * The `signin` labels `otp_title` and `go_back` are not rendered. They stay in the
	 * defaults, and so in the localized `window.newspack_reader_activation_labels`,
	 * because `newspack_reader_activation_auth_labels` filters and custom scripts may
	 * set or read them.
	 *
	 * @param string|null $key Key of the label to return (optional).
	 *
	 * @return mixed[]|string The label string or an array of labels keyed by string.
	 */
	private static function get_reader_activation_labels( $key = null ) {
		if ( empty( self::$reader_activation_labels ) ) {
			$default_labels = [
				'title'                    => __( 'Sign in or register', 'newspack-plugin' ),
				'invalid_email'            => __( 'Please enter a valid email address.', 'newspack-plugin' ),
				'invalid_password'         => __( 'Please enter a password.', 'newspack-plugin' ),
				'invalid_display'          => __( 'Display name cannot match your email address. Please choose a different display name.', 'newspack-plugin' ),
				'blocked_popup'            => __( 'The popup has been blocked. Allow popups for the site and try again.', 'newspack-plugin' ),
				'code_sent'                => __( 'Code sent! Check your inbox.', 'newspack-plugin' ),
				'code_resent'              => __( 'Code resent! Check your inbox.', 'newspack-plugin' ),
				'verification_error'       => __( 'Something went wrong. Please try again.', 'newspack-plugin' ),
				'create_account'           => __( 'Create an account', 'newspack-plugin' ),
				'signin'                   => [
					'title'           => __( 'Sign in or register', 'newspack-plugin' ),
					'success_title'   => __( 'Success! You’re signed in.', 'newspack-plugin' ),
					'success_message' => __( 'Login successful!', 'newspack-plugin' ),
					'continue'        => __( 'Continue', 'newspack-plugin' ),
					'resend_code'     => __( 'Resend code', 'newspack-plugin' ),
					'otp'             => __( 'Email me a code instead', 'newspack-plugin' ),
					'otp_title'       => __( 'Enter the code sent to your email', 'newspack-plugin' ),
					'forgot_password' => __( 'Forgot password', 'newspack-plugin' ),
					'create_account'  => __( 'Create an account', 'newspack-plugin' ),
					'register'        => __( 'Sign in to an existing account', 'newspack-plugin' ),
					'go_back'         => __( 'Go back', 'newspack-plugin' ),
					'set_password'    => __( 'Add a password (optional)', 'newspack-plugin' ),
				],
				'verify_modal'             => [
					'title'         => __( 'Verify your email address', 'newspack-plugin' ),
					'success_title' => __( 'Your email address is verified.', 'newspack-plugin' ),
				],
				'register'                 => [
					'title'               => __( 'Create an account', 'newspack-plugin' ),
					'success_title'       => __( 'Success! Your account was created and you’re signed in.', 'newspack-plugin' ),
					'success_description' => __( 'In the future, you’ll sign in with a magic link, or a code sent to your email. If you’d rather use a password, you can add one below.', 'newspack-plugin' ),
				],
				'verify'                   => __( 'Thank you for verifying your account!', 'newspack-plugin' ),
				'magic_link'               => __( 'Please check your inbox for an authentication link.', 'newspack-plugin' ),
				'password_reset_interval'  => __( 'Please wait a moment before requesting another password reset email.', 'newspack-plugin' ),
				'account_link'             => [
					'signedin'  => __( 'My Account', 'newspack-plugin' ),
					'signedout' => __( 'Sign In', 'newspack-plugin' ),
				],
				'newsletters_cta'          => __( 'Subscribe to our newsletter', 'newspack-plugin' ),
				'newsletters_confirmation' => sprintf(
					// Translators: %s is the site name.
					__( 'Thanks for supporting %s.', 'newspack-plugin' ),
					get_option( 'blogname' )
				),
				'newsletters_continue'     => __( 'Continue', 'newspack-plugin' ),
				'newsletters_details'      => sprintf(
					// Translators: %s is the site name.
					__( 'Get the best of %s directly in your email inbox.', 'newspack-plugin' ),
					get_bloginfo( 'name' )
				),
				'newsletters_success'      => __( 'Signup successful!', 'newspack-plugin' ),
				'newsletters_title'        => __( 'Sign up for newsletters', 'newspack-plugin' ),
				'auth_form_action'         => self::AUTH_FORM_ACTION,
				// Subscription tiers labels.
				'sign_in_to_upgrade'       => __( 'Sign in to upgrade', 'newspack-plugin' ),
				'register_to_upgrade'      => __( 'Register to upgrade', 'newspack-plugin' ),
			];

			/**
			* Filters the global labels for reader activation auth flow.
			*
			* @param mixed[] $labels Labels keyed by name.
			*/
			$filtered_labels = apply_filters( 'newspack_reader_activation_auth_labels', $default_labels );

			foreach ( $default_labels as $label_key => $label ) {
				if ( isset( $filtered_labels[ $label_key ] ) ) {
					if ( is_array( $label ) && is_array( $filtered_labels[ $label_key ] ) ) {
						self::$reader_activation_labels[ $label_key ] = array_merge( $label, $filtered_labels[ $label_key ] );
					} elseif ( is_string( $label ) && is_string( $filtered_labels[ $label_key ] ) ) {
						self::$reader_activation_labels[ $label_key ] = $filtered_labels[ $label_key ];
					} else {
						// If filtered label type doesn't match, fallback to default.
						self::$reader_activation_labels[ $label_key ] = $label;
					}
				} else {
					self::$reader_activation_labels[ $label_key ] = $label;
				}
			}
		}

		if ( ! $key ) {
			return self::$reader_activation_labels;
		}

		return self::$reader_activation_labels[ $key ] ?? '';
	}

	/**
	 * Get settings config with default values.
	 *
	 * @return mixed[] Settings default values keyed by their name.
	 */
	private static function get_settings_config() {
		$settings_config = [
			'enabled'                                      => false,
			'enabled_account_link'                         => true,
			'account_link_menu_locations'                  => [ 'tertiary-menu' ],
			'newsletters_label'                            => self::get_reader_activation_labels( 'newsletters_cta' ),
			'use_custom_lists'                             => false,
			'newsletter_lists'                             => [],
			'newsletter_list_initial_size'                 => self::get_newsletters_list_initial_size(),
			'terms_text'                                   => '',
			'terms_url'                                    => '',
			'sync_esp'                                     => true,
			'metadata_prefix'                              => Sync\Metadata::get_prefix(),
			'metadata_fields'                              => Sync\Metadata::get_fields(),
			'sync_esp_delete'                              => true,
			'active_campaign_master_list'                  => '',
			'constant_contact_list_id'                     => '',
			'mailchimp_audience_id'                        => '',
			'mailchimp_reader_default_status'              => 'transactional',
			'sender_name'                                  => Emails::get_from_name(),
			'sender_email_address'                         => Emails::get_from_email(),
			'contact_email_address'                        => Emails::get_reply_to_email(),
			'woocommerce_registration_required'            => false,
			'woocommerce_checkout_privacy_policy_text'     => self::get_checkout_privacy_policy_text(),
			'woocommerce_post_checkout_success_text'       => self::get_post_checkout_success_text(),
			'woocommerce_post_checkout_registration_success_text' => self::get_post_checkout_registration_success_text(),
			'woocommerce_enable_subscription_confirmation' => false,
			'woocommerce_subscription_confirmation_text'   => self::get_subscription_confirmation_text(),
			'woocommerce_enable_terms_confirmation'        => false,
			'woocommerce_terms_confirmation_text'          => self::get_terms_confirmation_text(),
			'woocommerce_terms_confirmation_url'           => self::get_terms_confirmation_url(),
			'oauth_redirect_to_ras'                        => false,
			'verify_new_reader_accounts'                   => true,
			'my_account_links_menu'                        => '',
			'my_account_avatar_upload'                     => false,
			'my_account_alerts'                            => true,
			'my_account_overview'                          => false,
			'my_account_saved_stories_name'                => '',
			'my_account_saved_stories_save_label'          => '',
			'my_account_saved_stories_saved_label'         => '',
			'my_account_saved_stories_button_label'        => '',
			'my_account_saved_stories_button_url'          => '',
			'my_account_saved_stories_image_position'      => 'right',
			'my_account_saved_stories_image_size'          => 'small',
			'my_account_saved_stories_excerpt'             => false,
			'my_account_saved_stories_author'              => false,
			'my_account_saved_stories_author_avatar'       => false,
			'sign_in_display'                              => Sign_In_Page::DISPLAY_MODAL,
			'sign_in_logo'                                 => 0,
			'sign_in_image'                                => 0,
			'sign_in_image_position'                       => 'right',
		];

		/**
		 * Filters the global settings config for reader activation.
		 *
		 * @param mixed[] $settings_config Settings default values keyed by their name.
		 */
		return apply_filters( 'newspack_reader_activation_settings_config', $settings_config );
	}

	/**
	 * Get reader activation global settings.
	 *
	 * @return mixed[] Global settings keyed by their option name.
	 */
	public static function get_settings() {
		$config = self::get_settings_config();

		$settings = [];
		foreach ( $config as $key => $default_value ) {
			$settings[ $key ] = self::get_setting( $key );
		}

		return $settings;
	}

	/**
	 * Get a setting value.
	 *
	 * @param string $name Setting name.
	 *
	 * @return mixed Setting value.
	 */
	public static function get_setting( $name ) {
		$config = self::get_settings_config();
		if ( ! isset( $config[ $name ] ) ) {
			return null;
		}

		// Route ESP settings to the integration.
		$esp_setting = self::get_esp_integration_setting( $name );
		if ( null !== $esp_setting ) {
			return apply_filters( 'newspack_reader_activation_setting', $esp_setting, $name );
		}

		$value = \get_option( self::OPTIONS_PREFIX . $name, $config[ $name ] );

		/*
		 * Cast to the default value's type. Options come back from the database as
		 * strings, but out of a warm object cache as the type they were written with,
		 * so a setting's type would otherwise vary with cache state.
		 */
		if ( is_bool( $config[ $name ] ) ) {
			$value = (bool) $value;
		} elseif ( is_int( $config[ $name ] ) ) {
			$value = (int) $value;
		}
		return apply_filters( 'newspack_reader_activation_setting', $value, $name );
	}

	/**
	 * Get an ESP setting value from the integration instance.
	 *
	 * @param string $name Setting name.
	 * @return mixed|null The setting value, or null if this setting is not an ESP integration setting.
	 */
	private static function get_esp_integration_setting( $name ) {
		static $esp_keys = [
			'mailchimp_audience_id',
			'mailchimp_reader_default_status',
			'active_campaign_master_list',
			'constant_contact_list_id',
			'sync_esp_delete',
			'sync_esp',
		];

		if ( ! in_array( $name, $esp_keys, true ) ) {
			return null;
		}

		$esp = Reader_Activation\Integrations::get_integration( 'esp' );
		if ( ! $esp ) {
			return null;
		}

		if ( 'sync_esp' === $name ) {
			return Reader_Activation\Integrations::is_enabled( 'esp' );
		}

		return $esp->get_settings_field_value( $name );
	}

	/**
	 * Update a setting value.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Option value.
	 *
	 * @return bool True if the value was updated, false otherwise.
	 */
	public static function update_setting( $key, $value ) {
		$config = self::get_settings_config();
		if ( ! isset( $config[ $key ] ) ) {
			return false;
		}
		if ( is_bool( $value ) ) {
			$value = intval( $value );
		}
		if ( 'sign_in_display' === $key && ! in_array( $value, [ Sign_In_Page::DISPLAY_MODAL, Sign_In_Page::DISPLAY_PAGE ], true ) ) {
			$value = self::get_setting( $key );
		}
		if ( 'sign_in_image_position' === $key && ! in_array( $value, Sign_In_Page::POSITIONS, true ) ) {
			$value = self::get_setting( $key );
		}
		if ( isset( My_Account_Saved_Stories::SETTING_CHOICES[ $key ] ) && ! in_array( $value, My_Account_Saved_Stories::SETTING_CHOICES[ $key ], true ) ) {
			$value = self::get_setting( $key );
		}
		if ( in_array( $key, [ 'sign_in_logo', 'sign_in_image' ], true ) ) {
			$value = is_numeric( $value ) ? (int) $value : 0;
			if ( $value <= 0 || ! \wp_attachment_is_image( $value ) ) {
				$value = 0;
			}
		}

		/**
		 * Fires just before a setting is updated
		 *
		 * @param string $key   Option name.
		 * @param mixed  $value Option value.
		 */
		do_action( 'newspack_reader_activation_update_setting', $key, $value );

		if ( 'metadata_prefix' === $key ) {
			return Sync\Metadata::update_prefix( $value );
		}
		if ( 'metadata_fields' === $key ) {
			return Sync\Metadata::update_fields( $value );
		}

		// Route sync_esp to the integration enabled state.
		if ( 'sync_esp' === $key ) {
			if ( $value ) {
				Reader_Activation\Integrations::enable( 'esp' );
			} else {
				Reader_Activation\Integrations::disable( 'esp' );
			}
			// Also write to legacy option for backward compat with external hooks.
			\update_option( self::OPTIONS_PREFIX . $key, $value );
			return true;
		}

		// Route ESP settings to the integration.
		$esp = Reader_Activation\Integrations::get_integration( 'esp' );
		if ( $esp && null !== self::get_esp_integration_setting( $key ) ) {
			return $esp->update_settings_field_value( $key, $value );
		}

		return \update_option( self::OPTIONS_PREFIX . $key, $value );
	}

	/**
	 * Activate RAS features and publish RAS prompts + segments.
	 */
	public static function activate() {
		if ( ! method_exists( 'Newspack_Popups_Presets', 'activate_ras_presets' ) ) {
			return new \WP_Error( 'newspack_reader_activation_missing_dependencies', __( 'Newspack Campaigns plugin is required to activate Audience Management features.', 'newspack-plugin' ) );
		}

		return \Newspack_Popups_Presets::activate_ras_presets();
	}

	/**
	 * Check if the required Woo plugins are active.
	 *
	 * @return boolean True if all required plugins are active, otherwise false.
	 */
	public static function is_woocommerce_active() {
		$is_active = Donations::is_woocommerce_suite_active();

		if ( \is_wp_error( $is_active ) ) {
			return false;
		}

		return $is_active;
	}

	/**
	 * Is the Newspack Newsletters plugin configured with an ESP?
	 */
	public static function is_esp_configured() {
		$newsletters_configuration_manager = Configuration_Managers::configuration_manager_class_for_plugin_slug( 'newspack-newsletters' );

		if ( ! $newsletters_configuration_manager->is_esp_set_up() ) {
			return false;
		}

		$lists = $newsletters_configuration_manager->get_enabled_lists();
		if ( empty( $lists ) || ! is_array( $lists ) ) {
			return false;
		}

		// Can be considered fully configured if the ESP is setup and there's at least one active list.
		foreach ( $lists as $list ) {
			if ( $list['active'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the master list ID for the ESP.
	 *
	 * @param string $provider Optional ESP provider. Defaults to the configured ESP.
	 *
	 * @return string|bool Master list ID or false if not set or not available.
	 */
	public static function get_esp_master_list_id( $provider = '' ) {
		if ( empty( $provider ) && class_exists( 'Newspack_Newsletters' ) ) {
			$provider = \Newspack_Newsletters::service_provider();
		}
		switch ( $provider ) {
			case 'active_campaign':
				return self::get_setting( 'active_campaign_master_list' );
			case 'constant_contact':
				return self::get_setting( 'constant_contact_list_id' );
			case 'mailchimp':
				$audience_id = self::get_setting( 'mailchimp_audience_id' );
				/** Attempt to use list ID from "Mailchimp for WooCommerce" */
				if ( ! $audience_id && function_exists( 'mailchimp_get_list_id' ) ) {
					$audience_id = \mailchimp_get_list_id();
				}
				return ! empty( $audience_id ) ? $audience_id : false;
			default:
				return false;
		}
	}

	/**
	 * Set the contact metadata status for Mailchimp.
	 *
	 * @param array $contact The contact data to sync.
	 *
	 * @return array Modified contact data.
	 */
	public static function set_mailchimp_sync_contact_status( $contact ) {
		$allowed_statuses = [
			'transactional',
			'subscribed',
		];
		$default_status = self::get_setting( 'mailchimp_reader_default_status' );
		$status = in_array( $default_status, $allowed_statuses, true ) ? $default_status : 'transactional';

		$contact['metadata']['status_if_new'] = $status;

		return $contact;
	}

	/**
	 * Get the newsletter lists that should be rendered during registration.
	 *
	 * @return array
	 */
	public static function get_registration_newsletter_lists() {
		if ( ! class_exists( '\Newspack_Newsletters_Subscription' ) ) {
			return [];
		}

		$registration_lists = self::get_available_newsletter_lists();

		/**
		 * Filters the newsletters lists that should be rendered during registration.
		 *
		 * @param array $registration_lists Array of newsletter lists.
		 */
		return apply_filters( 'newspack_registration_newsletters_lists', $registration_lists );
	}

	/**
	 * Get the newsletter lists that should be rendered after checkout.
	 *
	 * @param string $email_address Email address. Optional.
	 *
	 * @return array
	 */
	public static function get_post_checkout_newsletter_lists( $email_address = '' ) {
		$available_lists    = self::get_available_newsletter_lists( $email_address );
		$registration_lists = [];

		if ( empty( $available_lists ) ) {
			return [];
		}

		foreach ( $available_lists as $list_id => $list ) {
			$registration_lists[ $list_id ] = $list;
		}

		/**
		 * Filters the newsletters lists that should be rendered after checkout.
		 *
		 * @param array  $registration_lists Array of newsletter lists.
		 * @param string $email_address      Email address.
		 */
		return apply_filters( 'newspack_post_registration_newsletters_lists', $registration_lists, $email_address );
	}

	/**
	 * Get all available newsletter lists.
	 *
	 * @param string $email_address Email address. Optional.
	 *
	 * @return array
	 */
	public static function get_available_newsletter_lists( $email_address = '' ) {
		if ( ! method_exists( 'Newspack_Newsletters_Subscription', 'get_lists' ) ) {
			return [];
		}
		$use_custom_lists   = self::get_setting( 'use_custom_lists' );
		$available_lists    = \Newspack_Newsletters_Subscription::get_lists_config();
		$registration_lists = [];
		if ( \is_wp_error( $available_lists ) ) {
			return [];
		}
		if ( ! $use_custom_lists ) {
			$registration_lists = $available_lists;
		} else {
			$lists = self::get_setting( 'newsletter_lists' );
			if ( empty( $lists ) ) {
				return [];
			}
			foreach ( $lists as $list ) {
				if ( isset( $available_lists[ $list['id'] ] ) ) {
					$registration_lists[ $list['id'] ]            = $available_lists[ $list['id'] ];
					$registration_lists[ $list['id'] ]['checked'] = $list['checked'] ?? false;
				}
			}
		}

		// Filter out any lists the reader is already signed up for if an email address is provided.
		if ( $email_address && method_exists( '\Newspack_Newsletters_Subscription', 'get_contact_lists' ) ) {
			$current_lists = \Newspack_Newsletters_Subscription::get_contact_lists( $email_address );
			if ( ! \is_wp_error( $current_lists ) && is_array( $current_lists ) ) {
				$filtered_lists = [];
				foreach ( $registration_lists as $list ) {
					// Skip any lists the reader is already signed up for.
					if ( in_array( $list['id'], $current_lists, true ) ) {
						continue;
					}

					$filtered_lists[ $list['id'] ] = $list;
				}
				$registration_lists = $filtered_lists;
			}
		}

		/**
		 * Filters the newsletters lists that should be rendered during registration.
		 *
		 * @param array $registration_lists Array of newsletter lists.
		 */
		return apply_filters( 'newspack_registration_newsletters_lists', $registration_lists );
	}

	/**
	 * Get an array of required plugins for satisfying Reader Revenue prerequisites.
	 * WooCommerce and Woo Subscriptions are required for Newspack, but not for RevEngine.
	 */
	public static function get_reader_revenue_required_plugins() {
		$required_plugins = [];

		if ( Donations::is_platform_wc() ) {
			$required_plugins['woocommerce'] = class_exists( 'WooCommerce' );
			$required_plugins['woocommerce-subscriptions'] = class_exists( 'WCS_Query' );
		}
		return $required_plugins;
	}

	/**
	 * Are the Legal Pages settings configured?
	 * Allows for blank values.
	 *
	 * @return bool
	 */
	public static function is_terms_configured() {
		$terms_text = \get_option( self::OPTIONS_PREFIX . 'terms_text', false );
		$terms_url  = \get_option( self::OPTIONS_PREFIX . 'terms_url', false );
		return is_string( $terms_text ) && is_string( $terms_url );
	}

	/**
	 * Are Transaction Email settings configured?
	 */
	public static function is_transactional_email_configured() {
		$sender_name           = \get_option( self::OPTIONS_PREFIX . 'sender_name', false );
		$sender_email          = \get_option( self::OPTIONS_PREFIX . 'sender_email_address', false );
		$contact_email_address = \get_option( self::OPTIONS_PREFIX . 'contact_email_address', false );

		return ! empty( $sender_name ) && ! empty( $sender_email ) && ! empty( $contact_email_address );
	}

	/**
	 * Is reCAPTCHA enabled?
	 *
	 * @return bool
	 */
	public static function is_recaptcha_enabled() {
		return method_exists( '\Newspack\Recaptcha', 'can_use_captcha' ) && \Newspack\Recaptcha::can_use_captcha();
	}

	/**
	 * Is the RAS campaign configured?
	 *
	 * @return bool
	 */
	public static function is_ras_campaign_configured() {
		return class_exists( 'Newspack_Popups_Presets' ) && (bool) get_option( \Newspack_Popups_Presets::NEWSPACK_POPUPS_RAS_LAST_UPDATED, false );
	}

	/**
	 * Get the status of the prerequisites for enabling reader activation.
	 *
	 * @return array Array of prerequisites to complete.
	 */
	public static function get_prerequisites_status() {
		$prerequisites = [
			// NPPD-1566: the 'emails' prerequisite was removed here — the
			// three transactional-email settings now live in the Emails
			// Settings modal with valid derived defaults, so they're no
			// longer a gating prereq for Reader Activation.
			'terms_conditions' => [
				'active'      => self::is_terms_configured(),
				'label'       => __( 'Legal Pages', 'newspack-plugin' ),
				'description' => __( 'Displaying legal pages like Privacy Policy and Terms of Service on your site is recommended for allowing readers to register and access their account.', 'newspack-plugin' ),
				'help_url'    => 'https://help.newspack.com/engagement/audience-management-system/',
				'warning'     => __( 'Privacy policies that tell users how you collect and use their data are essential for running a trustworthy website. While rules and regulations can differ by country, certain legal pages might be required by law.', 'newspack-plugin' ),
				'fields'      => [
					'terms_text' => [
						'label'       => __( 'Legal Pages Disclaimer Text', 'newspack-plugin' ),
						'description' => __( 'Legal pages disclaimer text to display on registration.', 'newspack-plugin' ),
					],
					'terms_url'  => [
						'label'       => __( 'Legal Pages URL', 'newspack-plugin' ),
						'description' => __( 'URL to the page containing the privacy policy or terms of service.', 'newspack-plugin' ),
					],
				],
			],
			'recaptcha'        => [
				'active'       => self::is_recaptcha_enabled(),
				'label'        => __( 'reCAPTCHA', 'newspack-plugin' ),
				'description'  => __( 'Connecting to a Google reCAPTCHA account enables enhanced anti-spam for all Newspack sign-up blocks.', 'newspack-plugin' ),
				'instructions' => __( 'Enable reCAPTCHA and enter your account credentials.', 'newspack-plugin' ),
				'help_url'     => 'https://help.newspack.com/engagement/audience-management-system/',
				'href'         => \admin_url( '/admin.php?page=newspack-settings&scrollTo=newspack-settings-recaptcha' ),
				'action_text'  => __( 'reCAPTCHA settings' ),
			],
		];

		// ESP is only relevant when Newspack Newsletters is installed.
		if ( class_exists( '\Newspack_Newsletters' ) ) {
			$prerequisites['esp'] = [
				'active'       => self::is_esp_configured(),
				'plugins'      => [
					'newspack-newsletters' => true,
				],
				'label'        => __( 'Email Service Provider (ESP)', 'newspack-plugin' ),
				'description'  => __( 'Connect to your ESP to register readers with their email addresses and send newsletters.', 'newspack-plugin' ),
				'instructions' => __( 'Connect to your email service provider (ESP) and enable at least one subscription list.', 'newspack-plugin' ),
				'help_url'     => 'https://help.newspack.com/engagement/audience-management-system/',
				'href'         => \admin_url( 'edit.php?post_type=newspack_nl_cpt&page=newspack-newsletters' ),
				'action_text'  => __( 'ESP settings' ),
			];
		}

		return $prerequisites;
	}

	/**
	 * Whether reader activation features should be enabled.
	 *
	 * @return bool True if reader activation is enabled.
	 */
	public static function is_enabled() {
		// The test environment defaults to enabled, because the great majority of the
		// suite assumes reader activation is on and predates this option being
		// meaningful in tests. The default is applied *before* the filter rather than
		// instead of it, so a test that needs the disabled path can reach it — without
		// this, `add_filter( 'newspack_reader_activation_enabled', '__return_false' )`
		// was silently inert and any behaviour behind "reader activation off" was
		// untestable.
		$is_enabled = defined( 'IS_TEST_ENV' ) && IS_TEST_ENV
			? true
			: (bool) \get_option( self::OPTIONS_PREFIX . 'enabled', false );

		/**
		 * Filters whether reader activation is enabled.
		 *
		 * @param bool $is_enabled Whether reader activation is enabled.
		 */
		return \apply_filters( 'newspack_reader_activation_enabled', $is_enabled );
	}

	/**
	 * Whether or not to render the Registration block front-end.
	 * This must be allowed to render before RAS is enabled in the context of previews.
	 *
	 * @return boolean
	 */
	public static function allow_reg_block_render() {
		if ( ! class_exists( '\Newspack_Popups' ) ) {
			return self::is_enabled();
		}

		// If RAS is not enabled yet, allow to render when previewing a campaign prompt.
		return self::is_enabled() || ( method_exists( '\Newspack_Popups', 'is_preview_request' ) && \Newspack_Popups::is_preview_request() );
	}

	/**
	 * Add auth intention email to login form defaults.
	 *
	 * @param array $defaults Login form defaults.
	 *
	 * @return array
	 */
	public static function add_auth_intention_to_login_form( $defaults ) {
		$email = self::get_auth_intention_value();
		if ( ! empty( $email ) ) {
			$defaults['label_username'] = __( 'Email address', 'newspack-plugin' );
			$defaults['value_username'] = $email;
		}
		return $defaults;
	}

	/**
	 * Clear the auth intention cookie.
	 */
	public static function clear_auth_intention_cookie() {
		/** This filter is documented in wp-includes/pluggable.php */
		if ( ! apply_filters( 'send_auth_cookies', true ) ) {
			return;
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
		setcookie( self::AUTH_INTENTION_COOKIE, ' ', time() - YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN );
	}

	/**
	 * Set the auth intention cookie.
	 *
	 * @param string $email Email address.
	 */
	public static function set_auth_intention_cookie( $email ) {
		/** This filter is documented in wp-includes/pluggable.php */
		if ( ! apply_filters( 'send_auth_cookies', true ) ) {
			return;
		}

		/**
		 * Filters the duration of the auth intention cookie expiration period.
		 *
		 * @param int    $length Duration of the expiration period in seconds.
		 * @param string $email  Email address.
		 */
		$expire = time() + \apply_filters( 'newspack_auth_intention_expiration', 30 * DAY_IN_SECONDS, $email );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
		setcookie( self::AUTH_INTENTION_COOKIE, $email, $expire, COOKIEPATH, COOKIE_DOMAIN, true );
	}

	/**
	 * Clear cookie that indicates the reader is authenticated.
	 */
	public static function clear_auth_reader_cookie() {
		/** This filter is documented in wp-includes/pluggable.php */
		if ( ! apply_filters( 'send_auth_cookies', true ) ) {
			return;
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
		setcookie( self::AUTH_READER_COOKIE, ' ', time() - YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN );
	}

	/**
	 * Set cookie to indicate the reader has been authenticated.
	 *
	 * This cookie expiration doesn't matter, as it's intended to be read right
	 * after a frontend action that might have registered/authenticated a reader.
	 *
	 * Do not use this cookie for validation.
	 *
	 * @param \WP_User $user User object.
	 */
	public static function set_auth_reader_cookie( $user ) {
		/** This filter is documented in wp-includes/pluggable.php */
		if ( ! apply_filters( 'send_auth_cookies', true ) ) {
			return;
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
		setcookie( self::AUTH_READER_COOKIE, $user->user_email, time() + HOUR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, true );
	}

	/**
	 * Set the reader cookie on wp login.
	 *
	 * @param string   $user_login User login.
	 * @param \WP_User $user       User object.
	 */
	public static function login_set_reader_cookie( $user_login, $user ) {
		if ( self::is_user_reader( $user ) ) {
			self::set_auth_reader_cookie( $user );
		}
	}

	/**
	 * Get the auth intention value.
	 *
	 * @return string|null Email address or null if not set.
	 */
	public static function get_auth_intention_value() {
		$email_address = null;
		if ( isset( $_COOKIE[ self::AUTH_INTENTION_COOKIE ] ) ) {
			// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			$email_address = \sanitize_email( $_COOKIE[ self::AUTH_INTENTION_COOKIE ] );
		}
		/**
		 * Filters the session auth intention email address.
		 *
		 * @param string|null $email_address Email address or null if not set.
		 */
		return \apply_filters( 'newspack_auth_intention', $email_address );
	}

	/**
	 * Get the reader roles.
	 */
	public static function get_reader_roles() {
		/**
		 * Filters the roles that can determine if a user is a reader.
		 *
		 * @param string[] $roles Array of user roles.
		 */
		return \apply_filters( 'newspack_reader_user_roles', [ 'subscriber', 'customer' ] );
	}

	/**
	 * Whether the user is a reader.
	 *
	 * @param \WP_User|int $user   User object or ID.
	 * @param bool         $strict Whether to check if the user was created through reader registration. Default false.
	 *
	 * @return bool Whether the user is a reader.
	 */
	public static function is_user_reader( $user, $strict = false ) {
		if ( ! is_a( $user, 'WP_User' ) ) {
			$user = \get_user_by( 'id', $user );
		}
		if ( ! $user ) {
			return false;
		}
		$is_reader = (bool) \get_user_meta( $user->ID, self::READER, true );
		$user_data = \get_userdata( $user->ID );

		if ( false === $is_reader && false === $strict ) {
			$reader_roles = self::get_reader_roles();
			if ( ! empty( $reader_roles ) ) {
				$is_reader = ! empty( array_intersect( $reader_roles, $user_data->roles ) );
			}
		}

		/**
		 * Filters roles that restricts a user from being a reader.
		 *
		 * @param string[] $roles Array of user roles that restrict a user from being a reader.
		 */
		$restricted_roles = \apply_filters( 'newspack_reader_restricted_roles', [ 'administrator', 'editor' ] );
		if ( ! empty( $restricted_roles ) && $is_reader && ! empty( array_intersect( $restricted_roles, $user_data->roles ) ) ) {
			$is_reader = false;
		}

		/**
		 * Filters whether the user is a reader.
		 *
		 * @param bool     $is_reader Whether the user is a reader.
		 * @param \WP_User $user      User object.
		 */
		return (bool) \apply_filters( 'newspack_is_user_reader', $is_reader, $user );
	}

	/**
	 * Hide the WordPress admin bar on the front end for reader-role users.
	 *
	 * Administrators and editors keep the admin bar so they can still manage the
	 * site. The behavior is filterable via `newspack_hide_admin_bar_for_readers`.
	 *
	 * @param bool $show Whether to show the admin bar.
	 * @return bool
	 */
	public static function hide_admin_bar_for_readers( $show ) {
		if ( \is_admin() ) {
			return $show;
		}
		$user = \wp_get_current_user();
		if ( ! $user || ! $user->ID || ! self::is_user_reader( $user ) ) {
			return $show;
		}
		/**
		 * Filters whether to hide the admin bar for reader-role users on the front end.
		 *
		 * @param bool     $hide Whether to hide the admin bar for this reader. Default true.
		 * @param \WP_User $user The current reader user.
		 */
		if ( \apply_filters( 'newspack_hide_admin_bar_for_readers', true, $user ) ) {
			return false;
		}
		return $show;
	}

	/**
	 * Verify email address of a reader given the user.
	 *
	 * @param \WP_User|int $user_or_user_id    User object.
	 * @param bool         $revoke_credentials Whether to revoke passwords set before verification. Pass false
	 *                                         when the verification doesn't prove, or vouch for, who controls the address,
	 *                                         or when nobody could have set credentials on the account yet.
	 *
	 * @return bool Whether the email address was verified.
	 */
	public static function set_reader_verified( $user_or_user_id, $revoke_credentials = true ) {
		if ( $user_or_user_id instanceof \WP_User ) {
			$user = $user_or_user_id;
		} elseif ( absint( $user_or_user_id ) ) {
			$user = get_user_by( 'id', $user_or_user_id );
		}

		if ( ! isset( $user ) || ! $user || self::is_reader_verified( $user ) ) {
			return false;
		}

		/** Should not verify email if user is not a reader. */
		if ( ! self::is_user_reader( $user ) ) {
			return false;
		}

		// Accounts created as readers, by registration or at checkout, carry a stored
		// "unverified" flag, and whoever created one may have set its password before
		// anyone proved the address. Accounts created any other way keep their passwords.
		if ( $revoke_credentials && \metadata_exists( 'user', $user->ID, self::EMAIL_VERIFIED ) ) {
			self::revoke_pre_verification_credentials( $user );
		}

		\update_user_meta( $user->ID, self::EMAIL_VERIFIED, true );

		WooCommerce_Connection::add_wc_notice( self::get_reader_activation_labels( 'verify' ), 'success' );

		/**
		 * Upon verification we want to destroy existing sessions to prevent a bad
		 * actor having originated the account creation from accessing the, now
		 * verified, account.
		 *
		 * If the verification is for the current user, we destroy other sessions.
		 */
		if ( get_current_user_id() === $user->ID ) {
			\wp_destroy_other_sessions();
		} else {
			$session_tokens = \WP_Session_Tokens::get_instance( $user->ID );
			$session_tokens->destroy_all();
		}

		/**
		 * Fires after a reader's email address is verified.
		 *
		 * @param \WP_User $user User object.
		 */
		do_action( 'newspack_reader_verified', $user );

		return true;
	}

	/**
	 * Revoke the password and application passwords of a reader being verified.
	 *
	 * Until the address is proven, whoever registered it may have set a password
	 * on the account, so the first verification replaces it and marks the reader
	 * as having no password, which makes the sign-in form offer an emailed link or code.
	 *
	 * @param \WP_User $user User being verified.
	 */
	private static function revoke_pre_verification_credentials( $user ) {
		// wp_set_password() clears the reset key, but verification also runs while
		// core renders the password reset form, which still needs that key to submit.
		$activation_key = \get_userdata( $user->ID )->user_activation_key;

		\wp_set_password( \wp_generate_password( 24, true, true ), $user->ID );
		if ( ! empty( $activation_key ) ) {
			global $wpdb;
			$wpdb->update( $wpdb->users, [ 'user_activation_key' => $activation_key ], [ 'ID' => $user->ID ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- The key lives only in the users table, where wp_set_password() writes it too.
			\clean_user_cache( $user->ID );
		}
		\update_user_meta( $user->ID, self::WITHOUT_PASSWORD, true );
		\WP_Application_Passwords::delete_all_application_passwords( $user->ID );

		// Changing the password invalidates every auth cookie issued before it,
		// including the one that signed the reader in to verify. Core's reset form
		// verifies while the page renders, and submitting it signs the reader out
		// anyway, so there's no session there to keep.
		$session_token = \wp_get_session_token();
		if ( \get_current_user_id() === $user->ID && $session_token && ! \doing_action( 'resetpass_form' ) ) {
			self::set_auth_cookie( $user->ID, $session_token );
		}
	}

	/**
	 * Remove "without password" meta from user.
	 *
	 * @param \WP_User|int $user_or_user_id User object or user ID.
	 *
	 * @return bool Whether the meta was removed.
	 */
	public static function set_reader_has_password( $user_or_user_id ) {
		if ( $user_or_user_id instanceof \WP_User ) {
			$user = $user_or_user_id;
		} elseif ( absint( $user_or_user_id ) ) {
			$user = get_user_by( 'id', $user_or_user_id );
		}

		if ( ! isset( $user ) || ! $user ) {
			return false;
		}

		delete_user_meta( $user->ID, self::WITHOUT_PASSWORD );
		return true;
	}

	/**
	 * Conditionally remove "without password" meta from user.
	 *
	 * If the a password is being set via user profile update,
	 * And a previous password was not set, we remove the meta.
	 *
	 * @param int      $user_id       User ID.
	 * @param \WP_User $old_user_data Old user data.
	 * @param array    $user_data     User data.
	 */
	public static function maybe_set_reader_has_password( $user_id, $old_user_data, $user_data ) {
		if ( ! self::is_user_reader( $old_user_data ) ) {
			return;
		}

		$old_password = $old_user_data->user_pass;
		$new_password = isset( $user_data['user_pass'] ) ? $user_data['user_pass'] : '';
		if ( ! empty( $new_password ) && $old_password !== $new_password ) {
			self::set_reader_has_password( $user_id );
		}
	}

	/**
	 * Whether the reader hasn't set their password.
	 *
	 * @param \WP_User|int $user_or_user_id User object or user ID.
	 *
	 * @return bool|WP_Error Whether the reader hasn't set its password or error.
	 */
	public static function is_reader_without_password( $user_or_user_id ) {
		if ( $user_or_user_id instanceof \WP_User ) {
			$user = $user_or_user_id;
		} elseif ( absint( $user_or_user_id ) ) {
			$user = get_user_by( 'id', $user_or_user_id );
		}

		if ( ! isset( $user ) || ! $user || ! self::is_user_reader( $user ) ) {
			return new \WP_Error( 'newspack_is_reader_without_password', __( 'Invalid user.', 'newspack-plugin' ) );
		}

		/**
		 * Filters whether the user should be considered a reader without a password.
		 *
		 * @param bool $is_reader_without_password True if the reader has not set a password.
		 * @param int  $user_id                    User ID.
		 * @return bool
		 */
		return (bool) apply_filters( 'newpack_reader_activation_reader_is_without_password', \get_user_meta( $user->ID, self::WITHOUT_PASSWORD, false ), $user->ID );
	}

	/**
	 * Set custom auth cookie expiration for readers.
	 *
	 * @param int  $length   Duration of the expiration period in seconds.
	 * @param int  $user_id  User ID.
	 * @param bool $remember Whether to remember the user login. Default false.
	 *
	 * @return int Duration of the expiration period in seconds.
	 */
	public static function auth_cookie_expiration( $length, $user_id, $remember ) {
		if ( true === $remember ) {
			$user = \get_user_by( 'id', $user_id );
			if ( $user && self::is_user_reader( $user ) ) {
				$length = YEAR_IN_SECONDS;
			}
		}
		return $length;
	}

	/**
	 * Get a BEM formatted class name.
	 *
	 * @param string ...$parts The parts of the class name.
	 *
	 * @return string The BEM formatted class name.
	 */
	private static function get_element_class_name( ...$parts ) {
		if ( is_array( $parts[0] ) ) {
			$parts = $parts[0];
		}
		$parts = array_filter( $parts );
		array_unshift( $parts, 'newspack-reader' );
		return empty( $parts ) ? '' : implode( '__', $parts );
	}

	/**
	 * Setup nav menu hooks.
	 */
	public static function setup_nav_menu() {
		// The account link works with or without WooCommerce. Signed-out visitors
		// get a JS-driven auth modal trigger; for signed-in readers the URL is
		// resolved via My_Account::get_endpoint_url(), which falls back to the
		// native account page when WooCommerce is inactive.
		if ( ! self::get_setting( 'enabled_account_link' ) ) {
			return;
		}

		$locations = self::get_setting( 'account_link_menu_locations' );
		$self      = new self();

		/** Always have location enabled for account link. */
		\add_filter(
			'has_nav_menu',
			function( $has_nav_menu, $location ) use ( $locations ) {
				if ( in_array( $location, $locations, true ) ) {
					$has_nav_menu = true;
				}
				return $has_nav_menu;
			},
			10,
			2
		);

		/** Fallback location to always print nav menu args */
		\add_filter(
			'wp_nav_menu_args',
			function( $args ) use ( $self, $locations ) {
				if ( in_array( $args['theme_location'], $locations, true ) ) {
					$args['fallback_cb'] = function( $args ) use ( $self ) {
						echo $self->nav_menu_items( '', $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					};
				}
				return $args;
			}
		);

		/** Add as menu item */
		\add_filter( 'wp_nav_menu_items', [ __CLASS__, 'nav_menu_items' ], 20, 2 );

		/** Add mobile icon */
		\add_action(
			'newspack_header_after_mobile_toggle',
			function() use ( $self ) {
				?>
				<span class="<?php echo \esc_attr( self::get_element_class_name( 'account-link', 'mobile' ) ); ?>">
					<?php echo $self->get_account_link(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</span>
				<?php
			}
		);
	}

	/**
	 * Setup nav menu items for reader account access.
	 *
	 * @param string   $output The HTML for the menu items.
	 * @param stdClass $args   An object containing wp_nav_menu() arguments.
	 *
	 * @return string The HTML list content for the menu items.
	 */
	public static function nav_menu_items( $output, $args = [] ) {
		$args      = (object) $args;
		$locations = self::get_setting( 'account_link_menu_locations' );

		/** Do not alter items for authenticated non-readers */
		if ( \is_user_logged_in() && ! self::is_user_reader( \wp_get_current_user() ) && ! \is_customize_preview() ) {
			return $output;
		}

		/**
		 * Menu locations to add the account menu items to.
		 */
		if ( ! in_array( $args->theme_location, $locations, true ) ) {
			return $output;
		}

		$link = self::get_account_link();
		if ( empty( $link ) ) {
			return $output;
		}

		$item  = '<li class="menu-item">';
		$item .= $link;
		$item .= '</li>';

		if ( empty( $output ) ) {
			$menu_class = sprintf( '%s %s', $args->menu_class, self::get_element_class_name( 'account-menu' ) );
			$output     = sprintf( $args->items_wrap ?? '<ul id="%1$s" class="%2$s">%3$s</ul>', $args->menu_id, $menu_class, $item );
		} else {
			$output = $output . $item;
		}
		return $output;
	}

	/**
	 * Get account link.
	 *
	 * @return string Account link HTML or empty string.
	 */
	private static function get_account_link() {
		$account_url = My_Account::get_endpoint_url();

		/** Do not render link for authenticated readers if account page doesn't exist. */
		if ( empty( $account_url ) && \is_user_logged_in() ) {
			return '';
		}

		$class = function( ...$parts ) {
			array_unshift( $parts, 'account-link' );
			return self::get_element_class_name( $parts );
		};

		$labels = self::get_reader_activation_labels( 'account_link' );
		$label  = \is_user_logged_in() ? 'signedin' : 'signedout';
		$href   = \is_user_logged_in() ? $account_url : '#';
		if ( ! \is_user_logged_in() && Sign_In_Page::is_active() && '' !== $account_url ) {
			$href = Sign_In_Page::get_link_url();
		}

		$link  = '<a class="' . \esc_attr( $class() ) . '" data-labels="' . \esc_attr( htmlspecialchars( \wp_json_encode( $labels ), ENT_QUOTES, 'UTF-8' ) ) . '" href="' . \esc_url( $href ) . '" data-newspack-reader-account-link>';
		$link .= '<span class="' . \esc_attr( $class( 'icon' ) ) . '">';
		$link .= Newspack_UI_Icons::get_svg( 'account' );
		$link .= '</span>';
		$link .= '<span class="' . \esc_attr( $class( 'label' ) ) . '">' . \esc_html( $labels[ $label ] ) . '</span>';
		$link .= '</a>';

		/**
		 * Filters the HTML for the reader account link.
		 *
		 * @param string $link HTML for the reader account link.
		 */
		return apply_filters( 'newspack_reader_account_link', $link );
	}

	/**
	 * Render a honeypot field to guard against bot form submissions. Note that
	 * this field is named `email` to hopefully catch more bots who might be
	 * looking for such fields, where as the "real" field is named "npe".
	 *
	 * Not rendered if reCAPTCHA is enabled as it's a superior spam protection.
	 *
	 * @param string $placeholder Placeholder text to render in the field.
	 */
	public static function render_honeypot_field( $placeholder = '' ) {
		if ( Recaptcha::can_use_captcha() ) {
			return;
		}

		if ( empty( $placeholder ) ) {
			$placeholder = __( 'Enter your email address', 'newspack-plugin' );
		}
		?>
		<input class="nphp" tabindex="-1" aria-hidden="true" name="email" type="email" autocomplete="off" placeholder="<?php echo \esc_attr( $placeholder ); ?>" />
		<?php
	}

	/**
	 * Get the custom registration fields for the auth form.
	 *
	 * Site code prints them on the registration block's action. The auth form
	 * gives them a step of their own, and only when a reader can see at least one
	 * control: output with nothing to fill in, such as hidden inputs, is left out.
	 *
	 * @return array{html: string, required: string[]} Markup of the fields, empty when
	 *               there is no control to show, and the names of the required controls,
	 *               as PHP receives them.
	 */
	private static function get_auth_form_registration_fields(): array {
		ob_start();
		/** This action is documented in src/blocks/reader-registration/index.php */
		do_action( 'newspack_registration_before_form_fields', [] );
		$html = (string) ob_get_clean();

		$has_visible_control = false;
		$required            = [];
		$processor           = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			$tag  = $processor->get_tag();
			$type = $processor->get_attribute( 'type' );
			$type = is_string( $type ) ? strtolower( $type ) : 'text';
			if ( ! in_array( $tag, [ 'INPUT', 'SELECT', 'TEXTAREA' ], true ) ) {
				continue;
			}
			if ( 'INPUT' === $tag && in_array( $type, [ 'hidden', 'submit', 'button', 'reset', 'image' ], true ) ) {
				continue;
			}
			$has_visible_control = true;
			$name                = $processor->get_attribute( 'name' );
			if ( null !== $processor->get_attribute( 'required' ) && is_string( $name ) && '' !== $name ) {
				// The name PHP gives the posted value: square brackets end it, and a dot or a space becomes an underscore.
				$required[] = str_replace( [ '.', ' ' ], '_', strstr( $name, '[', true ) ?: $name ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			}
		}

		return [
			'html'     => $has_visible_control ? $html : '',
			'required' => $has_visible_control ? array_values( array_unique( $required ) ) : [],
		];
	}

	/**
	 * Renders reader authentication form.
	 *
	 * @param boolean $in_modal Whether the form is rendiner in a modal; defaults to true.
	 *
	 * @return bool Whether the form has a registration step for custom fields.
	 */
	public static function render_auth_form( $in_modal = true ): bool {
		if ( ! self::should_render_auth_modal() ) {
			return false;
		}

		$referer           = \wp_parse_url( \wp_get_referer() );
		$labels            = self::get_reader_activation_labels( 'signin' );
		$sign_in_return_url = My_Account_Sign_In_Redirect::get_sign_in_return_url();
		if ( '' !== $sign_in_return_url ) {
			$auth_callback_url = $sign_in_return_url;
		} elseif ( \is_front_page() && ! My_Account::is_account_page() ) {
			$auth_callback_url = '#';
		} else {
			// If there is a redirect parameter, use it as the auth callback URL.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$auth_callback_url = isset( $_GET['redirect'] ) ? \esc_url_raw( \wp_unslash( $_GET['redirect'] ) ) : '#';
		}
		// Up to here the callback can only come from the `redirect` parameter, which a password reset has to hold on to.
		$lost_password_url = '#' === $auth_callback_url ? \wp_lostpassword_url() : Password_Reset_Redirect::get_lost_password_url( $auth_callback_url );
		if ( '#' === $auth_callback_url ) {
			if ( Renewal::is_subscriptions_page() ) {
				// If we are on the subscriptions page, set the auth callback URL to the subscriptions page.
				$auth_callback_url = Renewal::get_subscriptions_url();
			} elseif ( WooCommerce_My_Account::is_myaccount_url() ) {
				$params = [];
				// If we are using one of our my account params, reattach the param to the my account URL.
				foreach ( WooCommerce_My_Account::ALLOWED_PARAMS as $param ) {
					$value = $_GET[ $param ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended
					if ( $value ) {
						$params[ $param ] = $value;
					}
				}
				$auth_callback_url = add_query_arg( $params, \wc_get_page_permalink( 'myaccount' ) );
			} elseif ( function_exists( 'wc_get_page_permalink' ) && function_exists( 'is_account_page' ) && \is_account_page() ) {
				// The signed-out My Account page renders this form in place of the
				// requested endpoint (a group, a subscription), so return the reader
				// there. The lost-password form is no use to a signed-in reader.
				$auth_callback_url = \wc_get_page_permalink( 'myaccount' );
				$endpoint          = \WC()->query->get_current_endpoint();
				if ( $endpoint && 'lost-password' !== $endpoint ) {
					$auth_callback_url = \wc_get_endpoint_url( $endpoint, \get_query_var( $endpoint ), $auth_callback_url );
				}
			} elseif ( class_exists( 'Newspack\My_Account' ) && My_Account::is_account_page() ) {
				// Native (WooCommerce-less) account page: likewise return the
				// signed-in reader to the endpoint they asked for.
				$endpoint          = My_Account::get_current_endpoint();
				$auth_callback_url = My_Account::get_endpoint_url( $endpoint, (string) \get_query_var( $endpoint ) );
			}
		}
		$id_prefix   = \wp_unique_id( 'newspack-reader-auth-' );
		$email_id    = $id_prefix . '-email-input';
		$password_id = $id_prefix . '-password-input';
		$otp_lead_id = $id_prefix . '-otp-lead';
		$pwd_echo_id = $id_prefix . '-pwd-echo';
		$otp_id      = $id_prefix . '-otp-input';
		$success_id  = $id_prefix . '-success-title';
		$register_lead_id      = $id_prefix . '-register-lead';
		$registration_fields   = self::get_auth_form_registration_fields()['html'];
		$has_registration_step = '' !== $registration_fields;
		$submit_button_steps   = $has_registration_step ? 'signin pwd otp register' : 'signin pwd otp';
		$no_js       = ! $in_modal && ! \is_user_logged_in() && Sign_In_Page::is_page_request();
		$notice      = $no_js ? Sign_In_Page::get_notice() : '';
		?>
		<div class="newspack-ui newspack-reader-auth<?php echo $no_js ? ' newspack-reader-auth--no-js' : ''; ?>">
			<?php if ( ! $in_modal ) { ?>
				<h2 data-action="signin"><?php echo wp_kses_post( self::get_reader_activation_labels( 'title' ) ); ?></h2>
			<?php } ?>
			<div class="newspack-ui__auth-success newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__spacing-bottom--5" data-action="success">
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
					<h2 id="<?php echo \esc_attr( $success_id ); ?>" class="success-title newspack-ui__font--m"></h2>
					<p class="success-description newspack-ui__color-text-gray" hidden></p>
				</div>
			</div>
			<form method="post" target="_top" data-newspack-recaptcha="newspack_register">
				<input type="hidden" name="<?php echo \esc_attr( self::AUTH_FORM_ACTION ); ?>" value="1" />
				<?php if ( ! empty( $referer['path'] ) ) : ?>
					<input type="hidden" name="referer" value="<?php echo \esc_url( $referer['path'] ); ?>" />
				<?php endif; ?>
				<?php if ( $no_js ) : ?>
					<input type="hidden" name="action" value="signin" />
					<input type="hidden" name="<?php echo \esc_attr( Sign_In_Page::NO_JS_FIELD ); ?>" value="1" />
				<?php else : ?>
					<input type="hidden" name="action" />
				<?php endif; ?>
				<p id="<?php echo \esc_attr( $otp_lead_id ); ?>" class="newspack-ui__auth-lead newspack-ui__color-text-gray newspack-ui__spacing-bottom--4" data-action="otp">
					<?php
					echo wp_kses_post(
						sprintf(
							// Translators: %s is the email address.
							__( 'Enter the code we sent to %s, or tap the link in the email to sign in on any device.', 'newspack-plugin' ),
							'<strong class="email-address"></strong>'
						)
					);
					?>
				</p>
				<p id="<?php echo \esc_attr( $pwd_echo_id ); ?>" class="newspack-ui__auth-lead newspack-ui__color-text-gray newspack-ui__spacing-bottom--5" data-action="pwd">
					<?php
					echo wp_kses_post(
						sprintf(
							// Translators: %s is the email address.
							__( 'Signing in as %s', 'newspack-plugin' ),
							'<strong class="email-address"></strong>'
						)
					);
					?>
				</p>
				<div data-action="signin">
					<p class="newspack-ui__spacing-bottom--0">
						<label for="<?php echo \esc_attr( $email_id ); ?>"><?php esc_html_e( 'Email address', 'newspack-plugin' ); ?></label>
						<input id="<?php echo \esc_attr( $email_id ); ?>" name="npe" type="email" autocomplete="username" placeholder="<?php \esc_attr_e( 'Your email address', 'newspack-plugin' ); ?>" />
					</p>
					<?php self::render_honeypot_field(); ?>
				</div>
				<p class="newspack-ui__code-input" data-action="otp">
					<label for="<?php echo \esc_attr( $otp_id ); ?>"><?php echo \esc_html_x( 'Code', 'one-time sign-in code field label', 'newspack-plugin' ); ?></label>
					<input id="<?php echo \esc_attr( $otp_id ); ?>" name="otp_code" type="text" inputmode="numeric" autocomplete="one-time-code" aria-describedby="<?php echo \esc_attr( $otp_lead_id ); ?>" data-otp-length="<?php echo \esc_attr( Magic_Link::OTP_LENGTH ); ?>" />
				</p>
				<div data-action="pwd">
					<label for="<?php echo \esc_attr( $password_id ); ?>"><?php esc_html_e( 'Enter your password', 'newspack-plugin' ); ?></label>
					<div class="newspack-ui__password-field">
						<input id="<?php echo \esc_attr( $password_id ); ?>" name="password" type="password" autocomplete="current-password" aria-describedby="<?php echo \esc_attr( $pwd_echo_id ); ?>" />
						<?php Newspack_UI::print_password_toggle(); ?>
					</div>
				</div>
				<?php if ( $has_registration_step ) : ?>
					<?php // Tells the server that this form can show the step. A page served from a cache may not have it. ?>
					<input type="hidden" name="<?php echo \esc_attr( self::AUTH_FORM_REGISTRATION_STEP ); ?>" value="1" />
					<p id="<?php echo \esc_attr( $register_lead_id ); ?>" class="newspack-ui__auth-lead newspack-ui__color-text-gray newspack-ui__spacing-bottom--4" data-action="register">
						<?php
						echo wp_kses_post(
							sprintf(
								// Translators: %s is the email address.
								__( "We'll create a new account for %s.", 'newspack-plugin' ),
								'<strong class="email-address"></strong>'
							)
						);
						?>
					</p>
					<?php // Disabled outside the step: a disabled fieldset is left out of validation and of the request, so the fields cannot block the sign-in steps. ?>
					<fieldset class="newspack-ui__auth-registration-fields" data-action="register" aria-labelledby="<?php echo \esc_attr( $register_lead_id ); ?>" disabled>
						<?php echo $registration_fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Printed by site code, as in the registration block. ?>
					</fieldset>
				<?php endif; ?>
				<div class="response-container">
					<?php if ( '' !== $notice ) : ?>
						<?php $notice_is_error = Sign_In_Page::NOTICES[ $notice ]; ?>
						<div class="response <?php echo $notice_is_error ? 'newspack-ui__inline-error' : 'newspack-ui__helper-text newspack-ui__helper-text--success'; ?>" role="<?php echo $notice_is_error ? 'alert' : 'status'; ?>" style="display: block;">
							<?php Newspack_UI_Icons::print_svg( Newspack_UI::get_notice_icons()[ $notice_is_error ? 'error' : 'check' ] ); ?>
							<?php echo \esc_html( self::get_no_js_notice_message( $notice ) ); ?>
						</div>
					<?php else : ?>
						<div class="response">
						</div>
					<?php endif; ?>
				</div>
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-ui__spacing-top--5" data-action="<?php echo \esc_attr( $submit_button_steps ); ?>">
					<button type="submit" class="newspack-ui__button newspack-ui__button--wide newspack-ui__button--primary" data-action="<?php echo \esc_attr( $submit_button_steps ); ?>"><?php echo \esc_html( $labels['continue'] ); ?></button>
					<button type="button" class="newspack-ui__button newspack-ui__button--wide newspack-ui__button--outline" data-action="pwd" data-send-code><?php echo \esc_html( $labels['otp'] ); ?></button>
				</div>
				<div class="newspack-ui__auth-links newspack-ui__spacing-top--3" data-action="pwd">
					<a class="newspack-ui__link" href="<?php echo \esc_url( $lost_password_url ); ?>"><?php echo \esc_html( $labels['forgot_password'] ); ?></a>
					<button type="button" class="newspack-ui__link" data-back data-back-target="signin"><?php esc_html_e( 'Use a different email', 'newspack-plugin' ); ?></button>
				</div>
				<?php if ( $has_registration_step ) : ?>
					<div class="newspack-ui__auth-links newspack-ui__spacing-top--3" data-action="register">
						<button type="button" class="newspack-ui__link" data-back data-back-target="signin"><?php esc_html_e( 'Use a different email', 'newspack-plugin' ); ?></button>
					</div>
				<?php endif; ?>
				<div data-action="signin">
					<?php self::render_third_party_auth( true ); ?>
				</div>
				<div class="newspack-ui__auth-links newspack-ui__spacing-top--3" data-action="otp">
					<button type="button" class="newspack-ui__link" data-resend-code><?php echo \esc_html( $labels['resend_code'] ); ?></button>
					<button type="button" class="newspack-ui__link" data-back data-back-target="signin"><?php esc_html_e( 'Use a different email', 'newspack-plugin' ); ?></button>
				</div>
			</form>
			<a href="<?php echo \esc_url( $auth_callback_url ); ?>" class="auth-callback newspack-ui__button newspack-ui__button--wide newspack-ui__button--primary" data-action="success"><?php echo \esc_html( $labels['continue'] ); ?></a>
			<a href="#" class="set-password newspack-ui__button newspack-ui__button--wide newspack-ui__button--secondary" data-action="success"><?php echo \esc_html( $labels['set_password'] ); ?></a>
		</div>
		<?php
		return $has_registration_step;
	}

	/**
	 * Whether the reader authentication modal should be rendered.
	 *
	 * @return bool
	 */
	public static function should_render_auth_modal() {
		/**
		 * Filters whether to render reader auth form.
		 *
		 * @param bool $should_render Whether to render reader auth form.
		 */
		$should_render = apply_filters( 'newspack_reader_activation_should_render_auth', true );

		// No need to render if RAS is disabled and not a preview request.
		if ( ! self::allow_reg_block_render() ) {
			$should_render = false;
		}
		return $should_render;
	}

	/**
	 * Renders reader authentication modal.
	 */
	public static function render_auth_modal() {
		// The page's own form verifies the reader; the modal's form would end the flow for a signed-in reader.
		if ( ! self::should_render_auth_modal() || Sign_In_Page::is_verify_request() ) {
			return;
		}

		$terms = self::get_auth_footer();
		$label = self::get_reader_activation_labels( 'title' );
		?>
		<dialog class="newspack-ui newspack-ui__modal-container newspack-reader-auth-modal" aria-labelledby="newspack-reader-auth-modal-label">
			<div class="newspack-ui__modal-container__overlay"></div>
			<div class="newspack-ui__modal newspack-ui__modal--small">
				<div class="newspack-ui__modal__header">
					<h2 id="newspack-reader-auth-modal-label"><?php echo \esc_html( $label ); ?></h2>
					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</div>
				<div class="newspack-ui__modal__content">
					<?php $has_registration_step = self::render_auth_form(); ?>
				</div>
				<?php if ( ! empty( $terms ) ) : ?>
					<footer class="newspack-ui__modal__footer" data-action="<?php echo $has_registration_step ? 'signin register' : 'signin'; ?>">
						<p>
							<?php echo wp_kses_post( trim( $terms ) ); ?>
						</p>
					</footer>
				<?php endif; ?>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Render the post-registration verification modal.
	 *
	 * @return void
	 */
	public static function render_verification_modal() {
		if ( ! self::should_render_auth_modal() || ! self::show_post_registration_verification() ) {
			return;
		}

		$email = '%EMAIL%';
		if ( \is_user_logged_in() ) {
			$current_user = \wp_get_current_user();
			$email = $current_user->user_email;
		}
		ob_start();
		?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-ui__spacing-bottom--4">
			<p id="newspack-reader-verification-lead" class="newspack-ui__auth-lead newspack-ui__color-text-gray" data-verification-lead>
				<?php
				printf(
					// translators: %s is the user's email address.
					esc_html__( 'We\'ll send a verification code to %s.', 'newspack-plugin' ),
					'<strong class="email-address">' . esc_html( $email ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				);
				?>
			</p>
			<?php // Shown by the email-first sign-in form when the email it was given has just become a new account. ?>
			<p id="newspack-reader-verification-new-account-note" class="newspack-ui__font--xs newspack-ui__color-text-gray" data-new-account-note hidden>
				<?php
				echo wp_kses(
					sprintf(
						// translators: %s is "This is a new account.", in bold.
						__( '%s If you already subscribe with a different email, check your inbox for our emails and sign in with that address instead.', 'newspack-plugin' ),
						'<strong>' . esc_html__( 'This is a new account.', 'newspack-plugin' ) . '</strong>'
					),
					[ 'strong' => [] ]
				);
				?>
			</p>
			<?php // Errors land in their own paragraph, so the line naming the reader's address survives a failed send and still orients them on the retry. ?>
			<p data-error-target role="status" hidden></p>
		</div>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3">
			<button type="button" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" data-send-otp>
				<?php esc_html_e( 'Send code', 'newspack-plugin' ); ?>
			</button>
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--justify-center">
				<button type="button" class="newspack-ui__link newspack-ui__modal__close">
					<?php esc_html_e( 'Skip for now', 'newspack-plugin' ); ?>
				</button>
			</div>
		</div>
		<?php
		$content = ob_get_clean();
		?>
		<div class="newspack-ui newspack__reader-verification">
			<?php
			\Newspack\Newspack_UI::generate_modal(
				[
					'id'      => 'newspack-reader-verification',
					'title'   => __( 'Verify your email', 'newspack-plugin' ),
					'content' => $content,
				]
			);
			?>
		</div>
		<?php
	}

	/**
	 * Render the pre-registration confirmation modal.
	 *
	 * Used when post-registration verification is disabled — the reader sees this
	 * modal *before* an account is created, so a typo doesn't silently provision
	 * an unwanted account. Mirrors render_verification_modal()'s structure: global
	 * markup in wp_footer, with the email <strong> rendered empty and filled by
	 * the confirmation-modal JS helper via textContent so no untrusted string
	 * is ever interpolated server-side.
	 *
	 * @return void
	 */
	public static function render_confirmation_modal() {
		if ( ! self::should_render_auth_modal() || self::show_post_registration_verification() ) {
			return;
		}

		ob_start();
		?>
		<p class="newspack-ui__auth-lead newspack-ui__color-text-gray newspack-ui__spacing-bottom--4">
			<?php
			// The <strong> is rendered empty here; confirmation-modal.js fills it
			// via textContent right before the modal opens (no untrusted email is
			// ever interpolated server-side). wp_kses_post allows the <strong class>
			// fragment and satisfies the escaping requirement without a suppression.
			echo wp_kses_post(
				sprintf(
					// translators: %s is a placeholder that the JS helper replaces with the email the reader is about to register.
					__( "We'll create a new account for %s.", 'newspack-plugin' ),
					'<strong class="email-address"></strong>'
				)
			);
			?>
		</p>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
			<button type="button" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" data-confirm-register>
				<?php esc_html_e( 'Continue', 'newspack-plugin' ); ?>
			</button>
			<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide newspack-ui__modal__close" data-cancel-register>
				<?php esc_html_e( 'Cancel', 'newspack-plugin' ); ?>
			</button>
		</div>
		<?php
		$content = ob_get_clean();
		?>
		<div class="newspack-ui newspack__reader-registration-confirmation">
			<?php
			\Newspack\Newspack_UI::generate_modal(
				[
					'id'      => 'newspack-reader-registration-confirmation',
					'title'   => __( 'Register', 'newspack-plugin' ),
					'content' => $content,
				]
			);
			?>
		</div>
		<?php
	}

	/**
	 * Fetch HTML for the post-checkout newsletter signup modal.
	 *
	 * @param WP_REST_Request $request The REST request.
	 *
	 * @return WP_REST_Response
	 */
	public static function api_render_newsletters_signup_form( $request ) {
		$email = \is_user_logged_in() ? \wp_get_current_user()->user_email : '';
		ob_start();
		self::render_newsletters_signup_modal( $email );
		$html = trim( ob_get_clean() );
		return new \WP_REST_Response( [ 'html' => $html ] );
	}

	/**
	 * Renders newsletters signup form.
	 *
	 * @param string $email_address     Email address.
	 * @param array  $newsletters_lists Array of newsletters lists.
	 * @param int    $default_list_size Default number of lists to show.
	 *
	 * @return void
	 */
	private static function render_newsletters_signup_form( $email_address, $newsletters_lists, $default_list_size = 2 ) {
		$loop_index  = 0;
		$preselected = array_filter(
			$newsletters_lists,
			function ( $list ) {
				return ! empty( $list['preselected'] ) && ! empty( $list['checked'] );
			}
		);
		// "See all" must not hide a ticked premium list, nor a list the configured size would
		// show without the pre-selected ones in front of it.
		$default_list_size = (int) $default_list_size + count( array_filter( array_column( $newsletters_lists, 'preselected' ) ) );
		foreach ( array_values( $newsletters_lists ) as $index => $list ) {
			if ( ! empty( $list['premium'] ) && ! empty( $list['checked'] ) ) {
				$default_list_size = max( $default_list_size, $index + 1 );
			}
		}
		?>
			<div class="newspack-ui newspack-newsletters-signup">
				<div class="newspack-ui__spinner" role="status">
					<span></span>
					<p class="screen-reader-text"><?php \esc_html_e( 'Loading newsletters…', 'newspack-plugin' ); ?></p>
				</div>
				<form method="post" target="_top">
					<input type="hidden" name="<?php echo \esc_attr( self::NEWSLETTERS_SIGNUP_FORM_ACTION ); ?>" value="1" />
					<input type="hidden" name="email_address" value="<?php echo esc_attr( $email_address ); ?>" />
					<?php
					if ( $preselected ) {
						\wp_nonce_field( self::NEWSLETTERS_SIGNUP_FORM_ACTION, 'preselected_nonce', false );
					}
					?>
					<?php foreach ( $preselected as $list ) : ?>
						<input type="hidden" name="preselected_lists[]" value="<?php echo \esc_attr( $list['id'] ); ?>" />
					<?php endforeach; ?>

					<?php $has_overflow = count( $newsletters_lists ) > (int) $default_list_size; ?>
					<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2 overflow-hidden position-relative newsletter-list-container">
					<?php
					foreach ( $newsletters_lists as $list ) {
						$checkbox_id   = sprintf( 'newspack-plugin-list-%s', $list['id'] );
						$is_peek       = $loop_index === (int) $default_list_size;
						$is_hidden     = $loop_index > (int) $default_list_size;
						$label_classes = 'newspack-ui__input-card' . ( $is_hidden ? ' hidden' : '' );
						$label_inert   = ( $is_peek || $is_hidden ) ? ' inert' : '';
						$loop_index++;
						?>
						<label class="<?php echo esc_attr( $label_classes ); ?>" for="<?php echo \esc_attr( $checkbox_id ); ?>"<?php echo esc_attr( $label_inert ); ?>>
							<input
								type="checkbox"
								name="lists[]"
								value="<?php echo \esc_attr( $list['id'] ); ?>"
								id="<?php echo \esc_attr( $checkbox_id ); ?>"
								<?php
								if ( isset( $list['checked'] ) && $list['checked'] ) {
									echo 'checked';
								}
								?>
							>
							<strong><?php echo \esc_html( $list['title'] ); ?></strong>
							<?php if ( ! empty( $list['premium'] ) ) : ?>
								<span class="newspack-ui__badge newspack-ui__badge--secondary"><?php \esc_html_e( 'Subscriber-only', 'newspack-plugin' ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $list['description'] ) ) : ?>
								<span class="newspack-ui__helper-text"><?php echo \esc_html( $list['description'] ); ?></span>
							<?php endif; ?>
						</label>
						<?php
					}
					?>
					<?php if ( $has_overflow ) : ?>
						<div class="newspack-ui__gradient-divider"></div>
					<?php endif; ?>
					</div>

					<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2 newspack-ui__spacing-top--5">
						<?php if ( $has_overflow ) : ?>
							<button type="button" class="newspack-ui__button newspack-ui__button--wide newspack-ui__button--secondary see-all-button" aria-label="<?php esc_attr_e( 'See all newsletters', 'newspack-plugin' ); ?>">
								<span aria-hidden="true"><?php esc_html_e( 'See all', 'newspack-plugin' ); ?></span>
								<?php Newspack_UI_Icons::print_svg( 'chevronDownSmall' ); ?>
							</button>
						<?php endif; ?>
						<button type="submit" class="newspack-ui__button newspack-ui__button--wide newspack-ui__button--primary"><?php echo \esc_html( self::get_reader_activation_labels( 'newsletters_continue' ) ); ?></button>
					</div>
				</form>
			</div>
		<?php
	}

	/**
	 * Renders the newsletter signup modal.
	 *
	 * @param string $email_address Email address. Optional, defaults to the logged-in reader's email address.
	 */
	public static function render_newsletters_signup_modal( $email_address = '' ) {
		if ( ! self::is_newsletters_signup_available() ) {
			return;
		}
		if ( ! is_email( $email_address ) && \is_user_logged_in() && self::is_user_reader( \wp_get_current_user() ) ) {
			$email_address = \wp_get_current_user()->user_email;
		}
		$newsletters_lists = self::get_post_checkout_newsletter_lists( $email_address );
		if ( empty( $newsletters_lists ) ) {
			return;
		}
		$newsletter_list_initial_size = self::get_newsletters_list_initial_size();
		?>
		<dialog class="newspack-ui newspack-ui__modal-container newspack-newsletters-signup-modal">
			<div class="newspack-ui__modal-container__overlay"></div>
			<div class="newspack-ui__modal newspack-ui__modal--small">
				<div class="newspack-ui__modal__header">
					<h2><?php echo \esc_html( self::get_reader_activation_labels( 'newsletters_title' ) ); ?></h2>
					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</div>
				<div class="newspack-ui__modal__content">
					<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-0">
						<p>
							<?php echo \esc_html( self::get_reader_activation_labels( 'newsletters_details' ) ); ?>
						</p>
						<p class="newspack-ui__color-text-gray">
							<?php echo esc_html( __( 'Sending to: ', 'newspack-plugin' ) ); ?>
							<strong class="email">
								<?php echo esc_html( $email_address ); ?>
							</strong>
						</p>
					</div>
					<?php self::render_newsletters_signup_form( $email_address, $newsletters_lists, $newsletter_list_initial_size ); ?>
				</div>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Handle newsletters signup submission.
	 *
	 * @return void|WP_Error
	 */
	public static function newsletters_signup() {
		if ( ! self::is_newsletters_signup_available() ) {
			wp_die();
		}

		$action = filter_input( INPUT_POST, self::NEWSLETTERS_SIGNUP_FORM_ACTION, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! $action ) {
			wp_die();
		}

		$email_address = filter_input( INPUT_POST, 'email_address', FILTER_SANITIZE_EMAIL );
		if ( empty( $email_address ) ) {
			return new \WP_Error( 'invalid_email_address', __( 'Invalid email address.', 'newspack-plugin' ) );
		}

		$lists       = filter_input( INPUT_POST, 'lists', FILTER_SANITIZE_FULL_SPECIAL_CHARS, FILTER_REQUIRE_ARRAY );
		$preselected = filter_input( INPUT_POST, 'preselected_lists', FILTER_SANITIZE_FULL_SPECIAL_CHARS, FILTER_REQUIRE_ARRAY );
		$nonce       = filter_input( INPUT_POST, 'preselected_nonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! empty( $preselected ) ) {
			if ( \wp_verify_nonce( $nonce, self::NEWSLETTERS_SIGNUP_FORM_ACTION ) ) {
				$ticked = array_filter( (array) $lists, 'is_string' );
				Premium_Newsletters::record_declined_lists( array_diff( array_filter( $preselected, 'is_string' ), $ticked ), $email_address );
			} else {
				Logger::log( 'Newsletters left unticked in the sign-up modal were not recorded as declined: invalid nonce.' );
			}
		}
		if ( empty( $lists ) ) {
			return new \WP_Error( 'no_lists_selected', __( 'No lists selected.', 'newspack-plugin' ) );
		}

		$result = \Newspack_Newsletters_Contacts::subscribe(
			[
				'email'    => $email_address,
				'metadata' => [
					'current_page_url'                => home_url( add_query_arg( array(), \wp_get_referer() ) ),
					// Right now the newsletters signup modal flow only applies to post checkout.
					'newsletters_subscription_method' => 'post-checkout',
				],
			],
			$lists,
			true // Async.
		);

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		wp_die();
	}

	/**
	 * Should post-checkout newsletter signup be available?
	 */
	private static function is_newsletters_signup_available() {
		return (bool) self::get_setting( 'use_custom_lists' );
	}

	/**
	 * Get the authentication form footer text.
	 *
	 * @return string The authentication form footer text.
	 */
	public static function get_auth_footer() {
		$terms_text = self::get_setting( 'terms_text' );
		$terms_url  = self::get_setting( 'terms_url' );
		$terms      = trim( $terms_text ? $terms_text : '' );
		if ( ! empty( $terms ) ) {
			if ( $terms_url ) {
				$terms = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', $terms_url, $terms_text );
			}
			if ( substr( trim( $terms_text ), -1 ) !== '.' ) {
				$terms .= '.';
			}
		}
		if ( Recaptcha::can_use_captcha() ) {
			$terms .= ' ' . Recaptcha::get_terms_text();
		}
		return $terms;
	}

	/**
	 * Get the message for a notice the sign-in page shows after a submit without JavaScript.
	 *
	 * @param string $notice Notice code, one of Sign_In_Page::NOTICES.
	 *
	 * @return string
	 */
	private static function get_no_js_notice_message( string $notice ): string {
		if ( 'captcha' === $notice ) {
			return Recaptcha::get_missing_token_message();
		}
		$labels = [
			'sent'          => 'magic_link',
			'invalid_email' => 'invalid_email',
			'error'         => 'verification_error',
		];
		return (string) self::get_reader_activation_labels( $labels[ $notice ] ?? 'verification_error' );
	}

	/**
	 * Send the auth form response to the client, or return a reader who
	 * submitted the sign-in page without JavaScript to a page.
	 *
	 * @param array|WP_Error $data         The response to send to the client.
	 * @param string         $message      Optional custom message.
	 */
	private static function send_auth_form_response( $data = [], $message = false ) {
		if ( Sign_In_Page::is_no_js_submit() ) {
			\wp_safe_redirect( Sign_In_Page::get_no_js_redirect_url( $data ) );
			exit;
		}
		$is_error = \is_wp_error( $data );
		if ( empty( $message ) ) {
			$labels  = self::get_reader_activation_labels( 'signin' );
			$message = $is_error ? $data->get_error_message() : $labels['success_message'];
		}

		\wp_send_json( compact( 'message', 'data' ), \is_wp_error( $data ) ? 400 : 200 );
	}

	/**
	 * Render newsletter subscription lists' form input.
	 *
	 * @param array[] $lists   {
	 *   List config keyed by their ID.
	 *
	 *   @type string $title       List title.
	 *   @type string $description List description.
	 * }
	 * @param array   $checked List IDs to pre-select.
	 * @param array   $config  {
	 *   Configuration options.
	 *
	 *   @type string  $title            Optional title to display above the list.
	 *   @type string  $name             Name of the input. Default is lists.
	 *   @type string  $single_label     Label for the input when only one list is present. Default is "Subscribe to our newsletter".
	 *   @type boolean $show_description Whether to display the list description. Default is true.
	 * }
	 */
	public static function render_subscription_lists_inputs( $lists = [], $checked = [], $config = [] ) {
		$label = self::get_reader_activation_labels( 'newsletters_cta' );
		$config = \wp_parse_args(
			$config,
			[
				'title'            => '',
				'name'             => 'lists',
				'single_label'     => $label,
				'show_description' => true,
			]
		);

		if ( empty( $lists ) ) {
			$lists = self::get_registration_newsletter_lists();
		}

		/**
		 * Filter the available newsletter subscription lists in the Registration form.
		 *
		 * @param array[] $lists List config keyed by their ID.
		 */
		$lists = apply_filters( 'newspack_auth_form_newsletters_lists', $lists );

		if ( empty( $lists ) || is_wp_error( $lists ) ) {
			return;
		}

		$id = \wp_rand( 0, 99999 );

		$class = function( ...$parts ) {
			array_unshift( $parts, 'lists' );
			return self::get_element_class_name( $parts );
		};

		$checked_map = array_flip( $checked );
		?>
			<?php if ( 1 < count( $lists ) && ! empty( $config['title'] ) ) : ?>
				<h3 class="screen-reader-text"><?php echo \esc_html( $config['title'] ); ?></h3>
			<?php endif; ?>
			<?php if ( ! $config['show_description'] ) : ?>
				<div class="newspack-ui__box newspack-ui__box--border">
			<?php endif; ?>
				<?php
				foreach ( $lists as $list_id => $list ) :
					$checkbox_id = sprintf( 'newspack-%s-list-checkbox-%s', $id, $list_id );
					?>
					<label class="newspack-ui__input-card" for="<?php echo \esc_attr( $checkbox_id ); ?>">
						<input
							type="checkbox"
							name="<?php echo \esc_attr( $config['name'] ); ?>[]"
							value="<?php echo \esc_attr( $list_id ); ?>"
							id="<?php echo \esc_attr( $checkbox_id ); ?>"
							<?php if ( isset( $checked_map[ $list_id ] ) ) : ?>
								checked
							<?php endif; ?>
						/>
						<strong>
							<?php
							if ( 1 === count( $lists ) ) {
								echo \wp_kses_post( $config['single_label'] );
							} else {
								echo \esc_html( $list['title'] );
							}
							?>
						</strong>
						<?php if ( $config['show_description'] ) : ?>
							<span class="newspack-ui__helper-text"><?php echo \esc_html( $list['description'] ); ?></span>
						<?php endif; ?>
					</label>
				<?php endforeach; ?>
			<?php if ( ! $config['show_description'] ) : ?>
				</div>
			<?php endif; ?>
		<?php
	}

	/**
	 * Render third party auth buttons for an authentication form.
	 *
	 * If Google is connected to the site, this can be overridden by setting the `NEWSPACK_DISABLE_GOOGLE_OAUTH` environment constant.
	 *
	 * @param bool $divider_first Whether the "Or" divider comes before the buttons, for forms that offer them after their own submit button.
	 */
	public static function render_third_party_auth( bool $divider_first = false ): void {
		if ( ! Google_OAuth::is_oauth_configured() ) {
			return;
		}
		?>
		<div class="newspack-ui newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3">
			<?php
			if ( $divider_first ) {
				self::render_word_divider( 'newspack-ui__spacing-top--3 newspack-ui__spacing-bottom--0' );
			}
			?>
			<button type="button" class="newspack-ui__button newspack-ui__button--wide newspack-ui__button--outline newspack-ui__button--google-oauth">
				<?php Newspack_UI_Icons::print_svg( 'google' ); ?>
				<?php echo \esc_html__( 'Continue with Google', 'newspack-plugin' ); ?>
			</button>
			<?php
			if ( ! $divider_first ) {
				self::render_word_divider( 'newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--3' );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render the "Or" divider between alternative ways to sign in.
	 *
	 * @param string $spacing_classes Spacing utility classes for the divider's outer margin.
	 */
	private static function render_word_divider( string $spacing_classes ): void {
		?>
		<div class="newspack-ui__word-divider <?php echo \esc_attr( $spacing_classes ); ?>">
			<?php echo \esc_html__( 'Or', 'newspack-plugin' ); ?>
		</div>
		<?php
	}

	/**
	 * If rendering the WooCommerce login form template, trick it into rendering nothing
	 * and replace it with our own login form.
	 *
	 * @param string $template Full template path.
	 * @param string $template_name Template name.
	 *
	 * @return string Filtered template path.
	 */
	public static function replace_woocommerce_auth_form( $template, $template_name ) {
		// Allow template rewriting for `woocommerce-memberships-for-teams` plugin. This includes
		// a link to join a team.
		if ( is_int( stripos( $template, 'woocommerce-memberships-for-teams' ) ) ) {
			return $template;
		}
		if ( 'myaccount/form-login.php' === $template_name ) {
			$template = dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-activation/login-form.php';
		}

		return $template;
	}

	/**
	 * Process reader authentication form.
	 */
	public static function process_auth_form() {
		if ( \is_user_logged_in() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		// Nonce not required for an authentication attempt.
		if ( ! isset( $_POST[ self::AUTH_FORM_ACTION ] ) ) {
			return;
		}

		$action           = isset( $_POST['action'] ) ? \sanitize_text_field( $_POST['action'] ) : '';
		$referer          = isset( $_POST['referer'] ) ? \sanitize_text_field( $_POST['referer'] ) : '';
		$current_page_url = \wp_parse_url( \wp_get_raw_referer() ); // Referer is the current page URL because the form is submitted via AJAX.
		$email            = isset( $_POST['npe'] ) ? \sanitize_email( $_POST['npe'] ) : '';
		$password         = isset( $_POST['password'] ) ? \sanitize_text_field( $_POST['password'] ) : '';
		$lists            = isset( $_POST['lists'] ) ? array_map( 'sanitize_text_field', $_POST['lists'] ) : [];
		$honeypot         = isset( $_POST['email'] ) ? \sanitize_text_field( $_POST['email'] ) : '';
		$redirect_url     = isset( $_POST['redirect_url'] ) ? \esc_url_raw( $_POST['redirect_url'] ) : '';
		// phpcs:enable
		$is_no_js_submit = Sign_In_Page::is_no_js_submit();
		if ( $is_no_js_submit && '' === $redirect_url ) {
			$redirect_url = Sign_In_Page::get_current_page_url();
		}

		// Capture UTM params before reconstructing the URL (which drops query params).
		$registration_utm = [];
		$query_params     = [];
		if ( ! empty( $current_page_url['query'] ) ) {
			\wp_parse_str( $current_page_url['query'], $query_params );
			foreach ( [ 'utm_source', 'utm_medium', 'utm_campaign' ] as $utm_param ) {
				if ( ! empty( $query_params[ $utm_param ] ) ) {
					$registration_utm[ $utm_param ] = \sanitize_text_field( $query_params[ $utm_param ] );
				}
			}
		}

		if ( ! empty( $current_page_url['path'] ) ) {
			$current_page_url = \esc_url( \home_url( $current_page_url['path'] ) );
		}
		$sign_in_return_url = My_Account_Sign_In_Redirect::get_return_url_from_query( $query_params );
		$page_return_url    = Sign_In_Page::get_return_url_from_page_url( (string) \wp_get_raw_referer() );
		if ( '' === $page_return_url ) {
			$page_return_url = Sign_In_Page::get_return_url_from_page_url( $redirect_url );
		}
		if ( '' === $page_return_url ) {
			$page_return_url = Sign_In_Page::get_endpoint_return_url();
		}
		if ( '' === $sign_in_return_url ) {
			$sign_in_return_url = $page_return_url;
		}
		if ( '' !== $sign_in_return_url ) {
			$current_page_url = \esc_url( $sign_in_return_url );
		}

		$redirect = ! empty( $redirect_url ) ? $redirect_url : $current_page_url;
		if ( empty( $redirect_url ) && \is_string( $current_page_url ) ) {
			$redirect = \add_query_arg( Renewal_Payment_Link::get_link_args( $query_params ), $current_page_url );
		}
		if ( ! empty( $redirect_url ) ) {
			$redirect_url_query = [];
			\wp_parse_str( (string) \wp_parse_url( $redirect_url, PHP_URL_QUERY ), $redirect_url_query );
			$redirect_return_url = My_Account_Sign_In_Redirect::get_return_url_from_query( $redirect_url_query );
			if ( '' === $redirect_return_url ) {
				$redirect_return_url = Sign_In_Page::get_return_url_from_page_url( $redirect_url );
			}
			if ( '' !== $redirect_return_url && ! isset( $redirect_url_query['checkout'] ) ) {
				$redirect = $redirect_return_url;
			}
		}

		// Honeypot trap.
		if ( ! empty( $honeypot ) ) {
			return self::send_auth_form_response(
				[
					'email'         => $honeypot,
					'authenticated' => 1,
				]
			);
		}

		if ( ! in_array( $action, self::AUTH_FORM_OPTIONS, true ) ) {
			return self::send_auth_form_response( new \WP_Error( 'invalid_request', __( 'Invalid request.', 'newspack-plugin' ) ) );
		}

		if ( empty( $email ) ) {
			return self::send_auth_form_response( new \WP_Error( 'invalid_email', __( 'You must enter a valid email address.', 'newspack-plugin' ) ) );
		}

		$user = \get_user_by( 'email', $email );

		$registration_fields = null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only read as a flag.
		if ( ! $user && ! $is_no_js_submit && in_array( $action, [ 'signin', 'register' ], true ) && ! empty( $_POST[ self::AUTH_FORM_REGISTRATION_STEP ] ) ) {
			$registration_fields = self::get_auth_form_registration_fields();
		}
		$has_registration_step = $registration_fields && '' !== $registration_fields['html'];
		// The auth form has a single entry point: a 'signin' submission with an unknown email
		// is treated as a registration so the reader doesn't have to pick between two flows.
		// This conversion must happen BEFORE the captcha check below so the captcha runs server-side
		// for the unified form's new-email path (the frontend already solves the captcha for it).
		if ( 'signin' === $action && ! $user ) {
			// A form with a step for the site's custom registration fields sends a new reader
			// there first. The captcha check waits for the request that step sends.
			if ( $has_registration_step ) {
				// The script fills the email input from this cookie, so it has to name the email the step shows.
				self::set_auth_intention_cookie( $email );
				return self::send_auth_form_response(
					[
						'email'         => $email,
						'authenticated' => 0,
						'action'        => 'register',
					]
				);
			}
			$action = 'register';
		} elseif ( 'register' === $action && $has_registration_step ) {
			// The browser enforces the required fields, except that it accepts a value of only
			// spaces. A field the request leaves out passes: the browser holds back a disabled
			// control, and a page from a cache can lack a field the site added later. This
			// runs before the captcha check, so a refused reader can correct the form and retry.
			foreach ( $registration_fields['required'] as $field_name ) {
				$value = $_POST[ $field_name ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Only checked for being filled in.
				if ( is_string( $value ) && '' === trim( $value ) ) {
					return self::send_auth_form_response( new \WP_Error( 'missing_registration_fields', __( 'Please fill in all required fields.', 'newspack-plugin' ) ) );
				}
			}
		}
		// The password and code steps need the auth form script, so the browser's own submit emails a link.
		if ( 'signin' === $action && $is_no_js_submit ) {
			$action = 'link';
		}

		// reCAPTCHA test on account registration only.
		$should_verify_captcha = apply_filters( 'newspack_recaptcha_verify_captcha', Recaptcha::can_use_captcha(), $current_page_url, 'auth_modal' );
		if ( 'register' === $action && $should_verify_captcha ) {
			$captcha_result = Recaptcha::verify_captcha();
			if ( \is_wp_error( $captcha_result ) ) {
				return self::send_auth_form_response( $captcha_result );
			}
		}

		self::set_auth_intention_cookie( $email );

		if ( ! $user && 'register' !== $action ) {
			return self::send_auth_form_response( new \WP_Error( 'unauthorized', __( 'Account not found.', 'newspack-plugin' ) ) );
		}

		if ( $user && ! self::is_user_reader( $user ) ) {
			$message = 'register' === $action ? __( 'An account was already registered with this email. Please check your inbox for an authentication link.', 'newspack-plugin' ) : __( 'Account not found.', 'newspack-plugin' );
			$sent = self::send_non_reader_login_reminder( $user );
			// The reminder emails a sign-in link too, so the page says to check the inbox.
			if ( $is_no_js_submit && ( true === $sent || ( \is_wp_error( $sent ) && 'newspack_non_reader_reminder_interval' === $sent->get_error_code() ) ) ) {
				return self::send_auth_form_response( [ 'email' => $email ] );
			}
			return self::send_auth_form_response( new \WP_Error( 'unauthorized', \is_wp_error( $sent ) ? $sent->get_error_message() : $message ) );
		}

		$payload = [
			'email'         => $email,
			'authenticated' => 0,
		];

		$magic_link_label = self::get_reader_activation_labels( 'magic_link' );
		$metadata         = [];
		$message          = false;

		switch ( $action ) {
			case 'signin':
				// A reader who set a password can always sign in with it. Offer the password
				// step on email submit even when an OTP token is still active — the reader may
				// have requested a code, then decided to use their password instead (NPPM-3054).
				if ( ! self::is_reader_without_password( $user ) ) {
					$payload['action'] = 'pwd';
					break;
				}
				// No password on file: a one-time code is the only way in. Reuse an active
				// token if one exists; otherwise send a fresh code.
				if ( ! Magic_Link::has_active_token( $user ) ) {
					$sent = Magic_Link::send_email( $user, $redirect );
					if ( true !== $sent ) {
						return self::send_auth_form_response( new \WP_Error( 'unauthorized', \is_wp_error( $sent ) ? $sent->get_error_message() : __( 'We encountered an error sending an authentication link. Please try again.', 'newspack-plugin' ) ) );
					}
				}
				$payload['action'] = 'otp';
				break;
			case 'pwd':
				if ( empty( $password ) ) {
					return self::send_auth_form_response( new \WP_Error( 'invalid_password', __( 'Password not recognized, try again.', 'newspack-plugin' ) ) );
				}
				$user = \wp_authenticate( $user->user_login, $password );
				if ( \is_wp_error( $user ) ) {
					return self::send_auth_form_response( new \WP_Error( 'unauthorized', __( 'Password not recognized, try again.', 'newspack-plugin' ) ) );
				}
				$authenticated = self::set_current_reader( $user->ID );
				$payload['authenticated'] = \is_wp_error( $authenticated ) ? 0 : 1;
				$payload['existing_user'] = \is_wp_error( $authenticated ) ? 0 : 1;
				if ( ! \is_wp_error( $authenticated ) ) {
					$payload['verified'] = self::is_reader_verified( $user );
				}
				$metadata['login_method'] = 'auth-form-password';
				break;
			case 'link':
				$sent = Magic_Link::send_email( $user, $redirect );
				// Without the script there is no code step to resend from, and the link sent under a minute ago still works.
				if ( $is_no_js_submit && \is_wp_error( $sent ) && 'rate_limit_exceeded' === $sent->get_error_code() ) {
					$sent = true;
				}
				if ( true !== $sent ) {
					return self::send_auth_form_response( new \WP_Error( 'unauthorized', \is_wp_error( $sent ) ? $sent->get_error_message() : __( 'We encountered an error sending an authentication link. Please try again.', 'newspack-plugin' ) ) );
				}
				$message = $magic_link_label;
				break;
			case 'register':
				$metadata['registration_method'] = 'auth-form';
				if ( ! empty( $lists ) ) {
					$metadata['lists'] = $lists;
				}
				if ( ! empty( $referer ) ) {
					$metadata['referer'] = \esc_url( $referer );
				}
				if ( ! empty( $current_page_url ) ) {
					$metadata['current_page_url'] = $current_page_url;
				}
				if ( ! empty( $registration_utm ) ) {
					$metadata['registration_utm'] = $registration_utm;
				}

				$user_id = self::register_reader( $email, '', true, $metadata );
				if ( false === $user_id ) {
					return self::send_auth_form_response(
						new \WP_Error( 'unauthorized', self::is_reader_without_password( $user ) ? __( 'An account was already registered with this email. Please check your inbox for an authentication link.', 'newspack-plugin' ) : __( 'An account was already registered with this email. Please sign in to continue.', 'newspack-plugin' ) )
					);
				}
				if ( \is_wp_error( $user_id ) ) {
					return self::send_auth_form_response(
						new \WP_Error( 'unauthorized', __( 'Unable to register your account. Try a different email.', 'newspack-plugin' ) )
					);
				}

				$password_url_arg        = WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM;
				$nonce                   = wp_create_nonce( $password_url_arg );
				$payload['password_url'] = add_query_arg(
					$password_url_arg,
					$nonce,
					function_exists( 'wc_get_account_endpoint_url' ) ? \wc_get_account_endpoint_url( 'edit-account' ) : home_url()
				);

				if ( Sign_In_Page::is_active() && My_Account_Sign_In_Redirect::is_account_page_request() ) {
					$payload['redirect_to'] = '' !== $page_return_url ? $page_return_url : My_Account::get_endpoint_url();
				} elseif ( function_exists( 'is_account_page' ) && is_account_page() ) {
					$payload['redirect_to'] = \home_url();
				}

				$payload['registered']    = 1;
				$payload['authenticated'] = 1;

				// Surface verification state so the frontend can trigger the post-registration verification flow.
				$payload = array_merge( $payload, self::get_verification_payload( $user_id ) );
				break;
		}

		/**
		 * Filters the metadata to be saved for a reader going through the auth modal.
		 *
		 * @param array  $metadata Metadata.
		 * @param string $email    Email address of the reader.
		 */
		$metadata = apply_filters( 'newspack_auth_form_metadata', $metadata, $email );
		if ( isset( $metadata['gate_post_id'] ) ) {
			$payload['gate_post_id'] = $metadata['gate_post_id'];
		}
		if ( isset( $metadata['newspack_popup_id'] ) ) {
			$payload['newspack_popup_id'] = $metadata['newspack_popup_id'];
		}
		$payload['metadata'] = $metadata;
		return self::send_auth_form_response( $payload, $message );
	}

	/**
	 * Check if current reader has its email verified.
	 *
	 * Reports stored state only. A content-gate decision that has to answer "what
	 * would this reader see if they verified?" must also accept
	 * `Access_Rules::is_verification_assumed_for( $user->ID )`, or the hypothetical
	 * reports the reader still walled by the very requirement it is asking about.
	 *
	 * @param \WP_User $user User object.
	 *
	 * @return bool|null Whether the email address is verified, null if invalid user.
	 */
	public static function is_reader_verified( $user ) {
		if ( ! $user ) {
			return null;
		}

		/** Should not verify email if user is not a reader. */
		if ( ! self::is_user_reader( $user ) ) {
			return null;
		}

		if ( defined( 'NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION' ) && NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/plugins/woocommerce/my-account/class-woocommerce-my-account.php.
			return true;
		}

		return (bool) \get_user_meta( $user->ID, self::EMAIL_VERIFIED, true );
	}

	/**
	 * Get the verification payload for a freshly registered/authenticated reader.
	 *
	 * Returns the fields the frontend needs to decide whether to trigger the
	 * post-registration verification modal and, if so, to send the OTP request.
	 * Intended for use by any registration entry point (auth modal, registration
	 * block, newsletters subscribe block, etc.) so they share a single source of
	 * truth for the verification contract.
	 *
	 * The return shape is stable: both keys are always present. `verified` is null when the
	 * user is invalid or not a reader; `verification_nonce` is an empty string when no
	 * verification flow should be triggered. This lets cross-plugin consumers consume the
	 * fields without `isset()` ladders.
	 *
	 * @param \WP_User|int $user_or_id The user (or user ID) to inspect.
	 * @return array {
	 *     @type bool|null $verified           Whether the reader's email is already verified.
	 *                                         Null when the user is invalid or not a reader.
	 *     @type string    $verification_nonce Nonce for the verification OTP request, or an
	 *                                         empty string when no verification flow should run
	 *                                         (already verified, not a reader, or the post-
	 *                                         registration verification feature is disabled).
	 * }
	 */
	public static function get_verification_payload( $user_or_id ) {
		$user = $user_or_id instanceof \WP_User ? $user_or_id : \get_user_by( 'id', (int) $user_or_id );
		if ( ! $user instanceof \WP_User || ! self::is_user_reader( $user ) ) {
			return [
				'verified'           => null,
				'verification_nonce' => '',
			];
		}
		$verified           = self::is_reader_verified( $user );
		$verification_nonce = '';
		if ( ! $verified && self::show_post_registration_verification() ) {
			$verification_nonce = \wp_create_nonce( 'newspack_reader_registration_verification' );
		}
		return [
			'verified'           => $verified,
			'verification_nonce' => $verification_nonce,
		];
	}

	/**
	 * Whether to show the post-registration verification flow for new reader accounts.
	 *
	 * Note on semantics: this function reflects a **site-policy** decision — "for any
	 * newly registered reader, should we surface the verification prompt now?" — not
	 * a per-user state ("has this specific reader verified yet?"). Per-user
	 * verification is tracked via the {@see EMAIL_VERIFIED} user meta and queried
	 * with {@see is_reader_verified()}. Callers needing the per-user signal should
	 * use the latter; this method is only the global on/off switch.
	 *
	 * The value is sourced from the `verify_new_reader_accounts` setting (toggled in
	 * Audience → Configuration; defaults to true), then *forced* to true if any
	 * published content gate is configured with Registered Access + Require
	 * Verification — those gates depend on the verification flow to function, so we
	 * never want the toggle to silently disable them. The
	 * `newspack_show_post_registration_verification` filter receives the result and
	 * is the documented escape hatch for sites that need to override either way.
	 *
	 * @return bool Whether to show the verification flow after registering a new reader account.
	 */
	public static function show_post_registration_verification() {
		$should_show = (bool) self::get_setting( 'verify_new_reader_accounts' );

		// Force ON when at least one published gate requires verification — those
		// gates would be silently broken if a publisher toggled this off in settings.
		if ( ! $should_show && ! empty( self::get_verification_required_gates() ) ) {
			$should_show = true;
		}

		/**
		 * Whether to show the verification flow after registering a new reader account.
		 * This lets new readers verify immediately rather than waiting for them to visit My Account.
		 *
		 * @param bool $show_pending_verification If true, show the post-registration verification flow.
		 */
		return apply_filters( 'newspack_show_post_registration_verification', $should_show );
	}

	/**
	 * Get the list of published content gates that require email verification.
	 *
	 * These gates have Registered Access with Require Verification enabled — the
	 * verification setting in Audience → Configuration is forced ON whenever any
	 * of these exist so the gates continue to function.
	 *
	 * Result is cached in {@see VERIFICATION_REQUIRED_GATES_TRANSIENT} for up to a
	 * day; the cache is invalidated on `save_post_<gate cpt>` /
	 * `deleted_post` of a gate via {@see flush_verification_required_gates_cache()}
	 * and {@see maybe_flush_verification_required_gates_cache()}. This call runs on
	 * the front-end Reader Activation init path, so the cache matters.
	 *
	 * Capability-sensitive fields are intentionally excluded from the cache —
	 * `get_edit_post_link()` returns null for callers without `edit_post` caps, so
	 * whichever request populates the transient first wins for 24h. With public
	 * front-end traffic populating first, the wizard would render a dead link.
	 * The admin/REST layer resolves edit URLs separately at call time.
	 *
	 * @return array<int,array{id:int,title:string}> One entry per gate; empty when none require verification.
	 */
	public static function get_verification_required_gates() {
		$cached = \get_transient( self::VERIFICATION_REQUIRED_GATES_TRANSIENT );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$gates = [];

		if ( ! class_exists( 'Newspack\Content_Gate' ) ) {
			return $gates;
		}

		$published_gates = \Newspack\Content_Gate::get_gates( \Newspack\Content_Gate::GATE_CPT, 'publish' );
		if ( empty( $published_gates ) ) {
			\set_transient( self::VERIFICATION_REQUIRED_GATES_TRANSIENT, $gates, DAY_IN_SECONDS );
			return $gates;
		}

		foreach ( $published_gates as $gate ) {
			// Both Registered Access enabled AND Require Verification must be set for the gate
			// to depend on this flow.
			if ( empty( $gate['registration']['active'] ) || empty( $gate['registration']['require_verification'] ) ) {
				continue;
			}
			$title = isset( $gate['title'] ) && '' !== $gate['title']
				? $gate['title']
				// translators: fallback label when a content gate post has no title set.
				: __( '(no title)', 'newspack-plugin' );
			$gates[] = [
				'id'    => (int) $gate['id'],
				'title' => $title,
			];
		}

		\set_transient( self::VERIFICATION_REQUIRED_GATES_TRANSIENT, $gates, DAY_IN_SECONDS );
		return $gates;
	}

	/**
	 * Invalidate the cached list of verification-required gates.
	 *
	 * Hooked to `save_post_<gate cpt>` so any edit/publish/unpublish of a gate
	 * forces the next read to recompute from `get_gates()`.
	 */
	public static function flush_verification_required_gates_cache() {
		\delete_transient( self::VERIFICATION_REQUIRED_GATES_TRANSIENT );
	}

	/**
	 * Invalidate the cache when a content gate is permanently deleted.
	 *
	 * @param int      $post_id Deleted post ID.
	 * @param \WP_Post $post    Deleted post object.
	 */
	public static function maybe_flush_verification_required_gates_cache( $post_id, $post = null ) {
		if ( ! class_exists( 'Newspack\Content_Gate' ) ) {
			return;
		}
		if ( $post instanceof \WP_Post && \Newspack\Content_Gate::GATE_CPT === $post->post_type ) {
			self::flush_verification_required_gates_cache();
		}
	}

	/**
	 * Authenticate a reader session given its user ID.
	 *
	 * Warning: this method will only verify if the user is a reader in order to
	 * authenticate. It will not check for any credentials.
	 *
	 * @param \WP_User|int $user_or_user_id User object.
	 *
	 * @return \WP_User|\WP_Error The authenticated reader or WP_Error if authentication failed.
	 */
	public static function set_current_reader( $user_or_user_id ) {
		$user = null;
		if ( $user_or_user_id instanceof \WP_User ) {
			$user = $user_or_user_id;
		} elseif ( absint( $user_or_user_id ) ) {
			$user = get_user_by( 'id', $user_or_user_id );
		}

		if ( ! $user || \is_wp_error( $user ) || ! self::is_user_reader( $user ) ) {
			return new \WP_Error( 'newspack_authenticate_invalid_user', __( 'Invalid user.', 'newspack-plugin' ) );
		}

		\wp_clear_auth_cookie();
		\wp_set_current_user( $user->ID, $user->user_login );
		self::set_auth_cookie( $user->ID );

		\do_action( 'wp_login', $user->user_login, $user );
		Logger::log( 'Logged in user ' . $user->ID );

		return $user;
	}

	/**
	 * Issue a reader's auth cookie and keep $_COOKIE in step with it.
	 *
	 * @param int    $user_id User ID.
	 * @param string $token   Session token to issue the cookie for. Default starts a new session.
	 */
	private static function set_auth_cookie( $user_id, $token = '' ) {
		/*
		 * Keep $_COOKIE in sync with the auth cookie issued below for the
		 * remainder of this request. wp_set_auth_cookie() only emits Set-Cookie
		 * headers; it does not update $_COOKIE. Without this, same-request session
		 * management that reads the current session token from $_COOKIE — e.g.
		 * wp_destroy_other_sessions() invoked when set_reader_verified() runs on
		 * the magic-link verification request — would operate on the previous
		 * session token, preserve it, and destroy the newly issued session that
		 * the browser actually receives, logging the reader out.
		 */
		$sync_cookie_superglobal = function ( $logged_in_cookie ) {
			// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_in_cookie;
		};
		\add_action( 'set_logged_in_cookie', $sync_cookie_superglobal );
		\wp_set_auth_cookie( $user_id, true, '', $token );
		\remove_action( 'set_logged_in_cookie', $sync_cookie_superglobal );
	}

	/**
	 * Register a reader given its email.
	 *
	 * Due to authentication or auth intention, this method should be used
	 * preferably on POST or API requests to avoid issues with caching.
	 *
	 * @param string $email        Email address.
	 * @param string $display_name Reader display name to be used on account creation.
	 * @param bool   $authenticate Whether to authenticate after registering. Default to true.
	 * @param array  $metadata     Any metadata to pass along to the action hook.
	 *
	 * @return int|false|\WP_Error The created user ID in case of registration, false if the user already exists, or a WP_Error object.
	 */
	public static function register_reader( $email, $display_name = '', $authenticate = true, $metadata = [] ) {
		if ( ! self::is_enabled() ) {
			return new \WP_Error( 'newspack_register_reader_disabled', __( 'Registration is disabled.', 'newspack-plugin' ) );
		}

		// Registration is only blocked while logged in when it would also authenticate:
		// a session can't be re-authenticated as a second identity. A non-authenticating
		// registration is allowed so that a logged-in browser (e.g. a returning reader, or
		// a shared device still carrying a prior reader's cookie) can still create an account
		// for a different email — e.g. a Newsletter Subscription block signup — without
		// hijacking the current session.
		if ( \is_user_logged_in() && $authenticate ) {
			return new \WP_Error( 'newspack_register_reader_logged_in', __( 'Cannot register while logged in.', 'newspack-plugin' ) );
		}

		$email = \sanitize_email( $email );

		if ( empty( $email ) ) {
			return new \WP_Error( 'newspack_register_reader_empty_email', __( 'Please enter a valid email address.', 'newspack-plugin' ) );
		}

		// Only record an auth intention for a logged-out visitor. While logged in (a
		// non-authenticating registration for a different email) the browser has no pending
		// authentication, so the intention cookie must not be overwritten with the other email.
		if ( ! \is_user_logged_in() ) {
			self::set_auth_intention_cookie( $email );
		}

		$existing_user = \get_user_by( 'email', $email );
		if ( \is_wp_error( $existing_user ) ) {
			return $existing_user;
		}

		$user_id = false;

		if ( $existing_user ) {
			// If the user is not a reader, send a non-reader login reminder. We don't want to expose on the front-end that the email address belongs to a non-reader account.
			if ( ! self::is_user_reader( $existing_user ) ) {
				// The "you already have an account, log in" reminder only makes sense for a
				// logged-out registration attempt. While logged in (a non-authenticating
				// registration for someone else's existing non-reader account) suppress it: the
				// email's owner did not initiate this, and may even be the current user.
				if ( ! \is_user_logged_in() ) {
					self::send_non_reader_login_reminder( $existing_user );
				}
				return false;
			}

			// Don't send OTP email for newsletter signup, or if the reader has a password set.
			$should_send_magic_link = self::is_reader_without_password( $existing_user ) &&
				( ! isset( $metadata['registration_method'] ) || false === strpos( $metadata['registration_method'], 'newsletters-subscription' ) );
			/**
			 * Filters whether to send a magic link to an existing reader attempting to register again.
			 *
			 * @param bool     $should_send_magic_link Whether to send the magic link email.
			 * @param \WP_User $existing_user          The existing reader account.
			 * @param array    $metadata               Registration metadata.
			 */
			$should_send_magic_link = \apply_filters( 'newspack_reader_activation_send_magic_link_on_reregistration', $should_send_magic_link, $existing_user, $metadata );
			if ( $should_send_magic_link ) {
				Logger::log( "User with $email already exists. Sending magic link." );
				$redirect = isset( $metadata['current_page_url'] ) ? $metadata['current_page_url'] : '';
				Magic_Link::send_email( $existing_user, $redirect );
			}
		} else {
			/**
			 * Create new reader.
			 */
			$user_data = self::canonize_user_data(
				[
					'display_name' => $display_name,
					'user_email'   => $email,
				]
			);

			// Unhook from WooCommerce as it's already been canonized above.
			remove_filter( 'woocommerce_new_customer_data', [ __CLASS__, 'canonize_user_data' ], 10, 1 );
			if ( function_exists( '\wc_create_new_customer' ) ) {

				// Avoid an issue with Teams for Memberships plugin that messes up billing first and last name and display name.
				// See SkyVerge\WooCommerce\Memberships\Teams\Frontend::save_team_member_name().
				if ( function_exists( 'wc_memberships_for_teams' ) ) {
					remove_action( 'woocommerce_created_customer', [ wc_memberships_for_teams()->get_frontend_instance(), 'save_team_member_name' ] );
				}

				/**
				 * Create a WooCommerce customer if possible. WooCommerce's "New account"
				 * email never fires for readers (see disable_woocommerce_new_user_email()),
				 * so registration sends nothing here. Newspack's verification, magic link,
				 * or OTP emails reach the reader instead.
				 */
				$user_id = \wc_create_new_customer( $email, $user_data['user_login'], $user_data['user_pass'], $user_data );
			} else {
				// Readers get Subscriber here rather than the New User Default Role, which a
				// site may set for the staff accounts it adds (NPPM-3796). A role set through
				// newspack_register_reader_user_data is kept.
				if ( empty( $user_data['role'] ) ) {
					$user_data['role'] = 'subscriber';
				}

				/**
				 * Deliberately no wp_new_user_notification(): readers are passwordless, and
				 * the WooCommerce path above sends no account email, so this path must not
				 * either (NPPD-2261).
				 */
				$user_id = \wp_insert_user( $user_data );
			}
			add_filter( 'woocommerce_new_customer_data', [ __CLASS__, 'canonize_user_data' ], 10, 1 );

			if ( \is_wp_error( $user_id ) ) {
				Logger::error( 'User registration failed: ' . $user_id->get_error_message() );
				return $user_id;
			}

			self::add_default_reader_metadata( $user_id );

			Logger::log( 'Created new reader user with ID ' . $user_id );

			if ( $authenticate ) {
				self::set_current_reader( $user_id );
			}
		}

		/**
		 * Filters the metadata to pass along to the action hook.
		 *
		 * @param array          $metadata      Metadata.
		 * @param int|false      $user_id       The created user id or false if the user already exists.
		 * @param false|\WP_User $existing_user The existing user object.
		 */
		$metadata = apply_filters( 'newspack_register_reader_metadata', $metadata, $user_id, $existing_user );

		// Note the user's login method for later use.
		if ( isset( $metadata['registration_method'] ) ) {
			\update_user_meta( $user_id, self::REGISTRATION_METHOD, $metadata['registration_method'] );
			if ( in_array( $metadata['registration_method'], self::SSO_REGISTRATION_METHODS, true ) ) {
				// The account was created in this request, so no one has set a password on it yet.
				self::set_reader_verified( $user_id, false );
			}
		}

		if ( isset( $metadata['current_page_url'] ) ) {
			\update_user_meta( $user_id, self::REGISTRATION_PAGE, $metadata['current_page_url'] );
		}

		// Save registration UTM params.
		$utm_keys = [
			'utm_source'   => self::REGISTRATION_UTM_SOURCE,
			'utm_medium'   => self::REGISTRATION_UTM_MEDIUM,
			'utm_campaign' => self::REGISTRATION_UTM_CAMPAIGN,
		];
		// Prefer explicitly passed UTM params (from process_auth_form).
		$registration_utm = $metadata['registration_utm'] ?? [];
		// Fallback: parse from the registration page URL if it has query params.
		if ( empty( $registration_utm ) && ! empty( $metadata['current_page_url'] ) ) {
			$parsed = \wp_parse_url( $metadata['current_page_url'] );
			if ( ! empty( $parsed['query'] ) ) {
				$query_params = [];
				\wp_parse_str( $parsed['query'], $query_params );
				foreach ( $utm_keys as $param => $meta_key ) {
					if ( ! empty( $query_params[ $param ] ) ) {
						$registration_utm[ $param ] = $query_params[ $param ];
					}
				}
			}
		}
		foreach ( $utm_keys as $param => $meta_key ) {
			if ( ! empty( $registration_utm[ $param ] ) ) {
				\update_user_meta( $user_id, $meta_key, \sanitize_text_field( $registration_utm[ $param ] ) );
			}
		}

		/**
		 * Action after registering and authenticating a reader.
		 *
		 * @param string         $email         Email address.
		 * @param bool           $authenticate  Whether to authenticate after registering.
		 * @param false|int      $user_id       The created user id.
		 * @param false|\WP_User $existing_user The existing user object.
		 * @param array          $metadata      Metadata.
		 */
		\do_action( 'newspack_registered_reader', $email, $authenticate, $user_id, $existing_user, $metadata );

		return $user_id;
	}

	/**
	 * Get sanitized user data args for creating a new reader user account.
	 * See https://developer.wordpress.org/reference/functions/wp_insert_user/ for supported args.
	 *
	 * @param array $user_data          Default args for the new user.
	 *              $user_data['email] Email address for the new user (required).
	 */
	public static function canonize_user_data( $user_data = [] ) {
		if ( empty( $user_data['user_email'] ) ) {
			return $user_data;
		}

		$user_nicename = self::generate_user_nicename( ! empty( $user_data['display_name'] ) ? $user_data['display_name'] : $user_data['user_email'] );

		// If we don't have a display name, make it match the nicename.
		if ( empty( $user_data['display_name'] ) ) {
			$user_data['display_name'] = $user_nicename;
		} else {
			$name_fragments = explode( ' ', $user_data['display_name'], 2 );
			$user_data['first_name'] = $name_fragments[0] ?? '';
			if ( isset( $name_fragments[1] ) ) {
				$user_data['last_name'] = $name_fragments[1];
			} else {
				$user_data['last_name'] = '';
			}
		}

		if ( empty( $user_data['user_pass'] ) ) {
			$password = \wp_generate_password();
		} else {
			$password = $user_data['user_pass'];
		}

		$user_data = array_merge(
			[
				'user_login'    => $user_nicename,
				'user_nicename' => $user_nicename,
				'display_name'  => $user_nicename,
				'user_pass'     => $password,
			],
			$user_data
		);

		// Check if a user with this login exists.
		if ( \username_exists( $user_data['user_login'] ) ) {
			$user_data['user_login'] = $user_data['user_login'] . '-' . \wp_generate_password( 4, false );
		}

		/*
		 * Filters the user_data used to register a new RAS reader account.
		 * See https://developer.wordpress.org/reference/functions/wp_insert_user/ for supported args.
		 */
		return \apply_filters( 'newspack_register_reader_user_data', $user_data );
	}

	/**
	 * Validate reader data before being saved.
	 *
	 * @param array $data     User data.
	 * @param bool  $update   Whether the user is being updated rather than created.
	 * @param int   $user_id  User ID.
	 * @param array $userdata Raw array of user data.
	 *
	 * @return array
	 */
	public static function validate_user_data( $data, $update, $user_id, $userdata ) {
		// Only when updating an existing user.
		if ( ! $update || ! $user_id ) {
			return $data;
		}
		// Only if the user is a reader.
		if ( ! self::is_user_reader( \get_user_by( 'id', $user_id ) ) ) {
			return $data;
		}

		// Validate display name before saving.
		if ( isset( $data['display_name'] ) ) {
			// If the reader saves an empty value.
			if ( empty( trim( $data['display_name'] ) ) ) {
				if ( empty( $userdata['display_name'] ) ) {
					// If the reader lacks a display name, generate one.
					$data['display_name'] = self::generate_user_nicename( $userdata['user_email'] );
					\delete_user_meta( $user_id, self::READER_SAVED_GENERIC_DISPLAY_NAME );
				} else {
					// Otherwise, don't update it.
					$data['display_name'] = $userdata['display_name'];
				}
			}
		}

		return $data;
	}

	/**
	 * Display improved copy for the display name error message.
	 *
	 * @param string $message Error message.
	 * @return string
	 */
	public static function better_display_name_error( $message ) {
		if ( 'Display name cannot be changed to email address due to privacy concern.' === $message ) {
			return self::get_reader_activation_labels( 'invalid_display' );
		}

		return $message;
	}

	/**
	 * Strip the domain part of an email address string.
	 * If not an email address, just return the string.
	 *
	 * @param string $str String to check.
	 * @return string
	 */
	public static function strip_email_domain( $str ) {
		return trim( explode( '@', $str, 2 )[0] );
	}

	/**
	 * Generate a URL-sanitized version of the given string for a new reader account.
	 *
	 * @param string $name User's display name, or email if not available.
	 * @return string
	 */
	public static function generate_user_nicename( $name ) {
		$name = self::strip_email_domain( $name ); // If an email address, strip the domain.
		return \sanitize_title( \sanitize_user( $name, true ) );
	}

	/**
	 * Check if the reader's display name was auto-generated from email address.
	 *
	 * @param int $user_id User ID.
	 * @return bool True if the display name was generated.
	 */
	public static function reader_has_generic_display_name( $user_id = 0 ) {
		/**
		 * When enabled, allows readers to keep auto-generated display names
		 * (derived from email addresses) without being prompted to update them.
		 *
		 * @constant NEWSPACK_ALLOW_GENERIC_READER_DISPLAY_NAMES
		 * @type     bool
		 * @default  Generic display names trigger update prompts
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_ALLOW_GENERIC_READER_DISPLAY_NAMES', true );
		 */
		if ( defined( 'NEWSPACK_ALLOW_GENERIC_READER_DISPLAY_NAMES' ) && NEWSPACK_ALLOW_GENERIC_READER_DISPLAY_NAMES ) {
			return false;
		}
		if ( ! $user_id ) {
			$user_id = \get_current_user_id();
		}
		$user = \get_userdata( $user_id );
		if ( empty( $user->data ) ) {
			return false;
		}

		// If the reader has intentionally saved a display name we consider generic, treat it as not generic.
		if ( \get_user_meta( $user_id, self::READER_SAVED_GENERIC_DISPLAY_NAME, true ) ) {
			return false;
		}

		// If the user lacks a display name or email address at all, treat it as generic.
		if ( empty( $user->data->display_name ) || empty( $user->data->user_email ) ) {
			return true;
		}

		return self::is_display_name_derived_from_email( $user->data->display_name, $user->data->user_email );
	}

	/**
	 * Whether a display name is one this plugin would have generated from an email address.
	 *
	 * The comparison alone, with none of the "should we treat it as generic?"
	 * short-circuits: callers apply the ones their question needs.
	 * reader_has_generic_display_name() adds the opt-out constant and the
	 * reader's own saved-name meta; a caller deciding what to put on the wire
	 * wants the meta but not the constant.
	 *
	 * @param string $display_name Display name to check.
	 * @param string $email        Email address to compare against.
	 *
	 * @return bool True if the display name matches either generated construction.
	 */
	public static function is_display_name_derived_from_email( string $display_name, string $email ): bool {
		// '' rather than empty(): a reader at 0@example.com whose display name
		// is "0" is derived, and empty() would call it not-derived.
		if ( '' === $display_name || '' === $email ) {
			return false;
		}
		return self::generate_user_nicename( $email ) === $display_name // Current construction (URL-sanitized version of the email address minus domain).
			|| self::strip_email_domain( $email ) === $display_name;   // Legacy construction (just the email address minus domain).
	}

	/**
	 * Whether a reader's display name is a placeholder made from their email address.
	 *
	 * An empty name or email counts as one. A name the reader saved on purpose does
	 * not. Unlike reader_has_generic_display_name(), the opt-out constant does not
	 * apply, since it only decides whether to prompt readers for a real name.
	 *
	 * @param \WP_User $user Reader.
	 *
	 * @return bool
	 */
	public static function has_email_derived_display_name( \WP_User $user ): bool {
		$display_name = (string) $user->display_name;
		$email        = (string) $user->user_email;
		if ( '' === $display_name || '' === $email ) {
			return true;
		}
		if ( \get_user_meta( $user->ID, self::READER_SAVED_GENERIC_DISPLAY_NAME, true ) ) {
			return false;
		}
		return self::is_display_name_derived_from_email( $display_name, $email );
	}

	/**
	 * Whether the current reader is rate limited.
	 *
	 * @param \WP_User $user WP_User object to be verified.
	 *
	 * @return bool
	 */
	public static function is_reader_email_rate_limited( $user ) {
		if ( self::is_reader_verified( $user ) ) {
			return false;
		}
		$last_email = get_user_meta( $user->ID, self::LAST_EMAIL_DATE, true );
		return $last_email && self::EMAIL_INTERVAL > time() - $last_email;
	}

	/**
	 * If a non-reader account attempts to use reader account flows, send an email reminder to use standard WP login.
	 *
	 * @param \WP_User $user WP_User to send the email to.
	 *
	 * @return bool|\WP_Error
	 */
	public static function send_non_reader_login_reminder( $user ) {
		/** Rate limit control */
		if ( self::is_reader_email_rate_limited( $user ) ) {
			return new \WP_Error( 'newspack_non_reader_reminder_interval', __( 'Please wait a moment before trying again.', 'newspack-plugin' ) );
		}

		$sent = Emails::send_email(
			Reader_Activation_Emails::EMAIL_TYPES['NON_READER'],
			$user->user_email,
			[
				[
					'template' => '*WP_LOGIN_URL*',
					'value'    => \wp_login_url( '', true ), // Force reauth.
				],
			]
		);
		if ( $sent ) {
			\update_user_meta( $user->ID, self::LAST_EMAIL_DATE, time() );
		}
		return $sent;
	}

	/**
	 * Send a magic link with special messaging to verify the user.
	 *
	 * @param \WP_User $user       WP_User object to be verified.
	 * @param string   $email_type Optional. The email to carry the link, which must take the
	 *                             `*VERIFICATION_URL*` placeholder. Default: the Verification email.
	 *
	 * @return bool|\WP_Error
	 */
	public static function send_verification_email( $user, $email_type = '' ) {
		// Send reminder to non-reader accounts to use standard WP login.
		if ( ! self::is_user_reader( $user ) ) {
			self::send_non_reader_login_reminder( $user );
		}

		/** Rate limit control */
		if ( self::is_reader_email_rate_limited( $user ) ) {
			return new \WP_Error( 'newspack_verification_email_interval', __( 'Please wait before requesting another verification email.', 'newspack-plugin' ) );
		}

		$redirect_to = class_exists( 'Newspack\My_Account' ) ? My_Account::get_endpoint_url() : '';
		\update_user_meta( $user->ID, self::LAST_EMAIL_DATE, time() );

		$link = Magic_Link::generate_url( $user, $redirect_to );
		if ( is_wp_error( $link ) ) {
			return $link;
		}

		return Emails::send_email(
			is_string( $email_type ) && '' !== $email_type ? $email_type : Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'],
			$user->user_email,
			[
				[
					'template' => '*VERIFICATION_URL*',
					'value'    => $link,
				],
			]
		);
	}

	/**
	 * Get value of the client ID bearing cookie.
	 */
	public static function get_client_id() {
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		return isset( $_COOKIE[ NEWSPACK_CLIENT_ID_COOKIE_NAME ] ) ? sanitize_text_field( $_COOKIE[ NEWSPACK_CLIENT_ID_COOKIE_NAME ] ) : false;
	}

	/**
	 * Disable the standard WooCommerce "new customer welcome" email.
	 *
	 * @param array $emails Types of transactional emails sent by WooCommerce.
	 *
	 * @return array Filtered array of transactional email types.
	 */
	public static function disable_woocommerce_new_user_email( $emails ) {
		$emails = array_values(
			array_filter(
				$emails,
				function( $type ) {
					return 'woocommerce_created_customer' !== $type;
				}
			)
		);

		return $emails;
	}


	/**
	 * Filters args sent to wp_mail when a password change email is sent.
	 *
	 * @param array    $defaults {
	 *       The default notification email arguments. Used to build wp_mail().
	 *
	 *     @type string $to      The intended recipient - user email address.
	 *     @type string $subject The subject of the email.
	 *     @type string $message The body of the email.
	 *     @type string $headers The headers of the email.
	 * }
	 * @param string   $key        The activation key.
	 * @param string   $user_login The username for the user.
	 * @param \WP_User $user       WP_User object.
	 *
	 * @return array The filtered $defaults.
	 */
	public static function password_reset_configuration( $defaults, $key, $user_login, $user ) {
		$config_name  = Reader_Activation_Emails::EMAIL_TYPES['RESET_PASSWORD'];
		$email_config = Emails::get_email_config_by_type( $config_name );

		$defaults['headers'] = sprintf(
			'From: %1$s <%2$s>',
			$email_config['from_name'],
			$email_config['from_email']
		);
		$defaults['subject'] = $email_config['subject'];
		$defaults['message'] = Emails::get_email_payload(
			$config_name,
			[
				[
					'template' => '*PASSWORD_RESET_LINK*',
					'value'    => Emails::get_password_reset_url( $user, $key ),
				],
			]
		);

		return $defaults;
	}

	/**
	 * Set email content type when a password reset email is about to be sent.
	 */
	public static function set_password_reset_mail_content_type() {
		$email_content_type = function() {
			return 'text/html';
		};
		add_filter( 'wp_mail_content_type', $email_content_type );
	}

	/**
	 * Rate limit password reset.
	 *
	 * @param \WP_Error      $errors    A WP_Error object containing any errors generated
	 *                                  by using invalid credentials.
	 * @param \WP_User|false $user_data WP_User object if found, false if the user does not exist.
	 *
	 * @return \WP_Error
	 */
	public static function rate_limit_lost_password( $errors, $user_data ) {
		if ( $user_data && self::is_reader_email_rate_limited( $user_data ) ) {
			$errors->add( 'newspack_password_reset_interval', self::get_reader_activation_labels( 'password_reset_interval' ) );
		} else {
			\update_user_meta( $user_data->ID, self::LAST_EMAIL_DATE, time() );
		}
		return $errors;
	}

	/**
	 * Login a reader after they have successfully reset their password.
	 *
	 * @param \WP_User $user WP_User object.
	 */
	public static function login_after_password_reset( $user ) {
		if ( ! self::is_enabled() ) {
			return;
		}
		self::set_current_reader( $user );
	}

	/**
	 * Check if a URL matches an OAuth redirect route.
	 *
	 * @param string $url The URL to check.
	 * @return bool True if the URL path contains an OAuth route.
	 */
	public static function is_oauth_redirect( $url ) {
		$url_path = \wp_parse_url( $url, PHP_URL_PATH ) ?? '';

		/**
		 * Filters the list of OAuth routes that should redirect to RAS login.
		 *
		 * @param array  $routes Array of OAuth route paths.
		 * @param string $url_path The URL path being checked.
		 */
		$routes = apply_filters( 'newspack_ras_oauth_redirect_routes', self::OAUTH_REDIRECT_ROUTES, $url_path );

		return ! empty(
			array_filter(
				$routes,
				fn( $route ) => str_contains( $url_path, $route )
			)
		);
	}

	/**
	 * Redirect OAuth authorization requests to RAS login instead of wp-login.php.
	 *
	 * This enables OAuth clients to use the RAS login screen which provides
	 * Google SSO and a better user experience while maintaining PKCE OAuth 2.0 compatibility.
	 *
	 * This is a generic OAuth + RAS integration, not specific to any particular OAuth client.
	 *
	 * @param string $login_url    The login URL.
	 * @param string $redirect     The path to redirect to on login.
	 * @param bool   $force_reauth Whether to force reauthentication.
	 * @return string Modified login URL for OAuth flows, original URL otherwise.
	 */
	public static function redirect_oauth_to_ras_login( $login_url, $redirect, $force_reauth ) {
		// Only intercept OAuth authorization requests if the setting is enabled.
		if ( ! self::get_setting( 'oauth_redirect_to_ras' ) || ! self::is_oauth_redirect( $redirect ) || ! function_exists( 'wc_get_page_permalink' ) ) {
			return $login_url;
		}

		// Redirect to RAS My Account page with OAuth redirect preserved.
		$my_account_url = \wc_get_page_permalink( 'myaccount' );
		$url            = add_query_arg( 'redirect', rawurlencode( $redirect ), $my_account_url );

		// Preserve force_reauth if needed (for prompt=login flow).
		if ( $force_reauth ) {
			$url = add_query_arg( 'reauth', '1', $url );
		}

		/**
		 * Filters the OAuth redirect URL before returning.
		 *
		 * @param string $url          The RAS login URL with OAuth redirect parameters.
		 * @param string $login_url    The original login URL.
		 * @param string $redirect     The OAuth redirect URL.
		 * @param bool   $force_reauth Whether to force reauthentication.
		 */
		return apply_filters( 'newspack_ras_oauth_redirect_url', $url, $login_url, $redirect, $force_reauth );
	}

	/**
	 * Whether forced registration at checkout is enabled.
	 *
	 * @return bool True if forced registration at checkout is enabled.
	 */
	public static function is_woocommerce_registration_required() {
		return (bool) \get_option( self::OPTIONS_PREFIX . 'woocommerce_registration_required', false );
	}

	/**
	 * Get the default list size for newsletters.
	 *
	 * @return int Default list size.
	 */
	private static function get_newsletters_list_initial_size() {
		return absint( get_option( self::OPTIONS_PREFIX . 'newsletter_list_initial_size', 2 ) );
	}

	/**
	 * Modal checkout registration privacy policy text.
	 *
	 * @return string Privacy policy text.
	 */
	public static function get_checkout_privacy_policy_text() {
		return \get_option(
			self::OPTIONS_PREFIX . 'woocommerce_checkout_privacy_policy_text',
			// New default WooCommerce privacy policy text to indicate we are creating an account for new user registrations.
			__(
				"Your personal data will be used to process your order and create an account if one doesn't exist. This information will also support your experience throughout this website, and be used for other purposes described in our privacy policy.",
				'newspack-plugin'
			)
		);
	}

	/**
	 * Modal checkout success text.
	 *
	 * @return string Post checkout success text.
	 */
	public static function get_post_checkout_success_text() {
		return \get_option(
			self::OPTIONS_PREFIX . 'woocommerce_post_checkout_success_text',
			sprintf(
				// Translators: %s is the name of the site.
				__(
					'Thank you for supporting %s. Your transaction was completed successfully.',
					'newspack-plugin'
				),
				html_entity_decode( get_bloginfo( 'name' ) )
			)
		);
	}

	/**
	 * Modal checkout registration success text.
	 *
	 * @return string Post checkout registration success text.
	 */
	public static function get_post_checkout_registration_success_text() {
		return \get_option(
			self::OPTIONS_PREFIX . 'woocommerce_post_checkout_registration_success_text',
			sprintf(
				// Translators: %s is the name of the site.
				__(
					'Thank you for supporting %s. Your account has been created, and your transaction was completed successfully.',
					'newspack-plugin'
				),
				html_entity_decode( get_bloginfo( 'name' ) )
			)
		);
	}

	/**
	 * Return if the Subscription confirmation checkbox is enabled.
	 *
	 * @return bool Whether the subscription confirmation checkbox is enabled.
	 */
	public static function is_subscription_confirmation_enabled() {
		return (bool) \get_option( self::OPTIONS_PREFIX . 'woocommerce_enable_subscription_confirmation', false );
	}

	/**
	 * Get the text label for the subscription confirmation checkbox.
	 *
	 * @return string Returns either the default text label or a customized one.
	 */
	public static function get_subscription_confirmation_text() {
		return \get_option(
			self::OPTIONS_PREFIX . 'woocommerce_subscription_confirmation_text',
			__(
				'I understand this is a recurring subscription and that I can cancel anytime through the My Account Page.',
				'newspack-plugin'
			)
		);
	}

	/**
	 * Return if the Terms & Conditions confirmation checkbox is enabled.
	 *
	 * @return bool Whether the Terms & Conditions confirmation checkbox is enabled.
	 */
	public static function is_terms_confirmation_enabled() {
		return (bool) \get_option( self::OPTIONS_PREFIX . 'woocommerce_enable_terms_confirmation', false );
	}

	/**
	 * Get the text label for the Terms & Conditions confirmation checkbox.
	 *
	 * @return string Returns either the default text label or a customized one.
	 */
	public static function get_terms_confirmation_text() {
		return \get_option(
			self::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_text',
			__( 'I have read and accept the {{Terms & Conditions}}.', 'newspack-plugin' )
		);
	}

	/**
	 * Get the URL for the Terms & Conditions confirmation checkbox.
	 *
	 * @return string Returns the URL for the Terms & Conditions confirmation checkbox.
	 */
	public static function get_terms_confirmation_url() {
		return \get_option( self::OPTIONS_PREFIX . 'woocommerce_terms_confirmation_url', '' );
	}

	/**
	 * Get the checkout configuration.
	 *
	 * @return array The checkout configuration.
	 */
	public static function get_checkout_configuration() {
		return [
			'woocommerce_registration_required'            => self::is_woocommerce_registration_required(),
			'woocommerce_post_checkout_success_text'       => self::get_post_checkout_success_text(),
			'woocommerce_checkout_privacy_policy_text'     => self::get_checkout_privacy_policy_text(),
			'woocommerce_post_checkout_registration_success_text' => self::get_post_checkout_registration_success_text(),
			'woocommerce_enable_subscription_confirmation' => self::is_subscription_confirmation_enabled(),
			'woocommerce_subscription_confirmation_text'   => self::get_subscription_confirmation_text(),
			'woocommerce_enable_terms_confirmation'        => self::is_terms_confirmation_enabled(),
			'woocommerce_terms_confirmation_text'          => self::get_terms_confirmation_text(),
			'woocommerce_terms_confirmation_url'           => self::get_terms_confirmation_url(),
		];
	}

	/**
	 * Add default reader related meta to a user that was just created.
	 *
	 * @param int $customer_id User ID.
	 */
	public static function add_default_reader_metadata( $customer_id ) {
		\update_user_meta( $customer_id, self::READER, true );
		/** Email is not yet verified. */
		\update_user_meta( $customer_id, self::EMAIL_VERIFIED, false );
		/** User hasn't set their own password yet. */
		\update_user_meta( $customer_id, self::WITHOUT_PASSWORD, true );
	}

	/**
	 * Verify unverified reader accounts after successful payment completion.
	 *
	 * @param int $order_id The order ID.
	 */
	public static function verify_reader_account( $order_id ) {
		if ( ! self::is_enabled() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$customer = $order->get_user();
		if ( ! $customer ) {
			return;
		}
		$is_verified = self::is_reader_verified( $customer );
		if ( false === $is_verified ) {
			// A payment doesn't prove who controls the address: the payer may be
			// whoever registered it, so revoking here protects no one and can cost
			// the owner a password they set themselves.
			self::set_reader_verified( $customer, false );
		}
	}
}
Reader_Activation::init();
