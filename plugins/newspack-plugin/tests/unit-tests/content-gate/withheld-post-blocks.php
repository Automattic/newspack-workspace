<?php
/**
 * Tests that blocks which print a listed post's stored content directly show no
 * more of a restricted post than any other listing does.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Content_Restriction_Control;
use Newspack\Metering;
use Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;
use Newspack\Withheld_Post_Blocks;

/**
 * Latest Posts, Footnotes and the YouTube playlist.
 *
 * @group content-gate
 */
class Test_Withheld_Post_Blocks extends \WP_UnitTestCase {

	use Trait_Restriction_Cache_Test;

	const LATEST_POSTS_FULL = '<!-- wp:latest-posts {"displayPostContent":true,"displayPostContentRadio":"full_post"} /-->';

	/**
	 * The gate on every post.
	 *
	 * @var int
	 */
	private $gate_id;

	/**
	 * The restricted post.
	 *
	 * @var int
	 */
	private $restricted_id;

	/**
	 * The post open to everyone.
	 *
	 * @var int
	 */
	private $public_id;

	/**
	 * A registration gate on every post, one restricted post, and one exempt post.
	 * Each has a footnote and a video. The reader is anonymous.
	 */
	public function set_up() {
		parent::set_up();
		$this->gate_id = Content_Gate::create_gate( [ 'title' => 'Gate' ] );
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'status'        => 'publish',
				'priority'      => 0,
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'registration'  => [
					'active'         => true,
					'gate_layout_id' => Content_Gate::create_gate_layout( 'Layout' ),
				],
			]
		);
		$this->restricted_id = $this->create_post( 'GATED' );
		$this->public_id     = $this->create_post( 'OPEN' );
		update_post_meta( $this->public_id, Content_Restriction_Control::IS_EXEMPT_META_KEY, true );

		wp_set_current_user( 0 );
		$this->reset_request_state();
	}

	/**
	 * Discard what the request accumulated.
	 */
	public function tear_down() {
		$this->reset_request_state();
		parent::tear_down();
	}

	/**
	 * Reset the state that ends with the request in production.
	 */
	private function reset_request_state() {
		$this->reset_restriction_cache();
		$defaults = [
			'gate_rendered'       => false,
			'is_gated'            => false,
			'is_content_locked'   => false,
			'restricted_content'  => [],
			'pending_gates'       => [],
			'content_posts'       => [],
			'withheld_teasers'    => [],
			'withheld_instances'  => [],
			'article_restriction' => [],
		];
		foreach ( $defaults as $property => $value ) {
			$property_reflection = new \ReflectionProperty( Content_Gate::class, $property );
			$property_reflection->setAccessible( true );
			$property_reflection->setValue( null, $value );
		}
	}

	/**
	 * A post with two opening paragraphs, a third one, a video and a footnote.
	 *
	 * @param string $marker Word that starts each of the post's marked parts.
	 * @return int
	 */
	private function create_post( $marker ) {
		$post_id = self::factory()->post->create(
			[
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph --><p>{$marker}-OPENING</p><!-- /wp:paragraph -->"
					. '<!-- wp:paragraph --><p>Second paragraph.</p><!-- /wp:paragraph -->'
					. "<!-- wp:paragraph --><p>{$marker}-REST</p><!-- /wp:paragraph -->"
					. "<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v={$marker}-VIDEO\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} /-->"
					. '<!-- wp:footnotes /-->',
			]
		);
		update_post_meta( $post_id, 'footnotes', wp_json_encode( [ [ 'id' => "note-$marker", 'content' => "{$marker}-FOOTNOTE" ] ] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		return $post_id;
	}

	/**
	 * Listings show a restricted post's opening, to every reader. The post itself
	 * is where a reader with access gets the rest.
	 */
	public function test_latest_posts_shows_the_opening_of_a_restricted_post_and_the_whole_of_a_public_one() {
		$anonymous = do_blocks( self::LATEST_POSTS_FULL );

		$this->assertStringContainsString( 'GATED-OPENING', $anonymous );
		$this->assertStringNotContainsString( 'GATED-REST', $anonymous );
		$this->assertStringNotContainsString( 'GATED-FOOTNOTE', $anonymous );
		$this->assertStringContainsString( 'OPEN-REST', $anonymous );
		$this->assertStringNotContainsString( 'password protected', $anonymous );

		$this->reset_request_state();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertFalse( Content_Gate::is_post_restricted( $this->restricted_id ), 'Setup: this reader has access.' );
		$this->assertStringNotContainsString( 'GATED-REST', do_blocks( self::LATEST_POSTS_FULL ) );
	}

	/**
	 * WordPress before 7.1 walks the query's results and prints each body as
	 * stored, without setting the post up.
	 */
	public function test_latest_posts_before_wordpress_7_1() {
		$render_like_7_0 = function () {
			$query  = new \WP_Query();
			$output = '';
			foreach ( $query->query( [ 'post_status' => 'publish' ] ) as $listed_post ) {
				$body = html_entity_decode( $listed_post->post_content, ENT_QUOTES );
				if ( post_password_required( $listed_post ) ) {
					$body = __( 'This content is password protected.' ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core's string.
				}
				$output .= wp_kses_post( $body );
			}
			return $output;
		};
		$args   = Withheld_Post_Blocks::register_block_type_args( [ 'render_callback' => $render_like_7_0 ], 'core/latest-posts' );
		$output = $args['render_callback'](
			[
				'displayPostContent'      => true,
				'displayPostContentRadio' => 'full_post',
			]
		);

		$this->assertStringContainsString( 'GATED-OPENING', $output );
		$this->assertStringNotContainsString( 'GATED-REST', $output );
		$this->assertStringContainsString( 'OPEN-REST', $output );
	}

	/**
	 * Core's own notice still stands in for a post with a password.
	 */
	public function test_latest_posts_leaves_password_protected_posts_to_core() {
		wp_update_post(
			[
				'ID'            => $this->restricted_id,
				'post_password' => 'secret',
			]
		);
		$output = do_blocks( self::LATEST_POSTS_FULL );

		$this->assertStringContainsString( 'This content is password protected.', $output );
		$this->assertStringNotContainsString( 'GATED-OPENING', $output );
	}

	/**
	 * A post's body can hold a list that includes the post, and that list builds
	 * the post's teaser again while the first build is running.
	 */
	public function test_latest_posts_with_posts_that_list_themselves() {
		foreach ( [ $this->public_id, $this->restricted_id ] as $post_id ) {
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => get_post( $post_id )->post_content . self::LATEST_POSTS_FULL . $this->get_footnotes_listing(),
				]
			);
		}

		foreach ( [ 'first listing', 'second listing in the same request' ] as $listing ) {
			$output = do_blocks( self::LATEST_POSTS_FULL );
			$this->assertStringContainsString( 'OPEN-REST', $output, $listing );
			$this->assertStringContainsString( 'GATED-OPENING', $output, $listing );
			$this->assertStringNotContainsString( 'GATED-REST', $output, $listing );
		}
	}

	/**
	 * Before WordPress 7.1 the block never sets a listed post up, so its teaser is
	 * built while the page holding the block is the current post.
	 */
	public function test_teaser_built_while_another_post_is_current() {
		$page_id = self::factory()->post->create( [ 'post_title' => 'Host page' ] );
		wp_update_post(
			[
				'ID'           => $this->restricted_id,
				'post_title'   => 'Restricted title',
				'post_content' => '<!-- wp:post-title /-->' . get_post( $this->restricted_id )->post_content . $this->get_footnotes_listing(),
			]
		);
		$this->reset_request_state();
		$GLOBALS['post'] = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for the page.

		foreach ( [ 'first listing', 'second listing in the same request' ] as $listing ) {
			$teaser = Content_Gate::get_teaser_outside_article( get_post( $this->restricted_id ) );
			$this->assertStringContainsString( 'GATED-OPENING', $teaser, $listing );
			$this->assertStringContainsString( 'Restricted title', $teaser, $listing );
			$this->assertStringNotContainsString( 'Host page', $teaser, $listing );
		}
		$this->assertSame( $page_id, get_the_ID(), 'The page is the current post again.' );
	}

	/**
	 * Code that runs between the loop setting a post up and the body, such as a
	 * title filter, finds the listing's version of the post. The block's answer to
	 * the password question must not reach the gate, which would then leave it out.
	 */
	public function test_latest_posts_loop_still_withholds_the_post_it_sets_up() {
		if ( ! function_exists( '_wp_apply_block_content_filters' ) ) {
			$this->markTestSkipped( 'Latest Posts sets posts up from WordPress 7.1.' );
		}
		$bodies = '';
		add_filter(
			'the_title',
			function ( $title ) use ( &$bodies ) {
				$bodies .= get_post()->post_content;
				return $title;
			}
		);
		do_blocks( self::LATEST_POSTS_FULL );

		$this->assertStringContainsString( 'GATED-OPENING', $bodies );
		$this->assertStringNotContainsString( 'GATED-REST', $bodies );
	}

	/**
	 * Footnotes belong to the body: a listing shows a public post's only, and a
	 * reader with access gets a restricted post's on the post itself.
	 */
	public function test_footnotes_of_a_restricted_post_stay_with_its_body() {
		$listing = do_blocks( $this->get_footnotes_listing() );
		$this->assertStringNotContainsString( 'GATED-FOOTNOTE', $listing );
		$this->assertStringContainsString( 'OPEN-FOOTNOTE', $listing );

		$this->assertStringNotContainsString( 'GATED-FOOTNOTE', $this->render_article() );

		$this->reset_request_state();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 2, substr_count( $this->render_article(), 'GATED-FOOTNOTE' ), 'In the body, and from the template below it.' );

		$this->reset_request_state();
		$this->go_to( home_url( '/' ) );
		$rest_post = rest_do_request( '/wp/v2/posts/' . $this->restricted_id )->get_data();
		$this->assertStringContainsString( 'GATED-FOOTNOTE', $rest_post['content']['rendered'], 'The body as REST serves it, which no loop sets up.' );
	}

	/**
	 * A listing inside the article shows no footnotes either, and the teaser it
	 * builds there is the one every reader gets.
	 */
	public function test_listing_inside_the_article_leaves_out_its_footnotes() {
		wp_update_post(
			[
				'ID'           => $this->restricted_id,
				'post_content' => '<!-- wp:paragraph --><p>GATED-OPENING</p><!-- /wp:paragraph --><!-- wp:footnotes /-->'
					. '<!-- wp:paragraph --><p>Second paragraph.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>GATED-REST</p><!-- /wp:paragraph -->'
					. self::LATEST_POSTS_FULL . $this->get_footnotes_listing(),
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 2, substr_count( $this->render_article(), 'GATED-FOOTNOTE' ), 'In the body, and from the template below it.' );

		$this->reset_request_state();
		wp_set_current_user( 0 );
		$listing = do_blocks( self::LATEST_POSTS_FULL );
		$this->assertStringContainsString( 'GATED-OPENING', $listing );
		$this->assertStringNotContainsString( 'GATED-FOOTNOTE', $listing );
	}

	/**
	 * An anonymous reader's metered views are counted in the browser, which can
	 * lock the body but not a block the template prints beside it.
	 */
	public function test_footnotes_beside_a_body_the_browser_may_lock() {
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'registration' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 1,
						'period'  => 'month',
					],
				],
			]
		);
		$this->reset_request_state();
		$page = $this->render_article();
		$this->assertTrue( Metering::is_frontend_metering(), 'Setup: the browser counts this view.' );

		$this->assertSame( 1, substr_count( $page, 'GATED-FOOTNOTE' ), 'In the body only.' );
	}

	/**
	 * A Query Loop that prints each post's footnotes.
	 *
	 * @return string
	 */
	private function get_footnotes_listing() {
		return '<!-- wp:query {"query":{"perPage":10,"postType":"post"}} --><!-- wp:post-template --><!-- wp:footnotes /--><!-- /wp:post-template --><!-- /wp:query -->';
	}

	/**
	 * Render the restricted post's page, with a Footnotes block in the template
	 * after the body.
	 *
	 * @return string
	 */
	private function render_article() {
		$this->go_to( get_permalink( $this->restricted_id ) );
		the_post();
		return apply_filters( 'the_content', get_the_content() ) . do_blocks( '<!-- wp:footnotes /-->' );
	}

	/**
	 * The playlist plays videos from public posts only.
	 */
	public function test_youtube_playlist_leaves_out_videos_from_restricted_posts() {
		$videos = implode( ' ', newspack_blocks_get_video_playlist_videos( [] ) );

		$this->assertStringContainsString( 'OPEN-VIDEO', $videos );
		$this->assertStringNotContainsString( 'GATED-VIDEO', $videos );
	}
}
