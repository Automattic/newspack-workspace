<?php
/**
 * Newspack Content Gate - API methods.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Metering;

defined( 'ABSPATH' ) || exit;

/**
 * Main class.
 */
class Content_Gate_API {
	/**
	 * The capability the gate routes' `permission_callback` requires, and so the
	 * one the reads made while sanitizing a request check for themselves.
	 *
	 * @var string
	 */
	const MANAGE_GATES_CAPABILITY = Capabilities::MANAGE_ACCESS_CONTROL;

	/**
	 * Gate schema properties.
	 *
	 * @var array
	 */
	public static $gate_properties = [
		'title'               => [ 'type' => 'string' ],
		'status'              => [ 'type' => 'string' ],
		'content_rules_match' => [
			'type' => 'string',
			'enum' => [ 'all', 'any' ],
		],
		// Premium newsletter gates only: whether readers are signed up to the gate's lists
		// automatically, and whether those lists are hidden from them.
		'auto_signup'         => [
			'type' => 'string',
			'enum' => Content_Gate::AUTO_SIGNUP_MODES,
		],
		'hide_lists'          => [ 'type' => 'boolean' ],
		'metering'            => [
			'type'       => 'object',
			'properties' => [
				'enabled'          => [ 'type' => 'boolean' ],
				'anonymous_count'  => [ 'type' => 'integer' ],
				'registered_count' => [ 'type' => 'integer' ],
				'period'           => [ 'type' => 'string' ],
			],
		],
		'content_rules'       => [
			'type'  => 'array',
			'items' => [
				'type'       => 'object',
				'properties' => [
					'slug'      => [ 'type' => 'string' ],
					// An object for a composite value such as the published-age rule's.
					'value'     => [ 'type' => [ 'string', 'array', 'object' ] ],
					'exclusion' => [ 'type' => 'boolean' ],
				],
			],
		],
		'archive_rules'       => [
			'type'  => 'array',
			'items' => [
				'type'       => 'object',
				'properties' => [
					'slug'  => [ 'type' => 'string' ],
					'value' => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
				],
			],
		],
		'registration'        => [
			'type'       => 'object',
			'properties' => [
				'active'               => [ 'type' => 'boolean' ],
				'require_verification' => [ 'type' => 'boolean' ],
				'gate_layout_id'       => [
					'type'     => 'integer',
					'required' => false,
				],
				'metering'             => [
					'type'       => 'object',
					'properties' => [
						'enabled' => [ 'type' => 'boolean' ],
						'count'   => [ 'type' => 'integer' ],
						'period'  => [
							'type' => 'string',
							'enum' => [ 'day', 'week', 'month' ],
						],
						'scope'   => [
							'type' => 'string',
							'enum' => [ 'site', 'gate' ],
						],
					],
				],
				'access_rules'         => [
					'type'  => 'array',
					'items' => [
						'type'  => 'array',
						'items' => [
							'type'       => 'object',
							'properties' => [
								'slug'  => [ 'type' => 'string' ],
								'value' => [ 'type' => [ 'string', 'array', 'object' ] ],
							],
						],
					],
				],
			],
		],
		'custom_access'       => [
			'type'       => 'object',
			'properties' => [
				'active'                 => [ 'type' => 'boolean' ],
				'metering'               => [
					'type'       => 'object',
					'properties' => [
						'enabled' => [ 'type' => 'boolean' ],
						'count'   => [ 'type' => 'integer' ],
						'period'  => [
							'type' => 'string',
							'enum' => [ 'day', 'week', 'month' ],
						],
						'scope'   => [
							'type' => 'string',
							'enum' => [ 'site', 'gate' ],
						],
					],
				],
				'gate_layout_id'         => [
					'type'     => 'integer',
					'required' => false,
				],
				'payment_recovery_grace' => [
					'type'     => 'boolean',
					'required' => false,
				],
				'access_rules'           => [
					'type'  => 'array',
					'items' => [
						'type'  => 'array',
						'items' => [
							'type'       => 'object',
							'properties' => [
								'slug'  => [ 'type' => 'string' ],
								'value' => [ 'type' => [ 'string', 'array', 'object' ] ],
							],
						],
					],
				],
			],
		],
	];

	/**
	 * Add to a gate what the gates list needs to judge its priority warnings.
	 *
	 * The list warns when a gate's rank lets it decide against a gate below it on
	 * content the two share, and it judges that from the gates' rules. Two things
	 * the evaluators know are not in the rules: a rule on a term also covers the
	 * terms under it, and a subscription to a product variation passes a rule that
	 * names its parent product. Both are looked up here, for the wizard's responses
	 * only, so front-end gate reads stay free of them.
	 *
	 * @param array|\WP_Error $gate A gate, as Content_Gate::get_gate() returns it.
	 *
	 * @return array|\WP_Error The gate with a `priority_hints` key, or the error unchanged.
	 */
	public static function add_priority_hints( array|\WP_Error $gate ): array|\WP_Error {
		if ( ! is_array( $gate ) ) {
			return $gate;
		}

		$term_descendants = [];
		foreach ( $gate['content_rules'] ?? [] as $content_rule ) {
			$taxonomy = get_taxonomy( $content_rule['slug'] ?? '' );
			if ( ! $taxonomy || ! $taxonomy->hierarchical ) {
				continue;
			}
			foreach ( array_map( 'intval', (array) ( $content_rule['value'] ?? [] ) ) as $term_id ) {
				// The evaluator's own expansion, so the warning and the gate read a rule alike.
				$descendants = array_values( array_diff( Content_Restriction_Control::expand_hierarchical_terms( [ $term_id ], $taxonomy ), [ $term_id ] ) );
				if ( $descendants ) {
					$term_descendants[ $taxonomy->name ][ $term_id ] = $descendants;
				}
			}
		}

		$product_parents = [];
		foreach ( Access_Rules::normalize_rules( $gate['custom_access']['access_rules'] ?? [] ) as $group ) {
			foreach ( $group as $access_rule ) {
				$slug        = $access_rule['slug'] ?? '';
				$value       = $access_rule['value'] ?? [];
				$product_ids = [];
				if ( 'subscription' === $slug ) {
					$product_ids = $value;
				} elseif ( 'one_time_purchase' === $slug ) {
					$product_ids = $value['product_ids'] ?? [];
				}
				foreach ( array_map( 'intval', (array) $product_ids ) as $product_id ) {
					$parent_id = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : 0;
					if ( $parent_id ) {
						$product_parents[ $product_id ] = $parent_id;
					}
				}
			}
		}

		// Objects, so that empty maps reach the client as `{}` like filled ones.
		$gate['priority_hints'] = [
			'term_descendants' => (object) $term_descendants,
			'product_parents'  => (object) $product_parents,
		];
		return $gate;
	}

