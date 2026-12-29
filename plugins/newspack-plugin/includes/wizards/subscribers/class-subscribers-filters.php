<?php
/**
 * The Readers filter rules, for the Readers screen and a Readers export.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the Readers filters to the readers they list.
 *
 * Holds the filter rules of Audience > Readers in one place, so a Readers export
 * can read the same rules and the two can't drift apart. Only the cap differs:
 * the screen passes Subscribers_Wizard::FILTER_INCLUDE_CAP to keep its user query
 * bounded, and an export passes PHP_INT_MAX to lift that limit. The index of
 * subscriptions managed on other network sites keeps the screen's limit either
 * way (see network_subscription_index()).
 *
 * An instance memoizes what it reads, so build a new one for each request.
 */
final class Subscribers_Filters {

	/**
	 * The most holder IDs a filter resolves to. See resolve().
	 *
	 * @var int
	 */
	private int $cap;

	/**
	 * Memo of holder IDs keyed by the sorted status set they were resolved for,
	 * kept for this instance's life. See customer_ids_for_raw_statuses().
	 *
	 * @var array<string,int[]>
	 */
	private $raw_status_ids_cache = [];

	/**
	 * Memo, for this instance's life, of the subscriptions other network sites manage, as
	 * { user_id, plan_label, has_plan_name, site_name, status, raw_status } rows with the status already
	 * mapped. Null until resolved. See network_subscription_index().
	 *
	 * @var array<int,array{user_id:int,plan_label:string,has_plan_name:bool,site_name:string,status:string,raw_status:string}>|null
	 */
	private ?array $network_index_cache = null;

	/**
	 * Memo, for this instance's life, of product IDs by the sorted plan names they were
	 * resolved for, so a loop over subscriptions runs each product query once.
	 * See subscription_matches().
	 *
	 * @var array<string,int[]>
	 */
	private array $plan_product_ids_cache = [];

	/**
	 * Constructor.
	 *
	 * @param int $cap The most holder IDs a filter resolves to:
	 *                 Subscribers_Wizard::FILTER_INCLUDE_CAP for the screen,
	 *                 PHP_INT_MAX for an export.
	 */
	public function __construct( int $cap ) {
		$this->cap = $cap;
	}

	/**
	 * Resolve the `include` and `exclude` user-ID sets for the active filters.
	 *
	 * Each active filter resolves to a set of holder IDs; the sets are
	 * intersected so multiple filters narrow (AND) rather than widen. The result
	 * is capped at this instance's cap. The screen's cap,
	 * Subscribers_Wizard::FILTER_INCLUDE_CAP, keeps the WP_User_Query IN() clause
	 * bounded on large stores. Above that ceiling the extras are dropped, so the
	 * reported total/pages under-count — an accepted trade-off at a scale (10k+
	 * filtered subscribers) where pixel-accurate paging matters less than not
	 * OOMing. Built with PHP_INT_MAX, the include set loses readers only past the
	 * network index's own limit.
	 *
	 * The `exclude` set isn't capped, or the list would show readers it must not. It still can, past the network index's own limit.
	 *
	 * @param array $params The request's params. Reads `status`, `plan`, `plan_exclude`,
	 *                      `support`, `support_exclude`, `donation`, `donation_exclude`,
	 *                      `access` and `managed_on`.
	 *
	 * @return array{?int[],int[]} Holder IDs to include, or null when no filter limits the list to some, and IDs to exclude.
	 */
	public function resolve( array $params ): array {
		$status_filter = array_filter( array_map( 'sanitize_text_field', (array) ( $params['status'] ?? null ) ) );
		$access_filter  = array_filter( array_map( 'sanitize_text_field', (array) ( $params['access'] ?? null ) ) );
		$managed_filter = array_filter( array_map( 'sanitize_text_field', (array) ( $params['managed_on'] ?? null ) ) );

		$readers = null;
		$results = [];

		$sets = [];
		if ( ! empty( $status_filter ) ) {
			$sets[] = $this->customer_ids_for_statuses( $status_filter );
		}
		foreach ( [ 'plan', 'plan_exclude' ] as $param ) {
			$names = array_filter( array_map( 'sanitize_text_field', (array) ( $params[ $param ] ?? null ) ) );
			if ( empty( $names ) ) {
				continue;
			}
			$not   = 'plan_exclude' === $param;
			$never = in_array( Subscribers_Wizard::NEVER_SUBSCRIBED, $names, true );
			$ids   = $this->customer_ids_for_plans( array_diff( $names, [ Subscribers_Wizard::NEVER_SUBSCRIBED ] ), $not || $never ? PHP_INT_MAX : $this->cap );
			if ( $never ) {
				$readers ??= Subscribers_Support::for_users( null, $this->network_subscription_index() );
				$ids       = array_diff( array_keys( array_filter( $readers, fn( $reader ) => $reader['planEver'] ) ), $ids );
			}
			// Readers with no plan can't be listed by ID, so a filter that wants them leaves out the others.
			$results[] = [ ( $not === $never ? 'include' : 'exclude' ) => $ids ];
		}
		foreach ( Subscribers_Support::FILTERS as $param => $all ) {
			$any = (array) ( $params[ $param ] ?? null );
			$not = (array) ( $params[ $param . '_exclude' ] ?? null );
			if ( ( ! $any && ! $not ) || ( 'donation' === $param && ! Donations::is_platform_wc() ) ) {
				continue;
			}
			$readers ??= Subscribers_Support::for_users( null, $this->network_subscription_index() );
			$values    = array_map( fn( $reader ) => 'support' === $param ? $reader['support'] : $reader['donation']['kind'] ?? Subscribers_Support::NEVER, $readers );
			$results[] = Subscribers_Support::user_set( $values, array_diff( $any ? $any : $all, $not ) );
		}
		if ( in_array( 'complimentary', $access_filter, true ) ) {
			$sets[] = $this->customer_ids_for_complimentary();
		}
		if ( ! empty( $managed_filter ) ) {
			$sets[] = $this->customer_ids_for_managed_on( $managed_filter );
		}

		$sets    = array_merge( $sets, array_column( $results, 'include' ) );
		$exclude = array_merge( ...array_column( $results, 'exclude' ) );
		$include = array_shift( $sets );
		foreach ( $sets as $set ) {
			$include = array_intersect( $include, $set );
		}

		$include = null === $include ? null : array_slice( array_diff( $include, $exclude ), 0, $this->cap );
		return [ $include, $exclude ];
	}

