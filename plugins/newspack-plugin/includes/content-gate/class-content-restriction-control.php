<?php
/**
 * Newspack Content Restriction Control
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Newsletters\Subscription_Lists;

/**
 * Main class.
 */
class Content_Restriction_Control {
	/**
	 * Map of post IDs to gate IDs.
	 *
	 * @var int[]
	 */
	private static $post_gate_id_map = [];

	/**
	 * Map of post IDs to gate layout IDs.
	 *
	 * @var int[]
	 */
	private static $post_gate_layout_id_map = [];

	/**
	 * Request-scoped cache of the gates that apply to a post, keyed by post ID.
	 * The gate set a post matches depends only on the post and the (request-stable)
	 * gate configuration, so it is safe to memoise for the request lifetime. Caches
	 * the empty (no-gates) result too, which matters for the Premium Newsletters
	 * cron loop that evaluates the same post for many readers.
	 *
	 * @var array<int,array>
	 */
	private static $post_gates_map = [];

	/**
	 * Request-scoped cache of a hierarchical term's descendant IDs, keyed by
	 * "{taxonomy}:{term_id}". The term hierarchy is request-stable, so this avoids
	 * re-walking the tree across content rules and across get_post_gates() calls.
	 *
	 * @var array<string,int[]>
	 */
	private static $term_descendants_map = [];

	/**
	 * Request-scoped cache of the gate covering the archive page being viewed,
	 * keyed by user ID. Kept apart from the post-keyed maps above, so an archive
	 * verdict can never be read back as a post's. Holds `null` for a reader the
	 * archive is open to.
	 *
	 * @var array<int,array|null>
	 */
	private static $archive_gate_map = [];

	/**
	 * Post meta key for exempting a post from access control restrictions.
	 *
	 * @var string
	 */
	const IS_EXEMPT_META_KEY = 'newspack_content_restriction_is_exempt';

	/**
	 * Post meta key WooCommerce Memberships uses to force a post public.
	 *
	 * @var string
	 */
	const WC_FORCE_PUBLIC_META_KEY = '_wc_memberships_force_public';

	/**
	 * Initialize hooks and filters.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_action( 'init', [ __CLASS__, 'register_meta_guards' ] );
		add_filter( 'newspack_is_post_restricted', [ __CLASS__, 'is_post_restricted' ], 10, 2 );
		add_filter( 'newspack_post_has_restrictions', [ __CLASS__, 'post_has_restrictions' ], 10, 2 );
		// Priority 20 so the fallback wins over the meta key's registered default.
		add_filter( 'default_post_metadata', [ __CLASS__, 'filter_default_exemption_meta' ], 20, 4 );
		add_filter( 'is_protected_meta', [ __CLASS__, 'protect_exemption_meta' ], 10, 3 );
	}

	/**
	 * Whether the post is covered by content gating rules, regardless of the
	 * current user's own access. The user-agnostic counterpart of
	 * is_post_restricted(), consumed e.g. by integrations that must advertise
	 * a post as gated (Google Extended Access' isAccessibleForFree schema).
	 *
	 * @param bool $has_restrictions Whether the post has restrictions.
	 * @param int  $post_id          Post ID.
	 *
	 * @return bool
	 */
	public static function post_has_restrictions( $has_restrictions, $post_id = null ) {
		// Don't apply our restriction strategy if Woo Memberships is active.
		if ( Memberships::is_active() ) {
			return $has_restrictions;
		}

		// Gating stands down rather than half-working ({@see Content_Gate::is_gating_active()}),
		// so a post is not advertised as gated while Access Control enforces nothing. Mirrors
		// the same stand-down in is_post_restricted().
		if ( ! Content_Gate::is_gating_active() ) {
			return $has_restrictions;
		}

		$post_id = $post_id ? $post_id : get_the_ID();

		// An exempt post is never gated, regardless of an incoming value.
		if ( $post_id && get_post_meta( $post_id, self::IS_EXEMPT_META_KEY, true ) ) {
			return false;
		}

		// Pass through a restriction another callback already determined.
		if ( $has_restrictions ) {
			return $has_restrictions;
		}

		if ( ! $post_id ) {
			return false;
		}

		return ! empty( self::get_post_gates( $post_id ) );
	}

	/**
	 * Get the post types that can be restricted.
	 */
	public static function get_available_post_types() {
		$available_post_types = array_values(
			array_map(
				function( $post_type ) {
					return [
						'value' => $post_type->name,
						'label' => $post_type->label,
					];
				},
				get_post_types(
					[
						'public'       => true,
						'show_in_rest' => true,
						'_builtin'     => false,
					],
					'objects'
				)
			)
		);

		return apply_filters(
			'newspack_content_gate_supported_post_types',
			array_merge(
				[
					[
						'value' => 'post',
						'label' => 'Posts',
					],
					[
						'value' => 'page',
						'label' => 'Pages',
					],
				],
				$available_post_types
			)
		);
	}

