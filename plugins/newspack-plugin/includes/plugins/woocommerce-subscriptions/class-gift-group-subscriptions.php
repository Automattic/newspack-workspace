<?php
/**
 * Group plans given as gifts: the giver pays for the seats, and the recipient owns
 * the group once they start the gift.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Gift group subscriptions.
 *
 * Until its recipient starts it, a group gift belongs to the giver, as every gift does,
 * but nobody manages it. Starting it hands the subscription to the recipient, who then
 * owns the group as its buyer would. The giver keeps their view of the gift, and the
 * order they paid with stays theirs.
 */
final class Gift_Group_Subscriptions {
	/**
	 * Subscription meta holding the giver's user ID once the gift is handed to its
	 * recipient, since the customer is the recipient from then on.
	 */
	const META_GIVER = '_newspack_gift_giver';

	/**
	 * Key of the entry in the "Subscription actions" dropdown that hands a group gift to
	 * its recipient.
	 */
	const ORDER_ACTION = 'newspack_hand_over_gift';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		\add_filter( 'newspack_group_subscription_managers', [ __CLASS__, 'keep_giver_out' ], 10, 2 );
		\add_filter( 'newspack_group_subscriptions_managed_for_user', [ __CLASS__, 'leave_out_unstarted' ], 10, 2 );
		\add_filter( 'newspack_group_subscription_name_from_billing', [ __CLASS__, 'skip_name_from_billing' ], 10, 2 );
		\add_filter( 'user_has_cap', [ __CLASS__, 'let_giver_view_gift' ], 20, 3 );
		\add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_giver_exporter' ] );
		\add_filter( 'woocommerce_privacy_export_subscription_personal_data_props', [ __CLASS__, 'keep_price_out_of_export' ], 10, 2 );
		\add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_order_action' ], 10, 2 );
		\add_action( 'woocommerce_order_action_' . self::ORDER_ACTION, [ __CLASS__, 'hand_over_from_admin' ] );
		\add_action( 'woocommerce_process_shop_order_meta', [ __CLASS__, 'keep_recipient_on_admin_save' ], 49 );
	}

	/**
	 * Whether group plans can be given: the group page the recipient manages them from
	 * has to exist.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return Group_Subscription_MyAccount::is_group_page_available();
	}

	/**
	 * Whether a gift has been handed to its recipient.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function is_handed_over( \WC_Subscription $subscription ): bool {
		return '' !== (string) $subscription->get_meta( self::META_GIVER );
	}

	/**
	 * The user ID of the reader who bought a gift.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return int
	 */
	public static function get_giver_id( \WC_Subscription $subscription ): int {
		return self::is_handed_over( $subscription ) ? (int) $subscription->get_meta( self::META_GIVER ) : (int) $subscription->get_customer_id();
	}

	/**
	 * The record holding the giver's billing details: the gift itself, or once it is
	 * handed over, the order the giver paid with. Null when that order is gone, or when
	 * the giver's data was erased from a handed-over gift.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return \WC_Subscription|\WC_Order|null
	 */
	public static function get_giver_record( \WC_Subscription $subscription ): \WC_Subscription|\WC_Order|null {
		if ( ! self::is_handed_over( $subscription ) ) {
			return $subscription;
		}
		if ( ! self::get_giver_id( $subscription ) ) {
			return null;
		}
		$order = $subscription->get_parent();
		return $order ? $order : null;
	}

	/**
	 * Gifts a reader bought that were handed to their recipients.
	 *
	 * @param int $user_id Reader.
	 * @return \WC_Subscription[] Keyed by ID.
	 */
	public static function get_handed_over_gifts( int $user_id ): array {
		if ( ! $user_id || ! function_exists( 'wcs_get_subscriptions' ) ) {
			return [];
		}
		return (array) \wcs_get_subscriptions(
			[
				'subscriptions_per_page' => -1,
				'subscription_status'    => 'any',
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::META_GIVER,
						'value' => (string) $user_id,
					],
					[
						'key'   => Gift_Subscriptions::META_GIFT,
						'value' => '1',
					],
				],
			]
		);
	}

	/**
	 * Clear what a subscription holds about its customer beyond their billing details:
	 * the shipping address, IP address and browser.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 */
	private static function clear_customer_details( \WC_Subscription $subscription ): void {
		foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode', 'state', 'country', 'phone' ] as $field ) {
			$subscription->{ 'set_shipping_' . $field }( '' );
		}
		$subscription->set_customer_ip_address( '' );
		$subscription->set_customer_user_agent( '' );
	}

	/**
	 * Erase what a handed-over gift holds about the reader who bought it: their note,
	 * and the link to their account, so they no longer see the gift or hear about it.
	 * Handing it over already cleared their shipping address, IP address and browser.
	 * The recipient keeps the group, its billing details and the gift's dates. The order
	 * the giver paid with is theirs, and WooCommerce erases it with their orders.
	 *
	 * @param \WC_Subscription $subscription Handed-over gift.
	 */
	public static function erase_giver_data( \WC_Subscription $subscription ): void {
		if ( ! self::is_handed_over( $subscription ) ) {
			return;
		}
		$subscription->update_meta_data( self::META_GIVER, 0 );
		$subscription->update_meta_data( Gift_Subscriptions::META_BUYER_DELETED, time() );
		$subscription->delete_meta_data( Gift_Subscriptions::META_NOTE );
		$subscription->save();
		Gift_Subscriptions::flush_cache();
	}

	/**
	 * Erase the owner's details from a handed-over gift: their billing and shipping
	 * details, IP address and browser. They stay its customer, so the group keeps running
	 * and they can still manage it, as the gift was paid for by someone else.
	 *
	 * @param \WC_Subscription $subscription Handed-over gift.
	 */
	public static function erase_owner_data( \WC_Subscription $subscription ): void {
		if ( ! self::is_handed_over( $subscription ) ) {
			return;
		}
		foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode', 'state', 'country', 'phone', 'email' ] as $field ) {
			$subscription->{ 'set_billing_' . $field }( '' );
		}
		self::clear_customer_details( $subscription );
		$subscription->save();
	}

	/**
	 * Add the exporter for group gifts a reader gave that were handed to their recipients.
	 * WooCommerce Subscriptions' own exporter finds subscriptions by their customer, who
	 * is the recipient once a group gift is handed over, and its query can't be filtered.
	 *
	 * @param array $exporters Personal data exporters.
	 * @return array
	 */
	public static function register_giver_exporter( $exporters ) {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters['newspack-gift-group-subscriptions-given'] = [
			'exporter_friendly_name' => __( 'Group gift subscriptions given', 'newspack-plugin' ),
			'callback'               => [ __CLASS__, 'export_giver_data' ],
		];
		return $exporters;
	}

	/**
	 * Leave what the giver paid out of the export of the reader who owns a handed-over gift.
	 *
	 * @param array                  $props        Labels of the properties to export, by property.
	 * @param \WC_Subscription|mixed $subscription Subscription being exported.
	 * @return array
	 */
	public static function keep_price_out_of_export( $props, $subscription = null ) {
		if ( is_array( $props ) && Gift_Subscriptions::is_gift( $subscription ) && self::is_handed_over( $subscription ) ) {
			unset( $props['total'] );
		}
		return $props;
	}

	/**
	 * Export what the group gifts a reader gave, once handed over, hold about them.
	 *
	 * @param string $email_address Email address of the person to export.
	 * @param int    $page          Page of results, unused: every gift is exported at once.
	 * @return array Exporter response.
	 */
	public static function export_giver_data( $email_address, $page = 1 ): array {
		$user = \get_user_by( 'email', (string) $email_address );
		$data = [];
		foreach ( $user ? self::get_handed_over_gifts( (int) $user->ID ) : [] as $gift ) {
			$items = [];
			foreach ( $gift->get_items() as $item ) {
				$items[] = $item->get_name() . ' x ' . $item->get_quantity();
			}
			$created = $gift->get_date_created();
			$fields  = [
				[ __( 'Subscription Number', 'newspack-plugin' ), (string) $gift->get_order_number() ],
				[ __( 'Created Date', 'newspack-plugin' ), $created ? \wc_format_datetime( $created, \get_option( 'date_format' ) . ', ' . \get_option( 'time_format' ) ) : '' ],
				[ __( 'Subscription Items', 'newspack-plugin' ), implode( ', ', $items ) ],
				[ __( 'Gift note', 'newspack-plugin' ), (string) $gift->get_meta( Gift_Subscriptions::META_NOTE ) ],
			];
			$values  = [];
			foreach ( $fields as [ $name, $value ] ) {
				if ( '' !== $value ) {
					$values[] = [
						'name'  => $name,
						'value' => $value,
					];
				}
			}
			$data[] = [
				'group_id'    => 'newspack_gift_group_subscriptions_given',
				'group_label' => __( 'Group gift subscriptions given', 'newspack-plugin' ),
				'item_id'     => 'subscription-' . $gift->get_id(),
				'data'        => $values,
			];
		}
		return [
			'data' => $data,
			'done' => true,
		];
	}

	/**
	 * Make the recipient of a group gift its owner: the customer, with their own billing
	 * details, and no payment method on record. What described the giver as its customer,
	 * the shipping address, IP address and browser, goes. Nothing else in the group
	 * changes, since nobody could manage it before.
	 *
	 * @param \WC_Subscription $subscription Gift, just started.
	 * @return bool Whether it was handed over.
	 */
	public static function hand_over( \WC_Subscription $subscription ): bool {
		if ( ! Gift_Subscriptions::is_gift( $subscription ) || self::is_handed_over( $subscription ) || ! Group_Subscription::is_group( $subscription ) ) {
			return false;
		}
		$recipient = \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) );
		if ( ! $recipient ) {
			self::note_failed_hand_over( $subscription, 'the recipient has no account' );
			return false;
		}
		$giver_id = (int) $subscription->get_customer_id();
		$billing  = Group_Subscription::get_owner_billing( $recipient );
		$previous = [];
		foreach ( array_keys( $billing ) as $field ) {
			$previous[ $field ] = (string) $subscription->{ 'get_billing_' . $field }();
		}
		try {
			foreach ( $billing as $field => $value ) {
				$subscription->{ 'set_billing_' . $field }( $value );
			}
		} catch ( \WC_Data_Exception $e ) {
			foreach ( $previous as $field => $value ) {
				$subscription->{ 'set_billing_' . $field }( $value );
			}
			self::note_failed_hand_over( $subscription, $e->getMessage() );
			return false;
		}
		self::clear_customer_details( $subscription );
		$subscription->set_customer_id( $recipient->ID );
		if ( '' !== (string) $subscription->get_payment_method() ) {
			$subscription->set_payment_method( '' );
		}
		$subscription->update_meta_data( self::META_GIVER, $giver_id );
		$subscription->add_order_note(
			sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'The recipient now owns the %s.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			)
		);
		$subscription->save();
		Group_Subscription::reset_cache();
		Gift_Subscriptions::flush_cache();
		foreach ( array_filter( [ $giver_id, $recipient->ID ] ) as $user_id ) {
			Reader_Activation\Contact_Sync::schedule_sync( $user_id, sprintf( 'Gift group subscription %d handed to its recipient.', $subscription->get_id() ), 0 );
		}
		return true;
	}

	/**
	 * Whether an admin can hand a group gift to its recipient: it has started, but it
	 * wasn't handed over.
	 *
	 * @param mixed $subscription The object to check.
	 * @return bool
	 */
	public static function can_hand_over( $subscription ): bool {
		return $subscription instanceof \WC_Subscription
			&& Gift_Subscriptions::is_gift( $subscription )
			&& Group_Subscription::is_group( $subscription )
			&& (bool) $subscription->get_meta( Gift_Subscriptions::META_OPENED )
			&& ! self::is_handed_over( $subscription );
	}

	/**
	 * Offer the hand-over in the "Subscription actions" dropdown of a started group gift
	 * that wasn't handed over.
	 *
	 * @param array          $actions Order actions, keyed by action.
	 * @param \WC_Order|null $order   The order or subscription being edited.
	 * @return array
	 */
	public static function add_order_action( $actions, $order = null ) {
		if ( is_array( $actions ) && self::can_hand_over( $order ) ) {
			$actions[ self::ORDER_ACTION ] = __( 'Hand the Gift to Its Recipient', 'newspack-plugin' );
		}
		return $actions;
	}

	/**
	 * Hand a started group gift to its recipient from the "Subscription actions" dropdown.
	 *
	 * @param \WC_Order $subscription The order or subscription being edited.
	 */
	public static function hand_over_from_admin( $subscription ): void {
		// The dropdown hides the action, but the form can still submit it.
		if ( ! self::can_hand_over( $subscription ) ) {
			return;
		}
		$handed_over = self::hand_over( $subscription );
		$subscription->add_order_note(
			$handed_over
				? __( 'Gift handed to its recipient by admin action.', 'newspack-plugin' )
				: __( 'Admin action couldn’t hand the gift to its recipient.', 'newspack-plugin' ),
			0,
			true
		);
	}

	/**
	 * Keep the recipient of a handed-over gift when an admin saves it. Its recipient is
	 * also its customer, which WooCommerce Subscriptions' recipient save refuses: it would
	 * remove the recipient and report an error.
	 *
	 * @param int $order_id ID of the order or subscription being saved.
	 */
	public static function keep_recipient_on_admin_save( $order_id ): void {
		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $order_id ) : null;
		if ( $subscription instanceof \WC_Subscription && self::is_handed_over( $subscription ) ) {
			\remove_action( 'woocommerce_process_shop_order_meta', 'WCSG_Admin::save_subscription_recipient_meta', 50 );
		}
	}

	/**
	 * Give a started group gift that wasn't handed over a new owner: only its recipient
	 * can take it, by having it handed to them, so the giver doesn't stay on as a member.
	 *
	 * @param \WC_Subscription $subscription Started group gift, not handed over.
	 * @param int              $new_owner_id The user taking over the group.
	 * @return true|\WP_Error True on success.
	 */
	public static function hand_over_to_new_owner( \WC_Subscription $subscription, int $new_owner_id ): bool|\WP_Error {
		$label = Group_Subscription::get_label_lower( 'singular' );
		if ( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) !== $new_owner_id ) {
			return new \WP_Error(
				'newspack_group_subscription_change_owner',
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				sprintf( __( 'This %s is a gift, so only its recipient can become its owner.', 'newspack-plugin' ), $label ),
				[ 'status' => 409 ]
			);
		}
		if ( ! self::hand_over( $subscription ) ) {
			return new \WP_Error(
				'newspack_group_subscription_change_owner',
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				sprintf( __( 'The %s couldn’t be handed to the gift’s recipient.', 'newspack-plugin' ), $label ),
				[ 'status' => 500 ]
			);
		}
		return true;
	}

	/**
	 * Record that a started group gift couldn't be handed to its recipient, which leaves
	 * the group with nobody to manage it until an admin hands it over from the
	 * "Subscription actions" dropdown.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $reason       Why, for the log.
	 */
	private static function note_failed_hand_over( \WC_Subscription $subscription, string $reason ): void {
		$subscription->add_order_note(
			sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'The gift started, but its recipient couldn’t be made the owner of the %s, so nobody manages it yet. To try again, choose “Hand the Gift to Its Recipient” in the subscription actions.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			)
		);
		Logger::error( sprintf( 'Gift group subscription %d could not be handed to its recipient: %s', $subscription->get_id(), $reason ) );
	}

	/**
	 * Where a recipient lands once their gift starts: the group page of a group gift,
	 * otherwise the given address.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $fallback     Address for any other gift.
	 * @return string
	 */
	public static function get_started_url( \WC_Subscription $subscription, string $fallback ): string {
		return self::is_handed_over( $subscription ) ? Group_Subscription_MyAccount::get_group_url( $subscription ) : $fallback;
	}

	/**
	 * What the recipient of a group gift can do with it, for the dialogs that start it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string Empty for any other gift, and for a group with no seat to share.
	 */
	public static function get_start_text( \WC_Subscription $subscription ): string {
		if ( ! Group_Subscription::is_group( $subscription ) ) {
			return '';
		}
		$label    = Group_Subscription::get_label_lower( 'singular' );
		$capacity = Group_Subscription::get_member_capacity( $subscription );
		if ( null === $capacity ) {
			/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
			return sprintf( __( 'You can invite as many people as you like to join your %s.', 'newspack-plugin' ), $label );
		}
		$invitees = $capacity - 1;
		if ( $invitees < 1 ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number of people the recipient can invite, 2: lowercase singular group label (e.g. "group", "team"). */
			_n( 'You can invite up to %1$s person to join your %2$s.', 'You can invite up to %1$s people to join your %2$s.', $invitees, 'newspack-plugin' ),
			number_format_i18n( $invitees ),
			$label
		);
	}

	/**
	 * The group details a group gift's page shows a reader, as a group subscription's page
	 * shows them: the seats used, and for its manager once it is handed over, the link to the
	 * group page, after the group's name when it has one of its own, since the plan's name
	 * is already the page's title. The giver sees only the plan's size, since how many
	 * seats are used is the recipient's business. Until the gift is handed over, one seat is
	 * counted as taken, since it is the recipient's.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param int              $user_id      The reader looking at it.
	 * @return string Escaped HTML, or an empty string when the gift isn't a group.
	 */
	public static function get_details_line( \WC_Subscription $subscription, int $user_id ): string {
		if ( ! Group_Subscription::is_group( $subscription ) ) {
			return '';
		}
		if ( self::is_handed_over( $subscription ) && Group_Subscription::user_is_manager( $user_id, $subscription ) ) {
			if ( Group_Subscription_Settings::has_name( $subscription ) ) {
				return Group_Subscription_MyAccount::get_group_line( $subscription, $user_id );
			}
			$parts = [ \esc_html( Group_Subscription_MyAccount::get_seats_label( Group_Subscription_MyAccount::get_seats( $subscription ) ) ) ];
			if ( Group_Subscription_MyAccount::is_group_page_available() ) {
				$parts[] = sprintf(
					'<a href="%1$s" class="newspack-ui__link newspack-my-account__overview-nowrap">%2$s</a>',
					\esc_url( Group_Subscription_MyAccount::get_group_url( $subscription ) ),
					\esc_html(
						sprintf(
							/* translators: %s: lowercase singular group label, such as "group" or "team" */
							__( 'Manage %s', 'newspack-plugin' ),
							Group_Subscription::get_label_lower( 'singular' )
						)
					)
				);
			}
			return implode( ' <span aria-hidden="true">&middot;</span> ', $parts );
		}
		$seats = Group_Subscription_MyAccount::get_seats( $subscription );
		if ( ! Gift_Subscriptions::is_giver( $subscription, $user_id ) ) {
			if ( ! self::is_handed_over( $subscription ) ) {
				$seats['used'] = max( 1, $seats['used'] );
			}
			return \esc_html( Group_Subscription_MyAccount::get_seats_label( $seats ) );
		}
		$capacity = $seats['capacity'];
		if ( null === $capacity ) {
			return \esc_html__( 'Unlimited seats', 'newspack-plugin' );
		}
		return \esc_html(
			sprintf(
				/* translators: %s: number of seats in the group */
				_n( '%s seat', '%s seats', $capacity, 'newspack-plugin' ),
				number_format_i18n( $capacity )
			)
		);
	}

	/**
	 * Keep the giver from managing a group they gave until it is handed over, after which
	 * they are no longer its customer.
	 *
	 * @param int[]                  $managers     Manager user IDs.
	 * @param \WC_Subscription|mixed $subscription Group subscription.
	 * @return int[]
	 */
	public static function keep_giver_out( $managers, $subscription ): array {
		if ( ! $subscription instanceof \WC_Subscription || ! Gift_Subscriptions::is_gift( $subscription ) || self::is_handed_over( $subscription ) ) {
			return (array) $managers;
		}
		return array_values( array_diff( array_map( 'intval', (array) $managers ), [ (int) $subscription->get_customer_id() ] ) );
	}

	/**
	 * Leave group gifts nobody has started out of the groups their giver manages.
	 *
	 * @param \WC_Subscription[]|int[] $managed Managed group subscriptions or IDs.
	 * @param int                      $user_id User ID.
	 * @return \WC_Subscription[]|int[]
	 */
	public static function leave_out_unstarted( $managed, $user_id ): array {
		return array_values(
			array_filter(
				(array) $managed,
				function ( $item ) {
					$subscription = $item instanceof \WC_Subscription ? $item : WooCommerce_Subscriptions::sanitize_subscription( (int) $item );
					return ! ( $subscription instanceof \WC_Subscription && Gift_Subscriptions::is_gift( $subscription ) && ! self::is_handed_over( $subscription ) );
				}
			)
		);
	}

	/**
	 * Leave a group bought as a gift unnamed, rather than naming it after the giver's
	 * billing details. Its recipient names it.
	 *
	 * @param bool                   $enabled      Whether to name the group.
	 * @param \WC_Subscription|mixed $subscription Subscription created at checkout.
	 * @return bool
	 */
	public static function skip_name_from_billing( $enabled, $subscription ): bool {
		return Gift_Subscriptions::is_gift( $subscription ) ? false : (bool) $enabled;
	}

	/**
	 * Let the giver of a group gift keep seeing it in My Account once it is handed over,
	 * as they could while they were its customer. Only where the gift's own page shows
	 * it, since the stock WooCommerce page would show them the recipient's billing.
	 *
	 * @param array $allcaps The user's capabilities.
	 * @param array $caps    Capabilities asked for.
	 * @param array $args    Capability, user ID, object ID.
	 * @return array
	 */
	public static function let_giver_view_gift( array $allcaps, array $caps, array $args ): array {
		if ( 'view_order' !== ( $caps[0] ?? '' ) || empty( $args[1] ) || empty( $args[2] ) || ! function_exists( 'wcs_is_subscription' ) || ! \wcs_is_subscription( $args[2] ) ) {
			return $allcaps;
		}
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() || ! Group_Subscription_MyAccount::is_v1_my_account_active() ) {
			return $allcaps;
		}
		$subscription = \wcs_get_subscription( $args[2] );
		if ( $subscription && Gift_Subscriptions::is_gift( $subscription ) && self::is_handed_over( $subscription ) && self::get_giver_id( $subscription ) === (int) $args[1] ) {
			$allcaps['view_order'] = true;
		}
		return $allcaps;
	}
}
Gift_Group_Subscriptions::init();
