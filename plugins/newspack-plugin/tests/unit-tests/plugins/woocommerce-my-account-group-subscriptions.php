<?php
/**
 * Tests for how My Account shows a group subscription to its owner and its members.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Invite;
use Newspack\Group_Subscription_MyAccount;
use Newspack\Group_Subscription_Settings;
use Newspack\My_Account_Subscriptions;
use Newspack\My_Account_UI_V1;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';

/**
 * Seats, cards, the group page and the member's subscription page.
 *
 * @group My_Account_Group_Subscriptions
 */
class Newspack_Test_My_Account_Group_Subscriptions extends WP_UnitTestCase {

	/**
	 * Reset the mock subscriptions.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		update_option( 'date_format', 'F j, Y' );
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Reset the mock subscriptions and the group cache.
	 */
	public function tear_down() {
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		Group_Subscription::reset_cache();
		unset( $GLOBALS['newspack_test_is_account_page'] );
		parent::tear_down();
	}

	/**
	 * A reader.
	 *
	 * @param string $name Display name.
	 * @return int User ID.
	 */
	private function create_reader( string $name ): int {
		$user_id = self::factory()->user->create(
			[
				'role'         => 'subscriber',
				'display_name' => $name,
				'user_email'   => strtolower( str_replace( ' ', '.', $name ) ) . '@example.test',
			]
		);
		update_user_meta( $user_id, '_newspack_reader', true );
		return $user_id;
	}

	/**
	 * An active group subscription with a name and a seat limit.
	 *
	 * @param int $owner_id Owner.
	 * @param int $limit    Seats, the owner's included.
	 * @return WC_Subscription
	 */
	private function create_group( int $owner_id, int $limit ): WC_Subscription {
		$subscription = wcs_create_subscription(
			[
				'customer_id'    => $owner_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit', (string) $limit );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Harbor Street Desk' );
		$subscription->save();
		return $subscription;
	}

	/**
	 * Add a member to a group.
	 *
	 * @param WC_Subscription $subscription Group.
	 * @param string          $name         Member's display name.
	 * @return int User ID.
	 */
	private function add_member( WC_Subscription $subscription, string $name ): int {
		$user_id = $this->create_reader( $name );
		add_user_meta( $user_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		Group_Subscription::reset_cache();
		return $user_id;
	}

	/**
	 * Store an invitation on a group.
	 *
	 * @param WC_Subscription $subscription Group.
	 * @param string          $email        Invited address.
	 * @param bool            $expired      Whether it has expired.
	 */
	private function add_invite( WC_Subscription $subscription, string $email, bool $expired = false ): void {
		$invites                        = (array) $subscription->get_meta( Group_Subscription_Invite::META, true );
		$invites[ 'test-key-' . $email ] = [
			'added_by'   => 0,
			'email'      => $email,
			'expiration' => $expired ? time() - HOUR_IN_SECONDS : time() + DAY_IN_SECONDS,
		];
		$subscription->update_meta_data( Group_Subscription_Invite::META, array_filter( $invites ) );
		$subscription->save();
	}

	/**
	 * Render the group page as the given reader.
	 *
	 * @param WC_Subscription $subscription Group.
	 * @param int             $user_id      Reader.
	 * @return string
	 */
	private function render_group_page( WC_Subscription $subscription, int $user_id ): string {
		wp_set_current_user( $user_id );
		ob_start();
		Group_Subscription_MyAccount::render_group_page( $subscription );
		return ob_get_clean();
	}

	/**
	 * The page header, without the dialogs printed after it.
	 *
	 * @param string $html Group page.
	 * @return string
	 */
	private function get_header( string $html ): string {
		return explode( '</header>', $html )[0];
	}

	/**
	 * A pending invitation holds a seat, as it does when the server checks an invite, and an
	 * expired one gives its seat back.
	 */
	public function test_seats_count_the_owner_members_and_pending_invitations() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$this->add_member( $subscription, 'Marcus Bell' );
		$this->add_member( $subscription, 'Tom Okafor' );
		$this->add_invite( $subscription, 'sam.lee@example.test' );
		$this->add_invite( $subscription, 'old.invite@example.test', true );

		$seats = Group_Subscription_MyAccount::get_seats( $subscription );

		$this->assertSame( 4, $seats['used'] );
		$this->assertSame( 2, $seats['free'] );
		$this->assertSame( 3, $seats['people'] );
		$this->assertSame( 1, $seats['pending'] );
		$this->assertSame( '4 of 6 seats used', Group_Subscription_MyAccount::get_seats_label( $seats ) );
	}

	/**
	 * While a seat is free, the group page says how many are left, the primary Invite by
	 * email button works, and the menu no longer offers a separate bulk invite.
	 */
	public function test_group_page_shows_free_seats_and_an_enabled_invite_button() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$this->add_member( $subscription, 'Marcus Bell' );
		$this->add_invite( $subscription, 'sam.lee@example.test' );

		$html = $this->render_group_page( $subscription, $owner_id );

		$this->assertStringContainsString( '>3 of 6 seats used</p>', $html );
		$this->assertMatchesRegularExpression( '#>\s*3 left\s*</p>#', $html );
		$this->assertStringContainsString( '2 members and 1 pending invitation.', $html );
		$this->assertMatchesRegularExpression( '#<button\s+type="button"\s+class="newspack-ui__button newspack-ui__button--primary[^"]*newspack-my-account__subscription--invite"\s*>\s*Invite by email#', $this->get_header( $html ) );
		$this->assertStringNotContainsString( 'invite-bulk', $html );
		$this->assertStringNotContainsString( 'Invite in bulk', $html );
		$this->assertStringContainsString( 'You can invite 3 more people.', $html );
	}

