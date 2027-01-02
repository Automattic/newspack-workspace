<?php
/**
 * Custom template for the single Subscription page.
 * Shows the details of a particular subscription on the account page.
 *
 * @author   Newspack
 * @category WooCommerce Subscriptions/Templates
 * @package  Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

wc_print_notices();

if ( Gift_Subscriptions::is_gift( $subscription ) && ( Gift_Subscriptions::is_giver( $subscription, get_current_user_id() ) || Gift_Subscriptions::is_recipient( $subscription, get_current_user_id() ) ) ) {
	\load_template( __DIR__ . '/gift-subscription.php', false, [ 'subscription' => $subscription ] );
	return;
}

$is_group_member_subscription = Group_Subscription::is_group_subscription( $subscription )
	&& Group_Subscription::user_is_member( get_current_user_id(), $subscription );
$hide_billing                 = $is_group_member_subscription || Complimentary_Access::is_complimentary_order( $subscription );

/**
 * Newspack: Render the custom subscription page header.
 *
 * @param WC_Subscription $subscription A subscription object
 */
do_action( 'newspack_subscription_header', $subscription );

// Group members and complimentary readers don't pay for the subscription, so
// the financial totals and billing history are noise. Keep only the details
// table (which surfaces a group's manager to contact).
if ( ! $hide_billing ) {
	/**
	 * Gets subscription totals table template.
	 *
	 * @param WC_Subscription $subscription A subscription object
	 */
	do_action( 'woocommerce_subscription_totals_table', $subscription );
}

/**
 * Gets subscription details table template.
 * Newspack: Does not show action buttons, which are moved to the header template.
 *
 * @param WC_Subscription $subscription A subscription object
 */
do_action( 'woocommerce_subscription_details_table', $subscription );

if ( ! $hide_billing ) {
	/**
	 * Newspack: Related Orders table becomes the "Billing History" table.
	 */
	do_action( 'woocommerce_subscription_details_after_subscription_table', $subscription );
}

if ( $is_group_member_subscription ) :
	$leave_label = Group_Subscription_MyAccount::get_leave_label();
	?>
<section id="leave-group" class="newspack-my-account__settings-row newspack-my-account__leave-group">
	<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__settings-card">
		<div class="newspack-my-account__settings-row-header newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--justify-between newspack-ui__stack--align-center newspack-ui__stack--gap-3">
			<div class="newspack-my-account__settings-row-text newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
				<h2 class="newspack-ui__font--m"><?php echo esc_html( $leave_label ); ?></h2>
				<p class="newspack-ui__helper-text"><?php esc_html_e( 'Your access ends as soon as you leave.', 'newspack-plugin' ); ?></p>
			</div>
			<button type="button" class="newspack-ui__button newspack-ui__button--destructive newspack-ui__button--outline newspack-ui__button--small newspack-my-account__subscription--leave-group">
				<?php echo esc_html( $leave_label ); ?>
			</button>
		</div>
	</div>
</section>
	<?php
endif;

/*
 * Newspack: No customer information template (order/order-details-customer.php).
 */
?>

<div class="clear"></div>
