<?php
/**
 * Tests for a subscribe block signup submitted as a normal page load.
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Subscription_List;
use function Newspack_Newsletters\Blocks\Subscribe\get_block_lists;
use function Newspack_Newsletters\Blocks\Subscribe\process_form;
use function Newspack_Newsletters\Blocks\Subscribe\render_form;
use function Newspack_Newsletters\Blocks\Subscribe\send_form_response;
use const Newspack_Newsletters\Blocks\Subscribe\FORM_ACTION;

/**
 * Tests what happens when the block's script is not there to submit the form.
 *
 * Page URLs reach analytics tools, server logs and browser history, so none of
 * them may carry what the reader typed.
 *
 * @group subscribe-block
 */
class Subscribe_Block_Page_Load_Test extends WP_UnitTestCase {

	use Lists_Setup;

	/**
	 * Saved $_SERVER values, restored in tear_down.
	 *
	 * @var array
	 */
	private $original_server = [];

	/**
	 * Request headers and URL each test sets.
	 */
	private const SERVER_KEYS = [ 'HTTP_ACCEPT', 'REQUEST_METHOD', 'REQUEST_URI' ];

	/**
	 * Make each request a page load, not a script's JSON request.
	 */
	public function set_up() {
		parent::set_up();
		Newspack_Newsletters::set_service_provider( 'mailchimp' );
		foreach ( self::SERVER_KEYS as $key ) {
			$this->original_server[ $key ] = $_SERVER[ $key ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- saved verbatim, restored verbatim in tear_down.
		}
		unset( $_SERVER['HTTP_ACCEPT'] );
	}

	/**
	 * Restore the request.
	 */
	public function tear_down() {
		foreach ( $this->original_server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
		parent::tear_down();

		// The provider is also held in a static property, which the rollback misses.
		Newspack_Newsletters::memoize_service_provider();
	}

	/**
	 * Run a callback and return the URL it redirects to.
	 *
	 * @param callable $callback Code expected to redirect.
	 *
	 * @return string|null Null when it does not redirect.
	 */
	private function capture_redirect( $callback ) {
		$intercept = function ( $location ) {
			$interrupt           = new Newspack_Newsletters_Subscribe_Block_Redirect_Interrupt( 'Intercepted for testing; not a real error.' );
			$interrupt->location = $location;
			throw $interrupt;
		};
		add_filter( 'wp_redirect', $intercept );
		try {
			$callback();
		} catch ( Newspack_Newsletters_Subscribe_Block_Redirect_Interrupt $e ) {
			return $e->location;
		} finally {
			remove_filter( 'wp_redirect', $intercept );
		}
		return null;
	}

	/**
	 * Render a block that offers two lists.
	 *
	 * @return string
	 */
	private function render_two_lists() {
		$lists = array_map(
			function ( $key ) {
				return ( new Subscription_List( self::$posts[ $key ] ) )->get_public_id();
			},
			[ 'only_mailchimp', 'two_settings' ]
		);
		$attrs = WP_Block_Type_Registry::get_instance()
			->get_registered( 'newspack-newsletters/subscribe' )
			->prepare_attributes_for_render( [ 'lists' => $lists ] );
		return render_form( $attrs, get_block_lists( $attrs ) );
	}

	/**
	 * The browser sends the fields in the request body.
	 */
	public function test_the_form_submits_by_post() {
		$this->assertMatchesRegularExpression( '/<form\b[^>]*\smethod="post"/', $this->render_two_lists() );
	}

	/**
	 * Each way a page load can submit the form, with each outcome.
	 *
	 * GET still arrives from pages cached before the form submitted by POST.
	 *
	 * @return array
	 */
	public function submission_provider() {
		$error = new WP_Error( 'invalid_email', 'You must enter a valid email address.' );
		return [
			'POST, signed up' => [ 'POST', [], 'newspack_newsletters_subscribed=1' ],
			'POST, refused'   => [ 'POST', $error, 'newspack_newsletters_subscribed=0&message=invalid_email' ],
			'GET, signed up'  => [ 'GET', [], 'newspack_newsletters_subscribed=1' ],
			'GET, refused'    => [ 'GET', $error, 'newspack_newsletters_subscribed=0&message=invalid_email' ],
		];
	}

	/**
	 * The reader lands on the same page, with the outcome and without anything
	 * they typed. Unrelated parameters stay.
	 *
	 * @dataProvider submission_provider
	 *
	 * @param string         $method  Request method.
	 * @param array|WP_Error $data    Outcome of the signup.
	 * @param string         $outcome Query the redirect must end with.
	 */
	public function test_the_redirect_carries_only_the_outcome( $method, $data, $outcome ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = '/newsletters/?utm_source=social&' . FORM_ACTION . '=1&lists%5B0%5D=list-1&name=Ada&last_name=Reader&npe=reader%40example.test&email=';

		$location = $this->capture_redirect(
			function () use ( $data ) {
				send_form_response( $data );
			}
		);

		$this->assertSame( '/newsletters/?utm_source=social&' . $outcome, $location );
	}

	/**
	 * A signup that works after one that failed leaves no error in the URL. The
	 * form posts to the URL of the page it is on, which still has the first outcome.
	 */
	public function test_a_retry_that_works_clears_the_earlier_error() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/newsletters/?newspack_newsletters_subscribed=0&message=invalid_email';

		$location = $this->capture_redirect(
			function () {
				send_form_response( [] );
			}
		);

		$this->assertSame( '/newsletters/?newspack_newsletters_subscribed=1', $location );
	}

	/**
	 * Submit the form as a page load, with the request built as WordPress builds it.
	 *
	 * @param string $method   Request method.
	 * @param array  $url_args Arguments in the URL of the page the form is on.
	 * @param array  $body     Fields in the request body.
	 *
	 * @return string|null The URL it redirects to.
	 */
	private function submit_form( $method, $url_args, $body ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = add_query_arg( $url_args, '/newsletters/' );

		$_GET     = wp_slash( $url_args );
		$_POST    = wp_slash( $body );
		$_REQUEST = wp_slash( array_merge( $url_args, $body ) );

		return $this->capture_redirect(
			function () {
				process_form();
			}
		);
	}

	/**
	 * What the page URL and the form can each send, with the outcome.
	 *
	 * @return array
	 */
	public function submitted_fields_provider() {
		$no_list     = [
			FORM_ACTION => '1',
			'npe'       => 'reader@example.test',
		];
		$bad_address = [
			FORM_ACTION => '1',
			'npe'       => 'reader@example',
			'lists'     => [ 'list-1' ],
		];
		$honeypot    = [ 'email' => 'not-an-address' ];
		return [
			'an address WordPress refuses'  => [ 'POST', [], $bad_address, '0&message=invalid_email' ],
			'a URL that fills the honeypot' => [ 'POST', $honeypot, $bad_address, '0&message=invalid_email' ],
			'a URL that names a list'       => [ 'POST', [ 'lists' => [ 'list-1' ] ], $no_list, '0&message=no_lists' ],
			'a bot, by POST'                => [ 'POST', [], $bad_address + $honeypot, '1' ],
			'a bot, by GET'                 => [ 'GET', $bad_address + $honeypot, [], '1' ],
		];
	}

	/**
	 * Only what the form itself sent decides the outcome.
	 *
	 * The form posts to the URL of the page it is on. A link can add anything to
	 * that URL, and must not sign a reader up to a list they left unticked, or
	 * thank them for a signup that never happened, as a bot is thanked.
	 *
	 * @dataProvider submitted_fields_provider
	 *
	 * @param string $method   Request method.
	 * @param array  $url_args Arguments in the page URL.
	 * @param array  $body     Fields in the request body.
	 * @param string $outcome  Outcome the redirect must end with.
	 */
	public function test_only_what_the_form_sent_counts( $method, $url_args, $body, $outcome ) {
		$this->assertSame(
			'/newsletters/?newspack_newsletters_subscribed=' . $outcome,
			$this->submit_form( $method, $url_args, $body )
		);
	}

	/**
	 * After an error, the form does not refill itself from the URL.
	 */
	public function test_the_form_ignores_reader_details_in_the_url() {
		$_REQUEST['newspack_newsletters_subscribed'] = '0';
		$_REQUEST['message']                         = 'invalid_email';
		$_REQUEST['npe']                             = 'reader@example.test';
		$_REQUEST['lists']                           = [ ( new Subscription_List( self::$posts['only_mailchimp'] ) )->get_public_id() ];

		$html = $this->render_two_lists();

		$this->assertStringNotContainsString( 'reader@example.test', $html );
		$this->assertSame( 0, $this->count_ticked_lists( $html ) );
	}

	/**
	 * After an error, the reader picks their lists again. The block's defaults
	 * could sign them up for one they had unticked.
	 */
	public function test_an_error_leaves_every_list_unticked() {
		$this->assertSame( 2, $this->count_ticked_lists( $this->render_two_lists() ), 'The block ticks both lists by default.' );

		$_REQUEST['newspack_newsletters_subscribed'] = '0';
		$_REQUEST['message']                         = 'invalid_email';

		$this->assertSame( 0, $this->count_ticked_lists( $this->render_two_lists() ) );
	}

	/**
	 * After an error, a signed-in reader types their address again. Their account's
	 * could replace another one they had typed.
	 */
	public function test_an_error_leaves_a_signed_in_readers_email_empty() {
		wp_set_current_user( self::factory()->user->create( [ 'user_email' => 'account@example.test' ] ) );
		$this->assertStringContainsString( 'value="account@example.test"', $this->render_two_lists(), 'The form starts with the account address.' );

		$_REQUEST['newspack_newsletters_subscribed'] = '0';
		$_REQUEST['message']                         = 'invalid_email';

		$this->assertStringNotContainsString( 'account@example.test', $this->render_two_lists() );
	}

	/**
	 * Count the lists a rendered form starts with ticked.
	 *
	 * @param string $html Rendered block.
	 *
	 * @return int
	 */
	private function count_ticked_lists( $html ) {
		return preg_match_all( '/<input\s+type="checkbox"[^>]*\schecked/', $html );
	}
}
