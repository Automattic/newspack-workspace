<?php
/**
 * Tests the email sent to a reader a webhook creates: the email an
 * integration can ask for, and the publisher's settings that choose it.
 *
 * @package Newspack\Tests\Unit\Integrations
 */

namespace Newspack\Tests\Unit\Integrations;

use Newspack\Emails;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation_Emails;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Pull;

require_once __DIR__ . '/class-webhook-sample-integration.php';

/**
 * Tests the webhook-created reader email.
 */
class Test_Webhook_Reader_Email extends \WP_UnitTestCase {
	const OWN_TYPE = 'reader-activation-integration-reader-created-hooks';

	/**
	 * The integration under test.
	 *
	 * @var \Webhook_Sample_Integration
	 */
	private $integration;

	/**
	 * The emails sent during a test.
	 *
	 * @var array[]
	 */
	private $mails = [];

	/**
	 * Set up the test environment before each test.
	 */
	public function set_up() {
		parent::set_up();
		\Webhook_Sample_Integration::reset();
		$this->reset_integrations();
		$this->integration = $this->register_integration( 'hooks', 'Hooks' );
		update_option( 'newspack_integration_incoming_fields_hooks', [ 'level' => [ 'name' => 'Level' ] ] );
		Emails::reset_email_configs_cache();
		// The first send on a site that has not run the one-time template
		// migration trashes emails it takes for untouched, an edit made in the
		// same second included.
		update_option( 'newspack_email_templates_migrated', 'v1' );
		$this->mails = [];
		add_filter( 'pre_wp_mail', [ $this, 'catch_mail' ], 10, 2 );
	}

	/**
	 * Tear down the test environment after each test.
	 */
	public function tear_down() {
		remove_filter( 'pre_wp_mail', [ $this, 'catch_mail' ] );
		delete_option( 'newspack_integration_incoming_fields_hooks' );
		delete_option( 'newspack_integration_settings_hooks_webhook_reader_email_enabled' );
		delete_option( 'newspack_integration_settings_hooks_webhook_reader_email_template' );
		delete_option( Integrations::OPTION_NAME );
		\Webhook_Sample_Integration::reset();
		$this->reset_integrations();
		Integrations::register_integrations();
		Emails::reset_email_configs_cache();
		parent::tear_down();
	}

	/**
	 * Keep an email instead of sending it.
	 *
	 * @param null|bool $short_circuit Short-circuit value.
	 * @param array     $atts          The wp_mail() arguments.
	 * @return bool
	 */
	public function catch_mail( $short_circuit, $atts ) {
		$this->mails[] = $atts;
		return true;
	}

	/**
	 * Reset the static integrations registry so each test starts clean.
	 */
	private function reset_integrations() {
		$property = ( new \ReflectionClass( Integrations::class ) )->getProperty( 'integrations' );
		$property->setAccessible( true );
		$property->setValue( null, [] );
	}

	/**
	 * Register and enable a sample integration with its endpoints declared.
	 *
	 * @param string $id   Integration ID.
	 * @param string $name Integration name.
	 * @return \Webhook_Sample_Integration
	 */
	private function register_integration( $id, $name ) {
		$integration = new \Webhook_Sample_Integration( $id, $name );
		Integrations::register( $integration );
		Integrations::enable( $id );
		$integration->register_webhooks();
		return $integration;
	}

	/**
	 * Give an email a subject of its own, as a publisher editing it would.
	 *
	 * @param string $type    The email type.
	 * @param string $subject The subject.
	 */
	private function set_subject( $type, $subject ) {
		$config = Emails::get_email_config_by_type( $type );
		$this->assertIsArray( $config, "The email $type exists." );
		wp_update_post(
			[
				'ID'         => $config['post_id'],
				'post_title' => $subject,
			]
		);
	}

	/**
	 * Create a reader through the store step.
	 *
	 * @return array The store outcome.
	 */
	private function create_reader() {
		$result = Contact_Pull::store_contact_data_for_reader( 'new@example.com', $this->integration, [ 'level' => 'gold' ], [ 'create_if_missing' => true ] );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		return $result;
	}

