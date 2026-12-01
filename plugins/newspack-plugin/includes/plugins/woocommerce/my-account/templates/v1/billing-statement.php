<?php
/**
 * Printable billing history statement: who it is for, the statement date, the
 * total donated in the period, and every payment in it.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$orders   = $args['orders'];
$customer = $args['customer'];
$formatted_totals = My_Account_Invoices::format_totals( $args['totals'] );
?>
<section class="newspack-billing-document__details">
	<div class="newspack-billing-document__field">
		<h2 class="newspack-billing-document__label"><?php \esc_html_e( 'Billed to', 'newspack-plugin' ); ?></h2>
		<address>
			<?php echo \wp_kses_post( implode( '<br />', $customer['lines'] ) ); ?>
			<?php if ( $customer['email'] ) : ?>
				<?php echo $customer['lines'] ? '<br />' : ''; ?><?php echo \esc_html( $customer['email'] ); ?>
			<?php endif; ?>
		</address>
	</div>
	<dl class="newspack-billing-document__meta">
		<div class="newspack-billing-document__field">
			<dt class="newspack-billing-document__label"><?php \esc_html_e( 'Statement date', 'newspack-plugin' ); ?></dt>
			<dd><?php echo \esc_html( \wp_date( \wc_date_format() ) ); ?></dd>
		</div>
	</dl>
</section>

<section class="newspack-billing-document__summary">
	<p class="newspack-billing-document__amount newspack-ui__font--l newspack-ui__font--bold">
		<?php \esc_html_e( 'Total donated:', 'newspack-plugin' ); ?>
		<?php echo $formatted_totals ? \wp_kses_post( implode( ' · ', $formatted_totals ) ) : \wp_kses_post( \wc_price( 0 ) ); ?>
	</p>
</section>

<section class="newspack-billing-document__section">
	<h2 class="newspack-ui__font--m"><?php \esc_html_e( 'Donations', 'newspack-plugin' ); ?></h2>
	<?php if ( empty( $orders ) ) : ?>
		<p><?php \esc_html_e( 'No donations in this period.', 'newspack-plugin' ); ?></p>
	<?php else : ?>
		<table class="newspack-billing-document__table newspack-billing-document__table--statement">
			<thead>
				<tr>
					<th scope="col"><?php \esc_html_e( 'Order', 'newspack-plugin' ); ?></th>
					<th scope="col"><?php \esc_html_e( 'Date', 'newspack-plugin' ); ?></th>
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
						<td>
							<a class="newspack-ui__link" href="<?php echo \esc_url( My_Account_Invoices::get_invoice_url( $order ) ); ?>">
								<?php echo \esc_html( _x( '#', 'hash before order number', 'newspack-plugin' ) . $order->get_order_number() ); ?>
							</a>
						</td>
						<td><?php echo \esc_html( \wc_format_datetime( My_Account_Invoices::get_payment_date( $order ) ) ); ?></td>
						<td><?php echo \esc_html( My_Account_Invoices::get_frequency_label( $order ) ); ?></td>
						<td><?php My_Account_UI_V1::render_status( $order->get_status(), My_Account_UI_V1::get_order_status_label( $order ) ); ?></td>
						<td class="newspack-billing-document__amount-cell">
							<?php echo \wp_kses_post( \wc_price( My_Account_Invoices::get_net_amount( $order ), [ 'currency' => $order->get_currency() ] ) ); ?>
							<?php if ( $refunded > 0 ) : ?>
								<span class="newspack-billing-document__refund newspack-ui__font--xs">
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
</section>
