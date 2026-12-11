<?php
/**
 * Group member joined email template.
 *
 * @package Newspack
 */

namespace Newspack;

return Email_Template::build(
	[
		/* translators: %s: group name. */
		'title'      => sprintf( __( 'New member in %s', 'newspack-plugin' ), '*GROUP_NAME*' ),
		/* translators: 1: new member's name. 2: group name. */
		'subject'    => sprintf( __( '%1$s joined %2$s', 'newspack-plugin' ), '*MEMBER_NAME*', '*GROUP_NAME*' ),
		'paragraphs' => [
			sprintf(
				/* translators: 1: new member's name and email address. 2: site title. 3: the site's word for a group, such as "group" or "team". */
				__( '%1$s joined and now has access to %2$s through your %3$s.', 'newspack-plugin' ),
				'*MEMBER*',
				'*SITE_TITLE*',
				'*GROUP_LABEL*'
			),
			sprintf(
				/* translators: 1: the site's word for a group, such as "group" or "team". 2: seats in use, such as "5 of 6 seats". */
				__( 'Your %1$s is using %2$s.', 'newspack-plugin' ),
				'*GROUP_LABEL*',
				'*SEATS_USED*'
			),
			sprintf(
				/* translators: %s: the site's word for a group, such as "group" or "team". */
				__( "Don't recognize them? You can remove members from your %s page.", 'newspack-plugin' ),
				'*GROUP_LABEL*'
			),
		],
		'button'     => [
			'text' => __( 'Manage members', 'newspack-plugin' ),
			'url'  => '*GROUP_URL*',
		],
		'footer'     => sprintf(
			/* translators: 1: the site's word for a group, such as "group" or "team". 2: link to site url, filled in later. */
			__( 'You received this email because you own a %1$s subscription on %2$s.', 'newspack-plugin' ),
			'*GROUP_LABEL*',
			'%s'
		),
	]
);
