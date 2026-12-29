<?php
/**
 * Tests for RSS feed content restriction.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Content_Gate_Advanced_Settings;

/**
 * Tests for RSS feed content restriction.
 */
class Test_Advanced_Settings extends \WP_UnitTestCase {

	/**
	 * Gate ID.
	 *
	 * @var int
	 */
	protected $gate_id;

	/**
	 * Restricted post ID.
	 *
	 * @var int
	 */
	protected $restricted_post_id;

	/**
	 * Unrestricted post ID.
	 *
	 * @var int
	 */
	protected $unrestricted_post_id;

	/**
	 * Long body used for posts so paragraph truncation has something to work with.
	 *
	 * @var string
	 */
	protected $long_content = '<p>Paragraph one.</p><p>Paragraph two.</p><p>Paragraph three.</p><p>Paragraph four.</p><p>Paragraph five.</p>';

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		// Create a published gate that restricts all posts by post type.
		$this->gate_id = Content_Gate::create_gate( [ 'title' => 'Feed Test Gate' ] );
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'title'         => 'Feed Test Gate',
				'status'        => 'publish',
				'priority'      => 0,
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'registration'  => [
					'active'               => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
					'require_verification' => false,
					'gate_id'              => 0,
				],
			]
		);

		$this->restricted_post_id   = $this->factory->post->create( [ 'post_content' => $this->long_content ] );
		$this->unrestricted_post_id = $this->factory->post->create(
			[
				'post_type'    => 'page',
				'post_content' => $this->long_content,
			]
		);

		// Ensure restrict_feeds is on (default is 1).
		update_option( Content_Gate_Advanced_Settings::OPTION_PREFIX . 'restrict_feeds', 1 );

		// Reset cached settings so the option change takes effect.
		Content_Gate_Advanced_Settings::reset_cache();
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		foreach ( Content_Gate::get_gates() as $gate ) {
			wp_delete_post( $gate['id'], true );
		}
		wp_delete_post( $this->restricted_post_id, true );
		wp_delete_post( $this->unrestricted_post_id, true );

		delete_option( Content_Gate_Advanced_Settings::OPTION_PREFIX . 'restrict_feeds' );
		delete_option( Content_Gate_Advanced_Settings::OPTION_PREFIX . 'feed_restriction_mode' );
		Content_Gate_Advanced_Settings::reset_cache();

		parent::tear_down();
	}

	/**
	 * With no stored mode, the feed restriction mode defaults to "truncate":
	 * restricted items stay in the feed with the gate teaser rather than being
	 * dropped.
	 */
	public function test_feed_restriction_mode_defaults_to_truncate() {
		$settings = Content_Gate_Advanced_Settings::get_settings();
		$this->assertSame( 'truncate', $settings['feed_restriction_mode'] );
	}

	/**
	 * An unknown or corrupt stored mode is normalized back to the truncate default
	 * rather than silently disabling feed restriction.
	 */
	public function test_invalid_feed_restriction_mode_falls_back_to_truncate() {
		$updated = Content_Gate_Advanced_Settings::update_settings( [ 'feed_restriction_mode' => 'nonsense' ] );
		$this->assertSame( 'truncate', $updated['feed_restriction_mode'] );
	}

	/**
	 * A valid mode round-trips through update/get.
	 */
	public function test_feed_restriction_mode_persists() {
		$updated = Content_Gate_Advanced_Settings::update_settings( [ 'feed_restriction_mode' => 'truncate' ] );
		$this->assertSame( 'truncate', $updated['feed_restriction_mode'] );
		$this->assertSame( 'truncate', Content_Gate_Advanced_Settings::get_settings()['feed_restriction_mode'] );
	}

	/**
	 * When restrict_feeds is enabled, the_content_feed is truncated for a gated post.
	 */
	public function test_feed_content_is_truncated_for_restricted_post() {
		global $post;
		$post = get_post( $this->restricted_post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$filtered = apply_filters( 'the_content_feed', $this->long_content, 'rss2' );

		wp_reset_postdata();

		$this->assertNotEquals( $this->long_content, $filtered, 'Feed content should be truncated for a restricted post' );
		$this->assertStringNotContainsString( 'Paragraph five', $filtered, 'Truncated content should not contain later paragraphs' );
	}

	/**
	 * When restrict_feeds is enabled, the_excerpt_rss is truncated for a gated post.
	 */
	public function test_feed_excerpt_is_truncated_for_restricted_post() {
		global $post;
		$post = get_post( $this->restricted_post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$filtered = apply_filters( 'the_excerpt_rss', $this->long_content );

		wp_reset_postdata();

		$this->assertNotEquals( $this->long_content, $filtered, 'Feed excerpt should be truncated for a restricted post' );
		$this->assertStringNotContainsString( 'Paragraph five', $filtered, 'Truncated excerpt should not contain later paragraphs' );
	}

	/**
	 * When restrict_feeds is disabled, the_content_feed is unmodified.
	 */
	public function test_feed_content_is_not_truncated_when_restrict_feeds_is_off() {
		update_option( Content_Gate_Advanced_Settings::OPTION_PREFIX . 'restrict_feeds', 0 );
		Content_Gate_Advanced_Settings::reset_cache();

		global $post;
		$post = get_post( $this->restricted_post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$filtered = apply_filters( 'the_content_feed', $this->long_content, 'rss2' );

		wp_reset_postdata();

		$this->assertEquals( $this->long_content, $filtered, 'Feed content should be unmodified when restrict_feeds is disabled' );
	}

	/**
	 * When restrict_feeds is disabled, the_excerpt_rss is unmodified.
	 */
	public function test_feed_excerpt_is_not_truncated_when_restrict_feeds_is_off() {
		update_option( Content_Gate_Advanced_Settings::OPTION_PREFIX . 'restrict_feeds', 0 );
		Content_Gate_Advanced_Settings::reset_cache();

		global $post;
		$post = get_post( $this->restricted_post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$filtered = apply_filters( 'the_excerpt_rss', $this->long_content );

		wp_reset_postdata();

		$this->assertEquals( $this->long_content, $filtered, 'Feed excerpt should be unmodified when restrict_feeds is disabled' );
	}

	/**
	 * Content for a non-restricted post is not truncated in feeds.
	 */
	public function test_feed_content_is_not_truncated_for_unrestricted_post() {
		// Make the unrestricted post the current post in the loop.
		global $post;
		$post = get_post( $this->unrestricted_post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$filtered = apply_filters( 'the_content_feed', $this->long_content, 'rss2' );

		wp_reset_postdata();

		$this->assertEquals( $this->long_content, $filtered, 'Feed content should be unmodified for an unrestricted post' );
	}

	/**
	 * Excerpt for a non-restricted post is not truncated in feeds.
	 */
	public function test_feed_excerpt_is_not_truncated_for_unrestricted_post() {
		global $post;
		$post = get_post( $this->unrestricted_post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$filtered = apply_filters( 'the_excerpt_rss', $this->long_content );

		wp_reset_postdata();

		$this->assertEquals( $this->long_content, $filtered, 'Feed excerpt should be unmodified for an unrestricted post' );
	}

	/**
	 * An integration that decides what feeds show can send the settings screen a
	 * reason. Anything but a sentence leaves the setting editable.
	 */
	public function test_an_integration_can_declare_that_the_feed_setting_has_no_effect() {
		$this->assertSame( '', $this->get_lock_reason_on_screen() );

		$declared = 'Feeds always include full articles.';
		$declare  = function () use ( &$declared ) {
			return $declared;
		};
		add_filter( 'newspack_content_gate_feed_restriction_locked', $declare );
		$this->assertSame( 'Feeds always include full articles.', $this->get_lock_reason_on_screen() );

		$declared = true;
		$this->assertSame( '', $this->get_lock_reason_on_screen() );
	}

	/**
	 * Read the lock reason from the data the Access Control screen receives.
	 *
	 * @return string
	 */
	private function get_lock_reason_on_screen() {
		// The page check and the script registration read the real request, which a test can't set.
		wp_register_script( 'newspack-wizards', '', [], '1.0', true );
		$wizard = $this->createPartialMock( \Newspack\Audience_Content_Gates::class, [ 'is_wizard_page' ] );
		$wizard->method( 'is_wizard_page' )->willReturn( true );
		$wizard->enqueue_scripts_and_styles();
		preg_match( '/var newspackAudienceContentGates = (.*);/', wp_scripts()->get_data( 'newspack-wizards', 'data' ), $matches );
		wp_deregister_script( 'newspack-wizards' );
		return json_decode( $matches[1], true )['feed_restriction_lock_reason'];
	}
}
