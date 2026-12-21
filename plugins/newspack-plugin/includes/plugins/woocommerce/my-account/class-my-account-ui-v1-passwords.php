<?php
/**
 * "Reset Password" functionality for Newspack "My Account" UI v1.x.x.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Reader_Activation;
use Newspack\Newspack_UI;

defined( 'ABSPATH' ) || exit;

/**
 * Newspack "My Account" customizations v1.x.x.
 */
class My_Account_UI_V1_Passwords {
	const RESET_PASSWORD_ACTION     = 'newspack_my_account_reset_password';
	const RESET_PASSWORD_URL_PARAM  = 'newspack-reset-password';
	const CHANGE_PASSWORD_URL_PARAM = 'change-password';
	const PASSWORD_SECTION_ID       = 'account-password';

	/**
	 * User meta holding when the reader arrived from their emailed reset link. The URL's
	 * nonce alone can't prove that: it stays valid for a day, in browser history too.
	 */
	const RESET_FLOW_META = 'np_reset_password_flow';

	/**
	 * How long after following the emailed link the reader can set a new password
	 * without the current one.
	 */
	const RESET_FLOW_TTL = HOUR_IN_SECONDS;

	/**
	 * Inputs of the change password form, in the order they appear.
	 */
	const PASSWORD_FIELDS = [ 'current_password', 'password_1', 'password_2' ];

	/**
	 * Errors from this request's change password submission: messages keyed by input ID.
	 *
	 * @var string[][]
	 */
	private static array $field_errors = [];

