<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing
/**
 * Tests Contact_Pull::store_contact_data_for_reader(): storing integration
 * data for a reader named by email or user ID, creating them when asked.
 *
 * @package Newspack\Tests
 */

use Newspack\Data_Events;
use Newspack\Magic_Link;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\Reader_Data;

require_once __DIR__ . '/class-failing-sample-integration.php';

class Test_Contact_Pull_Store_For_Reader extends WP_UnitTestCase {

	private $integration;

	private $user_id;

	private $mails = [];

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
		$this->mails = [];
		add_filter( 'pre_wp_mail', [ $this, 'count_mail' ], 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', [ $this, 'count_mail' ] );
		delete_option( 'newspack_integration_incoming_fields_reader_mock' );
		Integrations::disable( 'reader_mock' );
		Failing_Sample_Integration::reset();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function count_mail( $short_circuit, $atts ) {
		$this->mails[] = $atts;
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
		$this->assertSame( [], $this->mails, 'No login reminder goes to the staff member.' );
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

	/**
	 * An account does not need values to hold.
	 *
	 * @dataProvider data_nothing_to_store
	 *
	 * @param array $data Data with no enabled incoming field in it.
	 */
	public function test_unknown_email_with_create_is_created_with_nothing_to_store( $data ) {
		$result = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, $data, [ 'create_if_missing' => true ] );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$this->assertSame( [], $result['changed_keys'] );
		$user = get_user_by( 'email', 'new@example.com' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $user->ID, $result['user_id'] );
		$this->assertTrue( Reader_Activation::is_user_reader( $user ) );
	}

	public function data_nothing_to_store() {
		return [
			'no data'                  => [ [] ],
			'only a field not enabled' => [ [ 'not_enabled' => 'x' ] ],
		];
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

	public function test_creation_sends_the_reader_the_verification_email() {
		$result = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		$this->handle_registration_event( $result['user_id'] );

		$this->assertCount( 1, $this->mails, 'One email, and the registration push adds none.' );
		$this->assertSame( 'new@example.com', $this->mails[0]['to'] );
		$this->assertFalse( Reader_Activation::is_reader_verified( get_user_by( 'id', $result['user_id'] ) ) );
	}

	/**
	 * The link is asked for by the platform and followed by the reader, so it
	 * must not be tied to the client that asked.
	 */
	public function test_the_verification_link_is_not_tied_to_the_requesting_client() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
		$original_remote_addr   = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$result                 = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		if ( null === $original_remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

		$tokens = get_user_meta( $result['user_id'], Magic_Link::TOKENS_META, true );
		$this->assertCount( 1, $tokens );
		$this->assertSame( '', $tokens[0]['client'] );
		$this->assertFalse( has_filter( 'newspack_magic_link_client_hash_args', '__return_empty_array' ), 'Links asked for later are tied again.' );
	}

	public function test_creation_sends_no_email_when_the_integration_opts_out() {
		$result = Contact_Pull::store_contact_data_for_reader(
			'new@example.com',
			$this->integration,
			[ 'level' => 'gold' ],
			[
				'create_if_missing'       => true,
				'send_verification_email' => false,
			]
		);
		$this->handle_registration_event( $result['user_id'] );

		$this->assertTrue( $result['created'] );
		$this->assertSame( [], $this->mails );
	}

	public function test_an_update_sends_no_email() {
		Contact_Pull::store_contact_data_for_reader( 'reader@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );

		$this->assertSame( [], $this->mails );
	}

	public function test_an_email_that_cannot_be_sent_does_not_fail_the_store() {
		add_filter( 'newspack_can_magic_link', '__return_false' );
		$result = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		remove_filter( 'newspack_can_magic_link', '__return_false' );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$this->assertSame( [ 'level' ], $result['changed_keys'] );
		$this->assertSame( [], $this->mails );
	}

	public function test_an_email_whose_send_throws_does_not_fail_the_store() {
		$throw = function () {
			throw new \RuntimeException( 'The mailer is down.' );
		};
		add_filter( 'pre_wp_mail', $throw, 1 );
		$result = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		remove_filter( 'pre_wp_mail', $throw, 1 );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$this->assertSame( [ 'level' ], $result['changed_keys'] );
		$this->assertFalse( has_filter( 'newspack_magic_link_client_hash_args', '__return_empty_array' ) );
	}

	/**
	 * The registration event is handled in a later request; run its handlers here.
	 *
	 * @param int $user_id The registered reader.
	 */
	private function handle_registration_event( $user_id ) {
		Data_Events::handle(
			'reader_registered',
			time(),
			[
				'user_id'  => $user_id,
				'email'    => 'new@example.com',
				'metadata' => [
					'registration_method' => Contact_Pull::REGISTRATION_METHOD,
					'integration_id'      => 'reader_mock',
				],
			],
			''
		);
	}

	public function test_second_create_for_the_same_email_proceeds_as_an_update() {
		$first  = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		$second = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'silver' ], [ 'create_if_missing' => true ] );

		$this->assertTrue( $first['created'] );
		$this->assertIsArray( $second );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $first['user_id'], $second['user_id'] );
		$this->assertCount( 1, $this->mails, 'Only the request that created the reader sends an email.' );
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
		$this->assertSame( [], $this->mails, 'Losing the race sends the reader nothing: the request that created the account does.' );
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
