<?php
/**
 * Lost password form.
 * Based on woocommerce/templates/myaccount/form-lost-password.php, with the same fields and hooks.
 *
 * @package Newspack
 * @version 9.2.0
 */

use Newspack\My_Account_UI_V1;

defined( 'ABSPATH' ) || exit;

$form_errors = My_Account_UI_V1::take_form_errors();

do_action( 'woocommerce_before_lost_password_form' );
?>
<div class="newspack-ui newspack-reader-auth__inline-wrapper">
	<div class="newspack-ui__box newspack-ui__box--border newspack-ui__box--large">
		<h1 class="newspack-ui__font--l"><?php esc_html_e( 'Reset your password', 'newspack-plugin' ); ?></h1>

		<form method="post" class="woocommerce-ResetPassword lost_reset_password newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-4">
			<?php My_Account_UI_V1::print_form_errors( $form_errors, 'form-error' ); ?>
			<p>
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped before the filter, as in WooCommerce's template.
				echo apply_filters( 'woocommerce_lost_password_message', esc_html__( "We'll email you a link to set a new password.", 'newspack-plugin' ) );
				?>
			</p>
			<p>
				<label for="user_login"><?php esc_html_e( 'Email address or username', 'newspack-plugin' ); ?></label>
				<input type="text" name="user_login" id="user_login" autocomplete="username" required <?php My_Account_UI_V1::print_form_error_attributes( $form_errors, 'form-error' ); ?> />
			</p>

			<?php do_action( 'woocommerce_lostpassword_form' ); ?>

			<input type="hidden" name="wc_reset_password" value="true" />
			<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" value="<?php esc_attr_e( 'Email me a link', 'newspack-plugin' ); ?>"><?php esc_html_e( 'Email me a link', 'newspack-plugin' ); ?></button>

			<?php wp_nonce_field( 'lost_password', 'woocommerce-lost-password-nonce' ); ?>
		</form>
		<div class="newspack-ui__auth-links newspack-ui__spacing-top--3">
			<a class="newspack-ui__link newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--align-center newspack-ui__stack--gap-half" href="<?php echo esc_url( \Newspack\My_Account::get_endpoint_url() ); ?>"><?php \Newspack\Newspack_UI_Icons::print_svg( 'chevronLeft' ); ?><?php esc_html_e( 'Back to sign in', 'newspack-plugin' ); ?></a>
		</div>
	</div>
</div>
<?php
do_action( 'woocommerce_after_lost_password_form' );