	/**
	 * The gate ID the route names.
	 *
	 * Read from the URL parameters rather than through `get_param()`, whose source
	 * order puts the body ahead of the URL: a payload carrying a top-level `id`
	 * would otherwise shadow the route's own capture, and the gate a request is
	 * validated against has to be the gate it reads and writes.
	 *
	 * @param \WP_REST_Request|null $request The request.
	 *
	 * @return int The gate ID, or 0 on a route that names none.
	 */
	public static function get_route_gate_id( $request ) {
		return $request instanceof \WP_REST_Request ? absint( $request->get_url_params()['id'] ?? 0 ) : 0;
	}

	/**
	 * Sanitize the gate.
	 *
	 * An error from the content rules or archive rules, as from the registration and
	 * custom access settings, fails the save, but only for a caller who can manage
	 * gates. Sanitization runs ahead of the route's `permission_callback`, so any other
	 * caller gets the gate without the offending setting, and the request fails on
	 * permissions. A save that switches a gate off with its content rules unchanged
	 * keeps the stored ones, even one that can't be read, so the gate can still be
	 * turned off.
	 *
	 * TODO: Handle errors from metering sanitization the same way.
	 *
	 * @param array            $gate    The gate.
	 * @param \WP_REST_Request $request Optional. The request being sanitized, as WP passes it
	 *                                  to a `sanitize_callback`. Its URL parameters carry the
	 *                                  route's own gate ID, which is the one to read stored
	 *                                  settings against — `get_param()` would read the body
	 *                                  first, and the ID there is caller-supplied and can name
	 *                                  a different gate.
	 *
	 * @return array|\WP_Error The sanitized gate, or, for a caller who can manage gates, an
	 *                         error when a content rule, archive rule or access rule holds
	 *                         a value it can't save.
	 */
	public static function sanitize_gate( $gate, $request = null ) {
		$gate_id   = self::get_route_gate_id( $request );
		$sanitized = [];
		// Only include fields the request explicitly provided, so an omitted
		// field does not clobber an existing gate's stored value on update
		// (a published gate silently reset to draft, or with its rules wiped, stops enforcing).
		if ( isset( $gate['title'] ) ) {
			$sanitized['title'] = sanitize_text_field( $gate['title'] );
		}
		if ( isset( $gate['priority'] ) ) {
			$sanitized['priority'] = intval( $gate['priority'] );
		}
		if ( isset( $gate['status'] ) ) {
			$sanitized['status'] = self::sanitize_status( $gate['status'], $gate_id );
		}
		if ( isset( $gate['content_rules'] ) ) {
			$sanitized_content_rules = self::sanitize_rules( $gate['content_rules'], 'content' );
			// The gates list switches a gate off by posting the whole gate back, rules unchanged.
			// That save leaves the stored rules alone instead of failing, so a gate holding an
			// unreadable rule can still be turned off. Any other save carrying one fails.
			if ( ! is_wp_error( $sanitized_content_rules ) ) {
				$sanitized['content_rules'] = $sanitized_content_rules;
			} elseif ( self::caller_can_manage_gates() && ( 'publish' === ( $gate['status'] ?? 'publish' ) || ! self::content_rules_are_unchanged( $gate['content_rules'], $gate_id ) ) ) {
				return $sanitized_content_rules;
			}
			// Otherwise content_rules stays out, leaving the stored rules alone. For a
			// caller who can't manage gates, that's because sanitization runs ahead of the
			// route's `permission_callback`, and the error names a slug, which would tell
			// them whether a taxonomy is registered; the request fails on permissions.
		}
		if ( isset( $gate['archive_rules'] ) ) {
			$sanitized_archive_rules = self::sanitize_archive_rules( $gate['archive_rules'] );
			if ( ! is_wp_error( $sanitized_archive_rules ) ) {
				$sanitized['archive_rules'] = $sanitized_archive_rules;
			} elseif ( self::caller_can_manage_gates() ) {
				return $sanitized_archive_rules;
			}
		}
		if ( isset( $gate['registration'] ) ) {
			$sanitized_registration = self::sanitize_registration( $gate['registration'], self::registration_wall_is_live( $gate['registration'], $sanitized, $gate_id ) );
			if ( is_wp_error( $sanitized_registration ) ) {
				// Told only to a caller who could act on it, as with custom access below.
				if ( self::caller_can_manage_gates() ) {
					return $sanitized_registration;
				}
				unset( $gate['registration']['access_rules'] );
				$sanitized_registration = self::sanitize_registration( $gate['registration'] );
			}
			$sanitized['registration'] = $sanitized_registration;
		}
		if ( isset( $gate['custom_access'] ) ) {
			$sanitized_custom_access = self::sanitize_custom_access( $gate['custom_access'] );
			$leaves_rules_unenforced = self::save_leaves_rules_unenforced( $gate, $sanitized, $gate_id );
			if ( ! is_wp_error( $sanitized_custom_access ) ) {
				$sanitized_custom_access = self::reject_rules_left_unconfigured( $sanitized_custom_access, $gate_id, $leaves_rules_unenforced );
			}
			if ( is_wp_error( $sanitized_custom_access ) ) {
				// Only a caller who could act on the refusal is told about it. Sanitization
				// runs ahead of the route's `permission_callback`, so an error returned here
				// answers a caller who has not been authorized yet, and these messages name
				// registered rules — for a promoted field, an entry from the publisher's CRM
				// field roster. Before there was anything to refuse, the same request fell
				// through to a permission failure, and it still does.
				if ( self::caller_can_manage_gates() && ( ! $leaves_rules_unenforced || ! self::access_rules_are_unchanged( $gate, $gate_id ) ) ) {
					// As a REST `sanitize_callback` return value, the error fails the
					// request with a 400 rather than silently saving a loosened rule set.
					return self::in_context_error( $sanitized_custom_access, $leaves_rules_unenforced );
				}
				// The other save that gets here switches the gate off and echoes back the
				// rules it read, rather than introducing new ones: the gates list disables a
				// gate by POSTing the whole gate object. A gate whose stored value is already
				// invalid has to stay switchable, or an operator can't turn off one that is
				// walling off paying readers. Drop the rules from the payload so the stored
				// ones are left alone and the rest of the save goes through.
				unset( $gate['custom_access']['access_rules'] );
				$sanitized_custom_access = self::sanitize_custom_access( $gate['custom_access'] );
			}
			$sanitized['custom_access'] = $sanitized_custom_access;
		} elseif ( ! self::save_leaves_rules_unenforced( $gate, $sanitized, $gate_id ) ) {
			// A save that publishes the gate without naming its custom access section
			// still puts the stored rules live, so they are judged as they are.
			$stored_rules_verdict = self::reject_rules_left_unconfigured( [], $gate_id, false );
			if ( is_wp_error( $stored_rules_verdict ) ) {
				return $stored_rules_verdict;
			}
		}
		if ( isset( $gate['content_rules_match'] ) ) {
			$sanitized['content_rules_match'] = in_array( $gate['content_rules_match'], [ 'all', 'any' ], true ) ? $gate['content_rules_match'] : 'all';
		}
		// An unknown auto-signup mode is dropped rather than coerced, so the stored mode stays.
		if ( isset( $gate['auto_signup'] ) && in_array( $gate['auto_signup'], Content_Gate::AUTO_SIGNUP_MODES, true ) ) {
			$sanitized['auto_signup'] = $gate['auto_signup'];
		}
		if ( isset( $gate['hide_lists'] ) ) {
			$sanitized['hide_lists'] = (bool) $gate['hide_lists'];
		}
		return $sanitized;
	}

