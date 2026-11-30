<?php
/**
 * Printable invoice for one payment: who it was billed to, its number, date and
 * status, its total, and its line items and totals.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$order          = $args['order']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$billing_lines  = My_Account_Invoices::get_billing_lines( $order );
$billing_email  = $order->get_billing_email();
$date_created   = $order->get_date_created();
$date_paid      = $order->get_date_paid();
$payment_method = $order->get_payment_method_title();
$item_totals    = method_exists( $order, 'get_order_item_totals' ) ? $order->get_order_item_totals() : [];
unset( $item_totals['payment_method'] );
?>
<section class="newspack-billing-document__details">
	<div class="newspack-billing-document__field">
		<h2 class="newspack-billing-document__label"><?php \esc_html_e( 'Billed to', 'newspack-plugin' ); ?></h2>
		<address>
			<?php echo \wp_kses_post( implode( '<br />', $billing_lines ) ); ?>
			<?php if ( $billing_email ) : ?>
				<?php echo $billing_lines ? '<br />' : ''; ?><?php echo \esc_html( $billing_email ); ?>
			<?php endif; ?>
		</address>
	</div>
	<dl class="newspack-billing-document__meta">
		<?php if ( $date_created ) : ?>
			<div class="newspack-billing-document__field">
				<dt class="newspack-billing-document__label"><?php \esc_html_e( 'Invoice date', 'newspack-plugin' ); ?></dt>
				<dd><?php echo \esc_html( \wc_format_datetime( $date_created ) ); ?></dd>
			</div>
		<?php endif; ?>
		<div class="newspack-billing-document__field">
			<dt class="newspack-billing-document__label"><?php \esc_html_e( 'Invoice number', 'newspack-plugin' ); ?></dt>
			<dd><?php echo \esc_html( _x( '#', 'hash before order number', 'newspack-plugin' ) . $order->get_order_number() ); ?></dd>
		</div>
		<div class="newspack-billing-document__field">
			<dt class="newspack-billing-document__label"><?php \esc_html_e( 'Status', 'newspack-plugin' ); ?></dt>
			<dd><?php My_Account_UI_V1::render_status( $order->get_status(), My_Account_UI_V1::get_order_status_label( $order ) ); ?></dd>
		</div>
		<?php if ( $payment_method ) : ?>
			<div class="newspack-billing-document__field">
				<dt class="newspack-billing-document__label"><?php \esc_html_e( 'Payment method', 'newspack-plugin' ); ?></dt>
				<dd><?php echo \esc_html( $payment_method ); ?></dd>
			</div>
		<?php endif; ?>
	</dl>
</section>

<section class="newspack-billing-document__summary">
	<p class="newspack-billing-document__amount newspack-ui__font--l newspack-ui__font--bold"><?php echo \wp_kses_post( $order->get_formatted_order_total() ); ?></p>
	<p class="newspack-ui__font--s">
		<?php
		if ( $date_paid ) {
			/* translators: %s: the date the payment was made. */
			echo \esc_html( sprintf( __( 'Paid on %s', 'newspack-plugin' ), \wc_format_datetime( $date_paid ) ) );
		} elseif ( $date_created ) {
			/* translators: %s: the date the order was placed. */
			echo \esc_html( sprintf( __( 'Placed on %s', 'newspack-plugin' ), \wc_format_datetime( $date_created ) ) );
		}
		?>
	</p>
</section>

<section class="newspack-billing-document__section">
	<h2 class="newspack-ui__font--m"><?php \esc_html_e( 'Details', 'newspack-plugin' ); ?></h2>
	<table class="newspack-billing-document__table">
		<thead>
			<tr>
				<th scope="col"><?php \esc_html_e( 'Item', 'newspack-plugin' ); ?></th>
				<th scope="col" class="newspack-billing-document__amount-cell"><?php \esc_html_e( 'Amount', 'newspack-plugin' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $order->get_items() as $item ) : ?>
				<tr>
					<td>
						<?php echo \esc_html( $item->get_name() ); ?>
						<?php if ( (int) $item->get_quantity() > 1 ) : ?>
							<?php echo \esc_html( ' × ' . $item->get_quantity() ); ?>
						<?php endif; ?>
					</td>
					<td class="newspack-billing-document__amount-cell"><?php echo \wp_kses_post( $order->get_formatted_line_subtotal( $item ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
		<?php if ( $item_totals ) : ?>
			<tfoot>
				<?php foreach ( $item_totals as $key => $total ) : ?>
					<tr class="newspack-billing-document__total-row--<?php echo \esc_attr( $key ); ?>">
						<th scope="row"><?php echo \wp_kses_post( rtrim( trim( $total['label'] ), ':' ) ); ?></th>
						<td class="newspack-billing-document__amount-cell"><?php echo \wp_kses_post( $total['value'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tfoot>
		<?php endif; ?>
	</table>
</section>
