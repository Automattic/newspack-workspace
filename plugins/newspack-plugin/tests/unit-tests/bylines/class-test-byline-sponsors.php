<?php
/**
 * Sponsors in the Byline and Avatar blocks.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Tests\Unit\Bylines;

use Newspack\Blocks\Avatar\Avatar_Block;
use Newspack\Blocks\Byline\Byline_Block;
use Newspack\Blocks\Byline\Byline_Sponsors;

/**
 * The Byline and Avatar blocks on sponsored posts.
 *
 * @group byline-block
 */
class Test_Byline_Sponsors extends \WP_UnitTestCase {
	/**
	 * Post ID.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Sponsors the `newspack_byline_sponsors` filter gives, as Newspack Sponsors would.
	 *
	 * @var array|null
	 */
	private $sponsors = null;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$author_id     = self::factory()->user->create(
			[
				'display_name' => 'Jane Reporter',
				'role'         => 'author',
			]
		);
		$this->post_id = self::factory()->post->create( [ 'post_author' => $author_id ] );
		add_filter( Byline_Sponsors::FILTER, [ $this, 'give_sponsors' ] );
		$registry = \WP_Block_Type_Registry::get_instance();
		if ( ! $registry->is_registered( 'newspack/byline' ) ) {
			Byline_Block::register_block();
		}
		if ( ! $registry->is_registered( 'newspack/avatar' ) ) {
			Avatar_Block::register_block();
		}
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_filter( Byline_Sponsors::FILTER, [ $this, 'give_sponsors' ] );
		foreach ( [ 'newspack/byline', 'newspack/avatar' ] as $name ) {
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		parent::tear_down();
	}

	/**
	 * Filter callback.
	 *
	 * @param array|null $value Value.
	 * @return array|null
	 */
	public function give_sponsors( $value ) {
		return $this->sponsors ?? $value;
	}

	/**
	 * Sponsor fixture.
	 *
	 * @param string $name Sponsor name.
	 * @param bool   $logo Whether the sponsor has a logo.
	 * @return array
	 */
	private static function sponsor( string $name, bool $logo = true ): array {
		$slug = strtolower( $name );
		return [
			'name'   => $name,
			'url'    => "https://example.com/$slug",
			'byline' => 'Sponsored by',
			'logo'   => $logo ? [
				'src'    => "https://example.com/$slug.png",
				'width'  => 120,
				'height' => 40,
			] : null,
		];
	}

	/**
	 * Render a block for the post.
	 *
	 * @param string $name  Block name.
	 * @param array  $attrs Block attributes.
	 * @return string
	 */
	private function render( string $name, array $attrs = [] ): string {
		\WP_Block_Supports::$block_to_render = [
			'blockName' => $name,
			'attrs'     => $attrs,
		];
		$block  = new \WP_Block(
			[
				'blockName' => $name,
				'attrs'     => $attrs,
			],
			[ 'postId' => $this->post_id ]
		);
		$output = 'newspack/byline' === $name ? Byline_Block::render_block( $attrs, '', $block ) : Avatar_Block::render_block( $attrs, '', $block );
		\WP_Block_Supports::$block_to_render = null;
		return $output;
	}

	/**
	 * Without sponsors, as without Newspack Sponsors, the byline and avatar are the author's.
	 */
	public function test_unsponsored_post_shows_the_author() {
		$byline = $this->render( 'newspack/byline' );

		$this->assertStringContainsString( 'Jane Reporter', $byline );
		$this->assertStringNotContainsString( 'sponsor', $byline );
		$this->assertStringContainsString( 'alt="Jane Reporter"', $this->render( 'newspack/avatar' ) );
	}

	/**
	 * A sponsor that replaces the authors: "Sponsored by" alone, and the sponsor's logo in the avatar's place.
	 */
	public function test_sponsor_replacing_authors() {
		$this->sponsors = [
			'show_authors' => false,
			'sponsors'     => [ self::sponsor( 'Acme' ) ],
		];
		$byline         = $this->render( 'newspack/byline' );
		$avatar         = $this->render( 'newspack/avatar', [ 'linkToAuthorArchive' => true ] );

		$this->assertStringNotContainsString( 'Jane Reporter', $byline );
		$this->assertStringContainsString( '<span class="byline sponsor-byline">Sponsored by <span class="author"><a href="https://example.com/acme" target="_blank" rel="sponsored nofollow">Acme</a></span></span>', $byline );
		$this->assertStringNotContainsString( 'byline-separator', $byline );

		$this->assertStringNotContainsString( 'Jane Reporter', $avatar );
		$this->assertStringContainsString( 'src="https://example.com/acme.png"', $avatar );
		$this->assertStringContainsString( 'alt="Acme"', $avatar );
		$this->assertStringContainsString( 'is-sponsor-logo', $avatar );
		$this->assertStringContainsString( '<a href="https://example.com/acme" class="wp-block-newspack-avatar__link" target="_blank" rel="sponsored nofollow">', $avatar );
	}

