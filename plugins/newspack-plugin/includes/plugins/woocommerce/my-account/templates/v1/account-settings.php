<?php
/**
 * My Account Account Settings page.
 * Based on woocommerce/templates/myaccount/form-edit-account.php.
 *
 * @author   Newspack
 * @category WooCommerce Subscriptions/Templates
 * @package  Newspack
 */

namespace Newspack;

use Newspack\WooCommerce_My_Account;
use Newspack\Reader_Activation;
use Newspack\Emails;
use Newspack\My_Account_UI_V1;
use Newspack\My_Account_Avatar;

defined( 'ABSPATH' ) || exit;

\do_action( 'newspack_woocommerce_before_edit_account_form' );

$newspack_reset_password_arg = WooCommerce_My_Account::RESET_PASSWORD_URL_PARAM;
$newspack_delete_account_arg = WooCommerce_My_Account::DELETE_ACCOUNT_URL_PARAM;

$without_password        = true === Reader_Activation::is_reader_without_password( $user );
$is_reader               = true === Reader_Activation::is_user_reader( $user );
$is_email_change_enabled = true === WooCommerce_My_Account::is_email_change_enabled();
$pending_email_change    = WooCommerce_My_Account::get_pending_email_change( $user->ID );
$is_pending_email_change = '' !== $pending_email_change;
$display_email           = $is_pending_email_change ? $pending_email_change : $user->user_email;
?>

