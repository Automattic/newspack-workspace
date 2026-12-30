<?php
/**
 * Signed-out My Account: sign in, and create an account where the site allows it.
 * Based on woocommerce/templates/myaccount/form-login.php, with the same fields and hooks.
 *
 * @package Newspack
 * @version 9.9.0
 */

use Newspack\My_Account_UI_V1;
use Newspack\Newspack_UI;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only fills the form back in after an error; WooCommerce verifies the nonces.
$username       = isset( $_POST['username'] ) && is_string( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
$email          = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '';
$is_registering = isset( $_POST['register'] );
// phpcs:enable WordPress.Security.NonceVerification.Missing

$form_errors     = My_Account_UI_V1::take_form_errors();
$sign_in_errors  = $is_registering ? [] : $form_errors;
$register_errors = $is_registering ? $form_errors : [];

do_action( 'woocommerce_before_customer_login_form' );
?>
<div class="newspack-ui newspack-reader-auth__inline-wrapper" id="customer_login">
	<div class="newspack-ui__box newspack-ui__box--border newspack-ui__box--large">
		<h1 class="newspack-ui__font--l"><?php esc_html_e( 'Sign in', 'newspack-plugin' ); ?></h1>

		<form class="woocommerce-form woocommerce-form-login login newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-4" method="post">
			<?php My_Account_UI_V1::print_form_errors( $sign_in_errors, 'sign-in-error' ); ?>
			<?php do_action( 'woocommerce_login_form_start' ); ?>

			<p>
				<label for="username"><?php esc_html_e( 'Email address or username', 'newspack-plugin' ); ?></label>
				<input type="text" name="username" id="username" autocomplete="username" value="<?php echo esc_attr( $is_registering ? '' : $username ); ?>" required <?php My_Account_UI_V1::print_form_error_attributes( $sign_in_errors, 'sign-in-error' ); ?> />
			</p>
			<div>
				<span class="newspack-ui__label-row newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--justify-between newspack-ui__stack--align-baseline newspack-ui__stack--gap-2 newspack-ui__spacing-bottom--1">
					<label for="password"><?php esc_html_e( 'Password', 'newspack-plugin' ); ?></label>
					<a class="newspack-ui__link" href="<?php echo esc_url( wp_lostpassword_url() ); ?>"><?php esc_html_e( 'Forgot password', 'newspack-plugin' ); ?></a>
				</span>
				<div class="newspack-ui__password-field">
					<input type="password" name="password" id="password" autocomplete="current-password" required />
					<?php Newspack_UI::print_password_toggle(); ?>
				</div>
			</div>

			<?php do_action( 'woocommerce_login_form' ); ?>

			<p>
				<label>
					<input name="rememberme" type="checkbox" id="rememberme" value="forever" />
					<?php esc_html_e( 'Keep me signed in', 'newspack-plugin' ); ?>
				</label>
			</p>
			<?php wp_nonce_field( 'woocommerce-login', 'woocommerce-login-nonce' ); ?>
			<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" name="login" value="<?php esc_attr_e( 'Sign in', 'newspack-plugin' ); ?>"><?php esc_html_e( 'Sign in', 'newspack-plugin' ); ?></button>

			<?php do_action( 'woocommerce_login_form_end' ); ?>
		</form>

		<?php if ( 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ) ) : ?>
		<hr>
		<h2 class="newspack-ui__font--m"><?php esc_html_e( 'Create an account', 'newspack-plugin' ); ?></h2>

		<form method="post" class="woocommerce-form woocommerce-form-register register newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-4" <?php do_action( 'woocommerce_register_form_tag' ); ?>>
			<?php My_Account_UI_V1::print_form_errors( $register_errors, 'create-account-error' ); ?>
			<?php do_action( 'woocommerce_register_form_start' ); ?>

			<?php if ( 'no' === get_option( 'woocommerce_registration_generate_username' ) ) : ?>
			<p>
				<label for="reg_username"><?php esc_html_e( 'Username', 'newspack-plugin' ); ?></label>
				<input type="text" name="username" id="reg_username" autocomplete="username" value="<?php echo esc_attr( $is_registering ? $username : '' ); ?>" required />
			</p>
			<?php endif; ?>

			<p>
				<label for="reg_email"><?php esc_html_e( 'Email address', 'newspack-plugin' ); ?></label>
				<input type="email" name="email" id="reg_email" autocomplete="email" value="<?php echo esc_attr( $email ); ?>" required <?php My_Account_UI_V1::print_form_error_attributes( $register_errors, 'create-account-error' ); ?> />
			</p>

			<?php if ( 'no' === get_option( 'woocommerce_registration_generate_password' ) ) : ?>
			<div>
				<label for="reg_password"><?php esc_html_e( 'Password', 'newspack-plugin' ); ?></label>
				<div class="newspack-ui__password-field">
					<input type="password" name="password" id="reg_password" autocomplete="new-password" required />
					<?php Newspack_UI::print_password_toggle(); ?>
				</div>
			</div>
			<?php else : ?>
			<p class="newspack-ui__helper-text"><?php esc_html_e( "We'll email you a link to set a password.", 'newspack-plugin' ); ?></p>
			<?php endif; ?>

			<div class="newspack-ui__color-text-gray">
				<?php do_action( 'woocommerce_register_form' ); ?>
			</div>

			<?php wp_nonce_field( 'woocommerce-register', 'woocommerce-register-nonce' ); ?>
			<button type="submit" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide" name="register" value="<?php esc_attr_e( 'Create account', 'newspack-plugin' ); ?>"><?php esc_html_e( 'Create account', 'newspack-plugin' ); ?></button>

			<?php do_action( 'woocommerce_register_form_end' ); ?>
		</form>
		<?php endif; ?>
	</div>
</div>
<?php
do_action( 'woocommerce_after_customer_login_form' );
