/**
 * WordPress dependencies
 */
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { __experimentalPaletteEdit as PaletteEdit } from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { createPortal, useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useDocumentChange } from './dom';
import { collectOverrides, findEditedList, type PaletteColor } from './palette';
import { store } from './store';
import { usePalettes } from './use-palettes';

const PANEL = '.global-styles-ui-color-palette-panel';

const MOBILE_POPOVER = { placement: 'bottom-start' as const, offset: 8 };

const DarkPalette = ( { panel }: { panel: Element } ) => {
	const { themeColors, dark, overrides, setOverrides } = usePalettes();
	const isSmall = useViewportMatch( 'small', '<' );
	const [ container ] = useState( () => document.createElement( 'div' ) );

	// Core's Theme palette is first in the panel, ahead of Default and Custom.
	useEffect( () => {
		const themePalette = panel.firstElementChild;
		const heading = themePalette?.querySelector( 'h1, h2, h3, h4, h5, h6' );
		if ( ! themePalette || ! heading ) {
			return;
		}
		const label = heading.textContent;
		heading.textContent = __( 'Theme (Light)', 'newspack-block-theme' );
		themePalette.after( container );
		return () => {
			heading.textContent = label;
			container.remove();
		};
	}, [ panel, container ] );

	const colors = useMemo( () => themeColors.map( item => ( { ...item, color: dark[ item.slug ] ?? item.color } ) ), [ themeColors, dark ] );

	// The last lists that were on screen, newest first.
	const lists = useRef< PaletteColor[][] >( [] );
	if ( lists.current[ 0 ] !== colors ) {
		lists.current = [ colors, ...lists.current ].slice( 0, 5 );
	}
	const latest = useRef( { overrides, setOverrides } );
	latest.current = { overrides, setOverrides };
	// Core drops an edit it is still holding when it gets a new callback, so this one never changes.
	const onChange = useCallback( ( edited?: PaletteColor[] ) => {
		const { overrides: current, setOverrides: update } = latest.current;
		// Resetting passes nothing.
		update( edited ? collectOverrides( current, findEditedList( lists.current, edited ), edited ) : {} );
	}, [] );

	return createPortal(
		<PaletteEdit
			colors={ colors }
			onChange={ onChange }
			canOnlyChangeValues
			canReset={ Object.keys( overrides ).length > 0 }
			paletteLabel={ __( 'Theme (Dark)', 'newspack-block-theme' ) }
			paletteLabelHeadingLevel={ 3 }
			popoverProps={ isSmall ? MOBILE_POPOVER : undefined }
		/>,
		container
	);
};

/**
 * Adds the dark palette to Styles > Colors > Edit palette. The screen has no
 * extension point, so this looks for its panel and adds nothing without it.
 */
export const DarkPalettePanel = () => {
	const [ panel, setPanel ] = useState< Element | null >( null );
	useDocumentChange( useCallback( () => setPanel( document.querySelector( PANEL ) ), [] ) );
	const { isReady, themeColors } = usePalettes();
	const isActive = useSelect( select => select( store ).isActive(), [] );
	return panel && isActive && isReady && themeColors.length > 0 ? <DarkPalette panel={ panel } /> : null;
};
