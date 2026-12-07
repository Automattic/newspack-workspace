<?php
/**
 * The Overview on the My Account root URL: a card for each thing the reader has with the
 * publication, each leading to its page.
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
if ( empty( $cards ) ) {
	return;
}
$classes = [ 'newspack-ui__grid', 'newspack-ui__grid--gap-3', 'newspack-my-account__overview' ];
if ( 1 === count( $cards ) % 2 ) {
	$classes[] = 'newspack-my-account__overview--lead';
}
?>
<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>">
	<?php foreach ( $cards as $index => $card ) : ?>
		<?php $title_id = 'newspack-my-account-overview-' . $index; ?>
		<section class="newspack-ui__box newspack-ui__box--border newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__overview-card newspack-my-account__overview-card--<?php echo esc_attr( $card['key'] ); ?>" aria-labelledby="<?php echo esc_attr( $title_id ); ?>">
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1 newspack-my-account__overview-card__details">
				<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--align-center newspack-ui__stack--gap-2">
					<h2 id="<?php echo esc_attr( $title_id ); ?>" class="newspack-ui__font--s newspack-ui__font--bold newspack-my-account__overview-card__title"><?php echo wp_kses_post( $card['title'] ); ?></h2>
					<?php if ( ! empty( $card['badge'] ) ) : ?>
						<span class="newspack-ui__badge newspack-ui__badge--secondary"><?php echo esc_html( $card['badge'] ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $card['status'] ) ) : ?>
						<span class="newspack-ui__font--xs">
							<span class="newspack-ui__badge newspack-ui__badge--<?php echo esc_attr( $card['status']['modifier'] ? $card['status']['modifier'] : 'secondary' ); ?>"><?php echo esc_html( $card['status']['label'] ); ?></span>
						</span>
					<?php endif; ?>
				</div>
				<?php foreach ( (array) ( $card['lines'] ?? [] ) as $line ) : ?>
					<p class="newspack-ui__font--xs newspack-ui__color-text-gray newspack-my-account__overview-card__line"><?php echo wp_kses_post( $line ); ?></p>
				<?php endforeach; ?>
			</div>
			<?php if ( ! empty( $card['actions'] ) ) : ?>
				<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--align-center newspack-ui__stack--gap-3 newspack-my-account__overview-card__actions">
					<?php foreach ( $card['actions'] as $card_action ) : ?>
						<?php
						if ( isset( $card_action['html'] ) ) {
							echo $card_action['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Checkout button markup, escaped as it was built.
							continue;
						}
						$new_tab = ! empty( $card_action['new_tab'] );
						?>
						<a href="<?php echo esc_url( $card_action['url'] ); ?>" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small"<?php echo $new_tab ? ' target="_blank" rel="noopener"' : ''; ?>>
							<?php echo esc_html( $card_action['label'] ); ?>
							<?php if ( ! empty( $card_action['context'] ) ) : ?>
								<span class="screen-reader-text"><?php echo esc_html( wp_strip_all_tags( $card_action['context'] ) ); ?></span>
							<?php endif; ?>
							<?php if ( $new_tab ) : ?>
								<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'newspack-plugin' ); ?></span>
							<?php endif; ?>
							<?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?>
						</a>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
</div>
