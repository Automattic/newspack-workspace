<?php
/**
 * A minimal WooCommerce coupon, read from `$GLOBALS['newspack_test_coupons']`, keyed by code.
 *
 * @package Newspack\Tests
 */

if ( ! class_exists( 'WC_Coupon' ) ) {
	/**
	 * Mock coupon.
	 */
	class WC_Coupon {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
		/**
		 * Coupon data.
		 *
		 * @var array
		 */
		private $data = [];

		/**
		 * Load a coupon by code or ID.
		 *
		 * @param string|int $code_or_id Code or ID.
		 * @throws Exception For a coupon marked `stale`, as WooCommerce does when a cached code points at a deleted post.
		 */
		public function __construct( $code_or_id = '' ) {
			foreach ( (array) ( $GLOBALS['newspack_test_coupons'] ?? [] ) as $code => $data ) {
				if ( (string) $code === (string) $code_or_id || (int) ( $data['id'] ?? 0 ) === (int) $code_or_id ) {
					if ( ! empty( $data['stale'] ) ) {
						throw new Exception( 'Invalid coupon.' );
					}
					$this->data = array_merge(
						[
							'code'                        => (string) $code,
							'status'                      => 'publish',
							'discount_type'               => 'percent',
							'amount'                      => 0,
							'date_expires'                => null,
							'usage_limit'                 => 0,
							'usage_count'                 => 0,
							'usage_limit_per_user'        => 0,
							'used_by'                     => [],
							'product_ids'                 => [],
							'excluded_product_ids'        => [],
							'product_categories'          => [],
							'excluded_product_categories' => [],
							'email_restrictions'          => [],
						],
						$data
					);
					return;
				}
			}
		}

		/**
		 * Read a property, or a default.
		 *
		 * @param string $name    Property.
		 * @param mixed  $default Default.
		 * @return mixed
		 */
		private function get( $name, $default = null ) {
			return $this->data[ $name ] ?? $default;
		}

		/** ID. */
		public function get_id() {
			return (int) $this->get( 'id', 0 );
		}

		/** Code. */
		public function get_code() {
			return (string) $this->get( 'code', '' );
		}

		/** Post status. */
		public function get_status() {
			return (string) $this->get( 'status', '' );
		}

		/** Discount type. */
		public function get_discount_type() {
			return (string) $this->get( 'discount_type', '' );
		}

		/** Amount. */
		public function get_amount() {
			return $this->get( 'amount', 0 );
		}

		/** Expiry date. */
		public function get_date_expires() {
			$expires = $this->get( 'date_expires' );
			return $expires ? new WC_DateTime( '@' . (int) $expires ) : null;
		}

		/** Usage limit. */
		public function get_usage_limit() {
			return (int) $this->get( 'usage_limit', 0 );
		}

		/** Usage count. */
		public function get_usage_count() {
			return (int) $this->get( 'usage_count', 0 );
		}

		/** Usage limit per user. */
		public function get_usage_limit_per_user() {
			return (int) $this->get( 'usage_limit_per_user', 0 );
		}

		/** Who used it. */
		public function get_used_by() {
			return (array) $this->get( 'used_by', [] );
		}

		/** Products it's for. */
		public function get_product_ids() {
			return (array) $this->get( 'product_ids', [] );
		}

		/** Products it isn't for. */
		public function get_excluded_product_ids() {
			return (array) $this->get( 'excluded_product_ids', [] );
		}

		/** Whether it leaves out sale items. */
		public function get_exclude_sale_items() {
			return (bool) $this->get( 'exclude_sale_items', false );
		}

		/** Least to spend. */
		public function get_minimum_amount() {
			return (string) $this->get( 'minimum_amount', '' );
		}

		/** Most to spend. */
		public function get_maximum_amount() {
			return (string) $this->get( 'maximum_amount', '' );
		}

		/** Categories it's for. */
		public function get_product_categories() {
			return (array) $this->get( 'product_categories', [] );
		}

		/** Categories it isn't for. */
		public function get_excluded_product_categories() {
			return (array) $this->get( 'excluded_product_categories', [] );
		}

		/**
		 * Meta value.
		 *
		 * @param string $key Meta key.
		 * @return mixed
		 */
		public function get_meta( $key ) {
			return $this->data['meta'][ $key ] ?? '';
		}

		/** Allowed emails. */
		public function get_email_restrictions() {
			return (array) $this->get( 'email_restrictions', [] );
		}
	}
}