	/**
	 * The two settings exist for an integration with endpoints, and only then.
	 */
	public function test_only_an_integration_with_endpoints_gets_the_settings() {
		$keys = array_column( $this->integration->get_settings_fields(), 'key' );
		$this->assertContains( 'webhook_reader_email_enabled', $keys );
		$this->assertContains( 'webhook_reader_email_template', $keys );

		$plain = new \Failing_Sample_Integration( 'plain', 'Plain' );
		$keys  = array_column( $plain->get_settings_fields(), 'key' );
		$this->assertNotContains( 'webhook_reader_email_enabled', $keys );
		$this->assertNotContains( 'webhook_reader_email_template', $keys );
	}

	/**
	 * An endpoint declared after the fields were first read still brings the settings.
	 */
	public function test_declaring_an_endpoint_refreshes_the_settings_fields() {
		$late = new \Webhook_Sample_Integration( 'late', 'Late' );
		$this->assertNotContains( 'webhook_reader_email_enabled', array_column( $late->get_settings_fields(), 'key' ) );

		$late->register_webhooks();

		$this->assertContains( 'webhook_reader_email_enabled', array_column( $late->get_settings_fields(), 'key' ) );
	}

	/**
	 * Without an email of its own, the integration offers the Verification
	 * email, and sends it by default.
	 */
	public function test_an_integration_without_its_own_email_offers_verification() {
		$this->assertSame( '', $this->integration->get_reader_created_email_type() );
		$this->assertSame(
			[ Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'] ],
			array_column( $this->integration->get_created_reader_email_options(), 'value' )
		);
		$this->assertSame( Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'], $this->integration->get_created_reader_email() );
		$this->assertArrayNotHasKey( self::OWN_TYPE, Emails::get_email_configs() );
	}

	/**
	 * An integration that asks for its own email gets it registered, offered
	 * first and used by default.
	 */
	public function test_an_integration_can_ask_for_its_own_email() {
		\Webhook_Sample_Integration::$own_email = true;

		$this->assertSame( self::OWN_TYPE, $this->integration->get_reader_created_email_type() );
		$this->assertSame(
			[ self::OWN_TYPE, Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'] ],
			array_column( $this->integration->get_created_reader_email_options(), 'value' )
		);
		$this->assertSame( self::OWN_TYPE, $this->integration->get_created_reader_email() );

		$select = array_values(
			array_filter(
				$this->integration->get_settings_fields(),
				function ( $field ) {
					return 'webhook_reader_email_template' === $field['key'];
				}
			)
		)[0];
		$this->assertSame( self::OWN_TYPE, $select['default'] );
		$this->assertSame(
			[
				'field'  => 'webhook_reader_email_enabled',
				'equals' => true,
			],
			$select['condition']
		);
	}

	/**
	 * The integration's email is the Verification email under its own name.
	 */
	public function test_the_integration_email_is_registered_as_a_copy_of_verification() {
		\Webhook_Sample_Integration::$own_email = true;
		Emails::reset_email_configs_cache();

		$configs      = Emails::get_email_configs();
		$verification = $configs[ Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'] ];
		$this->assertArrayHasKey( self::OWN_TYPE, $configs );
		$own = $configs[ self::OWN_TYPE ];
		$this->assertSame( self::OWN_TYPE, $own['name'] );
		$this->assertSame( 'Account created by Hooks', $own['label'] );
		$this->assertSame( $verification['template'], $own['template'] );
		$this->assertSame( $verification['available_placeholders'], $own['available_placeholders'] );
		$this->assertSame( $verification['category'], $own['category'] );
		$this->assertNotSame( $verification['description'], $own['description'] );

		$email = Emails::get_email_config_by_type( self::OWN_TYPE );
		$this->assertIsArray( $email );
		$this->assertSame( 'publish', $email['status'] );
		$this->assertNotSame(
			Emails::get_email_config_by_type( Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'] )['post_id'],
			$email['post_id'],
			'It is saved as an email of its own, edited apart from Verification.'
		);
	}

	/**
	 * An integration that is not enabled, or has no endpoints, adds no email
	 * to the publisher's list.
	 */
	public function test_no_email_is_registered_for_a_disabled_integration_or_one_without_endpoints() {
		\Webhook_Sample_Integration::$own_email = true;
		Integrations::disable( 'hooks' );
		$no_endpoints = new \Webhook_Sample_Integration( 'quiet', 'Quiet' );
		Integrations::register( $no_endpoints );
		Integrations::enable( 'quiet' );
		Emails::reset_email_configs_cache();

		$configs = Emails::get_email_configs();
		$this->assertArrayNotHasKey( self::OWN_TYPE, $configs );
		$this->assertSame( '', $no_endpoints->get_reader_created_email_type() );
		$this->assertArrayNotHasKey( 'reader-activation-integration-reader-created-quiet', $configs );
	}

	/**
	 * By default a created reader gets the integration's own email.
	 */
	public function test_a_created_reader_gets_the_integration_email_by_default() {
		\Webhook_Sample_Integration::$own_email = true;
		Emails::reset_email_configs_cache();
		$this->set_subject( self::OWN_TYPE, 'Welcome from Hooks' );

		$result = $this->create_reader();

		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'new@example.com', $this->mails[0]['to'] );
		$this->assertSame( 'Welcome from Hooks', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'action=' . \Newspack\Magic_Link::AUTH_ACTION, $this->mails[0]['message'], 'The email carries the link.' );
		$this->assertStringNotContainsString( '*VERIFICATION_URL*', $this->mails[0]['message'] );
		$this->assertFalse( Reader_Activation::is_reader_verified( get_user_by( 'id', $result['user_id'] ) ) );
	}

	/**
	 * The publisher can choose the Verification email instead.
	 */
	public function test_the_publisher_can_choose_the_verification_email() {
		\Webhook_Sample_Integration::$own_email = true;
		Emails::reset_email_configs_cache();
		$this->set_subject( self::OWN_TYPE, 'Welcome from Hooks' );
		$this->set_subject( Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'], 'Please verify' );
		Integrations::update_integration_settings( 'hooks', [ 'webhook_reader_email_template' => Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'] ] );

		$this->create_reader();

		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'Please verify', $this->mails[0]['subject'] );
	}

	/**
	 * The publisher can turn the email off, and the reader is still created.
	 */
	public function test_the_publisher_can_turn_the_email_off() {
		\Webhook_Sample_Integration::$own_email = true;
		Emails::reset_email_configs_cache();
		Integrations::update_integration_settings( 'hooks', [ 'webhook_reader_email_enabled' => false ] );

		$this->assertSame( '', $this->integration->get_created_reader_email() );
		$this->create_reader();

		$this->assertSame( [], $this->mails );
	}

	/**
	 * Only an email on offer can be saved or sent.
	 */
	public function test_an_email_that_is_not_on_offer_falls_back_to_the_default() {
		\Webhook_Sample_Integration::$own_email = true;

		Integrations::update_integration_settings( 'hooks', [ 'webhook_reader_email_template' => Reader_Activation_Emails::EMAIL_TYPES['RESET_PASSWORD'] ] );
		$this->assertSame( self::OWN_TYPE, $this->integration->get_created_reader_email(), 'An email that takes other placeholders cannot be saved.' );

		// The integration stops asking for its own email after it was chosen.
		update_option( 'newspack_integration_settings_hooks_webhook_reader_email_template', self::OWN_TYPE );
		\Webhook_Sample_Integration::$own_email = false;
		$this->assertSame( Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'], $this->integration->get_created_reader_email() );
	}

	/**
	 * The integration's email can be switched off where it is edited.
	 */
	public function test_an_email_the_publisher_unpublished_is_not_sent() {
		\Webhook_Sample_Integration::$own_email = true;
		Emails::reset_email_configs_cache();
		$config = Emails::get_email_config_by_type( self::OWN_TYPE );
		wp_update_post(
			[
				'ID'          => $config['post_id'],
				'post_status' => 'draft',
			]
		);

		$this->create_reader();

		$this->assertSame( [], $this->mails );
	}

	/**
	 * The settings reach the wizard with their options and current values.
	 */
	public function test_the_settings_payload_carries_the_choice() {
		\Webhook_Sample_Integration::$own_email = true;
		Integrations::update_integration_settings( 'hooks', [ 'webhook_reader_email_enabled' => false ] );

		$by_key = array_column( $this->integration->get_settings_config(), null, 'key' );

		$this->assertFalse( wp_validate_boolean( $by_key['webhook_reader_email_enabled']['value'] ) );
		$this->assertSame( self::OWN_TYPE, $by_key['webhook_reader_email_template']['value'] );
		$this->assertSame(
			[ 'Account created by Hooks', 'Verification' ],
			array_column( $by_key['webhook_reader_email_template']['options'], 'label' )
		);
	}
}
