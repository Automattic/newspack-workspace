import { useCallback, useEffect, useState } from '@wordpress/element';

import { fetchSections, saveSectionOrder } from './sections-api';
import type { ListSection } from './types';

interface UseSectionsData {
	sections: ListSection[];
	isLoading: boolean;
	error: unknown;
	reload: () => Promise< void >;
	reorderSections: ( ids: number[] ) => Promise< void >;
}

export default function useSectionsData(): UseSectionsData {
	const [ sections, setSections ] = useState< ListSection[] >( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState< unknown >( null );

	const reload = useCallback( async () => {
		setError( null );
		try {
			const response = await fetchSections();
			setSections( Array.isArray( response ) ? response : [] );
		} catch ( err ) {
			setError( err );
		} finally {
			setIsLoading( false );
		}
	}, [] );

	useEffect( () => {
		reload();
	}, [ reload ] );

	const reorderSections = useCallback(
		async ( ids: number[] ) => {
			setSections( current => ids.map( id => current.find( section => section.id === id ) ).filter( Boolean ) as ListSection[] );
			try {
				setSections( await saveSectionOrder( ids ) );
			} catch ( err ) {
				await reload();
				throw err;
			}
		},
		[ reload ]
	);

	return { sections, isLoading, error, reload, reorderSections };
}
