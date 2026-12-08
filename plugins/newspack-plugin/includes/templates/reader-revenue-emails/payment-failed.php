<?php
/**
 * Payment failed email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		'title'      => __( "Your payment didn't go through", 'newspack-plugin' ),
		'paragraphs' => [
			'*FAILED_MESSAGE*',
			'*FAILED_NEXT_STEP*',
		],
		'button'     => [
			'text' => __( 'Update payment method', 'newspack-plugin' ),
			'url'  => '*PAYMENT_URL*',
		],
		'note'       => __( 'Already updated your payment details? You can ignore this email.', 'newspack-plugin' ),
		'footer'     => '*FOOTER_NOTE*',
	]
);
