<?php
/**
 * Gift allowance on the single subscription page: the gifts the reader has left in the
 * current period, and how gifting works.
 *
 * @var array $args {
 *     @type array   $allowance     The reader's allowance, from My_Account_Gift_Allowance::get_allowance().
 *     @type string  $interval      How often the allowance resets: `day`, `week` or `month`.
 *     @type string  $link_lifetime How long a gift link works, as the publisher set it, such as "5 days".
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$allowance     = $args['allowance'];
$link_lifetime = (string) $args['link_lifetime'];
$details       = [];
$limit         = (int) $allowance['limit'];
if ( 0 === $allowance['used'] && in_array( $args['interval'], [ 'day', 'week', 'month' ], true ) ) {
	$details[] = sprintf(
		match ( $args['interval'] ) {
			/* translators: %d: number of articles a reader can gift each day */
			'day'   => _n( 'You can gift %d article each day.', 'You can gift %d articles each day.', $limit, 'newspack-plugin' ),
			/* translators: %d: number of articles a reader can gift each week */
			'week'  => _n( 'You can gift %d article each week.', 'You can gift %d articles each week.', $limit, 'newspack-plugin' ),
			/* translators: %d: number of articles a reader can gift each month */
			'month' => _n( 'You can gift %d article each month.', 'You can gift %d articles each month.', $limit, 'newspack-plugin' ),
		},
		$limit
	);
} elseif ( $allowance['resets_at'] ) {
	/* translators: 1: number of articles a reader can gift each period, 2: date the count resets */
	$details[] = sprintf( __( 'Your allowance resets to %1$d on %2$s.', 'newspack-plugin' ), $limit, My_Account_Donations::format_timestamp( $allowance['resets_at'] ) );
}
if ( $link_lifetime ) {
	/* translators: %s: how long a gift link works, such as "5 days" */
	$details[] = sprintf( __( 'Each gift link works for %s.', 'newspack-plugin' ), $link_lifetime );
}
?>
<section class="newspack-my-account__gift-allowance newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3">
	<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
		<h2><?php esc_html_e( 'Gift articles', 'newspack-plugin' ); ?></h2>
		<p class="newspack-ui__color-text-gray"><?php esc_html_e( 'Articles with limited access show a gift button when you can read them. Share the link and anyone who opens it can read the full article.', 'newspack-plugin' ); ?></p>
	</div>
	<div class="newspack-ui__box newspack-ui__box--border">
		<p class="newspack-ui__font--bold">
			<?php
			if ( $allowance['remaining'] > 0 ) {
				/* translators: %d: number of articles the reader can still gift */
				echo esc_html( sprintf( _n( '%d article left to gift', '%d articles left to gift', $allowance['remaining'], 'newspack-plugin' ), $allowance['remaining'] ) );
			} else {
				esc_html_e( 'No articles left to gift', 'newspack-plugin' );
			}
			?>
		</p>
		<?php if ( $details ) : ?>
			<p><?php echo esc_html( implode( ' ', $details ) ); ?></p>
		<?php endif; ?>
	</div>
</section>
