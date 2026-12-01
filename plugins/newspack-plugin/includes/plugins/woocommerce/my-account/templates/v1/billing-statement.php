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
	<table class="newspack-billing-document__table newspack-billing-document__table--statement">
		<thead>
			<tr>
				<th scope="col"><?php \esc_html_e( 'Date', 'newspack-plugin' ); ?></th>
				<th scope="col"><?php echo \esc_html_x( 'Invoice', 'statement column heading', 'newspack-plugin' ); ?></th>
				<th scope="col"><?php \esc_html_e( 'Frequency', 'newspack-plugin' ); ?></th>
				<th scope="col"><?php \esc_html_e( 'Status', 'newspack-plugin' ); ?></th>
				<th scope="col" class="newspack-billing-document__amount-cell"><?php echo \esc_html_x( 'Amount', 'table heading', 'newspack-plugin' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $orders as $order ) : // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$refunded = (float) $order->get_total_refunded();
				?>
				<tr>
					<td><?php echo \esc_html( \wc_format_datetime( My_Account_Invoices::get_payment_date( $order ) ) ); ?></td>
					<td>
						<a class="newspack-ui__link" href="<?php echo \esc_url( My_Account_Invoices::get_invoice_url( $order ) ); ?>">
							<?php echo \esc_html( _x( '#', 'hash before order number', 'newspack-plugin' ) . $order->get_order_number() ); ?>
						</a>
					</td>
					<td><?php echo \esc_html( My_Account_Invoices::get_frequency_label( $order ) ); ?></td>
					<td><?php My_Account_UI_V1::render_status( $order->get_status(), My_Account_UI_V1::get_order_status_label( $order ) ); ?></td>
					<td class="newspack-billing-document__amount-cell">
						<?php echo \wp_kses_post( \wc_price( My_Account_Invoices::get_net_amount( $order ), [ 'currency' => $order->get_currency() ] ) ); ?>
						<?php if ( $refunded > 0 ) : ?>
							<span class="newspack-billing-document__refund">
								<?php
								/* translators: %s: the amount refunded. */
								echo \wp_kses_post( sprintf( __( '%s refunded', 'newspack-plugin' ), \wc_price( $refunded, [ 'currency' => $order->get_currency() ] ) ) );
								?>
							</span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>