	/**
	 * A full group says so in words, with a meter in the default color, keeps Invite by
	 * email focusable but unavailable, and its modal explains the seat limit.
	 */
	public function test_full_group_says_it_is_full_without_a_warning_color() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 3 );
		$this->add_member( $subscription, 'Marcus Bell' );
		$this->add_invite( $subscription, 'sam.lee@example.test' );

		$html   = $this->render_group_page( $subscription, $owner_id );
		$header = $this->get_header( $html );

		$this->assertStringContainsString( '>3 of 3 seats used</p>', $html );
		$this->assertStringContainsString( 'Remove a member or cancel an invitation to free a seat.', $html );
		$this->assertDoesNotMatchRegularExpression( '#>\s*\d+ left\s*</p>#', $html );
		$this->assertStringContainsString( 'class="newspack-ui__meter"', $html );
		$this->assertStringNotContainsString( 'newspack-ui__meter--', $html );
		$this->assertMatchesRegularExpression( '#aria-disabled="true"\s+aria-describedby="newspack-my-account__group-seats__hint"#', $header );
		$this->assertStringContainsString( 'This group has reached its seat limit.', $html );
		$this->assertDoesNotMatchRegularExpression( '/<textarea[^>]*name="newspack-group-subscription-invite-email"/', $html );
		$this->assertStringNotContainsString( 'You can invite', $html );
	}

	/**
	 * Each row's menu is named for the person or address it acts on, so a screen reader
	 * doesn't hear the same name on every row.
	 */
	public function test_row_menus_are_named_for_their_row() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$this->add_member( $subscription, 'Marcus Bell' );
		$this->add_invite( $subscription, 'sam.lee@example.test' );

		$html = $this->render_group_page( $subscription, $owner_id );

		$this->assertMatchesRegularExpression( '#<span class="screen-reader-text">\s*Actions for Marcus Bell\s*</span>#', $html );
		$this->assertMatchesRegularExpression( '#<span class="screen-reader-text">\s*Actions for sam\.lee@example\.test\s*</span>#', $html );
		$this->assertStringNotContainsString( '>More</span>', $html );
	}

	/**
	 * The owner's card line reports the seats and links to the group; a member's says who
	 * shares it with them, offers nothing to manage, and the card only offers to view.
	 */
	public function test_card_line_and_action_follow_what_the_reader_can_do() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$member_id    = $this->add_member( $subscription, 'Tom Okafor' );

		$owner_line  = Group_Subscription_MyAccount::get_group_line( $subscription, $owner_id );
		$member_line = Group_Subscription_MyAccount::get_group_line( $subscription, $member_id );

		$this->assertStringStartsWith( '<bdi>Harbor Street Desk</bdi>: 2 of 6 seats used', $owner_line );
		$this->assertStringContainsString( '>Manage group</a>', $owner_line );
		$this->assertSame( 'Shared by Olivia Grant', $member_line );
		$this->assertStringNotContainsString( 'Manage group', $member_line );
		$this->assertSame( 'Manage subscription', My_Account_Subscriptions::get_card_action_label( $subscription, $owner_id ) );
		$this->assertSame( 'View subscription', My_Account_Subscriptions::get_card_action_label( $subscription, $member_id ) );
	}

	/**
	 * Cancelling a group the owner shares tells them the others lose access too; with
	 * nobody to share it with, the usual sentence stays.
	 */
	public function test_cancel_dialog_names_the_members_who_lose_access() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$shared       = $this->create_group( $owner_id, 6 );
		$alone        = $this->create_group( $owner_id, 6 );
		$this->add_member( $shared, 'Marcus Bell' );
		$this->add_member( $shared, 'Tom Okafor' );
		wp_set_current_user( $owner_id );

		$this->assertSame( 'After that, you and the 2 other members of Harbor Street Desk lose access unless you renew.', My_Account_UI_V1::get_cancel_access_sentence( $shared ) );
		$this->assertSame( 'After that, your access ends unless you renew.', My_Account_UI_V1::get_cancel_access_sentence( $alone ) );

		// An owner with no seat has no access of their own to lose.
		Group_Subscription::set_owner_seat( $shared, false );
		$this->assertSame( 'After that, the 2 members of Harbor Street Desk lose access unless you renew.', My_Account_UI_V1::get_cancel_access_sentence( $shared ) );
	}

	/**
	 * The picker counts a pending invitation as a used seat, so it agrees with the group
	 * page and never shows a free seat the next invite would be refused.
	 */
	public function test_picker_counts_pending_invitations() {
		$owner_id = $this->create_reader( 'Olivia Grant' );
		$full     = $this->create_group( $owner_id, 2 );
		$empty    = $this->create_group( $owner_id, 5 );
		$this->add_invite( $full, 'sam.lee@example.test' );
		wp_set_current_user( $owner_id );

		ob_start();
		Group_Subscription_MyAccount::render_group_picker( [ $full, $empty ] );
		$html = ob_get_clean();

		$this->assertStringContainsString( '>2 of 2 seats used<', $html );
		$this->assertStringContainsString( '>1 of 5 seats used<', $html );
		$this->assertStringContainsString( 'Pick a group to manage its members.', $html );
	}

	/**
	 * A member's subscription page leads with the facts and ends with a Leave card; the
	 * header no longer carries the leave button.
	 */
	public function test_member_page_puts_leaving_in_a_card_after_the_details() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$member_id    = $this->add_member( $subscription, 'Tom Okafor' );
		wp_set_current_user( $member_id );

		ob_start();
		load_template(
			dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/templates/v1/subscription-header.php',
			false,
			[
				'actions'      => [],
				'subscription' => $subscription,
			]
		);
		$header = ob_get_clean();
		$details = static function ( WC_Subscription $subscription ): void {
			include dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/templates/v1/subscription-details.php';
		};
		add_action( 'woocommerce_subscription_details_table', $details );
		$render_page = static function ( WC_Subscription $subscription ): string {
			ob_start();
			include dirname( __DIR__, 3 ) . '/includes/plugins/woocommerce/my-account/templates/v1/view-subscription.php';
			return ob_get_clean();
		};
		$page        = $render_page( $subscription );
		remove_action( 'woocommerce_subscription_details_table', $details );

		$this->assertStringNotContainsString( 'newspack-my-account__subscription--leave-group', explode( '</header>', $header )[0] );
		$this->assertStringContainsString( 'id="newspack-my-account__confirm-leave-group"', $header );
		$this->assertGreaterThan( (int) strpos( $page, 'subscription_details' ), (int) strpos( $page, 'id="leave-group"' ) );
		$this->assertMatchesRegularExpression( '#<td>\s*Group owner\s*</td>#', $page );
		$this->assertMatchesRegularExpression( '#<section id="leave-group" class="newspack-my-account__settings-row[^"]*">.*<h2 class="newspack-ui__font--m">Leave group</h2>.*Your access ends as soon as you leave\..*newspack-ui__button--destructive newspack-ui__button--outline newspack-ui__button--small newspack-my-account__subscription--leave-group#s', $page );
	}

	/**
	 * The hint under the count explains pending invitations only when there are some, and
	 * a full group gets the advice for what it holds.
	 */
	public function test_seats_hint_follows_what_holds_the_seats() {
		$seats = [
			'used'     => 5,
			'capacity' => 6,
			'free'     => 1,
			'people'   => 4,
			'members'  => 3,
			'pending'  => 1,
		];
		$full  = array_merge( $seats, [ 'free' => 0 ] );

		$this->assertSame( "4 members and 1 pending invitation. An invitation holds a seat until it's accepted, canceled or expires.", Group_Subscription_MyAccount::get_seats_hint( $seats ) );
		$this->assertSame( 83, Group_Subscription_MyAccount::get_seats_fill( $seats ) );
		$this->assertSame( '', Group_Subscription_MyAccount::get_seats_hint( array_merge( $seats, [ 'pending' => 0 ] ) ) );
		$this->assertSame( 'Remove a member or cancel an invitation to free a seat.', Group_Subscription_MyAccount::get_seats_hint( $full ) );
		$this->assertSame( 100, Group_Subscription_MyAccount::get_seats_fill( $full ) );
	}

	/**
	 * A full group is only told about what it has to give up or add: an invitation to
	 * cancel, a member to remove, or seats to buy. A group with none of those is only told
	 * it's full.
	 *
	 * @dataProvider full_group_advice
	 *
	 * @param int    $members          Members besides the owner.
	 * @param int    $pending          Pending invitations.
	 * @param bool   $can_change_seats Whether the reader can add seats.
	 * @param string $advice           The expected advice.
	 * @param string $hint             The expected seats box hint.
	 */
	public function test_full_group_advice_offers_only_what_the_group_has( int $members, int $pending, bool $can_change_seats, string $advice, string $hint ) {
		$seats = [
			'used'     => 1 + $members + $pending,
			'capacity' => 1 + $members + $pending,
			'free'     => 0,
			'people'   => 1 + $members,
			'members'  => $members,
			'pending'  => $pending,
		];

		$this->assertSame( $advice, Group_Subscription_MyAccount::get_free_seat_advice( $seats, $can_change_seats ) );
		$this->assertSame( $hint, Group_Subscription_MyAccount::get_seats_hint( $seats, $can_change_seats ) );
	}

	/**
	 * Full groups and the advice each gets.
	 *
	 * @return array[]
	 */
	public function full_group_advice(): array {
		return [
			'members and invitations'    => [ 2, 1, true, 'Remove a member or cancel an invitation to free a seat.', 'Remove a member or cancel an invitation to free a seat.' ],
			'invitations only'           => [ 0, 1, true, 'Cancel an invitation to free a seat.', 'Cancel an invitation to free a seat.' ],
			'members only'               => [ 2, 0, true, 'Remove a member to free a seat.', 'Remove a member to free a seat.' ],
			'owner alone, can add seats' => [ 0, 0, true, 'Add seats to invite more people.', 'Add seats to invite more people.' ],
			'owner alone, fixed seats'   => [ 0, 0, false, '', 'This group has reached its seat limit.' ],
		];
	}

	/**
	 * The invite error for a full group says it's full, then what would make room, so a
	 * group of one with nobody to remove isn't told to remove a member.
	 */
	public function test_seat_limit_message_matches_the_group() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$alone        = $this->create_group( $owner_id, 1 );
		$with_members = $this->create_group( $owner_id, 2 );
		$this->add_member( $with_members, 'Marcus Bell' );

		$this->assertSame( 'This group has reached its seat limit.', Group_Subscription_MyAccount::get_seat_limit_message( $alone, $owner_id ) );
		$this->assertSame( 'This group has reached its seat limit. Remove a member to free a seat.', Group_Subscription_MyAccount::get_seat_limit_message( $with_members, $owner_id ) );
		$this->assertSame( 'This group has reached its seat limit. Remove a member to free a seat.', Group_Subscription_Invite::generate_invite( $with_members, 'sam.lee@example.test', false )->get_error_message() );
	}

	/**
	 * A member promoted to manager sees the seats and the way to the group page, as the
	 * owner does, not the member's "Shared by" line. The group's name already titles the
	 * subscription for them, so the line leaves it out.
	 */
	public function test_promoted_manager_sees_seats_and_the_group_link() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$manager_id   = $this->add_member( $subscription, 'Priya Natarajan' );
		Group_Subscription::add_manager( $subscription, $manager_id );
		Group_Subscription::reset_cache();

		$manager_line = Group_Subscription_MyAccount::get_group_line( $subscription, $manager_id );

		$this->assertStringStartsWith( '2 of 6 seats used', $manager_line );
		$this->assertStringContainsString( '>Manage group</a>', $manager_line );
		$this->assertStringNotContainsString( 'Shared by', $manager_line );
		$this->assertStringNotContainsString( 'Harbor Street Desk', $manager_line );
	}

	/**
	 * A member knows a group subscription by the name its group was given, and so does a member
	 * promoted to manager. The owner who pays for it keeps the subscription's own name, even
	 * when they hold member meta too, and so does anyone outside the group. A group that was
	 * never named leaves the title to the subscription's own name, whether or not its product
	 * still exists.
	 *
	 * @dataProvider subscription_titles
	 *
	 * @param string $reader         Who reads the subscription: owner, owner-member, member, manager or stranger.
	 * @param string $group_name     The name the group was given.
	 * @param bool   $product_exists Whether the subscription's product still exists.
	 * @param string $title          The name the reader sees.
	 */
	public function test_subscription_title_follows_who_is_reading( string $reader, string $group_name, bool $product_exists, string $title ) {
		global $products_database;
		$product_id = 9101;
		if ( $product_exists ) {
			$products_database[ $product_id ] = new WC_Product(
				[
					'id'   => $product_id,
					'name' => 'Weekend Print Edition',
				]
			);
		}
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = wcs_create_subscription(
			[
				'customer_id'    => $owner_id,
				'status'         => 'active',
				'billing_period' => 'month',
				'items'          => [
					new WC_Order_Item_Product(
						[
							'product_id' => $product_id,
							'name'       => 'Weekend Print Edition - Monthly',
						]
					),
				],
			]
		);
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit', '6' );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', $group_name );
		$subscription->save();
		$reader_id = $owner_id;
		if ( 'stranger' === $reader ) {
			$reader_id = $this->create_reader( 'Jo Park' );
		} elseif ( 'owner-member' === $reader ) {
			add_user_meta( $owner_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
			Group_Subscription::reset_cache();
		} elseif ( 'owner' !== $reader ) {
			$reader_id = $this->add_member( $subscription, 'Tom Okafor' );
		}
		if ( 'manager' === $reader ) {
			Group_Subscription::add_manager( $subscription, $reader_id );
			Group_Subscription::reset_cache();
		}

		$this->assertSame( $title, My_Account_Subscriptions::get_name( $subscription, $reader_id ) );
		$this->assertSame( 'Weekend Print Edition - Monthly', My_Account_Subscriptions::get_name( $subscription ) );
	}

	/**
	 * The group page's menu shows "Manage" and names the group for screen readers, in the
	 * site's own word for a group.
	 */
	public function test_group_menu_shows_manage_and_names_the_group() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );

		$header = $this->get_header( $this->render_group_page( $subscription, $owner_id ) );

		$this->assertMatchesRegularExpression( '#__dropdown__toggle" aria-expanded="false" aria-label="Manage group">\s*Manage\s*<svg#', $header );
	}

	/**
	 * A rename made through the settings filter reaches the member's title, as it reaches the
	 * owner's line about the group.
	 */
	public function test_member_title_follows_a_renamed_group() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$member_id    = $this->add_member( $subscription, 'Tom Okafor' );
		$rename       = static function ( $settings ) {
			$settings['name'] = 'Harbor Street Newsroom';
			return $settings;
		};
		add_filter( 'newspack_group_subscription_settings', $rename );

		$member_title = My_Account_Subscriptions::get_name( $subscription, $member_id );
		$owner_line   = Group_Subscription_MyAccount::get_group_line( $subscription, $owner_id );

		remove_filter( 'newspack_group_subscription_settings', $rename );
		$this->assertSame( 'Harbor Street Newsroom', $member_title );
		$this->assertStringStartsWith( '<bdi>Harbor Street Newsroom</bdi>', $owner_line );
	}

	/**
	 * Readers, group names, whether the product still exists, and the title each reader sees.
	 *
	 * @return array
	 */
	public function subscription_titles(): array {
		return [
			'member of a named group'                => [ 'member', 'Harbor Street Desk', true, 'Harbor Street Desk' ],
			'member of an unnamed group'             => [ 'member', '', true, 'Weekend Print Edition - Monthly' ],
			'member of an unnamed group, no product' => [ 'member', '', false, 'Weekend Print Edition - Monthly' ],
			'manager promoted from the group'        => [ 'manager', 'Harbor Street Desk', true, 'Harbor Street Desk' ],
			'owner'                                  => [ 'owner', 'Harbor Street Desk', true, 'Weekend Print Edition - Monthly' ],
			'owner who also holds member meta'       => [ 'owner-member', 'Harbor Street Desk', true, 'Weekend Print Edition - Monthly' ],
			'reader outside the group'               => [ 'stranger', 'Harbor Street Desk', true, 'Weekend Print Edition - Monthly' ],
		];
	}

	/**
	 * The page's free seats run out at the same moment the server starts refusing invitations,
	 * and come back together. A per-seat subscription of one seat is no group at all, so it
	 * refuses invitations outright.
	 */
	public function test_free_seats_match_the_invite_gate() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 3 );
		$this->add_member( $subscription, 'Marcus Bell' );

		$first  = Group_Subscription_Invite::generate_invite( $subscription, 'sam.lee@example.test', false );
		$second = Group_Subscription_Invite::generate_invite( $subscription, 'ana.ruiz@example.test', false );
		$full   = Group_Subscription_MyAccount::get_seats( $subscription );
		Group_Subscription_Invite::cancel_invite( $subscription, 'sam.lee@example.test' );
		$freed = Group_Subscription_MyAccount::get_seats( $subscription );
		$again = Group_Subscription_Invite::generate_invite( $subscription, 'ana.ruiz@example.test', false );

		$this->assertNotWPError( $first );
		$this->assertSame( 'newspack_group_subscription_invite_limit_reached', $second->get_error_code() );
		$this->assertSame( 0, $full['free'] );
		$this->assertTrue( Group_Subscription_MyAccount::is_full( $full ) );
		$this->assertSame( 1, $freed['free'] );
		$this->assertNotWPError( $again );

		wc_create_mock_product(
			[
				'id'   => 9801,
				'meta' => [
					Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled'      => 'yes',
					Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'pricing_mode' => Group_Subscription_Settings::PRICING_MODE_PER_SEAT,
				],
			]
		);
		$one_seat = wcs_create_subscription(
			[
				'customer_id' => $owner_id,
				'status'      => 'active',
			]
		);
		$one_seat->add_item(
			new WC_Order_Item_Product(
				[
					'product_id' => 9801,
					'quantity'   => 1,
				]
			)
		);
		$one_seat->save();

		$refused = Group_Subscription_Invite::generate_invite( $one_seat, 'sam.lee@example.test', false );

		$this->assertSame( 'newspack_group_subscription_invite_invalid_subscription', $refused->get_error_code() );
		$this->assertTrue( Group_Subscription_MyAccount::is_full( Group_Subscription_MyAccount::get_seats( $one_seat ) ) );
	}

	/**
	 * A group page links back to the picker only for someone with more than one group to pick
	 * from, and a member who can't manage the group gets no link to it.
	 */
	public function test_group_page_back_link_needs_a_second_group() {
		$owner_id  = $this->create_reader( 'Olivia Grant' );
		$first     = $this->create_group( $owner_id, 6 );
		$member_id = $this->add_member( $first, 'Tom Okafor' );
		wp_set_current_user( $owner_id );

		$with_one = My_Account_UI_V1::get_page_back_link( Group_Subscription_MyAccount::GROUP_ENDPOINT, $first->get_id() );
		$this->create_group( $owner_id, 6 );
		$with_two = My_Account_UI_V1::get_page_back_link( Group_Subscription_MyAccount::GROUP_ENDPOINT, $first->get_id() );
		wp_set_current_user( $member_id );
		$as_member = My_Account_UI_V1::get_page_back_link( Group_Subscription_MyAccount::GROUP_ENDPOINT, $first->get_id() );

		$this->assertNull( $with_one );
		$this->assertSame( 'Back to groups', $with_two['label'] );
		$this->assertStringContainsString( Group_Subscription_MyAccount::GROUP_ENDPOINT, $with_two['url'] );
		$this->assertNull( $as_member );
	}

	/**
	 * A member opens the owner's subscription through the read capability the group grants
	 * on account pages, and gets the same link back to the subscriptions.
	 */
	public function test_member_subscription_page_links_back_to_subscriptions() {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 6 );
		$subscription->add_item( new WC_Order_Item_Product( [ 'product_id' => 9802 ] ) );
		$subscription->save();
		$member_id = $this->add_member( $subscription, 'Tom Okafor' );
		// A second subscription, because a reader with only one has no list to go back to.
		wcs_create_subscription(
			[
				'customer_id'    => $member_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
		$GLOBALS['newspack_test_is_account_page'] = true;
		$with_subscriptions                       = function ( $items ) {
			return $items + [ 'subscriptions' => 'Subscriptions' ];
		};
		add_filter( 'newspack_test_wc_account_menu_items', $with_subscriptions );
		add_filter( 'map_meta_cap', [ Group_Subscription_MyAccount::class, 'grant_group_member_view_order_cap' ], 15, 4 );
		wp_set_current_user( $member_id );

		$back_link = My_Account_UI_V1::get_page_back_link( 'view-subscription', $subscription->get_id() );
		remove_filter( 'map_meta_cap', [ Group_Subscription_MyAccount::class, 'grant_group_member_view_order_cap' ], 15 );
		remove_filter( 'newspack_test_wc_account_menu_items', $with_subscriptions );

		$this->assertSame( 'Back to subscriptions', $back_link['label'] ?? null );
		$this->assertSame( wc_get_account_endpoint_url( 'subscriptions' ), $back_link['url'] );
	}

	/**
	 * The member search only appears once the members table has 11 rows, the owner's included.
	 *
	 * @dataProvider member_counts
	 *
	 * @param int  $people      People in the group, the owner included.
	 * @param bool $has_search  Whether the members search is shown.
	 */
	public function test_member_search_needs_eleven_people( int $people, bool $has_search ) {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 40 );
		for ( $i = 1; $i < $people; $i++ ) {
			$this->add_member( $subscription, 'Reader Number ' . chr( 96 + $i ) );
		}

		$html = $this->render_group_page( $subscription, $owner_id );

		$this->assertSame( $has_search, false !== strpos( $html, 'group_subscription__search-members' ) );
	}

	/**
	 * Member counts either side of the search threshold.
	 *
	 * @return array
	 */
	public function member_counts(): array {
		return [
			'owner and one member' => [ 2, false ],
			'ten people'           => [ 10, false ],
			'eleven people'        => [ 11, true ],
		];
	}

	/**
	 * The invitations search follows the invitations table the same way.
	 *
	 * @dataProvider invitation_counts
	 *
	 * @param int  $invites    Invitations stored on the group.
	 * @param int  $expired    How many of them have expired.
	 * @param bool $has_search Whether the invitations search is shown.
	 */
	public function test_invitation_search_needs_eleven_invitations( int $invites, int $expired, bool $has_search ) {
		$owner_id     = $this->create_reader( 'Olivia Grant' );
		$subscription = $this->create_group( $owner_id, 40 );
		for ( $i = 1; $i <= $invites; $i++ ) {
			$this->add_invite( $subscription, 'invitee.' . $i . '@example.test', $i <= $expired );
		}

		$html = $this->render_group_page( $subscription, $owner_id );

		$this->assertSame( $has_search, false !== strpos( $html, 'group_subscription__search-invites' ) );
		$this->assertFalse( strpos( $html, 'group_subscription__search-members' ) );
	}

	/**
	 * Invitation counts either side of the search threshold.
	 *
	 * @return array
	 */
	public function invitation_counts(): array {
		return [
			'ten invitations'                 => [ 10, 0, false ],
			'eleven invitations, one expired' => [ 11, 1, true ],
		];
	}
}
