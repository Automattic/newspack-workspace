<?php
/**
 * Resets request-scoped memos and WooCommerce mock stores between tests.
 *
 * @package Newspack\Tests
 */

use Newspack\Access_Rules;
use Newspack\Content_Gate;
use Newspack\Content_Restriction_Control;
use Newspack\My_Account_Donations;
use Newspack\User_Gate_Access;
use PHPUnit\Runner\BeforeTestHook;

/**
 * Production code memoizes per request, and a request ends on its own, so nothing in
 * production has to invalidate anything. A PHPUnit run is one request for the whole
 * suite, while fixtures are per test class: a memo built from one class's catalogue
 * would answer the next class's assertions, and the failure names neither.
 *
 * Resetting here makes the test boundary the request boundary the memos assume, so a
 * new test class inherits the guarantee instead of each one having to remember it.
 *
 * The WooCommerce mocks' stores stand in for database tables, which WordPress rolls
 * back after each test. Clearing them here is stricter than that rollback: records
 * created in set_up_before_class() are gone before the first test, so seed them in
 * set_up(). Without the reset, a class's last test leaves its orders and
 * subscriptions to later classes, where they attach to a later user with the same ID.
 */
class Newspack_Request_Memo_Reset implements BeforeTestHook {
	/**
	 * Globals that tests/mocks/wc-mocks.php uses as WooCommerce's order, subscription,
	 * product, and order item tables.
	 *
	 * @var string[]
	 */
	const WC_MOCK_STORES = [
		'orders_database',
		'subscriptions_database',
		'products_database',
		'order_items_database',
	];

	/**
	 * Content_Restriction_Control's per-post memos. Post IDs repeat within a run:
	 * a test in a separate process reinstalls WordPress, which restarts the
	 * auto-increment, so a later post can take the ID of one memoized earlier.
	 *
	 * @var string[]
	 */
	const CONTENT_RESTRICTION_MEMOS = [
		'post_gate_id_map',
		'post_gate_layout_id_map',
		'post_gates_map',
	];

	/**
	 * Flush every request-scoped memo and mock store before each test.
	 *
	 * Runs after a class's set_up_before_class() and before its set_up(), so a class
	 * that needs mock records in every test must create them in set_up().
	 *
	 * @param string $test The test being run, as `Class::method`.
	 *
	 * @return void
	 */
	public function executeBeforeTest( string $test ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Defined by PHPUnit's BeforeTestHook.
		Access_Rules::flush_product_options_memos();
		Access_Rules::flush_one_time_purchase_memo();
		User_Gate_Access::reset_memo();
		My_Account_Donations::reset_cache();
		foreach ( self::CONTENT_RESTRICTION_MEMOS as $memo ) {
			( new ReflectionProperty( Content_Restriction_Control::class, $memo ) )->setValue( null, [] );
		}
		Content_Restriction_Control::flush_term_descendants_memo();

		// Keyed by user alone, not by post, so an entry left by one test would answer
		// any later test's archive request for the same user. Private, like the other
		// gate-lookup caches (see Trait_Restriction_Cache_Test), so reset by reflection.
		$archive_gate_map = new \ReflectionProperty( Content_Restriction_Control::class, 'archive_gate_map' );
		$archive_gate_map->setAccessible( true );
		$archive_gate_map->setValue( null, [] );

		// What restrict_post() decided, keyed by post ID. Posts made once per class keep
		// their IDs across its tests, so a decision one test leaves would answer the next.
		$article_restriction = new \ReflectionProperty( Content_Gate::class, 'article_restriction' );
		$article_restriction->setAccessible( true );
		$article_restriction->setValue( null, [] );

		// Every full or filtered run has these stores. A run scoped to files that don't
		// create them at file scope may lack them; leave them absent there rather than
		// adding mock globals to a run that isn't using the mocks.
		foreach ( self::WC_MOCK_STORES as $store ) {
			if ( array_key_exists( $store, $GLOBALS ) ) {
				$GLOBALS[ $store ] = [];
			}
		}
	}
}
