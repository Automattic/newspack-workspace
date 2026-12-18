<?php
/**
 * Newspack batched CSV exporter for WooCommerce Subscriptions.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-subscription-rows-exporter.php';

/**
 * Exports WooCommerce Subscriptions to CSV in pages, honoring the
 * subscriptions admin list filters (status, product, customer, payment
 * method, group, search, month), and narrowing them to print subscriptions
 * when the dialog asks.
 *
 * Extensibility contract (used by the group-subscription export, NPPD-1719,
 * the same way Memberships-for-Teams extended the WC Memberships export):
 * - `newspack_subscriptions_export_headers`, `newspack_subscriptions_export_row`
 *   and `newspack_subscriptions_export_member_row` fire from
 *   Subscription_Rows_Exporter, which builds the rows.
 * - `newspack_subscriptions_export_query_args` filters the query args built
 *   from the captured list params and the chosen export options.
 *
 * This class must only be loaded after WooCommerce's WC_CSV_Batch_Exporter
 * abstract (see CSV_Exports::load_exporter_dependencies()).
 */
class Subscriptions_CSV_Exporter extends Subscription_Rows_Exporter {

	/**
	 * Type of export, used in WC filter names.
	 *
	 * @var string
	 */
	protected $export_type = 'newspack_subscriptions';

