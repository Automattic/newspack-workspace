/**
 * WordPress dependencies
 */
import { DropdownMenu, MenuGroup, MenuItemsChoice } from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { createPortal, useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useDocumentChange } from './dom';
import { moon, sun } from './icons';
import { store, type Scheme } from './store';

/**
 * The header's buttons have no slot, so the menu goes in a container placed
 * before core's View menu and put back whenever core redraws the header.
 */
const useHeaderContainer = () => {
	const [ container ] = useState( () => {
		const element = document.createElement( 'div' );
		element.className = 'newspack-scheme-menu';
		return element;
	} );
	const place = useCallback( () => {
		const header = document.querySelector( '.editor-header__settings' );
		if ( ! header ) {
			return;
		}
		let next = header.querySelector( '.editor-preview-dropdown__toggle, .editor-preview-dropdown' ) ?? header.firstElementChild;
		while ( next && next.parentElement !== header ) {
			next = next.parentElement;
		}
		if ( next === container || ( container.parentElement === header && container.nextElementSibling === next ) ) {
			return;
		}
		header.insertBefore( container, next );
	}, [ container ] );
	useDocumentChange( place );
	useEffect( () => () => container.remove(), [ container ] );
	return container;
};

const PreviewMenu = () => {
	const container = useHeaderContainer();
	const scheme = useSelect( select => select( store ).getScheme(), [] );
	const { setScheme } = useDispatch( store );
	return createPortal(
		<DropdownMenu
			icon={ scheme === 'dark' ? moon : sun }
			label={ __( 'Color scheme', 'newspack-block-theme' ) }
			toggleProps={ { size: 'compact' } }
			popoverProps={ { placement: 'bottom-end' } }
		>
			{ ( { onClose } ) => (
				<MenuGroup label={ __( 'Preview', 'newspack-block-theme' ) }>
					<MenuItemsChoice
						choices={ [
							{ value: 'light', label: __( 'Light', 'newspack-block-theme' ) },
							{ value: 'dark', label: __( 'Dark', 'newspack-block-theme' ) },
						] }
						value={ scheme }
						onHover={ () => {} }
						onSelect={ value => {
							setScheme( value as Scheme );
							onClose();
						} }
					/>
				</MenuGroup>
			) }
		</DropdownMenu>,
		container
	);
};

/**
 * Core hides its View menu on small screens, and this one goes with it.
 */
export const SchemePreviewMenu = () => {
	const isSmall = useViewportMatch( 'medium', '<' );
	const isActive = useSelect( select => select( store ).isActive(), [] );
	return isActive && ! isSmall ? <PreviewMenu /> : null;
};
