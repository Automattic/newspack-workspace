<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ArchivePatternsTest
 *
 * @package Newspack_Blocks
 */

/**
 * Archive block patterns test case.
 */
class ArchivePatternsTest extends WP_UnitTestCase { // phpcs:ignore

	/**
	 * Unregister the archive patterns, so each test registers them afresh.
	 */
	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		parent::set_up();
		$this->unregister_archive_patterns();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		unset( $_REQUEST['post_type'] );
		$this->unregister_archive_patterns();
		parent::tear_down();
	}

	/**
	 * Unregister every archive pattern.
	 */
	private function unregister_archive_patterns() {
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( Newspack_Blocks_Patterns::get_archive_pattern_slugs() as $slug ) {
			if ( $registry->is_registered( 'newspack/' . $slug ) ) {
				$registry->unregister( 'newspack/' . $slug );
			}
		}
	}

	/**
	 * Content Loop blocks of a block list, in document order.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array[] Attributes of each Content Loop block.
	 */
	private function find_content_loops( array $blocks ) {
		$found = [];
		foreach ( $blocks as $block ) {
			if ( 'newspack-blocks/homepage-articles' === $block['blockName'] ) {
				$found[] = $block['attrs'];
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, $this->find_content_loops( $block['innerBlocks'] ) );
			}
		}
		return $found;
	}

	/**
	 * Archive patterns provider.
	 *
	 * @return array
	 */
	public function archive_pattern_provider() {
		return array_map(
			function ( $slug ) {
				return [ $slug ];
			},
			Newspack_Blocks_Patterns::get_archive_pattern_slugs()
		);
	}

	/**
	 * Each archive pattern registers for templates and pages correctly.
	 *
	 * @dataProvider archive_pattern_provider
	 *
	 * @param string $slug Pattern slug.
	 */
	public function test_archive_pattern_registers_for_templates_and_pages_through_its_last_contextual_block( $slug ) {
		Newspack_Blocks_Patterns::register_archive_patterns();

		$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/' . $slug );
		$this->assertNotNull( $pattern, "$slug is registered." );
		$this->assertNotEmpty( $pattern['templateTypes'] ?? [], "$slug has template types." );
		$this->assertNotEmpty( $pattern['title'], "$slug has a title." );
		$this->assertNotEmpty( $pattern['description'] ?? '', "$slug has a description." );

		$blocks = parse_blocks( $pattern['content'] );
		$this->assertNotEmpty( array_filter( array_column( $blocks, 'blockName' ) ), "$slug parses into blocks." );

		$loops      = $this->find_content_loops( $blocks );
		$contextual = array_values(
			array_filter(
				$loops,
				function ( $attrs ) {
					return ! empty( $attrs['contextualMode'] );
				}
			)
		);
		$this->assertNotEmpty( $contextual, "$slug has a contextual Content Loop." );

		$with_page_numbers = array_keys(
			array_filter(
				$loops,
				function ( $attrs ) {
					return ! empty( $attrs['showPageNumbers'] );
				}
			)
		);
		$this->assertCount( 1, $with_page_numbers, "$slug has exactly one block with page numbers." );

		$paginating = $loops[ $with_page_numbers[0] ];
		$this->assertTrue( ! empty( $paginating['contextualMode'] ), "$slug shows page numbers on a contextual block." );
		$this->assertTrue( empty( $paginating['hideOnPaged'] ), "$slug shows page numbers on every page." );
		$this->assertSame( end( $contextual ), $paginating, "$slug shows page numbers on its last contextual block." );
	}

	/**
	 * Archive patterns are left out of the editor of other post types.
	 */
	public function test_archive_patterns_only_register_for_templates() {
		$_REQUEST['post_type'] = 'post';
		Newspack_Blocks_Patterns::register_archive_patterns();
		$this->assertFalse( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-section-front' ) );

		$_REQUEST['post_type'] = 'wp_template';
		Newspack_Blocks_Patterns::register_archive_patterns();
		$this->assertTrue( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-section-front' ) );
	}

	/**
	 * Archive patterns are only registered for users who can edit templates.
	 */
	public function test_archive_patterns_need_the_template_editing_capability() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		Newspack_Blocks_Patterns::register_archive_patterns();
		$this->assertFalse( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-section-front' ) );
	}
}
