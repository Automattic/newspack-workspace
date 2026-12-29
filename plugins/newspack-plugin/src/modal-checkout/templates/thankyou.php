<?php
/**
 * Login form.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 8.1.0
 *
 * @var WC_Order $order
 */

namespace Newspack_Blocks;

use Newspack_Blocks\Modal_Checkout\Checkout_Data;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce by default doesn't allow order details to be shown
 * if the order is completed using a customer email address that doesn't match
 * the currently logged in user.
 *
 * Details: https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/shortcodes/class-wc-shortcode-checkout.php#L302-L321
 *
 * For Newspack sites, we don't want to emphasize user account flows outside of
 * RAS. This custom login template replaces the login form that appears on the
 * order-received.php template with an order details summary so the experience
 * matches whether or not the email address used is already associated with an
 * existing customer account.
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
 */
// When this template replaces global/form-login.php, $order is not provided by WooCommerce.
// Retrieve it from the URL query vars, the same way WooCommerce does in the order-received endpoint.
if ( ! isset( $order ) || ! $order ) {
	$order_id = absint( \get_query_var( 'order-received' ) );
	$order    = $order_id ? \wc_get_order( $order_id ) : false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
}

$key      = isset( $_GET['key'] ) ? \wc_clean( \sanitize_text_field( \wp_unslash( $_GET['key'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$is_valid = $order && is_a( $order, 'WC_Order' ) && hash_equals( $order->get_order_key(), $key ); // Validate order key to prevent CSRF.

if ( ! $is_valid ) {
	return;
}

$is_success             = ! $order->has_status( 'failed' );
$after_success_behavior = isset( $_GET['after_success_behavior'] ) ? \sanitize_text_field( \wp_unslash( $_GET['after_success_behavior'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$after_success_token    = isset( $_GET['after_success_token'] ) ? \sanitize_text_field( \wp_unslash( $_GET['after_success_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
// Not escaped here: the value is escaped where it is output, and escaping it into the
// variable would leave it holding something other than the destination that was verified.
$after_success_url      = isset( $_GET['after_success_url'] ) ? \Newspack_Blocks\Modal_Checkout::sanitize_after_success_url( \sanitize_url( \wp_unslash( $_GET['after_success_url'] ) ), $after_success_token ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$after_success_label    = isset( $_GET['after_success_button_label'] ) ? \sanitize_text_field( \wp_unslash( $_GET['after_success_button_label'] ) ) : \Newspack_Blocks\Modal_Checkout::get_modal_checkout_labels( 'after_success' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$checkout_data          = Checkout_Data::get_checkout_data( $order );

// A behavior the reader can't act on falls back to closing the modal, so they get a
// finished checkout rather than a button that goes nowhere.
$after_success_params   = \Newspack_Blocks\Modal_Checkout::filter_after_success_params(
	[
		'after_success_behavior'     => $after_success_behavior,
		'after_success_url'          => $after_success_url,
		'after_success_button_label' => $after_success_label,
	]
);
$after_success_behavior = $after_success_params['after_success_behavior'] ?? '';
$after_success_url      = $after_success_params['after_success_url'] ?? '';
$after_success_label    = $after_success_params['after_success_button_label'] ?? \Newspack_Blocks\Modal_Checkout::get_modal_checkout_labels( 'after_success' );

$gift = null;
if (
	$is_success &&
	class_exists( '\Newspack\Gift_Subscriptions' ) &&
	method_exists( '\Newspack\Gift_Subscriptions', 'get_order_gift' )
) {
	$gift = \Newspack\Gift_Subscriptions::get_order_gift( $order );
}
$gift_paid     = $gift && $order->is_paid();
$gift_delivery = $gift && class_exists( '\Newspack\Gift_Subscriptions' ) && defined( '\Newspack\Gift_Subscriptions::META_DELIVERY' ) ? (string) $gift->get_meta( \Newspack\Gift_Subscriptions::META_DELIVERY ) : '';
$gift_send_at  = 'scheduled' === $gift_delivery ? (int) $gift->get_meta( \Newspack\Gift_Subscriptions::META_SEND_AT ) : 0;
$gift_link     = $gift_paid && 'self' === $gift_delivery && method_exists( '\Newspack\Gift_Subscriptions', 'get_gift_link' ) ? \Newspack\Gift_Subscriptions::get_gift_link( $gift ) : '';
$gift_unsent   = $gift_paid && method_exists( '\Newspack\Gift_Subscriptions', 'is_email_failing' ) && \Newspack\Gift_Subscriptions::is_email_failing( $gift );
if ( $gift_paid && $gift_send_at ) {
	$gift_title = __( 'Gift scheduled', 'newspack-plugin' );
} elseif ( $gift_paid && 'self' === $gift_delivery ) {
	$gift_title = __( 'Gift ready', 'newspack-plugin' );
} else {
	$gift_title = $gift_paid && ! $gift_unsent ? __( 'Gift sent', 'newspack-plugin' ) : __( 'Gift ordered', 'newspack-plugin' );
}
?>
<div class="woocommerce-order">
<?php if ( $gift ) : ?>
	<div class="modal-checkout-thankyou modal-checkout-thankyou--gift newspack-ui__stack newspack-ui__stack--vertical newspack-ui__spacing-bottom--5" data-modal-title="<?php echo esc_attr( $gift_title ); ?>">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
			<h2 id="modal-checkout-product-details" hidden <?php Checkout_Data::print_data_checkout_attr( $checkout_data ); ?>>
				<?php echo esc_html( $gift_title ); ?>
			</h2>
			<p>
				<?php
				if ( $gift_paid && $gift_send_at ) {
					echo esc_html(
						sprintf(
							/* translators: 1: recipient email address, 2: date the gift is emailed. */
							__( 'We’ll email %1$s on %2$s.', 'newspack-plugin' ),
							\Newspack\Gift_Subscriptions::get_gift_email( $gift ),
							wp_date( (string) get_option( 'date_format' ), $gift_send_at )
						)
					);
				} elseif ( $gift_paid && 'self' === $gift_delivery ) {
					$gift_recipient = \Newspack\Gift_Subscriptions::get_recipient_first_name( $gift );
					echo esc_html(
						sprintf(
							/* translators: %s: recipient first name, or email address. */
							__( 'Copy the gift link and give it to %s. It’s also on your gift in My Account.', 'newspack-plugin' ),
							$gift_recipient ? $gift_recipient : \Newspack\Gift_Subscriptions::get_gift_email( $gift )
						)
					);
				} elseif ( $gift_unsent ) {
					echo esc_html(
						sprintf(
							/* translators: %s: recipient email address. */
							__( 'We couldn’t email %s yet. We’ll try again soon.', 'newspack-plugin' ),
							\Newspack\Gift_Subscriptions::get_gift_email( $gift )
						)
					);
				} else {
					echo esc_html(
						sprintf(
							$gift_paid
								/* translators: %s: recipient email address. */
								? __( 'We’ve emailed %s a link to their gift.', 'newspack-plugin' )
								/* translators: %s: recipient email address. */
								: __( 'We’ll email %s a link to their gift once your payment goes through.', 'newspack-plugin' ),
							\Newspack\Gift_Subscriptions::get_gift_email( $gift )
						)
					);
				}
				?>
			</p>
			<p class="newspack-ui__color-text-gray">
				<?php
				$gift_first_name = \Newspack\Gift_Subscriptions::get_recipient_first_name( $gift );
				echo esc_html(
					$gift_first_name
						/* translators: %s: recipient first name. */
						? sprintf( __( '%s chooses when the gift starts. We’ll let you know when it does.', 'newspack-plugin' ), $gift_first_name )
						: __( 'They start the gift when they’re ready. We’ll let you know when they do.', 'newspack-plugin' )
				);
				?>
			</p>
		</div>
		<?php if ( $gift_link ) : ?>
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2 modal-checkout-gift-link">
				<button
					type="button"
					class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide"
					data-newspack-gift-link="<?php echo esc_url( $gift_link ); ?>"
					data-copied-text="<?php esc_attr_e( 'Link copied.', 'newspack-plugin' ); ?>"
					data-copy-failed-text="<?php esc_attr_e( 'We couldn’t copy the link. Copy it from the box below.', 'newspack-plugin' ); ?>"
				><?php esc_html_e( 'Copy gift link', 'newspack-plugin' ); ?></button>
				<div class="modal-checkout-gift-link__fallback" hidden><input type="text" readonly aria-label="<?php esc_attr_e( 'Gift link', 'newspack-plugin' ); ?>"></div>
			</div>
		<?php endif; ?>
	</div>
	<form>
		<?php if ( $after_success_behavior ) : ?>
			<input type="hidden" name="after_success_behavior" value="<?php echo esc_attr( $after_success_behavior ); ?>">
			<input type="hidden" name="after_success_url" value="<?php echo esc_attr( $after_success_url ); ?>">
		<?php endif; ?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__stack--gap-3">
			<button class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" id="checkout-after-success" onclick="parent.newspackCloseModalCheckout();">
				<?php esc_html_e( 'Done', 'newspack-plugin' ); ?>
			</button>
			<a href="<?php echo esc_url( $gift->get_view_order_url() ); ?>" target="_top" class="newspack-ui__link"><?php esc_html_e( 'View gift', 'newspack-plugin' ); ?></a>
		</div>
	</form>
<?php elseif ( $is_success ) : ?>
	<div class="modal-checkout-thankyou newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__spacing-bottom--5">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
			<h2 id="modal-checkout-product-details" class="newspack-ui__font--m" tabindex="-1" <?php Checkout_Data::print_data_checkout_attr( $checkout_data ); ?>>
				<?php echo esc_html( Modal_Checkout::get_modal_checkout_labels( 'checkout_success' ) ); ?>
			</h2>
			<p class="newspack-ui__color-text-gray"><?php echo esc_html( Modal_Checkout::get_post_checkout_success_text() ); ?></p>
		</div>
	</div>
	<?php do_action( 'newspack_blocks_modal_checkout_thankyou_steps', $order ); ?>
	<form>
		<?php if ( $after_success_behavior ) : ?>
			<input type="hidden" name="after_success_behavior" value="<?php echo esc_attr( $after_success_behavior ); ?>">
		<?php endif; ?>
		<?php if ( $after_success_behavior ) : ?>
			<input type="hidden" name="after_success_url" value="<?php echo esc_attr( $after_success_url ); ?>">
		<?php endif; ?>
		<button class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide" id="checkout-after-success" onclick="parent.newspackCloseModalCheckout();">
			<?php echo esc_html( $after_success_label ); ?>
		</button>
	</form>
<?php else : ?>
	<div class="newspack-ui__notice newspack-ui__notice--error newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--5" role="alert">
		<?php
		if ( method_exists( '\Newspack\Newspack_UI', 'print_notice_icon' ) ) {
			\Newspack\Newspack_UI::print_notice_icon( 'error' );
		}
		?>
		<div>
			<p>
				<?php esc_html_e( 'Unfortunately your order cannot be processed. Please attempt your purchase again.', 'newspack-plugin' ); ?>
			</p>
		</div>
	</div>
	<a href="<?php echo esc_url( $order->get_checkout_payment_url() ); ?>" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide"><?php esc_html_e( 'Pay', 'newspack-plugin' ); ?></a>
	<?php if ( is_user_logged_in() ) : ?>
		<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--justify-center newspack-ui__spacing-top--3">
			<a href="<?php echo esc_url( wc_get_page_permalink( 'myaccount' ) ); ?>" class="newspack-ui__link"><?php esc_html_e( 'My account', 'newspack-plugin' ); ?></a>
		</div>
	<?php endif; ?>
	<?php
endif;
do_action( 'newpack_blocks_modal_checkout_thankyou' );
?>
</div>
