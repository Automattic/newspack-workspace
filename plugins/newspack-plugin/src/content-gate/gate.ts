/**
 * Internal dependencies
 */
import './gate.scss';
import { getEventPayload, sendEvent } from '../reader-activation/analytics';
import { debugLog } from '../reader-activation/utils';
import { persistCtaAttribution } from '../shared/js/cta-attribution';
import { propagateGatePreviewParams } from './preview-links';
import { wireInlineVerificationBox } from '../reader-activation-auth/inline-verification';

// Localized by Content_Gate; `metadata` is spread into the GA4 payload and read for the gate post ID.
declare const newspack_content_gate: {
	metadata?: { gate_post_id?: number | false; [ key: string ]: unknown };
};

declare global {
	interface Window {
		/** GA4 gtag, when Site Kit / analytics is active. */
		gtag?: ( ...args: unknown[] ) => void;
	}
}

/**
 * Detail shape of the reader-activation events this module reacts to. The same
 * handler is bound to both `overlay` and `activity`, so the members from both
 * event details are combined here (all optional).
 */
type GateReloadEventDetail = {
	action?: string;
	overlays?: string[];
	added?: string;
	removed?: string;
};

/** A reader-activation activity record, as returned by getActivities(). */
type NewspackReaderActivity = {
	action: string;
	[ key: string ]: unknown;
};

/**
 * The reader-activation client members this module uses beyond the shared
 * NewspackReaderActivation contract; asserted at each boundary.
 */
type ReaderActivationApi = NewspackReaderActivation & {
	getPendingCheckout: () => unknown;
	getActivities: () => NewspackReaderActivity[];
	setOTPTimer: () => void;
	openAuthModal: ( options: Record< string, unknown > ) => void;
	overlays: { get: () => unknown[] };
	store: { get: ( key: string ) => unknown; set: ( key: string, value: unknown ) => void };
};

const EVENT_NAME = 'np_gate_interaction';

/**
 * Paid-intent CTA anchors, stamped server-side by \Newspack\CTA_Intent_Classifier.
 *
 * Only `core/button` anchors classifying as donation or subscription carry this
 * attribute. Body-copy links never do — a reader clicking "read our latest" inside
 * a gate must not attribute a later subscription to that gate.
 */
const CTA_SELECTOR = 'a[data-newspack-cta]';

/**
 * Specify a function to execute when the DOM is fully loaded.
 *
 * @see https://github.com/WordPress/gutenberg/blob/trunk/packages/dom-ready/
 *
 * @param {Function} callback A function to execute after the DOM is ready.
 * @return {void}
 */
function domReady( callback: () => void ) {
	if ( typeof document === 'undefined' ) {
		return;
	}
	if (
		document.readyState === 'complete' || // DOMContentLoaded + Images/Styles/etc loaded, so we call directly.
		document.readyState === 'interactive' // DOMContentLoaded fires at this point, so we call directly.
	) {
		return void callback();
	}
	// DOMContentLoaded has not fired yet, delay callback until then.
	document.addEventListener( 'DOMContentLoaded', callback );
}

// Gate info to send with each event.
// This is mutable so that its properties can be carried from event to event in gate interaction flows.
const gateInfo: Record< string, unknown > = {
	...newspack_content_gate.metadata,
	referrer: window.location.pathname,
};

/**
 * Reload the page when a newly registered reader is detected.
 */
