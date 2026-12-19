<?php
/**
 * Cancellation undone email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		'title'      => '*RESTARTED_TITLE*',
		'paragraphs' => [
			'*RESTARTED_MESSAGE*',
			__( 'Thank you for staying with us.', 'newspack-plugin' ),
		],
		'button'     => [
			'text' => '*BUTTON_TEXT*',
			'url'  => '*SUBSCRIPTION_URL*',
		],
		'footer'     => '*FOOTER_NOTE*',
	]
);
