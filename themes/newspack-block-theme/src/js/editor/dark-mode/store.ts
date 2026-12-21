/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { canHaveDarkMode, getConfig } from './config';

export type Scheme = 'light' | 'dark';

/**
 * The dark palette and canvas styles for Styles edits that are not on the
 * server's version of the page yet.
 */
export type LivePalette = {
	palette: Record< string, string >;
	css: string;
	isDarkBase: boolean;
	darkSlugs?: string[];
};

type State = {
	scheme: Scheme;
	isEmailEditor: boolean;
	coreControlsClientId: string | null;
	livePalette: LivePalette | null;
};

const DEFAULT_STATE: State = {
	scheme: 'light',
	isEmailEditor: false,
	coreControlsClientId: null,
	livePalette: null,
};

type Action = { type: 'UPDATE'; state: Partial< State > };

const selectors = {
	/**
	 * Whether dark pages apply to what is being edited.
	 */
	isActive: ( state: State ) =>
		! state.isEmailEditor && ( state.livePalette ? canHaveDarkMode() && ! state.livePalette.isDarkBase : !! getConfig().enabled ),
	getScheme: ( state: State ): Scheme => ( selectors.isActive( state ) ? state.scheme : 'light' ),
	getCoreControlsClientId: ( state: State ) => state.coreControlsClientId,
	getLivePalette: ( state: State ) => state.livePalette,
	getDarkSlugs: ( state: State ) => state.livePalette?.darkSlugs ?? getConfig().darkSlugs,
};

const update = ( state: Partial< State > ): Action => ( { type: 'UPDATE', state } );

const actions = {
	setScheme: ( scheme: Scheme ) => update( { scheme } ),
	setIsEmailEditor: ( isEmailEditor: boolean ) => update( { isEmailEditor } ),
	setCoreControlsClientId: ( coreControlsClientId: string | null ) => update( { coreControlsClientId } ),
	setLivePalette: ( livePalette: LivePalette | null ) => update( { livePalette } ),
};

export const store = createReduxStore( 'newspack-block-theme/dark-mode', {
	reducer: ( state: State = DEFAULT_STATE, action: Action ): State => {
		if ( action.type !== 'UPDATE' ) {
			return state;
		}
		const hasChange = ( Object.keys( action.state ) as Array< keyof State > ).some( key => state[ key ] !== action.state[ key ] );
		return hasChange ? { ...state, ...action.state } : state;
	},
	selectors,
	actions,
} );

register( store );
