<?php
/**
 * Printable billing document: an invoice or a billing history statement, without the
 * site's header and footer. Shows the title and the document's details beside the site
 * icon, the publisher and who it is billed to, the document's body, then its totals and
 * the publisher's footer, which print together.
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
	<div class="newspack-billing-document__actions">
		<button type="button" class="newspack-ui__button newspack-ui__button--secondary newspack-ui__button--small" data-newspack-print>
			<?php \esc_html_e( 'Print or save as PDF', 'newspack-plugin' ); ?>
		</button>
	</div>

	<header class="newspack-billing-document__header">
		<div class="newspack-billing-document__heading">
			<h1 class="newspack-billing-document__title"><?php echo \esc_html( $args['heading'] ); ?></h1>
			<dl class="newspack-billing-document__details">
				<?php foreach ( $args['details'] as $detail ) : ?>
					<dt><?php echo \esc_html( $detail[0] ); ?></dt>
					<dd><?php echo $detail[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where the details are built. ?></dd>
				<?php endforeach; ?>
			</dl>
		</div>
		<?php if ( ! empty( $args['site_icon_url'] ) ) : ?>
			<img class="newspack-billing-document__site-icon" src="<?php echo \esc_url( $args['site_icon_url'] ); ?>" alt="" />
		<?php endif; ?>
	</header>

	<div class="newspack-billing-document__parties">
		<address>
			<strong><?php echo \esc_html( $publisher['name'] ); ?></strong>
			<?php foreach ( $publisher['address'] as $address_line ) : ?>
				<br /><?php echo \wp_kses_post( $address_line ); ?>
			<?php endforeach; ?>
			<?php if ( ! empty( $publisher['email'] ) ) : ?>
				<br /><a class="newspack-ui__link" href="<?php echo \esc_url( 'mailto:' . $publisher['email'] ); ?>"><?php echo \esc_html( $publisher['email'] ); ?></a>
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
					<?php echo \wp_kses_post( \wpautop( $args['footer'] ) ); ?>
				</footer>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
