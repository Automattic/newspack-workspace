<?php
/**
 * Tests for the Comments Panel Content block.
 *
 * @package Newspack\Tests
 * @covers \Newspack\Blocks\Comments_Panel\Comments_Panel_Content_Block
 */

use Newspack\Blocks\Comments_Panel\Comments_Panel_Content_Block;

/**
 * Test class for the Comments Panel Content block.
 *
 * @group comments-panel-block
 */
class Newspack_Test_Comments_Panel_Content_Block extends WP_UnitTestCase {

	const BLOCK_NAME = 'newspack/comments-panel-content';

	/**
	 * Setup.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once NEWSPACK_ABSPATH . 'src/blocks/comments-panel/content/class-comments-panel-content-block.php';

		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK_NAME ) ) {
			Comments_Panel_Content_Block::register_block();
		}

		// The one-per-request guard is a private static that persists across tests
		// in the same process; reset it so each test starts with a fresh panel.
		$this->reset_rendered_guard();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$this->reset_rendered_guard();
		$GLOBALS['wp_scripts'] = null;
		unset( $GLOBALS['post'] );

		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK_NAME ) ) {
			unregister_block_type( self::BLOCK_NAME );
		}

		parent::tear_down();
	}

	/**
	 * Reset the private static $rendered guard to false.
	 */
	private function reset_rendered_guard(): void {
		$property = ( new ReflectionClass( Comments_Panel_Content_Block::class ) )->getProperty( 'rendered' );
		$property->setAccessible( true );
		$property->setValue( null, false );
	}

	/**
	 * Render the content block with the given attributes and inner content.
	 *
	 * Renders through WP_Block so get_block_wrapper_attributes() has the active
	 * block-render context it depends on.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $content    Inner blocks HTML.
	 * @return string Rendered HTML.
	 */
	private function render( array $attributes = [], string $content = '' ): string {
		$parsed_block = [
			'blockName'    => self::BLOCK_NAME,
			'attrs'        => $attributes,
			'innerBlocks'  => [],
			'innerHTML'    => $content,
			'innerContent' => '' === $content ? [] : [ $content ],
		];

		return ( new WP_Block( $parsed_block ) )->render();
	}

	/**
	 * The panel renders with dialog semantics and the expected ARIA attributes.
	 */
	public function test_renders_dialog_aria_attributes() {
		$output = $this->render();

		$this->assertStringContainsString( 'id="newspack-comments-panel"', $output );
		$this->assertStringContainsString( 'role="dialog"', $output );
		$this->assertStringContainsString( 'aria-modal="true"', $output );
		$this->assertStringContainsString( 'aria-hidden="true"', $output );
		$this->assertStringContainsString( 'aria-label="Comments"', $output );
		$this->assertStringContainsString( 'inert="true"', $output );
	}

	/**
	 * The panel wrapper carries the expected layout/position classes and a close button.
	 */
	public function test_renders_panel_classes_and_close_button() {
		$output = $this->render();

		$this->assertStringContainsString( 'comments-panel__panel', $output );
		$this->assertStringContainsString( 'is-layout-constrained', $output );
		$this->assertStringContainsString( 'comments-panel__panel--right', $output );
		$this->assertStringContainsString( 'comments-panel__close', $output );
	}

	/**
	 * The overlay color attribute is reflected in the data-overlay-color attribute.
	 */
	public function test_overlay_color_attribute() {
		$this->assertStringContainsString( 'data-overlay-color="#123456"', $this->render( [ 'overlayColor' => '#123456' ] ) );
	}

	/**
	 * With no overlay color set, data-overlay-color is rendered empty.
	 */
	public function test_overlay_color_defaults_to_empty() {
		$this->assertStringContainsString( 'data-overlay-color=""', $this->render() );
	}

	/**
	 * The translatable rate-limit message is passed to the view script.
	 */
	public function test_rate_limit_message_attribute() {
		$this->assertStringContainsString( 'data-rate-limit-message="You are posting comments too quickly.', $this->render() );
	}

	/**
	 * Inner blocks content is output inside the panel content wrapper.
	 */
	public function test_inner_content_is_rendered() {
		$output = $this->render( [], '<p class="test-comment">Hello</p>' );

		$this->assertStringContainsString( 'comments-panel__content', $output );
		$this->assertStringContainsString( '<p class="test-comment">Hello</p>', $output );
	}

	/**
	 * Only one panel is output per request: the first render produces markup and
	 * subsequent renders return an empty string.
	 */
	public function test_renders_only_once_per_request() {
		$first  = $this->render();
		$second = $this->render();

		$this->assertStringContainsString( 'newspack-comments-panel', $first );
		$this->assertSame( '', $second );
	}

	/**
	 * A panel in post content renders nothing and leaves the page's one panel for
	 * the template.
	 */
	public function test_post_content_copy_does_not_take_the_template_slot() {
		$from_content = null;
		$capture      = function ( $content ) use ( &$from_content ) {
			$from_content = $this->render();
			return $content;
		};
		add_filter( 'the_content', $capture );
		apply_filters( 'the_content', '' );
		remove_filter( 'the_content', $capture );

		$this->assertSame( '', $from_content );
		$this->assertStringContainsString( 'newspack-comments-panel', $this->render() );
	}

	/**
	 * The post's permalink reaches the view script through an inline script, which
	 * post content can't write, and not through panel markup, which it can.
	 */
	public function test_prints_permalink_in_inline_script_not_markup() {
		$handle = 'newspack-comments-panel-view-script';
		// The parent block, which registers this handle, isn't loaded in the test run.
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, 'https://example.test/view.js', [], '1', true );
		}
		$post_id         = self::factory()->post->create();
		$GLOBALS['post'] = get_post( $post_id );

		$panel_html     = $this->render();
		$inline_scripts = implode( '', (array) wp_scripts()->get_data( $handle, 'before' ) );

		$this->assertStringContainsString( 'window.newspackCommentsPanel = {"permalink":' . wp_json_encode( get_permalink( $post_id ) ) . '}', $inline_scripts );
		$this->assertStringNotContainsString( 'data-permalink', $panel_html );
	}
}
