<?php
/**
 * Who holds access through a subscription.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * The rule for which readers hold access through a subscription, shared by
 * every export that writes one row per reader.
 */
final class Subscription_Readers {

	/**
	 * A group subscription's name and members, or null for a subscription
	 * that is not a group.
	 *
	 * The name is the one stored on the group, or '' when it has none. Other
	 * screens show the product name in its place, but in an export's Group Name
	 * column that would mix product names with group names. For the same reason,
	 * a name supplied through the newspack_group_subscription_settings filter is
	 * not used.
	 *
	 * Members exclude the owner and come in ID order. Pending invites are not
	 * members: an invitee joins only by accepting.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return array|null { name: string, member_ids: int[] }, or null.
	 */
	public static function group( \WC_Subscription $subscription ): ?array {
		if ( ! class_exists( __NAMESPACE__ . '\Group_Subscription_Settings' ) ) {
			return null;
		}
		// Read once rather than through Group_Subscription::is_group_subscription(),
		// which resolves the same settings; its My Account exception never applies
		// to an admin or CLI export.
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		if ( empty( $settings['enabled'] ) ) {
			return null;
		}
		$owner_id   = (int) $subscription->get_customer_id();
		$member_ids = array_unique( array_map( 'intval', Group_Subscription::get_members( $subscription ) ) );
		$member_ids = array_values( array_filter( $member_ids, fn( $member_id ) => $member_id && $member_id !== $owner_id ) );
		sort( $member_ids );
		return [
			'name'       => trim( (string) $subscription->get_meta( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', true ) ),
			'member_ids' => $member_ids,
		];
	}

	/**
	 * Who holds access through a subscription, and how.
	 *
	 * The subscription's owner, then its group members in ID order. An owner
	 * whose account was deleted has no access and is left out; the
	 * subscription still appears through its members, if it has any.
	 *
	 * A gift's access goes to its recipient: the buyer pays but has no access
	 * through it. A gift with no recipient account keeps the owner.
	 *
	 * A group's owner who gave up their seat has no access through it either, but
	 * is still listed, under a value of their own: a print-only export needs the
	 * row of the person the copies go to.
	 *
	 * The access values are fixed English strings rather than translations,
	 * so spreadsheet filters and formulas built on them work on any site
	 * language.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param array|null       $group        The group, from group().
	 * @return array<int,string> User ID => 'owner', 'owner (no seat)', 'gift recipient' or 'group member'.
	 */
	public static function readers( \WC_Subscription $subscription, ?array $group ): array {
		$readers      = [];
		$owner_id     = (int) $subscription->get_customer_id();
		$recipient_id = WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription );
		if ( $recipient_id ) {
			$readers[ $recipient_id ] = 'gift recipient';
		} elseif ( $owner_id && \get_user_by( 'id', $owner_id ) ) {
			$readers[ $owner_id ] = $group && Group_Subscription::is_seatless_owner( $owner_id, $subscription ) ? 'owner (no seat)' : 'owner';
		}
		foreach ( $group ? $group['member_ids'] : [] as $member_id ) {
			$readers[ $member_id ] ??= 'group member';
		}
		return $readers;
	}
}
