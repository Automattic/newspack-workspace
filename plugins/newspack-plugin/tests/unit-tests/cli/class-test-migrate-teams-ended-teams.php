<?php
/**
 * Tests for `wp newspack migrate-teams` on teams with no access to carry over (NPPD-2340, NPPD-2412, NPPD-2417) and on paid
 * teams whose subscription is on hold (NPPD-2326).
 *
 * A team with nothing to reuse gets a new $0 group subscription only while someone
 * in it still has access through the team. Recreating a group for a team that
 * lapsed, or for one nobody ever joined, would hand its owner and members free
 * access they do not have today.
 *
 * @package Newspack\Tests
 * @group teams-migration
 */

use Newspack\Access_Rules;
use Newspack\CLI\Teams_Migration;
use Newspack\Content_Gate;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;

/**
 * Test migrate-teams with teams on dead subscriptions.
 *
 * @group teams-migration
 */
class Test_Migrate_Teams_Ended_Teams extends WP_UnitTestCase {

	/**
	 * Migration product ID used by every test.
	 */
	const PRODUCT_ID = 7300;

	/**
	 * Product with group subscriptions enabled, as a publisher sells team plans.
	 */
	const GROUP_PRODUCT_ID = 7301;

	/**
	 * Address of a pending team invitee.
	 */
	const INVITEE_EMAIL = 'invitee@example.test';

	/**
	 * Linked subscription ID of a team whose subscription was deleted.
	 */
	const DELETED_SUBSCRIPTION_ID = 987654;

	/**
	 * Post IDs (teams, memberships) to clean up.
	 *
	 * @var int[]
	 */
	private $post_ids = [];

	/**
	 * User IDs to clean up.
	 *
	 * @var int[]
	 */
	private $user_ids = [];

