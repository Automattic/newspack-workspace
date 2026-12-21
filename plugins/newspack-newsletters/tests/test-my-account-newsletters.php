<?php
/**
 * Class Test My Account Newsletters
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Admin\Settings_REST;
use Newspack\Newsletters\Subscription_List;
use Newspack\Newsletters\Subscription_List_Sections;
use Newspack\Newsletters\Subscription_Lists;

require_once __DIR__ . '/mocks/class-newspack-newsletters-test-esp.php';

/**
 * The redesigned Newsletters page in My Account: one button per list, and the
 * image, frequency and section shown for each list.
 */
class My_Account_Newsletters_Test extends WP_UnitTestCase {
	/**
	 * The reader's email address.
	 *
	 * @var string
	 */
	private $email;

	/**
	 * Lists keyed by a short name, as Subscription_List objects.
	 *
	 * @var Subscription_List[]
	 */
	private $lists = [];

	/**
	 * Register the test provider, three active lists and an inactive one, and a verified reader.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_newsletters_registered_providers', [ 'Newspack_Newsletters_Test_ESP', 'register' ] );
		\Newspack_Newsletters::set_service_provider( 'test_esp' );
		Newspack_Newsletters_Test_ESP::$update_calls    = [];
		Newspack_Newsletters_Test_ESP::$after_next_read     = null;
		Newspack_Newsletters_Test_ESP::$fail_after_removals      = null;
		Newspack_Newsletters_Test_ESP::$empty_read_after_failure = false;
		Newspack_Newsletters_Test_ESP::$read_error               = null;

		foreach ( [ 'morning', 'evening', 'recap', 'archive' ] as $name ) {
			$list = Subscription_Lists::get_or_create_remote_list(
				[
					'id'    => $name . '-list',
					'title' => ucfirst( $name ),
				]
			);
			$list->update( [ 'active' => 'archive' !== $name ] );
			$this->lists[ $name ] = $list;
		}
		Newspack_Newsletters_Subscription::reset_lists_config_cache();

		$user_id     = self::factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader@example.test',
			]
		);
		$this->email = 'reader@example.test';
		wp_set_current_user( $user_id );
		add_filter( 'newspack_newsletters_is_email_verified', '__return_true' );
	}

	/**
	 * Remove the provider, filters and submitted fields.
	 */
	public function tear_down() {
		remove_filter( 'newspack_newsletters_registered_providers', [ 'Newspack_Newsletters_Test_ESP', 'register' ] );
		remove_filter( 'newspack_newsletters_is_email_verified', '__return_true' );
		remove_all_filters( 'newspack_newsletters_manage_newsletters_available_lists' );
		$_POST = [];
		delete_option( 'newspack_newsletters_service_provider' );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_INTRO_OPTION );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION );
		delete_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION );
		unset( $_GET[ Newspack_Newsletters_Subscription::CONFIRM_UNSUBSCRIBE ] );
		Newspack_Newsletters::memoize_service_provider();
		parent::tear_down();
	}

	/**
	 * Public ID of a list by short name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	private function id( $name ) {
		return $this->lists[ $name ]->get_public_id();
	}

	/**
	 * The reader's lists, sorted.
	 *
	 * @return string[]
	 */
	private function reader_lists() {
		$lists = Newspack_Newsletters_Subscription::get_contact_lists( $this->email );
		sort( $lists );
		return $lists;
	}

	/**
	 * Signing up for one list adds only that list and reports it as new.
	 */
	public function test_signing_up_for_one_list_keeps_the_other_lists() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'evening' ), 'subscribe' );

		$this->assertTrue( $result['subscribed'] );
		$this->assertSame( [ $this->id( 'evening' ) ], $result['lists_to_add'] );
		$this->assertStringContainsString( 'Evening', $result['message'] );
		$this->assertSame( [ $this->id( 'evening' ), $this->id( 'morning' ) ], $this->reader_lists() );
	}

	/**
	 * Unsubscribing from one list removes only that list, including lists the page does not show.
	 */
	public function test_unsubscribing_from_one_list_keeps_lists_the_page_hides() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'evening' ), $this->id( 'recap' ) ] );
		$recap = $this->id( 'recap' );
		add_filter(
			'newspack_newsletters_manage_newsletters_available_lists',
			function ( $lists ) use ( $recap ) {
				unset( $lists[ $recap ] );
				return $lists;
			}
		);

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'morning' ), 'unsubscribe' );

		$this->assertFalse( $result['subscribed'] );
		$this->assertSame( [], $result['lists_to_add'] );
		$this->assertSame( [ $this->id( 'evening' ), $this->id( 'recap' ) ], $this->reader_lists() );
	}

	/**
	 * A sign-up that lands from another tab while this click is in flight survives it,
	 * because each click sends the ESP only its own list.
	 */
	public function test_concurrent_sign_up_is_not_undone_by_another_click() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		$email   = $this->email;
		$evening = $this->id( 'evening' );
		$morning = $this->id( 'morning' );
		Newspack_Newsletters_Test_ESP::$after_next_read = function () use ( $email, $morning, $evening ) {
			Newspack_Newsletters_Test_ESP::set_contact( $email, [ $morning, $evening ] );
		};

		Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'subscribe' );

		$this->assertSame( [ $this->id( 'evening' ), $this->id( 'morning' ), $this->id( 'recap' ) ], $this->reader_lists() );
	}

	/**
	 * A reader who is already a contact is held to the same sign-up gate as a first
	 * sign-up, which is where restricted lists are refused.
	 */
	public function test_existing_contact_sign_up_is_held_to_the_sign_up_gate() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		add_filter( 'newspack_newsletters_subscribe_lists', '__return_empty_array' );

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'subscribe' );
		remove_filter( 'newspack_newsletters_subscribe_lists', '__return_empty_array' );

		$this->assertWPError( $result );
		$this->assertSame( [], Newspack_Newsletters_Test_ESP::$update_calls );
		$this->assertSame( [ $this->id( 'morning' ) ], $this->reader_lists() );
	}

	/**
	 * An unsubscribe from a list the ESP does not report for the reader is refused rather
	 * than confirmed, because a failed read looks the same, and nothing is written.
	 */
	public function test_unsubscribe_the_esp_cannot_confirm_is_refused() {
		$subscribe_calls = 0;
		add_action(
			'newspack_newsletters_contact_subscribed',
			function () use ( &$subscribe_calls ) {
				++$subscribe_calls;
			}
		);

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'evening' ), 'unsubscribe' );

		$this->assertWPError( $result );
		$this->assertSame( 0, $subscribe_calls );
		$this->assertSame( [], Newspack_Newsletters_Test_ESP::$update_calls );
		$this->assertArrayNotHasKey( $this->email, get_option( Newspack_Newsletters_Test_ESP::CONTACTS_OPTION, [] ) );
	}

	/**
	 * Unsubscribing from a list the reader already left, while the ESP reports their
	 * other lists, is confirmed without a write, so a repeated post doesn't read as a failure.
	 */
	public function test_repeated_unsubscribe_is_confirmed_without_a_write() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'evening' ), 'unsubscribe' );

		$this->assertNotWPError( $result );
		$this->assertFalse( $result['subscribed'] );
		$this->assertSame( [], Newspack_Newsletters_Test_ESP::$update_calls );
	}

	/**
	 * Requests the page could not have made are refused.
	 *
	 * @return array[]
	 */
	public function refused_request_provider() {
		return [
			'inactive list'                  => [ 'archive', 'subscribe' ],
			'list hidden by the page filter' => [ 'recap', 'subscribe' ],
			'unknown list'                   => [ null, 'subscribe' ],
			'unknown action'                 => [ 'morning', 'toggle' ],
		];
	}

	/**
	 * A list the reader is not offered, or an unknown action, is refused without an ESP call.
	 *
	 * @dataProvider refused_request_provider
	 *
	 * @param string|null $name   Short list name, or null for an unknown ID.
	 * @param string      $action Requested action.
	 */
	public function test_request_the_page_could_not_make_is_refused( $name, $action ) {
		$recap = $this->id( 'recap' );
		add_filter(
			'newspack_newsletters_manage_newsletters_available_lists',
			function ( $lists ) use ( $recap ) {
				unset( $lists[ $recap ] );
				return $lists;
			}
		);

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $name ? $this->id( $name ) : 'no-such-list', $action );

		$this->assertWPError( $result );
		$this->assertSame( [], $this->reader_lists() );
		$this->assertSame( [], Newspack_Newsletters_Test_ESP::$update_calls );
	}

	/**
	 * A reader on no list yet is signed up through Contacts::subscribe(), which fires
	 * the hook the Data Events listener and the sign-up list filter rely on.
	 */
	public function test_first_sign_up_goes_through_contact_subscribe() {
		$subscribed_lists = null;
		add_action(
			'newspack_newsletters_contact_subscribed',
			function ( $provider, $contact, $lists ) use ( &$subscribed_lists ) {
				$subscribed_lists = $lists;
			},
			10,
			3
		);

		Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'subscribe' );

		$this->assertSame( [ $this->id( 'recap' ) ], $subscribed_lists );
		$this->assertSame( [ $this->id( 'recap' ) ], $this->reader_lists() );
	}

	/**
	 * A contact the ESP has only on lists this site doesn't offer is signed up through
	 * Contacts::subscribe(), so their first newsletter here fires the sign-up hook.
	 */
	public function test_contact_on_no_site_list_signs_up_through_contact_subscribe() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ 'esp-only-list' ] );
		$subscribed_lists = null;
		add_action(
			'newspack_newsletters_contact_subscribed',
			function ( $provider, $contact, $lists ) use ( &$subscribed_lists ) {
				$subscribed_lists = $lists;
			},
			10,
			3
		);

		Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'subscribe' );

		$this->assertSame( [ $this->id( 'recap' ) ], $subscribed_lists );
	}

	/**
	 * Without JavaScript, a sign-up posted from a list's button redirects with the new
	 * list in the query string, which the page reads to report the sign-up activity.
	 */
	public function test_signup_posted_without_javascript_redirects_with_the_new_list() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		$_POST = [
			Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ),
			Newspack_Newsletters_Subscription::LIST_ID_FIELD => $this->id( 'evening' ),
			Newspack_Newsletters_Subscription::LIST_ACTION_FIELD => 'subscribe',
			'_wp_http_referer' => '/my-account/newsletters/',
		];
		$intercept = function ( $location ) {
			$interrupt           = new Newspack_Newsletters_Subscribe_Block_Redirect_Interrupt();
			$interrupt->location = $location;
			throw $interrupt; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		};
		add_filter( 'wp_redirect', $intercept );

		$location = '';
		try {
			Newspack_Newsletters_Subscription::process_subscription_update();
		} catch ( Newspack_Newsletters_Subscribe_Block_Redirect_Interrupt $interrupt ) {
			$location = $interrupt->location;
		}
		remove_filter( 'wp_redirect', $intercept );

		$this->assertStringContainsString( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE . '_subscribed=' . $this->id( 'evening' ), $location );
		$this->assertSame( [ $this->id( 'evening' ), $this->id( 'morning' ) ], $this->reader_lists() );
	}

	/**
	 * Without JavaScript, every update redirects to the Newsletters page, whatever the
	 * referer, and keeps its notice for that page load: a request's own notices are
	 * gone once it redirects, and a page left on the POST would post again on reload.
	 */
	public function test_update_posted_without_javascript_redirects_to_the_page_with_its_notice() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		$notice_key = Newspack_Newsletters_Subscription::NOTICE_TRANSIENT_PREFIX . get_current_user_id();

		$location = $this->post_without_javascript(
			[
				Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ),
				Newspack_Newsletters_Subscription::LIST_ID_FIELD => $this->id( 'morning' ),
				Newspack_Newsletters_Subscription::LIST_ACTION_FIELD => 'unsubscribe',
				'_wp_http_referer' => '/my-account/edit-account/',
			]
		);

		$this->assertSame( home_url(), $location, 'Without WooCommerce or newspack-plugin, the Newsletters page URL falls back to the home page.' );
		$this->assertSame(
			[
				'message' => "You've unsubscribed from Morning.",
				'type'    => 'success',
			],
			get_transient( $notice_key )
		);

		Newspack_Newsletters_Subscription::show_update_notice();
		$this->assertFalse( get_transient( $notice_key ), 'The notice shows once.' );
	}

	/**
	 * The page script falls back to a regular form post when its own request fails,
	 * most often on an expired nonce. That post redirects too, so reloading the page
	 * it lands on can't post the form again.
	 */
	public function test_refused_post_without_javascript_redirects_with_its_error() {
		$location = $this->post_without_javascript(
			[
				Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => 'expired',
				Newspack_Newsletters_Subscription::LIST_ID_FIELD       => $this->id( 'morning' ),
				Newspack_Newsletters_Subscription::LIST_ACTION_FIELD   => 'subscribe',
			]
		);

		$this->assertSame( home_url(), $location );
		$this->assertSame( 'error', get_transient( Newspack_Newsletters_Subscription::NOTICE_TRANSIENT_PREFIX . get_current_user_id() )['type'] );
	}

	/**
	 * Post a single-list change asking for JSON, as the page script does, and return
	 * the decoded response.
	 *
	 * @param array $post Posted fields.
	 * @return array|null
	 */
	private function post_for_json( array $post ) {
		$_POST = $post + [ Newspack_Newsletters_Subscription::RESPONSE_FIELD => 'json' ];
		add_filter( 'wp_doing_ajax', '__return_true' );
		$die_handler = function () {
			return function () {
				throw new WPAjaxDieContinueException( '' );
			};
		};
		add_filter( 'wp_die_ajax_handler', $die_handler );
		ob_start();
		try {
			Newspack_Newsletters_Subscription::process_subscription_update();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}
		$output = ob_get_clean();
		remove_filter( 'wp_die_ajax_handler', $die_handler );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		return json_decode( $output, true );
	}

	/**
	 * A change asking for JSON gets the new state back instead of a redirect, and a bad
	 * nonce gets an error the script can show.
	 */
	public function test_json_request_returns_the_new_state_and_checks_the_nonce() {
		$fields = [
			Newspack_Newsletters_Subscription::LIST_ID_FIELD     => $this->id( 'evening' ),
			Newspack_Newsletters_Subscription::LIST_ACTION_FIELD => 'subscribe',
		];

		$refused = $this->post_for_json( $fields + [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => 'invalid' ] );
		$this->assertFalse( $refused['success'] );
		$this->assertSame( 'Your session has expired. Reload the page and try again.', $refused['data']['message'] );
		$this->assertSame( [], $this->reader_lists() );

		$accepted = $this->post_for_json( $fields + [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ) ] );
		$this->assertTrue( $accepted['success'] );
		$this->assertTrue( $accepted['data']['subscribed'] );
		$this->assertSame( [ $this->id( 'evening' ) ], $accepted['data']['lists_to_add'] );
		$this->assertSame( [ $this->id( 'evening' ) ], $this->reader_lists() );
	}

	/**
	 * A change the server refuses comes back as a failure the script won't apply, for a
	 * list the page doesn't offer and for a reader who isn't verified, with no ESP write.
	 */
	public function test_json_request_reports_refusals_as_failures() {
		$nonce = [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ) ];

		$unknown_list = $this->post_for_json(
			$nonce + [
				Newspack_Newsletters_Subscription::LIST_ID_FIELD     => 'no-such-list',
				Newspack_Newsletters_Subscription::LIST_ACTION_FIELD => 'subscribe',
			]
		);
		remove_filter( 'newspack_newsletters_is_email_verified', '__return_true' );
		add_filter( 'newspack_newsletters_is_email_verified', '__return_false' );
		$unverified = $this->post_for_json(
			$nonce + [
				Newspack_Newsletters_Subscription::LIST_ID_FIELD     => $this->id( 'evening' ),
				Newspack_Newsletters_Subscription::LIST_ACTION_FIELD => 'subscribe',
			]
		);
		remove_filter( 'newspack_newsletters_is_email_verified', '__return_false' );

		$this->assertFalse( $unknown_list['success'] );
		$this->assertNotEmpty( $unknown_list['data']['message'] );
		$this->assertFalse( $unverified['success'] );
		$this->assertSame( [], $this->reader_lists() );
		$this->assertSame( [], Newspack_Newsletters_Test_ESP::$update_calls );
	}

	/**
	 * "Unsubscribe from all" removes every list the page shows in a single ESP update,
	 * and keeps lists the page doesn't show.
	 */
	public function test_unsubscribe_from_all_removes_shown_lists_in_one_update() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'evening' ), $this->id( 'recap' ) ] );
		$recap = $this->id( 'recap' );
		add_filter(
			'newspack_newsletters_manage_newsletters_available_lists',
			function ( $lists ) use ( $recap ) {
				unset( $lists[ $recap ] );
				return $lists;
			}
		);

		$result = Newspack_Newsletters_Subscription::unsubscribe_reader_from_all( $this->email );

		$this->assertNotWPError( $result );
		$this->assertSame( [ $this->id( 'morning' ), $this->id( 'evening' ) ], $result['removed'] );
		$this->assertCount( 1, Newspack_Newsletters_Test_ESP::$update_calls );
		$this->assertSame( [ $this->id( 'recap' ) ], $this->reader_lists() );
	}

	/**
	 * When the ESP fails partway, the error reports only the lists it actually dropped,
	 * read back from the ESP, so the page flips just those rows.
	 */
	public function test_unsubscribe_from_all_reports_only_lists_removed_before_a_failure() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'evening' ), $this->id( 'recap' ) ] );
		Newspack_Newsletters_Test_ESP::$fail_after_removals = 1;

		$result = Newspack_Newsletters_Subscription::unsubscribe_reader_from_all( $this->email );

		$this->assertWPError( $result );
		$this->assertSame( [ $this->id( 'morning' ) ], $result->get_error_data()['removed'] );
		$this->assertSame( [ $this->id( 'evening' ), $this->id( 'recap' ) ], $this->reader_lists() );
	}

	/**
	 * A failed batch reports the lists the ESP did drop as a successful update, so the
	 * `newsletter_updated` Data Event, which skips failed updates, still carries them.
	 */
	public function test_unsubscribe_from_all_reports_lists_removed_before_a_failure_as_an_update() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'evening' ) ] );
		Newspack_Newsletters_Test_ESP::$fail_after_removals = 1;
		$successful_updates = [];
		$record_update      = function ( $provider, $email, $lists_added, $lists_removed, $result ) use ( &$successful_updates ) {
			if ( true === $result ) {
				$successful_updates[] = [ $lists_added, $lists_removed ];
			}
		};
		add_action( 'newspack_newsletters_update_contact_lists', $record_update, 10, 5 );

		Newspack_Newsletters_Subscription::unsubscribe_reader_from_all( $this->email );
		remove_action( 'newspack_newsletters_update_contact_lists', $record_update, 10 );

		$this->assertSame( [ [ [], [ $this->id( 'morning' ) ] ] ], $successful_updates );
	}

	/**
	 * When the read after a failed update also fails, no list is reported as removed,
	 * so the page doesn't show the reader as off lists they may still be on.
	 */
	public function test_unsubscribe_from_all_claims_nothing_when_the_follow_up_read_fails() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'evening' ) ] );
		Newspack_Newsletters_Test_ESP::$fail_after_removals      = 1;
		Newspack_Newsletters_Test_ESP::$empty_read_after_failure = true;

		$result = Newspack_Newsletters_Subscription::unsubscribe_reader_from_all( $this->email );

		$this->assertWPError( $result );
		$this->assertSame( [], $result->get_error_data()['removed'] );
		$this->assertSame( 'Sorry, an error has occurred. Please try again later or contact us for support.', $result->get_error_message() );
		$this->assertSame( [ $this->id( 'evening' ) ], $this->reader_lists() );
	}

	/**
	 * With nothing to leave, "Unsubscribe from all" writes nothing and says so.
	 */
	public function test_unsubscribe_from_all_with_no_lists_writes_nothing() {
		$result = Newspack_Newsletters_Subscription::unsubscribe_reader_from_all( $this->email );

		$this->assertWPError( $result );
		$this->assertSame( [], Newspack_Newsletters_Test_ESP::$update_calls );
	}

	/**
	 * The page's JSON request for "Unsubscribe from all" checks the nonce and returns
	 * the lists left, so the script can flip every row to "Sign up".
	 */
	public function test_unsubscribe_from_all_json_request_needs_a_valid_nonce_and_returns_the_lists_left() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'evening' ) ] );
		$fields = [ Newspack_Newsletters_Subscription::UNSUBSCRIBE_ALL => '1' ];

		$refused  = $this->post_for_json( $fields + [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => 'invalid' ] );
		$accepted = $this->post_for_json( $fields + [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ) ] );

		$this->assertFalse( $refused['success'] );
		$this->assertTrue( $accepted['success'] );
		$this->assertSame( [ $this->id( 'morning' ), $this->id( 'evening' ) ], $accepted['data']['removed'] );
		$this->assertSame( [], $this->reader_lists() );
	}

	/**
	 * Image, frequency and section are saved on the list and exposed in its configuration.
	 */
	public function test_display_fields_are_saved_and_exposed() {
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$list     = $this->lists['morning'];
		$section  = Subscription_List_Sections::create_section( 'Top stories' );

		$this->assertTrue(
			$list->update(
				[
					'image_id'   => $image_id,
					'frequency'  => ' Daily ',
					'section_id' => $section['id'],
				]
			)
		);

		$config = Newspack_Newsletters_Subscription::get_lists_config()[ $list->get_public_id() ];
		$this->assertSame( $image_id, $config['image_id'] );
		$this->assertNotEmpty( $config['image_url'] );
		$this->assertSame( 'Daily', $config['frequency'] );
		$this->assertSame( $section['id'], $config['section_id'] );
	}

	/**
	 * Empty values remove the image, frequency and section.
	 */
	public function test_empty_display_fields_clear_the_values() {
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$list     = $this->lists['morning'];
		$section  = Subscription_List_Sections::create_section( 'Top stories' );
		$list->update(
			[
				'image_id'   => $image_id,
				'frequency'  => 'Daily',
				'section_id' => $section['id'],
			]
		);

		$list->update(
			[
				'image_id'   => 0,
				'frequency'  => '',
				'section_id' => 0,
			]
		);

		$this->assertSame( 0, $list->get_image_id() );
		$this->assertSame( '', $list->get_frequency() );
		$this->assertSame( 0, $list->get_section_id() );
		$this->assertSame( '', get_post_meta( $list->get_id(), Subscription_List::FREQUENCY_META, true ) );
	}

	/**
	 * An attachment that is not an image is refused as a list image.
	 */
	public function test_non_image_attachment_is_refused_as_list_image() {
		$file_id = self::factory()->attachment->create(
			[
				'post_mime_type' => 'application/pdf',
				'file'           => 'brochure.pdf',
			]
		);

		$result = $this->lists['morning']->update( [ 'image_id' => $file_id ] );

		$this->assertWPError( $result );
		$this->assertSame( 0, $this->lists['morning']->get_image_id() );
	}

	/**
	 * The list endpoint saves the display fields for an ESP list and rejects a non-image.
	 */
	public function test_list_endpoint_saves_display_fields_and_rejects_non_images() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$list    = $this->lists['evening'];
		$section = Subscription_List_Sections::create_section( 'Technology' );

		$request = new WP_REST_Request( 'PATCH', '/newspack-newsletters/v1/lists/' . $list->get_id() );
		$request->set_body_params(
			[
				'frequency'  => 'Weekly',
				'section_id' => $section['id'],
			]
		);
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Weekly', $response->get_data()['frequency'] );
		$this->assertSame( $section['id'], $response->get_data()['section_id'] );
		$this->assertSame( 'Technology', ( new Subscription_List( $list->get_id() ) )->get_section() );

		$request = new WP_REST_Request( 'PATCH', '/newspack-newsletters/v1/lists/' . $list->get_id() );
		$request->set_body_params( [ 'section_id' => $section['id'] + 1000 ] );
		$this->assertSame( 400, rest_do_request( $request )->get_status(), 'A section that does not exist is refused.' );
		$this->assertSame( $section['id'], ( new Subscription_List( $list->get_id() ) )->get_section_id() );

		$file_id = self::factory()->attachment->create(
			[
				'post_mime_type' => 'application/pdf',
				'file'           => 'brochure.pdf',
			]
		);
		$request = new WP_REST_Request( 'PATCH', '/newspack-newsletters/v1/lists/' . $list->get_id() );
		$request->set_body_params( [ 'image_id' => $file_id ] );

		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}

	/**
	 * Lists without a section come first, then the sections in the order the
	 * publisher set, each with its description. A list in a section that no longer
	 * exists joins the lists without a section.
	 */
	public function test_lists_are_grouped_by_section_in_section_order() {
		$food       = Subscription_List_Sections::create_section( 'Food', 'Recipes and reviews.' );
		$technology = Subscription_List_Sections::create_section( 'Technology' );
		Subscription_List_Sections::reorder_sections( [ $technology['id'], $food['id'] ] );

		$groups = Newspack_Newsletters_Subscription::group_lists_by_section(
			[
				'a' => [ 'section_id' => $food['id'] ],
				'b' => [ 'section_id' => 0 ],
				'c' => [ 'section_id' => $technology['id'] ],
				'd' => [ 'section_id' => $technology['id'] ],
				'e' => [],
				'f' => [ 'section_id' => $food['id'] + 1000 ],
			]
		);

		$this->assertSame(
			[
				[ '', '', [ 'b', 'e', 'f' ] ],
				[ 'Technology', '', [ 'c', 'd' ] ],
				[ 'Food', 'Recipes and reviews.', [ 'a' ] ],
			],
			array_map(
				function ( $group ) {
					return [ $group['title'], $group['description'], array_keys( $group['lists'] ) ];
				},
				$groups
			)
		);
	}

	/**
	 * The page follows the section order and the list order, and shows each
	 * section's description under its heading.
	 */
	public function test_page_follows_section_and_list_order_with_descriptions() {
		$weekly = Subscription_List_Sections::create_section( 'Weekly reads', 'Long reads for the weekend.' );
		$daily  = Subscription_List_Sections::create_section( 'Daily briefings' );
		$this->lists['recap']->update( [ 'section_id' => $weekly['id'] ] );
		$this->lists['morning']->update( [ 'section_id' => $daily['id'] ] );
		$this->lists['evening']->update( [ 'section_id' => $daily['id'] ] );
		Subscription_List_Sections::reorder_sections( [ $daily['id'], $weekly['id'] ] );
		Subscription_List_Sections::reorder_lists( [ $this->lists['evening']->get_id(), $this->lists['morning']->get_id() ] );

		$html = $this->render_page();

		$positions = array_map(
			function ( $needle ) use ( $html ) {
				return strpos( $html, $needle );
			},
			[ '>Daily briefings</h2>', 'Sign up for Evening', 'Sign up for Morning', '>Weekly reads</h2>', 'Long reads for the weekend.', 'Sign up for Recap' ]
		);
		$this->assertNotContains( false, $positions );
		$sorted = $positions;
		sort( $sorted );
		$this->assertSame( $sorted, $positions, 'Sections and lists render in the order the publisher set.' );
		$this->assertMatchesRegularExpression( '/<section class="newspack-newsletters__manage-section" aria-labelledby="(newspack-newsletters-section-\d+)" aria-describedby="\1-description">/', $html );
		$this->assertSame( 1, substr_count( $html, 'newspack-newsletters__manage-section-description' ), 'Only a section with a description gets one.' );
	}

	/**
	 * A section's name and description print escaped once on the page.
	 */
	public function test_page_escapes_section_text_once() {
		$section = Subscription_List_Sections::create_section( 'News & Views \\ x', 'Q&A "quoted" C:\\path <3' );
		$this->lists['recap']->update( [ 'section_id' => $section['id'] ] );

		$html = $this->render_page();

		$this->assertStringContainsString( '>News &amp; Views \\ x</h2>', $html );
		$this->assertStringContainsString( '>Q&amp;A &quot;quoted&quot; C:\\path &lt;3</p>', $html );
	}

	/**
	 * Render the Newsletters page for the current reader.
	 *
	 * @return string
	 */
	private function render_page() {
		ob_start();
		Newspack_Newsletters_Subscription::endpoint_content();
		return ob_get_clean();
	}

	/**
	 * When the ESP can't say which lists the reader is on, the page says so instead
	 * of showing every list with Sign up, as if the reader were on none.
	 */
	public function test_failed_contact_read_shows_an_error_instead_of_the_lists() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		Newspack_Newsletters_Test_ESP::$read_error = new WP_Error( 'test_esp_read_failed', 'The ESP is down.' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION, 'Our newsletters' );

		$html = $this->render_page();

		$this->assertStringContainsString( '>Our newsletters</h2>', $html, 'The page keeps its title above the error.' );
		$this->assertStringContainsString( 'We couldn&#039;t load your newsletters.', $html );
		$this->assertStringNotContainsString( 'newspack-newsletters__manage-list-form', $html );
	}

	/**
	 * The page shows the publisher's title and intro, a heading per section, and one
	 * button per list whose accessible name includes the list name.
	 */
	public function test_page_renders_title_sections_and_named_buttons() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION, 'Get the best of <i>us</i>' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_INTRO_OPTION, 'Short and useful.' );
		$monthly = Subscription_List_Sections::create_section( 'Monthly reads' );
		$this->lists['recap']->update( [ 'section_id' => $monthly['id'] ] );

		$html = $this->render_page();

		$this->assertStringContainsString( '>Get the best of us</h2>', $html );
		$this->assertStringContainsString( 'Short and useful.', $html );
		$this->assertStringContainsString( '>Monthly reads</h2>', $html );
		$this->assertStringContainsString( 'aria-label="Unsubscribe from Morning"', $html );
		$this->assertStringContainsString( 'aria-label="Sign up for Evening"', $html );
		$this->assertStringNotContainsString( 'Archive', $html );
	}

	/**
	 * Without a title, intro or sections, the page is a plain list with no header or
	 * section headings.
	 */
	public function test_page_without_title_or_sections_has_no_headings() {
		$html = $this->render_page();

		$this->assertStringNotContainsString( 'newspack-newsletters__manage-header', $html );
		$this->assertStringNotContainsString( 'id="newspack-newsletters-section-', $html );
		$this->assertSame( 3, substr_count( $html, 'newspack-newsletters__manage-list-form' ) );
	}

	/**
	 * A list's category shows above its name, escaped, and a list without one gets
	 * no caption.
	 */
	public function test_list_category_shows_above_the_name() {
		$this->lists['morning']->update( [ 'category' => 'Local & state' ] );

		$html = $this->render_page();

		$this->assertMatchesRegularExpression( '#<p class="newspack-newsletters__manage-list-category newspack-ui__font--2xs">Local &amp; state</p>\s*<p class="newspack-newsletters__manage-list-heading">\s*<span class="newspack-newsletters__manage-list-title">Morning</span>#', $html );
		$this->assertSame( 1, substr_count( $html, 'newspack-newsletters__manage-list-category' ) );
	}

	/**
	 * "Unsubscribe from all" shows only to a reader on at least one list; without
	 * JavaScript its link leads to a confirmation step on the page.
	 */
	public function test_unsubscribe_from_all_shows_only_when_subscribed() {
		$not_subscribed = $this->render_page();
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		$subscribed = $this->render_page();
		$_GET[ Newspack_Newsletters_Subscription::UNSUBSCRIBE_ALL ] = '1';
		$confirming = $this->render_page();
		unset( $_GET[ Newspack_Newsletters_Subscription::UNSUBSCRIBE_ALL ] );

		$this->assertMatchesRegularExpression( '/newspack-newsletters__manage-unsubscribe-all"[^>]* hidden>/', $not_subscribed );
		$this->assertDoesNotMatchRegularExpression( '/newspack-newsletters__manage-unsubscribe-all"[^>]* hidden>/', $subscribed );
		$this->assertStringContainsString( 'newspack-newsletters__manage-unsubscribe-all-button', $subscribed );
		$this->assertStringContainsString( 'newspack-newsletters__manage-unsubscribe-all-confirm', $confirming );
	}

	/**
	 * When some lists have an image, a list without one gets a placeholder in its
	 * place; when none do, no placeholder is drawn.
	 */
	public function test_list_without_image_gets_placeholder_only_beside_images() {
		$without_images = $this->render_page();
		$image_id       = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->lists['morning']->update( [ 'image_id' => $image_id ] );
		$with_an_image = $this->render_page();
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION, 'grid' );
		$grid_with_an_image = $this->render_page();

		$this->assertStringNotContainsString( 'manage-list-image--placeholder', $without_images );
		$this->assertSame( 2, substr_count( $grid_with_an_image, 'manage-list-image--placeholder' ) );
		$this->assertSame( 2, substr_count( $with_an_image, 'manage-list-image--placeholder' ) );
	}

	/**
	 * A list's placeholder shows the first letter of its name, beside other lists'
	 * images, in both layouts.
	 */
	public function test_placeholder_shows_the_first_letter_of_the_list_name() {
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->lists['morning']->update( [ 'image_id' => $image_id ] );
		$this->lists['evening']->update( [ 'title' => 'Écoute: music in the valley' ] );

		$list = $this->render_page();
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION, 'grid' );
		$grid = $this->render_page();

		foreach ( [ $list, $grid ] as $html ) {
			$this->assertStringContainsString( 'manage-list-image--placeholder" aria-hidden="true">É</span>', $html );
			$this->assertStringContainsString( 'manage-list-image--placeholder" aria-hidden="true">R</span>', $html );
		}
	}

	/**
	 * The page is a list unless the publisher picks the grid, and the grid asks for a
	 * larger image than the list's thumbnail.
	 */
	public function test_layout_defaults_to_list_and_grid_uses_a_larger_image() {
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->lists['morning']->update( [ 'image_id' => $image_id ] );

		$this->assertSame( 'list', Newspack_Newsletters_Subscription::get_my_account_layout() );
		$list = $this->render_page();
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION, 'grid' );
		$grid = $this->render_page();

		$this->assertStringContainsString( 'newspack-newsletters__manage-lists--list', $list );
		$this->assertStringNotContainsString( 'newspack-newsletters__manage-lists--grid', $list );
		$this->assertMatchesRegularExpression( '/<img width="150" height="150" src="[^"]+-150x150\.jpg"/', $list );
		$this->assertStringContainsString( 'newspack-newsletters__manage-lists--grid', $grid );
		$this->assertMatchesRegularExpression( '/<img width="300" height="225" src="[^"]+-300x225\.jpg"/', $grid );
	}

	/**
	 * Only "grid" is stored as the grid; anything else saves as the list.
	 */
	public function test_layout_is_sanitized_to_list_or_grid() {
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION, 'grid' );
		$this->assertSame( 'grid', get_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION ) );

		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION, 'masonry' );
		$this->assertSame( 'list', get_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION ) );
		$this->assertSame( 'list', Newspack_Newsletters_Subscription::sanitize_my_account_layout( [ 'grid' ] ) );
	}

	/**
	 * The placeholder character is the name's first letter or digit, with its
	 * accents, whatever the script; one character, never initials.
	 *
	 * @dataProvider list_initial_cases
	 *
	 * @param string $name     List name.
	 * @param string $expected Placeholder character.
	 */
	public function test_list_initial( $name, $expected ) {
		$this->assertSame( $expected, Newspack_Newsletters_Subscription::get_list_initial( $name ) );
	}

	/**
	 * Names and the character their placeholder shows.
	 *
	 * @return array[]
	 */
	public function list_initial_cases() {
		return [
			'plain name'          => [ 'The Morning Briefing', 'T' ],
			'leading space'       => [ '  daily digest', 'd' ],
			'precomposed accent'  => [ 'Écoute', 'É' ],
			'combining accent'    => [ "E\u{0301}coute", "E\u{0301}" ],
			'leading punctuation' => [ '“Quoted” Weekly', 'Q' ],
			'leading digit'       => [ '5 Things', '5' ],
			'non-Latin script'    => [ 'Новости', 'Н' ],
			'CJK'                 => [ '今日のニュース', '今' ],
			'no letter or digit'  => [ '!!!', '!' ],
			'entity prefix'       => [ '&amp;Co Weekly', 'C' ],
			'emoji, selector'     => [ "\u{2764}\u{FE0F} !", "\u{2764}\u{FE0F}" ],
			'empty'               => [ '', '' ],
		];
	}

	/**
	 * Both admin settings screens group the page title and intro through the schema's `group`.
	 */
	public function test_settings_schema_groups_the_page_title_and_intro() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$schema = Settings_REST::get_settings( new WP_REST_Request( 'GET', '/newspack-newsletters/v1/admin-shell/settings' ) )->get_data()['schema'];
		$groups = [];
		foreach ( $schema as $field ) {
			$groups[ $field['key'] ] = isset( $field['group'] ) ? $field['group'] : '';
		}

		$this->assertSame( 'my_account', $groups[ Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION ] );
		$this->assertSame( 'my_account', $groups[ Newspack_Newsletters_Subscription::MY_ACCOUNT_INTRO_OPTION ] );
		$this->assertSame( 'my_account', $groups[ Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION ] );
	}

	/**
	 * Gate a list, as Access Control does: the gate map reports it and, for a reader
	 * without access, the lists config drops it and sign-ups refuse it.
	 *
	 * @param string $name   Short name of the list.
	 * @param bool   $locked Whether the current reader lacks access.
	 */
	private function gate( $name, $locked ) {
		$id = $this->id( $name );
		add_filter(
			'newspack_newsletters_subscription_list_gates',
			function ( $gates ) use ( $id ) {
				$gates[ $id ] = [
					[
						'id'    => 1,
						'title' => 'Subscribers',
					],
				];
				return $gates;
			}
		);
		if ( ! $locked ) {
			return;
		}
		add_filter(
			'newspack_newsletters_subscription_lists',
			function ( $lists ) use ( $id ) {
				return array_values(
					array_filter(
						$lists,
						function ( $list ) use ( $id ) {
							return $list->get_public_id() !== $id;
						}
					)
				);
			}
		);
		add_filter(
			'newspack_newsletters_subscribe_lists',
			function ( $lists ) use ( $id ) {
				return array_values( array_diff( (array) $lists, [ $id ] ) );
			}
		);
	}

	/**
	 * Post a change without JavaScript and return where the page redirected, if it did.
	 *
	 * @param array $post Posted fields.
	 * @return string
	 */
	private function post_without_javascript( array $post ) {
		$_POST     = $post + [ '_wp_http_referer' => '/my-account/newsletters/' ];
		$intercept = function ( $location ) {
			$interrupt           = new Newspack_Newsletters_Subscribe_Block_Redirect_Interrupt();
			$interrupt->location = $location;
			throw $interrupt; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		};
		add_filter( 'wp_redirect', $intercept );
		$location = '';
		try {
			Newspack_Newsletters_Subscription::process_subscription_update();
		} catch ( Newspack_Newsletters_Subscribe_Block_Redirect_Interrupt $interrupt ) {
			$location = $interrupt->location;
		}
		remove_filter( 'wp_redirect', $intercept );
		return $location;
	}

	/**
	 * A reader without access sees a premium list in its place, with its badge and
	 * the page's one message, and nothing on its row that can be submitted.
	 */
	public function test_locked_premium_list_shows_with_a_disabled_sign_up() {
		$this->gate( 'recap', true );
		$this->gate( 'evening', true );
		$premium = Subscription_List_Sections::create_section( 'Subscriber-only newsletters' );
		$this->lists['recap']->update( [ 'section_id' => $premium['id'] ] );
		$this->lists['evening']->update( [ 'section_id' => $premium['id'] ] );

		$page = Newspack_Newsletters_Subscription::get_page_lists();
		$html = $this->render_page();

		$this->assertEqualsCanonicalizing( [ $this->id( 'evening' ), $this->id( 'recap' ) ], array_map( 'strval', array_keys( $page['locked'] ) ) );
		$this->assertStringContainsString( '>Recap</span>', $html );
		$this->assertSame( 2, substr_count( $html, '>Subscriber-only</span>' ) );
		$this->assertSame( 1, substr_count( $html, 'newspack-newsletters__manage-premium-cta' ), 'The message shows once, however many lists are locked.' );
		$this->assertStringContainsString( '<span id="newspack-newsletters-premium-cta-message">With a subscription, you can sign up for the newsletters below.</span>', $html );
		$this->assertMatchesRegularExpression( '/<h2 id="newspack-newsletters-section-\d+" class="newspack-ui__font--m">Subscriber-only newsletters<\/h2>\s*<div class="newspack-newsletters__manage-premium-cta">/', $html, 'The message is the intro of the section holding the locked lists.' );
		$this->assertStringNotContainsString( 'value="' . $this->id( 'recap' ) . '"', $html, 'A locked list never prints its ID.' );
		$this->assertStringNotContainsString( 'value="' . $this->id( 'evening' ) . '"', $html );
		$this->assertMatchesRegularExpression( '/<button\s+type="button"[^>]*aria-disabled="true"\s+aria-label="Sign up for Recap"\s+aria-describedby="newspack-newsletters-premium-badge-\d+ newspack-newsletters-premium-cta-message"/', $html, 'A locked list shows its Sign up button, disabled and explained.' );
		$this->assertSame( 2, substr_count( $html, 'aria-disabled="true"' ) );
		$this->assertSame( 1, substr_count( $html, 'newspack-newsletters__manage-list-form' ), 'Only the open list has a form.' );
		$this->assertStringNotContainsString( 'manage-premium-cta-link', $html, 'No product, no link.' );
	}

	/**
	 * A reader without access can't sign up for a locked list through the page's
	 * JSON request or its form post without JavaScript.
	 */
	public function test_locked_premium_list_refuses_sign_up_on_every_path() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		$this->gate( 'recap', true );
		$nonce = [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ) ];
		$fields = $nonce + [
			Newspack_Newsletters_Subscription::LIST_ID_FIELD     => $this->id( 'recap' ),
			Newspack_Newsletters_Subscription::LIST_ACTION_FIELD => 'subscribe',
		];

		$direct = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'subscribe' );
		$json   = $this->post_for_json( $fields );
		$this->post_without_javascript( $fields );

		$this->assertWPError( $direct );
		$this->assertSame( 'newspack_newsletters_invalid_list', $direct->get_error_code() );
		$this->assertFalse( $json['success'] );
		$this->assertSame( [ $this->id( 'morning' ) ], $this->reader_lists() );
		foreach ( Newspack_Newsletters_Test_ESP::$update_calls as $call ) {
			$this->assertNotContains( $this->id( 'recap' ), $call['add'] ?? [], 'No write ever adds the locked list.' );
		}
	}

	/**
	 * Woo Memberships gates a list by leaving it out of the page's lists, not out of
	 * the lists config, so the full-set post has to apply the page's gate itself. A
	 * locked list the reader is already on stays when they post it.
	 */
	public function test_full_set_post_holds_lists_to_the_page_gate() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'evening' ) ] );
		$recap   = $this->id( 'recap' );
		$evening = $this->id( 'evening' );
		add_filter(
			'newspack_newsletters_subscription_list_gates',
			function ( $gates ) use ( $recap, $evening ) {
				$gates[ $recap ]   = [ [ 'id' => 1 ] ];
				$gates[ $evening ] = [ [ 'id' => 1 ] ];
				return $gates;
			}
		);
		add_filter(
			'newspack_newsletters_manage_newsletters_available_lists',
			function ( $lists ) use ( $recap, $evening ) {
				unset( $lists[ $recap ], $lists[ $evening ] );
				return $lists;
			}
		);
		$nonce = [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ) ];

		$this->post_without_javascript( $nonce + [ 'lists' => [ $this->id( 'morning' ), $evening, $recap ] ] );

		$this->assertSame( [ $evening, $this->id( 'morning' ) ], $this->reader_lists() );
	}

	/**
	 * A full-set post from a reader on no list, naming only lists they can't join,
	 * writes nothing to the ESP, not even an empty contact, and reports an error.
	 */
	public function test_full_set_post_with_nothing_to_join_creates_no_contact() {
		$this->gate( 'recap', true );

		$this->post_without_javascript(
			[
				Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ),
				'lists' => [ $this->id( 'recap' ) ],
			]
		);

		$this->assertArrayNotHasKey( $this->email, get_option( Newspack_Newsletters_Test_ESP::CONTACTS_OPTION, [] ) );
		$this->assertSame( 'error', get_transient( Newspack_Newsletters_Subscription::NOTICE_TRANSIENT_PREFIX . get_current_user_id() )['type'] );
	}

	/**
	 * When the sign-up filter refuses every list a subscriber's full-set post adds, the
	 * post is refused with the same error as the page's own Sign up button.
	 */
	public function test_full_set_post_refused_by_the_sign_up_filter_reports_the_refusal() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		$evening = $this->id( 'evening' );
		$refuse  = function ( $lists ) use ( $evening ) {
			return array_values( array_diff( (array) $lists, [ $evening ] ) );
		};
		add_filter( 'newspack_newsletters_subscribe_lists', $refuse );

		$this->post_without_javascript(
			[
				Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ),
				'lists' => [ $evening ],
			]
		);
		remove_filter( 'newspack_newsletters_subscribe_lists', $refuse );

		$this->assertSame( [ $this->id( 'morning' ) ], $this->reader_lists() );
		$this->assertSame(
			[
				'message' => "The selected newsletters aren't available for this email address.",
				'type'    => 'error',
			],
			get_transient( Newspack_Newsletters_Subscription::NOTICE_TRANSIENT_PREFIX . get_current_user_id() )
		);
	}

	/**
	 * A reader still on a list they no longer have access to sees it as locked, and
	 * can leave it with its own button or with "Unsubscribe from all".
	 */
	public function test_reader_can_leave_a_locked_list_they_are_still_on() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'recap' ) ] );
		$this->gate( 'recap', true );

		$html = $this->render_page();
		$this->assertStringContainsString( 'aria-label="Unsubscribe from Recap"', $html );
		$this->assertStringContainsString( 'data-locked="true"', $html );
		$this->assertMatchesRegularExpression( '/<div class="newspack-newsletters__manage-list-locked" hidden>\s*<button[^>]*aria-label="Sign up for Recap"/', $html, 'The disabled Sign up waits, hidden, until the reader leaves.' );

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'unsubscribe' );
		$this->assertFalse( $result['subscribed'], 'Leaving a locked list needs no confirmation: it is not part of a subscription.' );
		$this->assertSame( [ $this->id( 'morning' ) ], $this->reader_lists() );

		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ), $this->id( 'recap' ) ] );
		$all = Newspack_Newsletters_Subscription::unsubscribe_reader_from_all( $this->email );
		$this->assertEqualsCanonicalizing( [ $this->id( 'morning' ), $this->id( 'recap' ) ], $all['removed'] );
		$this->assertSame( [], $this->reader_lists() );
	}

	/**
	 * A subscriber leaving a premium list has to confirm it, through the page's JSON
	 * request and without JavaScript; signing up needs no confirmation.
	 */
	public function test_leaving_a_premium_list_needs_confirmation() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'recap' ) ] );
		$this->gate( 'recap', false );
		$fields = [
			Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ),
			Newspack_Newsletters_Subscription::LIST_ID_FIELD       => $this->id( 'recap' ),
			Newspack_Newsletters_Subscription::LIST_ACTION_FIELD   => 'unsubscribe',
		];

		$direct   = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'unsubscribe' );
		$json     = $this->post_for_json( $fields );
		$location = $this->post_without_javascript( $fields );
		$this->assertSame( [ $this->id( 'recap' ) ], $this->reader_lists(), 'Nothing is removed before the reader confirms.' );

		$this->assertSame( 'newspack_newsletters_confirm_required', $direct->get_error_code() );
		$this->assertFalse( $json['success'] );
		$this->assertStringContainsString( Newspack_Newsletters_Subscription::CONFIRM_UNSUBSCRIBE . '=' . $this->id( 'recap' ), $location );

		$_GET[ Newspack_Newsletters_Subscription::CONFIRM_UNSUBSCRIBE ] = $this->id( 'recap' );
		$confirming = $this->render_page();
		$this->assertStringContainsString( 'id="newspack-newsletters-confirm-unsubscribe"', $confirming );
		$this->assertStringContainsString( 'name="' . Newspack_Newsletters_Subscription::CONFIRM_FIELD . '" value="1"', $confirming );
		$this->assertStringContainsString( 'included in your subscription, which stays active', $confirming );

		$confirmed = $this->post_for_json( $fields + [ Newspack_Newsletters_Subscription::CONFIRM_FIELD => '1' ] );
		$this->assertTrue( $confirmed['success'] );
		$this->assertSame( [], $this->reader_lists() );

		$signed_up = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'recap' ), 'subscribe' );
		$this->assertTrue( $signed_up['subscribed'] );
	}

	/**
	 * A subscriber's premium rows carry the badge and the dialog title, and
	 * "Unsubscribe from all" mentions premium lists only while the reader is on one.
	 */
	public function test_subscriber_page_carries_the_premium_dialog_title() {
		$this->gate( 'recap', false );
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		$_GET[ Newspack_Newsletters_Subscription::UNSUBSCRIBE_ALL ] = '1';
		$not_on_premium = $this->render_page();
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'recap' ) ] );
		$on_premium = $this->render_page();
		unset( $_GET[ Newspack_Newsletters_Subscription::UNSUBSCRIBE_ALL ] );

		$this->assertStringContainsString( '>Subscriber-only</span>', $on_premium );
		$this->assertStringContainsString( 'data-premium-title="Unsubscribe from Recap?"', $on_premium );
		$this->assertStringNotContainsString( 'newspack-newsletters__manage-premium-cta', $on_premium, 'A reader with access gets no message.' );
		$this->assertStringContainsString( 'manage-unsubscribe-all-premium">', $on_premium );
		$this->assertStringContainsString( 'manage-unsubscribe-all-premium" hidden>', $not_on_premium );
	}

	/**
	 * The message and link use the publisher's settings and fall back to defaults.
	 * The link starts a checkout for a product, following the one the filter names
	 * until the publisher picks another, or goes to a URL, and needs one or the other.
	 */
	public function test_premium_message_and_link_settings() {
		$cta = Newspack_Newsletters_Subscription::get_premium_cta();
		$this->assertSame( 'With a subscription, you can sign up for the newsletters below.', $cta['message'] );
		$this->assertSame( 'Subscribe', $cta['label'] );
		$this->assertSame( 'product', $cta['type'] );
		$this->assertSame( 0, $cta['product_id'] );
		$this->assertSame( '', Newspack_Newsletters_Subscription::get_premium_cta_link( $cta ), 'No product, no link.' );

		$default_product = function () {
			return 42;
		};
		$page_url        = null;
		$product_button  = function ( $button, $product_id, $label, $classes, $url ) use ( &$page_url ) {
			$page_url = $url;
			return '<button data-product="' . $product_id . '">' . $label . '</button>';
		};
		add_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $default_product );
		add_filter( 'newspack_newsletters_my_account_premium_cta_product_button', $product_button, 10, 5 );
		$this->assertSame( '<button data-product="42">Subscribe</button>', Newspack_Newsletters_Subscription::get_premium_cta_link( Newspack_Newsletters_Subscription::get_premium_cta() ) );
		$this->assertSame( home_url(), $page_url, 'The button is told which page it is on, the home page without My Account.' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION, 7 );
		$this->assertSame( '<button data-product="7">Subscribe</button>', Newspack_Newsletters_Subscription::get_premium_cta_link( Newspack_Newsletters_Subscription::get_premium_cta() ), 'A picked product wins over the default.' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION, 0 );
		$this->assertSame( 42, Newspack_Newsletters_Subscription::get_premium_cta()['product_id'], 'A stored 0 follows the default, so the default is never pinned.' );

		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION, "Join today.\nIt's quick." );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION, 'Become a member' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION, 'url' );
		$this->assertSame( '', Newspack_Newsletters_Subscription::get_premium_cta_link( Newspack_Newsletters_Subscription::get_premium_cta() ), 'A landing page with no URL has no link.' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION, 'https://example.test/join' );
		$this->gate( 'recap', true );
		$html = $this->render_page();
		remove_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $default_product );
		remove_filter( 'newspack_newsletters_my_account_premium_cta_product_button', $product_button, 10 );

		$this->assertStringContainsString( 'Join today.<br />', $html );
		$this->assertStringContainsString( 'href="https://example.test/join"', $html );
		$this->assertMatchesRegularExpression( '/href="https:\/\/example\.test\/join"[^>]*>Become a (<span>)?member/', $html );
		$this->assertStringNotContainsString( 'data-product=', $html );
	}

	/**
	 * The Newspack wizard saves options directly, so it sanitizes them through the
	 * settings screen's callbacks first, and drops anything that isn't a setting.
	 */
	public function test_settings_saved_outside_the_settings_screen_are_sanitized_like_it() {
		$this->assertSame(
			[
				'newspack_newsletters_public_posts_slug' => 'our-letters',
				Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION => 'Our newsletters',
			],
			Newspack_Newsletters_Settings::sanitize_settings(
				[
					Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION => '<script>x</script>Our <b>newsletters</b>',
					'newspack_newsletters_public_posts_slug' => 'Our Letters!',
					'blogname' => 'Not a newsletters setting',
				]
			)
		);
	}

	/**
	 * ESP credentials keep every byte but surrounding whitespace on save:
	 * sanitize_text_field() would strip a percent-encoded octet such as `%2B`.
	 */
	public function test_esp_credentials_are_saved_byte_for_byte() {
		$this->assertSame(
			[
				'newspack_newsletters_constant_contact_api_secret' => 'ab%2Bcd/ef==',
			],
			Newspack_Newsletters_Settings::sanitize_settings( [ 'newspack_newsletters_constant_contact_api_secret' => " ab%2Bcd/ef==\n" ] )
		);
	}

	/**
	 * The subscribe link's settings are sanitized on every save path, through the
	 * sanitize_option filters, whatever screen writes them.
	 */
	public function test_premium_settings_are_sanitized() {
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION, "<b>Join</b> us\nnow" );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION, '<i>Join</i>' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION, 'popup' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION, '12abc' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION, 'javascript:alert(1)' );

		$this->assertSame( "Join us\nnow", get_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION ) );
		$this->assertSame( 'Join', get_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION ) );
		$this->assertSame( 'product', get_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION ) );
		$this->assertSame( 12, (int) get_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION ) );
		$this->assertSame( '', get_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION ) );
		$this->assertSame( '/subscribe', Newspack_Newsletters_Subscription::sanitize_premium_cta_url( '/subscribe' ) );
		$this->assertSame( '', Newspack_Newsletters_Subscription::sanitize_premium_cta_url( [ 'https://example.test' ] ) );
	}

	/**
	 * Offer one product for the subscribe link, as newspack-plugin does.
	 *
	 * @return callable The filter callback, to remove afterwards.
	 */
	private function offer_a_premium_cta_product() {
		$products = function () {
			return [
				[
					'label' => 'Digital Subscription',
					'value' => 9,
				],
			];
		};
		add_filter( 'newspack_newsletters_my_account_premium_cta_products', $products );
		return $products;
	}

	/**
	 * The product choices run a product query, so the shared settings list every
	 * admin request reads never builds them.
	 */
	public function test_shared_settings_list_never_builds_the_product_choices() {
		$products = $this->offer_a_premium_cta_product();
		$queried  = did_filter( 'newspack_newsletters_my_account_premium_cta_products' );

		$shared = array_column( Newspack_Newsletters_Settings::get_settings_list(), null, 'key' );
		remove_filter( 'newspack_newsletters_my_account_premium_cta_products', $products );

		$this->assertSame( [], $shared[ Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION ]['options'] );
		$this->assertSame( $queried, did_filter( 'newspack_newsletters_my_account_premium_cta_products' ) );
	}

	/**
	 * The settings screens group the subscribe link's settings with the page title
	 * and intro, and show the product or the URL field to match the link's action.
	 */
	public function test_settings_screens_group_the_premium_settings_by_link_action() {
		$products = $this->offer_a_premium_cta_product();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$schema = Settings_REST::get_settings( new WP_REST_Request( 'GET', '/newspack-newsletters/v1/admin-shell/settings' ) )->get_data()['schema'];
		remove_filter( 'newspack_newsletters_my_account_premium_cta_products', $products );

		$fields  = array_column( $schema, null, 'key' );
		$type    = Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION;
		$product = Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION;
		$url     = Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION;
		foreach ( [ Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION, Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION, $type, $product, $url ] as $key ) {
			$this->assertSame( 'my_account', $fields[ $key ]['group'] );
		}
		$this->assertSame( [ 'Subscribe Link Action', 'Subscribe Link Product', 'Subscribe Link URL' ], [ $fields[ $type ]['label'], $fields[ $product ]['label'], $fields[ $url ]['label'] ] );
		$this->assertSame( 'Subscribe Link Label', $fields[ Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION ]['label'] );
		$this->assertSame( 'toggle', $fields[ $type ]['type'] );
		$this->assertSame( [ 'product', 'url' ], wp_list_pluck( $fields[ $type ]['options'], 'value' ) );
		$this->assertSame( [ '0', '9' ], wp_list_pluck( $fields[ $product ]['options'], 'value' ) );
		$this->assertSame( 'Select a product', $fields[ $product ]['options'][0]['name'] );
		$this->assertSame( '0', $fields[ $product ]['default'] );
		$this->assertStringNotContainsString( 'WooCommerce', $fields[ $product ]['help'] );
		$this->assertSame( [ $type => 'product' ], $fields[ $product ]['show_if'] );
		$this->assertSame( [ $type => 'url' ], $fields[ $url ]['show_if'] );
	}

	/**
	 * With a primary subscription, the "0" choice says it follows that product.
	 */
	public function test_follow_choice_names_the_primary_subscription() {
		$products = $this->offer_a_premium_cta_product();
		$default  = function () {
			return 9;
		};
		add_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $default );

		$options = Newspack_Newsletters_Subscription::get_premium_cta_product_options();
		remove_filter( 'newspack_newsletters_my_account_premium_cta_products', $products );
		remove_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $default );

		$this->assertSame( 'Digital Subscription (primary subscription)', $options[0]['name'] );
	}

	/**
	 * With no product to pick, the picker says what the link needs.
	 */
	public function test_product_picker_without_products_explains_what_the_link_needs() {
		$setting = Newspack_Newsletters_Settings::with_field_options( [ 'key' => Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION ] );

		$this->assertSame( [ '0' ], wp_list_pluck( $setting['options'], 'value' ) );
		$this->assertStringContainsString( 'needs WooCommerce and a subscription product', $setting['help'] );
	}

	/**
	 * The picker flags an unpublished product, whether the publisher picked it or the
	 * link follows it as the primary subscription, and stops once it's published.
	 */
	public function test_product_picker_flags_an_unpublished_product() {
		$product_option = Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION;
		$draft          = self::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_status' => 'draft',
				'post_title'  => 'Membership',
			]
		);
		$picked         = [
			'key'   => $product_option,
			'value' => $draft,
		];
		$primary        = function () use ( $draft ) {
			return $draft;
		};

		$this->assertSame( "Membership isn't published, so readers don't see the link.", Newspack_Newsletters_Settings::with_field_options( $picked )['help'] );
		add_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $primary );
		$follows_primary = Newspack_Newsletters_Settings::with_field_options( [ 'key' => $product_option ] );
		remove_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $primary );
		$this->assertStringContainsString( "isn't published", $follows_primary['help'] );
		wp_publish_post( $draft );
		$this->assertStringNotContainsString( "isn't published", Newspack_Newsletters_Settings::with_field_options( $picked )['help'] ?? '' );
	}

	/**
	 * A saved product the choices leave out, because it was unpublished after it was
	 * picked, stays a choice, marked with its status: otherwise the select shows
	 * another product than the one saved, and saving the classic settings page stores
	 * that one instead.
	 */
	public function test_saved_product_left_out_of_the_choices_stays_selectable() {
		$draft = self::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_status' => 'draft',
				'post_title'  => 'Members & Friends',
			]
		);

		$setting = Newspack_Newsletters_Settings::with_field_options(
			[
				'key'   => Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION,
				'value' => $draft,
			]
		);

		$this->assertSame(
			[
				'name'  => 'Members & Friends (Draft)',
				'value' => (string) $draft,
			],
			end( $setting['options'] )
		);
		$this->assertSame( "Members & Friends isn't published, so readers don't see the link.", $setting['help'] );
		$this->assertSame( (string) $draft, $setting['value'] );
	}

	/**
	 * The primary subscription's name in the "0" choice is plain text, as the select
	 * shows it, even when the choices leave the product out.
	 */
	public function test_primary_subscription_choice_names_the_product_in_plain_text() {
		$product = self::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_status' => 'draft',
				'post_title'  => "Members & Friends' Pass",
			]
		);
		$primary = function () use ( $product ) {
			return $product;
		};
		add_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $primary );
		$options = Newspack_Newsletters_Subscription::get_premium_cta_product_options();
		remove_filter( 'newspack_newsletters_my_account_premium_cta_default_product', $primary );

		$this->assertSame( "Members & Friends' Pass (primary subscription)", $options[0]['name'] );
	}
}
