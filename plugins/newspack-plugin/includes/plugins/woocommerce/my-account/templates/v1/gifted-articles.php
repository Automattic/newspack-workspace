<?php
/**
 * Gifted articles page on My Account: the gifts the reader has left in the current
 * period, then the articles they have gifted.
 *
 * @var array $args {
 *     @type array   $allowance     The reader's allowance, from My_Account_Gifted_Articles::get_allowance().
 *     @type array[] $gifts         Gifted articles, newest first, from My_Account_Gifted_Articles::get_gifts().
 *     @type string  $interval      How often the allowance resets: `day`, `week` or `month`.
 *     @type string  $link_lifetime How long a gift link works, as the publisher set it, such as "5 days".
 * }
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$allowance     = $args['allowance'];
$gifts         = $args['gifts'];
$link_lifetime = (string) $args['link_lifetime'];
$details       = [];
$per_period    = [
	/* translators: %d: number of articles a reader can gift each day */
	'day'   => _n( 'You can gift %d article each day.', 'You can gift %d articles each day.', $allowance['limit'], 'newspack-plugin' ),
	/* translators: %d: number of articles a reader can gift each week */
	'week'  => _n( 'You can gift %d article each week.', 'You can gift %d articles each week.', $allowance['limit'], 'newspack-plugin' ),
	/* translators: %d: number of articles a reader can gift each month */
	'month' => _n( 'You can gift %d article each month.', 'You can gift %d articles each month.', $allowance['limit'], 'newspack-plugin' ),
];
if ( 0 === $allowance['used'] && isset( $per_period[ $args['interval'] ] ) ) {
	$details[] = sprintf( $per_period[ $args['interval'] ], $allowance['limit'] );
} elseif ( $allowance['resets_at'] ) {
	/* translators: 1: number of articles a reader can gift each period, 2: date the count resets */
	$details[] = sprintf( __( 'Your allowance resets to %1$d on %2$s.', 'newspack-plugin' ), $allowance['limit'], My_Account_Donations::format_timestamp( $allowance['resets_at'] ) );
}
if ( $link_lifetime ) {
	/* translators: %s: how long a gift link works, such as "5 days" */
	$details[] = sprintf( __( 'Each gift link works for %s.', 'newspack-plugin' ), $link_lifetime );
}
?>
<section class="newspack-my-account__gifted-articles newspack-my-account__gifted-articles--allowance">
	<div class="newspack-ui__box">
		<p class="newspack-ui__font--m newspack-ui__font--bold">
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
			<p class="newspack-ui__font--s"><?php echo esc_html( implode( ' ', $details ) ); ?></p>
		<?php endif; ?>
	</div>
</section>

<section class="newspack-my-account__gifted-articles newspack-my-account__gifted-articles--history">
	<h2><?php esc_html_e( 'Recent gifts', 'newspack-plugin' ); ?></h2>
	<?php if ( empty( $gifts ) ) : ?>
		<p><?php esc_html_e( 'No gifts yet.', 'newspack-plugin' ); ?></p>
		<p><?php esc_html_e( 'Articles with limited access show a gift button when you can read them. Share the link and anyone who opens it can read the full article.', 'newspack-plugin' ); ?></p>
	<?php else : ?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
			<?php
			foreach ( $gifts as $gift ) :
				$expiry = My_Account_Gifted_Articles::format_time( $gift['expires_at'] );
				My_Account_Subscriptions::render_card(
					[
						'title'        => esc_html( $gift['title'] ),
						'url'          => $gift['url'],
						'action_label' => __( 'Read article', 'newspack-plugin' ),
						'status'       => $gift['is_expired'] ? 'ended' : 'active',
						'status_label' => $gift['is_expired'] ? __( 'Expired', 'newspack-plugin' ) : __( 'Active', 'newspack-plugin' ),
						'meta'         => [
							/* translators: %s: date the reader gifted the article */
							esc_html( sprintf( __( 'Gifted: %s', 'newspack-plugin' ), My_Account_Gifted_Articles::format_time( $gift['gifted_at'] ) ) ),
							$gift['is_expired']
								/* translators: %s: date the gift link stopped working */
								? esc_html( sprintf( __( 'Link expired: %s', 'newspack-plugin' ), $expiry ) )
								/* translators: %s: date the gift link stops working */
								: esc_html( sprintf( __( 'Link expires: %s', 'newspack-plugin' ), $expiry ) ),
						],
					]
				);
			endforeach;
			?>
		</div>
	<?php endif; ?>
</section>
