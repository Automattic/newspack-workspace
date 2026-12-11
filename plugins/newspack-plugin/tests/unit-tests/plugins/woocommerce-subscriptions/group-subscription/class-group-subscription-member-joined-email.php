<?php
/**
 * Tests the "Group member joined" email.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Invite;
use Newspack\Group_Subscription_Member_Joined_Email;
use Newspack\Group_Subscription_Settings;
use Newspack\Reader_Activation;

require_once __DIR__ . '/../../../../mocks/newsletters-mocks.php';
require_once __DIR__ . '/../../../../mocks/wc-mocks.php';

/**
 * Tests that a group's owner hears about each reader who joins, and nobody else does.
 *
 * @group WooCommerce_Subscriptions_Integration
 */
class Test_Group_Subscription_Member_Joined_Email extends WP_UnitTestCase {
	use Lifecycle_Email_Test_Helpers;

	/**
	 * The email post.
	 *
	 * @var int
	 */
	private $email_post_id;

	/**
	 * Publish the email with every placeholder in its body.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database;
		$subscriptions_database = [];
		reset_phpmailer_instance();
		wp_set_current_user( 0 );
		$this->register_email_config( [ Group_Subscription_Member_Joined_Email::class, 'add_email_config' ] );
		// The class registers its hooks at plugin load, before any test defines the Access Control flag.
		add_action( 'newspack_group_subscription_member_joined', [ Group_Subscription_Member_Joined_Email::class, 'send' ], 10, 2 );
		$this->email_post_id = $this->create_email_post(
			Group_Subscription_Member_Joined_Email::EMAIL_TYPE,
			'*MEMBER_NAME* joined *GROUP_NAME*',
			'<p>*MEMBER*|*GROUP_NAME*|*GROUP_LABEL*|*GROUP_SIZE*|*GROUP_URL*</p>'
		);
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		global $subscriptions_database;
		$subscriptions_database = [];
		delete_option( Group_Subscription::get_label_option_key( 'singular' ) );
		remove_action( 'newspack_group_subscription_member_joined', [ Group_Subscription_Member_Joined_Email::class, 'send' ], 10 );
		$this->tear_down_lifecycle_emails();
		wp_set_current_user( 0 );
		unset( $_GET['action'], $_GET['subscription'], $_GET['key'] );
		parent::tear_down();
	}

	/**
	 * A reader account.
	 *
	 * @param string $name  Display name.
	 * @param string $email Email address.
	 * @return int User ID.
	 */
	private function create_reader( string $name, string $email ): int {
		$user_id = self::factory()->user->create(
			[
				'role'         => 'subscriber',
				'display_name' => $name,
				'user_email'   => $email,
			]
		);
		update_user_meta( $user_id, Reader_Activation::READER, true );
		return $user_id;
	}

