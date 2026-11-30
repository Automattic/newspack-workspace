/**
 * Printable invoices and billing history statements: the print button, the Billing
 * history modal, and the order page's invoice action, which opens in a new tab.
 */

const MODAL_ID = 'newspack-my-account__billing-history';

document.addEventListener( 'click', ( event: Event ) => {
	const target = event.target as HTMLElement;

	if ( target.closest?.( '[data-newspack-print]' ) ) {
		event.preventDefault();
		window.print();
		return;
	}

	if ( target.closest?.( '[data-newspack-billing-history]' ) ) {
		const modal = document.getElementById( MODAL_ID );
		if ( modal ) {
			event.preventDefault();
			modal.setAttribute( 'data-state', 'open' );
		}
		return;
	}

	const seeAll = target.closest?.< HTMLButtonElement >( '[data-newspack-billing-history-see-all]' );
	if ( seeAll ) {
		const older = document.getElementById( seeAll.getAttribute( 'aria-controls' ) || '' );
		if ( older ) {
			older.hidden = false;
			older.querySelector< HTMLInputElement >( 'input' )?.focus();
			seeAll.remove();
		}
		return;
	}

	const invoiceLink = target.closest?.< HTMLAnchorElement >( '.newspack-my-account__order-header a.invoice' );
	if ( invoiceLink && ! invoiceLink.target ) {
		invoiceLink.target = '_blank';
		invoiceLink.rel = 'noopener';
	}
} );

// The statement opens in a new tab, so the modal closes behind it.
document.addEventListener( 'submit', ( event: Event ) => {
	const form = event.target as HTMLElement;
	if ( ! form.closest?.( '.newspack-my-account__billing-history-form' ) ) {
		return;
	}
	setTimeout( () => {
		if ( ! event.defaultPrevented ) {
			document.getElementById( MODAL_ID )?.setAttribute( 'data-state', 'closed' );
		}
	} );
} );
