<?php
/**
 * Class for reCAPTCHA integration.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Class for reCAPTCHA integration.
 */
final class Recaptcha {
	const SCRIPT_HANDLE      = 'newspack-recaptcha';
	const SCRIPT_HANDLE_API  = 'newspack-recaptcha-api';
	const CHECKOUT_BLOCK_SCRIPT_HANDLE = 'newspack-recaptcha-checkout-block';
	const OPTIONS_PREFIX     = 'newspack_recaptcha_';
	const SUPPORTED_VERSIONS = [ 'v3', 'v2_invisible' ]; // Note: add 'v2_checkbox' here and in the Connections UI to add support for the Checkbox flavor of reCAPTCHA v2.

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		\add_action( 'rest_api_init', [ __CLASS__, 'register_api_endpoints' ] );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'register_scripts' ] );

		// Add reCAPTCHA to the Woo checkout form.
		\add_action( 'woocommerce_review_order_before_submit', [ __CLASS__, 'add_recaptcha_v2_to_checkout' ] );
		\add_action( 'woocommerce_checkout_after_customer_details', [ __CLASS__, 'add_recaptcha_v3_to_checkout' ] );
		\add_action( 'woocommerce_add_payment_method_form_bottom', [ __CLASS__, 'add_recaptcha_v3_to_checkout' ] );

		// Clone the Place Order button so we can attach the reCAPTCHA widget to it without triggering other third-party extensions' event listeners.
		\add_filter( 'woocommerce_order_button_html', [ __CLASS__, 'order_button_html' ], 999 );

		// Verify reCAPTCHA on checkout submission.
		\add_action( 'woocommerce_checkout_process', [ __CLASS__, 'verify_recaptcha_on_checkout' ] );

		// Supply a token to the Store API checkout, which WooCommerce_Store_API_Checkout_Protection verifies.
		\add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', [ __CLASS__, 'enqueue_checkout_block_script' ] );
		// Stripe's express buttons place orders through the same route from other pages.
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_express_checkout_script' ], 20 );

		// Verify reCAPTCHA when adding new payment method.
		\add_filter( 'woocommerce_add_payment_method_form_is_valid', [ __CLASS__, 'verify_recaptcha_on_add_payment_method' ] );

		// Protect WordPress's own registration form (wp-login.php?action=register).
		\add_action( 'login_form_register', [ __CLASS__, 'protect_wp_registration_form' ] );

		// Protect WooCommerce's My Account registration form.
		\add_action( 'woocommerce_register_form', [ __CLASS__, 'render_woocommerce_registration_fields' ] );
		\add_filter( 'woocommerce_process_registration_errors', [ __CLASS__, 'verify_woocommerce_registration' ] );
	}

	/**
	 * Register API endpoints.
	 */
	public static function register_api_endpoints() {
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/recaptcha',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_get_settings' ],
				'permission_callback' => [ __CLASS__, 'api_permissions_check' ],
			]
		);

		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/recaptcha',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_update_settings' ],
				'permission_callback' => [ __CLASS__, 'api_permissions_check' ],
				'args'                => [
					'use_captcha' => [
						'required'          => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					'site_key'    => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'site_secret' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'version'     => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'threshold'   => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Get the reCAPTCHA script URL.
	 *
	 * @return string
	 */
	public static function get_script_url() {
		$base_url = 'https://www.google.com/recaptcha/api.js';
		if ( self::can_use_captcha( 'v2' ) ) {
			return \add_query_arg(
				[
					'render' => 'explicit',
				],
				$base_url
			);
		}
		if ( self::can_use_captcha( 'v3' ) ) {
			return \add_query_arg(
				[ 'render' => self::get_site_key() ],
				$base_url
			);
		}
		return '';
	}

	/**
	 * Register the reCAPTCHA script.
	 */
	public static function register_scripts() {
		// The Events Calendar Community Events loads its own reCAPTCHA api.js on its
		// submission/edit pages. Two api.js loads with different site keys break
		// reCAPTCHA, and Newspack's client does not protect TEC forms, so bail
		// early rather than breaking TEC's own reCAPTCHA. Scoped here (not in
		// can_use_captcha) so server-side verify_captcha() and Woo helpers still
		// run for any embedded Newspack-protected forms on TEC pages.
		if ( \function_exists( 'tribe_is_community_edit_event_page' ) && \tribe_is_community_edit_event_page() ) {
			return;
		}
		if ( self::can_use_captcha() ) {
			\wp_enqueue_style(
				self::SCRIPT_HANDLE,
				Newspack::plugin_url() . '/dist/other-scripts/recaptcha.css',
				[],
				Newspack::asset_version( 'other-scripts/recaptcha' )
			);

			// Enqueue the reCAPTCHA API from Google's servers.
			// Note: version arg Must be null to avoid the &ver param being read as part of the reCAPTCHA site key.
			\wp_register_script(
				self::SCRIPT_HANDLE_API,
				\esc_url( self::get_script_url() ), // The Google API script.
				[],
				null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
				false
			);

			\wp_enqueue_script(
				self::SCRIPT_HANDLE,
				Newspack::plugin_url() . '/dist/other-scripts/recaptcha.js',
				[ self::SCRIPT_HANDLE_API, 'wp-i18n' ],
				Newspack::asset_version( 'other-scripts/recaptcha' ),
				[
					'strategy'  => 'async',
					'in_footer' => true,
				]
			);

			\wp_localize_script(
				self::SCRIPT_HANDLE,
				'newspack_recaptcha_data',
				[
					'site_key' => self::get_site_key(),
					'version'  => self::get_setting( 'version' ),
					'api_url'  => \esc_url( self::get_script_url() ), // The Google API script.
					// Translated here because this plugin ships no script translations.
					'error'    => \__( 'There was an error connecting with reCAPTCHA. Please reload the page and try again.', 'newspack-plugin' ),
				]
			);
		}
	}

	/**
	 * Enqueue the script that gets a token for the Store API checkout.
	 *
	 * A block theme renders its blocks before `wp_enqueue_scripts`, so this can run
	 * before the script it depends on is registered.
	 */
	public static function enqueue_checkout_block_script() {
		if ( ! \did_action( 'wp_enqueue_scripts' ) ) {
			\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_checkout_block_script' ], 20 );
			return;
		}
		self::enqueue_token_script();
	}

	/**
	 * Enqueue the token script beside Stripe's express checkout, wherever it loads.
	 *
	 * The server falls back to a token for an express order it cannot exempt, and
	 * Stripe's buttons on product, cart and modal checkout pages never load the Checkout
	 * block. Only under v3: a v2 challenge can't interrupt a wallet's payment sheet.
	 */
	public static function enqueue_express_checkout_script() {
		if ( 'v3' !== self::get_setting( 'version' ) || ! \wp_script_is( 'wc_stripe_express_checkout', 'enqueued' ) ) {
			return;
		}
		self::enqueue_token_script();
	}

	/**
	 * Enqueue the script that adds a token to Store API checkout requests, once.
	 */
	private static function enqueue_token_script() {
		if ( \wp_script_is( self::CHECKOUT_BLOCK_SCRIPT_HANDLE, 'enqueued' ) ) {
			return;
		}
		if ( ! self::should_verify_checkout( self::get_checkout_url() ) || ! \wp_script_is( self::SCRIPT_HANDLE_API, 'registered' ) ) {
			return;
		}
		\wp_enqueue_script(
			self::CHECKOUT_BLOCK_SCRIPT_HANDLE,
			Newspack::plugin_url() . '/dist/other-scripts/recaptcha-checkout-block.js',
			[ self::SCRIPT_HANDLE_API, 'wp-api-fetch' ],
			Newspack::asset_version( 'other-scripts/recaptcha-checkout-block' ),
			true
		);
		\wp_localize_script(
			self::CHECKOUT_BLOCK_SCRIPT_HANDLE,
			'newspack_recaptcha_checkout_data',
			[
				'site_key' => self::get_site_key(),
				'version'  => self::get_setting( 'version' ),
			]
		);
	}

	/**
	 * Check capabilities for using API.
	 *
	 * @return bool|WP_Error
	 */
	public static function api_permissions_check() {
		if ( ! \current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'newspack_rest_forbidden',
				\esc_html__( 'You cannot use this resource.', 'newspack-plugin' ),
				[
					'status' => 403,
				]
			);
		}
		return true;
	}

	/**
	 * Get global reCAPTCHA settings and default values.
	 *
	 * @return mixed[] Global reCAPTCHA default values keyed by option name.
	 */
	public static function get_settings_config() {
		return [
			'use_captcha' => false,
			'credentials' => [
				'v3'           => [
					'site_key'    => '',
					'site_secret' => '',
				],
				'v2_invisible' => [
					'site_key'    => '',
					'site_secret' => '',
				],
			],
			'threshold'   => 0.5,
			'version'     => 'v3',
		];
	}

	/**
	 * Get settings via REST API.
	 *
	 * @return WP_REST_Response
	 */
	public static function api_get_settings() {
		return \rest_ensure_response( self::get_settings() );
	}

	/**
	 * Update settings via API.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_REST_Response containing the settings list.
	 */
	public static function api_update_settings( $request ) {
		$params = $request->get_params();
		if ( isset( $params['site_key'] ) || isset( $params['site_secret'] ) ) {
			$version     = $params['version'] ?? self::get_setting( 'version' );
			$credentials = self::get_setting( 'credentials' );
			if ( isset( $params['site_key'] ) ) {
				$credentials[ $version ]['site_key'] = $params['site_key'];
			}
			if ( isset( $params['site_secret'] ) ) {
				$credentials[ $version ]['site_secret'] = $params['site_secret'];
			}
			$params['credentials'] = $credentials;
		}
		return \rest_ensure_response( self::update_settings( $params ) );
	}

	/**
	 * Get all reCAPTCHA settings.
	 *
	 * @return mixed[] Global reCAPTCHA settings keyed by option name.
	 */
	public static function get_settings() {
		$config   = self::get_settings_config();
		$settings = [];
		foreach ( $config as $key => $default_value ) {
			if ( 'credentials' === $key ) {
				$settings[ $key ] = wp_parse_args( self::get_setting( $key ), $default_value );
			} else {
				$settings[ $key ] = self::get_setting( $key );
			}
		}

		// Migrate reCAPTCHA settings from separate site_key/site_secret options to credentials array.
		$current_version = $settings['version'];
		if (
			$settings['use_captcha'] &&
				(
					empty( $settings['credentials'][ $current_version ]['site_key'] ) ||
					empty( $settings['credentials'][ $current_version ]['site_secret'] )
				)
			) {
			$legacy_key      = \get_option( self::OPTIONS_PREFIX . 'site_key', false );
			$legacy_secret   = \get_option( self::OPTIONS_PREFIX . 'site_secret', false );

			if ( ! empty( $legacy_key ) ) {
				$settings['credentials'][ $current_version ]['site_key'] = $legacy_key;
			}
			if ( ! empty( $legacy_secret ) ) {
				$settings['credentials'][ $current_version ]['site_secret'] = $legacy_secret;
			}

			if ( empty( $legacy_key ) || empty( $legacy_secret ) ) {
				// No legacy settings found. Nothing to migrate. Return the current settings.
				// Do not delete cache as it could hurt performance.
				return $settings;
			}

			// Avoid notoptions cache issue.
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$updated = \update_option( self::OPTIONS_PREFIX . 'credentials', $settings['credentials'] );
			if ( $updated ) {
				\delete_option( self::OPTIONS_PREFIX . 'site_key' );
				\delete_option( self::OPTIONS_PREFIX . 'site_secret' );
			}
		}

		return $settings;
	}

	/**
	 * Get the value for a given setting key.
	 *
	 * @param string $key Setting key.
	 *
	 * @return mixed Setting value.
	 */
	public static function get_setting( $key ) {
		$config = self::get_settings_config();
		if ( ! isset( $config[ $key ] ) ) {
			return null;
		}
		$value = \get_option( self::OPTIONS_PREFIX . $key, $config[ $key ] );

		// Use default value type for casting bool option value.
		if ( is_bool( $config[ $key ] ) ) {
			$value = (bool) $value;
		} elseif ( empty( $value ) ) {
			// If the stored value is empty, use the default value.
			$value = $config[ $key ];
		}

		return $value;
	}

	/**
	 * Get the reCAPTCHA site key.
	 */
	public static function get_site_key() {
		$version     = self::get_setting( 'version' );
		$credentials = self::get_setting( 'credentials' );
		return $credentials[ $version ]['site_key'] ?? '';
	}

	/**
	 * Get the reCAPTCHA site secret.
	 */
	public static function get_site_secret() {
		$version     = self::get_setting( 'version' );
		$credentials = self::get_setting( 'credentials' );
		return $credentials[ $version ]['site_secret'] ?? '';
	}

	/**
	 * Update settings values.
	 *
	 * @param mixed[] $settings Setting values to update, keyed by option name.
	 *
	 * @return mixed[] Updated settings, or WP_Error.
	 */
	public static function update_settings( $settings ) {
		// Avoid notoptions cache issue.
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		foreach ( $settings as $key => $value ) {
			if ( in_array( $key, array_keys( self::get_settings_config() ), true ) ) {
				\update_option( self::OPTIONS_PREFIX . $key, $value );
			}
		}

		return self::get_settings();
	}

	/**
	 * Check whether reCaptcha is enabled and that we have all required settings.
	 *
	 * @param string $version If specified, check whether the given version of reCaptcha is enabled.
	 *
	 * @return boolean True if we can use reCaptcha to secure checkout requests.
	 */
	public static function can_use_captcha( $version = null ) {
		$settings = self::get_settings();
		if ( empty( $settings['use_captcha'] ) ) {
			return false;
		}

		if (
			$version &&
			(
				( 'v3' === $version && $version !== $settings['version'] ) ||
				( 'v2' === $version && $version !== substr( $settings['version'], 0, 2 ) )
			)
		) {
			return false;
		}

		if ( empty( self::get_site_key() ) || empty( self::get_site_secret() ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Render reCAPTCHA disclaimer text.
	 */
	public static function get_terms_text() {
		return sprintf(
			/* translators: 1: Privacy Policy URL, 2: Terms of Service URL. */
			__( 'This site is protected by reCAPTCHA and the Google <a href="%1$s" rel="noopener noreferrer" target="_blank">Privacy Policy</a> and <a href="%2$s" rel="external" target="_blank">Terms of Service</a> apply.', 'newspack-plugin' ),
			'https://policies.google.com/privacy',
			'https://policies.google.com/terms'
		);
	}

	/**
	 * Verify a REST API request using reCAPTCHA.
	 * Should work for all versions of reCAPTCHA.
	 *
	 * @param string|null $token The token to verify. Null reads it from the submitted form.
	 *
	 * @return boolean|WP_Error True if the request passes the CAPTCHA test, or WP_Error.
	 */
	public static function verify_captcha( $token = null ) {
		if ( ! self::can_use_captcha() ) {
			return true;
		}

		$version = self::get_setting( 'version' );
		$generic_error = 'v3' === $version ? __( 'Could not complete this request. Please try again later.', 'newspack-plugin' ) : __( 'Please complete the challenge to continue.', 'newspack-plugin' );
		if ( null === $token ) {
			$token = isset( $_POST['g-recaptcha-response'] ) ? sanitize_text_field( wp_unslash( $_POST['g-recaptcha-response'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		// No token usually means Google's script never ran in the reader's browser, held back by a
		// cookie consent tool or a content blocker (NPPM-4091), or that the form went out before a
		// token arrived. The message covers both: a retry fixes the second, and only allowing
		// reCAPTCHA fixes the first.
		if ( empty( $token ) ) {
			return new \WP_Error(
				'newspack_recaptcha_invalid_token',
				__( "We couldn't complete the reCAPTCHA check. Please try again. If you haven't accepted cookies or you use a content blocker, allow reCAPTCHA first.", 'newspack-plugin' )
			);
		}

		$captcha_verify = \wp_safe_remote_post(
			\add_query_arg(
				[
					'secret'   => rawurlencode( self::get_site_secret() ),
					'response' => rawurlencode( $token ),
				],
				'https://www.google.com/recaptcha/api/siteverify'
			)
		);

		// If the reCaptcha verification request fails.
		if ( \is_wp_error( $captcha_verify ) ) {
			// Log the error for debugging purposes.
			Logger::newspack_log(
				'newspack_recaptcha_verify',
				'reCAPTCHA verification error',
				[
					'type' => 'debug',
					'data' => [
						'error'   => $captcha_verify->get_error_message(),
						'version' => $version,
					],
				],
				'error'
			);
			return $captcha_verify;
		}

		$captcha_verify  = json_decode( $captcha_verify['body'], true );
		$data            = $captcha_verify;
		$data['version'] = $version;

		// Log the verification response for debugging purposes.
		Logger::newspack_log(
			'newspack_recaptcha_verify',
			'reCAPTCHA verification response',
			[
				'type' => 'debug',
				'data' => $data,
			],
			'debug'
		);

		// If the reCaptcha verification request succeeds, but with error.
		if ( ! boolval( $captcha_verify['success'] ) ) {
			$error = isset( $captcha_verify['error-codes'] ) ? reset( $captcha_verify['error-codes'] ) : $generic_error;
			return new \WP_Error(
				'newspack_recaptcha_error',
				// Translators: error message for reCaptcha.
				sprintf( __( 'Error: %s', 'newspack-plugin' ), $error )
			);
		}

		// If the reCAPTCHA verification score is below our threshold for valid user input (v3 only).
		if (
			'v3' === $version &&
			isset( $captcha_verify['score'] ) &&
			floatval( self::get_setting( 'threshold' ) ) > floatval( $captcha_verify['score'] )
		) {
			return new \WP_Error(
				'newspack_recaptcha_failure',
				$generic_error
			);
		}

		return true;
	}

	/**
	 * Render a container for the reCAPTCHA v2 checkbox widget.
	 */
	public static function render_recaptcha_v2_container() {
		if ( ! self::can_use_captcha( 'v2' ) || ( method_exists( 'Newspack_Blocks\Modal_Checkout', 'is_modal_checkout' ) && \Newspack_Blocks\Modal_Checkout::is_modal_checkout() ) ) {
			return;
		}
		?>
		<div id="<?php echo \esc_attr( 'newspack-recaptcha-' . uniqid() ); ?>" class="grecaptcha-container"></div>
		<?php
	}

	/**
	 * Add reCAPTCHA v2 to Woo checkout.
	 */
	public static function add_recaptcha_v2_to_checkout() {
		self::render_recaptcha_v2_container();
	}

	/**
	 * Add reCAPTCHA v3 to Woo checkout.
	 */
	public static function add_recaptcha_v3_to_checkout() {
		if ( ! self::can_use_captcha( 'v3' ) || ( method_exists( 'Newspack_Blocks\Modal_Checkout', 'is_modal_checkout' ) && \Newspack_Blocks\Modal_Checkout::is_modal_checkout() ) ) {
			return;
		}
		$site_key = self::get_site_key();
		?>
		<script src="<?php echo \esc_url( self::get_script_url() ); ?>"></script>
		<script>
			grecaptcha.ready( function() {
				var field;
				function refreshToken() {
					grecaptcha.execute(
						'<?php echo \esc_attr( $site_key ); ?>',
						{ action: 'checkout' }
					).then( function( token ) {
						if ( field ) {
							field.value = token;
						}
					} );
				}
				setInterval( refreshToken, 30000 );
				( function( $ ) {
					if ( ! $ ) { return; }
					$( document ).on( 'updated_checkout', refreshToken );
					$( document.body ).on( 'checkout_error', refreshToken );
				} )( jQuery );
				grecaptcha.execute(
					'<?php echo \esc_attr( $site_key ); ?>',
					{ action: 'checkout' }
				).then( function( token ) {
					field       = document.createElement('input');
					field.type  = 'hidden';
					field.name  = 'g-recaptcha-response';
					field.value = token;
					var form = document.querySelector('form.checkout');
					if ( form ) {
						form.appendChild( field );
					}
				} );
			} );
		</script>
		<?php
	}

	/**
	 * Clone the Place Order button so we can attach the reCAPTCHA widget to it without triggering other third-party extensions' event listeners.
	 *
	 * @param string $html The button html.
	 *
	 * @return string The modified button html.
	 */
	public static function order_button_html( $html ) {
		if ( self::can_use_captcha( 'v2' ) ) {
			$cloned_button    = preg_replace( '/type="submit"/', 'type="button"', $html );
			$cloned_button    = preg_replace( '/id="place_order"/', '', $html );
			$cloned_button    = preg_replace( '/name=".*?"/', 'id="place_order_clone"', $html );
			$html = $cloned_button . $html;
		}

		return $html;
	}

	/**
	 * Whether reCAPTCHA should be verified on checkout.
	 *
	 * @param string|null $url URL the filter is given. Defaults to the current request's.
	 *
	 * @return bool
	 */
	public static function should_verify_checkout( $url = null ) {
		if ( null === $url ) {
			$url = \home_url( \add_query_arg( null, null ) );
		}
		return apply_filters( 'newspack_recaptcha_verify_captcha', self::can_use_captcha(), $url, 'checkout' );
	}

	/**
	 * The checkout page's URL, for a checkout whose request URL is not that page: the
	 * Checkout block posts to the Store API, so a filter that exempts a checkout by its
	 * URL would otherwise see a different one when the script loads and when the order
	 * is placed.
	 *
	 * @return string|null Null when WooCommerce can't say.
	 */
	public static function get_checkout_url() {
		return function_exists( 'wc_get_checkout_url' ) ? \wc_get_checkout_url() : null;
	}

	/**
	 * Verify reCAPTCHA on checkout submission.
	 */
	public static function verify_recaptcha_on_checkout() {
		if ( ! self::should_verify_checkout() ) {
			return;
		}
		$check = self::verify_captcha();
		if ( \is_wp_error( $check ) ) {
			WooCommerce_Connection::add_wc_notice( $check->get_error_message(), 'error' );
		}
	}

	/**
	 * Verify reCAPTCHA when adding new payment method in My Account.
	 *
	 * @param bool $is_valid Whether the form is valid.
	 *
	 * @rturn bool
	 */
	public static function verify_recaptcha_on_add_payment_method( $is_valid ) {
		$url                   = \home_url( \add_query_arg( null, null ) );
		$should_verify_captcha = apply_filters( 'newspack_recaptcha_verify_captcha', self::can_use_captcha(), $url, 'add_payment_method' );
		if ( ! $should_verify_captcha ) {
			return $is_valid;
		}
		$check = self::verify_captcha();
		if ( \is_wp_error( $check ) ) {
			WooCommerce_Connection::add_wc_notice( $check->get_error_message(), 'error' );
			return false;
		}
		return $is_valid;
	}

	/**
	 * Require reCAPTCHA on WordPress's own registration form.
	 *
	 * The form has no bot protection of its own and emails every account it
	 * creates, so bot sign-ups send mail to addresses that bounce. Hooked on
	 * `login_form_register`, which fires only for wp-login.php?action=register:
	 * the login and lost-password screens stay as they are, and code that calls
	 * register_new_user() without this form is not refused.
	 */
	public static function protect_wp_registration_form() {
		if ( ! self::can_use_captcha() ) {
			return;
		}
		\add_action( 'login_enqueue_scripts', [ __CLASS__, 'enqueue_wp_registration_scripts' ] );
		\add_action( 'register_form', [ __CLASS__, 'render_wp_registration_fields' ] );
		\add_filter( 'registration_errors', [ __CLASS__, 'verify_wp_registration' ] );
	}

	/**
	 * Load the reCAPTCHA client on the registration screen.
	 *
	 * The login screens load none of what the client relies on elsewhere. If the
	 * client doesn't run, nobody gets a token and every person is refused.
	 */
	public static function enqueue_wp_registration_scripts() {
		// The client's bundle can wait on the plugin's shared webpack chunk before it runs.
		// The chunk's stylesheet styles nothing on this screen.
		Newspack::load_common_assets();
		\wp_dequeue_style( 'newspack-commons' );
		self::register_scripts();
		// The client calls jQuery without checking for it; without it the v2 client throws before it attaches to the form.
		\wp_enqueue_script( 'jquery' );
	}

	/**
	 * Mark the registration form for the reCAPTCHA client and show Google's notice.
	 *
	 * Runs inside #registerform. The client attaches to forms with a
	 * data-newspack-recaptcha attribute, whose value is the v3 action name, and
	 * core offers no way to add one to its form tag. The client's stylesheet hides
	 * Google's badge, which Google allows only when this notice is shown instead.
	 */
	public static function render_wp_registration_fields() {
		\wp_print_inline_script_tag( "document.currentScript.closest( 'form' ).setAttribute( 'data-newspack-recaptcha', 'wp_register' );" );
		?>
		<p class="newspack-recaptcha-terms"><?php echo \wp_kses_post( self::get_terms_text() ); ?></p>
		<?php
	}

	/**
	 * Refuse a registration from WordPress's form without a valid reCAPTCHA response.
	 *
	 * `registration_errors` runs before register_new_user() creates the account
	 * or sends its email, so a refusal here leaves neither behind.
	 *
	 * @param \WP_Error $errors Errors WordPress and other plugins found in the submission.
	 *
	 * @return \WP_Error The same errors, plus the reCAPTCHA error if verification failed.
	 */
	public static function verify_wp_registration( $errors ) {
		$url                   = \home_url( \add_query_arg( null, null ) );
		$should_verify_captcha = apply_filters( 'newspack_recaptcha_verify_captcha', self::can_use_captcha(), $url, 'wp_register' );
		if ( ! $should_verify_captcha ) {
			return $errors;
		}
		$check = self::verify_captcha();
		if ( \is_wp_error( $check ) ) {
			$errors->add( $check->get_error_code(), $check->get_error_message() );
		}
		return $errors;
	}

	/**
	 * Mark WooCommerce's registration form for the reCAPTCHA client and show Google's notice.
	 *
	 * Runs inside the form. The client attaches to forms with a
	 * data-newspack-recaptcha attribute, whose value is the v3 action name.
	 * WooCommerce's own form tag has a hook for attributes, but the copy that
	 * Teams for WooCommerce Memberships shows on its join-team page does not;
	 * both fire this action. The client's stylesheet hides Google's badge, which
	 * Google allows only when this notice is shown instead.
	 *
	 * On v3 the client fetches a token only once the form has been on screen
	 * briefly, so a reader who submits sooner would be refused. The form holds
	 * such a submission while it asks Google for a token, then sends it once,
	 * through the same button so WooCommerce still sees `register`; clicks made
	 * during the hold wait with it. If Google returns no token, or none arrives
	 * within five seconds, it sends the form anyway, and the server refuses it.
	 * Tokens expire after two minutes and the client refreshes only the field it
	 * created, so when the hold adds the field itself it refreshes that token
	 * every 30 seconds too. A form whose resend is stopped, by validation or by
	 * a script that sends it later, then still goes out with a live token.
	 * Remove this hold once the client holds early v3 submissions itself
	 * (NPPM-3947), or both would send the form.
	 *
	 * v2 is left to the client, which holds a submission until the challenge
	 * passes, but only once its widget has rendered; a submission made before
	 * then is refused.
	 */
	public static function render_woocommerce_registration_fields() {
		if ( ! self::can_use_captcha() ) {
			return;
		}
		\wp_print_inline_script_tag( "document.currentScript.closest( 'form' ).setAttribute( 'data-newspack-recaptcha', 'woocommerce_register' );" );
		if ( self::can_use_captcha( 'v3' ) ) {
			$hold_script = <<<'JS'
( function ( form, siteKey ) {
	var pending = false;
	var replaying = false;
	form.addEventListener( 'submit', function ( event ) {
		if ( replaying ) {
			return;
		}
		if ( pending ) {
			event.preventDefault();
			return;
		}
		var field = form.querySelector( 'input[name="g-recaptcha-response"]' );
		if ( field && field.value ) {
			return;
		}
		event.preventDefault();
		pending = true;
		var done = false;
		var submitter = event.submitter || form.querySelector( '[type="submit"][name="register"]' );
		var release = function ( token ) {
			if ( done ) {
				return;
			}
			done = true;
			pending = false;
			if ( token ) {
				field = form.querySelector( 'input[name="g-recaptcha-response"]' );
				if ( ! field ) {
					field = document.createElement( 'input' );
					field.type = 'hidden';
					field.name = 'g-recaptcha-response';
					form.appendChild( field );
					var added = field;
					setInterval( function () {
						window.grecaptcha.execute( siteKey, { action: 'woocommerce_register' } ).then( function ( fresh ) {
							added.value = fresh;
						}, function () {} );
					}, 30000 );
				}
				field.value = token;
			}
			replaying = true;
			try {
				form.requestSubmit( submitter );
			} finally {
				replaying = false;
			}
		};
		setTimeout( release, 5000 );
		( function ask() {
			if ( done ) {
				return;
			}
			if ( ! window.grecaptcha || ! window.grecaptcha.ready ) {
				setTimeout( ask, 100 );
				return;
			}
			window.grecaptcha.ready( function () {
				if ( done ) {
					return;
				}
				window.grecaptcha.execute( siteKey, { action: 'woocommerce_register' } ).then( release, function () {
					release();
				} );
			} );
		} )();
	} );
} )( document.currentScript.closest( 'form' ), %s );
JS;
			\wp_print_inline_script_tag( sprintf( $hold_script, \wp_json_encode( self::get_site_key() ) ) );
		}
		?>
		<p class="newspack-recaptcha-terms"><?php echo \wp_kses_post( self::get_terms_text() ); ?></p>
		<?php
	}

	/**
	 * Refuse a My Account registration without a valid reCAPTCHA response.
	 *
	 * WooCommerce's handler creates an account for any submission that carries
	 * the form's nonce, whatever the "registration open" setting and Reader
	 * Activation say, so every submission is checked while reCAPTCHA is on. The
	 * handler applies this filter before it creates the account or sends its
	 * email. Newspack's own sign-up and checkout create customers through
	 * wc_create_new_customer(), which doesn't apply it, so they keep their own
	 * checks.
	 *
	 * @param \WP_Error $errors Errors WooCommerce and other plugins found in the submission.
	 *
	 * @return \WP_Error The same errors, plus the reCAPTCHA error if verification failed.
	 */
	public static function verify_woocommerce_registration( $errors ) {
		$url                   = \home_url( \add_query_arg( null, null ) );
		$should_verify_captcha = apply_filters( 'newspack_recaptcha_verify_captcha', self::can_use_captcha(), $url, 'woocommerce_register' );
		if ( ! $should_verify_captcha ) {
			return $errors;
		}
		$check = self::verify_captcha();
		if ( \is_wp_error( $check ) ) {
			$errors->add( $check->get_error_code(), $check->get_error_message() );
		}
		return $errors;
	}
}

Recaptcha::init();
