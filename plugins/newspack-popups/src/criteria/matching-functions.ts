/* eslint-disable eqeqeq */

import type { Criteria, SegmentConfig } from './utils';

/**
 * A built-in matching function, referenced by name from a criteria's
 * `matchingFunction` config (see `registerCriteria()` in `./utils`). Bound to
 * the owning `Criteria` before being called via `criteria.matches()`.
 */
type BuiltinMatchingFunction = ( criteria: Criteria, config: SegmentConfig ) => boolean;

/** One end of a `date_range` bound: an absolute calendar date or a relative day offset from today. */
interface DateBound {
	type?: string;
	date?: unknown;
	days?: number;
}

/** A `date_range` segment config value: inclusive `{ start, end }` bounds. */
interface DateRangeBounds {
	start?: DateBound;
	end?: DateBound;
}

/**
 * Normalizes a reader value into an array for list matching. Mirrors the server
 * `Newspack\Reader_Activation\Promoted_Fields::parse_list_value()`: ActiveCampaign
 * wraps multi-select values with leading/trailing `||` (`||A||B||`); require both
 * ends so a normal string containing `||` mid-value is left intact.
 *
 * @param {*} value The reader value.
 * @return {*} An array of values when pipe-delimited, otherwise the value unchanged.
 */
const parseReaderListValue = ( value: unknown ): unknown => {
	if ( typeof value === 'string' && value.startsWith( '||' ) && value.endsWith( '||' ) ) {
		return value
			.split( '||' )
			.map( item => item.trim() )
			.filter( item => '' !== item );
	}
	return value;
};

// Month and day ranges are bounded (01-12, 01-31) so a digit-shaped but impossible
// date like '2026-13-45' is rejected rather than sorting above every real date.
// Shape only — isCalendarDate() below rejects a day that doesn't exist in its month.
// Mirrors Date_Value::CALENDAR_DATE_PATTERN (newspack-plugin) and the criterion
// schema pattern in class-newspack-segments-model.php.
const ISO_DATE = /^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/;

