<?php
/**
 * Custom related orders table template.
 *
 * @author   Newspack
 * @category WooCommerce Subscriptions/Templates
 * @package  Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$is_group_member_subscription = Group_Subscription::is_group_subscription( $subscription ) && Group_Subscription::user_is_member( get_current_user_id(), $subscription );

if ( $is_group_member_subscription ) {
	return;
}

$failed_payment = My_Account_Subscriptions::get_failed_payment( $subscription, get_current_user_id() );
?>
<header>
	<h2><?php esc_html_e( 'Billing history', 'newspack-plugin' ); ?></h2>
</header>

<table id="woocommerce-subscriptions-related-orders-table" class="shop_table shop_table_responsive my_account_orders woocommerce-orders-table woocommerce-MyAccount-orders woocommerce-orders-table--orders">

	<thead>
		<tr>
			<th class="order-number woocommerce-orders-table__header woocommerce-orders-table__header-order-number"><span class="nobr"><?php esc_html_e( 'Order', 'newspack-plugin' ); ?></span></th>
			<th class="order-date woocommerce-orders-table__header woocommerce-orders-table__header-order-date woocommerce-orders-table__header-order-date"><span class="nobr"><?php esc_html_e( 'Date', 'newspack-plugin' ); ?></span></th>
			<th class="order-status woocommerce-orders-table__header woocommerce-orders-table__header-order-status"><span class="nobr"><?php esc_html_e( 'Status', 'newspack-plugin' ); ?></span></th>
			<th class="order-total woocommerce-orders-table__header woocommerce-orders-table__header-order-total"><span class="nobr"><?php echo esc_html_x( 'Amount', 'table heading', 'newspack-plugin' ); ?></span></th>
		</tr>
	</thead>

	<tbody>
	<?php
	$billing_rows = My_Account_UI_V1::get_billing_rows( array_filter( array_map( 'wc_get_order', $subscription_orders ) ) );
	foreach ( $billing_rows as $billing_row ) :
		$order      = $billing_row['item']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$is_payment = 'payment' === $billing_row['type'];
		?>
		<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $is_payment ? $order->get_status() : $billing_row['type'] ); ?>">
		<td class="order-number woocommerce-orders-table__cell woocommerce-orders-table__cell-order-number" data-title="<?php esc_attr_e( 'Order', 'newspack-plugin' ); ?>">
			<?php My_Account_UI_V1::render_order_number_column( $order, $billing_row['type'] ); ?>
		</td>
		<td class="order-date woocommerce-orders-table__cell woocommerce-orders-table__cell-order-date" data-title="<?php esc_attr_e( 'Date', 'newspack-plugin' ); ?>">
			<?php
			if ( $is_payment ) :
				$order_date = $order->get_date_created();
				?>
				<time datetime="<?php echo esc_attr( $order_date->date( 'Y-m-d' ) ); ?>" title="<?php echo esc_attr( $order_date->getTimestamp() ); ?>"><?php echo wp_kses_post( $order_date->date_i18n( wc_date_format() ) ); ?></time>
			<?php else : ?>
				<?php My_Account_UI_V1::render_refund_date( $billing_row ); ?>
			<?php endif; ?>
		</td>
		<td class="order-status woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" data-title="<?php esc_attr_e( 'Status', 'newspack-plugin' ); ?>">
			<?php
			if ( $is_payment ) {
				My_Account_UI_V1::render_payment_status( $order, My_Account_UI_V1::order_can_be_paid( $order ) && ( ! $failed_payment || $failed_payment['order_id'] !== (int) $order->get_id() ) );
			} else {
				My_Account_UI_V1::render_refund_status( $billing_row );
			}
			?>
		</td>
		<td class="order-total woocommerce-orders-table__cell woocommerce-orders-table__cell-order-total" data-title="<?php echo esc_attr_x( 'Total', 'Used in data attribute. Escaped', 'newspack-plugin' ); ?>">
			<?php
			if ( $is_payment ) {
				My_Account_UI_V1::render_payment_amount( $order );
			} else {
				My_Account_UI_V1::render_refund_amount( $billing_row );
			}
			?>
		</td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>

<?php
/**
 * Allows additional content to be added following the related orders table.
 *
 * @since 2.0.0 Hook added.
 * @since 7.5.0 Additional params $subscription_orders, $page and $max_num_pages added.
 *
 * @param WC_Subscription $subscription
 * @param int[]           $subscription_orders
 * @param int             $page
 * @param int             $max_num_pages
 */
do_action( 'woocommerce_subscription_details_after_subscription_related_orders_table', $subscription, $subscription_orders, $page, $max_num_pages );
?>
