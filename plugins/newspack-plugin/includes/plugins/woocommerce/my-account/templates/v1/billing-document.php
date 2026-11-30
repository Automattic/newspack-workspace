<?php
/**
 * Printable billing document: an invoice or a billing history statement, without the
 * site's header and footer. Shows the publisher's logo and details, a print button,
 * the document's body and the publisher's footer.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$publisher = $args['publisher'];
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php
	\add_filter(
		'pre_get_document_title',
		function() use ( $args ) {
			return $args['document_title'] . ' – ' . \get_bloginfo( 'name' );
		}
	);
	wp_head();
	?>
</head>

<body <?php body_class( 'newspack-ui newspack-billing-document-page' ); ?>>
<main class="newspack-billing-document">
	<header class="newspack-billing-document__header">
		<div class="newspack-billing-document__brand">
			<?php echo $args['logo']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup from wp_get_attachment_image(). ?>
		</div>
		<div class="newspack-billing-document__publisher newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-start newspack-ui__stack--gap-4">
			<address class="newspack-ui__font--s">
				<strong><?php echo \esc_html( $publisher['name'] ); ?></strong>
				<?php foreach ( $publisher['address'] as $address_line ) : ?>
					<br /><?php echo \wp_kses_post( $address_line ); ?>
				<?php endforeach; ?>
				<?php if ( ! empty( $publisher['email'] ) ) : ?>
					<br /><a class="newspack-ui__link" href="<?php echo \esc_url( 'mailto:' . $publisher['email'] ); ?>"><?php echo \esc_html( $publisher['email'] ); ?></a>
				<?php endif; ?>
			</address>
			<button type="button" class="newspack-ui__button newspack-ui__button--secondary newspack-ui__button--small newspack-billing-document__print" data-newspack-print>
				<?php \esc_html_e( 'Print or save as PDF', 'newspack-plugin' ); ?>
			</button>
		</div>
	</header>

	<h1 class="newspack-billing-document__title newspack-ui__font--xl"><?php echo \esc_html( $args['heading'] ); ?></h1>

	<?php \load_template( $args['body_template'], false, $args ); ?>

	<?php if ( ! empty( $args['footer'] ) ) : ?>
		<footer class="newspack-billing-document__footer newspack-ui__font--xs">
			<?php echo \wp_kses_post( \wpautop( $args['footer'] ) ); ?>
		</footer>
	<?php endif; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
