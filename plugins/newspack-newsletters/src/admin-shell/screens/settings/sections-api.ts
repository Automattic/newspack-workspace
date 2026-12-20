import apiFetch from '@wordpress/api-fetch';

import type { ListSection, SubscriptionListRow } from './types';

const SECTIONS_PATH = '/newspack-newsletters/v1/lists/sections';
const LISTS_ORDER_PATH = '/newspack-newsletters/v1/lists/order';

export interface SectionFields {
	name: string;
	description: string;
}

export function fetchSections(): Promise< ListSection[] > {
	return apiFetch< ListSection[] >( { path: SECTIONS_PATH } );
}

export function saveSection( id: number | null, fields: SectionFields ): Promise< ListSection > {
	return apiFetch< ListSection >( {
		path: id ? `${ SECTIONS_PATH }/${ id }` : SECTIONS_PATH,
		method: id ? 'PATCH' : 'POST',
		data: fields,
	} );
}

export function deleteSection( id: number ): Promise< { deleted: boolean } > {
	return apiFetch( { path: `${ SECTIONS_PATH }/${ id }`, method: 'DELETE' } );
}

export function saveSectionOrder( ids: number[] ): Promise< ListSection[] > {
	return apiFetch< ListSection[] >( { path: `${ SECTIONS_PATH }/order`, method: 'PUT', data: { ids } } );
}

export function saveListOrder( ids: number[] ): Promise< { reordered: boolean } > {
	return apiFetch( { path: LISTS_ORDER_PATH, method: 'PUT', data: { ids } } );
}

/** Lists of one section, or of no section when `section` is null. */
export interface ListGroup {
	section: ListSection | null;
	lists: SubscriptionListRow[];
}

/**
 * Group lists the way the reader's Newsletters page does: the lists without a
 * section first, then each section in order. Lists keep the order they come in,
 * and sections without lists are left out.
 *
 * @param lists    Lists, in order.
 * @param sections Sections, in order.
 * @return Groups that hold at least one list.
 */
export function groupListsBySection( lists: SubscriptionListRow[], sections: ListSection[] ): ListGroup[] {
	const groups: ListGroup[] = [ { section: null, lists: [] }, ...sections.map( section => ( { section, lists: [] } ) ) ];
	lists.forEach( list => {
		const group = groups.find( candidate => candidate.section && candidate.section.id === list.section_id ) || groups[ 0 ];
		group.lists.push( list );
	} );
	return groups.filter( group => group.lists.length > 0 );
}

/**
 * Move one item of an array.
 *
 * @param items Items.
 * @param from  Index of the item to move.
 * @param to    Index it moves to.
 * @return A new array.
 */
export function moveItem< T >( items: T[], from: number, to: number ): T[] {
	const next = [ ...items ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );
	return next;
}
