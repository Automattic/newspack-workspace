<?php
/**
 * A card for a subscription in progress, on the Subscriptions and Donations pages.
 *
 * @var array $args {
 *     @type \WC_Subscription $subscription The subscription.
 *     @type string           $title        Card title, escaped.
 *     @type string           $badge        Optional badge label, such as the group label.
 *     @type string[]         $meta         Lines under the title, escaped.
 *     @type string           $action_label Label of the link to the subscription's page.
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$subscription = $args['subscription'];
$card_title   = (string) $args['title'];
$badge        = (string) ( $args['badge'] ?? '' );
$meta         = array_filter( (array) ( $args['meta'] ?? [] ) );
?>
<div class="newspack-ui__box newspack-ui__box--border newspack-my-account__subscription-card">
	<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--gap-3 newspack-ui__stack--align-center newspack-ui__stack--justify-between">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-my-account__subscription-card__details">
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--gap-2 newspack-ui__stack--wrap newspack-ui__stack--align-center">
				<strong class="newspack-ui__font--bold newspack-my-account__subscription-card__title"><?php echo wp_kses_post( $card_title ); ?></strong>
				<?php if ( $badge ) : ?>
					<span class="newspack-ui__badge newspack-ui__badge--secondary"><?php echo esc_html( $badge ); ?></span>
				<?php endif; ?>
				<span class="newspack-ui__font--xs"><?php My_Account_UI_V1::render_subscription_status( $subscription ); ?></span>
			</div>
			<?php foreach ( $meta as $line ) : ?>
				<span class="newspack-ui__font--xs newspack-my-account__subscription-card__meta"><?php echo wp_kses_post( $line ); ?></span>
			<?php endforeach; ?>
		</div>
		<a href="<?php echo esc_url( $subscription->get_view_order_url() ); ?>" class="newspack-ui__button newspack-ui__button--ghost">
			<?php echo esc_html( $args['action_label'] ); ?>
			<span class="screen-reader-text"><?php echo esc_html( wp_strip_all_tags( $card_title ) ); ?></span>
			<?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?>
		</a>
	</div>
</div>
