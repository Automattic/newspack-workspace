/**
 * Side drawers: a newspack-ui modal that slides in from the left or right edge.
 * The modal script opens and closes them like any other modal; this sets the side,
 * the travel duration and the state of the triggers that control them.
 */

import { travelDuration } from 'newspack-motion';

import { isVisible } from './focus';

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
 * Where focus goes when a drawer closes and the element that opened it is gone, as
 * when the page replaced it: the first of its triggers still on the page and shown.
 *
 * @param modal The drawer element.
 * @return The trigger, if any.
 */
export function getFallbackTrigger( modal: HTMLElement ): HTMLElement | undefined {
	return getTriggers( modal ).find( trigger => trigger.isConnected && isVisible( trigger ) );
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
 * Move a closed drawer to the side it will open from, without a slide, so it opens
 * from that side rather than from where it last closed.
 *
 * @param modal The drawer element.
 * @param side  The side.
 */
function placeDrawer( modal: HTMLElement, side: DrawerSide ) {
	if ( modal.dataset.side === side ) {
		return;
	}
	const panel = modal.querySelector< HTMLElement >( '.newspack-ui__modal' );
	if ( panel ) {
		panel.style.transition = 'none';
	}
	modal.dataset.side = side;
	if ( panel ) {
		void panel.offsetWidth;
		panel.style.removeProperty( 'transition' );
	}
}

/**
 * Set how long the drawer takes to slide, from how far it travels, so a wider drawer
 * takes longer.
 *
 * @param modal The drawer element.
 */
function measureDrawer( modal: HTMLElement ) {
	const width = modal.querySelector< HTMLElement >( '.newspack-ui__modal' )?.offsetWidth;
	if ( width ) {
		modal.style.setProperty( '--newspack-ui-drawer-duration', `${ travelDuration( width ) }ms` );
	}
}

/**
 * Keep a drawer's triggers' aria-expanded in step with its state.
 *
 * @param modal The drawer element.
 * @param state The new state.
 */
export function applyDrawerState( modal: HTMLElement, state: string | undefined ) {
	const isOpen = 'open' === state;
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
	placeDrawer( modal, trigger ? getTriggerSide( trigger ) : getDefaultSide() );
	if ( trigger && trigger.ownerDocument.activeElement !== trigger ) {
		trigger.focus( { preventScroll: true } );
	}
	measureDrawer( modal );
	modal.setAttribute( 'data-state', 'open' );
}

/**
 * Close a drawer without its slide, as when the page comes back from the browser's
 * back-forward cache with the drawer still open over it.
 *
 * @param modal The drawer element.
 */
function closeAtOnce( modal: HTMLElement ) {
	const layers = [ modal, ...modal.querySelectorAll< HTMLElement >( '.newspack-ui__modal, .newspack-ui__modal-container__overlay' ) ];
	layers.forEach( layer => ( layer.style.transition = 'none' ) );
	modal.setAttribute( 'data-state', 'closed' );
	void modal.offsetWidth;
	layers.forEach( layer => layer.style.removeProperty( 'transition' ) );
}

/**
 * Set a drawer up: start it on the end of the line of text, close it when its
 * backdrop is clicked, and close it when the reader comes back to the page after
 * following one of its links. Marks the drawer ready once done, so a script that
 * opens it can tell whether opening will show it.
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
	window.addEventListener( 'pageshow', event => {
		if ( event.persisted && 'open' === modal.dataset.state ) {
			closeAtOnce( modal );
		}
	} );
	modal.dataset.drawerReady = '';
}
