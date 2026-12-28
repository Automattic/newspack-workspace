<?php
/**
 * Tests creating a reader from the Customer field of the subscription screen.
 *
 * @package Newspack\Tests
 */

use Newspack\Reader_Activation;
use Newspack\Subscription_Reader_Creation;

require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Tests for Subscription_Reader_Creation.
 *
 * @group subscription_reader_creation
 */
class Newspack_Test_Subscription_Reader_Creation extends WP_UnitTestCase {
	/**
	 * Register the route, and sign in a staff member who can edit subscriptions but
	 * can't create WordPress users.
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();

		global $wp_rest_server;
		$wp_rest_server = null;
		add_action( 'rest_api_init', [ Subscription_Reader_Creation::class, 'register_rest_route' ] );
		rest_get_server();

		$staff = self::factory()->user->create_and_get( [ 'role' => 'subscriber' ] );
		$staff->add_cap( Subscription_Reader_Creation::CAPABILITY );
		wp_set_current_user( $staff->ID );
	}

	/**
	 * Drop the REST server, so the next test file starts without this route.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Send the endpoint a request to create a reader, as the current user.
	 *
	 * @param array $params Request parameters.
	 */
	private function request_reader( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . Subscription_Reader_Creation::ROUTE );
		$request->set_body_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The account is a reader like any other, named as staff typed it, and it gets the
	 * Verification email. Staff need only the capability that opens the subscription
	 * screen, not the one for creating WordPress users, and stay signed in as themselves.
	 */
	public function test_staff_without_create_users_create_a_reader_who_gets_the_verification_email() {
		$staff_id = get_current_user_id();
		$this->assertFalse( current_user_can( 'create_users' ) );

		$response = $this->request_reader(
			[
				'email'      => 'new-reader@example.test',
				'first_name' => 'Mary Ann',
				'last_name'  => 'Smith',
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$reader = get_user_by( 'email', 'new-reader@example.test' );
		$this->assertInstanceOf( WP_User::class, $reader );
		$this->assertTrue( Reader_Activation::is_user_reader( $reader ) );
		// Without WooCommerce, as here, a reader gets the site's default role; with it, the customer role.
		$this->assertSame( [ get_option( 'default_role' ) ], array_values( $reader->roles ), 'The new account gets the role any reader gets, and no other.' );
		$this->assertSame( 'Mary Ann', $reader->first_name, 'A first name of two words is not split.' );
		$this->assertSame( 'Smith', $reader->last_name );
		$this->assertSame( Subscription_Reader_Creation::REGISTRATION_METHOD, get_user_meta( $reader->ID, Reader_Activation::REGISTRATION_METHOD, true ) );

		$data = $response->get_data();
		$this->assertSame( $reader->ID, $data['id'] );
		$this->assertStringContainsString( 'Mary Ann Smith', $data['text'] );
		$this->assertStringContainsString( 'new-reader@example.test', $data['text'] );
		$this->assertTrue( $data['email_sent'] );

		$sent_email = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotFalse( $sent_email, 'The reader is told about the account.' );
		$this->assertSame( 'new-reader@example.test', $sent_email->to[0][0] );
		$this->assertSame( $staff_id, get_current_user_id() );
	}

	/**
	 * A name is optional.
	 */
	public function test_creates_a_reader_from_an_email_alone() {
		$response = $this->request_reader( [ 'email' => 'nameless@example.test' ] );

		$reader = get_user_by( 'email', 'nameless@example.test' );
		$this->assertInstanceOf( WP_User::class, $reader );
		$this->assertSame( $reader->ID, $response->get_data()['id'] );
	}

	/**
	 * A role that can't edit subscriptions creates nobody.
	 */
	public function test_role_that_cannot_edit_subscriptions_is_refused() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$response = $this->request_reader( [ 'email' => 'refused@example.test' ] );

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( get_user_by( 'email', 'refused@example.test' ) );
	}

	/**
	 * Without Audience Management there is no reader account to create.
	 */
	public function test_refused_when_audience_management_is_off() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$response = $this->request_reader( [ 'email' => 'refused@example.test' ] );

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( get_user_by( 'email', 'refused@example.test' ) );
	}

	/**
	 * An address that already has an account is refused, and nothing reaches its owner:
	 * registering it again would otherwise email a passwordless reader a sign-in link.
	 */
	public function test_existing_email_is_refused_and_left_alone() {
		$existing_id = self::factory()->user->create(
			[
				'user_email' => 'existing@example.test',
				'first_name' => 'Original',
			]
		);
		update_user_meta( $existing_id, Reader_Activation::READER, true );
		update_user_meta( $existing_id, Reader_Activation::WITHOUT_PASSWORD, true );
		$users_before = count_users()['total_users'];

		$response = $this->request_reader(
			[
				'email'      => 'Existing@Example.test',
				'first_name' => 'Changed',
			]
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'newspack_subscription_reader_exists', $response->get_data()['code'] );
		$this->assertStringContainsString( 'Customer field', $response->get_data()['message'] );
		$this->assertSame( $users_before, count_users()['total_users'] );
		$this->assertSame( 'Original', get_userdata( $existing_id )->first_name );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * A malformed address is refused, not repaired into a different address that
	 * would get the account and the email.
	 */
	public function test_malformed_email_is_refused_not_repaired() {
		$users_before = count_users()['total_users'];

		$response = $this->request_reader( [ 'email' => 'reader(comment)@example.test' ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'newspack_subscription_reader_invalid_email', $response->get_data()['code'] );
		$this->assertSame( $users_before, count_users()['total_users'] );
	}
}
