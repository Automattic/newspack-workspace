<?php
/**
 * The Overview on the My Account root URL: the reader's subscriptions, donations or free
 * account across the page, as the Subscriptions and Donations pages show them, then
 * newsletters and the account side by side. Fires WooCommerce's dashboard action after
 * them, as the template it replaces does.
 *
 * @var array $args {
 *     @type array[] $cards The cards, from My_Account_Overview::get_cards(). Built for the current reader when WooCommerce loads the template.
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$cards = isset( $args['cards'] ) ? (array) $args['cards'] : My_Account_Overview::get_cards( get_current_user_id() );
$wide  = array_values( array_filter( $cards, fn( $card ) => ! empty( $card['wide'] ) ) );
$grid  = array_values( array_filter( $cards, fn( $card ) => empty( $card['wide'] ) ) );
?>
<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-5 newspack-my-account__overview">
	<?php if ( ! empty( $wide ) ) : ?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
			<?php
			foreach ( $wide as $card ) {
				$main_action  = null;
				$actions_html = '';
				foreach ( (array) ( $card['actions'] ?? [] ) as $card_action ) {
					if ( isset( $card_action['html'] ) ) {
						$actions_html .= $card_action['html'];
					} elseif ( ! $main_action ) {
						$main_action = $card_action;
					}
				}
				My_Account_Subscriptions::render_card(
					[
						'subscription' => $card['subscription'] ?? null,
						'url'          => $main_action['url'] ?? '',
						'title'        => $card['title'],
						'badge'        => $card['badge'] ?? '',
						'meta'         => (array) ( $card['lines'] ?? [] ),
						'action_label' => $main_action['label'] ?? '',
						'actions_html' => $actions_html,
						'card_expiry'  => false,
					]
				);
			}
			?>
		</div>
	<?php endif; ?>
	<?php if ( ! empty( $grid ) ) : ?>
		<div class="newspack-ui__grid newspack-ui__grid--gap-3 newspack-my-account__overview-grid<?php echo 1 === count( $grid ) ? ' newspack-my-account__overview-grid--single' : ''; ?>">
			<?php foreach ( $grid as $card ) : ?>
				<div class="newspack-ui__box newspack-ui__box--border newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__overview-card newspack-my-account__overview-card--<?php echo esc_attr( $card['key'] ); ?>">
					<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-my-account__overview-card__details">
						<h2 class="newspack-ui__font--s newspack-ui__font--bold newspack-my-account__overview-card__title"><?php echo wp_kses( $card['title'], My_Account_Subscriptions::get_allowed_html() ); ?></h2>
						<?php if ( ! empty( $card['lines'] ) ) : ?>
							<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
								<?php foreach ( (array) $card['lines'] as $line ) : ?>
									<p class="newspack-ui__font--xs newspack-ui__color-text-gray"><?php echo wp_kses( $line, My_Account_Subscriptions::get_allowed_html() ); ?></p>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
					</div>
					<?php if ( ! empty( $card['actions'] ) ) : ?>
						<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--align-center newspack-ui__stack--gap-3 newspack-my-account__overview-card__actions">
							<?php foreach ( $card['actions'] as $card_action ) : ?>
								<?php
								if ( isset( $card_action['html'] ) ) {
									echo $card_action['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Checkout button markup, escaped as it was built.
									continue;
								}
								?>
								<a href="<?php echo esc_url( $card_action['url'] ); ?>" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small">
									<?php echo esc_html( $card_action['label'] ); ?>
									<?php if ( ! empty( $card_action['context'] ) ) : ?>
										<span class="screen-reader-text"><?php echo esc_html( wp_strip_all_tags( $card_action['context'] ) ); ?></span>
									<?php endif; ?>
									<?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?>
								</a>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
<?php
/** This action is documented in WooCommerce's myaccount/dashboard.php template. */
do_action( 'woocommerce_account_dashboard' );
