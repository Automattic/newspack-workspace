<?php
/**
 * Test Avatar Block functionality.
 *
 * @package Newspack\Tests
 * @covers \Newspack\Blocks\Avatar\Avatar_Block
 */

namespace Newspack\Tests\Unit\Bylines;

use Newspack\Bylines;
use Newspack\Blocks\Avatar\Avatar_Block;
use Newspack\Author_Rest_Fields;

/**
 * Test class for the Avatar Block.
 *
 * @group byline-block
 */
class Test_Avatar_Block extends \WP_UnitTestCase {

	/**
	 * Test post ID.
	 *
	 * @var int
	 */
	protected static $post_id;

	/**
	 * Test author ID.
	 *
	 * @var int
	 */
	protected static $author_id;

	/**
	 * Create shared fixtures once for the entire suite.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$author_id = wp_insert_user(
			[
				'user_login'   => 'avatartestauthor',
				'user_email'   => 'avatartestauthor@example.com',
				'display_name' => 'Avatar Test Author',
				'user_pass'    => 'password',
				'role'         => 'author',
			]
		);

		self::$post_id = wp_insert_post(
			[
				'post_author' => self::$author_id,
				'post_status' => 'publish',
				'post_title'  => 'Avatar Test Post',
			]
		);
	}

	/**
	 * Set up test environment.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once NEWSPACK_ABSPATH . 'src/blocks/avatar/class-avatar-block.php';

		Bylines::register_post_meta();

		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'newspack/avatar' ) ) {
			Avatar_Block::register_block();
		}
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		delete_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE );
		delete_post_meta( self::$post_id, Bylines::META_KEY_BYLINE );

		if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'newspack/avatar' ) ) {
			unregister_block_type( 'newspack/avatar' );
		}

		parent::tear_down();
	}

	/**
	 * Helper method to render block with proper WordPress context.
	 *
	 * @param array $attributes Block attributes.
	 * @param int   $post_id    Post ID for context.
	 * @return string Rendered HTML.
	 */
	private function render_avatar_block( $attributes = [], $post_id = null ) {
		if ( null === $post_id ) {
			$post_id = self::$post_id;
		}

		\WP_Block_Supports::$block_to_render = [
			'blockName' => 'newspack/avatar',
			'attrs'     => $attributes,
		];

		$block = new \WP_Block(
			[
				'blockName' => 'newspack/avatar',
				'attrs'     => $attributes,
			],
			[ 'postId' => $post_id ]
		);

		$output = Avatar_Block::render_block( $attributes, '', $block );

		\WP_Block_Supports::$block_to_render = null;

		return $output;
	}

