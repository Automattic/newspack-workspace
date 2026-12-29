<?php
/**
 * The sort menu beside the Saved stories page's title.
 *
 * @var array $args {
 *     @type int    $total How many stories the list holds in all.
 *     @type string $order The list's order.
 *     @type string $url   The page's URL.
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$orders = My_Account_Saved_Stories::get_orders();
$total  = (int) ( $args['total'] ?? 0 );
?>
<div class="newspack-my-account__saved-stories-sort" data-saved-stories-sort<?php echo $total > 1 ? '' : ' hidden'; ?>>
	<div class="newspack-ui__dropdown">
		<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__dropdown__toggle" aria-expanded="false">
			<span><span class="screen-reader-text"><?php esc_html_e( 'Sort by:', 'newspack-plugin' ); ?></span> <?php echo esc_html( $orders[ $args['order'] ] ); ?></span>
			<?php Newspack_UI_Icons::print_svg( 'chevronDownSmall' ); ?>
		</button>
		<div class="newspack-ui__dropdown__content">
			<ul>
				<?php foreach ( $orders as $order_key => $order_label ) : ?>
					<li>
						<a class="newspack-ui__button newspack-ui__button--ghost" href="<?php echo esc_url( add_query_arg( My_Account_Saved_Stories::ORDER_PARAM, $order_key, $args['url'] ) ); ?>"<?php echo $order_key === $args['order'] ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $order_label ); ?></a>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	</div>
</div>
