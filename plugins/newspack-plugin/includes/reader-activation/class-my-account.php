<?php
/**
 * Newspack My Account core shell.
 *
 * Owns the My Account page, endpoints, page detection, URL generation, tab
 * registry, and content dispatch independently of WooCommerce. When
 * WooCommerce is active, every accessor delegates to WooCommerce so behavior
 * is unchanged; when it is absent, the shell runs natively.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My_Account class.
 */
class My_Account {
	/**
	 * Option that stores the native account page ID (used only when WooCommerce
	 * is not active).
	 */
	const PAGE_ID_OPTION = 'newspack_my_account_page_id';

	/**
	 * Core endpoint slug constants.
	 */
	const ENDPOINT_EDIT_ACCOUNT   = 'edit-account';
	const ENDPOINT_DELETE_ACCOUNT = 'newspack-delete-account';

	/**
	 * Option storing the last-registered endpoint slug set (for flush detection).
	 */
	const ENDPOINTS_OPTION = 'newspack_my_account_endpoint_slugs';

	/**
	 * Transient prefix for one-time My Account notices (keyed by user ID).
	 */
	const NOTICE_TRANSIENT_PREFIX = 'newspack_my_account_notice_';

	/**
	 * Query argument that carries the My Account URL a signed-out reader asked
	 * for to the homepage, where the auth form reads it as the page to return to.
	 */
	const SIGN_IN_RETURN_PARAM = 'redirect';

	/**
	 * URL fragment that opens the sign-in modal on page load.
	 */
	const SIGN_IN_MODAL_HASH = 'signin_modal';

	/**
	 * Endpoints that stay on the signed-out My Account page.
	 */
	const SIGNED_OUT_ENDPOINTS = [ 'lost-password', 'customer-logout' ];

	/**
	 * Whether WooCommerce owns the My Account shell.
	 *
	 * @return bool
	 */
	public static function woocommerce_owns_shell(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_page_permalink' );
	}

	/**
	 * Add a My Account notice, using WooCommerce notices when available and
	 * falling back to Newspack UI snackbars on the native (no-WooCommerce) page.
	 *
	 * Shared so the WooCommerce and native paths — and integrations such as
	 * newspack-newsletters — emit notices through a single implementation.
	 *
	 * @param string $message Notice message.
	 * @param string $type    Notice type: 'success' | 'error' | 'notice'.
	 */
	public static function add_notice( string $message, string $type = 'success' ): void {
		if ( \function_exists( 'wc_add_notice' ) ) {
			\wc_add_notice( $message, $type );
			return;
		}
		if ( \class_exists( 'Newspack\Newspack_UI' ) ) {
			Newspack_UI::add_notice(
				$message,
				[
					'type'           => 'error' === $type ? 'error' : 'success',
					'autohide'       => true,
					'active_on_load' => true,
				]
			);
		}
	}