function initReloadHandler() {
	debugLog( 'log', '[Gate] initReloadHandler called' );
	window.newspackRAS = window.newspackRAS || [];
	window.newspackRAS.push( function ( ras ) {
		debugLog( 'log', '[Gate] RAS initialized' );
		let reload = false;

		const refreshPage = function ( ev: CustomEvent< GateReloadEventDetail > ) {
			debugLog( 'log', '[Gate] refreshPage called with event:', ev );
			debugLog( 'log', '[Gate] Event detail:', ev?.detail );
			debugLog( 'log', '[Gate] Event detail action:', ev?.detail?.action );
			debugLog(
				'log',
				'[Gate] Pending checkout:',
				( window?.newspackReaderActivation as ReaderActivationApi | undefined )?.getPendingCheckout()
			);

			// When a new reader is registered, which may or may not happen inside an overlay.
			if (
				ev?.detail?.action &&
				'reader_registered' === ev.detail.action &&
				! ( window?.newspackReaderActivation as ReaderActivationApi | undefined )?.getPendingCheckout()
			) {
				debugLog( 'log', '[Gate] reader_registered action detected' );
				reload = true;
			}

			// When closing an overlay, check if the last activity was a checkout, registration, or login.
			if ( ev?.detail?.overlays && ev.detail.removed ) {
				const activities = ( window?.newspackReaderActivation as ReaderActivationApi | undefined )?.getActivities()!;
				debugLog( 'log', '[Gate] Overlay removed, activities:', activities );
				const lastActivity = activities?.[ activities.length - 1 ] || ( {} as NewspackReaderActivity );
				const validActions = [ 'checkout_completed', 'reader_registered', 'reader_logged_in', 'newsletter_signup' ];
				if ( activities.length && validActions.includes( lastActivity.action ) ) {
					debugLog( 'log', '[Gate] Valid action detected:', lastActivity.action );
					reload = true;
					// Add a CSS class to the body so we can keep the overlay content gate hidden while the page refreshes.
					document.body.classList.add( 'newspack-content-gate__gate-passed' );
				} else {
					reload = false;
					// Closing a campaign prompt shown over the gate says nothing about the gate.
					if ( ! ev.detail.removed.startsWith( 'prompt_' ) ) {
						handleDismissed();
					}
				}
			}

			// Check for reader_logged_in action specifically for non-overlay contexts
			if ( ev?.detail?.action && 'reader_logged_in' === ev.detail.action ) {
				debugLog( 'log', '[Gate] reader_logged_in action detected' );
				reload = true;
			}

			// If there are no overlays and a new reader, login, or checkout is detected,
			// reload the window, but allow other JS – which might have
			// triggered another overlay – to be executed (setTimeout hack).
			setTimeout( () => {
				const overlays = ( ras as ReaderActivationApi ).overlays.get();
				const activities = ( window?.newspackReaderActivation as ReaderActivationApi | undefined )?.getActivities()!;
				debugLog( 'log', '[Gate] Checking reload conditions - overlays:', overlays, 'reload:', reload );
				debugLog( 'log', '[Gate] Current activities:', activities );
				if ( ! overlays.length && reload ) {
					debugLog( 'log', '[Gate] Reloading page!' );
					window.location.reload();
				}
			}, 50 );
		};

		ras.on( 'overlay', refreshPage ); // When an overlay is closed.
		ras.on( 'activity', refreshPage ); // When a newly registered reader is detected.
	} );
}

/**
 * Wire the email verification prompts rendered above the gate layout for a reader
 * whose address is on a whitelisted domain but unverified.
 *
 * Sends the OTP, then hands the reader to the auth modal's OTP state. Verifying
 * reloads the article, which the gate now grants.
 */
