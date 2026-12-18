<?php
/**
 * Class Test Public Page REST Access
 *
 * @package Newspack_Newsletters
 */

/**
 * Who can read a newsletter through the core REST routes.
 *
 * A newsletter's `is_public` flag decides whether it has a web page. Core treats any
 * `publish` post of a public post type as readable by anyone, so these tests hold the
 * REST routes, and the other machine-readable surfaces, to the front end's rule.
 */
class Public_Page_REST_Access_Test extends WP_UnitTestCase {
	/**
	 * A sent newsletter with no public page.
	 *
	 * @var int
	 */
	private $gated_id;

	/**
	 * A sent newsletter with a public page.
	 *
	 * @var int
	 */
	private $public_id;

	/**
	 * Register the CPT and reset the REST server so the routes register fresh.
	 */
	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = null;
		\Newspack_Newsletters::register_cpt();

		// `test-controlled-statuses.php` covers the front-end correction, and it cannot run
		// here: it decides whether to `header()` and `exit` from
		// `is_front_end_page_request()`, which reads the `REST_REQUEST` constant that
		// `rest_do_request()` never defines, so in the harness it mistakes these reads for
		// page views. The test case backs up and restores hooks around each test.
		remove_action( 'the_post', [ 'Newspack_Newsletters', 'fix_public_status' ] );

