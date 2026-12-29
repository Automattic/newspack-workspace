<?php
/**
 * Tests for Contact_Sync_Connector handler registration.
 *
 * @package Newspack\Tests\Data_Events
 */

namespace Newspack\Tests\Data_Events;

use Newspack\Data_Events;
use Newspack\Data_Events\Connectors\Contact_Sync_Connector;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Reader_Activation\Contact_Sync;
use Newspack\Reader_Activation\Integration;
use Newspack\Reader_Activation\Integrations;
use Sample_Integration;

/**
 * Tests for Contact_Sync_Connector::register_handlers().
 *
 * Deletion routes through one handler on every site: `reader_delete_sync`,
 * which reaches Contact_Sync::handle_account_deletion() and honors each
 * integration's own account_deletion_handling setting.
 */
class Newspack_Test_Contact_Sync_Connector extends \WP_UnitTestCase {

	/**
	 * Snapshot of Data_Events::$actions taken in set_up so tear_down can restore
	 * the full action+handler map. Without restore, reset_data_events_handlers()
	 * would wipe handlers registered by other test classes and make the suite
	 * order-dependent.
	 *
	 * @var array<string,callable[]>|null
	 */
	private $actions_snapshot = null;

	/**
	 * Load the WooCommerce doubles. Content Access fields exist only with gates on.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Set up: register a syncable Sample_Integration so register_handlers() does
	 * not bail out via Contact_Sync::has_one_syncable_integration().
	 */
	public function set_up() {
		parent::set_up();
		// Allow sync on the test (non-production) site so Sync::can_sync() does
		// not bail out. The filter is scoped (removed in tear_down) and does not
		// pollute later tests, unlike defining NEWSPACK_ALLOW_READER_SYNC globally.
		add_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		$this->actions_snapshot = $this->snapshot_data_events_actions();
		$this->reset_integrations();
		Integrations::register( new Sample_Integration( 'contact-sync-connector-test', 'Contact Sync Connector Test' ) );
		// Mark the integration as enabled so it counts as an active syncable integration.
		update_option( Integrations::OPTION_NAME, [ 'contact-sync-connector-test' ] );
	}

	/**
	 * Tear down: restore baseline state for shared static registries.
	 */
	public function tear_down() {
		as_unschedule_all_actions( 'newspack_scheduled_esp_sync' );
		as_unschedule_all_actions( Contact_Sync_Connector::GROUP_PRODUCT_SYNC_HOOK );
		wp_unschedule_hook( 'newspack_scheduled_esp_sync' );
		$queued_syncs = new \ReflectionProperty( Contact_Sync::class, 'queued_syncs' );
		$queued_syncs->setAccessible( true );
		$queued_syncs->setValue( null, [] );
		\WCS_Gifting::$recipients = [];
		remove_filter( 'newspack_reader_activation_is_syncing_allowed', '__return_true' );
		delete_option( Integrations::OPTION_NAME );
		$this->reset_integrations();
		Integrations::register_integrations();
		if ( null !== $this->actions_snapshot ) {
			$this->restore_data_events_actions( $this->actions_snapshot );
			$this->actions_snapshot = null;
		}
		parent::tear_down();
	}

	/**
	 * Capture the full Data_Events::$actions map (action_name => handlers[]).
	 *
	 * @return array
	 */
	private function snapshot_data_events_actions() {
		$reflection = new \ReflectionClass( Data_Events::class );
		$property   = $reflection->getProperty( 'actions' );
		$property->setAccessible( true );
		return $property->getValue();
	}

	/**
	 * Restore a previously-snapshot'd Data_Events::$actions map.
	 *
	 * @param array $snapshot The actions map to restore.
	 */
	private function restore_data_events_actions( $snapshot ) {
		$reflection = new \ReflectionClass( Data_Events::class );
		$property   = $reflection->getProperty( 'actions' );
		$property->setAccessible( true );
		$property->setValue( null, $snapshot );
	}

	/**
	 * Clear the integrations registry via reflection.
	 */
	private function reset_integrations() {
		$reflection = new \ReflectionClass( Integrations::class );
		$property   = $reflection->getProperty( 'integrations' );
		$property->setAccessible( true );
		$property->setValue( null, [] );
	}

