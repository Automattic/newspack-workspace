<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Test Schemas
 *
 * @package Newspack_Popups
 */

/**
 * Test Schemas
 */
class SchemasTest extends WP_UnitTestCase {

	/**
	 * Data provider to test prompts schema.
	 *
	 * @return array
	 */
	public function prompts_data() {
		return [
			'complete and valid' => [
				[
					'slug'              => 'test_campaign',
					'title'             => 'Test Campaign',
					'content'           => 'Test content',
					'status'            => 'publish',
					'categories'        => [
						[
							'id'   => 1,
							'name' => 'Category 1',
						],
						[
							'id'   => 2,
							'name' => 'Category 2',
						],
					],
					'segments'          => [
						[
							'id'   => 30,
							'name' => 'asdasd',
						],
					],
					'duplicate_of'      => 0,
					'options'           => [
						'background_color'               => '#FFFFFF',
						'hide_border'                    => false,
						'large_border'                   => false,
						'no_padding'                     => false,
						'frequency'                      => 'once',
						'frequency_max'                  => 1,
						'frequency_start'                => 1,
						'frequency_between'              => 1,
						'frequency_reset'                => 'day',
						'close_button_background_color'  => '#00000000',
						'enable_close_button_background' => false,
						'overlay_color'                  => '#000000',
						'overlay_opacity'                => 50,
						'overlay_size'                   => 'medium',
						'no_overlay_background'          => false,
						'placement'                      => 'center',
						'manual_only'                    => true,
						'trigger_type'                   => 'scroll',
						'trigger_scroll_progress'        => 50,
						'trigger_delay'                  => 1,
						'trigger_blocks_count'           => 1,
						'archive_insertion_posts_count'  => 1,
						'archive_insertion_is_repeating' => false,
						'utm_suppression'                => '',
						'post_types'                     => [ 'post' ],
						'archive_page_types'             => [],
						'additional_classes'             => '',
						'excluded_categories'            => [],
						'excluded_tags'                  => [],
						'newspack_popups_has_disabled_popups' => false,
					],
					'user_input_fields' => [
						[
							'name'        => 'heading',
							'type'        => 'string',
							'label'       => 'Heading',
							'description' => 'A heading to describe the prompt.',
							'required'    => true,
							'default'     => 'Sign Up',
							'max_length'  => 40,
						],
						[
							'name'        => 'body',
							'type'        => 'string',
							'label'       => 'Body',
							'description' => 'The primary call to action for the prompt.',
							'required'    => true,
							'default'     => 'Sign up for our free newsletter to receive the latest news.',
							'max_length'  => 300,
						],
						[
							'name'        => 'button_label',
							'type'        => 'string',
							'label'       => 'Button Label',
							'description' => 'The label for the primary CTA button.',
							'required'    => true,
							'default'     => 'Sign up',
							'max_length'  => 20,
						],
						[
							'name'        => 'success_message',
							'type'        => 'string',
							'label'       => 'Success Message',
							'description' => 'The message shown to readers after completing the signup.',
							'required'    => true,
							'default'     => 'Thank you for registering!',
							'max_length'  => 300,
						],
					],
				],
				true,
			],
			'valid'              => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'inline',
					],
				],
				true,
			],
			'missing required'   => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'placement'        => 'inline',
					],
				],
				false,
			],
			'invalid type'       => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => 33,
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'inline',
					],
				],
				false,
			],
			'invalid bool'       => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => 'string',
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'inline',
					],
				],
				false,
			],
			'invalid format'     => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => 'not a color',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'inline',
					],
				],
				false,
			],
			'invalid max'        => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'inline',
						'overlay_opacity'  => 200,
					],
				],
				false,
			],
			'invalid enum'       => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'invalid',
						'placement'        => 'inline',
					],
				],
				false,
			],
			'invalid enum 2'     => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'inline',
						'overlay_size'     => 'super',
					],
				],
				false,
			],
			'extra large size'   => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'center',
						'overlay_size'     => 'xx-large',
					],
				],
				true,
			],
			'additional prop'    => [
				[
					'title'   => 'Test Campaign',
					'content' => 'Test content',
					'status'  => 'publish',
					'options' => [
						'background_color' => '#FFFFFF',
						'hide_border'      => false,
						'large_border'     => false,
						'no_padding'       => false,
						'frequency'        => 'once',
						'placement'        => 'inline',
						'unknown'          => 'invalid',
					],
				],
				false,
			],

		];
	}

	/**
	 * Tests the Prompts Schema
	 *
	 * @param array $value The value to be checked.
	 * @param bool  $expected_result The expected result.
	 * @return void
	 * @dataProvider prompts_data
	 */
	public function test_prompts_schema( $value, $expected_result ) {
		try {
			Newspack_Popups_Model::set_block_theme_override( false );
			$schema = new Newspack\Campaigns\Schemas\Prompts( $value );
			$this->assertSame( $expected_result, $schema->is_valid() );
		} finally {
			Newspack_Popups_Model::set_block_theme_override( null );
		}
	}

	/**
	 * Data provider to test segment schema.
	 *
	 * @return array
	 */
	public function segments_data() {
		// data provider to test Schemas\Segment.
		return [
			'complete and valid'     => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'articles_read',
							'value'       => [
								'min' => 5,
								'max' => 20,
							],
						],
						[
							'criteria_id' => 'newsletter',
							'value'       => 'is_subscriber',
						],
					],
					'configuration' => [
						'max_posts'           => 1,
						'min_posts'           => 1,
						'min_session_posts'   => 1,
						'max_session_posts'   => 1,
						'is_subscribed'       => true,
						'is_not_subscribed'   => true,
						'is_donor'            => true,
						'is_not_donor'        => true,
						'is_former_donor'     => true,
						'is_logged_in'        => true,
						'is_not_logged_in'    => true,
						'favorite_categories' => [],
						'referrers'           => '',
						'referrers_not'       => '',
						'is_disabled'         => false,
					],
				],
				true,
			],
			'valid'                  => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'newsletter',
							'value'       => 'is_subscriber',
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				true,
			],
			'valid date range'       => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'LAST_GIFT_DATE',
							'value'       => [
								'start' => [
									'type' => 'absolute',
									'date' => '2026-01-01',
								],
								'end'   => [
									'type' => 'relative',
									'days' => 0,
								],
							],
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				true,
			],
			'date range one bound'   => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'LAST_GIFT_DATE',
							'value'       => [
								'start' => [
									'type' => 'relative',
									'days' => -30,
								],
							],
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				true,
			],
			'date range bad pattern' => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'LAST_GIFT_DATE',
							'value'       => [
								'start' => [
									'type' => 'absolute',
									'date' => '01/01/2026',
								],
							],
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				false,
			],
			'date range impossible'  => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'LAST_GIFT_DATE',
							'value'       => [
								'start' => [
									'type' => 'absolute',
									'date' => '2026-13-45',
								],
							],
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				false,
			],
			'date range last day'    => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'LAST_GIFT_DATE',
							'value'       => [
								'start' => [
									'type' => 'absolute',
									'date' => '2026-12-31',
								],
							],
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				true,
			],
			'date range mixed bound' => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'LAST_GIFT_DATE',
							'value'       => [
								'start' => [
									'type' => 'absolute',
									'date' => '2026-01-01',
									'days' => 5,
								],
							],
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				false,
			],
			'missing required'       => [
				[
					'name'          => 'Test Segment',
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'newsletter',
							'value'       => 'is_subscriber',
						],
					],
					'configuration' => [
						'max_posts' => 1,
					],
				],
				false,
			],
			'additional property'    => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'newsletter',
							'value'       => 'is_subscriber',
						],
					],
					'configuration' => [
						'max_posts' => 1,
						'unknown'   => 'invalid',
					],
				],
				false,
			],
			'invalid int'            => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'configuration' => [
						'max_posts' => 'string',
					],
				],
				false,
			],
			'fav categories valid'   => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'favorite_categories',
							'value'       => [ 1 ],
						],
					],
					'configuration' => [
						'favorite_categories' => [
							[
								'id'   => 1,
								'name' => 'Test Category',
							],
						],
					],
				],
				true,
			],
			'fav categories invalid' => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'criteria'      => [
						[
							'criteria_id' => 'favorite_categories',
							'value'       => [ 9999 ],
						],
					],
					'configuration' => [
						'favorite_categories' => [ 'string' ],
					],
				],
				false,
			],
			'valid criteria'         => [
				[
					'name'          => 'Test Segment',
					'id'            => 1001,
					'priority'      => 10,
					'configuration' => [],
					'criteria'      => [
						[
							'criteria_id' => 'favorite_categories',
							'value'       => [ 9999 ],
						],
						[
							'criteria_id' => 'favorite_categories',
							'value'       => [ 'string' ],
						],
						[
							'criteria_id' => 'articles_read',
							'value'       => [
								'min' => 5,
								'max' => 20,
							],
						],
						[
							'criteria_id' => 'newsletter',
							'value'       => 'is_subscriber',
						],
						[
							'criteria_id' => 'boolean',
							'value'       => true,
						],
						[
							'criteria_id' => 'integer',
							'value'       => 123,
						],
					],
				],
				true,
			],
			'invalid criteria1'      => [
				[
					'name'     => 'Test Segment',
					'id'       => 1001,
					'priority' => 10,
					'criteria' => [
						[
							'criteria_id' => 'favorite_categories',
							'value'       => [ [ 'array of arrays ' ] ],
						],
					],
				],
				false,
			],
			'invalid criteria2'      => [
				[
					'name'     => 'Test Segment',
					'id'       => 1001,
					'priority' => 10,
					'criteria' => [
						[
							'criteria_id' => 'articles_read',
							'value'       => [
								'min'        => 5,
								'max'        => 20,
								'additional' => 34,
							],
						],
					],
				],
				false,
			],

		];
	}

	/**
	 * Tests the Segments Schema
	 *
	 * @param array $value The value to be checked.
	 * @param bool  $expected_result The expected result.
	 * @return void
	 * @dataProvider segments_data
	 */
	public function test_segments_schema( $value, $expected_result ) {
		$schema = new Newspack\Campaigns\Schemas\Segments( $value );
		$this->assertSame( $expected_result, $schema->is_valid() );
	}

	/**
	 * A decimal min/max range value validates against the segment criteria schema.
	 */
	public function test_segment_criteria_allows_decimal_range() {
		$schema = \Newspack_Segments_Model::get_meta_schema()['criteria']['items']['properties']['value'];
		$valid  = rest_validate_value_from_schema(
			[
				'min' => 10.5,
				'max' => 99.99,
			],
			$schema
		);
		$this->assertNotWPError( $valid );
	}
}