<section id="account-profile" class="newspack-my-account__profile">
	<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__profile-card">
		<h2 class="newspack-ui__font--m"><?php \esc_html_e( 'Profile', 'newspack-plugin' ); ?></h2>
		<?php My_Account_Avatar::render_settings( $user ); ?>
		<form class="woocommerce-EditAccountForm edit-profile" action="" name="edit_account" method="post" <?php \do_action( 'newspack_woocommerce_edit_account_form_tag' ); ?> >

			<?php \do_action( 'newspack_woocommerce_edit_account_form_start' ); ?>

			<p class="woocommerce-form-row woocommerce-form-row--first form-row form-row-first">
				<label for="account_first_name"><?php esc_html_e( 'First name', 'newspack-plugin' ); ?></label>
				<input
					type="text"
					class="woocommerce-Input woocommerce-Input--text input-text"
					name="account_first_name"
					id="account_first_name"
					autocomplete="given-name"
					placeholder="<?php esc_attr_e( 'Your first name', 'newspack-plugin' ); ?>"
					value="<?php echo esc_attr( $user->first_name ); ?>"
				/>
			</p>
			<p class="woocommerce-form-row woocommerce-form-row--last form-row form-row-last">
				<label for="account_last_name"><?php esc_html_e( 'Last name', 'newspack-plugin' ); ?></label>
				<input
					type="text"
					class="woocommerce-Input woocommerce-Input--text input-text"
					name="account_last_name"
					id="account_last_name"
					autocomplete="family-name"
					placeholder="<?php esc_attr_e( 'Your last name', 'newspack-plugin' ); ?>"
					value="<?php echo esc_attr( $user->last_name ); ?>"
				/>
			</p>
			<div class="clear"></div>

			<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
				<label for="account_display_name"><?php \esc_html_e( 'Display name', 'newspack-plugin' ); ?></label>
				<input
					type="text"
					class="woocommerce-Input woocommerce-Input--text input-text"
					name="account_display_name"
					id="account_display_name"
					autocomplete="name"
					placeholder="<?php esc_attr_e( 'Your display name', 'newspack-plugin' ); ?>"
					value="<?php echo ! Reader_Activation::reader_has_generic_display_name() ? \esc_attr( $user->display_name ) : ''; ?>"
				/>
				<span class="legend">
					<?php
					if ( $is_reader && Reader_Activation\Comment_Display_Name::is_full_name_required() ) {
						esc_html_e( 'Comments show your first and last name, not this display name.', 'newspack-plugin' );
					} else {
						esc_html_e( 'This is how your name is displayed publicly.', 'newspack-plugin' );
					}
					?>
				</span>
			</p>

			<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
				<label for="<?php echo \esc_attr( $is_email_change_enabled ? 'newspack_account_email' : 'account_email_display' ); ?>">
					<?php
					\esc_html_e( 'Email address', 'newspack-plugin' );
					if ( $is_email_change_enabled && ! $is_pending_email_change ) {
						echo '&nbsp;<span class="required" aria-hidden="true">*</span><span class="screen-reader-text">' . \esc_html__( 'Required', 'newspack-plugin' ) . '</span>';
					}
					?>
				</label>
				<?php
				if ( $is_email_change_enabled ) :
					?>
					<input
						type="email"
						class="woocommerce-Input woocommerce-Input--email input-text"
						name="newspack_account_email"
						id="newspack_account_email"
						autocomplete="email"
						value="<?php echo \esc_attr( $display_email ); ?>"
						<?php if ( $is_pending_email_change ) : ?>
						disabled
						<?php else : ?>
						required
						aria-required="true"
						<?php endif; ?>
					/>
					<input
						type="hidden"
						class="woocommerce-Input woocommerce-Input--email input-text"
						name="account_email"
						id="account_email"
						autocomplete="email"
						value="<?php echo \esc_attr( $user->user_email ); ?>"
						required
						aria-required="true"
					/>
					<?php if ( $is_pending_email_change ) : ?>
					<span>
						<em>
						<?php
						echo \wp_kses_post(
							sprintf(
								// Translators: %s is the account's current email address.
								__( 'We sent a link to this address. Open it to confirm the change. Until then, your account email stays %s.', 'newspack-plugin' ),
								"<a href='mailto:$user->user_email'>$user->user_email</a>"
							)
						);
						?>
						</em>
					</span>
					<?php endif; ?>
				<?php else : ?>
				<input type="email" class="woocommerce-Input woocommerce-Input--email input-text" name="account_email_display" id="account_email_display" autocomplete="email" disabled value="<?php echo \esc_attr( $user->user_email ); ?>" />
				<span class="legend">
					<?php
					echo wp_kses_post(
						sprintf(
							// Translators: %s is the reply-to email address for the site.
							__( 'To update your email address, please <a href="mailto:%s">contact us</a>.', 'newspack-plugin' ),
							Emails::get_reply_to_email()
						)
					);
					?>
				</span>
				<input type="hidden" class="woocommerce-Input woocommerce-Input--email input-text" name="account_email" id="account_email" autocomplete="email" value="<?php echo \esc_attr( $user->user_email ); ?>" />
				<?php endif; ?>
			</p>

			<?php
				/**
				 * Hook where additional fields should be rendered.
				 *
				 * Newspack equivalent of do_action( 'woocommerce_edit_account_form_fields' );
				 */
				do_action( 'newspack_woocommerce_edit_account_form_fields' );
			?>

			<?php
				/**
				 * My Account edit account form.
				 *
				 * Newspack equivalent of do_action( 'woocommerce_edit_account_form' );
				 */
				\do_action( 'newspack_woocommerce_edit_account_form' );
			?>

			<p class="woocommerce-buttons-card">
				<?php \wp_nonce_field( 'save_account_details', 'save-account-details-nonce' ); ?>
				<?php if ( $is_email_change_enabled && $is_pending_email_change ) : ?>
					<a href="<?php echo esc_url( WooCommerce_My_Account::get_cancel_email_change_url( $user->ID ) ); ?>" class="woocommerce-Button button"><?php \esc_html_e( 'Cancel email change', 'newspack-plugin' ); ?></a>
				<?php endif; ?>
				<input type="hidden" name="action" value="save_account_details" />
				<button type="submit" class="woocommerce-Button button primary newspack-ui__button--wide-on-mobile newspack-ui--block-on-interaction" name="save_account_details" value="<?php \esc_attr_e( 'Save changes', 'newspack-plugin' ); ?>"><?php \esc_html_e( 'Save profile', 'newspack-plugin' ); ?></button>
			</p>

			<?php \do_action( 'newspack_woocommerce_edit_account_form_end' ); ?>
		</form>
	</div>
</section>

