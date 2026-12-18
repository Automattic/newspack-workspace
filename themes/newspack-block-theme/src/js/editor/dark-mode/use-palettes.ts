/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getConfig } from './config';
import { getLightPalette, getOverrides, getThemeColors, withOverrides, type GlobalSettings } from './palette';
import { store, type LivePalette } from './store';

type GlobalStyles = { settings?: GlobalSettings };

type CoreSelectors = {
	__experimentalGetCurrentGlobalStylesId: () => string | undefined;
	__experimentalGetCurrentThemeBaseGlobalStyles: () => GlobalStyles | undefined;
	canUser: ( action: string, resource: { kind: string; name: string; id: string } ) => boolean | undefined;
	getEditedEntityRecord: ( kind: string, name: string, id: string ) => GlobalStyles | false | undefined;
};

const REQUEST_DELAY = 250;

/**
 * The light and dark palettes as they are being edited in Styles.
 */
export const usePalettes = () => {
	const { id, user, base, livePalette } = useSelect( select => {
		const core = select( coreStore ) as unknown as CoreSelectors;
		const stylesId = core.__experimentalGetCurrentGlobalStylesId();
		const canEdit = !! stylesId && core.canUser( 'update', { kind: 'root', name: 'globalStyles', id: stylesId } );
		return {
			id: canEdit ? stylesId : undefined,
			user: canEdit ? core.getEditedEntityRecord( 'root', 'globalStyles', stylesId ) || undefined : undefined,
			base: canEdit ? core.__experimentalGetCurrentThemeBaseGlobalStyles() : undefined,
			livePalette: select( store ).getLivePalette(),
		};
	}, [] );
	const { editEntityRecord } = useDispatch( coreStore );

	const userSettings = user?.settings;
	const baseSettings = base?.settings;
	return useMemo( () => {
		const overrides = getOverrides( userSettings );
		return {
			isReady: !! id && !! user && !! base,
			light: getLightPalette( userSettings, baseSettings ),
			themeColors: getThemeColors( userSettings, baseSettings ),
			dark: { ...( livePalette?.palette ?? getConfig().palette ), ...overrides },
			overrides,
			setOverrides: ( next: Record< string, string > ) => {
				if ( id ) {
					editEntityRecord( 'root', 'globalStyles', id, { settings: withOverrides( userSettings, next ) } );
				}
			},
		};
	}, [ id, user, base, userSettings, baseSettings, livePalette, editEntityRecord ] );
};

/**
 * Ask the server for the dark palette whenever the palettes differ from the
 * ones the page was loaded with. The generator lives in PHP only.
 */
export const useLivePalette = () => {
	const { isReady, light, overrides } = usePalettes();
	const { setLivePalette } = useDispatch( store );
	const request = isReady ? JSON.stringify( { palette: light, overrides } ) : undefined;
	const loadedWith = useRef< string >();

	useEffect( () => {
		if ( ! request ) {
			return;
		}
		loadedWith.current ??= request;
		if ( request === loadedWith.current ) {
			setLivePalette( null );
			return;
		}
		const controller = new AbortController();
		const timeout = setTimeout( () => {
			apiFetch< LivePalette >( {
				path: '/newspack-block-theme/v1/dark-palette',
				method: 'POST',
				data: JSON.parse( request ),
				signal: controller.signal,
			} )
				.then( setLivePalette )
				// The last palette stays on screen until the next edit.
				.catch( () => {} );
		}, REQUEST_DELAY );
		return () => {
			clearTimeout( timeout );
			controller.abort();
		};
	}, [ request, setLivePalette ] );
};
