<?php
/**
 * Tests for Newsletters_Access.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Newsletters_Access;

/**
 * Tests for Newsletters_Access HMAC signing and verification.
 */
class Test_Newsletters_Access extends \WP_UnitTestCase {

	/**
	 * Create a newsletter post and optionally mark it sent at the given time.
	 *
	 * @param int|null $sent_at Unix timestamp to record as send time. Null = not sent.
	 *
	 * @return int Newsletter post ID.
	 */
	private function create_newsletter( $sent_at = null ) {
		$post_id = $this->factory->post->create( [ 'post_type' => 'newspack_nl_cpt' ] );
		if ( null !== $sent_at ) {
			update_post_meta( $post_id, 'newsletter_sent', $sent_at );
		}
		return $post_id;
	}

	/**
	 * Test that sign() returns a non-empty string token.
	 */
	public function test_sign_produces_nonempty_token() {
		$token = Newsletters_Access::sign( 123 );
		$this->assertIsString( $token );
		$this->assertNotEmpty( $token );
	}

	/**
	 * Test that sign() is deterministic — same ID always yields the same token.
	 */
	public function test_sign_is_deterministic_across_calls() {
		// Same input must produce the same token, since signing happens on
		// every render and verification can't depend on render timing.
		$this->assertSame( Newsletters_Access::sign( 123 ), Newsletters_Access::sign( 123 ) );
	}

	/**
	 * Test that verify() returns the payload array for a valid sent newsletter token.
	 */
	public function test_verify_accepts_token_for_sent_newsletter() {
		$post_id = $this->create_newsletter( time() );
		$token   = Newsletters_Access::sign( $post_id );
		$result  = Newsletters_Access::verify( $token );
		$this->assertIsArray( $result );
		$this->assertSame( $post_id, $result['newsletter_id'] );
	}

	/**
	 * Test that verify() returns false for a newsletter without a send timestamp.
	 */
	public function test_verify_rejects_token_for_unsent_newsletter() {
		// Post exists but `newsletter_sent` meta is absent — e.g., a draft
		// or a forwarded preview from a test send.
		$post_id = $this->create_newsletter( null );
		$token   = Newsletters_Access::sign( $post_id );
		$this->assertFalse( Newsletters_Access::verify( $token ) );
	}

	/**
	 * Test that verify() returns false when the newsletter post no longer exists.
	 */
	public function test_verify_rejects_token_for_deleted_newsletter() {
		// Sign a token for a post ID that doesn't exist (e.g., the campaign
		// was deleted after the URL was distributed).
		$token = Newsletters_Access::sign( 999999 );
		$this->assertFalse( Newsletters_Access::verify( $token ) );
	}

	/**
	 * Test that verify() returns false when the payload ID has been tampered with.
	 */
	public function test_verify_rejects_tampered_payload() {
		$post_id  = $this->create_newsletter( time() );
		$token    = Newsletters_Access::sign( $post_id );
		// Decode, mutate the id, re-encode without re-signing.
		$decoded  = base64_decode( strtr( $token, '-_', '+/' ) );
		$parts    = explode( '|', $decoded );
		$parts[0] = '999';
		$tampered = rtrim( strtr( base64_encode( implode( '|', $parts ) ), '+/', '-_' ), '=' );
		$this->assertFalse( Newsletters_Access::verify( $tampered ) );
	}

	/**
	 * Test that verify() returns false for garbage/malformed token inputs.
	 */
	public function test_verify_rejects_garbage_token() {
		$this->assertFalse( Newsletters_Access::verify( 'not-a-real-token' ) );
		$this->assertFalse( Newsletters_Access::verify( '' ) );
		$this->assertFalse( Newsletters_Access::verify( 'aaaa' ) );
	}

	/**
	 * Regression: verify() accepts the tokens sign() produces whose length
	 * is not a multiple of 4, since base64url_encode strips the "=" padding.
	 */
	public function test_verify_handles_unpadded_base64url_token() {
		// A token encodes "<id>|<64-char hmac>", which needs padding unless that
		// string's length is a multiple of 3, so whether it does depends only on
		// how many digits the ID has. Of an ID and one with one more digit, at
		// least one gives a token that needs padding. verify() reads only the
		// sent meta, so the wider ID needs no post, which keeps the posts
		// table's ID counter where later tests expect it.
		$newsletter_id = $this->create_newsletter( time() );
		if ( 0 === strlen( Newsletters_Access::sign( $newsletter_id ) ) % 4 ) {
			$newsletter_id *= 10;
			update_post_meta( $newsletter_id, 'newsletter_sent', time() );
		}
		$token = Newsletters_Access::sign( $newsletter_id );
		$this->assertNotSame( 0, strlen( $token ) % 4, 'the token must need padding for this test to mean anything' );

		$result = Newsletters_Access::verify( $token );
		$this->assertIsArray( $result, 'unpadded base64url token must decode and verify' );
		$this->assertSame( $newsletter_id, $result['newsletter_id'] );
	}

