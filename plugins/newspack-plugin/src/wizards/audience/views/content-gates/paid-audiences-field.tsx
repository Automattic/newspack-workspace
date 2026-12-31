/**
 * Picks the audiences whose newsletters are for paying readers, from the site's
 * email provider.
 */

/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import { Stack } from '@wordpress/ui';
import { useMemo, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import { AutocompleteTokenField } from '../../../../../packages/components/src';

// The fields of a Newspack Newsletters send list that identify and name it.
type SendList = {
	provider: string;
	type: 'list' | 'sublist';
	entity_type: string;
	id: string;
	parent_id?: string;
	name: string;
};

type Token = { value: string; label: string };

const SEND_LISTS_PATH = '/newspack-newsletters/v1/send-lists';

const fetchSendLists = ( args: Record< string, string | string[] > ) => apiFetch< SendList[] >( { path: addQueryArgs( SEND_LISTS_PATH, args ) } );

// The token field knows an audience by one value, so the IDs travel inside it.
const toToken = ( { provider, list_id, sublist_id, label }: NewsletterAudience ): Token => ( {
	value: JSON.stringify( [ provider, list_id, sublist_id ] ),
	label,
} );

const fromToken = ( { value, label }: Token ): NewsletterAudience => {
	const [ provider, list_id, sublist_id ] = JSON.parse( value );
	return { provider, list_id, sublist_id, label };
};

const getEntityLabel = ( entityType: string ): string => {
	const labels: Record< string, string > = {
		group: __( 'group', 'newspack-plugin' ),
		tag: __( 'tag', 'newspack-plugin' ),
		segment: __( 'segment', 'newspack-plugin' ),
	};
	return labels[ entityType ] ?? entityType;
};

const getLabel = ( { entity_type, name }: SendList, listName?: string ): string => {
	// By entity, not type: some providers send to a segment as they do to a list, and
	// call both a list.
	if ( ! [ 'group', 'tag', 'segment' ].includes( entity_type ) ) {
		/* translators: %s: name of an audience or list in the email provider. */
		return sprintf( __( '%s (whole list)', 'newspack-plugin' ), name );
	}
	if ( listName ) {
		/* translators: 1: name of a group, tag or segment. 2: "group", "tag" or "segment". 3: name of the audience it belongs to. */
		return sprintf( __( '%1$s (%2$s in %3$s)', 'newspack-plugin' ), name, getEntityLabel( entity_type ), listName );
	}
	/* translators: 1: name of a group, tag or segment. 2: "group", "tag" or "segment". */
	return sprintf( __( '%1$s (%2$s)', 'newspack-plugin' ), name, getEntityLabel( entity_type ) );
};

/**
 * Search lists and sublists apart. ActiveCampaign answers a search that matches no
 * list with an error, which would hide the segments that do match. A failed sublist
 * search is a real failure: passing it over would offer a whole list as the only match.
 *
 * @param search Search term.
 */
const searchSendLists = async ( search: string ): Promise< SendList[] > => {
	const [ lists, sublists ] = await Promise.all( [
		fetchSendLists( { search, type: 'list' } ).catch( () => [] ),
		fetchSendLists( { search, type: 'sublist' } ),
	] );
	return [ ...lists, ...sublists ];
};

type PaidAudiencesFieldProps = {
	audiences: NewsletterAudience[];
	onChange: ( audiences: NewsletterAudience[] ) => void;
};

const PaidAudiencesField = ( { audiences, onChange }: PaidAudiencesFieldProps ) => {
	const [ error, setError ] = useState( '' );
	const lastSearch = useRef( 0 );
	const listNames = useRef< Record< string, string > >( {} );
	const tokens = useMemo( () => audiences.map( toToken ), [ audiences ] );

	// The token field finds an audience by its label, across every search it has made.
	// So a label, once given, stays with its audience and is never given to another:
	// a reused one would select both, and a changed one would drop a saved audience.
	const labels = useRef( new Map< string, string >() );
	tokens.forEach( ( { value, label } ) => labels.current.set( value, label ) );
	const claimLabel = ( value: string, label: string, id: string ): string => {
		const claimed = labels.current.get( value );
		if ( claimed ) {
			return claimed;
		}
		const taken = [ ...labels.current.values() ];
		let unique = label;
		while ( taken.includes( unique ) ) {
			unique += ` #${ id }`;
		}
		labels.current.set( value, unique );
		return unique;
	};

	const fetchListNames = async ( sendLists: SendList[] ) => {
		const unnamed = [ ...new Set( sendLists.map( ( { parent_id } ) => parent_id ) ) ].filter(
			( id ): id is string => !! id && ! listNames.current[ id ]
		);
		if ( unnamed.length ) {
			( await fetchSendLists( { ids: unnamed, type: 'list' } ) ).forEach( ( { id, name } ) => {
				listNames.current[ id ] = decodeEntities( name );
			} );
		}
	};

	const fetchSuggestions = async ( input: string ): Promise< Token[] > => {
		const currentSearch = ++lastSearch.current;
		setError( '' );
		const search = input.trim();
		if ( ! search ) {
			return [];
		}
		try {
			const sendLists = await searchSendLists( search );
			await fetchListNames( sendLists );
			const suggestions = sendLists.map( sendList => {
				const isList = 'list' === sendList.type;
				const parentId = sendList.parent_id || '';
				const { value, label } = toToken( {
					provider: sendList.provider,
					list_id: isList ? sendList.id : parentId,
					sublist_id: isList ? '' : sendList.id,
					label: getLabel( { ...sendList, name: decodeEntities( sendList.name ) }, listNames.current[ parentId ] ),
				} );
				return { value, label: claimLabel( value, label, sendList.id ) };
			} );
			// Providers without sublists answer both searches with the same lists.
			return [ ...new Map( suggestions.map( suggestion => [ suggestion.value, suggestion ] ) ).values() ];
		} catch {
			// A slow search can fail after a newer one has shown its results.
			if ( currentSearch === lastSearch.current ) {
				setError( __( 'Could not load audiences from your email provider. Try again later.', 'newspack-plugin' ) );
			}
			return [];
		}
	};

	return (
		<Stack direction="column" gap="sm">
			<AutocompleteTokenField
				__next40pxDefaultSize
				label={ __( 'Newsletters for paying readers', 'newspack-plugin' ) }
				help={ __(
					'Links in newsletters sent to these audiences also open articles behind paid access. Search for a list, group, tag or segment in your email provider. Selecting a whole list does not include newsletters sent to only part of it.',
					'newspack-plugin'
				) }
				tokens={ tokens }
				returnFullObjects
				fetchSuggestions={ fetchSuggestions }
				// Saved audiences carry their own labels.
				fetchSavedInfo={ () => Promise.resolve( tokens ) }
				onChange={ value => onChange( ( value as Token[] ).map( fromToken ) ) }
			/>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
		</Stack>
	);
};

export default PaidAudiencesField;
