<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Tests the primary category the editor preview shows.
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\API;

require_once __DIR__ . '/stubs/class-wpseo-primary-term-stub.php';

/**
 * Primary category lookup with Yoast SEO present.
 */
class Newspack_Content_Blocks_Test_Primary_Category extends WP_UnitTestCase {

	public function tear_down() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		WPSEO_Primary_Term::$stub_term_id = false;
		parent::tear_down();
	}

	/**
	 * Yoast's primary category wins over the post's first category.
	 */
	public function test_uses_yoast_primary_category() {
		$first   = self::factory()->category->create( [ 'name' => 'Alpha' ] );
		$primary = self::factory()->category->create( [ 'name' => 'Zulu' ] );
		$post_id = self::factory()->post->create( [ 'post_category' => [ $first, $primary ] ] );

		WPSEO_Primary_Term::$stub_term_id = $primary;

		$category = API::get_primary_category( [ 'id' => $post_id ] );
		self::assertStringContainsString( '>Zulu</a>', $category );
	}

	/**
	 * Without a Yoast primary category, the post's first category is used.
	 */
	public function test_falls_back_to_first_category() {
		$first   = self::factory()->category->create( [ 'name' => 'Alpha' ] );
		$second  = self::factory()->category->create( [ 'name' => 'Zulu' ] );
		$post_id = self::factory()->post->create( [ 'post_category' => [ $first, $second ] ] );

		$category = API::get_primary_category( [ 'id' => $post_id ] );
		self::assertStringContainsString( '>Alpha</a>', $category );
	}
}
