import {
	debug,
	closeOverlay,
	getAbOverride,
	getBestPrioritySegment,
	getBestPrioritySegmentFromSnapshot,
	getIntersectionObserver,
	getRawId,
	getOverride,
	handleSeen,
	isSwitchedSession,
	shouldPromptBeDisplayed,
	syncMatchedSegments,
} from './utils';
import { getCarriedSegmentIds } from './utils/carried-segments';
import { makeRoomForCloseButton } from './utils/close-button';

/**
 * Whether the prompt opted in to showing to readers blocked by a content gate.
 *
 * @param prompt Prompt element.
 */
const showsOnGatedViews = ( prompt: PromptElement ): boolean => prompt.hasAttribute( 'data-show-on-gated-views' );

/**
 * Match reader to segments.
 */
export const handleSegmentation = ( allPrompts: PromptElement[] ): void => {
	const maybeDisplayPrompts = ( ras: NewspackReaderActivation | null = null ) => {
		// When the reader's metered views run out, the gate locks the article in the browser
		// and removes the prompts that didn't opt in to showing on gated content.
		const isLocked = document.body.classList.contains( 'newspack-content-locked' );
		const prompts = isLocked ? allPrompts.filter( prompt => prompt.isConnected && showsOnGatedViews( prompt ) ) : allPrompts;
		if ( isLocked && ! prompts.length ) {
			return;
		}
		const segments = newspack_popups_view?.segments || {};
		// Read once per page; a signed-in reader's live matching wins over any
		// carried snapshot, which getCarried() applies on every call.
		const carriedIds = getCarriedSegmentIds( Object.keys( segments ) );
		// Re-read the authenticated flag on every call: RAS can authenticate a
		// reader mid-page, and a delayed prompt's unhide() re-check must see it.
		// `ras.store.get()` returns `unknown` by design; narrow at this boundary.
		const getCarried = () => ( ( ras?.store?.get( 'reader' ) as NewspackReader | null )?.authenticated ? [] : carriedIds );
		// An admin switched into the reader's account sees the reader's stored
		// segment; a match computed here would come from the admin's browser.
		const resolveMatchingSegment = () =>
			isSwitchedSession() ? getBestPrioritySegmentFromSnapshot( ras, segments ) : getBestPrioritySegment( segments, null, getCarried() );
		const matchingSegment = resolveMatchingSegment();
		debug( 'matchingSegment', matchingSegment );

		// Register segments and set match via RAS if available.
		if ( ras?.segments ) {
			ras.segments.register( segments );
			ras.segments.setMatch( matchingSegment );
		}

		// Persist the full matching set server-side for logged-in readers, so
		// server-side consumers (dynamic pricing, available-deals) can read it.
		syncMatchedSegments( ras, segments );

		let overlayDisplayed: boolean | undefined;

		prompts.forEach( prompt => {
			const promptId = prompt.getAttribute( 'id' );
			const isOverlay = prompt.classList.contains( 'newspack-lightbox' );
			// A/B variant selection composes with the standard override: a test
			// variant the reader is not assigned to is suppressed before it can
			// claim the single-overlay slot; the assigned variant goes through
			// the normal frequency/segmentation checks.
			const override = getOverride( getRawId( promptId! ), isOverlay, overlayDisplayed ) ?? getAbOverride( prompt );

			// Attach event listeners to overlay close buttons.
			const closeButtons = [ ...prompt.querySelectorAll( '.newspack-lightbox__close, button.newspack-lightbox-overlay' ) ];
			closeButtons.forEach( closeButton => {
				closeButton.addEventListener( 'click', closeOverlay );
			} );
			// Check segmentation.
			const shouldDisplay = shouldPromptBeDisplayed( prompt, matchingSegment, ras, override );

			// Only show one overlay at a time.
			if ( ! overlayDisplayed && isOverlay && shouldDisplay ) {
				overlayDisplayed = true;
			}

			// Unhide the prompt.
			if ( shouldDisplay ) {
				const delayPrompt = () => {
					// By delay.
					const delay = prompt.getAttribute( 'data-delay' ) || 0;
					// `Number( delay )` matches the implicit ToNumber coercion `setTimeout`
					// already applies to a string `data-delay`; behavior is unchanged.
					setTimeout( unhide, Number( delay ) );
				};
				const unhide = () => {
					// Conditions may have changed since the prompt was delayed.
					// Verify whether the prompt can still be displayed. Resolve the match
					// again rather than reusing the one computed above: a reader who
					// authenticates mid-delay must have their live matching win over a
					// carried snapshot, even for a prompt that was already pending.
					const updatedMatchingSegment = resolveMatchingSegment();
					if ( ras?.segments ) {
						ras.segments.setMatch( updatedMatchingSegment );
					}
					if ( ! shouldPromptBeDisplayed( prompt, updatedMatchingSegment, ras, override ) ) {
						return;
					}
					// Prioritize RAS overlays. If there are any reinitiate the delay and return early.
					if ( ras?.overlays && ras.overlays.get().length ) {
						delayPrompt();
						return;
					}
					if ( isOverlay ) {
						makeRoomForCloseButton( prompt );
					}
					prompt.classList.remove( 'hidden' );

					// Log a "prompt_seen" activity when the prompt becomes visible.
					if ( ras ) {
						handleSeen( prompt, ras );
					}

					// Register the overlay in RAS.
					if ( isOverlay && ras?.overlays ) {
						if ( showsOnGatedViews( prompt ) || ! document.body.classList.contains( 'newspack-content-locked' ) ) {
							prompt.overlayId = ras.overlays.add( `prompt_${ promptId }` );
						}
					}
				};
				if ( isOverlay ) {
					const scroll = prompt.getAttribute( 'data-scroll' );
					if ( scroll ) {
						// By scroll trigger.
						const marker = document.getElementById( `page-position-marker_${ promptId }` );
						if ( marker ) {
							getIntersectionObserver( unhide ).observe( marker );
						}
					} else {
						delayPrompt();
					}
				} else {
					unhide();
				}
			}
		} );
	};

	// If no segments to handle.
	if ( ! newspack_popups_view.segments ) {
		maybeDisplayPrompts();
	} else {
		window.newspackRAS = window.newspackRAS || [];
		window.newspackRAS.push( maybeDisplayPrompts );
	}
};
