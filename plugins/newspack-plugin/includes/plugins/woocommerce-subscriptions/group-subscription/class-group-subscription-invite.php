<?php
/**
 * Newspack Group Subscription invitations.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Newspack Group Subscription Invite class.
 */
class Group_Subscription_Invite {
	/**
	 * The query arg for the group subscription invitation.
	 *
	 * @var string
	 */
	const QUERY_ARG = 'group_invite';

	/**
	 * The subscription meta key for group subscription invite keys.
	 *
	 * @var string
	 */
	const META = 'newspack_group_subscription_invites';

	/**
	 * The email type for group subscription invitations.
	 *
	 * @var string
	 */
	const EMAIL_TYPE = 'group-subscription-invite';

	/**
	 * Query arg for invite result notices.
	 *
	 * @var string
	 */
	const RESULT_QUERY_ARG = 'group_invite_result';

	/**
	 * Result codes for a WooCommerce Teams `join-team` link resolved after the flip.
	 * They live here, with the rest of the invite result codes, because
	 * render_invite_notice() is the one place that turns a code into reader-facing
	 * text. See Group_Subscription_Teams_Invite.
	 */
	const RESULT_JOIN_TEAM_INVALID = 'join_team_link_invalid';
	const RESULT_JOIN_TEAM_MEMBER  = 'join_team_already_member';
	const RESULT_JOIN_TEAM_SIGN_IN = 'join_team_sign_in';

	/**
	 * Where an invite came from, as generate_invite() takes it and the
	 * `newspack_group_subscription_invite_created` action reports it. Listeners
	 * match on these strings, so a released value can't be renamed.
	 */
	const SOURCE_MY_ACCOUNT = 'my_account';
	const SOURCE_API        = 'api';
	const SOURCE_MIGRATION  = 'migration';
	const SOURCE_BULK       = 'bulk';
	const SOURCE_OTHER      = 'other';

	/**
	 * The query arg used by invite-link URLs.
	 *
	 * @var string
	 */
	const LINK_QUERY_ARG = 'group_invite_link';

	/**
	 * The subscription meta key for the invite-link entry.
	 * Stored as: [ 'key' => string, 'created_at' => int, 'created_by' => int ].
	 *
	 * Only `key` is load-bearing. `created_at` and `created_by` are an audit trail: invite links do
	 * not expire, and the link is deliberately not scoped to its creator.
	 *
	 * The link belongs to the subscription, not to the manager who minted it, so it keeps working
	 * when the owner or managers change. Subscriptions written before that carry the legacy
	 * per-manager shape, [ $manager_user_id => [ 'key' => string, 'created_at' => int ] ]. A legacy
	 * key is valid only while its creator manages the group — the terms it was minted under, and
	 * the reason removing a manager revoked their links. That is re-evaluated on every read, so
	 * re-adding a removed manager makes their legacy keys work again; only regenerate or disable
	 * revokes a key for good. Either one also rewrites the meta in the current shape, at which
	 * point the link outlives any manager change.
	 *
	 * @var string
	 */
	const LINK_META = 'newspack_group_subscription_link_invites';

