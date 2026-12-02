<?php
/**
 * Ending soon reminder email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		'title'      => sprintf(
			/* translators: 1: "subscription" or "donation". 2: end date. */
			__( 'Your %1$s ends on %2$s', 'newspack-plugin' ),
			'*RECURRING_TYPE*',
			'*END_DATE*'
		),
		'paragraphs' => [
			sprintf(
				/* translators: 1: "subscription" or "donation". 2: site title. 3: what ending means for the reader. */
				__( 'You canceled your %1$s to %2$s. %3$s', 'newspack-plugin' ),
				'*RECURRING_TYPE*',
				'*SITE_TITLE*',
				'*ENDING_DETAIL*'
			),
			__( 'Changed your mind? You can keep it from your account.', 'newspack-plugin' ),
		],
		'button'     => [
			'text' => '*BUTTON_TEXT*',
			'url'  => '*SUBSCRIPTION_URL*',
		],
		'note'       => __( "If you meant to cancel, you don't need to do anything.", 'newspack-plugin' ),
		'footer'     => sprintf(
			/* translators: 1: "subscription" or "donation". 2: link to site url. */
			__( 'You received this email about your %1$s to %2$s.', 'newspack-plugin' ),
			'*RECURRING_TYPE*',
			'%s'
		),
	]
);
