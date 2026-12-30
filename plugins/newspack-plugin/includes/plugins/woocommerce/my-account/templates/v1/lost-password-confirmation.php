<?php
/**
 * What a reader sees after asking for a password reset link.
 * Based on woocommerce/templates/myaccount/lost-password-confirmation.php, with the same hooks.
 *
 * @package Newspack
 * @version 3.9.0
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="newspack-ui newspack-reader-auth__inline-wrapper">
	<div class="newspack-ui__box newspack-ui__box--border newspack-ui__box--large">
		<h1 class="newspack-ui__font--l"><?php esc_html_e( 'Check your email', 'newspack-plugin' ); ?></h1>

		<?php do_action( 'woocommerce_before_lost_password_confirmation_message' ); ?>

		<p><?php echo esc_html( apply_filters( 'woocommerce_lost_password_confirmation_message', esc_html__( 'If there is an account with those details, we\'ve emailed a link to set a new password. It can take a few minutes to arrive.', 'newspack-plugin' ) ) ); ?></p>

		<?php do_action( 'woocommerce_after_lost_password_confirmation_message' ); ?>

		<div class="newspack-ui__auth-links newspack-ui__spacing-top--3">
			<a class="newspack-ui__link newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--align-center newspack-ui__stack--gap-half" href="<?php echo esc_url( \Newspack\My_Account::get_endpoint_url() ); ?>"><?php \Newspack\Newspack_UI_Icons::print_svg( 'chevronLeft' ); ?><?php esc_html_e( 'Back to sign in', 'newspack-plugin' ); ?></a>
		</div>
	</div>
</div>