	/**
	 * Get the taxonomies that can be restricted.
	 * By default, this includes all public taxonomies that apply to available post types.
	 *
	 * @return array Array of taxonomies.
	 */
	public static function get_available_taxonomies() {
		$available_taxonomies = [
			[
				'slug'        => 'category',
				'label'       => 'Categories',
				'description' => __( 'Content within specific categories.', 'newspack-plugin' ),
			],
			[
				'slug'        => 'post_tag',
				'label'       => 'Tags',
				'description' => __( 'Content labeled with certain tags.', 'newspack-plugin' ),
			],
		];

		return apply_filters(
			'newspack_content_gate_supported_taxonomies',
			$available_taxonomies
		);
	}

	/**
	 * Get the post types whose archive page can be gated.
	 *
	 * Nothing is offered unless a plugin adds its post type with the
	 * `newspack_content_gate_supported_archive_post_types` filter. Only registered
	 * post types that have an archive page are kept.
	 *
	 * @return array[] List of `[ 'value' => post type slug, 'label' => name ]`.
	 */
	public static function get_available_archive_post_types() {
		/**
		 * Filters the post types whose archive page a content gate can restrict.
		 *
		 * The gate editor offers an archive page only once its post type can be ticked under
		 * the Post types rule, so a post type has to be in get_available_post_types() too.
		 *
		 * @param string[] $post_types Post type slugs. Empty by default.
		 */
		$post_types = apply_filters( 'newspack_content_gate_supported_archive_post_types', [] );
		$available  = [];
		foreach ( is_array( $post_types ) ? $post_types : [] as $post_type ) {
			if ( ! is_string( $post_type ) ) {
				continue;
			}
			$object = \get_post_type_object( $post_type );
			if ( ! $object || empty( $object->has_archive ) ) {
				continue;
			}
			$available[] = [
				'value' => $post_type,
				'label' => $object->labels->name,
			];
		}
		return $available;
	}

	/**
	 * Get post gates.
	 *
	 * Returns the matching gates in Content_Gate::get_gates() priority order. Callers
	 * rely on this order to find the gate that decides access (is_post_restricted(),
	 * Site Kit attribution, the email verification prompt), so a change here that
	 * reorders the list changes who gets in.
	 *
	 * @param int $post_id Optional post ID.
	 *
	 * @return array Array of post gates.
	 */
	public static function get_post_gates( $post_id = null ) {
		$post_id = $post_id ?? \get_the_ID();
		if ( ! $post_id ) {
			return [];
		}
		if ( array_key_exists( $post_id, self::$post_gates_map ) ) {
			return self::$post_gates_map[ $post_id ];
		}
		$is_newsletter = false;
		if ( class_exists( 'Newspack\Newsletters\Subscription_Lists' ) && Subscription_Lists::CPT && get_post_type( $post_id ) === Subscription_Lists::CPT ) {
			$is_newsletter = true;
		}

		$gates = Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', $is_newsletter );
		if ( empty( $gates ) ) {
			self::$post_gates_map[ $post_id ] = [];
			return self::$post_gates_map[ $post_id ];
		}

		$post_gates = [];
		foreach ( $gates as $gate ) {
			if ( 'publish' !== $gate['status'] ) {
				continue;
			}

			// Skip gates that have neither registration nor custom access active.
			if ( empty( $gate['registration']['active'] ) && empty( $gate['custom_access']['active'] ) ) {
				continue;
			}

			$content_rules = $gate['content_rules'];

			// Inclusion override: if this post ID is listed in any specific_posts rule
			// for this gate, the gate applies regardless of other rules.
			$specific_match = false;
			foreach ( $content_rules as $content_rule ) {
				if ( 'specific_posts' === $content_rule['slug']
					&& ! empty( $content_rule['value'] )
					&& in_array( (int) $post_id, array_map( 'intval', (array) $content_rule['value'] ), true )
				) {
					$specific_match = true;
					break;
				}
			}
			if ( $specific_match ) {
				$post_gates[] = $gate;
				continue;
			}

			// Exclusion rules are always-applied carve-outs: content matching an
			// exclusion is never gated, regardless of the match mode. The match mode
			// (default AND) only governs how inclusion rules combine. A gate with no
			// inclusion rules applies to everything that isn't carved out.
			$match                 = 'any' === ( $gate['content_rules_match'] ?? 'all' ) ? 'any' : 'all';
			$has_non_specific_rule = false;
			$has_inclusion_rule    = false;
			$inclusion_satisfied   = 'all' === $match; // AND starts satisfied; OR needs a hit.
			$is_excluded           = false;
			foreach ( $content_rules as $content_rule ) {
				if ( 'specific_posts' === $content_rule['slug'] ) {
					// Override-only; already evaluated above.
					continue;
				}
				$has_non_specific_rule = true;
				$matches               = self::rule_matches_post( $content_rule, $post_id );
				$is_exclusion          = isset( $content_rule['exclusion'] ) && $content_rule['exclusion'];

				if ( $is_exclusion ) {
					// rule_matches_post() returns false for an exclusion when the post
					// IS in the excluded set; such a post is carved out entirely.
					if ( ! $matches ) {
						$is_excluded = true;
						break;
					}
					continue; // A non-applying exclusion neither gates nor carves out.
				}

				// Inclusion rule: fold into the AND/OR combination.
				$has_inclusion_rule = true;
				if ( 'all' === $match ) {
					if ( ! $matches ) {
						$inclusion_satisfied = false;
					}
				} elseif ( $matches ) {
					$inclusion_satisfied = true;
				}
			}

			// If the gate ONLY had a specific_posts rule and we got here, the override
			// didn't match — don't include this gate.
			if ( ! $has_non_specific_rule ) {
				continue;
			}

			// Carved out by an exclusion rule — never gated, regardless of match mode.
			if ( $is_excluded ) {
				continue;
			}

			// With inclusion rules present, the post must satisfy their combination.
			if ( $has_inclusion_rule && ! $inclusion_satisfied ) {
				continue;
			}

			$post_gates[] = $gate;
		}
		self::$post_gates_map[ $post_id ] = $post_gates;
		return $post_gates;
	}

