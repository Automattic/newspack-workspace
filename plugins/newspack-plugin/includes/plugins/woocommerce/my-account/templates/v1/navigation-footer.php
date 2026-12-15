<?php
/**
 * The links and Sign out at the bottom of My Account's navigation, shared by the
 * My Account sidebar and the My Account drawer so the two stay alike.
 *
 * The reader shows as their display name, or their email address when the name
 * was made from it, beside their avatar when the site is on a block theme and
 * shows avatars, with Sign out underneath.
 *
 * Expects these variables in scope:
 *
 * @var string $sign_out_url   Sign-out URL, or an empty string to leave sign-out out.
 * @var string $sign_out_label Sign-out label.
 *
 * @package Newspack
 */

use Newspack\My_Account_Links;
use Newspack\Newspack_UI_Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$footer_items = My_Account_Links::get_footer_items();
$reader       = wp_get_current_user();
$signed_in_as = $reader->user_email;
$shows_name   = ! \Newspack\Reader_Activation::has_email_derived_display_name( $reader );
$shown_text   = $shows_name ? $reader->display_name : $signed_in_as;
$sign_out_words = preg_split( '/\s+/u', trim( (string) $sign_out_label ) );
if ( false === $sign_out_words ) {
	$sign_out_words = [];
}
$sign_out_last = (string) array_pop( $sign_out_words );
?>
<div class="newspack-my-account__navigation-footer">
	<?php if ( ! empty( $footer_items ) ) : ?>
	<nav class="newspack-my-account__navigation-links" aria-label="<?php esc_attr_e( 'Site links', 'newspack-plugin' ); ?>">
		<ul>
			<?php foreach ( $footer_items as $item ) : ?>
				<li class="newspack-my-account__navigation-footer-item">
					<a class="newspack-ui__link newspack-ui__font--xs" href="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html( $item['label'] ); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>
	</nav>
	<?php endif; ?>
	<?php if ( $signed_in_as ) : ?>
	<div class="newspack-my-account__account">
		<?php
		if ( wp_is_block_theme() && get_option( 'show_avatars' ) ) {
			echo get_avatar( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_avatar() escapes its markup.
				$reader->ID,
				32,
				'',
				'',
				[
					'class'      => 'newspack-my-account__avatar',
					'extra_attr' => 'aria-hidden="true"',
				]
			);
		}
		?>
		<div class="newspack-my-account__account-details newspack-ui__font--xs">
			<p class="newspack-my-account__signed-in">
				<span class="screen-reader-text"><?php esc_html_e( 'Signed in as', 'newspack-plugin' ); ?></span>
				<span class="newspack-my-account__signed-in-email"<?php echo $shows_name ? '' : ' dir="ltr"'; ?> title="<?php echo esc_attr( $shown_text ); ?>"><?php echo esc_html( $shown_text ); ?></span>
			</p>
			<?php if ( $sign_out_url ) : ?>
			<a href="<?php echo esc_url( $sign_out_url ); ?>" class="newspack-ui__link newspack-ui__font--xs newspack-my-account__sign-out-link"><span class="newspack-my-account__sign-out-label"><?php echo esc_html( $sign_out_words ? implode( ' ', $sign_out_words ) . ' ' : '' ); ?><span class="newspack-my-account__sign-out-link-end"><?php echo esc_html( $sign_out_last ); ?><?php Newspack_UI_Icons::print_svg( 'logout' ); ?></span></span></a>
			<?php endif; ?>
		</div>
	</div>
	<?php endif; ?>
</div>
