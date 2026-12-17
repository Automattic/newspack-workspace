<?php
/**
 * Tests for where My Account's exit link returns readers.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;

/**
 * Test My_Account::get_exit_link_page_role() and get_exit_link_story_url().
 *
 * @group My_Account_Exit_Link
 */
class Newspack_Test_My_Account_Exit_Link extends WP_UnitTestCase {
	/**
	 * Clear the WooCommerce account page stub and the account page option.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_test_is_account_page'] );
		delete_option( My_Account::PAGE_ID_OPTION );
		remove_all_filters( 'newspack_my_account_exit_link_story_post_types' );
		remove_all_filters( 'get_canonical_url' );
		parent::tear_down();
	}

	/**
	 * A single post is a story, and the URL kept for it drops the query arguments it was opened with.
	 */
	public function test_single_post_is_a_story_kept_without_its_query_arguments() {
		$story_id = self::factory()->post->create();

		$this->go_to(
			add_query_arg(
				[
					'checkout'            => '1',
					'type'                => 'donate',
					'utm_source'          => 'x',
					'np_auth_link_result' => '1',
				],
				get_permalink( $story_id )
			)
		);

		$this->assertSame( 'story', My_Account::get_exit_link_page_role() );
		$this->assertSame( get_permalink( $story_id ), My_Account::get_exit_link_story_url() );
	}

	/**
	 * A story whose canonical URL is on another site, as a post distributed across a Network is, still returns to this site's copy.
	 */
	public function test_story_url_stays_on_this_site_when_the_canonical_url_points_elsewhere() {
		$story_id = self::factory()->post->create();
		add_filter(
			'get_canonical_url',
			function () {
				return 'https://hub.example.test/2026/12/a-story/';
			}
		);

		$this->go_to( get_permalink( $story_id ) );

		$this->assertSame( get_permalink( $story_id ), My_Account::get_exit_link_story_url() );
	}

	/**
	 * My Account keeps the story the reader came from.
	 */
	public function test_account_page_keeps_the_remembered_story() {
		$account_page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option( My_Account::PAGE_ID_OPTION, $account_page_id );
		$GLOBALS['newspack_test_is_account_page'] = true;

		$this->go_to( get_permalink( $account_page_id ) );

		$this->assertSame( 'keep', My_Account::get_exit_link_page_role() );
		$this->assertSame( '', My_Account::get_exit_link_story_url() );
	}

	/**
	 * Pages, archives and the front page are not stories, so they forget the remembered one.
	 */
	public function test_pages_that_are_not_stories_forget_the_remembered_story() {
		$page_id     = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$category_id = self::factory()->category->create();
		self::factory()->post->create( [ 'post_category' => [ $category_id ] ] );

		foreach ( [ get_permalink( $page_id ), get_category_link( $category_id ), home_url( '/' ) ] as $url ) {
			$this->go_to( $url );
			$this->assertSame( 'forget', My_Account::get_exit_link_page_role(), $url );
			$this->assertSame( '', My_Account::get_exit_link_story_url(), $url );
		}
	}

	/**
	 * Sites can count other post types as stories.
	 */
	public function test_filter_adds_story_post_types() {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		add_filter(
			'newspack_my_account_exit_link_story_post_types',
			function ( $post_types ) {
				return array_merge( $post_types, [ 'page' ] );
			}
		);

		$this->go_to( get_permalink( $page_id ) );

		$this->assertSame( 'story', My_Account::get_exit_link_page_role() );
	}
}