	/**
	 * Whether a single (non specific_posts) content rule matches the post.
	 *
	 * @param array $content_rule Rule with 'slug', 'value', optional 'exclusion'.
	 * @param int   $post_id      Post ID.
	 *
	 * @return bool
	 */
	private static function rule_matches_post( $content_rule, $post_id ) {
		$is_exclusion = isset( $content_rule['exclusion'] ) && $content_rule['exclusion'];

		if ( 'post_types' === $content_rule['slug'] ) {
			$in = in_array( get_post_type( $post_id ), $content_rule['value'], true );
			return $is_exclusion ? ! $in : $in;
		}

		if ( 'newsletters' === $content_rule['slug'] ) {
			return Content_Rules::is_all_lists_rule( $content_rule ) || in_array( $post_id, array_map( 'intval', $content_rule['value'] ), true );
		}

		if ( Content_Rules::PUBLISHED_AGE_RULE === $content_rule['slug'] ) {
			return Content_Rules::post_matches_published_age( $content_rule['value'], $post_id );
		}

		$taxonomy = get_taxonomy( $content_rule['slug'] );
		if ( ! $taxonomy ) {
			return false;
		}
		$terms = wp_get_post_terms( $post_id, $content_rule['slug'], [ 'fields' => 'ids' ] );
		if ( is_wp_error( $terms ) ) {
			return false;
		}
		if ( ! $is_exclusion && ! $terms ) {
			return false;
		}
		$target_terms = self::expand_hierarchical_terms( (array) $content_rule['value'], $taxonomy );
		$overlap      = ! empty( array_intersect( $terms, $target_terms ) );
		return $is_exclusion ? ! $overlap : $overlap;
	}

	/**
	 * Expand a set of taxonomy term IDs to include descendant terms when the
	 * taxonomy is hierarchical.
	 *
	 * A content rule targeting a parent term should also match content assigned
	 * only to that term's descendants, mirroring WooCommerce Memberships' cascade
	 * behavior. Expansion happens at evaluation time so newly-added child terms
	 * are covered without re-saving the rule. Non-hierarchical taxonomies (e.g.
	 * tags) have no descendants and are returned as integer-cast IDs unchanged.
	 *
	 * Descendant lookups are memoised per (taxonomy, term) for the request so the
	 * tree is walked at most once per term, even across many rules and posts (e.g.
	 * the Premium Newsletters cron loop).
	 *
	 * Public because the gate migration has to decide coverage the same way this
	 * evaluator decides access: a second expansion kept in step by hand would let the
	 * two disagree about what a rule gates, and the migration would then merge, or
	 * refuse to merge, on a reading the site never applies.
	 *
	 * The memo is request-scoped and nothing invalidates it on a term edit, which is
	 * right for a web request and wrong for a process that outlives one. A caller that
	 * changes the term hierarchy mid-run — an importer, a taxonomy remap — calls
	 * {@see flush_term_descendants_memo()} before expanding again, or it will decide
	 * access from the tree as it stood before its own edits.
	 *
	 * @param array        $term_ids Term IDs from a content rule's value (may be stored as strings).
	 * @param \WP_Taxonomy $taxonomy Taxonomy object the term IDs belong to.
	 *
	 * @return int[] De-duplicated term IDs including descendants.
	 */
	public static function expand_hierarchical_terms( array $term_ids, \WP_Taxonomy $taxonomy ): array {
		$term_ids = array_map( 'intval', $term_ids );
		if ( ! $taxonomy->hierarchical ) {
			return $term_ids;
		}
		$expanded = $term_ids;
		foreach ( $term_ids as $term_id ) {
			$cache_key = $taxonomy->name . ':' . $term_id;
			if ( ! isset( self::$term_descendants_map[ $cache_key ] ) ) {
				$children = get_term_children( $term_id, $taxonomy->name );
				self::$term_descendants_map[ $cache_key ] = is_wp_error( $children ) ? [] : array_map( 'intval', $children );
			}
			$expanded = array_merge( $expanded, self::$term_descendants_map[ $cache_key ] );
		}
		return array_values( array_unique( $expanded ) );
	}

