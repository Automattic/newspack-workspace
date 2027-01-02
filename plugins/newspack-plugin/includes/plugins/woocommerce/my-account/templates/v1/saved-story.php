<?php
/**
 * One story in the Saved stories list.
 *
 * @var array $args {
 *     @type array $story   The story, from Saved_Stories::get_story_data().
 *     @type array $display How the publisher wants the page to look, from My_Account_Saved_Stories::get_display().
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$story   = (array) ( $args['story'] ?? [] );
$display = $args['display'] ?? My_Account_Saved_Stories::get_display();
if ( empty( $story['id'] ) ) {
	return;
}
$image = '';
if ( $story['image_id'] ) {
	$is_large = 'large' === $display['image_size'];
	$image    = wp_get_attachment_image(
		$story['image_id'],
		$is_large ? 'medium_large' : 'medium',
		false,
		[
			'alt'     => '',
			'loading' => 'lazy',
			'sizes'   => $is_large ? '(max-width: 599px) 100vw, 267px' : '96px',
		]
	);
}
/* translators: %s: date the reader saved the story. */
$saved = sprintf( __( 'Saved %s', 'newspack-plugin' ), $story['saved_date'] );
?>
<li class="newspack-my-account__saved-story" data-story-id="<?php echo esc_attr( (string) $story['id'] ); ?>" data-saved-at="<?php echo esc_attr( (string) $story['saved_at'] ); ?>">
	<div class="newspack-my-account__saved-story__text">
		<?php if ( '' !== $story['section'] ) : ?>
			<span class="newspack-ui__badge newspack-ui__badge--outline newspack-my-account__saved-story__section"><?php echo esc_html( $story['section'] ); ?></span>
		<?php endif; ?>
		<h2 class="newspack-ui__font--m newspack-ui__font--bold newspack-my-account__saved-story__title"><a href="<?php echo esc_url( $story['url'] ); ?>" data-story-link><?php echo esc_html( $story['title'] ); ?></a></h2>
		<?php if ( $display['excerpt'] && $story['excerpt'] ) : ?>
			<p class="newspack-ui__font--xs newspack-my-account__saved-story__excerpt"><?php echo esc_html( $story['excerpt'] ); ?></p>
		<?php endif; ?>
		<div class="newspack-my-account__saved-story__meta">
			<p class="newspack-ui__font--xs newspack-ui__color-text-gray">
				<?php if ( $display['author'] && $story['byline'] ) : ?>
					<?php if ( $display['avatar'] && $story['avatars'] ) : ?>
						<span class="newspack-my-account__saved-story__avatars">
							<?php foreach ( $story['avatars'] as $avatar_url ) : ?>
								<img src="<?php echo esc_url( $avatar_url ); ?>" alt="" width="<?php echo esc_attr( (string) Saved_Stories::AVATAR_SIZE ); ?>" height="<?php echo esc_attr( (string) Saved_Stories::AVATAR_SIZE ); ?>" loading="lazy">
							<?php endforeach; ?>
						</span>
					<?php endif; ?>
					<?php echo esc_html( $story['byline'] ); ?> <span aria-hidden="true">&middot;</span>
				<?php endif; ?>
				<span class="newspack-my-account__saved-story__date"><?php echo esc_html( $saved ); ?></span>
			</p>
			<button type="button" class="newspack-ui__link" data-remove-story><?php esc_html_e( 'Remove', 'newspack-plugin' ); ?> <span class="screen-reader-text"><?php echo esc_html( $story['title'] ); ?></span></button>
		</div>
	</div>
	<?php if ( $image ) : ?>
		<a class="newspack-my-account__saved-story__image" href="<?php echo esc_url( $story['url'] ); ?>" tabindex="-1" aria-hidden="true"><?php echo $image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_get_attachment_image(). wp_kses_post() would drop its srcset and sizes. ?></a>
	<?php endif; ?>
</li>
