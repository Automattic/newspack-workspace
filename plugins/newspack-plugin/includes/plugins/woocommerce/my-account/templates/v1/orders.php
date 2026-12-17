<?php
/**
 * Orders page: WooCommerce's orders table, with each refund on its own row next to the
 * payment it refunds.
 *
 * Based on WooCommerce myaccount/orders.php 9.5.0.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_before_account_orders', $has_orders );

$billing_rows = $has_orders ? My_Account_UI_V1::get_billing_rows( array_filter( array_map( 'wc_get_order', $customer_orders->orders ) ) ) : [];
?>

<?php if ( $billing_rows ) : ?>

	<table class="woocommerce-orders-table woocommerce-MyAccount-orders shop_table shop_table_responsive my_account_orders account-orders-table">
		<thead>
			<tr>
				<?php foreach ( wc_get_account_orders_columns() as $column_id => $column_name ) : ?>
					<th scope="col" class="woocommerce-orders-table__header woocommerce-orders-table__header-<?php echo esc_attr( $column_id ); ?>"><span class="nobr"><?php echo esc_html( $column_name ); ?></span></th>
				<?php endforeach; ?>
			</tr>
		</thead>

		<tbody>
			<?php
			foreach ( $billing_rows as $billing_row ) :
				$order      = $billing_row['item']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$is_payment = 'payment' === $billing_row['type'];
				?>
				<tr class="woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $is_payment ? $order->get_status() : $billing_row['type'] ); ?> order">
					<?php
					foreach ( wc_get_account_orders_columns() as $column_id => $column_name ) :
						$is_order_number = 'order-number' === $column_id;
						?>
						<?php if ( $is_order_number ) : ?>
							<th class="woocommerce-orders-table__cell woocommerce-orders-table__cell-<?php echo esc_attr( $column_id ); ?>" data-title="<?php echo esc_attr( $column_name ); ?>" scope="row">
						<?php else : ?>
							<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-<?php echo esc_attr( $column_id ); ?><?php echo $is_payment || in_array( $column_id, [ 'order-date', 'order-status', 'order-total' ], true ) ? '' : ' newspack-my-account__cell--empty'; ?>" data-title="<?php echo esc_attr( $column_name ); ?>">
						<?php endif; ?>

						<?php if ( ! $is_payment ) : ?>
							<?php
							if ( $is_order_number ) {
								My_Account_UI_V1::render_order_number_column( $order, $billing_row['type'] );
							} elseif ( 'order-date' === $column_id ) {
								My_Account_UI_V1::render_refund_date( $billing_row );
							} elseif ( 'order-status' === $column_id ) {
								My_Account_UI_V1::render_refund_status( $billing_row );
							} elseif ( 'order-total' === $column_id ) {
								My_Account_UI_V1::render_refund_amount( $billing_row );
							} else {
								echo esc_html( '—' );
							}
							?>
						<?php elseif ( has_action( 'woocommerce_my_account_my_orders_column_' . $column_id ) ) : ?>
							<?php do_action( 'woocommerce_my_account_my_orders_column_' . $column_id, $order ); ?>

						<?php elseif ( $is_order_number ) : ?>
							<a href="<?php echo esc_url( $order->get_view_order_url() ); ?>">
								<?php echo esc_html( _x( '#', 'hash before order number', 'newspack-plugin' ) . $order->get_order_number() ); ?>
							</a>

						<?php elseif ( 'order-date' === $column_id ) : ?>
							<time datetime="<?php echo esc_attr( $order->get_date_created()->date( 'c' ) ); ?>"><?php echo esc_html( wc_format_datetime( $order->get_date_created() ) ); ?></time>

						<?php elseif ( 'order-status' === $column_id ) : ?>
							<?php My_Account_UI_V1::render_payment_status( $order, false ); ?>

						<?php elseif ( 'order-total' === $column_id ) : ?>
							<?php
							$item_count = $order->get_item_count();
							/* translators: 1: formatted order total 2: total order items */
							echo wp_kses_post( sprintf( _n( '%1$s for %2$s item', '%1$s for %2$s items', $item_count, 'newspack-plugin' ), $order->get_formatted_order_total( '', false ), $item_count ) );
							?>
						<?php endif; ?>

						<?php if ( $is_order_number ) : ?>
							</th>
						<?php else : ?>
							</td>
						<?php endif; ?>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<?php do_action( 'woocommerce_before_account_orders_pagination' ); ?>

	<?php if ( 1 < $customer_orders->max_num_pages ) : ?>
		<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
			<?php if ( 1 !== $current_page ) : ?>
				<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button<?php echo esc_attr( $wp_button_class ); ?>" href="<?php echo esc_url( wc_get_endpoint_url( 'orders', $current_page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'newspack-plugin' ); ?></a>
			<?php endif; ?>

			<?php if ( intval( $customer_orders->max_num_pages ) !== $current_page ) : ?>
				<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button<?php echo esc_attr( $wp_button_class ); ?>" href="<?php echo esc_url( wc_get_endpoint_url( 'orders', $current_page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'newspack-plugin' ); ?></a>
			<?php endif; ?>
		</div>
	<?php endif; ?>

<?php else : ?>

	<?php wc_print_notice( esc_html__( 'No order has been made yet.', 'newspack-plugin' ) . ' <a class="woocommerce-Button wc-forward button' . esc_attr( $wp_button_class ) . '" href="' . esc_url( apply_filters( 'woocommerce_return_to_shop_redirect', wc_get_page_permalink( 'shop' ) ) ) . '">' . esc_html__( 'Browse products', 'newspack-plugin' ) . '</a>', 'notice' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment ?>

<?php endif; ?>

<?php do_action( 'woocommerce_after_account_orders', $has_orders ); ?>
