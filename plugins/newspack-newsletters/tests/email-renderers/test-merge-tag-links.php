<?php
/**
 * Class Merge Tag Links Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Renderer_Controller;

/**
 * Tests for links to a provider's merge tag, such as an unsubscribe link.
 */
class Test_Merge_Tag_Links extends WP_UnitTestCase {
	/**
	 * Set up the renderer.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
	}

	/**
	 * Restore the default provider.
	 */
	public function tear_down() {
		\Newspack_Newsletters::set_service_provider( 'manual' );
		parent::tear_down();
	}

	/**
	 * Render a newsletter with a button and a text link to the same address.
	 *
	 * @param string $url Link address.
	 * @return string[] The rendered addresses, keyed by link type.
	 */
	private function render_links( $url ) {
		$post = self::factory()->post->create_and_get(
			[
				'post_type'    => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:paragraph --><p><a href="' . $url . '">TEXT</a></p><!-- /wp:paragraph --><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . $url . '">BUTTON</a></div><!-- /wp:button --></div><!-- /wp:buttons -->',
			]
		);
		$html  = Renderer_Controller::render_wc( $post );
		$links = [];
		foreach ( [ 'TEXT', 'BUTTON' ] as $label ) {
			preg_match( '#<a\b[^>]*href="([^"]*)"[^>]*>(?:(?!</a>).)*' . $label . '#s', $html, $match );
			$links[ $label ] = $match[1] ?? null;
		}
		return $links;
	}

	/**
	 * Merge tags used as a link address, in each supported provider's syntax.
	 *
	 * @return array[]
	 */
	public function merge_tags() {
		return [
			'Mailchimp'                 => [ '*|UNSUB|*' ],
			'Mailchimp with underscore' => [ '*|UPDATE_PROFILE|*' ],
			'Mailchimp with hyphen'     => [ '*|HUB-MEMBER|*' ],
			'ActiveCampaign'            => [ '%UNSUBSCRIBELINK%' ],
			'ActiveCampaign with dash'  => [ '%WEBCOPY-NOSOCIAL%' ],
			'Campaign Monitor'          => [ '[unsubscribe]' ],
			'Constant Contact'          => [ '[[viewAsWebpage]]' ],
		];
	}

	/**
	 * The provider replaces a merge tag at send only if it is written exactly as the
	 * publisher entered it.
	 *
	 * @dataProvider merge_tags
	 *
	 * @param string $tag Merge tag.
	 */
	public function test_merge_tag_link_is_unchanged( $tag ) {
		$this->assertSame(
			[
				'TEXT'   => $tag,
				'BUTTON' => $tag,
			],
			$this->render_links( $tag )
		);
	}

	/**
	 * A Mailchimp tag with a colon is unchanged in a text link. In a button, WordPress
	 * reads the part before the colon as a link type and drops the address.
	 */
	public function test_merge_tag_with_colon_is_unchanged_in_a_text_link() {
		kses_remove_filters();
		$this->assertSame( '*|LIST:URL|*', $this->render_links( '*|LIST:URL|*' )['TEXT'] );
	}

	/**
	 * A merge tag inside a longer address stays readable to the provider. The Mailchimp
	 * integration skips the UTM parameters for these, because adding them encodes the tag.
	 */
	public function test_merge_tag_inside_an_address_is_unchanged() {
		\Newspack_Newsletters::set_service_provider( 'mailchimp' );
		foreach ( $this->render_links( 'https://example.com/?e=*|EMAIL|*' ) as $label => $url ) {
			$this->assertStringContainsString( '?e=*|EMAIL|*', $url, $label );
		}
	}

	/**
	 * Ordinary addresses whose encoding resembles a merge tag.
	 *
	 * @return array[]
	 */
	public function ordinary_addresses() {
		return [
			'encoded pipe and brackets'  => [ 'https://example.com/a%7Cb/%5Bc%5D/', 'https://example.com/a%7Cb/%5Bc%5D/' ],
			'domain in another alphabet' => [ 'http://école.example/a', 'http://%C3%A9cole.example/a' ],
		];
	}

	/**
	 * Ordinary addresses keep their scheme and their encoding.
	 *
	 * @dataProvider ordinary_addresses
	 *
	 * @param string $address  Link address.
	 * @param string $expected Start of the rendered address.
	 */
	public function test_ordinary_address_is_not_read_as_a_merge_tag( $address, $expected ) {
		foreach ( $this->render_links( $address ) as $label => $url ) {
			$this->assertStringStartsWith( $expected, $url, $label );
		}
	}
}