	/**
	 * Discard the request-scoped descendant memo.
	 *
	 * {@see expand_hierarchical_terms()} is public, so the memo is reachable from
	 * outside this class and has to be discardable from there too. In a web request
	 * the term hierarchy does not change under the memo and this is never needed;
	 * a long-lived CLI process that edits terms, and the test suite, are the callers.
	 *
	 * @return void
	 */
	public static function flush_term_descendants_memo() {
		self::$term_descendants_map = [];
	}

	/**
	 * Whether the post is restricted for the current user.
	 *
	 * Gates compose first-match: of the gates whose content rules match the post,
	 * the one with the highest priority (lowest number, see Content_Gate::get_gates())
	 * decides alone. A reader it admits is admitted, and a reader it refuses is
	 * refused and shown its layout; no lower gate is consulted either way, unless
	 * the gate has no layout to show that reader and is passed over. That lets
	 * a publisher open a free section inside a paid one by ranking a registration
	 * wall on the free section above the paywall on its parent (NPPD-2289).
	 *
	 * @param bool     $is_post_restricted Whether the post is restricted for the current or given user.
	 * @param int      $post_id            Post ID.
	 * @param int|null $user_id            Optional user ID to check access for.
	 *
	 * @return bool
	 */
	public static function is_post_restricted( $is_post_restricted, $post_id = null, $user_id = null ) {
		// Don't apply our restriction strategy if Woo Memberships is active.
		if ( Memberships::is_active() ) {
			return $is_post_restricted;
		}

		// Gating stands down rather than half-working ({@see Content_Gate::is_gating_active()}).
		//
		// Passes the incoming value through rather than returning false, so this decides
		// only whether *our* gates restrict and never overrides a verdict another
		// callback already reached. At this position the two are equivalent — the
		// Memberships early return above has already fired, and the only other callbacks
		// either lower the value (`Newsletters_Access::filter_post_restricted`, a bypass)
		// or run later and win regardless (`Gate_Preview::filter_is_post_restricted` at
		// PHP_INT_MAX, which still forces a preview restricted so a publisher can see the
		// gate they are editing). Pass-through is the safer default to keep as new
		// callbacks are added.
		if ( ! Content_Gate::is_gating_active() ) {
			return $is_post_restricted;
		}

		// Return early if this post is exempt from access control restrictions.
		if ( $post_id && get_post_meta( $post_id, self::IS_EXEMPT_META_KEY, true ) ) {
			return false;
		}

		// Return early if the post is already restricted for the current user.
		if ( $is_post_restricted ) {
			return $is_post_restricted;
		}

		$user_id = $user_id ?? get_current_user_id();

		// If no gates apply to this post, nothing can restrict it. Checked before
		// the capability check below: user_can() fans out to other plugins'
		// user_has_cap filters and can be expensive, and an empty gate set returns
		// false regardless of the user's caps, so the outcome is identical either way.
		$post_gates = self::get_post_gates( $post_id );
		if ( empty( $post_gates ) ) {
			return false;
		}

		// Don't restrict this post for users who can edit it, nor any post for an
		// account Access Control never restricts.
		if ( ( ! empty( $post_id ) && user_can( $user_id, 'edit_post', $post_id ) ) || Content_Gate::should_skip_access_checks( $user_id ) ) {
			return false;
		}

		// Return if the post gate has already been determined.
		$memo_key = self::get_gate_memo_key( $post_id, $user_id );
		if ( ! empty( self::$post_gate_id_map[ $memo_key ] ) ) {
			return true;
		}

		// get_post_gates() keeps the priority order from get_gates(). A gate that refuses
		// the reader with no layout to show them is passed over, so the next gate decides.
		foreach ( $post_gates as $gate ) {
			$verdict = self::evaluate_gate( $gate, $user_id );
			if ( ! $verdict['restricted'] ) {
				return false;
			}
			if ( $verdict['gate_layout_id'] ) {
				self::$post_gate_id_map[ $memo_key ]        = $gate['id'];
				self::$post_gate_layout_id_map[ $memo_key ] = $verdict['gate_layout_id'];
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether one gate's walls (registration, then paid access) refuse a reader.
	 *
	 * This is the per-gate verdict {@see self::is_post_restricted()} reaches for each
	 * gate on a post. It is public so that a rule keyed on "passes gate X" rather than
	 * on a post, such as {@see Comment_Restriction}, answers exactly as gated content
	 * would for the same reader.
	 *
	 * @param array $gate    Gate data from {@see Content_Gate::get_gate()}.
	 * @param int   $user_id Reader to evaluate for; 0 for a logged-out visitor.
	 *
	 * @return array {
	 *     @type bool            $restricted     Whether the gate refuses the reader.
	 *     @type int|string|null $gate_layout_id The layout to show a refused reader;
	 *                                           empty when the gate has none.
	 * }
	 */
	public static function evaluate_gate( $gate, $user_id ) {
		$gate_layout_id = null;
		$is_restricted  = false;
		// Tracks the anonymous-bypass result so the same custom_access rules don't get
		// evaluated twice in the second pass below. Stays null for non-anonymous calls.
		$anonymous_bypass_passed = null;

		// If registration mode is active.
		if ( ! empty( $gate['registration']['active'] ) ) {
			// Check if user is logged in.
			if ( $user_id === 0 ) {
				// Anonymous visitors can still pass via the gate's custom_access rules if they
				// match a populated rule with `supports_anonymous` (currently only `institution`).
				// A visitor who counts as paying doesn't need to register first, so this skips
				// both walls. A rule left with no value names no condition, so it cannot be
				// what lets a visitor past the registration wall.
				//
				// Inside a listing this bypass yields nothing:
				// evaluate_anonymous_rules() declines there, because its one rule
				// answers from the current request and a listing is built once for
				// everyone. {@see Content_Gate::is_withheld_outside_article()}.
				$anonymous_bypass_passed = ! empty( $gate['custom_access']['active'] )
					&& Access_Rules::evaluate_anonymous_rules( $gate['custom_access']['access_rules'] ?? [] );
				if ( $anonymous_bypass_passed ) {
					$is_restricted = false;
				} elseif ( Access_Rules::evaluate_anonymous_rules( $gate['registration']['access_rules'] ?? [] ) ) {
					// Registered access's own rules let the visitor count as registered, which
					// is all they skip: paid access still applies, and the paid check above
					// has already refused them (NPPD-2310).
					$is_restricted = ! empty( $gate['custom_access']['active'] ) && ! empty( $gate['custom_access']['access_rules'] );
					if ( $is_restricted ) {
						$gate_layout_id = $gate['custom_access']['gate_layout_id'] ?? $gate['id'];
					}
				} else {
					$is_restricted  = true;
					$gate_layout_id = $gate['registration']['gate_layout_id'] ?? $gate['id'];
				}
			} elseif ( ! empty( $gate['registration']['require_verification'] ) ) {
				// Check if email verification is required. A hypothetical evaluation
				// asking what this reader would see if they verified has to be answered
				// here too, or a gate that both walls registration behind verification
				// and grants by email domain reports itself still restricting for a
				// reader whose one act of verifying would satisfy both.
				if ( ! Content_Gate::is_email_verification_met( (int) $user_id ) && ! Access_Rules::is_verification_assumed_for( (int) $user_id ) ) {
					$is_restricted  = true;
					$gate_layout_id = $gate['registration']['gate_layout_id'] ?? $gate['id'];
				}
			}
		}

		// If custom_access mode is active and we didn't already evaluate it above for an anonymous bypass.
		if ( ! $is_restricted && null === $anonymous_bypass_passed && ! empty( $gate['custom_access']['active'] ) ) {
			$access_rules = $gate['custom_access']['access_rules'] ?? [];
			$rule_context = [ 'payment_recovery_grace' => $gate['custom_access']['payment_recovery_grace'] ?? true ];
			if ( ! empty( $access_rules ) && ! Access_Rules::evaluate_rules_for_visitor( $access_rules, $user_id, $rule_context ) ) {
				$is_restricted  = true;
				$gate_layout_id = $gate['custom_access']['gate_layout_id'] ?? $gate['id'];
			}
		}

		return [
			'restricted'     => $is_restricted,
			'gate_layout_id' => $is_restricted ? $gate_layout_id : null,
		];
	}

	/**
	 * The gate that covers the post type archive page being viewed, for a reader.
	 *
	 * The archive counterpart of {@see self::is_post_restricted()}, with its reader
	 * guards (Memberships, gating switched on, accounts that skip access checks) and
	 * its first-match rule: of the published gates whose archive rules name this
	 * archive, the highest-priority one decides alone. Archive rules are separate
	 * from content rules, so a gate covers an archive only when a publisher has
	 * opted that archive in.
	 *
	 * An archive gate is a hard wall: metering doesn't apply, and the archive's
	 * feed isn't gated.
	 *
	 * @param int|null $user_id Reader to check. Defaults to the current user.
	 *
	 * @return array|null {
	 *     The gate that refuses the reader, or null when the archive is open to them.
	 *
	 *     @type int $gate_id        Gate ID.
	 *     @type int $gate_layout_id The layout to show the reader.
	 * }
	 */
	public static function get_archive_gate( ?int $user_id = null ): ?array {
		// Cheap, so they run on every call rather than from the memo. That keeps the
		// memo to archive pages: a call made before the main query is parsed, when
		// nothing looks like an archive yet, can't leave a stale null behind.
		if ( Memberships::is_active() || ! Content_Gate::is_gating_active() || ! is_post_type_archive() || is_feed() ) {
			return null;
		}

		$user_id = $user_id ?? get_current_user_id();
		if ( ! array_key_exists( $user_id, self::$archive_gate_map ) ) {
			self::$archive_gate_map[ $user_id ] = self::resolve_archive_gate( $user_id );
		}
		return self::$archive_gate_map[ $user_id ];
	}

	/**
	 * Find the gate that refuses a reader on the post type archive being viewed.
	 *
	 * @param int $user_id Reader to check; 0 for a logged-out visitor.
	 *
	 * @return array|null See {@see self::get_archive_gate()}.
	 */
	private static function resolve_archive_gate( int $user_id ): ?array {
		if ( Content_Gate::should_skip_access_checks( $user_id ) ) {
			return null;
		}

		$post_types = (array) get_query_var( 'post_type' );
		foreach ( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish' ) as $gate ) {
			if ( empty( $gate['registration']['active'] ) && empty( $gate['custom_access']['active'] ) ) {
				continue;
			}
			if ( ! Content_Rules::gate_matches_archive( $gate['archive_rules'] ?? [], $post_types ) ) {
				continue;
			}
			// As in is_post_restricted(): a gate that admits the reader decides, and
			// one that refuses them with no layout to show is passed over.
			$verdict = self::evaluate_gate( $gate, $user_id );
			if ( ! $verdict['restricted'] ) {
				return null;
			}
			if ( $verdict['gate_layout_id'] ) {
				return [
					'gate_id'        => (int) $gate['id'],
					'gate_layout_id' => (int) $verdict['gate_layout_id'],
				];
			}
		}
		return null;
	}

	/**
	 * Get the current gate post ID for the current user.
	 *
	 * Looks up the cache entry written by the most recent is_post_restricted()
	 * call for the current user. Calls made for a *different* user (e.g.
	 * queue workers, REST callbacks iterating over readers) write to their
	 * own cache slot and do not surface here.
	 *
	 * @param int $post_id Post ID. If not given, uses the current post ID.
	 *
	 * @return int|false
	 */
	public static function get_gate_post_id( $post_id = null ) {
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return false;
		}
		if ( is_singular() ) {
			$post_id = $post_id ? $post_id : get_queried_object_id();
		}
		if ( ! $post_id ) {
			return false;
		}
		$memo_key = self::get_gate_memo_key( $post_id, get_current_user_id() );
		if ( ! empty( self::$post_gate_id_map[ $memo_key ] ) ) {
			return self::$post_gate_id_map[ $memo_key ];
		}
		return false;
	}

	/**
	 * Get the current gate layout ID for the current user.
	 *
	 * Looks up the cache entry written by the most recent is_post_restricted()
	 * call for the current user. Calls made for a *different* user (e.g.
	 * queue workers, REST callbacks iterating over readers) write to their
	 * own cache slot and do not surface here.
	 *
	 * @param int      $post_id Post ID. If not given, uses the current post ID.
	 * @param int|null $user_id Reader to look the entry up for. Defaults to the
	 *                          current user. Pass 0 to read the anonymous entry,
	 *                          which is what a surface serving one copy of its
	 *                          markup to every reader needs
	 *                          ({@see Content_Gate::is_withheld_outside_article()}).
	 *
	 * @return int|false
	 */
	public static function get_gate_layout_id( $post_id = null, $user_id = null ) {
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return false;
		}
		if ( is_singular() ) {
			$post_id = $post_id ? $post_id : get_queried_object_id();
		}
		if ( ! $post_id ) {
			return false;
		}
		$memo_key = self::get_gate_memo_key( $post_id, $user_id ?? get_current_user_id() );
		if ( ! empty( self::$post_gate_layout_id_map[ $memo_key ] ) ) {
			return self::$post_gate_layout_id_map[ $memo_key ];
		}
		return false;
	}

	/**
	 * Key the resolved gate and layout are memoised under.
	 *
	 * A listing and an article page both ask as user 0 and do not get the
	 * same answer: a listing declines the anonymous bypass, so a gate that lets an
	 * on-campus visitor through on the article page still restricts in a listing.
	 * The narrower verdict therefore needs a narrower key, or the first surface to
	 * ask answers for the second — and the reader entitled to the post meets the
	 * gate on the article page for the rest of the request.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id Reader the verdict was reached for.
	 *
	 * @return string
	 */
	private static function get_gate_memo_key( $post_id, $user_id ) {
		return $post_id . '_' . $user_id . ( Content_Gate::is_listing_context() ? '_listing' : '' );
	}

	/**
	 * Run a callback without this request's resolved gate, then put it back.
	 *
	 * `is_post_restricted()` memoises which gate denied a post for a user, and
	 * short-circuits to `true` on a second call once that entry exists. A caller
	 * asking a hypothetical question — "would this post still be restricted if
	 * something about the reader changed?" — therefore has to start from an
	 * unresolved state, and must not leave the hypothetical's answer behind as the
	 * request's real gate: `Content_Gate::get_gate_post_id()` and
	 * `get_gate_layout_id()` read those maps to decide what renders. The same goes
	 * for the gate `get_archive_gate()` remembers for an archive page.
	 *
	 * @param callable $callback Callback to run.
	 *
	 * @return mixed The callback's return value.
	 */
	public static function with_gate_resolution_isolated( $callback ) {
		$gate_ids      = self::$post_gate_id_map;
		$layout_ids    = self::$post_gate_layout_id_map;
		$archive_gates = self::$archive_gate_map;

		self::$post_gate_id_map        = [];
		self::$post_gate_layout_id_map = [];
		self::$archive_gate_map        = [];
		try {
			return $callback();
		} finally {
			self::$post_gate_id_map        = $gate_ids;
			self::$post_gate_layout_id_map = $layout_ids;
			self::$archive_gate_map        = $archive_gates;
		}
	}

	/**
	 * Whether the current user may toggle the content-gate exemption meta, and set
	 * the post's own time window for published-age rules.
	 *
	 * Single source of truth for the exemption's write capability, shared by
	 * the meta's register_meta() auth_callback and the REST strip guard so the
	 * two cannot drift — the strip is defined as the inverse of what the field
	 * authorizes rather than a re-derivation of the same literal. If the
	 * capability ever becomes filterable, both stay in lockstep.
	 *
	 * @return bool
	 */
	public static function current_user_can_edit_exemption() {
		return current_user_can( 'edit_others_posts' );
	}

	/**
	 * Keep the exemption out of the block editor's Custom Fields panel.
	 *
	 * The panel posts the value each field had when the editor loaded, after the
	 * post itself saves. Left unprotected, that stale value overwrites whatever the
	 * toggle just saved. Protected meta is neither listed in the panel nor written
	 * from its form, while the toggle's REST save still answers to the auth_callback
	 * registered in register_meta().
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $meta_key     Meta key.
	 * @param string $meta_type    Object type the meta belongs to.
	 * @return bool
	 */
	public static function protect_exemption_meta( $is_protected, $meta_key, $meta_type ) {
		if ( 'post' === $meta_type && self::IS_EXEMPT_META_KEY === $meta_key ) {
			return true;
		}
		return $is_protected;
	}

	/**
	 * Treat a post WooCommerce Memberships forced public as exempt from access control,
	 * when no exemption of our own is recorded for it.
	 *
	 * Keeps posts a publisher exempted under Memberships readable once a migrated
	 * site's gates start enforcing. An exemption recorded here wins for as long as it
	 * is recorded, including a falsy one -- which is why this answers the default
	 * rather than the read: the default is only consulted when no row exists.
	 *
	 * Answers keyed reads only, so a whole-object meta read will not carry the key.
	 *
	 * @param mixed  $value    Default value to return.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key being read.
	 * @param bool   $single   Whether a single value was requested.
	 *
	 * @return mixed
	 */
	public static function filter_default_exemption_meta( $value, $post_id, $meta_key, $single ) {
		if ( self::IS_EXEMPT_META_KEY !== $meta_key || ! Content_Gate::is_newspack_feature_enabled() ) {
			return $value;
		}

		// Matches core's own default-metadata guard.
		if ( wp_installing() ) {
			return $value;
		}

		// Memberships stores 'yes' or 'no', and 'no' is a truthy string.
		if ( 'yes' !== get_post_meta( $post_id, self::WC_FORCE_PUBLIC_META_KEY, true ) ) {
			return $value;
		}

		// Only where the exemption is registered, so an inferred one always has a
		// toggle to see it and the save guards behind it.
		if ( ! registered_meta_key_exists( 'post', self::IS_EXEMPT_META_KEY, get_post_type( $post_id ) ) ) {
			return $value;
		}

		/**
		 * Filters whether a Memberships force-public flag stands in for a missing
		 * exemption. Turning it off re-gates every post whose exemption was only
		 * inferred, so record those exemptions first.
		 *
		 * @param bool $respect Whether to honor the Memberships flag. Default true.
		 * @param int  $post_id Post ID.
		 */
		if ( ! apply_filters( 'newspack_content_gate_respect_memberships_force_public', true, $post_id ) ) {
			return $value;
		}

		return $single ? true : [ true ];
	}

	/**
	 * Drop an exemption the editor is only echoing back at us.
	 *
	 * The block editor reads every meta value from REST and returns the whole set
	 * whenever any one of them is edited, so without this a value this class
	 * synthesized would be saved as a real row by nothing more than opening a post
	 * and saving it. That row would then outlive the Memberships flag it came from
	 * and ignore the opt-out filter, quietly making the exemption permanent.
	 *
	 * An explicit falsy value is left alone: that one is a decision, and recording
	 * it is what makes turning the toggle off stick. A post being created has no
	 * ID yet and nothing to inherit from, so it is skipped.
	 *
	 * @param stdClass|WP_Error $prepared_post Prepared post object (returned unchanged).
	 * @param WP_REST_Request   $request       Incoming request.
	 * @return stdClass|WP_Error
	 */
	public static function strip_inherited_exempt_meta( $prepared_post, $request ) {
		$meta = $request['meta'];
		if ( ! is_array( $meta ) || empty( $meta[ self::IS_EXEMPT_META_KEY ] ) ) {
			return $prepared_post;
		}

		$post_id = isset( $prepared_post->ID ) ? (int) $prepared_post->ID : 0;
		if ( ! $post_id || metadata_exists( 'post', $post_id, self::IS_EXEMPT_META_KEY ) ) {
			return $prepared_post;
		}

		// Ask the fallback itself, so the two can't drift apart.
		if ( true !== self::filter_default_exemption_meta( false, $post_id, self::IS_EXEMPT_META_KEY, true ) ) {
			return $prepared_post;
		}

		unset( $meta[ self::IS_EXEMPT_META_KEY ] );
		$request['meta'] = $meta;
		return $prepared_post;
	}

	/**
	 * Register post meta for the exemption flag and the post's own time window.
	 */
	public static function register_meta() {
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}
		$post_types = array_column( (array) self::get_available_post_types(), 'value' );
		foreach ( $post_types as $post_type ) {
			\register_meta(
				'post',
				self::IS_EXEMPT_META_KEY,
				[
					'object_subtype' => $post_type,
					'show_in_rest'   => true,
					'type'           => 'boolean',
					'default'        => false,
					'single'         => true,
					'auth_callback'  => [ __CLASS__, 'current_user_can_edit_exemption' ],
				]
			);
			\register_meta(
				'post',
				Content_Rules::AGE_OVERRIDE_META_KEY,
				[
					'object_subtype' => $post_type,
					'show_in_rest'   => [
						'schema' => [
							'type'                 => 'object',
							// No minimum: a count being retyped must not fail the post save. A count
							// below 1 is stored and ignored, so the gate's own duration applies.
							'properties'           => [
								'duration_value' => [
									'type' => 'integer',
								],
								'duration_unit'  => [
									'type' => 'string',
									'enum' => Content_Rules::AGE_UNITS,
								],
							],
							'additionalProperties' => false,
						],
					],
					'type'           => 'object',
					'single'         => true,
					'auth_callback'  => [ __CLASS__, 'current_user_can_edit_exemption' ],
				]
			);
		}
	}

