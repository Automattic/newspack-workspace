<?php
/**
 * A gift subscription's page, for the reader who gave it or the reader who
 * received it. Its recipient can start it. While it's unopened, its giver can send
 * its email again or now, copy the link they hand over, send it to another address
 * or cancel it; once it's opened, nobody can cancel, renew or change it. Its recipient
 * doesn't see it until it reaches them, nor ever once its giver canceled it. The giver
 * sees whether the gift is waiting for payment, was sent, is active, was canceled or
 * has ended, and once it's opened, when it started and when it ends or ended.
 *
 * @var array $args {
 *     @type \WC_Subscription $subscription The gift.
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$subscription = $args['subscription'];
$user_id      = get_current_user_id();
$is_giver     = Gift_Subscriptions::is_giver( $subscription, $user_id );
if ( ! $is_giver && ( ! Gift_Subscriptions::is_delivered( $subscription ) || Gift_Subscriptions::is_canceled_by_giver( $subscription ) ) ) {
	wc_print_notice( __( 'We couldn’t find this subscription.', 'newspack-plugin' ), 'error' );
	return;
}
$state        = Gift_Subscriptions::get_giver_state( $subscription );
$end          = (int) $subscription->get_time( 'end' );
$started      = (int) $subscription->get_meta( Gift_Subscriptions::META_OPENED );
$rows         = [];
$parent       = null;
$until        = 'ended' === $state && ! $end ? (int) $subscription->get_time( 'cancelled' ) : $end;
$date_rows    = [];
if ( $started ) {
	$date_rows[] = [ __( 'Started', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $started ) ];
}
if ( $until ) {
	$date_rows[] = 'ended' === $state
		? [ __( 'Ended', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $until ) ]
		: [ __( 'Until', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $until ) ];
}

if ( $is_giver ) {
	$gift_title = Gift_Subscriptions::get_title( $subscription );
	$recipient = Gift_Subscriptions::get_recipient_name( $subscription );
	$email     = Gift_Subscriptions::get_gift_email( $subscription );
	$paid      = (int) $subscription->get_meta( Gift_Subscriptions::META_PAID );
	$parent    = $subscription->get_parent();
	$rows[]    = [ __( 'For', 'newspack-plugin' ), $recipient !== $email ? $recipient . "\n" . $email : $email ];
	if ( $started && in_array( $state, [ 'active', 'suspended', 'ended' ], true ) ) {
		$rows = array_merge( $rows, $date_rows );
	}
	$send_at = Gift_Subscriptions::get_send_at( $subscription );
	if ( $send_at ) {
		$rows[] = [ __( 'Sends on', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $send_at ) ];
	}
	$canceled = 'canceled' === $state ? Gift_Subscriptions::get_canceled_time( $subscription ) : 0;
	if ( $canceled ) {
		$rows[] = [ __( 'Canceled', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $canceled ) ];
	}
	if ( $parent && $paid ) {
		$payment = sprintf(
			/* translators: 1: amount paid, 2: date paid. */
			__( '%1$s on %2$s', 'newspack-plugin' ),
			wp_strip_all_tags( \wc_price( $parent->get_total(), [ 'currency' => $parent->get_currency() ] ) ),
			My_Account_Donations::format_timestamp( $paid )
		);
		$method = $parent->get_payment_method_title();
		$rows[] = [ __( 'Paid', 'newspack-plugin' ), $method ? $payment . "\n" . $method : $payment ];
	}
} else {
	$gift_title = My_Account_Subscriptions::get_name( $subscription );
	$rows[] = [ __( 'From', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $subscription ) ];
	$rows = array_merge( $rows, $date_rows );
}

$group_line = Gift_Group_Subscriptions::get_details_line( $subscription, $user_id );
if ( '' !== $group_line ) {
	array_splice(
		$rows,
		1,
		0,
		[
			[
				Group_Subscription::get_label( 'singular' ),
				$group_line,
				'html' => true,
			],
		]
	);
}

$invoice_action = null;
if ( $is_giver && $parent && '' !== My_Account_Invoices::get_row_invoice_url( $parent ) ) {
	$invoice_action = My_Account_Invoices::add_invoice_action( [], $parent )[ My_Account_Invoices::INVOICE_ENDPOINT ] ?? null;
}

