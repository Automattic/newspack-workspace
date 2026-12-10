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
$limit         = (int) $allowance['limit'];
$remaining     = (int) $allowance['remaining'];
$resets_on     = $allowance['resets_at'] ? My_Account_Donations::format_timestamp( $allowance['resets_at'] ) : '';
$count         = sprintf(
	/* translators: 1: number of articles the reader can still gift, 2: number of articles a reader can gift each period */
	_n( '%1$s of %2$s left', '%1$s of %2$s left', $remaining, 'newspack-plugin' ),
	number_format_i18n( $remaining ),
	number_format_i18n( $limit )
);
$aside = '';
if ( 0 === $allowance['used'] && in_array( $args['interval'], [ 'day', 'week', 'month' ], true ) ) {
	$aside = sprintf(
		match ( $args['interval'] ) {
			/* translators: %s: number of articles a reader can gift each day */
			'day'   => _n( '%s each day', '%s each day', $limit, 'newspack-plugin' ),
			/* translators: %s: number of articles a reader can gift each week */
			'week'  => _n( '%s each week', '%s each week', $limit, 'newspack-plugin' ),
			/* translators: %s: number of articles a reader can gift each month */
			'month' => _n( '%s each month', '%s each month', $limit, 'newspack-plugin' ),
		},
		number_format_i18n( $limit )
	);
} elseif ( $resets_on && 0 === $remaining ) {
	/* translators: %s: date the reader can gift articles again */
	$aside = sprintf( __( 'You can gift again on %s', 'newspack-plugin' ), $resets_on );
} elseif ( $resets_on ) {
	/* translators: 1: number of articles a reader can gift each period, 2: date the count resets */
	$aside = sprintf( _n( 'Back to %1$s on %2$s', 'Back to %1$s on %2$s', $limit, 'newspack-plugin' ), number_format_i18n( $limit ), $resets_on );
}
$fill = $limit > 0 ? (int) round( 100 * $remaining / $limit ) : 0;
?>
<section class="newspack-my-account__gift-allowance">
	<div class="newspack-ui__box newspack-ui__spacing-bottom--0 newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
			<h2 class="newspack-ui__font--m"><?php esc_html_e( 'Gift articles', 'newspack-plugin' ); ?></h2>
			<p class="newspack-ui__color-text-gray"><?php esc_html_e( 'Articles with limited access show a gift button when you can read them. Share the link and anyone who opens it can read the full article.', 'newspack-plugin' ); ?></p>
		</div>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--justify-between newspack-ui__stack--align-baseline newspack-ui__stack--gap-1">
				<p class="newspack-ui__font--bold"><?php echo esc_html( $count ); ?></p>
				<?php if ( $aside ) : ?>
					<p class="newspack-ui__font--xs newspack-ui__color-text-gray"><?php echo esc_html( $aside ); ?></p>
				<?php endif; ?>
			</div>
			<div class="newspack-ui__meter" aria-hidden="true">
				<span class="newspack-ui__meter__fill" style="width: <?php echo esc_attr( $fill ); ?>%"></span>
			</div>
			<?php if ( $link_lifetime ) : ?>
				<p class="newspack-ui__font--xs newspack-ui__color-text-gray">
					<?php
					/* translators: %s: how long a gift link works, such as "5 days" */
					echo esc_html( sprintf( __( 'Each gift link works for %s.', 'newspack-plugin' ), $link_lifetime ) );
					?>
				</p>
			<?php endif; ?>
		</div>
	</div>
</section>
