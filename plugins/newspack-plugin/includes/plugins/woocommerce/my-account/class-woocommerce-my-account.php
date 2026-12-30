<?php
/**
 * Newspack customizations of WooCommerce's My Account features.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Reader_Activation\Contact_Sync;

defined( 'ABSPATH' ) || exit;

/**
 * This class handles functional customizations. UI customizations are handled in My_Account_UI classes.
 */
class WooCommerce_My_Account {
	const RESET_PASSWORD_URL_PARAM         = 'reset-password';
	const DELETE_ACCOUNT_URL_PARAM         = 'delete-account';
	const DELETE_ACCOUNT_FORM              = 'delete-account-form';
	const DELETE_ACCOUNT_COOKIE            = 'newspack_delete_account';
	const DELETE_ACCOUNT_COOKIE_EXPIRY     = 30 * MINUTE_IN_SECONDS;
	const DELETE_ACCOUNT_SIGN_IN_PARAM     = 'delete-account-sign-in';
	const SEND_MAGIC_LINK_PARAM            = 'magic-link';
	const AFTER_ACCOUNT_DELETION_PARAM     = 'account-deleted';
	const CANCEL_EMAIL_CHANGE_PARAM        = 'cancel-email-change';
	const VERIFY_EMAIL_CHANGE_PARAM        = 'verify-email-change';
	const PENDING_EMAIL_CHANGE_META        = 'newspack_pending_email_change';
	const PENDING_EMAIL_CHANGE_TOKENS_META = 'newspack_pending_email_change_tokens';
	const EMAIL_CHANGE_TOKEN_EXPIRY        = DAY_IN_SECONDS;
	const ALLOWED_PARAMS                   = [
		self::RESET_PASSWORD_URL_PARAM,
		self::DELETE_ACCOUNT_URL_PARAM,
		self::SEND_MAGIC_LINK_PARAM,
		self::AFTER_ACCOUNT_DELETION_PARAM,
		self::CANCEL_EMAIL_CHANGE_PARAM,
		self::VERIFY_EMAIL_CHANGE_PARAM,
	];

