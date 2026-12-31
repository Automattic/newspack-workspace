<?php
/**
 * What a newsletter link opens: the story it points to, and a story behind paid
 * access only when the newsletter is premium.
 *
 * @package Newspack\Tests\Content_Gate
 */

// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE, WordPress.Security.ValidatedSanitizedInput

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Content_Gate_Advanced_Settings;
use Newspack\Content_Restriction_Control;
use Newspack\Newsletters\Subscription_List;
use Newspack\Newsletters\Subscription_Lists;
use Newspack\Newsletters_Access;

/**
 * Tests for the grants a newsletter link hands out.
 *
 * @group newsletter-link-bypass
 */
class Test_Newsletter_Link_Bypass extends \WP_UnitTestCase {

	/**
	 * Category whose posts ask readers to register.
	 *
	 * @var int
	 */
	private $registration_category;

	/**
	 * Category whose posts are behind paid access.
	 *
	 * @var int
	 */
	private $paid_category;

	/**
	 * Load the newsletter list stubs and turn gating on.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-namespaced-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		if ( ! post_type_exists( Subscription_Lists::CPT ) ) {
			register_post_type( Subscription_Lists::CPT );
		}
	}

	/**
	 * A site with a registration wall, a paywall, and one premium newsletter list
	 * of each shape: a whole ESP list, a group within a free audience, and an audience
	 * that also has a free group.
	 */
	public function set_up() {
		parent::set_up();
		$this->reset_restriction_cache();
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 1, false );
		Content_Gate_Advanced_Settings::reset_cache();
		Newsletters_Access::init();
		// Refusing the redirect keeps the handler from exiting the test run.
		add_filter( 'wp_redirect', '__return_false' );

		$this->registration_category = self::factory()->category->create();
		$this->paid_category         = self::factory()->category->create();
		$this->create_list( 'free-list' );
		$this->create_list( 'audience' );
		$this->create_list( 'group-free-audience' );
		$this->create_list( 'group-free-premium_audience' );
		$premium_lists = array_map( [ $this, 'create_list' ], [ 'premium-list', 'group-premium-audience', 'premium_audience' ] );

