<?php
/**
 * Content of the Billing history modal: all time and each year the reader paid in,
 * with their totals. The latest years show first, the rest behind "Show all years". The
 * latest complete year is chosen to start with, or all time when there is none. The
 * chosen statement opens in a new tab.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

$periods       = $args['periods'];
$years         = array_keys( $periods['years'] );
$visible_years = array_slice( $years, 0, $args['visible_years'] );
$older_years   = array_slice( $years, $args['visible_years'] );
$form_action   = $args['action'];
$current_year  = (int) wp_date( 'Y' );
$complete      = array_filter(
	$years,
	function( $period_year ) use ( $current_year ) {
		return (int) $period_year < $current_year;
	}
);
$selected      = $complete ? (string) reset( $complete ) : My_Account_Invoices::ALL_TIME;
$action_query  = [];
wp_parse_str( (string) wp_parse_url( $form_action, PHP_URL_QUERY ), $action_query );

$render_option = function( $value, $label, $totals ) use ( $selected ) {
	?>
	<label class="newspack-ui__input-card">
		<input type="radio" name="<?php echo \esc_attr( My_Account_Invoices::PERIOD_PARAM ); ?>" value="<?php echo \esc_attr( $value ); ?>" required<?php checked( $selected, $value ); ?>>
		<strong><?php echo \esc_html( $label ); ?></strong>
		<span class="newspack-ui__helper-text">
			<?php
			/* translators: %s: the total paid in the period, one amount per currency. */
			echo \wp_kses_post( sprintf( __( 'Total donated: %s', 'newspack-plugin' ), implode( ' · ', My_Account_Invoices::format_totals( $totals ) ) ) );
			?>
		</span>
	</label>
	<?php
};
?>
<form class="newspack-my-account__billing-history-form newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-4" method="get" action="<?php echo \esc_url( $form_action ); ?>" target="_blank">
	<?php foreach ( $action_query as $query_key => $query_value ) : ?>
		<input type="hidden" name="<?php echo \esc_attr( $query_key ); ?>" value="<?php echo \esc_attr( is_scalar( $query_value ) ? $query_value : '' ); ?>">
	<?php endforeach; ?>
	<fieldset class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-4">
		<legend class="screen-reader-text"><?php \esc_html_e( 'Period', 'newspack-plugin' ); ?></legend>
		<?php $render_option( My_Account_Invoices::ALL_TIME, __( 'All time', 'newspack-plugin' ), $periods['all'] ); ?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2">
			<h3 class="newspack-my-account__billing-history-label"><?php \esc_html_e( 'By year', 'newspack-plugin' ); ?></h3>
			<?php
			foreach ( $visible_years as $period_year ) {
				$render_option( (string) $period_year, (string) $period_year, $periods['years'][ $period_year ] );
			}
			?>
			<?php if ( $older_years ) : ?>
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2" id="newspack-my-account__billing-history-older" hidden>
					<?php
					foreach ( $older_years as $period_year ) {
						$render_option( (string) $period_year, (string) $period_year, $periods['years'][ $period_year ] );
					}
					?>
				</div>
				<button type="button" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small newspack-ui__button--wide" aria-controls="newspack-my-account__billing-history-older" data-newspack-billing-history-see-all>
					<?php \esc_html_e( 'Show all years', 'newspack-plugin' ); ?>
					<?php Newspack_UI_Icons::print_svg( 'chevronDown' ); ?>
				</button>
			<?php endif; ?>
		</div>
	</fieldset>
	<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2">
		<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide">
			<?php \esc_html_e( 'View statement', 'newspack-plugin' ); ?>
			<span class="screen-reader-text"><?php \esc_html_e( '(opens in a new tab)', 'newspack-plugin' ); ?></span>
		</button>
		<button type="button" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--wide newspack-ui__modal__close">
			<?php \esc_html_e( 'Cancel', 'newspack-plugin' ); ?>
		</button>
	</div>
</form>
