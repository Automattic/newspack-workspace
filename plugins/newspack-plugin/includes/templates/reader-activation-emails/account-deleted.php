<?php
/**
 * Account deleted email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		'title'      => __( 'Your account has been deleted', 'newspack-plugin' ),
		'paragraphs' => [
			sprintf(
				/* translators: %s: site title. */
				__( "We've deleted your %s account, as you asked.", 'newspack-plugin' ),
				'*SITE_TITLE*'
			),
			__( 'You can create a new account whenever you like.', 'newspack-plugin' ),
			sprintf(
				/* translators: %s: site contact email address. */
				__( "Didn't ask for this? Contact us at %s.", 'newspack-plugin' ),
				'*CONTACT_EMAIL*'
			),
		],
		/* translators: %s: link to site url. */
		'footer'     => __( 'You received this email because you requested to delete your %s account.', 'newspack-plugin' ),
		'contact'    => false,
	]
);
