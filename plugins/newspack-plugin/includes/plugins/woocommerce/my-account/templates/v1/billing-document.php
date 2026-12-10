<?php
/**
 * Printable billing document: an invoice or a billing history statement, without the
 * site's header and footer. Shows the site icon, the title beside a print button, the
 * document's details, the publisher and who it is billed to, the document's body, then
 * its totals and the publisher's footer, which print together. It is read on paper, so
 * its only links, the print button and the back link, are hidden when printed.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$publisher = $args['publisher'];
$customer  = $args['customer'];
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php wp_head(); ?>
	<style><?php echo $args['page_css']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by get_page_footer_css(), which escapes its text. ?></style>
</head>

<body <?php body_class( 'newspack-ui newspack-billing-document-page' ); ?>>
<main class="newspack-billing-document">
	<header class="newspack-billing-document__header">
		<?php if ( ! empty( $args['site_icon_url'] ) || ! empty( $args['back_link'] ) ) : ?>
			<div class="newspack-billing-document__brand">
				<?php if ( ! empty( $args['site_icon_url'] ) ) : ?>
					<img class="newspack-billing-document__site-icon" src="<?php echo \esc_url( $args['site_icon_url'] ); ?>" alt="" />
				<?php endif; ?>
				<?php if ( ! empty( $args['back_link'] ) ) : ?>
					<a class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small newspack-billing-document__back" href="<?php echo \esc_url( $args['back_link']['url'] ); ?>">
						<?php Newspack_UI_Icons::print_svg( 'arrowLeft' ); ?>
						<?php echo \esc_html( $args['back_link']['label'] ); ?>
					</a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<div class="newspack-billing-document__title-row newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--justify-between newspack-ui__stack--align-center newspack-ui__stack--wrap newspack-ui__stack--gap-3">
			<h1 class="newspack-billing-document__title"><?php echo \esc_html( $args['heading'] ); ?></h1>
			<button type="button" class="newspack-ui__button newspack-ui__button--secondary newspack-ui__button--small newspack-billing-document__print" data-newspack-print>
				<?php \esc_html_e( 'Print or save as PDF', 'newspack-plugin' ); ?>
			</button>
		</div>
		<dl class="newspack-billing-document__details">
			<?php foreach ( $args['details'] as $detail ) : ?>
				<dt><?php echo \esc_html( $detail[0] ); ?></dt>
				<dd><?php echo $detail[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where the details are built. ?></dd>
			<?php endforeach; ?>
		</dl>
	</header>

	<div class="newspack-billing-document__parties">
		<address>
			<strong><?php echo \esc_html( $publisher['name'] ); ?></strong>
			<?php foreach ( $publisher['address'] as $address_line ) : ?>
				<br /><?php echo \wp_kses_post( $address_line ); ?>
			<?php endforeach; ?>
			<?php if ( ! empty( $publisher['email'] ) ) : ?>
				<br /><?php echo \esc_html( $publisher['email'] ); ?>
			<?php endif; ?>
		</address>
		<div>
			<h2 class="newspack-billing-document__label"><?php \esc_html_e( 'Billed to', 'newspack-plugin' ); ?></h2>
			<address>
				<?php echo \wp_kses_post( implode( '<br />', $customer['lines'] ) ); ?>
				<?php if ( $customer['email'] ) : ?>
					<?php echo $customer['lines'] ? '<br />' : ''; ?><?php echo \esc_html( $customer['email'] ); ?>
				<?php endif; ?>
			</address>
		</div>
	</div>

	<?php \load_template( $args['body_template'], false, $args ); ?>

	<?php if ( ! empty( $args['totals'] ) || ! empty( $args['footer'] ) ) : ?>
		<div class="newspack-billing-document__end">
			<?php if ( ! empty( $args['totals'] ) ) : ?>
				<table class="newspack-billing-document__totals">
					<?php foreach ( $args['totals'] as $key => $total ) : ?>
						<tr class="newspack-billing-document__total-row--<?php echo \esc_attr( $key ); ?>">
							<th scope="row"><?php echo \wp_kses_post( rtrim( trim( $total['label'] ), ':' ) ); ?></th>
							<td class="newspack-billing-document__amount-cell"><?php echo \wp_kses_post( $total['value'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</table>
			<?php endif; ?>
			<?php if ( ! empty( $args['footer'] ) ) : ?>
				<footer class="newspack-billing-document__footer">
					<?php echo \wp_kses( \wpautop( $args['footer'] ), array_diff_key( \wp_kses_allowed_html( 'post' ), [ 'a' => true ] ) ); ?>
				</footer>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
