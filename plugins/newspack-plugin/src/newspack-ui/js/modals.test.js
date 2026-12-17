/**
 * The modal script runs every newspack-ui modal: a dialog opens as a modal with
 * focus on its first field, else its first action, else its heading; it keeps Tab
 * inside, closes on Escape and returns focus.
 *
 * It also marks a submit button busy only when its form actually submits, and
 * releases it when the modal opens again, since a form that keeps the page has
 * nothing else to release it. A form that handles its own submit owns its button.
 */

import { isButtonLoading, setButtonLoading } from '../../utils';

/**
 * Render a modal holding one form, and load the modal script.
 *
 * @param {boolean} interceptSubmit Whether the form handles its own submit.
 */
function renderModal( interceptSubmit ) {
	document.body.innerHTML = `
		<div id="newspack-my-account__example" class="newspack-ui__modal-container" data-state="open">
			<div class="newspack-ui__modal">
				<form class="newspack-ui__modal__content" action="https://example.test/checkout" target="checkout-frame">
					<button type="submit" class="newspack-ui__button"><span>Continue</span></button>
				</form>
			</div>
		</div>
	`;
	jest.isolateModules( () => {
		require( './modals' );
	} );
	const modal = document.getElementById( 'newspack-my-account__example' );
	const form = modal.querySelector( 'form' );
	if ( interceptSubmit ) {
		form.addEventListener( 'submit', event => event.preventDefault() );
	}
	return { modal, form, button: form.querySelector( 'button' ) };
}

const nextTask = () => new Promise( resolve => setTimeout( resolve, 0 ) );

afterEach( () => {
	jest.restoreAllMocks();
	document.body.innerHTML = '';
} );

describe( 'newspack-ui modal forms', () => {
	it( 'releases a submit button whose form handed off, when its modal opens again', async () => {
		const { modal, form, button } = renderModal( false );
		// jsdom reports the form navigation it can't perform; the page staying is the point.
		jest.spyOn( console, 'error' ).mockImplementation( () => {} );

		form.requestSubmit( button );
		await nextTask();
		expect( isButtonLoading( button ) ).toBe( true );

		modal.setAttribute( 'data-state', 'closed' );
		await nextTask();
		expect( isButtonLoading( button ) ).toBe( true );

		modal.setAttribute( 'data-state', 'open' );
		await nextTask();
		expect( isButtonLoading( button ) ).toBe( false );
	} );

	it( 'keeps a button its own form marked busy when the modal reopens', async () => {
		const { modal, form, button } = renderModal( true );
		form.addEventListener( 'submit', () => setButtonLoading( button, true ) );

		form.requestSubmit( button );
		await nextTask();
		modal.setAttribute( 'data-state', 'closed' );
		await nextTask();
		modal.setAttribute( 'data-state', 'open' );
		await nextTask();

		expect( isButtonLoading( button ) ).toBe( true );
	} );

	it( 'marks the submit button busy in every form of a steps modal', async () => {
		document.body.innerHTML = `
			<div id="newspack-my-account__steps" class="newspack-ui__modal-container" data-state="open">
				<div class="newspack-ui__modal__steps">
					<div class="newspack-ui__modal__step">
						<form class="newspack-ui__modal__content" action="https://example.test/one" target="step-frame">
							<button type="submit" class="newspack-ui__button"><span>Continue</span></button>
						</form>
					</div>
					<div class="newspack-ui__modal__step">
						<form class="newspack-ui__modal__content" action="https://example.test/two" target="step-frame">
							<button type="submit" class="newspack-ui__button"><span>Delete account</span></button>
						</form>
					</div>
				</div>
			</div>
		`;
		jest.isolateModules( () => {
			require( './modals' );
		} );
		jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		const [ , secondForm ] = document.querySelectorAll( 'form' );
		const button = secondForm.querySelector( 'button' );

		secondForm.requestSubmit( button );
		await nextTask();

		expect( isButtonLoading( button ) ).toBe( true );
	} );

	it( 'leaves the button of a form that handles its own submit to that form', async () => {
		const { form, button } = renderModal( true );

		form.requestSubmit( button );
		await nextTask();

		expect( isButtonLoading( button ) ).toBe( false );
	} );
} );

