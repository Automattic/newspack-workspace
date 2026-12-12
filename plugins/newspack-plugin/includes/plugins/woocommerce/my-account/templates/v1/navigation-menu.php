<?php
/**
 * My Account navigation markup, shared by the WooCommerce and native account pages.
 *
 * Expects these variables in scope:
 *
 * @var array{url: string, label: string, story_label?: string, is_back?: bool} $back_link The link beside Sign out: My Account's exit, or a back link with a chevron when `is_back` is set.
 * @var array[]                          $nav_items        Items with `url`, `label`, `classes` and `is_current`.
 * @var string                           $sign_out_url     Sign-out URL, or an empty string to leave sign-out out.
 * @var string                           $sign_out_label   Sign-out label.
 *
 * @package Newspack
 */

use Newspack\My_Account_Sign_In_Redirect;
use Newspack\Newspack_UI_Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$site_icon_url = apply_filters( 'newspack_my_account_site_logo_url', get_site_icon_url( 96 ) );
$site_name     = get_bloginfo( 'name' );
$shows_pages   = ! My_Account_Sign_In_Redirect::reader_must_verify();
?>
<div class="woocommerce-MyAccount-navigation newspack-ui<?php echo $shows_pages ? '' : ' newspack-my-account__navigation--verify'; ?>">
	<nav class="newspack-my-account__navigation-pages" aria-label="<?php esc_attr_e( 'Account pages', 'newspack-plugin' ); ?>">
		<div class="newspack-my-account__navigation-header">
			<?php if ( ! empty( $site_icon_url ) ) : ?>
			<a class="newspack-my-account__site-logo" href="<?php echo esc_url( home_url( '/' ) ); ?>">
				<img src="<?php echo esc_url( $site_icon_url ); ?>" alt="<?php echo esc_attr( $site_name ? $site_name : __( 'Go to homepage', 'newspack-plugin' ) ); ?>" />
			</a>
			<?php endif; ?>

			<div class="newspack-my-account__navigation-back newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--justify-between newspack-ui__stack--align-center newspack-ui__stack--gap-3">
				<a
					href="<?php echo esc_url( $back_link['url'] ); ?>"
					class="newspack-my-account__home-link newspack-ui__link"
					<?php if ( ! empty( $back_link['story_label'] ) ) : ?>
					data-story-label="<?php echo esc_attr( $back_link['story_label'] ); ?>"
					<?php endif; ?>
				>
					<?php
					if ( ! empty( $back_link['is_back'] ) ) {
						Newspack_UI_Icons::print_svg( 'chevronLeft' );
					}
					?>
					<?php echo esc_html( $back_link['label'] ); ?>
				</a>
				<?php if ( $sign_out_url ) : ?>
				<a href="<?php echo esc_url( $sign_out_url ); ?>" class="newspack-my-account__navigation-sign-out newspack-ui__link newspack-ui__link--muted">
					<?php echo esc_html( $sign_out_label ); ?>
					<?php Newspack_UI_Icons::print_svg( 'logout' ); ?>
				</a>
				<?php endif; ?>
			</div>

			<?php if ( $shows_pages ) : ?>
				<?php require __DIR__ . '/navigation-list.php'; ?>

				<div class="newspack-ui__tabs newspack-ui__tabs--scroll newspack-my-account__navigation-tabs">
					<div class="newspack-ui__tabs__list">
						<?php foreach ( $nav_items as $nav_item ) : ?>
							<a href="<?php echo esc_url( $nav_item['url'] ); ?>" <?php echo $nav_item['is_current'] ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $nav_item['label'] ); ?></a>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endif; ?>
		</div>
	</nav>

	<?php require __DIR__ . '/navigation-footer.php'; ?>
</div>
