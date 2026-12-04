<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing
/**
 * Tests Contact_Pull::store_contact_data_for_reader(): storing integration
 * data for a reader named by email or user ID, creating them when asked.
 *
 * @package Newspack\Tests
 */

use Newspack\Data_Events;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\Reader_Data;

require_once __DIR__ . '/class-failing-sample-integration.php';

class Test_Contact_Pull_Store_For_Reader extends WP_UnitTestCase {

	private $integration;

	private $user_id;

	private $mails = 0;

	public function set_up() {
		parent::set_up();
		Failing_Sample_Integration::reset();
		$this->integration = new Failing_Sample_Integration( 'reader_mock', 'Reader Mock' );
		Integrations::register( $this->integration );
		Integrations::enable( 'reader_mock' );
		update_option( 'newspack_integration_incoming_fields_reader_mock', [ 'level' => [ 'name' => 'Level' ] ] );
		$this->user_id = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader@example.com',
			]
		);
		$this->mails = 0;
		add_filter( 'pre_wp_mail', [ $this, 'count_mail' ] );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', [ $this, 'count_mail' ] );
		delete_option( 'newspack_integration_incoming_fields_reader_mock' );
		Integrations::disable( 'reader_mock' );
		Failing_Sample_Integration::reset();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function count_mail() {
		$this->mails++;
		return true;
	}

	private function count_users() {
		return count( get_users( [ 'fields' => 'ID' ] ) );
	}

	public function test_existing_reader_by_email_is_updated_not_created() {
		$users  = $this->count_users();
		$result = Contact_Pull::store_contact_data_for_reader( 'reader@example.com', $this->integration, [ 'level' => 'gold' ] );

		$this->assertSame(
			[
				'user_id'      => $this->user_id,
				'created'      => false,
				'changed_keys' => [ 'level' ],
			],
			$result
		);
		$this->assertSame( '"gold"', Reader_Data::get_data( $this->user_id, 'level' ) );
		$this->assertSame( $users, $this->count_users() );
	}

	public function test_email_is_matched_ignoring_case_and_surrounding_whitespace() {
		$users  = $this->count_users();
		$result = Contact_Pull::store_contact_data_for_reader( ' Reader@Example.COM ', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );

		$this->assertSame( $this->user_id, $result['user_id'] );
		$this->assertFalse( $result['created'] );
		$this->assertSame( $users, $this->count_users(), 'No second account for the same address.' );
	}

	public function test_existing_reader_by_user_id_is_updated() {
		$result = Contact_Pull::store_contact_data_for_reader( $this->user_id, $this->integration, [ 'level' => 'gold' ] );

		$this->assertSame( $this->user_id, $result['user_id'] );
		$this->assertSame( [ 'level' ], $result['changed_keys'] );
	}

	public function test_unknown_email_without_create_returns_reader_not_found() {
		$users  = $this->count_users();
		$result = Contact_Pull::store_contact_data_for_reader( 'nobody@example.com', $this->integration, [ 'level' => 'gold' ] );

		$this->assertWPError( $result );
		$this->assertSame( 'reader_not_found', $result->get_error_code() );
		$this->assertSame( $users, $this->count_users() );
	}

	public function test_unknown_user_id_with_create_returns_reader_not_found_and_creates_nothing() {
		$users  = $this->count_users();
		$result = Contact_Pull::store_contact_data_for_reader( 999999, $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );

		$this->assertWPError( $result );
		$this->assertSame( 'reader_not_found', $result->get_error_code() );
		$this->assertSame( $users, $this->count_users() );
	}

	/**
	 * A reference that is not an address names nobody, whatever its type.
	 *
	 * @dataProvider references_that_name_nobody
	 *
	 * @param mixed $reader A reference a careless handler could pass.
	 */
	public function test_invalid_email_returns_invalid_email_and_creates_nothing( $reader ) {
		$users  = $this->count_users();
		$result = Contact_Pull::store_contact_data_for_reader( $reader, $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
		$this->assertSame( $users, $this->count_users() );
	}

	public function references_that_name_nobody() {
		return [
			'not an address' => [ 'not-an-email' ],
			// Cleaning these up would turn them into reader@example.com: someone else.
			'a stray comma'  => [ 'rea,der@example.com' ],
			'an inner space' => [ 'rea der@example.com' ],
			'empty string'   => [ '' ],
			'only spaces'    => [ '   ' ],
			'null'           => [ null ],
			'a list'         => [ [ 'reader@example.com' ] ],
		];
	}

	public function test_email_of_a_non_reader_account_returns_not_a_reader() {
		$admin_id = $this->factory->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'admin@example.com',
			]
		);
		$result   = Contact_Pull::store_contact_data_for_reader( 'admin@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );

		$this->assertWPError( $result );
		$this->assertSame( 'not_a_reader', $result->get_error_code() );
		$this->assertFalse( Reader_Data::get_data( $admin_id, 'level' ), 'Nothing is stored on a staff account.' );
		$this->assertSame( 0, $this->mails, 'No login reminder goes to the staff member.' );
	}

	public function test_user_id_of_a_non_reader_account_returns_not_a_reader() {
		$admin_id = $this->factory->user->create( [ 'role' => 'administrator' ] );
		$result   = Contact_Pull::store_contact_data_for_reader( $admin_id, $this->integration, [ 'level' => 'gold' ] );

		$this->assertWPError( $result );
		$this->assertSame( 'not_a_reader', $result->get_error_code() );
	}

	public function test_unknown_email_with_create_registers_a_reader_and_stores() {
		$result = Contact_Pull::store_contact_data_for_reader(
			'new@example.com',
			$this->integration,
			[ 'level' => 'gold' ],
			[
				'create_if_missing' => true,
				'display_name'      => 'New Reader',
			]
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$this->assertSame( [ 'level' ], $result['changed_keys'] );
		$user = get_user_by( 'email', 'new@example.com' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $user->ID, $result['user_id'] );
		$this->assertTrue( Reader_Activation::is_user_reader( $user ) );
		$this->assertSame( 0, get_current_user_id(), 'The request is not signed in as the new reader.' );
		$this->assertSame( 'New Reader', $user->display_name );
		$this->assertSame( 'integration-webhook', get_user_meta( $user->ID, Reader_Activation::REGISTRATION_METHOD, true ) );
		$this->assertSame( '"gold"', Reader_Data::get_data( $user->ID, 'level' ) );
	}

	public function test_unknown_email_with_create_is_not_created_when_no_enabled_field_is_sent() {
		$users  = $this->count_users();
		$result = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'not_enabled' => 'x' ], [ 'create_if_missing' => true ] );

		$this->assertWPError( $result );
		$this->assertSame( 'reader_not_found', $result->get_error_code() );
		$this->assertSame( $users, $this->count_users() );
	}

	public function test_an_existing_reader_is_still_resolved_when_no_enabled_field_is_sent() {
		$result = Contact_Pull::store_contact_data_for_reader( 'reader@example.com', $this->integration, [ 'not_enabled' => 'x' ], [ 'create_if_missing' => true ] );

		$this->assertSame( $this->user_id, $result['user_id'] );
		$this->assertSame( [], $result['changed_keys'] );
	}

	public function test_created_reader_registration_carries_the_integration_id() {
		$seen     = null;
		$listener = function ( $email, $authenticate, $user_id, $existing_user, $metadata ) use ( &$seen ) {
			$seen = compact( 'authenticate', 'metadata' );
		};
		add_action( 'newspack_registered_reader', $listener, 10, 5 );
		Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		remove_action( 'newspack_registered_reader', $listener, 10 );

		$this->assertFalse( $seen['authenticate'] );
		$this->assertSame( 'reader_mock', $seen['metadata']['integration_id'] );
		$this->assertSame( Contact_Pull::REGISTRATION_METHOD, $seen['metadata']['registration_method'] );
	}

	public function test_creation_sends_no_email() {
		$result = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		// The registration event is handled in a later request; run its handlers here.
		Data_Events::handle(
			'reader_registered',
			time(),
			[
				'user_id'  => $result['user_id'],
				'email'    => 'new@example.com',
				'metadata' => [
					'registration_method' => Contact_Pull::REGISTRATION_METHOD,
					'integration_id'      => 'reader_mock',
				],
			],
			''
		);

		$this->assertSame( 0, $this->mails );
	}

	public function test_second_create_for_the_same_email_proceeds_as_an_update() {
		$first  = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		$second = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'silver' ], [ 'create_if_missing' => true ] );

		$this->assertTrue( $first['created'] );
		$this->assertIsArray( $second );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $first['user_id'], $second['user_id'] );
		$this->assertSame( 0, $this->mails, 'The second request sends the reader no sign-in link.' );
	}

	/**
	 * Two webhooks for the same new contact can both find no account; the one
	 * that registers second is told the account exists and must carry on.
	 */
	public function test_an_account_that_appears_during_creation_is_updated() {
		$racing_id = 0;
		// Simulate the lost race: the first lookup for the address inserts the
		// other request's account and still reports none, so only the lookup
		// inside register_reader() finds it.
		$first_lookup = true;
		$filter       = function ( $query ) use ( &$first_lookup, &$racing_id ) {
			if ( $first_lookup && false !== strpos( $query, 'racer@example.com' ) && 0 === stripos( ltrim( $query ), 'SELECT' ) ) {
				$first_lookup = false;
				remove_all_filters( 'query' );
				$racing_id = wp_insert_user(
					[
						'user_login' => 'racer',
						'user_email' => 'racer@example.com',
						'user_pass'  => wp_generate_password(),
						'role'       => 'subscriber',
					]
				);
				// Our lookup still sees no account.
				return str_replace( 'racer@example.com', 'nobody-at-all@example.com', $query );
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$result = Contact_Pull::store_contact_data_for_reader( 'racer@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		remove_filter( 'query', $filter );

		$this->assertIsArray( $result );
		$this->assertSame( $racing_id, $result['user_id'] );
		$this->assertFalse( $result['created'] );
		$this->assertSame( '"gold"', Reader_Data::get_data( $racing_id, 'level' ) );
		$this->assertSame( 0, $this->mails, 'Losing the race sends the reader no sign-in link.' );
	}

	/**
	 * The tightest race: the account appears after register_reader() looked
	 * and before it inserted, so the insert itself is refused.
	 */
	public function test_an_account_that_appears_during_the_insert_is_updated() {
		$racing_id = 0;
		$race      = function ( $user_data ) use ( &$racing_id ) {
			if ( ! $racing_id ) {
				$racing_id = wp_insert_user(
					[
						'user_login' => 'late-racer',
						'user_email' => 'late-racer@example.com',
						'user_pass'  => wp_generate_password(),
						'role'       => 'subscriber',
					]
				);
			}
			return $user_data;
		};
		add_filter( 'newspack_register_reader_user_data', $race );
		$result = Contact_Pull::store_contact_data_for_reader( 'late-racer@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		remove_filter( 'newspack_register_reader_user_data', $race );

		$this->assertIsArray( $result );
		$this->assertSame( $racing_id, $result['user_id'] );
		$this->assertFalse( $result['created'] );
	}

	public function test_a_store_error_is_returned() {
		delete_option( 'newspack_integration_incoming_fields_reader_mock' );
		$result = Contact_Pull::store_contact_data_for_reader( $this->user_id, $this->integration, [ 'level' => 'gold' ] );

		$this->assertWPError( $result );
		$this->assertSame( 'no_selected_incoming_fields', $result->get_error_code() );
	}
}
