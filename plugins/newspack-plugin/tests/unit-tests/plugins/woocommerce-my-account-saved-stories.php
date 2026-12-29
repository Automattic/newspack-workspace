<?php
/**
 * Tests for the Saved stories page in My Account: who has it, where it sits, and its content.
 *
 * @package Newspack\Tests
 */

use Newspack\Blocks\Byline\Byline_Sponsors;
use Newspack\Bylines;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Overview;
use Newspack\My_Account_Saved_Stories;
use Newspack\My_Account_UI_V1;
use Newspack\Reader_Activation;
use Newspack\Saved_Stories;
use Newspack\Saved_Stories_Sharing;
use Newspack\WooCommerce_My_Account;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../../mocks/wc-account-menu-items.php';
require_once __DIR__ . '/../../mocks/jetpack-mock.php';
require_once __DIR__ . '/../../mocks/co-authors-plus-mocks.php';

/**
 * Test the Saved stories page.
 *
 * @group saved-stories
 */
class Newspack_Test_My_Account_Saved_Stories extends WP_UnitTestCase {
	/**
	 * The menu WooCommerce builds before Newspack's filters run.
	 */
	const MENU = [
		'dashboard'       => 'Dashboard',
		'edit-account'    => 'Account details',
		'newsletters'     => 'Newsletters',
		'customer-logout' => 'Log out',
	];

