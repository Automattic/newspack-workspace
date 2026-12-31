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
		unset( $_REQUEST[ FORM_ACTION ], $_REQUEST['npe'], $_REQUEST['email'], $_REQUEST['lists'], $_REQUEST['message'], $_REQUEST['newspack_newsletters_subscribed'], $_POST['email'] );
		parent::tear_down();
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
	 * The form handler answers a page load with the reason it refused the signup.
	 */
	public function test_a_refused_submission_redirects_with_the_reason() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/newsletters/';
		$_REQUEST[ FORM_ACTION ]   = '1';
		$_REQUEST['npe']           = 'reader@example';
		$_REQUEST['lists']         = [ 'list-1' ];

		$location = $this->capture_redirect(
			function () {
				process_form();
			}
		);

		$this->assertSame( '/newsletters/?newspack_newsletters_subscribed=0&message=invalid_email', $location );
	}

	/**
	 * Where the `email` a request carries can come from.
	 *
	 * @return array
	 */
	public function honeypot_provider() {
		$treated_as_bot = 'newspack_newsletters_subscribed=1';
		return [
			'POST, only in the page URL' => [ 'POST', false, 'newspack_newsletters_subscribed=0&message=invalid_email' ],
			'POST, filled in the form'   => [ 'POST', true, $treated_as_bot ],
			'GET, filled in the form'    => [ 'GET', false, $treated_as_bot ],
		];
	}

	/**
	 * Only a honeypot the form itself sent marks a bot, which gets a fake success
	 * whatever it typed there.
	 *
	 * The form posts to the URL of the page it is on. A link that adds `email` to
	 * that URL must not show a reader a success for a signup that never happened.
	 *
	 * @dataProvider honeypot_provider
	 *
	 * @param string $method  Request method.
	 * @param bool   $in_body Whether `email` is in the request body.
	 * @param string $outcome Query the redirect must end with.
	 */
	public function test_only_the_forms_own_honeypot_marks_a_bot( $method, $in_body, $outcome ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = '/newsletters/?email=not-an-address';
		$_REQUEST[ FORM_ACTION ]   = '1';
		$_REQUEST['npe']           = 'reader@example';
		$_REQUEST['lists']         = [ 'list-1' ];
		$_REQUEST['email']         = 'not-an-address';
		if ( $in_body ) {
			$_POST['email'] = 'not-an-address';
		}

		$location = $this->capture_redirect(
			function () {
				process_form();
			}
		);

		$this->assertSame( '/newsletters/?' . $outcome, $location );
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
		$this->assertSame( 2, preg_match_all( '/<input\s+type="checkbox"[^>]*\schecked/', $html ), 'Both lists keep the block\'s own default.' );
	}
}
