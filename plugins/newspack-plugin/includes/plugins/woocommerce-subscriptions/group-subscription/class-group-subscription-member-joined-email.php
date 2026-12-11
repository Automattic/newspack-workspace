<?php
/**
 * Tells a group subscription's owner when someone joins their group.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * The "Group member joined" email, sent to a group subscription's owner each time a
 * reader joins by accepting an invitation, following the group's invite link or
 * verifying an address on one of the group's email domains. A verification made for
 * the reader, from WP-CLI or a Google sign-in, also counts as a domain join.
 *
 * Only those reader-driven joins send it, through the
 * `newspack_group_subscription_member_joined` action Group_Subscription::join() fires.
 * Members an admin adds, through wp-admin, the API or abilities, and the Teams
 * migration go through Group_Subscription::update_members() directly and send nothing.
 */
final class Group_Subscription_Member_Joined_Email {
	const EMAIL_TYPE = 'group-subscription-member-joined';

	/**
	 * Transient prefix marking a member the owner was told about in the last day.
	 */
	const NOTIFIED_TRANSIENT_PREFIX = 'newspack_group_joined_notified_';

	/**
	 * How many characters of a reader's chosen name the email shows.
	 */
	const NAME_MAX_LENGTH = 60;

	/**
	 * Register the email and its sending, behind the same Access Control flag as the
	 * invitation.
	 */
	public static function init(): void {
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_filter( 'newspack_email_preview_substitutions', [ __CLASS__, 'add_preview_substitutions' ], 11, 2 );
		add_action( 'newspack_group_subscription_member_joined', [ __CLASS__, 'send' ], 10, 2 );
	}

	/**
	 * Register the email config.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_config( $configs ) {
		$configs[ self::EMAIL_TYPE ] = [
			'name'                   => self::EMAIL_TYPE,
			'category'               => 'reader-revenue',
			'label'                  => __( 'Group member joined', 'newspack-plugin' ),
			'description'            => __( "Email sent to a group subscription's owner when someone joins their group.", 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/group-subscription-member-joined.php',
			'editor_notice'          => __( "This email is sent to a group subscription's owner each time a reader joins by invitation, invite link or email domain. Members added by an admin don't trigger it.", 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent when a reader joins a group subscription by invitation, invite link or email domain.', 'newspack-plugin' ),
			'available_placeholders' => Reader_Lifecycle_Emails::with_common_placeholders(
				[
					[
						'label'    => __( "the new member's name, or their email address when they haven't set a name", 'newspack-plugin' ),
						'template' => '*MEMBER_NAME*',
					],
					[
						'label'    => __( "the new member's email address", 'newspack-plugin' ),
						'template' => '*MEMBER_EMAIL*',
					],
					[
						'label'    => __( "the new member's name and email address, or just the address when they haven't set a name", 'newspack-plugin' ),
						'template' => '*MEMBER*',
					],
					[
						'label'    => __( 'the group name', 'newspack-plugin' ),
						'template' => '*GROUP_NAME*',
					],
					Group_Subscription::get_label_placeholder(),
					[
						'label'    => __( 'how full the group is, such as "Your group is using 5 of 6 seats." or, with no seat limit, "Your group has 2 members."', 'newspack-plugin' ),
						'template' => '*GROUP_SIZE*',
					],
					[
						'label'    => __( "link to the group's page in My Account", 'newspack-plugin' ),
						'template' => '*GROUP_URL*',
					],
				]
			),
		];
		return $configs;
	}

	/**
	 * Sample values for the preview.
	 *
	 * @param array $substitutions Substitutions by bucket.
	 * @param int   $post_id       Email post ID.
	 * @return array
	 */
	public static function add_preview_substitutions( $substitutions, $post_id ) {
		if ( ! is_array( $substitutions ) ) {
			return $substitutions;
		}
		$substitutions['html'] = array_merge(
			(array) ( $substitutions['html'] ?? [] ),
			[
				'*MEMBER_NAME*'  => __( 'Sample Reader', 'newspack-plugin' ),
				'*MEMBER_EMAIL*' => 'sample.reader@example.com',
				'*MEMBER*'       => self::format_member( __( 'Sample Reader', 'newspack-plugin' ), 'sample.reader@example.com' ),
				'*GROUP_NAME*'   => __( 'Newsroom', 'newspack-plugin' ),
				'*GROUP_LABEL*'  => Group_Subscription::get_label_lower( 'singular' ),
				'*GROUP_SIZE*'   => self::format_group_size( 5, 6 ),
			]
		);
		$substitutions['url']  = array_merge(
			(array) ( $substitutions['url'] ?? [] ),
			[
				'*GROUP_URL*' => '#',
			]
		);
		return $substitutions;
	}