	/**
	 * Clear handler callables for all registered data event actions while
	 * preserving the action keys themselves (which are required by
	 * Data_Events::register_handler).
	 */
	private function reset_data_events_handlers() {
		$reflection = new \ReflectionClass( Data_Events::class );
		$property   = $reflection->getProperty( 'actions' );
		$property->setAccessible( true );
		$actions = $property->getValue();
		foreach ( $actions as $action_name => $handlers ) {
			$actions[ $action_name ] = [];
		}
		$property->setValue( null, $actions );
	}

	/**
	 * Return the names of data event actions that currently have at least one
	 * registered handler.
	 *
	 * @return string[]
	 */
	private function get_registered_handler_action_names() {
		$reflection = new \ReflectionClass( Data_Events::class );
		$property   = $reflection->getProperty( 'actions' );
		$property->setAccessible( true );
		$action_names = [];
		foreach ( $property->getValue() as $action_name => $handlers ) {
			if ( ! empty( $handlers ) ) {
				$action_names[] = $action_name;
			}
		}
		return $action_names;
	}

	/**
	 * Only the `reader_delete_sync` handler is registered now, not the
	 * pre-coexistence `reader_deleted` one — running both caused
	 * double-processing during user deletion.
	 */
	public function test_registers_reader_delete_sync_only() {
		$this->reset_data_events_handlers();

		Contact_Sync_Connector::register_handlers();

		$actions = $this->get_registered_handler_action_names();
		$this->assertContains( 'reader_delete_sync', $actions );
		$this->assertNotContains( 'reader_deleted', $actions );
	}

	/**
	 * End-to-end: reader_delete_sync should route through the Contact_Sync
	 * dispatcher and call delete_contact() on a registered integration
	 * configured to handle deletion via the 'delete' mode.
	 */
	public function test_reader_delete_sync_routes_to_handle_account_deletion() {
		// Pre-condition: one spy integration in 'delete' mode.
		$reflection = new \ReflectionClass( \Newspack\Reader_Activation\Integrations::class );
		$property   = $reflection->getProperty( 'integrations' );
		$property->setAccessible( true );
		$property->setValue( null, [] );

		$spy = new \Deletion_Spy_Integration( 'spy-e2e', 'Spy E2E' );
		\Newspack\Reader_Activation\Integrations::register( $spy );
		$spy->update_settings_field_value( 'sync_account_deletion', true );
		$spy->update_settings_field_value( 'account_deletion_handling', 'delete' );
		\Newspack\Reader_Activation\Integrations::enable( 'spy-e2e' );

		\Newspack\Data_Events\Connectors\Contact_Sync_Connector::reader_delete_sync(
			time(),
			[
				'email'   => 'deleted@example.com',
				'user_id' => 0,
			],
			'client-id'
		);

		$this->assertCount( 1, $spy->delete_calls );
		$this->assertSame( 'deleted@example.com', $spy->delete_calls[0]['email'] );
	}

	/**
	 * Register only the connector's handlers, with the integration sending the given fields.
	 *
	 * @param string[] $fields Outgoing field labels.
	 */
	private function register_connector( array $fields = [ 'Content Access' ] ) {
		update_option( Integration::OUTGOING_FIELDS_OPTION_PREFIX . 'contact-sync-connector-test', $fields );
		$this->reset_data_events_handlers();
		Contact_Sync_Connector::register_handlers();
	}

	/**
	 * Create a group subscription with the given members.
	 *
	 * @param int ...$members Member user IDs.
	 *
	 * @return \WC_Subscription
	 */
	private function create_group( int ...$members ) {
		$subscription = wcs_create_subscription(
			[
				'customer_id' => self::factory()->user->create(),
				'status'      => 'active',
			]
		);
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		foreach ( $members as $member_id ) {
			add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		}
		Group_Subscription::reset_cache();
		return $subscription;
	}

	/**
	 * Run a data event's handlers as Data_Events::handle() does, so syncs are queued.
	 *
	 * @param string $action_name Data event name.
	 * @param array  $data        Event data.
	 */
	private function handle_event( string $action_name, array $data ) {
		$current_event = new \ReflectionProperty( Data_Events::class, 'current_event' );
		$current_event->setAccessible( true );
		$current_event->setValue( null, $action_name );
		foreach ( Data_Events::get_action_handlers( $action_name ) as $handler ) {
			call_user_func( $handler, time(), $data, 'test-client' );
		}
		$current_event->setValue( null, null );
	}

