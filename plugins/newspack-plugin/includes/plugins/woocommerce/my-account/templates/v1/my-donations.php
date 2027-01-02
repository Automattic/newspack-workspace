<?php
/**
 * Donations section on the My Account page: the giving summary, live recurring donations, then previous donations.
 *
 * @var \WC_Subscription[]                $recurring_donations Recurring donations still in progress.
 * @var \WC_Order[]|\WC_Subscription[]     $previous_donations  Previous donations on this page: one-off orders and ended recurring donations, newest first.
 * @var int                                $current_page        Current page.
 * @var int                                $max_num_pages       Number of pages of previous donations.
 * @var int                                $heading_level       Level of the section headings: 2, or 3 under a host page's own title.
 * @var array|null                         $giving_summary      The giving summary to open the page with, from My_Account_Invoices::get_giving_summary(), or null for none.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$heading_level          = 3 === (int) ( $heading_level ?? 2 ) ? 3 : 2;
$is_hosted              = 3 === $heading_level;
$hosted_class           = $is_hosted ? ' newspack-my-account__donations--hosted' : '';
$recurring_donations    = (array) ( $recurring_donations ?? [] );
$previous_donations     = (array) ( $previous_donations ?? [] );
$user_id                = get_current_user_id();
$previous_subscriptions = array_values( array_filter( $previous_donations, fn( $donation ) => is_a( $donation, 'WC_Subscription' ) ) );
$can_lead_with_ended    = 1 === (int) ( $current_page ?? 1 ) && empty( $recurring_donations );
$lead_ended             = $can_lead_with_ended ? My_Account_Subscriptions::get_lead_ended_subscription( $previous_subscriptions, $user_id ) : null;
$giving_summary         = isset( $giving_summary ) && is_array( $giving_summary ) ? $giving_summary : null;
if ( $lead_ended ) {
	$previous_donations = array_values( array_filter( $previous_donations, fn( $donation ) => $donation !== $lead_ended ) );
}
?>
<?php
if ( $giving_summary ) :
	$statement_year = (string) $giving_summary['statement_year'];
	$has_statements = My_Account_Invoices::offers_statements();
	$amount_html    = array_merge( wp_kses_allowed_html( 'post' ), [ 'bdi' => [] ] );
	?>
<section class="newspack-my-account__donations newspack-my-account__donations--summary">
	<div class="newspack-ui__box newspack-ui__spacing-bottom--0">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
			<p class="newspack-ui__font--m newspack-ui__font--bold newspack-my-account__giving-summary-total">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: the total given, one amount per currency. 2: the date of the first donation. */
						__( 'You’ve given %1$s since %2$s', 'newspack-plugin' ),
						wp_sprintf( '%l', My_Account_Invoices::format_totals( $giving_summary['all'] ) ),
						esc_html( My_Account_Donations::format_timestamp( (int) $giving_summary['since'] ) )
					),
					$amount_html
				);
				?>
			</p>
			<?php if ( ! empty( $giving_summary['this_year'] ) || $has_statements ) : ?>
			<p class="newspack-ui__font--xs newspack-ui__color-text-gray">
				<?php
				if ( ! empty( $giving_summary['this_year'] ) ) {
					echo wp_kses(
						sprintf(
							/* translators: %s: the total given this year, one amount per currency. */
							__( 'This year: %s', 'newspack-plugin' ),
							wp_sprintf( '%l', My_Account_Invoices::format_totals( $giving_summary['this_year'] ) )
						),
						$amount_html
					);
					if ( $has_statements ) {
						echo ' <span aria-hidden="true">&middot;</span> ';
					}
				}
				?>
				<?php if ( $has_statements ) : ?>
				<a href="<?php echo esc_url( My_Account_Invoices::get_statement_url( $statement_year ) ); ?>" class="newspack-ui__link newspack-my-account__giving-summary-link" target="_blank" rel="noopener">
					<?php
					/* translators: %s: a year. */
					echo esc_html( sprintf( __( 'View your %s statement', 'newspack-plugin' ), $statement_year ) );
					?>
					<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'newspack-plugin' ); ?></span>
				</a>
				<?php endif; ?>
			</p>
			<?php endif; ?>
		</div>
	</div>
