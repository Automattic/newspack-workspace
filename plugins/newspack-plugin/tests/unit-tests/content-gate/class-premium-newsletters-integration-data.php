<?php
/**
 * Tests the premium newsletters access check that follows a change to a
 * reader's integration data.
 *
 * @package Newspack\Tests\Content_Gate
 * @group premium-newsletters
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Access_Rules;
use Newspack\Content_Gate;
use Newspack\Content_Restriction_Control;
use Newspack\Content_Rules;
use Newspack\Premium_Newsletters;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\Reader_Activation\Integrations\Incoming_Field;
use Newspack\Reader_Data;

require_once dirname( __DIR__ ) . '/integrations/class-sample-integration.php';

/**
 * A reader's premium lists follow their integration data only when a change
 * to it changes which gated lists they have access to.
 *
 * @group premium-newsletters
 */
class Newspack_Test_Premium_Newsletters_Integration_Data extends \WP_UnitTestCase {

	use \Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;

	/**
	 * Access rule the test gates use: the reader's stored `level` or `score` is
	 * one of the comma-separated values the gate names.
	 */
	const RULE = 'test_integration_level';

	/**
	 * Gate IDs created during a test.
	 *
	 * @var int[]
	 */
	private $gate_ids = [];

	/**
	 * Post IDs created during a test.
	 *
	 * @var int[]
	 */
	private $post_ids = [];

	/**
	 * The integration whose data changes.
	 *
	 * @var \Newspack\Reader_Activation\Integration
	 */
	private $integration;