	/**
	 * Handle a subscription's status change.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param string           $status_before Status before.
	 * @param string           $status_after  Status after.
	 */
	private function change_status( $subscription, string $status_before, string $status_after ) {
		$user_id         = $subscription->get_customer_id();
		$subscription_id = $subscription->get_id();
		$this->handle_event( 'product_subscription_changed', compact( 'user_id', 'subscription_id', 'status_before', 'status_after' ) );
	}

	/**
	 * Emails Contact_Sync has queued to push at the end of the request.
	 *
	 * @return string[]
	 */
	private function get_queued_sync_emails() {
		$queued_syncs = new \ReflectionProperty( Contact_Sync::class, 'queued_syncs' );
		$queued_syncs->setAccessible( true );
		return array_keys( $queued_syncs->getValue() );
	}

	/**
	 * Arguments of the pending background syncs, as [ user ID, context ] pairs.
	 *
	 * @return array[]
	 */
	private function get_scheduled_syncs() {
		$query = [
			'hook'     => 'newspack_scheduled_esp_sync',
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 100,
		];
		return array_values( array_map( fn( $action ) => $action->get_args(), as_get_scheduled_actions( $query ) ) );
	}

	/**
	 * Status changes and outgoing fields, as [ before, after, fields, whether members are synced ].
	 *
	 * @return array[]
	 */
	public function data_group_status_changes() {
		return [
			'cancelled, Content Access sent'    => [ 'active', 'cancelled', [ 'Content Access' ], true ],
			'cancelled, only its source sent'   => [ 'active', 'cancelled', [ 'Content Access Source' ], true ],
			'cancelled, only its group sent'    => [ 'active', 'cancelled', [ 'Content Access Group' ], true ],
			'cancelled, no Content Access sent' => [ 'active', 'cancelled', [ 'Registration Date' ], false ],
			'access kept'                       => [ 'active', 'pending-cancel', [ 'Content Access' ], false ],
		];
	}

	/**
	 * A status change syncs a gift's recipient like its buyer. A group's members get
	 * one background sync each, when the change can affect access and a Content
	 * Access field is sent.
	 *
	 * @dataProvider data_group_status_changes
	 *
	 * @param string   $before         Status before.
	 * @param string   $after          Status after.
	 * @param string[] $fields         Outgoing field labels.
	 * @param bool     $members_synced Whether the members are synced.
	 */
	public function test_status_change_syncs_the_recipient_and_the_members( $before, $after, $fields, $members_synced ) {
		$this->register_connector( $fields );
		$member_ids   = self::factory()->user->create_many( 2 );
		$subscription = $this->create_group( ...$member_ids );
		\WCS_Gifting::$recipients[ $subscription->get_id() ] = self::factory()->user->create( [ 'user_email' => 'recipient@example.test' ] );

		$this->change_status( $subscription, $before, $after );

		$this->assertContains( 'recipient@example.test', $this->get_queued_sync_emails() );
		$context = sprintf( 'RAS Group subscription %d changed', $subscription->get_id() );
		$this->assertEqualsCanonicalizing( $members_synced ? [ [ $member_ids[0], $context ], [ $member_ids[1], $context ] ] : [], $this->get_scheduled_syncs() );
	}

	/**
	 * A renewal puts a group on hold and back; the second event finds each member's
	 * sync still pending and adds none.
	 */
	public function test_pending_member_sync_is_not_duplicated() {
		$this->register_connector();
		$member_id    = self::factory()->user->create();
		$subscription = $this->create_group( $member_id );

		$this->change_status( $subscription, 'active', 'on-hold' );
		$this->change_status( $subscription, 'on-hold', 'active' );

		$this->assertSame( [ $member_id ], array_column( $this->get_scheduled_syncs(), 0 ) );
	}

	/**
	 * Changes of holder, as [ whether a group was toggled, fields, whether synced ].
	 *
	 * @return array[]
	 */
	public function data_readers_changed() {
		return [
			'gift moved, Content Access sent'       => [ false, [ 'Content Access' ], true ],
			'gift moved, no Content Access sent'    => [ false, [ 'Registration Date' ], true ],
			'group toggled, Content Access sent'    => [ true, [ 'Content Access' ], true ],
			'group toggled, no Content Access sent' => [ true, [ 'Registration Date' ], false ],
		];
	}

