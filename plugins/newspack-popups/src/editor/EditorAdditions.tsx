/**
 * Popup-related editor changes.
 */

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getEditorDocument, isOverlayPlacement, updateEditorColors, whenEditorReady } from './utils';
import type { CoreEditorSelectors, PromptMeta } from './utils';

const EditorAdditions = () => {
	const meta =
		( useSelect( select => ( select( 'core/editor' ) as CoreEditorSelectors ).getEditedPostAttribute( 'meta' ) ) as PromptMeta | undefined ) ||
		( {} as PromptMeta );
	const { background_color, overlay_size, placement } = meta;

	// Keep a ref so the mount effect always has the current colors and placement.
	const colorsRef = useRef( { background_color, placement } );
	useEffect( () => {
		colorsRef.current = { background_color, placement };
	}, [ background_color, placement ] );

	// Update editor colors when the color picker changes.
	useEffect( () => {
		updateEditorColors( background_color, placement );
	}, [ background_color, placement ] );

	// Apply the initial color once the editor canvas is ready. In WP 7.0+ the
	// canvas is an iframe that may not be loaded when the component first mounts,
	// so the color-picker effect above fires before the elements exist.
	// Deps are intentionally empty so the readiness listener isn't re-registered
	// on every colour change — the ref above captures the latest value.
	useEffect( () => {
		return whenEditorReady( () => updateEditorColors( colorsRef.current.background_color, colorsRef.current.placement ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Setting editor size as per the popup size.
	useEffect( () => {
		const applySize = () => {
			const blockEditor = getEditorDocument().querySelector( '.block-editor-block-list__layout' );
			if ( blockEditor ) {
				blockEditor.classList.forEach( className => {
					if ( className.startsWith( 'is-size-' ) ) {
						blockEditor.classList.remove( className );
					}
				} );

				if ( isOverlayPlacement( placement ) ) {
					blockEditor.classList.add( `is-size-${ overlay_size }` );
				}

				blockEditor.classList.toggle( 'is-block-theme', Boolean( window.newspack_popups_data?.is_block_theme ) );
			}
		};
		return whenEditorReady( applySize );
	}, [ overlay_size, placement ] );
	return null;
};

export default EditorAdditions;
