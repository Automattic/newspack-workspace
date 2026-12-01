<?php
/**
 * Donations section on the My Account page: recurring donations, then one-off donations.
 *
 * @var \WC_Subscription[] $recurring_donations Recurring donations.
 * @var \WC_Order[]        $one_off_donations   One-off donations on this page.
 * @var int                $current_page        Current page.
 * @var int                $max_num_pages       Number of pages of one-off donations.
 * @var int                $heading_level       Level of the section headings: 2, or 3 under a host page's own title.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$heading_level = 3 === (int) ( $heading_level ?? 2 ) ? 3 : 2;
?>
<?php if ( ! empty( $recurring_donations ) ) : ?>
<section class="newspack-my-account__donations newspack-my-account__donations--recurring">
	<?php
	printf(
		'<h%1$d%2$s>%3$s</h%1$d>',
		(int) $heading_level,
		3 === $heading_level ? ' class="newspack-ui__font--m"' : '',
		esc_html__( 'Recurring donations', 'newspack-plugin' )
	);
	?>
	<table class="my_account_orders woocommerce-orders-table shop_table shop_table_responsive woocommerce-orders-table--subscriptions woocommerce-orders-table--donations">
		<thead>
			<tr>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-product-name"><span class="nobr"><?php esc_html_e( 'Donation', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-status"><span class="nobr"><?php esc_html_e( 'Status', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-date"><span class="nobr"><?php echo esc_html_x( 'Next payment', 'table heading', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-total"><span class="nobr"><?php echo esc_html_x( 'Amount', 'table heading', 'newspack-plugin' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $recurring_donations as $subscription ) :
				$hide_billing  = ( Group_Subscription::is_group_subscription( $subscription ) && Group_Subscription::user_is_member( get_current_user_id(), $subscription ) ) || Complimentary_Access::is_complimentary_order( $subscription );
				$next_payment  = $hide_billing ? '—' : $subscription->get_date_to_display( 'next_payment' );
				$no_next_date  = $hide_billing || 0 === $subscription->get_time( 'next_payment' );
				$label         = My_Account_Donations::get_frequency_label( $subscription );
				$amount        = $hide_billing ? '' : wp_strip_all_tags( wc_price( $subscription->get_total(), [ 'currency' => $subscription->get_currency() ] ) );
				/* translators: 1: how often the donation renews, for example "Monthly donation". 2: the amount of each payment. */
				$link_label    = $amount ? sprintf( __( '%1$s of %2$s', 'newspack-plugin' ), $label, $amount ) : $label;
				$shows_payment = ! $hide_billing && ! $subscription->is_manual() && $subscription->has_status( 'active' ) && $subscription->get_time( 'next_payment' ) > 0;
				?>
			<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $subscription->get_status() ); ?>">
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-product-name" data-title="<?php esc_attr_e( 'Donation', 'newspack-plugin' ); ?>">
					<a href="<?php echo esc_url( $subscription->get_view_order_url() ); ?>" aria-label="<?php echo esc_attr( $link_label ); ?>"><?php echo esc_html( $label ); ?><?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?></a>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" data-title="<?php esc_attr_e( 'Status', 'newspack-plugin' ); ?>">
					<?php My_Account_UI_V1::render_subscription_status( $subscription ); ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-date<?php echo $no_next_date ? ' newspack-my-account__cell--empty' : ''; ?>" data-title="<?php echo esc_attr_x( 'Next payment', 'table heading', 'newspack-plugin' ); ?>">
					<?php echo esc_html( $next_payment ); ?>
					<?php if ( $shows_payment ) : ?>
						<br/><small><?php echo esc_html( $subscription->get_payment_method_to_display( 'customer' ) ); ?></small>
					<?php endif; ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-total" data-title="<?php echo esc_attr_x( 'Amount', 'table heading', 'newspack-plugin' ); ?>">
					<?php echo $hide_billing ? esc_html( '—' ) : wp_kses_post( $subscription->get_formatted_order_total() ); ?>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</section>
<?php endif; ?>

<?php if ( ! empty( $one_off_donations ) ) : ?>
<section class="newspack-my-account__donations newspack-my-account__donations--one-off">
	<?php
	printf(
		'<h%1$d%2$s>%3$s</h%1$d>',
		(int) $heading_level,
		3 === $heading_level ? ' class="newspack-ui__font--m"' : '',
		esc_html__( 'One-time donations', 'newspack-plugin' )
	);
	?>
	<table class="my_account_orders woocommerce-orders-table shop_table shop_table_responsive woocommerce-orders-table--subscriptions woocommerce-orders-table--donations">
		<thead>
			<tr>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-product-name"><span class="nobr"><?php esc_html_e( 'Date', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-status"><span class="nobr"><?php esc_html_e( 'Status', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-total"><span class="nobr"><?php echo esc_html_x( 'Amount', 'table heading', 'newspack-plugin' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $one_off_donations as $donation ) :
				$date_created = $donation->get_date_created();
				$date_label   = $date_created ? wc_format_datetime( $date_created ) : '';
				?>
			<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $donation->get_status() ); ?>">
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-product-name" data-title="<?php esc_attr_e( 'Date', 'newspack-plugin' ); ?>">
					<a href="<?php echo esc_url( $donation->get_view_order_url() ); ?>" aria-label="<?php /* translators: %s: the date of the donation. */ echo esc_attr( sprintf( __( 'View donation from %s', 'newspack-plugin' ), $date_label ) ); ?>"><?php echo esc_html( $date_label ); ?><?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?></a>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" data-title="<?php esc_attr_e( 'Status', 'newspack-plugin' ); ?>">
					<?php My_Account_UI_V1::render_order_status( $donation, My_Account_UI_V1::get_order_status_label( $donation ), My_Account_UI_V1::order_can_be_paid( $donation ) ); ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-total" data-title="<?php echo esc_attr_x( 'Amount', 'table heading', 'newspack-plugin' ); ?>">
					<?php echo wp_kses_post( $donation->get_formatted_order_total() ); ?>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( 1 < $max_num_pages ) : ?>
		<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
			<?php if ( 1 !== $current_page ) : ?>
				<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button" href="<?php echo esc_url( wc_get_endpoint_url( My_Account_Donations::get_host_endpoint(), $current_page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'newspack-plugin' ); ?></a>
			<?php endif; ?>
			<?php if ( $max_num_pages !== $current_page ) : ?>
				<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button" href="<?php echo esc_url( wc_get_endpoint_url( My_Account_Donations::get_host_endpoint(), $current_page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'newspack-plugin' ); ?></a>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</section>
<?php endif; ?>

<?php if ( empty( $recurring_donations ) && empty( $one_off_donations ) ) : ?>
<p class="woocommerce-message woocommerce-message--info woocommerce-Message woocommerce-Message--info woocommerce-info">
	<?php
	printf(
		// translators: %1$s: opening anchor tag. %2$s: closing anchor tag.
		esc_html__( 'You have reached the end of your donations. Go to the %1$sfirst page%2$s.', 'newspack-plugin' ),
		'<a href="' . esc_url( wc_get_endpoint_url( My_Account_Donations::get_host_endpoint(), 1 ) ) . '">',
		'</a>'
	);
	?>
</p>
<?php endif; ?>

<?php do_action( 'newspack_my_account_billing_history', $heading_level ); ?>
