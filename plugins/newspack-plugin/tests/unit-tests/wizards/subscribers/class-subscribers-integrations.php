<?php
/**
 * Tests for the integration data on the Subscribers wizard's reader profile.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\Reader_Activation\Integrations\Incoming_Field;
use Newspack\Subscribers_Integrations;

require_once dirname( __DIR__, 2 ) . '/integrations/class-sample-integration.php';

/**
 * Subscribers_Integrations::for_user().
 *
 * @group subscribers-wizard
 */
class Test_Subscribers_Integrations extends WP_UnitTestCase {

	/**
	 * The integration whose fields the tests read.
	 *
	 * @var Sample_Integration
	 */
	private $integration;

	/**
	 * The reader's user ID.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Enable one integration, and no other.
	 */
	public function set_up() {
		parent::set_up();
		Sample_Integration::reset();
		$this->user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_option( Integrations::OPTION_NAME, [] );
		$this->integration = $this->add_integration(
			new class( 'profile_mock', 'Profile Mock' ) extends Sample_Integration {
				/**
				 * Take the name and options from the stored field.
				 *
				 * @param Incoming_Field $field The field.
				 * @return Incoming_Field
				 */
				protected function configure_incoming_field( $field ) {
					$raw = $field->get_raw_data();
					return $field->set_name( $raw['name'] )->set_options( $raw['options'] ?? [] );
				}
			}
		);
	}

	/**
	 * Disable the integrations again.
	 */
	public function tear_down() {
		Integrations::disable( 'profile_mock' );
		Integrations::disable( 'profile_broken' );
		Sample_Integration::reset();
		parent::tear_down();
	}

	/**
	 * Register and enable an integration.
	 *
	 * @param Sample_Integration $integration The integration.
	 * @return Sample_Integration
	 */
	private function add_integration( $integration ) {
		Integrations::register( $integration );
		Integrations::enable( $integration->get_id() );
		return $integration;
	}

	/**
	 * Enable incoming fields on the integration.
	 *
	 * @param array $fields Field key => raw data.
	 */
	private function enable_fields( array $fields ) {
		update_option( 'newspack_integration_incoming_fields_profile_mock', $fields );
	}

