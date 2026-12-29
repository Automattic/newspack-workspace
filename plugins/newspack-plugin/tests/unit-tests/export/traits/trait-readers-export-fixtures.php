<?php
/**
 * Shared fixtures for the readers and subscriptions export tests.
 *
 * @package Newspack\Tests
 */

use Newspack\Complimentary_Access;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Print_Products;
use Newspack\WooCommerce_Products;

/**
 * Seeds one fixed set of readers, products and subscriptions.
 *
 * IDs, dates and last-active times are fixed, so the output of an export built
 * on them is stable. Only user IDs vary between runs: map them with the
 * `users` list that `seed_export_fixtures()` returns.
 *
 * The class using this trait must load the WooCommerce mocks first:
 * `tests/mocks/wc-mocks.php` and `tests/mocks/wcs-gifting-mock.php`.
 */
trait Readers_Export_Fixtures {

	/**
	 * Seed the fixture readers, products and subscriptions.
	 *
	 * Resets the mock subscription and product stores first, and the print
	 * lookups with them, so it doesn't depend on what an earlier test left
	 * behind. A product another test marked print would add a Print column.
	 *
	 * @return array {
	 *     The IDs that were seeded.
	 *
	 *     @type array<string,int> $users         User ID, keyed by login.
	 *     @type array<string,int> $subscriptions Subscription ID, keyed by fixture key.
	 * }
	 */
	protected function seed_export_fixtures(): array {
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		Print_Products::reset_cache();
		WCS_Gifting::$recipients = [];
		delete_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT );

		$users = [];
		foreach ( [ 'alice', 'bob', 'carol', 'dave', 'erin', 'frank', 'grace', 'heidi', 'ivan', 'judy', 'ken', 'leo', 'mia' ] as $login ) {
			$users[ $login ] = self::factory()->user->create(
				[
					'user_login' => $login,
					'user_email' => $login . '@example.test',
					'first_name' => ucfirst( $login ),
					'last_name'  => 'Reader',
				]
			);
		}
		// Fixed "last active" times for a few readers; the rest have no record.
		foreach ( [
			'alice' => '2026-07-01 08:00:00',
			'bob'   => '2026-07-02 08:00:00',
			'heidi' => '2026-07-03 08:00:00',
			'ivan'  => '2026-07-04 08:00:00',
		] as $login => $last_active ) {
			update_user_meta( $users[ $login ], 'wc_last_active', (string) strtotime( $last_active . ' UTC' ) );
		}

		$this->seed_export_fixture_products();

		$digital = [ 11, 'Digital Monthly' ];
		$print   = [ 12, 'Print Weekly' ];
		$team    = [ 13, 'Team Plan' ];
		$give    = [ 14, 'Monthly Giving' ];
		// The mock order numbers itself, so the subscription's parent ID is set by hand.
		$failed = wc_create_order( [ 'status' => 'failed' ] );

		$subscriptions = [
			'alice_digital' => $this->seed_export_subscription( 201, $users['alice'], 'active', $digital ),
			'bob_print'     => $this->seed_export_subscription( 202, $users['bob'], 'pending-cancel', $print ),
			'carol_digital' => $this->seed_export_subscription( 203, $users['carol'], 'on-hold', $digital ),
			'dave_digital'  => $this->seed_export_subscription( 204, $users['dave'], 'cancelled', $digital, [ 'end' => '2026-05-01 09:00:00' ] ),
			'erin_print'    => $this->seed_export_subscription( 205, $users['erin'], 'expired', $print, [ 'end' => '2026-06-01 09:00:00' ] ),
			'gift_to_grace' => $this->seed_export_subscription( 206, $users['frank'], 'active', $print ),
			'heidi_group'   => $this->seed_export_subscription(
				207,
				$users['heidi'],
				'active',
				$team,
				[],
				[
					Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled' => 'yes',
					Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name' => 'Newsroom Team',
				]
			),
			'ken_comp'      => $this->seed_export_subscription( 208, $users['ken'], 'active', $digital, [], [ Complimentary_Access::META_KEY => 'yes' ] ),
			'mia_donation'  => $this->seed_export_subscription( 209, $users['mia'], 'active', $give ),
			'alice_unpaid'  => $this->seed_export_subscription(
				210,
				$users['alice'],
				'cancelled',
				$digital,
				[ 'end' => '2026-04-01 09:00:00' ],
				[],
				[
					'parent_id'    => 9210,
					'parent_order' => $failed,
				]
			),
		];

		// A gift stays owned by its buyer; the recipient sees it in their own subscriptions.
		WCS_Gifting::$recipients[ $subscriptions['gift_to_grace'] ] = $users['grace'];
		$gift_id = $subscriptions['gift_to_grace'];
		add_filter(
			'wcs_get_users_subscriptions',
			function ( $found, $user_id ) use ( $gift_id, $users ) {
				if ( (int) $user_id === $users['grace'] ) {
					$found[ $gift_id ] = wcs_get_subscription( $gift_id );
				}
				return $found;
			},
			10,
			2
		);

		// A group's members join by user meta; the owner is not one of them.
		foreach ( [ 'ivan', 'judy' ] as $member ) {
			add_user_meta( $users[ $member ], Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscriptions['heidi_group'] );
		}

