<?php
/**
 * Access abilities, and the group owner/manager/member model inside them.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Tests\Unit\Abilities;

use Newspack\Abilities\Audit_Log;
use Newspack\Abilities\Registry;
use Newspack\Complimentary_Access;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;

/**
 * Access abilities.
 *
 * @group reader-abilities
 */
class Test_Access_Abilities extends \WP_UnitTestCase {

	const GRANT  = 'newspack/grant-access';
	const REVOKE = 'newspack/revoke-access';

	/**
	 * Load the WooCommerce mocks.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/payment-tokens-mocks.php';
	}

	/**
	 * Reset the mocks and register the abilities.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database;
		$subscriptions_database = [];
		Group_Subscription::reset_cache();
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		Group_Subscription::reset_cache();
		parent::tear_down();
	}

	/**
	 * A reader account.
	 */
	private function reader(): int {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $user_id, '_newspack_reader', true );
		return $user_id;
	}

	/**
	 * An active group subscription with five seats.
	 *
	 * @param int $owner_id The owner, who pays.
	 */
	private function group( int $owner_id ): \WC_Subscription {
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $owner_id,
				'status'      => 'active',
				'total'       => '120.00',
			]
		);
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit', '5' );
		Group_Subscription::reset_cache();
		return $subscription;
	}

	/**
	 * Make a user a member and then a manager of a group.
	 *
	 * @param int              $user_id The user.
	 * @param \WC_Subscription $group   The group.
	 */
	private function make_manager( int $user_id, \WC_Subscription $group ): void {
		add_user_meta( $user_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		Group_Subscription::reset_cache();
		Group_Subscription::add_manager( $group, $user_id );
		Group_Subscription::reset_cache();
	}

	/**
	 * Run an ability with fresh group caches.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Input.
	 */
	private function call( string $name, array $input ) {
		Group_Subscription::reset_cache();
		$result = wp_get_ability( $name )->execute( $input );
		Group_Subscription::reset_cache();
		return $result;
	}

	/**
	 * A group owner manages members of their own group only.
	 */
	public function test_a_group_owner_manages_members_of_their_own_group_only() {
		$owner_id      = $this->reader();
		$own_group     = $this->group( $owner_id );
		$someone_elses = $this->group( $this->reader() );
		$new_member_id = $this->reader();
		wp_set_current_user( $owner_id );

		$added = $this->call(
			self::GRANT,
			[
				'method'          => 'group',
				'user_id'         => $new_member_id,
				'subscription_id' => $own_group->get_id(),
			]
		);
		$this->assertTrue( $added['added'] );
		$this->assertContains( $new_member_id, Group_Subscription::get_members( $own_group ) );

		$refused = $this->call(
			self::GRANT,
			[
				'method'          => 'group',
				'user_id'         => $new_member_id,
				'subscription_id' => $someone_elses->get_id(),
			]
		);
		$this->assertSame( 'ability_invalid_permissions', $refused->get_error_code(), 'A manager of one group is nobody in another.' );

		$removed = $this->call(
			self::REVOKE,
			[
				'method'          => 'group',
				'user_id'         => $new_member_id,
				'subscription_id' => $own_group->get_id(),
			]
		);
		$this->assertTrue( $removed['removed'] );
		// The group keeps a record of the removal even with no reason given.
		$this->assertStringStartsWith( 'Removed user #' . $new_member_id, end( $own_group->data['order_notes'] ) );

		$row = Audit_Log::get_rows( [ 'outcome' => 'ok' ], 1 )[0];
		$this->assertSame( $owner_id, (int) $row['actor_user_id'] );
		$this->assertSame( $new_member_id, (int) $row['reader_user_id'] );
	}

	/**
	 * A group manager cannot remove a peer manager or grant anything else.
	 */
	public function test_a_group_manager_cannot_remove_a_peer_manager_or_grant_anything_else() {
		$owner_id   = $this->reader();
		$group      = $this->group( $owner_id );
		$manager_id = $this->reader();
		$peer_id    = $this->reader();
		$this->make_manager( $manager_id, $group );
		$this->make_manager( $peer_id, $group );
		wp_set_current_user( $manager_id );

		$peer_removal = $this->call(
			self::REVOKE,
			[
				'method'          => 'group',
				'user_id'         => $peer_id,
				'subscription_id' => $group->get_id(),
			]
		);
		$this->assertWPError( $peer_removal, 'The group\'s own rule: a manager never removes a peer manager.' );
		$this->assertContains( $peer_id, Group_Subscription::get_members( $group ) );

		$complimentary = $this->call(
			self::GRANT,
			[
				'method'          => 'complimentary',
				'user_id'         => $manager_id,
				'subscription_id' => $group->get_id(),
				'product_id'      => 1,
			]
		);
		$this->assertSame( 'ability_invalid_permissions', $complimentary->get_error_code(), 'Group scope covers group membership, nothing else.' );
	}

	/**
	 * Members of a group that is no longer active do not change, as on the
	 * group's own member routes.
	 */
	public function test_an_inactive_group_keeps_its_members() {
		$owner_id = $this->reader();
		$group    = $this->group( $owner_id );
		$group->update_status( 'cancelled' );
		wp_set_current_user( $owner_id );

		$result = $this->call(
			self::GRANT,
			[
				'method'          => 'group',
				'user_id'         => $this->reader(),
				'subscription_id' => $group->get_id(),
			]
		);
		$this->assertSame( 'newspack_group_subscription_not_manageable', $result->get_error_code() );
	}

	/**
	 * A complimentary grant creates a store record, so it needs store staff:
	 * an administrator without store access manages reader accounts but not
	 * this.
	 */
	public function test_complimentary_access_needs_store_staff() {
		$site_admin_without_store = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $site_admin_without_store );

		$result = $this->call(
			self::GRANT,
			[
				'method'     => 'complimentary',
				'user_id'    => $this->reader(),
				'product_id' => 1,
			]
		);
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * The owner is never removed even by store staff.
	 */
	public function test_the_owner_is_never_removed_even_by_store_staff() {
		$owner_id = $this->reader();
		$group    = $this->group( $owner_id );
		$staff_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $staff_id )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $staff_id );

		$result = $this->call(
			self::REVOKE,
			[
				'method'          => 'group',
				'user_id'         => $owner_id,
				'subscription_id' => $group->get_id(),
			]
		);
		$this->assertSame( 'newspack_access_owner_not_removable', $result->get_error_code() );
	}

	/**
	 * What the Inbox analyzer relies on to decide which abilities a model may
	 * call: only reads are readonly, and every money ability marks its
	 * control keys so they are never shown to a model.
	 */
	public function test_annotations_tell_a_model_caller_what_is_safe() {
		$abilities = array_filter( wp_get_abilities(), fn( $ability ) => Registry::CATEGORY === $ability->get_category() );
		$this->assertNotEmpty( $abilities );
		foreach ( $abilities as $ability ) {
			$annotations = $ability->get_meta()['annotations'];
			$name        = $ability->get_name();
			$this->assertSame( Registry::TIER_READ === $ability->get_tier(), $annotations['readonly'], "$name: readonly iff a read." );
			if ( 'newspack/send-password-reset' !== $name ) {
				$this->assertSame( ! $annotations['readonly'], $annotations['destructive'], "$name: every change is destructive." );
			}
			if ( Registry::TIER_MONEY === $ability->get_tier() ) {
				$properties = $ability->get_input_schema()['properties'];
				$this->assertTrue( $properties['approval_id']['x-newspack-control'] );
				$this->assertTrue( $properties['idempotency_key']['x-newspack-control'] );
			}
			$this->assertFalse( $ability->get_meta()['show_in_rest'], "$name: not on core's REST endpoints yet." );
		}
	}

	/**
	 * Input missing what its method needs is refused by name, never run as a
	 * no-op that reports success.
	 */
	public function test_a_method_without_its_inputs_is_refused_by_name() {
		$owner_id = $this->reader();
		$group    = $this->group( $owner_id );
		$staff_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $staff_id )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $staff_id );

		$revoke = $this->call(
			'newspack/revoke-access',
			[
				'method'          => 'group',
				'subscription_id' => $group->get_id(),
			]
		);
		$this->assertSame( 'newspack_access_input_missing', $revoke->get_error_code() );
		$this->assertSame( [ 'user_id' ], $revoke->get_error_data()['missing'] );

		$grant = $this->call(
			'newspack/grant-access',
			[
				'method'  => 'complimentary',
				'user_id' => $this->reader(),
			]
		);
		$this->assertSame( [ 'product_id' ], $grant->get_error_data()['missing'] );
	}

	/**
	 * A subscription product the product mock can load.
	 *
	 * @param string $status        Post status.
	 * @param bool   $complimentary Whether it is flagged complimentary.
	 */
	private function product( string $status, bool $complimentary ): int {
		global $products_database;
		$product_id = self::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_status' => $status,
			]
		);
		if ( $complimentary ) {
			update_post_meta( $product_id, Complimentary_Access::META_KEY, 'yes' );
		}
		$products_database[ $product_id ] = new \WC_Product(
			[
				'id'     => $product_id,
				'name'   => 'Product ' . $product_id,
				'type'   => 'subscription',
				'status' => $status,
				'meta'   => $complimentary ? [ Complimentary_Access::META_KEY => 'yes' ] : [],
			]
		);
		return $product_id;
	}

	/**
	 * The complimentary product list holds what a grant would accept: a
	 * flagged, published product, never a draft or an unflagged one.
	 */
	public function test_complimentary_products_are_the_ones_a_grant_accepts() {
		$grantable = $this->product( 'publish', true );
		$this->product( 'draft', true );
		$this->product( 'publish', false );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$listed = $this->call( 'newspack/list-complimentary-products', [] );

		$this->assertSame(
			[
				[
					'product_id' => $grantable,
					'name'       => 'Product ' . $grantable,
				],
			],
			$listed['products']
		);
		$this->assertTrue( $listed['complete'] );
	}

	/**
	 * Revoking complimentary access writes the reason staff gave into the
	 * subscription's cancellation note.
	 */
	public function test_a_revoke_records_its_reason_on_the_subscription() {
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $this->reader(),
				'status'      => 'active',
				'meta'        => [ Complimentary_Access::META_KEY => 'yes' ],
			]
		);
		$store_staff = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $store_staff )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $store_staff );

		$this->call(
			self::REVOKE,
			[
				'method'          => 'complimentary',
				'subscription_id' => $subscription->get_id(),
				'reason'          => 'Reader asked to stop.',
			]
		);

		$this->assertSame( 'cancelled', $subscription->get_status() );
		$this->assertStringEndsWith( 'Reason: Reader asked to stop.', end( $subscription->data['status_updates'] )['note'] );
	}
}
