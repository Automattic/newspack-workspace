<?php
/**
 * Tests how newsletter blocks render on the web page.
 *
 * @package Newspack_Newsletters
 */

/**
 * Test newsletter blocks on the public page.
 */
class Newspack_Newsletters_Test_Public_Newsletter_Blocks extends WP_UnitTestCase {

	/**
	 * Render a Posts Inserter block holding the given blocks.
	 *
	 * @param array $children Inserted blocks.
	 * @return string
	 */
	private function render_posts_inserter( $children ) {
		return render_block(
			[
				'blockName'    => 'newspack-newsletters/posts-inserter',
				'attrs'        => [ 'innerBlocksToInsert' => $children ],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			]
		);
	}

	/**
	 * Posts with the image at the side are columns, which need WordPress's layout classes to sit side by side.
	 */
	public function test_posts_inserter_columns_get_layout_classes() {
		$html = $this->render_posts_inserter(
			[
				[
					'blockName' => 'core/columns',
					'attrs'     => [ 'isStackedOnMobile' => true ],
					'innerHTML' => '<div class="wp-block-columns"><!-- wp:column {"width":"50%"} --><div class="wp-block-column" style="flex-basis:50%"><!-- wp:paragraph --><p>Story</p><!-- /wp:paragraph --></div><!-- /wp:column --></div>',
				],
			]
		);
		$this->assertMatchesRegularExpression( '/class="wp-block-columns[^"]*is-layout-flex/', $html );
		$this->assertStringContainsString( 'flex-basis:50%', $html );
		$this->assertStringContainsString( 'Story', $html );
		$this->assertStringNotContainsString( '<!-- wp:', $html );
	}

	/**
	 * Rendering the posts as blocks doesn't bypass the KSES filter.
	 */
	public function test_posts_inserter_strips_unsafe_markup() {
		$html = $this->render_posts_inserter(
			[
				[
					'blockName' => 'core/paragraph',
					'attrs'     => [],
					'innerHTML' => '<p onclick="x()">Safe<script>x()</script></p>',
				],
			]
		);
		$this->assertStringContainsString( 'Safe', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'onclick', $html );
	}

	/**
	 * The page leaves the space between social icons to the block.
	 */
	public function test_public_page_does_not_override_social_icon_gap() {
		$post_id = self::factory()->post->create( [ 'post_type' => Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT ] );
		$this->go_to( get_permalink( $post_id ) );
		ob_start();
		Newspack_Newsletters::public_newsletter_custom_style();
		$css = ob_get_clean();
		$this->assertStringContainsString( 'is-style-circle-black', $css );
		$this->assertStringNotContainsString( 'gap:', $css );
	}
}