	/**
	 * The reader under test.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Set up before all tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-namespaced-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		if ( ! post_type_exists( \Newspack\Newsletters\Subscription_Lists::CPT ) ) {
			register_post_type( \Newspack\Newsletters\Subscription_Lists::CPT );
		}
		// Rules stay registered for the process; a second registration is refused.
		Access_Rules::register_rule(
			[
				'id'       => self::RULE,
				'callback' => function ( $user_id, $value ) {
					foreach ( [ 'level', 'score' ] as $key ) {
						$stored = json_decode( (string) Reader_Data::get_data( $user_id, $key ), true );
						if ( is_string( $stored ) && in_array( $stored, explode( ',', (string) $value ), true ) ) {
							return true;
						}
					}
					return false;
				},
			]
		);
	}

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();
		$this->reset_restriction_cache();
		\Newspack_Newsletters_Contacts::reset_calls();
		\Newspack_Newsletters_Subscription::reset_calls();
		// A site past its first sign-up record: readers here joined after the seed.
		update_option( Premium_Newsletters::SEED_OPTION, Premium_Newsletters::SEED_DONE );
		foreach (
			[
				'restricted_lists' => [],
				'gates'            => null,
			] as $property => $value
		) {
			$reflection = new \ReflectionProperty( Premium_Newsletters::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, $value );
		}
		$term_memo = new \ReflectionProperty( Content_Restriction_Control::class, 'term_descendants_map' );
		$term_memo->setAccessible( true );
		$term_memo->setValue( null, [] );

		$this->integration = new class( 'access_mock', 'Access Mock' ) extends \Sample_Integration {
			/**
			 * One field that is an access rule and one that is not.
			 *
			 * @return Incoming_Field[]
			 */
			public function get_enabled_incoming_fields() {
				return [
					( new Incoming_Field( 'level' ) )->set_is_access_rule( true ),
					new Incoming_Field( 'score' ),
				];
			}
		};
		Integrations::register( $this->integration );
		Integrations::enable( 'access_mock' );
		update_option( Premium_Newsletters::AUTO_SIGNUP_OPTION, 1 );
		$this->user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		foreach ( array_merge( $this->gate_ids, $this->post_ids ) as $id ) {
			wp_delete_post( $id, true );
		}
		$this->gate_ids = [];
		$this->post_ids = [];
		Integrations::disable( 'access_mock' );
		remove_all_filters( 'newspack_reader_activation_enabled' );
		wp_clear_scheduled_hook( Premium_Newsletters::SCHEDULED_HOOK );
		wp_cache_delete( 'alloptions', 'options' );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		delete_option( Premium_Newsletters::AUTO_SIGNUP_OPTION );
		parent::tear_down();
	}

	/**
	 * Create a list gated on the reader's level.
	 *
	 * @param string $levels Comma-separated levels that grant access.
	 *
	 * @return int List post ID.
	 */
	private function create_list_for_levels( string $levels ): int {
		$list_id          = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_id;
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Level Gate' ], Content_Gate::GATE_CPT, true );
		$this->gate_ids[] = $gate_id;
		Content_Gate::update_custom_access_settings(
			$gate_id,
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => self::RULE,
							'value' => $levels,
						],
					],
				],
			]
		);
		Content_Rules::update_gate_content_rules(
			$gate_id,
			[
				[
					'slug'  => 'newsletters',
					'value' => [ $list_id ],
				],
			]
		);
		return $list_id;
	}

	/**
	 * Forget the gated lists Premium_Newsletters cached, after a test adds a gate.
	 */
	private function reset_restricted_lists() {
		foreach (
			[
				'restricted_lists' => [],
				'gates'            => null,
			] as $property => $value
		) {
			$reflection = new \ReflectionProperty( Premium_Newsletters::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, $value );
		}
		$this->reset_restriction_cache();
	}

	/**
	 * Store integration data for the reader, as a pull or a webhook would.
	 *
	 * @param array $data Field values.
	 */
	private function store( array $data ) {
		$result = Contact_Pull::store_contact_data( $this->user_id, $this->integration, $data );
		$this->assertNotWPError( $result );
	}

	/**
	 * The source the reader is queued with, or null when they are not queued.
	 *
	 * @return string|null
	 */
	private function get_queued_source() {
		foreach ( (array) get_option( Premium_Newsletters::QUEUE_OPTION, [] ) as $entry ) {
			if ( is_array( $entry ) && (int) ( $entry['user_id'] ?? 0 ) === $this->user_id ) {
				return (string) ( $entry['source'] ?? '' );
			}
		}
		return null;
	}

	/**
	 * The fixture gates do restrict by level; without this every other test
	 * here could pass against gates that never applied.
	 */
	public function test_fixture_gate_follows_the_stored_level() {
		$list_id = $this->create_list_for_levels( 'gold' );
		$this->assertTrue( Content_Restriction_Control::is_post_restricted( false, $list_id, $this->user_id ) );
		Reader_Data::update_item( $this->user_id, 'level', wp_json_encode( 'gold' ) );
		$this->reset_restriction_cache();
		$this->assertFalse( Content_Restriction_Control::is_post_restricted( false, $list_id, $this->user_id ) );
	}

	/**
	 * A reader who newly qualifies for a list gets a check that can add it.
	 */
	public function test_gaining_access_queues_an_add_for_the_gained_list() {
		$list_id = $this->create_list_for_levels( 'gold' );

		$this->store( [ 'level' => 'gold' ] );

		$this->assertSame( Premium_Newsletters::SOURCE_INTEGRATION_ACCESS_GAINED, $this->get_queued_source() );

		Premium_Newsletters::process_access_check_queue();
		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * Gaining one list must not sign the reader back up to another they
	 * already had access to and had left.
	 */
	public function test_gaining_a_list_does_not_re_add_a_list_the_reader_already_passed() {
		$list_already_passed = $this->create_list_for_levels( 'gold,silver' );
		$this->store( [ 'level' => 'silver' ] );
		Premium_Newsletters::process_access_check_queue();
		// The reader then left that list: they are on nothing at the ESP.
		\Newspack_Newsletters_Contacts::reset_calls();
		$list_gained = $this->create_list_for_levels( 'gold' );
		$this->reset_restricted_lists();

		$this->store( [ 'level' => 'gold' ] );
		$this->assertSame( Premium_Newsletters::SOURCE_INTEGRATION_ACCESS_GAINED, $this->get_queued_source() );
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertSame( [ 'newspack-' . $list_gained ], $calls[0]['lists_to_add'] );
		$this->assertNotContains( 'newspack-' . $list_already_passed, $calls[0]['lists_to_add'] );
	}

	/**
	 * Two gains queued before the check runs are both honoured.
	 */
	public function test_lists_gained_in_separate_changes_are_all_added() {
		$first  = $this->create_list_for_levels( 'silver,gold' );
		$second = $this->create_list_for_levels( 'gold' );

		$this->store( [ 'level' => 'silver' ] );
		$this->store( [ 'level' => 'gold' ] );
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertEqualsCanonicalizing( [ 'newspack-' . $first, 'newspack-' . $second ], $calls[0]['lists_to_add'] );
	}

	/**
	 * A check another event queued can add any list. A gain from integration
	 * data queued after it must not narrow it to the gained list.
	 */
	public function test_a_gain_does_not_narrow_a_full_check_already_queued() {
		$already_passed = $this->create_list_for_levels( 'gold,silver' );
		Reader_Data::update_item( $this->user_id, 'level', wp_json_encode( 'silver' ) );
		$gained = $this->create_list_for_levels( 'gold' );
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $this->user_id ], null, Premium_Newsletters::SOURCE_READER_VERIFIED );

		$this->store( [ 'level' => 'gold' ] );

		$this->assertSame( Premium_Newsletters::SOURCE_READER_VERIFIED, $this->get_queued_source() );
		Premium_Newsletters::process_access_check_queue();
		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertEqualsCanonicalizing( [ 'newspack-' . $already_passed, 'newspack-' . $gained ], $calls[0]['lists_to_add'] );
	}

	/**
	 * A reader who stops qualifying gets a check that can only remove.
	 */
	public function test_losing_access_queues_a_remove_only_check() {
		$list_id = $this->create_list_for_levels( 'gold' );
		$this->store( [ 'level' => 'gold' ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		\Newspack_Newsletters_Contacts::reset_calls();

		// The reader is on the list at the ESP; a removal is only sent for a list they are on.
		$email = get_userdata( $this->user_id )->user_email;
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_id ];

		$this->store( [ 'level' => 'silver' ] );

		$this->assertSame( Premium_Newsletters::SOURCE_INTEGRATION_ACCESS_LOST, $this->get_queued_source() );

		Premium_Newsletters::process_access_check_queue();
		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'] );
	}

	/**
	 * A reader who loses one list keeps the others they left on purpose: the
	 * check never adds a list they still qualify for.
	 */
	public function test_access_lost_never_adds_a_list_the_reader_still_qualifies_for() {
		$this->create_list_for_levels( 'gold' );
		$kept_list = $this->create_list_for_levels( 'gold,silver' );
		$this->store( [ 'level' => 'gold' ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		\Newspack_Newsletters_Contacts::reset_calls();

		$this->store( [ 'level' => 'silver' ] );
		$this->assertSame( Premium_Newsletters::SOURCE_INTEGRATION_ACCESS_LOST, $this->get_queued_source() );
		Premium_Newsletters::process_access_check_queue();

		foreach ( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls as $call ) {
			$this->assertNotContains( 'newspack-' . $kept_list, $call['lists_to_add'] );
		}
	}

	/**
	 * A change that leaves the reader's lists as they were queues nothing, so
	 * a reader is not signed up again to a list they left.
	 */
	public function test_a_change_that_keeps_the_same_lists_queues_nothing() {
		$this->create_list_for_levels( 'gold,platinum' );
		$this->store( [ 'level' => 'gold' ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		$this->store( [ 'level' => 'platinum' ] );

		$this->assertNull( $this->get_queued_source() );
	}

	/**
	 * Only a field the integration exposes as an access rule is acted on, even
	 * when a gate happens to read another one.
	 */
	public function test_a_change_to_a_field_that_is_not_an_access_rule_queues_nothing() {
		$this->create_list_for_levels( 'gold' );

		$this->store( [ 'score' => 'gold' ] );

		$this->assertNull( $this->get_queued_source() );
	}

	/**
	 * Swapping one list for another adds the one gained and removes the one lost.
	 */
	public function test_gaining_one_list_and_losing_another_adds_and_removes() {
		$lost   = $this->create_list_for_levels( 'gold' );
		$gained = $this->create_list_for_levels( 'silver' );
		$this->store( [ 'level' => 'gold' ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		\Newspack_Newsletters_Contacts::reset_calls();
		$email = get_userdata( $this->user_id )->user_email;
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $lost ];

		$this->store( [ 'level' => 'silver' ] );
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertSame( [ 'newspack-' . $gained ], $calls[0]['lists_to_add'] );
		$this->assertContains( 'newspack-' . $lost, $calls[0]['lists_to_remove'] );
	}

	/**
	 * A renewal check adds only the lists the reader was on when they renewed,
	 * which can never include one they gained since. The gained list has to
	 * survive meeting a renewal in the queue, in whatever order the events
	 * arrive and whatever other check is queued between them.
	 *
	 * @param string[] $events Events for the reader, in order: gain, renewal or full.
	 *
	 * @dataProvider data_events_around_a_gain_and_a_renewal
	 */
	public function test_a_gained_list_is_added_when_a_renewal_is_queued_too( array $events ) {
		$left_on_purpose = $this->create_list_for_levels( 'gold,silver' );
		Reader_Data::update_item( $this->user_id, 'level', wp_json_encode( 'silver' ) );
		$gained = $this->create_list_for_levels( 'gold' );

		foreach ( $events as $event ) {
			if ( 'gain' === $event ) {
				$this->store( [ 'level' => 'gold' ] );
			} elseif ( 'renewal' === $event ) {
				// The reader was on no list when they renewed.
				update_user_meta( $this->user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, [] );
				Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $this->user_id ], null, Premium_Newsletters::SOURCE_RENEWAL );
			} else {
				Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $this->user_id ], null, Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED );
			}
		}

		$this->assertSame( Premium_Newsletters::SOURCE_RENEWAL, $this->get_queued_source() );
		Premium_Newsletters::process_access_check_queue();
		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertSame( [ 'newspack-' . $gained ], $calls[0]['lists_to_add'], 'Only the gained list is added; the one the reader left stays off.' );
	}

	/**
	 * Orders a gain and a renewal can be queued in, with and without another
	 * check between them.
	 *
	 * @return array[]
	 */
	public function data_events_around_a_gain_and_a_renewal(): array {
		return [
			'renewal, then gain'             => [ [ 'renewal', 'gain' ] ],
			'gain, then renewal'             => [ [ 'gain', 'renewal' ] ],
			'gain, full check, then renewal' => [ [ 'gain', 'full', 'renewal' ] ],
			'full check, gain, then renewal' => [ [ 'full', 'gain', 'renewal' ] ],
		];
	}

	/**
	 * No gate governs access while gating is off, so nothing is queued.
	 */
	public function test_nothing_is_queued_when_access_control_is_inactive() {
		$this->create_list_for_levels( 'gold' );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$this->store( [ 'level' => 'gold' ] );

		$this->assertNull( $this->get_queued_source() );
	}

	/**
	 * A site with no gated list has nothing to check.
	 */
	public function test_nothing_is_queued_when_no_list_is_gated() {
		$this->store( [ 'level' => 'gold' ] );
		$this->assertNull( $this->get_queued_source() );
	}

	/**
	 * A stored value that did not change says nothing new about access.
	 */
	public function test_storing_the_same_value_again_queues_nothing() {
		$this->create_list_for_levels( 'gold' );
		$this->store( [ 'level' => 'gold' ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		$this->store( [ 'level' => 'gold' ] );

		$this->assertNull( $this->get_queued_source() );
	}
}
