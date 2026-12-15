<?php
/**
 * Checkout gift subscription form.
 *
 * @see https://woo.com/document/template-structure/
 * @package Newspack_Blocks
 */

defined( 'ABSPATH' ) || exit;

$is_gift_mode     = ! empty( $is_gift_mode );
$gift_mode_toggle = ! empty( $gift_mode_toggle );
$note_max     = class_exists( '\Newspack\Gift_Subscriptions' ) ? \Newspack\Gift_Subscriptions::NOTE_MAX_LENGTH : 500;
$has_delivery = $is_gift_mode && method_exists( '\Newspack\Gift_Subscriptions', 'get_send_date_range' );
$send_dates   = $has_delivery ? \Newspack\Gift_Subscriptions::get_send_date_range() : [];
$required_tag = '<abbr class="required" title="' . esc_attr__( 'required', 'newspack-plugin' ) . '">*</abbr>';
$allowed_tags = [
	'abbr' => [
		'class' => true,
		'title' => true,
	],
];
?>
<div class="newspack-wcsg--wrapper<?php echo $is_gift_mode ? ' newspack-wcsg--gift-mode' : ''; ?><?php echo ! $is_gift_mode && $gift_mode_toggle ? ' newspack-wcsg--before-billing' : ''; ?>">
	<div class="woocommerce-additional-fields__field-wrapper">
		<?php if ( $is_gift_mode && $gift_mode_toggle ) : ?>
		<p class="newspack-wcsg--gift-toggle form-row form-row-wide">
			<label for="newspack_wcsg_is_gift">
				<input type="checkbox" id="newspack_wcsg_is_gift" data-gift-mode="1" checked />
				<?php echo \esc_html( \Newspack_Blocks\Modal_Checkout::subscriptions_gifting_label() ); ?>
			</label>
		</p>
		<?php endif; ?>
		<?php if ( $is_gift_mode ) : ?>
		<h3><?php esc_html_e( 'Who’s it for?', 'newspack-plugin' ); ?></h3>
		<input type="hidden" name="newspack_wcsg_is_gift" value="1" />
		<?php elseif ( ! $is_renewal ) : ?>
		<p class="newspack-wcsg--gift-toggle form-row form-row-wide">
			<label for="newspack_wcsg_is_gift">
				<input type="checkbox" id="newspack_wcsg_is_gift" name="newspack_wcsg_is_gift"<?php echo $gift_mode_toggle ? ' data-gift-mode="1"' : ''; ?> />
				<?php echo \esc_html( \Newspack_Blocks\Modal_Checkout::subscriptions_gifting_label() ); ?>
			</label>
		</p>
		<?php endif; ?>
		<?php if ( ! $is_renewal && ( $is_gift_mode || ! $gift_mode_toggle ) ) : ?>
		<div class="<?php echo $is_gift_mode ? 'newspack-wcsg--gift-fields' : 'newspack-wcsg--gift-email'; ?>">
			<?php if ( $is_gift_mode ) : ?>
			<p id="newspack_gift_recipient_first_name_field" class="form-row form-row-first validate-required">
				<label for="newspack_gift_recipient_first_name">
					<?php esc_html_e( 'First name', 'newspack-plugin' ); ?>
					<?php echo wp_kses( $required_tag, $allowed_tags ); ?>
				</label>
				<span class="woocommerce-input-wrapper">
					<input type="text" class="input-text" id="newspack_gift_recipient_first_name" name="newspack_gift_recipient_first_name" autocomplete="off" aria-required="true" />
				</span>
			</p>
			<p id="newspack_gift_recipient_last_name_field" class="form-row form-row-last validate-required">
				<label for="newspack_gift_recipient_last_name">
					<?php esc_html_e( 'Last name', 'newspack-plugin' ); ?>
					<?php echo wp_kses( $required_tag, $allowed_tags ); ?>
				</label>
				<span class="woocommerce-input-wrapper">
					<input type="text" class="input-text" id="newspack_gift_recipient_last_name" name="newspack_gift_recipient_last_name" autocomplete="off" aria-required="true" />
				</span>
			</p>
			<?php endif; ?>
			<p id="wcsg_gift_recipients_email_field" class="form-row form-row-wide<?php echo $is_gift_mode ? ' validate-required validate-email' : ''; ?>">
				<label for="wcsg_gift_recipients_email">
					<?php echo $is_gift_mode ? esc_html__( 'Their email', 'newspack-plugin' ) : esc_html__( 'Recipient’s email address', 'newspack-plugin' ); ?>
					<?php echo $is_gift_mode ? wp_kses( $required_tag, $allowed_tags ) : ''; ?>
				</label>
				<span class="woocommerce-input-wrapper">
					<input type="email" class="input-text" id="wcsg_gift_recipients_email" name="wcsg_gift_recipients_email" autocomplete="off" <?php echo $is_gift_mode ? 'aria-required="true" aria-describedby="wcsg_gift_recipients_email_help" data-helper-text="wcsg_gift_recipients_email_help"' : 'placeholder="' . esc_attr__( 'Recipient’s email address', 'newspack-plugin' ) . '"'; ?> value="<?php echo esc_attr( $email ); ?>"/>
				</span>
				<?php if ( $is_gift_mode ) : ?>
				<span id="wcsg_gift_recipients_email_help" class="newspack-ui__helper-text" data-self="<?php esc_attr_e( 'We use this to set up their gift.', 'newspack-plugin' ); ?>"><?php esc_html_e( 'We’ll email them a link to their gift.', 'newspack-plugin' ); ?></span>
				<?php endif; ?>
			</p>
			<?php if ( $is_gift_mode ) : ?>
			<p id="newspack_gift_note_field" class="form-row form-row-wide">
				<label for="newspack_gift_note"><?php esc_html_e( 'Note to them (optional)', 'newspack-plugin' ); ?></label>
				<span class="woocommerce-input-wrapper">
					<textarea class="input-text" id="newspack_gift_note" name="newspack_gift_note" rows="3" maxlength="<?php echo esc_attr( $note_max ); ?>" aria-describedby="newspack_gift_note_help" data-helper-text="newspack_gift_note_help"></textarea>
				</span>
				<span id="newspack_gift_note_help" class="newspack-ui__helper-text"><?php esc_html_e( 'We’ll add this to the email they get.', 'newspack-plugin' ); ?></span>
			</p>
			<?php endif; ?>
			<?php if ( $has_delivery ) : ?>
			<fieldset id="newspack_gift_delivery_field" class="form-row form-row-wide newspack-wcsg--delivery">
				<legend><?php esc_html_e( 'When should they get it?', 'newspack-plugin' ); ?></legend>
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2">
					<label class="newspack-ui__input-card">
						<input type="radio" name="newspack_gift_delivery" value="now" checked />
						<strong><?php esc_html_e( 'Send now', 'newspack-plugin' ); ?></strong>
					</label>
					<label class="newspack-ui__input-card">
						<input type="radio" name="newspack_gift_delivery" value="date" aria-describedby="newspack_gift_delivery_date_help" />
						<strong><?php esc_html_e( 'Send on a date', 'newspack-plugin' ); ?></strong>
						<span id="newspack_gift_delivery_date_help" class="newspack-ui__helper-text"><?php esc_html_e( 'We’ll email them that morning.', 'newspack-plugin' ); ?></span>
					</label>
					<label class="newspack-ui__input-card">
						<input type="radio" name="newspack_gift_delivery" value="self" aria-describedby="newspack_gift_delivery_self_help" />
						<strong><?php esc_html_e( 'I’ll give it myself', 'newspack-plugin' ); ?></strong>
						<span id="newspack_gift_delivery_self_help" class="newspack-ui__helper-text"><?php esc_html_e( 'We won’t email them. You’ll get a link to give them yourself.', 'newspack-plugin' ); ?></span>
					</label>
				</div>
			</fieldset>
			<p id="newspack_gift_send_date_field" class="form-row form-row-wide validate-required newspack-wcsg--send-date" hidden>
				<label for="newspack_gift_send_date">
					<?php esc_html_e( 'Date', 'newspack-plugin' ); ?>
					<?php echo wp_kses( $required_tag, $allowed_tags ); ?>
				</label>
				<span class="woocommerce-input-wrapper">
					<input type="date" class="input-text" id="newspack_gift_send_date" name="newspack_gift_send_date" min="<?php echo esc_attr( $send_dates['min'] ); ?>" max="<?php echo esc_attr( $send_dates['max'] ); ?>" aria-required="true" disabled />
				</span>
			</p>
			<?php endif; ?>
		</div>
		<?php elseif ( $is_renewal ) : ?>
			<label class="woocommerce_subscriptions_gifting_recipient_email">
				<?php esc_html_e( 'Recipient: ', 'newspack-plugin' ); ?>
			</label>
			<?php echo esc_html( $email ); ?>
		<?php endif; ?>
	</div>
	<?php if ( $is_gift_mode ) : ?>
	<button class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide newspack-ui__spacing-top--5 newspack-wcsg--step-action" id="checkout_gift_continue" type="submit" hidden><?php esc_html_e( 'Continue', 'newspack-plugin' ); ?></button>
	<?php endif; ?>
</div>
