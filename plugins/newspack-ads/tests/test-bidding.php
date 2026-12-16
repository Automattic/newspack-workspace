<?php
/**
 * Tests the ads bidding functionality.
 *
 * @package Newspack\Tests
 */

use Newspack_Ads\Settings;
use Newspack_Ads\Bidding;
use Newspack_Ads\Placements;

/**
 * Test ads bidding functionality.
 */
class BiddingTest extends WP_UnitTestCase {
	/**
	 * ID for the sample bidder for tests
	 *
	 * @var string
	 */
	private static $bidder_id = 'sample_bidder';

	/**
	 * Setting that determines if the bidder is active.
	 *
	 * @var string
	 */
	private static $bidder_active_key = 'sample_bidder_customer_id';

	/**
	 * Set up test
	 */
	public function set_up() {
		// Register the bidder.
		\Newspack_Ads\register_bidder(
			self::$bidder_id,
			array(
				'name'       => 'Sample Bidder',
				'active_key' => self::$bidder_active_key,
				'settings'   => array(
					array(
						'description' => 'Sample Bidder Customer ID',
						'key'         => self::$bidder_active_key,
						'type'        => 'string',
					),
				),
			)
		);
		// Enable header bidding.
		Settings::update_section(
			Bidding::SETTINGS_SECTION_NAME,
			array( 'active' => true )
		);
	}

	/**
	 * Enable the sample bidder by setting its customer ID.
	 */
	private static function set_bidder_active() {
		Settings::update_section(
			Bidding::SETTINGS_SECTION_NAME,
			array(
				'enabled_bidders'        => array( self::$bidder_id ),
				self::$bidder_active_key => '1234567890',
			)
		);
	}

	/**
	 * Test bidder setting is registered.
	 */
	public function test_bidder_setting() {
		$settings = Settings::get_settings_list();
		self::assertTrue(
			false !== array_search( self::$bidder_active_key, array_column( $settings, 'key' ) ),
			'Bidder setting is registered'
		);
	}

	/**
	 * Test bidder availability according to active key.
	 */
	public function test_available_bidder() {
		self::assertFalse(
			\Newspack_Ads\get_bidder( self::$bidder_id ),
			'Sample bidder should not be available.'
		);
		self::set_bidder_active();
		self::assertTrue(
			is_array( \Newspack_Ads\get_bidder( self::$bidder_id ) ),
			'Sample bidder should be available.'
		);
	}

	/**
	 * Every copy of a repeated ad gets its placement's bidder data.
	 */
	public function test_repeated_ad_gets_its_bidder_data() {
		self::set_bidder_active();
		Placements::register_placement(
			'repeated',
			[
				'name'      => 'Repeated',
				'hook_name' => 'repeated_hook',
			]
		);
		Placements::update_placement(
			'repeated',
			[
				'provider'    => 'gam',
				'ad_unit'     => '1',
				'bidders_ids' => [ self::$bidder_id => '123' ],
			]
		);
		$unique_id = Placements::get_placements()['repeated']['data']['id'];

		$data = Bidding::instance()->add_gtag_ads_data(
			[
				'first'  => [ 'unique_id' => $unique_id ],
				'second' => [ 'unique_id' => $unique_id ],
			]
		);
		self::assertSame( [ self::$bidder_id => '123' ], $data['first']['bidders'] );
		self::assertSame( [ self::$bidder_id => '123' ], $data['second']['bidders'] );
	}
}