function initVerificationPrompts() {
	const boxes = [ ...document.querySelectorAll< HTMLElement >( '.newspack-content-gate__verification-prompt' ) ];
	if ( ! boxes.length ) {
		return;
	}
	window.newspackRAS = window.newspackRAS || [];
	window.newspackRAS.push( function ( ras ) {
		// The modal reaches both onSuccess and onClose on the Continue path — it closes
		// itself and then reports success — so the reload is claimed once rather than
		// fired from each.
		let reloading = false;
		const reloadOnce = () => {
			if ( reloading ) {
				return;
			}
			reloading = true;
			window.location.reload();
		};
		boxes.forEach( box => {
			wireInlineVerificationBox( box, {
				url: box.dataset.verificationUrl,
				nonce: box.dataset.verificationNonce,
				errorText: box.dataset.errorMessage,
				onSent: () => {
					( ras as ReaderActivationApi ).setOTPTimer();
					// Both checks run before the call, not after: the code is already sent
					// by this point, and openAuthModal's own early returns invoke
					// onSuccess — so a modal that never opened would reload the page past
					// the reader instead of handing control back. The method is absent
					// when RAS is disabled; the container is rendered by the auth bundle,
					// which loads on its own RAS callback with nothing ordering the two
					// pushes, so both are read at click time.
					if (
						typeof ras.openAuthModal !== 'function' ||
						! document.querySelector( '.newspack-reader-auth-modal .newspack-reader-auth' )
					) {
						return false;
					}
					( ras as ReaderActivationApi ).openAuthModal( {
						skipAuthenticatedCheck: true,
						skipNewslettersSignup: true,
						backButtonClosesModal: true,
						initialState: 'otp',
						closeOnSuccess: true,
						skipSuccess: false,
						// Reload on close rather than only on success: the modal holds a
						// success step the reader dismisses, and the gate's own reload
						// handler stands down while an overlay is open. onSuccess covers
						// the path where the modal closes itself. Reloading either way is
						// safe — a reader who dismissed without verifying gets the same
						// gate back.
						onSuccess: reloadOnce,
						onClose: reloadOnce,
					} );
					return true;
				},
			} );
		} );
	} );
}

/**
 * Adds 'gate_post_id' hidden input to every form inside the gate.
 *
 * @param {HTMLElement} gate The gate element.
 */
function addFormInputs( gate: HTMLElement ) {
	const forms = [
		...document.querySelectorAll( '.newspack-reader-auth form' ), // Auth modal.
		...gate.querySelectorAll( '.newspack-registration form' ), // Registration block.
		...gate.querySelectorAll( '.wp-block-newspack-blocks-checkout-button form' ), // Checkout button block.
		...gate.querySelectorAll( '.wp-block-newspack-blocks-donate form' ), // Donate block.
		...gate.querySelectorAll( '.newspack-newsletters-subscribe form' ), // Newsletter Subscription Form block (see getGateEventPayload).
	];
	forms.forEach( form => {
		if ( ! form.querySelector( 'input[name="gate_post_id"]' ) ) {
			const input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = 'gate_post_id';
			input.value = ( newspack_content_gate.metadata?.gate_post_id || '1' ) as string;
			form.appendChild( input );
			form.addEventListener( 'submit', ( evt: Event ) => handleFormSubmission( evt, gate ) );
		}
	} );
}

/**
 * Persist gate attribution when a reader clicks a paid-intent CTA that leaves the page,
 * and report the click to GA4.
 *
 * Two independent jobs, deliberately in that order:
 *
 *   1. Persist. This is what makes the conversion attributable. It must happen even
 *      when gtag is absent (analytics blocked / consent denied), so it sits outside
 *      the gtag guard — the same reasoning as addFormInputs() in handleSeen().
 *   2. Report. Gates have never emitted a click event (only seen / dismissed /
 *      form_submission), which is why the gates funnel has no engagement stage of its
 *      own. `action: 'clicked'` closes that gap and mirrors what prompts already do.
 *
 * Scoped to the gate element, so anchors in the restricted article excerpt (a sibling
 * of `.newspack-content-gate__gate`) can never fire this.
 *
 * @param {HTMLElement} gate The gate element.
 */
function manageCtaClicks( gate: HTMLElement ) {
	const anchors = [ ...gate.querySelectorAll< HTMLAnchorElement >( CTA_SELECTOR ) ];
	anchors.forEach( anchor => {
		anchor.addEventListener( 'click', () => {
			persistCtaAttribution( 'gate', gateInfo.gate_post_id as string | number );

			if ( 'function' !== typeof window.gtag ) {
				return;
			}
			const payload = {
				action: 'clicked',
				action_value: anchor.getAttribute( 'href' ) || '',
				cta_intent: anchor.dataset.newspackCta || '',
			};
			sendEvent( getGateEventPayload( payload, gate ), EVENT_NAME );
		} );
	} );
}

