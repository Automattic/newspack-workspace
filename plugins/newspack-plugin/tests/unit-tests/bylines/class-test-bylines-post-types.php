<?php
/**
 * Test the post types that support custom bylines.
 *
 * @package Newspack\Tests
 * @covers \Newspack\Bylines
 */

namespace Newspack\Tests\Unit\Bylines;

use Newspack\Bylines;

/**
 * Other post types opt into custom bylines through `newspack_bylines_post_types`.
 *
 * @group byline-block
 */
class Test_Bylines_Post_Types extends \WP_UnitTestCase {

	const POST_TYPE = 'np_byline_test';

	/**
	 * Register a post type to opt in.
	 */
	public function set_up(): void {
		parent::set_up();
		register_post_type(
			self::POST_TYPE,
			[
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => [ 'title', 'editor', 'author', 'custom-fields' ],
			]
		);
	}

	/**
	 * Clean up the post type, its meta, the filter and the editor screen.
	 */
	public function tear_down(): void {
		remove_all_filters( 'newspack_bylines_post_types' );
		unregister_post_meta( self::POST_TYPE, Bylines::META_KEY_ACTIVE );
		unregister_post_meta( self::POST_TYPE, Bylines::META_KEY_BYLINE );
		unregister_post_type( self::POST_TYPE );
		wp_dequeue_script( 'newspack-bylines' );
		wp_dequeue_style( 'newspack-bylines' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Add the test post type through the filter.
	 */
	private function opt_in(): void {
		add_filter(
			'newspack_bylines_post_types',
			function ( $post_types ) {
				$post_types[] = self::POST_TYPE;
				return $post_types;
			}
		);
	}

	/**
	 * Open the block editor for a post type.
	 *
	 * @param string $post_type Post type.
	 */
	private function open_block_editor( string $post_type ): void {
		set_current_screen( $post_type );
		get_current_screen()->is_block_editor( true );
	}

	/**
	 * Posts support custom bylines by default.
	 */
	public function test_default_post_types() {
		$this->assertSame( [ 'post' ], Bylines::get_post_types() );
	}

	/**
	 * Without the filter, other post types get no byline meta.
	 */
	public function test_meta_not_registered_for_other_post_types_by_default() {
		Bylines::register_post_meta();
		$this->assertTrue( registered_meta_key_exists( 'post', Bylines::META_KEY_BYLINE, 'post' ) );
		$this->assertFalse( registered_meta_key_exists( 'post', Bylines::META_KEY_BYLINE, self::POST_TYPE ) );
	}

	/**
	 * A post type added through the filter gets both byline meta keys, in REST.
	 */
	public function test_meta_registered_for_filtered_post_type() {
		$this->opt_in();
		Bylines::register_post_meta();

		$meta_keys = get_registered_meta_keys( 'post', self::POST_TYPE );
		$this->assertArrayHasKey( Bylines::META_KEY_ACTIVE, $meta_keys );
		$this->assertArrayHasKey( Bylines::META_KEY_BYLINE, $meta_keys );
		$this->assertNotEmpty( $meta_keys[ Bylines::META_KEY_BYLINE ]['show_in_rest'] );
		$this->assertTrue( registered_meta_key_exists( 'post', Bylines::META_KEY_BYLINE, 'post' ) );
	}

	/**
	 * The byline panel loads in the block editor of a post type added through the filter.
	 */
	public function test_editor_panel_loads_for_filtered_post_type() {
		$this->opt_in();
		$this->open_block_editor( self::POST_TYPE );
		Bylines::enqueue_block_editor_assets();
		$this->assertTrue( wp_script_is( 'newspack-bylines', 'enqueued' ) );
	}

	/**
	 * The byline panel stays out of post types that did not opt in.
	 */
	public function test_editor_panel_skips_other_post_types() {
		$this->open_block_editor( self::POST_TYPE );
		Bylines::enqueue_block_editor_assets();
		$this->assertFalse( wp_script_is( 'newspack-bylines', 'enqueued' ) );
	}

	/**
	 * The byline panel still loads for posts.
	 */
	public function test_editor_panel_loads_for_posts() {
		$this->open_block_editor( 'post' );
		Bylines::enqueue_block_editor_assets();
		$this->assertTrue( wp_script_is( 'newspack-bylines', 'enqueued' ) );
	}

	/**
	 * Saving the byline meta requires editing that post, not just the generic capability.
	 */
	public function test_auth_callback_checks_the_post() {
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$other_id  = self::factory()->user->create( [ 'role' => 'author' ] );
		$post_id   = self::factory()->post->create( [ 'post_author' => $author_id ] );

		$this->assertTrue( Bylines::auth_callback( false, Bylines::META_KEY_BYLINE, $post_id, $author_id ) );
		$this->assertFalse( Bylines::auth_callback( false, Bylines::META_KEY_BYLINE, $post_id, $other_id ) );
		$this->assertFalse( Bylines::auth_callback( false, Bylines::META_KEY_BYLINE, $post_id, self::factory()->user->create( [ 'role' => 'subscriber' ] ) ) );
	}
}