<?php if ( $is_reader ) : ?>
<section id="<?php echo \esc_attr( My_Account_UI_V1_Passwords::PASSWORD_SECTION_ID ); ?>" class="newspack-my-account__settings-row">
	<?php
	$is_reset_link_flow = My_Account_UI_V1_Passwords::is_reset_flow();
	$has_password_form  = ! $without_password && ! $is_reset_link_flow;
	if ( $without_password || $is_reset_link_flow ) {
		if ( ! $without_password ) {
			$password_helper = __( 'We\'ll email you a link to choose a new password.', 'newspack-plugin' );
		} elseif ( My_Account_UI_V1_Passwords::can_sign_in_with_code( $user ) ) {
			$password_helper = __( 'You sign in with a code we email you. Add a password if you\'d rather use one.', 'newspack-plugin' );
		} elseif ( \Newspack\Magic_Link::can_magic_link( $user->ID ) ) {
			$password_helper = __( 'You sign in with a link we email you. Add a password if you\'d rather use one.', 'newspack-plugin' );
		} else {
			$password_helper = __( 'You don\'t have a password yet. Add one to sign in with it.', 'newspack-plugin' );
		}
	} elseif ( My_Account_UI_V1_Passwords::can_sign_in_with_code( $user ) ) {
		$password_helper = __( 'You sign in with a password. You can also use a code we email you.', 'newspack-plugin' );
	} else {
		$password_helper = __( "Use a password you don't use on other sites.", 'newspack-plugin' );
	}
	?>
	<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__settings-card">
		<div class="newspack-my-account__settings-row-header newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--justify-between newspack-ui__stack--align-center newspack-ui__stack--gap-3">
			<div class="newspack-my-account__settings-row-text newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
				<h2 class="newspack-ui__font--m"><?php \esc_html_e( 'Password', 'newspack-plugin' ); ?></h2>
				<p class="newspack-ui__helper-text"><?php echo \esc_html( $password_helper ); ?></p>
			</div>
			<?php if ( ! $has_password_form ) : ?>
			<a id="newspack-my-account__reset-password" class="newspack-ui__button newspack-ui__button--secondary newspack-ui__button--small" href="<?php echo '?' . \esc_attr( $newspack_reset_password_arg ) . '=' . \esc_attr( \wp_create_nonce( $newspack_reset_password_arg ) ); ?>">
				<?php echo \esc_html( $without_password ? __( 'Add a password', 'newspack-plugin' ) : __( 'Reset password', 'newspack-plugin' ) ); ?>
			</a>
			<?php else : ?>
			<a
				id="newspack-my-account__change-password-toggle"
				class="newspack-ui__button newspack-ui__button--secondary newspack-ui__button--small"
				href="<?php echo \esc_url( My_Account_UI_V1_Passwords::get_password_section_url( true ) ); ?>"
				data-change-password-toggle
				<?php echo My_Account_UI_V1_Passwords::opens_on_load() ? 'data-open-on-load' : ''; ?>
			>
				<?php \esc_html_e( 'Change password', 'newspack-plugin' ); ?>
			</a>
			<?php endif; ?>
		</div>
		<?php
		if ( $has_password_form ) {
			if ( My_Account_UI_V1_Passwords::is_password_form_open() ) {
				My_Account_UI_V1_Passwords::print_change_password_noscript_form();
			}
			My_Account_UI_V1_Passwords::print_change_password_modal();
		}
		?>
	</div>
</section>

	<?php if ( WooCommerce_My_Account::can_email_confirmation_links() ) : ?>
<section id="delete-account" class="newspack-my-account__settings-row">
	<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__settings-card">
		<div class="newspack-my-account__settings-row-header newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--justify-between newspack-ui__stack--align-center newspack-ui__stack--gap-3">
			<div class="newspack-my-account__settings-row-text newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
				<h2 class="newspack-ui__font--m"><?php \esc_html_e( 'Delete account', 'newspack-plugin' ); ?></h2>
				<p class="newspack-ui__helper-text"><?php echo \esc_html( My_Account_UI_V1::get_delete_account_summary( (int) $user->ID ) ); ?></p>
			</div>
			<a class="newspack-ui__button newspack-ui__button--destructive newspack-ui__button--outline newspack-ui__button--small" href="<?php echo '?' . \esc_attr( $newspack_delete_account_arg ) . '=' . \esc_attr( WooCommerce_My_Account::get_delete_account_nonce() ); ?>">
				<?php \esc_html_e( 'Delete account', 'newspack-plugin' ); ?>
			</a>
		</div>
	</div>
</section>
	<?php endif; ?>
<?php endif; ?>

<?php \do_action( 'newspack_woocommerce_after_edit_account_form' ); ?>