	/**
	 * Error notices the field errors replace, removed once WooCommerce has
	 * counted them to stop the change.
	 *
	 * @var string[]
	 */
	private static array $replaced_notices = [];

	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init() {
		\add_action( 'wp_loaded', [ __CLASS__, 'maybe_generate_password_reset_key' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_reset_password_link' ], 11 );
		\add_filter( 'validate_password_reset', [ __CLASS__, 'validate_password_reset' ], 10, 2 );
		\add_action( 'validate_password_reset', [ __CLASS__, 'collect_field_errors' ], PHP_INT_MAX, 2 );
		\add_action( 'template_redirect', [ __CLASS__, 'move_field_errors_inline' ], PHP_INT_MAX );
		\add_action( 'wp_loaded', [ __CLASS__, 'maybe_password_reset_success' ] );
		\add_action( 'newspack_woocommerce_after_edit_account_form', [ __CLASS__, 'add_reset_password_modal' ] );
		\add_filter( 'woocommerce_lost_password_message', [ __CLASS__, 'lost_password_message' ] );
		\add_action( 'password_reset', [ __CLASS__, 'end_reset_flow' ] );
	}

	/**
	 * Put the second sentence of WooCommerce's lost password instructions on its own line.
	 * A customized message, and WooCommerce's translation on a site whose language does not have these
	 * strings translated yet, are left as they are.
	 *
	 * @param string $message The message, already escaped.
	 *
	 * @return string
	 */
	public static function lost_password_message( $message ) {
		if ( \esc_html__( 'Lost your password? Please enter your username or email address. You will receive a link to create a new password via email.', 'woocommerce' ) !== $message ) {
			return $message;
		}
		$first = \esc_html__( 'Lost your password? Please enter your username or email address.', 'newspack-plugin' );
		if ( ! str_starts_with( \determine_locale(), 'en' ) && 'Lost your password? Please enter your username or email address.' === $first ) {
			return $message;
		}
		return $first . '<br />' . \esc_html__( 'You will receive a link to create a new password via email.', 'newspack-plugin' );
	}

	/**
	 * URL of the Account settings page.
	 *
	 * @return string
	 */
	public static function get_account_settings_url(): string {
		return My_Account::get_endpoint_url( My_Account::ENDPOINT_EDIT_ACCOUNT );
	}

	/**
	 * URL of the Password row on the Account settings page.
	 *
	 * @param bool $open Whether the change password form renders open, for readers
	 *                   whose browser does not run the page's scripts.
	 *
	 * @return string
	 */
	public static function get_password_section_url( bool $open = false ): string {
		$url = self::get_account_settings_url();
		if ( $open ) {
			$url = \add_query_arg( self::CHANGE_PASSWORD_URL_PARAM, '1', $url );
		}
		return $url . '#' . self::PASSWORD_SECTION_ID;
	}

	/**
	 * Whether the change password form renders open: when the reader asked for it
	 * through the URL, or when their submission failed. A successful change
	 * redirects, so a page rendered from the form's own POST carries its errors.
	 *
	 * @return bool
	 */
	public static function is_password_form_open(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether a form renders open.
		if ( ! empty( $_GET[ self::CHANGE_PASSWORD_URL_PARAM ] ) ) {
			return true;
		}
		$action = isset( $_POST['action'] ) ? \sanitize_text_field( \wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
		$nonce  = isset( $_POST['woocommerce-reset-password-nonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['woocommerce-reset-password-nonce'] ) ) : '';
		return self::RESET_PASSWORD_ACTION === $action && false !== \wp_verify_nonce( $nonce, 'reset_password' );
	}

	/**
	 * Whether the change password modal opens on load: when the reader asked for it
	 * through the URL, or their submission failed with errors that show under its
	 * fields. Other errors stay closed, so the page notice carrying them is in view.
	 *
	 * @return bool
	 */
	public static function opens_on_load(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether a modal opens.
		return ! empty( $_GET[ self::CHANGE_PASSWORD_URL_PARAM ] ) || ! empty( self::$field_errors );
	}

	/**
	 * Whether the reader can also sign in with a code sent to their email.
	 *
	 * @param \WP_User $user The reader.
	 *
	 * @return bool
	 */
	public static function can_sign_in_with_code( $user ): bool {
		return $user instanceof \WP_User && Magic_Link::can_magic_link( $user->ID ) && Magic_Link::is_otp_enabled( $user );
	}

	/**
	 * Intercept a password reset request from Account Settings page.
	 * The key must be generated before the user's password can be reset,
	 * but not before submitting the form, otherwise it will break the Forgot Password flow.
	 */
	public static function maybe_generate_password_reset_key() {
		// Only if the user is logged in and a reader.
		$user = \wp_get_current_user();
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( $user ) ) {
			return;
		}

		// Only if updating password from Account Settings page.
		$action = filter_input( INPUT_POST, 'action', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$nonce  = filter_input( INPUT_POST, 'woocommerce-reset-password-nonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( self::RESET_PASSWORD_ACTION !== $action || empty( $nonce ) || ! \wp_verify_nonce( $nonce, 'reset_password' ) ) {
			return;
		}

		// Only the reader's own emailed reset link proves they control the address, so a change
		// from Account settings doesn't verify it.
		if ( ! self::is_reset_flow() ) {
			\remove_action( 'password_reset', [ Reader_Activation::class, 'set_reader_verified' ] );
			\remove_action( 'password_reset', [ 'Newspack_Newsletters_Subscription', 'set_current_user_email_verified' ] );
		}

		// Generate a password reset key.
		$key   = \get_password_reset_key( $user );
		$login = $user->data->user_login;
		if ( \is_wp_error( $key ) ) {
			return;
		}

		// Pass the key and login to the posted data.
		$_POST['reset_key']   = $key;
		$_POST['reset_login'] = $login;
	}

	/**
	 * Check if the user has a valid password reset key.
	 *
	 * @return bool True if the user has a valid password reset key, false otherwise.
	 */
	public static function check_password_reset_key() {
		if ( isset( $_COOKIE[ 'wp-resetpass-' . COOKIEHASH ] ) && 0 < strpos( $_COOKIE[ 'wp-resetpass-' . COOKIEHASH ], ':' ) ) {  // @codingStandardsIgnoreLine
			list( $rp_id, $rp_key ) = array_map( 'wc_clean', explode( ':', \wp_unslash( $_COOKIE[ 'wp-resetpass-' . COOKIEHASH ] ), 2 ) ); // @codingStandardsIgnoreLine
			$userdata               = \get_userdata( absint( $rp_id ) );
			$rp_login               = $userdata ? $userdata->user_login : '';
			$user                   = \check_password_reset_key( $rp_key, $rp_login );

			// The cookie is client input, so a valid key for any other account must not count.
			if ( $user instanceof \WP_User && $user->ID === \get_current_user_id() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Redirect the user to the Account Settings page to reset their password via a custom modal.
	 */
	public static function redirect_reset_password_link() {
		// Only in My Account.
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}

		// Only if the user is logged in and a reader.
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( \wp_get_current_user() ) ) {
			return;
		}

		// Only if showing the password reset form.
		if ( empty( filter_input( INPUT_GET, 'show-reset-form', FILTER_VALIDATE_BOOLEAN ) ) ) {
			return;
		}

		// Only if the user has a valid password reset key.
		if ( ! self::check_password_reset_key() ) {
			return;
		}

		\update_user_meta( \get_current_user_id(), self::RESET_FLOW_META, time() );

		\wp_safe_redirect(
			\add_query_arg(
				self::RESET_PASSWORD_URL_PARAM,
				\wp_create_nonce( 'newspack_my_account_reset_password' ),
				self::get_account_settings_url()
			)
		);
		exit;
	}

	/**
	 * Validate new reader password before being saved.
	 *
	 * @param WP_Error $errors Errors object.
	 * @param WP_User  $user   The user object.
	 *
	 * @return array
	 */
	public static function validate_password_reset( $errors, $user ) {
		// Only if the user is logged in and a reader.
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( $user ) ) {
			return $errors;
		}

		// Only if updating password from Account Settings page.
		$action = filter_input( INPUT_POST, 'action', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( self::RESET_PASSWORD_ACTION !== $action ) {
			return $errors;
		}

		// The emailed reset flow has no current password to give.
		if ( self::is_reset_flow() ) {
			return $errors;
		}

		// Check if the current password is correct.
		$is_without_password = Reader_Activation::is_reader_without_password( $user );
		// The password is compared against a hash and never output, so it must not be
		// sanitized or unslashed: WooCommerce hashes the slashed $_POST value when saving
		// (see WC_Form_Handler::process_reset_password()), as does core's wp_signon().
		// Any escaping here (FILTER_SANITIZE_FULL_SPECIAL_CHARS turned `&` into `&amp;`)
		// makes a correct password fail. The nonce is verified by WooCommerce before the
		// `validate_password_reset` hook fires.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing
		$current_password = isset( $_POST['current_password'] ) && is_string( $_POST['current_password'] ) ? $_POST['current_password'] : '';
		if ( ! $is_without_password && empty( $current_password ) ) {
			$errors->add( 'missing_current_password', __( "Enter your current password to confirm it's you.", 'newspack-plugin' ) );
			return $errors;
		}
		$password_check = $is_without_password || \wp_check_password( $current_password, $user->data->user_pass, $user->ID );
		if ( ! $password_check ) {
			$errors->add( 'invalid_current_password', __( "That password didn't work. Try again, or use Forgot password if you can't remember it.", 'newspack-plugin' ) );
			return $errors;
		}

		return $errors;
	}

	/**
	 * Note which change password fields the submission's errors belong to. Runs
	 * last on `validate_password_reset`, inside WC_Form_Handler::process_reset_password(),
	 * which has already added its own checks as notices and adds these errors next.
	 *
	 * @param \WP_Error $errors Errors from the other validators.
	 * @param \WP_User  $user   The reader.
	 */
	public static function collect_field_errors( $errors, $user ): void {
		self::$field_errors     = [];
		self::$replaced_notices = [];

		if ( ! $errors instanceof \WP_Error || ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( $user ) || Reader_Activation::is_reader_without_password( $user ) ) {
			return;
		}
		$action = filter_input( INPUT_POST, 'action', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( self::RESET_PASSWORD_ACTION !== $action || self::is_reset_flow() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Compared as WooCommerce compares them; WooCommerce verified the nonce.
		$password_1 = isset( $_POST['password_1'] ) ? $_POST['password_1'] : '';
		$password_2 = isset( $_POST['password_2'] ) ? $_POST['password_2'] : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if ( empty( $password_1 ) ) {
			self::add_field_error( 'password_1', __( 'Enter a new password.', 'newspack-plugin' ), __( 'Please enter your password.', 'woocommerce' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own notice, matched to remove it.
		}
		if ( $password_1 !== $password_2 ) {
			self::add_field_error( 'password_2', __( 'Enter the same new password in both fields.', 'newspack-plugin' ), __( 'Passwords do not match.', 'woocommerce' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own notice, matched to remove it.
		}

		foreach ( $errors->get_error_codes() as $code ) {
			$field = self::get_field_for_error_code( (string) $code );
			if ( ! $field ) {
				continue;
			}
			foreach ( $errors->get_error_messages( $code ) as $message ) {
				self::add_field_error( $field, $message, $message );
			}
		}

		self::$field_errors = array_merge( array_intersect_key( array_flip( self::PASSWORD_FIELDS ), self::$field_errors ), self::$field_errors );
	}

	/**
	 * Record a field's error and the notice it replaces.
	 *
	 * @param string $field   Input ID.
	 * @param string $message Message shown under the field.
	 * @param string $notice  Notice the message replaces.
	 */
	private static function add_field_error( string $field, string $message, string $notice ): void {
		if ( ! in_array( $message, self::$field_errors[ $field ] ?? [], true ) ) {
			self::$field_errors[ $field ][] = $message;
		}
		self::$replaced_notices[] = $notice;
	}

	/**
	 * The change password input a `validate_password_reset` error is about, if any.
	 * Other plugins' password rules, whose codes name a password, go under New password.
	 *
	 * @param string $code Error code.
	 *
	 * @return string Input ID, or an empty string for errors that stay page notices.
	 */
	private static function get_field_for_error_code( string $code ): string {
		if ( in_array( $code, [ 'missing_current_password', 'invalid_current_password' ], true ) ) {
			return 'current_password';
		}
		if ( false === strpos( $code, 'password' ) ) {
			return '';
		}
		return false !== strpos( $code, 'mismatch' ) ? 'password_2' : 'password_1';
	}

	/**
	 * Remove the notices that now show under their fields. Runs on `template_redirect`,
	 * after every `wp_loaded` callback, so WC_Form_Handler::process_reset_password()
	 * has already counted them to stop the change. Runs last there, so a redirect
	 * earlier on the hook carries the notices to the next page instead of losing them.
	 */
	public static function move_field_errors_inline(): void {
		if ( empty( self::$replaced_notices ) || ! function_exists( 'wc_get_notices' ) || ! function_exists( 'wc_set_notices' ) ) {
			return;
		}
		$notices = \wc_get_notices();
		if ( empty( $notices['error'] ) || ! is_array( $notices['error'] ) ) {
			return;
		}
		$notices['error'] = array_values(
			array_filter(
				$notices['error'],
				function ( $notice ) {
					$message = is_array( $notice ) ? ( $notice['notice'] ?? '' ) : $notice;
					return ! in_array( $message, self::$replaced_notices, true );
				}
			)
		);
		if ( empty( $notices['error'] ) ) {
			unset( $notices['error'] );
		}
		\wc_set_notices( $notices );
	}

	/**
	 * Errors from this request's change password submission: messages keyed by input ID, in form order.
	 *
	 * @return string[][]
	 */
	public static function get_field_errors(): array {
		return self::$field_errors;
	}

	/**
	 * IDs of a change password input's error messages.
	 *
	 * @param string $field Input ID.
	 *
	 * @return string[]
	 */
	private static function get_field_error_ids( string $field ): array {
		$ids = [];
		foreach ( array_keys( self::$field_errors[ $field ] ?? [] ) as $index ) {
			$ids[] = $field . '-error' . ( $index ? '-' . ( $index + 1 ) : '' );
		}
		return $ids;
	}

	/**
	 * Print the attributes that tie a change password input to its errors, if it has any.
	 * After a failed change, focus starts at Current password, since the reload empties
	 * every field. It is described by every error on the form, so a screen reader
	 * announces them all on arrival, and looks invalid only when it has an error of its own.
	 *
	 * @param string $field    Input ID.
	 * @param bool   $in_modal Whether the input sits in the modal, whose script moves focus,
	 *                         rather than in the no-script form, which asks the browser to.
	 */
	private static function print_field_error_attributes( string $field, bool $in_modal ): void {
		if ( ! empty( self::$field_errors ) && self::PASSWORD_FIELDS[0] === $field ) {
			echo $in_modal ? 'data-autofocus ' : 'autofocus ';
			if ( isset( self::$field_errors[ $field ] ) ) {
				echo 'aria-invalid="true" ';
			}
			$ids = array_merge( ...array_map( [ __CLASS__, 'get_field_error_ids' ], array_keys( self::$field_errors ) ) );
			printf( 'aria-describedby="%s"', \esc_attr( implode( ' ', $ids ) ) );
			return;
		}
		if ( ! isset( self::$field_errors[ $field ] ) ) {
			return;
		}
		printf( 'aria-invalid="true" aria-describedby="%s"', \esc_attr( implode( ' ', self::get_field_error_ids( $field ) ) ) );
	}

	/**
	 * Print a change password input's error messages, if it has any, allowing
	 * the markup a WooCommerce notice would.
	 *
	 * @param string $field Input ID.
	 */
	private static function print_field_error( string $field ): void {
		if ( ! isset( self::$field_errors[ $field ] ) ) {
			return;
		}
		foreach ( self::get_field_error_ids( $field ) as $index => $id ) {
			?>
			<span id="<?php echo \esc_attr( $id ); ?>" class="newspack-ui__inline-error" data-password-field-error><?php Newspack_UI::print_notice_icon( 'error' ); ?><?php echo function_exists( 'wc_kses_notice' ) ? \wc_kses_notice( self::$field_errors[ $field ][ $index ] ) : \wp_kses_post( self::$field_errors[ $field ][ $index ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<?php
		}
	}

	/**
	 * Whether this request continues the current reader's emailed password reset: the URL
	 * carries the nonce redirect_reset_password_link() issued after checking the reader's
	 * own reset key, within an hour of that check, and the password hasn't been set since.
	 *
	 * @return bool
	 */
	public static function is_reset_flow(): bool {
		$user_id = \get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		$reset_password = filter_input( INPUT_GET, self::RESET_PASSWORD_URL_PARAM, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! $reset_password || ! \wp_verify_nonce( $reset_password, 'newspack_my_account_reset_password' ) ) {
			return false;
		}
		$started = (int) \get_user_meta( $user_id, self::RESET_FLOW_META, true );
		return $started > 0 && ( time() - $started ) < self::RESET_FLOW_TTL;
	}

	/**
	 * Close the reset flow once the password changes, so its link can't be used again.
	 *
	 * @param \WP_User $user The user whose password was reset.
	 */
	public static function end_reset_flow( $user ) {
		if ( $user instanceof \WP_User ) {
			\delete_user_meta( $user->ID, self::RESET_FLOW_META );
		}
	}

	/**
	 * Display a success notice if the password was updated.
	 */
	public static function maybe_password_reset_success() {
		if ( \is_user_logged_in() && filter_input( INPUT_GET, 'password-reset', FILTER_VALIDATE_BOOLEAN ) ) {
			My_Account::add_notice( __( 'Password updated.', 'newspack-plugin' ), 'success' );
		}
	}

	/**
	 * Markup of the change password form's inputs and hidden fields, for the modal
	 * and for the form shown to browsers without scripts.
	 *
	 * @param bool $in_modal Whether the inputs sit in the modal.
	 *
	 * @return string
	 */
	private static function get_change_password_fields( bool $in_modal ): string {
		$reset_url = '?' . WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM . '=' . \wp_create_nonce( WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM );
		$required  = '&nbsp;<span class="required" aria-hidden="true">*</span><span class="screen-reader-text">' . \esc_html__( 'Required', 'newspack-plugin' ) . '</span>';
		$inputs    = [
			'current_password' => [ \__( 'Current password', 'newspack-plugin' ), 'current-password' ],
			'password_1'       => [ \__( 'New password', 'newspack-plugin' ), 'new-password' ],
			'password_2'       => [ \__( 'Re-enter new password', 'newspack-plugin' ), 'new-password' ],
		];
		ob_start();
		?>
		<input type="text" autocomplete="username" value="<?php echo \esc_attr( \wp_get_current_user()->user_email ); ?>" hidden disabled />
		<?php
		foreach ( $inputs as $id => [ $label, $autocomplete ] ) :
			?>
			<div class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
				<?php if ( 'current_password' === $id ) : ?>
				<span class="newspack-ui__label-row newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--justify-between newspack-ui__stack--align-baseline newspack-ui__stack--gap-2 newspack-ui__spacing-bottom--1">
					<label for="<?php echo \esc_attr( $id ); ?>"><?php echo \esc_html( $label ); ?><?php echo $required; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
					<a id="newspack-my-account__reset-password" class="newspack-ui__link newspack-ui--block-on-interaction" href="<?php echo \esc_url( $reset_url ); ?>"><?php \esc_html_e( 'Forgot password', 'newspack-plugin' ); ?></a>
				</span>
				<?php else : ?>
				<label for="<?php echo \esc_attr( $id ); ?>"><?php echo \esc_html( $label ); ?><?php echo $required; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
				<?php endif; ?>
				<div class="newspack-ui__password-field">
					<input
						type="password"
						class="woocommerce-Input--text input-text"
						name="<?php echo \esc_attr( $id ); ?>"
						id="<?php echo \esc_attr( $id ); ?>"
						autocomplete="<?php echo \esc_attr( $autocomplete ); ?>"
						<?php self::print_field_error_attributes( $id, $in_modal ); ?>
						required
						aria-required="true"
					/>
					<?php Newspack_UI::print_password_toggle(); ?>
				</div>
				<?php self::print_field_error( $id ); ?>
			</div>
			<?php
		endforeach;
		\do_action( 'newspack_woocommerce_resetpassword_form' );
		?>
		<input type="hidden" name="wc_reset_password" value="true" />
		<input type="hidden" name="action" value="<?php echo \esc_attr( self::RESET_PASSWORD_ACTION ); ?>" />
		<?php \wp_nonce_field( 'reset_password', 'woocommerce-reset-password-nonce' ); ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Print the form that changes the password, for browsers without scripts. The
	 * modal below replaces it for the rest.
	 */
	public static function print_change_password_noscript_form(): void {
		?>
		<noscript>
			<form method="post" action="<?php echo \esc_url( self::get_account_settings_url() ); ?>" id="newspack-my-account__password-form" class="woocommerce-ResetPassword lost_reset_password newspack-my-account__password-form">
				<?php echo self::get_change_password_fields( false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<p class="woocommerce-buttons-card">
					<button type="submit" class="woocommerce-Button button primary newspack-ui__button--wide-on-mobile" value="<?php \esc_attr_e( 'Save', 'newspack-plugin' ); ?>"><?php \esc_html_e( 'Save password', 'newspack-plugin' ); ?></button>
					<a class="newspack-ui__button newspack-ui__button--outline" href="<?php echo \esc_url( self::get_password_section_url() ); ?>"><?php \esc_html_e( 'Cancel', 'newspack-plugin' ); ?></a>
				</p>
			</form>
		</noscript>
		<?php
	}

	/**
	 * Print the modal that changes the password. It renders closed, so browsers
	 * without scripts never show it; the account settings script opens it on load
	 * when opens_on_load() says so.
	 */
	public static function print_change_password_modal(): void {
		Newspack_UI::generate_modal(
			[
				'id'              => 'change-password',
				'title'           => __( 'Change password', 'newspack-plugin' ),
				'content'         => self::get_change_password_fields( true ),
				'content_is_safe' => true,
				'size'            => 'small',
				'form'            => 'POST',
				'form_action'     => self::get_account_settings_url(),
				'form_class'      => 'woocommerce-ResetPassword lost_reset_password',
				'actions'         => [
					'continue' => [
						'label' => __( 'Save password', 'newspack-plugin' ),
						'type'  => 'primary',
					],
					'cancel'   => [
						'label'  => __( 'Cancel', 'newspack-plugin' ),
						'type'   => 'outline',
						'action' => 'close',
					],
				],
			]
		);
	}

	/**
	 * Display a modal to reset the user's password.
	 */
	public static function add_reset_password_modal() {
		// Only if the user is logged in and a reader.
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( \wp_get_current_user() ) ) {
			return;
		}

		// If the user has clicked the button from the reset password email, show the modal.
		if ( ! self::is_reset_flow() ) {
			return;
		}

		ob_start();
		?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-5">
			<div>
				<label for="password_1"><?php esc_html_e( 'New password', 'newspack-plugin' ); ?>&nbsp;<span class="required" aria-hidden="true">*</span><span class="screen-reader-text"><?php esc_html_e( 'Required', 'newspack-plugin' ); ?></span></label>
				<div class="newspack-ui__password-field">
					<input
						type="password"
						class="woocommerce-Input--text input-text"
						name="password_1"
						id="password_1"
						autocomplete="new-password"
						required
						aria-required="true"
					/>
					<?php Newspack_UI::print_password_toggle(); ?>
				</div>
			</div>
			<div>
				<label for="password_2"><?php esc_html_e( 'Re-enter new password', 'newspack-plugin' ); ?>&nbsp;<span class="required" aria-hidden="true">*</span><span class="screen-reader-text"><?php esc_html_e( 'Required', 'newspack-plugin' ); ?></span></label>
				<div class="newspack-ui__password-field">
					<input
						type="password"
						class="woocommerce-Input--text input-text"
						name="password_2"
						id="password_2"
						autocomplete="new-password"
						required
						aria-required="true"
					/>
					<?php Newspack_UI::print_password_toggle(); ?>
				</div>
			</div>
		</div>

		<?php do_action( 'newspack_woocommerce_resetpassword_form' ); ?>

		<input type="hidden" name="wc_reset_password" value="true" />
		<input type="hidden" name="action" value="<?php echo \esc_attr( self::RESET_PASSWORD_ACTION ); ?>" />

		<?php wp_nonce_field( 'reset_password', 'woocommerce-reset-password-nonce' ); ?>

		<?php
		$content = ob_get_clean();
		$user    = \wp_get_current_user();
		$action  = filter_input( INPUT_POST, 'action', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		Newspack_UI::generate_modal(
			[
				'id'         => 'reset-password-modal',
				'title'      => Reader_Activation::is_reader_without_password( $user ) ? __( 'Add a password', 'newspack-plugin' ) : __( 'Reset password', 'newspack-plugin' ),
				'content'    => $content,
				'size'       => 'small',
				'form'       => 'POST',
				'form_class' => 'lost_reset_password',
				'state'      => self::RESET_PASSWORD_ACTION === $action ? 'closed' : 'open',
				'actions'    => [
					'continue' => [
						'label' => __( 'Save password', 'newspack-plugin' ),
						'type'  => 'primary',
					],
					'cancel'   => [
						'label'  => __( 'Cancel', 'newspack-plugin' ),
						'type'   => 'outline',
						'action' => 'close',
					],
				],
			]
		);
	}
}
My_Account_UI_V1_Passwords::init();
