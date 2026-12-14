import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

import { saveListOrder } from './sections-api';
import type { SubscriptionListRow } from './types';

const LISTS_PATH = '/newspack-newsletters/v1/lists';

interface UseListsData {
	lists: SubscriptionListRow[];
	isLoading: boolean;
	error: unknown;
	reload: () => Promise< void >;
	patchList: ( dbId: number, patch: Partial< SubscriptionListRow > ) => Promise< SubscriptionListRow >;
	reorderLists: ( dbIds: number[] ) => Promise< void >;
}

export default function useListsData(): UseListsData {
	const [ lists, setLists ] = useState< SubscriptionListRow[] >( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState< unknown >( null );
	const sequencesRef = useRef< Map< number, number > >( new Map() );
	const queuesRef = useRef< Map< number, Promise< SubscriptionListRow > > >( new Map() );
	const confirmedRef = useRef< Map< number, SubscriptionListRow > >( new Map() );

	const load = useCallback( async () => {
		setIsLoading( true );
		setError( null );
		try {
			const response = await apiFetch< SubscriptionListRow[] >( { path: LISTS_PATH } );
			const next = Array.isArray( response ) ? response : [];
			setLists( next );
			const confirmed = new Map< number, SubscriptionListRow >();
			next.forEach( row => {
				if ( row?.db_id !== undefined && row?.db_id !== null ) {
					confirmed.set( row.db_id, row );
				}
			} );
			confirmedRef.current = confirmed;
		} catch ( err ) {
			setError( err );
		} finally {
			setIsLoading( false );
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	const patchList = useCallback( ( dbId: number, patch: Partial< SubscriptionListRow > ): Promise< SubscriptionListRow > => {
		const seq = ( sequencesRef.current.get( dbId ) || 0 ) + 1;
		sequencesRef.current.set( dbId, seq );
		setLists( current => current.map( row => ( row.db_id === dbId ? { ...row, ...patch } : row ) ) );
		const previous = queuesRef.current.get( dbId ) || Promise.resolve();
		const next: Promise< SubscriptionListRow > = previous
			.catch( () => {} )
			.then( async () => {
				try {
					const response = await apiFetch< SubscriptionListRow >( {
						path: `${ LISTS_PATH }/${ dbId }`,
						method: 'PATCH',
						data: patch,
					} );
					const previousConfirmed = confirmedRef.current.get( dbId );
					confirmedRef.current.set( dbId, previousConfirmed ? { ...previousConfirmed, ...response } : response );
					if ( sequencesRef.current.get( dbId ) === seq ) {
						setLists( current => current.map( row => ( row.db_id === dbId ? { ...row, ...response } : row ) ) );
					}
					return response;
				} catch ( err ) {
					if ( sequencesRef.current.get( dbId ) === seq ) {
						const confirmed = confirmedRef.current.get( dbId );
						if ( confirmed ) {
							setLists( current => current.map( row => ( row.db_id === dbId ? confirmed : row ) ) );
						}
					}
					throw err;
				}
			} );
		queuesRef.current.set( dbId, next );
		return next;
	}, [] );

	const reorderLists = useCallback(
		async ( dbIds: number[] ): Promise< void > => {
			setLists( current => {
				const slots = current.map( ( row, index ) => ( dbIds.includes( row.db_id ) ? index : -1 ) ).filter( index => index >= 0 );
				const next = [ ...current ];
				slots.forEach( ( slot, position ) => {
					next[ slot ] = current.find( row => row.db_id === dbIds[ position ] ) as SubscriptionListRow;
				} );
				return next;
			} );
			try {
				await saveListOrder( dbIds );
			} catch ( err ) {
				await load();
				throw err;
			}
		},
		[ load ]
	);

	return { lists, isLoading, error, reload: load, patchList, reorderLists };
}
