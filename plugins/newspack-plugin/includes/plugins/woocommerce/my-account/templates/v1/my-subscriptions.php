<?php
/**
 * Subscriptions section on the My Account page: current subscriptions as cards, access from
 * one-time purchases and from institutions as cards, then previous subscriptions.
 *
 * Replaces the WooCommerce Subscriptions template, whose own page of subscriptions is
 * set aside so current subscriptions always lead the first page.
 *
 * @var int $current_page Current page.
 *
 * @author   Newspack
 * @category WooCommerce Subscriptions/Templates
 * @package  Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$user_id          = get_current_user_id();
$listed           = My_Account_Subscriptions::get_page( $user_id, $current_page ?? 1 );
$current_page     = $listed['current_page'];
$max_num_pages    = $listed['max_num_pages'];
$has_one_time     = 1 === $current_page && My_Account_One_Time_Access::user_has_entries( $user_id );
$has_institutions = 1 === $current_page && My_Account_Institution_Access::user_has_entries( $user_id );
$gifts            = My_Account_Gift_Subscriptions::split( $listed, $user_id );
$listed           = array_merge(
	$listed,
	[
		'current'  => $gifts['current'],
		'previous' => $gifts['previous'],
	]
);
$waiting_gifts    = 1 === $current_page ? $gifts['waiting'] : [];
$given_gifts      = 1 === $current_page ? $gifts['given'] : [];
?>
<?php
if ( 1 === $current_page ) {
	My_Account_Gift_Subscriptions::render_renewal_prompt( $listed['current'], $listed['previous'], $user_id );
}
foreach ( $waiting_gifts as $waiting_gift ) {
	My_Account_Gift_Subscriptions::render_waiting_callout( $waiting_gift );
}
?>
<?php if ( ! empty( $listed['current'] ) ) : ?>
<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--current">
	<h2><?php esc_html_e( 'Current subscriptions', 'newspack-plugin' ); ?></h2>
	<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
		<?php
		foreach ( $listed['current'] as $subscription ) :
			if ( Gift_Subscriptions::is_recipient( $subscription, $user_id ) ) {
				My_Account_Gift_Subscriptions::render_received_card( $subscription );
				continue;
			}
			$hide_billing  = My_Account_Subscriptions::hides_billing( $subscription, $user_id );
			$next_payment  = ! $hide_billing && $subscription->has_status( 'active' ) && $subscription->get_time( 'next_payment' ) > 0 ? (int) $subscription->get_time( 'next_payment' ) : 0;
			$ends_on       = $subscription->has_status( 'pending-cancel' ) ? (int) $subscription->get_time( 'end' ) : 0;
			$meta          = [];
			if ( ! $hide_billing ) {
				$meta[] = $subscription->get_formatted_order_total();
			}
			if ( $next_payment ) {
				/* translators: %s: date of the next payment */
				$meta[] = esc_html( sprintf( __( 'Next payment: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $next_payment ) ) );
				if ( ! $subscription->is_manual() ) {
					$meta[] = esc_html( $subscription->get_payment_method_to_display( 'customer' ) );
				}
			}
			if ( $ends_on ) {
				/* translators: %s: date the canceled subscription ends */
				$meta[] = esc_html( sprintf( __( 'Ends: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $ends_on ) ) );
			}
			My_Account_Subscriptions::render_card(
				[
					'subscription' => $subscription,
					'title'        => esc_html( My_Account_Subscriptions::get_name( $subscription ) ),
					'badge'        => Group_Subscription::is_group_subscription( $subscription ) ? Group_Subscription::get_label( 'singular' ) : '',
					'meta'         => $meta,
					'action_label' => __( 'Manage subscription', 'newspack-plugin' ),
					'fire_actions' => true,
				]
			);
		endforeach;
		?>
	</div>
</section>
<?php endif; ?>

<?php
if ( $has_one_time ) {
	My_Account_One_Time_Access::render_section( $user_id );
}
if ( $has_institutions ) {
	My_Account_Institution_Access::render_section( $user_id );
}
My_Account_Gift_Subscriptions::render_given_section( $given_gifts );
?>

<?php if ( empty( $listed['current'] ) && empty( $listed['previous'] ) && ! $has_one_time && ! $has_institutions && empty( $waiting_gifts ) && empty( $given_gifts ) ) : ?>
<section class="newspack-my-account__subscriptions">
<div class="woocommerce_account_subscriptions">
	<p class="no_subscriptions woocommerce-message woocommerce-message--info woocommerce-Message woocommerce-Message--info woocommerce-info">
		<?php
		if ( 1 < $current_page ) :
			printf(
				// translators: %1$s: opening anchor tag. %2$s: closing anchor tag.
				esc_html__( 'You have reached the end of subscriptions. Go to the %1$sfirst page%2$s.', 'newspack-plugin' ),
				'<a href="' . esc_url( wc_get_endpoint_url( 'subscriptions', 1 ) ) . '">',
				'</a>'
			);
		else :
			esc_html_e( 'You have no active subscriptions.', 'newspack-plugin' );
			?>
			<a class="woocommerce-Button button" href="<?php echo esc_url( apply_filters( 'woocommerce_return_to_shop_redirect', wc_get_page_permalink( 'shop' ) ) ); ?>">
				<?php esc_html_e( 'Browse products', 'newspack-plugin' ); ?>
			</a>
			<?php
		endif;
		?>
	</p>
</div>
</section>
<?php endif; ?>

<?php
if ( 1 === $current_page ) {
	My_Account_Gift_Subscriptions::render_give_callout();
}
?>

<?php if ( ! empty( $listed['previous'] ) ) : ?>
<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--previous">
	<h2><?php esc_html_e( 'Previous subscriptions', 'newspack-plugin' ); ?></h2>
	<table class="my_account_subscriptions my_account_orders woocommerce-orders-table woocommerce-MyAccount-subscriptions shop_table shop_table_responsive woocommerce-orders-table--subscriptions">
		<thead>
			<tr>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-product-name"><span class="nobr"><?php esc_html_e( 'Product', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-status"><span class="nobr"><?php esc_html_e( 'Status', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-date"><span class="nobr"><?php echo esc_html_x( 'Ended', 'table heading', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-total"><span class="nobr"><?php echo esc_html_x( 'Total', 'table heading', 'newspack-plugin' ); ?></span></th>
				<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-actions">&nbsp;</th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $listed['previous'] as $subscription ) :
				$hide_billing = My_Account_Subscriptions::hides_billing( $subscription, $user_id );
				$ended_on     = My_Account_Donations::format_timestamp( My_Account_Subscriptions::get_end_timestamp( $subscription ) );
				?>
			<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $subscription->get_status() ); ?>">
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-product-name" data-title="<?php esc_attr_e( 'Product', 'newspack-plugin' ); ?>">
					<a href="<?php echo esc_url( $subscription->get_view_order_url() ); ?>"><?php echo esc_html( My_Account_Subscriptions::get_name( $subscription ) ); ?><?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?></a>
					<?php if ( Group_Subscription::is_group_subscription( $subscription ) ) : ?>
						<span class="newspack-ui__badge newspack-ui__badge--secondary"><?php echo esc_html( Group_Subscription::get_label( 'singular' ) ); ?></span>
					<?php elseif ( Gift_Subscriptions::is_recipient( $subscription, $user_id ) ) : ?>
						<span class="newspack-ui__badge newspack-ui__badge--secondary"><?php esc_html_e( 'Gift', 'newspack-plugin' ); ?></span>
					<?php endif; ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" data-title="<?php esc_attr_e( 'Status', 'newspack-plugin' ); ?>">
					<?php
					if ( Gift_Subscriptions::is_recipient( $subscription, $user_id ) ) {
						My_Account_UI_V1::render_status( 'ended', Gift_Subscriptions::get_state_label( 'ended' ) );
					} else {
						My_Account_UI_V1::render_subscription_status( $subscription );
					}
					?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-date<?php echo $ended_on ? '' : ' newspack-my-account__cell--empty'; ?>" data-title="<?php echo esc_attr_x( 'Ended', 'table heading', 'newspack-plugin' ); ?>">
					<?php echo esc_html( $ended_on ); ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-total<?php echo $hide_billing ? ' newspack-my-account__cell--empty' : ''; ?>" data-title="<?php echo esc_attr_x( 'Total', 'table heading', 'newspack-plugin' ); ?>">
					<?php echo $hide_billing ? esc_html( '—' ) : wp_kses_post( $subscription->get_formatted_order_total() ); ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-actions">
					<?php do_action( 'woocommerce_my_subscriptions_actions', $subscription ); ?>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( 1 < $max_num_pages ) : ?>
		<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
			<?php if ( 1 !== $current_page ) : ?>
				<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button" href="<?php echo esc_url( wc_get_endpoint_url( 'subscriptions', $current_page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'newspack-plugin' ); ?></a>
			<?php endif; ?>
			<?php if ( $max_num_pages !== $current_page ) : ?>
				<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button" href="<?php echo esc_url( wc_get_endpoint_url( 'subscriptions', $current_page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'newspack-plugin' ); ?></a>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</section>
<?php endif; ?>
