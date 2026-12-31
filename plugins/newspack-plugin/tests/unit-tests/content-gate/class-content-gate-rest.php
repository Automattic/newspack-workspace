<?php
/**
 * Tests for content gating on REST reads.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Content_Gate\IP_Access_Rule;
use Newspack\Institution;
use Newspack\Metering;
use Newspack\Reader_Activation;

/**
 * Tests for content gating on REST reads.
 *
 * @group content-gate
 */
class Test_Content_Gate_Rest extends \WP_UnitTestCase {

	use \Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;

	/**
	 * A sentinel that appears only in the gated post's body.
	 *
	 * @var string
	 */
	const BODY_SENTINEL = 'SUBSCRIBER_ONLY_PARAGRAPH_SENTINEL';

	/**
	 * The gated post's ID.
	 *
	 * @var int
	 */
	protected $gated_post_id;

	/**
	 * An ungated post's ID.
	 *
	 * @var int
	 */
	protected $open_post_id;

	/**
	 * The gate layout ID.
	 *
	 * @var int
	 */
	protected $gate_id;

	/**
	 * Create one gated post, one open post, and a published gate bound to the
	 * gated post through a specific_posts rule.
	 *
	 * Re-inits the REST server on every test rather than once in
	 * setUpBeforeClass(): WP_UnitTestCase::tear_down() unconditionally calls
	 * _restore_hooks(), which resets $wp_filter to a single, process-wide
	 * snapshot taken by whichever test happens to run first across the whole
	 * suite (self::$hooks_saved is a static, gating _backup_hooks() to once
	 * per process, not once per class). When this class isn't among the very
	 * first tests PHPUnit runs — true for any full-suite run, and the reason
	 * `--group content-gate` alone stayed green while the full suite did not
	 * — that snapshot predates this class's own rest_api_init firing, so the
	 * very first test's tear_down() wipes register_rest_filters()'s
	 * rest_prepare_post hook and it never comes back. Re-firing rest_api_init
	 * per test mirrors what a real REST request does on every request, and
	 * survives the hook restore regardless of run order.
	 */
	public function set_up() {
		parent::set_up();

		// Nulling the global makes the next rest_get_server() build a fresh
		// server and fire rest_api_init itself, which is what re-registers the
		// filters (see this method's docblock). Calling do_action() as well
		// would run the whole registry a second time.
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();

		self::reset_gate_rendered_flag();

		Reader_Activation::update_setting( 'enabled', true );

		$this->gated_post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Gated article',
				'post_content' => '<!-- wp:paragraph --><p>Free paragraph one.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Free paragraph two.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>' . self::BODY_SENTINEL . '</p><!-- /wp:paragraph -->',
				// Force WordPress to auto-generate the excerpt from post_content
				// instead of the factory's placeholder text, so the excerpt test
				// actually exercises the withheld-body case (NPPM-3090's defect
				// class): a generated excerpt that carries the gated paragraph.
				'post_excerpt' => '',
			]
		);
		$this->open_post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Open article',
				'post_content' => '<!-- wp:paragraph --><p>Freely readable.</p><!-- /wp:paragraph -->',
			]
		);

		$this->gate_id = Content_Gate::create_gate( [ 'title' => 'REST Gate' ] );
		$this->configure_gate( [ $this->gated_post_id ] );
	}

	/**
	 * Point the gate at a set of posts, with the registration every test starts from.
	 *
	 * The settings array runs to 25 lines and the tests vary two things in it:
	 * which posts the specific_posts rule names, and whether the gate demands a
	 * verified reader. Two call sites stay written out below because they also
	 * change metering or custom_access, where seeing the whole block is the point.
	 *
	 * @param int[]|null $post_ids     Posts the rule names; null leaves the rule as it is.
	 * @param array      $registration Registration values overriding the defaults.
	 */
	private function configure_gate( $post_ids = null, array $registration = [] ) {
		$settings = [
			'title'        => 'REST Gate',
			'status'       => 'publish',
			'priority'     => 0,
			'registration' => array_merge(
				[
					'active'               => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
					'require_verification' => false,
					'gate_id'              => 0,
				],
				$registration
			),
		];
		if ( null !== $post_ids ) {
			$settings['content_rules'] = [
				[
					'slug'  => 'specific_posts',
					'value' => $post_ids,
				],
			];
		}
		Content_Gate::update_gate_settings( $this->gate_id, $settings );
	}

	/**
	 * Reset Content_Gate::$gate_rendered — a "gate render claimed" flag, set
	 * by restrict_post() (never by get_restriction_for_post() or the REST
	 * path — see get_restriction_for_post()'s own docblock for why marking
	 * is restrict_post()'s job alone) and read by has_rendered(),
	 * restrict_post()'s own front-end re-entry guard. It has no public reset
	 * — production never needs one, since a fresh HTTP request gets a fresh
	 * PHP process. This test process doesn't: every PHPUnit test method is
	 * its own logical "page render", but the flag is a class static that
	 * outlives all of them.
	 *
	 * Called once per test method, from set_up(): a test elsewhere in the
	 * suite that gates a post on the front end (via go_to() + the_post())
	 * leaves the flag permanently true, and every subsequent front-end
	 * render — including this class's parity test — would see
	 * has_rendered() === true and restrict_post() bail before gating
	 * anything. Confirmed by running the full suite with --order-by=random.
	 *
	 * Not needed between REST and front-end steps within a single test (see
	 * test_rest_and_front_end_produce_the_same_gated_string(), which no
	 * longer calls this mid-test): REST resolves through
	 * get_restriction_for_post(), which never claims this lock, so a REST
	 * call has no effect on it for a front-end render to collide with.
	 *
	 * Resetting the private static via reflection is test-only and mirrors
	 * what happens for free between real HTTP requests.
	 */
	private static function reset_gate_rendered_flag() {
		$property = new \ReflectionProperty( \Newspack\Content_Gate::class, 'gate_rendered' );
		$property->setAccessible( true );
		$property->setValue( null, false );
	}

	/**
	 * Perform a REST GET and return the response data.
	 *
	 * @param string $route   REST route.
	 * @param array  $params  Query parameters.
	 * @return array Response data.
	 */
	protected function rest_get( $route, $params = [] ) {
		$request = new \WP_REST_Request( 'GET', $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->response_to_data( rest_do_request( $request ), false );
	}

	/**
	 * An anonymous read of a gated post returns the teaser, not the body.
	 */
	public function test_anonymous_read_of_a_gated_post_withholds_the_body() {
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		$this->assertArrayHasKey( 'content', $data, 'View context includes content.' );
		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data['content']['rendered'],
			'A gated post must not serialize its body over REST.'
		);
	}

	/**
	 * A password-protected AND gated post discloses nothing to an anonymous
	 * reader. Core already withholds content.rendered ('') for a
	 * password-protected post (see post_password_required() in
	 * WP_REST_Posts_Controller::prepare_item_for_response()); the gate must
	 * defer to that rather than overwrite the empty string with a teaser the
	 * caller has earned neither the password nor the entitlement for.
	 */
	public function test_anonymous_read_of_a_password_protected_gated_post_stays_empty() {
		wp_update_post(
			[
				'ID'            => $this->gated_post_id,
				'post_password' => 'secret',
			]
		);
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		$this->assertSame(
			'',
			$data['content']['rendered'],
			'A password-protected post must stay empty, not be replaced with a gate teaser.'
		);
	}

	/**
	 * Supplying the correct password to a password-protected AND gated post
	 * must still withhold the gated body and serve the teaser, not the full
	 * content.
	 *
	 * WP_REST_Posts_Controller::prepare_item_for_response() adds a
	 * post_password_required override (check_password_required(), gated by
	 * can_access_password_content()) while it builds content.rendered from the
	 * real body, then removes it before firing rest_prepare_{$post_type}.
	 * $post->post_password itself is never touched. By the time
	 * filter_rest_response() runs, post_password_required( $post ) is true
	 * again even though content.rendered already carries the full body
	 * -- so a guard keyed on post_password_required() alone would bail here
	 * and let the full body through unchanged. Holding the password does not
	 * grant the gate's entitlement, so this reader must still see the teaser.
	 */
	public function test_anonymous_read_with_the_correct_password_still_withholds_the_gated_body() {
		wp_update_post(
			[
				'ID'            => $this->gated_post_id,
				'post_password' => 'secret',
			]
		);
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id, [ 'password' => 'secret' ] );

		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data['content']['rendered'],
			'A reader holding only the post password, not the gate entitlement, must not see the gated body.'
		);
		$this->assertStringContainsString(
			'Free paragraph one.',
			$data['content']['rendered'],
			'The teaser must be served in place of the withheld body once the password is supplied.'
		);
	}

	/**
	 * A response that never carried `content` must still be substituted.
	 *
	 * Embed context omits the field, so a guard asking whether it is empty
	 * reads "core withheld the body" and returns early -- leaving the excerpt
	 * core built while its own password override was still active, which is
	 * the whole body. The guard has to ask whether the caller could access
	 * the password content, not what the response happens to carry.
	 */
	public function test_embed_context_with_the_correct_password_withholds_the_gated_body() {
		wp_update_post(
			[
				'ID'            => $this->gated_post_id,
				'post_password' => 'secret',
			]
		);
		wp_set_current_user( 0 );

		$data = $this->rest_get(
			'/wp/v2/posts/' . $this->gated_post_id,
			[
				'context'  => 'embed',
				'password' => 'secret',
			]
		);

		$this->assertArrayNotHasKey( 'content', $data, 'Embed context omits content, which is the precondition this test exercises.' );
		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data['excerpt']['rendered'],
			'An embed read holding only the post password must not carry the gated body in the excerpt.'
		);
	}

	/**
	 * The same precondition reached the other way: a `_fields` selection that
	 * omits `content`. comment_status is in the selection because the early
	 * return also skipped forcing it closed.
	 */
	public function test_fields_selection_omitting_content_withholds_the_gated_body() {
		wp_update_post(
			[
				'ID'            => $this->gated_post_id,
				'post_password' => 'secret',
			]
		);
		wp_set_current_user( 0 );

		$data = $this->rest_get(
			'/wp/v2/posts/' . $this->gated_post_id,
			[
				'_fields'  => 'excerpt,comment_status',
				'password' => 'secret',
			]
		);

		$this->assertArrayNotHasKey( 'content', $data, 'The selection omits content, which is the precondition this test exercises.' );
		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data['excerpt']['rendered'],
			'A field selection holding only the post password must not carry the gated body in the excerpt.'
		);
		$this->assertSame( 'closed', $data['comment_status'], 'Comments are reported closed alongside the withheld body.' );
	}

	/**
	 * Without the password, core withheld everything and the gate adds nothing.
	 *
	 * The teaser is the free portion of a gated post, but this caller cannot
	 * read the post at all on the front end, so writing it into the excerpt
	 * would disclose more over REST than the front end does.
	 */
	public function test_embed_context_without_the_password_is_left_to_core() {
		wp_update_post(
			[
				'ID'            => $this->gated_post_id,
				'post_password' => 'secret',
			]
		);
		wp_set_current_user( 0 );

		$data = $this->rest_get(
			'/wp/v2/posts/' . $this->gated_post_id,
			[ 'context' => 'embed' ]
		);

		$this->assertSame( '', trim( wp_strip_all_tags( $data['excerpt']['rendered'] ) ), 'A caller without the password must not receive the gate teaser.' );
	}

	/**
	 * Raise the gate so a registered reader no longer clears it.
	 *
	 * The gate from set_up() admits anyone registered, which makes every
	 * logged-in reader entitled. The comment tests below need a reader the gate turns
	 * away while still being logged in, because core refuses an anonymous REST
	 * comment before any of this is reached.
	 *
	 * @return int The reader's user ID.
	 */
	private function create_unentitled_reader() {
		$this->configure_gate( null, [ 'require_verification' => true ] );
		return self::factory()->user->create( [ 'role' => 'subscriber' ] );
	}

	/**
	 * A reader the gate turns away cannot comment on the gated post.
	 *
	 * The REST payload reports comment_status as closed for this reader, while
	 * WP_REST_Comments_Controller gates creation on comments_open() --
	 * which the front-end pair cannot answer, since it keys on a render lock
	 * restrict_post() sets and on get_queried_object_id(), 0 under a REST
	 * dispatch. Without a REST-side guard the API accepts a comment on a post
	 * it has just described as closed to the same caller.
	 */
	public function test_unentitled_reader_cannot_comment_on_a_gated_post() {
		$reader_id = $this->create_unentitled_reader();
		wp_set_current_user( $reader_id );

		$this->assertNotNull(
			Content_Gate::get_restriction_for_post( get_post( $this->gated_post_id ) ),
			'Precondition: the gate must turn this reader away.'
		);

		$request = new \WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_param( 'post', $this->gated_post_id );
		$request->set_param( 'content', 'Attempted comment.' );
		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status(), 'A gated post must refuse the comment.' );
		$this->assertSame(
			'rest_comment_closed',
			$response->get_data()['code'] ?? '',
			'The refusal should read as closed comments, matching the payload this reader was served.'
		);
	}

	/**
	 * The guard follows entitlement, not the gate: a reader who clears it can
	 * still comment, and so can anyone on an ungated post.
	 */
	public function test_entitled_reader_can_still_comment_on_a_gated_post() {
		$reader_id = $this->create_unentitled_reader();
		update_user_meta( $reader_id, 'np_reader_email_verified', true );
		wp_set_current_user( $reader_id );

		$this->assertNull(
			Content_Gate::get_restriction_for_post( get_post( $this->gated_post_id ) ),
			'Precondition: a verified reader clears this gate.'
		);

		// Two comments from one author in the same second trip WordPress's flood
		// check, which has nothing to do with the gate. Core documents
		// unhooking check_comment_flood_db() as the way to opt out; filtering
		// wp_is_comment_flood does not work here, because that filter is added
		// by check_comment_flood_db() itself once the check runs.
		remove_action( 'check_comment_flood', 'check_comment_flood_db', 10 );

		foreach ( [ $this->gated_post_id, $this->open_post_id ] as $post_id ) {
			$request = new \WP_REST_Request( 'POST', '/wp/v2/comments' );
			$request->set_param( 'post', $post_id );
			// Distinct text per post: WordPress rejects a duplicate comment from
			// the same author, which would fail the second pass for a reason
			// this test is not about.
			$request->set_param( 'content', "Allowed comment on $post_id." );
			$response = rest_do_request( $request );

			$this->assertSame( 201, $response->get_status(), "Post $post_id should accept the comment." );
		}

		add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * An anonymous read of an ungated post is untouched.
	 */
	public function test_anonymous_read_of_an_open_post_is_untouched() {
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->open_post_id );

		$this->assertStringContainsString(
			'Freely readable.',
			$data['content']['rendered'],
			'An ungated post must be unaffected.'
		);
	}

	/**
	 * A reader the gate would admit still receives the full body.
	 */
	public function test_entitled_reader_receives_the_full_body() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		$this->assertStringContainsString(
			self::BODY_SENTINEL,
			$data['content']['rendered'],
			'A registered reader passes the registration gate and keeps full access.'
		);
	}

	/**
	 * Footnotes are withheld along with the body they belong to. The block editor
	 * loads them from the same field, so an edit request still gets them.
	 */
	public function test_footnotes_are_withheld_with_the_body_and_kept_for_the_editor() {
		$notes = wp_json_encode(
			[
				[
					'id'      => 'note',
					'content' => 'A note.',
				],
			]
		);
		update_post_meta( $this->gated_post_id, 'footnotes', wp_slash( $notes ) );
		update_post_meta( $this->open_post_id, 'footnotes', wp_slash( $notes ) );

		wp_set_current_user( 0 );
		$this->assertSame( '', $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id )['meta']['footnotes'] );
		$this->assertSame( $notes, $this->rest_get( '/wp/v2/posts/' . $this->open_post_id )['meta']['footnotes'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		add_filter( 'newspack_is_post_restricted', '__return_true', PHP_INT_MAX );
		$edited = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id, [ 'context' => 'edit' ] );
		$this->assertSame( $notes, $edited['meta']['footnotes'], 'Kept even when the gate restricts the editor.' );
	}

	/**
	 * The editor's context=edit payload is untouched, even when another
	 * newspack_is_post_restricted callback forces a restriction that would
	 * otherwise apply regardless of the requesting user's edit_post
	 * capability — the way Gate_Preview::filter_is_post_restricted does
	 * during a layout preview.
	 *
	 * The `content.raw` field is never touched by filter_rest_response() (only
	 * `content.rendered` is), so the assertion has to be on 'rendered': that
	 * is the field the substitution actually writes, and the only one whose
	 * value depends on the context=edit guard being there.
	 *
	 * Content_Restriction_Control::is_post_restricted() itself already
	 * returns false for any user holding edit_post, and only such a user can
	 * request context=edit — so the two guards agree by default and a plain
	 * request can never exercise the context=edit branch at all. Forcing
	 * restriction via 'newspack_is_post_restricted' at PHP_INT_MAX, and the
	 * gate layout via 'newspack_content_gate_layout_id', makes the
	 * context=edit return the only thing standing between this editor and a
	 * gated payload.
	 */
	public function test_edit_context_is_untouched() {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $user_id );

		$gated_post_id = $this->gated_post_id;
		$gate_layout_id = Content_Gate::get_registration_settings( $this->gate_id )['gate_layout_id'];

		$force_restricted = function ( $is_restricted, $post_id ) use ( $gated_post_id ) {
			return (int) $post_id === $gated_post_id ? true : $is_restricted;
		};
		$force_layout = function () use ( $gate_layout_id ) {
			return $gate_layout_id;
		};
		add_filter( 'newspack_is_post_restricted', $force_restricted, PHP_INT_MAX, 2 );
		add_filter( 'newspack_content_gate_layout_id', $force_layout );

		try {
			$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id, [ 'context' => 'edit' ] );
		} finally {
			remove_filter( 'newspack_is_post_restricted', $force_restricted, PHP_INT_MAX );
			remove_filter( 'newspack_content_gate_layout_id', $force_layout );
		}

		$this->assertStringContainsString(
			self::BODY_SENTINEL,
			$data['content']['rendered'],
			'The block editor must receive the real body even when another newspack_is_post_restricted callback forces a restriction.'
		);
	}

	/**
	 * Every gated item in a collection is gated, not just the first.
	 *
	 * The front-end path marks a gate as rendered once per page. Carrying that
	 * flag into a collection response would gate the first item and serve the
	 * rest intact.
	 */
	public function test_every_gated_item_in_a_collection_is_gated() {
		$second_gated_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Second gated article',
				// Same three-paragraph shape as the primary fixture in set_up():
				// with visible_paragraphs defaulting to 2, a single-paragraph body
				// can't distinguish a teaser from the full body.
				'post_content' => '<!-- wp:paragraph --><p>Free paragraph one.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Free paragraph two.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>' . self::BODY_SENTINEL . '</p><!-- /wp:paragraph -->',
			]
		);
		$this->configure_gate( [ $this->gated_post_id, $second_gated_id ] );
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts', [ 'include' => [ $this->gated_post_id, $second_gated_id ] ] );

		$this->assertCount( 2, $data, 'Both gated posts are in the collection.' );
		foreach ( $data as $item ) {
			$this->assertStringNotContainsString(
				self::BODY_SENTINEL,
				$item['content']['rendered'],
				'Every gated item in a collection must withhold its body.'
			);
		}
	}

	/**
	 * The excerpt is replaced along with the body.
	 */
	public function test_excerpt_is_replaced_for_a_gated_post() {
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data['excerpt']['rendered'],
			'A generated excerpt must not carry the withheld body.'
		);
	}

	/**
	 * A gated post with an authored excerpt exposes that excerpt over REST, rather
	 * than the constructed teaser — the same syndication parity as the feed path.
	 */
	public function test_written_excerpt_is_used_for_a_gated_post() {
		wp_set_current_user( 0 );
		wp_update_post(
			[
				'ID'           => $this->gated_post_id,
				'post_excerpt' => 'AUTHORED_SUMMARY the editor wrote this.',
			]
		);

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		$this->assertStringContainsString(
			'AUTHORED_SUMMARY',
			$data['excerpt']['rendered'],
			'A gated post with an authored excerpt should expose that excerpt over REST.'
		);
		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data['excerpt']['rendered'],
			'The withheld body must never leak into the excerpt.'
		);
	}

	/**
	 * With no authored excerpt, excerpt.rendered reuses the teaser the response
	 * already built for content.rendered. Rendering the body a second time runs
	 * its blocks and shortcodes twice, and lets the two fields drift apart.
	 */
	public function test_excerpt_fallback_reuses_the_built_teaser() {
		wp_set_current_user( 0 );
		$body_renders = 0;
		$count_body_renders = static function ( $content ) use ( &$body_renders ) {
			if ( str_contains( (string) $content, self::BODY_SENTINEL ) ) {
				++$body_renders;
			}
			return $content;
		};
		add_filter( 'newspack_gate_content', $count_body_renders, 1 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		remove_filter( 'newspack_gate_content', $count_body_renders, 1 );

		$this->assertSame( 1, $body_renders, 'The gated body should be rendered into a teaser once per read.' );
		$this->assertStringStartsWith(
			$data['excerpt']['rendered'],
			$data['content']['rendered'],
			'excerpt.rendered should be the same teaser that opens content.rendered.'
		);
	}

	/**
	 * A gated post reports comments closed, matching the front end.
	 */
	public function test_comment_status_matches_the_front_end() {
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		$this->assertSame(
			'closed',
			$data['comment_status'],
			'restrict_post() closes comments on the front end; REST must agree.'
		);
	}

	/**
	 * A REST collection read does not spend the reader's metered allowance.
	 *
	 * This reproduction is synthetic, not a currently-reachable leak: the
	 * `newspack_content_gate_post_id` filter below stands in for a gate-ID
	 * resolution that real REST traffic never provides —
	 * Content_Restriction_Control::get_gate_post_id() only trusts a post ID
	 * under is_singular(), which a REST request never satisfies, so
	 * Metering::is_logged_in_metering_allowed() bails before its
	 * update_user_meta() write on every gate type today (confirmed for both
	 * Content_Restriction_Control and Memberships gates; the latter also
	 * bails earlier still, at get_restriction_for_post()'s
	 * Memberships::is_active() check, before the metering filter is even
	 * reached). This test therefore pins the short-circuit's behavior for
	 * the day that resolution gap closes, rather than demonstrating a leak
	 * exploitable today. The wrap in filter_rest_response() stays in as
	 * planned defense in depth.
	 */
	public function test_rest_reads_do_not_consume_metered_allowance() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'title'         => 'REST Gate',
				'status'        => 'publish',
				'priority'      => 0,
				'content_rules' => [
					[
						'slug'  => 'specific_posts',
						'value' => [ $this->gated_post_id ],
					],
				],
				'registration'  => [
					'active'               => true,
					'metering'             => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
					'require_verification' => false,
				],
				'custom_access' => [
					'active'       => true,
					'metering'     => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
					// Denies an unverified reader outright regardless of the
					// domain value; see is_email_domain_whitelisted(). What
					// matters here is that this genuinely restricts the
					// subscriber below, not the domain string itself.
					'access_rules' => [
						[
							[
								'slug'  => 'email_domain',
								'value' => 'example.com',
							],
						],
					],
				],
			]
		);
		wp_set_current_user( $user_id );

		$force_gate_id = function () {
			return $this->gate_id;
		};
		add_filter( 'newspack_content_gate_post_id', $force_gate_id );

		$meta_key = Metering::METERING_META_KEY . '_' . $this->gate_id;
		$before   = get_user_meta( $user_id, $meta_key, true );

		try {
			$data = $this->rest_get( '/wp/v2/posts', [ 'include' => [ $this->gated_post_id ] ] );
		} finally {
			remove_filter( 'newspack_content_gate_post_id', $force_gate_id );
		}

		$after = get_user_meta( $user_id, $meta_key, true );

		$this->assertSame(
			$before,
			$after,
			'A REST read must not record metered consumption.'
		);

		// The flip side of the short-circuit: a reader metering would have let
		// through instead receives the teaser. An API read must not silently
		// spend allowance, so this reader sees what an un-metered restricted
		// reader would see. A future change that quietly restores metering on
		// the REST path should fail this, not pass silently.
		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data[0]['content']['rendered'],
			'A reader metering would have admitted must still receive the teaser over REST, not the full body.'
		);
		$this->assertStringContainsString(
			'Free paragraph one.',
			$data[0]['content']['rendered'],
			'The teaser must still be served in place of the withheld body.'
		);
	}

	/**
	 * Drives WP_REST_Server::serve_request() directly and returns the headers
	 * it actually queued to send, plus the decoded response body.
	 *
	 * Note that `rest_do_request()` -- what `rest_get()` above uses -- is only
	 * rest_get_server()->dispatch( $request ); it never reaches
	 * WP_REST_Server::serve_request(), which is where core resolves the
	 * `rest_send_nocache_headers` filter and turns a true result into a real
	 * Cache-Control header (see wp_get_nocache_headers() and its call site
	 * near class-wp-rest-server.php:481). A test that only asserts the
	 * filter's return value proves the opt-in was registered, not that a
	 * header was ever emitted. This helper closes that gap by exercising
	 * serve_request() itself.
	 *
	 * This depends on `Spy_REST_Server`, the WP core test-lib server
	 * subclass (wordpress-tests-lib/includes/spy-rest-server.php) that
	 * overrides send_header() to record into $sent_headers instead of
	 * calling PHP's real header() -- avoiding "headers already sent" and
	 * letting the headers be inspected directly. It also wraps serve_request()
	 * in ob_start()/ob_get_clean() to capture the echoed JSON body into
	 * $sent_body, decoded below for callers that need to assert on the
	 * response content, not just its headers. Core's own test bootstrap
	 * (wordpress-tests-lib/includes/bootstrap.php) filters
	 * `wp_rest_server_class` to hand back Spy_REST_Server for every
	 * rest_get_server() call in the process, including the one this class's
	 * own set_up() re-triggers via rest_api_init -- so no extra
	 * initialization is required here. The assertInstanceOf() guard below
	 * exists so that if a future core or tests-lib change ever drops that
	 * filter, this fails loudly instead of silently asserting against an
	 * empty $sent_headers array.
	 *
	 * @param string $route  REST route.
	 * @param array  $params Query parameters.
	 * @return array {
	 *     @type array $headers Headers Spy_REST_Server recorded ($header => $value).
	 *     @type mixed $data    The response body, JSON-decoded.
	 * }
	 */
	protected function serve_request_and_capture_headers( $route, $params = [] ) {
		$server = rest_get_server();
		$this->assertInstanceOf(
			\Spy_REST_Server::class,
			$server,
			'This assertion drives serve_request() to capture real headers; it depends on the WP core test bootstrap handing back Spy_REST_Server.'
		);

		$previous_method = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$previous_get    = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $params;

		try {
			$server->serve_request( $route );
		} finally {
			if ( null === $previous_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $previous_method;
			}
			$_GET = $previous_get;
		}

		return [
			'headers' => $server->sent_headers,
			'data'    => json_decode( $server->sent_body, true ),
		];
	}

	/**
	 * Gated and entitled reads both opt out of shared caches -- proven by the
	 * Cache-Control header serve_request() actually sends, not merely by the
	 * `rest_send_nocache_headers` filter's return value. The filter having
	 * fired is necessary but not sufficient: only serve_request() consumes
	 * it to produce the header a real cache would see, so asserting the
	 * filter alone can pass while no header is ever emitted.
	 *
	 * The entitled case matters most: that response is not modified, but it
	 * is reader-specific, and caching it would serve a full body to the next
	 * caller. It is deliberately built as an ANONYMOUS entitled reader --
	 * admitted through a custom_access institutional rule, never
	 * wp_set_current_user()-logged-in -- rather than a logged-in subscriber.
	 * WP_REST_Server::serve_request() resolves `rest_send_nocache_headers`
	 * with a default of `is_user_logged_in()` (class-wp-rest-server.php:479),
	 * so a logged-in "entitled" reader gets a no-store Cache-Control header
	 * from core's own baseline regardless of whether this plugin's own
	 * add_filter( 'rest_send_nocache_headers', '__return_true' ) in
	 * Content_Gate::filter_rest_response() ever runs -- that data set would
	 * stay green even if that add_filter() call were deleted outright.
	 * A logged-in-subscriber version of this case stays green even when that
	 * add_filter() call moves after the `null === $restriction` check it
	 * currently precedes, so it cannot be what guards it. An anonymous entitled reader
	 * has no such baseline to hide behind, so this is the version that
	 * actually exercises Content_Gate::filter_rest_response()'s own
	 * contribution to the response headers.
	 *
	 * @dataProvider cache_posture_provider
	 * @param bool $entitled Whether the reader passes the gate.
	 */
	public function test_gated_routes_opt_out_of_shared_caches( $entitled ) {
		wp_set_current_user( 0 );

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$original_remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		$original_cookie      = $_COOKIE[ IP_Access_Rule::COOKIE_NAME ] ?? null;
		// phpcs:enable

		if ( $entitled ) {
			$institution_id = Institution::create( 'Test University', '', [ 'ip_range' => '10.0.0.0/8' ] );
			// save_post_np_institution already invalidates this on create; cleared
			// again defensively, matching the pattern this plugin's own
			// content-gates.php suite uses around Institution::create().
			delete_transient( Institution::TRANSIENT_KEY );

			Content_Gate::update_gate_settings(
				$this->gate_id,
				[
					'title'         => 'REST Gate',
					'status'        => 'publish',
					'priority'      => 0,
					'content_rules' => [
						[
							'slug'  => 'specific_posts',
							'value' => [ $this->gated_post_id ],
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
					// Admits an anonymous visitor via the institution rule's
					// supports_anonymous bypass (Access_Rules::evaluate_anonymous_rules(),
					// consulted by Content_Restriction_Control::is_post_restricted()
					// before registration mode would otherwise restrict them) --
					// entitlement with no WP login involved at any point.
					'custom_access' => [
						'active'       => true,
						'metering'     => [
							'enabled' => false,
							'count'   => 0,
							'period'  => 'month',
						],
						'gate_id'      => 0,
						'access_rules' => [
							[
								[
									'slug'  => 'institution',
									'value' => [ $institution_id ],
								],
							],
						],
					],
				]
			);
			$this->reset_restriction_cache();

			// The IP-access bypass cookie is what lets Institution::user_matches_institution()
			// evaluate the visitor's IP for an anonymous request server-side at all --
			// see its own docblock. Without it this scenario would be restricted, not entitled.
			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			$_SERVER['REMOTE_ADDR']                 = '10.1.2.3';
			$_COOKIE[ IP_Access_Rule::COOKIE_NAME ] = '1';
			// phpcs:enable
		}

		try {
			$result = $this->serve_request_and_capture_headers(
				'/wp/v2/posts',
				[ 'include' => [ $this->gated_post_id ] ]
			);
		} finally {
			if ( $entitled ) {
				// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
				if ( null === $original_remote_addr ) {
					unset( $_SERVER['REMOTE_ADDR'] );
				} else {
					$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
				}
				if ( null === $original_cookie ) {
					unset( $_COOKIE[ IP_Access_Rule::COOKIE_NAME ] );
				} else {
					$_COOKIE[ IP_Access_Rule::COOKIE_NAME ] = $original_cookie;
				}
				// phpcs:enable
				delete_transient( Institution::TRANSIENT_KEY );
				$this->reset_restriction_cache();
			}
		}

		$this->assertArrayHasKey(
			'Cache-Control',
			$result['headers'],
			'A response whose body depends on reader entitlement must not be shared-cached.'
		);
		$this->assertStringContainsString(
			'no-store',
			$result['headers']['Cache-Control'],
			'A response whose body depends on reader entitlement must not be shared-cached.'
		);

		if ( $entitled ) {
			// Prove the reader really was admitted -- nothing substituted -- so the
			// no-store assertion above is guarding a response that actually needs it.
			$this->assertStringContainsString(
				self::BODY_SENTINEL,
				$result['data'][0]['content']['rendered'],
				'An anonymous reader admitted via the institutional rule must receive the full body, unmodified.'
			);
		}
	}

	/**
	 * Entitled and anonymous cases for the cache posture test.
	 *
	 * @return array[]
	 */
	public function cache_posture_provider() {
		return [
			'anonymous reader' => [ false ],
			'entitled reader'  => [ true ],
		];
	}

	/**
	 * A site with no published gate must not force no-cache headers on an
	 * ordinary REST read -- proven by the absence of a forced no-store
	 * Cache-Control header from serve_request(), not merely by the
	 * `rest_send_nocache_headers` filter's return value (see
	 * serve_request_and_capture_headers()'s docblock for why the filter
	 * alone is not sufficient evidence).
	 *
	 * Without that guard, filter_rest_response() reaches the
	 * `rest_send_nocache_headers` opt-in for every REST-exposed post type,
	 * regardless of whether anything on the site could restrict a post -- an
	 * attachment read (`/wp/v2/media`) is enough to flip it.
	 */
	public function test_rest_reads_do_not_force_nocache_headers_without_a_restriction_source() {
		wp_update_post(
			[
				'ID'          => $this->gate_id,
				'post_status' => 'draft',
			]
		);
		wp_set_current_user( 0 );

		$result  = $this->serve_request_and_capture_headers( '/wp/v2/posts/' . $this->open_post_id );
		$headers = $result['headers'];

		$this->assertStringNotContainsString(
			'no-store',
			$headers['Cache-Control'] ?? '',
			'A site with no published gate must not force no-cache headers on REST reads.'
		);
	}

	// NOTE: filter_rest_response() also bails when Memberships::is_active(),
	// matching get_restriction_for_post()'s own unconditional Memberships
	// deferral ("Don't apply our restriction strategy if Woo Memberships is
	// active") a few lines below -- so a Memberships site can never be
	// restricted by this filter regardless of gates, and must not force
	// no-cache headers either. Deliberately not covered by an automated test
	// here: Memberships::is_active() is `class_exists( 'WC_Memberships' ) &&
	// function_exists( 'wc_memberships' )` with no filter to stub, so making
	// it true for one test means permanently declaring those globally in
	// this PHPUnit process -- there is no way to undeclare a class -- which
	// would silently flip Memberships::is_active() to true for every test
	// that runs afterward in the same run, including unrelated ones
	// elsewhere in the suite that assume it is false by default.

	/**
	 * A publisher plugin that restricts a post by answering
	 * `newspack_is_post_restricted` directly -- with no published Newspack
	 * gate and no Memberships -- ships that post unrestricted over REST
	 * unless it also opts back in via `newspack_content_gate_has_restriction_source`,
	 * exactly mirroring the feed path's own documented, escapable guard (see
	 * Test_Feed_Restriction::test_restriction_source_filter_opts_a_gateless_site_back_in()
	 * and Content_Gate::has_first_party_restriction_source()'s docblock).
	 *
	 * The guard has to resolve the filter, not just the gate lookup: inlining
	 * has_first_party_restriction_source()'s logic without the
	 * `apply_filters( 'newspack_content_gate_has_restriction_source', … )`
	 * call leaves a site that legitimately opts back in through that filter
	 * ungated over REST -- an entitlement verdict the front end and the feed
	 * both honor.
	 */
	public function test_third_party_restriction_source_opt_in_is_honored_over_rest() {
		// The layout post a real gate would have resolved to, forced below so
		// rendering doesn't depend on Content_Restriction_Control's own
		// post-to-gate map, which our forced `newspack_is_post_restricted`
		// callback bypasses (nothing populates it for this post/user).
		// Otherwise get_gate_layout_id() falls through to false, and
		// get_post( false ) resolves to whatever the global $post happens to
		// be rather than "no gate layout" -- see get_inline_gate_html()'s own
		// docblock. Same technique as test_edit_context_is_untouched().
		$gate_layout_id = Content_Gate::get_registration_settings( $this->gate_id )['gate_layout_id'];

		// No published gate: draft the one this class's set_up() creates, so
		// Content_Gate::has_first_party_restriction_source() answers false on
		// its own, and $this->gated_post_id -- specific_posts-targeted by that
		// same gate -- is no longer matched by any real gate either. Its
		// layout post still exists regardless. Using $this->gated_post_id
		// rather than $this->open_post_id here: its three-paragraph body with
		// visible_paragraphs defaulting to 2 actually gets truncated, unlike
		// open_post_id's single short paragraph, which the teaser would
		// reproduce verbatim and so couldn't distinguish gated from ungated.
		wp_update_post(
			[
				'ID'          => $this->gate_id,
				'post_status' => 'draft',
			]
		);

		// Stands in for publisher custom code answering the public
		// `newspack_is_post_restricted` contract directly.
		$restrict_everything = function () {
			return true;
		};
		$force_layout         = function () use ( $gate_layout_id ) {
			return $gate_layout_id;
		};
		add_filter( 'newspack_is_post_restricted', $restrict_everything, 99 );
		add_filter( 'newspack_content_gate_layout_id', $force_layout );
		wp_set_current_user( 0 );

		try {
			$unopted_in_data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

			// Sanity, matching the feed path's own documented trade-off: without
			// the opt-in filter, a site with no published gate is not treated
			// as having a restriction source, so this ships unrestricted.
			$this->assertStringContainsString(
				self::BODY_SENTINEL,
				$unopted_in_data['content']['rendered'],
				'Sanity: without the opt-in filter, a gateless site is not treated as having a restriction source.'
			);

			add_filter( 'newspack_content_gate_has_restriction_source', '__return_true' );
			$opted_in_data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );
			remove_filter( 'newspack_content_gate_has_restriction_source', '__return_true' );
		} finally {
			remove_filter( 'newspack_is_post_restricted', $restrict_everything, 99 );
			remove_filter( 'newspack_content_gate_layout_id', $force_layout );
		}

		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$opted_in_data['content']['rendered'],
			'The newspack_content_gate_has_restriction_source opt-in must be honored over REST, the same as it is for the feed.'
		);
		$this->assertSame(
			'closed',
			$opted_in_data['comment_status'],
			'A third-party restriction verdict must still close comments over REST once opted in.'
		);
		$this->assertTrue(
			apply_filters( 'rest_send_nocache_headers', false ),
			'A third-party restriction verdict must still force no-cache headers over REST once opted in.'
		);
	}

	/**
	 * SECURITY REGRESSION: an in-process REST dispatch during a front-end page
	 * render must not disarm gating for the post that render is showing.
	 *
	 * `rest_prepare_{$post_type}` fires whenever WP_REST_Posts_Controller
	 * prepares an item, no matter how the request was dispatched — including
	 * an in-process rest_do_request() / rest_get_server()->dispatch() call
	 * made from inside an ordinary page render. Real dispatchers exist and
	 * run during page rendering: co-authors-plus (php/blocks/class-blocks.php,
	 * two call sites), newspack-network's hub Woo store
	 * (includes/hub/stores/class-woo-store.php), and newspack-community's
	 * moderation list table (includes/admin/class-foundation-moderation-list-table.php)
	 * all dispatch the REST API in-process while a page is still rendering.
	 *
	 * Sequence under test, mirroring that real-world order: a REST read of
	 * one gated post happens first (standing in for the in-process
	 * dispatch), then the front-end render of a DIFFERENT gated post happens
	 * second, in the same process, with NO reset of
	 * Content_Gate::$gate_rendered in between — production gets no reset
	 * either, a fresh HTTP request gets a fresh PHP process, and the two
	 * "requests" here are actually one process by construction. If the REST
	 * read claims that flag as a side effect, the front-end render's own
	 * restrict_post() sees has_rendered() already true and bails, serving
	 * the second post's full body on the public front end. Deliberately two
	 * DIFFERENT posts, not the same one twice: that is what proves the flag
	 * is a global side effect of the REST read rather than something scoped
	 * to the post REST actually touched.
	 */
	public function test_in_process_rest_dispatch_during_page_render_does_not_disarm_front_end_gating() {
		$front_end_post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Front-end render target',
				// Same three-paragraph shape as the primary fixture in set_up():
				// with visible_paragraphs defaulting to 2, a single-paragraph body
				// can't distinguish a teaser from the full body.
				'post_content' => '<!-- wp:paragraph --><p>Free paragraph one.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Free paragraph two.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>' . self::BODY_SENTINEL . '</p><!-- /wp:paragraph -->',
			]
		);
		$this->configure_gate( [ $this->gated_post_id, $front_end_post_id ] );
		wp_set_current_user( 0 );

		// Step 1: an in-process REST dispatch of a DIFFERENT gated post,
		// standing in for a block or integration dispatching the REST API
		// from inside a page render that is showing $front_end_post_id.
		$this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		// Step 2: the front-end render of $front_end_post_id, in the same
		// process, immediately afterward. No reset in between.
		$this->go_to( get_permalink( $front_end_post_id ) );
		the_post();
		$front_end = apply_filters( 'the_content', get_post( $front_end_post_id )->post_content );

		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$front_end,
			'An in-process REST dispatch during a page render must not disarm gating for the post that render is showing.'
		);
	}

	/**
	 * The same post yields the same gated string on both paths.
	 *
	 * Both substitute after the standard the_content chain — the front end at
	 * RESTRICTION_PRIORITY (999) and PHP_INT_MAX, REST after core has already
	 * rendered — so the two strings are expected to match exactly.
	 */
	public function test_rest_and_front_end_produce_the_same_gated_string() {
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		// No reset of Content_Gate::$gate_rendered needed between these two
		// steps: filter_rest_response() resolves through get_restriction_for_post(),
		// which deliberately never calls mark_gate_as_rendered() (see its own
		// docblock) — that lock is restrict_post()'s alone to claim, so the
		// REST call above has no effect on it.
		$this->go_to( get_permalink( $this->gated_post_id ) );
		the_post();
		$front_end = apply_filters( 'the_content', get_post( $this->gated_post_id )->post_content );

		// The registration block's form id comes from wp_unique_id(), a
		// process-wide counter (see get_form_id() in
		// src/blocks/reader-registration/index.php). Its own docblock says the
		// id "doesn't need to be predictable nor consistent across page
		// renders" — real traffic renders exactly one of these two paths per
		// request, never both. This test renders the same post twice in one
		// process to compare them, which is the one situation where that
		// counter is guaranteed to disagree between the two calls regardless
		// of whether the gate substitution itself is correct. Normalizing it
		// out is required for the comparison to mean anything; with it
		// normalized, the two strings match byte-for-byte, which is the
		// parity claim holding, not being weakened.
		$normalize_form_id = static function ( $content ) {
			return preg_replace( '/newspack-register-\d+/', 'newspack-register-N', $content );
		};

		$this->assertSame(
			$normalize_form_id( trim( $front_end ) ),
			$normalize_form_id( trim( $data['content']['rendered'] ) ),
			'A gated post should read identically on both paths.'
		);
	}

	/**
	 * An overlay-style gate withholds the body and emits no inline gate.
	 */
	public function test_overlay_style_gate_returns_the_teaser_only() {
		// The 'style' meta that controls inline-vs-overlay rendering lives on
		// the gate LAYOUT post, not on the gate post itself: Content_Gate::
		// create_gate() auto-creates a separate layout post per mode and
		// stores its ID under registration.gate_layout_id (see set_up(),
		// which passes 'gate_id' => 0 and lets create_gate() generate one).
		// get_inline_gate_content_for_post() reads style from that layout
		// post; $this->gate_id is a different post entirely.
		$gate_layout_id = Content_Gate::get_registration_settings( $this->gate_id )['gate_layout_id'];
		update_post_meta( $gate_layout_id, 'style', 'overlay' );
		wp_set_current_user( 0 );

		$data = $this->rest_get( '/wp/v2/posts/' . $this->gated_post_id );

		$this->assertStringNotContainsString(
			self::BODY_SENTINEL,
			$data['content']['rendered'],
			'An overlay gate still withholds the body over REST.'
		);
		// Every class this codebase actually renders for a gate — inline or
		// overlay — is prefixed 'newspack-content-gate' (see
		// trait-content-gate-layout.php); the bare substring 'newspack-gate'
		// never occurs anywhere in the plugin's markup, so it can never
		// distinguish an overlay gate from an inline one. 'newspack-content-gate__inline-gate'
		// is what get_inline_gate_content_for_post() actually emits when style
		// resolves to 'inline'; its absence is genuine evidence
		// that get_inline_gate_html() returned the empty string this claim
		// requires for a non-inline style.
		$this->assertStringNotContainsString(
			'newspack-content-gate__inline-gate',
			$data['content']['rendered'],
			'The overlay is a front-end affordance and has no place in the payload.'
		);
	}
}
