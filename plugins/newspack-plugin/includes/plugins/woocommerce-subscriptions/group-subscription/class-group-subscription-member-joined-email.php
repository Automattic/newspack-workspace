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
 * reader joins by accepting an invitation or following the group's invite link.
 *
 * Only those two reader-driven joins send it: Group_Subscription_Invite calls send()
 * after the membership is saved. Members an admin adds, the Teams migration and
 * email-domain auto-joins go through Group_Subscription::update_members() directly
 * and send nothing, since the owner didn't open the door to them.
 */
final class Group_Subscription_Member_Joined_Email {
	const EMAIL_TYPE = 'group-subscription-member-joined';

	/**
	 * Register the email, behind the same Access Control flag as the invitation.
	 */
	public static function init(): void {
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_filter( 'newspack_email_preview_substitutions', [ __CLASS__, 'add_preview_substitutions' ], 11, 2 );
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
			'editor_notice'          => __( "This email is sent to a group subscription's owner each time a reader joins by invitation or invite link. Members added by an admin don't trigger it.", 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent when a reader accepts an invitation to a group subscription or joins through its invite link.', 'newspack-plugin' ),
			'available_placeholders' => Reader_Lifecycle_Emails::with_common_placeholders(
				[
					[
						'label'    => __( "the new member's name", 'newspack-plugin' ),
						'template' => '*MEMBER_NAME*',
					],
					[
						'label'    => __( "the new member's email address", 'newspack-plugin' ),
						'template' => '*MEMBER_EMAIL*',
					],
					[
						'label'    => __( 'the group name', 'newspack-plugin' ),
						'template' => '*GROUP_NAME*',
					],
					[
						'label'    => __( 'the seats in use, such as "5 of 6 seats"', 'newspack-plugin' ),
						'template' => '*SEATS_USED*',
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
				'*GROUP_NAME*'   => __( 'Newsroom', 'newspack-plugin' ),
				'*SEATS_USED*'   => self::format_seats_used( 5, 6 ),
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
	 * no owner, or when the owner is the one joining.
	 *
	 * @param \WC_Subscription|int $subscription The group subscription joined.
	 * @param int                  $member_id    The reader who joined.
	 * @return bool Whether the email was sent.
	 */
	public static function send( $subscription, int $member_id ): bool {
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

		return Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			$owner->user_email,
			function () use ( $subscription, $member ) {
				$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
				return [
					[
						'template' => '*MEMBER_NAME*',
						'value'    => esc_html( Reader_Activation::has_email_derived_display_name( $member ) ? $member->user_email : $member->display_name ),
					],
					[
						'template' => '*MEMBER_EMAIL*',
						'value'    => esc_html( $member->user_email ),
					],
					[
						'template' => '*GROUP_NAME*',
						'value'    => esc_html( (string) ( $settings['name'] ?? '' ) ),
					],
					[
						'template' => '*SEATS_USED*',
						'value'    => esc_html(
							self::format_seats_used(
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
	}

	/**
	 * The seats in use, worded as the group's card in My Account words them. The count
	 * includes the owner, who fills a seat.
	 *
	 * @param int      $used     People in the group, owner included.
	 * @param int|null $capacity Total seats, or null when unlimited.
	 * @return string
	 */
	private static function format_seats_used( int $used, ?int $capacity ): string {
		if ( $capacity ) {
			/* translators: 1: number of seats taken, 2: total seats */
			return sprintf( _x( '%1$d of %2$d seats', 'group seat count', 'newspack-plugin' ), $used, $capacity );
		}
		/* translators: %d: number of seats taken */
		return sprintf( _n( '%d seat', '%d seats', $used, 'newspack-plugin' ), $used );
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
