<?php
/**
 * Tests the sponsor byline the Byline and Avatar blocks show on sponsored posts.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Tests\Unit\Bylines;

use Newspack\Blocks\Avatar\Avatar_Block;
use Newspack\Blocks\Byline\Byline_Block;
use Newspack\Blocks\Byline\Sponsor_Byline;
use Newspack_Sponsors\Sponsors_Mock;

require_once __DIR__ . '/../../mocks/newspack-sponsors-mocks.php';

/**
 * Sponsor byline tests.
 *
 * @group byline-block
 */
class Test_Byline_Block_Sponsors extends \WP_UnitTestCase {

	/**
	 * Sponsored post ID.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Set up a post by a named author.
	 */
	public function set_up(): void {
		parent::set_up();
		Sponsors_Mock::reset();
		$author_id     = self::factory()->user->create(
			[
				'display_name' => 'Jane Writer',
				'role'         => 'author',
			]
		);
		$this->post_id = self::factory()->post->create(
			[
				'post_author' => $author_id,
				'post_status' => 'publish',
			]
		);
		$registry      = \WP_Block_Type_Registry::get_instance();
		if ( ! $registry->is_registered( 'newspack/byline' ) ) {
			Byline_Block::register_block();
		}
		if ( ! $registry->is_registered( 'newspack/avatar' ) ) {
			Avatar_Block::register_block();
		}
	}

	/**
	 * Reset the stub.
	 */
	public function tear_down(): void {
		Sponsors_Mock::reset();
		parent::tear_down();
	}

	/**
	 * A native sponsor as newspack-sponsors returns it.
	 *
	 * @param array $overrides Fields to override.
	 * @return array
	 */
	private static function sponsor( array $overrides = [] ) {
		return array_merge(
			[
				'sponsor_id'             => 901,
				'sponsor_name'           => 'Example Bank',
				'sponsor_url'            => 'https://bank.example.test',
				'sponsor_byline'         => 'Sponsored by',
				'sponsor_logo'           => [
					'src'        => 'https://bank.example.test/logo.png',
					'img_width'  => 80,
					'img_height' => 40,
				],
				'sponsor_flag'           => 'Sponsored',
				'sponsor_scope'          => 'native',
				'sponsor_byline_display' => 'sponsor',
			],
			$overrides
		);
	}

	/**
	 * Render a block for the test post.
	 *
	 * @param string $name       Block name.
	 * @param array  $attributes Block attributes.
	 * @return string
	 */
	private function render( $name, array $attributes ) {
		$block = new \WP_Block(
			[
				'blockName'    => $name,
				'attrs'        => $attributes,
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			],
			[ 'postId' => $this->post_id ]
		);
		return $block->render();
	}