		return [
			'users'         => $users,
			'subscriptions' => $subscriptions,
		];
	}

	/**
	 * Register the fixture products with the WooCommerce mock.
	 *
	 * Product 14 is flagged as a donation. None is flagged as print.
	 */
	private function seed_export_fixture_products(): void {
		$products = [
			11 => [ 'Digital Monthly', true ],
			12 => [ 'Print Weekly', false ],
			13 => [ 'Team Plan', false ],
			14 => [ 'Monthly Giving', true ],
		];
		foreach ( $products as $product_id => [ $name, $virtual ] ) {
			wc_create_mock_product(
				[
					'id'      => $product_id,
					'name'    => $name,
					'type'    => 'subscription',
					'status'  => 'publish',
					'virtual' => $virtual,
				]
			);
		}
		update_post_meta( 14, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
	}

	/**
	 * Seed a variable subscription with two variations, and one active
	 * subscription on its first variation.
	 *
	 * Kept out of seed_export_fixtures(), so the pinned export outputs that
	 * seed feeds stay as they are. Call it after that seed. The products are
	 * published as posts too, because the plan filter finds a plan's products
	 * by post title.
	 *
	 * Product 15 is "Digital Plus". Its variations are 16, "Digital Plus -
	 * Monthly", and 17, "Digital Plus - Annual". The subscription's line item
	 * names the parent as its product and variation 16 as its variation, as
	 * WooCommerce stores one.
	 *
	 * @param int $owner_id The subscriber's user ID.
	 * @return int The subscription ID, 220.
	 */
	protected function seed_export_variation_fixture( int $owner_id ): int {
		$variations = [
			16 => 'Digital Plus - Monthly',
			17 => 'Digital Plus - Annual',
		];
		$products   = [
			15 => [ 'Digital Plus', 'variable-subscription', 'product', 0 ],
		];
		foreach ( $variations as $id => $name ) {
			$products[ $id ] = [ $name, 'subscription_variation', 'product_variation', 15 ];
		}
		foreach ( $products as $id => [ $name, $type, $post_type, $parent_id ] ) {
			wc_create_mock_product(
				[
					'id'        => $id,
					'name'      => $name,
					'type'      => $type,
					'status'    => 'publish',
					'virtual'   => true,
					'parent_id' => $parent_id,
					'children'  => 15 === $id ? array_keys( $variations ) : [],
				]
			);
			$this->assertSame(
				$id,
				wp_insert_post(
					[
						'import_id'   => $id,
						'post_type'   => $post_type,
						'post_parent' => $parent_id,
						'post_title'  => $name,
						'post_status' => 'publish',
					]
				),
				"Product post $id takes its fixed ID."
			);
		}
		return $this->seed_export_subscription( 220, $owner_id, 'active', [ 15, 'Digital Plus - Monthly', 16 ] );
	}

	/**
	 * Mark fixture products as print, the way the product editor saves the mark.
	 *
	 * The print lookups are memoized per request, so they are reset too.
	 *
	 * @param int ...$product_ids Product IDs.
	 */
	protected function mark_export_fixture_print( int ...$product_ids ): void {
		foreach ( $product_ids as $product_id ) {
			wc_get_product( $product_id )->update_meta_data( Print_Products::META_KEY, 'yes' );
		}
		Print_Products::reset_cache();
	}

	/**
	 * Create one fixture subscription on a single product.
	 *
	 * @param int    $id       Fixed subscription ID.
	 * @param int    $owner_id Owner's user ID.
	 * @param string $status   Subscription status, without the `wc-` prefix.
	 * @param array  $product  Product ID and name, and a variation ID when the item is on a variation.
	 * @param array  $dates    Schedule dates to set beyond the defaults.
	 * @param array  $meta     Subscription meta.
	 * @param array  $extra    Further subscription data.
	 * @return int The subscription ID.
	 */
	private function seed_export_subscription( int $id, int $owner_id, string $status, array $product, array $dates = [], array $meta = [], array $extra = [] ): int {
		$user     = get_userdata( $owner_id );
		$created  = sprintf( '2026-03-%02d 09:00:00', $id - 200 );
		$subscription = wcs_create_subscription(
			array_merge(
				[
					'id'                 => $id,
					'customer_id'        => $owner_id,
					'status'             => $status,
					'date_created'       => $created,
					'billing_period'     => 'month',
					'billing_interval'   => 1,
					'total'              => '10.00',
					'currency'           => 'USD',
					'items'              => [
						new WC_Order_Item_Product(
							[
								'name'       => $product[1],
								'product_id' => $product[0],
								'quantity'   => 1,
							] + ( isset( $product[2] ) ? [ 'variation_id' => $product[2] ] : [] )
						),
					],
					'dates'              => array_merge(
						[
							'start'                   => $created,
							'trial_end'               => 0,
							'next_payment'            => 'active' === $status ? '2026-12-01 09:00:00' : 0,
							'last_order_date_created' => '2026-11-01 09:00:00',
							'end'                     => 0,
						],
						$dates
					),
					'billing_first_name' => $user->first_name,
					'billing_last_name'  => $user->last_name,
					'billing_email'      => $user->user_email,
					'meta'               => $meta,
				],
				$extra
			)
		);
		return $subscription->get_id();
	}
}