</section>
<?php endif; ?>

<?php if ( ! empty( $recurring_donations ) ) : ?>
<section class="newspack-my-account__donations newspack-my-account__donations--recurring<?php echo esc_attr( $hosted_class ); ?>">
	<?php
	printf(
		'<h%1$d%2$s>%3$s</h%1$d>',
		(int) $heading_level,
		$is_hosted ? ' class="newspack-ui__font--m"' : '',
		esc_html__( 'Recurring donations', 'newspack-plugin' )
	);
	?>
	<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
		<?php
		foreach ( $recurring_donations as $subscription ) :
			$hide_billing     = My_Account_Subscriptions::hides_billing( $subscription, $user_id );
			$has_next_payment = ! $hide_billing && $subscription->has_status( 'active' ) && $subscription->get_time( 'next_payment' ) > 0;
			$meta             = [];
			if ( $has_next_payment ) {
				/* translators: %s: date of the next donation */
				$meta[] = esc_html( sprintf( __( 'Next donation: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'next_payment' ) ) ) );
			}
			if ( $subscription->has_status( 'pending-cancel' ) && $subscription->get_time( 'end' ) > 0 ) {
				/* translators: %s: date the canceled subscription or donation ends */
				$meta[] = esc_html( sprintf( __( 'Ends: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'end' ) ) ) );
			}
			$card_title = $hide_billing ? esc_html( My_Account_Donations::get_frequency_label( $subscription ) ) : $subscription->get_formatted_order_total();
			My_Account_Subscriptions::render_card(
				[
					'subscription' => $subscription,
					'title'        => $card_title,
					'title_tag'    => 'h' . ( $heading_level + 1 ),
					'meta'         => $meta,
					'action_label' => __( 'Manage donation', 'newspack-plugin' ),
					'notice'       => My_Account_Subscriptions::get_card_notice( $subscription, $user_id, html_entity_decode( wp_strip_all_tags( $card_title ), ENT_QUOTES, 'UTF-8' ) ),
				]
			);
		endforeach;
		?>
	</div>
</section>
<?php endif; ?>

<?php if ( ! empty( $previous_donations ) || $lead_ended ) : ?>
<section class="newspack-my-account__donations newspack-my-account__donations--previous<?php echo esc_attr( $hosted_class ); ?>">
	<?php
	printf(
		'<h%1$d%2$s>%3$s</h%1$d>',
		(int) $heading_level,
		$is_hosted ? ' class="newspack-ui__font--m"' : '',
		esc_html__( 'Previous donations', 'newspack-plugin' )
	);
	if ( $lead_ended ) :
		$card_title = My_Account_Subscriptions::hides_billing( $lead_ended, $user_id ) ? esc_html( My_Account_Donations::get_frequency_label( $lead_ended ) ) : $lead_ended->get_formatted_order_total();
		?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
			<?php
			My_Account_Subscriptions::render_card(
				[
					'subscription' => $lead_ended,
					'title'        => $card_title,
					'title_tag'    => 'h' . ( $heading_level + 1 ),
					'action_label' => __( 'View donation', 'newspack-plugin' ),
					'notice'       => My_Account_Subscriptions::get_card_notice( $lead_ended, $user_id, html_entity_decode( wp_strip_all_tags( $card_title ), ENT_QUOTES, 'UTF-8' ) ),
				]
			);
			?>
		</div>
		<?php
	endif;
	if ( ! empty( $previous_donations ) ) :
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
			foreach ( My_Account_UI_V1::get_billing_rows( $previous_donations, [ My_Account_Donations::class, 'get_history_timestamp' ] ) as $billing_row ) :
				$donation        = $billing_row['item'];
				$is_payment      = 'payment' === $billing_row['type'];
				$is_subscription = is_a( $donation, 'WC_Subscription' );
				$date_label      = $is_payment ? My_Account_Donations::get_history_date_label( $donation ) : My_Account_Donations::format_timestamp( $billing_row['timestamp'] );
				$hide_billing    = $is_subscription && My_Account_Subscriptions::hides_billing( $donation, $user_id );
				$invoice_url     = $is_subscription ? '' : My_Account_Invoices::get_row_invoice_url( $donation );
				if ( 'refund' === $billing_row['type'] ) {
					/* translators: %s: the date of the refund. */
					$invoice_label = sprintf( __( 'View invoice for donation refunded on %s (opens in a new tab)', 'newspack-plugin' ), $date_label );
				} elseif ( 'refund-pending' === $billing_row['type'] ) {
					/* translators: %s: the date the refund was due from. */
					$invoice_label = sprintf( __( 'View invoice for donation with a refund pending since %s (opens in a new tab)', 'newspack-plugin' ), $date_label );
				} else {
					/* translators: %s: the date of the donation. */
					$invoice_label = sprintf( __( 'View invoice for donation from %s (opens in a new tab)', 'newspack-plugin' ), $date_label );
				}
				?>
			<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $is_payment ? $donation->get_status() : $billing_row['type'] ); ?>">
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-product-name" data-title="<?php esc_attr_e( 'Date', 'newspack-plugin' ); ?>">
					<?php if ( $is_subscription ) : ?>
						<a href="<?php echo esc_url( $donation->get_view_order_url() ); ?>" aria-label="<?php /* translators: %s: the date of the donation. */ echo esc_attr( sprintf( __( 'View donation from %s', 'newspack-plugin' ), $date_label ) ); ?>"><?php echo esc_html( $date_label ); ?><?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?></a>
					<?php elseif ( $invoice_url ) : ?>
						<a href="<?php echo esc_url( $invoice_url ); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr( $invoice_label ); ?>"><?php echo esc_html( $date_label ); ?><?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $date_label ); ?>
					<?php endif; ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-frequency" data-title="<?php esc_attr_e( 'Frequency', 'newspack-plugin' ); ?>">
					<?php echo esc_html( My_Account_Donations::get_frequency_column_label( $donation ) ); ?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" data-title="<?php esc_attr_e( 'Status', 'newspack-plugin' ); ?>">
					<?php
					if ( $is_subscription ) {
						My_Account_UI_V1::render_subscription_status_inline( $donation );
					} elseif ( $is_payment ) {
						My_Account_UI_V1::render_payment_status( $donation, My_Account_UI_V1::order_can_be_paid( $donation ) );
					} else {
						My_Account_UI_V1::render_refund_status( $billing_row );
					}
					?>
				</td>
				<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-total<?php echo $hide_billing ? ' newspack-my-account__cell--empty' : ''; ?>" data-title="<?php echo esc_attr_x( 'Amount', 'table heading', 'newspack-plugin' ); ?>">
					<?php
					if ( $hide_billing ) {
						echo esc_html( '—' );
					} elseif ( $is_subscription ) {
						echo wp_kses_post( wc_price( $donation->get_total(), [ 'currency' => $donation->get_currency() ] ) );
					} elseif ( $is_payment ) {
						My_Account_UI_V1::render_payment_amount( $donation );
					} else {
						My_Account_UI_V1::render_refund_amount( $billing_row );
					}
					?>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>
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

<?php
if ( empty( $recurring_donations ) && empty( $previous_donations ) && ! $lead_ended && 1 === (int) ( $current_page ?? 1 ) && ! $is_hosted ) :
	My_Account_Donations::render_donate_callout();
elseif ( empty( $recurring_donations ) && empty( $previous_donations ) && ! $lead_ended ) :
	?>
<p class="woocommerce-message woocommerce-message--info woocommerce-Message woocommerce-Message--info woocommerce-info">
	<?php
	printf(
		// translators: %1$s: opening anchor tag. %2$s: closing anchor tag.
		esc_html__( 'You\'ve reached the end of your donations. Go to the %1$sfirst page%2$s.', 'newspack-plugin' ),
		'<a href="' . esc_url( wc_get_endpoint_url( My_Account_Donations::get_host_endpoint(), 1 ) ) . '">',
		'</a>'
	);
	?>
</p>
<?php endif; ?>

<?php do_action( 'newspack_my_account_billing_history', $heading_level ); ?>
