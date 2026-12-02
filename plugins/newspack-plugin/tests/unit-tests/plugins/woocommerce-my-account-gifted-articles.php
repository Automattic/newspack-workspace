<?php
/**
 * Tests for the Gifted articles page in My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gifting;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Gifted_Articles;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\WooCommerce_My_Account;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes a WooCommerce stub with the test class.

if ( ! function_exists( 'is_account_page' ) ) {
	/**
	 * Stub for WooCommerce is_account_page().
	 *
	 * @return bool
	 */
	function is_account_page() {
		return $GLOBALS['newspack_test_is_account_page'] ?? false;
	}
}

/**
 * The Gifted articles page shows a reader's remaining gifts and the articles they gifted.
 *
 * @group My_Account_Gifted_Articles
 */
class Newspack_Test_My_Account_Gifted_Articles extends WP_UnitTestCase {

	/**
	 * The menu WooCommerce builds before Newspack's filters run, in Newspack's order.
	 */
	const MENU = [
		'edit-account'    => 'Account settings',
		'subscriptions'   => 'Subscriptions',
		'orders'          => 'Orders',
		'payment-methods' => 'Payment information',
		'customer-logout' => 'Log out',
	];

	/**
	 * The signed-in reader.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Set up a reader on a site with gifting on.
	 */
	public function set_up() {
		parent::set_up();
		Content_Gifting::set_enabled( true );
		Content_Gifting::set_gifting_limit( 10 );
		Content_Gifting::set_gifting_reset_interval( 'month' );
		Content_Gifting::set_expiration_time( 5 );
		Content_Gifting::set_expiration_time_unit( 'days' );
		$this->reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->reader_id );
		My_Account_Donations::reset_cache();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		remove_all_filters( 'newspack_content_gifting_enabled' );
		wp_set_current_user( 0 );
		My_Account_Donations::reset_cache();
		parent::tear_down();
	}

	/**
	 * Store the reader's gifts the way Content_Gifting::generate_key() does.
	 *
	 * @param array<int, int> $gifted_at When each post was gifted, by post ID.
	 * @param array<int, int> $limits    Gifts made in each period, by the period's end.
	 */
	private function store_gifts( array $gifted_at, array $limits = [] ): void {
		$keys = [];
		foreach ( $gifted_at as $post_id => $timestamp ) {
			$keys[ $post_id ] = [
				'key'       => wp_generate_password( 32, false ),
				'timestamp' => $timestamp,
			];
		}
		update_user_meta(
			$this->reader_id,
			Content_Gifting::META,
			[
				'keys'   => $keys,
				'limits' => $limits,
			]
		);
	}

	/**
	 * The rendered page.
	 *
	 * @return string
	 */
	private function render(): string {
		ob_start();
		My_Account_Gifted_Articles::render_endpoint();
		return (string) ob_get_clean();
	}

	/**
	 * The menu from the real filter chain: the item (999), the base menu filter (1000),
	 * the v1 menu filter (1001) and the item's placement (1002).
	 *
	 * @param array $menu Menu WooCommerce builds.
	 * @return string[] Menu item keys.
	 */
	private function filtered_menu_keys( array $menu = self::MENU ): array {
		$callbacks = [
			999  => [ My_Account_Gifted_Articles::class, 'add_menu_item' ],
			1000 => [ WooCommerce_My_Account::class, 'my_account_menu_items' ],
			1001 => [ My_Account_UI_V1::class, 'my_account_menu_items' ],
			1002 => [ My_Account_Gifted_Articles::class, 'position_menu_item' ],
		];
		$added     = [];
		foreach ( $callbacks as $priority => $callback ) {
			if ( $priority !== has_filter( 'woocommerce_account_menu_items', $callback ) ) {
				add_filter( 'woocommerce_account_menu_items', $callback, $priority );
				$added[ $priority ] = $callback;
			}
		}
		$items = apply_filters( 'woocommerce_account_menu_items', $menu );
		foreach ( $added as $priority => $callback ) {
			remove_filter( 'woocommerce_account_menu_items', $callback, $priority );
		}
		return array_keys( $items );
	}

	/**
	 * The count is the limit less the gifts made in the current period; gifts from an
	 * earlier period don't count, and the count resets when the period ends.
	 */
	public function test_allowance_counts_current_period_and_resets_with_it() {
		$period          = Content_Gifting::get_current_expiration_timestamp();
		$previous_period = $period - 31 * DAY_IN_SECONDS;
		$this->store_gifts(
			[],
			[
				$period          => 3,
				$previous_period => 5,
			]
		);

		$allowance = My_Account_Gifted_Articles::get_allowance( $this->reader_id );

		$this->assertSame( 10, $allowance['limit'] );
		$this->assertSame( 3, $allowance['used'] );
		$this->assertSame( 7, $allowance['remaining'] );
		$this->assertSame( $period, $allowance['resets_at'] );
	}

	/**
	 * A reader with no gifts has the full limit.
	 */
	public function test_allowance_is_full_without_gifts() {
		$this->assertSame( 10, My_Account_Gifted_Articles::get_allowance( $this->reader_id )['remaining'] );
	}

	/**
	 * A lowered limit never shows a negative count.
	 */
	public function test_allowance_never_goes_negative_when_limit_is_lowered() {
		$this->store_gifts( [], [ Content_Gifting::get_current_expiration_timestamp() => 4 ] );
		Content_Gifting::set_gifting_limit( 3 );
		$this->assertSame( 0, My_Account_Gifted_Articles::get_allowance( $this->reader_id )['remaining'] );
	}

	/**
	 * Gifts are listed newest first, each expired once the publisher's link lifetime has passed.
	 */
	public function test_gifts_newest_first_with_expired_state() {
		$oldest = $this->factory->post->create( [ 'post_title' => 'Oldest' ] );
		$newest = $this->factory->post->create( [ 'post_title' => 'Newest' ] );
		$middle = $this->factory->post->create( [ 'post_title' => 'Middle' ] );
		$now    = time();
		$this->store_gifts(
			[
				$oldest => $now - 6 * DAY_IN_SECONDS,
				$newest => $now - HOUR_IN_SECONDS,
				$middle => $now - 2 * DAY_IN_SECONDS,
			]
		);

		$gifts = My_Account_Gifted_Articles::get_gifts( $this->reader_id );

		$this->assertSame( [ $newest, $middle, $oldest ], wp_list_pluck( $gifts, 'post_id' ) );
		$this->assertSame( [ false, false, true ], wp_list_pluck( $gifts, 'is_expired' ) );
		$this->assertSame( $now - HOUR_IN_SECONDS + 5 * DAY_IN_SECONDS, $gifts[0]['expires_at'] );
		$this->assertSame( get_permalink( $newest ), $gifts[0]['url'] );
		$this->assertSame( 'Newest', $gifts[0]['title'] );
	}

	/**
	 * Expiry follows the publisher's current setting, as the link itself does.
	 */
	public function test_expiry_follows_link_lifetime_setting() {
		$post_id = $this->factory->post->create();
		$this->store_gifts( [ $post_id => time() - 3 * HOUR_IN_SECONDS ] );
		$this->assertFalse( My_Account_Gifted_Articles::get_gifts( $this->reader_id )[0]['is_expired'] );

		Content_Gifting::set_expiration_time( 2 );
		Content_Gifting::set_expiration_time_unit( 'hours' );
		$this->assertTrue( My_Account_Gifted_Articles::get_gifts( $this->reader_id )[0]['is_expired'] );
	}

	/**
	 * An article that is no longer published is left out.
	 */
	public function test_gifts_skip_unpublished_articles() {
		$published = $this->factory->post->create();
		$drafted   = $this->factory->post->create();
		$deleted   = $this->factory->post->create();
		$this->store_gifts(
			[
				$published => time() - 3 * HOUR_IN_SECONDS,
				$drafted   => time() - 2 * HOUR_IN_SECONDS,
				$deleted   => time() - HOUR_IN_SECONDS,
			]
		);
		wp_update_post(
			[
				'ID'          => $drafted,
				'post_status' => 'draft',
			]
		);
		wp_delete_post( $deleted, true );

		$this->assertSame( [ $published ], wp_list_pluck( My_Account_Gifted_Articles::get_gifts( $this->reader_id ), 'post_id' ) );
	}

	/**
	 * The page shows the count, when it resets, the link lifetime, and each gift as a
	 * card that links to the article.
	 */
	public function test_render_shows_allowance_and_each_gift_with_its_own_status() {
		$live    = $this->factory->post->create( [ 'post_title' => 'Live gift' ] );
		$expired = $this->factory->post->create( [ 'post_title' => 'Expired gift' ] );
		$period  = Content_Gifting::get_current_expiration_timestamp();
		$this->store_gifts(
			[
				$live    => time() - DAY_IN_SECONDS,
				$expired => time() - 6 * DAY_IN_SECONDS,
			],
			[ $period => 3 ]
		);

		$html = $this->render();

		$this->assertStringContainsString( '7 articles left to gift', $html );
		$this->assertStringContainsString( 'Your allowance resets to 10 on ' . My_Account_Donations::format_timestamp( $period ) . '.', $html );
		$this->assertStringContainsString( 'Each gift link works for 5 days.', $html );
		$this->assertMatchesRegularExpression( '#<a href="' . preg_quote( esc_url( get_permalink( $live ) ), '#' ) . '"[^>]*>\s*Read article\s*<span class="screen-reader-text">Live gift</span>#', $html );
		$this->assertSame( 2, substr_count( $html, 'newspack-my-account__subscription-card"' ) );
		$live_at    = strpos( $html, 'Live gift' );
		$expired_at = strpos( $html, 'Expired gift' );
		$this->assertLessThan( $expired_at, $live_at );
		$live_card    = substr( $html, $live_at, $expired_at - $live_at );
		$expired_card = substr( $html, $expired_at );
		$this->assertStringContainsString( 'Active', $live_card );
		$this->assertStringNotContainsString( 'Expired', $live_card );
		$this->assertStringContainsString( 'newspack-ui__svg-icon--published', $live_card );
		$this->assertStringContainsString( 'Link expires: ', $live_card );
		$this->assertStringNotContainsString( 'Link expired: ', $live_card );
		$this->assertStringContainsString( 'Expired', $expired_card );
		$this->assertStringNotContainsString( 'Active', $expired_card );
		$this->assertStringContainsString( 'newspack-ui__svg-icon--not-allowed', $expired_card );
		$this->assertStringContainsString( 'Link expired: ', $expired_card );
		$this->assertStringNotContainsString( 'Link expires: ', $expired_card );
		$this->assertStringNotContainsString( 'newspack-ui__status--error', $html );
		$this->assertStringNotContainsString( 'No gifts yet.', $html );
	}

	/**
	 * A reader who has used every gift is told so, with the reset date.
	 */
	public function test_render_when_no_gifts_left() {
		$this->store_gifts( [], [ Content_Gifting::get_current_expiration_timestamp() => 10 ] );
		$html = $this->render();
		$this->assertStringContainsString( 'No articles left to gift', $html );
		$this->assertStringContainsString( 'Your allowance resets to 10 on ', $html );
	}

	/**
	 * A reader who hasn't gifted anything sees what gifting is and how to do it.
	 */
	public function test_render_empty_state() {
		$html = $this->render();
		$this->assertStringContainsString( '10 articles left to gift', $html );
		$this->assertStringContainsString( 'You can gift 10 articles each month.', $html );
		$this->assertStringNotContainsString( 'resets to', $html );
		$this->assertStringContainsString( 'No gifts yet.', $html );
		$this->assertStringContainsString( 'Articles with limited access show a gift button when you can read them.', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__subscription-card', $html );
	}

	/**
	 * Links that last hours show the time on both dates, in the site's time zone and format.
	 */
	public function test_hourly_links_show_time_in_site_timezone() {
		update_option( 'timezone_string', 'America/New_York' );
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );
		$timestamp = 1767225600 + 15 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS;

		$this->assertSame( 'January 1, 2026', My_Account_Gifted_Articles::format_time( $timestamp ) );

		Content_Gifting::set_expiration_time_unit( 'hours' );
		$this->assertSame( 'January 1, 2026, 10:30 am', My_Account_Gifted_Articles::format_time( $timestamp ) );
	}

	/**
	 * With gifting off, or with no reader signed in, there is no menu item and no page.
	 */
	public function test_hidden_when_reader_cannot_gift() {
		$this->assertTrue( My_Account_Gifted_Articles::is_available( $this->reader_id ) );
		$this->assertArrayHasKey( My_Account_Gifted_Articles::ENDPOINT, My_Account_Gifted_Articles::add_menu_item( self::MENU ) );

		Content_Gifting::set_enabled( false );
		$this->assertFalse( My_Account_Gifted_Articles::is_available( $this->reader_id ) );
		$this->assertArrayNotHasKey( My_Account_Gifted_Articles::ENDPOINT, My_Account_Gifted_Articles::add_menu_item( self::MENU ) );
		$this->assertSame( '', $this->render() );

		Content_Gifting::set_enabled( true );
		wp_set_current_user( 0 );
		$this->assertArrayNotHasKey( My_Account_Gifted_Articles::ENDPOINT, My_Account_Gifted_Articles::add_menu_item( self::MENU ) );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * The availability filter can hide the page for a reader, and the page then redirects.
	 */
	public function test_availability_filter_hides_page_and_redirects() {
		$this->assertTrue( My_Account_Gifted_Articles::is_available( $this->reader_id ) );
		add_filter( 'newspack_my_account_gifted_articles_available', '__return_false' );
		$this->assertFalse( My_Account_Gifted_Articles::is_available( $this->reader_id ) );
		$this->assertArrayNotHasKey( My_Account_Gifted_Articles::ENDPOINT, My_Account_Gifted_Articles::add_menu_item( self::MENU ) );
		$this->assertSame( '', $this->render() );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target() );
		remove_filter( 'newspack_my_account_gifted_articles_available', '__return_false' );
	}

	/**
	 * Where the page redirects the current reader, or null when it doesn't.
	 *
	 * @return string|null
	 */
	private function redirect_target(): ?string {
		global $wp;
		$saved_query_vars = $wp->query_vars;
		$wp->query_vars   = [ My_Account_Gifted_Articles::ENDPOINT => '' ];
		$GLOBALS['newspack_test_is_account_page'] = true;
		$target  = null;
		$capture = function( $location ) use ( &$target ) {
			$target = $location;
			throw new Exception( 'redirect_intercepted' );
		};
		$hosts   = function( $allowed ) {
			return array_merge( $allowed, [ 'example.com' ] );
		};
		add_filter( 'wp_redirect', $capture, 1 );
		add_filter( 'allowed_redirect_hosts', $hosts );
		try {
			My_Account_Gifted_Articles::redirect_unavailable_endpoint();
		} catch ( Exception $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $capture, 1 );
			remove_filter( 'allowed_redirect_hosts', $hosts );
			unset( $GLOBALS['newspack_test_is_account_page'] );
			$wp->query_vars = $saved_query_vars;
		}
		return $target;
	}

	/**
	 * The page sends a reader who can't gift to My Account.
	 */
	public function test_redirects_when_unavailable() {
		$this->assertNull( $this->redirect_target() );

		Content_Gifting::set_enabled( false );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $this->redirect_target() );
	}

	/**
	 * The endpoint is a WooCommerce account endpoint titled like its menu item.
	 */
	public function test_endpoint_is_titled_like_its_menu_item() {
		$this->assertSame( My_Account_Gifted_Articles::ENDPOINT, My_Account_Gifted_Articles::add_query_var( [] )[ My_Account_Gifted_Articles::ENDPOINT ] );
		$this->assertSame( 'Gifted articles', My_Account_Gifted_Articles::endpoint_title() );
		$this->assertSame( 'Gifted articles', My_Account_Gifted_Articles::add_menu_item( [] )[ My_Account_Gifted_Articles::ENDPOINT ] );
	}

	/**
	 * Through the real filter chain, the item sits after the reader's access pages and
	 * before Orders, and follows the base menu's gates.
	 */
	public function test_menu_placement_and_gates() {
		$this->assertSame( [ 'edit-account', 'gifted-articles' ], $this->filtered_menu_keys() );

		$this->assertSame(
			[ 'edit-account', 'subscriptions', 'group', 'gifted-articles', 'orders' ],
			array_keys(
				My_Account_Gifted_Articles::position_menu_item(
					[
						'edit-account'    => 'Account settings',
						'gifted-articles' => 'Gifted articles',
						'subscriptions'   => 'Subscriptions',
						'group'           => 'Group',
						'orders'          => 'Orders',
					]
				)
			)
		);

		$disable = function( $pages ) {
			return array_merge( $pages, [ My_Account_Gifted_Articles::ENDPOINT ] );
		};
		add_filter( 'newspack_my_account_disabled_pages', $disable );
		$disabled_keys = $this->filtered_menu_keys();
		remove_filter( 'newspack_my_account_disabled_pages', $disable );
		$this->assertNotContains( 'gifted-articles', $disabled_keys );

		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		update_user_meta( $this->reader_id, Reader_Activation::EMAIL_VERIFIED, false );
		$this->assertSame( [ 'edit-account' ], $this->filtered_menu_keys() );
	}
}
