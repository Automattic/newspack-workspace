<?php
/**
 * The list of My Account pages, shared by the My Account sidebar and, as the
 * template its script fills, the My Account drawer, so both lists are the same.
 *
 * Expects these variables in scope:
 *
 * @var array[] $nav_items Items with `url`, `label`, `classes` and `is_current`, and an optional
 *                         `alert`, the warning line of an item that fixes a payment problem.
 *
 * @package Newspack
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<ul class="newspack-my-account__navigation-list newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
	<?php foreach ( $nav_items as $nav_item ) : ?>
		<li class="<?php echo esc_attr( $nav_item['classes'] ); ?>">
			<a href="<?php echo esc_url( $nav_item['url'] ); ?>" <?php echo $nav_item['is_current'] ? 'aria-current="page"' : ''; ?> class="newspack-ui__button <?php echo $nav_item['is_current'] ? 'newspack-ui__button--secondary' : 'newspack-ui__button--ghost'; ?>">
				<?php if ( empty( $nav_item['alert'] ) ) : ?>
					<?php echo esc_html( $nav_item['label'] ); ?>
				<?php else : ?>
					<span class="newspack-my-account__nav-label"><?php echo esc_html( $nav_item['label'] ); ?></span>
					<?php \Newspack\My_Account_Alerts::print_menu_label( $nav_item['alert'] ); ?>
				<?php endif; ?>
			</a>
		</li>
	<?php endforeach; ?>
</ul>
