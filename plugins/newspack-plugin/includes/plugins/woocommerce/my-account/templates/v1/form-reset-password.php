<?php
/**
 * Set a new password form, reached from an emailed link.
 * Based on woocommerce/templates/myaccount/form-reset-password.php, with the same fields and hooks.
 *
 * @package Newspack
 * @version 9.2.0
 *
 * @var array $args Template arguments: `key` and `login`, from the emailed link.
 */

use Newspack\My_Account_UI_V1;

defined( 'ABSPATH' ) || exit;

$form_errors = My_Account_UI_V1::take_form_errors();

do_action( 'woocommerce_before_reset_password_form' );
?>
<div class="newspack-ui newspack-reader-auth__inline-wrapper">
	<div class="newspack-ui__box newspack-ui__box--border newspack-ui__box--large">
		<h1 class="newspack-ui__font--l"><?php esc_html_e( 'Set your password', 'newspack-plugin' ); ?></h1>

		<form method="post" class="woocommerce-ResetPassword lost_reset_password newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-4">
			<?php My_Account_UI_V1::print_form_errors( $form_errors, 'form-error' ); ?>
			<p>
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped before the filter, as in WooCommerce's template.
				echo apply_filters( 'woocommerce_reset_password_message', esc_html__( "Use a password you don't use on other sites.", 'newspack-plugin' ) );
				?>
			</p>
			<div>
				<label for="password_1"><?php esc_html_e( 'New password', 'newspack-plugin' ); ?></label>
				<div class="newspack-ui__password-field">
					<input type="password" name="password_1" id="password_1" autocomplete="new-password" required <?php My_Account_UI_V1::print_form_error_attributes( $form_errors, 'form-error' ); ?> />
					<?php \Newspack\Newspack_UI::print_password_toggle(); ?>
				</div>
			</div>
			<div>
				<label for="password_2"><?php esc_html_e( 'Re-enter new password', 'newspack-plugin' ); ?></label>
				<div class="newspack-ui__password-field">
					<input type="password" name="password_2" id="password_2" autocomplete="new-password" required />
					<?php \Newspack\Newspack_UI::print_password_toggle(); ?>
				</div>
			</div>

			<input type="hidden" name="reset_key" value="<?php echo esc_attr( $args['key'] ); ?>" />
			<input type="hidden" name="reset_login" value="<?php echo esc_attr( $args['login'] ); ?>" />

			<?php do_action( 'woocommerce_resetpassword_form' ); ?>

			<input type="hidden" name="wc_reset_password" value="true" />
			<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" value="<?php esc_attr_e( 'Save password', 'newspack-plugin' ); ?>"><?php esc_html_e( 'Save password', 'newspack-plugin' ); ?></button>

			<?php wp_nonce_field( 'reset_password', 'woocommerce-reset-password-nonce' ); ?>
		</form>
	</div>
</div>
<?php
do_action( 'woocommerce_after_reset_password_form' );
