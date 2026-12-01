<?php
/**
 * Printable billing history statement: the total donated in the period, and every
 * payment in it.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$orders           = $args['orders'];
$formatted_totals = $args['formatted_totals'];
?>
<p class="newspack-billing-document__summary">
	<?php
	/* translators: %s: the total donated in the period, one amount per currency. */
	$summary = __( 'Total donated: %s', 'newspack-plugin' );
	$amounts = array_map(
		function( $amount ) {
			return '<span class="newspack-billing-document__nowrap">' . $amount . '</span>';
		},
		$formatted_totals
	);
	echo \wp_kses_post( sprintf( $summary, implode( ' · ', $amounts ) ) );
	?>
</p>

<?php if ( empty( $orders ) ) : ?>
	<p><?php \esc_html_e( 'No donations in this period.', 'newspack-plugin' ); ?></p>
<?php else : ?>
	<table class="newspack-billing-document__table newspack-billing-document__table--statement" role="table">
		<thead role="rowgroup">
			<tr role="row">
				<th scope="col" role="columnheader"><?php \esc_html_e( 'Date', 'newspack-plugin' ); ?></th>
				<th scope="col" role="columnheader"><?php echo \esc_html_x( 'Invoice', 'statement column heading', 'newspack-plugin' ); ?></th>
				<th scope="col" role="columnheader"><?php \esc_html_e( 'Frequency', 'newspack-plugin' ); ?></th>
				<th scope="col" role="columnheader"><?php \esc_html_e( 'Status', 'newspack-plugin' ); ?></th>
				<th scope="col" role="columnheader" class="newspack-billing-document__amount-cell"><?php echo \esc_html_x( 'Amount', 'table heading', 'newspack-plugin' ); ?></th>
			</tr>
		</thead>
		<tbody role="rowgroup">
			<?php
			foreach ( $orders as $order ) : // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$amounts = My_Account_Invoices::get_statement_amounts( $order );
				?>
				<tr role="row">
					<td role="cell"><?php echo \esc_html( \wc_format_datetime( My_Account_Invoices::get_payment_date( $order ) ) ); ?></td>
					<td role="cell"><?php echo \esc_html( _x( '#', 'hash before order number', 'newspack-plugin' ) . $order->get_order_number() ); ?></td>
					<td role="cell"><?php echo \esc_html( My_Account_Invoices::get_frequency_label( $order ) ); ?></td>
					<td role="cell"><?php echo \esc_html( My_Account_Invoices::get_status_label( $order ) ); ?></td>
					<td role="cell" class="newspack-billing-document__amount-cell">
						<?php echo \wp_kses_post( \wc_price( $amounts['amount'], [ 'currency' => $order->get_currency() ] ) ); ?>
						<?php if ( $amounts['refunded'] > 0 ) : ?>
							<span class="newspack-billing-document__refund">
								<?php
								/* translators: %s: the amount refunded. */
								echo \wp_kses_post( sprintf( __( '%s refunded', 'newspack-plugin' ), \wc_price( $amounts['refunded'], [ 'currency' => $order->get_currency() ] ) ) );
								?>
							</span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>
