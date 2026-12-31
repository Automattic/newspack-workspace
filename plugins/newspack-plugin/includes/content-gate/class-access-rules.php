<?php
/**
 * Newspack Content Gate Access Rules
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\WooCommerce_Connection;

/**
 * Main class.
 */
class Access_Rules {

	const META_KEY = 'access_rules';

	/**
	 * Registered rules.
	 *
	 * @var array
	 */
	private static $rules = [];

	/**
	 * How many options the options route returns for one search, unless asked otherwise.
	 */
	const OPTIONS_PER_PAGE = 20;

	/**
	 * The most options the options route returns for one search, and the most values it
	 * names in one `include` request. A picker holding more values asks again.
	 */
	const OPTIONS_MAX_PER_PAGE = 100;

	/**
	 * Valid duration units for the one-time purchase rule.
	 *
	 * @var array
	 */
	const ONE_TIME_PURCHASE_DURATION_UNITS = [ 'days', 'months', 'forever' ];

	/**
	 * Request-scoped memo of one-time purchase evaluations, keyed by user ID and
	 * rule value. Front-end requests can evaluate the same rule several times
	 * (content restriction, block visibility, admin profile panel) — memoizing
	 * avoids repeating the order query within a request.
	 *
	 * @var array
	 */
	private static $one_time_purchase_memo = [];

	/**
	 * Request-scoped memo of one-time purchase order listings, keyed by user ID,
	 * rule value, and limit. Flushed together with $one_time_purchase_memo.
	 *
	 * @var array<string,int[]>
	 */
	private static $one_time_purchase_orders_memo = [];

	/**
	 * Reader ID the email-domain rule should treat as verified for the duration of a
	 * hypothetical evaluation. Zero outside one. See with_assumed_verification().
	 *
	 * @var int
	 */
	private static $assumed_verified_user_id = 0;