	/**
	 * An active group subscription.
	 *
	 * @param int $owner_id Owner, or 0 for none.
	 * @param int $limit    Seat limit, or 0 for unlimited.
	 * @return WC_Subscription
	 */
	private function create_group( int $owner_id, int $limit = 0 ): WC_Subscription {
		$subscription = wcs_create_subscription(
			[
				'customer_id'    => $owner_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Harbor Desk' );
		if ( $limit ) {
			$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit', $limit );
		}
		$subscription->save();
		return $subscription;
	}

	/**
	 * Accept an email invitation as the invited reader.
	 *
	 * @param WC_Subscription $group     The group.
	 * @param int             $reader_id The invited reader.
	 * @return true|WP_Error
	 */
	private function accept_invitation( WC_Subscription $group, int $reader_id ) {
		$email = get_userdata( $reader_id )->user_email;
		Group_Subscription_Invite::generate_invite( $group, $email, false );
		$key = array_key_first( Group_Subscription_Invite::get_invites( $group ) );
		wp_set_current_user( $reader_id );
		return Group_Subscription_Invite::accept_invite( $group, $key, $email );
	}

	/**
	 * Follow the group's invite link as a signed-in reader, stopping at the redirect.
	 *
	 * @param WC_Subscription $group     The group.
	 * @param int             $reader_id The reader following the link.
	 */
	private function follow_invite_link( WC_Subscription $group, int $reader_id ): void {
		$link = Group_Subscription_Invite::generate_link_invite( $group, (int) $group->get_user_id() );
		wp_set_current_user( $reader_id );
		$_GET['action']       = Group_Subscription_Invite::LINK_QUERY_ARG;
		$_GET['subscription'] = (string) $group->get_id();
		$_GET['key']          = $link['key'];
		$redirect             = function () {
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $redirect, 1 );
		try {
			Group_Subscription_Invite::process_link_invite_request();
			$this->fail( 'The link request should end in a redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect, 1 );
		}
	}

	/**
	 * Accepting an invitation emails the owner once, naming the new member, the
	 * group and the seats in use, and opening the accepted invitation again sends
	 * nothing more.
	 */
	public function test_accepting_an_invitation_emails_the_owner_once() {
		$owner_id  = $this->create_reader( 'Olivia Grant', 'olivia@example.test' );
		$group     = $this->create_group( $owner_id, 6 );
		$reader_id = $this->create_reader( 'Sam Lee', 'sam@example.test' );

		Group_Subscription_Invite::generate_invite( $group, 'sam@example.test', false );
		$key = array_key_first( Group_Subscription_Invite::get_invites( $group ) );
		wp_set_current_user( $reader_id );
		$this->assertTrue( Group_Subscription_Invite::accept_invite( $group, $key, 'sam@example.test' ) );

		$this->assertSame( 1, $this->sent_count() );
		$sent = $this->last_sent();
		$this->assertSame( 'olivia@example.test', $sent->to[0][0] );
		$this->assertSame( 'Sam Lee joined Harbor Desk', $sent->subject );
		$this->assertStringContainsString( 'Sam Lee (sam@example.test)|Harbor Desk|group|Your group is using 2 of 6 seats.|', $sent->body );

		$this->assertTrue( Group_Subscription_Invite::accept_invite( $group, $key, 'sam@example.test' ) );
		$this->assertSame( 1, $this->sent_count(), 'Opening the accepted invitation again sends nothing more.' );
	}

	/**
	 * Joining through the invite link emails the owner too. A group with no seat limit
	 * counts its members rather than seats.
	 */
	public function test_joining_through_the_invite_link_emails_the_owner() {
		$owner_id  = $this->create_reader( 'Olivia Grant', 'olivia@example.test' );
		$group     = $this->create_group( $owner_id );
		$reader_id = $this->create_reader( 'Sam Lee', 'sam@example.test' );

		$this->follow_invite_link( $group, $reader_id );

		$this->assertContains( $group->get_id(), Group_Subscription::get_group_subscriptions_for_user( $reader_id, true ) );
		$this->assertSame( 1, $this->sent_count() );
		$this->assertSame( 'olivia@example.test', $this->last_sent()->to[0][0] );
		$this->assertStringContainsString( 'Sam Lee (sam@example.test)|Harbor Desk|group|Your group has 2 members.|', $this->last_sent()->body );
	}

	/**
	 * A reader whose account was made for them on joining has a name generated from
	 * their email address, so the email names them by the address alone, once.
	 */
	public function test_generated_display_name_is_replaced_by_the_email_address() {
		$group     = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );
		$reader_id = $this->create_reader( 'sam-lee', 'sam-lee@example.test' );

		$this->follow_invite_link( $group, $reader_id );

		$this->assertSame( 'sam-lee@example.test joined Harbor Desk', $this->last_sent()->subject );
		$this->assertStringContainsString( '<p>sam-lee@example.test|Harbor Desk|', $this->last_sent()->body );
	}

	/**
	 * Verifying an address on one of the group's email domains is a reader joining,
	 * so the owner hears about it once.
	 */
	public function test_joining_by_email_domain_emails_the_owner() {
		$group = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );
		$group->update_meta_data( Group_Subscription_Settings::EMAIL_DOMAINS_META_KEY, 'newsroom.test' );
		$group->save();
		$reader_id = $this->create_reader( 'Sam Lee', 'sam@newsroom.test' );

		Reader_Activation::set_reader_verified( $reader_id );

		$this->assertContains( $group->get_id(), Group_Subscription::get_group_subscriptions_for_user( $reader_id, true ) );
		$this->assertSame( 1, $this->sent_count() );
		$this->assertSame( 'Sam Lee joined Harbor Desk', $this->last_sent()->subject );

		Group_Subscription::auto_join_by_email_domain( get_userdata( $reader_id ) );
		$this->assertSame( 1, $this->sent_count(), 'A second pass over the same reader adds no one.' );
	}

	/**
	 * A member who leaves and rejoins within a day is announced to the owner once.
	 */
	public function test_leaving_and_rejoining_within_a_day_emails_once() {
		$group     = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );
		$reader_id = $this->create_reader( 'Sam Lee', 'sam@example.test' );

		$this->follow_invite_link( $group, $reader_id );
		Group_Subscription::update_members( $group, [], [ $reader_id ] );
		$this->follow_invite_link( $group, $reader_id );

		$this->assertContains( $group->get_id(), Group_Subscription::get_group_subscriptions_for_user( $reader_id, true ) );
		$this->assertSame( 1, $this->sent_count() );
	}

