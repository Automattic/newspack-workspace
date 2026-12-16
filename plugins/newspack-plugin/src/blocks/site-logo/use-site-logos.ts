/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { useCallback, useMemo } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { SLOTS } from '../../shared/logos';
import type { LogoImage, LogoImages, LogoSlot } from '../../shared/logos';

/**
 * Site settings that hold the logos.
 */
const SETTINGS: Record< LogoSlot, string > = {
	logo: 'site_logo',
	'logo-reversed': 'newspack_logo_reversed',
	alt: 'newspack_logo_alt',
	'alt-reversed': 'newspack_logo_alt_reversed',
};

type Attachment = {
	id: number;
	source_url: string;
	alt_text?: string;
	media_details?: { width?: number; height?: number };
};

export const getEditorData = () => window.newspack_blocks?.site_logo;

/**
 * Images by attachment ID that need no request: the ones the page came with, and the ones picked since.
 */
const knownImages = new Map< number, LogoImage >();

const getKnownImage = ( id: number ) => knownImages.get( id ) ?? Object.values( getEditorData()?.logos ?? {} ).find( image => image?.id === id );

const toImage = ( { id, source_url: url, alt_text: alt, media_details: details }: Attachment ): LogoImage => ( {
	id,
	url,
	alt,
	width: details?.width,
	height: details?.height,
} );

/**
 * The site's logos, with the edits not saved yet.
 *
 * The edits belong to the site entity, so they are saved under Site in the Save panel and every block shows them.
 *
 * @return The logos, and a function to change one. The function is undefined for users who cannot change site settings.
 */
export default function useSiteLogos() {
	const settings = useSelect( select => {
		const { canUser, getEditedEntityRecord } = select( coreStore );
		// Asked first: other users get an error from the settings endpoint.
		return canUser( 'update', { kind: 'root', name: 'site' } )
			? ( getEditedEntityRecord( 'root', 'site', undefined as unknown as string ) as Record< string, number | null | undefined > | false )
			: undefined;
	}, [] );
	const canEdit = !! settings && 'site_logo' in settings;

	const attachments = useSelect(
		select =>
			SLOTS.map( slot => {
				const id = canEdit ? settings[ SETTINGS[ slot ] ] : 0;
				return id && ! getKnownImage( id )
					? ( select( coreStore ).getEntityRecord( 'postType', 'attachment', id, { context: 'view' } ) as Attachment | undefined )
					: undefined;
			} ),
		[ canEdit, settings ]
	);

	const logos = useMemo( (): LogoImages => {
		if ( ! canEdit ) {
			return getEditorData()?.logos ?? {};
		}
		return Object.fromEntries(
			SLOTS.map( ( slot, index ) => {
				const attachment = attachments[ index ];
				return [ slot, attachment ? toImage( attachment ) : getKnownImage( settings[ SETTINGS[ slot ] ] ?? 0 ) ?? null ];
			} )
		);
	}, [ canEdit, settings, attachments ] );

	const { editEntityRecord } = useDispatch( coreStore );
	const setLogo = useCallback(
		( slot: LogoSlot, image: LogoImage | null ) => {
			if ( image ) {
				knownImages.set( image.id, image );
			}
			// Null deletes the setting.
			editEntityRecord( 'root', 'site', undefined as unknown as string, { [ SETTINGS[ slot ] ]: image?.id ?? null } );
		},
		[ editEntityRecord ]
	);

	return { logos, setLogo: canEdit ? setLogo : undefined };
}
