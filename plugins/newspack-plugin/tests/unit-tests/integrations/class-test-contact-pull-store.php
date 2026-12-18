<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing
/**
 * Tests Contact_Pull::store_contact_data(), the store half of a pull, and the
 * actions that announce a change to a reader's stored integration data.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\Reader_Data;

require_once __DIR__ . '/class-failing-sample-integration.php';

class Test_Contact_Pull_Store extends WP_UnitTestCase {

	private $user_id;

	private $integration;

	private $events = [];

	public function set_up() {
		parent::set_up();
		Failing_Sample_Integration::reset();
		$this->integration = new Failing_Sample_Integration( 'store_mock', 'Store Mock' );
		Integrations::register( $this->integration );
		Integrations::enable( 'store_mock' );
		update_option(
			'newspack_integration_incoming_fields_store_mock',
			[
				'field_a' => [ 'name' => 'Field A' ],
				'field_b' => [ 'name' => 'Field B' ],
			]
		);
		$this->user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->events  = [];
		add_action( 'newspack_integration_contact_data_before_change', [ $this, 'record_before' ], 10, 3 );
		add_action( 'newspack_integration_contact_data_changed', [ $this, 'record_changed' ], 10, 3 );
	}

	public function tear_down() {
		remove_action( 'newspack_integration_contact_data_before_change', [ $this, 'record_before' ], 10 );
		remove_action( 'newspack_integration_contact_data_changed', [ $this, 'record_changed' ], 10 );
		delete_option( 'newspack_integration_incoming_fields_store_mock' );
		Integrations::disable( 'store_mock' );
		Failing_Sample_Integration::reset();
		parent::tear_down();
	}

	public function record_before( $user_id, $integration, $keys ) {
		$this->events[] = [
			'action'      => 'before',
			'user_id'     => $user_id,
			'integration' => $integration->get_id(),
			'keys'        => $keys,
			'stored'      => Reader_Data::get_data( $user_id, 'field_a' ),
		];
	}

	public function record_changed( $user_id, $integration, $keys ) {
		$this->events[] = [
			'action'      => 'changed',
			'user_id'     => $user_id,
			'integration' => $integration->get_id(),
			'keys'        => $keys,
			'stored'      => Reader_Data::get_data( $user_id, 'field_a' ),
		];
	}

	public function test_store_filters_to_enabled_fields_and_returns_changed_keys() {
		$result = Contact_Pull::store_contact_data(
			$this->user_id,
			$this->integration,
			[
				'field_a' => 'gold',
				'other'   => 'x',
			]
		);
		$this->assertSame( [ 'field_a' ], $result );
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'field_a' ) );
		$this->assertFalse( Reader_Data::get_data( $this->user_id, 'other' ), 'A field not enabled as incoming is never stored.' );
	}

	public function test_store_returns_empty_array_when_nothing_changed() {
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ] );
		$this->assertSame( [], Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ] ) );
	}

	/**
	 * What is stored is not the encoded value byte for byte: it is sanitized,
	 * and every meta write unslashes it. A comparison that ignored either
	 * would report these values as changed on every pull.
	 *
	 * @dataProvider values_stored_differently_from_how_they_encode
	 *
	 * @param mixed $value A value a provider can return.
	 */
	public function test_storing_the_same_value_twice_reports_no_change( $value ) {
		$this->assertSame( [ 'field_a' ], Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => $value ] ) );
		$this->events = [];
		$this->assertSame( [], Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => $value ] ) );
		$this->assertSame( [], $this->events );
	}

	public function values_stored_differently_from_how_they_encode() {
		return [
			'non-ASCII text' => [ 'café' ],
			'a URL'          => [ 'https://example.com/a/b' ],
			'a list'         => [ [ 'one', 'two/three' ] ],
			'markup'         => [ '<b>Gold</b> member' ],
			'a number'       => [ 12.5 ],
			'a boolean'      => [ true ],
		];
	}

	public function test_store_reports_only_the_keys_whose_value_changed() {
		Contact_Pull::store_contact_data(
			$this->user_id,
			$this->integration,
			[
				'field_a' => 'gold',
				'field_b' => 1,
			]
		);
		$result = Contact_Pull::store_contact_data(
			$this->user_id,
			$this->integration,
			[
				'field_a' => 'gold',
				'field_b' => 2,
			]
		);
		$this->assertSame( [ 'field_b' ], $result );
	}

	public function test_before_action_fires_before_the_write_and_changed_action_after() {
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'silver' ] );
		$this->events = [];

		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ] );

		$this->assertSame( [ 'before', 'changed' ], array_column( $this->events, 'action' ) );
		$this->assertSame( '"silver"', $this->events[0]['stored'], 'The before action sees the value about to be replaced.' );
		$this->assertSame( '"gold"', $this->events[1]['stored'] );
		foreach ( $this->events as $event ) {
			$this->assertSame( $this->user_id, $event['user_id'] );
			$this->assertSame( 'store_mock', $event['integration'] );
			$this->assertSame( [ 'field_a' ], $event['keys'] );
		}
	}

	public function test_actions_do_not_fire_when_nothing_changes() {
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ] );
		$this->events = [];
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ] );
		$this->assertSame( [], $this->events );
	}

	public function test_actions_do_not_fire_on_dry_run() {
		$result = Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ], [ 'dry_run' => true ] );
		$this->assertSame( [], $result );
		$this->assertSame( [], $this->events );
		$this->assertFalse( Reader_Data::get_data( $this->user_id, 'field_a' ) );
	}

	public function test_actions_do_not_fire_when_announce_is_false() {
		$result = Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ], [ 'announce' => false ] );
		$this->assertSame( [ 'field_a' ], $result, 'The change is still reported to the caller.' );
		$this->assertSame( [], $this->events );
	}

	/**
	 * Fill the reader to the data-key cap and enable an incoming field the
	 * cap can still refuse. Read-only incoming fields are exempt from the cap,
	 * so the field is one whose key the browser also writes, which is not
	 * read-only.
	 */
	private function fill_reader_to_cap() {
		update_option( 'newspack_integration_incoming_fields_store_mock', [ 'referrer' => [ 'name' => 'Referrer' ] ] );
		for ( $i = 0; $i < Reader_Data::MAX_ITEMS; $i++ ) {
			Reader_Data::update_item( $this->user_id, "filler_{$i}", '"x"' );
		}
	}

	public function test_write_failure_returns_wp_error_reader_data_write_failed() {
		$this->fill_reader_to_cap();
		$result = Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'referrer' => 'gold' ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'reader_data_write_failed', $result->get_error_code() );
	}

	public function test_a_change_that_could_not_be_written_is_not_announced_as_changed() {
		$this->fill_reader_to_cap();
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'referrer' => 'gold' ] );
		$changed = array_values(
			array_filter(
				$this->events,
				function ( $event ) {
					return 'changed' === $event['action'];
				}
			)
		);
		$this->assertCount( 1, $changed, 'A listener that prepared in the before action is always told how it ended.' );
		$this->assertSame( [], $changed[0]['keys'] );
	}

	public function test_no_enabled_fields_returns_wp_error_no_selected_incoming_fields() {
		delete_option( 'newspack_integration_incoming_fields_store_mock' );
		$result = Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field_a' => 'gold' ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'no_selected_incoming_fields', $result->get_error_code() );
	}

	public function test_pull_single_integration_returns_true_and_announces() {
		Failing_Sample_Integration::$pull_data = [ 'field_a' => 'gold' ];
		$this->assertTrue( Contact_Pull::pull_single_integration( $this->user_id, $this->integration ) );
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'field_a' ) );
		$this->assertSame( [ 'before', 'changed' ], array_column( $this->events, 'action' ) );
	}

	public function test_pull_single_integration_can_be_told_not_to_announce() {
		Failing_Sample_Integration::$pull_data = [ 'field_a' => 'gold' ];
		$pending_keys                          = [];
		$this->assertTrue( Contact_Pull::pull_single_integration( $this->user_id, $this->integration, false, null, $pending_keys, false ) );
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'field_a' ) );
		$this->assertSame( [], $this->events );
	}
}
