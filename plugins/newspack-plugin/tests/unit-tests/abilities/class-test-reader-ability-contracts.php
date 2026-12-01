<?php
/**
 * The three contracts every reader ability carries: staff tiers, the approval
 * contract for money, and the audit record. Driven through refund-order, the
 * money ability, and a small read ability registered here.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Tests\Unit\Abilities;

use Newspack\Abilities\Actor;
use Newspack\Abilities\Approvals;
use Newspack\Abilities\Audit_Log;
use Newspack\Abilities\Registry;

/**
 * Contract tests.
 *
 * @group reader-abilities
 */
class Test_Reader_Ability_Contracts extends \WP_UnitTestCase {

	const REFUND = 'newspack/refund-order';
	const LOOKUP = 'newspack/test-lookup';

	/**
	 * A reader with a paid order.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * The reader's paid order.
	 *
	 * @var \WC_Order
	 */
	private $order;

	/**
	 * Store staff: holds manage_woocommerce, so every tier.
	 *
	 * @var int
	 */
	private $store_staff_id;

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
		global $wc_mock_refunds, $wc_mock_refund_result, $wc_mock_gateways_by_order;
		$wc_mock_refunds           = [];
		$wc_mock_refund_result     = null;
		$wc_mock_gateways_by_order = [];