	/**
	 * Context for the evaluation currently in progress, set by evaluate_rules()
	 * / evaluate_rule() from the settings of the gate being evaluated. Rule
	 * callbacks read it via get_evaluation_context(). Empty outside an
	 * evaluation, so callbacks must always provide a default.
	 *
	 * @var array
	 */
	private static $evaluation_context = [];

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_default_rules' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_routes' ] );
	}

	/**
	 * Register a rule.
	 *
	 * @param array $config {
	 *     The rule configuration.
	 *
	 *     @type string   $id                 The rule ID.
	 *     @type string   $name               The rule name.
	 *     @type string   $description        The rule description.
	 *     @type mixed    $default            The rule default value.
	 *     @type array    $options            The rule options: a list of `[ 'value', 'label' ]`
	 *                                        entries, or a callable returning one.
	 *     @type callable $options_query      Optional. Answers the picker's requests for a rule
	 *                                        whose options are too many to print into the page.
	 *                                        Receives `[ 'search' => string, 'include' => int[],
	 *                                        'per_page' => int ]` and returns a list of options.
	 *                                        With `include`, it returns the option for each of
	 *                                        those values it can name, selectable or not, and
	 *                                        ignores the other two. Otherwise it returns the
	 *                                        selectable options matching `search`, and may return
	 *                                        more than `per_page`: the route keeps `per_page` and
	 *                                        reports that there are more. A rule that declares
	 *                                        only this sends no `options` to the editors.
	 *     @type bool     $has_options        Optional. Whether the rule's value is one or more
	 *                                        entries from `options` (an array), rather than free
	 *                                        text (a string). Defaults to whether `options` was
	 *                                        declared. Declare it explicitly whenever the options
	 *                                        passed are an already-resolved list that can be
	 *                                        legitimately empty — a rule offering no options yet
	 *                                        still takes option values, and the default would
	 *                                        read it as free text.
	 *     @type callable $callback           The rule callback.
	 *     @type callable $sanitize_callback  Optional. Sanitizes the rule's stored value; rules
	 *                                        with composite (non-scalar, non-list) value shapes
	 *                                        must provide one — Content_Gate_API delegates to it
	 *                                        instead of the generic list/scalar sanitization.
	 *                                        Returning a WP_Error refuses the value and fails
	 *                                        the save, with the generic invalid-value message
	 *                                        in place of the callback's own.
	 *     @type bool     $is_boolean         Whether the rule is a boolean rule.
	 *     @type bool     $is_range           Optional. Whether the rule's value is a pair of
	 *                                        numeric bounds, `[ 'min' => …, 'max' => … ]`, either
	 *                                        of which may be absent. Defaults to false. The
	 *                                        editors render a min/max control for it; the rule
	 *                                        must also declare a `sanitize_callback` for that shape.
	 *     @type bool     $empty_grants_access
	 *                                        Optional. Whether the rule's callback reads an empty
	 *                                        value as "no constraint", so leaving it empty grants
	 *                                        access to every reader. Defaults to false. Decides
	 *                                        which way the editor and the save error describe an
	 *                                        empty value, never whether it is allowed.
	 *     @type bool     $empty_denies_access
	 *                                        Optional. Whether an empty value matches no reader on
	 *                                        a rule that can still be saved that way. Defaults to
	 *                                        false. The editors and the gates list warn about it;
	 *                                        nothing is refused.
	 *     @type bool     $requires_value     Optional. Whether an empty value leaves the rule
	 *                                        unconfigured rather than expressing a usable
	 *                                        condition. Defaults to false. A rule that declares
	 *                                        it is refused a save while the gate is active and
	 *                                        its value is empty. Independent of which way the
	 *                                        rule then evaluates: `institution` denies every
	 *                                        reader and the two free-text rules grant every
	 *                                        reader, and neither is what the operator meant.
	 *                                        `subscription` must not declare it — naming no
	 *                                        product means "any active subscription", which is a
	 *                                        condition publishers configure deliberately.
	 *     @type bool     $supports_anonymous Whether the rule's callback can evaluate access for
	 *                                        a logged-out visitor (`user_id = 0`). Defaults to
	 *                                        false — `evaluate_rule` short-circuits to false for
	 *                                        anonymous users on rules that don't opt in. Rules
	 *                                        that opt in are responsible for cache-safety
	 *                                        (e.g. only running per-IP logic when the page is
	 *                                        already uncached).
	 * }
	 *
	 * @return void|\WP_Error
	 */
	public static function register_rule( $config ) {
		if ( ! isset( $config['id'] ) ) {
			return new \WP_Error( 'invalid_rule_id', __( 'Rule ID is required.', 'newspack-plugin' ) );
		}
		if ( isset( self::$rules[ $config['id'] ] ) ) {
			return new \WP_Error( 'rule_already_registered', __( 'Rule already registered.', 'newspack-plugin' ) );
		}
		if ( ! isset( $config['callback'] ) ) {
			return new \WP_Error( 'invalid_rule_callback', __( 'Rule callback is required.', 'newspack-plugin' ) );
		}
		if ( ! is_callable( $config['callback'] ) ) {
			return new \WP_Error( 'invalid_rule_callback', __( 'Rule callback is not callable.', 'newspack-plugin' ) );
		}
		// Derived from what the registration declared — a callable source, a
		// populated list, or a query — unless it declares `has_options` itself. The *resolved*
		// list can't serve as the discriminator, since a callable legitimately
		// resolves to an empty list while no matching entities (institutions,
		// subscription products) exist yet.
		$has_options = $config['has_options'] ?? ( ! empty( $config['options'] ) || ! empty( $config['options_query'] ) );
		$rule        = wp_parse_args(
			$config,
			[
				'name'                => ucwords( str_replace( '_', ' ', $config['id'] ) ),
				'description'         => '',
				// The default has to hold the shape the rule takes, so it follows
				// `has_options` rather than the options list: a rule declaring itself
				// options-backed while its resolved list is still empty would otherwise
				// seed the picker with `''`, which sanitization rejects.
				'default'             => $has_options ? [] : '',
				'options'             => [],
				'has_options'         => $has_options,
				'is_boolean'          => false,
				'is_range'            => false,
				// Both are properties of the rule's callback rather than of the
				// value's shape, and they are not the same question: the two
				// free-text rules grant every reader when left blank and
				// `institution` denies every reader, yet all three are unconfigured.
				// `subscription` naming no product is neither — it still requires
				// *an* active subscription.
				'empty_grants_access' => false,
				'empty_denies_access' => false,
				'requires_value'      => false,
			]
		);
		self::$rules[ $rule['id'] ] = $rule;
	}

	/**
	 * Whether an options-backed rule's stored value is malformed configuration
	 * rather than the absence of a constraint.
	 *
	 * Only for rules whose well-formed value is an array of option values — the
	 * ones registered with an options source, so `has_options` is true. Only
	 * `null`, `''` and `[]` mean "not configured" there. Every other non-array
	 * shape is a value nobody can interpret, and the rule callback must fail
	 * closed on it rather than read it as "no constraint". That deliberately
	 * includes the falsy scalars `0`, `'0'`, `0.0` and `false`, which an
	 * `empty()` check would wave through — a legacy free-text rule holding `0`
	 * is still a value an operator typed, not an unconfigured rule.
	 *
	 * The other two rule shapes must not call this: a boolean rule stores exactly
	 * `true`, and a free-text rule stores a string, both of which this reads as
	 * malformed. Their well-formed values are non-arrays by definition.
	 *
	 * @param mixed $value The stored rule value.
	 *
	 * @return bool
	 */
	public static function is_malformed_options_backed_value( mixed $value ): bool {
		return ! is_array( $value ) && null !== $value && '' !== $value;
	}

	/**
	 * Get all registered rules.
	 *
	 * @return array The registered rules.
	 */
	public static function get_registered_rules() {
		return self::$rules;
	}

	/**
	 * Register the default access rules.
	 */
	public static function register_default_rules() {
		$rules = [
			'subscription'      => [
				'name'          => __( 'Active subscription', 'newspack-plugin' ),
				'description'   => __( 'Requires an active subscription to selected products.', 'newspack-plugin' ),
				'options_query' => [ __CLASS__, 'query_subscription_products_options' ],
				'callback'      => [ __CLASS__, 'has_active_subscription' ],
			],
			'one_time_purchase' => [
				'name'              => __( 'One-time purchase', 'newspack-plugin' ),
				'description'       => __( 'Grants access for a set period (or forever) after purchasing selected one-time products.', 'newspack-plugin' ),
				'options_query'     => [ __CLASS__, 'query_one_time_purchase_products_options' ],
				'callback'          => [ __CLASS__, 'has_one_time_purchase' ],
				'default'           => [
					'product_ids'    => [],
					'duration_value' => 0,
					'duration_unit'  => 'forever',
				],
				'sanitize_callback' => [ __CLASS__, 'sanitize_one_time_purchase_value' ],
			],
			'email_domain'      => [
				'name'                => __( 'Whitelisted email domain', 'newspack-plugin' ),
				'description'         => __( 'Only allow readers with specific email domains.', 'newspack-plugin' ),
				'placeholder'         => __( 'example.com,another.com', 'newspack-plugin' ),
				'callback'            => [ __CLASS__, 'is_email_domain_whitelisted' ],
				'empty_grants_access' => true,
				'requires_value'      => true,
			],
			'reader_data'       => [
				'name'                => __( 'Reader data', 'newspack-plugin' ),
				'description'         => __( 'Set custom conditions based on reader data key/value pairs.', 'newspack-plugin' ),
				'callback'            => [ __CLASS__, 'has_reader_data' ],
				'empty_grants_access' => true,
				'requires_value'      => true,
				// The keys this rule can match, for the editor.
				'trusted_keys'        => Reader_Data_Trust::get_trusted_keys(),
			],
			'institution'       => [
				'name'               => __( 'Institutional access', 'newspack-plugin' ),
				'description'        => __( 'Grant access to readers from selected institutions.', 'newspack-plugin' ),
				'options_query'      => [ Institution::class, 'query_options' ],
				'callback'           => [ Institution::class, 'evaluate' ],
				'supports_anonymous' => true,
				'requires_value'     => true,
			],
		];

		foreach ( $rules as $id => $rule ) {
			self::register_rule( array_merge( $rule, [ 'id' => $id ] ) );
		}
	}

	/**
	 * Register the route the option pickers read from.
	 */
	public static function register_rest_routes(): void {
		register_rest_route(
			NEWSPACK_API_NAMESPACE,
			'/content-gate/access-rule-options/(?P<slug>[\w-]+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'api_get_rule_options' ],
				'permission_callback' => [ __CLASS__, 'api_can_read_rule_options' ],
				'args'                => [
					'search'   => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'include'  => [
						'type'     => 'array',
						'items'    => [ 'type' => [ 'integer', 'string' ] ],
						'default'  => [],
						'maxItems' => self::OPTIONS_MAX_PER_PAGE,
					],
					'per_page' => [
						'type'    => 'integer',
						'default' => self::OPTIONS_PER_PAGE,
						'minimum' => 1,
						'maximum' => self::OPTIONS_MAX_PER_PAGE,
					],
				],
			]
		);
	}

	/**
	 * Whether the current user may read a rule's options: anyone who is shown a picker,
	 * in the block editor's visibility panel or in the Access Control wizard.
	 *
	 * @return bool
	 */
	public static function api_can_read_rule_options(): bool {
		return current_user_can( Block_Visibility::CONFIGURE_CAPABILITY ) || current_user_can( Capabilities::MANAGE_ACCESS_CONTROL );
	}

	/**
	 * Answer a picker's request for a rule's options.
	 *
	 * With `include`, the options naming those stored values, selectable or not. A value
	 * left out of the answer is one the rule cannot name. Otherwise one page of the
	 * selectable options matching `search`, and whether there are more. A search that is
	 * a number also offers the option with that ID, first, so a publisher can reach an
	 * option by the ID its token shows.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function api_get_rule_options( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$rule  = self::$rules[ $request['slug'] ] ?? null;
		$query = $rule['options_query'] ?? null;
		if ( ! is_callable( $query ) ) {
			return new \WP_Error( 'invalid_access_rule_slug', __( 'Invalid access rule slug.', 'newspack-plugin' ), [ 'status' => 404 ] );
		}
		$get_options = function ( $args ) use ( $query, $request ) {
			/**
			 * Filters the options sent to the picker of an access rule that has an `options_query`.
			 *
			 * An option's `notice` is plain text, shown under the picker while the rule holds
			 * that option. Add to the options, but keep their number: a search asks for one more
			 * than it shows, to tell whether there are more.
			 *
			 * @param array[] $options The options, each with a value and a label.
			 * @param string  $slug    The rule slug.
			 */
			return array_values( (array) apply_filters( 'newspack_access_rule_options', (array) call_user_func( $query, $args ), $request['slug'] ) );
		};
		$by_values   = function ( $values ) use ( $get_options ) {
			return $get_options(
				[
					'search'   => '',
					'include'  => $values,
					'per_page' => count( $values ),
				]
			);
		};
		$include     = array_values( array_filter( (array) $request['include'], 'strlen' ) );
		if ( ! empty( $include ) ) {
			return rest_ensure_response(
				[
					'options'  => $by_values( $include ),
					'has_more' => false,
				]
			);
		}
		$search   = trim( (string) $request['search'] );
		$per_page = (int) $request['per_page'];
		$options  = $get_options(
			[
				'search'   => $search,
				'include'  => [],
				'per_page' => $per_page,
			]
		);
		if ( ctype_digit( $search ) ) {
			$by_id   = array_filter(
				$by_values( [ $search ] ),
				function ( $option ) {
					return false !== ( $option['selectable'] ?? true );
				}
			);
			$options = array_merge(
				$by_id,
				array_filter(
					$options,
					function ( $option ) use ( $search ) {
						return (string) $option['value'] !== $search;
					}
				)
			);
		}
		return rest_ensure_response(
			[
				'options'  => array_slice( $options, 0, $per_page ),
				'has_more' => count( $options ) > $per_page,
			]
		);
	}

	/**
	 * Get access rules.
	 *
	 * @return array The access rules.
	 */
	public static function get_access_rules() {
		return array_map(
			function( $rule ) {
				if ( ! empty( $rule['options'] ) && is_callable( $rule['options'] ) ) {
					$rule['options'] = call_user_func( $rule['options'] );
				}
				return $rule;
			},
			self::$rules
		);
	}

	/**
	 * Get the access rules with PHP callables stripped, for client-side payloads
	 * (wp_localize_script and similar).
	 *
	 * A rule with an `options_query` carries `has_remote_options` in place of the callable,
	 * which is what tells a picker to ask the options route.
	 *
	 * @return array The registered rules with resolved options and no callables.
	 */
	public static function get_access_rules_for_client() {
		return array_map(
			function( $rule ) {
				if ( ! empty( $rule['options_query'] ) ) {
					$rule['has_remote_options'] = true;
				}
				unset( $rule['callback'], $rule['sanitize_callback'], $rule['options_query'] );
				return $rule;
			},
			self::get_access_rules()
		);
	}

	/**
	 * Get the access rule by slug.
	 *
	 * @param string $slug Rule slug.
	 *
	 * @return array|null Rule config or null if not found.
	 */
	public static function get_rule( $slug ) {
		return self::$rules[ $slug ] ?? null;
	}

	/**
	 * Evaluate whether the given or current user can bypass the given access rule.
	 *
	 * @param string     $rule_slug Access rule slug.
	 * @param mixed      $args      Additional arguments for the access rule callback.
	 * @param int|null   $user_id   User ID. If not given, checks the current user.
	 * @param array|null $context   Optional evaluation context (e.g. the gate's
	 *                              custom_access settings relevant to rule callbacks,
	 *                              such as `payment_recovery_grace`). If null, the
	 *                              context already in place (set by evaluate_rules())
	 *                              is left untouched.
	 *
	 * @return bool
	 */
	public static function evaluate_rule( $rule_slug, $args = null, $user_id = null, $context = null ) {
		$rule = self::get_rule( $rule_slug );

		// Rule doesn't exist or lacks a callback function to execute, don't block access for it.
		if ( empty( $rule['callback'] ) ) {
			return true;
		}

		// If evaluating for the current user, they must be logged in (unless the rule supports anonymous evaluation).
		$user_id = $user_id ?? \get_current_user_id();
		if ( ! $user_id && empty( $rule['supports_anonymous'] ) ) {
			return false;
		}

		// Access rule must have a callable callback function.
		if ( ! is_callable( $rule['callback'] ) ) {
			return false;
		}

		// Context defaults differ on purpose between the two entry points: this
		// method is also the inner primitive invoked during a group evaluation,
		// so its null default means "inherit whatever context evaluate_rules()
		// already established" — while evaluate_rules() defaults to `[]`, always
		// establishing a fresh context so a caller that passes nothing gets the
		// rule callbacks' own defaults rather than a stale outer context.
		if ( null === $context ) {
			return call_user_func( $rule['callback'], $user_id, $args );
		}

		return self::with_evaluation_context(
			$context,
			function () use ( $rule, $user_id, $args ) {
				return call_user_func( $rule['callback'], $user_id, $args );
			}
		);
	}

	/**
	 * Run a callback with the given evaluation context in place, restoring the
	 * previous context afterwards.
	 *
	 * Use this to give rule callbacks a gate's settings when invoking them
	 * outside `evaluate_rule()` / `evaluate_rules()` — e.g. calling
	 * `has_active_subscription()` directly to attribute *why* a rule passed.
	 * Without it those calls silently fall back to the rule callbacks' own
	 * defaults instead of honoring the gate.
	 *
	 * @param array    $context  Evaluation context, as read by get_evaluation_context().
	 * @param callable $callback Callback to run.
	 *
	 * @return mixed The callback's return value.
	 */
	public static function with_evaluation_context( $context, $callback ) {
		$previous_context         = self::$evaluation_context;
		self::$evaluation_context = $context;
		try {
			// Rule callbacks are third-party-registerable; restoring in a finally
			// block guarantees a throwing callback can't leak this context into
			// later evaluations in the same request.
			return $callback();
		} finally {
			self::$evaluation_context = $previous_context;
		}
	}

	/**
	 * Get a value from the context of the evaluation currently in progress.
	 *
	 * @param string $key           Context key.
	 * @param mixed  $default_value Value to return when the key isn't part of the
	 *                              current context (or no evaluation is in progress).
	 *
	 * @return mixed
	 */
	public static function get_evaluation_context( $key, $default_value = null ) {
		return self::$evaluation_context[ $key ] ?? $default_value;
	}

	/**
	 * Determine whether the gate's custom_access rules grant access to an
	 * anonymous (logged-out) visitor.
	 *
	 * Only rules that (a) declare `supports_anonymous` and (b) have a populated
	 * `value` are considered. An unpopulated rule is treated as "not configured"
	 * rather than "matches everyone". How an evaluator itself reads an empty
	 * value varies by rule — `email_domain` returns true (no constraint), while
	 * `one_time_purchase` denies (unconfigured rules must never grant) — so this
	 * check deliberately does not delegate that decision to the evaluator, and a
	 * rule opting into `supports_anonymous` must not assume either reading.
	 *
	 * Groups containing any non-eligible rule are dropped (the AND-within-group
	 * semantics would force the group to fail for an anonymous visitor anyway,
	 * since non-anonymous rules return false for `user_id = 0`).
	 *
	 * @param array $access_rules Custom access rules in grouped or flat format.
	 *
	 * @return bool True if a populated, anonymous-capable rule grants access.
	 */
	public static function evaluate_anonymous_rules( $access_rules ) {
		// Listing markup is built once and served to every reader from a cache, so
		// a grant that reads the current request belongs to the visitor who warmed
		// the cache, and would be spent on everyone served after them. The one
		// anonymous-capable rule (`institution`) matches on IP once the visitor
		// carries the institutional-access cookie. The article page still honours
		// it.
		if ( Content_Gate::is_listing_context() ) {
			return false;
		}
		if ( empty( $access_rules ) ) {
			return false;
		}
		$eligible_groups = [];
		foreach ( self::normalize_rules( $access_rules ) as $group ) {
			if ( empty( $group ) || ! is_array( $group ) ) {
				continue;
			}
			$group_eligible = true;
			foreach ( $group as $rule ) {
				// `empty()` is acceptable for `value` while the only `supports_anonymous` rule
				// (`institution`) stores an array of post IDs — empty array means "no institutions
				// selected." If a future anonymous-capable rule uses a falsy-but-valid scalar (e.g.
				// `0`, `'0'`, `false`), tighten this check accordingly.
				if ( ! isset( $rule['slug'] ) || empty( $rule['value'] ) ) {
					$group_eligible = false;
					break;
				}
				$rule_def = self::get_rule( $rule['slug'] );
				if ( empty( $rule_def['supports_anonymous'] ) ) {
					$group_eligible = false;
					break;
				}
			}
			if ( $group_eligible ) {
				$eligible_groups[] = $group;
			}
		}
		if ( empty( $eligible_groups ) ) {
			return false;
		}
		return self::evaluate_rules( $eligible_groups, 0 );
	}

	/**
	 * Evaluate a gate's access rules for whoever is asking.
	 *
	 * The two evaluators are not interchangeable. For a registered rule they now
	 * agree: `evaluate_rule()` denies user 0 before reading the value unless the
	 * rule is `supports_anonymous`, and the only such rule — `institution` — denies
	 * on an empty value. What still differs is a rule the site does not register:
	 * `evaluate_rule()` returns true for a missing callback, and does so ahead of
	 * the anonymous check, so `evaluate_rules( …, 0 )` admits a logged-out visitor
	 * to a group whose only rule came from a switched-off integration. The same
	 * goes for the shapes neither the wizard nor the REST sanitizer produces and
	 * block attributes are never checked for — an empty group, a rule carrying no
	 * slug — which have no condition to fail and so read as satisfied.
	 * `evaluate_anonymous_rules()` drops all of those groups first.
	 *
	 * That leaves one deliberate asymmetry: an unregistered rule is skipped for a
	 * signed-in reader (a gate the publisher cannot see or edit must not deny
	 * everyone) and denies a logged-out visitor (an unevaluated condition must not
	 * stand in for registration). Both directions are chosen; neither is a bug to
	 * reconcile.
	 *
	 * Every surface gating content for both audiences goes through here, so one
	 * gate cannot answer differently depending on which surface asked.
	 *
	 * @param array $access_rules The gate's access rules.
	 * @param int   $user_id      Reader to evaluate for; 0 for a logged-out visitor.
	 * @param array $context      Optional. Evaluation context, applied only to the
	 *                            logged-in path — the anonymous one reaches no rule
	 *                            that reads it.
	 *
	 * @return bool Whether the visitor passes the rules.
	 */
	public static function evaluate_rules_for_visitor( $access_rules, $user_id, $context = [] ) {
		return $user_id
			? self::evaluate_rules( $access_rules, $user_id, $context )
			: self::evaluate_anonymous_rules( $access_rules );
	}

	/**
	 * Evaluate access rules with OR logic between groups and AND logic within groups.
	 *
	 * Rules structure: [ [ rule1, rule2 ], [ rule3, rule4 ] ]
	 * - Groups use OR logic: reader must pass at least one group
	 * - Rules within a group use AND logic: reader must pass all rules in the group
	 *
	 * @param array $access_rules The access rules (array of groups, each group is an array of rules).
	 * @param int   $user_id     Optional. User ID to evaluate rules for. Defaults to current user.
	 * @param array $context     Optional evaluation context made available to rule
	 *                           callbacks via get_evaluation_context() (e.g. the
	 *                           gate's `payment_recovery_grace` setting).
	 *
	 * @return bool True if access is granted, false if restricted.
	 */
	public static function evaluate_rules( $access_rules, $user_id = null, $context = [] ) {
		if ( empty( $access_rules ) ) {
			return true;
		}

		// Normalize legacy flat rules structure to grouped format.
		$access_rules = self::normalize_rules( $access_rules );

		return self::with_evaluation_context(
			$context,
			function () use ( $access_rules, $user_id ) {
				// Evaluate each group with OR logic - if any group passes, grant access.
				foreach ( $access_rules as $group ) {
					if ( self::evaluate_rules_group( $group, $user_id ) ) {
						return true;
					}
				}

				// No group passed - restrict access.
				return false;
			}
		);
	}

	/**
	 * Evaluate a single group of access rules with AND logic.
	 *
	 * @param array $group   Array of rules in the group.
	 * @param int   $user_id Optional. User ID to evaluate rules for. Defaults to current user.
	 *
	 * @return bool True if all rules in the group pass, false otherwise.
	 */
	private static function evaluate_rules_group( $group, $user_id = null ) {
		if ( empty( $group ) || ! is_array( $group ) ) {
			return true;
		}

		foreach ( $group as $rule ) {
			if ( ! isset( $rule['slug'] ) ) {
				continue;
			}
			if ( ! self::evaluate_rule( $rule['slug'], $rule['value'] ?? null, $user_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize access rules to grouped format.
	 *
	 * Converts flat rules [ rule1, rule2 ] to grouped format [ [ rule1 ], [ rule2 ] ],
	 * where each rule is its own group (OR logic). Already grouped rules are left as-is.
	 *
	 * @param array $access_rules The access rules.
	 *
	 * @return array Normalized access rules in grouped format.
	 */
	public static function normalize_rules( $access_rules ) {
		if ( empty( $access_rules ) ) {
			return [];
		}

		// Check if already in grouped format (array of arrays with rules).
		// A grouped format has arrays as first-level elements.
		// A flat format has rule objects (with 'slug' key) as first-level elements.
		$first_element = reset( $access_rules );
		if ( is_array( $first_element ) && ! isset( $first_element['slug'] ) ) {
			// Already in grouped format.
			return $access_rules;
		}

		// Convert flat format to OR logic: each rule becomes its own group.
		return array_map(
			function ( $rule ) {
				return [ $rule ];
			},
			$access_rules
		);
	}

	/**
	 * Answer the "Active subscription" picker: the subscription products matching a search,
	 * or the options naming the given IDs.
	 *
	 * Variations of a variable subscription are offered alongside their parent, because the
	 * rule evaluates them: `WC_Subscription::has_product()` matches a line item's
	 * `variation_id` as well as its `product_id`. Selecting the parent therefore grants
	 * access to subscribers of any of its variations, while selecting a single variation
	 * narrows the rule to that one — gating on the annual tier of a variable subscription
	 * but not the monthly, say. Without the variations offered, that narrower rule can be
	 * held by a gate (migrated data carries variation IDs) but never configured or read
	 * back in the editor.
	 *
	 * Unpublished products are offered too — `wc_get_products()` defaults to draft, pending,
	 * private and publish. Unlike institutions, whose options are published-only, a
	 * subscription to a product the publisher has since drafted still evaluates: the line
	 * item is what the rule matches, and it does not stop existing when the product is
	 * unpublished. Hiding those products would make the readers still paying for them
	 * ungateable. Variations narrow that set to publish and private, which is not a
	 * different policy but the same one: WooCommerce reads a variable product's children
	 * as `post_status IN ( 'publish', 'private' )`, so draft is not a state its own admin
	 * produces for a variation, and nothing can have been bought in it.
	 *
	 * Draft and pending products keep granting access, but their labels carry a status
	 * marker ("[draft]") so a publisher can tell them from the products they currently
	 * sell. Private products and variations are marked too ("[status: Private]"), so a
	 * hidden legacy tier reads apart from a current one of the same name.
	 *
	 * A search never offers a scheduled (`future`) or trashed product. An `include` request
	 * names one all the same, flagged `selectable => false`: a gate saved while the product
	 * was live still holds its ID, and the rule still matches subscriptions to it, so the
	 * picker keeps the product's name, marked with its status, in place of "not listed".
	 *
	 * @param array $args The request. See the `options_query` entry of `register_rule()`.
	 *
	 * @return array Array of [ 'label' => string, 'value' => int, 'ineligible'? => true, 'selectable'? => false ].
	 */
	public static function query_subscription_products_options( array $args = [] ): array {
		return self::query_product_options( [ 'subscription', 'variable-subscription' ], $args, [ __CLASS__, 'build_subscription_product_options' ], true );
	}

	/**
	 * Answer a product picker: the options for the products and variations matching a
	 * search, or for the given IDs.
	 *
	 * A search reads one page of products by name, in name order, and offers each with its
	 * variations. It also reads the variations whose own title or attribute summary holds
	 * the words typed, so "Annual" finds the annual tier of a product named "Membership".
	 * A product named exactly what was typed is offered first: in name order, "Pass" would
	 * sit behind every "Archive pass" and "Day pass", with nothing more to type to reach it.
	 *
	 * The words typed are matched as one phrase against names only. The picker filters the
	 * suggestions it is given by that same phrase, so an option found any other way — by a
	 * word in the product description, or by two words far apart — would be fetched and
	 * then hidden.
	 *
	 * Each read is capped at one more than the page, variations included, so the cost of a
	 * request does not grow with the number of variations a product has. A matched product's
	 * variations past that cap are still reached by the search on their own title, which
	 * WooCommerce generates as "Parent - Attribute".
	 *
	 * @param string[] $types             The product types the rule matches.
	 * @param array    $args              The request. See the `options_query` entry of `register_rule()`.
	 * @param callable $build             Builds the options for a list of products. Takes the
	 *                                    products, the variation statuses to read, and the
	 *                                    IDs of the variations to offer.
	 * @param bool     $names_unavailable Whether an `include` request also names scheduled and
	 *                                    trashed products, as options that are not selectable.
	 *
	 * @return array The options, parents followed by their variations.
	 */
	private static function query_product_options( array $types, array $args, callable $build, bool $names_unavailable ): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return [];
		}
		$is_include = ! empty( $args['include'] );
		$exact_ids  = [];
		if ( $is_include ) {
			$ids           = array_values( array_unique( array_filter( array_map( 'absint', (array) $args['include'] ) ) ) );
			$variation_ids = $ids;
		} else {
			$search = trim( (string) ( $args['search'] ?? '' ) );
			// One more than the page, so the route can tell there are more.
			$limit = max( 1, (int) ( $args['per_page'] ?? self::OPTIONS_PER_PAGE ) ) + 1;
			$query = [
				'type'    => $types,
				'limit'   => $limit,
				'orderby' => 'title',
				'order'   => 'ASC',
				'return'  => 'ids',
			];
			if ( '' === $search ) {
				$product_ids = \wc_get_products( $query );
			} else {
				$name_search = [
					's'              => $search,
					'sentence'       => true,
					'search_columns' => [ 'post_title' ],
				];
				// A search is a name, so a leading hyphen is part of it, not an exclusion.
				add_filter( 'wp_query_search_exclusion_prefix', '__return_false' );
				$product_ids = \wc_get_products( array_merge( $query, $name_search ) );
				$exact_ids   = \wc_get_products( array_merge( $query, [ 'title' => $search ] ) );
			}
			$product_ids   = array_values( array_unique( array_merge( $exact_ids, $product_ids ) ) );
			$variation_ids = empty( $product_ids ) ? [] : self::get_variation_ids(
				[
					'post_parent__in' => $product_ids,
					// The order they are offered in, so the cap cuts from the end.
					'orderby'         => [
						'post_parent__in' => 'ASC',
						'menu_order'      => 'ASC',
						'ID'              => 'ASC',
					],
				],
				$limit
			);
			if ( '' !== $search ) {
				$variable_ids = self::get_variable_product_ids( $types );
				if ( ! empty( $variable_ids ) ) {
					$variation_ids = array_values(
						array_unique(
							array_merge(
								$variation_ids,
								self::get_variation_ids(
									array_merge(
										$name_search,
										[
											'search_columns'  => [ 'post_title', 'post_excerpt' ],
											'post_parent__in' => $variable_ids,
										]
									),
									$limit
								)
							)
						)
					);
				}
				remove_filter( 'wp_query_search_exclusion_prefix', '__return_false' );
			}
			$ids = array_merge( $product_ids, $variation_ids );
		}
		if ( empty( $ids ) ) {
			return [];
		}
		$parents_query = [
			'type'    => $types,
			'include' => array_values( array_unique( array_merge( $ids, self::get_variation_parent_ids( $variation_ids ) ) ) ),
			'limit'   => -1,
			'orderby' => 'title',
			'order'   => 'ASC',
		];
		$options       = call_user_func( $build, \wc_get_products( $parents_query ), [ 'publish', 'private' ], $variation_ids );
		if ( $is_include && $names_unavailable ) {
			$unavailable = \wc_get_products( array_merge( $parents_query, [ 'status' => [ 'future', 'trash' ] ] ) );
			foreach (
				// WooCommerce trashes a variable product's variations along with it, so a trashed
				// parent's saved variation IDs can only be named by reading trashed variations.
				call_user_func( $build, $unavailable, [ 'publish', 'private', 'trash' ], $variation_ids ) as $option
			) {
				$option['selectable'] = false;
				$options[]            = $option;
			}
		}
		$wanted = array_flip( $ids );
		$exact  = array_flip( $exact_ids );
		$first  = [];
		$rest   = [];
		foreach ( $options as $option ) {
			if ( isset( $exact[ $option['value'] ] ) ) {
				$first[] = $option;
			} elseif ( isset( $wanted[ $option['value'] ] ) ) {
				$rest[] = $option;
			}
		}
		return array_merge( $first, $rest );
	}

	/**
	 * The IDs of the variable products among the given types.
	 *
	 * A search narrows its variation matches to these, which keeps another product type's
	 * variations from using up the places it reads. This is the one read that grows with
	 * the catalog, so it is kept until a post next changes.
	 *
	 * @param string[] $types The product types the rule matches.
	 *
	 * @return int[] The product IDs.
	 */
	private static function get_variable_product_ids( array $types ): array {
		$variable_types = array_values( array_intersect( $types, [ 'variable', 'variable-subscription' ] ) );
		if ( empty( $variable_types ) ) {
			return [];
		}
		$cache_key      = 'variable_product_ids:' . implode( ',', $variable_types ) . ':' . wp_cache_get_last_changed( 'posts' );
		$ids            = wp_cache_get( $cache_key, 'newspack_access_rule_options' );
		if ( ! is_array( $ids ) ) {
			$ids = \wc_get_products(
				[
					'type'   => $variable_types,
					'limit'  => -1,
					'return' => 'ids',
				]
			);
			wp_cache_set( $cache_key, $ids, 'newspack_access_rule_options', DAY_IN_SECONDS );
		}
		return $ids;
	}

	/**
	 * Read variation IDs for a product picker. Publish and private only: see
	 * `get_variation_posts()`.
	 *
	 * @param array $query The `WP_Query` arguments that pick the variations.
	 * @param int   $limit How many to read.
	 *
	 * @return int[] The variation IDs.
	 */
	private static function get_variation_ids( array $query, int $limit ): array {
		return \get_posts(
			array_merge(
				[
					'post_type'      => 'product_variation',
					'post_status'    => [ 'publish', 'private' ],
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
				],
				$query
			)
		);
	}

	/**
	 * The parent products of the variations among the given IDs.
	 *
	 * @param int[] $ids Product and variation IDs.
	 *
	 * @return int[] The parent IDs.
	 */
	private static function get_variation_parent_ids( array $ids ): array {
		if ( empty( $ids ) ) {
			return [];
		}
		$parents = \get_posts(
			[
				'post_type'      => 'product_variation',
				'post__in'       => $ids,
				'post_status'    => [ 'publish', 'private', 'trash' ],
				'posts_per_page' => count( $ids ),
				'orderby'        => 'none',
				'fields'         => 'id=>parent',
			]
		);
		return array_map( 'intval', array_values( $parents ) );
	}

	/**
	 * Build picker options for subscription products and their variations.
	 *
	 * A product whose status is outside `WooCommerce_Products::ELIGIBLE_PRODUCT_STATUSES`
	 * gets a status marker in its label and an `ineligible` flag, and so do its variations,
	 * since a variation can't be bought while its parent is unavailable. The flag is what
	 * the picker reads to warn that the entry still grants access. A private product's
	 * variations take its private marker the same way: WooCommerce leaves them published
	 * when the parent goes private, so without it a hidden tier would read like a current
	 * one of the same name. Under a published parent, a variation is labeled by its own
	 * status.
	 *
	 * @param \WC_Product[] $products           The subscription products.
	 * @param string[]      $variation_statuses Variation statuses to read. See `get_variation_posts()`.
	 * @param int[]         $variation_ids      The variations to offer, out of those the products have.
	 *
	 * @return array Array of [ 'label' => string, 'value' => int, 'ineligible'? => true ].
	 */
	private static function build_subscription_product_options( array $products, array $variation_statuses, array $variation_ids ): array {
		$variations_by_parent = self::get_variation_posts( $products, $variation_statuses, $variation_ids );
		$options              = [];
		foreach ( $products as $product ) {
			$status     = $product->get_status();
			$ineligible = ! in_array( $status, WooCommerce_Products::ELIGIBLE_PRODUCT_STATUSES, true );
			$entries    = [
				[
					'label'  => $product->get_name(),
					'value'  => $product->get_id(),
					'status' => $status,
				],
			];
			foreach ( $variations_by_parent[ $product->get_id() ] ?? [] as $variation ) {
				$entries[] = [
					'label'  => self::get_variation_option_label( $product->get_name(), $variation ),
					'value'  => $variation->ID,
					'status' => 'publish' === $status ? $variation->post_status : $status,
				];
			}
			foreach ( $entries as $entry ) {
				$entry['label'] = WooCommerce_Products::get_product_label_with_status( $entry['label'], $entry['status'] );
				unset( $entry['status'] );
				if ( $ineligible ) {
					$entry['ineligible'] = true;
				}
				$options[] = $entry;
			}
		}
		return $options;
	}

	/**
	 * Fetch the variation posts of the given variable products and variable subscriptions,
	 * keyed by parent ID.
	 *
	 * The post row carries everything a label needs — WooCommerce stores a variation's
	 * generated title in `post_title` and its attribute summary in `post_excerpt` — so this
	 * reads the posts directly rather than hydrating a `WC_Product` per variation.
	 * Hydrating would cost a full meta read, a parent re-read and two term lookups each.
	 *
	 * Publish and private is the whole set WooCommerce itself reads a variable product's
	 * children as, so it is every variation that can exist for a publisher to have sold.
	 * Private earns its place: a reader can hold a subscription to, or have bought, a
	 * variation the publisher has since hidden, and the rule still has to be able to name
	 * it. The one exception is a trashed parent, whose variations WooCommerce trashes with
	 * it; the label-only entries pass `trash` to name those.
	 *
	 * @param \WC_Product[] $products The products to collect variations for.
	 * @param string[]      $statuses Variation post statuses to read.
	 * @param int[]         $ids      The variations to read, out of those the products have.
	 *
	 * @return array<int, \WP_Post[]> Variation posts keyed by parent product ID.
	 */
	private static function get_variation_posts( array $products, array $statuses, array $ids ): array {
		$parent_ids = [];
		foreach ( $products as $product ) {
			if ( $product->is_type( [ 'variable', 'variable-subscription' ] ) ) {
				$parent_ids[] = $product->get_id();
			}
		}
		if ( empty( $parent_ids ) || empty( $ids ) ) {
			return [];
		}
		$variations = \get_posts(
			[
				'post_type'              => 'product_variation',
				'post_parent__in'        => $parent_ids,
				'post__in'               => $ids,
				'post_status'            => $statuses,
				'posts_per_page'         => count( $ids ),
				'orderby'                => [
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				],
				// Only the title, excerpt, ID, parent and status are read.
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		$by_parent = [];
		foreach ( $variations as $variation ) {
			$by_parent[ $variation->post_parent ][] = $variation;
		}
		return $by_parent;
	}

	/**
	 * Build the option label for a variation.
	 *
	 * WooCommerce generates a variation's title as "Parent - Attribute" and names it that
	 * way throughout its own admin, so that title is the label wherever it is usable. It is
	 * usable when it still opens with the parent's current name and adds something to it.
	 * Two things break that. WooCommerce drops the attribute suffix when the parent carries
	 * three or more attributes, or two or more where an attribute name is multi-word,
	 * leaving the variation titled exactly like its parent. And the title is generated at
	 * the variation's last save: `WC_Product_Variable_Data_Store_CPT::sync_variation_names()`
	 * rewrites it when the parent is renamed through the CRUD path, but an importer or a
	 * direct `wp_update_post()` leaves it on the old name.
	 *
	 * Either way the title stops telling a publisher which tier they are picking, so
	 * recover the attributes from the summary and pair them with the parent's current name.
	 * The summary spells out attribute names where the generated title omits them
	 * ("Term: Annual" rather than "Annual"); matching the generated style would mean
	 * hydrating the variation, which costs more than the fallback is worth.
	 *
	 * Labels need not be unique: the pickers render every option as `<name> (#<id>)` and
	 * resolve a token by the ID it carries, so two options sharing a name stay distinct.
	 * That ` (#<id>)` suffix is a parsing contract and stays fixed, but the separator
	 * joining a name to its attributes carries no such role, so it is translatable —
	 * WooCommerce makes its own equivalent filterable for the same reason.
	 *
	 * @param string   $parent_name The parent product's name.
	 * @param \WP_Post $variation   The variation post.
	 *
	 * @return string The option label.
	 */
	private static function get_variation_option_label( string $parent_name, \WP_Post $variation ): string {
		$title             = $variation->post_title;
		$names_this_parent = str_starts_with( $title, $parent_name ) && strlen( $title ) > strlen( $parent_name );
		if ( $names_this_parent || '' === $variation->post_excerpt ) {
			return $title;
		}
		return sprintf(
			/* translators: 1: variable product name, e.g. "Membership". 2: the variation's attribute summary, e.g. "Term: Annual". */
			__( '%1$s - %2$s', 'newspack-plugin' ),
			$parent_name,
			$variation->post_excerpt
		);
	}

	/**
	 * Whether the user has an active subscription for one of the given products.
	 * Also checks if the user is a member of a group subscription with the required products.
	 *
	 * Note: `$strict` only constrains the built-in ownership / group-membership checks.
	 * The `newspack_access_rules_has_active_subscription` filter is applied to every
	 * well-formed evaluation and its return value is the final result, so a third-party
	 * filter callback can grant access even when `$strict` is true. The one exception
	 * is a malformed `$product_ids`: malformed configuration fails closed before the
	 * filter runs, so a filter cannot grant access based on a value nobody can
	 * interpret. Filter authors should opt in to the 4th `$strict`
	 * arg (`accepted_args` >= 4) and respect it — e.g., short-circuit and return
	 * `$has_subscription` unchanged when `$strict` is true and the access claim isn't
	 * strictly an owned subscription. Otherwise callers using `$strict` to distinguish
	 * owner-vs-member access (e.g., `Content_Gate` source labels) may misclassify
	 * filter-granted access as local ownership.
	 *
	 * @param int   $user_id     User ID.
	 * @param mixed $product_ids Required product IDs — an array when well-formed
	 *                           (empty means any subscription qualifies); any other
	 *                           shape is treated as malformed and fails closed.
	 * @param bool  $strict      If true, only consider active subscriptions owned by $user_id (ignore group subscription memberships).
	 * @return bool
	 */
	public static function has_active_subscription( $user_id, $product_ids, $strict = false ) {
		// A value of the wrong shape (e.g. a free-text string saved before values
		// were validated) is malformed configuration, not the absence of a
		// constraint — fail closed, mirroring Institution::evaluate().
		if ( self::is_malformed_options_backed_value( $product_ids ) ) {
			return false;
		}

		$has_subscription = ! empty( self::get_active_subscription_ids( $user_id, $product_ids, $strict, 1 ) );

		/**
		 * Filters whether a user has an active subscription for the given products.
		 *
		 * @param bool  $has_subscription Whether the user has an active subscription.
		 * @param int   $user_id          User ID.
		 * @param array $product_ids      Required product IDs.
		 * @param bool  $strict           If true, only consider active subscriptions owned by $user_id (ignore group subscription memberships).
		 */
		return apply_filters( 'newspack_access_rules_has_active_subscription', $has_subscription, $user_id, $product_ids, $strict );
	}

	/**
	 * The listing behind has_active_subscription(). Keeping the rule and the
	 * report on one code path is what stops them disagreeing about statuses,
	 * payment-recovery grace, or gifting.
	 *
	 * A malformed $product_ids fails closed here as it does in the rule. The
	 * `newspack_access_rules_has_active_subscription` filter is not run, so
	 * access granted by a third party (e.g. a Newspack Network sibling site)
	 * has no ID in this list even though the rule passes.
	 *
	 * @param int   $user_id     User ID.
	 * @param mixed $product_ids Required product IDs; empty means any subscription qualifies.
	 * @param bool  $strict      If true, ignore group subscription memberships.
	 * @param int   $max_matches Stop after this many IDs; 0 for all.
	 * @return int[] Subscription IDs.
	 */
	public static function get_active_subscription_ids( $user_id, $product_ids, $strict = false, $max_matches = 0 ) {
		if ( self::is_malformed_options_backed_value( $product_ids ) ) {
			return [];
		}
		$product_ids = is_array( $product_ids ) ? $product_ids : [];

		// Whether on-hold subscriptions in payment recovery (failed-payment retry
		// window) still grant access. Controlled per-gate by the custom_access
		// `payment_recovery_grace` setting; defaults to ON so gates saved before
		// the setting existed — and evaluations outside a gate context — keep
		// paying readers' access while their payment is being retried.
		$payment_recovery_grace = (bool) self::get_evaluation_context( 'payment_recovery_grace', true );

		$ids = array_map( 'intval', WooCommerce_Connection::get_active_subscriptions_for_user( $user_id, $product_ids, $payment_recovery_grace ) );
		// A group's owner who gave up their seat pays for the group without reading through it.
		$ids = array_values( array_filter( $ids, fn( $id ) => ! Group_Subscription::is_seatless_owner( (int) $user_id, $id ) ) );
		if ( $max_matches > 0 && count( $ids ) >= $max_matches ) {
			return array_slice( array_values( array_unique( $ids ) ), 0, $max_matches );
		}

		// Group subscriptions the user is a member of.
		if ( ! $strict && function_exists( 'wcs_get_subscription' ) ) {
			foreach ( Group_Subscription::get_group_subscriptions_for_user( $user_id ) as $subscription ) {
				if ( ! $subscription ) {
					continue;
				}
				$grants_access = $subscription->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES )
					|| ( $payment_recovery_grace && WooCommerce_Connection::is_subscription_in_payment_recovery( $subscription ) );
				if ( ! $grants_access ) {
					continue;
				}
				// If no product filter, any active group subscription grants access.
				$has_product = empty( $product_ids );
				foreach ( $product_ids as $product_id ) {
					if ( $subscription->has_product( $product_id ) ) {
						$has_product = true;
						break;
					}
				}
				if ( ! $has_product ) {
					continue;
				}
				$ids[] = (int) $subscription->get_id();
				if ( $max_matches > 0 && count( array_unique( $ids ) ) >= $max_matches ) {
					break;
				}
			}
		}

		$ids = array_values( array_unique( $ids ) );
		return $max_matches > 0 ? array_slice( $ids, 0, $max_matches ) : $ids;
	}

	/**
	 * Answer the "One-time purchase" picker: the non-subscription products matching a
	 * search, or the options naming the given IDs.
	 *
	 * Variations of a variable product are offered after their parent, because the rule
	 * matches an order item's variation ID as well as its product ID: selecting the parent
	 * admits buyers of any variation, selecting a variation admits its buyers only. This
	 * describes this site's orders.
	 *
	 * Grouped products are left out: an order records the child products bought, never the
	 * group, so a rule naming one would match nobody. The children are offered themselves.
	 *
	 * @param array $args The request. See the `options_query` entry of `register_rule()`.
	 *
	 * @return array Product options as label/value pairs.
	 */
	public static function query_one_time_purchase_products_options( array $args = [] ): array {
		return self::query_product_options( [ 'simple', 'variable' ], $args, [ __CLASS__, 'build_one_time_purchase_product_options' ], false );
	}

	/**
	 * Build picker options for one-time products and their variations.
	 *
	 * @param \WC_Product[] $products           The products.
	 * @param string[]      $variation_statuses Variation statuses to read. See `get_variation_posts()`.
	 * @param int[]         $variation_ids      The variations to offer, out of those the products have.
	 *
	 * @return array Product options as label/value pairs.
	 */
	private static function build_one_time_purchase_product_options( array $products, array $variation_statuses, array $variation_ids ): array {
		$variations_by_parent = self::get_variation_posts( $products, $variation_statuses, $variation_ids );
		$options              = [];
		foreach ( $products as $product ) {
			$options[] = [
				'label' => $product->get_name(),
				'value' => $product->get_id(),
			];
			foreach ( $variations_by_parent[ $product->get_id() ] ?? [] as $variation ) {
				$options[] = [
					'label' => WooCommerce_Products::get_product_label_with_status(
						self::get_variation_option_label( $product->get_name(), $variation ),
						$variation->post_status
					),
					'value' => $variation->ID,
				];
			}
		}
		return $options;
	}

	/**
	 * Sanitize the one-time purchase rule value.
	 *
	 * An unrecognized or missing duration unit is preserved as an empty string so
	 * evaluation fails closed — malformed input must never widen a finite grant
	 * into a lifetime one.
	 *
	 * @param mixed $value Raw rule value.
	 *
	 * @return array Sanitized value with product_ids, duration_value, and duration_unit keys.
	 */
	public static function sanitize_one_time_purchase_value( $value ) {
		if ( ! is_array( $value ) ) {
			$value = [];
		}
		$duration_unit = $value['duration_unit'] ?? '';
		return [
			'product_ids'    => array_values( array_filter( array_map( 'absint', (array) ( $value['product_ids'] ?? [] ) ) ) ),
			'duration_value' => absint( $value['duration_value'] ?? 0 ),
			'duration_unit'  => in_array( $duration_unit, self::ONE_TIME_PURCHASE_DURATION_UNITS, true ) ? $duration_unit : '',
		];
	}

	/**
	 * Flush the request-scoped one-time purchase evaluation memo.
	 *
	 * Primarily for tests; in production the memo is per-request by nature.
	 */
	public static function flush_one_time_purchase_memo() {
		self::$one_time_purchase_memo        = [];
		self::$one_time_purchase_orders_memo = [];
	}

	/**
	 * Whether the user has purchased one of the given one-time (non-subscription)
	 * products within the rule's access duration.
	 *
	 * Only paid orders count (processing/completed via `wc_get_is_paid_statuses()`),
	 * so refunded, cancelled, failed, and pending orders never grant access. The
	 * order's creation date anchors the duration.
	 *
	 * Orders are matched by customer ID only, never by billing email. The account
	 * email is not proof of ownership of an order: matching on it would let a
	 * reader who sets their address to someone else's billing email inherit that
	 * person's purchases. Guest orders (no customer ID) therefore never grant
	 * access. That is not a flow Newspack supports: with Reader Activation on,
	 * guest checkout is disabled and every order is placed by a reader account.
	 * Guest orders from elsewhere (placed before Reader Activation, created by
	 * hand, imported) can be linked to the reader's account in WooCommerce.
	 *
	 * @param int   $user_id User ID.
	 * @param array $args {
	 *     Rule value.
	 *
	 *     @type int[]  $product_ids    Product IDs that grant access.
	 *     @type int    $duration_value Number of duration units access lasts after purchase.
	 *     @type string $duration_unit  One of 'days', 'months', or 'forever'.
	 * }
	 * @return bool
	 */
	public static function has_one_time_purchase( $user_id, $args ) {
		$value        = self::sanitize_one_time_purchase_value( $args );
		$has_purchase = false;

		if ( ! empty( $value['product_ids'] ) && function_exists( 'wc_get_orders' ) ) {
			$memo_key = $user_id . ':' . md5( wp_json_encode( $value ) );
			if ( isset( self::$one_time_purchase_memo[ $memo_key ] ) ) {
				$has_purchase = self::$one_time_purchase_memo[ $memo_key ];
			} else {
				$user_id = (int) $user_id;
				$cutoff  = self::get_one_time_purchase_cutoff( $value );
				if ( ! $user_id ) {
					// Fail closed with no identity to match a purchase against. Both
					// paths need this guard, for different reasons. The finite path:
					// an empty customer constraint is dropped by both WooCommerce
					// order stores, which would widen the lookup to every customer's
					// paid orders. The forever path: wc_customer_bought_product()
					// returns the value of the `woocommerce_pre_customer_bought_product`
					// filter verbatim whenever it is non-null, ahead of its own
					// identity check, so a third-party filter can answer truthy for
					// nobody in particular. Neither branch is redundant.
					$has_purchase = false;
				} elseif ( null === $cutoff && self::customer_bought_product_matches_id_only() ) {
					// Lifetime access: any paid order ever. wc_customer_bought_product()
					// is exhaustive across the customer's order history, runs SQL-side,
					// and is cached by WooCommerce with invalidation on order writes.
					// A null email keeps the match on the customer ID. It must not be
					// '': WooCommerce caches that call by the customer's order count,
					// which a status change leaves as it is, so a cancelled or refunded
					// order would keep granting access.
					foreach ( $value['product_ids'] as $product_id ) {
						if ( \wc_customer_bought_product( null, $user_id, $product_id ) ) {
							$has_purchase = true;
							break;
						}
					}
				} elseif ( false !== $cutoff ) {
					// Finite duration, or lifetime on a WooCommerce that would match
					// wc_customer_bought_product() on the account email.
					$has_purchase = self::customer_bought_product_after( $user_id, $value['product_ids'], $cutoff );
				}
				// A false cutoff is a misconfigured duration and fails closed.
				self::$one_time_purchase_memo[ $memo_key ] = $has_purchase;
			}
		}

		/**
		 * Filters whether a user has a qualifying one-time purchase for the given rule value.
		 *
		 * @param bool  $has_purchase Whether the user has a qualifying purchase.
		 * @param int   $user_id      User ID.
		 * @param array $value        Sanitized rule value (product_ids, duration_value, duration_unit).
		 */
		return apply_filters( 'newspack_access_rules_has_one_time_purchase', $has_purchase, $user_id, $value );
	}

	/**
	 * The point in time a one-time purchase rule's orders must postdate.
	 *
	 * One cutoff shared by every order, so a single order query answers the rule.
	 * Months are counted on the calendar in the site timezone. When the earlier month
	 * has no such date, the cutoff is the end of that month, so a pass whose end date
	 * doesn't exist lasts through the last day of the month.
	 *
	 * The cutoff must never step back as time passes, or access that ended would resume.
	 *
	 * Shared by the rule, its listing, and the premium newsletter lapse sweep so
	 * they cannot drift. get_one_time_purchase_end() is its inverse, and
	 * newspack-network's Content_Gate\Access carries a copy; change them together.
	 *
	 * @internal Public for Premium_Newsletters; not an API for other plugins.
	 *
	 * @param array    $value Sanitized rule value.
	 * @param int|null $now   Unix timestamp to measure back from; null for now.
	 * @return int|null|false Unix timestamp; null for lifetime access (no cutoff);
	 *                        false for a misconfigured duration, which grants nothing.
	 */
	public static function get_one_time_purchase_cutoff( $value, $now = null ) {
		if ( 'forever' === $value['duration_unit'] ) {
			return null;
		}
		if ( ! in_array( $value['duration_unit'], [ 'days', 'months' ], true ) || $value['duration_value'] <= 0 ) {
			return false;
		}
		$now = $now ?? time();
		if ( 'days' === $value['duration_unit'] ) {
			return $now - $value['duration_value'] * DAY_IN_SECONDS;
		}
		// Held inside the target day, because the cutoff itself is already denied.
		[ $cutoff, $next_day ] = self::shift_by_months( $now, -$value['duration_value'] );
		return min( $cutoff, $next_day - 1 );
	}

	/**
	 * When a one-time purchase's access ends under a rule: the first moment
	 * get_one_time_purchase_cutoff() reaches the purchase.
	 *
	 * For months that is the same local date and time N months later, or the end of that
	 * month when it has no such date.
	 *
	 * @internal Public for My_Account_One_Time_Access; not an API for other plugins.
	 *
	 * @param array $value     Sanitized rule value.
	 * @param int   $purchased When the order was created, as a Unix timestamp.
	 * @return int|null|false Unix timestamp; null for lifetime access; false for a
	 *                        misconfigured duration, which grants nothing.
	 */
	public static function get_one_time_purchase_end( $value, $purchased ) {
		if ( 'forever' === $value['duration_unit'] ) {
			return null;
		}
		if ( ! in_array( $value['duration_unit'], [ 'days', 'months' ], true ) || $value['duration_value'] <= 0 ) {
			return false;
		}
		if ( 'days' === $value['duration_unit'] ) {
			return $purchased + $value['duration_value'] * DAY_IN_SECONDS;
		}
		return self::shift_by_months( $purchased, $value['duration_value'] )[0];
	}

	/**
	 * Move a timestamp by whole months on the site's calendar.
	 *
	 * Dates are worked out in UTC and each local midnight is built from its date, so a
	 * clock change at midnight can't push a day boundary into the next day. The time of
	 * day is the seconds elapsed since midnight: on a day when the clocks change it can
	 * read up to an hour off, but later moments never land before earlier ones.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @param int $months    Months to move by; negative to move back.
	 * @return int[] The moved timestamp, and the start of the day after the target day.
	 *               When the target month has no such date, its last day is the target
	 *               and both are the start of the day after it.
	 */
	private static function shift_by_months( $timestamp, $months ) {
		$timezone     = wp_timezone();
		$get_midnight = fn( $date ) => ( new \DateTimeImmutable( $date->format( 'Y-m-d' ) . ' 00:00:00', $timezone ) )->getTimestamp();
		$local        = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone );
		// A thousand years at most, so the year stays in the range a date string can hold.
		$months       = max( -12000, min( 12000, $months ) );
		$target_month = ( new \DateTimeImmutable( $local->format( 'Y-m-01' ), new \DateTimeZone( 'UTC' ) ) )->modify( $months . ' months' );
		$day          = (int) $local->format( 'j' );
		$last_day     = (int) $target_month->format( 't' );
		$target_day   = $target_month->modify( '+' . ( min( $day, $last_day ) - 1 ) . ' days' );
		$next_day     = $get_midnight( $target_day->modify( '+1 day' ) );
		if ( $day > $last_day ) {
			return [ $next_day, $next_day ];
		}
		return [ min( $next_day, $get_midnight( $target_day ) + $timestamp - $get_midnight( $local ) ), $next_day ];
	}

	/**
	 * Paid orders that satisfy a one-time purchase rule for the user; the
	 * listing behind has_one_time_purchase().
	 *
	 * The rule answers a lifetime duration through wc_customer_bought_product(),
	 * which is SQL-side and cached; this has to walk the order store to name the
	 * orders, so a lifetime rule walks the whole history. Callers pass a $limit
	 * for that reason, and the result is memoized for the request.
	 *
	 * The `newspack_access_rules_has_one_time_purchase` filter is not run, so
	 * access granted by a third party has no order here.
	 *
	 * @param int   $user_id User ID.
	 * @param array $args    Rule value, as accepted by has_one_time_purchase().
	 * @param int   $limit   Stop after this many orders; 0 for all.
	 * @return int[] Order IDs, newest first.
	 */
	public static function get_one_time_purchase_order_ids( $user_id, $args, $limit = 0 ) {
		$value = self::sanitize_one_time_purchase_value( $args );
		if ( empty( $value['product_ids'] ) || ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}
		$memo_key = $user_id . ':' . md5( wp_json_encode( $value ) ) . ':' . (int) $limit;
		if ( isset( self::$one_time_purchase_orders_memo[ $memo_key ] ) ) {
			return self::$one_time_purchase_orders_memo[ $memo_key ];
		}
		$user_id   = (int) $user_id;
		$cutoff    = self::get_one_time_purchase_cutoff( $value );
		$order_ids = [];
		if ( $user_id && false !== $cutoff ) {
			$order_ids = array_map(
				function ( $order ) {
					return (int) $order->get_id();
				},
				self::get_paid_orders_with_products( [ $user_id ], $value['product_ids'], $cutoff, (int) $limit )
			);
		}
		self::$one_time_purchase_orders_memo[ $memo_key ] = $order_ids;
		return $order_ids;
	}

	/**
	 * Whether the user has a paid order containing one of the given products,
	 * created after the given cutoff timestamp.
	 *
	 * @param int      $user_id     Non-zero user ID.
	 * @param int[]    $product_ids Product IDs to look for.
	 * @param int|null $cutoff      Unix timestamp orders must be created after, or
	 *                              null for the customer's whole order history.
	 *
	 * @return bool
	 */
	private static function customer_bought_product_after( $user_id, $product_ids, $cutoff ) {
		return ! empty( self::get_paid_orders_with_products( [ $user_id ], $product_ids, $cutoff, 1 ) );
	}

	/**
	 * Whether wc_customer_bought_product() matches on the customer ID alone when
	 * given no email.
	 *
	 * Before WooCommerce 10.8 it also matched the billing email against the
	 * account email it looked up from the user ID, which is the identity
	 * has_one_time_purchase() must not trust. On those versions the lifetime
	 * check walks the order store instead.
	 *
	 * @return bool
	 */
	private static function customer_bought_product_matches_id_only() {
		if ( null !== self::$customer_bought_product_matches_id_only ) {
			return self::$customer_bought_product_matches_id_only;
		}
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '10.8.0', '>=' );
	}

	/**
	 * Overrides the WooCommerce version check above when not null. Tests set it
	 * to exercise both lifetime paths.
	 *
	 * @var bool|null
	 */
	private static $customer_bought_product_matches_id_only = null;

	/**
	 * Orders are fetched in pages of this many. Tests shrink it to exercise the walk.
	 *
	 * @var int
	 */
	private static $paid_orders_page_size = 50;

	/**
	 * The walk gives up after this many pages even if the store keeps answering.
	 * A filter on `woocommerce_order_query_args` that pins `limit` or ignores
	 * `page` would otherwise hand back the same rows forever, and this runs on
	 * front-end requests through has_one_time_purchase(). Fifty pages of fifty
	 * covers 2,500 paid orders for one customer before the walk returns what it
	 * has collected.
	 *
	 * @var int
	 */
	const PAID_ORDERS_MAX_PAGES = 50;

	/**
	 * The customer's paid orders containing one of the given products, newest
	 * first, optionally limited to orders created after a cutoff timestamp.
	 *
	 * A null $cutoff walks the whole history. On the front end that happens in
	 * the fallback for an older WooCommerce (see
	 * customer_bought_product_matches_id_only()) and in the My Account listing
	 * of one-time purchases, which always reads it whole and caps the walk with
	 * $max_matches. Callers pass user IDs only: a string in `customer`
	 * would match billing emails, which has_one_time_purchase() does not trust.
	 * `date ID` is the sort key because `date` alone is not unique: same-second
	 * orders (imports, batch renewals) could straddle a page boundary and be
	 * skipped or repeated.
	 *
	 * @internal Public so My Account lists a reader's one-time purchases from the
	 *           orders the rule counts; not an API for other plugins.
	 *
	 * @param int[]    $customer    Non-empty list of user IDs to match. Callers must
	 *                              reject an empty list: both
	 *                              WooCommerce order stores drop an empty `customer`
	 *                              constraint and return every customer's orders.
	 * @param int[]    $product_ids Product IDs to look for.
	 * @param int|null $cutoff      Unix timestamp orders must be created after, or
	 *                              null for the customer's whole order history.
	 * @param int      $max_matches Stop after this many matching orders; 0 for all.
	 *
	 * @return \WC_Order[] Matching orders, newest first.
	 */
	public static function get_paid_orders_with_products( $customer, $product_ids, $cutoff, $max_matches = 0 ) {
		$paid_statuses = function_exists( 'wc_get_is_paid_statuses' ) ? \wc_get_is_paid_statuses() : [ 'processing', 'completed' ];
		$page_size     = max( 1, (int) self::$paid_orders_page_size );
		$query         = [
			'customer' => $customer,
			'status'   => $paid_statuses,
			'orderby'  => 'date ID',
			'order'    => 'DESC',
			'limit'    => $page_size,
			'return'   => 'objects',
		];
		if ( null !== $cutoff ) {
			$query['date_created'] = '>' . $cutoff;
		}
		$matches = [];
		for ( $page = 1; $page <= self::PAID_ORDERS_MAX_PAGES; $page++ ) {
			$query['page'] = $page;
			$orders        = \wc_get_orders( $query );
			foreach ( $orders as $order ) {
				if ( self::order_has_product( $order, $product_ids ) ) {
					$matches[] = $order;
					if ( $max_matches > 0 && count( $matches ) >= $max_matches ) {
						return $matches;
					}
				}
			}
			if ( count( $orders ) < $page_size ) {
				break;
			}
		}
		return $matches;
	}

	/**
	 * Whether an order has a line item for one of the given products, matching
	 * on the variation ID as well as the parent product ID.
	 *
	 * @internal Public so Premium_Newsletters matches orders the way the rule
	 *           does; not an API for other plugins.
	 *
	 * @param \WC_Order $order       Order.
	 * @param int[]     $product_ids Product IDs to look for.
	 * @return bool
	 */
	public static function order_has_product( $order, $product_ids ) {
		foreach ( $order->get_items() as $item ) {
			$item_product_id   = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
			$item_variation_id = method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0;
			if ( in_array( $item_product_id, $product_ids, true ) || ( $item_variation_id && in_array( $item_variation_id, $product_ids, true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an email address sits on one of the given domains.
	 *
	 * This is the domain comparison alone. It says nothing about whether the reader has
	 * verified the address, which {@see self::is_email_domain_whitelisted()} requires
	 * before granting access — so a caller that needs the match itself, rather than the
	 * access decision built on it, uses this directly.
	 *
	 * @param string $email   Email address.
	 * @param string $domains Comma- or newline-delimited list of domains.
	 * @return bool
	 */
	public static function email_matches_domains( $email, $domains ) {
		if ( empty( $email ) || empty( $domains ) ) {
			return false;
		}
		$domains      = str_replace( PHP_EOL, ',', $domains );
		$domains      = explode( ',', $domains );
		$domains      = array_map( 'trim', $domains );
		$domains      = array_map( 'strtolower', $domains );
		$email_domain = strtolower( substr( $email, strrpos( $email, '@' ) + 1 ) );
		return in_array( $email_domain, $domains, true );
	}

	/**
	 * Whether the user’s email address contains one of the given domains.
	 *
	 * @param int    $user_id User ID.
	 * @param string $domains Comma-delimited list of domains.
	 * @return bool
	 */
	public static function is_email_domain_whitelisted( $user_id, $domains ) {
		// If no domains are specified, allow access.
		if ( empty( $domains ) ) {
			return true;
		}
		$user = \get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		$email = $user->data->user_email;
		if ( ! $email ) {
			return false;
		}
		if ( ! self::is_verification_satisfied( $user ) ) {
			return false;
		}
		return self::email_matches_domains( $email, $domains );
	}

	/**
	 * Whether the reader satisfies the email-domain rule's verification requirement.
	 *
	 * Normally that means the reader has verified their address. During a hypothetical
	 * evaluation opened by {@see self::with_assumed_verification()} it is also satisfied
	 * for the one reader that evaluation is about, so a caller can ask "would this gate
	 * grant access if this reader verified?" without relaxing the rule for a real
	 * access decision.
	 *
	 * @param \WP_User $user The user being evaluated.
	 * @return bool
	 */
	private static function is_verification_satisfied( $user ) {
		if ( self::is_verification_assumed_for( $user->ID ) ) {
			return true;
		}
		return false !== Reader_Activation::is_reader_verified( $user );
	}

	/**
	 * Whether a hypothetical evaluation is currently treating this reader as verified.
	 *
	 * For the other places a gate decides access on verification. Those read the stored
	 * state directly, and a hypothetical that only reached the email-domain rule would
	 * answer "still restricted" for a gate whose registration wall the same act of
	 * verifying would also satisfy — suppressing the prompt on exactly the
	 * configuration it is for.
	 *
	 * @param int $user_id The reader being evaluated.
	 *
	 * @return bool
	 */
	public static function is_verification_assumed_for( $user_id ) {
		return (bool) self::$assumed_verified_user_id && (int) $user_id === self::$assumed_verified_user_id;
	}

	/**
	 * Run a callback with one reader treated as verified by the email-domain rule.
	 *
	 * The return value is a hypothetical, never an access decision. Nothing about the
	 * reader's stored verification state changes, and the flag is cleared before the
	 * call returns.
	 *
	 * Two constraints on callers, because the flag is process-wide for the callback's
	 * duration and the callback runs rule callbacks that third parties can register:
	 * nothing computed inside may be cached anywhere that outlives the call, and no
	 * value returned from it may be used to grant access. Either one turns a
	 * hypothetical into a real answer — which is the hole the email-domain rule's
	 * verification requirement exists to close.
	 *
	 * The first constraint is enforced for the one memo the replay is known to reach:
	 * `Institution`'s per-request matching cache is cleared on the way out, so a name
	 * map computed under the assumption is recomputed for real by whatever reads it
	 * next (GA4 access labels, ESP contact metadata). A callback that memoises
	 * elsewhere is still the caller's responsibility, and can tell it is inside a
	 * hypothetical via {@see self::is_verification_assumed_for()}.
	 *
	 * @param int      $user_id  The reader to treat as verified.
	 * @param callable $callback Callback to run.
	 *
	 * @return mixed The callback's return value.
	 */
	public static function with_assumed_verification( $user_id, $callback ) {
		$previous                       = self::$assumed_verified_user_id;
		self::$assumed_verified_user_id = (int) $user_id;
		try {
			return $callback();
		} finally {
			self::$assumed_verified_user_id = $previous;
			Institution::reset_matching_cache();
		}
	}

	/**
	 * Determine reader data key-values the reader must have.
	 *
	 * Only trusted (server-managed) keys holding a value the server wrote can
	 * match; any other key, or a malformed item, fails the rule.
	 *
	 * @param int    $user_id User ID.
	 * @param string $data    Key-value pairs separate by semicolon.
	 *
	 * @return bool Whether the reader has the required data.
	 */
	public static function has_reader_data( $user_id, $data ) {
		if ( empty( $data ) ) {
			return true;
		}
		$items = array_filter( array_map( 'trim', explode( ';', (string) $data ) ), 'strlen' );
		foreach ( $items as $item ) {
			// Split on the first `=` only, so a value may itself contain one.
			$pair = explode( '=', $item, 2 );
			if ( 2 !== count( $pair ) ) {
				return false;
			}
			$key = trim( $pair[0] );
			if ( '' === $key ) {
				return false;
			}
			$stored = Reader_Data_Trust::get_trusted_value( (int) $user_id, $key );
			if ( null === $stored || ! Reader_Data_Trust::values_match( $stored, trim( $pair[1] ) ) ) {
				return false;
			}
		}
		return true;
	}
}
Access_Rules::init();
