<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ArchivePatternsTest
 *
 * @package Newspack_Content_Blocks
 */

/**
 * Archive block patterns test case.
 */
class ArchivePatternsTest extends WP_UnitTestCase { // phpcs:ignore

	/**
	 * Block types the author pattern needs, which newspack-plugin registers.
	 */
	const AUTHOR_BLOCK_TYPES = [ 'newspack/avatar', 'newspack/author-profile-social' ];

	/**
	 * Block types this test case registered, to unregister afterwards.
	 *
	 * @var string[]
	 */
	private $registered_block_types = [];

	/**
	 * Run as an administrator on the Newspack block theme, with the blocks the
	 * author pattern needs, and register the archive patterns afresh.
	 */
	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		parent::set_up();
		$this->unregister_archive_patterns();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'template', [ __CLASS__, 'newspack_block_theme' ] );
		foreach ( self::AUTHOR_BLOCK_TYPES as $block_type ) {
			if ( ! WP_Block_Type_Registry::get_instance()->is_registered( $block_type ) ) {
				register_block_type( $block_type );
				$this->registered_block_types[] = $block_type;
			}
		}
	}

	public function tear_down() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		remove_filter( 'template', [ __CLASS__, 'newspack_block_theme' ] );
		foreach ( $this->registered_block_types as $block_type ) {
			unregister_block_type( $block_type );
		}
		$this->registered_block_types = [];
		$this->unregister_archive_patterns();
		parent::tear_down();
	}

	/**
	 * Template filter that makes the Newspack block theme the active theme.
	 *
	 * @return string
	 */
	public static function newspack_block_theme() {
		return 'newspack-block-theme';
	}

	/**
	 * Every parsed block of a block list, depth first.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array[]
	 */
	private function flatten_blocks( array $blocks ) {
		$flat = [];
		foreach ( $blocks as $block ) {
			$flat[] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$flat = array_merge( $flat, $this->flatten_blocks( $block['innerBlocks'] ) );
			}
		}
		return $flat;
	}

	/**
	 * Unregister every archive pattern.
	 */
	private function unregister_archive_patterns() {
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( Newspack_Content_Blocks\Patterns::get_archive_pattern_slugs() as $slug ) {
			if ( $registry->is_registered( 'newspack/' . $slug ) ) {
				$registry->unregister( 'newspack/' . $slug );
			}
		}
	}

	/**
	 * Content Loop blocks of a block list, in document order.
	 *
	 * @param array  $blocks     Parsed blocks.
	 * @param string $block_name Content Loop block name.
	 * @return array[] Attributes of each Content Loop block.
	 */
	private function find_content_loops( array $blocks, $block_name = Newspack_Content_Blocks\Content_Loop::PARENT_BLOCK ) {
		$found = [];
		foreach ( $blocks as $block ) {
			if ( $block_name === $block['blockName'] ) {
				$found[] = $block['attrs'];
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, $this->find_content_loops( $block['innerBlocks'], $block_name ) );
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
			Newspack_Content_Blocks\Patterns::get_archive_pattern_slugs()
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
		Newspack_Content_Blocks\Patterns::register_archive_patterns();

		$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/' . $slug );
		$this->assertNotNull( $pattern, "$slug is registered." );
		$this->assertNotEmpty( $pattern['templateTypes'] ?? [], "$slug has template types." );
		$this->assertSame( [], array_diff( $pattern['templateTypes'], array_keys( get_default_block_template_types() ) ), "$slug only names template types WordPress knows." );
		$this->assertNotEmpty( $pattern['title'], "$slug has a title." );
		$this->assertNotEmpty( $pattern['description'] ?? '', "$slug has a description." );

		$blocks = parse_blocks( $pattern['content'] );
		$this->assertNotEmpty( array_filter( array_column( $blocks, 'blockName' ) ), "$slug parses into blocks." );
		foreach ( $this->flatten_blocks( $blocks ) as $block ) {
			if ( null !== $block['blockName'] ) {
				$this->assertIsArray( $block['attrs'], "$slug has valid attribute JSON on {$block['blockName']}." );
			}
		}

		$this->assertSame( [], $this->find_content_loops( $blocks, 'newspack-blocks/homepage-articles' ), "$slug has no Content Loop v1 block." );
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
		try {
			$this->assertTrue( Newspack_Content_Blocks\Contextual_Query::template_has_pagination(), "$slug pages its contextual blocks once used as a template." );
		} finally {
			$_wp_current_template_content = $previous_template; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * The archive patterns register for the Site Editor's page load and for
	 * its REST requests, where admin_init doesn't run.
	 */
	public function test_archive_patterns_register_on_admin_and_rest_requests() {
		$this->assertNotFalse( has_action( 'admin_init', [ Newspack_Content_Blocks\Patterns::class, 'register_archive_patterns' ] ) );
		$this->assertNotFalse( has_action( 'rest_api_init', [ Newspack_Content_Blocks\Patterns::class, 'register_archive_patterns' ] ) );
	}

	/**
	 * Other themes don't get the archive patterns, which use the Newspack block
	 * theme's presets and template parts.
	 */
	public function test_archive_patterns_need_the_newspack_block_theme() {
		remove_filter( 'template', [ __CLASS__, 'newspack_block_theme' ] );
		Newspack_Content_Blocks\Patterns::register_archive_patterns();
		$this->assertFalse( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-section-front' ) );
	}

	/**
	 * A site that turns Content Loop v2 off gets no archive patterns, which have
	 * no v1 version.
	 */
	public function test_archive_patterns_are_left_out_when_v2_is_turned_off() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_false' );
		Newspack_Content_Blocks\Patterns::register_archive_patterns();
		$this->assertFalse( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-section-front' ) );
	}

	/**
	 * Archive patterns register with their prepared markup, which leaves out
	 * the label blocks the site can't show, and aren't prepared again while
	 * nothing changes.
	 */
	public function test_archive_patterns_register_with_their_prepared_markup() {
		Newspack_Content_Blocks\Patterns::register_archive_patterns();
		$transient = Newspack_Content_Blocks\Patterns::ARCHIVE_PATTERNS_TRANSIENT . '_' . determine_locale();
		$prepared  = get_transient( $transient );

		$prepared['contents']['archive-section-front'] = '<!-- wp:paragraph --><p>Prepared</p><!-- /wp:paragraph -->';
		set_transient( $transient, $prepared );
		$this->unregister_archive_patterns();
		Newspack_Content_Blocks\Patterns::register_archive_patterns();

		$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/archive-section-front' );
		$this->assertSame( $prepared['contents']['archive-section-front'], $pattern['content'] );
	}

	/**
	 * The author pattern needs the avatar and social links blocks of newspack-plugin.
	 */
	public function test_author_pattern_needs_the_author_profile_blocks() {
		$avatar = WP_Block_Type_Registry::get_instance()->get_registered( 'newspack/avatar' );
		unregister_block_type( 'newspack/avatar' );
		Newspack_Content_Blocks\Patterns::register_archive_patterns();
		register_block_type( $avatar );

		$this->assertFalse( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-author' ) );
		$this->assertTrue( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-section-front' ) );
	}

	/**
	 * Translated text inside a block comment stays valid attribute JSON.
	 */
	public function test_attr_text_encodes_for_block_attributes() {
		$text   = 'Ads "here" -- <b>&</b>';
		$blocks = parse_blocks( '<!-- wp:group {"metadata":{"name":"' . Newspack_Content_Blocks\Patterns::attr_text( $text ) . '"}} --><div class="wp-block-group"></div><!-- /wp:group -->' );
		$this->assertSame( $text, $blocks[0]['attrs']['metadata']['name'] );
	}

	/**
	 * Ad slots use the Newspack Ads ad unit block when it's registered, and a
	 * named placeholder otherwise.
	 */
	public function test_ad_slot_uses_the_ad_unit_block_when_available() {
		$registered = WP_Block_Type_Registry::get_instance()->is_registered( 'newspack-ads/ad-unit' );
		if ( ! $registered ) {
			$placeholder = parse_blocks( Newspack_Content_Blocks\Patterns::get_ad_placeholder() )[0];
			$this->assertSame( 'core/group', $placeholder['blockName'] );
			$this->assertSame( 'Ad slot: replace with an ad unit', $placeholder['attrs']['metadata']['name'] );
			register_block_type( 'newspack-ads/ad-unit' );
		}
		$ad_unit = parse_blocks( Newspack_Content_Blocks\Patterns::get_ad_placeholder() )[0];
		if ( ! $registered ) {
			unregister_block_type( 'newspack-ads/ad-unit' );
		}
		$this->assertSame( 'newspack-ads/ad-unit', $ad_unit['blockName'] );
	}

	/**
	 * With the ad unit block, a banner slot is wide-aligned and a sidebar slot
	 * is not.
	 */
	public function test_ad_unit_slot_is_wide_only_for_banners() {
		$registered = WP_Block_Type_Registry::get_instance()->is_registered( 'newspack-ads/ad-unit' );
		if ( ! $registered ) {
			register_block_type( 'newspack-ads/ad-unit' );
		}
		$banner  = parse_blocks( Newspack_Content_Blocks\Patterns::get_ad_placeholder() )[0];
		$sidebar = parse_blocks( Newspack_Content_Blocks\Patterns::get_ad_placeholder( false ) )[0];
		if ( ! $registered ) {
			unregister_block_type( 'newspack-ads/ad-unit' );
		}
		$this->assertSame( 'newspack-ads/ad-unit', $banner['blockName'] );
		$this->assertSame( 'wide', $banner['attrs']['align'] ?? null );
		$this->assertSame( 'newspack-ads/ad-unit', $sidebar['blockName'] );
		$this->assertArrayNotHasKey( 'align', $sidebar['attrs'] );
	}

	/**
	 * Archive patterns are only registered for users who can edit templates.
	 */
	public function test_archive_patterns_need_the_template_editing_capability() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		Newspack_Content_Blocks\Patterns::register_archive_patterns();
		$this->assertFalse( WP_Block_Patterns_Registry::get_instance()->is_registered( 'newspack/archive-section-front' ) );
	}
}
