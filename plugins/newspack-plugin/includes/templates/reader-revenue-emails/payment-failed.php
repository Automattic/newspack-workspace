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
			sprintf(
				/* translators: 1: payment amount. 2: "subscription" or "donation". 3: site title. */
				__( "We couldn't take %1\$s for your %2\$s to %3\$s. This often happens when a card has expired.", 'newspack-plugin' ),
				'*AMOUNT*',
				'*RECURRING_TYPE*',
				'*SITE_TITLE*'
			),
			sprintf(
				/* translators: %s: "subscription" or "donation". */
				__( 'To keep your %s going, update your payment details.', 'newspack-plugin' ),
				'*RECURRING_TYPE*'
			),
		],
		'button'     => [
			'text' => __( 'Update payment method', 'newspack-plugin' ),
			'url'  => '*PAYMENT_URL*',
		],
		'note'       => __( 'Already updated your payment details? You can ignore this email.', 'newspack-plugin' ),
		'footer'     => sprintf(
			/* translators: 1: "subscription" or "donation". 2: link to site url. */
			__( 'You received this email about your %1$s to %2$s.', 'newspack-plugin' ),
			'*RECURRING_TYPE*',
			'%s'
		),
	]
);
