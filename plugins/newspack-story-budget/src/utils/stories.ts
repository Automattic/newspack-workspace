import { dateI18n, getDate } from '@wordpress/date';

import type { Field, StoriesView, Story } from '../store/types';

/**
 * Story field values, and the DataViews filter `value` these are compared
 * against, are dynamically shaped per field (scalar for single-value fields,
 * array for multi-value/"any of" filters, a `{ value, unit }` object for
 * relative-date filters) with no static contract -- this whole module
 * duck-types them the same way the original JS did, narrowing `unknown` only
 * where a comparison operator or method call requires it.
 */

/** The `value` shape a relative-date operator (`inThePast`/`over`) filters on. */
interface RelativeDateValue {
	value: number;
	unit: string;
}

const DATE_TYPES = [ 'date', 'datetime' ];
const DATE_OPERATORS = [ 'on', 'notOn', 'before', 'after', 'beforeInc', 'afterInc', 'between', 'inThePast', 'over' ];
const RELATIVE_OPERATORS = [ 'inThePast', 'over' ];

const toFilterDay = ( value: string ): string => ( /^\d{4}-\d{2}-\d{2}$/.test( value ) ? value : dateI18n( 'Y-m-d', getDate( value ) ) );

const toSiteDay = ( timestamp: unknown ): string | null => {
	const seconds = Number( timestamp );
	return timestamp && Number.isFinite( seconds ) ? dateI18n( 'Y-m-d', seconds * 1000 ) : null;
};

const subtractFromNow = ( amount: number, unit: string ): Date => {
	const date = new Date();
	if ( 'days' === unit || 'weeks' === unit ) {
		date.setDate( date.getDate() - amount * ( 'weeks' === unit ? 7 : 1 ) );
		return date;
	}
	const day = date.getDate();
	date.setDate( 1 );
	if ( 'months' === unit ) {
		date.setMonth( date.getMonth() - amount );
	} else if ( 'years' === unit ) {
		date.setFullYear( date.getFullYear() - amount );
	}
	const lastDay = new Date( date.getFullYear(), date.getMonth() + 1, 0 ).getDate();
	date.setDate( Math.min( day, lastDay ) );
	return date;
};

const matchesDate = ( timestamp: unknown, operator: string, rawValue: unknown ): boolean => {
	const day = toSiteDay( timestamp );
	let value: unknown = rawValue;
	if ( 'between' === operator ) {
		value = ( rawValue as string[] ).map( toFilterDay );
	} else if ( ! RELATIVE_OPERATORS.includes( operator ) ) {
		value = toFilterDay( rawValue as string );
	}
	switch ( operator ) {
		case 'on':
			return day === value;
		case 'notOn':
			return day !== value;
		case 'before':
			return null !== day && day < ( value as string );
		case 'after':
			return null !== day && day > ( value as string );
		case 'beforeInc':
			return null !== day && day <= ( value as string );
		case 'afterInc':
			return null !== day && day >= ( value as string );
		case 'between': {
			const range = value as string[];
			return null !== day && day >= range[ 0 ] && day <= range[ 1 ];
		}
		case 'inThePast': {
			if ( null === day ) {
				return false;
			}
			const ms = Number( timestamp ) * 1000;
			const relative = value as RelativeDateValue;
			return ms >= subtractFromNow( relative.value, relative.unit ).getTime() && ms <= Date.now();
		}
		case 'over': {
			const relative = value as RelativeDateValue;
			return null !== day && Number( timestamp ) * 1000 < subtractFromNow( relative.value, relative.unit ).getTime();
		}
		default:
			return true;
	}
};

const hasDateValue = ( operator: string, value: unknown ): boolean => {
	if ( 'between' === operator ) {
		return Array.isArray( value ) && 2 === value.length && ( value as unknown[] ).every( v => v );
	}
	if ( 'inThePast' === operator || 'over' === operator ) {
		const relative = value as { value?: unknown; unit?: unknown } | null | undefined;
		return relative?.value !== undefined && relative?.value !== null && relative?.value !== '' && !! relative?.unit;
	}
	return !! value;
};

export const filter = ( stories: Story[], fields: Field[], view: Pick< StoriesView, 'filters' > ): Story[] => {
	for ( const filterEntry of view.filters ) {
		const { value, field } = filterEntry;
		// DataViews always sets an operator on a filter; the store models it optional defensively.
		const operator = filterEntry.operator!;
		const fieldObject = fields.find( f => f.slug === field );

		if ( fieldObject && DATE_TYPES.includes( fieldObject.type ) && DATE_OPERATORS.includes( operator ) ) {
			if ( hasDateValue( operator, value ) ) {
				stories = stories.filter( story => matchesDate( story?.[ field ], operator, value ) );
			}
			continue;
		}

		if ( ! fieldObject?.is_filterable || 'no' === fieldObject.is_filterable ) {
			continue;
		}

		if ( value === null || value === undefined || value === '' || ( Array.isArray( value ) && ! value.length ) ) {
			continue;
		}

		stories = stories.filter( story => {
			const fieldValue = story?.[ field ] ?? '';

			switch ( operator ) {
				case 'is':
					return fieldValue === value;
				case 'isNot':
					return fieldValue !== value;
				case 'isAny':
					if ( fieldObject.is_multiple ) {
						return ( value as unknown[] ).some( v => ( fieldValue as unknown[] ).includes( v ) );
					}
					return ( value as unknown[] ).includes( fieldValue );
				case 'isNone':
					if ( fieldObject.is_multiple ) {
						return ! ( value as unknown[] ).some( v => ( fieldValue as unknown[] ).includes( v ) );
					}
					return ! ( value as unknown[] ).includes( fieldValue );
				case 'isAll':
					if ( fieldObject.is_multiple ) {
						return ( value as unknown[] ).every( v => ( fieldValue as unknown[] ).includes( v ) );
					}
					return ( value as unknown[] ).includes( fieldValue );
				default:
					return true;
			}
		} );
	}
	return stories;
};

export const sort = ( stories: Story[], fields: Field[], view: Pick< StoriesView, 'sort' > ): Story[] => {
	if ( view.sort?.field ) {
		const { field, direction } = view.sort;
		const fieldObject = fields.find( f => f.slug === field );

		if ( fieldObject?.is_sortable ) {
			stories = stories.sort( ( a, b ) => {
				const aValue = a?.[ field ] as string | number | undefined;
				const bValue = b?.[ field ] as string | number | undefined;
				if ( aValue === undefined && bValue === undefined ) {
					return 0;
				}
				if ( aValue === undefined ) {
					return 1;
				}
				if ( bValue === undefined ) {
					return -1;
				}
				if ( aValue < bValue ) {
					return direction === 'asc' ? -1 : 1;
				}
				if ( aValue > bValue ) {
					return direction === 'asc' ? 1 : -1;
				}
				return 0;
			} );
		}
	}
	return stories;
};
