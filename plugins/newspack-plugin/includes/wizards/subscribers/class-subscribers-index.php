<?php
/**
 * SQL index over the site's subscriptions, for the Subscribers wizard.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the Subscribers wizard's list questions in SQL: one page of the group
 * list, the distinct group and product names behind its filters, the people in
 * a set of groups, and the readers holding subscriptions that match a filter.
 *
 * A site can hold thousands of subscriptions and groups. When a site's personal
 * plan is itself a team product, every personal subscription is a group
 * subscription. Loading each one as a WC_Subscription to filter or sort them
 * runs the request out of memory, so this reads the few columns those
 * questions need straight from the order tables, and the wizard loads only the
 * page it returns.
 *
 * The columns mirror how the wizard displays a group, and must change with it:
 * - `name` follows Group_Subscription_Settings::get_subscription_settings(): the
 *   custom name, else the product name, else the group label. The
 *   `newspack_group_subscription_settings` filter is not applied, because SQL
 *   cannot run it.
 * - `plan_name` follows Subscribers_Wizard::group_plan_name(): the product name,
 *   else the group's own name. It is what a member's Subscription column shows.
 * - `product` is the name of the canonical product of the first line item, as
 *   WooCommerce_Subscriptions::get_subscription_product_id() resolves it, except
 *   that a first item whose product was deleted is not skipped for the next one.
 *   The names come from wc_get_product(), once per distinct product: a site sells
 *   a handful of plans, so that is a few loads however many groups there are.
 * - `mapped_status` follows Subscribers_Wizard::map_subscription_status(), with
 *   unknown statuses in the on-hold bucket. A trashed or draft subscription is
 *   no group at all: it has no row, rather than showing as on hold.
 *
 * Names compare case- and accent-sensitively, as the PHP they mirror does.
 *
 * Which subscriptions are groups is not decided here. Every group method takes the
 * candidate IDs from Group_Subscription_Settings::get_group_subscription_ids(),
 * which stays the one authority on that. Those candidates can include a
 * subscription whose own settings say it is not a group; the group list drops
 * such a row when it loads the page, but the people and filter queries here
 * count it.
 */
final class Subscribers_Index {

	/**
	 * A person's name as the Subscribers wizard shows it: the display name, else
	 * the email, else the username. Imported customers can have a blank or
	 * space-only display name. Subscribers_Wizard::person_name() is the PHP side
	 * of this expression; the two must agree, or a list sorts by one name and
	 * shows another.
	 *
	 * The columns are unqualified so the expression works over the users table
	 * in both the group list query (no other table there has these columns) and
	 * WP_User_Query.
	 */
	const PERSON_NAME_SQL = "COALESCE( NULLIF( TRIM( display_name ), '' ), NULLIF( user_email, '' ), user_login )";

	/**
	 * Columns the group list can sort on, mapped to their SQL expressions.
	 */
	const ORDERBY = [
		'name'      => 'g.name',
		'owner'     => self::PERSON_NAME_SQL,
		'createdAt' => 'g.created',
	];

	/**
	 * Statuses of a parent order that was never paid. Subscribers_Wizard::ended_unpaid() reads them too.
	 */
	const UNPAID_STATUSES = [ 'pending', 'failed', 'cancelled', 'checkout-draft' ];

	/**
	 * Product ID → name map from product_names_by_id(), keyed by the group-ID set
	 * it was built for. Cleared by reset() at the start of each request.
	 *
	 * @var array<string,array<int,string>>
	 */
	private static array $product_names_memo = [];

	/**
	 * Conditions on readers' order IDs, by the condition on their user IDs. Cleared by reset().
	 *
	 * @var array<string,string>
	 */
	private static array $reader_orders_memo = [];

	/**
	 * Clear the per-request memos.
	 */
	public static function reset(): void {
		self::$product_names_memo = [];
		self::$reader_orders_memo = [];
	}

