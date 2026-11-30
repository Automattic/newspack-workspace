<?php
/**
 * Newspack Subscribers management wizard.
 *
 * The admin-side, people-first view of the site's subscribers and group
 * subscriptions. Ported from the signed-off i2 design prototype; it lives under
 * the Audience menu and is visible to anyone who can manage Access Control
 * (Capabilities::MANAGE_ACCESS_CONTROL).
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

require_once NEWSPACK_ABSPATH . '/includes/wizards/class-wizard.php';

/**
 * Subscribers wizard.
 */
class Subscribers_Wizard extends Wizard {

	/**
	 * The slug of this wizard.
	 *
	 * @var string
	 */
	protected $slug = 'newspack-subscribers';

	/**
	 * The capability required to access this wizard.
	 *
	 * @var string
	 */
	protected $capability = Capabilities::MANAGE_ACCESS_CONTROL;

	/**
	 * The parent menu slug this wizard hangs under.
	 *
	 * @var string
	 */
	protected $parent_slug = 'newspack-audience';

	/**
	 * Upper bound on the number of holder IDs a subscription-status/plan filter
	 * resolves to. Keeps both the subscription scan and the WP_User_Query IN()
	 * clause bounded on very large stores. See resolve_filter_include().
	 */
	const FILTER_INCLUDE_CAP = 10000;

	/**
	 * The `managed_on` filter value for subscriptions this site manages, as opposed
	 * to a network site's name.
	 */
	const MANAGED_ON_THIS_SITE = 'this-site';

	/**
	 * The `donor` filter value for readers who aren't donors, beside the
	 * Subscribers_Donors::KIND_* values. See resolve_donor_exclude().
	 */
	const DONOR_NONE = 'none';

	/**
	 * Subscription statuses the screen treats as no subscription at all. A failed
	 * checkout trashes its pending subscription, and wcs_get_users_subscriptions()
	 * still returns it. Subscribers_Index builds its SQL filters from this list too,
	 * so the rows, the profile and the filters agree.
	 */
	const UNLISTED_STATUSES = [ 'trash', 'draft', 'auto-draft' ];

	/**
	 * Upper bound on the number of avatars one /avatars request resolves. A single
	 * list page needs at most `per_page` (≤100); the client batches larger sets.
	 */
	const AVATAR_BATCH_CAP = 200;

	/**
	 * The most one-time donations the profile lists, newest first.
	 */
	const PROFILE_DONATIONS_LIMIT = 20;

	/**
	 * Per-request memo of holder IDs keyed by the sorted status set they were
	 * resolved for. See customer_ids_for_raw_statuses().
	 *
	 * @var array<string,int[]>
	 */
	private $raw_status_ids_cache = [];

	/**
	 * Per-request memo of the subscriptions other network sites manage, as
	 * { user_id, plan_label, site_name, status } rows with the status already
	 * mapped. Null until resolved. See network_subscription_index().
	 *
	 * @var array<int,array{user_id:int,plan_label:string,site_name:string,status:string}>|null
	 */
	private ?array $network_index_cache = null;

	/**
	 * Per-request memo of donation subscription holders, as
	 * Subscribers_Donors::holders() returns them. Null until resolved. See
	 * customer_ids_for_donor_kind().
	 *
	 * @var array{live:int[],ended:int[]}|null
	 */
	private ?array $donor_holders_cache = null;

	/**
	 * Per-request memo of the readers with each donor flag set, keyed by the
	 * Reader_Data key. See customer_ids_for_donor_kind().
	 *
	 * @var array<string,int[]>
	 */
	private array $donor_flag_ids_cache = [];

	/**
	 * Per-request memo of newsletter list public ID → display title, built once
	 * from the site's own subscription lists. Null once resolved means the site
	 * has no list registry to read. See get_newsletter_list_titles().
	 *
	 * @var array<string,string>|null
	 */
	private ?array $newsletter_list_titles_cache = null;

	/**
	 * Whether the newsletter-list registry has been resolved this request. Kept
	 * apart from the memo itself because a null memo is a resolved state — the
	 * registry is unreadable — and not an unfilled one.
	 *
	 * @var bool
	 */
	private bool $newsletter_list_titles_resolved = false;

	/**
	 * User meta key holding a reader's tags: short, admin-applied labels
	 * ("vip", "met-in-person"). Stored on the user as an array of strings.
	 *
	 * This is site-local data. The connected ESP also carries per-contact tags,
	 * but reading those is a per-reader API call — on a 50-row page that is a
	 * rate-limit and latency problem that needs a batching/caching layer of its
	 * own, so the column is deliberately fed from local data only.
	 *
	 * Read-only for now: nothing in the plugin writes this key, and it is not
	 * registered with register_meta(), so the column reads empty on every site
	 * until a later slice lands the write path. Whatever does that will need an
	 * auth_callback and a sanitize_callback — reader-writable tags would let a
	 * reader label themselves.
	 */
	const READER_TAGS_META = 'newspack_reader_tags';

	/**
	 * Constructor.
	 *
	 * @param array $args Optional arguments.
	 */
	public function __construct( $args = [] ) {
		parent::__construct( $args );
		add_action( 'rest_api_init', [ $this, 'register_api_endpoints' ] );
	}

	/**
	 * Whether this wizard is available.
	 *
	 * The subscribers surface is the admin face of the group-subscription / Access
	 * Control feature, so it rides the same flag the rest of that code gates on
	 * rather than introducing a new one — a site without Access Control has no
	 * group data to manage here.
	 *
	 * @return bool
	 */
	public function is_feature_enabled() {
		return Content_Gate::is_newspack_feature_enabled();
	}

	/**
	 * Get the name for this wizard.
	 *
	 * @return string The wizard name.
	 */
	public function get_name() {
		return esc_html__( 'Audience Management / Readers', 'newspack-plugin' );
	}

	/**
	 * Add the Readers subpage under the Audience menu.
	 */
	public function add_page() {
		if ( ! $this->is_feature_enabled() ) {
			return;
		}
		add_submenu_page(
			$this->parent_slug,
			$this->get_name(),
			esc_html__( 'Readers', 'newspack-plugin' ),
			$this->capability,
			$this->slug,
			[ $this, 'render_wizard' ]
		);
	}

