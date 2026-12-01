/**
 * Side drawers: a newspack-ui modal that slides in from the left or right edge.
 * The modal script opens and closes them like any other modal; this sets the side,
 * the travel duration and the state of the triggers that control them.
 */

import { travelDuration } from 'newspack-motion';

export const DRAWER_CLASS = 'newspack-ui__modal-container--drawer';

export type DrawerSide = 'left' | 'right';

/**
 * Whether a modal is a side drawer.
 *
 * @param modal The modal element.
 * @return Whether it's a drawer.
 */
export function isDrawer( modal: Element ): boolean {
	return modal.classList.contains( DRAWER_CLASS );
}

/**
 * The side a drawer opens from: the side of the viewport the trigger's center is
 * on. A trigger on the center line opens from the end of the line of text, which is
 * the right in left-to-right text and the left in right-to-left text.
 *
 * @param triggerLeft   The trigger's left edge, from the viewport's left edge.
 * @param triggerWidth  The trigger's width.
 * @param viewportWidth The viewport's width.
 * @param isRtl         Whether the page reads right to left.
 * @return The side.
 */
export function getDrawerSide( triggerLeft: number, triggerWidth: number, viewportWidth: number, isRtl = false ): DrawerSide {
	const center = triggerLeft + triggerWidth / 2;
	const middle = viewportWidth / 2;
	if ( center < middle ) {
		return 'left';
	}
	if ( center > middle ) {
		return 'right';
	}
	return isRtl ? 'left' : 'right';
}

/**
 * Whether the page reads right to left.
 *
 * @return Whether it does.
 */
function isPageRtl(): boolean {
	return 'rtl' === window.getComputedStyle( document.documentElement ).direction;
}

/**
 * The side a drawer opens from when nothing on the page opened it: the end of the
 * line of text.
 *
 * @return The side.
 */
export function getDefaultSide(): DrawerSide {
	return isPageRtl() ? 'left' : 'right';
}

/**
 * The side a drawer opens from for a trigger on the page.
 *
 * @param trigger The element that opens the drawer.
 * @return The side.
 */
export function getTriggerSide( trigger: Element ): DrawerSide {
	const rect = trigger.getBoundingClientRect();
	if ( ! rect.width && ! rect.height ) {
		return getDefaultSide();
	}
	return getDrawerSide( rect.left, rect.width, document.documentElement.clientWidth || window.innerWidth, isPageRtl() );
}

/**
 * The triggers that control a drawer.
 *
 * @param modal The drawer element.
 * @return The triggers.
 */
function getTriggers( modal: HTMLElement ): HTMLElement[] {
	if ( ! modal.id ) {
		return [];
	}
	return [ ...document.querySelectorAll< HTMLElement >( '[aria-controls]' ) ].filter(
		trigger => trigger.getAttribute( 'aria-controls' ) === modal.id
	);
}

/**
 * Mark an element as a trigger that opens a drawer.
 *
 * @param trigger The element that opens the drawer.
 * @param modal   The drawer element.
 */
export function connectDrawerTrigger( trigger: HTMLElement, modal: HTMLElement ) {
	trigger.setAttribute( 'aria-controls', modal.id );
	trigger.setAttribute( 'aria-haspopup', 'dialog' );
	trigger.setAttribute( 'aria-expanded', 'open' === modal.dataset.state ? 'true' : 'false' );
}

/**
 * Prepare a drawer for its state: on opening, measure how far it travels so a wider
 * drawer takes longer, and keep that duration for the slide back out. Its triggers
 * follow the state either way.
 *
 * @param modal The drawer element.
 * @param state The new state.
 */
export function applyDrawerState( modal: HTMLElement, state: string | undefined ) {
	const isOpen = 'open' === state;
	if ( isOpen ) {
		const panel = modal.querySelector< HTMLElement >( '.newspack-ui__modal' );
		if ( panel?.offsetWidth ) {
			modal.style.setProperty( '--newspack-ui-drawer-duration', `${ travelDuration( panel.offsetWidth ) }ms` );
		}
	}
	getTriggers( modal ).forEach( trigger => trigger.setAttribute( 'aria-expanded', isOpen ? 'true' : 'false' ) );
}

/**
 * Open a drawer from the side its trigger is on. Focus moves to the trigger first,
 * since a click doesn't focus a link in every browser, so it's where focus returns.
 *
 * @param modal   The drawer element.
 * @param trigger The element that opened it.
 */
export function openDrawer( modal: HTMLElement, trigger?: HTMLElement | null ) {
	if ( 'open' === modal.dataset.state ) {
		return;
	}
	modal.dataset.side = trigger ? getTriggerSide( trigger ) : getDefaultSide();
	if ( trigger && trigger.ownerDocument.activeElement !== trigger ) {
		trigger.focus( { preventScroll: true } );
	}
	modal.setAttribute( 'data-state', 'open' );
}

/**
 * Close a drawer when its backdrop is clicked.
 *
 * @param modal The drawer element.
 */
export function setupDrawer( modal: HTMLElement ) {
	if ( ! modal.dataset.side ) {
		modal.dataset.side = getDefaultSide();
	}
	modal.querySelector( '.newspack-ui__modal-container__overlay' )?.addEventListener( 'click', () => {
		if ( ! modal.querySelector( '[aria-busy="true"]' ) ) {
			modal.setAttribute( 'data-state', 'closed' );
		}
	} );
}
