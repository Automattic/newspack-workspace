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
	 * Count the Pagination blocks of a block list, outside and inside a Query Loop.
	 *
	 * @param array $blocks   Parsed blocks.
	 * @param bool  $in_query Whether the blocks are inside a Query Loop.
	 * @return array{outside: int, inside: int} Pagination blocks outside and inside a Query Loop.
	 */
	private function count_paginations( array $blocks, $in_query = false ) {
		$count = [
			'outside' => 0,
			'inside'  => 0,
		];
		foreach ( $blocks as $block ) {
			if ( 'core/query-pagination' === $block['blockName'] ) {
				++$count[ $in_query ? 'inside' : 'outside' ];
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$nested            = $this->count_paginations( $block['innerBlocks'], $in_query || 'core/query' === $block['blockName'] );
				$count['outside'] += $nested['outside'];
				$count['inside']  += $nested['inside'];
			}
		}
		return $count;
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
	public function test_archive_pattern_registers_for_templates_and_pages_with_the_pagination_block( $slug ) {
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

		$on_every_page = array_filter(
			$contextual,
			function ( $attrs ) {
				return empty( $attrs['hideOnPaged'] );
			}
		);
		$this->assertNotEmpty( $on_every_page, "$slug has a contextual Content Loop on later pages." );

		$paginations = $this->count_paginations( $blocks );
		$this->assertSame( 1, $paginations['outside'], "$slug has exactly one Pagination block outside a Query Loop." );
		$this->assertSame( 0, $paginations['inside'], "$slug has no Pagination block inside a Query Loop." );

		global $_wp_current_template_content;
		$previous_template            = $_wp_current_template_content;
		$_wp_current_template_content = $pattern['content']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertTrue( Newspack_Blocks_Contextual_Query::template_has_pagination(), "$slug pages its contextual blocks once used as a template." );
		$_wp_current_template_content = $previous_template; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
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