		$this->create_gate( 'category', [ $this->registration_category ], false );
		$this->create_gate( 'category', [ $this->paid_category ], true );
		$this->create_gate( 'newsletters', $premium_lists, true );
	}

	/**
	 * Clean up state that outlives the database rollback.
	 */
	public function tear_down() {
		remove_all_filters( 'newspack_reader_activation_enabled' );
		remove_all_filters( 'newspack_newsletters_access_is_valid_send_list_id' );
		remove_filter( 'wp_redirect', '__return_false' );
		delete_option( 'newspack_content_gate_newsletter_link_bypass_enabled' );
		Content_Gate_Advanced_Settings::reset_cache();
		delete_transient( 'newspack_nl_access_list_' . md5( 'premium-list' ) );
		unset( $_GET[ Newsletters_Access::QUERY_PARAM ], $_GET['utm_medium'], $_GET['utm_source'] );
		$_COOKIE = [];
		$this->reset_restriction_cache();
		parent::tear_down();
	}

	/**
	 * Clear the verdicts Content_Restriction_Control keeps for the request.
	 */
	private function reset_restriction_cache() {
		foreach ( [ 'post_gate_id_map', 'post_gate_layout_id_map', 'post_gates_map', 'term_descendants_map' ] as $cache_property ) {
			$reflection = new \ReflectionProperty( Content_Restriction_Control::class, $cache_property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, [] );
		}
		Content_Gate::flush_gates_cache();
	}

	/**
	 * Create a subscription list with the given ESP-side ID.
	 *
	 * @param string $remote_id ESP-side ID.
	 *
	 * @return int List post ID.
	 */
	private function create_list( $remote_id ) {
		$list_id = self::factory()->post->create( [ 'post_type' => Subscription_Lists::CPT ] );
		update_post_meta( $list_id, Subscription_List::REMOTE_ID_META, $remote_id );
		return $list_id;
	}

	/**
	 * Create a gate over a taxonomy's terms, or over newsletter lists.
	 *
	 * @param string $rule  Content rule slug.
	 * @param int[]  $value Term or list IDs.
	 * @param bool   $paid  Whether it asks for a subscription rather than registration.
	 */
	private function create_gate( $rule, $value, $paid ) {
		$is_newsletter = 'newsletters' === $rule;
		$gate_id       = Content_Gate::create_gate(
			[
				'title'         => 'Gate',
				'is_newsletter' => $is_newsletter,
			]
		);
		if ( $is_newsletter ) {
			update_post_meta( $gate_id, 'is_newsletter', true );
		}
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'status'        => 'publish',
				'content_rules' => [
					[
						'slug'  => $rule,
						'value' => $value,
					],
				],
				'registration'  => [ 'active' => ! $paid ],
				'custom_access' => [
					'active'       => $paid,
					'access_rules' => $paid ? [
						[
							[
								'slug'  => 'subscription',
								'value' => [ 50 ],
							],
						],
					] : [],
				],
			]
		);
		$this->reset_restriction_cache();
	}

	/**
	 * Create a story in a gated category.
	 *
	 * @param int $category Category ID.
	 *
	 * @return int Post ID.
	 */
	private function create_story( $category ) {
		return self::factory()->post->create( [ 'post_category' => [ $category ] ] );
	}

	/**
	 * Create a newsletter that was sent and links the given stories.
	 *
	 * @param int[]  $stories    Post IDs.
	 * @param string $list_id    ESP list it was sent to.
	 * @param string $sublist_id ESP sublist it was narrowed to, if any.
	 *
	 * @return int Newsletter post ID.
	 */
	private function send_newsletter( $stories, $list_id, $sublist_id = '' ) {
		$newsletter_id = self::factory()->post->create( [ 'post_type' => 'newspack_nl_cpt' ] );
		update_post_meta( $newsletter_id, 'newsletter_sent', time() );
		update_post_meta( $newsletter_id, 'send_list_id', $list_id );
		update_post_meta( $newsletter_id, 'send_sublist_id', $sublist_id );
		$html = '';
		foreach ( $stories as $story ) {
			$html .= '<a href="' . esc_url( get_permalink( $story ) ) . '">Read</a>';
		}
		update_post_meta( $newsletter_id, 'newspack_email_html', $html );
		return $newsletter_id;
	}

	/**
	 * Arrive on a story from a newsletter's signed link.
	 *
	 * @param int $newsletter_id Newsletter post ID.
	 * @param int $story         Post ID.
	 */
	private function click( $newsletter_id, $story ) {
		$this->go_to( add_query_arg( Newsletters_Access::QUERY_PARAM, Newsletters_Access::sign( $newsletter_id ), get_permalink( $story ) ) );
	}

	/**
	 * Arrive on a story with only the unsigned UTM params the premium list's links carry.
	 *
	 * @param int $story Post ID.
	 */
	private function arrive_with_premium_utms( $story ) {
		add_filter( 'newspack_newsletters_access_is_valid_send_list_id', '__return_true' );
		$this->go_to(
			add_query_arg(
				[
					'utm_medium' => 'email',
					'utm_source' => 'premium-list',
				],
				get_permalink( $story )
			)
		);
	}

	/**
	 * A link opens its own story. A reader who opens several keeps each of them, and
	 * a link's signature opens nothing the newsletter doesn't link.
	 */
	public function test_a_link_opens_only_the_story_it_points_to() {
		$first      = $this->create_story( $this->registration_category );
		$second     = $this->create_story( $this->registration_category );
		$unlinked   = $this->create_story( $this->registration_category );
		$newsletter = $this->send_newsletter( [ $first, $second ], 'free-list' );

		$this->click( $newsletter, $first );
		$this->assertFalse( Content_Gate::is_post_restricted( $first ), 'The linked story opens.' );
		$this->assertTrue( Content_Gate::is_post_restricted( $second ), 'Another story in the same newsletter waits for its own click.' );

		$this->click( $newsletter, $second );
		$this->assertFalse( Content_Gate::is_post_restricted( $first ), 'The first story stays open.' );
		$this->assertFalse( Content_Gate::is_post_restricted( $second ), 'The second story opens too.' );

		$this->click( $newsletter, $unlinked );
		$this->assertTrue( Content_Gate::is_post_restricted( $unlinked ), 'A story the newsletter never linked stays gated.' );
	}

	/**
	 * The audience a newsletter was sent to, and whether that makes it premium.
	 *
	 * @return array[]
	 */
	public function audiences() {
		return [
			'free list'                            => [ 'free-list', '', false ],
			'premium list'                         => [ 'premium-list', '', true ],
			'free audience, no group'              => [ 'audience', '', false ],
			'free audience, free group'            => [ 'audience', 'free', false ],
			'free audience, premium group'         => [ 'audience', 'premium', true ],
			'premium audience, free group'         => [ 'premium_audience', 'free', false ],
			'premium audience, unlisted group'     => [ 'premium_audience', 'unlisted', true ],
			'other audience, same group ID'        => [ 'free-list', 'premium', false ],
			'no audience stored on the newsletter' => [ '', '', false ],
		];
	}

	/**
	 * Every newsletter opens a registration-walled story; only a premium one opens a
	 * paywalled story.
	 *
	 * @dataProvider audiences
	 *
	 * @param string $list_id    ESP list the newsletter was sent to.
	 * @param string $sublist_id ESP sublist it was narrowed to.
	 * @param bool   $is_premium Whether that audience is premium.
	 */
	public function test_only_a_premium_newsletter_opens_a_paywalled_story( $list_id, $sublist_id, $is_premium ) {
		$registration_story = $this->create_story( $this->registration_category );
		$paid_story         = $this->create_story( $this->paid_category );
		$newsletter         = $this->send_newsletter( [ $registration_story, $paid_story ], $list_id, $sublist_id );

		$this->click( $newsletter, $registration_story );
		$this->click( $newsletter, $paid_story );

		$this->assertFalse( Content_Gate::is_post_restricted( $registration_story ) );
		$this->assertSame( ! $is_premium, Content_Gate::is_post_restricted( $paid_story ) );
	}

	/**
	 * What the publisher marked as sent to paying readers, and which sends that covers.
	 *
	 * @return array[]
	 */
	public function paid_audiences() {
		return [
			'the segment itself'                     => [ [ 'mailchimp', 'audience', 'segment' ], 'audience', 'segment', true ],
			'the rest of the segment\'s audience'    => [ [ 'mailchimp', 'audience', 'segment' ], 'audience', '', false ],
			'another segment of the audience'        => [ [ 'mailchimp', 'audience', 'segment' ], 'audience', 'other', false ],
			'the same segment ID, other audience'    => [ [ 'mailchimp', 'audience', 'segment' ], 'free-list', 'segment', false ],
			'a whole audience'                       => [ [ 'mailchimp', 'audience', '' ], 'audience', '', true ],
			'a segment of a whole marked audience'   => [ [ 'mailchimp', 'audience', '' ], 'audience', 'segment', false ],
			'a segment that belongs to no one list'  => [ [ 'mailchimp', '', 'segment' ], 'free-list', 'segment', true ],
			'a provider the site no longer sends by' => [ [ 'active_campaign', 'audience', 'segment' ], 'audience', 'segment', false ],
			'a premium list nobody marked'           => [ [ 'mailchimp', 'audience', 'segment' ], 'premium-list', '', true ],
			'no audience stored on the newsletter'   => [ [ 'mailchimp', '', 'segment' ], '', 'segment', false ],
		];
	}

	/**
	 * A newsletter sent to an audience the publisher marked as paying opens a paywalled
	 * story, though no list for it is behind paid access. The mark covers exactly that
	 * audience, and newsletters sent before it was made.
	 *
	 * @dataProvider paid_audiences
	 *
	 * @param string[] $marked     Provider, list and sublist of the marked audience.
	 * @param string   $list_id    ESP list the newsletter was sent to.
	 * @param string   $sublist_id ESP sublist it was narrowed to.
	 * @param bool     $opens      Whether its link opens a paywalled story.
	 */
	public function test_a_newsletter_to_a_marked_audience_opens_a_paywalled_story( $marked, $list_id, $sublist_id, $opens ) {
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$paid_story = $this->create_story( $this->paid_category );
		$newsletter = $this->send_newsletter( [ $paid_story ], $list_id, $sublist_id );
		Content_Gate_Advanced_Settings::update_settings(
			[
				'newsletter_link_paid_audiences' => [
					[
						'provider'   => $marked[0],
						'list_id'    => $marked[1],
						'sublist_id' => $marked[2],
						'label'      => 'Members',
					],
				],
			]
		);

		$this->click( $newsletter, $paid_story );

		$this->assertSame( ! $opens, Content_Gate::is_post_restricted( $paid_story ) );
	}

	/**
	 * A linked story can go live after the newsletter goes out and its links are
	 * already cached. Its link works from then on.
	 */
	public function test_a_story_published_after_the_newsletter_opens() {
		$story      = $this->create_story( $this->registration_category );
		$newsletter = $this->send_newsletter( [ $story ], 'free-list' );
		$this->go_to( get_permalink( $story ) );
		// go_to() flushes the cache, so the links cached before the story went live
		// are put in place after it.
		wp_cache_set( $newsletter, [], Newsletters_Access::HREFS_CACHE_GROUP );

		$_GET[ Newsletters_Access::QUERY_PARAM ] = Newsletters_Access::sign( $newsletter );
		$this->assertSame( $story, Newsletters_Access::process_inbound_request( false )['post_id'] ?? 0 );
	}

	/**
	 * Another click on the same link starts the hour again.
	 *
	 * @testWith ["free-list"]
	 *           ["premium-list"]
	 *
	 * @param string $list_id ESP list the newsletter was sent to.
	 */
	public function test_another_click_renews_the_grant( $list_id ) {
		$story      = $this->create_story( $this->registration_category );
		$newsletter = $this->send_newsletter( [ $story ], $list_id );
		$this->click( $newsletter, $story );
		$name   = Newsletters_Access::get_cookie_name( $story );
		$level  = Newsletters_Access::get_grant_level( $story );
		$body   = get_current_blog_id() . "-$story-$level." . ( time() + MINUTE_IN_SECONDS );
		$ending = $body . '|' . hash_hmac( 'sha256', $body, wp_salt( Newsletters_Access::COOKIE_SALT_KEY ) );

		$_COOKIE[ $name ] = $ending;
		$this->click( $newsletter, $story );
		$this->assertNotSame( $ending, $_COOKIE[ $name ] );
		$this->assertSame( $level, Newsletters_Access::get_grant_level( $story ) );
	}

	/**
	 * Which plans restrict a story under WooCommerce Memberships, and whether a free
	 * newsletter's link opens it with "Require memberships in all plans" off and on.
	 *
	 * @return array[]
	 */
	public function membership_plans() {
		return [
			'sign-up plan'             => [ [ 'signup' ], true, true ],
			'paid plan'                => [ [ 'purchase' ], false, false ],
			'either plan'              => [ [ 'signup', 'purchase' ], true, false ],
			'sign-up plan, with delay' => [ [ 'signup-delayed' ], false, false ],
			'no plan explains it'      => [ [], false, false ],
		];
	}

	/**
	 * Under WooCommerce Memberships, a free newsletter's link opens a story that
	 * registering would open, and nothing else.
	 *
	 * @dataProvider membership_plans
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string[] $plans            Access method of each plan restricting the story.
	 * @param bool     $opens            Whether the link opens it when any plan is enough.
	 * @param bool     $opens_if_all_req Whether it opens when every plan is required.
	 */
	public function test_a_free_link_under_memberships( $plans, $opens, $opens_if_all_req ) {
		require dirname( __DIR__, 2 ) . '/mocks/wc-memberships-active-mock.php';
		$story = $this->create_story( $this->paid_category );
		$this->click( $this->send_newsletter( [ $story ], 'free-list' ), $story );
		$this->assertSame( Newsletters_Access::LEVEL_FREE, Newsletters_Access::get_grant_level( $story ) );

		\WC_Memberships::$content_restriction_plans = $plans;
		$this->assertSame( $opens, Newsletters_Access::filter_wc_memberships_is_post_public( false, $story ) );
		update_option( 'newspack_memberships_require_all_plans', true );
		$this->assertSame( $opens_if_all_req, Newsletters_Access::filter_wc_memberships_is_post_public( false, $story ) );
	}

	/**
	 * UTM params are unsigned, so they never open a paywalled story, even when they
	 * name a premium list whose newsletter links it. Nor do they, or a free
	 * newsletter's link, take away what a premium link already opened.
	 */
	public function test_only_a_signed_premium_link_opens_and_keeps_a_paywalled_story_open() {
		$paid_story         = $this->create_story( $this->paid_category );
		$registration_story = $this->create_story( $this->registration_category );
		$premium_newsletter = $this->send_newsletter( [ $paid_story, $registration_story ], 'premium-list' );
		$free_newsletter    = $this->send_newsletter( [ $paid_story ], 'free-list' );

		$this->arrive_with_premium_utms( $registration_story );
		$this->assertFalse( Content_Gate::is_post_restricted( $registration_story ), 'Sanity: the UTM fallback is live.' );
		$this->arrive_with_premium_utms( $paid_story );
		$this->assertTrue( Content_Gate::is_post_restricted( $paid_story ), 'UTM params alone leave the paywall up.' );

		$this->click( $premium_newsletter, $paid_story );
		$this->assertFalse( Content_Gate::is_post_restricted( $paid_story ), 'The signed premium link opens it.' );

		$this->arrive_with_premium_utms( $paid_story );
		$this->click( $free_newsletter, $paid_story );
		$this->assertFalse( Content_Gate::is_post_restricted( $paid_story ), 'It stays open.' );
	}

	/**
	 * A grant counts only as issued: signed, unexpired, and for the story it names.
	 */
	public function test_a_grant_cookie_cannot_be_forged_moved_or_outlived() {
		$story  = 42;
		$name   = Newsletters_Access::get_cookie_name( $story );
		$sign   = function ( $payload, $expiry ) {
			$body = $payload . '.' . $expiry;
			return $body . '|' . hash_hmac( 'sha256', $body, wp_salt( Newsletters_Access::COOKIE_SALT_KEY ) );
		};
		$expiry = time() + HOUR_IN_SECONDS;
		$site   = get_current_blog_id();
		$issued = $sign( "$site-42-free", $expiry );

		$_COOKIE[ $name ] = $issued;
		$this->assertSame( Newsletters_Access::LEVEL_FREE, Newsletters_Access::get_grant_level( $story ) );

		$rejected = [
			'unsigned'          => "$site-42-premium",
			'raised level'      => str_replace( 'free', 'premium', $issued ),
			'expired'           => $sign( "$site-42-premium", time() - 1 ),
			'for another story' => $sign( "$site-43-premium", $expiry ),
			'for another site'  => $sign( ( $site + 1 ) . '-42-premium', $expiry ),
			'site-wide'         => $sign( '1', $expiry ),
		];
		foreach ( $rejected as $case => $value ) {
			$_COOKIE[ $name ] = $value;
			$this->assertNull( Newsletters_Access::get_grant_level( $story ), $case );
		}
	}

	/**
	 * WC Memberships asks about whichever post it is evaluating, which need not be
	 * the one on screen. Without a post ID it means the one on screen.
	 */
	public function test_wc_memberships_filter_opens_only_the_granted_story() {
		$granted    = $this->create_story( $this->paid_category );
		$other      = $this->create_story( $this->paid_category );
		$newsletter = $this->send_newsletter( [ $granted ], 'premium-list' );
		$this->click( $newsletter, $granted );

		$this->assertTrue( Newsletters_Access::filter_wc_memberships_is_post_public( false ) );
		$this->go_to( get_permalink( $other ) );
		$this->assertTrue( Newsletters_Access::filter_wc_memberships_is_post_public( false, $granted ) );
		$this->assertFalse( Newsletters_Access::filter_wc_memberships_is_post_public( false, $other ) );
		$this->assertFalse( Newsletters_Access::filter_wc_memberships_is_post_public( false ) );
	}

	/**
	 * Turning the setting off ends the grants readers already hold.
	 */
	public function test_grants_stop_when_the_setting_is_off() {
		$story      = $this->create_story( $this->registration_category );
		$newsletter = $this->send_newsletter( [ $story ], 'free-list' );
		$this->click( $newsletter, $story );
		$this->assertFalse( Content_Gate::is_post_restricted( $story ) );

		update_option( 'newspack_content_gate_newsletter_link_bypass_enabled', 0, false );
		Content_Gate_Advanced_Settings::reset_cache();
		$this->assertTrue( Content_Gate::is_post_restricted( $story ) );
		$this->assertFalse( Newsletters_Access::filter_wc_memberships_is_post_public( false, $story ) );
	}
}
