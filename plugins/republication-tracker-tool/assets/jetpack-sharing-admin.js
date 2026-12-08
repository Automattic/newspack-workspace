/**
 * Republish button on Jetpack's sharing settings screen.
 *
 * The icon is copied in from a template printed in PHP. From Jetpack 16.3 the
 * screen draws a service it has no logo for with a generic share logo, and the
 * button carries nothing but the service's name to tell it apart. The older
 * screen, which sites can still opt back into, prints the service tiles as
 * escaped text, and in the "Official buttons" style its live preview empties
 * every button that is not on Jetpack's own list of services; Republish keeps
 * its normal look on the front end in that style, so the preview gets it back
 * from Jetpack's hidden copy of every button.
 */
( function () {
	const template = document.getElementById( 'republication-tracker-tool-jetpack-icon' );
	const icon = template && template.content.firstElementChild;
	if ( ! icon ) {
		return;
	}

	const serviceName = template.dataset.serviceName;
	const addIconToGenericLogos = function () {
		document.querySelectorAll( 'svg.social-logo-share:not([data-republication-tracker-tool-icon])' ).forEach( function ( logo ) {
			const button = logo.closest( 'button' );
			if ( ! button || ( button.getAttribute( 'aria-label' ) !== serviceName && button.textContent.trim() !== serviceName ) ) {
				return;
			}
			// React still owns the logo and its drawing, so the icon goes alongside rather than in their place.
			logo.setAttribute( 'data-republication-tracker-tool-icon', '' );
			logo.append( icon.cloneNode( true ) );
		} );
	};
	new MutationObserver( addIconToGenericLogos ).observe( document.body, { childList: true, subtree: true } );
	addIconToGenericLogos();

	document.querySelectorAll( 'li.service.share-republish .options-left' ).forEach( function ( tile ) {
		tile.prepend( icon.cloneNode( true ) );
	} );

	const preview = document.getElementById( 'live-preview' );
	const buttonStyle = document.getElementById( 'button_style' );
	const original = preview && preview.querySelector( 'ul.archive li.preview-republish' );
	if ( ! buttonStyle || ! original ) {
		return;
	}

	const restoreOfficialPreview = function () {
		if ( 'official' !== buttonStyle.value ) {
			return;
		}
		preview.querySelectorAll( 'li.preview-republish' ).forEach( function ( item ) {
			if ( item.closest( 'ul.archive' ) || item.querySelector( '.sd-button' ) ) {
				return;
			}
			item.replaceWith( original.cloneNode( true ) );
		} );
	};

	new MutationObserver( restoreOfficialPreview ).observe( preview, { childList: true, subtree: true } );
	restoreOfficialPreview();
} )();