	/**
	 * The subscription meta key recording when a subscription's invite link was withdrawn.
	 * Stored as: the withdrawal timestamp.
	 *
	 * An absent link cannot otherwise be told from one that was never minted, because
	 * delete_link_invite() removes the entry outright. Only the withdrawal knows the
	 * difference, so it is what records it — and a caller minting a link on a reader's
	 * behalf can then refuse to put a withdrawn one back into circulation.
	 *
	 * @var string
	 */
	const LINK_REVOKED_META = 'newspack_group_subscription_link_invites_revoked';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		// Invite acceptance and the invite email config are part of the group
		// management UX, gated behind the Access Control feature flag. The
		// static invite helpers remain available regardless; only the hooks are
		// gated.
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_action( 'template_redirect', [ __CLASS__, 'process_invite_request' ] );
		add_action( 'template_redirect', [ __CLASS__, 'process_link_invite_request' ] );
		add_action( 'template_redirect', [ __CLASS__, 'render_invite_notice' ] );
	}

	/**
	 * Register the group subscription invite email config.
	 *
	 * @param array $configs Email configs.
	 * @return array Modified email configs.
	 */
	public static function add_email_config( $configs ) {
		$configs[ self::EMAIL_TYPE ] = [
			'name'                   => self::EMAIL_TYPE,
			// Reader-revenue category: this is a paid-product email, not
			// an auth/account flow. The chip is derived from category in
			// Emails::apply_config_defaults(), and `recipient` defaults to
			// 'reader' there, so neither needs to be declared here.
			'category'               => 'reader-revenue',
			'label'                  => __( 'Group Subscription Invitation', 'newspack-plugin' ),
			'description'            => __( 'Email sent to invite a reader to join a group subscription.', 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-activation-emails/group-subscription-invite.php',
			'editor_notice'          => __( 'This email will be sent when a reader is invited to join a group subscription.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent to invite a reader to join a group subscription.', 'newspack-plugin' ),
			'available_placeholders' => [
				[
					'label'    => __( 'the site title', 'newspack-plugin' ),
					'template' => '*SITE_TITLE*',
				],
				[
					'label'    => __( 'the site url', 'newspack-plugin' ),
					'template' => '*SITE_URL*',
				],
				[
					'label'    => __( 'the invitation acceptance link', 'newspack-plugin' ),
					'template' => '*INVITE_URL*',
				],
				[
					'label'    => __( 'the sender name', 'newspack-plugin' ),
					'template' => '*SENDER_NAME*',
				],
				[
					'label'    => __( 'the sender email address', 'newspack-plugin' ),
					'template' => '*SENDER_EMAIL*',
				],
				[
					'label'    => __( 'the recipient email address', 'newspack-plugin' ),
					'template' => '*RECIPIENT_EMAIL*',
				],
			],
		];
		return $configs;
	}

	/**
	 * Get the expiration time for a group subscription invitation.
	 * Default is 30 days after the invitation is generated.
	 *
	 * @return int The expiration time.
	 */
	public static function get_expiration_time() {
		return apply_filters( 'newspack_group_subscription_invite_expiration_time', 30 * DAY_IN_SECONDS );
	}

	/**
	 * Get the expiration window as a human-readable label (e.g. "30 days", "1 hour").
	 *
	 * @return string Localized label.
	 */
	public static function get_expiration_label() {
		$seconds = (int) self::get_expiration_time();

		if ( $seconds <= 0 ) {
			$seconds = 1;
		}

		if ( $seconds >= WEEK_IN_SECONDS && 0 === $seconds % WEEK_IN_SECONDS ) {
			$weeks = (int) ( $seconds / WEEK_IN_SECONDS );
			/* translators: %s: number of weeks. */
			return sprintf( _n( '%s week', '%s weeks', $weeks, 'newspack-plugin' ), number_format_i18n( $weeks ) );
		}

		if ( $seconds >= DAY_IN_SECONDS && 0 === $seconds % DAY_IN_SECONDS ) {
			$days = (int) ( $seconds / DAY_IN_SECONDS );
			/* translators: %s: number of days. */
			return sprintf( _n( '%s day', '%s days', $days, 'newspack-plugin' ), number_format_i18n( $days ) );
		}

		if ( $seconds >= HOUR_IN_SECONDS && 0 === $seconds % HOUR_IN_SECONDS ) {
			$hours = (int) ( $seconds / HOUR_IN_SECONDS );
			/* translators: %s: number of hours. */
			return sprintf( _n( '%s hour', '%s hours', $hours, 'newspack-plugin' ), number_format_i18n( $hours ) );
		}

		$minutes = max( 1, (int) floor( $seconds / MINUTE_IN_SECONDS ) );
		/* translators: %s: number of minutes. */
		return sprintf( _n( '%s minute', '%s minutes', $minutes, 'newspack-plugin' ), number_format_i18n( $minutes ) );
	}

	/**
	 * Check if a group subscription invitation has expired.
	 * Expiration timestamps are stored as an array map keyed by invite key.
	 *
	 * @param array $invite The invite data.
	 *
	 * @return bool Whether the invitation has expired.
	 */
	public static function is_invite_expired( $invite ) {
		return $invite['expiration'] < time();
	}

	/**
	 * Get invitations for a given subscription.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param bool                 $show_expired If true, show expired invitations.
	 *
	 * @return array The invitations.
	 */
	public static function get_invites( $subscription, $show_expired = true ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return [];
		}
		$all_invites = $subscription->get_meta( self::META, true );
		if ( ! is_array( $all_invites ) ) {
			return [];
		}
		if ( ! $show_expired ) {
			foreach ( $all_invites as $key => $invite ) {
				if ( self::is_invite_expired( $invite ) ) {
					unset( $all_invites[ $key ] );
				}
			}
		}
		return $all_invites;
	}

	/**
	 * Read every invite-link entry the subscription stores, oldest first, whether or not it is
	 * still usable.
	 *
	 * The single place that knows how the meta is shaped, so no reader has to parse it again. Both
	 * shapes come back normalised to the current one, plus a `legacy` flag saying which shape the
	 * entry was stored in — get_link_invite_entries() is what turns that into a usability decision,
	 * and the invalid-link log reads this unfiltered list so it can still name a revoked key's
	 * creator.
	 *
	 * @param \WC_Subscription $subscription The subscription object.
	 *
	 * @return array[] The stored link-invite entries, in the current shape, each with `legacy`.
	 */
	private static function get_stored_link_invite_entries( $subscription ) {
		$stored = $subscription->get_meta( self::LINK_META, true );
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			return [];
		}

		$entries = [];

		// Current shape: one entry for the whole subscription, keyed by field name rather than by
		// manager. Classified on the presence of the `key` field, not on its value, so meta holding
		// a corrupt `key` is read as a broken current-shape entry and dropped, rather than falling
		// through to the legacy branch and being read as a map of managers.
		if ( array_key_exists( 'key', $stored ) ) {
			if ( is_string( $stored['key'] ) && '' !== $stored['key'] ) {
				$stored['legacy'] = false;
				$entries[]        = $stored;
			}
			unset( $stored['key'], $stored['created_at'], $stored['created_by'], $stored['legacy'] );
		}

		// Legacy per-manager shape, from before the link belonged to the subscription. Read
		// alongside the current-shape entry rather than instead of it: rolling the plugin back and
		// forward again merges a per-manager entry into a flat one, and a key minted in that window
		// is a link somebody is holding.
		foreach ( $stored as $manager_id => $entry ) {
			if ( ! is_numeric( $manager_id ) || ! is_array( $entry ) ) {
				continue;
			}
			if ( ! isset( $entry['key'] ) || ! is_string( $entry['key'] ) || '' === $entry['key'] ) {
				continue;
			}
			// Normalise to the current shape: for a legacy entry the map key is the creator.
			$entry['created_by'] = (int) $manager_id;
			$entry['legacy']     = true;
			$entries[]           = $entry;
		}

		// Oldest first. The link in circulation longest is the one to present as the subscription's
		// own, and choosing by age keeps that stable no matter which manager is looking.
		usort(
			$entries,
			function ( $a, $b ) {
				return ( (int) ( $a['created_at'] ?? 0 ) ) <=> ( (int) ( $b['created_at'] ?? 0 ) );
			}
		);
		return $entries;
	}

	/**
	 * Read the subscription's usable invite-link entries, oldest first.
	 *
	 * A current-shape key is always usable: it stays valid however the managers change — that is
	 * the point of storing the link against the subscription.
	 *
	 * A legacy key is usable only while its creator manages the group, which is exactly what the
	 * old per-manager validation did. Keeping that condition matters because removing a manager was
	 * how an institution revoked the links that person had circulated: honouring their keys now
	 * would silently hand paid access back to everyone holding one, on existing production data,
	 * with nobody told. Because the check runs on every read, revocation follows manager status in
	 * both directions — re-adding a removed manager makes their legacy keys work again, as it did
	 * before this change. Regenerate and Disable are the permanent revocation: they clear the whole
	 * map, so nothing is left to revive.
	 *
	 * @param \WC_Subscription $subscription The subscription object.
	 *
	 * @return array[] The usable link-invite entries, in the current shape.
	 */
	private static function get_link_invite_entries( $subscription ) {
		$entries = [];
		foreach ( self::get_stored_link_invite_entries( $subscription ) as $entry ) {
			$is_legacy = ! empty( $entry['legacy'] );
			unset( $entry['legacy'] );
			if ( $is_legacy && ! Group_Subscription::user_is_manager( (int) $entry['created_by'], $subscription ) ) {
				continue;
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	/**
	 * Get the subscription's invite-link entry.
	 *
	 * Every manager of a subscription shares one link, so this takes no user.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return array|null The link-invite entry, or null if missing or subscription invalid.
	 */
	public static function get_link_invite( $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return null;
		}
		$entries = self::get_link_invite_entries( $subscription );
		return empty( $entries ) ? null : $entries[0];
	}

	/**
	 * Get every key that currently unlocks a subscription's invite link.
	 *
	 * One key in the current shape. A subscription still on the legacy per-manager shape has one key
	 * per manager who minted one, and each is valid while its creator manages the group — only the
	 * manager segment of the URL is dropped, never the key. A key whose creator has since been
	 * removed is revoked, because removing them is what revoked it. Regenerating or disabling the
	 * link clears the whole set.
	 *
	 * @param \WC_Subscription $subscription The subscription object.
	 *
	 * @return string[] The valid invite-link keys.
	 */
	private static function get_link_invite_keys( $subscription ) {
		return array_map( 'strval', array_column( self::get_link_invite_entries( $subscription ), 'key' ) );
	}

	/**
	 * Build the public invite-link URL.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $key             Invite key.
	 *
	 * @return string The invite-link URL.
	 */
	public static function get_link_invite_url( $subscription_id, $key ) {
		return add_query_arg(
			[
				'action'       => self::LINK_QUERY_ARG,
				'subscription' => (int) $subscription_id,
				'key'          => rawurlencode( $key ),
			],
			home_url()
		);
	}

	/**
	 * Generate (or replace) a subscription's invite-link.
	 *
	 * Replaces whatever the subscription had, so any link already in circulation stops working,
	 * including the per-manager links of a subscription still on the legacy shape.
	 *
	 * One entry per subscription means two managers regenerating at the same moment is a lost
	 * update: both are told they succeeded, and the loser holds a key that no longer validates.
	 * Inherent to a single shared link, and re-copying from the page hands back the live one.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param int                  $user_id      The manager user ID minting the link.
	 *
	 * @return array|\WP_Error On success: [ 'url' => string, 'key' => string, 'created_at' => int, 'created_by' => int ].
	 */
	public static function generate_link_invite( $subscription, $user_id ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription || ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_link_invite_invalid_subscription',
				__( 'Invalid subscription.', 'newspack-plugin' ),
				[ 'status' => 404 ]
			);
		}
		$user_id = (int) $user_id;
		if ( ! Group_Subscription::user_is_manager( $user_id, $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_link_invite_not_manager',
				__( 'You do not have permission to manage this group subscription.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}

		$entry = [
			'key'        => wp_generate_password( 32, false ),
			'created_at' => time(),
			'created_by' => $user_id,
		];

		$subscription->update_meta_data( self::LINK_META, $entry );
		// A fresh link supersedes any earlier withdrawal.
		$subscription->delete_meta_data( self::LINK_REVOKED_META );
		$subscription->save();

		return array_merge(
			$entry,
			[ 'url' => self::get_link_invite_url( $subscription->get_id(), $entry['key'] ) ]
		);
	}

	/**
	 * Re-attribute the invite links one person minted to another, keeping their keys.
	 *
	 * A legacy per-manager link validates only while its creator manages the group, so a
	 * link minted by an owner who steps down would otherwise stop working. Moving it to the
	 * new owner keeps it live. When the new owner already holds a legacy link of their own,
	 * the moved key takes the subscription-wide slot instead, if that is free. When both are
	 * taken, which needs a subscription holding both storage shapes at once, the key stays
	 * with its creator and stops working once they no longer manage the group. The
	 * current-shape link already belongs to the subscription, so only its `created_by` changes.
	 *
	 * Changes the meta in memory; the caller saves the subscription.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param int              $from_user_id The user the links are attributed to.
	 * @param int              $to_user_id   The user to attribute them to.
	 */
	public static function reassign_link_invites( \WC_Subscription $subscription, int $from_user_id, int $to_user_id ): void {
		$stored = $subscription->get_meta( self::LINK_META, true );
		if ( ! $from_user_id || ! is_array( $stored ) || empty( $stored ) ) {
			return;
		}
		$has_current_link = array_key_exists( 'key', $stored );
		if ( $has_current_link && (int) ( $stored['created_by'] ?? 0 ) === $from_user_id ) {
			$stored['created_by'] = $to_user_id;
		}
		if ( isset( $stored[ $from_user_id ] ) && is_array( $stored[ $from_user_id ] ) ) {
			$legacy_entry = $stored[ $from_user_id ];
			if ( ! isset( $stored[ $to_user_id ] ) ) {
				unset( $stored[ $from_user_id ] );
				$stored[ $to_user_id ] = $legacy_entry;
			} elseif ( ! $has_current_link && ! empty( $legacy_entry['key'] ) ) {
				unset( $stored[ $from_user_id ] );
				$stored['key']        = $legacy_entry['key'];
				$stored['created_at'] = $legacy_entry['created_at'] ?? time();
				$stored['created_by'] = $to_user_id;
			}
		}
		$subscription->update_meta_data( self::LINK_META, $stored );
	}

	/**
	 * Delete a subscription's invite link.
	 *
	 * `$is_store_admin` is the one way in without a manager to act as. The link belongs to the
	 * subscription rather than to whoever minted it, so revoking it needs authority over the
	 * group, and a store admin has that even when the owner's account is gone and the group has
	 * no manager left. Without it such a link stays live with no way to turn it off short of
	 * cancelling the subscription or editing meta by hand. Minting is not symmetrical and stays
	 * manager-only: a new entry records a `created_by`, and there is nobody to record.
	 *
	 * The capability itself is the caller's to check — this only skips the manager requirement.
	 *
	 * @param \WC_Subscription|int $subscription   The subscription object or ID.
	 * @param int                  $user_id        The manager user ID performing the deletion, or 0 for a store admin with no manager to act as.
	 * @param bool                 $is_store_admin Whether the caller has already been authorized as a store admin.
	 *
	 * @return true|\WP_Error True if deleted, or WP_Error.
	 */
	public static function delete_link_invite( $subscription, $user_id, bool $is_store_admin = false ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription || ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_link_invite_invalid_subscription',
				__( 'Invalid subscription.', 'newspack-plugin' ),
				[ 'status' => 404 ]
			);
		}
		$user_id = (int) $user_id;
		if ( ! $is_store_admin && ! Group_Subscription::user_is_manager( $user_id, $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_link_invite_not_manager',
				__( 'You do not have permission to manage this group subscription.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}

		// Nothing stored means nothing to disable. Skipping the write keeps a no-op click off the
		// full woocommerce_update_subscription cascade, which this request reaches from My Account.
		// The check is on the raw meta rather than on get_link_invite_entries(), so a corrupt or
		// filtered-out value — which no reader could revoke any other way — is still cleared.
		if ( '' === $subscription->get_meta( self::LINK_META, true ) ) {
			return true;
		}

		// Delete rather than store an empty array, so a disabled link is indistinguishable from one
		// that never existed. This clears a legacy subscription's per-manager keys in one go.
		$subscription->delete_meta_data( self::LINK_META );
		// Record the withdrawal alongside the removal: the entry is gone, and this is the only path
		// that knows the absent link was disabled rather than never minted.
		$subscription->update_meta_data( self::LINK_REVOKED_META, time() );
		$subscription->save();
		return true;
	}

	/**
	 * Whether a subscription's invite link was withdrawn, rather than never minted.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 *
	 * @return bool
	 */
	public static function link_invite_was_revoked( $subscription ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription ) {
			return false;
		}
		return (bool) $subscription->get_meta( self::LINK_REVOKED_META, true );
	}

	/**
	 * Validate an invite-link at click-time.
	 *
	 * Deliberately says nothing about who minted the link: a link is revoked by regenerating or
	 * disabling it, not by its author ceasing to manage the group.
	 *
	 * @param \WC_Subscription|int $subscription Subscription object or ID.
	 * @param string               $key          Invite key from the URL.
	 *
	 * @return true|\WP_Error True if valid; otherwise an error code.
	 */
	public static function validate_link_invite( $subscription, $key ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription || ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_link_invite_invalid_subscription',
				__( 'Invalid subscription.', 'newspack-plugin' )
			);
		}
		if ( ! $subscription->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES ) ) {
			return new \WP_Error(
				'newspack_group_subscription_link_invite_invalid_subscription',
				__( 'Subscription is not active.', 'newspack-plugin' )
			);
		}
		// Belt and braces: get_link_invite_entries() already drops entries with an empty key, so
		// nothing an empty $key could match survives to be compared. Kept because the failure it
		// guards is severe and silent -- hash_equals( '', '' ) is true, so a keyless URL would
		// become an access grant the moment that upstream filter is relaxed.
		if ( '' === (string) $key ) {
			return new \WP_Error(
				'newspack_group_subscription_link_invite_not_found',
				__( 'Invite link not found.', 'newspack-plugin' )
			);
		}
		foreach ( self::get_link_invite_keys( $subscription ) as $stored_key ) {
			if ( hash_equals( $stored_key, (string) $key ) ) {
				return true;
			}
		}
		return new \WP_Error(
			'newspack_group_subscription_link_invite_not_found',
			__( 'Invite link not found.', 'newspack-plugin' )
		);
	}

	/**
	 * Generate a group subscription invite key.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param string               $email The email address receiving the invitation.
	 * @param bool                 $send_email Whether to email the invitation. Pass false to store
	 *                                         the invite silently, for a caller that is about to
	 *                                         put the reader in front of the invite itself rather
	 *                                         than mail it to them.
	 * @param string               $source     Where the invite came from, one of the SOURCE_*
	 *                                         constants, passed to the
	 *                                         `newspack_group_subscription_invite_created` action.
	 *                                         For SOURCE_MIGRATION the stored invite also records
	 *                                         no sender.
	 *
	 * @return array|\WP_Error The invite data, or a WP_Error if the key cannot be generated.
	 *                         The returned array carries an `email_sent` flag reporting whether
	 *                         the invitation email actually went out — the invite row is written
	 *                         either way, so a caller that needs to report or retry delivery must
	 *                         read that flag rather than treat a non-error return as "delivered".
	 *                         With `$send_email` false no send is attempted and the flag is false.
	 *                         The key is deliberately not returned: api_invite() passes this array
	 *                         straight to a REST response, and the key is a bearer credential.
	 */
	public static function generate_invite( $subscription, $email, $send_email = true, string $source = self::SOURCE_OTHER ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription || ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return new \WP_Error( 'newspack_group_subscription_invite_invalid_subscription', __( 'Invalid subscription.', 'newspack-plugin' ) );
		}
		if ( ! $subscription->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES ) ) {
			return new \WP_Error(
				'newspack_group_subscription_invite_inactive',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s is no longer active.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				)
			);
		}
		// The My Account form's FILTER_SANITIZE_EMAIL strips characters but keeps a
		// malformed address, so the address itself is checked here for every caller.
		if ( ! $email || ! is_email( $email ) ) {
			return new \WP_Error( 'newspack_group_subscription_invite_invalid_email', __( 'Invalid email address.', 'newspack-plugin' ) );
		}
		$existing_user = get_user_by( 'email', $email );
		// Existing membership is a fact independent of current eligibility, so it's checked first
		// against the raw member list -- not user_is_member(), which is eligibility-filtered and can
		// only narrow via the newspack_group_subscription_user_is_member filter.
		if ( $existing_user && in_array( (int) $existing_user->ID, array_map( 'absint', Group_Subscription::get_members( $subscription ) ), true ) ) {
			return new \WP_Error( 'newspack_group_subscription_invite_existing_user', __( 'User is already a member of this group subscription.', 'newspack-plugin' ) );
		}
		if ( $existing_user && ! Group_Subscription::is_eligible_member( $existing_user ) ) {
			return new \WP_Error( 'newspack_group_subscription_invite_not_eligible', __( 'This account is not eligible for group membership.', 'newspack-plugin' ) );
		}

		// Delete any invites for the given email address. There should only be one invitation per
		// email address -- matched case-insensitively, since a stored invite and a re-invite of the
		// same address can differ in case (sanitize_email() preserves it).
		$all_invites = self::get_invites( $subscription );
		foreach ( $all_invites as $key => $invite ) {
			if ( strtolower( $invite['email'] ) === strtolower( $email ) ) {
				unset( $all_invites[ $key ] );
			}
		}

		// The number of pending invites + existing members should not exceed the subscription member limit.
		$pending_invites_count = count(
			array_filter(
				array_values( $all_invites ),
				function( $invite_data ) {
					return ! self::is_invite_expired( $invite_data );
				}
			)
		);
		$seat_limit = Group_Subscription::get_member_seat_limit( $subscription );
		if ( null !== $seat_limit && $pending_invites_count + count( Group_Subscription::get_members( $subscription ) ) >= $seat_limit ) {
			$label = Group_Subscription::get_label_lower( 'singular' );
			return new \WP_Error(
				'newspack_group_subscription_invite_limit_reached',
				sprintf(
					// translators: 1: lowercase singular group label, 2: lowercase singular group label (again).
					__( 'This %1$s has reached its member limit. To invite more %2$s members, remove a member or cancel a pending invitation.', 'newspack-plugin' ),
					$label,
					$label
				)
			);
		}

		// Add the new invite.
		$invite_key = wp_generate_password( 32, false );
		$new_invite = [
			// A migrated invite records no sender on purpose: Teams already reported the
			// invitation with its sender, and whoever follows the link isn't it.
			'added_by'   => self::SOURCE_MIGRATION === $source ? 0 : get_current_user_id(),
			'email'      => $email,
			'expiration' => time() + self::get_expiration_time(),
		];
		$all_invites[ $invite_key ] = $new_invite;

		$subscription->update_meta_data( self::META, $all_invites );
		$subscription->save();

		// Report the delivery result alongside the stored invite. Only the stored copy
		// is persisted (it was written above), so this flag never lands in meta — it
		// exists so callers can tell "invite stored and emailed" from "invite stored,
		// email never went out", which the send path signals by returning false.
		$new_invite['email_sent'] = $send_email && (bool) self::send_invite_email( $subscription->get_id(), $invite_key, $email );

		/**
		 * Fires once for each new invitation to a single address, after it is stored
		 * and, when it is emailed, after the send. It fires even when the email fails,
		 * because the invite is stored and can be resent. A bulk list fires it once for
		 * each address it invites.
		 *
		 * This replaces WooCommerce Memberships for Teams'
		 * `wc_memberships_for_teams_invitation_created` for code that reacted to new
		 * invitations before a site moved off Teams, with two differences:
		 *
		 * - A resend replaces the earlier invite, so it fires again. Teams' hook does
		 *   not fire on a resend.
		 * - A `migration` invite carries over a Teams invitation that Teams' own hook
		 *   already reported. A listener ported from Teams should usually skip that
		 *   source, or it counts those invitations twice.
		 *
		 * It does not fire for the shareable invite link, which is not tied to an
		 * address. The invite key is not passed: with the email it is enough to accept
		 * the invite.
		 *
		 * @param \WC_Subscription $subscription The group subscription.
		 * @param string           $email        The invited address.
		 * @param int              $inviter_id   The user who sent the invite, or 0 when unknown.
		 *                                       Always 0 for `migration`: Teams already reported
		 *                                       that invitation with its sender.
		 * @param string           $source       Where the invite came from (the SOURCE_* constants).
		 *                                       The value names the code path, not the screen or how
		 *                                       many addresses came in, so buttons with the same
		 *                                       label can report different values on My Account and
		 *                                       in the wizard:
		 *                                       `my_account` (the invite and resend forms on the
		 *                                       group's My Account page, handled by
		 *                                       Group_Subscription_MyAccount::handle_invite_member()),
		 *                                       `api` (the REST `/invite` route, called by the
		 *                                       subscription edit screen and by the Subscribers
		 *                                       wizard when it resends an invite or adds an address
		 *                                       that has no account yet; group managers may call it
		 *                                       too), `migration` (a Teams invitation link followed
		 *                                       after the move off Teams), `bulk` (the REST
		 *                                       `/invite-bulk` route, called by the bulk invite
		 *                                       dialog on My Account and the wizard's email invite
		 *                                       dialog), or `other` (a caller that doesn't say).
		 *                                       Treat any other value like `other`.
		 * @param bool             $email_sent   Whether the invitation email went out. False for
		 *                                       `migration`, since the Teams link doesn't email
		 *                                       the invite it creates.
		 */
		do_action(
			'newspack_group_subscription_invite_created',
			$subscription,
			$email,
			(int) $new_invite['added_by'],
			$source,
			$new_invite['email_sent']
		);

		return $new_invite;
	}

	/**
	 * The name and address an invitation email is sent as.
	 *
	 * `added_by` is the person who issued the invitation, which is who a recipient
	 * should see and reply to -- an admin inviting from the Subscribers screen is
	 * named, not hidden behind the group's owner. That is deliberately different
	 * from how an invite LINK is attributed: a link belongs to the subscription and
	 * validate_link_invite() ignores who minted it, but generate_link_invite() still
	 * mints under a manager identity, and an admin is not a manager of the groups
	 * they administer -- so an admin mints the owner's link instead
	 * (Group_Subscription_API::resolve_link_manager_id()). An email invitation is a
	 * message from a person; a link is an artifact of the group. The two answer to
	 * different owners on purpose.
	 *
	 * Both fallbacks exist because the placeholders are publisher-editable: a
	 * template reading "*SENDER_NAME* invited you" produces a headless sentence if
	 * either value is empty. `added_by` is absent on invitations issued before it
	 * was recorded, and resolves to nothing once that account is deleted, so fall
	 * back to the group's owner and then to the site itself.
	 *
	 * @param int        $subscription_id The subscription ID.
	 * @param array|null $invite          The invite record, when there is one.
	 *
	 * @return array{0:string,1:string} The sender's display name and email address.
	 */
	private static function resolve_invite_sender( $subscription_id, $invite ): array {
		$candidates = [];
		if ( $invite && ! empty( $invite['added_by'] ) ) {
			$candidates[] = (int) $invite['added_by'];
		}
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );
		if ( $subscription ) {
			$candidates[] = (int) $subscription->get_user_id();
		}
		foreach ( $candidates as $candidate_id ) {
			$sender = $candidate_id ? get_user_by( 'id', $candidate_id ) : false;
			if ( $sender ) {
				return [ $sender->display_name, $sender->user_email ];
			}
		}
		return [
			(string) get_bloginfo( 'name' ),
			(string) get_option( 'admin_email', '' ),
		];
	}

	/**
	 * Send an invitation email.
	 *
	 * @param int    $subscription_id The subscription ID.
	 * @param string $key The invite key.
	 * @param string $email The invited email address.
	 *
	 * @return bool Whether the email was sent.
	 */
	public static function send_invite_email( $subscription_id, $key, $email ) {
		$url    = self::get_invite_url( $subscription_id, $key, $email );
		$invite = self::get_invite_by_key( $subscription_id, $key );
		[ $sender_name, $sender_email ] = self::resolve_invite_sender( $subscription_id, $invite );
		return Emails::send_email(
			self::EMAIL_TYPE,
			$email,
			[
				[
					'template' => '*INVITE_URL*',
					'value'    => $url,
				],
				[
					'template' => '*SENDER_NAME*',
					'value'    => $sender_name,
				],
				[
					'template' => '*SENDER_EMAIL*',
					'value'    => $sender_email,
				],
				[
					'template' => '*RECIPIENT_EMAIL*',
					'value'    => $email,
				],
			]
		);
	}

	/**
	 * Accept a group subscription invitation.
	 * Validates the invite, adds the user to the group, and deletes the invite.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param string               $key The invite key.
	 * @param string               $email The email address of the invitee.
	 *
	 * @return true|\WP_Error True on success, or a WP_Error on failure.
	 */
	public static function accept_invite( $subscription, $key, $email ) {
		$subscription_obj = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription_obj || ! $subscription_obj->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES ) ) {
			return new \WP_Error(
				'newspack_group_subscription_invite_inactive',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'This %s is no longer active.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				)
			);
		}
		$invite = self::get_invite_by_key( $subscription, $key );
		// Case-insensitively, as cancel_invites() already matches below: sanitize_email()
		// preserves case and wp_insert_user() does not lowercase user_email, so a stored
		// invite and the account it was issued to legitimately differ in case. Strictly
		// compared, the reader is told their invitation is for a different address than
		// their own, and nothing they can do fixes it.
		if ( ! $invite || strtolower( $invite['email'] ) !== strtolower( $email ) ) {
			// No need to display an error if the invite is already fulfilled: just give a success
			// message. This covers a direct member add cancelling the invite before it is accepted.
			// Only the acting user is checked, deliberately: every caller binds $email to the current
			// session (process_invite_request() rejects a mismatch when logged in, and creates and
			// logs in the account for $email otherwise), so the invitee is always the current user.
			// Checking the $_GET-supplied $email's account instead would turn this into a "does this
			// address belong to this group?" oracle for any future caller that skips that binding.
			$current_user_id = get_current_user_id();
			// Existing membership is checked against the raw member meta, not user_is_member()
			// (which reads through get_group_subscriptions_for_user() and is filtered by current
			// eligibility): a member who has since lost eligibility (e.g. a role change) is still
			// a member of this group, and re-accepting a now-cancelled invite must recognise that
			// rather than falling through to the "invalid invitation" error.
			if (
				Group_Subscription::user_is_manager( $current_user_id, $subscription )
				|| in_array( $current_user_id, array_map( 'intval', Group_Subscription::get_members( $subscription ) ), true )
			) {
				return true;
			}
			return new \WP_Error( 'newspack_group_subscription_invite_not_found', __( 'Invalid or expired invitation.', 'newspack-plugin' ) );
		}
		if ( self::is_invite_expired( $invite ) ) {
			return new \WP_Error( 'newspack_group_subscription_invite_expired', __( 'This invitation has expired.', 'newspack-plugin' ) );
		}

		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return new \WP_Error( 'newspack_group_subscription_invite_no_user', __( 'No user found for this email address.', 'newspack-plugin' ) );
		}

		$result = self::join_group( $subscription_obj, (int) $user->ID );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// update_members() returns an empty members_added both when the user could not be added
		// (e.g. an ineligible account) AND when they are already a member (it skips the duplicate).
		// Only the genuine non-add is a failure: leave the invite intact so it can be retried.
		// An already-member is a fulfilled invite, so fall through to cancel it (it would otherwise
		// keep counting toward the member limit).
		// Checked against the raw member meta, not user_is_member(): existing membership is a fact
		// independent of current eligibility, and user_is_member() is filtered by it (see the note
		// above on the invite-already-fulfilled branch).
		if ( empty( $result['members_added'][ $user->ID ] ) && ! in_array( (int) $user->ID, array_map( 'intval', Group_Subscription::get_members( $subscription ) ), true ) ) {
			return new \WP_Error(
				'newspack_group_subscription_invite_not_added',
				__( 'Could not add this user to the group.', 'newspack-plugin' )
			);
		}

		self::cancel_invite( $subscription, $email );

		/**
		 * Fires after a reader joins a group subscription by accepting an invite.
		 *
		 * @param \WC_Subscription $subscription The group subscription joined.
		 * @param string           $email        The address the invite was issued to.
		 * @param int              $user_id      The reader who joined.
		 */
		do_action( 'newspack_group_subscription_invite_accepted', $subscription_obj, $email, (int) $user->ID );

		return true;
	}

	/**
	 * Add a reader to a group because they accepted an invitation or followed the
	 * invite link, then tell the group's owner. Both reader-driven joins come through
	 * here, and only a reader who wasn't already a member sends the email, so a
	 * replayed request sends nothing.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param int              $user_id      The reader joining.
	 * @return array|\WP_Error The update_members() result.
	 */
	private static function join_group( \WC_Subscription $subscription, int $user_id ) {
		$result = Group_Subscription::update_members( $subscription, [ $user_id ] );
		if ( ! is_wp_error( $result ) && ! empty( $result['members_added'][ $user_id ] ) ) {
			Group_Subscription_Member_Joined_Email::send( $subscription, $user_id );
		}
		return $result;
	}

	/**
	 * Whether an invite key is valid for the given subscription and email.
	 *
	 * Mirrors the invite checks in accept_invite(), for use as a gate before an
	 * account is created for a new invitee.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param string               $key          The invite key.
	 * @param string               $email        The invited email address.
	 * @return bool
	 */
	private static function is_valid_invite( $subscription, $key, $email ) {
		$subscription_obj = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription_obj || ! $subscription_obj->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES ) ) {
			return false;
		}
		$invite = self::get_invite_by_key( $subscription_obj, $key );
		if ( ! $invite || strtolower( $invite['email'] ) !== strtolower( $email ) || self::is_invite_expired( $invite ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Get the invite URL for a group subscription invitation.
	 *
	 * @param int    $subscription_id The subscription ID.
	 * @param string $key The invite key.
	 * @param string $email The invited email address.
	 *
	 * @return string The invite URL.
	 */
	public static function get_invite_url( $subscription_id, $key, $email ) {
		return add_query_arg(
			[
				'action'       => self::QUERY_ARG,
				'key'          => $key,
				'email'        => rawurlencode( $email ),
				'subscription' => $subscription_id,
			],
			home_url()
		);
	}

	/**
	 * Get an invite by its key.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param string               $key The invite key.
	 *
	 * @return array|null The invite data, or null if not found.
	 */
	public static function get_invite_by_key( $subscription, $key ) {
		$invites = self::get_invites( $subscription );
		return $invites[ $key ] ?? null;
	}

	/**
	 * Process an invite link request.
	 * Handles the ?action=group_invite URL.
	 */
	public static function process_invite_request() {
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			return;
		}
		if ( ! isset( $_GET['action'] ) || self::QUERY_ARG !== $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$key             = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$email           = isset( $_GET['email'] ) ? sanitize_email( wp_unslash( $_GET['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subscription_id = isset( $_GET['subscription'] ) ? absint( $_GET['subscription'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $key || ! $email || ! $subscription_id ) {
			self::redirect_with_result( 'error_invalid_link' );
			return;
		}

		$myaccount_url = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'edit-account' ) : home_url();

		// Case 1: User is logged in.
		$current_user = wp_get_current_user();
		if ( $current_user->ID ) {
			if ( strtolower( $current_user->user_email ) !== strtolower( $email ) ) {
				self::redirect_with_result( 'error_email_mismatch' );
				return;
			}
			$result = self::accept_invite( $subscription_id, $key, $email );
			if ( is_wp_error( $result ) ) {
				do_action(
					'newspack_log',
					'newspack_group_subscription_invite_failed',
					$result->get_error_message(),
					[
						'type'       => 'error',
						'data'       => [
							'subscription_id' => $subscription_id,
							'member_id'       => $current_user->ID,
						],
						'user_email' => $email,
					]
				);
				self::redirect_with_result( 'error_invite_invalid' );
				return;
			}
			$success_url = function_exists( 'wc_get_endpoint_url' )
					? wc_get_endpoint_url( 'view-subscription', $subscription_id, $myaccount_url )
					: $myaccount_url;
			self::redirect_with_result( 'success', $success_url );
			return;
		}

		// Case 2: User is not logged in but has an existing account — redirect to login.
		$existing_user = get_user_by( 'email', $email );
		if ( $existing_user ) {
			self::redirect_with_result(
				'login_needed',
				add_query_arg(
					[

						/*
						 * rawurlencode( $link_url ) is required: WP's add_query_arg() does NOT
						 * encode NEW arg values (only existing query args via urlencode_deep).
						 * Without pre-encoding, the link URL's inner `&s=…&m=…&k=…` would leak
						 * into the outer query string. PHP's $_GET parser decodes URL-encoded
						 * values once on receipt, so downstream consumers (e.g. Reader Activation
						 * reading $_GET['redirect']) see the exact original $link_url.
						 */
						'redirect' => rawurlencode( self::get_invite_url( $subscription_id, $key, $email ) ),
					],
					$myaccount_url
				)
			);
			return;
		}

		// Case 3: New user — auto-create account, verify email, and accept.
		// Validate the invite first, so an invalid key cannot force account
		// creation, email verification, and login for an arbitrary address.
		if ( ! self::is_valid_invite( $subscription_id, $key, $email ) ) {
			self::redirect_with_result( 'error_invite_invalid' );
			return;
		}
		$user_id = Reader_Activation::register_reader( $email, false );
		if ( is_wp_error( $user_id ) || ! $user_id ) {
			do_action(
				'newspack_log',
				'newspack_group_subscription_invite_registration_failed',
				$user_id ? $user_id->get_error_message() : __( 'New user registration failed.', 'newspack-plugin' ),
				[
					'type'       => 'error',
					'data'       => [
						'subscription_id' => $subscription_id,
					],
					'user_email' => $email,
				]
			);
			self::redirect_with_result( 'error_registration_failed' );
			return;
		}
		// The account was created in this request, so no one has set a password on it yet.
		Reader_Activation::set_reader_verified( $user_id, false );
		Reader_Activation::set_current_reader( $user_id );

		$result = self::accept_invite( $subscription_id, $key, $email );
		if ( is_wp_error( $result ) ) {
			do_action(
				'newspack_log',
				'newspack_group_subscription_invite_failed',
				$result->get_error_message(),
				[
					'type'       => 'error',
					'data'       => [
						'subscription_id' => $subscription_id,
						'member_id'       => $user_id,
					],
					'user_email' => $email,
				]
			);
			self::redirect_with_result( 'error_invite_invalid' );
			return;
		}
		$success_url = function_exists( 'wc_get_endpoint_url' )
				? wc_get_endpoint_url( 'view-subscription', $subscription_id, $myaccount_url )
				: $myaccount_url;
		self::redirect_with_result( 'success', $success_url );
	}

	/**
	 * Process an invite-link click.
	 * Handles the ?action=group_invite_link URL.
	 */
	public static function process_link_invite_request() {
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			return;
		}
		if ( ! isset( $_GET['action'] ) || self::LINK_QUERY_ARG !== $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		// Links minted before the invite link became subscription-wide also carry a `manager` arg.
		// It is ignored: the key alone identifies the link, so those URLs keep working unchanged.
		$subscription_id = isset( $_GET['subscription'] ) ? absint( $_GET['subscription'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key             = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription_id );

		// Compute "where do we send them on errors" for both auth states.
		$current_user      = wp_get_current_user();
		$is_logged_in      = (bool) $current_user->ID;
		$myaccount_url     = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'edit-account' ) : home_url();
		$error_target_url  = $is_logged_in ? $myaccount_url : home_url();

		// A truncated URL can never name a link, so answer it with the same notice the reader would
		// have got from validation, without spending a validation pass and a log write on it.
		if ( ! $subscription_id || '' === $key ) {
			self::redirect_with_result( 'link_invalid', $error_target_url );
			return;
		}

		// Validate the link.
		$validation = self::validate_link_invite( $subscription, $key );
		if ( is_wp_error( $validation ) ) {
			// The failing key's creator, when the key is one the subscription still
			// holds. The URL no longer carries a manager ID, so without this a failing
			// link names only the subscription and the reader who clicked it — and the
			// question being asked in the weeks after an upgrade is usually "whose link
			// is this, and why did it stop working?". Null when the key matches nothing,
			// which is itself the answer.
			// Read from the stored entries rather than the usable ones: a departed
			// manager's revoked key is dropped from the usable list, and it is exactly
			// the case this log line exists to explain. Nothing here decides access —
			// validation has already failed.
			// Guarded on the subscription itself: validation also fails when the URL
			// names a subscription that does not exist, and there is nothing to read
			// entries from in that case.
			$entry = null;
			if ( $subscription ) {
				foreach ( self::get_stored_link_invite_entries( $subscription ) as $candidate ) {
					if ( hash_equals( (string) ( $candidate['key'] ?? '' ), $key ) ) {
						$entry = $candidate;
						break;
					}
				}
			}
			do_action(
				'newspack_log',
				'newspack_group_subscription_invite_link_invalid',
				$validation->get_error_message(),
				[
					'type' => 'error',
					'data' => [
						'subscription_id' => $subscription_id,
						'member_id'       => $current_user->ID,
						'created_by'      => isset( $entry['created_by'] ) ? (int) $entry['created_by'] : null,
					],
				]
			);
			self::redirect_with_result( 'link_invalid', $error_target_url );
			return;
		}

		// Not logged in → bounce to My Account with redirect=back-to-link, banner via 'login_needed'.
		if ( ! $is_logged_in ) {
			$link_url = self::get_link_invite_url( $subscription_id, $key );
			self::redirect_with_result( 'login_needed', add_query_arg( [ 'redirect' => rawurlencode( $link_url ) ], $myaccount_url ) );
			return;
		}

		// User is already in the group? Just send them to the subscription view. Checked against
		// the raw member meta, not user_is_member() (which is filtered by current eligibility):
		// existing membership is a fact independent of eligibility, so a member who has since lost
		// it (e.g. a role change) re-clicking their link invite must still be recognised as a
		// member, rather than falling through to update_members() and failing to be re-added.
		if (
			Group_Subscription::user_is_manager( $current_user->ID, $subscription )
			|| in_array( $current_user->ID, array_map( 'intval', Group_Subscription::get_members( $subscription ) ), true )
		) {
			$success_url = function_exists( 'wc_get_endpoint_url' )
					? wc_get_endpoint_url( 'view-subscription', $subscription->get_id(), $myaccount_url )
					: $myaccount_url;
			self::redirect_with_result( 'success', $success_url );
			return;
		}

		// Member-limit check.
		$seat_limit           = Group_Subscription::get_member_seat_limit( $subscription );
		$member_count         = count( Group_Subscription::get_members( $subscription ) );
		$pending_invite_count = count( self::get_invites( $subscription, false ) );

		if ( null !== $seat_limit && ( $member_count + $pending_invite_count ) >= $seat_limit ) {
			self::redirect_with_result( 'link_full', $error_target_url );
			return;
		}

		// Attempt to add the current user as a member.
		$result = self::join_group( $subscription, (int) $current_user->ID );
		if ( is_wp_error( $result ) || empty( $result['members_added'][ $current_user->ID ] ) ) {
			// update_members() returns either a WP_Error (subscription invalid, limit reached) or
			// an array that can legitimately have an empty members_added (e.g. the current user is
			// not an eligible member, so the per-member loop skipped them). Only WP_Error
			// has get_error_message(); the array path needs its own message.
			$error_message = is_wp_error( $result )
				? $result->get_error_message()
				: __( 'Could not add the current user to the group.', 'newspack-plugin' );
			do_action(
				'newspack_log',
				'newspack_group_subscription_invite_link_failed',
				$error_message,
				[
					'type' => 'error',
					'data' => [
						'subscription_id' => $subscription_id,
						'member_id'       => $current_user->ID,
					],
				]
			);
			self::redirect_with_result( 'link_failed', $error_target_url );
			return;
		}

		// Success → subscription view URL.
		$success_url = function_exists( 'wc_get_endpoint_url' )
		? wc_get_endpoint_url( 'view-subscription', $subscription->get_id(), $myaccount_url )
		: $myaccount_url;
		self::redirect_with_result( 'success', $success_url );
	}

	/**
	 * Render invite result notice.
	 */
	public static function render_invite_notice() {
		$result = isset( $_GET[ self::RESULT_QUERY_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::RESULT_QUERY_ARG ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $result ) {
			return;
		}

		$group_label = Group_Subscription::get_label_lower( 'singular' );
		$messages    = [
			self::RESULT_JOIN_TEAM_INVALID => sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'This invitation link is no longer valid. Ask the %s\'s owner or manager to send you a new invitation.', 'newspack-plugin' ),
				$group_label
			),
			self::RESULT_JOIN_TEAM_MEMBER  => sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'You already have access through this %s.', 'newspack-plugin' ),
				$group_label
			),
			// Deliberately says nothing about the invited address: an unauthenticated
			// visitor may be holding a forwarded link, and naming the group or the
			// access would confirm to them that the invited address is a member.
			self::RESULT_JOIN_TEAM_SIGN_IN => __( 'Sign in to continue with this invitation.', 'newspack-plugin' ),
			'link_invalid'                 => __( 'This link is no longer valid. Please contact the group manager.', 'newspack-plugin' ),
			'link_full'                    => __( 'This group already has the maximum number of members. Please contact the group manager.', 'newspack-plugin' ),
			'link_failed'                  => __( "We couldn't add you to the group. Please contact the group manager.", 'newspack-plugin' ),
			'login_needed'                 => __( 'Please log in or register an account to join the group.', 'newspack-plugin' ),
			'error_invalid_link'           => __( 'Invalid invitation link.', 'newspack-plugin' ),
			'error_email_mismatch'         => __( 'This invitation is for a different email address.', 'newspack-plugin' ),
			'error_invite_invalid'         => __( 'Invalid or expired invitation.', 'newspack-plugin' ),
			'error_registration_failed'    => __( 'Could not create your account. Please try again.', 'newspack-plugin' ),
		];

		if ( 'success' === $result ) {
			$message = __( 'You have successfully joined the group!', 'newspack-plugin' );
			$type    = 'success';
		} else {
			$message = ! empty( $messages[ $result ] ) ? $messages[ $result ] : __( 'There was a problem with your invitation.', 'newspack-plugin' );
			// These two are informational calls to action, not errors, so they announce politely.
			$type = in_array( $result, [ 'login_needed', self::RESULT_JOIN_TEAM_SIGN_IN ], true ) ? 'success' : 'error';
		}

		$notice_args = [ 'type' => $type ];
		// These are the whole of what a reader stranded by a legacy invitation link is
		// told, and they arrive on a page the reader did not ask for, so they stay put
		// rather than erasing themselves after a few seconds.
		if ( in_array( $result, [ self::RESULT_JOIN_TEAM_INVALID, self::RESULT_JOIN_TEAM_MEMBER, self::RESULT_JOIN_TEAM_SIGN_IN ], true ) ) {
			$notice_args['autohide'] = false;
		}
		Newspack_UI::add_notice( $message, $notice_args );
	}

	/**
	 * Redirect to a target URL with a result query parameter.
	 *
	 * @param string      $status     A discrete result code (e.g. 'success', 'login_needed',
	 *                                'error_email_mismatch', 'link_invalid'). The receiving
	 *                                render_invite_notice() maps the code to a localized message.
	 * @param string|null $target_url Optional redirect base. Defaults to My Account or home_url().
	 */
	public static function redirect_with_result( $status, $target_url = null ) {
		$args = [ self::RESULT_QUERY_ARG => $status ];
		if ( null === $target_url ) {
			$target_url = is_user_logged_in() && function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'edit-account' ) : home_url();
		}
		wp_safe_redirect( add_query_arg( $args, $target_url ) );
		exit;
	}

	/**
	 * Cancel a pending invite for a given subscription and email address.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param string               $email The email address receiving the invitation.
	 *
	 * @return true|\WP_Error Whether the invite was cancelled, or a WP_Error if the invite cannot be cancelled.
	 */
	public static function cancel_invite( $subscription, $email ) {
		return self::cancel_invites( $subscription, [ $email ] );
	}

	/**
	 * Cancel every pending invite for a given subscription addressed to any of the given emails.
	 *
	 * Batched so a caller cancelling several invites at once (e.g. a bulk member add) performs a
	 * single subscription write, rather than one save -- and one `woocommerce_update_subscription`
	 * cascade -- per invite.
	 *
	 * @param \WC_Subscription|int $subscription The subscription object or ID.
	 * @param string[]             $emails The email addresses whose invites should be cancelled.
	 *
	 * @return true|\WP_Error True on success, or a WP_Error if the invites cannot be cancelled.
	 */
	public static function cancel_invites( $subscription, $emails ) {
		$subscription = WooCommerce_Subscriptions::sanitize_subscription( $subscription );
		if ( ! $subscription || ! Group_Subscription::is_group_subscription( $subscription ) ) {
			return new \WP_Error( 'newspack_group_subscription_invite_invalid_subscription', __( 'Invalid subscription.', 'newspack-plugin' ) );
		}
		// Invites are stored as sanitize_email() output, which preserves case, and wp_insert_user()
		// does not lowercase user_email -- so a stored invite and the matching account can legitimately
		// differ in case. Match case-insensitively, as email addresses are in practice, otherwise a
		// mixed-case invite survives the cancellation and keeps consuming a seat.
		$needles = [];
		foreach ( (array) $emails as $email ) {
			if ( $email ) {
				$needles[] = strtolower( $email );
			}
		}
		if ( empty( $needles ) ) {
			return new \WP_Error( 'newspack_group_subscription_invite_invalid_email', __( 'Invalid email address.', 'newspack-plugin' ) );
		}
		$all_invites = self::get_invites( $subscription );
		foreach ( $all_invites as $key => $invite ) {
			if ( in_array( strtolower( $invite['email'] ), $needles, true ) ) {
				unset( $all_invites[ $key ] );
			}
		}
		$subscription->update_meta_data( self::META, $all_invites );
		$subscription->save();

		/**
		 * Fires after pending invites are cancelled on a group subscription.
		 *
		 * @param \WC_Subscription $subscription The group subscription.
		 * @param string[]         $emails       The addresses whose invites were cancelled.
		 */
		do_action( 'newspack_group_subscription_invites_cancelled', $subscription, (array) $emails );

		return true;
	}
}
Group_Subscription_Invite::init();
