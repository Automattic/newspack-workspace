<?php
/**
 * Yearly donation statement email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		'title'      => sprintf(
			/* translators: %s: year the statement covers. */
			__( 'Your %s donation statement', 'newspack-plugin' ),
			'*STATEMENT_YEAR*'
		),
		'paragraphs' => [
			sprintf(
				/* translators: 1: total donated. 2: site title. 3: year the statement covers. */
				__( 'You gave %1$s to %2$s in %3$s. Your statement lists each donation, and you can print it or save it as a PDF.', 'newspack-plugin' ),
				'*DONATION_TOTAL*',
				'*SITE_TITLE*',
				'*STATEMENT_YEAR*'
			),
			__( 'Thank you for your support.', 'newspack-plugin' ),
		],
		'button'     => [
			'text' => __( 'View statement', 'newspack-plugin' ),
			'url'  => '*STATEMENT_URL*',
		],
		'note'       => __( 'You may need to sign in first.', 'newspack-plugin' ),
		'footer'     => sprintf(
			/* translators: 1: link to site url. 2: year the statement covers. */
			__( 'You received this email because you donated to %1$s in %2$s.', 'newspack-plugin' ),
			'%s',
			'*STATEMENT_YEAR*'
		),
	]
);