	/**
	 * Reader.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * A verified reader, signed in.
	 */
	public function set_up() {
		parent::set_up();
		$this->reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $this->reader_id, Reader_Activation::READER, true );
		update_user_meta( $this->reader_id, Reader_Activation::EMAIL_VERIFIED, true );
		wp_set_current_user( $this->reader_id );
		My_Account_Donations::reset_cache();
		My_Account_Overview::reset_cache();
		My_Account_Saved_Stories::reset_cache();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		Jetpack::$test_active_modules = [];
		Reader_Activation::update_setting( My_Account_Overview::SETTING, false );
		remove_all_filters( 'newspack_test_wc_account_menu_items' );
		$_GET = [];
		wp_set_current_user( 0 );
		My_Account_Donations::reset_cache();
		My_Account_Overview::reset_cache();
		parent::tear_down();
	}

	/**
	 * Turn the button on, as a publisher does in Jetpack.
	 */
	private function enable_button(): void {
		Jetpack::$test_active_modules = [ 'sharedaddy' ];
		update_option( 'sharing-services', [ 'visible' => [ Saved_Stories_Sharing::SERVICE ] ] );
	}

	/**
	 * The reader's menu, through Newspack's own filters.
	 *
	 * @param array $menu Menu to start from.
	 * @return string[]
	 */
	private function menu( array $menu = self::MENU ): array {
		$menu = My_Account_Donations::add_menu_item( $menu );
		$menu = My_Account_Saved_Stories::add_menu_item( $menu );
		$menu = WooCommerce_My_Account::my_account_menu_items( $menu );
		return My_Account_UI_V1::my_account_menu_items( $menu );
	}

	/**
	 * Save new stories.
	 *
	 * @param int $number How many.
	 * @return int[] Story IDs, oldest saved first.
	 */
	private function save_stories( int $number ): array {
		$ids = self::factory()->post->create_many( $number );
		foreach ( $ids as $index => $id ) {
			Saved_Stories::save( $this->reader_id, $id, 1000 + $index );
		}
		return $ids;
	}

	/**
	 * Render the page.
	 *
	 * @return string
	 */
	private function render(): string {
		My_Account_Saved_Stories::reset_cache();
		ob_start();
		My_Account_Saved_Stories::render();
		return ob_get_clean() . My_Account_Saved_Stories::add_sort_menu( '', My_Account_Saved_Stories::ENDPOINT );
	}

	/**
	 * The page shows while the button is on, and after that for readers who have stories.
	 */
	public function test_menu_item_stays_for_readers_with_stories() {
		$this->assertArrayNotHasKey( 'saved-stories', $this->menu() );
		$this->enable_button();
		$this->assertSame( 'Saved stories', $this->menu()['saved-stories'] );

		update_option( 'sharing-services', [ 'visible' => [] ] );
		$this->assertArrayNotHasKey( 'saved-stories', $this->menu() );
		$this->save_stories( 1 );
		$this->assertArrayHasKey( 'saved-stories', $this->menu() );
	}

	/**
	 * It comes directly after Newsletters, whether the Overview is on or off.
	 */
	public function test_menu_item_follows_newsletters() {
		$this->enable_button();
		$this->assertSame( [ 'edit-account', 'newsletters', 'saved-stories' ], array_keys( $this->menu() ) );

		$without_newsletters = self::MENU;
		unset( $without_newsletters['newsletters'] );
		$this->assertSame( [ 'edit-account', 'saved-stories' ], array_keys( $this->menu( $without_newsletters ) ) );

		Reader_Activation::update_setting( My_Account_Overview::SETTING, true );
		$this->assertSame( [ 'dashboard', 'newsletters', 'saved-stories', 'edit-account' ], array_keys( $this->menu() ) );
	}

	/**
	 * Donations and Subscriptions follow it.
	 */
	public function test_menu_item_comes_before_donations() {
		$items = [
			'edit-account'  => 'Account settings',
			'newsletters'   => 'Newsletters',
			'donations'     => 'Donations',
			'subscriptions' => 'Subscriptions',
			'saved-stories' => 'Saved stories',
		];
		$this->assertSame(
			[ 'edit-account', 'newsletters', 'saved-stories', 'donations', 'subscriptions' ],
			array_keys( My_Account_Saved_Stories::position_menu_item( $items ) )
		);
	}

	/**
	 * An unverified reader still sees only Account settings.
	 */
	public function test_unverified_reader_has_no_item() {
		$this->enable_button();
		update_user_meta( $this->reader_id, Reader_Activation::EMAIL_VERIFIED, false );
		$this->assertSame( [ 'edit-account' ], array_keys( $this->menu() ) );
	}

	/**
	 * A reader who must verify their email sees none of the page, its title and sort menu included.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unverified_reader_sees_no_page() {
		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stand-in for WooCommerce's query object, isolated to a separate process.
			'function WC() {
				return (object) [
					"query" => new class() {
						public function get_current_endpoint() {
							return "saved-stories";
						}
					},
				];
			}'
		);
		$GLOBALS['subscriptions_database'] = [];
		$this->save_stories( 2 );
		add_filter( 'newspack_test_wc_account_menu_items', fn( $menu ) => $menu + [ 'saved-stories' => 'Saved stories' ] );
		My_Account_Saved_Stories::register_hooks();
		$content = function () {
			remove_all_actions( 'woocommerce_account_content' );
			add_action( 'woocommerce_account_content', [ My_Account_UI_V1::class, 'render_page_title' ], 1 );
			add_action( 'woocommerce_account_content', fn() => do_action( 'woocommerce_account_' . My_Account_Saved_Stories::ENDPOINT . '_endpoint', '' ) );
			WooCommerce_My_Account::restrict_account_content();
			ob_start();
			do_action( 'woocommerce_account_content' );
			return ob_get_clean();
		};
		$html    = $content();
		$this->assertStringContainsString( 'data-saved-stories-sort', $html );
		$this->assertStringContainsString( 'data-story-id', $html );

		update_user_meta( $this->reader_id, Reader_Activation::EMAIL_VERIFIED, false );
		$html = $content();
		$this->assertNotSame( '', trim( $html ) );
		$this->assertStringNotContainsString( 'data-saved-stories', $html );
		$this->assertStringNotContainsString( 'data-story-id', $html );
	}

	/**
	 * A reader who doesn't have the page goes to My Account, and one who has it stays.
	 */
	public function test_reader_without_the_page_is_sent_to_my_account() {
		global $wp;
		$GLOBALS['newspack_test_is_account_page']             = true;
		$wp->query_vars[ My_Account_Saved_Stories::ENDPOINT ] = '';

		$location = null;
		$capture  = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new Exception( 'redirect_intercepted' );
		};
		$hosts    = fn( $allowed ) => array_merge( $allowed, [ 'example.com' ] );
		$visit    = function () use ( &$location ) {
			$location = null;
			try {
				My_Account_Saved_Stories::redirect_hidden_endpoint();
			} catch ( Exception $e ) {
				unset( $e );
			}
			return $location;
		};
		add_filter( 'wp_redirect', $capture, 1 );
		add_filter( 'allowed_redirect_hosts', $hosts );
		$without_the_page = $visit();
		$this->save_stories( 1 );
		$with_the_page = $visit();
		remove_filter( 'wp_redirect', $capture, 1 );
		remove_filter( 'allowed_redirect_hosts', $hosts );
		unset( $GLOBALS['newspack_test_is_account_page'], $wp->query_vars[ My_Account_Saved_Stories::ENDPOINT ] );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $without_the_page );
		$this->assertNull( $with_the_page );
	}

	/**
	 * The publisher's name for the page replaces the default everywhere readers see it.
	 */
	public function test_publishers_page_name_replaces_the_default() {
		$this->enable_button();
		$this->assertSame( 'Saved stories', $this->menu()['saved-stories'] );
		$this->assertSame( 'Removed from Saved stories.', Saved_Stories_Sharing::get_messages()['removed'] );
		$this->assertSame( 'Added to Saved stories.', Saved_Stories_Sharing::get_messages()['saved'] );

		$this->set_display( [ My_Account_Saved_Stories::SETTING_NAME => 'Read later' ] );
		$this->assertSame( 'Read later', $this->menu()['saved-stories'] );
		$this->assertSame( 'Read later', My_Account_Saved_Stories::get_title() );
		$this->assertSame( 'Removed from Read later.', Saved_Stories_Sharing::get_messages()['removed'] );
		$this->assertSame( 'Added to Read later.', Saved_Stories_Sharing::get_messages()['saved'] );

		$this->set_display( [ My_Account_Saved_Stories::SETTING_NAME => '   ' ] );
		$this->assertSame( 'Saved stories', My_Account_Saved_Stories::get_title() );
	}

	/**
	 * The name is short plain text, escaped where it is printed.
	 */
	public function test_page_name_is_plain_text() {
		$this->set_display( [ My_Account_Saved_Stories::SETTING_NAME => 'Q&A <script>alert(1)</script><b>picks</b>' ] );
		$name = My_Account_Saved_Stories::get_title();
		$this->assertSame( 'Q&A picks', $name );
		$this->assertSame( 'Q&amp;A picks', My_Account_Saved_Stories::get_overview_card( $this->reader_id, $name )['title'] );
		$this->assertSame( 'Removed from Q&A picks.', Saved_Stories_Sharing::get_messages()['removed'] );

		$this->set_display( [ My_Account_Saved_Stories::SETTING_NAME => str_repeat( 'é', 60 ) ] );
		$this->assertSame( str_repeat( 'é', 40 ), My_Account_Saved_Stories::get_title() );
	}

	/**
	 * The publisher's words replace the button's, each on its own, and assistive technology
	 * hears a name that starts with what the button says.
	 */
	public function test_button_takes_the_publishers_words() {
		$defaults = [
			'save'       => 'Save',
			'saved'      => 'Saved',
			'save_name'  => 'Save this story',
			'saved_name' => 'Saved story',
		];
		$this->assertSame( $defaults, Saved_Stories_Sharing::get_button_labels() );

		$this->set_display( [ My_Account_Saved_Stories::SETTING_SAVE_LABEL => 'Bookmark' ] );
		$only_save = [
			'save'      => 'Bookmark',
			'save_name' => 'Bookmark',
		];
		$this->assertSame( array_merge( $defaults, $only_save ), Saved_Stories_Sharing::get_button_labels() );

		$this->set_display(
			[
				My_Account_Saved_Stories::SETTING_SAVE_LABEL  => '  ',
				My_Account_Saved_Stories::SETTING_SAVED_LABEL => 'Bookmarked',
			]
		);
		$only_saved = [
			'saved'      => 'Bookmarked',
			'saved_name' => 'Bookmarked',
		];
		$this->assertSame( array_merge( $defaults, $only_saved ), Saved_Stories_Sharing::get_button_labels() );
	}

	/**
	 * The sentences that say how to save a story, Jetpack's settings and the editor use the
	 * button's own words, escaped where they are printed.
	 */
	public function test_everything_that_names_the_button_follows_its_words() {
		$this->enable_button();
		$this->set_display( [ My_Account_Saved_Stories::SETTING_SAVE_LABEL => 'Keep "Q&A" <b>now</b>' ] );
		$words = 'Keep "Q&A" now';
		$this->assertStringContainsString( 'Select Keep &quot;Q&amp;A&quot; now on a story to keep it here for later.', $this->render() );
		$this->assertSame( [ 'Select Keep &quot;Q&amp;A&quot; now on a story to read it later.' ], My_Account_Saved_Stories::get_overview_card( $this->reader_id, 'Saved stories' )['lines'] );
		$this->assertSame( $words, Saved_Stories_Sharing::get_editor_data()['label'] );
		$this->assertSame( $words . "\u{2060}", Saved_Stories_Sharing::get_settings_name() );
		ob_start();
		Saved_Stories_Sharing::print_icon_template();
		$template = new WP_HTML_Tag_Processor( ob_get_clean() );
		$template->next_tag( 'template' );
		$this->assertSame( Saved_Stories_Sharing::get_settings_name(), $template->get_attribute( 'data-service-name' ) );

		$this->set_display( [ My_Account_Saved_Stories::SETTING_SAVE_LABEL => str_repeat( 'é', 30 ) ] );
		$this->assertSame( str_repeat( 'é', 20 ), Saved_Stories_Sharing::get_button_labels()['save'] );
	}

	/**
	 * The empty page's button takes the publisher's label and link, and never an unsafe one.
	 */
	public function test_empty_page_button_never_links_to_an_unsafe_url() {
		$this->set_display(
			[
				My_Account_Saved_Stories::SETTING_BUTTON_LABEL => 'News & views',
				My_Account_Saved_Stories::SETTING_BUTTON_URL   => '/latest/',
			]
		);
		$this->assertStringContainsString( 'href="/latest/">News &amp; views</a>', $this->render() );

		$this->set_display( [ My_Account_Saved_Stories::SETTING_BUTTON_URL => 'https://example.test/news?a=1&b=2' ] );
		$this->assertSame( 'https://example.test/news?a=1&b=2', My_Account_Saved_Stories::get_empty_button()['url'] );

		foreach ( [ 'javascript:alert(1)', 'data:text/html,x', 'mailto:a@example.test' ] as $unsafe ) {
			$this->set_display( [ My_Account_Saved_Stories::SETTING_BUTTON_URL => $unsafe ] );
			$this->assertSame( home_url( '/' ), My_Account_Saved_Stories::get_empty_button()['url'], $unsafe );
		}
	}

	/**
	 * The page opens at its own URL, and a stray `saved` in the query string does nothing.
	 */
	public function test_only_the_pages_own_url_opens_it() {
		$this->assertSame( [ 'saved-stories' => 'saved' ], My_Account_Saved_Stories::add_query_var( [] ) );
		$request = function ( string $matched_query, string $value ) {
			$wp                = new WP();
			$wp->matched_query = $matched_query;
			$wp->query_vars    = [
				'pagename'      => 'my-account',
				'saved'         => $value,
				'saved-stories' => $value,
			];
			My_Account_Saved_Stories::ignore_stray_query_var( $wp );
			return array_keys( $wp->query_vars );
		};
		$all     = [ 'pagename', 'saved', 'saved-stories' ];
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertSame( $all, $request( 'pagename=my-account&saved=', '' ) );
		$this->assertSame( [ 'pagename' ], $request( 'pagename=my-account', '1' ) );
		$this->assertSame( [ 'pagename' ], $request( 'pagename=my-account', '' ) );

		$this->set_permalink_structure( '' );
		$this->assertSame( $all, $request( '', '' ) );
		$this->assertSame( [ 'pagename' ], $request( '', '1' ) );
	}

	/**
	 * A page of the site's own whose slug is `saved` still opens, unless it is under My Account.
	 */
	public function test_a_child_page_called_saved_still_opens() {
		$this->set_permalink_structure( '/%postname%/' );
		$create  = fn( $slug, $parent_id = 0 ) => self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_parent' => $parent_id,
			]
		);
		$guides  = $create( 'guides' );
		$account = $create( 'my-account' );
		$child   = $create( 'saved', $guides );
		$create( 'winter', $child );
		$create( 'tips', $guides );
		$create( 'saved', $account );
		update_option( 'woocommerce_myaccount_page_id', $account );
		$request = function ( string $page, string $value = '' ) {
			$wp                = new WP();
			$wp->request       = trim( "fr/$page/saved/$value", '/' );
			$wp->matched_query = 'pagename=' . rawurlencode( $page ) . '&saved=' . rawurlencode( $value );
			$wp->query_vars    = [
				'pagename'      => $page,
				'saved'         => $value,
				'saved-stories' => $value,
			];
			My_Account_Saved_Stories::ignore_stray_query_var( $wp );
			return $wp->query_vars;
		};
		$this->assertSame( [ 'pagename' => 'guides/saved' ], $request( 'guides' ), 'The language in the URL is not part of the path.' );
		$this->assertSame( [ 'pagename' => 'guides/saved/winter' ], $request( 'guides', 'winter' ) );
		$second_part = [
			'pagename' => 'guides/saved',
			'page'     => '2',
		];
		$this->assertSame( $second_part, $request( 'guides', '2' ) );
		$this->assertSame( 'guides', $request( 'guides', 'missing' )['pagename'] );
		$this->assertSame( 'guides/tips', $request( 'guides/tips' )['pagename'], 'There is no page at guides/tips/saved.' );
		$this->assertSame( 'my-account', $request( 'my-account' )['pagename'] );
		$this->assertArrayHasKey( 'saved-stories', $request( 'my-account' ) );
	}

	/**
	 * The Overview has a card for the page when the menu does.
	 */
	public function test_overview_card_follows_the_menu() {
		$menu = [ 'edit-account' => 'Account settings' ];
		add_filter(
			'newspack_test_wc_account_menu_items',
			function () use ( &$menu ) {
				return $menu;
			}
		);
		$this->assertSame( [ 'account' ], array_column( My_Account_Overview::get_cards( $this->reader_id ), 'key' ) );

		My_Account_Overview::reset_cache();
		$menu['saved-stories'] = 'Saved stories';
		$this->assertSame( [ 'saved-stories', 'account' ], array_column( My_Account_Overview::get_cards( $this->reader_id ), 'key' ) );

		$story = self::factory()->post->create( [ 'post_title' => 'Bridge <em>reopens</em>' ] );
		Saved_Stories::save( $this->reader_id, $story );
		$this->assertSame( [ 'Last saved: Bridge reopens' ], My_Account_Overview::get_cards( $this->reader_id )[0]['lines'] );
	}

	/**
	 * The page lists 20 stories, newest first, and links to more.
	 */
	public function test_page_lists_twenty_stories_and_links_to_more() {
		$ids  = $this->save_stories( 22 );
		$html = $this->render();
		$this->assertSame( 20, substr_count( $html, 'data-story-id=' ) );
		$this->assertStringContainsString( 'data-story-id="' . $ids[21] . '"', $html );
		$this->assertStringNotContainsString( 'data-story-id="' . $ids[1] . '"', $html );
		$this->assertStringContainsString( 'data-saved-stories-more', $html );
		$this->assertStringContainsString( 'data-saved-stories-empty tabindex="-1" hidden', $html );

		$_GET['saved_order'] = 'oldest';
		$_GET['saved_show']  = '40';
		$html                = $this->render();
		$this->assertSame( 22, substr_count( $html, 'data-story-id=' ) );
		$this->assertLessThan( strpos( $html, 'data-story-id="' . $ids[21] . '"' ), strpos( $html, 'data-story-id="' . $ids[0] . '"' ) );
		$this->assertStringNotContainsString( 'data-saved-stories-more', $html );
	}

	/**
	 * One story needs no sort menu, and an empty list says how to fill it.
	 */
	public function test_sort_menu_hides_for_one_story() {
		$this->enable_button();
		$html = $this->render();
		$this->assertStringContainsString( 'data-saved-stories-list hidden', $html );
		$this->assertStringContainsString( 'Nothing saved', $html );
		$this->assertStringContainsString( 'href="' . home_url( '/' ) . '">Start reading</a>', $html );
		$this->assertStringContainsString( 'Select Save on a story', $html );

		$this->save_stories( 1 );
		$html = $this->render();
		$this->assertStringContainsString( 'data-saved-stories-sort hidden', $html );
		$this->assertStringNotContainsString( 'data-saved-stories-list hidden', $html );
	}

	/**
	 * Create a user to credit a story to.
	 *
	 * @param string $name Display name.
	 * @return int
	 */
	private function create_author( string $name ): int {
		return self::factory()->user->create( [ 'display_name' => $name ] );
	}

	/**
	 * Change how the page looks.
	 *
	 * @param array $settings Values, keyed by setting.
	 */
	private function set_display( array $settings ): void {
		foreach ( $settings as $key => $value ) {
			Reader_Activation::update_setting( $key, $value );
		}
	}

	/**
	 * The settings have defaults, keep to the values they offer, and store checkboxes as flags.
	 */
	public function test_settings_keep_to_the_values_they_offer() {
		$defaults = [
			'image_side' => 'end',
			'image_size' => 'small',
			'excerpt'    => false,
			'author'     => false,
			'avatar'     => false,
		];
		$this->assertSame( $defaults, My_Account_Saved_Stories::get_display() );

		$this->set_display(
			[
				My_Account_Saved_Stories::SETTING_IMAGE_POSITION => 'top',
				My_Account_Saved_Stories::SETTING_IMAGE_SIZE => 'huge',
				My_Account_Saved_Stories::SETTING_EXCERPT => 'false',
			]
		);
		$this->assertSame( $defaults, My_Account_Saved_Stories::get_display() );

		$this->set_display(
			[
				My_Account_Saved_Stories::SETTING_IMAGE_POSITION => 'left',
				My_Account_Saved_Stories::SETTING_IMAGE_SIZE => 'large',
				My_Account_Saved_Stories::SETTING_EXCERPT => true,
				My_Account_Saved_Stories::SETTING_AUTHOR  => true,
				My_Account_Saved_Stories::SETTING_AUTHOR_AVATAR => true,
			]
		);
		$this->assertSame(
			[
				'image_side' => 'start',
				'image_size' => 'large',
				'excerpt'    => true,
				'author'     => true,
				'avatar'     => true,
			],
			My_Account_Saved_Stories::get_display()
		);
	}

	/**
	 * Avatars need Show Author, and avatars on site-wide. Neither changes the stored choice.
	 */
	public function test_avatar_depends_on_author_and_site() {
		$this->set_display(
			[
				My_Account_Saved_Stories::SETTING_AUTHOR => false,
				My_Account_Saved_Stories::SETTING_AUTHOR_AVATAR => true,
			]
		);
		$this->assertFalse( My_Account_Saved_Stories::get_display()['avatar'] );
		$this->set_display( [ My_Account_Saved_Stories::SETTING_AUTHOR => true ] );
		$this->assertTrue( My_Account_Saved_Stories::get_display()['avatar'] );
		update_option( 'show_avatars', 0 );
		$this->assertFalse( My_Account_Saved_Stories::get_display()['avatar'] );
	}

	/**
	 * Each option adds its part of the row, and none of them shows by default.
	 */
	public function test_row_follows_the_settings() {
		$story = self::factory()->post->create(
			[
				'post_author'  => $this->create_author( 'Maren Holloway' ),
				'post_excerpt' => 'A dock for kayakers.',
			]
		);
		$row   = fn() => My_Account_Saved_Stories::get_row_html( Saved_Stories::get_story_data( get_post( $story ), 1000, My_Account_Saved_Stories::get_story_parts() ) );
		$html  = $row();
		$this->assertStringNotContainsString( 'Maren Holloway', $html );
		$this->assertStringNotContainsString( 'A dock for kayakers.', $html );
		$this->assertStringNotContainsString( '<img', $html );

		$this->set_display(
			[
				My_Account_Saved_Stories::SETTING_EXCERPT => true,
				My_Account_Saved_Stories::SETTING_AUTHOR  => true,
			]
		);
		$html = $row();
		$text = preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ) ) );
		$this->assertStringContainsString( 'By Maren Holloway · Saved', $text );
		$this->assertStringContainsString( 'A dock for kayakers.', $html );
		$this->assertStringNotContainsString( '<img', $html );

		$this->set_display( [ My_Account_Saved_Stories::SETTING_AUTHOR_AVATAR => true ] );
		$this->assertSame( 1, substr_count( $row(), 'alt=""' ) );
	}

	/**
	 * The page builds a story's byline, avatars and excerpt only to show them, and the
	 * Overview never does.
	 */
	public function test_only_what_shows_is_built() {
		wp_update_post(
			[
				'ID'           => $this->save_stories( 1 )[0],
				'post_excerpt' => '',
			]
		);
		$built = [];
		$spy   = function ( $value ) use ( &$built ) {
			$built[] = current_filter();
			return $value;
		};
		add_filter( Byline_Sponsors::FILTER, $spy );
		add_filter( 'newspack_post_has_restrictions', $spy );
		$built_by = function ( callable $show ) use ( &$built ) {
			$built = [];
			$show();
			return array_values( array_unique( $built ) );
		};
		$page     = fn() => $this->render();

		$by_default = $built_by( $page );
		$this->set_display( [ My_Account_Saved_Stories::SETTING_EXCERPT => true ] );
		$with_excerpt = $built_by( $page );
		$this->set_display( [ My_Account_Saved_Stories::SETTING_AUTHOR => true ] );
		$with_both   = $built_by( $page );
		$by_overview = $built_by( fn() => My_Account_Saved_Stories::get_overview_card( $this->reader_id, 'Saved stories' ) );
		remove_filter( Byline_Sponsors::FILTER, $spy );
		remove_filter( 'newspack_post_has_restrictions', $spy );
		$this->assertSame( [], $by_default );
		$this->assertSame( [ 'newspack_post_has_restrictions' ], $with_excerpt );
		$this->assertEqualsCanonicalizing( [ Byline_Sponsors::FILTER, 'newspack_post_has_restrictions' ], $with_both );
		$this->assertSame( [], $by_overview );
	}

	/**
	 * The browser can pick the image's size: the row keeps its srcset and sizes.
	 */
	public function test_row_image_is_responsive() {
		[ $story ] = $this->save_stories( 1 );
		set_post_thumbnail( $story, self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $story ) );
		$image = new WP_HTML_Tag_Processor( $this->render() );
		$this->assertTrue( $image->next_tag( 'img' ) );
		$this->assertNotEmpty( $image->get_attribute( 'srcset' ) );
		$this->assertStringEndsWith( '96px', $image->get_attribute( 'sizes' ) );
	}

	/**
	 * A custom byline decides whom the row credits: its wording, and an avatar for each
	 * author it names.
	 */
	public function test_custom_byline_decides_who_is_credited() {
		$names = [ 'Maren Holloway', 'Theo Vance', 'Priya Natarajan' ];
		$tags  = array_map( fn( $name ) => sprintf( '[Author id=%d]%s[/Author]', $this->create_author( $name ), $name ), $names );
		$story = self::factory()->post->create( [ 'post_author' => $this->create_author( 'Not Credited' ) ] );
		update_post_meta( $story, Bylines::META_KEY_ACTIVE, true );
		update_post_meta( $story, Bylines::META_KEY_BYLINE, "Reported by $tags[0], $tags[1] and $tags[2]" );
		$data = Saved_Stories::get_story_data( get_post( $story ), 1000, [ 'byline', 'avatars', 'excerpt' ] );
		$this->assertSame( 'Reported by Maren Holloway, Theo Vance and Priya Natarajan', $data['byline'] );
		$this->assertCount( 3, $data['avatars'] );
	}

	/**
	 * Every author from Co-Authors Plus is credited, guests included.
	 */
	public function test_every_coauthor_is_credited() {
		$guest                          = (object) [
			'ID'            => 987654,
			'type'          => 'guest-author',
			'display_name'  => 'Guest Writer',
			'user_nicename' => 'guest-writer',
		];
		$GLOBALS['_test_cap_coauthors'] = [
			get_userdata( $this->create_author( 'Maren Holloway' ) ),
			get_userdata( $this->create_author( 'Theo Vance' ) ),
			$guest,
		];
		$asked_as_guest                 = [];
		$record                         = function ( $args, $id ) use ( &$asked_as_guest ) {
			if ( 'guest-user' === ( $args['user_type'] ?? '' ) ) {
				$asked_as_guest[] = $id;
			}
			$args['url'] = 'https://example.test/' . $id . '.png';
			return $args;
		};
		add_filter( 'pre_get_avatar_data', $record, 99, 2 );
		$data = Saved_Stories::get_story_data( get_post( self::factory()->post->create() ), 1000, [ 'byline', 'avatars', 'excerpt' ] );
		remove_filter( 'pre_get_avatar_data', $record, 99 );
		unset( $GLOBALS['_test_cap_coauthors'] );
		$this->assertSame( 'By Maren Holloway, Theo Vance and Guest Writer', $data['byline'] );
		$this->assertCount( 3, $data['avatars'] );
		$this->assertSame( [ 987654 ], $asked_as_guest );
	}

	/**
	 * A sponsor that takes the authors' place on the story takes it here too.
	 */
	public function test_sponsor_replaces_the_authors() {
		$story        = self::factory()->post->create( [ 'post_author' => $this->create_author( 'Not Credited' ) ] );
		$show_authors = false;
		$sponsor      = function () use ( &$show_authors ) {
			return [
				'show_authors' => $show_authors,
				'sponsors'     => [
					[
						'name'   => 'Riverbend Hardware',
						'byline' => 'Sponsored by',
					],
				],
			];
		};
		add_filter( Byline_Sponsors::FILTER, $sponsor );
		$replaced     = Saved_Stories::get_story_data( get_post( $story ), 1000, [ 'byline', 'avatars', 'excerpt' ] );
		$show_authors = true;
		$beside       = Saved_Stories::get_story_data( get_post( $story ), 1000, [ 'byline', 'avatars', 'excerpt' ] );
		remove_filter( Byline_Sponsors::FILTER, $sponsor );
		$this->assertSame( [ 'Sponsored by Riverbend Hardware', [] ], [ $replaced['byline'], $replaced['avatars'] ] );
		$this->assertSame( 'By Not Credited · Sponsored by Riverbend Hardware', $beside['byline'] );
		$this->assertCount( 1, $beside['avatars'] );
	}

	/**
	 * Store rewrite rules, and load a page.
	 *
	 * @param array $rules Rules.
	 * @return int How many times loading it flushed the rules.
	 */
	private function count_flushes( array $rules ): int {
		update_option( 'rewrite_rules', $rules );
		$flushes = 0;
		$count   = function ( $new_rules ) use ( &$flushes ) {
			$flushes++;
			return $new_rules;
		};
		add_filter( 'rewrite_rules_array', $count );
		My_Account_Saved_Stories::maybe_flush_rewrite_rules();
		remove_filter( 'rewrite_rules_array', $count );
		return $flushes;
	}

	/**
	 * A site that has just updated gets the page's rewrite rule from one request: neither a
	 * request racing it nor a later page load flushes again.
	 */
	public function test_rewrite_rule_is_added_once() {
		global $wp_rewrite;
		$this->set_permalink_structure( '/%postname%/' );
		add_rewrite_endpoint( My_Account_Saved_Stories::SLUG, EP_PAGES );
		$old_rules = [ 'old/?$' => 'index.php?old=1' ];
		$first     = $this->count_flushes( $old_rules );
		$new_rules = (array) get_option( 'rewrite_rules' );
		$racing    = $this->count_flushes( $old_rules );
		update_option( 'newspack_my_account_saved_stories_rewrite_flush', time() - 11 * MINUTE_IN_SECONDS );
		$later = $this->count_flushes( $new_rules );

		$wp_rewrite->endpoints = array_values( array_filter( $wp_rewrite->endpoints, fn( $endpoint ) => My_Account_Saved_Stories::SLUG !== $endpoint[1] ) );
		$this->assertSame( 1, $first );
		$this->assertNotEmpty( preg_grep( '#/saved\(#', array_keys( $new_rules ) ) );
		$this->assertSame( 0, $racing );
		$this->assertSame( 0, $later );
	}
}
