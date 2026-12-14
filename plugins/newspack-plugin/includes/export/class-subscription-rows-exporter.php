<?php
/**
 * Builds subscription rows, one per subscription or one per reader.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-csv-batch-exporter.php';

/**
 * Row building shared by the exports that write subscription rows.
 *
 * Extensibility contract (used by the group-subscription export, NPPD-1719,
 * the same way Memberships-for-Teams extended the WC Memberships export):
 * - `newspack_subscriptions_export_headers` filters the column id => label map.
 * - `newspack_subscriptions_export_row` filters each row (keyed by column id).
 *   In per-member mode it runs once per subscription, before the reader
 *   columns are added; `newspack_subscriptions_export_member_row` then runs
 *   on each reader's row. `last_active` is in both column sets, and the
 *   reader's value replaces the subscription's, so per-member changes to it
 *   belong in the member row filter.
 * - Once any product is print, a Print column ends the core columns. It joins
 *   them before `newspack_subscriptions_export_headers` and
 *   `newspack_subscriptions_export_row` run, so an extension can move or drop
 *   it, and the columns an extension appends stay after it (C5). Which
 *   products are print is decided once per run (see get_run_print_product_ids()).
 *
 * This class must only be loaded after WooCommerce's WC_CSV_Batch_Exporter
 * abstract (see CSV_Exports::load_exporter_dependencies()).
 */
abstract class Subscription_Rows_Exporter extends CSV_Batch_Exporter {

	/**
	 * Whether the export writes one row per reader with access rather than one
	 * per subscription.
	 *
	 * @return bool
	 */
	abstract protected function uses_member_rows(): bool;

	/**
	 * Whether set_filename() has named an export run. A run reads its print
	 * products from its pin; anything else reads the live set.
	 *
	 * @var bool
	 */
	private bool $in_run = false;

	/**
	 * The run's print product IDs, once read in this request.
	 *
	 * @var int[]|null
	 */
	private ?array $run_print_product_ids = null;

	/**
	 * Whether the column set is still the one the parent constructor built.
	 *
	 * The constructor builds it before the run's filename is known, so it
	 * leaves the Print column out rather than load the catalog on every step
	 * of a run that has its print set pinned already. set_export_config(), or
	 * the first read of the columns, builds the full set.
	 *
	 * @var bool
	 */
	private bool $columns_provisional = true;

	/**
	 * Name the export run.
	 *
	 * @param string $filename The run's filename.
	 */
	public function set_filename( $filename ) {
		parent::set_filename( $filename );
		$this->in_run                = true;
		$this->run_print_product_ids = null;
	}

	/**
	 * Set the export options, and build the column set for them.
	 *
	 * @param array $config Export config.
	 */
	public function set_export_config( array $config ): void {
		$this->columns_provisional = false;
		parent::set_export_config( $config );
	}

	/**
	 * The column id => label map, built in full on first read if the export
	 * was never configured (see $columns_provisional).
	 *
	 * @return array
	 */
	public function get_column_names() {
		if ( $this->columns_provisional ) {
			$this->columns_provisional = false;
			$this->set_column_names( $this->get_default_column_names() );
		}
		return parent::get_column_names();
	}

	/**
	 * The print product IDs this export works from, fixed for the whole run.
	 *
	 * Each AJAX step is a new request, and Print_Products memoizes only per
	 * request. Reading the live set on every step would let a product marked
	 * or unmarked mid-run add or drop the Print column between steps, though
	 * WooCommerce writes the header row once, on the last step; under "Print
	 * only" it would also change the set the offsets page over, skipping or
	 * repeating subscriptions. Resolving the set also loads the store's whole
	 * catalog of subscription products and variations.
	 *
	 * So step 1 resolves it and pins it in a transient keyed by the run's
	 * filename, which is unique per run, as the pinned total is (see
	 * pin_total_rows()). It lives for a day, the export files' own window, and
	 * every step slides that window forward. If it is lost mid-run (expired, or
	 * evicted by a persistent object cache), the run re-resolves and re-pins
	 * the live set, as a lost total falls back to the live count.
	 * clear_pinned_total() drops it when the run ends.
	 *
	 * An exporter with no run filename (a direct caller) reads the live set.
	 *
	 * @return int[]
	 */
	protected function get_run_print_product_ids(): array {
		if ( ! $this->in_run ) {
			return Print_Products::get_print_product_ids();
		}
		if ( null === $this->run_print_product_ids ) {
			$transient                   = $this->get_print_ids_transient();
			$pinned                      = \get_transient( $transient );
			$this->run_print_product_ids = is_array( $pinned ) ? array_map( 'intval', $pinned ) : Print_Products::get_print_product_ids();
			\set_transient( $transient, $this->run_print_product_ids, DAY_IN_SECONDS );
		}
		return $this->run_print_product_ids;
	}

