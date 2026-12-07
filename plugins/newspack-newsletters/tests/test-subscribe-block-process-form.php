<?php
/**
 * Tests for the subscribe block's form handler.
 *
 * @package Newspack_Newsletters
 */

use function Newspack_Newsletters\Blocks\Subscribe\process_form;
use const Newspack_Newsletters\Blocks\Subscribe\FORM_ACTION;

/**
 * Tests how the subscribe block's form handler answers a submission.
 *
 * @group subscribe-block
 */
class Subscribe_Block_Process_Form_Test extends WP_UnitTestCase {

	/**
	 * Saved $_SERVER['HTTP_ACCEPT'], restored in tear_down.
	 *
	 * @var string|null
	 */
	private $original_accept;

	/**
	 * Make wp_is_json_request() true for the duration of each test.
	 */
	public function set_up() {
		parent::set_up();
		$this->original_accept  = $_SERVER['HTTP_ACCEPT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- saved verbatim, restored verbatim in tear_down.
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
	}

	/**
	 * Restore the request.
	 */
	public function tear_down() {
		if ( null === $this->original_accept ) {
			unset( $_SERVER['HTTP_ACCEPT'] );
		} else {
			$_SERVER['HTTP_ACCEPT'] = $this->original_accept;
		}
		unset( $_REQUEST[ FORM_ACTION ], $_REQUEST['npe'], $_REQUEST['lists'] );
		parent::tear_down();
	}

	/**
	 * Submit the form and return the decoded JSON response.
	 *
	 * @param string $email The address typed into the email field.
	 * @return array Decoded response body.
	 */
	private function submit( $email ) {
		$_REQUEST[ FORM_ACTION ] = '1';
		$_REQUEST['npe']         = $email;
		$_REQUEST['lists']       = [ 'list-1' ];

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );
		ob_start();
		try {
			process_form();
		} catch ( WPDieException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// wp_send_json() always ends in wp_die().
		} finally {
			$output = ob_get_clean();
			remove_filter( 'wp_die_ajax_handler', [ $this, 'get_wp_die_handler' ] );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
		return json_decode( $output, true );
	}

	/**
	 * Addresses the browser's email field accepts but WordPress does not.
	 *
	 * @return array
	 */
	public function invalid_email_provider() {
		return [
			'no dot in the domain' => [ 'test@example' ],
			'only spaces'          => [ '   ' ],
			'no at sign'           => [ 'reader.example.com' ],
		];
	}

	/**
	 * An address WordPress rejects comes back as an email error, so the form
	 * can mark the field, and never reaches the provider.
	 *
	 * @dataProvider invalid_email_provider
	 *
	 * @param string $email The submitted address.
	 */
	public function test_an_invalid_address_is_an_email_error( $email ) {
		$processed = 0;
		$record    = function () use ( &$processed ) {
			++$processed;
		};
		add_action( 'newspack_newsletters_subscribe_form_processed', $record );

		$response = $this->submit( $email );

		remove_action( 'newspack_newsletters_subscribe_form_processed', $record );
		$this->assertSame( 'invalid_email', $response['code'] ?? null );
		$this->assertSame( 'You must enter a valid email address.', $response['message'] ?? null );
		$this->assertSame( 0, $processed, 'An invalid address must not be sent to the provider.' );
	}
}
