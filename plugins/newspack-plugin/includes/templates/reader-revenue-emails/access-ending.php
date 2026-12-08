<?php
/**
 * Ending soon reminder email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		'title'      => '*ENDING_TITLE*',
		'paragraphs' => [
			'*ENDING_MESSAGE*',
			__( 'Changed your mind? You can keep it from your account.', 'newspack-plugin' ),
		],
		'button'     => [
			'text' => '*BUTTON_TEXT*',
			'url'  => '*SUBSCRIPTION_URL*',
		],
		'note'       => __( "If you meant to cancel, you don't need to do anything.", 'newspack-plugin' ),
		'footer'     => '*FOOTER_NOTE*',
	]
);
