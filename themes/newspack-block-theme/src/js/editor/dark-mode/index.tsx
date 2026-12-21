/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { addCanvasClasses } from './canvas-blocks';
import { useCanvasScheme } from './canvas-scheme';
import { addColorRows } from './color-rows';
import { canHaveDarkMode } from './config';
import { hideCoreControls } from './core-controls';
import { DarkPalettePanel } from './palette-panel';
import { SchemePreviewMenu } from './preview-menu';
import { store } from './store';
import { useLivePalette } from './use-palettes';
import './style.scss';

/**
 * Post types edited as emails. An email has no dark page of the site's own.
 */
const EMAIL_POST_TYPES = [ 'newspack_nl_cpt', 'newspack_nl_ads_cpt', 'newspack_nl_layo_cpt', 'newspack_rr_email', 'woo_email' ];

type BlockSettings = {
	supports?: { color?: unknown };
	attributes?: Record< string, unknown >;
	[ key: string ]: unknown;
};

// Registered with dark mode off too. A block drops attributes it does not know
// when it is saved, which would lose the dark colors.
addFilter( 'blocks.registerBlockType', 'newspack-block-theme/dark-mode-attribute', ( settings: BlockSettings ) =>
	settings.supports?.color ? { ...settings, attributes: { ...settings.attributes, newspackDark: { type: 'object' } } } : settings
);

const DarkMode = () => {
	const isEmailEditor = useSelect( select => {
		// Read by name. Importing the package would load the whole post editor
		// with this script.
		const editor = select( 'core/editor' ) as { getCurrentPostType?: () => string | null } | undefined;
		return EMAIL_POST_TYPES.includes( editor?.getCurrentPostType?.() ?? '' );
	}, [] );
	const { setIsEmailEditor } = useDispatch( store );
	useEffect( () => {
		setIsEmailEditor( isEmailEditor );
	}, [ isEmailEditor, setIsEmailEditor ] );
	useCanvasScheme();
	useLivePalette();
	return (
		<>
			<SchemePreviewMenu />
			<DarkPalettePanel />
		</>
	);
};

if ( canHaveDarkMode() ) {
	hideCoreControls();
	addColorRows();
	addCanvasClasses();
	registerPlugin( 'newspack-block-theme-dark-mode', { render: DarkMode } );
}
