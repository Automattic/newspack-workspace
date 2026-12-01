<?php
/**
 * Class Test My Account Newsletters
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Admin\Settings_REST;
use Newspack\Newsletters\Subscription_List;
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
		Newspack_Newsletters_Test_ESP::$update_calls = [];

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
	 * Unsubscribing a reader who is not a contact yet does not create the contact.
	 */
	public function test_unsubscribing_a_reader_who_is_not_a_contact_creates_nothing() {
		$subscribe_calls = 0;
		add_action(
			'newspack_newsletters_contact_subscribed',
			function () use ( &$subscribe_calls ) {
				++$subscribe_calls;
			}
		);

		$result = Newspack_Newsletters_Subscription::update_reader_list( $this->email, $this->id( 'evening' ), 'unsubscribe' );

		$this->assertFalse( $result['subscribed'] );
		$this->assertSame( 0, $subscribe_calls );
		$this->assertArrayNotHasKey( $this->email, get_option( Newspack_Newsletters_Test_ESP::CONTACTS_OPTION, [] ) );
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
	 * A post without a valid nonce changes nothing.
	 */
	public function test_post_without_valid_nonce_changes_nothing() {
		$_POST = [
			Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => 'invalid',
			Newspack_Newsletters_Subscription::LIST_ID_FIELD       => $this->id( 'evening' ),
			Newspack_Newsletters_Subscription::LIST_ACTION_FIELD   => 'subscribe',
		];

		Newspack_Newsletters_Subscription::process_subscription_update();

		$this->assertSame( [], $this->reader_lists() );
	}

	/**
	 * Call the single-list AJAX handler and return its decoded JSON response.
	 *
	 * @param array $post Posted fields.
	 * @return array
	 */
	private function call_ajax( array $post ) {
		$_POST = $post;
		add_filter( 'wp_doing_ajax', '__return_true' );
		$die_handler = function () {
			return function () {
				throw new WPAjaxDieContinueException( '' );
			};
		};
		add_filter( 'wp_die_ajax_handler', $die_handler );
		ob_start();
		try {
			Newspack_Newsletters_Subscription::handle_list_subscription_ajax();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}
		$output = ob_get_clean();
		remove_filter( 'wp_die_ajax_handler', $die_handler );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		return json_decode( $output, true );
	}

	/**
	 * The AJAX handler applies the change and returns the new state, or refuses a bad nonce.
	 */
	public function test_ajax_handler_updates_the_list_and_checks_the_nonce() {
		$fields = [
			Newspack_Newsletters_Subscription::LIST_ID_FIELD     => $this->id( 'evening' ),
			Newspack_Newsletters_Subscription::LIST_ACTION_FIELD => 'subscribe',
		];

		$refused = $this->call_ajax( $fields + [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => 'invalid' ] );
		$this->assertFalse( $refused['success'] );
		$this->assertSame( [], $this->reader_lists() );

		$accepted = $this->call_ajax( $fields + [ Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE => wp_create_nonce( Newspack_Newsletters_Subscription::SUBSCRIPTION_UPDATE ) ] );
		$this->assertTrue( $accepted['success'] );
		$this->assertTrue( $accepted['data']['subscribed'] );
		$this->assertSame( [ $this->id( 'evening' ) ], $accepted['data']['lists_to_add'] );
		$this->assertSame( [ $this->id( 'evening' ) ], $this->reader_lists() );
	}

	/**
	 * Image, frequency and section are saved on the list and exposed in its configuration.
	 */
	public function test_display_fields_are_saved_and_exposed() {
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$list     = $this->lists['morning'];

		$this->assertTrue(
			$list->update(
				[
					'image_id'  => $image_id,
					'frequency' => ' Daily ',
					'section'   => '<b>Top stories</b>',
				]
			)
		);

		$config = Newspack_Newsletters_Subscription::get_lists_config()[ $list->get_public_id() ];
		$this->assertSame( $image_id, $config['image_id'] );
		$this->assertNotEmpty( $config['image_url'] );
		$this->assertSame( 'Daily', $config['frequency'] );
		$this->assertSame( 'Top stories', $config['section'] );
	}

	/**
	 * Empty values remove the image, frequency and section.
	 */
	public function test_empty_display_fields_clear_the_values() {
		$image_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$list     = $this->lists['morning'];
		$list->update(
			[
				'image_id'  => $image_id,
				'frequency' => 'Daily',
				'section'   => 'Top stories',
			]
		);

		$list->update(
			[
				'image_id'  => 0,
				'frequency' => '',
				'section'   => '',
			]
		);

		$this->assertSame( 0, $list->get_image_id() );
		$this->assertSame( '', $list->get_frequency() );
		$this->assertSame( '', $list->get_section() );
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
		$list = $this->lists['evening'];

		$request = new WP_REST_Request( 'PATCH', '/newspack-newsletters/v1/lists/' . $list->get_id() );
		$request->set_body_params(
			[
				'frequency' => 'Weekly',
				'section'   => 'Technology',
			]
		);
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Weekly', $response->get_data()['frequency'] );
		$this->assertSame( 'Technology', ( new Subscription_List( $list->get_id() ) )->get_section() );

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
	 * Lists without a section come first, sections keep the order their first list
	 * appears in, and section names match regardless of case.
	 */
	public function test_lists_are_grouped_by_section_in_list_order() {
		$groups = Newspack_Newsletters_Subscription::group_lists_by_section(
			[
				'a' => [ 'section' => 'Technology' ],
				'b' => [ 'section' => '' ],
				'c' => [ 'section' => 'Food' ],
				'd' => [ 'section' => 'technology ' ],
				'e' => [],
			]
		);

		$this->assertSame(
			[
				[ '', [ 'b', 'e' ] ],
				[ 'Technology', [ 'a', 'd' ] ],
				[ 'Food', [ 'c' ] ],
			],
			array_map(
				function ( $group ) {
					return [ $group['title'], array_keys( $group['lists'] ) ];
				},
				$groups
			)
		);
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
	 * The page shows the publisher's title and intro, a heading per section, and one
	 * button per list whose accessible name includes the list name.
	 */
	public function test_page_renders_title_sections_and_named_buttons() {
		Newspack_Newsletters_Test_ESP::set_contact( $this->email, [ $this->id( 'morning' ) ] );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION, 'Get the best of <i>us</i>' );
		update_option( Newspack_Newsletters_Subscription::MY_ACCOUNT_INTRO_OPTION, 'Short and useful.' );
		$this->lists['recap']->update( [ 'section' => 'Monthly reads' ] );

		$html = $this->render_page();

		$this->assertStringContainsString( '>Get the best of us</h2>', $html );
		$this->assertStringContainsString( 'Short and useful.', $html );
		$this->assertStringContainsString( '>Monthly reads</h2>', $html );
		$this->assertStringContainsString( 'aria-label="Unsubscribe from Morning"', $html );
		$this->assertStringContainsString( 'aria-label="Sign up for Evening"', $html );
		$this->assertStringNotContainsString( 'Archive', $html );
	}

	/**
	 * Without a title, intro or sections, the page is a plain list with no headings.
	 */
	public function test_page_without_title_or_sections_has_no_headings() {
		$html = $this->render_page();

		$this->assertStringNotContainsString( '<h2', $html );
		$this->assertSame( 3, substr_count( $html, 'newspack-newsletters__manage-list-form' ) );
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
	}
}
