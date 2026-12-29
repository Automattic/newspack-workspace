/**
 * WordPress dependencies
 */
import { addFilter, applyFilters } from '@wordpress/hooks';
import { select as globalSelect, useSelect } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { getColorRowSupport } from './block-support';
import { store } from './store';

const HOOK = 'blockEditor.useSetting.before';

type SettingPath = 'color.text' | 'color.background' | 'background.gradient';

let isReadingSiteValue = false;

/**
 * Turn off core's text, background and gradient controls on blocks where the
 * Light and Dark rows replace them.
 */
export const hideCoreControls = () =>
	addFilter(
		HOOK,
		'newspack-block-theme/dark-mode-color-rows',
		( value: unknown, path: string, clientId?: string | null, name?: string | null ) => {
			if ( isReadingSiteValue || ! clientId || ! name ) {
				return value;
			}
			if ( path !== 'color.text' && path !== 'color.background' && path !== 'background.gradient' ) {
				return value;
			}
			const support = getColorRowSupport( name );
			// Reading the store here makes core's settings hooks follow it.
			const { isActive, getCoreControlsClientId } = globalSelect( store );
			if ( ! support || ! isActive() || getCoreControlsClientId() === clientId ) {
				return value;
			}
			// One setting drives core's background gradient and its text gradient.
			// Blocks with both keep core's gradient rows.
			if ( path === 'background.gradient' && support.textGradient ) {
				return value;
			}
			return false;
		},
		20
	);

type Features = {
	color?: { text?: boolean; background?: boolean };
	background?: { gradient?: boolean };
	blocks?: Record< string, Features >;
};

/**
 * What the site allows on a block, from before the filter above.
 */
export const useSiteColorSettings = ( clientId: string, name: string ) =>
	useSelect(
		select => {
			const { getSettings } = select( blockEditorStore ) as unknown as { getSettings: () => { __experimentalFeatures?: Features } };
			const features = getSettings().__experimentalFeatures ?? {};
			const read = ( path: SettingPath, getValue: ( source?: Features ) => boolean | undefined ): boolean => {
				isReadingSiteValue = true;
				try {
					const filtered = applyFilters( HOOK, undefined, path, clientId, name );
					return !! ( filtered !== undefined ? filtered : getValue( features.blocks?.[ name ] ) ?? getValue( features ) );
				} finally {
					isReadingSiteValue = false;
				}
			};
			return {
				text: read( 'color.text', source => source?.color?.text ),
				background: read( 'color.background', source => source?.color?.background ),
				backgroundGradient: read( 'background.gradient', source => source?.background?.gradient ),
			};
		},
		[ clientId, name ]
	);