		$this->gated_id  = $this->make_newsletter( 'Gated Newsletter', false );
		$this->public_id = $this->make_newsletter( 'Public Newsletter', true );
	}

	/**
	 * Reset the REST server.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Create a sent newsletter.
	 *
	 * The flag is written with no current user on purpose: the capability guard on
	 * `is_public` blocks the escalating direction, and these tests are about reads.
	 *
	 * @param string $title     Post title, which for a newsletter is its subject line.
	 * @param bool   $is_public Whether the newsletter has a public page.
	 * @param int    $author_id Author id, 0 for none.
	 *
	 * @return int Newsletter post ID.
	 */
	private function make_newsletter( $title, $is_public, $author_id = 0 ) {
		$post_id = self::factory()->post->create(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $title . ' Body',
				'post_author'  => $author_id,
			]
		);
		if ( $is_public ) {
			update_post_meta( $post_id, 'is_public', true );
		}
		return $post_id;
	}

	/**
	 * Create an approved comment.
	 *
	 * @param int    $post_id Post the comment belongs to.
	 * @param string $content Comment body.
	 *
	 * @return int Comment ID.
	 */
	private function make_comment( $post_id, $content ) {
		return self::factory()->comment->create(
			[
				'comment_post_ID'  => $post_id,
				'comment_content'  => $content,
				'comment_approved' => '1',
			]
		);
	}

	/**
	 * The item route for a newsletter.
	 *
	 * @param int    $post_id Newsletter post ID.
	 * @param string $cpt     Post type, to vary the route's case.
	 *
	 * @return string Route.
	 */
	private function item_route( $post_id, $cpt = null ) {
		return '/wp/v2/' . ( $cpt ?? \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) . '/' . $post_id;
	}

	/**
	 * Requesters who hold no editing access, and the status each should get.
	 */
	public function reader_provider() {
		return [
			'logged out' => [ null, 401 ],
			'subscriber' => [ 'subscriber', 403 ],
		];
	}

	/**
	 * A newsletter with no public page is not readable by anyone who cannot edit it.
	 *
	 * A sent newsletter sits at `publish`, which core reads as readable by all.
	 *
	 * @dataProvider reader_provider
	 * @param string|null $role     Role, or null for a logged-out request.
	 * @param int         $expected Expected status.
	 */
	public function test_a_newsletter_with_no_public_page_is_not_readable( $role, $expected ) {
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );

		$routes = [
			$this->item_route( $this->gated_id ),
			// Core matches routes case-insensitively, so this row holds the guard to the
			// dispatched controller, whatever the case of the route text.
			$this->item_route( $this->gated_id, strtoupper( \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) ),
		];

		foreach ( $routes as $route ) {
			foreach ( [ 'GET', 'HEAD' ] as $method ) {
				$response = rest_do_request( new WP_REST_Request( $method, $route ) );
				$this->assertSame( $expected, $response->get_status(), "$method $route" );
				$this->assertStringNotContainsString( 'Gated Newsletter Body', wp_json_encode( $response->get_data() ), "$method $route" );
			}
		}
	}

	/**
	 * The collection route leaves it out too, and says so in its count. Skipping the
	 * post while still counting it would leak how many there are and break paging.
	 *
	 * @dataProvider reader_provider
	 * @param string|null $role Role, or null for a logged-out request.
	 */
	public function test_the_collection_leaves_out_a_newsletter_with_no_public_page( $role ) {
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringNotContainsString( 'Gated Newsletter Body', wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ $this->public_id ], wp_list_pluck( $response->get_data(), 'id' ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * A newsletter with a public page stays readable. The page is the point of the flag,
	 * and the fix must not close the routes on the newsletters that have one.
	 *
	 * @dataProvider reader_provider
	 * @param string|null $role Role, or null for a logged-out request.
	 */
	public function test_a_newsletter_with_a_public_page_stays_readable( $role ) {
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $this->public_id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Public Newsletter Body', wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The ways a flag-less newsletter's meta can read in the database. A `false` write
	 * through `update_post_meta()` stores an empty string, and `'0'` covers an older row.
	 * The absent-row case is the one the rest of this file uses.
	 */
	public function falsy_flag_provider() {
		return [
			'empty string' => [ '' ],
			'zero'         => [ '0' ],
		];
	}

	/**
	 * A stored falsy flag is gated the same way an absent one is, on both routes. The two
	 * routes reach the flag by different means, one reading the meta in PHP and the other
	 * matching it in SQL, so this holds them to one answer.
	 *
	 * @dataProvider falsy_flag_provider
	 * @param string $stored The meta value as it sits in the database.
	 */
	public function test_a_stored_falsy_flag_is_gated_like_an_absent_one( $stored ) {
		update_post_meta( $this->gated_id, 'is_public', $stored );
		wp_set_current_user( 0 );

		$item = rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $this->gated_id ) ) );
		$this->assertSame( 401, $item->get_status(), 'Item route.' );

		$collection = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) );
		$this->assertSame( [ $this->public_id ], wp_list_pluck( $collection->get_data(), 'id' ), 'Collection route.' );
		$this->assertSame( 1, (int) $collection->get_headers()['X-WP-Total'], 'Collection route.' );
	}

	/**
	 * A query string shadows the ID matched from the path, and the controller reads the
	 * shadowing value, so the gate has to read it the same way. Narrowing the gate to the
	 * path's ID would serve a gated newsletter from a public one's route.
	 */
	public function test_an_id_in_the_query_string_cannot_borrow_a_public_newsletters_route() {
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', $this->item_route( $this->public_id ) );
		$request->set_param( 'id', $this->gated_id );
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
		$this->assertStringNotContainsString( 'Gated Newsletter Body', wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The refusal lands before the response is prepared, so the gated newsletter never
	 * reaches `the_post`, where `fix_public_status()` would change its status and where
	 * a later gate (on `rest_prepare_newspack_nl_cpt`, say) would already be too late to
	 * keep the body out.
	 */
	public function test_a_refused_read_never_sets_up_the_gated_newsletter() {
		wp_set_current_user( 0 );

		$set_up = [];
		add_action(
			'the_post',
			static function ( $post ) use ( &$set_up ) {
				$set_up[] = $post->ID;
			}
		);

		rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $this->gated_id ) ) );
		$this->assertNotContains( $this->gated_id, $set_up, 'Item read.' );

		rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) );
		$this->assertNotContains( $this->gated_id, $set_up, 'Collection read.' );
		$this->assertContains( $this->public_id, $set_up, 'The collection read did set up the public newsletter, so the spy is live.' );
	}

	/**
	 * Only the item route is gated by ID. On the collection route `id` is no parameter at
	 * all, so a request carrying a gated one is answered as a plain list, and refusing it
	 * would tell the caller which IDs are gated newsletters.
	 */
	public function test_a_collection_route_with_an_id_argument_is_left_to_core() {
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT );
		$request->set_param( 'id', $this->gated_id );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ $this->public_id ], wp_list_pluck( $response->get_data(), 'id' ) );
	}

	/**
	 * Another post type's route answers for a newsletter's ID as it does for any ID that
	 * isn't one of its posts, so the response does not reveal which IDs are gated.
	 */
	public function test_another_post_types_route_does_not_reveal_a_gated_newsletter() {
		wp_set_current_user( 0 );

		$gated   = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->gated_id ) );
		$missing = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . ( $this->public_id + 1000 ) ) );

		$this->assertSame( $missing->get_status(), $gated->get_status() );
		$this->assertSame( $missing->get_data()['code'], $gated->get_data()['code'] );
	}

	/**
	 * A meta query already on the request is kept and the flag is required on top of it.
	 * The filter runs last, so this is what it sees whenever another filter has added a
	 * clause first.
	 */
	public function test_an_existing_meta_query_is_kept_and_the_query_is_marked() {
		wp_set_current_user( 0 );

		$incoming = [
			'relation' => 'OR',
			[
				'key'   => 'some_key',
				'value' => 'a',
			],
			[
				'key'   => 'some_key',
				'value' => 'b',
			],
		];

		$args = \Newspack\Newsletters\Public_Page_Access::restrict_collection_reads(
			[ 'meta_query' => $incoming ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Fixture for the filter under test.
			new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT )
		);

		$this->assertSame(
			$incoming,
			$args['meta_query'],
			'The request keeps its own meta query: the gate clause is SQL, because it has to name post_author.'
		);
		$this->assertSame(
			\Newspack\Newsletters\Public_Page_Access::MARKER_NEWSLETTER_ROWS,
			$args[ \Newspack\Newsletters\Public_Page_Access::QUERY_MARKER_KEY ],
			'The query is marked, so `filter_marked_queries()` adds the clause in `posts_where`.'
		);
	}

	/**
	 * Someone who can edit newsletters gets the request's own meta query back untouched.
	 */
	public function test_an_existing_meta_query_is_untouched_for_an_editor() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$incoming = [ [ 'key' => 'some_key' ] ];
		$args     = \Newspack\Newsletters\Public_Page_Access::restrict_collection_reads(
			[ 'meta_query' => $incoming ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Fixture for the filter under test.
			new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT )
		);

		$this->assertSame( $incoming, $args['meta_query'] );
	}

	/**
	 * The core search route returns a post's title and permalink. A newsletter's title
	 * is its subject line, so a gated one must not appear there either.
	 *
	 * @dataProvider reader_provider
	 * @param string|null $role Role, or null for a logged-out request.
	 */
	public function test_the_search_route_leaves_out_a_newsletter_with_no_public_page( $role ) {
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );

		foreach ( [ 'any', \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ] as $subtype ) {
			$request = new WP_REST_Request( 'GET', '/wp/v2/search' );
			$request->set_param( 'type', 'post' );
			$request->set_param( 'subtype', $subtype );
			$request->set_param( 'per_page', 100 );
			$response = rest_do_request( $request );

			$this->assertSame( 200, $response->get_status(), "subtype=$subtype" );
			$titles = wp_list_pluck( $response->get_data(), 'title' );
			$this->assertNotContains( 'Gated Newsletter', $titles, "subtype=$subtype" );
			$this->assertContains( 'Public Newsletter', $titles, "subtype=$subtype" );
		}
	}

	/**
	 * The search route runs one query over every public post type, so the clause that
	 * holds newsletters back must pass ordinary posts through untouched. Without this,
	 * the obvious implementation empties the whole result set.
	 */
	public function test_the_search_route_still_returns_other_post_types() {
		self::factory()->post->create(
			[
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_title'  => 'An Ordinary Post',
			]
		);
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', '/wp/v2/search' );
		$request->set_param( 'type', 'post' );
		$request->set_param( 'subtype', 'any' );
		$request->set_param( 'per_page', 100 );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'An Ordinary Post', wp_list_pluck( $response->get_data(), 'title' ) );
	}

	/**
	 * Core's oEmbed endpoint answers for any publicly viewable post and returns its
	 * title and author, without going through `the_post`.
	 */
	public function test_a_newsletter_with_no_public_page_is_not_embeddable() {
		wp_set_current_user( 0 );

		$this->assertFalse( is_post_embeddable( $this->gated_id ), 'Gated newsletter.' );
		$this->assertTrue( is_post_embeddable( $this->public_id ), 'Public newsletter.' );
		$this->assertFalse( (bool) get_oembed_response_data( $this->gated_id, 600 ), 'Gated newsletter oEmbed data.' );
	}

	/**
	 * Embedding another post type is not this gate's business.
	 */
	public function test_another_post_type_stays_embeddable() {
		$plain_post = self::factory()->post->create(
			[
				'post_type'   => 'post',
				'post_status' => 'publish',
			]
		);
		wp_set_current_user( 0 );

		$this->assertTrue( is_post_embeddable( $plain_post ) );
	}

	/**
	 * Roles that can edit newsletters, down to the lowest the editor serves.
	 */
	public function reads_every_newsletter_provider() {
		return [
			'editor'        => [ 'editor' ],
			'administrator' => [ 'administrator' ],
		];
	}

	/**
	 * Roles that can author a newsletter but cannot read everyone else's.
	 *
	 * @return array[]
	 */
	public function below_the_bar_provider() {
		return [
			'contributor' => [ 'contributor' ],
			'author'      => [ 'author' ],
			'subscriber'  => [ 'subscriber' ],
		];
	}

	/**
	 * Anyone who can edit newsletters still reads every one of them. The block editor
	 * loads and saves this post type over REST, so a gate that reached authenticated
	 * reads would break authoring to close a public read.
	 *
	 * @dataProvider reads_every_newsletter_provider
	 * @param string $role Role.
	 */
	public function test_users_who_can_edit_others_newsletters_read_every_newsletter( $role ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$response = rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $this->gated_id ) ) );
		$this->assertSame( 200, $response->get_status(), 'Item route.' );
		$this->assertStringContainsString( 'Gated Newsletter Body', wp_json_encode( $response->get_data() ), 'Item route.' );

		$collection = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) );
		$this->assertSame( 200, $collection->get_status(), 'Collection route.' );
		$this->assertContains( $this->gated_id, wp_list_pluck( $collection->get_data(), 'id' ), 'Collection route.' );
	}

	/**
	 * The editor asks for the edit context, which carries the fields authoring needs.
	 */
	public function test_the_edit_context_still_answers_for_an_editor() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$request = new WP_REST_Request( 'GET', $this->item_route( $this->gated_id ) );
		$request->set_param( 'context', 'edit' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Gated Newsletter Body', $response->get_data()['content']['raw'] );
	}

	/**
	 * The gate is scoped to newsletters. Another public post type keeps core's rule.
	 */
	public function test_another_post_type_is_left_alone() {
		$plain_post = self::factory()->post->create(
			[
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_content' => 'Plain Post Body',
			]
		);
		wp_set_current_user( 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $plain_post ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Plain Post Body', wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The comments route does not answer for a newsletter with no public page.
	 *
	 * `WP_REST_Comments_Controller` asks the post type's own controller whether the post
	 * may be read, which passes any `publish` post, so this gate refuses first. Otherwise
	 * the route serves each comment's body, its author's name, and a `link` carrying the
	 * newsletter's slug.
	 *
	 * @dataProvider reader_provider
	 * @param string|null $role     Role, or null for a logged-out request.
	 * @param int         $expected Expected status.
	 */
	public function test_the_comments_route_refuses_a_gated_newsletter( $role, $expected ) {
		$this->make_comment( $this->gated_id, 'Gated comment' );
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', $this->gated_id );
		$response = rest_do_request( $request );

		$this->assertSame( $expected, $response->get_status() );
		$this->assertSame( 'rest_cannot_read_post', $response->get_data()['code'] );
	}

	/**
	 * A comment on a newsletter that has a public page is still readable.
	 */
	public function test_the_comments_route_still_answers_for_a_public_newsletter() {
		$this->make_comment( $this->public_id, 'Public comment' );
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', $this->public_id );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );
		$this->assertSame( 'Public comment', wp_strip_all_tags( $response->get_data()[0]['content']['rendered'] ) );
	}

	/**
	 * A single comment on a newsletter with no public page is not readable by its ID.
	 *
	 * @dataProvider reader_provider
	 * @param string|null $role     Role, or null for a logged-out request.
	 * @param int         $expected Expected status.
	 */
	public function test_a_single_comment_on_a_gated_newsletter_is_not_readable( $role, $expected ) {
		$comment_id = $this->make_comment( $this->gated_id, 'Gated comment' );
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments/' . $comment_id ) );

		$this->assertSame( $expected, $response->get_status() );
		$this->assertSame( 'rest_cannot_read_post', $response->get_data()['code'] );
	}

	/**
	 * A bare comments collection names no post, so the rule has to hold in the query.
	 *
	 * The count matters as much as the rows: core applies its own per-comment check after
	 * the query, which would leave `X-WP-Total` describing comments the caller cannot read.
	 */
	public function test_the_bare_comments_collection_leaves_out_a_gated_newsletter() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->make_comment( $this->gated_id, 'Gated comment' );
		$this->make_comment( $this->public_id, 'Public comment' );
		$this->make_comment( $post_id, 'Ordinary comment' );
		wp_set_current_user( 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$bodies   = array_map(
			static function ( $comment ) {
				return wp_strip_all_tags( $comment['content']['rendered'] );
			},
			$response->get_data()
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotContains( 'Gated comment', $bodies );
		$this->assertContains( 'Public comment', $bodies );
		$this->assertContains( 'Ordinary comment', $bodies );
		$this->assertSame( '2', (string) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * A gated newsletter's only comment leaves the collection empty, with a total to match.
	 *
	 * `get_items()` runs a second count query when the first page comes back empty, which
	 * is why the clause stays registered for the whole request.
	 */
	public function test_a_collection_emptied_by_the_gate_reports_no_comments() {
		$this->make_comment( $this->gated_id, 'Gated comment' );
		wp_set_current_user( 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $response->get_data() );
		$this->assertSame( '0', (string) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Users who can edit newsletters read their comments on every route.
	 *
	 * @dataProvider reads_every_newsletter_provider
	 * @param string $role Role that can edit newsletters.
	 */
	public function test_users_who_can_edit_others_newsletters_read_every_comment( $role ) {
		$comment_id = $this->make_comment( $this->gated_id, 'Gated comment' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', $this->gated_id );
		$by_post = rest_do_request( $request );
		$by_id   = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments/' . $comment_id ) );
		$bare    = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );

		$this->assertSame( 200, $by_post->get_status() );
		$this->assertCount( 1, $by_post->get_data() );
		$this->assertSame( 200, $by_id->get_status() );
		$this->assertSame( '1', (string) $bare->get_headers()['X-WP-Total'] );
	}

	/**
	 * Comments on another post type are left alone.
	 */
	public function test_comments_on_another_post_type_are_left_alone() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->make_comment( $post_id, 'Ordinary comment' );
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', $post_id );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );
	}

	/**
	 * A privileged read of the collection does not decide what everyone else reads.
	 *
	 * `WP_Comment_Query` caches the ID list and the total under a key built from a slice
	 * of core's own query vars, which drops this class's token and folds in no SQL. Core
	 * builds those args from request params alone, so both callers ask for the same key
	 * and the first one to arrive would otherwise populate it for the other.
	 */
	public function test_a_privileged_read_does_not_prime_the_cache_for_everyone_else() {
		$this->make_comment( $this->gated_id, 'Gated comment' );
		$this->make_comment( $this->public_id, 'Public comment' );

		$this->assert_comment_query_cache_is_live();

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$primed = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$this->assertSame( '2', (string) $primed->get_headers()['X-WP-Total'], 'the editor should see both comments' );

		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$bodies   = array_map(
			static function ( $comment ) {
				return wp_strip_all_tags( $comment['content']['rendered'] );
			},
			$response->get_data()
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotContains( 'Gated comment', $bodies );
		$this->assertContains( 'Public comment', $bodies );
		$this->assertSame( '1', (string) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Render a feed and return its XML.
	 *
	 * `$require_once` is false on purpose: core's feed templates are included with it set,
	 * so only the first feed rendered in a process would emit anything and every later
	 * render would pass a "does not contain" assertion by being empty. The emptiness check
	 * below guards against that, so a no-op cannot read as a pass.
	 *
	 * @param string $url      Feed URL to request.
	 * @param string $template Feed template to render, e.g. `feed-rss2.php`.
	 *
	 * @return string The feed document.
	 */
	private function feed_document( $url, $template ) {
		$this->go_to( $url );

		ob_start();
		// Suppressed because a feed template opens with `header()` and the harness has already
		// sent output, which it would otherwise raise as an error. Core's own feed tests
		// render this way for the same reason.
		@load_template( ABSPATH . WPINC . '/' . $template, false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- See above.
		$xml = (string) ob_get_clean();

		$this->assertNotEmpty( trim( $xml ), "the feed should render a document: $url ($template)" );
		// Well-formedness as well, so a truncated or malformed document cannot pass the
		// negative assertions by being unreadable. libxml keeps its own errors here, since the
		// suite turns a warning into a failure, which would report the parse and leave this
		// assertion unreached.
		$use_internal = libxml_use_internal_errors( true );
		$parsed       = simplexml_load_string( $xml );
		libxml_clear_errors();
		libxml_use_internal_errors( $use_internal );

		$this->assertInstanceOf(
			\SimpleXMLElement::class,
			$parsed,
			"and it should be well-formed XML: $url ($template)"
		);

		return $xml;
	}

	/**
	 * The post IDs a feed request would render.
	 *
	 * The gate runs on the query, so the loop's contents answer for the document: a
	 * newsletter the query never returns cannot reach an item. `set_up()` has removed the
	 * `the_post` correction, so nothing here depends on the status being fixed first, which
	 * is the point of the clause.
	 *
	 * @param string $url Request URL.
	 *
	 * @return int[] Post IDs in the main query.
	 */
	private function feed_post_ids( $url ) {
		$this->go_to( $url );
		$this->assertTrue( $GLOBALS['wp_query']->is_feed, 'the request should resolve to a feed: ' . $url );
		$this->assertFalse( $GLOBALS['wp_query']->is_comment_feed, 'and to a posts feed: ' . $url );

		return wp_list_pluck( (array) $GLOBALS['wp_query']->posts, 'ID' );
	}

	/**
	 * The newsletter archive's feed leaves out a gated newsletter.
	 */
	public function test_the_newsletter_archive_feed_leaves_out_a_gated_newsletter() {
		wp_set_current_user( 0 );
		$ids = $this->feed_post_ids( '/?post_type=' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT . '&feed=rss2' );

		$this->assertNotContains( $this->gated_id, $ids, 'a gated newsletter should not reach the archive feed' );
		$this->assertContains( $this->public_id, $ids, 'and a public one should' );
	}

	/**
	 * A search feed leaves out a gated newsletter matching the search.
	 */
	public function test_a_search_feed_leaves_out_a_gated_newsletter() {
		wp_set_current_user( 0 );
		$ids = $this->feed_post_ids( '/?s=Newsletter&feed=rss2' );

		$this->assertNotContains( $this->gated_id, $ids, 'a gated newsletter should not reach a search feed' );
		// Both fixtures match this search, so the public one proves the clause left the rest
		// of the feed in place.
		$this->assertContains( $this->public_id, $ids, 'and a public one should still reach it' );
	}

	/**
	 * A gated newsletter's own posts feed returns nothing.
	 *
	 * `withoutcomments=1` is what makes this a posts feed: core clears `is_comment_feed` for
	 * it, so the comment-feed clause never sees the request and the document is built from
	 * the loop.
	 */
	public function test_a_gated_newsletters_own_posts_feed_returns_nothing() {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		wp_set_current_user( 0 );

		$ids = $this->feed_post_ids( '/?p=' . $this->gated_id . '&post_type=' . $cpt . '&feed=rss2&withoutcomments=1' );
		$this->assertSame( [], $ids, 'a gated newsletter should leave its own posts feed with no items at all' );

		$ids = $this->feed_post_ids( '/?p=' . $this->public_id . '&post_type=' . $cpt . '&feed=rss2&withoutcomments=1' );
		$this->assertContains( $this->public_id, $ids, 'and a public one should keep it' );
	}

	/**
	 * A gated newsletter's subject line stays out of its comment-feed document.
	 *
	 * `feed-rss2-comments.php` prints `Comments on: <title>` from the queried object, and it
	 * never calls `the_post()`, so the status correction never ran from this route and the
	 * subject line went out on every request. Emptying the loop takes the queried object with
	 * it. The comment items are `restrict_comment_feed_reads()`'s business; this is the
	 * channel header around them.
	 */
	public function test_a_gated_newsletters_comment_feed_document_names_no_subject_line() {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$this->make_comment( $this->gated_id, 'Gated comment' );
		wp_set_current_user( 0 );

		$xml = $this->feed_document( '/?p=' . $this->gated_id . '&post_type=' . $cpt . '&feed=rss2', 'feed-rss2-comments.php' );

		$this->assertStringNotContainsString( 'Gated Newsletter', $xml, 'no subject line in the channel header' );
		$this->assertStringNotContainsString( 'Gated comment', $xml, 'and no comments in it' );
	}

	/**
	 * A gated newsletter stays out of the feeds core renders from the posts loop.
	 *
	 * The route core marks as a comment feed and renders from the posts template. A singular
	 * feed request without `withoutcomments` sets `is_comment_feed`, while `do_feed_rdf()`
	 * takes no comments argument and loads `feed-rdf.php`, which prints the title and the
	 * body. A gate that skipped comment-feed queries therefore served the whole newsletter
	 * here, on the same URL as the posts feed one query var away. `rss` behaves the same way.
	 *
	 * @dataProvider posts_rendering_feed_provider
	 *
	 * @param string $feed     Feed slug in the request.
	 * @param string $template Template core renders for it.
	 */
	public function test_a_gated_newsletter_stays_out_of_a_feed_core_renders_from_the_loop( $feed, $template ) {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		wp_set_current_user( 0 );

		$url = '/?p=' . $this->gated_id . '&post_type=' . $cpt . '&feed=' . $feed;
		$xml = $this->feed_document( $url, $template );

		$this->assertTrue(
			$GLOBALS['wp_query']->is_comment_feed,
			"core marks this request a comment feed, which is what made it a way around the gate: $feed"
		);
		$this->assertSame( [], wp_list_pluck( (array) $GLOBALS['wp_query']->posts, 'ID' ), "no items in the loop: $feed" );
		$this->assertStringNotContainsString( 'Gated Newsletter', $xml, "no subject line or body in the document: $feed" );
		$this->assertStringNotContainsString(
			get_post_field( 'post_name', $this->gated_id ),
			$xml,
			"and no permalink, which carries the slug and neither assertion above would catch: $feed"
		);
	}

	/**
	 * A public newsletter still renders in those same feeds.
	 *
	 * @dataProvider posts_rendering_feed_provider
	 *
	 * @param string $feed     Feed slug in the request.
	 * @param string $template Template core renders for it.
	 */
	public function test_a_public_newsletter_still_renders_in_a_loop_feed( $feed, $template ) {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		wp_set_current_user( 0 );

		$url = '/?p=' . $this->public_id . '&post_type=' . $cpt . '&feed=' . $feed;
		$xml = $this->feed_document( $url, $template );

		// The permalink is what binds here. A title assertion would pass on the channel title
		// alone, with no item rendered, and `feed-rss.php` prints only the excerpt, which the
		// post factory fills with its own text.
		$this->assertStringContainsString(
			get_post_field( 'post_name', $this->public_id ),
			$xml,
			"a public newsletter keeps its feed: $feed"
		);
	}

	/**
	 * The feeds core renders from the posts loop whatever `is_comment_feed` holds.
	 *
	 * @return array[]
	 */
	public function posts_rendering_feed_provider() {
		return [
			'rdf' => [ 'rdf', 'feed-rdf.php' ],
			'rss' => [ 'rss', 'feed-rss.php' ],
		];
	}

	/**
	 * A tag feed leaves out a gated newsletter.
	 *
	 * `Newspack_Newsletters::display_newsletters_in_archives()` adds the post type to tag,
	 * category and author queries, so those feeds carry newsletters without naming the type.
	 */
	public function test_a_tag_feed_leaves_out_a_gated_newsletter() {
		wp_set_object_terms( $this->gated_id, 'embargo', 'post_tag' );
		wp_set_object_terms( $this->public_id, 'embargo', 'post_tag' );
		wp_set_current_user( 0 );

		$ids = $this->feed_post_ids( '/?tag=embargo&feed=rss2' );

		$this->assertNotContains( $this->gated_id, $ids, 'a gated newsletter should not reach a tag feed' );
		$this->assertContains( $this->public_id, $ids, 'and a public one should' );
	}

	/**
	 * The sitewide feed keeps its posts.
	 *
	 * The clause names the newsletter post type alone, so a feed mixing types loses none of
	 * the rest. The ordinary post is what this pins: the sitewide feed asks for `post`, so
	 * the newsletter was never a candidate for it and its absence here proves nothing.
	 */
	public function test_the_sitewide_feed_keeps_its_posts() {
		$post_id = self::factory()->post->create( [ 'post_title' => 'An ordinary post' ] );
		wp_set_current_user( 0 );

		$ids = $this->feed_post_ids( '/?feed=rss2' );

		$this->assertContains( $post_id, $ids, 'an ordinary post should stay in the sitewide feed' );
		$this->assertNotContains( $this->gated_id, $ids, 'and a gated newsletter should stay out of it' );
	}

	/**
	 * Anyone who can read every newsletter still gets one in a feed.
	 *
	 * @dataProvider reads_every_newsletter_provider
	 * @param string $role Role.
	 */
	public function test_users_who_can_read_every_newsletter_get_a_gated_newsletter_in_a_feed( $role ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$ids = $this->feed_post_ids( '/?post_type=' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT . '&feed=rss2' );

		$this->assertContains( $this->gated_id, $ids, $role . ' should still get it' );
	}

	/**
	 * An author does not get their own gated newsletter in a feed.
	 *
	 * The one surface where the author exception is left out on purpose. A feed is
	 * syndication, and this keeps the author out of the query's cache key, which is the same
	 * call the blocks and the sitemap make. `restrict_comment_feed_reads()` goes the other
	 * way, because a comment feed carries no newsletter body.
	 */
	public function test_an_author_does_not_get_their_own_gated_newsletter_in_a_feed() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		wp_set_current_user( $author_id );

		$ids = $this->feed_post_ids( '/?post_type=' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT . '&feed=rss2' );

		$this->assertNotContains( $mine, $ids, 'a feed is public output, so the author exception stays out of it' );
	}

	/**
	 * Nor in a feed core renders from the posts loop.
	 *
	 * The same rule as above, on the routes where it is easiest to lose: `is_comment_feed`
	 * is set for these, so a gate that read the author exception off that flag would hand an
	 * author their own gated newsletter's body on this singular shape. The non-singular
	 * `/comments/feed/rdf/` reaches the loop through the comment clause instead, which is
	 * tracked separately.
	 *
	 * @dataProvider posts_rendering_feed_provider
	 *
	 * @param string $feed     Feed slug in the request.
	 * @param string $template Template core renders for it.
	 */
	public function test_an_author_does_not_get_their_own_gated_newsletter_in_a_loop_feed( $feed, $template ) {
		$cpt       = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		wp_set_current_user( $author_id );

		$xml = $this->feed_document( '/?p=' . $mine . '&post_type=' . $cpt . '&feed=' . $feed, $template );

		$this->assertTrue(
			$GLOBALS['wp_query']->is_comment_feed,
			"core marks this request a comment feed, which is the premise of this test: $feed"
		);
		$this->assertSame( [], wp_list_pluck( (array) $GLOBALS['wp_query']->posts, 'ID' ), "no items in the loop: $feed" );
		$this->assertStringNotContainsString( 'My embargoed draft', $xml, "and nothing of it in the document: $feed" );
		$this->assertStringNotContainsString(
			get_post_field( 'post_name', $mine ),
			$xml,
			"nor its permalink, which carries the slug: $feed"
		);
	}

	/**
	 * The feed dispatch the clause reads is resolved the way core resolves it.
	 *
	 * Three cases, each pinning one line of `renders_comments()`: the pad strip, the
	 * default-feed lookup, and the main-query guard. An author reaching their own gated
	 * newsletter is the signal that the request resolved to a comments slug, since only that
	 * clause carries the author exception; not reaching it means the strict clause applied.
	 * Without these, any of those three lines can be deleted with every other test still
	 * green.
	 */
	public function test_the_feed_dispatch_is_resolved_the_way_core_resolves_it() {
		$cpt       = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		wp_set_current_user( $author_id );

		// The pad core strips before dispatching.
		$ids = $this->feed_post_ids_allowing_comment_feed( '/?p=' . $mine . '&post_type=' . $cpt . '&feed=_rss2' );
		$this->assertContains( $mine, $ids, 'a padded comments slug resolves to the comment-feed clause' );

		// The default feed, which `feed=feed` defers to.
		add_filter( 'default_feed', [ __CLASS__, 'return_atom' ] );
		$ids = $this->feed_post_ids_allowing_comment_feed( '/?p=' . $mine . '&post_type=' . $cpt . '&feed=feed' );
		remove_filter( 'default_feed', [ __CLASS__, 'return_atom' ] );
		$this->assertContains( $mine, $ids, 'and `feed` defers to the site default, here a comments slug' );

		// Core dispatches on the main query, so a secondary one takes the strict clause.
		$secondary = new \WP_Query(
			[
				'p'         => $mine,
				'post_type' => $cpt,
				'feed'      => 'rss2',
			]
		);
		$this->assertNotContains(
			$mine,
			wp_list_pluck( (array) $secondary->posts, 'ID' ),
			'a secondary feed-shaped query takes the strict clause'
		);
	}

	/**
	 * Filter callback returning the atom slug.
	 *
	 * @return string
	 */
	public static function return_atom() {
		return 'atom';
	}

	/**
	 * The post IDs a feed request returns, for a request core marks as a comment feed.
	 *
	 * `feed_post_ids()` asserts the request is not one, which is the right guard for the
	 * posts feeds it serves; these slug cases are comment feeds by construction.
	 *
	 * @param string $url Request URL.
	 *
	 * @return int[] Post IDs in the main query.
	 */
	private function feed_post_ids_allowing_comment_feed( $url ) {
		$this->go_to( $url );
		$this->assertTrue( $GLOBALS['wp_query']->is_feed, 'the request should resolve to a feed: ' . $url );

		return wp_list_pluck( (array) $GLOBALS['wp_query']->posts, 'ID' );
	}

	/**
	 * The comment feed leaves out a gated newsletter.
	 *
	 * `WP_Query` assembles the feeds as a comment query of its own, so they filter a clause
	 * of their own and the route gates never see them.
	 */
	public function test_the_comment_feed_leaves_out_a_gated_newsletter() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->make_comment( $this->gated_id, 'Gated comment' );
		$this->make_comment( $this->public_id, 'Public comment' );
		$this->make_comment( $post_id, 'Ordinary comment' );
		wp_set_current_user( 0 );

		$this->go_to( '/?feed=comments-rss2' );
		$bodies = wp_list_pluck( $GLOBALS['wp_query']->comments, 'comment_content' );

		$this->assertTrue( $GLOBALS['wp_query']->is_comment_feed, 'the request should resolve to a comment feed' );
		$this->assertNotContains( 'Gated comment', $bodies );
		$this->assertContains( 'Public comment', $bodies );
		$this->assertContains( 'Ordinary comment', $bodies );
	}

	/**
	 * Anyone who can edit newsletters still sees every comment in the feed.
	 *
	 * @dataProvider reads_every_newsletter_provider
	 * @param string $role Role.
	 */
	public function test_users_who_can_edit_others_newsletters_see_every_comment_in_the_feed( $role ) {
		$this->make_comment( $this->gated_id, 'Gated comment' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$this->go_to( '/?feed=comments-rss2' );
		$bodies = wp_list_pluck( $GLOBALS['wp_query']->comments, 'comment_content' );

		$this->assertContains( 'Gated comment', $bodies );
	}

	/**
	 * An anonymous read does not decide what a capability holder reads either.
	 *
	 * The reverse of the case above, and the more visible direction: a short list cached
	 * by an anonymous caller would reach an editor as their complete comment list.
	 */
	public function test_an_anonymous_read_does_not_prime_the_cache_for_a_capability_holder() {
		$this->make_comment( $this->gated_id, 'Gated comment' );
		$this->make_comment( $this->public_id, 'Public comment' );
		$this->assert_comment_query_cache_is_live();

		wp_set_current_user( 0 );
		$primed = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$this->assertSame( '1', (string) $primed->get_headers()['X-WP-Total'], 'the anonymous caller should see one comment' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '2', (string) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Taking a newsletter's page away drops it from a comment list cached beforehand.
	 *
	 * `WP_Comment_Query` salts its entry on the comment group's last-changed value alone,
	 * and a write to `is_public` bumps the posts group, so without the invalidation the
	 * list cached while the newsletter had a page keeps being served.
	 */
	public function test_clearing_the_flag_drops_the_newsletter_from_a_cached_comment_list() {
		$this->make_comment( $this->public_id, 'Public comment' );
		$this->assert_comment_query_cache_is_live();
		wp_set_current_user( 0 );

		$primed = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$this->assertSame( '1', (string) $primed->get_headers()['X-WP-Total'], 'the comment is readable while the newsletter has a page' );

		delete_post_meta( $this->public_id, 'is_public' );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '0', (string) $response->get_headers()['X-WP-Total'] );
		$this->assertCount( 0, $response->get_data() );
	}

	/**
	 * A newsletter's own comment feed leaves out its comments.
	 *
	 * The feed gate answers first for this shape: core builds the singular comment query
	 * only while the posts loop holds something, so emptying that loop leaves no comments to
	 * filter and `comment_feed_where` never fires. The gated half therefore pins the outcome,
	 * with the clause standing behind it as a backstop. The public half below is what still
	 * exercises the filter on this route.
	 */
	public function test_a_gated_newsletters_own_comment_feed_leaves_out_its_comments() {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$this->make_comment( $this->gated_id, 'Gated comment' );
		$this->make_comment( $this->public_id, 'Public comment' );
		wp_set_current_user( 0 );

		$this->go_to( '/?p=' . $this->gated_id . '&post_type=' . $cpt . '&feed=rss2' );
		// Cast because the gate empties the posts loop here, and core skips the singular
		// comment query when it is empty, leaving `comments` at its uninitialized null. The
		// public read below cannot hit that, and is cast to keep the two halves alike.
		$gated = wp_list_pluck( (array) $GLOBALS['wp_query']->comments, 'comment_content' );

		$this->assertTrue( $GLOBALS['wp_query']->is_singular, 'the request should resolve to the newsletter' );
		$this->assertTrue( $GLOBALS['wp_query']->is_comment_feed, 'the request should resolve to a comment feed' );
		$this->assertNotContains( 'Gated comment', $gated );

		$this->go_to( '/?p=' . $this->public_id . '&post_type=' . $cpt . '&feed=rss2' );
		$public = wp_list_pluck( (array) $GLOBALS['wp_query']->comments, 'comment_content' );

		$this->assertContains( 'Public comment', $public, 'a public newsletter keeps its own comment feed' );
	}

	/**
	 * A gated newsletter's own comment feed names nothing.
	 *
	 * The clause filter above empties the feed of comments, and the document used to render
	 * around them: its channel title was `Comments on: <subject line>`. This is the surface
	 * the front end's `the_post` correction cannot reach, because
	 * `feed-rss2-comments.php` never calls `the_post()`.
	 */
	public function test_a_gated_newsletters_comment_feed_names_nothing() {
		$cpt     = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$embargo = $this->make_newsletter( 'Embargoed merger talks', false );
		wp_update_post(
			[
				'ID'           => $embargo,
				'post_content' => 'SECRETBODYMARKER the merger closes on Friday.',
			]
		);
		wp_set_current_user( 0 );
		$document = $this->request_comment_feed( '/?p=' . $embargo . '&post_type=' . $cpt . '&feed=rss2' );

		$this->assertStringNotContainsString( 'Embargoed merger talks', $document, 'the feed document must not name the subject line' );
		$this->assertStringNotContainsString( 'SECRETBODYMARKER', $document, 'and must not carry the body' );
		$this->assertMatchesRegularExpression(
			'#<title>\s*Comments on:\s*</title>#',
			$document,
			'the channel title should name nothing, which is what core prints for a slug that holds no post'
		);
		$this->assertRefusedCommentFeed();
	}

	/**
	 * A renamed gated newsletter leaks neither subject through its feed.
	 *
	 * WordPress fixes `post_name` at first publish and leaves it when the title changes, so
	 * the slug names the old subject and the feed used to name the current one. Either name
	 * is enough on its own, which is why the document has to carry neither.
	 */
	public function test_a_renamed_gated_newsletters_comment_feed_names_neither_subject() {
		$cpt   = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$id    = $this->make_newsletter( 'Routine board update', false );
		wp_set_current_user( 0 );
		$slug = get_post_field( 'post_name', $id );

		wp_update_post(
			[
				'ID'         => $id,
				'post_title' => 'Layoffs announced Friday',
			]
		);

		$this->assertSame( $slug, get_post_field( 'post_name', $id ), 'the slug should keep its first-publish value' );

		$document = $this->request_comment_feed( '/?p=' . $id . '&post_type=' . $cpt . '&feed=rss2' );

		$this->assertStringNotContainsString( 'Layoffs announced Friday', $document, 'the feed must not name the current subject' );
		$this->assertStringNotContainsString( $slug, $document, 'nor the slug naming the old one' );
		$this->assertRefusedCommentFeed();
	}

	/**
	 * A public newsletter keeps its comment feed.
	 */
	public function test_a_public_newsletters_comment_feed_still_answers() {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$this->make_comment( $this->public_id, 'Public comment' );
		wp_set_current_user( 0 );
		$document = $this->request_comment_feed( '/?p=' . $this->public_id . '&post_type=' . $cpt . '&feed=rss2' );

		$this->assertFalse( $GLOBALS['wp_query']->is_404, 'a public newsletter keeps its comment feed' );
		$this->assertStringContainsString( 'Public Newsletter', $document, 'and the document still names it' );
		$this->assertStringContainsString( 'Public comment', $document, 'and carries its comments' );
	}

	/**
	 * Anyone who can read every newsletter reaches a gated newsletter's comment feed.
	 *
	 * The roles below the bar reach their own and no one else's, which the author test above
	 * and the refusal test below cover; the refusal reads `can_read_newsletter()`, so this
	 * surface splits the same way the item read does.
	 *
	 * @dataProvider reads_every_newsletter_provider
	 * @param string $role Role.
	 */
	public function test_users_who_can_read_every_newsletter_reach_a_gated_comment_feed( $role ) {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$document = $this->request_comment_feed( '/?p=' . $this->gated_id . '&post_type=' . $cpt . '&feed=rss2' );

		$this->assertFalse( $GLOBALS['wp_query']->is_404, $role . ' should reach the feed' );
		$this->assertStringContainsString( 'Gated Newsletter', $document, $role . ' should get the newsletter named' );
	}

	/**
	 * An author reaches the comment feed of their own gated newsletter.
	 *
	 * The refusal reads `can_read_newsletter()`, so it carries the same author exception as
	 * the item read and `comments_open`. `restrict_comment_feed_reads()` admits the author
	 * too, through `post_author` in its clause, so the document arrives with its comments in
	 * it. The role is below `edit_others_posts` on purpose: an editor passes the capability
	 * test and would reach the feed either way.
	 */
	public function test_an_author_reaches_the_comment_feed_of_their_own_gated_newsletter() {
		$cpt       = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		$theirs    = $this->make_newsletter( 'Someone elses embargo', false );
		$this->make_comment( $mine, 'A comment of my own' );

		wp_set_current_user( $author_id );

		$document = $this->request_comment_feed( '/?p=' . $mine . '&post_type=' . $cpt . '&feed=rss2' );
		$this->assertStringContainsString( 'My embargoed draft', $document, 'an author should reach their own gated comment feed' );
		$this->assertStringContainsString( 'A comment of my own', $document, 'and the comments should be in it' );

		$document = $this->request_comment_feed( '/?p=' . $theirs . '&post_type=' . $cpt . '&feed=rss2' );
		$this->assertStringNotContainsString( 'Someone elses embargo', $document, 'and should still be refused someone elses' );
	}

	/**
	 * A role below the bar gets nothing from someone else's gated comment feed.
	 *
	 * Completes the matrix the capability split draws on this surface: these roles reach the
	 * feed of a newsletter they authored and are refused the rest, so the document has to stay
	 * empty of a newsletter none of them owns.
	 *
	 * @dataProvider below_the_bar_provider
	 * @param string $role Role.
	 */
	public function test_a_role_below_the_bar_gets_nothing_from_a_gated_comment_feed( $role ) {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		$this->make_comment( $this->gated_id, 'Gated comment' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$document = $this->request_comment_feed( '/?p=' . $this->gated_id . '&post_type=' . $cpt . '&feed=rss2' );

		$this->assertStringNotContainsString( 'Gated Newsletter', $document, $role . ' should get no newsletter named' );
		$this->assertStringNotContainsString( 'Gated comment', $document, $role . ' should get no comments' );
	}

	/**
	 * The sitewide comment feed is left as it is.
	 *
	 * Its queried object is no post, so the refusal never applies to it; the clause filter
	 * already keeps gated newsletters' comments out of it.
	 */
	public function test_the_sitewide_comment_feed_is_left_alone() {
		$this->make_comment( $this->gated_id, 'Gated comment' );
		$this->make_comment( $this->public_id, 'Public comment' );
		wp_set_current_user( 0 );
		$document = $this->request_comment_feed( '/?feed=comments-rss2' );

		$this->assertFalse( $GLOBALS['wp_query']->is_404, 'the sitewide comment feed still answers' );
		$this->assertStringContainsString( 'Public comment', $document, 'the feed carries comments it should' );
		$this->assertStringNotContainsString( 'Gated comment', $document, 'and still leaves out gated comments' );
	}

	/**
	 * A gated newsletter holding a slug another post once held does not redirect to it.
	 *
	 * `wp_old_slug_redirect()` runs on `template_redirect` at the default priority 10, behind
	 * this handler, and fires on `is_404() && '' !== get_query_var( 'name' )`, which a pretty
	 * permalink populates. It would answer 301 with the permalink of whichever post recorded
	 * the slug in `_wp_old_slug`, discarding the refusal and naming that post's current slug.
	 * The refusal sets no 404, so nothing arms it, and this pins that.
	 */
	public function test_a_gated_newsletter_on_a_freed_slug_does_not_redirect_to_its_old_holder() {
		$this->set_permalink_structure( '/%postname%/' );
		// The CPT adds its permastruct only when permalinks are already on, and the harness
		// registers it at init while they are plain, so re-register to get pretty feed URLs.
		\Newspack_Newsletters::register_cpt();
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- A test needs the CPT's pretty rules in place.
		flush_rewrite_rules( false );

		// Publish under the slug, then rename, which records it in `_wp_old_slug`.
		$old = $this->make_newsletter( 'Quarterly results', true );
		wp_update_post(
			[
				'ID'        => $old,
				'post_name' => 'shared-slug',
			] 
		);
		wp_update_post(
			[
				'ID'        => $old,
				'post_name' => 'quarterly-results-final',
			] 
		);

		$gated = $this->make_newsletter( 'Embargoed merger talks', false );
		wp_update_post(
			[
				'ID'        => $gated,
				'post_name' => 'shared-slug',
			] 
		);

		// `_wp_old_slug` holds every slug the post has shed, the first auto-slug included.
		$this->assertContains(
			'shared-slug',
			get_post_meta( $old, '_wp_old_slug', false ),
			'the freed slug should be recorded, or this test proves nothing'
		);

		// Capture through `old_slug_redirect_url`, which core checks before it redirects, and
		// return empty so core returns instead. Filtering `wp_redirect` is not enough: core
		// calls `exit` on the next line, which ends the PHPUnit process with no report.
		$attempts = [];
		add_filter(
			'old_slug_redirect_url',
			function ( $link ) use ( &$attempts ) {
				$attempts[] = $link;
				return '';
			}
		);

		wp_set_current_user( 0 );
		$this->go_to( '/newsletter/shared-slug/feed/' );
		remove_action( 'template_redirect', 'redirect_canonical' );
		do_action( 'template_redirect' );

		$this->assertSame( [], $attempts, 'the refusal should stand, with no redirect to the old holder' );
		$this->assertRefusedCommentFeed();
	}

	/**
	 * Refusing a gated comment feed drops core's canonical redirect.
	 *
	 * On a feed request carrying `p`, `redirect_canonical()` builds
	 * `get_post_comments_feed_link()` and 301s to the pretty feed URL naming the slug. The
	 * newsletter is still there to build that link from, so emptying the loop does not stop
	 * it, and a slug that belongs to no post draws no such redirect, which would single the
	 * gated one out through the `Location` header.
	 *
	 * `request_comment_feed()` removes `redirect_canonical` itself. This test leaves it
	 * hooked, since what it checks is that the handler removes it before priority 10.
	 */
	public function test_refusing_a_gated_comment_feed_drops_the_canonical_redirect() {
		$cpt = \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		wp_set_current_user( 0 );
		$this->go_to( '/?p=' . $this->gated_id . '&post_type=' . $cpt . '&feed=rss2' );
		do_action( 'template_redirect' );

		$this->assertFalse(
			(bool) has_action( 'template_redirect', 'redirect_canonical' ),
			'the canonical redirect should be off, so the refusal does not 301 to a slug-built URL'
		);
		$this->assertRefusedCommentFeed();
	}

	/**
	 * An attachment of a gated newsletter has no comment feed of its own.
	 *
	 * The attachment's `link` is built from its parent's permalink, so the document would
	 * carry the newsletter's slug, which is its subject line. `restrict_item_reads()` walks
	 * the parent for the same reason.
	 */
	public function test_an_attachment_of_a_gated_newsletter_has_no_comment_feed() {
		update_option( 'wp_attachment_pages_enabled', 1 );
		$image = $this->make_attachment( $this->gated_id, 'Embargo chart' );
		wp_set_current_user( 0 );

		$document = $this->request_comment_feed( '/?attachment_id=' . $image . '&feed=rss2' );

		$this->assertStringNotContainsString( 'Embargo chart', $document, 'the document must not name the attachment' );
		$this->assertStringNotContainsString( 'Gated Newsletter', $document, 'nor its parent newsletter' );
		$this->assertRefusedCommentFeed();
	}

	/**
	 * Request a comment feed the way a browser would, and return the rendered document.
	 *
	 * `go_to()` resolves the query but stops short of `template_redirect`, which is where
	 * the refusal happens, so this fires it. `redirect_canonical` comes off first: it calls
	 * `wp_redirect()`, which sends headers unguarded and errors under the CLI harness.
	 *
	 * The template is chosen the way `do_feed()` chooses it, from `$wp_query->is_comment_feed`,
	 * which it passes to `do_feed_rss2()`. Naming a template here instead would test a
	 * document the request cannot produce, and would hide a handler that dropped the flag and
	 * sent the request to the posts feed, whose loop core does not empty.
	 *
	 * `do_feed()` itself cannot be called more than once in a run. It loads the template
	 * through `load_template()` with `$load_once` left on, which is `require_once`, so only
	 * the first feed rendered in a PHP process emits anything and every later one comes back
	 * empty. An empty document satisfies every assertion about what a feed does not say, so
	 * this loads the template directly with `$load_once` off and asserts it rendered.
	 *
	 * @param string $url Request URL.
	 *
	 * @return string The feed document.
	 */
	private function request_comment_feed( $url ) {
		$this->go_to( $url );
		remove_action( 'template_redirect', 'redirect_canonical' );
		do_action( 'template_redirect' );

		$template = $GLOBALS['wp_query']->is_comment_feed ? 'feed-rss2-comments.php' : 'feed-rss2.php';

		ob_start();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The feed template calls header() unguarded, which warns under the CLI harness.
		@load_template( ABSPATH . WPINC . '/' . $template, false );
		$document = (string) ob_get_clean();

		$this->assertNotSame( '', $document, 'the feed template rendered a document' );

		return $document;
	}

	/**
	 * Assert a refused comment feed answers the way core answers an unused slug.
	 *
	 * The flags are the load-bearing part. `WP::handle_404()` exempts every feed request
	 * from the 404 it sets for a query that found nothing, so core answers 200 with an empty
	 * `Comments on: ` title for a comment feed whose slug belongs to no post. This refusal
	 * matches that answer: no 404, `is_comment_feed` still set for `do_feed()`, `is_singular`
	 * still set for the channel title, and nothing left in the loop or the post global for
	 * that title to name.
	 */
	private function assertRefusedCommentFeed() {
		$query = $GLOBALS['wp_query'];
		$this->assertFalse( $query->is_404, 'the refusal must not 404, which core never does for a feed' );
		$this->assertTrue( $query->is_comment_feed, 'the request must stay on the comments template' );
		$this->assertTrue( $query->is_singular, 'the singular flag stays, so the channel title matches core' );
		$this->assertSame( 0, (int) $query->post_count, 'the loop must be empty, so no template can print the newsletter' );
		$this->assertNull( $GLOBALS['post'] ?? null, 'the post global must be clear, or the channel title names the subject' );
	}

	/**
	 * Create an image attached to a post.
	 *
	 * @param int    $parent_id Post the image is attached to.
	 * @param string $title     Attachment title.
	 *
	 * @return int Attachment ID.
	 */
	private function make_attachment( $parent_id, $title ) {
		return self::factory()->attachment->create_object(
			[
				'file'           => sanitize_title( $title ) . '.jpg',
				'post_parent'    => $parent_id,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $title,
			]
		);
	}

	/**
	 * Media attached to a gated newsletter is not readable on its own route. Its `link`
	 * is built from the newsletter's slug, which is the subject line.
	 *
	 * @dataProvider reader_provider
	 * @param string|null $role     Role, or null for a logged-out request.
	 * @param int         $expected Expected status.
	 */
	public function test_media_attached_to_a_gated_newsletter_is_not_readable( $role, $expected ) {
		$gated_media  = $this->make_attachment( $this->gated_id, 'Gated chart' );
		$public_media = $this->make_attachment( $this->public_id, 'Public chart' );
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );

		$this->assertSame( $expected, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $gated_media ) )->get_status() );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $public_media ) )->get_status() );
	}

	/**
	 * The media collection leaves it out too, filtered by parent or not, and counts only
	 * what it returns.
	 */
	public function test_the_media_collection_leaves_out_media_attached_to_a_gated_newsletter() {
		$this->make_attachment( $this->gated_id, 'Gated chart' );
		$public_media = $this->make_attachment( $this->public_id, 'Public chart' );
		$loose_media  = $this->make_attachment( 0, 'Unattached chart' );
		wp_set_current_user( 0 );

		$all = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) );
		$this->assertEqualSets( [ $public_media, $loose_media ], wp_list_pluck( $all->get_data(), 'id' ) );
		$this->assertSame( 2, (int) $all->get_headers()['X-WP-Total'] );

		$by_parent = new WP_REST_Request( 'GET', '/wp/v2/media' );
		$by_parent->set_param( 'parent', [ $this->gated_id ] );
		$this->assertSame( [], rest_do_request( $by_parent )->get_data() );
	}

	/**
	 * A page past the end is counted by a second query, which the gate reaches too, so the
	 * response does not reveal that a gated newsletter has media.
	 */
	public function test_an_out_of_range_media_page_does_not_count_gated_media() {
		$this->make_attachment( $this->gated_id, 'Gated chart' );
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', '/wp/v2/media' );
		$request->set_param( 'parent', [ $this->gated_id ] );
		$request->set_param( 'page', 2 );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, (int) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * The Homepage Posts and Carousel blocks, and their public `articles` route, list a
	 * newsletter's title and excerpt, so a gated one stays out while other post types and
	 * public newsletters stay in.
	 */
	public function test_the_posts_blocks_leave_out_a_gated_newsletter() {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plain Post' ] );
		wp_set_current_user( 0 );

		$this->assertEqualSets( [ $this->public_id, $post_id ], $this->block_article_ids() );
	}

	/**
	 * Someone who can edit newsletters sees every newsletter in the blocks, as in the editor.
	 */
	public function test_editors_see_every_newsletter_in_the_posts_blocks() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertEqualSets( [ $this->gated_id, $this->public_id ], $this->block_article_ids() );
	}

	/**
	 * The gates mark a query with the same args on every read, so WP_Query's cache key,
	 * built from those args, stays the same across requests and the cache can hit.
	 */
	public function test_gated_queries_keep_the_same_args_across_reads() {
		wp_set_current_user( 0 );
		$access = \Newspack\Newsletters\Public_Page_Access::class;
		$base   = [ 'post_type' => [ \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, 'post' ] ];
		$reads  = [
			$access::MARKER_NEWSLETTER_ROWS_PUBLIC_ONLY => static function () use ( $base ) {
				return apply_filters( 'newspack_blocks_build_articles_query', $base, [], 'newspack-blocks/homepage-articles' );
			},
			$access::MARKER_ATTACHMENTS                 => static function () use ( $access ) {
				return $access::restrict_attachment_collection_reads( [], null );
			},
			'search'                                    => static function () use ( $access, $base ) {
				return $access::restrict_search_reads( $base, null );
			},
		];

		foreach ( $reads as $expected => $read ) {
			$args = $read();
			$this->assertSame( $args, $read(), "Args for $expected differ between reads." );
			$this->assertSame(
				'search' === $expected ? $access::MARKER_NEWSLETTER_ROWS : $expected,
				$args[ $access::QUERY_MARKER_KEY ] ?? null,
				"Args for $expected carry no marker."
			);
		}
	}

	/**
	 * Run a posts block's query, as newspack-content-blocks builds it, over newsletters and posts.
	 *
	 * @return int[] IDs the query returns.
	 */
	private function block_article_ids() {
		$args = apply_filters(
			'newspack_blocks_build_articles_query',
			[
				'post_type'      => [ \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, 'post' ],
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'fields'         => 'ids',
			],
			[],
			'newspack-blocks/homepage-articles'
		);
		return array_map( 'intval', ( new WP_Query( $args ) )->posts );
	}

	/**
	 * Someone who can edit newsletters still sees and reads every attachment, which the
	 * editor's media library depends on.
	 */
	public function test_editors_read_media_attached_to_a_gated_newsletter() {
		$gated_media = $this->make_attachment( $this->gated_id, 'Gated chart' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $gated_media ) )->get_status() );
		$this->assertContains( $gated_media, wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) )->get_data(), 'id' ) );
	}

	/**
	 * The core sitemap lists a newsletter's permalink, so a gated one stays out, for
	 * everyone: a sitemap is cached and shared.
	 */
	public function test_the_sitemap_leaves_out_a_gated_newsletter() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$urls = wp_list_pluck( ( new WP_Sitemaps_Posts() )->get_url_list( 1, \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ), 'loc' );

		$this->assertSame( [ get_permalink( $this->public_id ) ], $urls );
	}

	/**
	 * The clause a comments read installs is removed once the request is answered, so a
	 * long-running process does not collect one per request.
	 */
	public function test_the_comments_clause_does_not_outlive_its_request() {
		wp_set_current_user( 0 );
		$count = static function () {
			return has_filter( 'comments_clauses' ) ? count( $GLOBALS['wp_filter']['comments_clauses']->callbacks, COUNT_RECURSIVE ) : 0;
		};
		$before = $count();

		rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );

		$this->assertSame( $before, $count() );
	}

	/**
	 * Fail loudly if `comment-queries` caching is not live in this harness.
	 *
	 * The partition and invalidation cases above read a cached entry to prove what they
	 * claim. If the cache stopped being consulted, they would all pass with the fix
	 * reverted, and the regressions they exist to catch would go green.
	 */
	private function assert_comment_query_cache_is_live() {
		global $wpdb;

		$args = [
			'post_id'                   => $this->public_id,
			'status'                    => 'approve',
			'fields'                    => 'ids',
			'update_comment_meta_cache' => false,
			'update_comment_post_cache' => false,
		];

		$first = new WP_Comment_Query();
		$first->query( $args );

		$queries_before = $wpdb->num_queries;
		$repeat         = new WP_Comment_Query();
		$repeat->query( $args );

		$this->assertSame(
			$queries_before,
			$wpdb->num_queries,
			'comment-queries caching is not live here, so the cache assertions in this test prove nothing'
		);
	}

	/**
	 * Opens comments on a post, which `make_newsletter()` leaves at the site default.
	 *
	 * @param int $post_id Post ID.
	 */
	private function open_comments( $post_id ) {
		wp_update_post(
			[
				'ID'             => $post_id,
				'comment_status' => 'open',
			]
		);
		$this->assertTrue(
			comments_open( $post_id ) || ! current_user_can( 'edit_posts' ),
			'the fixture should start with comments open'
		);
	}

	/**
	 * A reader cannot create a comment on a newsletter with no public page, through
	 * either of the two doors that make one.
	 */
	public function test_a_reader_cannot_comment_on_a_gated_newsletter() {
		$gated = $this->make_newsletter( 'Embargoed merger talks', false );
		$this->open_comments( $gated );

		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );

		$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_param( 'post', $gated );
		$request->set_param( 'content', 'Is this true?' );
		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status(), 'the REST route should refuse' );
		$this->assertSame( 'rest_comment_closed', $response->as_error()->get_error_code() );
		$this->assertStringNotContainsString(
			'embargoed-merger-talks',
			(string) wp_json_encode( $response->get_data() ),
			'the refusal must not carry the slug, which is the subject line'
		);

		// The form door, which `wp-comments-post.php` runs and no REST gate covers.
		$submitted = wp_handle_comment_submission(
			[
				'comment_post_ID' => $gated,
				'comment'         => 'Is this true?',
			]
		);
		$this->assertWPError( $submitted, 'the form door should refuse too' );
		$this->assertSame( 'comment_closed', $submitted->get_error_code() );

		$this->assertSame(
			0,
			(int) get_comments(
				[
					'post_id' => $gated,
					'count'   => true,
				]
			),
			'neither door should have left a comment behind'
		);
	}

	/**
	 * A public newsletter still takes comments.
	 */
	public function test_a_public_newsletter_still_takes_comments() {
		$public = $this->make_newsletter( 'Public weekly roundup', true );
		$this->open_comments( $public );

		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );

		$this->assertTrue( comments_open( $public ), 'comments should stay open on a public newsletter' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_param( 'post', $public );
		$request->set_param( 'content', 'Good issue.' );
		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status(), 'the gate should leave a public newsletter alone' );
	}

	/**
	 * Whoever can read every newsletter keeps comments open on a gated one, so an editor
	 * can still moderate and reply.
	 */
	public function test_an_editor_can_still_comment_on_a_gated_newsletter() {
		$gated = $this->make_newsletter( 'Embargoed merger talks', false );
		$this->open_comments( $gated );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );

		$this->assertTrue( comments_open( $gated ), 'an editor should still see comments as open' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_param( 'post', $gated );
		$request->set_param( 'content', 'Noting the embargo date.' );
		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status(), 'an editor should still be able to comment' );
	}

	/**
	 * An attachment of a gated newsletter takes no comments either: its own permalink is
	 * built from the parent's, so a comment on it would carry the newsletter's slug.
	 */
	public function test_an_attachment_of_a_gated_newsletter_takes_no_comments() {
		$gated      = $this->make_newsletter( 'Embargoed merger talks', false );
		$attachment = self::factory()->attachment->create(
			[
				'post_parent'    => $gated,
				'post_title'     => 'Embargo chart',
				'comment_status' => 'open',
			]
		);

		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );

		$this->assertFalse( comments_open( $attachment ), 'the attachment should take no comments' );

		$submitted = wp_handle_comment_submission(
			[
				'comment_post_ID' => $attachment,
				'comment'         => 'Which quarter is this?',
			]
		);
		$this->assertWPError( $submitted, 'the attachment door should refuse' );
	}

	/**
	 * The gate leaves every other post type alone.
	 */
	public function test_an_ordinary_post_still_takes_comments() {
		$post = self::factory()->post->create(
			[
				'post_status'    => 'publish',
				'post_title'     => 'An ordinary article',
				'comment_status' => 'open',
			]
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertTrue( comments_open( $post ), 'an ordinary post should be untouched' );
	}

	/**
	 * An author reads their own newsletter with no public page, and no one else's.
	 *
	 * This is the half of core's `read_post` check that the capability alone cannot
	 * express: authorship.
	 */
	public function test_an_author_reads_their_own_gated_newsletter() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		$theirs    = $this->make_newsletter( 'Someone elses embargo', false );

		wp_set_current_user( $author_id );

		$this->assertSame(
			200,
			rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $mine ) ) )->get_status(),
			'an author should read their own gated newsletter'
		);
		$this->assertSame(
			403,
			rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $theirs ) ) )->get_status(),
			'and should still be refused someone elses'
		);
	}

	/**
	 * An author sees media on their own gated newsletter, and comments on it.
	 *
	 * The author exception runs in two more places: `public_attachments_sql()`, which
	 * admits media whose parent is the author's own newsletter, and the comment gate,
	 * which leaves comments open on it. Removing the exception from either one leaves this
	 * test red, which is what the rest of the suite did not ask of them.
	 */
	public function test_an_author_sees_their_own_gated_media_and_may_comment() {
		$author_id   = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine        = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		$theirs      = $this->make_newsletter( 'Someone elses embargo', false );
		$my_media    = $this->make_attachment( $mine, 'Chart of my own' );
		$their_media = $this->make_attachment( $theirs, 'Chart of theirs' );

		$this->open_comments( $mine );

		wp_set_current_user( $author_id );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) );
		$this->assertSame( 200, $response->get_status() );

		$listed = wp_list_pluck( $response->get_data(), 'id' );
		$this->assertContains( $my_media, $listed, 'an author should see media on their own gated newsletter' );
		$this->assertNotContains( $their_media, $listed, 'and should not see media on someone elses' );

		$this->assertTrue( comments_open( $mine ), 'comments should stay open for the author' );

		$submitted = wp_handle_comment_submission(
			[
				'comment_post_ID' => $mine,
				'comment'         => 'Noting this for the next draft.',
			]
		);
		$this->assertNotWPError( $submitted, 'the author should be able to comment on their own newsletter' );
	}

	/**
	 * Someone allowed to edit a gated newsletter reads it, whoever `post_author` names.
	 *
	 * Co-Authors Plus records a co-author outside `post_author`, so a co-author below
	 * `edit_others_posts` passes neither the capability nor the authorship test, and was
	 * refused a newsletter they are allowed to edit. The filter here stands in for the
	 * plugin, which keeps it out of this suite.
	 */
	public function test_a_user_who_may_edit_a_gated_newsletter_reads_it() {
		$co_author = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$theirs    = $this->make_newsletter( 'Someone elses embargo', false );
		$other     = $this->make_newsletter( 'A second embargo', false );

		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user_id, $args ) use ( $co_author, $theirs ) {
				if ( 'edit_post' === $cap && (int) $user_id === $co_author && (int) ( $args[0] ?? 0 ) === $theirs ) {
					return [ 'exist' ];
				}
				return $caps;
			},
			10,
			4
		);

		wp_set_current_user( $co_author );

		$this->assertSame(
			200,
			rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $theirs ) ) )->get_status(),
			'a co-author should read the newsletter they may edit'
		);
		$this->assertSame(
			403,
			rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $other ) ) )->get_status(),
			'and should still be refused one they may not edit'
		);
	}

	/**
	 * The collection gives an author the public newsletters plus their own gated ones, and
	 * leaves everyone elses out.
	 */
	public function test_the_collection_gives_an_author_only_their_own_gated_newsletters() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		$theirs    = $this->make_newsletter( 'Someone elses embargo', false );
		$public_id = $this->make_newsletter( 'Public weekly roundup', true );

		wp_set_current_user( $author_id );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) );
		$this->assertSame( 200, $response->get_status() );

		$ids = wp_list_pluck( (array) $response->get_data(), 'id' );

		$this->assertContains( $mine, $ids, 'their own gated newsletter should come back' );
		$this->assertContains( $public_id, $ids, 'and so should a public one' );
		$this->assertNotContains( $theirs, $ids, 'someone elses gated newsletter should not' );

		// The count has to match the rows, or paging and `X-WP-Total` disagree with the body.
		$this->assertSame(
			count( $ids ),
			(int) $response->get_headers()['X-WP-Total'],
			'the total should count the same rows the body carries'
		);
	}

	/**
	 * An author reads the comments on their own gated newsletter, through the route and the
	 * collection alike.
	 */
	public function test_an_author_reads_comments_on_their_own_gated_newsletter() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );
		$theirs    = $this->make_newsletter( 'Someone elses embargo', false );

		$on_mine   = self::factory()->comment->create(
			[
				'comment_post_ID' => $mine,
				'comment_content' => 'Comment on mine',
			]
		);
		$on_theirs = self::factory()->comment->create(
			[
				'comment_post_ID' => $theirs,
				'comment_content' => 'Comment on theirs',
			]
		);

		wp_set_current_user( $author_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', $mine );
		$this->assertSame(
			200,
			rest_do_request( $request )->get_status(),
			'an author should read comments on their own gated newsletter'
		);

		$refused = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$refused->set_param( 'post', $theirs );
		$this->assertSame(
			403,
			rest_do_request( $refused )->get_status(),
			'and should still be refused comments on someone elses'
		);

		// The unscoped collection: theirs is filtered out, mine stays.
		$all      = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$comments = wp_list_pluck( (array) $all->get_data(), 'id' );
		$this->assertContains( $on_mine, $comments, 'their own newsletters comment should be listed' );
		$this->assertNotContains( $on_theirs, $comments, 'someone elses should not' );
	}

	/**
	 * Everyone below the bar is refused a newsletter they did not write.
	 *
	 * @dataProvider below_the_bar_provider
	 *
	 * @param string $role Role to test.
	 */
	public function test_roles_below_the_bar_are_refused_someone_elses_gated_newsletter( $role ) {
		$user = self::factory()->user->create( [ 'role' => $role ] );
		wp_set_current_user( $user );

		$response = rest_do_request( new WP_REST_Request( 'GET', $this->item_route( $this->gated_id ) ) );

		$this->assertSame( 403, $response->get_status(), 'the item route should refuse' );

		$body = (string) wp_json_encode( $response->get_data() );
		$this->assertStringNotContainsString( 'Gated', $body, 'the refusal must not carry the subject line' );
	}


	/**
	 * A logged-out request owns nothing, including a newsletter whose `post_author` is 0.
	 *
	 * The author comparison in the clauses has to use a value no row can carry. Comparing
	 * against a plain 0 would make an unattributed newsletter read as the requester's own
	 * and hand it to everyone.
	 */
	public function test_a_logged_out_request_owns_no_unattributed_newsletter() {
		$orphan = $this->make_newsletter( 'Unattributed embargo', false, 0 );
		$this->assertSame( 0, (int) get_post_field( 'post_author', $orphan ), 'the fixture should have no author' );

		wp_set_current_user( 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ) );
		$ids      = wp_list_pluck( (array) $response->get_data(), 'id' );

		$this->assertNotContains( $orphan, $ids, 'an unattributed gated newsletter must stay out of the collection' );
	}

	/**
	 * An author's own comment read does not prime the shared cache for everyone else.
	 *
	 * The comment query's cache key is an md5 of the registered query vars, and no SQL
	 * enters it, so the gate partitions by `cache_domain`. The clause names the current
	 * user, which makes the author a second axis that the domain has to carry.
	 */
	public function test_an_authors_read_does_not_prime_the_cache_for_everyone_else() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );

		$this->make_comment( $mine, 'Comment on my own newsletter' );
		$this->make_comment( $this->public_id, 'Public comment' );

		$this->assert_comment_query_cache_is_live();

		wp_set_current_user( $author_id );
		$primed = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$this->assertSame(
			'2',
			(string) $primed->get_headers()['X-WP-Total'],
			'the author should see their own newsletters comment and the public one'
		);

		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$bodies   = array_map(
			static function ( $comment ) {
				return wp_strip_all_tags( $comment['content']['rendered'] );
			},
			$response->get_data()
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotContains( 'Comment on my own newsletter', $bodies, 'the authors own newsletter must not reach a logged-out reader' );
		$this->assertContains( 'Public comment', $bodies );
		$this->assertSame( '1', (string) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * The other direction: an anonymous read does not hide an author's own comments from
	 * them on the next request.
	 */
	public function test_an_anonymous_read_does_not_prime_the_cache_for_an_author() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );

		$this->make_comment( $mine, 'Comment on my own newsletter' );
		$this->make_comment( $this->public_id, 'Public comment' );

		$this->assert_comment_query_cache_is_live();

		wp_set_current_user( 0 );
		rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );

		wp_set_current_user( $author_id );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$bodies   = array_map(
			static function ( $comment ) {
				return wp_strip_all_tags( $comment['content']['rendered'] );
			},
			$response->get_data()
		);

		$this->assertContains( 'Comment on my own newsletter', $bodies, 'the author should still get their own newsletters comment' );
		$this->assertSame( '2', (string) $response->get_headers()['X-WP-Total'] );
	}


	/**
	 * The posts blocks stay strictly public, so an author does not meet their own
	 * newsletter with no public page on the front end.
	 *
	 * The blocks render for readers, so the gate there takes no author exception. This
	 * also keeps the author id out of the homepage query's cache key.
	 */
	public function test_the_posts_blocks_do_not_give_an_author_their_own_gated_newsletter() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$mine      = $this->make_newsletter( 'My embargoed draft', false, $author_id );

		wp_set_current_user( $author_id );

		$ids = $this->block_article_ids();

		$this->assertNotContains( $mine, $ids, 'a block should not carry the authors own gated newsletter' );
		$this->assertContains( $this->public_id, $ids, 'a public newsletter should still be carried' );
	}
}
