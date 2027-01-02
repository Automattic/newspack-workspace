/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { select } from '@wordpress/data';
import { formatCount, formatSiteDate, formatSiteDateTime } from 'newspack-components';
import { NAMESPACE as storeNamespace } from '../store/constants';
import type { Field } from '../store/types';

export interface FieldElement {
	value: unknown;
	label: unknown;
}

export const getFieldElements = ( field: Field ): FieldElement[] | undefined => {
	if ( ! field.is_filterable || 'no' === field.is_filterable ) {
		return undefined;
	}
	if ( field.options?.length ) {
		return field.options;
	}
	if ( field.type === 'boolean' ) {
		return [
			{ value: true, label: __( 'Yes', 'newspack-story-budget' ) },
			{ value: false, label: __( 'No', 'newspack-story-budget' ) },
		];
	}
	// Fallback to unique values.
	const values = getUniqueValues( field );
	if ( ! values.length ) {
		return undefined;
	}
	return values.map( value => ( {
		value,
		label: value,
	} ) );
};

/**
 * The DataViews field type for a Story Budget field.
 *
 * DataViews offers the "is all" operator only on its `array` type, and
 * right-aligns `number` columns, which suits counts but not a field that
 * shows a label picked from its options.
 *
 * @param field The Story Budget field.
 * @return The DataViews field type.
 */
export const getDataViewsType = ( field: Field ): string => {
	if ( field.is_multiple ) {
		return 'array';
	}
	if ( field.options?.length && [ 'number', 'integer' ].includes( field.type ) ) {
		return 'text';
	}
	return field.type;
};

export const getFilterByOperators = ( field: Field ): string[] => {
	if ( field.is_multiple ) {
		return [ 'isAny', 'isNone', 'isAll' ];
	}
	if ( field.type === 'boolean' ) {
		return [ 'is' ];
	}
	return [ 'isAny', 'isNone' ];
};

/**
 * Whether a field has no value. Only null, undefined and an empty string count:
 * 0 and false are values, shown as "0" and "No".
 *
 * @param value The field value.
 * @return Whether the value is empty.
 */
export const isEmptyValue = ( value: unknown ): boolean => value === null || value === undefined || value === '';

/**
 * Whether two field values would be stored as the same value.
 *
 * A story leaves out its empty fields, while a cleared control reports `null` or an empty list, and
 * a multi-value control builds a new array on every change, in its own order. Neither is a change to
 * save, and saving an empty value over an already empty field makes the API answer with an error.
 *
 * @param a The first value.
 * @param b The second value.
 * @return Whether the values are the same.
 */
export const isSameValue = ( a: unknown, b: unknown ): boolean => {
	if ( Array.isArray( a ) && Array.isArray( b ) ) {
		return a.length === b.length && a.every( value => b.includes( value ) );
	}
	const isEmpty = ( value: unknown ) => isEmptyValue( value ) || ( Array.isArray( value ) && ! value.length );
	return a === b || ( isEmpty( a ) && isEmpty( b ) );
};

const COUNT_FIELDS = [ 'word_count', 'image_count' ];

export const getDisplayValue = ( field: Field, value: unknown ): unknown => {
	if (
		isEmptyValue( value ) ||
		( Array.isArray( value ) && ! value.length ) ||
		( [ 'date', 'datetime', 'text', 'longtext' ].includes( field.type ) && ! value )
	) {
		return null;
	}
	if ( field.options?.length ) {
		const options = field.options;
		if ( Array.isArray( value ) ) {
			value = value.map( v => options.find( o => o.value === v )?.label || v );
		}
		value = options.find( o => o.value === value )?.label || value;
	}
	if ( field.type === 'date' ) {
		return formatSiteDate( value as string | number );
	}
	if ( field.type === 'datetime' ) {
		return formatSiteDateTime( value as string | number );
	}
	if ( field.type === 'boolean' ) {
		return value ? __( 'Yes', 'newspack-story-budget' ) : __( 'No', 'newspack-story-budget' );
	}
	if ( Array.isArray( value ) ) {
		return value.join( ', ' );
	}
	if ( COUNT_FIELDS.includes( field.slug ) && Number.isFinite( Number( value ) ) ) {
		return formatCount( value as number );
	}
	return value;
};

export const getUniqueValues = ( field: Field ): unknown[] => {
	const stories = select( storeNamespace ).getAllStories();
	return stories
		.map( ( story: Record< string, unknown > ) => story[ field.slug ] )
		.flat()
		.filter( ( value: unknown, index: number, self: unknown[] ) => value && self.indexOf( value ) === index );
};