/**
 * Check if a DOM element is visible.
 */
function isVisible( el: HTMLElement | null ) {
	if ( ! el ) {
		return false;
	}

	return el.offsetWidth > 0 && el.offsetHeight > 0;
}

/**
 * Get the full event payload for GA4.
 *
 * @param {Array}       payload The event payload.
 * @param {HTMLElement} gate    The gate element.
 *
 * @return {Array} The full event payload
 */
function getGateEventPayload( payload: Record< string, unknown >, gate?: HTMLElement | null ) {
	if ( gate ) {
		gateInfo.gate_has_donation_block = isVisible( gate.querySelector< HTMLElement >( '.wp-block-newspack-blocks-donate' ) ) ? 'yes' : 'no';
		gateInfo.gate_has_registration_block = isVisible( gate.querySelector< HTMLElement >( '.newspack-registration' ) ) ? 'yes' : 'no';
		// A Newsletter Subscription Form block registers the reader as well as
		// subscribing them (when Reader Activation is on), so a gate built from it
		// is a registration surface too. Insights on the hub reads this flag for
		// both its registration- and newsletter-intent definitions.
		gateInfo.gate_has_newsletter_block = isVisible( gate.querySelector< HTMLElement >( '.newspack-newsletters-subscribe' ) ) ? 'yes' : 'no';
		gateInfo.gate_has_checkout_button = isVisible( gate.querySelector< HTMLElement >( '.wp-block-newspack-blocks-checkout-button' ) )
			? 'yes'
			: 'no';
		gateInfo.gate_has_registration_link = isVisible( gate.querySelector< HTMLElement >( 'a[href="#register_modal"]' ) ) ? 'yes' : 'no';
		gateInfo.gate_has_signin_link = isVisible( gate.querySelector< HTMLElement >( 'a[href="#signin_modal"]' ) ) ? 'yes' : 'no';
		// NPPD-1887: paid-intent CTA linking out to a landing page. The attribute is
		// stamped server-side by CTA_Intent_Classifier; the DOM only reads the verdict.
		// This is the gate analog of `gate_has_checkout_button` and widens the hub's
		// `checkout_impressions` denominator so link-only gates stop being invisible.
		//
		// Deliberately matches ANY paid intent (donation OR subscription), not just
		// `[data-newspack-cta="subscription"]`. Narrowing it looks correct and is a trap:
		// classify_href() tests its donation pattern BEFORE its subscription pattern, and
		// that pattern matches `member|membership|donor|contribute|/support`. So
		// `/membership/`, `/become-a-member/` and `/support/` — the three most common
		// paywall-gate destinations there are — all classify as `donation`. Scoping this
		// flag to subscription-intent anchors would give those gates
		// `checkout_impressions = 0`, and Gates_Metric::get_paywall_conversion_direct()
		// skips any gate with `checkout_impressions <= 0` — silently dropping the exact
		// conversions this ticket exists to capture, while their revenue still lands in
		// `total_paywall_revenue_direct` (pure local).
		//
		// The cost is the mirror image: a gate whose ONLY paid CTA is an unambiguous
		// donation page enters the paywall denominator without ever producing a
		// subscription, diluting the rate. Accepted for v1 — a subscription-gated gate
		// pointing readers at a donation page is not a pattern publishers use, whereas
		// `/membership/` is everywhere. Revisit if the intent labels ever become reliable
		// enough to gate capability on; see CTA_Intent_Classifier::classify_href().
		gateInfo.gate_has_checkout_link = isVisible( gate.querySelector< HTMLElement >( CTA_SELECTOR ) ) ? 'yes' : 'no';
	}

	return getEventPayload( { ...payload, ...gateInfo } );
}

/**
 * Handle when the gate is seen.
 *
 * @param {HTMLElement} gate            The gate element.
 * @param {boolean}     shouldRecordHit Whether to record a hit in RAS for this seen event. Defaults to false.
 */