	/**
	 * The readers a change of holder names are synced in the background, after a group
	 * toggle only when a Content Access field is sent: it changes nothing else. A gift
	 * that moves syncs its readers even when they are also the group's members.
	 *
	 * @dataProvider data_readers_changed
	 *
	 * @param bool     $is_group_toggle Whether a group was turned on or off.
	 * @param string[] $fields          Outgoing field labels.
	 * @param bool     $synced          Whether the readers are synced.
	 */
	public function test_readers_changed_schedules_their_syncs( $is_group_toggle, $fields, $synced ) {
		$this->register_connector( $fields );
		$reader_ids   = self::factory()->user->create_many( 2 );
		$subscription = $this->create_group( ...$reader_ids );

		do_action( 'newspack_subscription_readers_changed', $reader_ids, $subscription, $is_group_toggle );

		$this->assertEqualsCanonicalizing( $synced ? $reader_ids : [], array_column( $this->get_scheduled_syncs(), 0 ) );
	}

	/**
	 * Joining or leaving a group can change only a reader's Content Access, so they
	 * are synced only when an integration sends it.
	 */
	public function test_membership_change_schedules_the_member_when_content_access_is_sent() {
		$member_id = self::factory()->user->create();
		$this->register_connector( [ 'Registration Date' ] );
		do_action( 'newspack_group_subscription_memberships_changed', $member_id );
		$this->assertSame( [], $this->get_scheduled_syncs() );

		$this->register_connector();
		do_action( 'newspack_group_subscription_memberships_changed', $member_id );
		$this->assertSame( [ $member_id ], array_column( $this->get_scheduled_syncs(), 0 ) );
	}

	/**
	 * A renewal's follow-up sync reaches a gift's recipient too, not only the buyer.
	 */
	public function test_renewal_schedules_the_gift_recipient() {
		$this->register_connector();
		$buyer_id     = self::factory()->user->create();
		$recipient_id = self::factory()->user->create();
		$gift         = wcs_create_subscription( [ 'customer_id' => $buyer_id ] );
		\WCS_Gifting::$recipients[ $gift->get_id() ] = $recipient_id;
		$data = [
			'user_id'         => $buyer_id,
			'email'           => 'buyer@example.test',
			'subscription_id' => $gift->get_id(),
		];

		Contact_Sync_Connector::subscription_renewal_attempt( time(), $data, 'test-client' );

		$scheduled = array_merge( ...array_map( fn( $hooks ) => $hooks['newspack_scheduled_esp_sync'] ?? [], _get_cron_array() ) );
		$this->assertEqualsCanonicalizing( [ $buyer_id, $recipient_id ], array_map( fn( $event ) => $event['args'][0], array_values( $scheduled ) ) );
	}

	/**
	 * Login syncs a reader without orders who holds a group seat, and still skips
	 * one who holds nothing.
	 */
	public function test_login_syncs_a_group_member_without_orders() {
		$this->register_connector();
		$member_id = self::factory()->user->create( [ 'user_email' => 'member@example.test' ] );
		$reader_id = self::factory()->user->create( [ 'user_email' => 'reader@example.test' ] );
		$this->create_group( $member_id );

		foreach ( [ $member_id, $reader_id ] as $user_id ) {
			$email = get_userdata( $user_id )->user_email;
			$this->handle_event( 'reader_logged_in', compact( 'user_id', 'email' ) );
		}

		$this->assertSame( [ 'member@example.test' ], $this->get_queued_sync_emails() );
	}

	/**
	 * User IDs with a pending background sync, a repeat for each extra sync.
	 *
	 * @return int[]
	 */
	private function get_scheduled_user_ids() {
		return array_column( $this->get_scheduled_syncs(), 0 );
	}

	/**
	 * Settings saves, as [ settings, fields sent, status, whose sync is scheduled ].
	 *
	 * @return array[]
	 */
	public function data_group_settings_saves() {
		$group_field = [ 'Content Access Group' ];
		return [
			'turned off'                     => [ [ 'enabled' => false ], $group_field, 'active', [ 'owner', 'member' ] ],
			'turned off, name not sent'      => [ [ 'enabled' => false ], [ 'Content Access' ], 'active', [ 'member' ] ],
			'renamed'                        => [ [ 'name' => 'Newsroom' ], $group_field, 'active', [ 'owner', 'member' ] ],
			'renamed, name not sent'         => [ [ 'name' => 'Newsroom' ], [ 'Content Access' ], 'active', [] ],
			'renamed, cancelled'             => [ [ 'name' => 'Newsroom' ], $group_field, 'cancelled', [] ],
			'limit changed'                  => [ [ 'limit' => 5 ], $group_field, 'active', [] ],
			'turned off and renamed at once' => [
				[
					'enabled' => false,
					'name'    => 'Newsroom',
				],
				$group_field,
				'active',
				[ 'owner', 'member' ],
			],
		];
	}