	/**
	 * A sponsor's logo follows the block's link setting, as an author's avatar does.
	 */
	public function test_sponsor_logo_unlinked_when_avatar_links_are_off() {
		$this->sponsors = [
			'show_authors' => false,
			'sponsors'     => [ self::sponsor( 'Acme' ) ],
		];
		$avatar         = $this->render( 'newspack/avatar', [ 'linkToAuthorArchive' => false ] );

		$this->assertStringContainsString( 'src="https://example.com/acme.png"', $avatar );
		$this->assertStringNotContainsString( '<a ', $avatar );
	}

	/**
	 * A sponsor without a logo that replaces the authors leaves no avatar.
	 */
	public function test_sponsor_without_logo_hides_the_avatar() {
		$this->sponsors = [
			'show_authors' => false,
			'sponsors'     => [ self::sponsor( 'Acme', false ) ],
		];
		$this->assertSame( '', $this->render( 'newspack/avatar' ) );
	}

	/**
	 * A sponsor alongside the authors: the author byline, then the sponsors, and the author's avatar.
	 */
	public function test_sponsor_alongside_authors() {
		$this->sponsors = [
			'show_authors' => true,
			'sponsors'     => [ self::sponsor( 'Acme' ), self::sponsor( 'Globex' ) ],
		];
		$byline         = $this->render( 'newspack/byline' );

		$this->assertSame( 'By Jane Reporter · Sponsored by Acme and Globex', wp_strip_all_tags( $byline ) );
		$this->assertStringContainsString( '</span> <span class="byline-separator" aria-hidden="true">·</span> <span class="byline sponsor-byline">', $byline );
		$this->assertStringContainsString( 'alt="Jane Reporter"', $this->render( 'newspack/avatar' ) );
	}

	/**
	 * The REST field carries the sponsors to the editor, and null without them.
	 */
	public function test_rest_field() {
		do_action( 'rest_api_init' );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->post_id );

		$this->assertNull( rest_do_request( $request )->get_data()[ Byline_Sponsors::REST_FIELD ] );

		$this->sponsors = [
			'show_authors' => false,
			'sponsors'     => [ self::sponsor( 'Acme' ) ],
		];
		$field          = rest_do_request( $request )->get_data()[ Byline_Sponsors::REST_FIELD ];
		$this->assertFalse( $field['show_authors'] );
		$this->assertSame( 'Acme', $field['sponsors'][0]['name'] );
	}

	/**
	 * Without a plugin hooking the filter, the REST field is left out.
	 */
	public function test_rest_field_left_out_without_a_sponsors_filter() {
		global $wp_rest_additional_fields;
		remove_filter( Byline_Sponsors::FILTER, [ $this, 'give_sponsors' ] );
		unset( $wp_rest_additional_fields['post'][ Byline_Sponsors::REST_FIELD ] );

		Byline_Sponsors::register_rest_field();

		$this->assertArrayNotHasKey( Byline_Sponsors::REST_FIELD, $wp_rest_additional_fields['post'] ?? [] );
	}

	/**
	 * Attachments have authors but never sponsors, so they get no REST field.
	 */
	public function test_rest_field_left_off_attachments() {
		global $wp_rest_additional_fields;
		unset( $wp_rest_additional_fields['attachment'][ Byline_Sponsors::REST_FIELD ] );

		Byline_Sponsors::register_rest_field();

		$this->assertArrayHasKey( Byline_Sponsors::REST_FIELD, $wp_rest_additional_fields['post'] );
		$this->assertArrayNotHasKey( Byline_Sponsors::REST_FIELD, $wp_rest_additional_fields['attachment'] ?? [] );
	}

	/**
	 * A sponsor whose name, URL or label isn't text is left out rather than
	 * shown as "Array".
	 */
	public function test_sponsor_with_non_text_fields_is_left_out() {
		$this->sponsors = [
			'show_authors' => false,
			'sponsors'     => [
				array_merge( self::sponsor( 'Acme' ), [ 'name' => [ 'Acme' ] ] ),
				array_merge( self::sponsor( 'Globex' ), [ 'url' => [ 'https://example.com' ] ] ),
				array_merge( self::sponsor( 'Initech' ), [ 'byline' => (object) [] ] ),
				self::sponsor( 'Hooli' ),
			],
		];

		$data = Byline_Sponsors::get( $this->post_id );

		$this->assertSame( [ 'Hooli' ], array_column( $data['sponsors'], 'name' ) );
	}
}