	/**
	 * Test render_block returns empty string for invalid post ID.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_empty_for_invalid_post() {
		$block = new \WP_Block(
			[
				'blockName' => 'newspack/avatar',
				'attrs'     => [],
			]
		);

		$output = Avatar_Block::render_block( [], '', $block );

		$this->assertEmpty( $output, 'Should return empty string for missing post ID.' );
	}

	/**
	 * Test render_block shows default author avatar when no custom byline.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_default_author() {
		$output = $this->render_avatar_block();

		$this->assertStringContainsString( 'Avatar Test Author', $output, 'Should contain author name as alt text.' );
		$this->assertStringContainsString( 'wp-block-newspack-avatar__image', $output, 'Should have avatar image class.' );
		$this->assertStringContainsString( '<img', $output, 'Should contain an img tag.' );
	}

	/**
	 * Test render_block shows custom byline author avatar when byline has author shortcodes.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_custom_byline_with_author() {
		update_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE, true );
		update_post_meta(
			self::$post_id,
			Bylines::META_KEY_BYLINE,
			'By [Author id=' . self::$author_id . ']Avatar Test Author[/Author]'
		);

		$output = $this->render_avatar_block();

		$this->assertStringContainsString( 'Avatar Test Author', $output, 'Should show byline author avatar.' );
		$this->assertStringContainsString( '<img', $output, 'Should contain an img tag.' );
	}

	/**
	 * Test render_block returns empty when custom byline is active but has NO author shortcodes.
	 *
	 * This is the key bug: when a custom byline like "By Staff Reporter" is used without
	 * [Author] shortcodes, the avatar block should NOT fall back to the default WP author.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_empty_when_custom_byline_has_no_author_shortcodes() {
		update_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE, true );
		update_post_meta( self::$post_id, Bylines::META_KEY_BYLINE, 'By Staff Reporter' );

		$output = $this->render_avatar_block();

		$this->assertEmpty( $output, 'Should return empty when custom byline has no author shortcodes.' );
	}

	/**
	 * Test render_block returns empty when custom byline is active with text-only content.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_empty_when_custom_byline_text_only() {
		update_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE, true );
		update_post_meta( self::$post_id, Bylines::META_KEY_BYLINE, 'By the Editorial Board' );

		$output = $this->render_avatar_block();

		$this->assertEmpty( $output, 'Should return empty for text-only custom byline with no author shortcodes.' );
	}

	/**
	 * Test render_block falls back to default author when byline is inactive.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_fallback_when_byline_inactive() {
		update_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE, false );
		update_post_meta( self::$post_id, Bylines::META_KEY_BYLINE, 'By Staff Reporter' );

		$output = $this->render_avatar_block();

		$this->assertStringContainsString( 'Avatar Test Author', $output, 'Should fall back to default author when byline is inactive.' );
	}

	/**
	 * Test render_block with linkToAuthorArchive attribute.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_link_to_author_archive() {
		$output = $this->render_avatar_block( [ 'linkToAuthorArchive' => true ] );

		$this->assertStringContainsString( '<a href=', $output, 'Should contain author link.' );
		$this->assertStringContainsString( 'wp-block-newspack-avatar__link', $output, 'Should have link class.' );
	}

	/**
	 * Test render_block without linkToAuthorArchive.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_no_link_to_author_archive() {
		$output = $this->render_avatar_block( [ 'linkToAuthorArchive' => false ] );

		$this->assertStringNotContainsString( '<a href=', $output, 'Should not contain author link.' );
	}

	/**
	 * Test render_block shows only the shortcode author for a mixed byline
	 * (one [Author] shortcode plus plain text).
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_mixed_byline_one_shortcode_and_text() {
		update_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE, true );
		update_post_meta(
			self::$post_id,
			Bylines::META_KEY_BYLINE,
			'By [Author id=' . self::$author_id . ']Avatar Test Author[/Author] and the editorial team'
		);

		$output = $this->render_avatar_block();

		$this->assertStringContainsString( 'Avatar Test Author', $output, 'Should show the shortcode author avatar.' );
		// Only one avatar wrapper should be present.
		$this->assertSame( 1, substr_count( $output, 'newspack-avatar-wrapper' ), 'Should render exactly one avatar.' );
	}

	/**
	 * Test render_block shows multiple avatars when byline has multiple author shortcodes.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_multiple_author_shortcodes() {
		$second_author_id = static::factory()->user->create(
			[
				'user_login'   => 'avatartestauthor2',
				'user_email'   => 'avatartestauthor2@example.com',
				'display_name' => 'Second Author',
				'role'         => 'author',
			]
		);

		update_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE, true );
		update_post_meta(
			self::$post_id,
			Bylines::META_KEY_BYLINE,
			'[Author id=' . self::$author_id . ']Avatar Test Author[/Author] and [Author id=' . $second_author_id . ']Second Author[/Author]'
		);

		$output = $this->render_avatar_block();

		$this->assertStringContainsString( 'Avatar Test Author', $output, 'Should show first author.' );
		$this->assertStringContainsString( 'Second Author', $output, 'Should show second author.' );
		$this->assertSame( 2, substr_count( $output, 'newspack-avatar-wrapper' ), 'Should render two avatars.' );
	}

	/**
	 * Render the avatar block through core's render_block() for two co-authors.
	 *
	 * @param array $attributes Block attributes.
	 * @return string[] The style attribute of each avatar wrapper, in order.
	 */
	private function get_coauthor_avatar_wrapper_styles( array $attributes ): array {
		require_once NEWSPACK_ABSPATH . 'tests/mocks/co-authors-plus-mocks.php';
		$second_author_id               = self::factory()->user->create( [ 'display_name' => 'Second Author' ] );
		$GLOBALS['_test_cap_coauthors'] = [ get_userdata( self::$author_id ), get_userdata( $second_author_id ) ];
		$GLOBALS['post']                = get_post( self::$post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$output = render_block(
			[
				'blockName'    => 'newspack/avatar',
				'attrs'        => $attributes,
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			]
		);

		unset( $GLOBALS['_test_cap_coauthors'], $GLOBALS['post'] );

		$styles    = [];
		$processor = new \WP_HTML_Tag_Processor( $output );
		while ( $processor->next_tag( [ 'class_name' => 'newspack-avatar-wrapper' ] ) ) {
			$styles[] = (string) $processor->get_attribute( 'style' );
		}
		return $styles;
	}

	/**
	 * Class names that render overlapped. Overlapped is the default style, so a block with no style
	 * class, or one saved with the old "Default" style class, overlaps too.
	 *
	 * @return array<string,array{0:array}>
	 */
	public function overlapped_class_names() {
		return [
			'overlapped style'     => [ [ 'className' => 'is-style-overlapped' ] ],
			'no style class'       => [ [] ],
			'legacy default style' => [ [ 'className' => 'is-style-default' ] ],
		];
	}

	/**
	 * The notch mask reaches each overlapped avatar on the front end, where block wrapper styles go
	 * through safecss_filter_attr().
	 *
	 * @dataProvider overlapped_class_names
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 *
	 * @param array $attributes Block attributes.
	 */
	public function test_overlapped_mask_survives_render( array $attributes ) {
		$styles = $this->get_coauthor_avatar_wrapper_styles( $attributes );

		$this->assertCount( 2, $styles, 'Should render both co-author avatars.' );
		foreach ( $styles as $style ) {
			$this->assertStringStartsWith( '--overlap-mask: url(data:image/svg+xml,', $style );
			$this->assertStringContainsString( "<mask id='m'>", rawurldecode( $style ) );
		}
	}

	/**
	 * The notch is the next avatar's shape grown by 2px on every side, placed where the next avatar overlaps.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_overlapped_style_notch_geometry() {
		$styles = $this->get_coauthor_avatar_wrapper_styles(
			[
				'className' => 'is-style-overlapped',
				'size'      => 48,
			]
		);

		$cutout = $this->get_overlap_cutout( $styles[0], '--overlap-mask' );
		$this->assertSame(
			[
				'x'      => '37.6',
				'y'      => '-2',
				'width'  => '52',
				'height' => '52',
				'rx'     => '26',
				'ry'     => '26',
			],
			$cutout
		);
	}

	/**
	 * On RTL sites the notch sits on the left edge, where the next avatar overlaps.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_overlapped_style_rtl_notch_is_mirrored() {
		$styles = $this->get_coauthor_avatar_wrapper_styles(
			[
				'className' => 'is-style-overlapped',
				'size'      => 48,
			]
		);

		$cutout = $this->get_overlap_cutout( $styles[0], '--overlap-mask-rtl' );
		$this->assertSame( '-41.6', $cutout['x'] );
		$this->assertSame( '-2', $cutout['y'] );
		$this->assertSame( '52', $cutout['width'] );
	}

	/**
	 * A radius the block cannot resolve to pixels, such as a preset, gets no notch.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_overlapped_style_preset_radius_has_no_mask() {
		$styles = $this->get_coauthor_avatar_wrapper_styles(
			[
				'className' => 'is-style-overlapped',
				'style'     => [ 'border' => [ 'radius' => 'var:preset|border-radius|medium' ] ],
			]
		);

		$this->assertSame( [ '', '' ], $styles );
	}

	/**
	 * Decode the cutout rectangle of one overlap mask custom property.
	 *
	 * @param string $style    Avatar wrapper style attribute.
	 * @param string $property Custom property name.
	 * @return array<string,string> The cutout rect's x, y, width, height, rx and ry.
	 */
	private function get_overlap_cutout( string $style, string $property ): array {
		$this->assertSame( 1, preg_match( '/' . preg_quote( $property, '/' ) . ': url\(data:image\/svg\+xml,([^)]+)\);/', $style, $matches ), "Missing {$property}." );
		$this->assertSame( 1, preg_match( "/<rect ([^>]*)fill='black'\/>/", rawurldecode( $matches[1] ), $rect ), 'Missing cutout rect.' );
		preg_match_all( "/(\w+)='([^']*)'/", $rect[1], $pairs, PREG_SET_ORDER );
		$cutout = [];
		foreach ( $pairs as $pair ) {
			$cutout[ $pair[1] ] = $pair[2];
		}
		return $cutout;
	}

	/**
	 * Avatars with the Spaced style carry no mask.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_spaced_style_has_no_mask() {
		$styles = $this->get_coauthor_avatar_wrapper_styles( [ 'className' => 'is-style-spaced' ] );

		$this->assertSame( [ '', '' ], $styles );
	}

	/**
	 * Test render_block returns empty when byline references a deleted user.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 */
	public function test_render_block_empty_when_byline_author_deleted() {
		update_post_meta( self::$post_id, Bylines::META_KEY_ACTIVE, true );
		update_post_meta(
			self::$post_id,
			Bylines::META_KEY_BYLINE,
			'[Author id=999999]Deleted User[/Author]'
		);

		$output = $this->render_avatar_block();

		// get_user_by returns false for non-existent IDs, so array_filter removes it.
		$this->assertEmpty( $output, 'Should return empty when byline author no longer exists.' );
	}

	/**
	 * Test get_author_info returns enriched data for a WP author (no CAP).
	 *
	 * @covers \Newspack\Author_Rest_Fields::get_author_info
	 */
	public function test_get_author_info_default_wp_author() {
		$post   = [ 'id' => self::$post_id ];
		$result = Author_Rest_Fields::get_author_info( $post );

		$this->assertIsArray( $result, 'Should return an array.' );
		$this->assertCount( 1, $result, 'Should return exactly one author.' );

		$author = $result[0];
		$this->assertSame( self::$author_id, $author['id'], 'Author ID should match.' );
		$this->assertSame( 'Avatar Test Author', $author['display_name'], 'Display name should match.' );
		$this->assertArrayHasKey( 'author_link', $author, 'Should have author_link.' );
		$this->assertArrayHasKey( 'user_nicename', $author, 'Should have user_nicename.' );
		$this->assertFalse( $author['is_guest'], 'WP users should not be guests.' );
		$this->assertArrayHasKey( 'avatar_urls', $author, 'Should have avatar_urls.' );
		$this->assertIsArray( $author['avatar_urls'], 'avatar_urls should be an array.' );
	}

	/**
	 * Test get_author_info returns empty array for non-existent author.
	 *
	 * @covers \Newspack\Author_Rest_Fields::get_author_info
	 */
	public function test_get_author_info_non_existent_author() {
		$post_id = wp_insert_post(
			[
				'post_author' => 999999,
				'post_status' => 'publish',
				'post_title'  => 'Orphaned Post',
			]
		);

		$result = Author_Rest_Fields::get_author_info( [ 'id' => $post_id ] );

		$this->assertSame( [], $result, 'Should return empty array for non-existent author.' );

		wp_delete_post( $post_id, true );
	}

	/**
	 * A guest author whose post ID matches a reader's user ID never shows the
	 * reader's uploaded profile photo, in the block or the REST author data.
	 *
	 * @covers \Newspack\Blocks\Avatar\Avatar_Block::render_block
	 * @covers \Newspack\Author_Rest_Fields::get_author_info
	 */
	public function test_guest_author_never_shows_colliding_reader_photo() {
		require_once NEWSPACK_ABSPATH . 'tests/mocks/co-authors-plus-mocks.php';
		update_option( 'show_avatars', 1 );
		\Newspack\Reader_Activation::update_setting( \Newspack\My_Account_Avatar::SETTING, true );
		$original_theme = get_stylesheet();
		switch_theme( 'twentytwentyfive' );
		$reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$image     = imagecreatetruecolor( 200, 200 );
		$path      = wp_tempnam( 'avatar-block-test' );
		wp_set_current_user( $reader_id );
		imagejpeg( $image, $path );
		$this->assertTrue( \Newspack\My_Account_Avatar::set_avatar( $reader_id, $path, 'reader.jpg' ) );
		$photo = pathinfo( get_attached_file( \Newspack\My_Account_Avatar::get_attachment_id( $reader_id ) ), PATHINFO_FILENAME );
		$this->assertStringContainsString( $photo, get_avatar_url( $reader_id ) );

		$guest = (object) [
			'ID'            => $reader_id,
			'type'          => 'guest-author',
			'display_name'  => 'Guest Author',
			'user_nicename' => 'guest-author',
		];
		$GLOBALS['_test_cap_coauthors'] = [ $guest ];

		$standalone = $this->render_avatar_block();
		$rest       = Author_Rest_Fields::get_author_info( [ 'id' => self::$post_id ] );

		$block  = new \WP_Block(
			[
				'blockName' => 'newspack/avatar',
				'attrs'     => [],
			],
			[
				'newspack-blocks/author' => [
					'id'       => $reader_id,
					'name'     => 'Guest Author',
					'is_guest' => true,
				],
			]
		);
		$nested = Avatar_Block::render_block( [], '', $block );

		unset( $GLOBALS['_test_cap_coauthors'] );
		\Newspack\My_Account_Avatar::remove_avatar( $reader_id );
		switch_theme( $original_theme );
		wp_delete_file( $path );

		$this->assertStringNotContainsString( $photo, $standalone );
		$this->assertStringNotContainsString( $photo, $nested );
		$this->assertTrue( $rest[0]['is_guest'] );
		foreach ( $rest[0]['avatar_urls'] as $url ) {
			$this->assertStringNotContainsString( $photo, $url );
		}
	}
}