	/**
	 * The WP_User_Query args that list readers: the reader roles, the search, the sort,
	 * and the Newsletters and Institution filters.
	 *
	 * No paging, and no `include` or `exclude`: the caller pages, and adds the sets
	 * resolve() returns.
	 *
	 * Sorting by name also sets `newspack_order_by_shown_name`, which tells
	 * order_by_shown_name() to take over the sort. The caller hooks that method to
	 * `pre_user_query` around its query.
	 *
	 * The Newsletters filter sets `newspack_newsletter_lists`, which
	 * filter_by_newsletter() reads. That method is hooked here and stays hooked
	 * for the rest of the request, so every query a caller builds from these
	 * args is filtered, the export's one per chunk included. It leaves a query
	 * without the var alone.
	 *
	 * The Institution filter works the same way, through `newspack_institutions`
	 * and Institution_Readers::filter_user_query().
	 *
	 * @param array $params The request's params. Reads `search`, `orderby`, `order`, `newsletter` and `institution`.
	 *
	 * @return array
	 */
	public static function reader_query_args( array $params ): array {
		$search       = trim( (string) ( $params['search'] ?? null ) );
		$sort_by_name = 'name' === ( $params['orderby'] ?? null );

		$query_args = [
			'role__in' => Reader_Activation::get_reader_roles(),
			'orderby'  => $sort_by_name ? 'display_name' : 'registered',
			'order'    => 'asc' === ( $params['order'] ?? null ) ? 'ASC' : 'DESC',
		];

		if ( '' !== $search ) {
			$query_args['search']         = '*' . $search . '*';
			$query_args['search_columns'] = [ 'user_login', 'user_email', 'display_name' ];
		}

		if ( $sort_by_name ) {
			$query_args['newspack_order_by_shown_name'] = true;
		}

		$newsletter_values = array_filter( (array) ( $params['newsletter'] ?? null ), 'is_scalar' );
		$newsletter_values = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $newsletter_values ) ), 'strlen' ) ) );
		if ( $newsletter_values ) {
			$query_args['newspack_newsletter_lists'] = $newsletter_values;
			\add_action( 'pre_user_query', [ __CLASS__, 'filter_by_newsletter' ] );
		}

		$institution_ids = array_values( array_unique( array_filter( array_map( 'absint', array_filter( (array) ( $params['institution'] ?? null ), 'is_scalar' ) ) ) ) );
		if ( $institution_ids ) {
			$query_args['newspack_institutions'] = $institution_ids;
			\add_action( 'pre_user_query', [ Institution_Readers::class, 'filter_user_query' ] );
		}

		return $query_args;
	}

	/**
	 * Narrow a reader query to the readers whose stored newsletter signups
	 * include any of the lists in its `newspack_newsletter_lists` var, or who have
	 * none for Subscribers_Wizard::NO_NEWSLETTERS.
	 *
	 * The signups are the `newsletter_subscribed_lists` reader-data item, a JSON
	 * list of list IDs in one user meta value, which is what the Newsletters
	 * column reads. A list ID matches only as a whole value: between JSON
	 * delimiters, and quoted, or bare where it is a number. So `12` never
	 * matches `123`, and `1` never matches the key of `{"1":"12"}`, the keyed
	 * form a stored list can take. Letter case follows the database's collation,
	 * so two IDs that differ only by case count as one list.
	 *
	 * "No signups" is a missing row or a value that holds an empty list. A value
	 * that is not a JSON list shows an empty Newsletters column and still counts
	 * as signed up here; the reader-data writers only store lists.
	 *
	 * This filter is part of the reader query, not an ID set from resolve(): a
	 * newsletter list often holds more readers than resolve()'s cap, and the
	 * count has to stay right past it. It is a subquery on the one meta key, not
	 * a `meta_query`: "no signups" is a missing row or an empty value, and
	 * WP_Meta_Query joins all of a reader's meta rows to test that pair.
	 *
	 * @param \WP_User_Query $query The user query.
	 */
	public static function filter_by_newsletter( \WP_User_Query $query ): void {
		$values = $query->get( 'newspack_newsletter_lists' );
		if ( ! is_array( $values ) || ! $values ) {
			return;
		}
		global $wpdb;

		$list_patterns = [];
		foreach ( array_diff( $values, [ Subscribers_Wizard::NO_NEWSLETTERS ] ) as $list_id ) {
			$list_id = (string) $list_id;
			// Saving the meta strips the backslashes wp_json_encode() adds, so the stored form has none.
			$list_patterns[] = ctype_digit( $list_id ) ? '"' . $list_id . '"|' . $list_id : preg_quote( \wp_unslash( \wp_json_encode( $list_id ) ), null );
		}

		$signups    = $wpdb->prepare( "SELECT 1 FROM $wpdb->usermeta AS signups WHERE signups.user_id = $wpdb->users.ID AND signups.meta_key = %s", Reader_Data::get_meta_key_name( 'newsletter_subscribed_lists' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__usermeta -- Names the tables WP_User_Query already reads.
		$conditions = [];
		if ( in_array( Subscribers_Wizard::NO_NEWSLETTERS, $values, true ) ) {
			$conditions[] = "NOT EXISTS ( $signups AND signups.meta_value NOT IN ( '', '[]', '{}', 'null' ) )";
		}
		if ( $list_patterns ) {
			// A value follows `[`, `,` or `:` and comes before `,`, `]` or `}`; a key comes before `:`.
			$conditions[] = "EXISTS ( $signups AND " . $wpdb->prepare( 'signups.meta_value REGEXP %s', '(\\[|,|:)(' . implode( '|', $list_patterns ) . ')(\\]|,|\\})' ) . ' )';
		}

		$query->query_where .= ' AND ( ' . implode( ' OR ', $conditions ) . ' )';
	}

	/**
	 * Holder IDs whose displayed status matches any of the given prototype
	 * statuses, mirroring the list's badge reduction (Subscribers_Wizard::reduced_status()
	 * is the documented source of truth for that rule): a live status always
	 * qualifies, but `cancelled` matches
	 * only fully-churned readers — anyone who also holds a live (active/pending/
	 * on-hold) subscription is dropped, since the badge hides cancelled while a
	 * live plan remains. Without this the Cancelled filter would surface readers
	 * whose row still reads Active.
	 *
	 * The live-subscription scan backing that exclusion is itself bounded by
	 * this instance's cap, so on a store past that ceiling a reader whose only live
	 * plan sits beyond the cap could slip into the Cancelled set — an accepted
	 * edge at a scale where exact filtering matters less than a bounded query.
	 *
	 * @param string[] $prototype_statuses Prototype statuses (active/pending/on-hold/cancelled).
	 *
	 * @return int[]
	 */
	private function customer_ids_for_statuses( array $prototype_statuses ) {
		// Non-cancelled statuses are always displayed, so any matching subscription
		// qualifies the reader.
		$ids = $this->customer_ids_for_raw_statuses( array_values( array_diff( $prototype_statuses, [ 'cancelled' ] ) ) );

		// Cancelled matches only readers with no live plan.
		if ( in_array( 'cancelled', $prototype_statuses, true ) ) {
			$cancelled_ids = $this->customer_ids_for_raw_statuses( [ 'cancelled' ] );
			$live_ids      = $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ] );
			$ids           = array_merge( $ids, array_diff( $cancelled_ids, $live_ids ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Holder IDs of subscriptions (individual, group, or managed on another
	 * network site) in any of the given prototype statuses, without the display
	 * reduction — a raw status match. customer_ids_for_statuses() layers the
	 * cancelled reduction on top.
	 *
	 * @param string[] $prototype_statuses Prototype statuses (active/pending/on-hold/cancelled).
	 * @param bool     $include_network    Whether subscriptions other network sites manage count.
	 * @param bool     $plans_only         Whether to leave out donations. The set isn't capped then.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_raw_statuses( array $prototype_statuses, bool $include_network = true, bool $plans_only = false ): array {
		if ( empty( $prototype_statuses ) ) {
			return [];
		}
		// Memoized per status set and scope: the plan, Access and Managed on filters
		// ask for overlapping sets in one request, each of which would otherwise
		// repeat the full subscription scan below.
		sort( $prototype_statuses );
		$cache_key = implode( ',', $prototype_statuses ) . ( $include_network ? '' : ':local' ) . ( $plans_only ? ':plans' : '' );
		if ( isset( $this->raw_status_ids_cache[ $cache_key ] ) ) {
			return $this->raw_status_ids_cache[ $cache_key ];
		}

		// The network-inclusive set is the local one plus the network index, so the
		// costly scan of this site's subscriptions runs once per status set.
		if ( $include_network ) {
			$ids = $this->customer_ids_for_raw_statuses( $prototype_statuses, false, $plans_only );
			// Subscriptions other network sites manage count like local ones: the row
			// shows their status, so the filter has to match it. The index holds mapped
			// statuses.
			foreach ( $this->network_subscription_index() as $network_row ) {
				if ( in_array( $network_row['status'], $prototype_statuses, true ) ) {
					$ids[] = $network_row['user_id'];
				}
			}
			$this->raw_status_ids_cache[ $cache_key ] = array_values( array_unique( array_filter( $ids ) ) );
			return $this->raw_status_ids_cache[ $cache_key ];
		}

		$ids = [];

		// Individual + owned subscriptions in a matching WCS status, read in SQL.
		// Bounded to the same ceiling the include set is capped at, unless a filter
		// can exclude by it. The row leaves out what ended unpaid.
		$wcs_statuses = self::wcs_statuses_for( $prototype_statuses );
		$paid         = [ 'cancelled' ] === $prototype_statuses;
		$group_ids    = $this->group_subscription_ids();
		if ( ! empty( $wcs_statuses ) && function_exists( 'wcs_get_subscription' ) ) {
			$ids = Subscribers_Index::holder_ids( compact( 'paid', 'plans_only' ) + [ 'statuses' => $wcs_statuses ] + [ 'exclude_ids' => $group_ids ], $plans_only ? PHP_INT_MAX : $this->cap );
		}

		// Group members inherit their group's status.
		$ids = array_merge( $ids, Subscribers_Index::people( Subscribers_Index::ids_where( $group_ids, compact( 'paid' ) + [ 'statuses' => $prototype_statuses ] ) ) );

		$this->raw_status_ids_cache[ $cache_key ] = array_values( array_unique( array_filter( $ids ) ) );
		return $this->raw_status_ids_cache[ $cache_key ];
	}

	/**
	 * Holder IDs of subscriptions (individual, group, or managed on another
	 * network site) on any of the named plans.
	 *
	 * A cancelled plan qualifies its holder only when no live plan remains, because
	 * that is what the Subscription column shows: visiblePlanEntries() in
	 * SubscriberList.jsx hides a cancelled plan for anyone still holding a live one.
	 * Without the reduction a reader who cancelled one plan and bought another comes
	 * back under the cancelled plan's filter displaying only the plan they moved to,
	 * which is the round trip Subscribers_Wizard::api_get_plans() exists to guarantee.
	 * customer_ids_for_statuses() applies the same rule on the status axis, where donations count too.
	 *
	 * @param string[] $plan_names Plan display names.
	 * @param int      $limit      Most individual holders to read, shared out per product.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_plans( array $plan_names, int $limit ): array {
		$ids           = [];
		$cancelled_ids = [];

		// Group plans, matched by the name their members see (group_plan_name()).
		// Members inherit their group's status, so a cancelled group is cancelled for
		// every one of them.
		//
		// The submitted names went through sanitize_text_field(), and /plans lists
		// raw names, so match each raw name by its sanitized form before the exact
		// SQL comparison. A name with a tab or a `<` still finds its Team.
		$group_ids       = $this->group_subscription_ids();
		$raw_group_names = array_values(
			array_filter(
				Subscribers_Index::plan_names( $group_ids ),
				fn( $name ) => in_array( sanitize_text_field( $name ), $plan_names, true )
			)
		);
		// An empty list would leave the index unfiltered and match every group.
		if ( $raw_group_names ) {
			$live_groups   = Subscribers_Index::ids_where(
				$group_ids,
				[
					'plan_names' => $raw_group_names,
					'statuses'   => [ 'active', 'pending', 'on-hold' ],
				]
			);
			$closed_groups = Subscribers_Index::ids_where(
				$group_ids,
				[
					'plan_names' => $raw_group_names,
					'statuses'   => [ 'cancelled' ],
					'paid'       => true,
				]
			);
			$ids           = Subscribers_Index::people( $live_groups );
			$cancelled_ids = Subscribers_Index::people( $closed_groups );
		}

		// Individual plans, matched by product name → holders of subscriptions for
		// that product, read in SQL.
		//
		// The cap is shared out per product instead of consumed in order, so one plan
		// with more holders than the whole budget cannot leave the other plans in the
		// same multi-select matching nobody. Live and cancelled holders each take a
		// share; resolve() trims the combined set to the cap.
		$product_ids = $this->product_ids_for_names( $plan_names );
		if ( ! empty( $product_ids ) && function_exists( 'wcs_get_subscription' ) ) {
			$per_product = max( 1, intdiv( $limit, count( $product_ids ) ) );
			foreach ( $product_ids as $product_id ) {
				// A group on this product was matched with all its members above; its
				// subscription's holder alone may not be one of them (a gifted group).
				$ids           = array_merge(
					$ids,
					Subscribers_Index::holder_ids(
						[
							'product_ids' => [ $product_id ],
							'statuses'    => self::wcs_statuses_for( [ 'active', 'pending', 'on-hold' ] ),
							'exclude_ids' => $group_ids,
							'plans_only'  => true,
						],
						$per_product
					)
				);
				$cancelled_ids = array_merge(
					$cancelled_ids,
					Subscribers_Index::holder_ids(
						[
							'product_ids' => [ $product_id ],
							'statuses'    => self::wcs_statuses_for( [ 'cancelled' ] ),
							'exclude_ids' => $group_ids,
							'paid'        => true,
							'plans_only'  => true,
						],
						$per_product
					)
				);
			}
		}

		// Plans held on other network sites, matched by the label the row shows, such as
		// "Fan Membership (Node Daily)". The labels are sanitized like the submitted
		// names in resolve(), so every network option /plans offers
		// matches its holders. They join the same cancelled reduction below.
		foreach ( $this->network_subscription_index() as $network_row ) {
			if ( ! in_array( sanitize_text_field( $network_row['plan_label'] ), $plan_names, true ) ) {
				continue;
			}
			if ( 'cancelled' === $network_row['status'] ) {
				$cancelled_ids[] = $network_row['user_id'];
			} else {
				$ids[] = $network_row['user_id'];
			}
		}

		// The live set is the one customer_ids_for_raw_statuses() memoizes for the
		// access filter, so this costs no extra scan when both filters are active.
		if ( ! empty( $cancelled_ids ) ) {
			$ids = array_merge( $ids, array_diff( $cancelled_ids, $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ], plans_only: true ) ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Holder IDs of subscriptions managed in any of the given places: this site
	 * (Subscribers_Wizard::MANAGED_ON_THIS_SITE) or other network sites, by name.
	 *
	 * Reduced like customer_ids_for_plans(): a cancelled subscription qualifies its
	 * holder only when no live plan remains, since the Subscription column hides it
	 * otherwise.
	 *
	 * @param string[] $places Subscribers_Wizard::MANAGED_ON_THIS_SITE and/or network site names.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_managed_on( array $places ): array {
		$ids           = [];
		$cancelled_ids = [];

		if ( in_array( Subscribers_Wizard::MANAGED_ON_THIS_SITE, $places, true ) ) {
			$ids           = $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ], false, true );
			$cancelled_ids = $this->customer_ids_for_raw_statuses( [ 'cancelled' ], false, true );
		}

		foreach ( $this->network_subscription_index() as $network_row ) {
			if ( ! in_array( sanitize_text_field( $network_row['site_name'] ), $places, true ) ) {
				continue;
			}
			if ( 'cancelled' === $network_row['status'] ) {
				$cancelled_ids[] = $network_row['user_id'];
			} else {
				$ids[] = $network_row['user_id'];
			}
		}

		if ( ! empty( $cancelled_ids ) ) {
			$ids = array_merge( $ids, array_diff( $cancelled_ids, $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ], plans_only: true ) ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Customer IDs holding a complimentary subscription, individual or group.
	 *
	 * Reduced like customer_ids_for_plans(): a cancelled comp qualifies its holder only
	 * when no live plan remains, since the Subscription column hides it otherwise. A
	 * group's members inherit its stamp, as they inherit its status. Read in SQL, up to
	 * this instance's cap of individual holders, live and cancelled each.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_complimentary(): array {
		$group_ids     = $this->group_subscription_ids();
		$ids           = Subscribers_Index::people(
			Subscribers_Index::ids_where(
				$group_ids,
				[
					'complimentary' => true,
					'statuses'      => [ 'active', 'pending', 'on-hold' ],
				]
			)
		);
		$cancelled_ids = Subscribers_Index::people(
			Subscribers_Index::ids_where(
				$group_ids,
				[
					'complimentary' => true,
					'statuses'      => [ 'cancelled' ],
					'paid'          => true,
				]
			)
		);
		// Individual comps, by customer. Group subscriptions are left out: they are
		// counted with their members above.
		if ( function_exists( 'wcs_get_subscription' ) ) {
			$individual    = [
				'complimentary' => true,
				'exclude_ids'   => $group_ids,
				'customer'      => true,
				'plans_only'    => true,
			];
			$ids           = array_merge( $ids, Subscribers_Index::holder_ids( $individual + [ 'statuses' => self::wcs_statuses_for( [ 'active', 'pending', 'on-hold' ] ) ], $this->cap ) );
			$cancelled_ids = array_merge( $cancelled_ids, Subscribers_Index::holder_ids( $individual + [ 'paid' => true ] + [ 'statuses' => self::wcs_statuses_for( [ 'cancelled' ] ) ], $this->cap ) );
		}
		if ( ! empty( $cancelled_ids ) ) {
			$ids = array_merge( $ids, array_diff( $cancelled_ids, $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ], plans_only: true ) ) );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Resolve product IDs whose title exactly matches any of the given names.
	 *
	 * @param string[] $names Product names.
	 *
	 * @return int[] Matching product IDs.
	 */
	private function product_ids_for_names( array $names ): array {
		$ids = [];
		foreach ( array_unique( $names ) as $name ) {
			// Product titles aren't unique, so collect every published product that
			// carries this exact name rather than just the first match.
			$query = new \WP_Query(
				[
					'post_type'              => [ 'product', 'product_variation' ],
					'post_status'            => 'publish',
					'title'                  => $name,
					// Bounded to the screen's filter cap, whatever this instance's cap;
					// product titles collide rarely, so this ceiling is only a runaway guard.
					'posts_per_page'         => Subscribers_Wizard::FILTER_INCLUDE_CAP,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				]
			);
			foreach ( $query->posts as $post_id ) {
				$ids[] = (int) $post_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Map prototype statuses onto the WooCommerce Subscriptions statuses that
	 * collapse into them (the inverse of map_subscription_status()).
	 *
	 * @param string[] $prototype_statuses Prototype statuses.
	 *
	 * @return string[] Distinct WCS status slugs.
	 */
	private static function wcs_statuses_for( array $prototype_statuses ): array {
		// on-hold is the catch-all display bucket in map_subscription_status(), so its
		// inverse carries every other registered WCS status that also renders as
		// on-hold (a mid-switch 'switched' subscription, a plugin's custom status) to
		// keep display and filter in step.
		$map = [
			'active'    => [ 'active', 'pending-cancel' ],
			'pending'   => [ 'pending' ],
			'on-hold'   => [ 'on-hold', 'switched' ],
			'cancelled' => [ 'cancelled', 'expired' ],
		];
		if ( function_exists( 'wcs_get_subscription_statuses' ) ) {
			$registered     = array_map( fn( $status ) => preg_replace( '/^wc-/', '', $status ), array_keys( \wcs_get_subscription_statuses() ) );
			$map['on-hold'] = array_values( array_unique( array_merge( $map['on-hold'], array_diff( $registered, array_merge( ...array_values( $map ) ) ) ) ) );
		}
		$wcs = [];
		foreach ( $prototype_statuses as $status ) {
			if ( isset( $map[ $status ] ) ) {
				$wcs = array_merge( $wcs, $map[ $status ] );
			}
		}
		return array_values( array_unique( $wcs ) );
	}

	/**
	 * Sort a reader query by the name each row shows, for `pre_user_query`. The
	 * caller hooks it around one query built from reader_query_args().
	 *
	 * WP_User_Query sorts on a column only, so the name sort is swapped for the
	 * name each row shows (Subscribers_Wizard::person_name()), with the ID keeping ties stable across
	 * pages. The query var limits the swap to this query, not to any user query
	 * another plugin runs while it is being built.
	 *
	 * @param \WP_User_Query $query The user query being built.
	 */
	public static function order_by_shown_name( \WP_User_Query $query ): void {
		if ( empty( $query->query_vars['newspack_order_by_shown_name'] ) ) {
			return;
		}
		global $wpdb;
		$order                = 'ASC' === $query->query_vars['order'] ? 'ASC' : 'DESC';
		$query->query_orderby = 'ORDER BY ' . Subscribers_Index::PERSON_NAME_SQL . " {$order}, {$wpdb->users}.ID {$order}"; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Names the table WP_User_Query already reads.
	}

	/**
	 * The IDs of the site's group subscriptions, for Subscribers_Index.
	 *
	 * IDs only. Every group question the filters and the wizard ask is answered in
	 * SQL over this set, and only a page of results is ever loaded as subscriptions.
	 *
	 * @return int[]
	 */
	public function group_subscription_ids(): array {
		if ( ! class_exists( '\Newspack\Group_Subscription_Settings' ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return [];
		}
		return array_map( 'intval', Group_Subscription_Settings::get_group_subscription_ids() );
	}

	/**
	 * Every subscription other network sites manage, for the readers who hold any,
	 * reduced to what the list's filters read: whose it is, what it is called and
	 * how its status displays.
	 *
	 * The server-side status and plan filters and the plan options have to see these
	 * the way the list row does, or a reader whose only subscription is elsewhere
	 * shows an Active badge and then vanishes under the Active filter. The rows come
	 * from the `newspack_subscribers_network_subscription_index` filter, which the
	 * network plugin answers when it is active. Records go through the same checks as
	 * the row's (normalize_network_record()); a row with no valid `user_id` is dropped
	 * too. `status` is mapped through map_subscription_status() here, so callers
	 * compare it with prototype statuses directly.
	 *
	 * The filter is always asked for Subscribers_Wizard::FILTER_INCLUDE_CAP readers,
	 * whatever this instance's cap: that bound is part of the filter's contract with
	 * the network plugin.
	 *
	 * Read once per instance. The wizard builds a new instance with each request's
	 * caches, so that is once per request.
	 *
	 * @return array<int,array{user_id:int,plan_label:string,has_plan_name:bool,site_name:string,status:string,raw_status:string}>
	 */
	public function network_subscription_index(): array {
		if ( null !== $this->network_index_cache ) {
			return $this->network_index_cache;
		}

		/**
		 * The subscriptions held on other sites of the Newspack Network, for the readers
		 * who hold any.
		 *
		 * @param array[] $rows      Rows so far. Each is a network subscription record, as
		 *                           `newspack_subscribers_network_subscriptions` supplies, plus
		 *                           the integer `user_id` of the reader it belongs to.
		 * @param int     $max_users The most distinct readers to supply rows for.
		 */
		$rows = apply_filters( 'newspack_subscribers_network_subscription_index', [], Subscribers_Wizard::FILTER_INCLUDE_CAP );

		$index = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$network = self::normalize_network_record( $row );
			$user_id = is_array( $row ) ? ( $row['user_id'] ?? null ) : null;
			if ( null === $network || ! is_numeric( $user_id ) || (int) $user_id <= 0 ) {
				continue;
			}
			$index[] = [
				'user_id'       => (int) $user_id,
				'plan_label'    => $network['plan_label'],
				'has_plan_name' => $network['has_plan_name'],
				'site_name'     => $network['site_name'],
				'status'        => self::map_subscription_status( $network['status'] ),
				'raw_status'    => $network['status'],
			];
		}

		$this->network_index_cache = $index;
		return $index;
	}

	/**
	 * Check one record of a subscription managed on another network site, and settle
	 * the label it goes by.
	 *
	 * The list row (Subscribers_Wizard::get_network_subscriptions()) and the filter
	 * index (network_subscription_index()) both read records through this, so they can't
	 * disagree about whether a record counts or what its plan is called. That is what
	 * lets a plan label on a row filter back to the reader who holds it.
	 *
	 * A record needs a positive numeric `id`, a `site_name` with something in it once
	 * trimmed, and a non-empty string `status` outside Subscribers_Wizard::UNLISTED_STATUSES.
	 * A missing `plan` reads as empty.
	 *
	 * @param mixed $record One record from the network filters.
	 *
	 * @return array{id:int,status:string,plan_name:string,plan_label:string,has_plan_name:bool,site_name:string,site_url:string,edit_url:string}|null
	 *         The record with its raw `status`, or null when it does not fit the shape.
	 */
	public static function normalize_network_record( $record ): ?array {
		if ( ! is_array( $record ) ) {
			return null;
		}
		$id = $record['id'] ?? null;
		if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
			return null;
		}
		$site_name = isset( $record['site_name'] ) && is_string( $record['site_name'] ) ? trim( $record['site_name'] ) : '';
		if ( '' === $site_name ) {
			return null;
		}
		$status = $record['status'] ?? null;
		// A failed checkout on the other site trashes its subscription, and the record
		// carries that status. It counts no more than a trashed subscription here.
		if ( ! is_string( $status ) || '' === $status || in_array( $status, Subscribers_Wizard::UNLISTED_STATUSES, true ) ) {
			return null;
		}
		$plan      = isset( $record['plan'] ) && is_string( $record['plan'] ) ? trim( $record['plan'] ) : '';
		$plan_name = self::network_plan_name( $plan, (int) $id );

		return [
			'id'            => (int) $id,
			'status'        => $status,
			'plan_name'     => $plan_name,
			'plan_label'    => self::network_plan_label( $plan_name, $site_name ),
			'has_plan_name' => '' !== $plan,
			'site_name'     => $site_name,
			'site_url'      => isset( $record['site_url'] ) && is_string( $record['site_url'] ) ? $record['site_url'] : '',
			'edit_url'      => isset( $record['edit_url'] ) && is_string( $record['edit_url'] ) ? $record['edit_url'] : '',
		];
	}

	/**
	 * The name a subscription managed on another network site goes by on its own.
	 *
	 * A subscription with no product names falls back to its ID so the label is
	 * never just a site name in brackets.
	 *
	 * @param string $plan The plan name, or an empty string when the subscription has no products.
	 * @param int    $id   The subscription's ID on its own site.
	 *
	 * @return string
	 */
	private static function network_plan_name( string $plan, int $id ): string {
		return '' !== $plan
			? $plan
			// translators: %d: the subscription's ID on the site that manages it.
			: sprintf( __( 'Subscription #%d', 'newspack-plugin' ), $id );
	}

	/**
	 * The label a subscription managed on another network site goes by: its plan
	 * and the site it lives on, such as "Fan Membership (Node Daily)".
	 *
	 * @param string $plan_name The plan name, from network_plan_name().
	 * @param string $site_name The name of the site that manages the subscription.
	 *
	 * @return string
	 */
	private static function network_plan_label( string $plan_name, string $site_name ): string {
		return sprintf(
			/* translators: 1: plan name, 2: site name */
			_x( '%1$s (%2$s)', 'plan name and the network site that manages it', 'newspack-plugin' ),
			$plan_name,
			$site_name
		);
	}

	/**
	 * Map a WooCommerce Subscriptions status onto the prototype's status
	 * vocabulary (active / pending / on-hold / cancelled).
	 *
	 * The admin UI was designed against these four values; WCS carries a handful
	 * more that collapse cleanly onto them:
	 *   - active, pending-cancel → active (still entitled)
	 *   - pending               → pending (awaiting first payment)
	 *   - on-hold               → on-hold (failed/paused renewal)
	 *   - cancelled, expired    → cancelled (no longer entitled)
	 * Anything unrecognised is treated as on-hold, the safe "needs attention"
	 * bucket, rather than surfacing a raw WCS slug the UI has no label for.
	 *
	 * @param string $wcs_status The WooCommerce Subscriptions status slug.
	 *
	 * @return string One of 'active' | 'pending' | 'on-hold' | 'cancelled'.
	 */
	public static function map_subscription_status( string $wcs_status ): string {
		return match ( $wcs_status ) {
			'active', 'pending-cancel' => 'active',
			'pending'                  => 'pending',
			'cancelled', 'expired'     => 'cancelled',
			default                    => 'on-hold',
		};
	}

	/**
	 * Whether the screen shows a subscription at all. See Subscribers_Wizard::UNLISTED_STATUSES.
	 *
	 * @param mixed $subscription A subscription, or anything a filter on the reader's subscription list returned.
	 *
	 * @return bool
	 */
	public static function is_listed( $subscription ): bool {
		return $subscription instanceof \WC_Subscription && ! in_array( $subscription->get_status(), Subscribers_Wizard::UNLISTED_STATUSES, true );
	}

	/**
	 * Why and when a subscription ended, or null while it hasn't.
	 *
	 * @param string      $status The raw status.
	 * @param string|null $date   'YYYY-MM-DD', or null when unknown.
	 *
	 * @return array|null { reason: cancelled or lapsed, date }.
	 */
	public static function ended( string $status, ?string $date ): ?array {
		return 'cancelled' !== self::map_subscription_status( $status ) ? null : [
			'reason' => 'expired' === $status ? 'lapsed' : 'cancelled',
			'date'   => $date,
		];
	}

	/**
	 * Whether a subscription ended with its parent order never paid: an abandoned checkout, which the list leaves out.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	public static function ended_unpaid( \WC_Subscription $subscription ): bool {
		$parent = self::ended( $subscription->get_status(), null ) ? $subscription->get_parent() : null;
		return $parent && in_array( $parent->get_status(), Subscribers_Index::UNPAID_STATUSES, true );
	}

	/**
	 * Resolve a subscription's product name: an individual plan's display name, or
	 * the product behind a group.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return string The product name, or '' when it can't be resolved.
	 */
	public static function individual_plan_name( \WC_Subscription $subscription ): string {
		if ( ! class_exists( '\Newspack\WooCommerce_Subscriptions' ) || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$product_id = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		$product    = $product_id ? \wc_get_product( $product_id ) : false;
		return $product ? (string) $product->get_name() : '';
	}

	/**
	 * The plan name a group's members see in the Subscription column: the product
	 * the group is sold on, which is what they subscribe to. The group's own name
	 * belongs to the group screens and the Group role column. Falls back to the
	 * group's name when the product is gone.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param array            $settings     The group's resolved settings.
	 *
	 * @return string
	 */
	public static function group_plan_name( \WC_Subscription $subscription, array $settings ): string {
		$product_name = trim( self::individual_plan_name( $subscription ) );
		return '' !== $product_name ? $product_name : trim( (string) $settings['name'] );
	}

	/**
	 * The subscriptions a reader holds, one row each, for a Readers export.
	 *
	 * Candidates come from two places: the reader's own and gifted subscriptions
	 * (wcs_get_users_subscriptions()), and the subscriptions named in their group
	 * member and group manager user meta. Reading both keys finds every
	 * subscription the reader might touch. A candidate is then kept only if
	 * Subscription_Readers lists this reader as a holder, so a manager who is not
	 * also the owner or a member gets nothing. That keeps these rows identical
	 * to the per-member subscriptions export, which uses the same rule, and it
	 * means a gift shows under its recipient, not its buyer.
	 *
	 * Unlisted statuses and abandoned checkouts are dropped, as on the screen.
	 *
	 * @param int $user_id The reader's user ID.
	 *
	 * @return array<int,array{subscription:\WC_Subscription,access_through:string,group_name:string}> In subscription-ID order.
	 *               access_through is a value from Subscription_Readers::readers(); group_name is '' for a non-group subscription.
	 */
	public function reader_subscriptions( int $user_id ): array {
		if ( ! function_exists( 'wcs_get_users_subscriptions' ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return [];
		}
		$candidates = [];
		foreach ( (array) \wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			if ( $subscription instanceof \WC_Subscription ) {
				$candidates[ $subscription->get_id() ] = $subscription;
			}
		}
		foreach ( [ Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, Group_Subscription::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY ] as $meta_key ) {
			foreach ( array_unique( array_map( 'absint', (array) \get_user_meta( $user_id, $meta_key, false ) ) ) as $subscription_id ) {
				if ( ! $subscription_id || isset( $candidates[ $subscription_id ] ) ) {
					continue;
				}
				$subscription = \wcs_get_subscription( $subscription_id );
				if ( $subscription instanceof \WC_Subscription ) {
					$candidates[ $subscription_id ] = $subscription;
				}
			}
		}
		ksort( $candidates );

		$rows = [];
		foreach ( $candidates as $subscription ) {
			if ( ! self::is_listed( $subscription ) || self::ended_unpaid( $subscription ) ) {
				continue;
			}
			$group   = Subscription_Readers::group( $subscription );
			$readers = Subscription_Readers::readers( $subscription, $group );
			if ( ! isset( $readers[ $user_id ] ) ) {
				continue;
			}
			$rows[] = [
				'subscription'   => $subscription,
				'access_through' => $readers[ $user_id ],
				'group_name'     => $group ? $group['name'] : '',
			];
		}
		return $rows;
	}

	/**
	 * Whether one subscription passes the row-level filters.
	 *
	 * The screen filters readers with resolve(); this picks which of a reader's subscriptions
	 * become rows. Every active filter must pass. `status`, `plan`, `plan_exclude`,
	 * `access` and `managed_on` apply here; `search`, `support*`, `donation*`,
	 * the sort and unknown keys describe the reader, not the subscription, and
	 * are ignored.
	 *
	 * A donation is no plan, so a named plan never matches one. Choosing "never
	 * subscribed" keeps donations, since a donor has no plan on the screen.
	 * Group subscriptions match by the product name their members see, as on the screen.
	 *
	 * A donation also fails `managed_on`: the screen's local Managed on set is built
	 * from plans only, so a recurring donation is not what that filter selects.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param array            $params       The request's params.
	 *
	 * @return bool
	 */
	public function subscription_matches( \WC_Subscription $subscription, array $params ): bool {
		$values = fn( string $key ) => array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $params[ $key ] ?? null ) ) ) ) );

		$statuses = $values( 'status' );
		if ( $statuses && ! in_array( self::map_subscription_status( $subscription->get_status() ), $statuses, true ) ) {
			return false;
		}

		$donation = Donations::is_platform_wc() && Donations::is_donation_order( $subscription );

		$plans = $values( 'plan' );
		if ( $plans ) {
			$never = in_array( Subscribers_Wizard::NEVER_SUBSCRIBED, $plans, true );
			$named = array_values( array_diff( $plans, [ Subscribers_Wizard::NEVER_SUBSCRIBED ] ) );
			$plan_matches = $donation ? $never : ( $named && $this->on_named_plan( $subscription, $named ) );
			if ( ! $plan_matches ) {
				return false;
			}
		}

		$excluded = array_values( array_diff( $values( 'plan_exclude' ), [ Subscribers_Wizard::NEVER_SUBSCRIBED ] ) );
		if ( $excluded && ! $donation && $this->on_named_plan( $subscription, $excluded ) ) {
			return false;
		}

		if ( in_array( 'complimentary', $values( 'access' ), true ) && ! Complimentary_Access::is_complimentary_order( $subscription ) ) {
			return false;
		}

		$managed_on = $values( 'managed_on' );
		if ( $managed_on && ( $donation || ! in_array( Subscribers_Wizard::MANAGED_ON_THIS_SITE, $managed_on, true ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether any filter asks for a kind of subscription, so that a listed reader
	 * holding none of it gets no row.
	 *
	 * A filter that only widens or describes the reader doesn't count: a plan
	 * filter that includes "never subscribed", `plan_exclude`, the support and
	 * donation filters, search and sort. The caller uses this to decide whether
	 * a reader with no matching subscription still gets a row.
	 *
	 * @param array $params The request's params.
	 *
	 * @return bool
	 */
	public static function has_inclusion_filter( array $params ): bool {
		$values = fn( string $key ) => array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $params[ $key ] ?? null ) ) ) );

		return ! empty( $values( 'status' ) )
			// With "never subscribed" chosen, the screen also lists readers who never
			// held a plan, so a plan filter narrows only without it.
			|| ( ! empty( $values( 'plan' ) ) && ! in_array( Subscribers_Wizard::NEVER_SUBSCRIBED, $values( 'plan' ), true ) )
			|| in_array( 'complimentary', $values( 'access' ), true )
			|| ! empty( $values( 'managed_on' ) );
	}

	/**
	 * Whether a subscription is on any of the named plans.
	 *
	 * A group matches by sanitized plan name, like customer_ids_for_plans(). An
	 * individual subscription matches when any line item's product or variation
	 * is one of the products carrying a name, as the screen's SQL matches
	 * (Subscribers_Index::line_item_sql()). So a subscription on a variation
	 * matches its parent's name and its own.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param string[]         $names        Sanitized plan names.
	 *
	 * @return bool
	 */
	private function on_named_plan( \WC_Subscription $subscription, array $names ): bool {
		if ( Subscription_Readers::group( $subscription ) ) {
			$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
			return in_array( sanitize_text_field( self::group_plan_name( $subscription, $settings ) ), $names, true );
		}
		sort( $names );
		$key                               = implode( "\n", $names );
		$this->plan_product_ids_cache[ $key ] ??= $this->product_ids_for_names( $names );
		foreach ( $subscription->get_items() as $item ) {
			if ( array_intersect( [ (int) $item->get_product_id(), (int) $item->get_variation_id() ], $this->plan_product_ids_cache[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}
}