$giver_can_change = $is_giver && Gift_Subscriptions::is_waiting( $subscription );
$badge_modifier   = Gift_Subscriptions::get_state_modifier( $state, $is_giver );
$badge_modifier = $badge_modifier ? $badge_modifier : 'secondary';
?>
<header class="newspack-my-account__subscription--header newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--wrap newspack-ui__stack--justify-between newspack-ui__stack--align-start newspack-ui__stack--gap-4">
	<div class="newspack-my-account__subscription--title newspack-ui__font--l">
		<h1 class="newspack-my-account__page-title newspack-ui__font--l"><?php echo esc_html( $gift_title ); ?></h1>
		<span class="newspack-my-account__title-badges">
			<span class="newspack-ui__badge newspack-ui__badge--outline"><?php esc_html_e( 'Gift', 'newspack-plugin' ); ?></span>
			<span class="newspack-ui__badge newspack-ui__badge--<?php echo esc_attr( $badge_modifier ); ?>"><?php echo esc_html( Gift_Subscriptions::get_state_label( $state, $is_giver ) ); ?></span>
		</span>
	</div>
	<?php if ( $invoice_action || $giver_can_change ) : ?>
		<div class="newspack-my-account__subscription--actions newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--gap-1">
			<?php if ( $invoice_action ) : ?>
				<a class="newspack-ui__button newspack-ui__button--small newspack-ui__button--medium-on-mobile newspack-ui__button--outline <?php echo esc_attr( My_Account_Invoices::INVOICE_ENDPOINT ); ?>" href="<?php echo esc_url( $invoice_action['url'] ); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr( $invoice_action['target-aria-label'] ); ?>"><?php echo esc_html( $invoice_action['name'] ); ?></a>
			<?php endif; ?>
			<?php
			if ( $giver_can_change ) {
				My_Account_Gift_Subscriptions::render_giver_menu( $subscription );
			}
			?>
		</div>
	<?php endif; ?>
</header>

<?php
$subscribe_offer = $is_giver ? '' : My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $subscription );
if ( ! $is_giver && Gift_Subscriptions::is_waiting( $subscription ) ) {
	My_Account_Gift_Subscriptions::render_waiting_callout( $subscription );
} elseif ( $subscribe_offer ) {
	echo $subscribe_offer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped as it was built.
}
?>

<table class="shop_table subscription_details">
	<tbody>
		<?php foreach ( $rows as $row ) : ?>
			<tr>
				<td><?php echo esc_html( $row[0] ); ?></td>
				<td><?php echo ! empty( $row['html'] ) ? wp_kses( $row[1], My_Account_Subscriptions::get_allowed_html() ) : nl2br( esc_html( $row[1] ) ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<?php
if ( $is_giver && 'unpaid' === $state && ! ( $parent && $parent->needs_payment() ) ) :
	My_Account_UI_V1::render_callout(
		'',
		/* translators: %s: email address the gift is for. */
		sprintf( __( 'We’ll email %s a link to their gift once your payment goes through.', 'newspack-plugin' ), Gift_Subscriptions::get_gift_email( $subscription ) ),
		''
	);
elseif ( $is_giver && Gift_Subscriptions::has_lost_recipient( $subscription ) ) :
	My_Account_UI_V1::render_callout(
		'',
		/* translators: %s: email address the gift was for. */
		sprintf( __( 'We can’t deliver this gift to %s anymore. Change the email address to send it again.', 'newspack-plugin' ), Gift_Subscriptions::get_gift_email( $subscription ) ),
		''
	);
elseif ( $is_giver && '' !== Gift_Subscriptions::get_gift_link( $subscription ) ) :
	My_Account_Gift_Subscriptions::render_gift_link_callout( $subscription );
elseif ( $is_giver && Gift_Subscriptions::get_send_at( $subscription ) ) :
	My_Account_Gift_Subscriptions::render_scheduled_callout( $subscription );
elseif ( $is_giver && Gift_Subscriptions::is_waiting( $subscription ) && Gift_Subscriptions::is_delivered( $subscription ) && ! Gift_Subscriptions::can_resend( $subscription ) ) :
	My_Account_UI_V1::render_callout( '', Gift_Subscriptions::get_resend_limit_text( $subscription ), '' );
elseif ( $is_giver && Gift_Subscriptions::is_waiting( $subscription ) && Gift_Subscriptions::is_delivered( $subscription ) ) :
	ob_start();
	?>
	<form method="post" action="<?php echo esc_url( $subscription->get_view_order_url() ); ?>">
		<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::FORM_ACTION_FIELD ); ?>" value="resend">
		<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
		<?php wp_nonce_field( Gift_Subscriptions::FORM_ACTION_FIELD . '_resend_' . $subscription->get_id() ); ?>
		<button type="submit" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--medium-on-mobile"><?php esc_html_e( 'Resend email', 'newspack-plugin' ); ?></button>
	</form>
	<?php
	My_Account_UI_V1::render_callout(
		'',
		Gift_Subscriptions::is_email_failing( $subscription )
			/* translators: %s: email address the gift is for. */
			? sprintf( __( 'We couldn’t email %s yet. Check the address, then send it again.', 'newspack-plugin' ), Gift_Subscriptions::get_gift_email( $subscription ) )
			/* translators: %s: first name of the person the gift is for. */
			: sprintf( __( '%s hasn’t opened the gift yet. If they can’t find the email, send it again.', 'newspack-plugin' ), Gift_Subscriptions::get_recipient_first_name( $subscription ) ),
		(string) ob_get_clean()
	);
endif;

if ( $giver_can_change ) {
	My_Account_Gift_Subscriptions::render_giver_dialogs( $subscription );
}

if ( $is_giver && $subscription->get_parent_id() ) {
	\wc_get_template(
		'myaccount/related-orders.php',
		[
			'subscription'        => $subscription,
			'subscription_orders' => [ $subscription->get_parent_id() ],
			'page'                => 1,
			'max_num_pages'       => 1,
		]
	);
}
