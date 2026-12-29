/**
 * The Save service on Jetpack's sharing settings screen.
 *
 * The icon is copied in from a template printed in PHP. From Jetpack 16.3 the screen draws a
 * service it has no logo for with a generic share logo, and only the service's name tells it
 * apart. The name ends with a character that shows nothing and no other label has, since the
 * publisher's words for the button can match another service or the screen's own Save button. The older screen, which sites can still opt back into, prints the service tiles as
 * escaped text.
 */

const template = document.getElementById( 'newspack-saved-stories-icon' ) as HTMLTemplateElement | null;
const icon = template?.content.firstElementChild;

if ( template && icon ) {
	const serviceName = template.dataset.serviceName;
	const addIconToGenericLogos = () => {
		document.querySelectorAll( 'svg.social-logo-share:not([data-newspack-saved-stories-icon])' ).forEach( logo => {
			const button = logo.closest( 'button[type="button"]' );
			if ( ! button || ( button.getAttribute( 'aria-label' ) !== serviceName && button.textContent?.trim() !== serviceName ) ) {
				return;
			}
			// React still owns the logo and its drawing, so the icon goes alongside rather than in their place.
			logo.setAttribute( 'data-newspack-saved-stories-icon', '' );
			logo.append( icon.cloneNode( true ) );
		} );
	};
	new MutationObserver( addIconToGenericLogos ).observe( document.body, { childList: true, subtree: true } );
	addIconToGenericLogos();

	document.querySelectorAll( 'li.service.share-newspack-save-story .options-left' ).forEach( tile => tile.prepend( icon.cloneNode( true ) ) );
}

export {};
