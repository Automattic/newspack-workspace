<?php
/**
 * Tests for access through institutions on the My Account Subscriptions page.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gate;
use Newspack\Institution;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Institution_Access;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_My_Account;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';

/**
 * The Subscriptions page lists the institutions that give the reader access.
 *
 * @group My_Account_Institution_Access
 */
class Newspack_Test_My_Account_Institution_Access extends WP_UnitTestCase {

	/**
	 * An institution matching the reader's email domain, which a gate uses alone.
	 *
	 * @var int
	 */
	private $university_id;

	/**
	 * The signed-in reader, verified, with an address at the university's domain.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * The gate that uses the university.
	 *
	 * @var int
	 */
	private $university_gate_id;

	/**
	 * The visitor address before the test, restored afterwards.
	 *
	 * @var string|null
	 */
	private $remote_addr;

	/**
	 * Set up an institution, a gate using it, and a reader.
	 */
	public function set_up() {
		parent::set_up();
		$this->remote_addr = $this->visitor_ip();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		global $orders_database, $subscriptions_database;
		$orders_database        = [];
		$subscriptions_database = [];

		$this->university_id = Institution::create( 'Example University &amp; College', '', [ 'email_domain' => 'university.example.test' ] );
		$this->university_gate_id = $this->create_gate( [ [ self::institution_rule( $this->university_id ) ] ] );

		$this->reader_id = $this->create_reader( 'lena@university.example.test' );
		wp_set_current_user( $this->reader_id );
		$this->reset_caches();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$this->set_visitor_ip( $this->remote_addr );
		wp_set_current_user( 0 );
		$this->reset_caches();
		parent::tear_down();
	}

