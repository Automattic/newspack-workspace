/**
 * Get all prompts on the page.
 *
 * @return {Array} Array of prompt elements.
 */
export const getPrompts = (): PromptElement[] => {
	return [ ...document.querySelectorAll< PromptElement >( '.newspack-popup-container' ) ];
};

/**
 * Get raw prompt ID number from element ID name.
 *
 * @param {string} id Element ID of the prompt.
 *
 * @return {number} Raw ID number from the element ID.
 */
export const getRawId = ( id: string ): number => {
	const parts = id.split( '_' );
	return parseInt( parts[ parts.length - 1 ] );
};

/**
 * Total time an element's current transitions take to finish, from the computed
 * transition-duration and transition-delay lists.
 *
 * @param {Element} element Element whose transitions to measure.
 * @return {number} Longest duration plus delay, in milliseconds.
 */
const getTransitionTime = ( element: Element ): number => {
	const style = window.getComputedStyle( element );
	const toMs = ( value: string ): number => {
		const time = parseFloat( value ) || 0;
		return value.trim().endsWith( 'ms' ) ? time : time * 1000;
	};
	const durations = ( style.transitionDuration || '0s' ).split( ',' ).map( toMs );
	const delays = ( style.transitionDelay || '0s' ).split( ',' ).map( toMs );
	const count = ( style.transitionProperty || '' ).split( ',' ).length;
	return Math.max( 0, ...Array.from( { length: count }, ( _, index ) => durations[ index % durations.length ] + delays[ index % delays.length ] ) );
};

/**
 * Close an overlay when its close button is clicked.
 *
 * @param {Event} event Dispatched click event.
 */
export const closeOverlay = ( event: Event ): void => {
	const currentTarget = event.currentTarget as PromptElement;
	const parent = currentTarget.closest< PromptElement >( '.newspack-lightbox' );

	if ( parent?.classList.contains( 'hidden' ) ) {
		event.preventDefault();
		return;
	}

	if ( parent && parent.contains( currentTarget ) ) {
		parent.classList.add( 'hidden' );
		setTimeout( () => {
			parent.style.display = 'none';
		}, getTransitionTime( parent ) );
	}

	// Remove the overlay from RAS.
	// NOTE: pre-existing behavior, not introduced by this migration: this reads
	// `parent.overlayId` without a `parent &&` guard, so it throws if
	// `.closest()` found no match. The assertion preserves that call shape.
	if ( parent!.overlayId && window.newspackReaderActivation?.overlays ) {
		window.newspackReaderActivation.overlays.remove( parent!.overlayId );
	}

	event.preventDefault();
};

/**
 * Log debugging data if WP_DEBUG is set.
 *
 * @param {string} key  Key name for debug data.
 * @param {any}    data Data to log.
 */
export const debug = ( key: string | null, data: unknown ): void => {
	if ( ! newspack_popups_view.debug ) {
		return;
	}

	window.newspack_popups_debug = window.newspack_popups_debug || {};
	// `String( key )` mirrors the implicit key-to-string coercion JS already
	// performs when indexing an object with a non-string value.
	window.newspack_popups_debug[ String( key ) ] = data;
};
