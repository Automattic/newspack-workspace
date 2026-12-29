<?php
/**
 * Promoted Fields — registers integration-pulled fields as access rules and segmentation criteria.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation;

use Newspack\Access_Rules;
use Newspack\Reader_Data_Trust;
use Newspack\Reader_Activation\Integration;
use Newspack\Reader_Activation\Integrations\Date_Value;
use Newspack\Reader_Activation\Integrations\Incoming_Field;

defined( 'ABSPATH' ) || exit;

/**
 * Promoted Fields class.
 */
class Promoted_Fields {

	/**
	 * Cache for promoted fields.
	 *
	 * @var array|null
	 */
	private static $promoted_fields = null;

	/**
	 * Matching functions that predate the newspack-popups capability probe. Any
	 * newspack-popups build old enough to lack `supports_matching_function()`
	 * still resolves every one of these, so they never need gating — only
	 * operators introduced alongside or after the probe do.
	 *
	 * @var string[]
	 */
	private const BASELINE_MATCHING_FUNCTIONS = [ 'default', 'range', 'list__in', 'list__not_in' ];

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register' ], 15 );
	}

	/**
	 * Register promoted fields as access rules and segmentation criteria.
	 */
	public static function register() {
		$fields = self::get_promoted_fields();
		self::register_access_rules( $fields );
		self::register_segment_criteria( $fields );
	}

	/**
	 * Get all promoted fields from active integrations.
	 *
	 * @return array Promoted fields as [ namespaced_key => [ 'field' => Incoming_Field, 'integration' => Integration ] ].
	 */
	public static function get_promoted_fields() {
		if ( null !== self::$promoted_fields ) {
			return self::$promoted_fields;
		}

		$fields = [];

		if ( ! class_exists( '\Newspack\Reader_Activation\Integrations' ) ) {
			self::$promoted_fields = $fields;
			return $fields;
		}

		$integrations = Integrations::get_active_integrations();
		if ( ! is_array( $integrations ) ) {
			self::$promoted_fields = $fields;
			return $fields;
		}

		foreach ( $integrations as $integration ) {
			foreach ( $integration->get_enabled_incoming_fields() as $field ) {
				if ( ! $field->is_access_rule() && ! $field->is_segment_criteria() ) {
					continue;
				}
				// Namespace the key with the integration ID to avoid collisions.
				$namespaced_key            = $integration->get_id() . '__' . $field->get_key();
				$fields[ $namespaced_key ] = [
					'field'       => $field,
					'integration' => $integration,
				];
			}
		}

		/**
		 * Filters the promoted fields available as access rules and segmentation criteria.
		 *
		 * @param array $fields Promoted fields keyed by namespaced key.
		 */
		self::$promoted_fields = apply_filters( 'newspack_integration_promoted_fields', $fields );
		return self::$promoted_fields;
	}

	/**
	 * Reset the cached promoted fields. Useful for testing.
	 */
	public static function reset_cache() {
		self::$promoted_fields = null;
	}

	/**
	 * Get the display name for a promoted field, prefixed with the integration name.
	 *
	 * @param Incoming_Field $field       The field.
	 * @param Integration    $integration The integration.
	 *
	 * @return string
	 */
	private static function get_display_name( $field, $integration ) {
		return sprintf( '%s: %s', $integration->get_name(), $field->get_name() );
	}

	/**
	 * Register promoted fields as content gate access rules.
	 *
	 * @param array $fields Promoted fields.
	 */
	private static function register_access_rules( $fields ) {
		foreach ( $fields as $key => $entry ) {
			$field       = $entry['field'];
			$integration = $entry['integration'];

			if ( ! $field->is_access_rule() ) {
				continue;
			}
			$is_boolean          = 'boolean' === $field->get_value_type();
			$is_range            = ! $is_boolean && 'range' === $field->get_matching_function();
			$empty_grants_access = in_array( $field->get_matching_function(), [ 'list__not_in', 'range' ], true );
			$rule                = [
				'id'                  => $key,
				'name'                => self::get_display_name( $field, $integration ),
				'description'         => $field->get_description(),
				'options'             => $field->get_options(),
				// The options here are a list the provider already resolved, so
				// Access_Rules can't derive this: a dropdown the provider has no
				// choices for yet would register as free text. A range compares
				// numbers whatever options the provider lists.
				'has_options'         => ! $is_range && $field->takes_option_values(),
				'is_boolean'          => $is_boolean,
				'is_range'            => $is_range,
				// Read off the matching function, because that is what decides it:
				// `list__not_in` naming nothing excludes nobody, and `range` with no
				// bounds admits every reader holding a number. `list__in`,
				// `date_range` and `default` deny on an empty value instead.
				'empty_grants_access' => $empty_grants_access,
				// A boolean rule has no value to leave empty, and a field with its own
				// callback decides for itself. A blank text value would match a reader
				// whose stored value is itself blank, which the built-in ESPs never store.
				'empty_denies_access' => ! $empty_grants_access && ! $is_boolean && ! is_callable( $field->get_access_rule_callback() ),
				// Narrower than the flag's own definition, which counts any empty
				// value as unconfigured whichever way the rule then evaluates. Only the
				// granting ones are refused a save here; the denying ones save, and
				// `empty_denies_access` has the editors and the gates list warn.
				'requires_value'      => $empty_grants_access,
				// A key the browser also writes, or the ESP's copy of an outgoing
				// field fed from browser data, holds a value the browser can set,
				// so the rule matches nobody; the editor says so.
				'is_untrusted'        => ! Reader_Data_Trust::is_trusted_key( $field->get_key() ),
				'callback'            => function ( $user_id, $args ) use ( $field ) {
					return self::evaluate_field( $field, $user_id, $args );
				},
			];
			if ( $is_range ) {
				$rule['default']           = [];
				$rule['sanitize_callback'] = [ __CLASS__, 'sanitize_range_value' ];
			}
			Access_Rules::register_rule( $rule );
		}
	}

	/**
	 * Sanitize a range rule's value into the bounds `evaluate_field()` compares against.
	 *
	 * Either bound may be left blank, which leaves that side open; with both blank the
	 * rule is unconfigured, and an active gate refuses to save it. Anything else that
	 * can't be read as bounds is refused rather than stored, since `is_in_range()`
	 * would deny every reader on it.
	 *
	 * @param mixed $value The submitted value.
	 *
	 * @return array|\WP_Error The numeric bounds, keyed `min` and `max`, or an error.
	 */
	public static function sanitize_range_value( $value ) {
		if ( null === $value || '' === $value ) {
			return [];
		}
		if ( ! self::is_range_shape( $value ) ) {
			return new \WP_Error( 'invalid_range_value' );
		}
		$bounds = [];
		foreach ( [ 'min', 'max' ] as $bound ) {
			$submitted = $value[ $bound ] ?? null;
			if ( null === $submitted || '' === $submitted ) {
				continue;
			}
			if ( ! is_numeric( $submitted ) || ! is_finite( (float) $submitted ) ) {
				return new \WP_Error( 'invalid_range_value' );
			}
			$bounds[ $bound ] = (float) $submitted;
		}
		// An inverted range matches no reader, which is never what the operator meant.
		if ( isset( $bounds['min'], $bounds['max'] ) && $bounds['min'] > $bounds['max'] ) {
			return new \WP_Error( 'invalid_range_value' );
		}
		return $bounds;
	}

	/**
	 * Register promoted fields as popups segmentation criteria.
	 *
	 * @param array $fields Promoted fields.
	 */
	private static function register_segment_criteria( $fields ) {
		if ( ! class_exists( '\Newspack_Popups_Criteria' ) ) {
			return;
		}
		foreach ( $fields as $key => $entry ) {
			$field       = $entry['field'];
			$integration = $entry['integration'];

			if ( ! $field->is_segment_criteria() ) {
				continue;
			}
			$options           = $field->get_options();
			$matching_function = $field->get_matching_function();

			// Boolean fields get Yes/No options for segmentation. The reader holds
			// a real true or false, which exact matching never equates with 'yes'
			// or 'no', so these options take the matcher that reads them.
			if ( 'boolean' === $field->get_value_type() && empty( $options ) ) {
				$matching_function = 'boolean';
				$options           = [
					[
						'value' => 'yes',
						'label' => __( 'Yes', 'newspack-plugin' ),
					],
					[
						'value' => 'no',
						'label' => __( 'No', 'newspack-plugin' ),
					],
				];
			}

			// Prepend an empty "Any" option so the criterion can be left unset.
			if ( ! empty( $options ) ) {
				array_unshift(
					$options,
					[
						'value' => '',
						'label' => __( 'Any', 'newspack-plugin' ),
					]
				);
			}

			\Newspack_Popups_Criteria::register_criteria(
				$key,
				[
					'name'               => self::get_display_name( $field, $integration ),
					'category'           => 'integrations',
					'matching_function'  => self::supported_matching_function( $matching_function ),
					'matching_attribute' => $field->get_key(),
					'options'            => $options,
					'description'        => $field->get_description(),
				]
			);
		}
	}

	/**
	 * Resolve a matching function the installed newspack-popups can actually run.
	 *
	 * Newer operators ship here before newspack-popups is updated to match, and an
	 * old build leaves an unresolvable name as a raw string and then calls it —
	 * a TypeError that escapes segment matching and takes prompt display down
	 * sitewide, not just for that segment. Newer builds fail closed on their own,
	 * but that guard is exactly what a stale build lacks, so ask first and fall
	 * back to exact matching (a criterion that matches too narrowly, rather than
	 * one that breaks the page).
	 *
	 * @param string $matching_function The field's matching function.
	 * @return string A matching function the installed newspack-popups supports.
	 */
	private static function supported_matching_function( $matching_function ) {
		if ( in_array( $matching_function, self::BASELINE_MATCHING_FUNCTIONS, true ) ) {
			return $matching_function;
		}
		// An older newspack-popups has no such method. Its absence means "cannot
		// confirm support", which for anything past the baseline means don't emit it.
		if ( ! method_exists( '\Newspack_Popups_Criteria', 'supports_matching_function' ) ) {
			return 'default';
		}
		return \Newspack_Popups_Criteria::supports_matching_function( $matching_function ) ? $matching_function : 'default';
	}

	/**
	 * Evaluate a promoted field for a given user.
	 *
	 * @param Incoming_Field $field   The field.
	 * @param int            $user_id User ID.
	 * @param mixed          $args    Rule arguments (value to match against).
	 *
	 * @return bool Whether the field matches.
	 */
	private static function evaluate_field( $field, $user_id, $args ) {
		// Custom callback takes precedence.
		$callback = $field->get_access_rule_callback();
		if ( is_callable( $callback ) ) {
			return (bool) call_user_func( $callback, $user_id, $args );
		}

		// Only values the server wrote for a server-managed key count. Every
		// matching function fails on an untrusted key, and on a stored value the
		// server did not write, including the exclusion ones that would otherwise
		// pass a reader holding nothing. An unset value is still read as empty.
		if ( ! Reader_Data_Trust::is_trusted_key( $field->get_key() ) ) {
			return false;
		}
		$raw_value = Reader_Data_Trust::get_trusted_value( (int) $user_id, $field->get_key() );
		if ( null === $raw_value && Reader_Data_Trust::has_unmarked_value( (int) $user_id, $field->get_key() ) ) {
			return false;
		}
		$value = null === $raw_value ? false : self::decode_value( $raw_value );

		// Boolean fields: an access rule asks only for truthiness. A gate's rule
		// stores `true` and a block's the rule default `''`, and both end at the
		// truthiness return below, so a string other than 'yes'/'no' has to stay
		// on that path. 'yes'/'no' is what a segment saves; segments match in the
		// browser, so the string branch is the reading the `boolean` matcher in
		// newspack-popups has to agree with.
		if ( 'boolean' === $field->get_value_type() ) {
			$is_truthy = ! empty( $value );

			// A segment's 'yes'/'no', case-insensitive.
			if ( is_string( $args ) ) {
				$normalized = strtolower( $args );
				if ( 'yes' === $normalized ) {
					return $is_truthy;
				}
				if ( 'no' === $normalized ) {
					return ! $is_truthy;
				}
			}

			// Access rules, gate and block alike.
			return $is_truthy;
		}

		switch ( $field->get_matching_function() ) {
			case 'range':
				return self::is_in_range( $value, $args );
			case 'list__in':
				$user_values = self::parse_list_value( $value );
				return ! empty( array_intersect( (array) $args, $user_values ) );
			case 'list__not_in':
				$user_values = self::parse_list_value( $value );
				return empty( array_intersect( (array) $args, $user_values ) );
			case 'date_range':
				// A date rule has no range UI — it still holds one typed value and
				// still matches it exactly. Both sides go through the same normalizer:
				// the rule, because a publisher may write it in the provider's own
				// format ('03/04/2026') while the pull rewrites stored values to ISO;
				// and the stored value, because the pull only rewrites a reader's value
				// on that reader's next pull — until then it is still in the provider's
				// format, and the rule must not deny a reader over that timing.
				$stored_date = Date_Value::to_calendar_date(
					Date_Value::normalize( $value, $field->get_date_format(), $field->get_value_type() )
				);
				$rule_date   = Date_Value::to_calendar_date(
					Date_Value::normalize( $args, $field->get_date_format(), $field->get_value_type() )
				);
				return null !== $stored_date && $stored_date === $rule_date;
			default:
				// A rule on an options-backed field stores the chosen options as a list,
				// because that is the shape `has_options` makes the sanitizer require,
				// while the reader holds the single value the provider sent. Membership
				// is the comparison there; equality still decides wherever both sides
				// carry the same shape, which is every other field.
				if ( is_array( $args ) && ! is_array( $value ) ) {
					return in_array( $value, $args, true );
				}
				return $value === $args;
		}
	}

	/**
	 * Whether a reader's value falls inside a range rule's bounds.
	 *
	 * Fails closed wherever the comparison can't be made as the operator meant it. A
	 * reader holding no number is not read as 0, and a stored rule value that isn't
	 * a set of bounds matches nobody: text saved before range rules had a min/max
	 * control, or a list left from an options-backed field, would otherwise read as
	 * no bounds and admit every signed-in reader. An empty rule value is the
	 * unconfigured rule, with no bounds.
	 *
	 * @param mixed $value  The reader's decoded value.
	 * @param mixed $bounds The rule's stored value: `min` and `max`, each optional.
	 *
	 * @return bool
	 */
	private static function is_in_range( $value, $bounds ) {
		if ( null === $bounds || '' === $bounds ) {
			$bounds = [];
		}
		// A reader value too large for a float reads as infinite, which would pass
		// any minimum (or, if negative, any maximum).
		if ( ! self::is_range_shape( $bounds ) || ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
			return false;
		}
		foreach ( [ 'min', 'max' ] as $bound ) {
			$limit = $bounds[ $bound ] ?? '';
			if ( '' === $limit ) {
				continue;
			}
			// A bound too large for a float would compare as unbounded.
			if ( ! is_numeric( $limit ) || ! is_finite( (float) $limit ) ) {
				return false;
			}
			if ( 'min' === $bound ? (float) $value < (float) $limit : (float) $value > (float) $limit ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a value has the shape of range bounds: an array keyed by nothing but
	 * `min` and `max`. An empty array qualifies, as the unconfigured rule.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private static function is_range_shape( $value ) {
		return is_array( $value ) && [] === array_diff( array_keys( $value ), [ 'min', 'max' ] );
	}

	/**
	 * Decode a stored value from Reader_Data.
	 *
	 * @param mixed $value The raw stored value.
	 *
	 * @return mixed The decoded value.
	 */
	private static function decode_value( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$decoded = json_decode( $value, true );
		if ( null !== $decoded || 'null' === $value ) {
			return $decoded;
		}
		// Not valid JSON — return as-is.
		return $value;
	}

	/**
	 * Parse a value into an array for list matching.
	 *
	 * Recognizes ActiveCampaign's `||val1||val2||` multi-select delimiter so that
	 * matching against AC checkbox / multiselect fields works under 'list__in' /
	 * 'list__not_in' matching functions. Other multi-value formats fall through
	 * as a single-element list.
	 *
	 * @param mixed $value The decoded value.
	 *
	 * @return array
	 */
	private static function parse_list_value( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && '' !== $value ) {
			// AC always wraps multi-select values with leading and trailing `||`
			// (`||A||` for one selection, `||A||B||` for many). Require both ends to
			// match so a non-AC string that happens to contain `||` mid-value is left
			// alone.
			if ( str_starts_with( $value, '||' ) && str_ends_with( $value, '||' ) ) {
				$parts = array_map( 'trim', explode( '||', $value ) );
				return array_values( array_filter( $parts, static fn( $part ) => '' !== $part ) );
			}
			return [ $value ];
		}
		return [];
	}
}
Promoted_Fields::init();