	/**
	 * Render the byline block for the test post.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	private function render_byline( array $attributes = [ 'showSponsors' => true ] ) {
		return $this->render( 'newspack/byline', $attributes );
	}

	/**
	 * A sponsor that replaces the author gets the sponsor byline and logo, and no author.
	 */
	public function test_sponsor_replaces_author_byline() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor() ];

		$html = $this->render_byline();

		$this->assertStringContainsString( '<span class="byline sponsor-byline">Sponsored by <span class="author"><a target="_blank" rel="sponsored nofollow" href="https://bank.example.test">Example Bank</a></span></span>', $html );
		$this->assertStringContainsString( '<span class="sponsor-logos"><a href="https://bank.example.test" target="_blank" rel="sponsored nofollow"><img src="https://bank.example.test/logo.png" alt="Example Bank" width="80" height="40"></a></span>', $html );
		$this->assertStringNotContainsString( 'plus-author', $html );
		$this->assertStringNotContainsString( 'Jane Writer', $html );
	}

	/**
	 * A sponsor set to show authors too keeps the author byline after its own.
	 */
	public function test_sponsor_with_authors_keeps_author_byline() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor( [ 'sponsor_byline_display' => 'author' ] ) ];

		$html = $this->render_byline();

		$this->assertStringContainsString( 'class="entry-sponsors plus-author"', $html );
		$this->assertStringContainsString( 'Jane Writer', $html );
		$this->assertLessThan( strpos( $html, 'Jane Writer' ), strpos( $html, 'Example Bank' ) );
	}

	/**
	 * A sponsor set to show authors still shows when the post has no author to show.
	 */
	public function test_sponsor_with_authors_shows_without_an_author() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor( [ 'sponsor_byline_display' => 'author' ] ) ];
		wp_update_post(
			[
				'ID'          => $this->post_id,
				'post_author' => 0,
			]
		);

		$this->assertStringContainsString( 'Example Bank', $this->render_byline() );
	}

	/**
	 * The post's own byline setting overrides its sponsors' setting, both ways.
	 */
	public function test_post_byline_display_overrides_sponsor_setting() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor() ];
		update_post_meta( $this->post_id, 'newspack_sponsor_native_byline_display', 'author' );
		$this->assertStringContainsString( 'Jane Writer', $this->render_byline() );

		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor( [ 'sponsor_byline_display' => 'author' ] ) ];
		update_post_meta( $this->post_id, 'newspack_sponsor_native_byline_display', 'sponsor' );
		$this->assertStringNotContainsString( 'Jane Writer', $this->render_byline() );
	}

	/**
	 * Several sponsors are listed with "," and "and", each with its own prefix-less link.
	 */
	public function test_sponsor_names_are_joined_like_v1() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [
			self::sponsor(),
			self::sponsor(
				[
					'sponsor_id'   => 902,
					'sponsor_name' => 'Example Cafe',
					'sponsor_url'  => '',
					'sponsor_logo' => [],
				]
			),
			self::sponsor(
				[
					'sponsor_id'   => 903,
					'sponsor_name' => 'Example Gym',
					'sponsor_url'  => '',
					'sponsor_logo' => [],
				]
			),
		];

		$html = $this->render_byline();

		$this->assertStringContainsString( 'Example Bank</a></span>, <span class="author">Example Cafe</span> and <span class="author">Example Gym</span></span>', $html );
		$this->assertSame( 1, substr_count( $html, '<img ' ) );
	}

	/**
	 * Underwriters are not native sponsors and leave the author byline alone.
	 */
	public function test_underwritten_sponsor_keeps_author_byline() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor( [ 'sponsor_scope' => 'underwritten' ] ) ];

		$html = $this->render_byline();

		$this->assertSame( 'native', Sponsors_Mock::$last_scope );
		$this->assertStringContainsString( 'Jane Writer', $html );
		$this->assertStringNotContainsString( 'sponsor', $html );
	}

	/**
	 * A post set to show as native sponsored shows every sponsor; one set to
	 * underwritten shows none.
	 */
	public function test_post_scope_override() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor( [ 'sponsor_scope' => 'underwritten' ] ) ];
		update_post_meta( $this->post_id, 'newspack_sponsor_sponsorship_scope', 'native' );
		$this->assertStringContainsString( 'sponsor-byline', $this->render_byline() );

		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor() ];
		update_post_meta( $this->post_id, 'newspack_sponsor_sponsorship_scope', 'underwritten' );
		$this->assertStringNotContainsString( 'sponsor-byline', $this->render_byline() );
	}

	/**
	 * Without the attribute the block keeps its author byline, so existing
	 * single-post templates do not change.
	 */
	public function test_sponsor_byline_is_opt_in() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor() ];

		$html = $this->render_byline( [] );

		$this->assertStringContainsString( 'Jane Writer', $html );
		$this->assertStringNotContainsString( 'sponsor', $html );
	}

	/**
	 * An unsponsored post keeps the author byline.
	 */
	public function test_unsponsored_post_keeps_author_byline() {
		$html = $this->render_byline();

		$this->assertStringContainsString( 'Jane Writer', $html );
		$this->assertStringNotContainsString( 'sponsor', $html );
	}

	/**
	 * The avatar steps aside when the sponsor replaces the author, and only then.
	 */
	public function test_avatar_hides_when_sponsor_replaces_author() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor() ];
		$this->assertSame( '', $this->render( 'newspack/avatar', [ 'hideOnSponsoredPosts' => true ] ) );
		$this->assertStringContainsString( '<img', $this->render( 'newspack/avatar', [] ) );

		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor( [ 'sponsor_byline_display' => 'author' ] ) ];
		$this->assertStringContainsString( '<img', $this->render( 'newspack/avatar', [ 'hideOnSponsoredPosts' => true ] ) );
	}

	/**
	 * The REST field the editor previews from carries what the front end renders.
	 */
	public function test_rest_data_describes_sponsor_byline() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor() ];

		$this->assertSame(
			[
				'show_authors' => false,
				'sponsors'     => [
					[
						'name'   => 'Example Bank',
						'url'    => 'https://bank.example.test',
						'byline' => 'Sponsored by',
						'logo'   => [
							'src'    => 'https://bank.example.test/logo.png',
							'width'  => 80,
							'height' => 40,
						],
					],
				],
			],
			Sponsor_Byline::get_rest_data( [ 'id' => $this->post_id ] )
		);
		$this->assertNull( Sponsor_Byline::get_rest_data( [ 'id' => self::factory()->post->create() ] ) );
	}

	/**
	 * Only the editor reads the field, so public responses leave it out and
	 * don't look up sponsors for every post they list.
	 */
	public function test_rest_field_is_only_in_edit_context() {
		Sponsors_Mock::$sponsors[ $this->post_id ] = [ self::sponsor() ];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		do_action( 'rest_api_init', rest_get_server() );
		$read = function ( $context ) {
			$request = new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->post_id );
			$request->set_param( 'context', $context );
			return rest_get_server()->response_to_data( rest_do_request( $request ), false );
		};

		$this->assertArrayNotHasKey( Sponsor_Byline::REST_FIELD, $read( 'view' ) );
		$this->assertSame( 'Example Bank', $read( 'edit' )[ Sponsor_Byline::REST_FIELD ]['sponsors'][0]['name'] );
	}
}