	/**
	 * Whether WooCommerce stores orders in its own tables (HPOS) rather than posts.
	 *
	 * @return bool
	 */
	private static function is_hpos(): bool {
		return function_exists( 'wcs_is_custom_order_tables_usage_enabled' ) && \wcs_is_custom_order_tables_usage_enabled();
	}

	/**
	 * The SQL pieces for reading subscriptions from whichever order store is in
	 * use. Each refers to the subscription as `s`.
	 *
	 * `meta` reads one meta value as a scalar subquery rather than a join, so a
	 * subscription carrying a key twice still yields one row.
	 *
	 * `unpaid` is a subscription whose parent order was never paid, `one_time` an
	 * order that is no subscription's parent, and `of_users` selects the IDs of the
	 * orders whose customer or gift recipient matches a condition.
	 *
	 * @return array{from:string,id:string,type:string,status:string,created:string,customer:string,meta:callable,updated:string,unpaid:string,one_time:string,of_users:callable}
	 */
	private static function store(): array {
		global $wpdb;
		$unpaid = "IN ( 'wc-" . implode( "', 'wc-", self::UNPAID_STATUSES ) . "' )";
		if ( self::is_hpos() ) {
			$meta = $wpdb->prefix . 'wc_orders_meta';
			return [
				'from'     => "{$wpdb->prefix}wc_orders s",
				'id'       => 's.id',
				'type'     => "s.type = 'shop_subscription'",
				'status'   => 's.status',
				'created'  => 's.date_created_gmt',
				'customer' => 's.customer_id',
				'meta'     => function ( string $key ) use ( $meta, $wpdb ): string {
					return $wpdb->prepare( "( SELECT meta_value FROM {$meta} WHERE order_id = s.id AND meta_key = %s LIMIT 1 )", $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				},
				'updated'  => 's.date_updated_gmt',
				'unpaid'   => "EXISTS ( SELECT 1 FROM {$wpdb->prefix}wc_orders o WHERE o.id = s.parent_order_id AND o.status {$unpaid} )",
				'one_time' => "s.type = 'shop_order' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}wc_orders o WHERE o.parent_order_id = s.id AND o.type = 'shop_subscription' )",
				'of_users' => fn( string $in ): string => "SELECT id FROM {$wpdb->prefix}wc_orders WHERE customer_id {$in} UNION SELECT order_id FROM {$meta} WHERE meta_key = '_recipient_user' AND meta_value {$in}",
			];
		}
		$meta = function ( string $key ) use ( $wpdb ): string {
			return $wpdb->prepare( "( SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = s.ID AND meta_key = %s LIMIT 1 )", $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		return [
			'from'     => "{$wpdb->posts} s",
			'id'       => 's.ID',
			'type'     => "s.post_type = 'shop_subscription'",
			'status'   => 's.post_status',
			'created'  => 's.post_date_gmt',
			'customer' => 'CAST( ' . $meta( '_customer_user' ) . ' AS UNSIGNED )',
			'meta'     => $meta,
			'updated'  => 's.post_modified_gmt',
			'unpaid'   => "EXISTS ( SELECT 1 FROM {$wpdb->posts} o WHERE o.ID = s.post_parent AND o.post_status {$unpaid} )",
			'one_time' => "s.post_type = 'shop_order' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} o WHERE o.post_parent = s.ID AND o.post_type = 'shop_subscription' )",
			'of_users' => fn( string $in ): string => "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( '_customer_user', '_recipient_user' ) AND meta_value {$in}",
		];
	}

	/**
	 * SQL selecting each group's order_id and the canonical product of its first
	 * line item: the variation when there is one, else the product.
	 *
	 * @param string $ids Integer-only ID list.
	 *
	 * @return string
	 */
	private static function first_product_sql( string $ids ): string {
		global $wpdb;
		$items    = $wpdb->prefix . 'woocommerce_order_items';
		$itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$item_meta = fn( string $key ): string => "( SELECT meta_value FROM {$itemmeta} WHERE order_item_id = fi.first_item AND meta_key = '{$key}' LIMIT 1 )";
		return "SELECT fi.order_id,
				IF( CAST( {$item_meta( '_variation_id' )} AS UNSIGNED ) > 0, CAST( {$item_meta( '_variation_id' )} AS UNSIGNED ), CAST( {$item_meta( '_product_id' )} AS UNSIGNED ) ) AS product_id
			FROM (
				SELECT order_id, MIN( order_item_id ) AS first_item FROM {$items}
				WHERE order_item_type = 'line_item' AND order_id IN ({$ids})
				GROUP BY order_id
			) fi";
	}

	/**
	 * Product ID → name for the distinct products behind a set of groups.
	 * Memoized until reset(): one /groups request reads it several times.
	 *
	 * @param int[] $group_ids Candidate group subscription IDs. Must not be empty.
	 *
	 * @return array<int,string>
	 */
	private static function product_names_by_id( array $group_ids ): array {
		global $wpdb;
		$ids = self::id_list( $group_ids );
		$key = md5( $ids );
		if ( isset( self::$product_names_memo[ $key ] ) ) {
			return self::$product_names_memo[ $key ];
		}
		$names = [];
		if ( function_exists( 'wc_get_product' ) ) {
			$product_ids = $wpdb->get_col( 'SELECT DISTINCT product_id FROM ( ' . self::first_product_sql( $ids ) . ' ) p' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			foreach ( $product_ids as $product_id ) {
				$product = (int) $product_id ? \wc_get_product( (int) $product_id ) : false;
				if ( $product ) {
					$names[ (int) $product_id ] = (string) $product->get_name();
				}
			}
		}
		self::$product_names_memo = [ $key => $names ];
		return $names;
	}

	/**
	 * The distinct, trimmed product names behind a set of groups, for the
	 * Subscription filter's options.
	 *
	 * @param int[] $group_ids Candidate group subscription IDs.
	 *
	 * @return string[]
	 */
	public static function products( array $group_ids ): array {
		if ( empty( $group_ids ) ) {
			return [];
		}
		return array_values( array_unique( array_filter( array_map( fn( $name ) => trim( $name, ' ' ), self::product_names_by_id( $group_ids ) ), 'strlen' ) ) );
	}

	/**
	 * A comma-separated, integer-only list for an IN() clause.
	 *
	 * @param int[] $ids IDs.
	 *
	 * @return string
	 */
	private static function id_list( array $ids ): string {
		return implode( ',', array_map( 'intval', $ids ) );
	}

	/**
	 * The derived table of group rows: id, status, mapped_status, created,
	 * customer_id, name, product, complimentary, unpaid.
	 *
	 * @param int[] $group_ids Candidate group subscription IDs. Must not be empty.
	 *
	 * @return string SQL for a derived table.
	 */
	private static function rows_sql( array $group_ids ): string {
		global $wpdb;
		$ids      = self::id_list( $group_ids );
		$prefix   = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$label    = Group_Subscription::get_label( 'singular' );
		$comp_key = Complimentary_Access::META_KEY;

		$store   = self::store();
		$meta    = $store['meta'];
		$id_col  = $store['id'];
		$status  = "REPLACE( {$store['status']}, 'wc-', '' )";
		$cases   = [];
		foreach ( self::product_names_by_id( $group_ids ) as $product_id => $product_name ) {
			$cases[] = $wpdb->prepare( 'WHEN %d THEN %s', $product_id, $product_name );
		}
		$product   = empty( $cases ) ? "''" : 'CASE fp.product_id ' . implode( ' ', $cases ) . " ELSE '' END";
		$label_sql = $wpdb->prepare( '%s', $label );

		return "SELECT {$id_col} AS id,
				{$status} AS status,
				CASE {$status}
					WHEN 'active' THEN 'active'
					WHEN 'pending-cancel' THEN 'active'
					WHEN 'pending' THEN 'pending'
					WHEN 'cancelled' THEN 'cancelled'
					WHEN 'expired' THEN 'cancelled'
					ELSE 'on-hold'
				END AS mapped_status,
				{$store['created']} AS created,
				{$store['customer']} AS customer_id,
				COALESCE( NULLIF( {$meta( $prefix . 'name' )}, '' ), NULLIF( TRIM( {$product} ), '' ), {$label_sql} ) AS name,
				{$product} AS product,
				COALESCE( NULLIF( TRIM( {$product} ), '' ), TRIM( COALESCE( NULLIF( {$meta( $prefix . 'name' )}, '' ), {$label_sql} ) ) ) AS plan_name,
				IF( {$meta( $comp_key )} IN ( 'yes', '1', 'true' ), 1, 0 ) AS complimentary,
				{$store['unpaid']} AS unpaid
			FROM {$store['from']}
			LEFT JOIN ( " . self::first_product_sql( $ids ) . " ) fp ON fp.order_id = {$id_col}
			WHERE {$id_col} IN ({$ids})
				AND {$store['status']} NOT IN ( '" . implode( "', '", Subscribers_Wizard::UNLISTED_STATUSES ) . "' )";
	}

	/**
	 * WHERE clauses over the derived group rows (`g`) and the owner (`u`).
	 *
	 * @param array $where {
	 *     Optional filters. Every one given must match.
	 *
	 *     @type string   $search        Substring of the group name, product name, owner name (see PERSON_NAME_SQL) or owner email.
	 *     @type string[] $statuses      Mapped statuses: active, pending, on-hold, cancelled.
	 *     @type string[] $products      Exact product names, compared trimmed.
	 *     @type string[] $names         Exact group names, compared trimmed.
	 *     @type string[] $plan_names    Exact plan names, as plan_names() lists them.
	 *     @type bool     $complimentary Only groups carrying the complimentary stamp.
	 *     @type bool     $paid          Leave out groups whose parent order was never paid.
	 * }
	 *
	 * @return string SQL, starting with WHERE.
	 */
	private static function where_sql( array $where ): string {
		global $wpdb;
		$clauses = [ '1=1' ];

		$search = trim( (string) ( $where['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like      = '%' . $wpdb->esc_like( $search ) . '%';
			$clauses[] = $wpdb->prepare( '( g.name LIKE %s OR g.product LIKE %s OR ' . self::PERSON_NAME_SQL . ' LIKE %s OR u.user_email LIKE %s )', $like, $like, $like, $like ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A constant SQL expression.
		}
		$columns = [
			'statuses'   => 'g.mapped_status',
			'products'   => 'CAST( TRIM( g.product ) AS BINARY )',
			'names'      => 'CAST( TRIM( g.name ) AS BINARY )',
			'plan_names' => 'CAST( g.plan_name AS BINARY )',
		];
		foreach ( $columns as $key => $column ) {
			$values = array_values( array_filter( array_map( 'strval', (array) ( $where[ $key ] ?? [] ) ), 'strlen' ) );
			if ( empty( $values ) ) {
				continue;
			}
			$placeholders = implode( ',', array_fill( 0, count( $values ), '%s' ) );
			$clauses[]    = $wpdb->prepare( "{$column} IN ({$placeholders})", $values ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
		if ( ! empty( $where['complimentary'] ) ) {
			$clauses[] = 'g.complimentary = 1';
		}
		if ( ! empty( $where['paid'] ) ) {
			$clauses[] = 'NOT g.unpaid';
		}
		return 'WHERE ' . implode( ' AND ', $clauses );
	}

	/**
	 * The group rows (`g`) joined to their owners (`u`), filtered.
	 *
	 * @param int[] $group_ids Candidate group subscription IDs. Must not be empty.
	 * @param array $where     Filters accepted by where_sql().
	 *
	 * @return string SQL for a FROM clause.
	 */
	private static function from_sql( array $group_ids, array $where ): string {
		global $wpdb;
		// The owner's name and email live only in the users table.
		$users = $wpdb->users; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
		return '( ' . self::rows_sql( $group_ids ) . " ) g LEFT JOIN {$users} u ON u.ID = g.customer_id " . self::where_sql( $where );
	}

	/**
	 * One page of the group list.
	 *
	 * @param int[] $group_ids Candidate group subscription IDs.
	 * @param array $args      {
	 *     Optional. The filters accepted by where_sql(), plus these.
	 *
	 *     @type string $orderby  name | owner | createdAt. Default createdAt.
	 *     @type string $order    asc | desc. Default desc.
	 *     @type int    $per_page Page size. Default 20.
	 *     @type int    $page     1-based page. Default 1.
	 * }
	 *
	 * @return array{ids:int[],total:int} The page's group IDs, in order, and the total match count.
	 */
	public static function query( array $group_ids, array $args = [] ): array {
		global $wpdb;
		if ( empty( $group_ids ) ) {
			return [
				'ids'   => [],
				'total' => 0,
			];
		}
		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$orderby  = self::ORDERBY[ $args['orderby'] ?? 'createdAt' ] ?? self::ORDERBY['createdAt'];
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';

		$from = self::from_sql( $group_ids, $args );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$from}" );
		// The ID tiebreak keeps rows sharing a sort value from moving between pages.
		$limit = sprintf( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page );
		$ids   = $total ? $wpdb->get_col( "SELECT g.id FROM {$from} ORDER BY {$orderby} {$order}, g.id {$order}{$limit}" ) : [];
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		return [
			'ids'   => array_map( 'intval', $ids ),
			'total' => $total,
		];
	}

	/**
	 * The IDs of the groups matching every filter.
	 *
	 * @param int[] $group_ids Candidate group subscription IDs.
	 * @param array $where     Filters accepted by where_sql().
	 *
	 * @return int[]
	 */
	public static function ids_where( array $group_ids, array $where ): array {
		global $wpdb;
		if ( empty( $group_ids ) ) {
			return [];
		}
		$sql = 'SELECT g.id FROM ' . self::from_sql( $group_ids, $where );
		$ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', $ids );
	}

	/**
	 * The distinct, non-empty plan names the groups' members see: the product
	 * name, else the group's own name, as Subscribers_Wizard::group_plan_name()
	 * resolves it.
	 *
	 * @param int[] $group_ids Candidate group subscription IDs.
	 *
	 * @return string[]
	 */
	public static function plan_names( array $group_ids ): array {
		global $wpdb;
		if ( empty( $group_ids ) ) {
			return [];
		}
		$sql    = 'SELECT DISTINCT CAST( g.plan_name AS BINARY ) FROM ( ' . self::rows_sql( $group_ids ) . ' ) g';
		$values = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_values( array_filter( array_map( 'strval', $values ), 'strlen' ) );
	}

	/**
	 * Everyone in a set of groups: each group's owner, its members and its
	 * promoted managers, as Group_Subscription::get_all_members() counts them.
	 *
	 * The member and manager filters on get_all_members() are not applied, for
	 * the same reason as the settings filter.
	 *
	 * @param int[] $group_ids Group subscription IDs.
	 *
	 * @return int[] Distinct user IDs.
	 */
	public static function people( array $group_ids ): array {
		global $wpdb;
		if ( empty( $group_ids ) ) {
			return [];
		}
		$people = $wpdb->get_col( 'SELECT DISTINCT user_id FROM ( ' . self::people_sql( $group_ids ) . ' ) p' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_values( array_filter( array_map( 'intval', $people ) ) );
	}

	/**
	 * SQL selecting each group's people, as distinct pairs of user_id and group id.
	 *
	 * @param int[]  $group_ids Group subscription IDs. Must not be empty.
	 * @param string $in        Condition on a member's user ID, from readers_sql().
	 * @param string $of        Condition on an owner's order ID, from readers_sql().
	 *
	 * @return string
	 */
	private static function people_sql( array $group_ids, string $in = '> 0', string $of = '> 0' ): string {
		global $wpdb;
		$ids        = self::id_list( $group_ids );
		$store      = self::store();
		$owners_sql = "SELECT {$store['customer']} AS user_id, {$store['id']} AS id FROM {$store['from']} WHERE {$store['id']} IN ({$ids}) AND {$store['id']} {$of}";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$members_sql = $wpdb->prepare(
			"SELECT user_id, CAST( meta_value AS UNSIGNED ) FROM {$wpdb->usermeta} WHERE meta_key IN ( %s, %s ) AND CAST( meta_value AS UNSIGNED ) IN ({$ids}) AND user_id {$in}",
			Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY,
			Group_Subscription::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return "{$owners_sql} UNION {$members_sql}";
	}

	/**
	 * A subscription's holder, as holder_ids() defines it, and the join that expression needs.
	 *
	 * @param array $store The order store, from store().
	 *
	 * @return string[] The join and the holder.
	 */
	private static function holder_sql( array $store ): array {
		global $wpdb;
		if ( ! class_exists( 'WCS_Gifting' ) ) {
			return [ '', $store['customer'] ];
		}
		$users = $wpdb->users; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
		return [ "LEFT JOIN {$users} ru ON ru.ID = CAST( " . $store['meta']( '_recipient_user' ) . ' AS UNSIGNED )', "COALESCE( ru.ID, {$store['customer']} )" ];
	}

	/**
	 * Whether any line item is on the products, by product or variation, as wcs_get_subscriptions_for_product() matches.
	 *
	 * @param array $store       The order store, from store().
	 * @param int[] $product_ids Product IDs.
	 *
	 * @return string SQL for a boolean.
	 */
	private static function line_item_sql( array $store, array $product_ids ): string {
		global $wpdb;
		return empty( $product_ids ) ? '0' : "EXISTS ( SELECT 1 FROM {$wpdb->prefix}woocommerce_order_items oi
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id
			WHERE oi.order_id = {$store['id']} AND oi.order_item_type = 'line_item'
			AND im.meta_key IN ( '_product_id', '_variation_id' )
			AND CAST( im.meta_value AS UNSIGNED ) IN (" . self::id_list( $product_ids ) . ') )';
	}

	/**
	 * The readers holding a subscription, among all the site's subscriptions,
	 * that match every filter given.
	 *
	 * The holder is the gift recipient when the subscription was given and the
	 * recipient's account exists, otherwise the customer, as
	 * WooCommerce_Subscriptions_Gifting::get_holder_id() decides.
	 *
	 * @param array $where {
	 *     Optional filters.
	 *
	 *     @type string[] $statuses      WooCommerce Subscriptions statuses, without the `wc-` prefix.
	 *     @type int[]    $product_ids   Products or variations any line item holds.
	 *     @type bool     $plans_only    Leave out donation subscriptions.
	 *     @type bool     $complimentary Only subscriptions carrying the complimentary stamp.
	 *     @type bool     $paid          Leave out subscriptions whose parent order was never paid.
	 *     @type int[]    $exclude_ids   Subscription IDs to leave out.
	 *     @type bool     $customer      Return the customer, ignoring gift recipients. Default false.
	 * }
	 * @param int   $limit Most holders to return.
	 *
	 * @return int[] Distinct user IDs.
	 */
	public static function holder_ids( array $where, int $limit ): array {
		global $wpdb;
		$store   = self::store();
		$meta    = $store['meta'];
		$joins   = [];
		$clauses = [ $store['type'] ];
		$holder  = $store['customer'];

		if ( empty( $where['customer'] ) ) {
			[ $joins[], $holder ] = self::holder_sql( $store );
		}
		$statuses = array_values( array_filter( array_map( 'strval', (array) ( $where['statuses'] ?? [] ) ), 'strlen' ) );
		// An empty status list matches nobody rather than dropping the clause, which
		// would match every subscription.
		if ( isset( $where['statuses'] ) && empty( $statuses ) ) {
			return [];
		}
		if ( ! empty( $statuses ) ) {
			$prefixed  = array_map( fn( $status ) => 'wc-' . $status, $statuses );
			$clauses[] = $wpdb->prepare( "{$store['status']} IN (" . implode( ',', array_fill( 0, count( $prefixed ), '%s' ) ) . ')', $prefixed ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
		if ( ! empty( $where['complimentary'] ) ) {
			$clauses[] = $meta( Complimentary_Access::META_KEY ) . " IN ( 'yes', '1', 'true' )";
		}
		if ( ! empty( $where['exclude_ids'] ) ) {
			$clauses[] = "{$store['id']} NOT IN (" . self::id_list( $where['exclude_ids'] ) . ')';
		}
		if ( isset( $where['product_ids'] ) ) {
			if ( empty( $where['product_ids'] ) ) {
				return [];
			}
			$clauses[] = self::line_item_sql( $store, $where['product_ids'] );
		}
		if ( ! empty( $where['plans_only'] ) ) {
			$clauses[] = 'NOT ' . self::line_item_sql( $store, self::donation_product_ids() );
		}
		if ( ! empty( $where['paid'] ) ) {
			$clauses[] = 'NOT ' . $store['unpaid'];
		}

		$sql = "SELECT DISTINCT {$holder} AS holder FROM {$store['from']} " . implode( ' ', $joins ) . ' WHERE ' . implode( ' AND ', $clauses ) . sprintf( ' LIMIT %d', max( 1, $limit ) );
		$ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_values( array_filter( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Limit a read to some readers: a condition on the user ID, and one on the order ID that covers all their orders.
	 *
	 * The order IDs are read first, because a join on them lets the database scan every order instead.
	 *
	 * @param array      $store    The order store, from store().
	 * @param int[]|null $user_ids Readers, or null for everyone.
	 *
	 * @return string[] The two conditions.
	 */
	private static function readers_sql( array $store, ?array $user_ids ): array {
		global $wpdb;
		if ( null === $user_ids ) {
			return [ '> 0', '> 0' ];
		}
		// Quoted, so a meta value index applies.
		$in = "IN ( '" . implode( "', '", array_map( 'intval', $user_ids ) ) . "' )";
		self::$reader_orders_memo[ $in ] ??= 'IN (' . self::id_list( [ 0, ...$wpdb->get_col( $store['of_users']( $in ) ) ] ) . ')'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return [ $in, self::$reader_orders_memo[ $in ] ];
	}

	/**
	 * The facts of every subscription: one row per holder, plus one per person in a group.
	 *
	 * @param int[]|null $user_ids Readers, or null for everyone.
	 *
	 * @return array[] { user_id: int, id: int, status: string, donation: bool, unpaid: bool, ended: int } rows.
	 */
	public static function subscription_facts( ?array $user_ids ): array {
		global $wpdb;
		if ( [] === $user_ids ) {
			return [];
		}
		$store           = self::store();
		$meta            = $store['meta'];
		[ $in, $of ]     = self::readers_sql( $store, $user_ids );
		[ $join, $user ] = self::holder_sql( $store );
		$donation        = self::line_item_sql( $store, self::donation_product_ids() );
		$group_ids       = Group_Subscription_Settings::get_group_subscription_ids();
		$people          = "SELECT {$user} AS user_id, {$store['id']} AS id FROM {$store['from']} {$join} WHERE {$store['type']} AND {$store['id']} {$of}";
		if ( ! empty( $group_ids ) ) {
			$people .= ' UNION ' . self::people_sql( $group_ids, $in, $of );
			// A group is always a plan.
			$donation .= " AND {$store['id']} NOT IN (" . self::id_list( $group_ids ) . ')';
		}
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			"SELECT p.user_id, {$store['id']} AS id, REPLACE( {$store['status']}, 'wc-', '' ) AS status,
				{$donation} AS donation, {$store['unpaid']} AS unpaid,
				{$meta( '_schedule_end' )} AS end_date, {$meta( '_schedule_cancelled' )} AS cancelled, {$store['updated']} AS updated
			FROM ( {$people} ) p
			INNER JOIN {$store['from']} ON {$store['id']} = p.id
			WHERE p.user_id {$in} AND {$store['status']} NOT IN ( 'wc-switched', '" . implode( "', '", Subscribers_Wizard::UNLISTED_STATUSES ) . "' )"
			// phpcs:enable
		);
		return array_map(
			fn( $row ) => [
				'user_id'  => (int) $row->user_id,
				'id'       => (int) $row->id,
				'status'   => $row->status,
				'donation' => (bool) $row->donation,
				'unpaid'   => (bool) $row->unpaid,
				// The first date set; WooCommerce Subscriptions stores an unset one as '0'.
				'ended'    => max( 0, (int) strtotime( current( array_filter( [ $row->end_date, $row->cancelled, $row->updated, '1970-01-01' ] ) ) . ' UTC' ) ),
			],
			$rows
		);
	}

	/**
	 * Each reader's latest one-time donation: a paid order that belongs to no subscription.
	 *
	 * @param int[]|null $user_ids Readers, or null for everyone.
	 *
	 * @return array[] { user_id: int, order_id: int, date: int } rows.
	 */
	public static function gift_facts( ?array $user_ids ): array {
		global $wpdb;
		$product_ids = [] !== $user_ids ? self::donation_product_ids() : [];
		if ( empty( $product_ids ) ) {
			return [];
		}
		$store       = self::store();
		[ $in, $of ] = self::readers_sql( $store, $user_ids );
		$related     = implode( ', ', array_map( $store['meta'], [ '_subscription_renewal', '_subscription_resubscribe', '_subscription_switch' ] ) );
		$statuses    = implode( "', 'wc-", array_map( 'esc_sql', \wc_get_is_paid_statuses() ) );
		// The date and the zero-padded ID sort as one string, so MAX() picks the latest order.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			"SELECT {$store['customer']} AS user_id, MAX( CONCAT( COALESCE( {$store['created']}, '1970-01-01 00:00:00' ), LPAD( {$store['id']}, 20, '0' ) ) ) AS latest
			FROM {$store['from']}
			WHERE {$store['one_time']} AND {$store['id']} {$of} AND {$store['status']} IN ( 'wc-{$statuses}' )
				AND " . self::line_item_sql( $store, $product_ids ) . " AND COALESCE( {$related} ) IS NULL
			GROUP BY user_id
			HAVING user_id {$in}"
			// phpcs:enable
		);
		return array_map(
			fn( $row ) => [
				'user_id'  => (int) $row->user_id,
				'order_id' => (int) substr( $row->latest, 19 ),
				'date'     => (int) strtotime( substr( $row->latest, 0, 19 ) . ' UTC' ),
			],
			$rows
		);
	}

	/**
	 * The products whose subscriptions are donations: the legacy donation product's children plus every flagged product.
	 *
	 * Trashed flagged products count, as Donations::is_donation_product() reads the flag whatever the product's status.
	 * There are none unless WooCommerce is the donation platform.
	 *
	 * @return int[]
	 */
	public static function donation_product_ids(): array {
		if ( ! function_exists( 'wc_get_product' ) || ! Donations::is_platform_wc() ) {
			return [];
		}
		$flagged_ids = get_posts(
			[
				'post_type'      => 'product',
				'post_status'    => [ 'any', 'trash' ],
				'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging -- Donation-flagged products only; small meta-filtered set.
				'fields'         => 'ids',
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => WooCommerce_Products::DONATION_FLAG_META_KEY,
						'value' => wc_bool_to_string( true ),
					],
				],
			]
		);
		$ids         = array_merge( array_values( Donations::get_donation_product_child_products_ids() ), $flagged_ids );
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), fn( $id ) => $id > 0 ) ) );
	}
}
