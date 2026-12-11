<?php
/**
 * Custom subscription details table template.
 * - Always show "next payment" date, even if it's empty.
 * - Show "payment method" even if no next payment date, unless the subscription has ended or is ending, or the reader does not pay for it.
 * - Leave out "next payment" once the subscription has ended.
 *
 * @author   Newspack
 * @category WooCommerce Subscriptions/Templates
 * @package  Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$is_group_member_subscription = Group_Subscription::is_group_subscription( $subscription ) && Group_Subscription::user_is_member( get_current_user_id(), $subscription );
// A complimentary reader has no payments to show, so the table keeps only when their access started and ends.
$is_complimentary_subscription = ! $is_group_member_subscription && Complimentary_Access::is_complimentary_order( $subscription );

?>
<table class="shop_table subscription_details">
	<tbody>
		<?php // No status row. ?>
		<?php
		$manager_group_line = Group_Subscription::is_group_subscription( $subscription ) && Group_Subscription::user_is_manager( get_current_user_id(), $subscription ) ? Group_Subscription_MyAccount::get_group_line( $subscription, get_current_user_id() ) : '';
		if ( '' !== $manager_group_line && ! $is_group_member_subscription ) :
			?>
			<tr>
				<td><?php echo esc_html( Group_Subscription::get_label( 'singular' ) ); ?></td>
				<td><?php echo wp_kses( $manager_group_line, My_Account_Subscriptions::get_allowed_html() ); ?></td>
			</tr>
		<?php endif; ?>
		<?php if ( ! $is_group_member_subscription ) : ?>
			<?php do_action( 'wcs_subscription_details_table_before_dates', $subscription ); ?>
			<?php
			$dates_to_display = apply_filters(
				'wcs_subscription_details_table_dates_to_display',
				$is_complimentary_subscription
					? [
						'start_date' => __( 'Member since', 'newspack-plugin' ),
						'end'        => _x( 'End date', 'customer subscription table header', 'newspack-plugin' ),
					]
					: [
						'start_date'              => _x( 'First payment', 'customer subscription table header', 'newspack-plugin' ),
						'last_order_date_created' => _x( 'Latest payment', 'customer subscription table header', 'newspack-plugin' ),
						'next_payment'            => _x( 'Next payment', 'customer subscription table header', 'newspack-plugin' ),
						'end'                     => _x( 'End date', 'customer subscription table header', 'newspack-plugin' ),
						'trial_end'               => _x( 'Trial end date', 'customer subscription table header', 'newspack-plugin' ),
					],
				$subscription
			);
			foreach ( $dates_to_display as $date_type => $date_title ) :
				?>
				<?php $time = ( 'next_payment' === $date_type && ! $subscription->has_status( 'active' ) ) ? 0 : (int) $subscription->get_time( $date_type ); ?>
				<?php if ( $time > 0 || ( 'next_payment' === $date_type && ! $subscription->has_status( [ 'cancelled', 'expired', 'switched' ] ) ) ) : ?>
				<tr>
					<td><?php echo esc_html( $date_title ); ?></td>
					<td>
						<?php
						if ( $time <= 0 ) {
							echo '—';
						} elseif ( in_array( $date_type, [ 'last_order_date_created', 'next_payment' ], true ) ) {
							echo wp_kses(
								My_Account_Donations::format_subscription_date_html( $subscription, $date_type ),
								[
									'time' => [
										'datetime' => [],
										'title'    => [],
									],
								]
							);
						} else {
							echo esc_html( My_Account_Donations::format_subscription_date( $subscription, $date_type ) );
						}
						?>
					</td>
				</tr>
			<?php endif; ?>
			<?php endforeach; ?>
			<?php do_action( 'wcs_subscription_details_table_after_dates', $subscription ); ?>
		<?php endif; ?>
		<?php if ( ! $is_group_member_subscription && ! $is_complimentary_subscription && \WCS_My_Account_Auto_Renew_Toggle::can_user_toggle_auto_renewal( $subscription ) ) : ?>
			<tr>
				<td><?php esc_html_e( 'Auto renew', 'newspack-plugin' ); ?></td>
				<td>
					<div class="wcs-auto-renew-toggle">
						<?php

						$toggle_classes = array( 'subscription-auto-renew-toggle', 'subscription-auto-renew-toggle--hidden' );

						if ( $subscription->is_manual() ) {
							$toggle_label     = __( 'Enable auto renew', 'newspack-plugin' );
							$toggle_classes[] = 'subscription-auto-renew-toggle--off';

							if ( \WCS_Staging::is_duplicate_site() ) {
								$toggle_classes[] = 'subscription-auto-renew-toggle--disabled';
							}
						} else {
							$toggle_label     = __( 'Disable auto renew', 'newspack-plugin' );
							$toggle_classes[] = 'subscription-auto-renew-toggle--on';
						}
						?>
						<a href="#" class="<?php echo esc_attr( implode( ' ', $toggle_classes ) ); ?>" aria-label="<?php echo esc_attr( $toggle_label ); ?>"><i class="subscription-auto-renew-toggle__i" aria-hidden="true"></i></a>
						<?php if ( \WCS_Staging::is_duplicate_site() ) : ?>
								<small class="subscription-auto-renew-toggle-disabled-note"><?php echo esc_html__( 'Using the auto-renewal toggle is disabled while in staging mode.', 'newspack-plugin' ); ?></small>
						<?php endif; ?>
					</div>
				</td>
			</tr>
		<?php endif; ?>
		<?php
		if ( $is_group_member_subscription ) :
			$group_settings  = Group_Subscription_Settings::get_subscription_settings( $subscription );
			$product_id      = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
			$product_for_row = $product_id ? wc_get_product( $product_id ) : null;
			$product_name    = $product_for_row ? trim( (string) $product_for_row->get_name() ) : '';
			$group_name      = isset( $group_settings['name'] ) ? trim( (string) $group_settings['name'] ) : '';
			if ( '' !== $manager_group_line ) :
				?>
				<tr>
					<td><?php echo esc_html( Group_Subscription::get_label( 'singular' ) ); ?></td>
					<td><?php echo wp_kses( $manager_group_line, My_Account_Subscriptions::get_allowed_html() ); ?></td>
				</tr>
				<?php
			elseif ( '' !== $group_name && $group_name !== $product_name ) :
				?>
				<tr>
					<td><?php echo esc_html( Group_Subscription::get_label( 'singular' ) ); ?></td>
					<td><?php echo esc_html( $group_name ); ?></td>
				</tr>
				<?php
			endif;
			$owner = get_user_by( 'id', $subscription->get_user_id() );
			if ( $owner ) :
				?>
				<tr>
					<td>
						<?php
						/* translators: %s: capitalized singular group label, such as "Group" or "Team" */
						echo esc_html( sprintf( __( '%s owner', 'newspack-plugin' ), Group_Subscription::get_label( 'singular' ) ) );
						?>
					</td>
					<td><?php echo esc_html( newspack_get_user_display_label( $owner ) ); ?></td>
				</tr>
				<?php
			endif;
			$joined_at = Group_Subscription::get_member_joined_at( get_current_user_id(), $subscription );
			if ( $joined_at ) :
				?>
				<tr>
					<td><?php esc_html_e( 'Member since', 'newspack-plugin' ); ?></td>
					<td><?php echo esc_html( My_Account_Donations::format_timestamp( (int) $joined_at ) ); ?></td>
				</tr>
				<?php
			endif;
			?>
		<?php elseif ( ! $is_complimentary_subscription ) : ?>
			<?php do_action( 'wcs_subscription_details_table_before_payment_method', $subscription ); ?>
			<?php $payment_method = My_Account_Subscriptions::get_payment_method_label( $subscription, get_current_user_id() ); ?>
			<?php if ( '' !== $payment_method ) : ?>
		<tr>
			<td><?php esc_html_e( 'Payment method', 'newspack-plugin' ); ?></td>
			<td>
				<span data-is_manual="<?php echo esc_attr( wc_bool_to_string( $subscription->is_manual() ) ); ?>" class="subscription-payment-method"><?php echo esc_html( $payment_method ); ?></span>
			</td>
		</tr>
			<?php endif; ?>
		<?php endif; ?>
		<?php do_action( 'woocommerce_subscription_before_actions', $subscription ); ?>
		<?php // Action buttons moved to Newspack's subscription-header.php template. ?>
		<?php do_action( 'woocommerce_subscription_after_actions', $subscription ); ?>
	</tbody>
</table>

<?php
$notes = ! $is_group_member_subscription ? $subscription->get_customer_order_notes() : false;
if ( $notes ) :
	?>
	<h2><?php esc_html_e( 'Subscription updates', 'newspack-plugin' ); ?></h2>
	<ol class="woocommerce-OrderUpdates commentlist notes">
		<?php foreach ( $notes as $note ) : ?>
		<li class="woocommerce-OrderUpdate comment note">
			<div class="woocommerce-OrderUpdate-inner comment_container">
				<div class="woocommerce-OrderUpdate-text comment-text">
					<p class="woocommerce-OrderUpdate-meta meta"><?php echo esc_html( My_Account_Donations::format_note_date( $note->comment_date_gmt ) ); ?></p>
					<div class="woocommerce-OrderUpdate-description description">
						<?php echo wp_kses_post( wpautop( wptexturize( $note->comment_content ) ) ); ?>
					</div>
						<div class="clear"></div>
					</div>
				<div class="clear"></div>
			</div>
		</li>
		<?php endforeach; ?>
	</ol>
<?php endif; ?>