describe( 'newspack-ui modal dialogs', () => {
	const nativeDialog = {};

	beforeAll( () => {
		[ 'showModal', 'show', 'close' ].forEach( method => {
			nativeDialog[ method ] = HTMLDialogElement.prototype[ method ];
		} );
		// Browsers focus the first focusable descendant on open, which is the header's Close button.
		HTMLDialogElement.prototype.showModal = function () {
			this.setAttribute( 'open', '' );
			this.querySelector( 'button' )?.focus();
		};
		HTMLDialogElement.prototype.show = HTMLDialogElement.prototype.showModal;
		HTMLDialogElement.prototype.close = function () {
			if ( this.hasAttribute( 'open' ) ) {
				this.removeAttribute( 'open' );
				setTimeout( () => this.dispatchEvent( new Event( 'close' ) ) );
			}
		};
		Element.prototype.checkVisibility = function () {
			return ! this.closest( '[hidden], [data-faded]' ) && 'hidden' !== window.getComputedStyle( this ).visibility;
		};
	} );

	afterAll( () => {
		Object.assign( HTMLDialogElement.prototype, nativeDialog );
		delete Element.prototype.checkVisibility;
	} );

	/**
	 * Render a trigger and a dialog modal, and load the modal script.
	 *
	 * @param {string} content The modal content markup.
	 * @param {string} extra   Markup to render after the modal.
	 */
	function renderDialog( content, extra = '' ) {
		document.body.innerHTML = `
			<button id="trigger">Open</button>
			<dialog id="newspack-my-account__example" class="newspack-ui__modal-container" data-state="closed">
				<div class="newspack-ui__modal">
					<header class="newspack-ui__modal__header">
						<h2>Example</h2>
						<button class="newspack-ui__modal__close">Close</button>
					</header>
					<section class="newspack-ui__modal__content">${ content }</section>
				</div>
			</dialog>
			${ extra }
		`;
		jest.isolateModules( () => {
			require( './modals' );
		} );
		const trigger = document.getElementById( 'trigger' );
		const modal = document.getElementById( 'newspack-my-account__example' );
		trigger.focus();
		return { trigger, modal };
	}

	const open = async modal => {
		modal.setAttribute( 'data-state', 'open' );
		await nextTask();
	};

	const pressTab = ( modal, shiftKey = false ) => {
		const event = new KeyboardEvent( 'keydown', { key: 'Tab', shiftKey, bubbles: true, cancelable: true } );
		document.activeElement.dispatchEvent( event );
		return event;
	};

	it( 'keeps an open modal above the on-screen keyboard', async () => {
		const viewport = new EventTarget();
		viewport.height = window.innerHeight;
		viewport.offsetTop = 0;
		Object.defineProperty( window, 'visualViewport', { value: viewport, configurable: true } );
		try {
			const { modal } = renderDialog( '<input type="text" />' );
			await open( modal );

			viewport.height = window.innerHeight - 300;
			viewport.dispatchEvent( new Event( 'resize' ) );
			expect( modal.style.getPropertyValue( '--newspack-ui-keyboard-offset' ) ).toBe( '300px' );

			modal.setAttribute( 'data-state', 'closed' );
			await nextTask();
			expect( modal.style.getPropertyValue( '--newspack-ui-keyboard-offset' ) ).toBe( '' );
		} finally {
			delete window.visualViewport;
		}
	} );

	it( 'opens as a modal labelled by its heading', async () => {
		const { modal } = renderDialog( '<input type="email" />' );
		await open( modal );

		expect( modal.open ).toBe( true );
		const heading = modal.querySelector( 'h2' );
		expect( modal.getAttribute( 'aria-labelledby' ) ).toBe( heading.id );
		expect( heading.id ).not.toBe( '' );
	} );

	it( 'focuses the first field, not the Close button', async () => {
		const { modal } = renderDialog( '<button type="button">Help</button><input type="hidden" /><input type="email" id="email" />' );
		await open( modal );

		expect( document.activeElement.id ).toBe( 'email' );
	} );

	it( 'focuses the element marked data-autofocus before any field or link', async () => {
		const { modal } = renderDialog(
			'<a href="#subscriptions">Manage subscriptions</a><button id="delete" data-autofocus>Delete account</button>'
		);
		await open( modal );

		expect( document.activeElement.id ).toBe( 'delete' );
	} );

	it( 'focuses the title, not an action, when there is no field', async () => {
		const { modal } = renderDialog(
			'<button class="newspack-ui__button--destructive" id="delete">Delete</button><button class="newspack-ui__modal__close">Cancel</button>'
		);
		await open( modal );

		expect( document.activeElement ).toBe( modal.querySelector( 'h2' ) );
		expect( document.activeElement.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( modal.getAttribute( 'aria-labelledby' ) ).toBe( document.activeElement.id );
	} );

	it( 'focuses the title when there is nothing else to focus', async () => {
		const { modal } = renderDialog( '<p>Done.</p>' );
		await open( modal );

		expect( document.activeElement ).toBe( modal.querySelector( 'h2' ) );
		expect( document.activeElement.getAttribute( 'tabindex' ) ).toBe( '-1' );
	} );

	it( 'focuses the first heading in the content when the title is hidden', async () => {
		const { modal } = renderDialog( '<h3 id="result">All set</h3><button id="done">Continue</button>' );
		modal.querySelector( 'header' ).hidden = true;
		await open( modal );

		expect( document.activeElement.id ).toBe( 'result' );
		expect( document.activeElement.getAttribute( 'tabindex' ) ).toBe( '-1' );
	} );

	it( 'focuses the dialog itself when it shows no title or heading', async () => {
		const { modal } = renderDialog( '<button id="done">Continue</button>' );
		modal.querySelector( 'header' ).hidden = true;
		await open( modal );

		expect( document.activeElement ).toBe( modal );
		expect( modal.getAttribute( 'tabindex' ) ).toBe( '-1' );
	} );

	it( 'focuses a frame as it would a field', async () => {
		const { modal } = renderDialog( '<button id="help">Help</button><iframe id="frame"></iframe>' );
		await open( modal );

		expect( document.activeElement.id ).toBe( 'frame' );
	} );

	it( 'moves Tab from the title to the first action, not the Close button', async () => {
		const { modal } = renderDialog( '<p>Sure?</p><button id="delete">Delete</button><button id="cancel">Cancel</button>' );
		await open( modal );
		expect( document.activeElement ).toBe( modal.querySelector( 'h2' ) );

		expect( pressTab( modal ).defaultPrevented ).toBe( true );
		expect( document.activeElement.id ).toBe( 'delete' );
	} );

	it( 'moves Tab from the dialog itself to the first action', async () => {
		const { modal } = renderDialog( '<button id="done">Continue</button>' );
		modal.querySelector( 'header' ).hidden = true;
		await open( modal );

		expect( pressTab( modal ).defaultPrevented ).toBe( true );
		expect( document.activeElement.id ).toBe( 'done' );
	} );

	it( 'skips hidden fields', async () => {
		const { modal } = renderDialog( '<div hidden><input type="email" /></div><input type="password" id="password" />' );
		await open( modal );

		expect( document.activeElement.id ).toBe( 'password' );
	} );

	it( 'keeps Tab and Shift+Tab inside the modal', async () => {
		const { modal } = renderDialog( '<input type="email" id="email" /><button type="submit" id="submit">Continue</button>' );
		await open( modal );
		const close = modal.querySelector( '.newspack-ui__modal__close' );

		document.getElementById( 'submit' ).focus();
		expect( pressTab( modal ).defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( close );

		expect( pressTab( modal, true ).defaultPrevented ).toBe( true );
		expect( document.activeElement.id ).toBe( 'submit' );

		document.getElementById( 'email' ).focus();
		expect( pressTab( modal ).defaultPrevented ).toBe( false );
	} );

	it( 'keeps Shift+Tab inside the modal from its heading', async () => {
		const { modal } = renderDialog( '<p>Done.</p>' );
		await open( modal );
		expect( document.activeElement ).toBe( modal.querySelector( 'h2' ) );

		expect( pressTab( modal, true ).defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( modal.querySelector( '.newspack-ui__modal__close' ) );
	} );

	it( 'closes on Escape and returns focus to the trigger', async () => {
		const { trigger, modal } = renderDialog( '<input type="email" />' );
		const onClose = jest.fn();
		modal.addEventListener( 'closeModal', onClose );
		await open( modal );

		const cancel = new Event( 'cancel', { cancelable: true } );
		modal.dispatchEvent( cancel );
		await nextTask();

		expect( cancel.defaultPrevented ).toBe( true );
		expect( modal.dataset.state ).toBe( 'closed' );
		expect( modal.open ).toBe( false );
		expect( onClose ).toHaveBeenCalledTimes( 1 );
		expect( document.activeElement ).toBe( trigger );
	} );

	it( 'closes every open dropdown and returns focus to the toggle of the one that opened it', async () => {
		const { modal } = renderDialog(
			'<input type="email" />',
			`<div class="newspack-ui__dropdown active">
				<button class="newspack-ui__dropdown__toggle" aria-expanded="true">Manage</button>
				<div class="newspack-ui__dropdown__content"><a id="item" href="#">Cancel</a></div>
			</div>
			<div class="newspack-ui__dropdown active" id="other">
				<button class="newspack-ui__dropdown__toggle" aria-expanded="true">Other</button>
			</div>`
		);
		const toggle = document.querySelector( '.newspack-ui__dropdown__toggle' );
		document.getElementById( 'item' ).focus();
		await open( modal );

		expect( document.querySelector( '.newspack-ui__dropdown' ).classList.contains( 'active' ) ).toBe( false );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( document.getElementById( 'other' ).classList.contains( 'active' ) ).toBe( false );
		expect( document.querySelector( '#other .newspack-ui__dropdown__toggle' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );

		modal.dispatchEvent( new Event( 'cancel', { cancelable: true } ) );
		await nextTask();
		expect( document.activeElement ).toBe( toggle );
	} );

	it( 'returns focus to the toggle of a dropdown that already closed before the dialog opened', async () => {
		const { modal } = renderDialog(
			'<input type="email" />',
			`<div class="newspack-ui__dropdown">
				<button class="newspack-ui__dropdown__toggle" aria-expanded="false">Manage</button>
				<div class="newspack-ui__dropdown__content"><a id="item" href="#">Cancel</a></div>
			</div>`
		);
		const toggle = document.querySelector( '.newspack-ui__dropdown__toggle' );
		document.getElementById( 'item' ).focus();
		await open( modal );

		modal.dispatchEvent( new Event( 'cancel', { cancelable: true } ) );
		await nextTask();
		expect( document.activeElement ).toBe( toggle );
	} );

	it( 'returns a drawer’s focus to another of its triggers when the one that opened it is gone', async () => {
		document.body.innerHTML = `
			<a id="hidden-trigger" href="https://example.test/my-account/" aria-controls="drawer">My Account</a>
			<a id="opener" href="https://example.test/my-account/" aria-controls="drawer">My Account</a>
			<a id="other-trigger" href="https://example.test/my-account/" aria-controls="drawer">My Account</a>
			<dialog id="drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed" aria-label="My Account">
				<div class="newspack-ui__modal-container__overlay"></div>
				<div class="newspack-ui__modal"><section class="newspack-ui__modal__content"><a href="https://example.test/">Home</a></section></div>
			</dialog>
		`;
		jest.isolateModules( () => {
			require( './modals' );
		} );
		const drawer = document.getElementById( 'drawer' );
		document.getElementById( 'hidden-trigger' ).checkVisibility = () => false;
		document.getElementById( 'other-trigger' ).checkVisibility = () => true;
		document.getElementById( 'opener' ).focus();
		await open( drawer );
		document.getElementById( 'opener' ).remove();

		drawer.querySelector( '.newspack-ui__modal-container__overlay' ).click();
		await nextTask();
		expect( document.activeElement.id ).toBe( 'other-trigger' );
	} );

	it( 'stays open on Escape while a request is in flight', async () => {
		const { modal } = renderDialog( '<button type="submit">Save</button>' );
		await open( modal );
		setButtonLoading( modal.querySelector( 'button[type="submit"]' ), true );

		modal.dispatchEvent( new Event( 'cancel', { cancelable: true } ) );
		await nextTask();

		expect( modal.dataset.state ).toBe( 'open' );
		expect( modal.open ).toBe( true );
	} );

	it( 'opens again when the browser closes it while a request is in flight', async () => {
		const { modal } = renderDialog( '<input type="email" id="email" /><button type="submit">Save</button>' );
		const notices = document.getElementById( 'newspack-ui__notices' );
		await open( modal );
		setButtonLoading( modal.querySelector( 'button[type="submit"]' ), true );

		modal.removeAttribute( 'open' );
		modal.dispatchEvent( new Event( 'close' ) );
		await nextTask();

		expect( modal.open ).toBe( true );
		expect( modal.dataset.state ).toBe( 'open' );
		expect( document.activeElement.id ).toBe( 'email' );
		expect( notices.parentElement ).toBe( modal );
	} );

	it( 'stays open when a file picker inside it is dismissed', async () => {
		const { modal } = renderDialog( '<input type="file" id="csv" />' );
		await open( modal );

		document.getElementById( 'csv' ).dispatchEvent( new Event( 'cancel', { bubbles: true } ) );
		await nextTask();

		expect( modal.dataset.state ).toBe( 'open' );
		expect( modal.open ).toBe( true );
	} );

	it( 'closes when a script sets its state', async () => {
		const { trigger, modal } = renderDialog( '<input type="email" />' );
		await open( modal );
		expect( modal.open ).toBe( true );
		expect( modal.contains( document.activeElement ) ).toBe( true );

		modal.setAttribute( 'data-state', 'closed' );
		await nextTask();

		expect( modal.open ).toBe( false );
		expect( document.activeElement ).toBe( trigger );
	} );

	it( 'syncs its state when the browser closes it', async () => {
		const { modal } = renderDialog( '<input type="email" />' );
		await open( modal );

		HTMLDialogElement.prototype.close.call( modal );
		await nextTask();
		await nextTask();

		expect( modal.dataset.state ).toBe( 'closed' );
	} );

	it( 'hosts the notices while open, so they are not made inert', async () => {
		const { modal } = renderDialog( '<input type="email" />' );
		const notices = document.getElementById( 'newspack-ui__notices' );

		await open( modal );
		expect( notices.parentElement ).toBe( modal );

		modal.setAttribute( 'data-state', 'closed' );
		await nextTask();
		expect( notices.parentElement ).toBe( document.body );
	} );

	it.each( [
		[ 'after', [ 'modal', 'checkout' ] ],
		[ 'before', [ 'checkout', 'modal' ] ],
	] )( 'moves focus into a dialog that opens %s another closes, and back to the first trigger', async ( _, order ) => {
		const { trigger, modal } = renderDialog(
			'<button type="submit" id="continue">Continue</button>',
			`<dialog id="checkout" class="newspack-ui__modal-container" data-state="closed">
				<header class="newspack-ui__modal__header"><h2>Checkout</h2><button class="newspack-ui__modal__close">Close</button></header>
				<section class="newspack-ui__modal__content"><input type="email" id="checkout-email" /></section>
			</dialog>`
		);
		const checkout = document.getElementById( 'checkout' );
		await open( modal );
		document.getElementById( 'continue' ).focus();

		const states = { modal: [ modal, 'closed' ], checkout: [ checkout, 'open' ] };
		order.forEach( name => states[ name ][ 0 ].setAttribute( 'data-state', states[ name ][ 1 ] ) );
		await nextTask();
		expect( document.activeElement.id ).toBe( 'checkout-email' );

		checkout.setAttribute( 'data-state', 'closed' );
		await nextTask();
		expect( document.activeElement ).toBe( trigger );
	} );

	it( 'wraps Shift+Tab into the last control of a frame showing a page from this site', async () => {
		const { modal } = renderDialog( '<iframe id="frame"></iframe>' );
		const frame = document.getElementById( 'frame' );
		frame.contentDocument.body.innerHTML = '<input id="first" /><button id="last">Pay</button>';
		frame.contentWindow.Element.prototype.checkVisibility = Element.prototype.checkVisibility;
		await open( modal );
		modal.querySelector( '.newspack-ui__modal__close' ).focus();

		expect( pressTab( modal, true ).defaultPrevented ).toBe( true );
		expect( frame.contentDocument.activeElement.id ).toBe( 'last' );
	} );

	it( 'leaves Tab from the Close button to the browser when a frame follows it', async () => {
		const { modal } = renderDialog( '<iframe></iframe>' );
		await open( modal );
		modal.querySelector( '.newspack-ui__modal__close' ).focus();

		expect( pressTab( modal ).defaultPrevented ).toBe( false );
	} );

	it( 'stays modal for payment fields inside it, and steps down for a challenge outside it', async () => {
		const { modal } = renderDialog( '<iframe src="https://js.stripe.com/v3/elements-inner-card.html"></iframe><input type="email" />' );
		const show = jest.spyOn( HTMLDialogElement.prototype, 'show' );
		const callsOn = spy => spy.mock.contexts.filter( context => context === modal ).length;
		const nextFrame = () => new Promise( resolve => requestAnimationFrame( resolve ) );
		await open( modal );

		modal.querySelector( '.newspack-ui__modal__content' ).classList.add( 'ready' );
		await nextFrame();
		expect( callsOn( show ) ).toBe( 0 );

		document.body.insertAdjacentHTML(
			'beforeend',
			'<div style="position: fixed"><iframe src="https://js.stripe.com/v3/three-ds-2-challenge.html"></iframe></div>'
		);
		await nextFrame();
		expect( callsOn( show ) ).toBe( 1 );
	} );

	it( 'stays modal for payment fields and buttons on the page', async () => {
		const { modal } = renderDialog( '<input type="email" />', '<iframe src="https://js.stripe.com/v3/elements-inner-card.html"></iframe>' );
		const show = jest.spyOn( HTMLDialogElement.prototype, 'show' );
		await open( modal );

		modal.querySelector( '.newspack-ui__modal__content' ).classList.add( 'ready' );
		await new Promise( resolve => requestAnimationFrame( resolve ) );

		expect( show.mock.contexts.filter( context => context === modal ) ).toHaveLength( 0 );
	} );

	it( 'steps back up when a reCAPTCHA challenge finishes fading out', async () => {
		const { modal } = renderDialog( '<input type="email" />' );
		const showModal = jest.spyOn( HTMLDialogElement.prototype, 'showModal' );
		const callsOn = spy => spy.mock.contexts.filter( context => context === modal ).length;
		const nextFrame = () => new Promise( resolve => requestAnimationFrame( resolve ) );
		await open( modal );
		document.body.insertAdjacentHTML( 'beforeend', '<div id="layer"><iframe src="https://www.google.com/recaptcha/api2/bframe"></iframe></div>' );
		await nextFrame();
		expect( modal._steppedDown ).toBe( true );

		// reCAPTCHA's visibility transition ends after its last style change, so only transitionend reports it.
		const layer = document.getElementById( 'layer' );
		layer.dataset.faded = '';
		await nextFrame();
		expect( callsOn( showModal ) ).toBe( 1 );
		layer.dispatchEvent( new Event( 'transitionend', { bubbles: true } ) );
		await nextFrame();

		expect( callsOn( showModal ) ).toBe( 2 );
	} );

	it( 'steps down to non-modal while a reCAPTCHA challenge shows', async () => {
		const { modal } = renderDialog( '<input type="email" id="email" />' );
		const showModal = jest.spyOn( HTMLDialogElement.prototype, 'showModal' );
		const show = jest.spyOn( HTMLDialogElement.prototype, 'show' );
		const layer = document.createElement( 'div' );
		layer.style.visibility = 'hidden';
		layer.innerHTML = '<iframe src="https://www.google.com/recaptcha/api2/bframe"></iframe>';
		document.body.appendChild( layer );
		const callsOn = spy => spy.mock.contexts.filter( context => context === modal ).length;
		await open( modal );
		expect( callsOn( showModal ) ).toBe( 1 );

		const nextFrame = () => new Promise( resolve => requestAnimationFrame( resolve ) );
		layer.style.visibility = 'visible';
		await nextFrame();
		expect( callsOn( show ) ).toBe( 1 );
		expect( modal.dataset.state ).toBe( 'open' );
		expect( document.activeElement.id ).toBe( 'email' );

		layer.style.visibility = 'hidden';
		await nextFrame();
		expect( callsOn( showModal ) ).toBe( 2 );
		expect( document.activeElement.id ).toBe( 'email' );
	} );
} );

describe( 'newspack-ui drawers', () => {
	it( 'keeps a drawer’s triggers in step and leaves the bottom sheet swipe to other modals', async () => {
		document.body.innerHTML = `
			<a id="trigger" href="https://example.test/my-account/" aria-controls="drawer" aria-expanded="false">My Account</a>
			<div id="drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed">
				<div class="newspack-ui__modal-container__overlay"></div>
				<div class="newspack-ui__modal"><section class="newspack-ui__modal__content"></section></div>
			</div>
			<div id="sheet" class="newspack-ui__modal-container" data-state="closed">
				<div class="newspack-ui__modal"><section class="newspack-ui__modal__content"></section></div>
			</div>
		`;
		const setupSheetDrag = jest.fn();
		jest.isolateModules( () => {
			jest.doMock( './sheet-drag', () => ( { setupSheetDrag } ) );
			require( './modals' );
		} );
		jest.dontMock( './sheet-drag' );
		const drawer = document.getElementById( 'drawer' );
		const trigger = document.getElementById( 'trigger' );

		expect( setupSheetDrag ).toHaveBeenCalledTimes( 1 );
		expect( setupSheetDrag ).toHaveBeenCalledWith( document.getElementById( 'sheet' ) );

		drawer.setAttribute( 'data-state', 'open' );
		await nextTask();
		expect( trigger.getAttribute( 'aria-expanded' ) ).toBe( 'true' );

		drawer.querySelector( '.newspack-ui__modal-container__overlay' ).click();
		await nextTask();
		expect( drawer.dataset.state ).toBe( 'closed' );
		expect( trigger.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'sets up a drawer added after the page loaded, once', async () => {
		document.body.innerHTML =
			'<a id="trigger" href="https://example.test/my-account/" aria-controls="drawer" aria-expanded="false">My Account</a>';
		let setupModal;
		let setupDrawer;
		jest.isolateModules( () => {
			jest.doMock( './drawers', () => {
				const actual = jest.requireActual( './drawers' );
				return { ...actual, setupDrawer: jest.fn( actual.setupDrawer ) };
			} );
			( { setupDrawer } = require( './drawers' ) );
			( { setupModal } = require( './modals' ) );
		} );
		jest.dontMock( './drawers' );
		document.body.insertAdjacentHTML(
			'beforeend',
			`<div id="drawer" class="newspack-ui__modal-container newspack-ui__modal-container--drawer" data-state="closed">
				<div class="newspack-ui__modal-container__overlay"></div>
				<div class="newspack-ui__modal"><section class="newspack-ui__modal__content"></section></div>
			</div>`
		);
		const drawer = document.getElementById( 'drawer' );
		const trigger = document.getElementById( 'trigger' );
		setupModal( drawer );
		setupModal( drawer );

		expect( setupDrawer ).toHaveBeenCalledTimes( 1 );
		expect( drawer.hasAttribute( 'data-drawer-ready' ) ).toBe( true );
		drawer.setAttribute( 'data-state', 'open' );
		await nextTask();
		expect( trigger.getAttribute( 'aria-expanded' ) ).toBe( 'true' );

		const closed = jest.fn();
		drawer.addEventListener( 'closeModal', closed );
		drawer.querySelector( '.newspack-ui__modal-container__overlay' ).click();
		await nextTask();
		expect( drawer.dataset.state ).toBe( 'closed' );
		expect( trigger.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( closed ).toHaveBeenCalledTimes( 1 );
	} );
} );
