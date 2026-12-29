<?php
/**
 * Tests for saved stories: storage, the REST API, the Jetpack service and personal data.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Saved_Stories;
use Newspack\Reader_Activation;
use Newspack\Reader_Data;
use Newspack\Saved_Stories;
use Newspack\Saved_Stories_Sharing;

require_once __DIR__ . '/../mocks/wc-mocks.php';
require_once __DIR__ . '/../mocks/wc-my-account.php';
require_once __DIR__ . '/../mocks/user-switching-mock.php';
require_once __DIR__ . '/../mocks/jetpack-mock.php';
require_once __DIR__ . '/../mocks/jetpack-sharing-mock.php';

/**
 * Test saved stories.
 *
 * @group saved-stories
 */
class Newspack_Test_Saved_Stories extends WP_UnitTestCase {
	/**
	 * Reader's email address.
	 */
	const EMAIL = 'saver@yourgroovydomain.com';

	/**
	 * Reader.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * The active theme before a test.
	 *
	 * @var string
	 */
	private $original_theme;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		$this->reader_id      = self::factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => self::EMAIL,
			]
		);
		$this->original_theme = get_stylesheet();
		update_option( 'date_format', 'F j, Y' );
		do_action( 'rest_api_init' );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_test_switched_from_user'] );
		Jetpack::$test_active_modules = [];
		if ( get_stylesheet() !== $this->original_theme ) {
			switch_theme( $this->original_theme );
		}
		$registry = WP_Block_Type_Registry::get_instance();
		if ( $registry->is_registered( 'jetpack/sharing-button' ) ) {
			$registry->unregister( 'jetpack/sharing-button' );
		}
		foreach ( [ 'newspack_reader_activation_enabled', 'newspack_my_account_version' ] as $filter ) {
			remove_all_filters( $filter );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create a published story.
	 *
	 * @param array $args Post arguments.
	 * @return int
	 */
	private function create_story( array $args = [] ): int {
		return self::factory()->post->create( $args );
	}

	/**
	 * Send a request to the API.
	 *
	 * @param string $method Method.
	 * @param string $path   Path after the route.
	 * @param array  $params Parameters.
	 * @return WP_REST_Response
	 */
	private function request( string $method, string $path = '', array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/newspack/v1/saved-stories' . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * Saving is idempotent and keeps the first date, and removing forgets the story.
	 */
	public function test_saving_twice_keeps_the_first_date() {
		$story = $this->create_story();
		$first = Saved_Stories::save( $this->reader_id, $story, 1000 );
		$this->assertSame( 1000, $first );
		$this->assertSame( 1000, Saved_Stories::save( $this->reader_id, $story ) );
		$this->assertSame( [ $story => 1000 ], Saved_Stories::get_saved( $this->reader_id ) );
		$this->assertTrue( Saved_Stories::is_saved( $this->reader_id, $story ) );

		$this->assertSame( 1000, Saved_Stories::remove( $this->reader_id, $story ) );
		$this->assertSame( 0, Saved_Stories::remove( $this->reader_id, $story ) );
		$this->assertFalse( Saved_Stories::is_saved( $this->reader_id, $story ) );
	}

	/**
	 * A save that starts before another finishes keeps both, and a story stored twice
	 * by the same race shows once and is removed whole.
	 */
	public function test_racing_saves_keep_both_stories() {
		[ $one, $two ] = [ $this->create_story(), $this->create_story() ];
		$racing        = function ( $check, $user_id, $key ) use ( $two, &$racing ) {
			if ( Saved_Stories::get_meta_key() === $key ) {
				remove_filter( 'add_user_metadata', $racing );
				Saved_Stories::save( $user_id, $two );
			}
			return $check;
		};
		add_filter( 'add_user_metadata', $racing, 10, 3 );
		Saved_Stories::save( $this->reader_id, $one );
		$this->assertEqualsCanonicalizing( [ $one, $two ], array_keys( Saved_Stories::get_saved( $this->reader_id ) ) );

		add_user_meta( $this->reader_id, Saved_Stories::get_meta_key(), $one . ':5' );
		$this->assertCount( 2, Saved_Stories::get_saved( $this->reader_id ) );
		Saved_Stories::remove( $this->reader_id, $one );
		$this->assertSame( [ $two ], array_keys( Saved_Stories::get_saved( $this->reader_id ) ) );
	}

	/**
	 * A date in the future is stored as now.
	 */
	public function test_future_date_is_stored_as_now() {
		$saved_at = Saved_Stories::save( $this->reader_id, $this->create_story(), time() + DAY_IN_SECONDS );
		$this->assertLessThanOrEqual( time(), $saved_at );
	}

	/**
	 * At the limit a save is refused and nothing is dropped, unless a saved story was
	 * permanently deleted.
	 */
	public function test_limit_refuses_a_save_without_dropping_stories() {
		$kept = $this->create_story();
		$gone = $this->create_story();
		Saved_Stories::save( $this->reader_id, $kept, 1 );
		Saved_Stories::save( $this->reader_id, $gone, 2 );
		$fillers = self::factory()->post->create_many( 3 );
		$fill    = function ( $value, $user_id, $key ) use ( $fillers ) {
			if ( Saved_Stories::get_meta_key() !== $key ) {
				return $value;
			}
			global $wpdb;
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id", $user_id, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			for ( $i = count( $rows ), $id = $fillers[0] + 100000; $i < Saved_Stories::MAX_STORIES; $i++, $id++ ) {
				wp_cache_set(
					$id,
					(object) [
						'ID'     => $id,
						'filter' => 'raw',
					],
					'posts'
				);
				$rows[] = $id . ':3';
			}
			return $rows;
		};
		add_filter( 'get_user_metadata', $fill, 10, 3 );
		$this->assertCount( Saved_Stories::MAX_STORIES, Saved_Stories::get_saved( $this->reader_id ) );
		$result = Saved_Stories::save( $this->reader_id, $fillers[1] );
		$this->assertWPError( $result );
		$this->assertSame( 'newspack_saved_stories_limit', $result->get_error_code() );
		$this->assertStringContainsString( '1,000', $result->get_error_message() );
		$this->assertTrue( Saved_Stories::is_saved( $this->reader_id, $kept ) );

		wp_delete_post( $gone, true );
		$this->assertIsInt( Saved_Stories::save( $this->reader_id, $fillers[1] ) );
		remove_filter( 'get_user_metadata', $fill );
		$this->assertEqualsCanonicalizing( [ $kept, $fillers[1] ], array_keys( Saved_Stories::get_saved( $this->reader_id ) ) );
	}

	/**
	 * Only published, public stories can be saved.
	 */
	public function test_only_published_public_stories_can_be_saved() {
		register_post_type( 'np_hidden_type', [ 'public' => false ] );
		$this->assertTrue( Saved_Stories::can_save_post( $this->create_story() ) );
		foreach ( [ 'draft', 'private', 'pending', 'trash' ] as $status ) {
			$this->assertFalse( Saved_Stories::can_save_post( $this->create_story( [ 'post_status' => $status ] ) ), $status );
		}
		foreach ( [ 'page', 'np_hidden_type' ] as $post_type ) {
			$this->assertFalse( Saved_Stories::can_save_post( $this->create_story( [ 'post_type' => $post_type ] ) ), $post_type );
		}
		$this->assertFalse( Saved_Stories::can_save_post( 0 ) );
		$this->assertFalse( Saved_Stories::can_save_post( 99999999 ) );
		unregister_post_type( 'np_hidden_type' );
	}

	/**
	 * The list sorts by when stories were saved, comes in parts, and leaves out
	 * stories that are no longer published without forgetting them.
	 */
	public function test_unpublished_stories_leave_the_list_but_stay_saved() {
		$ids = [];
		foreach ( [ 100, 300, 200 ] as $index => $saved_at ) {
			$ids[ $index ] = $this->create_story( [ 'post_title' => 'Story &amp; ' . $saved_at ] );
			Saved_Stories::save( $this->reader_id, $ids[ $index ], $saved_at );
		}
		$order = fn( ...$args ) => array_column( Saved_Stories::get_stories( $this->reader_id, ...$args )['stories'], 'id' );
		$this->assertSame( [ $ids[1], $ids[2], $ids[0] ], $order() );
		$this->assertSame( [ $ids[0], $ids[2], $ids[1] ], $order( Saved_Stories::ORDER_OLDEST ) );
		$this->assertSame( [ $ids[0], $ids[2], $ids[1] ], $order( Saved_Stories::ORDER_TITLE ) );
		$this->assertSame( [ $ids[2] ], $order( Saved_Stories::ORDER_NEWEST, 1, 1 ) );

		wp_update_post(
			[
				'ID'          => $ids[1],
				'post_status' => 'draft',
			]
		);
		$result = Saved_Stories::get_stories( $this->reader_id );
		$this->assertSame( 2, $result['total'] );
		$this->assertSame( 'Story & 200', $result['stories'][0]['title'] );
		$this->assertTrue( Saved_Stories::is_saved( $this->reader_id, $ids[1] ) );

		wp_publish_post( $ids[1] );
		$this->assertSame( 3, Saved_Stories::get_stories( $this->reader_id )['total'] );
	}

	/**
	 * Each story carries what its row on the page shows.
	 */
	public function test_story_data_is_ready_to_print() {
		$category = self::factory()->category->create( [ 'name' => 'Local News' ] );
		$author   = self::factory()->user->create( [ 'display_name' => 'Paula Grimes' ] );
		$story    = $this->create_story(
			[
				'post_author'   => $author,
				'post_category' => [ $category ],
			]
		);
		$image    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $story );
		set_post_thumbnail( $story, $image );
		$data = Saved_Stories::get_story_data( get_post( $story ), strtotime( '2026-12-08 12:00:00 UTC' ), [ 'byline' ] );
		$this->assertSame( 'Local News', $data['section'] );
		$this->assertSame( 'By Paula Grimes', $data['byline'] );
		$this->assertSame( 'December 8, 2026', $data['saved_date'] );
		$this->assertSame( $image, $data['image_id'] );
		$this->assertSame( get_permalink( $story ), $data['url'] );
	}

	/**
	 * A story behind a gate never gives away its text: only an excerpt written by hand shows.
	 */
	public function test_gated_story_never_shows_its_text() {
		$text    = [
			'post_content' => '<!-- wp:paragraph --><p>Secret figures from the audit.</p><!-- /wp:paragraph -->',
			'post_excerpt' => '',
		];
		$open    = $this->create_story( $text );
		$gated   = $this->create_story( $text );
		$written = $this->create_story( [ 'post_excerpt' => 'What the audit covers.' ] + $text );
		$locked  = $this->create_story( [ 'post_password' => 'secret' ] + $text );
		$partial = $this->create_story(
			[
				'post_content' => '<!-- wp:paragraph --><p>Open part.</p><!-- /wp:paragraph --><!-- wp:group {"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}}} --><div class="wp-block-group"><!-- wp:paragraph --><p>Members part.</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
				'post_excerpt' => '',
			]
		);
		$excerpt = fn( $id ) => Saved_Stories::get_story_data( get_post( $id ), 1, [ 'excerpt' ] )['excerpt'];
		$this->assertSame( 'Secret figures from the audit.', $excerpt( $open ) );
		$this->assertSame( '', $excerpt( $locked ) );
		$this->assertSame( 'Open part.', $excerpt( $partial ) );

		$restrict = fn( $restricted, $post_id ) => in_array( $post_id, [ $gated, $written ], true );
		foreach ( [ 'newspack_post_has_restrictions', 'newspack_is_post_restricted' ] as $filter ) {
			add_filter( $filter, $restrict, 99, 2 );
			$this->assertSame( '', $excerpt( $gated ), $filter );
			$this->assertSame( 'What the audit covers.', $excerpt( $written ), $filter );
			remove_filter( $filter, $restrict, 99 );
		}
	}

	/**
	 * The API refuses visitors and sessions an admin switched into.
	 */
	public function test_api_refuses_visitors_and_switched_sessions() {
		$story = $this->create_story();
		foreach ( [ [ 'GET', '' ], [ 'GET', "/$story" ], [ 'POST', "/$story" ], [ 'DELETE', "/$story" ] ] as [ $method, $path ] ) {
			$this->assertSame( 401, $this->request( $method, $path )->get_status(), $method );
		}

		wp_set_current_user( $this->reader_id );
		$GLOBALS['newspack_test_switched_from_user'] = get_user_by( 'id', self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( 403, $this->request( 'POST', "/$story" )->get_status() );
		$this->assertSame( 403, $this->request( 'DELETE', "/$story" )->get_status() );
		$this->assertSame( 200, $this->request( 'GET' )->get_status() );
		$this->assertEmpty( Saved_Stories::get_saved( $this->reader_id ) );
	}

	/**
	 * The API saves, lists and removes the signed-in reader's own stories.
	 */
	public function test_api_only_changes_the_readers_own_list() {
		$other = self::factory()->user->create();
		$story = $this->create_story( [ 'post_title' => 'Ferry returns' ] );
		wp_set_current_user( $this->reader_id );

		$saved = $this->request( 'POST', "/$story", [ 'user_id' => $other ] )->get_data();
		$this->assertTrue( $saved['saved'] );
		$this->assertSame( $saved['saved_at'], $this->request( 'POST', "/$story" )->get_data()['saved_at'] );
		$this->assertEmpty( Saved_Stories::get_saved( $other ) );

		$this->assertTrue( $this->request( 'GET', "/$story" )->get_data()['saved'] );
		$list = $this->request( 'GET' )->get_data();
		$this->assertSame( 1, $list['total'] );
		$this->assertStringContainsString( 'Ferry returns', $list['stories'][0]['html'] );
		$this->assertStringContainsString( 'data-story-id="' . $story . '"', $list['stories'][0]['html'] );

		$removed = $this->request( 'DELETE', "/$story" )->get_data();
		$this->assertSame( [ false, $saved['saved_at'] ], [ $removed['saved'], $removed['saved_at'] ] );
		$this->assertSame( 200, $this->request( 'DELETE', "/$story" )->get_status() );

		$this->request( 'POST', "/$story", [ 'saved_at' => 1234 ] );
		$this->assertSame( [ $story => 1234 ], Saved_Stories::get_saved( $this->reader_id ) );
	}

	/**
	 * A save says whether it added the story, so Undo never deletes an earlier one. A save
	 * sent again because its answer was lost counts as the one that added it.
	 */
	public function test_api_tells_a_new_save_from_an_earlier_one() {
		wp_set_current_user( $this->reader_id );
		$story   = $this->create_story();
		$created = fn( $params = [] ) => $this->request( 'POST', "/$story", $params )->get_data()['created'] ?? null;
		$this->assertTrue( $created() );
		$this->assertFalse( $created() );
		$this->assertTrue( $created( [ 'tried_ago' => 30 ] ) );

		Saved_Stories::remove( $this->reader_id, $story );
		Saved_Stories::save( $this->reader_id, $story, time() - 100 );
		$this->assertFalse( $created( [ 'tried_ago' => 30 ] ) );
	}

	/**
	 * The API validates what it is sent.
	 */
	public function test_api_refuses_invalid_input() {
		wp_set_current_user( $this->reader_id );
		$this->assertSame( 404, $this->request( 'POST', '/99999999' )->get_status() );
		$this->assertSame( 404, $this->request( 'POST', '/' . $this->create_story( [ 'post_status' => 'draft' ] ) )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', '/0' )->get_status() );
		$this->assertSame( 404, $this->request( 'POST', '/abc' )->get_status() );
		$this->assertSame( 400, $this->request( 'GET', '', [ 'order' => 'random' ] )->get_status() );
		$this->assertSame( 400, $this->request( 'GET', '', [ 'per_page' => 101 ] )->get_status() );
		$this->assertSame( 400, $this->request( 'GET', '', [ 'offset' => -1 ] )->get_status() );
	}

	/**
	 * The service is offered only with reader accounts and My Account v1.
	 */
	public function test_service_needs_reader_accounts_and_my_account() {
		$this->assertSame( 'Newspack_Jetpack_Save_Story', Saved_Stories_Sharing::register_service( [] )[ Saved_Stories_Sharing::SERVICE ] );

		add_filter( 'newspack_my_account_version', fn() => '0.0.0' );
		$this->assertSame( [], Saved_Stories_Sharing::register_service( [] ) );
		remove_all_filters( 'newspack_my_account_version' );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertSame( [], Saved_Stories_Sharing::register_service( [] ) );
	}

	/**
	 * The button shows only on the story's own page, and leaves no empty item elsewhere.
	 */
	public function test_button_shows_on_the_story_only() {
		$story   = $this->create_story();
		$other   = $this->create_story();
		$service = Saved_Stories_Sharing::SERVICE;
		$enabled = [
			'visible' => [
				'facebook' => 1,
				$service   => 1,
			],
			'hidden'  => [],
			'all'     => [ $service => 1 ],
		];

		$this->go_to( get_permalink( $story ) );
		$GLOBALS['post'] = get_post( $story ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertSame( $enabled, Saved_Stories_Sharing::filter_enabled_services( $enabled ) );
		$this->assertFalse( Saved_Stories_Sharing::should_display( get_post( $other ) ) );

		$this->go_to( home_url( '/' ) );
		$filtered = Saved_Stories_Sharing::filter_enabled_services( $enabled );
		$this->assertSame( [ 'facebook' => 1 ], $filtered['visible'] );
		$this->assertSame( [], $filtered['all'] );
	}

	/**
	 * The button is the same for every reader, whichever theme prints it.
	 */
	public function test_button_markup_is_the_same_for_everyone() {
		$story = $this->create_story();
		Saved_Stories::save( $this->reader_id, $story );
		Saved_Stories_Sharing::register_service( [] );
		register_block_type( 'jetpack/sharing-button', [] );
		$render = function () use ( $story ) {
			$this->go_to( get_permalink( $story ) );
			$block  = Saved_Stories_Sharing::render_block_button( '', [ 'attrs' => [ 'service' => Saved_Stories_Sharing::SERVICE ] ], null );
			$source = new Newspack_Jetpack_Save_Story( Saved_Stories_Sharing::SERVICE, [] );
			return [ $block, $source->get_display( get_post( $story ) ) ];
		};
		$visitor = $render();
		wp_set_current_user( $this->reader_id );
		$this->assertSame( $visitor, $render() );

		foreach ( $visitor as $markup ) {
			$tags = new WP_HTML_Tag_Processor( $markup );
			$this->assertTrue( $tags->next_tag( 'a' ) );
			$this->assertSame( '#', $tags->get_attribute( 'href' ), 'A link to the story is prefetched, and shown again once the reader signs in.' );
			$this->assertSame( 'button', $tags->get_attribute( 'role' ) );
			$this->assertSame( 'false', $tags->get_attribute( 'aria-pressed' ) );
			$this->assertSame( 'Save this story', $tags->get_attribute( 'aria-label' ) );
			$this->assertNull( $tags->get_attribute( 'aria-labelledby' ) );
			$this->assertTrue( $tags->next_tag( [ 'class_name' => 'newspack-save-story__label' ] ) );
			$this->assertSame( 'Save', $tags->get_attribute( 'data-save' ) );
			$this->assertSame( 'Saved', $tags->get_attribute( 'data-saved' ) );
			$this->assertStringContainsString( '>Save</span>', $markup );
			$this->assertSame( 2, substr_count( $markup, '<svg' ) );
		}
	}

	/**
	 * Both themes' buttons print the publisher's words, before and after saving, escaped.
	 */
	public function test_button_prints_the_publishers_words() {
		$story = $this->create_story();
		Reader_Activation::update_setting( My_Account_Saved_Stories::SETTING_SAVE_LABEL, 'Read "later" & on' );
		Reader_Activation::update_setting( My_Account_Saved_Stories::SETTING_SAVED_LABEL, 'On my list' );
		Saved_Stories_Sharing::register_service( [] );
		register_block_type( 'jetpack/sharing-button', [] );
		$this->go_to( get_permalink( $story ) );
		$GLOBALS['post'] = get_post( $story ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$source          = new Newspack_Jetpack_Save_Story( Saved_Stories_Sharing::SERVICE, [] );
		$printed         = [
			Saved_Stories_Sharing::render_block_button( '', [ 'attrs' => [ 'service' => Saved_Stories_Sharing::SERVICE ] ] ),
			$source->get_display( get_post( $story ) ),
		];
		foreach ( $printed as $markup ) {
			$tags = new WP_HTML_Tag_Processor( $markup );
			$tags->next_tag( 'a' );
			$this->assertSame( 'Read "later" & on', $tags->get_attribute( 'aria-label' ) );
			$tags->next_tag( [ 'class_name' => 'newspack-save-story__label' ] );
			$this->assertSame( 'Read "later" & on', $tags->get_attribute( 'data-save' ) );
			$this->assertSame( 'On my list', $tags->get_attribute( 'data-saved' ) );
			$this->assertStringContainsString( '>Read &quot;later&quot; &amp; on</span>', $markup );
		}
	}

	/**
	 * A block left in a template prints nothing while Jetpack's block is off.
	 */
	public function test_block_button_needs_jetpacks_block() {
		$this->go_to( get_permalink( $this->create_story() ) );
		$GLOBALS['post'] = get_queried_object(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$render          = fn() => Saved_Stories_Sharing::render_block_button( '', [ 'attrs' => [ 'service' => Saved_Stories_Sharing::SERVICE ] ] );
		$this->assertSame( '', $render() );
		register_block_type( 'jetpack/sharing-button', [] );
		$this->assertNotSame( '', $render() );
	}

	/**
	 * The editor gets the button's words translated, and knows when it is the Site Editor.
	 */
	public function test_editor_gets_translated_words() {
		$translate = fn( $translation, $text ) => "[$text]";
		add_filter( 'gettext_newspack-plugin', $translate, 10, 2 );
		add_filter( 'gettext_with_context_newspack-plugin', $translate, 10, 2 );
		set_current_screen( 'site-editor' );
		$in_site_editor = Saved_Stories_Sharing::get_editor_data();
		set_current_screen( 'post' );
		$in_post_editor = Saved_Stories_Sharing::get_editor_data();
		set_current_screen( 'front' );
		remove_filter( 'gettext_newspack-plugin', $translate, 10 );
		remove_filter( 'gettext_with_context_newspack-plugin', $translate, 10 );
		$this->assertSame( '1', $in_site_editor['is_site_editor'] );
		$this->assertSame( '', $in_post_editor['is_site_editor'] );
		$this->assertSame( '[Save]', $in_site_editor['label'] );
		$this->assertStringStartsWith( '[', $in_site_editor['description'] );
	}

	/**
	 * Only a signed-in reader's page says whether they saved the story.
	 */
	public function test_only_a_signed_in_page_says_the_story_is_saved() {
		$story = $this->create_story();
		Saved_Stories::save( $this->reader_id, $story );
		$this->assertSame( '', Saved_Stories_Sharing::get_script_data( get_post( $story ) )['is_saved'] );
		wp_set_current_user( $this->reader_id );
		$this->assertSame( '1', Saved_Stories_Sharing::get_script_data( get_post( $story ) )['is_saved'] );
	}

	/**
	 * On a classic theme, Jetpack's sharing settings say whether the button is on.
	 */
	public function test_jetpack_settings_turn_the_button_on() {
		update_option(
			'sharing-services',
			[
				'visible' => [ 'facebook', Saved_Stories_Sharing::SERVICE ],
				'hidden'  => [],
			]
		);
		$this->assertFalse( Saved_Stories_Sharing::is_button_enabled() );
		Jetpack::$test_active_modules = [ 'sharedaddy' ];
		$this->assertTrue( Saved_Stories_Sharing::is_button_enabled() );
		update_option( 'sharing-services', [ 'visible' => [ 'facebook' ] ] );
		$this->assertFalse( Saved_Stories_Sharing::is_button_enabled() );
	}

	/**
	 * On a block theme, the templates say so, and the answer follows their changes.
	 */
	public function test_templates_turn_the_button_on() {
		switch_theme( 'twentytwentyfive' );
		$this->assertTrue( wp_is_block_theme() );
		register_block_type( 'jetpack/sharing-button', [] );
		$this->assertFalse( Saved_Stories_Sharing::is_button_enabled() );
		$this->assertIsArray( get_option( Saved_Stories_Sharing::TEMPLATES_OPTION ) );

		$pattern  = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_content' => '<!-- wp:jetpack/sharing-buttons --><ul><!-- wp:jetpack/sharing-button {"label":"Save","service":"newspack-save-story"} /--></ul><!-- /wp:jetpack/sharing-buttons -->',
			]
		);
		$template = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'single',
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:block {"ref":' . $pattern . '} /--></div><!-- /wp:group -->',
			]
		);
		wp_set_object_terms( $template, 'twentytwentyfive', 'wp_theme' );
		wp_update_post( [ 'ID' => $template ] );
		$this->assertTrue( Saved_Stories_Sharing::is_button_enabled() );

		wp_delete_post( $template, true );
		$this->assertFalse( Saved_Stories_Sharing::is_button_enabled() );
	}

	/**
	 * The answer is read once, not on every page load.
	 */
	public function test_templates_are_read_once() {
		switch_theme( 'twentytwentyfive' );
		register_block_type( 'jetpack/sharing-button', [] );
		Saved_Stories_Sharing::is_button_enabled();
		$reads = 0;
		$count = function ( $templates ) use ( &$reads ) {
			$reads++;
			return $templates;
		};
		add_filter( 'pre_get_block_templates', $count );
		Saved_Stories_Sharing::is_button_enabled();
		remove_filter( 'pre_get_block_templates', $count );
		$this->assertSame( 0, $reads );
	}

	/**
	 * Signing in on a page tells it what the reader saved.
	 */
	public function test_signing_in_tells_the_page_what_is_saved() {
		$story = $this->create_story();
		Saved_Stories::save( $this->reader_id, $story );
		$response = apply_filters( 'newspack_session_hydration_response', [], $this->reader_id );
		$this->assertSame( [ $story ], $response['saved_stories'] );
	}

	/**
	 * The list stays out of reader data, which access rules, segments and
	 * integrations read.
	 */
	public function test_stays_out_of_reader_data() {
		Saved_Stories::save( $this->reader_id, $this->create_story() );
		$this->assertSame( [], Reader_Data::get_data( $this->reader_id ) );
		$this->assertEmpty( preg_grep( '/saved.?stor/', Reader_Data::get_read_only_keys() ) );
	}

	/**
	 * The export lists every saved story, without the title of one that is no longer public.
	 */
	public function test_export_hides_the_title_of_an_unpublished_story() {
		$public = $this->create_story( [ 'post_title' => 'Public story' ] );
		$draft  = $this->create_story( [ 'post_title' => 'Pulled story' ] );
		Saved_Stories::save( $this->reader_id, $public );
		Saved_Stories::save( $this->reader_id, $draft );
		wp_update_post(
			[
				'ID'          => $draft,
				'post_status' => 'draft',
			]
		);
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', [] );
		$export    = call_user_func( $exporters[ Saved_Stories::PRIVACY_ID ]['callback'], self::EMAIL, 1 );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 2, $export['data'] );
		$this->assertStringContainsString( 'Public story', wp_json_encode( $export ) );
		$this->assertStringNotContainsString( 'Pulled story', wp_json_encode( $export ) );
		$this->assertSame( [], Saved_Stories::export_personal_data( 'nobody@yourgroovydomain.com' )['data'] );
	}

	/**
	 * Leaving a site of a network forgets that site's list alone.
	 */
	public function test_leaving_a_site_keeps_the_lists_of_others() {
		global $wpdb;
		$other_site_key = $wpdb->base_prefix . '99_' . Saved_Stories::META_KEY;
		Saved_Stories::save( $this->reader_id, $this->create_story() );
		add_user_meta( $this->reader_id, $other_site_key, '5:1000' );
		do_action( 'remove_user_from_blog', $this->reader_id, get_current_blog_id(), 0 );
		$this->assertSame( [], Saved_Stories::get_saved( $this->reader_id ) );
		$this->assertSame( [ '5:1000' ], get_user_meta( $this->reader_id, $other_site_key, false ) );
	}

	/**
	 * Erasing forgets the list, and so does deleting the account.
	 */
	public function test_erasing_or_deleting_the_account_forgets_the_list() {
		$story = $this->create_story();
		Saved_Stories::save( $this->reader_id, $story );
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', [] );
		$erase   = $erasers[ Saved_Stories::PRIVACY_ID ]['callback'];
		$this->assertTrue( $erase( self::EMAIL, 1 )['items_removed'] );
		$this->assertFalse( $erase( self::EMAIL, 1 )['items_removed'] );
		$this->assertEmpty( Saved_Stories::get_saved( $this->reader_id ) );

		Saved_Stories::save( $this->reader_id, $story );
		wp_delete_user( $this->reader_id );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s", Saved_Stories::get_meta_key() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