	/**
	 * Register REST endpoints.
	 */
	public function register_api_endpoints() {
		if ( ! $this->is_feature_enabled() ) {
			return;
		}
		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/avatars',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'api_get_avatars' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
				'args'                => [
					'emails' => [
						'type'              => 'array',
						'required'          => true,
						'items'             => [ 'type' => 'string' ],
						// Sanitized declaratively, like the sibling `size` arg. Invalid
						// entries are dropped rather than failing the whole request:
						// one malformed address shouldn't blank a page of avatars.
						'sanitize_callback' => [ __CLASS__, 'sanitize_emails_arg' ],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'size'   => [
						'type'              => 'integer',
						'default'           => 64,
						'minimum'           => 16,
						'maximum'           => 512,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/groups',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'api_get_groups' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
				'args'                => [
					'page'     => [
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'per_page' => [
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					// Matches the group name, the product name, and the owner's name or email.
					'search'   => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'orderby'  => [
						'type'              => 'string',
						'enum'              => array_keys( Subscribers_Index::ORDERBY ),
						'default'           => 'createdAt',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'order'    => [
						'type'              => 'string',
						'enum'              => [ 'asc', 'desc' ],
						'default'           => 'desc',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'status'   => [
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => [ 'active', 'pending', 'on-hold', 'cancelled' ],
						],
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					],
					// Product names, as the Subscription column shows them.
					'product'  => [
						'type'              => 'array',
						'items'             => [ 'type' => 'string' ],
						'maxItems'          => 100,
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/groups/(?P<id>\d+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'api_get_group' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
				'args'                => [
					'id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/plans',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'api_get_plans' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
			]
		);

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/subscribers',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'api_get_subscribers' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
				'args'                => [
					'page'       => [
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'per_page'   => [
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'search'     => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'orderby'    => [
						'type'              => 'string',
						'enum'              => [ 'name', 'memberSince' ],
						'default'           => 'memberSince',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'order'      => [
						'type'              => 'string',
						'enum'              => [ 'asc', 'desc' ],
						'default'           => 'desc',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'status'     => [
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => [ 'active', 'pending', 'on-hold', 'cancelled' ],
						],
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'access'     => [
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => [ 'complimentary' ],
						],
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'plan'       => [
						'type'              => 'array',
						'items'             => [ 'type' => 'string' ],
						// Each name costs an unindexed post_title lookup plus a
						// subscription scan, so the list is bounded. No real filter
						// selects more plans than a site sells. /plans deliberately
						// returns every name uncapped — the two are not a matched
						// pair, and a site selling more than this many plans would
						// offer options that a full selection cannot submit.
						'maxItems'          => 100,
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					],
					// Where a reader's subscriptions are managed: this site, or other
					// network sites by name.
					'managed_on' => [
						'type'              => 'array',
						'items'             => [ 'type' => 'string' ],
						'maxItems'          => 100,
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					],
					// The kind of donor a reader's badge reads, or not a donor. Ignored
					// where donor labels are off (see donor_filter()).
					'donor'      => [
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => [
								Subscribers_Donors::KIND_ONE_TIME,
								Subscribers_Donors::KIND_RECURRING,
								Subscribers_Donors::KIND_FORMER,
								self::DONOR_NONE,
							],
						],
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);

		// The single-subscriber read backing the person profile (L1). Registered
		// after the collection route; the two regexes are disjoint, so order is
		// presentational rather than load-bearing.
		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/subscribers/(?P<id>\d+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'api_get_subscriber' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
				'args'                => [
					'id' => [
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);

		// On-hold recovery (NPPD-1753). Both act on one individual
		// subscription; group money actions deliberately live with the group
		// surface instead.
		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/subscriptions/(?P<id>\d+)/reactivate',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'api_reactivate_subscription' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
				'args'                => [
					'id'   => [
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'mode' => [
						'type'              => 'string',
						'required'          => true,
						'enum'              => [ 'free', 'charge' ],
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);

		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/wizard/' . $this->slug . '/subscriptions/(?P<id>\d+)/payment-link',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'api_send_payment_link' ],
				'permission_callback' => [ $this, 'api_permissions_check' ],
				'args'                => [
					'id' => [
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);

		// The payment-action routes (change payment method, refund/cancel, plan
		// change, default card) live in their own class; they share this wizard's
		// permission check so the whole surface has one capability gate.
		Subscribers_Payments::register_routes( [ $this, 'api_permissions_check' ] );
	}

	/**
	 * Sanitize the /avatars `emails` arg: valid addresses only, deduplicated and
	 * bounded to AVATAR_BATCH_CAP.
	 *
	 * Invalid entries are dropped rather than rejected so a single malformed
	 * address can't fail the whole batch.
	 *
	 * @param mixed $emails The raw `emails` request arg.
	 *
	 * @return string[] Sanitized, unique, capped email addresses.
	 */
	public static function sanitize_emails_arg( $emails ) {
		$sanitized = array_filter( array_map( 'sanitize_email', (array) $emails ) );
		return array_values( array_slice( array_unique( $sanitized ), 0, self::AVATAR_BATCH_CAP ) );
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
	public static function map_subscription_status( $wcs_status ) {
		return match ( $wcs_status ) {
			'active', 'pending-cancel' => 'active',
			'pending'                  => 'pending',
			'cancelled', 'expired'     => 'cancelled',
			default                    => 'on-hold',
		};
	}

	/**
	 * Whether the screen shows a subscription at all. See UNLISTED_STATUSES.
	 *
	 * @param mixed $subscription A subscription, or anything a filter on the reader's subscription list returned.
	 *
	 * @return bool
	 */
	private static function is_listed( $subscription ): bool {
		return $subscription instanceof \WC_Subscription && ! in_array( $subscription->get_status(), self::UNLISTED_STATUSES, true );
	}

	/**
	 * GET one page of the site's group subscriptions, hydrated for the admin group list.
	 *
	 * The list is server-paginated: Subscribers_Index filters, searches,
	 * sorts and pages the groups in SQL, and only the page it returns is loaded
	 * as subscriptions. Returns the `{ items, total, pages }` envelope the
	 * wizard's data hooks expect, plus `products`: every product name behind a
	 * group, for the Subscription filter's options.
	 *
	 * Each group carries the owner-inclusive member count and the seat limit so
	 * the list can render "used / limit" without a second round-trip.
	 *
	 * The index takes its candidates from get_group_subscription_ids(), whose
	 * product-inheritance step can include a subscription whose own settings say
	 * it is not a group. Such a row is dropped from the page here, so a page can
	 * come back one short of `per_page` without the total changing.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function api_get_groups( \WP_REST_Request $request ): \WP_REST_Response {
		$this->reset_request_caches();
		$per_page  = (int) $request->get_param( 'per_page' );
		$group_ids = $this->group_subscription_ids();
		$page      = Subscribers_Index::query(
			$group_ids,
			[
				'search'   => (string) $request->get_param( 'search' ),
				'statuses' => (array) $request->get_param( 'status' ),
				'products' => (array) $request->get_param( 'product' ),
				'orderby'  => (string) $request->get_param( 'orderby' ),
				'order'    => (string) $request->get_param( 'order' ),
				'per_page' => $per_page,
				'page'     => (int) $request->get_param( 'page' ),
			]
		);

		$items = [];
		foreach ( $page['ids'] as $subscription_id ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( ! $subscription ) {
				continue;
			}
			$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
			if ( empty( $settings['enabled'] ) ) {
				continue;
			}
			$items[] = $this->prepare_group( $subscription, $settings );
		}

		$products = Subscribers_Index::products( $group_ids );
		sort( $products, SORT_NATURAL | SORT_FLAG_CASE );

		return rest_ensure_response(
			[
				'items'    => $items,
				'total'    => $page['total'],
				'pages'    => (int) ceil( $page['total'] / $per_page ),
				'products' => $products,
			]
		);
	}

	/**
	 * GET the plan names the subscriber list can be filtered by.
	 *
	 * The subscriber list is server-paginated, so it can't derive its plan filter
	 * from the rows it happens to be showing: a plan nobody on page 1 holds would
	 * simply not be offered. This endpoint supplies the whole set instead.
	 *
	 * Names, not IDs: the `plan` filter on /subscribers matches display names, the
	 * names the Subscription column shows. Group and individual plans alike show
	 * their product's name (see group_plan_name()). Names are deduplicated, so the
	 * groups sold on one product are one option matching the members of all of them.
	 *
	 * The contract every option has to meet — pinned by a round-trip test — is that
	 * filtering on it returns the readers whose Subscription column shows it. It is
	 * what excludes a variable subscription's parent (see subscription_product_names()).
	 *
	 * Scope: the plans the site currently offers, plus the plan of every group,
	 * plus the plans readers hold on other network sites. Those come from the
	 * network index (see network_subscription_index()), which every request to
	 * this endpoint reads again. A reader can still hold a plan that isn't listed —
	 * one whose product has since been unpublished or deleted — because the
	 * alternative, deriving the list from the subscriptions themselves, means
	 * scanning every subscription on the site on each load of the list. Tracked as
	 * a follow-up rather than solved here.
	 * Donation products are deliberately not excluded: a recurring donation is a
	 * subscription and shows in the list's Subscription column, so filtering it out
	 * here would leave a visible plan unfilterable.
	 *
	 * `sites` lists, by name, the network sites that manage a subscription for any
	 * reader here: the options of the Managed on filter beside this site. It is
	 * empty off a network, and the list then offers no Managed on filter.
	 *
	 * @return \WP_REST_Response
	 */
	public function api_get_plans(): \WP_REST_Response {
		$this->reset_request_caches();
		// Group plan names come from the index, so the plan list costs one query however
		// many groups the site holds.
		$names = Subscribers_Index::plan_names( $this->group_subscription_ids() );
		foreach ( $this->subscription_product_names() as $product_name ) {
			$names[] = $product_name;
		}
		// Plans readers hold on other network sites go by the label their rows show.
		// The unique below folds the many holders of one plan into one option.
		$sites = [];
		foreach ( $this->network_subscription_index() as $network_row ) {
			$names[] = $network_row['plan_label'];
			$sites[] = $network_row['site_name'];
		}

		$names = array_values( array_unique( array_filter( array_map( 'trim', $names ) ) ) );
		// Natural, case-insensitive so the dropdown reads the way a person would
		// sort it ("Tier 2" before "Tier 10").
		sort( $names, SORT_NATURAL | SORT_FLAG_CASE );

		$sites = array_values( array_unique( $sites ) );
		sort( $sites, SORT_NATURAL | SORT_FLAG_CASE );

		return rest_ensure_response(
			[
				'items' => $names,
				'sites' => $sites,
				'total' => count( $names ),
				'pages' => 1,
			]
		);
	}

	/**
	 * The names of the site's published subscription products, variations included.
	 *
	 * Variations are listed alongside their parent because a subscription bought on
	 * a variation resolves to that variation (see individual_plan_name(), via
	 * wcs_get_canonical_product_id) and so displays the variation's name — listing
	 * only the parent would leave that plan visible in the list but unfilterable.
	 *
	 * Restricted to published products to match the filter's other half:
	 * product_ids_for_names() resolves a name back to `publish` products only, so an
	 * unpublished product's name would be an option that matches nobody.
	 *
	 * @return string[] Product names, in no particular order and possibly duplicated.
	 */
	private function subscription_product_names(): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return [];
		}
		$names    = [];
		$products = \wc_get_products(
			[
				'type'   => [ 'subscription', 'variable-subscription' ],
				'status' => 'publish',
				// Unbounded, as everywhere else this plugin enumerates subscription
				// products (Access_Rules::get_subscription_products_options,
				// Subscriptions_Tiers::get_tier_eligible_products): a site sells a
				// handful of plans, and a cap here would silently hide one.
				'limit'  => -1,
			]
		);
		foreach ( $products as $product ) {
			// A variable subscription's own name is never what a row displays:
			// individual_plan_name() resolves through wcs_get_canonical_product_id() to
			// the variation, so a subscription on "Digital - Annual" shows that, not
			// "Digital". Offering the parent name would match those subscriptions
			// (WooCommerce's product filter matches a variation line item's parent
			// _product_id) and return rows whose Subscription column shows something
			// else — the round-trip this endpoint promises. Only its variations are
			// listed, below.
			if ( ! $product->is_type( 'variable-subscription' ) ) {
				$names[] = (string) $product->get_name();
				continue;
			}
			// One product load per variation. The bound is the site's whole
			// subscription catalogue — every variation of every variable
			// subscription — resolved on each render of the Readers tab. That is
			// a handful of loads on a real Newspack catalogue; a site with hundreds
			// of variations would want these batched, but capping instead would
			// silently drop plans from the dropdown, which is the failure this
			// endpoint exists to avoid.
			foreach ( $product->get_children() as $variation_id ) {
				$variation = \wc_get_product( $variation_id );
				if ( ! $variation ) {
					continue;
				}
				// get_children() returns private variations as well as published ones,
				// and unchecking "Enabled" on a variation is how a publisher retires a
				// tier while existing subscribers keep it. product_ids_for_names()
				// resolves names against published products only, so listing a retired
				// variation here would offer the admin a plan they can see in the rows
				// below and then tell them nobody holds it.
				if ( 'publish' !== $variation->get_status() ) {
					continue;
				}
				$names[] = (string) $variation->get_name();
			}
		}
		return $names;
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
	private function group_plan_name( $subscription, array $settings ): string {
		$product_name = trim( $this->individual_plan_name( $subscription ) );
		return '' !== $product_name ? $product_name : trim( (string) $settings['name'] );
	}

	/**
	 * The IDs of the site's group subscriptions, for Subscribers_Index.
	 *
	 * IDs only. Every group question this wizard asks is answered in SQL over
	 * this set, and only a page of results is ever loaded as subscriptions.
	 *
	 * @return int[]
	 */
	private function group_subscription_ids(): array {
		if ( ! class_exists( '\Newspack\Group_Subscription_Settings' ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return [];
		}
		return array_map( 'intval', Group_Subscription_Settings::get_group_subscription_ids() );
	}

	/**
	 * The name the wizard shows for a person: the display name, else the email,
	 * else the username, so nobody is shown blank. Subscribers_Index::PERSON_NAME_SQL
	 * sorts and searches the lists by the same name.
	 *
	 * @param \WP_User $user The person.
	 *
	 * @return string
	 */
	private static function person_name( \WP_User $user ): string {
		// Spaces only, as MySQL's TRIM() strips, so the shown name and the SQL sort agree.
		foreach ( [ trim( $user->display_name, ' ' ), $user->user_email ] as $name ) {
			if ( '' !== $name ) {
				return $name;
			}
		}
		return $user->user_login;
	}

	/**
	 * Shape a group subscription for the admin group list.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param array            $settings     Its resolved group settings (name + limit).
	 *
	 * @return array
	 */
	private function prepare_group( $subscription, $settings ) {
		$owner_id   = (int) $subscription->get_user_id();
		$owner      = $owner_id ? get_userdata( $owner_id ) : false;
		$created    = $subscription->get_date_created();
		$created_at = $this->local_date( $created ? $created->getTimestamp() : null );

		return [
			'id'          => (int) $subscription->get_id(),
			'ownerId'     => $owner_id,
			'owner'       => $owner ? [
				'id'      => $owner_id,
				'name'    => self::person_name( $owner ),
				'email'   => $owner->user_email,
				// The owner's name links to the person, not to the subscription —
				// see the group list's `editUrl` for the subscription itself.
				'editUrl' => (string) get_edit_user_link( $owner_id ),
			] : null,
			// The group's own name: its custom name when set, else the product name,
			// else the group label.
			'plan'        => (string) $settings['name'],
			// The product alone, which `plan` hides once the group is renamed.
			'product'     => $this->individual_plan_name( $subscription ),
			'status'      => self::map_subscription_status( $subscription->get_status() ),
			// The configured limit is owner-inclusive (0 = unlimited); the member
			// count is likewise owner-inclusive, so "members / seatLimit" reads true.
			'seatLimit'   => (int) $settings['limit'],
			'members'     => Group_Subscription::get_member_count( $subscription ),
			'createdAt'   => $created_at,
			// The WooCommerce subscription edit screen (HPOS-safe), linked from the
			// group's "View subscription" drawer.
			'editUrl'     => $this->subscription_edit_url( $subscription ),
			// Always null: nothing on the site records a seat-increase request yet,
			// so there is nothing to report. The field stays in the response because
			// the group list already renders a badge from it, and it will populate
			// as soon as such requests are stored.
			'seatRequest' => null,
		];
	}

	/**
	 * The admin edit-screen URL for a subscription (HPOS-safe).
	 *
	 * Every subscription the wizard surfaces — a group, a group membership, or an
	 * individual plan — carries this so a plan name always links to that plan,
	 * while a person's name always links to that person.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return string The edit URL, or '' when it can't be resolved.
	 */
	private function subscription_edit_url( $subscription ) {
		return method_exists( $subscription, 'get_edit_order_url' ) ? (string) $subscription->get_edit_order_url() : '';
	}

	/**
	 * GET one group subscription, hydrated for the in-wizard group detail screen.
	 *
	 * The payload is the collection endpoint's group shape (so both screens read
	 * one contract) plus the detail-only parts a list has no room for: the people
	 * with their roles, the outstanding invitations, the shareable link's state,
	 * the committed-seat floor, and the billing shape the "View subscription"
	 * drawer renders.
	 *
	 * Related objects are embedded rather than returned as IDs for the client to
	 * resolve: the collection endpoint already embeds a full `owner` object, and
	 * ids-only would force the screen into an N+1 (nothing in the collection
	 * carries a member's join date or the group's billing).
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function api_get_group( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$this->reset_request_caches();

		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( (int) $request->get_param( 'id' ) ) : false;
		$settings     = $subscription && class_exists( '\Newspack\Group_Subscription_Settings' )
			? Group_Subscription_Settings::get_subscription_settings( $subscription )
			: [];
		// A subscription that isn't group-enabled is not a group, and a trashed one is
		// off the Teams tab. 404 rather than a half-populated payload the detail
		// screen would render as an empty group.
		if ( ! $subscription || empty( $settings['enabled'] ) || ! self::is_listed( $subscription ) ) {
			return new \WP_Error(
				'newspack_subscribers_group_not_found',
				sprintf(
					/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
					__( 'That %s could not be found.', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'singular' )
				),
				[ 'status' => 404 ]
			);
		}

		return rest_ensure_response(
			array_merge(
				$this->prepare_group( $subscription, $settings ),
				[
					'memberList'         => $this->prepare_group_members( $subscription ),
					'invites'            => $this->prepare_group_invites( $subscription ),
					'inviteLink'         => $this->prepare_group_invite_link( $subscription ),
					// The floor the seat limit can't be set below. Resolved server-side
					// by the same helper the write endpoint validates against, so the
					// form and the rule that rejects it can't disagree.
					'seatsReserved'      => Group_Subscription_API::reserved_seats( $subscription ),
					'billing'            => $this->subscription_billing( $subscription ),
					// Whether this caller may use the screen's write buttons. Reading the
					// screen needs `manage_options` or `manage_woocommerce` ($capability);
					// every write on it goes to the group-subscription API, which admits
					// an admin on `manage_woocommerce` alone -- permission_callback(),
					// role_permission_callback() and admin_permission_callback() all
					// reduce to that capability for someone who is not a manager of the
					// group. An administrator who lacks it, as on a site where
					// WooCommerce's roles were never installed, can read the screen and
					// without this would see buttons that fail with a 403 on click.
					'canManage'          => current_user_can( 'manage_woocommerce' ),
					// The owner holds billing, so a group renewing from their payment
					// method can't change hands here (Group_Subscription::change_owner()).
					'ownerChangeable'    => ! Group_Subscription::renews_automatically( $subscription ),
					// Whether a change of owner keeps the current owner in the group as a
					// member. An owner who can't be a member (staff) leaves it instead.
					'ownerStaysAsMember' => (bool) $subscription->get_user_id() && Group_Subscription::is_eligible_member( (int) $subscription->get_user_id() ),
				]
			)
		);
	}

	/**
	 * The group's people, ordered owner → managers → members.
	 *
	 * The ordering is resolved here rather than client-side so the table's default
	 * sort and the role model have one authority. The owner sorts first because
	 * ownership implies management; promoted managers follow; plain members last.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 *
	 * @return array<int,array> The ordered member entries.
	 */
	private function prepare_group_members( $subscription ): array {
		$owner_id = (int) $subscription->get_user_id();
		$managers = array_map( 'intval', Group_Subscription::get_managers( $subscription ) );

		$entries = [];
		foreach ( Group_Subscription::get_all_members( $subscription ) as $user_id ) {
			$user_id = (int) $user_id;
			$user    = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}
			if ( $user_id === $owner_id ) {
				$role = 'owner';
			} elseif ( in_array( $user_id, $managers, true ) ) {
				$role = 'manager';
			} else {
				$role = 'member';
			}
			$joined_at = Group_Subscription::get_member_joined_at( $user_id, $subscription );
			$entries[] = [
				'id'       => $user_id,
				'name'     => self::person_name( $user ),
				'email'    => $user->user_email,
				'role'     => $role,
				// The owner holds no membership record, so they have no join date.
				'joinedAt' => $this->local_date( $joined_at ),
				// A person's name links to the person, matching the lists.
				'editUrl'  => (string) get_edit_user_link( $user_id ),
			];
		}

		$rank_of = [
			'owner'   => 0,
			'manager' => 1,
			'member'  => 2,
		];
		// PHP 8's sort is stable, so people of the same role keep the order the
		// membership query returned them in.
		usort(
			$entries,
			function ( $a, $b ) use ( $rank_of ) {
				return $rank_of[ $a['role'] ] <=> $rank_of[ $b['role'] ];
			}
		);
		return $entries;
	}

	/**
	 * The group's outstanding email invitations.
	 *
	 * Expired invitations are included, flagged rather than dropped: an admin needs
	 * to see a lapsed invite in order to resend or cancel it. The shareable link is
	 * never an invitation row — it is a single persistent entry, reported separately
	 * by prepare_group_invite_link().
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 *
	 * @return array<int,array> The invitation entries.
	 */
	private function prepare_group_invites( $subscription ): array {
		$expiration_window = Group_Subscription_Invite::get_expiration_time();
		$invites           = [];
		foreach ( Group_Subscription_Invite::get_invites( $subscription ) as $invite ) {
			$email      = (string) ( $invite['email'] ?? '' );
			$expiration = isset( $invite['expiration'] ) ? (int) $invite['expiration'] : 0;
			$invites[]  = [
				// The invitation's own key is deliberately NOT emitted: with the email
				// (in this same row) it is exactly the pair Group_Subscription_Invite::
				// get_invite_url() builds a working accept URL from, and is_valid_invite()
				// checks nothing else — so leaking it here would let anyone who captured
				// this admin response consume the invitation without inbox access. The
				// client keys resend/cancel by email, so the row is identified by email,
				// which is unique per group (generate_invite() replaces any prior invite
				// for the same address).
				'id'        => $email,
				'email'     => $email,
				'status'    => $expiration && $expiration >= time() ? 'pending' : 'expired',
				// Only the expiry is stored, and it is always exactly one window
				// after the invitation was sent, so the sent date is derived rather
				// than persisted twice and left to drift.
				'sentAt'    => $expiration ? $this->local_date( $expiration - $expiration_window ) : null,
				'expiresAt' => $this->local_date( $expiration ),
			];
		}
		return $invites;
	}

	/**
	 * The state of the group's shareable invite link.
	 *
	 * A group has one link, held by the subscription rather than by whoever minted
	 * it, so this reports the same link the mint and delete buttons act on and the
	 * same one the owner sees in My Account. Nothing about the caller changes what
	 * is read: a caller who may not write still sees the link the group has, and
	 * `canManage` is what tells the client to disable the buttons.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 *
	 * @return array{active:bool,url:string}
	 */
	private function prepare_group_invite_link( $subscription ): array {
		$entry = Group_Subscription_Invite::get_link_invite( $subscription );
		if ( ! $entry || empty( $entry['key'] ) ) {
			return [
				'active' => false,
				'url'    => '',
			];
		}
		return [
			'active' => true,
			'url'    => Group_Subscription_Invite::get_link_invite_url( $subscription->get_id(), $entry['key'] ),
		];
	}

	/**
	 * GET a paginated page of subscribers (reader-role users), hydrated for the
	 * admin subscriber list.
	 *
	 * The list is server-paginated: filtering, sorting and paging all run against
	 * the database rather than a client-side array. Returns the
	 * `{ items, total, pages }` envelope the wizard's data hooks expect.
	 *
	 * Subscription-status and plan filters can't be expressed as user-table
	 * columns, so they run inverted: an HPOS-safe subscription query resolves the
	 * matching holder IDs, which are then intersected into the user query's
	 * `include` set. See resolve_filter_include(). The Donor filter's "Not a donor"
	 * option instead removes readers; see resolve_donor_exclude().
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function api_get_subscribers( $request ) {
		$this->reset_request_caches();
		$per_page = (int) $request->get_param( 'per_page' );
		$page     = (int) $request->get_param( 'page' );
		$search   = trim( (string) $request->get_param( 'search' ) );

		$sort_by_name = 'name' === $request->get_param( 'orderby' );

		$query_args = [
			'role__in'    => Reader_Activation::get_reader_roles(),
			'number'      => $per_page,
			'paged'       => $page,
			'orderby'     => $sort_by_name ? 'display_name' : 'registered',
			'order'       => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC',
			'count_total' => true,
			'fields'      => 'all',
		];

		if ( '' !== $search ) {
			$query_args['search']         = '*' . $search . '*';
			$query_args['search_columns'] = [ 'user_login', 'user_email', 'display_name' ];
		}

		// Invert subscription-status / plan filters into an `include` set. Tri-state:
		// null = no filter applied; [] = filter active but matched nobody (short-circuit
		// to an empty page); a populated list = restrict the query to those users.
		$include = $this->resolve_filter_include( $request );
		// WP_User_Query ignores `exclude` once `include` is set, so with other
		// filters active the donors "Not a donor" leaves out are taken off their
		// set here instead.
		$exclude = $this->resolve_donor_exclude( $request );
		if ( is_array( $include ) ) {
			$include = array_values( array_diff( $include, $exclude ) );
			if ( empty( $include ) ) {
				return rest_ensure_response(
					[
						'items' => [],
						'total' => 0,
						'pages' => 0,
					]
				);
			}
			$query_args['include'] = $include;
		} elseif ( ! empty( $exclude ) ) {
			$query_args['exclude'] = array_slice( $exclude, 0, self::FILTER_INCLUDE_CAP ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- User IDs, at most FILTER_INCLUDE_CAP across the unticked donor kinds together; see resolve_donor_exclude().
		}

		// WP_User_Query sorts on a column only, so the name sort is swapped for the
		// name each row shows (person_name()), with the ID keeping ties stable across
		// pages. The query var limits the swap to this query, not to any user query
		// another plugin runs while it is being built.
		$order_by_shown_name = static function ( \WP_User_Query $query ): void {
			if ( empty( $query->query_vars['newspack_order_by_shown_name'] ) ) {
				return;
			}
			global $wpdb;
			$order                = 'ASC' === $query->query_vars['order'] ? 'ASC' : 'DESC';
			$query->query_orderby = 'ORDER BY ' . Subscribers_Index::PERSON_NAME_SQL . " {$order}, {$wpdb->users}.ID {$order}"; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- Names the table WP_User_Query already reads.
		};
		if ( $sort_by_name ) {
			$query_args['newspack_order_by_shown_name'] = true;
			add_action( 'pre_user_query', $order_by_shown_name );
		}
		$user_query = new \WP_User_Query( $query_args );
		remove_action( 'pre_user_query', $order_by_shown_name );
		$total      = (int) $user_query->get_total();
		$users      = $user_query->get_results();

		// Prime the whole page's user meta in one query, so the per-row reads
		// during hydration (tags, newsletter subscriptions, last-active) are cache
		// hits instead of a query each. WP_User_Query already does this for
		// `fields => all`, and cache_users() no-ops when the users are cached —
		// calling it here makes the batching a property of this endpoint rather
		// than of a WP_User_Query internal that could change under us.
		cache_users( wp_list_pluck( $users, 'ID' ) );

		$items = [];
		foreach ( $users as $user ) {
			$items[] = $this->prepare_subscriber( $user );
		}

		return rest_ensure_response(
			[
				'items' => $items,
				'total' => $total,
				'pages' => (int) ceil( $total / $per_page ),
			]
		);
	}

	/**
	 * GET one subscriber in full, hydrated for the admin person profile (L1).
	 *
	 * Where the collection read returns just enough to draw a row, this returns
	 * everything one person's profile shows: every subscription they hold —
	 * individual and group alike — each with the billing detail its card renders.
	 *
	 * RESPONSE SHAPE (NPPD-1753 §3.3) — a group arrives as a WHOLE OBJECT, not an
	 * ID the client resolves. A group card needs the group's name, status, seat
	 * usage, owner identity, billing rate and this reader's role and joined date;
	 * with IDs the screen would have to issue a request per group just to draw a
	 * card it already knows it needs. The embedded object is prepare_group()'s
	 * output — the same shape the /groups collection returns — plus billing,
	 * `role` and `joinedAt`, so the group-detail read can hand back the same
	 * object and both screens can share one card component.
	 *
	 * Any user who belongs to the current site resolves, not only reader-role
	 * ones: a group owner or manager is often an editor or shop manager, and their
	 * profile must still be reachable from the group they own. The lookup is bound
	 * to the current site (is_user_member_of_blog) so that on multisite this can
	 * only read users an admin already administers here, matching the reach of the
	 * native user-edit screen this stands in for — not every user on the network.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function api_get_subscriber( $request ) {
		$this->reset_request_caches();

		$user_id = (int) $request->get_param( 'id' );
		$user    = get_userdata( $user_id );
		// A missing user, or (on multisite) one who is not a member of this site,
		// is a 404 distinguished from an empty profile so the screen can say "no
		// such subscriber" rather than render a blank person.
		if ( ! $user || ! is_user_member_of_blog( $user_id, get_current_blog_id() ) ) {
			return new \WP_Error(
				'newspack_subscriber_not_found',
				__( 'Subscriber not found.', 'newspack-plugin' ),
				[ 'status' => 404 ]
			);
		}

		return rest_ensure_response( $this->prepare_subscriber( $user, true ) );
	}

	/**
	 * POST one on-hold subscription back to active (NPPD-1753 on-hold recovery).
	 *
	 * Two modes, chosen by the admin in the reactivate flow:
	 *
	 * - `free`: no payment. WCS's own on-hold → active transition recalculates
	 *   the next payment date when the stored one is in the past, so billing
	 *   resumes on the regular schedule without charging anything now.
	 * - `charge`: process a renewal against the saved payment method — see
	 *   process_renewal_charge() for how the charge is dispatched and how its
	 *   outcome is decided.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function api_reactivate_subscription( $request ) {
		$this->reset_request_caches();

		$subscription = $this->resolve_on_hold_subscription( (int) $request->get_param( 'id' ) );
		if ( \is_wp_error( $subscription ) ) {
			return $subscription;
		}

		$admin_login = wp_get_current_user()->user_login;

		if ( 'charge' === $request->get_param( 'mode' ) ) {
			return $this->process_renewal_charge( $subscription, $admin_login );
		}

		// Real WCS throws when the transition is not allowed — e.g. the
		// subscription's product no longer exists. That is a business-rule
		// refusal, not a server fault: surface it as a conflict, with the
		// likely causes named, since WCS's own message names none. One known
		// divergence: WCS lets an admin override the unavailable-product
		// refusal only inside wp-admin (`is_admin()`), which a REST request is
		// not — so the native subscription screen may still allow what this
		// endpoint refuses; the message points there.
		try {
			$subscription->update_status( 'active' );
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'newspack_subscribers_reactivate_failed',
				sprintf(
					/* translators: %s: the refusal reported by WooCommerce. */
					__( '%s The subscription\'s product may no longer be purchasable, or its term may have ended. Reactivating from the WooCommerce subscription screen may still be possible.', 'newspack-plugin' ),
					$e->getMessage()
				),
				[ 'status' => 409 ]
			);
		}

		// After the transition, so a refused reactivation never leaves a note
		// claiming one happened — the note is the audit trail.
		/* translators: %s: the acting admin's login. */
		$subscription->add_order_note( sprintf( __( 'Reactivated without payment by %s from the Subscribers admin.', 'newspack-plugin' ), $admin_login ) );

		return rest_ensure_response( $this->reactivation_payload( $subscription ) );
	}

	/**
	 * Charge a renewal for an on-hold subscription against its saved payment
	 * method, and decide the outcome honestly.
	 *
	 * Dispatch: the gateway leg of WCS's renewal chain
	 * (WC_Subscriptions_Payment_Gateways::gateway_scheduled_subscription_payment),
	 * called directly rather than via the `woocommerce_scheduled_subscription_payment`
	 * action. The umbrella action is how WCS's retry system recognises a
	 * *scheduled* attempt (WCS_Retry_Manager checks `doing_action()` on it), so
	 * firing it here would enroll every admin click in the automatic retry
	 * ladder — whose final rule on Newspack sites expires the subscription. The
	 * direct call charges the same order through the same gateway hook without
	 * impersonating the billing schedule.
	 *
	 * Outcome: a gateway charge is not always synchronous — Stripe can leave the
	 * money in flight, either awaiting asynchronous capture or manual review, or
	 * awaiting the customer's SCA authentication. So the outcome is read from
	 * state, three ways: the subscription reactivated (success); the renewal
	 * order settled, or still carries a transaction id, while the subscription
	 * is not active yet (payment in flight — reported as pending, NOT as a
	 * failure, so nobody retries a live charge); otherwise a failure.
	 *
	 * One in-flight state is deliberately not detected: a mandated debit the
	 * gateway has scheduled for later leaves the order pending with nothing
	 * recorded on it, so it is indistinguishable from an ordinary decline and
	 * reports as one. The refusal copy names that possibility rather than
	 * pretending to rule it out.
	 *
	 * Concurrency: a short-lived per-subscription transient lock guards the
	 * dispatch. It is best-effort — the check-then-set is not atomic and the
	 * TTL bounds a stuck request rather than the charge — but it closes the
	 * re-click and two-admins window from a full gateway round-trip to
	 * milliseconds, and neither WCS nor the gateways deduplicate renewal
	 * attempts on their own.
	 *
	 * @param \WC_Subscription $subscription The on-hold subscription.
	 * @param string           $admin_login  The acting admin's login, for the audit note.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function process_renewal_charge( $subscription, $admin_login ) {
		if ( ! $this->can_charge( $subscription ) ) {
			return new \WP_Error(
				'newspack_subscribers_cannot_charge',
				__( 'This subscription has no payment method on file that can be charged. Send a payment link instead.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}

		$lock_key = $this->charge_lock_key( $subscription->get_id() );
		if ( false !== get_transient( $lock_key ) ) {
			return new \WP_Error(
				'newspack_subscribers_charge_in_progress',
				__( 'A charge for this subscription is already being processed. Refresh the profile to see the outcome.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );

		try {
			$renewal_order = $this->latest_or_new_renewal_order( $subscription );
			if ( \is_wp_error( $renewal_order ) ) {
				return $renewal_order;
			}

			/* translators: %s: the acting admin's login. */
			$subscription->add_order_note( sprintf( __( 'Renewal payment initiated by %s from the Subscribers admin.', 'newspack-plugin' ), $admin_login ) );

			// The gateway leg of the renewal chain (see the method docblock for
			// why it is called directly). WCS throws when it cannot resolve the
			// subscription, and a gateway is free to throw out of its own hook;
			// letting either escape would return a fatal on a click that may
			// already have moved money, so the outcome read below runs either
			// way and reports what the state actually says.
			if ( class_exists( 'WC_Subscriptions_Payment_Gateways' ) ) {
				try {
					\WC_Subscriptions_Payment_Gateways::gateway_scheduled_subscription_payment( $subscription->get_id() );
				} catch ( \Throwable $e ) {
					$renewal_order->add_order_note(
						sprintf(
							/* translators: %s: the error the gateway or WooCommerce Subscriptions raised. */
							__( 'The renewal charge raised an error: %s', 'newspack-plugin' ),
							$e->getMessage()
						)
					);
				}
			} else {
				do_action( 'woocommerce_scheduled_subscription_payment', $subscription->get_id() );
			}

			$subscription  = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $subscription->get_id() ) : $subscription;
			$renewal_order = function_exists( 'wc_get_order' ) ? \wc_get_order( $renewal_order->get_id() ) : $renewal_order;

			if ( $subscription && 'active' === $subscription->get_status() ) {
				return rest_ensure_response( $this->reactivation_payload( $subscription ) );
			}

			// The subscription did not reactivate, but the charge is not dead
			// either. Two states say so, and saying "declined" for either is
			// what gets a live charge retried: the order stopped needing
			// payment (asynchronous capture, manual review, a webhook-confirmed
			// gateway), or it still needs payment while carrying a transaction
			// id — the gateway took the attempt and is waiting on the customer,
			// which is where Stripe leaves an SCA charge pending authentication.
			if ( $subscription && $renewal_order
				&& ( ! $renewal_order->needs_payment() || '' !== (string) $renewal_order->get_transaction_id() ) ) {
				return rest_ensure_response(
					array_merge(
						$this->reactivation_payload( $subscription ),
						[ 'pendingConfirmation' => true ]
					)
				);
			}

			return new \WP_Error(
				'newspack_subscribers_charge_failed',
				__( 'The payment did not complete. The card may have been declined, or the charge may be waiting for the subscriber to authenticate it — check the renewal order\'s notes before retrying or sending a payment link.', 'newspack-plugin' ),
				[ 'status' => 402 ]
			);
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * POST a payment link to the subscription's customer.
	 *
	 * The link is the unpaid renewal order's checkout payment URL — the same
	 * order the failed renewal left behind, so paying it resumes the existing
	 * billing history rather than starting a parallel one. The customer gets it
	 * by email (WooCommerce's customer invoice email, which carries the pay
	 * link), and the URL is returned so the admin can hand it over directly.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function api_send_payment_link( $request ) {
		$this->reset_request_caches();

		$subscription = $this->resolve_on_hold_subscription( (int) $request->get_param( 'id' ) );
		if ( \is_wp_error( $subscription ) ) {
			return $subscription;
		}

		// While a charge is mid-flight the renewal order still needs payment,
		// so without this check the customer would be emailed a pay link for
		// the very order the gateway is charging — and paying it is a second
		// real payment. This route takes the same lock rather than only reading
		// it: latest_or_new_renewal_order() can CREATE an order, so two
		// overlapping link requests would otherwise leave the subscriber two
		// payable invoices for one period.
		$lock_key = $this->charge_lock_key( $subscription->get_id() );
		if ( false !== get_transient( $lock_key ) ) {
			return new \WP_Error(
				'newspack_subscribers_charge_in_progress',
				__( 'A charge for this subscription is being processed. Wait for it to finish before sending a payment link.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );

		try {
			$renewal_order = $this->latest_or_new_renewal_order( $subscription );
			if ( \is_wp_error( $renewal_order ) ) {
				return $renewal_order;
			}

			// `emailSent` is honest to what can be known here: the invoice email
			// no-ops without a recipient, so an order with no billing email means no
			// email went out — and the client falls back to showing the URL itself.
			$email_sent = false;
			if ( function_exists( 'WC' ) && \WC()->mailer() && '' !== (string) $renewal_order->get_billing_email() ) {
				// The same envelope WC core's own "Email invoice" order action uses,
				// so email-logging integrations see this send too.
				do_action( 'woocommerce_before_resend_order_emails', $renewal_order, 'customer_invoice' );
				\WC()->mailer()->customer_invoice( $renewal_order );
				do_action( 'woocommerce_after_resend_order_emails', $renewal_order, 'customer_invoice' );
				$email_sent = true;
				/* translators: %s: the acting admin's login. */
				$subscription->add_order_note( sprintf( __( 'Payment link emailed to the customer by %s from the Subscribers admin.', 'newspack-plugin' ), wp_get_current_user()->user_login ) );
			}

			return rest_ensure_response(
				[
					'paymentUrl' => $renewal_order->get_checkout_payment_url(),
					'emailSent'  => $email_sent,
				]
			);
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * The per-subscription lock both recovery routes hold.
	 *
	 * Shared so the charge route and the payment-link route cannot drift onto
	 * different keys: the link route's whole protection is that it observes the
	 * charge route's lock.
	 *
	 * @param int $subscription_id The subscription ID.
	 *
	 * @return string
	 */
	private function charge_lock_key( $subscription_id ) {
		return 'newspack_subscribers_charge_' . (int) $subscription_id;
	}

	/**
	 * Resolve an id to an individual on-hold subscription, or the error that
	 * explains why the write cannot proceed.
	 *
	 * A group-enabled subscription reports not-found: its money actions belong
	 * to the group surface, and this route not acknowledging it keeps the two
	 * surfaces from drifting into two ways of charging the same group.
	 *
	 * @param int $subscription_id The subscription ID.
	 *
	 * @return \WC_Subscription|\WP_Error
	 */
	private function resolve_on_hold_subscription( $subscription_id ) {
		$subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $subscription_id ) : false;
		$settings     = $subscription && class_exists( '\Newspack\Group_Subscription_Settings' )
			? Group_Subscription_Settings::get_subscription_settings( $subscription )
			: [];
		if ( ! $subscription || ! empty( $settings['enabled'] ) ) {
			return new \WP_Error(
				'newspack_subscribers_subscription_not_found',
				__( 'That subscription could not be found.', 'newspack-plugin' ),
				[ 'status' => 404 ]
			);
		}
		// On-hold only, and raw status rather than the mapped vocabulary: the
		// mapped "on-hold" bucket also absorbs unknown WCS statuses, which are
		// exactly the ones a recovery write should not touch blind.
		if ( 'on-hold' !== $subscription->get_status() ) {
			return new \WP_Error(
				'newspack_subscribers_not_on_hold',
				__( 'This subscription is not on hold, so it cannot be reactivated.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		return $subscription;
	}

	/**
	 * Whether a renewal charge could even be attempted: an automatic payment
	 * method is on file, its gateway is actually registered (a stored gateway id
	 * whose plugin was deactivated would fire a charge into a void), there is an
	 * amount to charge, and the gateway lets WCS trigger the charge (rather than
	 * scheduling payments itself, in which case an admin-triggered charge would
	 * double-bill).
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	private function can_charge( $subscription ) {
		return ! $subscription->is_manual()
			&& '' !== (string) $subscription->get_payment_method()
			&& (float) $subscription->get_total() > 0
			&& ! $subscription->payment_method_supports( 'gateway_scheduled_payments' )
			&& function_exists( 'wc_get_payment_gateway_by_order' )
			&& (bool) \wc_get_payment_gateway_by_order( $subscription );
	}

	/**
	 * The renewal order recovery acts on, creating one when the latest is settled.
	 *
	 * Selection matches the code that will actually charge:
	 * WC_Subscriptions_Payment_Gateways::gateway_scheduled_subscription_payment()
	 * acts on `get_last_order( 'all', 'renewal' )` — the newest renewal order,
	 * paid or not — and skips it when it no longer needs payment. Selecting any
	 * *other* order here (say, an older unpaid one behind a newer settled one)
	 * would name and email one order while the gateway charges, or skips,
	 * another. So: reuse the latest renewal order when it still needs payment —
	 * the common failed-renewal case — otherwise create a fresh one, which then
	 * IS the latest, keeping the named order and the charged order the same
	 * object.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return \WC_Order|\WP_Error
	 */
	private function latest_or_new_renewal_order( $subscription ) {
		$latest_renewal = $subscription->get_last_order( 'all', [ 'renewal' ] );

		// A transaction recorded on a renewal that has not settled means the
		// gateway accepted an attempt that is still in flight, and charging or
		// invoicing underneath it is how a subscriber gets billed twice. Two
		// shapes carry it, and they must be judged before the reuse branch
		// below, because one of them still needs payment: an order parked
		// on-hold (asynchronous capture, manual review), and an order left
		// needing payment while the gateway settles a charge it has already
		// named.
		//
		// The transaction id is the discriminator, so this only catches an
		// attempt the gateway got far enough to name. An attempt can be
		// genuinely unresolved and carry none: WC Stripe takes the id from the
		// charge object, and an off-session renewal refused with
		// `authentication_required` produces no charge at all, leaving the
		// order with only `_stripe_intent_id`. Nothing is billed twice there,
		// because WC Stripe reuses one PaymentIntent per order — but that
		// protection belongs to the gateway, not to this guard, and a gateway
		// that mints a fresh intent per attempt would not have it.
		//
		// Offline gateways (BACS, cheque) also park orders on-hold and record
		// no transaction, and an ordinary decline leaves a `failed` order with
		// none either — for both the remedy is another attempt, so neither may
		// dead-end here. Settled orders (completed, processing, cancelled,
		// refunded) never block: an admin-suspended subscription whose last
		// renewal succeeded still deserves a fresh charge.
		if ( is_object( $latest_renewal ) && '' !== (string) $latest_renewal->get_transaction_id()
			&& ( $latest_renewal->has_status( [ 'on-hold' ] ) || $latest_renewal->needs_payment() ) ) {
			return new \WP_Error(
				'newspack_subscribers_payment_unresolved',
				__( 'A payment for this subscription is still awaiting confirmation. Wait for it to resolve before charging again or sending a payment link.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}

		if ( is_object( $latest_renewal ) && $latest_renewal->needs_payment() ) {
			return $latest_renewal;
		}

		$renewal_order = function_exists( 'wcs_create_renewal_order' ) ? \wcs_create_renewal_order( $subscription ) : false;
		if ( ! $renewal_order || \is_wp_error( $renewal_order ) ) {
			return new \WP_Error(
				'newspack_subscribers_renewal_order_failed',
				__( 'A renewal order could not be created for this subscription.', 'newspack-plugin' ),
				[ 'status' => 500 ]
			);
		}
		if ( $subscription->is_manual() ) {
			// Parity with WCS's process_renewal() for manual subscriptions, so
			// integrations listening for manual renewal orders see this one too.
			do_action( 'woocommerce_generated_manual_renewal_order', $renewal_order->get_id(), $subscription );
			$renewal_order->add_order_note( __( 'Manual renewal order awaiting customer payment.', 'newspack-plugin' ) );
		} elseif ( function_exists( 'wc_get_payment_gateway_by_order' ) ) {
			// Carry the subscription's gateway onto the fresh order so the charge
			// path knows what to trigger — same as WCS's process_renewal().
			$gateway = \wc_get_payment_gateway_by_order( $subscription );
			if ( $gateway ) {
				$renewal_order->set_payment_method( $gateway );
				$renewal_order->save();
			}
		}
		return $renewal_order;
	}

	/**
	 * What the reactivate flow needs to confirm the outcome: the mapped status
	 * plus the next billing date WCS recalculated.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return array
	 */
	private function reactivation_payload( $subscription ) {
		return [
			'status'          => self::map_subscription_status( $subscription->get_status() ),
			'nextBillingDate' => $this->subscription_date( $subscription, 'next_payment' ),
		];
	}

	/**
	 * Clear the per-request memoized caches at the start of each endpoint.
	 *
	 * Every callback resolves group data fresh; the memos exist only to avoid
	 * re-resolving within a single request, so each entry point starts clean.
	 */
	private function reset_request_caches() {
		Subscribers_Index::reset();
		$this->raw_status_ids_cache            = [];
		$this->network_index_cache             = null;
		$this->newsletter_list_titles_cache    = null;
		$this->newsletter_list_titles_resolved = false;
		$this->donor_holders_cache             = null;
		$this->donor_flag_ids_cache            = [];
	}

	/**
	 * Shape a reader user for the admin subscriber list.
	 *
	 * Cost note: every lookup here is per row. wcs_get_users_subscriptions() and
	 * last_payment_date()'s wc_get_orders() cost a WooCommerce query each, plus one
	 * order lookup per gift a reader holds. get_group_memberships() adds, per group
	 * the reader is in, a subscription load, its settings, and a manager query. The
	 * two WooCommerce lookups are
	 * "newest/owned rows for one subscriber" lookups that WooCommerce can't answer
	 * per-subscriber in a single batched query: batching last_payment_date() over
	 * the page's subscriber IDs would need either an unbounded `limit => -1` (worse
	 * peak memory than the bounded per-row queries) or a truncated scan that
	 * silently blanks the last payment of a reader whose most recent order falls
	 * outside it. The bounded per-row shape is the correct trade-off here, and
	 * matches the existing convention elsewhere in the plugin
	 * (Sync\Contact_Metadata\Engagement::get_latest_order).
	 *
	 * A One-time donor's row adds one more bounded order query: the IDs of the
	 * reader's newest Subscribers_Donors::ORDER_SCAN_LIMIT completed orders. It
	 * then loads those orders one at a time, newest first, reading each one's line
	 * items, and stops at the first donation, so a reader whose latest order is the
	 * gift costs one load. A reader whose window holds no donation costs
	 * ORDER_SCAN_LIMIT loads. Every other row adds none, Recurring and Former
	 * donors included.
	 *
	 * @param \WP_User $user     The reader user.
	 * @param bool     $detailed Whether to hydrate the per-subscription billing
	 *                           detail the person profile renders. Off for the
	 *                           list, whose rows never show it and would pay for
	 *                           it on every row of every page.
	 *
	 * @return array
	 */
	private function prepare_subscriber( $user, $detailed = false ) {
		$user_id = (int) $user->ID;
		// Resolve the user's own subscriptions once and reuse them, so hydration
		// doesn't fetch the same list twice per row.
		$owned_subscriptions = array_filter(
			function_exists( 'wcs_get_users_subscriptions' ) ? \wcs_get_users_subscriptions( $user_id ) : [],
			[ __CLASS__, 'is_listed' ]
		);
		// Subscriptions managed on other network sites follow the local ones, so the
		// status badge, the Subscription column and the profile cards all see them
		// through the one array.
		$subscriptions = array_merge(
			$this->get_individual_subscriptions( $user_id, $owned_subscriptions, $detailed ),
			$this->get_network_subscriptions( $user_id )
		);
		$groups        = $this->get_group_memberships( $user_id, $detailed, $owned_subscriptions );

		// user_registered is stored in GMT, so anchor the parse to UTC before it is
		// localized. It can also be a zero date ('0000-00-00 …'), which is truthy but
		// unparseable; guard on the parsed timestamp so it degrades to null, not 1970.
		$registered = $user->user_registered ? strtotime( $user->user_registered . ' UTC' ) : false;

		$subscriber = [
			'id'             => $user_id,
			'name'           => self::person_name( $user ),
			'email'          => $user->user_email,
			// The native user-edit screen (self edits resolve to profile.php). The
			// in-wizard profile does not yet cover editing the WordPress user, so the
			// profile keeps this as a header action rather than stranding the admin.
			'editUrl'        => get_edit_user_link( $user_id ),
			'status'         => $this->reduced_status( $subscriptions, $groups ),
			'memberSince'    => $this->local_date( $registered ),
			'lastPayment'    => $this->last_payment_date( $user_id, $owned_subscriptions ),
			'lastSeen'       => $this->last_seen_date( $user_id ),
			'subscriptions'  => $subscriptions,
			'groups'         => $groups,
			'tags'           => $this->reader_tags( $user_id ),
			'newsletters'    => $this->reader_newsletters( $user_id ),
			// The saved-card list is profile-only: a list row never renders it, and
			// resolving tokens per row would cost a query on every row of every page.
			'paymentMethods' => $detailed ? Subscribers_Payments::payment_methods_for_user( $user_id ) : [],
		];

		// Off WooCommerce the key is absent, not empty, so a site that can't tell
		// donors apart never shows a half-answer.
		if ( Subscribers_Donors::is_enabled() ) {
			// The rules read the raw status of each donation subscription the reader
			// holds: an entry carries only the mapped one, which files a `switched`
			// subscription under on hold. So each donation entry is matched back to the
			// subscription it came from by ID. Network entries are never marked as
			// donations, so they don't count.
			$raw_statuses = [];
			foreach ( $owned_subscriptions as $subscription ) {
				if ( $subscription instanceof \WC_Subscription ) {
					$raw_statuses[ (int) $subscription->get_id() ] = $subscription->get_status();
				}
			}
			$donation_statuses = [];
			foreach ( $subscriptions as $entry ) {
				if ( ! empty( $entry['isDonation'] ) && isset( $raw_statuses[ $entry['id'] ] ) ) {
					$donation_statuses[] = $raw_statuses[ $entry['id'] ];
				}
			}

			$donor_kind = Subscribers_Donors::kind( $user_id, $donation_statuses );

			// Only a One-time donor has a single gift worth linking. The other kinds
			// already show their donation subscription, and an order lookup for them
			// would add a query to each of their rows.
			$last_donation = null;
			$latest_order  = Subscribers_Donors::KIND_ONE_TIME === $donor_kind ? Subscribers_Donors::latest_donation_order( $user_id ) : null;
			if ( $latest_order ) {
				$paid          = $latest_order->get_date_paid();
				$last_donation = [
					'date'    => $this->local_date( $paid ? $paid->getTimestamp() : null ),
					'editUrl' => $latest_order->get_edit_order_url(),
				];
			}

			$subscriber['donor'] = [
				'kind'         => $donor_kind,
				'lastDonation' => $last_donation,
			];
		}

		if ( $detailed ) {
			// Profile-only, like the payment methods: the list never shows donations,
			// and scanning a reader's orders on every row would cost a query per row.
			$donations                    = $this->one_time_donations( $user_id, $owned_subscriptions );
			$subscriber['donations']     = $donations['items'];
			$subscriber['donationsMore'] = $donations['more'];

			/**
			 * The Newspack Network site a reader first signed up on, when it isn't
			 * this one. Only the profile shows it, so it is asked for on detailed reads
			 * only, and the key is added only when a site is named: a site without the
			 * network plugin never sees it.
			 *
			 * @param array|null $origin  The site, with a `name` and a `url`, or null.
			 * @param int        $user_id The reader's user ID.
			 */
			$origin      = apply_filters( 'newspack_subscribers_network_reader_origin', null, $user_id );
			$origin_name = is_array( $origin ) && isset( $origin['name'] ) && is_scalar( $origin['name'] ) ? trim( (string) $origin['name'] ) : '';
			if ( '' !== $origin_name ) {
				$subscriber['signedUpOn'] = [
					'name' => $origin_name,
					'url'  => isset( $origin['url'] ) && is_string( $origin['url'] ) ? esc_url_raw( $origin['url'] ) : '',
				];
			}
		}

		return $subscriber;
	}

	/**
	 * A reader's own (non-group) subscriptions, shaped as { id, plan, status, editUrl }.
	 *
	 * The wcs_get_users_subscriptions() list is filtered to also surface subs the
	 * user is only a member of; those are excluded here (they belong to
	 * get_group_memberships()) by keeping only subs the user actually holds and
	 * that are not group-enabled. A gift is held by its recipient, not the
	 * purchaser who paid for it.
	 *
	 * @param int                $user_id             The reader user ID.
	 * @param \WC_Subscription[] $owned_subscriptions The user's subscriptions, already fetched by the caller.
	 * @param bool               $detailed            Whether to add the billing detail (see subscription_billing()).
	 *
	 * @return array<int,array>
	 */
	private function get_individual_subscriptions( $user_id, $owned_subscriptions, $detailed = false ) {
		$out = [];
		foreach ( $owned_subscriptions as $subscription ) {
			if ( ! $subscription instanceof \WC_Subscription || WooCommerce_Subscriptions_Gifting::get_holder_id( $subscription ) !== $user_id ) {
				continue;
			}
			$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
			if ( ! empty( $settings['enabled'] ) ) {
				continue; // Group subscriptions are surfaced via get_group_memberships().
			}
			$entry = [
				'id'              => (int) $subscription->get_id(),
				'plan'            => $this->individual_plan_name( $subscription ),
				'status'          => self::map_subscription_status( $subscription->get_status() ),
				'editUrl'         => $this->subscription_edit_url( $subscription ),
				'isComplimentary' => Complimentary_Access::is_complimentary_order( $subscription ),
				// Lets the donor badge and the client tell a donation apart from a plan.
				'isDonation'      => Donations::is_donation_order( $subscription ),
			];
			$out[] = $detailed
				? array_merge(
					$entry,
					$this->subscription_billing( $subscription ),
					Subscribers_Payments::subscription_payment_fields( $subscription ),
					[
						// Whether a renewal charge could even be attempted, so
						// the reactivate flow can hide "Charge now" when there
						// is nothing on file to charge.
						'canCharge'     => $this->can_charge( $subscription ),
						// Whether the reactivate action applies at all. Gated on
						// the RAW status, matching the write endpoint's rule: the
						// mapped "on-hold" bucket also absorbs unknown WCS
						// statuses, and offering an action the server will refuse
						// with a 409 is worse than not offering it.
						'canReactivate' => 'on-hold' === $subscription->get_status(),
						// Who bought this subscription for the reader, when they
						// were given it rather than paying for it themselves.
						'giftedBy'      => $this->gifted_by( $subscription, $user_id ),
						// A gift's orders are the purchaser's, so only the reader who
						// pays for the subscription gets its latest order.
						'lastOrder'     => (int) $subscription->get_customer_id() === $user_id ? $this->latest_order( $subscription ) : null,
						// Where the payment link goes. For a gift this is the
						// purchaser's billing email, not the reader's, so the
						// reactivate confirmation can name who gets the email.
						'billingEmail'  => (string) $subscription->get_billing_email(),
					]
				)
				: $entry;
		}
		return $out;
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
	 * A reader's subscriptions that other network sites manage, shaped like the
	 * local ones plus the site they are managed on.
	 *
	 * The records come from the `newspack_subscribers_network_subscriptions` filter,
	 * which the network plugin answers when it is active. This class knows nothing
	 * about the network beyond that record shape. Anything that does not fit the
	 * shape is dropped rather than shown half-formed.
	 *
	 * Only network items carry `managedOn`; the client tells the two apart by its
	 * presence, because a subscription ID is unique within a site, not across the
	 * network.
	 *
	 * @param int $user_id The reader user ID.
	 *
	 * @return array<int,array>
	 */
	private function get_network_subscriptions( $user_id ) {
		/**
		 * Subscriptions this reader holds on other sites of the Newspack Network.
		 *
		 * @param array[] $records Records so far. Each is an array with an integer `id`,
		 *                         `site_url`, `site_name`, the raw WooCommerce Subscriptions
		 *                         `status`, `plan` and `edit_url`, and optionally `billing`:
		 *                         `start_date`, `next_payment_date`, `last_paid_date` and
		 *                         `end_date` as GMT 'Y-m-d H:i:s' strings, plus `total`,
		 *                         `currency`, `billing_period` and `billing_interval`.
		 * @param int     $user_id The reader's user ID.
		 */
		$records = apply_filters( 'newspack_subscribers_network_subscriptions', [], $user_id );
		if ( ! is_array( $records ) ) {
			return [];
		}

		$out = [];
		foreach ( $records as $record ) {
			$network = self::normalize_network_record( $record );
			if ( null === $network ) {
				continue;
			}

			$out[] = [
				'id'              => $network['id'],
				'plan'            => $network['plan_label'],
				'planName'        => $network['plan_name'],
				'status'          => self::map_subscription_status( $network['status'] ),
				'editUrl'         => esc_url_raw( $network['edit_url'] ),
				'isComplimentary' => false,
				// Network records carry no product data, so only this site's donation subscriptions count.
				'isDonation'      => false,
				'managedOn'       => [
					'name' => $network['site_name'],
					'url'  => esc_url_raw( $network['site_url'] ),
				],
			] + $this->network_billing( $record['billing'] ?? [] );
		}
		return $out;
	}

	/**
	 * A network subscription's billing in the shape subscription_billing() gives a
	 * local one, so its card shows the same rows.
	 *
	 * The dates arrive in GMT and are localized like every other date here. Anything
	 * missing reads as empty: subscriptions the network recorded before it kept
	 * billing details have none until they next change or are backfilled.
	 *
	 * @param mixed $billing The record's `billing`.
	 *
	 * @return array
	 */
	private function network_billing( $billing ): array {
		$billing = is_array( $billing ) ? $billing : [];
		$date    = function ( string $key ) use ( $billing ) {
			$value     = isset( $billing[ $key ] ) && is_string( $billing[ $key ] ) ? trim( $billing[ $key ] ) : '';
			$timestamp = '' !== $value ? strtotime( $value . ' UTC' ) : false;
			return $this->local_date( $timestamp );
		};
		$total = $billing['total'] ?? null;

		return [
			'amount'          => is_numeric( $total ) ? (float) $total : null,
			'currency'        => isset( $billing['currency'] ) && is_string( $billing['currency'] ) ? $billing['currency'] : '',
			'billingPeriod'   => isset( $billing['billing_period'] ) && is_string( $billing['billing_period'] ) ? $billing['billing_period'] : '',
			'billingInterval' => isset( $billing['billing_interval'] ) && is_numeric( $billing['billing_interval'] ) ? (int) $billing['billing_interval'] : 0,
			'startDate'       => $date( 'start_date' ),
			'nextBillingDate' => $date( 'next_payment_date' ),
			'endDate'         => $date( 'end_date' ),
			// The last order paid, as on a local card. `last_payment_date` is the last
			// order created, which a failed renewal also sets.
			'lastPayment'     => $date( 'last_paid_date' ),
		];
	}

	/**
	 * Check one record of a subscription managed on another network site, and settle
	 * the label it goes by.
	 *
	 * The list row (get_network_subscriptions()) and the filter index
	 * (network_subscription_index()) both read records through this, so they can't
	 * disagree about whether a record counts or what its plan is called. That is what
	 * lets a plan label on a row filter back to the reader who holds it.
	 *
	 * A record needs a positive numeric `id`, a `site_name` with something in it once
	 * trimmed, and a non-empty string `status` outside UNLISTED_STATUSES. A missing
	 * `plan` reads as empty.
	 *
	 * @param mixed $record One record from the network filters.
	 *
	 * @return array{id:int,status:string,plan_name:string,plan_label:string,site_name:string,site_url:string,edit_url:string}|null
	 *         The record with its raw `status`, or null when it does not fit the shape.
	 */
	private static function normalize_network_record( $record ): ?array {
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
		if ( ! is_string( $status ) || '' === $status || in_array( $status, self::UNLISTED_STATUSES, true ) ) {
			return null;
		}
		$plan      = isset( $record['plan'] ) && is_string( $record['plan'] ) ? $record['plan'] : '';
		$plan_name = self::network_plan_name( $plan, (int) $id );

		return [
			'id'         => (int) $id,
			'status'     => $status,
			'plan_name'  => $plan_name,
			'plan_label' => self::network_plan_label( $plan_name, $site_name ),
			'site_name'  => $site_name,
			'site_url'   => isset( $record['site_url'] ) && is_string( $record['site_url'] ) ? $record['site_url'] : '',
			'edit_url'   => isset( $record['edit_url'] ) && is_string( $record['edit_url'] ) ? $record['edit_url'] : '',
		];
	}

	/**
	 * The purchaser of a subscription the reader received as a gift.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param int              $user_id      The reader whose profile lists it.
	 *
	 * @return array|null { id, name, editUrl }, or null when the reader bought it
	 *                    themselves or the purchaser's account no longer exists.
	 */
	private function gifted_by( $subscription, $user_id ): ?array {
		if ( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) !== $user_id ) {
			return null;
		}
		$purchaser_id = (int) $subscription->get_customer_id();
		$purchaser    = $purchaser_id ? \get_userdata( $purchaser_id ) : false;
		if ( ! $purchaser ) {
			return null;
		}
		return [
			'id'      => $purchaser_id,
			'name'    => self::person_name( $purchaser ),
			'editUrl' => (string) \get_edit_user_link( $purchaser_id ),
		];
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
	 * Read once per request: the memo is cleared with the other request caches.
	 *
	 * @return array<int,array{user_id:int,plan_label:string,site_name:string,status:string}>
	 */
	private function network_subscription_index(): array {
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
		$rows = apply_filters( 'newspack_subscribers_network_subscription_index', [], self::FILTER_INCLUDE_CAP );

		$index = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$network = self::normalize_network_record( $row );
			$user_id = is_array( $row ) ? ( $row['user_id'] ?? null ) : null;
			if ( null === $network || ! is_numeric( $user_id ) || (int) $user_id <= 0 ) {
				continue;
			}
			$index[] = [
				'user_id'    => (int) $user_id,
				'plan_label' => $network['plan_label'],
				'site_name'  => $network['site_name'],
				'status'     => self::map_subscription_status( $network['status'] ),
			];
		}

		$this->network_index_cache = $index;
		return $index;
	}

	/**
	 * The billing shape a subscription card renders: what it costs, how often, its
	 * number, and the four dates the card's label/value rows show.
	 *
	 * Shared by individual subscriptions and groups so one card component renders
	 * both, and so the person profile and the group-detail billing drawer cannot
	 * disagree about a subscription's cadence or currency.
	 *
	 * Amount and currency travel as raw values rather than a pre-formatted price:
	 * a store can bill in more than one currency, and the client formats via Intl
	 * in the viewer's locale.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return array
	 */
	private function subscription_billing( $subscription ) {
		$total  = $subscription->get_total();
		$period = (string) $subscription->get_billing_period();

		return [
			'amount'          => is_numeric( $total ) ? (float) $total : null,
			'currency'        => (string) $subscription->get_currency(),
			'billingPeriod'   => $period,
			'billingInterval' => (int) $subscription->get_billing_interval(),
			'startDate'       => $this->subscription_date( $subscription, 'start' ),
			'nextBillingDate' => $this->subscription_date( $subscription, 'next_payment' ),
			// When a subscription is ending — cancelled outright, or in its prepaid
			// term after a pending-cancel — the card shows this in place of the
			// next-billing row. `end` is the access-end date the reader actually
			// keeps until; `cancelled` (the moment cancellation was *requested*) is
			// only the fallback for the rare cancelled subscription with no end date
			// recorded, so the row never blanks. WCS deletes next_payment on
			// pending-cancel, so a subscription with an end date and no next payment
			// is ending even while its status still maps to active (still entitled).
			'endDate'         => $this->subscription_date( $subscription, 'end' ) ?? $this->subscription_date( $subscription, 'cancelled' ),
			'lastPayment'     => $this->subscription_date( $subscription, 'last_order_date_paid' ),
			// The number WooCommerce, its emails and the payment processor show for
			// the subscription, which a numbering plugin can make differ from the ID.
			// Admins follow a case across those by number.
			'number'          => (string) $subscription->get_order_number(),
			// A complimentary subscription is billed nothing, so the card shows
			// "Complimentary" in place of its price and payment dates.
			'isComplimentary' => Complimentary_Access::is_complimentary_order( $subscription ),
		];
	}

	/**
	 * An order as the profile links to it: its number and its edit screen.
	 *
	 * @param \WC_Order|false|null $order The order, or a falsy value when there is none.
	 *
	 * @return array|null { number, editUrl }, or null when there is no order.
	 */
	private function order_reference( $order ): ?array {
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		return [
			'number'  => (string) $order->get_order_number(),
			'editUrl' => (string) $order->get_edit_order_url(),
		];
	}

	/**
	 * A subscription's latest parent, renewal or switch order, for the card of the
	 * reader who pays for it.
	 *
	 * WooCommerce Subscriptions picks the order with the highest ID, which is the
	 * newest one unless orders were imported out of sequence. Unpaid renewals
	 * count, so a failed charge is the order the admin lands on.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return array|null { number, editUrl }, or null when it has no orders.
	 */
	private function latest_order( $subscription ): ?array {
		return $this->order_reference( $subscription->get_last_order( 'all', 'any' ) );
	}

	/**
	 * A reader's one-time donations, newest first, for the person profile.
	 *
	 * A one-time donation is a paid or refunded order on a donation product that
	 * none of the reader's subscriptions owns. A recurring donation is a
	 * subscription, and its parent and renewal orders show on its subscription
	 * card, so they are left out here. Unpaid attempts (pending, failed,
	 * cancelled) are not donations and are left out too.
	 *
	 * The test is per order: a cart that mixes a donation with other products
	 * lists its whole total, and an order whose subscription was deleted or moved
	 * to another customer reads as a one-time donation.
	 *
	 * Lists at most PROFILE_DONATIONS_LIMIT orders, and `more` says whether older
	 * ones exist. The query returns IDs, the reader's subscription orders are
	 * skipped before loading, and the scan stops at the first donation past the
	 * limit, so the orders loaded are the reader's latest other purchases.
	 *
	 * @param int                $user_id             The reader user ID.
	 * @param \WC_Subscription[] $owned_subscriptions The reader's subscriptions, already fetched by the caller.
	 *
	 * @return array { items: array[], more: bool }
	 */
	private function one_time_donations( int $user_id, array $owned_subscriptions ): array {
		$none = [
			'items' => [],
			'more'  => false,
		];
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_is_paid_statuses' ) ) {
			return $none;
		}

		$subscription_order_ids = [];
		foreach ( $owned_subscriptions as $subscription ) {
			if ( $subscription instanceof \WC_Subscription ) {
				foreach ( $subscription->get_related_orders( 'ids', 'any' ) as $order_id ) {
					$subscription_order_ids[ (int) $order_id ] = true;
				}
			}
		}

		$order_ids = \wc_get_orders(
			[
				'customer_id' => $user_id,
				'type'        => 'shop_order',
				'status'      => array_merge( \wc_get_is_paid_statuses(), [ 'refunded' ] ),
				'limit'       => -1,
				'return'      => 'ids',
				// The ID breaks ties between orders placed in the same second, so the
				// limit always cuts the list at the same order.
				'orderby'     => [
					'date' => 'DESC',
					'ID'   => 'DESC',
				],
			]
		);

		$items = [];
		$more  = false;
		foreach ( $order_ids as $order_id ) {
			if ( isset( $subscription_order_ids[ (int) $order_id ] ) ) {
				continue;
			}
			$order = \wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order || ! Donations::is_donation_order( $order ) ) {
				continue;
			}
			if ( count( $items ) >= self::PROFILE_DONATIONS_LIMIT ) {
				$more = true;
				break;
			}
			$created = $order->get_date_created();
			$items[] = [
				'id'       => (int) $order->get_id(),
				'number'   => (string) $order->get_order_number(),
				'editUrl'  => (string) $order->get_edit_order_url(),
				'date'     => $this->local_date( $created ? $created->getTimestamp() : null ),
				'amount'   => is_numeric( $order->get_total() ) ? (float) $order->get_total() : null,
				// A partial refund leaves the order completed; the row shows what was returned.
				'refunded' => (float) $order->get_total_refunded(),
				'currency' => (string) $order->get_currency(),
				'status'   => (string) $order->get_status(),
			];
		}

		return [
			'items' => $items,
			'more'  => $more,
		];
	}

	/**
	 * The calendar day an instant falls on in the publisher's timezone, as a bare
	 * 'Y-m-d' string.
	 *
	 * EVERY date this wizard emits goes through here, so one profile cannot mix
	 * bases: a UTC-formatted "First subscribed" sitting directly above a localized
	 * "Last payment" can read a day apart for the same instant on a negative-offset
	 * site, and the publisher cross-checks these numbers against WooCommerce's own
	 * admin screens, which localize. wp_date() formats a Unix timestamp in the site
	 * timezone; callers are responsible for handing over a UTC-anchored timestamp.
	 *
	 * @param int|false|null $timestamp A Unix timestamp, or a falsy value when the date is unset.
	 *
	 * @return string|null 'YYYY-MM-DD', or null when there is no timestamp.
	 */
	private function local_date( $timestamp ) {
		return $timestamp ? wp_date( 'Y-m-d', (int) $timestamp ) : null;
	}

	/**
	 * One of a subscription's dates as a bare 'Y-m-d' string in the site's
	 * timezone, or null when unset.
	 *
	 * WC_Subscription::get_date() hands back a GMT 'Y-m-d H:i:s' string, or the
	 * integer 0 when the date is not set. The wizard shows calendar days, so the
	 * GMT instant is converted to the publisher's timezone before the time is
	 * dropped — see local_date().
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @param string           $date_type    A WCS date type, e.g. 'next_payment'.
	 *
	 * @return string|null 'YYYY-MM-DD', or null when the date is not set.
	 */
	private function subscription_date( $subscription, $date_type ) {
		$date = $subscription->get_date( $date_type );
		if ( empty( $date ) ) {
			return null;
		}
		// get_date() returns GMT; anchor the parse to UTC so a server default
		// timezone can't shift the instant before it is localized.
		return $this->local_date( strtotime( (string) $date . ' UTC' ) );
	}

	/**
	 * Resolve a subscription's product name: an individual plan's display name, or
	 * the product behind a group.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return string The product name, or '' when it can't be resolved.
	 */
	private function individual_plan_name( $subscription ) {
		if ( ! class_exists( '\Newspack\WooCommerce_Subscriptions' ) || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$product_id = WooCommerce_Subscriptions::get_subscription_product_id( $subscription );
		$product    = $product_id ? \wc_get_product( $product_id ) : false;
		return $product ? (string) $product->get_name() : '';
	}

	/**
	 * A reader's group memberships: the groups they own, manage or belong to.
	 * Each entry carries `plan`, the group's own name, and `planName`, the plan its
	 * members subscribe to (group_plan_name()), which the Subscription column shows.
	 *
	 * Resolves only this user's groups, never the site's: a site can hold
	 * thousands of them.
	 *
	 * The list path (`$detailed` false) reads the same records the list's
	 * filters read through Subscribers_Index::people(): the groups the reader
	 * owns, and the member and manager meta on their account. So a row and the
	 * filters that matched it always agree about a reader's groups. Each is
	 * shaped as { id, plan, status, role, editUrl, isComplimentary }.
	 *
	 * The profile path (`$detailed` true) resolves through the per-user helpers,
	 * get_managed_subscriptions_for_user() and get_group_subscriptions_for_user(),
	 * and widens each group into the whole object its card renders:
	 * prepare_group(), billing, and this reader's role and joinedAt. See
	 * api_get_subscriber() for why the group travels whole rather than as an ID.
	 *
	 * Role precedence: owner (the subscription customer), else manager
	 * (get_managers() is owner-inclusive and small), else member.
	 *
	 * @param int                $user_id             The reader user ID.
	 * @param bool               $detailed            Whether to resolve the whole group object per membership.
	 * @param \WC_Subscription[] $owned_subscriptions The list path's already-fetched subscriptions of the reader.
	 *
	 * @return array<int,array>
	 */
	private function get_group_memberships( $user_id, $detailed = false, array $owned_subscriptions = [] ) {
		if ( ! class_exists( '\Newspack\Group_Subscription' ) || ! class_exists( '\Newspack\Group_Subscription_Settings' ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return [];
		}
		$user_id = (int) $user_id;

		// Keyed by ID, so a user who is both owner or manager and member is resolved once.
		$subscriptions = [];
		if ( $detailed ) {
			foreach ( Group_Subscription::get_managed_subscriptions_for_user( $user_id ) as $subscription ) {
				$subscriptions[ (int) $subscription->get_id() ] = $subscription;
			}
			foreach ( Group_Subscription::get_group_subscriptions_for_user( $user_id ) as $subscription ) {
				$subscriptions[ (int) $subscription->get_id() ] = $subscription;
			}
		} else {
			foreach ( $owned_subscriptions as $subscription ) {
				if ( $subscription instanceof \WC_Subscription && (int) $subscription->get_customer_id() === $user_id ) {
					$subscriptions[ (int) $subscription->get_id() ] = $subscription;
				}
			}
			$meta_keys = [ Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, Group_Subscription::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY ];
			foreach ( $meta_keys as $meta_key ) {
				foreach ( array_map( 'absint', (array) get_user_meta( $user_id, $meta_key, false ) ) as $subscription_id ) {
					if ( $subscription_id && ! isset( $subscriptions[ $subscription_id ] ) ) {
						$subscription = \wcs_get_subscription( $subscription_id );
						if ( $subscription ) {
							$subscriptions[ $subscription_id ] = $subscription;
						}
					}
				}
			}
		}
		// Member and manager meta outlives a trashed group, and the profile's
		// lookups return it. The Teams tab and the filters leave it out, so the
		// row and the profile do too.
		$subscriptions = array_filter( $subscriptions, [ __CLASS__, 'is_listed' ] );

		$out = [];
		foreach ( $subscriptions as $subscription ) {
			$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
			if ( empty( $settings['enabled'] ) ) {
				continue;
			}
			if ( (int) $subscription->get_user_id() === $user_id ) {
				$role = 'owner';
			} elseif ( in_array( $user_id, array_map( 'intval', Group_Subscription::get_managers( $subscription ) ), true ) ) {
				$role = 'manager';
			} else {
				$role = 'member';
			}
			if ( ! $detailed ) {
				$out[] = [
					'id'              => (int) $subscription->get_id(),
					'plan'            => (string) $settings['name'],
					'planName'        => $this->group_plan_name( $subscription, $settings ),
					'status'          => self::map_subscription_status( $subscription->get_status() ),
					'editUrl'         => $this->subscription_edit_url( $subscription ),
					'isComplimentary' => Complimentary_Access::is_complimentary_order( $subscription ),
					'role'            => $role,
				];
				continue;
			}
			$joined_at = Group_Subscription::get_member_joined_at( $user_id, $subscription );
			$out[]     = array_merge(
				$this->prepare_group( $subscription, $settings ),
				$this->subscription_billing( $subscription ),
				[
					'role'      => $role,
					// Null for a member who predates the joined-at meta, rather than a
					// misleading Unix epoch.
					'joinedAt'  => $this->local_date( $joined_at ),
					// The owner pays for the group, so only their card carries its latest order.
					'lastOrder' => 'owner' === $role ? $this->latest_order( $subscription ) : null,
				]
			);
		}
		return $out;
	}

	/**
	 * Reduce a reader's many subscription statuses to a single subscriber-level
	 * status, mirroring the list's badge logic: active-first, with cancelled
	 * dropped whenever any live status remains. Empty when they have no
	 * subscription at all (a free reader shows as "No subscription" in the list).
	 *
	 * SOURCE OF TRUTH for the status-reduction rule. The rule is:
	 *
	 *   Rank statuses active → pending → on-hold → cancelled, and drop
	 *   `cancelled` entirely whenever the reader still holds any live
	 *   (non-cancelled) subscription; a reader with no subscription at all has
	 *   no status.
	 *
	 * It is re-encoded in these places, each of which must be changed in step or
	 * the endpoint's filters will contradict the badge and column they filter on:
	 *   - customer_ids_for_statuses() below — the endpoint's `status` filter.
	 *   - customer_ids_for_plans() and customer_ids_for_complimentary() below —
	 *     the `plan` and `access` filters, which drop a cancelled plan the same way.
	 *   - displayStatuses() in src/wizards/subscribers/status.js — the row's
	 *     status badges.
	 *   - visiblePlanEntries in src/wizards/subscribers/screens/SubscriberList.jsx
	 *     — the Subscription column.
	 *
	 * Network subscriptions feed the rule too; customer_ids_for_*() mirror them
	 * through the network index.
	 *
	 * @param array $subscriptions Individual subscription entries.
	 * @param array $groups        Group membership entries.
	 *
	 * @return string One of 'active' | 'pending' | 'on-hold' | 'cancelled' | ''.
	 */
	private function reduced_status( $subscriptions, $groups ) {
		$statuses = array_values(
			array_unique(
				array_filter(
					array_merge(
						array_column( $subscriptions, 'status' ),
						array_column( $groups, 'status' )
					)
				)
			)
		);
		if ( empty( $statuses ) ) {
			return '';
		}
		$rank = [
			'active'    => 0,
			'pending'   => 1,
			'on-hold'   => 2,
			'cancelled' => 3,
		];
		$live = array_filter( $statuses, fn( $status ) => 'cancelled' !== $status );
		if ( ! empty( $live ) ) {
			$statuses = $live;
		}
		usort( $statuses, fn( $a, $b ) => ( $rank[ $a ] ?? 99 ) - ( $rank[ $b ] ?? 99 ) );
		return reset( $statuses );
	}

	/**
	 * The date of a reader's most recent payment, or null.
	 *
	 * That is the later of their own most recent completed/processing order and the
	 * last paid order of each subscription they were gifted. A gift's orders belong
	 * to the purchaser's account, so the order query alone never sees them.
	 *
	 * @param int                $user_id             The reader user ID.
	 * @param \WC_Subscription[] $owned_subscriptions The reader's subscriptions, already fetched by the caller.
	 *
	 * @return string|null 'YYYY-MM-DD', or null when they have no paid order.
	 */
	private function last_payment_date( $user_id, $owned_subscriptions ) {
		$dates = [];
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = \wc_get_orders(
				[
					'customer_id' => $user_id,
					'status'      => [ 'wc-completed', 'wc-processing' ],
					'limit'       => 1,
					'orderby'     => 'date',
					'order'       => 'DESC',
				]
			);
			if ( ! empty( $orders ) ) {
				$paid    = $orders[0]->get_date_paid();
				$dates[] = $this->local_date( $paid ? $paid->getTimestamp() : null );
			}
		}
		foreach ( $owned_subscriptions as $subscription ) {
			if ( $subscription instanceof \WC_Subscription && WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) === $user_id ) {
				$dates[] = $this->subscription_date( $subscription, 'last_order_date_paid' );
			}
		}
		// 'Y-m-d' strings sort chronologically, so the latest is the largest.
		$dates = array_filter( $dates );
		return empty( $dates ) ? null : max( $dates );
	}

	/**
	 * When a reader was last seen, from the site's own record of their activity.
	 *
	 * Reads the `last_active` reader-data item, which reader activation stamps as
	 * the reader browses (most-recent-wins, sent at most hourly) and which the ESP
	 * sync already publishes as `Last_Active`. Reporting the same value here means
	 * this column and the publisher's ESP tell one story about the same reader, and
	 * it tracks reading rather than signing in — a reader on a long-lived auth
	 * cookie who visits daily is last seen today, and logging out doesn't erase the
	 * record.
	 *
	 * The value is client-asserted: `last_active` is not among
	 * Reader_Data::get_read_only_keys(), so the browser writes it and a determined
	 * reader could set it themselves. That is fine for an informational column,
	 * but nothing that grants access may be decided on it.
	 *
	 * Formatted through local_date() like every other date this wizard emits. The
	 * ESP sync publishes the same instant in UTC, but that value is read by a
	 * machine, whereas this one sits in a table beside localized subscription
	 * dates: on a negative-offset site an evening visit formatted in UTC lands on
	 * tomorrow's date, which reads as plainly wrong next to them. Going through
	 * local_date() also drops a falsy timestamp rather than rendering it as
	 * 1970-01-01, which matters because the value is client-writable.
	 *
	 * @param int $user_id The reader user ID.
	 *
	 * @return string|null 'YYYY-MM-DD', or null when the site has no usable record of them.
	 */
	private function last_seen_date( int $user_id ): ?string {
		$last_active = Reader_Data::get_data( $user_id, 'last_active' );
		if ( empty( $last_active ) || ! is_numeric( $last_active ) ) {
			return null;
		}
		// Reader-data timestamps are JavaScript milliseconds; intdiv() keeps the
		// conversion integral, since local_date() takes an int timestamp.
		$timestamp = intdiv( (int) $last_active, 1000 );
		$now       = time();
		// The browser writes this value from its own clock, and the client store
		// keeps whichever of the stored and the local value is larger, so a device
		// running ahead writes a timestamp the site can never lower again. A small
		// overshoot is ordinary clock skew and reads as now. Further ahead than a
		// day describes the device's clock rather than the reader, so the record is
		// dropped: an unknown last-seen is a smaller lie than one that dates a
		// dormant reader to today and keeps doing so.
		if ( $timestamp > $now + DAY_IN_SECONDS ) {
			return null;
		}
		return $this->local_date( min( $timestamp, $now ) );
	}

	/**
	 * A reader's tags — the short labels an admin applies to them, stored locally
	 * on the user. See READER_TAGS_META on why the ESP's tags are not read here.
	 *
	 * @param int $user_id The reader user ID.
	 *
	 * @return string[]
	 */
	private function reader_tags( int $user_id ): array {
		$tags = get_user_meta( $user_id, self::READER_TAGS_META, true );
		// A JSON-encoded list is accepted alongside a stored array, so a value
		// written through a JSON-shaped path (WP-CLI, the REST meta API) reads back
		// as tags rather than as one tag named `["vip"]`.
		if ( is_string( $tags ) && '' !== $tags ) {
			$decoded = json_decode( $tags, true );
			$tags    = is_array( $decoded ) ? $decoded : [ $tags ];
		}
		if ( ! is_array( $tags ) ) {
			return [];
		}
		$tags = array_map( 'sanitize_text_field', array_filter( $tags, 'is_scalar' ) );
		// Empty entries go, and only those: array_filter()'s default callback tests
		// truthiness, which would also drop a tag literally named "0".
		return array_values( array_unique( array_diff( $tags, [ '' ] ) ) );
	}

	/**
	 * The newsletters a reader is subscribed to, each as its list ID and the title
	 * the site shows for it.
	 *
	 * The subscription itself is read from the reader's own record — the
	 * `newsletter_subscribed_lists` reader-data item, which the newsletter data
	 * events keep in step with the ESP — and the list IDs it holds are resolved
	 * against the site's own list definitions. No ESP call is made; see
	 * READER_TAGS_META for why.
	 *
	 * A list the site holds no definition for reports a null title rather than a
	 * synthesized one, and always keeps its ID. Unresolved is a routine state, not
	 * a rarity: the stored set is `get_contact_combined_lists()`, which merges the
	 * ESP's own list IDs with the site's local public IDs, so a Mailchimp or
	 * ActiveCampaign site regularly holds IDs it has no local record of. Sending
	 * the ID rather than a sentence keeps it machine-readable, since a filter
	 * matches on a list ID and not on prose, and leaves the wording to the client,
	 * next to the column heading it sits under.
	 *
	 * Resolution needs a registry at all: when the site has none, nothing is
	 * reported rather than every list being called unknown; see
	 * get_newsletter_list_titles().
	 *
	 * @param int $user_id The reader user ID.
	 *
	 * @return array<array{id:string,title:?string}>
	 */
	private function reader_newsletters( int $user_id ): array {
		$raw      = Reader_Data::get_data( $user_id, 'newsletter_subscribed_lists' );
		$list_ids = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $list_ids ) ) {
			return [];
		}
		$titles = $this->get_newsletter_list_titles();
		if ( null === $titles ) {
			// No registry to resolve against — on a site that has since deactivated
			// the Newsletters plugin, the stored subscriptions are still there. The
			// site cannot say those lists are unknown, only that it cannot look them
			// up, which is what the column's empty state already means.
			return [];
		}
		$lists = [];
		// Deduplicated by list ID, before resolution: two lists can carry the same
		// title, and collapsing on the title would drop one of the subscriptions.
		$list_ids = array_unique( array_map( 'strval', array_filter( $list_ids, 'is_scalar' ) ) );
		foreach ( $list_ids as $list_id ) {
			if ( '' === $list_id ) {
				continue;
			}
			$lists[] = [
				'id'    => $list_id,
				'title' => $titles[ $list_id ] ?? null,
			];
		}
		return $lists;
	}

	/**
	 * Map of newsletter list public ID → display title, from the site's own
	 * subscription lists. Memoized for the request.
	 *
	 * The site's lists are few and shared by every row, while resolving a list
	 * on demand costs a query — so the map is built once per request and read
	 * per row.
	 *
	 * A site running without the Newsletters plugin has no registry at all, which
	 * is reported as null and is a different thing from a registry that exists and
	 * holds no lists: the first cannot resolve any ID, the second resolves them
	 * all to "not one of ours".
	 *
	 * @return array<string,string>|null The map, or null when there is no registry to read.
	 */
	private function get_newsletter_list_titles(): ?array {
		if ( $this->newsletter_list_titles_resolved ) {
			return $this->newsletter_list_titles_cache;
		}
		$this->newsletter_list_titles_resolved = true;
		if ( ! class_exists( '\Newspack\Newsletters\Subscription_Lists' ) || ! method_exists( '\Newspack\Newsletters\Subscription_Lists', 'get_all' ) ) {
			return null;
		}
		$titles = [];
		foreach ( \Newspack\Newsletters\Subscription_Lists::get_all() as $list ) {
			$public_id = (string) $list->get_public_id();
			$title     = (string) $list->get_title();
			if ( '' !== $public_id && '' !== $title ) {
				$titles[ $public_id ] = $title;
			}
		}
		$this->newsletter_list_titles_cache = $titles;
		return $titles;
	}

	/**
	 * Resolve the `include` user-ID set for the active subscription-status, plan,
	 * access, Managed on and Donor filters, or null when none is present.
	 *
	 * Each active filter resolves to a set of holder IDs; the sets are
	 * intersected so multiple filters narrow (AND) rather than widen. The result
	 * is capped at FILTER_INCLUDE_CAP to keep the WP_User_Query IN() clause bounded
	 * on large stores. Above that ceiling the extras are dropped, so the reported
	 * total/pages under-count — an accepted trade-off at a scale (10k+ filtered
	 * subscribers) where pixel-accurate paging matters less than not OOMing.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return int[]|null Holder IDs to include, or null when no filter applies.
	 */
	private function resolve_filter_include( $request ) {
		$status_filter = array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( 'status' ) ) );
		$plan_filter   = array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( 'plan' ) ) );
		$access_filter  = array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( 'access' ) ) );
		$managed_filter = array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( 'managed_on' ) ) );
		// With "Not a donor" ticked the Donor filter removes readers instead, in
		// resolve_donor_exclude(), so it adds no set here.
		$donor_filter = $this->donor_filter( $request );
		$donor_kinds  = in_array( self::DONOR_NONE, $donor_filter, true ) ? [] : $donor_filter;
		if ( empty( $status_filter ) && empty( $plan_filter ) && empty( $access_filter ) && empty( $managed_filter ) && empty( $donor_kinds ) ) {
			return null;
		}

		$sets = [];
		if ( ! empty( $status_filter ) ) {
			$sets[] = $this->customer_ids_for_statuses( $status_filter );
		}
		if ( ! empty( $plan_filter ) ) {
			$sets[] = $this->customer_ids_for_plans( $plan_filter );
		}
		if ( in_array( 'complimentary', $access_filter, true ) ) {
			$sets[] = $this->customer_ids_for_complimentary();
		}
		if ( ! empty( $managed_filter ) ) {
			$sets[] = $this->customer_ids_for_managed_on( $managed_filter );
		}
		if ( ! empty( $donor_kinds ) ) {
			$sets[] = $this->customer_ids_for_donor_kinds( $donor_kinds );
		}

		$include = array_shift( $sets );
		foreach ( $sets as $set ) {
			$include = array_intersect( $include, $set );
		}

		return array_values( array_unique( array_slice( $include, 0, self::FILTER_INCLUDE_CAP ) ) );
	}

	/**
	 * Holder IDs whose displayed status matches any of the given prototype
	 * statuses, mirroring the list's badge reduction (reduced_status() above is
	 * the documented source of truth for that rule): a live status always
	 * qualifies, but `cancelled` matches
	 * only fully-churned readers — anyone who also holds a live (active/pending/
	 * on-hold) subscription is dropped, since the badge hides cancelled while a
	 * live plan remains. Without this the Cancelled filter would surface readers
	 * whose row still reads Active.
	 *
	 * The live-subscription scan backing that exclusion is itself bounded by
	 * FILTER_INCLUDE_CAP, so on a store past that ceiling a reader whose only live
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
	 *
	 * @return int[]
	 */
	private function customer_ids_for_raw_statuses( array $prototype_statuses, bool $include_network = true ): array {
		if ( empty( $prototype_statuses ) ) {
			return [];
		}
		// Memoized per status set and scope: the status, plan and Managed on filters
		// ask for overlapping sets in one request, each of which would otherwise
		// repeat the full subscription scan below.
		sort( $prototype_statuses );
		$cache_key = implode( ',', $prototype_statuses ) . ( $include_network ? '' : ':local' );
		if ( isset( $this->raw_status_ids_cache[ $cache_key ] ) ) {
			return $this->raw_status_ids_cache[ $cache_key ];
		}

		// The network-inclusive set is the local one plus the network index, so the
		// costly scan of this site's subscriptions runs once per status set.
		if ( $include_network ) {
			$ids = $this->customer_ids_for_raw_statuses( $prototype_statuses, false );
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
		// Bounded to the same ceiling the include set is capped at.
		$wcs_statuses = $this->wcs_statuses_for( $prototype_statuses );
		if ( ! empty( $wcs_statuses ) && function_exists( 'wcs_get_subscription' ) ) {
			$ids = Subscribers_Index::holder_ids( [ 'statuses' => $wcs_statuses ], self::FILTER_INCLUDE_CAP );
		}

		// Group members inherit their group's status.
		$group_ids = $this->group_subscription_ids();
		$ids       = array_merge( $ids, Subscribers_Index::people( Subscribers_Index::ids_where( $group_ids, [ 'statuses' => $prototype_statuses ] ) ) );

		$this->raw_status_ids_cache[ $cache_key ] = array_values( array_unique( array_filter( $ids ) ) );
		return $this->raw_status_ids_cache[ $cache_key ];
	}

	/**
	 * Holder IDs of subscriptions (individual, group, or managed on another
	 * network site) on any of the named plans.
	 *
	 * A cancelled plan qualifies its holder only when nothing live remains, because
	 * that is what the Subscription column shows: visiblePlanEntries() in
	 * SubscriberList.jsx hides a cancelled plan for anyone still holding a live one.
	 * Without the reduction a reader who cancelled one plan and bought another comes
	 * back under the cancelled plan's filter displaying only the plan they moved to,
	 * which is the round trip api_get_plans() exists to guarantee.
	 * customer_ids_for_statuses() applies the same rule on the status axis.
	 *
	 * @param string[] $plan_names Plan display names.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_plans( array $plan_names ): array {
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
		// share; resolve_filter_include() trims the combined set to the cap.
		$product_ids = $this->product_ids_for_names( $plan_names );
		if ( ! empty( $product_ids ) && function_exists( 'wcs_get_subscription' ) ) {
			$per_product = max( 1, intdiv( self::FILTER_INCLUDE_CAP, count( $product_ids ) ) );
			foreach ( $product_ids as $product_id ) {
				// A group on this product was matched with all its members above; its
				// subscription's holder alone may not be one of them (a gifted group).
				$ids           = array_merge(
					$ids,
					Subscribers_Index::holder_ids(
						[
							'product_ids' => [ $product_id ],
							'statuses'    => $this->wcs_statuses_for( [ 'active', 'pending', 'on-hold' ] ),
							'exclude_ids' => $group_ids,
						],
						$per_product
					)
				);
				$cancelled_ids = array_merge(
					$cancelled_ids,
					Subscribers_Index::holder_ids(
						[
							'product_ids' => [ $product_id ],
							'statuses'    => $this->wcs_statuses_for( [ 'cancelled' ] ),
							'exclude_ids' => $group_ids,
						],
						$per_product
					)
				);
			}
		}

		// Plans held on other network sites, matched by the label the row shows, such as
		// "Fan Membership (Node Daily)". The labels are sanitized like the submitted
		// names in resolve_filter_include(), so every network option /plans offers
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
		// status filter, so this costs no extra scan when both filters are active.
		if ( ! empty( $cancelled_ids ) ) {
			$ids = array_merge( $ids, array_diff( $cancelled_ids, $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ] ) ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Holder IDs of subscriptions managed in any of the given places: this site
	 * (MANAGED_ON_THIS_SITE) or other network sites, by name.
	 *
	 * Reduced like customer_ids_for_plans(): a cancelled subscription qualifies its
	 * holder only when nothing live remains, since the Subscription column hides it
	 * otherwise.
	 *
	 * @param string[] $places MANAGED_ON_THIS_SITE and/or network site names.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_managed_on( array $places ): array {
		$ids           = [];
		$cancelled_ids = [];

		if ( in_array( self::MANAGED_ON_THIS_SITE, $places, true ) ) {
			$ids           = $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ], false );
			$cancelled_ids = $this->customer_ids_for_raw_statuses( [ 'cancelled' ], false );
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
			$ids = array_merge( $ids, array_diff( $cancelled_ids, $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ] ) ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Customer IDs holding a complimentary subscription, individual or group.
	 *
	 * Reduced like customer_ids_for_plans(): a cancelled comp qualifies its holder only
	 * when nothing live remains, since the Subscription column hides it otherwise. A
	 * group's members inherit its stamp, as they inherit its status. Read in SQL, up to
	 * FILTER_INCLUDE_CAP holders.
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
			];
			$ids           = array_merge( $ids, Subscribers_Index::holder_ids( $individual + [ 'statuses' => $this->wcs_statuses_for( [ 'active', 'pending', 'on-hold' ] ) ], self::FILTER_INCLUDE_CAP ) );
			$cancelled_ids = array_merge( $cancelled_ids, Subscribers_Index::holder_ids( $individual + [ 'statuses' => $this->wcs_statuses_for( [ 'cancelled' ] ) ], self::FILTER_INCLUDE_CAP ) );
		}
		if ( ! empty( $cancelled_ids ) ) {
			$ids = array_merge( $ids, array_diff( $cancelled_ids, $this->customer_ids_for_raw_statuses( [ 'active', 'pending', 'on-hold' ] ) ) );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * The `donor` filter values on a request.
	 *
	 * Empty where donor labels are off: there are no donor kinds to match, and the
	 * flags alone can be set from the browser, so the param narrows nothing.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return string[] Subscribers_Donors::KIND_* values and/or DONOR_NONE.
	 */
	private function donor_filter( $request ): array {
		if ( ! Subscribers_Donors::is_enabled() ) {
			return [];
		}
		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( 'donor' ) ) ) ) );
	}

	/**
	 * Reader IDs whose donor badge reads $kind.
	 *
	 * Subscribers_Donors::kind() is the SOURCE OF TRUTH for the rules; this mirrors
	 * them as sets, for the whole site at once, and changes in step with it:
	 *   - Recurring: holders of a live donation subscription.
	 *   - Former: holders of an ended one, plus the `is_former_donor` flag, minus
	 *     Recurring.
	 *   - One-time: the `is_donor` flag, minus holders of any counted donation
	 *     subscription, live or ended, minus the `is_former_donor` flag. Recurring
	 *     donors carry `is_donor` too, so this subtraction is what keeps them out.
	 *
	 * Each input is bounded. Subscribers_Donors::holders() reads the live and the
	 * ended holders in two SQL queries, across every donation product, and each
	 * returns at most FILTER_INCLUDE_CAP distinct readers; pending, switched and
	 * trashed subscriptions are never read. Up to the cap both lists are exact,
	 * apart from the group-list gap noted on Subscribers_Donors::holders().
	 * Past it, which readers a list leaves out is up to the database. A reader
	 * left out of the ended list drops out of Former, and reads One-time if they
	 * carry the `is_donor` flag, or shows under "Not a donor" if they carry no
	 * flag. A reader left out of the live list drops out of Recurring, and because
	 * Former, One-time and "Not a donor" are all worked out against the live set,
	 * they can then be listed under one of those while their row reads Recurring.
	 * Group subscriptions are left out by the site's group list rather than by
	 * each subscription's settings, as on the row, so the two can disagree about
	 * a donation subscription; see Subscribers_Donors::holders().
	 *
	 * Each flag query returns at most FILTER_INCLUDE_CAP readers, and the cap is
	 * applied before live and ended holders are subtracted. Recurring donors carry
	 * `is_donor` too, so they take up room in the `is_donor` query that the
	 * subtraction then frees for no one. Once One-time and Recurring donors
	 * together (with any Former donor who still has the flag) pass
	 * FILTER_INCLUDE_CAP, One-time starts dropping readers, and so does its share
	 * of the "Not a donor" exclude set (see resolve_donor_exclude()): a One-time
	 * donor dropped there shows under "Not a donor" while their row reads One-time.
	 * Former drops readers the same way once the readers with the
	 * `is_former_donor` flag pass the cap. Both under-count, as the other filters
	 * do past the cap (see resolve_filter_include()).
	 *
	 * @param string $kind One of the Subscribers_Donors::KIND_* values.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_donor_kind( string $kind ): array {
		$holders = $this->donor_holders_cache ??= Subscribers_Donors::holders( self::FILTER_INCLUDE_CAP );
		$flagged = fn( string $key ) => $this->donor_flag_ids_cache[ $key ] ??= Subscribers_Donors::flagged_user_ids( $key, self::FILTER_INCLUDE_CAP );

		$ids = match ( $kind ) {
			Subscribers_Donors::KIND_RECURRING => $holders['live'],
			Subscribers_Donors::KIND_FORMER    => array_diff( array_merge( $holders['ended'], $flagged( 'is_former_donor' ) ), $holders['live'] ),
			Subscribers_Donors::KIND_ONE_TIME  => array_diff( $flagged( 'is_donor' ), $holders['live'], $holders['ended'], $flagged( 'is_former_donor' ) ),
			default                            => [],
		};
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Reader IDs whose donor badge reads any of $kinds.
	 *
	 * @param string[] $kinds Subscribers_Donors::KIND_* values.
	 *
	 * @return int[]
	 */
	private function customer_ids_for_donor_kinds( array $kinds ): array {
		$ids = [];
		foreach ( $kinds as $kind ) {
			$ids = array_merge( $ids, $this->customer_ids_for_donor_kind( $kind ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The reader IDs the Donor filter removes, or none when "Not a donor" isn't
	 * ticked.
	 *
	 * "Not a donor" is the one option that excludes rather than includes: a reader
	 * matches it by being in none of the three kinds. So with it ticked, the filter
	 * removes the readers of every kind left unticked, and keeps the rest — the
	 * non-donors plus the readers of any kind ticked beside it. With every option
	 * ticked it removes no one. api_get_subscribers() subtracts the set from the
	 * other filters' include set, or, with no other filter, passes it to the user
	 * query's `exclude`.
	 *
	 * The set isn't cut here. Each kind's set is already bounded (see
	 * customer_ids_for_donor_kind()), and subtracting from another filter's set
	 * happens in PHP, so with another filter active everyone in an unticked kind's
	 * set is removed. With no other filter, api_get_subscribers() cuts the set to
	 * FILTER_INCLUDE_CAP to keep the NOT IN() clause bounded. That cap covers the
	 * unticked kinds together, not each one: once they hold more than
	 * FILTER_INCLUDE_CAP readers between them, the donors cut off show under "Not
	 * a donor" while their row reads a kind. The set lists One-time, then
	 * Recurring, then Former, so Former donors are cut off first.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return int[]
	 */
	private function resolve_donor_exclude( $request ): array {
		$donor_filter = $this->donor_filter( $request );
		if ( ! in_array( self::DONOR_NONE, $donor_filter, true ) ) {
			return [];
		}
		$unticked = array_diff( [ Subscribers_Donors::KIND_ONE_TIME, Subscribers_Donors::KIND_RECURRING, Subscribers_Donors::KIND_FORMER ], $donor_filter );
		return $this->customer_ids_for_donor_kinds( $unticked );
	}

	/**
	 * Resolve product IDs whose title exactly matches any of the given names.
	 *
	 * @param string[] $names Product names.
	 *
	 * @return int[] Matching product IDs.
	 */
	private function product_ids_for_names( array $names ) {
		$ids = [];
		foreach ( array_unique( $names ) as $name ) {
			// Product titles aren't unique, so collect every published product that
			// carries this exact name rather than just the first match.
			$query = new \WP_Query(
				[
					'post_type'              => [ 'product', 'product_variation' ],
					'post_status'            => 'publish',
					'title'                  => $name,
					// Bounded to the filter cap; product titles collide rarely, so
					// this ceiling is only a runaway guard.
					'posts_per_page'         => self::FILTER_INCLUDE_CAP,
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
	private function wcs_statuses_for( array $prototype_statuses ) {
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
	 * Resolve avatar URLs for a set of emails via core get_avatar_url(), which
	 * honors the Settings → Discussion avatar options and any avatar plugin.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public function api_get_avatars( $request ) {
		if ( ! get_option( 'show_avatars', true ) ) {
			return rest_ensure_response( [ 'show' => false ] );
		}
		// Callers request 2x their render size so avatars stay crisp on high-DPR
		// displays (list: 32px → 64, profile: 64px → 128).
		$size    = $request->get_param( 'size' );
		$avatars = [];
		// Already sanitized, deduplicated and capped at AVATAR_BATCH_CAP by the
		// arg's sanitize_callback (sanitize_emails_arg), so an oversized payload
		// can't fan out into unbounded get_avatar_url() calls.
		foreach ( (array) $request->get_param( 'emails' ) as $email ) {
			$avatars[ $email ] = get_avatar_url( $email, [ 'size' => $size ] );
		}
		return rest_ensure_response(
			[
				'show'    => true,
				'avatars' => $avatars,
			]
		);
	}

	/**
	 * Enqueue Subscribers wizard scripts and styles.
	 */
	public function enqueue_scripts_and_styles() {
		parent::enqueue_scripts_and_styles();

		if ( ! $this->is_wizard_page() || ! $this->is_feature_enabled() ) {
			return;
		}

		// Fall back gracefully when the built asset manifest is absent (fresh
		// checkout before a build, or a partial deploy) rather than emitting warnings.
		$asset_path = NEWSPACK_ABSPATH . 'dist/subscribers.asset.php';
		$asset      = file_exists( $asset_path ) ? include $asset_path : [];

		wp_enqueue_script(
			'newspack-subscribers',
			Newspack::plugin_url() . '/dist/subscribers.js',
			$asset['dependencies'] ?? [],
			$asset['version'] ?? NEWSPACK_PLUGIN_VERSION,
			true
		);

		// Ship the raw overrides, blank when unset, so the client can tell a custom noun
		// from the default, plus the default nouns and the phrase that wraps them
		// translated here: this bundle's JS strings are not localized, so anything the
		// client composes itself would read in English beside a translated heading.
		$group_label_singular = Group_Subscription::get_label_override( 'singular' );
		$group_label_plural   = Group_Subscription::get_label_override( 'plural' );

		wp_add_inline_script(
			'newspack-subscribers',
			'window.newspackSubscribers = ' . wp_json_encode(
				[
					'groupLabel'              => $group_label_singular,
					'groupLabelPlural'        => $group_label_plural,
					'groupLabelDefault'       => Group_Subscription::get_default_label( 'singular' ),
					'groupLabelDefaultPlural' => Group_Subscription::get_default_label( 'plural' ),
					'groupPhrases'            => [
						/* translators: 1: number of groups. 2: the group label, e.g. "Groups". Word order only; the noun already carries number. */
						'count'      => __( '%1$s %2$s', 'newspack-plugin' ),
						/* translators: %s: the group label, e.g. "Group". */
						'role'       => __( '%s role', 'newspack-plugin' ),
						/* translators: %s: the group label, e.g. "Group". */
						'name'       => __( '%s name', 'newspack-plugin' ),
						/* translators: 1: the group label, e.g. "Groups". 2: the error message. */
						'loadFailed' => __( 'Could not load %1$s: %2$s', 'newspack-plugin' ),
						/* translators: 1: the group label, e.g. "Group". 2: the group name. */
						'view'       => __( 'View %1$s: %2$s', 'newspack-plugin' ),
					],
					// Drives the column layout synchronously; the avatar URLs
					// themselves come from the /avatars REST endpoint.
					'showAvatars'             => (bool) get_option( 'show_avatars', true ),
					// The /avatars endpoint truncates anything past this cap rather
					// than erroring, so the client must batch to the same number. It
					// is published here so there is one authority instead of two
					// constants that can drift apart silently.
					'avatarBatchCap'          => self::AVATAR_BATCH_CAP,
					// Whether the donor badge and filter apply. The server omits the
					// `donor` key when they don't, so the client keys off this rather
					// than inferring it from the rows.
					'donorsEnabled'           => Subscribers_Donors::is_enabled(),
				]
			) . ';',
			'before'
		);

		wp_enqueue_style(
			'newspack-subscribers',
			Newspack::plugin_url() . '/dist/subscribers.css',
			[ 'wp-components' ],
			Newspack::asset_version( 'subscribers' )
		);
		wp_style_add_data( 'newspack-subscribers', 'rtl', 'replace' );
	}
}
