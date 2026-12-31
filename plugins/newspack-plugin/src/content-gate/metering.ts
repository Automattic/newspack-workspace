import { getMeteringSettings, getMeteringStoreKey, type MeteringSettings } from './utils/metering-settings';

/** The reader's metering record, persisted in the reader store under the meter's key. */
interface MeteringData {
	content: Array< number | string >;
	expiration: number;
}

/**
 * The reader's views for this meter, cleared if their period has ended.
 *
 * The server sends the next reset as `settings.expiration`, the same timestamp the
 * signed-in meter uses, and the one after it as `settings.next_expiration` for a page
 * served from cache after the first has passed. Views clear when the page's reset is
 * later than the one stored with them, which leaves the decision to the server's
 * calendar rather than the browser's clock. An earlier reset that is still ahead (a new
 * week start, a shorter period) is adopted without clearing them.
 *
 * @param store    Reader data store.
 * @param settings Metering settings.
 *
 * @return The reader's views and when they reset.
 */
function getUserData( store: NewspackReaderActivationStore, settings: MeteringSettings ): MeteringData {
	const storeKey = getMeteringStoreKey( settings );
	const now = Math.floor( Date.now() / 1000 );
	const expiration = parseInt( String( settings.expiration ), 10 ) || 0;
	const nextReset = expiration > now ? expiration : parseInt( String( settings.next_expiration ), 10 ) || 0;
	const data = ( store.get( storeKey ) as MeteringData ) || { content: [], expiration: 0 };
	data.expiration = parseInt( String( data.expiration ), 10 ) || 0;
	if ( nextReset > data.expiration ) {
		data.content = [];
		data.expiration = nextReset;
	} else if ( nextReset < data.expiration && nextReset > now ) {
		data.expiration = nextReset;
	}
	store.set( storeKey, data );
	return data;
}

/**
 * Marks gated markup a template prints outside `.entry-content`, such as a Collection's
 * sections. Keep in step with `Metering::METERED_CONTENT_ATTRIBUTE`.
 */
const METERED_CONTENT_SELECTOR = '[data-newspack-metered-content]';

function lockContent( ras: NewspackReaderActivation, settings: MeteringSettings ) {
	// Before the check below: a theme's template can have marked buttons and no `.entry-content`.
	document.querySelectorAll( METERED_CONTENT_SELECTOR ).forEach( element => element.remove() );

	const content = document.querySelector( '.entry-content' );
	if ( ! content ) {
		return;
	}
	document.body.classList.add( 'newspack-content-locked' );

	// Prompts set to show on gated content stay. A scroll-triggered one is revealed by a
	// marker inside the article, so its marker has to outlive the content.
	const prompts = [ ...document.querySelectorAll( '.newspack-popup' ) ];
	const keptIds = prompts.filter( prompt => prompt.hasAttribute( 'data-show-on-gated-views' ) ).map( prompt => prompt.id );
	const markers = [ ...content.querySelectorAll( '.page-position-marker' ) ].filter( marker =>
		keptIds.includes( marker.id.replace( 'page-position-marker_', '' ) )
	);

	// Replace content. This is what withholds the article, so it comes before any cleanup that could fail.
	content.innerHTML = settings.excerpt;
	markers.forEach( marker => content.querySelector( `[id="${ marker.id }"]` )?.remove() );
	content.prepend( ...markers );

	// Remove the other campaign prompts.
	const removedPrompts = prompts.filter( prompt => ! keptIds.includes( prompt.id ) );
	removedPrompts.forEach( prompt => prompt.remove() );
	if ( removedPrompts.length ) {
		// Copied, because removing an overlay changes the list.
		[ ...( ras?.overlays?.get() || [] ) ]
			.filter( overlay => overlay.startsWith( 'prompt_' ) && ! keptIds.includes( overlay.slice( 'prompt_'.length ) ) )
			.forEach( overlay => ras.overlays.remove( overlay ) );
	}

	// Remove comments.
	const commentsEl = document.getElementById( 'comments' );
	if ( commentsEl ) {
		commentsEl.remove();
	}
	// Append inline gate, if any.
	const inlineGate = document.querySelector( '.newspack-content-gate__inline-gate' );
	if ( inlineGate ) {
		content.appendChild( inlineGate );
	}

	// Remove countdown banner, if any.
	const countdownBanner = document.querySelector( '.newspack-countdown-banner__cta' );
	if ( countdownBanner ) {
		countdownBanner.remove();
	}
}

function meter( ras: NewspackReaderActivation ) {
	const settings = getMeteringSettings();
	// No settings means the server did not render a meter for this post, so there is
	// no allowance to spend and nothing for the meter to do.
	if ( ! settings ) {
		return;
	}
	const data = getUserData( ras.store, settings );
	let locked = false;
	// Lock content if reached limit, remove gate content if not.
	if ( Number( settings.count ) <= data.content.length && ! data.content.includes( settings.post_id ) ) {
		lockContent( ras, settings );
		ras.dispatchActivity( 'metering_restricted', { post_id: settings.post_id, metering: data } );
		locked = true;
	} else {
		const gates = document.querySelectorAll( '.newspack-content-gate__gate' );
		gates.forEach( gate => {
			( gate.parentNode as ParentNode ).removeChild( gate );
		} );
	}
	if ( ! locked ) {
		// Push article_view activity.
		if ( settings.article_view ) {
			ras.dispatchActivity( settings.article_view.action, settings.article_view.data );
		}
		// Add current content to read content.
		if ( ! data.content.includes( settings.post_id ) ) {
			data.content.push( settings.post_id );
			ras.store.set( getMeteringStoreKey( settings ), data );
		}
	}
}

window.newspackRAS = window.newspackRAS || [];
window.newspackRAS.push( ras => meter( ras ) );