	/**
	 * Test that verify() returns false when the newsletter was sent beyond SIGNATURE_TTL.
	 */
	public function test_verify_rejects_signature_past_send_window() {
		$old_send_time = time() - ( Newsletters_Access::SIGNATURE_TTL + 60 );
		$post_id       = $this->create_newsletter( $old_send_time );
		$token         = Newsletters_Access::sign( $post_id );
		$this->assertFalse( Newsletters_Access::verify( $token ) );
	}

	/**
	 * Test that verify() returns the payload array for a newsletter just within SIGNATURE_TTL.
	 */
	public function test_verify_accepts_signature_at_edge_of_window() {
		$edge_send_time = time() - ( Newsletters_Access::SIGNATURE_TTL - 60 );
		$post_id        = $this->create_newsletter( $edge_send_time );
		$token          = Newsletters_Access::sign( $post_id );
		$this->assertIsArray( Newsletters_Access::verify( $token ) );
	}

	/**
	 * Test that append_signature_to_link() appends a valid npnl param for a sent newsletter.
	 */
	public function test_append_signature_to_link_adds_npnl_param() {
		$post = $this->factory->post->create_and_get(
			[
				'post_type'  => 'newspack_nl_cpt',
				'post_title' => 'Test Newsletter',
				'post_date'  => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		// Mark sent so the signature passes the send-time check during verify.
		// Signing itself does not depend on send state — see the next test.
		update_post_meta( $post->ID, 'newsletter_sent', time() );

		$url    = home_url( '/some-article/' );
		$result = Newsletters_Access::append_signature_to_link( $url, $url, $post );
		$this->assertStringContainsString( 'npnl=', $result );
		$query = wp_parse_url( $result, PHP_URL_QUERY );
		parse_str( $query, $parsed );
		$this->assertArrayHasKey( 'npnl', $parsed );
		$decoded = Newsletters_Access::verify( $parsed['npnl'] );
		$this->assertIsArray( $decoded );
		$this->assertSame( $post->ID, $decoded['newsletter_id'] );
	}

	/**
	 * Test that append_signature_to_link() signs links even when the newsletter is unsent.
	 */
	public function test_append_signature_signs_even_when_newsletter_is_unsent() {
		// Signing must succeed during draft renders. Verification will reject
		// the resulting token (no send time meta), but signing itself is a
		// pure function of the post ID.
		$post = $this->factory->post->create_and_get( [ 'post_type' => 'newspack_nl_cpt' ] );
		$url    = home_url( '/foo/' );
		$result = Newsletters_Access::append_signature_to_link( $url, $url, $post );
		$this->assertStringContainsString( 'npnl=', $result );
	}

	/**
	 * Test that append_signature_to_link() returns the URL unchanged when post is null.
	 */
	public function test_append_signature_returns_url_unchanged_when_post_is_null() {
		$url    = 'https://example.test/foo/';
		$result = Newsletters_Access::append_signature_to_link( $url, $url, null );
		$this->assertSame( $url, $result );
	}

	/**
	 * Test that append_signature_to_link() returns the URL unchanged for non-newsletter posts.
	 */
	public function test_append_signature_returns_url_unchanged_for_non_newsletter_post() {
		$post = $this->factory->post->create_and_get( [ 'post_type' => 'post' ] );
		$url  = 'https://example.test/foo/';
		$this->assertSame( $url, Newsletters_Access::append_signature_to_link( $url, $url, $post ) );
	}

	/**
	 * Test that process_inbound_request() returns 'verified' with the newsletter_id
	 * when a valid npnl token is present in the query string.
	 */
	public function test_handle_inbound_returns_verified_when_token_valid() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		$post_id = $this->create_newsletter( time() );
		$token   = Newsletters_Access::sign( $post_id );
		$_GET[ Newsletters_Access::QUERY_PARAM ] = $token;
		$result = Newsletters_Access::process_inbound_request( false );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		$this->assertSame( 'verified', $result['action'] );
		$this->assertSame( $post_id, $result['newsletter_id'] );
	}

	/**
	 * Test that process_inbound_request() returns 'skipped' when no npnl param is present.
	 */
	public function test_handle_inbound_returns_skipped_when_no_param_present() {
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		$result = Newsletters_Access::process_inbound_request( false );
		$this->assertSame( 'skipped', $result['action'] );
	}

	/**
	 * Test that process_inbound_request() returns 'invalid' for a garbage token.
	 */
	public function test_handle_inbound_returns_invalid_for_bad_token() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		$_GET[ Newsletters_Access::QUERY_PARAM ] = 'garbage';
		$result = Newsletters_Access::process_inbound_request( false );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		$this->assertSame( 'invalid', $result['action'] );
	}