	/**
	 * Email the group's owner that a reader joined. Does nothing when the group has
	 * no owner, when the owner is the one joining, or when the owner was already told
	 * about this member in the last day, so leaving and rejoining can't flood their inbox.
	 *
	 * @param \WC_Subscription|int $subscription The group subscription joined.
	 * @param int                  $member_id    The reader who joined.
	 * @return bool Whether the email was sent.
	 */
	public static function send( \WC_Subscription|int $subscription, int $member_id ): bool {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return false;
		}
		$owner_id = (int) $subscription->get_user_id();
		$owner    = $owner_id ? get_userdata( $owner_id ) : false;
		$member   = get_userdata( $member_id );
		if ( ! $owner || ! $member || $owner_id === $member_id ) {
			return false;
		}
		$notified_key = self::NOTIFIED_TRANSIENT_PREFIX . $subscription->get_id() . '_' . $member_id;
		if ( get_transient( $notified_key ) ) {
			return false;
		}

		$sent = Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			$owner->user_email,
			function () use ( $subscription, $member ) {
				$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
				$name     = Reader_Activation::has_email_derived_display_name( $member ) ? '' : self::shorten_name( (string) $member->display_name );
				return [
					[
						'template' => '*MEMBER_NAME*',
						'value'    => esc_html( '' !== $name ? $name : $member->user_email ),
					],
					[
						'template' => '*MEMBER_EMAIL*',
						'value'    => esc_html( $member->user_email ),
					],
					[
						'template' => '*MEMBER*',
						'value'    => esc_html( self::format_member( $name, $member->user_email ) ),
					],
					[
						'template' => '*GROUP_NAME*',
						'value'    => esc_html( (string) ( $settings['name'] ?? '' ) ),
					],
					Group_Subscription::get_label_placeholder(),
					[
						'template' => '*GROUP_SIZE*',
						'value'    => esc_html(
							self::format_group_size(
								Group_Subscription::get_member_count( $subscription ),
								Group_Subscription::get_member_capacity( $subscription )
							)
						),
					],
					[
						'template' => '*GROUP_URL*',
						'value'    => esc_url( self::get_group_url( $subscription ) ),
					],
				];
			}
		);
		if ( $sent ) {
			set_transient( $notified_key, 1, DAY_IN_SECONDS );
		}
		return $sent;
	}

	/**
	 * A reader's chosen name, cut short so a long one can't take over the subject line.
	 *
	 * @param string $name Display name.
	 * @return string
	 */
	private static function shorten_name( string $name ): string {
		return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $name, 0, self::NAME_MAX_LENGTH, '…' ) : $name;
	}

	/**
	 * A new member as the email names them: their name and address, or the address
	 * alone when they have no name of their own.
	 *
	 * @param string $name  Name, or empty.
	 * @param string $email Email address.
	 * @return string
	 */
	private static function format_member( string $name, string $email ): string {
		/* translators: 1: member's name. 2: member's email address. */
		return '' !== $name ? sprintf( __( '%1$s (%2$s)', 'newspack-plugin' ), $name, $email ) : $email;
	}

	/**
	 * How full the group is, as a sentence: the seats in use out of the seats bought,
	 * or, for a group with no seat limit, how many members it has. Both counts include
	 * the owner, who fills a seat.
	 *
	 * @param int      $people   People in the group, owner included.
	 * @param int|null $capacity Total seats, or null when unlimited.
	 * @return string
	 */
	private static function format_group_size( int $people, ?int $capacity ): string {
		$label = Group_Subscription::get_label_lower( 'singular' );
		if ( $capacity ) {
			/* translators: 1: the site's word for a group, such as "group" or "team". 2: seats in use. 3: total seats. */
			return sprintf( __( 'Your %1$s is using %2$d of %3$d seats.', 'newspack-plugin' ), $label, $people, $capacity );
		}
		/* translators: 1: the site's word for a group, such as "group" or "team". 2: number of members. */
		return sprintf( _n( 'Your %1$s has %2$d member.', 'Your %1$s has %2$d members.', $people, 'newspack-plugin' ), $label, $people );
	}

	/**
	 * Where the owner manages the group: its own My Account page, or the
	 * subscription's page on a site where WooCommerce Memberships keeps the group
	 * page from rendering.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @return string
	 */
	private static function get_group_url( \WC_Subscription $subscription ): string {
		if ( function_exists( 'wc_get_endpoint_url' ) && Group_Subscription_MyAccount::is_group_page_available() ) {
			return Group_Subscription_MyAccount::get_group_url( $subscription );
		}
		return $subscription->get_view_order_url();
	}
}
Group_Subscription_Member_Joined_Email::init();
