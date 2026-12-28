<?php
/**
 * Tests that a restricted post staged for a render with no loop is withheld.
 *
 * NPPD-2754: a template that produces the article's page by itself never fires
 * `the_post`, so nothing stages the gate and the body was served whole. The
 * WooCommerce email editor's front-end canvas is the case this covers.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;

/**
 * Restriction staged for a loopless render.
 *
 * @group content-gate
 */
class Test_Loopless_Gate_Render extends \WP_UnitTestCase {

	use Trait_Restriction_Cache_Test;

	/**
	 * Marker in the free opening, which the teaser shows.
	 */
	const FREE_MARKER = 'FREEOPENING';

	/**
	 * Marker behind the gate, which no anonymous render may show.
	 */
	const PAID_MARKER = 'PAIDBODY';

	/**
	 * Gate restricting every post.
	 *
	 * @var int
	 */
	private $gate_id;

	/**
	 * Layout the gate renders, with the default two visible paragraphs.
	 *
	 * @var int
	 */
	private $gate_layout_id;

	/**
	 * The feature constant is process-wide once defined.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * A published registration gate restricting all posts, and an anonymous reader.
	 */
	public function set_up() {
		parent::set_up();
		$this->gate_layout_id = Content_Gate::create_gate_layout( 'NPPD-2754 Layout' );
		$this->gate_id        = Content_Gate::create_gate( [ 'title' => 'NPPD-2754 Gate' ] );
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
					'gate_layout_id' => $this->gate_layout_id,
				],
			]
		);
		wp_set_current_user( 0 );
		$this->reset_restriction_cache();
		$this->reset_gate_render_state();
	}

	/**
	 * Teardown after tests.
	 */
	public function tear_down() {
		$this->reset_restriction_cache();
		$this->reset_gate_render_state();
		parent::tear_down();
	}

	/**
	 * Discard the request-scoped render state Content_Gate accumulates, which in
	 * production dies with the request but here would carry between cases.
	 */
	private function reset_gate_render_state() {
		foreach ( [ 'gate_rendered', 'is_gated', 'is_content_locked' ] as $flag ) {
			$flag_reflection = new \ReflectionProperty( Content_Gate::class, $flag );
			$flag_reflection->setAccessible( true );
			$flag_reflection->setValue( null, false );
		}
		foreach ( [ 'restricted_content', 'pending_gates', 'withheld_teasers', 'withheld_instances', 'article_restriction' ] as $store ) {
			$store_reflection = new \ReflectionProperty( Content_Gate::class, $store );
			$store_reflection->setAccessible( true );
			$store_reflection->setValue( null, [] );
		}
	}

	/**
	 * A post the gate restricts: two free paragraphs and one behind the gate.
	 *
	 * @param array $args Post arguments to override.
	 *
	 * @return int
	 */
	private function create_restricted_post( $args = [] ) {
		return $this->factory->post->create(
			array_merge(
				[
					'post_status'  => 'publish',
					'post_excerpt' => '',
					'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
				],
				$args
			)
		);
	}

	/**
	 * Render a post's body the way a loopless template does: the request is set up
	 * for a page, and the body goes through the content filters without any loop
	 * having run.
	 *
	 * Mirrors the email canvas, which reads `post_content` off the post object and
	 * hands it to 'the_content' itself.
	 *
	 * @param int $post_id Post to render.
	 *
	 * @return string
	 */
	private function render_without_loop( $post_id ) {
		$post = get_post( $post_id );

		// The gate's content filters resolve the staged entry from the post set up
		// when the pass starts, so the renderer sets it as the global first. The
		// canvas does exactly this before it applies the filter, which is what makes
		// the `?post=<id>` route work with another post queried.
		$backup          = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post;
		$rendered        = apply_filters( 'the_content', $post->post_content );
		$GLOBALS['post'] = $backup;

		return $rendered;
	}

	/**
	 * The body a loopless render serves is the teaser and the gate.
	 */
	public function test_staged_loopless_render_withholds_the_body() {
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );

		$this->assertTrue( Content_Gate::restrict_rendered_post( get_post( $post_id ) ) );

		$rendered = $this->render_without_loop( $post_id );
		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
		$this->assertStringContainsString( 'newspack-content-gate__inline-gate', $rendered );
	}

	/**
	 * Staging leaves `post_content` alone, because a loopless renderer reads it as
	 * the source it hands to 'the_content'. A teaser written there would go
	 * through the substitution a second time.
	 */
	public function test_staging_leaves_post_content_untouched() {
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );

		Content_Gate::restrict_rendered_post( get_post( $post_id ) );

		$this->assertStringContainsString( self::PAID_MARKER, get_post( $post_id )->post_content );
	}

	/**
	 * The canvas is reachable with `?post=<id>` on any singular URL, so the post
	 * being rendered need not be the queried one.
	 */
	public function test_staging_withholds_a_post_that_is_not_the_queried_one() {
		$queried_id    = $this->factory->post->create( [ 'post_type' => 'page' ] );
		$restricted_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $queried_id ) );

		$this->assertTrue( Content_Gate::restrict_rendered_post( get_post( $restricted_id ) ) );

		$rendered = $this->render_without_loop( $restricted_id );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
	}

	/**
	 * A post no gate restricts is served whole, and nothing is staged for it.
	 */
	public function test_staging_declines_an_unrestricted_post() {
		$page_id = $this->factory->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>' . self::PAID_MARKER . '</p><!-- /wp:paragraph -->',
			]
		);
		$this->go_to( get_permalink( $page_id ) );

		$this->assertFalse( Content_Gate::restrict_rendered_post( get_post( $page_id ) ) );
		$this->assertStringContainsString( self::PAID_MARKER, $this->render_without_loop( $page_id ) );
	}

	/**
	 * The once-per-request render lock is respected, so a gate already rendered in
	 * this request is not rendered a second time.
	 */
	public function test_staging_declines_once_the_gate_has_rendered() {
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );
		Content_Gate::mark_gate_as_rendered();

		$this->assertFalse( Content_Gate::restrict_rendered_post( get_post( $post_id ) ) );
	}

	/**
	 * Staging claims the once-per-request render lock, so a loop that runs later in
	 * the same request finds the gate staged and adds no second one.
	 *
	 * So the caller has to stage only when the loopless render follows. A request
	 * where it never happens keeps the lock, and `restrict_post()` then declines to
	 * stage for the post that does render, which would serve that post's
	 * restricted body whole. Editor_Bootstrap in newspack-newsletters stages last
	 * on `template_include`, and only for the canvas template, for this reason.
	 */
	public function test_staging_claims_the_render_lock() {
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );

		$this->assertFalse( Content_Gate::has_rendered(), 'Nothing may hold the lock before staging.' );
		$this->assertTrue( Content_Gate::restrict_rendered_post( get_post( $post_id ) ) );
		$this->assertTrue( Content_Gate::has_rendered(), 'Staging must claim the lock.' );

		// A loop after the staging serves what the staging left, so holding the lock
		// never leaves this post ungated.
		$rendered = $this->render_with_loop( $post_id );
		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
		$this->assertStringContainsString( 'newspack-content-gate__inline-gate', $rendered );
	}

	/**
	 * Render a post's body the way the theme does, through a real loop.
	 *
	 * @param int $post_id Post to render.
	 *
	 * @return string
	 */
	private function render_with_loop( $post_id ) {
		$this->go_to( get_permalink( $post_id ) );

		$rendered = '';
		while ( have_posts() ) {
			the_post();
			$rendered .= apply_filters( 'the_content', get_post( $post_id )->post_content );
		}

		return $rendered;
	}

	/**
	 * A reader the gate lets through gets the whole body.
	 */
	public function test_staging_declines_for_an_entitled_reader() {
		$post_id = $this->create_restricted_post();
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'subscriber' ] ) );
		$this->reset_restriction_cache();
		$this->go_to( get_permalink( $post_id ) );

		$this->assertFalse( Content_Gate::restrict_rendered_post( get_post( $post_id ) ) );
		$this->assertStringContainsString( self::PAID_MARKER, $this->render_without_loop( $post_id ) );
	}

	/**
	 * An overlay layout has nowhere to go on this path: the canvas calls no
	 * footer, and the block-theme injection checks the render lock this staging
	 * step has already claimed. So it renders in the one slot the render has.
	 */
	public function test_staging_renders_an_overlay_layout_inline() {
		update_post_meta( $this->gate_layout_id, 'style', 'overlay' );
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );

		$this->assertTrue( Content_Gate::restrict_rendered_post( get_post( $post_id ) ) );

		$rendered = $this->render_without_loop( $post_id );
		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
		$this->assertStringContainsString( 'newspack-content-gate__inline-gate', $rendered );

		// The fade is an inline-layout control, so a forced overlay layout must not
		// carry it: the gradient is hardcoded white and absolutely positioned.
		$this->assertStringNotContainsString( 'linear-gradient', $rendered );
	}

	/**
	 * Off this path an overlay layout still declines the inline slot, which is
	 * what keeps the overlay from printing twice on a theme render.
	 */
	public function test_an_overlay_layout_declines_the_inline_slot_by_default() {
		update_post_meta( $this->gate_layout_id, 'style', 'overlay' );
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame( '', Content_Gate::get_inline_gate_html( $post_id ) );
	}
}