		add_action( 'wp_abilities_api_init', [ $this, 'register_lookup' ] );
		// Woo abilities register only when WooCommerce is loaded; here that is
		// the mocks, which may load after the abilities registry was built.
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );

		$this->reader_id      = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->store_staff_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $this->store_staff_id )->add_cap( 'manage_woocommerce' );
		$this->order = new \WC_Order(
			[
				'status'      => 'completed',
				'total'       => 50,
				'currency'    => 'USD',
				'customer_id' => $this->reader_id,
			]
		);
		wp_set_current_user( $this->store_staff_id );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		remove_action( 'wp_abilities_api_init', [ $this, 'register_lookup' ] );
		parent::tear_down();
	}

	/**
	 * A read ability, standing in for the lookups.
	 */
	public function register_lookup() {
		Registry::register(
			self::LOOKUP,
			[
				'label'            => 'Test lookup',
				'description'      => 'Reads a reader.',
				'tier'             => Registry::TIER_READ,
				'input_schema'     => [
					'type'       => 'object',
					'properties' => [ 'user_id' => [ 'type' => 'integer' ] ],
				],
				'reader'           => fn( $input ) => [ 'user_id' => (int) $input['user_id'] ],
				'execute_callback' => fn( $input ) => [ 'found' => (bool) get_userdata( $input['user_id'] ) ],
			]
		);
	}

	/**
	 * Input for refund-order on the reader's order.
	 *
	 * @param array $overrides Fields to change.
	 */
	private function refund_input( array $overrides = [] ): array {
		return array_merge(
			[
				'order_id'       => $this->order->get_id(),
				'amount'         => 20,
				'refund_payment' => false,
			],
			$overrides
		);
	}

	/**
	 * Request and approve a refund, as the current person.
	 *
	 * @param array $input Refund input.
	 */
	private function approved( array $input ): string {
		$approval = Approvals::request( self::REFUND, $input );
		$this->assertIsArray( $approval, 'The request is accepted.' );
		$this->assertTrue( Approvals::approve( $approval['id'] ) );
		return $approval['id'];
	}

	/**
	 * Run an ability.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Input.
	 */
	private function execute( string $name, array $input ) {
		return wp_get_ability( $name )->execute( $input );
	}

	/**
	 * Call refund-order with an approval and an idempotency key.
	 *
	 * @param string $approval_id Approval ID.
	 * @param string $key         Idempotency key.
	 * @param array  $overrides   Refund input to change.
	 */
	private function refund( string $approval_id, string $key, array $overrides = [] ) {
		$control = [
			'approval_id'     => $approval_id,
			'idempotency_key' => $key,
		];
		return $this->execute( self::REFUND, array_merge( $this->refund_input( $overrides ), $control ) );
	}

	/**
	 * The newest audit row.
	 */
	private function last_log_row(): array {
		$rows = Audit_Log::get_rows( [], 1 );
		$this->assertNotEmpty( $rows, 'The call left an audit row.' );
		return $rows[0];
	}

	/**
	 * Money needs the money tier which a role can withhold.
	 */
	public function test_money_needs_the_money_tier_which_a_role_can_withhold() {
		$site_admin_without_store = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $site_admin_without_store );

		$this->assertTrue( current_user_can( Registry::CAP_ACCOUNT ), 'An administrator manages reader accounts.' );
		$refused = $this->execute( self::REFUND, $this->refund_input() );
		$this->assertSame( 'ability_invalid_permissions', $refused->get_error_code(), 'Without manage_woocommerce there is no money tier.' );
		$this->assertSame( 'refused', $this->last_log_row()['outcome'] );

		get_userdata( $this->store_staff_id )->add_cap( Registry::CAP_MONEY, false );
		wp_set_current_user( $this->store_staff_id );
		$this->assertFalse( current_user_can( Registry::CAP_MONEY ), 'A stored value on the user wins over the default grant.' );
		$this->assertWPError( Approvals::request( self::REFUND, $this->refund_input() ), 'Without the tier, no approval can be requested either.' );

		global $wc_mock_refunds;
		$this->assertEmpty( $wc_mock_refunds );
	}

	/**
	 * A money ability never admits a group manager.
	 */
	public function test_a_money_ability_never_admits_a_group_manager() {
		$this->setExpectedIncorrectUsage( Registry::class . '::register' );
		add_action(
			'wp_abilities_api_init',
			fn() => Registry::register(
				'newspack/test-group-money',
				[
					'label'            => 'Group money',
					'description'      => 'Would let every caller in as a group manager.',
					'tier'             => Registry::TIER_MONEY,
					'group_scope'      => fn() => true,
					'preflight'        => fn() => [],
					'execute_callback' => fn() => [],
				]
			)
		);
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );

		wp_set_current_user( $this->reader_id );
		$this->assertFalse( wp_get_ability( 'newspack/test-group-money' )->check_permissions( [] ) );
	}

	/**
	 * Money without an approved approval is refused and logged.
	 */
	public function test_money_without_an_approved_approval_is_refused_and_logged() {
		global $wc_mock_refunds;

		$no_approval = $this->execute( self::REFUND, $this->refund_input( [ 'idempotency_key' => 'k1' ] ) );
		$this->assertSame( 'newspack_abilities_approval_required', $no_approval->get_error_code() );

		$pending = Approvals::request( self::REFUND, $this->refund_input() );
		$not_yet = $this->refund( $pending['id'], 'k2' );
		$this->assertSame( 'newspack_abilities_approval_invalid', $not_yet->get_error_code(), 'A pending approval does not authorize a call.' );

		$this->assertEmpty( $wc_mock_refunds );
		$row = $this->last_log_row();
		$this->assertSame( 'refused', $row['outcome'] );
		$this->assertSame( 'newspack_abilities_approval_invalid', $row['error_code'] );
		$this->assertSame( $this->reader_id, (int) $row['reader_user_id'], 'A refusal still names the reader.' );
	}

	/**
	 * An approval covers one input one attempt and expires.
	 */
	public function test_an_approval_covers_one_input_one_attempt_and_expires() {
		global $wc_mock_refunds;

		$approval_id = $this->approved( $this->refund_input() );
		$other_input = $this->refund( $approval_id, 'k1', [ 'amount' => 49 ] );
		$this->assertSame( 'newspack_abilities_approval_invalid', $other_input->get_error_code(), 'An approval for 20 does not cover 49.' );

		$this->assertIsArray( $this->refund( $approval_id, 'k2' ) );
		$reused = $this->refund( $approval_id, 'k3' );
		$this->assertSame( 'newspack_abilities_approval_invalid', $reused->get_error_code(), 'A used approval cannot be spent again under a new key.' );

		$expired = $this->approved( $this->refund_input( [ 'amount' => 5 ] ) );
		global $wpdb;
		$wpdb->update( Approvals::get_table_name(), [ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ], [ 'id' => $expired ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$late = $this->refund( $expired, 'k4', [ 'amount' => 5 ] );
		$this->assertSame( 'newspack_abilities_approval_invalid', $late->get_error_code(), 'An expired approval is refused.' );

		$this->assertCount( 1, $wc_mock_refunds );
	}

	/**
	 * A balance that moved after approval is refused.
	 */
	public function test_a_balance_that_moved_after_approval_is_refused() {
		global $wc_mock_refunds;
		$approval_id = $this->approved( $this->refund_input() );

		// Another refund lands between the approval and the call.
		$this->order->data['total_refunded'] = 10;

		$moved = $this->refund( $approval_id, 'k1' );
		$this->assertSame( 'newspack_abilities_expectation_changed', $moved->get_error_code() );
		$this->assertSame( 409, $moved->get_error_data()['status'] );
		$this->assertEmpty( $wc_mock_refunds );
	}

	/**
	 * The same idempotency key moves money once.
	 */
	public function test_the_same_idempotency_key_moves_money_once() {
		global $wc_mock_refunds;
		$input = $this->refund_input();

		$first  = Approvals::approve_and_run( self::REFUND, $input, 'reader-42-refund' );
		$replay = $this->refund( 'any', 'reader-42-refund' );

		$this->assertCount( 1, $wc_mock_refunds, 'One refund reached WooCommerce.' );
		$this->assertSame( 20.0, (float) $wc_mock_refunds[0]['amount'] );
		$this->assertEquals( $first, $replay, 'The replay returns what the first call returned.' );
		$this->assertSame( 'replayed', $this->last_log_row()['outcome'] );

		$rows = Audit_Log::get_rows( [ 'outcome' => 'ok' ], 10 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'person', $rows[0]['actor_type'] );
		$this->assertSame( $this->store_staff_id, (int) $rows[0]['actor_user_id'] );
		$this->assertSame( 'order', $rows[0]['object_type'] );
		$this->assertSame( $this->order->get_id(), (int) $rows[0]['object_id'] );
		$this->assertSame( 20.0, (float) json_decode( $rows[0]['changes'], true )['amount'], 'The row records what changed.' );
		$this->assertArrayNotHasKey( 'approval_id', json_decode( $rows[0]['input'], true ), 'Control keys stay out of the recorded input.' );
	}

	/**
	 * An agent requests but never approves.
	 */
	public function test_an_agent_requests_but_never_approves() {
		$approval = Actor::as_agent( 'newspack-inbox/analyzer', $this->store_staff_id, fn() => Approvals::request( self::REFUND, $this->refund_input() ) );
		$this->assertIsArray( $approval );

		$agent_approval = Actor::as_agent( 'newspack-inbox/analyzer', $this->store_staff_id, fn() => Approvals::approve( $approval['id'] ) );
		$this->assertSame( 'newspack_abilities_approver_not_a_person', $agent_approval->get_error_code() );

		$this->assertTrue( Approvals::approve( $approval['id'] ), 'The person it was requested for can approve it.' );
	}

	/**
	 * Reads need no approval and record the agent.
	 */
	public function test_reads_need_no_approval_and_record_the_agent() {
		$result = Actor::as_agent( 'newspack-inbox/analyzer', 0, fn() => $this->execute( self::LOOKUP, [ 'user_id' => $this->reader_id ] ) );

		$this->assertSame( [ 'found' => true ], $result );
		$row = $this->last_log_row();
		$this->assertSame( 'ok', $row['outcome'] );
		$this->assertSame( 'agent', $row['actor_type'] );
		$this->assertSame( 'newspack-inbox/analyzer', $row['agent'] );
		$this->assertSame( $this->store_staff_id, (int) $row['actor_user_id'], 'The agent ran as the current user.' );
		$this->assertNull( $row['on_behalf_of'], 'No operator asked for it.' );
		$this->assertSame( $this->reader_id, (int) $row['reader_user_id'] );
	}

	/**
	 * Reader abilities act on reader accounts only, so the account tier cannot
	 * reset or re-address a staff account.
	 */
	public function test_reader_abilities_never_target_a_staff_account() {
		$administrator_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$reset = $this->execute( 'newspack/send-password-reset', [ 'user_id' => $administrator_id ] );
		$this->assertSame( 'newspack_reader_not_found', $reset->get_error_code() );
		$lookup = $this->execute( 'newspack/find-reader', [ 'user_id' => $this->reader_id ] );
		$this->assertSame( $this->reader_id, $lookup['user_id'], 'A reader is still found.' );
	}

	/**
	 * Refund order refuses more than is left.
	 */
	public function test_refund_order_refuses_more_than_is_left() {
		$this->order->data['total_refunded'] = 45;
		$too_much                            = Approvals::request( self::REFUND, $this->refund_input( [ 'amount' => 10 ] ) );
		$this->assertSame( 'newspack_refund_exceeds_remaining', $too_much->get_error_code() );
	}
}