	/**
	 * Turning a group on or off, or renaming it, syncs its owner and members once each,
	 * as far as the fields sent can change.
	 *
	 * @dataProvider data_group_settings_saves
	 *
	 * @param array    $settings Settings saved.
	 * @param string[] $fields   Outgoing field labels.
	 * @param string   $status   Subscription status.
	 * @param string[] $synced   Who is synced.
	 */
	public function test_group_settings_save_syncs_the_readers_it_affects( $settings, $fields, $status, $synced ) {
		$this->register_connector( $fields );
		$member_id    = self::factory()->user->create();
		$subscription = $this->create_group( $member_id );
		$subscription->set_status( $status );
		$ids = [
			'owner'  => $subscription->get_customer_id(),
			'member' => $member_id,
		];

		Group_Subscription_Settings::update_subscription_settings( $subscription, $settings );

		$this->assertEqualsCanonicalizing( array_map( fn( $who ) => $ids[ $who ], $synced ), $this->get_scheduled_user_ids() );
	}

	/**
	 * A rename made while the previous one's sync is running schedules another, because
	 * the running one may have read the old name. A pending one is enough by itself.
	 */
	public function test_rename_during_a_running_sync_schedules_another() {
		$this->register_connector( [ 'Content Access Group' ] );
		$subscription = $this->create_group( self::factory()->user->create() );

		Group_Subscription_Settings::update_subscription_name( $subscription, 'First' );
		Group_Subscription_Settings::update_subscription_name( $subscription, 'Second' );
		$this->assertCount( 2, $this->get_scheduled_user_ids(), 'The owner and the member, once each.' );

		foreach ( as_get_scheduled_actions( [ 'hook' => 'newspack_scheduled_esp_sync' ], 'ids' ) as $action_id ) {
			\ActionScheduler_Store::instance()->log_execution( $action_id );
		}
		Group_Subscription_Settings::update_subscription_name( $subscription, 'Third' );

		$this->assertCount( 2, $this->get_scheduled_user_ids() );
	}

	/**
	 * Two syncs of a reader in one queue run each send the group's name at that moment,
	 * even when no hook in the process announced the rename between them.
	 */
	public function test_repeated_sync_in_one_process_sends_the_current_group_name() {
		$this->register_connector( [ 'Content Access Group' ] );
		wc_create_mock_product(
			[
				'id'   => 9001,
				'name' => 'Group plan',
			]
		);
		$rule    = [
			'slug'  => 'subscription',
			'value' => [ 9001 ],
		];
		$gate_id = self::factory()->post->create( [ 'post_type' => \Newspack\Content_Gate::GATE_CPT ] );
		update_post_meta(
			$gate_id,
			'custom_access',
			[
				'active'       => true,
				'access_rules' => [ [ $rule ] ],
			]
		);
		$member_id    = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$subscription = $this->create_inheriting_group( 9001, $member_id );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$sent    = [];
		$capture = function ( $contact ) use ( &$sent ) {
			$sent[] = $contact['metadata']['Content_Access_Group'] ?? null;
			return $contact;
		};
		add_filter( 'newspack_esp_sync_contact', $capture );

		foreach ( [ 'Before', 'After' ] as $name ) {
			// Straight to the meta, so no hook resets the caches.
			$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', $name );
			\Newspack\Reader_Activation\Contact_Sync::scheduled_sync( $member_id, 'Test' );
		}

		remove_filter( 'newspack_esp_sync_contact', $capture );
		$this->assertSame( [ 'Before', 'After' ], $sent );
	}

	/**
	 * Deletion hooks.
	 *
	 * @return array[]
	 */
	public function data_deletion_hooks() {
		return [
			'from a site'    => [ 'delete_user' ],
			'from a network' => [ 'wpmu_delete_user' ],
		];
	}

