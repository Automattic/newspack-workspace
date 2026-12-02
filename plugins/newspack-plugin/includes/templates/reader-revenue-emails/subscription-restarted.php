<?php
/**
 * Cancellation undone email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		'title'      => sprintf(
			/* translators: %s: "subscription" or "donation". */
			__( 'Your %s will continue', 'newspack-plugin' ),
			'*RECURRING_TYPE*'
		),
		'paragraphs' => [
			sprintf(
				/* translators: 1: "subscription" or "donation". 2: site title. 3: next payment date. */
				__( 'Your %1$s to %2$s is no longer set to end. Your next payment is on %3$s.', 'newspack-plugin' ),
				'*RECURRING_TYPE*',
				'*SITE_TITLE*',
				'*NEXT_PAYMENT_DATE*'
			),
			__( 'Thank you for staying with us.', 'newspack-plugin' ),
		],
		'button'     => [
			'text' => '*BUTTON_TEXT*',
			'url'  => '*SUBSCRIPTION_URL*',
		],
		'footer'     => sprintf(
			/* translators: 1: "subscription" or "donation". 2: link to site url. */
			__( 'You received this email about your %1$s to %2$s.', 'newspack-plugin' ),
			'*RECURRING_TYPE*',
			'%s'
		),
	]
);
