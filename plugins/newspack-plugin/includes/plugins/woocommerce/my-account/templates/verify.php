<?php
/**
 * My Account page before account has been verified.
 * The user will be asked to verify before they can manage account settings.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\WooCommerce_My_Account;

defined( 'ABSPATH' ) || exit;

\do_action( 'newspack_woocommerce_before_edit_account_form' );

if ( My_Account_Sign_In_Redirect::signs_in_with_modal() && My_Account_Sign_In_Redirect::is_account_url( My_Account::get_endpoint_url() ) && My_Account_Sign_In_Redirect::print_verify_card() ) {
	\do_action( 'newspack_woocommerce_after_edit_account_form' );
	return;
}

$newspack_send_magic_link_arg = WooCommerce_My_Account::SEND_MAGIC_LINK_PARAM;
?>

<?php
$magic_link_args                                     = [];
$magic_link_args[ $newspack_send_magic_link_arg ]    = wp_create_nonce( $newspack_send_magic_link_arg );
$magic_link_url                                      = \add_query_arg(
	$magic_link_args,
	My_Account::get_endpoint_url( My_Account::ENDPOINT_EDIT_ACCOUNT )
);
?>

<div class="newspack-verify-account-message">
	<p>
		<?php esc_html_e( 'Verify your email address to change your account settings. We\'ll email you a link.', 'newspack-plugin' ); ?>
	</p>
	<p>
		<a class="newspack-ui__button newspack-ui__button--primary" href="<?php echo esc_url( $magic_link_url ); ?>">
			<?php esc_html_e( 'Send me a link', 'newspack-plugin' ); ?>
		</a>
	</p>
</div>

<?php \do_action( 'newspack_woocommerce_after_edit_account_form' ); ?>
