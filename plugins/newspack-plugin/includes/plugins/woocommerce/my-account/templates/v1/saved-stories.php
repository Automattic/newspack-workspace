<?php
/**
 * Saved stories section on the My Account page: the reader's saved stories, or how to save one.
 *
 * @var array $args {
 *     @type array[] $stories The stories to show, from Saved_Stories::get_stories().
 *     @type int     $total   How many stories the list holds in all.
 *     @type string  $order   The list's order.
 *     @type string  $url     The page's URL.
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$stories  = (array) ( $args['stories'] ?? [] );
$total    = (int) ( $args['total'] ?? 0 );
$current  = (string) ( $args['order'] ?? Saved_Stories::ORDER_NEWEST );
$shown    = count( $stories );
$display  = My_Account_Saved_Stories::get_display();
$button   = My_Account_Saved_Stories::get_empty_button();
/* translators: %s: what the button that saves a story says, such as "Save" or "Bookmark". */
$how_to   = sprintf( __( 'Select %s as you read, and you\'ll find it here later.', 'newspack-plugin' ), Saved_Stories_Sharing::get_button_labels()['save'] );
$classes  = [
	'newspack-my-account__saved-stories',
	'newspack-my-account__saved-stories--image-' . $display['image_side'],
	'newspack-my-account__saved-stories--image-' . $display['image_size'],
];
$more_url = add_query_arg(
	[
		My_Account_Saved_Stories::ORDER_PARAM => $current,
		My_Account_Saved_Stories::SHOW_PARAM  => $shown + Saved_Stories::PER_PAGE,
	],
	(string) ( $args['url'] ?? '' )
);
?>
<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>" data-saved-stories data-order="<?php echo esc_attr( $current ); ?>" data-per-page="<?php echo esc_attr( (string) Saved_Stories::PER_PAGE ); ?>" data-total="<?php echo esc_attr( (string) $total ); ?>">
	<div data-saved-stories-list<?php echo $total ? '' : ' hidden'; ?>>
		<ul class="newspack-my-account__saved-stories__list" data-saved-stories-rows>
			<?php
			foreach ( $stories as $story ) {
				echo My_Account_Saved_Stories::get_row_html( $story ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the row's template.
			}
			?>
		</ul>
		<?php if ( $total > $shown ) : ?>
			<div class="newspack-my-account__saved-stories__more">
				<a class="newspack-ui__button newspack-ui__button--outline" data-saved-stories-more href="<?php echo esc_url( $more_url ); ?>"><?php esc_html_e( 'Load more', 'newspack-plugin' ); ?></a>
			</div>
		<?php endif; ?>
	</div>
	<div data-saved-stories-empty tabindex="-1"<?php echo $total ? ' hidden' : ''; ?>>
		<div class="newspack-ui__box newspack-ui__box--border newspack-ui__box--text-center newspack-ui__box--2x-large newspack-ui__spacing-bottom--0 newspack-my-account__saved-stories__empty">
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__stack--gap-1">
				<h2 class="newspack-ui__font--m"><?php esc_html_e( 'Nothing saved', 'newspack-plugin' ); ?></h2>
				<?php if ( Saved_Stories_Sharing::is_button_enabled() ) : ?>
					<p class="newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--3"><?php echo esc_html( $how_to ); ?></p>
				<?php endif; ?>
				<a class="newspack-ui__button newspack-ui__button--primary" href="<?php echo esc_url( $button['url'] ); ?>"><?php echo esc_html( $button['label'] ); ?></a>
			</div>
		</div>
	</div>
</div>