	/**
	 * Whether the current reader must verify their account before accessing
	 * account content (mirrors WooCommerce_My_Account::restrict_account_content).
	 *
	 * @return bool
	 */
	protected static function reader_must_verify(): bool {
		if ( defined( 'NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION' ) && NEWSPACK_ALLOW_MY_ACCOUNT_ACCESS_WITHOUT_VERIFICATION ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/plugins/woocommerce/my-account/class-woocommerce-my-account.php.
			return false;
		}
		if ( ! \class_exists( 'Newspack\WooCommerce_My_Account' ) ) {
			return false;
		}
		return \is_user_logged_in() && ! WooCommerce_My_Account::is_user_verified();
	}

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'init', [ __CLASS__, 'register_shortcode' ] );
		\add_filter( 'woocommerce_create_page_id', [ __CLASS__, 'adopt_native_page_for_woocommerce' ], 10, 3 );
		// Defer the native-shell decision to `plugins_loaded` so the WooCommerce
		// class-existence check is reliable regardless of plugin load order
		// (newspack-plugin sorts before woocommerce, so WooCommerce may not be
		// loaded yet at this file's load time).
		\add_action( 'plugins_loaded', [ __CLASS__, 'maybe_register_native_hooks' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_signed_out_reader_to_sign_in' ], 20 );
		\add_action( 'template_redirect', [ __CLASS__, 'return_signed_in_reader_to_account' ], 20 );
	}

	/**
	 * Let WooCommerce adopt the native account page instead of creating a second one.
	 *
	 * WooCommerce only recognizes an existing account page by its
	 * `[woocommerce_my_account]` content, so a native page holding
	 * `[newspack_my_account]` is missed and a duplicate is created. The native
	 * page is handed back and its shortcode token is swapped in place for
	 * WooCommerce's, which the native renderer still aliases if WooCommerce is
	 * later deactivated. A page that no longer holds the account shortcode is
	 * not adopted.
	 *
	 * @param int|string|null $page_id      Page ID WooCommerce found, if any.
	 * @param string          $slug         Slug of the page WooCommerce is creating.
	 * @param string          $page_content Content of the page WooCommerce is creating.
	 * @return int|string|null
	 */
	public static function adopt_native_page_for_woocommerce( $page_id, $slug, $page_content = '' ) {
		if ( $page_id || ! preg_match( '/\[woocommerce_my_account[^\]]*\]/', (string) $page_content, $tag ) ) {
			return $page_id;
		}
		$native_id = (int) \get_option( self::PAGE_ID_OPTION, 0 );
		$native    = $native_id ? \get_post( $native_id ) : null;
		if ( ! $native instanceof \WP_Post || 'page' !== $native->post_type || \in_array( $native->post_status, [ 'pending', 'trash', 'future', 'auto-draft' ], true ) ) {
			return $page_id;
		}
		if ( false !== strpos( $native->post_content, '[woocommerce_my_account' ) ) {
			return $native->ID;
		}
		if ( false === strpos( $native->post_content, '[newspack_my_account]' ) ) {
			return $page_id;
		}
		$updated = \wp_update_post(
			[
				'ID'           => $native->ID,
				'post_content' => \wp_slash( str_replace( '[newspack_my_account]', $tag[0], $native->post_content ) ),
			],
			true
		);
		if ( ! $updated || \is_wp_error( $updated ) ) {
			return $page_id;
		}
		return $native->ID;
	}

	/**
	 * Register the native shell hooks when WooCommerce is absent.
	 *
	 * Gated on Reader Activation being enabled so sites without it aren't given
	 * site-wide rewrite endpoints, query vars, or a rewrite flush for a feature
	 * that is effectively off (no native account page is provisioned when
	 * Reader Activation is disabled).
	 */
	public static function maybe_register_native_hooks(): void {
		if ( self::woocommerce_owns_shell() || ! Reader_Activation::is_enabled() ) {
			return;
		}
		\add_filter( 'page_template', [ __CLASS__, 'page_template' ], 11 );
		\add_action( 'init', [ __CLASS__, 'register_endpoints' ], 6 );
		\add_filter( 'query_vars', [ __CLASS__, 'add_query_vars' ] );
		// Priority 20 so it runs after auth/token handlers (e.g. Magic_Link's
		// process_token_request at 10), which redirect+exit on their own — the
		// dashboard redirect must not strip their query params.
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_dashboard_to_account_details' ], 20 );
		\add_action( 'template_redirect', [ __CLASS__, 'handle_form_submissions' ] );
		\add_action( 'wp', [ __CLASS__, 'maybe_display_notice' ] );
		\add_action( 'admin_init', [ __CLASS__, 'maybe_provision_page' ] );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 11 );
		// Priority 11 so it runs after the theme's body_class filter (10) and
		// can replace `has-sidebar` with `no-sidebar` on the logged-out page.
		\add_filter( 'body_class', [ __CLASS__, 'add_body_class' ], 11 );
		\add_filter( 'show_admin_bar', [ __CLASS__, 'hide_admin_bar' ] ); // phpcs:ignore WordPressVIPMinimum.UserExperience.AdminBarRemoval.RemovalDetected
	}

	/**
	 * Enqueue My Account styles on the native account page.
	 *
	 * Reuses the compiled My Account stylesheet (dist/my-account-v1.css). The
	 * WooCommerce path enqueues this via My_Account_UI_V1; when WooCommerce is
	 * absent the native shell must do it.
	 */
	public static function enqueue_assets(): void {
		if ( ! self::is_account_page() ) {
			return;
		}
		\wp_enqueue_style(
			'newspack-my-account-v1',
			\Newspack\Newspack::plugin_url() . '/dist/my-account-v1.css',
			[ 'newspack-ui' ],
			\Newspack\Newspack::asset_version( 'my-account-v1' )
		);

		// Logged-out readers see the inline auth form. Center it like the
		// WooCommerce account page does (its centering CSS is scoped to the
		// `.woocommerce-account` body class, which is absent without WooCommerce).
		if ( ! \is_user_logged_in() ) {
			\wp_add_inline_style(
				'newspack-my-account-v1',
				'.newspack-my-account--logged-out .newspack-reader-auth__inline-wrapper{margin-left:auto;margin-right:auto;max-width:var(--newspack-ui-width-s)}'
			);
			return;
		}

		// The classic theme pins the content column to its article width, which
		// prevents the account content from expanding so its `margin: auto` can
		// center it. Free the content column on the native account page.
		\wp_add_inline_style(
			'newspack-my-account-v1',
			'.newspack-my-account--logged-in .main-content{width:100%;max-width:none}'
		);
		\wp_enqueue_script(
			'newspack-ui',
			\Newspack\Newspack::plugin_url() . '/dist/newspack-ui.js',
			[ 'wp-util' ],
			\Newspack\Newspack::asset_version( 'newspack-ui' ),
			true
		);
		\wp_add_inline_script(
			'newspack-ui',
			"( function() {
				document.addEventListener( 'DOMContentLoaded', function() {
					var deleteButton = document.querySelector( '#delete-account .newspack-ui__button' );
					var modal = document.getElementById( 'newspack-my-account__delete-account' );
					if ( deleteButton && modal ) {
						deleteButton.addEventListener( 'click', function( e ) {
							e.preventDefault();
							modal.setAttribute( 'data-state', 'open' );
						} );
					}
				} );
			} )();",
			'before'
		);
	}

	/**
	 * Add My Account body classes on the native account page.
	 *
	 * Mirrors My_Account_UI_V1::add_body_class() so the layout CSS (scoped to
	 * these classes) applies on the native path.
	 *
	 * @param array $classes Body classes.
	 * @return array
	 */
	public static function add_body_class( array $classes ): array {
		if ( ! self::is_account_page() ) {
			return $classes;
		}
		if ( \is_user_logged_in() ) {
			$classes[] = 'newspack-ui';
		}
		$classes[] = 'newspack-my-account';
		$classes[] = 'newspack-my-account--v1';
		if ( ! \is_user_logged_in() ) {
			$classes[] = 'newspack-my-account--logged-out';
			// The logged-out template renders no sidebar; swap the theme's
			// `has-sidebar` class for `no-sidebar` so the content lays out
			// full-width and the auth form centers on the page.
			$classes = array_values( array_diff( $classes, [ 'has-sidebar' ] ) );
			if ( ! in_array( 'no-sidebar', $classes, true ) ) {
				$classes[] = 'no-sidebar';
			}
		} else {
			$classes[] = 'newspack-my-account--logged-in';
		}
		return $classes;
	}

	/**
	 * Hide the WordPress admin bar on the native My Account page for readers.
	 *
	 * Mirrors Reader_Activation::hide_admin_bar_for_readers(): administrators and
	 * editors keep the admin bar so they can still manage the site.
	 *
	 * @param bool $show Whether to show the admin bar.
	 * @return bool
	 */
	public static function hide_admin_bar( $show ): bool {
		if ( ! self::is_account_page() ) {
			return (bool) $show;
		}
		$user = \wp_get_current_user();
		if ( ! $user || ! $user->ID || ! Reader_Activation::is_user_reader( $user ) ) {
			return $show;
		}
		return false;
	}

	/**
	 * Ensure the native account page exists when running without WooCommerce.
	 *
	 * Self-healing: runs on admin_init, creates the page at most once (guarded
	 * by the stored option), and only when Reader Activation is enabled. Gated on
	 * `manage_options` so the write never fires on low-privilege admin-ajax
	 * requests or the hot admin path for non-administrators.
	 */
	public static function maybe_provision_page(): void {
		if ( ! Reader_Activation::is_enabled() || ! \current_user_can( 'manage_options' ) ) {
			return;
		}
		$page_id = (int) \get_option( self::PAGE_ID_OPTION, 0 );
		if ( $page_id && 'page' === \get_post_type( $page_id ) ) {
			return;
		}
		self::get_or_create_page();
	}

	/**
	 * Handle the native account-settings save (Woo absent).
	 *
	 * Updates the display name. The email address is intentionally not updated
	 * here: the native path has no email-change verification flow, and
	 * `WooCommerce_My_Account::edit_account_prevent_email_update()` resets
	 * `$_POST['account_email']` to the current address on every Reader Activation
	 * request, so the field is rendered read-only and any submitted value is
	 * ignored rather than silently dropped while reporting success.
	 *
	 * @return int Updated user ID, or 0 on failure / invalid nonce / unverified.
	 */
	public static function handle_save_account(): int {
		if ( ! \is_user_logged_in() || self::reader_must_verify() ) {
			return 0;
		}
		$nonce = isset( $_POST['newspack_my_account_save_nonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['newspack_my_account_save_nonce'] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, 'newspack_my_account_save' ) ) {
			return 0;
		}

		$user_id = \get_current_user_id();
		$args    = [ 'ID' => $user_id ];
		if ( isset( $_POST['account_display_name'] ) ) {
			$args['display_name'] = \sanitize_text_field( \wp_unslash( $_POST['account_display_name'] ) );
		}
		$result = \wp_update_user( $args );
		return \is_wp_error( $result ) ? 0 : $user_id;
	}

	/**
	 * Handle the native password change (Woo absent).
	 *
	 * @return bool True on success.
	 */
	public static function handle_password_change(): bool {
		if ( ! \is_user_logged_in() || self::reader_must_verify() ) {
			return false;
		}
		$nonce = isset( $_POST['newspack_my_account_password_nonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['newspack_my_account_password_nonce'] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, 'newspack_my_account_password' ) ) {
			return false;
		}
		$user  = \wp_get_current_user();
		$pass1 = isset( $_POST['password_1'] ) && \is_string( $_POST['password_1'] ) ? \wp_unslash( $_POST['password_1'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized.
		$pass2 = isset( $_POST['password_2'] ) && \is_string( $_POST['password_2'] ) ? \wp_unslash( $_POST['password_2'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized.

		if ( '' === $pass1 || $pass1 !== $pass2 ) {
			self::set_notice( \__( 'Enter the same new password in both fields.', 'newspack-plugin' ), 'error' );
			return false;
		}
		// Require the current password unless the reader has none yet. An explicit
		// `true ===` check keeps a WP_Error (returned for a non-reader) on the
		// safe side: it is treated as "has a password", so the current-password
		// requirement is enforced rather than skipped on error-truthiness.
		if ( true !== Reader_Activation::is_reader_without_password( $user ) ) {
			$current = isset( $_POST['current_password'] ) && \is_string( $_POST['current_password'] ) ? \wp_unslash( $_POST['current_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized.
			if ( '' === $current || ! \wp_check_password( $current, $user->data->user_pass, $user->ID ) ) {
				self::set_notice( \__( 'Your current password is incorrect.', 'newspack-plugin' ), 'error' );
				return false;
			}
		}
		\wp_update_user(
			[
				'ID'        => $user->ID,
				'user_pass' => $pass1,
			]
		);
		self::set_notice( \__( 'Password updated.', 'newspack-plugin' ), 'success' );
		return true;
	}

	/**
	 * Store a one-time My Account notice for the current user (shown after redirect).
	 *
	 * @param string $message Notice message.
	 * @param string $type    'success' | 'error'.
	 */
	public static function set_notice( string $message, string $type = 'success' ): void {
		\set_transient(
			self::NOTICE_TRANSIENT_PREFIX . \get_current_user_id(),
			[
				'message' => $message,
				'type'    => $type,
			],
			\MINUTE_IN_SECONDS
		);
	}

	/**
	 * Notice shown once the reader saves the Profile form in Account settings.
	 *
	 * @return string
	 */
	public static function get_save_account_message(): string {
		return \__( 'Profile updated.', 'newspack-plugin' );
	}

	/**
	 * Route native form POSTs to their handlers on the `template_redirect` hook.
	 *
	 * The form `action` value is only used for routing; each target handler runs
	 * its own nonce verification before mutating any data.
	 */
	public static function handle_form_submissions(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- routing only; the dispatched handlers verify their own nonces.
		if ( empty( $_POST['action'] ) || ! self::is_account_page() ) {
			return;
		}
		$action = \sanitize_text_field( \wp_unslash( $_POST['action'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( 'newspack_my_account_save_account' === $action ) {
			$saved = self::handle_save_account();
			self::set_notice(
				$saved ? self::get_save_account_message() : \__( 'We couldn\'t save your profile. Try again.', 'newspack-plugin' ),
				$saved ? 'success' : 'error'
			);
			\wp_safe_redirect( self::get_endpoint_url( self::ENDPOINT_EDIT_ACCOUNT ) );
			exit;
		}
		if ( 'newspack_my_account_save_password' === $action ) {
			self::handle_password_change();
			\wp_safe_redirect( self::get_endpoint_url( self::ENDPOINT_EDIT_ACCOUNT ) );
			exit;
		}
		if ( 'newspack_my_account_request_delete' === $action ) {
			self::handle_delete_request();
		}
	}

	/**
	 * Display a one-time success/error notice after a profile save.
	 */
	public static function maybe_display_notice(): void {
		if ( ! \is_user_logged_in() || ! self::is_account_page() ) {
			return;
		}

		// Native equivalent of WooCommerce_My_Account::handle_messages(): show the
		// `?message=...&is_error=...` feedback used by the verify-account buttons.
		$message = filter_input( INPUT_GET, 'message', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( $message ) {
			$is_error = (bool) filter_input( INPUT_GET, 'is_error', FILTER_VALIDATE_BOOLEAN );
			self::add_notice( $message, $is_error ? 'error' : 'success' );
		}

		$key    = self::NOTICE_TRANSIENT_PREFIX . \get_current_user_id();
		$stored = \get_transient( $key );
		if ( is_array( $stored ) ) {
			\delete_transient( $key );
			$msg = isset( $stored['message'] ) ? $stored['message'] : '';
			if ( $msg ) {
				self::add_notice( $msg, isset( $stored['type'] ) ? $stored['type'] : 'success' );
			}
		}
	}

	/**
	 * Redirect the base account page to the Account settings endpoint.
	 *
	 * The dashboard has no standalone view; Account settings is the default.
	 */
	public static function redirect_dashboard_to_account_details(): void {
		if ( ! \is_user_logged_in() || ! self::is_account_page() ) {
			return;
		}
		if ( '' !== self::get_current_endpoint() ) {
			return;
		}
		\wp_safe_redirect( self::get_endpoint_url( self::ENDPOINT_EDIT_ACCOUNT ) );
		exit;
	}

	/**
	 * Handle the native delete-account request (Woo absent): email the reader
	 * the link that deletes the account.
	 */
	public static function handle_delete_request(): void {
		if ( ! \is_user_logged_in() ) {
			return;
		}
		$nonce = isset( $_POST['newspack_my_account_delete_nonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['newspack_my_account_delete_nonce'] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, 'newspack_my_account_delete' ) ) {
			return;
		}
		$user = \wp_get_current_user();
		if ( class_exists( 'Newspack\WooCommerce_My_Account' ) && method_exists( 'Newspack\WooCommerce_My_Account', 'send_delete_account_email' ) ) {
			WooCommerce_My_Account::send_delete_account_email( $user );
		}
		\wp_safe_redirect( self::get_endpoint_url( self::ENDPOINT_EDIT_ACCOUNT ) );
		exit;
	}

	/**
	 * Get the My Account page ID.
	 *
	 * Resolution order: WooCommerce account page when Woo is active, else the
	 * native Newspack account page.
	 *
	 * @return int Page ID, or 0 if none is set.
	 */
	public static function get_page_id(): int {
		if ( self::woocommerce_owns_shell() ) {
			return (int) \get_option( 'woocommerce_myaccount_page_id', 0 );
		}
		$page_id = (int) \get_option( self::PAGE_ID_OPTION, 0 );
		if ( ! $page_id ) {
			// Fall back to an existing WooCommerce account page if present.
			$page_id = (int) \get_option( 'woocommerce_myaccount_page_id', 0 );
		}
		return $page_id;
	}

	/**
	 * Get the native account page ID, creating the page if it does not exist.
	 *
	 * Only used when WooCommerce is not active.
	 *
	 * @return int Page ID.
	 */
	public static function get_or_create_page(): int {
		$page_id = (int) \get_option( self::PAGE_ID_OPTION, 0 );
		if ( $page_id && 'page' === \get_post_type( $page_id ) ) {
			return $page_id;
		}

		// Reuse an existing WooCommerce My Account page if present. This avoids
		// creating a duplicate "my-account-2" page when a WooCommerce account
		// page already occupies the "my-account" slug, and round-trips cleanly
		// if WooCommerce is reactivated (both resolve to the same page).
		$existing_id = (int) \get_option( 'woocommerce_myaccount_page_id', 0 );
		if ( $existing_id && 'page' === \get_post_type( $existing_id ) ) {
			\update_option( self::PAGE_ID_OPTION, $existing_id );
			return $existing_id;
		}

		// Reuse any page already sitting at the canonical "my-account" slug before
		// inserting a new one. This closes the check-then-act race where two
		// concurrent admin requests would each pass the option guard and insert a
		// duplicate page (the second orphaning the first).
		$existing_page = \get_page_by_path( 'my-account' );
		if ( $existing_page instanceof \WP_Post && 'page' === $existing_page->post_type ) {
			\update_option( self::PAGE_ID_OPTION, $existing_page->ID );
			return $existing_page->ID;
		}

		$page_id = \wp_insert_post(
			[
				'post_type'      => 'page',
				'post_title'     => \esc_html__( 'My Account', 'newspack-plugin' ),
				'post_content'   => '[newspack_my_account]',
				'post_status'    => 'publish',
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			]
		);

		if ( ! \is_wp_error( $page_id ) && $page_id ) {
			\update_option( self::PAGE_ID_OPTION, (int) $page_id );
			\update_post_meta( $page_id, 'newspack_hide_page_title', true );
			return (int) $page_id;
		}

		return 0;
	}

	/**
	 * Whether the current request is the My Account page (or one of its
	 * endpoints).
	 *
	 * @return bool
	 */
	public static function is_account_page(): bool {
		if ( self::woocommerce_owns_shell() && function_exists( 'is_account_page' ) ) {
			return \is_account_page();
		}
		$page_id = self::get_page_id();
		return $page_id && \is_page( $page_id );
	}

	/**
	 * Whether signed-out readers sign in through the Audience Management modal
	 * instead of on My Account: the modal renders, and My Account uses
	 * Newspack's own (v1) templates.
	 *
	 * @return bool
	 */
	public static function signs_in_with_modal(): bool {
		if ( ! Reader_Activation::is_enabled() || ! Reader_Activation::should_render_auth_modal() ) {
			return false;
		}
		if ( ! self::woocommerce_owns_shell() ) {
			return true;
		}
		return \class_exists( 'Newspack\WooCommerce_My_Account' ) && version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' );
	}

	/**
	 * Get the endpoint slug of the My Account page being viewed, whichever
	 * shell renders it.
	 *
	 * @return string Endpoint slug, or '' for the account root.
	 */
	protected static function get_viewed_endpoint(): string {
		if ( self::woocommerce_owns_shell() && \function_exists( 'WC' ) ) {
			return (string) \WC()->query->get_current_endpoint();
		}
		return self::get_current_endpoint();
	}

	/**
	 * Get the URL of the My Account page or endpoint being viewed.
	 *
	 * @return string URL, or '' if the account page is not set.
	 */
	public static function get_current_url(): string {
		$endpoint = self::get_viewed_endpoint();
		if ( '' === $endpoint ) {
			return self::get_endpoint_url();
		}
		return self::get_endpoint_url( $endpoint, (string) \get_query_var( $endpoint ) );
	}

	/**
	 * Whether a URL is this site's My Account page or one of its endpoints,
	 * with nothing that could act on the account once the reader lands there:
	 * no query string, fragment or credentials, and no path that steps out of
	 * the account page.
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	public static function is_account_url( string $url ): bool {
		$account_url = self::get_endpoint_url();
		if ( '' === $url || '' === $account_url || '' === \wp_validate_redirect( $url, '' ) ) {
			return false;
		}
		$parts   = \wp_parse_url( $url );
		$account = \wp_parse_url( $account_url );
		if ( ! is_array( $parts ) || ! is_array( $account ) || empty( $parts['host'] ) || empty( $account['host'] ) ) {
			return false;
		}
		foreach ( [ 'query', 'fragment', 'user', 'pass' ] as $part ) {
			if ( isset( $parts[ $part ] ) ) {
				return false;
			}
		}
		if (
			strtolower( $parts['host'] ) !== strtolower( $account['host'] )
			|| ( $parts['scheme'] ?? '' ) !== ( $account['scheme'] ?? '' )
			|| ( $parts['port'] ?? null ) !== ( $account['port'] ?? null )
		) {
			return false;
		}
		$path         = $parts['path'] ?? '';
		$account_path = \untrailingslashit( $account['path'] ?? '' );
		if ( preg_match( '#(^|/)\.\.?(/|$)|%2e|\\\\#i', $path ) ) {
			return false;
		}
		return $path === $account_path || 0 === strpos( $path, $account_path . '/' );
	}

	/**
	 * Where to send a signed-out reader who asks for My Account: the homepage,
	 * with the sign-in modal open and the requested account URL to return to.
	 *
	 * Only plain GET requests for an account page are sent. Every link that
	 * acts on an account (password reset, email verification and change,
	 * account deletion, magic links, invitations) carries a key, token or
	 * message in its query string, so any query string keeps the signed-out
	 * account page. The homepage URL always has one, so it can't loop.
	 *
	 * @return string The homepage URL, or '' to keep the signed-out account page.
	 */
	public static function get_sign_in_redirect_url(): string {
		if ( \is_user_logged_in() || ! self::is_account_page() || ! self::signs_in_with_modal() ) {
			return '';
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			return '';
		}
		if ( ! empty( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether there is a query string.
			return '';
		}
		if ( in_array( self::get_viewed_endpoint(), self::SIGNED_OUT_ENDPOINTS, true ) ) {
			return '';
		}
		$return_url = self::get_current_url();
		if ( ! self::is_account_url( $return_url ) ) {
			return '';
		}
		$url = \add_query_arg( self::SIGN_IN_RETURN_PARAM, rawurlencode( $return_url ), \home_url( '/' ) ) . '#' . self::SIGN_IN_MODAL_HASH;

		/**
		 * Filters where a signed-out reader who asks for My Account is sent to sign in.
		 * Return an empty string to keep the signed-out account page.
		 *
		 * @param string $url        The homepage URL that opens the sign-in modal.
		 * @param string $return_url The My Account URL the reader returns to after signing in.
		 */
		return (string) \apply_filters( 'newspack_my_account_sign_in_redirect_url', $url, $return_url );
	}

	/**
	 * Send a signed-out reader who asks for My Account to sign in on the homepage.
	 */
	public static function redirect_signed_out_reader_to_sign_in(): void {
		$url = self::get_sign_in_redirect_url();
		if ( '' === $url ) {
			return;
		}
		// The redirect depends on the sign-in cookie, so no browser or proxy may keep it.
		\nocache_headers();
		\wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Get the My Account URL a reader sent to sign in on the homepage returns to.
	 *
	 * @return string The account URL, or '' if this is not such a request.
	 */
	public static function get_sign_in_return_url(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only; the URL is validated below.
		if ( ! \is_front_page() || empty( $_GET[ self::SIGN_IN_RETURN_PARAM ] ) || ! is_string( $_GET[ self::SIGN_IN_RETURN_PARAM ] ) ) {
			return '';
		}
		$url = \sanitize_url( \wp_unslash( $_GET[ self::SIGN_IN_RETURN_PARAM ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return self::is_account_url( $url ) ? $url : '';
	}

	/**
	 * Send a reader who is signed in by the time they reach the homepage, such
	 * as one who opened a magic link sent from the modal, on to the account
	 * page they asked for.
	 */
	public static function return_signed_in_reader_to_account(): void {
		if ( ! \is_user_logged_in() ) {
			return;
		}
		$url = self::get_sign_in_return_url();
		if ( '' === $url ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- passed on so the account page can record the magic link sign-in.
		$auth_result = isset( $_GET[ Magic_Link::AUTH_ACTION_RESULT ] ) ? \sanitize_text_field( \wp_unslash( $_GET[ Magic_Link::AUTH_ACTION_RESULT ] ) ) : '';
		if ( in_array( $auth_result, [ '0', '1' ], true ) ) {
			$url = \add_query_arg( Magic_Link::AUTH_ACTION_RESULT, $auth_result, $url );
		}
		\wp_safe_redirect( $url );
		exit;
	}

	/**
	 * The link beside Sign out that leaves My Account. It goes to the homepage
	 * until the reader-activation script finds a story the reader came from
	 * in this tab, and then reads `story_label` and goes back to that story.
	 *
	 * @return array{url: string, label: string, story_label: string}
	 */
	public static function get_exit_link(): array {
		return [
			'url'         => \home_url( '/' ),
			'label'       => \__( 'Go to homepage', 'newspack-plugin' ),
			'story_label' => \_x( 'Continue reading', 'My Account link back to the story the reader came from', 'newspack-plugin' ),
		];
	}

	/**
	 * What the current page view means for My Account's exit link: a story is
	 * remembered as the one to return to, account and checkout pages and the
	 * homepage a reader signs in on for My Account keep whatever was
	 * remembered, and any other page forgets it. It depends only
	 * on the URL, since pages that are cached for everyone carry it.
	 *
	 * @return string 'story', 'keep' or 'forget'.
	 */
	public static function get_exit_link_page_role(): string {
		if ( self::is_account_page() || ( function_exists( 'is_checkout' ) && \is_checkout() ) || '' !== self::get_sign_in_return_url() ) {
			return 'keep';
		}
		/**
		 * Filters the post types whose single views count as a story My Account's exit link returns to.
		 *
		 * @param string[] $post_types Post types. Default `[ 'post' ]`.
		 */
		$story_post_types = (array) \apply_filters( 'newspack_my_account_exit_link_story_post_types', [ 'post' ] );
		return \is_singular( $story_post_types ) ? 'story' : 'forget';
	}

	/**
	 * The address of the story being viewed, for My Account's exit link to
	 * return to: its permalink on this site, without the query arguments that
	 * open a checkout or finish a sign-in, so returning never repeats them.
	 * Not the canonical URL, which can point at another site, such as the
	 * origin of a post distributed across a Newspack Network.
	 *
	 * @return string The story's URL, or an empty string when this page is not a story.
	 */
	public static function get_exit_link_story_url(): string {
		if ( 'story' !== self::get_exit_link_page_role() ) {
			return '';
		}
		return (string) \get_permalink( \get_queried_object_id() );
	}

	/**
	 * Get the URL for a My Account endpoint.
	 *
	 * @param string $endpoint Endpoint slug. Empty string returns the base
	 *                         account page URL.
	 * @param string $value    Optional endpoint value (e.g. a subscription ID).
	 * @return string URL, or empty string if the page is not set.
	 */
	public static function get_endpoint_url( string $endpoint = '', string $value = '' ): string {
		if ( self::woocommerce_owns_shell() ) {
			if ( '' === $endpoint || 'dashboard' === $endpoint ) {
				return \wc_get_account_endpoint_url( 'dashboard' );
			}
			return \wc_get_endpoint_url( $endpoint, $value, \wc_get_page_permalink( 'myaccount' ) );
		}

		$page_id = self::get_page_id();
		if ( ! $page_id ) {
			return '';
		}
		$permalink = \get_permalink( $page_id );
		if ( ! $permalink || '' === $endpoint ) {
			return $permalink ? $permalink : '';
		}

		if ( \get_option( 'permalink_structure' ) ) {
			$url = \trailingslashit( $permalink ) . $endpoint;
			if ( '' !== $value ) {
				$url .= '/' . $value;
			}
			return \user_trailingslashit( $url );
		}
		return \add_query_arg( $endpoint, $value, $permalink );
	}

	/**
	 * Get the registered endpoint slugs => labels for the native shell.
	 *
	 * Core tabs plus any integration-declared endpoints. Filterable so
	 * integrations and sites can extend the set.
	 *
	 * @return array<string,string> slug => label.
	 */
	public static function get_endpoints(): array {
		$endpoints = [
			self::ENDPOINT_EDIT_ACCOUNT   => \__( 'Account settings', 'newspack-plugin' ),
			self::ENDPOINT_DELETE_ACCOUNT => \__( 'Delete account', 'newspack-plugin' ),
		];
		/**
		 * Filters the My Account endpoint slugs => labels (native shell).
		 *
		 * @param array<string,string> $endpoints slug => label.
		 */
		return \apply_filters( 'newspack_my_account_endpoints', $endpoints );
	}

	/**
	 * Get the ordered set of navigation tabs (slug => label).
	 *
	 * Account settings first, then integration endpoints, then logout last. The
	 * dashboard and the delete-account endpoint are intentionally excluded:
	 * the base account URL redirects to Account settings, and account deletion
	 * lives within the Account settings screen.
	 *
	 * @return array<string,string>
	 */
	public static function get_tabs(): array {
		if ( self::reader_must_verify() ) {
			/**
			 * Filters the ordered My Account navigation tabs.
			 *
			 * @param array<string,string> $tabs slug => label.
			 */
			return \apply_filters(
				'newspack_my_account_tabs',
				[
					self::ENDPOINT_EDIT_ACCOUNT => \__( 'Account settings', 'newspack-plugin' ),
					'customer-logout'           => \__( 'Sign out', 'newspack-plugin' ),
				]
			);
		}
		$endpoints = self::get_endpoints();
		unset( $endpoints[ self::ENDPOINT_DELETE_ACCOUNT ] );
		$tabs = array_merge(
			$endpoints,
			[ 'customer-logout' => \__( 'Sign out', 'newspack-plugin' ) ]
		);
		/**
		 * Filters the ordered My Account navigation tabs.
		 *
		 * @param array<string,string> $tabs slug => label.
		 */
		return \apply_filters( 'newspack_my_account_tabs', $tabs );
	}

	/**
	 * Register rewrite endpoints for the native shell.
	 */
	public static function register_endpoints(): void {
		$slugs = array_keys( self::get_endpoints() );
		foreach ( $slugs as $slug ) {
			\add_rewrite_endpoint( $slug, EP_PAGES );
		}

		$current = $slugs;
		sort( $current );
		$previous = \get_option( self::ENDPOINTS_OPTION, [] );
		if ( ! is_array( $previous ) ) {
			$previous = [];
		}
		sort( $previous );
		if ( $current !== $previous ) {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- only fires when the slug set changes.
			\flush_rewrite_rules( false );
			\update_option( self::ENDPOINTS_OPTION, $current );
		}
	}

	/**
	 * Add the endpoint slugs to the public query vars.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public static function add_query_vars( array $vars ): array {
		foreach ( array_keys( self::get_endpoints() ) as $slug ) {
			$vars[] = $slug;
		}
		return $vars;
	}

	/**
	 * Get the current endpoint slug from the query, or '' for the dashboard.
	 *
	 * @return string
	 */
	public static function get_current_endpoint(): string {
		global $wp;
		foreach ( array_keys( self::get_endpoints() ) as $slug ) {
			if ( isset( $wp->query_vars[ $slug ] ) ) {
				return $slug;
			}
		}
		return '';
	}

	/**
	 * Register the [newspack_my_account] shortcode.
	 */
	public static function register_shortcode(): void {
		\add_shortcode( 'newspack_my_account', [ __CLASS__, 'render_page' ] );

		// The native account page reuses the existing WooCommerce account page,
		// whose content is the `[woocommerce_my_account]` shortcode. When
		// WooCommerce is inactive that shortcode is unregistered and would render
		// as raw text, so alias it to the native renderer. This makes the page
		// render natively regardless of the active page template (e.g. when a
		// logged-out/cached copy bypasses the page_template override).
		if ( ! self::woocommerce_owns_shell() ) {
			\add_shortcode( 'woocommerce_my_account', [ __CLASS__, 'render_page' ] );
		}
	}

	/**
	 * Use the blank My Account page template on the native account page.
	 *
	 * @param string $template Template path.
	 * @return string
	 */
	public static function page_template( $template ): string {
		if ( ! self::is_account_page() ) {
			return (string) $template;
		}
		if ( ! \is_user_logged_in() ) {
			// Logged-out readers get a stripped template: site header, the auth
			// form as content, and the site footer — no title, no sidebar.
			return NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/login.php';
		}
		return NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/my-account.php';
	}

	/**
	 * Render the My Account page body.
	 *
	 * Outputs the navigation and the content for the current endpoint. Used by
	 * the [newspack_my_account] shortcode and block when WooCommerce is absent.
	 *
	 * @return string Rendered HTML.
	 */
	public static function render_page(): string {
		if ( ! \is_user_logged_in() ) {
			// Mirror the WooCommerce account page: a logged-out visitor gets the
			// inline Reader Activation auth form (see login-form.php), not an
			// empty page.
			ob_start();
			echo '<div class="newspack-ui newspack-reader-auth__inline-wrapper">';
			Reader_Activation::render_auth_form( false );
			$footer = Reader_Activation::get_auth_footer();
			if ( $footer ) {
				echo '<p class="newspack-ui__font--xs">' . \wp_kses_post( $footer ) . '</p>';
			}
			echo '</div>';
			return ob_get_clean();
		}

		ob_start();
		echo '<div class="newspack-my-account newspack-ui">';
		echo '<div class="woocommerce">';
		self::render_navigation();
		echo '<div class="newspack-my-account__content woocommerce-MyAccount-content">';
		self::render_content();
		echo '</div>';
		echo '</div>';
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Render the native navigation menu, with the markup of the WooCommerce
	 * account page (templates/v1/navigation-menu.php) and native tab data.
	 */
	protected static function render_navigation(): void {
		$current        = self::get_current_endpoint();
		$tabs           = self::get_tabs();
		$sign_out_url   = '';
		$sign_out_label = '';
		if ( isset( $tabs['customer-logout'] ) ) {
			$sign_out_url   = \wp_logout_url( \home_url( '/' ) );
			$sign_out_label = $tabs['customer-logout'];
			unset( $tabs['customer-logout'] );
		}
		$back_link = self::get_exit_link();
		$nav_items = [];
		foreach ( $tabs as $slug => $label ) {
			$is_current  = ( $slug === $current ) || ( '' === $current && self::ENDPOINT_EDIT_ACCOUNT === $slug );
			$nav_items[] = [
				'url'        => self::get_endpoint_url( $slug ),
				'label'      => $label,
				'classes'    => 'woocommerce-MyAccount-navigation-link woocommerce-MyAccount-navigation-link--' . $slug . ( $is_current ? ' is-active' : '' ),
				'is_current' => $is_current,
			];
		}
		include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/navigation-menu.php';
	}

	/**
	 * Render the content for the current endpoint.
	 *
	 * Core endpoints render their own templates; the dashboard renders the
	 * default landing. Integration endpoints are rendered by the
	 * newspack_my_account_content action.
	 */
	public static function render_content(): void {
		if ( self::reader_must_verify() ) {
			include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/verify.php';
			return;
		}

		$endpoint = self::get_current_endpoint();

		switch ( $endpoint ) {
			case self::ENDPOINT_EDIT_ACCOUNT:
				self::render_account_settings();
				break;
			case self::ENDPOINT_DELETE_ACCOUNT:
				self::render_delete_account();
				break;
			case '':
				self::render_dashboard();
				break;
		}

		/**
		 * Fires when rendering My Account content for an endpoint. Integrations
		 * hook this to render their tab body when their slug is current.
		 *
		 * @param string $endpoint Current endpoint slug ('' for dashboard).
		 */
		\do_action( 'newspack_my_account_content', $endpoint );
	}

	/**
	 * Render the dashboard landing. Stub; refined in a later task.
	 */
	protected static function render_dashboard(): void {
		echo '<p>' . \esc_html__( 'Use the menu to view or change your account.', 'newspack-plugin' ) . '</p>';
	}

	/**
	 * Render the native account settings form: editable display name, a
	 * read-only email field (the native path has no email-change verification
	 * flow), the password form, and the delete-account section.
	 */
	protected static function render_account_settings(): void {
		if ( isset( $_GET[ WooCommerce_My_Account::DELETE_ACCOUNT_FORM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			self::render_delete_confirmation();
			return;
		}

		$user = \wp_get_current_user();
		if ( ! $user || ! $user->ID ) {
			return;
		}
		?>
		<section id="account-profile">
			<h4 class="newspack-ui__font--m newspack-ui__spacing-top--0"><?php \esc_html_e( 'Profile', 'newspack-plugin' ); ?></h4>
			<?php My_Account_Avatar::render_settings( $user ); ?>
			<form class="woocommerce-EditAccountForm edit-profile newspack-my-account__settings-form" action="" method="post">
				<p class="woocommerce-form-row form-row form-row-wide">
					<label for="account_display_name"><?php \esc_html_e( 'Display name', 'newspack-plugin' ); ?></label>
					<input type="text" class="woocommerce-Input input-text" name="account_display_name" id="account_display_name" value="<?php echo \esc_attr( $user->display_name ); ?>" />
				</p>
				<p class="woocommerce-form-row form-row form-row-wide">
					<label for="account_email"><?php \esc_html_e( 'Email address', 'newspack-plugin' ); ?></label>
					<input type="email" class="woocommerce-Input input-text" name="account_email" id="account_email" value="<?php echo \esc_attr( $user->user_email ); ?>" autocomplete="email" readonly disabled />
					<span class="newspack-ui__font--xs"><?php \esc_html_e( 'Your email address can\'t be changed here.', 'newspack-plugin' ); ?></span>
				</p>
				<?php
				/** Lets integrations add fields, mirroring the Woo template hook. */
				\do_action( 'newspack_woocommerce_edit_account_form_fields' );
				?>
				<p class="woocommerce-buttons-card">
					<?php \wp_nonce_field( 'newspack_my_account_save', 'newspack_my_account_save_nonce' ); ?>
					<input type="hidden" name="action" value="newspack_my_account_save_account" />
					<button type="submit" class="newspack-ui__button newspack-ui__button--primary"><?php \esc_html_e( 'Update profile', 'newspack-plugin' ); ?></button>
				</p>
			</form>
		</section>
		<?php
		$newspack_without_password = $user && true === Reader_Activation::is_reader_without_password( $user );
		?>
		<section id="account-password">
			<h4 class="newspack-ui__font--m"><?php \esc_html_e( 'Password', 'newspack-plugin' ); ?></h4>
			<form class="newspack-my-account__password-form" method="post" action="">
				<?php if ( ! $newspack_without_password ) : ?>
				<p class="woocommerce-form-row form-row form-row-wide">
					<label for="current_password"><?php \esc_html_e( 'Current password', 'newspack-plugin' ); ?>&nbsp;<span class="required">*</span></label>
					<input type="password" class="woocommerce-Input input-text" name="current_password" id="current_password" autocomplete="current-password" required />
				</p>
				<?php endif; ?>
				<p class="woocommerce-form-row form-row form-row-wide">
					<label for="password_1"><?php \esc_html_e( 'New password', 'newspack-plugin' ); ?>&nbsp;<span class="required">*</span></label>
					<input type="password" class="woocommerce-Input input-text" name="password_1" id="password_1" autocomplete="new-password" required />
				</p>
				<p class="woocommerce-form-row form-row form-row-wide">
					<label for="password_2"><?php \esc_html_e( 'Re-enter new password', 'newspack-plugin' ); ?>&nbsp;<span class="required">*</span></label>
					<input type="password" class="woocommerce-Input input-text" name="password_2" id="password_2" autocomplete="new-password" required />
				</p>
				<p class="woocommerce-buttons-card">
					<?php \wp_nonce_field( 'newspack_my_account_password', 'newspack_my_account_password_nonce' ); ?>
					<input type="hidden" name="action" value="newspack_my_account_save_password" />
					<button type="submit" class="newspack-ui__button newspack-ui__button--primary"><?php echo \esc_html( $newspack_without_password ? \__( 'Set password', 'newspack-plugin' ) : \__( 'Update password', 'newspack-plugin' ) ); ?></button>
				</p>
			</form>
		</section>
		<section id="delete-account">
			<h4 class="newspack-ui__font--m is-destructive"><?php \esc_html_e( 'Delete account', 'newspack-plugin' ); ?></h4>
			<p><?php \esc_html_e( 'Deletes your account and all your data. You can\'t undo this.', 'newspack-plugin' ); ?></p>
			<p class="woocommerce-buttons-card">
				<a class="newspack-ui__button newspack-ui__button--destructive" href="<?php echo \esc_url( self::get_endpoint_url( self::ENDPOINT_DELETE_ACCOUNT ) ); ?>"><?php \esc_html_e( 'Delete account', 'newspack-plugin' ); ?></a>
			</p>
		</section>
		<?php
		if ( \class_exists( 'Newspack\My_Account_UI_V1' ) && \method_exists( 'Newspack\My_Account_UI_V1', 'delete_account_modal' ) ) {
			My_Account_UI_V1::delete_account_modal();
		}
	}

	/**
	 * Render the message for a deletion link that was refused.
	 *
	 * A valid link from the account-deletion email deletes the account on
	 * `template_redirect` (see WooCommerce_My_Account::handle_delete_account()),
	 * so a request that still carries the link's parameters could not be used.
	 */
	protected static function render_delete_confirmation(): void {
		echo '<p>' . \esc_html__( "This link has expired or can't be used. Select Delete account to request a new one.", 'newspack-plugin' ) . '</p>';
	}

	/**
	 * Render the native delete-account confirmation tab.
	 */
	protected static function render_delete_account(): void {
		?>
		<section id="delete-account-confirm">
			<h4 class="newspack-ui__font--m is-destructive"><?php \esc_html_e( 'Delete account', 'newspack-plugin' ); ?></h4>
			<p><?php \esc_html_e( 'We\'ll email you a link. Your account is deleted when you open it, and you can\'t undo this.', 'newspack-plugin' ); ?></p>
			<form method="post" action="">
				<?php \wp_nonce_field( 'newspack_my_account_delete', 'newspack_my_account_delete_nonce' ); ?>
				<input type="hidden" name="action" value="newspack_my_account_request_delete" />
				<button type="submit" class="newspack-ui__button newspack-ui__button--destructive"><?php \esc_html_e( 'Request account deletion', 'newspack-plugin' ); ?></button>
			</form>
		</section>
		<?php
	}
}

My_Account::init();