	/**
	 * Load the WooCommerce and WP-CLI mocks the command depends on.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wp-cli-mocks.php';
	}

	/**
	 * Reset the mock stores and recorded CLI output, and register the migration product.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		WP_CLI::reset();
		Group_Subscription::reset_cache();
		wc_create_mock_product(
			[
				'id'   => self::PRODUCT_ID,
				'name' => 'Group migration',
				'type' => 'subscription',
			]
		);
	}

	/**
	 * Tear down fixtures.
	 */
	public function tear_down() {
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}
		$this->post_ids = [];
		$this->user_ids = [];
		parent::tear_down();
	}

	/**
	 * Create a reader (an eligible group member).
	 *
	 * @return int User ID.
	 */
	private function create_reader(): int {
		$user_id = wp_insert_user(
			[
				'user_login' => 'reader-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'reader-' . wp_generate_password( 6, false ) . '@example.test',
				'role'       => 'subscriber',
			]
		);
		$this->assertNotWPError( $user_id, 'Fixture user creation should succeed.' );
		update_user_meta( $user_id, '_newspack_reader', true );
		$this->user_ids[] = $user_id;
		return $user_id;
	}

	/**
	 * Create a team with one member whose team membership is in the given status.
	 *
	 * @param string|null $subscription_status Status of the team's linked subscription, 'deleted' for one that no longer exists, or null for a team never linked to one.
	 * @param string|null $membership_status   WCM post status of the member's team membership, or null for a member who has not accepted yet (no membership).
	 * @param string      $end_date            The team's own end date (GMT), empty for none.
	 * @param int|null    $owner_id            The team's owner, or null for a new one.
	 * @return array{team_id: int, member_id: int, subscription_id: int, membership_id: int}
	 */
	private function create_team( ?string $subscription_status, ?string $membership_status, string $end_date = '', ?int $owner_id = null ): array {
		$owner_id  = $owner_id ?? $this->create_reader();
		$member_id = $this->create_reader();
		$team_id   = wp_insert_post(
			[
				'post_type'   => 'wc_memberships_team',
				'post_status' => 'publish',
				'post_title'  => 'Example team',
				'post_author' => $owner_id,
			]
		);
		$this->assertNotWPError( $team_id, 'Fixture team creation should succeed.' );
		$this->post_ids[] = $team_id;
		if ( '' !== $end_date ) {
			update_post_meta( $team_id, '_membership_end_date', $end_date );
		}

		$subscription_id = 0;
		$membership_id   = 0;
		if ( 'deleted' === $subscription_status ) {
			// The mock store reuses freed IDs, so point at one it never hands out.
			$subscription_id = self::DELETED_SUBSCRIPTION_ID;
			update_post_meta( $team_id, '_subscription_id', $subscription_id );
		} elseif ( null !== $subscription_status ) {
			$subscription_id = wcs_create_subscription(
				[
					'customer_id' => $owner_id,
					'status'      => $subscription_status,
				]
			)->get_id();
			update_post_meta( $team_id, '_subscription_id', $subscription_id );
		}

		if ( null !== $membership_status ) {
			add_post_meta( $team_id, '_member_id', $member_id );
			// Teams links each seat's user membership back to the team with _team_id.
			$membership_id = wp_insert_post(
				[
					'post_type'   => 'wc_user_membership',
					'post_status' => $membership_status,
					'post_author' => $member_id,
					'post_title'  => 'Team membership',
				]
			);
			$this->assertNotWPError( $membership_id, 'Fixture membership creation should succeed.' );
			$this->post_ids[] = $membership_id;
			update_post_meta( $membership_id, '_team_id', $team_id );
		}

		return [
			'team_id'         => $team_id,
			'member_id'       => $member_id,
			'subscription_id' => $subscription_id,
			'membership_id'   => $membership_id,
		];
	}

	/**
	 * Create a pending WooCommerce Teams invitation.
	 *
	 * @param int $team_id Team post ID.
	 */
	private function create_pending_invitation( int $team_id ): void {
		$invitation_id = wp_insert_post(
			[
				'post_type'   => 'wc_team_invitation',
				'post_status' => 'wcmti-pending',
				'post_title'  => self::INVITEE_EMAIL,
				'post_parent' => $team_id,
			]
		);
		$this->assertNotWPError( $invitation_id, 'Fixture invitation creation should succeed.' );
		$this->post_ids[] = $invitation_id;
	}

	/**
	 * Run the command and return the subscriptions it created.
	 *
	 * @param array $flags Flags on top of --product-id.
	 * @return WC_Subscription[]
	 */
	private function migrate( array $flags = [] ): array {
		global $subscriptions_database;
		$existing_ids = array_keys( $subscriptions_database );
		WP_CLI::reset();
		( new Teams_Migration() )->migrate_teams( [], array_merge( [ 'product-id' => self::PRODUCT_ID ], $flags ) );
		return array_diff_key( $subscriptions_database, array_flip( $existing_ids ) );
	}

	/**
	 * The Sub column of a team's row in the end-of-run summary table.
	 *
	 * @param int $team_id Team post ID.
	 * @return string|int|null
	 */
	private function summary_sub_for( int $team_id ) {
		foreach ( WP_CLI::$tables[0]['items'] as $row ) {
			if ( $row['Team'] === $team_id ) {
				return $row['Sub'];
			}
		}
		return null;
	}

	/**
	 * Lines of the end-of-run section that gives each skipped team's reason, keyed
	 * by team ID.
	 *
	 * @return array<int, string>
	 */
	private function summary_skip_reasons(): array {
		$header = false;
		foreach ( WP_CLI::$output as $index => $line ) {
			if ( str_starts_with( $line, '=== SKIPPED: NO ACCESS TO CARRY OVER' ) ) {
				$header = $index;
				break;
			}
		}
		$this->assertNotFalse( $header, 'The summary should have a section for teams skipped with no access.' );
		$reasons = [];
		foreach ( array_slice( WP_CLI::$output, $header + 1 ) as $line ) {
			if ( ! preg_match( '/^Team (\d+): (.+)$/', $line, $matches ) ) {
				break;
			}
			$reasons[ (int) $matches[1] ] = $matches[2];
		}
		return $reasons;
	}

	/**
	 * Teams in which nobody has access today, per run mode.
	 *
	 * @return array[]
	 */
	public function teams_without_access() {
		$past = gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) );
		return [
			'cancelled subscription, expired membership, dry run' => [ [], 'cancelled', 'wcm-expired', '' ],
			'cancelled subscription, expired membership, live' => [ [ 'live' => true ], 'cancelled', 'wcm-expired', '' ],
			'free on-hold subscription, paused membership' => [ [ 'live' => true ], 'on-hold', 'wcm-paused', '' ],
			'never linked, past its end date'              => [ [ 'live' => true ], null, 'wcm-expired', $past ],
			'never linked, past its end date, membership lagging' => [ [ 'live' => true ], null, 'wcm-active', $past ],
			'never linked, no members'                     => [ [ 'live' => true ], null, null, '' ],
			'never linked, membership expired'             => [ [ 'live' => true ], null, 'wcm-expired', '' ],
			// Deleting or trashing a subscription makes WooCommerce Memberships cancel every
			// membership linked to it, and Teams links each seat's membership to the team's
			// subscription, so the cancelled membership is what skips the team.
			'linked subscription deleted, memberships cancelled with it' => [ [ 'live' => true ], 'deleted', 'wcm-cancelled', $past ],
		];
	}

	/**
	 * A team with nothing to reuse and no access to carry over gets no new
	 * subscription, and is reported as SKIPPED rather than as an error. A team on
	 * an active subscription is reused as before, though its only membership has
	 * expired too: the check gates creation only.
	 *
	 * @dataProvider teams_without_access
	 * @param array       $flags               Run-mode flags.
	 * @param string|null $subscription_status Linked subscription status, 'deleted' for one that no longer exists, null for none.
	 * @param string|null $membership_status   The member's team membership status, null for a team with no members.
	 * @param string      $end_date            The team's own end date.
	 */
	public function test_team_with_nobody_holding_access_is_skipped( array $flags, ?string $subscription_status, ?string $membership_status, string $end_date ) {
		$skipped_team = $this->create_team( $subscription_status, $membership_status, $end_date );
		$active_team  = $this->create_team( 'active', 'wcm-expired' );

		$created = $this->migrate( $flags );

		$this->assertSame( 'SKIPPED', $this->summary_sub_for( $skipped_team['team_id'] ), 'The team should show as SKIPPED in the summary.' );
		$this->assertSame( $active_team['subscription_id'], $this->summary_sub_for( $active_team['team_id'] ), 'The active team should reuse its own subscription.' );
		if ( ! empty( $flags['live'] ) ) {
			$this->assertEmpty( $created, 'A live run should create no subscription for the skipped team.' );
		}
		$done_line = end( WP_CLI::$successes );
		$this->assertStringContainsString( '1 skipped with no access to carry over', $done_line, 'The end-of-run line should count the skipped team.' );
		$this->assertStringContainsString( '0 had error(s)', $done_line, 'A skipped team is not an error.' );
	}

	/**
	 * Put a team's linked subscription on a product with group subscriptions
	 * enabled, and give the team a title.
	 *
	 * @param array      $team      The team, from create_team().
	 * @param string     $team_name The team's title.
	 * @param float|null $total     A recurring total to make it a paid subscription.
	 * @return WC_Subscription
	 */
	private function put_on_group_product( array $team, string $team_name, ?float $total = null ) {
		$group_product = wc_create_mock_product(
			[
				'id'   => self::GROUP_PRODUCT_ID,
				'name' => 'Business plan',
				'type' => 'subscription',
				'meta' => [ Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled' => 'yes' ],
			]
		);
		$linked_subscription = wcs_get_subscription( $team['subscription_id'] );
		$linked_subscription->add_product( $group_product );
		if ( null !== $total ) {
			$linked_subscription->set_total( $total );
		}
		$linked_subscription->save();
		wp_update_post(
			[
				'ID'         => $team['team_id'],
				'post_title' => $team_name,
			]
		);
		return $linked_subscription;
	}

	/**
	 * A skipped team's linked subscription on a group product still lists in
	 * the members export, so a live run gives it the team's name; without one
	 * the export shows an empty Group Name. A dry run writes nothing, a name the
	 * subscription already has is kept, and a subscription that is not a group
	 * gets no name.
	 */
	public function test_skipped_team_names_its_linked_group_subscription() {
		$ended_team     = $this->create_team( 'cancelled', 'wcm-expired' );
		$named_team     = $this->create_team( 'expired', 'wcm-expired' );
		$non_group_team = $this->create_team( 'cancelled', 'wcm-expired' );
		$this->put_on_group_product( $ended_team, 'Metro Desk' );
		$this->put_on_group_product( $named_team, 'Night Desk' )
			->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Name set by the publisher' );
		wcs_get_subscription( $named_team['subscription_id'] )->save();
		$group_name_of = fn( array $team ) => wcs_get_subscription( $team['subscription_id'] )->get_meta( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name' );

		$this->migrate();
		$this->assertSame( '', $group_name_of( $ended_team ), 'A dry run should not name the subscription.' );

		$this->migrate( [ 'live' => true ] );
		$this->assertSame( 'SKIPPED', $this->summary_sub_for( $ended_team['team_id'] ), 'The team should still be skipped.' );
		$this->assertSame( 'Metro Desk', $group_name_of( $ended_team ), 'A team nobody has access through should name its subscription.' );
		$this->assertSame( 'Name set by the publisher', $group_name_of( $named_team ), 'A name the subscription already has should be kept.' );
		$this->assertSame( '', $group_name_of( $non_group_team ), 'A subscription that is not a group should get no name.' );
	}

	/**
	 * A team whose paid subscription is on hold gets its group on that same
	 * subscription, never a free one beside it. The group grants nothing while the
	 * payment is outstanding, and its members gain access when the subscription is
	 * active again. A second run in between changes nothing and reports no error.
	 */
	public function test_on_hold_paid_team_is_migrated_in_place() {
		$team         = $this->create_team( 'on-hold', 'wcm-paused' );
		$subscription = $this->put_on_group_product( $team, 'Harbour Desk', 10.0 );
		$this->create_pending_invitation( $team['team_id'] );
		$member_gets_access = function () use ( $team ) {
			Group_Subscription::reset_cache();
			return Access_Rules::has_active_subscription( $team['member_id'], [ self::GROUP_PRODUCT_ID ] );
		};

		$this->migrate();
		$this->assertEmpty( Group_Subscription::get_members( $subscription ), 'A dry run should add nobody.' );

		foreach ( [ 'first run', 're-run while still on hold' ] as $run ) {
			$created = $this->migrate( [ 'live' => true ] );

			$this->assertEmpty( $created, "No second subscription should be created ($run)." );
			$this->assertSame( $team['subscription_id'], $this->summary_sub_for( $team['team_id'] ), "The team should use its own subscription ($run)." );
			$this->assertNotEmpty( preg_grep( '/^Done\. .* 0 had error/', WP_CLI::$successes ), "The team should not count as an error ($run)." );
			$this->assertNotEmpty( preg_grep( '/is on hold/', WP_CLI::$output ), "The run should note that access waits for the payment ($run)." );
			$this->assertNotEmpty( preg_grep( '/1 listed, 0 whose existing links resolve/', WP_CLI::$successes ), "The invitee's link should not count as working yet ($run)." );
			$this->assertSame( [ $team['member_id'] ], Group_Subscription::get_members( $subscription ), "The member should be in the group once ($run)." );
		}
		$this->assertSame( 'on-hold', $subscription->get_status(), 'The migration should not reactivate the subscription.' );
		$this->assertSame( 10.0, $subscription->get_total(), 'The subscription should keep its price.' );
		$this->assertTrue( $subscription->has_product( self::GROUP_PRODUCT_ID ), 'The subscription should keep its product.' );

		$this->assertFalse( $member_gets_access(), 'The member should be refused while the subscription is on hold with no retry due.' );
		$subscription->update_status( 'active' );
		$this->assertTrue( $member_gets_access(), 'The member should get access once the subscription is active again.' );
	}

	/**
	 * A team that already has a migrated group keeps it when the subscription it
	 * was linked to is on hold, so its members are not split across two groups.
	 */
	public function test_on_hold_team_keeps_the_group_it_was_migrated_to() {
		$team     = $this->create_team( 'cancelled', 'wcm-active' );
		$migrated = $this->migrate( [ 'live' => true ] );
		$linked   = $this->put_on_group_product( $team, 'Harbour Desk', 10.0 );
		$linked->update_status( 'on-hold' );

		$this->assertEmpty( $this->migrate( [ 'live' => true ] ), 'The re-run should create nothing.' );

		$this->assertSame( key( $migrated ), $this->summary_sub_for( $team['team_id'] ), 'The team should keep its migrated group.' );
		$this->assertEmpty( Group_Subscription::get_members( $linked ), 'The on-hold subscription should gain no members.' );
	}

	/**
	 * A paid on-hold team whose product no gate accepts is not migrated, but its
	 * subscription still lists in the members export, so it gets the team's name.
	 */
	public function test_on_hold_team_no_gate_accepts_is_only_named() {
		$team         = $this->create_team( 'on-hold', 'wcm-paused' );
		$subscription = $this->put_on_group_product( $team, 'Harbour Desk', 10.0 );
		$gate_id      = Content_Gate::create_gate( [ 'title' => 'Paywall' ] );
		$this->assertNotWPError( $gate_id, 'Fixture gate creation should succeed.' );
		$this->post_ids[] = $gate_id;
		Content_Gate::update_custom_access_settings(
			$gate_id,
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'subscription',
							'value' => [ self::PRODUCT_ID ],
						],
					],
				],
			]
		);

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'ERROR', $this->summary_sub_for( $team['team_id'] ), 'The team should be reported as an error.' );
		$this->assertEmpty( Group_Subscription::get_members( $subscription ), 'Nobody should join a group no gate accepts.' );
		$this->assertSame( 'Harbour Desk', $subscription->get_meta( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name' ), 'The subscription should carry the team\'s name.' );
	}

	/**
	 * An owner with two teams, one on hold and one active, keeps them apart: the
	 * on-hold team is not merged into its sibling's group, which would give its
	 * members access through a payment that is not theirs. An unmarked group with
	 * no team behind it can be the on-hold team's earlier migration, so that one is
	 * used even when the sibling's group comes first.
	 */
	public function test_on_hold_team_stays_out_of_its_sibling_teams_group() {
		$on_hold_team = $this->create_team( 'on-hold', 'wcm-paused' );
		$sibling_team = $this->create_team( 'active', 'wcm-active', '', (int) get_post_field( 'post_author', $on_hold_team['team_id'] ) );
		$this->put_on_group_product( $on_hold_team, 'Harbour Desk', 10.0 );
		$sibling_subscription = $this->put_on_group_product( $sibling_team, 'Metro Desk', 10.0 );
		$sibling_subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$sibling_subscription->save();

		$this->migrate();
		$this->assertSame( $on_hold_team['subscription_id'], $this->summary_sub_for( $on_hold_team['team_id'] ), 'The on-hold team should use its own subscription.' );

		$unmarked_group = wcs_create_subscription(
			[
				'customer_id' => $sibling_subscription->get_user_id(),
				'status'      => 'active',
			]
		);
		$unmarked_group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$unmarked_group->save();

		$this->migrate( [ 'live' => true ] );
		$this->assertSame( $unmarked_group->get_id(), $this->summary_sub_for( $on_hold_team['team_id'] ), 'The on-hold team should use the group no team is linked to.' );
		$this->assertSame( [ $sibling_team['member_id'] ], Group_Subscription::get_members( $sibling_subscription ), 'The sibling group should hold only its own member.' );
	}

	/**
	 * Teams in which someone still has access.
	 *
	 * @return array[]
	 */
	public function teams_with_access() {
		return [
			// A linked team's own end date is not checked: Subscriptions and Memberships end its memberships with the subscription.
			'cancelled subscription, active membership, past team end date' => [ 'cancelled', 'wcm-active', gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) ) ],
			'cancelled subscription, active membership'    => [ 'cancelled', 'wcm-active', '' ],
			'cancelled subscription, pending-cancellation membership' => [ 'cancelled', 'wcm-pending', '' ],
			'never linked, active membership, no end date' => [ null, 'wcm-active', '' ],
			'never linked, active membership, future end date' => [ null, 'wcm-active', gmdate( 'Y-m-d H:i:s', strtotime( '+1 month' ) ) ],
		];
	}

	/**
	 * A team with nothing to reuse gets a new group while someone in it has access
	 * and, for a team never linked to a subscription, while its term runs.
	 *
	 * @dataProvider teams_with_access
	 * @param string|null $subscription_status Linked subscription status, null for none.
	 * @param string|null $membership_status   The member's team membership status, null for none.
	 * @param string      $end_date            The team's own end date.
	 */
	public function test_team_with_access_gets_a_new_group( ?string $subscription_status, ?string $membership_status, string $end_date ) {
		$team = $this->create_team( $subscription_status, $membership_status, $end_date );

		$created = $this->migrate( [ 'live' => true ] );

		$this->assertCount( 1, $created, 'The team should get a new subscription.' );
		$this->assertTrue( (bool) Group_Subscription::user_is_member( $team['member_id'], reset( $created ) ), 'The member with access should be in the new group.' );
	}

	/**
	 * A dry run over three teams never linked to a subscription—one nobody joined,
	 * one holding only a pending invitee, and one whose memberships all expired—
	 * plans nothing for any of them and gives each one's reason in the summary. The
	 * invitee is listed with no group to resolve to.
	 */
	public function test_unlinked_teams_without_access_are_reported_with_a_reason() {
		$empty_team   = $this->create_team( null, null );
		$invited_team = $this->create_team( null, null );
		$expired_team = $this->create_team( null, 'wcm-expired' );
		$this->create_pending_invitation( $invited_team['team_id'] );

		$this->migrate( [ 'only-unlinked' => true ] );

		foreach ( [ $empty_team, $invited_team, $expired_team ] as $team ) {
			$this->assertSame( 'SKIPPED', $this->summary_sub_for( $team['team_id'] ), 'Each team should show as SKIPPED.' );
		}
		$done_lines = preg_grep( '/^Done\. /', WP_CLI::$successes );
		$this->assertStringContainsString( '0 had new subscriptions created', (string) reset( $done_lines ), 'The dry run should plan no subscription.' );
		$reasons = $this->summary_skip_reasons();
		$this->assertSame( 'nobody has joined the team', $reasons[ $empty_team['team_id'] ] ?? null, 'The empty team\'s reason should say nobody joined.' );
		$this->assertSame( 'nobody has joined the team, so its 1 pending invitation(s) will not resolve', $reasons[ $invited_team['team_id'] ] ?? null, 'The invited team\'s reason should name its unresolved invitation.' );
		$this->assertSame( 'nobody in the team has access today', $reasons[ $expired_team['team_id'] ] ?? null, 'The expired team\'s reason should say nobody has access.' );
		$invitation_table = end( WP_CLI::$tables );
		$this->assertContains(
			[
				'team_id' => $invited_team['team_id'],
				'sub'     => '—',
				'invitee' => self::INVITEE_EMAIL,
			],
			$invitation_table['items'],
			'The invitee should be listed with no group to resolve to.'
		);
	}

	/**
	 * A team never linked to a subscription ends on its own end date, and the group
	 * created for it ends then too.
	 */
	public function test_unlinked_team_end_date_carries_to_the_new_group() {
		$end_date = gmdate( 'Y-m-d H:i:s', strtotime( '+3 months' ) );
		$this->create_team( null, 'wcm-active', $end_date );

		$created = $this->migrate(
			[
				'live'          => true,
				'only-unlinked' => true,
			]
		);

		$this->assertCount( 1, $created, 'The team should get a new subscription.' );
		$this->assertSame( $end_date, reset( $created )->get_date( 'end' ), 'The new group should end on the team\'s end date.' );
	}

	/**
	 * A team migrated on an earlier run keeps being re-updated once its members'
	 * access lapses, rather than being skipped: the check never reaches a team
	 * that already has a group.
	 */
	public function test_previously_migrated_team_is_re_updated_after_access_lapses() {
		$team  = $this->create_team( 'cancelled', 'wcm-active' );
		$group = $this->migrate( [ 'live' => true ] );
		$this->assertCount( 1, $group, 'Fixture check: the first run creates the group.' );
		wp_update_post(
			[
				'ID'          => $team['membership_id'],
				'post_status' => 'wcm-expired',
			]
		);

		$created = $this->migrate( [ 'live' => true ] );

		$this->assertEmpty( $created, 'The re-run should create nothing.' );
		$this->assertSame( key( $group ), $this->summary_sub_for( $team['team_id'] ), 'The re-run should re-update the group from the first run.' );
	}

	/**
	 * --include-ended-teams creates a group for every team with nothing to reuse,
	 * whether or not anyone in it has access.
	 */
	public function test_include_ended_teams_creates_a_group_for_every_team() {
		$this->create_team( 'cancelled', 'wcm-expired' );

		$created = $this->migrate(
			[
				'live'                => true,
				'include-ended-teams' => true,
			]
		);

		$this->assertCount( 1, $created, 'The ended team should get a new subscription.' );
	}

	/**
	 * --team-ids scopes a run to the listed teams, so with --include-ended-teams it
	 * creates a group for one skipped team and leaves the site's other ended teams alone.
	 */
	public function test_team_ids_scopes_include_ended_teams_to_one_team() {
		$rescued_team = $this->create_team( null, null );
		$ended_team   = $this->create_team( 'cancelled', 'wcm-expired' );

		$created = $this->migrate(
			[
				'live'                => true,
				'include-ended-teams' => true,
				'team-ids'            => (string) $rescued_team['team_id'],
			]
		);

		$this->assertCount( 1, $created, 'Only the listed team should get a new subscription.' );
		$this->assertSame( (string) $rescued_team['team_id'], (string) reset( $created )->get_meta( Teams_Migration::MIGRATED_TEAM_ID_META_KEY ), 'The new subscription should be the listed team\'s group.' );
		$this->assertNull( $this->summary_sub_for( $ended_team['team_id'] ), 'A team not on the list should not be processed.' );
	}

	/**
	 * --team-ids values that name no team.
	 *
	 * @return array[]
	 */
	public function team_ids_without_an_id() {
		return [
			'empty value, as from an unset shell variable' => [ '' ],
			'separators only'                              => [ ',' ],
		];
	}

	/**
	 * A --team-ids value that names no team stops the run rather than widening it
	 * to every team.
	 *
	 * @dataProvider team_ids_without_an_id
	 * @param string $team_ids The --team-ids value.
	 */
	public function test_team_ids_without_an_id_stops_the_run( string $team_ids ) {
		$this->create_team( 'cancelled', 'wcm-expired' );

		try {
			$this->migrate(
				[
					'live'                => true,
					'include-ended-teams' => true,
					'team-ids'            => $team_ids,
				]
			);
			$this->fail( 'The run should stop on a --team-ids value with no IDs.' );
		} catch ( WP_CLI_Mock_Exception $e ) {
			$this->assertStringContainsString( '--team-ids', $e->getMessage(), 'The error should name the flag.' );
		}
		global $subscriptions_database;
		$this->assertCount( 1, $subscriptions_database, 'Nothing should be created beyond the fixture subscription.' );
	}

	/**
	 * A --team-ids entry that is not a published team stops the run before it
	 * writes anything, rather than quietly migrating fewer teams than listed.
	 */
	public function test_team_ids_rejects_an_id_that_is_not_a_team() {
		$team = $this->create_team( null, 'wcm-active' );

		try {
			$this->migrate(
				[
					'live'     => true,
					'team-ids' => $team['team_id'] . ',' . $team['membership_id'],
				]
			);
			$this->fail( 'The run should stop on an ID that is not a team.' );
		} catch ( WP_CLI_Mock_Exception $e ) {
			$this->assertStringContainsString( (string) $team['membership_id'], $e->getMessage(), 'The error should name the ID that is not a team.' );
		}
		global $subscriptions_database;
		$this->assertEmpty( $subscriptions_database, 'Nothing should be created.' );
	}
}
