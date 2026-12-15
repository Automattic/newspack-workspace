<?php
/**
 * Tests for the site-wide comment restriction (NPPD-2327).
 *
 * @package Newspack
 */

use Newspack\Comment_Restriction;
use Newspack\Content_Gate;
use Newspack\Content_Gate_Advanced_Settings;
use Newspack\Group_Subscription;

/**
 * A publisher can make commenting a subscriber benefit on every post, not only on
 * the posts a gate restricts, by naming a gate in the Access Control advanced
 * settings. Readers who pass that gate comment; everyone else sees the subscribe
 * message, and a direct submit from them is refused. With the setting unset,
 * nothing changes.
 *
 * @group Content_Gate_Comment_Restriction
 */
class Test_Comment_Restriction extends WP_UnitTestCase {

	/**
	 * Product the comment gate's subscription rule names.
	 *
	 * @var int
	 */
	private const PRODUCT_ID = 50;

	/**
	 * Gate the restriction names.
	 *
	 * @var int
	 */
	private $gate_id;

	/**
	 * A post no gate restricts.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Load the WooCommerce mocks the subscription rule reads.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
	}

	/**
	 * Setup.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		// Each test submits several comments within a second.
		remove_filter( 'check_comment_flood', 'check_comment_flood_db' );
		// Answers the display-name prompt the readers below get, as the form would.
		$_POST['comment_display_name'] = 'Test Reader';

		// The gate restricts pages only, so the post below is one no gate restricts.
		$this->gate_id = Content_Gate::create_gate( [ 'title' => 'Subscribers' ] );
		Content_Gate::update_gate_settings(
			$this->gate_id,
			[
				'status'        => 'publish',
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'page' ],
					],
				],
				'custom_access' => [
					'active'       => true,
					'access_rules' => [
						[
							[
								'slug'  => 'subscription',
								'value' => [ self::PRODUCT_ID ],
							],
						],
					],
				],
			]
		);
		Content_Gate::flush_gates_cache();
		$this->post_id = self::factory()->post->create( [ 'comment_status' => 'open' ] );
		Comment_Restriction::reset_cache();
	}

	/**
	 * Teardown.
	 */
	public function tear_down() {
		Content_Gate_Advanced_Settings::update_settings(
			[
				'comment_restriction_gate_id'      => 0,
				'comment_restriction_message'      => '',
				'comment_restriction_purchase_url' => '',
			]
		);
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		unset( $_POST['comment_display_name'] );
		wp_delete_post( $this->gate_id, true );
		Content_Gate::flush_gates_cache();
		Comment_Restriction::reset_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Configure the restriction as the Advanced Settings modal saves it.
	 *
	 * @param int|null $gate_id Gate to name; defaults to the fixture gate.
	 */
	private function restrict_comments_to_gate( $gate_id = null ) {
		Content_Gate_Advanced_Settings::update_settings(
			[
				'comment_restriction_gate_id'      => $gate_id ?? $this->gate_id,
				'comment_restriction_message'      => 'Only subscribers may comment.',
				'comment_restriction_purchase_url' => 'https://example.test/subscribe/',
			]
		);
		Comment_Restriction::reset_cache();
	}

	/**
	 * Create a reader with an email-derived display name, the kind Reader
	 * Activation prompts to replace with a field of its own in the comment form.
	 *
	 * @return int User ID.
	 */
	private function create_reader() {
		$local_part = 'reader' . wp_generate_password( 6, false, false );
		$user_id    = self::factory()->user->create(
			[
				'role'         => 'subscriber',
				'user_email'   => $local_part . '@example.test',
				'display_name' => $local_part,
			]
		);
		update_user_meta( $user_id, 'np_reader', true );
		return $user_id;
	}

	/**
	 * Create a reader who owns an active subscription to the gate's product.
	 *
	 * @return array { owner: int, subscription: WC_Subscription }
	 */
	private function create_subscriber() {
		$owner_id     = $this->create_reader();
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $owner_id,
				'status'      => 'active',
				'products'    => [ self::PRODUCT_ID ],
			]
		);
		return [
			'owner'        => $owner_id,
			'subscription' => $subscription,
		];
	}

	/**
	 * Create a reader holding a seat in a group subscription to the gate's product.
	 *
	 * @return int User ID.
	 */
	private function create_group_member() {
		$subscription = $this->create_subscriber()['subscription'];
		$subscription->update_meta_data( '_newspack_group_subscription_enabled', 'yes' );
		$subscription->update_meta_data( '_newspack_group_subscription_limit', 10 );
		$member_id = $this->create_reader();
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		return $member_id;
	}

	/**
	 * Render the post's comment form for a user.
	 *
	 * @param int $user_id User to render as.
	 *
	 * @return string Form markup.
	 */
	private function render_comment_form_as( $user_id ) {
		wp_set_current_user( $user_id );
		Comment_Restriction::reset_cache();
		// A theme renders the form inside the loop, with this post as the current one.
		$GLOBALS['post'] = get_post( $this->post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		ob_start();
		comment_form( [], $this->post_id );
		return ob_get_clean();
	}

	/**
	 * Submit a comment through wp-comments-post.php's handler.
	 *
	 * @param int $user_id User to submit as.
	 *
	 * @return WP_Comment|WP_Error
	 */
	private function submit_comment_as( $user_id ) {
		wp_set_current_user( $user_id );
		Comment_Restriction::reset_cache();
		// A submission arrives with no current post, unlike the rendered form.
		unset( $GLOBALS['post'] );
		return wp_handle_comment_submission(
			[
				'comment_post_ID' => $this->post_id,
				'comment'         => 'A comment ' . wp_generate_password( 8, false ),
			]
		);
	}

	/**
	 * Create a comment through the REST API.
	 *
	 * @param int   $user_id User to submit as.
	 * @param mixed $type    Comment type to send, if any.
	 *
	 * @return int Response status.
	 */
	private function rest_create_comment_as( $user_id, $type = null ) {
		wp_set_current_user( $user_id );
		Comment_Restriction::reset_cache();
		// A submission arrives with no current post, unlike the rendered form.
		unset( $GLOBALS['post'] );
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_param( 'post', $this->post_id );
		$request->set_param( 'content', 'A comment ' . wp_generate_password( 8, false ) );
		if ( null !== $type ) {
			$request->set_param( 'type', $type );
		}
		return rest_get_server()->dispatch( $request )->get_status();
	}

	/**
	 * With the setting unset, a reader with no subscription keeps the form and can
	 * submit, the same as before this rule existed.
	 */
	public function test_unconfigured_leaves_commenting_unchanged() {
		$reader_id = $this->create_reader();

		$this->assertStringContainsString( '<textarea', $this->render_comment_form_as( $reader_id ) );
		$this->assertInstanceOf( WP_Comment::class, $this->submit_comment_as( $reader_id ) );
		$this->assertSame( 201, $this->rest_create_comment_as( $reader_id ) );
	}

	/**
	 * Subscribers and group seat-holders pass the gate and comment; a reader with
	 * no subscription, and a logged-out visitor, do not. Moderators always do.
	 */
	public function test_only_readers_who_pass_the_gate_may_comment() {
		$this->restrict_comments_to_gate();
		$reader_id    = $this->create_reader();
		$owner_id     = $this->create_subscriber()['owner'];
		$member_id    = $this->create_group_member();
		$moderator_id = self::factory()->user->create( [ 'role' => 'editor' ] );

		$this->assertTrue( Comment_Restriction::is_restricted_for_user( $reader_id ), 'No subscription.' );
		$this->assertTrue( Comment_Restriction::is_restricted_for_user( 0 ), 'Logged out.' );
		$this->assertFalse( Comment_Restriction::is_restricted_for_user( $owner_id ), 'Subscription owner.' );
		$this->assertFalse( Comment_Restriction::is_restricted_for_user( $member_id ), 'Group seat-holder.' );
		$this->assertFalse( Comment_Restriction::is_restricted_for_user( $moderator_id ), 'Moderator.' );
	}

	/**
	 * A refused reader sees the configured message and purchase link where the
	 * form fields were; a subscriber sees the form.
	 */
	public function test_comment_form_shows_the_message_to_a_refused_reader() {
		$this->restrict_comments_to_gate();

		$refused_form = $this->render_comment_form_as( $this->create_reader() );
		$this->assertStringNotContainsString( '<textarea', $refused_form );
		$this->assertStringNotContainsString( 'type="submit"', $refused_form );
		$this->assertStringNotContainsString( '<input', $refused_form, 'No field survives, including the display-name prompt.' );
		$this->assertStringNotContainsString( 'Logged in as', $refused_form, 'No line introduces the missing fields.' );
		$this->assertStringContainsString( 'Only subscribers may comment.', $refused_form );
		$this->assertStringContainsString( 'href="https://example.test/subscribe/"', $refused_form );

		$this->assertStringContainsString( '<textarea', $this->render_comment_form_as( $this->create_subscriber()['owner'] ) );
	}

	/**
	 * Hiding the form is not enough: a refused reader posting straight to
	 * wp-comments-post.php or the REST API is turned away, and a subscriber is not.
	 */
	public function test_direct_submits_are_refused_server_side() {
		$this->restrict_comments_to_gate();
		$reader_id = $this->create_reader();
		$owner_id  = $this->create_subscriber()['owner'];

		$refused = $this->submit_comment_as( $reader_id );
		$this->assertWPError( $refused );
		$this->assertSame( 'newspack_comment_restricted', $refused->get_error_code() );
		$this->assertSame( 403, $this->rest_create_comment_as( $reader_id ) );

		$this->assertInstanceOf( WP_Comment::class, $this->submit_comment_as( $owner_id ) );
		$this->assertSame( 201, $this->rest_create_comment_as( $owner_id ) );
	}

	/**
	 * A comment created on a reader's behalf is judged as its author, not as
	 * whoever is logged in, unless that is staff posting it.
	 */
	public function test_a_submission_is_judged_by_its_author() {
		$this->restrict_comments_to_gate();
		$reader_id    = $this->create_reader();
		$owner_id     = $this->create_subscriber()['owner'];
		$moderator_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		$new_comment  = function ( $author_id, $actor_id ) {
			wp_set_current_user( $actor_id );
			Comment_Restriction::reset_cache();
			return wp_new_comment(
				[
					'comment_post_ID'      => $this->post_id,
					'comment_content'      => 'A comment ' . wp_generate_password( 8, false ),
					'comment_author'       => 'Reader',
					'comment_author_email' => 'reader@example.test',
					'comment_author_url'   => '',
					'user_id'              => $author_id,
				],
				true
			);
		};

		$this->assertWPError( $new_comment( $reader_id, 0 ), 'Refused reader, posted by an anonymous request.' );
		$this->assertIsInt( $new_comment( $owner_id, 0 ), 'Subscriber, posted by an anonymous request.' );
		$this->assertIsInt( $new_comment( $reader_id, $moderator_id ), 'Refused reader, posted by staff.' );
	}

	/**
	 * A setting naming a gate that is trashed or deleted refuses every reader,
	 * even one the gate's rules would admit, rather than reopening commenting
	 * to all of them.
	 */
	public function test_an_unpublished_or_missing_gate_refuses_readers() {
		$owner_id = $this->create_subscriber()['owner'];
		$this->restrict_comments_to_gate();
		$this->assertFalse( Comment_Restriction::is_restricted_for_user( $owner_id ), 'Premise: the published gate admits the subscriber.' );

		wp_trash_post( $this->gate_id );
		Comment_Restriction::reset_cache();
		$this->assertTrue( Comment_Restriction::is_restricted_for_user( $owner_id ), 'Trashed gate.' );

		$this->restrict_comments_to_gate( PHP_INT_MAX );
		$this->assertTrue( Comment_Restriction::is_restricted_for_user( $owner_id ), 'Deleted gate.' );
	}

	/**
	 * While Access Control is not the gating engine (here, Reader Activation is
	 * off), a saved setting restricts nobody.
	 */
	public function test_stands_down_while_gating_is_inactive() {
		$this->restrict_comments_to_gate();
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		Comment_Restriction::reset_cache();

		$this->assertFalse( Comment_Restriction::is_restricted_for_user( $this->create_reader() ) );
	}

	/**
	 * Only reader comments are restricted. A product review from the same reader,
	 * and the review form on a product page, are left alone.
	 */
	public function test_product_reviews_are_not_restricted() {
		$this->restrict_comments_to_gate();
		$reader_id  = $this->create_reader();
		$product_id = self::factory()->post->create(
			[
				'post_type'      => 'product',
				'comment_status' => 'open',
			]
		);
		wp_set_current_user( $reader_id );
		Comment_Restriction::reset_cache();
		// WooCommerce types a product's comments as reviews the same way (WC_Comments::update_comment_type()).
		add_filter(
			'preprocess_comment',
			function ( $comment_data ) use ( $product_id ) {
				if ( (int) $comment_data['comment_post_ID'] === $product_id ) {
					$comment_data['comment_type'] = 'review';
				}
				return $comment_data;
			},
			1
		);

		$review = wp_handle_comment_submission(
			[
				'comment_post_ID' => $product_id,
				'comment'         => 'A review ' . wp_generate_password( 8, false ),
			]
		);
		$this->assertInstanceOf( WP_Comment::class, $review );

		// The form is rendered inside the product page's loop.
		$GLOBALS['post'] = get_post( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		ob_start();
		comment_form( [], $product_id );
		$this->assertStringContainsString( '<textarea', ob_get_clean() );
	}

	/**
	 * Authors and Contributors are judged by the gate, as any reader is.
	 */
	public function test_authors_and_contributors_are_judged_by_the_gate() {
		$this->restrict_comments_to_gate();
		foreach ( [ 'author', 'contributor' ] as $role ) {
			$user_id = self::factory()->user->create( [ 'role' => $role ] );

			$this->assertTrue( Comment_Restriction::is_restricted_for_user( $user_id ), "A $role with no subscription." );
			$this->assertStringNotContainsString( '<textarea', $this->render_comment_form_as( $user_id ), "The form, for a $role." );
			$this->assertWPError( $this->submit_comment_as( $user_id ), "A direct submit, from a $role." );
			$this->assertSame( 403, $this->rest_create_comment_as( $user_id ), "A REST submit, from a $role." );
		}
	}

	/**
	 * An author who passes the gate comments, the same as a subscribed reader.
	 */
	public function test_an_author_who_passes_the_gate_may_comment() {
		$this->restrict_comments_to_gate();
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wcs_create_subscription(
			[
				'customer_id' => $author_id,
				'status'      => 'active',
				'products'    => [ self::PRODUCT_ID ],
			]
		);

		$this->assertFalse( Comment_Restriction::is_restricted_for_user( $author_id ) );
		$this->assertInstanceOf( WP_Comment::class, $this->submit_comment_as( $author_id ) );
	}

	/**
	 * Whoever can edit a post may comment on it, as they may read it. An author
	 * replies under their own article and is refused under a colleague's.
	 */
	public function test_whoever_can_edit_a_post_may_comment_on_it() {
		$this->restrict_comments_to_gate();
		$author_id     = self::factory()->user->create( [ 'role' => 'author' ] );
		$other_post_id = $this->post_id;
		$own_post_id   = self::factory()->post->create(
			[
				'post_author'    => $author_id,
				'comment_status' => 'open',
			]
		);

		$this->post_id = $own_post_id;
		$this->assertStringContainsString( '<textarea', $this->render_comment_form_as( $author_id ), 'The form on their own post.' );
		$this->assertInstanceOf( WP_Comment::class, $this->submit_comment_as( $author_id ), 'A direct submit on their own post.' );
		$this->assertSame( 201, $this->rest_create_comment_as( $author_id ), 'A REST submit on their own post.' );

		$this->post_id = $other_post_id;
		$this->assertStringNotContainsString( '<textarea', $this->render_comment_form_as( $author_id ), 'The form on a colleague\'s post.' );
		$this->assertWPError( $this->submit_comment_as( $author_id ), 'A direct submit on a colleague\'s post.' );
		$this->assertSame( 403, $this->rest_create_comment_as( $author_id ), 'A REST submit on a colleague\'s post.' );
	}

	/**
	 * A contributor cannot edit their own post once it is published, so the
	 * gate decides there too.
	 */
	public function test_a_contributor_is_judged_by_the_gate_on_their_own_published_post() {
		$this->restrict_comments_to_gate();
		$contributor_id = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$this->post_id  = self::factory()->post->create(
			[
				'post_author'    => $contributor_id,
				'post_status'    => 'publish',
				'comment_status' => 'open',
			]
		);

		$this->assertStringNotContainsString( '<textarea', $this->render_comment_form_as( $contributor_id ) );
		$this->assertWPError( $this->submit_comment_as( $contributor_id ) );
		$this->assertSame( 403, $this->rest_create_comment_as( $contributor_id ) );
	}

	/**
	 * With no current post, the form falls back to the gate's verdict.
	 */
	public function test_the_form_falls_back_to_the_gate_without_a_current_post() {
		$this->restrict_comments_to_gate();
		$author_id     = self::factory()->user->create( [ 'role' => 'author' ] );
		$this->post_id = self::factory()->post->create(
			[
				'post_author'    => $author_id,
				'comment_status' => 'open',
			]
		);
		wp_set_current_user( $author_id );
		Comment_Restriction::reset_cache();
		unset( $GLOBALS['post'] );

		$this->assertSame( [], Comment_Restriction::filter_comment_form_fields( [ 'comment' => '<textarea></textarea>' ] ) );
	}

	/**
	 * An account a site filters in may always comment, as staff may.
	 */
	public function test_filtered_in_account_comments_regardless() {
		$this->restrict_comments_to_gate();
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$skip      = function ( $skips, $user_id ) use ( $author_id ) {
			return $user_id === $author_id ? true : $skips;
		};
		add_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10, 2 );
		Comment_Restriction::reset_cache();
		$is_restricted = Comment_Restriction::is_restricted_for_user( $author_id );
		$submitted     = $this->submit_comment_as( $author_id );
		remove_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10 );

		$this->assertFalse( $is_restricted );
		$this->assertInstanceOf( WP_Comment::class, $submitted );
	}

	/**
	 * The per-post edit check runs once per user and post, however many reply links ask.
	 */
	public function test_the_per_post_edit_check_is_asked_once_per_request() {
		$this->restrict_comments_to_gate();
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $author_id );
		Comment_Restriction::reset_cache();
		$GLOBALS['post'] = get_post( $this->post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$asks  = 0;
		$count = function ( $allcaps, $caps, $args ) use ( &$asks ) {
			if ( 'edit_post' === ( $args[0] ?? '' ) ) {
				++$asks;
			}
			return $allcaps;
		};
		add_filter( 'user_has_cap', $count, 10, 3 );
		Comment_Restriction::filter_comment_reply_link( '<a>Reply</a>' );
		Comment_Restriction::filter_comment_reply_link( '<a>Reply</a>' );
		Comment_Restriction::filter_comment_reply_link( '<a>Reply</a>' );
		remove_filter( 'user_has_cap', $count, 10 );

		$this->assertSame( 1, $asks );
	}

	/**
	 * Check a comment the way the REST controller does, with the raw type it
	 * was sent and no normalization by wp_new_comment().
	 *
	 * @param int   $user_id      Comment author, also the current user.
	 * @param mixed $comment_type Comment type.
	 *
	 * @return int|string|WP_Error
	 */
	private function allow_comment_as( $user_id, $comment_type ) {
		wp_set_current_user( $user_id );
		Comment_Restriction::reset_cache();
		return wp_allow_comment(
			[
				'comment_post_ID'      => $this->post_id,
				'comment_parent'       => 0,
				'comment_author'       => 'Reader',
				'comment_author_email' => 'reader@example.test',
				'comment_author_url'   => '',
				'comment_author_IP'    => '127.0.0.1',
				'comment_agent'        => '',
				'comment_date'         => current_time( 'mysql' ),
				'comment_date_gmt'     => current_time( 'mysql', true ),
				'comment_content'      => 'A comment ' . wp_generate_password( 8, false ),
				'comment_type'         => $comment_type,
				'user_id'              => $user_id,
			],
			true
		);
	}

	/**
	 * Replace a reader's email-derived display name with a real one.
	 *
	 * @param int $user_id Reader.
	 */
	private function give_real_name( $user_id ) {
		wp_update_user(
			[
				'ID'           => $user_id,
				'display_name' => 'Rae Reader',
			]
		);
	}

	/**
	 * REST copies a `type` it sees as empty, such as an empty array, into the
	 * comment unchecked. That is a plain comment, not a fatal, whether or not
	 * commenting is restricted.
	 */
	public function test_a_rest_comment_type_of_an_empty_array_is_not_a_fatal() {
		// A reader whose name still comes from their email is refused over REST for
		// that reason alone, so each reader here gets a real one.
		$reader_id = $this->create_reader();
		$this->give_real_name( $reader_id );
		$this->assertSame( 201, $this->rest_create_comment_as( $reader_id, [] ), 'Unrestricted.' );

		$this->restrict_comments_to_gate();
		$subscriber_id = $this->create_subscriber()['owner'];
		$this->give_real_name( $subscriber_id );
		$this->assertSame( 201, $this->rest_create_comment_as( $subscriber_id, [] ), 'Subscriber the gate admits.' );
	}

	/**
	 * Comment types core stores as a plain comment.
	 *
	 * @return array
	 */
	public function empty_comment_types() {
		return [
			'empty string'                     => [ '' ],
			'string zero'                      => [ '0' ],
			'integer zero'                     => [ 0 ],
			'false'                            => [ false ],
			'empty array'                      => [ [] ],
			'null, read as empty by the check' => [ null ],
		];
	}

	/**
	 * Any empty type is a plain comment to wp_insert_comment(), so the
	 * restriction judges it as a reader comment.
	 *
	 * @dataProvider empty_comment_types
	 *
	 * @param mixed $comment_type Comment type.
	 */
	public function test_any_empty_comment_type_is_a_reader_comment( $comment_type ) {
		$this->restrict_comments_to_gate();
		$result = $this->allow_comment_as( $this->create_reader(), $comment_type );

		$this->assertWPError( $result );
		$this->assertSame( 'newspack_comment_restricted', $result->get_error_code() );
	}

	/**
	 * A non-empty type other than `comment` is not a reader comment, even when
	 * it is not a string.
	 *
	 * @dataProvider other_comment_types
	 *
	 * @param mixed $comment_type Comment type.
	 */
	public function test_other_comment_types_are_not_refused( $comment_type ) {
		$this->restrict_comments_to_gate();
		$result = $this->allow_comment_as( $this->create_reader(), $comment_type );

		$this->assertFalse( is_wp_error( $result ) && 'newspack_comment_restricted' === $result->get_error_code() );
	}

	/**
	 * Comment types that are not reader comments.
	 *
	 * @return array
	 */
	public function other_comment_types() {
		return [
			'custom type'               => [ 'custom' ],
			'array holding a type name' => [ [ 'comment' ] ],
		];
	}
}