// A time-of-day component as the pull-time normalizer emits it (ATOM) or a
// provider sends it: 'T' or a space, HH:MM, optional seconds and fraction,
// optional zone. Mirrors Date_Value::TIME_SUFFIX_PATTERN (newspack-plugin).
const ISO_TIME_SUFFIX = /^[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?( ?(Z|[+-]\d{2}:?\d{2}))?$/;

/**
 * Whether a shape-valid `YYYY-MM-DD` names a day that actually exists.
 *
 * The bounded regex still admits `2026-02-30`, which sorts perfectly well between
 * real dates — so as a stored value it would match a window it isn't in, and as a
 * saved bound it would silently shift one edge of that window. Applied to both
 * sides, since a criterion value can be saved through paths that don't validate
 * against the segment schema.
 *
 * @param {string} candidate A `YYYY-MM-DD` string that already passed ISO_DATE.
 * @return {boolean} Whether the date exists.
 */
const isCalendarDate = ( candidate: string ): boolean => {
	const [ year, month, day ] = candidate.split( '-' ).map( Number );
	// setFullYear() rather than the constructor: `new Date( year, … )` maps
	// years 0–99 into 1900–1999, which would reject a real (if mistyped)
	// year-0026 date that the PHP mirror's checkdate() accepts.
	const date = new Date( 0, 0, 1 );
	date.setFullYear( year, month - 1, day );
	// The year-zero rejection mirrors PHP: checkdate() has no year zero.
	return 0 !== year && date.getFullYear() === year && date.getMonth() === month - 1 && date.getDate() === day;
};

/**
 * Reduces a stored date value to a calendar date, or null when it isn't one.
 *
 * Takes the date part as written — `2026-01-15T23:30:00-06:00` resolves to `2026-01-15` for every
 * reader regardless of their timezone, which is what the publisher sees in the ESP.
 * The ISO check is load-bearing, not defensive: a legacy un-normalized value like
 * `03/04/2026` slices to a perfectly comparable string that sorts below every ISO
 * date, so skipping validation produces confident wrong matches rather than none.
 * The whole string is validated, not just its first ten characters: a value the
 * normalizer refused to trust ('2026-01-15 TBD') must not match as its
 * ISO-looking prefix. Mirrors Date_Value::to_calendar_date() (newspack-plugin).
 *
 * @param {*} value The stored reader value.
 * @return {?string} A `YYYY-MM-DD` string, or null.
 */
const toCalendarDate = ( value: unknown ): string | null => {
	if ( typeof value !== 'string' ) {
		return null;
	}
	const trimmed = value.trim();
	const candidate = trimmed.slice( 0, 10 );
	if ( ! ISO_DATE.test( candidate ) || ! isCalendarDate( candidate ) ) {
		return null;
	}
	const suffix = trimmed.slice( 10 );
	if ( suffix && ! ISO_TIME_SUFFIX.test( suffix ) ) {
		return null;
	}
	return candidate;
};

/**
 * Resolves one end of a date range to a calendar date.
 *
 * Relative bounds resolve against the browser's today, which is what makes a
 * rolling window ("last 30 days") stay current without the segment being edited.
 *
 * @param {*} bound `{ type: 'absolute', date }` or `{ type: 'relative', days }`.
 * @return {?string} A `YYYY-MM-DD` string, or null when the bound is unusable.
 */
const resolveDateBound = ( bound: DateBound | null | undefined ): string | null => {
	if ( ! bound || typeof bound !== 'object' ) {
		return null;
	}
	if ( 'absolute' === bound.type ) {
		return toCalendarDate( bound.date );
	}
	if ( 'relative' === bound.type && Number.isInteger( bound.days ) ) {
		const date = new Date();
		// `Number.isInteger` above rejects `undefined`, so `days` is present here.
		date.setDate( date.getDate() + bound.days! );
		// An offset past the Date range yields an Invalid Date, whose components
		// format to the truthy string 'NaN-NaN-NaN'. As an end bound that compares
		// as satisfied, widening the window to everyone — the opposite of the
		// fail-closed contract below. Return null so the caller rejects it.
		if ( Number.isNaN( date.getTime() ) ) {
			return null;
		}
		// Built from local components on purpose: toISOString() converts to UTC and
		// would land on the wrong day for anyone west of Greenwich.
		const year = String( date.getFullYear() ).padStart( 4, '0' );
		const month = String( date.getMonth() + 1 ).padStart( 2, '0' );
		const day = String( date.getDate() ).padStart( 2, '0' );
		const resolved = `${ year }-${ month }-${ day }`;
		// An offset large enough to leave four-digit years produces a string that
		// sorts wrongly against real dates (a negative year sorts below everything,
		// a five-digit one above). Reject it so the caller fails closed.
		return ISO_DATE.test( resolved ) ? resolved : null;
	}
	return null;
};

/**
 * Common matching functions that can be used by criteria.
 */
const matchingFunctions: Record< string, BuiltinMatchingFunction > = {
	/**
	 * Matches the exact value of the criteria against the segment config.
	 */
	default: ( criteria, config ) => criteria.value === config.value,
	/**
	 * Matches the criteria value against a list provided by the segment config,
	 * returns true if the value is on the list.
	 *
	 * If the criteria value is an array, it returns true if any of the values
	 * are on the list.
	 */
	list__in: ( criteria, config ) => {
		let list: unknown = config.value;
		if ( typeof list === 'string' ) {
			list = list.split( ',' ).map( item => item.trim() );
		}
		if ( ! Array.isArray( list ) ) {
			return false;
		}
		const readerValue = parseReaderListValue( criteria.value );
		if ( Array.isArray( readerValue ) ) {
			return readerValue.some( value => list.some( configValue => configValue == value ) );
		}
		if ( ! readerValue || ! list.some( configValue => configValue == readerValue ) ) {
			return false;
		}
		return true;
	},
	/**
	 * Matches the criteria value against a list provided by the segment config,
	 * returns true if the value is empty or not on the list.
	 *
	 * If the criteria value is an array, it returns true if none of the values
	 * are on the list.
	 */
	list__not_in: ( criteria, config ) => {
		let list: unknown = config.value;
		if ( typeof list === 'string' ) {
			list = list.split( ',' ).map( item => item.trim() );
		}
		if ( ! Array.isArray( list ) ) {
			return true;
		}
		const readerValue = parseReaderListValue( criteria.value );
		if ( Array.isArray( readerValue ) ) {
			return ! readerValue.some( value => list.some( configValue => configValue == value ) );
		}
		if ( ! readerValue || ! list.some( configValue => configValue == readerValue ) ) {
			return true;
		}
		return false;
	},
	/**
	 * Matches the criteria value against a range of 'min' and 'max' provided by
	 * the segment config.
	 */
	range: ( criteria, config ) => {
		// Reader values arrive as `unknown`; treat as numeric here, mirroring the
		// coercion `isNaN` and the `<`/`>` operators apply to the raw value at runtime.
		const readerValue = criteria.value as number;
		if ( isNaN( readerValue ) ) {
			return false;
		}
		// `config.value` is authored via the segment builder's range control, which
		// stores `{ min, max }` for a 'range' criteria; the hasBound/hasMax guards
		// below handle an absent bound at runtime.
		const { min, max } = config.value as { min: number; max: number };
		// Treat only genuinely-absent bounds ( undefined / null / '' ) as unbounded, so a
		// min or max of 0 is still enforced. This matches the server's (float) compare only
		// while a bound is present: the server floors an absent min at 0 and caps an absent
		// max at PHP_INT_MAX ( class-promoted-fields.php ), whereas an absent bound here is
		// fully unbounded, so the two diverge for a negative reader value with no lower
		// bound. The isNaN guard above also fails closed where the server coerces a
		// non-numeric reader value to 0.0. ESP numeric fields are typically non-negative,
		// so the divergence is narrow in practice.
		const hasBound = ( value: unknown ): boolean => undefined !== value && null !== value && '' !== value;
		// A max of 0 or less is invalid and is discarded, so it never bounds the value.
		// The segment editor stores max: 0 when the Max bound is unticked, and the
		// pre-criteria migration stored it for every "at least N" segment; the model
		// drops it on save and read, and this keeps a client with older stored
		// criteria in agreement. A fractional max (e.g. 0.8) is still a bound.
		const hasMax = hasBound( max ) && Number( max ) > 0;
		if ( ( hasBound( min ) && readerValue < min ) || ( hasMax && readerValue > max ) ) {
			return false;
		}
		return true;
	},
	/**
	 * Matches a stored true/false value against the 'yes' or 'no' a segment saves
	 * for it. Truthiness decides, as PHP's empty() reads it, so a reader holding
	 * no value counts as 'no'. Mirrors the boolean branch of the server's
	 * `Promoted_Fields::evaluate_field()` (newspack-plugin), so a checkbox field
	 * reads the same in a segment as in an access rule. One departure is on
	 * purpose: a segment value other than 'yes' or 'no' matches nobody, where the
	 * server falls back to truthiness, so a criterion this can't read never
	 * widens the segment.
	 */
	boolean: ( criteria, config ) => {
		const value = criteria.value;
		const isTruthy = !! value && '0' !== value && ! ( typeof value === 'object' && ! Object.keys( value ).length );
		switch ( String( config.value ).toLowerCase() ) {
			case 'yes':
				return isTruthy;
			case 'no':
				return ! isTruthy;
		}
		return false;
	},
	/**
	 * Matches an ESP date value against a { start, end } window where each bound is
	 * either an absolute calendar date or an offset in days from today. An absent
	 * bound is unbounded; both bounds are inclusive.
	 *
	 * Comparison is lexicographic on validated `YYYY-MM-DD` strings, which sort
	 * chronologically, so no date arithmetic is involved in the compare itself.
	 */
	date_range: ( criteria, config ) => {
		const value = toCalendarDate( criteria.value );
		if ( ! value ) {
			return false;
		}
		const bounds = config.value as DateRangeBounds | null;
		if ( ! bounds || typeof bounds !== 'object' || Array.isArray( bounds ) ) {
			return false;
		}
		// A bound that is present but unusable fails closed — silently dropping it
		// would widen the segment to readers the publisher never asked for. The
		// check is on presence, not truthiness: a bound stored as null, 0 or ''
		// is present-but-unusable too, and must land in resolveDateBound()'s
		// rejection rather than read as "no bound was set". (This is stricter
		// than the range matcher, whose absent min/max forgive null and '' — a
		// numeric bound has no object shape to get wrong, so nothing there
		// distinguishes a broken bound from a cleared one.)
		if ( undefined !== bounds.start ) {
			const start = resolveDateBound( bounds.start );
			if ( ! start || value < start ) {
				return false;
			}
		}
		if ( undefined !== bounds.end ) {
			const end = resolveDateBound( bounds.end );
			if ( ! end || value > end ) {
				return false;
			}
		}
		return true;
	},
};

export default matchingFunctions;
