<?php
/**
 * Helpers shared by the reader lifecycle email tests.
 *
 * @package Newspack\Tests
 */

use Newspack\Emails;
use Newspack\WooCommerce_Products;

/**
 * Publishes email posts, registers configs and reads what was sent.
 */
trait Lifecycle_Email_Test_Helpers {
	/**
	 * Email posts created by the test.
	 *
	 * @var int[]
	 */
	private $lifecycle_email_posts = [];

	/**
	 * Config callbacks added by the test.
	 *
	 * @var callable[]
	 */
	private $lifecycle_config_callbacks = [];

	/**
	 * Register an email config for the test.
	 *
	 * @param callable $callback `newspack_email_configs` callback.
	 */
	private function register_email_config( callable $callback ): void {
		add_filter( 'newspack_email_configs', $callback );
		$this->lifecycle_config_callbacks[] = $callback;
		Emails::reset_email_configs_cache();
	}

	/**
	 * Create the post behind an email.
	 *
	 * @param string $type    Email config name.
	 * @param string $subject Subject.
	 * @param string $html    Email HTML.
	 * @param string $status  Post status: publish is on, draft is off.
	 * @return int Post ID.
	 */
	private function create_email_post( string $type, string $subject, string $html, string $status = 'publish' ): int {
		update_option( 'newspack_email_templates_migrated', 'v1' );
		$post_id = wp_insert_post(
			[
				'post_type'   => Emails::POST_TYPE,
				'post_status' => $status,
				'post_title'  => $subject,
				'meta_input'  => [
					Emails::EMAIL_CONFIG_NAME_META         => $type,
					\Newspack_Newsletters::EMAIL_HTML_META => $html,
				],
			]
		);
		$this->lifecycle_email_posts[] = $post_id;
		return $post_id;
	}

	/**
	 * Undo what the helpers set up.
	 */
	private function tear_down_lifecycle_emails(): void {
		foreach ( $this->lifecycle_config_callbacks as $callback ) {
			remove_filter( 'newspack_email_configs', $callback );
		}
		foreach ( $this->lifecycle_email_posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->lifecycle_config_callbacks = [];
		$this->lifecycle_email_posts      = [];
		Emails::reset_email_configs_cache();
		reset_phpmailer_instance();
	}

	/**
	 * How many emails were sent.
	 *
	 * @return int
	 */
	private function sent_count(): int {
		return count( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * The last email sent.
	 *
	 * @return object|false
	 */
	private function last_sent() {
		$mailer = tests_retrieve_phpmailer_instance();
		return $mailer->get_sent( count( $mailer->mock_sent ) - 1 );
	}

	/**
	 * Create a product, flagged as a donation or not.
	 *
	 * @param bool $donation Whether it's a donation product.
	 * @return int Product ID.
	 */
	private function create_product( bool $donation ): int {
		$product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		if ( $donation ) {
			update_post_meta( $product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		}
		wc_create_mock_product(
			[
				'id'   => $product_id,
				'name' => $donation ? 'Donation' : 'Membership',
			]
		);
		return $product_id;
	}

	/**
	 * Create a subscription to a donation or a regular product.
	 *
	 * @param array $data     Subscription data.
	 * @param bool  $donation Whether it's a recurring donation.
	 * @return WC_Subscription
	 */
	private function create_subscription( array $data = [], bool $donation = false ): WC_Subscription {
		return wcs_create_subscription(
			array_merge(
				[
					'status'             => 'active',
					'customer_id'        => self::factory()->user->create( [ 'role' => 'subscriber' ] ),
					'billing_email'      => 'reader@example.test',
					'billing_first_name' => 'Sam',
					'items'              => [ new WC_Order_Item_Product( [ 'product_id' => $this->create_product( $donation ) ] ) ],
				],
				$data
			)
		);
	}
}
