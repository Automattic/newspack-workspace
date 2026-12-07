<?php
/**
 * A card for a subscription in progress, on the Subscriptions and Donations pages, or for
 * access from a one-time purchase or an institution, which passes its own status, and link
 * if it has one, in place of a subscription.
 *
 * @var array $args {
 *     @type \WC_Subscription $subscription The subscription, when the card is for one.
 *     @type string           $status       Status for the badge when there is no subscription, as My_Account_UI_V1::render_state_badge() takes it.
 *     @type string           $status_label Label for that status.
 *     @type string           $url          Link when there is no subscription, if any.
 *     @type bool             $new_tab      Whether that link opens in a new tab.
 *     @type string           $title        Card title, escaped.
 *     @type string           $badge        Optional badge label, such as the group label.
 *     @type string[]         $meta         Lines under the title, escaped.
 *     @type string           $action_label Label of the link, when there is one.
 *     @type bool             $fire_actions Whether to fire `woocommerce_my_subscriptions_actions` for buttons other plugins add.
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$subscription   = $args['subscription'] ?? null;
$card_url       = $subscription ? $subscription->get_view_order_url() : (string) ( $args['url'] ?? '' );
$card_title     = (string) $args['title'];
$new_tab        = ! $subscription && ! empty( $args['new_tab'] );
$badge          = (string) ( $args['badge'] ?? '' );
$meta           = array_filter( (array) ( $args['meta'] ?? [] ) );
$card_to_update = $subscription ? ( My_Account_UI_V1::get_card_to_update( $subscription ) ?? false ) : false;
$more_actions   = '';
if ( $subscription && ! empty( $args['fire_actions'] ) ) {
	ob_start();
	do_action( 'woocommerce_my_subscriptions_actions', $subscription );
	$more_actions = trim( (string) ob_get_clean() );
}
?>
<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__subscription-card">
	<?php
	if ( $subscription ) {
		My_Account_Subscriptions::render_card_expiry_card_notice( $subscription, $card_to_update, wp_strip_all_tags( $card_title ) );
	}
	?>
	<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--gap-3 newspack-ui__stack--align-center newspack-ui__stack--justify-between">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-my-account__subscription-card__details">
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--gap-2 newspack-ui__stack--wrap newspack-ui__stack--align-center">
				<strong class="newspack-ui__font--bold newspack-my-account__subscription-card__title"><?php echo wp_kses_post( $card_title ); ?></strong>
				<?php if ( $badge ) : ?>
					<span class="newspack-ui__badge newspack-ui__badge--secondary"><?php echo esc_html( $badge ); ?></span>
				<?php endif; ?>
				<span class="newspack-ui__font--xs">
					<?php
					if ( $subscription ) {
						My_Account_UI_V1::render_subscription_status( $subscription );
					} else {
						My_Account_UI_V1::render_state_badge( (string) $args['status'], (string) $args['status_label'] );
					}
					?>
				</span>
			</div>
			<?php foreach ( $meta as $line ) : ?>
				<span class="newspack-ui__font--xs newspack-my-account__subscription-card__meta"><?php echo wp_kses_post( $line ); ?></span>
			<?php endforeach; ?>
		</div>
		<?php if ( $card_url ) : ?>
			<a href="<?php echo esc_url( $card_url ); ?>" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small"<?php echo $new_tab ? ' target="_blank" rel="noopener"' : ''; ?>>
				<?php echo esc_html( $args['action_label'] ); ?>
				<span class="screen-reader-text"><?php echo esc_html( wp_strip_all_tags( $card_title ) ); ?></span>
				<?php if ( $new_tab ) : ?>
					<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'newspack-plugin' ); ?></span>
				<?php endif; ?>
				<?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?>
			</a>
		<?php endif; ?>
		<?php if ( $more_actions ) : ?>
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--gap-1 newspack-ui__stack--align-center newspack-my-account__subscription-card__actions">
				<?php echo $more_actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup from the woocommerce_my_subscriptions_actions hook, which its callbacks escape. ?>
			</div>
		<?php endif; ?>
	</div>
</div>
