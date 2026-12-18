<?php
/**
 * Tests Address contact metadata.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Sync\Contact_Metadata\Address;
use Newspack\Reader_Activation\Sync\Metadata;

require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';

/**
 * Test the Address metadata class.
 */
class Test_Address_Metadata extends WP_UnitTestCase {

	/**
	 * Clean up after each test.
	 */
	public function tear_down() {
		delete_option( Metadata::SCHEMA_ORIGIN_OPTION );
		parent::tear_down();
	}

	/**
	 * Each saved part lands on its own field, and an empty part of a saved address
	 * is sent so it clears the previous value.
	 */
	public function test_saved_address_is_sent_whole() {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'billing_address_1', '1 Main St' );
		update_user_meta( $user_id, 'billing_city', 'Boston' );
		update_user_meta( $user_id, 'billing_state', 'MA' );
		update_user_meta( $user_id, 'billing_postcode', '02134' );
		update_user_meta( $user_id, 'billing_country', 'US' );

		$this->assertSame(
			[
				'Billing_Address_1' => '1 Main St',
				'Billing_Address_2' => '',
				'Billing_City'      => 'Boston',
				'Billing_State'     => 'MA',
				'Billing_Postcode'  => '02134',
				'Billing_Country'   => 'US',
			],
			( new Address( $user_id ) )->get_metadata(),
			'The shipping address has nothing saved, so it is omitted.'
		);
	}

	/**
	 * A reader with no saved address sends nothing.
	 */
	public function test_no_saved_address_sends_nothing() {
		$this->assertSame( [], ( new Address( self::factory()->user->create() ) )->get_metadata() );
	}

	/**
	 * A country and state alone can be the store's own, filled in at checkout, so
	 * they are not sent as the reader's address.
	 */
	public function test_country_and_state_alone_send_nothing() {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'billing_state', 'MA' );
		update_user_meta( $user_id, 'billing_country', 'US' );
		$this->assertSame( [], ( new Address( $user_id ) )->get_metadata() );
	}

	/**
	 * Addresses can be selected, but no site sends them by default.
	 */
	public function test_address_fields_are_available_but_off_by_default() {
		$labels = array_values( Address::get_fields() );
		$this->assertSame( $labels, array_values( array_intersect( Metadata::get_default_fields(), $labels ) ) );
		$this->assertContains( 'Address', array_column( Metadata::get_grouped_default_fields(), 'section' ) );
		foreach ( [ 'v1', 'v2' ] as $era ) {
			update_option( Metadata::SCHEMA_ORIGIN_OPTION, $era );
			$this->assertSame( [], array_intersect( Metadata::get_default_enabled_fields(), $labels ) );
		}
	}

	/**
	 * Mailchimp stores address fields as text, whatever the first value looks like.
	 */
	public function test_mailchimp_stores_address_fields_as_text() {
		$prefix = Integrations::get_integration( 'esp' )->get_metadata_prefix();
		$this->assertSame( 'text', apply_filters( 'newspack_newsletters_mailchimp_merge_field_type', 'number', $prefix . 'Billing Postcode', '02134' ) );
		$this->assertSame( 'number', apply_filters( 'newspack_newsletters_mailchimp_merge_field_type', 'number', $prefix . 'Total Paid', '10' ) );
	}

	/**
	 * Addresses are hidden in the entry Newspack Newsletters logs for each upsert.
	 */
	public function test_addresses_are_hidden_in_the_newsletters_log() {
		$name    = Integrations::get_integration( 'esp' )->get_metadata_prefix() . 'Shipping City';
		$contact = [
			'email'    => 'reader@example.com',
			'metadata' => [ $name => 'Boston' ],
		];
		$this->assertSame( [ $name => '[redacted]' ], apply_filters( 'newspack_newsletters_upsert_logged_contact', $contact )['metadata'] );
	}
}