function handleSeen( gate: HTMLElement, shouldRecordHit = false ) {
	if ( shouldRecordHit ) {
		// paywall_hits - Number of times reader has reached a paywall.
		window.newspackRAS = window.newspackRAS || [];
		window.newspackRAS.push( function ( ras ) {
			const currentHits = ( ( ras as ReaderActivationApi ).store.get( 'paywall_hits' ) as number ) || 0;
			( ras as ReaderActivationApi ).store.set( 'paywall_hits', currentHits + 1 );
		} );
	}

	// Add hidden form inputs. Deliberately BEFORE the gtag guard: `gate_post_id` is
	// what stamps `_gate_post_id` onto the Woo order, i.e. the entire server-side
	// Direct-attribution chain. Behind the guard (where it used to sit) a reader with
	// analytics blocked or consent denied would check out through the gate's own
	// checkout block and the order would carry no gate at all. Attribution must not
	// depend on Google Analytics being loaded. (NPPD-1887)
	addFormInputs( gate );

	if ( 'function' !== typeof window.gtag ) {
		return;
	}

	const payload = {
		action: 'seen',
	};
	sendEvent( getGateEventPayload( payload, gate ), EVENT_NAME );
}

/**
 * Handle when an overlay (auth modal, checkout modal, or post-checkout modal) is dismissed.
 */
function handleDismissed() {
	if ( 'function' !== typeof window.gtag ) {
		return;
	}
	sendEvent( getGateEventPayload( { action: 'dismissed' } ), EVENT_NAME );
}

/**
 * Handle when a registration attempt is made from the gate.
 *
 * @param {Event}       evt  The event object.
 * @param {HTMLElement} gate The gate element.
 */
function handleFormSubmission( evt: Event, gate: HTMLElement ) {
	if ( 'function' !== typeof window.gtag ) {
		return;
	}
	const payload: Record< string, unknown > = { action: 'form_submission' };
	const postedData = new FormData( evt.target as HTMLFormElement );
	const data: Record< string, FormDataEntryValue > = {};
	for ( const pair of postedData.entries() ) {
		data[ pair[ 0 ] ] = pair[ 1 ];
	}

	// Parse form data to determine the type of action.
	if ( data[ 'reader-activation-auth-form' ] && data.action ) {
		payload.action_type = 'register' === data.action ? 'registration' : 'signin';
	}
	if ( data.newspack_reader_registration ) {
		payload.action_type = 'registration';
	}
	if ( data.newspack_donate ) {
		payload.action_type = 'donation';
		if ( data.donation_currency ) {
			payload.donation_currency = data.donation_currency;
		}
		if ( data.donation_frequency ) {
			payload.donation_frequency = data.donation_frequency;
			if ( data[ `donation_value_${ data.donation_frequency }` ] ) {
				payload.donation_amount = data[ `donation_value_${ data.donation_frequency }` ];
				if ( 'other' === payload.donation_amount && data[ `donation_value_${ data.donation_frequency }_other` ] ) {
					payload.donation_amount = data[ `donation_value_${ data.donation_frequency }_other` ];
				}
			}
		}
	}
	// Keyed on the block's own hidden field, like the siblings above: the auth
	// modal and the Reader Registration block also post the email as `npe`.
	if ( data.newspack_newsletters_subscribe ) {
		payload.action_type = 'newsletters_subscription'; // Same spelling as the prompt-side listener.
	}
	if ( data.newspack_checkout ) {
		payload.action_type = 'checkout_button';

		// Checkout data attached to Checkout Button form.
		const checkoutData = ( evt.target as HTMLFormElement ).getAttribute( 'data-checkout' )
			? JSON.parse( ( evt.target as HTMLFormElement ).getAttribute( 'data-checkout' ) as string )
			: null;
		if ( checkoutData ) {
			Object.assign( payload, checkoutData );
		}
	}

	sendEvent( getGateEventPayload( payload, gate ), EVENT_NAME );
}

