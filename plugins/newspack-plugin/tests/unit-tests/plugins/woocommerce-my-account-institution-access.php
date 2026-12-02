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
use Newspack\Reader_Activation;
use Newspack\WooCommerce_My_Account;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';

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
	 * Set up an institution, a gate using it, and a reader.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		global $orders_database, $subscriptions_database;
		$orders_database        = [];
		$subscriptions_database = [];

		$this->university_id = Institution::create( 'Example University &amp; College', '', [ 'email_domain' => 'university.example.test' ] );
		$this->create_gate( [ [ self::institution_rule( $this->university_id ) ] ] );

		$this->reader_id = $this->create_reader( 'lena@university.example.test' );
		wp_set_current_user( $this->reader_id );
		$this->reset_caches();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		$this->reset_caches();
		parent::tear_down();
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
	 * @param array $access_rules Access rule groups.
	 */
	private function create_gate( array $access_rules ): void {
		$gate_id = $this->factory->post->create(
			[
				'post_type'   => Content_Gate::GATE_CPT,
				'post_status' => 'publish',
			]
		);
		update_post_meta(
			$gate_id,
			'custom_access',
			[
				'active'       => true,
				'access_rules' => $access_rules,
			]
		);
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
	 * A reader whose only access is through an institution still has a Subscriptions page,
	 * and a reader with one subscription is not sent past the page that lists the
	 * institution, even by WooCommerce_My_Account's filter, which answers without reading
	 * the value.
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
}