	/**
	 * Register the REST guards that keep the exemption and time-window meta out of
	 * saves that should not carry them: one for a user who cannot toggle them, one
	 * for an exemption this class inferred rather than a person choosing it, and one
	 * for an empty time window the editor only echoes back. Registered
	 * unconditionally — independent of whether the meta itself is registered —
	 * so their lifetime never depends on when the content-gate feature flag
	 * resolves. Both are harmless no-ops when the key is absent from the request.
	 */
	public static function register_meta_guards() {
		$post_types = array_column( (array) self::get_available_post_types(), 'value' );
		foreach ( $post_types as $post_type ) {
			\add_filter( "rest_pre_insert_{$post_type}", [ __CLASS__, 'strip_unauthorized_exempt_meta' ], 10, 2 );
			\add_filter( "rest_pre_insert_{$post_type}", [ __CLASS__, 'strip_inherited_exempt_meta' ], 10, 2 );
			\add_filter( "rest_pre_insert_{$post_type}", [ __CLASS__, 'drop_empty_age_override_meta' ], 10, 2 );
		}
	}

	/**
	 * Turn an echoed empty time window into a delete.
	 *
	 * REST reads an unset object meta as `[]`, and the block editor sends it back with every
	 * meta edit, so without this each such save would store an empty row on a post that never
	 * set a time window. A delete is a no-op when no row exists.
	 *
	 * @param stdClass|WP_Error $prepared_post Prepared post object (returned unchanged).
	 * @param WP_REST_Request   $request       Incoming request.
	 * @return stdClass|WP_Error
	 */
	public static function drop_empty_age_override_meta( $prepared_post, $request ) {
		$meta = $request['meta'];
		if ( is_array( $meta ) && isset( $meta[ Content_Rules::AGE_OVERRIDE_META_KEY ] ) && [] === $meta[ Content_Rules::AGE_OVERRIDE_META_KEY ] ) {
			$meta[ Content_Rules::AGE_OVERRIDE_META_KEY ] = null;
			$request['meta']                               = $meta;
		}
		return $prepared_post;
	}

	/**
	 * Remove the exemption and age-override meta from an incoming REST save when
	 * the current user cannot set them, so a stray ride-along (Members / Custom Fields /
	 * third-party) is silently ignored instead of 403-ing the whole save.
	 *
	 * Note: `WP_REST_Request` returns array params by value, so the key must be
	 * removed on a local copy and reassigned — `unset( $request['meta'][ $k ] )`
	 * is a no-op ("indirect modification of overloaded element").
	 *
	 * @param stdClass        $prepared_post Prepared post object (returned unchanged).
	 * @param WP_REST_Request $request       Incoming request.
	 * @return stdClass
	 */
	public static function strip_unauthorized_exempt_meta( $prepared_post, $request ) {
		$meta = $request['meta'];
		if ( ! is_array( $meta ) || self::current_user_can_edit_exemption() ) {
			return $prepared_post;
		}
		$guarded_keys = [ self::IS_EXEMPT_META_KEY, Content_Rules::AGE_OVERRIDE_META_KEY ];
		if ( array_intersect( $guarded_keys, array_keys( $meta ) ) ) {
			$request['meta'] = array_diff_key( $meta, array_flip( $guarded_keys ) );
		}
		return $prepared_post;
	}
}
Content_Restriction_Control::init();
