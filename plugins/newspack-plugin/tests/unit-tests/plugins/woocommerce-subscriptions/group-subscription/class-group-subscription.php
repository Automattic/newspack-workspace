<?php
/**
 * Tests for Group_Subscription member-count helpers.
 *
 * @package Newspack\Tests
 * @group WooCommerce_Subscriptions_Integration
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Group_Subscription_Invite;

/**
 * Test Group_Subscription member counting (managers/owner are counted as members).
 */
class Test_Group_Subscription extends WP_UnitTestCase {

	/**
	 * Track created user IDs for cleanup.
	 *
	 * @var int[]
	 */
	private $user_ids = [];

	/**
	 * Set up test fixtures.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		// Include WC mocks.
		require_once dirname( __DIR__, 4 ) . '/mocks/wc-mocks.php';
	}

	/**
	 * Set up: reset subscriptions and products databases.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		$this->user_ids         = [];
	}

	/**
	 * Tear down: reset subscriptions and products databases and delete users.
	 */
	public function tear_down() {
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}
		$this->user_ids = [];
		remove_role( 'test_custom_reader' );
		parent::tear_down();
	}

	/**
	 * Create a reader user and track it for cleanup.
	 *
	 * @return int The new user ID.
	 */
	private function create_reader_user(): int {
		$user_id = wp_insert_user(
			[
				'user_login' => 'reader-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'reader-' . wp_generate_password( 6, false ) . '@test.com',
				'role'       => 'subscriber',
			]
		);
		if ( ! is_wp_error( $user_id ) ) {
			update_user_meta( $user_id, '_newspack_reader', true );
			$this->user_ids[] = $user_id;
		}
		return $user_id;
	}

	/**
	 * Create a user with a specific role (no reader meta) and track it for cleanup.
	 *
	 * @param string $role Role slug.
	 * @return int User ID.
	 */
	private function create_role_user( string $role ): int {
		$user_id = wp_insert_user(
			[
				'user_login' => $role . '-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => $role . '-' . wp_generate_password( 6, false ) . '@test.com',
				'role'       => $role,
			]
		);
		if ( ! is_wp_error( $user_id ) ) {
			$this->user_ids[] = $user_id;
		}
		return $user_id;
	}

	/**
	 * Create a user holding several roles at once (no reader meta) and track it for cleanup.
	 *
	 * @param string[] $roles Role slugs. The first becomes the primary role at creation;
	 *                        the rest are added afterward via WP_User::add_role().
	 * @return int User ID.
	 */
	private function create_multi_role_user( array $roles ): int {
		$primary_role = array_shift( $roles );
		$user_id      = wp_insert_user(
			[
				'user_login' => 'multi-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'multi-' . wp_generate_password( 6, false ) . '@test.com',
				'role'       => $primary_role,
			]
		);
		if ( ! is_wp_error( $user_id ) ) {
			$user = get_user_by( 'id', $user_id );
			foreach ( $roles as $role ) {
				$user->add_role( $role );
			}
			$this->user_ids[] = $user_id;
		}
		return $user_id;
	}

	/**
	 * Create an enabled group subscription owned by $customer_id, optionally with a member limit.
	 *
	 * @param int      $customer_id The owner user ID.
	 * @param int|null $limit       Optional member limit to set on the subscription.
	 *
	 * @return WC_Subscription
	 */
	private function create_group_subscription( int $customer_id, $limit = null ): WC_Subscription {
		$sub = wcs_create_subscription(
			[
				'customer_id'    => $customer_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
		$sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		if ( null !== $limit ) {
			$sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit', (string) $limit );
		}
		return $sub;
	}

	/**
	 * Add $member_id as a member of $subscription.
	 *
	 * @param int             $member_id    The user ID to add as a member.
	 * @param WC_Subscription $subscription The group subscription.
	 */
	private function add_member( int $member_id, WC_Subscription $subscription ): void {
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
	}

	/**
	 * Seed an email invite on $subscription.
	 *
	 * @param string          $email        The invited email address.
	 * @param WC_Subscription $subscription The group subscription.
	 * @param bool            $expired      Whether the invite should already be expired (defaults to pending).
	 */
	private function add_invite( string $email, WC_Subscription $subscription, bool $expired = false ): void {
		$invites = $subscription->get_meta( Group_Subscription_Invite::META, true );
		if ( ! is_array( $invites ) ) {
			$invites = [];
		}
		// Mirror production storage: keyed by a random invite key, value carries the email + expiry.
		$invites[ 'test-key-' . $email ] = [
			'added_by'   => 0,
			'email'      => $email,
			'expiration' => $expired ? time() - HOUR_IN_SECONDS : time() + HOUR_IN_SECONDS,
		];
		$subscription->update_meta_data( Group_Subscription_Invite::META, $invites );
		// Persist, so a test that re-fetches the subscription by ID still sees the invite rather
		// than relying on the same in-memory instance being threaded through every call.
		$subscription->save();
	}

	/**
	 * The owner counts as a member even when there are no other members.
	 */
	public function test_member_count_includes_owner_when_only_member() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );

		$this->assertSame(
			1,
			Group_Subscription::get_member_count( $sub ),
			'A group whose only member is the owner should report a count of 1, not 0.'
		);
	}

	/**
	 * The owner is counted alongside added members.
	 */
	public function test_member_count_includes_owner_and_members() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$this->add_member( $this->create_reader_user(), $sub );
		$this->add_member( $this->create_reader_user(), $sub );

		$this->assertSame(
			3,
			Group_Subscription::get_member_count( $sub ),
			'Two added members plus the owner should report a count of 3.'
		);
	}

	/**
	 * The get_all_members() helper returns owner + members, de-duplicated, without empty IDs.
	 */
	public function test_get_all_members_returns_owner_and_members() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$sub       = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $sub );

		$all = Group_Subscription::get_all_members( $sub );
		sort( $all );
		$expected = [ $owner_id, $member_id ];
		sort( $expected );

		$this->assertSame( $expected, $all, 'get_all_members should return the owner and member IDs.' );
	}

	/**
	 * Newspack Network's `Group_Seats::get_member_ids()` query (in its
	 * woocommerce-subscriptions/class-group-seats.php), copied verbatim so the test doesn't
	 * need Network loaded; update it if that query changes. WordPress caches user queries by
	 * their SQL alone, and this one builds the same SQL as get_members(), so the two share a
	 * cache entry.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return int[]
	 */
	private function network_get_member_ids( int $subscription_id ): array {
		return array_map(
			'intval',
			get_users(
				[
					'fields'      => 'ID',
					'count_total' => false,
					'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						[
							'key'   => Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY,
							'value' => absint( $subscription_id ),
						],
					],
				]
			)
		);
	}

	/**
	 * Data provider: which query runs first in the request.
	 *
	 * @return array
	 */
	public function data_member_query_order() {
		return [
			'Network first'     => [ true ],
			'get_members first' => [ false ],
		];
	}

	/**
	 * Group_Subscription::get_members() and Network's member query share a user-query
	 * cache entry, so both must ask for the same result shape to agree on the members.
	 *
	 * @dataProvider data_member_query_order
	 *
	 * @param bool $network_first Whether Network's query runs before get_members().
	 */
	public function test_get_members_and_network_member_query_agree_in_either_order( $network_first ) {
		$owner_id = $this->create_reader_user();
		$expected = [ $this->create_reader_user(), $this->create_reader_user() ];
		$sub      = $this->create_group_subscription( $owner_id );
		foreach ( $expected as $member_id ) {
			$this->add_member( $member_id, $sub );
		}
		Group_Subscription::reset_cache();

		if ( $network_first ) {
			$network_ids = $this->network_get_member_ids( $sub->get_id() );
			$members     = Group_Subscription::get_members( $sub );
		} else {
			$members     = Group_Subscription::get_members( $sub );
			$network_ids = $this->network_get_member_ids( $sub->get_id() );
		}
		sort( $members );
		sort( $network_ids );

		$this->assertSame( $expected, $members, 'get_members() should return the member IDs as ints.' );
		$this->assertSame( $expected, $network_ids, "Network's query should return the member IDs." );
	}

	/**
	 * A user who is both the owner and carries member meta is only counted once.
	 */
	public function test_member_count_dedupes_owner_with_member_meta() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		// Owner also carries member meta (edge case).
		$this->add_member( $owner_id, $sub );
		$this->add_member( $this->create_reader_user(), $sub );

		$this->assertSame(
			2,
			Group_Subscription::get_member_count( $sub ),
			'The owner should be counted once even if they also carry member meta.'
		);
	}

	/**
	 * Capacity is the configured limit, which now counts the owner: the owner sits
	 * inside the limit rather than being a free seat on top of it.
	 */
	public function test_member_capacity_is_the_configured_limit() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id, 10 );

		$this->assertSame(
			10,
			Group_Subscription::get_member_capacity( $sub ),
			'A limit of 10 is the total capacity including the owner.'
		);
	}

	/**
	 * Capacity is null when there is no limit (unlimited).
	 */
	public function test_member_capacity_null_when_unlimited() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id, 0 );

		$this->assertNull(
			Group_Subscription::get_member_capacity( $sub ),
			'A limit of 0 (unlimited) should yield a null capacity.'
		);
	}

	/**
	 * The subscriptions list table counts seats, not members: the owner alone fills
	 * one of the group's seats without being a member, so a limit-of-4 group with no
	 * other people reads "1 of 4 seats".
	 */
	public function test_admin_column_label_counts_seats_not_members() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id, 4 );

		$this->assertStringContainsString(
			'1 of 4 seats',
			Group_Subscription_Settings::filter_subscription_column_content( '', $sub, 'order_title' ),
			'An owner-only group with a limit of 4 should read "1 of 4 seats".'
		);
	}

	/**
	 * An unlimited group has no seat total to count against, so the capacity reads
	 * "unlimited" in the same seat phrasing.
	 */
	public function test_admin_column_label_reads_unlimited_seats_without_a_limit() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id, 0 );
		$this->add_member( $this->create_reader_user(), $sub );

		$this->assertStringContainsString(
			'2 of unlimited seats',
			Group_Subscription_Settings::filter_subscription_column_content( '', $sub, 'order_title' ),
			'An unlimited group holding the owner and one member should read "2 of unlimited seats".'
		);
	}

	/**
	 * Capacity is the limit whether or not the group has an owner: the owner is one
	 * of the limited seats, not an extra one, so an ownerless group reads "0 of limit"
	 * exactly as an owned one would.
	 */
	public function test_member_capacity_is_the_limit_when_ownerless() {
		// customer_id 0 -> no owner, so get_managers() returns an empty list.
		$sub = $this->create_group_subscription( 0, 10 );

		$this->assertSame(
			0,
			Group_Subscription::get_member_count( $sub ),
			'An ownerless group with no members should report a count of 0.'
		);
		$this->assertSame(
			10,
			Group_Subscription::get_member_capacity( $sub ),
			'Capacity is the limit (10), independent of whether an owner occupies a seat.'
		);
	}

	/**
	 * A pending (non-expired) invite reserves a spot, so a direct member add that would push
	 * members + pending invites past the limit is rejected -- matching the invite path's own check.
	 */
	public function test_update_members_counts_pending_invites_toward_limit() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$sub       = $this->create_group_subscription( $owner_id, 2 ); // Owner + one member seat.
		$this->add_invite( 'pending@test.com', $sub );

		// The pending invite already fills the single member seat, so a direct add must be rejected.
		$result = Group_Subscription::update_members( $sub, [ $member_id ] );
		$this->assertWPError( $result, 'A direct add should be blocked when a pending invite already fills the limit.' );
		$this->assertSame( 409, $result->get_error_data()['status'], 'The limit rejection should carry a 409 status.' );
		$this->assertNotContains( $member_id, Group_Subscription::get_members( $sub ), 'No member should have been added.' );
	}

	/**
	 * Adding a user who holds a pending invite must not double-count their own invite against the
	 * limit -- the add fulfils that invite, so it is excluded from the count. This is what lets an
	 * invite be accepted (or the invited user be added directly) when the group is at its limit.
	 */
	public function test_update_members_adding_invited_user_does_not_double_count_their_invite() {
		$owner_id = $this->create_reader_user();
		$invitee  = $this->create_reader_user();
		$email    = get_userdata( $invitee )->user_email;
		$sub      = $this->create_group_subscription( $owner_id, 2 );
		$this->add_invite( $email, $sub );

		// The single member seat is "reserved" by the invitee's own pending invite; adding the invitee
		// fulfils it, so the add must succeed rather than double-count them.
		$result = Group_Subscription::update_members( $sub, [ $invitee ] );
		$this->assertNotWPError( $result, 'Adding a user who holds the last pending invite should succeed.' );
		// get_members() may return IDs as strings (raw from meta), so compare after casting.
		$this->assertContains( (int) $invitee, array_map( 'intval', Group_Subscription::get_members( $sub ) ), 'The invitee should now be a member.' );
	}

	/**
	 * A direct add fulfils any matching pending invite, so the invite is cancelled -- otherwise the
	 * now-member and their stale invite would both count toward the limit (the invite-acceptance path
	 * cancels on add; a direct add via the /members endpoint must do the same).
	 */
	public function test_update_members_direct_add_cancels_matching_invite() {
		$owner_id = $this->create_reader_user();
		$invitee  = $this->create_reader_user();
		$email    = get_userdata( $invitee )->user_email;
		$sub      = $this->create_group_subscription( $owner_id, 5 );
		$this->add_invite( $email, $sub );

		$result = Group_Subscription::update_members( $sub, [ $invitee ] );
		$this->assertNotWPError( $result, 'Adding an invited user directly should succeed.' );
		$this->assertContains( (int) $invitee, array_map( 'intval', Group_Subscription::get_members( $sub ) ), 'The invitee should now be a member.' );
		$this->assertEmpty(
			Group_Subscription_Invite::get_invites( $sub ),
			'The fulfilled invite should be cancelled once the invitee is added directly.'
		);
	}

	/**
	 * The owner occupies one of the limited seats, so a limit of N leaves N-1 member
	 * seats. Filling them is allowed; the next add is rejected with a 409.
	 */
	public function test_owner_counts_against_the_member_limit() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id, 2 ); // Owner + one member seat.

		$this->assertSame(
			1,
			Group_Subscription::get_member_seat_limit( $sub ),
			'A limit of 2 leaves a single member seat once the owner is reserved.'
		);

		$member_id = $this->create_reader_user();
		$first     = Group_Subscription::update_members( $sub, [ $member_id ] );
		$this->assertFalse( is_wp_error( $first ), 'The single non-owner seat can be filled.' );
		$this->assertSame(
			2,
			Group_Subscription::get_member_count( $sub ),
			'Owner + one member exactly fills the two-seat group.'
		);

		$overflow = Group_Subscription::update_members( $sub, [ $this->create_reader_user() ] );
		$this->assertTrue( is_wp_error( $overflow ), 'Adding past the owner-inclusive limit is rejected.' );
		$this->assertSame( 409, $overflow->get_error_data()['status'] );
	}

	/**
	 * A positive limit is floored to the 2-seat minimum on save, so a group always
	 * has room for at least one member besides the owner. Unlimited (0) is preserved.
	 */
	public function test_positive_limit_is_floored_to_two_on_save() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );

		Group_Subscription_Settings::update_subscription_settings( $sub, [ 'limit' => 1 ] );
		$this->assertSame(
			2,
			Group_Subscription_Settings::get_subscription_settings( $sub )['limit'],
			'A limit of 1 is raised to the two-seat minimum.'
		);

		Group_Subscription_Settings::update_subscription_settings( $sub, [ 'limit' => 0 ] );
		$this->assertSame(
			0,
			Group_Subscription_Settings::get_subscription_settings( $sub )['limit'],
			'Unlimited (0) is left untouched by the floor.'
		);
	}

	/**
	 * A settings save announces which settings changed, so other plugins (Newspack
	 * Network reports members when a group is turned on or off) can react; a save
	 * that changes nothing announces nothing.
	 */
	public function test_settings_update_announces_changed_keys() {
		$sub       = $this->create_group_subscription( $this->create_reader_user() );
		$announced = [];
		$listener  = function ( $subscription, $changed_keys ) use ( &$announced ) {
			$announced[] = [ $subscription->get_id(), $changed_keys ];
		};
		add_action( 'newspack_group_subscription_settings_updated', $listener, 10, 2 );

		Group_Subscription_Settings::update_subscription_settings( $sub, [ 'enabled' => true ] );
		Group_Subscription_Settings::update_subscription_settings( $sub, [ 'enabled' => false ] );

		remove_action( 'newspack_group_subscription_settings_updated', $listener, 10 );
		$this->assertSame( [ [ $sub->get_id(), [ 'enabled' ] ] ], $announced );
	}

	/**
	 * A rename is announced once, and saving the same name again is not.
	 */
	public function test_rename_announces_the_name() {
		$sub       = $this->create_group_subscription( $this->create_reader_user() );
		$announced = [];
		$listener  = function ( $subscription, $changed_keys ) use ( &$announced ) {
			$announced[] = [ $subscription->get_id(), $changed_keys ];
		};
		add_action( 'newspack_group_subscription_settings_updated', $listener, 10, 2 );

		Group_Subscription_Settings::update_subscription_name( $sub, 'Newsroom' );
		Group_Subscription_Settings::update_subscription_name( $sub, 'Newsroom' );

		remove_action( 'newspack_group_subscription_settings_updated', $listener, 10 );
		$this->assertSame( [ [ $sub->get_id(), [ 'name' ] ] ], $announced );
	}

	/**
	 * The limit is projected from the IDs that would genuinely become members, not from the raw
	 * batch: an ID the add would skip anyway (an existing member, a non-reader) takes no seat, so
	 * counting it would reject an add that in fact fits.
	 */
	public function test_update_members_ignores_non_addable_ids_when_projecting_the_limit() {
		$owner_id         = $this->create_reader_user();
		$existing_member  = $this->create_reader_user();
		$new_member       = $this->create_reader_user();
		// An editor is not a reader: reader status falls back to the reader roles (subscriber,
		// customer) when the reader meta is absent, so a plain no-meta subscriber would still pass.
		$non_reader       = wp_insert_user(
			[
				'user_login' => 'not-a-reader-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'not-a-reader-' . wp_generate_password( 6, false ) . '@test.com',
				'role'       => 'editor',
			]
		);
		$this->user_ids[] = $non_reader;

		$sub = $this->create_group_subscription( $owner_id, 3 ); // Owner + two member seats.
		$this->add_member( $existing_member, $sub );

		// Only $new_member takes a seat, so the batch fits the one remaining seat -- even though its
		// three IDs would overshoot a limit projected from the unfiltered count.
		$result = Group_Subscription::update_members( $sub, [ $existing_member, $non_reader, $new_member ] );
		$this->assertNotWPError( $result, 'A batch whose only real addition fits the limit must not be rejected.' );
		$this->assertSame(
			[ $new_member ],
			array_keys( $result['members_added'] ),
			'Only the genuinely-addable reader should be reported as added.'
		);
		$this->assertContains( (int) $new_member, array_map( 'intval', Group_Subscription::get_members( $sub ) ), 'The new member should have been added.' );
	}

	/**
	 * An Author can be added to a group and is then resolved as a member — the write path and the
	 * read/entitlement path both recognise them.
	 */
	public function test_author_can_be_added_as_group_member() {
		$owner_id  = $this->create_reader_user();
		$author_id = $this->create_role_user( 'author' );
		$sub       = $this->create_group_subscription( $owner_id, 3 );

		$result = Group_Subscription::update_members( $sub, [ $author_id ] );

		$this->assertNotWPError( $result, 'Adding an author must not error.' );
		$this->assertArrayHasKey( $author_id, $result['members_added'], 'The author should be reported as added.' );
		$this->assertContains( (int) $author_id, array_map( 'intval', Group_Subscription::get_members( $sub ) ), 'The author should be a member.' );
		$this->assertContains(
			(int) $sub->get_id(),
			array_map( 'intval', Group_Subscription::get_group_subscriptions_for_user( $author_id, true ) ),
			'The author\'s group subscription must resolve on the read path (this is what grants access).'
		);
	}

	/**
	 * A Contributor is likewise an eligible member.
	 */
	public function test_contributor_can_be_added_as_group_member() {
		$owner_id       = $this->create_reader_user();
		$contributor_id = $this->create_role_user( 'contributor' );
		$sub            = $this->create_group_subscription( $owner_id, 3 );

		$result = Group_Subscription::update_members( $sub, [ $contributor_id ] );

		$this->assertNotWPError( $result );
		$this->assertArrayHasKey( $contributor_id, $result['members_added'], 'The contributor should be reported as added.' );
	}

	/**
	 * A user who holds both Editor and Author is still staff, and must not slip into
	 * membership through the Author/Contributor default -- the multi-role case that
	 * test_update_members_skips_non_eligible_users() in
	 * tests/unit-tests/content-gate/group-subscriptions.php doesn't exercise, since its
	 * plain Editor never reaches the Author/Contributor role-intersect branch of
	 * is_eligible_member() at all.
	 */
	public function test_multi_role_editor_author_is_not_added_as_group_member() {
		$owner_id         = $this->create_reader_user();
		$editor_author_id = $this->create_multi_role_user( [ 'editor', 'author' ] );
		$sub              = $this->create_group_subscription( $owner_id, 3 );

		$result = Group_Subscription::update_members( $sub, [ $editor_author_id ] );

		$this->assertNotWPError( $result );
		$this->assertArrayNotHasKey( $editor_author_id, $result['members_added'], 'A staff user must not be added as a member merely for also holding the Author role.' );
	}

	/**
	 * The limit check only bounds additions, so a removal-only call must succeed even on a group that
	 * is already over its limit (e.g. after the limit was lowered) -- a removal can never push a group
	 * further over capacity, and rejecting it would strand the already-persisted removal.
	 */
	public function test_update_members_removal_only_succeeds_on_over_limit_group() {
		$owner_id = $this->create_reader_user();
		$member_a = $this->create_reader_user();
		$member_b = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id, 2 ); // Limit of 2 (one member seat), but seed two members (over capacity).
		$this->add_member( $member_a, $sub );
		$this->add_member( $member_b, $sub );

		$result = Group_Subscription::update_members( $sub, [], [ $member_a ] );
		$this->assertNotWPError( $result, 'A removal-only call must succeed even on an over-limit group.' );
		$this->assertArrayHasKey( $member_a, $result['members_removed'], 'The removed member should be reported.' );
		$this->assertNotContains( (int) $member_a, array_map( 'intval', Group_Subscription::get_members( $sub ) ), 'The removed member should no longer be a member.' );
	}

	/**
	 * Eligibility gates additions only. A member who becomes ineligible after joining --
	 * here, an Author demoted to Editor -- must still be removable via update_members(),
	 * or their meta would persist forever: consuming a seat while the read path hides them.
	 */
	public function test_update_members_removes_member_who_has_become_ineligible() {
		$owner_id  = $this->create_reader_user();
		$author_id = $this->create_role_user( 'author' );
		$sub       = $this->create_group_subscription( $owner_id, 3 );

		$added = Group_Subscription::update_members( $sub, [ $author_id ] );
		$this->assertNotWPError( $added, 'The author should have been added as a member.' );
		$this->assertContains( (int) $author_id, array_map( 'intval', Group_Subscription::get_members( $sub ) ), 'The author should now be a member.' );

		// The member becomes ineligible: role change from author to editor.
		$user = get_user_by( 'id', $author_id );
		$user->set_role( 'editor' );

		$result = Group_Subscription::update_members( $sub, [], [ $author_id ] );
		$this->assertNotWPError( $result, 'Removing a now-ineligible member must not error.' );
		$this->assertArrayHasKey( $author_id, $result['members_removed'], 'A now-ineligible member must still be reported as removed.' );
		$this->assertNotContains(
			(int) $author_id,
			array_map( 'intval', Group_Subscription::get_members( $sub ) ),
			'A now-ineligible member must actually be removed, not left holding stale member meta.'
		);
	}

	/**
	 * Expired invites are excluded from the count via get_invites( $sub, false ), so an expired invite
	 * does not reserve a spot -- a direct add succeeds when only expired invites stand between the
	 * group and its limit.
	 */
	public function test_update_members_expired_invite_does_not_consume_a_spot() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$sub       = $this->create_group_subscription( $owner_id, 2 ); // Owner + one member seat.
		$this->add_invite( 'expired@test.com', $sub, true ); // Expired -- must not reserve the spot.

		$result = Group_Subscription::update_members( $sub, [ $member_id ] );
		$this->assertNotWPError( $result, 'An expired invite must not reserve a spot, so the direct add should succeed.' );
		$this->assertContains( (int) $member_id, array_map( 'intval', Group_Subscription::get_members( $sub ) ), 'The member should have been added.' );
	}

	/**
	 * The floor also applies on read, so a limit of 1 already stored under the earlier
	 * "members in addition to the owner" meaning still leaves one usable member seat
	 * instead of zero. Without this, such a group silently rejects its first member.
	 */
	public function test_stored_limit_of_one_is_floored_on_read() {
		$owner_id = $this->create_reader_user();
		// Writes the meta directly, as a group saved before the limit became owner-inclusive would carry it.
		$sub = $this->create_group_subscription( $owner_id, 1 );

		$this->assertSame(
			2,
			Group_Subscription_Settings::get_subscription_settings( $sub )['limit'],
			'A stored limit of 1 reads as the two-seat minimum without a re-save.'
		);
		$this->assertSame(
			1,
			Group_Subscription::get_member_seat_limit( $sub ),
			'The floored limit leaves one member seat, not zero.'
		);

		$added = Group_Subscription::update_members( $sub, [ $this->create_reader_user() ] );
		$this->assertFalse( is_wp_error( $added ), 'The first member of an otherwise-empty group is not rejected as over limit.' );
	}

	/**
	 * An invite whose stored address differs in case from the member's account email is still
	 * cancelled by a direct add. sanitize_email() preserves case and wp_insert_user() does not
	 * lowercase user_email, so the two can legitimately differ -- and a case-sensitive match would
	 * leave a phantom invite consuming a seat for a reader who is already a member.
	 */
	public function test_update_members_cancels_a_case_mismatched_invite() {
		$owner_id = $this->create_reader_user();
		$invitee  = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id, 5 );
		$this->add_invite( strtoupper( get_userdata( $invitee )->user_email ), $sub );

		$result = Group_Subscription::update_members( $sub, [ $invitee ] );
		$this->assertNotWPError( $result, 'Adding an invited user directly should succeed.' );
		$this->assertEmpty(
			Group_Subscription_Invite::get_invites( $sub ),
			'A case-mismatched invite must be cancelled too, or it keeps consuming a seat.'
		);
		$this->assertCount( 1, $result['invites_cancelled'], 'The cancelled invite should be reported back to the caller.' );
	}

	/**
	 * The admin metabox must gate on the same threshold the server enforces, or an admin is shown an
	 * add form whose submission update_members() then rejects with a 409 -- the bug this whole
	 * feature exists to remove. Rendering it is also the only coverage of the callback itself.
	 *
	 * @param int    $limit           The configured (owner-inclusive) member limit.
	 * @param int    $members_to_seed How many members to seed besides the owner.
	 * @param bool   $expect_at_limit Whether the metabox should render as at-limit.
	 * @param string $expected_limit  The expected data-member-limit attribute value.
	 *
	 * @dataProvider metabox_limit_states
	 */
	public function test_metabox_gates_on_the_member_seat_limit( $limit, $members_to_seed, $expect_at_limit, $expected_limit ) {
		$sub = $this->create_group_subscription( $this->create_reader_user(), $limit );
		for ( $i = 0; $i < $members_to_seed; $i++ ) {
			$this->add_member( $this->create_reader_user(), $sub );
		}

		ob_start();
		Group_Subscription_Settings::add_group_subscription_options( $sub );
		$markup = ob_get_clean();

		$this->assertNotEmpty( $markup, 'The metabox callback must render (a fatal here takes down the whole edit screen).' );
		$this->assertStringContainsString(
			'data-member-limit="' . $expected_limit . '"',
			$markup,
			'data-member-limit carries the member-seat limit, which is what the admin JS re-tallies against.'
		);
		$this->assertSame(
			$expect_at_limit,
			false !== strpos( $markup, 'newspack-group-subscription__container is-at-limit' ),
			'The at-limit state must match what update_members() would do with the same group.'
		);
		// The add form is gated by the `hidden` attribute rather than by a stylesheet rule, so the
		// initial state holds even if the CSS never loads.
		$this->assertSame(
			$expect_at_limit,
			false !== strpos( $markup, 'newspack-group-subscription__add-member show_if_newspack_group_subscription_enabled form-row" hidden' ),
			'The add-member form is hidden server-side exactly when the group is at its limit.'
		);
	}

	/**
	 * Metabox limit states: a limit of 2 leaves one member seat, so one member fills the group.
	 *
	 * @return array[] limit, members to seed, expected at-limit, expected data-member-limit.
	 */
	public function metabox_limit_states() {
		return [
			'empty two-seat group'  => [ 2, 0, false, '1' ],
			'full two-seat group'   => [ 2, 1, true, '1' ],
			'roomy five-seat group' => [ 5, 1, false, '4' ],
			'unlimited group'       => [ 0, 3, false, '' ],
		];
	}

	/**
	 * Lowering the limit removes nobody, so a group can hold more people than its limit allows.
	 * The metabox then says how far over it is, where a group exactly at its limit is only full.
	 */
	public function test_metabox_says_how_far_a_group_is_over_its_limit() {
		$sub = $this->create_group_subscription( $this->create_reader_user(), 4 );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->add_member( $this->create_reader_user(), $sub );
		}
		$render_metabox = function () use ( $sub ) {
			ob_start();
			Group_Subscription_Settings::add_group_subscription_options( $sub );
			return ob_get_clean();
		};

		$full_markup = $render_metabox();
		$this->assertStringContainsString( 'has reached its member limit', $full_markup );
		$this->assertStringNotContainsString( 'over its member limit', $full_markup );

		Group_Subscription_Settings::update_subscription_settings( $sub, [ 'limit' => 2 ] );

		$over_markup = $render_metabox();
		$this->assertCount( 3, Group_Subscription::get_members( $sub ), 'Lowering the limit keeps every member.' );
		$this->assertStringContainsString( 'over its member limit by 2.', $over_markup );
		$this->assertStringNotContainsString( 'has reached its member limit', $over_markup );
	}

	/**
	 * Any user without `edit_others_posts` is an eligible group member, whatever their role,
	 * so a reader on a custom role the gate restricts can reach content through a group.
	 * Staff hold the capability and bypass the gate already.
	 */
	public function test_is_eligible_member_defaults() {
		add_role( 'test_custom_reader', 'Custom reader', [ 'read_custom_content' => true ] ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.custom_role_add_role
		$custom_role_id = $this->create_role_user( 'test_custom_reader' );
		$no_role_id     = $this->create_role_user( '' );

		$this->assertTrue( Group_Subscription::is_eligible_member( $custom_role_id ), 'A user whose only role is a custom role is eligible.' );
		$this->assertTrue( Group_Subscription::is_eligible_member( $no_role_id ), 'A user with no role is eligible.' );
		$this->assertTrue( Group_Subscription::is_eligible_member( $this->create_reader_user() ), 'Readers are eligible.' );
		$this->assertTrue( Group_Subscription::is_eligible_member( $this->create_role_user( 'contributor' ) ), 'Contributors are eligible.' );
		$this->assertFalse( Group_Subscription::is_eligible_member( $this->create_role_user( 'editor' ) ), 'Editors are not eligible.' );
		$this->assertFalse( Group_Subscription::is_eligible_member( $this->create_role_user( 'administrator' ) ), 'Administrators are not eligible.' );
	}

	/**
	 * A staff user stays ineligible when they also hold a non-staff role.
	 */
	public function test_is_eligible_member_excludes_privileged_multi_role_users() {
		$editor_author_id      = $this->create_multi_role_user( [ 'editor', 'author' ] );
		$admin_author_id       = $this->create_multi_role_user( [ 'administrator', 'author' ] );
		$contributor_editor_id = $this->create_multi_role_user( [ 'contributor', 'editor' ] );

		$this->assertFalse( Group_Subscription::is_eligible_member( $editor_author_id ), 'Editor+Author is not eligible.' );
		$this->assertFalse( Group_Subscription::is_eligible_member( $admin_author_id ), 'Administrator+Author is not eligible.' );
		$this->assertFalse( Group_Subscription::is_eligible_member( $contributor_editor_id ), 'Contributor+Editor is not eligible.' );
	}

	/**
	 * The eligibility decision is filterable in both directions.
	 */
	public function test_is_eligible_member_is_filterable() {
		$author_id = $this->create_role_user( 'author' );
		$editor_id = $this->create_role_user( 'editor' );

		$deny_author = function ( $eligible, $user_id ) use ( $author_id ) {
			return $user_id === $author_id ? false : $eligible;
		};
		add_filter( 'newspack_group_subscription_member_eligible', $deny_author, 10, 2 );
		$this->assertFalse( Group_Subscription::is_eligible_member( $author_id ), 'Filter can opt a user out.' );
		remove_filter( 'newspack_group_subscription_member_eligible', $deny_author, 10 );

		$allow_editor = function ( $eligible, $user_id ) use ( $editor_id ) {
			return $user_id === $editor_id ? true : $eligible;
		};
		add_filter( 'newspack_group_subscription_member_eligible', $allow_editor, 10, 2 );
		$this->assertTrue( Group_Subscription::is_eligible_member( $editor_id ), 'Filter can opt a user in.' );
		remove_filter( 'newspack_group_subscription_member_eligible', $allow_editor, 10 );
	}

	/**
	 * An account Access Control never restricts needs no seat, so the helper's
	 * filter moves the line here too. A reader stays eligible either way.
	 */
	public function test_is_eligible_member_follows_the_skip_filter() {
		$author_id = $this->create_role_user( 'author' );
		$reader_id = $this->create_reader_user();
		$skip      = function ( $skips, $user_id ) use ( $author_id, $reader_id ) {
			return in_array( $user_id, [ $author_id, $reader_id ], true ) ? true : $skips;
		};
		add_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10, 2 );
		$author_eligible = Group_Subscription::is_eligible_member( $author_id );
		$reader_eligible = Group_Subscription::is_eligible_member( $reader_id );
		remove_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10 );

		$this->assertFalse( $author_eligible, 'An author filtered in is not eligible.' );
		$this->assertTrue( $reader_eligible, 'Reader status is authoritative.' );
	}

	/**
	 * A non-existent user is never eligible.
	 */
	public function test_is_eligible_member_rejects_missing_user() {
		$this->assertFalse( Group_Subscription::is_eligible_member( 0 ), 'User ID 0 is not eligible.' );
	}

	/**
	 * An owner who is not an eligible *member* (e.g. an Administrator) must still see the
	 * group subscription they own. Ownership and membership are different relationships to
	 * the same group, and only the membership one is gated by is_eligible_member() -- gating
	 * the settings map on it too would hide an admin's own group from their own account.
	 */
	public function test_settings_map_resolves_owned_subscription_for_ineligible_owner() {
		$admin_id = $this->create_role_user( 'administrator' );
		$sub      = $this->create_group_subscription( $admin_id );
		Group_Subscription_Settings::update_subscription_settings( $sub, [ 'name' => 'Admin-Owned Group' ] );

		$this->assertContains(
			'Admin-Owned Group',
			Group_Subscription::get_group_names_for_user( $admin_id ),
			'An admin who owns a group subscription must still see its name in their own settings map.'
		);
		$this->assertContains(
			(int) $sub->get_id(),
			Group_Subscription::get_group_ids_for_user( $admin_id ),
			'An admin who owns a group subscription must still see its ID.'
		);
	}

	/**
	 * A non-eligible user who is only a *member* (via user meta, not ownership) still gets
	 * nothing from the settings map -- the fix to the owner branch must not loosen the
	 * member branch's own eligibility gate.
	 */
	public function test_settings_map_stays_empty_for_ineligible_non_owner_member() {
		$owner_id = $this->create_reader_user();
		$admin_id = $this->create_role_user( 'administrator' );
		$sub      = $this->create_group_subscription( $owner_id );
		$this->add_member( $admin_id, $sub );

		$this->assertEmpty(
			Group_Subscription::get_group_names_for_user( $admin_id ),
			'A non-eligible user holding only member meta (not ownership) must not see the group.'
		);
	}

	/**
	 * Create a reader on the given email domain and track it for cleanup.
	 *
	 * @param string $domain Email domain.
	 * @return int User ID.
	 */
	private function create_reader_on_domain( string $domain ): int {
		$user_id = wp_insert_user(
			[
				'user_login' => 'staff-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'staff-' . wp_generate_password( 6, false ) . '@' . $domain,
				'role'       => 'subscriber',
			]
		);
		$this->assertNotWPError( $user_id );
		update_user_meta( $user_id, '_newspack_reader', true );
		$this->user_ids[] = $user_id;
		return $user_id;
	}

	/**
	 * Verifying an address joins the reader to every active group listing its domain,
	 * and to no other group. Before verification the domain match alone does nothing.
	 */
	public function test_verifying_an_email_joins_groups_listing_its_domain() {
		$matching  = $this->create_group_subscription( $this->create_reader_user() );
		$unrelated = $this->create_group_subscription( $this->create_reader_user() );
		$cancelled = $this->create_group_subscription( $this->create_reader_user() );
		$matching->update_meta_data( Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY, 'other.test,example.test' );
		// Contains "example.test" as a substring but not as a domain.
		$unrelated->update_meta_data( Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY, 'unrelated.test,myexample.test' );
		$cancelled->update_meta_data( Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY, 'example.test' );
		$cancelled->update_status( 'cancelled' );

		$reader_id = $this->create_reader_on_domain( 'EXAMPLE.test' );
		$this->assertFalse( Group_Subscription::user_is_member( $reader_id, $matching ), 'An unverified reader must not join.' );

		global $wcs_mock_query_log;
		$wcs_mock_query_log = [];
		Newspack\Reader_Activation::set_reader_verified( $reader_id );

		// Only groups whose domain list contains the reader's domain are loaded.
		$domain_clause = end( $wcs_mock_query_log )['meta_query'][0];
		$this->assertSame( Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY, $domain_clause['key'] );
		$this->assertSame( [ 'LIKE', 'example.test' ], [ $domain_clause['compare'], $domain_clause['value'] ] );
		$this->assertTrue( Group_Subscription::user_is_member( $reader_id, $matching ), 'A verified reader joins the group listing their domain.' );
		$this->assertFalse( Group_Subscription::user_is_member( $reader_id, $unrelated ), 'A group listing other domains is untouched.' );
		$this->assertFalse( Group_Subscription::user_is_member( $reader_id, $cancelled ), 'An inactive group takes no auto-joins.' );
	}

	/**
	 * A full group keeps its limit: the verified reader is left out rather than
	 * pushing the group over.
	 */
	public function test_verifying_an_email_does_not_join_a_full_group() {
		$group = $this->create_group_subscription( $this->create_reader_user(), 2 );
		$group->update_meta_data( Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY, 'example.test' );
		$this->add_member( $this->create_reader_user(), $group );

		$reader_id = $this->create_reader_on_domain( 'example.test' );
		Newspack\Reader_Activation::set_reader_verified( $reader_id );

		$this->assertFalse( Group_Subscription::user_is_member( $reader_id, $group ) );
	}

	/**
	 * The admin field accepts loose input and stores one canonical list.
	 */
	public function test_sanitize_email_domains() {
		$this->assertSame(
			'example.test,example.org',
			Group_Subscription_Settings::sanitize_email_domains( " @Example.test,  example.org\nexample.test, " )
		);
	}

	/**
	 * The slug is taken from the group name the first time settings are saved and
	 * then kept: renaming the group must not move readers to a new identifier in
	 * the systems that key on it.
	 */
	public function test_slug_is_set_on_first_save_and_survives_a_rename() {
		$saved_first   = $this->create_group_subscription( $this->create_reader_user() );
		$renamed_first = $this->create_group_subscription( $this->create_reader_user() );

		Group_Subscription_Settings::update_subscription_settings( $saved_first, [ 'name' => 'Acme Newsroom' ] );
		Group_Subscription_Settings::update_subscription_name( $saved_first, 'Acme Holdings' );
		Group_Subscription_Settings::update_subscription_name( $renamed_first, 'Beta Desk' );
		Group_Subscription_Settings::update_subscription_name( $renamed_first, 'Beta Holdings' );

		$this->assertSame( 'acme-newsroom', $saved_first->get_meta( Group_Subscription::SLUG_META_KEY, true ), 'The first save stores the slug.' );
		$this->assertSame( 'acme-newsroom', Group_Subscription::get_slug( $saved_first ) );
		$this->assertSame( 'beta-desk', Group_Subscription::get_slug( $renamed_first ), 'A rename can be the first save.' );
	}

	/**
	 * Two groups with the same name get distinct slugs, so one group's readers are
	 * never merged into another's downstream. A group whose settings were never
	 * saved still gets a slug on first read; a plain subscription gets none.
	 */
	public function test_slugs_are_unique_and_only_groups_have_one() {
		$first  = $this->create_group_subscription( $this->create_reader_user() );
		$second = $this->create_group_subscription( $this->create_reader_user() );
		$first->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Acme' );
		$second->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Acme' );
		$plain = wcs_create_subscription(
			[
				'customer_id' => $this->create_reader_user(),
				'status'      => 'active',
			]
		);

		$this->assertSame( 'acme', Group_Subscription::get_slug( $first ) );
		$this->assertSame( 'acme-2', Group_Subscription::get_slug( $second ) );
		$third = $this->create_group_subscription( $this->create_reader_user() );
		$third->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Acme' );
		$this->assertSame( 'acme-3', Group_Subscription::get_slug( $third ) );
		$this->assertSame( '', Group_Subscription::get_slug( $plain ) );
	}

	/**
	 * Every membership change is announced for each reader, with the groups they
	 * joined and left, so integrations need not watch the membership user meta. A
	 * no-op add (an existing member) announces nothing.
	 */
	public function test_membership_changes_are_announced() {
		$sub       = $this->create_group_subscription( $this->create_reader_user() );
		$joiner    = $this->create_reader_user();
		$leaver    = $this->create_reader_user();
		$announced = [];
		$listener  = function ( $user_id, $added, $removed ) use ( &$announced ) {
			$announced[] = [ $user_id, $added, $removed ];
		};
		$this->add_member( $leaver, $sub );
		add_action( 'newspack_group_subscription_memberships_changed', $listener, 10, 3 );

		Group_Subscription::update_members( $sub, [ $joiner ], [ $leaver ] );
		Group_Subscription::update_members( $sub, [ $joiner ] );
		$this->add_member( $leaver, $sub );
		Newspack\Group_Subscription_MyAccount::remove_deleted_user_from_groups( $leaver );

		remove_action( 'newspack_group_subscription_memberships_changed', $listener, 10 );
		$this->assertSame(
			[
				[ $leaver, [], [ $sub->get_id() ] ],
				[ $joiner, [ $sub->get_id() ], [] ],
				[ $leaver, [], [ $sub->get_id() ] ],
			],
			$announced
		);
	}

	/**
	 * Removals are saved before the member limit is checked, so a call whose
	 * additions the limit rejects still announces the readers it removed.
	 */
	public function test_removals_are_announced_when_the_limit_rejects_additions() {
		$sub    = $this->create_group_subscription( $this->create_reader_user(), 2 );
		$leaver = $this->create_reader_user();
		$this->add_member( $leaver, $sub );
		$announced = [];
		$listener  = function ( $user_id, $added, $removed ) use ( &$announced ) {
			$announced[] = [ $user_id, $added, $removed ];
		};
		add_action( 'newspack_group_subscription_memberships_changed', $listener, 10, 3 );

		$result = Group_Subscription::update_members( $sub, [ $this->create_reader_user(), $this->create_reader_user() ], [ $leaver ] );

		remove_action( 'newspack_group_subscription_memberships_changed', $listener, 10 );
		$this->assertWPError( $result, 'The additions exceed the limit.' );
		$this->assertSame( [ [ $leaver, [], [ $sub->get_id() ] ] ], $announced );
	}
}
