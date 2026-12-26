'use strict';

/**
 * WordPress dependencies
 */
import { registerPlugin } from '@wordpress/plugins';
import { useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useCallback, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * External dependencies
 */
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import { SidebarSubtitle } from './components/sidebar-subtitle';

const META_FIELD_NAME = newspack_block_theme_subtitle_block.post_meta_name;

const SUBTITLE_ID = 'newspack-post-subtitle-element';
const SUBTITLE_STYLE_ID = 'newspack-post-subtitle-element-style';

/**
 * Get the correct document for the editor canvas.
 * In iframe mode, the editor content is inside an iframe with name="editor-canvas".
 * In non-iframe mode, falls back to the admin document.
 */
const getEditorCanvas = (): Document => {
	const iframe = document.querySelector< HTMLIFrameElement >( 'iframe[name="editor-canvas"]' );
	if ( iframe?.contentDocument ) {
		return iframe.contentDocument;
	}
	return document;
};

/**
 * Browsers can leave a line break in the field once its text is deleted, as an
 * element or a character. It would hide the placeholder, and the character would
 * be saved as the subtitle.
 */
const clearLeftoverLineBreak = ( subtitleEl: HTMLElement ) => {
	if ( [ '', '\n' ].includes( subtitleEl.textContent ?? '' ) ) {
		subtitleEl.replaceChildren();
	}
};

const appendSubtitleToTitleDOMElement = (
	subtitle: string | undefined,
	editorDoc: Document,
	callback: ( updatedSubtitle: string | null ) => void
): HTMLElement | null => {
	const titleWrapperEl = editorDoc.querySelector( '.editor-visual-editor__post-title-wrapper' );

	if ( titleWrapperEl ) {
		let subtitleEl = editorDoc.getElementById( SUBTITLE_ID );
		const titleParent = titleWrapperEl.parentNode;

		if ( ! editorDoc.getElementById( SUBTITLE_STYLE_ID ) ) {
			const style = editorDoc.createElement( 'style' );
			style.id = SUBTITLE_STYLE_ID;
			style.innerHTML = `
                #${ SUBTITLE_ID } {
                    max-width: calc(var(--wp--style--global--content-size, 800px) + var(--wp--preset--spacing--30)* 2);
                    margin-left: auto;
                    margin-right: auto;
                    margin-bottom: 2em;
                    font-size: var(--wp--preset--font-size--large);
                    line-height: var(--wp--custom--line-height--large);
                    padding-left: var(--wp--preset--spacing--30);
                    padding-right: var(--wp--preset--spacing--30);
                }
                #${ SUBTITLE_ID }:focus {
                    outline: none;
                }
                #${ SUBTITLE_ID }:empty::before {
                    content: attr(aria-placeholder);
                    content: attr(aria-placeholder) / "";
                    opacity: 0.62;
                    pointer-events: none;
                    -webkit-user-select: none;
                    user-select: none;
                }
            `;
			editorDoc.head.appendChild( style );
		}

		if ( ! subtitleEl ) {
			subtitleEl = editorDoc.createElement( 'div' );
			subtitleEl.setAttribute( 'contenteditable', 'plaintext-only' );
			subtitleEl.setAttribute( 'role', 'textbox' );
			subtitleEl.setAttribute( 'aria-multiline', 'true' );
			subtitleEl.setAttribute( 'aria-label', __( 'Subtitle', 'newspack-block-theme' ) );
			subtitleEl.setAttribute( 'aria-placeholder', __( 'Add subtitle', 'newspack-block-theme' ) );
			const save = () => {
				// Non-null: this runs only after the element above is created and attached.
				clearLeftoverLineBreak( subtitleEl! );
				callback( subtitleEl!.textContent );
			};
			subtitleEl.addEventListener( 'input', event => {
				if ( ! ( event as InputEvent ).isComposing ) {
					save();
				}
			} );
			subtitleEl.addEventListener( 'compositionend', save );
			subtitleEl.id = SUBTITLE_ID;
			// Non-null: titleWrapperEl is a rendered element, so it always has a parent node.
			titleParent!.insertBefore( subtitleEl, titleWrapperEl.nextSibling );
		}
		// Only update textContent if it differs, to avoid frustrating fast typists.
		const subtitleText = subtitle ?? '';
		if ( subtitleEl.textContent !== subtitleText ) {
			subtitleEl.textContent = subtitleText;
		}
		return subtitleEl;
	}
	return null;
};

/**
 * This functionality is handled via DOM interaction, which is risky, but in the name of WYSIWYG.
 * The post subtitle is edited directly beneath the post title, while the canvas shows the title.
 * The Article Subtitle block, registered in editor.tsx, only displays it.
 */
const NewspackSubtitlePanel = (): ReactNode => {
	const { subtitle, showsTitle } = useSelect( select => {
		// The editor selectors are untyped for string-keyed stores; assert at the store boundary.
		const editor = select( 'core/editor' ) as {
			getEditedPostAttribute: ( attribute: 'meta' ) => Record< string, string | undefined > | undefined;
			getCurrentPostType: () => string | null;
			getRenderingMode: () => string;
		};
		return {
			subtitle: editor.getEditedPostAttribute( 'meta' )?.[ META_FIELD_NAME ],
			// "Edit template" swaps the post for the template without reloading the editor.
			showsTitle: editor.getCurrentPostType() === 'post' && editor.getRenderingMode() === 'post-only',
		};
	}, [] );
	// Same boundary cast: useDispatch( 'core/editor' ) has no exported descriptor either.
	const { editPost } = useDispatch( 'core/editor' ) as {
		editPost: ( edits: { meta: Record< string, string | null > } ) => void;
	};
	const saveSubtitle = useCallback(
		( updatedSubtitle: string | null ) => {
			editPost( {
				meta: {
					[ META_FIELD_NAME ]: updatedSubtitle,
				},
			} );
		},
		[ editPost ]
	);
	// Keep current subtitle state visible within effect.
	const subtitleRef = useRef( subtitle );
	useEffect( () => {
		subtitleRef.current = subtitle;
	}, [ subtitle ] );
	// While the canvas shows the title: poll for the title, then create the element. The canvas
	// is redrawn around the element when the template is shown, so remove it then.
	useEffect( () => {
		if ( ! showsTitle ) {
			return;
		}
		let timeout: ReturnType< typeof setTimeout > | undefined;
		let subtitleEl: HTMLElement | null = null;
		let retryCount = 0;
		const maxRetries = 50; // 5 seconds at 100ms intervals.
		const tryAppend = () => {
			subtitleEl = appendSubtitleToTitleDOMElement( subtitleRef.current, getEditorCanvas(), saveSubtitle );
			if ( ! subtitleEl && retryCount < maxRetries ) {
				retryCount++;
				timeout = setTimeout( tryAppend, 100 );
			}
		};
		tryAppend();
		return () => {
			clearTimeout( timeout );
			subtitleEl?.remove();
		};
	}, [ showsTitle, saveSubtitle ] );

	// Sync effect: update element when subtitle changes.
	// Extracted from appendSubtitleToTitleDOMElement() above.
	useEffect( () => {
		const editorDoc = getEditorCanvas();
		const subtitleEl = editorDoc.getElementById( SUBTITLE_ID );
		const subtitleText = typeof subtitle === 'string' ? subtitle : '';
		if ( subtitleEl && subtitleEl.textContent !== subtitleText ) {
			subtitleEl.textContent = subtitleText;
		}
	}, [ subtitle ] );

	// This panel renders nothing of its own; it only drives the DOM interaction in the effects above.
	return undefined;
};

registerPlugin( 'plugin-document-setting-panel-newspack-subtitle', {
	render: NewspackSubtitlePanel,
	// null suppresses registerPlugin's default icon at runtime; the WPPlugin type only admits
	// IconType, so this is asserted at the registration boundary.
	icon: null as never,
} );

registerPlugin( 'newspack-block-theme-sidebar-subtitle', { render: SidebarSubtitle } );
