<?php
/**
 * My Account page before account has been verified.
 * The user will be asked to verify before they can manage account settings.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

\do_action( 'newspack_woocommerce_before_edit_account_form' );

My_Account_Sign_In_Redirect::print_verify_card();

\do_action( 'newspack_woocommerce_after_edit_account_form' );