	/**
	 * The visitor address.
	 *
	 * @return string|null
	 */
	private function visitor_ip(): ?string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPressVIPMinimum.Variables
		return $_SERVER['REMOTE_ADDR'] ?? null;
	}

	/**
	 * Set the visitor address.
	 *
	 * @param string|null $ip Address, or null to unset it.
	 */
	private function set_visitor_ip( ?string $ip ): void {
		// phpcs:disable WordPressVIPMinimum.Variables
		if ( null === $ip ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $ip;
		}
		// phpcs:enable WordPressVIPMinimum.Variables
	}

	/**
	 * Clear the memos the listing reads through.
	 */
	private function reset_caches(): void {
		Institution::invalidate_cache();
		Institution::reset_matching_cache();
		My_Account_Donations::reset_cache();
	}

	/**
	 * A verified reader with the given address.
	 *
	 * @param string $email Email address.
	 * @return int User ID.
	 */
	private function create_reader( string $email ): int {
		$user_id = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => $email,
			]
		);
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		return $user_id;
	}

	/**
	 * An institution rule naming the given institutions.
	 *
	 * @param int ...$institution_ids Institution IDs.
	 * @return array
	 */
	private static function institution_rule( int ...$institution_ids ): array {
		return [
			'slug'  => 'institution',
			'value' => $institution_ids,
		];
	}

	/**
	 * Create a published gate with custom access on.
	 *
	 * @param array  $access_rules Access rule groups.
	 * @param string $status       Post status.
	 * @param bool   $active       Whether custom access is on.
	 * @return int Gate ID.
	 */
	private function create_gate( array $access_rules, string $status = 'publish', bool $active = true ): int {
		$gate_id = $this->factory->post->create(
			[
				'post_type'   => Content_Gate::GATE_CPT,
				'post_status' => $status,
			]
		);
		update_post_meta(
			$gate_id,
			'custom_access',
			[
				'active'       => $active,
				'access_rules' => $access_rules,
			]
		);
		return $gate_id;
	}

	/**
	 * The menu from the real filter chain: the Donations item (999), the base menu
	 * filter (1000) and the v1 menu filter (1001).
	 *
	 * @return string[] Menu item keys.
	 */
	private function filtered_menu_keys(): array {
		$callbacks = [
			999  => [ My_Account_Donations::class, 'add_menu_item' ],
			1000 => [ WooCommerce_My_Account::class, 'my_account_menu_items' ],
			1001 => [ My_Account_UI_V1::class, 'my_account_menu_items' ],
		];
		$added     = [];
		foreach ( $callbacks as $priority => $callback ) {
			if ( $priority !== has_filter( 'woocommerce_account_menu_items', $callback ) ) {
				add_filter( 'woocommerce_account_menu_items', $callback, $priority );
				$added[ $priority ] = $callback;
			}
		}
		$items = apply_filters(
			'woocommerce_account_menu_items',
			[
				'edit-account'    => 'Account settings',
				'subscriptions'   => 'Subscriptions',
				'orders'          => 'Orders',
				'customer-logout' => 'Log out',
			]
		);
		foreach ( $added as $priority => $callback ) {
			remove_filter( 'woocommerce_account_menu_items', $callback, $priority );
		}
		return array_keys( $items );
	}

	/**
	 * A reader whose email domain an institution matches has it listed, by its decoded
	 * name, as matched by email domain.
	 */
	public function test_lists_an_institution_the_reader_matches_by_email_domain() {
		$entries = My_Account_Institution_Access::get_entries( $this->reader_id );

		$this->assertSame(
			[
				[
					'id'    => $this->university_id,
					'name'  => 'Example University & College',
					'match' => 'email_domain',
				],
			],
			$entries
		);
	}

	/**
	 * An institution the reader matches both ways is named by the email domain, which
	 * holds wherever the reader is; one matched only by reader data is named by that.
	 */
	public function test_names_the_match_that_holds_wherever_the_reader_is() {
		// Reader-data rules match only keys the server writes, so `org` has to be one.
		add_filter(
			'newspack_reader_data_read_only_keys',
			function ( $keys ) {
				return array_merge( $keys, [ 'org' ] );
			}
		);
		Newspack\Reader_Data_Trust::reset_cache();
		update_post_meta( $this->university_id, Institution::META_PREFIX . 'reader_data', 'org=example' );
		$library_id = Institution::create( 'Example Library', '', [ 'reader_data' => 'org=example' ] );
		$this->create_gate( [ [ self::institution_rule( $library_id ) ] ] );
		Newspack\Reader_Data::update_item( $this->reader_id, 'org', 'example' );
		$this->reset_caches();

		$entries = My_Account_Institution_Access::get_entries( $this->reader_id );

		$this->assertSame( [ 'Example Library', 'Example University & College' ], array_column( $entries, 'name' ) );
		$this->assertSame( [ 'reader_data', 'email_domain' ], array_column( $entries, 'match' ) );
	}

	/**
	 * A reader the institution's rules don't match has nothing listed.
	 */
	public function test_leaves_out_an_institution_the_reader_does_not_match() {
		$other_reader = $this->create_reader( 'sam@example.test' );

		$this->assertSame( [], My_Account_Institution_Access::get_entries( $other_reader ) );
	}

	/**
	 * An institution the reader matches but no gate names gives no access.
	 */
	public function test_leaves_out_an_institution_no_gate_uses() {
		$library_id = Institution::create( 'Example Library', '', [ 'email_domain' => 'university.example.test' ] );
		$this->reset_caches();

		$this->assertTrue( Institution::user_matches_institution( $this->reader_id, Institution::get_cached_institutions()[ $library_id ] ) );
		$this->assertSame( [ $this->university_id ], array_column( My_Account_Institution_Access::get_entries( $this->reader_id ), 'id' ) );
	}

	/**
	 * An institution a gate counts only alongside another rule gives no access by itself.
	 */
	public function test_leaves_out_an_institution_a_gate_pairs_with_another_rule() {
		$library_id = Institution::create( 'Example Library', '', [ 'email_domain' => 'university.example.test' ] );
		$this->create_gate(
			[
				[
					self::institution_rule( $library_id ),
					[
						'slug'  => 'subscription',
						'value' => [ 9401 ],
					],
				],
			]
		);
		$this->reset_caches();

		$this->assertSame( [ $this->university_id ], array_column( My_Account_Institution_Access::get_entries( $this->reader_id ), 'id' ) );
	}

	/**
	 * WooCommerce's own My Account has no template for the list, so it neither keeps
	 * the Subscriptions page nor stops the redirect to a single subscription.
	 */
	public function test_lists_nothing_on_woocommerce_my_account() {
		$use_woocommerce_my_account = fn() => '0.0.0';
		add_filter( 'newspack_my_account_version', $use_woocommerce_my_account );

		$this->assertFalse( My_Account_Institution_Access::is_enabled() );
		$this->assertSame( [], My_Account_Institution_Access::get_entries( $this->reader_id ) );
		$this->assertFalse( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertTrue( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );

		remove_filter( 'newspack_my_account_version', $use_woocommerce_my_account );
	}

	/**
	 * A reader whose only access is through an institution still has a Subscriptions page.
	 * Our redirect filter, at priority 20, overrides WooCommerce_My_Account's, which answers
	 * true without reading the value it is given, so the tab keeps leading to the page that
	 * lists the institution.
	 */
	public function test_institution_access_keeps_the_subscriptions_page() {
		add_filter( 'wcs_my_account_redirect_to_single_subscription', [ WooCommerce_My_Account::class, 'redirect_to_single_subscription' ] );
		wp_set_current_user( $this->create_reader( 'sam@example.test' ) );
		$this->reset_caches();

		$this->assertFalse( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertTrue( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );

		wp_set_current_user( $this->reader_id );
		$this->reset_caches();

		$this->assertTrue( My_Account_Donations::current_user_has_subscriptions_page() );
		$this->assertFalse( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );
	}

	/**
	 * A gate that is a draft, or has custom access off, doesn't count.
	 *
	 * @dataProvider provide_gates_that_do_not_count
	 *
	 * @param string $status Gate status.
	 * @param bool   $active Whether custom access is on.
	 */
	public function test_leaves_out_an_institution_only_an_uncounted_gate_names( string $status, bool $active ) {
		$library_id = Institution::create( 'Example Library', '', [ 'email_domain' => 'university.example.test' ] );
		$this->create_gate( [ [ self::institution_rule( $library_id ) ] ], $status, $active );
		$this->reset_caches();

		$this->assertSame( [ $this->university_id ], array_column( My_Account_Institution_Access::get_entries( $this->reader_id ), 'id' ) );
	}

	/**
	 * Gates that name an institution without counting.
	 *
	 * @return array[]
	 */
	public function provide_gates_that_do_not_count(): array {
		return [
			'draft gate'        => [ 'draft', true ],
			'custom access off' => [ 'publish', false ],
		];
	}

	/**
	 * With no gate naming an institution, nothing is listed even when the reader matches one.
	 */
	public function test_lists_nothing_when_no_gate_names_an_institution() {
		wp_delete_post( $this->university_gate_id, true );
		$this->reset_caches();

		$this->assertTrue( Institution::user_matches_institution( $this->reader_id, Institution::get_cached_institutions()[ $this->university_id ] ) );
		$this->assertSame( [], My_Account_Institution_Access::get_entries( $this->reader_id ) );
	}

	/**
	 * An institution that applies to the reader only through its network is never listed,
	 * on the network or off it, and does not create the Subscriptions page.
	 */
	public function test_leaves_out_an_institution_matched_only_by_network() {
		$network_id = Institution::create( 'Example Network', '', [ 'ip_range' => '203.0.113.0/24' ] );
		$this->create_gate( [ [ self::institution_rule( $network_id ) ] ] );
		$other_reader = $this->create_reader( 'sam@example.test' );
		wp_set_current_user( $other_reader );

		foreach ( [ '203.0.113.7', '198.51.100.7' ] as $ip ) {
			$this->set_visitor_ip( $ip );
			$this->reset_caches();

			$this->assertSame( '203.0.113.7' === $ip, Institution::user_matches_institution( $other_reader, Institution::get_cached_institutions()[ $network_id ] ) );
			$this->assertSame( [], My_Account_Institution_Access::get_entries( $other_reader ) );
			$this->assertFalse( My_Account_Institution_Access::user_has_entries( $other_reader ) );
			$this->assertFalse( My_Account_Donations::current_user_has_subscriptions_page() );
		}
	}

	/**
	 * An institution the reader matches by network and by email domain is listed as
	 * matched by email, on the network or off it.
	 */
	public function test_names_the_email_match_when_the_network_also_matches() {
		update_post_meta( $this->university_id, Institution::META_PREFIX . 'ip_range', '203.0.113.0/24' );

		foreach ( [ '203.0.113.7', '198.51.100.7' ] as $ip ) {
			$this->set_visitor_ip( $ip );
			$this->reset_caches();

			$this->assertSame( [ 'email_domain' ], array_column( My_Account_Institution_Access::get_entries( $this->reader_id ), 'match' ) );
		}
	}

	/**
	 * A reader who hasn't verified their email gets no access through its domain.
	 */
	public function test_leaves_out_an_unverified_reader_on_the_domain() {
		$user_id = $this->create_reader( 'jo@university.example.test' );
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );
		$this->reset_caches();

		$this->assertSame( [], My_Account_Institution_Access::get_entries( $user_id ) );
	}

	/**
	 * A reader whose only access is through an institution keeps the Subscriptions item
	 * in the menu, through the full filter chain.
	 */
	public function test_institution_access_keeps_the_subscriptions_menu_item() {
		$this->assertContains( 'subscriptions', $this->filtered_menu_keys() );

		wp_set_current_user( $this->create_reader( 'sam@example.test' ) );
		$this->reset_caches();

		$this->assertNotContains( 'subscriptions', $this->filtered_menu_keys() );
	}

	/**
	 * Without Audience Management the gates are inert, so nothing is listed and a
	 * reader's only subscription is still where the tab leads.
	 */
	public function test_lists_nothing_while_gating_is_inactive() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		My_Account_Institution_Access::reset_cache();

		$this->assertFalse( My_Account_Institution_Access::is_enabled() );
		$this->assertSame( [], My_Account_Institution_Access::get_entries( $this->reader_id ) );
		$this->assertTrue( apply_filters( 'wcs_my_account_redirect_to_single_subscription', true ) );

		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		My_Account_Institution_Access::reset_cache();
	}
}