	/**
	 * Reject an active gate holding a rule the operator has left unconfigured.
	 *
	 * Scoped to rules registered with `requires_value`, whose empty value expresses
	 * no condition. That state is reachable without typing a character — enabling
	 * the rule seeds it with its empty default, and on a site with no institutions
	 * published the picker has nothing else to offer.
	 *
	 * Which way such a rule then evaluates does not change the answer here, and the
	 * rules disagree: `institution` matches nobody, the two free-text rules match
	 * everybody. Both are the gate doing something other than what the operator
	 * configured, so both are refused rather than saved and explained.
	 *
	 * An empty value is not the same thing on every rule, which is why the
	 * declaration decides and the value's shape does not: `subscription` naming no
	 * product still requires *an* active subscription, and refusing that save
	 * would block a configuration publishers rely on.
	 *
	 * Only while custom access is active. A gate being configured may hold a rule
	 * the operator has not filled in yet.
	 *
	 * @param array $sanitized_custom_access The sanitized custom access settings.
	 * @param int   $gate_id                 The gate's ID, or 0 when it is being created.
	 * @param bool  $leaves_rules_unenforced Whether the save leaves the rules unevaluated.
	 *
	 * @return array|\WP_Error The settings unchanged, or an error naming the rule.
	 */
	private static function reject_rules_left_unconfigured( $sanitized_custom_access, $gate_id, $leaves_rules_unenforced ) {
		$access_rules = $sanitized_custom_access['access_rules'] ?? null;
		if ( null === $access_rules ) {
			// A partial save carries only what it changes, and the settings it omits
			// are merged over the stored ones. So a save that switches the gate on
			// without resending the rules has to be judged against the rules it is
			// switching on — otherwise the granting-everyone state is one such save
			// away. A save that leaves the rules unenforced has nothing to judge yet.
			if ( $leaves_rules_unenforced || ! self::caller_can_save_gate( $gate_id ) ) {
				return $sanitized_custom_access;
			}
			$access_rules = Access_Rules::normalize_rules( Content_Gate::get_custom_access_settings( $gate_id )['access_rules'] ?? [] );
		}
		// A request that doesn't carry `active` isn't changing it, so the stored
		// value decides whether the gate is currently letting readers through.
		// Sanitization runs ahead of the route's `permission_callback`, so that read
		// is guarded the same way access_rules_are_unchanged() guards its own:
		// without it the response code tells a caller who can't edit the gate
		// whether it stores an active rule with nothing selected. Treating the
		// unreadable case as inactive skips the refusal and leaves the request to
		// fail on permissions, which is what it would have done anyway.
		$is_active = $sanitized_custom_access['active'] ?? false;
		if ( ! isset( $sanitized_custom_access['active'] ) && self::caller_can_save_gate( $gate_id ) ) {
			$is_active = Content_Gate::get_custom_access_settings( $gate_id )['active'] ?? false;
		}
		if ( ! $is_active ) {
			return $sanitized_custom_access;
		}

		// No rules at all is the same state as one rule left empty, and the loop below
		// cannot reach it — there is nothing to iterate. Both evaluation sites skip the
		// rule check outright on an empty set, so an active gate holding one admits every
		// reader. `sanitize_access_rules_grouped()` refuses this only where the set was
		// emptied by dropping unknown slugs; a payload sending `[]` arrives here clean,
		// and the wizard allows Save whenever the gate also has a registration wall.
		if ( empty( $access_rules ) ) {
			return new \WP_Error(
				'empty_access_rules',
				__( 'Paid access is on but no access rule is set, so the gate would grant access to everyone. Add a rule, or turn Paid access off.', 'newspack-plugin' ),
				[ 'status' => 400 ]
			);
		}

		$registered_rules = Access_Rules::get_registered_rules();
		foreach ( $access_rules as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( $group as $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}
				$registered = $registered_rules[ $rule['slug'] ?? '' ] ?? null;
				if ( empty( $registered['requires_value'] ) || ! self::rule_value_is_empty( $rule['value'] ?? null ) ) {
					continue;
				}
				return self::empty_access_rule_value_error( $registered );
			}
		}
		return $sanitized_custom_access;
	}

	/**
	 * Whether a rule holds the empty value for its shape.
	 *
	 * Every shape a rule can take carries the same meaning when empty: an
	 * options-backed rule selects nothing with `[]`, a free-text one with `''`,
	 * a range sets no bound with `[]`, and a stored rule can be missing its
	 * value altogether. Each says the rule names no condition. Which way it then
	 * evaluates is the rule's own business, and `empty_grants_access` is where
	 * each rule states it.
	 *
	 * @param mixed $value The rule's value.
	 *
	 * @return bool
	 */
	private static function rule_value_is_empty( $value ) {
		return null === $value || [] === $value || '' === $value;
	}

	/**
	 * The error returned when an active gate holds a rule left unconfigured.
	 *
	 * Names what the empty value actually does, which is the rule's own business
	 * and differs between them: `institution` matches nobody, the free-text rules
	 * match everybody. Reporting the wrong one sends the operator looking for the
	 * wrong symptom on the front end.
	 *
	 * No rule the plugin registers reaches the free-text or range "matches no
	 * reader" strings today (every promoted range field grants on an empty value);
	 * they are kept for rules other plugins register through
	 * Access_Rules::register_rule().
	 *
	 * @param array $rule The registered rule.
	 *
	 * @return \WP_Error
	 */
	private static function empty_access_rule_value_error( $rule ) {
		$grants_access = ! empty( $rule['empty_grants_access'] );
		if ( ! empty( $rule['is_range'] ) ) {
			// Narrower than "everyone": a range with no bounds still turns away readers
			// who hold no number in the field.
			$message = $grants_access
				/* translators: %s: the access rule's name, e.g. a promoted number field. */
				? __( 'Enter a minimum, a maximum, or both for the “%s” access rule, or turn the rule off. Left empty, it grants access to every reader with a number in that field.', 'newspack-plugin' )
				/* translators: %s: the access rule's name. */
				: __( 'Enter a minimum, a maximum, or both for the “%s” access rule, or turn the rule off. Left empty, it matches no reader.', 'newspack-plugin' );
		} elseif ( empty( $rule['has_options'] ) ) {
			$message = $grants_access
				/* translators: %s: the access rule's name, e.g. "Whitelisted email domain". */
				? __( 'Enter a value for the “%s” access rule, or turn the rule off. Left empty, it grants access to everyone.', 'newspack-plugin' )
				/* translators: %s: the access rule's name. */
				: __( 'Enter a value for the “%s” access rule, or turn the rule off. Left empty, it matches no reader.', 'newspack-plugin' );
		} else {
			$message = $grants_access
				/* translators: %s: the access rule's name, e.g. a promoted field that excludes a list of values. */
				? __( 'Select at least one option for the “%s” access rule, or turn the rule off. Left empty, it grants access to everyone.', 'newspack-plugin' )
				/* translators: %s: the access rule's name, e.g. "Institutional access". */
				: __( 'Select at least one option for the “%s” access rule, or turn the rule off. Left empty, it matches no reader.', 'newspack-plugin' );
		}
		return new \WP_Error(
			'empty_access_rule_value',
			sprintf( $message, $rule['name'] ),
			[
				'status'              => 400,
				'rule_name'           => $rule['name'],
				'empty_grants_access' => $grants_access,
				'is_range'            => ! empty( $rule['is_range'] ),
			]
		);
	}

	/**
	 * Reword the refusal for a save that was switching the rules off anyway.
	 *
	 * Such a save has already done what the standard message asks for, so telling
	 * the operator to turn the rule off reads as a refusal to accept the change
	 * they just made. What it is actually refusing is the new empty value, which
	 * has to be fixed before the gate goes live again.
	 *
	 * @param \WP_Error $error                   The error to return.
	 * @param bool      $leaves_rules_unenforced Whether the save leaves the rules unevaluated.
	 *
	 * @return \WP_Error
	 */
	private static function in_context_error( $error, $leaves_rules_unenforced ) {
		if ( ! $leaves_rules_unenforced || 'empty_access_rule_value' !== $error->get_error_code() ) {
			return $error;
		}
		$error_data    = $error->get_error_data();
		$rule_name     = $error_data['rule_name'] ?? '';
		$grants_access = ! empty( $error_data['empty_grants_access'] );
		$is_range      = ! empty( $error_data['is_range'] );
		if ( $is_range ) {
			$message = $grants_access
				/* translators: %s: the access rule's name, e.g. a promoted number field. */
				? __( 'The “%s” access rule has no minimum or maximum, so it grants access to every reader with a number in that field. Set a minimum, a maximum, or both, or remove it before this gate is active again.', 'newspack-plugin' )
				/* translators: %s: the access rule's name. */
				: __( 'The “%s” access rule has no minimum or maximum, so it matches no reader. Set a minimum, a maximum, or both, or remove it before this gate is active again.', 'newspack-plugin' );
		} else {
			$message = $grants_access
				/* translators: %s: the access rule's name, e.g. "Whitelisted email domain". */
				? __( 'The “%s” access rule is empty, so it grants access to everyone. Give it a value or remove it before this gate is active again.', 'newspack-plugin' )
				/* translators: %s: the access rule's name, e.g. "Institutional access". */
				: __( 'The “%s” access rule is empty, so it matches no reader. Give it a value or remove it before this gate is active again.', 'newspack-plugin' );
		}
		return new \WP_Error(
			'empty_access_rule_value',
			sprintf( $message, $rule_name ),
			[
				'status'              => 400,
				'rule_name'           => $rule_name,
				'empty_grants_access' => $grants_access,
				'is_range'            => $is_range,
			]
		);
	}

	/**
	 * Whether the caller could save this gate anyway, and so may have its stored
	 * settings read while their request is sanitized.
	 *
	 * The gate routes' `permission_callback` requires the wizard capability, and
	 * sanitization runs ahead of it — so these reads check the same capability
	 * rather than a per-post one. `edit_post` on a published gate resolves through
	 * `map_meta_cap` to `edit_others_posts` + `edit_published_posts`, which an
	 * Editor holds and the routes do not accept.
	 *
	 * @param int $gate_id The gate ID from the route.
	 *
	 * @return bool
	 */
	private static function caller_can_save_gate( $gate_id ) {
		return (bool) $gate_id && self::caller_can_manage_gates();
	}

	/**
	 * Whether the caller holds the capability the gate routes require, and so may be
	 * told why their save was refused.
	 *
	 * Not the same question as `caller_can_save_gate()`, which also needs a gate to
	 * read: a gate being created has no ID yet, and its refusals still belong to the
	 * operator writing it.
	 *
	 * @return bool
	 */
	private static function caller_can_manage_gates() {
		return current_user_can( self::MANAGE_GATES_CAPABILITY );
	}

	/**
	 * Whether a save leaves the gate's access rules unevaluated, either by
	 * unpublishing the gate or by switching its custom access section off.
	 *
	 * Only such a save may carry an already-invalid stored value back untouched.
	 * A save that publishes or activates the gate has to fix the value first,
	 * otherwise one click on the gates list's "Set to Active" would put a gate
	 * that denies every reader live, under a notice reading "gate enabled".
	 *
	 * @param array $gate           The gate as it arrived in the request.
	 * @param array $sanitized_gate The gate sanitized so far, which carries the resulting status.
	 * @param int   $gate_id        The gate ID from the route.
	 *
	 * @return bool
	 */
	private static function save_leaves_rules_unenforced( $gate, $sanitized_gate, $gate_id ) {
		// Rules are only evaluated while the custom access section is active.
		if ( isset( $gate['custom_access']['active'] ) && ! boolval( $gate['custom_access']['active'] ) ) {
			return true;
		}
		return self::save_leaves_gate_unpublished( $sanitized_gate, $gate_id );
	}

	/**
	 * Whether the gate is unpublished once the save lands.
	 *
	 * A save that omits `status` leaves the stored one in place. Guarded like the
	 * other stored reads in this class, since sanitization runs ahead of the route's
	 * `permission_callback`; an unreadable status counts as a draft, which leaves the
	 * request to fail on permissions as it would have anyway.
	 *
	 * @param array $sanitized_gate The gate sanitized so far, `status` included.
	 * @param int   $gate_id        The gate's ID, or 0 when it is being created.
	 *
	 * @return bool
	 */
	private static function save_leaves_gate_unpublished( $sanitized_gate, $gate_id ) {
		$status = $sanitized_gate['status'] ?? ( self::caller_can_save_gate( $gate_id ) ? get_post_status( $gate_id ) : 'draft' );
		return 'publish' !== $status;
	}

	/**
	 * Whether the gate's registration wall is live once the save lands.
	 *
	 * A save that omits `active` keeps the stored value, which is read under the
	 * same guard save_leaves_gate_unpublished() uses for the stored status.
	 *
	 * @param array $registration   The registration settings the save carries.
	 * @param array $sanitized_gate The gate sanitized so far, `status` included.
	 * @param int   $gate_id        The gate's ID, or 0 when it is being created.
	 *
	 * @return bool
	 */
	private static function registration_wall_is_live( $registration, $sanitized_gate, $gate_id ) {
		if ( self::save_leaves_gate_unpublished( $sanitized_gate, $gate_id ) ) {
			return false;
		}
		if ( isset( $registration['active'] ) ) {
			return (bool) $registration['active'];
		}
		return self::caller_can_save_gate( $gate_id ) && ! empty( Content_Gate::get_registration_settings( $gate_id )['active'] );
	}

	/**
	 * Whether a request's access rules are the ones the gate already stores.
	 *
	 * Both sides go through one shared cast before comparing them as JSON,
	 * because the client round-trips the rules it read and an integer option
	 * value can come back as a string. A loose comparison would go further than
	 * that and read `'0'` as equal to `false`, silently dropping an operator's
	 * edit.
	 *
	 * @param array $gate    The gate as it arrived in the request.
	 * @param int   $gate_id The gate ID from the route.
	 *
	 * @return bool
	 */
	private static function access_rules_are_unchanged( $gate, $gate_id ) {
		if ( ! is_array( $gate['custom_access']['access_rules'] ?? null ) ) {
			return false;
		}
		// Sanitization runs ahead of the route's `permission_callback`, so the read is
		// guarded here too: without it the response code tells a caller who can't edit
		// the gate whether it stores exactly the rules they sent.
		if ( ! self::caller_can_save_gate( $gate_id ) ) {
			return false;
		}
		$stored_rules = Content_Gate::get_custom_access_settings( $gate_id )['access_rules'] ?? [];
		return self::access_rules_fingerprint( $gate['custom_access']['access_rules'] ) === self::access_rules_fingerprint( $stored_rules );
	}

	/**
	 * Sanitize a gate's archive rules.
	 *
	 * Values are not checked against the post types offered now, so a choice for a
	 * post type that is switched off survives a save and applies again once it is
	 * offered.
	 *
	 * @param mixed $rules The archive rules in the request.
	 *
	 * @return array|\WP_Error The sanitized rules, or an error for a malformed or unknown rule.
	 */
	public static function sanitize_archive_rules( $rules ) {
		if ( ! is_array( $rules ) ) {
			return new \WP_Error( 'invalid_archive_rule', __( 'Archive rules must be a list.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		$sanitized = [];
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				return new \WP_Error( 'invalid_archive_rule', __( 'Each archive rule must be an object.', 'newspack-plugin' ), [ 'status' => 400 ] );
			}
			$slug = $rule['slug'] ?? '';
			if ( ! is_string( $slug ) || ! isset( Content_Rules::get_archive_rules()[ $slug ] ) ) {
				return new \WP_Error( 'invalid_archive_rule_slug', __( 'That archive rule isn\'t available.', 'newspack-plugin' ), [ 'status' => 400 ] );
			}
			$value = $rule['value'] ?? [];
			if ( ! is_array( $value ) ) {
				return new \WP_Error( 'invalid_archive_rule', __( 'An archive rule\'s value must be a list.', 'newspack-plugin' ), [ 'status' => 400 ] );
			}
			$sanitized[] = [
				'slug'  => $slug,
				'value' => array_values( array_filter( array_map( 'sanitize_key', $value ) ) ),
			];
		}
		return $sanitized;
	}

	/**
	 * Whether a save posts back the content rules the gate already stores.
	 *
	 * @param mixed $content_rules The content rules in the request.
	 * @param int   $gate_id       The route's gate ID.
	 *
	 * @return bool
	 */
	private static function content_rules_are_unchanged( $content_rules, $gate_id ) {
		// Guarded like access_rules_are_unchanged(), for the same reason.
		if ( ! is_array( $content_rules ) || ! self::caller_can_save_gate( $gate_id ) ) {
			return false;
		}
		return wp_json_encode( array_values( $content_rules ) ) === wp_json_encode( Content_Rules::get_gate_content_rules( $gate_id ) );
	}

	/**
	 * A comparable rendering of a rule set: numbers as floats, other scalars as
	 * sanitized text, the same cast on both sides.
	 *
	 * Numbers compare as floats so an option ID sent back as a string still
	 * matches the stored integer, and range bounds that differ only after the
	 * decimal point stay distinct, rather than reading as unchanged and being
	 * dropped. `-0` folds into `0`, as it does when the browser sends it back, and
	 * a number too large for a float stays text so it can't break the encoding.
	 *
	 * @param array $rules The access rules, flat or grouped.
	 *
	 * @return string
	 */
	private static function access_rules_fingerprint( $rules ) {
		$cast = function ( $value ) use ( &$cast ) {
			if ( is_array( $value ) ) {
				return array_map( $cast, $value );
			}
			if ( ! is_scalar( $value ) ) {
				return $value;
			}
			if ( is_numeric( $value ) && is_finite( (float) $value ) ) {
				return (float) $value + 0.0;
			}
			return sanitize_text_field( (string) $value );
		};
		return (string) wp_json_encode( $cast( Access_Rules::normalize_rules( $rules ) ) );
	}

	/**
	 * Sanitize registration settings.
	 *
	 * @param array $registration The registration settings.
	 * @param bool  $is_enforced  Whether the registration wall is live once the save lands.
	 *
	 * @return array|\WP_Error The sanitized registration, or an error when its
	 *                         access rules can't do what the setting promises.
	 */
	public static function sanitize_registration( $registration, $is_enforced = false ) {
		$sanitized = [];
		if ( isset( $registration['access_rules'] ) ) {
			$access_rules = self::sanitize_registration_access_rules( $registration['access_rules'], $is_enforced );
			if ( is_wp_error( $access_rules ) ) {
				return $access_rules;
			}
			$sanitized['access_rules'] = $access_rules;
		}
		if ( isset( $registration['active'] ) ) {
			$sanitized['active'] = boolval( $registration['active'] );
		}
		if ( isset( $registration['metering'] ) ) {
			$sanitized['metering'] = self::sanitize_metering( $registration['metering'] );
		}
		if ( isset( $registration['require_verification'] ) ) {
			$sanitized['require_verification'] = boolval( $registration['require_verification'] );
		}
		if ( isset( $registration['gate_layout_id'] ) ) {
			$sanitized['gate_layout_id'] = absint( $registration['gate_layout_id'] );
		}
		return $sanitized;
	}

	/**
	 * Sanitize the rules that let a visitor count as registered without an account.
	 *
	 * Every rule here is judged for a signed-out visitor, so a rule that needs a
	 * signed-in reader could never match anyone the registration wall is shown to.
	 * Those are refused rather than stored doing nothing.
	 *
	 * @param array $access_rules The access rules, flat or grouped.
	 * @param bool  $is_enforced  Whether the registration wall is live once the save
	 *                            lands. Only then is a rule with nothing selected
	 *                            refused; a gate being set up may hold one.
	 *
	 * @return array|\WP_Error The grouped rules, or an error naming the rule at fault.
	 */
	private static function sanitize_registration_access_rules( $access_rules, $is_enforced ) {
		$access_rules = self::sanitize_rules( $access_rules, 'access' );
		// Paid access refuses a set emptied by dropping unregistered rules, because an
		// empty set there admits everyone. Here it admits nobody past the wall, so the
		// emptied set is saved instead.
		if ( is_wp_error( $access_rules ) && 'invalid_access_rules' === $access_rules->get_error_code() ) {
			return [];
		}
		if ( is_wp_error( $access_rules ) ) {
			return $access_rules;
		}
		foreach ( $access_rules as $group ) {
			foreach ( $group as $rule ) {
				$registered = Access_Rules::get_rule( $rule['slug'] );
				if ( empty( $registered['supports_anonymous'] ) ) {
					return new \WP_Error(
						'invalid_registration_access_rule',
						sprintf(
							/* translators: %s: the access rule's name, e.g. "Whitelisted email domain". */
							__( 'The “%s” access rule needs a signed-in reader, so it can’t let visitors skip registration. Use it under Paid Access instead.', 'newspack-plugin' ),
							$registered['name'] ?? $rule['slug']
						),
						[ 'status' => 400 ]
					);
				}
				if ( $is_enforced && ! empty( $registered['requires_value'] ) && self::rule_value_is_empty( $rule['value'] ?? null ) ) {
					// The same rule can sit under Paid Access too, so the refusal names the card.
					return new \WP_Error(
						'empty_access_rule_value',
						sprintf(
							/* translators: %s: the access rule's name, e.g. "Institutional access". */
							__( 'Registered Access has “%s” turned on with nothing selected, so no visitor can use it to skip registration. Select at least one option, or turn it off.', 'newspack-plugin' ),
							$registered['name']
						),
						[
							'status'              => 400,
							'rule_name'           => $registered['name'],
							'empty_grants_access' => false,
						]
					);
				}
			}
		}
		return $access_rules;
	}

	/**
	 * Sanitize custom access settings.
	 *
	 * @param array $custom_access The custom access settings.
	 *
	 * @return array|\WP_Error The sanitized custom access, or an error when an
	 *                         access rule holds an invalid value.
	 */
	public static function sanitize_custom_access( $custom_access ) {
		$sanitized = [];
		if ( isset( $custom_access['active'] ) ) {
			$sanitized['active'] = boolval( $custom_access['active'] );
		}
		if ( isset( $custom_access['metering'] ) ) {
			$sanitized['metering'] = self::sanitize_metering( $custom_access['metering'] );
		}
		if ( isset( $custom_access['access_rules'] ) ) {
			$sanitized_rules = self::sanitize_rules( $custom_access['access_rules'], 'access' );
			if ( is_wp_error( $sanitized_rules ) ) {
				return $sanitized_rules;
			}
			$sanitized['access_rules'] = $sanitized_rules;
		}
		if ( isset( $custom_access['gate_layout_id'] ) ) {
			$sanitized['gate_layout_id'] = absint( $custom_access['gate_layout_id'] );
		}
		if ( isset( $custom_access['payment_recovery_grace'] ) ) {
			$sanitized['payment_recovery_grace'] = boolval( $custom_access['payment_recovery_grace'] );
		}
		return $sanitized;
	}

	/**
	 * Sanitize the metering.
	 *
	 * @param array $metering The metering.
	 *
	 * @return array The sanitized metering.
	 */
	public static function sanitize_metering( $metering ) {
		$sanitized = [];
		if ( isset( $metering['enabled'] ) ) {
			$sanitized['enabled'] = boolval( $metering['enabled'] );
		}
		if ( isset( $metering['count'] ) ) {
			// Floor at 0: signed intval() would persist a negative count, which Metering reads
			// back through absint() as a positive free-view allowance.
			$sanitized['count'] = max( 0, intval( $metering['count'] ) );
		}
		if ( isset( $metering['period'] ) ) {
			// Only these three have an expiration, and one period the site meter cannot hold
			// pushes adoption into its conflict branch, pinning every gate on the site.
			$period              = sanitize_text_field( $metering['period'] );
			$sanitized['period'] = in_array( $period, [ 'day', 'week', 'month' ], true ) ? $period : 'month';
		}
		if ( isset( $metering['scope'] ) ) {
			$sanitized['scope'] = Site_Meter::sanitize_scope( $metering['scope'] );
		}
		return $sanitized;
	}

	/**
	 * Sanitize rules.
	 *
	 * @param array  $rules The rules.
	 * @param string $type The type of rules to sanitize.
	 *
	 * @return array|\WP_Error The sanitized rules, or an error when an access rule holds an
	 *                         invalid value or a content rule can't be read.
	 */
	public static function sanitize_rules( $rules, $type = 'access' ) {
		if ( ! is_array( $rules ) ) {
			return [];
		}

		// For access rules, handle grouped format.
		if ( 'access' === $type ) {
			return self::sanitize_access_rules_grouped( $rules );
		}

		// For content rules, use flat format.
		$sanitized_rules = [];
		foreach ( $rules as $rule ) {
			$sanitized = self::sanitize_content_rule( $rule );
			if ( is_wp_error( $sanitized ) ) {
				// Dropping a rule would change what the gate covers without the operator asking,
				// so the save fails instead.
				return $sanitized;
			}
			$sanitized_rules[] = $sanitized;
		}
		return $sanitized_rules;
	}

	/**
	 * Sanitize access rules in grouped format.
	 *
	 * Accepts both flat format [ rule1, rule2 ] and grouped format [ [ rule1, rule2 ], [ rule3 ] ].
	 * Always returns grouped format [ [ rule1, rule2 ], [ rule3 ] ].
	 *
	 * @param array $rules The access rules.
	 *
	 * @return array|\WP_Error The sanitized access rules in grouped format, or an
	 *                         error when a rule holds an invalid value, or when
	 *                         dropping unknown rules would leave no rules at all.
	 */
	public static function sanitize_access_rules_grouped( $rules ) {
		if ( empty( $rules ) ) {
			return [];
		}

		// Normalize rules (flat or grouped) to a consistent grouped format.
		$rules = Access_Rules::normalize_rules( $rules );

		// Sanitize each group.
		$sanitized_groups = [];
		$dropped_any_rule = false;
		foreach ( $rules as $group ) {
			$sanitized_group = self::sanitize_access_rules_group( $group );
			if ( is_wp_error( $sanitized_group ) ) {
				return $sanitized_group;
			}
			if ( is_array( $group ) && count( $sanitized_group ) < count( $group ) ) {
				$dropped_any_rule = true;
			}
			if ( ! empty( $sanitized_group ) ) {
				$sanitized_groups[] = $sanitized_group;
			}
		}

		// Dropping unknown rules can empty a group, and an emptied group is skipped.
		// Losing one group among several only tightens the gate, since groups are
		// OR-ed — but losing every group leaves `access_rules => []`, which grants
		// access to everyone. Fail the save rather than silently open the gate.
		if ( $dropped_any_rule && empty( $sanitized_groups ) ) {
			return new \WP_Error(
				'invalid_access_rules',
				__( 'None of this gate’s access rules are available right now, so saving it would grant access to everyone. Restore the integration that provides them, or turn off custom access for this gate.', 'newspack-plugin' ),
				[ 'status' => 400 ]
			);
		}

		return $sanitized_groups;
	}

	/**
	 * Sanitize a single group of access rules.
	 *
	 * A rule with an unknown slug is dropped — a gate may hold rules from a since-
	 * deactivated integration, and those must not brick the save. Dropping it doesn't
	 * change effective behavior, because `Access_Rules::evaluate_rule()` already
	 * returns true for an unregistered slug. The exception is a save where nothing
	 * survives across every group, which leaves an empty rule set that grants access
	 * outright; `sanitize_access_rules_grouped()` fails that save. An *invalid value*
	 * on a known rule fails the whole save instead: silently dropping that rule would
	 * flip its group from failing closed at evaluate time to granting access, so the
	 * error must reach the caller for the operator to fix the value.
	 *
	 * @param array $group The group of access rules.
	 *
	 * @return array|\WP_Error The sanitized group, or an error when a rule holds an
	 *                         invalid value.
	 */
	public static function sanitize_access_rules_group( $group ) {
		if ( ! is_array( $group ) ) {
			return [];
		}

		$sanitized_group = [];
		foreach ( $group as $rule ) {
			$sanitized = self::sanitize_access_rule( $rule );
			if ( is_wp_error( $sanitized ) ) {
				if ( 'invalid_access_rule_value' === $sanitized->get_error_code() ) {
					return $sanitized;
				}
				continue;
			}
			$sanitized_group[] = $sanitized;
		}
		return $sanitized_group;
	}

	/**
	 * Sanitize access rule.
	 *
	 * @param array $access_rule The access rule.
	 *
	 * @return mixed|\WP_Error The sanitized access rule or error if invalid.
	 */
	public static function sanitize_access_rule( $access_rule ) {
		// The registered rules, not the resolved ones: sanitizing reads only `is_boolean`,
		// `sanitize_callback` and whether the rule is options-backed at all, none of which
		// an options callback affects. Resolving here would run each rule's full-catalog
		// query once per rule in the payload — six times over on a six-rule gate — and the
		// options-backed test would then turn on whether the shop currently has any
		// products, sending a valid ID list down the plain-string branch on an empty
		// catalog. Values are sanitized off the request and never checked against the list.
		$rules = Access_Rules::get_registered_rules();
		$slug  = sanitize_text_field( $access_rule['slug'] ?? '' );

		if ( empty( $slug ) || ! isset( $rules[ $slug ] ) ) {
			return new \WP_Error( 'invalid_access_rule_slug', __( 'Invalid access rule slug.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}

		$value = null;
		$rule  = $rules[ $slug ];
		// Rules with a composite value shape sanitize it themselves.
		if ( ! empty( $rule['sanitize_callback'] ) && is_callable( $rule['sanitize_callback'] ) ) {
			$value = call_user_func( $rule['sanitize_callback'], $access_rule['value'] ?? null );
			// Re-coded rather than passed through: the group sanitizer fails the save only
			// on this code, and drops the rule on any other, which would loosen its group.
			if ( is_wp_error( $value ) ) {
				return self::invalid_access_rule_value_error( $rule );
			}
			return [
				'slug'  => $slug,
				'value' => $value,
			];
		}
		if ( $rule['is_boolean'] ) {
			$value = true; // Boolean rules are always true.
		} elseif ( ! empty( $rule['has_options'] ) ) {
			// Branch on whether the rule declares an options source, not on the
			// resolved list: an options-backed rule whose list is currently empty
			// (no institutions yet, no subscription products) still takes array
			// values only. Free text saved here would evaluate as malformed.
			if ( ! is_array( $access_rule['value'] ?? null ) ) {
				return self::invalid_access_rule_value_error( $rule );
			}
			// Sanitize element by element rather than filtering the mapped list.
			// `array_filter()` with no callback drops every falsy element, so an
			// option value of `0` or `'0'` would vanish, and so would a nested
			// array that `sanitize_text_field()` had already flattened to ''. A
			// populated selection that sanitizes down to an empty list saves as
			// "no constraint", which grants access — so reject it instead.
			$value = [];
			foreach ( $access_rule['value'] as $option_value ) {
				if ( ! is_scalar( $option_value ) ) {
					return self::invalid_access_rule_value_error( $rule );
				}
				$sanitized_option_value = is_numeric( $option_value ) ? intval( $option_value ) : sanitize_text_field( $option_value );
				if ( '' === $sanitized_option_value ) {
					continue;
				}
				$value[] = $sanitized_option_value;
			}
			if ( ! empty( $access_rule['value'] ) && empty( $value ) ) {
				return self::invalid_access_rule_value_error( $rule );
			}
		} else {
			// The mirror shape check: `sanitize_text_field()` silently collapses an
			// array to '', and free-text rules read '' as "no constraint" — so a
			// populated non-scalar value would grant access to everyone.
			if ( ! is_scalar( $access_rule['value'] ?? '' ) ) {
				return self::invalid_access_rule_value_error( $rule );
			}
			$value = sanitize_text_field( $access_rule['value'] ?? '' );
		}

		return [
			'slug'  => $slug,
			'value' => $value,
		];
	}

	/**
	 * The error returned when a rule's value can't be sanitized into the shape its
	 * registration declares.
	 *
	 * @param array $rule The registered rule.
	 *
	 * @return \WP_Error
	 */
	private static function invalid_access_rule_value_error( $rule ) {
		return new \WP_Error(
			'invalid_access_rule_value',
			sprintf(
				// translators: %s is the access rule name.
				__( 'Invalid value for the "%s" access rule.', 'newspack-plugin' ),
				$rule['name']
			),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Sanitize content rule.
	 *
	 * A slug that isn't on the offered list is kept when it names a registered taxonomy,
	 * since the Memberships migration writes rules for any taxonomy straight to post meta
	 * and a later save must not lose them. The premium newsletter rule (`newsletters`) is
	 * kept too, recognized by its slug so a save never asks the ESP for its lists. Any
	 * other slug fails, naming it, so the operator can remove it. A premium newsletter
	 * rule with no usable list IDs fails unless its value is an empty array, which
	 * restricts every list. For the post types rule, a post type that isn't registered
	 * right now is kept too, while a registered one that isn't offered fails. Any other
	 * rule with options fails on a value that isn't offered.
	 *
	 * @param array $content_rule The content rule.
	 *
	 * @return array|\WP_Error The sanitized content rule or error if invalid.
	 */
	public static function sanitize_content_rule( $content_rule ) {
		$content_rule = is_array( $content_rule ) ? $content_rule : [];
		$slug         = isset( $content_rule['slug'] ) && is_scalar( $content_rule['slug'] ) ? sanitize_text_field( (string) $content_rule['slug'] ) : '';
		if ( '' === $slug ) {
			return self::unavailable_content_rule_error( $slug );
		}
		// Include-only: the rule's own comparison sets the direction, so it never carries `exclusion`.
		// Ahead of the non-array value check below, so a malformed value gets this rule's own message.
		if ( Content_Rules::PUBLISHED_AGE_RULE === $slug ) {
			$value = Content_Rules::sanitize_published_age_value( $content_rule['value'] ?? null );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			return [
				'slug'  => Content_Rules::PUBLISHED_AGE_RULE,
				'value' => $value,
			];
		}
		if ( isset( $content_rule['value'] ) && ! is_array( $content_rule['value'] ) ) {
			return new \WP_Error( 'invalid_content_rule_value', __( 'Invalid content rule value.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}

		$rules = Content_Rules::get_content_rules();

		if ( ! isset( $rules[ $slug ] ) ) {
			// The premium newsletter rule is named here rather than read from
			// get_premium_newsletter_rules(), which asks the ESP for its lists, so a save
			// behaves the same whether or not they load. It has no options to check.
			// Any other slug is kept only if the taxonomy is registered.
			if ( 'newsletters' !== $slug && ! get_taxonomy( $slug ) ) {
				return self::unavailable_content_rule_error( $slug );
			}
			$rules[ $slug ] = [];
		}

		$rule  = $rules[ $slug ];
		$input = $content_rule['value'] ?? [];
		$value = array_values( array_filter( array_map( 'sanitize_text_field', $input ) ) );
		if ( 'newsletters' === $slug && ! $value && [] !== ( $content_rule['value'] ?? null ) ) {
			// Saved empty, the rule would restrict every list. See Content_Rules::is_all_lists_rule().
			return new \WP_Error( 'invalid_content_rule_value', __( 'Invalid content rule value.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		if ( ! empty( $rule['options'] ) ) {
			$allowed = array_column( $rule['options'], 'value' );
			$invalid = array_diff( $value, $allowed );
			if ( 'post_types' === $slug ) {
				// A post type that isn't registered right now is kept: it matches no post
				// being read, and applies again if it comes back, as when the Collections
				// module is turned off and on. One that is registered but not offered is refused.
				$invalid = array_filter( $invalid, 'post_type_exists' );
			}
			if ( ! empty( $invalid ) ) {
				return new \WP_Error(
					'invalid_content_rule_value',
					sprintf(
						/* translators: 1: content rule name, 2: comma-separated values. */
						__( 'The content rule "%1$s" includes values that aren\'t available on this site: %2$s.', 'newspack-plugin' ),
						$rule['name'] ?? $slug,
						implode( ', ', $invalid )
					),
					[ 'status' => 400 ]
				);
			}
		}

		$exclusion = isset( $content_rule['exclusion'] ) ? boolval( $content_rule['exclusion'] ) : false;

		$sanitized_rule = [
			'slug'  => $slug,
			'value' => $value,
		];
		if ( $exclusion ) {
			$sanitized_rule['exclusion'] = $exclusion;
		}

		return $sanitized_rule;
	}

	/**
	 * The error for a content rule whose slug isn't offered and isn't a registered taxonomy.
	 *
	 * @param string $slug The rule slug.
	 *
	 * @return \WP_Error
	 */
	private static function unavailable_content_rule_error( $slug ) {
		return new \WP_Error(
			'invalid_content_rule_slug',
			sprintf(
				/* translators: %s: content rule slug. */
				__( 'The content rule "%s" isn\'t available on this site. Turn this rule off in the gate editor to save the gate.', 'newspack-plugin' ),
				$slug
			),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Sanitize the gate post status.
	 *
	 * An unrecognised status falls back to the stored one, read under the same guard
	 * as the other stored reads in this class: sanitization runs ahead of the route's
	 * `permission_callback`, and a caller who cannot save the gate gets `draft`, which
	 * leaves the request to fail on permissions as it would have anyway.
	 *
	 * @param string $status Post status.
	 * @param int    $gate_id Gate ID.
	 *
	 * @return string The sanitized post status.
	 */
	public static function sanitize_status( $status, $gate_id ) {
		$sanitized = sanitize_text_field( $status );
		$valid = in_array( $sanitized, Content_Gate::get_post_statuses(), true );
		if ( ! $valid ) {
			$sanitized = self::caller_can_save_gate( $gate_id ) ? get_post_status( $gate_id ) : 'draft';
		}
		return $sanitized;
	}
}
