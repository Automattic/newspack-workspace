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
	const LOOKUP  = 'newspack/test-lookup';
	const PARTIAL = 'newspack/test-partial-money';
	const CREATES = 'newspack/test-creates-object';
	const REFUSES = 'newspack/test-refuses-with-object';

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
		// The mock reuses order IDs across test classes, so a cached amount would outlive its order.
		$statement_amounts_property = new \ReflectionProperty( \Newspack\My_Account_Invoices::class, 'statement_amounts' );
		$statement_amounts_property->setAccessible( true );
		$statement_amounts_property->setValue( null, [] );
		parent::tear_down();
	}

	/**
	 * A read ability, standing in for the lookups, and a money ability whose
	 * second step fails after the first one moved money.
	 */
	public function register_lookup() {
		Registry::register(
			self::REFUSES,
			[
				'label'            => 'Refuse, naming the object found',
				'description'      => 'Refuses because the reader already holds it.',
				'tier'             => Registry::TIER_ACCOUNT,
				'input_schema'     => [
					'type'       => 'object',
					'properties' => [ 'user_id' => [ 'type' => 'integer' ] ],
				],
				'reader'           => fn( $input ) => [ 'user_id' => (int) $input['user_id'] ],
				'execute_callback' => fn() => new \WP_Error(
					'newspack_access_already_granted',
					'Already held.',
					[
						'status'          => 409,
						'subscription_id' => 654,
					]
				),
			]
		);
		Registry::register(
			self::CREATES,
			[
				'label'            => 'Create a subscription',
				'description'      => 'Creates the object the call acts on.',
				'tier'             => Registry::TIER_ACCOUNT,
				'input_schema'     => [
					'type'       => 'object',
					'properties' => [
						'user_id'         => [ 'type' => 'integer' ],
						'subscription_id' => [ 'type' => 'integer' ],
					],
				],
				'reader'           => fn( $input ) => [
					'user_id'     => (int) $input['user_id'],
					'object_type' => empty( $input['subscription_id'] ) ? null : 'subscription',
					'object_id'   => $input['subscription_id'] ?? null,
				],
				'execute_callback' => fn() => [ 'subscription_id' => 321 ],
			]
		);
		Registry::register(
			self::PARTIAL,
			[
				'label'            => 'Refund, then fail to cancel',
				'description'      => 'Fails after money moved.',
				'tier'             => Registry::TIER_MONEY,
				'input_schema'     => [
					'type'       => 'object',
					'properties' => [ 'order_id' => [ 'type' => 'integer' ] ],
				],
				'reader'           => fn( $input ) => [
					'object_type' => 'order',
					'object_id'   => $input['order_id'],
				],
				'preflight'        => fn( $input ) => [ 'order_id' => $input['order_id'] ],
				'execute_callback' => fn() => new \WP_Error(
					'newspack_payments_cancel_failed',
					'Cancel failed.',
					[
						'status'   => 500,
						'refunded' => 20.0,
					]
				),
			]
		);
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
	 * Reader abilities never target a staff account, even one that also counts
	 * as a reader, so store staff cannot reset or re-address each other.
	 */
	public function test_reader_abilities_never_target_a_staff_account() {
		$author_who_reads = self::factory()->user->create( [ 'role' => 'author' ] );
		update_user_meta( $author_who_reads, \Newspack\Reader_Activation::READER, true );
		$this->assertTrue( \Newspack\Reader_Activation::is_user_reader( $author_who_reads ), 'Reader meta alone makes an author a reader.' );

		$reset = $this->execute( 'newspack/send-password-reset', [ 'user_id' => $author_who_reads ] );
		$this->assertSame( 'newspack_reader_not_found', $reset->get_error_code() );
		$lookup = $this->execute( 'newspack/find-reader', [ 'user_id' => $this->reader_id ] );
		$this->assertSame( $this->reader_id, $lookup['user_id'], 'A reader is still found.' );
	}

	/**
	 * A key reused for a different action is refused, not answered with the
	 * first action's result.
	 */
	public function test_a_key_reused_for_different_input_is_refused() {
		global $wc_mock_refunds;
		Approvals::approve_and_run( self::REFUND, $this->refund_input(), 'k1' );

		$other_amount = $this->refund( 'any', 'k1', [ 'amount' => 5 ] );
		$this->assertSame( 'newspack_abilities_idempotency_key_reused', $other_amount->get_error_code() );
		$this->assertCount( 1, $wc_mock_refunds );
	}

	/**
	 * A retried confirm click replays the first call and leaves no approval
	 * that something else could spend.
	 */
	public function test_a_retried_confirm_leaves_no_spendable_approval() {
		Approvals::approve_and_run( self::REFUND, $this->refund_input(), 'k1' );
		Approvals::approve_and_run( self::REFUND, $this->refund_input(), 'k1' );
		// A call refused after its approval was given, here by a site filter.
		$refuse_refunds = fn( $pre, $name ) => self::REFUND === $name ? new \WP_Error( 'maintenance', 'Refunds are paused.' ) : $pre;
		add_filter( 'wp_pre_execute_ability', $refuse_refunds, 10, 2 );
		Approvals::approve_and_run( self::REFUND, $this->refund_input( [ 'amount' => 5 ] ), 'k2' );
		remove_filter( 'wp_pre_execute_ability', $refuse_refunds, 10 );

		global $wpdb;
		$live = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', Approvals::get_table_name(), Approvals::STATUS_APPROVED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', $live, 'Neither the replay nor the refused call left an approval behind.' );
	}

	/**
	 * An approval is spent once: consuming it again fails, which is what stops
	 * two concurrent calls from both spending it.
	 */
	public function test_an_approval_is_consumed_once() {
		$approval_id = $this->approved( $this->refund_input() );
		$this->assertTrue( Approvals::consume( $approval_id, 1 ) );
		$this->assertFalse( Approvals::consume( $approval_id, 2 ) );
	}

	/**
	 * The same request, written differently, matches its approval.
	 */
	public function test_an_approval_matches_the_same_request_written_differently() {
		$approval_id = $this->approved( $this->refund_input( [ 'amount' => 20 ] ) );
		$this->assertIsArray( $this->refund( $approval_id, 'k1', [ 'amount' => '20.0' ] ) );
	}

	/**
	 * A money call that fails after money moved records what moved, and its
	 * key's replay says so.
	 */
	public function test_a_failure_after_money_moved_is_recorded() {
		$failed = Approvals::approve_and_run( self::PARTIAL, [ 'order_id' => 7 ], 'k1' );
		$this->assertSame( 'newspack_payments_cancel_failed', $failed->get_error_code() );

		$row = Audit_Log::get_rows( [ 'outcome' => 'error' ], 1 )[0];
		$this->assertSame( 20.0, (float) json_decode( $row['changes'], true )['refunded'] );

		$replay = $this->execute(
			self::PARTIAL,
			[
				'order_id'        => 7,
				'idempotency_key' => 'k1',
			]
		);
		$this->assertStringContainsString( 'money moved', $replay->get_error_message() );
	}

	/**
	 * A flag sent as the string "false" is false, in the approval and in what
	 * runs: the refund is recorded only, not sent to a gateway.
	 */
	public function test_a_false_string_is_false() {
		global $wc_mock_refunds;
		$result = Approvals::approve_and_run( self::REFUND, $this->refund_input( [ 'refund_payment' => 'false' ] ), 'k1' );

		$this->assertIsArray( $result );
		$this->assertFalse( $wc_mock_refunds[0]['refund_payment'] );
	}

	/**
	 * A lookup that cannot be recorded returns nothing.
	 */
	public function test_an_unrecorded_lookup_returns_nothing() {
		$break_audit_inserts = fn( $query ) => str_starts_with( $query, 'INSERT INTO `' . Audit_Log::get_table_name() . '`' ) ? 'SELECT broken FROM nowhere' : $query;
		add_filter( 'query', $break_audit_inserts );
		$result = $this->execute( self::LOOKUP, [ 'user_id' => $this->reader_id ] );
		remove_filter( 'query', $break_audit_inserts );

		$this->assertSame( 'newspack_abilities_audit_unavailable', $result->get_error_code() );
	}

	/**
	 * A lookup whose result breaks its output schema returns nothing, and
	 * its row says so rather than ok.
	 */
	public function test_a_lookup_that_breaks_its_schema_is_not_recorded_as_ok() {
		add_action(
			'wp_abilities_api_init',
			fn() => Registry::register(
				'newspack/test-drifted-lookup',
				[
					'label'            => 'Drifted lookup',
					'description'      => 'Returns what its schema does not allow.',
					'tier'             => Registry::TIER_READ,
					'input_schema'     => [
						'type'    => 'object',
						'default' => [],
					],
					'output_schema'    => [
						'type'       => 'object',
						'properties' => [ 'count' => [ 'type' => 'integer' ] ],
					],
					'execute_callback' => fn() => [ 'count' => 'many' ],
				]
			)
		);
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );

		$result = $this->execute( 'newspack/test-drifted-lookup', [] );

		$this->assertSame( 'ability_invalid_output', $result->get_error_code() );
		$this->assertNotSame( Audit_Log::OUTCOME_OK, Audit_Log::get_rows( [ 'ability' => 'newspack/test-drifted-lookup' ], 1 )[0]['outcome'] );
	}

	/**
	 * Erasing a reader keeps the record of each action and drops what it held
	 * about the reader, including the link to them.
	 */
	public function test_erasure_keeps_the_actions_and_drops_the_reader() {
		Approvals::approve_and_run( self::REFUND, $this->refund_input(), 'k1' );
		$reader_email = get_userdata( $this->reader_id )->user_email;

		$erased = Audit_Log::erase( $reader_email );

		$this->assertTrue( $erased['items_retained'] );
		$this->assertEmpty( Audit_Log::get_rows( [ 'reader_user_id' => $this->reader_id ] ), 'No row links to the reader.' );
		$row = Audit_Log::get_rows( [ 'outcome' => 'ok' ], 1 )[0];
		$this->assertSame( 'newspack/refund-order', $row['ability'], 'The action is still on record.' );
		$this->assertSame( $this->store_staff_id, (int) $row['actor_user_id'] );
		$this->assertNull( $row['input'] );
		$this->assertNull( $row['changes'] );
		$approval = Approvals::get( $row['approval_id'] );
		$this->assertSame( 0, (int) $approval['reader_user_id'], 'No approval links to the reader either.' );
		$this->assertSame( '{}', $approval['input'] );
		$this->assertNull( $approval['expectation'] );
	}

	/**
	 * A reader whose only record is an approval nobody spent is still found and
	 * erased: requesting an approval writes no audit row.
	 */
	public function test_erasure_finds_a_reader_with_only_an_approval() {
		$approval = Approvals::request( self::REFUND, $this->refund_input() );

		$erased = Audit_Log::erase( get_userdata( $this->reader_id )->user_email );

		$this->assertTrue( $erased['items_removed'] );
		$this->assertSame( '{}', Approvals::get( $approval['id'] )['input'] );
	}

	/**
	 * Deleting a reader's account erases them from the records too: once the
	 * account is gone, an erasure request can no longer find them by email.
	 */
	public function test_deleting_the_account_erases_the_reader() {
		Approvals::approve_and_run( self::REFUND, $this->refund_input(), 'k1' );
		require_once ABSPATH . 'wp-admin/includes/user.php';

		wp_delete_user( $this->reader_id );

		$this->assertEmpty( Audit_Log::get_rows( [ 'reader_user_id' => $this->reader_id ] ) );
		$this->assertNull( Audit_Log::get_rows( [ 'outcome' => 'ok' ], 1 )[0]['input'] );
	}

	/**
	 * Matching an approval to its call never rewrites a validated value: an
	 * email address reaches the callback as given.
	 */
	public function test_canonical_input_keeps_validated_strings() {
		$canonical = wp_get_ability( 'newspack/find-reader' )->canonical_input( [ 'email' => 'a%41b@example.test' ] );
		$this->assertSame( 'a%41b@example.test', $canonical['email'] );
	}

	/**
	 * A call that creates the object it acts on records that object, so a
	 * grant's row names the subscription it made.
	 */
	public function test_a_created_object_is_recorded() {
		$this->execute( self::CREATES, [ 'user_id' => $this->reader_id ] );

		$row = $this->last_log_row();
		$this->assertSame( 'subscription', $row['object_type'] );
		$this->assertSame( 321, (int) $row['object_id'] );
	}

	/**
	 * A refusal that names the object it found, such as access the reader
	 * already holds, is recorded against that object.
	 */
	public function test_a_refusal_records_the_object_it_names() {
		$this->execute( self::REFUSES, [ 'user_id' => $this->reader_id ] );

		$row = $this->last_log_row();
		$this->assertSame( 'error', $row['outcome'] );
		$this->assertSame( 654, (int) $row['object_id'] );
	}

	/**
	 * A grant that creates its object ignores IDs sent with it; a group grant
	 * keeps the group it names, and no grant takes a membership from its input.
	 */
	public function test_a_grant_ignores_ids_it_does_not_act_on() {
		$complimentary = \Newspack\Abilities\Access_Abilities::grant_reader(
			[
				'method'          => 'complimentary',
				'user_id'         => $this->reader_id,
				'subscription_id' => 5,
			]
		);
		$group         = \Newspack\Abilities\Access_Abilities::grant_reader(
			[
				'method'          => 'group',
				'user_id'         => $this->reader_id,
				'subscription_id' => 5,
				'membership_id'   => 9,
			]
		);

		$this->assertNull( $complimentary['object_id'] );
		$this->assertSame( [ $this->reader_id, 'subscription', 5 ], [ $group['user_id'], $group['object_type'], $group['object_id'] ] );
	}

	/**
	 * A call that names the object it acts on is recorded against that object,
	 * whatever its result mentions.
	 */
	public function test_an_object_named_in_the_input_wins() {
		$this->execute(
			self::CREATES,
			[
				'user_id'         => $this->reader_id,
				'subscription_id' => 99,
			]
		);

		$this->assertSame( 99, (int) $this->last_log_row()['object_id'] );
	}

	/**
	 * Refund order refuses more than is left.
	 */
	public function test_refund_order_refuses_more_than_is_left() {
		$this->order->data['total_refunded'] = 45;
		$too_much                            = Approvals::request( self::REFUND, $this->refund_input( [ 'amount' => 10 ] ) );
		$this->assertSame( 'newspack_refund_exceeds_remaining', $too_much->get_error_code() );
	}

	/**
	 * Two approved refunds on one reader, each checked before the other ran,
	 * would both pass: one money call per reader runs at a time, and a call
	 * that cannot get its turn moves nothing and keeps its approval.
	 */
	public function test_one_money_call_per_reader_runs_at_a_time() {
		$approval_id = $this->approved( $this->refund_input() );

		// Another request holds the reader's lock, on its own connection.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', (string) $other->get_var( "SELECT GET_LOCK( 'newspack_money_reader_{$this->reader_id}', 0 )" ) );
		add_filter( 'newspack_reader_abilities_money_lock_wait', '__return_zero' );

		$busy = $this->refund( $approval_id, 'lock-1' );
		$this->assertSame( 'newspack_abilities_reader_busy', $busy->get_error_code() );
		global $wc_mock_refunds;
		$this->assertEmpty( $wc_mock_refunds );

		$other->query( "SELECT RELEASE_LOCK( 'newspack_money_reader_{$this->reader_id}' )" );
		$this->assertIsArray( $this->refund( $approval_id, 'lock-2' ), 'Once the other call finishes, the same approval runs.' );
		$this->assertCount( 1, $wc_mock_refunds );
		remove_filter( 'newspack_reader_abilities_money_lock_wait', '__return_zero' );
	}

	/**
	 * An outside caller learns from the registration alone that a money
	 * ability needs an approval, and a refusal says how to get one.
	 */
	public function test_a_money_ability_says_it_needs_an_approval() {
		$ability = wp_get_ability( self::REFUND );
		$this->assertTrue( $ability->get_meta()['newspack']['needs_approval'] );
		$this->assertStringContainsString( 'approval_id', $ability->get_description() );
		$this->assertSame( 'read', wp_get_ability( self::LOOKUP )->get_meta()['newspack']['tier'] );
	}

	/**
	 * A lookup by an email with no account lists that address's guest orders,
	 * never an account's order billed to it; an email belonging to a staff
	 * account still finds nothing.
	 */
	public function test_orders_for_an_email_without_an_account_are_guest_orders() {
		new \WC_Order(
			[
				'status'        => 'completed',
				'total'         => 15,
				'currency'      => 'USD',
				'customer_id'   => 0,
				'billing_email' => 'guest-donor@example.com',
			]
		);
		new \WC_Order(
			[
				'status'        => 'completed',
				'total'         => 99,
				'currency'      => 'USD',
				'customer_id'   => $this->store_staff_id,
				'billing_email' => 'guest-donor@example.com',
			]
		);
		$guest = $this->execute( 'newspack/list-reader-orders', [ 'email' => 'guest-donor@example.com' ] );
		$this->assertCount( 1, $guest['orders'] );
		$this->assertSame( 15.0, $guest['orders'][0]['total'] );

		$staff = $this->execute( 'newspack/list-reader-orders', [ 'email' => get_userdata( $this->store_staff_id )->user_email ] );
		$this->assertSame( 'newspack_reader_not_found', $staff->get_error_code() );

		$this->assertSame( 'newspack_reader_missing', $this->execute( 'newspack/find-reader', [] )->get_error_code(), 'No reader given says what to give.' );
	}

	/**
	 * A call for an address with no account names no reader, so erasure finds
	 * its row by the address instead.
	 */
	public function test_erasure_clears_an_address_with_no_account() {
		$this->execute( 'newspack/send-password-reset', [ 'email' => 'nobody-here@example.com' ] );
		$this->assertStringContainsString( 'nobody-here@example.com', (string) $this->last_log_row()['input'] );

		Audit_Log::erase( 'nobody-here@example.com' );
		$this->assertNull( $this->last_log_row()['input'] );
	}

	/**
	 * Donation totals add up every donation the reader paid, past the orders
	 * the lookup lists, and leave other purchases out. Only a caller who asks
	 * gets them.
	 */
	public function test_donation_totals_count_every_donation_not_just_the_listed_orders() {
		global $products_database;
		$donation_product = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $donation_product, \Newspack\WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
		$products_database[ $donation_product ] = new \WC_Product( [ 'id' => $donation_product ] );
		$other_product                       = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$products_database[ $other_product ] = new \WC_Product( [ 'id' => $other_product ] );
		$order                               = fn( string $status, int $product_id, string $date, float $refunded = 0 ) => new \WC_Order(
			[
				'status'         => $status,
				'total'          => 20,
				'total_refunded' => $refunded,
				'currency'       => 'USD',
				'customer_id'    => $this->reader_id,
				'date_created'   => $date . ' 00:00:00',
				'items'          => [ new \WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
		$order( 'completed', $donation_product, '2026-01-01' );
		$order( 'completed', $donation_product, '2026-03-01' );
		// A donation refunded in full still counts, with what went back.
		$order( 'refunded', $donation_product, '2026-02-01', 20 );
		// Neither a failed donation nor another purchase is a donation made.
		$order( 'failed', $donation_product, '2026-04-01' );
		$order( 'completed', $other_product, '2026-05-01' );

		$listed = $this->execute(
			'newspack/list-reader-orders',
			[
				'user_id'         => $this->reader_id,
				'limit'           => 1,
				'donation_totals' => true,
			]
		);
		$without = $this->execute( 'newspack/list-reader-orders', [ 'user_id' => $this->reader_id ] );

		$this->assertCount( 1, $listed['orders'] );
		$this->assertSame( 3, $listed['donation_totals']['by_currency'][0]['count'] );
		$this->assertSame( 60.0, $listed['donation_totals']['by_currency'][0]['paid'] );
		$this->assertSame( 20.0, $listed['donation_totals']['by_currency'][0]['refunded'] );
		$this->assertStringStartsWith( '2026-03-01', $listed['donation_totals']['by_currency'][0]['last_donation'] );
		$this->assertTrue( $listed['donation_totals']['complete'] );
		$this->assertArrayNotHasKey( 'donation_totals', $without, 'The totals read the whole history, so only a caller who asks gets them.' );
	}

	/**
	 * Donation totals count what the reader gave: the donation lines of an
	 * order that also bought something else, and never another account's
	 * order billed to the reader's email.
	 */
	public function test_donation_totals_count_only_the_readers_donation_lines() {
		global $products_database;
		$donation_product = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $donation_product, \Newspack\WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
		$products_database[ $donation_product ] = new \WC_Product( [ 'id' => $donation_product ] );
		$other_product                       = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$products_database[ $other_product ] = new \WC_Product( [ 'id' => $other_product ] );
		$line                                = fn( int $id, int $product_id, float $total ) => new \WC_Order_Item_Product(
			[
				'id'         => $id,
				'product_id' => $product_id,
				'total'      => $total,
			]
		);
		new \WC_Order(
			[
				'status'      => 'completed',
				'total'       => 100,
				'currency'    => 'USD',
				'customer_id' => $this->reader_id,
				'items'       => [ $line( 701, $donation_product, 20 ), $line( 702, $other_product, 80 ) ],
			]
		);
		new \WC_Order(
			[
				'status'        => 'completed',
				'total'         => 75,
				'currency'      => 'USD',
				'customer_id'   => $this->store_staff_id,
				'billing_email' => get_userdata( $this->reader_id )->user_email,
				'items'         => [ $line( 703, $donation_product, 75 ) ],
			]
		);

		$listed = $this->execute(
			'newspack/list-reader-orders',
			[
				'user_id'         => $this->reader_id,
				'donation_totals' => true,
			]
		);

		$this->assertSame( 1, $listed['donation_totals']['by_currency'][0]['count'] );
		$this->assertSame( 20.0, $listed['donation_totals']['by_currency'][0]['paid'] );
		$this->assertNotContains( 75.0, array_column( $listed['orders'], 'total' ), 'Another account\'s order is not the reader\'s, even with their email on it.' );
	}
}
