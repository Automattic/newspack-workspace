<?php
/**
 * Tests for Institution_Usage, the count of pageviews each institution's IP ranges open.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Capabilities;
use Newspack\Content_Gate;
use Newspack\Content_Gate\IP_Access_Rule;
use Newspack\Institution;
use Newspack\Institution_Usage;
use Newspack\Metering;

/**
 * A pageview counts for an institution when its IP ranges are what opened the page.
 *
 * @group Access_Rules
 */
class Test_Institution_Usage extends \WP_UnitTestCase {

	use \Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;

	const CAMPUS_IP = '10.1.2.3';

	/**
	 * Whether WordPress reported a persistent object cache before the test.
	 *
	 * @var bool
	 */
	private $had_ext_object_cache;

	/**
	 * Create the table outside a test's transaction, which would make it temporary.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		Institution_Usage::maybe_create_table();
	}

	/**
	 * Count through the object cache, as a live site does.
	 */
	public function set_up() {
		parent::set_up();
		$this->had_ext_object_cache = (bool) wp_using_ext_object_cache( true );
		$this->reset_restriction_cache();
		$this->reset_recent();
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		wp_using_ext_object_cache( $this->had_ext_object_cache );
		unset( $_COOKIE[ IP_Access_Rule::COOKIE_NAME ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		remove_all_filters( 'newspack_visitor_ip' );
		wp_clear_scheduled_hook( Institution_Usage::FLUSH_HOOK );
		Institution::invalidate_cache();
		$this->reset_restriction_cache();
		$this->reset_recent();
		parent::tear_down();
	}

	/**
	 * Drop the counts read earlier in this process.
	 */
	private function reset_recent() {
		$recent = new \ReflectionProperty( Institution_Usage::class, 'recent' );
		$recent->setAccessible( true );
		$recent->setValue( null, null );
	}

	/**
	 * Create a post behind a gate that opens for the given access rule groups.
	 *
	 * @param array $access_rules Groups of access rules.
	 * @param array $settings     Gate settings to add.
	 *
	 * @return int Post ID.
	 */
	private function create_gated_post( array $access_rules, array $settings = [] ): int {
		$post_id = self::factory()->post->create();
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Paid access' ] );
		Content_Gate::update_gate_settings(
			$gate_id,
			array_replace_recursive(
				[
					'status'        => 'publish',
					'content_rules' => [
						[
							'slug'  => 'post_types',
							'value' => [ 'post' ],
						],
					],
					'custom_access' => [
						'active'       => true,
						'access_rules' => $access_rules,
					],
				],
				$settings
			)
		);
		$this->reset_restriction_cache();
		return $post_id;
	}

	/**
	 * An access rule group that asks for one of the institutions.
	 *
	 * @param int ...$institution_ids Institution post IDs.
	 *
	 * @return array
	 */
	private function institution_group( int ...$institution_ids ): array {
		return [
			[
				'slug'  => 'institution',
				'value' => $institution_ids,
			],
		];
	}

	/**
	 * View a page from an address and count the pageviews. Going to the page
	 * empties the object cache, so what an earlier call left there is gone.
	 *
	 * @param int|string $page       Post ID or URL.
	 * @param string     $ip         The visitor's address.
	 * @param bool       $has_cookie Whether the visitor carries the institutional access cookie.
	 * @param int        $times      How many times they view it.
	 */
	private function view( $page, string $ip = self::CAMPUS_IP, bool $has_cookie = true, int $times = 1 ) {
		unset( $_COOKIE[ IP_Access_Rule::COOKIE_NAME ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		if ( $has_cookie ) {
			$_COOKIE[ IP_Access_Rule::COOKIE_NAME ] = '1'; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		}
		remove_all_filters( 'newspack_visitor_ip' );
		add_filter( 'newspack_visitor_ip', fn() => $ip );
		$this->go_to( is_int( $page ) ? get_permalink( $page ) : $page );
		// The mark a page request leaves, without running what other code hooks to it.
		$GLOBALS['wp_actions']['template_redirect'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		for ( $i = 0; $i < $times; $i++ ) {
			Institution_Usage::count_pageview();
		}
	}

	/**
	 * The pageviews the list shows for an institution once the counters are stored.
	 *
	 * @param int $institution_id Institution post ID.
	 *
	 * @return int|null
	 */
	private function get_stored_pageviews( int $institution_id ): ?int {
		Institution_Usage::flush();
		$this->reset_recent();
		return Institution_Usage::get_summary( $institution_id )['pageviews'] ?? null;
	}

	/**
	 * Store a count for a day.
	 *
	 * @param int    $institution_id Institution post ID.
	 * @param string $offset         The day, relative to today.
	 * @param int    $pageviews      The count.
	 */
	private function store( int $institution_id, string $offset, int $pageviews ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Institution_Usage::get_table_name(),
			[
				'institution_id' => $institution_id,
				'day'            => current_datetime()->modify( $offset )->format( 'Y-m-d' ),
				'pageviews'      => $pageviews,
			]
		);
		$this->reset_recent();
	}

	/**
	 * Only a view the IP ranges open counts.
	 */
	public function test_counts_views_the_ip_ranges_open() {
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$gated   = $this->create_gated_post( [ $this->institution_group( $library ) ] );

		$this->view( $gated );
		$this->assertSame( 1, $this->get_stored_pageviews( $library ) );
		$this->view( add_query_arg( 'preview', 'true', get_permalink( $gated ) ) );
		$this->assertSame( 2, $this->get_stored_pageviews( $library ), 'Anyone can open a published post with the preview argument.' );

		$this->view( $gated, '203.0.113.9' );
		$this->view( $gated, self::CAMPUS_IP, false );
		$this->assertSame( 2, $this->get_stored_pageviews( $library ), 'An address outside the ranges, or a visitor who was not checked, opens nothing.' );

		$page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->view( $page );
		$this->assertSame( 2, $this->get_stored_pageviews( $library ), 'A page no gate covers is open to everyone.' );
	}

	/**
	 * A view that another rule opens does not show that the IP ranges work.
	 */
	public function test_does_not_count_views_another_rule_opens() {
		$library = Institution::create(
			'Library',
			'',
			[
				'ip_range'     => '10.0.0.0/8',
				'email_domain' => 'library.test',
			]
		);
		$gated   = $this->create_gated_post( [ $this->institution_group( $library ) ] );
		$member  = self::factory()->user->create( [ 'user_email' => 'member@library.test' ] );
		update_user_meta( $member, \Newspack\Reader_Activation::EMAIL_VERIFIED, true );
		$visitor = self::factory()->user->create( [ 'user_email' => 'visitor@elsewhere.test' ] );

		wp_set_current_user( $member );
		$this->view( $gated, self::CAMPUS_IP, false );
		$this->assertSame( 0, $this->get_stored_pageviews( $library ) );

		wp_set_current_user( $visitor );
		$this->view( $gated, self::CAMPUS_IP, false );
		$this->assertSame( 1, $this->get_stored_pageviews( $library ), 'A signed-in reader the IP ranges let in counts.' );
	}

	/**
	 * With overlapping ranges, only an institution the gate lets in is credited.
	 */
	public function test_credits_the_institutions_that_open_the_page() {
		$library  = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$school   = Institution::create( 'School', '', [ 'ip_range' => '10.1.0.0/16' ] );
		$not_used = Institution::create( 'Not on the gate', '', [ 'ip_range' => '10.1.2.0/24' ] );
		$gated    = $this->create_gated_post( [ $this->institution_group( $library, $school ) ] );

		$this->view( $gated );

		$this->assertSame( 1, $this->get_stored_pageviews( $library ) );
		$this->assertSame( 1, $this->get_stored_pageviews( $school ) );
		$this->assertSame( 0, $this->get_stored_pageviews( $not_used ) );
	}

	/**
	 * Pageviews reach the database in batches, and one that lands while a batch
	 * is being stored is kept for the next.
	 */
	public function test_flush_keeps_a_view_that_lands_while_it_stores() {
		$library  = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$gated    = $this->create_gated_post( [ $this->institution_group( $library ) ] );
		$inserts  = 0;
		$on_store = function ( $query ) use ( &$inserts ) {
			if ( str_starts_with( $query, 'INSERT INTO `' . Institution_Usage::get_table_name() ) && 1 === ++$inserts ) {
				Institution_Usage::count_pageview();
			}
			return $query;
		};

		add_filter( 'query', $on_store );
		$this->view( $gated, self::CAMPUS_IP, true, 2 );
		$this->assertSame( 0, $inserts, 'A pageview does not write to the table.' );
		$this->assertNotFalse( wp_next_scheduled( Institution_Usage::FLUSH_HOOK ) );

		$this->assertSame( 2, $this->get_stored_pageviews( $library ) );
		$this->assertSame( 3, $this->get_stored_pageviews( $library ) );
		$this->assertSame( 3, $this->get_stored_pageviews( $library ), 'A stored view is not stored again.' );
		$this->assertSame( 2, $inserts );
		remove_filter( 'query', $on_store );
	}

	/**
	 * Without a persistent object cache, a view goes straight to the table.
	 */
	public function test_stores_at_once_without_a_persistent_object_cache() {
		wp_using_ext_object_cache( false );
		$yesterday = time() - DAY_IN_SECONDS;
		update_option(
			Institution_Usage::STATE_OPTION,
			[
				'started_at' => $yesterday,
				'updated_at' => $yesterday,
			]
		);
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->view( $this->create_gated_post( [ $this->institution_group( $library ) ] ) );

		$summary = Institution_Usage::get_summary( $library );
		$this->assertSame( 1, $summary['pageviews'] );
		$this->assertGreaterThan( $yesterday, $summary['updated_at'], 'The list says the number is current.' );
	}

	/**
	 * A view belongs to the day it is at the site. At any hour, one of the two
	 * timezones is on another date than UTC.
	 *
	 * @param string $timezone The site's timezone.
	 *
	 * @testWith ["Pacific/Kiritimati"]
	 *           ["Pacific/Pago_Pago"]
	 */
	public function test_counts_by_day_in_the_site_timezone( string $timezone ) {
		global $wpdb;
		update_option( 'timezone_string', $timezone );
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->view( $this->create_gated_post( [ $this->institution_group( $library ) ] ) );
		Institution_Usage::flush();

		$day = $wpdb->get_var( $wpdb->prepare( 'SELECT day FROM %i WHERE institution_id = %d', Institution_Usage::get_table_name(), $library ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( ( new \DateTime( 'now', new \DateTimeZone( $timezone ) ) )->format( 'Y-m-d' ), $day );
	}

	/**
	 * A page counts only when it is shown, and shown because of the IP ranges.
	 */
	public function test_does_not_count_pages_the_ip_ranges_do_not_open() {
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$gated   = $this->create_gated_post( [ $this->institution_group( $library ) ] );

		add_filter( 'newspack_content_gate_restrict_post', '__return_false' );
		$this->view( $gated );
		remove_filter( 'newspack_content_gate_restrict_post', '__return_false' );
		$this->assertSame( 0, $this->get_stored_pageviews( $library ), 'What a gift link does.' );

		wp_update_post(
			[
				'ID'            => $gated,
				'post_password' => 'secret',
			]
		);
		$this->view( $gated );
		$this->assertSame( 0, $this->get_stored_pageviews( $library ), 'A visitor who sees the password form does not see the post.' );
		wp_update_post(
			[
				'ID'            => $gated,
				'post_password' => '',
			]
		);

		update_option( 'wp_page_for_privacy_policy', $gated );
		$this->view( $gated );
		$this->assertSame( 0, $this->get_stored_pageviews( $library ), 'The privacy policy is never gated.' );
	}

	/**
	 * On a metered gate the IP ranges let the reader in before the meter, and
	 * counting that does not use up a metered view.
	 */
	public function test_counts_on_a_metered_gate_without_spending_a_view() {
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$gated   = $this->create_gated_post(
			[ $this->institution_group( $library ) ],
			[
				'custom_access' => [
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
						'scope'   => 'gate',
					],
				],
			]
		);
		$reader  = self::factory()->user->create();
		wp_set_current_user( $reader );
		// Other tests remove the meter from this hook.
		add_filter( 'newspack_content_gate_restrict_post', [ Metering::class, 'restrict_post' ], 10, 2 );

		$this->view( $gated );

		$this->assertSame( 1, $this->get_stored_pageviews( $library ) );
		$this->assertSame( [], preg_grep( '/^' . Metering::METERING_META_KEY . '/', array_keys( get_user_meta( $reader ) ) ) );
	}

	/**
	 * A gated post type archive counts like a gated post.
	 */
	public function test_counts_views_of_a_gated_archive() {
		$support = fn( $post_types ) => [ ...$post_types, 'issue' ];
		register_post_type(
			'issue',
			[
				'public'      => true,
				'has_archive' => true,
			]
		);
		add_filter( 'newspack_content_gate_supported_archive_post_types', $support );
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->create_gated_post(
			[ $this->institution_group( $library ) ],
			[
				'archive_rules' => [
					[
						'slug'  => 'post_type_archives',
						'value' => [ 'issue' ],
					],
				],
			]
		);

		$this->view( home_url( '/?post_type=issue' ) );
		$count = $this->get_stored_pageviews( $library );
		remove_filter( 'newspack_content_gate_supported_archive_post_types', $support );
		unregister_post_type( 'issue' );

		$this->assertSame( 1, $count );
	}

	/**
	 * A table lost after it was created is created again.
	 */
	public function test_recovers_from_a_lost_table() {
		global $wpdb;
		wp_using_ext_object_cache( false );
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$gated   = $this->create_gated_post( [ $this->institution_group( $library ) ] );
		// The underscores are escaped where the query looks for the table.
		$renamed = fn( $query ) => preg_replace( '/institution(\W*_pageviews)(?!_version)/', 'missing$1', $query );

		add_filter( 'query', $renamed );
		$this->view( $gated );
		remove_filter( 'query', $renamed );
		$this->assertFalse( get_option( Institution_Usage::TABLE_VERSION_OPTION ) );

		$this->view( $gated );
		$this->assertSame( 1, Institution_Usage::get_summary( $library )['pageviews'] );
	}

	/**
	 * The list covers 30 days. The flush keeps this month and the 13 before it.
	 */
	public function test_covers_30_days_and_keeps_13_months() {
		global $wpdb;
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->store( $library, 'today', 1 );
		$this->store( $library, '-29 days', 10 );
		$this->store( $library, '-30 days', 100 );
		$this->store( $library, 'first day of -13 months', 1000 );
		$this->store( $library, 'last day of -14 months', 10000 );

		$this->assertSame( 11, $this->get_stored_pageviews( $library ) );
		$this->assertSame( '1111', $wpdb->get_var( $wpdb->prepare( 'SELECT SUM( pageviews ) FROM %i WHERE institution_id = %d', Institution_Usage::get_table_name(), $library ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The CSV has a row for each institution with usage to report and a column
	 * for each month since counting started, up to 13 before this one.
	 */
	public function test_csv_lists_months_by_institution() {
		$library = Institution::create( '=Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		Institution::create( 'By domain only', '', [ 'email_domain' => 'school.test' ] );
		$this->store( $library, 'first day of this month', 5 );
		$this->store( $library, 'first day of last month', 7 );
		// The first flush sets the start, so a count can come from the month before it.
		$state = [
			'started_at' => time(),
			'updated_at' => time(),
		];
		update_option( Institution_Usage::STATE_OPTION, $state );

		$months = [ current_datetime()->modify( 'first day of last month' )->format( 'Y-m' ), current_datetime()->format( 'Y-m' ) ];
		$this->assertSame(
			[
				[ 'Institution ID', 'Institution', ...$months ],
				// The quote keeps a spreadsheet from reading the name as a formula.
				[ $library, "'=Library", 7, 5 ],
			],
			Institution_Usage::get_csv_rows()
		);

		update_option( Institution_Usage::STATE_OPTION, [ 'started_at' => strtotime( '-3 years' ) ] + $state );
		$this->assertCount( 2 + 14, Institution_Usage::get_csv_rows()[0] );
	}

	/**
	 * An institution whose IP ranges were removed keeps its place in the list and
	 * the CSV while its counts are kept. The list offers the CSV because of it.
	 */
	public function test_reports_stored_counts_after_the_ip_ranges_are_removed() {
		$library = Institution::create( 'Library', '', [ 'email_domain' => 'library.test' ] );
		$this->assertNull( Institution_Usage::get_summary( $library ) );

		$this->store( $library, '-60 days', 5 );

		$this->assertSame( 0, Institution_Usage::get_summary( $library )['pageviews'] );
		$this->assertSame( $library, Institution_Usage::get_csv_rows()[1][0] );
	}

	/**
	 * The CSV and the list's numbers are for staff with the Access Control capability.
	 */
	public function test_usage_needs_the_access_control_capability() {
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		// Editors can read the collection, not a single institution.
		$request = new \WP_REST_Request( 'GET', '/wp/v2/' . Institution::POST_TYPE );
		$request->set_param( 'context', 'edit' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertTrue( current_user_can( Capabilities::MANAGE_ACCESS_CONTROL ) );
		$this->assertSame( 0, rest_do_request( $request )->get_data()[0]['ip_usage']['pageviews'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$institution = rest_do_request( $request )->get_data()[0];
		$this->assertSame( $library, $institution['id'] );
		$this->assertNull( $institution['ip_usage'] );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Institution_Usage::DOWNLOAD_ACTION );
		$this->expectException( \WPDieException::class );
		$this->expectExceptionMessage( 'You are not allowed to download this file.' );
		Institution_Usage::download_csv();
	}

	/**
	 * Deleting an institution deletes its counts.
	 */
	public function test_deleting_an_institution_drops_its_counts() {
		global $wpdb;
		$library = Institution::create( 'Library', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->store( $library, 'today', 5 );

		wp_delete_post( $library, true );

		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE institution_id = %d', Institution_Usage::get_table_name(), $library ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
