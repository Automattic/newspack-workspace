<?php
/**
 * Tests for the Account settings page: its name, its save notice and its form.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Donations;
use Newspack\My_Account_UI_V1;
use Newspack\My_Account_UI_V1_Passwords;
use Newspack\Reader_Activation;
use Newspack\Reader_Data;
use Newspack\WooCommerce_My_Account;
use Newspack\WooCommerce_Products;

require_once __DIR__ . '/../mocks/wc-mocks.php';
require_once __DIR__ . '/../mocks/wcs-gifting-mock.php';

/**
 * Test the Account settings page.
 */
class Newspack_Test_My_Account_Account_Settings extends WP_UnitTestCase {
	/**
	 * Non-donation subscription product ID.
	 */
	const DIGITAL = 9203;

	/**
	 * Monthly donation product ID.
	 */
	const DONATION_MONTHLY = 9201;

	/**
	 * Start each test without gifts; the stub's store is shared across classes.
	 */
	public function set_up() {
		parent::set_up();
		WCS_Gifting::$recipients = [];
	}

	/**
	 * Leave no gifts, subscriptions or cached lists behind for later classes.
	 */
	public function tear_down() {
		global $subscriptions_database;
		$subscriptions_database  = [];
		WCS_Gifting::$recipients = [];
		My_Account_Donations::reset_cache();
		$this->set_field_errors( [] );
		$_POST = [];
		$_GET  = [];
		parent::tear_down();
	}

