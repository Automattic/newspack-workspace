<?php
/**
 * Class Campaign Sync Post Types Test
 *
 * @package Newspack_Newsletters
 */

/**
 * Saving an email's HTML syncs a campaign to the provider for newsletters only.
 */
class Campaign_Sync_Post_Types_Test extends WP_UnitTestCase {
	/**
	 * Post type another plugin adds to the email editor, as newspack-plugin does for its
	 * transactional emails.
	 */
	private const OTHER_EMAIL_CPT = 'other_email_cpt';

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		// ActiveCampaign checks for credentials before anything else.
		Newspack_Newsletters_Active_Campaign::instance()->set_api_credentials(
			[
				'url' => 'https://example.test',
				'key' => 'test-key',
			]
		);
		register_post_type( self::OTHER_EMAIL_CPT );
		add_filter( 'newspack_newsletters_email_editor_cpts', fn( $cpts ) => array_merge( $cpts, [ self::OTHER_EMAIL_CPT ] ) );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		unregister_post_type( self::OTHER_EMAIL_CPT );
		parent::tear_down();
	}

	/**
	 * Each provider that syncs campaigns, with every post type that opens in the email editor.
	 *
	 * @return array[]
	 */
	public function providers_and_post_types() {
		$cases = [];
		foreach ( [ Newspack_Newsletters_Mailchimp::class, Newspack_Newsletters_Active_Campaign::class, Newspack_Newsletters_Constant_Contact::class ] as $provider ) {
			$cases[ "$provider, newsletter" ]  = [ $provider, Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT, true ];
			$cases[ "$provider, layout" ]      = [ $provider, Newspack_Newsletters_Layouts::NEWSPACK_NEWSLETTERS_LAYOUT_CPT, false ];
			$cases[ "$provider, ad" ]          = [ $provider, Newspack_Newsletters\Ads::CPT, false ];
			$cases[ "$provider, other email" ] = [ $provider, self::OTHER_EMAIL_CPT, false ];
		}
		return $cases;
	}

	/**
	 * Only a newsletter becomes a campaign.
	 *
	 * Every provider's sync starts by clearing the email's stored sync error, before any
	 * request, so an error that is still there means the sync never started.
	 *
	 * @dataProvider providers_and_post_types
	 *
	 * @param string $provider  Provider class.
	 * @param string $post_type Post type of the saved email.
	 * @param bool   $syncs     Whether saving the email's HTML starts a sync.
	 */
	public function test_only_newsletters_sync( $provider, $post_type, $syncs ) {
		$post_id    = self::factory()->post->create( [ 'post_type' => $post_type ] );
		$instance   = $provider::instance();
		$error_name = $instance->get_transient_name( $post_id );
		set_transient( $error_name, 'earlier error' );

		$instance->save( 1, $post_id, Newspack_Newsletters::EMAIL_HTML_META );

		$this->assertSame( $syncs, 'earlier error' !== get_transient( $error_name ) );
	}
}
