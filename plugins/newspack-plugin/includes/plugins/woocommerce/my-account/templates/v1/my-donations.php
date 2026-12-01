<?php
/**
 * Donations section on the My Account page: live recurring donations, then previous donations.
 *
 * @var \WC_Subscription[]                $recurring_donations Recurring donations still in progress.
 * @var \WC_Order[]|\WC_Subscription[]     $previous_donations  Previous donations on this page: one-off orders and ended recurring donations, newest first.
 * @var int                                $current_page        Current page.
 * @var int                                $max_num_pages       Number of pages of previous donations.
 * @var int                                $heading_level       Level of the section headings: 2, or 3 under a host page's own title.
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
	<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__donation-list">
		<?php
		foreach ( $recurring_donations as $subscription ) :
			$hide_billing     = ( Group_Subscription::is_group_subscription( $subscription ) && Group_Subscription::user_is_member( get_current_user_id(), $subscription ) ) || Complimentary_Access::is_complimentary_order( $subscription );
			$label            = My_Account_Donations::get_frequency_label( $subscription );
			$has_next_payment = ! $hide_billing && $subscription->has_status( 'active' ) && $subscription->get_time( 'next_payment' ) > 0;
			$next_payment     = $has_next_payment ? My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'next_payment' ) ) : '';
			$shows_payment    = $has_next_payment && ! $subscription->is_manual();
			$card_title            = $hide_billing ? $label : $subscription->get_formatted_order_total();
			?>
		<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__donation-card">
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--gap-3 newspack-ui__stack--align-center newspack-ui__stack--justify-between">
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-my-account__donation-card__details">
					<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--gap-2 newspack-ui__stack--wrap newspack-ui__stack--align-center">
						<strong class="newspack-ui__font--bold newspack-my-account__donation-card__title"><?php echo $hide_billing ? esc_html( $card_title ) : wp_kses_post( $card_title ); ?></strong>
						<span class="newspack-ui__font--xs"><?php My_Account_UI_V1::render_subscription_status( $subscription ); ?></span>
					</div>
					<?php if ( $next_payment ) : ?>
						<span class="newspack-ui__font--xs newspack-my-account__donation-card__meta">
							<?php
							/* translators: %s: date of the next donation */
							echo esc_html( sprintf( __( 'Next donation: %s', 'newspack-plugin' ), $next_payment ) );
							?>
						</span>
					<?php endif; ?>
					<?php if ( $shows_payment ) : ?>
						<span class="newspack-ui__font--xs newspack-my-account__donation-card__meta"><?php echo esc_html( $subscription->get_payment_method_to_display( 'customer' ) ); ?></span>
					<?php endif; ?>
				</div>
				<a href="<?php echo esc_url( $subscription->get_view_order_url() ); ?>" class="newspack-ui__button newspack-ui__button--ghost">
					<?php esc_html_e( 'Manage donation', 'newspack-plugin' ); ?>
					<span class="screen-reader-text"><?php echo esc_html( wp_strip_all_tags( $card_title ) ); ?></span>
					<?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?>
				</a>
			</div>
		</div>
		<?php endforeach; ?>
	</div>
</section>
<?php endif; ?>

<?php if ( ! empty( $previous_donations ) ) : ?>
<section class="newspack-my-account__donations newspack-my-account__donations--previous">
	<?php
	printf(
		'<h%1$d%2$s>%3$s</h%1$d>',
		(int) $heading_level,
		3 === $heading_level ? ' class="newspack-ui__font--m"' : '',
		esc_html__( 'Previous donations', 'newspack-plugin' )
	);
	?>
	<table class="my_account_orders woocommerce-orders-table shop_table shop_table_responsive woocommerce-orders-table--subscriptions woocommerce-orders-table--donations">
		<thead>
			<tr>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-product-name"><span class="nobr"><?php esc_html_e( 'Date', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-frequency"><span class="nobr"><?php esc_html_e( 'Frequency', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-status"><span class="nobr"><?php esc_html_e( 'Status', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-total"><span class="nobr"><?php echo esc_html_x( 'Amount', 'table heading', 'newspack-plugin' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $previous_donations as $donation ) :
				$is_subscription = is_a( $donation, 'WC_Subscription' );
				$date_label      = My_Account_Donations::get_history_date_label( $donation );
				$hide_billing    = $is_subscription && ( ( Group_Subscription::is_group_subscription( $donation ) && Group_Subscription::user_is_member( get_current_user_id(), $donation ) ) || Complimentary_Access::is_complimentary_order( $donation ) );
				?>
			<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $donation->get_status() ); ?>">
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-product-name" data-title="<?php esc_attr_e( 'Date', 'newspack-plugin' ); ?>">
					<a href="<?php echo esc_url( $donation->get_view_order_url() ); ?>" aria-label="<?php /* translators: %s: the date of the donation. */ echo esc_attr( sprintf( __( 'View donation from %s', 'newspack-plugin' ), $date_label ) ); ?>"><?php echo esc_html( $date_label ); ?><?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?></a>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-frequency" data-title="<?php esc_attr_e( 'Frequency', 'newspack-plugin' ); ?>">
					<?php echo esc_html( My_Account_Donations::get_frequency_column_label( $donation ) ); ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" data-title="<?php esc_attr_e( 'Status', 'newspack-plugin' ); ?>">
					<?php
					if ( $is_subscription ) {
						My_Account_UI_V1::render_subscription_status( $donation );
					} else {
						My_Account_UI_V1::render_order_status( $donation, My_Account_UI_V1::get_order_status_label( $donation ), My_Account_UI_V1::order_can_be_paid( $donation ) );
					}
					?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-total" data-title="<?php echo esc_attr_x( 'Amount', 'table heading', 'newspack-plugin' ); ?>">
					<?php
					if ( $hide_billing ) {
						echo esc_html( '—' );
					} elseif ( $is_subscription ) {
						echo wp_kses_post( wc_price( $donation->get_total(), [ 'currency' => $donation->get_currency() ] ) );
					} else {
						echo wp_kses_post( $donation->get_formatted_order_total() );
					}
					?>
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

<?php if ( empty( $recurring_donations ) && empty( $previous_donations ) ) : ?>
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