	/**
	 * The member's chosen name goes into the subject as plain text and into the body
	 * escaped, and a long one is cut short.
	 */
	public function test_member_name_is_escaped_in_the_body_and_capped() {
		$group = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );
		$this->follow_invite_link( $group, $this->create_reader( 'Sam "Lee" & O\'Brien', 'sam@example.test' ) );

		$this->assertSame( 'Sam "Lee" & O\'Brien joined Harbor Desk', $this->last_sent()->subject );
		$this->assertStringContainsString( '<p>Sam &quot;Lee&quot; &amp; O&#039;Brien (sam@example.test)|', $this->last_sent()->body );

		$long_name = str_repeat( 'Reporter ', 12 );
		$this->follow_invite_link( $group, $this->create_reader( $long_name, 'long@example.test' ) );
		$this->assertSame( mb_strimwidth( $long_name, 0, 60, '…' ) . ' joined Harbor Desk', $this->last_sent()->subject );
	}

	/**
	 * The emails use the site's own word for a group, read when the email is sent.
	 */
	public function test_emails_use_the_sites_group_label() {
		update_option( Group_Subscription::get_label_option_key( 'singular' ), 'Team' );
		$group = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );

		$this->follow_invite_link( $group, $this->create_reader( 'Sam Lee', 'sam@example.test' ) );
		$this->assertStringContainsString( '|Harbor Desk|team|Your team has 2 members.|', $this->last_sent()->body );

		$this->register_email_config( [ Group_Subscription_Invite::class, 'add_email_config' ] );
		$this->create_email_post( Group_Subscription_Invite::EMAIL_TYPE, 'Invited', '<p>Join my *GROUP_LABEL*</p>' );
		Group_Subscription_Invite::generate_invite( $group, 'jordan@example.test' );
		$this->assertStringContainsString( 'Join my team', $this->last_sent()->body );
	}

	/**
	 * The default template heads the email with the group, and keeps the new
	 * member's name for the subject line.
	 */
	public function test_template_heading_names_the_group_and_subject_names_the_member() {
		$template = require dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/group-subscription-member-joined.php';

		$this->assertSame( '*MEMBER_NAME* joined *GROUP_NAME*', $template['post_title'] );
		$this->assertStringContainsString( '>New member in *GROUP_NAME*</h2>', $template['post_content'] );
		$this->assertStringContainsString( '>New member in *GROUP_NAME*</h2>', $template['email_html'] );
	}

	/**
	 * An account the group can't take, such as staff, follows the link without
	 * joining, so the owner isn't told someone joined.
	 */
	public function test_link_follower_who_is_not_added_sends_nothing() {
		$group  = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );

		$this->follow_invite_link( $group, $editor );

		$this->assertNotContains( $group->get_id(), Group_Subscription::get_group_subscriptions_for_user( $editor, true ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * Only the owner hears about a join: a manager of the group gets nothing.
	 */
	public function test_managers_are_not_emailed() {
		$owner_id   = $this->create_reader( 'Olivia Grant', 'olivia@example.test' );
		$group      = $this->create_group( $owner_id );
		$manager_id = $this->create_reader( 'Max Hale', 'max@example.test' );
		Group_Subscription::update_members( $group, [ $manager_id ] );
		Group_Subscription::add_manager( $group, $manager_id );

		$this->follow_invite_link( $group, $this->create_reader( 'Sam Lee', 'sam@example.test' ) );

		$this->assertSame( 1, $this->sent_count() );
		$this->assertSame( [ 'olivia@example.test' ], array_column( $this->last_sent()->to, 0 ) );
	}

	/**
	 * Nothing is sent about the owner joining their own group, or for a group with no owner.
	 */
	public function test_no_email_for_the_owner_or_an_ownerless_group() {
		$owner_id = $this->create_reader( 'Olivia Grant', 'olivia@example.test' );
		$this->assertFalse( Group_Subscription_Member_Joined_Email::send( $this->create_group( $owner_id ), $owner_id ) );

		$ownerless = $this->create_group( 0 );
		$reader_id = $this->create_reader( 'Sam Lee', 'sam@example.test' );
		$this->assertTrue( $this->accept_invitation( $ownerless, $reader_id ) );
		$this->assertContains( $ownerless->get_id(), Group_Subscription::get_group_subscriptions_for_user( $reader_id, true ) );

		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * A publisher who switched the email off sends nothing, and the join still works.
	 */
	public function test_switched_off_email_is_not_sent() {
		wp_update_post(
			[
				'ID'          => $this->email_post_id,
				'post_status' => 'draft',
			]
		);
		$group     = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );
		$reader_id = $this->create_reader( 'Sam Lee', 'sam@example.test' );

		$this->assertTrue( $this->accept_invitation( $group, $reader_id ) );

		$this->assertContains( $group->get_id(), Group_Subscription::get_group_subscriptions_for_user( $reader_id, true ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * Adding a member from wp-admin or the API is not a reader joining, so the owner
	 * isn't emailed.
	 */
	public function test_direct_member_add_sends_nothing() {
		$group = $this->create_group( $this->create_reader( 'Olivia Grant', 'olivia@example.test' ) );
		Group_Subscription::update_members( $group, [ $this->create_reader( 'Sam Lee', 'sam@example.test' ) ] );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * Without the Access Control flag the email isn't offered to publishers, or sent.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_not_registered_without_the_access_control_flag() {
		remove_all_filters( 'newspack_email_configs' );
		remove_all_actions( 'newspack_group_subscription_member_joined' );
		Group_Subscription_Member_Joined_Email::init();
		$this->assertArrayNotHasKey( Group_Subscription_Member_Joined_Email::EMAIL_TYPE, apply_filters( 'newspack_email_configs', [] ) );
		$this->assertFalse( has_action( 'newspack_group_subscription_member_joined' ), 'Nothing is sent either.' );
	}

	/**
	 * With the Access Control flag the email is offered, as a reader-revenue email.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_registered_with_the_access_control_flag() {
		define( 'NEWSPACK_CONTENT_GATES', true );
		remove_all_filters( 'newspack_email_configs' );
		remove_all_actions( 'newspack_group_subscription_member_joined' );
		Group_Subscription_Member_Joined_Email::init();
		$this->assertSame( 10, has_action( 'newspack_group_subscription_member_joined', [ Group_Subscription_Member_Joined_Email::class, 'send' ] ) );
		$configs = apply_filters( 'newspack_email_configs', [] );
		$this->assertArrayHasKey( Group_Subscription_Member_Joined_Email::EMAIL_TYPE, $configs );
		$this->assertSame( 'reader-revenue', $configs[ Group_Subscription_Member_Joined_Email::EMAIL_TYPE ]['category'] );
	}
}
