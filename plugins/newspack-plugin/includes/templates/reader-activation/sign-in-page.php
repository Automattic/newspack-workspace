<?php
/**
 * Sign-in page template: the account page for a reader who has to sign in,
 * without the theme's header, footer or sidebar.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$newspack_back_link = Sign_In_Page::get_back_link();
$newspack_logo      = Sign_In_Page::get_logo_html();
$newspack_logo_tag  = Sign_In_Page::logo_has_name( $newspack_logo ) ? 'h1' : 'div';
$newspack_image     = Sign_In_Page::get_image_html();
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<link rel="profile" href="https://gmpg.org/xfn/11" />
	<?php wp_head(); ?>
</head>

<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link screen-reader-text" href="#main"><?php esc_html_e( 'Skip to content', 'newspack-plugin' ); ?></a>

<main id="main" class="newspack-sign-in-page__main">
	<div class="newspack-sign-in-page__panel">
		<a
			href="<?php echo esc_url( $newspack_back_link['url'] ); ?>"
			class="newspack-sign-in-page__back newspack-my-account__home-link newspack-ui__link"
			<?php if ( '' !== $newspack_back_link['story_label'] ) : ?>
			data-story-label="<?php echo esc_attr( $newspack_back_link['story_label'] ); ?>"
			<?php endif; ?>
		><?php Newspack_UI_Icons::print_svg( 'chevronLeft' ); ?><span class="newspack-my-account__home-link-label"><?php echo esc_html( $newspack_back_link['label'] ); ?></span></a>
		<div class="newspack-sign-in-page__content">
			<?php if ( '' !== $newspack_logo ) : ?>
			<<?php echo esc_attr( $newspack_logo_tag ); ?> class="newspack-sign-in-page__logo">
				<?php echo $newspack_logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built. ?>
			</<?php echo esc_attr( $newspack_logo_tag ); ?>>
			<?php endif; ?>
			<div class="newspack-sign-in-page__form">
				<?php
				if ( Sign_In_Page::is_verify_request() ) {
					Reader_Activation::render_auth_form( false );
				} elseif ( My_Account::woocommerce_owns_shell() ) {
					echo do_shortcode( '[woocommerce_my_account]' );
				} else {
					echo do_shortcode( '[newspack_my_account]' );
				}
				?>
			</div>
		</div>
	</div>
	<?php if ( '' !== $newspack_image ) : ?>
	<div class="newspack-sign-in-page__media">
		<?php echo $newspack_image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core image markup. ?>
	</div>
	<?php endif; ?>
</main>

<?php wp_footer(); ?>
</body>
</html>
