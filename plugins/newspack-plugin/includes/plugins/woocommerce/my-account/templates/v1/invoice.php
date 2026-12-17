<?php
/**
 * Printable invoice for one payment: its total and when it was paid, and its line items.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$order        = $args['order']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$date_created = $order->get_date_created();
$date_paid    = $order->get_date_paid();
?>
<p class="newspack-billing-document__summary">
	<?php
	if ( $date_paid ) {
		/* translators: 1: the amount paid. 2: the date it was paid. */
		echo \wp_kses_post( sprintf( __( '%1$s paid on %2$s', 'newspack-plugin' ), $order->get_formatted_order_total( '', false ), \esc_html( \wc_format_datetime( $date_paid ) ) ) );
	} elseif ( $date_created ) {
		/* translators: 1: the order total. 2: the date the order was placed. */
		echo \wp_kses_post( sprintf( __( 'Order of %1$s placed on %2$s', 'newspack-plugin' ), $order->get_formatted_order_total( '', false ), \esc_html( \wc_format_datetime( $date_created ) ) ) );
	} else {
		echo \wp_kses_post( $order->get_formatted_order_total( '', false ) );
	}
	?>
</p>

<table class="newspack-billing-document__table">
	<thead>
		<tr>
			<th scope="col"><?php \esc_html_e( 'Item', 'newspack-plugin' ); ?></th>
			<th scope="col" class="newspack-billing-document__amount-cell"><?php \esc_html_e( 'Amount', 'newspack-plugin' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php
		foreach ( $order->get_items() as $item ) :
			$item_lines = My_Account_Invoices::get_item_lines( $order, $item );
			?>
			<tr>
				<td>
					<?php echo \esc_html( array_shift( $item_lines ) ); ?>
					<?php if ( (int) $item->get_quantity() > 1 ) : ?>
						<?php echo \esc_html( ' × ' . $item->get_quantity() ); ?>
					<?php endif; ?>
					<?php foreach ( $item_lines as $item_line ) : ?>
						<span class="newspack-billing-document__item-detail"><?php echo \esc_html( $item_line ); ?></span>
					<?php endforeach; ?>
				</td>
				<td class="newspack-billing-document__amount-cell"><?php echo \wp_kses_post( $order->get_formatted_line_subtotal( $item ) ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

