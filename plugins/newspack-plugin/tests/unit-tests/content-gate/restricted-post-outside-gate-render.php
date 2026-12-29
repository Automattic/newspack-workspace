<?php
/**
 * Tests that a restricted post's body stays withheld on every surface, not only
 * on its own URL.
 *
 * NPPD-2172: the gate render is staged on `the_post` for the queried singular
 * post alone, so a Query Loop or an auto-generated excerpt reached
 * `post_content` directly and published the paid body to anonymous readers.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Access_Rules;
use Newspack\Content_Gate;
use Newspack\Content_Restriction_Control;
use Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;

/**
 * Restriction outside the singular gate render.
 *
 * @group content-gate
 */
class Test_Restricted_Post_Outside_Gate_Render extends \WP_UnitTestCase {

	use Trait_Restriction_Cache_Test;

	/**
	 * Marker in the free part of the body, which a teaser may show.
	 */
	const FREE_MARKER = 'FREEOPENING';

	/**
	 * Marker behind the gate, which no anonymous surface may show.
	 */
	const PAID_MARKER = 'PAIDBODY';

	/**
	 * Slug of the access rule open_the_gate_to_the_current_request() registers.
	 */
	const REQUEST_RULE = 'test_request_scoped';

	/**
	 * Marker inside a block the gate shows only to readers who pass it, sitting in
	 * the free opening where a publisher would put a note for supporters.
	 */
	const MEMBER_MARKER = 'MEMBERONLY';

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
		$this->gate_layout_id = Content_Gate::create_gate_layout( 'NPPD-2172 Layout' );
		$this->gate_id        = Content_Gate::create_gate( [ 'title' => 'NPPD-2172 Gate' ] );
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
		$rules_reflection = new \ReflectionProperty( Access_Rules::class, 'rules' );
		$rules_reflection->setAccessible( true );
		$rules = $rules_reflection->getValue();
		unset( $rules[ self::REQUEST_RULE ] );
		$rules_reflection->setValue( null, $rules );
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
		// Deliberately unguarded: renaming one of these stores must fail the suite
		// loudly, not leave that state bleeding between cases while the tests stay
		// green. reset_restriction_cache() covers the Content_Restriction_Control
		// maps, which are a separate set; the loop below is what clears these.
		foreach ( [ 'restricted_content', 'pending_gates', 'content_posts', 'withheld_teasers', 'withheld_instances' ] as $store ) {
			$store_reflection = new \ReflectionProperty( Content_Gate::class, $store );
			$store_reflection->setAccessible( true );
			$store_reflection->setValue( null, [] );
		}
	}

	/**
	 * A post the gate restricts: two free paragraphs and one behind the gate.
	 *
	 * The free part is deliberately short, so an excerpt rebuilt from the body
	 * reaches the paid paragraph inside core's 55-word budget.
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
	 * A restricted post whose free opening holds a block only a reader who passes
	 * the gate may see.
	 *
	 * The block sits inside the two visible paragraphs, so it reaches the teaser
	 * for any reader the build answers to. A second free line follows it, so that
	 * the slice still stops short of the paid paragraph once the block is stripped
	 * for a reader who does not pass it.
	 *
	 * @param string|null $group_attributes JSON attributes for the gated group, for
	 *                                      a case needing a rule the gate's own
	 *                                      readers do not all fail.
	 *
	 * @return int
	 */
	private function create_post_with_member_only_block( $group_attributes = null ) {
		$group_attributes = $group_attributes ?? '{"newspackAccessControlMode":"gate","newspackAccessControlGateIds":[' . $this->gate_id . ']}';
		return $this->create_restricted_post(
			[
				'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:group ' . $group_attributes . ' --><div class="wp-block-group">'
					. '<!-- wp:paragraph --><p>' . self::MEMBER_MARKER . '</p><!-- /wp:paragraph -->'
					. '</div><!-- /wp:group -->'
					. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
			]
		);
	}

	/**
	 * Render a post's body the way a listing block does: a secondary query, its
	 * own `the_post`, then the content filters.
	 *
	 * @param int    $post_id   Post to render.
	 * @param string $post_type Post type to query.
	 *
	 * @return string
	 */
	private function render_in_secondary_loop( $post_id, $post_type = 'post' ) {
		$loop = new \WP_Query(
			[
				'post_type' => $post_type,
				'post__in'  => [ $post_id ],
			]
		);
		$rendered = '';
		while ( $loop->have_posts() ) {
			$loop->the_post();
			$rendered .= apply_filters( 'the_content', get_the_content() );
		}
		wp_reset_postdata();
		return $rendered;
	}

	/**
	 * A Query Loop showing post content must show no more than the article page
	 * shows an anonymous reader.
	 */
	public function test_body_is_withheld_in_a_secondary_loop() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );

		$rendered = $this->render_in_secondary_loop( $post_id );

		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered, 'A secondary loop must not publish the gated body.' );
		$this->assertStringContainsString( self::FREE_MARKER, $rendered, 'The free opening is still shown.' );
	}

	/**
	 * The gate itself belongs to the article page. Repeating its layout once per
	 * card would duplicate the registration form, and its element IDs, across the
	 * listing.
	 */
	public function test_a_secondary_loop_does_not_render_the_gate() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );

		$rendered = $this->render_in_secondary_loop( $post_id );

		$this->assertStringNotContainsString( 'newspack-content-gate__inline-gate', $rendered );
	}

	/**
	 * An unrestricted post is untouched, so the withholding cannot be read as
	 * "listings show teasers".
	 */
	public function test_an_unrestricted_post_renders_in_full_in_a_secondary_loop() {
		$page_id = $this->factory->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . '</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . '</p><!-- /wp:paragraph -->',
			]
		);
		$this->go_to( home_url( '/' ) );

		$rendered = $this->render_in_secondary_loop( $page_id, 'page' );

		$this->assertStringContainsString( self::PAID_MARKER, $rendered, 'The gate rules do not cover pages, so nothing is withheld.' );
	}

	/**
	 * An auto-generated excerpt is built from the teaser, not from the body. On an
	 * article with a short lede, core's 55-word budget otherwise reaches paid copy.
	 */
	public function test_auto_excerpt_stops_at_the_teaser() {
		$post_id = $this->create_restricted_post();

		$excerpt = get_the_excerpt( $post_id );

		$this->assertStringNotContainsString( self::PAID_MARKER, $excerpt, 'An auto-generated excerpt must not reach the gated body.' );
		$this->assertStringContainsString( self::FREE_MARKER, $excerpt, 'The free opening is still shown.' );
	}

	/**
	 * A hand-written excerpt is the author's own teaser and stays as written.
	 */
	public function test_manual_excerpt_survives_on_a_restricted_post() {
		$post_id = $this->create_restricted_post( [ 'post_excerpt' => 'Hand written.' ] );

		$excerpt = get_the_excerpt( $post_id );

		$this->assertStringContainsString( 'Hand written.', $excerpt );
		$this->assertStringNotContainsString( self::PAID_MARKER, $excerpt );
	}

	/**
	 * A restricted post opening with a captioned image, as a slideshow does.
	 *
	 * @return int
	 */
	private function create_restricted_post_with_caption() {
		return $this->create_restricted_post(
			[
				'post_content' => '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/a.jpg" alt=""/><figcaption>CAPTIONTEXT</figcaption></figure><!-- /wp:image -->'
					. '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
			]
		);
	}

	/**
	 * NPPM-3488: the teaser is rendered, so core's excerpt_remove_blocks() cannot
	 * drop the blocks it keeps out of an excerpt. Their text must not lead it.
	 */
	public function test_auto_excerpt_leaves_out_blocks_core_excludes() {
		$post_id = $this->create_restricted_post_with_caption();

		$excerpt = get_the_excerpt( $post_id );

		$this->assertStringNotContainsString( 'CAPTIONTEXT', $excerpt );
		$this->assertStringContainsString( self::FREE_MARKER, $excerpt );
		$this->assertStringContainsString( 'Second free line.', $excerpt, 'The excerpt keeps the whole free part.' );
	}

	/**
	 * The teaser renders some words differently from the post (footnote markers,
	 * curly quotes, entities). The excerpt still runs to the end of the free part.
	 */
	public function test_excerpt_keeps_footnoted_and_punctuated_free_text() {
		$post_id = $this->create_restricted_post(
			[
				'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' the reader\'s "budget"<sup data-fn="fn1" class="fn"><a href="#fn1" id="fn1-link">1</a></sup> passed &amp; closed.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
			]
		);
		$this->go_to( home_url( '/' ) );

		$loop = new \WP_Query( [ 'p' => $post_id ] );
		$loop->the_post();
		$post_content = $GLOBALS['post']->post_content;
		wp_reset_postdata();

		foreach ( [ get_the_excerpt( $post_id ), $post_content ] as $text ) {
			$this->assertStringContainsString( 'Second free line.', $text );
			$this->assertStringNotContainsString( self::PAID_MARKER, $text );
			$this->assertMatchesRegularExpression( '/passed (&amp;|&#038;|&) closed\./', $text, 'Punctuation in the free text is kept.' );
		}
	}

	/**
	 * A stripped shortcode's punctuation does not end the excerpt early, and stays
	 * in place as in core's excerpt: strip_shortcodes() leaves it on the post
	 * side, while the teaser renders the shortcode.
	 */
	public function test_shortcode_punctuation_does_not_end_the_excerpt() {
		add_shortcode(
			'np_test_year',
			static function () {
				return '2026';
			}
		);
		try {
			$post_id = $this->create_restricted_post(
				[
					'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' published in [np_test_year]. More free text.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
				]
			);
			$excerpt = get_the_excerpt( $post_id );
		} finally {
			remove_shortcode( 'np_test_year' );
		}

		$this->assertSame( self::FREE_MARKER . ' published in . More free text. Second free line.', $excerpt, 'Matches core, which leaves a stripped shortcode\'s punctuation in place.' );
	}

	/**
	 * A free part ending in a caption above the more tag does not let a gated
	 * body that opens with the caption's own words into the excerpt.
	 */
	public function test_excerpt_ends_at_the_free_text_before_a_trailing_caption() {
		update_post_meta( $this->gate_layout_id, 'use_more_tag', true );
		$post_id = $this->create_restricted_post(
			[
				'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.test/a.jpg" alt=""/><figcaption>The mayor speaks to the press at city hall.</figcaption></figure><!-- /wp:image -->'
					. '<!-- wp:more --><!--more--><!-- /wp:more -->'
					. '<!-- wp:paragraph --><p>The mayor speaks to the press at city hall, where ' . self::PAID_MARKER . ' begins.</p><!-- /wp:paragraph -->',
			]
		);

		$this->assertSame( self::FREE_MARKER . ' opening line.', get_the_excerpt( $post_id ) );
	}

	/**
	 * An overlay post whose free part holds no excerpt text gets no excerpt, as
	 * core gives none, rather than the ending on its own.
	 */
	public function test_overlay_excerpt_without_free_text_is_empty() {
		update_post_meta( $this->gate_layout_id, 'style', 'overlay' );
		update_post_meta( $this->gate_layout_id, 'visible_paragraphs', 1 );
		// A classic [caption] renders a paragraph of its own, so it is the one
		// paragraph the gate shows.
		$post_id = $this->create_restricted_post(
			[
				'post_content' => '[caption id="" align="alignnone" width="300"]<img src="https://example.test/a.jpg" width="300" height="200" /> CAPTIONTEXT[/caption]'
					. "\n\n" . self::PAID_MARKER . ' is behind the gate.',
			]
		);

		$teaser = Content_Gate::get_teaser_outside_article( get_post( $post_id ) );
		$this->assertStringContainsString( 'CAPTIONTEXT', $teaser, 'The caption is the whole free part, which is the premise of this test.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $teaser, 'The caption is the whole free part, which is the premise of this test.' );
		$this->assertSame( '', get_the_excerpt( $post_id ) );
	}

	/**
	 * A teaser that ends inside a container block takes the container's free
	 * inner blocks and stops where the teaser does.
	 */
	public function test_excerpt_stops_inside_a_container_block() {
		$post_id = $this->create_restricted_post(
			[
				'post_content' => '<!-- wp:group --><div class="wp-block-group">'
					. '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.test/a.jpg" alt=""/><figcaption>CAPTIONTEXT</figcaption></figure><!-- /wp:image -->'
					. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->'
					. '</div><!-- /wp:group -->',
			]
		);

		$this->assertSame( self::FREE_MARKER . ' opening line. Second free line.', get_the_excerpt( $post_id ) );
	}

	/**
	 * A block the teaser ends inside and that cannot be entered, such as Custom
	 * HTML holding several paragraphs, is left out rather than shown whole.
	 */
	public function test_excerpt_leaves_out_a_block_the_teaser_cuts_through() {
		$post_id = $this->create_restricted_post(
			[
				'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:html --><p>HTMLFREE line.</p><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:html -->',
			]
		);

		$this->assertSame( self::FREE_MARKER . ' opening line.', get_the_excerpt( $post_id ) );
	}

	/**
	 * A classic post has no blocks to cut at, so its paragraphs stand in for
	 * them, and a [caption] in the free part stays out as core leaves it out.
	 * The caption renders a paragraph of its own, so it is one of the two the
	 * gate shows.
	 */
	public function test_classic_post_excerpt_leaves_out_captions() {
		$post_id = $this->create_restricted_post(
			[
				'post_content' => '[caption id="" align="alignnone" width="300"]<img src="https://example.test/a.jpg" width="300" height="200" /> CAPTIONTEXT[/caption]'
					. "\n\n" . self::FREE_MARKER . " opening line.\n\n" . self::PAID_MARKER . ' is behind the gate.',
			]
		);

		$this->assertSame( self::FREE_MARKER . ' opening line.', get_the_excerpt( $post_id ) );
	}

	/**
	 * A block post that opens with a classic chunk, as imports leave behind, parses
	 * that chunk as one block of several paragraphs. The teaser counts the chunk's
	 * paragraphs like any others, so the excerpt takes the ones it shows.
	 */
	public function test_excerpt_takes_the_free_paragraphs_of_a_classic_chunk() {
		$post_id = $this->create_restricted_post(
			[
				'post_content' => '<p>' . self::FREE_MARKER . " opening line.</p>\n<p>Second free line.</p>\n<p>" . self::PAID_MARKER . " is behind the gate.</p>\n"
					. '<!-- wp:paragraph --><p>Closing paid line.</p><!-- /wp:paragraph -->',
			]
		);

		$this->assertSame( self::FREE_MARKER . ' opening line. Second free line.', get_the_excerpt( $post_id ) );
	}

	/**
	 * Invalid UTF-8 in the free part, such as a shortcode that cuts a multibyte
	 * character in half, still builds an excerpt.
	 */
	public function test_invalid_utf8_in_the_free_part_still_builds_an_excerpt() {
		add_shortcode(
			'np_test_bad_utf8',
			static function () {
				return substr( 'é', 0, 1 );
			}
		);
		try {
			$post_id = $this->create_restricted_post(
				[
					'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening [np_test_bad_utf8] line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
				]
			);
			$excerpt = get_the_excerpt( $post_id );
		} finally {
			remove_shortcode( 'np_test_bad_utf8' );
		}

		$this->assertStringStartsWith( self::FREE_MARKER, $excerpt );
		$this->assertStringNotContainsString( self::PAID_MARKER, $excerpt );
	}

	/**
	 * A post whose excerpt cannot be built falls back to the teaser's text rather
	 * than failing every page that lists it.
	 */
	public function test_a_failed_excerpt_build_falls_back_to_the_teaser() {
		$fail_the_build = static function () {
			throw new \RuntimeException( 'Simulated excerpt build failure.' );
		};
		add_filter( 'excerpt_allowed_wrapper_blocks', $fail_the_build );
		try {
			$excerpt = get_the_excerpt( $this->create_restricted_post() );
		} finally {
			remove_filter( 'excerpt_allowed_wrapper_blocks', $fail_the_build );
		}

		$this->assertSame( self::FREE_MARKER . ' opening line. Second free line.', $excerpt );
	}

	/**
	 * Homepage Posts builds its excerpt from a listing post's `post_content`, so
	 * that carries the excerpt's teaser, while the card's content render keeps the
	 * image.
	 */
	public function test_listing_post_content_leaves_out_blocks_core_excludes() {
		$post_id = $this->create_restricted_post_with_caption();
		$this->go_to( home_url( '/' ) );

		$loop = new \WP_Query( [ 'p' => $post_id ] );
		$loop->the_post();
		$post_content = $GLOBALS['post']->post_content;
		$rendered     = apply_filters( 'the_content', get_the_content() );
		wp_reset_postdata();

		$this->assertStringNotContainsString( 'CAPTIONTEXT', $post_content );
		$this->assertStringContainsString( self::FREE_MARKER, $post_content );
		$this->assertStringContainsString( 'CAPTIONTEXT', $rendered, 'The card itself still shows the image.' );
	}

	/**
	 * The overlay layout ends its teaser with an ellipsis. An excerpt ends with the
	 * site's own `excerpt_more` instead, and the page teaser keeps the ellipsis.
	 */
	public function test_overlay_excerpt_ends_with_excerpt_more() {
		update_post_meta( $this->gate_layout_id, 'style', 'overlay' );
		$post_id = $this->create_restricted_post();
		$more    = static function () {
			return ' MORELINK';
		};
		add_filter( 'excerpt_more', $more );

		$excerpt = get_the_excerpt( $post_id );
		remove_filter( 'excerpt_more', $more );

		$this->assertStringEndsWith( ' MORELINK', $excerpt );
		$this->assertStringNotContainsString( '[&hellip;]', $excerpt );
		$teaser = Content_Gate::get_teaser_outside_article( get_post( $post_id ) );
		$this->assertStringContainsString( '[…]', html_entity_decode( $teaser, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * In a loop the post's `post_content` already holds the excerpt text. The
	 * excerpt is built from the post itself, so the ending is not added twice.
	 */
	public function test_overlay_excerpt_in_a_loop_ends_once() {
		update_post_meta( $this->gate_layout_id, 'style', 'overlay' );
		$post_id = $this->create_restricted_post_with_caption();
		$more    = static function () {
			return ' MORELINK';
		};
		add_filter( 'excerpt_more', $more );
		$this->go_to( home_url( '/' ) );

		$loop = new \WP_Query( [ 'p' => $post_id ] );
		$loop->the_post();
		$excerpt = get_the_excerpt();
		wp_reset_postdata();
		remove_filter( 'excerpt_more', $more );

		$this->assertSame( 1, substr_count( $excerpt, 'MORELINK' ) );
		$this->assertStringNotContainsString( '[&hellip;]', $excerpt );
		$this->assertStringNotContainsString( 'CAPTIONTEXT', $excerpt );
		$this->assertStringContainsString( 'Second free line.', $excerpt );
	}

	/**
	 * The inline layout adds no ending to its teaser, and its excerpt gets none
	 * either while it stays under the excerpt length.
	 */
	public function test_inline_excerpt_gets_no_added_ending() {
		$post_id = $this->create_restricted_post();
		$more    = static function () {
			return ' MORELINK';
		};
		add_filter( 'excerpt_more', $more );

		$excerpt = get_the_excerpt( $post_id );
		remove_filter( 'excerpt_more', $more );

		$this->assertStringNotContainsString( 'MORELINK', $excerpt );
		$this->assertStringEndsWith( 'Second free line.', $excerpt );
	}

	/**
	 * Homepage Posts reads the overlay's ellipsis from `post_content`, as it did
	 * from the rendered teaser.
	 */
	public function test_listing_post_content_keeps_the_overlay_ellipsis() {
		update_post_meta( $this->gate_layout_id, 'style', 'overlay' );
		$post_id = $this->create_restricted_post_with_caption();
		$this->go_to( home_url( '/' ) );

		$loop = new \WP_Query( [ 'p' => $post_id ] );
		$loop->the_post();
		$post_content = $GLOBALS['post']->post_content;
		wp_reset_postdata();

		$this->assertStringContainsString( 'Second free line. [&hellip;]', $post_content );
		$this->assertStringNotContainsString( 'CAPTIONTEXT', $post_content );
	}

	/**
	 * The article page is unchanged: the body is replaced by the teaser and the
	 * gate renders once, not once per pass through the content filters.
	 */
	public function test_the_article_page_still_renders_its_gate() {
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );
		while ( have_posts() ) {
			the_post();
		}

		$rendered = apply_filters( 'the_content', get_post( $post_id )->post_content );

		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
		$this->assertSame( 1, substr_count( $rendered, 'newspack-content-gate__inline-gate' ), 'The article page renders exactly one gate.' );
	}

	/**
	 * A metered view spends the reader's allowance on the article they opened, so
	 * it answers for that article alone. Asked about any other post -- which is
	 * what a listing, or a REST collection, does -- the allowance is not theirs to
	 * spend and the restriction stands.
	 */
	public function test_metering_answers_only_for_the_article_being_read() {
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'registration' => [
					'active'         => true,
					'gate_layout_id' => $this->gate_layout_id,
					'metering'       => [
						'enabled' => true,
						'count'   => 1,
						'period'  => 'month',
					],
				],
			]
		);
		$metered_post_id = $this->create_restricted_post();
		$listed_post_id  = $this->create_restricted_post();
		$this->reset_restriction_cache();

		$this->go_to( get_permalink( $metered_post_id ) );
		while ( have_posts() ) {
			the_post();
		}
		$this->assertTrue( \Newspack\Metering::is_frontend_metering(), 'The metered article is readable, which is the premise of this test.' );

		$this->assertFalse( \Newspack\Metering::restrict_post( true, $metered_post_id ), 'The article the allowance was spent on is unlocked.' );
		$this->assertTrue( \Newspack\Metering::restrict_post( true, $listed_post_id ), 'Every other post stays restricted.' );
	}

	/**
	 * This path stands down in a feed, whatever the feed settings say.
	 *
	 * Feeds are restricted by Content_Gate_Advanced_Settings, on their own hooks
	 * and against a publisher-set mode that includes leaving items whole.
	 * Withholding here would override that choice with no way to switch it off.
	 */
	public function test_feed_rendering_is_left_to_the_feed_subsystem() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/?feed=rss2' ) );

		$rendered = $this->render_in_secondary_loop( $post_id );

		$this->assertStringContainsString( self::PAID_MARKER, $rendered, 'The feed subsystem decides what a feed item shows, not this path.' );
	}

	/**
	 * A listing rendered earlier in a feed request leaves the feed's items to the
	 * feed subsystem too.
	 *
	 * The Pugpig homepage feed in newspack-manager learns which posts to list by
	 * rendering the front page, with the feed flag off so its listing blocks
	 * draw. The teasers those listings stage last for the whole request, so the
	 * feed's own pass over the same posts must not be answered from them.
	 */
	public function test_a_listing_rendered_during_a_feed_request_leaves_feed_items_to_the_feed_subsystem() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/?feed=rss2' ) );

		$GLOBALS['wp_query']->is_feed = false;
		$listing                      = $this->render_in_secondary_loop( $post_id );
		$GLOBALS['wp_query']->is_feed = true;
		$this->assertStringNotContainsString( self::PAID_MARKER, $listing, 'The listing withholds the body, which is the premise of this test.' );

		$rendered = $this->render_in_secondary_loop( $post_id );

		$this->assertStringContainsString( self::PAID_MARKER, $rendered, 'A teaser staged by an earlier listing must not stand in for the feed item.' );
	}

	/**
	 * A `<!--more-->` tag at the very top of a post leaves no free preview.
	 *
	 * The tag is the author's own mark for where the free part ends, and at the
	 * top of the body that means "none of it" -- not the paragraph count that
	 * applies to a post carrying no tag at all.
	 */
	public function test_a_more_tag_at_the_top_leaves_no_free_preview() {
		// The threshold is a layout setting, so the layout has to carry it rather
		// than the assertion resting on what an unwritten meta key reads as.
		update_post_meta( $this->gate_layout_id, 'use_more_tag', true );
		$post_id = $this->factory->post->create(
			[
				'post_status'  => 'publish',
				'post_content' => '<!--more-->'
					. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . '</p><!-- /wp:paragraph -->',
			]
		);

		$teaser = Content_Gate::get_teaser_outside_article( get_post( $post_id ) );

		$this->assertStringNotContainsString( self::PAID_MARKER, $teaser );
		$this->assertSame( '', trim( wp_strip_all_tags( $teaser ) ) );
	}

	/**
	 * The body stays withheld even if the substitution filter never runs.
	 *
	 * A plugin that removes the filter would otherwise publish the full body: the
	 * chain is handed the unrestricted post, and nothing else in it withholds.
	 */
	public function test_a_removed_substitution_filter_still_withholds() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );

		remove_filter( 'the_content', [ Content_Gate::class, 'replace_restricted_content' ], Content_Gate::RESTRICTION_PRIORITY );
		try {
			$rendered = $this->render_in_secondary_loop( $post_id );
		} finally {
			add_filter( 'the_content', [ Content_Gate::class, 'replace_restricted_content' ], Content_Gate::RESTRICTION_PRIORITY );
		}

		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
	}

	/**
	 * The teaser is in hand for the filters that run between the substitution and
	 * the gate append, not only in the final output.
	 *
	 * Third-party integrations gate their own embeds on `the_content` at a high
	 * priority. Handing them the body and correcting it afterwards would leave
	 * those embeds ungated on a restricted post.
	 */
	public function test_filters_after_the_substitution_are_handed_the_teaser() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );

		$seen = null;
		$spy  = function ( $content ) use ( &$seen ) {
			$seen = $content;
			return $content;
		};
		add_filter( 'the_content', $spy, 99999 );
		try {
			$this->render_in_secondary_loop( $post_id );
		} finally {
			remove_filter( 'the_content', $spy, 99999 );
		}

		$this->assertNotNull( $seen, 'The spy ran.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $seen, 'A later filter is handed the teaser, not the body.' );
		$this->assertStringContainsString( self::FREE_MARKER, $seen );
	}

	/**
	 * The pages a reader needs in order to resolve a gate are never withheld,
	 * wherever they are rendered. Gating My Account hides the sign-in form the
	 * gate is asking the reader to use.
	 */
	public function test_pages_a_reader_needs_for_access_are_never_withheld() {
		$account_page_id = $this->factory->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>' . self::PAID_MARKER . '</p><!-- /wp:paragraph -->',
			]
		);
		update_option( 'woocommerce_myaccount_page_id', $account_page_id );
		// The gate covers pages too, so nothing but the exemption keeps this page open.
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post', 'page' ],
					],
				],
			]
		);
		$this->reset_restriction_cache();
		$this->reset_gate_render_state();

		$this->assertNotFalse( Content_Gate::is_post_restricted( $account_page_id ), 'The gate does restrict this page — the exemption is what keeps it readable.' );
		$this->assertNull( Content_Gate::get_teaser_outside_article( get_post( $account_page_id ) ), 'An exempt page is never withheld, wherever it is rendered.' );
	}

	/**
	 * A listing rendered before the article must not consume the once-per-request
	 * gate lock. Withholding a listed post is not a gate render, and treating it
	 * as one would leave the article below it ungated.
	 */
	public function test_a_listing_above_the_article_does_not_disarm_its_gate() {
		$article_id = $this->create_restricted_post();
		$listed_id  = $this->create_restricted_post();
		$this->go_to( get_permalink( $article_id ) );

		// A Query Loop in the header, rendered before the main loop runs.
		$this->render_in_secondary_loop( $listed_id );

		while ( have_posts() ) {
			the_post();
		}
		$rendered = apply_filters( 'the_content', get_post( $article_id )->post_content );

		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
		$this->assertSame( 1, substr_count( $rendered, 'newspack-content-gate__inline-gate' ), 'The article still renders its own gate.' );
	}

	/**
	 * One restricted post, one listing, one string — whoever is reading.
	 *
	 * This is the invariant the whole path rests on. Newspack's block cache keys
	 * rendered listing markup by block attributes and position, and the teaser
	 * behind it is cached under a key with no reader dimension, so anything that
	 * varies by reader is republished to whoever comes next. The subscriber goes
	 * first on purpose: they warm the shared teaser, and an editor and an
	 * anonymous visitor then read what they left.
	 */
	public function test_a_listing_renders_one_string_for_every_reader() {
		$post_id       = $this->create_post_with_member_only_block();
		$subscriber_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$editor_id     = $this->factory->user->create( [ 'role' => 'editor' ] );

		$rendered = [];
		foreach (
			[
				'subscriber' => $subscriber_id,
				'editor'     => $editor_id,
				'anonymous'  => 0,
			] as $reader => $user_id
		) {
			wp_set_current_user( $user_id );
			// The object cache survives this, which is the point: only the
			// request-scoped state goes, so each reader after the first is served
			// the teaser the subscriber's request built.
			$this->reset_restriction_cache();
			$this->reset_gate_render_state();
			\Newspack\Block_Visibility::reset_cache_for_tests();
			$this->go_to( home_url( '/' ) );
			if ( 'subscriber' === $reader ) {
				$this->assertFalse( Content_Gate::is_post_restricted( $post_id ), 'A logged-in reader passes this registration gate, which is the premise of this test.' );
			}
			$rendered[ $reader ] = $this->render_in_secondary_loop( $post_id );
		}
		wp_set_current_user( 0 );

		$this->assertStringNotContainsString( self::MEMBER_MARKER, $rendered['subscriber'], 'The teaser is built for the anonymous reader, so a members-only block never enters it.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered['anonymous'] );
		$this->assertSame( $rendered['subscriber'], $rendered['editor'], 'A listing render is the same string for every reader.' );
		$this->assertSame( $rendered['subscriber'], $rendered['anonymous'], 'A listing render is the same string for every reader.' );
	}

	/**
	 * The excerpt, like the teaser, is cut for the anonymous reader. For a member,
	 * a block hidden from members renders empty, so the group around it reads as
	 * free text alone and would be kept whole, paid text and all, in an excerpt
	 * cached for everyone.
	 */
	public function test_excerpt_cut_by_a_member_keeps_paid_text_out() {
		$post_id       = $this->create_restricted_post(
			[
				'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:group --><div class="wp-block-group">'
					. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
					. '<!-- wp:group {"newspackAccessControlMode":"gate","newspackAccessControlGateIds":[' . $this->gate_id . '],"newspackAccessControlVisibility":"hidden"} --><div class="wp-block-group">'
					. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->'
					. '</div><!-- /wp:group -->'
					. '</div><!-- /wp:group -->'
					. '<!-- wp:paragraph --><p>Closing paid line.</p><!-- /wp:paragraph -->',
			]
		);
		$subscriber_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );

		$excerpts = [];
		foreach ( [
			'subscriber' => $subscriber_id,
			'anonymous'  => 0,
		] as $reader => $user_id ) {
			wp_set_current_user( $user_id );
			$this->reset_restriction_cache();
			$this->reset_gate_render_state();
			\Newspack\Block_Visibility::reset_cache_for_tests();
			$excerpts[ $reader ] = get_the_excerpt( $post_id );
		}
		wp_set_current_user( 0 );

		$this->assertStringNotContainsString( self::PAID_MARKER, $excerpts['anonymous'] );
		$this->assertStringContainsString( 'Second free line.', $excerpts['anonymous'] );
	}

	/**
	 * A container a render filter empties is entered rather than kept whole: core's
	 * excerpt never renders the container itself, only its inner blocks, so the
	 * filter that emptied it would not apply there.
	 */
	public function test_excerpt_enters_a_container_that_renders_empty() {
		$empty_marked_group = static function ( $content, $block ) {
			return str_contains( $block['attrs']['className'] ?? '', 'np-test-emptied' ) ? '' : $content;
		};
		add_filter( 'render_block_core/group', $empty_marked_group, 10, 2 );
		try {
			$post_id = $this->create_restricted_post(
				[
					'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:group {"className":"np-test-emptied"} --><div class="wp-block-group np-test-emptied">'
						. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->'
						. '</div><!-- /wp:group -->'
						. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>Closing paid line.</p><!-- /wp:paragraph -->',
				]
			);
			$excerpt = get_the_excerpt( $post_id );
		} finally {
			remove_filter( 'render_block_core/group', $empty_marked_group, 10 );
		}

		$this->assertStringContainsString( self::FREE_MARKER, $excerpt, 'The cut starts at the opening paragraph, which is the premise of this test.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $excerpt );
	}

	/**
	 * A wrapper whose render filter hides part of it is compared one inner block at
	 * a time, as core's excerpt renders it, so the hidden block stays out.
	 */
	public function test_excerpt_leaves_out_a_block_a_wrapper_filter_hides() {
		$hide_marked_paragraph = static function ( $content ) {
			return preg_replace( '#<p[^>]*>HIDDENTEXT[^<]*</p>#', '', $content );
		};
		add_filter( 'render_block_core/group', $hide_marked_paragraph );
		try {
			$post_id = $this->create_restricted_post(
				[
					'post_content' => '<!-- wp:group --><div class="wp-block-group">'
						. '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>HIDDENTEXT line.</p><!-- /wp:paragraph -->'
						. '</div><!-- /wp:group -->'
						. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
				]
			);
			$excerpt = get_the_excerpt( $post_id );
		} finally {
			remove_filter( 'render_block_core/group', $hide_marked_paragraph );
		}

		$this->assertStringStartsWith( self::FREE_MARKER, $excerpt );
		$this->assertStringNotContainsString( 'HIDDENTEXT', $excerpt );
	}

	/**
	 * A post shown twice in one request — a Query Loop and a sidebar listing over
	 * the same posts — is withheld in both, with no state reset in between.
	 *
	 * Each loop is handed its own WP_Post instance, so staging the teaser once and
	 * returning early would leave the second instance carrying the body. A card
	 * that builds its own summary reads `post_content` directly, as
	 * the Content Loop block does.
	 */
	public function test_a_post_in_two_loops_is_withheld_in_both() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );

		$bodies = [];
		foreach ( [ 'query loop', 'sidebar listing' ] as $loop_name ) {
			$loop = new \WP_Query( [ 'post__in' => [ $post_id ] ] );
			while ( $loop->have_posts() ) {
				$loop->the_post();
				$bodies[ $loop_name ] = get_post()->post_content;
			}
			wp_reset_postdata();
		}

		$this->assertStringNotContainsString( self::PAID_MARKER, $bodies['query loop'] );
		$this->assertStringNotContainsString( self::PAID_MARKER, $bodies['sidebar listing'], 'The second loop over the same post is withheld too.' );
	}

	/**
	 * Editing the gate layout shortens the free preview, and the excerpt cut from
	 * it, at once.
	 *
	 * The teaser and the excerpt are cached across requests, and the layout
	 * settings that slice them live on the layout post's meta — editing them
	 * leaves the article's own modified time untouched, so the keys have to
	 * carry them.
	 */
	public function test_a_layout_edit_reshapes_the_teaser_at_once() {
		update_post_meta( $this->gate_layout_id, 'visible_paragraphs', 2 );
		$post_id = $this->create_restricted_post();

		$two_paragraphs         = Content_Gate::get_teaser_outside_article( get_post( $post_id ) );
		$two_paragraphs_excerpt = get_the_excerpt( $post_id );

		update_post_meta( $this->gate_layout_id, 'visible_paragraphs', 1 );
		$this->reset_restriction_cache();
		$this->reset_gate_render_state();

		$one_paragraph         = Content_Gate::get_teaser_outside_article( get_post( $post_id ) );
		$one_paragraph_excerpt = get_the_excerpt( $post_id );

		$this->assertStringContainsString( 'Second free line', $two_paragraphs, 'Two paragraphs are free, which is the premise of this test.' );
		$this->assertStringNotContainsString( 'Second free line', $one_paragraph, 'A shorter preview takes effect without waiting for the cached teaser to expire.' );
		$this->assertStringContainsString( 'Second free line', $two_paragraphs_excerpt );
		$this->assertStringNotContainsString( 'Second free line', $one_paragraph_excerpt, 'The excerpt shortens with the teaser rather than serving the cached longer one.' );
	}

	/**
	 * Render the surfaces a real article page has, in order and with no state
	 * reset between them: a listing above the main loop, the article, a listing
	 * below it, and the second pass over the body that follows.
	 *
	 * Above the main loop is a classic theme's header widget area; below it is a
	 * related-posts block, and in a block theme core sets the post up once and
	 * renders the whole template, so a second pass over the body follows that
	 * listing.
	 *
	 * @param int $post_id Post listed either side of itself.
	 *
	 * @return array{above: string, article: string, below: string, second_pass: string}
	 */
	private function render_article_page_between_listings( $post_id ) {
		$this->go_to( get_permalink( $post_id ) );

		$above = $this->render_in_secondary_loop( $post_id );

		while ( have_posts() ) {
			the_post();
		}
		$article = apply_filters( 'the_content', get_post( $post_id )->post_content );

		$below       = $this->render_in_secondary_loop( $post_id );
		$second_pass = apply_filters( 'the_content', get_post( $post_id )->post_content );

		return compact( 'above', 'article', 'below', 'second_pass' );
	}

	/**
	 * A listing above the article, the article, and a listing below it — one
	 * request, no reset between the three, which is what a real page looks like.
	 *
	 * A listing entry carries no gate, so the article's own staging has to survive
	 * both orders: the listing above must not clear the gate the article owes, and
	 * the listing below must not repeat it. The two listings come out alike, and
	 * the pass over the body after them still carries the gate.
	 */
	public function test_listings_either_side_of_the_article_leave_its_gate_intact() {
		$post_id = $this->create_restricted_post();

		$rendered = $this->render_article_page_between_listings( $post_id );

		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered['above'], 'A listing above the main loop withholds the article it lists.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered['below'] );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered['article'] );
		$this->assertSame( 1, substr_count( $rendered['article'], 'newspack-content-gate__inline-gate' ), 'The article renders its own gate, once.' );
		$this->assertSame( 1, substr_count( $rendered['second_pass'], 'newspack-content-gate__inline-gate' ), 'A listing below the body does not disarm the gate for a later pass.' );
		$this->assertSame( 0, substr_count( $rendered['above'], 'newspack-content-gate__inline-gate' ), 'A listing above the article does not repeat its call to action.' );
		$this->assertSame( 0, substr_count( $rendered['below'], 'newspack-content-gate__inline-gate' ), 'Nor does a listing below it, where the article render has already staged that gate.' );
	}

	/**
	 * A card for the article being read shows the anonymous teaser, not the one
	 * that page built for the reader in front of it.
	 *
	 * The article render stages its teaser for the reader making the request, and
	 * a gate can restrict a reader who still passes a block inside the free
	 * opening — an unverified subscriber under a gate that requires verification,
	 * against a block that asks only for registration. The card beside that
	 * article goes into a block cache keyed with no reader dimension, so it has to
	 * be the string everyone gets.
	 */
	public function test_a_card_for_the_article_being_read_shows_the_anonymous_teaser() {
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'registration' => [
					'active'               => true,
					'require_verification' => true,
					'gate_layout_id'       => $this->gate_layout_id,
				],
			]
		);
		$post_id   = $this->create_post_with_member_only_block( '{"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}}}' );
		$reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $reader_id );
		$this->reset_restriction_cache();
		$this->go_to( get_permalink( $post_id ) );

		while ( have_posts() ) {
			the_post();
		}
		$article = apply_filters( 'the_content', get_post( $post_id )->post_content );

		// The card as a listing beside that article renders it, and the teaser
		// behind it. The two are asserted together because they fail apart: the
		// getter answers a direct caller, and the render goes on through the
		// substitution filters.
		$card        = $this->render_in_secondary_loop( $post_id );
		$card_teaser = Content_Gate::get_teaser_outside_article( get_post( $post_id ) );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( self::MEMBER_MARKER, $article, 'This reader is restricted and still passes the block, which is the premise of this test.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $article );
		$this->assertStringNotContainsString( self::MEMBER_MARKER, $card_teaser, 'A card repeats no more of the post than an anonymous visitor may see.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $card_teaser );
		$this->assertStringNotContainsString( self::MEMBER_MARKER, $card, 'A rendered card shows the anonymous teaser, not the one the article built for this reader.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $card );
		$this->assertSame( 0, substr_count( $card, 'newspack-content-gate__inline-gate' ), 'A card does not repeat the article\'s call to action.' );
	}

	/**
	 * The same page for a reader the gate lets through.
	 *
	 * The article render stages nothing for them — there is nothing to withhold —
	 * so every entry standing on that page is a listing's, built for the anonymous
	 * reader. A pass over the article's body that read one would hand a paying
	 * subscriber a stub of the article they paid for, on the first pass or on the
	 * second.
	 */
	public function test_listings_either_side_leave_an_entitled_reader_the_whole_post() {
		$post_id   = $this->create_restricted_post();
		$reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $reader_id );
		$this->reset_restriction_cache();

		$this->assertFalse( Content_Gate::is_post_restricted( $post_id ), 'A logged-in reader passes this registration gate, which is the premise of this test.' );

		$rendered = $this->render_article_page_between_listings( $post_id );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( self::PAID_MARKER, $rendered['article'], 'The article page gives an entitled reader the whole post.' );
		$this->assertStringContainsString( self::PAID_MARKER, $rendered['second_pass'], 'A listing below the body leaves the pass after it whole too.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered['above'], 'A listing is the same withheld string for every reader.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered['below'] );
		$this->assertStringNotContainsString( 'newspack-content-gate__inline-gate', implode( '', $rendered ), 'No surface asks a reader who passes the gate to pass it again.' );
	}

	/**
	 * A password-protected post is core's to withhold, and this path leaves it
	 * alone. Substituting a teaser for the password form would publish the free
	 * opening of a post core meant to show nothing of, and drop the form with it.
	 */
	public function test_a_password_protected_post_is_left_to_core_in_a_loop() {
		$post_id = $this->create_restricted_post( [ 'post_password' => 'letmein' ] );
		$this->go_to( home_url( '/' ) );

		$rendered = $this->render_in_secondary_loop( $post_id );

		$this->assertStringContainsString( 'post-password-form', $rendered, 'Core\'s password form stands.' );
		$this->assertStringNotContainsString( self::FREE_MARKER, $rendered, 'Not even the free opening is published for a protected post.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
	}

	/**
	 * WP_Query fires `the_post` outside loops too: setup_postdata() ends with it,
	 * and WP_REST_Posts_Controller::prepare_item_for_response() calls that for
	 * every item it serves. Those reads belong to filter_rest_response(), which
	 * evaluates entitlement per requester and leaves an editor's context=edit
	 * payload whole, so a bare setup_postdata() must stage nothing.
	 */
	public function test_a_bare_setup_postdata_is_not_a_render() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );

		setup_postdata( get_post( $post_id ) );

		$staged = new \ReflectionProperty( Content_Gate::class, 'restricted_content' );
		$staged->setAccessible( true );

		$this->assertSame( [], $staged->getValue(), 'Setting a post up outside a loop is not a render.' );
	}

	/**
	 * An admin-context loop rendered for someone who cannot edit the post is a
	 * read like any other.
	 *
	 * Jetpack infinite scroll, which newspack-theme registers, fetches archive
	 * pages 2 and up over admin-ajax — a real loop rendering the_content() for
	 * whoever asked, with is_admin() true throughout.
	 */
	public function test_an_admin_context_loop_still_withholds_from_a_reader() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );
		set_current_screen( 'dashboard' );

		try {
			$this->assertTrue( is_admin(), 'The request reads as admin context, which is the premise of this test.' );
			$rendered = $this->render_in_secondary_loop( $post_id );
		} finally {
			unset( $GLOBALS['current_screen'] );
		}

		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered, 'Admin context is not an entitlement.' );
	}

	/**
	 * A REST route that runs its own loop and renders bodies is a render like any
	 * other, and withholding stays on for it.
	 *
	 * The load-more endpoint in newspack-content-blocks (`newspack-blocks/v1/articles`,
	 * permission_callback `__return_true`) is the case: it runs a real loop and
	 * renders the_content() for each item, so a blanket stand-down inside the API
	 * would serve page 2 of any Homepage Posts block in full to anonymous readers
	 * while page 1 withheld. What separates that from the posts controller is
	 * `in_the_loop`, not the transport.
	 */
	public function test_a_rest_route_running_a_loop_still_withholds() {
		$post_id  = $this->create_restricted_post();
		$rendered = null;
		add_action(
			'rest_api_init',
			function () use ( &$post_id, &$rendered ) {
				register_rest_route(
					'newspack-test/v1',
					'/loop',
					[
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => function () use ( &$post_id, &$rendered ) {
							$rendered = $this->render_in_secondary_loop( $post_id );
							return [ 'ok' => true ];
						},
					]
				);
			}
		);

		// A server may already be standing from an earlier case, in which case
		// `rest_api_init` has fired and the route above would never register.
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->go_to( home_url( '/' ) );
		rest_do_request( new \WP_REST_Request( 'GET', '/newspack-test/v1/loop' ) );
		$wp_rest_server = null;

		$this->assertNotNull( $rendered, 'The route ran, which is the premise of this test.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered, 'A loop inside a REST dispatch withholds the gated body.' );
		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
	}

	/**
	 * The excerpt filter answers for a post a REST loop is rendering.
	 *
	 * The stand-down inside the API belongs to a read: the posts controller sets
	 * each item up and serves it, staging nothing, and entitlement there is
	 * Content_Gate::filter_rest_response()'s to evaluate per requester. A route
	 * running a real loop is a render, and the staged entry is what says so.
	 *
	 * `test_a_rest_route_running_a_loop_still_withholds` asserts on the body; this
	 * is the excerpt beside it, which core builds through a content chain of its
	 * own.
	 */
	public function test_a_rest_loop_excerpt_is_withheld() {
		$post_id = $this->create_restricted_post();
		$excerpt = null;
		add_action(
			'rest_api_init',
			function () use ( &$post_id, &$excerpt ) {
				register_rest_route(
					'newspack-test/v1',
					'/loop-excerpt',
					[
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => function () use ( &$post_id, &$excerpt ) {
							$loop = new \WP_Query( [ 'post__in' => [ $post_id ] ] );
							while ( $loop->have_posts() ) {
								$loop->the_post();
								$excerpt = get_the_excerpt( get_the_ID() );
							}
							wp_reset_postdata();
							return [ 'ok' => true ];
						},
					]
				);
			}
		);

		// A server may already be standing from an earlier case, in which case
		// `rest_api_init` has fired and the route above would never register.
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->go_to( home_url( '/' ) );
		rest_do_request( new \WP_REST_Request( 'GET', '/newspack-test/v1/loop-excerpt' ) );
		$wp_rest_server = null;

		$this->assertNotNull( $excerpt, 'The route ran, which is the premise of this test.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $excerpt, 'A loop inside a REST dispatch withholds the excerpt as well as the body.' );
		$this->assertStringContainsString( self::FREE_MARKER, $excerpt );
	}

	/**
	 * A block in the withheld post's own body that runs a loop over that same post
	 * re-fires `the_post` for it in the middle of the teaser build. The slot is
	 * claimed before the build for exactly this reason (#821); without it the
	 * build re-enters itself until the stack gives out.
	 */
	public function test_a_block_looping_over_the_post_does_not_re_enter_the_teaser_build() {
		$post_id = null;
		$loops   = 0;
		register_block_type(
			'newspack-test/looping-block',
			[
				'render_callback' => function () use ( &$post_id, &$loops ) {
					// A cap, not a guard: without the claimed slot this recurses
					// until the stack gives out, and a blown stack asserts nothing.
					if ( ++$loops > 3 ) {
						return '';
					}
					$loop = new \WP_Query( [ 'post__in' => [ $post_id ] ] );
					while ( $loop->have_posts() ) {
						$loop->the_post();
					}
					wp_reset_postdata();
					return '';
				},
			]
		);

		// Every teaser build runs the body through this filter, so counting it
		// counts the builds. No gate is rendered in a listing, which is the only
		// other producer.
		$builds      = 0;
		$count_build = function ( $content ) use ( &$builds ) {
			++$builds;
			return $content;
		};
		add_filter( 'newspack_gate_content', $count_build, 1 );

		try {
			$post_id = $this->create_restricted_post(
				[
					'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:newspack-test/looping-block /-->'
						. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
				]
			);
			$this->go_to( home_url( '/' ) );

			$rendered = $this->render_in_secondary_loop( $post_id );
		} finally {
			remove_filter( 'newspack_gate_content', $count_build, 1 );
			unregister_block_type( 'newspack-test/looping-block' );
		}

		$this->assertSame( 1, $builds, 'The re-entrant `the_post` is answered from the claimed slot, so the body is built into a teaser once.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
	}

	/**
	 * The same looping block inside the free part is rendered again when the
	 * excerpt is cut, and the `the_post` it fires asks for that excerpt while it
	 * is still being built. That asks once and ends; it does not render again.
	 */
	public function test_a_block_looping_over_the_post_does_not_re_enter_the_excerpt_build() {
		$post_id = null;
		$loops   = 0;
		register_block_type(
			'newspack-test/looping-block',
			[
				'render_callback' => function () use ( &$post_id, &$loops ) {
					// A cap, not a guard: see the teaser test above.
					if ( ++$loops > 5 ) {
						return '';
					}
					$loop = new \WP_Query( [ 'post__in' => [ $post_id ] ] );
					while ( $loop->have_posts() ) {
						$loop->the_post();
					}
					wp_reset_postdata();
					return '';
				},
			]
		);

		try {
			$post_id = $this->create_restricted_post(
				[
					'post_content' => '<!-- wp:paragraph --><p>' . self::FREE_MARKER . ' opening line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:newspack-test/looping-block /-->'
						. '<!-- wp:paragraph --><p>Second free line.</p><!-- /wp:paragraph -->'
						. '<!-- wp:paragraph --><p>' . self::PAID_MARKER . ' is behind the gate.</p><!-- /wp:paragraph -->',
				]
			);
			$this->go_to( home_url( '/' ) );

			$loop = new \WP_Query( [ 'post__in' => [ $post_id ] ] );
			$loop->the_post();
			$post_content = get_post()->post_content;
			wp_reset_postdata();
		} finally {
			unregister_block_type( 'newspack-test/looping-block' );
		}

		$this->assertSame( '<p>' . self::FREE_MARKER . ' opening line. Second free line.</p>', $post_content );
		$this->assertLessThan( 5, $loops, 'The excerpt build is asked for once more and ends there, rather than rendering the block until the cap.' );
	}

	/**
	 * A feed's excerpt is the feed subsystem's to decide, not this path's.
	 *
	 * Content_Gate_Advanced_Settings honours a publisher setting that includes
	 * leaving feed items unrestricted. In an excerpt feed it is the excerpt filter
	 * that produces the item, so withholding there would override that setting
	 * with no way to switch it off.
	 */
	public function test_a_feed_excerpt_is_left_to_the_feed_settings() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/?feed=rss2' ) );

		$excerpt = get_the_excerpt( $post_id );

		$this->assertStringContainsString( self::PAID_MARKER, $excerpt, 'The feed subsystem decides what a feed item shows, not this path.' );
	}

	/**
	 * A listing withholds the same body from everybody, including a visitor the
	 * gate would let through on a rule that reads their request — and the article
	 * page still lets that visitor through, whichever surface asked first.
	 *
	 * The one anonymous-capable rule shipped today (`institution`) matches on the
	 * current request's IP once the visitor carries the institutional-access
	 * cookie. Honouring it in a listing would put one on-campus visitor's full body
	 * into a block cache that has no reader dimension, to be served to everyone.
	 * Letting the listing's stricter verdict stand in for the article page's is the
	 * mirror of that: it walls the reader out of an article they are entitled to.
	 * Both surfaces ask as user 0, so the two verdicts are told apart by nothing
	 * but their memo key. One post per order, no reset in between: a real request
	 * has none.
	 */
	public function test_a_listing_verdict_and_the_article_page_answer_independently() {
		$this->open_the_gate_to_the_current_request();
		$listing_first_id = $this->create_restricted_post();
		$article_first_id = $this->create_restricted_post();
		$this->reset_restriction_cache();

		// The header lists the article that the page below it then renders.
		$teaser_then_article = Content_Gate::get_teaser_outside_article( get_post( $listing_first_id ) );
		$article_after       = Content_Restriction_Control::is_post_restricted( false, $listing_first_id, 0 );

		// And the other way round: the article page, then a listing under it.
		$article_then_teaser = Content_Restriction_Control::is_post_restricted( false, $article_first_id, 0 );
		$teaser_after        = Content_Gate::get_teaser_outside_article( get_post( $article_first_id ) );

		$this->assertFalse( $article_then_teaser, 'The rule does grant access on the article page, which is the premise of this test.' );
		$this->assertIsString( $teaser_then_article, 'A listing withholds the body from a visitor the rule would let through.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $teaser_then_article );
		$this->assertFalse( $article_after, 'A listing that ran first does not answer the article page\'s question.' );
		$this->assertIsString( $teaser_after, 'Nor does the article page answer the listing\'s.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $teaser_after );
	}

	/**
	 * Let every visitor past the gate on a rule that reads their request, as the
	 * institution rule does for a signed-out visitor on campus. tear_down()
	 * unregisters the rule.
	 */
	private function open_the_gate_to_the_current_request() {
		Access_Rules::register_rule(
			[
				'id'                 => self::REQUEST_RULE,
				'name'               => 'Request-scoped test rule',
				'callback'           => '__return_true',
				'supports_anonymous' => true,
			]
		);
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'custom_access' => [
					'active'       => true,
					'access_rules' => [
						[
							[
								'slug'  => self::REQUEST_RULE,
								'value' => [ 1 ],
							],
						],
					],
				],
			]
		);
	}

	/**
	 * A listing inside a listed post doesn't decide the article's gate.
	 *
	 * The inner listing ends with wp_reset_postdata(), which sets the article up
	 * again while the outer listing is still being built for the public. Deciding
	 * there would wall out a visitor whose access comes from their request.
	 */
	public function test_a_nested_listing_does_not_decide_the_articles_gate() {
		$this->open_the_gate_to_the_current_request();
		$article_id = $this->create_restricted_post();
		$listed_id  = $this->create_restricted_post();
		$this->reset_restriction_cache();
		$this->go_to( get_permalink( $article_id ) );

		$listing = Content_Gate::in_listing_context(
			function () use ( $listed_id ) {
				return $this->render_in_secondary_loop( $listed_id );
			}
		);
		while ( have_posts() ) {
			the_post();
		}
		$article = apply_filters( 'the_content', get_post( $article_id )->post_content );

		$this->assertStringNotContainsString( self::PAID_MARKER, $listing );
		$this->assertStringContainsString( self::PAID_MARKER, $article );
	}

	/**
	 * A loop run while a post's body is filtered doesn't change which post the
	 * body belongs to. wp_reset_postdata() sets up the page around the listing,
	 * which has nothing to withhold.
	 */
	public function test_a_loop_inside_a_listed_body_leaves_it_withheld() {
		$listed_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $this->factory->post->create( [ 'post_type' => 'page' ] ) ) );
		$run_loop = function ( $content ) {
			$loop = new \WP_Query( [ 'post_type' => 'page' ] );
			$loop->the_post();
			wp_reset_postdata();
			return $content;
		};

		add_filter( 'the_content', $run_loop );
		$rendered = $this->render_in_secondary_loop( $listed_id );
		remove_filter( 'the_content', $run_loop );

		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
	}

	/**
	 * Building the teaser renders the body, so code in the body can leave another
	 * post set up before the content pass starts. The pass still answers for the
	 * post in the loop, in a listing and on the article's own page.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_listed Whether a listing renders the post, or its own page.
	 */
	public function test_a_body_that_moves_the_global_post_stays_withheld( $is_listed ) {
		$page_id = $this->factory->post->create( [ 'post_type' => 'page' ] );
		add_shortcode(
			'test_move_post',
			function () use ( $page_id ) {
				$GLOBALS['post'] = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				return '';
			}
		);
		$post_id = $this->create_restricted_post();
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => get_post( $post_id )->post_content . '[test_move_post]',
			]
		);
		$this->go_to( get_permalink( $is_listed ? $page_id : $post_id ) );

		if ( $is_listed ) {
			$rendered = $this->render_in_secondary_loop( $post_id );
		} else {
			the_post();
			$rendered = apply_filters( 'the_content', get_the_content() );
		}
		remove_shortcode( 'test_move_post' );

		$this->assertStringContainsString( self::FREE_MARKER, $rendered );
		$this->assertStringNotContainsString( self::PAID_MARKER, $rendered );
		$this->assertSame( $is_listed ? 0 : 1, substr_count( $rendered, 'newspack-content-gate__inline-gate' ) );
	}

	/**
	 * A loop in the article's body can list the article and never reset the post.
	 * The entry that card leaves is the public's, not the reader's.
	 */
	public function test_an_unreset_loop_listing_the_article_leaves_an_entitled_reader_the_whole_post() {
		$article_id = $this->create_restricted_post();
		$page_id    = $this->factory->post->create( [ 'post_type' => 'page' ] );
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'subscriber' ] ) );
		$this->reset_restriction_cache();
		$this->go_to( get_permalink( $article_id ) );
		$cards    = '';
		$run_loop = function ( $content ) use ( &$run_loop, &$cards, $article_id, $page_id ) {
			remove_filter( 'the_content', $run_loop );
			$loop = new \WP_Query(
				[
					'post_type' => [ 'post', 'page' ],
					'post__in'  => [ $article_id, $page_id ],
					'orderby'   => 'post__in',
				]
			);
			while ( $loop->have_posts() ) {
				$loop->the_post();
				$cards .= apply_filters( 'the_content', get_the_content() );
			}
			return $content;
		};

		the_post();
		add_filter( 'the_content', $run_loop );
		$article = apply_filters( 'the_content', get_the_content() );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( self::FREE_MARKER, $cards );
		$this->assertStringNotContainsString( self::PAID_MARKER, $cards, 'The card for the article shows what the public sees.' );
		$this->assertStringContainsString( self::PAID_MARKER, $article );
	}

	/**
	 * A Query Loop set to "Inherit query from template" leaves the article its gate.
	 *
	 * That loop does not get a WP_Post instance of its own:
	 * render_block_core_post_template() shallow-clones the main query, so the
	 * clone's posts are the very objects the main query holds and its the_post()
	 * sets up the article's own instance. Recording that instance as a card would
	 * answer every later pass over the article as one — the body pass, or a loop
	 * inside the body, which do_blocks renders at priority 9 before the
	 * substitution at 999 — leaving a restricted reader the free opening and
	 * nothing to act on.
	 *
	 * The card is answered from the article's entry, gate and all. Two calls to
	 * action on one page is the cost of a loop that shares the object, and it is
	 * the direction that keeps the call to action on the page.
	 */
	public function test_an_inheriting_query_loop_leaves_the_article_its_gate() {
		$post_id = $this->create_restricted_post();
		$this->go_to( get_permalink( $post_id ) );

		while ( have_posts() ) {
			the_post();
		}

		$inheriting_loop = clone $GLOBALS['wp_query'];
		$inheriting_loop->rewind_posts();
		$card = '';
		while ( $inheriting_loop->have_posts() ) {
			$inheriting_loop->the_post();
			$this->assertSame( $GLOBALS['wp_the_query']->post, $GLOBALS['post'], 'The loop sets up the article\'s own instance, which is the premise of this test.' );
			$card .= apply_filters( 'the_content', get_the_content() );
		}
		wp_reset_postdata();

		$article = apply_filters( 'the_content', get_post( $post_id )->post_content );

		$this->assertStringNotContainsString( self::PAID_MARKER, $card, 'A loop sharing the article\'s post object still shows no more than the free opening.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $article );
		$this->assertSame( 1, substr_count( $article, 'newspack-content-gate__inline-gate' ), 'The article renders its gate after a loop that shared its post object.' );
	}

	/**
	 * The same inheriting loop, for a reader the gate lets through: they get the
	 * whole post in the card, and are asked to pass nothing.
	 *
	 * There is no article entry for that reader — restrict_post() clears the slot —
	 * so the shared instance falls through with the body intact. This is the one
	 * listing surface where the card is not the same string for every reader, and
	 * it is deliberate: the reader has the body in the article one block down, and
	 * nothing reader-blind caches a core Query Loop. Re-staging the shared instance
	 * for an entitled reader would hand them the anonymous teaser instead, and this
	 * pins that it does not happen.
	 */
	public function test_an_inheriting_query_loop_gives_an_entitled_reader_the_whole_post() {
		$post_id   = $this->create_restricted_post();
		$reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $reader_id );
		$this->reset_restriction_cache();
		$this->go_to( get_permalink( $post_id ) );

		while ( have_posts() ) {
			the_post();
		}

		$inheriting_loop = clone $GLOBALS['wp_query'];
		$inheriting_loop->rewind_posts();
		$card = '';
		while ( $inheriting_loop->have_posts() ) {
			$inheriting_loop->the_post();
			$this->assertSame( $GLOBALS['wp_the_query']->post, $GLOBALS['post'], 'The loop sets up the article\'s own instance, which is the premise of this test.' );
			$card .= apply_filters( 'the_content', get_the_content() );
		}
		wp_reset_postdata();
		wp_set_current_user( 0 );

		$this->assertStringContainsString( self::PAID_MARKER, $card, 'A loop sharing the article\'s post object leaves an entitled reader the whole post.' );
		$this->assertStringNotContainsString( 'newspack-content-gate__inline-gate', $card, 'No surface asks a reader who passes the gate to pass it again.' );
	}

	/**
	 * The main loop on a listing page withholds, which is what scopes the
	 * shared-instance exemption to a singular request.
	 *
	 * On the home page and on every archive the main loop hands the withholding
	 * the object the main query holds, exactly as an inheriting Query Loop does on
	 * the article page. Only the request shape separates the two, so drop that half
	 * of the guard and the first card on every listing page publishes the paid
	 * body — the page a full-page cache serves hardest.
	 */
	public function test_the_main_loop_on_the_home_page_withholds_its_cards() {
		$post_id = $this->create_restricted_post();
		$this->go_to( home_url( '/' ) );

		$cards = '';
		while ( have_posts() ) {
			the_post();
			if ( get_the_ID() !== $post_id ) {
				continue;
			}
			$this->assertSame( $GLOBALS['wp_the_query']->post, $GLOBALS['post'], 'The main loop hands back the object the main query holds, which is the premise of this test.' );
			$cards .= apply_filters( 'the_content', get_the_content() );
		}
		wp_reset_postdata();

		$this->assertStringContainsString( self::FREE_MARKER, $cards, 'The restricted post is in the home page loop, which is the premise of this test.' );
		$this->assertStringNotContainsString( self::PAID_MARKER, $cards, 'A card in the main loop of a listing page shows no more than the free opening.' );
		$this->assertSame( 0, substr_count( $cards, 'newspack-content-gate__inline-gate' ), 'A card does not carry the article\'s call to action.' );
	}
}