	/**
	 * Transient key holding the run's pinned print product IDs.
	 *
	 * @return string
	 */
	private function get_print_ids_transient(): string {
		return 'newspack_export_print_ids_' . md5( $this->get_filename() );
	}

	/**
	 * End the run: drop its pinned total and its pinned print set.
	 */
	public function clear_pinned_total(): void {
		parent::clear_pinned_total();
		\delete_transient( $this->get_print_ids_transient() );
	}

	/**
	 * Whether any line item of a subscription is one of the run's print
	 * products. Print_Products::is_print_subscription() reads the live set,
	 * which can change mid-run.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return bool
	 */
	protected function is_run_print_subscription( \WC_Subscription $subscription ): bool {
		$print_ids = array_flip( $this->get_run_print_product_ids() );
		if ( empty( $print_ids ) ) {
			return false;
		}
		foreach ( $subscription->get_items() as $item ) {
			if ( isset( $print_ids[ (int) \wcs_get_canonical_product_id( $item ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the export carries the Print column.
	 *
	 * Only once at least one of the run's products is print, after the
	 * `newspack_is_print_product` filter. Every other site keeps both files
	 * exactly as they were, CLI output included (D12).
	 *
	 * @return bool
	 */
	protected function has_print_column(): bool {
		return ! empty( $this->get_run_print_product_ids() );
	}

	/**
	 * Whether the export keeps only print subscriptions ("Print subscriptions
	 * only" in the dialog).
	 *
	 * Such an export lists who gets the copies, so each print subscription gives
	 * one row, its holder's: the owner, or the gift recipient. A group's members
	 * get none, since the group's copies go to the holder; the Quantities column
	 * carries how many (D11).
	 *
	 * @return bool
	 */
	protected function is_print_only(): bool {
		return ! empty( $this->export_config['print_only'] );
	}

	/**
	 * Default column id => label map.
	 *
	 * The reader columns lead only when the export writes one row per reader.
	 *
	 * @return array
	 */
	public function get_default_column_names() {
		// Last Active is keyed the same in both modes: leading with it here moves
		// the column from the customer's details to the reader's.
		$member_columns = $this->uses_member_rows()
			? [
				'member_id'         => __( 'User ID', 'newspack-plugin' ),
				'member_username'   => __( 'Username', 'newspack-plugin' ),
				'member_email'      => __( 'Email', 'newspack-plugin' ),
				'member_first_name' => __( 'First Name', 'newspack-plugin' ),
				'member_last_name'  => __( 'Last Name', 'newspack-plugin' ),
				'last_active'       => __( 'Last Active', 'newspack-plugin' ),
				'access_through'    => __( 'Access Through', 'newspack-plugin' ),
				'group_name'        => __( 'Group Name', 'newspack-plugin' ),
				'member_since'      => __( 'Member Since', 'newspack-plugin' ),
			]
			: [];
		/**
		 * Filters the subscriptions export columns.
		 *
		 * Pair with `newspack_subscriptions_export_row` to add custom columns.
		 *
		 * @param array $columns Column id => label map.
		 */
		return apply_filters(
			'newspack_subscriptions_export_headers',
			array_merge(
				$member_columns,
				[
					'subscription_id'     => __( 'Subscription ID', 'newspack-plugin' ),
					'status'              => __( 'Status', 'newspack-plugin' ),
					'date_created'        => __( 'Date Created', 'newspack-plugin' ),
					'start_date'          => __( 'Start Date', 'newspack-plugin' ),
					'trial_end_date'      => __( 'Trial End Date', 'newspack-plugin' ),
					'next_payment_date'   => __( 'Next Payment Date', 'newspack-plugin' ),
					'last_payment_date'   => __( 'Last Payment Date', 'newspack-plugin' ),
					'end_date'            => __( 'End Date', 'newspack-plugin' ),
					'billing_period'      => __( 'Billing Period', 'newspack-plugin' ),
					'billing_interval'    => __( 'Billing Interval', 'newspack-plugin' ),
					'product_ids'         => __( 'Product IDs', 'newspack-plugin' ),
					'product_names'       => __( 'Product Names', 'newspack-plugin' ),
					'quantities'          => __( 'Quantities', 'newspack-plugin' ),
					'total'               => __( 'Total', 'newspack-plugin' ),
					'currency'            => __( 'Currency', 'newspack-plugin' ),
					'payment_method'      => __( 'Payment Method', 'newspack-plugin' ),
					'customer_id'         => __( 'Customer ID', 'newspack-plugin' ),
					'customer_username'   => __( 'Customer Username', 'newspack-plugin' ),
					'customer_email'      => __( 'Customer Email', 'newspack-plugin' ),
					'customer_first_name' => __( 'Customer First Name', 'newspack-plugin' ),
					'customer_last_name'  => __( 'Customer Last Name', 'newspack-plugin' ),
					'last_active'         => __( 'Last Active', 'newspack-plugin' ),
					'parent_order_id'     => __( 'Parent Order ID', 'newspack-plugin' ),
				],
				self::get_address_column_labels(),
				! $this->columns_provisional && $this->has_print_column() ? [ 'print' => __( 'Print', 'newspack-plugin' ) ] : []
			)
		);
	}

	/**
	 * A line item's product name as WooCommerce gives it now.
	 *
	 * The name saved on the order can hold only the variation ("Monthly") or a
	 * name the product has since dropped, so the export reads the product. For
	 * a variation, that is WooCommerce's variation title, which carries the
	 * attributes except where WooCommerce leaves them out (three or more).
	 *
	 * An item whose variation was deleted resolves to the variable product
	 * itself, whose name says nothing about the plan, so that product's name
	 * leads the saved one. The saved name stands alone only when the product
	 * no longer exists.
	 *
	 * @param \WC_Order_Item_Product $item The line item.
	 * @return string
	 */
	private static function get_product_name( \WC_Order_Item_Product $item ): string {
		$saved_name = (string) $item->get_name();
		$product    = $item->get_product();
		if ( ! $product ) {
			return $saved_name;
		}
		$product_name = (string) $product->get_name();
		if ( ! $product->is_type( [ 'variable', 'variable-subscription' ] ) ) {
			return $product_name;
		}
		$saved_name_has_product = $saved_name === $product_name || str_starts_with( $saved_name, $product_name . ' - ' );
		return $saved_name_has_product ? $saved_name : $product_name . ' - ' . $saved_name;
	}

	/**
	 * Build one CSV row (raw values; escaping happens at write time via
	 * WC_CSV_Exporter::format_data()).
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return array Row keyed by column id.
	 */
	public function get_row_data( $subscription ) {
		$product_ids   = [];
		$product_names = [];
		$quantities    = [];
		foreach ( $subscription->get_items() as $item ) {
			$product_ids[]   = \wcs_get_canonical_product_id( $item );
			$product_names[] = self::get_product_name( $item );
			$quantities[]    = $item->get_quantity();
		}

		$customer_id = (int) $subscription->get_customer_id();
		$user        = $customer_id ? \get_user_by( 'id', $customer_id ) : false;

		$payment_method = (string) $subscription->get_payment_method_title();
		if ( '' === $payment_method && $subscription->is_manual() ) {
			$payment_method = __( 'Manual renewal', 'newspack-plugin' );
		}

		$date_created = $subscription->get_date_created();

		$row = [
			'subscription_id'     => $subscription->get_id(),
			'status'              => $subscription->get_status(),
			'date_created'        => $this->format_export_date( $date_created ? $date_created->date( CSV_Exports::DEFAULT_DATE_FORMAT ) : '' ),
			'start_date'          => $this->format_export_date( self::get_date_field( $subscription, 'start' ) ),
			'trial_end_date'      => $this->format_export_date( self::get_date_field( $subscription, 'trial_end' ) ),
			'next_payment_date'   => $this->format_export_date( self::get_date_field( $subscription, 'next_payment' ) ),
			'last_payment_date'   => $this->format_export_date( self::get_date_field( $subscription, 'last_order_date_created' ) ),
			'end_date'            => $this->format_export_date( self::get_date_field( $subscription, 'end' ) ),
			'billing_period'      => $subscription->get_billing_period(),
			'billing_interval'    => $subscription->get_billing_interval(),
			'product_ids'         => implode( ', ', $product_ids ),
			'product_names'       => $this->implode_values( $product_names ),
			'quantities'          => implode( ', ', $quantities ),
			'total'               => $subscription->get_total(),
			'currency'            => $subscription->get_currency(),
			'payment_method'      => $payment_method,
			'customer_id'         => $customer_id,
			'customer_username'   => $user ? $user->user_login : '',
			'customer_email'      => $user ? $user->user_email : '',
			'customer_first_name' => $user ? $user->first_name : '',
			'customer_last_name'  => $user ? $user->last_name : '',
			'last_active'         => $user ? $this->get_last_active( $customer_id ) : '',
			'parent_order_id'     => $subscription->get_parent_id(),
			'billing_first_name'  => $subscription->get_billing_first_name(),
			'billing_last_name'   => $subscription->get_billing_last_name(),
			'billing_company'     => $subscription->get_billing_company(),
			'billing_address_1'   => $subscription->get_billing_address_1(),
			'billing_address_2'   => $subscription->get_billing_address_2(),
			'billing_city'        => $subscription->get_billing_city(),
			'billing_state'       => $subscription->get_billing_state(),
			'billing_postcode'    => $subscription->get_billing_postcode(),
			'billing_country'     => $subscription->get_billing_country(),
			'billing_email'       => $subscription->get_billing_email(),
			'billing_phone'       => $subscription->get_billing_phone(),
			'shipping_first_name' => $subscription->get_shipping_first_name(),
			'shipping_last_name'  => $subscription->get_shipping_last_name(),
			'shipping_company'    => $subscription->get_shipping_company(),
			'shipping_address_1'  => $subscription->get_shipping_address_1(),
			'shipping_address_2'  => $subscription->get_shipping_address_2(),
			'shipping_city'       => $subscription->get_shipping_city(),
			'shipping_state'      => $subscription->get_shipping_state(),
			'shipping_postcode'   => $subscription->get_shipping_postcode(),
			'shipping_country'    => $subscription->get_shipping_country(),
		];
		if ( $this->has_print_column() ) {
			// A fixed English value, like Access Through's, so a mailing list
			// built on it reads the same whatever the site's language.
			$row['print'] = $this->is_run_print_subscription( $subscription ) ? 'Yes' : '';
		}

		/**
		 * Filters a subscriptions export row.
		 *
		 * Pair with `newspack_subscriptions_export_headers` to add custom columns.
		 *
		 * @param array            $row          Row values keyed by column id.
		 * @param \WC_Subscription $subscription The subscription being exported.
		 */
		return apply_filters( 'newspack_subscriptions_export_row', $row, $subscription );
	}

	/**
	 * Build the per-member rows for one subscription: one row per reader with
	 * access, in the order Subscription_Readers::readers() returns them. Every
	 * row carries the subscription's own columns unchanged, so each one can be
	 * matched back to its subscription. Only Last Active differs: it describes
	 * the row's reader.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param array|null       $group        The group, from Subscription_Readers::group().
	 * @return array[] Rows keyed by column id.
	 */
	protected function get_member_rows( \WC_Subscription $subscription, ?array $group ): array {
		$subscription_row = $this->get_row_data( $subscription );
		$group_name       = $group ? $group['name'] : '';
		$rows             = [];
		foreach ( Subscription_Readers::readers( $subscription, $group ) as $user_id => $access_through ) {
			// A print-only export lists the holder alone (D11). The member rows
			// are skipped before they're built, so the member row filter never
			// sees a row the file won't hold.
			if ( 'group member' === $access_through && $this->is_print_only() ) {
				continue;
			}
			$rows[] = $this->build_member_row( $subscription, $subscription_row, $user_id, $access_through, $group_name );
		}
		return $rows;
	}

	/**
	 * Build one reader's row from the subscription's row.
	 *
	 * Print says Yes only on the holder's row: a group's copies go to its
	 * holder, so a member's row leaves it blank (D11).
	 *
	 * @param \WC_Subscription $subscription     The subscription granting access.
	 * @param array            $subscription_row The subscription's row, from get_row_data().
	 * @param int              $user_id          The reader's user ID.
	 * @param string           $access_through   'owner', 'gift recipient' or 'group member'.
	 * @param string           $group_name       The group's name, or '' when not a group.
	 * @return array Row keyed by column id.
	 */
	protected function build_member_row( \WC_Subscription $subscription, array $subscription_row, int $user_id, string $access_through, string $group_name ): array {
		$row = array_merge( $subscription_row, $this->get_member_columns( $user_id, $access_through, $group_name, $subscription ) );
		// Only where the row still has the cell: an extension's row filter may have dropped it.
		if ( 'group member' === $access_through && array_key_exists( 'print', $row ) ) {
			$row['print'] = '';
		}

		/**
		 * Filters a per-member subscriptions export row.
		 *
		 * Runs on each reader's row after `newspack_subscriptions_export_row`
		 * has run once on the subscription's columns, so it sees the reader
		 * columns too.
		 *
		 * @param array            $row          Row values keyed by column id.
		 * @param \WC_Subscription $subscription The subscription granting access.
		 * @param int              $user_id      The reader's user ID.
		 */
		return apply_filters( 'newspack_subscriptions_export_member_row', $row, $subscription, $user_id );
	}


	/**
	 * The reader columns of a per-member row.
	 *
	 * @param int                   $user_id        The reader's user ID.
	 * @param string                $access_through 'owner', 'gift recipient' or 'group member'.
	 * @param string                $group_name     The group's name, or '' when not a group.
	 * @param \WC_Subscription|null $subscription   The subscription granting access, or null for a
	 *                                              reader who holds none.
	 * @return array Values keyed by column id.
	 */
	protected function get_member_columns( int $user_id, string $access_through, string $group_name, ?\WC_Subscription $subscription ): array {
		$user = $user_id ? \get_user_by( 'id', $user_id ) : false;
		return [
			'member_id'         => $user ? $user_id : '',
			'member_username'   => $user ? $user->user_login : '',
			'member_email'      => $user ? $user->user_email : '',
			'member_first_name' => $user ? $user->first_name : '',
			'member_last_name'  => $user ? $user->last_name : '',
			'last_active'       => $user ? $this->get_last_active( $user_id ) : '',
			'access_through'    => $access_through,
			'group_name'        => $group_name,
			'member_since'      => $user && $subscription ? $this->get_member_since( $user_id, $access_through, $subscription ) : '',
		];
	}

	/**
	 * When the reader got access through the subscription: when a group
	 * member joined the group, or the subscription's start for its owner or
	 * gift recipient. Both are UTC, like Start Date and the other schedule
	 * dates, so an owner's Member Since matches their Start Date; Date Created
	 * and Last Active are site-local. An owner who took a group over still
	 * shows its start, since no date is kept for the handover. A member with
	 * no recorded join date gets '', since the subscription's start would
	 * date their access before they had it.
	 *
	 * @param int              $user_id        The reader's user ID.
	 * @param string           $access_through 'owner', 'gift recipient' or 'group member'.
	 * @param \WC_Subscription $subscription   The subscription granting access.
	 * @return string
	 */
	private function get_member_since( int $user_id, string $access_through, \WC_Subscription $subscription ): string {
		if ( 'group member' !== $access_through ) {
			return $this->format_export_date( self::get_date_field( $subscription, 'start' ) );
		}
		$joined_at = (int) Group_Subscription::get_member_joined_at( $user_id, $subscription );
		return $joined_at > 0
			? $this->format_export_date( gmdate( CSV_Exports::DEFAULT_DATE_FORMAT, $joined_at ) )
			: '';
	}

	/**
	 * When WooCommerce last recorded a reader as active.
	 *
	 * Not always a visit. Besides logins and logged-in visits, WooCommerce
	 * records the customer of an order when that customer changes and, where it
	 * writes orders to the posts table (posts storage, or HPOS with
	 * compatibility sync), when the order is first written there: automatic
	 * renewals and sync backfills included.
	 *
	 * In the site's timezone, like Date Created but unlike the schedule dates,
	 * which are in UTC: the WooCommerce Memberships export used it, and
	 * publishers reconcile against their earlier exports. WooCommerce before
	 * 10.4 stored the UTC day as midnight UTC, so on sites west of UTC a date
	 * from that time is the evening before.
	 *
	 * The Subscribers screen's Last seen and the synced Last Active contact
	 * field report Newspack reader activity instead.
	 *
	 * @param int $user_id The reader's user ID.
	 * @return string Formatted date, or '' when WooCommerce has no record.
	 */
	protected function get_last_active( int $user_id ): string {
		$timestamp = (int) \get_user_meta( $user_id, 'wc_last_active', true );
		return $timestamp > 0
			? $this->format_export_date( (string) \wp_date( CSV_Exports::DEFAULT_DATE_FORMAT, $timestamp ) )
			: '';
	}

	/**
	 * Get a schedule date as a string, normalizing empty (0) dates to ''.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param string           $date_type    Date type, e.g. 'start', 'next_payment'.
	 * @return string
	 */
	protected static function get_date_field( $subscription, $date_type ) {
		$date = $subscription->get_date( $date_type );
		return $date ? (string) $date : '';
	}

	/**
	 * Load users into the object cache in one query, so per-row user lookups
	 * don't each cost one.
	 *
	 * @param int[] $user_ids User IDs. Duplicates and zeros are ignored.
	 */
	protected function prime_users( array $user_ids ): void {
		$user_ids = array_unique( array_filter( array_map( 'intval', $user_ids ) ) );
		if ( ! empty( $user_ids ) && function_exists( 'cache_users' ) ) {
			\cache_users( $user_ids );
		}
	}
}