	/**
	 * Deleting a group's owner deletes the group, so its members are synced. A member of
	 * a group that survives is not.
	 *
	 * @dataProvider data_deletion_hooks
	 *
	 * @param string $hook Deletion hook.
	 */
	public function test_owner_deletion_syncs_the_members_of_the_deleted_group( $hook ) {
		$this->register_connector();
		list( $member_id, $other_member_id ) = self::factory()->user->create_many( 2 );
		$group    = $this->create_group( $member_id );
		$owner_id = $group->get_customer_id();
		$this->create_group( $other_member_id );
		// Stands in for WCS's trash_users_subscriptions().
		$wcs_delete = function () use ( $group ) {
			global $subscriptions_database;
			unset( $subscriptions_database[ $group->get_id() ] );
		};
		// The ESP snapshot reads the subscription as an order, which the mock can't stand in for.
		remove_action( 'delete_user', [ Contact_Sync_Connector::class, 'store_user_data_before_deletion' ], 5 );
		add_action( $hook, $wcs_delete, 10 );

		do_action( $hook, $owner_id, null, get_userdata( $owner_id ) );

		$this->assertSame( [ $member_id ], $this->get_scheduled_user_ids() );
	}

	/**
	 * Create a group that is on or off as its product says.
	 *
	 * @param int $product_id Product ID.
	 * @param int $member_id  Member user ID.
	 *
	 * @return \WC_Subscription
	 */
	private function create_inheriting_group( int $product_id, int $member_id ) {
		$subscription = wcs_create_subscription(
			[
				'customer_id' => self::factory()->user->create(),
				'status'      => 'active',
				'items'       => [ new \WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		return $subscription;
	}

	/**
	 * Run the pending look at a toggled product's groups, returning its arguments.
	 *
	 * @return array|null Null when none is pending.
	 */
	private function run_product_sync() {
		$query   = [
			'hook'   => Contact_Sync_Connector::GROUP_PRODUCT_SYNC_HOOK,
			'status' => \ActionScheduler_Store::STATUS_PENDING,
		];
		$actions = as_get_scheduled_actions( $query );
		as_unschedule_all_actions( Contact_Sync_Connector::GROUP_PRODUCT_SYNC_HOOK );
		if ( ! $actions ) {
			return null;
		}
		$args = reset( $actions )->get_args();
		do_action_ref_array( Contact_Sync_Connector::GROUP_PRODUCT_SYNC_HOOK, $args );
		return $args;
	}

	/**
	 * Turning a product's groups on or off syncs the readers of the groups that follow
	 * it, in the background. A group of another product, one with its own setting, and
	 * a subscriber with no members are left alone.
	 */
	public function test_product_toggle_syncs_the_groups_that_follow_it() {
		$this->register_connector( [ 'Content Access', 'Content Access Group' ] );
		$product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$member_ids = self::factory()->user->create_many( 3 );
		$following  = $this->create_inheriting_group( $product_id, $member_ids[0] );
		$this->create_inheriting_group( $product_id + 1000, $member_ids[1] );
		$this->create_inheriting_group( $product_id, $member_ids[2] )
			->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		wcs_create_subscription(
			[
				'customer_id' => self::factory()->user->create(),
				'status'      => 'active',
				'items'       => [ new \WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);

		$toggle = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled';
		update_post_meta( $product_id, $toggle, 'no' );
		$this->assertNull( $this->run_product_sync(), 'A first save that leaves groups off changes nothing.' );
		update_post_meta( $product_id, $toggle, 'yes' );
		$this->assertSame( [], $this->get_scheduled_user_ids(), 'Nothing is looked up in the request that saves the product.' );
		$this->run_product_sync();

		$this->assertEqualsCanonicalizing( [ $member_ids[0], $following->get_customer_id() ], $this->get_scheduled_user_ids() );
	}

	/**
	 * A product with more groups than one run covers is worked through over several,
	 * each starting where the last stopped.
	 */
	public function test_product_toggle_covers_every_group_over_several_runs() {
		$this->register_connector();
		$product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$member_ids = self::factory()->user->create_many( Contact_Sync_Connector::GROUPS_PER_RUN + 1 );
		foreach ( $member_ids as $member_id ) {
			$last_group = $this->create_inheriting_group( $product_id, $member_id );
		}

		do_action( 'newspack_group_subscription_product_toggled', $product_id );

		$this->assertSame( [ $product_id, 0 ], $this->run_product_sync() );
		$this->assertCount( Contact_Sync_Connector::GROUPS_PER_RUN, $this->get_scheduled_user_ids() );
		$this->assertSame( [ $product_id, $last_group->get_id() - 1 ], $this->run_product_sync() );
		$this->assertEqualsCanonicalizing( $member_ids, $this->get_scheduled_user_ids() );
		$this->assertNull( $this->run_product_sync() );
	}
}
