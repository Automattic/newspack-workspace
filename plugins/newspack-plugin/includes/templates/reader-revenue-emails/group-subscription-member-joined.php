<?php
/**
 * Group member joined email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		/* translators: 1: new member's name. 2: group name. */
		'title'      => sprintf( __( '%1$s joined %2$s', 'newspack-plugin' ), '*MEMBER_NAME*', '*GROUP_NAME*' ),
		'paragraphs' => [
			sprintf(
				/* translators: 1: new member's email address. 2: site title. */
				__( 'They joined with %1$s and now have access to %2$s through your group.', 'newspack-plugin' ),
				'*MEMBER_EMAIL*',
				'*SITE_TITLE*'
			),
			sprintf(
				/* translators: %s: seats in use, such as "5 of 6 seats". */
				__( 'Your group is using %s.', 'newspack-plugin' ),
				'*SEATS_USED*'
			),
			__( "Don't recognize them? You can remove members from your group page.", 'newspack-plugin' ),
		],
		'button'     => [
			'text' => __( 'Manage members', 'newspack-plugin' ),
			'url'  => '*GROUP_URL*',
		],
		/* translators: %s: link to site url. */
		'footer'     => __( 'You received this email because you own a group subscription on %s.', 'newspack-plugin' ),
	]
);