/**
 * Initializes the overlay gate.
 *
 * @param {HTMLElement} gate The gate element.
 */
function initOverlay( gate: HTMLElement ) {
	let entry = document.querySelector( '.entry-content' );
	if ( ! entry ) {
		entry = document.querySelector( '#content' ) || document.querySelector( 'main' );
	}
	gate.style.removeProperty( 'display' );
	let seen = false;
	const handleScroll = () => {
		const delta = ( entry?.getBoundingClientRect().top || 0 ) - window.innerHeight / 2;
		let visible = false;
		if ( delta < 0 ) {
			visible = true;
			if ( ! seen ) {
				handleSeen( gate );
			}
			seen = true;
		}
		gate.setAttribute( 'data-visible', String( visible ) );
	};
	document.addEventListener( 'scroll', handleScroll );
	handleScroll();
}

/**
 * Handle any floating elements within gate excerpt.
 * Floating elements live outside of the normal DOM flow,
 * so we need to handle various cases when they appear in the excerpt.
 */
function handleFloatingElements() {
	const excerpt = document.querySelector( '.newspack-content-gate__restricted-post-excerpt' );
	if ( ! excerpt ) {
		// No excerpt, nothing to do.
		return;
	}
	const floatingElements = excerpt.querySelectorAll< HTMLElement >( '.alignleft, .alignright' );
	if ( ! floatingElements.length ) {
		// No floating elements, nothing to do.
		return;
	}
	const { bottom: excerptBottom } = excerpt.getBoundingClientRect();
	floatingElements.forEach( el => {
		const { y: top, bottom } = el.getBoundingClientRect();
		// If the floating element ends within the visible area of the excerpt, do nothing.
		if ( bottom <= excerptBottom ) {
			return;
		}
		// If the floating element begins outside of the visible area of the excerpt, hide it.
		if ( top > excerptBottom ) {
			el.style.display = 'none';
		} else {
			el.style.maxHeight = `${ excerptBottom - top }px`;
			el.style.overflow = 'hidden';
			// If element display is not block, flex, or grid, set it to block to respect overflow.
			if ( ! [ 'block', 'flex', 'grid' ].includes( window.getComputedStyle( el ).display ) ) {
				el.style.display = 'block';
			}
		}
	} );
}

// Registered on its own rather than inside the gate initialisation below, which
// returns early when no gate element is present — propagation has to run on
// those pages too, since the script now loads across a whole preview session.
// Wrapped because domReady() runs synchronously once the document is ready, so
// an unguarded throw here would abort module evaluation before the gate's own
// registration below is even reached.
domReady( () => {
	try {
		propagateGatePreviewParams();
	} catch ( e ) {
		// eslint-disable-next-line no-console
		console.warn( 'Gate preview: could not propagate preview params.', e );
	}
} );

domReady( function () {
	const gate = document.querySelector< HTMLElement >( '.newspack-content-gate__gate' );
	if ( ! gate ) {
		return;
	}

	// Bound at DOM-ready rather than on 'seen': an overlay gate is clickable the moment
	// it renders, and an inline gate's 'seen' handler only runs once it scrolls into
	// view. A CTA click must always persist attribution.
	manageCtaClicks( gate );
	initVerificationPrompts();

	initReloadHandler();
	if ( gate.classList.contains( 'newspack-content-gate__overlay-gate' ) ) {
		initOverlay( gate );
	} else {
		window.addEventListener( 'resize', handleFloatingElements );
		handleFloatingElements();
		let seen = false;
		// Seen event for inline gate.
		const detectSeen = () => {
			const delta = ( gate?.getBoundingClientRect().top || 0 ) - window.innerHeight / 2;
			if ( delta < 0 ) {
				handleSeen( gate, ! seen );
				if ( 'function' === typeof window.gtag ) {
					document.removeEventListener( 'scroll', detectSeen );
				}
				seen = true;
			}
		};
		document.addEventListener( 'scroll', detectSeen );
		detectSeen();
	}
} );
