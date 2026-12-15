/**
 * The "Copy gift link" button on the confirmation of a gift its giver hands over themselves.
 * The snackbar shows on the page behind the checkout iframe; when the browser can't copy,
 * the link shows in a read-only field instead.
 */

interface NewspackUI {
	notices?: { createNotice?: ( message: string, type?: string ) => unknown };
}

const getNewspackUI = (): NewspackUI | undefined => {
	for ( const frame of [ window.parent, window ] ) {
		try {
			const ui = ( frame as unknown as { newspackUI?: NewspackUI } ).newspackUI;
			if ( typeof ui?.notices?.createNotice === 'function' ) {
				return ui;
			}
		} catch {
			// A cross-origin parent can't be read; the next frame is tried.
		}
	}
	return undefined;
};

export function initGiftLink(): void {
	const button = document.querySelector< HTMLButtonElement >( '[data-newspack-gift-link]' );
	if ( ! button ) {
		return;
	}
	const fallback = button.parentElement?.querySelector< HTMLElement >( '.modal-checkout-gift-link__fallback' );
	const field = fallback?.querySelector( 'input' );
	button.addEventListener( 'click', async event => {
		event.preventDefault();
		const link = button.dataset.newspackGiftLink || '';
		const notices = getNewspackUI()?.notices;
		try {
			await navigator.clipboard.writeText( link );
			if ( fallback ) {
				fallback.hidden = true;
			}
			notices?.createNotice?.( button.dataset.copiedText || '', 'success' );
		} catch {
			notices?.createNotice?.( button.dataset.copyFailedText || '', 'error' );
			if ( fallback && field ) {
				field.value = link;
				fallback.hidden = false;
				field.focus();
				field.select();
			}
		}
	} );
}
