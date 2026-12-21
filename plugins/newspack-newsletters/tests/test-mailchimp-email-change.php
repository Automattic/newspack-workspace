<?php
/**
 * Tests a Mailchimp email change when the new email already has a member.
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Subscription_Lists;

/**
 * A reader's email changes to an address that already has a member in the
 * audience, as when an admin gives the reader the email of an empty account.
 * Mailchimp refuses to rename one member onto another member's address, so
 * the reader's member merges into the existing one, and only one member
 * stays live.
 */
class Newsletters_Mailchimp_Email_Change_Test extends WP_UnitTestCase {

	const OLD_EMAIL = 'reader-old@example.test';
	const NEW_EMAIL = 'reader-new@example.test';

	/**
	 * Audience members by email.
	 *
	 * @var array[]
	 */
	private static $members = [];

	/**
	 * Requests sent to the API, as [ method, endpoint, args ].
	 *
	 * @var array[]
	 */
	private static $requests = [];

	/**
	 * Set up the ESP and the audience.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		\Newspack_Newsletters::set_service_provider( 'mailchimp' );
		update_option( 'newspack_mailchimp_api_key', 'test-us1' );
		Subscription_Lists::get_or_create_remote_list(
			[
				'id'    => 'audience1',
				'title' => 'Audience 1',
			]
		);
	}

	/**
	 * Clean up.
	 */
	public static function tear_down_after_class() {
		global $wpdb;
		delete_option( 'newspack_mailchimp_api_key' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->posts WHERE post_type = %s", Subscription_Lists::CPT ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		parent::tear_down_after_class();
	}

	/**
	 * Route the mock API to the recorder.
	 */
	public function set_up() {
		parent::set_up();
		self::$members  = [];
		self::$requests = [];
		// The provider skips a contact it already added in this request; every test is a fresh request.
		$contacts_added_property = new ReflectionProperty( Newspack_Newsletters_Mailchimp::class, 'contacts_added' );
		$contacts_added_property->setAccessible( true );
		$contacts_added_property->setValue( null, [] );
		foreach ( [ 'get', 'put', 'post', 'patch', 'delete' ] as $method ) {
			add_filter( "mailchimp_mock_$method", [ __CLASS__, "mock_$method" ], 10, 3 );
		}
	}

	/**
	 * Remove the mock routes.
	 */
	public function tear_down() {
		foreach ( [ 'get', 'put', 'post', 'patch', 'delete' ] as $method ) {
			remove_filter( "mailchimp_mock_$method", [ __CLASS__, "mock_$method" ] );
		}
		parent::tear_down();
	}

	/**
	 * Add a member to the mock audience.
	 *
	 * @param string $email     Email.
	 * @param string $status    Status in the audience.
	 * @param array  $interests    Interest IDs to whether the member has them.
	 * @param array  $merge_fields Merge field values by tag.
	 */
	private static function add_member( $email, $status, $interests = [], $merge_fields = [] ) {
		self::$members[ $email ] = [
			'id'            => md5( $email ),
			'contact_id'    => md5( $email ),
			'email_address' => $email,
			'full_name'     => '',
			'list_id'       => 'audience1',
			'status'        => $status,
			'interests'     => $interests,
			'tags'          => [],
			'merge_fields'  => $merge_fields,
		];
	}

	/**
	 * The requests sent with a method, optionally to one member.
	 *
	 * @param string      $method HTTP method.
	 * @param string|null $email  The member's email.
	 *
	 * @return array[] Each request's args.
	 */
	private static function requests( $method, $email = null ) {
		$matching = array_filter(
			self::$requests,
			fn( $request ) => $method === $request[0]
				&& ( null === $email || 'lists/audience1/members/' . md5( $email ) === $request[1] )
		);
		return array_values( array_column( $matching, 2 ) );
	}

	/**
	 * Change the reader's email to NEW_EMAIL.
	 *
	 * @param string $old_email The reader's email.
	 *
	 * @return array|WP_Error The upsert result.
	 */
	private static function change_email( $old_email = self::OLD_EMAIL ) {
		return Newspack_Newsletters_Contacts::upsert(
			[
				'email' => self::NEW_EMAIL,
				'name'  => 'Reader Old',
			],
			[ 'audience1' ],
			'Email_Change',
			[ 'email' => $old_email ]
		);
	}

	public static function mock_get( $response, $endpoint, $args = [] ) { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::$requests[] = [ 'GET', $endpoint, $args ];
		if ( preg_match( '/merge-fields/', $endpoint ) ) {
			return [
				'merge_fields' => [
					[
						'tag'  => 'FNAME',
						'name' => 'First Name',
					],
				],
			];
		}
		if ( 'search-members' === $endpoint ) {
			$found = isset( self::$members[ $args['query'] ] ) ? [ self::$members[ $args['query'] ] ] : [];
			// As observed live, an address with a plus sign comes back only in the full-text results.
			if ( false !== strpos( $args['query'], '+' ) ) {
				return [
					'exact_matches' => [ 'members' => [] ],
					'full_search'   => [ 'members' => $found ],
				];
			}
			return [ 'exact_matches' => [ 'members' => $found ] ];
		}
		foreach ( self::$members as $member ) {
			if ( 'lists/audience1/members/' . $member['id'] === $endpoint ) {
				return $member;
			}
		}
		return [
			'status' => 404,
			'title'  => 'Resource Not Found',
		];
	}

	public static function mock_put( $response, $endpoint, $args = [] ) { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::$requests[] = [ 'PUT', $endpoint, $args ];
		return [
			'status'  => $args['status'] ?? 'subscribed',
			'list_id' => 'audience1',
		];
	}

	public static function mock_post( $response, $endpoint, $args = [] ) { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::$requests[] = [ 'POST', $endpoint, $args ];
		return [ 'status' => 200 ];
	}

	public static function mock_patch( $response, $endpoint, $args = [] ) { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::$requests[] = [ 'PATCH', $endpoint, $args ];
		foreach ( self::$members as &$member ) {
			if ( 'lists/audience1/members/' . $member['id'] === $endpoint ) {
				$member = array_merge( $member, $args );
			}
		}
		return [ 'status' => $args['status'] ];
	}

	public static function mock_delete( $response, $endpoint, $args = [] ) { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::$requests[] = [ 'DELETE', $endpoint, $args ];
		foreach ( self::$members as $member ) {
			if ( 'lists/audience1/members/' . $member['id'] === $endpoint && in_array( $member['status'], [ 'pending', 'cleaned', 'archived' ], true ) ) {
				return [
					'status' => 405,
					'title'  => 'Method Not Allowed',
					'detail' => 'This list member cannot be removed.',
				];
			}
		}
		return true; // As the client answers a 204.
	}

	/**
	 * A subscribed reader merges into the new email's member instead of being
	 * renamed onto it. Their groups and stored fields carry over, the name this
	 * change sends wins over the stored one, and their old member is archived.
	 * Group 9876543210 is all digits, as Mailchimp interest IDs can be, so its
	 * key decodes to an integer and must survive the merge unchanged.
	 */
	public function test_subscribed_reader_merges_into_the_existing_member() {
		self::add_member(
			self::OLD_EMAIL,
			'subscribed',
			[
				'9876543210' => true,
				'group-b'    => false,
			],
			[
				'FNAME' => 'Stored',
				'CITY'  => 'Stored city',
				'LNAME' => '',
			]
		);
		self::add_member(
			self::NEW_EMAIL,
			'transactional',
			[
				'9876543210' => false,
				'group-b'    => false,
			],
			[ 'FNAME' => 'Empty' ]
		);

		$this->assertNotWPError( self::change_email() );

		$this->assertEmpty( self::requests( 'PUT', self::OLD_EMAIL ), 'The old member is not renamed onto the new email.' );
		$merged = self::requests( 'PUT', self::NEW_EMAIL );
		$this->assertCount( 1, $merged );
		$this->assertSame( 'subscribed', $merged[0]['status'] );
		$this->assertSame(
			[
				'9876543210' => true,
				'group-b'    => false,
			],
			$merged[0]['interests']
		);
		$sent_merge_fields = Newspack_Newsletters_Mailchimp_Api::mock_merge_fields();
		$this->assertSame( $sent_merge_fields['FNAME'], $merged[0]['merge_fields']['FNAME'], 'The name this change sends wins over the stored one.' );
		$this->assertSame( 'Stored city', $merged[0]['merge_fields']['CITY'] );
		$this->assertCount( 1, self::requests( 'DELETE', self::OLD_EMAIL ), 'The old member is archived.' );
	}

	/**
	 * An opt-in given on either email survives the merge: the new email's
	 * subscribed status and groups stay, though the reader had neither.
	 */
	public function test_an_opt_in_on_the_new_email_survives_the_merge() {
		self::add_member(
			self::OLD_EMAIL,
			'transactional',
			[
				'9876543210' => true,
				'group-b'    => false,
			]
		);
		self::add_member(
			self::NEW_EMAIL,
			'subscribed',
			[
				'9876543210' => false,
				'group-b'    => true,
			]
		);

		$this->assertNotWPError( self::change_email() );

		$merged = self::requests( 'PUT', self::NEW_EMAIL );
		$this->assertCount( 1, $merged );
		$this->assertSame( 'subscribed', $merged[0]['status'] );
		$this->assertSame(
			[
				'9876543210' => true,
				'group-b'    => true,
			],
			$merged[0]['interests']
		);
	}

	/**
	 * The new email's own choice holds through the merge where the reader's
	 * status is weaker. Mailchimp resubscribes an unsubscribed member only
	 * through double opt-in, so a subscribed reader becomes pending there, and
	 * a pending opt-in survives a reader who never opted in. An unsubscribed
	 * reader stays unsubscribed: an email change is not a resubscribe.
	 *
	 * @dataProvider data_merged_statuses
	 *
	 * @param string $reader_status     The reader's status.
	 * @param string $new_member_status The status of the member at the new email.
	 * @param string $expected_status   The merged member's status.
	 */
	public function test_the_new_emails_choice_holds_through_the_merge( $reader_status, $new_member_status, $expected_status ) {
		self::add_member( self::OLD_EMAIL, $reader_status );
		self::add_member( self::NEW_EMAIL, $new_member_status );

		$this->assertNotWPError( self::change_email() );

		$merged = self::requests( 'PUT', self::NEW_EMAIL );
		$this->assertCount( 1, $merged );
		$this->assertSame( $expected_status, $merged[0]['status'] );
	}

	/**
	 * Reader and new-email statuses, and the status the merged member gets.
	 *
	 * @return array[]
	 */
	public function data_merged_statuses() {
		return [
			'subscribed reader, unsubscribed email'    => [ 'subscribed', 'unsubscribed', 'pending' ],
			'transactional reader, unsubscribed email' => [ 'transactional', 'unsubscribed', 'unsubscribed' ],
			'transactional reader, pending email'      => [ 'transactional', 'pending', 'pending' ],
			'subscribed reader, pending email'         => [ 'subscribed', 'pending', 'subscribed' ],
			'unsubscribed reader, transactional email' => [ 'unsubscribed', 'transactional', 'unsubscribed' ],
			'unsubscribed reader, unsubscribed email'  => [ 'unsubscribed', 'unsubscribed', 'unsubscribed' ],
		];
	}

	/**
	 * A pending member left behind would subscribe the old address if the reader
	 * later clicked its confirmation email. Mailchimp refuses to archive a
	 * pending member, so it is unsubscribed first.
	 */
	public function test_a_pending_readers_old_member_is_archived() {
		self::add_member( self::OLD_EMAIL, 'pending' );
		self::add_member( self::NEW_EMAIL, 'transactional' );

		$this->assertNotWPError( self::change_email() );

		$this->assertSame( 'pending', self::requests( 'PUT', self::NEW_EMAIL )[0]['status'], 'The opt-in moves to the new email.' );
		$this->assertSame( [ [ 'status' => 'unsubscribed' ] ], self::requests( 'PATCH', self::OLD_EMAIL ) );
		$this->assertCount( 1, self::requests( 'DELETE', self::OLD_EMAIL ) );
	}

	/**
	 * A bounced or archived status describes the old address. The new one starts
	 * as a contact without an opt-in, and the old member, which Mailchimp
	 * refuses to archive again, is left as it is.
	 *
	 * @testWith ["cleaned"]
	 *           ["archived"]
	 *
	 * @param string $old_status The status of the reader's old member.
	 */
	public function test_an_undeliverable_status_stays_with_the_old_email( $old_status ) {
		self::add_member( self::OLD_EMAIL, $old_status );

		$this->assertNotWPError( self::change_email() );

		$this->assertSame( 'transactional', self::requests( 'PUT', self::NEW_EMAIL )[0]['status'] );
		$this->assertEmpty( self::requests( 'DELETE' ) );
	}

	/**
	 * Mailchimp's search can leave an address with a plus sign out of its exact
	 * matches, so the reader's member is found among the full-text results.
	 */
	public function test_a_plus_address_reader_merges_too() {
		$old_email = 'reader+old@example.test';
		self::add_member( $old_email, 'subscribed', [ '9876543210' => true ] );
		self::add_member( self::NEW_EMAIL, 'transactional' );

		$this->assertNotWPError( self::change_email( $old_email ) );

		$merged = self::requests( 'PUT', self::NEW_EMAIL );
		$this->assertCount( 1, $merged );
		$this->assertSame( [ '9876543210' => true ], $merged[0]['interests'] );
		$this->assertCount( 1, self::requests( 'DELETE', $old_email ), 'The old member is archived.' );
	}

	/**
	 * With no member on the new email, a subscribed reader's member is renamed
	 * in place, so Mailchimp keeps its history and nothing is archived.
	 */
	public function test_subscribed_reader_is_renamed_when_the_new_email_is_free() {
		self::add_member( self::OLD_EMAIL, 'subscribed' );

		$this->assertNotWPError( self::change_email() );

		$renamed = self::requests( 'PUT', self::OLD_EMAIL );
		$this->assertCount( 1, $renamed );
		$this->assertSame( self::NEW_EMAIL, $renamed[0]['email_address'] );
		$this->assertEmpty( self::requests( 'PUT', self::NEW_EMAIL ) );
		$this->assertEmpty( self::requests( 'DELETE' ) );
	}
}