	/**
	 * How many subscriptions the current page fetched. In per-member mode the
	 * page writes more rows than that, so progress is counted in these.
	 *
	 * @var int
	 */
	private int $page_subscription_count = 0;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->filename = 'newspack-subscriptions-export.csv';
		parent::__construct();
	}

	/**
	 * Translate captured admin-list query params into wc_get_orders-style args
	 * for wcs_get_orders_with_meta_query(). Handles both the HPOS and legacy
	 * CPT list-table param shapes.
	 *
	 * List-table sorting params are intentionally ignored: the export order is
	 * always ID ascending (CSV consumers re-sort; a deterministic, insert-
	 * stable key keeps offset pagination consistent when subscriptions are
	 * created mid-export — both order datastores map 'ID' to the primary key).
	 *
	 * @param array      $params            Parsed query-string params from the admin list.
	 * @param string     $cache_key         Per-run cache key (the export filename) used to
	 *                                      memoize the product-filter ID set across the
	 *                                      run's pages; '' disables caching (the default,
	 *                                      keeping the method pure for direct callers).
	 * @param array      $config            Export options chosen in the export dialog.
	 * @param int[]|null $print_product_ids The run's print product IDs, for "Print only"
	 *                                      (see Subscription_Rows_Exporter::
	 *                                      get_run_print_product_ids()); null reads the
	 *                                      live set.
	 * @return array Query args.
	 */
	public static function build_query_args( array $params, string $cache_key = '', array $config = [], ?array $print_product_ids = null ): array {
		// Array-shaped params (a mangled ?m[]=... URL) would TypeError in the
		// string handling below; degrade to "filter ignored" instead.
		$params = array_filter( \wc_clean( $params ), 'is_scalar' );
		$args   = [
			'type'    => 'shop_subscription',
			'orderby' => 'ID',
			'order'   => 'ASC',
		];

		// Status: the dialog's selection supersedes the list's status tab, which
		// can only ever hold one status. CPT lists send post_status, HPOS lists
		// send status. With neither, export every status, matching the admin
		// list's "All" view — and once a selection has been submitted, clearing
		// every checkbox means every status rather than "keep the status tab",
		// except on a view the dialog has no checkbox for (Trash), where there
		// was nothing to clear.
		$status = '';
		if ( ! empty( $params['post_status'] ) ) {
			$status = $params['post_status'];
		} elseif ( ! empty( $params['status'] ) ) {
			$status = $params['status'];
		}
		$offered_statuses = array_keys( \wcs_get_subscription_statuses() );
		if ( ! empty( $config['statuses'] ) ) {
			$args['status'] = $config['statuses'];
		} elseif ( '' === $status || 'all' === $status ) {
			$args['status'] = $offered_statuses;
		} elseif ( ! empty( $config['selection_submitted'] ) && in_array( \wcs_sanitize_subscription_status_key( $status ), $offered_statuses, true ) ) {
			$args['status'] = $offered_statuses;
		} else {
			$args['status'] = [ \wcs_sanitize_subscription_status_key( $status ) ];
		}

		// Product filter: resolve to a subscription ID set, intersected with
		// any other ID restriction. Never pass product_id to the query
		// functions directly — that path runs unpaged.
		if ( ! empty( $params['_wcs_product'] ) ) {
			$product_subscription_ids = self::get_product_subscription_ids( absint( $params['_wcs_product'] ), $cache_key );
			$args                     = \WCS_Admin_Post_Types::set_post__in_query_var( $args, $product_subscription_ids );
		}

		// Print only: the subscriptions holding any print product, resolved like
		// the product filter and intersected with the other ID restrictions. With
		// no print product the set is empty, which matches nothing, so the file
		// holds the headers alone. Per-member rows are cut to the holder's in
		// get_member_rows().
		if ( ! empty( $config['print_only'] ) ) {
			$print_subscription_ids = self::get_print_subscription_ids( $print_product_ids ?? Print_Products::get_print_product_ids(), $cache_key );
			$args                   = \WCS_Admin_Post_Types::set_post__in_query_var( $args, $print_subscription_ids );
		}

		// Customer filter.
		if ( ! empty( $params['_customer_user'] ) ) {
			$customer_subscription_ids = \WCS_Customer_Store::instance()->get_users_subscription_ids( absint( $params['_customer_user'] ) );
			$args                      = \WCS_Admin_Post_Types::set_post__in_query_var( $args, $customer_subscription_ids );
		}

		// Payment method filter (mirrors WCS's own list filter semantics).
		if ( ! empty( $params['_payment_method'] ) ) {
			if ( '_manual_renewal' === $params['_payment_method'] ) {
				$args['meta_query'][] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'key'   => '_requires_manual_renewal',
					'value' => 'true',
				];
			} else {
				$args['payment_method'] = $params['_payment_method'];
			}
		}

		// Newspack group-subscription filter.
		if (
			! empty( $params['_newspack_group_subscription'] )
			&& in_array( $params['_newspack_group_subscription'], [ 'group', 'non-group' ], true )
			&& class_exists( __NAMESPACE__ . '\Group_Subscription_Settings' )
		) {
			$args = Group_Subscription_Settings::apply_group_filter(
				$args,
				$params['_newspack_group_subscription'],
				Group_Subscription_Settings::get_group_subscription_ids()
			);
		}

		// Search: native in HPOS mode; resolved to an ID set in CPT mode
		// (matching what each list table actually shows).
		if ( ! empty( $params['s'] ) ) {
			if ( \wcs_is_custom_order_tables_usage_enabled() ) {
				$args['s'] = $params['s'];
			} else {
				$args = \WCS_Admin_Post_Types::set_post__in_query_var( $args, \wcs_subscription_search( $params['s'] ) );
			}
		}

		// Month filter (m=YYYYMM) becomes an inclusive date_created range. The
		// dialog's own range supersedes it — it is the same filter, expressed
		// with day precision — and clearing the range in the dialog clears the
		// month filter with it rather than quietly restoring it.
		if ( ! empty( $config['date_from'] ) || ! empty( $config['date_to'] ) ) {
			$args['date_created'] = self::build_date_created_arg( $config );
		} elseif ( empty( $config['selection_submitted'] ) && ! empty( $params['m'] ) && preg_match( '/^\d{6}$/', $params['m'] ) ) {
			$year                 = substr( $params['m'], 0, 4 );
			$month                = substr( $params['m'], 4, 2 );
			$last_day             = gmdate( 't', gmmktime( 0, 0, 0, (int) $month, 1, (int) $year ) );
			$args['date_created'] = sprintf( '%1$s-%2$s-01...%1$s-%2$s-%3$s', $year, $month, $last_day );
		}

		/**
		 * Filters the subscriptions export query args.
		 *
		 * @param array $args   wc_get_orders-style query args.
		 * @param array $params The captured admin-list params.
		 * @param array $config The export options chosen in the export dialog.
		 */
		return apply_filters( 'newspack_subscriptions_export_query_args', $args, $params, $config );
	}

	/**
	 * Build the wc_get_orders date_created argument for the export's date range.
	 *
	 * WooCommerce reads a date argument at day precision in the site's
	 * timezone, so the bounds are passed as bare dates: a time component would
	 * be discarded, and writing one would suggest the boundary can be tuned by
	 * editing it. An open end is left open with the `<=` / `>=` prefixes
	 * WooCommerce's date arguments accept.
	 *
	 * @param array $config Export config.
	 * @return string
	 */
	private static function build_date_created_arg( array $config ): string {
		$from = ! empty( $config['date_from'] ) ? $config['date_from'] : '';
		$to   = ! empty( $config['date_to'] ) ? $config['date_to'] : '';
		if ( '' !== $from && '' !== $to ) {
			return $from . '...' . $to;
		}
		return '' !== $from ? '>=' . $from : '<=' . $to;
	}

	/**
	 * Resolve a product's subscription ID set, memoized for the duration of one
	 * export run.
	 *
	 * WCS resolves this via wcs_get_subscriptions_for_product(), an unpaged
	 * (LIMIT -1) query that — unlike the customer store — it does not cache, so
	 * a paged export would otherwise re-run it (and pass the full ID set as
	 * post__in) on every page. When a per-run cache key is given, the result is
	 * stored in a short-lived transient so it resolves once per run instead of
	 * once per page. The key is the export filename, which is unique per run,
	 * so a later run always re-resolves against current data.
	 *
	 * The cached set is as large as the product's subscription count, so on a
	 * very large site it can outgrow an object cache's per-entry ceiling — in
	 * which case set_transient() simply doesn't stick and every page re-runs
	 * the query, i.e. the pre-cache behavior. The same unbounded set is handed
	 * to post__in either way; that is inherent to WCS's product filter.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $cache_key  Per-run cache key, or '' to skip caching.
	 * @return int[] Subscription IDs.
	 */
	private static function get_product_subscription_ids( int $product_id, string $cache_key ): array {
		$transient = '' !== $cache_key
			? 'newspack_export_product_subs_' . md5( $cache_key . ':' . $product_id )
			: '';
		if ( '' !== $transient ) {
			$cached = \get_transient( $transient );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$ids = array_map( 'intval', array_keys( \wcs_get_subscriptions_for_product( $product_id ) ) );
		if ( '' !== $transient ) {
			\set_transient( $transient, $ids, HOUR_IN_SECONDS );
		}
		return $ids;
	}

	/**
	 * Get the IDs of the subscriptions holding any of the given print products.
	 *
	 * One query covers the whole set, however many variations a print offer has:
	 * wcs_get_subscriptions_for_product() takes a list of product and variation
	 * IDs. The result is cached for the run as get_product_subscription_ids()
	 * caches its own, keyed by the set as well, so a print set re-resolved mid-run
	 * (see Subscription_Rows_Exporter::get_run_print_product_ids()) doesn't read
	 * a stale result.
	 *
	 * @param int[]  $print_product_ids Print product and variation IDs.
	 * @param string $cache_key         Per-run cache key, or '' to skip caching.
	 * @return int[] Subscription IDs.
	 */
	private static function get_print_subscription_ids( array $print_product_ids, string $cache_key ): array {
		if ( empty( $print_product_ids ) ) {
			return [];
		}
		sort( $print_product_ids );
		$transient = '' !== $cache_key
			? 'newspack_export_print_subs_' . md5( $cache_key . ':' . implode( ',', $print_product_ids ) )
			: '';
		if ( '' !== $transient ) {
			$cached = \get_transient( $transient );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$ids = array_map( 'intval', array_keys( \wcs_get_subscriptions_for_product( $print_product_ids ) ) );
		if ( '' !== $transient ) {
			\set_transient( $transient, $ids, HOUR_IN_SECONDS );
		}
		return $ids;
	}

	/**
	 * Prepare one page of subscription rows.
	 */
	public function prepare_data_to_export(): void {
		// Pass the run's filename so a product filter's ID set is resolved once
		// per run rather than re-queried on every page, and the run's pinned
		// print set so "Print only" pages over the same subscriptions throughout.
		$args             = self::build_query_args( $this->list_params, $this->get_filename(), $this->export_config, $this->get_run_print_product_ids() );
		$args['limit']    = $this->get_limit();
		$args['offset']   = ( $this->get_page() - 1 ) * $this->get_limit();
		$args['paginate'] = true;
		$args['return']   = 'ids';

		// Do not "simplify" this to wcs_get_subscriptions( [ 'paged' => n ] ):
		// that function accepts paged but never applies it (page 1 forever),
		// and its product_id path runs an unpaged limit=-1 query.
		$results = \wcs_get_orders_with_meta_query( $args );

		// Pinned to page 1's count so a set that shrinks mid-run can't end the
		// export early with a truncated CSV (see pin_total_rows()).
		$this->pin_total_rows( (int) $results->total );

		// Hydrate the page first (one wcs_get_subscription() per ID is
		// unavoidable), then prime the user cache in one query so the
		// customer_* columns don't cost a lookup per row.
		$subscriptions = [];
		foreach ( $results->orders as $subscription_id ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( $subscription ) {
				$subscriptions[] = $subscription;
			}
		}
		$this->prime_users( array_map( fn( $subscription ) => (int) $subscription->get_customer_id(), $subscriptions ) );

		$this->page_subscription_count = count( $results->orders );
		if ( ! $this->uses_member_rows() ) {
			$this->row_data = array_map( [ $this, 'get_row_data' ], $subscriptions );
			return;
		}

		$groups     = array_map( [ Subscription_Readers::class, 'group' ], $subscriptions );
		$member_ids = array_merge( [], ...array_map( fn( $group ) => $group ? $group['member_ids'] : [], $groups ) );
		// Gift recipients get rows of their own, so prime their accounts with the members'.
		if ( class_exists( 'WCS_Gifting' ) ) {
			$recipient_ids = array_map( fn( $subscription ) => (int) \WCS_Gifting::get_recipient_user( $subscription ), $subscriptions );
			$member_ids    = array_merge( $member_ids, array_filter( $recipient_ids ) );
		}
		$this->prime_users( $member_ids );

		$this->row_data = [];
		foreach ( $subscriptions as $index => $subscription ) {
			array_push( $this->row_data, ...$this->get_member_rows( $subscription, $groups[ $index ] ) );
		}
	}

	/**
	 * Progress through the run, in subscriptions.
	 *
	 * The batch cursor pages over subscriptions. In per-member mode one
	 * subscription becomes several rows, so counting rows, as the parent does,
	 * would overshoot the subscription total and end the run with later
	 * subscriptions never exported.
	 *
	 * @return int
	 */
	public function get_total_exported() {
		if ( ! $this->uses_member_rows() ) {
			return parent::get_total_exported();
		}
		return ( ( $this->get_page() - 1 ) * $this->get_limit() ) + $this->page_subscription_count;
	}

	/**
	 * Whether the data file should hold rows by now.
	 *
	 * In per-member mode progress is counted in subscriptions, and a run can
	 * match subscriptions that yield no reader at all (a deleted owner, no
	 * members), so only the rows this page actually wrote say the file should
	 * have content.
	 *
	 * @return bool
	 */
	public function expects_written_rows(): bool {
		if ( ! $this->uses_member_rows() ) {
			return parent::expects_written_rows();
		}
		return $this->exported_row_count > 0;
	}

	/**
	 * Per-member mode writes one row per reader.
	 *
	 * @return bool
	 */
	protected function uses_member_rows(): bool {
		return ! empty( $this->export_config['per_member'] );
	}
}