	/**
	 * A signed-in reader.
	 *
	 * @param bool $without_password Whether the reader signs in without a password.
	 *
	 * @return WP_User
	 */
	private function sign_in_reader( bool $without_password = false ): WP_User {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $user_id, Reader_Activation::READER, true );
		if ( $without_password ) {
			update_user_meta( $user_id, Reader_Activation::WITHOUT_PASSWORD, true );
		}
		wp_set_current_user( $user_id );
		return get_userdata( $user_id );
	}

	/**
	 * The opening tag of the first element matching a pattern.
	 *
	 * @param string $pattern Regular expression matching the whole tag.
	 * @param string $html    Rendered markup.
	 *
	 * @return string
	 */
	private function tag( string $pattern, string $html ): string {
		$this->assertMatchesRegularExpression( $pattern, $html );
		preg_match( $pattern, $html, $match );
		return $match[0];
	}

	/**
	 * The change password modal's markup.
	 *
	 * @param string $html Rendered template.
	 *
	 * @return string
	 */
	private function get_modal( string $html ): string {
		return $this->tag( '#<dialog id="newspack-my-account__change-password".*?</dialog>#s', $html );
	}

	/**
	 * Render the Account settings template for a user, without the whitespace
	 * between tags.
	 *
	 * @param WP_User $user User whose settings are shown.
	 *
	 * @return string
	 */
	private function render_template( WP_User $user ): string {
		ob_start();
		include NEWSPACK_ABSPATH . 'includes/plugins/woocommerce/my-account/templates/v1/account-settings.php';
		return preg_replace( [ '/>\s+/', '/\s+</' ], [ '>', '<' ], ob_get_clean() );
	}

	/**
	 * The browser tab names the page as the menu and heading do.
	 */
	public function test_edit_account_title_matches_menu() {
		$this->assertSame( 'Account settings', apply_filters( 'woocommerce_endpoint_edit-account_title', 'Account details', 'edit-account', '' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WooCommerce's hook name.
	}

	/**
	 * WooCommerce's notice for a saved account form is replaced; other notices are
	 * left alone.
	 */
	public function test_account_saved_notice_names_the_profile() {
		$this->assertSame( 'Profile updated.', WooCommerce_My_Account::filter_account_saved_notice( 'Account details changed successfully.' ) );
		$this->assertSame( 'Address changed successfully.', WooCommerce_My_Account::filter_account_saved_notice( 'Address changed successfully.' ) );
	}

	/**
	 * The native shell names the endpoint Account settings, in the menu and while
	 * the reader still has to verify their email.
	 */
	public function test_native_labels_say_account_settings() {
		$this->assertSame( 'Account settings', My_Account::get_endpoints()[ My_Account::ENDPOINT_EDIT_ACCOUNT ] );
		$this->assertSame( 'Account settings', My_Account::get_tabs()[ My_Account::ENDPOINT_EDIT_ACCOUNT ] );
	}

	/**
	 * First and last name are optional on save, so they are not announced as
	 * required; Email address is, and its label says so the way the password
	 * labels do, tied to the field a reader types in, unless a pending change
	 * has locked the field.
	 */
	public function test_required_markers_match_what_saving_requires() {
		$user = get_userdata( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		wp_set_current_user( $user->ID );
		$html = $this->render_template( $user );

		preg_match( '/<input[^>]*id="account_first_name"[^>]*>/', $html, $first_name );
		preg_match( '/<input[^>]*id="account_last_name"[^>]*>/', $html, $last_name );
		$this->assertStringNotContainsString( 'aria-required', $first_name[0] );
		$this->assertStringNotContainsString( 'aria-required', $last_name[0] );
		$this->assertStringContainsString(
			'<label for="newspack_account_email">Email address&nbsp;<span class="required" aria-hidden="true">*</span><span class="screen-reader-text">Required</span></label>',
			$html
		);
		preg_match( '/<input[^>]*id="newspack_account_email"[^>]*>/', $html, $email );
		$this->assertMatchesRegularExpression( '/\srequired\s/', $email[0] );
		$this->assertStringContainsString( 'aria-required="true"', $email[0] );

		update_user_meta(
			$user->ID,
			WooCommerce_My_Account::PENDING_EMAIL_CHANGE_TOKENS_META,
			[
				'from'    => $user->user_email,
				'email'   => 'new@example.test',
				'verify'  => 'verify-token',
				'cancel'  => 'cancel-token',
				'expires' => time() + HOUR_IN_SECONDS,
			]
		);
		$html = $this->render_template( $user );
		delete_user_meta( $user->ID, WooCommerce_My_Account::PENDING_EMAIL_CHANGE_TOKENS_META );
		$this->assertStringContainsString( '<label for="newspack_account_email">Email address</label>', $html, 'A pending change locks the field, so it is not marked required.' );
		preg_match( '/<input[^>]*id="newspack_account_email"[^>]*>/', $html, $email );
		$this->assertStringContainsString( 'disabled', $email[0] );
		$this->assertDoesNotMatchRegularExpression( '/\srequired\s/', $email[0] );
		$this->assertStringNotContainsString( 'aria-required', $email[0] );

		add_filter( 'newspack_email_change_enabled', '__return_false' );
		$html = $this->render_template( $user );
		remove_filter( 'newspack_email_change_enabled', '__return_false' );
		$this->assertStringContainsString( '<label for="account_email_display">Email address</label>', $html );
	}

	/**
	 * The profile fields sit in one bordered card with one Save profile button,
	 * and keep the field names and action WooCommerce saves them with.
	 */
	public function test_profile_fields_sit_in_one_card() {
		$user = get_userdata( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		wp_set_current_user( $user->ID );
		$html = $this->render_template( $user );

		$this->assertMatchesRegularExpression(
			'#<section id="account-profile"[^>]*><div class="newspack-ui__box newspack-ui__box--border newspack-my-account__profile-card"><h2 class="newspack-ui__font--m">Profile</h2><form class="woocommerce-EditAccountForm edit-profile"#',
			$html
		);
		$card = substr( $html, strpos( $html, 'newspack-my-account__profile-card' ) );
		$card = substr( $card, 0, strpos( $card, '</section>' ) );
		foreach ( [ 'account_first_name', 'account_last_name', 'account_display_name', 'newspack_account_email', 'save-account-details-nonce' ] as $field ) {
			$this->assertStringContainsString( 'name="' . $field . '"', $card );
		}
		$this->assertStringContainsString( '<input type="hidden" name="action" value="save_account_details" />', $card );
		$this->assertSame( 1, substr_count( $card, 'type="submit"' ) );
		$this->assertStringContainsString( '>Save profile</button>', $card );
		$this->assertStringNotContainsString( 'Update profile', $html );
	}

	/**
	 * The Password card offers a Change password link that falls back to the
	 * no-script form, and the fields live in a closed modal whose Cancel doesn't
	 * submit it.
	 */
	public function test_password_modal_starts_closed() {
		$user = $this->sign_in_reader();
		$html = $this->render_template( $user );

		$toggle = $this->tag( '/<a[^>]*data-change-password-toggle[^>]*>/', $html );
		$this->assertStringContainsString( My_Account_UI_V1_Passwords::CHANGE_PASSWORD_URL_PARAM . '=1', $toggle );
		$this->assertStringContainsString( 'newspack-ui__button--small', $toggle );
		$this->assertStringContainsString( '>Change password</a>', $html );
		$this->assertStringContainsString( 'You sign in with a password. You can also use a code we email you.', $html );
		$this->assertMatchesRegularExpression( '#<a[^>]*data-change-password-toggle[^>]*>Change password</a></div><dialog#', $html );

		$modal = $this->tag( '/<dialog id="newspack-my-account__change-password"[^>]*>/', $html );
		$this->assertStringContainsString( 'data-state="closed"', $modal );
		$modal_html = $this->get_modal( $html );
		$this->assertStringContainsString( '<h2>Change password</h2>', $modal_html );
		$this->assertStringContainsString( 'newspack-ui__modal--small', $html );
		foreach ( [ 'current_password', 'password_1', 'password_2', 'woocommerce-reset-password-nonce' ] as $field ) {
			$this->assertStringContainsString( 'name="' . $field . '"', $modal_html );
		}
		$this->assertStringContainsString( 'value="newspack_my_account_reset_password"', $modal_html );
		$this->assertStringContainsString( 'Save password</span></button>', $modal_html );
		$this->assertMatchesRegularExpression( '#<button type="button" class="[^"]*newspack-ui__modal__close[^"]*"[^>]*><span>Cancel</span></button>#', $modal_html );
		$this->assertStringContainsString( '>Forgot password</a>', $modal_html );

		$this->assertStringNotContainsString( 'data-open-on-load', $toggle );
		$this->assertStringNotContainsString( '<noscript>', $html );
	}

	/**
	 * Forgot password in the modal carries the nonce the reset request handler
	 * checks, under the parameter it reads.
	 */
	public function test_forgot_password_link_passes_the_reset_request_check() {
		$link = $this->tag( '/<a id="newspack-my-account__reset-password"[^>]*>/', $this->get_modal( $this->render_template( $this->sign_in_reader() ) ) );
		$this->assertMatchesRegularExpression( '/href="\?' . preg_quote( WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM, '/' ) . '=[^"&]+"/', $link );
		preg_match( '/href="\?' . preg_quote( WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM, '/' ) . '=([^"&]+)"/', $link, $nonce );
		$this->assertNotFalse( wp_verify_nonce( $nonce[1], WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM ) );
	}

	/**
	 * The form names the account for password managers, so they update the saved
	 * password, without a field anyone sees, reaches or submits.
	 */
	public function test_password_form_names_the_account_for_password_managers() {
		$user     = $this->sign_in_reader();
		$username = $this->tag( '/<input[^>]*autocomplete="username"[^>]*>/', $this->get_modal( $this->render_template( $user ) ) );
		$this->assertStringContainsString( 'value="' . esc_attr( $user->user_email ) . '"', $username );
		$this->assertMatchesRegularExpression( '/\shidden\s/', $username );
		$this->assertMatchesRegularExpression( '/\sdisabled\s/', $username );
		$this->assertStringNotContainsString( 'name=', $username );
		$this->assertStringNotContainsString( 'id=', $username );
	}

	/**
	 * The fields keep their autocomplete hints so password managers fill them.
	 */
	public function test_password_fields_keep_autocomplete() {
		$modal = $this->get_modal( $this->render_template( $this->sign_in_reader() ) );

		$this->assertStringContainsString( 'autocomplete="current-password"', $this->tag( '/<input[^>]*id="current_password"[^>]*>/', $modal ) );
		$this->assertStringContainsString( 'autocomplete="new-password"', $this->tag( '/<input[^>]*id="password_1"[^>]*>/', $modal ) );
		$this->assertStringContainsString( 'autocomplete="new-password"', $this->tag( '/<input[^>]*id="password_2"[^>]*>/', $modal ) );
	}

	/**
	 * The helper under Password mentions emailed codes only where readers can use them.
	 */
	public function test_password_helper_follows_code_sign_in() {
		$user = $this->sign_in_reader();
		$this->assertStringContainsString( '<p class="newspack-ui__helper-text">You sign in with a password. You can also use a code we email you.</p>', $this->render_template( $user ) );

		add_filter( 'newspack_magic_link_otp_enabled', '__return_false' );
		$html = $this->render_template( $user );
		$this->assertStringNotContainsString( 'a code we email you', $html );
		$this->assertStringContainsString( '<p class="newspack-ui__helper-text">Use a password you don&#039;t use on other sites.</p>', $html );
	}

	/**
	 * The modal always renders closed, so browsers without scripts never show it.
	 * The link asks the script to open it on load after a submission with field
	 * errors and for the no-script link, which also gets the form in the page.
	 * A forged submission gets neither.
	 */
	public function test_password_modal_opens_on_load_when_asked() {
		$user   = $this->sign_in_reader();
		$dialog = '/<dialog id="newspack-my-account__change-password"[^>]*>/';
		$toggle = '/<a[^>]*data-change-password-toggle[^>]*>/';

		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$this->set_field_errors( [ 'password_2' => [ 'Enter the same new password in both fields.' ] ] );
		$html = $this->render_template( $user );
		$this->assertStringContainsString( 'data-state="closed"', $this->tag( $dialog, $html ) );
		$this->assertStringContainsString( 'data-open-on-load', $this->tag( $toggle, $html ) );
		$this->assertStringContainsString( '<noscript><form', $html );

		$this->set_field_errors( [] );
		$_POST['woocommerce-reset-password-nonce'] = 'forged';
		$html = $this->render_template( $user );
		$this->assertStringContainsString( 'data-state="closed"', $this->tag( $dialog, $html ) );
		$this->assertStringNotContainsString( 'data-open-on-load', $this->tag( $toggle, $html ) );
		$this->assertStringNotContainsString( '<noscript>', $html );

		$_POST = [];
		$_GET  = [ My_Account_UI_V1_Passwords::CHANGE_PASSWORD_URL_PARAM => '1' ];
		$html  = $this->render_template( $user );
		$this->assertStringContainsString( 'data-state="closed"', $this->tag( $dialog, $html ) );
		$this->assertStringContainsString( 'data-open-on-load', $this->tag( $toggle, $html ) );
		$this->assertMatchesRegularExpression( '#<noscript><form[^>]*id="newspack-my-account__password-form"[^>]*>.*name="current_password".*Save password</button>.*Cancel</a></p></form></noscript>#s', $html );
	}

	/**
	 * A failed submission whose errors aren't about a field leaves the modal closed,
	 * so the page notice carrying them stays in view. Browsers without scripts
	 * still get the form back.
	 */
	public function test_password_modal_stays_closed_for_errors_without_a_field() {
		$user  = $this->sign_in_reader();
		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$html  = $this->render_template( $user );

		$this->assertStringContainsString( 'data-state="closed"', $this->tag( '/<dialog id="newspack-my-account__change-password"[^>]*>/', $html ) );
		$this->assertStringNotContainsString( 'data-open-on-load', $this->tag( '/<a[^>]*data-change-password-toggle[^>]*>/', $html ) );
		$this->assertStringContainsString( '<noscript><form', $html );
	}

	/**
	 * Set the change password form's field errors, as a failed submission leaves them.
	 *
	 * @param string[] $errors Messages keyed by input ID.
	 */
	private function set_field_errors( array $errors ) {
		$property = new ReflectionProperty( My_Account_UI_V1_Passwords::class, 'field_errors' );
		$property->setAccessible( true );
		$property->setValue( null, $errors );
	}

	/**
	 * A failed submission's field errors render under their fields: the form stays
	 * open, each errored input is marked invalid and described by its message, and
	 * the first one takes focus. The profile card carries none of it.
	 */
	public function test_password_errors_render_under_their_fields() {
		$user  = $this->sign_in_reader();
		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$this->set_field_errors(
			[
				'current_password' => [ "That password didn't work. Try again, or use Forgot password if you can't remember it." ],
				'password_2'       => [ 'Enter the same new password in both fields.' ],
			]
		);
		$html = $this->render_template( $user );
		$modal = $this->get_modal( $html );

		$this->assertStringContainsString( 'data-open-on-load', $this->tag( '/<a[^>]*data-change-password-toggle[^>]*>/', $html ) );

		$current = $this->tag( '/<input[^>]*id="current_password"[^>]*>/', $modal );
		$this->assertStringContainsString( 'aria-invalid="true"', $current );
		$this->assertStringContainsString( 'aria-describedby="current_password-error password_2-error"', $current );
		$this->assertStringContainsString( 'data-autofocus', $current );
		$this->assertMatchesRegularExpression(
			'/<\/div><span id="current_password-error" class="newspack-ui__inline-error" data-password-field-error><svg[^>]*>.*?<\/svg>That password didn\x27t work\. Try again, or use Forgot password if you can\x27t remember it\.<\/span>/',
			$html
		);

		$new = $this->tag( '/<input[^>]*id="password_1"[^>]*>/', $modal );
		$this->assertStringNotContainsString( 'aria-invalid', $new );
		$this->assertStringNotContainsString( 'aria-describedby', $new );

		$confirm = $this->tag( '/<input[^>]*id="password_2"[^>]*>/', $modal );
		$this->assertStringContainsString( 'aria-invalid="true"', $confirm );
		$this->assertStringContainsString( 'aria-describedby="password_2-error"', $confirm );
		$this->assertStringNotContainsString( 'autofocus', $confirm );
		$this->assertStringContainsString( 'id="password_2-error"', $html );

		preg_match( '/<section id="account-profile".*?<\/section>/s', $html, $profile );
		$this->assertStringNotContainsString( 'newspack-ui__inline-error', $profile[0] );
		$this->assertStringNotContainsString( 'aria-invalid', $profile[0] );
	}

	/**
	 * The fields come back empty, so focus starts at Current password whichever
	 * field has the error.
	 */
	public function test_password_errors_focus_current_password() {
		$user  = $this->sign_in_reader();
		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$this->set_field_errors( [ 'password_2' => [ 'Enter the same new password in both fields.' ] ] );
		$html = $this->render_template( $user );

		$modal   = $this->get_modal( $html );
		$current = $this->tag( '/<input[^>]*id="current_password"[^>]*>/', $modal );
		$this->assertStringContainsString( 'data-autofocus', $current );
		$this->assertStringNotContainsString( 'aria-invalid', $current );
		$confirm = $this->tag( '/<input[^>]*id="password_2"[^>]*>/', $modal );
		$this->assertStringContainsString( 'aria-invalid="true"', $confirm );
		$this->assertStringNotContainsString( 'autofocus', $confirm );
		$this->assertSame( 1, substr_count( $modal, 'data-autofocus' ) );
	}

	/**
	 * When the errors are all on the new password fields, Current password takes
	 * focus described by them, so a screen reader announces them on arrival. It
	 * still doesn't look invalid. With an error of its own, it is described by
	 * that first and then the rest.
	 */
	public function test_focused_field_announces_every_error() {
		$user  = $this->sign_in_reader();
		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$this->set_field_errors(
			[
				'password_1' => [ 'Enter a new password.', 'Use at least 12 characters.' ],
				'password_2' => [ 'Enter the same new password in both fields.' ],
			]
		);
		$current = $this->tag( '/<input[^>]*id="current_password"[^>]*>/', $this->get_modal( $this->render_template( $user ) ) );
		$this->assertStringContainsString( 'aria-describedby="password_1-error password_1-error-2 password_2-error"', $current );
		$this->assertStringNotContainsString( 'aria-invalid', $current );

		$this->set_field_errors(
			[
				'current_password' => [ "That password didn't work. Try again, or use Forgot password if you can't remember it." ],
				'password_2'       => [ 'Enter the same new password in both fields.' ],
			]
		);
		$current = $this->tag( '/<input[^>]*id="current_password"[^>]*>/', $this->get_modal( $this->render_template( $user ) ) );
		$this->assertStringContainsString( 'aria-invalid="true"', $current );
		$this->assertStringContainsString( 'aria-describedby="current_password-error password_2-error"', $current );
	}

	/**
	 * The no-script form asks the browser to focus Current password.
	 */
	public function test_noscript_form_autofocuses_current_password() {
		$user  = $this->sign_in_reader();
		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$this->set_field_errors( [ 'password_1' => [ 'Enter a new password.' ] ] );
		$html     = $this->render_template( $user );
		$noscript = substr( $html, strpos( $html, '<noscript>' ) );
		$noscript = substr( $noscript, 0, strpos( $noscript, '</noscript>' ) );

		$this->assertMatchesRegularExpression( '/\sautofocus[\s>\/]/', $this->tag( '/<input[^>]*id="current_password"[^>]*>/', $noscript ) );
		$this->assertSame( 1, substr_count( $noscript, 'autofocus' ) );
	}

	/**
	 * Every message for a field renders, each with its own ID, and the input is
	 * described by all of them.
	 */
	public function test_every_password_error_on_a_field_renders() {
		$user  = $this->sign_in_reader();
		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$this->set_field_errors( [ 'password_1' => [ 'Enter a new password.', 'Use at least 12 characters.' ] ] );
		$html = $this->render_template( $user );

		$new = $this->tag( '/<input[^>]*id="password_1"[^>]*>/', $html );
		$this->assertStringContainsString( 'aria-describedby="password_1-error password_1-error-2"', $new );
		$this->assertMatchesRegularExpression(
			'/<\/div><span id="password_1-error" class="newspack-ui__inline-error" data-password-field-error><svg[^>]*>.*?<\/svg>Enter a new password\.<\/span><span id="password_1-error-2" class="newspack-ui__inline-error" data-password-field-error><svg[^>]*>.*?<\/svg>Use at least 12 characters\.<\/span>/',
			$html
		);
	}

	/**
	 * Another plugin's message keeps the markup a notice would allow, such as a
	 * link to its rules, and loses anything a notice would not.
	 */
	public function test_password_error_markup_matches_notices() {
		$user  = $this->sign_in_reader();
		$_POST = [
			'action'                           => My_Account_UI_V1_Passwords::RESET_PASSWORD_ACTION,
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
		];
		$this->set_field_errors( [ 'password_1' => [ '<strong>Error:</strong> Read the <a href="https://yourgroovydomain.com/password-rules">password rules</a>.<script>alert(1)</script>' ] ] );
		$html = $this->render_template( $user );

		$this->assertStringContainsString( '</svg><strong>Error:</strong>Read the<a href="https://yourgroovydomain.com/password-rules">password rules</a>.', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	/**
	 * Without errors, no field is marked invalid or takes focus.
	 */
	public function test_password_fields_start_without_errors() {
		$html = $this->render_template( $this->sign_in_reader() );

		$this->assertStringNotContainsString( 'aria-invalid', $html );
		$this->assertStringNotContainsString( 'autofocus', $html );
		$this->assertStringNotContainsString( 'newspack-ui__inline-error', $html );
	}

	/**
	 * With codes off, a passwordless reader is told about the link they sign in with.
	 */
	public function test_passwordless_helper_names_the_link_when_codes_are_off() {
		$user = $this->sign_in_reader( true );
		add_filter( 'newspack_magic_link_otp_enabled', '__return_false' );
		$html = $this->render_template( $user );

		$this->assertStringContainsString( '<p class="newspack-ui__helper-text">You sign in with a link we email you. Add a password if you&#039;d rather use one.</p>', $html );
		$this->assertStringNotContainsString( 'a code we email you', $html );
	}

	/**
	 * With codes and links both off, a passwordless reader isn't told how they sign in.
	 */
	public function test_passwordless_helper_makes_no_claim_without_codes_or_links() {
		$user = $this->sign_in_reader( true );
		add_filter( 'newspack_magic_link_otp_enabled', '__return_false' );
		add_filter( 'newspack_can_magic_link', '__return_false' );
		$html = $this->render_template( $user );

		$this->assertStringContainsString( '<p class="newspack-ui__helper-text">You don&#039;t have a password yet. Add one to sign in with it.</p>', $html );
	}

	/**
	 * Following the emailed reset link, the helper says a link is on its way.
	 */
	public function test_reset_link_flow_helper_mentions_the_emailed_link() {
		$user = $this->sign_in_reader();
		update_user_meta( $user->ID, My_Account_UI_V1_Passwords::RESET_FLOW_META, time() );
		$_GET[ My_Account_UI_V1_Passwords::RESET_PASSWORD_URL_PARAM ] = wp_create_nonce( 'newspack_my_account_reset_password' );
		$html = $this->render_template( $user );

		$this->assertStringContainsString( '<p class="newspack-ui__helper-text">We&#039;ll email you a link to choose a new password.</p>', $html );
	}

	/**
	 * A reader without a password keeps the Add a password link, which emails
	 * them a link to set one, and gets no password form.
	 */
	public function test_passwordless_reader_keeps_add_password_link() {
		$user = $this->sign_in_reader( true );
		$html = $this->render_template( $user );

		$this->assertStringContainsString( '<p class="newspack-ui__helper-text">You sign in with a code we email you. Add a password if you&#039;d rather use one.</p>', $html );
		$this->assertStringNotContainsString( 'secure your account', $html );
		$link = $this->tag( '/<a id="newspack-my-account__reset-password"[^>]*>/', $html );
		$this->assertStringContainsString( WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM . '=', $link );
		$this->assertStringContainsString( '>Add a password</a>', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__password-form', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__change-password', $html );
		$this->assertStringNotContainsString( 'data-change-password-toggle', $html );
	}

	/**
	 * Password and Delete account are bordered cards like Profile, with the same
	 * header markup and a small button. The change password modal sits inside the
	 * Password card, and Delete account keeps the link the delete dialog opens from.
	 */
	public function test_password_and_delete_sit_in_cards() {
		$user = $this->sign_in_reader();
		$html = $this->render_template( $user );

		$rows = [
			'account-password' => 'Password',
			'delete-account'   => 'Delete account',
		];
		foreach ( $rows as $section_id => $heading ) {
			$this->assertMatchesRegularExpression(
				'#<section id="' . $section_id . '" class="newspack-my-account__settings-row"><div class="newspack-ui__box newspack-ui__box--border newspack-my-account__settings-card"><div class="newspack-my-account__settings-row-header [^"]*"><div class="newspack-my-account__settings-row-text [^"]*"><h2 class="newspack-ui__font--m">' . $heading . '</h2><p class="newspack-ui__helper-text">#',
				$html
			);
		}

		$password = substr( $html, strpos( $html, '<section id="account-password"' ) );
		$password = substr( $password, 0, strpos( $password, '</section>' ) );
		$this->assertMatchesRegularExpression( '#</div><dialog id="newspack-my-account__change-password"[^>]*>.*</dialog></div>$#s', $password );

		$button = $this->tag( '/<a class="newspack-ui__button newspack-ui__button--destructive[^"]*"[^>]*>/', $html );
		$this->assertStringContainsString( 'newspack-ui__button--outline newspack-ui__button--small', $button );
		$this->assertStringContainsString( WooCommerce_My_Account::DELETE_ACCOUNT_URL_PARAM . '=', $button );
		$this->assertStringContainsString( 'Removes your profile and sign-in. You can&#039;t undo this.', $html );
	}

	/**
	 * Create the subscription and donation products the Delete account tests use.
	 */
	private function create_products() {
		global $products_database;
		$products_database = [];
		foreach ( [ self::DIGITAL, self::DONATION_MONTHLY ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'name' => 'Product ' . $product_id,
				]
			);
		}
		update_post_meta( self::DONATION_MONTHLY, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
	}

	/**
	 * Create a subscription.
	 *
	 * @param int    $customer_id Customer billed for it.
	 * @param int    $product_id  Product.
	 * @param string $status      Status.
	 *
	 * @return WC_Subscription
	 */
	private function add_subscription( int $customer_id, int $product_id, string $status = 'active' ): WC_Subscription {
		global $subscriptions_database;
		$subscription = wcs_create_subscription(
			[
				'id'          => 9300 + count( $subscriptions_database ),
				'customer_id' => $customer_id,
				'status'      => $status,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
		My_Account_Donations::reset_cache();
		return $subscription;
	}

	/**
	 * The Delete account row names the recurring payments deleting cancels, and
	 * says nothing about how many when the reader has both kinds.
	 */
	public function test_delete_summary_names_recurring_payments() {
		$this->create_products();
		$user_id  = $this->sign_in_reader()->ID;
		$donor_id = self::factory()->user->create();

		$this->add_subscription( $user_id, self::DIGITAL, 'cancelled' );
		$this->assertSame( "Removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $user_id ) );

		$this->add_subscription( $user_id, self::DIGITAL );
		$this->assertSame( "Cancels your subscription and removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $user_id ) );

		$this->add_subscription( $user_id, self::DIGITAL, 'pending-cancel' );
		$this->assertSame( "Cancels your subscriptions and removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $user_id ) );

		$this->add_subscription( $user_id, self::DONATION_MONTHLY );
		$this->assertSame( "Cancels your recurring payments and removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $user_id ) );

		$this->add_subscription( $donor_id, self::DONATION_MONTHLY );
		$this->assertSame( "Cancels your recurring donation and removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $donor_id ) );
		$this->add_subscription( $donor_id, self::DONATION_MONTHLY );
		$this->assertSame( "Cancels your recurring donations and removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $donor_id ) );
	}

	/**
	 * A subscription on hold after a failed payment still bills the reader once
	 * the payment goes through, so deleting cancels it.
	 */
	public function test_delete_summary_counts_on_hold_subscriptions() {
		$this->create_products();
		$user_id = $this->sign_in_reader()->ID;
		$this->add_subscription( $user_id, self::DIGITAL, 'on-hold' );

		$this->assertSame( "Cancels your subscription and removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $user_id ) );
	}

	/**
	 * The delete modal only says newsletters or recurring payments are canceled
	 * when the reader has them.
	 */
	public function test_delete_modal_names_only_what_it_cancels() {
		$this->create_products();
		$user_id = $this->sign_in_reader()->ID;
		$render  = function () {
			ob_start();
			My_Account_UI_V1::delete_account_modal();
			return ob_get_clean();
		};

		$html = $render();
		$this->assertStringContainsString( 'All your data will be removed from our systems.', $html );
		$this->assertStringNotContainsString( 'will be canceled.', $html );

		update_user_meta( $user_id, 'newspack_reader_data_keys', [ 'newsletter_subscribed_lists' ] );
		update_user_meta( $user_id, Reader_Data::get_meta_key_name( 'newsletter_subscribed_lists' ), '["list-1"]' );
		$html = $render();
		$this->assertStringContainsString( 'Your newsletter subscriptions will be canceled.', $html );
		$this->assertStringNotContainsString( 'recurring payments will be canceled.', $html );

		Reader_Data::set_is_donor( time(), [ 'user_id' => $user_id ] );
		$html = $render();
		$this->assertStringNotContainsString( 'recurring payments will be canceled.', $html );

		$this->add_subscription( $user_id, self::DIGITAL );
		$html = $render();
		$this->assertStringContainsString( 'Your newsletter subscriptions will be canceled. Your recurring payments will be canceled.', $html );
	}

	/**
	 * A gift the reader bought is not cancelled when they delete their account.
	 */
	public function test_delete_summary_leaves_out_gifts() {
		$this->create_products();
		$user_id      = $this->sign_in_reader()->ID;
		$gift         = $this->add_subscription( $user_id, self::DIGITAL );
		$recipient_id = self::factory()->user->create();

		WCS_Gifting::$recipients[ $gift->get_id() ] = $recipient_id;
		$this->assertSame( "Removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $user_id ) );
	}

	/**
	 * A subscription another customer is billed for, such as a group the reader
	 * belongs to, is not one deleting their account cancels.
	 */
	public function test_delete_summary_ignores_subscriptions_billed_to_others() {
		$this->create_products();
		$user_id   = $this->sign_in_reader()->ID;
		$owner_id  = self::factory()->user->create();
		$group_sub = $this->add_subscription( $owner_id, self::DIGITAL );
		add_filter(
			'wcs_get_users_subscriptions',
			function ( $subscriptions, $customer_id ) use ( $user_id, $group_sub ) {
				if ( $user_id === $customer_id ) {
					$subscriptions[ $group_sub->get_id() ] = $group_sub;
				}
				return $subscriptions;
			},
			10,
			2
		);
		My_Account_Donations::reset_cache();

		$this->assertArrayHasKey( $group_sub->get_id(), My_Account_Donations::get_user_subscriptions( $user_id )['subscriptions'] );
		$this->assertSame( "Removes your profile and sign-in. You can't undo this.", My_Account_UI_V1::get_delete_account_summary( $user_id ) );
	}
}