	/**
	 * Store data as a pull would, and return the displayed value of one field.
	 *
	 * @param mixed      $value The value the provider sent.
	 * @param array|null $options Options of the field, if any.
	 * @return string|null
	 */
	private function displayed( $value, ?array $options = null ) {
		$this->enable_fields(
			[
				'field' => [
					'name'    => 'Field',
					'options' => $options ?? [],
				],
			]
		);
		$this->assertIsArray( Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'field' => $value ] ) );
		return Subscribers_Integrations::for_user( $this->user_id )[0]['fields'][0]['value'];
	}

	/**
	 * Every enabled field is listed, whether or not the reader has a value.
	 */
	public function test_lists_fields_with_and_without_a_value() {
		$this->enable_fields(
			[
				'city' => [ 'name' => 'City' ],
				'plan' => [ 'name' => 'Plan' ],
			]
		);
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'city' => 'Lisbon' ] );

		$items = Subscribers_Integrations::for_user( $this->user_id );

		$this->assertCount( 1, $items );
		$this->assertSame( 'profile_mock', $items[0]['id'] );
		$this->assertSame( 'Profile Mock', $items[0]['name'] );
		$this->assertTrue( $items[0]['syncing'] );
		$this->assertSame( [ 'city', 'plan' ], wp_list_pluck( $items[0]['fields'], 'key' ) );
		$this->assertSame( [ 'City', 'Plan' ], wp_list_pluck( $items[0]['fields'], 'name' ) );
		$this->assertSame( [ 'Lisbon', null ], wp_list_pluck( $items[0]['fields'], 'value' ) );
	}

	/**
	 * The profile endpoint carries the integrations.
	 */
	public function test_profile_endpoint_returns_integrations() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		do_action( 'rest_api_init' );
		$this->enable_fields( [ 'city' => [ 'name' => 'City' ] ] );
		Contact_Pull::store_contact_data( $this->user_id, $this->integration, [ 'city' => 'Lisbon' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request  = new WP_REST_Request( 'GET', '/newspack/v1/wizard/newspack-subscribers/subscribers/' . $this->user_id );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Lisbon', $response->get_data()['integrations'][0]['fields'][0]['value'] );
	}

	/**
	 * Nothing to list means no entry.
	 */
	public function test_leaves_out_integrations_without_fields_or_disabled() {
		$this->assertSame( [], Subscribers_Integrations::for_user( $this->user_id ) );

		$this->enable_fields( [ 'city' => [ 'name' => 'City' ] ] );
		$this->assertCount( 1, Subscribers_Integrations::for_user( $this->user_id ) );

		Integrations::disable( 'profile_mock' );
		$this->assertSame( [], Subscribers_Integrations::for_user( $this->user_id ) );
	}

	/**
	 * A paused or unconfigured integration keeps its values, marked as not syncing.
	 */
	public function test_marks_integrations_that_are_not_syncing() {
		$this->enable_fields( [ 'city' => [ 'name' => 'City' ] ] );

		Sample_Integration::$is_set_up_value = false;
		$this->assertFalse( Subscribers_Integrations::for_user( $this->user_id )[0]['syncing'] );

		Sample_Integration::$is_set_up_value = true;
		$this->integration->update_settings_field_value( 'incoming_sync_enabled', false );
		$this->assertFalse( Subscribers_Integrations::for_user( $this->user_id )[0]['syncing'] );
	}

	/**
	 * Values of every stored shape come out as readable text.
	 *
	 * @param mixed       $value    The value the provider sent.
	 * @param string|null $expected The displayed text.
	 * @param array|null  $options  Options of the field, if any.
	 *
	 * @dataProvider values
	 */
	public function test_displays_values( $value, $expected, $options = null ) {
		$this->assertSame( $expected, $this->displayed( $value, $options ) );
	}

	/**
	 * Data provider for test_displays_values().
	 *
	 * @return array
	 */
	public function values(): array {
		$options = [
			[
				'value' => '1',
				'label' => 'Gold',
			],
			[
				'value' => '2',
				'label' => 'Silver',
			],
		];
		return [
			'text'                   => [ 'Lisbon', 'Lisbon' ],
			'true'                   => [ true, 'Yes' ],
			'false'                  => [ false, 'No' ],
			'zero'                   => [ 0, '0' ],
			'empty text'             => [ '', null ],
			'null'                   => [ null, null ],
			'empty list'             => [ [], null ],
			'list'                   => [ [ 'a', 'b' ], 'a, b' ],
			'option'                 => [ '1', 'Gold', $options ],
			'number option'          => [ 2, 'Silver', $options ],
			'unknown option'         => [ '3', '3', $options ],
			'options'                => [ [ '1', '2' ], 'Gold, Silver', $options ],
			'ActiveCampaign options' => [ '||1||2||', 'Gold, Silver', $options ],
			'keyed array'            => [ [ 'a' => 1 ], '{"a":1}' ],
			'quotes'                 => [ 'The "big" one', 'The "big" one' ],
		];
	}

	/**
	 * An integration that throws is marked as failed, and the others are still listed.
	 */
	public function test_marks_an_integration_that_throws() {
		$this->enable_fields( [ 'city' => [ 'name' => 'City' ] ] );
		$this->add_integration(
			new class( 'profile_broken', 'Broken' ) extends Sample_Integration {
				/**
				 * Break.
				 *
				 * @throws \RuntimeException Always.
				 */
				public function get_enabled_incoming_fields() {
					throw new \RuntimeException( 'Broken.' );
				}
			}
		);

		$items = Subscribers_Integrations::for_user( $this->user_id );

		$this->assertSame( [ 'profile_mock', 'profile_broken' ], wp_list_pluck( $items, 'id' ) );
		$this->assertSame( [ false, true ], wp_list_pluck( $items, 'failed' ) );
		$this->assertSame( [], $items[1]['fields'] );
	}
}
