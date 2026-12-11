<?php
/**
 * A card for a subscription in progress, on the Subscriptions and Donations pages, or for
 * access from a one-time purchase or an institution, which passes its own status, and link
 * if it has one, in place of a subscription.
 *
 * @var array $args {
 *     @type \WC_Subscription $subscription The subscription, when the card is for one.
 *     @type string           $status       Status for the badge, as My_Account_UI_V1::render_state_badge() takes it. Required when there is no subscription; replaces the subscription's own status when given.
 *     @type string           $status_label Label for that status. Required with $status.
 *     @type string           $url          Link when there is no subscription, if any.
 *     @type string           $title        Card title, escaped.
 *     @type string           $title_tag    Element for the title: `strong` by default, or `h2` where the card is a section of the page.
 *     @type string           $badge        Optional badge label, such as the group label.
 *     @type string           $badge_variant Optional `newspack-ui__badge` modifier for that badge. Defaults to `outline`.
 *     @type string[]         $meta         Lines under the title, escaped.
 *     @type string           $action_label Label of the link, when there is one.
 *     @type bool             $fire_actions Whether to fire `woocommerce_my_subscriptions_actions` for buttons other plugins add.
 *     @type string           $notice       Optional notice at the top of the card, escaped.
 *     @type bool             $card_expiry  Whether the card warns when its card expires before the next payment. Defaults to true.
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$subscription   = $args['subscription'] ?? null;
$card_url       = $subscription ? $subscription->get_view_order_url() : (string) ( $args['url'] ?? '' );
$card_title     = (string) $args['title'];
$title_is_h2    = 'h2' === ( $args['title_tag'] ?? 'strong' );
$badge          = (string) ( $args['badge'] ?? '' );
$badge_variant  = (string) ( $args['badge_variant'] ?? 'outline' );
$meta           = array_filter( (array) ( $args['meta'] ?? [] ) );
$notice         = (string) ( $args['notice'] ?? '' );
$card_expiry    = $subscription && ( $args['card_expiry'] ?? true );
$card_to_update = $card_expiry ? ( My_Account_UI_V1::get_card_to_update( $subscription ) ?? false ) : false;
$status_label   = (string) ( $args['status_label'] ?? '' );
$more_actions   = '';
if ( $subscription && ! empty( $args['fire_actions'] ) ) {
	ob_start();
	do_action( 'woocommerce_my_subscriptions_actions', $subscription );
	$more_actions = trim( (string) ob_get_clean() );
}
?>
<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__subscription-card">
	<?php
	if ( $card_expiry ) {
		My_Account_Subscriptions::render_card_expiry_card_notice( $subscription, $card_to_update, wp_strip_all_tags( $card_title ) );
	}
	echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice markup, escaped as it was built.
	?>
	<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--gap-3 newspack-ui__stack--align-center newspack-ui__stack--justify-between">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-my-account__subscription-card__details">
			<div class="newspack-my-account__subscription-card__heading">
				<?php if ( $title_is_h2 ) : ?>
					<h2 class="newspack-ui__font--s newspack-ui__font--bold newspack-my-account__subscription-card__title"><?php echo wp_kses( $card_title, My_Account_Subscriptions::get_allowed_html() ); ?></h2>
				<?php else : ?>
					<strong class="newspack-ui__font--bold newspack-my-account__subscription-card__title"><?php echo wp_kses( $card_title, My_Account_Subscriptions::get_allowed_html() ); ?></strong>
				<?php endif; ?>
				<?php if ( $badge || $subscription || '' !== $status_label ) : ?>
					<span class="newspack-my-account__title-badges">
						<?php if ( $badge ) : ?>
							<span class="newspack-ui__badge newspack-ui__badge--<?php echo esc_attr( $badge_variant ); ?>"><?php echo esc_html( $badge ); ?></span>
						<?php endif; ?>
						<?php if ( $subscription || '' !== $status_label ) : ?>
							<span class="newspack-ui__font--xs">
								<?php
								if ( $subscription && empty( $args['status'] ) ) {
									My_Account_UI_V1::render_subscription_status( $subscription );
								} else {
									My_Account_UI_V1::render_state_badge( (string) $args['status'], $status_label );
								}
								?>
							</span>
						<?php endif; ?>
					</span>
				<?php endif; ?>
			</div>
			<?php foreach ( $meta as $line ) : ?>
				<span class="newspack-ui__font--xs newspack-my-account__subscription-card__meta"><?php echo wp_kses( $line, My_Account_Subscriptions::get_allowed_html() ); ?></span>
			<?php endforeach; ?>
		</div>
		<?php if ( $card_url ) : ?>
			<a href="<?php echo esc_url( $card_url ); ?>" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small">
				<?php echo esc_html( $args['action_label'] ); ?>
				<span class="screen-reader-text"><?php echo esc_html( wp_strip_all_tags( $card_title ) ); ?></span>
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
