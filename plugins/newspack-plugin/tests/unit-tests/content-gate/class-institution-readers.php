<?php
/**
 * Tests for Institution_Readers, the record of the readers each institution covers.
 *
 * @package Newspack\Tests\Content_Gate
 */

use Newspack\Institution;
use Newspack\Institution_Readers;
use Newspack\Reader_Activation;
use Newspack\Reader_Data;
use Newspack\Reader_Data_Trust;
use Newspack\Subscribers_Filters;

/**
 * A reader is on the record when the access check would let them in, as of the
 * last refresh.
 *
 * @group Access_Rules
 */
class Newspack_Test_Institution_Readers extends WP_UnitTestCase {

	/**
	 * Makes `plan` a reader data key the server manages, so a rule may rely on it.
	 *
	 * @var callable
	 */
	private $read_only_keys_filter;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		$this->read_only_keys_filter = fn( $keys ) => array_merge( $keys, [ 'plan' ] );
		add_filter( 'newspack_reader_data_read_only_keys', $this->read_only_keys_filter );
		Reader_Data_Trust::reset_cache();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		remove_filter( 'newspack_reader_data_read_only_keys', $this->read_only_keys_filter );
		remove_all_filters( 'newspack_institution_readers_batch_size' );
		Reader_Data_Trust::reset_cache();
		delete_transient( Institution::TRANSIENT_KEY );
		parent::tear_down();
	}

	/**
	 * Create a reader.
	 *
	 * @param string $email       Email address.
	 * @param bool   $is_verified Whether the address is verified.
	 *
	 * @return int User ID.
	 */
	private function create_reader( string $email, bool $is_verified = true ): int {
		$user_id = self::factory()->user->create(
			[
				'user_email' => $email,
				'role'       => 'subscriber',
			]
		);
		update_user_meta( $user_id, Reader_Activation::READER, true );
		if ( $is_verified ) {
			update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		}
		return $user_id;
	}

	/**
	 * Create an institution and refresh its record.
	 *
	 * @param array $rules The institution's rules.
	 *
	 * @return int Institution post ID.
	 */
	private function create_refreshed_institution( array $rules ): int {
		$institution_id = Institution::create( 'Example University', '', $rules );
		$this->refresh( $institution_id );
		return $institution_id;
	}

	/**
	 * Refresh an institution's record to the end.
	 *
	 * @param int $institution_id Institution post ID.
	 */
	private function refresh( int $institution_id ): void {
		Institution_Readers::queue( $institution_id );
		Institution_Readers::run();
	}

	/**
	 * The IDs of the readers the Readers list shows under the Institution filter.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return int[]
	 */
	private function listed_reader_ids( int $institution_id ): array {
		$query = new WP_User_Query( Subscribers_Filters::reader_query_args( [ 'institution' => [ $institution_id ] ] ) + [ 'fields' => 'ID' ] );
		return array_map( 'intval', $query->get_results() );
	}

	/**
	 * The email domain rule covers a verified address on the exact domain, and
	 * the record follows the reader at the next refresh.
	 */
	public function test_email_domain_rule_covers_verified_readers_on_the_exact_domain() {
		$verified_reader   = $this->create_reader( 'verified@example.edu' );
		$unverified_reader = $this->create_reader( 'unverified@example.edu', false );
		$this->create_reader( 'subdomain@mail.example.edu' );
		$this->create_reader( 'elsewhere@notexample.edu' );

		$institution_id = $this->create_refreshed_institution( [ 'email_domain' => 'example.edu' ] );

		$this->assertSame( 1, Institution_Readers::get_summary( $institution_id )['count'] );
		$this->assertSame( [ $verified_reader ], $this->listed_reader_ids( $institution_id ) );
		$this->assertSame( [ $institution_id ], Institution_Readers::get_institution_ids( $verified_reader ) );

		// One reader verifies and the other changes address: nothing moves until the refresh.
		update_user_meta( $unverified_reader, Reader_Activation::EMAIL_VERIFIED, true );
		wp_update_user(
			[
				'ID'         => $verified_reader,
				'user_email' => 'verified@elsewhere.org',
			]
		);
		$this->assertSame( [ $verified_reader ], $this->listed_reader_ids( $institution_id ) );

		$this->refresh( $institution_id );
		$this->assertSame( 1, Institution_Readers::get_summary( $institution_id )['count'] );
		$this->assertSame( [ $unverified_reader ], $this->listed_reader_ids( $institution_id ) );
	}

	/**
	 * The reader data rule covers a reader whose value the server wrote, and not
	 * one who holds the same value from anywhere else.
	 */
	public function test_reader_data_rule_covers_readers_with_a_server_written_value() {
		$premium_reader = $this->create_reader( 'premium@example.com' );
		Reader_Data::update_item( $premium_reader, 'plan', '"premium"' );
		$basic_reader = $this->create_reader( 'basic@example.com' );
		Reader_Data::update_item( $basic_reader, 'plan', '"basic"' );
		$self_declared_reader = $this->create_reader( 'self-declared@example.com' );
		update_user_meta( $self_declared_reader, Reader_Data::get_meta_key_name( 'plan' ), '"premium"' );

		$institution_id = $this->create_refreshed_institution( [ 'reader_data' => 'plan=premium' ] );

		$this->assertSame( 1, Institution_Readers::get_summary( $institution_id )['count'] );
		$this->assertSame( [ $premium_reader ], $this->listed_reader_ids( $institution_id ) );
	}

	/**
	 * A rule on a key the server can work out has no stored value to look for,
	 * so the refresh checks every user with a reader role, and only those.
	 */
	public function test_rule_on_a_derived_key_checks_readers_only() {
		$donor  = $this->create_reader( 'donor@example.com' );
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		Reader_Data::update_item( $donor, 'is_donor', 'true' );
		Reader_Data::update_item( $editor, 'is_donor', 'true' );

		$institution_id = $this->create_refreshed_institution( [ 'reader_data' => 'is_donor=true' ] );

		$this->assertSame( [ $institution_id ], Institution_Readers::get_institution_ids( $donor ) );
		$this->assertSame( [], Institution_Readers::get_institution_ids( $editor ) );
	}

	/**
	 * The count is the number of readers the Readers list shows, so a covered
	 * user who is not a reader is left out of both.
	 */
	public function test_count_leaves_out_users_the_readers_list_does_not_show() {
		$reader = $this->create_reader( 'reader@example.edu' );
		self::factory()->user->create(
			[
				'user_email' => 'editor@example.edu',
				'role'       => 'editor',
			]
		);

		$institution_id = $this->create_refreshed_institution( [ 'email_domain' => 'example.edu' ] );

		$this->assertSame( 1, Institution_Readers::get_summary( $institution_id )['count'] );
		$this->assertSame( [ $reader ], $this->listed_reader_ids( $institution_id ) );
	}

	/**
	 * IP rules match a visit, not a reader: an institution with only those has
	 * no reader count, and loses the one it had.
	 */
	public function test_institution_with_ip_rules_only_has_no_reader_count() {
		$reader         = $this->create_reader( 'reader@example.edu' );
		$institution_id = $this->create_refreshed_institution(
			[
				'email_domain' => 'example.edu',
				'ip_range'     => '10.0.0.0/8',
			]
		);
		$this->assertSame( 1, Institution_Readers::get_summary( $institution_id )['count'] );

		delete_post_meta( $institution_id, Institution::META_PREFIX . 'email_domain' );
		$this->refresh( $institution_id );

		$this->assertNull( Institution_Readers::get_summary( $institution_id ) );
		$this->assertSame( [], Institution_Readers::get_institution_ids( $reader ) );
	}

	/**
	 * A refresh that runs out of time keeps the last count on show and finishes
	 * on a later run.
	 */
	public function test_refresh_resumes_where_it_ran_out_of_time() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->create_reader( "reader-$i@example.edu" );
		}
		$institution_id = $this->create_refreshed_institution( [ 'email_domain' => 'example.edu' ] );
		$this->create_reader( 'reader-new@example.edu' );

		add_filter( 'newspack_institution_readers_batch_size', fn() => 2 );
		Institution_Readers::queue( $institution_id );
		$no_time_left = 0.000001;
		Institution_Readers::run( $no_time_left );

		$summary = Institution_Readers::get_summary( $institution_id );
		$this->assertTrue( $summary['is_refreshing'] );
		$this->assertSame( 5, $summary['count'], 'The last finished count stays on show during a refresh.' );
		$this->assertNotFalse( wp_next_scheduled( Institution_Readers::RUN_HOOK ), 'The next run is scheduled.' );

		$runs = 1;
		while ( Institution_Readers::get_summary( $institution_id )['is_refreshing'] && $runs < 10 ) {
			Institution_Readers::run( $no_time_left );
			++$runs;
		}
		$this->assertGreaterThan( 2, $runs, 'The refresh took several runs.' );
		$this->assertSame( 6, Institution_Readers::get_summary( $institution_id )['count'] );
	}

	/**
	 * A save that lands while a refresh is under way is not lost: the refresh
	 * starts over with the saved rules before it reports a count.
	 */
	public function test_save_during_a_refresh_is_counted_with_the_saved_rules() {
		$this->create_reader( 'first@example.edu' );
		$other_reader   = $this->create_reader( 'second@other.example' );
		$institution_id = Institution::create( 'Example University', '', [ 'email_domain' => 'example.edu' ] );
		Institution_Readers::queue( $institution_id );

		$saves_left = 1;
		add_filter(
			'newspack_institution_readers_batch_size',
			function ( $batch_size ) use ( $institution_id, &$saves_left ) {
				if ( $saves_left-- > 0 ) {
					update_post_meta( $institution_id, Institution::META_PREFIX . 'email_domain', 'other.example' );
					Institution_Readers::queue( $institution_id );
				}
				return $batch_size;
			}
		);
		Institution_Readers::run();

		$this->assertFalse( Institution_Readers::get_summary( $institution_id )['is_refreshing'] );
		$this->assertSame( [ $other_reader ], $this->listed_reader_ids( $institution_id ) );
	}

	/**
	 * The label names the rule that admits the reader: an address that is not
	 * confirmed does not pass the email domain rule, whatever its domain.
	 */
	public function test_covering_rule_is_the_one_that_admits_the_reader() {
		$confirmed_reader   = $this->create_reader( 'confirmed@example.edu' );
		$unconfirmed_reader = $this->create_reader( 'unconfirmed@example.edu', false );
		Reader_Data::update_item( $unconfirmed_reader, 'plan', '"premium"' );
		$institution_id = $this->create_refreshed_institution(
			[
				'email_domain' => 'example.edu',
				'reader_data'  => 'plan=premium',
			]
		);

		$this->assertSame( 'email_domain', Institution_Readers::get_covering_rule( $institution_id, $confirmed_reader ) );
		$this->assertSame( 'reader_data', Institution_Readers::get_covering_rule( $institution_id, $unconfirmed_reader ) );
	}

	/**
	 * Deleting an institution drops its record.
	 */
	public function test_deleted_institution_is_forgotten() {
		$reader         = $this->create_reader( 'reader@example.edu' );
		$institution_id = $this->create_refreshed_institution( [ 'email_domain' => 'example.edu' ] );
		$this->assertSame( [ $institution_id ], Institution_Readers::get_institution_ids( $reader ) );

		wp_delete_post( $institution_id, true );

		$this->assertSame( [], Institution_Readers::get_institution_ids( $reader ) );
	}

	/**
	 * The daily refresh queues every published institution.
	 */
	public function test_daily_refresh_picks_up_every_institution() {
		$this->create_reader( 'reader@example.edu' );
		$institution_id = Institution::create( 'Example University', '', [ 'email_domain' => 'example.edu' ] );
		delete_post_meta( $institution_id, Institution_Readers::QUEUE_META );
		$this->assertNull( Institution_Readers::get_summary( $institution_id )['count'] );

		do_action( Institution_Readers::DAILY_HOOK );
		Institution_Readers::run();

		$this->assertSame( 1, Institution_Readers::get_summary( $institution_id )['count'] );
	}

	/**
	 * The daily refresh restarts a queue that was left with no run scheduled.
	 */
	public function test_daily_refresh_restarts_a_queue_left_without_a_run() {
		$institution_id = Institution::create( 'Example University', '', [ 'email_domain' => 'example.edu' ] );
		Institution_Readers::queue( $institution_id );
		Institution_Readers::unschedule();

		do_action( Institution_Readers::DAILY_HOOK );

		$this->assertNotFalse( wp_next_scheduled( Institution_Readers::RUN_HOOK ) );
	}

	/**
	 * The list response carries the summary only for a user who may see the rules.
	 */
	public function test_list_response_carries_the_summary_for_users_who_may_see_the_rules() {
		$this->create_reader( 'reader@example.edu' );
		$this->create_refreshed_institution( [ 'email_domain' => 'example.edu' ] );
		Institution::register_meta();
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'GET', '/wp/v2/' . Institution::POST_TYPE );
		$request->set_param( 'context', 'edit' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$readers = rest_get_server()->dispatch( $request )->get_data()[0]['readers'];
		$this->assertSame( 1, $readers['count'] );
		$this->assertFalse( $readers['is_refreshing'] );
		$this->assertEqualsWithDelta( time(), $readers['counted_at'], 5 );

		// An editor reads the list for the block visibility panel, without the rules.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertNull( rest_get_server()->dispatch( $request )->get_data()[0]['readers'] );
	}
}