	/**
	 * Memoized nonce for account deletion.
	 *
	 * @var string
	 */
	private static $delete_account_nonce;

	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init() {
		\add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		\add_filter( 'newspack_ads_should_show_ads', [ __CLASS__, 'suppress_ads' ] ); // Suppress ads on My Account pages.
		\add_filter( 'newspack_popups_assess_has_disabled_popups', [ __CLASS__, 'suppress_popups' ] ); // Suppress popups on My Account pages.
		\add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'my_account_menu_items' ], 1000 );
		\add_filter( 'woocommerce_endpoint_edit-account_title', [ __CLASS__, 'edit_account_title' ] );
		\add_filter( 'woocommerce_default_address_fields', [ __CLASS__, 'required_address_fields' ] );
		\add_filter( 'woocommerce_billing_fields', [ __CLASS__, 'required_address_fields' ] );
		\add_filter( 'woocommerce_get_checkout_url', [ __CLASS__, 'get_checkout_url' ] );
		\add_filter( 'woocommerce_get_checkout_payment_url', [ __CLASS__, 'get_checkout_url' ] );
		\add_filter( 'wc_stripe_update_subs_payment_method_card_statuses', [ __CLASS__, 'update_payment_methods_for_all_subs' ] );
		\add_filter( 'wc_subscriptions_allow_subscription_token_deletion', [ __CLASS__, 'allow_braintree_token_deletion' ], 10, 2 );
		\add_filter( 'woocommerce_payment_methods_list_item', [ __CLASS__, 'remove_braintree_edit_actions' ], 20, 2 );
		\add_filter( 'woocommerce_order_button_text', [ __CLASS__, 'change_payment_method_button_text' ], 25 );

		// Newspack's My Account.
		if ( self::is_newspack_account_active() ) {
			\add_action( 'template_redirect', [ __CLASS__, 'handle_messages' ] );
			\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
			\add_action( 'template_redirect', [ __CLASS__, 'handle_password_reset_request' ] );
			\add_action( 'template_redirect', [ __CLASS__, 'handle_delete_account' ] );
			\add_action( 'template_redirect', [ __CLASS__, 'add_delete_account_sign_in_notice' ] );
			\add_action( 'template_redirect', [ __CLASS__, 'redirect_to_account_details' ] );
			// Before WooCommerce saves the form at the default priority, whichever plugin loads first.
			\add_action( 'template_redirect', [ __CLASS__, 'edit_account_prevent_email_update' ], 5 );
			\add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'rest_prevent_email_update' ], 10, 3 );
			\add_action( 'woocommerce_save_account_details', [ __CLASS__, 'handle_email_change_request' ] );
			\add_action( 'template_redirect', [ __CLASS__, 'handle_cancel_email_change' ] );
			\add_action( 'template_redirect', [ __CLASS__, 'handle_verify_email_change' ] );
			\add_action( 'init', [ __CLASS__, 'restrict_account_content' ], 100 );
			\add_filter( 'woocommerce_save_account_details_required_fields', [ __CLASS__, 'remove_required_fields' ] );
			\add_filter( 'woocommerce_add_success', [ __CLASS__, 'filter_account_saved_notice' ] );
			\add_action( 'template_redirect', [ __CLASS__, 'verify_saved_account_details' ] );
			\add_action( 'logout_redirect', [ __CLASS__, 'redirect_to_home_after_logout' ] );
			\add_action( 'woocommerce_account_subscriptions_endpoint', [ __CLASS__, 'append_membership_table' ], 11 );
			\add_filter( 'wcs_my_account_redirect_to_single_subscription', [ __CLASS__, 'redirect_to_single_subscription' ] );
			\add_filter( 'wc_memberships_members_area_my-memberships_actions', [ __CLASS__, 'hide_cancel_button_from_memberships_table' ] );
			\add_filter( 'wc_memberships_my_memberships_column_names', [ __CLASS__, 'remove_next_bill_on' ], 21 );
			\add_action( 'profile_update', [ __CLASS__, 'handle_admin_email_change_request' ], 10, 3 );
			\add_action( 'init', [ __CLASS__, 'load_ui' ] );

			if ( Reader_Activation::is_enabled() ) {
				\add_action( 'template_redirect', [ __CLASS__, 'handle_magic_link_request' ] );
				\add_filter( 'send_email_change_email', '__return_false' );
			} else {
				// Reader Activation keeps this flag up to date when it is on. A stale one would let a
				// signed-in session change the password without the current one.
				\add_action( 'password_reset', [ Reader_Activation::class, 'set_reader_has_password' ] );
				\add_action( 'profile_update', [ Reader_Activation::class, 'maybe_set_reader_has_password' ], 10, 3 );
			}
		}
	}

	/**
	 * Whether readers get Newspack's My Account: with Audience Management on, and always on
	 * the Newspack Block Theme when WooCommerce is active.
	 *
	 * Only for what belongs to My Account. Signing in, email verification, access rules and
	 * groups need Audience Management itself.
	 *
	 * @return bool
	 */
	public static function is_newspack_account_active(): bool {
		if ( Reader_Activation::is_enabled() ) {
			return true;
		}
		// WooCommerce may load after this plugin, so until all plugins have loaded the theme decides.
		return Block_Theme_Guard::is_block_theme_active() && ( class_exists( 'WooCommerce' ) || ! \did_action( 'plugins_loaded' ) );
	}

	/**
	 * Switch on the Newspack My Account UI for the version in use. The v1 classes don't
	 * hook themselves when their files load, because other classes use their helpers with
	 * the UI off.
	 */
	public static function load_ui(): void {
		if ( ! self::is_newspack_account_active() ) {
			return;
		}
		if ( version_compare( self::get_version(), '1.0.0', '<' ) ) {
			include_once __DIR__ . '/class-my-account-ui-v0.php';
			return;
		}
		My_Account_UI_V1::init();
		My_Account_UI_V1_Passwords::init();
	}

	/**
	 * Decide which version of the Newspack My Account UI to use.
	 * 0.0.0 is the default version (core WooCommerce My Account).
	 * 1.0.0 and above are Newspack's custom My Account UI.
	 * The Newspack Block Theme always uses the custom UI: neither the constant nor the
	 * filter below applies to it.
	 *
	 * @return string The version number.
	 */
	public static function get_version() {
		if ( Block_Theme_Guard::is_block_theme_active() ) {
			return '1.0.0';
		}

		/**
		 * Sets which version of the Newspack My Account UI to use.
		 * '0.0.0' uses core WooCommerce My Account.
		 * '1.0.0' and above use Newspack's custom My Account UI.
		 *
		 * @constant NEWSPACK_MY_ACCOUNT_VERSION
		 * @type     string
		 * @default  '1.0.0' (Newspack custom My Account)
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_MY_ACCOUNT_VERSION', '1.0.0' );
		 */
		$version = defined( 'NEWSPACK_MY_ACCOUNT_VERSION' ) ? NEWSPACK_MY_ACCOUNT_VERSION : '1.0.0'; // Increment this version number to default to a newer My Account version.

		/**
		 * Filters the version number of the Newspack My Account UI.
		 *
		 * @param string $version The version number.
		 */
		return apply_filters( 'newspack_my_account_version', $version );
	}

	/**
	 * Whether My Account uses the Newspack UI v1, rather than WooCommerce's own pages
	 * or the UI v0.
	 *
	 * @return bool
	 */
	public static function is_ui_v1_active(): bool {
		return self::is_newspack_account_active() && version_compare( self::get_version(), '1.0.0', '>=' );
	}

	/**
	 * Register routes.
	 */
	public static function register_routes() {
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/check-rate',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_check_rate_limit' ],
				'permission_callback' => '__return_true',
			]
		);
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/delete-account',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'api_request_delete_account' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Show the flash notice the request points at.
	 */
	public static function handle_messages() {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		$notice = My_Account_Flash_Notice::get_current();
		if ( $notice ) {
			\wc_add_notice( \esc_html( $notice['message'] ), $notice['type'] );
		}
	}

	/**
	 * Suppress ads on My Account pages.
	 *
	 * @param bool $should_show_ads Whether ads should be shown.
	 * @return bool Whether ads should be shown.
	 */
	public static function suppress_ads( $should_show_ads ) {
		if ( function_exists( 'is_account_page' ) && \is_account_page() ) {
			return false;
		}
		return $should_show_ads;
	}

	/**
	 * Suppress Newspack Campaigns prompts on My Account pages.
	 *
	 * @param bool $should_suppress True if prompts should be suppressed, false otherwise.
	 * @return bool Whether prompts should be suppressed.
	 */
	public static function suppress_popups( $should_suppress ) {
		if ( function_exists( 'is_account_page' ) && \is_account_page() ) {
			return true;
		}
		return $should_suppress;
	}

	/**
	 * Whether it's a payment method change page.
	 *
	 * @return bool
	 */
	protected static function is_payment_method_change_page() {
		return isset( $_GET['my_account_checkout'] ) && isset( $_GET['change_payment_method'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Whether it's the standard "Switch Subscription" page.
	 *
	 * @return bool
	 */
	protected static function is_switch_subscription_checkout_page() {
		return (
			function_exists( 'is_checkout' )
			&& is_checkout()
			&& ! self::is_payment_method_change_page() // The payment method change page is also a checkout page.
			&& function_exists( 'wcs_cart_contains_switches' )
			&& wcs_cart_contains_switches()
		);
	}

	/**
	 * Get cart switch subscriptions summary.
	 *
	 * @return array
	 */
	protected static function get_cart_switch_subscriptions_summary() {
		if ( ! function_exists( 'wcs_cart_contains_switches' ) ) {
			return [];
		}
		$switches = wcs_cart_contains_switches();
		if ( empty( $switches ) ) {
			return [];
		}
		$switches = array_values( $switches );
		return [
			'subscription_id'        => array_map(
				function( $switch ) {
					return $switch['subscription_id'];
				},
				$switches
			),
			'upgraded_or_downgraded' => array_map(
				function( $switch ) {
					return $switch['upgraded_or_downgraded'];
				},
				$switches
			),
		];
	}

	/**
	 * Whether it's a reorder checkout page.
	 *
	 * @return bool
	 */
	protected static function is_reorder_checkout_page() {
		return (
			function_exists( 'is_checkout' )
			&& is_checkout()
			&& self::cart_contains_reorders()
		);
	}

	/**
	 * Get cart reorder items.
	 *
	 * @return array
	 */
	protected static function get_cart_reorder_items() {
		$cart = \WC()->cart;
		if ( ! $cart ) {
			return [];
		}
		return array_filter(
			$cart->get_cart(),
			function( $item ) {
				return isset( $item['newspack_order_again'] ) && $item['newspack_order_again'];
			}
		);
	}

	/**
	 * Whether the cart contains reorders.
	 *
	 * @return bool
	 */
	protected static function cart_contains_reorders() {
		return ! empty( self::get_cart_reorder_items() );
	}

	/**
	 * Get cart reorder summary.
	 *
	 * @return array
	 */
	protected static function get_cart_reorder_summary() {
		$items = array_values( self::get_cart_reorder_items() );
		if ( empty( $items ) ) {
			return [];
		}
		$early_renewal = function_exists( 'wcs_cart_contains_early_renewal' ) ? wcs_cart_contains_early_renewal() : false;
		$summary       = [
			'order_id'      => $items[0]['newspack_order_again_order_id'],
			'early_renewal' => $early_renewal ? $early_renewal['subscription_renewal'] : false,
			'product_id'    => array_map(
				function( $item ) {
					return $item['product_id'];
				},
				$items
			),
		];
		return $summary;
	}

	/**
	 * Enqueue front-end scripts.
	 */
	public static function enqueue_scripts() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		if (
			( function_exists( 'is_account_page' ) && is_account_page() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() )
			|| self::is_payment_method_change_page()
			|| self::is_switch_subscription_checkout_page()
			|| self::is_reorder_checkout_page()
		) {
			\wp_enqueue_script(
				'newspack-my-account',
				\Newspack\Newspack::plugin_url() . '/dist/my-account.js',
				[],
				\Newspack\Newspack::asset_version( 'my-account' ),
				[
					'in_footer' => true,
					'strategy'  => 'defer',
				]
			);
			\wp_localize_script(
				'newspack-my-account',
				'newspack_my_account',
				[
					'labels'                               => [
						'cancel_subscription_message' => __( 'Are you sure you want to cancel this subscription?', 'newspack-plugin' ),
						'generic_error'               => __( 'We couldn\'t add your payment method. Try again.', 'newspack-plugin' ),
					],
					'rest_url'                             => get_rest_url(),
					'should_rate_limit'                    => WooCommerce_Connection::rate_limiting_enabled(),
					'nonce'                                => wp_create_nonce( 'wp_rest' ),
					'is_switch_subscription_checkout_page' => self::is_switch_subscription_checkout_page(),
					'is_reorder_checkout_page'             => self::is_reorder_checkout_page(),
					'cart_reorder_summary'                 => self::get_cart_reorder_summary(),
					'cart_switch_subscriptions_summary'    => self::get_cart_switch_subscriptions_summary(),
				]
			);
			\Newspack_Blocks\Modal_Checkout::enqueue_modal();
		}
	}

	/**
	 * REST API handler for rate limit check.
	 */
	public static function api_check_rate_limit() {
		$is_rate_limited = WooCommerce_Connection::rate_limit_by_user( 'add_payment_method', __( 'Please wait a moment before trying to add a new payment method.', 'newspack-plugin' ), true );
		$response        = [ 'success' => false ];
		if ( ! \is_wp_error( $is_rate_limited ) && ! $is_rate_limited ) {
			$response['success'] = true;
		}
		if ( \is_wp_error( $is_rate_limited ) ) {
			$response['error'] = $is_rate_limited->get_error_message();
		}
		return new \WP_REST_Response( $response );
	}


	/**
	 * Title of the edit-account endpoint, shown in the browser tab, matching the
	 * name the menu gives it.
	 *
	 * @return string
	 */
	public static function edit_account_title() {
		return __( 'Account settings', 'newspack-plugin' );
	}

	/**
	 * Replace WooCommerce's notice for a saved account form with one that names
	 * what the reader saved, as the page's other notices do.
	 *
	 * @param string $message Notice message.
	 *
	 * @return string
	 */
	public static function filter_account_saved_notice( $message ) {
		if ( __( 'Account details changed successfully.', 'woocommerce' ) === $message ) { // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- matches WooCommerce's own string.
			return My_Account::get_save_account_message();
		}
		return $message;
	}

	/**
	 * Filter "My Account" items.
	 *
	 * @param array $items Items.
	 */
	public static function my_account_menu_items( $items ) {
		$default_disabled_items = [];

		// Rename 'Account details' to 'Account settings'.
		if ( isset( $items['edit-account'] ) ) {
			$items['edit-account'] = __( 'Account settings', 'newspack-plugin' );
		}

		// Rename 'Logout' action to 'Log out', for grammatical reasons.
		if ( isset( $items['customer-logout'] ) ) {
			$items['customer-logout'] = __( 'Log out', 'newspack-plugin' );
		}

		if ( self::is_newspack_account_active() ) {
			// If the reader hasn't verified their account, only show options to verify or log out.
			if ( ! self::is_user_verified() ) {
				$minimum_items = [ 'edit-account', 'customer-logout' ];
				foreach ( $items as $key => $label ) {
					if ( ! in_array( $key, $minimum_items, true ) ) {
						unset( $items[ $key ] );
					}
				}
				return $items;
			}

			$default_disabled_items[] = 'members-area';
			if ( My_Account_Overview::is_enabled() ) {
				if ( isset( $items['dashboard'] ) ) {
					$items['dashboard'] = __( 'Overview', 'newspack-plugin' );
				}
			} else {
				$default_disabled_items[] = 'dashboard';
			}
			$customer_id = \get_current_user_id();
			if ( class_exists( 'WC_Customer' ) ) {
				$ignored_fields   = [ 'first_name', 'last_name', 'email' ];
				$customer         = new \WC_Customer( $customer_id );
				$billing_address  = $customer->get_billing();
				$shipping_address = $customer->get_shipping();

				// We only want to show the Addresses menu item if the reader has address info (not first/last name or email).
				foreach ( $ignored_fields as $ignored_field ) {
					unset( $billing_address[ $ignored_field ] );
					unset( $shipping_address[ $ignored_field ] );
				}

				if ( empty( array_filter( $billing_address ) ) && empty( array_filter( $shipping_address ) ) ) {
					$default_disabled_items[] = 'edit-address';
				}

				// Hide Orders and Payment Methods if the reader has no orders and no subscriptions.
				if ( ! $customer->get_is_paying_customer() && ( function_exists( 'wcs_get_users_subscriptions' ) && empty( \wcs_get_users_subscriptions( $customer_id ) ) ) ) {
					$default_disabled_items[] = 'orders';
					$default_disabled_items[] = 'payment-methods';
				}
			}
			if ( function_exists( 'wc_get_customer_available_downloads' ) ) {
				$wc_customer_downloads = \wc_get_customer_available_downloads( $customer_id );
				if ( empty( $wc_customer_downloads ) ) {
					$default_disabled_items[] = 'downloads';
				}
			}
			if ( function_exists( 'wcs_user_has_subscription' ) && ! \wcs_user_has_subscription( $customer_id ) && ! My_Account_One_Time_Access::user_has_entries( $customer_id ) && ! My_Account_Institution_Access::user_has_entries( $customer_id ) ) {
				$default_disabled_items[] = 'subscriptions';
			}

			$disabled_wc_menu_items = \apply_filters( 'newspack_my_account_disabled_pages', $default_disabled_items );
			foreach ( $disabled_wc_menu_items as $key ) {
				if ( isset( $items[ $key ] ) ) {
					unset( $items[ $key ] );
				}
			}

			// Move "Account settings", "Newsletters", and "Subscriptions" to the top of the menu (in that order).
			if ( isset( $items['subscriptions'] ) ) {
				$items = [ 'subscriptions' => $items['subscriptions'] ] + $items;
			}
			if ( isset( $items['newsletters'] ) ) {
				$items = [ 'newsletters' => $items['newsletters'] ] + $items;
			}
			if ( isset( $items['edit-account'] ) ) {
				$items = [ 'edit-account' => $items['edit-account'] ] + $items;
			}
		}

		return $items;
	}

	/**
	 * Handle password reset request.
	 */
	public static function handle_password_reset_request() {
		if ( ! \is_user_logged_in() ) {
			return;
		}

		$nonce = filter_input( INPUT_GET, self::RESET_PASSWORD_URL_PARAM, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! $nonce ) {
			return;
		}

		$is_error = false;
		if ( \wp_verify_nonce( $nonce, self::RESET_PASSWORD_URL_PARAM ) ) {
			$result  = self::send_password_reset_email( \wp_get_current_user() );
			$message = __( 'Check your email for a link to set a new password.', 'newspack-plugin' );
			if ( \is_wp_error( $result ) ) {
				Logger::error( 'Error resetting password: ' . $result->get_error_message() );
				$message  = $result->get_error_message();
				$is_error = true;
			}
		} else {
			$message  = __( 'This link has expired. Try again.', 'newspack-plugin' );
			$is_error = true;
		}

		\wp_safe_redirect(
			\add_query_arg(
				My_Account_Flash_Notice::query_args( $message, $is_error ? 'error' : 'notice' ),
				\remove_query_arg( self::RESET_PASSWORD_URL_PARAM )
			)
		);
		exit;
	}

	/**
	 * Email a signed-in reader a link to set a new password. Without Audience Management
	 * it is WooCommerce's email: WordPress's links to wp-login.php, not to My Account.
	 *
	 * @param \WP_User $user The reader.
	 *
	 * @return true|\WP_Error
	 */
	private static function send_password_reset_email( \WP_User $user ) {
		if ( Reader_Activation::is_enabled() || ! function_exists( 'WC' ) ) {
			return \retrieve_password( $user->user_email );
		}
		$errors = Reader_Activation::rate_limit_lost_password( new \WP_Error(), $user );
		if ( $errors->has_errors() ) {
			return $errors;
		}
		$key = \get_password_reset_key( $user );
		if ( \is_wp_error( $key ) ) {
			return $key;
		}
		WC()->mailer();
		/** This action is documented in WooCommerce's WC_Shortcode_My_Account::retrieve_password(). */
		\do_action( 'woocommerce_reset_password_notification', $user->user_login, $key );
		return true;
	}

	/**
	 * Whether My Account can email a reader the link that confirms an email change or an
	 * account deletion. Those emails need Newspack Newsletters, which Audience Management
	 * already requires.
	 *
	 * @return bool
	 */
	public static function can_email_confirmation_links(): bool {
		return Reader_Activation::is_enabled() || Emails::supports_emails();
	}

	/**
	 * Get delete account nonce.
	 *
	 * @return string
	 */
	public static function get_delete_account_nonce() {
		if ( ! self::$delete_account_nonce ) {
			self::$delete_account_nonce = \wp_create_nonce( self::DELETE_ACCOUNT_URL_PARAM );
		}
		return self::$delete_account_nonce;
	}

	/**
	 * Send email instructions to delete a reader account.
	 *
	 * @param WP_User $user The user of the account being deleted.
	 * @return bool|WP_Error True if sent, false otherwise.
	 */
	public static function send_delete_account_email( $user ) {
		if ( empty( $user->ID ) || ! is_a( $user, 'WP_User' ) ) {
			return new \WP_Error( 'invalid_user', __( 'Invalid user.', 'newspack-plugin' ) );
		}
		$user_id = $user->ID;
		$token   = \wp_generate_password( 43, false, false );

		/**
		 * Fires before the account deletion email is sent.
		 *
		 * @param int $user_id The user ID of the account being deleted.
		 */
		do_action( 'newspack_before_delete_account', $user_id );

		$url = \add_query_arg(
			[
				self::DELETE_ACCOUNT_FORM => 1,
				'token'                   => $token,
			],
			My_Account::get_endpoint_url( My_Account::ENDPOINT_EDIT_ACCOUNT )
		);
		\set_transient( 'np_reader_account_delete_' . $user_id, $token, DAY_IN_SECONDS );

		$sent = Emails::send_email(
			Reader_Activation_Emails::EMAIL_TYPES['DELETE_ACCOUNT'],
			$user->user_email,
			[
				[
					'template' => '*DELETION_LINK*',
					'value'    => $url,
				],
			]
		);
		if ( ! $sent || \is_wp_error( $sent ) ) {
			\delete_transient( 'np_reader_account_delete_' . $user_id );
		}
		return $sent;
	}

	/**
	 * REST API handler for delete account request.
	 *
	 * @param \WP_REST_Request $request The request object.
	 * @return \WP_REST_Response|\WP_Error The response or error.
	 */
	public static function api_request_delete_account( $request ) {
		$request_body = json_decode( $request->get_body(), true );
		$user_id      = $request_body['user_id'] ?? null;
		if ( ! $user_id || (int) $user_id !== \get_current_user_id() ) {
			return new \WP_Error( 'invalid_user_id', __( 'Invalid user ID.', 'newspack-plugin' ) );
		}
		$sent = self::send_delete_account_email( \get_user_by( 'id', $user_id ) );
		if ( \is_wp_error( $sent ) ) {
			return $sent;
		}
		if ( ! $sent ) {
			return new \WP_Error( 'delete_account_email_failed', __( "We couldn't send the email. Try again.", 'newspack-plugin' ) );
		}
		return \rest_ensure_response( true );
	}

	/**
	 * Handle the link in the delete account email.
	 *
	 * The link works in any browser: its token is single-use, belongs to one reader and
	 * expires, so it needs no session. A signed-out visitor keeps the token in a short-lived
	 * cookie while they sign in, and the account is deleted when they reach My Account
	 * signed in as its owner.
	 */
	public static function handle_delete_account(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- the emailed token authorizes the request; signed-out responses send no-cache headers.
		if ( isset( $_GET[ self::DELETE_ACCOUNT_FORM ] ) ) {
			$token = isset( $_GET['token'] ) ? \sanitize_text_field( \wp_unslash( $_GET['token'] ) ) : '';
		} elseif ( isset( $_COOKIE[ self::DELETE_ACCOUNT_COOKIE ] ) && \is_user_logged_in() && My_Account::is_account_page() ) {
			$token = \sanitize_text_field( \wp_unslash( $_COOKIE[ self::DELETE_ACCOUNT_COOKIE ] ) );
		} else {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		if ( ! \is_user_logged_in() ) {
			\nocache_headers();
			if ( ! $token ) {
				self::redirect_without_delete_link();
			}
			self::set_delete_account_cookie( $token );
			\wp_safe_redirect(
				My_Account_Sign_In_Redirect::get_sign_in_url(
					My_Account::get_endpoint_url( My_Account::ENDPOINT_EDIT_ACCOUNT ),
					[ self::DELETE_ACCOUNT_SIGN_IN_PARAM => 1 ]
				)
			);
			exit;
		}

		$user = \wp_get_current_user();
		self::set_delete_account_cookie( '' );
		if ( ! Reader_Activation::is_user_reader( $user ) ) {
			return;
		}

		$transient_token = \get_transient( 'np_reader_account_delete_' . $user->ID );
		if ( ! $token || ! $transient_token || ! hash_equals( (string) $transient_token, $token ) ) {
			self::redirect_without_delete_link( __( "This link has expired or can't be used. Select Delete account to request a new one.", 'newspack-plugin' ) );
		}

		self::delete_account( $user->ID );
	}

	/**
	 * Tell a signed-out reader who opened the account deletion link that signing in
	 * finishes deleting their account. The URL only carries a flag, so a cached copy of
	 * the page says the same to anyone who opens it.
	 */
	public static function add_delete_account_sign_in_notice(): void {
		if ( ! isset( $_GET[ self::DELETE_ACCOUNT_SIGN_IN_PARAM ] ) || \is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			return;
		}
		Newspack_UI::add_notice(
			__( 'Sign in to finish deleting your account.', 'newspack-plugin' ),
			[
				'type'     => 'info',
				'autohide' => false,
			]
		);
	}

	/**
	 * Keep an account deletion token in the browser while the reader signs in, or clear it.
	 *
	 * @param string $token The token, or '' to clear it.
	 */
	private static function set_delete_account_cookie( string $token ): void {
		// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- set only on uncached responses.
		if ( '' === $token ) {
			if ( ! isset( $_COOKIE[ self::DELETE_ACCOUNT_COOKIE ] ) ) {
				return;
			}
			unset( $_COOKIE[ self::DELETE_ACCOUNT_COOKIE ] );
			$expires = time() - YEAR_IN_SECONDS;
		} else {
			$_COOKIE[ self::DELETE_ACCOUNT_COOKIE ] = $token;
			$expires                                = time() + self::DELETE_ACCOUNT_COOKIE_EXPIRY;
		}
		// phpcs:enable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		if ( headers_sent() ) {
			return;
		}
		setcookie( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie -- holds the reader's own deletion token through sign-in, so it must reach the server.
			self::DELETE_ACCOUNT_COOKIE,
			$token,
			[
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => \is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);
	}

	/**
	 * Send the reader back to the page without the deletion link's parameters.
	 *
	 * @param string $notice Optional error notice to show after the redirect.
	 */
	private static function redirect_without_delete_link( string $notice = '' ): void {
		if ( $notice ) {
			if ( \function_exists( 'wc_add_notice' ) && \function_exists( 'WC' ) && WC()->session ) {
				\wc_add_notice( $notice, 'error' );
			} else {
				My_Account::set_notice( $notice, 'error' );
			}
		}
		\wp_safe_redirect( \remove_query_arg( [ self::DELETE_ACCOUNT_FORM, 'token' ] ) );
		exit;
	}

	/**
	 * Delete a reader's account, using up the token that authorized it.
	 *
	 * @param int $user_id The user ID.
	 */
	private static function delete_account( int $user_id ): void {
		/** Make sure `wp_delete_user()` is available. */
		require_once ABSPATH . 'wp-admin/includes/user.php';

		if ( ! \delete_transient( 'np_reader_account_delete_' . $user_id ) ) {
			return;
		}
		\wp_delete_user( $user_id );
		\do_action( 'newspack_after_delete_account', $user_id );
	}

	/**
	 * Handle magic link request.
	 */
	public static function handle_magic_link_request() {
		if ( ! \is_user_logged_in() ) {
			return;
		}
		$nonce = filter_input( INPUT_GET, self::SEND_MAGIC_LINK_PARAM, FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		if ( $nonce ) {
			$is_error = false;
			if ( \wp_verify_nonce( $nonce, self::SEND_MAGIC_LINK_PARAM ) ) {
				$result  = Reader_Activation::send_verification_email( \wp_get_current_user() );
				$message = __( 'Check your email for a link to verify your account.', 'newspack-plugin' );
				if ( \is_wp_error( $result ) ) {
					Logger::error( 'Error sending verification email: ' . $result->get_error_message() );
					$message  = $result->get_error_message();
					$is_error = true;
				}
			} else {
				$message  = __( 'This page has expired. Try again.', 'newspack-plugin' );
				$is_error = true;
			}
			wp_safe_redirect(
				\add_query_arg(
					My_Account_Flash_Notice::query_args( $message, $is_error ? 'error' : 'notice' ),
					\remove_query_arg( self::SEND_MAGIC_LINK_PARAM )
				)
			);
			exit;
		}
	}

	/**
	 * Check if a user is logged in and verified.
	 *
	 * @param int|null $user_id The user to check. Defaults to the current user.
	 *
	 * @return bool
	 */
	public static function is_user_verified( $user_id = null ) {
		// Don't lock access if Reader Activation features aren't enabled.
		if ( ! Reader_Activation::is_enabled() ) {
			return true;
		}
		$user = null === $user_id ? \wp_get_current_user() : \get_userdata( (int) $user_id );
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		// Don't lock access if the user is not a reader.
		if ( ! Reader_Activation::is_user_reader( $user, true ) ) {
			return true;
		}

		return (bool) Reader_Activation::is_reader_verified( $user );
	}

	/**
	 * Whether My Account shows a user only the verification prompt.
	 *
	 * @param int $user_id The user to check.
	 *
	 * @return bool
	 */
	public static function is_account_locked_for_user( int $user_id ): bool {
		/**
		 * Allows unverified readers to access My Account content without
		 * email verification. By default, unverified users see a verification
		 * prompt instead of their account content.
		 *
		 * @constant NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION
		 * @type     bool
		 * @default  Unverified users see verification prompt
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION', true );
		 */
		if ( defined( 'NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION' ) && NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION ) {
			return false;
		}
		return ! self::is_user_verified( $user_id );
	}

	/**
	 * Redirect to "Account settings" if accessing "My Account" directly, unless the
	 * reader opens My Account on the Overview.
	 * Do not redirect if the request is a resubscribe or renewal request, as
	 * these requests do their own redirect to the cart/checkout page.
	 * Do not redirect if this request is a membership cancellation.
	 */
	public static function redirect_to_account_details() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$is_resubscribe_request       = isset( $_REQUEST['resubscribe'] );
		$is_renewal_request           = isset( $_REQUEST['subscription_renewal'] );
		$is_cancel_membership_request = isset( $_REQUEST['cancel_membership'] );
		$is_checkout_request          = isset( $_REQUEST['my_account_checkout'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if (
			\is_user_logged_in() &&
			self::is_newspack_account_active() &&
			function_exists( 'wc_get_page_permalink' ) &&
			! $is_resubscribe_request &&
			! $is_renewal_request &&
			! $is_cancel_membership_request &&
			! $is_checkout_request &&
			! self::is_myaccount_url() &&
			! Sign_In_Page::is_verify_request()
		) {
			global $wp;
			$current_url               = \home_url( $wp->request );
			$my_account_page_permalink = \wc_get_page_permalink( 'myaccount' );
			$logout_url                = \wc_get_account_endpoint_url( 'customer-logout' );
			if ( \trailingslashit( $current_url ) === \trailingslashit( $my_account_page_permalink ) && ! My_Account_Overview::is_shown_to_current_reader() ) {
				$account_details_url = \wc_get_account_endpoint_url( 'edit-account' );
				// Keep `verify` on the redirect, or the sign-in page would ask the reader to verify again.
				if ( Sign_In_Page::is_active() && ! empty( $_GET['verify'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$account_details_url = \add_query_arg( 'verify', \sanitize_key( \wp_unslash( $_GET['verify'] ) ), $account_details_url ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				}
				\wp_safe_redirect( $account_details_url );
				exit;
			}
		}
	}

	/**
	 * Remove WC's required fields.
	 *
	 * @param array $required_fields Required fields.
	 */
	public static function remove_required_fields( $required_fields ) {
		$newspack_required_fields = [
			'account_email'        => __( 'Email address', 'newspack-plugin' ),
			'account_display_name' => __( 'Display name', 'newspack-plugin' ),
		];

		/**
		 * Filters the fields required when editing account details in My Account.
		 *
		 * @param array $newspack_required_fields Required fields, keyed by field name.
		 */
		return \apply_filters( 'newspack_myaccount_required_fields', $newspack_required_fields );
	}

	/**
	 * Intercept account details saved by the reader in My Account.
	 */
	public static function verify_saved_account_details() {
		$action       = filter_input( INPUT_POST, 'action', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$display_name = filter_input( INPUT_POST, 'account_display_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$email        = filter_input( INPUT_POST, 'account_email', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		if ( empty( $action ) || 'save_account_details' !== $action || empty( $display_name ) || empty( $email ) ) {
			return;
		}

		$user_id = \get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}

		$user = \get_user_by( 'id', $user_id );
		if ( ! Reader_Activation::is_user_reader( $user ) || $user->data->user_email !== $email ) {
			return false;
		}

		// If the reader has intentionally saved a display name we consider generic, mark it as such.
		if ( Reader_Activation::is_display_name_derived_from_email( $display_name, $email ) ) {
			\update_user_meta( $user_id, Reader_Activation::READER_SAVED_GENERIC_DISPLAY_NAME, 1 );
		}
	}

	/**
	 * Detect if the current checkout page is coming from a My Account referrer.
	 *
	 * @return bool True if the current checkout page is coming from a My Account referrer, false otherwise.
	 */
	public static function is_from_my_account() {
		// If we're in My Account.
		if ( did_action( 'wp' ) && function_exists( 'is_account_page' ) && \is_account_page() ) {
			return true;
		}

		// If we have an `is_my_account` param in POST or GET.
		$is_my_account_param = rest_sanitize_boolean( $_REQUEST['my_account_checkout'] ?? false ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( $is_my_account_param ) {
			return true;
		}

		// If the referrer URL had a `my_account_checkout` param.
		$referrer = \wp_get_referer();
		if ( $referrer ) {
			$referrer_query = \wp_parse_url( $referrer, PHP_URL_QUERY );
			\wp_parse_str( $referrer_query, $referrer_query_params );
			if ( ! empty( $referrer_query_params['my_account_checkout'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * On My Account pages, append a query param to the checkout URL to indicate the user is coming from My Account.
	 *
	 * @param string $url Checkout URL.
	 *
	 * @return string
	 */
	public static function get_checkout_url( $url ) {
		if ( self::is_from_my_account() ) {
			return \add_query_arg(
				[
					'my_account_checkout' => 1,
				],
				$url
			);
		}
		return $url;
	}

	/**
	 * Ensure that only billing address fields enabled in Reader Revenue settings are required.
	 *
	 * @param array $fields Billing fields.
	 *
	 * @return array Filtered billing fields.
	 */
	public static function get_required_fields( $fields ) {
		$billing_fields = apply_filters( 'newspack_blocks_donate_billing_fields_keys', [] );
		if ( empty( $billing_fields ) ) {
			return $fields;
		}

		foreach ( $fields as $field_name => $field_config ) {
			if (
				! in_array( $field_name, $billing_fields, true ) &&
				! in_array( 'billing_' . $field_name, $billing_fields, true ) &&
				is_array( $field_config )
			) {
				$field_config['required'] = false;
				$fields[ $field_name ] = $field_config;
			}
		}

		// Add a hidden field so we can pass this onto subsequent pages in the Checkout flow.
		if ( ! isset( $fields['my_account_checkout'] ) ) {
			$fields['my_account_checkout'] = [
				'type'    => 'hidden',
				'default' => 1,
			];
		}

		return $fields;
	}

	/**
	 * Ensure that only billing address fields enabled in Reader Revenue settings
	 * are required in My Account edit billing address page.
	 *
	 * @param array $fields Address fields.
	 * @return array Filtered address fields.
	 */
	public static function required_address_fields( $fields ) {
		global $wp;

		if (
			self::is_from_my_account() && // Only when coming from My Account.
			(
				( function_exists( 'is_checkout' ) && is_checkout() ) || // If on the checkout page.
				( isset( $wp->query_vars['edit-address'] ) && 'billing' === $wp->query_vars['edit-address'] ) // If editing billing address.
			)
		) {
			$fields = self::get_required_fields( $fields );
		}

		return $fields;
	}

	/**
	 * Restrict account content for unverified readers.
	 */
	public static function restrict_account_content() {
		if ( \is_user_logged_in() && self::is_account_locked_for_user( \get_current_user_id() ) ) {
			\remove_all_actions( 'woocommerce_account_content' );
			\add_action(
				'woocommerce_account_content',
				function() {
					include __DIR__ . '/templates/verify.php';
				}
			);
		}
	}

	/**
	 * Prevent updating email via Edit Account page.
	 */
	public static function edit_account_prevent_email_update() {
		if (
			empty( $_POST['account_email'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			|| ! \is_user_logged_in()
			|| ! self::is_newspack_account_active()
		) {
			return;
		}
		$_POST['account_email'] = \wp_get_current_user()->user_email;
	}

	/**
	 * Prevent updating email via the core REST users endpoint.
	 *
	 * Core lets any user change their own address through `wp/v2/users/me`,
	 * applied at once with no confirmation. Content gate rules and reader
	 * verification trust the account address, so an unverified change would let
	 * an account claim a mailbox it does not control. Accounts that cannot edit
	 * others' posts change their address through a flow that verifies it
	 * instead: My Account, or the profile screen in the dashboard. That covers
	 * non-readers too, since the email domain rule treats them as verified.
	 * Editors, shop managers and administrators keep the core behavior.
	 *
	 * The guard acts only on the caller's own record and leaves every other
	 * request to core: it runs before the route's permission check, so
	 * answering for another user's record would tell any caller whether a
	 * guessed address belongs to that user.
	 *
	 * This runs before the endpoint callback rather than on `rest_pre_insert_user`
	 * because the users controller's update ignores an error from that filter.
	 *
	 * @param \WP_REST_Response|\WP_HTTP_Response|\WP_Error|mixed $response Result to send to the client.
	 * @param array                                               $handler  Route handler used for the request.
	 * @param \WP_REST_Request                                    $request  Request used to generate the response.
	 *
	 * @return \WP_REST_Response|\WP_HTTP_Response|\WP_Error|mixed The response, or an error if the email or password would change.
	 */
	public static function rest_prevent_email_update( $response, $handler, $request ) {
		if ( ! self::is_newspack_account_active() ) {
			return $response;
		}
		if ( \is_wp_error( $response ) || ( ! isset( $request['email'] ) && ! isset( $request['password'] ) ) ) {
			return $response;
		}
		$callback = $handler['callback'] ?? null;
		if (
			! is_array( $callback )
			|| ! ( $callback[0] instanceof \WP_REST_Users_Controller )
			|| ! in_array( $callback[1], [ 'update_item', 'update_current_item' ], true )
		) {
			return $response;
		}
		$current_user_id = \get_current_user_id();
		$user_id         = 'update_current_item' === $callback[1] ? $current_user_id : (int) $request['id'];
		if ( ! $current_user_id || $user_id !== $current_user_id ) {
			return $response;
		}
		if ( \current_user_can( 'edit_others_posts' ) ) {
			return $response;
		}
		// A signed-in session alone must not set a new password: My Account asks for the
		// current one, or for the reader's own emailed reset link.
		if ( isset( $request['password'] ) ) {
			return new \WP_Error(
				'newspack_rest_password_update_not_allowed',
				__( 'Your password can\'t be changed here.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}
		$user = \get_userdata( $user_id );
		if ( ! $user || $user->user_email === $request['email'] ) {
			return $response;
		}
		return new \WP_Error(
			'newspack_rest_email_update_not_allowed',
			__( 'Your email address can\'t be changed here.', 'newspack-plugin' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * Modify redirect url to home after a reader logs out from My Account.
	 *
	 * @param string $redirect_to The redirect destination URL.
	 *
	 * @return string The filtered destination URL.
	 */
	public static function redirect_to_home_after_logout( $redirect_to ) {
		// Compare without a trailing slash: on the WooCommerce path
		// My_Account::get_endpoint_url() resolves to the dashboard endpoint URL,
		// which can differ from $redirect_to by a trailing slash even though both
		// point at the account page. Normalizing keeps the redirect-home behavior
		// equivalent to the previous wc_get_page_permalink( 'myaccount' ) check.
		$account_url = My_Account::get_endpoint_url();
		if ( $account_url && \untrailingslashit( $account_url ) === \untrailingslashit( $redirect_to ) ) {
			return \get_home_url();
		}

		return $redirect_to;
	}

	/**
	 * Check if a reader has memberships that aren't associated with subscriptions.
	 *
	 * @return array
	 */
	public static function get_memberships_without_subs() {
		if ( function_exists( 'wc_memberships_get_user_active_memberships' ) ) {
			$customer_id              = \get_current_user_id();
			$memberships_info         = \wc_memberships_get_user_active_memberships( $customer_id );
			$memberships_without_subs = [];

			// Create an array of active memberships without active subscriptions.
			if ( function_exists( 'wc_memberships_has_subscription_product_granted_access' ) ) {
				foreach ( $memberships_info as $membership ) {
					if ( ! \wc_memberships_has_subscription_product_granted_access( $membership ) ) {
						$memberships_without_subs[] = $membership;
					}
				}
			}

			return $memberships_without_subs;
		}
	}

	/**
	 * Optionally append a table of active memberships without subscriptions on the My Account Subscriptions tab.
	 */
	public static function append_membership_table() {
		// If this option is not enabled, stop.
		if ( ! Memberships::get_show_on_subscription_tab_setting() ) {
			return;
		}

		$memberships_without_subs = self::get_memberships_without_subs();

		// If there are active memberships without subscriptions, present them in a table.
		if ( $memberships_without_subs ) {
			echo '<div class="woocommerce-memberships-without-subs">';
			echo '<h2>' . esc_html__( 'Active memberships', 'newspack-plugin' ) . '</h2>';
			echo '<p>' . esc_html__( 'These memberships aren\'t part of a subscription, so they don\'t renew automatically.', 'newspack-plugin' ) . '</p>';
			wc_get_template(
				'myaccount/my-memberships.php',
				array(
					'customer_memberships' => $memberships_without_subs,
					'user_id'              => \get_current_user_id(),
				)
			);
			echo '</div>';
		}
	}

	/**
	 * Returns whether or not to redirect the Subscriptions link to a single subscription, or to the main Subscriptions screen.
	 *
	 * @return bool
	 */
	public static function redirect_to_single_subscription() {
		// If this option is not enabled, stop.
		if ( ! Memberships::get_show_on_subscription_tab_setting() ) {
			return true;
		}

		$memberships_without_subs = self::get_memberships_without_subs();

		// If there are memberships without subs, we want to remove the redirect and go to Subscriptions; otherwise, return true.
		if ( $memberships_without_subs ) {
			return false;
		} else {
			return true;
		}
	}

	/**
	 * Hides 'Cancel' button on main Memberships table to tidy it up.
	 *
	 * @param array $actions WooCommerce Memberships available actions.
	 * @return array
	 */
	public static function hide_cancel_button_from_memberships_table( $actions ) {
		if ( ! empty( $actions['cancel'] ) ) {
			unset( $actions['cancel'] );
		}
		return $actions;
	}

	/**
	 * Removes the 'Next Bill On' column in the main Memberships table to tidy it up.
	 *
	 * @param array $columns WooCommerce Memberships table columns.
	 * @return array
	 */
	public static function remove_next_bill_on( $columns ) {
		if ( ! empty( $columns['membership-next-bill-on'] ) ) {
			unset( $columns['membership-next-bill-on'] );
		}
		return $columns;
	}

	/**
	 * When adding a new payment method, apply to subscriptions of all statuses.
	 * By default, this is only applied to subscriptions with an `active` status.
	 * Applies to the Stripe payment gateway only.
	 *
	 * @return array Filtered array of statuses.
	 */
	public static function update_payment_methods_for_all_subs() {
		return [
			'active',
			'pending',
			'on-hold',
			'pending-cancel',
		];
	}

	/**
	 * Permit 'Delete payment method' option for Braintree.
	 * This is usually disabled when no alternative payment method is
	 * available, but some gateways may not permit a new payment with
	 * similar details (e.g., credit card with same number but updated
	 * expiration) to one already in the system.
	 *
	 * @param bool              $allow_deletion Whether deletion is allowed.
	 * @param \WC_Payment_Token $payment_token  The payment token.
	 * @return bool
	 */
	public static function allow_braintree_token_deletion( $allow_deletion, $payment_token ) {
		if ( str_starts_with( $payment_token->get_gateway_id(), 'braintree_' ) ) {
			return true;
		}
		return $allow_deletion;
	}

	/**
	 * Remove 'edit' and 'save' actions for Braintree.  This keeps parity
	 * with existing Stripe integration.
	 *
	 * @param array             $item          Payment method list item data.
	 * @param \WC_Payment_Token $payment_token The payment token.
	 * @return array
	 */
	public static function remove_braintree_edit_actions( $item, $payment_token ) {
		if ( str_starts_with( $payment_token->get_gateway_id(), 'braintree_' ) ) {
			if ( ! empty( $item['actions']['edit'] ) || ! empty( $item['actions']['save'] ) ) {
				unset( $item['actions']['edit'], $item['actions']['save'] );
			}
		}
		return $item;
	}

	/**
	 * Override the order button text on the change-payment-method checkout page.
	 *
	 * @param string $text The button text.
	 * @return string
	 */
	public static function change_payment_method_button_text( $text ) {
		if ( self::is_payment_method_change_page() ) {
			return __( 'Update payment method', 'newspack-plugin' );
		}
		return $text;
	}

	/**
	 * Whether email changes are enabled.
	 */
	public static function is_email_change_enabled() {
		/**
		 * Filters whether or not to allow email changes in My Account.
		 *
		 * @param bool $enabled Whether or not to allow email changes. True when the site can email the links that confirm one.
		 */
		return \apply_filters( 'newspack_email_change_enabled', self::can_email_confirmation_links() );
	}

	/**
	 * Get an email change url carrying a single-use token.
	 *
	 * @param string $param The email change param.
	 * @param string $token The token to embed in the url.
	 *
	 * @return string
	 */
	public static function get_email_change_url( $param, $token ) {
		return \add_query_arg(
			[
				$param => $token,
			],
			\wc_get_endpoint_url( 'edit-account', '', \wc_get_page_permalink( 'myaccount' ) )
		);
	}

	/**
	 * Issue a fresh set of single-use tokens for a pending email change.
	 *
	 * The verification and cancellation links are delivered to different
	 * mailboxes, so each gets its own token. Both addresses are stored with
	 * them in a single record: the one the request is for, so a token can only
	 * ever settle the address it was issued for, and the one it was issued
	 * from, so the links stop working if the account address moves by any other
	 * route in the meantime. Both tokens expire together.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $new_email The address the request is for.
	 *
	 * @return array Token set with 'from', 'email', 'verify', 'cancel' and 'expires' keys, or an empty array if it could not be stored.
	 */
	private static function create_email_change_tokens( $user_id, $new_email ) {
		$user = \get_userdata( $user_id );
		if ( ! $user ) {
			return [];
		}
		$tokens = [
			'from'    => $user->user_email,
			'email'   => $new_email,
			'verify'  => \wp_generate_password( 32, false ),
			'cancel'  => \wp_generate_password( 32, false ),
			'expires' => time() + self::EMAIL_CHANGE_TOKEN_EXPIRY,
		];
		if ( ! \update_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_TOKENS_META, $tokens ) ) {
			return [];
		}
		return $tokens;
	}

	/**
	 * Get a user's usable email change tokens.
	 *
	 * A request is only usable while the account still holds the address it was
	 * issued from. If that address moves by any other route — an admin
	 * correcting it, or any programmatic update — the request no longer
	 * describes the account it was made against, and settling it would revert
	 * the newer address and push that revert on to Stripe and the ESP.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array Token set, or an empty array if there is none, it has expired, or the account address has moved.
	 */
	private static function get_email_change_tokens( $user_id ) {
		$tokens = \get_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_TOKENS_META, true );
		if (
			! is_array( $tokens )
			|| empty( $tokens['from'] )
			|| empty( $tokens['email'] )
			|| empty( $tokens['verify'] )
			|| empty( $tokens['cancel'] )
			|| empty( $tokens['expires'] )
			|| time() > (int) $tokens['expires']
		) {
			return [];
		}
		$user = \get_userdata( $user_id );
		if ( ! $user || $tokens['from'] !== $user->user_email ) {
			return [];
		}
		return $tokens;
	}

	/**
	 * Get the address a user's email change is waiting on.
	 *
	 * A request that can no longer be settled — expired links, or an account
	 * address that has moved since — is cleared here, so the account form
	 * unlocks instead of holding a change the reader can neither complete nor
	 * cancel. Either key left behind is swept, since by this point the request
	 * is unusable whichever half of it survived.
	 *
	 * Note that this is an accessor that writes: reading the pending address
	 * settles an unusable request as a side effect. Both call sites render the
	 * account form for the current reader, which is what that behaviour is for.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string Pending email address, or an empty string if there is none.
	 */
	public static function get_pending_email_change( $user_id ) {
		$tokens = self::get_email_change_tokens( $user_id );
		if ( $tokens ) {
			return $tokens['email'];
		}
		if (
			\get_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_META, true )
			|| \get_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_TOKENS_META, true )
		) {
			self::clear_pending_email_change( $user_id );
		}
		return '';
	}

	/**
	 * Get the cancellation url for a user's pending email change.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string Cancellation url, or an empty string if there is no pending change.
	 */
	public static function get_cancel_email_change_url( $user_id ) {
		$tokens = self::get_email_change_tokens( $user_id );
		if ( empty( $tokens['cancel'] ) ) {
			return '';
		}
		return self::get_email_change_url( self::CANCEL_EMAIL_CHANGE_PARAM, $tokens['cancel'] );
	}

	/**
	 * Whether a token set is still the user's standing email change request.
	 *
	 * @param int   $user_id User ID.
	 * @param array $tokens  Token set from create_email_change_tokens().
	 *
	 * @return bool
	 */
	private static function is_current_email_change_request( $user_id, $tokens ) {
		return \get_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_TOKENS_META, true ) === $tokens;
	}

	/**
	 * Clear all pending email change state for a user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function clear_pending_email_change( $user_id ) {
		\delete_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_META );
		\delete_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_TOKENS_META );
	}

	/**
	 * Claim a pending email change, so that only one caller can settle it.
	 *
	 * Two clicks on the same link can both pass the token comparison before
	 * either clears the request. The delete is what decides: the database
	 * removes the record once, and only the caller whose statement removed it
	 * goes on to apply the change.
	 *
	 * The claim is all or nothing. `$wpdb::delete()` returns `false` on a SQL
	 * error as well as `0` when another caller got there first, so the mirror
	 * is only cleared once the token record is actually gone. Clearing it
	 * regardless would leave a request the caller has been told is over still
	 * live in every other respect — form locked, both links working.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool Whether this caller claimed the request.
	 */
	private static function claim_pending_email_change( $user_id ) {
		global $wpdb;
		$claimed = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$wpdb->usermeta,
			[
				'user_id'  => $user_id,
				'meta_key' => self::PENDING_EMAIL_CHANGE_TOKENS_META,
			]
		);
		\wp_cache_delete( $user_id, 'user_meta' );
		if ( ! $claimed ) {
			return false;
		}
		\delete_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_META );
		return true;
	}

	/**
	 * Settle a pending email change, applying the requested address.
	 *
	 * @param int    $user_id User ID.
	 * @param string $secret  Token from the verification link.
	 *
	 * @return true|\WP_Error True once the address is updated.
	 */
	public static function verify_email_change( $user_id, $secret ) {
		$tokens = self::get_email_change_tokens( $user_id );
		if ( empty( $tokens['verify'] ) || ! hash_equals( $tokens['verify'], (string) $secret ) ) {
			return new \WP_Error( 'newspack_email_change_unavailable', __( 'This email change request was canceled or has expired.', 'newspack-plugin' ) );
		}
		$user = \get_userdata( $user_id );
		if ( ! $user ) {
			return new \WP_Error( 'newspack_email_change_unavailable', __( 'This email change request was canceled or has expired.', 'newspack-plugin' ) );
		}
		// Single use: the request is spent whether or not the update succeeds.
		if ( ! self::claim_pending_email_change( $user_id ) ) {
			return new \WP_Error( 'newspack_email_change_unavailable', __( 'This email change request was canceled or has expired.', 'newspack-plugin' ) );
		}
		$new_email = $tokens['email'];
		$old_email = $user->user_email;
		$update    = \wp_update_user(
			[
				'ID'         => $user_id,
				'user_email' => $new_email,
			]
		);
		if ( \is_wp_error( $update ) || ! $update ) {
			// The request is already spent, so the reader has to ask again. Core
			// rechecks the address on update, so the common failure here is that
			// something claimed it inside the 24 hours — worth saying, since
			// "something went wrong" reads as a site fault and invites a reload
			// of a link that will never work again.
			$reason = \is_wp_error( $update ) ? $update->get_error_message() : '';
			return new \WP_Error( 'newspack_email_change_failed', $reason ? $reason : __( 'Something went wrong.', 'newspack-plugin' ) );
		}
		$customer = new \WC_Customer( $user_id );
		$customer->set_billing_email( $new_email );
		$customer->save();
		self::maybe_sync_email_change_with_stripe( $user_id, $new_email );
		self::sync_email_change_with_esp( $user_id, $new_email, $old_email );
		return true;
	}

	/**
	 * Drop a pending email change, leaving the account address as it is.
	 *
	 * @param int    $user_id User ID.
	 * @param string $secret  Token from the cancellation link.
	 *
	 * @return true|\WP_Error True once the request is dropped.
	 */
	public static function cancel_email_change( $user_id, $secret ) {
		$tokens = self::get_email_change_tokens( $user_id );
		if ( empty( $tokens['cancel'] ) || ! hash_equals( $tokens['cancel'], (string) $secret ) ) {
			return new \WP_Error( 'newspack_email_change_unavailable', __( 'This email change request was canceled or has expired.', 'newspack-plugin' ) );
		}
		if ( ! self::claim_pending_email_change( $user_id ) ) {
			return new \WP_Error( 'newspack_email_change_unavailable', __( 'This email change request was canceled or has expired.', 'newspack-plugin' ) );
		}
		return true;
	}

	/**
	 * Start a verified email change for an account.
	 *
	 * The account address does not move here. The old address is told about the
	 * request and can cancel it; the new address gets the link that applies it,
	 * which only works for someone signed in to that account.
	 *
	 * This performs no capability check: deciding who may start a change for
	 * whose account is the caller's job, e.g. `current_user_can( 'edit_user', $user_id )`.
	 * Nothing is read from the request, but the emails are rendered in the
	 * current user's locale, which is not the account holder's when another
	 * user starts the change.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $new_email The address to change to.
	 *
	 * @return true|\WP_Error True once the request is stored and the verification email is sent.
	 */
	public static function request_email_change( int $user_id, string $new_email ) {
		// The verification and cancellation links are only handled by Newspack's My
		// Account, so without it a request could never be settled.
		if ( ! self::is_newspack_account_active() || ! self::is_email_change_enabled() ) {
			return new \WP_Error( 'newspack_email_change_disabled', __( 'Email changes are not enabled.', 'newspack-plugin' ) );
		}
		$user = \get_userdata( $user_id );
		if ( ! $user || ! \is_email( $user->user_email ) ) {
			return new \WP_Error( 'newspack_email_change_invalid_user', __( 'Something went wrong. Please try again.', 'newspack-plugin' ) );
		}
		if ( ! \is_email( $new_email ) ) {
			return new \WP_Error( 'newspack_email_change_invalid_email', __( 'Please enter a valid email address.', 'newspack-plugin' ) );
		}
		if ( 0 === strcasecmp( $new_email, $user->user_email ) ) {
			return new \WP_Error( 'newspack_email_change_same_email', __( 'This is already the email address on the account.', 'newspack-plugin' ) );
		}
		if ( \email_exists( $new_email ) ) {
			return new \WP_Error( 'newspack_email_change_email_exists', __( 'This email address is already in use.', 'newspack-plugin' ) );
		}
		// The token record carries the requested address, so it is written
		// first. The plain meta below mirrors it for anything still reading
		// that key directly. The emails are built from this call's tokens, not
		// from the stored record, which a newer request may already have
		// replaced; its verification token must never reach this address.
		$tokens = self::create_email_change_tokens( $user_id, $new_email );
		if ( ! $tokens ) {
			return new \WP_Error( 'newspack_email_change_failed', __( 'Something went wrong. Please try again.', 'newspack-plugin' ) );
		}
		\update_user_meta( $user_id, self::PENDING_EMAIL_CHANGE_META, $new_email );
		$verification_sent = Emails::send_email(
			Reader_Activation_Emails::EMAIL_TYPES['CHANGE_EMAIL'],
			$new_email,
			[
				[
					'template' => '*EMAIL_VERIFICATION_URL*',
					'value'    => self::get_email_change_url( self::VERIFY_EMAIL_CHANGE_PARAM, $tokens['verify'] ),
				],
				[
					'template' => '*EMAIL_CANCELLATION_URL*',
					'value'    => self::get_email_change_url( self::CANCEL_EMAIL_CHANGE_PARAM, $tokens['cancel'] ),
				],
			]
		);
		// Without the verification email nobody can complete the request, so
		// it is dropped rather than left locking the account form until it
		// expires, unless a newer request has replaced it in the meantime. The
		// old address is only told about a request that is still standing.
		if ( ! $verification_sent ) {
			if ( self::is_current_email_change_request( $user_id, $tokens ) ) {
				self::clear_pending_email_change( $user_id );
			}
			return new \WP_Error( 'newspack_email_change_not_sent', __( 'We couldn\'t send the verification email. Try again, or contact us if this keeps happening.', 'newspack-plugin' ) );
		}
		if ( ! self::is_current_email_change_request( $user_id, $tokens ) ) {
			return true;
		}
		Emails::send_email(
			Reader_Activation_Emails::EMAIL_TYPES['CHANGE_EMAIL_CANCEL'],
			$user->user_email,
			[
				[
					'template' => '*PENDING_EMAIL_ADDRESS*',
					'value'    => $new_email,
				],
				[
					'template' => '*EMAIL_CANCELLATION_URL*',
					'value'    => self::get_email_change_url( self::CANCEL_EMAIL_CHANGE_PARAM, $tokens['cancel'] ),
				],
			]
		);
		return true;
	}

	/**
	 * Handle email change request.
	 *
	 * @param int $user_id User ID.
	 */
	public static function handle_email_change_request( $user_id ) {
		$new_email = filter_input( INPUT_POST, 'newspack_account_email', FILTER_SANITIZE_EMAIL );
		if (
			empty( $new_email )
			|| ! \is_user_logged_in()
			|| ! self::is_newspack_account_active()
			|| ! self::is_email_change_enabled()
		) {
			return;
		}
		if ( $new_email === \wp_get_current_user()->user_email ) {
			return;
		}
		$result = self::request_email_change( (int) $user_id, $new_email );
		if ( \is_wp_error( $result ) ) {
			\wc_add_notice( $result->get_error_message(), 'error' );
		} else {
			\wc_add_notice(
				sprintf(
					// Translators: %s is the email address the verification email was sent to..
					__( 'We sent a link to %s. Open it to confirm your new email address.', 'newspack-plugin' ),
					$new_email
				)
			);
		}
		// Redirect and exit ahead of Woo so only our notice is displayed.
		\wp_safe_redirect( \wc_get_endpoint_url( 'edit-account', '', \wc_get_page_permalink( 'myaccount' ) ) );
		exit;
	}

	/**
	 * Handle admin email change request.
	 *
	 * @param int     $user_id User ID.
	 * @param WP_User $user    User object.
	 * @param array   $data    User data.
	 */
	public static function handle_admin_email_change_request( $user_id, $user, $data ) {
		if ( ! is_admin() || ! self::is_newspack_account_active() || ! self::is_email_change_enabled() ) {
			return;
		}
		$new_email = $data['user_email'] ?? '';
		$old_email = $user->user_email;
		if ( $new_email !== $old_email && \is_email( $new_email ) && \is_email( $old_email ) ) {
			self::maybe_sync_email_change_with_stripe( $user_id, $new_email );
			self::sync_email_change_with_esp( $user_id, $new_email, $old_email );
		}
	}

	/**
	 * Handle email change verification.
	 */
	public static function handle_verify_email_change() {
		if ( ! function_exists( 'wc_get_endpoint_url' ) || ! self::is_email_change_enabled() || ! \is_user_logged_in() ) {
			return;
		}
		$secret = filter_input( INPUT_GET, self::VERIFY_EMAIL_CHANGE_PARAM, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! $secret ) {
			return;
		}
		$result   = self::verify_email_change( \get_current_user_id(), $secret );
		$is_error = \is_wp_error( $result );
		$message  = $is_error ? $result->get_error_message() : __( 'Email address updated.', 'newspack-plugin' );
		\wp_safe_redirect(
			\add_query_arg(
				My_Account_Flash_Notice::query_args( $message, $is_error ? 'error' : 'notice' ),
				\wc_get_endpoint_url(
					'edit-account',
					'',
					\wc_get_page_permalink( 'myaccount' )
				)
			)
		);
		exit;
	}

	/**
	 * Handle email change cancellation.
	 */
	public static function handle_cancel_email_change() {
		if ( ! function_exists( 'wc_get_endpoint_url' ) || ! self::is_email_change_enabled() || ! \is_user_logged_in() ) {
			return;
		}
		$secret = filter_input( INPUT_GET, self::CANCEL_EMAIL_CHANGE_PARAM, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! $secret ) {
			return;
		}
		$result   = self::cancel_email_change( \get_current_user_id(), $secret );
		$is_error = \is_wp_error( $result );
		$message  = $is_error ? $result->get_error_message() : __( 'Email address change canceled.', 'newspack-plugin' );
		\wp_safe_redirect(
			\add_query_arg(
				My_Account_Flash_Notice::query_args( $message, $is_error ? 'error' : 'notice' ),
				\wc_get_endpoint_url(
					'edit-account',
					'',
					\wc_get_page_permalink( 'myaccount' )
				)
			)
		);
		exit;
	}

	/**
	 * Sync reader email change with stripe.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   New email.
	 */
	public static function maybe_sync_email_change_with_stripe( $user_id, $email ) {
		$result = Stripe_Connection::update_customer_data(
			$user_id,
			[
				'email' => $email,
			]
		);
		if ( false === $result ) {
			Logger::log( 'Skipping Stripe email update: no Stripe customer found for user ' . $email );
		}
		if ( \is_wp_error( $result ) ) {
			Logger::error( 'Error updating Stripe customer email: ' . $result->get_error_message() );
		}
	}

	/**
	 * Sync email change with site ESPs.
	 *
	 * @param int    $user_id User ID.
	 * @param string $new_email New email address.
	 * @param string $old_email Old email address.
	 *
	 * @return true|\WP_Error True when every ESP was updated or there is none to update. A
	 *                        failure carries the data Contact_Sync::sync() describes.
	 */
	public static function sync_email_change_with_esp( $user_id, $new_email, $old_email ) {
		if ( ! Contact_Sync::has_one_syncable_integration() ) {
			return true;
		}
		$contact = Contact_Sync::get_contact_data( $user_id );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		// A site can filter the contact away to leave a reader out of the sync.
		if ( ! $contact ) {
			return true;
		}
		return Contact_Sync::sync( $contact, 'Email_Change', array_merge( $contact, [ 'email' => $old_email ] ) );
	}

	/**
	 * Check if url is newspack my account url.
	 *
	 * @return bool
	 */
	public static function is_myaccount_url() {
		$cancel_secret = filter_input( INPUT_GET, self::CANCEL_EMAIL_CHANGE_PARAM, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$verify_secret = filter_input( INPUT_GET, self::VERIFY_EMAIL_CHANGE_PARAM, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		return ! empty( $cancel_secret ) || ! empty( $verify_secret );
	}
}

WooCommerce_My_Account::init();
