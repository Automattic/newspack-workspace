<?php
/**
 * The links and Sign out at the bottom of My Account's navigation, shared by the
 * My Account sidebar and the My Account drawer so the two stay alike.
 *
 * Expects these variables in scope:
 *
 * @var string $sign_out_url     Sign-out URL, or an empty string to leave sign-out out.
 * @var string $sign_out_label   Sign-out label.
 * @var string $sign_out_classes Classes for the sign-out item.
 *
 * @package Newspack
 */

use Newspack\My_Account_Links;
use Newspack\Newspack_UI_Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$footer_items = My_Account_Links::get_footer_items();
$signed_in_as = wp_get_current_user()->user_email;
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
	<?php if ( $sign_out_url ) : ?>
	<ul>
		<li class="<?php echo esc_attr( $sign_out_classes ); ?>">
			<?php if ( $signed_in_as ) : ?>
			<p class="newspack-my-account__signed-in newspack-ui__font--xs">
				<span class="newspack-my-account__signed-in-label"><?php esc_html_e( 'Signed in as', 'newspack-plugin' ); ?></span>
				<span class="newspack-my-account__signed-in-email" dir="ltr" title="<?php echo esc_attr( $signed_in_as ); ?>"><?php echo esc_html( $signed_in_as ); ?></span>
			</p>
			<?php endif; ?>
			<a href="<?php echo esc_url( $sign_out_url ); ?>" class="newspack-ui__button newspack-ui__button--ghost">
				<span class="newspack-my-account__sign-out-label"><?php echo esc_html( $sign_out_label ); ?></span>
				<?php Newspack_UI_Icons::print_svg( 'logout' ); ?>
			</a>
		</li>
	</ul>
	<?php endif; ?>
</div>
