<?php
/**
 * Tests that a password reset returns the reader to the page they were signing in for.
 *
 * @package Newspack\Tests
 */

use Newspack\Password_Reset_Redirect;
use Newspack\Reader_Activation;

/**
 * A signed-out reader following a group invite signs in on a page whose URL carries the invite in
 * `redirect`. The reset email can't carry it, so it is saved with the reset key.
 */
class Newspack_Test_Password_Reset_Redirect extends WP_UnitTestCase {

	/**
	 * The reader resetting their password.
	 *
	 * @var WP_User
	 */
	private $reader;

	/**
	 * Create a signed-out reader.
	 */
	public function set_up() {
		parent::set_up();
		$this->reader = self::factory()->user->create_and_get( [ 'role' => 'subscriber' ] );
		update_user_meta( $this->reader->ID, Reader_Activation::READER, true );
		wp_set_current_user( 0 );
	}

	/**
	 * Clear the request.
	 */
	public function tear_down() {
		unset( $_GET['redirect'], $_POST['wc_reset_password'], $_POST['user_login'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A group invite link, whose own query arguments must survive the round trip.
	 *
	 * @return string
	 */
	private function get_invite_url(): string {
		return home_url( '/?action=group_invite&key=abc&email=reader%2Bone%40example.test&subscription=7' );
	}

	/**
	 * Request a reset the way WooCommerce's lost password form does, from a page with a `redirect`.
	 *
	 * @param string $redirect The `redirect` in the page's URL, if any.
	 */
	private function request_reset( string $redirect = '' ): void {
		$_POST['wc_reset_password'] = 'true';
		$_POST['user_login']        = $this->reader->user_login;
		if ( '' !== $redirect ) {
			$_GET['redirect'] = $redirect;
		}
		get_password_reset_key( $this->reader );
		unset( $_GET['redirect'], $_POST['wc_reset_password'], $_POST['user_login'] );
	}

	/**
	 * Set the new password, and get where the reader is sent instead of WooCommerce's My Account.
	 *
	 * @return string|null Redirect location, or null when WooCommerce's redirect is left alone.
	 */
	private function complete_reset(): ?string {
		$location = null;
		$capture  = function ( $to ) use ( &$location ) {
			$location = $to;
			throw new WPDieException( 'redirected' );
		};
		add_filter( 'wp_redirect', $capture, 1 );
		try {
			do_action( 'woocommerce_customer_reset_password', $this->reader ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $capture, 1 );
		return $location;
	}

	/**
	 * The reader returns to the invite signed in, once.
	 */
	public function test_reset_returns_the_reader_to_the_redirect_once() {
		$this->request_reset( $this->get_invite_url() );

		$this->assertSame( $this->get_invite_url(), $this->complete_reset() );
		$this->assertSame( $this->reader->ID, get_current_user_id(), 'The reader must be signed in before the redirect.' );
		$this->assertNull( $this->complete_reset(), 'The redirect is used up.' );
	}

	/**
	 * The redirect belongs to the latest reset email. A later reset without one, whether from the lost password
	 * form or from the reader changing their password on Account settings, must not follow the old one.
	 */
	public function test_a_new_reset_key_replaces_the_redirect() {
		$this->request_reset( $this->get_invite_url() );
		$this->request_reset();
		$this->assertNull( $this->complete_reset() );

		$this->request_reset( $this->get_invite_url() );
		$_GET['redirect'] = home_url( '/elsewhere/' );
		get_password_reset_key( $this->reader );
		$this->assertNull( $this->complete_reset(), 'Only the lost password form saves a redirect.' );
	}

	/**
	 * Only readers signing in through Audience Management follow the redirect: WooCommerce signs in anyone who
	 * resets a password, with or without it.
	 */
	public function test_only_readers_with_audience_management_are_redirected() {
		$this->request_reset( $this->get_invite_url() );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertNull( $this->complete_reset() );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );

		delete_user_meta( $this->reader->ID, Reader_Activation::READER );
		$this->reader->set_role( 'editor' );
		$this->request_reset( $this->get_invite_url() );
		$this->assertNull( $this->complete_reset() );
	}

	/**
	 * URLs that must never be followed after a sign-in.
	 *
	 * @return array
	 */
	public function get_refused_urls(): array {
		return [
			'other host'        => [ 'https://evil.example.test/?action=group_invite' ],
			'protocol-relative' => [ '//evil.example.test/' ],
			'backslashes'       => [ '/\\evil.example.test/' ],
			'host as user name' => [ 'https://' . WP_TESTS_DOMAIN . '@evil.example.test/' ],
			'subdomain'         => [ 'https://sub.' . WP_TESTS_DOMAIN . '/' ],
			'other port'        => [ 'https://' . WP_TESTS_DOMAIN . ':8443/' ],
			'script'            => [ 'javascript:alert(1)' ],
			'allowed host'      => [ 'https://allowed.example.test/' ],
		];
	}

	/**
	 * An off-site redirect is refused, even on a host other code allows redirects to.
	 *
	 * @dataProvider get_refused_urls
	 *
	 * @param string $url The refused URL.
	 */
	public function test_off_site_redirect_is_refused( string $url ) {
		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) {
				$hosts[] = 'allowed.example.test';
				return $hosts;
			}
		);

		$this->request_reset( $url );
		$this->assertSame( '', get_user_meta( $this->reader->ID, Password_Reset_Redirect::REDIRECT_META, true ), 'Refused when the reset is requested.' );

		update_user_meta( $this->reader->ID, Password_Reset_Redirect::REDIRECT_META, $url );
		$this->assertNull( $this->complete_reset(), 'Refused when the reset completes.' );
		$this->assertStringNotContainsString( 'redirect', Password_Reset_Redirect::get_lost_password_url( $url ) );
	}

	/**
	 * The sign-in form's "Forgot password" link hands over the page's `redirect`, encoded so that the
	 * invite's own arguments stay inside it.
	 */
	public function test_forgot_password_link_carries_the_redirect() {
		$this->go_to( home_url( '/?page_id=' . self::factory()->post->create( [ 'post_type' => 'page' ] ) ) );
		$get_link = function () {
			ob_start();
			Reader_Activation::render_auth_form( false );
			$this->assertSame( 1, preg_match( '/href="([^"]+)">Forgot password</', ob_get_clean(), $matches ) );
			return html_entity_decode( $matches[1], ENT_QUOTES );
		};

		$this->assertSame( wp_lostpassword_url(), $get_link() );

		$_GET['redirect'] = $this->get_invite_url();
		wp_parse_str( (string) wp_parse_url( $get_link(), PHP_URL_QUERY ), $query );
		$this->assertSame( $this->get_invite_url(), $query['redirect'] ?? null );
	}
}