	/**
	 * Test that process_inbound_request() returns 'invalid' for a cryptographically
	 * valid token whose newsletter has never been sent (no newsletter_sent meta).
	 */
	public function test_handle_inbound_returns_invalid_for_unsent_newsletter() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		// Cryptographically valid token, but the newsletter was never sent.
		$post_id = $this->create_newsletter( null );
		$_GET[ Newsletters_Access::QUERY_PARAM ] = Newsletters_Access::sign( $post_id );
		$result = Newsletters_Access::process_inbound_request( false );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		$this->assertSame( 'invalid', $result['action'] );
	}

	/**
	 * Test that process_inbound_request() returns 'skipped' when the current user
	 * is a logged-in editor (who bypasses the gate via capability checks).
	 */
	public function test_handle_inbound_skips_for_logged_in_editor() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		$editor = $this->factory->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$post_id = $this->create_newsletter( time() );
		$_GET[ Newsletters_Access::QUERY_PARAM ] = Newsletters_Access::sign( $post_id );
		$result = Newsletters_Access::process_inbound_request( false );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		wp_set_current_user( 0 );
		$this->assertSame( 'skipped', $result['action'] );
	}

	/**
	 * Test that will_consume_inbound_pass() reports the handler's own decision:
	 * only while it is hooked with verification enabled, and never for a user
	 * it skips. Other plugins strip the token themselves when it says no.
	 */
	public function test_will_consume_inbound_pass_follows_the_handler() {
		$callback   = [ Newsletters_Access::class, 'handle_inbound_request_action' ];
		$was_hooked = has_action( 'wp', $callback );
		if ( false !== $was_hooked ) {
			remove_action( 'wp', $callback, $was_hooked );
		}
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		try {
			$this->assertFalse( Newsletters_Access::will_consume_inbound_pass(), 'Not hooked: nothing consumes the token.' );

			add_action( 'wp', $callback, 1 );
			$this->assertTrue( Newsletters_Access::will_consume_inbound_pass(), 'Hooked, for a reader it handles.' );

			update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 0, false );
			\Newspack\Content_Gate_Advanced_Settings::reset_cache();
			$this->assertFalse( Newsletters_Access::will_consume_inbound_pass(), 'Hooked, but verification is off.' );

			update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
			\Newspack\Content_Gate_Advanced_Settings::reset_cache();
			wp_set_current_user( $this->factory->user->create( [ 'role' => 'editor' ] ) );
			$this->assertFalse( Newsletters_Access::will_consume_inbound_pass(), 'Hooked, but it skips editors.' );
		} finally {
			wp_set_current_user( 0 );
			remove_action( 'wp', $callback, 1 );
			if ( false !== $was_hooked ) {
				add_action( 'wp', $callback, $was_hooked );
			}
			\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		}
	}

	/**
	 * An account a site filters in skips the signed-link check, as staff do.
	 */
	public function test_handle_inbound_skips_for_filtered_in_account() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		$author = $this->factory->user->create( [ 'role' => 'author' ] );
		$skip   = function ( $skips, $user_id ) use ( $author ) {
			return $user_id === $author ? true : $skips;
		};
		add_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10, 2 );
		wp_set_current_user( $author );
		$post_id = $this->create_newsletter( time() );
		$_GET[ Newsletters_Access::QUERY_PARAM ] = Newsletters_Access::sign( $post_id );
		$result = Newsletters_Access::process_inbound_request( false );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		remove_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10 );
		wp_set_current_user( 0 );
		$this->assertSame( 'skipped', $result['action'] );
	}

	/**
	 * Create a sent newsletter for the given list ID containing the given URL in its email HTML.
	 *
	 * @param string $list_id Send list ID to store in `send_list_id` meta.
	 * @param string $url     URL to embed in `newspack_email_html` meta.
	 * @param int    $sent_at Send time (unix timestamp).
	 *
	 * @return int Newsletter post ID.
	 */
	private function create_sent_newsletter_with_link( $list_id, $url, $sent_at = null ) {
		if ( null === $sent_at ) {
			$sent_at = time();
		}
		$post_id = $this->factory->post->create( [ 'post_type' => 'newspack_nl_cpt' ] );
		update_post_meta( $post_id, 'send_list_id', $list_id );
		update_post_meta( $post_id, 'newsletter_sent', $sent_at );
		update_post_meta(
			$post_id,
			'newspack_email_html',
			'<html><body><a href="' . esc_url( $url ) . '">link</a></body></html>'
		);
		return $post_id;
	}

	/**
	 * Test that process_utm_fallback_request() grants a single-post bypass when
	 * utm_medium=email, utm_source matches a valid list ID, and the current URL
	 * appears in a recently-sent newsletter for that list.
	 */
	public function test_utm_fallback_grants_single_post_bypass_on_match() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );

		$post_id = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$url     = get_permalink( $post_id );
		$this->create_sent_newsletter_with_link( 'list_abc', $url );

		// Use add_query_arg so the UTM params are correctly appended even when
		// the permalink already contains a query string (e.g., ?p=N in test env).
		$request_url = add_query_arg(
			[
				'utm_medium' => 'email',
				'utm_source' => 'list_abc',
			],
			$url
		);
		$this->go_to( $request_url );

		// Stub is_valid_send_list_id to accept our test list ID; in production this
		// queries Subscription_Lists.
		add_filter(
			'newspack_newsletters_access_is_valid_send_list_id',
			function( $valid, $list_id ) {
				return 'list_abc' === $list_id ? true : null;
			},
			10,
			2
		);

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		$this->assertSame( 'verified', $result['action'] );
		$this->assertSame( $post_id, $result['post_id'] );
	}

	/**
	 * Test that process_utm_fallback_request() returns 'invalid' when utm_source
	 * does not match any known send list ID.
	 */
	public function test_utm_fallback_rejects_unknown_list_id() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );

		$post_id     = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$request_url = add_query_arg(
			[
				'utm_medium' => 'email',
				'utm_source' => 'fake_list_xyz',
			],
			get_permalink( $post_id )
		);
		$this->go_to( $request_url );

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		$this->assertSame( 'invalid', $result['action'] );
	}

	/**
	 * Test that process_utm_fallback_request() returns 'invalid' when the current
	 * URL does not appear in any newsletter sent to the given list.
	 */
	public function test_utm_fallback_rejects_when_url_not_in_any_newsletter() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );

		$post_id           = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$unrelated_post_id = $this->factory->post->create( [ 'post_type' => 'post' ] );
		// The newsletter linked to a different post; readers can't extrapolate.
		$this->create_sent_newsletter_with_link( 'list_abc', get_permalink( $unrelated_post_id ) );

		$request_url = add_query_arg(
			[
				'utm_medium' => 'email',
				'utm_source' => 'list_abc',
			],
			get_permalink( $post_id )
		);
		$this->go_to( $request_url );

		add_filter(
			'newspack_newsletters_access_is_valid_send_list_id',
			function( $valid, $list_id ) {
				return 'list_abc' === $list_id ? true : null;
			},
			10,
			2
		);

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		$this->assertSame( 'invalid', $result['action'] );
	}

	/**
	 * Test that process_utm_fallback_request() returns 'disabled' when the
	 * newsletter link bypass setting is turned off.
	 */
	public function test_utm_fallback_skips_when_setting_disabled() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 0, false );

		$post_id     = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$request_url = add_query_arg(
			[
				'utm_medium' => 'email',
				'utm_source' => 'list_abc',
			],
			get_permalink( $post_id )
		);
		$this->create_sent_newsletter_with_link( 'list_abc', get_permalink( $post_id ) );
		$this->go_to( $request_url );

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		$this->assertSame( 'disabled', $result['action'] );
	}

	/**
	 * Test that process_utm_fallback_request() grants a bypass even when the
	 * URL carries multiple utm_source values — only one of them needs to be
	 * a valid send list ID.
	 *
	 * Real-world scenario: Newspack Newsletters writes utm_source=<list_id>
	 * at send time, then Mailchimp's audience-level Google Analytics option
	 * appends a second utm_source=<audience-friendly-name> on top of it.
	 * PHP's $_GET keeps only the last occurrence, so we have to walk the
	 * raw query string to recover the Newspack-issued list ID.
	 */
	public function test_utm_fallback_grants_bypass_when_one_of_multiple_utm_sources_is_valid() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );

		$post_id = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$url     = get_permalink( $post_id );
		$this->create_sent_newsletter_with_link( 'list_abc', $url );

		// String-concat the query so the duplicate utm_source survives —
		// add_query_arg would collapse them.
		$separator   = false === strpos( $url, '?' ) ? '?' : '&';
		$request_url = $url . $separator . 'utm_medium=email&utm_source=list_abc&utm_source=brand.example';
		$this->go_to( $request_url );

		add_filter(
			'newspack_newsletters_access_is_valid_send_list_id',
			function( $valid, $list_id ) {
				return 'list_abc' === $list_id ? true : null;
			},
			10,
			2
		);

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		$this->assertSame( 'verified', $result['action'] );
		$this->assertSame( $post_id, $result['post_id'] );
	}

	/**
	 * Test that process_utm_fallback_request() still rejects when NONE of the
	 * stacked utm_source values matches a known send list.
	 */
	public function test_utm_fallback_rejects_when_no_utm_source_is_valid() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );

		$post_id     = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$url         = get_permalink( $post_id );
		$separator   = false === strpos( $url, '?' ) ? '?' : '&';
		$request_url = $url . $separator . 'utm_medium=email&utm_source=fake_xyz&utm_source=brand.example';
		$this->go_to( $request_url );

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		$this->assertSame( 'invalid', $result['action'] );
	}

	/**
	 * Test that process_utm_fallback_request() returns 'skipped' for a logged-in
	 * editor, who bypasses the gate via capability checks.
	 */
	public function test_utm_fallback_skips_for_logged_in_editor() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		$editor = $this->factory->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$post_id     = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$request_url = add_query_arg(
			[
				'utm_medium' => 'email',
				'utm_source' => 'list_abc',
			],
			get_permalink( $post_id )
		);
		$this->create_sent_newsletter_with_link( 'list_abc', get_permalink( $post_id ) );
		$this->go_to( $request_url );

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		wp_set_current_user( 0 );
		$this->assertSame( 'skipped', $result['action'] );
	}

	/**
	 * An account a site filters in skips the UTM fallback, as staff do.
	 */
	public function test_utm_fallback_skips_for_filtered_in_account() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		$author = $this->factory->user->create( [ 'role' => 'author' ] );
		$skip   = function ( $skips, $user_id ) use ( $author ) {
			return $user_id === $author ? true : $skips;
		};
		add_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10, 2 );
		wp_set_current_user( $author );

		$post_id     = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$request_url = add_query_arg(
			[
				'utm_medium' => 'email',
				'utm_source' => 'list_abc',
			],
			get_permalink( $post_id )
		);
		$this->create_sent_newsletter_with_link( 'list_abc', get_permalink( $post_id ) );
		$this->go_to( $request_url );

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		remove_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10 );
		wp_set_current_user( 0 );
		$this->assertSame( 'skipped', $result['action'] );
	}

	/**
	 * Test that process_utm_fallback_request() returns 'skipped' when
	 * utm_medium is absent or not 'email'.
	 */
	public function test_utm_fallback_skips_when_no_email_utm() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );

		$post_id = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$this->go_to( get_permalink( $post_id ) );

		$result = Newsletters_Access::process_utm_fallback_request( false );

		$this->assertSame( 'skipped', $result['action'] );
	}

	/**
	 * Regression: the URL matcher must use DOMDocument-parsed hrefs so that one
	 * URL being a substring of another (e.g., `?p=5` inside `?p=599`, or
	 * `my-article/` inside `my-article-extended/`) doesn't cause a false-positive
	 * bypass. This test exercises a representative case via a crafted collision
	 * URL; the href-extraction approach protects both numeric-prefix and
	 * slug-prefix forms through the same code path.
	 */
	public function test_utm_fallback_rejects_slug_prefix_collision() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );

		// Create the short-slug post the reader will visit. We don't need a
		// second real post — instead we craft a collision URL directly by
		// appending characters to the short URL, simulating real-world cases
		// like `?p=5` appearing as a substring of `?p=599`, or `/slug/`
		// appearing as a substring of `/slug-extended/`.
		$short_post_id = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$short_url     = get_permalink( $short_post_id );
		$short_needle  = untrailingslashit( $short_url );

		// Build a fake linked URL whose un-slashed form starts with $short_needle
		// but is longer. The newsletter HTML below contains ONLY this colliding
		// URL — never $short_url itself — so a naive substring search would
		// false-positive and the boundary check must reject it.
		$colliding_linked_url = $short_needle . '99/';

		$newsletter_id = $this->factory->post->create( [ 'post_type' => 'newspack_nl_cpt' ] );
		update_post_meta( $newsletter_id, 'send_list_id', 'list_abc' );
		update_post_meta( $newsletter_id, 'newsletter_sent', time() );
		update_post_meta(
			$newsletter_id,
			'newspack_email_html',
			'<html><body><a href="' . esc_url( $colliding_linked_url ) . '">link</a></body></html>'
		);

		// Reader visits the short-post URL with email UTMs.
		$request_url = add_query_arg(
			[
				'utm_medium' => 'email',
				'utm_source' => 'list_abc',
			],
			$short_url
		);
		$this->go_to( $request_url );

		add_filter(
			'newspack_newsletters_access_is_valid_send_list_id',
			function( $valid, $list_id ) {
				return 'list_abc' === $list_id ? true : null;
			},
			10,
			2
		);

		$result = Newsletters_Access::process_utm_fallback_request( false );

		unset( $_GET['utm_medium'], $_GET['utm_source'] );
		$this->assertSame( 'invalid', $result['action'], 'slug-prefix collision must not grant bypass' );
	}

	/**
	 * Bug regression: the wc_memberships_is_post_public hook must be
	 * registered with accepted_args = 2.
	 */
	public function test_wc_memberships_filter_registered_with_two_accepted_args() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		// Re-init with the option flipped on so the conditional hook registration takes effect.
		Newsletters_Access::init();

		global $wp_filter;
		$found = false;
		foreach ( $wp_filter['wc_memberships_is_post_public']->callbacks[20] ?? [] as $cb ) {
			if ( is_array( $cb['function'] )
				&& $cb['function'][0] === Newsletters_Access::class
				&& $cb['function'][1] === 'filter_wc_memberships_is_post_public'
			) {
				$found = true;
				$this->assertSame( 2, $cb['accepted_args'], 'filter_wc_memberships_is_post_public must register accepted_args=2' );
			}
		}
		$this->assertTrue( $found, 'filter_wc_memberships_is_post_public must be registered on wc_memberships_is_post_public priority 20' );
	}

	/**
	 * Regression: filter_wc_memberships_is_post_public should not turn a
	 * `false` return from another callback into `true` simply by being
	 * registered. Without a bypass grant, the
	 * incoming value should pass through unchanged.
	 */
	public function test_wc_memberships_filter_passes_through_when_no_bypass() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		// Re-init to register the verification hooks under the conditional registration.
		Newsletters_Access::init();

		$this->assertFalse( Newsletters_Access::filter_wc_memberships_is_post_public( false, 123 ) );
		$this->assertTrue( Newsletters_Access::filter_wc_memberships_is_post_public( true, 123 ) );
	}

	/**
	 * Bug regression: append_signature_to_link() must NOT sign URLs that
	 * point to external domains. Appending the npnl token to a third-party
	 * URL would leak a replayable bypass credential into their server logs.
	 */
	public function test_append_signature_skips_external_urls() {
		$post = $this->factory->post->create_and_get(
			[
				'post_type' => 'newspack_nl_cpt',
			]
		);
		update_post_meta( $post->ID, 'newsletter_sent', time() );

		$external_url = 'https://nytimes.com/article/';
		$result       = Newsletters_Access::append_signature_to_link( $external_url, $external_url, $post );

		$this->assertSame( $external_url, $result, 'external URLs must not be signed' );
		$this->assertStringNotContainsString( 'npnl=', $result );
	}

	/**
	 * Bug regression: append_signature_to_link() must sign URLs whose
	 * host matches the site's home_url() host (first-party).
	 */
	public function test_append_signature_signs_first_party_urls() {
		$post = $this->factory->post->create_and_get(
			[
				'post_type' => 'newspack_nl_cpt',
			]
		);
		update_post_meta( $post->ID, 'newsletter_sent', time() );

		$home_host    = wp_parse_url( home_url(), PHP_URL_HOST );
		$internal_url = 'https://' . $home_host . '/some-article/';
		$result       = Newsletters_Access::append_signature_to_link( $internal_url, $internal_url, $post );

		$this->assertStringContainsString( 'npnl=', $result, 'first-party URLs must be signed' );
	}

	/**
	 * Bug regression: append_signature_to_link() must sign relative URLs
	 * (no host) since those resolve to the current site.
	 */
	public function test_append_signature_signs_relative_urls() {
		$post = $this->factory->post->create_and_get(
			[
				'post_type' => 'newspack_nl_cpt',
			]
		);
		update_post_meta( $post->ID, 'newsletter_sent', time() );

		$relative_url = '/some-article/';
		$result       = Newsletters_Access::append_signature_to_link( $relative_url, $relative_url, $post );

		$this->assertStringContainsString( 'npnl=', $result, 'relative URLs must be signed' );
	}

	/**
	 * Clean up the bypass-enabled option and the settings cache after every test
	 * so option state doesn't bleed between tests.
	 */
	public function tear_down() {
		delete_option( 'newspack_content_gate_newsletter_link_bypass_enabled' );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		// Remove any test-only list-validation filters so anonymous callbacks
		// added inside individual tests don't leak into subsequent tests.
		remove_all_filters( 'newspack_newsletters_access_is_valid_send_list_id' );

		// Flush the per-newsletter href object cache so entries from one test
		// don't bleed into the next.
		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( Newsletters_Access::HREFS_CACHE_GROUP );
		}

		// Reset the in-request UTM-verification memo.
		$memo_property = new \ReflectionProperty( Newsletters_Access::class, 'utm_verification_memo' );
		$memo_property->setAccessible( true );
		$memo_property->setValue( null, [] );

		// Belt-and-suspenders: clean superglobals so a failed assertion
		// in one test doesn't bleed into the next.
		unset(
			$_GET[ Newsletters_Access::QUERY_PARAM ],
			$_GET['utm_medium'],
			$_GET['utm_source']
		);

		// B3 transient cache cleanup — the 1-hour transient persists across
		// tests in object cache, so leftover cached newsletter IDs from one
		// test would silently grant 'verified' to another using the same
		// list_id.
		foreach ( [ 'list_abc', 'list_cache_test', 'list_populate_test', 'list_memo_test', 'fake_list_xyz' ] as $list_id ) {
			delete_transient( 'newspack_nl_access_list_' . md5( $list_id ) );
		}

		parent::tear_down();
	}

	/**
	 * Cache regression: find_recent_sent_newsletters_for_list must consult
	 * the 1-hour transient cache before running the meta_query. Once the
	 * transient is populated, subsequent calls return the cached IDs even
	 * if new newsletters were added in the meantime — which is the
	 * intended behavior (1-hour staleness for the UTM fallback path).
	 *
	 * Uses reflection to invoke the private method directly.
	 */
	public function test_find_recent_sent_newsletters_uses_transient_cache() {
		$reflection = new \ReflectionMethod( Newsletters_Access::class, 'find_recent_sent_newsletters_for_list' );
		$reflection->setAccessible( true );

		// Pre-populate the transient with a known sentinel value.
		$list_id   = 'list_cache_test';
		$cache_key = 'newspack_nl_access_list_' . md5( $list_id );
		set_transient( $cache_key, [ 99999 ], HOUR_IN_SECONDS );

		$result = $reflection->invoke( null, $list_id );

		// Should return the cached value, not query the DB (no posts exist for this list).
		$this->assertSame( [ 99999 ], $result, 'Transient cache must be consulted before the DB.' );

		delete_transient( $cache_key );
	}

	/**
	 * Cache regression: when no transient exists, the query runs and the
	 * result is stored in the transient for subsequent calls.
	 */
	public function test_find_recent_sent_newsletters_populates_transient_on_miss() {
		$list_id   = 'list_populate_test';
		$cache_key = 'newspack_nl_access_list_' . md5( $list_id );
		delete_transient( $cache_key );

		// Create a sent newsletter for this list.
		$newsletter_id = $this->factory->post->create( [ 'post_type' => 'newspack_nl_cpt' ] );
		update_post_meta( $newsletter_id, 'send_list_id', $list_id );
		update_post_meta( $newsletter_id, 'newsletter_sent', time() );

		$reflection = new \ReflectionMethod( Newsletters_Access::class, 'find_recent_sent_newsletters_for_list' );
		$reflection->setAccessible( true );
		$result = $reflection->invoke( null, $list_id );

		$this->assertContains( $newsletter_id, $result );

		// Transient should now be populated.
		$cached = get_transient( $cache_key );
		$this->assertIsArray( $cached );
		$this->assertContains( $newsletter_id, $cached );

		delete_transient( $cache_key );
	}

	/**
	 * Memo regression: find_matching_newsletter_for_url must memoize the
	 * (list_id, url) → matched_post decision so multiple restriction
	 * filter dispatches in the same request don't repeat the HTML scan.
	 */
	public function test_find_matching_newsletter_for_url_memoizes_result() {
		$list_id = 'list_memo_test';
		$post_id = $this->factory->post->create( [ 'post_type' => 'post' ] );
		$url     = get_permalink( $post_id );
		$this->create_sent_newsletter_with_link( $list_id, $url );

		// First call: populates memo.
		$reflection = new \ReflectionMethod( Newsletters_Access::class, 'find_matching_newsletter_for_url' );
		$reflection->setAccessible( true );
		$first = $reflection->invoke( null, $list_id, $url );
		$this->assertNotNull( $first );

		// Inspect the memo property to confirm it was populated.
		$memo_property = new \ReflectionProperty( Newsletters_Access::class, 'utm_verification_memo' );
		$memo_property->setAccessible( true );
		$memo = $memo_property->getValue();
		$this->assertArrayHasKey( $list_id . '|' . $url, $memo );

		// Reset the memo and re-populate the transient with a sentinel value to prove
		// the memo (when populated) short-circuits before the candidate scan.
		$memo_property->setValue( null, [ $list_id . '|' . $url => 12345 ] );
		$second = $reflection->invoke( null, $list_id, $url );
		$this->assertSame( 12345, $second, 'Memo must short-circuit the candidate scan.' );

		// Cleanup.
		$memo_property->setValue( null, [] );
		delete_transient( 'newspack_nl_access_list_' . md5( $list_id ) );
	}

	/**
	 * Test that process_inbound_request() returns 'disabled' when the bypass
	 * setting is turned off, even with a valid token present.
	 */
	public function test_handle_inbound_short_circuits_when_setting_disabled() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 0, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		$post_id = $this->create_newsletter( time() );
		$_GET[ Newsletters_Access::QUERY_PARAM ] = Newsletters_Access::sign( $post_id );
		$result = Newsletters_Access::process_inbound_request( false );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		$this->assertSame( 'disabled', $result['action'] );
	}

	/**
	 * Cache-invalidation regression: get_linked_post_ids_for_newsletter must
	 * return a fresh result after newspack_email_html post meta is updated.
	 * If the cache isn't invalidated, a stale entry would grant bypass for
	 * links that are no longer in the newsletter's email HTML.
	 *
	 * Exercises the meta-update path (added/updated_post_meta hooks), which
	 * is the realistic mutation surface — sender-side code persists
	 * newsletter HTML via bare update_post_meta(), and update_post_meta
	 * does NOT fire clean_post_cache in WP core.
	 */
	public function test_email_html_cache_invalidates_on_newsletter_update() {
		// The cache-invalidation hooks only register when bypass is enabled,
		// so flip the toggle on and re-init like other tests in this class.
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		Newsletters_Access::init();

		$linked_post_id = $this->factory->post->create();
		$newsletter_id  = $this->factory->post->create( [ 'post_type' => 'newspack_nl_cpt' ] );
		update_post_meta( $newsletter_id, 'newspack_email_html', '<a href="' . esc_url( get_permalink( $linked_post_id ) ) . '">x</a>' );

		// Prime the cache via reflection on the private method.
		$method = new \ReflectionMethod( Newsletters_Access::class, 'get_linked_post_ids_for_newsletter' );
		$method->setAccessible( true );
		$primed = $method->invoke( null, $newsletter_id );
		$this->assertContains( $linked_post_id, $primed, 'Initial cache must contain the linked post ID.' );

		// Update the meta — the updated_post_meta hook on
		// 'newspack_email_html' should flush the cache automatically.
		$other_post_id = $this->factory->post->create();
		update_post_meta( $newsletter_id, 'newspack_email_html', '<a href="' . esc_url( get_permalink( $other_post_id ) ) . '">y</a>' );

		$refreshed = $method->invoke( null, $newsletter_id );
		$this->assertNotContains( $linked_post_id, $refreshed, 'Stale post ID must be absent after meta update.' );
		$this->assertContains( $other_post_id, $refreshed, 'Updated post ID must appear after meta update.' );
	}

	/**
	 * The meta-update invalidation hook must IGNORE post-meta changes on
	 * keys other than newspack_email_html — invalidating on every meta
	 * mutation would defeat the cache.
	 */
	public function test_email_html_cache_only_invalidates_on_relevant_meta_key() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		Newsletters_Access::init();

		$linked_post_id = $this->factory->post->create();
		$newsletter_id  = $this->factory->post->create( [ 'post_type' => 'newspack_nl_cpt' ] );
		update_post_meta( $newsletter_id, 'newspack_email_html', '<a href="' . esc_url( get_permalink( $linked_post_id ) ) . '">x</a>' );

		$method = new \ReflectionMethod( Newsletters_Access::class, 'get_linked_post_ids_for_newsletter' );
		$method->setAccessible( true );
		$method->invoke( null, $newsletter_id );

		// Mutate an unrelated meta key — should NOT invalidate the href cache.
		update_post_meta( $newsletter_id, 'unrelated_meta_key', 'something-else' );

		$still_cached = wp_cache_get( $newsletter_id, Newsletters_Access::HREFS_CACHE_GROUP );
		$this->assertIsArray( $still_cached, 'Cache entry must survive an unrelated meta update.' );
		$this->assertContains( $linked_post_id, $still_cached, 'Cached IDs must still include the original linked post.' );
	}

	/**
	 * Test that append_signature_to_link() signs newsletter links regardless of
	 * the bypass-enabled setting, so toggling the setting on later activates
	 * bypass for recently distributed campaigns.
	 */
	public function test_signing_happens_even_when_setting_disabled() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 0, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		$post = $this->factory->post->create_and_get( [ 'post_type' => 'newspack_nl_cpt' ] );
		$url  = home_url( '/article/' );
		$result = Newsletters_Access::append_signature_to_link( $url, $url, $post );
		$this->assertStringContainsString( 'npnl=', $result );
	}

	/**
	 * Test that process_inbound_request() proceeds to verification when the
	 * bypass setting is enabled and a valid token is present.
	 */
	public function test_handle_inbound_proceeds_when_setting_enabled() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		$post_id = $this->create_newsletter( time() );
		$_GET[ Newsletters_Access::QUERY_PARAM ] = Newsletters_Access::sign( $post_id );
		$result = Newsletters_Access::process_inbound_request( false );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ] );
		$this->assertSame( 'verified', $result['action'] );
	}

	/**
	 * Verify the UTM-fallback action is registered with the thin wrapper.
	 */
	public function test_wp_action_registered_with_thin_wrapper() {
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		// Re-init with the option flipped on so the conditional hook registration takes effect.
		Newsletters_Access::init();

		global $wp_filter;
		$found = false;
		foreach ( $wp_filter['wp']->callbacks[10] ?? [] as $cb ) {
			if ( is_array( $cb['function'] )
				&& $cb['function'][0] === Newsletters_Access::class
				&& $cb['function'][1] === 'handle_utm_fallback_request_action'
			) {
				$found = true;
			}
		}
		$this->assertTrue( $found, 'handle_utm_fallback_request_action must be registered on wp priority 10' );
	}
}
